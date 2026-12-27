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

namespace MTGPocket\Matches;

use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\OptionalChoices;
use MTGPocket\Game\Protocol\GameCommandDispatcher;

/**
 * What each control of a player's action panel does. A spell is cast in
 * steps (pick the card and how to play it, then X, then each target), so the picks so far are
 * kept on the match until the last one casts it. Abilities are activated
 * the same way (pick the ability, then each target), and so are targets
 * picked for a triggered ability. Attackers and blockers are picked first
 * and declared with a button. Land-entry life payments use the saved choice ID
 * so repeated or stale controls cannot pay twice. Sacrifice selections are
 * staged across pages and submitted through the engine's saved choice ID.
 *
 * Kept apart from Discord so the flow can be tested without it.
 *
 * @since 0.3.0
 */
final class PanelActions
{
    public function __construct(private readonly MatchService $matches)
    {
    }

    /**
     * Runs a panel action.
     *
     * @param string   $matchId
     * @param string   $playerId
     * @param string   $action   From the custom id: `keep`, `mull`, `bottom`, `play`, `x`, `tgt`, `ability`, `atgt`, `trig`, `cancel`, `pass`, `auto`, `atk`, `atkgo`, `noatk`, `blk`, `blkgo`, `noblk`, `disc`, `away`, `keepall`, `entrylife`, `fabricate`, `recover`, `madness`, the `may…` action of an {@see OptionalChoices} kind, `sacpick`, `sacpage`, `sacreset`, `sacgo` or `panel`.
     * @param string[] $args     The rest of the custom id.
     * @param string[] $values   What was picked, for select menus.
     *
     * @throws \InvalidArgumentException When the rules do not allow it; nothing changes.
     *
     * @return array{0: MatchRecord, 1: bool} The match, and whether the game changed (so the board should be shown again).
     */
    public function run(string $matchId, string $playerId, string $action, array $args = [], array $values = []): array
    {
        $ints = array_map('intval', $values);
        $act = fn (callable $do) => [$this->matches->act($matchId, $playerId, function (Game $game, int $seat, MatchRecord $match) use ($do, $playerId): void {
            $do($game, $seat, $match);
            unset($match->choices[$playerId]);
        }), true];
        $choose = fn (callable $change) => [$this->matches->choose($matchId, $playerId, $change), false];

        // Every "you may …" decision: the action names its kind; see OptionalChoices.
        if (($kind = OptionalChoices::kindForAction($action)) !== null) {
            return $act(fn (Game $game, int $seat) => $game->chooseOptional($seat, $kind, (int) ($args[0] ?? 0), $args[1] ?? ''));
        }

        $dispatch = fn (array $cmd) => $act(static function (Game $game, int $seat) use ($cmd): void {
            $res = GameCommandDispatcher::dispatch($game, $seat, $cmd);
            if (! $res['ok']) {
                throw new GameException((string) ($res['message'] ?? 'Illegal action.'));
            }
        });

        return match ($action) {
            'panel' => [$this->matches->find($matchId) ?? throw new \OutOfBoundsException('That match no longer exists.'), false],
            'keep' => $dispatch(['type' => 'keep']),
            'mull' => $dispatch(['type' => 'mulligan']),
            'companion' => $dispatch(['type' => 'reveal_companion', 'cardId' => (int) ($values[0] ?? 0)]),
            'bottom' => $dispatch(['type' => 'bottom', 'cardIds' => $ints]),
            'disc' => $dispatch(['type' => 'choose', 'kind' => 'discard', 'value' => $ints]),
            'nodisc' => $dispatch(['type' => 'choose', 'kind' => 'discard', 'value' => []]),
            'away' => $dispatch(['type' => 'choose', 'kind' => 'surveil', 'value' => $ints]),
            'keepall' => $dispatch(['type' => 'choose', 'kind' => 'surveil', 'value' => []]),
            'take' => $dispatch(['type' => 'choose', 'kind' => 'look', 'value' => $ints]),
            'takenone' => $dispatch(['type' => 'choose', 'kind' => 'look', 'value' => []]),
            'wardpay' => $act(fn (Game $game, int $seat) => $game->chooseWardPayment($seat, (int) ($args[0] ?? 0), $args[1] ?? '')),
            'trigorder' => $act(fn (Game $game, int $seat) => $game->chooseNextTrigger($seat, (int) ($args[0] ?? 0), (int) ($values[0] ?? 0))),
            'trigpage' => $this->triggerOrderPage($matchId, $playerId, (int) ($args[0] ?? 0), (int) ($args[1] ?? 0)),
            'damageorder' => $act(fn (Game $game, int $seat) => $game->chooseDamageOrder($seat, (int) ($args[0] ?? 0), $values[0] ?? '')),
            'entrylife' => $act(fn (Game $game, int $seat) => $game->chooseEntryLife($seat, (int) ($args[0] ?? 0), $args[1] ?? '')),
            'pick' => $act(fn (Game $game, int $seat) => $game->choosePick($seat, (int) ($args[0] ?? 0), $ints[0] ?? 0)),
            'word', 'named' => $act(fn (Game $game, int $seat) => $game->chooseWord($seat, (int) ($args[0] ?? 0), (string) ($values[0] ?? ''))),
            'picknone' => $act(fn (Game $game, int $seat) => $game->choosePick($seat, (int) ($args[0] ?? 0), null)),
            'pickpage' => $this->pickPage($matchId, $playerId, (int) ($args[0] ?? 0), (int) ($args[1] ?? 0)),
            'fabricate' => $act(fn (Game $game, int $seat) => $game->chooseFabricate($seat, (int) ($args[0] ?? 0), $args[1] ?? '')),
            'recover' => $act(fn (Game $game, int $seat) => $game->chooseRecover($seat, (int) ($args[0] ?? 0), $args[1] ?? '')),
            'madness' => ($args[1] ?? '') === 'decline'
                ? $act(fn (Game $game, int $seat) => $game->chooseMadness($seat, (int) ($args[0] ?? 0), 'decline'))
                : $this->madnessStart($matchId, $playerId, (int) ($args[0] ?? 0), (string) ($args[1] ?? '')),
            'sacgo' => $act(function (Game $game, int $seat, MatchRecord $match) use ($playerId, $args): void {
                $choiceId = (int) ($args[0] ?? 0);
                $picks = $match->choice($playerId)['sacrifice'] ?? [];
                $game->chooseSacrifice($seat, $choiceId, ($picks['id'] ?? null) === $choiceId ? $picks['selected'] : []);
            }),
            'sacpick', 'sacpage', 'sacreset' => $this->sacrificePanel($matchId, $playerId, $action, (int) ($args[0] ?? 0), (int) ($args[1] ?? 0), $ints),
            'mode' => $dispatch(['type' => 'choose', 'kind' => 'mode', 'value' => (int) ($values[0] ?? 0)]),
            'pass' => $dispatch(['type' => 'pass']),
            'auto' => [$this->matches->act($matchId, $playerId, fn (Game $game, int $seat) => $game->setAutoPass($seat, ! ($game->autoPass[$seat] ?? true)), true), false],
            'play' => $this->play($matchId, $playerId, ...array_pad(explode(':', (string) ($values[0] ?? '0'), 2), 2, '')),
            'x' => $this->castStep($matchId, $playerId, fn (array $cast) => ['x' => max(0, (int) ($values[0] ?? 0))] + $cast),
            'tgt' => $this->castStep($matchId, $playerId, fn (array $cast) => ['targets' => [...(array) ($cast['targets'] ?? []), (string) ($values[0] ?? '')]] + $cast),
            'abilityx' => $this->activateStep($matchId, $playerId, null, null, max(0, (int) ($values[0] ?? 0))),
            'ability' => $this->ability($matchId, $playerId, (string) ($values[0] ?? '')),
            'atgt' => $this->activateStep($matchId, $playerId, (string) ($values[0] ?? '')),
            'trig' => $this->triggerStep($matchId, $playerId, (string) ($values[0] ?? '')),
            'keeptargets' => $this->finish($matchId, $playerId, 'trigger', fn (Game $game, int $seat) => $game->keepTargets($seat)),
            'cancel' => $choose(fn (array $choice) => array_diff_key($choice, ['cast' => true, 'activate' => true, 'trigger' => true])),
            'atk' => $choose(fn (array $choice) => ['attack' => $ints] + $choice),
            'atkat' => $choose(fn (array $choice) => ['at' => [(int) ($args[0] ?? 0) => $ints] + (array) ($choice['at'] ?? [])] + $choice),
            'atkgo' => $act(function (Game $game, int $seat, MatchRecord $match) use ($playerId): void {
                $choice = $match->choice($playerId);
                $game->declareAttackers($seat, $ids = array_map('intval', (array) ($choice['attack'] ?? [])), self::attacksAt($game, $ids, (array) ($choice['at'] ?? [])));
            }),
            'noatk' => $act(fn (Game $game, int $seat) => $game->declareAttackers($seat, [])),
            'blk' => $choose(function (array $choice) use ($args, $ints) {
                $choice['blocks'] = (array) ($choice['blocks'] ?? []);
                $choice['blocks'][(int) ($args[0] ?? 0)] = $ints;

                return $choice;
            }),
            'blkgo' => $act(fn (Game $game, int $seat, MatchRecord $match) => $game->declareBlockers($seat, self::blocks($game, (array) ($match->choice($playerId)['blocks'] ?? [])))),
            'noblk' => $act(fn (Game $game, int $seat) => $game->declareBlockers($seat, [])),
            default => throw new \InvalidArgumentException('That button does nothing any more.'),
        };
    }

    /** Page navigation changes presentation only; every selected order identity is engine-owned. */
    private function triggerOrderPage(string $matchId, string $playerId, int $choiceId, int $page): array
    {
        return [$this->matches->act($matchId, $playerId, function (Game $game, int $seat, MatchRecord $match) use ($playerId, $choiceId, $page): void {
            $choice = $game->choiceAwaiting();
            if ($game->decision($seat) !== 'trigger_order' || ($choice['id'] ?? null) !== $choiceId) {
                throw new GameException('That trigger-order choice is no longer available to you.');
            }
            if ($page < 0 || $page > intdiv(count($choice['options']) - 1, 25)) {
                throw new GameException('That trigger-order page is unavailable.');
            }
            $match->choices[$playerId]['triggerOrder'] = ['id' => $choiceId, 'page' => $page];
        }), false];
    }

    /** Page navigation changes presentation only. */
    private function pickPage(string $matchId, string $playerId, int $choiceId, int $page): array
    {
        return [$this->matches->act($matchId, $playerId, function (Game $game, int $seat, MatchRecord $match) use ($playerId, $choiceId, $page): void {
            $choice = $game->choiceAwaiting();
            if ($game->decision($seat) !== 'pick' || ($choice['id'] ?? null) !== $choiceId) {
                throw new GameException('That choice is no longer available to you.');
            }
            if ($page < 0 || $page > intdiv(count($choice['cards']) - 1, 25)) {
                throw new GameException('That page is unavailable.');
            }
            $match->choices[$playerId]['pick'] = ['id' => $choiceId, 'page' => $page];
        }), false];
    }

    /** Stages paged selections; only sacgo submits the complete engine choice. */
    private function sacrificePanel(string $matchId, string $playerId, string $action, int $choiceId, int $page, array $ids): array
    {
        return [$this->matches->act($matchId, $playerId, function (Game $game, int $seat, MatchRecord $match) use ($playerId, $action, $choiceId, $page, $ids): void {
            $choice = $game->choiceAwaiting();
            if ($game->decision($seat) !== 'sacrifice' || ($choice['id'] ?? null) !== $choiceId) {
                throw new GameException('That sacrifice choice is no longer available to you.');
            }
            if ($page < 0 || $page > intdiv(count($choice['cards']) - 1, 25)) {
                throw new GameException('That sacrifice page is unavailable.');
            }
            $picks = $match->choice($playerId)['sacrifice'] ?? [];
            $selected = ($picks['id'] ?? null) === $choiceId ? $picks['selected'] : [];
            if ($action === 'sacpick') {
                $visible = array_slice($choice['cards'], $page * 25, 25);
                if (count(array_unique($ids)) !== count($ids) || array_diff($ids, $visible) !== []) {
                    throw new GameException('Choose only those on this page.');
                }
                $selected = array_values(array_merge(array_diff($selected, $visible), $ids));
                if (count($selected) > $choice['count']) {
                    throw new GameException("Choose at most {$choice['count']} in total.");
                }
            } elseif ($action === 'sacreset') {
                $selected = [];
                $page = 0;
            }
            $match->choices[$playerId]['sacrifice'] = ['id' => $choiceId, 'page' => $page, 'selected' => $selected];
        }), false];
    }

    /**
     * Picks a card to play and how (see {@see Game::plays()}), as
     * `id:how`: a land is played, a card cycled, and a spell cast at once
     * unless it needs X or targets.
     *
     * @param string $matchId
     * @param string $playerId
     * @param string $id
     * @param string $how
     *
     * @return array{0: MatchRecord, 1: bool}
     */
    private function madnessStart(string $matchId, string $playerId, int $choiceId, string $option): array
    {
        $match = $this->matches->find($matchId) ?? throw new \OutOfBoundsException('That match no longer exists.');
        $game = $match->game;
        $seat = $game->seatPlayedBy($playerId);
        $choice = $game->choiceAwaiting();
        if ($option !== 'accept' || $seat === null || ($choice['type'] ?? null) !== 'optional_madness'
            || ($choice['seat'] ?? null) !== $seat || ($choice['id'] ?? null) !== $choiceId || ! $game->canCastMadness($seat)) {
            throw new GameException('That Madness choice is no longer available or cannot be paid.');
        }
        $card = $game->objects[$choice['object']]->printed();
        $options = Game::castOptions('md');

        return $this->castStep($matchId, $playerId, fn () => ['id' => $choice['object'], 'how' => 'md', 'targets' => [], 'madnessChoiceId' => $choiceId]
            + (Game::castLeavesX($card, $options) ? [] : ['x' => 0]));
    }

    private function play(string $matchId, string $playerId, string $id, string $how): array
    {
        $id = (int) $id;
        $match = $this->matches->find($matchId) ?? throw new \OutOfBoundsException('That match no longer exists.');
        $card = ($match->game?->objects[$id] ?? throw new GameException('That card is not in your hand.'))->printed();
        $card = Game::faceOf($card, $how);
        $options = in_array($how, Game::SPECIAL_PLAYS, true) ? null : Game::castOptions($how);

        if ($options === null && Game::castLeavesX($card, $how)) {
            return $this->castStep($matchId, $playerId, fn () => ['id' => $id, 'how' => $how, 'targets' => []]);
        }
        if ($options !== null && ! $card->isLand() && (Game::castLeavesX($card, $options) || count(Game::castTargetKinds($card, $options, $match->game)) > 0)) {
            $seat = $match->game->seatPlayedBy($playerId);
            if ($seat === null || ! $match->game->canCast($seat, $id, $how)) {
                throw new GameException("You cannot cast {$card->name} that way now.");
            }

            return $this->castStep($matchId, $playerId, fn () => ['id' => $id, 'how' => $how, 'targets' => []] + (Game::castLeavesX($card, $options) ? [] : ['x' => 0]));
        }

        return [$this->matches->act($matchId, $playerId, function (Game $game, int $seat, MatchRecord $match) use ($id, $how, $card, $playerId): void {
            match (true) {
                $how === 'cycle' => $game->cycle($seat, $id),
                $how === 'unearth' => $game->unearth($seat, $id),
                $how === 'plot' => $game->plot($seat, $id),
                $how === 'transmute' => $game->transmute($seat, $id),
                $how === 'bloodrush' => $game->bloodrush($seat, $id),
                $how === 'foretell' => $game->foretell($seat, $id),
                $how === 'companion' => $game->takeCompanion($seat, $id),
                $how === 'eternalize', $how === 'embalm', $how === 'scavenge' => $game->embalm($seat, $id, $how),
                $how === 'suspend' => $game->suspend($seat, $id),
                $how === 'ninjutsu' => $game->ninjutsu($seat, $id),
                $how === 'regrow' => $game->regrow($seat, $id),
                $card->isLand() => $game->playLand($seat, $id, $how),
                default => $game->cast($seat, $id, 0, [], $how),
            };
            unset($match->choices[$playerId]);
        }), true];
    }

    /**
     * Records one more pick for the spell being cast, and casts it once
     * everything is picked.
     *
     * @param string                  $matchId
     * @param string                  $playerId
     * @param callable(array): array  $change   Gets the picks so far and returns them with the new one.
     *
     * @return array{0: MatchRecord, 1: bool}
     */
    private function castStep(string $matchId, string $playerId, callable $change): array
    {
        $game = $this->matches->find($matchId)?->game;
        $match = $this->matches->choose($matchId, $playerId, function (array $choice) use ($change, $game) {
            $choice['cast'] = $cast = $change((array) ($choice['cast'] ?? []));
            if (isset($cast['id'], $cast['x'], $game->objects[(int) $cast['id']]) && ! in_array($cast['how'] ?? '', Game::SPECIAL_PLAYS, true)) {
                $choice['cast']['targets'] = Game::castWithoutMore($game->objects[(int) $cast['id']]->printed(), (string) ($cast['how'] ?? ''), (int) $cast['x'], array_values($cast['targets'] ?? []));
            }

            return $choice;
        });
        $cast = $match->choice($playerId)['cast'];
        if (! isset($cast['id'])) {
            throw new GameException('Pick the spell to cast first.');
        }
        if (in_array($cast['how'] ?? '', Game::SPECIAL_PLAYS, true)) {
            // Cycling or suspend with an X.
            return ! isset($cast['x']) ? [$match, false] : $this->finish($matchId, $playerId, 'cast', fn (Game $game, int $seat) => $cast['how'] === 'cycle'
                ? $game->cycle($seat, (int) $cast['id'], (int) $cast['x']) : $game->suspend($seat, (int) $cast['id'], (int) $cast['x']));
        }
        $card = $match->game->objects[(int) $cast['id']]->printed();
        $options = Game::castOptions((string) ($cast['how'] ?? ''));
        if (! isset($cast['x']) || count($cast['targets']) < count(Game::castTargetKinds($card, $options, $match->game, (int) $cast['x']))) {
            return [$match, false];
        }

        try {
            return [$this->matches->act($matchId, $playerId, function (Game $game, int $seat, MatchRecord $match) use ($cast, $playerId): void {
                if (isset($cast['madnessChoiceId'])) {
                    if (($game->choiceAwaiting()['object'] ?? null) !== (int) $cast['id']) {
                        throw new GameException('That Madness choice is no longer available.');
                    }
                    $game->chooseMadness($seat, (int) $cast['madnessChoiceId'], 'accept', array_values($cast['targets']), (int) $cast['x']);
                } else {
                    $game->cast($seat, (int) $cast['id'], (int) $cast['x'], array_values($cast['targets']), (string) ($cast['how'] ?? ''));
                }
                unset($match->choices[$playerId]);
            }), true];
        } catch (\InvalidArgumentException $e) {
            // Start over on that spell rather than leave a bad pick in place.
            $this->matches->choose($matchId, $playerId, fn (array $choice) => array_diff_key($choice, ['cast' => true]));

            throw $e;
        }
    }

    /**
     * Picks an ability to activate, as `objectId.abilityIndex`: it is
     * activated at once unless it needs targets.
     *
     * @param string $matchId
     * @param string $playerId
     * @param string $value
     *
     * @return array{0: MatchRecord, 1: bool}
     */
    private function ability(string $matchId, string $playerId, string $value): array
    {
        [$id, $index] = array_map('intval', array_pad(explode('.', $value, 2), 2, '0'));
        $match = $this->matches->find($matchId) ?? throw new \OutOfBoundsException('That match no longer exists.');
        $seat = $match->game?->seatPlayedBy($playerId);
        if ($seat === null || ! $match->game->canActivate($seat, $id, $index)) {
            throw new GameException('You cannot activate that ability now.');
        }
        return $this->activateStep($matchId, $playerId, null, ['id' => $id, 'index' => $index, 'targets' => []]);
    }

    /**
     * Records one more pick for the ability being activated, its X or a
     * target, and activates it once everything is picked.
     *
     * @param string      $matchId
     * @param string      $playerId
     * @param string|null $target
     * @param array|null  $start    A new ability to start on.
     * @param int|null    $x
     *
     * @return array{0: MatchRecord, 1: bool}
     */
    private function activateStep(string $matchId, string $playerId, ?string $target, ?array $start = null, ?int $x = null): array
    {
        $game = $this->matches->find($matchId)?->game;
        $match = $this->matches->choose($matchId, $playerId, function (array $choice) use ($target, $start, $game, $x) {
            $activate = $start ?? (array) ($choice['activate'] ?? []);
            if ($x !== null) {
                $activate = ['x' => $x, 'targets' => []] + $activate;
            }
            if ($target !== null) {
                $activate['targets'] = isset($activate['id'], $game->objects[(int) $activate['id']])
                    ? $game->activateWithoutMore((int) $activate['id'], (int) $activate['index'], $activate['x'] ?? null, [...(array) ($activate['targets'] ?? []), $target]) : [];
            }
            $choice['activate'] = $activate;

            return $choice;
        });
        $activate = $match->choice($playerId)['activate'];
        if (! isset($activate['id'])) {
            throw new GameException('Pick the ability to activate first.');
        }
        [$id, $index] = [(int) $activate['id'], (int) $activate['index']];
        $seat = $match->game->seatPlayedBy($playerId);
        // What can't be activated is refused by the game, with its reason.
        if ($seat !== null && $match->game->canActivate($seat, $id, $index)
            && ($match->game->abilityLeavesX($id, $index) && ! isset($activate['x']) || count($activate['targets']) < count($match->game->abilityKinds($seat, $id, $index, $activate['x'] ?? null)))) {
            return [$match, false];
        }

        return $this->finish($matchId, $playerId, 'activate', fn (Game $game, int $seat) => $game->activate($seat, $id, $index, array_values($activate['targets']), $activate['x'] ?? null));
    }

    /**
     * Records one more target for the triggered ability waiting on them,
     * and puts it on the stack once every target is picked.
     *
     * @param string $matchId
     * @param string $playerId
     * @param string $target
     *
     * @return array{0: MatchRecord, 1: bool}
     */
    private function triggerStep(string $matchId, string $playerId, string $target): array
    {
        $game = $this->matches->find($matchId)?->game;
        $match = $this->matches->choose($matchId, $playerId, function (array $choice) use ($target, $game) {
            $choice['trigger'] = Game::withoutMore($game?->triggerAwaitingTargets()['effects'] ?? [], [...(array) ($choice['trigger'] ?? []), $target]);

            return $choice;
        });
        $trigger = $match->game?->triggerAwaitingTargets();
        if ($trigger === null || $match->game->seatPlayedBy($playerId) !== $match->game->choosesTargets($trigger)) {
            $this->matches->choose($matchId, $playerId, fn (array $choice) => array_diff_key($choice, ['trigger' => true]));

            throw new GameException('No ability of yours is waiting for targets.');
        }
        $targets = array_values((array) $match->choice($playerId)['trigger']);
        if (count($targets) < count($trigger['kinds'])) {
            return [$match, false];
        }

        return $this->finish($matchId, $playerId, 'trigger', fn (Game $game, int $seat) => $game->chooseTriggerTargets($seat, $targets));
    }

    /**
     * Does the action the picks were for; on failure the picks are
     * dropped, so the player starts that over rather than keep a bad pick.
     *
     * @param string   $matchId
     * @param string   $playerId
     * @param string   $key      The picks: `activate` or `trigger`.
     * @param callable $do
     *
     * @return array{0: MatchRecord, 1: bool}
     */
    private function finish(string $matchId, string $playerId, string $key, callable $do): array
    {
        try {
            return [$this->matches->act($matchId, $playerId, function (Game $game, int $seat, MatchRecord $match) use ($do, $playerId): void {
                $do($game, $seat);
                unset($match->choices[$playerId]);
            }), true];
        } catch (\InvalidArgumentException $e) {
            $this->matches->choose($matchId, $playerId, fn (array $choice) => array_diff_key($choice, [$key => true]));

            throw $e;
        }
    }

    /**
     * Picks per planeswalker or battle => which attacker attacks which.
     *
     * @param Game              $game
     * @param int[]             $ids   The attackers.
     * @param array<int, int[]> $picks
     *
     * @return array<int, int>
     */
    private static function attacksAt(Game $game, array $ids, array $picks): array
    {
        $at = [];
        foreach ($picks as $target => $attackers) {
            foreach (array_intersect(array_map('intval', (array) $attackers), $ids) as $attacker) {
                if (isset($at[$attacker])) {
                    throw new GameException(($game->objects[$attacker] ?? null)?->name().' can attack only one of them.');
                }
                $at[$attacker] = (int) $target;
            }
        }

        return $at;
    }

    /**
     * Picks per attacker => the block declaration, blocker => attacker.
     *
     * @param Game                    $game
     * @param array<int, int[]>       $picks
     *
     * @return array<int, int|int[]>
     */
    private static function blocks(Game $game, array $picks): array
    {
        $blocks = [];
        foreach ($picks as $attacker => $blockers) {
            foreach ((array) $blockers as $blocker) {
                $blocker = (int) $blocker;
                if (isset($blocks[$blocker])) {
                    // `can block an additional creature each combat`: Game::declareBlockers() checks it.
                    if (! isset($game->objects[$blocker]) || $game->mostBlocks($game->objects[$blocker]) < 2) {
                        throw new GameException(($game->objects[$blocker] ?? null)?->name().' can block only one attacker.');
                    }
                    $blocks[$blocker] = [...(array) $blocks[$blocker], (int) $attacker];

                    continue;
                }
                $blocks[$blocker] = (int) $attacker;
            }
        }

        return $blocks;
    }
}
