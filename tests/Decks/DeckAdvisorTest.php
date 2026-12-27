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

use MTGPocket\Arena\FirstSet;
use MTGPocket\Cards\BasicLands;
use MTGPocket\Decks\CardTraits;
use MTGPocket\Decks\DeckAdvisor;
use MTGPocket\Decks\DeckWish;
use PHPUnit\Framework\TestCase;

/** Decks made of the cards a player owns: always legal, and what they asked for. */
final class DeckAdvisorTest extends TestCase
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $pool = null;

    /** @return array<string, array<string, mixed>> The set that comes with the game, by key. */
    private static function pool(): array
    {
        if (self::$pool === null) {
            self::$pool = array_column(json_decode((string) file_get_contents(FirstSet::FILE), true)['cards'], null, 'uuid');
        }

        return self::$pool;
    }

    /** @return array<string, array{count: int, card: array}> */
    private static function some(int $cards, int $seed = 1): array
    {
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937($seed));
        $keys = array_keys(self::pool());
        $owned = [];
        for ($i = 0; $i < $cards; $i++) {
            $key = $keys[$random->getInt(0, count($keys) - 1)];
            $owned[$key] ??= ['count' => 0, 'card' => self::pool()[$key]];
            $owned[$key]['count']++;
        }

        return $owned;
    }

    /** @return array{0: DeckAdvisor, 1: array<string, mixed>} */
    private static function build(array $owned, string $words): array
    {
        $advisor = new DeckAdvisor($owned);

        return [$advisor, $advisor->build(DeckWish::read($words, $advisor->names(), $advisor->types()))];
    }

    private static function key(string $name): string
    {
        return (string) array_find_key(self::pool(), static fn (array $card): bool => $card['name'] === $name);
    }

    private static function assertLegal(array $main, array $owned, string $why): void
    {
        self::assertGreaterThanOrEqual(40, array_sum($main), $why);
        $names = [];
        foreach ($main as $key => $count) {
            self::assertGreaterThan(0, $count);
            if (BasicLands::isBasic((string) $key)) {
                self::assertNotNull(BasicLands::card((string) $key));
                continue;
            }
            self::assertLessThanOrEqual($owned[$key]['count'] ?? 0, $count, "{$why}: only owned cards");
            $names[$owned[$key]['card']['name']] = ($names[$owned[$key]['card']['name']] ?? 0) + $count;
        }
        self::assertLessThanOrEqual(4, max($names), $why);
    }

    public function testEveryDeckCanBePlayed(): void
    {
        foreach (['my best deck', 'aggressive red', 'slow blue and black control', 'no green, lots of flyers', 'jund graveyard', 'dragons', 'big creatures'] as $seed => $words) {
            $owned = self::some(220, $seed);
            [, $deck] = self::build($owned, $words);
            self::assertTrue($deck['ok'], $words);
            self::assertLegal($deck['main'], $owned, $words);
            self::assertNotSame('', $deck['name']);
            // Every card can be paid for with the lands in it.
            $colors = [];
            foreach (array_keys($deck['main']) as $key) {
                array_push($colors, ...CardTraits::of(BasicLands::card((string) $key) ?? $owned[$key]['card'])->makes());
            }
            foreach (array_keys($deck['main']) as $key) {
                if (! BasicLands::isBasic((string) $key)) {
                    self::assertTrue(CardTraits::of($owned[$key]['card'])->castableWith($colors), "{$words}: {$owned[$key]['card']['name']}");
                }
            }
        }
    }

    public function testTheSameWishMakesTheSameDeck(): void
    {
        $owned = self::some(200);
        self::assertSame(self::build($owned, 'elves')[1], self::build(array_reverse($owned, true), 'elves')[1]);
    }

    public function testWishesAreMet(): void
    {
        $owned = self::some(260, 3);
        $dragon = self::key('Shivan Dragon');
        $owned[$dragon] = ['count' => 1, 'card' => self::pool()[$dragon]];
        [, $deck] = self::build($owned, 'a deck with Shivan Dragon');
        self::assertSame(1, $deck['main'][$dragon] ?? 0);

        [, $deck] = self::build($owned, 'no blue and no red');
        foreach (array_keys($deck['main']) as $key) {
            self::assertNotContains((string) $key, ['basic:Island', 'basic:Mountain']);
        }

        $flyers = static fn (array $main): int => array_sum(array_filter($main, static fn (string $key): bool => isset($owned[$key]) && CardTraits::of($owned[$key]['card'])->fits('flying'), ARRAY_FILTER_USE_KEY));
        self::assertGreaterThan($flyers(self::build($owned, 'white and blue')[1]['main']), $flyers(self::build($owned, 'white and blue flyers')[1]['main']));
    }

    public function testTooFewCardsSaysSo(): void
    {
        [, $deck] = self::build(self::some(9), 'anything');
        self::assertFalse($deck['ok']);
        self::assertSame([], $deck['main']);
        self::assertStringContainsString("don't own enough cards", $deck['lines'][0]);
        [, $deck] = self::build([], 'red');
        self::assertFalse($deck['ok']);
    }

    public function testAnOldDeckIsMadeBetterAndSaysHow(): void
    {
        $owned = self::some(260, 5);
        [$advisor, $good] = self::build($owned, 'green and white');
        // The deck with its best four cards out and lands in their place.
        $worst = $good['main'];
        foreach (array_slice(array_keys($good['main']), 0, 4) as $key) {
            unset($worst[$key]);
        }
        $worst['basic:Forest'] += 40 - array_sum($worst);
        $better = $advisor->improve($worst, DeckWish::read('make it better', $advisor->names(), $advisor->types(), true));
        self::assertLegal($better['main'], $owned, 'improved');
        self::assertNotSame([], $better['changes']);
        $moved = 0;
        foreach ($better['changes'] as $change) {
            self::assertNotSame('', $change['why']);
            $moved += $change['count'];
        }
        self::assertGreaterThanOrEqual(4, $moved);
        self::assertSame(array_sum($better['main']), 40);

        $card = array_find(array_keys($good['main']), static fn (string $key): bool => ! BasicLands::isBasic($key));
        $name = $owned[$card]['card']['name'];
        $without = $advisor->improve($good['main'], DeckWish::read("take out {$name}", $advisor->names(), $advisor->types(), true));
        self::assertArrayNotHasKey($card, $without['main']);
        self::assertContains([$name, 'you asked for it to go'], array_map(static fn (array $change): array => [$change['out'], $change['why']], $without['changes']));
    }

    public function testADeckWithSoldCardsIsMended(): void
    {
        $owned = self::some(260, 5);
        [, $deck] = self::build($owned, 'my best deck');
        $sold = array_find(array_keys($deck['main']), static fn (string $key): bool => ! BasicLands::isBasic($key));
        unset($owned[$sold]);
        $advisor = new DeckAdvisor($owned);
        $mended = $advisor->improve($deck['main'] + ['gone' => 2], new DeckWish('fix it', DeckWish::IMPROVE));
        self::assertLegal($mended['main'], $owned, 'mended');
    }

    public function testTheAiIsToldWhatIsTrueAndItsSlipsAreCut(): void
    {
        $owned = self::some(260, 5);
        [$advisor, $deck] = self::build($owned, 'green and white');
        $wish = DeckWish::read('why do I lose to flyers?', $advisor->names(), $advisor->types(), true);
        self::assertSame('facing', $wish->about);
        $said = implode(' ', $advisor->answer($deck['main'], $wish));
        self::assertStringContainsString('flying or reach', $said);
        // Every card it names is one of theirs.
        foreach (array_keys(DeckWish::ABOUT) as $about) {
            $lines = $advisor->answer($deck['main'], new DeckWish('?', DeckWish::QUESTION, themes: ['flying'], with: [$advisor->names()[0]], about: $about, word: 'trample'));
            self::assertNotSame([], $lines);
            preg_match_all('/\\*\\*(.+?)\\*\\*/', implode(' ', $lines), $named);
            self::assertSame([], array_diff($named[1], $advisor->names()), $about);
            self::assertNotSame([], $advisor->answer([], new DeckWish('?', DeckWish::QUESTION, about: $about)));
        }
        self::assertStringContainsString('17 lands', $advisor->answer($deck['main'], new DeckWish('?', DeckWish::QUESTION, about: 'lands'))[0]);
    }
}
