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

namespace MTGPocket\Server;

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Protocol\GameEvent;
use MTGPocket\Game\Protocol\GameView;

/**
 * What happened in the last few moves of a game, in few words, so that a
 * screen can show how the table came to be as it is: which spell was cast,
 * what dealt damage to what, where a card went.
 *
 * It is part of every view, so it is kept short, and a screen that asks only
 * now and then still finds what it missed. Each entry has the number its event
 * had (`seq`); a screen shows those after the view it had before.
 */
final class RecentEvents
{
    /** How many moves are kept, and how many entries at most. */
    private const int MOVES = 6;
    private const int MOST = 60;

    /** Zones whose cards everyone sees, or sees the backs of, one by one. */
    private const array OPEN_ZONES = [GameObject::BATTLEFIELD, GameObject::STACK, GameObject::GRAVEYARD, GameObject::EXILE, GameObject::COMMAND];

    /**
     * Adds what one move did.
     *
     * @param list<list<array<string, mixed>>> $recent
     * @param Game                             $game
     * @param list<array<string, mixed>>       $events As the engine told them.
     *
     * @return list<list<array<string, mixed>>>
     */
    public static function add(array $recent, Game $game, array $events): array
    {
        $entries = [];
        foreach ($events as $event) {
            $entry = self::entry($game, (string) ($event['type'] ?? ''), (array) ($event['data'] ?? []), (string) ($event['visibility'] ?? GameEvent::PUBLIC));
            if ($entry !== null) {
                $entries[] = ['seq' => (int) $event['seq']] + $entry;
            }
        }
        if ($entries === []) {
            return $recent;
        }
        $recent = [...array_slice($recent, 1 - self::MOVES), array_slice($entries, -self::MOST)];
        while (count($recent) > 1 && array_sum(array_map('count', $recent)) > self::MOST) {
            array_shift($recent);
        }

        return $recent;
    }

    /**
     * What a player may know of it. A card that goes from one hidden place to
     * another is only a card to everyone but its owner.
     *
     * @param list<list<array<string, mixed>>> $recent
     * @param int|null                         $seat   Null for someone who watches.
     *
     * @return list<array<string, mixed>>
     */
    public static function forSeat(array $recent, ?int $seat): array
    {
        $seen = [];
        foreach (array_merge(...$recent) as $entry) {
            if (isset($entry['only'])) {
                if ($entry['only'] !== $seat) {
                    unset($entry['id']);
                }
                unset($entry['only']);
            }
            $seen[] = $entry;
        }

        return $seen;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>|null Null for what a screen shows by itself, such as a new step.
     */
    private static function entry(Game $game, string $type, array $data, string $visibility): ?array
    {
        return match ($type) {
            GameEvent::ZONE_MOVED => self::move($game, $data, $visibility),
            GameEvent::STACK_PUSHED => ($data['kind'] ?? '') === 'spell'
                ? ['type' => 'cast', 'id' => (int) $data['objectId'], 'seat' => (int) $data['controller'], 'card' => self::spell($game, $data), 'targets' => self::targets((array) $data['targets'])]
                : ['type' => 'ability', 'id' => (int) $data['objectId'], 'seat' => (int) $data['controller'], 'targets' => self::targets((array) $data['targets'])],
            GameEvent::DAMAGE_DEALT => ['type' => 'damage', 'id' => (int) $data['sourceId'], 'target' => self::targets([$data['target']])[0], 'amount' => (int) $data['amount'], 'combat' => (bool) $data['combat']],
            GameEvent::LIFE_CHANGED => ['type' => 'life', 'seat' => (int) $data['seat'], 'amount' => (int) $data['delta']],
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function move(Game $game, array $data, string $visibility): array
    {
        [$from, $to] = [(string) $data['from'], (string) $data['to']];
        $entry = ['type' => 'move', 'id' => (int) $data['id'], 'from' => $from, 'to' => $to, 'seat' => (int) $data['owner']];
        if (($game->objects[$entry['id']] ?? null)?->printed()->isToken()) {
            $entry['token'] = true;
        }

        // The number of a card says where it was in its deck, so it is as secret as the card.
        return $visibility === GameEvent::PUBLIC || array_intersect([$from, $to], self::OPEN_ZONES) !== [] ? $entry : $entry + ['only' => $entry['seat']];
    }

    /**
     * Targets as `p:<seat>`, `o:<id>` or `s:<id>`, without the number of times an object has changed zones.
     *
     * @param array<array-key, mixed> $targets
     *
     * @return list<string>
     */
    private static function targets(array $targets): array
    {
        return array_values(array_map(static fn (mixed $target) => implode(':', array_slice(explode(':', (string) $target), 0, 2)), $targets));
    }

    /**
     * The card of a spell as everyone saw it; null for one cast face down.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>|null
     */
    private static function spell(Game $game, array $data): ?array
    {
        $object = $game->objects[(int) $data['objectId']] ?? null;
        if ($object === null || $object->faceDown || $data['label'] === 'Face-down spell') {
            return null;
        }

        return array_intersect_key(GameView::card($game, $object, null), array_flip(['id', 'name', 'scryfallId', 'manaCost', 'typeLine', 'types', 'text', 'power', 'toughness']));
    }
}
