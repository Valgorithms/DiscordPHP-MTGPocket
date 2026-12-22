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
 * What holds only as long as something is so, and what cards are that are no
 * permanents.
 *
 * @covers \MTGPocket\Game\ConditionText
 * @covers \MTGPocket\Game\Endowing
 */
final class AsLongAsTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function creature(int $seat, string $text = '', string $type = 'Creature — Bear', array $more = []): int
    {
        $id = $this->made($seat, $type, $text, $more);
        $this->game->objects[$id]->sick = false;

        return $id;
    }

    private function casts(string $text, array $targets = [], int $seat = 0): void
    {
        $id = $this->made($seat, 'Instant', $text, [], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, $targets);
        $this->settle();
    }

    /** @return array{0: int, 1: int} */
    private function size(int $id): array
    {
        return [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
    }

    private function has(int $id, string $keyword): bool
    {
        return $this->game->hasKeyword($this->game->objects[$id], $keyword);
    }

    private function buries(int $seat, string $type, string $text = ''): int
    {
        return $this->made($seat, $type, $text, [], GameObject::GRAVEYARD);
    }

    public function testGraveyardsOfBothKinds(): void
    {
        $enforcer = $this->creature(0, 'This creature has first strike and trample as long as an instant card and a sorcery card are in your graveyard.');
        $swimmer = $this->creature(0, 'This creature gets +3/+0 as long as there are ten or more cards in a single graveyard.');
        $this->buries(0, 'Instant');
        $this->assertFalse($this->has($enforcer, 'trample'));
        $this->buries(0, 'Sorcery');
        $this->assertTrue($this->has($enforcer, 'trample'));
        for ($i = 0; $i < 9; $i++) {
            $this->buries(1, 'Land');
        }
        $this->assertSame([2, 2], $this->size($swimmer), 'Eleven, in two graveyards.');
        $this->buries(1, 'Land');
        $this->assertSame([5, 2], $this->size($swimmer));
    }

    public function testBothConditionsOfOneTurn(): void
    {
        $cloud = $this->creature(0, "During your turn, as long as this creature is equipped, it has double strike and indestructible.");
        $this->assertFalse($this->has($cloud, 'double strike'));
        $axe = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +1/+0.\nEquip {1}");
        $this->game->objects[$axe]->attachedTo = $cloud;
        $this->assertTrue($this->has($cloud, 'double strike'));
        $this->passUntil(Step::Upkeep, $this->game->turn + 1);
        $this->assertFalse($this->has($cloud, 'indestructible'));
    }

    public function testOnlyWhenThereIsExactlyOne(): void
    {
        $this->made(0, 'Enchantment', 'As long as you control exactly one creature, that creature gets +2/+0 and has deathtouch and lifelink.');
        $bear = $this->creature(0);
        $this->creature(1);
        $this->assertSame([[4, 2], true], [$this->size($bear), $this->has($bear, 'lifelink')]);
        $this->creature(0);
        $this->assertSame([[2, 2], false], [$this->size($bear), $this->has($bear, 'lifelink')]);
    }

    public function testItselfAndOthers(): void
    {
        $advocate = $this->creature(0, 'As long as you control six or more lands, this creature and land creatures you control get +2/+2.');
        $elemental = $this->creature(0, '', 'Land Creature — Elemental');
        $bear = $this->creature(0);
        $this->lands(0, 'Forest', 4);
        $this->assertSame([2, 2], $this->size($advocate));
        $this->lands(0, 'Forest', 1);
        $this->assertSame([[4, 4], [4, 4], [2, 2]], [$this->size($advocate), $this->size($elemental), $this->size($bear)]);
    }

    public function testVehiclesOnlyWhileTheyAreCreatures(): void
    {
        $this->creature(0, "Each Vehicle you control gets +1/+1 as long as it's a creature.");
        $car = $this->made(0, 'Artifact — Vehicle', 'Crew 1', ['power' => '3', 'toughness' => '3']);
        $this->casts('Target artifact becomes a creature in addition to its other types until end of turn.', ["o:{$car}"]);
        $this->assertSame([4, 4], $this->size($car));
    }

    public function testUntilItDealsDamage(): void
    {
        $ruiner = $this->creature(0, "This creature has hexproof as long as it hasn't dealt damage yet.");
        $this->assertTrue($this->has($ruiner, 'hexproof'));
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$ruiner]);
        $this->passUntil(Step::PostcombatMain);
        $this->restore();
        $this->assertFalse($this->has($ruiner, 'hexproof'));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertFalse($this->has($ruiner, 'hexproof'), 'Not only this turn.');
        $this->casts('Exile target creature, then return it to the battlefield under its owner\'s control.', ["o:{$ruiner}"]);
        $this->assertTrue($this->has($ruiner, 'hexproof'), 'A new one.');
    }

    public function testWhatIsOnTopOfTheLibrary(): void
    {
        $channeler = $this->creature(0, "As long as the top card of your library is a creature card, this creature gets +3/+3.\nAs long as the top card of your library is a land card, this creature has \"{T}: Add two mana of any one color.\"");
        $this->assertSame([2, 2], $this->size($channeler));
        $this->game->priority = 0;
        $this->assertNotSame([], $this->game->objects[$channeler]->definition()->manaAbility ?? $this->game->activatableAbilities(0));
        $this->made(0, 'Creature', '', [], GameObject::LIBRARY);
        $this->assertSame([5, 5], $this->size($channeler));
    }

    public function testAnEnduringStoryLasts(): void
    {
        $hero = $this->creature(0, "Storied\nAs long as you have an enduring story, this creature gets +1/+0 and has vigilance.", 'Legendary Creature — Dwarf');
        $this->made(0, 'Artifact');
        $this->settleBoard();
        $this->assertSame([2, 2], $this->size($hero), 'Only two.');
        $saga = $this->made(0, 'Artifact');
        $this->settleBoard();
        $this->assertSame([3, 2], $this->size($hero));
        $this->casts('Destroy target artifact.', ["o:{$saga}"]);
        $this->restore();
        $this->assertSame([[3, 2], true], [$this->size($hero), $this->has($hero, 'vigilance')], 'For the rest of the game.');
    }

    /** Lets what follows from the board happen. */
    private function settleBoard(): void
    {
        $this->casts('You gain 1 life.');
    }

    public function testKeywordsThatAreAbilities(): void
    {
        $this->made(0, 'Creature', 'Other creatures you control have afflict 2.');
        $bear = $this->creature(0);
        $blocker = $this->creature(1);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$bear]);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$blocker => $bear]);
        $this->settle();
        $this->assertSame(18, $this->life(1));

        $this->newGame();
        $this->made(0, 'Creature', 'Equipment you control have equip {0} as long as you control three or more artifacts.');
        $bear = $this->creature(0);
        $axe = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +1/+0.\nEquip {3}");
        $this->made(0, 'Artifact');
        $this->settleBoard();
        $this->assertSame([], $this->game->activatableAbilities(0));
        $this->made(0, 'Artifact');
        $this->settleBoard();
        $this->game->priority = 0;
        $ways = $this->game->activatableAbilities(0);
        $this->assertCount(1, $ways);
        $this->game->activate(0, $axe, $ways[0]['index'] ?? $ways[0][1], ["o:{$bear}"]);
        $this->settle();
        $this->assertSame([3, 2], $this->size($bear));
    }

    public function testEveryKeywordOnItsOwn(): void
    {
        $this->creature(0, 'At the beginning of each combat, creatures you control gain first strike until end of turn if a creature you control has first strike. The same is true for flying, trample, and vigilance.');
        $bear = $this->creature(0);
        $this->creature(0, 'Flying, vigilance');
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        $this->assertSame([false, true, false, true], array_map(fn (string $word) => $this->has($bear, $word), ['first strike', 'flying', 'trample', 'vigilance']));
    }

    public function testCardsAreOfTheTypeToo(): void
    {
        $this->made(0, 'Enchantment', "Creatures you control are Elves in addition to their other types. The same is true for creature spells you control and creature cards you own that aren't on the battlefield.");
        $this->made(0, 'Enchantment', 'Whenever you cast an Elf spell, you gain 1 life.');
        $bear = $this->made(0, 'Creature — Bear', '', [], GameObject::HAND);
        $rock = $this->made(0, 'Artifact', '', [], GameObject::HAND);
        $deep = $this->made(0, 'Creature — Bear', '', [], GameObject::LIBRARY);
        $theirs = $this->made(1, 'Creature — Bear', '', [], GameObject::HAND);
        $this->settleBoard();
        $this->assertSame([['Bear', 'Elf'], [], ['Bear', 'Elf'], ['Bear']], array_map(fn (int $id) => $this->game->objects[$id]->printed()->subtypes, [$bear, $rock, $deep, $theirs]));
        $this->game->priority = 0;
        $this->game->cast(0, $bear);
        $this->settle();
        $this->assertSame(22, $this->life(0));
        $this->assertContains('Elf', $this->game->objects[$bear]->definition()->subtypes);
    }

    public function testItsOwnPowerDoesNotWaitForItself(): void
    {
        $bear = $this->creature(0, 'This creature gets +2/+2 as long as its power is 4 or greater.');
        $this->assertSame([2, 2], $this->size($bear), 'Not because of what it would get.');
        $this->casts('Target creature gets +2/+0 until end of turn.', ["o:{$bear}"]);
        $this->assertSame([6, 4], $this->size($bear));
    }

    public function testItIsTheEnchantedCreature(): void
    {
        $bear = $this->creature(0);
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature has shroud as long as it's untapped.");
        $this->game->objects[$aura]->attachedTo = $bear;
        $this->assertTrue($this->has($bear, 'shroud'));
        $this->game->objects[$bear]->tapped = true;
        $this->assertFalse($this->has($bear, 'shroud'), 'The creature is tapped, not the Aura.');
    }

    public function testItReturnsUnderYourControl(): void
    {
        $ghost = $this->creature(1, '{0}: Exile this creature, then return it to the battlefield under your control.');
        $this->casts('Gain control of target creature until end of turn.', ["o:{$ghost}"]);
        $this->game->priority = 0;
        $this->game->activate(0, $ghost, 0);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($ghost), $this->game->objects[$ghost]->controller]);
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame(0, $this->game->objects[$ghost]->controller);
    }

    /**
     * @dataProvider unread
     *
     * @param string $text
     */
    public function testWhatIsNotUnderstoodIsLeftUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Zorp', 'type' => 'Creature', 'text' => $text, 'power' => '1', 'toughness' => '1']))->unsupported);
    }

    public static function unread(): array
    {
        return [
            ['As long as you feel lucky, this creature gets +1/+1.'],
            ['As long as you control exactly one creature, that creature sings.'],
            ['Other creatures you control have juggling 2.'],
            ['Creatures you control are Elves in addition to their other types. The same is true for the weather.'],
            ['As long as a creature card with flying is in a graveyard, this creature has flying. The same is true for juggling and haste.'],
        ];
    }
}
