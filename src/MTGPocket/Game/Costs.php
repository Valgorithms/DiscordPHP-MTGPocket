<?php

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

declare(strict_types=1);

namespace MTGPocket\Game;

/**
 * Paying what {@see CostText} reads: everything a cost asks for besides mana,
 * for abilities, spells and choices alike, and what makes them cost more or less.
 *
 * What is given up is what is worth least, as for every cost here.
 *
 * @since 0.8.0
 */
trait Costs
{
    /** Everything an item of a cost can have a player do. */
    private const array COST_DOES = [
        'sacrifice', 'exile', 'tap', 'untap', 'return', 'discard', 'discard_hand', 'exile_hand', 'put_back', 'reveal', 'exile_graveyard', 'bury',
        'exile_library', 'mill', 'remove', 'put', 'life', 'energy', 'evidence', 'exert', 'process', 'behold', 'unattach', 'craft', 'take', 'exile_spell', 'give_life',
    ];

    /** Whether something saved is a list of cost items. */
    private static function areCostItems(mixed $items): bool
    {
        return is_array($items) && array_is_list($items) && array_filter($items, fn (mixed $item) => ! is_array($item) || ! is_string($item['text'] ?? null) || ! match (true) {
            ($item['do'] ?? null) === 'either' => is_array($item['ways'] ?? null) && $item['ways'] !== [] && array_filter($item['ways'], fn (mixed $way) => ! self::areCostItems($way)) === [],
            default => in_array($item['do'] ?? null, self::COST_DOES, true) && is_int($item['n'] ?? null) && $item['n'] >= 0,
        }) === [];
    }

    /** How much of something a cost takes: for `Pay half your life, rounded up`, of what there is now. */
    private function costAmount(int $seat, array $item): int
    {
        return isset($item['half']) ? intdiv(max(0, $this->players[$seat]->life) + 1, 2) : $item['n'];
    }

    /**
     * Those of what a cost could take that go together: enough for a total
     * power or mana value, or as many as it asks for that share a name, a
     * color or a creature type, or that each have a name of their own, or
     * those with so many card types among them.
     *
     * @param GameObject[] $found Those worth the least first.
     * @param array        $item
     *
     * @return GameObject[] None when there are not enough.
     */
    private function together(array $found, array $item): array
    {
        if (isset($item['total'])) {
            [$what, $least] = $item['total'];
            $worth = fn (GameObject $o): int => max(0, $this->statistic($what, "o:{$o->id}"));
            usort($found, fn (GameObject $a, GameObject $b) => $worth($b) <=> $worth($a));
            [$picks, $total] = [[], 0];
            foreach ($found as $object) {
                if ($total >= $least) {
                    break;
                }
                $picks[] = $object;
                $total += $worth($object);
            }

            return $total >= $least ? $picks : [];
        }
        if (isset($item['types'])) {
            // Those that add the most types first.
            [$picks, $types] = [[], []];
            while ($found !== [] && count($types) < $item['types']) {
                $adds = array_map(fn (GameObject $o) => count(array_diff($o->definition()->types, $types)), $found);
                $picks[] = $most = $found[$at = array_search(max($adds), $adds, true)];
                $types = array_unique([...$types, ...$most->definition()->types]);
                unset($found[$at]);
            }

            return count($types) >= $item['types'] ? $picks : [];
        }
        $groups = [];
        foreach ($found as $object) {
            $is = $object->definition();
            foreach (match ($item['alike']) {
                'graveyard' => [$object->owner],
                'creature type' => $this->hasKeyword($object, 'changeling') ? array_keys($groups + array_flip($is->subtypes)) : $is->subtypes,
                'color' => $is->colors,
                default => [$is->name],
            } as $shared) {
                $groups[$shared][] = $object;
            }
        }
        if ($item['alike'] === 'different name') {
            return count($groups) < $item['n'] ? [] : array_slice(array_column($groups, 0), 0, $item['n']);
        }
        foreach ($groups as $group) {
            if (count($group) >= $item['n']) {
                return array_slice($group, 0, $item['n']);
            }
        }

        return [];
    }

    /** What is done with what a cost takes, as its player is asked for it. */
    private const array DEEDS = ['exile_hand' => 'exile', 'exile_graveyard' => 'exile', 'exile_spell' => 'exile', 'craft' => 'exile', 'process' => 'bury', 'discard_hand' => 'discard'];

    /**
     * {@see together()}, or those that its player chose, when they go together as well.
     *
     * @param int          $seat
     * @param GameObject[] $found
     * @param array        $item
     *
     * @return GameObject[]
     */
    private function chosenAlike(int $seat, array $found, array $item): array
    {
        $fits = fn (array $of): bool => count($this->together($of, $item)) === (isset($item['alike']) ? count($of) : count($this->together($of, $item))) && $this->together($of, $item) !== [];

        return (array) $this->chosenTogether($seat, $found, $this->together($found, $item), $fits, self::DEEDS[$item['do']] ?? $item['do'], match (true) {
            isset($item['total']) => 'total '.(['mv' => 'mana value'][$item['total'][0]] ?? $item['total'][0])." {$item['total'][1]} or more",
            isset($item['types']) => "{$item['types']} card types among them",
            $item['alike'] === 'graveyard' => 'all from one graveyard',
            $item['alike'] === 'different name' => 'each with a different name',
            default => 'all with the same '.str_replace('same ', '', $item['alike']),
        }, isset($item['alike']) ? $item['n'] : null);
    }

    /**
     * What each item of a cost would take, all of them at once.
     *
     * @param int        $seat
     * @param GameObject $source What asks for it: never itself discarded, and itself given up last.
     * @param array[]    $items
     * @param bool       $gone   Whether the source is given up already, by another part of the cost.
     *
     * @return array<int, array{0: array, 1: GameObject[]}>|null Each item and its objects; null when it cannot be paid.
     */
    private function costPlan(int $seat, GameObject $source, array $items, bool $gone = false): ?array
    {
        // `sacrifice an artifact or discard a card`: the one its player chooses, or the first that can be paid with the rest.
        foreach ($items as $i => $item) {
            if ($item['do'] === 'either') {
                $plan = fn (array $way): ?array => $this->costPlan($seat, $source, [...array_slice($items, 0, $i), ...$way, ...array_slice($items, $i + 1)], $gone);
                $can = array_filter($item['ways'], fn (array $way) => $this->unasked(fn () => $plan($way)) !== null);
                $way = $this->chosenWay($seat, substr(md5(json_encode($item, JSON_THROW_ON_ERROR)), 0, 8), array_map(self::sayItems(...), $can));

                return $way === null ? null : $plan($item['ways'][$way]);
            }
        }
        $player = $this->players[$seat];
        $plan = [];
        $taken = $gone ? [$source->id] : [];
        [$life, $energy, $library] = [$player->life, $player->energy, count($player->library)];
        foreach ($items as $item) {
            $n = $this->costAmount($seat, $item);
            $picks = [];
            if (in_array($item['do'], ['life', 'energy', 'mill', 'exile_library', 'evidence', 'exert', 'give_life'], true)) {
                if (match ($item['do']) {
                    'life' => ($life -= $n) < 0 || $n > 0 && ($this->lifeIsFixed($seat) || $this->isUnpaid('life')),
                    'energy' => ($energy -= $n) < 0,
                    'give_life' => $this->cantGainLife($this->opponent($seat)) || $this->lifeIsFixed($this->opponent($seat)),
                    'evidence' => $this->unasked(fn () => $this->evidence($seat, $source->id, $n)) === null,
                    'exert' => $source->zone !== GameObject::BATTLEFIELD,
                    default => ($library -= $n) < 0,
                }) {
                    return null;
                }
            } else {
                $picks = array_values(array_filter($this->costCandidates($seat, $source, $item), fn (GameObject $o) => ! in_array($o->id, $taken, true) && ! ($item['do'] === 'sacrifice' && $this->isUnpaid('sacrifice', $o))));
                if ($item['do'] === 'remove') {
                    // `from among creatures you control`: from those with the most.
                    $counters = fn (GameObject $o) => isset($item['kind']) ? $o->counter($item['kind']) : array_sum($o->counters);
                    usort($picks, fn (GameObject $a, GameObject $b) => $counters($b) <=> $counters($a));
                    $most = array_sum(array_map($counters, $picks));
                    if ($item['each'] ?? false) {
                        // One from each of them.
                        $picks = array_slice($this->chosen($seat, array_filter($picks, fn (GameObject $o) => $counters($o) > 0), $n, 'remove'), 0, $n);
                        $most = count($picks);
                    }
                    if ($most < $n || ($item['every'] ?? false) && $most !== $n) {
                        return null;
                    }
                    if (! ($item['each'] ?? false) && ! ($item['every'] ?? false) && $n > 0) {
                        $having = array_filter($picks, fn (GameObject $o) => $counters($o) > 0);
                        $picks = $this->chosenTogether($seat, $having, $having, fn (array $of) => array_sum(array_map($counters, $of)) >= $n, 'remove', $n === 1 ? '' : "at least {$n} counters", $n === 1 ? 1 : null);
                    }
                } else {
                    $n = match (true) {
                        $item['do'] === 'discard_hand', $item['all'] ?? false => count($picks),
                        isset($item['total']), isset($item['alike']), isset($item['types']) => count($picks = $this->chosenAlike($seat, $picks, $item)),
                        // Any number of counters go on one permanent.
                        $item['do'] === 'put' => min(1, $n),
                        default => $n,
                    };
                    if ($item['do'] === 'put' && isset($item['most']) && $item['n'] > max([0, ...array_map(fn (GameObject $o) => $this->statistic($item['most'], "o:{$o->id}"), $picks)])) {
                        return null;
                    }
                    if (count($picks) < $n || $n === 0 && (isset($item['total']) || isset($item['alike']) || isset($item['types']))) {
                        return null;
                    }
                    $settled = ($item['random'] ?? false) || isset($item['total']) || isset($item['alike']) || isset($item['types']);
                    $picks = array_slice($settled ? $picks : $this->chosen($seat, $picks, $n, self::DEEDS[$item['do']] ?? $item['do']), 0, $n);
                    array_push($taken, ...array_map(fn (GameObject $o) => $o->id, $picks));
                }
            }
            $plan[] = [$item, $picks];
        }

        return $plan;
    }

    /**
     * What a player would give up of their own besides the card that asks, if
     * they accepted the `optional_cost` they are asked about.
     *
     * @param int $seat
     *
     * @return GameObject[]
     */
    public function wouldSacrifice(int $seat): array
    {
        $choice = $this->pendingChoice;
        if (($choice['type'] ?? null) !== 'optional_cost' || $choice['seat'] !== $seat) {
            return [];
        }
        $plan = array_filter($this->costPlan($seat, $this->objects[$choice['object']], $choice['items']) ?? [], fn (array $part) => $part[0]['do'] === 'sacrifice' && ! isset($part[0]['self']));

        return array_merge(...array_column($plan, 1));
    }

    /**
     * Whether what has to pay with itself is still the same object: the
     * permanent whose ability resolves, or the card it became as it died.
     *
     * @param GameObject $source
     * @param array      $effect The `optional_cost`.
     * @param array|null $self   What the ability is of, if that is still there.
     *
     * @return bool
     */
    private function canPayWithItself(GameObject $source, array $effect, ?array $self): bool
    {
        return match (array_column($effect['items'], 'self')[0] ?? null) {
            true => $self !== null,
            GameObject::GRAVEYARD => $source->incarnation === ($effect['graveyardSelf'] ?? null),
            default => true,
        };
    }

    /**
     * What an item could take, what is worth least first.
     *
     * @return GameObject[]
     */
    private function costCandidates(int $seat, GameObject $source, array $item): array
    {
        if (isset($item['self'])) {
            // Where it has to be; `true` is on the battlefield.
            if ($item['self'] === true && $source->controller !== $seat) {
                return [];
            }

            return $source->zone === ($item['self'] === true ? GameObject::BATTLEFIELD : $item['self']) && ($item['do'] !== 'tap' || ! $source->tapped) ? [$source] : [];
        }
        $player = $this->players[$seat];
        $fits = fn (GameObject $o) => ! isset($item['what']) || $this->objectFits($o, $item['what'], null, $source);
        $cards = fn (array $ids) => array_values(array_filter(array_map(fn (int $id) => $this->objects[$id], $ids), fn (GameObject $o) => $o->id !== $source->id && $fits($o)));
        $cheapest = function (array $found, bool $lands) use ($item): array {
            if (isset($item['most'])) {
                // The most of what is counted.
                usort($found, fn (GameObject $a, GameObject $b) => $this->statistic($item['most'], "o:{$b->id}") <=> $this->statistic($item['most'], "o:{$a->id}"));

                return $found;
            }
            usort($found, fn (GameObject $a, GameObject $b) => [$lands && ! $a->definition()->isLand(), $a->definition()->cost->manaValue()] <=> [$lands && ! $b->definition()->isLand(), $b->definition()->cost->manaValue()]);

            return $found;
        };
        switch ($item['do']) {
            case 'discard':
            case 'discard_hand':
            case 'exile_hand':
            case 'put_back':
            case 'reveal':
                return $cheapest($cards($player->hand), false);
            case 'behold':
                // A card in hand is only shown; one that is exiled comes from there first, too.
                return [...$cheapest($cards($player->hand), false), ...array_values(array_filter($this->permanents($seat), $fits))];
            case 'exile_graveyard':
            case 'bury':
                return $cheapest($cards(($item['whose'] ?? '') === 'any' ? array_merge(...array_map(fn (GamePlayer $one) => $one->graveyard, $this->players)) : $player->graveyard), true);
            case 'craft':
                // A card in the graveyard is worth less than what is on the battlefield.
                return [...$cheapest($cards($player->graveyard), true), ...$this->costCandidates($seat, $source, ['do' => 'exile'] + $item)];
            case 'exile_spell':
                // A copy is worth less than a card.
                $spells = array_filter($this->stack, fn (array $one) => ! self::isAbility($one) && $one['controller'] === $seat);
                $worth = fn (array $one) => [(int) ! ($one['copy'] ?? false), $this->objects[$one['object']]->definition()->cost->manaValue()];
                usort($spells, fn (array $a, array $b) => $worth($a) <=> $worth($b));

                return array_values(array_filter(array_map(fn (array $one) => $this->objects[$one['object']], $spells), $fits));
            case 'process':
                if ($item['with'] ?? false) {
                    return array_values($this->exiledCards('with {any}', $source, $seat, $source->incarnation));
                }

                return array_values(array_filter(array_map(fn (int $id) => $this->objects[$id], $this->exile), fn (GameObject $o) => $o->owner !== $seat && ! $o->faceDown));
        }
        if ($item['do'] === 'unattach' || isset($item['by'])) {
            // The Equipment that gives the ability, or the source itself.
            $gear = isset($item['by']) ? $this->objects[$item['by']] ?? null : $source;

            return $gear !== null && $gear->zone === GameObject::BATTLEFIELD && match ($item['do']) {
                'unattach' => $gear->attachedTo !== null,
                'tap' => $gear->controller === $seat && ! $gear->tapped,
                default => $gear->controller === $seat,
            } ? [$gear] : [];
        }
        if (in_array($item['do'], ['remove', 'put'], true) && ! isset($item['what'])) {
            return $source->zone === GameObject::BATTLEFIELD ? [$source] : [];
        }
        $found = array_filter($this->permanents(($item['whose'] ?? '') === 'any' ? null : $seat), fn (GameObject $o) => $fits($o) && match ($item['do']) {
            'tap' => ! $o->tapped,
            'untap' => $o->tapped,
            'take' => $o->controller !== $seat,
            'return' => ! isset($item['tapped']) || $o->tapped === $item['tapped'],
            default => true,
        } && ($o->id !== $source->id || ! ($item['other'] ?? false)));
        $worth = fn (GameObject $o) => [
            $o->id === $source->id,
            // The most of what is counted.
            isset($item['most']) ? -$this->statistic($item['most'], "o:{$o->id}") : 0,
            // A land that has given its mana already.
            $item['do'] === 'return' && ! $o->tapped,
            ! $o->definition()->isToken(),
            // A counter that would not kill it, then the weakest.
            $item['do'] === 'put' && $this->toughness($o) <= $item['n'],
            $this->isCreature($o) ? $this->power($o) + $this->toughness($o) : 0,
        ];
        if ($item['do'] === 'put') {
            $worth = fn (GameObject $o) => [$this->toughness($o) <= $item['n'], $this->power($o) + $this->toughness($o)];
        }
        usort($found, fn (GameObject $a, GameObject $b) => $worth($a) <=> $worth($b));

        return $found;
    }

    /**
     * What a cost takes that must not pay for its mana: what is tapped for it,
     * and what making mana would sacrifice.
     *
     * @return int[]
     */
    private function costReserved(int $seat, GameObject $source, array $items, bool $gone = false): array
    {
        $kept = [];
        foreach ($this->costPlan($seat, $source, $items, $gone) ?? [] as [$item, $picks]) {
            foreach ($picks as $object) {
                if ($object->zone === GameObject::BATTLEFIELD && ($item['do'] === 'tap' || ($object->definition()->manaAbility['sacrifice'] ?? false))) {
                    $kept[] = $object->id;
                }
            }
        }

        return $kept;
    }

    /**
     * Pays the items of a cost, which {@see costPlan()} said it can.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param array[]    $items
     * @param string     $for    What it is paid for, for the log.
     * @param bool       $gone   See {@see costPlan()}.
     *
     * @return string|null The one permanent it sacrificed, pinned, if it was one.
     */
    private function payItems(int $seat, GameObject $source, array $items, string $for, bool $gone = false): ?string
    {
        $first = ! $this->gathering;
        $this->gathering = true;
        $plan = $this->costPlan($seat, $source, $items, $gone) ?? throw new GameException("You cannot pay for {$for}.");
        $player = $this->players[$seat];
        [$sacrificed, $exiler] = [[], $this->exiler];
        $this->exiler = [$source->id, $source->incarnation];
        foreach ($plan as [$item, $picks]) {
            $names = implode(' and ', array_map(fn (GameObject $o) => $o->name(), $picks));
            $say = fn (string $what) => $this->log("{$player->name} {$what} for {$for}.");
            $each = fn (string $zone) => array_walk($picks, fn (GameObject $o) => $this->moveTo($o, $zone));
            switch ($item['do']) {
                case 'sacrifice':
                    $say("sacrifices {$names}");
                    foreach ($picks as $object) {
                        $sacrificed[] = $this->pinTarget("o:{$object->id}");
                        $this->sacrifice($object);
                    }
                    break;
                case 'exile':
                case 'exile_hand':
                case 'exile_graveyard':
                case 'craft':
                    $say("exiles {$names}");
                    // `When CARDNAME is exiled from the battlefield while you're activating a craft ability, …`
                    $this->crafting = $item['do'] === 'craft';
                    $each(GameObject::EXILE);
                    $this->crafting = false;
                    break;
                case 'exile_spell':
                    foreach ($picks as $object) {
                        $this->fromTheStack('s:'.array_values(array_filter($this->stack, fn (array $one) => ! self::isAbility($one) && $one['object'] === $object->id))[0]['id'], GameObject::EXILE);
                    }
                    break;
                case 'return':
                    $say("returns {$names} to hand");
                    $each(GameObject::HAND);
                    break;
                case 'tap':
                case 'untap':
                    $say("{$item['do']}s {$names}");
                    foreach ($picks as $object) {
                        $object->tapped = $item['do'] === 'tap';
                        if ($object->tapped) {
                            // `the power of the creature tapped this way`
                            $this->happens('tapped', $seat, $object);
                        }
                    }
                    break;
                case 'discard':
                case 'discard_hand':
                    $ids = array_map(fn (GameObject $o) => $o->id, $picks);
                    if ($item['random'] ?? false) {
                        $ids = array_map(fn (GameObject $o) => $o->id, $this->costCandidates($seat, $source, $item));
                        $ids = array_slice($this->random()->shuffleArray($ids), 0, $item['n']);
                    }
                    if ($ids !== []) {
                        $this->discardCards($seat, $ids);
                    }
                    break;
                case 'put_back':
                case 'bury':
                    $say($item['do'] === 'bury' ? "puts {$names} on the bottom of ".($picks[0]->owner === $seat ? 'their' : 'its owner\'s').' library' : 'puts '.count($picks).' from hand on top of their library');
                    foreach ($picks as $object) {
                        $this->moveTo($object, GameObject::LIBRARY);
                        // The top is the end; see GameObject::LIBRARY.
                        $owner = $this->players[$object->owner];
                        $rest = array_values(array_diff($owner->library, [$object->id]));
                        $owner->library = $item['do'] === 'bury' ? [$object->id, ...$rest] : [...$rest, $object->id];
                    }
                    break;
                case 'reveal':
                    $say("reveals {$names}");
                    foreach ($picks as $object) {
                        $this->happens('revealed', $seat, $object);
                    }
                    break;
                case 'process':
                    $say("puts {$names} into its owner's graveyard");
                    $each(GameObject::GRAVEYARD);
                    break;
                case 'exile_library':
                    foreach (array_slice(array_reverse($player->library), 0, $item['n']) as $id) {
                        $this->moveTo($this->objects[$id], GameObject::EXILE);
                    }
                    $say("exiles the top {$item['n']} of their library");
                    break;
                case 'mill':
                    $this->mill($seat, $item['n']);
                    break;
                case 'life':
                    $much = $this->costAmount($seat, $item);
                    if ($this->payLifeByExile($seat, $much)) {
                        $say("exiles the top {$much} of their library instead of paying life");
                    } else {
                        $player->life -= $much;
                        $this->lostLife($seat, $much);
                        $this->checkZeroLifeReplacement($seat);
                        $say("pays {$much} life");
                    }
                    break;
                case 'give_life':
                    $this->gainLife($this->opponent($seat), $item['n']);
                    break;
                case 'energy':
                    $this->usesEnergy($seat, $item['n']);
                    $this->happened[] = ['energy', $seat, $item['n'], ''];
                    $say("pays {$item['n']} energy");
                    break;
                case 'evidence':
                    foreach ((array) $this->evidence($seat, $source->id, $item['n']) as $id) {
                        $this->moveTo($this->objects[$id], GameObject::EXILE);
                    }
                    $say("collects evidence {$item['n']}");
                    $this->tell('did:evidence', $seat);
                    break;
                case 'unattach':
                    array_map($this->unattach(...), $picks);
                    break;
                case 'exert':
                    $source->frozen = true;
                    $say("exerts {$source->name()}");
                    $this->happens('exerted', $seat, $source);
                    $this->tell('one:exerted', $seat, $source);
                    break;
                case 'take':
                    $say("gains control of {$names}");
                    foreach ($picks as $object) {
                        $this->giveControl($object, $seat, 'always');
                    }
                    break;
                case 'behold':
                    $say(($item['exile'] ?? false ? 'beholds and exiles' : 'beholds')." {$names}");
                    foreach ($picks as $object) {
                        // `the power of the creature you chose or the card you revealed`
                        $this->happens('revealed', $seat, $object);
                    }
                    if ($item['exile'] ?? false) {
                        $each(GameObject::EXILE);
                    }
                    break;
                case 'put':
                    if ($picks !== []) {
                        $this->putCounters($picks[0], $item['kind'], $item['n'], paid: true);
                        $say("puts {$item['n']} {$item['kind']} on {$names}");
                    }
                    break;
                case 'remove':
                    $left = $item['n'];
                    foreach ($picks as $object) {
                        foreach (isset($item['kind']) ? [$item['kind']] : array_keys($object->counters) as $kind) {
                            $take = min($item['each'] ?? false ? 1 : $left, $object->counter($kind));
                            if ($take > 0) {
                                $this->takeOff($object, $kind, $take);
                                $this->tookOff($kind, $take, $seat);
                                if ($kind === 'time') {
                                    $this->timeRunsOut($object);
                                }
                                $left -= $take;
                                $this->log("{$player->name} removes {$take} {$kind} counter".($take === 1 ? '' : 's')." from {$object->name()}.");
                            }
                        }
                    }
                    break;
            }
        }
        if (in_array('forage', array_map(fn (array $paid) => $paid[0]['as'] ?? '', $plan), true)) {
            $this->foraged($seat);
        }
        $this->exiler = $exiler;
        if ($first) {
            $this->gathered();
        }

        return count($sacrificed) === 1 ? $sacrificed[0] : null;
    }

    /** A player pays energy, which is remembered for the turn. */
    private function usesEnergy(int $seat, int $much): void
    {
        if ($much > 0) {
            $this->players[$seat]->energy -= $much;
            $this->happened[] = ['used_energy', $seat, $much, ''];
        }
    }

    /**
     * What casting a card a given way asks for besides mana.
     *
     * @param int        $seat
     * @param GameObject $spell
     * @param array      $options See {@see castOptions()}.
     * @param int|null   $x       The X chosen, or null before it is: without what depends on it.
     *
     * @return array[]
     */
    private function castItems(int $seat, GameObject $spell, array $options, ?int $x = 0): array
    {
        $card = $spell->printed();
        $items = [
            ...self::isPermitted($options['exiled']) ? $this->permittedItems($seat, $spell, $options['exiled']) : [],
            // With `or pay {2}`, that instead when it cannot.
            ...self::itemsToCast($card, $options, isset($card->costItems['additional']) && $this->orPay($seat, $spell->id, $card) !== ''),
            ...array_merge([], ...array_map(fn (int $splicer) => $this->objects[$splicer]->printed()->costItems['splice'] ?? [], $options['splice'])),
            // `… as though it had flash if you behold a Dragon as an additional cost to cast it.`: when it has to be.
            ...$this->itemsForFlash($seat, $spell, $options),
        ];

        return $x === null ? array_values(array_filter($items, fn (array $item) => ! self::itemsLeaveX([$item]))) : self::itemsWithX($items, $x);
    }

    /**
     * What a card says casting it a given way asks for besides mana.
     *
     * @param bool $orPaid Whether mana is paid instead of its additional cost.
     *
     * @return array[]
     */
    private static function itemsToCast(CardDefinition $card, array $options, bool $orPaid = false): array
    {
        $owed = [];
        foreach ($options['faceDown'] ? [] : $card->costItems as $way => $items) {
            if (match ($way) {
                'additional' => ! $orPaid,
                'bestow' => $options['bestowed'],
                'escalate' => count($options['modes']) > 1,
                'entwine' => $options['entwined'],
                'kicker' => self::isKicked($options),
                'flashback', 'buyback' => $options[$way],
                'escape' => $options['grave'] === $way,
                default => $options['alt'] === $way,
            }) {
                // For each time it is kicked, and for each mode beyond the first.
                $times = ['kicker' => $options['kicks'], 'escalate' => count($options['modes']) - 1][$way] ?? 1;
                array_push($owed, ...($times > 1 ? array_map(fn (array $item) => ['n' => $item['n'] * $times] + $item, $items) : $items));
            }
        }

        return $owed;
    }

    /** Whether a kicker is paid, and not something else that a card reads as one. */
    private static function isKicked(array $options): bool
    {
        return $options['kicked'] && ! $options['bargained'] && ! $options['gifted'] && ! $options['evidence'] && ! $options['team'];
    }

    /**
     * How a player would pay to use a card some way, such as cycling it, what
     * it asks for besides mana included, or null when they cannot.
     */
    private function wayPayment(int $seat, GameObject $object, string $way, string $mana): ?array
    {
        if ($this->isRuled("way free {$way}", $seat)) {
            return $this->payFor($seat, '');
        }
        $items = $object->printed()->costItems[$way] ?? [];

        return $this->costPlan($seat, $object, $items) === null ? null : $this->payFor($seat, $mana, 0, $this->costReserved($seat, $object, $items));
    }

    /**
     * How the mana of plotting or foretelling a card is paid, with what standing rules take off it.
     *
     * @param int    $seat
     * @param string $way  `plot`, `foretell`.
     * @param string $mana
     *
     * @return array|null See {@see payFor()}.
     */
    private function payForSpecial(int $seat, string $way, string $mana): ?array
    {
        $less = array_sum(array_map(fn (array $rule) => $rule[0]->controller === $seat ? (int) $rule[1] : 0, $this->standing("way less {$way}")));

        return $this->spendingOn(['do' => $way], fn (): ?array => $this->payFor($seat, $mana, tax: -$less));
    }

    /** Pays what using a card some way asks for besides mana. */
    private function payWay(int $seat, GameObject $object, string $way): void
    {
        if (isset($object->printed()->costItems[$way]) && ! $this->isRuled("way free {$way}", $seat)) {
            $this->payItems($seat, $object, $object->printed()->costItems[$way], $object->printed()->name);
        }
    }

    /**
     * What an ability or spell asks for, said to a player who cannot pay it.
     *
     * @param array[] $items
     */
    private static function sayItems(array $items): string
    {
        return implode(' and ', array_map(fn (array $item) => $item['text'], $items));
    }

    /**
     * How much a change to a cost comes to now: generic mana more (or less, below 0), and colored mana.
     *
     * @param array      $change  See {@see CostText::costChange()}.
     * @param int        $seat    Who pays.
     * @param GameObject $asker   What says so.
     * @param int        $counts  The spell, for what is counted of its caster.
     * @param array|null $targets Those chosen, or null before they are: then whatever could be is.
     *
     * @return array{0: int, 1: string, 2: string} Generic, colored more, and colored less: in lower case, only from mana of that color.
     */
    private function costChange(array $change, int $seat, GameObject $asker, int $counts, ?array $targets): array
    {
        // `you` is who casts the spell that says so of itself, and else who controls what says so.
        $you = ($change['who'] ?? '') === 'self' ? $seat : $asker->controller;
        if (isset($change['if']) && ! $this->conditionMet($change['if'], $asker, $you) || ($change['offTurn'] ?? false) && $seat === $this->active
            // Before the targets are chosen: as cheap as it could be.
            || isset($change['spellTargets']) && ($targets === null && ($change['amount'] < 0 || ($change['more'] ?? false)) || ! $this->aimedAt($change['spellTargets'], $asker, $you, $targets))
            // `if it targets a creature whose controller has eight or more cards in their graveyard`
            || isset($change['whose']) && array_filter($targets ?? [], fn ($target) => ($aimed = $this->targetObject((string) $target)) !== null && $this->conditionMet($change['whose'], $asker, $aimed->controller)) === []) {
            return [0, '', ''];
        }
        $times = match (true) {
            ! isset($change['each']) => 1,
            $change['each'] === 'targets' => $targets !== null ? count(array_filter($targets, fn ($target) => $target !== '-'))
                : ($change['amount'] < 0 ? 0 : count(self::targetKindsOf($this->objects[$counts]->printed()->effects))),
            str_starts_with($change['each'], 'aimed ') => $this->aimedCount(substr($change['each'], 6), $asker, $seat, $targets, $change['amount'] > 0),
            // `Spells your opponents cast cost {1} more to cast for each … you control.`: what is counted is of who says so.
            default => $this->costCount(isset($change['theirs']) ? $seat : $you, $counts, $change['each'], $asker),
        };
        $times = isset($change['most']) && $change['amount'] > 0 ? min($times, intdiv($change['most'], $change['amount'])) : $times;
        $colored = str_repeat($change['colored'] ?? '', $times);

        $more = $change['more'] ?? false;

        return [-$change['amount'] * $times, $more ? $colored : '', $more ? '' : (($change['only'] ?? false) ? strtolower($colored) : $colored)];
    }

    /**
     * Whether a spell or ability aims at something of a kind. Before its
     * targets are chosen, whether it could.
     *
     * @param string        $kind    `self`, a selector, or `spell:{…}` and `card:{…}`.
     * @param GameObject    $asker
     * @param int           $seat
     * @param string[]|null $targets
     */
    private function aimedAt(string $kind, GameObject $asker, int $seat, ?array $targets): bool
    {
        // `enchanted player`: anyone can be, until the targets are known.
        if ($kind === 'cursed') {
            return $asker->enchantedPlayer !== null && ($targets === null || in_array("p:{$asker->enchantedPlayer}", $targets, true));
        }
        if (str_starts_with($kind, 'you|')) {
            return in_array("p:{$seat}", $targets ?? [], true) || $this->aimedAt(substr($kind, 4), $asker, $seat, $targets);
        }
        if (preg_match('/^(?:spell|onstack)\{/', $kind)) {
            return array_filter($this->stack, fn (array $item) => ($targets === null || in_array("s:{$item['id']}", $targets, true)) && $this->fitsOnStack($item, $kind, $seat, $asker)) !== [];
        }
        [$where, $what] = preg_match('/^(spell|card):(.+)$/', $kind, $m) ? [$m[1], $m[2]] : ['', $kind];
        $aimed = [];
        foreach ($targets ?? [] as $target) {
            if (str_starts_with((string) $target, 'o:')) {
                $aimed[] = $this->targetObject((string) $target);
            }
            foreach (str_starts_with((string) $target, 's:') ? $this->stack : [] as $item) {
                if ("s:{$item['id']}" === $target && ! self::isAbility($item)) {
                    $aimed[] = $this->objects[$item['object']];
                }
            }
        }
        if ($targets === null) {
            $aimed = match ($where) {
                'spell' => array_map(fn (array $item) => $this->objects[$item['object']], array_filter($this->stack, fn (array $item) => ! self::isAbility($item))),
                'card' => array_map(fn (int $id) => $this->objects[$id], array_merge(...array_map(fn (GamePlayer $player) => $player->graveyard, $this->players))),
                default => $this->permanents(),
            };
        }
        $zone = ['spell' => GameObject::STACK, 'card' => GameObject::GRAVEYARD, '' => GameObject::BATTLEFIELD][$where];
        foreach ($aimed as $object) {
            if ($object?->zone === $zone && ($what === 'self' ? $object->id === $asker->id
                // `a creature you control`: its caster's.
                : ($zone !== GameObject::BATTLEFIELD ? $this->objectFits($object, $what, null, $asker) : $this->selects($object, Selector::described($what), $seat, $asker)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many targets there are `beyond` the first, how many of a kind, how
     * many `colors` what is targeted has, or how many `counters …`.
     *
     * @param bool $less Whether it makes the cost less: before the targets are chosen, the most there could be then, and else none.
     */
    private function aimedCount(string $what, GameObject $asker, int $seat, ?array $targets, bool $less): int
    {
        if ($targets === null && ! $less) {
            return 0;
        }
        if ($what === 'beyond') {
            return max(0, count(array_filter($targets ?? [], fn ($target) => $target !== '-')) - 1);
        }
        $aimed = $targets === null ? $this->permanents() : array_filter(array_map(fn ($target) => $this->targetObject((string) $target), $targets));
        if ($what[0] === '{') {
            return count(array_filter($aimed, fn (GameObject $object) => $this->selects($object, Selector::described($what), $seat, $asker)));
        }

        return max([0, ...array_map(fn (GameObject $object) => $what === 'colors' ? count($object->definition()->colors) : $object->counter(substr($what, 9)), $aimed)]);
    }

    /** How many spells of a kind a player has cast this turn, or kicked with `cast_kicked`. */
    private function castThisTurn(int $seat, string $kind, string $how = 'cast'): int
    {
        return $this->timesHappened($how, 'you', $kind === 'any' ? '{any}' : $kind, null, $seat);
    }

    /** Whether an ability's cost gives up its own source, which then pays for nothing else. */
    private static function givesUpItself(array $cost): bool
    {
        return ($cost['sacrifice'] ?? false) || ($cost['exileBattlefield'] ?? false);
    }

    /**
     * How much more generic mana (less, below 0) an ability costs now, and its
     * mana cost with the colored mana added or taken off.
     *
     * @param int           $seat
     * @param GameObject    $object
     * @param array         $ability
     * @param string        $mana
     * @param string[]|null $targets Null before they are chosen.
     *
     * @return array{0: int, 1: string, 2: bool} The last: whether it cannot be brought below one mana.
     */
    private function abilityTax(int $seat, GameObject $object, array $ability, string $mana, ?array $targets): array
    {
        // `You may pay {0} rather than pay the equip cost of the first equip ability you activate each turn.`
        if (self::isEquip($ability) && $this->isRuled('equips free', $seat) && $this->timesHappened('equip', 'you', '{any}', null, $seat) === 0) {
            return [0, '', false];
        }
        $changes = isset($ability['less']) ? [[$ability['less'], $object]] : [];
        $sort = fn (string $is): bool => match ($is) {
            'equip' => self::isEquip($ability),
            // A door of a Room; see CardDefinition::roomCard().
            'unlock' => str_contains($ability['text'] ?? '', ': Unlock the '),
            'loyalty' => isset($ability['cost']['loyalty']),
            default => $ability[$is] ?? false,
        };
        foreach ($this->permanents() as $permanent) {
            foreach ($permanent->definition()->abilityCosts as $change) {
                if ($this->gained($permanent, $change) && (! isset($change['sort']) || $sort($change['sort'])) && ! (($change['other'] ?? false) && $permanent->id === $object->id) && match (true) {
                    isset($change['there']) && $change['there'] !== $object->zone => false,
                    // Of those this player activates, also for mana.
                    ($change['first'] ?? false) && ($permanent->controller !== $seat || $this->timesHappened('activated', 'you', $change['of'], null, $seat) + $this->timesHappened('activated for mana', 'you', $change['of'], null, $seat) > 0) => false,
                    isset($change['of']) => $this->selects($object, Selector::described($change['of']), $permanent->controller, $permanent),
                    $change['own'] ?? false => $object === $permanent,
                    default => $permanent->controller === $seat,
                }) {
                    $changes[] = [$change, $permanent];
                }
            }
        }
        [$tax, $floor] = [0, false];
        foreach ($changes as [$change, $asker]) {
            [$generic, $more, $less] = $this->costChange($change, $seat, $asker, $object->id, $targets);
            $tax += $generic;
            $mana = self::lessColored($mana, $less, $tax).$more;
            $floor = $floor || ($change['floor'] ?? false) && $generic < 0;
        }

        return [$tax, $mana, $floor];
    }

    /** A cost with the loyalty counters it takes now: `Planeswalkers' loyalty abilities you activate cost an additional [+1] to activate.` */
    private function loyaltyCost(int $seat, array $cost): array
    {
        if (! is_int($cost['loyalty'] ?? null)) {
            return $cost;
        }
        foreach ($this->standing('loyal more you') as [$ruler, $n]) {
            $cost['loyalty'] += $ruler->controller === $seat ? (int) $n : 0;
        }

        return $cost;
    }

    /** `Each spell that would cost less than three mana to cast costs three mana to cast.`: how much every spell costs at least, once all else is counted. */
    private function leastSpellCost(): int
    {
        return max([0, ...array_map(fn (array $rule) => (int) explode(' ', $rule[1])[1], $this->standing('costs least'))]);
    }

    /** Whether an ability is one of equip. */
    private static function isEquip(array $ability): bool
    {
        return str_starts_with($ability['text'] ?? '', 'Equip') && ($ability['effects'][0]['type'] ?? '') === 'attach';
    }

    /** What is left of a reduction that cannot bring a cost below one mana. */
    private static function flooredTax(string $mana, int $tax, bool $floor): int
    {
        preg_match_all('/\{([^}]+)\}/', $mana, $symbols);
        $generic = array_sum(array_map('intval', array_filter($symbols[1], 'ctype_digit')));

        return $floor && $generic > 0 && array_filter($symbols[1], fn (string $symbol) => ! ctype_digit($symbol)) === [] ? max($tax, 1 - $generic) : $tax;
    }

    /** Takes colored mana off a cost: what it does not have in it is generic mana less (rule 118.7c). */
    private static function lessColored(string $cost, string $colored, int &$tax): string
    {
        preg_match_all('/\{\w+\}/', $colored, $symbols);
        foreach ($symbols[0] as $symbol) {
            $at = strpos($cost, strtoupper($symbol));
            if ($at === false) {
                // `This effect reduces only the amount of colored mana you pay.`: not then.
                $tax -= $symbol === strtoupper($symbol) ? 1 : 0;
            } else {
                $cost = substr_replace($cost, '', $at, strlen($symbol));
            }
        }

        return $cost;
    }

    /**
     * Ashiok, Wicked Manipulator: if `$seat` would pay life while their library
     * has at least that many cards, exile that many cards from the top instead.
     */
    private function payLifeByExile(int $seat, int $amount): bool
    {
        if ($amount <= 0 || ! $this->isRuled('life paid by exile', $seat)) {
            return false;
        }
        $player = $this->players[$seat];
        if (count($player->library) < $amount) {
            return false;
        }
        foreach (array_slice(array_reverse($player->library), 0, $amount) as $id) {
            $this->moveTo($this->objects[$id], GameObject::EXILE);
        }
        $this->log("{$player->name} exiles the top {$amount} card(s) of their library instead of paying {$amount} life.");

        return true;
    }
}
