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
 * Opt-in structured event buffer mixed into {@see \MTGPocket\Game\Game}.
 *
 * Events are NOT serialized in legacy {@see \MTGPocket\Game\Game::toArray()}
 * payloads, keeping all existing saved-game schemas and tests unchanged.
 *
 * @since 0.9.0
 */
trait EmitsEvents
{
    /** Monotonic sequence counter incremented on every emitted state transition. */
    public int $eventSeq = 0;

    /** Whether delta events are buffered for {@see drainEvents()}. */
    private bool $eventsEnabled = false;

    /** @var array<int, array<string, mixed>> */
    private array $events = [];

    /**
     * Enables or disables structured delta event buffering.
     */
    public function enableEvents(bool $on = true): void
    {
        $this->eventsEnabled = $on;
        if (! $on) {
            $this->events = [];
        }
    }

    /**
     * Whether structured delta event buffering is currently enabled.
     */
    public function eventsEnabled(): bool
    {
        return $this->eventsEnabled;
    }

    /**
     * Returns all buffered raw events since the last drain and clears the buffer.
     *
     * @return array<int, array<string, mixed>>
     */
    public function drainEvents(): array
    {
        $drained = $this->events;
        $this->events = [];

        return $drained;
    }

    /**
     * Returns all currently buffered raw events without clearing them.
     *
     * @return array<int, array<string, mixed>>
     */
    public function peekEvents(): array
    {
        return $this->events;
    }

    /**
     * Records a state transition event. Always bumps {@see $eventSeq} so
     * optimistic concurrency checks (`expectedSeq`) stay monotonic even when
     * event buffering is disabled.
     *
     * @param string                    $type
     * @param array<string, mixed>      $data
     * @param string                    $visibility
     * @param array<string, mixed>|null $redactedData
     */
    protected function emit(
        string $type,
        array $data,
        string $visibility = GameEvent::PUBLIC,
        ?array $redactedData = null,
    ): void {
        $this->eventSeq++;
        if (! $this->eventsEnabled) {
            return;
        }

        $event = [
            'seq' => $this->eventSeq,
            'turn' => $this->stage === self::MULLIGAN ? 0 : $this->turn,
            'step' => $this->stage === self::MULLIGAN ? 'mulligan' : $this->step->value,
            'type' => $type,
            'visibility' => $visibility,
            'data' => $data,
        ];
        if ($redactedData !== null) {
            $event['redactedData'] = $redactedData;
        }

        $this->events[] = $event;
    }

    /**
     * Records that an object changed zones; a token comes from and goes to `gone`.
     *
     * @param GameObject $object As it is in its new zone.
     * @param string     $from
     * @param string     $to
     */
    protected function emitMove(GameObject $object, string $from, string $to): void
    {
        $visibility = GameEvent::zoneMoveVisibility($from, $to, $object->owner, $object->faceDown);
        $base = [
            'id' => $object->id,
            'incarnation' => $object->incarnation,
            'from' => $from,
            'to' => $to,
            'owner' => $object->owner,
            'controller' => $object->controller,
            'faceDown' => $object->faceDown,
        ];
        $this->emit(
            GameEvent::ZONE_MOVED,
            $base + [
                'cardKey' => $object->printed()->key,
                'name' => $object->name(),
            ],
            $visibility,
            $visibility === GameEvent::PUBLIC ? null : $base,
        );
    }
}
