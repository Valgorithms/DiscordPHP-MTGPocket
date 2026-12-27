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
 * Keeps what spells and abilities do later (rule 603.7), and the abilities
 * that wait only this turn, until their time comes; see {@see LaterText}.
 *
 * @since 0.8.0
 */
trait Later
{
    /**
     * What waits: who made it, `when` (see {@see LaterText::TIMES}, or `waiting` with an `ability`), its `effects`,
     * and the turn it was made.
     *
     * @var list<array{source: int, incarnation: int, controller: int, when: string, text: string, turn: int, effects?: array[], ability?: array, once?: bool}>
     */
    public array $later = [];

    /** @var int[] Objects the step being done has exiled or put onto the battlefield: what `it` means after it. */
    private array $touched = [];

    /** @var int[] What the last step was about, with what the same steps right before it were about. */
    private array $handled = [];

    /** @var int[] What those steps before the last were about, so that both of `up to two target creatures` are `those`. */
    private array $handledBefore = [];

    /** @var int[] All of what the last step that did something to a group did it to: `each of those creatures`. */
    private array $group = [];

    /** @var int[] Everything the spell or ability has exiled so far. */
    private array $exiledNow = [];

    /** @var array{0: int, 1: int}|null What does what is being done or paid for, for `cards exiled with CARDNAME`. */
    private ?array $exiler = null;

    /** Whether what is exiled now pays for a craft ability. */
    private bool $crafting = false;

    /** How much had happened this turn before what resolves now; see {@see Quantities::done()}. */
    private int $happenedFirst = 0;

    /** What mana was spent on the ability that is being activated or resolves; see GameObject::$spent. */
    private string $spentOnThis = '';

    /** @var array|null The spell or ability that resolves now, as it was on the stack. */
    private ?array $resolving = null;

    /** @var int[] Where in it what paid for it begins and ends, if anything did. */
    private array $happenedToPay = [];

    /** What the last step did, or null while nothing resolves. */
    private ?string $lastDid = null;

    /**
     * A new spell or ability begins to resolve, or the last one is done: nothing is `it`.
     *
     * @param bool $resolving Whether one begins.
     */
    private function handleNothing(bool $resolving): void
    {
        [$this->touched, $this->handled, $this->handledBefore, $this->exiledNow, $this->lastDid, $this->exiler] = [[], [], [], [], $resolving ? '' : null, null];
        [$this->happenedFirst, $this->happenedToPay, $this->doer] = [count($this->happened), [], null];
    }

    /** Remembers what a step exiles or puts onto the battlefield. */
    private function touch(GameObject $object): void
    {
        if ($object->zone === GameObject::EXILE && $this->exiler !== null && $this->exiler[0] !== $object->id) {
            $object->exiledWith = ['id' => $this->exiler[0], 'incarnation' => $this->exiler[1], 'turn' => $this->turn, 'by' => $this->objects[$this->exiler[0]]->controller];
        }
        if ($this->paidExile !== null && $object->zone === GameObject::EXILE) {
            $this->paidExile[] = $object->id;
        }
        if ($this->lastDid === null) {
            return;
        }
        $this->touched[] = $object->id;
        if ($object->zone === GameObject::EXILE) {
            $this->exiledNow[] = $object->id;
        }
    }

    /**
     * Before the next step of a spell or ability: what the last one moved is what `it` means now.
     *
     * @param string          $type     What the next step does.
     * @param GameObject|null $affected What it does it to.
     */
    private function handleNext(string $type, ?GameObject $affected): void
    {
        if ($this->lastDid === null) {
            return;
        }
        if ($this->touched !== []) {
            [$this->handled, $this->touched] = [[...$this->handledBefore, ...$this->touched], []];
        }
        if ($type === 'later') {
            return;
        }
        $this->handledBefore = $type === $this->lastDid ? $this->handled : [];
        $this->lastDid = $type;
        if ($affected !== null) {
            $this->handled = [...$this->handledBefore, $affected->id];
        }
    }

    /** Before something is done to a group: each of them is added to it. What is done to each of them on its own leaves it as it is. */
    private function doneToGroup(array $effect): void
    {
        $this->group = isset($effect['sameTarget']) && ! isset($effect['all']) && ! isset($effect['each']) ? $this->group : [];
    }

    /** @return int[] What the last step made, moved or was done to. */
    private function handledLast(): array
    {
        return array_values(array_unique($this->touched !== [] ? $this->touched : $this->handled));
    }

    /** `later` */
    private function effectLater(EffectContext $fx): void
    {
        $returns = in_array('return_self', array_column($fx->effect['effects'] ?? [], 'type'), true);
        // What comes back is what was exiled, whatever was done since: `… CARDNAME becomes a copy of that creature. Return the exiled card …`.
        $objects = array_map(fn (int $id) => $this->objects[$id], array_values(array_unique($returns && ($exiled = array_filter($this->exiledNow, fn (int $id) => $this->objects[$id]->zone !== GameObject::GONE)) !== [] ? $exiled : $this->handled)));
        if (($fx->effect['those'] ?? false) === 'group') {
            $objects = array_map(fn (int $id) => $this->objects[$id], array_values(array_unique($this->group)));
        } elseif (! ($fx->effect['those'] ?? false)) {
            // `You may exile CARDNAME. If you do, return it …`: the card it became.
            $it = $fx->affected ?? (in_array($fx->source->id, $this->handled, true)
                // `When you sacrifice CARDNAME, return it …`: it is there already.
                || $returns && $fx->source->zone === GameObject::GRAVEYARD && $fx->source->incarnation - ($fx->sourceIncarnation ?? $fx->source->incarnation) <= 1
                ? $fx->source : null);
            $objects = $it === null ? [] : [$it];
        }
        $entry = [
            'source' => $fx->source->id, 'incarnation' => $fx->sourceIncarnation ?? $fx->source->incarnation, 'controller' => $fx->controller,
            'when' => $fx->effect['when'], 'text' => $fx->effect['text'], 'turn' => $this->turn,
            // `Copy that spell X times.`: the X that was paid for what said so.
        ] + array_intersect_key($fx->effect, ['lasts' => true]) + ($fx->x > 0 ? ['x' => $fx->x] : [])
            // `at the beginning of that player's next end step`: of whoever owns what comes back.
            + (str_starts_with($fx->effect['when'] ?? '', 'their ') && $objects !== [] ? ['seat' => $objects[0]->owner] : []);
        if (isset($fx->effect['ability'])) {
            $about = $fx->effect['those'] ?? false;
            if (! $about || $objects !== []) {
                $ability = $this->withNameChosen($fx->effect['ability'], $fx->source);
                if ($fx->source->zone === GameObject::EXILE) {
                    // `When that token dies, return CARDNAME to the battlefield.`: the card that was exiled as a cost.
                    $ability['effects'] = array_map(fn (array $effect) => $effect['type'] === 'return_self' && ($effect['self'] ?? false) ? ['graveyardSelf' => $fx->source->incarnation] + $effect : $effect, $ability['effects']);
                }
                $ability['effects'] = array_map(fn (array $effect) => ($effect['ofThose'] ?? false)
                    ? ['thatObject' => $objects[0]->id, 'thatIncarnation' => $objects[0]->incarnation] + array_diff_key($effect, ['ofThose' => true]) : $effect, $ability['effects'] ?? []);
                if ($about && isset($ability['kind'])) {
                    $ability['kind'] = str_replace('victim:=those', 'victim:='.$objects[0]->id, $ability['kind']);
                }
                $this->later[] = $entry + ['ability' => $ability + ($about ? ['those' => array_column($objects, 'id')] : [])] + (($fx->effect['once'] ?? false) ? ['once' => true] : [])
                    // `When you next cast … or activate …`: two that wait for one of them; see tellWaiting().
                    + (isset($fx->effect['pair']) ? ['pair' => max([0, ...array_column($this->later, 'pair')]) + ($fx->effect['pair'] === 1 ? 1 : 0)] : []);
            }

            return;
        }
        // `… for each of those cards that are still exiled`: those that were exiled now, of what is in exile then.
        $still = implode('|', array_map(fn (int $id) => "one_is_{$id}", $this->exiledNow ?: $this->exiledBefore)) ?: 'none';
        $effects = [];
        foreach ($fx->effect['effects'] as $effect) {
            array_walk_recursive($effect, function (mixed &$value) use ($still): void {
                $value = is_string($value) ? (string) preg_replace('/\bexile now \{([^{}]*)\}/', "exile all {\$1&{$still}}", $value) : $value;
            });
            // Grinning Totem: `put that card into its owner's graveyard`
            if ($effect['type'] === 'from_exile' && $effect['of'] === 'now {any}') {
                $effect['of'] = "all {{$still}}";
            }
            if (isset($effect['sacrificed'])) {
                // Only the card it became, and no token.
                $card = $this->objects[(int) substr($effect['sacrificed'], strlen('one_is_'))] ?? null;
                if ($card?->zone === GameObject::GRAVEYARD) {
                    $effects[] = ['thatObject' => $card->id, 'thatCard' => $card->incarnation] + array_diff_key($effect, ['sacrificed' => true]);
                }

                continue;
            }
            if (($effect['attachTo'] ?? null) === 'those') {
                $host = $this->objects[end($this->handled) ?: -1] ?? null;
                $effect['attachTo'] = $host === null ? '' : "o:{$host->id}:{$host->incarnation}";
            }
            // `You may return it …`, `sacrifice it unless you pay …`: asked then, about each of them.
            $asks = $effect['type'] === 'optional_cost' ? $effect : null;
            $way = ($asks['then'] ?? []) === [] ? 'else' : 'then';
            $effect = $asks[$way][0] ?? $effect;
            if (! ($effect['self'] ?? false)) {
                // `itself` is the one with the ability, not what the step before was done to.
                $effects[] = $asks ?? (isset($effect['itself']) ? ['self' => true] + array_diff_key($effect, ['itself' => true]) : $effect);

                continue;
            }
            foreach ($objects as $object) {
                // Only its controller can sacrifice it (rule 701.21a).
                $then = ($effect['type'] === 'sacrifice' ? ['ifYours' => true] : [])
                    // A card can be moved from wherever it still is; anything else is done to a permanent.
                    + ['thatObject' => $object->id, match (true) {
                        in_array($effect['type'], ['return_self', 'bounce', 'exile'], true) => 'thatCard',
                        // Esoteric Duplicator: a copy of what was sacrificed, also of a token that is gone.
                        in_array($effect['type'], self::COPIES, true) && $object->zone !== GameObject::BATTLEFIELD => 'thatGone',
                        default => 'thatIncarnation',
                    } => $object->incarnation] + array_diff_key($effect, ['self' => true]);
                $effects[] = $asks === null ? $then : [$way => [$then]] + ['text' => str_replace('CARDNAME', $object->name(), $asks['text'])] + $this->telling([$asks], 'self', "o:{$object->id}:{$object->incarnation}")[0];
            }
        }
        // `tap each creature that was blocked by that creature this turn`: which one that is, is known only now.
        if (str_starts_with((string) $fx->target, 'o:') && str_contains((string) json_encode($effects), '#target,foes,')) {
            $effects = array_map(fn (array $effect) => array_diff_key($effect, ['sameTarget' => true]), $this->telling($effects, 'target', (string) $fx->target));
        }
        if ($effects !== []) {
            $this->later[] = $entry + ['effects' => $effects];
        }
    }

    /**
     * The time has come for what was to be done then: it goes on the stack once.
     *
     * @param string $when See {@see LaterText::TIMES}.
     */
    private function nowIs(string $when): void
    {
        foreach ($this->later as $index => $entry) {
            $is = $entry['when'] === $when || $entry['when'] === "owner's {$when}" && $this->objects[$entry['source']]->owner === $this->active || $entry['when'] === "their {$when}" && $entry['seat'] === $this->active || $entry['controller'] === $this->active && ($entry['when'] === "your {$when}" || $entry['when'] === "next turn's {$when}" && $entry['turn'] < $this->turn);
            // `Exile those tokens when CARDNAME leaves the battlefield.`
            $is = $is || in_array($entry['when'], ['gone', 'gone this turn', 'gone or untapped'], true) && $when === "gone {$entry['source']}:{$entry['incarnation']}"
                || $entry['when'] === 'gone or untapped' && $when === "untapped {$entry['source']}:{$entry['incarnation']}";
            if (! $is) {
                continue;
            }
            // Epic: at every one of them.
            if (! ($entry['again'] ?? false)) {
                unset($this->later[$index]);
            }
            $this->pendingTriggers[] = array_intersect_key($entry, ['source' => 1, 'incarnation' => 1, 'controller' => 1, 'effects' => 1, 'text' => 1, 'x' => 1]) + [
                'kinds' => self::targetKindsOf($entry['effects']), 'label' => "{$this->objects[$entry['source']]->name()}'s ability",
            ];
        }
        $this->later = array_values($this->later);
    }

    /** The declare attackers step has begun: whether anything waited for that, so that there is one also with no attackers. */
    private function attackersDeclared(): bool
    {
        $before = count($this->pendingTriggers);
        $this->nowIs('declare attackers');

        return count($this->pendingTriggers) > $before;
    }

    /** Tells what waits only this turn that something happened; see {@see Happenings::tell()}. */
    private function tellWaiting(string $event, int $context, ?DepartureCharacteristics $was = null): void
    {
        foreach ($this->later as $index => $entry) {
            if (($entry['ability']['event'] ?? null) !== $event) {
                continue;
            }
            $before = count($this->pendingTriggers);
            $this->trigger($this->objects[$entry['source']], $event, $entry['controller'], $entry['incarnation'], $context, $was, null, [$entry['ability']]);
            for ($i = $before; isset($entry['x']) && $i < count($this->pendingTriggers); $i++) {
                $this->pendingTriggers[$i] += ['x' => $entry['x']];
            }
            if (($entry['once'] ?? false) && count($this->pendingTriggers) > $before) {
                unset($this->later[$index]);
                $this->later = isset($entry['pair']) ? array_filter($this->later, fn (array $other) => ($other['pair'] ?? null) !== $entry['pair']) : $this->later;
            }
        }
        $this->later = array_values($this->later);
    }

    /**
     * What waited only until now waits no more.
     *
     * @param string $ends `turn` once a turn is over, `next turn` as one begins.
     */
    private function stopWaiting(string $ends): void
    {
        $this->later = array_values(array_filter($this->later, fn (array $entry) => ! isset($entry['ability']) && ($entry['when'] !== 'gone this turn' || $ends !== 'turn') || isset($entry['ability']) && ! match ($entry['lasts'] ?? 'turn') {
            'next turn' => $ends === 'next turn' && $this->active === $entry['controller'],
            'always' => false,
            // The turn that is over is the one before this one.
            'end of next turn' => $ends === 'turn' && $this->active === $entry['controller'] && $this->turn - 1 > $entry['turn'],
            default => $ends === 'turn',
        }));
    }

    /**
     * What a saved game says the steps so far were about.
     *
     * @throws GameException When it names objects there are not.
     *
     * @return array{0: int[], 1: int[], 2: int[], 3: int[], 4: string|null, 5: array{0: int, 1: int}|null, 6: int[], 7: int[]}
     */
    private function savedHandled(mixed $saved): array
    {
        // Older saves don't say what exiled the cards.
        $exiler = is_array($saved) ? $saved[5] ?? null : null;
        if (! is_array($saved) || ! in_array(array_keys($saved), [range(0, 4), range(0, 5), range(0, 6)], true) || ! is_array($saved[6] ?? []) || ! in_array(count($saved[6] ?? [0]), [1, 3], true) || array_filter($saved[6] ?? [], fn (mixed $at) => ! is_int($at) || $at < 0) !== [] || ! is_string($saved[4] ?? '')
            || $exiler !== null && (! is_array($exiler) || array_keys($exiler) !== [0, 1] || ! is_int($exiler[1]) || ! isset($this->objects[$exiler[0]]))
            || array_filter(array_slice($saved, 0, 4), fn (mixed $ids) => ! is_array($ids) || array_filter($ids, fn (mixed $id) => ! is_int($id) || ! isset($this->objects[$id])) !== []) !== []) {
            throw new GameException('Invalid saved objects of a resolving effect.');
        }

        return [...array_slice($saved, 0, 5), $exiler, [$saved[6][0] ?? count($this->happened)], array_slice($saved[6] ?? [], 1)];
    }

    /**
     * What a saved game says waits.
     *
     * @throws GameException When it is about objects or players there are not.
     *
     * @return list<array>
     */
    private function savedLater(mixed $saved): array
    {
        if (! is_array($saved) || ! array_is_list($saved)) {
            throw new GameException('Invalid saved delayed abilities.');
        }
        foreach ($saved as $entry) {
            if (! is_array($entry) || ! isset($this->objects[$entry['source'] ?? -1]) || ! is_int($entry['incarnation'] ?? null) || ! isset($this->players[$entry['controller'] ?? -1])
                || ! is_int($entry['x'] ?? 0) || ! isset($this->players[$entry['seat'] ?? 0]) || ! is_string($entry['when'] ?? null) || str_starts_with($entry['when'], 'their ') !== isset($entry['seat']) || ! is_string($entry['text'] ?? null) || ! in_array($entry['lasts'] ?? 'next turn', ['next turn', 'end of next turn', 'always'], true) || ! is_array($entry['effects'] ?? $entry['ability']['effects'] ?? null)) {
                throw new GameException('Invalid saved delayed ability.');
            }
        }

        return $saved;
    }
}
