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
 * Targets that have to go together: `two target creatures that share a
 * creature type`, `cards with total mana value 3 or less`.
 *
 * The first effect of such a clause has the rules in `agree`, as
 * {@see AgreeText} writes them, about as many targets as its
 * `distinctTargets` or `agreeing` says.
 *
 * @since 0.8.0
 */
trait Agreeing
{
    /**
     * What is wrong with the targets chosen so far, or null when they go together.
     *
     * @param array[]  $effects
     * @param string[] $targets The first of them, or all.
     *
     * @return string|null Such as `cards from a single graveyard`.
     */
    public function whyNotTogether(array $effects, array $targets): ?string
    {
        foreach (self::agreeingClauses($effects) as [$first, $many, $rules]) {
            $chosen = array_filter(array_slice($targets, $first, $many), fn (string $target) => str_starts_with($target, 'o:'));
            $objects = array_values(array_map(fn (string $target) => $this->objects[(int) explode(':', $target)[1]], $chosen));
            foreach ($rules as $rule) {
                if ($rule === 'theirs') {
                    // A player, or the planeswalker whose controller it is.
                    $of = $targets[$first] ?? '-';
                    $seat = match ($of[0]) {
                        'p' => (int) substr($of, 2),
                        'o' => array_shift($objects)->controller,
                        default => null,
                    };
                    if (array_filter($objects, fn (GameObject $o) => $o->controller !== $seat) !== []) {
                        return 'targets which that player controls';
                    }
                } elseif (count($objects) > 0 && ($wrong = $this->disagree($rule, $objects)) !== null) {
                    return $wrong;
                }
            }
        }

        return null;
    }

    /**
     * Whether targets that go together can still be chosen, after those chosen already.
     *
     * @param array[]    $effects
     * @param string[][] $options What each target may be, by its place.
     * @param string[]   $chosen
     *
     * @return bool
     */
    private function goTogether(array $effects, array $options, array $chosen = []): bool
    {
        if ($this->whyNotTogether($effects, $chosen) !== null) {
            return false;
        }
        foreach (self::agreeingClauses($effects) as [$first, $many]) {
            if (count($chosen) < $first + $many && ! $this->canFinish($effects, $options, array_pad(array_slice($chosen, 0, $first + $many), $first, '-'), $first, min($first + $many, count($options)))) {
                return false;
            }
        }

        return true;
    }

    /**
     * What a player may choose for the next target of a spell or ability: only what goes with the others.
     *
     * @param int      $seat
     * @param array[]  $effects
     * @param string[] $kinds   Of all its targets.
     * @param string[] $chosen  Those before it.
     * @param int      $source
     *
     * @return string[]
     */
    private function nextTargets(int $seat, array $effects, array $kinds, array $chosen, int $source): array
    {
        $kinds = array_values($kinds);
        $next = $this->targetOptions($seat, $kinds[count($chosen)], null, $source);

        return self::agreeingClauses($effects) === [] ? self::notChosenYet($effects, $next, $chosen)
            : $this->agreeing($effects, [count($chosen) => $next] + array_map(fn (string $kind) => $this->targetOptions($seat, $kind, null, $source), $kinds), $chosen);
    }

    /**
     * Those of the options for the next target that go with the others.
     *
     * @param array[]    $effects
     * @param string[][] $options For every target.
     * @param string[]   $chosen
     *
     * @return string[]
     */
    public function agreeing(array $effects, array $options, array $chosen): array
    {
        $next = self::notChosenYet($effects, $options[count($chosen)] ?? [], $chosen);

        return self::agreeingClauses($effects) === [] ? $next : array_values(array_filter($next, fn (string $option) => $this->goTogether($effects, $options, [...$chosen, $option])));
    }

    /**
     * Those of the options that were not chosen already for the same `two target lands`.
     *
     * @param array[]  $effects
     * @param string[] $options
     * @param string[] $chosen
     *
     * @return string[]
     */
    private static function notChosenYet(array $effects, array $options, array $chosen): array
    {
        $groups = self::targetGroups($effects);
        $clause = $groups[count($chosen)] ?? null;
        $taken = array_filter($chosen, fn (string $target, int $slot) => $target !== '-' && $clause !== null && ($groups[$slot] ?? null) === $clause, ARRAY_FILTER_USE_BOTH);

        return $taken === [] ? $options : array_values(array_diff($options, $taken));
    }

    /** {@see nextTargets()} for a spell that is being cast. */
    public function nextCastTargets(int $seat, int $id, string $how, int $x, array $chosen): array
    {
        $card = self::faceOf($this->objects[$id]->printed(), $how);

        return $this->nextTargets($seat, self::effectsCast($card, self::castOptions($how), $x), self::castTargetKinds($card, self::castOptions($how), $this, $x), $chosen, $id);
    }

    /** {@see nextTargets()} for an ability that is being activated. */
    public function nextAbilityTargets(int $seat, int $id, int $index, ?int $x, array $chosen): array
    {
        return $this->nextTargets($seat, self::forX($this->objects[$id]->definition()->activated[$index]['effects'], $x ?? 0), $this->abilityKinds($seat, $id, $index, $x), $chosen, $id);
    }

    /**
     * Tries what is left of a clause, one target after the other.
     *
     * @param array[]    $effects
     * @param string[][] $options
     * @param string[]   $chosen
     * @param int        $first   Where the clause begins.
     * @param int        $end     Where it ends.
     *
     * @return bool
     */
    private function canFinish(array $effects, array $options, array $chosen, int $first, int $end): bool
    {
        $slot = count($chosen);
        if ($slot >= $end) {
            return true;
        }
        // What doesn't go with those chosen never will, so it isn't tried again; choosing none is as good as anything.
        $fitting = [];
        foreach (range($slot, $end - 1) as $at) {
            $same = array_search($options[$at], array_intersect_key($options, $fitting), true);
            $fitting[$at] = match (true) {
                $same !== false => $fitting[$same],
                in_array('-', $options[$at], true) => ['-'],
                default => array_values(array_filter($options[$at], fn (string $option) => ! in_array($option, array_slice($chosen, $first), true) && $this->whyNotTogether($effects, [...$chosen, $option]) === null)),
            };
        }
        // Each target is another one, so there have to be as many.
        $needed = array_filter($fitting, fn (array $some) => $some !== ['-']);
        if (count(array_unique(array_merge([], ...$needed))) < count($needed)) {
            return false;
        }
        // One that can't be the next can't be a later one either, when it is all the same which is which.
        $alike = count(array_unique($fitting, SORT_REGULAR)) === 1 && array_intersect(['theirs', 'worn', 'lesser power', 'lesser mv'], array_merge([], ...array_column(self::agreeingClauses($effects), 2))) === [];
        foreach ($fitting[$slot] as $option) {
            if ($this->canFinish($effects, $fitting + $options, [...$chosen, $option], $first, $end)) {
                return true;
            }
            if ($alike) {
                $fitting = array_fill_keys(array_keys($fitting), array_values(array_diff($fitting[$slot], [$option])));
            }
        }

        return false;
    }

    /**
     * The clauses of effects with targets that have to go together.
     *
     * @param array[] $effects
     *
     * @return array<int, array{0: int, 1: int, 2: string[]}> Where each begins, how many targets it has, and its rules.
     */
    private static function agreeingClauses(array $effects): array
    {
        $clauses = [];
        $slot = 0;
        foreach ($effects as $effect) {
            if (! isset($effect['target'])) {
                continue;
            }
            // The first of them says how many there are.
            if (isset($effect['agree']) && is_int($many = $effect['agreeing'] ?? $effect['distinctTargets'] ?? null)) {
                $clauses[] = [$slot - ($effect['behind'] ?? 0), $many, $effect['agree']];
            }
            $slot++;
        }

        return $clauses;
    }

    /**
     * What is wrong with some objects under one rule.
     *
     * @param string       $rule    See {@see AgreeText}.
     * @param GameObject[] $objects
     *
     * @return string|null
     */
    private function disagree(string $rule, array $objects): ?string
    {
        [$rule, $of] = explode(' ', $rule, 2) + [1 => ''];
        $word = (string) array_search($of, AlikeText::SHARED, true);
        // Whether every two of them have something in common.
        $alike = fn (bool $wanted): bool => array_filter($objects, fn (GameObject $one, int $i) => array_filter(
            array_slice($objects, $i + 1),
            fn (GameObject $other) => Selector::share(Selector::likeness($one->definition(), $of), Selector::likeness($other->definition(), $of)) !== $wanted
        ) !== [], ARRAY_FILTER_USE_BOTH) === [];
        $controllers = array_map(fn (GameObject $o) => $o->controller, $objects);

        return match ($rule) {
            'graveyard' => count(array_unique(array_map(fn (GameObject $o) => $o->owner, $objects))) > 1 ? 'cards from a single graveyard' : null,
            'controller' => count(array_unique($controllers)) > 1 ? 'targets with the same controller' : null,
            'players' => count(array_unique($controllers)) < count($controllers) ? 'targets controlled by different players' : null,
            // `with different names`: a card without a name has none that is the same as another's.
            'various' => $of === 'name' && count(array_unique($names = array_filter(array_map(fn (GameObject $o) => $o->name(), $objects), fn (string $name) => $name !== ''))) < count($names)
                || $of === 'mv' && count(array_unique(array_map(fn (GameObject $o) => $this->statistic('mv', "o:{$o->id}"), $objects))) < count($objects) ? 'targets with different '.($of === 'name' ? 'names' : 'mana values') : null,
            'share' => $alike(true) ? null : "targets that share a {$word}",
            'differ' => $alike(false) ? null : "targets that share no {$word}",
            'total' => array_sum(array_map(fn (GameObject $o) => max(0, $this->statistic(explode(' ', $of)[0], "o:{$o->id}")), $objects)) <= (int) explode(' ', $of)[1] ? null
                : 'targets with total '.(str_starts_with($of, 'mv') ? 'mana value' : 'power').' '.explode(' ', $of)[1].' or less',
            'worn' => array_filter(array_slice($objects, 1), fn (GameObject $o) => $o->attachedTo !== $objects[0]->id) !== [] ? 'something attached to the first target' : null,
            'lesser' => isset($objects[1]) && $this->statistic($of, "o:{$objects[1]->id}") > $this->statistic($of, "o:{$objects[0]->id}") ? 'a second target with equal or lesser '.($of === 'mv' ? 'mana value' : $of) : null,
        };
    }
}
