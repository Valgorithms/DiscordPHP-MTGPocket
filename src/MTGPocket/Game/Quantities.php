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
    /** An effect, or a condition, with a number for the X that was paid; see {@see XText}. */
    private static function knowingX(array|string $of, int $x): array|string
    {
        if (is_string($of)) {
            return (string) preg_replace('/(?<![\w#,:{])x(?![\w}])/', (string) $x, $of);
        }
        foreach (['xIs', 'yIs', 'times'] as $key) {
            if (is_string($of[$key] ?? null)) {
                $of[$key] = self::knowingX($of[$key], $x);
            }
        }

        return $of;
    }

    /** The total of an effect that divides, when the X that was paid is all there is to know. */
    private static function plainly(array $effect, int $x): ?int
    {
        $count = is_string($effect['xIs'] ?? null) ? self::knowingX($effect['xIs'], $x) : '';
        // `twice X instead if X is 6 or more`, `X instead if its madness cost was paid`: which has an X only then.
        if (preg_match('/^(.+) when (?:counts (\d+) (\d+)|cast_as madness) else (.+)$/', $count, $m)) {
            $count = ($m[2] === '' ? $x > 0 : (int) $m[3] >= (int) $m[2]) ? $m[1] : $m[4];
        }

        return $effect['total'] !== '#X' ? null : match (true) {
            ctype_digit($count) => (int) $count,
            (bool) preg_match('/^(\d+) ([*+-]) (\d+)$/', $count, $m) => ['*' => (int) $m[1] * (int) $m[3], '+' => (int) $m[1] + (int) $m[3], '-' => max(0, (int) $m[1] - (int) $m[3])][$m[2]],
            default => null,
        };
    }

    /**
     * What an effect says with its X known. What follows from it and says itself what its X is keeps that one.
     *
     * @param mixed $value
     * @param int   $x
     *
     * @return mixed
     */
    private static function filledIn(mixed $value, int $x): mixed
    {
        return match (true) {
            is_array($value) => array_map(fn (mixed $part) => is_array($part) && isset($part['xIs']) ? $part : self::filledIn($part, $x), $value),
            $value === '#X' => $x,
            $value === '-#X' => -$x,
            is_string($value) => str_replace('$X', (string) $x, $value),
            default => $value,
        };
    }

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
            $effect = self::filledIn($effect, $x);
        }
        // `an X/Y token, where X is … and Y is …`
        if (isset($effect['yIs'])) {
            $effect['token']['toughness'] = (string) max(0, $this->quantity($effect['yIs'], $source, $controller, $incarnation, $target, $effect['one'] ?? null));
            unset($effect['yIs']);
        }
        if (isset($effect['times'])) {
            // `Target attacking creature gets +1/+1 for each other attacking creature`: other than that one.
            if ($effect['type'] === 'pump' && array_intersect_key($effect, ['target' => 1, 'sameTarget' => 1]) !== [] && preg_match('/^o:(\d+)/', (string) $target, $m)) {
                $effect['times'] = preg_replace('/(?<=[{&])other(?=[&}])/', "not:id:{$m[1]}", $effect['times']);
            }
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
     * An effect with as much for each player as their own share: `Each player
     * loses half their life`. All of them are worked out before anyone does it.
     *
     * @param array       $effect With `ownIs`, a count in which `you` is each of them; see {@see OwnShareText}.
     * @param GameObject  $source
     * @param int         $controller
     * @param string|null $target
     * @param int         $incarnation
     *
     * @return array<int, array{0: array, 1: null}> Steps, in turn order.
     */
    private function ownShares(array $effect, GameObject $source, int $controller, ?string $target, int $incarnation): array
    {
        $seats = match (true) {
            isset($effect['player']) => [(int) $effect['player']],
            isset($effect['toEnchanted']) => array_filter([$source->enchantedPlayer], is_int(...)),
            $target === null && ! isset($effect['each']) => [$controller],
            default => $this->whoLoses($effect, $target, $controller),
        };
        $steps = [];
        foreach (array_intersect($this->turnOrderSeats(), $seats) as $seat) {
            $share = max(0, $this->quantity($effect['ownIs'], $source, $seat, $incarnation, "p:{$seat}"));
            $steps[] = [['thatPlayer' => true, 'player' => $seat]
                + array_map(fn (mixed $value) => $value === '#own' ? $share : $value, array_diff_key($effect, array_flip(['each', 'you', 'target', 'sameTarget', 'theirs', 'toController', 'toEnchanted', 'ownIs']))), null];
        }

        return $steps;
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
            // `creatures blocking it`: which ones they are; see CombatText::facing().
            if (preg_match('/^(self|host|target|\d+) foes (\w+) (\w+)$/', $count, $m)) {
                $id = match ($m[1]) {
                    'self' => $source->id,
                    'host' => $source->attachedTo,
                    'target' => explode(':', (string) $target)[1] ?? null,
                    default => $m[1],
                };

                return implode('+', $this->foes((int) $id, $m[2], $m[3])) ?: '0';
            }
            // `Create X tokens. … destroy all other creatures.`: what was just made, moved or chosen stays; see CompoundText::sparing().
            if ($count === 'stays') {
                return implode('+', array_unique([...$this->handledLast(), ...(str_starts_with((string) $target, 'o:') ? [explode(':', (string) $target)[1]] : [])])) ?: '0';
            }
            // `Put a stun counter on one of them.`: what the step before was done to.
            if (in_array($count, ['those', 'either'], true)) {
                return implode('+', $this->handledLast()) ?: '0';
            }
            // `that shares a color with it`, `… with a creature you control`; see AlikeText.
            if (preg_match('/^(self|host|target|prior|that|sacrificed) (types|kins|hues|lands)$/', $count, $m)) {
                $one = ['self' => "o:{$source->id}:".($incarnation ?? $source->incarnation), 'host' => $source->attachedTo === null ? null : "o:{$source->attachedTo}", 'target' => $target][$m[1]] ?? null;

                return $this->alikeTo($m[2], $one);
            }
            if (preg_match('/^(types|kins|hues|lands) (another )?(\w+) ([\w:]+) (.+)$/', $count, $m)) {
                $which = fn (string $word): ?string => $word === 'self' ? "o:{$source->id}:".($incarnation ?? $source->incarnation) : $target;
                $found = array_filter($m[3] === 'did' ? $this->doneOf($m[4], $m[5], $controller, $asked) : $this->among($m[3], $m[4], $m[5], $controller, $source, $which), fn (GameObject $o) => $m[2] === '' || $o !== $asked);

                return implode('+', array_unique(array_map(fn (GameObject $o) => $this->alikeTo($m[1], "o:{$o->id}"), array_values($found)))) ?: '0';
            }
            if (str_starts_with($count, 'names ')) {
                return $this->namesAmong(substr($count, 6), $source, $controller, $incarnation, $target, $asked);
            }

            return (string) $this->quantity((string) preg_replace('/\bx\b/', (string) $x, $count), $source, $controller, $incarnation, $target);
        });
    }

    /**
     * The names of some objects, as their numbers: `board you {creature}`,
     * `grave you {any}`, `exile with {any}`, `did found|foiled {any}`, or `chosen`.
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
        $names = array_map(fn (GameObject $o) => $o->faceDown || $o === $but ? [] : Selector::namesOf($o->name()), $where === 'did' ? $this->doneOf($who, $kind, $controller, $asked) : $this->among($where, $who, $kind, $controller, $source, $which));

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
        // `mana from CARDNAME was spent to cast that spell`; see GameObject::manaSpent().
        $count = str_replace('spent_from_this', "spent_from_#{$source->id}.", $count);
        // `for each opponent who lost life this turn`: a condition, whatever it says.
        if (str_starts_with($count, 'met ') && ! str_contains($count, ' + ')) {
            return (int) $this->conditionMet(substr($count, 4), $source, $controller);
        }
        // `twice X instead if X is 6 or more`: one of two amounts.
        if (preg_match('/^(.+) when (.+) else (.+)$/', $count, $m)) {
            return $of($m[$this->conditionMet($m[2], $source, $controller) ? 1 : 3]);
        }
        // `for each opponent who controls fewer creatures than you`; see EachWhoText.
        if (preg_match('/^seats (player|opponent) ([^+]+)$/', $count, $m)) {
            return count(array_filter(array_keys($this->players), fn (int $seat) => ! $this->players[$seat]->lost && ($m[1] === 'player' || $seat !== $controller) && $this->conditionMet($m[2], $source, $seat)));
        }
        if (preg_match('/^(\d+) - (.+)$/', $count, $m)) {
            return (int) $m[1] - $of($m[2]);
        }
        if (str_contains($count, ' + ')) {
            return array_sum(array_map($of, explode(' + ', $count)));
        }
        // `X minus one`, `the number of cards you've drawn this turn minus one`
        if (preg_match('/^(.+) - (\d+)$/', $count, $m)) {
            return $of($m[1]) - (int) $m[2];
        }
        // `your starting life total minus your life total`
        if (preg_match('/^(.+) less (.+)$/', $count, $m)) {
            return $of($m[1]) - $of($m[2]);
        }
        // `the difference between its power and toughness`
        if (preg_match('/^(.+) versus (.+)$/', $count, $m)) {
            return abs($of($m[1]) - $of($m[2]));
        }
        if (preg_match('/^(\d+) \* (.+)$/', $count, $m)) {
            return (int) $m[1] * $of($m[2]);
        }
        // `2ˣ`
        if (preg_match('/^2 \^ (.+)$/', $count, $m)) {
            return 2 ** min(20, max(0, $of($m[1])));
        }
        if (preg_match('/^(half|third)_(up|down) (.+)$/', $count, $m)) {
            $share = $of($m[3]) / ($m[1] === 'half' ? 2 : 3);

            return (int) ($m[2] === 'up' ? ceil($share) : floor($share));
        }
        // `for each five counters removed this way`
        if (preg_match('/^each_(\d+) (.+)$/', $count, $m)) {
            return intdiv($of($m[2]), (int) $m[1]);
        }
        if (ctype_digit($count)) {
            return (int) $count;
        }
        $which = fn (string $word): ?string => match ($word) {
            'self' => "o:{$source->id}:".($incarnation ?? $source->incarnation),
            'host' => $source->attachedTo === null ? null : "o:{$source->attachedTo}",
            'target' => $target,
            default => str_starts_with($word, 'o:') ? $word : $one,
        };
        [$word, $rest] = explode(' ', $count, 2) + [1 => ''];
        if (in_array($word, ['self', 'host', 'target', 'prior', 'that', 'sacrificed'], true)) {
            return $this->statistic($rest, $which($word));
        }
        // `if mana from a Treasure was spent to activate this ability`
        if ($word === 'paid') {
            return GameObject::manaSpent($this->spentOnThis, $rest);
        }
        if ($count === 'cursed_seat') {
            return $source->enchantedPlayer ?? -1;
        }
        if ($count === 'slung self') {
            return array_sum(array_column(array_filter($this->happened, fn (array $fact) => $fact[0] === "slung by {$source->id}"), 2));
        }
        if ($count === 'curses') {
            return count(array_filter($this->permanents(), fn (GameObject $o) => $source->enchantedPlayer !== null && $o->enchantedPlayer === $source->enchantedPlayer && in_array('Curse', $o->definition()->subtypes, true)));
        }
        // `the total power of those creatures`: as each was when it left, if it did.
        if ($word === 'crowd') {
            [$what, $said] = explode(' ', $rest, 2);
            $numbers = array_filter(explode('+', $said), ctype_digit(...));

            return match ($what) {
                'many' => count($numbers),
                'harm' => array_sum($numbers),
                default => array_sum(array_map(fn (string $id) => (int) $this->statistic($what, "o:{$id}".($this->objects[(int) $id]->lastKnownStatistics !== [] && $this->objects[(int) $id]->zone !== GameObject::BATTLEFIELD ? ':'.array_key_last($this->objects[(int) $id]->lastKnownStatistics) : '')), $numbers)),
            };
        }
        if ($word === 'devoured') {
            return $this->devouredBy($source, $rest);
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
            // With what it asks worked out: `each card with the chosen name revealed this way`.
            'did' => count($this->done($first, str_contains($second, '#') ? $this->countedOut($second, $source, $controller, null, $incarnation, $target) : $second, $controller)),
            // Of the players, whoever did the most of it.
            'did_most' => max(array_map(fn (int $seat) => count($this->done("{$first}:you", $second, $seat)), array_keys($this->players))),
            'way' => $this->muchDone($first, $second, $controller),
            'library' => array_sum(array_map(fn (int $seat) => count($this->players[$seat]->library), $this->seatsOf($first, $controller, $which))),
            'drawn' => array_sum(array_map(fn (int $seat) => $this->players[$seat]->drawnTurn === $this->turn ? $this->players[$seat]->drawn : 0, $this->seatsOf($first, $controller, $which))),
            'lost', 'hurt', 'burned' => array_sum(array_map(fn (array $fact) => $fact[0] === ['lost' => 'lost_life', 'hurt' => 'hurt_player', 'burned' => 'burned'][$word] && in_array($fact[1], $this->seatsOf($first, $controller, $which), true) ? $fact[2] : 0, $this->happened)),
            // Combat damage alone, and noncombat damage by sources of a color.
            'struck' => $of("hurt {$first}") - $of("burned {$first}"),
            'burnt' => array_sum(array_map(fn (array $fact) => str_starts_with($fact[0], 'dealt by ') && $fact[1] === $controller && str_starts_with($fact[3], '-') && str_contains($fact[3], $first) ? $fact[2] : 0, $this->happened)),
            // Those that attacked this combat, also the ones that are gone.
            'raiders' => count(array_filter(array_slice($this->happened, (array_key_last(array_filter($this->happened, fn (array $fact) => $fact[0] === 'combat')) ?? -1) + 1), fn (array $fact) => $fact[0] === 'attacked' && $fact[1] === $controller)),
            'countered' => array_sum(array_map(fn (GameObject $o) => $this->countersOn("o:{$o->id}", $first), $this->among('board', ...explode(' ', $second, 2), controller: $controller, source: $source, which: $which))),
            'alike' => $this->mostAlike($this->among('board', $first, $second, $controller, $source, $which)),
            'namesakes' => max([0, ...array_count_values(array_filter(array_map(fn (GameObject $o) => $o->definition()->name, $this->among('board', $first, $second, $controller, $source, $which)), fn (string $name) => $name !== ''))]),
            // As the spell that says so was cast; see Game::hadAsCast().
            'as_cast' => preg_match('/(?<= |^)count:'.crc32($count).'=(\d+)/', $source->castAs, $m) ? (int) $m[1] : 0,
            'board', 'grave', 'exile', 'held' => count($this->among($word, $first, $second, $controller, $source, $which)),
            'named' => count(array_filter(
                $second === 'grave' ? $this->among('grave', $first, '{any}', $controller, $source, $which) : $this->among('board', $first, $second, $controller, $source, $which),
                fn (GameObject $o) => $o->definition()->name === $source->printed()->name
            )),
            'most' => max([0, ...$this->statistics($first, $second, $controller, $source, $which)]),
            'slightest' => min($this->statistics($first, $second, $controller, $source, $which) ?: [0]),
            'total' => array_sum($this->statistics($first, $second, $controller, $source, $which)),
            'various' => count(array_unique($this->statistics($first, $second, $controller, $source, $which))),
            // How many of some keywords any of them has.
            'abilities' => count(array_filter(explode(',', $second), fn (string $keyword) => array_filter($this->among('board', 'all', $first, $controller, $source, $which), fn (GameObject $o) => $this->hasKeyword($o, str_replace('_', ' ', $keyword))) !== [])),
            // How many kinds of counters are on them.
            'tallies' => count(array_unique(array_merge([], ...array_map(fn (GameObject $o) => array_map(strval(...), array_keys(array_filter($o->counters))), array_values($this->among('board', 'all', $rest, $controller, $source, $which)))))),
            'cardtypes' => count(array_filter(
                ['Artifact', 'Battle', 'Creature', 'Enchantment', 'Instant', 'Kindred', 'Land', 'Planeswalker', 'Sorcery'],
                fn (string $type) => array_filter(in_array($first, ['exile', 'board'], true) ? $this->among($first, ...explode(' ', $second, 2), controller: $controller, source: $source, which: $which) : (match ($first) {
                    'did' => $this->done(...explode(' ', $second, 2), controller: $controller),
                    'both' => [...$this->among('board', 'you', '{permanent}', $controller, $source, $which), ...$this->among('grave', 'you', '{any}', $controller, $source, $which)],
                    // Of spells cast this turn, wherever those are now.
                    'cast' => array_map(fn (array $fact) => $this->objects[$fact[2]], array_filter($this->happened, fn (array $fact) => $fact[0] === 'cast' && $fact[1] === $controller)),
                    default => $this->among('grave', $first, '{any}', $controller, $source, $which),
                }), fn (GameObject $o) => $o->definition()->is($type)) !== []
            )),
            'doors' => (function () use ($first, $second, $controller, $source, $which): int {
                $names = array_merge([], ...array_map(
                    fn (GameObject $o) => array_map(fn (string $door) => $o->printed()->faces[$door]->name, $o->doors),
                    array_values($this->among(...explode(' ', $second, 3), controller: $controller, source: $source, which: $which))
                ));

                return count($first === 'named' ? array_unique($names) : $names);
            })(),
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
            // Of cards in a graveyard: `pips grave B`.
            'pips' => array_sum(array_map(fn (int $id) => self::symbolsOf($this->objects[$id], [$second]), $this->players[$controller]->graveyard)),
            // Domain: a land with more than one of the types counts for each.
            'ring' => $player->ringBearer === null ? 0 : $this->statistic($rest, $player->ringBearer),
            // The facts say how many each time; see Counters::countersWerePut().
            'given' => array_sum(array_map(fn (array $fact) => $fact[0] === "given {$first}" && $fact[1] === $controller ? $fact[2] : 0, $this->happened)),
            'tempted' => $player->ring,
            'used' => array_sum(array_map(fn (array $fact) => $fact[0] === 'used_energy' && $fact[1] === $controller ? $fact[2] : 0, $this->happened)),
            'domain' => count(array_intersect(
                ['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'],
                array_merge([], ...array_map(fn (GameObject $o) => $o->definition()->isLand() ? $o->definition()->subtypes : [], array_values($this->permanents($controller))))
            )),
            'full_graves' => count(array_filter($this->players, fn (GamePlayer $one) => count($one->graveyard) >= (int) $rest)),
            'party' => $this->partySize($controller),
            'life' => $player->life,
            'starting_life' => $this->startingLife,
            // `the highest life total among all players`
            'lives' => ($first === 'most' ? max(...) : min(...))(array_map(fn (int $seat) => $this->players[$seat]->life, $this->seatsOf($second, $controller, $which))),
            'pool' => $first === 'any' ? $player->manaPool->total() : $player->manaPool->amounts()[$first],
            'speed' => $player->speed,
            // `the number of times this ability has resolved this turn`; see PlayerEffects::effectCounted().
            'times' => count(array_filter($this->happened, fn (array $fact) => $fact[0] === "{$rest} ".($this->exiler[1] ?? $source->incarnation) && $fact[2] === $source->id)),
            'dungeons' => count(array_unique($player->dungeons)),
            // Creatures that dealt damage to them this turn, and how many more of something the opponent controls.
            'hitters' => count(array_unique(array_column(array_filter($this->happened, fn (array $fact) => $fact[0] === "hitter of {$controller}" && str_contains((string) $fact[3], 'c')), 2))),
            // How many more you have than an opponent does.
            'leading' => count($this->among('board', 'you', $rest, $controller, $source, $which)) - count($this->among('board', 'opp', $rest, $controller, $source, $which)),
            'ahead' => count($this->among('board', 'opp', $rest, $controller, $source, $which)) - count($this->among('board', 'you', $rest, $controller, $source, $which)),
            'mostly' => max(array_map(fn (string $who) => count($this->among('board', $who, $rest, $controller, $source, $which)), ['you', 'opp'])),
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
        if ($where === 'did') {
            return $this->done($who, $kind, $controller);
        }
        // Spells cast this turn, wherever those are now.
        if ($where === 'cast') {
            return array_map(fn (array $fact) => $this->objects[$fact[2]], array_filter($this->happened, fn (array $fact) => $fact[0] === 'cast' && ($who === 'any' || ($fact[1] === $controller) === ($who === 'you'))));
        }
        if ($where === 'exile') {
            // `cards that player owns in exile`
            $who = str_starts_with($who, 'its:') || $who === 'target' ? (string) ($this->seatsOf($who, $controller, $which)[0] ?? PHP_INT_MAX) : $who;

            return $this->exiledCards("{$who} {$kind}", $source, $controller, (int) explode(':', (string) $which('self'))[2]);
        }
        $selector = Selector::described($this->countedOut($kind, $source, $controller, target: $which('target'))) ?? 'none';
        $seats = $this->seatsOf($who, $controller, $which);
        if ($where === 'top') {
            $tops = array_filter(array_map(fn (int $seat) => $this->players[$seat]->library === [] ? null : $this->objects[$this->players[$seat]->library[array_key_last($this->players[$seat]->library)]], $seats));

            return array_filter($tops, fn (GameObject $o) => Selector::fits($selector, fn (string $term) => Selector::cardTerm($o->definition(), $term)));
        }
        if ($where === 'grave' || $where === 'held') {
            $cards = array_map(fn (int $id) => $this->objects[$id], array_merge([], ...array_map(fn (int $seat) => $where === 'held' ? $this->players[$seat]->hand : $this->players[$seat]->graveyard, $seats)));

            return array_filter($cards, fn (GameObject $o) => Selector::fits($selector, fn (string $term) => $term === 'other' ? $o->id !== $source->id : Selector::cardTerm($o->definition(), $term)));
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
        [$where, $who, $kind] = in_array($words[0], ['board', 'grave', 'exile', 'held', 'did'], true) ? $words : ['board', ...explode(' ', $among, 2)];
        if ($where === 'did') {
            // As it was when it left the battlefield, if it did.
            return array_map(fn (GameObject $o) => $this->statistic($statistic, in_array($who, ['left', 'sacrificed', 'back'], true) && $o->lastKnownStatistics !== [] ? "o:{$o->id}:".array_key_last($o->lastKnownStatistics) : "o:{$o->id}"), $this->done($who, $kind, $controller));
        }
        $objects = array_values($this->among($where, $who, $kind, $controller, $source, $which));

        return match ($statistic) {
            'name' => array_map(fn (GameObject $o) => $o->name(), $objects),
            'cost' => array_map(fn (GameObject $o) => (string) $o->definition()->cost, $objects),
            'colors' => array_merge([], ...array_map(fn (GameObject $o) => $o->definition()->colors, $objects)),
            'pair' => array_map(fn (GameObject $o) => self::inOrder($o->definition()->colors), array_values(array_filter($objects, fn (GameObject $o) => count($o->definition()->colors) === 2))),
            'subtypes' => array_merge([], ...array_map(fn (GameObject $o) => $this->isCreature($o) ? self::creatureTypesOf($o) : $o->definition()->subtypes, $objects)),
            'size' => array_merge([], ...array_map(fn (GameObject $o) => [$this->power($o), $this->toughness($o)], $objects)),
            default => array_map(fn (GameObject $o) => $this->statistic($statistic, "o:{$o->id}"), $objects),
        };
    }

    /** Two colors as one word, the same whichever of them is named first. */
    private static function inOrder(array $colors): string
    {
        sort($colors);

        return implode('', $colors);
    }

    /** @return string[] The creature types that are written on it. */
    private static function creatureTypesOf(GameObject $object): array
    {
        return array_values(array_unique(array_filter($object->definition()->subtypes, self::isCreatureType(...))));
    }

    /**
     * How many of some creatures have a type in common, at most: one with every type goes with any other.
     *
     * @param GameObject[] $creatures
     *
     * @return int
     */
    private function mostAlike(array $creatures): int
    {
        $every = array_filter($creatures, fn (GameObject $o) => $this->hasKeyword($o, 'changeling'));
        $types = array_merge([], ...array_map(self::creatureTypesOf(...), array_values(array_diff_key($creatures, $every))));

        return count($every) + max([0, ...array_count_values($types)]);
    }

    /**
     * What the spell or ability that resolves has discarded, milled, sacrificed, … itself so far, or to pay for it.
     *
     * @param string $deed See {@see Game::happens()}.
     * @param string $kind A selector in braces.
     *
     * @return GameObject[]
     */
    private function done(string $deed, string $kind, int $controller): array
    {
        [$deed, $whose] = explode(':', $deed) + [1 => 'any'];
        $done = [];
        foreach ($this->doneSoFar() as $fact) {
            if ($fact[0] === $deed && ($whose === 'any' || ($fact[1] === $controller) === ($whose === 'you')) && $this->isAFact($fact, $kind)) {
                $done[$fact[2]] = $this->objects[$fact[2]];
            }
        }

        return array_values($done);
    }

    /**
     * The same, or with `theirs` for the kind only what the player of the one compared to it controls.
     *
     * @param string          $deed
     * @param string          $kind
     * @param int             $controller
     * @param GameObject|null $asked
     *
     * @return GameObject[]
     */
    private function doneOf(string $deed, string $kind, int $controller, ?GameObject $asked): array
    {
        return $kind === 'theirs' ? array_values(array_filter($this->done($deed, '{any}', $controller), fn (GameObject $o) => $o->controller === ($asked?->controller ?? $controller))) : $this->done($deed, $kind, $controller);
    }

    /**
     * Whether any two cards have something in common.
     *
     * @param string       $what  `names`, or as {@see Selector::likeness()} has it.
     * @param GameObject[] $cards
     */
    private function hasPair(string $what, array $cards): bool
    {
        $are = array_map(fn (GameObject $card) => $what === 'names' ? $card->name() : Selector::likeness($card->printed(), $what), array_values($cards));
        foreach ($are as $i => $one) {
            foreach (array_slice($are, $i + 1) as $other) {
                if ($what === 'names' ? $one === $other : Selector::share($one, $other)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether the spell or ability that resolves has done something to an object: `creatures not chosen this way`. */
    private function wasNow(GameObject $object, string $what): bool
    {
        return array_filter($this->doneSoFar(), fn (array $fact) => $fact[0] === $what && $fact[2] === $object->id) !== [];
    }

    /** @return array[] What has happened since the spell or ability began to resolve, or to pay for it. */
    private function doneSoFar(): array
    {
        [$from, $to] = $this->happenedToPay === [] ? [0, 0] : $this->happenedToPay;

        return [...array_slice($this->happened, $from, $to - $from), ...array_slice($this->happened, $this->happenedFirst)];
    }

    /**
     * How much damage it has dealt, or life was lost, so far.
     *
     * @param string $what       `dealt`, `excess`, `hurt_player` or `lost_life`.
     * @param string $whose      `you`, `opp` or `any`: who was dealt it, or who lost it.
     * @param int    $controller
     *
     * @return int
     */
    private function muchDone(string $what, string $whose, int $controller): int
    {
        return array_sum(array_map(fn (array $fact) => $fact[0] === $what && ($whose === 'any' || ($fact[1] === $controller) === ($whose === 'you')) ? $fact[2] : 0, $this->doneSoFar()));
    }

    /**
     * Effects with what was done said as a number, for an ability that resolves later.
     *
     * @param array[]    $effects
     * @param GameObject $source
     * @param int        $controller
     *
     * @return array[]
     */
    private function sayingWhatWasDone(array $effects, GameObject $source, int $controller): array
    {
        $say = fn (string $count): string => (string) preg_replace_callback('/(?:\b(?:most|total) \w+ )?\bdid [\w:]+ \{[^{}]*\}|\bway [^ ]+ \w+/', fn (array $m) => (string) $this->quantity($m[0], $source, $controller), $count);
        array_walk_recursive($effects, function (&$value) use ($say): void {
            if (is_string($value) && preg_match('/\b(?:did|way)[ ,]/', $value)) {
                $value = Selector::count($say($value), fn (string $count) => preg_match('/\b(?:did|way) /', $count) ? $say($count) : null);
            }
        });

        return $effects;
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
            // How much greater its power is than its base power.
            'growth' => $here ? max(0, $this->power($object) - $this->basePower($object)) : 0,
            'toughness' => $known['toughness'] ?? ($here ? $this->toughness($object) : (int) $object->definition()->toughness),
            'mv' => match (true) {
                $here => $object->battlefieldManaValue(),
                $object->zone === GameObject::STACK => $object->definition()->cost->manaValue($this->xOnStack($object)),
                default => $object->definition()->cost->manaValue(),
            },
            'colors' => count($object->definition()->colors),
            // How many modes were chosen for a spell.
            'modes' => count(array_merge([], ...array_map(fn (array $item) => $item['modes'] ?? [], array_filter($this->stack, fn (array $item) => $item['object'] === $object->id && ($item['kind'] ?? '') !== 'ability')))),
            // A changeling has every creature type there is, about three hundred (rule 702.73a).
            'kinds' => in_array('changeling', $object->definition()->keywords, true) ? 300 : count(self::creatureTypesOf($object)),
            'bushido' => array_sum(array_map(fn (string $word) => preg_match('/^bushido (\d+)$/', $word, $m) ? (int) $m[1] : 0, $object->definition()->keywords)),
            'attacks' => count(array_filter($this->happened, fn (array $fact) => $fact[0] === 'attacked' && $fact[2] === $object->id)),
            'pips_W', 'pips_U', 'pips_B', 'pips_R', 'pips_G' => self::symbolsOf($object, [substr($statistic, 5)]),
            'toxic' => $here ? $this->keywordAmount($object, 'toxic') : 0,
            // `it has dealt 10 or more damage to that player this turn`: there is one that it attacks.
            'hits_out' => array_sum(array_map(fn (array $fact) => $fact[0] === "hits by {$object->id}" && $fact[1] !== $object->controller ? $fact[2] : 0, $this->happened)),
            // For `with the same name as that creature`; see Selector::nameNumber().
            'named' => Selector::nameNumber($object->faceDown ? '' : $object->name()),
            'id' => $object->id,
            // What was chosen as it entered.
            'picked' => $this->pickedNow($object->lastKnownDamage[(int) $incarnation]['object']['picked'] ?? $object->picked),
            'kicked' => $object->kicks,
            // `4 or more damage was dealt to it this turn`
            'dealt_out' => array_sum(array_map(fn (array $fact) => $fact[0] === "dealt by {$object->id}" ? $fact[2] : 0, $this->happened)),
            'harmed' => array_sum(array_map(fn (array $fact) => $fact[0] === "harm {$object->id}" ? $fact[2] : 0, $this->happened)),
            'seat' => $object->lastKnownDamage[(int) $incarnation]['object']['controller'] ?? $object->controller,
            default => str_starts_with($statistic, 'spent') ? GameObject::manaSpent($object->spent, $statistic) : 0,
        };
    }

    /**
     * What an object may share with others, as {@see Selector::likeness()} says it.
     *
     * @param string      $what
     * @param string|null $one  `o:ID` or `o:ID:INCARNATION`; `s:ID` for a spell.
     *
     * @return string
     */
    private function alikeTo(string $what, ?string $one): string
    {
        [$kind, $id] = explode(':', $this->objectOf((string) $one)) + [1 => '-1'];

        return $kind === 'o' && isset($this->objects[(int) $id]) ? Selector::likeness($this->objects[(int) $id]->definition(), $what) : '0';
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
            $known = fn (string $text): string => Selector::count($text, fn (string $count) => preg_match("/\\b{$word} \\w/", $count) ? (string) preg_replace_callback("/\\b{$word} (\\w+)/", fn (array $m) => match (true) {
                $m[1] === 'foes' => explode(':', $one)[1].' foes',
                in_array($m[1], AlikeText::SHARED, true) => $this->alikeTo($m[1], $one),
                default => (string) $this->statistic($m[1], $one),
            }, $count) : null);
            $effect = array_map(fn ($value) => is_string($value) ? $known($value) : $value, $effect);
            // `if that player has more life than you`: that player, or who controls that one.
            if (str_contains($effect['ifCondition'] ?? '', "{$word} seat ")) {
                [$kind, $id] = explode(':', $one);
                $effect['ifCondition'] = str_replace("{$word} seat ", 'seat '.($kind === 'p' ? $id : $this->objects[(int) $id]->controller).' ', $effect['ifCondition']);
            }
            // `if its power is 3 or greater`: which one that is; but `did sacrificed {…}` counts what was done.
            foreach (['ifCondition', 'insteadIf'] as $if) {
                if (is_string($effect[$if] ?? null)) {
                    $effect[$if] = (string) preg_replace("/(?<!did )\\b{$word} \{/", "{$one} {", $effect[$if]);
                    // `if five or more mana was spent to cast that spell`: as it was cast, wherever it is by then.
                    if (preg_match('/^(?:NOT |ELSE )?counts /', $effect[$if])) {
                        $effect[$if] = (string) preg_replace_callback("/(?<!did )\\b{$word} (mv|spent[\\w#.]*)/", fn (array $m) => (string) $this->statistic($m[1], $one), $effect[$if]);
                    }
                }
            }
            foreach (['xIs', 'yIs', 'times'] as $count) {
                if (is_string($effect[$count] ?? null) && preg_match("/\\b{$word} /", $effect[$count].' ')) {
                    // A mana value stays what it was, and a spell is gone once it resolves.
                    $effect[$count] = (string) preg_replace_callback("/\\b{$word} (mv|colors|kicked|spent[\\w#.]*)/", fn (array $m) => (string) $this->statistic($m[1], $one), $effect[$count]);
                    $effect['one'] = $one;
                }
            }
            $effects[$key] = $this->telling($effect, $word, $one);
        }

        return $effects;
    }
}
