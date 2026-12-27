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
 * Reads who can't attack or block, who must, and what it costs: `can't be
 * blocked except by creatures with haste`, `attacks each combat if able`,
 * `can't attack you unless their controller pays {2} for each of them`.
 *
 * Each is a keyword that {@see Combat} and {@see Game::canBlock()} ask for.
 * Every wording that gives something can already give keywords, so a phrase
 * in an unread line is swapped for a made-up keyword (`gains zr… until end of
 * turn`, `has zr…`) and the card is read again. The keywords the phrase
 * stands for are put where the made-up one ends up; the texts players see
 * keep the card's own words.
 *
 * @since 0.8.0
 */
trait CombatText
{
    /** What stands for a phrase while a line is read. */
    private const string RULED = 'zr[a-p]{12}';

    /** What a keyword about combat starts with; none of them changes what a description asks for. */
    public const string COMBAT_RULE = '/^(?:zr[a-p]{12}$|doesn\'t untap$|untargetable |can\'t (?:attack|block|be blocked|be equipped|be enchanted|be sacrificed|become (?:untapped|suspected)|transform|have)\b|blockable only|can block |can only attack alone$|attacks |blocks |(?:attack|block) (?:costs|takes) |must be blocked|all creatures able to block|assigns toughness|assigns nothing$|assigns as unblocked)/';

    /**
     * ` blocking or blocked by CARDNAME`, ` that blocked it this turn`, ` it blocked this combat`: which creatures
     * those are is the count `WHO foes HOW WHEN`; see Combat::foes(). Who `it` is, is said by DescribedText::countedFor().
     *
     * @return array{0: string[], 1: int, 2: bool}|null As for ObjectText::limit().
     */
    public static function facing(string $text): ?array
    {
        $who = '(?<who>CARDNAME|it|that creature|(?<host>enchanted|equipped) creature)';
        $when = 'this (?<when>turn|combat)(?![\w\'-])';
        [$how, $m] = match (true) {
            (bool) preg_match("/^(?: that(?:'s| is|'re| are))? (?<how>blocking or blocked by|blocking|blocked by) {$who}(?![\w'-])/", $text, $m) => [$m['how'], $m],
            (bool) preg_match("/^ that (?<how>blocked or (?:was|were) blocked by|blocked|(?:was|were) blocked by) {$who} {$when}/", $text, $m) => [$m['how'], $m],
            // `Equipment attached to CARDNAME`
            (bool) preg_match("/^(?: that(?:'s| is|'re| are| was| were))? (?<how>attached) to (?:that (?:land|permanent|artifact)|{$who})(?![\\w'-])/", $text, $m) => [$m['how'], $m],
            (bool) preg_match("/^ that (?<how>convoked) {$who}(?![\\w'-])/", $text, $m) => [$m['how'], $m],
            (bool) preg_match("/^ (?<how>paired) with {$who}(?![\\w'-])/", $text, $m) => [$m['how'], $m],
            // `each creature wearing that Equipment`: what that is attached to.
            (bool) preg_match("/^ (?<how>wearing) (?:(?<host>enchanted)|that) Equipment(?![\\w'-])/", $text, $m) => [$m['how'], $m],
            // `each creature it blocked this combat`
            (bool) preg_match("/^ {$who} blocked {$when}/", $text, $m) => ['blocked by', $m],
            default => ['', []],
        };
        if ($how === '') {
            return null;
        }
        $how = str_contains($how, ' or ') ? 'either' : (str_ends_with($how, ' by') ? 'attacking' : (in_array($how, ['attached', 'convoked', 'paired', 'wearing'], true) ? $how : 'blocking'));
        $who = ($m['host'] ?? '') !== '' ? 'host' : ['CARDNAME' => 'self', 'it' => 'it'][$m['who'] ?? ''] ?? 'event';

        return [[Selector::counted('one_is', "{$who} foes {$how} ".($m['when'] ?? 'now'))], strlen($m[0]), $how !== 'attached'];
    }

    /** How a phrase about combat starts. */
    private const string RULE_STARTS = '/(?<![\w\'-])(?:can\'t (?:attack|block|be blocked|be the targets? of|be equipped|be enchanted|become (?:untapped|suspected)|transform\b|have (?:\S+ )?counters? put)\b|can block (?:[^.,"]+ )?as though (?:it|they) (?:were untapped|had reach|didn\'t have (?:shadow|those abilities))\b|can block (?:only|an additional|any number of|up to \w+ additional)\b|must be blocked\b|can attack (?:this (?:turn|combat) )?as though (?:it|they) didn\'t have defender\b|assigns? combat damage equal to (?:its|their) toughness rather than (?:its|their) power\b|assigns? combat damage as though unblocked\b|assigns? no combat damage\b|(?:doesn\'t|don\'t) untap during (?:its controller\'s|their controllers?\'s?|your) untap steps?\b|(?:attacks?|blocks?) (?:or blocks? |CARDNAME |their opponent )?(?:each combat|this turn|this combat|during its controller\'s next combat phase) if able)/';

    /** Who a phrase is about when it is one creature. */
    private const string ONE = '/^(?:CARDNAME|it|that|each|target|another|up to one|enchanted|equipped|a|an)\b/i';

    /** @var array<string, string>|null Lines to read with their phrases swapped. */
    private static ?array $ruled = null;

    /** @var array<string, array{keywords: string[], swapped: string, words: string}> Phrases by what stands for them. */
    private static array $rules = [];

    /**
     * Reads a card again with the phrases about combat in its unread lines swapped for keywords.
     *
     * @param CardDefinition $card
     * @param array          $result What was read the first time.
     *
     * @return array What was read then, when that is more.
     */
    private static function ruledAgain(CardDefinition $card, array $result): array
    {
        if (self::$ruled !== null || ! preg_match(self::RULE_STARTS, $unread = implode("\n", $result['unsupported'])) && ! preg_match(self::OUTCOMES, $unread) && ! preg_match(self::OWN_CHOICE, $unread) && ! preg_match(self::OWN_WORDS, $unread) && ! preg_match(self::TURNS, $unread) && ! preg_match(self::HELD, $unread) && ! preg_match(self::PHASES, $unread) && ! preg_match(self::OF_OPPONENT, $unread) && ! preg_match(self::CHANGING, $unread) && ! preg_match(self::ABOUT_ABILITIES, $unread) && ! preg_match(self::FORBIDDING, $unread) && ! preg_match(self::ENDOWING, $unread) && ! preg_match(self::OWN_SHARE, $unread)) {
            return $result;
        }
        [$swaps, self::$held] = [[], []];
        foreach (self::lines($card) as $line) {
            if (self::isUnread($line, $result['unsupported']) && ($swapped = self::withoutOutcomes(self::withoutRules(self::withoutChanges(self::withoutAbilities(self::withoutBans(self::withoutEndowing(self::withoutPhasing(self::withoutUntapping(self::ofOneOpponent($line)))))))))) !== $line) {
                $words = fn (string $text) => (string) preg_replace('/^(?:'.self::ABILITY_WORDS.') — /u', '', $text);
                $swaps += [$line => $swapped, $words($line) => $words($swapped)];
            }
        }
        if ($swaps === []) {
            return $result;
        }
        self::$ruled = $swaps;
        try {
            $again = self::parse($card);
        } finally {
            self::$ruled = null;
        }

        if (count($again['unsupported']) >= count($result['unsupported'])) {
            return $result;
        }
        $again = self::withUntapping(self::withOutcomes(self::withRules($again) ?? $result) ?? $result);

        // A made-up counter that something else has made its own, such as a token that would enter with it, was not understood.
        return self::$held !== [] && preg_match('/"kind":"'.self::MADE_UP.'/', (string) json_encode($again)) ? $result : $again;
    }

    /**
     * A line with its phrases about combat swapped for made-up keywords.
     *
     * @param string $line
     *
     * @return string
     */
    private static function withoutRules(string $line): string
    {
        // `you may have target creature block it this turn if able`: a target it need not choose.
        $line = (string) preg_replace('/\byou may have target creature block (it|CARDNAME) this (?:turn|combat) if able/', 'up to one target creature blocks $1 this turn if able', $line);
        // Said of what can't block, not of what can't be blocked.
        if (preg_match('/^((?:.+: )?)(Creatures [^.]+?) can\'t block (creatures you control|CARDNAME|it)( this turn)?\.$/', $line, $m) && ($by = self::whom(lcfirst($m[2]))) !== null) {
            $subject = $m[3] === 'creatures you control' ? ($m[1] === '' ? 'Creatures you control' : $m[3]) : 'CARDNAME';

            return $m[1].self::swapRule(["can't be blocked by {$by}"], fn (string $rule) => self::given($subject, $rule, isset($m[4])).'.', substr($line, strlen($m[1])));
        }
        // `CARDNAME can attack as though it didn't have defender and it can't be blocked.`
        $line = (string) preg_replace("/^((?:As long as [^.]+?, )?CARDNAME can(?:'t)? [^.]+) and it (can(?:'t)? (?:be blocked|block|attack)\b)/", '$1 and $2', $line);
        $from = 0;
        while (preg_match(self::RULE_STARTS, $line, $m, PREG_OFFSET_CAPTURE, $from)) {
            $at = $m[0][1];
            $from = $at + strlen($m[0][0]);
            // What is in quotes is an ability of its own.
            if (substr_count($line, '"', 0, $at) % 2 === 1 || ($found = self::ruleAt(substr($line, $at))) === null) {
                continue;
            }
            [$before, $after] = [substr($line, 0, $at), substr($line, $at + strlen($found['words']))];
            $swapped = self::swapped($before, $found, $after);
            if ($swapped === null) {
                continue;
            }
            [$line, $from] = $swapped;
        }

        return $line;
    }

    /**
     * The phrase a text starts with, as far as it is understood.
     *
     * @param string $text
     *
     * @return array{keywords: string[], words: string, turn: bool, you: bool}|null
     */
    private static function ruleAt(string $text): ?array
    {
        $words = (string) preg_split('/\.(?=\s|$)|["•]/u', $text)[0];
        while ($words !== '') {
            $turn = preg_match('/ this (?:turn|combat)\b| during its controller\'s next combat phase /', $words) === 1;
            $phrase = (string) preg_replace('/ this (?:turn|combat)\b(?! if able)/', '', $words);
            $phrase = (string) preg_replace('/^((?:attack|block)s?(?: CARDNAME| their opponent)?) this (?:turn|combat) if able$/', '$1 each combat if able', $phrase);
            // Two players: who attacks can only attack its controller's opponent.
            $you = preg_match('/^can\'t attack you\b/', $phrase) === 1;
            $phrase = (string) preg_replace('/^can\'t attack you(?: or planeswalkers you control)?/', "can't attack", $phrase);
            if (($keywords = self::restrictions($phrase)) !== null) {
                return ['keywords' => $keywords, 'words' => $words, 'turn' => $turn, 'you' => $you];
            }
            $words = preg_match('/^(.+)(?:,? and |, | as long as | unless | if (?!able)|, where )/', $words, $m) ? rtrim($m[1], ',') : '';
        }

        return null;
    }

    /**
     * A line with one phrase swapped, and where to look for the next.
     *
     * @param string $before What comes before the phrase.
     * @param array  $found  See {@see ruleAt()}.
     * @param string $after
     *
     * @return array{0: string, 1: int}|null
     */
    private static function swapped(string $before, array $found, string $after): ?array
    {
        // `Until end of turn, target creature gains haste, can attack as though …, and assigns …`
        if (! $found['turn'] && preg_match('/(?:^|[.:—,] )[Uu]ntil end of turn, (?<said>[^."]+?)(?:,? and |,? )$/u', $before, $m)) {
            $gains = preg_match('/\bgains? [^.]+$/', $m['said']) === 1;
            $swapped = self::swapRule($found['keywords'], fn (string $rule) => $gains ? $rule : (preg_match('/^(?:Creatures|creatures|[^.]*\bcreatures you control)\b/', $m['said']) ? "gain {$rule}" : "gains {$rule}"), $found['words']);

            return [$before.$swapped.$after, strlen($before.$swapped)];
        }
        // `… gets +1/+0 until end of turn and can't be blocked this turn`
        if ($found['turn'] && preg_match('/^(.*)( until end of turn,? and )$/s', $before, $m)) {
            $clause = (string) preg_replace('/^.*(?:[.:] |, (?!and |[a-z ]+(?:,|$)))/s', '', $m[1]);
            $joined = preg_match('/\bgains? [^.]+$/', $clause) ? ' and ' : (preg_match('/\bgets? [+-]\w+\/[+-]\w+$/', $clause) ? (preg_match('/\bgets [^ ]+$/', $clause) ? ' and gains ' : ' and gain ') : null);
            // Anything else it does until then is a sentence of its own.
            $swapped = self::swapRule($found['keywords'], fn (string $rule) => $joined !== null ? "{$joined}{$rule} until end of turn"
                : ' until end of turn. '.(str_contains($clause, 'CARDNAME') ? 'CARDNAME' : 'It')." gains {$rule} until end of turn", $m[2].$found['words']);

            return [$m[1].$swapped.$after, strlen($m[1].$swapped)];
        }
        $subject = (string) preg_replace('/^.*(?:[.:—•] |, (?!and ))/su', '', $before);
        if ($found['turn']) {
            if ($subject === '' || str_ends_with($before, ' and ') || ! str_ends_with($before, ' ')) {
                return null;
            }
            $swapped = self::swapRule($found['keywords'], fn (string $rule) => (preg_match(self::ONE, $subject) ? 'gains' : 'gain')." {$rule} until end of turn", $found['words']);

            return [$before.$swapped.$after, strlen($before.$swapped)];
        }
        $has = preg_match(self::ONE, $subject) ? 'has' : 'have';
        // `Enchanted creature gets +2/+2 and can't attack you`: whoever controls it; see Game::keywords().
        if ($found['you'] && preg_match('/\b(?:enchanted|equipped) creature\b/i', (string) preg_replace('/^.*[.:—•] /su', '', $before))) {
            if ($found['keywords'] !== ["can't attack"]) {
                return null;
            }
            [$found['keywords'], $found['you']] = [["can't attack you"], false];
        }
        // `gets +1/+1 and can't block`, `gets +1/+2, has reach, and can't be blocked`
        if (preg_match('/,? and $/', $before, $m)) {
            if ($found['you'] && ! preg_match('/\b(?:your opponents|an opponent) controls?\b/', $before)) {
                return null;
            }
            $clause = substr($before, 0, -strlen($m[0]));
            $have = preg_match('/\b(?:has|have) (?!base )[^.]+$/', (string) preg_replace('/^.*(?:[.:—•] )/su', '', $clause)) === 1;
            $has = preg_match('/\bget [+-]|\bhave /', $clause) ? 'have' : 'has';
            $swapped = self::swapRule($found['keywords'], fn (string $rule) => $have ? " and {$rule}" : " and {$has} {$rule}", $m[0].$found['words']);

            return [$clause.$swapped.$after, strlen($clause.$swapped)];
        }
        if ($subject === '' || ! str_ends_with($before, ' ')) {
            return null;
        }
        // `… can't be blocked and has shroud`
        [$words, $more] = preg_match('/^,? and (?:has|have) /', $after, $m) ? [$found['words'].$m[0], ' and '] : [$found['words'], ''];
        $whose = $found['you'] ? 'your opponents control ' : '';
        if ($found['you'] && preg_match('/\bcontrols?\b/', $subject)) {
            return null;
        }
        $swapped = self::swapRule($found['keywords'], fn (string $rule) => "{$whose}{$has} {$rule}{$more}", $words);

        return [$before.$swapped.substr($after, strlen($words) - strlen($found['words'])), strlen($before.$swapped)];
    }

    /** Someone gaining or having a made-up keyword, as a sentence without its period. */
    private static function given(string $subject, string $rule, bool $turn): string
    {
        $one = preg_match(self::ONE, $subject) === 1;

        return $turn ? "{$subject} ".($one ? 'gains' : 'gain')." {$rule} until end of turn" : "{$subject} ".($one ? 'has' : 'have')." {$rule}";
    }

    /**
     * Words with a made-up keyword in them, for the words of the card.
     *
     * @param string[]                 $keywords What it stands for.
     * @param \Closure(string): string $write    Puts it in place.
     * @param string                   $words
     *
     * @return string
     */
    private static function swapRule(array $keywords, \Closure $write, string $words): string
    {
        $rule = 'zr'.strtr(substr(md5($write('').'|'.$words), 0, 12), '0123456789abcdef', 'abcdefghijklmnop');
        self::$rules[$rule] = ['keywords' => $keywords, 'swapped' => $write($rule), 'words' => $words];

        return self::$rules[$rule]['swapped'];
    }

    /**
     * Puts the keywords about combat where their made-up ones ended up.
     *
     * @param array  $read What was read, or a part of it.
     * @param string $part The part of the card it is, such as `anthem`.
     *
     * @return array|null Null when one ended up where it would not be understood.
     */
    private static function withRules(array $read, string $part = ''): ?array
    {
        $list = array_is_list($read);
        $whole = [];
        foreach ($read as $key => $value) {
            if (is_array($value)) {
                if (($value = self::withRules($value, $part !== '' ? $part : (string) $key)) === null) {
                    return null;
                }
            } elseif (is_string($value) && preg_match_all('/'.self::RULED.'/', $value, $m)) {
                if ($list && $value === $m[0][0]) {
                    $keywords = self::ruledKeywords($value);
                    // How many of something it costs is asked of what says so; see Game::anthems().
                    if ($part !== 'anthem' && preg_grep('/ costs #/', $keywords) !== []) {
                        return null;
                    }
                    array_push($whole, ...$keywords);

                    continue;
                }
                // The words of one can have another in them.
                for ($round = 0; $round < 3 && preg_match_all('/'.self::RULED.'/', $value, $m); $round++) {
                    foreach (array_unique($m[0]) as $rule) {
                        ['swapped' => $swapped, 'words' => $words] = self::$rules[$rule];
                        $value = str_replace([$swapped, ucfirst($swapped)], [$words, ucfirst($words)], $value);
                    }
                }
                if (preg_match('/'.self::RULED.'/', $value)) {
                    return null;
                }
            }
            if ($list) {
                $whole[] = $value;
            } else {
                $whole[$key] = $value;
            }
        }

        return $whole;
    }

    /** @return string[] What a made-up keyword stands for, with those among them worked out. */
    private static function ruledKeywords(string $rule): array
    {
        return array_merge(...array_map(fn (string $keyword) => preg_match('/^'.self::RULED.'$/', $keyword) ? self::ruledKeywords($keyword) : [$keyword], self::$rules[$rule]['keywords']));
    }

    /**
     * Which creatures a phrase names, as `{creature&kw:haste}`.
     *
     * @param string $text Such as `creatures with haste`, `Walls` or `artifact creatures and/or red creatures`.
     *
     * @return string|null
     */
    private static function whom(string $text): ?string
    {
        $text = str_replace([' or by ', ' and/or by '], ' or ', $text);
        $found = ObjectText::read($text, true);

        // Whose power or how many is asked about would not be known here.
        return $found === null || $found['length'] !== strlen($text) || ! $found['plural'] || ! $found['creatures'] || $found['noun'] !== '' || str_contains($found['selector'], '#') ? null : "{{$found['selector']}}";
    }

    /**
     * What something can't be the target of, as keywords for {@see Game::isLegalTarget()}: `spells`,
     * `blue or black spells your opponents control`, `nongreen spells or abilities from nongreen sources`.
     * Each says `spell` or `ability`, whether only an opponent's (or `seat:1`, once a spell has
     * said whose opponents it means), and what its source is.
     *
     * @param string $text
     *
     * @return string[]|null
     */
    private static function untargetable(string $text): ?array
    {
        $opponents = ' your opponents control';
        // `spells or abilities your opponents control`: of either.
        if (preg_match("/^spells or abilities({$opponents})?$/", $text, $m)) {
            return isset($m[1]) ? ['untargetable spell opp {any}', 'untargetable ability opp {any}'] : ['shroud'];
        }
        $found = [];
        foreach (preg_split('/ or (?=abilities\b)/', $text) as $part) {
            [$part, $whose] = str_ends_with($part, $opponents) ? [substr($part, 0, -strlen($opponents)), 'opp'] : [$part, 'any'];
            $what = match (true) {
                in_array($part, ['spells', 'abilities'], true) => 'any',
                (bool) preg_match('/^(.+) spells$/', $part, $m), (bool) preg_match('/^abilities from (.+) sources$/', $part, $m) => self::whatFits($m[1], false),
                default => null,
            };
            if ($what === null) {
                return null;
            }
            $found[] = 'untargetable '.(str_starts_with($part, 'abilities') ? 'ability' : 'spell')." {$whose} {{$what}}";
        }

        return $found;
    }

    /**
     * Phrases about combat that name creatures or a cost, as keywords.
     *
     * @param string $text
     *
     * @return string[]|null
     */
    private static function combatRule(string $text): ?array
    {
        if (preg_match("/^can't be the targets? of (.+)$/", $text, $m)) {
            return self::untargetable($m[1]);
        }
        // `can block an additional seven creatures each combat`, `can block any number of creatures`; see Combat::mostBlocks().
        if (preg_match('/^can block (?:(any number of)|(an) additional|an additional ([\w-]+)|up to (\w+) additional) creatures?(?: each combat)?$/', $text, $m)) {
            $n = ($m[1] !== '') ? 99 : ($m[2] !== '' ? 1 : ($m[3] === 'ninety-nine' ? 99 : self::amount($m[3] !== '' ? $m[3] : $m[4])));

            return is_int($n) ? [$n === 1 ? 'can block an additional creature each combat' : "can block {$n} additional creatures each combat"] : null;
        }
        // `can block an additional creature each combat for each Equipment attached to CARDNAME`
        if (preg_match('/^can block an additional creature each combat for each (.+)$/', $text, $m)) {
            return ($count = self::countOf($m[1])) === null ? null : ["can block more: {$count}"];
        }
        // `can't have +1/+1 counters put on them`; see Standing.
        if (preg_match('/^can\'t have (?:(\S+) )?counters? put on (?:it|them|CARDNAME)$/', $text, $m)) {
            return ["can't have ".($m[1] ?? 'any').' counters'];
        }
        // `must be blocked by an Eldrazi if able`
        if (preg_match('/^must be blocked by an? (.+) if able$/', $text, $m)) {
            return ($whom = self::whom("{$m[1]}s") ?? self::whom($m[1])) === null ? null : ["must be blocked by {$whom}"];
        }
        // `can't block and can't be blocked`
        if (preg_match('/^(.+?) and ((?:can\'t|attacks?|blocks?|must) .+)$/', $text, $m) && ($first = self::restrictions($m[1])) !== null && ($second = self::restrictions($m[2])) !== null) {
            return [...$first, ...$second];
        }
        if (preg_match('/^can\'t block or be blocked by (.+)$/', $text, $m) && ($whom = self::whom($m[1])) !== null) {
            return ["can't block {$whom}", "can't be blocked by {$whom}"];
        }
        if (preg_match('/^(can\'t be blocked except by|can\'t be blocked by|can block only|can\'t block) (.+)$/', $text, $m) && ($whom = self::whom($m[2])) !== null) {
            return [str_replace("can't be blocked except by", 'blockable only by', $m[1])." {$whom}"];
        }
        $cost = '((?:\{[^{}]+\})+)';
        // Myr Prototype: `can't attack or block unless you pay {1} for each +1/+1 counter on it`
        $text = (string) preg_replace('/ unless you pay \{1\} for each (\S+ counter) on (?:it|CARDNAME)$/', ' unless you pay {X}, where X is the number of $1s on CARDNAME', $text);
        if (preg_match("/^can't (attack|block|attack or block) unless (?:you pay|(?:their|its) controller pays) {$cost}(?: for each (?:of those creatures|creature they control that's attacking you))?(?:, where X is (.+))?$/", $text, $m)
            && str_contains($m[2], 'X') === isset($m[3])) {
            if (isset($m[3])) {
                if ($m[2] !== '{X}' || ($count = self::quantity($m[3])) === null || preg_match('/\b(?:x|its|that|event)\b/', $count)) {
                    return null;
                }
                $m[2] = "#{$count}";
            }

            return array_map(fn (string $what) => "{$what} costs {$m[2]}", explode(' or ', $m[1]));
        }
        // Leviathan: `can't attack unless you sacrifice two Islands`
        if (preg_match("/^can't (attack|block|attack or block) unless you (?!pay \{)([a-z]+ .+)$/", $text, $m) && ($paid = self::costOf($m[2])) !== null && $paid['mana'] === '' && ! isset($paid['waterbend'])) {
            return array_map(fn (string $what) => "{$what} takes ".json_encode($paid['items']), explode(' or ', $m[1]));
        }

        return match ($text) {
            'attack each combat if able' => ['attacks each combat if able'],
            // For one combat only.
            "attacks during its controller's next combat phase if able" => [self::LASTS.'their combat', 'attacks each combat if able'],
            // The player and no planeswalker, or that planeswalker; see Battles::hasToAttack().
            'attacks their opponent each combat if able', 'attack their opponent each combat if able' => ['attacks the player if able'],
            'attacks CARDNAME each combat if able', 'attack CARDNAME each combat if able' => ['attacks THISONE if able'],
            'assigns no combat damage', 'assign no combat damage' => ['assigns nothing'],
            'blocks each combat if able', 'block each combat if able' => ['blocks each combat if able'],
            'attacks or blocks each combat if able', 'attack or block each combat if able' => ['attacks each combat if able', 'blocks each combat if able'],
            "can't be equipped", "can't be enchanted", "can't be enchanted by other Auras", "can't become untapped", "can't become suspected", "can't transform", "can't be sacrificed", "can't attack its owner" => [$text],
            "can't attack alone", "can't block alone", "can't attack or block alone", 'can only attack alone' => [$text],
            "can't attack unless a creature with greater power also attacks", "can't block unless a creature with greater power also blocks" => [$text],
            "can't be blocked unless all creatures defending player controls block it" => [$text],
            default => null,
        };
    }

    /**
     * Whether all that is given is about combat, so that who gets it may depend on power and keywords.
     *
     * @param int      $power
     * @param int      $toughness
     * @param string[] $keywords
     *
     * @return bool
     */
    private static function onlyCombat(int $power, int $toughness, array $keywords): bool
    {
        return $power === 0 && $toughness === 0 && $keywords !== [] && preg_grep(self::COMBAT_RULE, $keywords, PREG_GREP_INVERT) === [];
    }
}
