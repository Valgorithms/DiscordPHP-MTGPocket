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
use MTGPocket\Game\GameException;

/**
 * Reads what a player clicks on a screen as a command of
 * {@see \MTGPocket\Game\Protocol\GameCommandDispatcher}.
 *
 * A click names a card or answers the question of {@see PromptView}; what a
 * spell or ability still needs (X, one target after another) is kept as
 * `$begun` until it is complete, just as the Discord panel does. The commands:
 *  - `play {cardId, how}`      one of the view's `legalActions.plays`
 *  - `use {objectId, index}`   one of the view's `legalActions.abilities`
 *  - `answer {promptId, values}` what is picked, or the value of a button
 *  - `cancel`                  calls off what was begun
 * Anything else is a command of the dispatcher and is passed on as it is.
 */
final class PlayerMoves
{
    /**
     * @param Game       $game
     * @param int        $seat
     * @param array      $command
     * @param array|null $begun   What was begun; changed to what is still to be answered.
     *
     * @throws StaleCommand  When the answer is for a question that is no longer asked.
     * @throws GameException
     *
     * @return array|null A command for the dispatcher, or null when nothing changes in the game yet.
     */
    public static function read(Game $game, int $seat, array $command, ?array &$begun): ?array
    {
        $type = $command['type'] ?? null;
        if ($type === 'cancel') {
            $begun = null;

            return null;
        }
        if ($type === 'play') {
            return self::play($game, $seat, self::int($command, 'cardId'), self::string($command, 'how'), $begun);
        }
        if ($type === 'use') {
            return self::activate($game, $seat, self::int($command, 'objectId'), self::int($command, 'index'), $begun);
        }
        if ($type !== 'answer') {
            $begun = null;

            return $command;
        }

        $decision = $game->decision($seat);
        if ($decision === null) {
            throw new GameException('You have nothing to decide right now.');
        }
        if (isset($command['promptId']) && $command['promptId'] !== PromptView::id($game, $seat, $decision, $begun)) {
            throw new StaleCommand('That question was already answered.');
        }
        $values = $command['values'] ?? [];
        if (! is_array($values)) {
            throw new GameException('Choose one of the options.');
        }

        return self::answer($game, $seat, $decision, array_values(array_filter($values, is_scalar(...))), $values, $begun);
    }

    /** Whether what was begun is still for the decision at hand. */
    public static function stillAsked(Game $game, int $seat, ?array $begun): bool
    {
        return match ($begun['do'] ?? null) {
            'cast' => $game->decision($seat) === (isset($begun['madness']) ? 'optional_madness' : 'priority') && isset($game->objects[(int) $begun['id']]),
            'activate' => $game->decision($seat) === 'priority' && $game->canActivate($seat, (int) $begun['id'], (int) $begun['index']),
            'trigger' => $game->decision($seat) === 'trigger',
            default => false,
        };
    }

    private static function play(Game $game, int $seat, int $id, string $how, ?array &$begun): ?array
    {
        $begun = null;
        if (array_filter($game->decision($seat) === 'priority' ? $game->plays($seat) : [], fn (array $play) => $play['id'] === $id && $play['how'] === $how) === []) {
            throw new GameException('You cannot play that card now.');
        }
        $card = Game::faceOf($game->objects[$id]->printed(), $how);
        if (in_array($how, Game::SPECIAL_PLAYS, true)) {
            if (! Game::castLeavesX($card, $how)) {
                return ['type' => 'special_play', 'kind' => $how, 'cardId' => $id];
            }
            $begun = ['do' => 'cast', 'id' => $id, 'how' => $how, 'targets' => []];

            return null;
        }
        if ($card->isLand()) {
            return ['type' => 'play_land', 'cardId' => $id, 'how' => $how];
        }

        return self::goOnCasting($game, ['do' => 'cast', 'id' => $id, 'how' => $how, 'targets' => []] + (Game::castLeavesX($card, $how) ? [] : ['x' => 0]), $begun);
    }

    private static function activate(Game $game, int $seat, int $id, int $index, ?array &$begun): ?array
    {
        $begun = null;
        if ($game->decision($seat) !== 'priority' || ! $game->canActivate($seat, $id, $index)) {
            throw new GameException('You cannot use that ability now.');
        }

        return self::goOnActivating($game, $seat, ['do' => 'activate', 'id' => $id, 'index' => $index, 'targets' => []], $begun);
    }

    /** @param list<scalar> $values What was picked, without `$raw`'s keys. */
    private static function answer(Game $game, int $seat, string $decision, array $values, array $raw, ?array &$begun): ?array
    {
        $doing = $begun['do'] ?? null;
        if ($doing === 'cast' || $doing === 'activate') {
            $next = self::withAnswer($begun, self::one($values));

            return $doing === 'cast' ? self::goOnCasting($game, $next, $begun) : self::goOnActivating($game, $seat, $next, $begun);
        }

        $choice = $game->choiceAwaiting() ?? [];
        $button = is_string($values[0] ?? null) && str_starts_with($values[0], '#') ? $values[0] : null;
        $picked = $button === null ? $values : [];
        $choose = fn (mixed $value): array => ['type' => 'choose', 'kind' => $decision, 'choiceId' => $choice['id'] ?? 0, 'value' => $value];

        return match ($decision) {
            'mulligan' => match (true) {
                $button === PromptView::KEEP => ['type' => 'keep'],
                $button === PromptView::MULLIGAN => ['type' => 'mulligan'],
                str_starts_with((string) ($values[0] ?? ''), 'companion:') => ['type' => 'reveal_companion', 'cardId' => (int) substr((string) $values[0], strlen('companion:'))],
                default => throw new GameException('Keep this hand, or draw a new one.'),
            },
            'bottom' => ['type' => 'bottom', 'cardIds' => $picked],
            'trigger' => $button === PromptView::KEEP_TARGETS ? ['type' => 'keep_targets'] : self::goOnTargeting($game, self::one($values), $begun),
            'discard', 'scry', 'surveil', 'look', 'sacrifice' => $choose($picked),
            'pick', 'soulbond_pair' => $choose($button === PromptView::NONE ? null : (int) self::one($picked)),
            'optional_madness' => (string) self::one($values) === 'accept' ? self::beginMadness($game, $seat, $choice, $begun) : $choose('decline'),
            'combat_damage' => $choose(array_map(intval(...), array_filter($raw, is_scalar(...)))),
            'mode', 'trigger_order', 'legend_rule' => $choose((int) self::one($values)),
            'priority', 'attack', 'block' => throw new GameException('There is no question to answer now.'),
            default => $choose((string) self::one($values)),
        };
    }

    private static function beginMadness(Game $game, int $seat, array $choice, ?array &$begun): ?array
    {
        if (! $game->canCastMadness($seat)) {
            throw new GameException('You cannot cast that card now.');
        }
        $id = (int) $choice['object'];

        return self::goOnCasting($game, ['do' => 'cast', 'id' => $id, 'how' => 'md', 'targets' => [], 'madness' => (int) $choice['id']]
            + (Game::castLeavesX($game->objects[$id]->printed(), 'md') ? [] : ['x' => 0]), $begun);
    }

    private static function goOnCasting(Game $game, array $cast, ?array &$begun): ?array
    {
        $begun = $cast;
        if (! isset($cast['x'])) {
            return null;
        }
        [$id, $how, $x] = [(int) $cast['id'], (string) $cast['how'], (int) $cast['x']];
        if (in_array($how, Game::SPECIAL_PLAYS, true)) {
            $begun = null;

            return ['type' => 'special_play', 'kind' => $how, 'cardId' => $id, 'x' => $x];
        }
        $card = ($game->objects[$id] ?? throw new GameException('That card is no longer there.'))->printed();
        $begun['targets'] = $targets = array_values(Game::castWithoutMore($card, $how, $x, array_values($cast['targets'])));
        if (count($targets) < count(Game::castTargetKinds($card, $how, $game, $x))) {
            return null;
        }
        $begun = null;

        return isset($cast['madness'])
            ? ['type' => 'choose', 'kind' => 'optional_madness', 'choiceId' => $cast['madness'], 'value' => 'accept', 'targets' => $targets, 'x' => $x]
            : ['type' => 'cast', 'cardId' => $id, 'how' => $how, 'x' => $x, 'targets' => $targets];
    }

    private static function goOnActivating(Game $game, int $seat, array $activate, ?array &$begun): ?array
    {
        [$id, $index, $x] = [(int) $activate['id'], (int) $activate['index'], $activate['x'] ?? null];
        $begun = $activate;
        if ($x === null && $game->abilityLeavesX($id, $index)) {
            return null;
        }
        if ($activate['targets'] !== []) {
            $begun['targets'] = array_values($game->activateWithoutMore($id, $index, $x, array_values($activate['targets'])));
        }
        $targets = $begun['targets'];
        if (count($targets) < count($game->abilityKinds($seat, $id, $index, $x))) {
            return null;
        }
        $begun = null;

        return ['type' => 'activate', 'objectId' => $id, 'index' => $index, 'targets' => $targets] + ($x === null ? [] : ['x' => $x]);
    }

    private static function goOnTargeting(Game $game, int|string $target, ?array &$begun): ?array
    {
        $trigger = $game->triggerAwaitingTargets() ?? throw new GameException('No ability of yours is waiting for targets.');
        $targets = array_values(Game::withoutMore($trigger['effects'], [...(array) ($begun['targets'] ?? []), (string) $target]));
        if (count($targets) < count($trigger['kinds'])) {
            $begun = ['do' => 'trigger', 'targets' => $targets];

            return null;
        }
        $begun = null;

        return ['type' => 'choose_trigger_targets', 'targets' => $targets];
    }

    private static function withAnswer(array $begun, int|string $value): array
    {
        if (! isset($begun['x']) && is_numeric($value)) {
            return ['x' => max(0, (int) $value)] + $begun;
        }

        return ['targets' => [...$begun['targets'], (string) $value]] + $begun;
    }

    /** @param list<scalar> $values */
    private static function one(array $values): int|string
    {
        $value = $values[0] ?? null;

        return count($values) === 1 && (is_int($value) || is_string($value)) ? $value : throw new GameException('Choose one of the options.');
    }

    private static function int(array $command, string $key): int
    {
        return is_int($command[$key] ?? null) ? $command[$key] : throw new GameException('That move names no card.');
    }

    private static function string(array $command, string $key): string
    {
        $value = $command[$key] ?? '';

        return is_string($value) ? $value : throw new GameException('That is no way to play a card.');
    }
}
