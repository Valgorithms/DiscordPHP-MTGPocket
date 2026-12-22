<?php

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

declare(strict_types=1);

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What creatures do with their power: fights, damage equal to it, and
 * combat damage that is assigned as though a creature weren't blocked.
 *
 * @covers \MTGPocket\Game\FightText
 * @covers \MTGPocket\Game\Combat
 */
final class FightTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->lands(0, 'Forest', 8);
    }

    private function creature(int $seat, int $power, int $toughness, string $text = '', string $type = 'Creature — Elf', string $zone = GameObject::BATTLEFIELD): int
    {
        $id = $this->made($seat, $type, $text, ['power' => (string) $power, 'toughness' => (string) $toughness], $zone);
        $this->game->objects[$id]->summoningSick = false;

        return $id;
    }

    private function cast(string $text, array $targets = [], string $type = 'Sorcery'): int
    {
        $card = $this->made(0, $type, $text, zone: GameObject::HAND);
        $this->play($card, $targets);

        return $card;
    }

    private function play(int $card, array $targets = []): void
    {
        $this->game->priority = 0;
        $this->game->cast(0, $card, 0, array_map(fn (int|string $id) => is_int($id) ? "o:{$id}" : $id, $targets));
        $this->settle();
    }

    private function aim(int|string ...$targets): void
    {
        $this->assertNotNull($this->game->triggerAwaitingTargets());
        $this->game->chooseTriggerTargets(0, array_map(fn (int|string $id) => is_int($id) ? "o:{$id}" : $id, $targets));
        $this->settle();
    }

    private function damage(int ...$ids): array
    {
        return array_map(fn (int $id) => $this->game->objects[$id]->damage, $ids);
    }

    public function testTwoTargetsFight(): void
    {
        [$one, $other] = [$this->creature(1, 2, 5), $this->creature(1, 3, 5)];
        $spell = $this->made(0, 'Instant', 'Target creature fights another target creature.', zone: GameObject::HAND);
        $this->game->priority = 0;
        try {
            $this->game->cast(0, $spell, 0, ["o:{$one}", "o:{$one}"]);
            $this->fail('It is another one.');
        } catch (GameException) {
            $this->play($spell, [$one, $other]);
        }

        $this->assertSame([3, 2], $this->damage($one, $other));
    }

    /** `Another target creature you control fights up to one target creature an opponent controls.` */
    public function testNobodyHasToBeFought(): void
    {
        [$mine, $theirs] = [$this->creature(0, 2, 5), $this->creature(1, 3, 5)];
        $scout = $this->creature(0, 1, 1, '{0}: Another target creature you control fights up to one target creature an opponent controls.');
        $this->assertSame(["o:{$mine}"], $this->game->targetOptions(0, $this->game->objects[$scout]->definition()->activated[0]['effects'][0]['target'], null, $scout));
        foreach (['-', "o:{$theirs}"] as $n => $whom) {
            $this->game->priority = 0;
            $this->game->activate(0, $scout, 0, ["o:{$mine}", $whom]);
            $this->settle();

            $this->assertSame([[0, 0], [3, 2]][$n], $this->damage($mine, $theirs));
        }
    }

    /** `Whenever a creature you control enters, … that creature deals damage equal to its power to any target.` */
    public function testWhatEntersStrikesATarget(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control enters, that creature deals damage equal to its power to any target.');
        $this->play($this->creature(0, 4, 4, zone: GameObject::HAND));
        $this->aim('p:1');

        $this->assertSame(16, $this->life(1));
    }

    /** `CARDNAME deals damage equal to its power to target creature. That creature deals damage equal to its power to CARDNAME.` */
    public function testTheTargetStrikesBack(): void
    {
        $theirs = $this->creature(1, 3, 6);
        $drinker = $this->creature(0, 4, 4, '{0}: CARDNAME deals damage equal to its power to target creature. That creature deals damage equal to its power to CARDNAME.');
        $this->game->priority = 0;
        $this->game->activate(0, $drinker, 0, ["o:{$theirs}"]);
        $this->settle();

        $this->assertSame([3, 4], $this->damage($drinker, $theirs));
    }

    /** `When this Aura enters, enchanted creature fights up to one target creature an opponent controls.` */
    public function testTheEnchantedCreatureFights(): void
    {
        [$mine, $theirs] = [$this->creature(0, 2, 5), $this->creature(1, 1, 5)];
        $this->cast("Enchant creature you control\nWhen this Aura enters, enchanted creature fights up to one target creature an opponent controls.\nEnchanted creature gets +1/+1.", [$mine], 'Enchantment — Aura');
        $this->aim($theirs);

        $this->assertSame([1, 3], $this->damage($mine, $theirs));
    }

    /** `… tap enchanted creature. It deals damage to you equal to its power.` */
    public function testTheEnchantedCreatureStrikesAPlayer(): void
    {
        $theirs = $this->creature(1, 3, 3);
        $this->cast("Enchant creature\nWhen this Aura enters, tap enchanted creature. It deals damage to you equal to its power.", [$theirs], 'Enchantment — Aura');

        $this->assertSame([17, true], [$this->life(0), $this->game->objects[$theirs]->tapped]);
    }

    /** `Up to two target creatures you control each deal damage equal to their power to another target creature.` */
    public function testSeveralStrikeOne(): void
    {
        [$one, $two, $theirs] = [$this->creature(0, 2, 2), $this->creature(0, 3, 3), $this->creature(1, 1, 9)];
        $text = 'Up to two target creatures you control each deal damage equal to their power to another target creature.';
        $this->cast($text, [$one, $two, $theirs]);
        $this->assertSame([0, 0, 5], $this->damage($one, $two, $theirs));

        $this->cast($text, [$two, '-', $theirs]);
        $this->assertSame([8], $this->damage($theirs));
    }

    /** `One or two target creatures you control each get +1/+0 until end of turn. They each deal damage equal to their power to …` */
    public function testTheyEachStrikeWithWhatTheyHaveThen(): void
    {
        [$one, $two, $theirs] = [$this->creature(0, 2, 2), $this->creature(0, 3, 3), $this->creature(1, 1, 9)];
        $this->cast('One or two target creatures you control each get +1/+0 until end of turn. They each deal damage equal to their power to target creature an opponent controls.', [$one, $two, $theirs]);

        $this->assertSame([7], $this->damage($theirs));
    }

    /** `Tap target untapped creature. It deals damage equal to its power to its controller.` */
    public function testATargetStrikesItsController(): void
    {
        $theirs = $this->creature(1, 5, 5);
        $this->cast('Tap target untapped creature. It deals damage equal to its power to its controller.', [$theirs]);

        $this->assertSame([15, 20], [$this->life(1), $this->life(0)]);
    }

    /** `Choose target creature you control. It deals damage equal to its power to each other creature.` */
    public function testATargetStrikesEveryOther(): void
    {
        [$mine, $other, $theirs] = [$this->creature(0, 2, 9), $this->creature(0, 1, 9), $this->creature(1, 1, 9)];
        $this->cast('Choose target creature you control. It deals damage equal to its power to each other creature.', [$mine]);

        $this->assertSame([0, 2, 2], $this->damage($mine, $other, $theirs));
    }

    /** `Choose target creature an opponent controls. When that creature dies this turn, … Target creature you control fights that creature.` */
    public function testATargetFightsTheOneBeforeIt(): void
    {
        [$mine, $theirs] = [$this->creature(0, 3, 5), $this->creature(1, 2, 3)];
        $this->cast('Choose target creature an opponent controls. When that creature dies this turn, you gain 3 life. Target creature you control fights that creature.', [$theirs, $mine]);

        $this->assertSame([[2], GameObject::GRAVEYARD, 23], [$this->damage($mine), $this->zone($theirs), $this->life(0)]);
    }

    /** `Target creature … gets +1/+0 …. It deals damage equal to its power to …`: that creature, not the spell. */
    public function testItIsTheTargetThatStrikes(): void
    {
        [$mine, $theirs] = [$this->creature(0, 2, 5), $this->creature(1, 1, 9)];
        $this->cast('Target creature you control gets +1/+0 until end of turn. It deals damage equal to its power to target creature an opponent controls.', [$mine, $theirs], 'Instant');

        $this->assertSame([0, 3], $this->damage($mine, $theirs));
    }

    /** `Target creature gets +2/+2 …. Another target creature gets -2/-2 …`: two creatures. */
    public function testAnotherTargetInALaterSentence(): void
    {
        [$one, $other] = [$this->creature(0, 2, 5), $this->creature(1, 3, 5)];
        $spell = $this->made(0, 'Instant', 'Target creature gets +2/+2 until end of turn. Another target creature gets -2/-2 until end of turn.', zone: GameObject::HAND);
        $this->game->priority = 0;
        try {
            $this->game->cast(0, $spell, 0, ["o:{$one}", "o:{$one}"]);
            $this->fail('It is another one.');
        } catch (GameException) {
            $this->play($spell, [$one, $other]);
        }

        $this->assertSame([4, 1], [$this->game->power($this->game->objects[$one]), $this->game->power($this->game->objects[$other])]);
    }

    /** `any other target` is any but the card itself. */
    public function testAnyOtherTarget(): void
    {
        $hulk = $this->creature(0, 1, 1, '{0}: CARDNAME deals 2 damage to any other target.');
        $theirs = $this->creature(1, 1, 1);
        $options = $this->game->targetOptions(0, 'any_other', null, $hulk);
        sort($options);

        $this->assertSame(["o:{$theirs}", 'p:0', 'p:1'], $options);
        $this->game->priority = 0;
        $this->game->activate(0, $hulk, 0, ['p:1']);
        $this->settle();
        $this->assertSame(18, $this->life(1));
    }

    /** `You may have CARDNAME assign its combat damage as though it weren't blocked.`: asked in each damage step. */
    public function testABlockedCreatureStrikesWhatItAttacks(): void
    {
        $text = "Double strike\nYou may have CARDNAME assign its combat damage as though it weren't blocked.";
        [$worm, $wall] = [$this->creature(0, 5, 9, $text), $this->creature(1, 1, 9)];
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$worm]);
        $this->passToBlocks();
        $this->game->declareBlockers(1, [$wall => $worm]);
        foreach (['attacked', 'blockers'] as $word) {
            $this->passToChoice();
            $this->restore();
            $asked = $this->game->choiceAwaiting();
            $this->assertSame([0, 'strike', ['attacked', 'blockers']], [$asked['seat'], $asked['why'], $asked['options']]);
            $this->game->chooseWord(0, $asked['id'], $word);
        }

        $this->assertSame([15, [1, 5]], [$this->life(1), $this->damage($worm, $wall)]);
    }

    /** One that is not blocked is not asked about, nor one without power. */
    public function testNobodyIsAskedWhenItIsNotBlocked(): void
    {
        $this->made(0, 'Enchantment', "Creatures you control with trample have \"You may have this creature assign its combat damage as though it weren't blocked.\"");
        $worm = $this->creature(0, 5, 5, 'Trample');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$worm]);
        $this->passUntil(Step::EndCombat);

        $this->assertSame(15, $this->life(1));
    }

    /** `You may have creatures you control assign their combat damage this turn …` */
    public function testForATurn(): void
    {
        [$mine, $wall] = [$this->creature(0, 2, 2), $this->creature(1, 0, 9)];
        $this->cast("You may have creatures you control assign their combat damage this turn as though they weren't blocked.");
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$mine]);
        $this->passToBlocks();
        $this->game->declareBlockers(1, [$wall => $mine]);
        $this->passToChoice();
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'attacked');

        $this->assertSame(18, $this->life(1));
    }

    private function passToBlocks(): void
    {
        for ($i = 0; $i < 4 && $this->game->priority !== null; $i++) {
            $this->game->pass($this->game->priority);
        }
    }

    private function passToChoice(): void
    {
        for ($i = 0; $i < 6 && $this->game->choiceAwaiting() === null; $i++) {
            $this->game->pass($this->game->priority);
        }
    }
}
