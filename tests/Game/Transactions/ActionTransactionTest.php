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

namespace MTGPocket\Tests\Game\Transactions;

use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Transactions\ActionTransaction;
use MTGPocket\Game\Transactions\CastingSession;
use PHPUnit\Framework\TestCase;

final class ActionTransactionTest extends TestCase
{
    private static function card(string $name, string $type, ?string $cost = null, string $text = ''): array
    {
        return array_filter([
            'uuid' => 'uuid-'.strtolower(str_replace(' ', '-', $name)),
            'name' => $name,
            'type' => $type,
            'manaCost' => $cost,
            'text' => $text,
        ], static fn (mixed $v) => $v !== null);
    }

    private static function startGame(): Game
    {
        $mountain = self::card('Mountain', 'Basic Land — Mountain', null, '{T}: Add {R}.');
        $deck = array_fill(0, 40, $mountain);

        $game = Game::start('tx-match', [
            ['id' => 'p0', 'name' => 'Alice', 'cards' => $deck],
            ['id' => 'p1', 'name' => 'Bob', 'cards' => $deck],
        ], 'seed-tx-1');
        $game->keep(0);
        $game->keep(1);

        return $game;
    }

    public function testActionTransactionRollbackRestoresFullAuthoritativeState(): void
    {
        $game = self::startGame();
        $active = $game->active;
        $land = $game->addCard($active, self::card('Mountain', 'Basic Land — Mountain', null, '{T}: Add {R}.'), GameObject::BATTLEFIELD);

        $beforeLife = $game->players[$active]->life;
        $result = ActionTransaction::run($game, static function (Game $g) use ($active, $land): void {
            $g->objects[$land->id]->tapped = true;
            $g->players[$active]->manaPool->add('R', 1);
            $g->players[$active]->life -= 5;
            throw new GameException('Simulated illegal payment midway through action.');
        });

        $this->assertFalse($result['ok']);
        $this->assertSame('Simulated illegal payment midway through action.', $result['error']);

        $restored = $result['game'];
        $this->assertFalse($restored->objects[$land->id]->tapped);
        $this->assertSame(0, $restored->players[$active]->manaPool->get('R'));
        $this->assertSame($beforeLife, $restored->players[$active]->life);
    }

    public function testCastingSessionManaWindowAndCommit(): void
    {
        $game = self::startGame();
        $active = $game->active;
        $opp = $game->opponent($active);

        $land = $game->addCard($active, self::card('Mountain', 'Basic Land — Mountain', null, '{T}: Add {R}.'), GameObject::BATTLEFIELD);
        $bolt = $game->addCard($active, self::card('Lightning Bolt', 'Instant', '{R}', 'Lightning Bolt deals 3 damage to any target.'), GameObject::HAND);

        $session = CastingSession::announce($game, $active, $bolt->id)
            ->chooseModes([], 0)
            ->chooseTargets(["p:{$opp}"])
            ->chooseDivisions([])
            ->openManaWindow()
            ->activateManaAbility($land->id, null, 'R');

        $this->assertSame(CastingSession::MANA_WINDOW, $session->phase());
        $this->assertTrue($game->objects[$land->id]->tapped);
        $this->assertSame(1, $game->players[$active]->manaPool->get('R'));

        $committed = $session->payAndCommit();
        $this->assertTrue($committed);
        $this->assertSame(CastingSession::COMMITTED, $session->phase());
        $this->assertTrue($session->game()->objects[$land->id]->tapped);
        $this->assertSame(0, $session->game()->players[$active]->manaPool->get('R'));
        $this->assertSame(17, $session->game()->players[$opp]->life);
        $this->assertSame(GameObject::GRAVEYARD, $session->game()->objects[$bolt->id]->zone);
    }

    public function testCastingSessionCr734RollbackOnUnpayableCostOrCancel(): void
    {
        $game = self::startGame();
        $active = $game->active;
        $opp = $game->opponent($active);

        $land = $game->addCard($active, self::card('Mountain', 'Basic Land — Mountain', null, '{T}: Add {R}.'), GameObject::BATTLEFIELD);
        $expensive = $game->addCard($active, self::card('Double Bolt', 'Instant', '{R}{R}', 'Double Bolt deals 4 damage to any target.'), GameObject::HAND);

        // Attempt to cast {R}{R} with only one Mountain tapped during CR 601.2g mana window.
        $session = CastingSession::announce($game, $active, $expensive->id)
            ->chooseTargets(["p:{$opp}"])
            ->openManaWindow()
            ->activateManaAbility($land->id, null, 'R');

        $this->assertTrue($game->objects[$land->id]->tapped);
        $this->assertSame(1, $game->players[$active]->manaPool->get('R'));

        $committed = $session->payAndCommit();
        $this->assertFalse($committed);
        $this->assertSame(CastingSession::ROLLED_BACK, $session->phase());
        $this->assertNotNull($session->rollbackReason());

        // CR 734: Mountain is untapped again, mana pool is 0, card remains in hand.
        $rolledBack = $session->game();
        $this->assertFalse($rolledBack->objects[$land->id]->tapped);
        $this->assertSame(0, $rolledBack->players[$active]->manaPool->get('R'));
        $this->assertSame(GameObject::HAND, $rolledBack->objects[$expensive->id]->zone);
        $this->assertSame([], $rolledBack->stack);

        // Explicit player cancel also rewinds mana abilities cleanly.
        $session2 = CastingSession::announce($rolledBack, $active, $expensive->id)
            ->openManaWindow()
            ->activateManaAbility($land->id, null, 'R');
        $cancelled = $session2->cancel();
        $this->assertSame(CastingSession::ROLLED_BACK, $session2->phase());
        $this->assertFalse($cancelled->objects[$land->id]->tapped);
        $this->assertSame(0, $cancelled->players[$active]->manaPool->get('R'));
    }
}
