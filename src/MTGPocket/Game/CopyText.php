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
 * Reads what is copied and how the copy differs: `a token that's a copy of
 * target creature you control, except it's a 1/1 green Frog and it has haste`.
 *
 * The differences are part of what is copied from the copy (rule 707.9), so
 * they are written on its card; see {@see Copies::exceptedCard()}.
 *
 * @since 0.8.0
 */
trait CopyText
{
    /** What one `for each` is about, once it is named. */
    private const string COPY_OF_IT = '(?:it|that (?:card|creature|permanent|artifact|enchantment|land|token)|the exiled card)';

    /** What a keyword starts with that has others enter as a copy: `self` or `host`, and a selector. */
    public const string ENTER_AS = 'enter as ';

    /** How long something is a copy; see {@see self::lastsUntil()}. */
    private const string COPY_LASTS = '(?:until (?:end of turn|your next turn|CARDNAME leaves the battlefield)|for as long as CARDNAME remains (?:attached to it|on the battlefield))';

    /**
     * One wording for what several say of copies, over a whole text.
     *
     * @param string $text
     *
     * @return string
     */
    private static function copiedInWords(string $text): string
    {
        if (! preg_match('/\bcop(?:y|ies)\b/', $text)) {
            return $text;
        }
        // `Until your next turn, CARDNAME becomes a copy of up to one target creature, except …`: how long, after what it becomes.
        $text = (string) preg_replace_callback(
            '/(?<=^|\. |, |: |— )(?<lasts>'.self::COPY_LASTS.'), (?<who>(?:you may have )?[^,.":]+?) (?<be>becomes?) a copy of (?<of>[^."]+?)(?<except>, except [^.]+?(?:"[^"]+")?)?\.(?= |$)/im',
            fn (array $m) => (ctype_upper($m['lasts'][0]) ? ucfirst($m['who']) : $m['who'])." {$m['be']} a copy of {$m['of']} ".lcfirst($m['lasts']).($m['except'] ?? '').'.',
            $text
        );

        return (string) preg_replace([
            // `When CARDNAME enters attached to a creature, each other nontoken creature you control becomes a copy of that creature.`
            '/\bWhen CARDNAME enters attached to a creature, ([^."]+? (?:a copy|copies) of )that creature\b/',
            // `copy the next spell you cast this turn when you cast it`
            '/\b([Cc]opy) the next ((?:[^,."]+ )?spell(?: with [^,."]+?)?) you cast this turn when you cast it\./',
            // `Copy target instant or sorcery spell, then return it to its owner's hand. You may choose new targets for the copy.`
            "/\\b(Copy (target [^,.]+? spell)), then (return) it (to its owner's hand\\.) (You may choose new targets for the copy\\.)/",
            // `When you cast CARDNAME, copy it if you control an artifact, then copy it if you control an enchantment.`
            '/\bcopy it if ([^,."]+), then copy it if ([^,."]+)\./',
            // `you may copy CARDNAME and may choose a new target for that copy`
            '/\b(copy CARDNAME) and may choose (?:a new target|new targets) for (?:the|that) copy\b/',
            // `Exile up to one target instant card from your graveyard. If you do, copy it. You may cast the copy.`: with none exiled, there is no copy.
            '/\. If you do, (copy (?:it|that card|them|those cards)\. You may cast )/',
            '/\b([Yy])ou may copy ((?:a|the other) card exiled with CARDNAME)\. If you do, y(ou may cast the copy\b)/',
            '/\b([Cc]opy )(?:them|those exiled cards)(?=\. You may cast )/',
            // `Whenever you cast an Adventure instant or sorcery spell, copy it.`
            '/\ban Adventure (instant or sorcery spell)(?=, copy )/',
            '/\bChoose (an? [^.,]+)\. (Target [^.,]+? becomes a copy of )that creature\b/',
            // `CARDNAME becomes a copy of target creature you control. Prevent all damage that would be dealt to him this turn.`
            '/\b(CARDNAME becomes a copy of [^."]+\. Prevent all damage that would be dealt to )(?:him|her|it)\b/',
            // `For each of X target permanents, create X tokens that are copies of that permanent.`
            '/\bFor each of ((?:up to )?\w+ target [^,.]+), (?=create )/',
            // `You may exile a creature card from your graveyard. If you do, create a token that's a copy of that card`
            "/\\b((?:exile (?:an? (?:[\\w-]+ )*card from (?:your|a) graveyard(?: at random)?|it from your graveyard))(?:\\. If you do, |, then |\\. |\\. If an? [\\w-]+ card was exiled this way, )(?:you may )?(?:create [^.\"]*?|(?:have )?CARDNAME becomes? a )copy of )(?:that card|it)\\b/i",
            '/\b(create \w+) (tokens that are copies of [^,."]+?) and that are tapped and attacking\b/i',
            '/\b(cop(?:y|ies) of target [^,."]+? card) in (your|a) graveyard (with mana value X)(?=[,.])/',
            '/(?<=^|\. )You create (?=an? .*?token that\'s a copy of)/m',
        ], ["When CARDNAME enters, if it's attached to a creature, \$1enchanted creature", 'when you next cast a $2 this turn, copy it.', '$1. $5 Return that spell $4', 'copy it if $1. If $2, copy it.', '$1 with new targets', '. Then $1', 'Copy $2. Y$3', '$1those cards', 'an $1 that has an Adventure', '$2$1', '$1CARDNAME', 'Choose $1. For each of them, ', '$1the exiled card', '$1 tapped and attacking $2', '$1 $3 from $2 graveyard', 'Create '], $text);
    }

    /**
     * `Create two tapped tokens that are copies of …`, `For each creature token
     * you control, create a token that's a copy of that creature` as an effect.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function copiedToken(string $sentence): ?array
    {
        if (preg_match('/^For each ([^,]+), (create .+? (?:a copy|copies) of) '.self::COPY_OF_IT.'(?=,|$)(.*)$/i', $sentence, $m)) {
            $one = self::copiedToken("{$m[2]} CARDNAME{$m[3]}");
            // `for each creature card exiled this way`
            $did = $one === null || ! preg_match('/ this way$| in exile\b/', $m[1]) ? null : self::quantity("the number of {$m[1]}");
            if (str_starts_with((string) $did, 'did ')) {
                return ['type' => 'each_done', 'did' => $did, 'effects' => [['sameTarget' => true] + array_diff_key($one, ['self' => true])]];
            }
            // `Whenever one or more tokens your opponents control enter, for each of them, …`
            if (preg_match('/^(\w+) of that crowd$/', $m[1], $crowd) && ($which = self::whatFits($crowd[1])) !== null) {
                return $one === null ? null : ['of' => "{{$which}&one_is_#crowd}"] + array_diff_key($one, ['self' => true]);
            }
            // `for each other nonland permanent you control`
            $each = $did ?? self::whatIsCopied((string) preg_replace('/^other /', '', $m[1], 1, $other)) ?? self::oneCopied($m[1]);
            $each = ($other ?? 0) === 1 && $each !== null && ! str_contains($each, 'other') ? "other&{$each}" : $each;
            if ($one === null || $each === null) {
                return null;
            }

            return ['of' => $did ?? "{{$each}}"] + array_diff_key($one, ['self' => true]);
        }
        if (! preg_match("/^create (\\w+) (tapped(?: and attacking)? )?tokens? that(?:'s a copy| are copies) of ([^,]+?)( and that's tapped and attacking)?(?:, except (.+))?$/i", $sentence, $m) || ($count = self::amount($m[1])) === null) {
            return null;
        }
        $of = self::copySource($m[3]);
        $except = ($m[5] ?? '') === '' ? [] : self::copyExceptions($m[5]);
        if ($of === null || $except === null) {
            return null;
        }
        $how = $m[2].($m[4] ?? '');

        return ['type' => 'copy_token'] + $of + ($count === 1 ? [] : ['amount' => $count])
            // Until end of turn is as long as it matters.
            + ($except === ['text' => 'Haste'] ? ['haste' => true] : ($except === [] ? [] : ['except' => $except]))
            + ($how === '' ? [] : [str_contains($how, 'attacking') ? 'attacking' : 'tapped' => true]);
    }

    /**
     * `nontoken creature you control` as a selector.
     *
     * @param string $words
     *
     * @return string|null
     */
    private static function whatIsCopied(string $words): ?string
    {
        // A longer description that stands in; see DescribedText.
        if (preg_match('/^Zz[a-z]$/', $words)) {
            return $words;
        }
        // `creature card in your graveyard`
        if (preg_match("/^(.+) card in (your|a|an opponent's) graveyard$/", $words, $m)) {
            return ($fits = self::whatFits($m[1], false)) === null ? null : self::WHOSE_GRAVEYARD[$m[2]].'&'.Selector::ofCard($fits);
        }
        $words = (string) preg_replace('/ you control$/', '', $words, 1, $yours);
        $fits = self::whatFits($words);
        // `any creature on the battlefield with mana value less than or equal to the amount of mana spent to cast CARDNAME`
        $read = $fits === null ? ObjectText::read($words, true) : null;
        $fits ??= $read !== null && $read['rest'] === '' && $read['noun'] === '' ? $read['selector'] : null;

        return $fits === null ? null : $fits.($yours === 1 ? '&you' : '');
    }

    /**
     * What is copied: CARDNAME, what it is attached to, a target, or what the
     * event was about (`THATONE`; see {@see TriggerText::triggerBody()}).
     *
     * @param string $words
     *
     * @return array|null
     */
    private static function copySource(string $words): ?array
    {
        if (preg_match('/^up to one (target .+)$/', $words, $m) && ! isset(self::TARGETS[strtolower($words)])) {
            return ($one = self::copySource($m[1])) === null || ! isset($one['target']) ? null : ['target' => "?{$one['target']}"];
        }
        $words = (string) preg_replace('/^(target .+ card) in (?=your graveyard$|a graveyard$)/i', '$1 from ', $words);

        return match (true) {
            $words === 'CARDNAME' => ['self' => true],
            $words === 'THATONE' => ['entering' => true],
            $words === 'the exiled card' => ['exiled' => 'one {any}'],
            // `a creature card exiled with it`: its player chooses which.
            (bool) preg_match('/^an? (.+ exiled with (?:CARDNAME|it))$/', $words, $m) => ($of = self::exiledCards($m[1])) === null ? null : ['exiled' => substr($of, 6)],
            (bool) preg_match('/^(?:enchanted|equipped) (?:creature|artifact|permanent|enchantment|land)$/', $words) => ['enchanted' => true],
            ($kind = self::TARGETS[strtolower($words)] ?? null) !== null => self::isPermanentTarget($words) || preg_match('/_card_(?:yours|graveyard)/', $kind) ? ['target' => $kind] : null,
            // `target creature card exiled with it`
            (bool) preg_match('/^target (.+ card exiled with (?:CARDNAME|it))$/', $words, $m) => ($kind = self::inExile($m[1])) === null ? null : ['target' => $kind],
            // `target creature card in exile with a memory counter on it`
            (bool) preg_match('/^target (.+ card)( you own)? in exile( with .+)?$/', $words, $m) => ($kind = self::inExile("{$m[1]}".($m[2] ?? '').($m[3] ?? '').' from exile')) === null ? null : ['target' => $kind],
            // `a creature you control`, `another creature you control`: chosen, but not targeted.
            (bool) preg_match('/^an?(other)? (.+ (?:you control|an opponent controls|on the battlefield))$/', $words, $m) => ($which = self::oneCopied($m[2])) === null ? null : ['among' => $which.(($m[1] ?? '') === '' ? '' : '&other')],
            default => null,
        };
    }

    /** `nonlegendary enchantment you control` as a selector. */
    private static function oneCopied(string $words): ?string
    {
        if (str_ends_with($words, ' you control') && ($which = self::whatIsCopied($words)) !== null) {
            return $which;
        }
        $read = ObjectText::read((string) preg_replace('/ on the battlefield$/', '', $words));

        return $read === null || $read['rest'] !== '' ? null : $read['selector'];
    }

    /**
     * `CARDNAME becomes a copy of target land, except it has this ability`,
     * `Each other creature becomes a copy of …`.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function becomesCopy(string $sentence): ?array
    {
        $lasts = '(?: (?<%s>'.self::COPY_LASTS.'))?';
        // An event about combat damage has its creature as a target; see TriggerText.
        if (preg_match('/^target creature becomes a copy of CARDNAME$/i', $sentence)) {
            return ['type' => 'become_copy', 'target' => 'creature', 'who' => 'that', 'from' => 'self'];
        }
        if (! preg_match('/^(?<who>CARDNAME|THATONE|(?:[Ee]nchanted|[Ee]quipped) creature|[Ee]ach [^,]+?|[^,]+? you control(?: other than CARDNAME)?|[Oo]ther [^,]+? you control) becomes? (?:a copy|copies) of (?<of>(?:(?!, except ).)+?)'.sprintf($lasts, 'for').'(?:, except (?<except>.+?))?'.sprintf($lasts, 'until').'$/', $sentence, $m)) {
            return null;
        }
        $m += ['for' => '', 'except' => '', 'until' => ''];
        $of = self::copySource($m['of']);
        $except = $m['except'] === '' ? [] : self::copyExceptions($m['except']);
        $group = null;
        if (preg_match('/^(?<other>(?:each )?other |each |)(?<what>.+?)(?<but> other than CARDNAME)?$/i', $m['who'], $who) && ! preg_match('/^(?:CARDNAME|THATONE|enchanted|equipped)\b/i', $m['who'])) {
            if (($group = self::whatIsCopied($who['what']) ?? self::oneCopied($who['what'])) === null) {
                return null;
            }
            // Not the one that is copied, nor the one that says so.
            $group = (preg_match('/other /i', $who['other']) ? 'other&' : '').$group;
        }
        if ($of === null || isset($of['self']) && $m['who'] === 'CARDNAME' || $except === null) {
            return null;
        }
        $until = $m['for'].$m['until'];

        return ['type' => 'become_copy'] + match (true) {
            // `that creature becomes a copy of CARDNAME`: what the event is about is what becomes it.
            $m['who'] === 'THATONE' => ['entering' => true, 'who' => 'that', 'from' => array_key_first($of)],
            (bool) preg_match('/^e(?:nchant|quipp)ed/i', $m['who']) => ['who' => 'host'],
            $group !== null => ['who' => "{{$group}}"] + (($who['but'] ?? '') === '' ? [] : ['but' => true]),
            default => [],
        } + $of + ($until === '' ? [] : ['until' => match ($until) {
            'until end of turn' => 'end',
            'until CARDNAME leaves the battlefield' => 'stays',
            'for as long as CARDNAME remains attached to it' => 'aura',
            default => (string) self::lastsUntil($until),
        }]) + ($except === [] ? [] : ['except' => $except]);
    }

    /**
     * `Target artifact you control becomes a copy of another target creature`:
     * the one that becomes it is chosen first.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function targetBecomesCopy(string $sentence): ?array
    {
        // `Choose a nonlegendary creature on the battlefield. Target creature becomes a copy of that creature until end of turn.`; see copiedInWords().
        if (preg_match('/^(target [^,]+?) becomes (a copy of an? (?!second ).+)$/i', $sentence, $m) && ($copy = self::becomesCopy("CARDNAME becomes {$m[2]}")) !== null && isset($copy['among'])
            && ($who = self::sentenceEffects('Choose '.lcfirst($m[1]))) !== null && count($who) === 1 && $who[0]['type'] === 'chosen') {
            return [$who[0], ['with' => 'previous'] + $copy];
        }
        if (! preg_match('/^(?<who>target [^,]+?) becomes (?<copy>a copy of (?<other>(?:up to one )?(?:an)?other |a second )?target .+)$/i', $sentence, $m)
            || ($who = self::sentenceEffects('Choose '.lcfirst($m['who']))) === null || count($who) !== 1 || $who[0]['type'] !== 'chosen' || ! isset($who[0]['target'])
            // Each of the two is read on its own, however long its description is.
            || ($copy = self::sentenceEffects('CARDNAME becomes '.(string) preg_replace('/^a copy of (?:(up to one )?(?:an)?other|a second) target /', 'a copy of $1target ', $m['copy']))) === null
            || count($copy) !== 1 || $copy[0]['type'] !== 'become_copy' || ! isset($copy[0]['target'])) {
            return null;
        }

        return [$who[0] + (($m['other'] ?? '') === '' ? [] : ['distinctTargets' => 2]), ['with' => 'previous'] + $copy[0]];
    }

    /**
     * What becomes a copy of what, when one of the two was aimed at before:
     * `Until end of turn, it becomes a copy of up to one other target creature`,
     * `Any number of target creatures you control each become a copy of that creature`.
     *
     * @param string  $sentence
     * @param array[] $effects  What came before, the last with a target.
     *
     * @return bool
     */
    private static function aimedCopies(string $sentence, array &$effects): bool
    {
        $last = array_key_last($effects);
        // `Target creature you control gains hexproof until end of turn. Untap that creature. Until end of turn, it becomes a copy of …`
        for ($aimed = $last; ! isset($effects[$aimed]['target']) && $aimed > 0; $aimed--);
        // `You may have creatures you control become copies of that creature until end of turn.`
        if (preg_match('/^You may have ((?!CARDNAME)[^,]+? become (?:a copy|copies) of that (?:creature|artifact|permanent|land|card)\b.*)$/', $sentence, $m)) {
            $copy = self::becomesCopy(ucfirst((string) preg_replace('/ of \Kthat \w+/', 'THATONE', $m[1], 1)));
            if ($copy === null) {
                return false;
            }
            $effects[] = ['type' => 'optional_cost', 'text' => $sentence, 'mana' => '', 'items' => [], 'then' => [['sameTarget' => true] + array_diff_key($copy, ['entering' => true])], 'sameTarget' => true];

            return true;
        }
        if (preg_match('/^(?:It|That (?:creature|artifact|permanent|land)) (becomes a copy of (?:up to one )?(?:(?:an)?other |a second )?target .+)$/', $sentence, $m) && ! isset($effects[$aimed]['distinctTargets'])
            && ($two = self::targetBecomesCopy("Target creature {$m[1]}")) !== null) {
            $effects[$aimed] += array_intersect_key($two[0], ['distinctTargets' => true]);
            $effects[] = $two[1];

            return true;
        }
        if (! preg_match('/^(?<who>(?:any number of |up to \w+ |\w+ )?(?:other )?target [^,]+?) (?:each )?becomes? (?<copy>a copy of) that (?:creature|artifact|permanent|land)(?<rest>(?: until|,).*)?$/i', $sentence, $m)
            || ($copy = self::becomesCopy('CARDNAME becomes a copy of THATONE'.($m['rest'] ?? ''))) === null
            || ($aims = self::effects('Choose '.lcfirst($m['who']).'.')) === null || array_filter($aims, fn (array $aim) => $aim['type'] !== 'chosen' || ! isset($aim['target'])) !== []) {
            return false;
        }
        foreach ($aims as $aim) {
            $effects[] = ['with' => 'previous', 'who' => 'that', 'from' => 'with'] + array_diff_key($copy, ['entering' => true]) + $aim;
        }

        return true;
    }

    /**
     * `You may have CARDNAME enter tapped as a copy of any land card in a graveyard, except …`
     *
     * @param string $line
     *
     * @return array{of: string, graveyard: bool, tapped: bool, except: array, if?: string, exiles?: bool, ends?: bool}|null
     */
    private static function entersAsCopy(string $line): ?array
    {
        $line = (string) preg_replace('/^(?:'.self::ABILITY_WORDS.') — /u', '', $line);
        // `When you do, exile that card.`; `As CARDNAME enters, you may have it become a copy of any creature on the battlefield until end of turn, except …`
        $line = (string) preg_replace('/(?<= in addition to its other types)\\. When you do, exile that card\\.$/', '.', $line, 1, $exiles);
        $line = (string) preg_replace('/^As CARDNAME enters, you may have it become (a copy of [^,.]+? on the battlefield) until end of turn(?=[,.])/', 'You may have CARDNAME enter as $1', $line, 1, $ends);
        if (! preg_match('/^(?:If ([^,]+), )?you may have CARDNAME enter (tapped )?as a copy of (?:any|an?) ([^,]+?)( on the battlefield(?= with |,|\.|$)| in a graveyard)?(?<than> with mana value less than or equal to [^,]+?)?(?:, except (.+?))?\.?$/i', $line, $m)) {
            return null;
        }
        $graveyard = ($m[4] ?? '') === ' in a graveyard';
        if ($graveyard && ! str_ends_with($m[3], ' card')) {
            return null;
        }
        $of = $graveyard ? self::whatFits(substr($m[3], 0, -5), false) : self::whatIsCopied($m[3].($m['than'] ?? ''));
        $except = ($m[6] ?? '') === '' ? [] : self::copyExceptions($m[6]);
        $if = $m[1] === '' ? '' : self::condition($m[1]);
        if ($of === null || $except === null || $if === null || isset($except['this'])) {
            return null;
        }

        return ['of' => "{{$of}}", 'graveyard' => $graveyard, 'tapped' => $m[2] !== '', 'except' => $except] + ($if === '' ? [] : ['if' => $if]) + ($exiles === 0 ? [] : ['exiles' => true]) + ($ends === 0 ? [] : ['ends' => true]);
    }

    /**
     * `Creatures you control enter as a copy of CARDNAME.`, `Nontoken creatures
     * you control enter as a copy of enchanted creature.`: a keyword of what
     * says so; see {@see Copies::mustEnterAs()}.
     *
     * @param string $line
     *
     * @return string|null
     */
    private static function othersEnterAs(string $line): ?string
    {
        if (! preg_match('/^([^,."]+) you control enter as (?:a copy|copies) of (CARDNAME|enchanted creature)\\.$/', $line, $m) || ($read = ObjectText::read(lcfirst($m[1]))) === null || $read['rest'] !== '' || $read['noun'] !== '') {
            return null;
        }

        return self::ENTER_AS.($m[2] === 'CARDNAME' ? 'self' : 'host')." {{$read['selector']}}";
    }

    /**
     * An ability with its own text where a copy is to have `this ability` too.
     *
     * @param array $ability
     *
     * @return array
     */
    private static function copyingItself(array $ability): array
    {
        $add = function (array $effect) use (&$add, $ability): array {
            if (isset($effect['except']['this'])) {
                unset($effect['except']['this']);
                $effect['except']['text'] = trim(($effect['except']['text'] ?? '')."\n".$ability['text']);
            }
            if (is_array($effect['then'] ?? null)) {
                $effect['then'] = array_map($add, $effect['then']);
            }

            return $effect;
        };
        $ability['effects'] = array_map($add, $ability['effects'] ?? []);

        return $ability;
    }

    /**
     * One wording for what several exceptions say, outside of quotes:
     * `the tokens aren't legendary`, `it isn't legendary and is a Mutant in
     * addition to its other types`, `it's a 3/3 black Wraith with menace`.
     *
     * @param string $except
     *
     * @return string
     */
    private static function oneException(string $except): string
    {
        $said = [
            '(?:the tokens?|the cop(?:y|ies)|those (?:creatures|tokens)|they) (?:isn\'t|aren\'t|is not|are not)\b' => "it isn't",
            '(?:the tokens?|they) ha(?:s|ve)\b' => 'it has',
            "they're\\b" => "it's",
            'their\b' => 'its',
            '(?<=\/)(\d+) creatures\b' => '$1 creature',
            // `it's a legendary 4/4 Human Villain creature in addition to its other types`
            "it's a legendary (?=[\dA-Zwubrg])" => "it's legendary and it's a ",
            // `it isn't legendary, is a Reflection in addition to its other types, and has haste`
            '(, and |, | and )is (?=an? )' => "$1it's ",
            '(, and |, | and )has (?=[a-z\"])' => '$1it has ',
            // `it's a 1/1 white Spirit creature with flying in addition to its other types`
            "\\b(it's an? [^,\"]+?) with ((?:[a-z]+(?: \\d+)?)(?:(?:, and |, | and )[a-z]+(?: \\d+)?)*?)( in addition to its other (?:colors and )?types)?(?=$|, | and it)" => '$1$3 and it has $2',
            "\\b(it's an? [^,\"]+?) with (?=\")" => '$1 and it has ',
        ];
        $except = (string) preg_replace('/,"(?= and it |, )/', '"', $except);

        return (string) preg_replace(array_map(fn (string $words) => '~"[^"]*"(*SKIP)(*F)|'.str_replace('~', '\~', $words).'~', array_keys($said)), array_values($said), $except);
    }

    /**
     * How a copy differs: `it isn't legendary and it's a Zombie in addition to its other types`.
     *
     * @param string $text After `except`.
     *
     * @return array{name?: string, power?: string, toughness?: string, colors?: string[], addColors?: string[], types?: string[], subtypes?: string[], onlySubtypes?: string[], legendary?: bool, snow?: bool, creatureText?: string, this?: bool, counters?: int|string, with?: array[], loyalty?: string, onlyTypes?: string[], text?: string}|null
     */
    private static function copyExceptions(string $text): ?array
    {
        $colors = 'white|blue|black|red|green';
        $except = [];
        // A trigger about another object calls that CARDNAME while it is read; see TriggerText::triggerBody().
        $rest = (string) preg_replace("/(^|, | and )CARDNAME(?='s an? |'s \\d|'s legendary| isn't | has | enters )/", '$1it', $text);
        // `… and, if it's a creature, it enters with two additional +1/+1 counters on it and has changeling`
        $rest = (string) preg_replace("/(?:,| and),? if it's a creature, (it enters with [^,]+? on it) and has (\\w+)$/", " and \$1 if it's a creature and it has \$2 if it's a creature", $rest);
        $rest = self::oneException($rest);
        while ($rest !== '') {
            if (preg_match("/^it enters with (?<n>\w+)(?: additional)? (?<kind>\S+) counters? on it if (?:it's an? (?<type>creature|planeswalker)|you control that creature)(?=, | and |$)/", $rest, $m) && is_int($n = self::amount($m['n']))) {
                // `it enters with an additional +1/+1 counter on it if it's a creature`
                $except['with'][] = [$n, $m['kind'], ($m['type'] ?? '') === '' ? 'yours' : ucfirst($m['type'])];
            } elseif (preg_match('/^its starting loyalty is (\d+)/', $rest, $m)) {
                $except['loyalty'] = $m[1];
            } elseif (preg_match("/^its power and toughness are equal to CARDNAME's power and toughness/", $rest, $m)) {
                [$except['power'], $except['toughness']] = ['CARDNAME', 'CARDNAME'];
            } elseif (preg_match('/^it loses all other card types/', $rest, $m) && isset($except['onlyTypes'])) {
                // Said with what it is.
            } elseif (preg_match("/^(?:it|they|the tokens?|he|she) (?:isn't|aren't) legendary|^(?:it's|they're|he's|she's) not legendary/", $rest, $m)) {
                $except['legendary'] = false;
            } elseif (preg_match("/^it's (?:legendary and )?snow in addition to its other types/", $rest, $m)) {
                $except['snow'] = true;
                $except += str_contains($m[0], 'legendary') ? ['legendary' => true] : [];
            } elseif (preg_match("/^(?:it|he|she)'s legendary(?: in addition to (?:its|his|her) other types)?/", $rest, $m)) {
                $except['legendary'] = true;
            } elseif (preg_match('/^it enters with (\w+) additional \+1\/\+1 counters? on it/', $rest, $m) && ($n = self::amount($m[1])) !== null) {
                $except['counters'] = $n;
            } elseif (preg_match("/^(?:its|his|her) name is ([A-Z][\\w' -]*?)(?=, | and |$)/", $rest, $m)) {
                $except['name'] = $m[1];
            } elseif (preg_match("/^(?:it|he|she)'s (?:an? )?(?:(\\d+)\\/(\\d+)\\b ?)?((?:(?:{$colors})(?:,? and |, | )?)*)((?:[A-Z][\\w'-]* )*)((?:(?:artifact|enchantment|creature|land) ?)*)(in addition to (?:its|his|her) other (?:colors and )?(?:creature )?types)?(?=, | and (?:it|he|she|its|his|her)\\b|$)/", $rest, $m)
                && trim($m[1].$m[3].$m[4].$m[5]) !== '' || preg_match("/^(?:it|he|she)'s (?:an? )?(?:(\\d+)\\/(\\d+) )?((?:(?:{$colors})(?:,? and |, | )?)*)((?:[A-Z][\\w'-]*(?: |$))*)()(?=, |and (?:it|he|she|its|his|her)\\b|$)/", $rest, $m) && trim($m[1].$m[3].$m[4]) !== '') {
                $added = ($m[6] ?? '') !== '';
                if ($m[1] !== '') {
                    [$except['power'], $except['toughness']] = [$m[1], $m[2]];
                }
                preg_match_all("/{$colors}/", $m[3], $named);
                if ($named[0] !== []) {
                    $except[$added && str_contains($m[6], 'colors') ? 'addColors' : 'colors'] = array_map(fn (string $color) => self::COLOR_WORDS[$color], $named[0]);
                }
                if (trim($m[4]) !== '') {
                    // `it's a 1/1 green Frog`: no other creature type.
                    $except[$added ? 'subtypes' : 'onlySubtypes'] = explode(' ', trim($m[4]));
                }
                if (trim($m[5]) !== '') {
                    // Without `in addition`, it is nothing else.
                    $except[$added ? 'types' : 'onlyTypes'] = array_map('ucfirst', explode(' ', trim($m[5])));
                }
                $m[0] = rtrim($m[0]);
            } elseif (preg_match('/^(?:it|he|she|they) ha(?:s|ve) (.+)$/', $rest, $m)) {
                // Everything to the end, or up to the next `and it …`.
                $has = preg_split("/,? and (?=(?:it|he|she|its)(?:'s| ))|, (?=(?:it|he|she|its)(?:'s| ))/", $m[1], 2)[0];
                // `it has flying and this ability`: see copyingItself().
                // `it has changeling if it's a creature`
                $given = (string) preg_replace("/ if it's a creature$/", '', (string) preg_replace('/(?:^|,? and )this ability$/', '', $has), 1, $creature);
                if (str_ends_with($has, 'this ability')) {
                    $except['this'] = true;
                }
                if ($given !== '') {
                    if (($keywords = self::keywordList($given)) === null) {
                        return null;
                    }
                    $where = $creature > 0 ? 'creatureText' : 'text';
                    $except[$where] = trim(($except[$where] ?? '')."\n".self::tokenText($keywords));
                }
                $m[0] = substr($rest, 0, strlen($m[0]) - strlen($m[1]) + strlen($has));
            } else {
                return null;
            }
            $rest = (string) preg_replace('/^(?:, and |, | and )/', '', substr($rest, strlen($m[0])), 1, $joined);
            if ($rest !== '' && $joined === 0) {
                return null;
            }
        }

        return $except;
    }
}
