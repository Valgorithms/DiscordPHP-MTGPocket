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
 * Reads what turns over: `Transform target Incubator token you control.`,
 * `exile CARDNAME, then return it to the battlefield transformed`, and what
 * happens as a permanent does so. {@see Transforming} does it.
 *
 * @since 0.8.0
 */
trait TransformText
{
    /** What stands for a comma within a name while a line is read. */
    private const string NAME_COMMA = '‚';

    /**
     * Said one way: `Tap CARDNAME, then transform it.` is about CARDNAME both
     * times, and what is exiled at end of combat only comes back then.
     *
     * @param string $text The whole text of a card.
     *
     * @return string
     */
    private static function saidTransforming(string $text): string
    {
        if (str_contains($text, ', then meld them into ')) {
            return implode("\n", array_map(self::saidMelding(...), explode("\n", $text)));
        }
        if (! preg_match('/\btransform/', $text)) {
            return $text;
        }

        return (string) preg_replace(
            [
                '/\b((?:un)?tap|unattach) CARDNAME(,? (?:then|and)) transform it\b/i',
                '/\bexile it at end of combat, then return it\b/',
                // `if CARDNAME and at least two other creatures attacked this combat, exile it, then …`
                '/\b([Ii]f [^.\n]*\bCARDNAME\b[^.\n]*, exile )it, then (?:return|put) it (on)?to the battlefield transformed\b/',
                '/\btransform it\. If you do, attach it\b/',
                // `it` is none of those that died.
                '/^(Whenever one or more [^\n]*\bexile CARDNAME, then return) it\b/m',
                // Whatever else is named, that is the card that died.
                '/^(When CARDNAME dies, return) it (to the battlefield [^.\n]*\battached to target )/m',
                // What an Aura is on is not that Aura.
                '/^(When enchanted creature dies, return) it (to the battlefield\b)/m',
            ],
            ['$1 CARDNAME$2 transform CARDNAME', 'at end of combat, exile CARDNAME, then return it', '$1CARDNAME, then return it to the battlefield transformed', 'transform CARDNAME. If you do, attach CARDNAME', '$1 CARDNAME', '$1 CARDNAME $2', '$1 that card $2'],
            $text
        );
    }

    /**
     * `if you both own and control CARDNAME and a creature named NAME, exile
     * them, then meld them into RESULT` (rule 701.42), as a condition and an
     * effect that both say the name, in which a comma ends nothing.
     *
     * @param string $line
     *
     * @return string
     */
    private static function saidMelding(string $line): string
    {
        $plain = fn (string $name): string => str_replace(',', self::NAME_COMMA, $name);
        $with = '';
        $line = (string) preg_replace_callback('/\b(If |if |and )you both own and control CARDNAME and an? (creature|land|artifact) named (.+?), (?=exile them, |you may pay )/', function (array $m) use ($plain, &$with): string {
            $with = $plain($m[3]);

            return "{$m[1]}CARDNAME could meld with the {$m[2]} {$with}, ";
        }, $line);
        $line = (string) preg_replace_callback('/\bIf CARDNAME and a creature named (.+?) are attacking, and you both own and control them, (?=exile them, )/', function (array $m) use ($plain, &$with): string {
            $with = $plain($m[1]);

            return "If CARDNAME is attacking and CARDNAME could meld with the attacking creature {$with}, ";
        }, $line);

        return $with === '' ? $line : (string) preg_replace_callback(
            '/\b([Ee])xile them, then meld them into ([^.\n]+)\.(?: It enters (tapped and attacking)\.)?/',
            fn (array $m): string => ($m[1] === 'E' ? 'Meld' : 'meld')." CARDNAME with {$with} into ".$plain($m[2]).(isset($m[3]) ? ' tapped and attacking' : '').'.',
            $line
        );
    }

    /**
     * One effect that transforms something.
     *
     * @param string $s Without its final period.
     *
     * @return array|null
     */
    private static function turnsOver(string $s): ?array
    {
        if (preg_match('/^meld CARDNAME with (.+) into .+?( tapped and attacking)?$/i', $s, $m)) {
            return ['type' => 'meld', 'self' => true, 'with' => Selector::nameNumber(str_replace(self::NAME_COMMA, ',', $m[1]))] + (isset($m[2]) ? ['attacking' => true] : []);
        }
        if (preg_match('/^transform CARDNAME$/i', $s)) {
            return ['type' => 'transform', 'self' => true];
        }
        // Rule 710: what a flip card turns into is its back here.
        if (preg_match('/^flip (?:CARDNAME|it)$/i', $s)) {
            return ['type' => 'transform', 'self' => true, 'flip' => true];
        }
        if (preg_match('/^transform (target .+)$/i', $s, $m) && isset(self::TARGETS[strtolower($m[1])]) && self::isPermanentTarget($m[1])) {
            return ['type' => 'transform', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        if (preg_match('/^transform any number of (.+ you control)$/i', $s, $m) && ($which = self::whichPermanents($m[1])) !== null) {
            return ['type' => 'transform', 'among' => $which, 'several' => 'any'];
        }
        // A Saga's last chapter: `Exile CARDNAME, then return it to the battlefield transformed under your control.`; that of a back face returns the front.
        if (preg_match("/^exile CARDNAME, then return (?:it|CARDNAME) to the battlefield(?<turned> transformed under (?:your|(?<owner>its owner's)) control(?: with (?<counters>[^,]+ counters?) on it)?)?$/i", $s, $m)) {
            $counters = isset($m['counters']) ? self::counterList($m['counters']) : [];

            return $counters === null || array_filter($counters, fn (array $kind) => ! is_int($kind[0])) !== [] ? null
                : ['type' => 'exile_transformed', 'self' => true] + (isset($m['turned']) ? [] : ['front' => true]) + (($m['owner'] ?? '') === '' ? [] : ['owner' => true]) + ($counters === [] ? [] : ['counters' => array_column($counters, 0, 1)]);
        }

        return null;
    }

    /**
     * `As CARDNAME transforms into CARDNAME, attach it to a player.`: done at
     * once, and kept as a trigger that never uses the stack.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function asItTransforms(string $line, array &$result): bool
    {
        if (! preg_match('/^(?:[^."—]+ — )?As CARDNAME transforms into CARDNAME, (.+)$/', $line, $m)) {
            return false;
        }
        $effects = preg_match('/^attach (?:it|CARDNAME) to a player\.$/', $m[1]) ? [['type' => 'attach_player', 'self' => true]] : self::effects(ucfirst($m[1]));
        if ($effects === null || array_filter($effects, fn (array $effect) => isset($effect['target'])) !== []) {
            return false;
        }
        $result['triggered'][] = ['text' => $line, 'event' => 'turning', 'effects' => $effects];

        return true;
    }
}
