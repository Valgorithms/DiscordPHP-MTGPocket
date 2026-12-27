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
 * What players do to something of their own, of their choice: the effect
 * `edict`, read by {@see OwnChoiceText}.
 *
 * Everyone chooses in turn order, starting with the player whose turn it is
 * (rule 101.4), and nothing happens until all have chosen: then it happens to
 * everything at once. A player with nothing to choose is not asked. The plan is
 * a list of groups, one for each player: the `cards` to choose among, how many
 * (`count`, or from `least` to `count`), and what was `selected`; `kinds` has
 * the cards of each kind when one of each is chosen, `total` limits their
 * power, `pool` is what is sacrificed if it is not chosen, and `few` and
 * `free` are about what untaps, see {@see Untapping}.
 *
 * @since 0.8.0
 */
trait OwnChoices
{
    /**
     * `edict`: has players choose, and does it when there is nothing to choose.
     *
     * @param EffectContext $fx
     */
    private function effectEdict(EffectContext $fx): void
    {
        $effect = $fx->effect;
        // Annihilator says neither who nor what.
        $seats = ! isset($effect['kind']) && ! isset($effect['kinds']) || ! isset($effect['each']) && ! isset($effect['you']) && $fx->target === null
            ? $fx->opponents
            : $this->whoLoses($effect, $fx->target, $fx->controller);
        $players = count($this->players);
        usort($seats, fn (int $a, int $b) => ($a - $this->active + $players) % $players <=> ($b - $this->active + $players) % $players);
        $does = ['do' => $effect['do'] ?? 'sacrifice'] + array_intersect_key($effect, ['zone' => true, 'tapped' => true, 'counters' => true, 'down' => true]) + (isset($effect['rest']) ? ['keep' => true] : []);
        // `For each player, choose a creature that player controls.`: of whom each of them chooses; null is everyone.
        $whose = fn (int $seat): array => match ($effect['by'] ?? null) {
            'each' => array_keys($this->players),
            'all' => [null],
            'others' => [$this->opponent($seat)],
            default => [$seat],
        };
        // `Return half the creatures they control … of your choice`: theirs, and someone else says which.
        $chooser = ($effect['chooser'] ?? null) === 'you' ? $fx->controller : null;
        $chosenBy = fn (int $seat): array => $chooser === null || $chooser === $seat ? [] : ['seat' => $chooser, 'of' => $seat];
        $this->advanceOwnChoices(array_merge(...array_map(fn (int $seat) => array_map(fn (?int $of) => $chosenBy($seat) + $this->ownChoiceOf($seat, $effect, $fx, $of), $whose($seat)), $seats)), $does);
    }

    /** What one player chooses among, and how many. */
    private function ownChoiceOf(int $seat, array $effect, EffectContext $fx, ?int $of): array
    {
        $zone = $effect['zone'] ?? GameObject::BATTLEFIELD;
        $does = $effect['do'] ?? 'sacrifice';
        $all = in_array($does, ['sacrifice', 'discard'], true) && $this->isSpared($does, $seat, $fx->controller) ? [] : match ($zone) {
            // Not what is entering from there.
            GameObject::HAND => array_map(fn (int $id) => $this->objects[$id], array_values(array_diff($this->players[$seat]->hand, array_column($this->pendingEntries, 'object')))),
            GameObject::GRAVEYARD => array_map(fn (int $id) => $this->objects[$id], array_merge(...array_map(fn (int $one) => $this->players[$one]->graveyard, $of === null ? array_keys($this->players) : [$of]))),
            // Also what is not on the battlefield.
            'own' => [...$this->permanents($of), ...array_map(fn (int $id) => $this->objects[$id], $this->players[$seat]->hand)],
            default => $does === 'sacrifice' ? array_filter($this->permanents($of), $this->canBeSacrificed(...)) : $this->permanents($of),
        };
        $among = fn (string $kind): array => $zone === 'own' ? array_values($all) : array_values(array_filter($all, fn (GameObject $o) => $zone === GameObject::BATTLEFIELD
            ? $this->selects($o, Selector::group($kind), $fx->controller, $fx->source) : Selector::fits(Selector::cards($kind), fn (string $term) => Selector::isOneOf($o->id, $term) || (str_starts_with($term, 'now:') ? $this->wasNow($o, substr($term, 4)) : Selector::cardTerm($o->printed(), $term)))));
        $ids = fn (array $objects): array => array_map(fn (GameObject $o) => $o->id, $objects);
        $kinds = isset($effect['kinds']) ? array_map(fn (string $kind) => $ids($among($kind)), $effect['kinds']) : null;
        $eligible = $kinds === null ? $among($effect['kind'] ?? 'permanent') : array_values(array_filter($all, fn (GameObject $o) => in_array($o->id, array_merge(...$kinds), true)));
        // `… a creature with the greatest power among creatures they control`: of those that tie for it.
        if (isset($effect['pick'], $effect['kind']) && $eligible !== []) {
            [$most, $what] = explode(' ', $effect['pick'], 2);
            $measure = fn (GameObject $o): int => match ($what) {
                'power' => $this->power($o),
                'toughness' => $this->toughness($o),
                default => $o->battlefieldManaValue(),
            };
            $best = ($most === 'greatest' ? 'max' : 'min')(array_map($measure, $eligible));
            $eligible = array_values(array_filter($eligible, fn (GameObject $o) => $measure($o) === $best));
        }
        $cards = $ids($eligible);
        $n = count($cards);
        if ($effect['random'] ?? false) {
            $picked = array_slice($this->random()->shuffleArray($cards), 0, $fx->amount);
            [$cards, $eligible, $n] = [$picked, array_map(fn (int $id) => $this->objects[$id], $picked), count($picked)];
        }
        $count = match (true) {
            $kinds !== null => count(self::oneOfEach($kinds)),
            isset($effect['half']) => intdiv($n + ($effect['half'] === 'up' ? 1 : 0), 2),
            // As many as whoever has the fewest.
            $effect['evenly'] ?? false => min(array_map(fn (int $one) => count($zone === GameObject::HAND ? $this->players[$one]->hand
                : array_filter($this->permanents($one), fn (GameObject $o) => $this->selects($o, Selector::group($effect['kind']), $fx->controller, $fx->source))), array_keys($this->players))),
            default => max(0, min($fx->amount, $n)),
        };
        $keeps = isset($effect['rest']);
        if ($n === 0) {
            // `Each opponent who can't …`
            $this->happens('unable', $seat, $fx->source);
        }
        $least = match (true) {
            ($effect['upTo'] ?? false) || isset($effect['total']) => 0,
            // One permanent can be both the artifact and the creature that is kept.
            $kinds !== null && $keeps => min(1, $count),
            default => $count,
        };

        return ['seat' => $seat, 'cards' => $cards, 'incarnations' => array_combine($cards, array_map(fn (GameObject $o) => $o->incarnation, $eligible)), 'count' => $count,
            'selected' => $count === 0 ? [] : ($least === $n ? $cards : null)]
            + ($least === $count ? [] : ['least' => $least])
            + ($kinds === null ? [] : ['kinds' => $kinds])
            + (isset($effect['total']) ? ['total' => $effect['total']] : [])
            + (isset($effect['unlike']) ? ['unlike' => true] : [])
            + ($keeps ? ['pool' => $ids($among($effect['rest']))] : []);
    }

    /**
     * One card for as many of the kinds as there can be, each a different one.
     *
     * @param int[][] $kinds The cards of each kind, those that are taken first at the front.
     *
     * @return array<int, int> The kinds that each card is for, by card.
     */
    public static function oneOfEach(array $kinds): array
    {
        $for = [];
        $place = function (int $kind, array &$tried) use (&$place, &$for, $kinds): bool {
            foreach ($kinds[$kind] as $id) {
                if (! in_array($id, $tried, true)) {
                    $tried[] = $id;
                    // What it was for may have another one.
                    if (! isset($for[$id]) || $place($for[$id], $tried)) {
                        $for[$id] = $kind;

                        return true;
                    }
                }
            }

            return false;
        };
        foreach (array_keys($kinds) as $kind) {
            $tried = [];
            $place($kind, $tried);
        }

        return $for;
    }

    /**
     * Why a player can't choose these, or null when they can.
     *
     * @param array $group One player's part of the plan.
     * @param int[] $ids
     *
     * @return string|null
     */
    private function whyNotChosen(array $group, array $ids): ?string
    {
        $least = $group['least'] ?? $group['count'];
        if (! array_is_list($ids) || count($ids) > $group['count'] || count($ids) < $least || count(array_unique($ids, SORT_REGULAR)) !== count($ids)) {
            return $least === $group['count'] ? "Choose exactly {$least} distinct ones." : "Choose {$least} to {$group['count']} distinct ones.";
        }
        foreach ($ids as $id) {
            if (! is_int($id) || ! in_array($id, $group['cards'], true)) {
                return 'Choose only among those that are offered.';
            }
        }
        if (isset($group['kinds'])) {
            $chosen = array_map(fn (array $kind) => array_values(array_intersect($kind, $ids)), $group['kinds']);
            if (count(self::oneOfEach($chosen)) !== count($ids)) {
                return 'Choose one of each kind.';
            }
            foreach ($group['kinds'] as $i => $kind) {
                if (isset($group['pool']) && $kind !== [] && $chosen[$i] === []) {
                    return 'Choose one of each kind.';
                }
            }
        }
        if (isset($group['total']) && array_sum(array_map(fn (int $id) => $this->power($this->objects[$id]), $ids)) > $group['total']) {
            return "Their total power can be at most {$group['total']}.";
        }

        if (isset($group['unlike']) && count(array_unique(array_map(fn (int $id) => $this->objects[$id]->definition()->name, $ids))) !== count($ids)) {
            return 'Their names have to be different.';
        }

        return isset($group['few']) ? $this->whyNotUntapped($group, $ids) : null;
    }

    /**
     * Chooses for the current simultaneous choice. All players' selections wait
     * until the last answer; invalid answers change nothing.
     *
     * @param int   $seat
     * @param int   $choiceId Identity from choiceAwaiting().
     * @param int[] $ids      Distinct objects, from the current choice's `min` to its `max`.
     *
     * @return void
     */
    public function chooseSacrifice(int $seat, int $choiceId, array $ids): void
    {
        $choice = $this->pendingChoice;
        if ($this->stage !== self::PLAYING || $choice === null || $choice['type'] !== 'sacrifice' || $choice['seat'] !== $seat || $choice['id'] !== $choiceId) {
            throw new GameException('That choice is no longer available to you.');
        }
        $groups = $choice['groups'];
        if (($why = $this->whyNotChosen($groups[$choice['group']], $ids)) !== null) {
            throw new GameException($why);
        }
        $does = $choice['does'] ?? ['do' => 'sacrifice'];
        $groups[$choice['group']]['selected'] = array_values($ids);
        $this->validateOwnChoices($groups, $does);
        $resume = $choice['resume'];
        $this->followed = $resume['followed'] ?? [];
        $this->exiler = [$resume['item']['object'], $resume['item']['incarnation']];
        $this->pendingChoice = null;
        if ($this->advanceOwnChoices($groups, $does, $resume)) {
            return;
        }
        $this->runSteps($resume['item'], $resume['steps'], $resume['self']);
        $this->settle();
    }

    /** Validates the whole plan before any state changes. */
    private function validateOwnChoices(array $groups, array $does): void
    {
        $zone = $does['zone'] ?? GameObject::BATTLEFIELD;
        $seats = $seen = [];
        // What is only chosen can be anyone's, and be chosen twice.
        $free = ($does['do'] ?? null) === 'choose';
        foreach (array_is_list($groups) ? $groups : [null] as $group) {
            $seat = is_array($group) ? $group['seat'] ?? null : null;
            $cards = $group['cards'] ?? null;
            $count = $group['count'] ?? null;
            $least = $group['least'] ?? $count;
            $owner = is_array($group) ? $group['of'] ?? $seat : null;
            if (! is_int($seat) || ! isset($this->players[$seat]) || ! is_int($owner) || ! isset($this->players[$owner]) || isset($seats[$seat]) && ! $free || ! is_array($cards) || ! array_is_list($cards) || ! is_array($group['incarnations'] ?? null)
                || ! is_int($count) || $count < 0 || $count > count($cards) || ! is_int($least) || $least < 0 || $least > $count || ! array_key_exists('selected', $group)
                || ! is_int($group['total'] ?? 0) || ($group['unlike'] ?? true) !== true || ! self::areIds($group['pool'] ?? []) || ! is_array($group['kinds'] ?? []) || array_filter($group['kinds'] ?? [], fn (mixed $kind) => ! self::areIds($kind)) !== []
                || isset($group['few']) !== isset($group['free']) || isset($group['few']) && (! self::areLimits($group['few']) || ! self::areIds($group['free']))
                || $group['selected'] === null && ($count === 0 || $least === count($cards))) {
                throw new GameException('Invalid sacrifice selection plan.');
            }
            $seats[$seat] = true;
            foreach ($cards as $id) {
                $object = is_int($id) ? ($this->objects[$id] ?? null) : null;
                if ($object === null || isset($seen[$id]) && ! $free || ! in_array($object->zone, $zone === 'own' ? [GameObject::BATTLEFIELD, GameObject::HAND] : [$zone], true) || ! $free && ($object->zone === GameObject::BATTLEFIELD ? $object->controller : $object->owner) !== $owner
                    || $object->incarnation !== ($group['incarnations'][$id] ?? null)) {
                    throw new GameException('That sacrifice selection is no longer legal.');
                }
                $seen[$id] = true;
            }
            if ($group['selected'] !== null && (! is_array($group['selected']) || $this->whyNotChosen($group, $group['selected']) !== null)) {
                throw new GameException('Invalid sacrifice selection plan.');
            }
        }
    }

    /** Whether something is a list of numbers, as those of objects are. */
    private static function areIds(mixed $ids): bool
    {
        return is_array($ids) && array_is_list($ids) && array_filter($ids, fn (mixed $id) => ! is_int($id)) === [];
    }

    /** Requests the next player's choice, or does it to everything that was chosen. */
    private function advanceOwnChoices(array $groups, array $does, ?array $resume = null): bool
    {
        $this->validateOwnChoices($groups, $does);
        foreach ($groups as $index => $group) {
            if ($group['selected'] === null) {
                $this->pendingChoice = ['type' => 'sacrifice', 'id' => $this->nextChoiceId++, 'seat' => $group['seat'],
                    'cards' => $group['cards'], 'count' => $group['count'], 'min' => $group['least'] ?? $group['count'], 'max' => $group['count'],
                    'group' => $index, 'groups' => $groups, 'does' => $does] + ($resume === null ? [] : ['resume' => $resume]);

                return true;
            }
        }
        $chosen = array_merge(...array_map(fn (array $group) => isset($group['pool']) ? array_values(array_diff($group['pool'], $group['selected'])) : $group['selected'], $groups));
        $this->doToChosen(array_map(fn (int $id) => $this->objects[$id], $chosen), $does);

        return false;
    }

    /**
     * Does it to all that was chosen, as one event, even when what watches for it is among them.
     *
     * @param GameObject[] $chosen
     * @param array        $does
     */
    private function doToChosen(array $chosen, array $does): void
    {
        $name = fn (GameObject $o): string => $this->players[in_array($does['zone'] ?? null, [null, 'own'], true) ? $o->controller : $o->owner]->name;
        $from = isset($does['zone']) && $does['zone'] !== 'own' ? " from their {$does['zone']}" : '';
        $act = match ($does['do']) {
            'exile' => function (GameObject $o) use ($name, $from, $does): void {
                $down = $does['down'] ?? false;
                $this->log("{$name($o)} exiles ".($down ? 'a card' : $o->name()).$from.($down ? ' face down.' : '.'));
                $this->moveTo($o, GameObject::EXILE);
                if ($down) {
                    $this->exiledFaceDown($o, $down === 'seen' ? $o->owner : null);
                }
            },
            'hand' => function (GameObject $o) use ($name, $from): void {
                $this->log("{$name($o)} returns {$o->name()}{$from} to its owner's hand.");
                $this->moveTo($o, GameObject::HAND);
            },
            'battlefield' => function (GameObject $o) use ($name, $from, $does): void {
                $this->log("{$name($o)} puts {$o->name()}{$from} onto the battlefield.");
                $this->putOntoBattlefield($o, $o->owner, tapped: $does['tapped'] ?? false);
            },
            'tap', 'untap' => function (GameObject $o) use ($name, $does): void {
                $this->log("{$name($o)} {$does['do']}s {$o->name()}.");
                $this->setTappedByEffect($o, $does['do'] === 'tap');
            },
            'top', 'bottom' => function (GameObject $o) use ($name, $from, $does): void {
                // Nobody else gets to see a card of a hand.
                $this->log("{$name($o)} puts ".($does['zone'] === GameObject::HAND ? 'a card' : $o->name())."{$from} on ".($does['do'] === 'top' ? 'top' : 'the bottom').' of their library.');
                $this->backToLibrary($o->id, $does['do'] === 'top');
                $this->happens('tucked', $o->owner, $o);
            },
            'library' => function (GameObject $o) use ($name, $from, $does): void {
                $this->log("{$name($o)} shuffles ".($does['zone'] === GameObject::HAND ? 'a card' : $o->name())."{$from} into their library.");
                $this->shuffleIn([$o]);
            },
            'destroy' => fn (GameObject $o) => $this->destroy($o),
            'blight' => function (GameObject $o) use ($name, $does): void {
                $this->log("{$name($o)} puts {$does['counters']} -1/-1 on {$o->name()} (blight).");
                $this->putCounters($o, '-1/-1', $does['counters']);
            },
            'choose' => function (GameObject $o) use ($name): void {
                $this->log($o->zone === GameObject::HAND ? "{$name($o)} chooses a card in their hand." : "{$o->name()} is chosen.");
                $this->happens('chosen', $o->controller, $o);
            },
            'reveal' => function (GameObject $o) use ($name): void {
                $this->log("{$name($o)} reveals {$o->name()}.");
                $this->happens('revealed', $o->owner, $o);
            },
            'devour' => function (GameObject $o) use ($name): void {
                $this->log("{$name($o)} has {$o->name()} devoured.");
                $this->pendingEntries[0]['entryState']['devoured'][] = $o->id;
                $this->sacrifice($o);
            },
            default => function (GameObject $o) use ($name): void {
                $this->log("{$name($o)} sacrifices {$o->name()}.");
                $this->sacrifice($o);
            },
        };
        if (in_array($does['do'], ['sacrifice', 'destroy', 'devour'], true)) {
            // All at once: what one of them makes indestructible stays, also if that one goes first.
            $chosen = $does['do'] === 'destroy' ? array_filter($chosen, fn (GameObject $o) => ! $this->hasKeyword($o, 'indestructible')) : $chosen;
            $this->withDeathObservers($chosen, $act);
        } elseif ($does['do'] === 'discard') {
            // All that one player discards is discarded at once.
            foreach (array_unique(array_map(fn (GameObject $o) => $o->owner, $chosen)) as $seat) {
                $this->discardCards($seat, array_values(array_map(fn (GameObject $o) => $o->id, array_filter($chosen, fn (GameObject $o) => $o->owner === $seat))));
            }
        } else {
            array_walk($chosen, fn (GameObject $o) => $act($o));
        }
    }

    /** Checks a saved choice; see {@see Game::fromArray()}. */
    private function assertSavedOwnChoice(array $choice, int $version): void
    {
        $groups = $choice['groups'] ?? null;
        $index = $choice['group'] ?? null;
        $group = is_array($groups) && is_int($index) ? ($groups[$index] ?? null) : null;
        $resume = $choice['resume'] ?? null;
        $does = $choice['does'] ?? ['do' => 'sacrifice'];
        if ($version < 5 || $this->stage !== self::PLAYING || ! is_array($group) || ! is_int($choice['id'] ?? null) || $choice['id'] < 1 || $this->nextChoiceId <= $choice['id'] ||
            ! is_array($does) || ! in_array($does['do'] ?? null, ['choose', 'reveal', 'sacrifice', 'devour', 'destroy', 'exile', 'hand', 'battlefield', 'tap', 'untap', 'top', 'bottom', 'library', 'blight', 'discard'], true) || $does['do'] === 'blight' && (! is_int($does['counters'] ?? null) || $does['counters'] < 1) ||
            ! in_array($does['zone'] ?? null, in_array($does['do'], ['battlefield', 'top', 'bottom', 'library'], true) ? [GameObject::HAND, GameObject::GRAVEYARD] : [null, GameObject::HAND, GameObject::GRAVEYARD, ...($does['do'] === 'exile' ? ['own'] : [])], true) ||
            ! is_int($choice['count'] ?? null) || $choice['count'] < 1 ||
            ! array_key_exists('selected', $group) || $group['selected'] !== null || ($choice['seat'] ?? null) !== ($group['seat'] ?? null) ||
            ($choice['cards'] ?? null) !== ($group['cards'] ?? null) || $choice['count'] !== ($group['count'] ?? null) ||
            ($choice['min'] ?? null) !== ($group['least'] ?? $choice['count']) || ($choice['max'] ?? null) !== $choice['count'] ||
            ! is_array($resume) || ! is_array($resume['item'] ?? null) || ! is_array($resume['steps'] ?? null) || ! array_is_list($resume['steps']) || ! array_key_exists('self', $resume) ||
            ! is_int($resume['item']['object'] ?? null) || ! isset($this->objects[$resume['item']['object']]) ||
            ! is_int($resume['item']['incarnation'] ?? null) || ! is_int($resume['item']['controller'] ?? null) || ! isset($this->players[$resume['item']['controller']]) || ! is_int($resume['item']['x'] ?? null) ||
            ($resume['self'] !== null && (! is_array($resume['self']) || ! array_is_list($resume['self']) || count($resume['self']) !== 2 ||
                ! is_int($resume['self'][0]) || ! isset($this->objects[$resume['self'][0]]) || ! is_int($resume['self'][1]))) || ! is_array($resume['followed'] ?? null)) {
            throw new GameException('Invalid saved sacrifice choice.');
        }
        self::assertSavedSteps($resume['steps'], 'Invalid saved sacrifice continuation.');
        $this->validateOwnChoices($groups, $does);
        foreach ($groups as $previous => $candidate) {
            if ($candidate['selected'] === null) {
                if ($previous !== $index) {
                    throw new GameException('Invalid saved sacrifice choice order.');
                }
                break;
            }
        }
    }
}
