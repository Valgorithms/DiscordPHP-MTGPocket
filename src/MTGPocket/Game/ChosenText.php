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
 * Reads what is done to objects that are chosen without targeting them, or to
 * all the others: `Choose up to one creature. Destroy the rest.`, `For each
 * player, choose a creature card in that player's graveyard. Put those cards
 * onto the battlefield under your control.`
 *
 * The choice is an `edict` that does nothing but `choose`; `by` says for whom
 * else its player chooses (`each` player in turn, or among `all` there are).
 * What follows names them as `chosen this way`, or has `each_done` do it to
 * each of them, see {@see OwnChoices}. One object that is only spoken of as
 * `it` is read by {@see ThoseText::doneToChosenOne()} before.
 *
 * @since 0.8.0
 */
trait ChosenText
{
    /** What the chosen ones are called in the sentences after. */
    private const string THE_CHOSEN = '(?:those|the chosen) (?:cards|creatures|permanents|lands)|(?:that|the chosen) (?:card|creature|permanent|land)|each of (?:them|those (?:cards|creatures|permanents|lands))|them|it';

    /**
     * A choice and all sentences after it.
     *
     * @param string   $sentence
     * @param string[] $after
     *
     * @return array[]|null
     */
    private static function chosenOnes(string $sentence, array $after): ?array
    {
        // Officious Interrogation: `Choose any number of target players. Investigate X times, where X is the total number of creatures those players control.`
        // There are two players: as many times for the one, and then for the other.
        if ($sentence === 'Choose any number of target players' && count($after) === 1 && preg_match('/^(.+ X .+, where X is the )total (number of .+) those players control$/', $after[0], $m)) {
            $one = self::effects("{$m[1]}{$m[2]} up to one target player controls.");

            return $one === null || ($one[0]['target'] ?? null) !== '?player' ? null : [['distinctTargets' => 2] + $one[0], ...array_slice($one, 1), ...$one];
        }
        // `Choose up to two creatures, then destroy the rest.`, `choose four permanents … and put an aim counter on each of them`
        if (preg_match('/^(.*?\bchooses? .+?)(?:, then| and) ((?:destroy|put|exile|return|tap) .*\b(?:the rest|those \w+|each of them))$/i', $sentence, $m)) {
            [$sentence, $after] = [$m[1], [ucfirst($m[2]), ...$after]];
        }
        // `Surveil 2, then choose an instant or sorcery card in your graveyard.`
        if ($after !== [] && preg_match('/^(.+), then (choose (?!target\b).+)$/i', $sentence, $m) && ! preg_match('/\bchoose/i', $m[1]) && ($first = self::effects("{$m[1]}.")) !== null) {
            $then = self::chosenOnes(ucfirst($m[2]), $after);

            return $then === null ? null : [...$first, ...$then];
        }
        if (preg_match('/^(?:then )?do the same for /i', $after[0] ?? '')) {
            $sentence .= ', then '.lcfirst((string) preg_replace('/^then /i', '', array_shift($after)));
        }
        if ($after === [] || ($choice = self::choosingSome((string) preg_replace('/^Then /', '', $sentence))) === null) {
            return null;
        }
        [$effects, $what] = $choice;
        // `You may choose a creature card in your graveyard. If you do, return it …`: with none chosen, nothing is.
        if (preg_match('/^You may choose /i', $sentence)) {
            $after[0] = (string) preg_replace('/^If you do, /', '', $after[0]);
        }
        // `Then put the last chosen card into your hand.`
        $last = str_contains(implode(' ', $after), 'the last chosen card');
        $after = str_replace('the last chosen card', 'the chosen card', $after);
        // `You may exile all other creatures. If you do, …`, `You may cast it this turn. If that spell would …`: said together.
        $together = [];
        foreach ($after as $next) {
            if ($together !== [] && preg_match('/^If (?:you (?:do|don\'t)|that spell would)\b/', $next)) {
                $together[count($together) - 1] .= ". {$next}";
            } else {
                $together[] = $next;
            }
        }
        foreach ($together as $next) {
            $next = (string) preg_replace(['/^Then /i', '/^(?:Then|You(?= (?:return|put|exile) that card\b)) /i', '/^The creature (?=is |gains |gets )/'], ['', '', 'That creature '], $next);
            // Shrouded Lore: `You may pay {B}. If you do, repeat this process.` All of it is one process, so that no card is chosen twice.
            if (preg_match('/^You may (pay \{\w\})\. If you do, repeat this process$/', $next, $m) && ($cost = self::costOf($m[1])) !== null) {
                $effects[] = ['type' => 'optional_cost', 'text' => $next] + $cost + ['then' => [['type' => 'repeat', 'whole' => true]]];

                continue;
            }
            if (($does = self::doneToTheChosen(ucfirst($next), $what)) === null) {
                return null;
            }
            $effects = [...$effects, ...$does];
        }
        if ($last) {
            $effects[array_key_last($effects)]['last'] = true;
        }

        return $effects;
    }

    /**
     * Who chooses how many of what.
     *
     * @param string $sentence
     *
     * @return array{0: array[], 1: string}|null The effects, and what `the rest` is of, in words.
     */
    private static function choosingSome(string $sentence): ?array
    {
        $edict = ['type' => 'edict', 'do' => 'choose'];
        // `choose a creature card with mana value 1 in your graveyard, then do the same for creature cards with mana value 2 and 3`
        if (preg_match('/^((?:You may )?choose (?:an?|up to one) (.+?) with mana value )(\d+)( .+?), then do the same for \2s with mana values? (\d+) and (\d+)$/i', $sentence, $m)) {
            $all = array_map(fn (string $n) => self::choosingSome($m[1].$n.$m[4]), [$m[3], $m[5], $m[6]]);

            return in_array(null, $all, true) ? null : [array_merge(...array_column($all, 0)), $all[0][1]];
        }
        // `choose a land of each basic land type`
        if (preg_match('/^choose a land of each basic land type$/i', $sentence)) {
            return [[$edict + ['kinds' => array_map(fn (string $type) => "land&sub:{$type}", ['Plains', 'Island', 'Swamp', 'Mountain', 'Forest']), 'amount' => 5, 'you' => true, 'by' => 'all']], 'land'];
        }
        // `Choose up to X creatures you control, where X is the number of times …`
        if (preg_match('/^(Choose (?:up to )?)X (.+), where X is ([^,]+)$/i', $sentence, $m)) {
            $some = self::choosingSome("{$m[1]}two {$m[2]}");
            $count = self::quantity($m[3]);
            if ($some === null || $count === null) {
                return null;
            }
            $some[0][0] = ['amount' => '#X', 'xIs' => $count] + $some[0][0];

            return $some;
        }
        // `Choose any number of artifact tokens and/or creature tokens you control with different names.`
        if (preg_match('/^(choose any number of [^.]+) with different names$/i', $sentence, $m)) {
            $some = self::choosingSome($m[1]);

            return $some === null ? null : [[['unlike' => true] + $some[0][0]], $some[1]];
        }
        $may = false;
        if (preg_match('/^You may (choose .+)$/i', $sentence, $m)) {
            [$sentence, $may] = [ucfirst($m[1]), true];
        } elseif (preg_match('/^((?:Starting with you, )?each player) may (choose .+)$/i', $sentence, $m)) {
            [$sentence, $may] = ["{$m[1]} {$m[2]}", true];
        }
        if (! preg_match('/^(?<for>For each player, (?:you )?)?(?<who>|(?:Starting with (?:you|the next opponent in turn order), )?each player |each opponent |target opponent |defending player )chooses? (?:from among the (?<from>permanents) that player controls )?(?:exactly )?(?<what>(?!card\b).+?)(?<where> you control| you don\'t control| an opponent controls| they control| (?:that|target) player controls| on the battlefield| from among permanents your opponents control| in (?:your|their|that player\'s|each|a) graveyard|)(?<with>(?<=graveyard|control|controls|battlefield) with [^,]+)?$/i', $sentence, $m)
            || preg_match('/\btarget\b/', $m['what'].($m['with'] ?? ''))) {
            return null;
        }
        [$who, $where, $with] = [strtolower(trim((string) preg_replace('/^Starting with [^,]+, /i', '', $m['who']))), trim($m['where']), $m['with'] ?? ''];
        $cards = str_ends_with($where, 'graveyard');
        $what = $m['what'].$with;
        $many = self::howManyOfTheirs($what, $cards);
        if ($many === null || isset($many['half']) || isset($many['pick']) || preg_match('/\bX\b/', $what)) {
            return null;
        }
        $by = match (true) {
            $m['for'] !== '' => $who === '' && ($where === 'that player controls' || $where === 'in that player\'s graveyard' || $m['from'] !== '') ? ['you' => true, 'by' => 'each'] : null,
            $who === '' => match ($where) {
                'you control', 'in your graveyard' => ['you' => true],
                'you don\'t control', 'an opponent controls', 'on the battlefield', '', 'in a graveyard' => ['you' => true, 'by' => 'all'],
                'in each graveyard' => ['you' => true, 'by' => 'each'],
                default => null,
            },
            // Two players: the defending one is the one opponent.
            $who === 'defending player' => $where === 'in your graveyard' ? ['each' => 'opponent', 'by' => 'others'] : null,
            $who === 'target opponent', $who === 'each opponent' => match ($where) {
                'they control', 'in their graveyard' => [strtok($who, ' ') => 'opponent'],
                'in your graveyard', 'you control' => [strtok($who, ' ') => 'opponent', 'by' => 'others'],
                default => null,
            },
            default => match ($where) {
                'they control', 'in their graveyard' => ['each' => 'player'],
                // `you` is whose card it is, whoever chooses.
                'you don\'t control', 'an opponent controls', 'from among permanents your opponents control' => ['each' => 'player', 'by' => 'all'],
                default => null,
            },
        };
        if ($by === null) {
            return null;
        }
        $whose = in_array($where, ['you don\'t control', 'an opponent controls', 'from among permanents your opponents control'], true) ? '&opp' : '';
        if ($whose !== '') {
            $many = isset($many['kinds']) ? ['kinds' => array_map(fn (string $kind) => self::groupWith($kind, 'opp'), $many['kinds'])] + $many : ['kind' => self::groupWith($many['kind'], 'opp')] + $many;
        }

        return [[$edict + ($may ? ['upTo' => true] : []) + ($cards ? ['zone' => 'graveyard'] : []) + $by + $many],
            (string) preg_replace('/^(?:an?|up to \w+|any number of|\w+) /', '', $m['what'])];
    }

    /** A selector with one more term that has to be so. */
    private static function groupWith(string $selector, string $term): string
    {
        return "{$selector}&{$term}";
    }

    /**
     * What one of the sentences after the choice does.
     *
     * @param string $sentence
     * @param string $what     What was chosen among, in words.
     *
     * @return array[]|null
     */
    private static function doneToTheChosen(string $sentence, string $what): ?array
    {
        // `Each player who controlled a land destroyed this way may search their library for a basic land card, put it …`: `it` is that card.
        if (preg_match('/^Each (?:player|opponent) who .+ search(?:es)? their library /', $sentence)) {
            return self::eachWho($sentence);
        }
        $plural = fn (string $words): string => (string) preg_replace('/\b(creature|permanent|land|artifact|enchantment|planeswalker)(?!s\b|\w)/', '$1s', $words, 1);
        // `Other creatures you control can't block this turn.`: than those that are chosen, not than the card itself.
        if (preg_match('/^(?:Each )?other creatures? you control (?<does>.+)$/i', $sentence, $m)) {
            $does = self::effects("Creatures you control {$m['does']}.");

            return $does === null || count($does) !== 1 || ($does[0]['each'] ?? null) !== 'yours' || $does[0]['type'] !== 'pump' ? null
                : [['all' => '{creature&you&not:now:chosen}'] + array_diff_key($does[0], ['each' => true])];
        }
        // `Destroy the rest`, `each player sacrifices all other nonland permanents they control`, `destroy all creatures except creatures chosen this way`
        $said = (string) preg_replace(
            ['/\bthe rest\b/', '/\ball other ([^.,]+?)(?= they control|\.|$)/', '/\b(all [^.,]+?) except \w+ chosen this way\b/'],
            ['all '.$plural($what).' not chosen this way', 'all $1 not chosen this way', '$1 not chosen this way'],
            $sentence
        );
        if (preg_match('/^(?<does>Destroy|Exile|Return|Tap) all (?<what>[^.,]+ not chosen this way)(?<to> to their owners\' hands)?$/', $said, $m)) {
            $read = ObjectText::read($m['what']);

            return $read === null || $read['rest'] !== '' || ($m['does'] === 'Return') !== isset($m['to']) ? null
                : [['type' => $m['does'] === 'Return' ? 'bounce' : strtolower($m['does']), 'all' => $read['selector']]];
        }
        if (preg_match('/^(?:CARDNAME remembers it$|Other creatures not picked with CARDNAME )/', $said)) {
            return $said === 'CARDNAME remembers it' ? [['type' => 'keep_chosen']] : self::effects("{$said}.");
        }
        if (preg_match('/\bother\b/i', $said)) {
            return null;
        }
        if (str_contains($said, 'chosen this way')) {
            return self::sentenceEffects($said) ?? self::effects("{$said}.");
        }
        // `Draw cards equal to its power.`: of the chosen one, not of CARDNAME.
        $counts = (string) preg_replace("/\\b(?:its|(?:that|the chosen) (?:creature|permanent|card)'s) (?:total )?(power|toughness|mana value|toxic value)\\b/", 'the total $1 of the chosen creature', $said);
        if ($counts !== $said && ! preg_match('/\b(?:'.self::THE_CHOSEN.')\b/i', str_replace('the chosen creature', '', $counts))) {
            return self::effects("{$counts}.");
        }
        if (! preg_match('/\b(?:'.self::THE_CHOSEN.')\b/i', $said)) {
            return preg_match('/\b(?:the chosen|those|they|that)\b/i', $said) ? null : self::effects("{$said}.");
        }
        // `Return those cards to the battlefield.`: each of them, as it would be of a target.
        if (preg_match('/^You may cast it this turn(\. If that spell would be put into (?:your|a) graveyard, exile it instead)?$/', $said, $m)) {
            return [['type' => 'each_done', 'did' => 'did chosen {any}', 'effects' => [['type' => 'may_play', 'sameTarget' => true, 'lasts' => 'turn', 'cast' => true] + (isset($m[1]) ? ['after' => 'exile'] : [])]]];
        }
        if (preg_match('/^For each of (?:them|those \w+), (?=create a token that\'s a copy of (?:it|that \w+)$)/', $said, $m)) {
            $said = ucfirst(substr($said, strlen($m[0])));
        }
        if ($said === 'Their owners shuffle those cards into their libraries') {
            return [['type' => 'each_done', 'did' => 'did chosen {any}', 'effects' => [['type' => 'shuffle_in', 'sameTarget' => true]]]];
        }
        // Crush Underfoot: `It deals damage equal to its power to target creature.`, with a target of its own.
        if (preg_match('/^(?:It|That creature) (?=(?:deals damage equal to its power to|fights) .*\btarget\b)/', $said, $m)) {
            return self::fights('the chosen creature '.substr($said, strlen($m[0])));
        }
        if (($found = self::findingNamesakes($said)) !== null) {
            return $found;
        }
        $one = self::saidOfOne((string) preg_replace('/\bthe chosen (?=cards|creatures|permanents|lands)/i', 'those ', $said), true)
            ?? (string) preg_replace(['/^(?:'.self::THE_CHOSEN.') (?=gets?|gains?|deals|phases?|is )/i', '/\b(?:'.self::THE_CHOSEN.')\b/i'], ['That creature ', 'it'], $said);
        $does = self::doneToOne($one, 'Choose target creature you control') ?? self::doneToOne($one, 'Choose target creature card in a graveyard');
        if ($does === null && preg_match_all('/\bit\b/i', $one) === 1) {
            // `Put two loyalty counters on it for each planeswalker destroyed this way.`
            $aimed = self::effects((string) preg_replace('/\bit\b/i', 'target permanent', $one).'.');
            $does = count($aimed ?? []) !== 1 || ! isset($aimed[0]['target']) ? null : [['sameTarget' => true] + array_diff_key($aimed[0], ['target' => true])];
        }

        return $does === null ? null : [['type' => 'each_done', 'did' => 'did chosen {any}', 'effects' => $does]];
    }
}
