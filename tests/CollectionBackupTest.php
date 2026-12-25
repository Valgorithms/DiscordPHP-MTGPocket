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

namespace MTGPocket\Tests;

use MTGPocket\Models\Inventory;
use MTGPocket\Pocket;
use MTGPocket\Repository\InventoryRepository;
use MTGPocket\Storage\CollectionBackup;
use MTGPocket\Storage\JsonStore;
use Valgorithms\Rigmesh\Client\Backup\JsonStateBackup;
use Valgorithms\Rigmesh\Client\Discovery\IpcEndpoint;
use Valgorithms\Rigmesh\Client\Protocol\Rm01Frame;
use Valgorithms\Rigmesh\Client\RigmeshIpcClient;

/**
 * @covers \MTGPocket\Storage\CollectionBackup
 * @covers \MTGPocket\Repository\InventoryRepository
 */
final class CollectionBackupTest extends StorageTestCase
{
    private string $dataDir;
    private string $backupDir;
    private string $stateDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dataDir = $this->directory.DIRECTORY_SEPARATOR.'data';
        $this->backupDir = $this->directory.DIRECTORY_SEPARATOR.'backups';
        $this->stateDir = $this->directory.DIRECTORY_SEPARATOR.'rigmesh-state';
    }

    public function testSnapshotsVerifiesAndRestoresPlayerCollections(): void
    {
        $pocket = new Pocket($this->dataDir);
        $pocket->inventories->addCards('1001', ['uuid-bolt' => 4, 'uuid-island' => 2]);
        $pocket->inventories->addCards('1002', ['uuid-bear' => 1]);

        $backup = new CollectionBackup($pocket->store, $this->backupDir);
        $manifest = $backup->snapshot(checkpointId: 'ckpt-001', nowUnix: 1_790_000_000);

        $this->assertSame(JsonStateBackup::MANIFEST_SCHEMA, $manifest['schema']);
        $this->assertSame('ckpt-001', $manifest['checkpoint_id']);
        $this->assertSame(2, $manifest['files_count']);
        $this->assertSame(['ckpt-001'], $backup->listCheckpoints());

        $check = $backup->verify('ckpt-001');
        $this->assertTrue($check['ok']);
        $this->assertSame(2, $check['verified']);
        $this->assertNull($check['error']);

        // Mutate and delete live files, then restore from checkpoint.
        $pocket->inventories->addCards('1001', ['uuid-extra' => 9]);
        unlink($pocket->store->path('inventories', '1002'));

        $restored = $backup->restore('ckpt-001');
        $this->assertTrue($restored['ok']);
        $this->assertSame(2, $restored['restored']);
        $this->assertSame(['uuid-bolt' => 4, 'uuid-island' => 2], $pocket->inventories->get('1001')->cards->toArray());
        $this->assertSame(['uuid-bear' => 1], $pocket->inventories->get('1002')->cards->toArray());
    }

    public function testSnapshotPlayerAndSelectiveCollectionRestore(): void
    {
        $pocket = new Pocket($this->dataDir);
        $pocket->players->findOrCreate('1001', 'Jace');
        $pocket->inventories->addCards('1001', ['uuid-opt' => 2]);
        $deck = $pocket->decks->create('1001', 'Mono Blue');
        $deck->main->add('uuid-opt', 2);
        $pocket->decks->save($deck);

        $pocket->inventories->addCards('2002', ['uuid-other' => 5]);

        $backup = new CollectionBackup($pocket->store, $this->backupDir);
        $manifest = $backup->snapshotPlayer('1001', CollectionBackup::PLAYER_COLLECTIONS, 'player-1001', 1_790_000_001);

        $this->assertSame(3, $manifest['files_count']);
        $this->assertArrayHasKey('inventories.1001', $manifest['files']);
        $this->assertArrayHasKey('players.1001', $manifest['files']);
        $this->assertArrayHasKey('decks.1001', $manifest['files']);
        $this->assertArrayNotHasKey('inventories.2002', $manifest['files']);

        // Modify both player profile and inventory, then restore inventories only.
        $pocket->players->modify('1001', fn ($p) => $p->name = 'Updated Jace');
        $pocket->inventories->addCards('1001', ['uuid-extra' => 3]);

        $restored = $backup->restore('player-1001', ['inventories']);
        $this->assertSame(1, $restored['restored']);
        $this->assertSame(['uuid-opt' => 2], $pocket->inventories->get('1001')->cards->toArray());
        $this->assertSame('Updated Jace', $pocket->players->find('1001')->name);
    }

    public function testVerifyAndRestoreRefuseCorruptedBlob(): void
    {
        $pocket = new Pocket($this->dataDir);
        $pocket->inventories->addCards('1001', ['uuid-a' => 1]);

        $backup = new CollectionBackup($pocket->store, $this->backupDir);
        $backup->snapshot(checkpointId: 'ckpt-corrupt-blob');

        $blobPath = $this->backupDir.DIRECTORY_SEPARATOR.'ckpt-corrupt-blob'.DIRECTORY_SEPARATOR.'inventories.1001.blob';
        file_put_contents($blobPath, '{"tampered":true}');

        $check = $backup->verify('ckpt-corrupt-blob');
        $this->assertFalse($check['ok']);
        $this->assertStringContainsString('sha256 mismatch', (string) $check['error']);

        $pocket->inventories->addCards('1001', ['uuid-live' => 2]);

        try {
            $backup->restore('ckpt-corrupt-blob');
            $this->fail('Expected RuntimeException for tampered blob.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sha256 mismatch', $e->getMessage());
        }

        // Live file remains intact.
        $this->assertSame(['uuid-a' => 1, 'uuid-live' => 2], $pocket->inventories->get('1001')->cards->toArray());
    }

    public function testVerifyAndRestoreRefuseCorruptedManifest(): void
    {
        $pocket = new Pocket($this->dataDir);
        $pocket->inventories->addCards('1001', ['uuid-a' => 1]);

        $backup = new CollectionBackup($pocket->store, $this->backupDir);
        $backup->snapshot(checkpointId: 'ckpt-bad-manifest');

        $manifestPath = $this->backupDir.DIRECTORY_SEPARATOR.'ckpt-bad-manifest'.DIRECTORY_SEPARATOR.JsonStateBackup::MANIFEST_FILE;
        file_put_contents($manifestPath, '{not json');

        $check = $backup->verify('ckpt-bad-manifest');
        $this->assertFalse($check['ok']);
        $this->assertStringContainsString('invalid JSON in manifest.json', (string) $check['error']);

        $this->expectException(\RuntimeException::class);
        $backup->restore('ckpt-bad-manifest');
    }

    public function testSnapshotRefusesCorruptedSourceJson(): void
    {
        $store = new JsonStore($this->dataDir);
        mkdir($this->dataDir.DIRECTORY_SEPARATOR.'inventories', 0777, true);
        file_put_contents($store->path('inventories', '1001'), '{broken json');

        $backup = new CollectionBackup($store, $this->backupDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is not valid JSON');
        $backup->snapshot();
    }

    public function testRestoreRefusesRehashedNonJsonBlob(): void
    {
        $pocket = new Pocket($this->dataDir);
        $pocket->inventories->addCards('1001', ['uuid-a' => 1]);

        $backup = new CollectionBackup($pocket->store, $this->backupDir);
        $backup->snapshot(checkpointId: 'ckpt-non-json');

        $ckptDir = $this->backupDir.DIRECTORY_SEPARATOR.'ckpt-non-json';
        $blobPath = $ckptDir.DIRECTORY_SEPARATOR.'inventories.1001.blob';
        $manifestPath = $ckptDir.DIRECTORY_SEPARATOR.JsonStateBackup::MANIFEST_FILE;

        $badBytes = 'not-json-at-all';
        file_put_contents($blobPath, $badBytes);
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        $manifest['files']['inventories.1001']['bytes'] = strlen($badBytes);
        $manifest['files']['inventories.1001']['sha256'] = hash('sha256', $badBytes);
        file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is not valid JSON');
        $backup->restore('ckpt-non-json');
    }

    /**
     * @dataProvider unsafeIds
     */
    public function testRefusesTraversalAndUnsafeNames(string $badValue): void
    {
        $store = new JsonStore($this->dataDir);
        $backup = new CollectionBackup($store, $this->backupDir);

        $this->expectException(\InvalidArgumentException::class);
        $backup->verify($badValue);
    }

    /**
     * @dataProvider unsafeIds
     */
    public function testSnapshotPlayerRefusesUnsafePlayerId(string $badId): void
    {
        $store = new JsonStore($this->dataDir);
        $backup = new CollectionBackup($store, $this->backupDir);

        $this->expectException(\InvalidArgumentException::class);
        $backup->snapshotPlayer($badId);
    }

    public static function unsafeIds(): array
    {
        return [
            'parent traversal' => ['../escape'],
            'nested traversal' => ['a/../b'],
            'double dot' => ['foo..bar'],
            'dot only' => ['.'],
            'dot dot' => ['..'],
            'slash' => ['sub/dir'],
            'backslash' => ['sub\\dir'],
        ];
    }

    public function testSnapshotRefusesUnsafeCollectionName(): void
    {
        $store = new JsonStore($this->dataDir);
        $backup = new CollectionBackup($store, $this->backupDir);

        $this->expectException(\InvalidArgumentException::class);
        $backup->snapshot(['inv.dotted']);
    }

    public function testSnapshotRefusesSymlinkedSource(): void
    {
        $store = new JsonStore($this->dataDir);
        $invDir = $this->dataDir.DIRECTORY_SEPARATOR.'inventories';
        mkdir($invDir, 0777, true);
        $outside = $this->directory.DIRECTORY_SEPARATOR.'secret.json';
        file_put_contents($outside, '{"playerId":"1","cards":{}}');
        $link = $invDir.DIRECTORY_SEPARATOR.'1001.json';

        if (! @symlink($outside, $link)) {
            $this->markTestSkipped('Creating symlinks is not permitted in this environment.');
        }

        $backup = new CollectionBackup($store, $this->backupDir);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('symlink');
        $backup->snapshot();
    }

    public function testReplicationSkipsGracefullyWhenRigmeshAbsentOrInvalid(): void
    {
        $pocket = new Pocket($this->dataDir);
        $pocket->inventories->addCards('1001', ['uuid-a' => 1]);

        $backup = new CollectionBackup($pocket->store, $this->backupDir);
        $backup->snapshot(checkpointId: 'ckpt-skip');

        // No stateDir configured.
        $res = $this->awaitValue($backup->replicateCheckpoint('ckpt-skip'));
        $this->assertFalse($res['ok']);
        $this->assertTrue($res['skipped']);
        $this->assertSame(0, $res['uploaded']);

        // Missing ipc.json in stateDir.
        mkdir($this->stateDir, 0777, true);
        $withEmptyDir = new CollectionBackup($pocket->store, $this->backupDir, $this->stateDir);
        $res2 = $this->awaitValue($withEmptyDir->replicateCheckpoint('ckpt-skip'));
        $this->assertFalse($res2['ok']);
        $this->assertTrue($res2['skipped']);
        $this->assertSame('rigmesh IPC node not available', $res2['reason']);

        // Malformed ipc.json fails discovery gracefully.
        file_put_contents($this->stateDir.DIRECTORY_SEPARATOR.'ipc.json', '{invalid');
        $res3 = $this->awaitValue($withEmptyDir->replicateCheckpoint('ckpt-skip'));
        $this->assertFalse($res3['ok']);
        $this->assertTrue($res3['skipped']);
        $this->assertStringContainsString('discovery failed', (string) $res3['reason']);
    }

    public function testReplicationUploadsVerifiedCheckpointViaInjectedTransport(): void
    {
        $pocket = new Pocket($this->dataDir);
        $pocket->inventories->addCards('1001', ['uuid-bolt' => 4]);

        $backup = new CollectionBackup($pocket->store, $this->backupDir);
        $backup->snapshot(checkpointId: 'ckpt-sync', nowUnix: 1_790_000_005);

        $token = str_repeat('ab', 32);
        $endpoint = new IpcEndpoint('127.0.0.1', 4242, $token, 1234);

        /** @var list<Rm01Frame> $sent */
        $sent = [];
        $client = new RigmeshIpcClient($endpoint, transport: static function (Rm01Frame $frame) use (&$sent): Rm01Frame {
            $sent[] = $frame;

            return new Rm01Frame(['ok' => true]);
        });

        $result = $this->awaitValue($backup->replicateCheckpoint('ckpt-sync', 'mtgpocket-share', 'bot/backups', $client));

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['skipped']);
        $this->assertSame('mtgpocket-share', $result['share']);
        $this->assertSame('bot/backups/ckpt-sync', $result['remote_prefix']);
        $this->assertSame(2, $result['uploaded']);
        $this->assertGreaterThan(0, $result['bytes']);
        $this->assertNull($result['error']);

        $this->assertCount(2, $sent);
        $this->assertSame('storage-write', $sent[0]->header['op']);
        $this->assertSame($token, $sent[0]->header['token']);
        $this->assertSame('mtgpocket-share', $sent[0]->header['share']);
        $this->assertSame('bot/backups/ckpt-sync/inventories.1001.blob', $sent[0]->header['path']);
        $this->assertTrue($sent[0]->header['truncate']);

        $expectedBlob = file_get_contents($this->backupDir.DIRECTORY_SEPARATOR.'ckpt-sync'.DIRECTORY_SEPARATOR.'inventories.1001.blob');
        $this->assertSame($expectedBlob, $sent[0]->payload);

        $this->assertSame('bot/backups/ckpt-sync/manifest.json', $sent[1]->header['path']);
        $expectedManifest = file_get_contents($this->backupDir.DIRECTORY_SEPARATOR.'ckpt-sync'.DIRECTORY_SEPARATOR.JsonStateBackup::MANIFEST_FILE);
        $this->assertSame($expectedManifest, $sent[1]->payload);
    }

    public function testReplicationRedactsTokenOnTransportFailure(): void
    {
        $pocket = new Pocket($this->dataDir);
        $pocket->inventories->addCards('1001', ['uuid-a' => 1]);

        $backup = new CollectionBackup($pocket->store, $this->backupDir);
        $backup->snapshot(checkpointId: 'ckpt-fail');

        $token = str_repeat('cd', 32);
        $endpoint = new IpcEndpoint('127.0.0.1', 4242, $token, 1234);
        $client = new RigmeshIpcClient($endpoint, transport: static function () use ($token): Rm01Frame {
            throw new \RuntimeException("write failed token={$token}");
        });

        $result = $this->awaitValue($backup->replicateCheckpoint('ckpt-fail', client: $client));

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['skipped']);
        $this->assertSame('rigmesh storage-write failed', $result['reason']);
        $this->assertStringNotContainsString($token, (string) $result['error']);
    }

    public function testReplicationRejectsCorruptCheckpointBeforeTransportCall(): void
    {
        $pocket = new Pocket($this->dataDir);
        $pocket->inventories->addCards('1001', ['uuid-a' => 1]);

        $backup = new CollectionBackup($pocket->store, $this->backupDir);
        $backup->snapshot(checkpointId: 'ckpt-dirty');

        file_put_contents(
            $this->backupDir.DIRECTORY_SEPARATOR.'ckpt-dirty'.DIRECTORY_SEPARATOR.'inventories.1001.blob',
            '{"corrupted":true}',
        );

        $calls = 0;
        $endpoint = new IpcEndpoint('127.0.0.1', 4242, str_repeat('ef', 32), 1234);
        $client = new RigmeshIpcClient($endpoint, transport: static function () use (&$calls): Rm01Frame {
            $calls++;

            return new Rm01Frame(['ok' => true]);
        });

        $error = null;
        $backup->replicateCheckpoint('ckpt-dirty', client: $client)->then(
            null,
            static function (\Throwable $e) use (&$error): void {
                $error = $e;
            },
        );

        $this->assertInstanceOf(\RuntimeException::class, $error);
        $this->assertSame(0, $calls);
    }

    public function testReplicationRejectsUnsafeShareOrPrefix(): void
    {
        $pocket = new Pocket($this->dataDir);
        $pocket->inventories->addCards('1001', ['uuid-a' => 1]);

        $backup = new CollectionBackup($pocket->store, $this->backupDir);
        $backup->snapshot(checkpointId: 'ckpt-prefix');

        $error = null;
        $backup->replicateCheckpoint('ckpt-prefix', share: '../bad')->then(
            null,
            static function (\Throwable $e) use (&$error): void {
                $error = $e;
            },
        );
        $this->assertInstanceOf(\InvalidArgumentException::class, $error);

        $error2 = null;
        $backup->replicateCheckpoint('ckpt-prefix', remotePrefix: 'ok/../escape')->then(
            null,
            static function (\Throwable $e) use (&$error2): void {
                $error2 = $e;
            },
        );
        $this->assertInstanceOf(\InvalidArgumentException::class, $error2);
    }

    public function testInventoryRepositoryAfterSaveHookIsInvoked(): void
    {
        $events = [];
        $repo = new InventoryRepository(
            new JsonStore($this->dataDir),
            static function (string $playerId, Inventory $inventory) use (&$events): void {
                $events[] = [$playerId, $inventory->cards->toArray()];
            },
        );

        $repo->addCards('1001', ['uuid-a' => 2]);
        $inv = $repo->get('1001');
        $inv->cards->add('uuid-b', 1);
        $repo->save($inv);

        $this->assertSame([
            ['1001', ['uuid-a' => 2]],
            ['1001', ['uuid-a' => 2, 'uuid-b' => 1]],
        ], $events);
    }

    /**
     * Resolves an already-settled ReactPHP promise synchronously for assertions.
     *
     * @param \React\Promise\PromiseInterface $promise
     *
     * @return mixed
     */
    private function awaitValue(\React\Promise\PromiseInterface $promise): mixed
    {
        $resolved = false;
        $value = null;
        $error = null;

        $promise->then(
            static function (mixed $v) use (&$resolved, &$value): void {
                $resolved = true;
                $value = $v;
            },
            static function (\Throwable $e) use (&$error): void {
                $error = $e;
            },
        );

        if ($error !== null) {
            throw $error;
        }
        $this->assertTrue($resolved, 'Expected promise to resolve synchronously.');

        return $value;
    }
}
