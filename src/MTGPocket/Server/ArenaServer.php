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
 * - `GET  /api/v1/matches/{id}/view` (`X-Sidecar-Token` or `?playerId=...`)
 * - `GET  /ws/v1/matches/{id}` (RFC 6455 WebSocket upgrade with `?ticket=<token>`)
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
        $method = strtoupper($request->getMethod());
        $path = $request->getUri()->getPath();
        $headers = $request->getHeaders();
        $query = $request->getQueryParams();

        if ($method === 'GET' && $path === '/internal/v1/health') {
            $health = ['ok' => true, 'service' => 'mtgpocket'];
            if (($store = CardDefinition::irStore()) !== null) {
                $health['irStore'] = $store->stats();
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

            if ($method === 'GET' && $path === '/api/v1/matches') {
                return self::jsonResponse(200, ['ok' => true, 'matches' => $this->rooms->listActiveMatches()]);
            }

            if ($method === 'POST' && $path === '/api/v1/sessions/mint') {
                if (! $this->auth->verifyHeaders($headers)) {
                    return self::jsonResponse(401, ['error' => 'Unauthorized']);
                }
                $body = self::decodeJsonBody((string) $request->getBody());
                $body = self::enrichMintPayload($body, $headers);
                $wsBase = sprintf('ws://%s:%d', $this->host, $this->port);

                return self::jsonResponse(200, $this->rooms->mintSession($body, $wsBase));
            }

            if ($method === 'POST' && $path === '/api/v1/matches/create') {
                if (! $this->auth->verifyHeaders($headers)) {
                    return self::jsonResponse(401, ['error' => 'Unauthorized']);
                }
                $body = self::decodeJsonBody((string) $request->getBody());
                $headerUser = self::headerValue($headers, 'X-Civ13-User');
                $headerName = self::headerValue($headers, 'X-Civ13-Name');
                $defaultId = $headerUser !== '' ? $headerUser : 'guest';
                $defaultName = $headerName !== '' ? $headerName : $defaultId;

                if (! is_array($body['seats'] ?? null) || $body['seats'] === []) {
                    $body['seats'] = [['id' => $defaultId, 'name' => $defaultName]];
                }

                $created = $this->rooms->createMatch($body);
                $primaryId = (string) ($created['players'][0]['id'] ?? $defaultId);
                $view = $this->rooms->view($created['matchId'], $primaryId);

                $ticket = null;
                $wsUrl = null;
                try {
                    $mintPayload = self::enrichMintPayload(['tableId' => $created['tableId']], $headers, $primaryId);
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

            if (preg_match('#^/api/v1/matches/([A-Za-z0-9_-]{1,32})/command$#', $path, $m) === 1 && $method === 'POST') {
                if (! $this->auth->verifyHeaders($headers)) {
                    return self::jsonResponse(401, ['error' => 'Unauthorized']);
                }
                $body = self::decodeJsonBody((string) $request->getBody());
                $playerId = (string) ($body['playerId'] ?? $body['account_id'] ?? $body['ckey'] ?? self::headerValue($headers, 'X-Civ13-User'));
                if ($playerId === '') {
                    return self::jsonResponse(400, ['error' => 'Missing playerId in command payload.']);
                }

                return self::jsonResponse(200, ['ok' => true] + $this->rooms->handleCommand($m[1], $playerId, $body));
            }

            if (preg_match('#^/api/v1/matches/([A-Za-z0-9_-]{1,32})/view$#', $path, $m) === 1 && $method === 'GET') {
                $playerId = null;
                $seatOverride = null;
                if ($this->auth->verifyHeaders($headers)) {
                    if (isset($query['seat']) && is_numeric($query['seat'])) {
                        $seatOverride = (int) $query['seat'];
                    } elseif (isset($query['playerId']) && is_string($query['playerId']) && $query['playerId'] !== '') {
                        $playerId = $query['playerId'];
                    } elseif (($hdrUser = self::headerValue($headers, 'X-Civ13-User')) !== '') {
                        $playerId = $hdrUser;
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
        } catch (GameException|\InvalidArgumentException $e) {
            return self::jsonResponse(400, ['error' => $e->getMessage()]);
        } catch (\RuntimeException $e) {
            $status = str_contains(strtolower($e->getMessage()), 'stale') ? 409 : 500;

            return self::jsonResponse($status, ['error' => $e->getMessage()]);
        }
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
                                try {
                                    $this->rooms->handleCommand($wsMatchId, $wsPlayerId, $msg);
                                } catch (\Throwable $e) {
                                    $conn->write(WsFrameCodec::encodeFrame(json_encode(['type' => 'error', 'error' => $e->getMessage()], JSON_THROW_ON_ERROR)));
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
                if ($session === null) {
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
                $wsPlayerId = $session['account_id'];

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
     * Populates `discord_id` or `ckey` on a mint payload from `X-Civ13-User` when omitted.
     *
     * @param array<string, mixed>               $body
     * @param array<string, list<string>|string> $headers
     *
     * @return array<string, mixed>
     */
    private static function enrichMintPayload(array $body, array $headers, ?string $fallbackUser = null): array
    {
        if (! empty($body['ckey']) || ! empty($body['discord_id'])) {
            return $body;
        }
        $user = self::headerValue($headers, 'X-Civ13-User');
        if ($user === '' && $fallbackUser !== null) {
            $user = $fallbackUser;
        }
        if ($user === '') {
            $user = 'guest';
        }
        if (str_starts_with($user, 'd:') && ctype_digit(substr($user, 2))) {
            $body['discord_id'] = substr($user, 2);
        } else {
            $body['ckey'] = $user;
        }

        return $body;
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
