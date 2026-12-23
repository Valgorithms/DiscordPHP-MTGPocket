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
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Who controls a permanent: until end of turn, for as long as something lasts, for good, or exchanged.
 *
 * @covers \MTGPocket\Game\Control
 * @covers \MTGPocket\Game\ControlText
 */
final class ControlTextTest extends GameTestCase
{
    private int $bear;

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->bear = $this->made(1, 'Creature — Bear');
    }

    /** @param int[] $targets */
    private function casts(string $text, array $targets, int $seat = 0): void
    {
        $spell = $this->made($seat, 'Instant', $text, [], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $spell, 0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    private function controller(int $id): int
    {
        return $this->game->objects[$id]->controller;
    }

    /** @param int[] $targets */
    private function activates(int $source, array $targets, int $seat = 0): void
    {
        $this->game->priority = $seat;
        $this->game->activate($seat, $source, 0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    private function toNextTurn(): void
    {
        $turn = $this->game->turn;
        for ($i = 0; $i < 60 && $this->game->turn === $turn; $i++) {
            match ($this->game->decision($this->game->active)) {
                'attack' => $this->game->declareAttackers($this->game->active, []),
                default => $this->game->pass($this->game->priority),
            };
        }
        $this->assertSame($turn + 1, $this->game->turn);
    }

    public function testControlForGoodOutlastsTheTurnAndEndsWhenItLeaves(): void
    {
        $this->casts('Gain control of target creature.', [$this->bear]);
        $this->assertSame(0, $this->controller($this->bear));
        $this->assertTrue($this->game->objects[$this->bear]->sick);
        $this->toNextTurn();
        $this->assertSame(0, $this->controller($this->bear));
        $this->casts('Return target creature to its owner\'s hand.', [$this->bear], 1);
        $this->assertContains($this->bear, $this->game->players[1]->hand);
        $this->assertSame([], $this->game->objects[$this->bear]->controls);
    }

    public function testUntilEndOfTurnUntapsAndHastens(): void
    {
        $this->game->objects[$this->bear]->tapped = true;
        $this->casts('Gain control of target creature until end of turn, untap that creature, and it gains haste until end of turn.', [$this->bear]);
        $bear = $this->game->objects[$this->bear];
        $this->assertSame([0, false, true], [$bear->controller, $bear->tapped, $this->game->hasKeyword($bear, 'haste')]);
        $this->toNextTurn();
        $this->assertSame(1, $this->controller($this->bear));
        $this->assertNull($this->game->objects[$this->bear]->borrowedFrom);
    }

    public function testUntapFirstThenControl(): void
    {
        $this->game->objects[$this->bear]->tapped = true;
        $this->casts('Untap target creature and gain control of it until end of turn.', [$this->bear]);
        $this->assertSame([0, false], [$this->controller($this->bear), $this->game->objects[$this->bear]->tapped]);
    }

    public function testControlForGoodAfterBorrowingItLasts(): void
    {
        $this->casts('Gain control of target creature until end of turn.', [$this->bear]);
        $this->casts('Gain control of target creature.', [$this->bear]);
        $this->toNextTurn();
        $this->assertSame(0, $this->controller($this->bear));
    }

    public function testBorrowingWhatWasTakenForGoodGivesItBackToThatPlayer(): void
    {
        $mine = $this->made(0, 'Creature — Elf');
        $this->casts('Gain control of target creature.', [$mine], 1);
        $this->casts('Gain control of target creature until end of turn.', [$mine], 0);
        $this->assertSame(0, $this->controller($mine));
        $this->toNextTurn();
        $this->assertSame(1, $this->controller($mine), 'Not to its owner.');
    }

    public function testAsLongAsYouControlTheSource(): void
    {
        $thief = $this->made(0, 'Creature — Rogue', '{T}: Gain control of target creature for as long as you control CARDNAME.');
        $this->game->objects[$thief]->sick = false;
        $this->activates($thief, [$this->bear]);
        $this->toNextTurn();
        $this->assertSame(0, $this->controller($this->bear));
        // The opponent takes the thief: they do not get the bear as well, it goes back.
        $this->casts('Gain control of target creature until end of turn.', [$thief], 1);
        $this->assertSame([1, 1], [$this->controller($thief), $this->controller($this->bear)]);
        // And it does not start again (rule 611.2b).
        $this->toNextTurn();
        $this->assertSame([0, 1], [$this->controller($thief), $this->controller($this->bear)]);
    }

    public function testAsLongAsTheSourceRemainsWhoeverControlsIt(): void
    {
        $sower = $this->made(0, 'Creature — Faerie', '{T}: Gain control of target creature for as long as CARDNAME remains on the battlefield.');
        $this->game->objects[$sower]->sick = false;
        $this->activates($sower, [$this->bear]);
        $this->casts('Gain control of target creature.', [$sower], 1);
        $this->assertSame([1, 0], [$this->controller($sower), $this->controller($this->bear)]);
        $this->casts('Destroy target creature.', [$sower]);
        $this->assertSame(1, $this->controller($this->bear));
    }

    public function testNothingHappensWhenTheSourceLeftFirst(): void
    {
        $sower = $this->made(0, 'Creature — Faerie', '{T}: Gain control of target creature for as long as you control CARDNAME.');
        $this->game->objects[$sower]->sick = false;
        $this->game->activate(0, $sower, 0, ["o:{$this->bear}"]);
        $bolt = $this->made(0, 'Instant', 'Destroy target creature.', [], GameObject::HAND);
        $this->game->cast(0, $bolt, 0, ["o:{$sower}"]);
        $this->settle();
        $this->assertSame(1, $this->controller($this->bear));
        $this->assertNull($this->game->objects[$this->bear]->borrowedFrom);
    }

    public function testAsLongAsTheSourceRemainsTapped(): void
    {
        $shackles = $this->made(0, 'Artifact', '{T}: Gain control of target creature with power less than or equal to the number of Islands you control for as long as CARDNAME remains tapped.');
        $this->lands(0, 'Island', 1);
        $this->assertSame([], $this->game->targetOptions(0, $this->game->abilityKinds(0, $shackles, 0)[0], null, $shackles));
        $this->lands(0, 'Island', 1);
        $this->activates($shackles, [$this->bear]);
        $this->assertSame(0, $this->controller($this->bear));
        $this->casts('Untap target artifact.', [$shackles]);
        $this->assertSame(1, $this->controller($this->bear));
    }

    public function testAnAuraAndALaterEffectEachDecideInTurn(): void
    {
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nYou control enchanted creature.", [], GameObject::HAND);
        $this->game->cast(0, $aura, 0, ["o:{$this->bear}"]);
        $this->settle();
        $this->assertSame(0, $this->controller($this->bear));
        $this->casts('Gain control of target creature until end of turn.', [$this->bear], 1);
        $this->assertSame(1, $this->controller($this->bear), 'The newer one.');
        $this->toNextTurn();
        $this->assertSame(0, $this->controller($this->bear), 'The Aura is still on it.');
        $this->casts('Destroy target enchantment.', [$aura]);
        $this->assertSame(1, $this->controller($this->bear));
    }

    public function testExchangeNeedsTwoControllers(): void
    {
        $mine = $this->made(0, 'Creature — Elf');
        $other = $this->made(0, 'Creature — Elf');
        $this->casts('Exchange control of two target creatures.', [$mine, $this->bear]);
        $this->assertSame([1, 0], [$this->controller($mine), $this->controller($this->bear)]);
        $this->casts('Exchange control of two target creatures.', [$this->bear, $other]);
        $this->assertSame([0, 0], [$this->controller($this->bear), $this->controller($other)], 'One player has both.');
        $this->toNextTurn();
        $this->assertSame([1, 0], [$this->controller($mine), $this->controller($this->bear)]);
    }

    public function testExchangeDoesNothingWhenOneTargetIsGone(): void
    {
        $mine = $this->made(0, 'Creature — Elf');
        $spell = $this->made(0, 'Sorcery', 'Exchange control of target creature you control and target creature an opponent controls.', [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ["o:{$mine}", "o:{$this->bear}"]);
        $bolt = $this->made(0, 'Instant', 'Destroy target creature.', [], GameObject::HAND);
        $this->game->cast(0, $bolt, 0, ["o:{$mine}"]);
        $this->settle();
        $this->assertSame(1, $this->controller($this->bear));
    }

    public function testATriggerWithoutBothTargetsIsRemoved(): void
    {
        $this->lands(0, 'Island', 2);
        $plotter = $this->made(0, 'Creature — Human', 'When CARDNAME enters, exchange control of target land you control and target land an opponent controls.', [], GameObject::HAND);
        $this->game->cast(0, $plotter);
        $this->resolveOne();
        $this->assertSame([[], []], [$this->game->pendingTriggers, $this->game->stack], 'Not asked for the first: there is no second.');
        $switch = $this->made(0, 'Artifact', 'When CARDNAME enters, exchange control of two target creatures.', [], GameObject::HAND);
        $this->casts('Destroy target creature.', [$plotter]);
        $this->game->cast(0, $switch);
        $this->resolveOne();
        $this->assertSame([[], []], [$this->game->pendingTriggers, $this->game->stack], 'One creature is not two.');
    }

    public function testExchangeOfTheSourceItself(): void
    {
        $totem = $this->made(0, 'Artifact', '{0}: Exchange control of CARDNAME and target nonland permanent.');
        $this->activates($totem, [$this->bear]);
        $this->assertSame([1, 0], [$this->controller($totem), $this->controller($this->bear)]);
    }

    public function testAnotherPlayerGainsControl(): void
    {
        $gift = $this->made(0, 'Artifact');
        $this->casts('Target opponent gains control of target permanent you control.', ['p:1', $gift]);
        $this->assertSame(1, $this->controller($gift));
        $defector = $this->made(0, 'Creature — Human', '{T}: Draw two cards. Target opponent gains control of CARDNAME.');
        $this->game->objects[$defector]->sick = false;
        $hand = count($this->game->players[0]->hand);
        $this->activates($defector, ['p:1']);
        $this->assertSame([1, $hand + 2], [$this->controller($defector), count($this->game->players[0]->hand)]);
        $horse = $this->made(0, 'Creature — Horse', 'When CARDNAME enters, an opponent gains control of it.', [], GameObject::HAND);
        $this->game->cast(0, $horse);
        $this->settle();
        $this->assertSame(1, $this->controller($horse));
        $agent = $this->made(0, 'Creature — Human', 'When CARDNAME enters, target opponent gains control of it.', [], GameObject::HAND);
        $this->game->cast(0, $agent);
        $this->settle();
        $this->assertSame(1, $this->controller($agent));
    }

    public function testControlOfAGroup(): void
    {
        [$elf, $relic] = [$this->made(1, 'Creature — Elf'), $this->made(1, 'Artifact')];
        $this->casts('Gain control of all Elves.', []);
        $this->assertSame([0, 1, 1], [$this->controller($elf), $this->controller($this->bear), $this->controller($relic)]);
        $this->casts('Gain control of all creatures.', []);
        $this->assertSame([0, 0, 1], [$this->controller($elf), $this->controller($this->bear), $this->controller($relic)]);
    }

    public function testACreatureThatChangesHandsLeavesCombat(): void
    {
        $attacker = $this->made(0, 'Creature — Orc');
        $this->game->objects[$attacker]->sick = false;
        while ($this->game->step !== Step::DeclareAttackers) {
            $this->game->pass($this->game->priority);
        }
        $this->game->declareAttackers(0, [$attacker]);
        $this->casts('Gain control of target creature.', [$attacker], 1);
        $this->assertSame([], $this->game->attackers);
        $this->assertSame(1, $this->controller($attacker));
    }

    public function testOldSavesKeepWhatWasBorrowed(): void
    {
        $data = $this->game->objects[$this->bear]->toArray();
        $borrowed = GameObject::fromArray(['controller' => 0, 'borrowedFrom' => 1] + $data);
        $this->assertSame([1, 'turn', 0], [$borrowed->borrowedFrom, $borrowed->controls[0]['until'], $borrowed->controls[0]['seat']]);
        $stolen = GameObject::fromArray(['controller' => 0, 'stolenBy' => 7] + $data);
        $this->assertSame([1, []], [$stolen->borrowedFrom, $stolen->controls]);
    }

    /** @dataProvider brokenControls */
    public function testBrokenSavesAreRejected(mixed $controls): void
    {
        $this->expectException(GameException::class);
        GameObject::fromArray(['borrowedFrom' => 1, 'controls' => $controls] + $this->game->objects[$this->bear]->toArray());
    }

    public static function brokenControls(): array
    {
        return [['none'], [[['seat' => 0, 'until' => 'forever', 'by' => 0, 'incarnation' => 0]]], [[['until' => 'turn', 'by' => 0, 'incarnation' => 0]]], [[3]]];
    }

    /** @dataProvider unread */
    public function testWhatItDoesNotKnowStaysUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Unread Control', 'type' => 'Instant', 'text' => $text]))->unsupported);
    }

    public static function unread(): array
    {
        return array_map(fn (string $text) => [$text], [
            'Gain control of target creature until your next turn.',
            'Gain control of target creature for as long as it is raining.',
            'Gain control of target opponent during that player\'s next turn.',
            'Exchange control of target artifact or creature and another target permanent that shares one of those types with it.',
            'Target opponent gains control of it.',
            'The player with the most cards in exile gains control of CARDNAME.',
        ]);
    }
}
