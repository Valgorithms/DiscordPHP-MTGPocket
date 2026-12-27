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

namespace MTGPocket\Tests\Arena;

use MTGPocket\Arena\ArenaBook;
use MTGPocket\Arena\ArenaDesk;
use MTGPocket\Arena\FirstSet;
use MTGPocket\Repository\CardPoolRepository;
use MTGPocket\Storage\JsonStore;
use MTGPocket\Tests\StorageTestCase;

/** What a player of the standalone game does between games. */
final class ArenaTest extends StorageTestCase
{
    private const string ANN = 'b.ann';

    private int $now = 1_800_000_000;

    private function desk(): ArenaDesk
    {
        return ArenaDesk::open($this->directory, fn (): int => $this->now);
    }

    /** @return array<string, mixed> */
    private static function ask(ArenaDesk $desk, string $do, array $more = [], string $id = self::ANN): array
    {
        // As it goes to a screen and back.
        return json_decode(json_encode($desk->handle($id, 'Ann', ['do' => $do] + $more), JSON_THROW_ON_ERROR), true);
    }

    private static function refused(callable $ask): string
    {
        try {
            $ask();
        } catch (\InvalidArgumentException $e) {
            self::assertDoesNotMatchRegularExpression('/[`*]|<t:/', $e->getMessage(), 'Said in the words of the screens.');

            return $e->getMessage();
        }
        self::fail('That should have been refused.');
    }

    public function testEveryDeckOfTheBookIsWhole(): void
    {
        $book = ArenaBook::fromFile(FirstSet::ensure(new CardPoolRepository(new JsonStore($this->directory))));
        $decks = array_map(static fn (array $starter): array => ['deck' => $starter['cards']] + $starter, $book->starters());
        $ids = [];
        foreach ($book->chapters() as $chapter) {
            foreach ($chapter['stages'] as $stage) {
                $ids[] = $stage['id'];
                $decks[$stage['id']] = $stage;
            }
        }
        self::assertCount(15, array_unique($ids));
        foreach ($decks as $id => $deck) {
            $keys = $book->deck($deck['deck']);
            self::assertSame(40, array_sum($keys), (string) $id);
            self::assertNotNull($book->card($deck['cover']), (string) $id);
            foreach ($keys as $key => $count) {
                self::assertTrue($count <= 4 || str_starts_with((string) $key, 'basic:'), "{$id}: {$key}");
            }
        }
    }

    public function testFirstDay(): void
    {
        $desk = $this->desk();
        $home = self::ask($desk, 'home')['home'];
        self::assertSame([2, 0, null, 5], [$home['packs'], $home['freePackIn'], $home['starter'], count($home['starters'])]);
        self::assertSame([], $desk->seat(self::ANN), 'Without a deck there is a ready-made one.');

        $home = self::ask($desk, 'starter', ['starter' => 'skies'])['home'];
        self::assertSame(['skies', []], [$home['starter'], $home['starters']]);
        self::assertSame(['Clear Skies', 40, ['W', 'U'], true, null], [$home['decks'][0]['name'], $home['decks'][0]['size'], $home['decks'][0]['colors'], $home['decks'][0]['active'], $home['decks'][0]['problem']]);
        self::assertSame(23, $home['cards'], 'Lands are free and not collected.');
        self::assertCount(40, $desk->seat(self::ANN)['cards']);
        self::refused(fn () => self::ask($desk, 'starter', ['starter' => 'raid']));

        $answer = self::ask($desk, 'open_pack', ['with' => 'free']);
        self::assertNotEmpty($answer['pack']['cards']);
        self::assertNotNull($answer['pack']['cards'][0]['scryfallId']);
        self::assertContains('Open a pack', array_column($answer['pack']['done'], 'label'));
        self::assertGreaterThanOrEqual(50, $answer['home']['points']);
        self::assertGreaterThan(0, $answer['home']['freePackIn']);
        self::assertStringContainsString('today', self::refused(fn () => self::ask($desk, 'open_pack', ['with' => 'free'])));
        self::ask($desk, 'open_pack', ['with' => 'won']);
        self::assertSame(0, self::ask($desk, 'open_pack', ['with' => 'won'])['home']['packs']);
        self::refused(fn () => self::ask($desk, 'open_pack', ['with' => 'won']));

        // A server that was just started knows all of it.
        self::assertSame($desk->handle(self::ANN, 'Ann', [])['home'], $this->desk()->handle(self::ANN, 'Ann', [])['home']);
    }

    public function testCollectionAndDecks(): void
    {
        $desk = $this->desk();
        self::ask($desk, 'starter', ['starter' => 'raid']);
        $mine = self::ask($desk, 'cards')['cards'];
        self::assertSame([$mine['found'], 1], [$mine['have'], $mine['pages']]);
        $all = self::ask($desk, 'cards', ['all' => true, 'page' => 1])['cards'];
        self::assertSame([271, 1, ArenaDesk::PAGE, $mine['have']], [$all['found'], $all['page'], count($all['cards']), $all['have']]);
        self::assertSame([28, 10], [($few = self::ask($desk, 'cards', ['all' => true, 'size' => 10])['cards'])['pages'], count($few['cards'])]);
        self::assertSame('Burst Lightning', self::ask($desk, 'cards', ['name' => 'burst'])['cards']['cards'][0]['name']);

        $made = self::ask($desk, 'auto_deck')['deck'];
        self::assertSame(['', null, 40], [$made['id'], $made['problem'], array_sum(array_column($made['cards'], 'copies'))]);
        $cards = array_column($made['cards'], 'copies', 'key');
        $saved = self::ask($desk, 'save_deck', ['name' => 'Mine', 'cards' => $cards]);
        self::assertSame('Mine', $saved['deck']['name']);
        self::assertCount(2, $saved['home']['decks']);
        $id = $saved['deck']['id'];

        // Too small a deck is kept, but not played.
        $few = self::ask($desk, 'save_deck', ['deck' => $id, 'name' => 'Mine', 'cards' => ['basic:Mountain' => 10]]);
        self::assertNotNull($few['deck']['problem']);
        try {
            self::ask($desk, 'use_deck', ['deck' => $id]);
            self::refused(fn () => $desk->seat(self::ANN));
        } catch (\InvalidArgumentException) {
            self::assertSame('Goblin Raid', $desk->seat(self::ANN)['deckName']);
        }
        $serra = array_values(array_filter(self::ask($desk, 'cards', ['all' => true, 'name' => 'Serra Angel'])['cards']['cards'], static fn (array $card): bool => $card['count'] === 0))[0];
        $spare = self::ask($desk, 'open_pack', ['with' => 'free', 'color' => 'G'])['pack']['cards'][0];
        $sold = self::ask($desk, 'sell', ['card' => $spare['key'], 'show' => ['name' => $spare['name']]]);
        self::assertSame([1, 0], [$sold['sold']['cards'], $sold['cards']['found']], 'The page of cards is as it is after the sale.');
        self::assertStringContainsString('You own 0 Serra Angel', self::refused(fn () => self::ask($desk, 'save_deck', ['name' => 'Not mine', 'cards' => [$serra['key'] => 1]])));
        self::refused(fn () => self::ask($desk, 'save_deck', ['name' => 'Huge', 'cards' => ['basic:Mountain' => 1000]]));
        self::refused(fn () => self::ask($desk, 'buy', ['card' => $serra['key'], 'count' => 99]));
        self::refused(fn () => self::ask($desk, 'open_pack', ['with' => 'points']));
        self::assertCount(1, self::ask($desk, 'delete_deck', ['deck' => $id])['home']['decks']);
        self::refused(fn () => self::ask($desk, 'deck', ['deck' => $id]));
        self::refused(fn () => self::ask($desk, 'fly'));
    }

    public function testBattlesOpenOneByOneAndPayTheirPrizeOnce(): void
    {
        $desk = $this->desk();
        self::ask($desk, 'starter', ['starter' => 'wilds']);
        self::assertSame(['The Goblin Gang', 10], [$desk->opponent(self::ANN, 'goblins')['name'], $desk->opponent(self::ANN, 'goblins')['life']]);
        self::refused(fn () => $desk->opponent(self::ANN, 'shepherd'));

        self::assertSame([0, 0, false], array_values(array_slice($desk->finished(self::ANN, false, 9, 'goblins'), 0, 3)));
        self::refused(fn () => $desk->opponent(self::ANN, 'shepherd'));
        $won = $desk->finished(self::ANN, true, 9, 'goblins');
        self::assertSame([100, 1, true], [$won['points'], $won['packs'], $won['first']]);
        self::assertSame('The Shepherd', $desk->opponent(self::ANN, 'shepherd')['name']);
        self::assertSame([15, 0, false], array_values(array_slice($desk->finished(self::ANN, true, 9, 'goblins'), 0, 3)));

        $home = self::ask($desk, 'home')['home'];
        self::assertSame([2, 1, 3], [$home['wins'], $home['losses'], $home['packs']]);
        self::assertSame([[true, true], [false, true], [false, false]], array_map(static fn (array $stage): array => [$stage['cleared'], $stage['open']], array_slice($home['chapters'][0]['stages'], 0, 3)));

        self::assertSame(0, $desk->finished(self::ANN, true, 1, null)['points'], 'A game that was given up at once pays nothing.');
        $paid = 0;
        for ($game = 0; $game < 20; $game++) {
            $paid += $desk->finished(self::ANN, false, 9, null)['points'] > 0 ? 1 : 0;
        }
        self::assertSame(9, $paid, 'Ten a day, and one was the battle above.');
        $this->now += 86_400;
        self::assertSame(50, $desk->finished(self::ANN, true, 9, null)['points']);
    }

    public function testRecordsGoTogetherWhenAccountsAreLinked(): void
    {
        $desk = $this->desk();
        $discord = '123456789012345678';
        self::ask($desk, 'starter', ['starter' => 'skies']);
        $desk->finished(self::ANN, true, 9, 'goblins');
        self::ask($desk, 'starter', ['starter' => 'blood'], $discord);
        $before = [self::ask($desk, 'home')['home'], self::ask($desk, 'home', [], $discord)['home']];

        $desk->merge(self::ANN, $discord);
        $desk->merge(self::ANN, $discord);
        $home = self::ask($desk, 'home', [], $discord)['home'];
        self::assertSame($before[0]['points'] + $before[1]['points'], $home['points']);
        self::assertSame($before[0]['cards'] + $before[1]['cards'], $home['cards']);
        self::assertSame([1, 'blood'], [$home['wins'], $home['starter']]);
        self::assertCount(2, $home['decks']);
        self::assertTrue($home['chapters'][0]['stages'][0]['cleared']);
    }
}
