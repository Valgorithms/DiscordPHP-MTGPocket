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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * `equal to the difference`, after a comparison.
 *
 * @covers \MTGPocket\Game\DifferenceText
 * @covers \MTGPocket\Game\Quantities
 */
final class DifferenceTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->lands(0, 'Forest', 8);
    }

    private function holds(int $seat, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->made($seat, 'Artifact', '', ['manaCost' => '{9}'], GameObject::HAND);
        }
    }

    private function cast(string $text, array $targets = [], string $type = 'Sorcery', array $more = []): int
    {
        $card = $this->made(0, $type, $text, $more + ['manaCost' => '{1}'], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $card, 0, $targets);
        $this->settle();

        return $card;
    }

    private function cards(int $seat): int
    {
        return count($this->game->players[$seat]->hand);
    }

    public function testDrawsUpToSoMany(): void
    {
        $this->holds(0, 2);
        $this->cast('When CARDNAME enters, if you have fewer than four cards in hand, draw cards equal to the difference.', type: 'Creature — Dragon');
        $this->assertSame(4, $this->cards(0));
        $this->cast('When CARDNAME enters, if you have fewer than four cards in hand, draw cards equal to the difference.', type: 'Creature — Dragon');
        $this->assertSame(4, $this->cards(0), 'enough already');
    }

    public function testAsManyAsAnOpponentHas(): void
    {
        // Balance of Power
        $this->holds(1, 5);
        $this->holds(0, 1);
        $this->cast('If target opponent has more cards in hand than you, draw cards equal to the difference.', ['p:1']);
        $this->assertSame([5, 5], [$this->cards(0), $this->cards(1)]);
        $this->holds(0, 2);
        $this->cast('If target opponent has more cards in hand than you, draw cards equal to the difference.', ['p:1']);
        $this->assertSame(7, $this->cards(0));
    }

    public function testAsAnOpponentIsChosen(): void
    {
        // Sandstone Oracle
        $this->holds(1, 3);
        $this->cast('When CARDNAME enters, choose an opponent. If that player has more cards in hand than you, draw cards equal to the difference.', type: 'Artifact Creature — Sphinx');
        $this->assertSame(3, $this->cards(0));
    }

    public function testForCardsThatWereNotDiscarded(): void
    {
        // Skull Raid
        $text = 'Target opponent discards two cards. If fewer than two cards were discarded this way, you draw cards equal to the difference.';
        $this->holds(1, 1);
        $this->cast($text, ['p:1']);
        $this->assertSame([1, 0], [$this->cards(0), $this->cards(1)]);
        $this->cast($text, ['p:1']);
        $this->assertSame(3, $this->cards(0));
    }

    public function testMoreLandsThanTheOpponent(): void
    {
        // Waking the Trolls
        $this->lands(1, 'Island', 5);
        $this->cast('Choose target opponent. If they control fewer lands than you, create a number of 1/1 green Elf Warrior creature tokens equal to the difference.', ['p:1']);
        $this->assertCount(3, array_filter($this->game->objects, fn (GameObject $o) => $o->zone === GameObject::BATTLEFIELD && $o->definition()->isCreature()));
    }

    public function testDownToSoManyCards(): void
    {
        // Isildur's Fateful Strike
        $text = 'Destroy target creature. If its controller has more than four cards in hand, they exile cards from their hand equal to the difference.';
        $this->holds(1, 6);
        foreach (['six cards', 'four cards'] as $held) {
            $bear = $this->made(1, 'Creature — Bear');
            $this->cast($text, ["o:{$bear}"]);
            if ($this->cards(1) > 4) {
                $this->assertSame([1, 2], [$this->game->choiceAwaiting()['seat'], $this->game->discardCount()]);
                $this->game->discard(1, array_slice($this->game->players[1]->hand, 0, 2));
                $this->settle();
            }
            $this->assertNull($this->game->choiceAwaiting());
            $this->assertSame(GameObject::GRAVEYARD, $this->game->objects[$bear]->zone);
            $this->assertSame(4, $this->cards(1), $held);
        }
    }

    public function testPowerAndToughnessWhicheverIsMore(): void
    {
        // Doran, Besieged by Time
        $this->made(0, 'Creature — Treefolk', 'Whenever a creature you control attacks or blocks, it gets +X/+X until end of turn, where X is the difference between its power and toughness.', ['power' => '0', 'toughness' => '4']);
        $wall = $this->made(0, 'Creature — Wall', '', ['power' => '1', 'toughness' => '4']);
        $brute = $this->made(0, 'Creature — Ogre', '', ['power' => '5', 'toughness' => '2']);
        foreach ([$wall, $brute] as $id) {
            $this->game->objects[$id]->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers, $this->game->turn);
        $this->game->declareAttackers(0, [$wall, $brute]);
        $this->settle();
        $sizes = array_map(fn (int $id) => [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])], [$wall, $brute]);
        $this->assertSame([[4, 7], [8, 5]], $sizes);
    }

    public function testHowMuchStrongerWhatDiedWas(): void
    {
        // Drizzt Do'Urden
        $drizzt = $this->made(0, 'Creature — Elf', "Whenever a creature dies, if it had power greater than CARDNAME's power, put a number of +1/+1 counters on CARDNAME equal to the difference.");
        $big = $this->made(1, 'Creature — Giant', '', ['power' => '5', 'toughness' => '5']);
        $small = $this->made(1, 'Creature — Bear', '', ['power' => '1', 'toughness' => '1']);
        $this->cast('Destroy target creature.', ["o:{$small}"]);
        $this->assertSame(0, $this->game->objects[$drizzt]->counter('+1/+1'));
        $this->cast('Destroy target creature.', ["o:{$big}"]);
        $this->assertSame(3, $this->game->objects[$drizzt]->counter('+1/+1'));
    }
}
