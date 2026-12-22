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
 * What asks how much mana was spent on a spell or an ability, of which
 * colors, and from what.
 *
 * @covers \MTGPocket\Game\SpentText
 * @covers \MTGPocket\Game\GameObject
 * @covers \MTGPocket\Game\ManaSources
 */
final class ManaSpentTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->passUntil(Step::PrecombatMain);
        // Only what a test puts there can be played or discarded.
        foreach ([0, 1] as $seat) {
            foreach ($this->game->players[$seat]->hand as $id) {
                $this->game->objects[$id]->zone = GameObject::LIBRARY;
                array_unshift($this->game->players[$seat]->library, $id);
            }
            $this->game->players[$seat]->hand = [];
        }
    }

    /** Lands that each make one of these colors. */
    private function mana(string $colors, int $seat = 0, string $type = 'Land'): void
    {
        foreach (str_split($colors) as $color) {
            $this->made($seat, $type, "{T}: Add {{$color}}.");
        }
    }

    private function treasures(int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->made(0, 'Artifact — Treasure', '{T}, Sacrifice this artifact: Add one mana of any color.');
        }
    }

    private function inHand(string $text, string $cost, string $type = 'Sorcery', array $more = [], int $seat = 0): int
    {
        return $this->made($seat, $type, $text, $more + ['manaCost' => $cost], GameObject::HAND);
    }

    private function creature(int $seat, string $text = '', int $power = 2, int $toughness = 2, string $type = 'Creature — Bear', array $more = []): int
    {
        $id = $this->made($seat, $type, $text, $more + ['power' => (string) $power, 'toughness' => (string) $toughness]);
        $this->game->objects[$id]->sick = false;

        return $id;
    }

    private function casts(int $id, array $targets = [], int $x = 0): void
    {
        $this->game->cast(0, $id, $x, $targets);
        $this->settle();
    }

    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    private function held(int $seat = 0): int
    {
        return count($this->game->players[$seat]->hand);
    }

    /** @dataProvider kinds */
    public function testWhatIsWrittenDown(string $spent, string $what, int $n): void
    {
        $this->assertSame($n, GameObject::manaSpent($spent, $what));
    }

    public static function kinds(): array
    {
        return [
            'how much' => ['WURC:tt', 'spent', 4],
            'nothing' => ['', 'spent', 0],
            'colors' => ['WWUC:tt', 'spent_colors', 2],
            'the most of one color' => ['WWUC', 'spent_same', 2],
            'a pair of one color' => ['WWWWW', 'spent_per_WW', 2],
            'two colors at once' => ['RRG', 'spent_per_RG', 1],
            'colorless' => ['CCW', 'spent_per_C', 2],
            'from Treasures' => ['WUB:tct', 'spent_from_treasure', 2],
            'from snow' => ['WUB:tct', 'spent_from_snow', 0],
        ];
    }

    public function testManaFromATreasure(): void
    {
        $text = 'When this creature enters, if mana from a Treasure was spent to cast it, draw a card.';
        $first = $this->inHand($text, '{1}', 'Creature — Bear');
        $second = $this->inHand($text, '{1}', 'Creature — Bear');
        $this->mana('R');
        $this->casts($first);
        $this->assertSame(1, $this->held());
        $this->treasures(1);
        $this->casts($second);
        $this->assertSame(1, $this->held());
        $this->assertSame('t', explode(':', $this->game->objects[$second]->spent)[1]);
    }

    public function testManaSpentOnAnAbility(): void
    {
        $id = $this->creature(0, "{1}: Put a +1/+1 counter on this creature. If mana from a Treasure was spent to activate this ability, put two +1/+1 counters on it instead.\n{2}: Draw a card. If mana from a Treasure was spent to activate this ability, you gain 3 life.");
        $this->mana('RRR');
        $this->game->activate(0, $id, 1);
        $this->settle();
        $this->assertSame(20, $this->life(0));
        $this->mana('R');
        $this->game->activate(0, $id, 0);
        $this->settle();
        $this->assertSame(1, $this->counters($id));
        foreach ($this->game->permanents(0) as $land) {
            $land->tapped = $land->definition()->isLand();
        }
        $this->treasures(3);
        $this->game->activate(0, $id, 0);
        $this->settle();
        $this->assertSame(3, $this->counters($id));
        $this->game->activate(0, $id, 1);
        $this->settle();
        $this->assertSame(23, $this->life(0));
    }

    /** @dataProvider madeBy */
    public function testColorlessAndSnowMana(string $type, string $color, string $asks, int $life): void
    {
        $this->mana($color, 0, $type);
        $this->casts($this->inHand("You gain 1 life. If {$asks} was spent to cast this spell, you gain 4 life.", '{1}'));
        $this->assertSame($life, $this->life(0));
    }

    public static function madeBy(): array
    {
        return [
            'colorless' => ['Land', 'C', '{C}', 25],
            'not colorless' => ['Land', 'G', '{C}', 21],
            'snow' => ['Snow Land', 'G', '{S}', 25],
            'not snow' => ['Land', 'G', '{S}', 21],
        ];
    }

    public function testOneThingForEachColor(): void
    {
        $text = 'This spell deals 3 damage to each creature without flying if {R} was spent to cast this spell and 3 damage to each creature with flying if {G} was spent to cast this spell.';
        [$walks, $flies] = [$this->creature(1), $this->creature(1, 'Flying')];
        $first = $this->inHand($text, '{1}');
        $second = $this->inHand($text, '{1}');
        $this->mana('R');
        $this->casts($first);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($walks), $this->zone($flies)]);
        $this->mana('G');
        $this->casts($second);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($flies));
    }

    public function testCountersForEachPairOfOneColor(): void
    {
        [$a, $b, $c] = [$this->creature(0), $this->creature(0), $this->creature(0)];
        $id = $this->inHand("This creature enters with a +1/+1 counter on it for each {G}{G} spent to cast it.\nWhen this creature enters, choose up to two other target creatures you control. For each {W}{W} spent to cast this creature, put a +1/+1 counter on each of them.", '{7}', 'Creature — Construct');
        $this->mana('GGWWWWR');
        $this->game->cast(0, $id, 0, []);
        $this->resolveOne();
        $this->game->chooseTriggerTargets(0, ["o:{$a}", "o:{$b}"]);
        $this->settle();
        $this->assertSame([1, 2, 2, 0], array_map(fn (int $one) => $this->counters($one), [$id, $a, $b, $c]));
    }

    public function testLessManaThanItsManaValue(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a player casts a spell, if the amount of mana spent to cast it was less than its mana value, this enchantment deals 3 damage to that player.');
        $this->made(0, 'Artifact', 'Creature spells you cast cost {2} less to cast.');
        $this->mana('RRRR');
        $this->casts($this->inHand('You gain 1 life.', '{2}'));
        $this->assertSame(21, $this->life(0));
        $this->casts($this->inHand('', '{4}', 'Creature — Bear'));
        $this->assertSame(18, $this->life(0));
    }

    public function testManaSpentOnTheTarget(): void
    {
        $counter = 'Counter target spell. If the amount of mana spent to cast that spell was less than its mana value, you draw a card.';
        $this->mana('UU', 1);
        $first = $this->inHand($counter, '{1}', 'Instant', [], 1);
        $second = $this->inHand($counter, '{1}', 'Instant', [], 1);
        $this->mana('RR');
        $before = $this->held(1);
        foreach ([[$first, '{1}', 1], [$second, '{0}', 1]] as [$answer, $cost, $drawn]) {
            $spell = $this->inHand($cost === '{0}' ? 'Affinity for lands' : '', $cost === '{0}' ? '{3}' : $cost, 'Creature — Bear');
            $this->game->cast(0, $spell);
            $this->game->pass(0);
            $this->game->cast(1, $answer, 0, ["s:{$this->game->stack[0]['id']}"]);
            $this->resolveOne();
            $this->assertSame(GameObject::GRAVEYARD, $this->zone($spell));
        }
        // One card each to counter with, and one drawn.
        $this->assertSame($before - 2 + 1, $this->held(1));
    }

    public function testACreatureSpellEntersWithMore(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you cast a creature spell, that creature enters with X additional +1/+1 counters on it, where X is the number of colors of mana spent to cast it.');
        $this->mana('RGG');
        $id = $this->inHand('', '{3}', 'Creature — Bear');
        $this->casts($id);
        $this->assertSame(2, $this->counters($id));
    }

    public function testOthersEnterWithMoreForTreasures(): void
    {
        $this->creature(0, 'Other creatures you control enter with an additional +1/+1 counter on them for each mana from a Treasure spent to cast them.');
        $this->mana('R');
        $this->treasures(2);
        $id = $this->inHand('', '{3}', 'Creature — Bear');
        $this->casts($id);
        $this->assertSame(2, $this->counters($id));
        $this->assertSame(0, $this->counters($this->creature(0)));
    }

    public function testReturnedWithMoreUnderACondition(): void
    {
        $text = 'Return target creature card from your graveyard to the battlefield. If {G} was spent to cast this spell, that creature enters with an additional +1/+1 counter on it.';
        foreach (['R' => 0, 'G' => 1] as $color => $n) {
            $dead = $this->made(0, 'Creature — Bear', '', [], GameObject::GRAVEYARD);
            $this->mana($color);
            $this->casts($this->inHand($text, '{1}'), ["o:{$dead}"]);
            $this->assertSame([GameObject::BATTLEFIELD, $n], [$this->zone($dead), $this->counters($dead)]);
        }
    }

    public function testACopyOfWhatTheManaReaches(): void
    {
        [$small, $big] = [$this->creature(1, '', 3, 3, 'Creature — Bear', ['manaCost' => '{2}']), $this->creature(1, '', 6, 6, 'Creature — Bear', ['manaCost' => '{6}'])];
        $this->mana('UUU');
        $id = $this->inHand("You may have this creature enter as a copy of any creature on the battlefield with mana value less than or equal to the amount of mana spent to cast this creature, except it's a Bird in addition to its other types and it has flying.", '{X}{U}', 'Creature — Bird', ['power' => '1', 'toughness' => '1']);
        $this->game->cast(0, $id, 2);
        $this->resolveOne();
        $choice = $this->game->choiceAwaiting();
        $this->assertContains($small, $choice['cards']);
        $this->assertNotContains($big, $choice['cards']);
        $this->game->choosePick(0, $choice['id'], $small);
        $this->assertSame(3, $this->game->power($this->game->objects[$id]));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$id], 'flying'));
    }

    public function testDistributedAmongYourCreaturesAsItResolves(): void
    {
        [$a, $b] = [$this->creature(0), $this->creature(0)];
        $this->creature(1);
        $this->mana('GGG', 0, 'Snow Land');
        $this->game->cast(0, $this->inHand('Distribute X +1/+1 counters among any number of creatures you control, where X is the amount of {S} spent to cast this spell.', '{3}'));
        $this->resolveOne();
        foreach ([$a, $b, $a] as $one) {
            $this->restore();
            $choice = $this->game->choiceAwaiting();
            $this->assertSame([$a, $b], $choice['cards']);
            $this->game->choosePick(0, $choice['id'], $one);
        }
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([2, 1], [$this->counters($a), $this->counters($b)]);
    }

    public function testTheFirstOfTwoTargets(): void
    {
        $text = "Put a +1/+1 counter on target creature you control, then it fights target creature you don't control.\nIf at least three green mana was spent to cast this spell, the creature you control gains indestructible until end of turn.";
        [$mine, $theirs] = [$this->creature(0, '', 2, 6), $this->creature(1, '', 1, 5)];
        $this->mana('GGG');
        $this->casts($this->inHand($text, '{3}'), ["o:{$mine}", "o:{$theirs}"]);
        $this->assertSame([1, 3], [$this->game->objects[$mine]->damage, $this->game->objects[$theirs]->damage]);
        $this->assertSame([true, false], array_map(fn (int $id) => $this->game->hasKeyword($this->game->objects[$id], 'indestructible'), [$mine, $theirs]));
    }

    public function testChosenCreaturesFightEachOther(): void
    {
        [$mine, $theirs] = [$this->creature(0, '', 2, 6), $this->creature(1, '', 1, 5)];
        $this->mana('GG');
        $this->casts($this->inHand("Choose target creature you control and target creature you don't control. If you control two or more lands, put two +1/+1 counters on the creature you control. Then those creatures fight each other.", '{1}'), ["o:{$mine}", "o:{$theirs}"]);
        $this->assertSame([2, 0, 1, 4], [$this->counters($mine), $this->counters($theirs), $this->game->objects[$mine]->damage, $this->game->objects[$theirs]->damage]);
        // Without the first of them, nothing is dealt.
        $this->casts($this->inHand('Choose target creature you control and target creature an opponent controls. The creature you control deals damage equal to its power to the creature an opponent controls.', '{1}'), ["o:{$mine}", "o:{$theirs}"]);
        $this->assertSame([GameObject::GRAVEYARD, 1], [$this->zone($theirs), $this->game->objects[$mine]->damage]);
    }

    public function testFrozenUnderACondition(): void
    {
        $text = "Tap target creature. If {S} was spent to cast this spell, that creature doesn't untap during its controller's next untap step.";
        foreach (['Land' => false, 'Snow Land' => true] as $type => $frozen) {
            $id = $this->creature(1);
            $this->mana('U', 0, $type);
            $this->casts($this->inHand($text, '{1}'), ["o:{$id}"]);
            $this->assertSame([true, $frozen], [$this->game->objects[$id]->tapped, $this->game->objects[$id]->frozen]);
        }
    }

    public function testAsMuchAsTheTargetSays(): void
    {
        $id = $this->creature(1, '', 3, 4);
        $this->mana('BBB');
        $library = count($this->game->players[1]->library);
        $this->casts($this->inHand("Destroy target creature. Its controller mills cards equal to that creature's power.", '{1}'), ["o:{$id}"]);
        $this->assertSame($library - 3, count($this->game->players[1]->library));
        $id = $this->creature(1, '', 3, 4);
        $this->casts($this->inHand('Destroy target creature. Its controller loses life equal to its power plus its toughness.', '{1}'), ["o:{$id}"]);
        $this->assertSame([20, 13], [$this->life(0), $this->life(1)]);
        $id = $this->creature(1, '', 5, 4);
        $this->casts($this->inHand("Destroy target creature. This spell deals damage to that creature's controller equal to the creature's power.", '{1}'), ["o:{$id}"]);
        $this->assertSame([20, 8], [$this->life(0), $this->life(1)]);
    }

    public function testLifeForEachOfOnesOwn(): void
    {
        $this->creature(0);
        array_map(fn () => $this->creature(1), range(1, 3));
        $this->mana('BB');
        $this->casts($this->inHand('Each player loses 2 life for each creature they control if {B} was spent to cast this spell.', '{1}'));
        $this->assertSame([18, 14], [$this->life(0), $this->life(1)]);
        $this->casts($this->inHand('Each player loses 1 life for each creature they control if {R} was spent to cast this spell.', '{1}'));
        $this->assertSame([18, 14], [$this->life(0), $this->life(1)]);
    }

    public function testAnOpponentMayPutACardOntoTheBattlefield(): void
    {
        $bear = $this->inHand('', '{1}', 'Creature — Bear', [], 1);
        $this->inHand('', '{1}', 'Artifact', [], 1);
        $this->mana('G');
        $this->game->cast(0, $this->inHand('When this creature enters, each other player may put a creature card from their hand onto the battlefield.', '{1}', 'Creature — Beast'));
        $this->settle();
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([1, [$bear], 0], [$choice['seat'], $choice['cards'], $choice['min']]);
        $this->restore();
        $this->game->chooseSacrifice(1, $choice['id'], [$bear]);
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($bear), $this->game->objects[$bear]->controller]);
    }

    public function testWhatIsAskedAsItIsCast(): void
    {
        $text = 'When you cast this spell, if {C} was spent to cast it, create two 0/1 colorless Eldrazi Spawn creature tokens with "Sacrifice this token: Add {C}."';
        foreach (['R' => 0, 'C' => 2] as $color => $n) {
            $this->mana($color);
            $this->casts($this->inHand($text, '{1}', 'Creature — Eldrazi'));
            $this->assertCount($n, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isToken()));
        }
    }
}
