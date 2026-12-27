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

/**
 * Puts counters on permanents: how many it becomes, and what triggers on it.
 *
 * Every counter put on a permanent goes through {@see putCounters()}, so what
 * doubles counters and what waits for them see all of them. Taking counters
 * off changes nothing else and is {@see GameObject::addCounters()}.
 *
 * Used by {@see Game}. What a card says about counters is read by {@see CounterText}.
 *
 * @since 0.8.0
 */
trait Counters
{
    /** Counters that are worse for whoever has them. */
    public const array HARMFUL_COUNTERS = ['-1/-1', 'stun', 'finality', 'age', 'doom'];

    /**
     * Puts counters on an object, as many as it becomes.
     *
     * @param GameObject $object
     * @param string     $kind
     * @param int        $n
     * @param int|null   $by     Whose doing it is; its controller's when null.
     * @param bool       $paid   Whether they are a cost, which is no effect.
     *
     * @return int How many were put on it.
     */
    private function putCounters(GameObject $object, string $kind, int $n, ?int $by = null, bool $paid = false): int
    {
        if ($n <= 0 || $this->hasKeyword($object, "can't have any counters") || $this->hasKeyword($object, "can't have {$kind} counters")) {
            return 0;
        }
        if ($object->zone !== GameObject::BATTLEFIELD) {
            $object->addCounters($kind, $n);

            return $n;
        }
        $n = $this->countersBecome($object, $kind, $n, $by ?? $object->controller, $paid);
        $object->addCounters($kind, $n);
        if ($n !== 0) {
            $this->emit(Protocol\GameEvent::COUNTERS_CHANGED, [
                'id' => $object->id,
                'kind' => $kind,
                'delta' => $n,
                'total' => $object->counter($kind),
            ]);
        }
        $this->countersWerePut($object, $kind, $n, $by ?? $object->controller);

        return $n;
    }

    /**
     * Takes counters off an object, however that comes to be.
     *
     * @param GameObject $object
     * @param string     $kind
     * @param int        $n
     *
     * @return void
     */
    private function takeOff(GameObject $object, string $kind, int $n): void
    {
        $n = min($n, $object->counter($kind));
        if ($n <= 0) {
            return;
        }
        $object->addCounters($kind, -$n);
        if ($object->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        $this->happens("shed:{$kind}", $object->controller, $object);
        // `Whenever one or more loyalty counters are removed from CARDNAME`, and `Whenever a +1/+1 counter is removed from CARDNAME`.
        $this->tell('one:shed', $object->controller, $object, ['how' => ['all', $kind], 'amount' => $n]);
        for ($i = 0; $i < $n; $i++) {
            $this->tell('one:shed', $object->controller, $object, ['how' => ['each', $kind], 'amount' => 1]);
        }
    }

    /**
     * How many counters are put on a permanent instead (rule 614.1a): what
     * adds one is applied before what doubles, which is what a player would
     * choose for counters that help.
     *
     * @param GameObject $object
     * @param string     $kind
     * @param int        $n
     * @param int        $by
     * @param bool       $paid
     *
     * @return int
     */
    private function countersBecome(GameObject $object, string $kind, int $n, int $by, bool $paid): int
    {
        $more = 0;
        $times = $half = 1;
        foreach (in_array($object->id, $this->battlefield, true) ? $this->rulers() : [...$this->rulers(), $object] as $permanent) {
            foreach ($this->keywords($permanent) as $word) {
                if (! preg_match('/^counters \{(.+?)\} (\S+(?: \S+)?) (plus|minus|times|half) (\d)( you| opp)?( effect)?(?: players)?$/', $word, $m)
                    || $m[2] !== 'any' && $m[2] !== $kind || ($m[5] ?? '') !== '' && ($permanent->controller !== $by) === ($m[5] === ' you') || isset($m[6]) && $paid
                    // As it enters, only what a permanent says of itself is about itself (rule 614.12).
                    || ($m[1] === 'self' ? $permanent->id !== $object->id : $permanent === $object && ! in_array($permanent->id, $this->battlefield, true) || ! $this->selects($object, Selector::group($m[1]), $permanent->controller, $permanent))) {
                    continue;
                }
                match ($m[3]) {
                    'plus' => $more += (int) $m[4],
                    'minus' => $more -= (int) $m[4],
                    'times' => $times *= (int) $m[4],
                    'half' => $half *= (int) $m[4],
                };
            }
        }

        // What doubles itself every turn must not hold up the other matches.
        return intdiv(min(self::MOST_COUNTERS, max(0, $n + $more) * $times), $half);
    }

    /**
     * How many poison or energy counters a player gets instead: `on a permanent or player`.
     *
     * @param int    $n
     * @param string $kind
     * @param int    $by   Whose doing it is.
     *
     * @return int
     */
    private function playerCountersBecome(int $n, string $kind, int $by, int $who): int
    {
        // Solemnity: `Players can't get counters.`
        if ($n > 0 && ($this->isRuled('counters none', $who) || $kind === 'poison' && $this->isRuled('counters poison', $who))) {
            return 0;
        }
        // Melira, the Living Cure: `… instead you get one poison counter and you can't get additional poison counters this turn.`
        if ($n > 0 && $kind === 'poison') {
            if (array_filter($this->happened, fn (array $fact) => $fact[0] === 'poisoned once' && $fact[1] === $who) !== []) {
                return 0;
            }
            if ($this->isRuled('counters poison_once', $who)) {
                $this->happened[] = ['poisoned once', $who, 0, ''];
                $n = 1;
            }
        }
        foreach ($n > 0 ? $this->rulers() : [] as $permanent) {
            foreach ($this->keywords($permanent) as $word) {
                if (preg_match('/^counters \{.+\} (\w+) (times|half|plus) (\d) (you|opp|got)(?: effect)? players$/', $word, $m) && in_array($m[1], ['any', $kind], true) && ($m[4] === 'got' ? $permanent->controller === $who : ($permanent->controller === $by) === ($m[4] === 'you'))) {
                    $n = $m[2] === 'half' ? intdiv($n, (int) $m[3]) : min(self::MOST_COUNTERS, $m[2] === 'plus' ? $n + (int) $m[3] : $n * (int) $m[3]);
                }
            }
        }

        if ($n > 0) {
            $this->tell('did:countered', $by, null, ['amount' => $n]);
        }

        return $n;
    }

    /**
     * How many tokens a player creates instead.
     *
     * @param int $seat
     * @param int $n
     *
     * @return int
     */
    private function tokensBecome(int $seat, int $n): int
    {
        foreach ($n > 0 ? $this->rulers() : [] as $permanent) {
            foreach (preg_grep($permanent->controller === $seat ? '/^(?:all )?tokens times \d$/' : '/^all tokens times \d$/', $this->keywords($permanent)) as $word) {
                $n = min(self::MOST_TOKENS, $n * (int) substr($word, -1));
            }
        }

        return $n;
    }

    /**
     * Writes down that counters were put on a permanent, and triggers what waits for it.
     *
     * @param GameObject $object
     * @param string     $kind
     * @param int        $n
     * @param int        $by
     *
     * @return void
     */
    private function countersWerePut(GameObject $object, string $kind, int $n, int $by): void
    {
        if ($n <= 0) {
            return;
        }
        $this->happens('countered', $by, $object);
        $this->happens("countered:{$kind}", $by, $object);
        $this->happens('got', $object->controller, $object);
        $this->happens("got:{$kind}", $object->controller, $object);
        if ($object->controller === $by && $this->isCreature($object)) {
            $this->happened[] = ["given {$kind}", $by, $n, ''];
        }
        [$before, $this->countersPut] = [$this->countersPut, [$kind, $by]];
        $amount = $this->eventAmount;
        $this->eventAmount = $n;
        $this->announce('counters_put', $this->watchers(), $object->id);
        $this->tell('one:counted', $object->controller, $object, ['how' => ["counter:{$kind}"], 'amount' => $n, 'before' => $object->counter($kind) - $n]);
        // `Whenever a +1/+1 counter is put on CARDNAME, …`: once for each.
        $waiting = array_filter($this->permanents(), fn (GameObject $permanent) => $permanent->definition()->triggersOn('counter_put') !== []);
        for ($i = 0; $i < min($n, self::MOST_TOKENS) && $waiting !== []; $i++) {
            $this->announce('counter_put', $waiting, $object->id);
        }
        [$this->countersPut, $this->eventAmount] = [$before, $amount];
    }

    /**
     * Whether counters just put on a permanent are those a trigger waits for.
     *
     * @param array      $ability
     * @param GameObject $source
     * @param int        $context The permanent they were put on.
     *
     * @return bool
     */
    private function waitsForCounters(array $ability, GameObject $source, int $context): bool
    {
        [$kind, $by] = $this->countersPut ?? ['', -1];

        return ($ability['counterKind'] === 'any' || $ability['counterKind'] === $kind)
            && (! ($ability['byYou'] ?? false) || $by === $source->controller)
            && (! ($ability['onItself'] ?? false) || $context === $source->id)
            && (! ($ability['firstTime'] ?? false) || count(array_filter($this->happened, fn (array $fact) => $fact[2] === $context && $fact[0] === 'countered'.($ability['counterKind'] === 'any' ? '' : ":{$kind}"))) === 1);
    }

    /**
     * The counters a permanent has, or had as it last was on the battlefield.
     *
     * @param GameObject $object
     *
     * @return array<string, int>
     */
    private function countersOf(GameObject $object): array
    {
        $known = $object->zone === GameObject::BATTLEFIELD || $object->lastKnownDamage === [] ? $object->counters
            : (array) ($object->lastKnownDamage[array_key_last($object->lastKnownDamage)]['object']['counters'] ?? []);

        return array_filter($known);
    }

    /** Writes down how many counters were taken off, for `for each charge counter removed this way`. */
    private function tookOff(string $kind, int $n, int $seat): void
    {
        array_push($this->happened, ['uncounted', $seat, $n, ''], ["uncounted:{$kind}", $seat, $n, '']);
    }

    /**
     * Takes counters off a permanent.
     *
     * @param GameObject $object
     * @param string     $kind   `any` for what hurts first from your own, what helps first from another's.
     * @param int|null   $n      All of them when null.
     * @param int        $seat   Who takes them.
     *
     * @return array<string, int> Which were taken.
     */
    private function takeCounters(GameObject $object, string $kind, ?int $n, int $seat): array
    {
        $kinds = array_keys(array_filter($object->counters));
        $harmful = array_values(array_intersect($kinds, self::HARMFUL_COUNTERS));
        $helpful = array_values(array_diff($kinds, $harmful));
        $taken = [];
        foreach ($kind !== 'any' ? [$kind] : ($object->controller === $seat ? [...$harmful, ...$helpful] : [...$helpful, ...$harmful]) as $one) {
            $take = min($object->counter($one), $n === null ? PHP_INT_MAX : $n - array_sum($taken));
            if ($take > 0) {
                $this->takeOff($object, $one, $take);
                $taken[$one] = $take;
                $this->happens('uncountered', $seat, $object);
                $this->tookOff($one, $take, $seat);
            }
        }
        if (isset($taken['time'])) {
            $this->timeRunsOut($object);
        }

        return $taken;
    }
}
