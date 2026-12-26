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
 * Reads what a card says about the abilities of other objects: that they
 * trigger an additional time, can't be activated, or are had by another
 * permanent as well.
 *
 * Each is a keyword. A phrase in an unread line is swapped for a made-up one,
 * as {@see CombatText} does, so whatever can give keywords (`As long as …`,
 * `Equipped creature has …`, `Until your next turn, …`) can give it.
 * {@see OtherAbilities} asks for them.
 *
 * @since 0.8.0
 */
trait AbilityText
{
    /** What a keyword starts with that has abilities trigger an additional time; a rule in JSON follows: `of`, `other`, `spells`, `chosen`, `on`, `what`. */
    public const string TRIGGERS_AGAIN = 'triggers again ';

    /** What a keyword starts with that gives the abilities of other objects; a rule in JSON follows: `from`, `of`, `sort`, `but`, `unnamed`. */
    public const string LENT_ABILITIES = 'abilities from ';

    /** What a keyword starts with that keeps abilities from triggering; a rule in JSON follows: `on`, `what`, `opp`. */
    public const string NEVER_TRIGGERS = 'stops triggers ';

    /** What a keyword starts with that lets its controller spend any mana; `all`, `own abilities`, `abilities {selector}` or `spells {selector}` follows. */
    public const string ANY_MANA = 'any mana for ';

    /** What a keyword starts with that says when, or how often, its controller may activate loyalty abilities: `any`, `twice` or `again`, and then `own` or a selector; see {@see loyaltyRule()}. */
    public const string LOYALTY = 'loyalty of ';

    private const string ABOUT_ABILITIES = '/\bloyalty abilities\b|\btriggers? an additional time\b|\bactivated abilities\b|\bdetains? |\bdon\'t cause abilities\b/i';

    /** How a card says what has an ability trigger, after what it is about. */
    private const array CAUSES = [
        'entering or leaving the battlefield' => 'moving',
        'entering the battlefield' => 'entering',
        'entering' => 'entering',
        'dying' => 'dying',
        'attacking' => 'attacking',
        'dealing combat damage to a player' => 'hitting',
        'becoming the target of a spell or ability' => 'targeted',
        'being dealt damage' => 'hurt',
    ];

    /** Causes that are about nothing else. */
    private const array PLAIN_CAUSES = [
        'you gaining life' => 'gaining',
        'a player drawing a card' => 'drawing',
        'turning a face-down permanent face up' => 'revealing',
    ];

    /**
     * A line with what it says about other abilities swapped for made-up keywords.
     *
     * @param string $line
     *
     * @return string
     */
    private static function withoutAbilities(string $line): string
    {
        if (! preg_match(self::ABOUT_ABILITIES, $line) || str_contains($line, '"')) {
            return $line;
        }
        $line = (string) preg_replace(['/^(Enchanted [^.]+)\. Its activated abilities/', "/^(Enchanted \\w+)'s activated abilities can't be activated/"], ['$1 and its activated abilities', '$1 has abilities not activated'], $line);
        $line = (string) preg_replace_callback('/\babilities not activated\b/', fn (array $m): string => self::notActivated(false, "'s activated abilities can't be activated"), $line);
        // `Detain target creature an opponent controls.` (rule 701.29)
        $line = (string) preg_replace_callback(
            '/\b([Dd])etain ((?:up to \w+ )?target [^.,]+|each [^.,]+)(?=\.)/',
            function (array $m): string {
                $rule = self::swapRule(["can't attack", "can't block", "abilities can't be activated"], fn (string $name) => $name, $m[0]);

                return ($m[1] === 'D' ? ucfirst($m[2]) : $m[2]).(preg_match('/^up to (?!one)/', $m[2]) ? ' each gain ' : ' gains ')."{$rule} until your next turn";
            },
            $line
        );
        // `As long as CARDNAME entered this turn, you may activate its loyalty abilities any time you could cast an instant.`
        $line = (string) preg_replace_callback('/(?<=^As long as CARDNAME entered this turn, )(?<!\w)you may activate .+$/', fn (array $m): string => ($rule = self::loyaltyRule($m[0])) === null ? $m[0]
            : 'CARDNAME has '.self::swapRule([$rule], fn (string $name) => $name, $m[0]).'.', $line);
        // Of dungeons in the command zone; see Dungeons.
        $line = (string) preg_replace_callback('/^Room abilities of dungeons you own trigger an additional time\.$/', fn (array $m): string => 'CARDNAME has '.self::swapRule([self::TRIGGERS_AGAIN.'{"of":"dungeon"}'], fn (string $name) => $name, $m[0]).'.', $line);
        // `Creatures entering or dying don't cause abilities to trigger.`
        $line = (string) preg_replace_callback(
            "/^(?<what>.+?) (?<on>entering|dying|attacking|entering or dying)(?: the battlefield)? don't cause abilities(?<opp> of permanents your opponents control)? to trigger\\.$/",
            function (array $m): string {
                $what = self::permanentsNamed(lcfirst(str_replace(' and ', ' or ', $m['what'])));

                return $what === null ? $m[0] : 'CARDNAME has '.self::swapRule([self::NEVER_TRIGGERS.json_encode(['on' => explode(' or ', $m['on']), 'what' => $what] + (($m['opp'] ?? '') === '' ? [] : ['opp' => true]), JSON_UNESCAPED_SLASHES)], fn (string $name) => $name, $m[0]).'.';
            },
            $line
        );
        // `Foods you control have all activated abilities of all creature cards exiled with CARDNAME.`
        $line = (string) preg_replace_callback('/^((?!CARDNAME).+ have )all activated abilities of (?:all|each) (.+? exiled with CARDNAME)\.$/', function (array $m): string {
            $of = self::exiledCards($m[2]);

            return $of === null ? $m[0] : $m[1].self::swapRule([self::EXILED_ABILITIES.substr($of, 6)], fn (string $name) => $name, substr($m[0], strlen($m[1]), -1)).'.';
        }, $line);
        $line = (string) preg_replace_callback(
            '/(?<=^|, |\. |• |— )(?:(?<long>For as long as [^,]+), )?if (?:(?<cause>[^,]+?) causes )?an? (?:triggered )?ability of (?<of>[^,]+?) (?:to trigger|triggers)(?: while (?<while>[^,]+))?, (?:it|that ability) triggers an additional time\./i',
            function (array $m): string {
                $read = self::triggersAgain($m['of'], $m['cause'] ?? '');
                if ($read === null) {
                    return $m[0];
                }
                [$who, $rule] = $read;
                $has = self::swapRule([self::TRIGGERS_AGAIN.json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)], fn (string $name) => $name, $m[0]);

                return match (true) {
                    ($m['long'] ?? '') !== '' => ucfirst($who)." gains {$has} ".lcfirst($m['long']).'.',
                    ($m['while'] ?? '') !== '' => "As long as {$m['while']}, {$who} has {$has}.",
                    default => (ctype_upper($m[0][0]) ? ucfirst($who) : $who)." has {$has}.",
                };
            },
            $line
        );
        // `Activated abilities of artifacts and creatures can't be activated unless they're mana abilities.`
        $line = (string) preg_replace_callback(
            '/^((?:.* — |• )?)Activated abilities of ([^.]+?) can\'t be activated( unless they\'re mana abilities)?\.$/u',
            fn (array $m): string => $m[1].ucfirst((string) preg_replace('/,? and /', ' and ', $m[2])).' have '.self::notActivated(isset($m[3]), $m[0]).'.',
            $line
        );
        // `If a permanent's ability is countered this way, activated abilities of that permanent can't be activated this turn.`
        $line = (string) preg_replace_callback(
            "/\b(?:activated abilities of (that) permanent|(That) permanent's activated abilities) can't be activated this turn/",
            fn (array $m): string => ($m[1] !== '' ? 'that' : 'That').' permanent gains '.self::notActivated(false, $m[0]).' until end of turn',
            $line
        );

        return self::withoutItsAbilities($line);
    }

    /**
     * When or how often a player may activate loyalty abilities (rule 606.3):
     * `You may activate loyalty abilities of CARDNAME on any player's turn any
     * time you could cast an instant.`, `… twice each turn rather than only once.`
     *
     * @param string $line
     *
     * @return string|null As a keyword; see {@see LOYALTY}.
     */
    private static function loyaltyRule(string $line): ?string
    {
        if (preg_match('/^For each (planeswalker you control), you may activate one of its loyalty abilities once as though none of its loyalty abilities have been activated\.$/', $line, $m)) {
            return self::LOYALTY.'again '.self::permanentsNamed("{$m[1]}");
        }
        if (! preg_match('/^you may activate (?:(?<its>its) loyalty abilities|(?:the )?loyalty abilities of (?<of>.+?)) (?:(?<any>(?:on any player\'s turn )?any time you could cast an instant)|twice(?: each turn)? rather than only once)\.$/i', $line, $m)) {
            return null;
        }
        $of = $m['its'] !== '' || $m['of'] === 'CARDNAME' ? 'own' : self::permanentsNamed($m['of']);

        return $of === null ? null : self::LOYALTY.(($m['any'] ?? '') !== '' ? 'any' : 'twice')." {$of}";
    }

    /** `Tap target permanent. Its activated abilities can't be activated this turn.`: something it gains. */
    private static function withoutItsAbilities(string $line): string
    {
        $what = "activated abilities can't be activated(?<mana> unless they're mana abilities)?";
        // `Enchanted creature gets -1/-1, and its activated abilities can't be activated.`
        $line = (string) preg_replace_callback(
            "/(?<=[+-]\\d\\/[+-]\\d)(?<until> until (?:end of turn|your next turn))?,? and (?<whose>its|their) {$what}/",
            fn (array $m): string => ($m['until'] ?? '').(($m['until'] ?? '') !== '' || preg_match('/\bUntil your next turn, /i', $line) ? ' and gains ' : ($m['whose'] === 'its' ? ' and has ' : ' and have ')).self::notActivated(($m['mana'] ?? '') !== '', $m[0]),
            $line
        );
        // Of its own: `Its activated abilities can't be activated (this turn)`.
        $line = (string) preg_replace_callback(
            "/(?<=\\. )(?<whose>Its|Their) {$what}(?<for> this turn| until your next turn| for as long as [^.]+)?\\./",
            // With no end given, for good.
            fn (array $m): string => ($m['whose'] === 'Its' ? 'It gains ' : 'They gain ').self::notActivated(($m['mana'] ?? '') !== '', $m[0], ($m['for'] ?? '') === '')
                .(in_array($m['for'] ?? '', ['', ' this turn'], true) ? ' until end of turn' : $m['for']).'.',
            $line
        );

        // `Until your next turn, target creature can't attack or block, and its activated abilities can't be activated.`
        return (string) preg_replace_callback(
            "/(?<=^|: |, |• |— |\\. )(?<until>until (?:end of turn|your next turn)), (?<who>[^.,:]+?|it) (?<cant>can't (?:attack or block|attack|block)),? and (?<whose>its|their) {$what}\\./i",
            fn (array $m): string => ucfirst($m['who']).($m['whose'] === 'its' ? ' gains ' : ' gain ')
                .self::swapRule([...(self::restrictions($m['cant']) ?? []), ($m['mana'] ?? '') !== '' ? "nonmana abilities can't be activated" : "abilities can't be activated"], fn (string $name) => $name, $m[0]).' '.lcfirst($m['until']).'.',
            $line
        );
    }

    /** What stands for an object's activated abilities not being activated. */
    private static function notActivated(bool $butMana, string $words, bool $always = false): string
    {
        return self::swapRule([...($always ? [self::LASTS.'always'] : []), $butMana ? "nonmana abilities can't be activated" : "abilities can't be activated"], fn (string $name) => $name, $words);
    }

    /**
     * Whose abilities trigger an additional time, and because of what.
     *
     * @param string $of    `a creature you control with power 2 or less`, `equipped creature`.
     * @param string $cause `an artifact or creature entering`, or nothing.
     *
     * @return array{0: string, 1: array}|null Who has the keyword, and its rule.
     */
    private static function triggersAgain(string $of, string $cause): ?array
    {
        $rule = [];
        if ($cause !== '') {
            if (isset(self::PLAIN_CAUSES[$cause])) {
                $rule['on'] = self::PLAIN_CAUSES[$cause];
            } elseif (preg_match('/^you casting or copying an? (.+) spell$/', $cause, $m) && ($what = self::spellsNamed($m[1])) !== null) {
                $rule += ['on' => 'casting', 'what' => "{{$what}}"];
            } else {
                foreach (self::CAUSES as $words => $on) {
                    if (str_ends_with($cause, " {$words}")) {
                        if (($what = self::anyOfThese(substr($cause, 0, -strlen($words) - 1))) === null) {
                            return null;
                        }
                        $rule += ['on' => $on, 'what' => $what];
                        break;
                    }
                }
            }
            if (! isset($rule['on'])) {
                return null;
            }
        }
        $of = (string) preg_replace('/ or an emblem you own$/', '', $of);
        if (preg_match('/^(?:CARDNAME|equipped creature|enchanted creature|that creature)$/i', $of)) {
            return [$of, ['of' => 'self'] + $rule];
        }
        if ($of === 'CARDNAME or an Equipment attached to it') {
            return ['CARDNAME', ['of' => 'worn'] + $rule];
        }
        // `a colorless spell you control or another colorless permanent you control`
        if (preg_match('/^an? (\w+) spell you control or another \1 permanent you control$/', $of, $m)) {
            [$of, $rule['spells']] = ["another {$m[1]} permanent you control", true];
        }
        if (str_ends_with($of, " you control but don't own")) {
            [$of, $rule['borrowed']] = [substr($of, 0, -14), true];
        }
        if (! str_contains($of, 'you control')) {
            return null;
        }
        $rules = [];
        // `a Shaman or another Wizard you control`: each of its own.
        foreach (preg_split('/ or (?=an? |another )/', $of) as $one) {
            $other = str_starts_with($one, 'another ');
            $what = self::anyOfThese((string) preg_replace('/^another /', 'a ', str_replace(' you control', '', $one)));
            if ($what === null) {
                return null;
            }
            $rules[] = ['of' => $what] + ($other ? ['other' => true] : []);
        }

        return ['CARDNAME', (count($rules) === 1 ? $rules[0] : ['any' => $rules]) + $rule];
    }

    /** `an artifact or creature`, `a legendary permanent or an artifact`, as a selector in braces. */
    private static function anyOfThese(string $words): ?string
    {
        $all = [];
        foreach (preg_split('/ or (?=an? )/', $words) as $one) {
            $one = (string) preg_replace('/^an? /', '', $one);
            if (($what = self::permanentsNamed($one)) === null) {
                return null;
            }
            $all[] = substr($what, 1, -1);
        }
        // Two descriptions are one only when neither says anything more.
        if (count($all) > 1 && preg_grep('/&/', $all) !== []) {
            return null;
        }

        return '{'.implode('|', $all).'}';
    }

    /**
     * `CARDNAME has all activated abilities of all creature cards in all
     * graveyards`, `As long as the top card of your library is a Goblin card,
     * CARDNAME has all activated abilities of that card.`
     *
     * @param string $line
     *
     * @return string[]|null Keywords.
     */
    private static function lentAbilities(string $line): ?array
    {
        $rule = null;
        // `… You may spend mana as though it were mana of any color to activate those abilities.`
        $line = (string) preg_replace('/(?<=\.) You may spend mana as though it were mana of any (?:color|type) to activate those abilities\.$/', '', $whole = $line);
        if (preg_match('/^As long as the top card of your library is an? (.+) card, CARDNAME has all activated abilities of that card\.$/', $line, $m)) {
            $rule = ['from' => 'top', 'of' => self::anyOfThese($m[1])];
        } elseif (preg_match('/^(?:As long as CARDNAME is on the battlefield, it|CARDNAME) has all (?<sort>activated|loyalty) abilities of (?:all |each )?(?<other>other )?(?<of>.+?)(?: except (?:for )?(?<but>mana|loyalty) abilities)?\.$/', $line, $m)) {
            $rule = match (true) {
                preg_match('/^(.+) cards in (all graveyards|your graveyard)$/', $m['of'], $n) === 1 => ['from' => $n[2] === 'your graveyard' ? 'yours' : 'graves', 'of' => self::cardsNamed($n[1])],
                default => ['from' => 'board', 'of' => self::permanentsNamed(str_replace([' on the battlefield', " that don't have the same name as CARDNAME"], '', $m['of']))]
                    + (str_contains($m['of'], 'same name as CARDNAME') ? ['unnamed' => true] : []),
            } + (($m['other'] ?? '') === '' ? [] : ['other' => true]) + ($m['sort'] === 'loyalty' ? ['sort' => 'loyalty'] : []) + (($m['but'] ?? '') === '' ? [] : ['but' => $m['but']]);
        }

        return ($rule['of'] ?? null) === null ? null : [self::LENT_ABILITIES.json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ...($line === $whole ? [] : [self::ANY_MANA.'own abilities'])];
    }

    /**
     * `You may spend mana as though it were mana of any color to activate
     * abilities of creatures you control.`, `Mana of any type can be spent to
     * activate CARDNAME's abilities.`
     *
     * @param string $line
     *
     * @return string|null A keyword.
     */
    private static function spendsAnyMana(string $line): ?string
    {
        if (! preg_match('/^(?:(?:You|Each player) may spend mana as though it were mana of any (?:color|type)|Mana of any type can be spent)(?: to (.+))?\.$/', $line, $m)) {
            return null;
        }
        $for = $m[1] ?? '';
        // Mycosynth Lattice
        if (str_starts_with($line, 'Each player')) {
            return $for === '' ? self::ANY_MANA.'everyone' : null;
        }
        if ($for === '') {
            return self::ANY_MANA.'all';
        }
        if (preg_match("/^(?:activate|pay the activation costs of) CARDNAME's abilities$/", $for)) {
            return self::ANY_MANA.'own abilities';
        }
        if (preg_match('/^activate abilities of (.+)$/', $for, $n) && ($what = self::permanentsNamed($n[1])) !== null) {
            return self::ANY_MANA."abilities {$what}";
        }

        return preg_match('/^cast (.+) spells$/', $for, $n) && ($what = self::spellsNamed($n[1])) !== null ? self::ANY_MANA."spells {{$what}}" : null;
    }

    /** `Elf` or `artifact or creature`, of cards. */
    private static function cardsNamed(string $words): ?string
    {
        $read = ObjectText::read("{$words} cards");

        return $read === null || $read['rest'] !== '' || $read['noun'] !== 'card' ? null : "{{$read['selector']}}";
    }

    /** `lands your opponents control`, `creature with a +1/+1 counter on it`, of permanents. */
    private static function permanentsNamed(string $words): ?string
    {
        $whose = preg_match('/ (?:(you control)|your opponents control|an opponent controls|you don\'t control)$/', $words, $m) ? (isset($m[1]) ? '&you' : '&opp') : '';
        $words = $whose === '' ? $words : substr($words, 0, -strlen($m[0]));
        $read = in_array($words, ['permanent', 'permanents'], true) ? ['selector' => 'any', 'rest' => '', 'noun' => ''] : ObjectText::read($words, str_contains($words, ' the chosen '));

        return $read === null || $read['rest'] !== '' || $read['noun'] !== '' ? null : "{{$read['selector']}{$whose}}";
    }
}
