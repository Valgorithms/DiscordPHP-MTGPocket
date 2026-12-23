<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Tests\Game;

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/**
 * Counters that are moved, as many as their player likes, or put on and taken off kind by kind; what was blocked by
 * what; attackers that become blocked by an effect; and what is exiled until something leaves.
 *
 * @covers \MTGPocket\Game\CounterText
 * @covers \MTGPocket\Game\Counters
 * @covers \MTGPocket\Game\Effects\CounterEffects
 * @covers \MTGPocket\Game\Combat
 * @covers \MTGPocket\Game\ShuffleText
 * @covers \MTGPocket\Game\ThisWayText
 */
final class MovingCountersTest extends CopyTestCase
{
    /** @param array<string, int> $counters */
    private function with(int $seat, array $counters, string $name = 'Bear', string $text = ''): int
    {
        $id = $this->bear($seat, $name, $text);
        foreach ($counters as $kind => $n) {
            $this->game->objects[$id]->addCounters($kind, $n);
        }

        return $id;
    }

    /** @return array<string, int> */
    private function counters(int $id): array
    {
        return array_filter($this->game->objects[$id]->counters);
    }

    private function says(string $word, string $why): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['word', $why], [$choice['type'], $choice['why']]);
        $this->game->chooseWord($choice['seat'], $choice['id'], $word);
        $this->settle();
    }

    /** Aetherborn Marauder: asked of each other permanent, and all move at once. */
    public function testAsManyAsItsPlayerLikesAreMoved(): void
    {
        [$one, $two, $theirs] = [$this->with(0, ['+1/+1' => 3]), $this->with(0, ['+1/+1' => 1, 'flying' => 1], 'Wolf'), $this->with(1, ['+1/+1' => 5])];
        $marauder = $this->does('When CARDNAME enters, move any number of +1/+1 counters from other permanents you control onto CARDNAME.', type: 'Creature — Vampire Rogue');
        $this->assertSame(['0', '1', '2', '3'], $this->game->choiceAwaiting()['options']);
        $this->assertStringContainsString('The +1/+1 counters of **Bear**', (new \ReflectionMethod(MatchMessageBuilder::class, 'prompt'))->invoke(null, $this->game, 0, 'word', []));
        $this->rejects(fn () => $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], '4'));
        $this->says('2', 'moved');
        $this->assertSame(['+1/+1' => 3], $this->counters($one), 'Nothing moves before all is said.');
        $this->says('1', 'moved');

        $this->assertSame([['+1/+1' => 1], ['flying' => 1], ['+1/+1' => 5], ['+1/+1' => 3]], array_map($this->counters(...), [$one, $two, $theirs, $marauder]));
    }

    /** Bioshift: both creatures have the same controller. */
    public function testTheyMoveBetweenCreaturesOfOnePlayer(): void
    {
        [$one, $two, $mine] = [$this->with(1, ['+1/+1' => 3]), $this->bear(1), $this->bear(0)];
        $text = 'Move any number of +1/+1 counters from target creature onto another target creature with the same controller.';
        $spell = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$one}", "o:{$mine}"]));
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$one}", "o:{$one}"]));
        $this->does($text, [$one, $two]);
        $this->says('3', 'moved');
        $this->assertSame([[], ['+1/+1' => 3]], array_map($this->counters(...), [$one, $two]));
    }

    /** Arcbound Fiend: from its target onto itself. */
    public function testOneIsTakenFromATarget(): void
    {
        $one = $this->with(1, ['+1/+1' => 2]);
        $fiend = $this->bear(0, 'Fiend', '{0}: Move a +1/+1 counter from target creature onto CARDNAME.');
        $this->game->activate(0, $fiend, 0, ["o:{$one}"]);
        $this->settle();
        $this->assertSame([['+1/+1' => 1], ['+1/+1' => 1]], array_map($this->counters(...), [$one, $fiend]));
    }

    /** Goldberry: at least one, of any kind; a card is drawn only when something moved. */
    public function testOneOrMoreAreMoved(): void
    {
        $two = $this->bear(0, 'Wolf');
        $goldberry = $this->with(0, ['+1/+1' => 1, 'flying' => 1], 'Goldberry', '{0}: Move one or more counters from CARDNAME onto another target permanent you control. If you do, draw a card.');
        $cards = count($this->game->players[0]->hand);
        $this->game->activate(0, $goldberry, 0, ["o:{$two}"]);
        $this->settle();
        $this->says('0', 'moved');
        $this->assertSame(['1'], $this->game->choiceAwaiting()['options'], 'One of them has to move.');
        $this->says('1', 'moved');
        $this->assertCount(1, $this->counters($two));
        $this->assertCount($cards + 1, $this->game->players[0]->hand);
        $this->game->objects[$goldberry]->counters = [];
        $this->game->activate(0, $goldberry, 0, ["o:{$two}"]);
        $this->settle();
        $this->assertCount($cards + 1, $this->game->players[0]->hand);
    }

    /** Quarry Hauler: more or less of each kind, one after another. */
    public function testEachKindIsPutOnOrTakenOff(): void
    {
        $theirs = $this->with(1, ['+1/+1' => 2, 'stun' => 1]);
        $this->does('For each kind of counter on target permanent, put another counter of that kind on it or remove one from it.', [$theirs]);
        $this->says('less', 'tally');
        $this->says('more', 'tally');
        $this->assertSame(['+1/+1' => 1, 'stun' => 2], $this->counters($theirs));
    }

    /** Winding Constrictor: whoever gives them, its player gets one more. */
    public function testAPlayerGetsOneMore(): void
    {
        $this->bear(1, 'Constrictor', 'If you would get one or more counters, you get that many plus one of each of those kinds of counters instead.');
        $this->does('Each player gets two poison counters.');
        $this->assertSame([2, 3], [$this->game->players[0]->poison, $this->game->players[1]->poison]);
    }

    /** You Cannot Pass!: what blocked, and what was blocked by a legendary creature; not after the turn. */
    public function testWhatWasBlockedByALegendaryCreature(): void
    {
        [$one, $two] = [$this->bear(0, more: ['toughness' => '9']), $this->bear(0, 'Wolf', more: ['toughness' => '9'])];
        $hero = $this->made(1, 'Legendary Creature — Wizard', '', ['toughness' => '9']);
        $other = $this->bear(1, 'Elk', more: ['toughness' => '9']);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$one, $two]);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$hero => $one, $other => $two]);
        $this->passUntil(Step::PostcombatMain);
        $text = 'Destroy target creature that blocked or was blocked by a legendary creature this turn.';
        $spell = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        foreach ([$two, $other, $hero] as $not) {
            $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$not}"]));
        }
        $this->does($text, [$one], type: 'Instant');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($one));
    }

    /** Curtain of Light: no combat damage is dealt to the player, and what waits for it triggers. */
    public function testAnAttackerBecomesBlocked(): void
    {
        $bear = $this->bear(0, 'Bear', 'Whenever CARDNAME becomes blocked, you gain 3 life.');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$bear]);
        $this->passUntil(Step::DeclareBlockers);
        $life = [$this->life(0), $this->life(1)];
        $this->does('Target unblocked attacking creature becomes blocked.', [$bear], type: 'Instant');
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([$life[0] + 3, $life[1]], [$this->life(0), $this->life(1)]);
    }

    /** Lumbering Battlement: any number of them, back when it leaves. */
    public function testTheyAreExiledUntilItLeaves(): void
    {
        [$one, $two, $theirs] = [$this->bear(0), $this->bear(0, 'Wolf'), $this->bear(1)];
        $beast = $this->does('When CARDNAME enters, exile any number of other nontoken creatures you control until it leaves the battlefield.', type: 'Creature — Beast');
        $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $theirs));
        $this->answer($one);
        $this->answer($two);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], [$this->zone($one), $this->zone($two)]);
        $this->does('Destroy target creature.', [$beast]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($one), $this->zone($two)]);
    }

    /** Orcish Bowmasters: not for the card of the draw step, but for the next one, and for any other. */
    public function testEveryCardButTheFirstOfADrawStep(): void
    {
        $this->bear(0, 'Archer', 'Whenever an opponent draws a card except the first one they draw in each of their draw steps, you gain 1 life.');
        $life = $this->life(0);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->settle();
        $this->assertSame($life, $this->life(0));
        $spell = $this->made(1, 'Sorcery', 'Draw two cards.', [], GameObject::HAND);
        $this->game->cast(1, $spell);
        $this->settle();
        $this->assertSame($life + 2, $this->life(0));
    }

    /** Endurance: the graveyard goes under the library, and the rest of the library stays as it is. */
    public function testAGraveyardGoesUnderTheLibrary(): void
    {
        $cards = [$this->bear(1, zone: GameObject::GRAVEYARD), $this->bear(1, 'Wolf', zone: GameObject::GRAVEYARD)];
        $library = $this->game->players[1]->library;
        $id = $this->made(0, 'Sorcery', 'Up to one target player puts all the cards from their graveyard on the bottom of their library in a random order.', [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ['p:1']);
        $this->settle();

        $this->assertSame([], $this->game->players[1]->graveyard);
        $this->assertSame($library, array_slice($this->game->players[1]->library, 2));
        $this->assertEqualsCanonicalizing($cards, array_slice($this->game->players[1]->library, 0, 2));
    }

    /** Kid Loki: hexproof for what its player put a counter on this turn, and only until the turn is over. */
    public function testWhatGotACounterThisTurn(): void
    {
        $this->bear(0, 'Loki', "Each creature you control that you've put one or more +1/+1 counters on this turn has hexproof.");
        [$one, $two] = [$this->bear(0), $this->with(0, ['+1/+1' => 1])];
        $this->does('Put a +1/+1 counter on target creature.', [$one]);
        $this->assertSame([true, false], array_map(fn (int $id) => $this->game->hasKeyword($this->game->objects[$id], 'hexproof'), [$one, $two]));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$one], 'hexproof'));
    }

    /** Hundred-Battle Veteran: three different kinds, wherever they are. */
    public function testKindsOfCountersAreCounted(): void
    {
        $veteran = $this->with(0, ['+1/+1' => 1], 'Veteran', 'As long as there are three or more different kinds of counters among creatures you control, CARDNAME gets +2/+4.');
        $two = $this->with(0, ['+1/+1' => 4, 'flying' => 1]);
        $this->with(1, ['trample' => 1]);
        $this->assertSame(3, $this->game->power($this->game->objects[$veteran]));
        $this->game->objects[$two]->addCounters('stun', 1);
        $this->assertSame(5, $this->game->power($this->game->objects[$veteran]));
    }

    public function testTheBotMovesAll(): void
    {
        $this->with(0, ['+1/+1' => 3]);
        $marauder = $this->does('When CARDNAME enters, move any number of +1/+1 counters from other permanents you control onto CARDNAME.', type: 'Creature — Vampire Rogue');
        $this->says(PracticeBot::word($this->game, 0, $this->game->choiceAwaiting()), 'moved');
        $this->assertSame(['+1/+1' => 3], $this->counters($marauder));
    }
}
