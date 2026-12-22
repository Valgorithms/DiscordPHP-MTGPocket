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
 * Works out the counts that {@see AmountText} writes: how many cards to draw
 * when X is the greatest power among creatures you control.
 *
 * @since 0.8.0
 */
trait Quantities
{
    /**
     * An effect with its counts worked out, as the game is now.
     *
     * @param array      $effect
     * @param GameObject $source
     * @param int        $controller
     * @param string|null $target
     * @param int|null   $incarnation The source's, when the ability was put on the stack.
     *
     * @return array
     */
    private function settled(array $effect, GameObject $source, int $controller, ?string $target, ?int $incarnation): array
    {
        // `that player … cards in their hand`: the one the trigger is about.
        $target ??= isset($effect['thatPlayer'], $effect['player']) ? "p:{$effect['player']}" : null;
        if (isset($effect['xIs'])) {
            // Never less than zero (rule 107.1b).
            $x = max(0, $this->quantity($effect['xIs'], $source, $controller, $incarnation, $target, $effect['one'] ?? null));
            unset($effect['xIs']);
            array_walk_recursive($effect, function (&$value) use ($x): void {
                if (is_string($value)) {
                    $value = match ($value) {
                        '#X' => $x,
                        '-#X' => -$x,
                        default => str_replace('$X', (string) $x, $value),
                    };
                }
            });
        }
        if (isset($effect['times'])) {
            $times = max(0, $this->quantity($effect['times'], $source, $controller, $incarnation, $target, $effect['one'] ?? null));
            unset($effect['times']);
            foreach ($effect['type'] === 'pump' ? ['power', 'toughness'] : ['amount'] as $key) {
                $effect[$key] = ($effect[$key] ?? 1) * $times;
            }
        }
        unset($effect['one']);

        return $effect;
    }

    /**
     * A text with the counts of its selectors worked out, as the game is now.
     *
     * @param string          $text        A selector, a kind of target or a filter.
     * @param GameObject|null $source
     * @param int             $controller
     * @param int|null        $x           The X of a cost, or null to leave it.
     * @param int|null        $incarnation The source's.
     * @param string|null     $target      What an effect before it was aimed at, for `target`.
     * @param GameObject|null $asked       What a selector is asked about.
     *
     * @return string
     */
    private function countedOut(string $text, ?GameObject $source, int $controller, ?int $x = 0, ?int $incarnation = null, ?string $target = null, ?GameObject $asked = null): string
    {
        // `creatures of the chosen type`: as its source entered; see ChoiceText.
        if ($source !== null && str_contains($text, '_is_chosen')) {
            $text = str_replace('_is_chosen', '_is_'.($source->chosen ?? 'none'), $text);
        }

        return Selector::count($text, function (string $count) use ($source, $controller, $x, $incarnation, $target, $asked): ?string {
            if ($source === null || $x === null && preg_match('/\bx\b/', $count)) {
                return null;
            }
            if (str_starts_with($count, 'names ')) {
                return $this->namesAmong(substr($count, 6), $source, $controller, $incarnation, $target, $asked);
            }

            return (string) $this->quantity((string) preg_replace('/\bx\b/', (string) $x, $count), $source, $controller, $incarnation, $target);
        });
    }

    /**
     * The names of some objects, as their numbers: `board you {creature}`,
     * `grave you {any}`, `exile with {any}`, or `chosen`.
     *
     * @return string Joined by `+`; 0 for none.
     */
    private function namesAmong(string $of, GameObject $source, int $controller, ?int $incarnation, ?string $target, ?GameObject $asked): string
    {
        if ($of === 'chosen') {
            return (string) Selector::nameNumber($source->chosen ?? '');
        }
        $but = str_starts_with($of, 'another ') ? $asked : null;
        [$where, $who, $kind] = explode(' ', (string) preg_replace('/^another /', '', $of), 3);
        $which = fn (string $word): ?string => $word === 'self' ? "o:{$source->id}:".($incarnation ?? $source->incarnation) : $target;
        $names = array_map(fn (GameObject $o) => $o->faceDown || $o === $but ? [] : Selector::namesOf($o->name()), $this->among($where, $who, $kind, $controller, $source, $which));

        return implode('+', array_map(Selector::nameNumber(...), array_unique(array_merge([], ...array_values($names))))) ?: '0';
    }

    /**
     * Kinds of target with the X of the cost in place.
     *
     * @param string[] $kinds
     * @param int      $x
     * @param bool     $most  Whether X can still be anything up to that.
     *
     * @return string[]
     */
    public static function kindsForX(array $kinds, int $x, bool $most = false): array
    {
        return array_map(function (string $kind) use ($x, $most): string {
            $kind = $most ? (string) preg_replace('/_is(?=_#(?:\d+,\+,)?x\b)/', '_le', $kind) : $kind;

            return Selector::count($kind, fn (string $count) => preg_match('/^(?:(\d+) \+ )?x$/', $count, $m) ? (string) ($x + (int) ($m[1] ?? 0)) : (preg_match('/\bx\b/', $count) ? preg_replace('/\bx\b/', (string) $x, $count) : null));
        }, $kinds);
    }

    /**
     * What a count comes to; see {@see AmountText} for how one is written.
     *
     * @param string      $count
     * @param GameObject  $source
     * @param int         $controller  Who `you` is.
     * @param int|null    $incarnation The source's; as it last was, when it is that no more.
     * @param string|null $target      `p:SEAT` or `o:ID…`, for `target`.
     * @param string|null $one         The same, for `prior`, `that` and `sacrificed`.
     *
     * @return int
     */
    private function quantity(string $count, GameObject $source, int $controller, ?int $incarnation = null, ?string $target = null, ?string $one = null): int
    {
        $of = fn (string $part): int => $this->quantity($part, $source, $controller, $incarnation, $target, $one);
        if (preg_match('/^(\d+) - (.+)$/', $count, $m)) {
            return (int) $m[1] - $of($m[2]);
        }
        if (str_contains($count, ' + ')) {
            return array_sum(array_map($of, explode(' + ', $count)));
        }
        if (preg_match('/^(\d+) \* (.+)$/', $count, $m)) {
            return (int) $m[1] * $of($m[2]);
        }
        if (preg_match('/^half_(up|down) (.+)$/', $count, $m)) {
            return $m[1] === 'up' ? (int) ceil($of($m[2]) / 2) : (int) floor($of($m[2]) / 2);
        }
        if (ctype_digit($count)) {
            return (int) $count;
        }
        $which = fn (string $word): ?string => match ($word) {
            'self' => "o:{$source->id}:".($incarnation ?? $source->incarnation),
            'host' => $source->attachedTo === null ? null : "o:{$source->attachedTo}",
            'target' => $target,
            default => $one,
        };
        [$word, $rest] = explode(' ', $count, 2) + [1 => ''];
        if (in_array($word, ['self', 'host', 'target', 'prior', 'that', 'sacrificed'], true)) {
            return $this->statistic($rest, $which($word));
        }
        if ($count === 'chosen_number') {
            return (int) $source->chosen;
        }
        if ($rest === '' && $word === 'hand') {
            return count($this->players[$controller]->hand);
        }
        [$first, $second] = explode(' ', $rest, 2) + [1 => ''];
        $player = $this->players[$controller];

        return match ($word) {
            'board', 'grave', 'exile' => count($this->among($word, $first, $second, $controller, $source, $which)),
            'named' => count(array_filter(
                $second === 'grave' ? $this->among('grave', $first, '{any}', $controller, $source, $which) : $this->among('board', $first, $second, $controller, $source, $which),
                fn (GameObject $o) => $o->definition()->name === $source->printed()->name
            )),
            'most' => max([0, ...$this->statistics($first, $second, $controller, $source, $which)]),
            'total' => array_sum($this->statistics($first, $second, $controller, $source, $which)),
            'various' => count(array_unique($this->statistics($first, $second, $controller, $source, $which))),
            'cardtypes' => count(array_filter(
                ['Artifact', 'Battle', 'Creature', 'Enchantment', 'Instant', 'Kindred', 'Land', 'Planeswalker', 'Sorcery'],
                fn (string $type) => array_filter($first === 'exile' ? $this->among('exile', ...explode(' ', $second, 2), controller: $controller, source: $source, which: $which) : $this->among('grave', $first, '{any}', $controller, $source, $which), fn (GameObject $o) => $o->definition()->is($type)) !== []
            )),
            'poison' => array_sum(array_map(fn (int $seat) => $this->players[$seat]->poison, $this->seatsOf($first, $controller, $which))),
            'hand' => array_sum(array_map(fn (int $seat) => count($this->players[$seat]->hand), $this->seatsOf($first, $controller, $which))),
            'counters' => $this->countersOn($which($first), $second),
            'attached' => ($host = $this->objects[(int) (explode(':', (string) $which($first))[1] ?? -1)] ?? null) === null ? 0
                : count(array_filter($this->attachments($host), fn (GameObject $o) => array_intersect(explode('|', $second), $o->definition()->subtypes) !== [])),
            'happened' => (function () use ($rest, $source, $controller): int {
                [$who, $what, $other, $kind] = explode(' ', $rest, 4);

                if (str_starts_with($other, 'before:')) {
                    return $this->timesHappened($what, $who, $kind, null, $controller, (int) substr($other, 7));
                }

                return $this->timesHappened($what, $who, $kind, $other === 'other' ? $source->id : null, $controller);
            })(),
            'devotion' => $this->devotion($controller, str_split($rest)),
            // Domain: a land with more than one of the types counts for each.
            'domain' => count(array_intersect(
                ['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'],
                array_merge([], ...array_map(fn (GameObject $o) => $o->definition()->isLand() ? $o->definition()->subtypes : [], array_values($this->permanents($controller))))
            )),
            'party' => $this->partySize($controller),
            'life' => $player->life,
            'speed' => $player->speed,
            'gained' => $player->gainedTurn === $this->turn ? $player->gained : 0,
            'kicked' => $source->kicks,
            'mutated' => count($source->mutations),
            // `hand`, `yours:creature` and the other counts that came first.
            default => $this->perCount($controller, $count, $source),
        };
    }

    /**
     * @param string                    $who
     * @param int                       $controller
     * @param \Closure(string): ?string $which
     *
     * @return int[]
     */
    private function seatsOf(string $who, int $controller, \Closure $which): array
    {
        if (in_array($who, ['you', 'opp', 'all'], true)) {
            return array_values(array_filter(array_keys($this->players), fn (int $seat) => $who === 'all' || ($seat === $controller) === ($who === 'you')));
        }
        $one = (string) $which($who);
        $id = (int) (explode(':', $one)[1] ?? -1);

        return match (true) {
            str_starts_with($one, 'p:') => [$id],
            isset($this->objects[$id]) => [$this->objects[$id]->controller],
            default => [],
        };
    }

    /**
     * The permanents or cards in graveyards that a count is about.
     *
     * @param string                    $where      `board`, `grave` or `exile`.
     * @param string                    $who
     * @param string                    $kind       A selector in braces.
     * @param int                       $controller
     * @param GameObject                $source
     * @param \Closure(string): ?string $which
     *
     * @return GameObject[]
     */
    private function among(string $where, string $who, string $kind, int $controller, GameObject $source, \Closure $which): array
    {
        if ($where === 'exile') {
            return $this->exiledCards("{$who} {$kind}", $source, $controller, (int) explode(':', (string) $which('self'))[2]);
        }
        $selector = Selector::described($this->countedOut($kind, $source, $controller)) ?? 'none';
        $seats = $this->seatsOf($who, $controller, $which);
        if ($where === 'grave') {
            $cards = array_map(fn (int $id) => $this->objects[$id], array_merge([], ...array_map(fn (int $seat) => $this->players[$seat]->graveyard, $seats)));

            return array_filter($cards, fn (GameObject $o) => Selector::fits($selector, fn (string $term) => Selector::cardTerm($o->definition(), $term)));
        }

        return array_filter($this->permanents(), fn (GameObject $o) => in_array($o->controller, $seats, true) && $this->selects($o, $selector, $controller, $source));
    }

    /**
     * A statistic of everything a count is about.
     *
     * @param string                    $statistic
     * @param string                    $among      `WHO {sel}`, with `board`, `grave` or `exile` before it.
     * @param int                       $controller
     * @param GameObject                $source
     * @param \Closure(string): ?string $which
     *
     * @return array<int|string>
     */
    private function statistics(string $statistic, string $among, int $controller, GameObject $source, \Closure $which): array
    {
        $words = explode(' ', $among, 3);
        [$where, $who, $kind] = in_array($words[0], ['board', 'grave', 'exile'], true) ? $words : ['board', ...explode(' ', $among, 2)];
        $objects = array_values($this->among($where, $who, $kind, $controller, $source, $which));

        return match ($statistic) {
            'name' => array_map(fn (GameObject $o) => $o->name(), $objects),
            'colors' => array_merge([], ...array_map(fn (GameObject $o) => $o->definition()->colors, $objects)),
            default => array_map(fn (GameObject $o) => $this->statistic($statistic, "o:{$o->id}"), $objects),
        };
    }

    /**
     * The power, toughness, mana value, … of one object: as it is now, or as
     * it last was on the battlefield when it has left (rule 608.2h).
     *
     * @param string      $statistic
     * @param string|null $one       `o:ID` or `o:ID:INCARNATION`.
     *
     * @return int
     */
    private function statistic(string $statistic, ?string $one): int
    {
        [$kind, $id, $incarnation] = explode(':', (string) $one) + [1 => '-1', 2 => null];
        $object = $kind === 'o' ? ($this->objects[(int) $id] ?? null) : null;
        if ($object === null) {
            return 0;
        }
        $known = $incarnation === null ? null : ($object->lastKnownStatistics[(int) $incarnation] ?? null);
        $here = $known === null && $object->zone === GameObject::BATTLEFIELD;

        return match ($statistic) {
            'power' => $known['power'] ?? ($here ? $this->power($object) : (int) $object->definition()->power),
            'toughness' => $known['toughness'] ?? ($here ? $this->toughness($object) : (int) $object->definition()->toughness),
            'mv' => match (true) {
                $here => $object->battlefieldManaValue(),
                $object->zone === GameObject::STACK => $object->definition()->cost->manaValue($this->xOnStack($object)),
                default => $object->definition()->cost->manaValue(),
            },
            'colors' => count($object->definition()->colors),
            // For `with the same name as that creature`; see Selector::nameNumber().
            'named' => Selector::nameNumber($object->faceDown ? '' : $object->name()),
            'id' => $object->id,
            'seat' => $object->lastKnownDamage[(int) $incarnation]['object']['controller'] ?? $object->controller,
            'spent' => strlen($object->spent),
            'spent_colors' => count(array_intersect(['W', 'U', 'B', 'R', 'G'], str_split($object->spent))),
            default => 0,
        };
    }

    /** A target as the object it is now: a spell's too, which is a target by its place on the stack. */
    private function objectOf(string $target): string
    {
        foreach (str_starts_with($target, 's:') ? $this->stack : [] as $item) {
            if ("s:{$item['id']}" === $target) {
                return $this->pinTarget("o:{$item['object']}");
            }
        }

        return count(explode(':', $target)) === 2 ? $this->pinTarget($target) : $target;
    }

    /** How many counters of a kind (or `any`) are on an object, or were as it left the battlefield. */
    private function countersOn(?string $one, string $kind): int
    {
        [, $id, $incarnation] = explode(':', (string) $one) + [1 => '-1', 2 => null];
        $object = $this->objects[(int) $id] ?? null;
        $counters = $incarnation === null ? null : ($object?->lastKnownDamage[(int) $incarnation]['object']['counters'] ?? null);
        $counters ??= $object->counters ?? [];

        return $kind === 'any' ? array_sum($counters) : (int) ($counters[$kind] ?? 0);
    }

    /**
     * Tells effects, and those they lead to, which object `$word` is in their
     * counts, or what it comes to when that can be said now.
     *
     * @param array[]    $effects
     * @param string     $word    `that`, `prior` or `sacrificed`.
     * @param string     $one     `o:ID:INCARNATION`.
     *
     * @return array[]
     */
    private function telling(array $effects, string $word, string $one): array
    {
        foreach ($effects as $key => $effect) {
            if (! is_array($effect)) {
                continue;
            }
            $known = fn (string $text): string => Selector::count($text, fn (string $count) => preg_match("/\\b{$word} (\\w+)/", $count, $m) ? str_replace($m[0], (string) $this->statistic($m[1], $one), $count) : null);
            $effect = array_map(fn ($value) => is_string($value) ? $known($value) : $value, $effect);
            foreach (['xIs', 'times'] as $count) {
                if (is_string($effect[$count] ?? null) && preg_match("/\\b{$word} /", $effect[$count].' ')) {
                    // A mana value stays what it was, and a spell is gone once it resolves.
                    $effect[$count] = (string) preg_replace_callback("/\\b{$word} (mv|spent_colors|spent)\\b/", fn (array $m) => (string) $this->statistic($m[1], $one), $effect[$count]);
                    $effect['one'] = $one;
                }
            }
            $effects[$key] = $this->telling($effect, $word, $one);
        }

        return $effects;
    }
}
