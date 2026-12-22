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

use MTGPocket\Game\ObjectText;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MTGPocket\Game\ObjectText
 */
final class ObjectTextTest extends TestCase
{
    /** @dataProvider descriptions */
    public function testReadsADescription(string $words, string $selector, string $rest = ''): void
    {
        $read = ObjectText::read($words);
        $this->assertNotNull($read);
        $this->assertSame([$selector, $rest], [$read['selector'], $read['rest']]);
    }

    public static function descriptions(): array
    {
        return [
            ['nonartifact, nonblack creature', 'not:color:B&creature&not:artifact'],
            ['artifact or enchantment', 'artifact|enchantment'],
            ['artifact, creature, or land', 'artifact|creature|land'],
            ['white or blue creature', 'creature&color:W|color:U'],
            ['attacking or blocking creature', 'creature&attacking|blocking'],
            ['artifacts and enchantments', 'artifact|enchantment'],
            ['artifact creature', 'artifact&creature'],
            ['Elf or Goblin you control', 'sub:Elf|changeling|sub:Goblin', ' you control'],
            ['Elves', 'sub:Elf|changeling'],
            ['Zombies', 'sub:Zombie|changeling'],
            ['Allies', 'sub:Ally|changeling'],
            ['Plains', 'sub:Plains'],
            ['Equipment', 'sub:Equipment'],
            ['non-Human creature', 'not:sub:Human|changeling&creature'],
            ['basic Swamp, Forest, or Island card', 'sub:Swamp|sub:Forest|sub:Island&basic'],
            ['creature with power 4 or greater', 'creature&pow_ge_4'],
            ['creature with power or toughness 1 or less', 'creature&pow_le_1|tou_le_1'],
            ['nonland permanent with mana value 3 or less', 'not:land&mv_le_3'],
            ['creature an opponent controls with flying', 'creature&kw:flying', ' an opponent controls'],
            ['creature without flying', 'creature&not:kw:flying'],
            ['creature with a +1/+1 counter on it', 'creature&counter:+1/+1'],
            ['creatures with no counters on them', 'creature&not:counter:any'],
            // Every one of them has a mana value, but only creatures fly.
            ['artifacts, creatures, and lands with mana value 3 or less', 'artifact|creature|land&mv_le_3'],
            ['artifact or creature with flying', 'artifact|creature&artifact|kw:flying'],
            // What follows a noun says something else about it.
            ['creatures blocking enchanted creature', 'creature&one_is_#host,foes,blocking,now', ''],
            // It stops before a word it does not know, which keeps the line unread.
            ['creature with the greatest power', 'creature', ' with the greatest power'],
        ];
    }

    /** @dataProvider notDescriptions */
    public function testDoesNotGuess(string $words): void
    {
        $this->assertNull(ObjectText::read($words));
    }

    public static function notDescriptions(): array
    {
        return [
            // Whether both are tapped is not said.
            ['tapped artifact or creature'],
            ['nonbasic'],
            ['Elves\''],
            ['Whenever a creature enters'],
            ['Metalcraft — Creatures you control get +1/+1'],
            ['wingdings'],
        ];
    }

    public function testSaysItInWordsAgain(): void
    {
        $this->assertSame('protection from artifact with mana value 3 or less', ObjectText::say('protection from {artifact&mv_le_3}'));
        $this->assertSame('sacrifice untapped creature you control', ObjectText::say('sacrifice {not:tapped&creature&you}'));
        $this->assertSame('affinity for Elf or Goblin', ObjectText::say('affinity for {sub:Elf|changeling|sub:Goblin}'));
        $this->assertSame('affinity for Plains', ObjectText::say('affinity for sub:Plains'));
        $this->assertSame('{2}{U}, {T}: draw', ObjectText::say('{2}{U}, {T}: draw'), 'Mana symbols stay.');
    }
}
