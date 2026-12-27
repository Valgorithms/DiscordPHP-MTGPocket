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
 * Reads what happens unless another player does something about it: `Each
 * opponent loses 3 life unless they sacrifice a creature or discard a card.`,
 * `Draw a card unless target opponent pays 3 life.`, `Return target creature
 * to its owner's hand unless its controller pays {2}.`
 *
 * It is the effect `unless`: `else`, what happens if nobody does, `ways`, what
 * can be done about it (each a cost as {@see CostText} reads it, asked for one
 * after another), and who is asked: the player who is its `target`, the
 * `controller` of what is, `each` of several players on their own, or `any` of
 * them for all. What happens is said of that player or that target, as
 * `sameTarget`. See {@see Unless}.
 *
 * What `you` can do about it is an `optional_cost`; see CostText.
 *
 * @since 0.8.0
 */
trait UnlessText
{
    /** What happens, who can do something about it, and what. */
    private const string UNLESS_PAYS = "/^(?<does>[^.\"]+) unless (?<who>they|that player|that opponent|target opponent|target player|any opponent|an opponent|any player|a player|defending player|(?:its|that (?:\\w+|spell or ability)'s) controller) (?<pays>(?:pays?|discards?|sacrifices?|returns?|exiles?|mills?|has|have|collects?|blights?|waterbends?|loses?) [^.\"]+)$/";

    /** Who is asked, by the words for them, when what happens does not say it first. */
    private const array UNLESS_WHO = [
        'target opponent' => ['target' => 'opponent'],
        'target player' => ['target' => 'player'],
        'any opponent' => ['any' => 'opponent'],
        'an opponent' => ['any' => 'opponent'],
        'defending player' => ['any' => 'opponent'],
        'any player' => ['any' => 'player'],
        'a player' => ['any' => 'player'],
    ];

    /**
     * What follows if they do pay, or don't: `Counter target spell unless its
     * controller pays {2}. If they do, surveil 2.`
     *
     * @param string $text
     *
     * @return array[]|null
     */
    private static function unlessThen(string $text): ?array
    {
        if (! preg_match('/^(?<unless>[^."]+ unless [^."]+)\. If (?:they|that player|its controller) (?<not>do|does|don\'t|doesn\'t), (?<then>[^"]+)$/s', $text, $m)
            || ($unless = self::unlessPaid($m['unless'], true)) === null || count($unless) !== 1 || $unless[0]['type'] !== 'unless'
            || ($then = self::effects(ucfirst($m['then']))) === null || self::aimless($then) || self::targetKindsIn($then)) {
            return null;
        }
        $part = str_ends_with($m['not'], "n't") ? 'else' : 'paid';
        $unless[0][$part] = [...$unless[0][$part] ?? [], ...$then];

        return $unless;
    }

    /**
     * @param string $sentence
     * @param bool   $asked    Whether its controller is always asked, since something follows.
     *
     * @return array[]|null
     */
    private static function unlessPaid(string $sentence, bool $asked = false): ?array
    {
        if (($read = self::unlessOfEach($sentence)) !== null) {
            return $read;
        }
        // `for each blight counter on CARDNAME, each opponent loses 4 life unless …`
        if (preg_match('/^(?:Then )?for each ([^,]+), ([^,]+ unless .+)$/i', $sentence, $m)) {
            $rounds = self::numberOf($m[1]);
            $each = $rounds === null ? null : self::unlessPaid(ucfirst($m[2]), $asked);

            return count($each ?? []) !== 1 || ! isset($each[0]['each']) ? null : [['rounds' => $rounds] + $each[0]];
        }
        if (! preg_match(self::UNLESS_PAYS, $sentence, $m) || ($ways = self::waysToPay($m['pays'])) === null) {
            return null;
        }
        $unless = fn (array $who, array $else): array => [['type' => 'unless'] + $who + ['text' => ucfirst($sentence), 'ways' => $ways, 'else' => $else]];
        // `Counter target spell an opponent controls unless they pay {1}.`
        $who = $m['who'] === 'they' && preg_match('/^Counter (?:up to one )?target /', $m['does']) ? 'its controller' : $m['who'];
        if (isset(self::UNLESS_WHO[$who])) {
            $else = self::effects(ucfirst($m['does']).'.');

            // Two targets would have to be told apart.
            return $else === null || array_column($else, 'target') !== [] || self::aimless($else) ? null : $unless(self::UNLESS_WHO[$who], $else);
        }
        if (str_ends_with($who, 'controller')) {
            $else = self::effects(ucfirst($m['does']).'.');
            if ($else === null || count($else) !== 1 || ! isset($else[0]['target']) || isset($else[0]['distinctTargets']) || self::isAboutPlayer($else[0]['target'])) {
                return null;
            }
            // Mana for a counterspell is asked for as it would counter; see SpellEffects::effectCounter().
            if (! $asked && $else[0]['type'] === 'counter' && count($ways) === 1 && $ways[0]['mana'] !== '' && $ways[0]['items'] === []) {
                return [$else[0] + ['unless' => $ways[0]['mana']]];
            }

            return $unless(['target' => $else[0]['target'], 'whose' => 'controller'], [['sameTarget' => true] + array_diff_key($else[0], ['target' => true])]);
        }
        // `Each opponent loses 3 life`, `CARDNAME deals 5 damage to target opponent`: said of one player.
        if (preg_match_all('/\b(each|target) (opponent|player)\b/i', $m['does'], $said, PREG_SET_ORDER) !== 1 || preg_match('/ and |, /', $m['does'])) {
            return null;
        }
        $else = self::effects(ucfirst((string) preg_replace('/\b(?:each|target) (?:opponent|player)\b/i', 'target player', $m['does'])).'.');
        if ($else === null || count($else) !== 1 || ($else[0]['target'] ?? null) !== 'player') {
            return null;
        }

        return $unless([strtolower($said[0][1]) => $said[0][2]], [['sameTarget' => true] + array_diff_key($else[0], ['target' => true])]);
    }

    /** What is paid, said as one amount: `{2} plus an additional {1} for each Faerie you control`, `twice {X}`. */
    private static function sayingWhatIsPaid(string $sentence): string
    {
        return str_contains($sentence, ' unless ') ? (string) preg_replace([
            '/ pays \{(\d+)\} plus an additional \{1\} for each /',
            '/ pays \{(\d+)\} plus an additional \{2\} for each /',
            '/ pays mana equal to /',
            '/ pays twice \{X\}/',
            '/ has CARDNAME deal damage to them equal to (?:its|his|her|their) power\b/',
        ], [
            ' pays {X}, where X is $1 plus the number of ',
            ' pays {X}, where X is $1 plus twice the number of ',
            ' pays {X}, where X is ',
            ' pays {X}{X}',
            " has CARDNAME deal damage to them equal to CARDNAME's power",
        ], $sentence) : $sentence;
    }

    /**
     * `For each creature, its controller sacrifices it unless they pay X life.`,
     * `For each spell and ability your opponents control, counter it unless its
     * controller pays {4}.`: about each of them on its own.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function unlessOfEach(string $sentence): ?array
    {
        if (! preg_match("/^For each (?<what>[^,.]+), (?<does>[^,.]+) unless (?<who>they|that player|its controller|any player) (?<pays>pays? [^,.]+)$/", $sentence, $m) || ($ways = self::waysToPay($m['pays'])) === null) {
            return null;
        }
        $stack = ['spell your opponents control' => 'spell{opp}', 'spell and ability your opponents control' => 'onstack{opp}'][$m['what']] ?? null;
        $over = $stack ?? self::whatFits($m['what']);
        $else = $m['does'] === 'its controller sacrifices it' ? [['type' => 'sacrifice', 'target' => 'permanent']]
            : self::sentenceEffects(ucfirst((string) preg_replace('/\b(?:it|that \w+)\b/', $stack === null ? 'target permanent' : 'target spell', $m['does'])));
        if ($over === null || $else === null || count($else) !== 1 || ! isset($else[0]['target'])) {
            return null;
        }

        return [['type' => 'unless', 'over' => $over, ($m['who'] === 'any player' ? 'any' : 'whose') => $m['who'] === 'any player' ? 'player' : 'controller',
            'text' => ucfirst($sentence), 'ways' => $ways, 'else' => [['sameTarget' => true] + array_diff_key($else[0], ['target' => true])]]];
    }

    /**
     * What a trigger does unless someone pays, when it is about what the event
     * is about: `Whenever another creature you own dies, return it to your hand
     * unless target opponent pays 3 life.` Who `that player` is, the event says.
     *
     * @param string   $event The line up to its first comma.
     * @param string   $text  What follows.
     * @param \Closure $read  Reads what happens as this trigger would.
     *
     * @return array[]|null
     */
    private static function unlessInEvent(string $event, string $text, \Closure $read): ?array
    {
        // `Whenever an opponent casts a sorcery spell, they may pay {2}. If they don't, you may copy that spell.`
        if (preg_match('/\b(?:an|each) opponent\b/', $event) && preg_match("/^(?:they|that player|any opponent) may (?<does>[^.]+)\. If (?:they|that player|the player) (?<not>don't|doesn't|do|does), (?<then>[^\"]+)$/", $text, $m) && ! preg_match('/\bIf (?:they|that player|the player) do/', $m['then'])) {
            $offer = self::offered("Any opponent may {$m['does']}.");
            $then = $offer === null ? null : $read($m['then']);
            $part = str_ends_with($m['not'], "n't") ? 'else' : 'paid';

            return $then === null || count($offer) !== 1 || array_column($then, 'target') !== [] ? null : [['text' => rtrim(ucfirst($text), '.'), $part => $then] + $offer[0]];
        }
        if (! preg_match(str_replace('$/', '\.$/', self::UNLESS_PAYS), $text, $m) || preg_match('/\b(?:opponent|player|target)\b/', $m['does']) || preg_match('/^counter (?!.* or pays ).* pays? (?:\{\w+\})+\.$/', $text)) {
            return null;
        }
        $who = isset(self::UNLESS_WHO[$m['who']]) ? $m['who'] : (preg_match('/\b(?:an|each) opponent\b/', $event) ? 'an opponent' : null);
        $unless = $who === null ? null : self::effects("Draw a card unless {$who} {$m['pays']}.");
        $else = array_column($unless ?? [], 'type') === ['unless'] ? $read("{$m['does']}.") : null;

        return $else === null || count($else) !== 1 || array_column($else, 'target') !== [] ? null : [['text' => ucfirst(substr($text, 0, -1)), 'else' => $else] + $unless[0]];
    }

    /**
     * What `they` can do about it, each way on its own: `sacrifices a nonland
     * permanent of their choice or discards a card`.
     *
     * @param string $pays
     *
     * @return array<int, array{text: string, mana: string, items: array[], then?: array[]}>|null
     */
    private static function waysToPay(string $pays): ?array
    {
        $ways = [];
        foreach (preg_split('/ or (?=(?:pay|discard|sacrifice|return|exile|mill|tap|collect|blight|waterbend)s? )/', $pays) as $way) {
            // `has CARDNAME deal 3 damage to them`: something done to them, not a cost.
            if (preg_match('/^ha(?:s|ve) CARDNAME deal (\d+) damage to them$/', $way, $m)) {
                $ways[] = ['text' => "have CARDNAME deal {$m[1]} damage to you", 'mana' => '', 'items' => [], 'then' => [['type' => 'damage', 'amount' => (int) $m[1]]]];

                continue;
            }
            // `has you draw a card`: `you` is not who is asked.
            if (preg_match('/^ha(?:s|ve) you draw (a card|\d+ cards)$/', $way, $m)) {
                $ways[] = ['text' => "have an opponent draw {$m[1]}", 'mana' => '', 'items' => [], 'then' => [['type' => 'draw', 'amount' => max(1, (int) $m[1]), 'yourself' => true]]];

                continue;
            }
            // `gets five poison counters`, as {@see OutcomeText} says it.
            if (preg_match('/^loses (\d+) life$/', $way, $m) && ($n = (int) $m[1] - self::POISON) > 0) {
                $ways[] = ['text' => "get {$n} poison counters", 'mana' => '', 'items' => [], 'then' => [['type' => 'poison', 'amount' => $n]]];

                continue;
            }
            $way = (string) preg_replace(['/^(pay|discard|sacrifice|return|exile|mill|tap|collect|blight|waterbend)s /', '/ of their choice\b/', '/ (?:that )?they control\b/', '/\btheir\b/'], ['$1 ', '', ' you control', 'your'], $way);
            // `pays X life`: the X of the spell; see Unless.
            $cost = $way === 'pay X life' ? ['mana' => '', 'items' => [['do' => 'life', 'n' => 'X', 'text' => 'pay X life']]] : self::costOf($way, str_contains($way, '{X}'));
            if ($cost === null) {
                return null;
            }
            $ways[] = ['text' => $way] + $cost;
        }

        return $ways;
    }
}
