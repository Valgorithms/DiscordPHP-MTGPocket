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

namespace MTGPocket\Tests\Server;

use MTGPocket\Server\ArenaServer;
use MTGPocket\Server\CardAssetCache;
use MTGPocket\Server\LoopbackAuth;
use MTGPocket\Server\MatchRoomManager;
use MTGPocket\Server\SessionMint;
use MTGPocket\Storage\SqliteStore;
use MTGPocket\Tests\StorageTestCase;
use React\EventLoop\StreamSelectLoop;
use React\Http\Message\ServerRequest;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

final class CardAssetCacheTest extends StorageTestCase
{
    private const string TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef';
    private const string ID_A = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
    private const string ID_B = '11111111-2222-3333-4444-555555555555';

    public function testParsePathAndUpstreamUrlsEnforceStrictAllowlists(): void
    {
        self::assertSame(
            ['size' => 'normal', 'face' => 'front', 'id' => self::ID_A],
            CardAssetCache::parsePath('/api/v1/assets/cards/NORMAL/FRONT/'.strtoupper(self::ID_A).'.webp'),
        );
        self::assertSame(
            ['size' => 'small', 'face' => 'cardback', 'id' => self::ID_A],
            CardAssetCache::parsePath('/mtg/cards/small/cardback/'.self::ID_A.'.jpg'),
        );

        // Traversal & invalid inputs are rejected.
        self::assertNull(CardAssetCache::parsePath('/api/v1/assets/cards/../../etc/passwd'));
        self::assertNull(CardAssetCache::parsePath('/api/v1/assets/cards/huge/front/'.self::ID_A.'.webp'));
        self::assertNull(CardAssetCache::parsePath('/api/v1/assets/cards/small/side/'.self::ID_A.'.webp'));
        self::assertNull(CardAssetCache::parsePath('/api/v1/assets/cards/small/front/not-a-uuid.webp'));
        self::assertNull(CardAssetCache::parsePath('/api/v1/assets/cards/small/front/'.self::ID_A.'.png'));

        $cache = new CardAssetCache($this->directory.DIRECTORY_SEPARATOR.'cards', new StreamSelectLoop());
        self::assertSame(
            'https://cards.scryfall.io/small/front/a/a/'.self::ID_A.'.jpg',
            $cache->upstreamUrl(['size' => 'small', 'face' => 'front', 'id' => self::ID_A]),
        );
        self::assertSame(
            'https://backs.scryfall.io/normal/a/a/'.self::ID_A.'.jpg',
            $cache->upstreamUrl(['size' => 'normal', 'face' => 'cardback', 'id' => self::ID_A]),
        );
    }

    public function testTwoTierCacheDeduplicatesAndPersistsAcrossRestarts(): void
    {
        $loop = new StreamSelectLoop();
        $cacheDir = $this->directory.DIRECTORY_SEPARATOR.'cards';
        $jpeg = "\xFF\xD8\xFF\xE0".str_repeat('A', 200);
        $calls = 0;

        $fetcher = static function (string $url, array $headers) use ($jpeg, &$calls): PromiseInterface {
            ++$calls;
            self::assertStringContainsString('Civ13-MTGPocket-Server', $headers['User-Agent'] ?? '');

            return resolve(['status' => 200, 'contentType' => 'image/jpeg', 'body' => $jpeg]);
        };

        $cache = new CardAssetCache($cacheDir, $loop, $fetcher, minSpacingSeconds: 0.0);
        $spec = ['size' => 'small', 'face' => 'front', 'id' => self::ID_A];

        $results = [];
        $cache->get($spec)->then(static function (array $r) use (&$results): void {
            $results[] = $r;
        });
        $cache->get($spec)->then(static function (array $r) use (&$results): void {
            $results[] = $r;
        });
        $loop->run();

        self::assertSame(1, $calls, 'Concurrent misses must deduplicate into one upstream fetch.');
        self::assertCount(2, $results);
        self::assertSame('MISS', $results[0]['cache']);
        self::assertSame('image/jpeg', $results[0]['contentType']);
        self::assertSame($jpeg, $results[0]['body']);

        // Second lookup hits RAM cache synchronously.
        $ramHit = $cache->getCached($spec);
        self::assertNotNull($ramHit);
        self::assertSame('RAM', $ramHit['cache']);
        self::assertSame(1, $calls);

        // Fresh instance (cold RAM) hits disk cache without calling upstream.
        $restarted = new CardAssetCache($cacheDir, $loop, $fetcher, minSpacingSeconds: 0.0);
        $diskHit = $restarted->getCached($spec);
        self::assertNotNull($diskHit);
        self::assertSame('DISK', $diskHit['cache']);
        self::assertSame($jpeg, $diskHit['body']);
        self::assertSame(1, $calls);
    }

    public function testTransientUpstream429RetriesOnceAndSucceeds(): void
    {
        $loop = new StreamSelectLoop();
        $jpeg = "\xFF\xD8\xFF\xE0".str_repeat('B', 64);
        $attempts = 0;

        $fetcher = static function () use (&$attempts, $jpeg): PromiseInterface {
            ++$attempts;
            if ($attempts === 1) {
                return resolve(['status' => 429, 'contentType' => 'application/json', 'body' => '{"error":"rate_limited"}']);
            }

            return resolve(['status' => 200, 'contentType' => 'image/jpeg', 'body' => $jpeg]);
        };

        $cache = new CardAssetCache($this->directory.DIRECTORY_SEPARATOR.'cards', $loop, $fetcher, minSpacingSeconds: 0.0);
        $got = null;
        $cache->get(['size' => 'small', 'face' => 'front', 'id' => self::ID_B])->then(static function (array $r) use (&$got): void {
            $got = $r;
        });
        $loop->run();

        self::assertSame(2, $attempts);
        self::assertNotNull($got);
        self::assertSame($jpeg, $got['body']);
    }

    public function testLoopbackChunkedStreamingEtag304HeadAndMatchPrewarm(): void
    {
        $loop = new StreamSelectLoop();
        $cacheDir = $this->directory.DIRECTORY_SEPARATOR.'cards';
        // Larger than STREAM_CHUNK_BYTES (16 KB) so multi-chunk streaming is exercised.
        $jpeg = "\xFF\xD8\xFF\xE0".str_repeat('Z', 40_000);
        $fetchedUrls = [];

        $fetcher = static function (string $url) use ($jpeg, &$fetchedUrls): PromiseInterface {
            $fetchedUrls[] = $url;

            return resolve(['status' => 200, 'contentType' => 'image/jpeg', 'body' => $jpeg]);
        };

        $assets = new CardAssetCache($cacheDir, $loop, $fetcher, minSpacingSeconds: 0.0);
        $store = new SqliteStore($this->directory.DIRECTORY_SEPARATOR.'arena.sqlite');
        $auth = new LoopbackAuth(self::TOKEN);
        $sessions = new SessionMint($store, null, str_repeat('k', 32), 60);
        $rooms = new MatchRoomManager($store, $sessions, null, null, null, null, $assets);
        $server = new ArenaServer($rooms, $auth, $sessions, '127.0.0.1', 0, $loop, null, null, $assets);

        // Creating a match automatically enqueues its deck cards for pre-warming.
        $rooms->createMatch([
            'practice' => true,
            'seats' => [['id' => 'alice', 'name' => 'Alice']],
        ]);
        self::assertGreaterThan(0, $assets->stats()['warmQueued']);

        // Health reports asset stats when enabled.
        $health = json_decode((string) $server->handleRequest(new ServerRequest('GET', '/internal/v1/health'))->getBody(), true);
        self::assertTrue($health['ok']);
        self::assertArrayHasKey('assets', $health);

        // POST /api/v1/assets/warm requires auth and enqueues specs.
        $unauthWarm = $server->handleRequest(new ServerRequest('POST', '/api/v1/assets/warm', [], '{}'));
        self::assertSame(401, $unauthWarm->getStatusCode());
        $warmResp = $server->handleRequest(new ServerRequest(
            'POST',
            '/api/v1/assets/warm',
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode(['specs' => [['size' => 'normal', 'face' => 'front', 'id' => self::ID_A]]], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(200, $warmResp->getStatusCode());
        self::assertSame(1, json_decode((string) $warmResp->getBody(), true)['queued']);

        // Exercise live loopback TCP chunked streaming: MISS -> RAM -> 304 -> HEAD.
        $address = $server->listen();
        $parsed = parse_url($address);
        $port = (int) ($parsed['port'] ?? 0);
        self::assertGreaterThan(0, $port);

        $rawHttp = function (string $req) use ($loop, $port): string {
            $connector = new \React\Socket\Connector(['dns' => false], $loop);
            $out = '';
            $connector->connect("127.0.0.1:{$port}")->then(static function (\React\Socket\ConnectionInterface $c) use ($req, &$out, $loop): void {
                $c->on('data', static function (string $chunk) use (&$out): void {
                    $out .= $chunk;
                });
                $c->on('close', static function () use ($loop): void {
                    $loop->stop();
                });
                $c->write($req);
            });
            $loop->addTimer(3.0, static function () use ($loop): void {
                $loop->stop();
            });
            $loop->run();

            return $out;
        };

        $path = '/api/v1/assets/cards/small/front/'.self::ID_B.'.webp';
        $missRaw = $rawHttp("GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
        [$missHeaders, $missBody] = explode("\r\n\r\n", $missRaw, 2);
        self::assertStringContainsString('HTTP/1.1 200 OK', $missHeaders);
        self::assertStringContainsString('X-Cache: MISS', $missHeaders);
        self::assertStringContainsString('Content-Type: image/jpeg', $missHeaders);
        self::assertSame($jpeg, $missBody);

        self::assertSame(1, preg_match('/^ETag:\s*(.+)$/mi', $missHeaders, $etagMatch));
        $etag = trim($etagMatch[1]);

        $ramRaw = $rawHttp("GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
        [$ramHeaders, $ramBody] = explode("\r\n\r\n", $ramRaw, 2);
        self::assertStringContainsString('X-Cache: RAM', $ramHeaders);
        self::assertSame($jpeg, $ramBody);

        $notModRaw = $rawHttp("GET {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\nIf-None-Match: {$etag}\r\n\r\n");
        self::assertStringContainsString('HTTP/1.1 304 Not Modified', $notModRaw);

        $headRaw = $rawHttp("HEAD {$path} HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
        [$headHeaders, $headBody] = explode("\r\n\r\n", $headRaw, 2);
        self::assertStringContainsString('HTTP/1.1 200 OK', $headHeaders);
        self::assertSame('', $headBody);

        $server->close();
    }

    public function testDefaultWarmSpecsCoverStartersBasicLandsAndLooks(): void
    {
        $looksPath = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'config'.DIRECTORY_SEPARATOR.'looks.php';
        $specs = CardAssetCache::defaultWarmSpecs($looksPath);
        self::assertGreaterThan(50, count($specs));

        $ids = array_column($specs, 'id');
        // Classic cardback + Plains + Raging Goblin
        self::assertContains(CardAssetCache::CLASSIC_BACK_ID, $ids);
        self::assertContains('40e211fe-e843-4d05-a97d-b208b616179a', $ids);
        self::assertContains('3ee34158-867f-4685-8f2b-af9469b628c3', $ids);
    }
}
