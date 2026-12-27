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
use MTGPocket\Server\LoopbackAuth;
use MTGPocket\Server\MatchRoomManager;
use MTGPocket\Server\SessionMint;
use MTGPocket\Server\VerifierClient;
use MTGPocket\Server\WsFrameCodec;
use MTGPocket\Storage\SqliteStore;
use MTGPocket\Tests\StorageTestCase;
use React\Http\Message\ServerRequest;

final class ArenaServerTest extends StorageTestCase
{
    private const string TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef';

    private function makeStack(?VerifierClient $verifier = null, ?callable $clock = null): array
    {
        $store = new SqliteStore($this->directory.DIRECTORY_SEPARATOR.'arena.sqlite');
        $auth = new LoopbackAuth(self::TOKEN);
        $sessions = new SessionMint($store, $verifier, str_repeat('k', 32), 60, $clock);
        $rooms = new MatchRoomManager($store, $sessions, null, $clock);
        $server = new ArenaServer($rooms, $auth, $sessions);

        return [$store, $auth, $sessions, $rooms, $server];
    }

    public function testHealthAndLoopbackAuthEnforcement(): void
    {
        [, , , , $server] = $this->makeStack();

        $health = $server->handleRequest(new ServerRequest('GET', '/internal/v1/health'));
        self::assertSame(200, $health->getStatusCode());
        self::assertSame(['ok' => true, 'service' => 'mtgpocket'], json_decode((string) $health->getBody(), true));

        $unauth = $server->handleRequest(new ServerRequest('POST', '/internal/v1/sessions/mint', [], '{"ckey":"alice"}'));
        self::assertSame(401, $unauth->getStatusCode());

        $bad = $server->handleRequest(new ServerRequest('POST', '/internal/v1/sessions/mint', ['X-Sidecar-Token' => 'wrong'], '{"ckey":"alice"}'));
        self::assertSame(401, $bad->getStatusCode());
    }

    public function testVerifierClientFailClosedAndSessionMintLinking(): void
    {
        $now = 1_700_000_000;
        $verifier = new VerifierClient(static fn (): array => [
            'http_status' => 200,
            'json' => json_encode([
                ['ss13' => 'aliceckey', 'discord' => '111111111111111111'],
                ['ss13' => 'bobckey', 'discord' => '222222222222222222'],
            ], JSON_THROW_ON_ERROR),
        ]);
        [$store, , $sessions, , $server] = $this->makeStack($verifier, static function () use (&$now): int {
            return $now;
        });

        // Verified BYOND ckey resolves to shared Discord account (sandboxed=false).
        $resp = $server->handleRequest(new ServerRequest(
            'POST',
            '/internal/v1/sessions/mint',
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode(['ckey' => 'Alice_Ckey', 'tableId' => 'tavern-1'], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(200, $resp->getStatusCode());
        $minted = json_decode((string) $resp->getBody(), true);
        self::assertFalse($minted['sandboxed']);
        self::assertSame('aliceckey', $minted['ckey']);
        self::assertSame('111111111111111111', $minted['discord_id']);
        self::assertSame('tavern-1', $minted['table_id']);
        self::assertSame($minted['account_id'], $store->findAccountByIdentity('discord', '111111111111111111'));
        self::assertSame($minted['account_id'], $store->findAccountByIdentity('byond_ckey', 'aliceckey'));

        // Ticket is single-use.
        $consumed = $sessions->consume($minted['token']);
        self::assertNotNull($consumed);
        self::assertSame($minted['account_id'], $consumed['account_id']);
        self::assertNull($sessions->consume($minted['token']));

        // Guest ckey is sandboxed.
        $guestResp = $server->handleRequest(new ServerRequest(
            'POST',
            '/internal/v1/sessions/mint',
            ['Authorization' => 'Bearer '.self::TOKEN],
            json_encode(['ckey' => 'Guest-42'], JSON_THROW_ON_ERROR),
        ));
        $guest = json_decode((string) $guestResp->getBody(), true);
        self::assertTrue($guest['sandboxed']);

        // Expired ticket is rejected.
        $now += 61;
        self::assertNull($sessions->consume($guest['token']));
    }

    public function testVerifierClientRejectsOutageAndDuplicates(): void
    {
        $down = new VerifierClient(static fn (): array => ['http_status' => 503, 'json' => '']);
        try {
            $down->discordForCkey('alice');
            self::fail('Expected RuntimeException on 503');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('unavailable', $e->getMessage());
        }

        $dup = new VerifierClient(static fn (): array => [
            'http_status' => 200,
            'json' => json_encode([
                ['ss13' => 'alice', 'discord' => '111111111111111111'],
                ['ss13' => 'bob', 'discord' => '111111111111111111'],
            ], JSON_THROW_ON_ERROR),
        ]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Ambiguous duplicate');
        $dup->discordForCkey('alice');
    }

    public function testFullMatchLifecycleFogOfWarAndWebsocketBroadcast(): void
    {
        [, , , $rooms, $server] = $this->makeStack();

        $create = $server->handleRequest(new ServerRequest(
            'POST',
            '/internal/v1/matches/create',
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode([
                'mode' => 'casual',
                'tableId' => 'civ-table-7',
                'seats' => [
                    ['id' => 'p-alice', 'name' => 'Alice'],
                    ['id' => 'p-bob', 'name' => 'Bob'],
                ],
            ], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(201, $create->getStatusCode());
        $created = json_decode((string) $create->getBody(), true);
        $matchId = $created['matchId'];

        // Fog-of-war view redaction: Alice sees only her hand, Spectator sees neither.
        $aliceViewResp = $server->handleRequest(
            (new ServerRequest('GET', "/api/v1/matches/{$matchId}/view", ['X-Sidecar-Token' => self::TOKEN]))
                ->withQueryParams(['playerId' => 'p-alice'])
        );
        self::assertSame(200, $aliceViewResp->getStatusCode(), (string) $aliceViewResp->getBody());
        $aliceView = json_decode((string) $aliceViewResp->getBody(), true);
        self::assertArrayHasKey('hand', $aliceView['players'][0]);
        self::assertArrayNotHasKey('hand', $aliceView['players'][1]);
        self::assertCount(7, $aliceView['players'][0]['hand']);

        $specViewResp = $server->handleRequest(new ServerRequest('GET', "/api/v1/matches/{$matchId}/view"));
        $specView = json_decode((string) $specViewResp->getBody(), true);
        self::assertNull($specView['viewerSeat']);
        self::assertArrayNotHasKey('hand', $specView['players'][0]);
        self::assertArrayNotHasKey('hand', $specView['players'][1]);

        // Subscribe a listener and dispatch keep commands.
        $received = [];
        $subId = $rooms->subscribe($matchId, 'p-bob', static function (array $msg) use (&$received): void {
            $received[] = $msg;
        });
        self::assertCount(1, $received);
        self::assertSame('snapshot', $received[0]['type']);

        $cmd = $server->handleRequest(new ServerRequest(
            'POST',
            "/internal/v1/matches/{$matchId}/command",
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode(['playerId' => 'p-alice', 'type' => 'keep', 'expectedSeq' => $created['seq']], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(200, $cmd->getStatusCode(), (string) $cmd->getBody());
        self::assertCount(2, $received);
        self::assertSame('update', $received[1]['type']);
        self::assertArrayNotHasKey('hand', $received[1]['view']['players'][0]);
        self::assertArrayHasKey('hand', $received[1]['view']['players'][1]);

        // Stale sequence returns 409 Conflict.
        $stale = $server->handleRequest(new ServerRequest(
            'POST',
            "/internal/v1/matches/{$matchId}/command",
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode(['playerId' => 'p-bob', 'type' => 'keep', 'expectedSeq' => -1], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(409, $stale->getStatusCode());

        // Summary & Replay endpoints.
        $summary = $server->handleRequest(new ServerRequest('GET', "/internal/v1/matches/{$matchId}/summary", ['X-Sidecar-Token' => self::TOKEN]));
        self::assertSame(200, $summary->getStatusCode());
        self::assertSame('civ-table-7', json_decode((string) $summary->getBody(), true)['tableId']);

        $replay = $server->handleRequest(new ServerRequest('GET', "/internal/v1/matches/{$matchId}/replay", ['X-Sidecar-Token' => self::TOKEN]));
        self::assertSame(200, $replay->getStatusCode());
        $replayData = json_decode((string) $replay->getBody(), true);
        self::assertNotEmpty($replayData['transcript']);
        self::assertNotEmpty($replayData['events']);

        $rooms->unsubscribe($matchId, $subId);
    }

    public function testWsFrameCodecRoundTrip(): void
    {
        self::assertSame('s3pPLMBiTxaQ9kYGzzhZRbK+xOo=', WsFrameCodec::computeAcceptKey('dGhlIHNhbXBsZSBub25jZQ=='));
        $encoded = WsFrameCodec::encodeFrame('{"type":"pass"}');
        $buf = $encoded;
        $frames = WsFrameCodec::decodeFrames($buf);
        self::assertSame('', $buf);
        self::assertCount(1, $frames);
        self::assertSame(0x1, $frames[0]['opcode']);
        self::assertSame('{"type":"pass"}', $frames[0]['payload']);
    }
}
