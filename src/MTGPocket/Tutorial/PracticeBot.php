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

namespace MTGPocket\Tutorial;

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Mana\ManaCost;
use MTGPocket\Game\OptionalChoices;
use MTGPocket\Game\Step;

/**
 * The opponent in a practice game. It plays its starter deck the plain
 * way a new player would: a land each turn, then the biggest spell it can
 * afford; it attacks when no blocker would kill its creature for free and
 * blocks when its creature survives, trades evenly or the damage would be
 * lethal. It makes the same public moves a person makes in their panel.
 *
 * @since 0.7.0
 */
final class PracticeBot
{
    /** The bot's player id; Discord ids are numbers, so it never clashes. */
    public const string ID = 'practice-bot';

    public const string NAME = 'Practice Bot';

    /** Effects aimed at the opponent's side; anything else helps its own. */
    private const array HARMFUL = ['damage', 'destroy', 'exile', 'bounce', 'tap', 'counter', 'lose_life', 'discard', 'control', 'mill', 'base_pt', 'self_damage', 'divided', 'prevent_dealing', 'airbend', 'freeze', 'hold'];

    /** Moves in a row before the bot gives up and concedes, so a game never hangs on it. */
    private const int MOVE_LIMIT = 500;

    /**
     * Makes the bot's moves until the game waits on the other player or ends.
     * A bot that cannot move concedes.
     *
     * @param Game $game
     * @param int  $seat The bot's seat.
     *
     * @return void
     */
    public static function play(Game $game, int $seat): void
    {
        $own = $seat;
        for ($moves = 0; $game->stage !== Game::OVER && ($seat = self::seatToPlay($game, $own)) !== null; $moves++) {
            if ($moves >= self::MOVE_LIMIT) {
                $game->concede($own);

                return;
            }
            if ($game->decision($seat) === 'ward_unsupported') {
                return; // A held interaction requires review; do not concede or spin.
            }
            try {
                $moved = $seat !== $own && self::wastes($game, $seat) || self::act($game, $seat);
            } catch (GameException) {
                $moved = false;
            }
            if (! $moved) {
                // Passing is always allowed with priority; anything else it cannot do ends the game.
                if ($game->decision($seat) === 'priority' && $game->hasToCast($seat) === null) {
                    $game->pass($seat);
                } else {
                    $game->concede($own);
                }
            }
        }
    }

    /**
     * The seat the bot has to decide something for: its own, or its opponent's while it controls them.
     *
     * @param Game $game
     * @param int  $own
     *
     * @return int|null
     */
    private static function seatToPlay(Game $game, int $own): ?int
    {
        foreach ($game->waitingOn() as $seat) {
            if ($game->decidesFor($seat) === $own) {
                return $seat;
            }
        }

        return null;
    }

    /**
     * Does nothing with a turn of its opponent that the bot controls, where it may.
     *
     * @param Game $game
     * @param int  $seat The opponent's.
     *
     * @return bool Whether that was all there was to decide.
     */
    private static function wastes(Game $game, int $seat): bool
    {
        try {
            match ($game->decision($seat)) {
                'priority' => $game->pass($seat),
                'attack' => $game->declareAttackers($seat, []),
                default => throw new GameException('That has to be decided.'),
            };
        } catch (GameException) {
            return false;
        }

        return true;
    }

    /**
     * Makes the bot's next move, if the game is waiting on it.
     *
     * @param Game $game
     * @param int  $seat
     *
     * @return bool Whether it made a move.
     */
    public static function act(Game $game, int $seat): bool
    {
        if (OptionalChoices::has($game->decision($seat))) {
            // Explicit simple policy for every "you may …" decision: accept when it can be paid
            // (harmless if the old source is gone), but never draw from an empty library.
            $choice = $game->choiceAwaiting();
            $draws = in_array('draw', array_column(OptionalChoices::effects($choice), 'type'), true);
            // Nor pay life it needs, or be dealt that much damage instead of what an opponent does.
            $life = array_sum(array_column(array_filter($choice['items'] ?? [], fn (array $item) => $item['do'] === 'life'), 'n'))
                + (isset($choice['payer']) ? array_sum(array_column(array_filter($choice['then'], fn (array $effect) => $effect['type'] === 'damage'), 'amount')) : 0);
            // Nor do for nothing, any number of times, what could go on until it has lost.
            $again = array_column($choice['then'] ?? [], 'type') === ['repeat'] && ($choice['mana'] ?? '') === '' && ($choice['items'] ?? []) === [];
            // Nor give up more than a token or a small creature for something of its own.
            $dear = ! isset($choice['payer']) && array_filter($game->wouldSacrifice($seat), fn (GameObject $o) => ! $o->definition()->isToken() && (! $game->isCreature($o) || $game->power($o) + $game->toughness($o) > 2)) !== [];
            $accept = ! $again && ! $dear && $game->canPayOptional($seat, $choice['type']) && ! ($draws && $game->players[$seat]->library === []) && ($life === 0 || $game->players[$seat]->life > $life + 5);
            $game->chooseOptional($seat, $choice['type'], $choice['id'], $accept ? 'accept' : 'decline');

            return true;
        }
        switch ($game->decision($seat)) {
            case 'mulligan':
                if (($companions = $game->companions($seat)) !== []) {
                    $game->revealCompanion($seat, $companions[0]);

                    return true;
                }
                $lands = count(array_filter($game->players[$seat]->hand, fn (int $id) => $game->objects[$id]->definition()->isLand()));
                $game->players[$seat]->mulligans === 0 && ($lands < 2 || $lands > 5) ? $game->mulligan($seat) : $game->keep($seat);

                return true;
            case 'bottom':
                $game->bottom($seat, array_slice(self::worstFirst($game, $game->players[$seat]->hand), 0, $game->players[$seat]->toBottom));

                return true;
            case 'trigger':
                $trigger = $game->triggerAwaitingTargets();
                $legal = array_values($game->awaitedTargets());
                $targets = $trigger['controller'] !== $seat || ($trigger['theirs'] ?? false) ? null : self::targets($game, $seat, $trigger['kinds'], $trigger['effects'], $trigger['source'], true, isset($trigger['options']) ? $legal : null) ?? [];
                if ($targets !== null && isset($trigger['options']) && (count($targets) !== count($legal) || array_filter($targets, fn (string $target, int $slot) => ! in_array($target, $legal[$slot], true), ARRAY_FILTER_USE_BOTH) !== [])) {
                    if (isset($trigger['keep'])) {
                        $game->keepTargets($seat);

                        return true;
                    }
                    $targets = null;
                }
                if ($targets === null) {
                    // `target creature of an opponent's choice`: what is worth least to whoever wants it.
                    $worth = fn (string $target): float => $target[0] === 'o' && ($object = $game->objects[(int) explode(':', $target)[1]] ?? null) !== null ? 1 + $object->printed()->cost->manaValue() : ($target === "p:{$seat}" ? 99 : 0);
                    $game->chooseTriggerTargets($seat, array_map(function (array $options) use ($worth): string {
                        usort($options, fn (string $a, string $b) => $worth($a) <=> $worth($b));

                        return $options[0];
                    }, $legal));

                    return true;
                }
                $game->chooseTriggerTargets($seat, $targets);

                return true;
            case 'sacrifice':
                $choice = $game->choiceAwaiting();
                $cards = $choice['cards'];
                if (($choice['why'] ?? '') === 'source') {
                    // What an opponent is casting, or their biggest attacker; its own only when there is nothing else.
                    $threat = fn (int $id) => [$game->objects[$id]->controller !== $seat, $game->objects[$id]->zone === GameObject::STACK, isset($game->attackers[$id]), ...$worth($id)];
                    usort($cards, fn (int $a, int $b) => $threat($b) <=> $threat($a));
                    $game->choosePick($seat, $choice['id'], $cards[0]);

                    return true;
                }
                $game->chooseSacrifice($seat, $choice['id'], self::own($game, $choice));

                return true;
            case 'pick':
                // The best of them: the biggest creature, or what costs the most; the least of them for a counter that hurts it.
                $choice = $game->choiceAwaiting();
                // Any number of its own: it taps and untaps all it may, and gives nothing up.
                if ($choice['why'] === 'several' && $choice['may'] && ! in_array($choice['then']['type'], ['tap', 'untap'], true)) {
                    $game->choosePick($seat, $choice['id'], null);

                    return true;
                }
                // `Untap up to four lands.`: its own, while any is tapped.
                if ($choice['why'] === 'several' && $choice['may'] && $choice['then']['type'] === 'untap') {
                    $choice['cards'] = array_values(array_filter($choice['cards'], fn (int $id) => $game->objects[$id]->tapped && $game->objects[$id]->controller === $seat));
                    if ($choice['cards'] === []) {
                        $game->choosePick($seat, $choice['id'], null);

                        return true;
                    }
                }
                $worth = function (int $id) use ($game, $seat): array {
                    $object = $game->objects[$id];
                    $card = $object->definition();

                    return [$object->controller === $seat || ! $card->isLegendary(), $card->isCreature() ? $game->power($object) + $game->toughness($object) : 0, $card->cost->manaValue(), -$id];
                };
                $cards = $choice['cards'];
                usort($cards, fn (int $a, int $b) => $worth($b) <=> $worth($a));
                $hurts = ($choice['then']['type'] ?? '') === 'counters' && in_array($choice['then']['kind'] ?? '', ['-1/-1', 'stun', 'finality'], true)
                    || ($choice['then']['type'] ?? '') === 'sacrifice';
                $game->choosePick($seat, $choice['id'], $hurts ? $cards[count($cards) - 1] : $cards[0]);

                return true;
            case 'optional_madness':
                $choice = $game->choiceAwaiting();
                $card = $game->objects[$choice['object']]->printed();
                $targets = self::targets($game, $seat, Game::castTargetKinds($card, 'md', $game), $card->spellEffects(), $choice['object']);
                if ($targets === null || ! $game->canCastMadness($seat)) {
                    $game->chooseMadness($seat, $choice['id'], 'decline');
                } else {
                    try {
                        $game->chooseMadness($seat, $choice['id'], 'accept', $targets);
                    } catch (GameException $e) {
                        if (($game->choiceAwaiting()['id'] ?? null) !== $choice['id']) {
                            throw $e;
                        }
                        $game->chooseMadness($seat, $choice['id'], 'decline');
                    }
                }

                return true;

            case 'optional_recover':
                // Buy back when payable; the simple life-cost policy avoids paying the last life.
                $choice = $game->choiceAwaiting();
                $safe = $choice['cost'] !== CardDefinition::RECOVER_HALF_LIFE || $game->players[$seat]->life > 1;
                $game->chooseRecover($seat, $choice['id'], $safe && $game->canPayRecover($seat) ? 'accept' : 'decline');

                return true;

            case 'fabricate':
                $choice = $game->choiceAwaiting();
                // Deliberate simple practice policy; humans choose either outcome.
                $game->chooseFabricate($seat, $choice['id'], 'counters');

                return true;
            case 'ward_payment':
                $game->chooseWardPayment($seat, $game->choiceAwaiting()['id'], $game->canPayWard($seat) ? 'accept' : 'decline');

                return true;
            case 'trigger_order':
                // Deliberate simple bot policy; a human can choose any order for the complete group.
                $choice = $game->choiceAwaiting();
                $game->chooseNextTrigger($seat, $choice['id'], $choice['options'][0]);

                return true;
            case 'ward_unsupported':
                return false;
            case 'damage_order':
                $choice = $game->choiceAwaiting();
                $prevention = array_values(array_filter($choice['options'], fn (string $option) => ! str_starts_with($option, 'double:')));
                $game->chooseDamageOrder($seat, $choice['id'], $prevention[0] ?? $choice['options'][0]);

                return true;
            case 'combat_damage':
                $choice = $game->choiceAwaiting();
                $left = (int) $choice['total'];
                $dist = [];
                $targets = (array) $choice['targets'];
                $lethal = (array) ($choice['lethal'] ?? []);
                $defender = $choice['defender'] ?? null;
                $blockers = array_values(array_filter($targets, fn (string $t) => $t !== $defender));
                foreach ($blockers as $idx => $target) {
                    $need = (int) ($lethal[$target] ?? $left);
                    $last = $idx === count($blockers) - 1;
                    $amt = $last && (! ($choice['trample'] ?? false) || $defender === null) ? $left : min($left, $need);
                    $dist[$target] = $amt;
                    $left -= $amt;
                }
                if ($defender !== null && in_array($defender, $targets, true)) {
                    $dist[$defender] = $left;
                }
                $game->assignCombatDamage($seat, $choice['id'], $dist);

                return true;
            case 'legend_rule':
                $choice = $game->choiceAwaiting();
                $ids = (array) $choice['ids'];
                usort($ids, fn (int $a, int $b) => [$game->objects[$b]->definition()->cost->manaValue(), $b] <=> [$game->objects[$a]->definition()->cost->manaValue(), $a]);
                $game->chooseLegend($seat, $choice['id'], $ids[0]);

                return true;
            case 'commander_return':
                $choice = $game->choiceAwaiting();
                $game->chooseCommanderReturn($seat, $choice['id'], 'command');

                return true;
            case 'replacement_order':
                $choice = $game->choiceAwaiting();
                $game->chooseReplacementOrder($seat, $choice['id'], $choice['options'][0]);

                return true;
            case 'pact_payment':
                $choice = $game->choiceAwaiting();
                $game->choosePactPayment($seat, $choice['id'], in_array('pay', $choice['options'], true) ? 'pay' : 'decline');

                return true;
            case 'soulbond_pair':
                $choice = $game->choiceAwaiting();
                $cards = (array) $choice['cards'];
                usort($cards, fn (int $a, int $b) => $game->power($game->objects[$b]) <=> $game->power($game->objects[$a]));
                $game->chooseSoulbond($seat, $choice['id'], $cards[0] ?? null);

                return true;
            case 'entry_life':
                $choice = $game->choiceAwaiting();
                $pay = in_array('pay', $choice['options'], true) && ! $choice['tapped'] && $game->players[$seat]->life > 10;
                $game->chooseEntryLife($seat, $choice['id'], $pay ? 'pay' : 'decline');

                return true;
            case 'scry':
            case 'surveil':
                $game->arrange($seat, []);

                return true;
            case 'look':
                $choice = $game->choiceAwaiting();
                // The best of them that can be taken together: what costs the most when nothing is paid for it.
                $order = self::worstFirst($game, $choice['eligible']);
                if (isset($choice['top']['acts'][0]['halves'])) {
                    // The piles are there already: the one without the best card is shown.
                    $game->take($seat, [$order[0]]);

                    return true;
                }
                if (isset($choice['top']['acts'][0]['piles'])) {
                    // Two piles that are worth about the same: the first and fourth, fifth and eighth of them, and so on.
                    $game->take($seat, array_values(array_filter($order, fn (int $id, int $at) => in_array($at % 4, [0, 3], true), ARRAY_FILTER_USE_BOTH)));

                    return true;
                }
                // What others may then take from its own hand is what it needs the least.
                $own = ($choice['top']['how'] ?? null) === 'hand' && $choice['top']['of'] === $seat;
                $order = ($choice['to'] ?? null) === 'battlefield' || $own ? $order : array_reverse($order);
                // What costs life is worth it only while there is plenty.
                $price = $choice['top']['acts'][0]['life'] ?? 0;
                $taken = array_reduce($order, fn (array $taken, int $id) => $game->mayTake([...$taken, $id]) && ($price === 0 || $game->players[$seat]->life - $price * (count($taken) + 1) > 10) ? [...$taken, $id] : $taken, []);
                $game->take($seat, $game->findsTooFew($taken) ? [] : $taken);

                return true;
            case 'word':
                $choice = $game->choiceAwaiting();
                $game->chooseWord($seat, $choice['id'], self::word($game, $seat, $choice));

                return true;
            case 'mode':
                // One, or all that it may when it may choose none.
                $options = $game->choiceAwaiting()['options'];
                $game->chooseMode($seat, $options[0] === [] ? count($options) - 1 : 0);

                return true;
            case 'discard':
                $choice = $game->choiceAwaiting();
                if (($choice['from'] ?? $seat) !== $seat) {
                    $game->discard($seat, [array_reverse(self::worstFirst($game, $choice['cards']))[0]]);
                } elseif ($choice['upTo'] ?? false) {
                    // Lands it no longer needs.
                    $lands = array_filter($game->players[$seat]->hand, fn (int $id) => $game->objects[$id]->printed()->isLand());
                    $have = count(array_filter($game->permanents($seat), fn (GameObject $o) => $o->definition()->isLand()));
                    $game->discard($seat, array_slice(array_values($lands), 0, $have >= 5 ? $game->discardCount() : 0));
                } else {
                    $game->discard($seat, array_slice(self::worstFirst($game, $game->players[$seat]->hand), 0, $game->discardCount()));
                }

                return true;
            case 'attack':
                return self::attack($game, $seat);
            case 'block':
                return self::block($game, $seat);
            case 'priority':
                return self::priority($game, $seat);
            default:
                return false;
        }
    }

    /**
     * Casts a card the bot has to cast before it may pass: well aimed when it can, or else at the first there is.
     *
     * @param Game $game
     * @param int  $seat
     * @param int  $id
     *
     * @return bool Whether it could.
     */
    private static function castWhatItMust(Game $game, int $seat, int $id): bool
    {
        foreach (array_filter($game->plays($seat), fn (array $play) => $play['id'] === $id) as ['how' => $how]) {
            $card = Game::faceOf($game->objects[$id]->printed(), $how);
            $kinds = Game::castTargetKinds($card, $how, $game, 0);
            $first = [];
            foreach ($kinds as $slot => $kind) {
                $first[$slot] = $game->nextCastTargets($seat, $id, $how, 0, $first)[0] ?? '-';
            }
            foreach ([self::targets($game, $seat, $kinds, Game::forX($card->spellEffects(), 0), $id), $first] as $targets) {
                try {
                    if ($targets !== null) {
                        $game->cast($seat, $id, 0, $targets, $how);

                        return true;
                    }
                } catch (GameException) {
                    // Another way to cast it, then.
                }
            }
        }

        return false;
    }

    private static function priority(Game $game, int $seat): bool
    {
        if (($must = $game->hasToCast($seat)) !== null) {
            return self::castWhatItMust($game, $seat, $must);
        }
        if ($game->active === $seat && $game->step->isMain() && $game->stack === []) {
            // The card as it is, its other face, or one door of a Room.
            $plain = array_values(array_filter($game->plays($seat), fn (array $play) => $play['how'] === '' || in_array($play['how'], Game::FACES, true)));
            $face = fn (array $play) => Game::faceOf($game->objects[$play['id']]->printed(), $play['how']);
            $isLand = fn (array $play) => $face($play)->isLand();
            $lands = array_filter($plain, $isLand);
            // What could also be a spell is a land only while it has few of them.
            $few = count(array_filter($game->permanents($seat), fn (GameObject $o) => $o->definition()->isLand())) < 4;
            foreach ([...array_filter($lands, fn (array $play) => $play['how'] === ''), ...$few ? $lands : []] as $play) {
                $game->playLand($seat, $play['id'], $play['how']);

                return true;
            }
            $plain = array_values(array_filter($plain, fn (array $play) => ! $isLand($play)));
            $cost = fn (array $play) => ManaCost::parse(Game::castCost($face($play), ''))->manaValue();
            usort($plain, fn (array $a, array $b) => $cost($b) <=> $cost($a));
            foreach ($plain as $play) {
                $card = $face($play);
                $effects = $card->spellEffects();
                // A Pact could lose it the game at its next upkeep.
                if (in_array('pact', array_column($effects, 'type'), true)) {
                    continue;
                }
                // Pump spells are for combat.
                if (! $card->isPermanentCard() && in_array('pump', array_column($effects, 'type'), true) && array_intersect(array_column($effects, 'type'), self::HARMFUL) === []) {
                    continue;
                }
                // X is as much as it can pay, or as much as gives it a target.
                $x = $card->cost->xCount > 0 ? $game->maxX($seat, $play['id'], how: $play['how']) : 0;
                // `As an additional cost to cast CARDNAME, sacrifice any number of creatures.`: as few as it takes.
                if ($card->cost->xCount === 0 && Game::castLeavesX($card, $play['how'])) {
                    $x = min($game->castXs($seat, $play['id'], $play['how']));
                }
                if ($x === 0 && $card->cost->xCount > 0) {
                    continue;
                }
                do {
                    $kinds = Game::castTargetKinds($card, '', $game, $x);
                    $targets = self::targets($game, $seat, $kinds, Game::forX($effects, $x), $play['id']);
                } while ($targets === null && $x-- > 0);
                if ($targets === null) {
                    continue;
                }
                try {
                    $game->cast($seat, $play['id'], $x, $targets, $play['how']);
                } catch (GameException) {
                    // Strive: extra optional targets cost more; try with just the first.
                    $fewer = array_map(fn ($target, $slot) => $slot > 0 && str_starts_with($kinds[$slot] ?? '', '?') ? '-' : $target, $targets, array_keys($targets));
                    if ($fewer === $targets) {
                        continue;
                    }
                    try {
                        $game->cast($seat, $play['id'], $x, $fewer, $play['how']);
                    } catch (GameException) {
                        continue;
                    }
                }

                return true;
            }
            // With nothing better to cast, its companion.
            if (($companion = $game->players[$seat]->companion) !== null && in_array(['id' => $companion, 'how' => 'companion'], $game->plays($seat), true)) {
                $game->takeCompanion($seat, $companion);

                return true;
            }
            // What mana is left opens the other door of a Room.
            foreach ($game->activatableAbilities($seat) as [$id, $index]) {
                if (($game->objects[$id]->definition()->activated[$index]['effects'][0]['type'] ?? null) === 'open_door') {
                    $game->activate($seat, $id, $index);

                    return true;
                }
            }
        }

        // A pump spell on its own creature in a fight.
        if ($game->step === Step::DeclareBlockers && $game->stack === []) {
            $fighting = $game->active === $seat ? array_keys(array_filter($game->blocked)) : array_keys($game->blockers);
            $fighting = array_values(array_filter($fighting, fn (int $id) => $game->objects[$id]->zone === GameObject::BATTLEFIELD));
            foreach ($game->plays($seat) as $play) {
                $card = $game->objects[$play['id']]->definition();
                if ($play['how'] !== '' || $fighting === [] || $card->isPermanentCard() || $card->targetCount() !== 1 || ! in_array('pump', array_column($card->effects, 'type'), true)) {
                    continue;
                }
                if ($game->isLegalTarget($card->targetKinds()[0], "o:{$fighting[0]}", $seat)) {
                    try {
                        $game->cast($seat, $play['id'], 0, ["o:{$fighting[0]}"]);
                    } catch (GameException) {
                        // Aimed at this one it costs more than the bot has.
                        continue;
                    }

                    return true;
                }
            }
        }

        $game->pass($seat);

        return true;
    }

    /**
     * Targets for a spell or ability: harmful effects at the opponent (their
     * biggest creature, or them), helpful ones at its own biggest creature.
     *
     * @param Game     $game
     * @param int      $seat
     * @param string[] $kinds
     * @param array[]  $effects
     * @param int|null $self    The source, which should not target itself.
     * @param bool     $forced  A triggered ability has to target something, even on the wrong side.
     * @param array|null $offered What each target can be, when that is known already.
     *
     * @return string[]|null Null when some target only lands on the wrong side.
     */
    private static function targets(Game $game, int $seat, array $kinds, array $effects, ?int $self = null, bool $forced = false, ?array $offered = null): ?array
    {
        $harmful = array_intersect(array_column($effects, 'type'), self::HARMFUL) !== []
            // `gets -2/-2` and -1/-1 counters shrink what they hit.
            || array_filter($effects, fn (array $effect) => ($effect['type'] === 'pump' && ($effect['toughness'] ?? 0) < 0) || ($effect['type'] === 'counters' && ($effect['kind'] ?? '') === '-1/-1')) !== [];
        $damage = array_values(array_filter($effects, fn (array $effect) => $effect['type'] === 'damage'))[0]['amount'] ?? null;
        $targets = [];
        $groups = Game::targetGroups($effects);
        $offered ??= array_map(fn (string $kind) => $game->targetOptions($seat, $kind, null, $self), array_values($kinds));
        foreach (array_values($kinds) as $slot => $kind) {
            $best = null;
            $bestScore = PHP_INT_MIN;
            $options = array_values(array_filter($game->agreeing($effects, $offered, $targets), function (string $option) use ($targets, $groups, $slot): bool {
                foreach ($targets as $previous => $target) {
                    if (($groups[$previous] ?? $previous) === ($groups[$slot] ?? $slot) && $target === $option && $option !== '-') {
                        return false;
                    }
                }

                return true;
            }));
            foreach ($options as $option) {
                [$type, $id] = explode(':', $option) + [1 => ''];
                $score = null;
                if ($type === 'p' && $harmful !== ((int) $id === $seat)) {
                    $score = 1;
                } elseif ($type === 'o' && (int) $id !== $self) {
                    $object = $game->objects[(int) $id];
                    if ($harmful === ($object->controller !== $seat)) {
                        $score = $game->isCreature($object) ? 10 + $game->power($object) + $game->toughness($object) : 2;
                        // Damage is best spent on a creature it kills; otherwise go face.
                        if (is_int($damage) && $game->isCreature($object) && $game->toughness($object) - $object->damage > $damage) {
                            $score = 0;
                        }
                    }
                }
                if ($score !== null && $score > $bestScore) {
                    [$best, $bestScore] = [$option, $score];
                }
            }
            if ($best === null && str_starts_with($kind, '?')) {
                $best = '-';
            }
            if ($best === null && $forced) {
                $best = $options[0] ?? null;
            }
            if ($best === null) {
                return null;
            }
            $targets[] = $best;
        }

        return $targets;
    }

    private static function attack(Game $game, int $seat): bool
    {
        $ids = $game->asItIs(fn (): array => self::attackers($game, $seat));
        if ($ids === [] && ($must = $game->oneMustAttack()) !== []) {
            usort($must, fn (int $a, int $b) => $game->toughness($game->objects[$b]) <=> $game->toughness($game->objects[$a]));
            $ids = [$must[0]];
        }
        $game->declareAttackers($seat, $ids, $game->asItIs(fn (): array => self::attacksAt($game, $seat, $ids)));

        return true;
    }

    /**
     * Which attackers go for a planeswalker or a battle: just enough to be rid
     * of it, the weakest first, unless all of them would win the game.
     *
     * @param Game  $game
     * @param int   $seat
     * @param int[] $ids
     *
     * @return array<int, int> Attacker id => what it attacks.
     */
    private static function attacksAt(Game $game, int $seat, array $ids): array
    {
        $power = array_map(fn (int $id) => $game->power($game->objects[$id]), array_combine($ids, $ids));
        if (array_sum($power) >= $game->players[$game->opponent($seat)]->life) {
            return [];
        }
        asort($power);
        $at = [];
        foreach ($game->attackTargets() as $target) {
            $object = $game->objects[$target];
            $left = $object->counter($object->definition()->isBattle() ? 'defense' : 'loyalty');
            if ($left <= 0 || array_sum($power) < $left) {
                continue;
            }
            foreach ($power as $id => $n) {
                if ($left <= 0) {
                    break;
                }
                $at[$id] = $target;
                $left -= $n;
                unset($power[$id]);
                if ($game->hasKeyword($object, 'attacked by one')) {
                    break;
                }
            }
        }

        return $at;
    }

    /** @return int[] */
    private static function attackers(Game $game, int $seat): array
    {
        $opponent = $game->opponent($seat);
        $blockers = array_filter($game->permanents($opponent), fn (GameObject $o) => $game->isCreature($o) && ! $o->tapped);
        $attackers = array_map(fn (int $id) => $game->objects[$id], $game->attackCandidates());
        $lethal = array_sum(array_map(fn (GameObject $o) => $game->power($o), $attackers)) >= $game->players[$opponent]->life;

        $chosen = [];
        foreach ($attackers as $attacker) {
            if ($game->power($attacker) <= 0) {
                continue;
            }
            $safe = true;
            foreach ($blockers as $blocker) {
                $canBlock = $game->canBlock($blocker, $attacker);
                $kills = $game->power($blocker) >= $game->toughness($attacker) || $game->hasKeyword($blocker, 'deathtouch');
                $dies = $game->power($attacker) >= $game->toughness($blocker) || $game->hasKeyword($attacker, 'deathtouch');
                if ($canBlock && $kills && ! $dies) {
                    $safe = false;
                }
            }
            if ($safe || $lethal) {
                $chosen[] = $attacker->id;
            }
        }
        // `Creatures can't attack you unless their controller pays {2} for each …`: as many as it can pay for, the strongest first.
        while (! $game->canPayCombat($seat, $chosen, 'attack')) {
            $taxed = array_filter($chosen, fn (int $id) => $game->combatPrice([$id], 'attack') !== '');
            usort($taxed, fn (int $a, int $b) => $game->power($game->objects[$a]) <=> $game->power($game->objects[$b]));
            $chosen = array_values(array_diff($chosen, [$taxed[0]]));
        }
        // `No more than one creature can attack each combat.`: the strongest.
        if (count($chosen) > ($most = $game->mostInCombat('attackers'))) {
            usort($chosen, fn (int $a, int $b) => $game->power($game->objects[$b]) <=> $game->power($game->objects[$a]));
            $chosen = array_slice($chosen, 0, $most);
        }

        return $chosen;
    }

    private static function block(Game $game, int $seat): bool
    {
        $game->declareBlockers($seat, $game->asItIs(fn (): array => self::blocks($game, $seat)));

        return true;
    }

    /** @return array<int, int> Attackers by the id of what blocks them. */
    private static function blocks(Game $game, int $seat): array
    {
        $incoming = array_sum(array_map(fn (int $id) => $game->power($game->objects[$id]), array_keys($game->attackers)));
        $lethal = $incoming >= $game->players[$seat]->life;

        $blocks = [];
        $candidates = $game->blockCandidates();
        $attackers = array_map(fn (int $id) => $game->objects[$id], array_keys($game->attackers));
        usort($attackers, fn (GameObject $a, GameObject $b) => $game->power($b) <=> $game->power($a));
        $most = $game->mostInCombat('blockers');
        $candidates = array_filter($candidates, fn (int $id) => ! $game->hasKeyword($game->objects[$id], "can't block unless a creature with greater power also blocks"));
        foreach ($attackers as $attacker) {
            // Menace needs two blockers (or more); keep it simple and let it through.
            if ($game->minBlockers($attacker) > 1 || count($blocks) >= $most) {
                continue;
            }
            $choice = null;
            foreach ($candidates as $blockerId) {
                $blocker = $game->objects[$blockerId];
                if (isset($blocks[$blockerId]) || ! $game->canBlock($blocker, $attacker) || ! $game->canPayCombat($seat, [...array_keys($blocks), $blockerId], 'block')) {
                    continue;
                }
                $survives = $game->toughness($blocker) > $game->power($attacker) && ! $game->hasKeyword($attacker, 'deathtouch');
                $kills = $game->power($blocker) >= $game->toughness($attacker) || $game->hasKeyword($blocker, 'deathtouch');
                $trade = $kills && $blocker->definition()->cost->manaValue() <= $attacker->definition()->cost->manaValue();
                if ($survives || $trade || $lethal) {
                    $choice = $blockerId;
                    if ($survives) {
                        break;
                    }
                }
            }
            if ($choice !== null) {
                $blocks[$choice] = $attacker->id;
                $incoming -= $game->power($attacker);
                $lethal = $incoming >= $game->players[$seat]->life;
            }
        }

        return $blocks;
    }

    /**
     * Cards to give up first: lands beyond the third, then the most expensive.
     *
     * @param Game  $game
     * @param int[] $ids
     *
     * @return int[]
     */
    private static function worstFirst(Game $game, array $ids): array
    {
        $lands = array_values(array_filter($ids, fn (int $id) => $game->objects[$id]->definition()->isLand()));
        $spells = array_values(array_filter($ids, fn (int $id) => ! $game->objects[$id]->definition()->isLand()));
        usort($spells, fn (int $a, int $b) => $game->objects[$b]->definition()->cost->manaValue() <=> $game->objects[$a]->definition()->cost->manaValue());

        return [...array_slice($lands, 3), ...$spells, ...array_slice($lands, 0, 3)];
    }

    /**
     * What it does to something of its own: the least it has to give up, or the best it may keep or get back.
     *
     * @param Game  $game
     * @param array $choice See {@see Game::choiceAwaiting()}.
     *
     * @return int[]
     */
    private static function own(Game $game, array $choice): array
    {
        $group = $choice['groups'][$choice['group']];
        $does = $choice['does'] ?? ['do' => 'sacrifice'];
        // Its tokens are worth a counter or more each.
        if ($does['do'] === 'devour') {
            return array_values(array_filter($choice['cards'], fn (int $id) => $game->objects[$id]->definition()->isToken()));
        }
        $gains = ($does['keep'] ?? false) || in_array($does['do'], ['untap', 'battlefield', 'reveal'], true) || $does['do'] === 'hand' && isset($does['zone']);
        $worth = function (int $id) use ($game): array {
            $object = $game->objects[$id];

            return [! $object->definition()->isToken(), $game->isCreature($object) ? $game->power($object) + $game->toughness($object) : $object->definition()->cost->manaValue(), -$id];
        };
        $inOrder = function (array $cards) use ($worth, $gains): array {
            usort($cards, fn (int $a, int $b) => $gains ? $worth($b) <=> $worth($a) : $worth($a) <=> $worth($b));

            return $cards;
        };
        if ($does['do'] === 'choose') {
            return self::chosen($game, $choice, $worth);
        }
        if (isset($group['kinds'])) {
            return array_keys(Game::oneOfEach(array_map($inOrder, $group['kinds'])));
        }
        $chosen = [];
        foreach (array_slice($inOrder($choice['cards']), 0, $gains || isset($group['total']) ? null : $choice['min']) as $id) {
            if (count($chosen) < $choice['max'] && Game::fitsFew($group['few'] ?? [], [...$chosen, $id]) && (! isset($group['total']) || array_sum(array_map(fn (int $one) => $game->power($game->objects[$one]), [...$chosen, $id])) <= $group['total'])) {
                $chosen[] = $id;
            }
        }

        return $chosen;
    }

    /**
     * What it chooses for something that is done after: the best card of a graveyard, the best of its own and the worst of its
     * opponent's when the rest is lost, and otherwise the best of its opponent's, or the least it has.
     *
     * @param Game     $game
     * @param array    $choice See {@see Game::choiceAwaiting()}.
     * @param callable $worth  How much a card is worth, for {@see usort()}.
     *
     * @return int[]
     */
    private static function chosen(Game $game, array $choice, callable $worth): array
    {
        $group = $choice['groups'][$choice['group']];
        $steps = json_encode($choice['resume']['steps'] ?? []);
        $spares = str_contains($steps, 'not:now:chosen');
        $good = $spares || isset($choice['does']['zone']) || preg_match('/"type":"(?:copy_token|counters|phase_out|barrier|regenerate|pump)"/', $steps) === 1;
        $wanted = fn (int $id): bool => isset($choice['does']['zone']) || $good === ($game->objects[$id]->controller === $choice['seat']);
        $inOrder = function (array $cards) use ($worth, $good, $wanted): array {
            // Those of whom it is meant for come first: the best of them, or of the others the worst.
            usort($cards, fn (int $a, int $b) => $wanted($b) <=> $wanted($a) ?: ($wanted($a) ? $worth($b) <=> $worth($a) : $worth($a) <=> $worth($b)));

            return $cards;
        };
        if (isset($group['kinds'])) {
            return array_keys(Game::oneOfEach(array_map($inOrder, $group['kinds'])));
        }
        $cards = $inOrder($choice['cards']);
        if (isset($group['unlike'])) {
            // One of each name: the first of them.
            $names = array_map(fn (int $id): string => $game->objects[$id]->definition()->name, $cards);
            $cards = array_values(array_intersect_key($cards, array_unique($names)));
        }
        $liked = count(array_filter($cards, $wanted));

        return array_slice($cards, 0, max($choice['min'], min($choice['max'], $liked)));
    }

    /** Whether a player is better off when counters are removed from an object or a player: `[id, kind, how many]`. */
    private static function betterOff(Game $game, int $seat, array $ask): bool
    {
        $own = is_string($ask[0]) ? $ask[0] === "p:{$seat}" : $game->objects[$ask[0]]->controller === $seat;

        return $own === in_array($ask[1], ['poison', ...Game::HARMFUL_COUNTERS], true);
    }

    /**
     * The word it answers with: the mana its hand needs most, or the first one offered, which serves it best.
     *
     * @param Game  $game
     * @param int   $seat
     * @param array $choice See {@see Game::choiceAwaiting()}.
     *
     * @return string
     */
    public static function word(Game $game, int $seat, array $choice): string
    {
        return match ($choice['why']) {
            'mana' => self::neededColor($game, $seat, $choice['options']),
            'share' => (string) self::share($game, $seat, $choice),
            'pile' => self::pile($game, $seat, $choice['then']),
            // What hurts comes off its own, what helps off anyone else's.
            'moved' => ($choice['then']['type'] ?? '') === 'remove_counters' && ! self::betterOff($game, $seat, $choice['then']['asks'][0])
                ? $choice['options'][0] : $choice['options'][count($choice['options']) - 1],
            // As much as it can.
            'x' => $choice['options'][count($choice['options']) - 1],
            default => $choice['options'][0] ?? 'Lightning Bolt',
        };
    }

    /** Which of two piles: the better one if it gets the cards, else the worse one. A card face down counts as an average one. */
    private static function pile(Game $game, int $seat, array $state): string
    {
        $act = $state['acts'][0];
        [$one, $two] = array_map(fn (array $ids, bool $down) => array_sum(array_map(fn (int $id) => $down ? 4 : 2 + $game->objects[$id]->definition()->cost->manaValue(), $ids)), $act['split'], [false, $act['down'] ?? false]);
        $gets = $seat === $state['by'] && in_array($state['acts'][1]['to'] ?? null, ['hand', 'battlefield'], true);

        return ($one > $two) === $gets ? 'one' : 'two';
    }

    /** How much of what is divided one target gets: what an opponent's creature needs to die, or about half of what is left. */
    private static function share(Game $game, int $seat, array $choice): int
    {
        $most = count($choice['options']);
        $object = str_starts_with($choice['aim'], 'o:') ? $game->objects[(int) explode(':', $choice['aim'])[1]] : null;
        if ($object !== null && $object->controller !== $seat && $game->isCreature($object)) {
            $needs = max(1, $game->toughness($object) - $object->damage);

            return $needs <= $most ? $needs : 1;
        }

        return intdiv($most + 1, 2);
    }

    /**
     * The color the cards in a player's hand ask for most.
     *
     * @param Game     $game
     * @param int      $seat
     * @param string[] $colors
     *
     * @return string
     */
    public static function neededColor(Game $game, int $seat, array $colors): string
    {
        $costs = implode('', array_map(fn (int $id) => (string) $game->objects[$id]->definition()->cost, $game->players[$seat]->hand));
        usort($colors, fn (string $a, string $b) => substr_count($costs, $b) <=> substr_count($costs, $a));

        return $colors[0];
    }
}
