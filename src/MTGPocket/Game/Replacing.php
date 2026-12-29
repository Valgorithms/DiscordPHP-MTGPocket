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
use MTGPocket\Game\Protocol\GameEvent;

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
     * @param string   $would  `gain` or `lose`.
     * @param int      $seat
     * @param int      $amount
     * @param string[] $beyond Rules already applied to this event.
     *
     * @return int As little as the opposite, when a gain becomes a loss.
     */
    private function lifeInstead(string $would, int $seat, int $amount, array $beyond = []): int
    {
        foreach ($amount > 0 ? $this->replacements($would, $seat, $beyond) : [] as [$holder, $rule]) {
            if ($rule['turned'] ?? false) {
                return -$amount;
            }
            $amount = min(self::MOST_DAMAGE, $amount * $rule['times']);
        }

        return $amount;
    }

    /**
     * All applicable life replacement rules (including static `gain life plus`
     * and `gain life times` keywords for `gain`), keyed by rule key.
     *
     * @param string   $would  `gain` or `lose`.
     * @param int      $seat
     * @param string[] $beyond
     *
     * @return array<string, array{0: GameObject, 1: array}>
     */
    private function allLifeReplacements(string $would, int $seat, array $beyond = []): array
    {
        $rules = $this->replacements($would, $seat, $beyond);
        if ($would === 'gain') {
            foreach ($this->permanents($seat) as $permanent) {
                if (($plus = $this->keywordAmount($permanent, 'gain life plus')) > 0) {
                    $key = "kw-plus:{$permanent->id}:{$permanent->incarnation}";
                    if (! in_array($key, $beyond, true)) {
                        $rules[$key] = [$permanent, ['plus' => $plus, 'text' => "gain that much life plus {$plus} instead"]];
                    }
                }
                if (($times = $this->keywordAmount($permanent, 'gain life times')) > 1) {
                    $key = "kw-times:{$permanent->id}:{$permanent->incarnation}";
                    if (! in_array($key, $beyond, true)) {
                        $rules[$key] = [$permanent, ['times' => $times, 'text' => "gain {$times}x that much life instead"]];
                    }
                }
            }
        }

        return $rules;
    }

    /**
     * Returns applicable life replacement rules when ≥2 non-commuting rules apply
     * in `RULES_STRICT` (CR 616.1), or `[]` when no player choice is needed.
     *
     * @param string   $would  `gain` or `lose`.
     * @param int      $seat
     * @param string[] $beyond
     *
     * @return array<string, array{0: GameObject, 1: array}>
     */
    private function nonCommutingLifeReplacements(string $would, int $seat, array $beyond = []): array
    {
        if (! $this->isStrictCr()) {
            return [];
        }
        $rules = $this->allLifeReplacements($would, $seat, $beyond);
        if (count($rules) <= 1) {
            return [];
        }
        $kinds = [];
        foreach ($rules as [, $rule]) {
            $kinds[($rule['turned'] ?? false) ? 'turned' : (isset($rule['plus']) ? 'plus' : 'times')] = true;
        }

        return count($kinds) > 1 ? $rules : [];
    }

    /** Applies the life replacement chosen by the affected player (CR 616.1). */
    private function applyChosenLifeReplacement(string $would, int $seat, string $ruleKey, int $amount, array $beyond): void
    {
        $rules = $this->allLifeReplacements($would, $seat, $beyond);
        if (! isset($rules[$ruleKey])) {
            if ($would === 'gain') {
                $this->gainLifeAfterReplacements($seat, $amount, $beyond);
            } else {
                $this->losesLifeAfterReplacements($seat, $amount, $beyond);
            }

            return;
        }
        [$holder, $rule] = $rules[$ruleKey];
        $used = [...$beyond, $ruleKey];
        if ($rule['turned'] ?? false) {
            if ($would === 'gain') {
                $this->log("{$this->players[$seat]->name} loses {$amount} life instead of gaining it.");
                $this->losesLife($seat, $amount);
            } else {
                $this->log("{$this->players[$seat]->name} gains {$amount} life instead of losing it.");
                $this->gainLife($seat, $amount);
            }

            return;
        }
        if (isset($rule['plus'])) {
            $amount = min(self::MOST_DAMAGE, $amount + (int) $rule['plus']);
        } else {
            $amount = min(self::MOST_DAMAGE, $amount * (int) ($rule['times'] ?? 1));
        }
        if ($would === 'gain') {
            $this->gainLifeAfterReplacements($seat, $amount, $used);
        } else {
            $this->losesLifeAfterReplacements($seat, $amount, $used);
        }
    }

    /**
     * Non-optional `create` replacement rules applicable to `$token` for `$seat`.
     *
     * @param int      $seat
     * @param array    $token
     * @param string[] $used
     *
     * @return array<string, array{0: GameObject, 1: array}>
     */
    private function applicableCreateReplacements(int $seat, array $token, array $used = []): array
    {
        $rules = array_filter($this->replacements('create', $seat, $used), fn (array $found) => ! isset($found[1]['may']) && (! isset($found[1]['kind'])
            || $this->matchesFilter(CardDefinition::of(['token' => true] + $token), $found[1]['kind'])));
        foreach ($this->stage === self::PLAYING ? $this->rulers() : [] as $permanent) {
            foreach (preg_grep($permanent->controller === $seat ? '/^(?:all )?tokens times \d$/' : '/^all tokens times \d$/', $this->keywords($permanent)) as $wIdx => $word) {
                $key = "kw-tokens:{$permanent->id}:{$permanent->incarnation}:{$wIdx}";
                if (! in_array($key, $used, true)) {
                    $times = (int) substr($word, -1);
                    $rules[$key] = [$permanent, ['times' => $times, 'text' => "create {$times}x that many tokens instead"]];
                }
            }
        }

        return $rules;
    }

    /** Whether ≥2 token-creation replacement rules are non-commuting (CR 616.1). */
    private static function hasNonCommutingCreateReplacements(array $rules): bool
    {
        if (count($rules) <= 1) {
            return false;
        }
        foreach ($rules as [, $rule]) {
            if (isset($rule['as']) || isset($rule['plus']) || isset($rule['kind'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * What tokens are created instead of these.
     *
     * @param int                                    $seat
     * @param array                                  $token
     * @param int                                    $n
     * @param list<array{0: string, 1: array|null}>  $chosen       What their player chose of the rules that say `may`; see {@see asksOtherTokens()}.
     * @param string|null                            $firstRuleKey Optional CR 616.1 rule key chosen to apply first.
     *
     * @return list<array{0: array, 1: int, 2: bool}> Each kind, how many, and whether it is what would have been created or stands in for it.
     */
    private function tokensInstead(int $seat, array $token, int $n, array $chosen = [], ?string $firstRuleKey = null): array
    {
        $made = [];
        foreach ($chosen as [$key, $as]) {
            $token = $as ?? $token;
        }
        $look = [[$token, $n, true, array_column($chosen, 0)]];
        while ($look !== []) {
            [$card, $many, $own, $used] = array_shift($look);
            $rules = $many <= 0 ? [] : $this->applicableCreateReplacements($seat, $card, $used);
            if ($rules === []) {
                $made[] = [$card, $many, $own];

                continue;
            }
            if ($firstRuleKey !== null && isset($rules[$firstRuleKey])) {
                $key = $firstRuleKey;
                $firstRuleKey = null;
            } else {
                // What makes them something else comes last, so that everything about them has been asked.
                uasort($rules, fn (array $one, array $two) => isset($one[1]['as']) <=> isset($two[1]['as']));
                $key = array_key_first($rules);
            }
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

    /** Completes token creation after the affected player chose which replacement applies first (CR 616.1). */
    private function applyChosenTokenReplacement(array $choice, string $ruleKey): void
    {
        $source = $this->objects[(int) $choice['sourceId']];
        $self = isset($choice['selfId']) ? ($this->objects[(int) $choice['selfId']] ?? null) : null;
        $affected = isset($choice['affectedId']) ? ($this->objects[(int) $choice['affectedId']] ?? null) : null;
        $of = isset($choice['ofId']) ? ($this->objects[(int) $choice['ofId']] ?? null) : null;
        $fx = new EffectContext(
            $choice['effect'],
            $source,
            $self,
            (int) $choice['controller'],
            (int) $choice['x'],
            $choice['target'],
            $choice['sourceIncarnation'],
            (int) $choice['amount'],
            $this->seatOrder()->opponentsOf((int) $choice['controller']),
            $affected,
        );
        $this->createTokens(
            (int) $choice['for'],
            $fx,
            $choice['copy'],
            (bool) $choice['transformed'],
            $of,
            $ruleKey,
        );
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
     * All `enter` replacement rules matching `$object` entering under `$seat`'s control.
     *
     * @return array<string, array{0: GameObject, 1: array}>
     */
    private function matchingEntersInstead(GameObject $object, int $seat, bool $cast): array
    {
        $matching = [];
        foreach ($this->replacements('enter', $seat) as $key => [$holder, $rule]) {
            if (! (($rule['uncast'] ?? false) && $cast) && ! (($rule['nontoken'] ?? false) && $object->printed()->isToken()) && $this->matchesFilter($object->printed(), $rule['kind'])) {
                $matching[$key] = [$holder, $rule];
            }
        }

        return $matching;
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
        foreach ($this->matchingEntersInstead($object, $seat, $cast) as [$holder, $rule]) {
            $this->log("{$holder->name()} changes how {$object->printed()->name} enters.");

            return [$rule['how'], $holder->controller];
        }

        return null;
    }

    /** Completes a permanent's entry after the affected player chose an `enter` replacement (CR 616.1). */
    private function applyChosenEnterReplacement(array $choice, string $ruleKey): void
    {
        $object = $this->objects[(int) $choice['object']];
        $controller = (int) $choice['controller'];
        $tapped = (bool) $choice['tapped'];
        $entryState = (array) $choice['entryState'];
        $matching = $this->matchingEntersInstead($object, $controller, isset($entryState['cast']));
        if (isset($matching[$ruleKey])) {
            [$holder, $rule] = $matching[$ruleKey];
            $this->log("{$holder->name()} changes how {$object->printed()->name} enters.");
            if ($rule['how'] === 'exiled') {
                if ($object->zone !== GameObject::EXILE) {
                    $this->moveTo($object, GameObject::EXILE);
                }

                return;
            }
            $controller = $rule['how'] === 'yours' ? $holder->controller : $controller;
            $tapped = $tapped || $rule['how'] === 'attacking';
            $entryState = ['replaced' => true] + ($rule['how'] === 'attacking' ? ['tapped' => true, 'attacking' => in_array($this->step, [Step::DeclareAttackers, Step::DeclareBlockers], true)] : []) + $entryState;
        } else {
            $entryState = ['replaced' => true] + $entryState;
        }
        $this->putOntoBattlefield(
            $object,
            $controller,
            (bool) $choice['triggers'],
            (bool) $choice['faceDown'],
            (bool) $choice['kicked'],
            (int) $choice['x'],
            (bool) $choice['transformed'],
            $tapped,
            $choice['payLife'] ?? null,
            $entryState,
        );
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

    /** If a `steal` token replacement redirects tokens from `$seat`, returns the new controller. */
    private function tokenControllerInstead(int $seat): int
    {
        foreach ($this->replacements('create', $seat) as [$holder, $rule]) {
            if ($rule['steal'] ?? false) {
                $this->log("{$holder->name()} redirects tokens to {$this->players[$holder->controller]->name}'s control.");

                return $holder->controller;
            }
        }

        return $seat;
    }

    /**
     * Replaces a player's life total dropping to 0 or less (e.g. Enduring Angel).
     *
     * @param int $seat
     *
     * @return bool Whether a replacement prevented 0-or-less life.
     */
    private function checkZeroLifeReplacement(int $seat): bool
    {
        if ($this->players[$seat]->life > 0) {
            return false;
        }
        foreach ($this->replacements('zero_life', $seat) as [$holder, $rule]) {
            $transformed = false;
            if (($rule['transformSelf'] ?? false) && $holder->zone === GameObject::BATTLEFIELD && $holder->printed()->back !== null) {
                $before = $holder->transformed;
                $this->turnOver($holder);
                $transformed = $holder->transformed !== $before;
            }
            $this->players[$seat]->life = (int) ($rule['life'] ?? 3);
            $this->emit(GameEvent::LIFE_CHANGED, ['seat' => $seat, 'delta' => $this->players[$seat]->life, 'life' => $this->players[$seat]->life]);
            $this->log("{$holder->name()} replaces {$this->players[$seat]->name}'s life dropping to 0 or less (life becomes {$this->players[$seat]->life}).");
            if (($rule['loseIfNot'] ?? false) && ! $transformed) {
                $this->players[$seat]->lost = true;
                $this->log("{$holder->name()} didn't transform; {$this->players[$seat]->name} loses the game.");
            }

            return true;
        }

        return false;
    }
}
