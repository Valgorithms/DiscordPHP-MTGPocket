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

namespace MTGPocket\Game;

use MTGPocket\Game\Effects\EffectContext;

/**
 * Applies what happens instead of something that would happen to a player
 * or to what they make; see {@see ReplaceText}.
 *
 * A rule replaces the same event only once (rule 614.5): what it makes
 * happen instead carries the rules that were used, as `beyond`.
 *
 * @since 0.8.0
 */
trait Replacing
{
    /** Whether an effect of a spell or ability is being applied, so that what it leads to follows in {@see $nextSteps}. */
    private bool $applying = false;

    /**
     * The rules about something that would happen to a player, the oldest first.
     *
     * @param string   $would
     * @param int      $seat
     * @param string[] $beyond Those that were used already.
     *
     * @return array<string, array{0: GameObject, 1: array}> By who has it and which of its rules it is.
     */
    private function replacements(string $would, int $seat, array $beyond = []): array
    {
        $rules = [];
        foreach ($this->stage === self::PLAYING ? $this->rulers() : [] as $holder) {
            foreach ($holder->definition()->triggered === [] ? [] : $holder->definition()->triggersOn('replaced') as $index => $rule) {
                $key = "{$holder->id}:{$holder->incarnation}:{$index}";
                if ($rule['would'] === $would && ! in_array($key, $beyond, true) && $this->gained($holder, $rule)
                    && match ($rule['who']) {
                        'you' => $holder->controller === $seat,
                        'opp' => $holder->controller !== $seat,
                        default => true,
                    } && (! ($rule['caused'] ?? false) || $this->causedBy($seat)) && (! isset($rule['holds']) || $this->conditionMet($rule['holds'], $holder, $holder->controller))) {
                    $rules[$key] = [$holder, $rule];
                }
            }
        }

        return $rules;
    }

    /** Whether what happens now is done by a spell or ability of this player, also one that has another player do it. */
    private function causedBy(int $seat): bool
    {
        return $this->doer !== null && ($this->resolving['by'] ?? $this->resolving['controller'] ?? $this->doer) === $seat;
    }

    /**
     * Draws cards one at a time, each of them unless something else happens instead.
     *
     * @param int      $seat
     * @param int      $count
     * @param string[] $beyond The rules that made this happen.
     *
     * @return int How many cards were drawn, not counting those that were replaced.
     */
    private function drawEach(int $seat, int $count, array $beyond = []): int
    {
        $drawn = 0;
        if ($count > 0) {
            // `If you would draw one or more cards, you draw that many cards plus one instead.`
            foreach (array_filter($this->replacements('draw', $seat, $beyond), fn (array $found) => isset($found[1]['more'])) as $key => [$holder, $rule]) {
                [$count, $beyond[]] = [$count + $rule['more'], $key];
            }
        }
        for ($i = 0; $i < $count; $i++) {
            $first = $this->step === Step::Draw && $seat === $this->active && ! in_array(['step_drew', $seat, 1, ''], $this->happened, true);
            $rules = array_filter($this->replacements('draw', $seat, $beyond), fn (array $found) => ! isset($found[1]['more']) && ! ($first && isset($found[1]['but'])));
            if ($rules === []) {
                if (! $this->drawOne($seat)) {
                    return $drawn;
                }
                $drawn++;

                continue;
            }
            if ($this->isStrictCr() && count($rules) > 1) {
                $labels = [];
                foreach ($rules as $rKey => [$rHolder, $rRule]) {
                    $labels[$rKey] = $rHolder->name().': '.str_replace('CARDNAME', $rHolder->name(), (string) ($rRule['text'] ?? 'replace draw'));
                }
                $this->pendingChoice = [
                    'type'      => 'replacement_order',
                    'id'        => $this->nextChoiceId++,
                    'seat'      => $seat,
                    'event'     => 'draw',
                    'options'   => array_keys($rules),
                    'labels'    => $labels,
                    'remaining' => $count - $i,
                    'beyond'    => $beyond,
                ];

                return $drawn;
            }
            // Of several, drawing more comes first, so that each card can still be replaced.
            uasort($rules, fn (array $one, array $two) => (int) ! self::onlyDraws($one[1]) <=> (int) ! self::onlyDraws($two[1]));
            $key = array_key_first($rules);
            [$holder, $rule] = $rules[$key];
            $used = [...$beyond, $key];
            $does = $rule['effects'];
            $by = ($rule['them'] ?? false) ? $seat : $holder->controller;
            if ($holder->card['once'] ?? false) {
                // `The next time you would draw a card this turn, …`
                $this->command = array_values(array_diff($this->command, [$holder->id]));
            }
            $this->log("{$holder->name()} replaces a card {$this->players[$seat]->name} would draw.");
            if (! ($rule['may'] ?? false)) {
                while (($does[0]['type'] ?? null) === 'draw' && array_diff_key($does[0], ['type' => true, 'amount' => true, 'you' => true]) === [] && is_int($does[0]['amount'])) {
                    $drawn += $this->drawEach($by, array_shift($does)['amount'], $used);
                }
            }
            if ($does === []) {
                continue;
            }
            $does = self::beyond($does, $used);
            if ($rule['may'] ?? false) {
                // They can also draw it after all.
                $does = [['type' => 'optional_cost', 'text' => $rule['text'], 'mana' => '', 'items' => [], 'then' => $does, 'else' => [['type' => 'draw', 'amount' => 1, 'beyond' => $used]]]];
            }
            $left = $count - $i - 1;
            // The cards after it are drawn once this one is done with.
            $this->doInstead($holder, $by, $does, $left === 0 ? [] : [['type' => 'done_by', 'player' => $seat, 'does' => [['type' => 'draw', 'amount' => $left, 'beyond' => $beyond]]]]);

            return $drawn;
        }

        return $drawn;
    }

    /** Applies the draw replacement effect chosen by the affected player (CR 616.1). */
    private function applyChosenDrawReplacement(int $seat, string $key, int $remaining, array $beyond): void
    {
        $rules = $this->replacements('draw', $seat, $beyond);
        if (! isset($rules[$key])) {
            $this->drawEach($seat, $remaining, $beyond);

            return;
        }
        [$holder, $rule] = $rules[$key];
        $used = [...$beyond, $key];
        $does = $rule['effects'];
        $by = $holder->controller;
        $this->log("{$holder->name()} replaces a card {$this->players[$seat]->name} would draw.");
        if (! ($rule['may'] ?? false)) {
            while (($does[0]['type'] ?? null) === 'draw' && array_diff_key($does[0], ['type' => true, 'amount' => true, 'you' => true]) === [] && is_int($does[0]['amount'])) {
                $this->drawEach($by, array_shift($does)['amount'], $used);
            }
        }
        $left = $remaining - 1;
        if ($does === []) {
            if ($left > 0) {
                $this->drawEach($seat, $left, $beyond);
            }

            return;
        }
        $does = self::beyond($does, $used);
        if ($rule['may'] ?? false) {
            $does = [['type' => 'optional_cost', 'text' => $rule['text'], 'mana' => '', 'items' => [], 'then' => $does, 'else' => [['type' => 'draw', 'amount' => 1, 'beyond' => $used]]]];
        }
        $this->doInstead($holder, $by, $does, $left === 0 ? [] : [['type' => 'done_by', 'player' => $seat, 'does' => [['type' => 'draw', 'amount' => $left, 'beyond' => $beyond]]]]);
    }

    /** Whether a rule does nothing but draw cards. */
    private static function onlyDraws(array $rule): bool
    {
        return ! ($rule['may'] ?? false) && $rule['effects'] !== [] && array_diff(array_column($rule['effects'], 'type'), ['draw']) === [];
    }

    /** Effects whose own draws are not replaced by the same rules once more. */
    private static function beyond(array $effects, array $used): array
    {
        foreach ($effects as $key => $effect) {
            if (is_array($effect)) {
                $effects[$key] = self::beyond($effect, $used) + (($effect['type'] ?? null) === 'draw' ? ['beyond' => $used] : []);
            }
        }

        return $effects;
    }

    /**
     * Has a player do something instead, whatever they are asked for it: as
     * part of what is resolving, or by itself.
     *
     * @param GameObject $holder The permanent with the rule.
     * @param int        $seat
     * @param array[]    $does
     * @param array[]    $after  What was interrupted.
     */
    private function doInstead(GameObject $holder, int $seat, array $does, array $after = []): void
    {
        $this->followSteps([...$this->insteadSteps($holder, $seat, $does), ...array_map(fn (array $effect) => [$effect, null], $after)]);
    }

    /**
     * What a player does instead, as steps: in between, it is the permanent
     * that says so whose text is followed.
     *
     * @return array[]
     */
    private function insteadSteps(GameObject $holder, int $seat, array $does, int $x = 0, ?int $incarnation = null, ?string $aim = null): array
    {
        $incarnation ??= $holder->incarnation;
        $item = [
            'id' => 0, 'object' => $holder->id, 'incarnation' => $incarnation, 'controller' => $seat, 'x' => $x, 'targets' => [],
            'kind' => 'ability', 'effects' => [], 'kinds' => [], 'label' => $holder->name(), 'quiet' => true,
        ];
        $self = $holder->zone === GameObject::BATTLEFIELD && $holder->incarnation === $incarnation ? [$holder->id, $incarnation] : null;

        return [[['type' => 'stand_in', 'item' => $item, 'self' => $self], null], ...array_map(fn (array $step) => isset($step[0]['hits']) ? [$step[0], $aim] : $step, $this->stepsFor($does, null)), [['type' => 'stand_in'], null]];
    }

    /** Goes on with such steps: as part of what is resolving, or by themselves. */
    private function followSteps(array $steps): void
    {
        if ($steps === []) {
            return;
        }
        if ($this->applying) {
            array_push($this->nextSteps, ...$steps);

            return;
        }
        $first = $steps[0][0];
        $this->runSteps($first['item'], $steps, $first['self']);
    }

    /**
     * How much life a player gains or loses instead.
     *
     * @param string $would  `gain` or `lose`.
     * @param int    $seat
     * @param int    $amount
     *
     * @return int As little as the opposite, when a gain becomes a loss.
     */
    private function lifeInstead(string $would, int $seat, int $amount): int
    {
        foreach ($amount > 0 ? $this->replacements($would, $seat) : [] as [$holder, $rule]) {
            if ($rule['turned'] ?? false) {
                return -$amount;
            }
            $amount = min(self::MOST_DAMAGE, $amount * $rule['times']);
        }

        return $amount;
    }

    /**
     * What tokens are created instead of these.
     *
     * @param int   $seat
     * @param array $token
     * @param int   $n
     * @param list<array{0: string, 1: array|null}> $chosen What their player chose of the rules that say `may`; see {@see asksOtherTokens()}.
     *
     * @return list<array{0: array, 1: int, 2: bool}> Each kind, how many, and whether it is what would have been created or stands in for it.
     */
    private function tokensInstead(int $seat, array $token, int $n, array $chosen = []): array
    {
        $made = [];
        foreach ($chosen as [$key, $as]) {
            $token = $as ?? $token;
        }
        $look = [[$token, $this->tokensBecome($seat, $n), true, array_column($chosen, 0)]];
        while ($look !== []) {
            [$card, $many, $own, $used] = array_shift($look);
            $rules = $many <= 0 ? [] : array_filter($this->replacements('create', $seat, $used), fn (array $found) => ! isset($found[1]['may']) && (! isset($found[1]['kind'])
                || $this->matchesFilter(CardDefinition::of(['token' => true] + $card), $found[1]['kind'])));
            if ($rules === []) {
                $made[] = [$card, $many, $own];

                continue;
            }
            // What makes them something else comes last, so that everything about them has been asked.
            uasort($rules, fn (array $one, array $two) => isset($one[1]['as']) <=> isset($two[1]['as']));
            $key = array_key_first($rules);
            $rule = $rules[$key][1];
            $used[] = $key;
            $more = array_map(fn (array $as) => [$as, $many, $own, $used], $rule['as'] ?? []);
            array_unshift($look, ...($more !== [] ? $more : [[$card, min(self::MOST_TOKENS, $many * ($rule['times'] ?? 1)), $own, $used]]));
            if (isset($rule['plus'])) {
                $look[] = [$rule['plus'], ($rule['each'] ?? false) ? $many : 1, false, $used];
            }
        }

        return $made;
    }

    /**
     * Asks a player who may create other tokens instead whether they do:
     * one rule after another, and the effect goes on once all are answered.
     *
     * @param int           $seat Who creates them.
     * @param EffectContext $fx
     *
     * @return bool Whether something is asked now.
     */
    private function asksOtherTokens(int $seat, EffectContext $fx): bool
    {
        $chosen = $fx->effect['tokensAs'] ?? [];
        $rules = $fx->amount <= 0 ? [] : array_filter($this->replacements('create', $seat, array_column($chosen, 0)), fn (array $found) => isset($found[1]['may'])
            && (! ($found[1]['first'] ?? false) || $this->timesHappened('created', 'you', '{any}', null, $seat) === 0));
        foreach ($rules as $key => [$holder, $rule]) {
            $kinds = [];
            foreach ($rule['may'] as $as) {
                $host = $as === 'host' ? $this->objects[$holder->attachedTo ?? -1] ?? null : null;
                if ($as !== 'host' || $host?->zone === GameObject::BATTLEFIELD) {
                    $kinds[$host === null ? $as['name'] : "Copy of {$host->name()}"] = $host === null ? $as : $this->copiableCard($host, true);
                }
            }
            if ($kinds !== []) {
                $then = ['tokensAs' => $chosen, 'asking' => [$key, $kinds]] + $fx->effect;
                $this->askForWord($seat, $holder, 'tokens', ['those', ...array_map(strval(...), array_keys($kinds))], $then);
                $this->pendingChoice['aim'] = $fx->target;

                return true;
            }
        }

        return false;
    }

    /** An effect that creates tokens, with the answer its player just gave to {@see asksOtherTokens()}. */
    private static function withTokensChosen(array $effect): array
    {
        if (! isset($effect['asking'], $effect['said'])) {
            return $effect;
        }
        $effect['tokensAs'][] = [$effect['asking'][0], $effect['asking'][1][$effect['said']] ?? null];

        return array_diff_key($effect, ['asking' => true, 'said' => true]);
    }

    /**
     * What happens instead to a permanent that would enter.
     *
     * @param GameObject $object
     * @param int        $seat Under whose control.
     * @param bool       $cast
     *
     * @return array{0: string, 1: int}|null `exiled`, `yours` or `attacking`, and who has the rule.
     */
    private function entersInstead(GameObject $object, int $seat, bool $cast): ?array
    {
        foreach ($this->replacements('enter', $seat) as [$holder, $rule]) {
            if (! (($rule['uncast'] ?? false) && $cast) && ! (($rule['nontoken'] ?? false) && $object->printed()->isToken()) && $this->matchesFilter($object->printed(), $rule['kind'])) {
                $this->log("{$holder->name()} changes how {$object->printed()->name} enters.");

                return [$rule['how'], $holder->controller];
            }
        }

        return null;
    }

    /**
     * Does what happens instead of losing the game, if anything does.
     *
     * @param int $seat
     *
     * @return bool Whether something did.
     */
    private function insteadOfDefeat(int $seat): bool
    {
        foreach ($this->replacements('end', $seat) as [$holder, $rule]) {
            $this->players[$seat]->drewFromEmpty = false;
            $this->log("{$this->players[$seat]->name} would lose the game, but {$holder->name()} does something else instead.");
            $this->doInstead($holder, $seat, $rule['effects']);

            return true;
        }

        return false;
    }
}
