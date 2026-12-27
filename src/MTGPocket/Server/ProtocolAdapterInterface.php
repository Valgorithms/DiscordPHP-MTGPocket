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

use MTGPocket\Game\Game;

/**
 * Seam between `MatchRoomManager` and the rules engine protocol (`GameView`,
 * `GameEvent`, `GameCommandDispatcher`). Allows `mtgpocket-server` to run
 * independently today and snap straight into `MTGPocket\Game\Protocol\*`
 * once merged.
 */
interface ProtocolAdapterInterface
{
    /**
     * Produces a fog-of-war-safe `GameView` snapshot for `$seat` (or `null` for spectator).
     *
     * @return array<string, mixed>
     */
    public function viewForSeat(Game $game, ?int $seat, int $seq): array;

    /**
     * Dispatches an atomic `GameCommand` payload against `$game` for `$seat`
     * and returns any emitted `GameEvent` deltas.
     *
     * @param array<string, mixed> $command
     *
     * @return list<array<string, mixed>>
     */
    public function dispatch(Game $game, int $seat, array $command, int &$seq): array;
}
