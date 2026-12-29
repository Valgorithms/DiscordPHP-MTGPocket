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
 * What a cost asks for besides mana, wherever a card can hold one: `Sacrifice
 * two Foods:`, `As an additional cost …, discard two cards`, `Equip—Pay 3
 * life`, `you may exile a land card from your graveyard. If you do, …`,
 * `… unless you return a land you control to its owner's hand`; and what makes
 * spells and abilities cost more or less.
 *
 * Each thing to do is an item that {@see Costs} finds the objects for and pays.
 *
 * @since 0.8.0
 */
trait CostText
{
    /** Of a kicker that is none by name: an additional cost that may be paid; see {@see optionalCost()}. */
    public const string OPTIONAL_COST = 'optional cost';

    /** Whether the card that is read has an X in its mana cost. */
    private static bool $manaX = false;

    /** Permanents a player gives up or uses, by the verb that says so. */
    private const array COST_VERBS = ['sacrifice' => '', 'exile' => ' you control', 'tap' => ' you control', 'untap' => ' you control', 'return' => ' you control'];

    /**
     * A whole cost: mana, and things to do.
     *
     * @param string $text Such as `pay 6 life and sacrifice three black creatures`.
     *
     * @param bool   $x    Whether it may leave an X to the player; see {@see ChosenX}.
     *
     * @return array{mana: string, items: array[]}|null
     */
    private static function costOf(string $text, bool $x = false): ?array
    {
        $text = trim($text);
        if (! $x && preg_match('/\bX\b/', $text)) {
            return null;
        }
        if (preg_match('/^(?:[Pp]ay )?((?:\{[0-9WUBRGCSPX\/]+\})+)$/', $text, $m)) {
            return ['mana' => $m[1], 'items' => []];
        }
        // Mana that artifacts and creatures can be tapped for (701.67).
        if (preg_match('/^waterbend (\{\d+\})$/', $text, $m)) {
            return ['mana' => $m[1], 'items' => [], 'waterbend' => true];
        }
        if (($item = self::costItem($text)) !== null) {
            return ['mana' => '', 'items' => [$item]];
        }
        // `sacrifice a creature, discard a card, or pay 4 life`
        if (preg_match('/^[^,]+(?:, [^,]+)+, or [^,]+$/', $text) && ! preg_match('/\bX\b/', $text)) {
            $ways = array_map(fn (string $way) => self::costOf($way), preg_split('/, (?:or )?/', $text));

            return array_filter($ways, fn (?array $way) => $way === null || $way['mana'] !== '') !== [] ? null
                : ['mana' => '', 'items' => [['do' => 'either', 'ways' => array_column($ways, 'items'), 'text' => lcfirst($text)]]];
        }
        // `sacrifice an artifact or discard a card`
        if (preg_match('/^([^,]+?) or ([a-z]+ .+)$/', $text, $m) && ! preg_match('/\bX\b/', $text) && ($one = self::costOf($m[1])) !== null && ($other = self::costOf($m[2])) !== null && $one['mana'].$other['mana'] === '') {
            return ['mana' => '', 'items' => [['do' => 'either', 'ways' => [$one['items'], $other['items']], 'text' => lcfirst($text)]]];
        }
        // `remove a +1/+1 counter or a charge counter from a permanent you control`
        if (preg_match('/^(remove )(an? \S+ counter) or (an? \S+ counter)( from .+)$/i', $text, $m)) {
            return self::costOf("remove {$m[2]}{$m[4]} or remove {$m[3]}{$m[4]}");
        }
        preg_match_all('/,? and |, /', $text, $joins, PREG_OFFSET_CAPTURE);
        foreach ($joins[0] as [$join, $at]) {
            $rest = substr($text, $at + strlen($join));
            // `pay {W}{B} and 2 life`
            $rest = preg_match('/^pay /i', $text) && preg_match('/^\w+ life$/', $rest) ? "pay {$rest}" : $rest;
            // `sacrifice a creature and a Swamp`: the same is done with both.
            if (preg_match('/^(sacrifice|exile|tap|return|discard) .+$/i', $text, $verb) && preg_match('/^(?:an?|another|two|three) /', $rest)) {
                $rest = "{$verb[1]} {$rest}";
            }
            if (($first = self::costOf(substr($text, 0, $at), $x)) !== null && ($then = self::costOf($rest, $x)) !== null) {
                return ['mana' => $first['mana'].$then['mana'], 'items' => [...$first['items'], ...$then['items']]];
            }
        }

        return null;
    }

    /**
     * What a permanent is crafted with, as what is exiled for it: `artifact`,
     * `two creatures`, `one or more Dinosaurs`, `a Dinosaur, a Merfolk, and a Pirate`.
     *
     * @return array[]|null
     */
    private static function craftedWith(string $words): ?array
    {
        $items = [];
        foreach (preg_split('/, (?:and )?/', $words) as $part) {
            // `one or more`: an X, and of anything.
            preg_match('/^(?:(?:(?<least>one|two|three|four) or more|(?<n>an?|one|two|three|four|five|six))\b ?)?(?<what>.*)$/i', $part, $m);
            $what = $m['what'] === '' ? '' : self::costKind((string) preg_replace('/^nonlands\b/', 'nonland permanents', $m['what']));
            if ($what === null) {
                return null;
            }
            $n = ($m['n'] ?? '') === '' ? 1 : TextParser::amount($m['n']);
            $items[] = ['do' => 'craft', 'n' => ($m['least'] ?? '') === '' ? $n : 'X', 'other' => true, 'text' => "exile {$part} to craft with"] + ($what === '' ? [] : ['what' => $what])
                + (($m['least'] ?? '') === '' ? [] : ['least' => TextParser::amount($m['least'])]);
        }

        return $items;
    }

    /**
     * A cost that says `any number of`, `one or more` or `all` as one that
     * leaves an X to the player, and what is counted of it as that X:
     * `Remove any number of charge counters from CARDNAME: … for each charge counter removed this way`.
     *
     * @param string $cost
     * @param string $does What is paid for.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function chosenNumber(string $cost, string $does): ?array
    {
        if (preg_match('/\bX\b/', $cost) || str_contains($cost, '{X}')
            || ! preg_match('/^(.*\b(?:[Rr]emove|[Ee]xile|[Ss]acrifice|[Dd]iscard|[Tt]ap|[Rr]eveal) (?:CARDNAME and )?)(any number of|one or more|all)( .+)$/', $cost, $m)
            || $m[2] === 'all' && ! preg_match('/^ (\S+ )?counters from (?:CARDNAME|'.self::GIVER.')(?:,|$)/', $m[3])) {
            return null;
        }
        // The card itself is one more: `Sacrifice CARDNAME and any number of other creatures`.
        $own = str_contains($m[1], 'CARDNAME and ') ? ' plus one' : '';
        $said = (string) preg_replace('/\b(for each(?: (?:two|three|four|five|ten))?|the number of) (?:[\w+\/\'-]+ )*?(?:cards?|counters?|creatures?|artifacts?|lands?|permanents?|enchantments?|[A-Z][a-z]+) (?:removed|exiled|sacrificed|discarded|tapped|revealed) this way\b/', "\$1 CHOSENX{$own}", $does);
        $said = str_replace('less than or equal to the number of CHOSENX', 'X or less', $said);
        $said = (string) preg_replace('/, where X is the number of CHOSENX\b/', '', $said);
        $said = preg_match('/\bX\b/', $said) ? $said : (string) preg_replace('/\bthat (?:many|much)\b/', 'X', $said);

        // `any number of other`: another X.
        return [$m[1].($m[2] === 'all' ? 'every X' : 'X').$m[3], $said];
    }

    /**
     * One thing a cost has a player do.
     *
     * @param string $text Such as `tap three untapped Clerics you control`.
     *
     * @return array{do: string, text: string, n: int|string, what?: string}|null `n` can be `X`.
     */
    private static function costItem(string $text): ?array
    {
        // `Sacrifice a creature you control other than CARDNAME`
        // `choose a creature you control or reveal a creature card from your hand` is to behold one.
        $text = (string) preg_replace(
            ['/^(sacrifice another .+? or )an? (?=[A-Z]\w+ token$)/', '/^(\w+) an? (.+) other than CARDNAME$/', '/^(\w+) X (.+) other than CARDNAME(?=$| with total )/', '/^(sacrifice .+?) you control(?= with )/', '/^choose (an?) (.+) you control or reveal an? \2 card from your hand$/'],
            ['$1', '$1 another $2', '$1 X other $2', '$1', 'behold $1 $2'],
            lcfirst($text)
        );
        // `Remove all charge counters from CARDNAME`: an X that can only be as many as there are.
        $text = (string) preg_replace('/^remove every X (?=(?:\S+ )?counters from (?:CARDNAME|'.self::GIVER.')$)/', 'remove X ', $text, 1, $every);
        // `two creatures you control that share a creature type`, `creatures with total power 10 or greater`: which of them go together; see Costs::together().
        $together = [];
        $text = (string) preg_replace('/^(reveal .+?)( from your hand)( that share an? [a-z ]+)$/', '$1$3$2', $text);
        if (preg_match('/^(tap|discard|sacrifice|reveal|exile) ((?:two|three|four|five) .+?)(?: that share a (creature type|color)| with (the same|different) names?)( from your hand)?$/', $text, $m)) {
            $together = ['alike' => $m[3] !== '' ? $m[3] : ($m[4] === 'different' ? 'different' : 'same').' name', 'text' => $text];
            $text = "{$m[1]} {$m[2]}".($m[5] ?? '');
        } elseif (preg_match('/^(tap|sacrifice|exile) X (.+?) with total (power|mana value) (\d+) or greater$/', $text, $m)) {
            $together = ['n' => 0, 'total' => [self::STATS[$m[3]], (int) $m[4]], 'text' => str_replace(' X ', ' any number of ', $text)];
            $text = "{$m[1]} X {$m[2]}";
        } elseif (preg_match('/^(exile) any number of other (cards from your graveyard) with (\w+) or more card types among them$/', $text, $m) && is_int($kinds = self::amount($m[3]))) {
            $together = ['n' => 0, 'types' => $kinds, 'text' => $text];
            $text = "{$m[1]} X other {$m[2]}";
        }
        $number = 'an?|another|'.implode('|', array_filter(array_keys(self::NUMBERS), fn (string $word) => ! in_array($word, ['a', 'an'], true))).'|\d+|X';
        $count = fn (string $word): int|string|null => in_array($word, ['a', 'an', 'another'], true) ? 1 : (is_int($n = self::amount($word)) || $word === 'X' ? $n : null);
        $item = null;
        if (preg_match("/^(sacrifice|exile|tap|untap|return) ({$number}) (other )?(untapped |tapped )?(.+?)( to (?:its|their) owner's hand)?$/", $text, $m) && (($m[6] ?? '') !== '') === ($m[1] === 'return')
            && match ($m[1]) {
                'tap' => $m[4] === 'untapped ',
                'untap' => $m[4] === 'tapped ',
                'return' => true,
                default => $m[4] === '',
            } && ($what = self::costKind($m[1] === 'sacrifice' ? (string) preg_replace('/ you control$/', '', $m[5]) : $m[5], $anyones = $m[1] === 'return' && ! str_contains($m[5], ' you control') ? '' : self::COST_VERBS[$m[1]])) !== null) {
            // `return an enchantment to its owner's hand`: also another player's.
            $item = ['do' => $m[1], 'n' => $count($m[2]), 'what' => $what] + ($m[1] === 'return' && $anyones === '' ? ['whose' => 'any'] : []) + ($m[1] === 'return' && $m[4] !== '' ? ['tapped' => $m[4] === 'tapped '] : []);
        } elseif (preg_match("/^(discard|exile|put) ({$number}) (other )?(.+?)(?: (from your hand|from your hand on top of your library|from your graveyard|from your graveyard on the bottom of your library|from a graveyard|from a single graveyard on the bottom of their owner's library))?( at random)?$/", $text, $m)
            && ($do = [
                'discard' => 'discard', 'exile from your hand' => 'exile_hand', 'put from your hand on top of your library' => 'put_back',
                'exile from your graveyard' => 'exile_graveyard', 'exile from a graveyard' => 'exile_graveyard', 'put from your graveyard on the bottom of your library' => 'bury',
                "put from a single graveyard on the bottom of their owner's library" => 'bury',
            ][trim($m[1].' '.($m[5] ?? ''))] ?? null) !== null && (($m[5] ?? '') !== 'from a graveyard' || $count($m[2]) === 1) && (! isset($m[6]) || $do === 'discard') && ($what = self::costKind($m[4], cards: true)) !== null) {
            $item = ['do' => $do, 'n' => $count($m[2])] + (preg_match('/^from a (single )?graveyard/', $m[5] ?? '', $single) ? ['whose' => 'any'] + (isset($single[1]) ? ['alike' => 'graveyard'] : []) : []) + ($what === '' ? [] : ['what' => $what]) + (isset($m[6]) ? ['random' => true] : []);
        } elseif (preg_match("/^exile the top (?:(\w+) )?cards? of your library$/", $text, $m)) {
            $item = ['do' => 'exile_library', 'n' => isset($m[1]) ? $count($m[1]) : 1];
        } elseif (preg_match("/^mill ({$number}) cards?$/", $text, $m)) {
            $item = ['do' => 'mill', 'n' => $count($m[1])];
        } elseif (preg_match("/^remove ({$number}) (?:([+-]\d\/[+-]\d|[a-z]+) )?counters? from (CARDNAME|(?:an?|among other|among|another) (.+))$/", $text, $m) && (($m[2] ?? '') !== 'loyalty' || $m[3] !== 'CARDNAME')
            && ($m[3] === 'CARDNAME' || ($what = self::costKind($m[4], ' you control')) !== null)) {
            $item = ['do' => 'remove', 'n' => $count($m[1])] + ($m[2] !== '' ? ['kind' => $m[2]] : []) + ($m[3] === 'CARDNAME' ? [] : ['what' => $what] + (preg_match('/^(?:another|among other) /', $m[3]) ? ['other' => true] : []));
        } elseif (preg_match("/^remove ({$number}) (?:([+-]\d\/[+-]\d|[a-z]+) )?counters? from ".self::GIVER.'$/', $text, $m)) {
            // `{T}, Remove all aim counters from Hankyu: …`, of a creature equipped with it.
            $item = ['do' => 'remove', 'n' => $count($m[1])] + ($m[2] !== '' ? ['kind' => $m[2]] : []) + ['by' => (int) $m[3]];
        } elseif (preg_match("/^remove an? ([+-]\d\/[+-]\d|[a-z]+) counter from each of (two|three|four) (.+) you control$/", $text, $m) && ($what = self::costKind($m[3])) !== null) {
            $item = ['do' => 'remove', 'n' => $count($m[2]), 'kind' => $m[1], 'what' => $what, 'each' => true];
        } elseif (preg_match('/^put an? ([+-]\d\/[+-]\d|[a-z]+) counter on (CARDNAME|a creature you control)$/', $text, $m)) {
            $item = ['do' => 'put', 'n' => 1, 'kind' => $m[1]] + ($m[2] === 'CARDNAME' ? [] : ['what' => '{creature}']);
        } elseif (preg_match('/^blight (\d+|X)$/', $text, $m)) {
            // Blight N (Lorwyn Eclipsed): N -1/-1 counters on a creature you control.
            $item = ['do' => 'put', 'n' => $count($m[1]), 'kind' => '-1/-1', 'what' => '{creature}'];
        } elseif (preg_match('/^behold (an?|two|three|four) (.+?)( and exile it)?$/', $text, $m) && ($what = self::costKind($m[2])) !== null) {
            // Behold (Tarkir: Dragonstorm): one you control, or a card in your hand that is revealed.
            $item = ['do' => 'behold', 'n' => $count($m[1]), 'what' => $what] + (isset($m[3]) ? ['exile' => true] : []);
        } elseif (preg_match('/^exile an? (.+ )?spell you control$/', $text, $m) && ($what = self::spellsNamed(trim($m[1] ?? ''))) !== null) {
            $item = ['do' => 'exile_spell', 'n' => 1] + ($what === 'any' ? [] : ['what' => "{{$what}}"]);
        } elseif ($text === 'forage') {
            // Forage (Bloomburrow): exile three cards from your graveyard or sacrifice a Food.
            $item = ['do' => 'either', 'n' => 0, 'ways' => [
                [['do' => 'exile_graveyard', 'n' => 3, 'text' => $text, 'as' => 'forage']],
                [['do' => 'sacrifice', 'n' => 1, 'what' => '{sub:Food}', 'text' => $text, 'as' => 'forage']],
            ]];
        } elseif (preg_match('/^(sacrifice|tap) all (.+) you control$/', $text, $m) && ($what = self::costKind($m[2])) !== null) {
            $item = ['do' => $m[1], 'n' => 0, 'what' => $what, 'all' => true];
        } elseif ($text === 'pay half your life rounded up') {
            $item = ['do' => 'life', 'n' => 0, 'half' => true];
        } elseif (preg_match('/^pay (\w+) life$/', $text, $m)) {
            $item = ['do' => 'life', 'n' => $count($m[1])];
        } elseif (preg_match('/^(?:an|each) opponent gains (\w+) life$/', $text, $m)) {
            $item = ['do' => 'give_life', 'n' => $count($m[1])];
        } elseif (preg_match('/^pay (?:((?:\{E\})+)|(\w+) \{E\})$/', $text, $m)) {
            $item = ['do' => 'energy', 'n' => isset($m[2]) ? $count($m[2]) : substr_count($m[1], '{E}')];
        } elseif (preg_match('/^collect evidence (\d+|X)$/', $text, $m)) {
            $item = ['do' => 'evidence', 'n' => $count($m[1])];
        } elseif (preg_match('/^reveal (an?|X|two|three) (.+) (?:from|in) your hand$/', $text, $m) && ($what = self::costKind($m[2], cards: true)) !== null) {
            $item = ['do' => 'reveal', 'n' => $count($m[1])] + ($what === '' ? [] : ['what' => $what]);
        } elseif ($text === 'exile your hand') {
            $item = ['do' => 'exile_hand', 'n' => 0, 'all' => true];
        } elseif ($text === "put a card exiled with CARDNAME into its owner's graveyard") {
            $item = ['do' => 'process', 'n' => 1, 'with' => true];
        } elseif ($text === 'reveal CARDNAME from your hand') {
            // Forecast (rule 702.57), and what works from a hand in the same way.
            $item = ['do' => 'reveal', 'n' => 1, 'self' => GameObject::HAND];
        } elseif ($text === 'tap CARDNAME') {
            $item = ['do' => 'tap', 'n' => 1, 'self' => true];
        } elseif (preg_match('/^(sacrifice|unattach|tap|exile) (?:CARDNAME|'.self::GIVER.')$/', $text, $m) && ($m[1] === 'unattach' || isset($m[2]))) {
            // Without a number it is the card itself; see QuotedText::namingGiver().
            $item = ['do' => $m[1], 'n' => 1] + (isset($m[2]) ? ['by' => (int) $m[2]] : []);
        } elseif ($text === 'discard your hand') {
            $item = ['do' => 'discard_hand', 'n' => 0];
        } elseif ($text === 'exert CARDNAME') {
            $item = ['do' => 'exert', 'n' => 1];
        } elseif (preg_match('/^put (a|two) cards? (?:an opponent owns|your opponents own) from exile into (?:that player\'s graveyard|their owners\' graveyards)$/', $text, $m)) {
            $item = ['do' => 'process', 'n' => $count($m[1])];
        }
        if ($item === null && preg_match("/^gain control of (an?|two|three) (.+) you don't control$/", $text, $m) && ($what = self::costKind($m[2])) !== null) {
            $item = ['do' => 'take', 'n' => $count($m[1]), 'what' => $what, 'whose' => 'any'];
        }
        if ($item === null || $item['n'] === null) {
            return null;
        }
        if (preg_match('/^\w+ (?:another|\w+ other|an? .+ or another) /', $text)) {
            $item['other'] = true;
        }
        if ($every > 0) {
            $item['every'] = true;
        }
        $item = $together + $item;

        return $item + ['text' => $text];
    }

    /**
     * The things a cost takes, as a selector.
     *
     * @param string $words Such as `blue creatures you control`, `artifact card`.
     * @param string $end   What must follow the description.
     * @param bool   $cards Whether they are cards, not permanents.
     *
     * @return string|null `''` for any card.
     */
    private static function costKind(string $words, string $end = '', bool $cards = false): ?string
    {
        if ($cards && preg_match('/^cards?$/', $words)) {
            return '';
        }
        // `an artifact other than Dire Flail`
        if (preg_match('/^(.+) other than '.self::GIVER.'$/', $words, $m)) {
            return ($one = self::costKind($m[1], $end, $cards)) === null || $one === '' ? null : substr($one, 0, -1).'&not:one_is_'.(int) $m[2].'}';
        }
        $read = ObjectText::read($words, preg_match('/ named | mana value (?:X|\d+)\b'.($cards ? '| with the same name as an? ' : '| that shares an? ').'/', $words) === 1);
        if ($read !== null && $read['rest'] === $end && $read['noun'] === ($cards ? 'card' : '') && ! preg_match('/\bopp\b/', $read['selector'])) {
            return "{{$read['selector']}}";
        }
        // `creature or an enchantment`, `land card or Shrine card`
        if (preg_match('/^(.+?) or (?:an? |another )?(.+)$/', $words, $m)
            && ($one = self::costKind($m[1].$end, $end, $cards)) !== null && ($other = self::costKind($m[2], $end, $cards)) !== null && ! str_contains($one.$other, '&')) {
            return '{'.substr($one, 1, -1).'|'.substr($other, 1, -1).'}';
        }

        return preg_match('/^(.+) of the chosen type$/', $words, $m) && ($one = self::costKind($m[1], $end, $cards)) !== null && $one !== '' ? substr($one, 0, -1).'&kind_is_chosen}' : null;
    }

    /** Whether effects ask for the X that was paid, a made-up type that may stand for `with mana value X` included. */
    private static function saysX(array $effects): bool
    {
        $said = (string) json_encode($effects);

        return preg_match('/"-?X"|xPump|"unless":"\{X\}"|"(?:xIs|times|ifCondition)":"[^"]*(?<![\w#,])x\b|_#(?:[^"]*,)?x\b/', $said) || self::changesByX($said) || self::$swapped !== null && preg_match('/\bZz[a-z]\b/', $said);
    }

    /**
     * The one permanent a cost sacrifices, if it does, is what `the
     * sacrificed creature` means.
     *
     * @param array[] $items
     *
     * @return bool
     */
    private static function sacrificesOne(array $items): bool
    {
        $sacrificed = array_filter($items, fn (array $item) => $item['do'] === 'sacrifice');

        return count($sacrificed) === 1 && reset($sacrificed)['n'] === 1;
    }

    /**
     * What effects count of the creature a cost sacrificed, if they do:
     * `power`, `toughness` or `mv`. The one with the most of it is given up then.
     *
     * @param array[] $effects
     *
     * @return string|null
     */
    public static function sacrificeCounts(array $effects): ?string
    {
        return preg_match('/\bsacrificed[ ,](power|toughness|mv)\b/', (string) json_encode($effects), $m) ? $m[1] : null;
    }

    /** The same of a card from a hand, or a creature that was tapped: `the discarded card's mana value`. */
    public static function handCounts(array $effects, string $deed): ?string
    {
        return preg_match("/\\bmost[ ,](power|toughness|mv)[ ,]did[ ,]{$deed}\\b/", (string) json_encode($effects), $m) ? $m[1] : null;
    }

    /**
     * The items of a cost, knowing what is paid for.
     *
     * @param array[] $items
     * @param array[] $effects
     *
     * @return array[]
     */
    private static function itemsFor(array $items, array $effects): array
    {
        $most = array_filter([
            'sacrifice' => self::sacrificeCounts($effects), 'discard' => self::handCounts($effects, 'discarded'), 'reveal' => self::handCounts($effects, 'revealed'),
            'tap' => self::handCounts($effects, 'tapped'),
        ]);

        return array_map(fn (array $item) => isset($most[$item['do']]) ? $item + ['most' => $most[$item['do']]] : $item, $items);
    }

    /**
     * `(…) You may <cost>. If you do, …` and `… unless you <cost>`: its
     * controller chooses as it resolves; see OptionalChoices.
     *
     * @param string $text
     *
     * @return array[]|null
     */
    private static function costedEffects(string $text): ?array
    {
        // `If you control a Swamp, you may pay 2 life. If you do, …`: offered only then.
        if (preg_match('/^(?<before>(?:[^."]+\. )?)If (?<if>[^,."]+), (?<paid>you may [^."]+\. (?:If|When) you do, .+)$/s', $text, $m) && ($if = self::condition($m['if'])) !== null) {
            $before = $m['before'] === '' ? [] : self::effects($m['before']);
            $paid = self::effects(ucfirst($m['paid']));

            return $before === null || $paid === null || array_column($before, 'target') !== [] || count($paid) !== 1 || $paid[0]['type'] !== 'optional_cost' || isset($paid[0]['ifCondition']) ? null : [...$before, $paid[0] + ['ifCondition' => $if]];
        }
        if (preg_match('/^[Yy]ou may (choose an? (?:'.self::CHOSEN.'))\. If you do, (.+)$/s', $text, $m)) {
            // `you may choose a color. If you do, Allies you control gain protection from the chosen color`
            $then = self::effects(ucfirst("{$m[1]}. ").ucfirst($m[3]));

            return $then === null || array_column($then, 'target') !== [] ? null : [['type' => 'optional_cost', 'text' => rtrim(ucfirst($text), '.'), 'mana' => '', 'items' => [], 'then' => $then]];
        }
        // `you may pay X life, where X is its power. If you do, …`: how much is known by then.
        if (preg_match('/^(?<before>(?:.+\. )?)(?<may>(?:Then )?you may pay (?:X (?:\{E\}|life)|\{X\})), where X is (?<is>[^.,]+)(?<then>\. (?:If|When) you do, .+)$/si', $text, $m) && ($count = self::quantity($m['is'])) !== null) {
            $effects = self::withStandIn($m['before'].$m['may'].$m['then'], $count);

            return $effects === null ? null : self::pointed($effects);
        }
        // `you may pay {X} as {1}{G}. When you do, …`: an X, each for that much mana, `up to three times` or as often as they like; see WordingText::reworded().
        if (preg_match('/^[Yy]ou may pay \{X\} as ((?:\{\w+\})+)(?: up to (\w+) times)?\. (.+)$/s', $text, $m)) {
            $effects = self::effects("You may pay {X}. {$m[3]}");

            return count($effects ?? []) !== 1 || $effects[0]['type'] !== 'optional_cost' ? null : [['text' => rtrim("You may pay {$m[1]} ".($m[2] === '' ? 'any number of' : "up to {$m[2]}")." times. {$m[3]}", '.'), 'xPays' => $m[1]]
                + ($m[2] === '' ? [] : ['mostX' => (string) self::amount($m[2])]) + $effects[0]];
        }
        // `you may pay {X}. If you do, draw X cards. X can't be greater than the amount of life you gained this turn.`
        if (preg_match('/^([Yy]ou may pay [^."]*\bX\b[^."]*\. If you do, .+?)\. X can\'t be greater than ([^."]+)\.?$/', $text, $m)) {
            [$effects, $most] = [self::effects("{$m[1]}."), self::quantity($m[2])];

            return count($effects ?? []) !== 1 || $effects[0]['type'] !== 'optional_cost' || $most === null ? null : [['text' => rtrim(ucfirst($text), '.'), 'mostX' => $most] + $effects[0]];
        }
        // `you may collect evidence 4.`: for what waits for it.
        if (preg_match('/^[Yy]ou may (collect evidence \d+|forage|blight \d+|pay X \{E\}|exert CARDNAME)\.?$/', $text, $m) && ($cost = self::costOf($m[1], true)) !== null) {
            return [['type' => 'optional_cost', 'text' => ucfirst(rtrim($text, '.'))] + $cost + ['then' => []]];
        }
        // `you may exile one or more creature cards from your graveyard. If you do, …`: an X.
        if (preg_match('/^[Yy]ou may ([^.,]*\b(?:any number of|one or more|all)\b[^.,]*)\. If you do, (.+)$/s', $text, $m) && ($chosen = self::chosenNumber($m[1], $m[2])) !== null) {
            return self::costedEffects("You may {$chosen[0]}. If you do, {$chosen[1]}");
        }
        // `draw a card. Then you may discard any number of land cards. When you do, …`: an X as well, after something else.
        if (preg_match('/^(.+?\.) (?:Then )?(you may [^.,]*\bany number of\b[^.,]*\. If you do, .+)$/s', $text, $m)
            && ($before = self::effects($m[1])) !== null && array_column($before, 'target') === [] && ($paid = self::costedEffects($m[2])) !== null) {
            return [...$before, ...$paid];
        }
        // `you may pay {1}{G} if CARDNAME is attached to a creature you control. If you do, … If you don't, …`: asked only then.
        if (preg_match('/^([Yy]ou may pay (?:\{\w+\})+) if ([^.,]+)(\. If you do, .+)$/s', $text, $m) && ($if = self::condition($m[2])) !== null) {
            $paid = self::costedEffects($m[1].$m[3]);

            return count($paid ?? []) !== 1 ? null : [$paid[0] + ['onlyIf' => $if]];
        }
        // `you may discard a card or pay {2}. If you do, …`: whether to discard is asked when it is not paid.
        if (preg_match('/^[Yy]ou may ([^.,]+) or (pay (?:\{\w+\})+)\. If you do, ([^"]+)$/s', $text, $m) && ! str_contains($m[3], "you don't")) {
            $then = self::effects($m[3]) ?? self::effects(ucfirst($m[3]));
            $other = self::effects("You may {$m[1]}. If you do, {$m[3]}");
            if ($then === null || $other === null || array_filter([...$then, ...$other], fn (array $effect) => isset($effect['target']) || ($effect['sameTarget'] ?? false)) !== []) {
                return null;
            }

            return [['type' => 'optional_cost', 'text' => str_replace('If you do, afterwards: ', 'When you do, ', 'You may '.rtrim("{$m[2]}. If you do, {$m[3]}", '.')).". If you don't, you may {$m[1]} instead", 'mana' => substr($m[2], 4), 'items' => [], 'then' => $then, 'else' => $other]];
        }
        if (preg_match('/^(?:(.+?\.) (?:Then )?)?[Yy]ou may ([^.]+)\. (?:If|(?<when>When)) you do, (.+)$/s', $text, $m)) {
            $m = [$m[0], $m[1], $m[2], end($m), 'when' => $m['when'] !== ''];
            // Discarding a card asks which one; see TriggerText::triggerPayment().
            // `you may pay {X}`: how much is asked as it resolves; see ChosenX. What `When you do` leads to has its targets chosen then.
            if ($m[2] === 'discard a card' && ! preg_match('/\byou may (?:play|cast) /i', $m[3]) || ($cost = self::costOf($m[2], true)) === null || ! ($x = Game::leavesX($cost)) && $cost['items'] === [] && $m[1] === '' && ! str_contains($m[3], ". If you don't, ")
                || $x && str_contains($text, '. When you do, ')) {
                return null;
            }
            $then = $m[3];
            // `… If you don't, …`, or `Otherwise, …`; see OtherwiseText.
            [$else, $elseSays] = [null, ''];
            if (preg_match("/^(.+)\\. If you don't, ([^.]+\\.?)$/s", $then, $both)) {
                [, $then, $says] = $both;
                $else = self::effects(ucfirst($says));
                if ($else === null || array_filter($else, fn (array $effect) => isset($effect['target']) || ($effect['sameTarget'] ?? false)) !== []) {
                    // It can still be about what the sentences before have targeted.
                    if ($m[1] === '') {
                        return null;
                    }
                    [$else, $elseSays] = [null, $says];
                }
                $then .= '.';
            }
            if (self::sacrificesOne($cost['items'])) {
                $then = (string) preg_replace("/\\bthat (?:creature|permanent|artifact|land)'s (power|toughness|mana value)\\b/", "the sacrificed creature's \$1", $then);
            }
            $before = $m[1] === '' ? [] : self::effects($m[1]);
            // `you may exile CARDNAME. If you do, return it … at the beginning of the next end step.`
            if ($before !== null && ($else === null || $elseSays !== '') && preg_match('/\b(?:on|of|to|tap|untap|destroy|exile|return|that) (?:it|that (?:creature|permanent|artifact|land))\b|^(?:it|that (?:creature|permanent)) /i', $then)
                && count($aimed = array_column($before, 'target')) === 1 && self::isObjectTarget($aimed[0]) && (! str_contains($aimed[0], 'card') || str_contains($then, 'from your graveyard'))) {
                // `Tap target creature. You may sacrifice an artifact. If you do, put a stun counter on that creature.`
                $about = function (string $does) use ($m, $before): array {
                    $all = self::effects($m[1].' Then '.(str_starts_with($does, 'CARDNAME') ? $does : lcfirst($does))) ?? self::effects($m[1].' '.ucfirst($does)) ?? [];
                    $done = array_slice($all, 0, count($before)) == $before ? array_slice($all, count($before)) : [];

                    return array_filter($done, fn (array $effect) => ! ($effect['sameTarget'] ?? false) || isset($effect['target']) || isset($effect['ifCondition'])) === [] ? $done : [];
                };
                $done = $about($then);
                $otherwise = $elseSays === '' ? [] : $about($elseSays);
                if ($done !== [] && ($otherwise !== [] || $elseSays === '')) {
                    return [...$before, ['type' => 'optional_cost', 'text' => rtrim("You may {$m[2]}. If you do, {$m[3]}", '.')] + $cost + ['then' => $done] + ($otherwise === [] ? [] : ['else' => $otherwise]) + ['sameTarget' => true]];
                }
            }
            if ($elseSays !== '') {
                return null;
            }
            $itself = str_contains($m[2], 'CARDNAME') && ! str_contains($then, 'target') ? (string) preg_replace('/\bit\b/', 'CARDNAME', $then) : $then;
            if ($before === null || ($then = self::effects($then) ?? self::effects($itself)) === null || self::asksFor($then, 'sacrificed') && ! self::sacrificesOne($cost['items'])
                || array_filter($then, fn (array $effect) => $effect['sameTarget'] ?? false) !== [] && array_filter($then, fn (array $effect) => isset($effect['target'])) === []) {
                return null;
            }
            if ($x && ! self::saysX($then) && ! str_contains((string) json_encode($then), 'way energy you') && ! self::choosesModes($then)) {
                return null;
            }
            // Its one target is chosen as the ability goes on the stack; two different ones are not read yet.
            $aimed = array_column($then, 'target');
            $cost['items'] = self::itemsFor($cost['items'], $then);
            // `When you do, …`: they are chosen once it is paid (rule 603.12).
            if ($m['when'] && $aimed !== []) {
                return [...$before, ['type' => 'optional_cost', 'text' => rtrim("You may {$m[2]}. When you do, {$m[3]}", '.')] + $cost + ['then' => self::onceItIsPaid($then, $m[3])] + ($else === null ? [] : ['else' => $else])];
            }

            return count($aimed) > 1 ? null : [...$before, ['type' => 'optional_cost', 'text' => str_replace('If you do, afterwards: ', 'When you do, ', rtrim("You may {$m[2]}. If you do, {$m[3]}", '.'))] + $cost + ['then' => $then] + ($else === null ? [] : ['else' => $else]) + ($aimed === [] ? [] : ['target' => reset($aimed)])];
        }
        // `You may sacrifice an artifact. If you don't, …`
        if (preg_match("/^[Yy]ou (may|must) ([^.]+)\\. If you don't, (.+)$/s", $text, $m)) {
            if (($cost = self::costOf($m[2])) === null || $m[1] === 'must' && $cost['mana'] !== '' || ($else = self::effects(ucfirst($m[3]))) === null || array_filter($else, fn (array $effect) => isset($effect['target'])) !== []) {
                return null;
            }

            return [['type' => 'optional_cost', 'text' => ucfirst(rtrim($text, '.'))] + ($m[1] === 'must' ? ['must' => true] : []) + $cost + ['then' => [], 'else' => $else]];
        }
        // `Draw a card. Then if you control eight or more lands, you may discard a card. If you do, …`: asked only then.
        if (preg_match('/^(.+?\.) (?:Then )?if ([^.,]+), (you may [^.]+\. If you do, (.+))$/is', $text, $m) && ! preg_match('/\b(?:it|its|them|their|that|those)\b/', (string) preg_replace("/\bto its owner's hand\b/", '', $m[4]))
            && ($if = self::condition($m[2])) !== null && ($before = self::effects($m[1])) !== null && array_column($before, 'target') === []) {
            // What to discard is asked as with any other payment.
            $paid = self::costedEffects((string) preg_replace('/^(You may discard) a card\b/', '$1 one card', ucfirst($m[3])));

            return count($paid ?? []) !== 1 ? null : [...$before, $paid[0] + ['ifCondition' => $if]];
        }
        // `Draw a card. You may sacrifice an artifact. If you don't, …`: after something that this is not about.
        if (preg_match("/^(.+?\\.) (?:Then )?(you may [^.]+\\. If you don't, (.+))$/is", $text, $m) && ! preg_match('/\b(?:it|its|them|their|that|those)\b/', str_replace('to cast that spell', '', $m[3]))
            && ($before = self::effects($m[1])) !== null && array_column($before, 'target') === [] && ($paid = self::costedEffects($m[2])) !== null) {
            return [...$before, ...$paid];
        }
        // `Put a counter on CARDNAME, then sacrifice it unless you pay …`: only the sacrifice is spared; see joinedEffects().
        if (preg_match('/^(.+) unless you ([^.]+)\.?$/', $text, $m) && ! preg_match('/\. |, then /', $m[1])) {
            // `you lose 1 life unless you sacrifice CARDNAME`: what does it is no cost that is planned.
            if ($m[2] === 'sacrifice CARDNAME' && ($else = self::effects($m[1])) !== null && array_filter($else, fn (array $effect) => isset($effect['target'])) === []) {
                return [['type' => 'optional_cost', 'text' => ucfirst(rtrim($text, '.')), 'mana' => '', 'items' => [], 'then' => [['type' => 'sacrifice', 'self' => true]], 'else' => $else]];
            }
            if (($cost = self::costOf($m[2])) === null || ($else = self::effects($m[1])) === null || array_filter($else, fn (array $effect) => isset($effect['target'])) !== []) {
                return null;
            }

            return [['type' => 'optional_cost', 'text' => ucfirst(rtrim($text, '.'))] + $cost + ['then' => [], 'else' => $else]];
        }

        return null;
    }

    /**
     * `As an additional cost to cast CARDNAME, …` for what {@see additionalCost()} has no words of its own.
     */
    private static function additionalItems(string $text, array &$result): bool
    {
        $keyword = null;
        if (preg_match('/^(.+) or pay ((?:\{[0-9WUBRGC\/]+\})+)$/', $text, $m)) {
            [$text, $keyword] = [$m[1], "or pay {$m[2]}"];
        } elseif (preg_match('/^pay ((?:\{[0-9WUBRGC\/]+\})+) or (.+)$/', $text, $m)) {
            [$text, $keyword] = [$m[2], "or pay {$m[1]}"];
        }
        if (($cost = self::costOf($text, true)) === null || $cost['mana'] !== '') {
            return false;
        }
        if ($keyword !== null) {
            $result['keywords'][] = $keyword;
        }
        $result['additionalCost'] = 'items';
        $result['costItems']['additional'] = $cost['items'];

        return true;
    }

    /**
     * An additional cost that may be left unpaid, or paid with any number of
     * objects: `As an additional cost to cast CARDNAME, you may sacrifice any
     * number of creatures. CARDNAME costs {2} less to cast for each creature
     * sacrificed this way.`
     *
     * How many is the X of the cost, for a card without another X; one to pay
     * or not, or a number besides an X, is paid like a kicker.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function optionalCost(string $line, array &$result): bool
    {
        // `As an additional cost …, you may collect evidence 6. CARDNAME costs {2} less to cast if evidence was collected.`
        if (preg_match('/^(As an additional cost to cast CARDNAME, you may collect evidence \d+\.) CARDNAME costs (\{\d+\} less to cast if evidence was collected\.)$/', $line, $m)) {
            return self::costChange("CARDNAME costs {$m[2]}", $result, true) && self::additionalCost($m[1], $result);
        }
        if (! preg_match('/^As an additional cost to cast CARDNAME, (?<may>you may )?(?<cost>[^.]+)\.(?: CARDNAME costs \{(?<less>\d+)\} less to cast for each [\w ]+ this way(?: and (?<more>\{\d+\} less to cast .+))?\.)?(?<copied> When you do, copy CARDNAME for each [\\w ]+ this way\\.)?(?<limit> X can\'t be greater than the greatest toughness among creatures you control\.)?$/', $line, $m, PREG_UNMATCHED_AS_NULL)) {
            return false;
        }
        $cost = preg_replace('/\b(?:any number of|one or more) /', 'X ', $m['cost'], 1, $any);
        if ($m['may'] === null && $any === 0 && $m['limit'] === null && ! str_starts_with($cost, 'waterbend ') || $m['less'] !== null && $any === 0) {
            return false;
        }
        // Waterbend (TLA): mana that artifacts and creatures can be tapped for; see Game::spellPayment().
        if (preg_match('/^waterbend (\{(?:\d+|X)\})$/', $cost, $water)) {
            if ($m['may'] !== null) {
                $result['kicker'] = $water[1];
                array_push($result['keywords'], self::OPTIONAL_COST, 'waterbend');
            } else {
                $result['altCosts']['waterbend'] = $water[1];
            }

            return true;
        }
        $known = $result;
        if ($m['more'] !== null && ! self::costChange("CARDNAME costs {$m['more']}.", $result, true)) {
            return false;
        }
        $number = $any > 0 && self::$manaX;
        if (($paid = self::costOf($number ? preg_replace('/\bX (untapped )?(\w+)/', '1 $1$2', $cost) : $cost, $any > 0 || $m['limit'] !== null)) === null || $any === 0 && self::itemsHaveX($paid)) {
            if ($m['limit'] === null || $paid === null) {
                $result = $known;

                return false;
            }
        }
        if ($m['limit'] !== null) {
            $paid['items'][0]['most'] = 'toughness';
        }
        if ($m['copied'] !== null) {
            if ($any === 0 || $number) {
                return false;
            }
            $result['keywords'][] = 'copied for each x';
        }
        if ($m['less'] !== null) {
            $result['keywords'][] = "costs {$m['less']} less for each ".($number ? 'kick' : 'x');
        }
        if ($number || $any === 0 && $m['may'] !== null) {
            $result['kicker'] = $paid['mana'];
            $result['costItems']['kicker'] = $paid['items'];
            array_push($result['keywords'], self::OPTIONAL_COST, ...($number ? ['multikicker'] : []));

            return true;
        }
        if ($paid['mana'] !== '') {
            return false;
        }
        $result['additionalCost'] = 'items';
        $result['costItems']['additional'] = $paid['items'];

        return true;
    }

    /** Whether a cost has an X among the things to do. */
    private static function itemsHaveX(array $cost): bool
    {
        return array_filter($cost['items'], fn (array $item) => ($item['n'] ?? null) === 'X') !== [];
    }

    /**
     * Other ways to cast a card that ask for more than mana: `Flashback—{1}{U},
     * Pay 3 life.`, `Buyback—Sacrifice a land.`, `You may discard a Plains card
     * rather than pay CARDNAME's mana cost.`
     */
    private static function castingCost(string $line, array &$result, bool $spell): bool
    {
        // `Beam me up {2}{U}`: from the graveyard for that, and returning a creature that can be beamed up.
        if (preg_match('/^Beam me up ((?:\{[^}]+\})+)$/', $line, $m)) {
            if (! $spell || ! self::castingCost("Flashback—{$m[1]}, Return a creature you control to its owner's hand.", $result, $spell)) {
                return false;
            }
            $result['costItems']['flashback'][0]['what'] = "{creature&not:kw:can't be beamed up}";
            $result['keywords'][] = 'beam me up';

            return true;
        }
        // Aurelia's Vindicator, Fugitive Codebreaker: what turning it face up costs is that of an ability; see CardDefinition::faceDownCard().
        if (preg_match('/^(Morph|Megamorph|Disguise) ((?:\{[^}]+\})+)(?:\. This cost is reduced by \{1\} for each ([^.]+)\.)?$/', $line, $m) && (isset($m[3]) || str_contains($m[2], '{X}'))) {
            if (! self::keywords("{$m[1]} {0}", $result, $spell)) {
                return false;
            }
            $result['morph'] = ['cost' => $m[2]] + (isset($m[3]) ? ['less' => $m[3]] : []) + $result['morph'];

            return true;
        }
        [$whole, $atOnce] = [$line, false];
        if (preg_match('/^(Flashback|Buyback|Kicker|Replicate|Evoke|Entwine|Echo|Cumulative upkeep|Cycling|Morph|Megamorph|Disguise|Embalm|Eternalize|Dash|Warp|Blitz|Surge|Spectacle|Freerunning|Prowl|Bestow|Escalate|Splice onto Arcane|Splice onto instant or sorcery)—(.+?)\.?$/iu', $line, $m) && ($cost = self::costOf($m[2], strtolower($m[1]) === 'flashback')) !== null) {
            $way = ['cumulative upkeep' => 'cumulative', 'megamorph' => 'morph', 'disguise' => 'morph'][strtolower($m[1])] ?? strtolower($m[1]);
            $way = str_starts_with($way, 'splice') ? 'splice' : ($way === 'replicate' ? 'kicker' : $way);
            if ($cost['items'] === [] || $way === 'kicker' && isset($result['kicker']) || ! self::keywords("{$m[1]} {0}", $result, $spell)) {
                return false;
            }
            if ($way === 'morph') {
                // The text of the ability that turns it face up; see CardDefinition::faceDownCard().
                $result['morph']['cost'] = $m[2];

                return true;
            }
            if ($way === 'bestow') {
                $result['bestow']['cost'] = $cost['mana'];
            } elseif (in_array($way, ['flashback', 'entwine', 'cycling', 'kicker'], true)) {
                $result[$way] = $cost['mana'];
            } else {
                $result['altCosts'][$way] = $cost['mana'];
            }
            $result['costItems'][$way] = $cost['items'];

            return true;
        }
        // `For each {B} in a cost, you may pay 2 life rather than pay that mana.`, and the Defilers for one of it in some spells; see ManaSources::lifeForMana().
        if (! $spell && preg_match('/^For each (\{[WUBRG]\}) in a cost, you may pay 2 life rather than pay that mana\.$/', $line, $m)) {
            $result['keywords'][] = "life pays {$m[1]}";

            return true;
        }
        if (! $spell && preg_match('/^As an additional cost to cast (\w+ permanent) spells, you may pay 2 life\. Those spells cost (\{[WUBRG]\}) less to cast if you paid life this way\. This effect reduces only the amount of \w+ mana you pay\.$/', $line, $m)
            && ($what = self::costKind($m[1])) !== null) {
            $result['keywords'][] = "life pays one {$m[2]} of {$what}";

            return true;
        }
        // `If …, you may cast CARDNAME without paying its mana cost and as though it had flash.`
        $line = (string) preg_replace('/^(If CARDNAME is [^.]+, you may cast )it( without paying its mana cost\b)/', '$1CARDNAME$2', $line);
        if (str_contains($line, ' you may cast CARDNAME without paying its mana cost')) {
            $line = (string) preg_replace('/^(If .+), you may cast CARDNAME without paying its mana cost( and as though it had flash)?\.$/', "$1, you may pay {0} rather than pay CARDNAME's mana cost.", $line, 1, $free);
            $atOnce = $free === 1 && str_ends_with($whole, ' as though it had flash.');
        }
        // `You may pay {B} rather than pay CARDNAME's mana cost if there are thirteen or more creatures on the battlefield.`
        // `As long as you've discarded a card this turn, you may pay {B/R} to cast CARDNAME.`
        $line = (string) preg_replace("/^You may (.+ rather than pay CARDNAME's mana cost) if (.+)\\.$/", 'If $2, you may $1.', $line);
        $line = (string) preg_replace('/^As long as (.+?), you may (pay \{[^.]+\}) to cast CARDNAME\.$/', "If \$1, you may \$2 rather than pay CARDNAME's mana cost.", $line);
        if (preg_match("/^(?:If (.+?), )?[Yy]ou may (.+) rather than pay CARDNAME's mana cost\\.$/", $line, $m) && ! isset($result['altCosts']['conditional']) && ($cost = self::costOf($m[2], true)) !== null
            && ($m[1] !== '' ? ($if = self::condition($m[1])) !== null : $cost['items'] !== [] || ! $spell)) {
            $result['altCosts']['conditional'] = $cost['mana'];
            if ($m[1] !== '') {
                $result['keywords'][] = "conditional when {$if}";
                if ($atOnce) {
                    $result['keywords'][] = "flash own if {$if}";
                }
            }
            if ($cost['items'] !== []) {
                $result['costItems']['conditional'] = $cost['items'];
            }

            return true;
        }

        return false;
    }

    /**
     * What makes spells cost more or less: this one (`CARDNAME costs {2} less
     * to cast if it targets a red creature.`), or others (`Merfolk spells and
     * Wizard spells you cast cost {1} less to cast.`).
     */
    private static function costChange(string $line, array &$result, bool $spell): bool
    {
        // `CARDNAME costs {1} less to cast if you control an artifact and {1} less to cast if you control an enchantment.`
        if (preg_match('/^((?:CARDNAME|This spell) costs )(\{\w+\} (?:less|more) to cast .+?)(?: and |\. It also costs )(\{\w+\} (?:less|more) to cast .+)$/', $line, $m)) {
            $both = $result;
            if (! self::costChange("{$m[1]}{$m[2]}.", $both, $spell) || ! self::costChange("{$m[1]}{$m[3]}", $both, $spell)) {
                return false;
            }
            $result = $both;

            return true;
        }
        // `Each creature spell you cast costs {1} less to cast if it has mutate.`, as `with mutate`; `Dash costs you pay cost {2} less.`
        $line = (string) preg_replace(['/^Each (.+ spell) you cast costs (\S+ (?:less|more) to cast) if it has ([a-z ]+)\.$/', '/^(Dash|Evoke|Blitz|Warp) costs you pay cost (\S+ (?:less|more))\.$/'], ['Each $1 you cast with $3 costs $2.', 'Spells you cast for their $1 cost cost $2 to cast.'], $line);
        // `Each spell a player casts costs {1} more to cast for each other spell that player has cast this turn.`: counted for whoever casts it.
        $line = (string) preg_replace('/^Each spell a player casts costs (\{\d\} more to cast) for each other spell that player has cast this turn\.$/', "Spells cost \$1 for each spell you've cast this turn.", $line, 1, $theirs);
        // `Each spell costs {3} more to cast except during its controller's turn.`
        $line = (string) preg_replace("/ except during its controller's turn\.$/", '.', $line, 1, $offTurn);
        // `This effect can't reduce the amount of mana CARDNAME costs by more than {5}.`
        $most = preg_match("/^(.+\.) This effect can't reduce the amount of mana CARDNAME costs by more than \{(\d+)\}\.$/", $line, $m) ? (int) $m[2] : null;
        $line = $most === null ? $line : $m[1];
        if (! preg_match("/^(?:(If|As long as|During) (.+?), )?(.+?) costs? ((?:\{[0-9WUBRGCX]+\})+) (less|more) to cast(?: (.+?)|(, where X is .+?))?(?:\\. (This effect reduces only the amount of colored mana you pay))?\\.$/", $line, $m)) {
            return false;
        }
        $m += [6 => '', 7 => '', 8 => ''];
        if (($change = self::changeBy($m[4], $m[5], $m[6] !== '' ? $m[6] : $m[7])) === null) {
            return false;
        }
        $change += ($m[8] !== '' ? ['only' => true] : []) + ($theirs > 0 ? ['theirs' => true] : []) + ($offTurn > 0 ? ['offTurn' => true] : []) + ($most !== null ? ['most' => $most] : []);
        if ($m[1] !== '') {
            $if = $m[1] === 'During' ? (['your turn' => 'your_turn', 'turns other than yours' => 'not_your_turn'][$m[2]] ?? null) : self::condition($m[2]);
            if ($if === null || isset($change['if'])) {
                return false;
            }
            $change['if'] = $if;
        }
        // `It also costs {1} less …`: a sentence of its own on a spell.
        if (preg_match('/^(?:This spell|CARDNAME|It also)$/', $m[3])) {
            $result['costReductions'][] = ['kind' => 'any', 'who' => 'self'] + $change;

            return true;
        }
        if ($spell) {
            return false;
        }
        // `The second spell you cast each turn`, `The first creature spell with flying you cast during each of your turns`
        if (preg_match('/^the (first|second) (.*spell(?: with .+?)?) you cast (?:each turn|during each of your turns)$/i', $m[3], $nth)) {
            if (str_ends_with($m[3], ' your turns')) {
                if (isset($change['if'])) {
                    return false;
                }
                $change['if'] = 'your_turn';
            }
            $change['nth'] = strtolower($nth[1]) === 'first' ? 1 : 2;
            if (str_starts_with($nth[2], 'kicked ')) {
                [$change['way'], $nth[2]] = ['kicked', substr($nth[2], 7)];
            }
            $m[3] = "{$nth[2]} you cast";
        }
        // `Spells your opponents cast during your turn`
        if (str_ends_with($m[3], ' cast during your turn') && ! isset($change['if'])) {
            $change['if'] = 'your_turn';
            $m[3] = substr($m[3], 0, -17);
        }
        if (preg_match('/^(.+) for their (\w+) cost$/', $m[3], $way)) {
            $change['way'] = strtolower($way[2]);
            $m[3] = $way[1];
        }
        // `Spells you cast but don't own`
        if (preg_match("/^spells you cast (?:but|that you) don't own$/i", $m[3])) {
            $result['costReductions'][] = ['kind' => '{not:owned}', 'who' => 'yours'] + $change;

            return true;
        }
        // `Creature spells with flying you cast`: who casts them first.
        $m[3] = (string) preg_replace('/^(.*\bspells?)( with .+?)( you cast| your opponents cast| enchanted player casts)/i', '$1$3$2', $m[3]);
        if (! preg_match("/^(.*?)( you cast| your opponents cast| enchanted player casts)?( with .+?| that share an? .+?)?(?: from (your graveyard|exile|your graveyard or from exile|graveyards or from exile|anywhere other than your hand))?(?: that(?:'s| are) (.+?))?(?: that targets? (.+))?$/", (string) preg_replace('/^[Ee]ach /', '', $m[3]), $of)) {
            return false;
        }
        $of += [2 => '', 3 => '', 4 => '', 5 => '', 6 => ''];
        if ($of[4] !== '') {
            $change['from'] = ['your graveyard' => ['graveyard'], 'exile' => ['exile'], 'your graveyard or from exile' => ['graveyard', 'exile'], 'graveyards or from exile' => ['graveyard', 'exile'], 'anywhere other than your hand' => ['graveyard', 'exile', 'library', 'command']][$of[4]];
        }
        if ($of[5] !== '') {
            // `Each spell you cast that's red or green`
            $of[1] = str_replace(' and/or ', ' or ', $of[5]).' '.lcfirst($of[1]);
        }
        if ($of[6] !== '') {
            if (($aimed = $of[6] === 'CARDNAME' ? 'self' : self::costTarget($of[6])) === null) {
                return false;
            }
            $change['spellTargets'] = $aimed;
        }
        $kinds = [];
        // `Angel spells and Human spells`
        foreach (preg_split('/(?<=spells) and /', $of[1]) as $words) {
            if (preg_match('/^spells?$/i', $words) && $of[3] === '') {
                $kinds[] = 'any';
            } else {
                // `Creature spells with flying`, `spells … with flash`
                $words = (string) preg_replace('/\bspells\b/i', 'spell', $words).$of[3];
                $words = (string) preg_replace('/^spell (?=with|that share)/i', 'permanent ', str_replace(' that share ', ' that shares ', $words));
                $named = preg_match('/ chosen | that shares /', $words) === 1;
                $read = ObjectText::read($words, $named) ?? ObjectText::read(lcfirst($words), $named);
                if ($read === null || $read['rest'] !== '') {
                    return false;
                }
                $kinds[] = $read['selector'] === 'permanent' ? 'any' : '{'.preg_replace('/^permanent&/', '', $read['selector']).'}';
            }
        }
        $result['costReductions'][] = ['kind' => $kinds[0], 'who' => [' you cast' => 'yours', ' your opponents cast' => 'opponents', ' enchanted player casts' => 'worn', '' => 'all'][$of[2]]] + (isset($kinds[1]) ? ['orKind' => $kinds[1]] : []) + $change;

        return true;
    }

    /** `Crew 1. Activate only once each turn.`, and another way to pay for crewing it: `You may remove a loyalty counter from a planeswalker you control rather than pay CARDNAME's crew cost.` */
    private static function crewing(string $line): ?array
    {
        $crewed = ['effects' => [['type' => 'crewed', 'self' => true]], 'sorcery' => false];
        if (preg_match('/^Crew (\d+)\. Activate only once each turn\.$/', $line, $m)) {
            return ['text' => $line, 'cost' => ['crew' => (int) $m[1]]] + $crewed + ['once' => true];
        }
        if (! preg_match("/^You may (.+) rather than pay CARDNAME's crew cost\\.$/", $line, $m) || ($cost = self::costOf($m[1])) === null) {
            return null;
        }

        return ['text' => $line, 'cost' => array_filter($cost)] + $crewed + ['once' => false];
    }

    /**
     * What makes other abilities cost more or less: `Activated abilities of
     * creatures you control cost {2} less to activate.`, `Equip abilities you
     * activate that target CARDNAME cost {1} less to activate.`
     */
    private static function abilitiesCost(string $line, array &$result): bool
    {
        // `Equip costs you pay cost {1} less.`, `Abilities you activate that aren't mana abilities cost {2} less to activate.`
        $line = (string) preg_replace([
            '/\b(equip|unlock) costs you pay cost (\S+ (?:less|more))\.$/i',
            "/^((?:During your turn, )?)Abilities (you|your opponents) activate that aren't mana abilities cost ([^.]+)\\./i",
            '/^((?:During your turn, )?)Abilities (you|your opponents) activate (that target .+? )?cost/i',
        ], ['$1 abilities you activate cost $2 to activate.', "\$1Activated abilities of permanents \$2 control cost \$3 unless they're mana abilities.", '$1Activated abilities of permanents $2 control $3cost'], $line);
        // `The first activated ability of an artifact you activate each turn costs {2} less to activate.`
        if (preg_match('/^The first activated ability of an? ([^.]+?) you activate each turn costs (\S+) less to activate\.$/', $line, $m)) {
            $read = ObjectText::read($m[1]);
            if ($read === null || $read['rest'] !== '' || $read['noun'] !== '' || ($change = self::changeBy($m[2], 'less', '')) === null) {
                return false;
            }
            $result['abilityCosts'][] = $change + ['of' => "{{$read['selector']}}", 'first' => true];

            return true;
        }
        $sorts = '(?<sort>equip|boast|exhaust|power-up|loyalty)';
        if (! preg_match("/^(During your turn, )?(?:(?:activated|{$sorts}) abilities(?: of (?<of>.+?))?|(?<own>CARDNAME)'s equip abilit(?:y|ies)|(?<yours>equip|unlock|boast|exhaust|power-up|loyalty) abilities you activate(?<others> of other Equipment)?)(?: that targets? (?<at>CARDNAME|an? .+?))? costs? (?<mana>(?:\{[0-9WUBRGCX]+\})+) (?<way>less|more) to activate(?: (?<when>(?:for each|if it targets) .+?)|(?<where>, where X is .+?))?(?<real> unless they're mana abilities)?\.(?<floor> This effect can't reduce the mana in that cost to less than one mana\.)?$/i", $line, $m)
            || ($change = self::changeBy($m['mana'], strtolower($m['way']), ($m['when'] ?? '') !== '' ? $m['when'] : ($m['where'] ?? ''))) === null) {
            return false;
        }
        if ($m[1] !== '') {
            $change['if'] = 'your_turn';
        }
        if ($m['own'] !== '') {
            $change += ['sort' => 'equip', 'own' => true];
        } elseif ($m['yours'] !== '') {
            $change += ['sort' => strtolower($m['yours']), 'who' => 'yours'] + ($m['others'] !== '' ? ['other' => true] : []);
        } else {
            // `Power-up abilities of other creatures you control`
            if (str_starts_with($m['of'], 'other ') && ! str_starts_with($m['of'], 'other permanents')) {
                [$m['of'], $change['other']] = [substr($m['of'], 6), true];
            }
            // `Activated abilities of creature cards in your graveyard`
            if (preg_match('/^(\w+) cards in your graveyard$/', $m['of'], $there)) {
                [$m['of'], $change['there']] = [$there[1].' you control', GameObject::GRAVEYARD];
            }
            $read = $m['of'] === '' ? ['selector' => 'permanent', 'noun' => '', 'rest' => ''] : (preg_match('/^(other )?permanents( .+)$/', $m['of'], $all) && ! str_contains($m['of'], ' with ') ? ['selector' => $all[1] === '' ? 'permanent' : 'other', 'noun' => '', 'rest' => $all[2]]
                : ObjectText::read((string) preg_replace('/^sources (?=with the chosen name)/', 'permanents ', $m['of']), str_contains($m['of'], ' chosen name')));
            $who = [' you control' => '&you', ' your opponents control' => '&opp', '' => ''][$read['rest'] ?? 'none'] ?? null;
            if ($read === null || $who === null || $read['noun'] !== '') {
                return false;
            }
            $change += ['of' => "{{$read['selector']}{$who}}"] + ($m['sort'] === '' ? [] : ['sort' => strtolower($m['sort'])]);
        }
        $at = in_array($m['at'], ['', 'CARDNAME'], true) ? 'self' : self::costTarget($m['at']);
        if ($at === null || $m['at'] !== '' && isset($change['spellTargets'])) {
            return false;
        }
        $result['abilityCosts'][] = $change + ($m['at'] !== '' ? ['spellTargets' => $at] : []) + (($m['floor'] ?? '') !== '' ? ['floor' => true] : []);

        return true;
    }

    /**
     * `This ability costs {1} less to activate for each Shrine you control.`,
     * said of the ability before it.
     *
     * @param string $text
     *
     * @return array|null
     */
    private static function abilityChange(string $text): ?array
    {
        return preg_match('/^This ability costs ((?:\{[0-9WUBRGCX]+\})+) (less|more) to activate(?: (.+?)|(, where X is .+?))\.$/', $text, $m) ? self::changeBy($m[1], $m[2], $m[3] !== '' ? $m[3] : $m[4]) : null;
    }

    /**
     * How much a cost changes, and when.
     *
     * @param string $mana  Such as `{2}` or `{X}`.
     * @param string $which `less` or `more`.
     * @param string $when  What follows: `if it targets a Spider`, `for each …`, `, where X is …`.
     *
     * @return array|null
     */
    private static function changeBy(string $mana, string $which, string $when): ?array
    {
        $change = [];
        if (($way = ["if it's bargained" => 'bargained', 'if evidence was collected' => 'evidence', 'if CARDNAME was kicked' => 'kicked'][$when] ?? null) !== null) {
            [$change, $when] = [['way' => $way], ''];
        }
        if ($mana === '{X}') {
            if (! str_starts_with($when, ', where X is ') || ($each = self::quantity(substr($when, 13))) === null) {
                return null;
            }

            return ['amount' => $which === 'less' ? 1 : -1, 'each' => $each];
        }
        if (str_contains($mana, 'X') || str_starts_with($when, ', where')) {
            return null;
        }
        preg_match_all('/\{(\w+)\}/', $mana, $symbols);
        $generic = array_sum(array_map('intval', array_filter($symbols[1], 'ctype_digit')));
        $colored = implode('', array_map(fn (string $color) => "{{$color}}", array_filter($symbols[1], fn (string $symbol) => ! ctype_digit($symbol))));
        $change['amount'] = $which === 'less' ? $generic : -$generic;
        if ($colored !== '') {
            $change['colored'] = $colored;
            $change['more'] = $which === 'more';
        }
        if ($when === '') {
            return $change;
        }
        // What it targets: how many, or what there is of the one it targets; see Costs::aimedCount().
        if (preg_match('/^for each (?:(?<beyond>target beyond the first)|(?<colors>color) of the \w+ it targets|(?<kind>[\w ]+) it targets|(?<counter>\S+) counter on the \w+ it targets)$/', $when, $m)) {
            $of = match (true) {
                $m['beyond'] !== '' => 'beyond',
                ($m['colors'] ?? '') !== '' => 'colors',
                ($m['counter'] ?? '') !== '' => "counters {$m['counter']}",
                default => ($read = ObjectText::read($m['kind'])) === null || $read['rest'] !== '' || $read['noun'] !== '' ? null : "{{$read['selector']}}",
            };

            return $of === null ? null : $change + ['each' => "aimed {$of}"];
        }
        if (preg_match('/^for each (.+)$/', $when, $m)) {
            return $m[1] === 'target' ? $change + ['each' => 'targets'] : (($each = self::numberOf($m[1])) === null ? null : $change + ['each' => $each]);
        }
        if (preg_match('/^if it targets (an? \w+) whose controller (has .+)$/', $when, $m)) {
            $whose = self::condition('you '.str_replace([' their ', 'has '], [' your ', 'have '], $m[2]));

            return $whose === null || ($aimed = self::costTarget($m[1])) === null ? null : $change + ['spellTargets' => $aimed, 'whose' => $whose];
        }
        if (preg_match('/^if it targets (.+)$/', $when, $m)) {
            return ($aimed = self::costTarget($m[1])) === null ? null : $change + ['spellTargets' => $aimed];
        }
        $if = match (true) {
            $when === 'during your turn' => 'your_turn',
            $when === 'during your end step' => 'your_turn AND in_end_step',
            (bool) preg_match('/^(?:if|as long as) (.+)$/', $when, $m) => self::condition($m[1]),
            default => null,
        };

        return $if === null ? null : $change + ['if' => $if];
    }

    /** `a creature spell`, `an attacking or tapped creature`, `a permanent you control` … as what a spell targets. */
    private static function costTarget(string $words): ?string
    {
        if ($words === 'enchanted player') {
            return 'cursed';
        }
        // `you or a permanent you control`
        if (str_starts_with($words, 'you or ')) {
            return ($or = self::costTarget(substr($words, 7))) === null ? null : "you|{$or}";
        }
        // `a spell or ability that targets a creature you control with power 7 or greater`
        if (preg_match('/^an? (.+ that targets .+)$/', $words, $m)) {
            return self::onStack($m[1]);
        }
        if (! preg_match('/^an? (.+)$/', $words, $m) || ($read = ObjectText::read($m[1])) === null) {
            return null;
        }
        $who = [' you control' => 'you', " you don't control" => 'opp', ' an opponent controls' => 'opp', '' => ''][$read['rest']] ?? null;

        return $who === null || $read['noun'] !== '' && $who !== '' ? null : ($read['noun'] !== '' ? "{$read['noun']}:" : '')."{{$read['selector']}".($who === '' ? '' : "&{$who}").'}';
    }
}
