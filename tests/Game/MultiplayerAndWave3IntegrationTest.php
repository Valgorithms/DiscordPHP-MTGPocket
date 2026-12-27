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

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\IR\CardIrCompiler;
use MTGPocket\Game\IR\CardIrStore;
use MTGPocket\Game\Protocol\GameCommandDispatcher;
use MTGPocket\Game\Protocol\GameView;
use MTGPocket\Server\ArenaServer;
use MTGPocket\Server\LoopbackAuth;
use MTGPocket\Server\MatchRoomManager;
use MTGPocket\Server\SessionMint;
use MTGPocket\Storage\SqliteStore;
use PHPUnit\Framework\TestCase;
use React\Http\Message\ServerRequest;

final class MultiplayerAndWave3IntegrationTest extends TestCase
{
    protected function tearDown(): void
    {
        CardDefinition::setIrStore(null);
        GameCommandDispatcher::clearCastingSessions();
    }

    private static function card(string $name, string $type, ?string $cost = null, string $text = '', ?string $power = null, ?string $toughness = null): array
    {
        return array_filter([
            'uuid' => 'uuid-'.strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name)),
            'name' => $name,
            'type' => $type,
            'manaCost' => $cost,
            'text' => $text,
            'power' => $power,
            'toughness' => $toughness,
        ], static fn (mixed $v) => $v !== null);
    }

    public function testFourPlayerCommanderPodTurnOrderApnapEliminationAndGameView(): void
    {
        $mountain = self::card('Mountain', 'Basic Land — Mountain', null, '{T}: Add {R}.');
        $deck = array_fill(0, 40, $mountain);
        $cmdr = self::card('Ragavan, Nimble Pilferer', 'Legendary Creature — Monkey Pirate', '{R}', '', '2', '1');

        $game = Game::startMultiplayer('cmdr-pod-1', [
            ['id' => 'p0', 'name' => 'Alice', 'cards' => $deck, 'commander' => $cmdr],
            ['id' => 'p1', 'name' => 'Bob', 'cards' => $deck, 'commander' => $cmdr],
            ['id' => 'p2', 'name' => 'Carol', 'cards' => $deck, 'commander' => $cmdr],
            ['id' => 'p3', 'name' => 'Dave', 'cards' => $deck, 'commander' => $cmdr],
        ], 'pod-seed-4p', 40);

        $this->assertCount(4, $game->players);
        foreach ($game->players as $seat => $player) {
            $this->assertSame(40, $player->life);
            $game->keep($seat);
        }
        $this->assertSame(Game::PLAYING, $game->stage);

        // Verify GameView projects all 4 players, redacts other 3 hands, and exposes APNAP + opponents.
        $view0 = GameView::forSeat($game, 0, 'cmdr-pod-1');
        $this->assertCount(4, $view0['players']);
        $this->assertArrayHasKey('hand', $view0['players'][0]);
        $this->assertArrayNotHasKey('hand', $view0['players'][1]);
        $this->assertArrayNotHasKey('hand', $view0['players'][2]);
        $this->assertArrayNotHasKey('hand', $view0['players'][3]);
        $this->assertSame([1, 2, 3], $view0['opponents']);
        $this->assertCount(4, $view0['apnapOrder']);

        // Eliminate seat 1; verify Game::seatOrder() and GameView skip eliminated seat 1.
        $game->concede(1);
        $this->assertSame(Game::PLAYING, $game->stage);
        $this->assertTrue($game->players[1]->lost);

        $viewAfter = GameView::forSeat($game, 0, 'cmdr-pod-1');
        $this->assertSame([2, 3], $viewAfter['opponents']);
        $this->assertNotContains(1, $viewAfter['apnapOrder']);
        $this->assertSame(2, $game->seatOrder()->nextActiveSeat(0));
    }

    public function testCompiledCardIrStoreWiredIntoCardDefinitionAndArenaServer(): void
    {
        $tmpDir = sys_get_temp_dir().'/mtgpocket-w3-'.bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);

        try {
            $irStore = CardIrStore::sqlite($tmpDir.'/ir.sqlite', new CardIrCompiler());
            $db = new SqliteStore($tmpDir.'/mtgpocket.sqlite');
            $token = str_repeat('a', 32);
            $auth = new LoopbackAuth($token);
            $sessions = new SessionMint($db, null, 'test-secret-key-at-least-32-bytes-long');
            $rooms = new MatchRoomManager($db, $sessions);
            $server = new ArenaServer($rooms, $auth, $sessions, irStore: $irStore);

            // Runtime CardDefinition::irFor() hits CardIrStore and serves Blood Moon override.
            $bloodMoon = self::card('Blood Moon', 'Enchantment', '{2}{R}', 'Nonbasic lands are Mountains.');
            $ir1 = CardDefinition::irFor($bloodMoon);
            $ir2 = CardDefinition::irFor($bloodMoon);

            $this->assertNotNull($ir1);
            $this->assertSame('config/card-ir-overrides.php#blood-moon', $ir1->overrideSource);
            $this->assertSame($ir1->toArray(), $ir2?->toArray());
            $this->assertSame(1, $irStore->stats()['hits']);

            // Health endpoint reports IR store stats.
            $healthRes = $server->handleRequest(new ServerRequest('GET', 'http://127.0.0.1:45304/internal/v1/health'));
            $health = json_decode((string) $healthRes->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($health['ok']);
            $this->assertSame(1, $health['irStore']['stored']);

            // ArenaServer creates a 4-player Commander match with rulesStrict enabled.
            $createReq = new ServerRequest(
                'POST',
                'http://127.0.0.1:45304/internal/v1/matches/create',
                ['X-Sidecar-Token' => $token, 'Content-Type' => 'application/json'],
                json_encode([
                    'mode' => 'commander',
                    'life' => 40,
                    'rulesStrict' => true,
                    'seats' => [
                        ['id' => 'p0', 'name' => 'Alice'],
                        ['id' => 'p1', 'name' => 'Bob'],
                        ['id' => 'p2', 'name' => 'Carol'],
                        ['id' => 'p3', 'name' => 'Dave'],
                    ],
                ], JSON_THROW_ON_ERROR),
            );
            $createRes = $server->handleRequest($createReq);
            $this->assertSame(201, $createRes->getStatusCode());
            $created = json_decode((string) $createRes->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertCount(4, $created['players']);
            $this->assertSame(40, $created['summary']['players'][0]['life']);
        } finally {
            CardDefinition::setIrStore(null);
            foreach (glob($tmpDir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }

    public function testTransactionalCastingSessionManaWindowAndCr734RollbackOverProtocol(): void
    {
        $mountain = self::card('Mountain', 'Basic Land — Mountain', null, '{T}: Add {R}.');
        $deck = array_fill(0, 40, $mountain);

        $game = Game::start('tx-proto', [
            ['id' => 'p0', 'name' => 'Alice', 'cards' => $deck],
            ['id' => 'p1', 'name' => 'Bob', 'cards' => $deck],
        ], 'seed-tx-proto');
        $game->keep(0);
        $game->keep(1);

        $active = $game->active;
        $opp = $game->opponent($active);
        $land = $game->addCard($active, $mountain, GameObject::BATTLEFIELD);
        $doubleBolt = $game->addCard($active, self::card('Double Bolt', 'Instant', '{R}{R}', 'Double Bolt deals 4 damage to any target.'), GameObject::HAND);

        // 1. Begin transactional cast -> enters CR 601.2g MANA_WINDOW.
        $b = GameCommandDispatcher::dispatch($game, $active, [
            'type' => 'begin_cast',
            'cardId' => $doubleBolt->id,
            'targets' => ["p:{$opp}"],
            'expectedSeq' => $game->eventSeq,
        ], 'tx-proto');
        $this->assertTrue($b['ok']);
        $this->assertSame('MANA_WINDOW', $b['castingSession']['phase']);

        // 2. Tap Mountain for {R} inside MANA_WINDOW.
        $m = GameCommandDispatcher::dispatch($game, $active, [
            'type' => 'cast_mana_ability',
            'objectId' => $land->id,
            'color' => 'R',
            'expectedSeq' => $b['seq'],
        ], 'tx-proto');
        $this->assertTrue($m['ok']);
        $this->assertTrue($game->objects[$land->id]->tapped);
        $this->assertSame(1, $game->players[$active]->manaPool->get('R'));

        // 3. Commit with insufficient mana ({R} < {R}{R}) -> CR 734 full rollback!
        $c = GameCommandDispatcher::dispatch($game, $active, [
            'type' => 'commit_cast',
            'expectedSeq' => $m['seq'],
        ], 'tx-proto');
        $this->assertFalse($c['ok']);
        $this->assertSame('CAST_ROLLED_BACK', $c['error']);
        $this->assertTrue($c['rolledBack']);

        /** @var Game $rolledBack */
        $rolledBack = $c['game'];
        $this->assertFalse($rolledBack->objects[$land->id]->tapped);
        $this->assertSame(0, $rolledBack->players[$active]->manaPool->get('R'));
        $this->assertSame(GameObject::HAND, $rolledBack->objects[$doubleBolt->id]->zone);
    }
}
