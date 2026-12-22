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
 * What each player does as much of as something of their own says, life
 * totals that become something or are exchanged, and damage, life, cards and
 * counters of which there is more or less instead.
 *
 * @covers \MTGPocket\Game\OwnShareText
 * @covers \MTGPocket\Game\PreventText
 * @covers \MTGPocket\Game\Prevention
 */
final class HalfAndDoubleTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        foreach ([0, 1] as $seat) {
            for ($i = 0; $i < 10; $i++) {
                $this->made($seat, 'Land', '{T}: Add one mana of any color.');
            }
        }
        $this->passUntil(Step::PrecombatMain);
        // Only what a test puts there can be shown, discarded or exiled.
        foreach ([0, 1] as $seat) {
            foreach ($this->game->players[$seat]->hand as $id) {
                $this->game->objects[$id]->zone = GameObject::LIBRARY;
                array_unshift($this->game->players[$seat]->library, $id);
            }
            $this->game->players[$seat]->hand = [];
        }
    }

    private function inHand(string $text = '', string $cost = '{1}', string $type = 'Sorcery', array $more = []): int
    {
        return $this->made(0, $type, $text, $more + ['manaCost' => $cost], GameObject::HAND);
    }

    private function creature(int $seat, string $text = '', int $power = 2, int $toughness = 2, string $type = 'Bear', array $more = []): int
    {
        $id = $this->made($seat, "Creature — {$type}", $text, $more + ['power' => (string) $power, 'toughness' => (string) $toughness]);
        $this->game->objects[$id]->sick = false;

        return $id;
    }

    private function casts(int $id, int $x = 0, array $targets = [], string $how = ''): void
    {
        $this->game->cast(0, $id, $x, $targets, $how);
        $this->resolveOne();
    }

    private function says(string $text, array $targets = [], int $x = 0, string $how = '', string $cost = '{1}'): void
    {
        $this->casts($this->inHand($text, $cost), $x, $targets, $how);
        $this->settle();
    }

    private function lives(int $mine, int $theirs): void
    {
        [$this->game->players[0]->life, $this->game->players[1]->life] = [$mine, $theirs];
    }

    /** Puts cards in a hand, or leaves so many in a library. */
    private function cards(int $seat, int $n, string $zone = GameObject::HAND): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->made($seat, 'Sorcery', 'You gain 1 life.', [], $zone);
        }
    }

    /** @return int[] Both life totals. */
    private function both(): array
    {
        return [$this->life(0), $this->life(1)];
    }

    public function testHalfTheirLife(): void
    {
        $this->lives(20, 15);
        $this->says('Target opponent loses half their life, rounded up.', ['p:1']);
        $this->assertSame([20, 7], $this->both());
        $this->says('Target player loses half their life, rounded down.', ['p:1']);
        $this->assertSame([20, 4], $this->both());
        $this->says('You lose half your life, rounded up.');
        $this->assertSame([10, 4], $this->both());
    }

    public function testHalfOfEverything(): void
    {
        $this->lives(11, 7);
        $this->cards(1, 3);
        $creatures = [$this->creature(1), $this->creature(1), $this->creature(1)];
        $mine = $this->creature(0);
        $this->casts($this->inHand('Each player loses half their life, then discards half the cards in their hand, then sacrifices half the creatures they control of their choice. Round up each time.'));
        $this->assertSame([5, 3], $this->both());
        while (($choice = $this->game->choiceAwaiting()) !== null) {
            if ($choice['type'] === 'discard') {
                $this->game->discard($choice['seat'], array_slice($this->game->players[$choice['seat']]->hand, 0, $choice['count']));
            } else {
                $this->game->chooseSacrifice($choice['seat'], $choice['id'], array_slice($creatures, 0, 2));
            }
        }
        $this->settle();
        $this->assertCount(1, $this->game->players[1]->hand);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), [...$creatures, $mine]));
    }

    public function testHalfTheirLibrary(): void
    {
        $n = count($this->game->players[1]->library);
        $this->says('Target player mills half their library, rounded down.', ['p:1']);
        $this->assertCount($n - intdiv($n, 2), $this->game->players[1]->library);
        $left = count($this->game->players[1]->library);
        $this->says("Kicker {1}\nEach opponent mills one card. If this spell was kicked, instead each opponent mills half their library, rounded up.", how: 'kick');
        $this->assertCount(intdiv($left, 2), $this->game->players[1]->library);
        $left = count($this->game->players[1]->library);
        $this->says('Target opponent exiles the top half of their library, rounded up.', ['p:1']);
        $this->assertCount(intdiv($left, 2), $this->game->players[1]->library);
    }

    public function testDrawsHalfTheirLibraryAndLosesHalfTheirLife(): void
    {
        $n = count($this->game->players[1]->library);
        $hand = count($this->game->players[1]->hand);
        $this->says('Target player draws cards equal to half the number of cards in their library and loses half their life. Round up each time.', ['p:1']);
        $this->assertCount($hand + intdiv($n + 1, 2), $this->game->players[1]->hand);
        $this->assertSame([20, 10], $this->both());
    }

    public function testDamageOfHalfTheirLife(): void
    {
        $this->lives(9, 14);
        $id = $this->creature(0, '{T}: This creature deals damage to each player equal to half that player\'s life total, rounded down.');
        $this->game->activate(0, $id, 0, []);
        $this->resolveOne();
        $this->assertSame([5, 7], $this->both());
    }

    public function testEachUpkeep(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of each player\'s upkeep, that player loses half their life, rounded up.');
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([20, 10], $this->both());
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame([10, 10], $this->both());
    }

    public function testAsManyAsTheirOwn(): void
    {
        $this->creature(0);
        $this->creature(1);
        $this->creature(1);
        $this->says('Each player loses life equal to the number of creatures they control.');
        $this->assertSame([19, 18], $this->both());
        $this->cards(1, 5);
        $this->says('Each player loses X life, where X is the number of cards in their hand.');
        $this->assertSame([19, 13], $this->both());
    }

    public function testLifeLostThisWay(): void
    {
        $this->lives(20, 13);
        $this->says('Target opponent loses half their life, rounded up. You gain life equal to the life lost this way.', ['p:1']);
        $this->assertSame([27, 6], $this->both());
    }

    public function testHalfOfX(): void
    {
        $hand = count($this->game->players[0]->hand);
        $this->says('You gain half X life and draw half X cards. Round down each time.', x: 5, cost: '{X}');
        $this->assertSame(22, $this->life(0));
        $this->assertCount($hand + 2, $this->game->players[0]->hand);
    }

    public function testHalfAsACost(): void
    {
        $this->lives(9, 20);
        $id = $this->creature(0, '{B}{B}, Pay half your life, rounded up: Destroy target nonblack creature. It can\'t be regenerated.');
        $victim = $this->creature(1);
        $this->game->activate(0, $id, 0, ["o:{$victim}"]);
        $this->assertSame(4, $this->life(0));
        $this->resolveOne();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($victim));
    }

    public function testALifeTotalThatBecomesSomething(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you gain life, draw a card.');
        $hand = count($this->game->players[0]->hand);
        $this->says("Target player's life total becomes 10.", ['p:1']);
        $this->says('Your life total becomes 25.');
        $this->settle();
        $this->assertSame([25, 10], $this->both());
        $this->assertCount($hand + 1, $this->game->players[0]->hand, 'That is gaining 5 life.');
        $this->says("Each player's life total becomes the number of creatures they control.");
        $this->assertSame([0, 0], $this->both());
    }

    public function testTheHighestAndTheLowest(): void
    {
        $this->lives(12, 31);
        $this->says("Each player's life total becomes the highest life total among all players.");
        $this->assertSame([31, 31], $this->both());
        $this->lives(12, 31);
        $this->says("Each player's life total becomes the lowest life total among all players.");
        $this->assertSame([12, 12], $this->both());
        $this->says("Double target player's life total.", ['p:1']);
        $this->assertSame([12, 24], $this->both());
    }

    public function testLifeTotalsAreExchanged(): void
    {
        $this->lives(3, 18);
        $this->says('Exchange life totals with target opponent.', ['p:1']);
        $this->assertSame([18, 3], $this->both());
        $this->says('Two target players exchange life totals.', ['p:1', 'p:0']);
        $this->assertSame([3, 18], $this->both());
        $this->made(1, 'Enchantment', 'Your opponents can\'t gain life.');
        $this->says('Exchange life totals with target opponent.', ['p:1']);
        $this->assertSame([3, 18], $this->both(), 'Someone who can\'t gain life can\'t exchange it for more.');
    }

    public function testLifeForToughness(): void
    {
        $tree = $this->creature(0, "{T}: Exchange your life total with this creature's toughness.", 0, 13);
        $other = $this->creature(0, "{T}: Exchange target opponent's life total with this creature's toughness.", 0, 13);
        $this->game->activate(0, $tree, 0, []);
        $this->resolveOne();
        $this->assertSame([13, 20], [$this->life(0), $this->game->toughness($this->game->objects[$tree])]);
        $this->game->activate(0, $other, 0, ['p:1']);
        $this->resolveOne();
        $this->restore();
        $this->assertSame([13, 20], [$this->life(1), $this->game->toughness($this->game->objects[$other])]);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame(20, $this->game->toughness($this->game->objects[$other]), 'It lasts.');
    }

    public function testALifeTotalThatCannotChange(): void
    {
        $emperion = $this->creature(0, "Your life total can't change.", 8, 8);
        $source = $this->creature(0, 'Pay 1 life: You gain 3 life.');
        $this->says('Each player loses 3 life.');
        $this->says('You gain 3 life.');
        $this->says('This spell deals 3 damage to each player.');
        $this->assertSame([20, 14], $this->both());
        $this->assertSame([], array_filter($this->game->activatableAbilities(0), fn (array $ability) => $ability[0] === $source), 'No life can be paid.');
        $this->says('Destroy target creature.', ["o:{$emperion}"]);
        $this->says('Each player loses 3 life.');
        $this->assertSame([17, 11], $this->both());
    }

    public function testNoLessThanSeven(): void
    {
        $this->lives(9, 20);
        $this->creature(0, 'As long as you have 7 or more life, damage that would reduce your life total to less than 7 reduces it to 7 instead.');
        $this->says('This spell deals 5 damage to each player.');
        $this->assertSame([7, 15], $this->both());
        $this->says('You lose 2 life.');
        $this->says('This spell deals 3 damage to each player.');
        $this->assertSame(2, $this->life(0), 'With less than 7, nothing stops it.');
    }

    public function testLowLife(): void
    {
        $god = $this->creature(0, 'As long as your life total is less than or equal to half your starting life total, this creature has indestructible.');
        $has = fn (): bool => $this->game->hasKeyword($this->game->objects[$god], 'indestructible');
        $this->lives(11, 5);
        $this->assertFalse($has());
        $this->lives(10, 5);
        $this->assertTrue($has());
    }

    public function testCheaperByTheDifference(): void
    {
        $this->lives(13, 20);
        $this->says("If your life total is less than your starting life total, this spell costs {X} less to cast, where X is the difference.\nYou gain 1 life.", cost: '{9}');
        $this->assertSame(14, $this->life(0));
        $this->assertCount(8, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isLand() && ! $o->tapped));
    }

    public function testDoubleDamage(): void
    {
        $this->made(0, 'Enchantment', 'If a source you control would deal damage to a permanent or player, it deals double that damage to that permanent or player instead.');
        $big = $this->creature(1, '', 2, 7);
        $this->says('This spell deals 3 damage to any target.', ['p:1']);
        $this->says('This spell deals 3 damage to any target.', ["o:{$big}"]);
        $this->assertSame([14, 6], [$this->life(1), $this->game->objects[$big]->damage]);
        $this->made(0, 'Enchantment', 'If a source you control would deal damage to a permanent or player, it deals double that damage to that permanent or player instead.');
        $this->says('This spell deals 3 damage to any target.', ['p:1']);
        $this->assertSame(2, $this->life(1), 'Both of them double it.');
    }

    public function testWhatIsNotDoubled(): void
    {
        $this->made(1, 'Enchantment', 'If a source you control would deal damage to a permanent or player, it deals double that damage to that permanent or player instead.');
        $this->made(0, 'Enchantment', 'If a source you control would deal noncombat damage to an opponent or a permanent an opponent controls, it deals that much damage plus 2 instead.');
        $this->says('This spell deals 3 damage to each player.');
        $this->assertSame([17, 15], $this->both());
        $attacker = $this->creature(0, '', 2, 2);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(13, $this->life(1), 'Combat damage is as it was.');
    }

    public function testDoubledInCombat(): void
    {
        $attacker = $this->creature(0, "If this creature would deal combat damage to a player, it deals double that damage to that player instead.\nWhenever this creature deals combat damage to a player, you gain that much life.", 3, 3);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([26, 14], $this->both());
    }

    public function testHalfTheDamage(): void
    {
        $this->made(0, 'Enchantment', "If a source would deal damage to an opponent or a permanent an opponent controls, that source deals double that damage to that player or permanent instead.\nIf a source would deal damage to you or a permanent you control, prevent half that damage, rounded up.");
        $this->says('This spell deals 5 damage to each player.');
        $this->assertSame([18, 10], $this->both());
        $this->made(0, 'Enchantment', 'If a source would deal damage to a permanent or player, it deals half that damage, rounded down, to that permanent or player instead.');
        $this->says('This spell deals 1 damage to each player.');
        $this->assertSame([18, 9], $this->both(), 'Half of 1 is nothing; doubled first, it is 1.');
    }

    public function testMoreFromRedSpells(): void
    {
        $this->made(0, 'Artifact', 'If a red instant or sorcery spell you control or a red planeswalker you control would deal damage to a permanent or player, it deals that much damage plus 2 to that permanent or player instead.');
        $this->casts($this->inHand('This spell deals 1 damage to any target.', '{R}', more: ['colors' => ['R']]), 0, ['p:1']);
        $this->assertSame(17, $this->life(1));
        $this->casts($this->inHand('This spell deals 1 damage to any target.', '{1}'), 0, ['p:1']);
        $this->assertSame(16, $this->life(1));
    }

    public function testAsMuchMoreAsItsPower(): void
    {
        $this->creature(0, "If a source you control would deal noncombat damage to an opponent or a permanent an opponent controls, instead it deals that much damage plus X, where X is this creature's power.", 3, 3);
        $this->says('This spell deals 1 damage to each player.');
        $this->assertSame([19, 16], $this->both());
    }

    public function testDoubledThisTurnOnly(): void
    {
        $text = 'If a source you control would deal damage this turn, it deals double that damage instead.';
        $this->says($text);
        $this->restore();
        $this->says('This spell deals 2 damage to any target.', ['p:1']);
        $this->assertSame(16, $this->life(1));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->says('This spell deals 2 damage to any target.', ['p:1']);
        $this->assertSame(14, $this->life(1));
    }

    public function testUnderAConditionOnly(): void
    {
        $this->made(0, 'Enchantment', 'Hellbent — As long as you have no cards in hand, if a source you control would deal damage to a permanent or player, it deals double that damage to that permanent or player instead.');
        $this->cards(0, 1);
        $this->says('This spell deals 2 damage to any target.', ['p:1']);
        $this->assertSame(18, $this->life(1));
        array_map(fn (int $id) => $this->game->objects[$id]->zone = GameObject::LIBRARY, $this->game->players[0]->hand);
        $this->game->players[0]->hand = [];
        $this->says('This spell deals 2 damage to any target.', ['p:1']);
        $this->assertSame(14, $this->life(1));
    }

    public function testTwiceTheLifeGained(): void
    {
        $this->creature(0, 'If you would gain life, you gain twice that much life instead.');
        $this->says('Each player gains 3 life.');
        $this->assertSame([26, 23], $this->both());
    }

    public function testMoreCardsMilled(): void
    {
        $this->creature(0, 'If an opponent would mill one or more cards, they mill twice that many cards instead.');
        [$mine, $theirs] = array_map(fn (int $seat) => count($this->game->players[$seat]->library), [0, 1]);
        $this->says('Each player mills two cards.');
        $this->assertSame([$mine - 2, $theirs - 4], array_map(fn (int $seat) => count($this->game->players[$seat]->library), [0, 1]));
    }

    public function testHalfTheCounters(): void
    {
        $this->creature(1, 'If an opponent would put one or more counters on a permanent or player, they put half that many of each of those kinds of counters on that permanent or player instead, rounded down.');
        $mine = $this->creature(0);
        $this->says('Put three +1/+1 counters on target creature.', ["o:{$mine}"]);
        $this->assertSame(1, $this->game->objects[$mine]->counter('+1/+1'));
        $this->says('Put a +1/+1 counter on target creature.', ["o:{$mine}"]);
        $this->assertSame(1, $this->game->objects[$mine]->counter('+1/+1'));
    }

    public function testTokensForEveryone(): void
    {
        $this->made(1, 'Enchantment', 'If one or more tokens would be created, twice that many of those tokens are created instead.');
        $this->says('Create a 1/1 white Cat creature token.');
        $this->assertCount(2, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->printed()->isToken()));
    }
}
