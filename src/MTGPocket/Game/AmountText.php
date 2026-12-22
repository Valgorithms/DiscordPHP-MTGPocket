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
 * The amounts of {@see TextParser}: what `where X is …`, `equal to …` and
 * `for each …` count, in every wording that can hold one.
 *
 * {@see quantity()} reads the words into a count that
 * {@see Quantities::quantity()} works out:
 *
 *  - a number, and sums: `2 + Q`, `7 - Q`, `2 * Q`, `half_up Q`, `half_down Q`;
 *  - `board WHO {sel}`, `grave WHO {sel}`, `hand WHO`, `named WHO grave`, `named WHO {sel}`: how many there are;
 *  - `most STAT WHO {sel}`, `various STAT WHO {sel}`: the greatest, and how many different ones;
 *  - `WHICH STAT`: that of one object;
 *  - `happened …`, `gained`, `life`, `devotion WU`, `domain`, `party`, `counters WHICH oil` and the like.
 *
 * WHO is `you`, `opp`, `all` or a WHICH, for its controller or that player.
 * WHICH is `self`, `host` (what it is attached to), `target`, `prior` (the
 * target before), `that` (what a trigger is about) or `sacrificed` (as a cost).
 * STAT is `power`, `toughness`, `mv`, `colors`, `spent` (mana) or `name`.
 *
 * A sentence with an amount is read with a number in its place, so whatever
 * reads `Draw two cards` reads `Draw X cards, where X is …` too.
 *
 * @since 0.8.0
 */
trait AmountText
{
    /** The number read in place of X: one that no card has. */
    private const int STAND_IN = 97;

    private const array STATS = ['power' => 'power', 'toughness' => 'toughness', 'mana value' => 'mv'];

    /** Amounts with no parts. */
    private const array QUANTITIES = [
        'your life total' => 'life',
        'your speed' => 'speed',
        'the amount of life you gained this turn' => 'gained',
        "the amount of life you've gained this turn" => 'gained',
        'the amount of mana spent to cast CARDNAME' => 'self spent',
        'the amount of mana spent to cast that spell' => 'its:spell spent',
        // What a trigger is about; see aboutEvent().
        'the amount of damage dealt' => 'that_many',
        'THAT MANY' => 'that_many',
        // Of numbers, chosen as it enters or by the sentence before; see ChoiceText.
        'the chosen number' => 'chosen_number',
    ];

    /** What `the number of …` and `for each …` count, with no parts. The words are in either number. */
    private const array COUNTS = [
        'basic land types? among lands you control' => 'domain',
        'creatures? in your party' => 'party',
        'colors? of mana spent to cast (?:CARDNAME|it)' => 'self spent_colors',
        'mana spent to cast (?:CARDNAME|it)' => 'self spent',
        'colors? of mana spent to cast that spell' => 'its:spell spent_colors',
        'opponents?(?: you have)?' => 'opponents',
        'times? (?:CARDNAME|it) was kicked' => 'kicked',
        'times? CARDNAME has mutated' => 'mutated',
        'of its colors' => 'its: colors',
        'attacking creatures?' => 'attacking',
    ];

    /**
     * An amount in words, as a count.
     *
     * @param string $text
     *
     * @return string|null
     */
    public static function quantity(string $text): ?string
    {
        $text = (string) preg_replace('/\bone plus\b/', '1 plus', $text);
        if (isset(self::QUANTITIES[$text])) {
            return self::QUANTITIES[$text];
        }
        if (preg_match('/^half (.+?),? rounded (up|down)$/', $text, $m)) {
            return ($of = self::quantity($m[1])) === null || str_contains($of, ' + ') ? null : "half_{$m[2]} {$of}";
        }
        if (preg_match('/^(twice|three times) (.+)$/', $text, $m)) {
            return ($of = self::quantity($m[2])) === null || str_contains($of, ' + ') ? null : ($m[1] === 'twice' ? 2 : 3)." * {$of}";
        }
        if (preg_match('/^(\w+) (plus|minus) (.+)$/', $text, $m) && is_int($n = self::amount($m[1]))) {
            return ($of = self::quantity($m[3])) === null || str_contains($of, ' + ') ? null : $n.($m[2] === 'plus' ? ' + ' : ' - ').$of;
        }
        if (str_contains($text, ' plus ')) {
            [$one, $other] = explode(' plus ', $text, 2);

            return ($one = self::quantity($one)) === null || ($other = ctype_digit($other) ? $other : self::quantity($other)) === null ? null : "{$one} + {$other}";
        }
        if (preg_match('/^your devotion to (white|blue|black|red|green)(?: and (white|blue|black|red|green))?$/', $text, $m)) {
            return 'devotion '.implode('', array_map(self::colorLetter(...), array_slice($m, 1)));
        }
        if (preg_match('/^the (?:total )?number of (.+)$/', $text, $m)) {
            return self::numberOf($m[1]);
        }
        if (preg_match('/^the (?:greatest|highest) (power|toughness|mana value) among (.+)$/', $text, $m)) {
            return ($among = self::countOf($m[2])) === null || ! preg_match('/^(?:board|exile) /', $among) ? null : 'most '.self::STATS[$m[1]].' '.(string) preg_replace('/^board /', '', $among);
        }
        if (preg_match('/^the total (power|toughness|mana value) of (.+)$/', $text, $m)) {
            return ($among = self::countOf($m[2])) === null || ! preg_match('/^(?:board|exile) /', $among) ? null : 'total '.self::STATS[$m[1]].' '.(string) preg_replace('/^board /', '', $among);
        }
        // The one card in exile that is meant; see ExileText.
        if (preg_match("/^the exiled (?:card|creature|permanent)'s (power|toughness|mana value)$/", $text, $m) || preg_match('/^the (power|toughness|mana value) of the exiled (?:card|creature|permanent)$/', $text, $m)) {
            return 'total '.self::STATS[$m[1]].' exile one {any}';
        }
        if (preg_match('/^the (power|toughness|mana value) of (the sacrificed \w+|CARDNAME)$/', $text, $m)) {
            $text = "{$m[2]}'s {$m[1]}";
        }
        if (preg_match("/^(CARDNAME's|its|THAT's|that (\w+)'s|the sacrificed \w+'s|(?:equipped|enchanted) creature's) (power|toughness|mana value)$/", $text, $m)) {
            return match (true) {
                $m[1] === "CARDNAME's" => 'self',
                $m[1] === "THAT's" => 'that',
                $m[1] === 'its', $m[2] !== '' => "its:{$m[2]}",
                str_starts_with($m[1], 'the sacrificed') => 'sacrificed',
                default => 'host',
            }.' '.self::STATS[$m[3]];
        }

        return null;
    }

    /** What follows `the number of` or `for each`. */
    private static function numberOf(string $text): ?string
    {
        foreach (self::COUNTS as $words => $count) {
            if (preg_match("/^{$words}$/", $text)) {
                return $count;
            }
        }
        // `for each Artificer you control and each Artificer card in your graveyard`
        if (str_contains($text, ' and each ')) {
            [$one, $other] = explode(' and each ', $text, 2);

            return ($one = self::numberOf($one)) === null || ($other = self::numberOf($other)) === null ? null : "{$one} + {$other}";
        }
        if (preg_match('/^(?:([+-]\d\/[+-]\d|[a-z]+) )?counters? on (CARDNAME|it)$/', $text, $m)) {
            return 'counters '.($m[2] === 'it' ? 'its:' : 'self').' '.($m[1] === '' ? 'any' : $m[1]);
        }
        // Two players: there is one opponent.
        if (preg_match('/^poison counters? (your opponents have|an opponent has|they have|that player has)$/', $text, $m)) {
            return 'poison '.(str_contains($m[1], 'opponent') ? 'opp' : 'its:player');
        }
        if (preg_match('/^(Auras?|Equipment|Auras? and Equipment) attached to (CARDNAME|it)$/', $text, $m)) {
            return 'attached '.($m[2] === 'it' ? 'its:' : 'self').' '.str_replace([' and ', 'Auras'], ['|', 'Aura'], $m[1]);
        }
        if (preg_match('/^(white|blue|black|red|green) mana symbols? in the mana costs? of permanents you control$/', $text, $m)) {
            return 'devotion '.self::colorLetter($m[1]);
        }
        if (preg_match('/^card types? among cards in (your graveyard|all graveyards)$/', $text, $m)) {
            return 'cardtypes '.($m[1] === 'your graveyard' ? 'you' : 'all');
        }
        if (preg_match('/^card types? among (cards? exiled .+)$/', $text, $m)) {
            return ($among = self::exiledCards($m[1])) === null ? null : "cardtypes {$among}";
        }
        if (preg_match('/^(?:different (power|toughness|mana value)s?|(colors?)) among (.+)$/', $text, $m) || preg_match('/^(?:differently named)()() (.+)$/', $text, $m)) {
            return ($among = self::countOf($m[3])) === null || ! preg_match('/^(?:board|grave|exile) /', $among) ? null
                : 'various '.(self::STATS[$m[1]] ?? ($m[2] !== '' ? 'colors' : 'name'))." {$among}";
        }
        if (preg_match('/^cards? in (your|their|that player\'s) hand$/', $text, $m)) {
            return 'hand '.($m[1] === 'your' ? 'you' : 'its:player');
        }

        return self::countOf($text) ?? self::countOfHappened($text);
    }

    /** `creatures you control`, `artifacts your opponents control`, `Goblins on the battlefield`, `land cards in all graveyards`. */
    private static function countOf(string $text): ?string
    {
        if (str_contains($text, 'exile')) {
            // `instant and sorcery cards you own in exile and in your graveyard`
            if (preg_match('/^(.+?) you own in exile and in your graveyard$/', $text, $m)) {
                return ($exiled = self::exiledCards("{$m[1]} you own in exile")) === null || ($buried = self::countOf("{$m[1]} in your graveyard")) === null ? null : "{$exiled} + {$buried}";
            }

            return self::exiledCards($text);
        }
        if (preg_match('/^(.+) on the battlefield named CARDNAME$/', $text, $m)) {
            return ($all = self::countOf("{$m[1]} on the battlefield")) === null ? null : (string) preg_replace('/^board/', 'named', $all);
        }
        if (preg_match('/^cards? named CARDNAME in (your graveyard|all graveyards|each graveyard)$/', $text, $m)) {
            return 'named '.($m[1] === 'your graveyard' ? 'you' : 'all').' grave';
        }
        if (preg_match("/^(?:(.+) )?cards? in (your|its controller's|their|that player's|all|each) graveyards?$/", $text, $m)) {
            $what = $m[1] === '' ? 'any' : self::whatFits(str_replace('and/or', 'or', $m[1]), false);

            return $what === null ? null : 'grave '.(['your' => 'you', 'all' => 'all', 'each' => 'all', "its controller's" => 'its:'][$m[2]] ?? 'its:player')." {{$what}}";
        }
        $named = (bool) preg_match('/^(.+?) you control named CARDNAME$/', $text, $m);
        $text = $named ? "{$m[1]} you control" : $text;
        // `attacking creatures you control`, `creatures you control with flying`: the controller stands before or after what else is said.
        $other = str_starts_with($text, 'other ');
        $text = $other ? substr($text, 6) : $text;
        $read = preg_match('/^permanents? (.+)$/', $text, $m) && ! preg_match('/^(?:with|of the chosen) /', $m[1]) ? ['selector' => 'permanent', 'noun' => '', 'rest' => " {$m[1]}"] : ObjectText::read($text, str_contains($text, ' of the chosen '));
        if ($read === null || $read['noun'] !== '') {
            return null;
        }
        $who = [
            ' you control' => 'you', ' your opponents control' => 'opp', ' an opponent controls' => 'opp', ' on the battlefield' => 'all',
            ' they control' => 'its:player', ' that player controls' => 'its:player',
        ][$read['rest']] ?? null;

        return $who === null ? null : ($named ? 'named' : 'board')." {$who} {".($other ? 'other&' : '')."{$read['selector']}}";
    }

    /** What happened this turn; see Game::timesHappened(). */
    private static function countOfHappened(string $text): ?string
    {
        if (! str_ends_with($text, ' this turn')) {
            return null;
        }
        $other = str_starts_with($text, 'other ') ? 'other' : '-';
        $text = (string) preg_replace('/^other /', '', substr($text, 0, -10));
        // `for each other instant and sorcery spell you've cast before it this turn`; see Game::trigger().
        [$text, $other] = str_ends_with($text, ' cast before it') ? [substr($text, 0, -10), 'before:that'] : [$text, $other];
        [$who, $did] = match (true) {
            (bool) preg_match('/^(?<what>.+) that entered(?: the battlefield)? under your control$/', $text, $m) => ['you', 'entered'],
            (bool) preg_match('/^(?<what>.+) that died under your control$/', $text, $m) => ['you', 'buried'],
            (bool) preg_match('/^(?<what>.+) that died$/', $text, $m) => ['any', 'buried'],
            (bool) preg_match("/^(?<what>.+) you(?:'ve)? sacrificed$/", $text, $m) => ['you', 'sacrificed'],
            (bool) preg_match('/^(?<what>.+) sacrificed$/', $text, $m) => ['any', 'sacrificed'],
            (bool) preg_match('/^(?<what>.+) you attacked with$/', $text, $m) => ['you', 'attacked'],
            (bool) preg_match('/^(?<what>.+) that attacked$/', $text, $m) => ['any', 'attacked'],
            (bool) preg_match("/^(?:(?<what>.+) )?cards? you(?:'ve)? discarded$/", $text, $m) => ['you', 'discarded'],
            (bool) preg_match("/^(?:(?<what>.+) )?spells? you(?:'ve)? cast$/", $text, $m) => ['you', 'cast'],
            (bool) preg_match('/^(?:(?<what>.+) )?spells? cast$/', $text, $m) => ['any', 'cast'],
            default => [null, null],
        };
        if ($who === null || ($what = ($m['what'] ?? '') === '' ? 'any' : self::whatFits($m['what'], ! in_array($did, ['discarded', 'cast'], true))) === null || preg_match(self::LIVE, $what)) {
            return null;
        }

        return "happened {$who} {$did} {$other} {{$what}}";
    }

    private static function colorLetter(string $color): string
    {
        return ['white' => 'W', 'blue' => 'U', 'black' => 'B', 'red' => 'R', 'green' => 'G'][$color];
    }

    /**
     * Whether a count may feed a bonus that lasts: one that asks for a power
     * or a keyword would have to wait for itself.
     *
     * @param string $count
     *
     * @return bool
     */
    private static function isSteady(string $count): bool
    {
        return ! preg_match('/\b(?:power|toughness)\b|'.substr(self::FED_BACK, 1, -1).'/', str_replace('{', '&', $count)) && ! preg_match('/\b(?:that|target|prior|sacrificed|that_many)\b/', $count);
    }

    /**
     * The longest amount a text starts with, up to `, then …`, ` to …` or ` and …`.
     *
     * @param string                    $text
     * @param \Closure(string): ?string $read
     *
     * @return array{0: string, 1: string}|null The count, and what is left.
     */
    private static function amountUpTo(string $text, \Closure $read): ?array
    {
        if (($count = $read($text)) !== null) {
            return [$count, ''];
        }
        preg_match_all('/, then | to | and /', $text, $found, PREG_OFFSET_CAPTURE);
        foreach (array_reverse($found[0]) as [, $at]) {
            if (($count = $read(substr($text, 0, $at))) !== null) {
                return [$count, substr($text, $at)];
            }
        }

        return null;
    }

    /**
     * A sentence whose amount is counted as it resolves: `Draw X cards, where
     * X is …`, `You gain life equal to …`, `Create a … token for each …`.
     * What it does then holds `xIs`, the count to put for each X, or `times`,
     * how often to do it. See Game::settled().
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function countedEffects(string $sentence): ?array
    {
        $subject = function (string $count) use ($sentence): string {
            if (preg_match('/^(?:CARDNAME|[Ii]t) /', $sentence)) {
                $count = str_replace('its: ', 'self ', $count);
            }

            // `… deals damage equal to that card's power to target creature`: named before the target, so not the target.
            return preg_match("/ that \w+'s .*\btarget /", $sentence) ? str_replace('its:', 'earlier:', $count) : $count;
        };
        // `Counter target spell unless its controller pays {1} for each card in your hand.`
        $sentence = (string) preg_replace('/pays? \K\{1\} for each (.+)$/', '{X}, where X is the number of $1', $sentence);
        if (preg_match('/^(.+?),? where X is (.+)$/', $sentence, $m)) {
            return ($found = self::amountUpTo($m[2], self::quantity(...))) === null ? null : self::withStandIn($m[1].$found[1], $subject($found[0]));
        }
        if (preg_match('/^(.+?) equal to (.+)$/', $sentence, $m) && ($found = self::amountUpTo($m[2], self::quantity(...))) !== null) {
            $does = match (true) {
                (bool) preg_match('/^(.+ deals?) damage( to .+)?$/', $m[1], $does) => "{$does[1]} X damage".($does[2] ?? ''),
                (bool) preg_match('/^(.*\b(?:gains?|loses?)) life$/i', $m[1], $does) => "{$does[1]} X life",
                (bool) preg_match('/^(.*\b(?:draws?|mills?|discards?)) cards$/i', $m[1], $does) => "{$does[1]} X cards",
                (bool) preg_match('/^(.+) a number of (.+)$/', $m[1], $does) => "{$does[1]} X {$does[2]}",
                default => null,
            };

            return $does === null ? null : self::withStandIn($does.$found[1], $subject($found[0]));
        }
        if (preg_match('/^(.+?) for each (.+)$/', $sentence, $m) && ($found = self::amountUpTo($m[2], self::numberOf(...))) !== null && ($found[1] === '' || str_starts_with($found[1], ', then '))) {
            $effects = self::sentenceEffects($m[1]);
            $then = $found[1] === '' ? [] : self::sentenceEffects(substr($found[1], 7));
            // `Draw a card and gain 1 life for each …` would not say how much is counted.
            if ($effects === null || $then === null || count($effects) !== 1 || array_intersect_key($effects[0], ['xIs' => true, 'times' => true, 'per' => true]) !== []
                || ! (is_int($effects[0]['amount'] ?? null) || in_array($effects[0]['type'], ['token', 'copy_spell'], true) && ! isset($effects[0]['amount']) || self::isPlainPump($effects[0]))) {
                return null;
            }

            return [$effects[0] + ['times' => $subject($found[0])], ...$then];
        }

        return null;
    }

    private static function isPlainPump(array $effect): bool
    {
        return $effect['type'] === 'pump' && ! isset($effect['xPump']) && is_int($effect['power'] ?? null) && is_int($effect['toughness'] ?? null) && ($effect['power'] !== 0 || $effect['toughness'] !== 0);
    }

    /**
     * Reads a sentence with a number for its X, then puts the X back.
     *
     * @param string $sentence
     * @param string $count    What X is.
     *
     * @return array[]|null
     */
    private static function withStandIn(string $sentence, string $count): ?array
    {
        $read = (string) preg_replace(['/\ban X\//', '/(?<![A-Za-z])X(?![A-Za-z])/'], ['a X/', (string) self::STAND_IN], $sentence, -1, $wanted);
        if ($wanted === 0 || ($effects = self::sentenceEffects($read)) === null) {
            return null;
        }
        $found = 0;
        foreach ($effects as &$effect) {
            $here = 0;
            $effect = self::putBackX($effect, $here);
            // What it targets is chosen before the count is known.
            if ($effect === null || str_contains((string) ($effect['target'] ?? ''), '$X')) {
                return null;
            }
            if ($here > 0) {
                $effect['xIs'] = $count;
                $found += $here;
            }
        }
        unset($effect);

        // An X that is not found again was read as something else.
        return $found < preg_match_all('/(?<![A-Za-z])X(?![A-Za-z])/', $sentence) || preg_match('/(?<!\d)'.self::STAND_IN.'(?!\d)/', (string) json_encode($effects)) ? null : $effects;
    }

    /**
     * `#X` and `-#X` for a number, `$X` in a text; see Game::settled().
     *
     * @param array $effect
     * @param int   $found  Counts them.
     *
     * @return array|null Null when it already holds a count.
     */
    private static function putBackX(array $effect, int &$found): ?array
    {
        if (isset($effect['xIs']) || isset($effect['times']) || isset($effect['per'])) {
            return null;
        }
        array_walk_recursive($effect, function (&$value) use (&$found): void {
            if ($value === self::STAND_IN || $value === -self::STAND_IN) {
                $value = $value < 0 ? '-#X' : '#X';
                $found++;
            } elseif (is_string($value)) {
                $value = (string) preg_replace('/(?<![A-Za-z0-9-])'.self::STAND_IN.'(?![A-Za-z0-9-])|(?<=_)'.self::STAND_IN.'\b/', '\$X', $value, -1, $n);
                $found += $n;
            }
        });

        return $effect;
    }

    /**
     * Says whose power `its` and `that creature's` ask for, once all of a
     * text is read: the target's, the one's before, or the card's own.
     *
     * @param array[] $effects
     *
     * @return array[]|null Null when it cannot tell.
     */
    private static function pointed(array $effects): ?array
    {
        $before = null;
        $finds = false;
        foreach ($effects as &$effect) {
            $own = $effect['target'] ?? null;
            foreach (['xIs', 'times'] as $key) {
                if (! isset($effect[$key]) || ! preg_match('/\b(?:its|(earlier)):(\w*)/', $effect[$key], $m)) {
                    continue;
                }
                $own = $m[1] === '' ? $own : null;
                $fits = fn (?string $target) => $target !== null && match ($m[2]) {
                    '' => ! self::isAboutPlayer($target),
                    'player' => ! str_contains($target, 'card') && ltrim($target, '?') !== 'any',
                    'card' => str_contains($target, 'card'),
                    'spell' => str_contains($target, 'spell'),
                    default => ! self::isAboutPlayer($target) && ! str_contains($target, 'spell'),
                };
                $which = match (true) {
                    // Both could be meant.
                    $fits($own) && $fits($before) => null,
                    $fits($own) => 'target',
                    $fits($before) => 'prior',
                    $m[2] === 'player' && ($effect['each'] ?? null) === 'opponent' => 'opp',
                    // `Search … for a card and exile it. You gain life equal to its mana value.`: that card's.
                    $m[2] === '' => $finds ? null : 'self',
                    default => null,
                };
                if ($which === null) {
                    return null;
                }
                $effect[$key] = str_replace($m[0], $which, $effect[$key]);
            }
            $finds = $finds || in_array($effect['type'], ['find', 'top'], true);
            $before = $effect['target'] ?? $before;
        }

        return $effects;
    }

    private static function isAboutPlayer(string $target): bool
    {
        return in_array(ltrim($target, '?'), ['any', 'player', 'opponent', 'player_or_planeswalker'], true);
    }

    /**
     * Whether effects, or those they lead to, count something of a sacrificed
     * permanent (or another one an ability must supply).
     *
     * @param array[] $effects
     * @param string  $which
     *
     * @return bool
     */
    private static function asksFor(array $effects, string $which): bool
    {
        return (bool) preg_match('/"(?:xIs|times)":"(?:[^"]* )?'.$which.' (?:power|toughness|mv)|_#(?:[^"]*,)?'.$which.',(?:power|toughness|mv)/', (string) json_encode($effects));
    }

    /**
     * A trigger's text with what it is about named: `that creature's power`,
     * `that many`.
     *
     * @param string $event
     * @param string $text
     *
     * @return string
     */
    private static function aboutEvent(string $event, string $text): string
    {
        $text = self::aboutStack($event, $text);
        if (preg_match(self::ABOUT_ONE, $event) && ! preg_match('/\btarget (?!player\b|opponent\b)/', $text)) {
            $text = (string) preg_replace("/\\bthat (?:creature|permanent|artifact|enchantment|land|card|token)'s (power|toughness|mana value)\\b/", "THAT's \$1", $text);
            // `… put X +1/+1 counters on it, where X is its power.`: with nothing else named, "it" is the other one.
            if (! str_contains($text, 'CARDNAME')) {
                $text = (string) preg_replace('/(?<=where X is |equal to )its (power|toughness|mana value)\b/', "THAT's \$1", $text);
            }
        }
        if (preg_match(self::ABOUT_SPELL, $event) && ! str_contains($text, 'target spell')) {
            $text = str_replace("that spell's mana value", "THAT's mana value", $text);
        }
        // `add that much {R}. Until end of turn, you don't lose this mana …`: the amount is in the first of them.
        [$text, $after] = preg_match('/^(.+\.)( Until end of turn, you don\'t lose this mana as steps and phases end\.)$/', $text, $m) ? [$m[1], $m[2]] : [$text, ''];
        if (in_array($event, self::ABOUT_AMOUNT, true) && preg_match_all('/\bthat (?:many|much)\b/', $text) === 1 && substr_count(rtrim($text, '.'), '.') === 0 && ! str_contains($text, 'where X')) {
            $text = preg_replace('/\bthat (?:many|much)\b/', 'X', rtrim($text, '.')).', where X is THAT MANY'.($after === '' ? '' : '.');
        }

        return $text.$after;
    }

    /** Events whose context is another object; see Game::trigger(). */
    private const string ABOUT_ONE = '/^(?:one:(?!cast|activated)\w+|creature_(?:enters_other|attacks|attacks_other|attacks_alone|blocks|becomes_blocked|combat_damage|combat_damage_other|dies_other|dies_any|becomes_tapped)|any_creature_attacks|attached_\w+|permanent_(?:becomes_untapped|enters_yours|enters_any|enters_opponent|turned_face_up|leaves_yours|to_graveyard_yours|to_graveyard_any)|any_creature_enters|opponent_creature_enters|opponent_creature_attacks|subtype_enters|attached_\w+|enchanted_dies|damaged_dies|counters?_put|(?:you|opponent|player)_sacrifices?|artifact_to_graveyard(?:_any)?)$/';

    /** Events that are the casting of a spell. */
    private const string ABOUT_SPELL = '/^(?:one:cast|cast_(?!self|targets)\w+|first_spell|second_spell|you_cast_kind|opponent_cast_kind|any_cast|any_cast_kind|heroic_any|cast_targets_opponent_creature)$/';

    /** Events that are about a number; see Game::$eventAmount. */
    private const array ABOUT_AMOUNT = ['did:gained', 'did:lost', 'did:hurt', 'one:hurt', 'one:hit', 'gain_life', 'first_gain_life', 'opponent_gains_life', 'you_lose_life', 'you_lose_life_your_turn', 'opponent_loses_life', 'opponent_loses_life_your_turn', 'you_discard_batch', 'you_create_tokens', 'counters_put', 'opponent_source_damages_you',
        'dealt_damage', 'deals_damage', 'opponent_dealt_damage', 'opponent_dealt_noncombat_damage', 'your_source_noncombat_damages_opponent', 'you_dealt_damage', 'combat_damage', 'attached_combat_damage', 'creature_combat_damage', 'creature_combat_damage_other'];

    /**
     * A permanent's lasting bonus or entering counters that count something,
     * for the lines nothing else reads: `CARDNAME gets +1/+1 for each …`,
     * `CARDNAME's power is equal to …`, `CARDNAME enters with …`.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function counting(string $line, array &$result): bool
    {
        $line = (string) preg_replace(['/^(?:'.self::ABILITY_WORDS.') — /u', '/\.$/'], '', $line);
        $itself = fn (?string $count) => $count === null || preg_match('/\bits:\w/', $count) ? null : str_replace('its:', 'self', $count);
        if (str_contains($line, '. ')) {
            return false;
        }
        if (preg_match('/^CARDNAME enters with (.+)$/', $line, $m)) {
            [$n, $kind, $count] = match (true) {
                (bool) preg_match('/^(\w+)(?: additional)? (\+1\/\+1|-1\/-1|[a-z]+) counters? on it for each (.+)$/', $m[1], $c) => [self::amount($c[1]), $c[2], self::numberOf($c[3])],
                (bool) preg_match('/^X(?: additional)? (\+1\/\+1|-1\/-1|[a-z]+) counters on it, where X is (.+)$/', $m[1], $c) => [1, $c[1], self::quantity($c[2])],
                (bool) preg_match('/^a number of(?: additional)? (\+1\/\+1|-1\/-1|[a-z]+) counters on it equal to (.+)$/', $m[1], $c) => [1, $c[1], self::quantity($c[2])],
                // `a +1/+1 counter on it plus an additional +1/+1 counter on it for each other creature you control`
                (bool) preg_match('/^an? (\+1\/\+1) counter on it plus an additional \1 counter on it for each (.+)$/', $m[1], $c) => [1, $c[1], ($each = self::numberOf($c[2])) === null ? null : "1 + {$each}"],
                default => [null, '', null],
            };
            $count = $itself($count);
            if (! is_int($n) || $count === null || $kind === '+1/+1' && $result['counters'] !== 0 || $kind === '-1/-1' || isset($result['otherCounters'][$kind]) || preg_match('/\b(?:that|sacrificed|counters)\b/', $count) || $n > 1 && str_contains($count, ' + ')) {
                return false;
            }
            $count = 'per:'.($n > 1 ? "{$n} * " : '').$count;
            if ($kind === '+1/+1') {
                $result['counters'] = $count;
            } else {
                $result['otherCounters'][$kind] = $count;
            }

            return true;
        }
        // Tarmogoyf: `CARDNAME's power is equal to … and its toughness is equal to that number plus 1.`
        if (preg_match("/^CARDNAME's (power and toughness are each|power is|toughness is) equal to (.+?)( and its toughness is equal to that number plus 1)?$/", $line, $m)
            && $result['countsAs'] === null && ($count = $itself(self::quantity($m[2]))) !== null && self::isSteady($count)) {
            $more = isset($m[3]);
            $result['countsAs'] = ['of' => $count, 'power' => $m[1] !== 'toughness is', 'toughness' => $m[1] !== 'power is' || $more] + ($more ? ['more' => 1] : []);

            return true;
        }
        if (preg_match('/^CARDNAME gets ([+-]\d+)\/([+-]\d+) for each (.+)$/', $line, $m) && ($count = $itself(self::numberOf($m[3]))) !== null && self::isSteady($count)) {
            $result['keywords'][] = "gets {$m[1]}/{$m[2]} for each {$count}";

            return true;
        }
        if (preg_match('/^CARDNAME gets ([+-])(X|0)\/([+-])(X|0), where X is (.+)$/', $line, $m) && ($count = $itself(self::quantity($m[5]))) !== null && self::isSteady($count)) {
            $result['keywords'][] = 'gets '.$m[1].($m[2] === 'X' ? 1 : 0).'/'.$m[3].($m[4] === 'X' ? 1 : 0)." for each {$count}";

            return true;
        }
        // `Other Elf creatures you control get +1/+1 for each +1/+1 counter on CARDNAME.`: the bonus itself is read as any other.
        if (preg_match('/^(.+ get [+-](?:\d+|X)\/[+-](?:\d+|X))(, where X is | for each )(.+?)( and have [^.]+)?$/', $line, $m)) {
            $x = $m[2] !== ' for each ';
            $count = $itself($x ? self::quantity($m[3]) : self::numberOf($m[3]));
            if ($count === null || ! self::isSteady($count) || $x !== (bool) preg_match('/[+-]X/', $m[1])) {
                return false;
            }
            $before = count($result['anthem']);
            if (! self::anthem((string) preg_replace('/(?<=[+-])X/', '1', $m[1]).($m[4] ?? '').'.', $result) || count($result['anthem']) !== $before + 1) {
                return false;
            }
            $result['anthem'][$before]['per'] = $count;

            return true;
        }
        if (preg_match('/^(?:This spell|CARDNAME) costs \{(\d+|X)\} less to cast(?: for each |, where X is )(.+)$/', $line, $m)
            && ($count = $itself($m[1] === 'X' ? self::quantity($m[2]) : self::numberOf($m[2]))) !== null && ! preg_match('/\b(?:self|counters|kicked)\b/', $count)) {
            $result['keywords'][] = 'costs '.($m[1] === 'X' ? 1 : $m[1])." less for each {$count}";

            return true;
        }

        return false;
    }

    /**
     * `Equipped (Enchanted) creature gets +1/+1 for each …`, with what else it has.
     *
     * @param string $line
     *
     * @return array{perPower: int, perToughness: int, per: string, keywords: string[]}|null
     */
    private static function attachedCount(string $line): ?array
    {
        $line = rtrim($line, '.');
        if (! preg_match('/^(?:Equipped|Enchanted) creature gets ([+-])(\d+|X)\/([+-])(\d+|X)(?: for each |, where X is )(.+?)(?: and has (.+))?$/', $line, $m)) {
            return null;
        }
        $x = $m[2] === 'X' || $m[4] === 'X';
        $count = $x ? self::quantity($m[5]) : self::numberOf($m[5]);
        $keywords = self::keywordList($m[6] ?? '');
        $count = $count === null || preg_match('/\bits:\w/', $count) ? null : str_replace('its:', 'host', $count);
        if ($count === null || $keywords === null || ! self::isSteady($count) || $x !== str_contains($line, 'where X is')) {
            return null;
        }
        $each = fn (string $sign, string $n) => ($sign === '-' ? -1 : 1) * ($n === 'X' ? 1 : (int) $n);

        return ['perPower' => $each($m[1], $m[2]), 'perToughness' => $each($m[3], $m[4]), 'per' => $count, 'keywords' => $keywords];
    }
}
