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
 * Reads what goes elsewhere instead of dying or going to a graveyard: `If a
 * card would be put into an opponent's graveyard from anywhere, exile it
 * instead.`, `If CARDNAME would die, return it to its owner's hand instead.`
 *
 * What would happen is said as a trigger says it, so its words are read as an
 * event by {@see HappeningText}. The rule is kept among the triggered
 * abilities with the event `elsewhere`, which never triggers:
 * - `would`: the events it is about, each with what {@see HappeningText} says
 *   of it, and `tokens` when it is about tokens too;
 * - `to`: `exile`, `hand`, `top`, `bottom` or `shuffled`;
 * - `with`: counters it is exiled with;
 * - `after`: what else is done then, or triggers with `waits`.
 *
 * {@see Elsewhere} applies them.
 */
trait ElsewhereText
{
    private const string WOULD_GO = 'would (?:die|be put into (?:a|your|an opponent\'s|enchanted player\'s) graveyard(?: from (?:anywhere|the battlefield))?)';

    /** What may follow at once: nothing that anyone decides. */
    private const array DONE_THEN = ['counters', 'gain_life', 'lose_life', 'draw', 'mill', 'token', 'extra_turn', 'damage'];

    /**
     * A permanent's own rule about it, or that of an emblem.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool Whether it was that, and is read.
     */
    private static function goingElsewhere(string $line, array &$result): bool
    {
        if ($line === 'If CARDNAME would leave the battlefield, exile it instead of putting it anywhere else.') {
            $result['keywords'][] = 'exiled as it leaves';

            return true;
        }
        if (! preg_match('/^If (?<what>[^.]+ '.self::WOULD_GO.'(?: or [^.]+? '.self::WOULD_GO.')?(?: and it wasn\'t cycled)?), (?<does>[^.]+)\.(?<more> When you do, .+)?$/', $line, $m)) {
            return false;
        }
        $does = (string) preg_replace(['/^instead /', '/ instead$/'], '', $m['does'], 1, $instead);
        $rule = $instead === 0 ? null : self::elsewhere($does);
        $would = $rule === null ? null : self::wouldGo($m['what']);
        if ($would === null) {
            return false;
        }
        if (($m['more'] ?? '') !== '') {
            $rule = isset($rule['then']) ? [] : $rule + ['then' => ucfirst(substr($m['more'], strlen(' When you do, ')))];
        }
        if (isset($rule['then'])) {
            $after = self::doneElsewhere($rule['then'], $would[0]['event'], ($m['more'] ?? '') !== '');
            if ($after === null) {
                return false;
            }
            $rule = array_diff_key($rule, ['then' => true]) + ['after' => $after];
        }
        if ($rule === []) {
            return false;
        }
        $result['triggered'][] = ['text' => $line, 'event' => 'elsewhere', 'effects' => [], 'would' => $would] + $rule;

        return true;
    }

    /**
     * `If that creature would leave the battlefield, exile it instead of
     * putting it anywhere else.`, after what put it there: as an ability it has.
     */
    private static function exiledAsItLeaves(string $text): string
    {
        // What it is given comes before what is done with it later.
        $text = (string) preg_replace('/( Exile )that card( at the beginning of your next end step\.)( If it would leave the battlefield, exile it instead of putting it anywhere else\.)/', '$3$1it$2', $text);

        return (string) preg_replace(
            '/^([^"\n]*\.) If (?:it|(?:that|the) (?:creature|permanent|card)) would leave the battlefield, exile it instead of putting it anywhere else\./m',
            '$1 It gains "If this permanent would leave the battlefield, exile it instead of putting it anywhere else."',
            $text
        );
    }

    /**
     * Where it goes instead: `exile it with a void counter on it and you gain 2 life`.
     *
     * @return array{to: string, with?: array<string, int>, then?: string}|null
     */
    private static function elsewhere(string $does): ?array
    {
        $it = '(?:it|that card|that creature|that permanent|CARDNAME)';
        if (preg_match("/^exile {$it}(?: with (?<n>\\w+) (?<kind>\\S+) counters? on (?:it|them)| and put (?<n2>an?|\\w+) (?<kind2>\\S+) counters? on it)?(?: and (?<then>.+))?$/", $does, $m)) {
            $kind = ($m['kind'] ?? '') !== '' ? $m['kind'] : ($m['kind2'] ?? '');
            $n = $kind === '' ? 0 : self::amount(($m['n'] ?? '') !== '' ? $m['n'] : $m['n2']);

            return ! is_int($n) ? null : ['to' => 'exile'] + ($kind === '' ? [] : ['with' => [$kind => $n]]) + (($m['then'] ?? '') === '' ? [] : ['then' => ucfirst($m['then']).'.']);
        }

        return match (true) {
            (bool) preg_match("/^return {$it} to its owner's hand$/", $does), (bool) preg_match("/^put {$it} into its owner's hand$/", $does) => ['to' => 'hand'],
            (bool) preg_match("/^put {$it} on (?:the )?(top|bottom) of its owner's library$/", $does, $m) => ['to' => $m[1]],
            (bool) preg_match("/^shuffle {$it} into its owner's library$/", $does) => ['to' => 'shuffled'],
            default => null,
        };
    }

    /**
     * What would happen, as events: `a nontoken creature an opponent controls would die`.
     *
     * @return array[]|null
     */
    private static function wouldGo(string $what): ?array
    {
        // `If a nontoken creature an opponent owns would die or a creature card not on the battlefield would be put into an opponent's graveyard, …`
        if (preg_match('/^(.+? would die) or (.+)$/', $what, $m)) {
            [$one, $two] = [self::wouldGo($m[1]), self::wouldGo($m[2])];

            return $one === null || $two === null ? null : [...$one, ...$two];
        }
        // Abandoned Sarcophagus.
        if (preg_match('/^(.+) and it wasn\'t cycled$/', $what, $m)) {
            return ($would = self::wouldGo($m[1])) === null ? null : array_map(fn (array $one) => $one + ['cycled' => false], $would);
        }
        $limits = '';
        $tokens = ! preg_match('/\bcards?\b/', $what);
        foreach ([
            // `a black or red permanent, spell, or card not on the battlefield`: whatever it is.
            '/^(an? [\w ]+?) permanent, spell, or card not on the battlefield (.+ graveyard)$/' => ['$1 card $2 from anywhere', '', true],
            '/^(an? .*?card) or token\b/' => ['$1', '', true],
            '/^(an? .*?card) not on the battlefield (.+ graveyard)$/' => ['$1 $2 from anywhere other than the battlefield', '', false],
            '/^(an? .+?) an opponent owns\b/' => ['$1', '&not:owned', $tokens],
            '/^(a card) you didn\'t control\b/' => ['$1', '&not:you', false],
            '/^a creature you control that\'s (\w+)\b/' => ['a $1 creature you control', '', true],
        ] as $pattern => [$as, $limit, $too]) {
            $what = (string) preg_replace($pattern, $as, $what, 1, $found);
            if ($found > 0) {
                [$limits, $tokens] = [$limits.$limit, $too];
            }
        }
        $said = self::eventSaid((string) preg_replace(['/\bwould die\b/', '/\bwould be put into\b/', '/^a(?= [aeiou])/'], ['dies', 'is put into', 'an'], $what));
        if ($said === null || ! in_array($said['event'], ['one:died', 'one:buried', 'one:binned'], true)) {
            return null;
        }
        if ($limits !== '') {
            $said['extra']['kind'] = '{'.substr($said['extra']['kind'] ?? '{any}', 1, -1).$limits.'}';
        }

        return [['event' => $said['event']] + $said['extra'] + ($tokens ? ['tokens' => true] : [])];
    }

    /**
     * What is done once it has gone elsewhere, as an ability about it.
     *
     * @return array{text: string, event: string, effects: array[], waits?: bool}|null
     */
    private static function doneElsewhere(string $does, string $event, bool $waits): ?array
    {
        $does = (string) preg_replace('/^(P|p)ut a number of (\S+) counters equal to ([^.]+?) on CARDNAME\.$/', '$1ut X $2 counters on CARDNAME, where X is $3.', $does);
        $probe = ['triggered' => [], 'keywords' => []];
        $read = self::triggerBody('Whenever a creature dies, '.lcfirst($does), $event, lcfirst($does), [], $probe);
        if (! $read || count($probe['triggered']) !== 1 || array_diff_key($probe['triggered'][0], ['text' => 1, 'event' => 1, 'effects' => 1]) !== []) {
            return null;
        }
        $effects = $probe['triggered'][0]['effects'];
        foreach ($waits ? [] : $effects as $effect) {
            if (! in_array($effect['type'], self::DONE_THEN, true) || isset($effect['target']) || isset($effect['among'])) {
                return null;
            }
        }

        return ['text' => $does, 'event' => $event, 'effects' => $effects] + ($waits ? ['waits' => true] : []);
    }
}
