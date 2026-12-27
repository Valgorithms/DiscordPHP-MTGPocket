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
 * Reads which name an object has, as a part of a description: `creatures with
 * the same name as that creature`, `spells with the chosen name`, `a card
 * named CARDNAME`, `a permanent that doesn't have the same name as a token
 * you control`.
 *
 * A name is asked for by its number (see {@see Selector::nameNumber()}), in
 * the term `called_is_#…`, whose count says whose name it is: `that named`
 * for what a trigger is about, `target named`, `self named`, `names chosen`
 * for the name chosen for the card, or the names of everything in
 * `names board you {token}`, `names grave you {any}`, `names exile with {any}`
 * (and `names another board …`, without the one that is asked about).
 *
 * @since 0.8.0
 */
final class NameText
{
    /** A name written out: `Hammer of Nazahn`, `Jiang Yanggu`. */
    private const string NAME = "[A-Z][\\w'’-]*(?:,? (?:(?:of|the|from|to|in|a) )*[A-Z][\\w'’-]*)*";

    /**
     * What a text that follows the name of some objects says about theirs.
     *
     * @param string $text
     *
     * @return array{0: string[], 1: int, 2: bool}|null As for {@see ObjectText::limit()}.
     */
    public static function limit(string $text): ?array
    {
        if (preg_match('/^ (not )?named ('.self::NAME.')(?![\w\'-])/u', $text, $m)) {
            $term = $m[2] === 'CARDNAME' ? Selector::counted('called_is', 'self named') : "named:{$m[2]}";

            return [[$m[1] === '' ? $term : "not:{$term}"], strlen($m[0]), false];
        }
        if (preg_match('/^ with (?:the chosen name|(?:a|the) name chosen for CARDNAME|(that name))(?![\w\'-])/', $text, $m)) {
            return [[Selector::counted('called_is', isset($m[1]) ? 'that named' : 'names chosen')], strlen($m[0]), false];
        }
        if (! preg_match("/^ (?:with|that (?:has|have)|(that (?:doesn't|don't) have)) the same name as (.+)/", $text, $m) || ($whose = self::whose($m[2])) === null) {
            return null;
        }
        [$terms, $length] = $whose;
        if (($m[1] ?? '') !== '') {
            $terms = array_map(fn (string $term) => "not:{$term}", $terms);
        }

        return [$terms, strlen($m[0]) - strlen($m[2]) + $length, false];
    }

    /**
     * `choose a nonland card name`: the effect `choose_name`, with what the card may be.
     *
     * @param string $text
     *
     * @return array{type: string, filter: string}|null
     */
    public static function chosen(string $text): ?array
    {
        if (! preg_match('/^(?<who>target player chooses|choose) (?:an?|any) (?<kind>.*?)card name(?<but> other than a basic land card name)?$/i', $text, $m)) {
            return null;
        }
        $terms = ($m['but'] ?? '') === '' ? [] : ['not:basic_land'];
        foreach (array_filter(preg_split('/,? /', $m['kind'])) as $word) {
            if (! preg_match('/^(non)?(land|creature|artifact|enchantment|planeswalker|basic|legendary)$/', $word, $n)) {
                return null;
            }
            $terms[] = ($n[1] === '' ? '' : 'not:').$n[2];
        }

        return ['type' => 'choose_name', 'filter' => $terms === [] ? 'any' : implode('&', $terms)] + (strtolower($m['who']) === 'choose' ? [] : ['target' => 'player']);
    }

    /**
     * What happens to every card with a name in some of a player's zones:
     * `Search target player's graveyard, hand, and library for all cards
     * with that name and exile them.`, `That player reveals their hand and
     * discards all cards with that name.` The effect `named_cards` takes the
     * chosen name (`chosen`), or that of its target.
     *
     * @param string                $text    Without its period.
     * @param array<string, string> $targets Target kinds by what cards call them.
     *
     * @return array|null
     */
    public static function namedCards(string $text, array $targets): ?array
    {
        $who = "target (?:opponent|player)|its (?:owner|controller)|that (?:player|spell's controller|creature's controller)";
        $cards = '(?<many>any number of|all|each|an?|up to \w+) cards?(?: from it)? with (?<name>that name|the chosen name|the same name(?: as (?:that (?:card|spell|creature|permanent|land|artifact|enchantment)|it))?)';
        if (preg_match("/^search (?:(?<who>{$who})'s (?<zones>graveyard, hand, and library|library)|the graveyard, hand, and library of (?<whose>{$who})) for {$cards}(?:,? and exile them|, exile (?:them|those cards))(?:, then that player shuffles)?$/i", $text, $m)) {
            $found = ['do' => 'exile', 'from' => ($m['zones'] ?? '') === 'library' ? ['library'] : ['graveyard', 'hand', 'library']];
        } elseif (preg_match("/^(?:then )?(?<who>{$who}) (?:reveals their hand and )?(?<do>discards|exiles) {$cards}(?: from their hand(?<also> and graveyard)?)?$/i", $text, $m)) {
            $found = ['do' => $m['do'] === 'exiles' ? 'exile' : 'discard', 'from' => isset($m['also']) ? ['graveyard', 'hand'] : ['hand']];
            if (isset($m['also']) && $found['do'] === 'discard') {
                return null;
            }
        } else {
            return null;
        }
        $who = strtolower(($m['who'] ?? '') !== '' ? $m['who'] : $m['whose']);
        $many = match (true) {
            in_array($m['many'], ['any number of', 'all', 'each'], true) => null,
            in_array($m['many'], ['a', 'an'], true) => 1,
            default => TextParser::amount(substr($m['many'], 6)),
        };
        if ($many !== null && ! is_int($many)) {
            return null;
        }

        return ['type' => 'named_cards'] + $found + ($many === null ? [] : ['count' => $many])
            + (str_ends_with($m['name'], ' name') && ! str_starts_with($m['name'], 'the same') ? ['chosen' => true] : [])
            + (str_starts_with($who, 'target ') ? ['target' => $targets[$who]] : ['sameTarget' => true] + ['owner' => str_ends_with($who, 'owner')]);
    }

    /**
     * Whose name it is, at the start of a text.
     *
     * @param string $text Such as `that creature get -3/-3` or `a card in your graveyard`.
     *
     * @return array{0: string[], 1: int}|null Terms, and how much of the text says it.
     */
    public static function whose(string $text): ?array
    {
        $called = fn (string $count): string => Selector::counted('called_is', $count);
        if (preg_match('/^(THE (?:OTHER )?TARGET(?: OF ITS CONTROLLER)?|CARDNAME|the targeted card|(?:that|this) (?:card|spell|creature|permanent|artifact|enchantment|land|token|planeswalker)|it)(?![\w\'-])/', $text, $m)) {
            if (str_starts_with($m[1], 'THE ')) {
                return [[
                    $called('target named'),
                    ...str_contains($m[1], ' OTHER ') ? ['not:'.Selector::counted('id_is', 'target id')] : [],
                    ...str_ends_with($m[1], ' CONTROLLER') ? [Selector::counted('seat_is', 'target seat')] : [],
                ], strlen($m[0])];
            }

            return [[$called(['CARDNAME' => 'self named', 'the targeted card' => 'target named'][$m[1]] ?? 'event named')], strlen($m[0])];
        }
        // Grim Reminder: what the search before has set aside. Tibalt's Trickery: what was countered before.
        if (preg_match('/^the (found card|countered spell)(?![\w\'-])/', $text, $m)) {
            return [[$called('names did '.($m[1] === 'found card' ? 'found' : 'foiled').' {any}')], strlen($m[0])];
        }
        // Winnowing: each compared to what was chosen of the same player.
        if (preg_match('/^the chosen creature they control(?![\w\'-])/', $text, $m)) {
            return [[$called('names did chosen theirs')], strlen($m[0])];
        }
        // `with the same name as equipped creature`, `… as the sacrificed creature`
        if (preg_match('/^(?:(?:enchanted|equipped)|(the sacrificed)) (?:creature|permanent|artifact|land|enchantment)(?![\w\'-])/', $text, $m)) {
            return [[$called(isset($m[1]) ? 'sacrificed named' : 'host named')], strlen($m[0])];
        }
        if (preg_match('/^(?:the exiled card|(?:a|one of the) cards? exiled with (?:CARDNAME|it))(?![\w\'-])/', $text, $m)) {
            return [[$called('names exile with {any}')], strlen($m[0])];
        }
        if (preg_match('/^the card you discarded(?![\w\'-])/', $text, $m)) {
            return [[$called('names did discarded:you {any}')], strlen($m[0])];
        }
        if (preg_match('/^a spell (?:that was )?cast this turn(?![\w\'-])/', $text, $m)) {
            return [[$called('names cast any {any}')], strlen($m[0])];
        }
        // Crown of Convergence.
        if (preg_match('/^the top card of your library(?![\w\'-])/', $text, $m)) {
            return [[$called('names top you {any}')], strlen($m[0])];
        }
        // `a card in your graveyard`: any at all.
        $any = fn (string $words): ?array => preg_match('/^card(?= in )/', $words) ? ['selector' => 'any', 'noun' => 'card', 'rest' => substr($words, 4)] : null;
        if (! preg_match('/^(an?|another) (.+)/', $text, $m) || ($read = $any($m[2]) ?? ObjectText::read($m[2])) === null || str_contains($read['selector'], '_#')) {
            return null;
        }
        $end = $read['noun'] === 'card'
            ? '/^ in (?<who>your graveyard|an opponent\'s graveyard|a graveyard|exile)(?![\w\'-])/'
            : '/^(?: (?<who>you control|an opponent controls|your opponents control|on the battlefield))?(?![\w\'-])/';
        if ($read['noun'] === 'spell' || ! preg_match($end, $read['rest'], $n) || ($n['who'] ?? '') === 'exile') {
            return null;
        }
        // `that doesn't have the same name as another permanent you control`: other than the one that is asked about.
        $another = $m[1] === 'another' ? 'another ' : '';
        $count = $another.match ($n['who'] ?? '') {
            'your graveyard' => 'grave you',
            'a graveyard' => 'grave all',
            'an opponent\'s graveyard' => 'grave opp',
            'you control' => 'board you',
            'an opponent controls', 'your opponents control' => 'board opp',
            default => 'board all',
        };

        return [[$called("names {$count} {{$read['selector']}}")], strlen($text) - strlen($read['rest']) + strlen($n[0])];
    }

    /**
     * `Destroy target creature and all other creatures with the same name as
     * that creature.` as two sentences, the second about the first's target.
     *
     * @param string $line
     *
     * @return string
     */
    public static function withoutTwins(string $line): string
    {
        $all = '(?<all>all|each)(?<other>(?: other)?) (?<twins>[^.,]+?)';
        // `target creature and each other creature that shares a color with it`: radiance, and whatever else is alike.
        $that = '(?: with the same name as that (?:creature|permanent|card|artifact|enchantment|land)|(?<alike> that shares? (?:an?|at least one) (?:'.AlikeText::WHAT.') with) it|(?<ruled> with the same controller))';
        // `all other creatures that player controls`, `its controller controls`: of the target's.
        $twins = function (array $m): string {
            $what = (string) preg_replace('/ (?:that player|its controller) controls$/', '', $m['twins'], -1, $theirs);

            return ($m['all'] === 'each' ? 'each ' : 'all ').$what.match (true) {
                ($m['alike'] ?? '') !== '' => $m['alike'],
                ($m['ruled'] ?? '') !== '' => "{$m['ruled']} as",
                default => ' with the same name as',
            }.' THE '.($m['other'] === '' ? '' : 'OTHER ').'TARGET'.($theirs > 0 ? ' OF ITS CONTROLLER' : '');
        };
        // `Whenever an opponent casts a spell with the same name as a card in their graveyard, …`
        $line = (string) preg_replace('/\b(an opponent casts [^.,]*? as a card in) their graveyard/', '$1 an opponent\'s graveyard', $line);
        // `CARDNAME and each other creature with the same name as it get +3/+3 until end of turn.`
        $line = (string) preg_replace('/(?<=^|: |, |\. )CARDNAME and each other ([^.,]+?) with the same name as (?:it|CARDNAME) get (?=[+-])([^.]+)\./', 'CARDNAME gets $2. Each other $1 with the same name as CARDNAME gets $2.', $line);

        // `Whenever a creature enters, destroy all other creatures that share a color with it.`: other than that one.
        $line = (string) preg_replace('/(?<=^When|^Whenever)( (?!CARDNAME\b)[^.]*?, [^.]*?\b(?:all|each) )other ((?:[\w-]+ )+?that shares? [\w ]+? with )(?:it|that creature)\b/', '$1$2THE OTHER THAT', $line);
        // `… that shares a creature type with the sacrificed creature and has mana value equal to 1 plus that creature's mana value`
        $line = (string) preg_replace("/(?<=with the sacrificed creature) and has (mana value equal to 1 plus) that creature's (?=mana value)/", " with $1 the sacrificed creature's ", $line);
        // `Until end of turn, target creature and each other creature that shares a color with it gain "…".`
        $line = (string) preg_replace('/(?<=^|: |— )Until end of turn, (target \w+ and each other \w+ that shares [^.,"]+ with it) (get|gain) ([^"]+?|"[^"]+")\.?$/', '$1 $2 $3 until end of turn.', $line);
        // `Destroy target creature an opponent controls. Each other creature that player controls gets -2/-0 until end of turn.`
        $line = (string) preg_replace('/(?<=target creature an opponent controls)( blocks this turn if able)?(\. (?:Untap that creature\. )?(?:Each|All) other creatures?|\. (?:Untap that creature\. )?Other creatures) that player controls\b/', '$1$2 with the same controller as THE OTHER TARGET', $line);
        // `CARDNAME deals X damage to target creature and 1 damage to each other creature with the same controller.`
        $line = (string) preg_replace("/(?<=^|: |\\. )CARDNAME deals (\\w+) damage to (target [\\w ]+?) and (\\w+) damage to each other ([\\w ]+?){$that}\\./", 'CARDNAME deals $1 damage to $2. CARDNAME deals $3 damage to each $4 with the same controller as THE OTHER TARGET.', $line);

        // `Target creature and all other creatures with the same name as that creature get -3/-3 until end of turn.`
        $line = (string) preg_replace_callback("/(?<=^|\\. |: |— |, )(?<first>(?:up to one )?target [^.,]+?) and {$all}{$that} (?<do>get|gain|have)(?= )(?<rest>[^.]*)\\./iu", fn (array $m): string => "{$m['first']} {$m['do']}s{$m['rest']}. ".ucfirst($twins($m)).' '.$m['do'].($m['all'] === 'each' ? 's' : '').$m['rest'].'.', $line);

        // `Destroy target …`, `deals 4 damage to target …`, `Return target …`
        return (string) preg_replace_callback("/(?<=^|\\. |: |— |, |: )(?<do>(?:destroy|exile|return|tap|untap|you may exile|CARDNAME deals (?:\\d+|X) damage to|prevent the next \\d+ damage that would be dealt to) )(?<first>(?:up to one )?target [^.,]+?) and {$all}{$that}(?<rest>[^.]*)\\./iu", function (array $m) use ($twins): string {
            $one = str_replace(["to their owners' hands", 'those cards'], ["to its owner's hand", 'it'], $m['rest']);
            $do = ucfirst((string) preg_replace('/^you may /i', '', $m['do']));

            return "{$m['do']}{$m['first']}{$one}. {$do}{$twins($m)}{$m['rest']}.";
        }, $line);
    }
}
