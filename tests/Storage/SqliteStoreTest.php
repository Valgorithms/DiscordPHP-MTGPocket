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

namespace MTGPocket\Tests\Storage;

use MTGPocket\Storage\SqliteStore;
use MTGPocket\Tests\StorageTestCase;

final class SqliteStoreTest extends StorageTestCase
{
    public function testWalModeForeignKeysAndSchemaMigration(): void
    {
        $dbPath = $this->directory.DIRECTORY_SEPARATOR.'mtgpocket.sqlite';
        $store = new SqliteStore($dbPath);

        self::assertSame('wal', $store->journalMode());
        self::assertTrue($store->foreignKeysEnabled());
        self::assertSame(SqliteStore::SCHEMA_VERSION, $store->schemaVersion());
    }

    public function testAccountsAndIdentityLinkingFailClosedOnConflict(): void
    {
        $store = new SqliteStore($this->directory.DIRECTORY_SEPARATOR.'accounts.sqlite');

        $alice = $store->resolveOrCreateAccount('discord', '111111111111111111', 'Alice', 1000);
        $same = $store->resolveOrCreateAccount('discord', '111111111111111111', 'Alice2', 1005);
        self::assertSame($alice['account_id'], $same['account_id']);
        self::assertSame('Alice2', $same['display_name']);

        $store->linkIdentity($alice['account_id'], 'byond_ckey', 'aliceckey', 1010);
        self::assertSame($alice['account_id'], $store->findAccountByIdentity('byond_ckey', 'aliceckey'));
        self::assertSame([
            'byond_ckey' => 'aliceckey',
            'discord' => '111111111111111111',
        ], $store->identitiesForAccount($alice['account_id']));

        $bob = $store->resolveOrCreateAccount('discord', '222222222222222222', 'Bob', 1020);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already bound to another account');
        $store->linkIdentity($bob['account_id'], 'byond_ckey', 'aliceckey', 1030);
    }

    public function testBeginImmediateRollbackOnError(): void
    {
        $store = new SqliteStore($this->directory.DIRECTORY_SEPARATOR.'tx.sqlite');
        $acc = $store->resolveOrCreateAccount('discord', '111111111111111111', 'Alice', 1000);

        try {
            $store->transaction(function () use ($store, $acc): void {
                $store->adjustCollectionCard($acc['account_id'], 'card-1', 2, 1001);
                throw new \RuntimeException('Simulated failure');
            });
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException) {
        }

        self::assertSame([], $store->getCollection($acc['account_id']));
    }

    public function testCollectionsDecksLaddersMatchesEventsAndFts5Catalog(): void
    {
        $store = new SqliteStore($this->directory.DIRECTORY_SEPARATOR.'full.sqlite');
        $acc = $store->resolveOrCreateAccount('discord', '111111111111111111', 'Alice', 1000);

        self::assertSame(3, $store->adjustCollectionCard($acc['account_id'], 'bolt-uuid', 3, 1001));
        self::assertSame(1, $store->adjustCollectionCard($acc['account_id'], 'bolt-uuid', -2, 1002));
        self::assertSame(['bolt-uuid' => 1], $store->getCollection($acc['account_id']));

        $store->saveDeck('d1', $acc['account_id'], 'Burn', 'modern', ['bolt-uuid' => 4], [], null, 1003);
        $decks = $store->listDecks($acc['account_id']);
        self::assertCount(1, $decks);
        self::assertSame('Burn', $decks[0]['name']);
        self::assertSame(['bolt-uuid' => 4], $decks[0]['main']);

        $store->updateLadder('modern', $acc['account_id'], 1250, 5, 1, 0, 1004);
        $standings = $store->ladderStandings('modern');
        self::assertCount(1, $standings);
        self::assertSame(1250, $standings[0]['rating']);

        $store->saveMatch('m1', 'modern', 'playing', [['id' => $acc['account_id']]], ['turn' => 1], 1, 'table-1', 1005);
        $store->appendMatchEvents('m1', [
            ['seq' => 1, 'type' => 'match_created', 'visibility' => 'public'],
            ['seq' => 2, 'type' => 'zone_move', 'visibility' => 'public'],
        ], 1006);
        $loaded = $store->loadMatch('m1');
        self::assertNotNull($loaded);
        self::assertSame('table-1', $loaded['table_id']);
        self::assertCount(2, $store->loadMatchEvents('m1'));
        self::assertCount(1, $store->loadMatchEvents('m1', 1));

        $store->upsertCatalogCard([
            'uuid' => 'bolt-uuid',
            'setCode' => 'M11',
            'name' => 'Lightning Bolt',
            'rarity' => 'common',
            'manaValue' => 1,
            'type' => 'Instant',
            'text' => 'Lightning Bolt deals 3 damage to any target.',
            'scryfallId' => '12345678-1234-1234-1234-1234567890ab',
        ]);
        $store->upsertCatalogCard([
            'uuid' => 'bears-uuid',
            'setCode' => '10E',
            'name' => 'Grizzly Bears',
            'rarity' => 'common',
            'manaValue' => 2,
            'type' => 'Creature — Bear',
            'text' => '',
        ]);

        $hits = $store->searchCatalog('lightning 3 damage');
        self::assertCount(1, $hits);
        self::assertSame('Lightning Bolt', $hits[0]['name']);
    }

    public function testVacuumIntoCreatesConsistentOnlineBackup(): void
    {
        $dbPath = $this->directory.DIRECTORY_SEPARATOR.'live.sqlite';
        $backupPath = $this->directory.DIRECTORY_SEPARATOR.'backups'.DIRECTORY_SEPARATOR.'snapshot.sqlite';
        $store = new SqliteStore($dbPath);
        $acc = $store->resolveOrCreateAccount('byond_ckey', 'valithor', 'Valithor', 2000);
        $store->adjustCollectionCard($acc['account_id'], 'lotus-uuid', 1, 2001);

        $store->vacuumInto($backupPath);
        self::assertFileExists($backupPath);

        $restored = new SqliteStore($backupPath);
        $restoredAcc = $restored->findAccountByIdentity('byond_ckey', 'valithor');
        self::assertSame($acc['account_id'], $restoredAcc);
        self::assertSame(['lotus-uuid' => 1], $restored->getCollection($acc['account_id']));
    }
}
