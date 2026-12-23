<?php

declare(strict_types=1);

/*
 * This file is a part of the MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Game;

/**
 * Reads a process that is repeated: `repeat this process` is something its
 * controller does, one of {@see OutcomeText::DEEDS_OF_LIFE}, so any wording
 * that can hold an effect can hold it: `If you do, repeat this process.`, `If
 * a land card was milled this way, draw a card and repeat this process.`
 *
 * The effect `repeat` stands where the text says so, and {@see Repeating} does
 * all that came before it once more:
 * - without more, with the `repeat` itself, so it is asked again each time;
 * - `again`: so many times more, and not a further time after that;
 * - `inAll`: so many times in all, which may be none.
 *
 * What is repeated with something else in it (`Then repeat this process for
 * instant cards with mana values 2 and 1.`) is written out here, with `begin
 * this process anew` between them: the effect `round`.
 *
 * @since 0.14.0
 */
trait RepeatText
{
    /**
     * A text with the ways to say that a process is repeated as the one that is read.
     *
     * @param string $text
     *
     * @return string
     */
    private static function repeatsInWords(string $text): string
    {
        if (! preg_match('/\brepeat (?:this|the following) process\b/i', $text)) {
            return $text;
        }
        // `Repeat the following process X times. Each opponent …`: what follows, and then how often.
        $text = (string) preg_replace('/^Repeat the following process (X) times\. ([^\n"]+)$/m', '$2 You repeat this process $1 times in all.', $text);
        $text = (string) preg_replace([
            // Whoever may do it any number of times is asked after each.
            '/\bYou may repeat this process any number of times\./',
            '/\bRepeat this process until no one puts a card onto the battlefield\./',
            // `If the last card exiled isn't a land card`: the one of the sentence before.
            '/\bIf the last card exiled (is|isn\'t) (an? \w+ card), repeat /',
            // Each search shuffles.
            '/(?<=repeat this process once\.) If you search your library this way, shuffle\./',
            // `If it's a land card, put it into your graveyard and repeat this process.`
            '/\b(If it\'s an? \w+ card, )(put it into your (?:graveyard|hand)) and repeat this process\./',
        ], [
            'You may repeat this process.',
            'If a player put a card onto the battlefield this way, repeat this process.',
            'If that card $1 $2, repeat ',
            '',
            '$1$2. $1repeat this process.',
        ], $text);

        // `Then repeat this process for an enchantment and a planeswalker.`
        return (string) preg_replace_callback(
            '/^(?<process>[^\n"]*?)(?: Then|\.) repeat this process for (?<with>[^.\n"]+)\./mi',
            fn (array $m) => implode(' ', [$m['process'], ...self::anew(self::processFor($m['process'], $m['with'])) ?? [ltrim(substr($m[0], strlen($m['process'])))]]),
            $text
        );
    }

    /** What is asked about `this way` is asked about each time alone. */
    private static function anew(?array $times): ?array
    {
        return $times === null ? null : array_map(fn (string $time) => "You begin this process anew. {$time}", $times);
    }

    /**
     * The same sentences once more for each of some other things.
     *
     * @param string $process Such as `Target opponent sacrifices a creature of their choice. If they can't, …`.
     * @param string $with    Such as `an enchantment and a planeswalker`.
     *
     * @return string[]|null
     */
    private static function processFor(string $process, string $with): ?array
    {
        // `for instant cards with mana values 2 and 1`
        if (preg_match('/^(?<what>[a-z ]+) cards with mana values (?<values>\d+(?:, \d+)*,? and \d+)$/', $with, $m) && preg_match("/\\b{$m['what']} card with mana value \\K\\d+/", $process)) {
            return array_map(
                fn (string $value) => (string) preg_replace("/\\b{$m['what']} card with mana value \\K\\d+/", $value, $process),
                (array) preg_split('/,? and |, /', $m['values'])
            );
        }
        if (! preg_match('/^an? \w+(?:(?:, an? \w+)*,? and an? \w+)?$/', $with) || ! preg_match('/ an? (?:creature|artifact|enchantment|land|planeswalker)\b/', $process, $first)) {
            return null;
        }
        // The target is chosen once.
        $process = (string) preg_replace('/\btarget (opponent|player)\b/i', 'that player', $process);

        return array_map(fn (string $what) => ucfirst(str_replace($first[0], " {$what}", $process)), (array) preg_split('/,? and |, /', $with));
    }
}
