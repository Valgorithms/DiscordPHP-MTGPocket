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
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Amounts wherever a card can hold one: `where X is …`, `equal to …` and `for each …`, read and played.
 *
 * @covers \MTGPocket\Game\AmountText
 * @covers \MTGPocket\Game\Quantities
 */
final class AmountTextTest extends GameTestCase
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
        $card = $more + ['name' => 'Counting Fixture '.++$made, 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
        $this->assertSame([], (new CardDefinition($card))->unsupported, $text);

        return $this->game->addCard($seat, $card, $zone)->id;
    }

    private function creature(int $seat, int $power, int $toughness, string $text = '', array $more = []): int
    {
        return $this->made($seat, 'Creature — Bear', $text, $more + ['power' => (string) $power, 'toughness' => (string) $toughness]);
    }

    /** Casts a card for free, and lets everything resolve. */
    private function play(string $type, string $text = '', array $targets = [], array $more = []): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $this->game->cast(0, $id, 0, $targets);
        $this->settle();

        return $id;
    }

    /** Resolves the stack, saving and loading before every step. */
    private function settle(): void
    {
        for ($i = 0; $i < 10 && $this->game->stack !== []; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->assertSame([], $this->game->stack);
    }

    private function assertStats(int $power, int $toughness, int $id, string $why = ''): void
    {
        $this->restore();
        $object = $this->game->objects[$id];
        $this->assertSame([$power, $toughness], [$this->game->power($object), $this->game->toughness($object)], $why);
    }

    /** What an amount comes to for Alice now: the life she gains by it. */
    private function worth(string $amount): int
    {
        $before = $this->life(0);
        $this->play('Sorcery', "You gain X life, where X is {$amount}.");

        return $this->life(0) - $before;
    }

    /** @dataProvider unread */
    public function testAnAmountThatIsNotWhollyReadLeavesTheLineUnread(string $type, string $text): void
    {
        $unsupported = (new CardDefinition(['name' => 'Left Over', 'type' => $type, 'text' => $text, 'power' => '1', 'toughness' => '1']))->unsupported;
        $this->assertContains(str_replace(['This creature', 'this creature'], 'CARDNAME', $text), $unsupported);
    }

    public static function unread(): array
    {
        return [
            ['Sorcery', 'Draw X cards, where X is the number of wingding creatures you control.'],
            ['Sorcery', 'Draw X cards, where X is the number of creatures you control that are lucky.'],
            // Nothing was sacrificed for it.
            ['Sorcery', "You gain life equal to the sacrificed creature's power."],
            // Two things would be counted, and only one is said.
            ['Sorcery', 'Draw a card and gain 1 life for each creature you control.'],
            // Its own power would wait for itself.
            ['Creature — Bear', 'This creature gets +1/+1 for each creature you control with power 4 or greater.'],
            ['Creature — Bear', "Creatures you control get +X/+X, where X is this creature's power."],
            // No creature is meant.
            ['Sorcery', "Draw cards equal to that creature's power."],
            // What it may target would depend on the count.
            ['Sorcery', 'Destroy target creature with power X or less, where X is the number of lands you control.'],
        ];
    }

    /** @dataProvider amounts */
    public function testWhatIsCounted(int $worth, string $amount): void
    {
        $this->made(0, 'Creature — Elf', '', ['power' => '3', 'toughness' => '1', 'manaCost' => '{4}{G}', 'colors' => ['G']]);
        $this->made(0, 'Creature — Goblin', '', ['power' => '1', 'toughness' => '4', 'manaCost' => '{R}{R}', 'colors' => ['R']]);
        $this->made(1, 'Creature — Elf', '', ['power' => '5', 'toughness' => '6', 'manaCost' => '{6}']);
        $this->made(1, 'Artifact');
        $this->lands(0, 'Forest', 2);
        $this->lands(0, 'Mountain', 1);
        $this->made(0, 'Artifact Creature — Golem', '', zone: GameObject::GRAVEYARD);
        $this->made(0, 'Land', '', zone: GameObject::GRAVEYARD);
        $this->made(1, 'Sorcery', '', zone: GameObject::GRAVEYARD);
        $this->hand(0, 'Shock');
        $this->hand(1, 'Shock');
        $this->hand(1, 'Shock');
        $this->assertSame($worth, $this->worth($amount), $amount);
    }

    public static function amounts(): array
    {
        return [
            [2, 'the number of creatures you control'],
            [3, 'the number of creatures on the battlefield'],
            [2, 'the number of Elves on the battlefield'],
            [2, 'the number of permanents your opponents control'],
            [1, 'the number of creatures you control with power 2 or greater'],
            [4, 'twice the number of creatures you control'],
            [3, 'one plus the number of creatures you control'],
            [2, 'half the number of lands you control, rounded up'],
            [1, 'half the number of lands you control, rounded down'],
            [3, 'the greatest power among creatures you control'],
            [4, 'the greatest toughness among creatures you control'],
            [5, 'the greatest mana value among creatures you control'],
            [2, 'the number of colors among permanents you control'],
            [2, 'the number of basic land types among lands you control'],
            [2, 'your devotion to red'],
            [3, 'your devotion to red and green'],
            [1, 'the number of cards in your hand'],
            [1, 'the number of creature cards in your graveyard'],
            [3, 'the number of cards in all graveyards'],
            [3, 'the number of card types among cards in your graveyard'],
            [4, 'the number of card types among cards in all graveyards'],
            [20, 'your life total'],
            [1, 'the number of opponents you have'],
            [0, 'the number of enchantments you control'],
        ];
    }

    public function testWhatHappenedThisTurn(): void
    {
        $token = 'Create a 1/1 white Soldier creature token.';
        $this->assertSame(0, $this->worth('the number of creatures that died this turn'));
        $this->play('Sorcery', $token);
        $this->play('Sorcery', $token);
        $this->play('Sorcery', 'Destroy target creature.', ['o:'.$this->creature(1, 1, 1)]);
        $this->play('Sorcery', 'Destroy target creature.', ['o:'.$this->creature(0, 1, 1)]);
        $this->assertSame(2, $this->worth('the number of creatures that died this turn'));
        $this->assertSame(3, $this->worth('the number of creatures that entered the battlefield under your control this turn'));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame(0, $this->worth('the number of creatures that died this turn'));
    }

    public function testTheAmountIsCountedAsItResolves(): void
    {
        $spell = $this->made(0, 'Sorcery', 'You gain life equal to the number of creatures you control.', zone: GameObject::HAND);
        $bolt = $this->made(1, 'Instant', 'Destroy target creature.', zone: GameObject::HAND);
        $this->creature(0, 1, 1);
        $gone = $this->creature(0, 1, 1);
        $this->game->cast(0, $spell);
        $this->game->pass(0);
        $this->game->cast(1, $bolt, 0, ["o:{$gone}"]);
        $this->settle();
        $this->assertSame(21, $this->life(0));
    }

    /** One wording for each kind of effect that an amount can belong to. */
    public function testEveryKindOfEffectTakesAnAmount(): void
    {
        $this->lands(0, 'Forest', 3);
        $x = ', where X is the number of lands you control.';
        $bear = $this->creature(0, 1, 1);

        $this->play('Sorcery', "Put X +1/+1 counters on target creature{$x}", ["o:{$bear}"]);
        $this->assertStats(4, 4, $bear);
        $this->play('Sorcery', "Target creature gets -X/-0 until end of turn{$x}", ["o:{$bear}"]);
        $this->assertStats(1, 4, $bear);
        $this->play('Sorcery', 'Target creature gets +1/+2 until end of turn for each land you control.', ["o:{$bear}"]);
        $this->assertStats(4, 10, $bear);
        $this->play('Sorcery', "Target opponent loses X life and you gain X life{$x}", ['p:1']);
        $this->assertSame([23, 17], [$this->life(0), $this->life(1)]);
        $this->play('Sorcery', "Target player draws X cards{$x}", ['p:0']);
        $this->assertCount(3, $this->game->players[0]->hand);
        $this->play('Sorcery', "Target player mills X cards{$x}", ['p:1']);
        $this->assertCount(3, $this->game->players[1]->graveyard);
        $this->play('Sorcery', 'Counting deals damage equal to the number of lands you control to any target.', ['p:1'], ['name' => 'Counting']);
        $this->assertSame(14, $this->life(1));

        $before = count($this->game->battlefield);
        $this->play('Sorcery', 'Create a 1/1 green Saproling creature token for each land you control.');
        $this->assertCount($before + 3, $this->game->battlefield);
        $this->play('Sorcery', "Create an X/X green Ooze creature token{$x}");
        $this->assertStats(3, 3, $this->game->battlefield[array_key_last($this->game->battlefield)]);
    }

    public function testNoneAtAllDoesNothing(): void
    {
        $this->hand(1, 'Shock');
        $this->play('Sorcery', 'Target player discards X cards, where X is the number of artifacts you control.', ['p:1']);
        $this->assertCount(1, $this->game->players[1]->hand);
        $this->assertNull($this->game->pendingChoice);
        $this->play('Sorcery', 'You draw cards equal to the number of artifacts you control.');
        $this->play('Sorcery', 'Create a 1/1 green Saproling creature token for each artifact you control.');
        $this->assertSame([], $this->game->battlefield);
        $this->assertSame([], $this->game->players[0]->hand);
        // Less than nothing is nothing.
        $this->creature(0, -3, 3);
        $this->assertSame(0, $this->worth('the greatest power among creatures you control'));
    }

    public function testAsMuchAsTheTargetHas(): void
    {
        $bear = $this->creature(1, 3, 5);
        $this->play('Sorcery', 'Put two +1/+1 counters on target creature.', ["o:{$bear}"]);
        // It is gone when its power is asked for: as it last was (rule 608.2h).
        $this->play('Sorcery', 'Destroy target creature. You gain life equal to its power.', ["o:{$bear}"]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
        $this->assertSame(25, $this->life(0));

        $other = $this->creature(0, 2, 6);
        $this->play('Sorcery', "Tap target creature. You gain life equal to that creature's toughness.", ["o:{$other}"]);
        $this->assertSame(31, $this->life(0));
        $this->play('Sorcery', 'Target creature gets +X/+0 until end of turn, where X is its power.', ["o:{$other}"]);
        $this->assertStats(4, 6, $other);
    }

    public function testASacrificedCreatureIsTheOneThatCountsMost(): void
    {
        $small = $this->creature(0, 1, 1);
        $big = $this->creature(0, 4, 4);
        $this->play('Sorcery', 'Put a +1/+1 counter on target creature.', ["o:{$big}"]);
        $fling = $this->made(0, 'Instant', "As an additional cost to cast this spell, sacrifice a creature.\nHurler deals damage equal to the sacrificed creature's power to any target.", ['name' => 'Hurler'], GameObject::HAND);
        $this->game->cast(0, $fling, 0, ['p:1']);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($big), $this->zone($small)]);
        $this->settle();
        $this->assertSame(15, $this->life(1));
    }

    public function testATreasureThatPaidIsNotSacrificedAgain(): void
    {
        $this->made(0, 'Artifact — Treasure', '{T}, Sacrifice this artifact: Add one mana of any color.');
        $this->lands(0, 'Forest', 1);
        $spell = $this->made(0, 'Sorcery', "As an additional cost to cast this spell, sacrifice an artifact.\nDraw a card.", ['manaCost' => '{1}{R}'], GameObject::HAND);
        $this->restore();
        $this->assertFalse($this->game->canCast(0, $spell));
        $this->battlefield(0, 'Mountain');
        $this->restore();
        $this->assertTrue($this->game->canCast(0, $spell));
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertCount(1, $this->game->players[0]->hand);
    }

    public function testASacrificeAsTheCostOfAnAbility(): void
    {
        $altar = $this->made(0, 'Artifact', "Sacrifice a creature: Target player mills cards equal to the sacrificed creature's toughness.");
        $outlet = $this->made(0, 'Artifact', 'Sacrifice a creature: You gain 1 life.');
        $tough = $this->creature(0, 0, 4);
        $strong = $this->creature(0, 5, 1);
        $weak = $this->creature(0, 1, 1);
        $this->game->activate(0, $altar, 0, ['p:1']);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($tough));
        $this->settle();
        $this->assertCount(4, $this->game->players[1]->graveyard);
        // Nothing of it is counted: the weakest, as always.
        $this->game->activate(0, $outlet, 0);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($weak), $this->zone($strong)]);
    }

    public function testWhatATriggerIsAbout(): void
    {
        $this->made(0, 'Enchantment', "Whenever a creature you control enters, you gain life equal to that creature's power.");
        $this->made(0, 'Enchantment', "Whenever another creature you control dies, each opponent loses life equal to that creature's toughness.");
        $bear = $this->play('Creature — Bear', '', [], ['power' => '3', 'toughness' => '4']);
        $this->assertSame([23, 20], [$this->life(0), $this->life(1)]);
        $this->play('Sorcery', 'Put a +1/+1 counter on target creature.', ["o:{$bear}"]);
        $this->play('Sorcery', 'Destroy target creature.', ["o:{$bear}"]);
        $this->assertSame([23, 15], [$this->life(0), $this->life(1)]);
        $theirs = $this->creature(1, 6, 6);
        $this->play('Sorcery', 'Destroy target creature.', ["o:{$theirs}"]);
        $this->assertSame([23, 15], [$this->life(0), $this->life(1)], 'Not yours.');
    }

    public function testThatSpellsManaValue(): void
    {
        $this->made(0, 'Enchantment', "Whenever you cast a creature spell, you gain life equal to that spell's mana value.");
        $this->lands(0, 'Forest', 4);
        $this->play('Creature — Bear', '', [], ['manaCost' => '{3}{G}']);
        $this->assertSame(24, $this->life(0));
        $this->play('Artifact');
        $this->assertSame(24, $this->life(0));
    }

    public function testThatMany(): void
    {
        $pridemate = $this->creature(0, 1, 1, 'Whenever you gain life, put that many +1/+1 counters on this creature.');
        $this->made(0, 'Enchantment', 'Whenever an opponent loses life, you gain that much life.');
        $this->play('Sorcery', 'You gain 3 life.');
        $this->assertStats(4, 4, $pridemate);
        $this->play('Sorcery', 'Target player loses 2 life.', ['p:1']);
        $this->assertSame(25, $this->life(0));
        $this->assertStats(6, 6, $pridemate);
        $this->play('Sorcery', 'Target player loses 2 life.', ['p:0']);
        $this->assertStats(6, 6, $pridemate);
    }

    public function testThatMuchCombatDamage(): void
    {
        $raider = $this->creature(0, 3, 3, 'Whenever this creature deals combat damage to a player, create that many 1/1 red Goblin creature tokens.');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$raider]);
        $before = count($this->game->battlefield);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(17, $this->life(1));
        $this->assertCount($before + 3, $this->game->battlefield);
    }

    public function testLastingBonuses(): void
    {
        $lone = $this->creature(0, 1, 1, 'This creature gets +1/+0 for each other creature you control.');
        $golem = $this->creature(0, 2, 5, 'This creature gets -1/-1 for each creature your opponents control.');
        $sword = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +X/+X, where X is the number of artifacts you control.\nEquip {1}");
        $this->assertStats(2, 1, $lone);
        $this->assertStats(2, 5, $golem);
        $this->creature(1, 1, 1);
        $this->assertStats(1, 4, $golem);
        $this->game->objects[$sword]->attachedTo = $lone;
        $this->assertStats(3, 2, $lone);
        $this->made(0, 'Artifact');
        $this->assertStats(4, 3, $lone);
    }

    public function testATeamsBonus(): void
    {
        $caller = $this->made(0, 'Creature — Elf', 'Other Elf creatures you control get +1/+1 for each +1/+1 counter on this creature.');
        $elf = $this->made(0, 'Creature — Elf');
        $bear = $this->creature(0, 2, 2);
        $theirs = $this->made(1, 'Creature — Elf');
        $this->assertStats(2, 2, $elf);
        $this->play('Sorcery', 'Put two +1/+1 counters on target creature.', ["o:{$caller}"]);
        $this->assertStats(4, 4, $caller);
        $this->assertStats(4, 4, $elf);
        $this->assertStats(2, 2, $bear);
        $this->assertStats(2, 2, $theirs);
    }

    public function testPowerAndToughnessThatCount(): void
    {
        $goyf = $this->made(0, 'Creature — Lhurgoyf', "This creature's power is equal to the number of card types among cards in all graveyards and its toughness is equal to that number plus 1.", ['power' => '*', 'toughness' => '1+*']);
        $treefolk = $this->made(0, 'Creature — Treefolk', "This creature's power and toughness are each equal to the number of Forests you control.", ['power' => '*', 'toughness' => '*']);
        $this->lands(0, 'Forest', 2);
        $this->assertStats(0, 1, $goyf);
        $this->assertStats(2, 2, $treefolk);
        $this->made(1, 'Artifact Creature — Golem', zone: GameObject::GRAVEYARD);
        $this->assertStats(2, 3, $goyf);
        $this->battlefield(0, 'Forest');
        $this->battlefield(1, 'Forest');
        $this->assertStats(3, 3, $treefolk);
    }

    public function testRustingGolemCountsItsFadeCounters(): void
    {
        $golem = $this->made(0, 'Artifact Creature — Golem', "Fading 5 (This creature enters with five fade counters on it. At the beginning of your upkeep, remove a fade counter from it. If you can't, sacrifice it.)\nThis creature's power and toughness are each equal to the number of fade counters on it.", ['power' => '*', 'toughness' => '*'], GameObject::HAND);
        $this->game->cast(0, $golem);
        $this->settle();
        $this->assertStats(5, 5, $golem);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertStats(4, 4, $golem);
    }

    public function testEnteringWithCounters(): void
    {
        $this->creature(0, 1, 1);
        $this->creature(0, 1, 1);
        $avatar = $this->play('Creature — Avatar', 'This creature enters with a +1/+1 counter on it for each other creature you control.', [], ['power' => '1', 'toughness' => '1']);
        $this->assertStats(3, 3, $avatar);
        // Those on a token are put on the token, not on what made it.
        $maker = $this->play('Creature — Wizard', 'When this creature enters, create a 0/0 green Ooze creature token. Put X +1/+1 counters on it, where X is the number of creatures you control.');
        $this->assertStats(2, 2, $maker);
        // The token is counted too.
        $this->assertStats(5, 5, $this->game->battlefield[array_key_last($this->game->battlefield)]);
    }

    public function testCostsLessForEach(): void
    {
        $this->lands(0, 'Forest', 2);
        $spell = $this->made(0, 'Sorcery', "This spell costs {1} less to cast for each creature you control.\nDraw a card.", ['manaCost' => '{4}'], GameObject::HAND);
        $this->creature(0, 1, 1);
        $this->creature(1, 1, 1);
        $this->restore();
        $this->assertFalse($this->game->canCast(0, $spell));
        $this->creature(0, 1, 1);
        $this->restore();
        $this->assertTrue($this->game->canCast(0, $spell));
        $this->game->cast(0, $spell);
        $this->assertCount(2, array_filter($this->game->battlefield, fn (int $id) => $this->game->objects[$id]->tapped));
    }

    public function testManaForEach(): void
    {
        $sanctum = $this->made(0, 'Land', '{T}: Add {G} for each creature you control.');
        $spell = $this->made(0, 'Sorcery', 'Draw a card.', ['manaCost' => '{G}{G}'], GameObject::HAND);
        $this->creature(0, 1, 1);
        $this->restore();
        $this->assertFalse($this->game->canCast(0, $spell));
        $this->creature(0, 1, 1);
        $this->restore();
        $this->assertTrue($this->game->canCast(0, $spell));
        $this->game->cast(0, $spell);
        $this->assertTrue($this->game->objects[$sanctum]->tapped);
    }

    public function testMoreManaThanItsControllerHas(): void
    {
        $this->hand(0, 'Shock');
        $this->lands(1, 'Forest', 1);
        $spell = $this->made(1, 'Instant', 'You gain 5 life.', zone: GameObject::HAND);
        $stop = $this->made(0, 'Instant', 'Counter target spell unless its controller pays {1} for each card in your hand.', zone: GameObject::HAND);
        $this->hand(0, 'Shock');
        $this->game->pass(0);
        $this->game->cast(1, $spell);
        $this->game->pass(1);
        $this->game->cast(0, $stop, 0, ['s:'.$this->game->stack[0]['id']]);
        $this->settle();
        $this->assertSame(20, $this->life(1), 'One land does not pay for two cards.');
    }
}
