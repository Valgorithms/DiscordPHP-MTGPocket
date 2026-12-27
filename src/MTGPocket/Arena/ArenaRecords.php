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

use MTGPocket\Storage\JsonStore;

/** Arena records, one JSON file each: `arena/{playerId}.json`. */
final class ArenaRecords
{
    public const string COLLECTION = 'arena';

    public function __construct(private readonly JsonStore $store)
    {
    }

    public function find(string $id): ?ArenaRecord
    {
        $data = $this->store->get(self::COLLECTION, $id);

        return $data === null ? null : ArenaRecord::fromArray($data);
    }

    /**
     * Changes a record under a lock; one that is not there yet starts empty.
     *
     * @param callable(ArenaRecord): void $change
     */
    public function modify(string $id, callable $change): ArenaRecord
    {
        return ArenaRecord::fromArray($this->store->update(self::COLLECTION, $id, function (?array $data) use ($id, $change): array {
            $record = $data === null ? new ArenaRecord($id) : ArenaRecord::fromArray($data);
            $change($record);

            return $record->jsonSerialize();
        }));
    }
}
