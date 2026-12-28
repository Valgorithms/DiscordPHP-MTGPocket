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

use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Protocol\GameCommandDispatcher;
use MTGPocket\Game\Protocol\GameView;
use MTGPocket\Game\Step;

/** One click that passes until something happens. */
final class PassingTest extends GameTestCase
{
    private function send(int $seat, string $type, array $with = []): void
    {
        // As on the server, whose games are saved after each move.
        $this->game = Game::fromArray(json_decode(json_encode($this->game->toArray(), JSON_THROW_ON_ERROR), true));
        $done = GameCommandDispatcher::dispatch($this->game, $seat, ['type' => $type] + $with);
        $this->assertTrue($done['ok'], $done['message'] ?? '');
    }

    /** Alice holds an instant that she could cast at any time, Bob has nothing. */
    private function holding(): int
    {
        $this->newGame(true);
        $this->lands(0, 'Mountain', 1);

        return $this->hand(0, 'Shock');
    }

    public function testOneClickGoesToThePlayersNextTurn(): void
    {
        $this->holding();
        $this->send(0, 'pass');
        $this->assertSame([1, Step::BeginCombat], [$this->game->turn, $this->game->step], 'An ordinary pass is one step.');

        $this->send(0, 'pass_until');
        $this->assertSame(1, $this->game->priority, 'Bob plays his own turn.');
        $this->assertSame([2, Step::PrecombatMain], [$this->game->turn, $this->game->step]);
        $this->assertTrue($this->game->isPassing(0));
        $this->assertTrue(GameView::forSeat($this->game, 0)['players'][0]['passing']);
        $this->assertArrayNotHasKey('passing', GameView::forSeat($this->game, 1)['players'][0], 'Bob is not told.');

        $this->send(1, 'pass_until');
        $this->assertSame([3, Step::PrecombatMain, 0], [$this->game->turn, $this->game->step, $this->game->priority]);
        $this->assertFalse($this->game->isPassing(0));
    }

    public function testItStopsForWhatAnOpponentCasts(): void
    {
        $shock = $this->holding();
        $this->send(0, 'pass_until');
        $this->lands(1, 'Forest', 2);
        $bears = $this->hand(1, 'Grizzly Bears');
        $this->send(1, 'cast', ['cardId' => $bears]);
        $this->assertSame([0, 'priority'], [$this->game->priority, $this->game->decision(0)]);
        $this->assertFalse($this->game->isPassing(0));

        // Once more, and this one is let go.
        $this->send(0, 'pass_until');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bears));
        $this->assertSame(1, $this->game->priority);
        $this->send(1, 'pass_until');
        $this->assertSame(3, $this->game->turn);
        $this->assertSame(GameObject::HAND, $this->zone($shock));
    }

    public function testItStopsWhenAttackedAndForBlocks(): void
    {
        $this->holding();
        $bears = $this->battlefield(1, 'Grizzly Bears');
        $wall = $this->battlefield(0, 'Wall of Stone');
        $this->send(0, 'pass_until');
        $this->send(1, 'pass');
        $this->send(1, 'declare_attackers', ['attackerIds' => [$bears]]);
        $this->assertSame([Step::DeclareAttackers, 0], [$this->game->step, $this->game->priority]);
        $this->send(0, 'pass_until');
        $this->assertSame('block', $this->game->decision(0));
        $this->send(0, 'declare_blockers', ['blocks' => [$wall => $bears]]);
        $this->assertFalse($this->game->isPassing(0), 'A block is a move of their own.');
    }

    public function testItWaitsForAPlayersOwnSpellButKeepsTheirMainPhase(): void
    {
        $this->holding();
        $this->lands(0, 'Mountain', 1);
        $this->lands(1, 'Mountain', 1);
        $this->hand(1, 'Shock');
        $goblin = $this->hand(0, 'Raging Goblin');
        $this->send(0, 'cast', ['cardId' => $goblin]);
        $this->send(0, 'pass_until');
        $this->assertSame(1, $this->game->priority);
        $this->send(1, 'pass');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($goblin));
        $this->assertSame([1, Step::PrecombatMain, 0], [$this->game->turn, $this->game->step, $this->game->priority]);
    }

    public function testItIsAskedAboutAttacksAndCanBeStopped(): void
    {
        $this->holding();
        $giant = $this->battlefield(0, 'Hill Giant');
        $this->game->objects[$giant]->sick = false;
        $this->send(0, 'pass_until');
        $this->assertSame('attack', $this->game->decision(0));
        $this->send(0, 'declare_attackers', ['attackerIds' => []]);
        $this->send(0, 'pass_until');
        $this->assertSame(1, $this->game->priority);
        $this->send(0, 'stop_passing');
        $this->assertFalse($this->game->isPassing(0));
        $this->assertArrayNotHasKey('passing', $this->game->toArray());
        $this->send(1, 'pass');
        $this->assertSame([2, 0], [$this->game->turn, $this->game->priority], 'Every step is asked about again.');
    }

    public function testOnlyWhoeverHasPriorityCanPass(): void
    {
        $this->holding();
        try {
            $this->game->passUntilSomethingHappens(1);
            $this->fail('It is not theirs to pass.');
        } catch (GameException) {
            $this->assertFalse($this->game->isPassing(1));
        }
    }
}
