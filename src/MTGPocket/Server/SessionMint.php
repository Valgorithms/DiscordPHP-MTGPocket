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

namespace MTGPocket\Server;

use MTGPocket\Storage\SqliteStore;

/**
 * Mints and consumes single-use, short-lived (default 60s) HMAC-SHA256 signed
 * session tickets for BYOND Dream Seeker WebView2 (`POST /internal/v1/sessions/mint`)
 * and Browser/Discord Activity WS upgrades.
 *
 * Enforces fail-closed verification via {@see VerifierClient}:
 * - Verified BYOND `ckey` or linked `discord_id` resolves to the shared `account_id`
 *   with `sandboxed = false` (eligible for ranked/economy/collection).
 * - Unverified or `Guest*` `ckey`s get `sandboxed = true` (practice/casual only).
 */
final class SessionMint
{
    public const int DEFAULT_TTL_SECONDS = 60;

    private string $signingSecret;

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @var array<string, array{account_id: string, ckey: ?string, discord_id: ?string, display_name: string, sandboxed: bool, table_id: ?string, expires_at: int, used: bool}> */
    private array $tickets = [];

    public function __construct(
        private readonly SqliteStore $store,
        private readonly ?VerifierClient $verifier = null,
        ?string $signingSecret = null,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
        ?callable $clock = null,
    ) {
        $this->signingSecret = $signingSecret !== null && strlen($signingSecret) >= 32
            ? $signingSecret
            : random_bytes(32);
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn (): int => time();
    }

    /**
     * Mints a single-use session ticket for a BYOND ckey or Discord snowflake.
     *
     * @return array{
     *     token: string,
     *     account_id: string,
     *     ckey: ?string,
     *     discord_id: ?string,
     *     display_name: string,
     *     sandboxed: bool,
     *     table_id: ?string,
     *     expires_at: int
     * }
     */
    public function mint(?string $ckey = null, ?string $discordId = null, ?string $tableId = null, string $displayName = ''): array
    {
        $now = ($this->clock)();
        $this->pruneExpired($now);

        $ckeyNorm = $ckey !== null ? VerifierClient::normalizeCkey($ckey) : null;
        $discordNorm = $discordId !== null ? trim($discordId) : null;
        if (($ckeyNorm === null || $ckeyNorm === '') && ($discordNorm === null || $discordNorm === '')) {
            throw new \InvalidArgumentException('Session mint requires either ckey or discord_id.');
        }

        $sandboxed = false;
        $resolvedDiscord = null;
        $resolvedCkey = null;

        if ($ckeyNorm !== null && $ckeyNorm !== '') {
            $resolvedCkey = $ckeyNorm;
            if (VerifierClient::isGuestCkey($ckeyNorm)) {
                $sandboxed = true;
            } elseif ($this->verifier !== null) {
                try {
                    $resolvedDiscord = $this->verifier->discordForCkey($ckeyNorm);
                } catch (\RuntimeException) {
                    // No answer about the link: a player without one can still play a casual game.
                }
                if ($resolvedDiscord === null) {
                    $sandboxed = true;
                }
            } else {
                $sandboxed = true;
            }
        }

        if ($discordNorm !== null && $discordNorm !== '') {
            if (preg_match('/\A[0-9]{17,20}\z/', $discordNorm) !== 1) {
                throw new \InvalidArgumentException('Invalid discord_id format.');
            }
            $resolvedDiscord = $discordNorm;
            if ($resolvedCkey === null && $this->verifier !== null) {
                try {
                    $resolvedCkey = $this->verifier->ckeyForDiscord($discordNorm);
                } catch (\RuntimeException) {
                    // The Discord account is known either way.
                }
            }
            $sandboxed = false;
        }

        $name = $displayName !== '' ? $displayName : ($resolvedCkey ?? $resolvedDiscord ?? 'Player');

        if ($resolvedDiscord !== null) {
            $account = $this->store->resolveOrCreateAccount('discord', $resolvedDiscord, $name, $now);
            if ($resolvedCkey !== null && ! VerifierClient::isGuestCkey($resolvedCkey)) {
                $owner = $this->store->findAccountByIdentity('byond_ckey', $resolvedCkey);
                if ($owner === null) {
                    $this->store->linkIdentity($account['account_id'], 'byond_ckey', $resolvedCkey, $now);
                } elseif ($owner !== $account['account_id']) {
                    // Played under both names before they were linked: the two accounts stay as they are.
                    $resolvedCkey = null;
                }
            }
        } else {
            $provider = VerifierClient::isGuestCkey((string) $resolvedCkey) ? 'guest_ckey' : 'byond_ckey';
            $account = $this->store->resolveOrCreateAccount($provider, (string) $resolvedCkey, $name, $now);
        }

        $ticketId = bin2hex(random_bytes(16));
        $expiresAt = $now + $this->ttlSeconds;
        $sig = hash_hmac('sha256', "{$ticketId}.{$account['account_id']}.{$expiresAt}", $this->signingSecret);
        $token = "{$ticketId}.{$sig}";

        $record = [
            'account_id' => $account['account_id'],
            'ckey' => $resolvedCkey,
            'discord_id' => $resolvedDiscord,
            'display_name' => $account['display_name'],
            'sandboxed' => $sandboxed,
            'table_id' => $tableId,
            'expires_at' => $expiresAt,
            'used' => false,
        ];
        $this->tickets[$ticketId] = $record;

        return [
            'token' => $token,
            'account_id' => $record['account_id'],
            'ckey' => $record['ckey'],
            'discord_id' => $record['discord_id'],
            'display_name' => $record['display_name'],
            'sandboxed' => $record['sandboxed'],
            'table_id' => $record['table_id'],
            'expires_at' => $record['expires_at'],
        ];
    }

    /**
     * Validates and atomically consumes a single-use session ticket.
     *
     * @return array{account_id: string, ckey: ?string, discord_id: ?string, display_name: string, sandboxed: bool, table_id: ?string, expires_at: int}|null
     */
    public function consume(string $token): ?array
    {
        $now = ($this->clock)();
        $this->pruneExpired($now);

        $parts = explode('.', trim($token), 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$ticketId, $sig] = $parts;
        if (! isset($this->tickets[$ticketId])) {
            return null;
        }
        $record = $this->tickets[$ticketId];
        if ($record['used'] || $record['expires_at'] < $now) {
            unset($this->tickets[$ticketId]);

            return null;
        }
        $expected = hash_hmac('sha256', "{$ticketId}.{$record['account_id']}.{$record['expires_at']}", $this->signingSecret);
        if (! hash_equals($expected, $sig)) {
            return null;
        }

        $this->tickets[$ticketId]['used'] = true;
        unset($this->tickets[$ticketId]);
        unset($record['used']);

        return $record;
    }

    private function pruneExpired(int $now): void
    {
        foreach ($this->tickets as $id => $record) {
            if ($record['used'] || $record['expires_at'] < $now) {
                unset($this->tickets[$id]);
            }
        }
    }
}
