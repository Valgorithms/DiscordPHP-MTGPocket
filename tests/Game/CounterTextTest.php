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
use MTGPocket\Tutorial\PracticeBot;

/**
 * Which counters go on what, of any kind.
 *
 * @covers \MTGPocket\Game\CounterText
 * @covers \MTGPocket\Game\Effects\CounterEffects
 */
final class CounterTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** A card made for a test, whose whole text must be read. */
    private function made(int $seat, string $type, string $text = '', array $more = [], string $zone = GameObject::BATTLEFIELD): int
    {
        static $made = 0;
        $card = $more + ['name' => 'Counter Fixture '.++$made, 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
        $this->assertSame([], (new CardDefinition($card))->unsupported, $text);

        return $this->game->addCard($seat, $card, $zone)->id;
    }

    /** Resolves the stack, saving and loading before every step, until it is done or a player must choose. */
    private function settle(): void
    {
        for ($i = 0; $i < 12 && $this->game->stack !== [] && $this->game->choiceAwaiting() === null && $this->game->pendingTriggers === []; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->restore();
    }

    /** Casts a free spell with a text, and resolves it. */
    private function does(string $text, array $targets = [], string $type = 'Sorcery'): int
    {
        $id = $this->made(0, $type, $text, [], GameObject::HAND);
        $this->game->cast(0, $id, 0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();

        return $id;
    }

    /** Every counter on an object, by kind. */
    private function on(int $id): array
    {
        $counters = $this->game->objects[$id]->counters;
        ksort($counters);

        return $counters;
    }

    public function testCountersOfSeveralKindsGoOnOneTarget(): void
    {
        [$bear, $other] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        $this->does('Put two +1/+1 counters, a reach counter, and a first strike counter on target creature.', [$bear]);
        $this->assertSame(['+1/+1' => 2, 'first strike' => 1, 'reach' => 1], $this->on($bear));
        $this->assertSame([], $this->on($other));
        $this->assertSame([4, 4], [$this->game->power($this->game->objects[$bear]), $this->game->toughness($this->game->objects[$bear])]);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'first strike'));
    }

    public function testNothingHappensOnceTheTargetIsGone(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $spell = $this->made(0, 'Instant', 'Put a flying counter on target creature. Put a +1/+1 counter on it.', [], GameObject::HAND);
        $bolt = $this->made(0, 'Instant', 'Destroy target creature.', [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ["o:{$bear}"]);
        $this->game->cast(0, $bolt, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->game->objects[$bear]->zone);
        $this->assertSame([], $this->on($bear));
    }

    public function testSeveralTargetsMustDifferAndMayBeLeftOut(): void
    {
        [$one, $two] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        $this->does('Put a +1/+1 counter on each of up to two target creatures.', [$one, $two]);
        $this->assertSame([['+1/+1' => 1], ['+1/+1' => 1]], [$this->on($one), $this->on($two)]);
        $this->does('Put a +1/+1 counter on each of one or two target creatures.', [$two, '-']);
        $this->assertSame([['+1/+1' => 1], ['+1/+1' => 2]], [$this->on($one), $this->on($two)]);
        $twice = $this->made(0, 'Sorcery', 'Put a +1/+1 counter on each of one or two target creatures.', [], GameObject::HAND);
        foreach ([["o:{$one}", "o:{$one}"], ['-', "o:{$one}"], []] as $targets) {
            try {
                $this->game->cast(0, $twice, 0, $targets);
                $this->fail('Two different creatures, or one.');
            } catch (GameException) {
                $this->assertSame(GameObject::HAND, $this->game->objects[$twice]->zone);
            }
        }
    }

    public function testSeveralKindsOnEachOfSeveralTargets(): void
    {
        $bears = [$this->made(0, 'Creature — Bear'), $this->made(0, 'Creature — Bear'), $this->made(0, 'Creature — Bear')];
        $this->does('Put a +1/+1 counter and a flying counter on each of up to two target creatures.', array_slice($bears, 0, 2));
        $this->assertSame([['+1/+1' => 1, 'flying' => 1], ['+1/+1' => 1, 'flying' => 1], []], array_map($this->on(...), $bears));
    }

    public function testAnotherTargetIsAnotherOne(): void
    {
        [$one, $two] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        $text = 'Put a +1/+1 counter on target creature and a -1/-1 counter on another target creature.';
        $this->does($text, [$one, $two]);
        $this->assertSame([['+1/+1' => 1], ['-1/-1' => 1]], [$this->on($one), $this->on($two)]);
        $this->expectException(GameException::class);
        $this->does($text, [$one, $one]);
    }

    /**
     * @dataProvider groups
     *
     * @param string $where
     * @param bool[] $expected Whether your bear, your Elf, your land, their bear and the source get one.
     */
    public function testEachOfAGroup(string $where, array $expected): void
    {
        $source = $this->made(0, 'Creature — Elf', "{0}: Put an oil counter on {$where}.");
        $all = [$this->made(0, 'Creature — Bear'), $this->made(0, 'Creature — Elf'), $this->made(0, 'Land'), $this->made(1, 'Creature — Bear'), $source];
        $this->game->activate(0, $source, 0);
        $this->settle();
        $this->assertSame($expected, array_map(fn (int $id) => $this->on($id) === ['oil' => 1], $all));
    }

    public static function groups(): array
    {
        return [
            ['each creature you control', [true, true, false, false, true]],
            ['each other creature you control', [true, true, false, false, false]],
            ['each creature you control other than this creature', [true, true, false, false, false]],
            ['each Elf you control', [false, true, false, false, true]],
            ["each creature you don't control", [false, false, false, true, false]],
            ['each creature your opponents control', [false, false, false, true, false]],
            ['each creature', [true, true, false, true, true]],
            ['each land you control and an oil counter on this creature', [false, false, true, false, true]],
        ];
    }

    public function testACreatureYouControlIsChosenAsItResolvesAndIsNoTarget(): void
    {
        $shy = $this->made(0, 'Creature — Bear', 'Shroud');
        $bear = $this->made(0, 'Creature — Bear');
        $theirs = $this->made(1, 'Creature — Bear');
        $this->does('Put a +1/+1 counter on a creature you control. You gain 1 life.');
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['pick', 'one', [$shy, $bear]], [$this->game->decision(0), $choice['why'], $choice['cards']]);
        $this->assertNull($this->game->decision(1));
        foreach ([[1, $choice['id'], $shy], [0, $choice['id'], $theirs], [0, $choice['id'], null], [0, $choice['id'] + 1, $shy]] as [$seat, $id, $card]) {
            try {
                $this->game->choosePick($seat, $id, $card);
                $this->fail('Not a legal answer.');
            } catch (GameException) {
                $this->assertSame([[], []], [$this->on($shy), $this->on($theirs)]);
            }
        }
        $life = $this->game->players[0]->life;
        $this->game->choosePick(0, $choice['id'], $shy);
        $this->settle();
        $this->assertSame([['+1/+1' => 1], [], $life + 1], [$this->on($shy), $this->on($bear), $this->game->players[0]->life]);
    }

    public function testOneOfThemIsNotAsked(): void
    {
        $this->does('Put a +1/+1 counter on a creature you control. You gain 1 life.');
        $this->assertNull($this->game->choiceAwaiting());
        $bear = $this->made(0, 'Creature — Bear');
        $this->does('Put a +1/+1 counter on a creature you control.');
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(['+1/+1' => 1], $this->on($bear));
    }

    public function testOnlyAKickedSpellAsks(): void
    {
        [$one] = [$this->made(0, 'Creature — Bear'), $this->made(0, 'Creature — Bear')];
        $this->does("Kicker {0}\nIf this spell was kicked, put a +1/+1 counter on a creature you control.\nYou gain 1 life.");
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([], $this->on($one));
    }

    public function testThePracticeBotGivesWhatHurtsToTheLeast(): void
    {
        [$small, $big] = [$this->made(0, 'Creature — Bear'), $this->made(0, 'Creature — Bear', '', ['power' => '5', 'toughness' => '5'])];
        $this->does('Put a -1/-1 counter on a creature you control.');
        $this->assertTrue(PracticeBot::act($this->game, 0));
        $this->settle();
        $this->does('Put a +1/+1 counter on a creature you control.');
        $this->assertTrue(PracticeBot::act($this->game, 0));
        $this->assertSame([['-1/-1' => 1], ['+1/+1' => 1]], [$this->on($small), $this->on($big)]);
    }

    public function testCountersAreRemoved(): void
    {
        [$mine, $theirs] = [$this->made(0, 'Creature — Bear', '', ['toughness' => '4']), $this->made(1, 'Creature — Bear')];
        $this->game->objects[$mine]->counters = ['shield' => 1, '-1/-1' => 2];
        $this->game->objects[$theirs]->counters = ['stun' => 1, 'flying' => 1];
        $this->does('Remove a -1/-1 counter from target creature.', [$mine]);
        $this->assertSame(['-1/-1' => 1, 'shield' => 1], $this->on($mine));
        $this->does('Remove a -1/-1 counter from target creature.', [$theirs]);
        $this->assertSame(['flying' => 1, 'stun' => 1], $this->on($theirs));
        // Of any kind: what hurts from its own, what helps from another's.
        $this->does('Remove a counter from target permanent.', [$mine]);
        $this->does('Remove a counter from target permanent.', [$theirs]);
        $this->assertSame([['shield' => 1], ['stun' => 1]], [$this->on($mine), $this->on($theirs)]);
        $this->does('Remove two counters from target permanent.', [$mine]);
        $this->assertSame([], $this->on($mine));
    }

    public function testALoreCounterStartsTheChapter(): void
    {
        $saga = $this->made(0, 'Enchantment — Saga', "(As this Saga enters and after your draw step, add a lore counter.)\nI — You gain 1 life.\nII — You gain 5 life.\nIII — You gain 7 life.");
        $this->game->objects[$saga]->counters = ['lore' => 1];
        $life = $this->game->players[0]->life;
        $this->does('Put a lore counter on target Saga you control.', [$saga]);
        $this->settle();
        $this->assertSame([['lore' => 2], $life + 5], [$this->on($saga), $this->game->players[0]->life]);
    }

    public function testStunCountersKeepItTapped(): void
    {
        $bear = $this->made(1, 'Creature — Bear');
        $this->does('Tap target creature an opponent controls and put three stun counters on it.', [$bear]);
        $this->assertSame([['stun' => 3], true], [$this->on($bear), $this->game->objects[$bear]->tapped]);
        $this->does('Untap target creature.', [$bear]);
        $this->assertSame([['stun' => 2], true], [$this->on($bear), $this->game->objects[$bear]->tapped]);
    }

    public function testWhatFollowsIsAboutTheCardItself(): void
    {
        [$source, $other] = [$this->made(0, 'Creature — Bear', '{0}: Put a +1/+1 counter on this creature. It gains flying until end of turn.'), $this->made(0, 'Creature — Bear')];
        $this->game->activate(0, $source, 0);
        $this->settle();
        $this->assertSame([['+1/+1' => 1], []], [$this->on($source), $this->on($other)]);
        $this->assertSame([true, false], array_map(fn (int $id) => $this->game->hasKeyword($this->game->objects[$id], 'flying'), [$source, $other]));
    }

    /**
     * @dataProvider entries
     *
     * @param string $text
     * @param array  $expected The counters on a creature with that text as it enters.
     * @param int    $bears    How many Bears its controller has before.
     */
    public function testWhatACreatureEntersWith(string $text, array $expected, int $bears = 0): void
    {
        for ($i = 0; $i < $bears; $i++) {
            $this->made(0, 'Creature — Bear');
        }
        $id = $this->made(0, 'Creature — Elf', $text, [], GameObject::HAND);
        $this->game->cast(0, $id);
        $this->settle();
        $this->assertSame($expected, $this->on($id));
    }

    public static function entries(): array
    {
        return [
            ['This creature enters with two +1/+1 counters and a trample counter on it.', ['+1/+1' => 2, 'trample' => 1]],
            ['This creature enters with a divinity counter on it if you cast it from your hand.', ['divinity' => 1]],
            ['This creature enters with a charge counter on it for each creature you control.', ['charge' => 2], 2],
            ['This creature enters with a charge counter on it for each creature you control.', []],
            ['This creature enters with a +1/+1 counter on it plus an additional +1/+1 counter on it for each other creature you control.', ['+1/+1' => 3], 2],
            ['If you control two or more Bears, this creature enters with a +1/+1 counter and a lifelink counter on it.', ['+1/+1' => 1, 'lifelink' => 1], 2],
            ['If you control two or more Bears, this creature enters with a +1/+1 counter and a lifelink counter on it.', [], 1],
        ];
    }

    public function testPutOntoTheBattlefieldItWasNotCastFromAHand(): void
    {
        $id = $this->made(0, 'Creature — Elf', 'This creature enters with a divinity counter on it if you cast it from your hand.', [], GameObject::GRAVEYARD);
        $this->does('Return target creature card from your graveyard to the battlefield.', [$id]);
        $this->assertSame([GameObject::BATTLEFIELD, []], [$this->game->objects[$id]->zone, $this->on($id)]);
    }

    /**
     * @dataProvider others
     *
     * @param string $text
     * @param array  $mine     The counters on an Elf its controller casts.
     * @param array  $walker   On a planeswalker with three loyalty its controller casts.
     * @param array  $itself   On the permanent that says so.
     */
    public function testWhatOtherPermanentsEnterWith(string $text, array $mine, array $walker = ['loyalty' => 3], array $itself = []): void
    {
        $source = $this->made(0, 'Creature — Bear', $text, [], GameObject::HAND);
        $elf = $this->made(0, 'Creature — Elf', '', [], GameObject::HAND);
        $jace = $this->made(0, 'Planeswalker — Jace', '', ['loyalty' => '3'], GameObject::HAND);
        foreach ([$source, $elf, $jace] as $id) {
            $this->game->cast(0, $id);
            $this->settle();
        }
        $this->assertSame([$itself, $mine, $walker], [$this->on($source), $this->on($elf), $this->on($jace)]);
    }

    public static function others(): array
    {
        return [
            ['Other creatures you control enter with an additional +1/+1 counter on them.', ['+1/+1' => 1]],
            ['Creatures you control enter with an additional +1/+1 counter on them.', ['+1/+1' => 1], ['loyalty' => 3], ['+1/+1' => 1]],
            ['Each other Elf you control enters with an additional flying counter on it.', ['flying' => 1]],
            ['Each other Goblin you control enters with an additional +1/+1 counter on it.', []],
            ['Each other non-Elf creature you control enters with an additional +1/+1 counter on it.', []],
            ['Each planeswalker you control enters with an additional loyalty counter on it.', [], ['loyalty' => 4]],
            ['As long as you control a Bear, each other creature you control enters with an additional +1/+1 counter on it.', ['+1/+1' => 1]],
            ['As long as you control a Goblin, each other creature you control enters with an additional +1/+1 counter on it.', []],
        ];
    }

    public function testAnOpponentsCreatureEntersWithoutIt(): void
    {
        $this->made(1, 'Creature — Bear', 'Other creatures you control enter with an additional +1/+1 counter on them.');
        $elf = $this->made(0, 'Creature — Elf', '', [], GameObject::HAND);
        $this->game->cast(0, $elf);
        $this->settle();
        $this->assertSame([], $this->on($elf));
    }

    /**
     * @dataProvider unread
     *
     * @param string $text
     */
    public function testWhatIsNotReadStaysUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Unread Counter Fixture', 'type' => 'Sorcery', 'text' => $text]))->unsupported);
    }

    public static function unread(): array
    {
        return [
            ['Put a poison counter on target creature.'],
            ['Put a +1/+1 counter from target creature.'],
            ['Put a +1/+1 counter on target player.'],
            ['Put a +1/+1 counter and a flying counter on a creature you control.'],
            ['Put your choice of a flying counter or a reach counter on target creature.'],
        ];
    }
}
