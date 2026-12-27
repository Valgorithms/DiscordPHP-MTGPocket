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

namespace MTGPocket\Tests\Game\Protocol;

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Protocol\GameCommandDispatcher;
use MTGPocket\Game\Protocol\GameEvent;
use PHPUnit\Framework\TestCase;

final class GameCommandDispatcherTest extends TestCase
{
    private static function card(string $name, string $type, ?string $cost = null, string $text = '', ?string $power = null, ?string $toughness = null): array
    {
        return array_filter([
            'uuid' => 'uuid-'.strtolower(str_replace(' ', '-', $name)),
            'name' => $name,
            'type' => $type,
            'manaCost' => $cost,
            'text' => $text,
            'power' => $power,
            'toughness' => $toughness,
        ], static fn (mixed $v) => $v !== null);
    }

    private static function newGame(): Game
    {
        $mountain = self::card('Mountain', 'Basic Land — Mountain', null, '{T}: Add {R}.');
        $bolt = self::card('Lightning Bolt', 'Instant', '{R}', 'Lightning Bolt deals 3 damage to any target.');
        $deck = array_merge(array_fill(0, 20, $mountain), array_fill(0, 20, $bolt));

        return Game::start('m-cmd', [
            ['id' => 'p0', 'name' => 'Alice', 'cards' => $deck],
            ['id' => 'p1', 'name' => 'Bob', 'cards' => $deck],
        ], 'seed-cmd-1');
    }

    public function testAtomicPlayLandCastAndConcedeCommands(): void
    {
        $game = self::newGame();

        $r0 = GameCommandDispatcher::dispatch($game, 0, ['type' => 'keep', 'expectedSeq' => $game->eventSeq], 'm-cmd');
        $this->assertTrue($r0['ok']);

        $r1 = GameCommandDispatcher::dispatch($game, 1, ['type' => 'keep', 'expectedSeq' => $game->eventSeq], 'm-cmd');
        $this->assertTrue($r1['ok']);
        $this->assertSame(Game::PLAYING, $game->stage);

        $active = $game->active;
        $opp = $game->opponent($active);
        $land = $game->addCard($active, self::card('Mountain', 'Basic Land — Mountain', null, '{T}: Add {R}.'), GameObject::HAND);
        $bolt = $game->addCard($active, self::card('Lightning Bolt', 'Instant', '{R}', 'Lightning Bolt deals 3 damage to any target.'), GameObject::HAND);

        $playLand = GameCommandDispatcher::dispatch($game, $active, [
            'type' => 'play_land',
            'cardId' => $land->id,
            'expectedSeq' => $game->eventSeq,
        ], 'm-cmd');
        $this->assertTrue($playLand['ok']);
        $this->assertSame(GameObject::BATTLEFIELD, $land->zone);
        $this->assertSame($game->eventSeq, $playLand['seq']);

        $cast = GameCommandDispatcher::dispatch($game, $active, [
            'type' => 'cast',
            'cardId' => $bolt->id,
            'targets' => ["p:{$opp}"],
            'expectedSeq' => $playLand['seq'],
        ], 'm-cmd');
        $this->assertTrue($cast['ok']);
        $this->assertContains(GameEvent::STACK_PUSHED, array_column($cast['events'], 'type'));

        // Resolve stack via pass commands if priority is held.
        while ($game->stack !== [] && $game->priority !== null) {
            $pass = GameCommandDispatcher::dispatch($game, $game->priority, [
                'type' => 'pass',
                'expectedSeq' => $game->eventSeq,
            ], 'm-cmd');
            $this->assertTrue($pass['ok']);
        }
        $this->assertSame(17, $game->players[$opp]->life);

        $auto = GameCommandDispatcher::dispatch($game, $active, [
            'type' => 'set_auto_pass',
            'autoPass' => false,
            'expectedSeq' => $game->eventSeq,
        ], 'm-cmd');
        $this->assertTrue($auto['ok']);
        $this->assertFalse($game->autoPass[$active]);

        $concede = GameCommandDispatcher::dispatch($game, $opp, [
            'type' => 'concede',
            'expectedSeq' => $game->eventSeq,
        ], 'm-cmd');
        $this->assertTrue($concede['ok']);
        $this->assertSame(Game::OVER, $game->stage);
        $this->assertSame($active, $game->winner);
        $this->assertContains(GameEvent::GAME_OVER, array_column($concede['events'], 'type'));
    }

    public function testRejectsStaleExpectedSeqWithConflictWithoutMutatingState(): void
    {
        $game = self::newGame();
        $game->keep(0);
        $game->keep(1);

        $active = $game->active;
        $staleSeq = $game->eventSeq - 1;
        $beforeLife = $game->players[$active]->life;

        $res = GameCommandDispatcher::dispatch($game, $active, [
            'type' => 'concede',
            'expectedSeq' => $staleSeq,
        ], 'm-cmd');

        $this->assertFalse($res['ok']);
        $this->assertSame('CONFLICT', $res['error']);
        $this->assertSame(Game::PLAYING, $game->stage);
        $this->assertSame($beforeLife, $game->players[$active]->life);
        $this->assertSame($game->eventSeq, $res['seq']);
        $this->assertSame('m-cmd', $res['view']['matchId']);
    }

    public function testRejectsIllegalActionAndUnknownCommandCleanly(): void
    {
        $game = self::newGame();
        $game->keep(0);
        $game->keep(1);

        $active = $game->active;
        $opp = $game->opponent($active);

        // Opponent does not have priority in active player's main phase.
        $illegal = GameCommandDispatcher::dispatch($game, $opp, ['type' => 'pass'], 'm-cmd');
        $this->assertFalse($illegal['ok']);
        $this->assertSame('ILLEGAL_ACTION', $illegal['error']);

        $unknown = GameCommandDispatcher::dispatch($game, $active, ['type' => 'fly_to_moon'], 'm-cmd');
        $this->assertFalse($unknown['ok']);
        $this->assertSame('INVALID_COMMAND', $unknown['error']);

        $badSeat = GameCommandDispatcher::dispatch($game, 99, ['type' => 'pass'], 'm-cmd');
        $this->assertFalse($badSeat['ok']);
        $this->assertSame('INVALID_SEAT', $badSeat['error']);
    }

    public function testChooseCommandEmitsChoiceResolvedLifecycleEvent(): void
    {
        $game = self::newGame();
        $game->keep(0);
        $game->keep(1);

        $active = $game->active;
        $source = $game->addCard($active, self::card('Solemn Simulacrum', 'Artifact Creature — Golem', '{4}', '', '2', '2'), GameObject::GRAVEYARD);
        $game->pendingChoice = [
            'type' => 'optional_death_draw',
            'id' => 1,
            'seat' => $active,
            'object' => $source->id,
            'incarnation' => $source->incarnation,
            'label' => 'Solemn Simulacrum',
            'options' => ['accept', 'decline'],
            'resume' => [
                'item' => [
                    'id' => 1,
                    'object' => $source->id,
                    'incarnation' => $source->incarnation,
                    'controller' => $active,
                    'x' => 0,
                    'targets' => [],
                    'kind' => 'ability',
                    'effects' => [],
                    'kinds' => [],
                    'label' => 'Solemn Simulacrum',
                ],
                'steps' => [],
                'self' => null,
                'followed' => [],
            ],
        ];

        $res = GameCommandDispatcher::dispatch($game, $active, [
            'type' => 'choose',
            'kind' => 'optional_death_draw',
            'choiceId' => 1,
            'value' => 'decline',
            'expectedSeq' => $game->eventSeq,
        ], 'm-cmd');

        $this->assertTrue($res['ok']);
        $this->assertNull($game->pendingChoice);
        $this->assertContains(GameEvent::CHOICE_RESOLVED, array_column($res['events'], 'type'));
    }
}
