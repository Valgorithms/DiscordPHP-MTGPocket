<?php

declare(strict_types=1);

/*
 * This file is a part of the MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Keyword abilities that are said in full, and those that ask for more than
 * a keyword: backup, prowl, typecycling and horsemanship.
 *
 * @covers \MTGPocket\Game\KeywordText
 */
final class KeywordTextTest extends CopyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->game->setAutoPass(0, false);
        $this->game->setAutoPass(1, false);
    }

    /** @return int[] Power and toughness. */
    private function size(int $id): array
    {
        return [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
    }

    /** Answers what a player may do. */
    private function accepts(int $seat, string $answer = 'accept'): void
    {
        $this->assertSame('optional_cost', $this->game->decision($seat));
        $this->restore();
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $answer);
        $this->settle();
    }

    /** Lets Bob aim a free spell at something of Alice's, as far as she is asked about it. */
    private function aims(int $target, string $text = 'Target creature gets -1/-1 until end of turn.'): int
    {
        $spell = $this->made(1, 'Instant', $text, [], GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $spell, 0, ["o:{$target}"]);

        return $spell;
    }

    /** Has Alice's creatures attack, and Bob's block as given. */
    private function attacks(array $attackers, array $blocks = []): void
    {
        foreach ($attackers as $id) {
            $this->game->objects[$id]->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $attackers);
        $this->settle();
        if ($blocks !== []) {
            $this->passUntil(Step::DeclareBlockers);
            $this->game->declareBlockers(1, $blocks);
            $this->settle();
        }
    }

    public function testWardThatIsPaid(): void
    {
        $guarded = $this->bear(0, 'Guarded', 'Ward—Sacrifice a creature.');
        $spell = $this->aims($guarded);
        $bear = $this->bear(1);
        $this->settle();
        $this->accepts(1);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($bear), $this->zone($spell)]);
        $this->assertSame([1, 1], $this->size($guarded));
    }

    public function testWardThatIsNotPaid(): void
    {
        $guarded = $this->bear(0, 'Guarded', 'Ward—{2}, Pay 2 life.');
        $this->lands(1, 'Forest', 2);
        $this->aims($guarded);
        $this->settle();
        $this->accepts(1, 'decline');
        $this->assertSame([[2, 2], 20], [$this->size($guarded), $this->life(1)]);
        $this->game->pass(0);
        $this->aimsAgain($guarded);
        $this->accepts(1);
        $this->assertSame([[1, 1], 18], [$this->size($guarded), $this->life(1)]);
        // Nor does it ask its own controller.
        $this->does('Target creature gets +1/+1 until end of turn.', [$guarded]);
        $this->assertSame([2, 2], $this->size($guarded));
    }

    private function aimsAgain(int $target): void
    {
        $this->game->cast(1, $this->made(1, 'Instant', 'Target creature gets -1/-1 until end of turn.', [], GameObject::HAND), 0, ["o:{$target}"]);
        $this->settle();
    }

    public function testWardForPoison(): void
    {
        $guarded = $this->bear(0, 'Guarded', 'Ward—Get five poison counters.');
        $this->aims($guarded);
        $this->settle();
        $this->accepts(1);
        $this->assertSame([5, [1, 1]], [$this->game->players[1]->poison, $this->size($guarded)]);
    }

    public function testWardForLifeEqualToItsPower(): void
    {
        $guarded = $this->bear(0, 'Guarded', "Ward—Pay life equal to this creature's power.", ['power' => '7']);
        $this->aims($guarded);
        $this->settle();
        $this->accepts(1);
        $this->assertSame(13, $this->life(1));
    }

    public function testWardIsGivenToOthers(): void
    {
        $this->made(0, 'Enchantment', 'Creatures you control have "Ward—Sacrifice a creature."');
        $bear = $this->bear(0);
        $this->aims($bear);
        $this->settle();
        // With nothing to sacrifice there is nothing to ask.
        $this->assertSame([2, 2], $this->size($bear));
    }

    public function testChampion(): void
    {
        [$goblin, $bear] = [$this->bear(0, 'Goblin', '', [], 'Creature — Goblin'), $this->bear(0)];
        $mob = $this->does('Champion a Goblin', [], 0, ['power' => '5', 'toughness' => '5'], 'Creature — Goblin Warrior');
        $this->accepts(0);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::EXILE, GameObject::BATTLEFIELD], array_map($this->zone(...), [$mob, $goblin, $bear]));
        $this->restore();
        $this->does('Destroy target creature.', [$mob]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$mob, $goblin]));
    }

    public function testChampionsNothing(): void
    {
        $this->bear(0);
        $mob = $this->does('Champion a Goblin', [], 0, ['power' => '5', 'toughness' => '5'], 'Creature — Goblin Warrior');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($mob));
    }

    public function testBackupGivesWhatIsPrintedBelowIt(): void
    {
        $bear = $this->bear(0);
        $slinger = $this->does("Reach\nBackup 1\nDeathtouch\n{0}, Sacrifice this creature: Draw a card.", [], 0, ['power' => '2', 'toughness' => '2'], 'Creature — Human');
        $this->game->chooseTriggerTargets(0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame([3, 3], $this->size($bear));
        $has = fn (int $id): array => array_map(fn (string $word) => $this->game->hasKeyword($this->game->objects[$id], $word), ['deathtouch', 'reach', 'backup']);
        $this->assertSame([[true, false, false], [true, true, true]], [$has($bear), $has($slinger)]);
        $this->restore();
        $drawn = count($this->game->players[0]->hand);
        $this->game->activate(0, $bear, 0);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, $drawn + 1], [$this->zone($bear), count($this->game->players[0]->hand)]);
    }

    public function testBackupOnItselfAndUntilEndOfTurn(): void
    {
        $bear = $this->bear(0);
        $text = "Backup 2\n{0}: Draw a card.";
        $one = $this->does($text, [], 0, ['power' => '1', 'toughness' => '1'], 'Creature — Human');
        $this->game->chooseTriggerTargets(0, ["o:{$one}"]);
        $this->settle();
        $this->assertSame([[3, 3], 1], [$this->size($one), count($this->game->objects[$one]->definition()->activated)]);
        $this->does($text, [], 0, ['power' => '1', 'toughness' => '1'], 'Creature — Human');
        $this->game->chooseTriggerTargets(0, ["o:{$bear}"]);
        $this->settle();
        $this->assertTrue($this->game->canActivate(0, $bear, 0));
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([[4, 4], []], [$this->size($bear), $this->game->objects[$bear]->definition()->activated]);
    }

    public function testProwl(): void
    {
        [$rogue, $bear] = [$this->bear(0, 'Rogue', '', [], 'Creature — Human Rogue'), $this->bear(0)];
        $text = "Prowl {1}{B}\nDraw a card. If this spell's prowl cost was paid, you gain 3 life.";
        $spell = $this->made(0, 'Kindred Sorcery — Rogue', $text, ['manaCost' => '{4}{B}'], GameObject::HAND);
        $elf = $this->made(0, 'Kindred Sorcery — Elf', $text, ['manaCost' => '{4}{B}'], GameObject::HAND);
        $this->lands(0, 'Swamp', 2);
        $this->assertFalse($this->game->canCast(0, $spell, 'prowl'));
        $this->attacks([$rogue, $bear]);
        $this->passUntil(Step::PostcombatMain);
        $this->restore();
        $this->assertSame([true, false, false], [$this->game->canCast(0, $spell, 'prowl'), $this->game->canCast(0, $elf, 'prowl'), $this->game->canCast(0, $spell)]);
        $this->game->cast(0, $spell, 0, [], 'prowl');
        $this->settle();
        $this->assertSame([23, 16], [$this->life(0), $this->life(1)]);
    }

    public function testRampage(): void
    {
        $giant = $this->bear(0, 'Giant', 'Rampage 2', ['power' => '6', 'toughness' => '4']);
        [$one, $two, $three] = [$this->bear(1), $this->bear(1), $this->bear(1)];
        $this->attacks([$giant], [$one => $giant, $two => $giant, $three => $giant]);
        $this->assertSame([10, 8], $this->size($giant));
    }

    public function testRampageBlockedByOne(): void
    {
        $giant = $this->bear(0, 'Giant', 'Rampage 2', ['power' => '6', 'toughness' => '4']);
        $one = $this->bear(1);
        $this->attacks([$giant], [$one => $giant]);
        $this->assertSame([6, 4], $this->size($giant));
    }

    public function testProvoke(): void
    {
        $brute = $this->bear(0, 'Brute', 'Provoke');
        [$tired, $other] = [$this->bear(1), $this->bear(1)];
        $this->game->objects[$tired]->tapped = true;
        $this->attacks([$brute]);
        $this->game->chooseTriggerTargets(0, ["o:{$tired}"]);
        $this->settle();
        $this->assertFalse($this->game->objects[$tired]->tapped);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, []);
        $this->assertSame([$tired => $brute], $this->game->blockers);
        $this->assertNotContains($other, array_keys($this->game->blockers));
    }

    public function testDethroneAndMelee(): void
    {
        [$king, $fighter] = [$this->bear(0, 'King', 'Dethrone'), $this->bear(0, 'Fighter', 'Melee')];
        $this->attacks([$king, $fighter]);
        // Tied for the most life.
        $this->assertSame([[3, 3], [3, 3]], [$this->size($king), $this->size($fighter)]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame([[3, 3], [2, 2]], [$this->size($king), $this->size($fighter)]);
        $this->attacks([$king]);
        $this->assertSame([3, 3], $this->size($king), 'Alice has more life now.');
    }

    public function testPoisonousAndFrenzyWhenGiven(): void
    {
        $this->made(0, 'Creature — Sliver', "All Sliver creatures have poisonous 1.\nAll Sliver creatures have frenzy 1.");
        [$sliver, $bear] = [$this->bear(0, 'Sliver', '', [], 'Creature — Sliver'), $this->bear(0)];
        $this->attacks([$sliver, $bear]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([1, 15], [$this->game->players[1]->poison, $this->life(1)]);
    }

    public function testRipple(): void
    {
        $text = "Ripple 4\nYou gain 2 life.";
        $spell = $this->made(0, 'Sorcery', $text, ['name' => 'Surge', 'manaCost' => '{0}'], GameObject::HAND);
        $same = $this->made(0, 'Sorcery', $text, ['name' => 'Surge', 'manaCost' => '{9}'], GameObject::LIBRARY);
        $other = $this->made(0, 'Sorcery', 'You gain 50 life.', ['name' => 'Another', 'manaCost' => '{9}'], GameObject::LIBRARY);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->restore();
        // Whichever share its name can be cast for nothing, there and then.
        $ways = array_values(array_filter($this->game->plays(0), fn (array $play) => in_array($play['id'], [$same, $other], true)));
        $this->assertSame([$same], array_column($ways, 'id'));
        $this->game->cast(0, $same, 0, [], $ways[0]['how']);
        $this->settle();
        while ($this->game->choiceAwaiting() !== null) {
            $this->accepts(0, 'decline');
        }
        $this->assertSame([24, GameObject::GRAVEYARD, GameObject::LIBRARY], [$this->life(0), $this->zone($same), $this->zone($other)]);
    }

    public function testTransfigure(): void
    {
        $shifter = $this->bear(0, 'Shifter', 'Transfigure {0}', ['manaCost' => '{2}{B}']);
        $three = $this->bear(0, 'Three', '', ['manaCost' => '{1}{G}{G}'], zone: GameObject::LIBRARY);
        $two = $this->bear(0, 'Two', '', ['manaCost' => '{G}{G}'], zone: GameObject::LIBRARY);
        $this->game->activate(0, $shifter, 0);
        $this->settle();
        $this->assertNotContains($two, $this->game->choiceAwaiting()['options'] ?? []);
        $this->game->take(0, [$three]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($shifter), $this->zone($three)]);
    }

    public function testTypecycling(): void
    {
        $card = $this->made(0, 'Sorcery', "Draw two cards.\nWizardcycling {0}", ['manaCost' => '{9}'], GameObject::HAND);
        $wizard = $this->bear(0, 'Wizard', '', [], 'Creature — Human Wizard', GameObject::LIBRARY);
        $bear = $this->bear(0, zone: GameObject::LIBRARY);
        $this->game->cycle(0, $card);
        $this->settle();
        $this->rejects(fn () => $this->game->take(0, [$bear]));
        $this->game->take(0, [$wizard]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::LIBRARY], array_map($this->zone(...), [$card, $wizard, $bear]));
    }

    public function testHorsemanshipAndLandwalk(): void
    {
        [$rider, $walker] = [$this->bear(0, 'Rider', 'Horsemanship'), $this->bear(0, 'Walker', 'Nonbasic landwalk')];
        [$bear, $horse] = [$this->bear(1), $this->bear(1, 'Knight', 'Horsemanship')];
        $this->attacks([$rider, $walker]);
        $can = fn (int $blocker, int $attacker): bool => $this->game->canBlock($this->game->objects[$blocker], $this->game->objects[$attacker]);
        $this->made(1, 'Basic Land — Forest');
        $this->assertSame([false, true, true], [$can($bear, $rider), $can($horse, $rider), $can($bear, $walker)]);
        $this->made(1, 'Land — Desert');
        $this->assertFalse($can($bear, $walker));
    }

    public function testCumulativeUpkeepInOtherWays(): void
    {
        $braid = $this->made(0, 'Enchantment', "Cumulative upkeep—Add {R}.");
        $wall = $this->bear(0, 'Wall', 'Cumulative upkeep—An opponent gains 1 life.');
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        for ($i = 0; $i < 4 && $this->game->choiceAwaiting() !== null; $i++) {
            $this->accepts(0);
        }
        $this->assertSame([1, 1, 21], [$this->game->objects[$braid]->counter('age'), $this->game->objects[$wall]->counter('age'), $this->life(1)]);
        $this->passUntil(Step::Upkeep, 5);
        $this->settle();
        for ($i = 0; $i < 4 && $this->game->choiceAwaiting() !== null; $i++) {
            $this->accepts(0, 'decline');
        }
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, 21], [$this->zone($braid), $this->zone($wall), $this->life(1)]);
    }

    public function testCumulativeUpkeepOfEitherColor(): void
    {
        $goo = $this->bear(0, 'Goo', 'Cumulative upkeep {R} or {G}');
        $this->lands(0, 'Forest', 1);
        $this->passUntil(Step::PrecombatMain, 3, 'accept');
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($goo), $this->game->objects[$goo]->counter('age')]);
        $this->passUntil(Step::PrecombatMain, 5);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($goo), 'Two age counters, one land.');
    }

    public function testGravestorm(): void
    {
        $this->does('Destroy target creature.', [$this->bear(1)]);
        $this->does('Destroy target creature.', [$this->bear(1)]);
        $this->does("Each opponent loses 1 life.\nGravestorm");
        $this->assertSame(17, $this->life(1));
    }

    public function testSpliceOntoAnyInstantOrSorcery(): void
    {
        $ever = $this->made(0, 'Instant', "Draw a card.\nSplice onto instant or sorcery {0}", ['manaCost' => '{9}'], GameObject::HAND);
        $arcane = $this->made(0, 'Instant — Arcane', "You gain 5 life.\nSplice onto Arcane—Sacrifice a creature.", ['manaCost' => '{9}'], GameObject::HAND);
        $plain = $this->made(0, 'Sorcery', 'You gain 1 life.', [], GameObject::HAND);
        $spirit = $this->made(0, 'Sorcery — Arcane', 'You gain 1 life.', [], GameObject::HAND);
        $this->assertSame([true, false], [$this->game->canCast(0, $plain, "splice{$ever}"), $this->game->canCast(0, $plain, "splice{$arcane}")]);
        $this->assertFalse($this->game->canCast(0, $spirit, "splice{$arcane}"), 'Nothing to sacrifice.');
        $bear = $this->bear(0);
        $drawn = count($this->game->players[0]->hand);
        $this->game->cast(0, $spirit, 0, [], "splice{$ever}+{$arcane}");
        $this->settle();
        $this->assertSame([26, $drawn, GameObject::GRAVEYARD], [$this->life(0), count($this->game->players[0]->hand), $this->zone($bear)]);
        $this->assertSame([GameObject::HAND, GameObject::HAND], [$this->zone($ever), $this->zone($arcane)]);
    }

    public function testEscalateForEachModeBeyondTheFirst(): void
    {
        $text = "Escalate—Tap an untapped creature you control.\nChoose one or more —\n• You gain 1 life.\n• You gain 10 life.\n• You gain 100 life.";
        [$one, $all] = [$this->made(0, 'Sorcery', $text, [], GameObject::HAND), $this->made(0, 'Sorcery', $text, [], GameObject::HAND)];
        $bears = [$this->bear(0)];
        $this->assertSame([true, true, false], [$this->game->canCast(0, $all, 'm0'), $this->game->canCast(0, $all, 'm0+1'), $this->game->canCast(0, $all, 'm0+1+2')]);
        $bears[] = $this->bear(0);
        $this->game->cast(0, $one, 0, [], 'm1');
        $this->settle();
        $tapped = fn (): array => array_map(fn (int $id) => $this->game->objects[$id]->tapped, $bears);
        $this->assertSame([30, [false, false]], [$this->life(0), $tapped()]);
        $this->game->cast(0, $all, 0, [], 'm0+1+2');
        $this->settle();
        $this->assertSame([141, [true, true]], [$this->life(0), $tapped()]);
    }

    public function testEpic(): void
    {
        [$first, $second] = [$this->bear(1), $this->bear(1)];
        $spell = $this->does("Destroy target creature. You gain 1 life.\nEpic", [$first]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, 21], [$this->zone($first), $this->zone($spell), $this->life(0)]);
        $other = $this->made(0, 'Instant', 'You gain 50 life.', [], GameObject::HAND);
        $this->assertFalse($this->game->canCast(0, $other));
        $this->passUntil(Step::Upkeep, 2);
        $this->restore();
        $this->settle();
        $this->assertSame(21, $this->life(0), 'Only at the beginning of its own upkeeps.');
        // The third time there is nothing left to destroy, so the copy does nothing at all.
        $third = $this->bear(1);
        foreach ([3 => [22, $second], 5 => [23, $third], 7 => [23, null]] as $turn => [$life, $next]) {
            $this->passUntil(Step::Upkeep, $turn);
            $this->resolveOne();
            // Its controller may choose a new target for the copy.
            if ($this->game->triggerAwaitingTargets() !== null) {
                $this->restore();
                $this->game->chooseTriggerTargets(0, ["o:{$next}"]);
            }
            $this->settle();
            $this->passUntil(Step::Draw, $turn);
            $this->assertSame($life, $this->life(0));
        }
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($second), $this->zone($third)]);
        $this->assertFalse($this->game->canCast(0, $other));
    }

    public function testOtherCostsOfOtherWaysToCastIt(): void
    {
        $blitz = $this->bear(0, 'Runner', 'Blitz—{0}, Pay 2 life.', ['manaCost' => '{9}'], zone: GameObject::HAND);
        $this->assertFalse($this->game->canCast(0, $blitz));
        $this->game->cast(0, $blitz, 0, [], 'blitz');
        $this->settle();
        $this->assertSame([18, true], [$this->life(0), $this->game->hasKeyword($this->game->objects[$blitz], 'haste')]);
    }

    public function testModularSunburstAndBloodthirstX(): void
    {
        $this->lands(0, 'Forest', 1);
        $this->lands(0, 'Island', 1);
        $wanderer = $this->does('Modular—Sunburst', [], 0, ['manaCost' => '{2}', 'power' => '0', 'toughness' => '0'], 'Artifact Creature — Construct');
        $this->assertSame([2, 2], $this->size($wanderer));
        $golem = $this->made(0, 'Artifact Creature — Golem', '', ['power' => '1', 'toughness' => '1']);
        $this->does('Destroy target creature.', [$wanderer]);
        while ($this->game->choiceAwaiting() !== null) {
            $this->accepts(0);
        }
        $this->assertSame([3, 3], $this->size($golem));
        $this->does('Each opponent loses 5 life.');
        $this->does('CARDNAME deals 3 damage to each opponent.');
        $kin = $this->does('Bloodthirst X', [], 0, ['power' => '3', 'toughness' => '3'], 'Creature — Elemental');
        $this->assertSame([6, 6], $this->size($kin));
    }
}
