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

namespace MTGPocket\Storage;

use React\Promise\PromiseInterface;
use Valgorithms\Rigmesh\Client\Backup\JsonStateBackup;
use Valgorithms\Rigmesh\Client\RigmeshIpcClient;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * SHA-256 verified checkpoint backup, atomic restore, and optional loopback
 * Rigmesh IPC replication for player JSON collections stored in {@see JsonStore}.
 *
 * Backups use {@see JsonStateBackup} from `valgorithms/rigmesh-client-php`
 * (PHP 8.2+ compatible), keeping `DiscordPHP-MTGPocket` on PHP `^8.3` without
 * pulling in PHP `^8.6` core Rigmesh runtime packages.
 *
 * Replication uses {@see RigmeshIpcClient} over literal `127.0.0.1` loopback
 * (`ipc.json` + token discovery) and skips gracefully when no local Rigmesh
 * node is configured or reachable.
 */
class CollectionBackup
{
    public const DEFAULT_COLLECTIONS = ['inventories'];
    public const PLAYER_COLLECTIONS = ['inventories', 'players', 'decks'];
    public const DEFAULT_SHARE = 'mtgpocket-backups';
    public const DEFAULT_REMOTE_PREFIX = 'checkpoints';

    private const SHARE_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';
    private const PREFIX_SEGMENT_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    protected JsonStateBackup $backup;
    protected string $defaultShare;
    protected string $defaultRemotePrefix;

    /**
     * @param JsonStore             $store               Source JSON document store (e.g. `var/data`).
     * @param string                $backupDirectory     Destination directory for immutable SHA-256 checkpoints.
     * @param string|null           $rigmeshStateDir     Optional Rigmesh state directory containing `ipc.json` + `ipc-token`.
     * @param RigmeshIpcClient|null $ipcClient           Optional preconfigured or mock IPC client for replication/tests.
     * @param string                $defaultShare        Default Rigmesh storage share name for replicated checkpoints.
     * @param string                $defaultRemotePrefix Default path prefix within the Rigmesh storage share.
     */
    public function __construct(
        protected JsonStore $store,
        string $backupDirectory,
        protected ?string $rigmeshStateDir = null,
        protected ?RigmeshIpcClient $ipcClient = null,
        string $defaultShare = self::DEFAULT_SHARE,
        string $defaultRemotePrefix = self::DEFAULT_REMOTE_PREFIX,
    ) {
        $this->backup = new JsonStateBackup($backupDirectory);
        $this->defaultShare = $this->assertSafeShare($defaultShare);
        $this->defaultRemotePrefix = $this->normalizePrefix($defaultRemotePrefix);
    }

    /**
     * The backup directory path.
     *
     * @return string
     */
    public function getBackupDirectory(): string
    {
        return $this->backup->backupDir();
    }

    /**
     * Snapshots every valid JSON document in the requested collections into an
     * immutable SHA-256 verified checkpoint directory.
     *
     * @param string[]|null $collections  Collections to snapshot; defaults to {@see self::DEFAULT_COLLECTIONS}.
     * @param string|null   $checkpointId Optional explicit checkpoint id.
     * @param int|null      $nowUnix      Optional timestamp for deterministic manifests.
     *
     * @throws \InvalidArgumentException When a collection name, id, or checkpoint id is unsafe.
     * @throws \RuntimeException         When a directory/file is symlinked or contains invalid JSON.
     *
     * @return array<string, mixed> The written checkpoint manifest.
     */
    public function snapshot(?array $collections = null, ?string $checkpointId = null, ?int $nowUnix = null): array
    {
        $collections ??= self::DEFAULT_COLLECTIONS;
        $baseDir = $this->store->getDirectory();
        $this->assertNotSymlink($baseDir, 'storage directory');

        $sourceMap = [];
        foreach ($collections as $collection) {
            $collection = $this->assertSafeCollection($collection);
            $colDir = $baseDir.DIRECTORY_SEPARATOR.$collection;
            $this->assertNotSymlink($colDir, "collection directory \"{$collection}\"");
            if (! is_dir($colDir)) {
                continue;
            }

            $entries = @scandir($colDir);
            if (! is_array($entries)) {
                throw new \RuntimeException("Cannot list collection directory \"{$collection}\".");
            }

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || ! str_ends_with($entry, '.json')) {
                    continue;
                }
                $id = substr($entry, 0, -5);
                $this->assertSafeId($id);
                $path = $this->store->path($collection, $id);
                $this->assertNotSymlink($path, "document \"{$collection}/{$id}.json\"");
                if (! is_file($path)) {
                    continue;
                }
                $this->assertValidJsonFile($path, "document \"{$collection}/{$id}.json\"");
                $sourceMap["{$collection}.{$id}"] = $path;
            }
        }

        return $this->backup->backup($sourceMap, $checkpointId, $nowUnix);
    }

    /**
     * Snapshots a single player's JSON document(s) across the requested collections.
     *
     * @param string      $playerId     Discord user id / document id.
     * @param string[]    $collections  Collections to include; defaults to {@see self::DEFAULT_COLLECTIONS}.
     * @param string|null $checkpointId Optional explicit checkpoint id.
     * @param int|null    $nowUnix      Optional timestamp for deterministic manifests.
     *
     * @throws \InvalidArgumentException When the player id, collection name, or checkpoint id is unsafe.
     * @throws \RuntimeException         When a directory/file is symlinked or contains invalid JSON.
     *
     * @return array<string, mixed> The written checkpoint manifest.
     */
    public function snapshotPlayer(
        string $playerId,
        array $collections = self::DEFAULT_COLLECTIONS,
        ?string $checkpointId = null,
        ?int $nowUnix = null,
    ): array {
        $this->assertSafeId($playerId);
        $baseDir = $this->store->getDirectory();
        $this->assertNotSymlink($baseDir, 'storage directory');

        $sourceMap = [];
        foreach ($collections as $collection) {
            $collection = $this->assertSafeCollection($collection);
            $colDir = $baseDir.DIRECTORY_SEPARATOR.$collection;
            $this->assertNotSymlink($colDir, "collection directory \"{$collection}\"");

            $path = $this->store->path($collection, $playerId);
            $this->assertNotSymlink($path, "document \"{$collection}/{$playerId}.json\"");
            if (! is_file($path)) {
                continue;
            }
            $this->assertValidJsonFile($path, "document \"{$collection}/{$playerId}.json\"");
            $sourceMap["{$collection}.{$playerId}"] = $path;
        }

        return $this->backup->backup($sourceMap, $checkpointId, $nowUnix);
    }

    /**
     * Lists available checkpoint ids, sorted ascending.
     *
     * @return list<string>
     */
    public function listCheckpoints(): array
    {
        return $this->backup->listCheckpoints();
    }

    /**
     * Verifies every file in a checkpoint manifest against its SHA-256 digest.
     *
     * @param string $checkpointId
     *
     * @throws \InvalidArgumentException When the checkpoint id contains traversal or invalid characters.
     *
     * @return array{ok: bool, checkpoint_id: string, verified: int, error: ?string}
     */
    public function verify(string $checkpointId): array
    {
        return $this->backup->verifyCheckpoint($checkpointId);
    }

    /**
     * Verifies a checkpoint and atomically restores its JSON documents into the store.
     *
     * @param string        $checkpointId
     * @param string[]|null $collections  Allowed collections to restore; defaults to {@see self::PLAYER_COLLECTIONS}.
     *
     * @throws \InvalidArgumentException When the checkpoint id or a manifest logical name is unsafe.
     * @throws \RuntimeException         When verification fails, a file is symlinked, or a blob is not valid JSON.
     *
     * @return array{ok: bool, checkpoint_id: string, restored: int}
     */
    public function restore(string $checkpointId, ?array $collections = null): array
    {
        $check = $this->backup->verifyCheckpoint($checkpointId);
        if (! $check['ok']) {
            throw new \RuntimeException('Checkpoint verification failed: '.($check['error'] ?? 'unknown error'));
        }

        $allowed = [];
        foreach ($collections ?? self::PLAYER_COLLECTIONS as $collection) {
            $allowed[$this->assertSafeCollection($collection)] = true;
        }

        $id = $check['checkpoint_id'];
        $ckptDir = $this->backup->backupDir().DIRECTORY_SEPARATOR.$id;
        $manifest = $this->readManifest($ckptDir);

        $baseDir = $this->store->getDirectory();
        $this->assertNotSymlink($baseDir, 'storage directory');

        $targetMap = [];
        foreach ($manifest['files'] as $logicalName => $meta) {
            if (! is_string($logicalName) || ! str_contains($logicalName, '.')) {
                throw new \RuntimeException("Invalid logical name in checkpoint manifest: \"{$logicalName}\".");
            }
            [$collection, $docId] = explode('.', $logicalName, 2);
            $collection = $this->assertSafeCollection($collection);
            $this->assertSafeId($docId);

            if (! isset($allowed[$collection])) {
                continue;
            }

            $colDir = $baseDir.DIRECTORY_SEPARATOR.$collection;
            $this->assertNotSymlink($colDir, "collection directory \"{$collection}\"");

            $blobFile = $meta['file'] ?? null;
            if (! is_string($blobFile) || basename($blobFile) !== $blobFile || str_contains($blobFile, '..')) {
                throw new \RuntimeException("Unsafe blob filename for \"{$logicalName}\".");
            }
            $blobPath = $ckptDir.DIRECTORY_SEPARATOR.$blobFile;
            $this->assertNotSymlink($blobPath, "checkpoint blob \"{$blobFile}\"");
            $this->assertValidJsonFile($blobPath, "checkpoint blob \"{$blobFile}\"");

            $destPath = $this->store->path($collection, $docId);
            $this->assertNotSymlink($destPath, "restore target \"{$collection}/{$docId}.json\"");
            $targetMap[$logicalName] = $destPath;
        }

        return $this->backup->restoreCheckpoint($id, $targetMap);
    }

    /**
     * Returns the configured IPC client or attempts opt-in discovery from `rigmeshStateDir`.
     * Returns null when neither an IPC client nor `<stateDir>/ipc.json` is present.
     *
     * @throws \RuntimeException When `ipc.json` exists but fails loopback/token/symlink validation.
     *
     * @return RigmeshIpcClient|null
     */
    public function discoverIpcClient(): ?RigmeshIpcClient
    {
        if ($this->ipcClient !== null) {
            return $this->ipcClient;
        }
        if ($this->rigmeshStateDir === null || trim($this->rigmeshStateDir) === '') {
            return null;
        }

        return RigmeshIpcClient::fromStateDir($this->rigmeshStateDir);
    }

    /**
     * Replicates a locally verified checkpoint to a local Rigmesh node via
     * loopback RM01 `storage-write` frames. Fails gracefully when no Rigmesh
     * node is configured, running, or reachable.
     *
     * @param string                $checkpointId
     * @param string|null           $share        Target Rigmesh storage share; defaults to {@see self::DEFAULT_SHARE}.
     * @param string|null           $remotePrefix Path prefix inside the share; defaults to {@see self::DEFAULT_REMOTE_PREFIX}.
     * @param RigmeshIpcClient|null $client       Optional injected/mock IPC client.
     *
     * @return PromiseInterface<array{ok: bool, skipped: bool, checkpoint_id: string, share: string, remote_prefix: string, uploaded: int, bytes: int, error: ?string, reason: ?string}>
     */
    public function replicateCheckpoint(
        string $checkpointId,
        ?string $share = null,
        ?string $remotePrefix = null,
        ?RigmeshIpcClient $client = null,
    ): PromiseInterface {
        try {
            $check = $this->backup->verifyCheckpoint($checkpointId);
            $effectiveShare = $this->assertSafeShare($share ?? $this->defaultShare);
            $effectivePrefix = $this->normalizePrefix($remotePrefix ?? $this->defaultRemotePrefix);
        } catch (\InvalidArgumentException $e) {
            return reject($e);
        }

        if (! $check['ok']) {
            return reject(new \RuntimeException('Checkpoint verification failed: '.($check['error'] ?? 'unknown error')));
        }

        $id = $check['checkpoint_id'];
        $targetPrefix = $effectivePrefix.'/'.$id;

        if ($client === null) {
            try {
                $client = $this->discoverIpcClient();
            } catch (\Throwable $e) {
                return resolve([
                    'ok' => false,
                    'skipped' => true,
                    'checkpoint_id' => $id,
                    'share' => $effectiveShare,
                    'remote_prefix' => $targetPrefix,
                    'uploaded' => 0,
                    'bytes' => 0,
                    'error' => null,
                    'reason' => 'rigmesh IPC discovery failed: '.$e->getMessage(),
                ]);
            }
        }

        if ($client === null) {
            return resolve([
                'ok' => false,
                'skipped' => true,
                'checkpoint_id' => $id,
                'share' => $effectiveShare,
                'remote_prefix' => $targetPrefix,
                'uploaded' => 0,
                'bytes' => 0,
                'error' => null,
                'reason' => 'rigmesh IPC node not available',
            ]);
        }

        if (! $client->probeAvailable()) {
            return resolve([
                'ok' => false,
                'skipped' => true,
                'checkpoint_id' => $id,
                'share' => $effectiveShare,
                'remote_prefix' => $targetPrefix,
                'uploaded' => 0,
                'bytes' => 0,
                'error' => null,
                'reason' => 'rigmesh IPC endpoint unreachable',
            ]);
        }

        $ckptDir = $this->backup->backupDir().DIRECTORY_SEPARATOR.$id;
        try {
            $manifest = $this->readManifest($ckptDir);
        } catch (\Throwable $e) {
            return reject(new \RuntimeException('Unable to read checkpoint manifest: '.$e->getMessage(), 0, $e));
        }

        /** @var list<string> $relativeFiles */
        $relativeFiles = [];
        foreach ($manifest['files'] as $logicalName => $meta) {
            $fileName = $meta['file'] ?? null;
            if (! is_string($fileName) || basename($fileName) !== $fileName || str_contains($fileName, '..')) {
                return reject(new \RuntimeException("Unsafe blob filename for \"{$logicalName}\"."));
            }
            $relativeFiles[] = $fileName;
        }
        $relativeFiles[] = JsonStateBackup::MANIFEST_FILE;

        $uploaded = 0;
        $totalBytes = 0;
        $promise = resolve(null);

        foreach ($relativeFiles as $fileName) {
            $promise = $promise->then(function () use (
                $client,
                $effectiveShare,
                $targetPrefix,
                $ckptDir,
                $fileName,
                &$uploaded,
                &$totalBytes,
            ): PromiseInterface {
                $localPath = $ckptDir.DIRECTORY_SEPARATOR.$fileName;
                $this->assertNotSymlink($localPath, "checkpoint file \"{$fileName}\"");
                $data = @file_get_contents($localPath);
                if ($data === false) {
                    throw new \RuntimeException("Unable to read checkpoint file \"{$fileName}\".");
                }
                $bytes = strlen($data);

                return $client->storageWrite($effectiveShare, $targetPrefix.'/'.$fileName, $data, 0, true)
                    ->then(static function () use (&$uploaded, &$totalBytes, $bytes): void {
                        $uploaded++;
                        $totalBytes += $bytes;
                    });
            });
        }

        return $promise->then(
            static function () use ($id, $effectiveShare, $targetPrefix, &$uploaded, &$totalBytes): array {
                return [
                    'ok' => true,
                    'skipped' => false,
                    'checkpoint_id' => $id,
                    'share' => $effectiveShare,
                    'remote_prefix' => $targetPrefix,
                    'uploaded' => $uploaded,
                    'bytes' => $totalBytes,
                    'error' => null,
                    'reason' => null,
                ];
            },
            static function (\Throwable $e) use ($id, $effectiveShare, $targetPrefix, &$uploaded, &$totalBytes): array {
                return [
                    'ok' => false,
                    'skipped' => false,
                    'checkpoint_id' => $id,
                    'share' => $effectiveShare,
                    'remote_prefix' => $targetPrefix,
                    'uploaded' => $uploaded,
                    'bytes' => $totalBytes,
                    'error' => $e->getMessage(),
                    'reason' => 'rigmesh storage-write failed',
                ];
            },
        );
    }

    /**
     * @param string $ckptDir
     *
     * @return array<string, mixed>
     */
    protected function readManifest(string $ckptDir): array
    {
        $manifestPath = $ckptDir.DIRECTORY_SEPARATOR.JsonStateBackup::MANIFEST_FILE;
        $this->assertNotSymlink($manifestPath, 'manifest.json');
        $raw = @file_get_contents($manifestPath);
        if ($raw === false) {
            throw new \RuntimeException('Unable to read manifest.json.');
        }
        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Invalid JSON in manifest.json.', 0, $e);
        }
        if (! is_array($data) || ($data['schema'] ?? null) !== JsonStateBackup::MANIFEST_SCHEMA || ! is_array($data['files'] ?? null)) {
            throw new \RuntimeException('Unsupported backup manifest schema.');
        }

        return $data;
    }

    protected function assertNotSymlink(string $path, string $label): void
    {
        if (is_link($path)) {
            throw new \RuntimeException("Refusing symlinked {$label}.");
        }
    }

    protected function assertSafeCollection(string $collection): string
    {
        if (! preg_match(JsonStore::NAME_PATTERN, $collection) || str_contains($collection, '.') || str_contains($collection, '..')) {
            throw new \InvalidArgumentException("Not a valid backup collection name: \"{$collection}\".");
        }

        return $collection;
    }

    protected function assertSafeId(string $id): string
    {
        if (! preg_match(JsonStore::NAME_PATTERN, $id) || str_contains($id, '..')) {
            throw new \InvalidArgumentException("Not a valid backup document id: \"{$id}\".");
        }

        return $id;
    }

    protected function assertSafeShare(string $share): string
    {
        $trimmed = trim($share);
        if ($trimmed === '' || str_contains($trimmed, '..') || preg_match(self::SHARE_PATTERN, $trimmed) !== 1) {
            throw new \InvalidArgumentException("Not a valid Rigmesh storage share name: \"{$share}\".");
        }

        return $trimmed;
    }

    protected function normalizePrefix(string $prefix): string
    {
        $trimmed = trim(str_replace('\\', '/', $prefix), '/');
        if ($trimmed === '') {
            throw new \InvalidArgumentException('Rigmesh backup remote prefix must not be empty.');
        }
        foreach (explode('/', $trimmed) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || str_contains($segment, '..') || preg_match(self::PREFIX_SEGMENT_PATTERN, $segment) !== 1) {
                throw new \InvalidArgumentException("Not a valid Rigmesh backup remote prefix: \"{$prefix}\".");
            }
        }

        return $trimmed;
    }

    protected function assertValidJsonFile(string $path, string $label): void
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("Unable to read {$label}.");
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException("{$label} is not valid JSON: {$e->getMessage()}", 0, $e);
        }
        if (! is_array($data)) {
            throw new \RuntimeException("{$label} does not hold a JSON object or array.");
        }
    }
}
