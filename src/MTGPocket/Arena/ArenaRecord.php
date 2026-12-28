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

namespace MTGPocket\Arena;

/**
 * What a player has done in the standalone game, and how their cards look
 * there. Their points, cards and decks are not here: those they share with
 * the Discord bot.
 */
final class ArenaRecord implements \JsonSerializable
{
    /**
     * @param string             $id
     * @param string|null        $starter The starter deck they took.
     * @param int                $packs   Packs they can open without paying.
     * @param array<string, int> $cleared Solo battles won, by id: when first.
     * @param array<string, int> $counts  How often they did what goals count, by event.
     * @param list<string>       $goals   The goals they reached.
     * @param int                $wins
     * @param int                $losses
     * @param int                $draws
     * @param string|null        $movedTo The record this one went into, when the player linked their accounts.
     * @param list<string>          $looks Card backs and land pictures they unlocked, as {@see ArenaBook::looks()} names them.
     * @param list<string>          $fresh Those of them they have not looked at yet.
     * @param string|null           $back  The card back they chose.
     * @param array<string, string> $lands The pictures they chose for basic lands: the land's name => the id of the pictures.
     */
    public function __construct(
        public readonly string $id,
        public ?string $starter = null,
        public int $packs = 0,
        public array $cleared = [],
        public array $counts = [],
        public array $goals = [],
        public int $wins = 0,
        public int $losses = 0,
        public int $draws = 0,
        public ?string $movedTo = null,
        public array $looks = [],
        public array $fresh = [],
        public ?string $back = null,
        public array $lands = [],
    ) {
    }

    /** @param array<string, mixed> $data As stored. */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['id'],
            isset($data['starter']) ? (string) $data['starter'] : null,
            (int) ($data['packs'] ?? 0),
            array_map(intval(...), (array) ($data['cleared'] ?? [])),
            array_map(intval(...), (array) ($data['counts'] ?? [])),
            array_values(array_map(strval(...), (array) ($data['goals'] ?? []))),
            (int) ($data['wins'] ?? 0),
            (int) ($data['losses'] ?? 0),
            (int) ($data['draws'] ?? 0),
            isset($data['movedTo']) ? (string) $data['movedTo'] : null,
            array_values(array_map(strval(...), (array) ($data['looks'] ?? []))),
            array_values(array_map(strval(...), (array) ($data['fresh'] ?? []))),
            isset($data['back']) ? (string) $data['back'] : null,
            array_map(strval(...), (array) ($data['lands'] ?? [])),
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
