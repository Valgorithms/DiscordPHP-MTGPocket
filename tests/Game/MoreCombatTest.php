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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Additional combat phases that come only once, or only for some.
 *
 * @covers \MTGPocket\Game\Turns
 * @covers \MTGPocket\Game\TurnText
 */
final class MoreCombatTest extends CopyTestCase
{
    private function object(int $id): GameObject
    {
        return $this->game->objects[$id];
    }

    private function attack(int ...$ids): void
    {
        foreach ($ids as $id) {
            $this->object($id)->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->restore();
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    /** Whether there is another combat phase after this one. */
    private function againThisTurn(): bool
    {
        $turn = $this->game->turn;
        do {
            $before = $this->game->step;
            $this->game->pass($this->game->priority);
        } while ($this->game->turn === $turn && ($this->game->step === $before || $this->game->step !== Step::DeclareAttackers));

        return $this->game->turn === $turn;
    }

    /** Raiyuu, Storm's Edge. */
    public function testOnlyInTheFirstCombatPhase(): void
    {
        $this->made(0, 'Enchantment', "Whenever a Samurai or Warrior you control attacks alone, untap it. If it's the first combat phase of the turn, there is an additional combat phase after this phase.");
        $id = $this->bear(0, 'Samurai', '', ['power' => '1'], 'Creature — Human Samurai');
        $this->attack($id);
        $this->assertFalse($this->object($id)->tapped);
        $this->assertTrue($this->againThisTurn());
        $this->game->declareAttackers(0, [$id]);
        $this->settle();
        $this->assertFalse($this->object($id)->tapped);
        $this->assertFalse($this->againThisTurn());
    }

    /** Bumi, Unleashed. */
    public function testOnlyLandCreaturesCanAttack(): void
    {
        $id = $this->bear(0, 'Bumi', 'Whenever Bumi deals combat damage to a player, untap all lands you control. After this phase, there is an additional combat phase. Only land creatures can attack during that combat phase.', ['power' => '1']);
        $land = $this->bear(0, 'Land', '', [], 'Land Creature — Forest Dryad');
        $this->object($land)->sick = false;
        $this->attack($id);
        $this->object($id)->tapped = false;
        $this->assertTrue($this->againThisTurn());
        $this->restore();
        $this->assertSame([$land], $this->game->attackCandidates());
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->assertSame([$id, $land], $this->game->attackCandidates());
    }

    /** Combat Celebrant: exerted, it can't be again this turn. */
    public function testExertsOnlyOnceEachTurn(): void
    {
        $id = $this->bear(0, 'Celebrant', "Vigilance\nIf this creature hasn't been exerted this turn, you may exert it as it attacks. When you do, untap all other creatures you control and after this phase, there is an additional combat phase.", ['power' => '1']);
        $other = $this->bear(0);
        $this->object($other)->tapped = true;
        $this->attack($id);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertFalse($this->object($other)->tapped);
        $this->assertTrue($this->object($id)->frozen);
        $this->assertTrue($this->againThisTurn());
        $this->game->declareAttackers(0, [$id]);
        $this->settle();
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertFalse($this->againThisTurn());
    }

    /** Desert Were-Worm: the first attack with that much power, not the first attack. */
    public function testTheFirstAttackWithSoMuchPower(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you attack with creatures with total power 12 or greater for the first time each turn, untap all attacking creatures. After this phase, there is an additional combat phase.');
        [$large, $small] = [$this->bear(0, 'Large', '', ['power' => '8']), $this->bear(0, 'Small', '', ['power' => '4'])];
        $this->game->players[1]->life = 99;
        $this->attack($large);
        $this->assertTrue($this->object($large)->tapped, 'Only 8.');
        $this->assertFalse($this->againThisTurn());
        $this->passUntil(Step::Upkeep, 3);
        $this->attack($large, $small);
        $this->assertFalse($this->object($large)->tapped);
        $this->assertTrue($this->againThisTurn());
        $this->game->declareAttackers(0, [$large, $small]);
        $this->settle();
        $this->assertTrue($this->object($large)->tapped);
        $this->assertFalse($this->againThisTurn());
    }

    /** Bruce Banner: hurt while it attacks, and not otherwise. */
    public function testOnlyWhileItAttacks(): void
    {
        $id = $this->bear(0, 'Banner', "Enrage — Whenever this creature is dealt damage, put a +1/+1 counter on it. If it's attacking, untap it and there is an additional combat phase after this phase.", ['power' => '1', 'toughness' => '9']);
        $this->does('Zap deals 1 damage to target creature.', [$id], more: ['name' => 'Zap'], type: 'Instant');
        $this->assertSame(1, $this->object($id)->counter('+1/+1'));
        $this->attack($id);
        $this->assertTrue($this->object($id)->tapped);
        $this->does('Zap deals 1 damage to target creature.', [$id], more: ['name' => 'Zap'], type: 'Instant');
        $this->assertSame([false, 2], [$this->object($id)->tapped, $this->object($id)->counter('+1/+1')]);
        $this->assertTrue($this->againThisTurn());
        $this->game->declareAttackers(0, []);
        $this->assertFalse($this->againThisTurn());
    }

    /** Balthier and Fran: a Vehicle that this one crewed. */
    public function testAVehicleItCrewed(): void
    {
        $id = $this->bear(0, 'Balthier', 'Whenever a Vehicle crewed by Balthier this turn attacks, you gain 1 life.', ['power' => '3']);
        $other = $this->bear(0, 'Other', '', ['power' => '3']);
        [$first, $second] = array_map(fn (string $name) => $this->bear(0, $name, 'Crew 3', ['power' => '1', 'toughness' => '1'], 'Artifact — Vehicle'), ['First', 'Second']);
        $this->object($other)->tapped = true;
        $this->game->activate(0, $first, 0);
        $this->settle();
        $this->assertTrue($this->object($id)->tapped);
        $this->object($other)->tapped = false;
        $this->game->activate(0, $second, 0);
        $this->settle();
        $this->attack($first, $second);
        $this->assertSame(21, $this->life(0));
    }

    /** Lightning Runner. */
    public function testPaysEightEnergyForAnother(): void
    {
        $id = $this->bear(0, 'Runner', 'Whenever this creature attacks, you get {E}{E}, then you may pay eight {E}. If you pay, untap all creatures you control, and after this phase, there is an additional combat phase.', ['power' => '1']);
        $this->game->players[0]->energy = 6;
        $this->attack($id);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertFalse($this->object($id)->tapped);
        $this->assertTrue($this->againThisTurn());
        $this->game->declareAttackers(0, [$id]);
        $this->settle();
        $this->assertNull($this->game->choiceAwaiting(), 'Only {E}{E} are left.');
        $this->assertTrue($this->object($id)->tapped);
    }
}
