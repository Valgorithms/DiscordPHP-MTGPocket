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
use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Abilities and creature types that are lost, and mana that is not.
 *
 * @covers \MTGPocket\Game\BecomeText
 * @covers \MTGPocket\Game\Changes
 * @covers \MTGPocket\Game\Mana\ManaPool
 */
final class LosesTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function does(string $text, array $targets = []): void
    {
        $id = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $id, 0, $targets);
        $this->settle();
    }

    private function creature(int $seat, string $text, string $types = 'Bear', int $size = 2): int
    {
        return $this->made($seat, "Creature — {$types}", $text, ['power' => (string) $size, 'toughness' => (string) $size]);
    }

    private function has(int $id, string $keyword): bool
    {
        return $this->game->hasKeyword($this->game->objects[$id], $keyword);
    }

    private function pool(int $seat = 0): string
    {
        return implode('', array_map(str_repeat(...), array_keys($this->game->players[$seat]->manaPool->amounts()), $this->game->players[$seat]->manaPool->amounts()));
    }

    public function testAKeywordForATurn(): void
    {
        $bird = $this->creature(1, "Flying, vigilance");
        $this->does('Target creature loses flying until end of turn.', ["o:{$bird}"]);
        $this->assertSame([false, true], [$this->has($bird, 'flying'), $this->has($bird, 'vigilance')]);
        $this->game = Game::fromArray($this->saved());
        $this->assertFalse($this->has($bird, 'flying'));
        // Gained since, so it has it again.
        $this->does('Target creature gains flying until end of turn.', ["o:{$bird}"]);
        $this->assertTrue($this->has($bird, 'flying'));
        $this->does('Target creature loses flying until end of turn.', ["o:{$bird}"]);
        $this->assertFalse($this->has($bird, 'flying'));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertTrue($this->has($bird, 'flying'));
    }

    public function testItIsNotShownAsAKeyword(): void
    {
        $bird = $this->creature(1, 'Flying');
        $this->does('Target creature loses flying until end of turn.', ["o:{$bird}"]);
        $this->assertSame([], $this->game->keywords($this->game->objects[$bird]));
    }

    public function testIndestructibleBeforeTheDamageCounts(): void
    {
        $golem = $this->creature(1, 'Indestructible');
        $this->does('CARDNAME deals 3 damage to target creature.', ["o:{$golem}"]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($golem));
        $other = $this->creature(1, 'Indestructible');
        $this->does('CARDNAME deals 3 damage to target creature. That creature loses indestructible until end of turn.', ["o:{$other}"]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($golem), $this->zone($other)]);
    }

    public function testHexproofOfAllTheyControl(): void
    {
        [$theirs, $mine] = [$this->creature(1, 'Hexproof'), $this->creature(0, 'Hexproof')];
        $land = $this->made(1, 'Land', 'Hexproof');
        $this->does('Permanents your opponents control lose hexproof and indestructible until end of turn.');
        $this->assertSame([false, false, true], array_map(fn (int $id) => $this->has($id, 'hexproof'), [$theirs, $land, $mine]));
        $this->does('Destroy target creature.', ["o:{$theirs}"]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($theirs));
    }

    public function testDefenderCanAttack(): void
    {
        $wall = $this->creature(0, "Defender\n{0}: CARDNAME loses defender until end of turn.");
        $this->game->objects[$wall]->sick = false;
        $this->assertTrue($this->has($wall, 'defender'));
        $this->game->activate(0, $wall, 0);
        $this->settle();
        $this->passUntil(Step::DeclareAttackers, $this->game->turn);
        $this->assertSame([$wall], $this->game->attackCandidates());
    }

    public function testAnEquipmentThatTakesFlying(): void
    {
        $bird = $this->creature(0, 'Flying');
        $this->made(0, 'Enchantment', 'Creatures you control have flying and vigilance.');
        $hammer = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +3/+3 and loses flying.\nEquip {0}");
        $this->game->objects[$hammer]->attachedTo = $bird;
        $this->assertSame([5, false, true], [$this->game->power($this->game->objects[$bird]), $this->has($bird, 'flying'), $this->has($bird, 'vigilance')]);
        $this->does('Target creature gains flying until end of turn.', ["o:{$bird}"]);
        $this->assertTrue($this->has($bird, 'flying'));
    }

    public function testCantHaveOrGain(): void
    {
        [$theirs, $mine] = [$this->creature(1, 'Flying'), $this->creature(0, 'Flying')];
        $this->made(0, 'Enchantment Creature — Archetype', "Creatures you control have flying.\nCreatures your opponents control lose flying and can't have or gain flying.", ['power' => '3', 'toughness' => '2']);
        $this->does('Target creature gains flying until end of turn.', ["o:{$theirs}"]);
        $this->assertSame([false, true], [$this->has($theirs, 'flying'), $this->has($mine, 'flying')]);
    }

    public function testLastsAsLongAsItSays(): void
    {
        $wall = $this->creature(0, "Defender\nWhen CARDNAME blocks, it loses defender.");
        $attacker = $this->creature(1, '', 'Bear', 1);
        $this->passUntil(Step::DeclareAttackers, $this->game->turn + 1);
        $this->game->declareAttackers(1, [$attacker]);
        $this->passUntil(Step::DeclareBlockers, $this->game->turn);
        $this->game->declareBlockers(0, [$wall => $attacker]);
        $this->settle();
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertFalse($this->has($wall, 'defender'));
    }

    public function testAllCreatureTypes(): void
    {
        $elf = $this->creature(1, '', 'Elf Warrior');
        $shape = $this->creature(1, 'Changeling', 'Shapeshifter');
        $is = fn (int $id, string $type) => in_array("o:{$id}", $this->game->targetOptions(0, "subtype_creature_{$type}"), true);
        $this->assertSame([true, false, true], [$is($elf, 'Elf'), $is($elf, 'Goblin'), $is($shape, 'Goblin')]);
        $this->does('Target creature gets +1/+0 and loses all creature types until end of turn.', ["o:{$elf}"]);
        $this->does('Target creature loses all creature types until end of turn.', ["o:{$shape}"]);
        $this->assertSame([false, false], [$is($elf, 'Elf'), $is($shape, 'Goblin')]);
        $this->assertSame(['Creature', 'Creature'], [$this->game->objects[$elf]->definition()->typeLine, $this->game->objects[$shape]->definition()->typeLine]);
        $this->does('Target creature gains all creature types until end of turn.', ["o:{$elf}"]);
        $this->assertTrue($is($elf, 'Goblin'));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame([true, false], [$is($elf, 'Elf'), $is($elf, 'Goblin')]);
    }

    public function testUnspentMana(): void
    {
        $elemental = $this->creature(0, "You don't lose unspent green mana as steps and phases end.\nCARDNAME gets +1/+1 for each unspent green mana you have.");
        $this->does('Add {G}{G}{R}.');
        $this->assertSame('RGG', $this->pool());
        $this->assertSame(4, $this->game->power($this->game->objects[$elemental]));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame('GG', $this->pool());
        $this->game->objects[$elemental]->zone = GameObject::EXILE;
        $this->game->battlefield = array_values(array_diff($this->game->battlefield, [$elemental]));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame('', $this->pool());
    }

    public function testUnspentManaBecomes(): void
    {
        $this->made(0, 'Enchantment', 'If you would lose unspent mana, that mana becomes black instead.');
        $this->does('Add {G}{G}{B}.');
        $this->passUntil(Step::PostcombatMain, $this->game->turn);
        $this->assertSame('BBB', $this->pool());
        $this->game->players[1]->manaPool->add('G');
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame(['BBB', ''], [$this->pool(), $this->pool(1)]);
    }

    public function testUnspentManaThisTurn(): void
    {
        $this->does("Until end of turn, you don't lose unspent red mana as steps and phases end.");
        $this->does('Add {R}{G}.');
        $this->passUntil(Step::PostcombatMain, $this->game->turn);
        $this->assertSame('R', $this->pool());
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame('', $this->pool());
    }

    public function testTwiceTheMana(): void
    {
        $this->does('Add {R}{G}{G}. Double the amount of each type of unspent mana you have.');
        $this->assertSame('RRGGGG', $this->pool());
    }

    public function testNotRead(): void
    {
        foreach ([
            // Ward is no keyword of the permanent here.
            'Permanents your opponents control lose hexproof, protection, and ward until end of turn.',
            'All lands lose all abilities except mana abilities.',
            'Target creature loses banding until end of turn.',
        ] as $text) {
            $card = new CardDefinition(['name' => 'Unclear', 'type' => 'Instant', 'types' => ['Instant'], 'text' => $text]);
            $this->assertNotSame([], $card->unsupported, $text);
        }
    }
}
