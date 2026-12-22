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
 * What makes spells and abilities cost more or less, other ways to pay for
 * them, and creatures whose toughness counts in combat.
 *
 * @covers \MTGPocket\Game\Costs
 * @covers \MTGPocket\Game\Combat
 */
final class CostChangeTest extends GameTestCase
{
    private const string GAIN = 'You gain 1 life.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->fresh();
    }

    /** A new game in which each player has ten lands for any color. */
    private function fresh(): void
    {
        $this->newGame();
        foreach ([0, 1] as $seat) {
            for ($i = 0; $i < 10; $i++) {
                $this->made($seat, 'Land', '{T}: Add one mana of any color.');
            }
        }
    }

    private function inHand(string $type, string $text = '', string $cost = '{5}', array $more = [], int $seat = 0): int
    {
        return $this->made($seat, $type, $text, $more + ['manaCost' => $cost], GameObject::HAND);
    }

    private function creature(int $seat, string $text = '', int $power = 2, int $toughness = 2, array $more = []): int
    {
        $id = $this->made($seat, 'Creature — Bear', $text, $more + ['power' => (string) $power, 'toughness' => (string) $toughness]);
        $this->game->objects[$id]->sick = false;

        return $id;
    }

    private function untapped(int $seat): int
    {
        return count(array_filter($this->game->permanents($seat), fn (GameObject $o) => $o->definition()->isLand() && ! $o->tapped));
    }

    /** What a spell costs a player who casts it now: how many lands are tapped. */
    private function costs(int $id, array $targets = [], string $how = ''): int
    {
        $seat = $this->game->objects[$id]->owner;
        $this->game->priority = $seat;
        $before = $this->untapped($seat);
        $this->game->cast($seat, $id, 0, $targets, $how);
        $paid = $before - $this->untapped($seat);
        $this->settle();

        return $paid;
    }

    /** What an ability costs a player who activates it now. */
    private function asks(int $id, array $targets = [], int $seat = 0): int
    {
        $this->game->priority = $seat;
        $before = $this->untapped($seat);
        $this->game->activate($seat, $id, 0, $targets);
        $paid = $before - $this->untapped($seat);
        $this->settle();

        return $paid;
    }

    /** The ways in which a player could cast a card now. */
    private function ways(int $seat, int $id): array
    {
        $this->game->priority = $seat;

        return array_values(array_map(fn (array $play) => $play['how'], array_filter($this->game->plays($seat), fn (array $play) => $play['id'] === $id)));
    }

    private function refused(\Closure $does): void
    {
        try {
            $does();
        } catch (GameException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('That should have been refused.');
    }

    public function testTwoReductionsOfOneSpellAddUp(): void
    {
        $text = "This spell costs {1} less to cast if you control an artifact and {2} less to cast if you control an enchantment.\n".self::GAIN;
        $this->assertSame(5, $this->costs($this->inHand('Sorcery', $text)));
        $this->fresh();
        $this->made(0, 'Artifact');
        $this->assertSame(4, $this->costs($this->inHand('Sorcery', $text)));
        $this->fresh();
        $this->made(0, 'Artifact');
        $this->made(0, 'Enchantment');
        $this->assertSame(2, $this->costs($this->inHand('Sorcery', $text)));
        $this->fresh();
        $this->made(0, 'Enchantment');
        $this->assertSame(4, $this->costs($this->inHand('Sorcery', "This spell costs {2} less to cast if you control an artifact. It also costs {1} less to cast if you control an enchantment.\n".self::GAIN)));
    }

    public function testWhatHappenedThisTurnMakesItCheaper(): void
    {
        $text = "This spell costs {2} less to cast for each card you've cycled or discarded this turn.\n".self::GAIN;
        $this->assertSame(5, $this->costs($this->inHand('Sorcery', $text)));
        $this->inHand('Sorcery', self::GAIN);
        $this->costs($this->inHand('Sorcery', 'Discard a card.', '{0}'));
        if (($choice = $this->game->choiceAwaiting()) !== null) {
            $this->fail("Nothing to choose with one card in hand: {$choice['type']}.");
        }
        $this->assertSame(3, $this->costs($this->inHand('Sorcery', $text)));

        $this->fresh();
        $this->costs($this->inHand('Sorcery', 'This spell deals 3 damage to target player.', '{0}'), ['p:1']);
        $this->assertSame(2, $this->costs($this->inHand('Creature', "This spell costs {X} less to cast, where X is the total amount of noncombat damage dealt to your opponents this turn.")));

        $this->fresh();
        $drawn = "This spell costs {1} less to cast for each card you've drawn this turn.\n".self::GAIN;
        $this->costs($this->inHand('Sorcery', 'Draw two cards.', '{0}'));
        $this->assertSame(3, $this->costs($this->inHand('Sorcery', $drawn)));
        $this->assertSame(5, $this->costs($this->inHand('Instant', $drawn, '{5}', [], 1)), 'The other player drew nothing.');
    }

    public function testALowLifeTotalAndACrowdedTable(): void
    {
        $low = 'This spell costs {2} less to cast if your life total is 5 or less.';
        $this->game->players[0]->life = 6;
        $this->assertSame(5, $this->costs($this->inHand('Creature', $low)));
        $this->fresh();
        $this->game->players[0]->life = 5;
        $this->assertSame(3, $this->costs($this->inHand('Creature', $low)));

        $avatar = 'If an opponent controls at least four more creatures than you, this spell costs {4} less to cast.';
        $this->fresh();
        $this->creature(0);
        for ($i = 0; $i < 4; $i++) {
            $this->creature(1);
        }
        $this->assertSame(5, $this->costs($this->inHand('Sorcery', "{$avatar}\n".self::GAIN)), 'Only three more.');
        $this->fresh();
        for ($i = 0; $i < 4; $i++) {
            $this->creature(1);
        }
        $this->assertSame(1, $this->costs($this->inHand('Sorcery', "{$avatar}\n".self::GAIN)));
    }

    public function testNoMoreIsTakenOffThanItSays(): void
    {
        foreach (['Elf', 'Bear', 'Cat', 'Dog'] as $type) {
            $this->made(0, "Creature — {$type}");
        }
        $text = "This spell costs {1} less to cast for each creature type among creatures you control. This effect can't reduce the amount of mana this spell costs by more than {%d}.\n".self::GAIN;
        $this->assertSame(3, $this->costs($this->inHand('Sorcery', sprintf($text, 2))));
        $this->assertSame(1, $this->costs($this->inHand('Sorcery', sprintf($text, 5))));
    }

    public function testEveryTargetBeyondTheFirstCostsMore(): void
    {
        $text = "This spell costs {1} more to cast for each target beyond the first.\nTap any number of target creatures.";
        $bears = array_map(fn () => $this->creature(1), range(1, 3));
        $this->assertSame(1, $this->costs($this->inHand('Sorcery', $text, '{1}'), ["o:{$bears[0]}", '-', '-']));
        $this->assertSame(3, $this->costs($this->inHand('Sorcery', $text, '{1}'), array_map(fn (int $id) => "o:{$id}", $bears)));
        $this->assertTrue($this->game->objects[$bears[2]]->tapped);
    }

    public function testEachCreatureItTargetsMakesItCheaper(): void
    {
        $this->creature(0, 'Each instant and sorcery spell you cast costs {1} less to cast for each creature it targets.');
        $bears = [$this->creature(1), $this->creature(1)];
        $this->assertSame(3, $this->costs($this->inHand('Sorcery', 'Tap up to two target creatures.'), array_map(fn (int $id) => "o:{$id}", $bears)));
        $this->assertSame(5, $this->costs($this->inHand('Sorcery', self::GAIN)));
    }

    public function testDearerOutsideOnesOwnTurn(): void
    {
        $this->creature(0, "Each spell costs {3} more to cast except during its controller's turn.");
        $this->assertSame(1, $this->costs($this->inHand('Instant', self::GAIN, '{1}')));
        $this->assertSame(4, $this->costs($this->inHand('Instant', self::GAIN, '{1}', [], 1)));

        $this->fresh();
        $this->creature(0, 'Spells your opponents cast during your turn cost {1} more to cast.');
        $this->assertSame([1, 2], [$this->costs($this->inHand('Instant', self::GAIN, '{1}')), $this->costs($this->inHand('Instant', self::GAIN, '{1}', [], 1))]);
    }

    public function testSpellsThatTargetWhatIsYoursCostOpponentsMore(): void
    {
        $guard = $this->creature(0, 'Spells your opponents cast that target a creature you control cost {2} more to cast.');
        $theirs = $this->creature(1);
        $tap = fn (int $seat) => $this->inHand('Instant', 'Tap target creature.', '{1}', [], $seat);
        $this->assertSame(3, $this->costs($tap(1), ["o:{$guard}"]));
        $this->assertSame(1, $this->costs($tap(1), ["o:{$theirs}"]), 'That is their own.');
        $this->assertSame(1, $this->costs($tap(0), ["o:{$guard}"]), 'Not for its controller.');
    }

    public function testCheaperWithToughnessGreaterThanPower(): void
    {
        $this->creature(0, 'Each creature spell you cast with toughness greater than its power costs {1} less to cast.');
        $this->assertSame(4, $this->costs($this->inHand('Creature', '', '{5}', ['power' => '1', 'toughness' => '4'])));
        $this->assertSame(5, $this->costs($this->inHand('Creature', '', '{5}', ['power' => '4', 'toughness' => '4'])));
    }

    public function testTheFirstOneOfEachTurnIsAlsoQuick(): void
    {
        $this->creature(0, 'The first creature spell you cast each turn costs {2} less to cast and can be cast as though it had flash.');
        $first = $this->inHand('Creature');
        $second = $this->inHand('Creature');
        $this->passUntil(Step::Upkeep, $this->game->turn + 1);
        $this->game->priority = 0;
        $this->assertTrue($this->game->canCast(0, $first));
        $this->assertSame(3, $this->costs($first));
        $this->game->priority = 0;
        $this->assertFalse($this->game->canCast(0, $second), 'Only the first.');
    }

    public function testForTheRestOfTheTurn(): void
    {
        $staff = $this->creature(0, '{T}: Spells you cast this turn cost {X} less to cast, where X is the amount of life you gained this turn. Activate only as a sorcery.');
        $this->costs($this->inHand('Sorcery', 'You gain 2 life.', '{0}'));
        $this->asks($staff);
        $this->costs($this->inHand('Sorcery', self::GAIN, '{0}'));
        $this->assertSame(3, $this->costs($this->inHand('Sorcery', self::GAIN)), 'As much as had been gained by then.');
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertSame(5, $this->costs($this->inHand('Sorcery', self::GAIN)));
    }

    public function testUntilYourNextTurn(): void
    {
        $this->costs($this->inHand('Sorcery', 'Noncreature spells your opponents cast cost {2} more to cast until your next turn.', '{0}'));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame([3, 1], [$this->costs($this->inHand('Sorcery', self::GAIN, '{1}', [], 1)), $this->costs($this->inHand('Creature', '', '{1}', [], 1))]);
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertSame(1, $this->costs($this->inHand('Sorcery', self::GAIN, '{1}', [], 1)));
    }

    public function testAnotherPriceForAllSpellsOfAKind(): void
    {
        $this->made(0, 'Enchantment', 'You may pay {0} rather than pay the mana cost for Zombie creature spells you cast.');
        $zombie = $this->inHand('Creature — Zombie');
        $elf = $this->inHand('Creature — Elf');
        $this->assertCount(2, $this->ways(0, $zombie));
        $this->assertCount(1, $this->ways(0, $elf));
        $this->assertSame(0, $this->costs($zombie, [], array_values(array_diff($this->ways(0, $zombie), ['']))[0]));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($zombie));
    }

    /**
     * @dataProvider traps
     *
     * @param string   $if
     * @param \Closure $happens Makes it so.
     */
    public function testATrapIsCheapOnceItHappened(string $if, \Closure $happens): void
    {
        $text = "If {$if}, you may pay {1} rather than pay this spell's mana cost.\n".self::GAIN;
        $trap = $this->inHand('Instant', $text);
        $this->assertSame([''], $this->ways(0, $trap));
        \Closure::bind($happens, $this, self::class)();
        $this->restore();
        $ways = $this->ways(0, $trap);
        $this->assertCount(2, $ways, $if);
        $this->assertSame(1, $this->costs($trap, [], array_values(array_diff($ways, ['']))[0]));
    }

    public static function traps(): array
    {
        $theirs = fn (string $text, array $targets = []) => fn () => $this->costs($this->inHand('Instant', $text, '{0}', [], 1), $targets);

        return [
            'drew' => ['an opponent drew three or more cards this turn', $theirs('Draw three cards.')],
            'gained life' => ['an opponent gained life this turn', $theirs(self::GAIN)],
            'searched' => ['an opponent searched their library this turn', $theirs('Search your library for an Island card, reveal it, put it into your hand, then shuffle.')],
            'graveyard' => ['an opponent had three or more cards put into their graveyard from anywhere this turn', $theirs('Mill three cards.')],
            'color' => ['an opponent cast a red instant or sorcery spell this turn', fn () => $this->costs($this->inHand('Instant', self::GAIN, '{0}', ['colors' => ['R']], 1))],
            'countered' => ['a creature spell you cast this turn was countered by a spell or ability an opponent controlled', function () {
                $bear = $this->inHand('Creature', '', '{0}');
                $this->game->cast(0, $bear);
                $this->costs($this->inHand('Instant', 'Counter target spell.', '{0}', [], 1), ["s:{$this->game->stack[0]['id']}"]);
                $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
            }],
        ];
    }

    public function testAnOpponentsOwnMisfortuneIsNoTrap(): void
    {
        $trap = $this->inHand('Instant', "If a creature spell you cast this turn was countered by a spell or ability an opponent controlled, you may pay {1} rather than pay this spell's mana cost.\n".self::GAIN);
        $this->game->cast(0, $this->inHand('Creature', '', '{0}'));
        $this->costs($this->inHand('Instant', 'Counter target spell.', '{0}'), ["s:{$this->game->stack[0]['id']}"]);
        $this->assertSame([''], $this->ways(0, $trap), 'It was countered by its own controller.');
    }

    public function testAbilitiesOfOneSort(): void
    {
        $this->creature(0, 'Power-up abilities of other creatures you control cost {3} less to activate.');
        $hero = $this->creature(0, 'Power-up — {5}: Put a +1/+1 counter on this creature. (Activate each power-up ability only once.)');
        $plain = $this->creature(0, '{5}: You gain 1 life.');
        $this->assertSame([2, 5], [$this->asks($hero), $this->asks($plain)]);

        $this->fresh();
        $this->creature(0, 'Equip costs you pay cost {1} less.');
        $axe = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +1/+0.\nEquip {3}");
        $this->assertSame(2, $this->asks($axe, ["o:{$this->creature(0)}"]));
    }

    public function testLoyaltyAbilitiesOfOpponentsCostMana(): void
    {
        $this->creature(0, 'Loyalty abilities of planeswalkers your opponents control cost {1} more to activate.');
        $walker = $this->made(1, 'Legendary Planeswalker — Test', '[+1]: You gain 1 life.', ['loyalty' => '3']);
        $mine = $this->made(0, 'Legendary Planeswalker — Test', '[+1]: You gain 1 life.', ['loyalty' => '3']);
        $this->assertSame(0, $this->asks($mine));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame(1, $this->asks($walker, [], 1));
        $this->assertSame([21, 21], [$this->life(0), $this->life(1)]);
    }

    public function testAbilitiesThatTargetWhatIsYours(): void
    {
        $merfolk = $this->made(0, 'Creature — Merfolk', 'Abilities your opponents activate that target a Merfolk you control cost {2} more to activate.');
        $bear = $this->creature(0);
        $rod = $this->made(1, 'Artifact', '{1}: Tap target creature.');
        $this->assertSame([3, 1], [$this->asks($rod, ["o:{$merfolk}"], 1), $this->asks($rod, ["o:{$bear}"], 1)]);
    }

    public function testEquipLessForWhatItTargets(): void
    {
        $sword = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +1/+0.\nThis Equipment's equip ability costs {2} less to activate if it targets a colorless creature.\nEquip {3}");
        $green = $this->creature(0, '', 2, 2, ['colors' => ['G']]);
        $golem = $this->creature(0);
        $this->assertSame([3, 1], [$this->asks($sword, ["o:{$green}"]), $this->asks($sword, ["o:{$golem}"])]);
    }

    public function testAttackingDespiteDefender(): void
    {
        $wall = $this->creature(0, "Defender\nThis creature can attack as though it didn't have defender as long as you control an artifact.", 0, 4);
        $this->assertNotContains($wall, $this->game->attackCandidates());
        $rock = $this->made(0, 'Artifact');
        $this->assertContains($wall, $this->game->attackCandidates());
        $this->game->objects[$rock]->moveTo(GameObject::EXILE);

        $this->fresh();
        $wall = $this->creature(0, "Defender\n{1}: This creature can attack this turn as though it didn't have defender.", 3, 4);
        $still = $this->creature(0, 'Defender');
        $this->asks($wall);
        $this->assertSame([true, false], [in_array($wall, $this->game->attackCandidates(), true), in_array($still, $this->game->attackCandidates(), true)]);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$wall]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(17, $this->life(1));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertNotContains($wall, $this->game->attackCandidates());
    }

    public function testDamageEqualToToughness(): void
    {
        $this->creature(0, "Each creature you control with toughness greater than its power assigns combat damage equal to its toughness rather than its power.\nEach creature you control with defender can attack as though it didn't have defender.", 1, 1);
        $wall = $this->creature(0, 'Defender', 0, 5);
        $strong = $this->creature(0, '', 3, 2);
        $blocker = $this->creature(1, '', 1, 6);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$wall, $strong]);
        $this->restore();
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$blocker => $strong]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(15, $this->life(1), 'Five from the wall.');
        $this->assertSame([3, 1], [$this->game->objects[$blocker]->damage, $this->game->objects[$strong]->damage], 'Theirs still deals damage with its power.');
    }

    public function testWhatDependsOnPowerDoesNotWaitForItself(): void
    {
        $wall = $this->creature(0, "Defender\nAs long as this creature's power is 5 or greater, it can attack as though it didn't have defender.", 4, 4);
        $this->assertNotContains($wall, $this->game->attackCandidates());
        $this->costs($this->inHand('Sorcery', 'Put a +1/+1 counter on target creature.', '{0}'), ["o:{$wall}"]);
        $this->assertContains($wall, $this->game->attackCandidates());
    }

    public function testAnInstantThatIsOnlySometimesQuick(): void
    {
        $spell = $this->inHand('Sorcery', "This spell has flash as long as you control a Merfolk.\n".self::GAIN, '{1}');
        $this->passUntil(Step::Upkeep, $this->game->turn + 1);
        $this->assertSame([], $this->ways(0, $spell));
        $this->made(0, 'Creature — Merfolk');
        $this->assertSame(1, $this->costs($spell));
        $this->assertSame(21, $this->life(0));
    }

    /**
     * @dataProvider unread
     *
     * @param string $type
     * @param string $text
     */
    public function testWhatIsNotUnderstoodIsLeftUnread(string $type, string $text): void
    {
        $card = new CardDefinition(['name' => 'Zorp', 'type' => $type, 'text' => $text, 'manaCost' => '{3}', 'power' => '1', 'toughness' => '1']);
        $this->assertNotSame([], $card->unsupported);
    }

    public static function unread(): array
    {
        return [
            'a condition nobody knows' => ['Sorcery', "This spell costs {1} less to cast if you control an artifact and {1} less to cast if you are wearing a hat.\nYou gain 1 life."],
            'another sort of ability' => ['Creature', 'Juggling abilities you activate cost {1} less to activate.'],
            'a price that is more than mana' => ['Creature', 'You may juggle rather than pay the mana cost for spells you cast.'],
            'a trap for something else' => ['Instant', "If an opponent sneezed this turn, you may pay {0} rather than pay this spell's mana cost.\nYou gain 1 life."],
            'damage equal to something else' => ['Creature', 'This creature assigns combat damage equal to its age rather than its power.'],
        ];
    }
}
