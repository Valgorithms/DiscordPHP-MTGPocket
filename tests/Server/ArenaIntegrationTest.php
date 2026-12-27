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

use MTGPocket\Game\Protocol\GameCommandDispatcher;
use MTGPocket\Game\Protocol\GameEvent;
use MTGPocket\Game\Protocol\GameView;
use MTGPocket\Server\ArenaServer;
use MTGPocket\Server\LoopbackAuth;
use MTGPocket\Server\MatchRoomManager;
use MTGPocket\Server\SessionMint;
use MTGPocket\Server\VerifierClient;
use MTGPocket\Storage\SqliteStore;
use MTGPocket\Tests\StorageTestCase;
use React\Http\Message\ServerRequest;

/**
 * End-to-end Wave 1 integration test exercising ArenaServer + MatchRoomManager
 * + DefaultProtocolAdapter + real GameView::forSeat() + GameEvent +
 * GameCommandDispatcher + SqliteStore across a real turn.
 */
final class ArenaIntegrationTest extends StorageTestCase
{
    private const string TOKEN = 'fedcba9876543210fedcba9876543210fedcba9876543210';

    public function testEndToEndRealTurnWithProtocolAndSqlitePersistence(): void
    {
        self::assertTrue(class_exists(GameView::class));
        self::assertTrue(class_exists(GameEvent::class));
        self::assertTrue(class_exists(GameCommandDispatcher::class));

        $dbPath = $this->directory.DIRECTORY_SEPARATOR.'integration.sqlite';
        $store = new SqliteStore($dbPath);
        $verifier = new VerifierClient(static fn (): array => [
            'http_status' => 200,
            'json' => json_encode([
                ['ss13' => 'alice', 'discord' => '111111111111111111'],
                ['ss13' => 'bob', 'discord' => '222222222222222222'],
            ], JSON_THROW_ON_ERROR),
        ]);
        $auth = new LoopbackAuth(self::TOKEN);
        $sessions = new SessionMint($store, $verifier, str_repeat('s', 32), 60);
        $rooms = new MatchRoomManager($store, $sessions);
        $server = new ArenaServer($rooms, $auth, $sessions);

        // Mint sessions for Alice and Bob via loopback auth.
        $aliceSession = json_decode((string) $server->handleRequest(new ServerRequest(
            'POST',
            '/internal/v1/sessions/mint',
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode(['ckey' => 'alice', 'tableId' => 'arena-1'], JSON_THROW_ON_ERROR),
        ))->getBody(), true);
        $bobSession = json_decode((string) $server->handleRequest(new ServerRequest(
            'POST',
            '/internal/v1/sessions/mint',
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode(['ckey' => 'bob', 'tableId' => 'arena-1'], JSON_THROW_ON_ERROR),
        ))->getBody(), true);

        $mountain = [
            'uuid' => 'uuid-mountain',
            'name' => 'Mountain',
            'manaCost' => null,
            'types' => ['Land'],
            'supertypes' => ['Basic'],
            'subtypes' => ['Mountain'],
            'colors' => [],
            'text' => '',
            'scryfallId' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',
        ];
        $bolt = [
            'uuid' => 'uuid-bolt',
            'name' => 'Lightning Bolt',
            'manaCost' => '{R}',
            'types' => ['Instant'],
            'supertypes' => [],
            'subtypes' => [],
            'colors' => ['R'],
            'text' => 'Lightning Bolt deals 3 damage to any target.',
            'scryfallId' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
        ];

        $deck = [...array_fill(0, 20, $mountain), ...array_fill(0, 20, $bolt)];

        $createResp = $server->handleRequest(new ServerRequest(
            'POST',
            '/internal/v1/matches/create',
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode([
                'mode' => 'casual',
                'tableId' => 'arena-1',
                'seats' => [
                    ['account_id' => $aliceSession['account_id'], 'name' => 'Alice', 'cards' => $deck],
                    ['account_id' => $bobSession['account_id'], 'name' => 'Bob', 'cards' => $deck],
                ],
            ], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(201, $createResp->getStatusCode(), (string) $createResp->getBody());
        $created = json_decode((string) $createResp->getBody(), true);
        $matchId = $created['matchId'];
        $seq = (int) $created['seq'];

        // Subscribe Bob and Spectator to verify fog-of-war redaction on live broadcasts.
        $bobUpdates = [];
        $specUpdates = [];
        $bobSub = $rooms->subscribe($matchId, $bobSession['account_id'], static function (array $msg) use (&$bobUpdates): void {
            $bobUpdates[] = $msg;
        });
        $specSub = $rooms->subscribe($matchId, null, static function (array $msg) use (&$specUpdates): void {
            $specUpdates[] = $msg;
        });

        // Both players keep opening hands.
        $keepAlice = $server->handleRequest(new ServerRequest(
            'POST',
            "/internal/v1/matches/{$matchId}/command",
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode(['playerId' => $aliceSession['account_id'], 'type' => 'keep', 'expectedSeq' => $seq], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(200, $keepAlice->getStatusCode(), (string) $keepAlice->getBody());
        $seq = (int) json_decode((string) $keepAlice->getBody(), true)['seq'];

        $keepBob = $server->handleRequest(new ServerRequest(
            'POST',
            "/internal/v1/matches/{$matchId}/command",
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode(['playerId' => $bobSession['account_id'], 'type' => 'keep', 'expectedSeq' => $seq], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(200, $keepBob->getStatusCode(), (string) $keepBob->getBody());
        $afterKeep = json_decode((string) $keepBob->getBody(), true);
        $seq = (int) $afterKeep['seq'];
        self::assertSame('playing', $afterKeep['view']['stage']);
        self::assertNotEmpty($afterKeep['events']);

        // Determine active seat and fetch active player's redacted GameView.
        $activeSeat = (int) $afterKeep['view']['activeSeat'];
        $activePlayerId = $activeSeat === 0 ? $aliceSession['account_id'] : $bobSession['account_id'];
        $otherSeat = 1 - $activeSeat;
        $otherPlayerId = $otherSeat === 0 ? $aliceSession['account_id'] : $bobSession['account_id'];

        $viewResp = $server->handleRequest(
            (new ServerRequest('GET', "/api/v1/matches/{$matchId}/view", ['X-Sidecar-Token' => self::TOKEN]))
                ->withQueryParams(['playerId' => $activePlayerId])
        );
        self::assertSame(200, $viewResp->getStatusCode());
        $view = json_decode((string) $viewResp->getBody(), true);
        self::assertSame(1, $view['protocolVersion']);
        self::assertSame($matchId, $view['matchId']);
        self::assertArrayHasKey('hand', $view['players'][$activeSeat]);
        self::assertArrayNotHasKey('hand', $view['players'][$otherSeat]);
        self::assertArrayNotHasKey('seed', $view);

        // Play a Mountain from hand.
        $mountainObj = null;
        $boltObj = null;
        foreach ($view['players'][$activeSeat]['hand'] as $card) {
            if ($card['name'] === 'Mountain' && $mountainObj === null) {
                $mountainObj = $card['id'];
            }
            if ($card['name'] === 'Lightning Bolt' && $boltObj === null) {
                $boltObj = $card['id'];
            }
        }
        self::assertNotNull($mountainObj, 'Expected a Mountain in active player hand');

        $playLand = $server->handleRequest(new ServerRequest(
            'POST',
            "/internal/v1/matches/{$matchId}/command",
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode([
                'playerId' => $activePlayerId,
                'type' => 'play_land',
                'cardId' => $mountainObj,
                'expectedSeq' => $seq,
            ], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(200, $playLand->getStatusCode(), (string) $playLand->getBody());
        $afterLand = json_decode((string) $playLand->getBody(), true);
        $seq = (int) $afterLand['seq'];
        self::assertNotEmpty($afterLand['view']['battlefield']);

        // Verify stale expectedSeq returns 409 Conflict via GameCommandDispatcher.
        $staleResp = $server->handleRequest(new ServerRequest(
            'POST',
            "/internal/v1/matches/{$matchId}/command",
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode([
                'playerId' => $activePlayerId,
                'type' => 'pass',
                'expectedSeq' => 0,
            ], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(409, $staleResp->getStatusCode());

        // Cast Lightning Bolt at opponent if in hand, then pass priority.
        if ($boltObj !== null) {
            $castResp = $server->handleRequest(new ServerRequest(
                'POST',
                "/internal/v1/matches/{$matchId}/command",
                ['X-Sidecar-Token' => self::TOKEN],
                json_encode([
                    'playerId' => $activePlayerId,
                    'type' => 'cast',
                    'cardId' => $boltObj,
                    'targets' => ["p:{$otherSeat}"],
                    'expectedSeq' => $seq,
                ], JSON_THROW_ON_ERROR),
            ));
            self::assertSame(200, $castResp->getStatusCode(), (string) $castResp->getBody());
            $afterCast = json_decode((string) $castResp->getBody(), true);
            $seq = (int) $afterCast['seq'];
            self::assertSame(17, $afterCast['view']['players'][$otherSeat]['life']);
            self::assertNotEmpty($afterCast['events']);
        }

        // Pass priority.
        $passResp = $server->handleRequest(new ServerRequest(
            'POST',
            "/internal/v1/matches/{$matchId}/command",
            ['X-Sidecar-Token' => self::TOKEN],
            json_encode([
                'playerId' => $activePlayerId,
                'type' => 'pass',
                'expectedSeq' => $seq,
            ], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(200, $passResp->getStatusCode(), (string) $passResp->getBody());
        $afterPass = json_decode((string) $passResp->getBody(), true);
        $seq = (int) $afterPass['seq'];

        // Verify spectator broadcast never received either player's hand.
        $lastSpec = $specUpdates[count($specUpdates) - 1]['view'];
        self::assertNull($lastSpec['viewerSeat']);
        self::assertArrayNotHasKey('hand', $lastSpec['players'][0]);
        self::assertArrayNotHasKey('hand', $lastSpec['players'][1]);

        // Reload match from fresh MatchRoomManager + SqliteStore to prove persistence & replay.
        $reloadedRooms = new MatchRoomManager(new SqliteStore($dbPath), $sessions);
        $reloadedReplay = $reloadedRooms->replay($matchId);
        self::assertSame($seq, $reloadedReplay['seq']);
        self::assertNotEmpty($reloadedReplay['transcript']);
        self::assertNotEmpty($reloadedReplay['events']);

        $reloadedSummary = $reloadedRooms->summary($matchId);
        self::assertSame('arena-1', $reloadedSummary['tableId']);
        self::assertSame($seq, $reloadedSummary['seq']);

        $rooms->unsubscribe($matchId, $bobSub);
        $rooms->unsubscribe($matchId, $specSub);
    }
}
