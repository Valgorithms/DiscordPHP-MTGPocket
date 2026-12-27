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

use MTGPocket\Cards\CardPool;
use MTGPocket\Repository\CardPoolRepository;

/**
 * The set that comes with the game, so that there are packs, starter decks
 * and solo battles before anyone has run `composer import-cards`. It is what
 * the importer made of the set, unchanged, and an import replaces it.
 */
final class FirstSet
{
    public const string CODE = 'FDN';
    public const string FILE = __DIR__.'/../../../resources/pools/FDN.json';

    /** Adds the set to the pools when they do not have it. */
    public static function ensure(CardPoolRepository $pools): CardPool
    {
        $pool = $pools->find(self::CODE);
        if ($pool === null) {
            $pool = CardPool::fromArray(json_decode((string) file_get_contents(self::FILE), true, flags: JSON_THROW_ON_ERROR));
            $pools->save($pool);
        }

        return $pool;
    }
}
