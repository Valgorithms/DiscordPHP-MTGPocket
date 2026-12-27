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
 * Reads who can't cast which spells, play lands or activate abilities, from
 * where, when and for how long: `Your opponents can't cast noncreature
 * spells`, `Each player can't cast more than one spell each turn`, `Spells
 * with the chosen name can't be cast`, `Target player can't cast spells this
 * turn`.
 *
 * Each is one rule:
 *  - `who`: `opp`, `you`, `all`, `worn` (the enchanted player), `target`, or
 *    `own` for the card itself;
 *  - `deed`: `cast`, `land`, `activate` or `enter` (the battlefield);
 *  - `what`: a selector in braces, of the spell, the land or the source;
 *  - `from` or `notFrom`: zones; `more`: only what goes beyond so many each turn;
 *  - `when`: `your turn` (of who says so), `other turns` (than that player's own), `instant speed` or `combat`; `if` or `unless`: a condition;
 *  - `mana`: that mana abilities may still be activated; `loyalty`: only loyalty abilities, or
 *    any but those.
 *
 * What a permanent says for as long as it is there is the keyword
 * {@see FORBIDS} with the rule; what a spell or ability says is the effect
 * `forbid`. {@see CastLimits} asks them.
 *
 * @since 0.8.0
 */
trait CastText
{
    /** Something can't be cast, played or activated; the rule follows as JSON. */
    public const string FORBIDS = 'forbids ';

    /** Unread lines worth a look. */
    private const string FORBIDDING = "/\\bcan cast (?:spells only|only one more spell)\\b|\\bcan't (?:be (?:cast|played|activated|turned face up)|cast|play|activate|enter the battlefield)\\b/";

    private const array FORBIDDEN = [
        'your opponents' => 'opp', 'each opponent' => 'opp', 'opponents' => 'opp', 'players' => 'all', 'each player' => 'all', 'you' => 'you', 'enchanted player' => 'worn', 'defending player' => 'opp',
        'target player' => 'target', 'target opponent' => 'target',
        "that creature's owner" => 'that', "that creature's controller" => 'that', "that spell's controller" => 'that', 'its controller' => 'that', 'its owner' => 'that', 'that player' => 'that',
    ];

    /** What the made-up keyword starts with that says what can be cast as though it had flash. */
    public const string FLASH = 'flash (?:all )?\{|flash own ';

    /** What the made-up keyword starts with that says which spells can't be countered. */
    public const string UNCOUNTERED = 'uncounterable ';

    /** How long, as {@see CastLimits::endBans()} knows it. */
    private const array FORBIDDEN_FOR = [
        'this turn' => 'turn', 'until end of turn' => 'turn', 'until your next turn' => 'next turn', "during that player's next turn" => 'their next turn', 'until the end of your next turn' => 'end of next turn',
    ];

    /**
     * A line that says for good what can't be cast, as a made-up keyword the card has.
     *
     * @param string $line
     *
     * @return string
     */
    private static function withoutBans(string $line): string
    {
        if (! preg_match(self::FORBIDDING, $line) || str_contains($line, '"')) {
            return $line;
        }

        return (string) preg_replace_callback('/^(?<before>(?:[A-Z][^.:]*? — )?(?:As long as [^.]+?, )?)(?<ban>[^.:•]+)\.$/u', function (array $m): string {
            $found = self::forbids($m['ban']);
            if ($found === null || $found['lasts'] !== null || in_array($found['who'], ['target', 'that'], true)) {
                return $m[0];
            }

            return $m['before'].'CARDNAME has '.self::swapRule(array_map(fn (array $rule) => self::FORBIDS.json_encode($rule, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $found['rules']), fn (string $name) => $name, $m[0]).'.';
        }, $line);
    }

    /**
     * What can be cast as though it had flash, as a made-up keyword for {@see CastLimits::flashFor()}:
     * `You may cast sorcery spells and Dragon spells as though they had flash.`,
     * `You may cast CARDNAME as though it had flash if you pay {2} more to cast it.`
     *
     * @param string $line
     *
     * @return string|null
     */
    private static function flashes(string $line): ?string
    {
        $line = (string) preg_replace(['/^(?:'.self::ABILITY_WORDS.') — /u', '/\.$/'], '', $line);
        if (preg_match('/^You may cast CARDNAME as though it had flash if you pay \{(\d+)\} more to cast it$/', $line, $m)) {
            return "flash own pays {$m[1]}";
        }
        if (preg_match('/^You may cast CARDNAME as though it had flash if you ([^.]+) as an additional cost to cast it$/', $line, $m)) {
            return ($cost = self::costOf($m[1])) === null || $cost['mana'] !== '' ? null : 'flash own costs '.json_encode($cost['items']);
        }
        if (preg_match('/^(?:You may cast CARDNAME as though it had|CARDNAME has) flash (?:if|as long as) (.+)$/', $line, $m) || preg_match('/^(?:If|As long as) (.+), you may cast CARDNAME as though it had flash$/', $line, $m)) {
            return ($if = self::condition($m[1])) === null ? null : "flash own if {$if}";
        }
        if (! preg_match('/^(You|Any player) may cast (?:(.+) )?spells as though they had flash$/', $line, $m)) {
            return null;
        }
        $kinds = array_map(fn (string $words) => self::spellsNamed($words), preg_split('/ (?:spells )?and /', $m[2] ?? ''));

        return in_array(null, $kinds, true) ? null : 'flash '.($m[1] === 'You' ? '' : 'all ').'{'.implode('|', $kinds).'}';
    }

    /**
     * Which spells can't be countered, as a made-up keyword for {@see OnStack::isCertain()}:
     * `Creature and enchantment spells you control can't be countered.`,
     * `If there are two or more instant and/or sorcery cards in your graveyard, CARDNAME can't be countered.`
     *
     * @param string $line
     *
     * @return string|null
     */
    private static function uncountered(string $line): ?string
    {
        $line = (string) preg_replace(['/^(?:'.self::ABILITY_WORDS.') — /u', '/\.$/'], '', $line);
        if ($line === "Spells and abilities can't be countered") {
            return self::UNCOUNTERED.'abilities';
        }
        if (preg_match("/^If (.+), CARDNAME can't be countered$/", $line, $m)) {
            return ($if = self::condition($m[1])) === null ? null : self::UNCOUNTERED."own if {$if}";
        }
        if (! preg_match("/^(?:(?<kinds>.+) )?spells(?<yours> you (?:control|cast))?(?<limit> with .+?)? can't be countered(?: by (?<by>.+) spells)?$/i", $line, $m)) {
            return null;
        }
        $m += ['kinds' => '', 'yours' => '', 'limit' => '', 'by' => ''];
        // `Spells you control can't be countered by blue or black spells.`
        $by = $m['by'] === '' ? '' : self::spellsNamed($m['by']);
        $kinds = array_map(fn (string $words) => self::spellsNamed(preg_match('/^(?:Instant|Sorcery|Creature|Artifact|Enchantment|Noncreature|White|Blue|Black|Red|Green|Colorless|Multicolored)\b/', $words) ? lcfirst($words) : $words, $m['limit']), preg_split('/,? and |, /', $m['kinds']));

        return $by === null || in_array(null, $kinds, true) ? null : self::UNCOUNTERED.($m['yours'] !== '' ? '' : 'all ').'{'.implode('|', $kinds).'}'.($by === '' ? '' : " by {{$by}}");
    }

    /**
     * When a card may be cast at all, as a made-up keyword of its own:
     * `Cast CARDNAME only during combat on your turn.`, as an ability says when
     * it may be activated, and `You can't cast CARDNAME unless an opponent lost life this turn.`
     *
     * @param string $line
     *
     * @return string|null
     */
    private static function ownLimit(string $line): ?string
    {
        // `You can't cast CARDNAME during your first, second, or third turns of the game.`
        // Haakon, Stromgald Scourge.
        if ($line === "You can't cast CARDNAME from anywhere other than your graveyard.") {
            return self::FORBIDS.json_encode(['who' => 'own', 'deed' => 'cast', 'what' => '{any}', 'from' => [GameObject::HAND, GameObject::EXILE, GameObject::LIBRARY, GameObject::COMMAND]]);
        }
        $line = (string) preg_replace("/^You can't cast CARDNAME during (your first, second, or third) turns of the game\\.$/", "You can't cast CARDNAME unless untrue: it's $1 turn of the game.", $line);
        if (! preg_match("/^(?:(?:".self::ABILITY_WORDS.') — )?(?:(?<not>You can\'t cast CARDNAME unless)|Cast CARDNAME only) (?<then>[^.]+)\.$/u', $line, $m)) {
            return null;
        }
        $limits = $m['not'] !== '' ? null : self::activationLimits($m['then']);
        // How often it could be cast is no question of when.
        $only = $m['not'] !== '' ? self::condition($m['then']) : ($limits === null || $limits['sorcery'] || $limits['once'] || $limits['ever'] ? null : $limits['only']);

        return $only === null ? null : self::FORBIDS.json_encode(['who' => 'own', 'deed' => 'cast', 'what' => '{any}', 'unless' => $only], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * What a spell or ability says about this turn or the next: the effect `forbid`.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function forbidden(string $sentence): ?array
    {
        if (! preg_match(self::FORBIDDING, $sentence) || ($found = self::forbids($sentence)) === null || $found['lasts'] === null || $found['who'] === 'worn') {
            return null;
        }

        // `with the same name as that creature`: the one it is aimed at.
        $rules = $found['who'] !== 'that' ? $found['rules'] : array_map(fn (array $rule) => ['what' => str_replace('_#event,', '_#target,', $rule['what'])] + $rule, $found['rules']);

        return ['type' => 'forbid', 'rules' => $rules, 'lasts' => $found['lasts']] + match ($found['who']) {
            'target' => ['target' => self::TARGETS[$found['whom']]],
            'that' => ['sameTarget' => true, 'toController' => true],
            default => [],
        };
    }

    /**
     * The rules a sentence makes.
     *
     * @param string $text Without its period.
     *
     * @return array{rules: list<array>, who: string, whom: string, lasts: string|null}|null
     */
    private static function forbids(string $text): ?array
    {
        // `Activated abilities of sources with the chosen name can't be activated unless they're mana abilities`: wherever the source is.
        if (preg_match("/^Activated abilities of sources (with .+?) can't be activated( unless they're mana abilities)?$/", $text, $m)) {
            $read = ObjectText::read("permanent {$m[1]}", true);

            return $read === null || $read['rest'] !== '' ? null : ['rules' => [['who' => 'all', 'deed' => 'activate', 'what' => "{{$read['selector']}}"] + (isset($m[2]) ? ['mana' => true] : [])], 'who' => 'all', 'whom' => '', 'lasts' => null];
        }
        // `Permanents your opponents control can't be turned face up during your turn`
        if (preg_match("/^Permanents (?<who>your opponents|you) control can't be turned face up(?<when> during your turn)?$/", $text, $m)) {
            return ['rules' => [['who' => self::FORBIDDEN[$m['who']], 'deed' => 'unmask', 'what' => '{any}'] + (isset($m['when']) ? ['when' => 'your turn'] : [])], 'who' => 'all', 'whom' => '', 'lasts' => null];
        }
        if ($text === "Enchanted creature can't be turned face up") {
            return ['rules' => [['who' => 'all', 'deed' => 'unmask', 'what' => '{host}']], 'who' => 'all', 'whom' => '', 'lasts' => null];
        }
        // `You can cast only one more spell this turn`
        if ($text === 'You can cast only one more spell this turn') {
            return ['rules' => [['who' => 'you', 'deed' => 'cast', 'what' => '{any}', 'further' => 1]], 'who' => 'you', 'whom' => 'you', 'lasts' => 'turn'];
        }
        [$lasts, $rule] = [null, []];
        $times = implode('|', array_keys(self::FORBIDDEN_FOR));
        if (preg_match("/^(until your next turn|until the end of your next turn|until end of turn|this turn), (.+)$/i", $text, $m) || preg_match("/^(.+) ({$times})$/", $text, $n)) {
            [$time, $text] = isset($n[1]) ? [$n[2], $n[1]] : [strtolower($m[1]), $m[2]];
            $lasts = self::FORBIDDEN_FOR[$time];
        }
        if (preg_match('/^(During your turn|During combat), (.+)$/', $text, $m)) {
            [$rule['when'], $text] = [$m[1] === 'During combat' ? 'combat' : 'your turn', $m[2]];
        }
        if (preg_match('/^(.+) can cast spells only (during their own turns|during your turn|any time they could cast a sorcery)$/', $text, $m)) {
            [$rule['when'], $text] = [str_starts_with($m[2], 'during') ? 'other turns' : 'instant speed', "{$m[1]} can't cast spells"];
        }
        if (preg_match('/^(.+) during combat$/', $text, $m)) {
            [$rule['when'], $text] = ['combat', $m[1]];
        }
        // `Creature cards in graveyards and libraries can't enter the battlefield`
        if (preg_match("/^(.+ cards) in graveyards( and libraries)? can't enter the battlefield$/", $text, $m)) {
            $read = ObjectText::read(lcfirst($m[1]), true);

            return $read === null || $read['rest'] !== '' ? null : ['rules' => [['who' => 'all', 'deed' => 'enter', 'what' => "{{$read['selector']}}", 'from' => isset($m[2]) ? ['graveyard', 'library'] : ['graveyard']] + $rule], 'who' => 'all', 'whom' => '', 'lasts' => $lasts];
        }
        // `Each player who has cast a nonartifact spell this turn can't cast additional nonartifact spells`: one each turn.
        $text = (string) preg_replace("/^(Each player|Each opponent) who has cast an? (.*?)spell this turn can't cast additional \\2spells$/", '$1 can\'t cast more than one $2spell each turn', $text);
        // `Each opponent who attacked with a creature this turn can't cast spells`
        if (preg_match("/^(Each player|Each opponent) who (.+? this turn) (can't .+)$/", $text, $m)) {
            if (($rule['if'] = self::condition('you '.str_replace(['attacked you or a planeswalker you control', 'attacked with a creature'], ['attacked', 'attacked'], $m[2]))) === null) {
                return null;
            }
            $text = "{$m[1]} {$m[3]}";
        }
        $said = fn (array $rules, string $who, string $whom = ''): array => ['rules' => array_map(fn (array $one) => ['who' => $who === 'that' ? 'target' : $who] + $one + $rule, $rules), 'who' => $who, 'whom' => $whom, 'lasts' => $lasts];
        // `Spells with the chosen name can't be cast and lands with the chosen name can't be played`
        if (preg_match("/^(?:(?<spells>.+?) can't be cast)?(?: and )?(?:(?<lands>lands[^,]*) can't be played)?$/i", $text, $m) && $m[0] !== '' && ! str_contains($m['spells'] ?? '', "can't")) {
            $rules = [];
            if (($m['spells'] ?? '') !== '') {
                if (! preg_match('/^(?<what>.*?)\bspells?(?<limit> .+)?$/i', $m['spells'], $n) || ($what = self::spellsForbidden(rtrim($n['what']), $n['limit'] ?? '')) === null) {
                    return null;
                }
                $rules[] = ['deed' => 'cast', 'what' => $what];
            }
            if (($m['lands'] ?? '') !== '') {
                $read = ObjectText::read(lcfirst($m['lands']), true);
                if ($read === null || $read['rest'] !== '') {
                    return null;
                }
                $rules[] = ['deed' => 'land', 'what' => "{{$read['selector']}}"];
            }

            return $said($rules, 'all');
        }
        if (! preg_match('/^('.implode('|', array_keys(self::FORBIDDEN)).") can't (.+)$/i", $text, $m)) {
            return null;
        }
        $rules = [];
        // `can't play lands or cast spells from your hand`: neither from there.
        $does = (string) preg_replace('/^play lands or cast spells( from .+)$/', 'play lands$1 or cast spells$1', $m[2]);
        foreach (preg_split('/,? (?:or|and) (?=(?:cast|play|activate)\b)/', $does) as $deed) {
            $read = self::deedForbidden($deed);
            if ($read === null) {
                return null;
            }
            array_push($rules, ...$read);
        }

        return $said($rules, self::FORBIDDEN[strtolower($m[1])], strtolower($m[1]));
    }

    /**
     * One thing that can't be done, such as `cast more than one noncreature spell each turn` or `activate abilities`.
     *
     * @param string $deed
     *
     * @return list<array>|null
     */
    private static function deedForbidden(string $deed): ?array
    {
        if ($deed === 'play cards from their hand') {
            return [['deed' => 'cast', 'what' => '{any}', 'from' => ['hand']], ['deed' => 'land', 'what' => '{any}', 'from' => ['hand']]];
        }
        if (preg_match('/^cast more than (one|two) (.*?)spells? each turn$/', $deed, $m)) {
            $what = self::spellsForbidden(rtrim($m[2]));

            return $what === null ? null : [['deed' => 'cast', 'what' => $what, 'more' => $m[1] === 'one' ? 1 : 2]];
        }
        if (preg_match('/^(?<deed>cast|play) (?:additional )?(?<what>.*?)(?<noun>spells?|lands|land cards)(?<limit> (?:with|of) .+?)?(?<from> from .+)?$/', $deed, $m) && ($m['deed'] === 'cast') === str_starts_with($m['noun'], 'spell')) {
            // `with mana value greater than the number of lands that player controls`: counted for whoever casts it.
            $m['limit'] = str_replace('that player controls', 'you control', $m['limit'] ?? '', $theirs);
            $what = $m['deed'] === 'play' ? ($m['what'] === '' && ($m['limit'] ?? '') === '' ? '{any}' : null) : self::spellsForbidden(rtrim($m['what']), $m['limit'] ?? '');
            $from = self::zonesForbidden($m['from'] ?? '');

            return $what === null || $from === null ? null : [['deed' => $m['deed'] === 'cast' ? 'cast' : 'land', 'what' => $what] + $from + ($theirs > 0 ? ['theirs' => true] : [])];
        }
        if ($deed === "activate planeswalkers' loyalty abilities" || $deed === 'activate loyalty abilities of planeswalkers') {
            return [['deed' => 'activate', 'what' => '{planeswalker}', 'loyalty' => true]];
        }
        if (preg_match("/^activate abilities(?: of (?<of>.+?))?(?<mana> that aren't mana abilities| unless they're mana abilities)?(?<loyal> or loyalty abilities)?$/", $deed, $m)) {
            $of = $m['of'] ?? '';
            if (preg_match('/^cards in graveyards$/', $of)) {
                return [['deed' => 'activate', 'what' => '{any}', 'from' => ['graveyard']]];
            }
            $what = $of === '' ? '{any}' : self::permanentsNamed(str_replace(', or ', ', and ', $of)) ?? self::permanentsNamed($of);

            return $what === null ? null : [['deed' => 'activate', 'what' => $what] + (($m['mana'] ?? '') === '' ? [] : ['mana' => true]) + (($m['loyal'] ?? '') === '' ? [] : ['loyalty' => false])];
        }

        return null;
    }

    /** Which spells: `noncreature`, with ` with mana value 3 or less`, ` of the chosen color`. */
    private static function spellsForbidden(string $words, string $limit = ''): ?string
    {
        $limit = (string) preg_replace('/ with \{X\} in their mana costs$/', ' with {X} in its mana cost', $limit);
        $terms = match ($limit) {
            ' with even mana values' => ['even'],
            default => null,
        };
        $what = self::spellsNamed(lcfirst($words), $terms === null ? $limit : '');

        return $what === null ? null : '{'.implode('&', [...$what === 'any' && $terms !== null ? [] : [$what], ...$terms ?? []]).'}';
    }

    /** ` from graveyards or libraries`, ` from anywhere other than their hands`. */
    private static function zonesForbidden(string $from): ?array
    {
        if ($from === '') {
            return [];
        }
        if (in_array($from, [' from anywhere other than their hands', ' from anywhere other than their hand'], true)) {
            return ['notFrom' => ['hand']];
        }
        $zones = preg_split('/ or |, or |, /', substr($from, 6));
        $known = ['graveyards' => 'graveyard', 'libraries' => 'library', 'exile' => 'exile', 'your hand' => 'hand', 'their hands' => 'hand', 'their hand' => 'hand'];

        return array_diff($zones, array_keys($known)) !== [] ? null : ['from' => array_map(fn (string $zone) => $known[$zone], $zones)];
    }
}
