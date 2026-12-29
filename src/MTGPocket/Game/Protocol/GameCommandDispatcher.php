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

namespace MTGPocket\Game\Protocol;

use MTGPocket\Game\CostQuestion;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\OptionalChoices;
use MTGPocket\Game\Transactions\CastingSession;

/**
 * Atomic command dispatcher for {@see Game}, shared by Browser, Civ13 BYOND
 * WebView2, and Discord adapters.
 *
 * Enforces optimistic concurrency via `expectedSeq`, validates and executes
 * one atomic rules action, and returns `{ok, seq, events, rawEvents, view}`
 * (or a structured `CONFLICT` / `ILLEGAL_ACTION` / `INVALID_COMMAND` error).
 *
 * A command that pays for something may carry `gives`: the ids of what is
 * sacrificed, discarded, exiled, … for it, and the ways to pay that were
 * chosen. {@see self::whatToGive()} says what there is to choose.
 *
 * @since 0.9.0
 */
final class GameCommandDispatcher
{
    /** @var array<string, CastingSession> Active CR 601.2g casting sessions keyed by "{matchKey}:{seat}". */
    private static array $castingSessions = [];

    /**
     * Clears stored transactional casting sessions (for a single match or all).
     */
    public static function clearCastingSessions(?string $matchKey = null): void
    {
        if ($matchKey === null) {
            self::$castingSessions = [];

            return;
        }
        $prefix = $matchKey.':';
        foreach (array_keys(self::$castingSessions) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset(self::$castingSessions[$key]);
            }
        }
    }

    /**
     * Dispatches one atomic command for `$seat`.
     *
     * @param Game                 $game
     * @param int                  $seat
     * @param array<string, mixed> $cmd     Must contain `type`; may contain `expectedSeq`.
     * @param string               $matchId
     *
     * @return array<string, mixed>
     */
    public static function dispatch(Game $game, int $seat, array $cmd, string $matchId = ''): array
    {
        if (! isset($game->players[$seat])) {
            return self::error($game, null, 'INVALID_SEAT', 'Unknown player seat.', $matchId);
        }

        if (array_key_exists('expectedSeq', $cmd) && $cmd['expectedSeq'] !== null) {
            if (! is_int($cmd['expectedSeq']) || $cmd['expectedSeq'] !== $game->eventSeq) {
                return self::error(
                    $game,
                    $seat,
                    'CONFLICT',
                    'Stale game state; resync required.',
                    $matchId,
                );
            }
        }

        $type = $cmd['type'] ?? null;
        if (! is_string($type) || $type === '') {
            return self::error($game, $seat, 'INVALID_COMMAND', 'Command type is required.', $matchId);
        }

        if (in_array($type, ['begin_cast', 'cast_mana_ability', 'commit_cast', 'cancel_cast'], true)) {
            return self::dispatchCastingTransaction($game, $seat, $type, $cmd, $matchId);
        }

        $wasEnabled = $game->eventsEnabled();
        if (! $wasEnabled) {
            $game->enableEvents(true);
        }
        // Flush any stale events emitted before this command began.
        $game->drainEvents();

        $choiceBefore = $game->choiceAwaiting();

        try {
            $game->giving($seat, self::gives($cmd), fn (Game $of) => self::execute($of, $seat, $type, $cmd));
        } catch (GameException $e) {
            $game->drainEvents();
            if (! $wasEnabled) {
                $game->enableEvents(false);
            }

            return self::error($game, $seat, 'ILLEGAL_ACTION', $e->getMessage(), $matchId);
        } catch (\InvalidArgumentException $e) {
            $game->drainEvents();
            if (! $wasEnabled) {
                $game->enableEvents(false);
            }

            return self::error($game, $seat, 'INVALID_COMMAND', $e->getMessage(), $matchId);
        }

        $choiceAfter = $game->choiceAwaiting();
        $rawEvents = $game->drainEvents();

        // Emit choice lifecycle transitions if pendingChoice changed during execution.
        if ($choiceBefore !== null && ($choiceAfter === null || ($choiceAfter['id'] ?? null) !== ($choiceBefore['id'] ?? null))) {
            $game->eventSeq++;
            $rawEvents[] = [
                'seq' => $game->eventSeq,
                'turn' => $game->stage === Game::MULLIGAN ? 0 : $game->turn,
                'step' => $game->stage === Game::MULLIGAN ? 'mulligan' : $game->step->value,
                'type' => GameEvent::CHOICE_RESOLVED,
                'visibility' => GameEvent::PUBLIC,
                'data' => [
                    'choiceId' => $choiceBefore['id'] ?? null,
                    'type' => (string) ($choiceBefore['type'] ?? ''),
                    'seat' => (int) ($choiceBefore['seat'] ?? -1),
                ],
            ];
        }
        if ($choiceAfter !== null && ($choiceBefore === null || ($choiceAfter['id'] ?? null) !== ($choiceBefore['id'] ?? null))) {
            $game->eventSeq++;
            $rawEvents[] = [
                'seq' => $game->eventSeq,
                'turn' => $game->stage === Game::MULLIGAN ? 0 : $game->turn,
                'step' => $game->stage === Game::MULLIGAN ? 'mulligan' : $game->step->value,
                'type' => GameEvent::CHOICE_OPENED,
                'visibility' => GameEvent::PUBLIC,
                'data' => [
                    'choiceId' => $choiceAfter['id'] ?? null,
                    'type' => (string) ($choiceAfter['type'] ?? ''),
                    'seat' => (int) ($choiceAfter['seat'] ?? -1),
                ],
            ];
        }

        if (! $wasEnabled) {
            $game->enableEvents(false);
        }

        return [
            'ok' => true,
            'seq' => $game->eventSeq,
            'events' => GameEvent::redactForSeat($rawEvents, $seat),
            'rawEvents' => $rawEvents,
            'view' => GameView::forSeat($game, $seat, $matchId),
        ];
    }

    /**
     * What a player still has to choose to pay for a command, beyond its
     * `gives`; null when that is nothing. The game is left as it is.
     *
     * @param Game                 $game
     * @param int                  $seat
     * @param array<string, mixed> $cmd
     *
     * @throws GameException When the command can't be done, or not paid with those.
     *
     * @return CostQuestion|null
     */
    public static function whatToGive(Game $game, int $seat, array $cmd): ?CostQuestion
    {
        return $game->whatToGive($seat, self::gives($cmd), fn (Game $of) => self::execute($of, $seat, (string) ($cmd['type'] ?? ''), $cmd));
    }

    /** @return list<int|string> */
    private static function gives(array $cmd): array
    {
        $gives = $cmd['gives'] ?? [];
        if (! is_array($gives) || count($gives) > 256 || array_filter($gives, fn (mixed $one) => ! is_int($one) && ! (is_string($one) && strlen($one) <= 64)) !== []) {
            throw new GameException('That is nothing you can give up.');
        }

        return array_values($gives);
    }

    /**
     * Handles CR 601.2 / CR 734 transactional casting commands (`begin_cast`,
     * `cast_mana_ability`, `commit_cast`, `cancel_cast`).
     *
     * @param array<string, mixed> $cmd
     *
     * @return array<string, mixed>
     */
    private static function dispatchCastingTransaction(Game $game, int $seat, string $type, array $cmd, string $matchId): array
    {
        $matchKey = $matchId !== '' ? $matchId : $game->id;
        $sessionKey = "{$matchKey}:{$seat}";

        try {
            if ($type === 'begin_cast') {
                if (isset(self::$castingSessions[$sessionKey])) {
                    throw new GameException('A casting session is already open for this seat.');
                }
                $cardId = self::requireInt($cmd, 'cardId');
                $how = is_array($cmd['how'] ?? null) ? $cmd['how'] : (string) ($cmd['how'] ?? '');
                $session = CastingSession::announce($game, $seat, $cardId, $how);
                if (isset($cmd['modes']) || isset($cmd['x'])) {
                    $session->chooseModes(self::intList($cmd['modes'] ?? []), (int) ($cmd['x'] ?? 0));
                }
                if (isset($cmd['targets'])) {
                    $session->chooseTargets(self::stringList($cmd['targets']));
                }
                $session->openManaWindow();
                self::$castingSessions[$sessionKey] = $session;
                $game->eventSeq++;

                return [
                    'ok' => true,
                    'seq' => $game->eventSeq,
                    'castingSession' => $session->summary(),
                    'events' => [],
                    'rawEvents' => [],
                    'view' => GameView::forSeat($game, $seat, $matchId),
                ];
            }

            $session = self::$castingSessions[$sessionKey] ?? null;
            if ($session === null) {
                return self::error($game, $seat, 'ILLEGAL_ACTION', 'No open casting session for this seat.', $matchId);
            }

            if ($type === 'cast_mana_ability') {
                $objectId = self::requireInt($cmd, 'objectId');
                $abilityIndex = isset($cmd['abilityIndex']) ? (int) $cmd['abilityIndex'] : null;
                $color = isset($cmd['color']) && is_string($cmd['color']) ? $cmd['color'] : null;
                $session->activateManaAbility($objectId, $abilityIndex, $color);
                $game->eventSeq++;

                return [
                    'ok' => true,
                    'seq' => $game->eventSeq,
                    'castingSession' => $session->summary(),
                    'events' => [],
                    'rawEvents' => [],
                    'view' => GameView::forSeat($game, $seat, $matchId),
                ];
            }

            if ($type === 'cancel_cast') {
                unset(self::$castingSessions[$sessionKey]);
                $rolledBack = $session->cancel((string) ($cmd['reason'] ?? 'Cancelled by player.'));
                $rolledBack->eventSeq = $game->eventSeq + 1;

                return [
                    'ok' => true,
                    'rolledBack' => true,
                    'seq' => $rolledBack->eventSeq,
                    'game' => $rolledBack,
                    'castingSession' => $session->summary(),
                    'events' => [],
                    'rawEvents' => [],
                    'view' => GameView::forSeat($rolledBack, $seat, $matchId),
                ];
            }

            // commit_cast
            unset(self::$castingSessions[$sessionKey]);
            $wasEnabled = $game->eventsEnabled();
            if (! $wasEnabled) {
                $game->enableEvents(true);
            }
            $game->drainEvents();

            $committed = $session->payAndCommit();
            if (! $committed) {
                $rolledBack = $session->game();
                $rolledBack->eventSeq = $game->eventSeq + 1;

                return [
                    'ok' => false,
                    'error' => 'CAST_ROLLED_BACK',
                    'rolledBack' => true,
                    'message' => $session->rollbackReason() ?? 'Spell cast rolled back (CR 734).',
                    'seq' => $rolledBack->eventSeq,
                    'game' => $rolledBack,
                    'castingSession' => $session->summary(),
                    'events' => [],
                    'rawEvents' => [],
                    'view' => GameView::forSeat($rolledBack, $seat, $matchId),
                ];
            }

            $rawEvents = $game->drainEvents();
            if (! $wasEnabled) {
                $game->enableEvents(false);
            }

            return [
                'ok' => true,
                'committed' => true,
                'seq' => $game->eventSeq,
                'castingSession' => $session->summary(),
                'events' => GameEvent::redactForSeat($rawEvents, $seat),
                'rawEvents' => $rawEvents,
                'view' => GameView::forSeat($game, $seat, $matchId),
            ];
        } catch (GameException $e) {
            return self::error($game, $seat, 'ILLEGAL_ACTION', $e->getMessage(), $matchId);
        } catch (\InvalidArgumentException $e) {
            return self::error($game, $seat, 'INVALID_COMMAND', $e->getMessage(), $matchId);
        }
    }

    /**
     * @param array<string, mixed> $cmd
     */
    private static function execute(Game $game, int $seat, string $type, array $cmd): void
    {
        // Whoever does something themselves no longer waits.
        if (! in_array($type, ['pass_until', 'set_auto_pass'], true)) {
            $game->stopPassing($seat);
        }
        match ($type) {
            'keep' => $game->keep($seat),
            'mulligan' => $game->mulligan($seat),
            'bottom' => $game->bottom($seat, self::intList($cmd['cardIds'] ?? [])),
            'reveal_companion' => $game->revealCompanion($seat, self::requireInt($cmd, 'cardId')),
            'play_land' => $game->playLand($seat, self::requireInt($cmd, 'cardId'), (string) ($cmd['how'] ?? '')),
            'cast' => $game->cast(
                $seat,
                self::requireInt($cmd, 'cardId'),
                (int) ($cmd['x'] ?? 0),
                self::stringList($cmd['targets'] ?? []),
                is_array($cmd['how'] ?? null) ? $cmd['how'] : (string) ($cmd['how'] ?? ''),
            ),
            'special_play' => self::executeSpecialPlay($game, $seat, $cmd),
            'activate' => $game->activate(
                $seat,
                self::requireInt($cmd, 'objectId'),
                self::requireInt($cmd, 'index'),
                self::stringList($cmd['targets'] ?? []),
                isset($cmd['x']) ? (int) $cmd['x'] : null,
            ),
            'declare_attackers' => $game->declareAttackers(
                $seat,
                self::intList($cmd['attackerIds'] ?? []),
                self::attackMap($cmd['targets'] ?? []),
            ),
            'declare_blockers' => $game->declareBlockers(
                $seat,
                self::blockerMap($cmd['blocks'] ?? []),
            ),
            'assign_combat_damage' => $game->assignCombatDamage(
                $seat,
                (int) ($cmd['choiceId'] ?? ($game->choiceAwaiting()['id'] ?? 0)),
                self::damageMap($cmd['distribution'] ?? ($cmd['value'] ?? [])),
            ),
            'choose_trigger_targets' => $game->chooseTriggerTargets($seat, self::stringList($cmd['targets'] ?? [])),
            'keep_targets' => $game->keepTargets($seat),
            'choose' => self::executeChoice($game, $seat, $cmd),
            'pass' => $game->pass($seat),
            'pass_until' => $game->passUntilSomethingHappens($seat),
            'stop_passing' => $game->stopPassing($seat),
            'set_auto_pass' => $game->setAutoPass($seat, (bool) ($cmd['autoPass'] ?? true)),
            'concede' => $game->concede($seat),
            default => throw new \InvalidArgumentException("Unknown command type '{$type}'."),
        };
    }

    /**
     * @param array<string, mixed> $cmd
     */
    private static function executeSpecialPlay(Game $game, int $seat, array $cmd): void
    {
        $kind = (string) ($cmd['kind'] ?? '');
        $cardId = self::requireInt($cmd, 'cardId');
        $x = isset($cmd['x']) ? (int) $cmd['x'] : null;

        match ($kind) {
            'cycle' => $game->cycle($seat, $cardId, $x),
            'unearth' => $game->unearth($seat, $cardId),
            'plot' => $game->plot($seat, $cardId),
            'foretell' => $game->foretell($seat, $cardId),
            'transmute' => $game->transmute($seat, $cardId),
            'bloodrush' => $game->bloodrush($seat, $cardId),
            'ninjutsu' => $game->ninjutsu($seat, $cardId, isset($cmd['returnedId']) ? (int) $cmd['returnedId'] : null),
            'suspend' => $game->suspend($seat, $cardId, $x),
            'regrow' => $game->regrow($seat, $cardId),
            'embalm', 'eternalize', 'scavenge' => $game->embalm($seat, $cardId, (string) ($cmd['way'] ?? $kind)),
            'companion' => $game->takeCompanion($seat, $cardId),
            default => throw new \InvalidArgumentException("Unknown special_play kind '{$kind}'."),
        };
    }

    /**
     * Unified router for every `pendingChoice` type (plus cleanup discard).
     *
     * @param array<string, mixed> $cmd
     */
    private static function executeChoice(Game $game, int $seat, array $cmd): void
    {
        $kind = (string) ($cmd['kind'] ?? ($game->choiceAwaiting()['type'] ?? ''));
        $choiceId = (int) ($cmd['choiceId'] ?? ($game->choiceAwaiting()['id'] ?? 0));
        $value = $cmd['value'] ?? null;

        if (OptionalChoices::has($kind)) {
            $game->chooseOptional($seat, $kind, $choiceId, (string) $value);

            return;
        }

        match ($kind) {
            'entry_life' => $game->chooseEntryLife($seat, $choiceId, (string) $value),
            'fabricate' => $game->chooseFabricate($seat, $choiceId, (string) $value),
            'mode' => $game->chooseMode($seat, (int) $value),
            'discard' => $game->discard($seat, self::intList($value ?? [])),
            'surveil', 'scry' => $game->arrange($seat, self::intList($value ?? [])),
            'look' => $game->take($seat, self::intList($value ?? [])),
            'pick' => $game->choosePick($seat, $choiceId, $value === null ? null : (int) $value),
            'word' => $game->chooseWord($seat, $choiceId, (string) $value),
            'sacrifice' => $game->chooseSacrifice($seat, $choiceId, self::intList($value ?? [])),
            'damage_order' => $game->chooseDamageOrder($seat, $choiceId, (string) $value),
            'combat_damage' => $game->assignCombatDamage($seat, $choiceId, self::damageMap($value ?? ($cmd['distribution'] ?? []))),
            'legend_rule' => $game->chooseLegend($seat, $choiceId, (int) $value),
            'commander_return' => $game->chooseCommanderReturn($seat, $choiceId, (string) $value),
            'replacement_order' => $game->chooseReplacementOrder($seat, $choiceId, (string) $value),
            'pact_payment' => $game->choosePactPayment($seat, $choiceId, (string) $value),
            'soulbond_pair' => $game->chooseSoulbond($seat, $choiceId, $value === null ? null : (int) $value),
            'trigger_order' => $game->chooseNextTrigger($seat, $choiceId, (int) $value),
            'ward_payment' => $game->chooseWardPayment($seat, $choiceId, (string) $value),
            'optional_recover' => $game->chooseRecover($seat, $choiceId, (string) $value),
            'optional_madness' => $game->chooseMadness(
                $seat,
                $choiceId,
                (string) $value,
                self::stringList($cmd['targets'] ?? []),
                (int) ($cmd['x'] ?? 0),
            ),
            default => throw new \InvalidArgumentException("Unknown choice kind '{$kind}'."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function error(Game $game, ?int $seat, string $code, string $message, string $matchId): array
    {
        return [
            'ok' => false,
            'error' => $code,
            'message' => $message,
            'seq' => $game->eventSeq,
            'events' => [],
            'rawEvents' => [],
            'view' => GameView::forSeat($game, $seat, $matchId),
        ];
    }

    /**
     * @param array<string, mixed> $cmd
     */
    private static function requireInt(array $cmd, string $key): int
    {
        if (! isset($cmd[$key]) || ! is_int($cmd[$key])) {
            throw new \InvalidArgumentException("Command field '{$key}' must be an integer.");
        }

        return $cmd[$key];
    }

    /**
     * @param mixed $values
     *
     * @return int[]
     */
    private static function intList(mixed $values): array
    {
        if (! is_array($values)) {
            throw new \InvalidArgumentException('Expected a list of integers.');
        }

        return array_values(array_map('intval', $values));
    }

    /**
     * @param mixed $values
     *
     * @return string[]
     */
    private static function stringList(mixed $values): array
    {
        if (! is_array($values)) {
            throw new \InvalidArgumentException('Expected a list of strings.');
        }

        return array_values(array_map('strval', $values));
    }

    /**
     * Which attacker attacks which planeswalker or battle. A target is an object id,
     * or `o:ID` or `o:ID:INCARNATION` as views write it; `p:SEAT` is the player, who is
     * attacked by every creature not named here.
     *
     * @param mixed $values
     *
     * @return array<int, int>
     */
    private static function attackMap(mixed $values): array
    {
        if (! is_array($values)) {
            throw new \InvalidArgumentException('Expected an attacker target map.');
        }
        $out = [];
        foreach ($values as $attacker => $target) {
            if (is_string($target) && preg_match('/^(?:o:)?(\d+)(?::\d+)?$/', $target, $m) === 1) {
                $target = (int) $m[1];
            }
            if (is_int($target)) {
                $out[(int) $attacker] = $target;
            } elseif (! is_string($target) || ! str_starts_with($target, 'p:')) {
                throw new \InvalidArgumentException('That cannot be attacked.');
            }
        }

        return $out;
    }

    /**
     * @param mixed $values
     *
     * @return array<int, int|int[]>
     */
    private static function blockerMap(mixed $values): array
    {
        if (! is_array($values)) {
            throw new \InvalidArgumentException('Expected a blocker assignment map.');
        }
        $out = [];
        foreach ($values as $blockerId => $attackers) {
            if (is_array($attackers)) {
                $ids = array_values(array_map('intval', $attackers));
                if ($ids !== []) {
                    $out[(int) $blockerId] = count($ids) === 1 ? $ids[0] : $ids;
                }
            } else {
                $out[(int) $blockerId] = (int) $attackers;
            }
        }

        return $out;
    }

    /**
     * @param mixed $values
     *
     * @return array<string, int>
     */
    private static function damageMap(mixed $values): array
    {
        if (! is_array($values)) {
            throw new \InvalidArgumentException('Expected a combat damage distribution map.');
        }
        $out = [];
        foreach ($values as $target => $amount) {
            if (! is_int($amount)) {
                throw new \InvalidArgumentException('Combat damage amounts must be integers.');
            }
            $out[(string) $target] = $amount;
        }

        return $out;
    }
}
