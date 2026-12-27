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

use MTGPocket\Cards\BasicLands;
use MTGPocket\Game\GameException;
use MTGPocket\Server\ArenaServer;
use MTGPocket\Server\LoopbackAuth;
use MTGPocket\Server\MatchRoomManager;
use MTGPocket\Server\SessionMint;
use MTGPocket\Storage\SqliteStore;
use MTGPocket\Tests\StorageTestCase;
use React\Http\Message\ServerRequest;

/** What the web gateway and the in-game table send, and what they get back. */
final class ArenaScreenTest extends StorageTestCase
{
    private const string TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef';
    private const string ALICE = '111111111111111111';
    private const string BOB = '222222222222222222';

    private MatchRoomManager $rooms;
    private ArenaServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        $store = new SqliteStore($this->directory.DIRECTORY_SEPARATOR.'screen.sqlite');
        $sessions = new SessionMint($store, null, str_repeat('k', 32));
        $this->rooms = new MatchRoomManager($store, $sessions);
        $this->server = new ArenaServer($this->rooms, new LoopbackAuth(self::TOKEN), $sessions);
    }

    /** @return array{int, array<string, mixed>} Status and body, as a gateway gets it for a signed-in player. */
    private function ask(string $user, string $method, string $path, array $body = [], array $query = [], string $name = 'Alice'): array
    {
        $response = $this->server->handleRequest((new ServerRequest($method, $path, [
            'X-Sidecar-Token' => self::TOKEN, 'X-Civ13-User' => $user, 'X-Civ13-Name' => rawurlencode($name),
        ], json_encode($body, JSON_THROW_ON_ERROR)))->withQueryParams($query));

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    public function testPracticeGameStartsWithAQuestionThatAButtonAnswers(): void
    {
        [$status, $created] = $this->ask(self::ALICE, 'POST', '/api/v1/matches/create', ['practice' => true], name: 'Älice 愛');

        self::assertSame(201, $status);
        self::assertSame('Älice 愛', $created['view']['players'][0]['name']);
        self::assertSame('Player 2222', $this->ask(self::BOB, 'POST', '/api/v1/matches/create', name: '')[1]['view']['players'][0]['name']);
        self::assertSame('mulligan', $created['view']['prompt']['kind']);
        self::assertSame(['#keep', '#mulligan'], array_column($created['view']['prompt']['buttons'], 'value'));

        [$status, $kept] = $this->ask(self::ALICE, 'POST', "/api/v1/matches/{$created['matchId']}/command", ['command' => [
            'type' => 'answer', 'promptId' => $created['view']['prompt']['id'], 'values' => ['#keep'], 'expectedSeq' => $created['view']['seq'],
        ]]);
        self::assertSame(200, $status, json_encode($kept));
        self::assertSame('playing', $kept['view']['stage']);
        self::assertGreaterThan($created['view']['seq'], $kept['view']['seq']);
        // The practice bot moved, too: the number that came back is the one that the next move has to name.
        self::assertSame($kept['view']['seq'], $this->ask(self::ALICE, 'GET', "/api/v1/matches/{$created['matchId']}/view")[1]['seq']);
    }

    public function testNobodySeesOrPlaysTheHandOfAnother(): void
    {
        $matchId = $this->twoPlayers();
        $path = "/api/v1/matches/{$matchId}";

        foreach ([['seat' => '1'], ['playerId' => 'd:'.self::BOB]] as $query) {
            $view = $this->ask(self::ALICE, 'GET', "{$path}/view", query: $query)[1];
            self::assertSame(0, $view['viewerSeat']);
            self::assertArrayNotHasKey('hand', $view['players'][1]);
        }
        $watching = $this->ask('333333333333333333', 'GET', "{$path}/view")[1];
        self::assertNull($watching['viewerSeat']);
        self::assertNull($watching['prompt']);
        self::assertArrayNotHasKey('hand', $watching['players'][0]);

        // Bob's id in the body does not make Alice Bob.
        $this->ask(self::ALICE, 'POST', "{$path}/command", ['playerId' => 'd:'.self::BOB, 'type' => 'keep']);
        self::assertSame('mulligan', $this->ask(self::BOB, 'GET', "{$path}/view")[1]['prompt']['kind']);
        self::assertSame(400, $this->ask('333333333333333333', 'POST', "{$path}/command", ['type' => 'keep'])[0]);
    }

    public function testSecondPlayerJoinsATableAndTheFirstIsTold(): void
    {
        [, $opened] = $this->ask(self::ALICE, 'POST', '/api/v1/matches/create', ['practice' => false]);
        $matchId = $opened['matchId'];
        self::assertSame('waiting', $opened['view']['stage']);
        $told = [];
        $this->rooms->subscribe($matchId, 'd:'.self::ALICE, static function (array $message) use (&$told): void {
            $told[] = $message;
        });

        [, $list] = $this->ask(self::BOB, 'GET', '/api/v1/matches');
        self::assertSame([$matchId, true, null], [$list['matches'][0]['matchId'], $list['matches'][0]['joinable'], $list['matches'][0]['yourSeat']]);
        self::assertFalse($this->ask(self::ALICE, 'GET', '/api/v1/matches')[1]['matches'][0]['joinable']);

        [$status, $joined] = $this->ask(self::BOB, 'POST', "/api/v1/matches/{$matchId}/join", name: 'Bob');
        self::assertSame([200, 1, 'mulligan'], [$status, $joined['seat'], $joined['view']['stage']]);
        self::assertSame('mulligan', end($told)['view']['prompt']['kind'], 'Alice sees the game without asking again.');
        self::assertSame(0, end($told)['view']['viewerSeat']);

        self::assertSame(400, $this->ask('333333333333333333', 'POST', "/api/v1/matches/{$matchId}/join")[0], 'The table is full.');
        self::assertSame(1, $this->ask(self::BOB, 'POST', "/api/v1/matches/{$matchId}/join")[1]['seat'], 'Who sits there gets back to the game.');
    }

    public function testConcedingAtATableThatWaitsClosesIt(): void
    {
        [, $opened] = $this->ask(self::ALICE, 'POST', '/api/v1/matches/create', ['practice' => false]);

        [$status, $closed] = $this->ask(self::ALICE, 'POST', "/api/v1/matches/{$opened['matchId']}/command", ['type' => 'concede']);

        self::assertSame([200, 'closed'], [$status, $closed['view']['stage']]);
        self::assertSame([], $this->ask(self::BOB, 'GET', '/api/v1/matches')[1]['matches']);
    }

    public function testAnswerToAnOldQuestionIsRefusedAndTheScreenIsBroughtUpToDate(): void
    {
        $matchId = $this->twoPlayers();
        $old = $this->rooms->view($matchId, 'd:'.self::ALICE);
        $this->rooms->handleCommand($matchId, 'd:'.self::ALICE, ['type' => 'answer', 'promptId' => $old['prompt']['id'], 'values' => ['#mulligan']]);

        $answer = ['type' => 'answer', 'promptId' => $old['prompt']['id'], 'values' => ['#keep'], 'expectedSeq' => $old['seq']];
        [$status, $refused] = $this->ask(self::ALICE, 'POST', "/api/v1/matches/{$matchId}/command", $answer);
        self::assertSame([409, 'CONFLICT'], [$status, $refused['code']]);

        $frames = $this->server->answerFrame($matchId, 'd:'.self::ALICE, ['type' => 'command', 'command' => $answer]);
        self::assertSame(['error', 'snapshot'], array_column($frames, 'type'));
        self::assertGreaterThan($old['seq'], $frames[1]['view']['seq']);
    }

    public function testNonsenseFromAScreenIsRefusedInWords(): void
    {
        $matchId = $this->twoPlayers();
        foreach ([[], ['type' => []], ['type' => 'pass_turn'], ['type' => 'answer', 'values' => 'x'], ['type' => 'answer', 'values' => [['a']]], ['type' => 'play'], ['type' => 'use', 'objectId' => 'a', 'index' => 0], ['type' => 'declare_attackers', 'attackerIds' => 5], ['type' => 'begin_cast', 'cardId' => 1]] as $command) {
            $frames = $this->server->answerFrame($matchId, 'd:'.self::ALICE, ['type' => 'command', 'command' => $command]);
            self::assertSame('error', $frames[0]['type'] ?? null, json_encode($command));
            self::assertMatchesRegularExpression('/ /', $frames[0]['error'], json_encode($command));
            self::assertStringNotContainsString('went wrong', $frames[0]['error'], json_encode($command));
        }
        self::assertSame([['type' => 'pong']], $this->server->answerFrame($matchId, 'd:'.self::ALICE, ['type' => 'ping']));
    }

    public function testAGameWorldGetsTheReasonOfARefusalInTheBody(): void
    {
        $matchId = $this->twoPlayers();
        $send = fn (string $path, array $headers): array => [
            ($response = $this->server->handleRequest(new ServerRequest('POST', $path, $headers, json_encode(['playerId' => 'd:'.self::ALICE, 'command' => ['type' => 'pass']]))))->getStatusCode(),
            json_decode((string) $response->getBody(), true),
        ];
        $path = "/internal/v1/matches/{$matchId}/command";
        self::assertSame(400, $send($path, ['X-Sidecar-Token' => self::TOKEN])[0]);

        [$status, $refused] = $send($path, ['X-Sidecar-Token' => self::TOKEN, 'X-Status-In-Body' => '1']);
        self::assertSame([200, false, 400], [$status, $refused['ok'], $refused['status']]);
        self::assertNotSame('', $refused['error']);
        self::assertSame(401, $send($path, ['X-Status-In-Body' => '1'])[1]['status']);

        $opened = $this->rooms->createMatch(['practice' => 0, 'rulesStrict' => 1, 'seats' => [['id' => 'carol']]]);
        self::assertTrue($opened['waiting'], 'A game world has no false, only 0.');
    }

    public function testTheSameTargetIsNotOfferedTwice(): void
    {
        [$matchId, $view] = $this->withGarruk();
        $untap = array_values(array_filter($view['legalActions']['abilities'], fn (array $ability) => str_contains($ability['label'], 'Untap')))[0];
        $asked = $this->rooms->handleCommand($matchId, 'alice', ['type' => 'use', 'objectId' => $untap['objectId'], 'index' => $untap['index']])['view']['prompt'];
        self::assertTrue($asked['cancel']);
        self::assertStringContainsString('1 of 2', $asked['text']);
        $first = $asked['options'][0]['value'];

        $again = $this->rooms->handleCommand($matchId, 'alice', ['type' => 'answer', 'promptId' => $asked['id'], 'values' => [$first]])['view']['prompt'];

        self::assertStringContainsString('2 of 2', $again['text']);
        self::assertNotContains($first, array_column($again['options'], 'value'));
        self::assertCount(count($asked['options']) - 1, $again['options']);
        self::assertSame('priority', $this->rooms->handleCommand($matchId, 'alice', ['type' => 'cancel'])['view']['prompt']['kind']);
    }

    /** @return array{string, array<string, mixed>} The game and Alice's view once she has a Garruk and priority. */
    private function withGarruk(): array
    {
        $garruk = ['uuid' => 'test:garruk', 'name' => 'Garruk Wildspeaker', 'rarity' => 'mythic', 'manaCost' => '{G}', 'type' => 'Legendary Planeswalker — Garruk',
            'text' => "+1: Untap two target lands.\n−1: Create a 3/3 green Beast creature token.", 'loyalty' => '3', 'colors' => ['G'], 'manaValue' => 1.0];
        $deck = [...array_fill(0, 24, BasicLands::card(BasicLands::key('Forest'))), ...array_fill(0, 16, $garruk)];
        $matchId = $this->rooms->createMatch(['seats' => [['id' => 'alice', 'cards' => $deck], ['id' => 'bob']]])['matchId'];
        for ($i = 0; $i < 400; $i++) {
            foreach (['alice', 'bob'] as $player) {
                $view = $this->rooms->view($matchId, $player);
                $prompt = $view['prompt'];
                $lands = count(array_filter($view['battlefield'], fn (array $card) => $card['controller'] === 0 && $card['types'] === ['Land']));
                if ($player === 'alice' && $prompt['kind'] === 'priority' && $lands > 1 && str_contains(json_encode($view['legalActions']['abilities']), 'Untap')) {
                    return [$matchId, $view];
                }
                $plays = $player === 'alice' ? $view['legalActions']['plays'] ?? [] : [];
                $command = match ($prompt['kind']) {
                    'wait' => null,
                    'mulligan' => ['type' => 'answer', 'values' => ['#keep']],
                    'priority' => $plays === [] ? ['type' => 'pass'] : ['type' => 'play', 'cardId' => $plays[0]['id'], 'how' => $plays[0]['how']],
                    'attack' => ['type' => 'declare_attackers', 'attackerIds' => []],
                    'block' => ['type' => 'declare_blockers', 'blocks' => []],
                    default => ['type' => 'answer', 'values' => array_column(array_slice($prompt['options'], 0, max(1, $prompt['min'])), 'value')],
                };
                if ($command !== null) {
                    try {
                        $this->rooms->handleCommand($matchId, $player, $command);
                    } catch (GameException $e) {
                        self::fail("{$prompt['decision']}: {$e->getMessage()}");
                    }
                }
            }
        }
        self::fail('Garruk was never played.');
    }

    private function twoPlayers(): string
    {
        [, $opened] = $this->ask(self::ALICE, 'POST', '/api/v1/matches/create', ['practice' => false]);
        $this->ask(self::BOB, 'POST', "/api/v1/matches/{$opened['matchId']}/join", name: 'Bob');

        return $opened['matchId'];
    }
}
