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
 * Reads what changes the words of a spell or permanent, or its colors: both
 * are what it becomes, for good or for a turn (rule 612).
 *
 * A spell has that change like any other text it is given, see
 * {@see Endowing}, and the permanent it becomes keeps it.
 *
 * @since 0.8.0
 */
trait RewordText
{
    /** Which words can be replaced, by how the card says it. */
    private const array REPLACED = [
        'one color word with another' => ['White', 'Blue', 'Black', 'Red', 'Green'],
        'one basic land type with another' => ['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'],
    ];

    /**
     * `Change the text of target spell or permanent by replacing all
     * instances of one color word with another`, `Target spell or permanent
     * becomes white until end of turn`.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function changesWords(string $sentence): ?array
    {
        if (preg_match('/^change the text of (?<what>target [^.,]+) by replacing all instances of (?<how>one [a-z ]+? with another(?: or one [a-z ]+? with another)?)(?<turn> until end of turn)?$/i', $sentence, $m)) {
            $words = [];
            foreach (explode(' or ', $m['how']) as $how) {
                if (! isset(self::REPLACED[$how])) {
                    return null;
                }
                $words[] = implode('|', self::REPLACED[$how]);
            }
            $kind = self::spellOrPermanent($m['what']) ?? ($m['what'] === 'target permanent' ? 'permanent' : null);

            return $kind === null ? null : [
                ['type' => 'choose_word', 'what' => 'replaced '.implode('|', $words)],
                ['type' => 'choose_word', 'what' => 'replacement #replaced'],
                ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'target' => $kind, 'keywords' => [...isset($m['turn']) ? [] : [self::LASTS.'always'], self::BECOMES.'{"words":["#replaced","#replacement"]}']],
            ];
        }
        if (preg_match('/^(?<what>target [^.,]*?\bspell\b[^.,]*?) becomes (?:(?<none>colorless)|(?<chosen>the chosen color)|(?<color>white|blue|black|red|green))(?<turn> until end of turn)?$/i', $sentence, $m) && ($kind = self::spellOrPermanent($m['what'])) !== null) {
            $colors = match (true) {
                $m['none'] !== '' => [],
                $m['chosen'] !== '' => ['#chosen'],
                default => [self::colorLetter($m['color'])],
            };

            return [['type' => 'pump', 'power' => 0, 'toughness' => 0, 'target' => $kind, 'keywords' => [...isset($m['turn']) ? [] : [self::LASTS.'always'], self::BECOMES.json_encode(['colors' => $colors], JSON_THROW_ON_ERROR)]]];
        }

        return null;
    }
}
