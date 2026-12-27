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

/**
 * Fail-closed adapter for Civ13's authoritative `Verifier-server` (`GET /verified`).
 *
 * Mirrors `Civ13\Economy\AuthoritativeAccounts`: validates the full 1:1
 * `ss13` (BYOND ckey) <-> `discord` (snowflake) snapshot and rejects missing,
 * malformed, ambiguous, or unavailable responses without provisional fallbacks.
 */
final class VerifierClient
{
    /** @var \Closure(): array{http_status: int, json: string} */
    private \Closure $fetcher;

    /**
     * @param callable(): array{http_status: int, json: string} $fetcher
     */
    public function __construct(callable $fetcher)
    {
        $this->fetcher = \Closure::fromCallable($fetcher);
    }

    public static function fromHttpUrl(string $url, float $timeoutSeconds = 2.0): self
    {
        return new self(static function () use ($url, $timeoutSeconds): array {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => $timeoutSeconds,
                    'ignore_errors' => true,
                    'follow_location' => 0,
                ],
            ]);
            $body = @file_get_contents($url, false, $context);
            $status = 0;
            $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : null;
            if (is_array($headers) && isset($headers[0])) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0], $m) === 1) {
                    $status = (int) $m[1];
                }
            }

            return ['http_status' => $status, 'json' => is_string($body) ? $body : ''];
        });
    }

    public static function normalizeCkey(string $ckey): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $ckey));
    }

    public static function isGuestCkey(string $ckey): bool
    {
        return str_starts_with(self::normalizeCkey($ckey), 'guest');
    }

    /**
     * Resolves a verified BYOND ckey to its authoritative Discord snowflake.
     * Returns null when not verified; throws on verifier outage or corrupt snapshot.
     */
    public function discordForCkey(string $ckey): ?string
    {
        $normalized = self::normalizeCkey($ckey);
        if ($normalized === '' || self::isGuestCkey($normalized)) {
            return null;
        }
        $maps = $this->loadSnapshot();

        return $maps['byCkey'][$normalized] ?? null;
    }

    /**
     * Resolves a verified Discord snowflake to its authoritative BYOND ckey.
     * Returns null when not verified; throws on verifier outage or corrupt snapshot.
     */
    public function ckeyForDiscord(string $discordId): ?string
    {
        $discordId = trim($discordId);
        if (preg_match('/\A[0-9]{17,20}\z/', $discordId) !== 1) {
            return null;
        }
        $maps = $this->loadSnapshot();

        return $maps['byDiscord'][$discordId] ?? null;
    }

    /**
     * Strict check for ranked/economy/trading: throws if the ckey is not
     * authoritatively verified.
     *
     * @return array{ckey: string, discord: string}
     */
    public function requireVerifiedCkey(string $ckey): array
    {
        $normalized = self::normalizeCkey($ckey);
        $discord = $this->discordForCkey($normalized);
        if ($discord === null) {
            throw new \RuntimeException('An authoritative verified Civ13 account is required.');
        }

        return ['ckey' => $normalized, 'discord' => $discord];
    }

    /**
     * @return array{byCkey: array<string, string>, byDiscord: array<string, string>}
     */
    private function loadSnapshot(): array
    {
        $snapshot = ($this->fetcher)();
        if (! is_array($snapshot) || ($snapshot['http_status'] ?? null) !== 200 || ! is_string($snapshot['json'] ?? null)) {
            throw new \RuntimeException('Authoritative verification is unavailable.');
        }
        try {
            $records = json_decode($snapshot['json'], true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Invalid authoritative verification JSON: '.$e->getMessage(), 0, $e);
        }
        if (! is_array($records)) {
            throw new \RuntimeException('Invalid authoritative verification snapshot.');
        }
        $items = array_is_list($records) ? $records : array_values($records);

        $byCkey = [];
        $byDiscord = [];
        foreach ($items as $record) {
            if (! is_array($record)
                || ! is_string($record['ss13'] ?? null)
                || ! is_string($record['discord'] ?? null)) {
                throw new \RuntimeException('Malformed authoritative verification record.');
            }
            $ckey = self::normalizeCkey($record['ss13']);
            $discord = trim($record['discord']);
            if ($ckey === '' || preg_match('/\A[a-z0-9]{1,64}\z/', $ckey) !== 1
                || preg_match('/\A[0-9]{17,20}\z/', $discord) !== 1) {
                throw new \RuntimeException('Invalid identity format in authoritative verification snapshot.');
            }
            if (isset($byCkey[$ckey]) || isset($byDiscord[$discord])) {
                throw new \RuntimeException('Ambiguous duplicate identity in authoritative verification snapshot.');
            }
            $byCkey[$ckey] = $discord;
            $byDiscord[$discord] = $ckey;
        }

        return ['byCkey' => $byCkey, 'byDiscord' => $byDiscord];
    }
}
