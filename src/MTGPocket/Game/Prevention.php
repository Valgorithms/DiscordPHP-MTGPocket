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
 * What prevents damage as it would be dealt (rule 615), and what damage can't
 * be prevented: the rules {@see PreventText} reads, of permanents and of what
 * has resolved before.
 *
 * Damage dealt at once is prevented at once: what follows from it (`remove
 * that many +1/+1 counters from it`) happens once, for all of it, after the
 * whole batch is dealt.
 *
 * @since 0.8.0
 */
trait Prevention
{
    private const int MOST_DAMAGE = 1000000;

    /** Effects that follow from damage at once, with nothing to choose. */
    private const array AT_ONCE = ['damage', 'counters', 'remove_counters', 'gain_life', 'lose_life', 'draw', 'mill', 'token', 'destroy', 'exile'];

    /**
     * What spells and abilities prevent, until it is over or used up: who made it, its `rule`, `it` it was aimed at,
     * the source `chosen`, how much is `left` to prevent, whether it is used up by the `next` damage, and what follows.
     *
     * @var list<array{source: int, incarnation: int, controller: int, rule: array, lasts: string, turn: int, it?: string|null, chosen?: string, left?: int, next?: bool, after?: array}>
     */
    public array $barriers = [];

    /** @var array<string, array{by: array, amount: int, source: GameObject, target: string}> What the batch being dealt had prevented, that something follows from. */
    private array $prevented = [];

    /** `barrier` */
    private function effectBarrier(EffectContext $fx): void
    {
        $effect = $fx->effect;
        $aimed = $fx->target;
        if (isset($effect['rule']['onto']) && ! str_contains($effect['rule']['onto'], ':')) {
            $worn = $this->objects[$fx->self->attachedTo ?? $fx->source->lastKnownDamage[$fx->sourceIncarnation ?? $fx->source->incarnation]['object']['attachedTo'] ?? -1] ?? null;
            $onto = match ($effect['rule']['onto']) {
                'you' => "p:{$fx->controller}",
                'self' => $fx->self === null ? null : "o:{$fx->self->id}:{$fx->self->incarnation}",
                'worn' => $worn === null ? null : "o:{$worn->id}:{$worn->incarnation}",
                default => $fx->target === null ? null : $this->freezeChosenTargets([$fx->target])[0],
            };
            if ($onto === null) {
                return;
            }
            // What is protected may be the target before it.
            $aimed = $effect['rule']['onto'] === 'it' ? $effect['with'] ?? null : $fx->target;
            $effect['rule']['onto'] = $onto;
            $effect += $aimed === null ? [] : ['it' => $aimed];
        }
        // `If damage is prevented this way, CARDNAME deals that much damage to any target.`
        if (($effect['hits'] ?? null) === true) {
            [$effect['hits'], $aimed] = [$fx->target === null ? null : $this->freezeChosenTargets([$fx->target])[0], $effect['with'] ?? null];
            $effect += $aimed === null ? [] : ['it' => $aimed];
        }
        if (isset($effect['choose'])) {
            $kind = '{'.$effect['choose'].'}';
            $as = $this->askingAs($fx->source, $fx->controller);
            $sources = array_values(array_filter(
                [...array_filter(array_column($this->stack, 'object'), fn (int $id) => $this->objects[$id]->zone === GameObject::STACK && $id !== $fx->source->id), ...$this->battlefield],
                fn (int $id) => $this->objectFits($this->objects[$id], $kind, null, $as),
            ));
            if ($sources === []) {
                return;
            }
            // The one chosen comes back as the target; what it was aimed at is kept.
            $this->askForOne($fx->controller, $fx->source, 'source', array_values(array_unique($sources)), false, array_diff_key($effect, ['choose' => 1, 'target' => 1, 'sameTarget' => 1, 'with' => 1]) + ['it' => $aimed]);

            return;
        }
        $entry = [
            'source' => $fx->source->id, 'incarnation' => $fx->sourceIncarnation ?? $fx->source->incarnation, 'controller' => $fx->controller,
            'rule' => $effect['rule'], 'lasts' => $effect['lasts'], 'turn' => $this->turn,
        ] + (isset($effect['amount']) ? ['left' => $fx->amount] : []) + array_intersect_key($effect, ['next' => 1, 'after' => 1, 'hits' => 1]);
        if (isset($entry['left']) && $entry['left'] <= 0) {
            return;
        }
        foreach (['plus', 'minus'] as $by) {
            if (is_string($entry['rule']['becomes'][$by] ?? null)) {
                $entry['rule']['becomes'][$by] = $this->quantity($entry['rule']['becomes'][$by], $fx->source, $fx->controller, $entry['incarnation']);
            }
        }
        if (isset($entry['rule']['take']) && is_string($entry['rule']['take']) && ! str_starts_with($entry['rule']['take'], 'half ')) {
            $entry['rule']['take'] = $this->quantity($entry['rule']['take'], $fx->source, $fx->controller, $entry['incarnation']);
        }
        // `Sacrifice CARDNAME: … dealt to enchanted creature this turn`: what it is attached to, or was.
        if (in_array('worn', [...$entry['rule']['to'] ?? [], ...$entry['rule']['by'] ?? []], true)) {
            $on = $this->objects[$fx->self->attachedTo ?? $fx->source->lastKnownDamage[$entry['incarnation']]['object']['attachedTo'] ?? -1] ?? null;
            if ($on?->zone !== GameObject::BATTLEFIELD) {
                return;
            }
            foreach (array_intersect(['to', 'by'], array_keys($entry['rule'])) as $role) {
                $entry['rule'][$role] = array_map(fn (string $who) => $who === 'worn' ? 'it' : $who, $entry['rule'][$role]);
            }
            $entry['it'] = "o:{$on->id}:{$on->incarnation}";
        }
        if (in_array('chosen', $entry['rule']['by'] ?? [], true)) {
            $entry += ['chosen' => (string) $fx->target, 'it' => $effect['it'] ?? null];
            if (in_array('it', $entry['rule']['to'] ?? [], true) && $entry['it'] === null) {
                return;
            }
            $this->barriers[] = $entry;

            return;
        }
        if (isset($effect['spread'])) {
            $spread = array_map(fn (string $kind) => $this->countedOut($kind, $fx->source, $fx->controller, null, $fx->sourceIncarnation, $fx->target), $effect['spread']);
            foreach ($this->permanents() as $object) {
                if (array_filter($spread, fn (string $kind) => $kind[0] === '{' && $this->isOfType($object, $kind, $this->askingAs($fx->source, $fx->controller))) !== []) {
                    $this->barriers[] = $entry + ['it' => "o:{$object->id}:{$object->incarnation}"];
                }
            }
            foreach (array_keys($this->players) as $seat) {
                if (in_array('player', $effect['spread'], true) || in_array($seat === $fx->controller ? 'you' : 'opp', $effect['spread'], true)) {
                    $this->barriers[] = $entry + ['it' => "p:{$seat}"];
                }
            }

            return;
        }
        $aimed = in_array('it', [...$entry['rule']['to'] ?? [], ...$entry['rule']['by'] ?? []], true);
        $spell = array_values(array_filter($this->stack, fn (array $item) => "s:{$item['id']}" === $fx->target))[0]['object'] ?? null;
        $it = $entry['it'] ?? $effect['it'] ?? ($spell !== null ? "o:{$spell}:{$this->objects[$spell]->incarnation}" : null) ?? ($fx->affected !== null ? "o:{$fx->affected->id}:{$fx->affected->incarnation}" : (str_starts_with((string) $fx->target, 'p:') ? $fx->target : null));
        if (($aimed || ($entry['rule']['not'] ?? false)) && $it === null) {
            return;
        }
        $this->barriers[] = $entry + ['it' => $it];
        $this->log(match (true) {
            $effect['rule']['cannot'] ?? false => "Some damage can't be prevented now.",
            isset($effect['rule']['onto']) => "Damage will be dealt to {$this->describeTarget($effect['rule']['onto'])} instead.",
            default => "{$fx->source->name()} will ".(isset($effect['rule']['else']) ? 'replace' : 'prevent').' damage.',
        });
    }

    /** `The damage can't be prevented.`: what this one deals. */
    private function makeCertain(bool $certain, EffectContext $fx): void
    {
        if ($certain) {
            $this->barriers[] = [
                'source' => $fx->source->id, 'incarnation' => $fx->sourceIncarnation ?? $fx->source->incarnation, 'controller' => $fx->controller,
                'rule' => ['cannot' => true, 'by' => ['self']], 'lasts' => 'turn', 'turn' => $this->turn,
            ];
        }
    }

    /** An ability's source as its controller has it, though a card in a graveyard has none. */
    private function askingAs(GameObject $source, int $controller): GameObject
    {
        if ($source->controller === $controller) {
            return $source;
        }
        $as = clone $source;
        $as->controller = $controller;

        return $as;
    }

    /**
     * Every rule about damage there is now: those of permanents, then what was made before.
     *
     * @return list<array> As {@see $barriers}, those made before with their `index`.
     */
    private function damageRules(): array
    {
        $rules = [];
        foreach ($this->rulers() as $object) {
            foreach ($object->definition()->triggersOn('prevent') as $ability) {
                if ($this->gained($object, $ability) && (! isset($ability['if']) || $this->conditionMet($ability['if'], $object, $object->controller))) {
                    $rules[] = ['source' => $object->id, 'incarnation' => $object->incarnation, 'controller' => $object->controller, 'rule' => $ability['rule'], 'lasts' => 'always'] + array_intersect_key($ability, ['after' => 1]);
                }
            }
        }
        foreach ($this->barriers as $index => $entry) {
            if ($entry['lasts'] !== 'stays' || $this->objects[$entry['source']]->zone === GameObject::BATTLEFIELD && $this->objects[$entry['source']]->incarnation === $entry['incarnation']) {
                $rules[] = $entry + ['index' => $index];
            }
        }

        return $rules;
    }

    /**
     * Whether a rule is about this damage.
     *
     * @param array      $entry  One of {@see damageRules()}.
     * @param GameObject $source What deals the damage, or what it was as it left.
     * @param string     $target
     * @param bool       $combat
     *
     * @return bool
     */
    private function isAbout(array $entry, GameObject $source, string $target, bool $combat): bool
    {
        $rule = $entry['rule'];
        if (isset($rule['combat']) && $rule['combat'] !== $combat) {
            return false;
        }
        $made = $this->objects[$entry['source']];
        $as = $this->askingAs($made, $entry['controller']);
        $hurt = $target[0] === 'o' ? $this->targetObject($target) : null;
        $same = fn (?string $one, GameObject $object) => $one === "o:{$object->id}:{$object->incarnation}";
        $itself = fn (GameObject $object) => $object->id === $made->id && $object->incarnation === $entry['incarnation'];
        $to = $by = true;
        if (isset($rule['to'])) {
            $to = array_filter($rule['to'], fn (string $who) => $hurt === null ? match ($who) {
                'you' => $target === "p:{$entry['controller']}",
                'opp' => $target !== "p:{$entry['controller']}",
                'player' => true,
                'it' => $target === ($entry['it'] ?? null),
                'worn' => $made->enchantedPlayer !== null && $target === "p:{$made->enchantedPlayer}",
                default => false,
            } : match ($who) {
                'self' => $itself($hurt),
                'worn' => $made->attachedTo === $hurt->id,
                'it' => $same($entry['it'] ?? null, $hurt),
                'you', 'opp', 'player' => false,
                default => $this->isOfType($hurt, $who, $as),
            }) !== [];
        }
        if (isset($rule['by'])) {
            $by = $this->isDealtBy($rule['by'], $entry, $source, $made, $as);
            // `creatures other than target creature`
            $by = $by && ! (($rule['not'] ?? false) && $same($entry['it'] ?? null, $source));
        }
        if (isset($rule['except'])) {
            $by = $by && ! $this->isDealtBy($rule['except'], $entry, $source, $made, $as);
        }

        return ($rule['either'] ?? false) ? $to || $by : $to && $by;
    }

    /** Whether damage from a source is by any of these; see {@see isAbout()}. */
    private function isDealtBy(array $whom, array $entry, GameObject $source, GameObject $made, GameObject $as): bool
    {
        $same = fn (?string $one) => $one === "o:{$source->id}:{$source->incarnation}";

        return array_filter($whom, fn (string $who) => match (true) {
            $who === 'self' => $source->id === $made->id && $source->incarnation === $entry['incarnation'],
            $who === 'worn' => $made->attachedTo === $source->id,
            $who === 'it' => $same($entry['it'] ?? null),
            $who === 'chosen' => $same($entry['chosen'] ?? null),
            $who === 'facing' => ($this->blockers[$source->id] ?? null) === $made->id || in_array($made->id, $this->extraBlocks[$source->id] ?? [], true),
            str_starts_with($who, 'spell ') => $this->isSpell($source) && $this->objectFits($source, substr($who, 6), null, $as),
            default => $this->objectFits($source, $who, null, $as),
        }) !== [];
    }

    /** Whether a source of damage is a spell, which has left the stack when its damage waited. */
    private function isSpell(GameObject $source): bool
    {
        return $source->zone === GameObject::STACK || $source->zone !== GameObject::BATTLEFIELD && ! $source->printed()->isPermanentCard();
    }

    /**
     * Whether damage can be prevented at all (rule 615.12).
     *
     * @param GameObject $source
     * @param string     $target
     * @param bool       $combat
     * @param array|null $rules  See {@see damageRules()}, when they are known already.
     *
     * @return bool
     */
    private function canPrevent(GameObject $source, string $target, bool $combat, ?array $rules = null): bool
    {
        if ($this->unpreventableTurn === $this->turn) {
            return false;
        }
        foreach ($rules ?? $this->damageRules() as $entry) {
            if (($entry['rule']['cannot'] ?? false) && $this->isAbout($entry, $source, $target, $combat)) {
                return false;
            }
        }

        return true;
    }

    /**
     * How much of some damage is dealt after what the rules prevent of it.
     *
     * All of it first, so that nothing is used up in vain; then what each rule takes off, and what is used up last.
     *
     * @param GameObject $source
     * @param string     $target
     * @param int        $amount
     * @param bool       $combat
     * @param array      $rules      See {@see damageRules()}.
     * @param bool       $canPrevent Without it, only what replaces the damage with something `else` counts.
     *
     * @return int
     */
    private function afterPrevention(GameObject $source, string $target, int $amount, bool $combat, array $rules, bool $canPrevent = true): int
    {
        $rank = fn (array $entry) => match (true) {
            isset($entry['left']) => 3,
            isset($entry['next']) => 4,
            isset($entry['rule']['take']) || isset($entry['rule']['leave']) => 2,
            default => isset($entry['after']) ? 0 : 1,
        };
        $rules = array_filter($rules, fn (array $entry) => ! ($entry['rule']['cannot'] ?? isset($entry['rule']['becomes']) || isset($entry['rule']['onto'])) && ($canPrevent || isset($entry['rule']['else'])) && $this->isAbout($entry, $source, $target, $combat));
        usort($rules, fn (array $a, array $b) => $rank($a) <=> $rank($b));
        foreach ($rules as $entry) {
            $take = $entry['rule']['take'] ?? null;
            $prevents = min($amount, match (true) {
                isset($entry['left']) => $entry['left'],
                isset($entry['rule']['leave']) => max(0, $amount - $entry['rule']['leave']),
                $take === 'half up' => intdiv($amount + 1, 2),
                $take === 'half down' => intdiv($amount, 2),
                is_string($take) => max(0, $this->quantity($take, $this->objects[$entry['source']], $entry['controller'], $entry['incarnation'])),
                default => $take ?? $amount,
            });
            if ($prevents <= 0) {
                continue;
            }
            $amount -= $prevents;
            $this->log("{$prevents} damage from {$source->name()} to {$this->describeTarget($target)} is ".(isset($entry['rule']['else']) ? 'replaced.' : 'prevented.'));
            if (isset($entry['after'])) {
                $key = implode(' ', [$entry['source'], $entry['index'] ?? 'own', $entry['after']['text'], $target, $source->controller, isset($entry['rule']['by']) ? $source->id : '']);
                $this->prevented[$key] ??= ['by' => $entry, 'amount' => 0, 'source' => $source, 'target' => $target];
                $this->prevented[$key]['amount'] += $prevents;
            }
            if (isset($entry['index'])) {
                if (isset($entry['left']) && ($this->barriers[$entry['index']]['left'] -= $prevents) <= 0 || isset($entry['next'])) {
                    unset($this->barriers[$entry['index']]);
                }
            }
            if ($amount === 0) {
                break;
            }
        }

        return $amount;
    }

    /**
     * Who is dealt some damage instead: `All damage that would be dealt to you is dealt to enchanted creature instead.` (rule 614.9)
     *
     * Each rule moves the same damage once, and only to a player or to a permanent that is still there and can be dealt damage.
     *
     * @param GameObject $source
     * @param string     $target
     * @param int        $amount
     * @param bool       $combat
     *
     * @return list<array{0: string, 1: int}> Each target and how much of it.
     */
    private function redirected(GameObject $source, string $target, int $amount, bool $combat): array
    {
        $left = [[$target, $amount, []]];
        $dealt = [];
        while ($left !== []) {
            [$target, $amount, $used] = array_shift($left);
            $moves = [];
            // Asked anew each time, as what is used up is gone.
            foreach ($this->damageRules() as $entry) {
                $key = implode(' ', [$entry['source'], $entry['incarnation'], json_encode([$entry['rule'], $entry['it'] ?? null, $entry['chosen'] ?? null])]);
                if (isset($entry['rule']['onto']) && ! in_array($key, $used, true) && ($onto = $this->movesOnto($entry)) !== null && $onto !== $this->pinTarget($target) && $this->isAbout($entry, $source, $target, $combat)) {
                    $moves[] = [isset($entry['next']) ? 2 : (isset($entry['left']) ? 1 : 0), $entry, $onto, $key];
                }
            }
            if ($moves === [] || $amount <= 0) {
                $dealt[] = [$target, $amount];

                continue;
            }
            usort($moves, fn (array $a, array $b) => $a[0] <=> $b[0]);
            [, $entry, $onto, $key] = $moves[0];
            $moved = min($amount, $entry['left'] ?? $amount);
            $this->log("{$moved} damage from {$source->name()} to {$this->describeTarget($target)} is dealt to {$this->describeTarget($onto)} instead.");
            if (isset($entry['index']) && (isset($entry['next']) || isset($entry['left']) && ($this->barriers[$entry['index']]['left'] -= $moved) <= 0)) {
                array_splice($this->barriers, $entry['index'], 1);
            }
            $left[] = [$onto, $moved, [...$used, $key]];
            if ($moved < $amount) {
                // That rule is used up, and another one like it may move the rest.
                $left[] = [$target, $amount - $moved, $used];
            }
        }

        return $dealt;
    }

    /** Whom a rule moves damage to now, if they can be dealt it. */
    private function movesOnto(array $entry): ?string
    {
        $made = $this->objects[$entry['source']];
        $onto = match ($entry['rule']['onto']) {
            'you' => "p:{$entry['controller']}",
            'self' => "o:{$made->id}:{$entry['incarnation']}",
            'worn' => $made->attachedTo === null ? null : $this->pinTarget("o:{$made->attachedTo}"),
            default => $entry['rule']['onto'],
        };
        if ($onto === null || $onto[0] === 'p') {
            return $onto;
        }
        $object = $this->targetObject($onto);

        return $object?->zone === GameObject::BATTLEFIELD && ($this->isCreature($object) || $object->definition()->isPlaneswalker() || $object->definition()->isBattle()) ? $onto : null;
    }

    /** Assignments of damage as {@see startDamageBatch()} takes them, with those that are dealt to someone else. */
    private function whereDealt(array $assignments): array
    {
        if (array_filter($this->damageRules(), fn (array $entry) => isset($entry['rule']['onto'])) === []) {
            return $assignments;
        }
        $dealt = [];
        foreach ($assignments as $assignment) {
            foreach ($this->redirected($assignment[0], $assignment[1], $assignment[2], $assignment[3]) as [$target, $amount]) {
                $dealt[] = array_replace($assignment, [1 => $target, 2 => $amount]);
            }
        }

        return $dealt;
    }

    /**
     * Applicable damage-modification (`becomes`) replacement rules keyed by stable rule key.
     *
     * @param GameObject $source
     * @param string     $target
     * @param bool       $combat
     * @param array      $rules
     * @param string[]   $used
     *
     * @return array<string, array>
     */
    private function applicableDamageBecomes(GameObject $source, string $target, bool $combat, array $rules, array $used = []): array
    {
        $found = [];
        foreach ($rules as $idx => $entry) {
            if (! isset($entry['rule']['becomes']) || ! $this->isAbout($entry, $source, $target, $combat)) {
                continue;
            }
            $key = "{$entry['source']}:{$entry['incarnation']}:".($entry['index'] ?? "s{$idx}");
            if (! in_array($key, $used, true)) {
                $found[$key] = $entry;
            }
        }

        return $found;
    }

    /** Whether ≥2 damage-modification rules are non-commuting (distinct operations, e.g. `times` vs `plus`). */
    private static function hasNonCommutingDamageBecomes(array $becomes): bool
    {
        if (count($becomes) <= 1) {
            return false;
        }
        $ops = array_unique(array_map(fn (array $entry): string => (string) key($entry['rule']['becomes']), $becomes));

        return count($ops) > 1;
    }

    /** Applies one damage-modification (`becomes`) rule to `$amount`. */
    private function applySingleDamageBecomes(array $entry, int $amount): int
    {
        $how = key($entry['rule']['becomes']);
        $n = $entry['rule']['becomes'][$how];
        $n = is_string($n) && $how !== 'half' ? $this->quantity($n, $this->objects[$entry['source']], $entry['controller'], $entry['incarnation']) : $n;
        $dealt = min(self::MOST_DAMAGE, max(0, match ($how) {
            'minus' => $amount - $n,
            'least' => max($amount, $n),
            'times' => $amount * $n,
            'plus' => $amount + $n,
            'half' => intdiv($amount + ($n === 'up' ? 1 : 0), 2),
        }));
        if (isset($entry['index'], $entry['next'])) {
            unset($this->barriers[$entry['index']]);
        }

        return $dealt;
    }

    /** Applies the damage-modification rule chosen by the affected player (CR 616.1). */
    private function applyChosenDamageBecomesReplacement(array $choice, string $ruleKey): void
    {
        $source = $this->objects[(int) $choice['sourceId']];
        $target = (string) $choice['target'];
        $amount = (int) $choice['amount'];
        $combat = (bool) $choice['combat'];
        $prevention = (bool) $choice['prevention'];
        $damageKeywords = $choice['damageKeywords'];
        $used = (array) $choice['beyond'];
        $becomes = $this->applicableDamageBecomes($source, $target, $combat, $this->damageRules(), $used);
        if (isset($becomes[$ruleKey])) {
            $nextAmount = $this->applySingleDamageBecomes($becomes[$ruleKey], $amount);
            if ($nextAmount !== $amount) {
                $this->log("{$source->name()} deals {$nextAmount} damage to {$this->describeTarget($target)} instead of {$amount}.");
            }
            $amount = $nextAmount;
            $used[] = $ruleKey;
        }
        $this->applyDamage($source, $target, $amount, $combat, $prevention, $damageKeywords, $used);
    }

    /**
     * How much damage a source deals instead: `it deals double that damage instead`, `… that much damage plus 2`.
     *
     * In the order that is best for whoever is dealt it: less of it, doubled, then more of it, then half.
     *
     * @param GameObject $source
     * @param string     $target
     * @param int        $amount
     * @param bool       $combat
     * @param array      $rules  See {@see damageRules()}.
     * @param string[]   $used   Rules already applied to this damage event.
     *
     * @return int
     */
    private function damageBecomes(GameObject $source, string $target, int $amount, bool $combat, array $rules, array $used = []): int
    {
        $rules = array_values($this->applicableDamageBecomes($source, $target, $combat, $rules, $used));
        $order = ['minus' => 0, 'least' => 1, 'times' => 2, 'plus' => 3, 'half' => 4];
        usort($rules, fn (array $a, array $b) => $order[key($a['rule']['becomes'])] <=> $order[key($b['rule']['becomes'])]);
        $dealt = $amount;
        foreach ($rules as $entry) {
            // What doubles itself again and again must not hold up the other matches.
            $dealt = $this->applySingleDamageBecomes($entry, $dealt);
        }
        if ($dealt !== $amount) {
            $this->log("{$source->name()} deals {$dealt} damage to {$this->describeTarget($target)} instead of {$amount}.");
        }

        return $dealt;
    }

    /**
     * What follows from the damage that was prevented of the batch just dealt.
     *
     * @return array[] Steps that may ask a player something, for {@see followSteps()}.
     */
    private function followPrevented(): array
    {
        $asking = [];
        $this->barriers = array_values($this->barriers);
        [$prevented, $this->prevented] = [$this->prevented, []];
        foreach ($prevented as ['by' => $entry, 'amount' => $amount, 'source' => $source, 'target' => $target]) {
            $then = $entry['after'];
            // `If damage from a red source is prevented this way, …`
            if (isset($then['of']) && ! $this->objectFits($source, $then['of'], null, $this->objects[$entry['source']])) {
                continue;
            }
            $amount = match ($then['times'] ?? null) {
                'twice' => 2 * $amount,
                'half down' => intdiv($amount, 2),
                'half up' => intdiv($amount + 1, 2),
                default => $amount,
            };
            $hurt = $target[0] === 'o' ? $this->targetObject($target) : null;
            $made = $this->objects[$entry['source']];
            $this->followAtOnce($then, $made, $entry['controller'], $entry['incarnation'], $hurt->id ?? (int) substr($target, 2), ['seat' => $source->controller, 'to' => $source, 'amount' => $amount, 'how' => []] + ($hurt === null ? ['whose' => (int) substr($target, 2)] : []), $amount, asking: $asking, hits: $entry['hits'] ?? null);
        }

        return $asking;
    }

    /**
     * Does what follows from something that happened instead of something else
     * (rule 614.6): at once, unless that is an ability of its own.
     *
     * @param array                         $then        With `event`, `effects` and perhaps `waits`.
     * @param GameObject                    $made        What says so.
     * @param int                           $controller
     * @param int                           $incarnation The one of `$made`.
     * @param int                           $context     What it is about.
     * @param array                         $says        See {@see Happenings::whileTold()}.
     * @param int                           $amount
     * @param DepartureCharacteristics|null $was         What `$context` was, when it has left.
     * @param string|null                   $hits        What was targeted by what follows, whenever that was.
     * @param array[]|null                  $asking      Gets the steps for what may ask a player something, if that can wait.
     *
     * @return void
     */
    private function followAtOnce(array $then, GameObject $made, int $controller, int $incarnation, int $context, array $says, int $amount, ?DepartureCharacteristics $was = null, ?array &$asking = null, ?string $hits = null): void
    {
        [$told, $waiting] = [$this->told, $this->pendingTriggers];
        [$this->pendingTriggers, $this->told] = [[], $says];
        $this->trigger($made, $then['event'], $controller, $incarnation, $context, $was, null, [$then]);
        $follows = $this->pendingTriggers;
        [$this->told, $this->pendingTriggers] = [$told, $waiting];
        $before = [$this->touched, $this->handled, $this->handledBefore, $this->exiledNow, $this->lastDid];
        $this->lastDid = null;
        foreach ($follows as $ability) {
            if ($ability['kinds'] !== [] || ($then['waits'] ?? false) || $this->damageEffects !== [] && in_array('damage', array_column($ability['effects'], 'type'), true)) {
                // `When damage is prevented this way, …`: an ability of its own, with its targets.
                $this->pendingTriggers[] = ($hits === null ? [] : ['effects' => array_map(fn (array $effect) => ['target' => 'any'] + $effect, $ability['effects']), 'kinds' => ['any'], 'targets' => [$hits]]) + $ability + ['x' => $amount];

                continue;
            }
            if ($asking !== null && array_filter($ability['effects'], fn (array $effect) => ! in_array($effect['type'], self::AT_ONCE, true) || isset($effect['among'])) !== []) {
                array_push($asking, ...$this->insteadSteps($made, $controller, $ability['effects'], $amount, $incarnation, $hits));

                continue;
            }
            $self = $made->zone === GameObject::BATTLEFIELD && $made->incarnation === $incarnation ? $made : null;
            foreach ($ability['effects'] as $effect) {
                $this->applyEffect($effect, $made, $self, $controller, $amount, ($effect['hits'] ?? false) ? $hits : null, $incarnation);
            }
        }
        [$this->touched, $this->handled, $this->handledBefore, $this->exiledNow, $this->lastDid] = $before;
    }

    /**
     * What was prevented until now is prevented no more.
     *
     * @param string $ends `turn`, `combat` or `next turn`, when that is what ends or begins.
     */
    private function endBarriers(string $ends): void
    {
        $this->barriers = array_values(array_filter($this->barriers, fn (array $entry) => match ($entry['lasts']) {
            'turn' => $ends !== 'turn',
            'combat' => ! in_array($ends, ['combat', 'turn'], true),
            'next turn' => $ends !== 'next turn' || $entry['controller'] !== $this->active,
            default => $this->objects[$entry['source']]->zone === GameObject::BATTLEFIELD && $this->objects[$entry['source']]->incarnation === $entry['incarnation'],
        }));
    }

    /**
     * What a saved game says is prevented.
     *
     * @throws GameException When it is about objects or players there are not.
     *
     * @return list<array>
     */
    private function savedBarriers(mixed $saved): array
    {
        if (! is_array($saved) || ! array_is_list($saved)) {
            throw new GameException('Invalid saved damage prevention.');
        }
        foreach ($saved as $entry) {
            if (! is_array($entry) || ! isset($this->objects[$entry['source'] ?? -1]) || ! is_int($entry['incarnation'] ?? null) || ! isset($this->players[$entry['controller'] ?? -1])
                || ! is_array($entry['rule'] ?? null) || ! in_array($entry['lasts'] ?? null, ['turn', 'combat', 'next turn', 'stays'], true)
                || array_filter([$entry['it'] ?? null, $entry['chosen'] ?? null, $entry['hits'] ?? null, $entry['rule']['onto'] ?? null], fn (mixed $one) => $one !== null && (! is_string($one) || ! preg_match('/^(?:p:[01]|o:(\d+):\d+)$/D', $one, $m) || isset($m[1]) && ! isset($this->objects[(int) $m[1]]))) !== []
                || ! is_int($entry['left'] ?? 0) || isset($entry['after']) && ! is_array($entry['after']['effects'] ?? null)) {
                throw new GameException('Invalid saved damage prevention.');
            }
        }

        return $saved;
    }
}
