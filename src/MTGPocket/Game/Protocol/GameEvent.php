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

namespace MTGPocket\Game\Protocol;

use MTGPocket\Game\GameObject;

/**
 * Structured delta events emitted by {@see \MTGPocket\Game\Game} for real-time
 * graphical clients (Civ13 BYOND WebView2, Browser SPA) and replay logs.
 *
 * Every event carries a visibility scope (`public` or `seat:{N}`) and an
 * optional `redactedData` fallback so hidden-zone transitions never leak card
 * identities to opponents or spectators.
 *
 * @since 0.9.0
 */
final class GameEvent
{
    public const string PUBLIC = 'public';

    public const string TURN_CHANGED = 'turn_changed';
    public const string STEP_CHANGED = 'step_changed';
    public const string PRIORITY_CHANGED = 'priority_changed';
    public const string ZONE_MOVED = 'zone_moved';
    public const string TAPPED_CHANGED = 'tapped_changed';
    public const string DAMAGE_DEALT = 'damage_dealt';
    public const string LIFE_CHANGED = 'life_changed';
    public const string COUNTERS_CHANGED = 'counters_changed';
    public const string STACK_PUSHED = 'stack_pushed';
    public const string STACK_RESOLVED = 'stack_resolved';
    public const string STACK_REMOVED = 'stack_removed';
    public const string TRIGGER_FLASHED = 'trigger_flashed';
    public const string COMBAT_ATTACKERS = 'combat_attackers';
    public const string COMBAT_BLOCKERS = 'combat_blockers';
    public const string ATTACHED = 'attached';
    public const string UNATTACHED = 'unattached';
    public const string TRANSFORMED = 'transformed';
    public const string CONTROL_CHANGED = 'control_changed';
    public const string PHASED = 'phased';
    public const string CHOICE_OPENED = 'choice_opened';
    public const string CHOICE_RESOLVED = 'choice_resolved';
    public const string GAME_OVER = 'game_over';

    /** Zones whose contents are hidden from other players by default. */
    private const array HIDDEN_ZONES = [
        GameObject::LIBRARY => true,
        GameObject::HAND => true,
        GameObject::OUTSIDE => true,
    ];

    /**
     * Builds a visibility tag for a specific seat.
     */
    public static function forSeatVisibility(int $seat): string
    {
        return "seat:{$seat}";
    }

    /**
     * Determines whether a zone transition should be private to the card's owner.
     */
    public static function zoneMoveVisibility(string $from, string $to, int $owner, bool $faceDown = false): string
    {
        if ($faceDown) {
            return self::forSeatVisibility($owner);
        }

        if (isset(self::HIDDEN_ZONES[$from]) && isset(self::HIDDEN_ZONES[$to])) {
            return self::forSeatVisibility($owner);
        }

        return self::PUBLIC;
    }

    /**
     * Redacts a list of raw engine events for a specific viewer seat (or `null` for spectators).
     *
     * @param array<int, array<string, mixed>> $events
     * @param int|null                         $seat
     *
     * @return array<int, array<string, mixed>>
     */
    public static function redactForSeat(array $events, ?int $seat): array
    {
        $out = [];
        foreach ($events as $event) {
            $visibility = (string) ($event['visibility'] ?? self::PUBLIC);
            $allowed = $visibility === self::PUBLIC
                || ($seat !== null && $visibility === self::forSeatVisibility($seat));

            $entry = [
                'seq' => (int) $event['seq'],
                'turn' => (int) $event['turn'],
                'step' => (string) $event['step'],
                'type' => (string) $event['type'],
                'visibility' => $allowed ? $visibility : 'redacted',
                'data' => $allowed
                    ? (array) ($event['data'] ?? [])
                    : (array) ($event['redactedData'] ?? []),
            ];

            $out[] = $entry;
        }

        return $out;
    }
}
