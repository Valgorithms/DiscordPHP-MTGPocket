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
 * Reads what a player does as much of as something of their own says:
 * `loses half their life, rounded up`, `mills half their library, rounded
 * down`, `draws cards equal to the number of creatures they control`; and
 * what their life total becomes.
 *
 * As with the other things a player does ({@see OutcomeText}), the phrase is
 * swapped for losing an amount of life that stands for it, so that it is read
 * wherever a player can lose life. The effect has `#own` for its amount and
 * `ownIs`, a count of {@see AmountText} in which `you` is each of the players
 * it is about; {@see Quantities::ownShares()} works out one for each of them
 * before any of it happens.
 *
 * @since 0.8.0
 */
trait OwnShareText
{
    /** What may have such a phrase. */
    private const string OWN_SHARE = '/\b(?:half|a third of) (?:their|your|the|that player\'s)\b|\blife totals? becomes?\b|\bexchange life totals\b|\b(?:Exchange|[Dd]ouble) [^.]+ life total\b|\b(?:their|they|that player\'s|that player controls)\b/i';

    /** What is done, by its verb: the effect, and what it is done with. */
    private const array SHARED = ['lose' => ['lose_life', 'life'], 'gain' => ['gain_life', 'life'], 'mill' => ['mill', 'cards'], 'draw' => ['draw', 'cards'], 'discard' => ['discard', 'cards']];

    /** `Round up each time.`: said of each of them instead. */
    private static function roundedEach(string $line): string
    {
        if (! preg_match('/^(.+)\. Round (up|down) each time\.(.*)$/s', $line, $m)) {
            return $line;
        }

        return preg_replace('/\bhalf (?:X (?:life|cards)|(?:their|your) (?:life|library)|the (?:number of )?cards in (?:their|your) (?:hand|library)|the [a-z ]+? they control(?: of their choice)?)\b(?!, rounded)/', "$0, rounded {$m[2]}", $m[1]).".{$m[3]}";
    }

    /** A line with what is each player's own share swapped for losing life. */
    private static function withoutShares(string $line): string
    {
        if (! preg_match(self::OWN_SHARE, $line) || str_contains($line, '"')) {
            return $line;
        }
        $whose = '(their|your|that player\'s)';
        $line = (string) preg_replace(
            ["/\\b(loses?) (half|a third of) {$whose} life,? (rounded \\w+)/", "/\\b(mills?) half {$whose} library,? (rounded \\w+)/", "/\\b(discards?) half the cards in {$whose} hand,? (rounded \\w+)/", "/\\bexile(s?) the top half of {$whose} library,? (rounded \\w+)/"],
            ['$1 life equal to $2 $3 life total, $4', '$1 cards equal to half the number of cards in $2 library, $3', '$1 cards equal to half the number of cards in $2 hand, $3', 'exile$1 cards from the top equal to half the number of cards in $2 library, $3'],
            $line
        );
        // `CARDNAME deals damage to each player equal to half that player's life total, rounded down.`
        $line = (string) preg_replace_callback(
            '/\b(?:CARDNAME|it) deals damage to (each player|each opponent|that player|target player|target opponent) equal to ([^.]*\b(?:that player|they|their)\b[^.]*)/i',
            fn (array $m) => ($count = self::ownQuantity($m[2])) === null ? $m[0]
                : ($m[0][0] === 'C' ? ucfirst($m[1]) : $m[1]).' loses '.self::standsFor("take damage equal to {$m[2]}", ['type' => 'damage', 'amount' => '#own', 'ownIs' => $count]).' life',
            $line
        );
        // `Your life total becomes 10.`, `… each player's life total becomes the number of creatures they control`
        $line = (string) preg_replace_callback(
            '/\b(?:(?<may>you may have )?(?<you>your)|(?<who>[^.,:—•]*?(?:player|opponent))\'s) life total becomes? (?:equal to )?(?<much>[^.]+)/i',
            function (array $m): string {
                if ($m['who'] === '' && $m['may'] === '' && preg_match('/^(?:you )?may\b/i', $m[0])) {
                    return $m[0];
                }
                $found = self::amountUpTo($m['much'], fn (string $text) => is_int($n = self::amount($text)) ? (string) $n : self::ownQuantity($text));
                if ($found === null) {
                    return $m[0];
                }
                [$count, $rest] = $found;
                $much = substr($m['much'], 0, strlen($m['much']) - strlen($rest));
                $life = self::standsFor('set '.($m['who'] === '' ? 'your' : 'their')." life total to {$much}", ['type' => 'life_becomes'] + (ctype_digit($count) ? ['amount' => (int) $count] : ['amount' => '#own', 'ownIs' => $count])).' life';

                return match (true) {
                    $m['may'] !== '' => "{$m['may'][0]}ou may lose ",
                    $m['who'] === '' => "{$m['you'][0]}ou lose ",
                    default => "{$m['who']} loses ",
                }.$life.$rest;
            },
            $line
        );
        // `Double target player's life total.`
        $line = (string) preg_replace_callback(
            '/\b(?<d>[Dd])ouble (?:(?<you>your)|(?<who>(?:target|each|that) (?:player|opponent)|its controller)\'s) life total\b/',
            fn (array $m) => ($m['d'] === 'D' ? ucfirst(($m['who'] ?? '') ?: 'you') : (($m['who'] ?? '') ?: 'you')).(($m['who'] ?? '') === '' ? ' lose ' : ' loses ')
                .self::standsFor('double '.(($m['who'] ?? '') === '' ? 'your' : 'their').' life total', ['type' => 'life_becomes', 'amount' => '#own', 'ownIs' => '2 * life']).' life',
            $line
        );
        // `Exchange your life total with CARDNAME's toughness.`
        $line = (string) preg_replace_callback(
            '/\bExchange (?:your|(?<who>target opponent)\'s) life total with (?:CARDNAME|its)(?:\'s)? (?<stat>power|toughness)\b/',
            fn (array $m) => (($m['who'] ?? '') === '' ? 'You lose ' : 'Target opponent loses ').self::standsFor('exchange '.(($m['who'] ?? '') === '' ? 'your' : 'their')." life total with that {$m['stat']}", ['type' => 'swap_life', 'stat' => $m['stat']]).' life',
            $line
        );
        // `sacrifice half the non-Demon permanents you control, rounded up`
        $line = (string) preg_replace_callback(
            '/(?<=, )sacrifice (half the [^.,]+) you control, (rounded \w+)/',
            fn (array $m) => ($what = self::howManyOfTheirs("{$m[1]}, {$m[2]}", false)) === null ? $m[0]
                : 'you lose '.self::standsFor($m[0], ['type' => 'edict', 'do' => 'sacrifice'] + $what).' life',
            $line
        );
        // `Exchange life totals with target opponent.`
        $line = (string) preg_replace_callback(
            '/\b(?<may>[Yy]ou may )?(?<e>[Ee])xchange life totals with (?<who>target (?:player|opponent)|each opponent)/',
            fn (array $m) => (self::isSaidFirst($m['e'], $m['may']) ? ucfirst($m['who']) : ($m['may'] === '' ? '' : "{$m['may']}have ").$m['who']).($m['may'] === '' ? ' loses ' : ' lose ')
                .self::standsFor('exchange life totals with you', ['type' => 'swap_life']).' life',
            $line
        );

        // `loses life equal to the number of cards in their hand`, `draws X cards, where X is …`
        for ($before = null; $before !== $line;) {
            $before = $line;
            $line = (string) preg_replace_callback(
                '/\b(?<verb>lose|gain|mill|draw|discard|exile)(?<s>s?) (?:(?:life|cards(?<top> from the top)?) equal to (?<much>[^.]+)|X (?:life|cards), where X is (?<x>[^.]+))/',
                function (array $m): string {
                    $said = $m['much'] !== '' ? $m['much'] : $m['x'];
                    // Only of what is each one's own; any other amount is the same for all.
                    $found = self::amountUpTo($said, fn (string $text) => preg_match('/\b(?:their|they|that player)\b/', $text) ? self::ownQuantity($text) : null);
                    if ($found === null || ($m['verb'] === 'exile') !== ($m['top'] !== '')) {
                        return $m[0];
                    }
                    [$type, $what] = self::SHARED[$m['verb']] ?? ['top', 'cards'];
                    $effect = ['type' => $type] + ($type === 'top' ? ['how' => 'exile', 'count' => '#own', 'who' => 'target', 'acts' => []] : ['amount' => '#own']) + ['ownIs' => $found[0]];
                    $said = substr($said, 0, strlen($said) - strlen($found[1]));

                    return "lose{$m['s']} ".self::standsFor($type === 'top' ? "exile from the top of their library cards equal to {$said}" : "{$m['verb']} {$what} equal to {$said}", $effect).' life'.$found[1];
                },
                $line
            );
        }

        // `Each player loses 1 life for each attacking creature they control.`
        return (string) preg_replace_callback(
            '/\b(?<verb>lose|gain|mill|draw|discard)(?<s>s?) (?<n>an?|\w+) (?:life|cards?) for each (?<much>[^.]+)/',
            function (array $m): string {
                $found = is_int($n = self::amount($m['n'])) ? self::amountUpTo("the number of {$m['much']}", fn (string $text) => preg_match('/\b(?:their|they|that player)\b/', $text) ? self::ownQuantity($text) : null) : null;
                if ($found === null || $n > 1 && preg_match('/ [-+*] /', $found[0])) {
                    return $m[0];
                }
                [$type, $what] = self::SHARED[$m['verb']];
                $said = substr($m[0], strlen($m['verb'].$m['s']), strlen($m[0]) - strlen($m['verb'].$m['s'].$found[1]));

                return "lose{$m['s']} ".self::standsFor("{$m['verb']}{$said}", ['type' => $type, 'amount' => '#own', 'ownIs' => $n === 1 ? $found[0] : "{$n} * {$found[0]}"]).' life'.$found[1];
            },
            $line
        );
    }

    /** Whether what follows starts the sentence. */
    private static function isSaidFirst(string $letter, string $before): bool
    {
        return $before === '' && ctype_upper($letter);
    }

    /** An amount in which `they` and `that player` are the one it is about: as a count of that player's own. */
    private static function ownQuantity(string $text): ?string
    {
        return self::quantity((string) preg_replace(['/\b(?:they\'ve|that player has) (?=cast|drawn|discarded|sacrificed)/', '/\b(?:they|that player) controls?\b/', '/\b(?:they|that player) (?:have|has)\b/', '/\b(?:their|that player\'s)\b/'], ['you\'ve ', 'you control', 'you have', 'your'], $text));
    }
}
