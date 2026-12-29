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

use MTG\Database\Database as MtgDatabase;
use MTG\Parts\Card as MtgCard;
use MTGPocket\Cards\BasicLands;
use MTGPocket\Tutorial\StarterDecks;
use Psr\Http\Message\ResponseInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Http\Browser;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Two-tier (RAM + disk LRU) non-blocking card art cache and chunked HTTP streamer
 * for `mtgpocket-server`.
 *
 * Disk layout matches `discord_activity/mtg.mjs` (`{cacheDir}/{size}/{face}/{id[0]}/{id[1]}/{id}.webp`),
 * so both processes can share one cache directory without re-downloading Scryfall art.
 * Uses DiscordPHP-MTG's Scryfall CDN conventions ({@see MtgCard::IMAGE_SIZE}) and can
 * optionally consult MTGJSON's `AllPrintings.sqlite` via {@see MtgDatabase} to discover
 * printing `scryfallId`s for pre-warming.
 */
final class CardAssetCache
{
    public const string DEFAULT_UPSTREAM_CARDS = 'https://cards.scryfall.io';
    public const string DEFAULT_UPSTREAM_BACKS = 'https://backs.scryfall.io';
    public const string CLASSIC_BACK_ID = '0aeebaf5-8c7d-4636-9e82-8c27447861f7';

    public const int MAX_CARD_BYTES = 5 * 1024 * 1024;
    public const int DEFAULT_RAM_BYTES = 64 * 1024 * 1024;
    public const int DEFAULT_DISK_BYTES = 512 * 1024 * 1024;
    public const int STREAM_CHUNK_BYTES = 16_384;

    /** @var list<string> */
    public const array ALLOWED_SIZES = ['small', 'normal', 'large', 'art_crop', 'border_crop'];

    /** @var list<string> */
    public const array ALLOWED_FACES = ['front', 'back', 'cardback'];

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    private const string ROUTE_PATTERN = '#^/(?:api/v1/assets/cards|mtg/cards)/([a-z_]{4,12})/(front|back|cardback)/([0-9a-f-]{36})\.(?:webp|jpg)$#i';

    private readonly string $cacheDir;
    private readonly LoopInterface $loop;
    private readonly string $upstreamCardsUrl;
    private readonly string $upstreamBacksUrl;

    /** @var ?\Closure(string, array<string, string>): PromiseInterface<array{status: int, contentType: string, body: string}> */
    private ?\Closure $fetcher;

    /** @var array<string, array{body: string, contentType: string, etag: string, bytes: int}> */
    private array $ram = [];
    private int $ramBytes = 0;

    /** @var array<string, int>|null Disk path => byte size, ordered oldest-used first. */
    private ?array $diskIndex = null;
    private int $diskBytes = 0;

    /** @var array<string, PromiseInterface<array{body: string, contentType: string, etag: string, cache: string}>> */
    private array $pending = [];

    /** @var list<array{spec: array{size: string, face: string, id: string}, deferred: Deferred<array{body: string, contentType: string, etag: string, cache: string}>, priority: bool}> */
    private array $fetchQueue = [];
    private int $inFlightFetches = 0;
    private float $lastUpstreamAt = 0.0;
    private bool $pacingScheduled = false;

    /** @var array<string, array{size: string, face: string, id: string}> */
    private array $warmQueue = [];
    private bool $warmScheduled = false;

    private int $ramHits = 0;
    private int $diskHits = 0;
    private int $misses = 0;
    private int $errors = 0;
    private int $warmDone = 0;

    /**
     * @param string         $cacheDir          Directory for persistent card images.
     * @param ?LoopInterface $loop              ReactPHP event loop.
     * @param ?callable      $fetcher           Optional async fetcher `(string $url, array $headers): PromiseInterface<array{status: int, contentType: string, body: string}>`.
     * @param int            $maxRamBytes       Hot in-memory LRU budget in bytes.
     * @param int            $maxDiskBytes      Persistent disk LRU budget in bytes.
     * @param int            $maxConcurrency    Max simultaneous upstream fetches.
     * @param float          $minSpacingSeconds Minimum interval between upstream fetches (Scryfall rate-limit courtesy).
     * @param string         $upstreamCardsUrl  Base URL for card front/back art.
     * @param string         $upstreamBacksUrl  Base URL for cardback art.
     * @param string         $userAgent         HTTP User-Agent sent to Scryfall.
     */
    public function __construct(
        string $cacheDir,
        ?LoopInterface $loop = null,
        ?callable $fetcher = null,
        private readonly int $maxRamBytes = self::DEFAULT_RAM_BYTES,
        private readonly int $maxDiskBytes = self::DEFAULT_DISK_BYTES,
        private readonly int $maxConcurrency = 4,
        private readonly float $minSpacingSeconds = 0.06,
        string $upstreamCardsUrl = self::DEFAULT_UPSTREAM_CARDS,
        string $upstreamBacksUrl = self::DEFAULT_UPSTREAM_BACKS,
        private readonly string $userAgent = 'Civ13-MTGPocket-Server/1.0',
    ) {
        if ($cacheDir === '' || str_contains($cacheDir, "\0")) {
            throw new \InvalidArgumentException('cacheDir must be a non-empty path.');
        }
        $this->cacheDir = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $cacheDir), DIRECTORY_SEPARATOR);
        $this->loop = $loop ?? Loop::get();
        $this->upstreamCardsUrl = rtrim($upstreamCardsUrl, '/');
        $this->upstreamBacksUrl = rtrim($upstreamBacksUrl, '/');

        $this->fetcher = $fetcher !== null ? \Closure::fromCallable($fetcher) : null;
    }

    /**
     * @return \Closure(string, array<string, string>): PromiseInterface<array{status: int, contentType: string, body: string}>
     */
    private function resolveFetcher(): \Closure
    {
        if ($this->fetcher !== null) {
            return $this->fetcher;
        }
        // On Windows 11, ReactPHP's default system DNS loader invokes removed `wmic`; use explicit DNS resolver.
        $connectorOpts = PHP_OS_FAMILY === 'Windows' ? ['dns' => '1.1.1.1'] : [];
        $browser = (new Browser(new Connector($connectorOpts, $this->loop), $this->loop))->withTimeout(10.0);

        return $this->fetcher = static function (string $url, array $headers) use ($browser): PromiseInterface {
            return $browser->get($url, $headers)->then(
                static fn (ResponseInterface $resp): array => [
                    'status' => $resp->getStatusCode(),
                    'contentType' => $resp->getHeaderLine('Content-Type'),
                    'body' => (string) $resp->getBody(),
                ],
            );
        };
    }

    /**
     * Strictly validates `/api/v1/assets/cards/{size}/{face}/{id}.{webp|jpg}` (or `/mtg/cards/...`).
     *
     * @return array{size: string, face: string, id: string}|null
     */
    public static function parsePath(string $path): ?array
    {
        if (str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0")) {
            return null;
        }
        if (preg_match(self::ROUTE_PATTERN, $path, $m) !== 1) {
            return null;
        }

        return self::normalizeSpec($m[1], $m[2], $m[3]);
    }

    /**
     * Normalizes and validates a `{size, face, id}` asset specification.
     *
     * @return array{size: string, face: string, id: string}|null
     */
    public static function normalizeSpec(string $size, string $face, string $id): ?array
    {
        $size = strtolower(trim($size));
        $face = strtolower(trim($face));
        $id = strtolower(trim($id));

        if (! in_array($size, self::ALLOWED_SIZES, true)) {
            return null;
        }
        if (! in_array($face, self::ALLOWED_FACES, true)) {
            return null;
        }
        if (preg_match(self::UUID_PATTERN, $id) !== 1) {
            return null;
        }

        return ['size' => $size, 'face' => $face, 'id' => $id];
    }

    /**
     * Builds the upstream Scryfall CDN URL matching DiscordPHP-MTG ({@see MtgCard}).
     *
     * @param array{size: string, face: string, id: string} $spec
     */
    public function upstreamUrl(array $spec): string
    {
        $size = $spec['size'];
        $face = $spec['face'];
        $id = $spec['id'];
        $base = $face === 'cardback'
            ? "{$this->upstreamBacksUrl}/{$size}"
            : "{$this->upstreamCardsUrl}/{$size}/{$face}";

        return "{$base}/{$id[0]}/{$id[1]}/{$id}.jpg";
    }

    /**
     * Resolves the on-disk cache path for a validated asset spec, enforcing containment inside `cacheDir`.
     *
     * @param array{size: string, face: string, id: string} $spec
     */
    public function diskPath(array $spec): string
    {
        $rel = implode(DIRECTORY_SEPARATOR, [
            $spec['size'],
            $spec['face'],
            $spec['id'][0],
            $spec['id'][1],
            $spec['id'].'.webp',
        ]);
        $target = $this->cacheDir.DIRECTORY_SEPARATOR.$rel;
        $prefix = $this->cacheDir.DIRECTORY_SEPARATOR;
        if (! str_starts_with($target, $prefix) || str_contains($rel, '..')) {
            throw new \RuntimeException('Resolved card cache path escapes cacheDir.');
        }

        return $target;
    }

    /**
     * Returns a cached entry synchronously from RAM or disk, or `null` on cache miss.
     *
     * @param array{size: string, face: string, id: string} $spec
     *
     * @return array{body: string, contentType: string, etag: string, cache: string}|null
     */
    public function getCached(array $spec): ?array
    {
        $key = self::cacheKey($spec);
        if (isset($this->ram[$key])) {
            $entry = $this->ram[$key];
            unset($this->ram[$key]);
            $this->ram[$key] = $entry;
            ++$this->ramHits;

            return [
                'body' => $entry['body'],
                'contentType' => $entry['contentType'],
                'etag' => $entry['etag'],
                'cache' => 'RAM',
            ];
        }

        $target = $this->diskPath($spec);
        if (! is_file($target)) {
            return null;
        }

        $body = @file_get_contents($target);
        if (! is_string($body) || $body === '') {
            return null;
        }

        @touch($target);
        $this->touchDiskIndex($target, strlen($body));

        $contentType = self::detectImageContentType($body);
        $etag = self::makeEtag($spec, $body);
        $this->putRam($key, $body, $contentType, $etag);
        ++$this->diskHits;

        return [
            'body' => $body,
            'contentType' => $contentType,
            'etag' => $etag,
            'cache' => 'DISK',
        ];
    }

    /**
     * Fetches a card asset from RAM, disk, or asynchronously from Scryfall.
     *
     * @param array{size: string, face: string, id: string} $spec
     *
     * @return PromiseInterface<array{body: string, contentType: string, etag: string, cache: string}>
     */
    public function get(array $spec, bool $priority = true): PromiseInterface
    {
        $cached = $this->getCached($spec);
        if ($cached !== null) {
            return resolve($cached);
        }

        $key = self::cacheKey($spec);
        if (isset($this->pending[$key])) {
            return $this->pending[$key];
        }

        /** @var Deferred<array{body: string, contentType: string, etag: string, cache: string}> $deferred */
        $deferred = new Deferred();
        $promise = $deferred->promise()->finally(function () use ($key): void {
            unset($this->pending[$key]);
        });
        $this->pending[$key] = $promise;

        $item = ['spec' => $spec, 'deferred' => $deferred, 'priority' => $priority];
        if ($priority) {
            // Live player requests jump ahead of background pre-warming.
            array_unshift($this->fetchQueue, $item);
        } else {
            $this->fetchQueue[] = $item;
        }

        $this->pumpFetchQueue();

        return $promise;
    }

    /**
     * Streams a card asset response over a raw ReactPHP TCP connection in non-blocking chunks.
     *
     * @param array{size: string, face: string, id: string} $spec
     */
    public function streamTo(ConnectionInterface $conn, array $spec, string $method = 'GET', string $ifNoneMatch = ''): void
    {
        $isHead = strtoupper($method) === 'HEAD';
        $this->get($spec, true)->then(
            function (array $asset) use ($conn, $isHead, $ifNoneMatch): void {
                if (! $conn->isWritable()) {
                    return;
                }
                if ($ifNoneMatch !== '' && self::etagMatches($ifNoneMatch, $asset['etag'])) {
                    $conn->end(
                        "HTTP/1.1 304 Not Modified\r\n"
                        ."ETag: {$asset['etag']}\r\n"
                        ."Cache-Control: public, max-age=31536000, immutable\r\n"
                        ."X-Cache: {$asset['cache']}\r\n"
                        ."Connection: close\r\n\r\n"
                    );

                    return;
                }

                $length = strlen($asset['body']);
                $header = "HTTP/1.1 200 OK\r\n"
                    ."Content-Type: {$asset['contentType']}\r\n"
                    ."Content-Length: {$length}\r\n"
                    ."ETag: {$asset['etag']}\r\n"
                    ."Cache-Control: public, max-age=31536000, immutable\r\n"
                    ."X-Cache: {$asset['cache']}\r\n"
                    ."X-Content-Type-Options: nosniff\r\n"
                    ."Connection: close\r\n\r\n";

                if ($isHead || $length === 0) {
                    $conn->end($header);

                    return;
                }

                $conn->write($header);
                $this->writeChunked($conn, $asset['body'], 0, $length);
            },
            static function (\Throwable $e) use ($conn): void {
                if (! $conn->isWritable()) {
                    return;
                }
                $status = $e->getCode() === 404 ? 404 : 502;
                $reason = $status === 404 ? 'Not Found' : 'Bad Gateway';
                $payload = json_encode(['error' => 'card_fetch_failed', 'message' => $e->getMessage()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $len = strlen((string) $payload);
                $conn->end(
                    "HTTP/1.1 {$status} {$reason}\r\n"
                    ."Content-Type: application/json; charset=utf-8\r\n"
                    ."Content-Length: {$len}\r\n"
                    ."Cache-Control: no-store\r\n"
                    ."X-Content-Type-Options: nosniff\r\n"
                    ."Connection: close\r\n\r\n"
                    .$payload
                );
            },
        );
    }

    /**
     * Enqueues validated specs for low-priority background pre-warming.
     *
     * @param list<array{size: string, face: string, id: string}> $specs
     *
     * @return int Number of newly queued uncached specs.
     */
    public function enqueueWarm(array $specs): int
    {
        $added = 0;
        foreach ($specs as $raw) {
            $spec = self::normalizeSpec((string) ($raw['size'] ?? ''), (string) ($raw['face'] ?? 'front'), (string) ($raw['id'] ?? ''));
            if ($spec === null) {
                continue;
            }
            $key = self::cacheKey($spec);
            if (isset($this->ram[$key]) || isset($this->warmQueue[$key]) || is_file($this->diskPath($spec))) {
                continue;
            }
            $this->warmQueue[$key] = $spec;
            ++$added;
        }

        if ($added > 0) {
            $this->scheduleWarmStep();
        }

        return $added;
    }

    /**
     * Enqueues background pre-warming for a list of game/deck card arrays.
     *
     * @param list<array<string, mixed>> $cards
     */
    public function warmCards(array $cards, bool $includeNormal = false): int
    {
        $specs = [];
        foreach ($cards as $card) {
            $id = $card['scryfallId'] ?? $card['identifiers']['scryfallId'] ?? null;
            if (! is_string($id) || $id === '') {
                continue;
            }
            $specs[] = ['size' => 'small', 'face' => 'front', 'id' => $id];
            if ($includeNormal) {
                $specs[] = ['size' => MtgCard::IMAGE_SIZE, 'face' => 'front', 'id' => $id];
            }
            $type = strtolower((string) ($card['type'] ?? $card['typeLine'] ?? ''));
            if (str_contains($type, 'land')) {
                $specs[] = ['size' => 'art_crop', 'face' => 'front', 'id' => $id];
            }
        }

        return $this->enqueueWarm($specs);
    }

    /**
     * Collects the essential built-in asset specs (starter decks, basic lands, and optional looks config).
     *
     * @return list<array{size: string, face: string, id: string}>
     */
    public static function defaultWarmSpecs(?string $looksConfigPath = null): array
    {
        $specs = [
            ['size' => 'small', 'face' => 'cardback', 'id' => self::CLASSIC_BACK_ID],
            ['size' => MtgCard::IMAGE_SIZE, 'face' => 'cardback', 'id' => self::CLASSIC_BACK_ID],
        ];

        foreach (BasicLands::PICTURES as $id) {
            $specs[] = ['size' => 'small', 'face' => 'front', 'id' => $id];
            $specs[] = ['size' => 'art_crop', 'face' => 'front', 'id' => $id];
            $specs[] = ['size' => MtgCard::IMAGE_SIZE, 'face' => 'front', 'id' => $id];
        }

        foreach (StarterDecks::CARDS as $card) {
            if (is_string($card['scryfallId'] ?? null)) {
                $specs[] = ['size' => 'small', 'face' => 'front', 'id' => $card['scryfallId']];
                $specs[] = ['size' => MtgCard::IMAGE_SIZE, 'face' => 'front', 'id' => $card['scryfallId']];
            }
        }

        if ($looksConfigPath !== null && is_file($looksConfigPath)) {
            $looks = require $looksConfigPath;
            if (is_array($looks)) {
                foreach ((array) ($looks['backs'] ?? []) as $back) {
                    if (is_string($back['picture'] ?? null)) {
                        $specs[] = ['size' => 'small', 'face' => 'cardback', 'id' => $back['picture']];
                    }
                }
                foreach ((array) ($looks['lands'] ?? []) as $landSet) {
                    foreach ((array) ($landSet['pictures'] ?? []) as $id) {
                        if (is_string($id)) {
                            $specs[] = ['size' => 'small', 'face' => 'front', 'id' => $id];
                            $specs[] = ['size' => 'art_crop', 'face' => 'front', 'id' => $id];
                        }
                    }
                }
            }
        }

        return $specs;
    }

    /**
     * Queries a DiscordPHP-MTG `AllPrintings.sqlite` database for `scryfallId`s in a set code.
     *
     * @return list<string>
     */
    public static function scryfallIdsFromMtgDatabase(string $sqlitePath, string $setCode, int $limit = 400): array
    {
        if (! is_file($sqlitePath)) {
            return [];
        }
        $db = new MtgDatabase($sqlitePath);
        $pdo = $db->pdo();
        $stmt = $pdo->prepare(
            'SELECT DISTINCT ci.scryfallId '
            .'FROM cards c '
            .'INNER JOIN cardIdentifiers ci ON ci.uuid = c.uuid '
            .'WHERE UPPER(c.setCode) = UPPER(:setCode) AND ci.scryfallId IS NOT NULL AND ci.scryfallId != "" '
            .'LIMIT :lim'
        );
        $stmt->bindValue(':setCode', $setCode, \PDO::PARAM_STR);
        $stmt->bindValue(':lim', max(1, $limit), \PDO::PARAM_INT);
        $stmt->execute();

        $ids = [];
        while (($id = $stmt->fetchColumn()) !== false) {
            if (is_string($id) && preg_match(self::UUID_PATTERN, $id) === 1) {
                $ids[] = strtolower($id);
            }
        }

        return $ids;
    }

    /**
     * Returns live cache & pre-warmer statistics.
     *
     * @return array<string, int|string>
     */
    public function stats(): array
    {
        return [
            'cacheDir' => $this->cacheDir,
            'ramHits' => $this->ramHits,
            'diskHits' => $this->diskHits,
            'misses' => $this->misses,
            'errors' => $this->errors,
            'ramEntries' => count($this->ram),
            'ramBytes' => $this->ramBytes,
            'diskEntries' => $this->diskIndex === null ? 0 : count($this->diskIndex),
            'diskBytes' => $this->diskBytes,
            'pending' => count($this->pending),
            'warmQueued' => count($this->warmQueue),
            'warmDone' => $this->warmDone,
        ];
    }

    private function writeChunked(ConnectionInterface $conn, string $body, int $offset, int $length): void
    {
        if (! $conn->isWritable()) {
            return;
        }
        $chunk = substr($body, $offset, self::STREAM_CHUNK_BYTES);
        $next = $offset + strlen($chunk);
        if ($next >= $length) {
            $conn->end($chunk);

            return;
        }

        $conn->write($chunk);
        $this->loop->futureTick(function () use ($conn, $body, $next, $length): void {
            $this->writeChunked($conn, $body, $next, $length);
        });
    }

    private function pumpFetchQueue(): void
    {
        while ($this->inFlightFetches < $this->maxConcurrency && $this->fetchQueue !== []) {
            $now = microtime(true);
            $wait = ($this->lastUpstreamAt + $this->minSpacingSeconds) - $now;
            if ($wait > 0.0) {
                if (! $this->pacingScheduled) {
                    $this->pacingScheduled = true;
                    $this->loop->addTimer($wait, function (): void {
                        $this->pacingScheduled = false;
                        $this->pumpFetchQueue();
                    });
                }

                return;
            }

            $item = array_shift($this->fetchQueue);
            if ($item === null) {
                return;
            }

            ++$this->inFlightFetches;
            $this->lastUpstreamAt = $now;
            $this->executeFetch($item['spec'], $item['deferred'], 0);
        }
    }

    /**
     * @param array{size: string, face: string, id: string}                                   $spec
     * @param Deferred<array{body: string, contentType: string, etag: string, cache: string}> $deferred
     */
    private function executeFetch(array $spec, Deferred $deferred, int $attempt): void
    {
        $url = $this->upstreamUrl($spec);
        $headers = [
            'Accept' => 'image/jpeg,image/webp,image/*;q=0.8',
            'User-Agent' => $this->userAgent,
        ];

        try {
            $promise = ($this->resolveFetcher())($url, $headers);
        } catch (\Throwable $e) {
            $promise = reject($e);
        }

        $promise->then(
            function (array $response) use ($spec, $deferred, $attempt): void {
                $status = (int) ($response['status'] ?? 0);
                if (($status === 429 || $status === 502 || $status === 503 || $status === 504) && $attempt === 0) {
                    $this->loop->addTimer(0.25, function () use ($spec, $deferred): void {
                        $this->executeFetch($spec, $deferred, 1);
                    });

                    return;
                }

                --$this->inFlightFetches;
                $this->pumpFetchQueue();

                if ($status < 200 || $status >= 300) {
                    ++$this->errors;
                    $deferred->reject(new \RuntimeException("Upstream card art failed ({$status})", $status === 404 ? 404 : 502));

                    return;
                }

                $body = (string) ($response['body'] ?? '');
                $bytes = strlen($body);
                if ($bytes === 0 || $bytes > self::MAX_CARD_BYTES) {
                    ++$this->errors;
                    $deferred->reject(new \RuntimeException('Upstream card image exceeded size limits.', 502));

                    return;
                }

                $rawType = strtolower(trim(explode(';', (string) ($response['contentType'] ?? ''))[0]));
                if ($rawType !== '' && ! str_starts_with($rawType, 'image/')) {
                    ++$this->errors;
                    $deferred->reject(new \RuntimeException('Upstream returned non-image content.', 502));

                    return;
                }

                $contentType = self::detectImageContentType($body, $rawType !== '' ? $rawType : 'image/jpeg');
                $etag = self::makeEtag($spec, $body);
                $this->storeOnDisk($spec, $body);
                $this->putRam(self::cacheKey($spec), $body, $contentType, $etag);
                ++$this->misses;

                $deferred->resolve([
                    'body' => $body,
                    'contentType' => $contentType,
                    'etag' => $etag,
                    'cache' => 'MISS',
                ]);
            },
            function (\Throwable $e) use ($spec, $deferred, $attempt): void {
                if ($attempt === 0) {
                    $this->loop->addTimer(0.25, function () use ($spec, $deferred): void {
                        $this->executeFetch($spec, $deferred, 1);
                    });

                    return;
                }
                --$this->inFlightFetches;
                ++$this->errors;
                $this->pumpFetchQueue();
                $deferred->reject(new \RuntimeException('Upstream card art request failed: '.$e->getMessage(), 502, $e));
            },
        );
    }

    private function scheduleWarmStep(): void
    {
        if ($this->warmScheduled || $this->warmQueue === []) {
            return;
        }
        $this->warmScheduled = true;
        $this->loop->addTimer(0.05, function (): void {
            $this->warmScheduled = false;
            if ($this->warmQueue === []) {
                return;
            }
            // Yield to live player requests when upstream slots are busy.
            if ($this->inFlightFetches >= max(1, $this->maxConcurrency - 1)) {
                $this->scheduleWarmStep();

                return;
            }
            $key = array_key_first($this->warmQueue);
            if ($key === null) {
                return;
            }
            $spec = $this->warmQueue[$key];
            unset($this->warmQueue[$key]);

            $this->get($spec, false)->then(
                function (): void {
                    ++$this->warmDone;
                    $this->scheduleWarmStep();
                },
                function (): void {
                    $this->scheduleWarmStep();
                },
            );
        });
    }

    private function putRam(string $key, string $body, string $contentType, string $etag): void
    {
        $bytes = strlen($body);
        if ($this->maxRamBytes <= 0 || $bytes > $this->maxRamBytes) {
            return;
        }
        if (isset($this->ram[$key])) {
            $this->ramBytes -= $this->ram[$key]['bytes'];
            unset($this->ram[$key]);
        }
        $this->ram[$key] = [
            'body' => $body,
            'contentType' => $contentType,
            'etag' => $etag,
            'bytes' => $bytes,
        ];
        $this->ramBytes += $bytes;

        while ($this->ramBytes > $this->maxRamBytes && count($this->ram) > 1) {
            $oldest = array_key_first($this->ram);
            if ($oldest === null) {
                break;
            }
            $this->ramBytes -= $this->ram[$oldest]['bytes'];
            unset($this->ram[$oldest]);
        }
    }

    /**
     * @param array{size: string, face: string, id: string} $spec
     */
    private function storeOnDisk(array $spec, string $body): void
    {
        $target = $this->diskPath($spec);
        $dir = dirname($target);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }
        $tmp = $target.'.'.bin2hex(random_bytes(6)).'.tmp';
        if (@file_put_contents($tmp, $body) === false) {
            @unlink($tmp);

            return;
        }
        if (! @rename($tmp, $target)) {
            // Windows rename can fail if target appeared concurrently.
            if (! is_file($target)) {
                @copy($tmp, $target);
            }
            @unlink($tmp);
        }

        $this->ensureDiskIndex();
        $this->touchDiskIndex($target, strlen($body));
        $this->trimDisk($target);
    }

    private function ensureDiskIndex(): void
    {
        if ($this->diskIndex !== null) {
            return;
        }
        $this->diskIndex = [];
        $this->diskBytes = 0;
        if (! is_dir($this->cacheDir)) {
            return;
        }

        $found = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->cacheDir, \FilesystemIterator::SKIP_DOTS),
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || ! str_ends_with(strtolower($file->getFilename()), '.webp')) {
                continue;
            }
            $size = (int) $file->getSize();
            $found[] = [$file->getPathname(), $size, (int) $file->getMTime()];
        }
        usort($found, static fn (array $a, array $b): int => $a[2] <=> $b[2]);
        foreach ($found as [$path, $size]) {
            $this->diskIndex[$path] = $size;
            $this->diskBytes += $size;
        }
    }

    private function touchDiskIndex(string $target, int $bytes): void
    {
        if ($this->diskIndex === null) {
            return;
        }
        if (isset($this->diskIndex[$target])) {
            $this->diskBytes -= $this->diskIndex[$target];
            unset($this->diskIndex[$target]);
        }
        $this->diskIndex[$target] = $bytes;
        $this->diskBytes += $bytes;
    }

    private function trimDisk(string $keepPath): void
    {
        if ($this->diskIndex === null || $this->maxDiskBytes <= 0) {
            return;
        }
        foreach (array_keys($this->diskIndex) as $oldest) {
            if ($this->diskBytes <= $this->maxDiskBytes) {
                break;
            }
            if ($oldest === $keepPath) {
                continue;
            }
            if (@unlink($oldest) || ! file_exists($oldest)) {
                $this->diskBytes -= $this->diskIndex[$oldest];
                unset($this->diskIndex[$oldest]);
            }
        }
    }

    /**
     * @param array{size: string, face: string, id: string} $spec
     */
    private static function cacheKey(array $spec): string
    {
        return "{$spec['size']}:{$spec['face']}:{$spec['id']}";
    }

    /**
     * @param array{size: string, face: string, id: string} $spec
     */
    private static function makeEtag(array $spec, string $body): string
    {
        return '"'.substr(hash('sha256', self::cacheKey($spec).':'.$body), 0, 24).'"';
    }

    private static function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed === '*' || $trimmed === $etag || $trimmed === 'W/'.$etag) {
                return true;
            }
        }

        return false;
    }

    private static function detectImageContentType(string $body, string $fallback = 'image/jpeg'): string
    {
        if (strlen($body) >= 2 && $body[0] === "\xFF" && $body[1] === "\xD8") {
            return 'image/jpeg';
        }
        if (strlen($body) >= 12 && substr($body, 0, 4) === 'RIFF' && substr($body, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (strlen($body) >= 8 && substr($body, 0, 8) === "\x89PNG\r\n\x1A\n") {
            return 'image/png';
        }

        return $fallback;
    }
}
