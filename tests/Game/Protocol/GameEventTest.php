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
use MTGPocket\Game\Protocol\GameEvent;
use PHPUnit\Framework\TestCase;

final class GameEventTest extends TestCase
{
    private static function card(string $name, string $type, ?string $cost = null, string $text = '', ?string $power = null, ?string $toughness = null, bool $token = false): array
    {
        return array_filter([
            'uuid' => 'uuid-'.strtolower(str_replace(' ', '-', $name)),
            'name' => $name,
            'type' => $type,
            'manaCost' => $cost,
            'text' => $text,
            'power' => $power,
            'toughness' => $toughness,
            'token' => $token ?: null,
        ], static fn (mixed $v) => $v !== null);
    }

    public function testEventsAreOptInAndNotSerializedInLegacyToArray(): void
    {
        $mountain = self::card('Mountain', 'Basic Land — Mountain', null, '{T}: Add {R}.');
        $deck = array_fill(0, 40, $mountain);

        $game = Game::start('m-optin', [
            ['id' => 'p0', 'name' => 'Alice', 'cards' => $deck],
            ['id' => 'p1', 'name' => 'Bob', 'cards' => $deck],
        ], 'seed001');

        $this->assertFalse($game->eventsEnabled());
        $this->assertSame([], $game->drainEvents());

        $saved = $game->toArray();
        $this->assertArrayNotHasKey('events', $saved);
        $this->assertArrayNotHasKey('eventSeq', $saved);
    }

    public function testEmitsCoreEventsAndRedactsHiddenZoneMoves(): void
    {
        $mountain = self::card('Mountain', 'Basic Land — Mountain', null, '{T}: Add {R}.');
        $bolt = self::card('Lightning Bolt', 'Instant', '{R}', 'Lightning Bolt deals 3 damage to any target.');
        $deck = array_merge(array_fill(0, 20, $mountain), array_fill(0, 20, $bolt));

        $game = Game::start('m-events', [
            ['id' => 'p0', 'name' => 'Alice', 'cards' => $deck],
            ['id' => 'p1', 'name' => 'Bob', 'cards' => $deck],
        ], 'seed002');
        $game->keep(0);
        $game->keep(1);

        $game->enableEvents(true);
        $game->drainEvents();

        $active = $game->active;
        $opp = $game->opponent($active);

        $land = $game->addCard($active, $mountain, GameObject::HAND);
        $spell = $game->addCard($active, $bolt, GameObject::HAND);

        $game->playLand($active, $land->id);
        $game->cast($active, $spell->id, 0, ["p:{$opp}"]);
        if ($game->priority !== null) {
            $game->pass($game->priority);
        }
        if ($game->priority !== null) {
            $game->pass($game->priority);
        }

        $raw = $game->drainEvents();
        $types = array_column($raw, 'type');

        $this->assertContains(GameEvent::ZONE_MOVED, $types);
        $this->assertContains(GameEvent::STACK_PUSHED, $types);
        $this->assertContains(GameEvent::STACK_RESOLVED, $types);
        $this->assertContains(GameEvent::DAMAGE_DEALT, $types);
        $this->assertContains(GameEvent::LIFE_CHANGED, $types);
        $this->assertSame(17, $game->players[$opp]->life);

        // Verify redaction of private hidden->hidden moves.
        $synthetic = [[
            'seq' => 99,
            'turn' => 1,
            'step' => 'draw',
            'type' => GameEvent::ZONE_MOVED,
            'visibility' => GameEvent::forSeatVisibility(0),
            'data' => ['id' => 5, 'from' => 'library', 'to' => 'hand', 'cardKey' => 'secret-key', 'name' => 'Black Lotus'],
            'redactedData' => ['id' => 5, 'from' => 'library', 'to' => 'hand'],
        ]];

        $for0 = GameEvent::redactForSeat($synthetic, 0);
        $for1 = GameEvent::redactForSeat($synthetic, 1);
        $forSpec = GameEvent::redactForSeat($synthetic, null);

        $this->assertSame('secret-key', $for0[0]['data']['cardKey']);
        $this->assertArrayNotHasKey('cardKey', $for1[0]['data']);
        $this->assertSame('redacted', $for1[0]['visibility']);
        $this->assertArrayNotHasKey('cardKey', $forSpec[0]['data']);
    }

    public function testExilingTokenTriggersOneExiledAndEmitsZoneMoved(): void
    {
        $plains = self::card('Plains', 'Basic Land — Plains', null, '{T}: Add {W}.');
        $deck = array_fill(0, 40, $plains);

        $game = Game::start('m-token-exile', [
            ['id' => 'p0', 'name' => 'Alice', 'cards' => $deck],
            ['id' => 'p1', 'name' => 'Bob', 'cards' => $deck],
        ], 'seed003');
        $game->keep(0);
        $game->keep(1);
        $game->enableEvents(true);
        $game->drainEvents();

        $active = $game->active;
        $opp = $game->opponent($active);

        // Watcher that triggers on `one:exiled` (previously skipped for tokens because `$zone` became `GONE`).
        $game->addCard(
            $active,
            self::card('Exile Watcher', 'Enchantment', '{W}', 'Whenever a card is put into exile, you gain 2 life.'),
            GameObject::BATTLEFIELD,
        );
        // Creature token controlled by opponent.
        $token = $game->addCard(
            $opp,
            self::card('Soldier Token', 'Token Creature — Soldier', null, '', '1', '1', token: true),
            GameObject::BATTLEFIELD,
        );
        $land = $game->addCard($active, $plains, GameObject::HAND);
        $exiler = $game->addCard($active, self::card('Exile Ray', 'Instant', '{W}', 'Exile target creature.'), GameObject::HAND);

        $game->playLand($active, $land->id);
        $game->cast($active, $exiler->id, 0, ["o:{$token->id}:{$token->incarnation}"]);
        if ($game->priority !== null) {
            $game->pass($game->priority);
        }
        if ($game->priority !== null) {
            $game->pass($game->priority);
        }
        // Resolve the triggered ability if priority paused on it.
        while ($game->stack !== [] && $game->priority !== null) {
            $game->pass($game->priority);
        }

        // Token ceased to exist (GONE), but CR 400 arrival triggered `one:exiled` (+2 life) and emitted `zone_moved` to `exile`.
        $this->assertSame(GameObject::GONE, $token->zone);
        $this->assertSame(22, $game->players[$active]->life);

        $events = $game->drainEvents();
        $tokenExileMoves = array_values(array_filter(
            $events,
            static fn (array $e): bool => $e['type'] === GameEvent::ZONE_MOVED
                && ($e['data']['id'] ?? null) === $token->id
                && ($e['data']['to'] ?? null) === GameObject::EXILE,
        ));
        $this->assertCount(1, $tokenExileMoves);
    }
}
