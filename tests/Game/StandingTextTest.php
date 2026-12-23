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
 * What enters tapped, what untaps during another player's untap step and how
 * many cards a hand may have; and the small wordings that came with them.
 *
 * @covers \MTGPocket\Game\StandingText
 * @covers \MTGPocket\Game\Standing
 */
final class StandingTextTest extends CopyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->game->setAutoPass(0, false);
        $this->game->setAutoPass(1, false);
    }

    private function isTapped(int $id): bool
    {
        return $this->game->objects[$id]->tapped;
    }

    /** Lets a player cast a permanent for nothing, and says whether it entered tapped. */
    private function entersTapped(int $seat, string $type, array $more = []): bool
    {
        $id = $this->made($seat, $type, '', $more, GameObject::HAND);
        $land = str_starts_with($type, 'Land') || str_starts_with($type, 'Basic Land');
        if ($land) {
            $this->game->landPlayed = false;
            $this->game->playLand($seat, $id);
        } else {
            $this->game->cast($seat, $id);
        }
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($id));

        return $this->isTapped($id);
    }

    /** Fills a hand up to so many cards. */
    private function handOf(int $seat, int $cards): void
    {
        while (count($this->game->players[$seat]->hand) < $cards) {
            $this->made($seat, 'Land', '', [], GameObject::HAND);
        }
    }

    public function testWhatEntersTapped(): void
    {
        $rule = $this->made(1, 'Enchantment', 'Artifacts and nonbasic lands your opponents control enter tapped.');
        $this->assertFalse($this->entersTapped(0, 'Creature — Bear'));
        $this->assertTrue($this->entersTapped(0, 'Artifact'));
        $this->assertTrue($this->entersTapped(0, 'Artifact Creature — Golem'));
        $this->assertTrue($this->entersTapped(0, 'Land — Desert'));
        $this->restore();

        // It is about what its opponents control, and only while it is there.
        $this->game->objects[$rule]->controller = 0;
        $this->assertFalse($this->entersTapped(0, 'Artifact'));
        $this->game->objects[$rule]->controller = 1;
        $this->does('Destroy target enchantment.', [$rule]);
        $this->assertFalse($this->entersTapped(0, 'Artifact'));
    }

    public function testBasicLandsAreLeftAlone(): void
    {
        $this->made(1, 'Creature — Archon', 'Nonbasic lands your opponents control enter tapped.');
        $this->assertFalse($this->entersTapped(0, 'Basic Land — Forest'));
    }

    public function testThePermanentThatSaysSoEntersUntapped(): void
    {
        $orb = $this->does('Permanents enter tapped.', type: 'Artifact');
        $this->assertFalse($this->isTapped($orb));
        $this->assertTrue($this->entersTapped(0, 'Enchantment'));
    }

    public function testForOneTurn(): void
    {
        $this->does('Permanents enter tapped this turn.');
        $this->assertTrue($this->entersTapped(0, 'Creature — Bear'));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertFalse($this->entersTapped(0, 'Creature — Bear'));
    }

    public function testUntapsDuringEachOtherPlayersUntapStep(): void
    {
        $this->made(0, 'Creature — Spirit', "Untap all creatures and lands you control during each other player's untap step.");
        [$bear, $relic, $land, $stunned, $theirs] = [
            $this->bear(0), $this->made(0, 'Artifact'), $this->made(0, 'Land'), $this->bear(0), $this->bear(1),
        ];
        foreach ([$bear, $relic, $land, $stunned, $theirs] as $id) {
            $this->game->objects[$id]->tapped = true;
        }
        $this->game->objects[$stunned]->addCounters('stun', 1);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([false, true, false, true, false], array_map($this->isTapped(...), [$bear, $relic, $land, $stunned, $theirs]));
        // Its stun counter was removed instead.
        $this->assertSame(0, $this->game->objects[$stunned]->counter('stun'));
    }

    public function testUntapsAlongOnlyUnderItsCondition(): void
    {
        $quest = $this->made(0, 'Enchantment', "As long as there are four or more quest counters on this enchantment, untap all creatures you control during each other player's untap step.");
        $bear = $this->bear(0);
        $this->game->objects[$bear]->tapped = true;
        $this->game->objects[$quest]->addCounters('quest', 3);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertTrue($this->isTapped($bear));
        $this->passUntil(Step::Upkeep, 3);
        $this->game->objects[$bear]->tapped = true;
        $this->game->objects[$quest]->addCounters('quest', 1);
        $this->passUntil(Step::Upkeep, 4);
        $this->assertFalse($this->isTapped($bear));
    }

    /**
     * @dataProvider handSizes
     *
     * @param array<int, string[]> $rules The texts of what each player controls.
     */
    public function testHowManyCardsAHandMayHave(array $rules, int $discards): void
    {
        foreach ($rules as $seat => $texts) {
            foreach ($texts as $text) {
                $this->made($seat, 'Artifact', $text);
            }
        }
        $this->handOf(0, 12);
        if ($discards === 0) {
            $this->passUntil(Step::Upkeep, 2);
            $this->assertCount(12, $this->game->players[0]->hand);

            return;
        }
        $this->passUntil(Step::Cleanup);
        $this->restore();
        $this->assertSame($discards, $this->game->discardCount());
    }

    public static function handSizes(): iterable
    {
        yield 'as printed' => [[], 5];
        yield 'set' => [[0 => ['Your maximum hand size is ten.']], 2];
        yield 'more, twice' => [[0 => ['Your maximum hand size is increased by two.', 'Your maximum hand size is increased by one.']], 2];
        yield 'less' => [[1 => ["Each opponent's maximum hand size is reduced by seven."]], 12];
        yield 'not below none' => [[1 => ["Each opponent's maximum hand size is reduced by seven.", "Each opponent's maximum hand size is reduced by two."]], 12];
        yield 'of the other player' => [[1 => ['Your maximum hand size is ten.'], 0 => ["Each opponent's maximum hand size is reduced by two."]], 5];
        yield 'none for anyone' => [[1 => ['Players have no maximum hand size.']], 0];
        yield 'none for the other one' => [[1 => ['You have no maximum hand size.']], 5];
        yield 'counted' => [[0 => ['Your maximum hand size is equal to the number of artifacts you control.', '']], 10];
    }

    public function testNoMaximumHandSizeForTheRestOfTheGame(): void
    {
        $this->does('You have no maximum hand size for the rest of the game.');
        $this->handOf(0, 12);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertGreaterThanOrEqual(12, count($this->game->players[0]->hand));
        $this->restore();
        $this->passUntil(Step::Upkeep, 4);
        $this->assertGreaterThanOrEqual(12, count($this->game->players[0]->hand));
    }

    public function testRegeneratesATargetAndAGroup(): void
    {
        [$bear, $elf] = [$this->bear(0), $this->bear(0, 'Elf', '', [], 'Creature — Elf')];
        $this->does('Target creature gets +1/+1 until end of turn. Regenerate it.', [$bear]);
        $this->does('Destroy all creatures.');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($bear), $this->zone($elf)]);
        $this->assertTrue($this->isTapped($bear));

        $elf = $this->bear(0, 'Elf', '', [], 'Creature — Elf');
        $this->does('Regenerate each Elf you control.');
        $this->does('Destroy all creatures.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($bear), $this->zone($elf)]);
    }

    public function testAlwaysRegeneratesUnlessItCant(): void
    {
        $knight = $this->bear(0, 'Knight', "If this creature would be destroyed, regenerate it.\n{0}: This creature can't be regenerated this turn. Only your opponents may activate this ability.");
        $this->does('Destroy target creature.', [$knight]);
        $this->does('Destroy target creature.', [$knight]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($knight));
        $this->assertFalse($this->game->canActivate(0, $knight, 0));
        $this->game->pass(0);
        $this->game->activate(1, $knight, 0);
        $this->settle();
        $this->does('Destroy target creature.', [$knight]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($knight));
    }

    public function testDestroyedForGood(): void
    {
        $knight = $this->bear(0, 'Knight', 'If this creature would be destroyed, regenerate it.');
        $this->does("Destroy target creature. That creature can't be regenerated.", [$knight]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($knight));
    }

    public function testRecruit(): void
    {
        [$land, $bear] = [$this->made(0, 'Land', '', [], GameObject::HAND), $this->bear(0, zone: GameObject::HAND)];
        $this->does('Recruit.');
        $this->game->discard(0, [$land]);
        $this->settle();
        $this->assertSame([], $this->tokens(0));
        $this->does('Recruit.');
        $this->game->discard(0, [$bear]);
        $this->settle();
        $this->assertSame(['Human Soldier Token 1/1 W Token Creature — Human Soldier'], array_map($this->is(...), $this->tokens(0)));
    }

    public function testBeamMeUp(): void
    {
        $spell = $this->made(0, 'Sorcery', "You gain 3 life.\nBeam me up {0}", [], GameObject::GRAVEYARD);
        $theirs = $this->bear(1);
        $stuck = $this->bear(0);
        $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature can't be beamed up.");
        $aura = array_key_last($this->game->objects);
        $this->game->objects[$aura]->attachedTo = $stuck;
        $this->assertFalse($this->game->canCast(0, $spell, 'fb'));
        $bear = $this->bear(0);
        $this->game->cast(0, $spell, 0, [], 'fb');
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::EXILE], array_map($this->zone(...), [$bear, $stuck, $theirs, $spell]));
        $this->assertSame(23, $this->life(0));
    }

    public function testDilemmas(): void
    {
        $this->made(0, 'Enchantment', "Whenever you face a dilemma, you gain 1 life.\nAt the beginning of your end step, create a 1/1 red Officer creature token for each dilemma you've faced this turn.");
        $relic = $this->made(0, 'Artifact', "{0}: Choose one —\n• You gain 10 life.\n• Draw a card.\n{0}: You gain 100 life.");
        $modal = "Choose one or both —\n• You gain 10 life.\n• Draw a card.";
        $this->game->cast(0, $this->made(0, 'Sorcery', $modal, [], GameObject::HAND), 0, [], 'm0+1');
        $this->settle();
        // Once for the spell, however many modes it has.
        $this->assertSame(31, $this->life(0));
        $this->game->activate(0, $relic, 0);
        $this->settle();
        $this->assertSame(42, $this->life(0));
        // One ability with nothing to choose is no dilemma, nor is one of the opponent's.
        $this->game->activate(0, $relic, 2);
        $this->settle();
        $this->assertSame(142, $this->life(0));
        $this->assertStringNotContainsString('as a mode', implode(' ', $this->game->log));
        $this->made(0, 'Creature — Bear', "When this creature enters, choose one —\n• You gain 10 life.\n• Draw a card.", [], GameObject::HAND);
        $this->game->cast(0, array_key_last($this->game->objects));
        $this->settle();
        $this->game->chooseMode(0, 0);
        $this->settle();
        $this->assertSame(153, $this->life(0));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertCount(3, $this->tokens(0));
    }

    public function testWhoCrewedItThisTurn(): void
    {
        $car = $this->made(0, 'Artifact — Vehicle', "Whenever this Vehicle attacks, put a +1/+1 counter on target creature that crewed it this turn.\nCrew 2", ['power' => '3', 'toughness' => '3']);
        $other = $this->made(0, 'Artifact — Vehicle', 'Crew 2', ['power' => '3', 'toughness' => '3']);
        [$driver, $elsewhere, $idle] = [$this->bear(0), $this->bear(0), $this->bear(0)];
        foreach ([$car, $other] as $vehicle) {
            $this->game->objects[$vehicle]->sick = false;
        }
        foreach ([[$car, $driver], [$other, $elsewhere]] as [$vehicle, $by]) {
            foreach (array_diff([$driver, $elsewhere, $idle], [$by]) as $id) {
                $this->game->objects[$id]->tapped = true;
            }
            $this->game->activate(0, $vehicle, 0);
            $this->settle();
            $this->assertTrue($this->isTapped($by));
            $this->game->objects[$elsewhere]->tapped = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$car]);
        $this->settle();
        // With one it can be, it is that one.
        $this->assertSame([1, 0, 0], array_map(fn (int $id) => $this->game->objects[$id]->counter('+1/+1'), [$driver, $elsewhere, $idle]));
    }

    public function testLoyaltyAbilitiesGivenToPlaneswalkers(): void
    {
        $this->made(0, 'Enchantment', 'Planeswalkers you control have "[−4]: Create a 4/4 green Beast creature token with trample."');
        $walker = $this->made(0, 'Legendary Planeswalker — Zed', '+1: You gain 1 life.', ['loyalty' => '5']);
        $this->game->objects[$walker]->counters['loyalty'] = 5;
        $this->game->activate(0, $walker, 1);
        $this->settle();
        $this->assertSame([1, 1], [count($this->tokens(0)), $this->game->objects[$walker]->counter('loyalty')]);
        // One loyalty ability each turn, whoever gave it.
        $this->assertFalse($this->game->canActivate(0, $walker, 0));
    }

    public function testATargetWhichThatPlayerControls(): void
    {
        [$mine, $theirs] = [$this->bear(0), $this->bear(1)];
        $walker = $this->made(1, 'Planeswalker — Zed', '', ['loyalty' => '5']);
        $this->game->objects[$walker]->counters['loyalty'] = 5;
        $text = "This spell deals 2 damage to target player or planeswalker and 2 damage to target creature that player or that planeswalker's controller controls.";
        $blaze = fn (): int => $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $spell = $blaze();
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ['p:1', "o:{$mine}"]));
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ['p:0', "o:{$theirs}"]));
        $this->game->cast(0, $spell, 0, ["o:{$walker}", "o:{$theirs}"]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, 3], [$this->zone($mine), $this->zone($theirs), $this->game->objects[$walker]->counter('loyalty')]);
        // With nothing there that player controls, they can't be chosen.
        $spell = $blaze();
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ['p:1', "o:{$mine}"]));
    }

    public function testEachCreatureOfAPlaneswalkersController(): void
    {
        [$mine, $theirs] = [$this->bear(0), $this->bear(1)];
        $walker = $this->made(1, 'Planeswalker — Zed', '', ['loyalty' => '5']);
        $this->game->objects[$walker]->counters['loyalty'] = 5;
        $this->does("This spell deals 2 damage to target player or planeswalker and each creature that player or that planeswalker's controller controls.", [$walker]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, 3, 20], [$this->zone($mine), $this->zone($theirs), $this->game->objects[$walker]->counter('loyalty'), $this->life(1)]);
    }

    public function testWhatIsWornGetsTheBonusNotWhatIsWearing(): void
    {
        $censer = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +1/+1.\nAs long as equipped creature is a Human, it gets an additional +1/+0.\nEquip {0}");
        $cleaver = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +3/+0. As long as it's red, it has lifelink.\nEquip {0}");
        $human = $this->bear(0, 'Human', '', [], 'Creature — Human');
        $red = $this->bear(0, 'Goblin', '', ['colors' => ['R'], 'manaCost' => '{R}'], 'Creature — Goblin');
        foreach ([$censer, $cleaver] as $gear) {
            $this->game->activate(0, $gear, 0, ["o:{$human}"]);
            $this->settle();
        }
        $this->assertSame([7, 3], [$this->game->power($this->game->objects[$human]), $this->game->toughness($this->game->objects[$human])]);
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$human], 'lifelink'));
        $this->game->activate(0, $cleaver, 0, ["o:{$red}"]);
        $this->settle();
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$red], 'lifelink'));
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$cleaver], 'lifelink'));
    }

    public function testAnotherCounterOfEachKind(): void
    {
        $text = 'For each kind of counter on target permanent or player, give that permanent or player another counter of that kind.';
        $bear = $this->bear(1);
        $this->game->objects[$bear]->addCounters('+1/+1', 2);
        $this->game->objects[$bear]->addCounters('stun', 1);
        $this->does($text, [$bear]);
        $this->assertSame([3, 2], [$this->game->objects[$bear]->counter('+1/+1'), $this->game->objects[$bear]->counter('stun')]);
        $this->game->players[1]->poison = 3;
        $this->game->cast(0, $this->made(0, 'Sorcery', $text, [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
        $this->assertSame([4, 0], [$this->game->players[1]->poison, $this->game->players[1]->energy]);
    }

    public function testEnoughCountersOnItself(): void
    {
        $map = $this->made(0, 'Artifact', '{0}: Put a landmark counter on this artifact. Then if there are three or more landmark counters on it, remove those counters and create three Treasure tokens.');
        foreach ([1, 2, 0] as $left) {
            $this->game->activate(0, $map, 0);
            $this->settle();
            $this->assertSame($left, $this->game->objects[$map]->counter('landmark'));
        }
        $this->assertCount(3, $this->tokens(0));
    }

    public function testCardsInOpponentsGraveyards(): void
    {
        $scavenger = $this->made(0, 'Creature — Vampire', "This creature's power is equal to 1 plus the number of card types among cards in your opponents' graveyards.", ['power' => '*', 'toughness' => '3']);
        $wight = $this->made(0, 'Creature — Zombie', "This creature gets +1/+1 for each creature card in your opponents' graveyards.");
        $this->bear(1, zone: GameObject::GRAVEYARD);
        $this->made(1, 'Land', '', [], GameObject::GRAVEYARD);
        $this->made(0, 'Artifact Creature — Golem', '', [], GameObject::GRAVEYARD);
        $this->assertSame([3, 3], [$this->game->power($this->game->objects[$scavenger]), $this->game->power($this->game->objects[$wight])]);
        $this->does("Exile all opponents' graveyards.");
        $this->assertSame([1, 2], [$this->game->power($this->game->objects[$scavenger]), $this->game->power($this->game->objects[$wight])]);
        $this->assertNotSame([], $this->game->players[0]->graveyard);
    }

    public function testCastDuringSomeoneElsesTurn(): void
    {
        $this->made(0, 'Creature — Kithkin', "Whenever a player casts a spell, if it's not their turn, this creature deals 4 damage to them.");
        $trick = fn (int $seat): int => $this->made($seat, 'Instant', 'Draw a card.', [], GameObject::HAND);
        $this->game->cast(0, $trick(0));
        $this->settle();
        $this->assertSame([20, 20], [$this->life(0), $this->life(1)]);
        $this->game->pass(0);
        $this->game->cast(1, $trick(1));
        $this->settle();
        $this->assertSame([20, 16], [$this->life(0), $this->life(1)]);
        $this->passUntil(Step::Upkeep, 2);
        $this->game->cast(1, $trick(1));
        $this->settle();
        $this->assertSame([20, 16], [$this->life(0), $this->life(1)]);
        $this->game->pass(1);
        $this->game->cast(0, $trick(0));
        $this->settle();
        $this->assertSame([16, 16], [$this->life(0), $this->life(1)]);
    }
}
