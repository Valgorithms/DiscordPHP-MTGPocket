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

namespace MTGPocket\Game\Layers;

/**
 * Monotonic global timestamp generator for continuous effects and objects
 * entering zones or attaching to permanents (CR 613.7).
 *
 * @since 0.9.0
 */
final class TimestampClock
{
    private int $counter;

    /**
     * @param int $initial Last issued timestamp (0 before any timestamp is issued).
     */
    public function __construct(int $initial = 0)
    {
        if ($initial < 0) {
            throw new \InvalidArgumentException('Timestamp counter cannot be negative.');
        }
        $this->counter = $initial;
    }

    /**
     * Issues the next strictly increasing timestamp.
     *
     * @return int
     */
    public function next(): int
    {
        return ++$this->counter;
    }

    /**
     * Returns the most recently issued timestamp without advancing the clock.
     *
     * @return int
     */
    public function current(): int
    {
        return $this->counter;
    }

    /**
     * Serializes the clock state for game persistence.
     *
     * @return array{counter: int}
     */
    public function toArray(): array
    {
        return ['counter' => $this->counter];
    }

    /**
     * Restores a clock from serialized game state.
     *
     * @param array<string, mixed> $data
     *
     * @return self
     */
    public static function fromArray(array $data): self
    {
        $counter = $data['counter'] ?? 0;
        if (! is_int($counter) || $counter < 0) {
            throw new \InvalidArgumentException('Invalid serialized timestamp counter.');
        }

        return new self($counter);
    }
}
