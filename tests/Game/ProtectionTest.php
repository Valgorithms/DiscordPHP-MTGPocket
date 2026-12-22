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
 * Protection from anything that can be described, for permanents and players.
 *
 * @covers \MTGPocket\Game\Game
 * @covers \MTGPocket\Game\TextParser
 */
final class ProtectionTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function creature(int $seat, string $text = '', array $more = [], string $type = 'Creature — Bear'): int
    {
        $id = $this->made($seat, $type, $text, $more);
        $this->game->objects[$id]->sick = false;

        return $id;
    }

    /** Casts a spell of a player with one target. */
    private function aims(int $seat, string $target, string $text = 'This spell deals 1 damage to any target.', array $more = []): void
    {
        $id = $this->made($seat, 'Instant', $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, [$target]);
        $this->settle();
    }

    private function refused(\Closure $does, string $why = ''): void
    {
        try {
            $does();
        } catch (GameException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail($why === '' ? 'That should have been refused.' : $why);
    }

    /**
     * @dataProvider qualities
     *
     * @param string $quality
     * @param array  $from    Cards it is protected from.
     * @param array  $not     Cards it is not.
     */
    public function testWhatItIsProtectedFrom(string $quality, array $from, array $not): void
    {
        $guarded = $this->creature(1, "Protection {$quality}");
        $this->lands(0, 'Forest', 5);
        $this->restore();
        foreach ($from as $more) {
            $this->refused(fn () => $this->aims(0, "o:{$guarded}", 'Tap target creature.', $more), "{$quality}: ".json_encode($more));
        }
        foreach ($not as $more) {
            $this->aims(0, "o:{$guarded}", 'Tap target creature.', $more);
            $this->assertTrue($this->game->objects[$guarded]->tapped, "{$quality}: ".json_encode($more));
            $this->game->objects[$guarded]->tapped = false;
        }
    }

    public static function qualities(): array
    {
        [$red, $black, $both, $none] = [['colors' => ['R']], ['colors' => ['B']], ['colors' => ['B', 'R']], ['colors' => []]];

        return [
            ['from black and from red', [$red, $black, $both], [$none, ['colors' => ['G']]]],
            ['from everything', [$red, $none], []],
            ['from multicolored', [$both], [$red, $none]],
            ['from monocolored', [$red], [$both, $none]],
            ['from mana value 3 or greater', [['manaCost' => '{3}']], [['manaCost' => '{2}']]],
            ['from spells that are one or more colors', [$red], [$none]],
            ['from instants, from Zombies, and from Demons', [$red], []],
        ];
    }

    public function testNotFromAnAbilityWhenOnlyFromSpells(): void
    {
        $guarded = $this->creature(1, 'Protection from spells that are one or more colors');
        $red = $this->creature(0, '{0}: Tap target creature.', ['colors' => ['R']]);
        $this->game->activate(0, $red, 0, ["o:{$guarded}"]);
        $this->settle();
        $this->assertTrue($this->game->objects[$guarded]->tapped);
    }

    public function testCreatureTypesInCombat(): void
    {
        $slayer = $this->creature(0, 'Protection from Demons and from Dragons');
        $demon = $this->creature(1, '', [], 'Creature — Demon');
        $elf = $this->creature(1, '', [], 'Creature — Elf');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$slayer]);
        $this->passUntil(Step::DeclareBlockers);
        $this->assertFalse($this->game->canBlock($this->game->objects[$demon], $this->game->objects[$slayer]));
        $this->assertTrue($this->game->canBlock($this->game->objects[$elf], $this->game->objects[$slayer]));
    }

    public function testDamageFromIt(): void
    {
        $guarded = $this->creature(0, 'Protection from Dragons');
        $dragon = $this->creature(0, '{0}: This creature deals 1 damage to each creature.', [], 'Creature — Dragon');
        $this->game->activate(0, $dragon, 0);
        $this->settle();
        $this->assertSame([0, 1], [$this->game->objects[$guarded]->damage, $this->game->objects[$dragon]->damage]);
    }

    public function testCreaturesOfOpponentsOnly(): void
    {
        $mine = $this->creature(0);
        $this->aims(0, "o:{$mine}", 'Target creature you control gains protection from creatures your opponents control until end of turn.');
        $theirs = $this->creature(1, '{0}: Tap target creature.');
        $own = $this->creature(0, '{0}: Tap target creature.');
        $this->game->priority = 1;
        $this->refused(fn () => $this->game->activate(1, $theirs, 0, ["o:{$mine}"]));
        $this->game->priority = 0;
        $this->game->activate(0, $own, 0, ["o:{$mine}"]);
        $this->settle();
        $this->assertTrue($this->game->objects[$mine]->tapped);
    }

    public function testAurasAndEquipmentFallOff(): void
    {
        $bear = $this->creature(0);
        $red = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +1/+1.", ['colors' => ['R']]);
        $white = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +1/+1.", ['colors' => ['W']]);
        $axe = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +1/+0.\nEquip {1}", ['colors' => ['R']]);
        foreach ([$red, $white, $axe] as $id) {
            $this->game->objects[$id]->attachedTo = $bear;
        }
        $this->aims(0, "o:{$bear}", 'Target creature gains protection from red until end of turn.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($red), $this->zone($white), $this->zone($axe)]);
        $this->assertSame([$bear, null], [$this->game->objects[$white]->attachedTo, $this->game->objects[$axe]->attachedTo]);
    }

    public function testAnAuraThatStays(): void
    {
        $bear = $this->creature(0);
        $ward = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature has protection from white. This effect doesn't remove this Aura.", ['colors' => ['W']], GameObject::HAND);
        $this->game->cast(0, $ward, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, $bear], [$this->zone($ward), $this->game->objects[$ward]->attachedTo]);
        $this->refused(fn () => $this->aims(1, "o:{$bear}", 'Tap target creature.', ['colors' => ['W']]));

        // All of them.
        $this->newGame();
        $bear = $this->creature(0);
        $other = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +1/+1.", ['colors' => ['R']]);
        $this->game->objects[$other]->attachedTo = $bear;
        $ward = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +2/+2 and has protection from each color. This effect doesn't remove Auras.", ['colors' => ['W']], GameObject::HAND);
        $this->game->cast(0, $ward, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, 5], [$this->zone($ward), $this->zone($other), $this->game->power($this->game->objects[$bear])]);
    }

    public function testAPlayerProtectedFromEverything(): void
    {
        $this->made(0, 'Artifact', '{T}: You gain protection from everything until your next turn.');
        $ring = array_key_last($this->game->objects);
        $this->game->activate(0, $ring, 0);
        $this->settle();
        $this->refused(fn () => $this->aims(1, 'p:0'), 'Not a target.');
        $this->aims(1, 'p:1');
        $this->assertSame(19, $this->life(1));
        // Damage without a target is prevented; losing life is not.
        $burn = $this->made(1, 'Instant', 'This spell deals 2 damage to each player.', [], GameObject::HAND);
        $this->game->priority = 1;
        $this->game->cast(1, $burn);
        $this->settle();
        $drain = $this->made(1, 'Instant', 'Each opponent loses 1 life.', [], GameObject::HAND);
        $this->game->priority = 1;
        $this->game->cast(1, $drain);
        $this->settle();
        $this->assertSame([19, 17], [$this->life(0), $this->life(1)]);
        // Until that player's next turn.
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $attacker = $this->creature(1);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(1, [$attacker]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(19, $this->life(0));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->aims(1, 'p:0');
        $this->assertSame(18, $this->life(0));
    }

    public function testAPlayerProtectedFromOpponentsAndNoOneElse(): void
    {
        $this->made(0, 'Creature', 'You have protection from each of your opponents.');
        $this->refused(fn () => $this->aims(1, 'p:0'));
        $this->aims(0, 'p:0');
        $this->assertSame(19, $this->life(0));
    }

    public function testShroudIsForEveryone(): void
    {
        $this->made(0, 'Enchantment', 'You have shroud.');
        $this->refused(fn () => $this->aims(0, 'p:0'));
        $this->refused(fn () => $this->aims(1, 'p:0'));
        $this->newGame();
        $this->aims(0, 'p:1');
        $gain = $this->made(0, 'Instant', 'You gain hexproof until your next turn.', [], GameObject::HAND);
        $this->game->cast(0, $gain);
        $this->settle();
        $this->refused(fn () => $this->aims(1, 'p:0'));
        $this->aims(0, 'p:0');
        $this->assertSame(19, $this->life(0));
    }

    public function testWhatWasChosen(): void
    {
        $emissary = $this->made(0, 'Creature', "As this creature enters, choose a card type.\nYou and creatures you control have protection from the chosen card type.", [], GameObject::HAND);
        $bear = $this->creature(0);
        $this->game->cast(0, $emissary);
        $this->settle();
        $choice = $this->game->choiceAwaiting();
        $this->game->chooseWord($choice['seat'], $choice['id'], 'Instant');
        $this->settle();
        $this->refused(fn () => $this->aims(1, 'p:0'));
        $this->refused(fn () => $this->aims(1, "o:{$bear}"));
        $sorcery = $this->made(0, 'Sorcery', 'This spell deals 1 damage to any target.', [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $sorcery, 0, ['p:0']);
        $this->settle();
        $this->assertSame(19, $this->life(0));
    }

    public function testAColorChosenAsItEntersPlay(): void
    {
        $tiger = $this->made(0, 'Creature', 'When this creature enters, you gain protection from the color of your choice until end of turn.', [], GameObject::HAND);
        $this->game->cast(0, $tiger);
        $this->settle();
        $choice = $this->game->choiceAwaiting();
        $this->assertNotNull($choice);
        $this->game->chooseWord($choice['seat'], $choice['id'], 'R');
        $this->settle();
        $this->refused(fn () => $this->aims(1, 'p:0', more: ['colors' => ['R']]));
        $this->aims(1, 'p:0', more: ['colors' => ['B']]);
        $this->assertSame(19, $this->life(0));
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
        return [['Protection from boredom'], ['Protection from black and from boredom'], ['You have protection from the past.'], ['This creature has protection from each of the noted creature types.']];
    }
}
