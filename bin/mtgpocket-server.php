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
 * Loopback HTTP + WebSocket server entrypoint for `mtgpocket-server`
 * (Civ13 ReactPHP sidecar, default `127.0.0.1:45304`).
 *
 * Usage:
 *   php bin/mtgpocket-server.php --host 127.0.0.1 --port 45304 \
 *       --db var/data/mtgpocket.sqlite --token-file config/sidecar-mtgpocket-token.txt \
 *       [--verifier-url http://127.0.0.1:8080/verified/] [--data var/data] [--help-spool <folder>] \
 *       [--asset-cache var/cache/cards] [--asset-ram-mb 64] [--asset-cache-mb 512] [--asset-warm 1]
 *
 * `--data` (or MTGPOCKET_DATA) is where players' cards, points and decks and
 * the card pools are kept: the Discord bot's own directory, so both share them.
 * `--help-spool` (or MTGPOCKET_HELP_SPOOL) is where Civ13's Ask for Help answers about decks.
 */

use MTGPocket\Arena\ArenaDesk;
use MTGPocket\Server\ArenaPlayers;
use MTGPocket\Server\ArenaServer;
use MTGPocket\Server\CardAssetCache;
use MTGPocket\Server\LoopbackAuth;
use MTGPocket\Server\MatchRoomManager;
use MTGPocket\Server\SessionMint;
use MTGPocket\Server\VerifierClient;
use MTGPocket\Storage\SqliteStore;
use React\EventLoop\Loop;

$loader = require __DIR__.'/../vendor/autoload.php';
$loader->addPsr4('MTGPocket\\', dirname(__DIR__).'/src/MTGPocket/', true);
require __DIR__.'/../src/env.php';

$baseDir = dirname(__DIR__);
ini_set('memory_limit', '-1'); // every imported set is kept in memory, as in bot.php
loadEnv($baseDir.'/.env', false);

$opts = getopt('', ['host:', 'port:', 'db:', 'token-file:', 'verifier-url:', 'data:', 'help-spool:', 'asset-cache:', 'asset-ram-mb:', 'asset-cache-mb:', 'asset-warm:']);
$helpSpool = is_string($opts['help-spool'] ?? null) ? $opts['help-spool'] : (getenv('MTGPOCKET_HELP_SPOOL') ?: null);
$dataPath = is_string($opts['data'] ?? null) ? $opts['data'] : (getenv('MTGPOCKET_DATA') ?: $baseDir.'/var/data');
$host = is_string($opts['host'] ?? null) ? $opts['host'] : (getenv('MTGPOCKET_SERVER_HOST') ?: ArenaServer::DEFAULT_HOST);
$port = is_string($opts['port'] ?? null) ? (int) $opts['port'] : (int) (getenv('MTGPOCKET_SERVER_PORT') ?: ArenaServer::DEFAULT_PORT);
$dbPath = is_string($opts['db'] ?? null) ? $opts['db'] : (getenv('MTGPOCKET_SQLITE_DB') ?: $baseDir.'/var/data/mtgpocket.sqlite');
$tokenFile = is_string($opts['token-file'] ?? null) ? $opts['token-file'] : (getenv('MTGPOCKET_SIDECAR_TOKEN_FILE') ?: '');
$verifierUrl = is_string($opts['verifier-url'] ?? null) ? $opts['verifier-url'] : (getenv('VERIFIER_URL') ?: '');
$assetCacheDir = is_string($opts['asset-cache'] ?? null) ? $opts['asset-cache'] : (getenv('MTGPOCKET_ASSET_CACHE') ?: $baseDir.'/var/cache/cards');
$assetRamMb = is_string($opts['asset-ram-mb'] ?? null) ? (int) $opts['asset-ram-mb'] : (int) (getenv('MTGPOCKET_ASSET_RAM_MB') ?: 64);
$assetCacheMb = is_string($opts['asset-cache-mb'] ?? null) ? (int) $opts['asset-cache-mb'] : (int) (getenv('MTGPOCKET_ASSET_CACHE_MB') ?: 512);
$assetWarm = is_string($opts['asset-warm'] ?? null) ? $opts['asset-warm'] !== '0' : (getenv('MTGPOCKET_ASSET_WARM') !== '0');

if ($tokenFile === '') {
    fwrite(STDERR, "Missing --token-file (or MTGPOCKET_SIDECAR_TOKEN_FILE).\n");
    exit(2);
}

$auth = LoopbackAuth::fromTokenFile($tokenFile);
$store = new SqliteStore($dbPath);
$verifier = $verifierUrl !== '' ? VerifierClient::fromHttpUrl($verifierUrl) : null;
$sessions = new SessionMint($store, $verifier);
$desk = ArenaDesk::open($dataPath, helpSpool: $helpSpool);
$desk->warm();
$players = new ArenaPlayers($desk, $store, $verifier);
$loop = Loop::get();
$assets = new CardAssetCache(
    cacheDir: $assetCacheDir,
    loop: $loop,
    maxRamBytes: max(1, $assetRamMb) * 1024 * 1024,
    maxDiskBytes: max(16, $assetCacheMb) * 1024 * 1024,
);
if ($assetWarm) {
    $queued = $assets->enqueueWarm(CardAssetCache::defaultWarmSpecs($baseDir.'/config/looks.php'));
    if ($queued > 0) {
        fwrite(STDOUT, "[mtgpocket-server] queued {$queued} default card assets for background pre-warming ({$assetCacheDir})\n");
    }
}

$rooms = new MatchRoomManager($store, $sessions, players: $players, assets: $assets);
$server = new ArenaServer($rooms, $auth, $sessions, $host, $port, $loop, players: $players, assets: $assets);
$address = $server->listen();
fwrite(STDOUT, "[mtgpocket-server] listening on {$address} (db={$dbPath}, assets={$assetCacheDir})\n");

$shutdown = static function () use ($server, $loop): void {
    fwrite(STDOUT, "[mtgpocket-server] shutting down...\n");
    $server->close();
    $loop->stop();
};

if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, $shutdown);
    pcntl_signal(SIGTERM, $shutdown);
}
if (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler(static function (int $event) use ($shutdown): bool {
        if ($event === PHP_WINDOWS_EVENT_CTRL_C || $event === PHP_WINDOWS_EVENT_CTRL_BREAK) {
            $shutdown();

            return true;
        }

        return false;
    });
}

$loop->run();
