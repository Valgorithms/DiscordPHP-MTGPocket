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

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Server\RecentEvents;
use PHPUnit\Framework\TestCase;

/** What a screen is told to animate, and what it must not learn from it. */
final class RecentEventsTest extends TestCase
{
    private static function card(string $name, string $type, ?string $cost = null, string $text = '', ?string $power = null, ?string $toughness = null): array
    {
        return ['uuid' => "uuid-{$name}", 'name' => $name, 'type' => $type, 'manaCost' => $cost, 'text' => $text] + ($power === null ? [] : ['power' => $power, 'toughness' => $toughness]);
    }

    /** A game in the first main phase of whoever starts, with lands enough. */
    private static function game(): Game
    {
        $deck = array_fill(0, 40, self::card('Mountain', 'Basic Land — Mountain', null, '{T}: Add {R}.'));
        $game = Game::start('recent', [['id' => 'p0', 'name' => 'Alice', 'cards' => $deck], ['id' => 'p1', 'name' => 'Bob', 'cards' => $deck]], 'seed');
        $game->keep(0);
        $game->keep(1);
        for ($i = 0; $i < 4; $i++) {
            $game->addCard($game->active, $deck[0], GameObject::BATTLEFIELD);
        }
        $game->enableEvents();
        $game->drainEvents();

        return $game;
    }

    private static function passBoth(Game $game): void
    {
        $game->pass($game->priority);
        $game->pass($game->priority);
    }

    public function testTellsOfASpellItsDamageAndTheDeath(): void
    {
        $game = self::game();
        [$you, $them] = [$game->active, $game->opponent($game->active)];
        $bear = $game->addCard($them, self::card('Grizzly Bears', 'Creature — Bear', '{1}{G}', '', '2', '2'), GameObject::BATTLEFIELD);
        $bolt = $game->addCard($you, self::card('Lightning Bolt', 'Instant', '{R}', 'Lightning Bolt deals 3 damage to any target.'), GameObject::HAND);
        $game->drainEvents();

        $game->cast($you, $bolt->id, 0, ["o:{$bear->id}"]);
        self::passBoth($game);
        $told = RecentEvents::forSeat(RecentEvents::add([], $game, $game->drainEvents()), $them);

        $cast = $told[0];
        self::assertSame(['cast', $bolt->id, $you], [$cast['type'], $cast['id'], $cast['seat']]);
        self::assertStringStartsWith("o:{$bear->id}", $cast['targets'][0]);
        self::assertSame('Lightning Bolt', $cast['card']['name']);
        self::assertSame(
            [['damage', $bolt->id, "o:{$bear->id}", 3, false]],
            array_values(array_map(static fn (array $e) => [$e['type'], $e['id'], $e['target'], $e['amount'], $e['combat']], array_filter($told, static fn (array $e) => $e['type'] === 'damage'))),
        );
        $moves = array_values(array_filter($told, static fn (array $e) => $e['type'] === 'move'));
        self::assertContains(['battlefield', 'graveyard', $bear->id, $them], array_map(static fn (array $e) => [$e['from'], $e['to'], $e['id'], $e['seat']], $moves));
        self::assertSame(array_column($told, 'seq'), array_unique(array_column($told, 'seq')));
    }

    public function testATokenComesFromNowhereAndSaysWhatItIs(): void
    {
        $game = self::game();
        $you = $game->active;
        $call = $game->addCard($you, self::card('Dragon Fodder', 'Sorcery', '{1}{R}', 'Create two 1/1 red Goblin creature tokens.'), GameObject::HAND);

        $game->cast($you, $call->id, 0, []);
        self::passBoth($game);
        $told = RecentEvents::forSeat(RecentEvents::add([], $game, $game->drainEvents()), null);

        $made = array_values(array_filter($told, static fn (array $e) => $e['type'] === 'move' && $e['to'] === 'battlefield'));
        self::assertSame([['gone', true], ['gone', true]], array_map(static fn (array $e) => [$e['from'], $e['token'] ?? false], $made));
    }

    public function testALifeLostIsTold(): void
    {
        $game = self::game();
        [$you, $them] = [$game->active, $game->opponent($game->active)];
        $bolt = $game->addCard($you, self::card('Lightning Bolt', 'Instant', '{R}', 'Lightning Bolt deals 3 damage to any target.'), GameObject::HAND);

        $game->cast($you, $bolt->id, 0, ["p:{$them}"]);
        self::passBoth($game);
        $told = RecentEvents::forSeat(RecentEvents::add([], $game, $game->drainEvents()), $you);

        self::assertContains(['life', $them, -3], array_map(static fn (array $e) => [$e['type'], $e['seat'] ?? null, $e['amount'] ?? null], $told));
    }

    public function testADrawnCardIsOnlyACardToEveryoneElse(): void
    {
        $game = self::game();
        [$you, $them] = [$game->active, $game->opponent($game->active)];
        while ($game->active === $you || $game->step !== Step::PrecombatMain) {
            self::passBoth($game);
        }
        $recent = RecentEvents::add([], $game, $game->drainEvents());
        $draw = static fn (?int $seat): array => array_values(array_filter(RecentEvents::forSeat($recent, $seat), static fn (array $e) => $e['type'] === 'move' && $e['to'] === 'hand'));

        self::assertCount(1, $draw($them));
        self::assertArrayHasKey('id', $draw($them)[0]);
        foreach ([$you, null] as $other) {
            self::assertCount(1, $draw($other));
            self::assertSame(['type', 'from', 'to', 'seat'], array_values(array_diff(array_keys($draw($other)[0]), ['seq'])));
        }
    }

    public function testKeepsOnlyTheLastFewMoves(): void
    {
        $game = self::game();
        $recent = [];
        foreach (range(1, 20) as $seq) {
            $recent = RecentEvents::add($recent, $game, [['seq' => $seq, 'type' => 'life_changed', 'data' => ['seat' => 0, 'delta' => -1]]]);
        }
        self::assertSame(range(15, 20), array_column(RecentEvents::forSeat($recent, 0), 'seq'));

        // A move that no screen shows pushes nothing out.
        self::assertSame($recent, RecentEvents::add($recent, $game, [['seq' => 21, 'type' => 'step_changed', 'data' => []]]));

        $many = array_map(static fn (int $seq) => ['seq' => $seq, 'type' => 'life_changed', 'data' => ['seat' => 0, 'delta' => -1]], range(30, 129));
        self::assertCount(60, RecentEvents::forSeat(RecentEvents::add($recent, $game, $many), 0));
        self::assertSame([], RecentEvents::forSeat([], 0));
    }
}
