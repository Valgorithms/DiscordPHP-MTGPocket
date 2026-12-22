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
 * What happens as permanents are tapped for mana: more of it, other mana, and what triggers.
 *
 * @covers \MTGPocket\Game\ManaText
 * @covers \MTGPocket\Game\ManaSources
 * @covers \MTGPocket\Game\HappeningText
 */
final class TappedForManaTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function held(int $seat, string $cost, string $text = '', string $type = 'Instant'): int
    {
        return $this->made($seat, $type, $text === '' ? 'You gain 1 life.' : $text, ['manaCost' => $cost], GameObject::HAND);
    }

    private function can(int $seat, int $card): bool
    {
        $this->game->priority = $seat;

        return $this->game->canCast($seat, $card);
    }

    private function cast(int $seat, int $card, array $targets = []): void
    {
        $this->game->priority = $seat;
        $this->game->cast($seat, $card, 0, $targets);
        $this->settle();
    }

    private function pool(int $seat): int
    {
        return $this->game->players[$seat]->manaPool->total();
    }

    public function testWhoeverTapsALandGetsOneMoreOfAType(): void
    {
        // Heartbeat of Spring
        $this->made(0, 'Enchantment', 'Whenever a player taps a land for mana, that player adds one mana of any type that land produced.');
        $this->lands(0, 'Forest', 1);
        $this->lands(1, 'Island', 1);
        $this->assertTrue($this->can(0, $this->held(0, '{G}{G}')));
        $this->assertFalse($this->can(0, $this->held(0, '{G}{U}')));
        $this->assertTrue($this->can(1, $this->held(1, '{U}{U}')), 'the opponent too');
        $this->assertFalse($this->can(1, $this->held(1, '{2}{U}')));
    }

    public function testADualLandMakesTwoOfTheSame(): void
    {
        $this->made(0, 'Artifact', 'If you tap a permanent for mana, it produces twice as much of that mana instead.');
        $this->made(0, 'Land', '{T}: Add {G} or {U}.');
        $this->assertTrue($this->can(0, $this->held(0, '{U}{U}')));
        $this->assertTrue($this->can(0, $this->held(0, '{G}{G}')));
        $this->assertFalse($this->can(0, $this->held(0, '{G}{U}')), 'twice as much of that mana');
    }

    public function testTwiceAndThreeTimesMultiplyAndOnlyWhatThePermanentMakes(): void
    {
        $this->made(0, 'Artifact', 'If you tap a permanent for mana, it produces twice as much of that mana instead.');
        $this->made(0, 'Artifact', 'If you tap a basic land for mana, it produces three times as much of that mana instead.');
        // Vernal Bloom, of the opponent: its mana is not what the land produced.
        $this->made(1, 'Enchantment', 'Whenever a Forest is tapped for mana, its controller adds an additional {G}.');
        $this->lands(0, 'Forest', 1);
        $this->lands(1, 'Forest', 1);
        $this->assertTrue($this->can(0, $this->held(0, '{7}')));
        $this->assertFalse($this->can(0, $this->held(0, '{8}')));
        $this->assertTrue($this->can(1, $this->held(1, '{2}')));
        $this->assertFalse($this->can(1, $this->held(1, '{3}')), 'only yours are doubled');
    }

    public function testWhatIsNotSpentStaysInThePool(): void
    {
        $this->made(0, 'Artifact', 'If you tap a permanent for mana, it produces three times as much of that mana instead.');
        $this->lands(0, 'Forest', 1);
        $this->cast(0, $this->held(0, '{G}'));
        $this->assertSame(2, $this->pool(0));
    }

    public function testMoreOfTheChosenColorOnlyForThatColor(): void
    {
        // Gauntlet of Power
        $this->made(0, 'Artifact', "As CARDNAME enters, choose a color.\nWhenever a basic land is tapped for mana of the chosen color, its controller adds an additional one mana of that color.");
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'G');
        $this->lands(0, 'Forest', 1);
        $this->lands(1, 'Island', 1);
        $this->assertTrue($this->can(0, $this->held(0, '{G}{G}')));
        $this->assertFalse($this->can(1, $this->held(1, '{2}')));
    }

    public function testAnotherTypeInstead(): void
    {
        // Contamination
        $this->made(0, 'Enchantment', 'If a land is tapped for mana, it produces {B} instead of any other type and amount.');
        $this->made(0, 'Land', '{T}: Add {G}{U}.');
        $this->assertFalse($this->can(0, $this->held(0, '{G}')));
        $this->assertTrue($this->can(0, $this->held(0, '{B}')));
        $this->assertFalse($this->can(0, $this->held(0, '{2}')), 'one, whatever the amount');
    }

    public function testEachTypeOfLandMakesAnother(): void
    {
        // Naked Singularity
        $this->made(0, 'Artifact', 'If tapped for mana, Plains produce {R}, Islands produce {G}, Swamps produce {W}, Mountains produce {U}, and Forests produce {B} instead of any other type.');
        $this->lands(0, 'Forest', 1);
        $this->lands(1, 'Island', 1);
        $this->assertTrue($this->can(0, $this->held(0, '{B}')));
        $this->assertFalse($this->can(0, $this->held(0, '{G}')));
        $this->assertTrue($this->can(1, $this->held(1, '{G}')));
    }

    public function testUntilEndOfTurn(): void
    {
        // High Tide
        $this->lands(0, 'Island', 3);
        $this->cast(0, $this->held(0, '{U}', 'Until end of turn, whenever a player taps an Island for mana, that player adds an additional {U}.'));
        $six = $this->held(0, '{4}');
        $this->assertTrue($this->can(0, $six));
        $this->restore();
        $this->assertTrue($this->can(0, $six));
        $this->assertFalse($this->can(0, $this->held(0, '{5}')));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertTrue($this->can(0, $this->held(0, '{3}')));
        $this->assertFalse($this->can(0, $six), 'the turn has ended');
    }

    public function testAnEnchantedLandAddsTwoOfAnyColors(): void
    {
        // Dawn's Reflection
        [$land] = $this->lands(0, 'Forest', 1);
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant land\nWhenever enchanted land is tapped for mana, its controller adds an additional two mana in any combination of colors.");
        $this->game->objects[$aura]->attachedTo = $land;
        $this->assertTrue($this->can(0, $this->held(0, '{G}{U}{R}')));
        $this->assertFalse($this->can(0, $this->held(0, '{U}{U}{R}')), 'the land makes green');
    }

    public function testDamageForEachLandThatIsTappedForMana(): void
    {
        // Manabarbs
        $this->made(0, 'Enchantment', 'Whenever a player taps a land for mana, CARDNAME deals 1 damage to that player.');
        $this->lands(1, 'Island', 3);
        $before = [$this->life(0), $this->life(1)];
        $this->cast(1, $this->held(1, '{1}{U}', 'You gain 1 life.'));
        $this->assertSame([$before[0], $before[1] - 2 + 1], [$this->life(0), $this->life(1)]);
    }

    public function testConvokingIsNotTappingForMana(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you tap a creature for mana, you gain 5 life.');
        $this->made(0, 'Creature — Elf', '{T}: Add {G}.');
        $before = $this->life(0);
        $this->cast(0, $this->held(0, '{G}'));
        $this->assertSame($before + 6, $this->life(0));
        $this->made(0, 'Creature — Bear', '', ['colors' => ['G']]);
        $this->cast(0, $this->held(0, '{G}', "Convoke\nYou gain 1 life."));
        $this->assertSame($before + 7, $this->life(0));
    }

    public function testALandTappedForManaStaysTapped(): void
    {
        // Vorinclex, Voice of Hunger
        $this->made(0, 'Creature — Praetor', "Whenever an opponent taps a land for mana, that land doesn't untap during its controller's next untap step.");
        [$used, $other] = $this->lands(1, 'Island', 2);
        $this->cast(1, $this->held(1, '{U}'));
        $this->game->objects[$other]->tapped = true;
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $tapped = array_filter([$used, $other], fn (int $id) => $this->game->objects[$id]->tapped);
        $this->assertCount(1, $tapped);
    }

    public function testAManaAbilityActivatedByItself(): void
    {
        // Phyrexian Tower beside Mana Reflection and Heartbeat of Spring
        $this->made(0, 'Artifact', 'If you tap a permanent for mana, it produces twice as much of that mana instead.');
        $this->made(0, 'Enchantment', 'Whenever a player taps a land for mana, that player adds one mana of any type that land produced.');
        $this->made(1, 'Enchantment', 'Whenever a player taps a land for mana, CARDNAME deals 1 damage to that player.');
        $tower = $this->made(0, 'Land', '{T}, Sacrifice a creature: Add {B}{B}.');
        $this->made(0, 'Creature — Bear');
        $before = $this->life(0);
        $this->game->priority = 0;
        $this->game->activate(0, $tower, 0, []);
        $this->assertSame(5, $this->pool(0));
        $this->settle();
        $this->assertSame($before - 1, $this->life(0));
    }

    public function testAColorChosenForAManaAbilityIsDoubled(): void
    {
        $this->made(0, 'Artifact', 'If you tap a permanent for mana, it produces twice as much of that mana instead.');
        $fragment = $this->made(0, 'Artifact', '{T}: Add one mana of any color. Each player loses 1 life.');
        $this->game->priority = 0;
        $this->game->activate(0, $fragment, 0, []);
        $this->restore();
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'R');
        $this->assertSame(['R' => 2], array_filter($this->game->players[0]->manaPool->amounts()));
    }
}
