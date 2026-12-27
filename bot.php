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

use Discord\Parts\User\Activity;
use Discord\WebSockets\Intents;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use MTG\MTG;
use MTG\Modules\About;
use MTG\Modules\Cards;
use MTG\Modules\Help;
use MTGPocket\Modules\Collection;
use MTGPocket\Modules\Drafts;
use MTGPocket\Modules\Exports;
use MTGPocket\Modules\Matches;
use MTGPocket\Modules\Menu;
use MTGPocket\Modules\Packs;
use MTGPocket\Modules\PlayerDecks;
use MTGPocket\Modules\Quests;
use MTGPocket\Modules\Shop;
use MTGPocket\Modules\Trades;
use MTGPocket\Drafts\DraftRules;
use MTGPocket\Economy\MatchRewards;
use MTGPocket\Economy\PriceList;
use MTGPocket\Modes\GameModes;
use MTGPocket\Pocket;
use MTGPocket\Quests\QuestBook;
use MTGPocket\Storage\CollectionBackup;
use MTGPocket\Storage\JsonStore;

use function React\Promise\set_rejection_handler;

require __DIR__.'/vendor/autoload.php';
require __DIR__.'/src/env.php';

set_time_limit(0);
ini_set('memory_limit', '-1');

loadEnv(__DIR__.'/.env');

try {
    $level = Level::fromName(getenv('LOG_LEVEL') ?: 'info');
} catch (\UnhandledMatchError) {
    $level = Level::Info;
}
$handler = new StreamHandler('php://stdout', $level);
$handler->setFormatter(new LineFormatter(null, null, true, true, true));
$logger = new Logger('MTGPOCKET', [$handler]);
set_rejection_handler(fn (\Throwable $e) => $logger->warning("Unhandled promise rejection: {$e->getMessage()} [{$e->getFile()}:{$e->getLine()}]"));

// Players, collections, decks and card pools, as JSON files; shop prices
// from config/economy.php (or MTGPOCKET_ECONOMY) and game modes from
// config/modes.php (or MTGPOCKET_MODES), quests from config/quests.php (or
// MTGPOCKET_QUESTS), drafts from config/drafts.php (or MTGPOCKET_DRAFTS).
$dataDirectory = getenv('MTGPOCKET_DATA') ?: __DIR__.'/var/data';
$backupDir = getenv('MTGPOCKET_BACKUP_DIR') ?: '';
$rigmeshStateDir = getenv('RIGMESH_STATE_DIR') ?: '';
$backupShare = getenv('RIGMESH_BACKUP_SHARE') ?: CollectionBackup::DEFAULT_SHARE;
$backups = $backupDir !== ''
    ? new CollectionBackup(
        new JsonStore($dataDirectory),
        $backupDir,
        $rigmeshStateDir !== '' ? $rigmeshStateDir : null,
        defaultShare: $backupShare,
    )
    : null;

$pocket = new Pocket(
    $dataDirectory,
    prices: PriceList::fromFile(getenv('MTGPOCKET_ECONOMY') ?: PriceList::DEFAULT_FILE),
    modes: GameModes::fromFile(getenv('MTGPOCKET_MODES') ?: GameModes::DEFAULT_FILE),
    rewards: MatchRewards::fromFile(getenv('MTGPOCKET_ECONOMY') ?: PriceList::DEFAULT_FILE),
    questBook: QuestBook::fromFile(getenv('MTGPOCKET_QUESTS') ?: QuestBook::DEFAULT_FILE),
    draftRules: DraftRules::fromFile(getenv('MTGPOCKET_DRAFTS') ?: DraftRules::DEFAULT_FILE),
    backups: $backups,
);

$mtg = new MTG([
    'logger' => $logger,
    'token' => getenv('TOKEN'),
    'intents' => Intents::getDefaultIntents(),
    'disableVoiceClient' => true,
    'mtgjson' => [
        'database' => getenv('MTGJSON_DATABASE') ?: __DIR__.'/var/mtgjson/AllPrintings.sqlite',
        'prices' => in_array($prices = getenv('MTG_PRICES'), [false, ''], true) || filter_var($prices, FILTER_VALIDATE_BOOLEAN),
    ],
]);

// Card lookups come from DiscordPHP-MTG; daily packs, collections, decks,
// matches, drafts, quests, the shop and trades are the game's own.
$mtg
    ->addModule(new Menu($pocket))
    ->addModule(new Packs($pocket))
    ->addModule(new Collection($pocket))
    ->addModule(new PlayerDecks($pocket))
    ->addModule(new Exports($pocket))
    ->addModule(new Matches($pocket))
    ->addModule(new Drafts($pocket))
    ->addModule(new Quests($pocket))
    ->addModule(new Shop($pocket))
    ->addModule(new Trades($pocket))
    ->addModule(new Cards())
    ->addModule(new Help())
    ->addModule(new About());

$mtg->once('init', function (MTG $mtg) use ($pocket, $backups, $logger): void {
    $pools = $pocket->pools->setCodes();
    if ($pools === []) {
        $logger->warning('No card pools imported yet; run `composer import-cards`.');
    } else {
        $logger->info(sprintf('%d card pools loaded from %s', count($pools), $pocket->store->getDirectory()));
    }
    if ($backups !== null) {
        $ipcReady = false;
        try {
            $ipcReady = $backups->discoverIpcClient() !== null;
        } catch (\Throwable $e) {
            $logger->warning('Rigmesh IPC discovery skipped: '.$e->getMessage());
        }
        $logger->info(sprintf(
            'Collection backups enabled at %s (rigmesh IPC: %s)',
            $backups->getBackupDirectory(),
            $ipcReady ? 'discovered' : 'absent',
        ));
        $interval = (int) (getenv('MTGPOCKET_BACKUP_INTERVAL_SECONDS') ?: 3600);
        if ($interval > 0) {
            $mtg->getLoop()->addPeriodicTimer($interval, static function () use ($backups, $logger): void {
                try {
                    $manifest = $backups->snapshot(CollectionBackup::PLAYER_COLLECTIONS);
                    $checkpointId = (string) ($manifest['checkpoint_id'] ?? '');
                    if ($checkpointId !== '') {
                        $backups->replicateCheckpoint($checkpointId)->then(
                            static function (array $result) use ($logger): void {
                                if (! empty($result['ok'])) {
                                    $logger->info(sprintf('Replicated backup checkpoint %s (%d files)', $result['checkpoint_id'], $result['uploaded']));
                                } elseif (empty($result['skipped'])) {
                                    $logger->warning('Backup replication failed: '.($result['error'] ?? 'unknown error'));
                                }
                            },
                            static fn (\Throwable $e) => $logger->warning('Backup replication rejected: '.$e->getMessage()),
                        );
                    }
                } catch (\Throwable $e) {
                    $logger->warning('Scheduled collection backup failed: '.$e->getMessage());
                }
            });
        }
    }
    $mtg->updatePresence(new Activity($mtg, ['name' => 'Magic: The Gathering', 'type' => Activity::TYPE_PLAYING]));
});

$mtg->run();
