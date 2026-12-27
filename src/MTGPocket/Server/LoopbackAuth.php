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
 * Constant-time loopback sidecar token verification (`X-Sidecar-Token` or
 * `Authorization: Bearer ...`) matching Civ13's ReactPHP sidecar contract.
 */
final class LoopbackAuth
{
    public const int MIN_TOKEN_BYTES = 32;

    private string $expectedToken;

    public function __construct(string $expectedToken)
    {
        $trimmed = trim($expectedToken);
        if (strlen($trimmed) < self::MIN_TOKEN_BYTES) {
            throw new \InvalidArgumentException(sprintf(
                'Sidecar token must be at least %d bytes.',
                self::MIN_TOKEN_BYTES,
            ));
        }
        $this->expectedToken = $trimmed;
    }

    public static function fromTokenFile(string $path): self
    {
        if (is_link($path)) {
            throw new \RuntimeException("Refusing symlinked token file: {$path}");
        }
        if (! is_file($path)) {
            throw new \RuntimeException("Sidecar token file not found: {$path}");
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException("Unable to read sidecar token file: {$path}");
        }

        return new self($raw);
    }

    public function verify(?string $supplied): bool
    {
        if ($supplied === null || $supplied === '') {
            return false;
        }

        return hash_equals($this->expectedToken, trim($supplied));
    }

    /**
     * Extracts token from `X-Sidecar-Token` or `Authorization: Bearer <token>`.
     *
     * @param array<string, string|string[]> $headers
     */
    public static function extractToken(array $headers): ?string
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
        }

        if (isset($normalized['x-sidecar-token']) && trim($normalized['x-sidecar-token']) !== '') {
            return trim($normalized['x-sidecar-token']);
        }
        if (isset($normalized['authorization']) && preg_match('/^Bearer\s+(\S+)$/i', trim($normalized['authorization']), $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * @param array<string, string|string[]> $headers
     */
    public function verifyHeaders(array $headers): bool
    {
        return $this->verify(self::extractToken($headers));
    }
}
