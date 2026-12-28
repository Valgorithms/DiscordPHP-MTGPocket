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

namespace MTGPocket\Tests\Server;

use MTGPocket\Arena\ArenaDesk;
use MTGPocket\Cards\BasicLands;
use MTGPocket\Game\GameException;
use MTGPocket\Server\ArenaPlayers;
use MTGPocket\Server\MatchRoomManager;
use MTGPocket\Server\SessionMint;
use MTGPocket\Server\VerifierClient;
use MTGPocket\Storage\SqliteStore;
use MTGPocket\Tests\StorageTestCase;

/** Games played with a player's own deck, and what they pay. */
final class ArenaRewardsTest extends StorageTestCase
{
    private const string BOB = '123456789012345678';

    private SqliteStore $store;
    private ArenaDesk $desk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new SqliteStore($this->directory.DIRECTORY_SEPARATOR.'play.sqlite');
        $this->desk = ArenaDesk::open($this->directory, static fn (): int => 1_800_000_000);
    }

    /** A server that was just started. */
    private function rooms(string $seed = ''): MatchRoomManager
    {
        $count = 0;
        $random = static function () use (&$count, $seed): string {
            return md5($seed.$count++);
        };

        return new MatchRoomManager($this->store, new SessionMint($this->store), null, null, $random, new ArenaPlayers($this->desk, $this->store));
    }

    /** @return iterable<string, array{string, string}> */
    public static function battles(): iterable
    {
        $battles = [];
        foreach ((require __DIR__.'/../../config/arena.php')['chapters'] as $chapter) {
            array_push($battles, ...array_column($chapter['stages'], 'id'));
        }
        foreach ($battles as $at => $battle) {
            yield $battle => [$battle, ['skies', 'blood', 'raid', 'wilds', 'storm'][$at % 5], implode(',', array_slice($battles, 0, $at))];
        }
    }

    /** @dataProvider battles */
    public function testSoloBattleCanBePlayedToItsEnd(string $battle, string $starter, string $before): void
    {
        $this->desk->handle('b.ann', 'Ann', ['do' => 'starter', 'starter' => $starter]);
        foreach (array_filter(explode(',', $before)) as $won) {
            $this->desk->finished('b.ann', true, 9, $won);
        }
        $cleared = $this->desk->handle('b.ann', 'Ann', [])['home'];
        $rooms = $this->rooms($battle);
        $id = $rooms->createMatch(['battle' => $battle, 'seats' => [['id' => 'ann', 'name' => 'Ann']]])['matchId'];
        $view = $rooms->view($id, 'ann');
        self::assertSame($battle, $view['battle']['id']);
        self::assertSame($view['battle']['name'], $view['players'][1]['name']);
        self::assertNull($view['result']);

        $player = new ScreenPlayer(crc32($battle));
        $tips = [];
        for ($moves = 0; $view['stage'] !== 'over'; $moves++) {
            self::assertLessThan(3000, $moves);
            if ($moves % 37 === 36) {
                $rooms = $this->rooms();
                // A move that was only begun is asked again.
                $view = $rooms->view($id, 'ann');
            }
            $tips[] = $view['prompt']['tip'] ?? null;
            try {
                $view = $rooms->handleCommand($id, 'ann', json_decode(json_encode($player->move($view)), true))['view'];
            } catch (GameException) {
                $view = $rooms->view($id, 'ann');
            }
        }
        self::assertNotEmpty(array_filter($tips));
        self::assertDoesNotMatchRegularExpression('/[*`✅]|the bot\b|opponentt/u', implode(' ', array_filter($tips)));
        $won = $view['winner'] === 0;
        self::assertSame($won, $view['result']['first']);
        $home = $this->desk->handle('b.ann', 'Ann', [])['home'];
        self::assertSame([$cleared['wins'] + (int) $won, $cleared['losses'] + (int) ! $won], [$home['wins'], $home['losses']]);

        // Looking again, also after a restart, pays nothing more.
        self::assertEquals($view['result'], $this->rooms()->view($id, 'ann')['result']);
        self::assertSame($home, $this->desk->handle('b.ann', 'Ann', [])['home']);
    }

    public function testTableIsPlayedWithOwnDecksAndPaysBoth(): void
    {
        $this->desk->handle('b.ann', 'Ann', ['do' => 'starter', 'starter' => 'skies']);
        $this->desk->handle(self::BOB, 'Bob', ['do' => 'starter', 'starter' => 'raid']);
        $rooms = $this->rooms('table');
        $id = $rooms->createMatch(['seats' => [['id' => 'ann', 'name' => 'Ann'], ['id' => 'd:'.self::BOB, 'name' => 'Bob']]])['matchId'];
        foreach (['ann' => ['Plains', 'Island'], 'd:'.self::BOB => ['Swamp', 'Mountain']] as $player => $lands) {
            $hand = array_merge(...array_filter(array_column($rooms->view($id, $player)['players'], 'hand')));
            self::assertEmpty(array_diff(array_column(array_filter($hand, static fn (array $card): bool => str_starts_with($card['typeLine'], 'Basic Land')), 'name'), $lands));
        }
        $rooms->handleCommand($id, 'ann', ['type' => 'concede', 'expectedSeq' => $rooms->view($id, 'ann')['seq']]);
        self::assertSame(0, $rooms->view($id, 'd:'.self::BOB)['result']['points'], 'Given up at once.');
        self::assertSame([1, 0], [$this->desk->handle('b.ann', 'Ann', [])['home']['losses'], $this->desk->handle('b.ann', 'Ann', [])['home']['wins']]);
        self::assertSame(1, $this->desk->handle(self::BOB, 'Bob', [])['home']['wins']);
    }

    public function testEveryoneAtTheTableSeesWhatEachPlayerChose(): void
    {
        $bob = 'd:'.self::BOB;
        $this->desk->handle('b.ann', 'Ann', ['do' => 'starter', 'starter' => 'skies']);
        foreach (['goblins', 'shepherd', 'graves', 'tower', 'ranger'] as $battle) {
            $this->desk->finished('b.ann', true, 9, $battle);
        }
        $this->desk->handle('b.ann', 'Ann', ['do' => 'use_back', 'back' => 'newyork']);
        $this->desk->handle('b.ann', 'Ann', ['do' => 'use_lands', 'lands' => 'country']);
        ['back' => $back, 'pictures' => $pictures] = $this->desk->looks('b.ann');
        $classic = $this->desk->looks(self::BOB)['back'];
        self::assertNotSame($classic, $back);

        // A request can't give anyone a back, and a deck of its own gets the lands of its player too.
        $rooms = $this->rooms('looks');
        $lands = array_fill(0, 40, BasicLands::card('basic:Island'));
        $id = $rooms->createMatch(['seats' => [['id' => 'ann', 'name' => 'Ann', 'cards' => $lands], ['id' => $bob, 'name' => 'Bob', 'cards' => $lands, 'back' => 'god']]])['matchId'];
        foreach ([$rooms, $this->rooms()] as $server) {
            foreach (['ann', $bob, null] as $viewer) {
                self::assertSame([$back, $classic], array_column($server->view($id, $viewer)['players'], 'back'));
            }
        }
        foreach (['ann' => $pictures['Island'], $bob => BasicLands::PICTURES['Island']] as $player => $picture) {
            $hand = array_merge(...array_filter(array_column($rooms->view($id, (string) $player)['players'], 'hand')));
            self::assertSame([$picture], array_values(array_unique(array_column($hand, 'scryfallId'))));
        }

        $battle = $rooms->view($rooms->createMatch(['battle' => 'rival-storm', 'seats' => [['id' => 'ann', 'name' => 'Ann']]])['matchId'], 'ann');
        self::assertSame([$back, $this->desk->opponent('b.ann', 'rival-storm')['back']], array_column($battle['players'], 'back'));
        $practice = $rooms->view($rooms->createMatch(['practice' => true, 'seats' => [['id' => 'guest123', 'name' => 'Guest']]])['matchId'], 'guest123');
        self::assertSame([null, null], array_column($practice['players'], 'back'));
    }

    public function testGuestsPlayPracticeAndKeepNothing(): void
    {
        $rooms = $this->rooms('guest');
        $id = $rooms->createMatch(['practice' => true, 'seats' => [['id' => 'guest123', 'name' => 'Guest']]])['matchId'];
        $rooms->handleCommand($id, 'guest123', ['type' => 'concede', 'expectedSeq' => $rooms->view($id, 'guest123')['seq']]);
        self::assertNull($rooms->view($id, 'guest123')['result']);
        self::assertDirectoryDoesNotExist($this->directory.'/arena');
        $this->expectException(\InvalidArgumentException::class);
        $rooms->createMatch(['battle' => 'goblins', 'seats' => [['id' => 'guest123', 'name' => 'Guest']]]);
    }

    public function testLinkedKeyAndDiscordAreOnePlayer(): void
    {
        $now = 1_800_000_000;
        $asked = 0;
        $linked = [];
        $verifier = new VerifierClient(static function () use (&$asked, &$linked): array {
            $asked++;

            return ['http_status' => 200, 'json' => json_encode($linked)];
        });
        $players = new ArenaPlayers($this->desk, $this->store, $verifier, static function () use (&$now): int {
            return $now;
        });
        self::assertSame('b.ann', $players->idOf('Ann'));
        $players->handle('ann', 'Ann', ['do' => 'starter', 'starter' => 'skies']);
        $linked = [['ss13' => 'ann', 'discord' => self::BOB]];
        self::assertSame('b.ann', $players->idOf('ann'), 'Not asked again so soon.');
        self::assertSame(1, $asked);
        $now += 601;
        self::assertSame(self::BOB, $players->idOf('ann'));
        self::assertSame(self::BOB, $players->idOf('d:'.self::BOB));
        self::assertSame('skies', $players->handle('d:'.self::BOB, 'Ann', [])['home']['starter']);
        self::assertNull($players->idOf('guest42'));
        self::assertNull($players->idOf('!!'));
    }
}
