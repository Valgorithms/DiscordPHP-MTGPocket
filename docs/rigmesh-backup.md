# Rigmesh Backup & Optional IPC Replication

`DiscordPHP-MTGPocket` persists player state as one JSON document per file under `MTGPOCKET_DATA` (default `var/data`) via `MTGPocket\Storage\JsonStore`:

- `inventories/{playerId}.json` — owned cards (`InventoryRepository`)
- `players/{playerId}.json` — profile, daily pack timer, points, quest progress (`PlayerRepository`)
- `decks/{playerId}.json` — player decks (`DeckRepository`)

`JsonStore` writes atomically (temp file + `rename`) and guards read-modify-write updates with `flock(LOCK_EX)`.

## Local SHA-256 Checkpoints (`JsonStateBackup`)

`DiscordPHP-MTGPocket` depends on `valgorithms/rigmesh-client-php` (`^0.1 || dev-master`), which requires PHP `^8.2`. This integrates cleanly with the repository's current PHP `^8.3` requirement (tested on PHP 8.3–8.5 in CI) without forcing an upgrade to PHP `^8.6`.

`MTGPocket\Storage\CollectionBackup` wraps `Valgorithms\Rigmesh\Client\Backup\JsonStateBackup` to provide:

- `snapshot(?array $collections = null, ?string $checkpointId = null, ?int $nowUnix = null)` — immutable checkpoint of all valid JSON documents (defaults to `['inventories']`).
- `snapshotPlayer(string $playerId, array $collections = ['inventories'], ?string $checkpointId = null, ?int $nowUnix = null)` — single-player snapshot.
- `listCheckpoints()` — sorted list of valid checkpoint ids.
- `verify(string $checkpointId)` — SHA-256 verification of every blob recorded in `manifest.json`.
- `restore(string $checkpointId, ?array $collections = null)` — verifies SHA-256 digests and JSON validity before atomically restoring documents back into `JsonStore`.

Both `JsonStore` and `CollectionBackup` refuse path traversal (`..`, slashes, leading dots), symlinks, and invalid JSON.

## Optional Loopback Rigmesh IPC Replication

`CollectionBackup::replicateCheckpoint()` uses `Valgorithms\Rigmesh\Client\Discovery\IpcDiscovery` and `Valgorithms\Rigmesh\Client\RigmeshIpcClient` to push a locally verified checkpoint to a local Rigmesh node over literal `127.0.0.1` loopback (`dns => false`) using RM01 `storage-write` frames.

- Configure `MTGPOCKET_BACKUP_DIR`, `RIGMESH_STATE_DIR`, and optionally `RIGMESH_BACKUP_SHARE` (see `env.example`).
- When no state directory is configured, `<stateDir>/ipc.json` is absent, or the loopback endpoint is unreachable, `replicateCheckpoint()` resolves with `['ok' => false, 'skipped' => true, ...]` without throwing or blocking bot operation.
- Offline unit tests verify replication strictly via an injected mock transport and temporary directories. Live two-PC replication remains **`untested`**.

## Upgrade Path to `CheckpointSyncService` (PHP `^8.6`)

When `DiscordPHP-MTGPocket` later raises its platform constraint to PHP `^8.6`, full peer-to-peer checkpoint synchronization can replace the client-side `storage-write` upload hook by integrating `Valgorithms\Rigmesh\Storage\CheckpointSyncService` from the core `rigmesh` runtime package (which registers chunked local IPC and scoped R3 network sync ops on the node). Until then, `valgorithms/rigmesh-client-php` provides zero-coupling PHP 8.2+ backups and loopback IPC replication.
