<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@discordphp.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Server;

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\GameException;
use MTGPocket\Game\IR\CardIrStore;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Http\Message\Response;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;

/**
 * Non-blocking ReactPHP loopback HTTP + RFC 6455 WebSocket server for
 * `mtgpocket-server` (default `127.0.0.1:45304`).
 *
 * Routes:
 * - `GET  /internal/v1/health` (loopback healthcheck; `{"ok": true, "service": "mtgpocket"}`)
 * - `POST /internal/v1/sessions/mint` (`X-Sidecar-Token`)
 * - `POST /internal/v1/matches/create` (`X-Sidecar-Token`)
 * - `GET  /internal/v1/matches/{id}/summary` (`X-Sidecar-Token`)
 * - `POST /internal/v1/matches/{id}/command` (`X-Sidecar-Token`)
 * - `GET  /internal/v1/matches/{id}/replay` (`X-Sidecar-Token`)
 * - `GET  /api/v1/matches`, `POST /api/v1/matches/create`, `POST /api/v1/matches/{id}/join`,
 *   `GET  /api/v1/matches/{id}/view`, `POST /api/v1/matches/{id}/command`
 * - `POST /api/v1/pocket` (packs, collection, decks, shop, missions; see {@see \MTGPocket\Arena\ArenaDesk::handle()})
 * - `GET  /api/v1/assets/cards/{size}/{face}/{id}.{webp|jpg}` (cached, chunk-streamed card art)
 * - `POST /api/v1/assets/warm` (`X-Sidecar-Token`; enqueue background cache pre-warming)
 * - `GET  /internal/v1/assets/stats` (`X-Sidecar-Token`; RAM/disk cache metrics)
 * - `GET  /ws/v1/matches/{id}` (RFC 6455 WebSocket upgrade; `?ticket=<token>` or a gateway's headers)
 *
 * The gateway for browsers sends `X-Sidecar-Token` and says who asks in `X-Civ13-User`
 * (a Discord id, `d:` and a Discord id, or a ckey) and `X-Civ13-Name` (percent-encoded).
 * With that header nothing in the address or body can name another player.
 */
final class ArenaServer
{
    public const string DEFAULT_HOST = '127.0.0.1';
    public const int DEFAULT_PORT = 45304;
    public const int MAX_HTTP_BODY_BYTES = 262_144;

    private ?SocketServer $socket = null;
    private LoopInterface $loop;

    public function __construct(
        private readonly MatchRoomManager $rooms,
        private readonly LoopbackAuth $auth,
        private readonly SessionMint $sessions,
        private readonly string $host = self::DEFAULT_HOST,
        private readonly int $port = self::DEFAULT_PORT,
        ?LoopInterface $loop = null,
        ?CardIrStore $irStore = null,
        private readonly ?ArenaPlayers $players = null,
        private readonly ?CardAssetCache $assets = null,
    ) {
        if ($host !== '127.0.0.1' && $host !== '::1' && $host !== 'localhost') {
            throw new \InvalidArgumentException("ArenaServer refuses non-loopback host: {$host}");
        }
        $this->loop = $loop ?? Loop::get();
        if ($irStore !== null) {
            CardDefinition::setIrStore($irStore);
        }
    }

    /**
     * Handles a PSR-7 HTTP request directly (unit-testable without sockets).
     */
    public function handleRequest(ServerRequestInterface $request): Response
    {
        $response = $this->answer($request);
        if ($response->getStatusCode() < 400 || self::headerValue($request->getHeaders(), 'X-Status-In-Body') !== '1') {
            return $response;
        }

        // The HTTP client of a game world (rust_g) throws away the body of a refusal, and the reason with it.
        return self::jsonResponse(200, ['ok' => false, 'status' => $response->getStatusCode()] + self::decodeJsonBody((string) $response->getBody()));
    }

    private function answer(ServerRequestInterface $request): Response
    {
        $method = strtoupper($request->getMethod());
        $path = $request->getUri()->getPath();
        $headers = $request->getHeaders();
        $query = $request->getQueryParams();

        if ($method === 'GET' && $path === '/internal/v1/health') {
            $health = ['ok' => true, 'service' => 'mtgpocket'];
            if (($store = CardDefinition::irStore()) !== null) {
                $health['irStore'] = $store->stats();
            }
            if ($this->assets !== null) {
                $health['assets'] = $this->assets->stats();
            }

            return self::jsonResponse(200, $health);
        }

        if (str_starts_with($path, '/internal/v1/')) {
            if (! $this->auth->verifyHeaders($headers)) {
                return self::jsonResponse(401, ['error' => 'Unauthorized']);
            }
        }

        try {
            if ($method === 'POST' && $path === '/internal/v1/sessions/mint') {
                $body = self::decodeJsonBody((string) $request->getBody());
                $wsBase = sprintf('ws://%s:%d', $this->host, $this->port);

                return self::jsonResponse(200, $this->rooms->mintSession($body, $wsBase));
            }

            if ($method === 'POST' && $path === '/internal/v1/matches/create') {
                $body = self::decodeJsonBody((string) $request->getBody());

                return self::jsonResponse(201, $this->rooms->createMatch($body));
            }

            if (preg_match('#^/internal/v1/matches/([A-Za-z0-9_-]{1,32})/summary$#', $path, $m) === 1 && $method === 'GET') {
                return self::jsonResponse(200, $this->rooms->summary($m[1]));
            }

            if (preg_match('#^/internal/v1/matches/([A-Za-z0-9_-]{1,32})/command$#', $path, $m) === 1 && $method === 'POST') {
                $body = self::decodeJsonBody((string) $request->getBody());
                $playerId = (string) ($body['playerId'] ?? $body['account_id'] ?? $body['ckey'] ?? '');
                if ($playerId === '') {
                    return self::jsonResponse(400, ['error' => 'Missing playerId in command payload.']);
                }

                return self::jsonResponse(200, $this->rooms->handleCommand($m[1], $playerId, $body));
            }

            if (preg_match('#^/internal/v1/matches/([A-Za-z0-9_-]{1,32})/replay$#', $path, $m) === 1 && $method === 'GET') {
                return self::jsonResponse(200, $this->rooms->replay($m[1]));
            }

            if ($method === 'GET' && $path === '/internal/v1/assets/stats') {
                if ($this->assets === null) {
                    return self::jsonResponse(404, ['error' => 'Asset cache is not enabled.']);
                }

                return self::jsonResponse(200, ['ok' => true, 'assets' => $this->assets->stats()]);
            }

            if ($method === 'POST' && $path === '/api/v1/assets/warm') {
                if (! $this->auth->verifyHeaders($headers)) {
                    return self::jsonResponse(401, ['error' => 'Unauthorized']);
                }
                if ($this->assets === null) {
                    return self::jsonResponse(404, ['error' => 'Asset cache is not enabled.']);
                }
                $body = self::decodeJsonBody((string) $request->getBody());
                $queued = 0;
                if (is_array($body['specs'] ?? null)) {
                    $queued += $this->assets->enqueueWarm($body['specs']);
                }
                if (is_array($body['cards'] ?? null)) {
                    $queued += $this->assets->warmCards($body['cards'], ($body['includeNormal'] ?? false) === true);
                }

                return self::jsonResponse(200, ['ok' => true, 'queued' => $queued, 'assets' => $this->assets->stats()]);
            }

            if (($method === 'GET' || $method === 'HEAD') && (str_starts_with($path, '/api/v1/assets/cards/') || str_starts_with($path, '/mtg/cards/'))) {
                if ($this->assets === null) {
                    return self::jsonResponse(404, ['error' => 'Asset cache is not enabled.']);
                }
                $spec = CardAssetCache::parsePath($path);
                if ($spec === null) {
                    return self::jsonResponse(400, ['error' => 'Invalid card asset path.']);
                }
                $cached = $this->assets->getCached($spec);
                if ($cached === null) {
                    return self::jsonResponse(404, ['error' => 'Card asset not in cache (use socket streaming for async fetch).']);
                }
                $ifNoneMatch = self::headerValue($headers, 'If-None-Match');
                if ($ifNoneMatch !== '' && ($ifNoneMatch === '*' || str_contains($ifNoneMatch, $cached['etag']))) {
                    return new Response(304, [
                        'ETag' => $cached['etag'],
                        'Cache-Control' => 'public, max-age=31536000, immutable',
                        'X-Cache' => $cached['cache'],
                    ]);
                }

                return new Response(
                    200,
                    [
                        'Content-Type' => $cached['contentType'],
                        'ETag' => $cached['etag'],
                        'Cache-Control' => 'public, max-age=31536000, immutable',
                        'X-Cache' => $cached['cache'],
                        'X-Content-Type-Options' => 'nosniff',
                    ],
                    $method === 'HEAD' ? '' : $cached['body'],
                );
            }

            if ($method === 'GET' && $path === '/api/v1/matches') {
                return self::jsonResponse(200, ['ok' => true, 'matches' => $this->rooms->listActiveMatches($this->caller($headers)['id'] ?? null)]);
            }

            if ($method === 'POST' && $path === '/api/v1/sessions/mint') {
                if (! $this->auth->verifyHeaders($headers)) {
                    return self::jsonResponse(401, ['error' => 'Unauthorized']);
                }
                $body = self::decodeJsonBody((string) $request->getBody());
                $body = $this->mintPayload($body, $headers);
                $wsBase = sprintf('ws://%s:%d', $this->host, $this->port);

                return self::jsonResponse(200, $this->rooms->mintSession($body, $wsBase));
            }

            if ($method === 'POST' && $path === '/api/v1/pocket') {
                if (! $this->auth->verifyHeaders($headers)) {
                    return self::jsonResponse(401, ['error' => 'Unauthorized']);
                }
                if ($this->players === null) {
                    return self::jsonResponse(404, ['error' => 'This card game keeps no collections.']);
                }
                $body = self::decodeJsonBody((string) $request->getBody());
                $caller = $this->caller($headers) ?? array_map(static fn (mixed $value): string => is_string($value) ? $value : '', ['id' => $body['playerId'] ?? '', 'name' => $body['name'] ?? '']);
                if ($caller['id'] === '') {
                    return self::jsonResponse(400, ['error' => 'Who asks?']);
                }

                return self::jsonResponse(200, ['ok' => true] + $this->players->handle($caller['id'], $caller['name'], (array) ($body['request'] ?? [])));
            }

            if ($method === 'POST' && $path === '/api/v1/matches/create') {
                if (! $this->auth->verifyHeaders($headers)) {
                    return self::jsonResponse(401, ['error' => 'Unauthorized']);
                }
                $body = self::decodeJsonBody((string) $request->getBody());
                $caller = $this->caller($headers);
                if ($caller !== null) {
                    // From a gateway: a table for the player who asks, and nothing else of the body.
                    $body = [
                        'mode' => 'casual',
                        'practice' => ($body['practice'] ?? true) !== false,
                        'rulesStrict' => ($body['rulesStrict'] ?? false) === true,
                        'seats' => [['id' => $caller['id'], 'name' => $caller['name']]],
                    ] + (is_string($body['battle'] ?? null) ? ['battle' => $body['battle']] : []);
                } elseif (! is_array($body['seats'] ?? null) || $body['seats'] === []) {
                    return self::jsonResponse(400, ['error' => 'Who plays?']);
                }

                $created = $this->rooms->createMatch($body);
                $primaryId = (string) $created['players'][0]['id'];
                $view = $this->rooms->view($created['matchId'], $primaryId);

                $ticket = null;
                $wsUrl = null;
                try {
                    $mintPayload = $this->mintPayload(['tableId' => $created['tableId']], $headers, $primaryId);
                    $wsBase = sprintf('ws://%s:%d', $this->host, $this->port);
                    $minted = $this->rooms->mintSession($mintPayload, $wsBase);
                    $ticket = $minted['token'] ?? null;
                    $wsUrl = $minted['wsUrl'] ?? null;
                } catch (\Throwable) {
                    // Practice match still works over HTTP even if ticket minting is unavailable.
                }

                return self::jsonResponse(201, [
                    'ok' => true,
                    'matchId' => $created['matchId'],
                    'seat' => $view['viewerSeat'] ?? 0,
                    'seq' => $created['seq'],
                    'view' => $view,
                    'events' => [],
                    'ticket' => $ticket,
                    'wsUrl' => $wsUrl,
                    'players' => $created['players'],
                    'summary' => $created['summary'],
                ]);
            }

            if (preg_match('#^/(?:internal|api)/v1/matches/([A-Za-z0-9_-]{1,32})/join$#', $path, $m) === 1 && $method === 'POST') {
                if (! $this->auth->verifyHeaders($headers)) {
                    return self::jsonResponse(401, ['error' => 'Unauthorized']);
                }
                $body = self::decodeJsonBody((string) $request->getBody());
                $seat = $this->caller($headers) ?? array_filter(['id' => $body['playerId'] ?? $body['ckey'] ?? '', 'name' => $body['name'] ?? ''], is_string(...));
                $view = $this->rooms->join($m[1], array_filter($seat));

                return self::jsonResponse(200, ['ok' => true, 'matchId' => $m[1], 'seat' => $view['viewerSeat'], 'seq' => $view['seq'], 'view' => $view, 'events' => []]);
            }

            if (preg_match('#^/api/v1/matches/([A-Za-z0-9_-]{1,32})/command$#', $path, $m) === 1 && $method === 'POST') {
                if (! $this->auth->verifyHeaders($headers)) {
                    return self::jsonResponse(401, ['error' => 'Unauthorized']);
                }
                $body = self::decodeJsonBody((string) $request->getBody());
                $playerId = $this->caller($headers)['id'] ?? (string) ($body['playerId'] ?? $body['account_id'] ?? $body['ckey'] ?? '');
                if ($playerId === '') {
                    return self::jsonResponse(400, ['error' => 'Missing playerId in command payload.']);
                }

                return self::jsonResponse(200, ['ok' => true] + $this->rooms->handleCommand($m[1], $playerId, $body));
            }

            if (preg_match('#^/api/v1/matches/([A-Za-z0-9_-]{1,32})/view$#', $path, $m) === 1 && $method === 'GET') {
                $playerId = null;
                $seatOverride = null;
                if (($caller = $this->caller($headers)) !== null) {
                    $playerId = $caller['id'];
                } elseif ($this->auth->verifyHeaders($headers)) {
                    if (isset($query['seat']) && is_numeric($query['seat'])) {
                        $seatOverride = (int) $query['seat'];
                    } elseif (isset($query['playerId']) && is_string($query['playerId']) && $query['playerId'] !== '') {
                        $playerId = $query['playerId'];
                    }
                } elseif (isset($query['ticket']) && is_string($query['ticket'])) {
                    $session = $this->sessions->consume($query['ticket']);
                    if ($session === null) {
                        return self::jsonResponse(401, ['error' => 'Invalid or expired session ticket.']);
                    }
                    $playerId = $session['account_id'];
                }

                return self::jsonResponse(200, $this->rooms->view($m[1], $playerId, $seatOverride));
            }

            return self::jsonResponse(404, ['error' => 'Not found']);
        } catch (\OutOfBoundsException $e) {
            return self::jsonResponse(404, ['error' => $e->getMessage()]);
        } catch (StaleCommand $e) {
            return self::jsonResponse(409, ['error' => $e->getMessage(), 'code' => 'CONFLICT']);
        } catch (GameException $e) {
            return self::jsonResponse(400, ['error' => $e->getMessage(), 'code' => 'ILLEGAL_ACTION']);
        } catch (\InvalidArgumentException $e) {
            return self::jsonResponse(400, ['error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return self::jsonResponse(500, ['error' => self::failed($e)]);
        }
    }

    /** Writes a fault to the server's log, and says no more than that there was one. */
    private static function failed(\Throwable $e): string
    {
        error_log('[mtgpocket-server] '.$e);

        return 'Something went wrong with that move. The game goes on from where it was.';
    }

    /**
     * Who asks, as a gateway with the shared token says it; null without a gateway.
     *
     * @param array<string, list<string>|string> $headers
     *
     * @return array{id: string, name: string}|null
     */
    private function caller(array $headers): ?array
    {
        $user = self::headerValue($headers, 'X-Civ13-User');
        if ($user === '' || ! $this->auth->verifyHeaders($headers)) {
            return null;
        }
        $discord = str_starts_with($user, 'd:') ? substr($user, 2) : (self::headerValue($headers, 'X-Auth-Provider') === 'byond' ? '' : $user);
        $id = preg_match('/\A[0-9]{17,20}\z/', $discord) === 1 ? "d:{$discord}" : VerifierClient::normalizeCkey($user);
        if ($id === '') {
            return null;
        }
        $name = mb_substr(trim(rawurldecode(self::headerValue($headers, 'X-Civ13-Name'))), 0, 40);

        // Without a name, the end of a Discord id tells two players apart and is no more than that.
        $name = mb_check_encoding($name, 'UTF-8') && $name !== '' ? $name : (str_starts_with($id, 'd:') ? 'Player '.substr($id, -4) : $id);

        return ['id' => $id, 'name' => $name];
    }

    /**
     * Starts listening on loopback TCP for both HTTP requests and RFC 6455
     * WebSocket upgrades on `/ws/v1/matches/{id}`.
     */
    public function listen(): string
    {
        $this->socket = new SocketServer("{$this->host}:{$this->port}", [], $this->loop);
        $this->socket->on('connection', fn (ConnectionInterface $conn) => $this->handleConnection($conn));

        return (string) $this->socket->getAddress();
    }

    public function close(): void
    {
        if ($this->socket !== null) {
            $this->socket->close();
            $this->socket = null;
        }
    }

    private function handleConnection(ConnectionInterface $conn): void
    {
        $buffer = '';
        $upgraded = false;
        $wsMatchId = '';
        $wsSubId = null;
        $wsPlayerId = null;

        $conn->on('data', function (string $chunk) use ($conn, &$buffer, &$upgraded, &$wsMatchId, &$wsSubId, &$wsPlayerId): void {
            $buffer .= $chunk;

            if ($upgraded) {
                try {
                    foreach (WsFrameCodec::decodeFrames($buffer) as $frame) {
                        if ($frame['opcode'] === 0x8) {
                            $conn->end(WsFrameCodec::encodeFrame('', 0x8));

                            return;
                        }
                        if ($frame['opcode'] === 0x9) {
                            $conn->write(WsFrameCodec::encodeFrame($frame['payload'], 0xA));
                            continue;
                        }
                        if ($frame['opcode'] === 0x1) {
                            $msg = json_decode($frame['payload'], true);
                            if (is_array($msg) && $wsPlayerId !== null) {
                                foreach ($this->answerFrame($wsMatchId, $wsPlayerId, $msg) as $payload) {
                                    $conn->write(WsFrameCodec::encodeFrame(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
                                }
                            }
                        }
                    }
                } catch (\Throwable) {
                    $conn->end(WsFrameCodec::encodeFrame('', 0x8));
                }

                return;
            }

            $headerEnd = strpos($buffer, "\r\n\r\n");
            if ($headerEnd === false) {
                if (strlen($buffer) > 16384) {
                    $conn->end(self::formatRawHttp(self::jsonResponse(413, ['error' => 'Headers too large'])));
                }

                return;
            }

            $rawHead = substr($buffer, 0, $headerEnd);
            $lines = explode("\r\n", $rawHead);
            $reqLine = explode(' ', $lines[0] ?? '', 3);
            if (count($reqLine) < 2) {
                $conn->end(self::formatRawHttp(self::jsonResponse(400, ['error' => 'Malformed HTTP request'])));

                return;
            }
            [$method, $target] = [$reqLine[0], $reqLine[1]];
            $headers = [];
            foreach (array_slice($lines, 1) as $line) {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $headers[strtolower(trim($k))] = trim($v);
                }
            }

            $parts = parse_url($target);
            $path = (string) ($parts['path'] ?? '/');
            $query = [];
            parse_str((string) ($parts['query'] ?? ''), $query);

            // RFC 6455 WebSocket upgrade on /ws/v1/matches/{id}
            if (strtolower($headers['upgrade'] ?? '') === 'websocket' && isset($headers['sec-websocket-key'])) {
                if (preg_match('#^/ws/v1/matches/([A-Za-z0-9_-]{1,32})$#', $path, $m) !== 1) {
                    $conn->end(self::formatRawHttp(self::jsonResponse(404, ['error' => 'Unknown WebSocket route'])));

                    return;
                }
                $ticket = isset($query['ticket']) && is_string($query['ticket']) ? $query['ticket'] : '';
                $session = $ticket !== '' ? $this->sessions->consume($ticket) : null;
                $playerId = $session['account_id'] ?? $this->caller($headers)['id'] ?? null;
                if ($playerId === null) {
                    $conn->end(self::formatRawHttp(self::jsonResponse(401, ['error' => 'Invalid or expired WebSocket ticket'])));

                    return;
                }

                $accept = WsFrameCodec::computeAcceptKey($headers['sec-websocket-key']);
                $conn->write(
                    "HTTP/1.1 101 Switching Protocols\r\n"
                    ."Upgrade: websocket\r\n"
                    ."Connection: Upgrade\r\n"
                    ."Sec-WebSocket-Accept: {$accept}\r\n\r\n"
                );
                $buffer = substr($buffer, $headerEnd + 4);
                $upgraded = true;
                $wsMatchId = $m[1];
                $wsPlayerId = $playerId;

                try {
                    $wsSubId = $this->rooms->subscribe($wsMatchId, $wsPlayerId, static function (array $payload) use ($conn): void {
                        $conn->write(WsFrameCodec::encodeFrame(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
                    });
                } catch (\Throwable $e) {
                    $conn->end(WsFrameCodec::encodeFrame(json_encode(['type' => 'error', 'error' => $e->getMessage()], JSON_THROW_ON_ERROR)));
                }

                return;
            }

            $contentLength = (int) ($headers['content-length'] ?? 0);
            if ($contentLength > self::MAX_HTTP_BODY_BYTES) {
                $conn->end(self::formatRawHttp(self::jsonResponse(413, ['error' => 'Payload too large'])));

                return;
            }
            $body = substr($buffer, $headerEnd + 4);
            if (strlen($body) < $contentLength) {
                return;
            }

            $upperMethod = strtoupper($method);
            if (($upperMethod === 'GET' || $upperMethod === 'HEAD') && (str_starts_with($path, '/api/v1/assets/cards/') || str_starts_with($path, '/mtg/cards/'))) {
                if ($this->assets === null) {
                    $conn->end(self::formatRawHttp(self::jsonResponse(404, ['error' => 'Asset cache is not enabled.'])));

                    return;
                }
                $spec = CardAssetCache::parsePath($path);
                if ($spec === null) {
                    $conn->end(self::formatRawHttp(self::jsonResponse(400, ['error' => 'Invalid card asset path.'])));

                    return;
                }
                $this->assets->streamTo($conn, $spec, $upperMethod, $headers['if-none-match'] ?? '');

                return;
            }

            $request = new \React\Http\Message\ServerRequest($method, $target, $headers, substr($body, 0, $contentLength));
            $response = $this->handleRequest($request->withQueryParams($query));
            $conn->end(self::formatRawHttp($response));
        });

        $conn->on('close', function () use (&$wsMatchId, &$wsSubId): void {
            if ($wsMatchId !== '' && $wsSubId !== null) {
                $this->rooms->unsubscribe($wsMatchId, $wsSubId);
            }
        });
    }

    /**
     * What to send back for one message of a screen. What a command changed reaches
     * every screen at the table through {@see MatchRoomManager::subscribe()}.
     *
     * @param array<string, mixed> $message
     *
     * @return list<array<string, mixed>>
     */
    public function answerFrame(string $matchId, string $playerId, array $message): array
    {
        try {
            if (($message['type'] ?? null) === 'ping') {
                return [['type' => 'pong']];
            }
            if (($message['type'] ?? null) !== 'sync') {
                $this->rooms->handleCommand($matchId, $playerId, $message);

                return [];
            }
            $view = $this->rooms->view($matchId, $playerId);

            return [['type' => 'snapshot', 'seq' => $view['seq'] ?? 0, 'view' => $view]];
        } catch (StaleCommand $e) {
            $view = $this->rooms->view($matchId, $playerId);

            return [['type' => 'error', 'code' => 'CONFLICT', 'error' => $e->getMessage()], ['type' => 'snapshot', 'seq' => $view['seq'] ?? 0, 'view' => $view]];
        } catch (\InvalidArgumentException|\OutOfBoundsException $e) {
            return [['type' => 'error', 'error' => $e->getMessage()]];
        } catch (\Throwable $e) {
            return [['type' => 'error', 'error' => self::failed($e)]];
        }
    }

    /**
     * Case-insensitive lookup for a single HTTP header value.
     *
     * @param array<string, list<string>|string> $headers
     */
    private static function headerValue(array $headers, string $name): string
    {
        $target = strtolower($name);
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) !== $target) {
                continue;
            }
            $raw = is_array($value) ? (string) ($value[0] ?? '') : (string) $value;

            return trim($raw);
        }

        return '';
    }

    /**
     * Who a ticket of a gateway is for: the player it names, whatever the body says.
     *
     * @param array<string, mixed>               $body
     * @param array<string, list<string>|string> $headers
     *
     * @return array<string, mixed>
     */
    private function mintPayload(array $body, array $headers, ?string $playerId = null): array
    {
        $caller = $this->caller($headers);
        $user = $caller['id'] ?? $playerId;
        if ($user === null) {
            return $body;
        }
        $ckey = $caller === null ? '' : self::headerValue($headers, 'X-Auth-Ckey');

        return [
            'tableId' => $body['tableId'] ?? null,
            'displayName' => $caller['name'] ?? '',
            'discord_id' => str_starts_with($user, 'd:') ? substr($user, 2) : null,
            'ckey' => str_starts_with($user, 'd:') ? ($ckey === '' ? null : $ckey) : $user,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeJsonBody(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Invalid JSON body: '.$e->getMessage(), 0, $e);
        }
        if (! is_array($decoded)) {
            throw new \InvalidArgumentException('JSON body must be an object.');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function jsonResponse(int $status, array $payload): Response
    {
        return new Response(
            $status,
            [
                'Content-Type' => 'application/json; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
    }

    private static function formatRawHttp(Response $response): string
    {
        $body = (string) $response->getBody();
        $lines = [sprintf('HTTP/1.1 %d %s', $response->getStatusCode(), $response->getReasonPhrase())];
        foreach ($response->getHeaders() as $name => $values) {
            $lines[] = "{$name}: ".implode(', ', $values);
        }
        $lines[] = 'Content-Length: '.strlen($body);
        $lines[] = 'Connection: close';

        return implode("\r\n", $lines)."\r\n\r\n".$body;
    }
}
