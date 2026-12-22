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
            $this->askForOne($fx->controller, $fx->source, 'source', array_values(array_unique($sources)), false, array_diff_key($effect, ['choose' => 1, 'target' => 1, 'sameTarget' => 1]) + ['it' => $fx->target]);

            return;
        }
        $entry = [
            'source' => $fx->source->id, 'incarnation' => $fx->sourceIncarnation ?? $fx->source->incarnation, 'controller' => $fx->controller,
            'rule' => $effect['rule'], 'lasts' => $effect['lasts'], 'turn' => $this->turn,
        ] + (isset($effect['amount']) ? ['left' => $fx->amount] : []) + array_intersect_key($effect, ['next' => 1, 'after' => 1]);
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
        $it = $entry['it'] ?? ($spell !== null ? "o:{$spell}:{$this->objects[$spell]->incarnation}" : null) ?? ($fx->affected !== null ? "o:{$fx->affected->id}:{$fx->affected->incarnation}" : (str_starts_with((string) $fx->target, 'p:') ? $fx->target : null));
        if (($aimed || ($entry['rule']['not'] ?? false)) && $it === null) {
            return;
        }
        $this->barriers[] = $entry + ['it' => $it];
        $this->log(($fx->effect['rule']['cannot'] ?? false) ? "Some damage can't be prevented now." : "{$fx->source->name()} will prevent damage.");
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
            $by = array_filter($rule['by'], fn (string $who) => match (true) {
                $who === 'self' => $itself($source),
                $who === 'worn' => $made->attachedTo === $source->id,
                $who === 'it' => $same($entry['it'] ?? null, $source),
                $who === 'chosen' => $same($entry['chosen'] ?? null, $source),
                $who === 'facing' => ($this->blockers[$source->id] ?? null) === $made->id || in_array($made->id, $this->extraBlocks[$source->id] ?? [], true),
                str_starts_with($who, 'spell ') => $this->isSpell($source) && $this->objectFits($source, substr($who, 6), null, $as),
                default => $this->objectFits($source, $who, null, $as),
            }) !== [];
            // `creatures other than target creature`
            $by = $by && ! (($rule['not'] ?? false) && $same($entry['it'] ?? null, $source));
        }

        return ($rule['either'] ?? false) ? $to || $by : $to && $by;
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
     * @param array      $rules  See {@see damageRules()}.
     *
     * @return int
     */
    private function afterPrevention(GameObject $source, string $target, int $amount, bool $combat, array $rules): int
    {
        $rank = fn (array $entry) => match (true) {
            isset($entry['left']) => 3,
            isset($entry['next']) => 4,
            isset($entry['rule']['take']) || isset($entry['rule']['leave']) => 2,
            default => isset($entry['after']) ? 0 : 1,
        };
        $rules = array_filter($rules, fn (array $entry) => ! ($entry['rule']['cannot'] ?? isset($entry['rule']['becomes'])) && $this->isAbout($entry, $source, $target, $combat));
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
            $this->log("{$prevents} damage from {$source->name()} to {$this->describeTarget($target)} is prevented.");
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
     * How much damage a source deals instead: `it deals double that damage instead`, `… that much damage plus 2`.
     *
     * In the order that is best for whoever is dealt it: less of it, doubled, then more of it, then half.
     *
     * @param GameObject $source
     * @param string     $target
     * @param int        $amount
     * @param bool       $combat
     * @param array      $rules  See {@see damageRules()}.
     *
     * @return int
     */
    private function damageBecomes(GameObject $source, string $target, int $amount, bool $combat, array $rules): int
    {
        $rules = array_filter($rules, fn (array $entry) => isset($entry['rule']['becomes']) && $this->isAbout($entry, $source, $target, $combat));
        $order = ['minus' => 0, 'times' => 1, 'plus' => 2, 'half' => 3];
        usort($rules, fn (array $a, array $b) => $order[key($a['rule']['becomes'])] <=> $order[key($b['rule']['becomes'])]);
        $dealt = $amount;
        foreach ($rules as $entry) {
            $how = key($entry['rule']['becomes']);
            $n = $entry['rule']['becomes'][$how];
            $n = is_string($n) && $how !== 'half' ? $this->quantity($n, $this->objects[$entry['source']], $entry['controller'], $entry['incarnation']) : $n;
            // What doubles itself again and again must not hold up the other matches.
            $dealt = min(self::MOST_DAMAGE, max(0, match ($how) {
                'minus' => $dealt - $n,
                'times' => $dealt * $n,
                'plus' => $dealt + $n,
                'half' => intdiv($dealt + ($n === 'up' ? 1 : 0), 2),
            }));
            if (isset($entry['index'], $entry['next'])) {
                unset($this->barriers[$entry['index']]);
            }
        }
        if ($dealt !== $amount) {
            $this->log("{$source->name()} deals {$dealt} damage to {$this->describeTarget($target)} instead of {$amount}.");
        }

        return $dealt;
    }

    /** What follows from the damage that was prevented of the batch just dealt. */
    private function followPrevented(): void
    {
        $this->barriers = array_values($this->barriers);
        [$prevented, $this->prevented] = [$this->prevented, []];
        foreach ($prevented as ['by' => $entry, 'amount' => $amount, 'source' => $source, 'target' => $target]) {
            $then = $entry['after'];
            $amount = match ($then['times'] ?? null) {
                'twice' => 2 * $amount,
                'half down' => intdiv($amount, 2),
                'half up' => intdiv($amount + 1, 2),
                default => $amount,
            };
            $hurt = $target[0] === 'o' ? $this->targetObject($target) : null;
            $made = $this->objects[$entry['source']];
            $this->followAtOnce($then, $made, $entry['controller'], $entry['incarnation'], $hurt->id ?? (int) substr($target, 2), ['seat' => $source->controller, 'to' => $source, 'amount' => $amount, 'how' => []], $amount);
        }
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
     *
     * @return void
     */
    private function followAtOnce(array $then, GameObject $made, int $controller, int $incarnation, int $context, array $says, int $amount, ?DepartureCharacteristics $was = null): void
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
                $this->pendingTriggers[] = $ability + ['x' => $amount];

                continue;
            }
            $self = $made->zone === GameObject::BATTLEFIELD && $made->incarnation === $incarnation ? $made : null;
            foreach ($ability['effects'] as $effect) {
                $this->applyEffect($effect, $made, $self, $controller, $amount, null, $incarnation);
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
                || array_filter([$entry['it'] ?? null, $entry['chosen'] ?? null], fn (mixed $one) => $one !== null && (! is_string($one) || ! preg_match('/^(?:p:[01]|o:(\d+):\d+)$/D', $one, $m) || isset($m[1]) && ! isset($this->objects[(int) $m[1]]))) !== []
                || ! is_int($entry['left'] ?? 0) || isset($entry['after']) && ! is_array($entry['after']['effects'] ?? null)) {
                throw new GameException('Invalid saved damage prevention.');
            }
        }

        return $saved;
    }
}
