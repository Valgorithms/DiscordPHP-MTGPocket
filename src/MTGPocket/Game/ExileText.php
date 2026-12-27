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
 * Reads what a card says of cards in exile: how many there are, what they
 * are, where they go from there, and that they are copied.
 *
 * `for each creature card exiled this way`, `as long as you own a card in
 * exile`, `the exiled card's power`, `Return all cards exiled with CARDNAME to
 * the battlefield under their owners' control`, `Copy that card. You may cast
 * the copy without paying its mana cost.`
 *
 * Which cards is `WHO {selector}`:
 * - `now`: what the spell or ability has exiled so far, or was exiled to pay
 *   for it;
 * - `with`: what the permanent has exiled (rule 607);
 * - `them`: the first of those two there is, for `the exiled cards`;
 * - `one`: the last of them, for `the exiled card`;
 * - `rest`: what the permanent exiled before;
 * - `you`, `opp`, `its:player` and `all`: whoever's cards are in exile, however
 *   they came there.
 *
 * {@see Exiled} finds them.
 *
 * @since 0.14.0
 */
trait ExileText
{
    /** How a card in exile came there, or whose it is. */
    private const array EXILED_HOW = [
        'exiled this way' => 'now',
        'exiled with (?:CARDNAME|it|him|her)(?:\'s delve ability)?' => 'with',
        'you own in exile' => 'you',
        '(?:your opponents own|an opponent owns) in exile' => 'opp',
        'that player owns in exile' => 'its:player',
        'in exile' => 'all',
    ];

    /** What such a keyword ends with when each of those abilities can be activated only once each turn. */
    public const string ONLY_ONCE = ' once';

    /** What a keyword starts with that gives the activated abilities of cards in exile; a selector follows. */
    public const string EXILED_ABILITIES = 'abilities of exiled ';

    /**
     * What a keyword starts with that stands for each `landwalk` or
     * `protection` that one of others has: of the creature cards in every
     * `grave`, the cards `exiled` with it or the creatures of `yours`; see
     * Changes::settledChanges().
     */
    public const string SHARES = 'every ';

    /** What a keyword starts with that stops spells named as the cards in exile; `opp` or `all` follows. */

    /**
     * `CARDNAME has all activated abilities of all creature cards exiled with it`,
     * `Your opponents can't cast spells with the same name as the exiled card`.
     *
     * @param string $line
     *
     * @return string|null A keyword.
     */
    private static function aboutExiled(string $line): ?string
    {
        if (preg_match('/^CARDNAME has all activated abilities of (?:(the exiled card)|(?:all|each) (.+?))(?<once> only once each turn)?\.$/', $line, $m)) {
            $of = $m[1] !== '' ? 'exile one {any}' : self::exiledCards($m[2]);

            return $of === null ? null : self::EXILED_ABILITIES.substr($of, 6).(isset($m['once']) ? self::ONLY_ONCE : '');
        }

        return null;
    }

    /**
     * The activated abilities a card has, as they are written, for another to have them.
     *
     * @param CardDefinition $card
     *
     * @return string[]
     */
    public static function activatedLines(CardDefinition $card): array
    {
        $land = array_intersect_key(['Plains' => 'W', 'Island' => 'U', 'Swamp' => 'B', 'Mountain' => 'R', 'Forest' => 'G'], array_flip($card->subtypes));

        return [...array_values(array_map(fn (string $color) => "{T}: Add {{$color}}.", $land)), ...array_values(array_filter(self::lines($card), fn (string $line) => preg_match('/^(?:[^":.]+ — )?[^":.—]+: /u', $line) === 1))];
    }

    /** An activated ability, as it is written, that can be activated only once each turn. */
    public static function onceEachTurn(string $line): string
    {
        return match (true) {
            preg_match('/\bonly once(?: each turn)?\.$/', $line) === 1 => $line,
            preg_match('/ Activate only [^.]+\.$/', $line) === 1 => substr($line, 0, -1).' and only once each turn.',
            default => "{$line} Activate only once each turn.",
        };
    }

    /**
     * `creature cards exiled with CARDNAME`, `creatures exiled this way`, `cards you own in exile`.
     *
     * @param string $text
     *
     * @return string|null `exile WHO {selector}`
     */
    private static function exiledCards(string $text): ?string
    {
        if (preg_match('/^(.+?) you own (exiled (?:with .+|this way))$/', $text, $m)) {
            return ($read = self::exiledCards("{$m[1]} {$m[2]}")) === null ? null : substr($read, 0, -1).'&owned}';
        }
        foreach (self::EXILED_HOW as $how => $who) {
            // What else is said of them stands before or after that.
            if (! preg_match("/^(?<what>.+?) {$how}(?<with> (?:with|that has|that have) .+)?$/", $text, $m)) {
                continue;
            }
            $what = str_replace('and/or', 'or', str_replace([' that has ', ' that have '], ' with ', $m['what'].($m['with'] ?? '')));
            // `creature cards with memory counters on them`: any description, and the counter.
            if (preg_match('/^(.* cards?) with (?:an? )?([a-z]+) counters? on (?:it|them)$/', $what, $is) && ($read = self::exiledCards("{$is[1]} exiled this way")) !== null) {
                return "exile {$who} {counter:{$is[2]}&".substr($read, strlen('exile now {'));
            }
            // `a card with a silver counter on it`, `face-up card`, `card with an Adventure`.
            $terms = ! preg_match('/^(?<up>face-up )?(?:foretold )?cards?(?: with (?:(?:an? )?(?<counter>[a-z]+) counters? on (?:it|them)|an (?<adventure>Adventure)))?$/', $what, $is) ? []
                : array_filter([($is['up'] ?? '') === '' ? '' : 'faceup', ($is['counter'] ?? '') === '' ? '' : "counter:{$is['counter']}", isset($is['adventure']) ? 'adventure' : '', str_starts_with($what, 'foretold') ? 'foretold' : '']);
            if ($terms !== []) {
                return "exile {$who} {".implode('&', $terms).'}';
            }
            if (preg_match('/^cards?$/', $what)) {
                return "exile {$who} {any}";
            }
            if (preg_match('/^cards? of the chosen (color|type|card type)$/', $what, $is)) {
                return "exile {$who} {".($is[1] === 'color' ? 'hued' : 'kind').'_is_chosen}';
            }
            // `a card with flying`: any that has it.
            $read = ObjectText::read((string) preg_replace('/^cards? with (?=[a-z ]+$)/', 'permanent card with ', $what), (bool) preg_match('/ (?:named CARDNAME|mana value X(?: or less)?)$/', $what));
            if ($read === null || $read['rest'] !== '' || preg_match(self::MOVING, $read['selector']) || preg_match('/&(?:you|opp)$/', $read['selector']) || $read['noun'] === '' && preg_match(self::LIVE, $read['selector'])) {
                return null;
            }

            return "exile {$who} {{$read['selector']}}";
        }

        return null;
    }

    /**
     * `a creature card was exiled this way`, `there are three or more cards
     * exiled with CARDNAME`, `you own a card in exile`, `the exiled card is a land card`.
     */
    private static function exileCondition(string $text): ?string
    {
        // `… if it devoured a creature`: what it did as it entered, too.
        if (preg_match('/^(?:it|CARDNAME) devoured an? (.+)$/', $text, $m) && ($what = self::whatFits($m[1], false)) !== null) {
            return "counts 1 devoured {{$what}}";
        }
        // All Good Things: for one of the types, none is of another.
        if ($text === 'all cards exiled with CARDNAME share a card type') {
            return implode(' OR ', array_map(fn (string $type) => "NOT counts 1 exile with {not:{$type}}", ['artifact', 'battle', 'creature', 'enchantment', 'instant', 'kindred', 'land', 'planeswalker', 'sorcery']));
        }
        $text = (string) preg_replace('/^there are (?=cards exiled )/', 'there are one or more ', $text);
        // Each way to say it is one of these: `there are MANY WHAT`.
        $text = (string) preg_replace([
            '/^(.+? cards?|.+?)((?: with [^,]+?)?) (?:is|was|are|were|(?:has|have) been) (exiled (?:this way|with (?:CARDNAME|it)(?:\'s delve ability)?))$/',
            '/^(.+ cards? exiled (?:this way|with (?:CARDNAME|it))) (?:has|have) ([^,]+)$/',
            '/^cards with (.+ different mana values) are (exiled with (?:CARDNAME|it))$/',
            '/^(you own|an opponent owns) (.+? cards?) in exile((?: that has [^,]+)?)$/',
        ], ['there are $1 $3$2', 'there are $1 with $2', 'there are $1 among cards $2', 'there are $2 $1 in exile$3'], $text);
        if (preg_match('/^(?:an?|the) (?:(?<one>exiled card)|card (?<how>exiled (?:this way|with (?:CARDNAME|it)))) is an? (?<what>[^,]+?)(?: card)?$/', $text, $m)) {
            $is = $m['one'] !== '' ? self::whatFits($m['what'], false) : null;

            return $m['one'] !== '' ? ($is === null ? null : "counts 1 exile one {{$is}}") : self::exileCondition("there are a {$m['what']} card {$m['how']}");
        }
        if (! preg_match('/^there(?:\'s| is| are) '.self::MANY.'(?<what>.+)$/', $text, $m) || ($many = self::many($m['many'])) === null || $many['other']
            || ($count = str_contains($m['what'], ' among cards exiled ') ? self::numberOf($m['what']) : self::exiledCards($m['what'])) === null) {
            return null;
        }

        return self::counted(fn (int $n) => "counts {$n} {$count}", $many);
    }

    /**
     * `Return the exiled card to the battlefield under its owner's control`,
     * `Put a creature card exiled with CARDNAME onto the battlefield under your control with a finality counter on it`.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function fromExile(string $sentence): ?array
    {
        // `Turn the exiled card face up.`: whatever was put there face down.
        if (preg_match('/^turn (?:the exiled card|all cards exiled with CARDNAME) face up$/i', $sentence)) {
            return ['type' => 'from_exile', 'of' => 'with {any}', 'to' => 'up'];
        }
        $sentence = (string) preg_replace('/^choose (an? .*?cards?) at random (exiled with CARDNAME) and put it /i', 'put $1 at random $2 ', $sentence, 1, $random);
        // `a card that has an Adventure that player owns from exile`, `a face-up exiled card they own`: the opponent's.
        $sentence = (string) preg_replace_callback('/\b(an? (?:face-up )?)(?:exiled )?(card.*?) (you|they|that player) owns?( with .+?)?( from exile)?(?= into )/i', fn (array $m) => $m[1].$m[2].($m[3] === 'you' ? ' you own' : ' your opponents own').' in exile'.($m[4] ?? ''), $sentence);
        if (! preg_match('/^(?<may>you may )?(?:return|put) (?<which>.+?) (?<where>(?:to|onto|into|on the bottom) .+)$/i', $sentence, $m) || ! preg_match('/\bexiled?\b/', $m['which'])) {
            return null;
        }
        $which = str_replace(' at random ', ' ', $m['which']);
        $pick = false;
        if (preg_match('/^the exiled (?:(cards|creatures)|card|creature)$/i', $which, $all)) {
            $of = isset($all[1]) ? 'them {any}' : 'one {any}';
        } elseif (preg_match('/^(?:each|all) other (.+)$/i', $which, $all) && str_starts_with((string) $of = self::exiledCards($all[1]), 'exile with ')) {
            $of = 'rest '.substr($of, 11);
        } elseif (preg_match('/^(all|each|the|an?) (.+)$/i', $which, $all) && ($of = self::exiledCards($all[2])) !== null) {
            [$of, $pick] = [substr($of, 6), strtolower($all[1])[0] === 'a' && strtolower($all[1]) !== 'all'];
        } else {
            return null;
        }
        // Without a choice among them, whether to do it is asked as of any other effect.
        if (! $pick && $m['may'] !== '' || $random > 0 && ! $pick) {
            return null;
        }
        $to = self::placeFromExile($m['where']);

        return $to === null ? null : ['type' => 'from_exile', 'of' => $of] + $to + ($pick ? ['pick' => $random > 0 ? 'random' : ($m['may'] !== '' ? 'may' : 'one')] : []);
    }

    /**
     * Where a card in exile goes, and how it arrives.
     *
     * @param string $where `onto the battlefield tapped under your control`, `into its owner's hand`.
     *
     * @return array|null
     */
    private static function placeFromExile(string $where): ?array
    {
        $whose = "(?:your|its owner's|their owners?'s?|their|that player's)";
        $to = match (true) {
            (bool) preg_match('/^(?:to|onto) the battlefield\b(?<how>.*)$/', $where, $place) => 'battlefield',
            (bool) preg_match("/^(?:to|into) {$whose} hands?$/", $where) => 'hand',
            (bool) preg_match("/^into {$whose} graveyards?$/", $where) => 'graveyard',
            (bool) preg_match("/^on the bottom of {$whose} librar(?:y|ies)(?: in (?:a random|any) order)?$/", $where) => 'bottom',
            (bool) preg_match("/^into {$whose} library$/", $where) => 'shuffled',
            default => null,
        };
        $how = $to === 'battlefield' ? self::howItEnters($place['how']) : [];

        return $to === null || $how === null ? null : ['to' => $to] + (($how['under'] ?? '') === 'owner' ? ['owner' => true] : []) + array_diff_key($how, ['under' => 0]);
    }

    /**
     * `Copy it. You may cast the copy`: one sentence, about the cards as if they were cast themselves.
     *
     * @param string[] $sentences
     *
     * @return string[]
     */
    private static function copiesTogether(array $sentences): array
    {
        $found = [];
        foreach ($sentences as $sentence) {
            $last = array_key_last($found);
            if ($last !== null && ($found[$last] === 'Choose a card exiled with CARDNAME' || stripos($found[$last], 'Choose an exiled card ') === 0 || preg_match('/^Choose an? .+ card (?:exiled this way|from among them|in that hand) and copy it(?: \w+ times)?$/i', $found[$last])) && preg_match('/^You may (?:play|cast) (?:that card|it|the cop(?:y|ies)) /', $sentence)) {
                $found[$last] .= '. '.$sentence;
            } elseif ($last !== null && preg_match('/^(?:then )?copy (?:it|them|(?:that|those|the exiled) cards?|(?:each|a|the other) card exiled with CARDNAME|each instant or sorcery card exiled with CARDNAME)(?: twice| \w+ times| X times, where X is .+| for each .+)?$/i', $found[$last]) && preg_match('/^(?:then )?you may cast /i', $sentence)) {
                $found[$last] .= '. '.$sentence;
            } elseif ($last !== null && preg_match('/^If you (?:do|don\'t), /', $sentence) && preg_match('/\bcopy .*\byou may cast the cop(?:y|ies)\b[^.]*$/i', $found[$last]) && self::castCopies("{$found[$last]}. {$sentence}") !== null) {
                $found[$last] .= '. '.$sentence;
            } else {
                $found[] = $sentence;
            }
        }

        return $found;
    }

    /**
     * What `Copy it. You may cast the copy without paying its mana cost.` lets its controller play.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function castCopies(string $sentence): ?array
    {
        // `Choose an exiled card an opponent owns with a void counter on it. You may play it this turn …`
        if (preg_match('/^Choose an exiled card (?<whose>an opponent owns|you own)(?: with an? (?<counter>\w+) counter on it)?\. (?<may>.+)$/i', $sentence, $m)) {
            $rule = self::mayPlay($m['may']);

            return ($rule[1] ?? null) !== strlen($m['may']) ? null
                : ['type' => 'may_play', 'of' => ($m['whose'] === 'you own' ? 'you' : 'opp').' {'.($m['counter'] === '' ? 'any' : "counter:{$m['counter']}").'}', 'choose' => true] + $rule[0];
        }
        // `Choose an instant or sorcery card exiled this way and copy it three times. You may cast the copies …`
        if (preg_match('/^Choose an? (?<kind>.+ card) (?<from>exiled this way|from among them|in that hand) and copy it(?: (?<times>\w+) times)?\. (?<may>.+)$/i', $sentence, $m)) {
            $rule = self::castCopies('Copy it. '.$m['may']);
            $kind = self::searchedKind($m['kind']);
            $times = $m['times'] === '' ? 1 : self::amount($m['times']);

            return $rule === null || $kind === null || ! is_int($times) || isset($rule['filter']) ? null : ['choose' => true, 'filter' => $kind] + ($times > 1 ? ['copies' => $times] : []) + ($m['from'] === 'in that hand' ? ['shown' => true] + array_diff_key($rule, ['exiled' => true]) : $rule);
        }
        // `Choose a card exiled with CARDNAME. You may play that card this turn.`
        if (preg_match('/^Choose a card exiled with CARDNAME\. (.+)$/i', $sentence, $m)) {
            $rule = self::mayPlay($m[1]);

            return ($rule[1] ?? null) !== strlen($m[1]) ? null : ['type' => 'may_play', 'linked' => true, 'choose' => true] + $rule[0];
        }
        if (! preg_match('/^(?:then )?copy (?<which>it|them|(?:that|those|the exiled) cards?|(?:each|a|the other) card exiled with CARDNAME|each instant or sorcery card exiled with CARDNAME)(?<times> twice| (?:\w+|X) times(?:, where X is (?<count>.+?))?| for each (?<each>.+?))?(?:\.|,)? (?:then )?(?<may>you may cast .*?\bthe cop(?:y|ies)\b.*)$/is', $sentence, $m)) {
            return null;
        }
        $may = (string) preg_replace(['/\b(any number|up to \w+|one) of the copies\b/i', '/\bthe copies\b/i', '/\bthe copy\b/i'], ['$1 of COPIES', 'those cards', 'that card'], $m['may']);
        $may = str_replace(['one of COPIES', 'of COPIES'], ['one of those cards', 'spells from among those cards'], str_ireplace('any number of COPIES', 'any number of spells from among those cards', $may));
        $rule = self::mayPlay($may);
        if ($rule === null || $rule[1] !== strlen($may) || $rule[0]['lasts'] !== 'now' || isset($rule[0]['else'])) {
            return null;
        }

        // `Copy that card X times, where X is …`
        $times = match (true) {
            ($m['count'] ?? '') !== '' => self::quantity($m['count']),
            ($m['each'] ?? '') !== '' => self::numberOf($m['each']),
            ($m['times'] ?? '') === '' => 1,
            trim($m['times']) === 'twice' => 2,
            default => self::amount(explode(' ', trim($m['times']))[0]),
        };
        if ($times === null || $times === 'X') {
            return null;
        }

        return ['type' => 'may_play'] + ($times === 1 ? [] : ['copies' => $times]) + match (strtolower($m['which'])) {
            'each card exiled with cardname' => ['linked' => true],
            'each instant or sorcery card exiled with cardname' => ['linked' => true, 'filter' => 'instant|sorcery'],
            'a card exiled with cardname' => ['linked' => true, 'choose' => true],
            // Spellweaver Helix: than the one with the name of the spell this is about.
            'the other card exiled with cardname' => ['linked' => true, 'choose' => true, 'besides' => '{called_is_#that,named}'],
            'the exiled card' => ['of' => 'one {any}'],
            'the exiled cards' => ['of' => 'them {any}'],
            default => ['exiled' => true],
        } + ['copy' => true, 'else' => 'gone'] + $rule[0];
    }

    /**
     * `As long as a card exiled with CARDNAME has flying, CARDNAME has flying.
     * The same is true for first strike and haste.`, once for each keyword.
     *
     * @param string $line
     *
     * @return string[]
     */
    private static function sameForEach(string $line): array
    {
        // `If that creature has haste and CARDNAME doesn't, put a haste counter on CARDNAME. Do the same for flying, first strike, …`
        if (preg_match('/^(?<before>.+ )(?<does>If that creature has (?<kw>[a-z]+(?: strike)?) and CARDNAME doesn\'t)(?<then>, put a \k<kw> counter on CARDNAME\. )Do the same for (?<more>[a-z][a-z, ]+)\.$/', $line, $m)) {
            return [$m['before'].implode(' ', array_map(fn (string $keyword) => rtrim(str_replace([$m['kw'], ' a indestructible '], [$keyword, ' an indestructible '], "{$m['does']} have {$m['kw']}{$m['then']}")), [$m['kw'], ...preg_split('/,? and |, /', $m['more'])]))];
        }
        if (! preg_match('/^(?<all>.+)\. The same is true for (?<more>[a-z]+[a-z, ]*)\.$/', $line, $m) || ! preg_match('/^(?<on>(?:At|When|Whenever) [^,]+, )?(?<does>.*\b(?:has|have|gains?) (?<kw>[a-z]+(?: strike)?)\b.*)$/', $m['all'], $said)
            || substr_count($said['does'], $said['kw']) !== 2 || preg_match('/\bspells?\b/', $m['more'])) {
            return [$line];
        }
        // `If a creature card with flying was exiled with CARDNAME's delve ability, CARDNAME has flying`: for as long as it is there.
        $said['does'] = (string) preg_replace('/^If (?=[^,]+, CARDNAME has )/', 'As long as ', $said['does']);
        if (! preg_match('/(?:^As long as | as long as | if )([^,]+)(?:, |$)/', $said['does'], $if) || self::staticCondition($if[1]) === null) {
            return [$line];
        }
        // Which landwalk or protection is not said, so it is whichever those have; see SHARES.
        $among = match (true) {
            str_contains($if[1], ' in a graveyard') => ['grave', 'there are one or more creature cards in all graveyards'],
            str_contains($if[1], ' exiled with CARDNAME ') => ['exiled', 'a card is exiled with CARDNAME'],
            str_starts_with($if[1], 'a creature you control ') => ['yours', 'you control a creature'],
            default => null,
        };
        if ($among === null && preg_match('/\b(?:landwalk|protection)\b/', $m['more'])) {
            return [$line];
        }
        $each = array_map(fn (string $keyword) => in_array($keyword, ['landwalk', 'protection'], true)
            ? str_replace([$if[1], $said['kw']], [$among[1], self::SHARES."{$keyword} of {$among[0]}"], $said['does']).'.'
            : str_replace($said['kw'], $keyword, $said['does']).'.', [$said['kw'], ...preg_split('/,? and |, /', $m['more'])]);

        return $said['on'] === '' ? $each : [$said['on'].implode(' ', [$each[0], ...array_map(ucfirst(...), array_slice($each, 1))])];
    }
}
