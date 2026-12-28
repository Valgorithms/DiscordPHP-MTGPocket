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
use MTGPocket\Arena\ArenaRecord;
use MTGPocket\Arena\ArenaRecords;
use MTGPocket\Arena\FirstSet;
use MTGPocket\Arena\Looks;
use MTGPocket\Cards\BasicLands;
use MTGPocket\Models\Player;
use MTGPocket\Repository\CardPoolRepository;
use MTGPocket\Repository\InventoryRepository;
use MTGPocket\Repository\PlayerRepository;
use MTGPocket\Storage\JsonStore;
use MTGPocket\Tests\StorageTestCase;

/** Card backs and land pictures: unlocking, buying and choosing them. */
final class LooksTest extends StorageTestCase
{
    private const string ANN = 'b.ann';
    private const array LANDS = ['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'];

    private function desk(): ArenaDesk
    {
        return ArenaDesk::open($this->directory, static fn (): int => 1_800_000_000);
    }

    /** @return array<string, mixed> */
    private static function ask(ArenaDesk $desk, string $do, array $more = [], string $id = self::ANN): array
    {
        return json_decode(json_encode($desk->handle($id, 'Ann', ['do' => $do] + $more), JSON_THROW_ON_ERROR), true);
    }

    /** @return array<string, array<string, mixed>> By `kind:id`. */
    private static function looks(array $answer): array
    {
        $looks = [];
        foreach ($answer['looks']['looks'] as $look) {
            $looks["{$look['kind']}:{$look['id']}"] = $look;
        }

        return $looks;
    }

    private static function refused(callable $ask): string
    {
        try {
            $ask();
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        self::fail('That should have been refused.');
    }

    private function points(int $points): void
    {
        (new PlayerRepository(new JsonStore($this->directory)))->modify(self::ANN, static fn (Player $player) => $player->points = $points);
    }

    /** @return list<string> The pictures of a seat's lands. */
    private static function pictures(array $seat, string $land): array
    {
        return array_values(array_unique(array_column(array_filter($seat['cards'], static fn (array $card): bool => $card['name'] === $land), 'scryfallId')));
    }

    public function testEveryLookOfTheBookCanBeHad(): void
    {
        $book = ArenaBook::fromFile(FirstSet::ensure(new CardPoolRepository(new JsonStore($this->directory))));
        $free = [];
        $ids = [];
        foreach ($book->looks() as $key => $look) {
            if ($look['unlock'] === []) {
                $free[] = $key;
            }
            if ($look['kind'] === Looks::LANDS && $look['unlock'] !== []) {
                self::assertSame(self::LANDS, array_keys($look['pictures']), $key);
                array_push($ids, ...array_values($look['pictures']));
            }
            if (isset($look['unlock']['chapter'])) {
                self::assertContains($look['unlock']['chapter'], array_column($book->chapters(), 'name'), $key);
            } elseif ($look['unlock'] !== []) {
                self::assertContains(array_key_first($look['unlock']), ['pack', 'solo', 'table', 'wins', 'kinds', 'points'], $key);
                self::assertGreaterThan(0, $look['unlock'][array_key_first($look['unlock'])], $key);
            }
        }
        self::assertSame(['back:gems', 'lands:foundations'], $free);
        self::assertSame($ids, array_values(array_unique($ids)));
        foreach ($ids as $id) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $id);
        }
        foreach ($book->chapters() as $chapter) {
            foreach ($chapter['stages'] as $stage) {
                self::assertArrayHasKey("back:{$stage['back']}", $book->looks(), $stage['id']);
                self::assertArrayHasKey("lands:{$stage['lands']}", $book->looks(), $stage['id']);
            }
        }
    }

    public function testNewPlayerHasTheFirstOfEach(): void
    {
        $desk = $this->desk();
        $answer = self::ask($desk, 'looks');
        self::assertArrayNotHasKey('unlocked', $answer);
        self::assertSame(['gems', 0], [$answer['home']['back'], $answer['home']['newLooks']]);
        self::assertSame([['kind' => 'back', 'id' => 'goblin', 'name' => 'Goblin Grin'], ['kind' => 'lands', 'id' => 'country', 'name' => 'Quiet Country']], $answer['home']['chapters'][0]['unlocks']);
        self::assertSame(['gems', array_fill_keys(self::LANDS, 'foundations')], [$answer['looks']['back'], $answer['looks']['lands']]);
        $looks = self::looks($answer);
        self::assertSame(['back:gems', 'lands:foundations'], array_keys(array_filter($looks, static fn (array $look): bool => $look['owned'])));
        self::assertSame(self::LANDS, array_column($looks['lands:foundations']['cards'], 'name'));
        self::assertSame(BasicLands::PICTURES['Island'], $looks['lands:foundations']['cards'][1]['scryfallId']);
        self::assertSame(['Win every solo battle of First Steps.', 0, 5, 0], [$looks['back:goblin']['how'], $looks['back:goblin']['progress'], $looks['back:goblin']['goal'], $looks['back:goblin']['price']]);
        self::assertSame(['Collect 30 different white cards.', 30], [$looks['back:sunrise']['how'], $looks['back:sunrise']['goal']]);
        self::assertSame(['Costs 400 points.', 0, 400], [$looks['back:compass']['how'], $looks['back:compass']['goal'], $looks['back:compass']['price']]);

        self::assertSame('You have not unlocked Goblin Grin yet. Win every solo battle of First Steps.', self::refused(fn () => self::ask($desk, 'use_back', ['back' => 'goblin'])));
        self::assertSame('You have not unlocked Quiet Country yet. Win every solo battle of First Steps.', self::refused(fn () => self::ask($desk, 'use_lands', ['lands' => 'country'])));
        self::refused(fn () => self::ask($desk, 'use_back', ['back' => 'nothing']));
        self::refused(fn () => self::ask($desk, 'use_lands', ['lands' => 'foundations', 'land' => 'Wastes']));
    }

    public function testBattlesUnlockLooksThatAGameThenShows(): void
    {
        $desk = $this->desk();
        self::ask($desk, 'starter', ['starter' => 'skies']);
        foreach (['goblins', 'shepherd', 'graves', 'tower'] as $battle) {
            self::assertSame([], $desk->finished(self::ANN, true, 9, $battle)['unlocked']);
        }
        self::assertSame(4, self::looks(self::ask($desk, 'looks'))['back:goblin']['progress']);
        self::assertSame([
            ['kind' => 'back', 'id' => 'goblin', 'name' => 'Goblin Grin'],
            ['kind' => 'lands', 'id' => 'country', 'name' => 'Quiet Country'],
        ], $desk->finished(self::ANN, true, 9, 'ranger')['unlocked']);
        self::assertSame([], $desk->finished(self::ANN, true, 9, 'ranger')['unlocked'], 'Once.');

        self::assertSame(2, self::ask($desk, 'home')['home']['newLooks']);
        $answer = self::ask($desk, 'looks');
        self::assertSame([true, true, 0], [self::looks($answer)['back:goblin']['isNew'], self::looks($answer)['back:goblin']['owned'], $answer['home']['newLooks']]);
        self::assertFalse(self::looks(self::ask($desk, 'looks'))['back:goblin']['isNew']);

        $country = array_column(self::looks($answer)['lands:country']['cards'], 'scryfallId', 'name');
        self::assertSame('goblin', self::ask($desk, 'use_back', ['back' => 'goblin'])['looks']['back']);
        $answer = self::ask($desk, 'use_lands', ['lands' => 'country', 'land' => 'Island']);
        self::assertSame(['country', 'foundations'], [$answer['looks']['lands']['Island'], $answer['looks']['lands']['Plains']]);
        self::assertSame('goblin', $answer['home']['back']);

        $worn = $this->desk()->looks(self::ANN);
        self::assertSame(['goblin', $country['Island'], BasicLands::PICTURES['Plains']], [$worn['back'], $worn['pictures']['Island'], $worn['pictures']['Plains']], 'Also after a restart.');
        self::ask($desk, 'use_lands', ['lands' => 'country']);
        self::assertSame($country, $desk->looks(self::ANN)['pictures']);
        $deck = self::ask($desk, 'deck', ['deck' => self::ask($desk, 'home')['home']['decks'][0]['id']])['deck'];
        self::assertSame($country['Plains'], array_column($deck['cards'], 'scryfallId', 'name')['Plains'], 'The deck shows them too.');
        self::ask($desk, 'use_lands', ['lands' => 'foundations']);
        self::assertSame(BasicLands::PICTURES['Plains'], $desk->looks(self::ANN)['pictures']['Plains']);

        $rival = $desk->opponent(self::ANN, 'rival-storm');
        self::assertSame('swords', $rival['back']);
        self::assertNotContains(BasicLands::PICTURES['Island'], self::pictures($rival, 'Island'));
        self::assertCount(1, self::pictures($rival, 'Island'));
    }

    public function testWhatWasDoneBeforeCountsAndStays(): void
    {
        $store = new JsonStore($this->directory);
        // As a server older than this wrote it.
        $store->update('arena', self::ANN, static fn (?array $data): array => ['id' => self::ANN, 'starter' => null, 'packs' => 0, 'cleared' => [], 'counts' => ['pack' => 16, 'table' => 5], 'goals' => [], 'wins' => 3, 'losses' => 0, 'draws' => 0, 'movedTo' => null]);
        $pool = FirstSet::ensure(new CardPoolRepository($store));
        $white = array_column(array_filter($pool->cards(), static fn (array $card): bool => $card['colors'] === ['W']), 'uuid');
        $inventories = new InventoryRepository($store);
        $inventories->addCards(self::ANN, array_fill_keys(array_slice($white, 0, 30), 1));

        $desk = $this->desk();
        self::assertSame(['back:sunrise', 'lands:spring', 'lands:summer', 'lands:mages'], array_map(static fn (array $look): string => "{$look['kind']}:{$look['id']}", self::ask($desk, 'home')['unlocked']));
        self::assertArrayNotHasKey('unlocked', self::ask($desk, 'home'));
        self::ask($desk, 'sell', ['card' => $white[0]]);
        self::assertSame('sunrise', self::ask($desk, 'use_back', ['back' => 'sunrise'])['looks']['back'], 'Selling a card takes nothing away.');
    }

    public function testPointsBuyALookOnce(): void
    {
        $desk = $this->desk();
        self::ask($desk, 'home');
        $this->points(399);
        self::assertSame('Compass costs 400 points and you have 399.', self::refused(fn () => self::ask($desk, 'buy_look', ['look' => 'back:compass'])));
        $this->points(1000);
        self::assertSame('Goblin Grin cannot be bought. Win every solo battle of First Steps.', self::refused(fn () => self::ask($desk, 'buy_look', ['look' => 'back:goblin'])));
        self::refused(fn () => self::ask($desk, 'buy_look', ['look' => 'back:gems']));
        self::refused(fn () => self::ask($desk, 'buy_look', ['look' => 'compass']));
        $answer = self::ask($desk, 'buy_look', ['look' => 'back:compass']);
        self::assertSame([600, true], [$answer['home']['points'], self::looks($answer)['back:compass']['owned']]);
        self::assertSame('You have Compass already.', self::refused(fn () => self::ask($desk, 'buy_look', ['look' => 'back:compass'])));
        self::assertSame(600, self::ask($desk, 'home')['home']['points']);
        self::ask($desk, 'buy_look', ['look' => 'lands:worlds']);
        self::assertSame('worlds', self::ask($desk, 'use_lands', ['lands' => 'worlds'])['looks']['lands']['Swamp']);
    }

    public function testLooksGoAlongWhenAccountsAreLinked(): void
    {
        $desk = $this->desk();
        $discord = '123456789012345678';
        self::ask($desk, 'home');
        $this->points(1000);
        self::ask($desk, 'buy_look', ['look' => 'back:compass']);
        self::ask($desk, 'buy_look', ['look' => 'lands:worlds']);
        self::ask($desk, 'use_back', ['back' => 'compass']);
        self::ask($desk, 'use_lands', ['lands' => 'worlds', 'land' => 'Swamp']);
        self::ask($desk, 'home', [], $discord);
        self::ask($desk, 'use_lands', ['lands' => 'foundations', 'land' => 'Forest'], $discord);

        $desk->merge(self::ANN, $discord);
        $answer = self::ask($desk, 'looks', [], $discord);
        self::assertSame(['compass', 'worlds', 'foundations'], [$answer['looks']['back'], $answer['looks']['lands']['Swamp'], $answer['looks']['lands']['Forest']]);
        self::assertTrue(self::looks($answer)['lands:worlds']['owned']);
    }

    public function testALookThatIsGoneFallsBackToTheFirst(): void
    {
        (new ArenaRecords(new JsonStore($this->directory)))->modify(self::ANN, static function (ArenaRecord $record): void {
            $record->looks = ['back:gone', 'lands:gone'];
            $record->back = 'gone';
            $record->lands = ['Island' => 'gone'];
        });
        self::assertSame(['gems', BasicLands::PICTURES['Island']], [$this->desk()->looks(self::ANN)['back'], $this->desk()->looks(self::ANN)['pictures']['Island']]);
    }
}
