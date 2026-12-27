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
 * Reads what a player chooses that is no object: a color, a type, a number,
 * one of several words, or one of several abilities.
 *
 * What is of the chosen color or type is a term of a description,
 * `hued_is_chosen` or `kind_is_chosen`. What is chosen as something resolves
 * is put into the rest of what it does; what is chosen as a permanent enters
 * is asked of that permanent. See {@see WordChoices}.
 *
 * @since 0.8.0
 */
trait ChoiceText
{
    /** What stands for one of several keywords, or kinds of counter, until one is chosen. */
    public const string ONE_OF = 'choose one: ';

    /** What can be chosen, as cards say it, and its key in {@see Game::WORDS}. */
    private const array CHOOSABLE = ['color' => 'color', 'creature type' => 'type', 'basic land type' => 'land type', 'card type' => 'card type'];

    /** The same, for an expression. */
    private const string CHOSEN = '(color|creature type|basic land type|card type)';

    /** Card types a player can choose. */
    private const string CARD_TYPES = 'Artifact|Battle|Creature|Enchantment|Instant|Land|Planeswalker|Sorcery';

    /** Lines about a choice that are said in another way before they are read; see rechosen(). */
    private const string CHOOSING = '/^• [A-Z][a-z]+ — |^As [^.\n]+ enters(?: the battlefield)?, (?:it becomes your choice of|flip a coin|choose an opponent|choose a player\.)|\benters(?: the battlefield)? with your choice of|^As [^.\n]+ enters(?: the battlefield)?, choose [^.]+\. /m';

    /**
     * `choose a creature type`, `choose Khans or Dragons`, `choose a number
     * between 0 and 10`, as a permanent enters.
     *
     * @return string|null What is chosen: a key of {@see Game::WORDS}, and the words to choose from when it says them.
     */
    private static function chosenAsItEnters(string $text): ?string
    {
        if (preg_match('/^an? '.self::CHOSEN.'(?: other than (.+))?$/', $text, $m)) {
            if (! isset($m[2])) {
                return self::CHOOSABLE[$m[1]];
            }
            $but = array_map('ucfirst', self::listed((string) preg_replace('/^an? /', '', $m[2])));

            return $m[1] === 'card type' ? 'card type '.implode('|', array_diff(explode('|', self::CARD_TYPES), $but)) : null;
        }
        if (preg_match('/^a number(?: between (\d+) and (\d+))?$/', $text, $m)) {
            return 'number '.implode('|', range((int) ($m[1] ?? 0), (int) ($m[2] ?? 20)));
        }
        // As rechosen() says it.
        if (preg_match('/^from among (.+)$/', $text, $m)) {
            return 'word '.str_replace('; ', '|', $m[1]);
        }
        if ($text === 'odd or even' || $text === 'land or nonland') {
            return 'word '.str_replace(' Or ', '|', ucwords($text));
        }
        if ($text === 'a permanent type') {
            return 'card type Artifact|Battle|Creature|Enchantment|Land|Planeswalker';
        }
        // `2, 3, or 4 at random`
        if (preg_match('/^((?:\d+, )+or \d+)( at random)?$/', $text, $m)) {
            return (isset($m[2]) ? 'random ' : '').'number '.implode('|', self::listed($m[1]));
        }
        $words = self::listed($text);
        if (count($words) < 2 || preg_grep('/^[A-Z]?[a-z]+$/', $words, PREG_GREP_INVERT) !== []) {
            return null;
        }
        $types = array_map('ucfirst', $words);
        if (array_diff($types, explode('|', self::CARD_TYPES)) === []) {
            return 'card type '.implode('|', $types);
        }

        return preg_grep('/^[A-Z]/', $words, PREG_GREP_INVERT) === [] ? (count($words) > 2 ? 'type ' : 'word ').implode('|', $words) : null;
    }

    /** The parts of `A, B, or C`. */
    private static function listed(string $text): array
    {
        return preg_split('/, (?:or |and )?| or /', $text);
    }

    /**
     * ` of the chosen type`, ` that aren't of the chosen color`, ` with mana value of the chosen quality`.
     *
     * @return array{0: string[], 1: int, 2: bool}|null As for {@see ObjectText::limit()}.
     */
    public static function chosenLimit(string $text): ?array
    {
        if (preg_match('/^ with(out)? (?:an? )?mana values? of the chosen quality(?![\w\'-])/', $text, $m)) {
            return [[(isset($m[1]) ? 'not:' : '').'parity_is_chosen'], strlen($m[0]), false];
        }
        // `Each player chooses a creature type. …`: of any of these.
        if (preg_match('/^ of a type chosen this way(?![\w\'-])/', $text, $m)) {
            return [['kind_is_ever'], strlen($m[0]), false];
        }

        return preg_match('/^ (?:that(?:\'s| is| are|\'re|( isn\'t| aren\'t| is not| are not)) )?of the chosen (color|type|creature type|card type|land type|kind)(?![\w\'-])/', $text, $m)
            ? [[($m[1] !== '' ? 'not:' : '').($m[2] === 'color' ? 'hued_is_chosen' : 'kind_is_chosen')], strlen($m[0]), false] : null;
    }

    /**
     * A line about something chosen, said the way the other readers know:
     * `that type` as `the chosen type`, `spells you cast of the chosen type`
     * as `spells of the chosen type you cast`, and mana of a color chosen for
     * it alone as mana of any one color.
     */
    private static function sayingChosen(string $line): string
    {
        if (preg_match('/\bchoose an? '.self::CHOSEN.'\b/i', $line, $m)) {
            $kind = $m[1] === 'color' ? 'color' : 'type';
            $line = (string) preg_replace('/(?<!any )\bthat '.($kind === 'color' ? 'color' : "(?:{$m[1]}|type)").'\b/', "the chosen {$kind}", $line);
            $line = (string) preg_replace('/\bchoose a color\. (add|target player adds) ([^.]+ mana) of the chosen color\b/i', '$1 $2 of any one color', $line);
            $line = (string) preg_replace('/ an amount of mana of any one color equal to ([^.]+)\./', ' X mana of any one color, where X is $1.', $line);
        }
        if (! str_contains($line, ' the chosen ')) {
            return $line;
        }
        $line = (string) preg_replace('/\b(\w+) (you control|you cast|your opponents control|an opponent controls) of the chosen (color|type)\b/', '$1 of the chosen $3 $2', $line);
        $line = (string) preg_replace('/^Each creature ([^.]+) other than CARDNAME (?=gets|has)/', 'Each other creature $1 ', $line);

        return (string) preg_replace('/(?<=protection from the chosen color\.) This effect doesn\'t remove CARDNAME\.$/', '', $line);
    }

    /**
     * Sentences with what is `of your choice` chosen in one of its own:
     * `Choose a color. Target creature gains protection from the chosen color`.
     *
     * @param string[] $sentences
     *
     * @return string[]
     */
    private static function choosingFirst(array $sentences): array
    {
        $all = [];
        foreach ($sentences as $i => $sentence) {
            // Some of it may have been read already: `becomes the color of your choice` is a keyword by now.
            $words = (string) preg_replace_callback('/'.self::RULED.'/', fn (array $m) => self::$rules[$m[0]]['words'] ?? $m[0], $sentence);
            if (str_contains($words, 'the color or colors of your choice')) {
                // `Target creature becomes the color or colors of your choice until end of turn.`
                array_splice($all, preg_match('/^(?:it|they|that \w+) /i', $sentence) && $all !== [] ? count($all) - 1 : count($all), 0, ['Choose several colors']);
                $all[] = str_replace('the color or colors of your choice', 'the chosen color', $sentence);

                continue;
            }
            $feared = fn (string $words) => preg_match('/\b(?:protection|hexproof) from the /', $words) ? ' for protection' : '';
            if (preg_match('/(?<!or from )\bthe '.self::CHOSEN.' of your choice\b/', $words, $m)) {
                $kind = $m[1] === 'color' ? 'color' : 'type';
                $choose = "Choose a {$m[1]}".$feared($words);
                // Before what `it` is about, which has to be the last thing said.
                array_splice($all, preg_match('/^(?:it|they|that \w+) /i', $sentence) && $all !== [] ? count($all) - 1 : count($all), 0, [$choose]);
                $sentence = str_replace(["the {$m[1]} of your choice", 'that color'], ["the chosen {$kind}", 'the chosen color'], $sentence);
            } elseif (preg_match('/^(?:you may )?choose a color$/i', $sentence)) {
                $sentence .= $feared($sentences[$i + 1] ?? '');
            }
            $all[] = $sentence;
        }

        return $all;
    }

    /**
     * `Choose a color`, for what the sentences after it do.
     *
     * @param string $sentence Without its period.
     *
     * @return array[]|null
     */
    private static function choosingSentence(string $sentence): ?array
    {
        if (preg_match('/^note your life total$/i', $sentence)) {
            return [['type' => 'note_life']];
        }
        if ($sentence === 'Choose several colors') {
            return [['type' => 'choose_word', 'what' => 'colors']];
        }
        // `Choose creature or land`, `Choose a permanent type`.
        if (preg_match('/^choose (from among [^;]+; .+)$/i', $sentence, $m)) {
            return [['type' => 'choose_word', 'what' => (string) self::chosenAsItEnters(lcfirst($m[1]))]];
        }
        if (preg_match('/^choose ((?:a permanent|[a-z]+(?:, [a-z]+)*,? or) [a-z]+)$/i', $sentence, $m) && preg_match('/^card type |^word (?:Odd|Land)/', $what = (string) self::chosenAsItEnters($m[1]))) {
            return [['type' => 'choose_word', 'what' => $what]];
        }
        // Tibalt's Trickery: `Choose 1, 2, or 3 at random.`
        if (preg_match('/^choose ((?:\d+, )+or \d+ at random)$/i', $sentence, $m)) {
            return [['type' => 'choose_word', 'what' => (string) self::chosenAsItEnters($m[1])]];
        }
        if (preg_match('/^choose (?:(a number between \d+ and \d+)|an? '.self::CHOSEN.'( for protection)?)$/i', $sentence, $m) !== 1) {
            return null;
        }

        return [['type' => 'choose_word', 'what' => $m[1] !== '' ? (string) self::chosenAsItEnters($m[1]) : self::CHOOSABLE[$m[2]]] + (isset($m[3]) ? ['fear' => true] : [])];
    }

    /** `protection from black and from red`: one after the other, each a keyword of its own. */
    private static function protections(string $text): string
    {
        while (preg_match('/\b(protection from [^,."]+?)(?:, and|,| and) from /i', $text, $m, PREG_OFFSET_CAPTURE)) {
            $text = substr($text, 0, $m[0][1]).$m[1][0].', protection from '.substr($text, $m[0][1] + strlen($m[0][0]));
        }

        return $text;
    }

    /** What a card has protection from as {@see fromWhat()} reads it, for `Game::protectedFrom()`: `protection from {…}`. */
    private static function protection(string $from): ?string
    {
        $plain = ['white', 'blue', 'black', 'red', 'green', 'colorless', 'artifacts', 'creatures', 'enchantments', 'instants', 'sorceries', 'planeswalkers'];
        if (in_array($from, $plain, true)) {
            return "protection from {$from}";
        }
        $what = self::fromWhat($from);

        return $what === null ? null : 'protection from '.(str_starts_with($what, 'spell ') ? 'spell {'.substr($what, 6).'}' : "{{$what}}");
    }

    /**
     * `You have protection from everything.`: nothing of that can target its
     * controller, and all damage it would deal to them is prevented.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function protectsYou(string $line, array &$result): bool
    {
        // Rule 702.11e: only for spells and abilities of an opponent, and nothing about damage.
        if (preg_match('/^You have hexproof from (\w+)(?: and hexproof from (\w+))?\.$/', $line, $m)) {
            $from = array_map(self::fromWhat(...), array_slice($m, 1));
            if (in_array(null, $from, true)) {
                return false;
            }
            $result['keywords'] = [...$result['keywords'], ...array_map(fn (string $what) => "you protected opp {{$what}}", $from)];

            return true;
        }
        if (! preg_match('/^You have (protection from [^.]+)\.$/', $line, $m)) {
            return false;
        }
        $rules = [];
        foreach (explode(', ', self::protections($m[1])) as $one) {
            if (! str_starts_with($one, 'protection from ') || ($what = self::fromWhat(substr($one, 16))) === null) {
                return false;
            }
            $rules[] = str_starts_with($what, 'spell ') ? 'spell {'.substr($what, 6).'}' : "{{$what}}";
        }
        $result['keywords'] = [...$result['keywords'], ...array_map(fn (string $from) => "you protected {$from}", $rules)];
        $result['triggered'][] = ['text' => $line, 'event' => 'prevent', 'effects' => [], 'rule' => ['to' => ['you'], 'by' => $rules]];

        return true;
    }

    /**
     * What something has protection or hexproof from, as a selector:
     * `black`, `monocolored`, `artifacts and enchantments`, `the chosen color`.
     */
    private static function fromWhat(string $text): ?string
    {
        if ($text === 'spells that are one or more colors') {
            return 'spell not:colorless';
        }
        $known = ['everything' => 'any', 'each of your opponents' => 'opp', 'you' => 'you', 'snow' => 'snow', 'Arcane' => 'sub:Arcane', 'each color' => 'not:colorless', 'colorless' => 'colorless', 'monocolored' => 'monocolored', 'multicolored' => 'multicolored', 'sorceries' => 'sorcery'];
        // Emrakul, the World Anew.
        if ($text === 'spells') {
            return 'spell any';
        }
        if ($text === 'permanents that were cast this turn') {
            return 'permanent&did:cast';
        }
        $terms = [];
        foreach (preg_split('/, and |, | and (?:from )?/', $text) as $one) {
            $term = $known[$one] ?? match (true) {
                (bool) preg_match('/^(?:white|blue|black|red|green)$/', $one) => 'color:'.self::colorLetter($one),
                (bool) preg_match('/^(artifact|creature|enchantment|instant|planeswalker|land)s$/', $one, $m) => $m[1],
                in_array($one, ['the chosen color', 'that color'], true) => 'hued_is_chosen',
                in_array($one, ['the chosen type', 'the chosen card type'], true) => 'kind_is_chosen',
                in_array($one, ['the chosen name', 'the chosen card name'], true) => Selector::counted('called_is', 'names chosen'),
                // Mirror Golem: `each of the exiled card's card types`
                $one === "each of the exiled card's card types" => implode('&', AlikeText::limit(' that shares a card type with the exiled card')[0]),
                $one === 'creatures of the chosen type' => 'creature&kind_is_chosen',
                $one === 'each mana value of the chosen quality' => 'parity_is_chosen',
                $one === 'each mana value other than the chosen number' => 'not:'.Selector::counted('mv_is', 'chosen_number'),
                (bool) preg_match('/^mana value (\d+) or (greater|less)$/', $one, $m) => 'mv_'.($m[2] === 'greater' ? 'ge' : 'le')."_{$m[1]}",
                // `Demons`, `Zombies`: also what is no creature.
                (bool) preg_match('/^[A-Z][a-z]+s$/', $one) && ($type = self::subtypeOf($one)) !== null => self::typeSelector($type),
                // `non-Human creatures`, `creatures your opponents control`
                ($read = ObjectText::read($one)) !== null && $read['noun'] === '' && in_array($read['rest'], ['', ' your opponents control'], true) && ! preg_match(self::LIVE, (string) preg_replace('/\bcounter:/', '', $read['selector']))
                    => $read['selector'].($read['rest'] === '' ? '' : '&opp'),
                default => null,
            };
            if ($term === null) {
                return null;
            }
            $terms[] = $term;
        }

        return implode('|', $terms);
    }

    /**
     * Lines with the names of modes left out: `• Archery — CARDNAME deals 5
     * damage …` after `Choose one —`.
     *
     * @param string[] $lines
     *
     * @return string[]
     */
    private static function withoutModeNames(array $lines): array
    {
        $modes = false;
        foreach ($lines as $i => $line) {
            if (! str_starts_with($line, '•')) {
                $modes = preg_match('/\bchoose [^.]+ —$/iu', $line) === 1;
            } elseif ($modes) {
                $lines[$i] = preg_replace('/^• [A-Z][\w\'’ -]* — (?=[A-Z])/u', '• ', $line);
            }
        }

        return $lines;
    }

    /**
     * `your choice of flying, trample, or haste`, `protection from artifacts
     * or from the color of your choice`: one keyword that stands for them.
     */
    private static function oneOfKeywords(string $text): ?string
    {
        if (preg_match('/^protection from (colorless|artifacts) or from the color of your choice$/', $text, $m)) {
            return self::ONE_OF.implode('|', array_map(fn (string $color) => "protection from {$color}", [$m[1], 'white', 'blue', 'black', 'red', 'green']));
        }
        if (! preg_match('/^your choice of (.+)$/', $text, $m)) {
            return null;
        }
        $keywords = self::listed($m[1]);
        foreach ($keywords as $keyword) {
            if (count(self::keywordList($keyword) ?? []) !== 1 || str_contains($keyword, '|')) {
                return null;
            }
        }

        return count($keywords) < 2 ? null : self::ONE_OF.implode('|', $keywords);
    }

    /**
     * `a flying counter or a first strike counter`, `a counter from among
     * flying and lifelink`: one kind of counter that stands for them.
     */
    private static function oneOfCounters(string $text): ?string
    {
        $kinds = preg_match('/^a counter from among (.+)$/', $text, $m) ? self::listed(str_replace(' and ', ' or ', $m[1]))
            : array_map(fn (string $one) => preg_match('/^an? (.+) counter$/', $one, $m) ? $m[1] : '', self::listed($text));

        return count($kinds) < 2 || preg_grep('/^(?:[+-]\d\/[+-]\d|[a-z]+(?: strike)?)$/', $kinds, PREG_GREP_INVERT) !== [] ? null : self::ONE_OF.implode('|', $kinds);
    }

    /**
     * The text of a card with its choices said in another way: what is so
     * for one of the words chosen from depends on that word.
     *
     * - `• Khans — Whenever …`: CARDNAME has that ability while that is the chosen word.
     * - `As CARDNAME enters, it becomes your choice of a 3/3 creature or …`: so it is one of them.
     * - `CARDNAME enters with your choice of a flying counter or …`: so it enters with one of them.
     *
     * @param string $text
     *
     * @return string
     */
    private static function rechosen(string $text): string
    {
        $if = fn (string $word, string $then) => "As long as the chosen word is {$word}, {$then}";
        if (preg_match('/^As [^.\n]+ enters(?: the battlefield)?, choose ([A-Z]\w+) or ([A-Z]\w+)\.?$/mu', $text)) {
            $text = (string) preg_replace_callback('/^• ([A-Z]\w+) — ([^"\n]+)$/mu', fn (array $m) => $if($m[1], "this permanent has \"{$m[2]}\""), $text);
        }
        $text = (string) preg_replace_callback('/^As ([^.\n]+?) enters(?: the battlefield)?, it becomes your choice of (.+?)(?: in addition to its other types)?\.$/m', function (array $m) use ($if): string {
            $forms = array_map(fn (string $form) => (string) preg_replace('/^an? /', '', $form), preg_split('/, (?:or )?(?=an? )| or (?=an? )/', $m[2]));

            return "As {$m[1]} enters, choose from among ".implode('; ', $forms).".\n".implode("\n", array_map(fn (string $form) => $if($form, "{$m[1]} is a {$form} in addition to its other types."), $forms));
        }, $text);
        // Molten Sentry: which of them, a coin says; see EnteringText::asItEnters().
        $text = (string) preg_replace_callback('/^(As [^.\n]+? enters, flip a coin[^.\n]*\. If the coin comes up heads, [^.\n]+? enters as an? )([^.\n]+)(\. If it comes up tails, )([^.\n]+?) enters as an? ([^.\n]+)\.$/m', function (array $m) use ($if): string {
            return "{$m[0]}\n".implode("\n", array_map(fn (string $form) => $if($form, "{$m[4]} is a {$form} in addition to its other types."), [$m[2], $m[5]]));
        }, $text);
        $text = (string) preg_replace_callback('/^([^.\n]+?) enters(?: the battlefield)? with your choice of ([^.\n]+)\.$/m', function (array $m): string {
            $several = preg_match('/^two different counters on it from among (.+?), (.+?), and (.+)$/', $m[2], $n) === 1;
            $kinds = $several ? [[$n[1], $n[2]], [$n[1], $n[3]], [$n[2], $n[3]]]
                : array_map(fn (string $one) => [(string) preg_replace('/^an? | counters?(?: on it)?$/', '', $one)], self::listed($m[2]));

            return "As {$m[1]} enters, choose from among ".implode('; ', array_map(fn (array $one) => implode(' and ', $one), $kinds)).".\n"
                .implode("\n", array_map(fn (array $one) => "{$m[1]} enters with ".implode(' and ', array_map(fn (string $kind) => (preg_match('/^[aeiou]/', $kind) ? 'an' : 'a')." {$kind} counter", $one)).' on it if the chosen word is '.implode(' and ', $one).'.', $kinds));
        }, $text);
        // Two players: the opponent who is chosen is the only one.
        if (preg_match('/^As [^.\n]+ enters(?: the battlefield)?, choose an opponent\.\n?/m', $text, $m)) {
            $text = str_replace([$m[0], "The chosen player's", "the chosen player's", 'The chosen player', 'the chosen player'], ['', "Each opponent's", "each opponent's", 'Each opponent', 'each opponent'], $text);
        }

        // A player: what is so for that one depends on which of the two it is.
        if (preg_match('/^(As [^.\n]+ enters(?: the battlefield)?), choose a player\.$/m', $text, $m)) {
            $who = [
                'You' => ["the chosen player's" => 'your', 'the chosen player or a permanent they control' => 'you or a permanent you control', 'the chosen player' => 'you'],
                'Opponent' => ["the chosen player's" => "each opponent's", 'the chosen player or a permanent they control' => 'an opponent or a permanent an opponent controls', 'from the chosen player' => 'from each of your opponents', 'the chosen player' => 'each opponent'],
            ];
            $lines = [];
            foreach (explode("\n", str_replace($m[0], "{$m[1]}, choose You or Opponent.", $text)) as $line) {
                // What a chosen player does is said of `you` in other words.
                if (! str_contains($line, 'the chosen player') || preg_match('/the chosen player [a-z]+s\b/', $line)) {
                    $lines[] = $line;
                    continue;
                }
                foreach ($who as $word => $said) {
                    $lines[] = $if($word, preg_match('/^When/', $line) ? 'this permanent has "'.strtr($line, $said).'"' : preg_replace_callback('/^[A-Z](?=[a-z ])/', fn (array $n) => strtolower($n[0]), strtr($line, $said)));
                }
            }
            $text = implode("\n", $lines);
        }

        // `As CARDNAME enters, choose a basic land type. Then you may pay 2 life.`, `… CARDNAME enters with …`: lines of their own.
        return (string) preg_replace_callback(
            '/^(As ([^.\n]+?) enters(?: the battlefield)?), (choose [^.\n]+)\. (?:Then (you may pay .+)|(\2 enters .+))$/mi',
            fn (array $m) => "{$m[1]}, {$m[3]}.\n".($m[4] !== '' ? "{$m[1]}, {$m[4]}" : $m[5]),
            $text
        );
    }
}
