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
 * Reads who becomes prepared, and who is suspected or no longer is (rule 701.60): a suspected
 * creature has menace and can't block until it leaves, or something says it
 * is not suspected any more.
 *
 * Who it is about is read as for a sentence that taps them, so every way to
 * say a creature or a target is known.
 *
 * @since 0.8.0
 */
trait SuspectText
{
    /**
     * `Suspect up to one target creature`, `It's no longer suspected`.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function suspects(string $sentence): ?array
    {
        if (preg_match('/^all suspected creatures( you control| your opponents control)? are no longer suspected$/i', $sentence, $m)) {
            return [['type' => 'suspect', 'all' => 'creature&suspected'.['' => '', ' you control' => '&you', ' your opponents control' => '&opp'][$m[1] ?? ''], 'off' => true]];
        }
        // Who becomes prepared, or unprepared, is said in the same ways; see Preparing.
        $type = preg_match('/ becomes? (un)?prepared$/', $sentence) ? 'prepare' : 'suspect';
        [$who, $off] = match (true) {
            (bool) preg_match('/^(?<who>[^.,]+?) becomes? (?<un>un)?prepared$/i', $sentence, $m) => [lcfirst(str_replace('CARDNAME', 'cARDNAME', $m['who'])), ($m['un'] ?? '') !== ''],
            (bool) preg_match('/^(?:then )?suspect (?<who>[^.,]+)$/i', $sentence, $m) => [$m['who'], false],
            (bool) preg_match("/^(?<who>[^.,]+?)(?:'s| is| becomes) no longer suspected$/i", $sentence, $m) => [lcfirst(str_replace('CARDNAME', 'cARDNAME', $m['who'])), true],
            default => [null, false],
        };
        if ($who === null) {
            return null;
        }
        // `Create a 2/1 black Skeleton creature token and suspect it.`: see RandomText::sayingAtRandom().
        if ($who === 'the new token') {
            return [['type' => 'suspect', 'those' => true]];
        }
        // `one of the other creatures`, of those the trigger is about: its controller chooses it as this resolves.
        if (preg_match('/^an? (.+ of that crowd)$/', $who, $m) && ($kind = self::whatFits($m[1])) !== null) {
            return [['type' => $type, 'among' => $kind] + ($off ? ['off' => true] : [])];
        }
        $found = self::sentenceEffects('Tap '.str_replace('cARDNAME', 'CARDNAME', $who));
        if ($found === null || array_filter($found, fn (array $effect) => $effect['type'] !== 'tap' || isset($effect['each']) || isset($effect['several'])) !== []) {
            return null;
        }

        return array_map(fn (array $effect) => ['type' => $type] + ($off ? ['off' => true] : []) + $effect, $found);
    }
}
