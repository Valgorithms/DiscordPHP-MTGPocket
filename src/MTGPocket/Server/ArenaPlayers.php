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

use MTGPocket\Arena\ArenaDesk;
use MTGPocket\Storage\SqliteStore;

/**
 * Who a player of the arena is in the records of {@see ArenaDesk}, which are
 * named like the Discord bot's: a Discord id alone, or for a BYOND key that
 * is not linked to one `b.` and the ckey. Guests have no record.
 */
final class ArenaPlayers
{
    /** How long to go on without asking again whether a key is linked by now. */
    private const int ASK_EVERY = 600;

    /** @var array<string, array{0: ?string, 1: int}> Ckey => its Discord id, and when that was asked. */
    private array $linked = [];

    /** @var \Closure(): int */
    private \Closure $clock;

    public function __construct(
        private readonly ArenaDesk $desk,
        private readonly SqliteStore $store,
        private readonly ?VerifierClient $verifier = null,
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn (): int => time();
    }

    /**
     * The record of a player id as the matches know it (`d:` and a Discord id, or a ckey).
     *
     * @return string|null Null for a guest.
     */
    public function idOf(string $playerId): ?string
    {
        if (preg_match('/\Ad:([0-9]{17,20})\z/', $playerId, $m) === 1) {
            return $m[1];
        }
        $ckey = VerifierClient::normalizeCkey($playerId);
        if (preg_match('/\A[a-z0-9]{1,64}\z/', $ckey) !== 1 || VerifierClient::isGuestCkey($ckey)) {
            return null;
        }
        $discord = $this->discordOf($ckey);
        if ($discord === null) {
            return "b.{$ckey}";
        }
        $this->desk->merge("b.{$ckey}", $discord);

        return $discord;
    }

    private function discordOf(string $ckey): ?string
    {
        $now = ($this->clock)();
        [$discord, $asked] = $this->linked[$ckey] ?? [null, 0];
        if ($discord !== null || $now - $asked < self::ASK_EVERY) {
            return $discord;
        }
        $account = $this->store->findAccountByIdentity('byond_ckey', $ckey);
        $discord = $account === null ? null : $this->store->identitiesForAccount($account)['discord'] ?? null;
        if ($discord === null && $this->verifier !== null) {
            try {
                $discord = $this->verifier->discordForCkey($ckey);
            } catch (\RuntimeException) {
                // No answer about the link: their own record does until there is one.
            }
        }
        $this->linked[$ckey] = [$discord, $now];

        return $discord;
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed> See {@see ArenaDesk::handle()}.
     */
    public function handle(string $playerId, string $name, array $request): array
    {
        $id = $this->idOf($playerId) ?? throw new \InvalidArgumentException('Guests have no collection. Sign in with your BYOND key or Discord to keep cards.');

        return $this->desk->handle($id, mb_substr($name !== '' ? $name : $playerId, 0, 40), $request);
    }

    /** @return array<string, mixed> See {@see ArenaDesk::seat()}. */
    public function seat(string $playerId): array
    {
        $id = $this->idOf($playerId);

        return $id === null ? [] : $this->desk->seat($id);
    }

    /** @return array{back: string|null, pictures: array<string, string>} See {@see ArenaDesk::looks()}; a guest has what everyone has. */
    public function looks(string $playerId): array
    {
        $id = $this->idOf($playerId);

        return $id === null ? ['back' => null, 'pictures' => []] : $this->desk->looks($id);
    }

    /** @return array{name: string, cards: list<array<string, mixed>>, deckName: string, life: int, back: string|null} */
    public function opponent(string $playerId, string $battle): array
    {
        $id = $this->idOf($playerId) ?? throw new \InvalidArgumentException('Guest accounts can play practice games only.');

        return $this->desk->opponent($id, $battle);
    }

    /** @return array<string, mixed>|null See {@see ArenaDesk::finished()}; null for a guest. */
    public function finished(string $playerId, ?bool $won, int $turn, ?string $battle): ?array
    {
        $id = $this->idOf($playerId);

        return $id === null ? null : $this->desk->finished($id, $won, $turn, $battle);
    }
}
