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
 * Pre-warms the MTGPocket card art cache (shared layout with `mtgpocket-server.php`
 * and Civ13's `discord_activity/mtg.mjs`).
 *
 * Usage:
 *   php bin/warm-card-assets.php [--cache-dir var/cache/cards] [--set FDN] [--mtgjson var/mtgjson/AllPrintings.sqlite]
 */

use MTGPocket\Server\CardAssetCache;
use React\EventLoop\Loop;

$loader = require __DIR__.'/../vendor/autoload.php';
$loader->addPsr4('MTGPocket\\', dirname(__DIR__).'/src/MTGPocket/', true);
require __DIR__.'/../src/env.php';

$baseDir = dirname(__DIR__);
loadEnv($baseDir.'/.env', false);

$opts = getopt('', ['cache-dir:', 'set:', 'mtgjson:', 'concurrency:', 'limit:']);
$cacheDir = is_string($opts['cache-dir'] ?? null) ? $opts['cache-dir'] : (getenv('MTGPOCKET_ASSET_CACHE') ?: $baseDir.'/var/cache/cards');
$setCode = is_string($opts['set'] ?? null) ? trim($opts['set']) : '';
$mtgjson = is_string($opts['mtgjson'] ?? null) ? $opts['mtgjson'] : (getenv('MTGJSON_DATABASE') ?: $baseDir.'/var/mtgjson/AllPrintings.sqlite');
$concurrency = is_string($opts['concurrency'] ?? null) ? max(1, min(8, (int) $opts['concurrency'])) : 4;
$limit = is_string($opts['limit'] ?? null) ? max(1, (int) $opts['limit']) : 400;

$loop = Loop::get();
$cache = new CardAssetCache(
    cacheDir: $cacheDir,
    loop: $loop,
    maxConcurrency: $concurrency,
);

$specs = CardAssetCache::defaultWarmSpecs($baseDir.'/config/looks.php');

if ($setCode !== '') {
    $poolPath = $baseDir.'/resources/pools/'.strtoupper($setCode).'.json';
    $ids = [];
    if (is_file($poolPath)) {
        $pool = json_decode((string) file_get_contents($poolPath), true);
        if (is_array($pool)) {
            foreach ((array) ($pool['cards'] ?? $pool) as $card) {
                if (is_array($card) && is_string($card['scryfallId'] ?? null)) {
                    $ids[] = $card['scryfallId'];
                }
            }
        }
    }
    if ($ids === [] && is_file($mtgjson)) {
        $ids = CardAssetCache::scryfallIdsFromMtgDatabase($mtgjson, $setCode, $limit);
    }
    foreach (array_slice(array_unique($ids), 0, $limit) as $id) {
        $specs[] = ['size' => 'small', 'face' => 'front', 'id' => $id];
    }
}

$queued = $cache->enqueueWarm($specs);
fwrite(STDOUT, "[warm-card-assets] cacheDir={$cacheDir} totalSpecs=".count($specs)." toFetch={$queued}\n");
if ($queued === 0) {
    exit(0);
}

$timer = $loop->addPeriodicTimer(0.25, static function () use ($cache, $loop, &$timer): void {
    $stats = $cache->stats();
    if ($stats['warmQueued'] === 0 && $stats['pending'] === 0) {
        $loop->cancelTimer($timer);
        fwrite(STDOUT, sprintf(
            "[warm-card-assets] done: fetched=%d errors=%d diskEntries=%d diskBytes=%d\n",
            $stats['warmDone'],
            $stats['errors'],
            $stats['diskEntries'],
            $stats['diskBytes'],
        ));
        $loop->stop();
    }
});

$loop->run();
