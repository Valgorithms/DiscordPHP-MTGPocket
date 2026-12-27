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
 * Reads what spells and cards that are no permanents are given: `Creature
 * spells you cast have convoke.`, `Each instant and sorcery card in your
 * graveyard has flashback. The flashback cost is equal to its mana cost.`,
 * `The next spell you cast this turn can't be countered.`, `Target instant or
 * sorcery card in your graveyard gains flashback until end of turn.`
 *
 * Whatever a card can say itself it can be given: it is a line of text that
 * {@see Endowing} puts on the card, so nothing else has to know where it came
 * from. A cost that depends on the card is `#COST`, its mana cost.
 *
 * A rule is what {@see self::ENDOWS} starts, as JSON: `what` it is about, as a
 * selector; `in` which zones, or none for wherever a spell is cast from;
 * whether it is only for the `first` spell each turn, or the `next` one; and
 * the `lines`.
 *
 * @since 0.8.0
 */
trait EndowText
{
    /** What a keyword starts with that is a rule about what cards are given, as JSON. */
    public const string ENDOWS = 'endows ';

    /** Stands for the mana value of the card that is given a line. */
    public const string ITS_VALUE = '{MV}';

    /** Stands for a card that has none of its abilities. */
    public const string SILENT = '#SILENT';

    /** Unread lines worth a look. */
    private const string ENDOWING = '/^Cards in graveyards lose all abilities\\.$|^Of [^:]+ cards(?: you own)? that aren\'t on the battlefield: they |^You may pay (?:\{\w+\})+ rather than pay the mana cost for .*spells you cast(?:, where X is that spell\'s mana value)?\.$|^You may collect evidence \d+ rather than pay the mana cost for spells you cast\.$|\b(?:spells? you (?:cast|control)|cards? (?:in (?:your|each player\'s) (?:hand|graveyard)|you own))\b.* (?:ha(?:s|ve)|can be cast as though it had flash|can be cast without paying its mana cost) ?/im';

    /**
     * A line that says for good what cards are given, as a made-up keyword the card has.
     *
     * @param string $line
     *
     * @return string
     */
    private static function withoutEndowing(string $line): string
    {
        // `You may pay {0} rather than pay the mana cost for Zombie creature spells you cast.`
        $line = (string) preg_replace("/^You may pay \\{X\\} (rather than pay the mana cost for .+ you cast), where X is that spell's mana value\\.$/", 'You may pay '.self::ITS_VALUE.' $1.', $line);
        if (preg_match('/^You may ((?:pay (?:\{\w+\})+|collect evidence \d+)) rather than pay the mana cost for ((?:[\w ]+ )?spells) you cast\.$/', $line, $m) && ($rule = self::endows(ucfirst($m[2]).' you cast have flash')) !== null) {
            $rule['lines'] = ["You may {$m[1]} rather than pay CARDNAME's mana cost."];

            return 'CARDNAME has '.self::swapRule([self::ENDOWS.json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)], fn (string $name) => $name, $line).'.';
        }
        // `Of creature cards you own that aren't on the battlefield: they are the chosen type.`: what they become, as a permanent would.
        if (preg_match('/^Of (.+?) cards(?:( you own)? that aren\'t on the battlefield| in your (?<grave>graveyard)): they (?<are>are .+)\.$/i', $line, $m)) {
            $what = $m[1] === 'all' ? 'any' : self::endowedKinds($m[1], fn (string $words) => self::whatFits($words, false));
            $becomes = self::alone("Creatures you control {$m['are']}.", 'enchantment');
            $changes = $becomes->unsupported === [] && count($becomes->anthem) === 1 ? $becomes->anthem[0]['keywords'] : [];
            if ($what === null || count($changes) !== 1 || ! str_starts_with($changes[0], self::BECOMES)) {
                return $line;
            }
            $rule = ['what' => "{{$what}}", 'in' => $m['grave'] !== '' ? ['graveyard'] : ['hand', 'graveyard', 'exile', 'library', 'command'], 'lines' => $changes] + ($m[2] === '' && $m['grave'] === '' ? ['all' => true] : []);

            return 'CARDNAME has '.self::swapRule([self::ENDOWS.json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)], fn (string $name) => $name, $line).'.';
        }
        if (! preg_match(self::ENDOWING, $line)) {
            return $line;
        }
        // Yixlid Jailer.
        if ($line === 'Cards in graveyards lose all abilities.') {
            $rule = ['what' => '{any}', 'in' => ['graveyard'], 'lines' => [self::SILENT], 'all' => true];

            return 'CARDNAME has '.self::swapRule([self::ENDOWS.json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)], fn (string $name) => $name, $line).'.';
        }
        $line = self::sayingItsCost($line);
        $line = (string) preg_replace('/^((?:[A-Z][^.:]*? — )?)During your turn, /u', "\$1As long as it's your turn, ", $line);

        return (string) preg_replace_callback('/^(?<before>(?:[A-Z][^.:]*? — )?(?:As long as [^.]+?, )?)(?<rule>[^:•]+)\.$/u', function (array $m): string {
            $rule = self::endows($m['rule']);

            return $rule === null || isset($rule['next']) ? $m[0]
                : $m['before'].'CARDNAME has '.self::swapRule([self::ENDOWS.json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)], fn (string $name) => $name, $m[0]).'.';
        }, $line);
    }

    /** `gains flashback until end of turn. The flashback cost is equal to its mana cost.`, in one sentence. */
    private static function sayingItsCost(string $text): string
    {
        return ! str_contains($text, ' cost is equal to ') ? $text : (string) preg_replace(
            "/ (gains?|has|have) (\\w+)( until end of turn|)\\. (?:The|Its) \\2 cost is equal to (?:its|their|that card's|the card's|that spell's) mana cost( plus exile \\w+ other cards from your graveyard| reduced by \\{\\d\\})?\\./",
            ' $1 $2 equal to its mana cost$4$3.',
            $text
        );
    }

    /**
     * What a sentence gives to which spells or cards.
     *
     * @param string $said Without its period.
     *
     * @return array{what: string, lines: string[], in?: string[], first?: bool, next?: bool, lacks?: string}|null
     */
    private static function endows(string $said): ?array
    {
        if (preg_match('/^(?:(?<which>The (?:first|next)|Each) )?(?<what>.*?) ?spells? you (?:cast|control)(?: from (?<from>your hand|exile|your graveyard))?(?<each> each turn)?(?<limit> (?:with|that) .+?)? (?<gets>(?:has|have) .+|costs? \{\w+\} less to cast(?: and .+)?|can\'t be countered|can be cast as though it had flash|can be cast without paying its mana cost)$/i', $said, $m)) {
            $which = strtolower($m['which'] ?? '');
            $rule = match (true) {
                $which === 'the first' => ['first' => true],
                $which === 'the next' => ['next' => true],
                default => [],
            };
            if (($which === 'the first') !== ($m['each'] !== '') || $which === 'the first' && $m['from'] !== '') {
                return null;
            }
            $what = self::endowedKinds($m['what'], fn (string $words) => self::spellsNamed($words, $m['limit']));
            $rule += $m['from'] === '' ? [] : ['in' => [['your hand' => 'hand', 'exile' => 'exile', 'your graveyard' => 'graveyard'][strtolower($m['from'])]]];
        } elseif (preg_match('/^(?:Each )?(?<what>.+?) cards? (?:in (?:your|(?<every>each player\'s)) (?<in>hand|graveyard)|you own (?:that isn\'t|that aren\'t) on the battlefield)(?<limit> that(?:\'s| is| are) .+?)?(?: without (?<lacks>\w+))? (?<gets>(?:has|have) .+)$/i', $said, $m)) {
            $rule = ($m['every'] === '' ? [] : ['all' => true]) + ($m['lacks'] === '' ? [] : ['lacks' => $m['lacks']]) + ['in' => $m['in'] === '' ? ['hand', 'graveyard', 'exile', 'library', 'command'] : [$m['in']]];
            // `Artifact cards and red creature cards in your hand`
            $what = self::endowedKinds(preg_replace('/ cards?(?= and )/', '', $m['what']), fn (string $words) => self::whatFits($words, false));
        } else {
            return null;
        }
        // What a card would be cast face down as is not known before it is.
        $lines = $what === null || str_contains($what, 'facedown') ? null : self::endowedLines($m['gets']);

        return $lines === null ? null : ['what' => $what === 'any' ? '{any}' : "{{$what}}"] + $rule + ['lines' => $lines];
    }

    /**
     * `instant and sorcery`, `Merfolk and Druid`, `Artifact and red creature`: any of them.
     *
     * @param string                     $words
     * @param \Closure(string): ?string $read
     *
     * @return string|null
     */
    private static function endowedKinds(string $words, \Closure $read): ?string
    {
        $words = (string) preg_replace_callback('/^(?:Instant|Sorcery|Creature|Artifact|Enchantment|Planeswalker|Land|Permanent|Noncreature|Nonartifact|Nonland|Legendary|White|Blue|Black|Red|Green|Colorless|Multicolored)\b/', fn (array $m) => lcfirst($m[0]), $words);
        if (($whole = $read(str_replace(' and ', ' or ', $words))) !== null) {
            return $whole;
        }
        // `red or green instant or sorcery`
        if (preg_match('/^((?:white|blue|black|red|green) or (?:white|blue|black|red|green)) (.+)$/', $words, $m) && ($color = $read("{$m[1]} permanent") ?? $read($m[1])) !== null && ($kind = $read($m[2])) !== null) {
            return "{$color}&{$kind}";
        }
        $kinds = array_map($read, explode(' and ', $words));

        // One that is two things at once would have to be told apart from the next.
        return in_array(null, $kinds, true) || count($kinds) > 1 && str_contains(implode('', $kinds), '&') && str_contains(implode('', $kinds), '|') ? null : implode('|', $kinds);
    }

    /**
     * What is given, a line of text for each.
     *
     * @param string $gets
     *
     * @return string[]|null Null when a card could not say that.
     */
    private static function endowedLines(string $gets): ?array
    {
        if (preg_match('/^costs? (\{\w+\}) less to cast$/', $gets, $m)) {
            return ["This spell costs {$m[1]} less to cast."];
        }
        // `costs {2} less to cast and can be cast as though it had flash`
        if (preg_match('/^(costs? \{\w+\} less to cast) and (.+)$/', $gets, $m)) {
            return ($more = self::endowedLines($m[2])) === null ? null : [...self::endowedLines($m[1]), ...$more];
        }
        if ($gets === "can't be countered") {
            return ["This spell can't be countered."];
        }
        if ($gets === 'can be cast without paying its mana cost') {
            return ["You may pay {0} rather than pay this spell's mana cost."];
        }
        if ($gets === 'can be cast as though it had flash') {
            return ['Flash'];
        }
        $lines = [];
        foreach (preg_split('/,? and (?=[a-z"])|, (?=[a-z"])/', (string) preg_replace('/^(?:has|have|gains?) /', '', $gets)) as $one) {
            $line = match (true) {
                // Read on its own already; see QuotedText.
                (bool) preg_match('/^'.self::QUOTED.'$/', $one) => "={$one}",
                (bool) preg_match('/^(\w+) equal to its mana cost(?: plus (exile \w+ other cards from your graveyard))?$/', $one, $m) => ucfirst($m[1]).(isset($m[2]) ? '—#COST, '.ucfirst($m[2]).'.' : ' #COST'),
                // `foretell equal to its mana cost reduced by {2}`
                (bool) preg_match('/^(\w+) equal to its mana cost reduced by \{(\d)\}$/', $one, $m) => ucfirst($m[1])." #COST-{$m[2]}",
                default => ucfirst($one),
            };
            if ($line[0] !== '=' && ! self::couldSay($line)) {
                return null;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    /** Whether some card with this line would be read. */
    private static function couldSay(string $line): bool
    {
        foreach (['sorcery', 'creature', 'land'] as $type) {
            if (self::isRead((string) preg_replace('/#COST(?:-\d)?/', '{2}', $line), $type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What is given for a while: to the next spell this turn, or to cards in a graveyard.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function endowsNow(string $sentence): ?array
    {
        // `Whenever you cast an instant spell from your hand, that spell gains rebound.`: for as long as it is that spell.
        if (preg_match('/^that spell (gains .+)$/i', $sentence, $m)) {
            return ($lines = self::endowedLines($m[1])) === null ? null
                : [['type' => 'endow', 'entering' => true, 'lines' => $lines] + array_filter(['keywords' => self::keywordList((string) preg_replace('/^gains /i', '', $m[1]))])];
        }
        if (preg_match('/^(The next (?:.+ )?spell you cast) this turn (.+)$/i', $sentence, $m)) {
            // `{X} less`: what X is, the ability says; see AmountText::withStandIn().
            return ($rule = self::endows(ucfirst("{$m[1]} {$m[2]}"))) === null ? null : [['type' => 'endow_next', 'rule' => $rule]];
        }
        if (preg_match('/^(?<whose>target|up to one target|each) (?<what>.+?) cards? in your graveyard (?<gets>gains? [^.]+?) until end of turn$/i', $sentence, $m)
            || preg_match('/^Until end of turn, (?<whose>target|up to one target|each) (?<what>.+?) cards? in your graveyard (?<gets>gains? [^.]+)$/i', $sentence, $m)) {
            if (($lines = self::endowedLines($m['gets'])) === null) {
                return null;
            }
            if (strtolower($m['whose']) === 'each') {
                $what = self::endowedKinds($m['what'], fn (string $words) => self::whatFits($words, false));

                return $what === null ? null : [['type' => 'endow', 'cards' => "{{$what}}", 'lines' => $lines]];
            }
            $found = self::effects("Exile {$m['whose']} {$m['what']} card from your graveyard.");

            return array_column($found ?? [], 'type') !== ['exile'] || ! isset($found[0]['target']) ? null : [['type' => 'endow', 'target' => $found[0]['target'], 'lines' => $lines]];
        }

        return null;
    }
}
