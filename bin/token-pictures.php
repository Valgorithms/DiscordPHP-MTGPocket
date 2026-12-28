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

/*
 * Writes resources/token-pictures.json: which printing shows each token.
 *
 *   php bin/token-pictures.php
 *
 * Asks Scryfall for one printing of every token, and for those of the set the
 * game comes with, which are used first. Needed again only for new sets. It
 * waits between requests, as Scryfall asks for.
 */

use MTGPocket\Arena\FirstSet;
use MTGPocket\Cards\TokenPictures;

require __DIR__.'/../vendor/autoload.php';

/** @return iterable<array<string, mixed>> */
$cards = static function (string $query, string $unique): iterable {
    $url = 'https://api.scryfall.com/cards/search?'.http_build_query(['q' => $query, 'unique' => $unique, 'order' => 'name']);
    while ($url !== null) {
        $answer = file_get_contents($url, false, stream_context_create(['http' => ['header' => "User-Agent: DiscordPHP-MTGPocket/1.0\r\nAccept: application/json\r\n", 'timeout' => 60]]));
        if ($answer === false) {
            throw new RuntimeException("No answer from {$url}");
        }
        $page = json_decode($answer, true, flags: JSON_THROW_ON_ERROR);
        yield from $page['data'];
        $url = $page['next_page'] ?? null;
        usleep(700_000);
    }
};

$ids = [];
foreach (['t:token set:t'.strtolower(FirstSet::CODE) => 'prints', 't:token' => 'cards'] as $query => $unique) {
    foreach ($cards($query, $unique) as $card) {
        // Two tokens on one card have no picture of their own under its number.
        if ($card['layout'] !== 'token') {
            continue;
        }
        $size = isset($card['power'], $card['toughness']) ? "{$card['power']}/{$card['toughness']}" : null;
        $ids[TokenPictures::key($card['name'], $card['colors'] ?? [], $size, $card['oracle_text'] ?? '')] ??= $card['id'];
    }
}
ksort($ids, SORT_STRING);
file_put_contents(TokenPictures::FILE, json_encode($ids, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
echo count($ids)." tokens\n";
