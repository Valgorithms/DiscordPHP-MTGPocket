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

namespace MTGPocket\Tests\Decks;

use MTGPocket\Decks\DeckWish;
use PHPUnit\Framework\TestCase;

/** What a player's own words ask of a deck. */
final class DeckWishTest extends TestCase
{
    private const array NAMES = ['Krenko, Mob Boss', 'Llanowar Elves', 'Stab', 'Serra Angel', 'Shivan Dragon', 'Banishing Light'];
    private const array TYPES = ['Goblin', 'Elf', 'Dragon', 'Zombie', 'Mouse', 'Angel'];

    private static function read(string $words, bool $begun = false, ?array $answer = null): DeckWish
    {
        return DeckWish::read($words, self::NAMES, self::TYPES, $begun, $answer);
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>, 2?: bool}> */
    public static function wishes(): iterable
    {
        yield 'color and speed' => ['Build me an aggressive red deck', ['task' => 'build', 'colors' => ['R'], 'style' => 'fast', 'themes' => []]];
        yield 'two colors and one not' => ['white and black with flying, no blue please', ['colors' => ['W', 'B'], 'barred' => ['U'], 'themes' => ['flying']]];
        yield 'neither' => ['anything without red or green', ['colors' => [], 'barred' => ['R', 'G']]];
        yield 'a pair by its name' => ['golgari graveyard deck', ['colors' => ['B', 'G'], 'themes' => ['graveyard']]];
        yield 'types, one or many' => ['zombies and elves!', ['themes' => ['Elf', 'Zombie']]];
        yield 'mice' => ['a deck of mice', ['themes' => ['Mouse']]];
        yield 'not a type' => ['no goblins', ['themes' => []]];
        yield 'a card is no type' => ['build around Shivan Dragon', ['with' => ['Shivan Dragon'], 'themes' => []]];
        yield 'half a name' => ['a deck with krenko, not Serra Angel', ['with' => ['Krenko, Mob Boss'], 'without' => ['Serra Angel']]];
        yield 'an everyday word' => ['stab them quickly', ['with' => [], 'style' => 'fast']];
        yield 'nothing to go by' => ['my best deck', ['task' => 'build', 'colors' => [], 'style' => null]];
        yield 'better' => ['make it faster', ['task' => 'improve', 'style' => 'fast'], true];
        yield 'better, without a deck' => ['make it faster', ['task' => 'build', 'style' => 'fast']];
        yield 'more of something' => ['more flyers please', ['task' => 'improve', 'themes' => ['flying']], true];
        yield 'a question without its mark' => ['why do i always run out of cards', ['task' => 'question'], true];
        yield 'a wish that starts like a question' => ['can you make me a deck of elves?', ['task' => 'build', 'themes' => ['Elf']]];
        yield 'take one out' => ['take out Banishing Light', ['task' => 'improve', 'without' => ['Banishing Light']], true];
        yield 'not too slow' => ['is my deck too slow?', ['task' => 'question', 'style' => null], true];
        yield 'a new one while one is open' => ['build me a green deck', ['task' => 'build', 'colors' => ['G']], true];
    }

    /**
     * @dataProvider wishes
     *
     * @param array<string, mixed> $expected
     */
    public function testWordsAlone(string $words, array $expected, bool $begun = false): void
    {
        $wish = self::read($words, $begun);
        foreach ($expected as $key => $value) {
            self::assertSame($value, $wish->{$key}, "{$words}: {$key}");
        }
    }

    public function testTheAiFillsInWhatTheWordsLeaveOpen(): void
    {
        $answer = ['task' => 'build', 'colors' => ['red'], 'style' => 'fast', 'themes' => ['tokens', 'Goblin'], 'cards_wanted' => [], 'cards_unwanted' => []];
        $wish = self::read('i want to run people over', false, $answer);
        self::assertSame([['R'], 'fast', ['tokens', 'Goblin']], [$wish->colors, $wish->style, $wish->themes]);
    }

    public function testTheAiCannotOverruleTheWords(): void
    {
        $answer = ['task' => 'question', 'colors' => ['blue', 'red'], 'style' => 'slow', 'themes' => ['Angel'], 'cards_wanted' => [], 'cards_unwanted' => []];
        $wish = self::read('build me an aggressive goblin deck, not blue', false, $answer);
        self::assertSame(['build', [], ['U'], 'fast', ['Goblin']], [$wish->task, $wish->colors, $wish->barred, $wish->style, $wish->themes]);
    }

    public function testNothingTheAiMakesUpGetsThrough(): void
    {
        $answer = ['task' => 'delete', 'colors' => ['purple', 7, ['red']], 'style' => 'silly', 'themes' => ['Sliver', null], 'cards_wanted' => ['Black Lotus', 'Serra Angel', 'goblins'], 'cards_unwanted' => 'all'];
        $wish = self::read('surprise me', false, $answer);
        self::assertSame(['build', [], null, [], [], [], []], [$wish->task, $wish->colors, $wish->style, $wish->themes, $wish->with, $wish->without, $wish->missing]);
    }

    public function testMisspeltAndUnownedCards(): void
    {
        $answer = ['task' => 'build', 'cards_wanted' => ['serra angle', 'Black Lotus'], 'cards_unwanted' => ['lanowar elves']];
        $wish = self::read('use serra angle and Black Lotus but not lanowar elves', false, $answer);
        self::assertSame([['Serra Angel'], ['Llanowar Elves'], ['Black Lotus']], [$wish->with, $wish->without, $wish->missing]);
    }

    public function testWordsAreCutToWhatAskForHelpTakes(): void
    {
        $long = DeckWish::clean("a\u{202E}\n\tdeck ".str_repeat('é', 400));
        self::assertLessThanOrEqual(DeckWish::MAX_BYTES, strlen($long));
        self::assertTrue(mb_check_encoding($long, 'UTF-8'));
        self::assertStringStartsWith('a deck é', $long);
        self::assertSame('', DeckWish::clean(" \n "));
    }

    public function testTheFormOffersOnlyWhatThePlayerHas(): void
    {
        $form = DeckWish::form('goblins', self::TYPES, true);
        $themes = $form['schema']['properties']['themes']['items']['enum'];
        self::assertContains('Goblin', $themes);
        self::assertContains('flying', $themes);
        self::assertNotContains('Sliver', $themes);
        self::assertSame(['role' => 'user', 'content' => 'goblins'], $form['messages'][array_key_last($form['messages'])]);
        self::assertStringContainsString('looking at a deck of theirs', $form['messages'][0]['content']);
    }

    public function testAWordOfTheGameIsExplainedOnlyWhenThatIsAsked(): void
    {
        foreach (['what does deathtouch do' => 'deathtouch', 'explain what trample means' => 'trample', 'scry?' => 'scry', "what's a token" => 'token', 'what does first strike mean?' => 'first strike',
            'what is my best card with flying' => null, 'more trample' => null, 'what beats flying' => null] as $words => $word) {
            self::assertSame($word, self::read($words, true)->word, $words);
        }
    }

    public function testAWishThatTheAiTakesForAQuestionIsStillAWish(): void
    {
        self::assertSame('build', self::read('wizards casting spells', false, ['task' => 'question', 'about' => 'other'])->task);
        $wish = self::read('warum verliere ich immer?', true, ['task' => 'question', 'about' => 'deck']);
        self::assertSame(['question', 'deck'], [$wish->task, $wish->about]);
        self::assertSame('build', self::read("I'm new, what should I play?", false, ['task' => 'question', 'about' => 'what to play'])->task);
    }
}
