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

use MTGPocket\Arena\ArenaDesk;
use MTGPocket\Tests\StorageTestCase;

/** Help with decks in a player's own words, with an Ask for Help service played by the test. */
final class DeckHelpTest extends StorageTestCase
{
    private const string ANN = 'b.ann';

    private int $now;
    private string $spool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = time();
        $this->spool = $this->directory.'/help';
        mkdir($this->spool, recursive: true);
    }

    private function desk(bool $spool = true): ArenaDesk
    {
        $desk = ArenaDesk::open($this->directory.'/data', fn (): int => $this->now, helpSpool: $spool ? $this->spool : null);
        $home = $desk->handle(self::ANN, 'Ann', [])['home'];
        if ($home['starter'] === null) {
            $desk->handle(self::ANN, 'Ann', ['do' => 'starter', 'starter' => $home['starters'][0]['id']]);
        }

        return $desk;
    }

    /** @return array<string, mixed> As it goes to a screen and back. */
    private static function help(ArenaDesk $desk, array $more): array
    {
        return json_decode((string) json_encode($desk->handle(self::ANN, 'Ann', ['do' => 'deck_help'] + $more)['help']), true);
    }

    private function serviceIsUp(array $more = []): void
    {
        file_put_contents($this->spool.'/health.json', json_encode($more + ['enabled' => true, 'card_help' => 1, 'request_timeout_seconds' => 90]));
        touch($this->spool.'/health.json', $this->now);
    }

    /** @return array<string, mixed> The request in a slot. */
    private function asked(int $slot = 1): array
    {
        $request = json_decode((string) file_get_contents("{$this->spool}/{$slot}.request.json"), true);
        self::assertSame($request['id'], file_get_contents("{$this->spool}/{$slot}.ready"));

        return $request;
    }

    private function answer(array $response, int $slot = 1): void
    {
        file_put_contents("{$this->spool}/{$slot}.response.json", json_encode(['id' => $this->asked($slot)['id']] + $response));
    }

    /** @return array<string, int> */
    private static function cards(array $deck): array
    {
        return array_column($deck['cards'], 'copies', 'key');
    }

    private static function assertPlayable(ArenaDesk $desk, array $help): void
    {
        self::assertNull($help['deck']['problem']);
        $saved = $desk->handle(self::ANN, 'Ann', ['do' => 'save_deck', 'name' => 'Help '.(count($desk->handle(self::ANN, 'Ann', [])['home']['decks']) + 1), 'cards' => self::cards($help['deck'])]);
        self::assertNull($saved['deck']['problem']);
    }

    public function testWithoutTheAiADeckIsBuiltAtOnce(): void
    {
        foreach ([$this->desk(false), $this->desk()] as $desk) {
            $colors = $desk->handle(self::ANN, 'Ann', [])['home']['decks'][0]['colors'];
            $help = self::help($desk, ['words' => 'my best deck']);
            self::assertArrayNotHasKey('waiting', $help);
            self::assertSame(['build', '', []], [$help['task'], $help['deck']['id'], $help['changes']]);
            self::assertNotSame([], $colors);
            self::assertPlayable($desk, $help);
        }
        self::assertSame([], glob($this->spool.'/*'));
    }

    public function testTheAiReadsAWishAndTheGameBuildsTheDeck(): void
    {
        $desk = $this->desk();
        $this->serviceIsUp();
        $waiting = self::help($desk, ['words' => 'i want to run people over']);
        self::assertSame(2, $waiting['waiting']);
        $request = $this->asked();
        self::assertSame('i want to run people over', $request['question']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $request['account']);
        self::assertStringNotContainsString('ann', strtolower((string) json_encode($request['account'])));
        self::assertSame(['messages', 'schema', 'num_predict'], array_keys($request['card_help']));
        self::assertSame($waiting, self::help($desk, ['id' => $waiting['id']]), 'Looking changes nothing.');

        $this->answer(['status' => 'ok', 'answer' => '{"task":"build","colors":[],"style":"fast","themes":[],"cards_wanted":[],"cards_unwanted":[]}']);
        $help = self::help($desk, ['id' => $waiting['id']]);
        self::assertStringContainsString('fast', $help['lines'][0]);
        self::assertPlayable($desk, $help);
        self::assertSame([$this->spool.'/health.json'], glob($this->spool.'/*'), 'Nothing is left behind.');
    }

    public function testAQuestionIsAnsweredFromFacts(): void
    {
        $desk = $this->desk();
        $this->serviceIsUp();
        $deck = $desk->handle(self::ANN, 'Ann', ['do' => 'deck', 'deck' => $desk->handle(self::ANN, 'Ann', [])['home']['decks'][0]['id']])['deck'];
        $waiting = self::help($desk, ['words' => 'why do I lose?', 'cards' => self::cards($deck)]);
        $this->answer(['status' => 'ok', 'answer' => '{"task":"question","colors":[],"style":"balanced","themes":[],"cards_wanted":[],"cards_unwanted":[]}']);
        self::assertArrayHasKey('waiting', self::help($desk, ['id' => $waiting['id']]));

        $request = $this->asked();
        self::assertArrayNotHasKey('schema', $request['card_help']);
        self::assertStringContainsString($deck['cards'][0]['name'], $request['card_help']['messages'][0]['content']);
        // Two requests so close together can be too many for the service: it is asked once more.
        $this->answer(['status' => 'rate_limited', 'retry_seconds' => 2]);
        self::assertArrayHasKey('waiting', self::help($desk, ['id' => $waiting['id']]));
        self::assertFileDoesNotExist($this->spool.'/1.ready');
        $this->now += 2;
        self::assertArrayHasKey('waiting', self::help($desk, ['id' => $waiting['id']]));
        $this->answer(['status' => 'ok', 'answer' => "You draw too few lands. Buy **Black Lotus**.\nKeep **{$deck['cards'][0]['name']}**."]);
        $help = self::help($desk, ['id' => $waiting['id']]);
        self::assertSame(['question', ['You draw too few lands.', "Keep **{$deck['cards'][0]['name']}**."]], [$help['task'], $help['lines']]);
        self::assertArrayNotHasKey('deck', $help);
    }

    public function testAServiceThatStopsIsNotWaitedFor(): void
    {
        $desk = $this->desk();
        $this->serviceIsUp();
        $waiting = self::help($desk, ['words' => 'my best deck']);
        $this->now += 20;
        self::assertPlayable($desk, self::help($desk, ['id' => $waiting['id']]));

        $this->serviceIsUp();
        $this->answerTooLate($desk);
        $this->serviceIsUp(['card_help' => 0]); // An Ask for Help from before it knew about cards.
        self::assertArrayNotHasKey('waiting', self::help($desk, ['words' => 'my best deck']));
        $this->serviceIsUp();
        $waiting = self::help($desk, ['words' => 'what now?']);
        $this->answer(['status' => 'unavailable']);
        self::assertArrayHasKey('waiting', self::help($desk, ['id' => $waiting['id']]));
        $this->answer(['status' => 'unavailable']);
        self::assertStringContainsString("can't answer questions right now", self::help($desk, ['id' => $waiting['id']])['lines'][0]);
    }

    private function answerTooLate(ArenaDesk $desk): void
    {
        $waiting = self::help($desk, ['words' => 'my best deck']);
        $this->now += 91;
        $this->serviceIsUp();
        self::assertPlayable($desk, self::help($desk, ['id' => $waiting['id']]));
    }

    public function testANewWishReplacesTheOldOne(): void
    {
        $desk = $this->desk();
        $this->serviceIsUp();
        $old = self::help($desk, ['words' => 'red']);
        $new = self::help($desk, ['words' => 'green']);
        self::assertSame('green', $this->asked()['question']);
        self::assertFileDoesNotExist($this->spool.'/2.ready');
        self::assertArrayHasKey('waiting', self::help($desk, ['id' => $new['id']]));
        $this->expectExceptionMessage('Ask again.');
        self::help($desk, ['id' => $old['id']]);
    }

    public function testNothingSaidIsRefused(): void
    {
        $this->expectExceptionMessage('Say what kind of deck you want.');
        self::help($this->desk(), ['words' => " \n"]);
    }
}
