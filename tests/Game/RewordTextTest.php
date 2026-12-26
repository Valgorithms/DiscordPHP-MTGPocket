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

/** What becomes another color or says another word: Moonlace, Mind Bend, Glamerdye, Trait Doctoring. */
final class RewordTextTest extends CopyTestCase
{
    private const string MIND_BEND = 'Change the text of target permanent by replacing all instances of one color word with another or one basic land type with another.';

    private const string GLAMERDYE = 'Change the text of target spell or permanent by replacing all instances of one color word with another.';

    /** Casts it at something, and says which word becomes which. */
    private function rewords(string $text, string $target, string $from, string $to, int $seat = 0): void
    {
        $this->game->cast($seat, $this->made($seat, 'Instant', $text, [], GameObject::HAND), 0, [$target]);
        $this->resolveOne();
        foreach ([$from, $to] as $n => $word) {
            $this->restore();
            $choice = $this->game->choiceAwaiting();
            $this->assertSame(['word', ['replaced', 'replacement'][$n], $seat], [$choice['type'], $choice['why'], $choice['seat']]);
            $this->assertNotContains($n === 1 ? $from : 'Pink', $choice['options']);
            $this->game->chooseWord($seat, $choice['id'], $word);
        }
    }

    public function testAColorWordOfAPermanent(): void
    {
        $knight = $this->bear(0, 'Black Knight', "Protection from red\n{0}: CARDNAME deals 1 damage to target nonred creature.");
        $red = $this->bear(1, 'Red', '', ['colors' => ['R']]);
        $green = $this->bear(1, 'Green', '', ['colors' => ['G']]);
        $this->rejects(fn () => $this->game->activate(0, $knight, 0, ["o:{$red}"]));
        $this->rewords(self::GLAMERDYE, "o:{$knight}", 'Red', 'Green');
        $this->settle();
        $now = $this->game->objects[$knight];
        $this->assertSame('Black Knight', $now->name());
        $this->assertTrue($this->game->hasKeyword($now, 'protection from green'));
        $this->assertFalse($this->game->hasKeyword($now, 'protection from red'));
        $this->rejects(fn () => $this->game->activate(0, $knight, 0, ["o:{$green}"]));
        $this->game->activate(0, $knight, 0, ["o:{$red}"]);
        $this->settle();
        $this->assertSame(1, $this->game->objects[$red]->damage);
        // For good, and for this one only while it is there.
        $this->passUntil(Step::PrecombatMain, 3);
        $this->restore();
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$knight], 'protection from green'));
        $this->does('Return target creature to its owner\'s hand.', [$knight]);
        $this->assertStringContainsString('red', $this->game->objects[$knight]->definition()->text);
    }

    public function testABasicLandType(): void
    {
        $land = $this->lands(0, 'Forest', 1)[0];
        $walker = $this->bear(0, 'Walker', "Swampwalk\n{0}: Destroy target Swamp.");
        $this->rewords(self::MIND_BEND, "o:{$land}", 'Forest', 'Island');
        $this->settle();
        $this->assertSame(['Island'], $this->game->objects[$land]->definition()->subtypes);
        $blue = $this->made(0, 'Sorcery', 'You gain 3 life.', ['manaCost' => '{U}'], GameObject::HAND);
        $other = $this->made(0, 'Sorcery', 'You gain 3 life.', ['manaCost' => '{G}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $other));
        $this->game->cast(0, $blue);
        $this->settle();
        $this->assertSame(23, $this->life(0));

        $this->rewords(self::MIND_BEND, "o:{$walker}", 'Swamp', 'Island');
        $this->settle();
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$walker], 'islandwalk'));
        $this->game->activate(0, $walker, 0, ["o:{$land}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($land));
    }

    /** Trait Doctoring: only for the turn. */
    public function testOnlyUntilEndOfTurn(): void
    {
        $bear = $this->bear(0, 'Bear', 'Protection from white');
        $this->rewords('Change the text of target permanent by replacing all instances of one color word with another or one basic land type with another until end of turn.', "o:{$bear}", 'White', 'Blue');
        $this->settle();
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'protection from blue'));
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([true, false], [$this->game->hasKeyword($this->game->objects[$bear], 'protection from white'), $this->game->hasKeyword($this->game->objects[$bear], 'protection from blue')]);
    }

    /** Glamerdye on a spell: what resolves says the new word, and so does the permanent it becomes. */
    public function testASpell(): void
    {
        $red = $this->bear(1, 'Red', '', ['colors' => ['R']]);
        $green = $this->bear(1, 'Green', '', ['colors' => ['G']]);
        $spell = $this->made(0, 'Instant', 'Destroy all red creatures.', [], GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->rewords(self::GLAMERDYE, 's:'.$this->onTop(), 'Red', 'Green');
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($red), $this->zone($green)]);
        $this->assertStringContainsString('red', $this->game->objects[$spell]->definition()->text);

        $knight = $this->bear(0, 'Knight', 'Protection from red', ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $knight);
        $this->rewords(self::GLAMERDYE, 's:'.$this->onTop(), 'Red', 'Green');
        $this->settle();
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$knight], 'protection from green'));
    }

    /** Moonlace, for good; Eight-and-a-Half-Tails, for a turn: a spell, and what it becomes. */
    public function testAnotherColor(): void
    {
        foreach (['Target spell or permanent becomes colorless.' => [[], []], 'Target spell or permanent becomes white until end of turn.' => [['W'], ['G']]] as $text => [$now, $later]) {
            $turn = $this->game->turn;
            $here = $this->bear(0, 'Here', '', ['colors' => ['G']]);
            $held = $this->bear(0, 'Held', '', ['colors' => ['G'], 'manaCost' => '{0}'], zone: GameObject::HAND);
            $this->does($text, [$here], 0, [], 'Instant');
            $this->game->cast(0, $held);
            $this->game->cast(0, $this->made(0, 'Instant', $text, [], GameObject::HAND), 0, ['s:'.$this->onTop()]);
            $this->resolveOne();
            $this->restore();
            $this->assertSame($now, $this->game->objects[$held]->definition()->colors);
            $this->settle();
            foreach ([$here, $held] as $id) {
                $this->assertSame([GameObject::BATTLEFIELD, $now], [$this->zone($id), $this->game->objects[$id]->definition()->colors]);
            }
            $this->passUntil(Step::PrecombatMain, $turn + 2);
            foreach ([$here, $held] as $id) {
                $this->assertSame($later, $this->game->objects[$id]->definition()->colors);
            }
        }
    }

    /** The number of the spell on top of the stack. */
    private function onTop(): int
    {
        return $this->game->stack[array_key_last($this->game->stack)]['id'];
    }
}
