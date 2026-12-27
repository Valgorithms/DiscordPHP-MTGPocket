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
 * Reads what a card says of spells and abilities on the stack: which ones,
 * and that they are copied, countered or get new targets.
 *
 * `Copy target activated or triggered ability you control from an artifact
 * source. You may choose new targets for the copy.`, `Counter target spell,
 * activated ability, or triggered ability.`, `Change the target of target
 * spell or ability with a single target.`
 *
 * Which ones is a target kind, `spell{selector}` for spells alone and
 * `onstack{selector}` for abilities too. Besides the terms of a card
 * ({@see Selector::cardTerm()}) the selector knows:
 * - `spell`, `activated`, `triggered`, `loyalty`, `exhaust`: what it is;
 * - `you`, `opp`: who controls it;
 * - `from:TERM`: what the source is;
 * - `copied`: a spell that was not cast;
 * - `single`: it has one target;
 * - `cast:hand`, `cast:graveyard`, `cast:exile`: it was cast from there;
 * - `aims:WHAT`, `only:WHAT`: one of its targets, or the one thing it targets,
 *   is that: `self`, `player.you`, `player.opp`, `player.any`, or a selector
 *   with `+` for `&`, and `/` between two of these.
 *
 * `either{SPELLS // PERMANENTS}` is a spell or a permanent, whatever fits its half.
 *
 * {@see OnStack} finds them.
 *
 * @since 0.15.0
 */
trait StackText
{
    /** Events that are about a spell or ability on the stack; see {@see OnStack::$causing}. */
    private const string ABOUT_STACK = '/^(?:one:(?:cast|copied|activated|targeted)|did:targeted|cast_\w+|(?:first|second|third)_spell\w*|(?:you|opponent|any)_cast\w*|you_copy_kind|opponent_(?:first|second)_spell|you_activate\w*|heroic\w*|\w*targeted\w*)$/';

    /** The spell or ability an event is about, as an effect names it once it is known that there is one. */
    private const string THAT = 'that spell or ability';

    /**
     * Which spells or abilities some words describe: `instant or sorcery
     * spell you control`, `activated or triggered ability from an artifact
     * source`, `spell, activated ability, or triggered ability`.
     *
     * @param string $words Without `target`.
     *
     * @return string|null A target kind.
     */
    private static function onStack(string $words): ?string
    {
        $all = [];
        $limit = '';
        $who = " (?:(?<you>you control)|you don't control|an opponent controls)";
        do {
            $before = $words;
            if (preg_match('/^(.*?) that targets (only )?(?:a single )?(.+)$/', $words, $m)) {
                if (($aims = self::whatItAims($m[3])) === null) {
                    return null;
                }
                [$words, $all[]] = [$m[1], ($m[2] === '' ? 'aims:' : 'only:').$aims];
            } elseif (preg_match('/^(.*?)'.$who.'$/', $words, $m)) {
                [$words, $all[]] = [$m[1], ($m['you'] ?? '') !== '' ? 'you' : 'opp'];
            } elseif (preg_match('/^(.+?) (?:with|that has) a single target$/', $words, $m)) {
                [$words, $all[]] = [$m[1], 'single'];
            } elseif (preg_match("/^(.*?) that (?:wasn't|weren't) cast$/", $words, $m)) {
                [$words, $all[]] = [$m[1], 'copied'];
            } elseif (preg_match("/^(.*?spells?) (?:that (?<not>wasn't|was) )?cast from (?:(?<zone>exile)|an? (?<any>graveyard)|its owner's (?<own>hand|graveyard))$/", $words, $m)) {
                [$words, $all[]] = [$m[1], ($m['not'] === "wasn't" ? 'not:' : '').'cast:'.($m['own'] ?? $m['any'] ?? $m['zone'])];
            } elseif (preg_match("/^(.*?spell) that's the (second|third|fourth) spell cast this turn$/", $words, $m)) {
                [$words, $all[]] = [$m[1], 'nth:'.self::amount(['second' => 'two', 'third' => 'three', 'fourth' => 'four'][$m[2]])];
            } elseif (preg_match("/^(.*?) that (?:isn't a mana ability|aren't mana abilities)$/", $words, $m)) {
                // Mana abilities do not use the stack.
                $words = $m[1];
            } elseif (preg_match('/^(.*?) from an? (.+) source$/', $words, $m) || preg_match('/^(.*?ability) of an? (.+)$/', $words, $m)) {
                if (($from = $m[2] === 'permanent' ? 'permanent' : self::selectorOf($m[2])) === null) {
                    return null;
                }
                $words = $m[1];
                foreach (explode('&', $from) as $clause) {
                    [$not, $clause] = str_starts_with($clause, 'not:') ? ['not:', substr($clause, 4)] : ['', $clause];
                    $all[] = $not.implode('|', array_map(fn (string $term) => "from:{$term}", explode('|', $clause)));
                }
            } elseif (preg_match("/^(.*?spell)((?: you control| you don't control| an opponent controls)?)( with .+)$/", $words, $m)) {
                [$words, $limit] = [$m[1].$m[2], $m[3].$limit];
            }
        } while ($words !== $before);

        // `instant spell, sorcery spell, activated ability, or triggered ability`: each noun, with what is said before it.
        $kinds = [];
        $spells = null;
        foreach (preg_split('/(?<=spell|ability)(?:, or |, | or )/', $words) as $part) {
            if (! preg_match('/^(?:(.+) )?(spell|ability)$/', $part, $m)) {
                // `spell or ability`, but `activated or triggered ability`.
                return null;
            }
            if ($m[2] === 'ability') {
                foreach ($m[1] === '' ? ['activated', 'triggered'] : explode(' or ', $m[1]) as $kind) {
                    if (! in_array($kind, ['activated', 'triggered', 'loyalty', 'exhaust'], true)) {
                        return null;
                    }
                    $kinds[] = $kind;
                }

                continue;
            }
            if (($kind = self::spellsNamed($m[1], $limit)) === null || $spells !== null && ! preg_match('/^\w+$/', $spells.$kind)) {
                return null;
            }
            $spells = $spells === null ? $kind : "{$spells}|{$kind}";
        }
        if ($spells === null) {
            return $limit !== '' ? null : 'onstack{'.implode('&', [implode('|', $kinds), ...$all]).'}';
        }
        if ($kinds === []) {
            return 'spell{'.implode('&', array_filter([$spells === 'any' && $all !== [] ? '' : $spells, ...$all])).'}';
        }
        // What is said of the spells says nothing of the abilities.
        $clauses = [implode('|', [...$kinds, 'spell'])];
        foreach ($spells === 'any' ? [] : explode('&', $spells) as $clause) {
            foreach (str_starts_with($clause, 'not:') ? array_map(fn (string $term) => "not:{$term}", explode('|', substr($clause, 4))) : [$clause] as $one) {
                $clauses[] = implode('|', [...$kinds, $one]);
            }
        }

        return 'onstack{'.implode('&', [...$clauses, ...$all]).'}';
    }

    /**
     * `target spell`, `up to one other target creature or spell`, `target
     * spell or nonland permanent an opponent controls` as a target kind.
     *
     * @param string $words From `target` or what stands before it to the end.
     *
     * @return string|null Null also when no spell is meant.
     */
    private static function spellOrPermanent(string $words): ?string
    {
        // `target spell, nonland permanent, or card in a graveyard`
        if (preg_match('/^(target spell), ([^,]+), or card in a graveyard$/i', $words, $m)) {
            return ($kind = self::spellOrPermanent("{$m[1]} or {$m[2]}")) === null ? null : "oneof{{$kind} // graveyard}";
        }
        if (! preg_match('/^(up to one )?(other )?target (.*\bspell\b.*)$/i', $words, $m)) {
            return null;
        }
        $some = $m[1] === '' ? '' : '?';
        if ($m[2] === '' && ($kind = self::onStack($m[3])) !== null) {
            return $some.$kind;
        }
        if (! preg_match("/^(?:spell or (.+?)|(.+?) or spell)( you control| an opponent controls| you don't control)?$/", $m[3], $what)) {
            return null;
        }
        $what += [2 => '', 3 => ''];
        $words = $what[1].$what[2];
        // `spell or permanent that's red or green`, `with mana value 1 or greater`: the one and the other.
        $both = [];
        if (preg_match("/^(.+?) that(?:'s| is) (white|blue|black|red|green)(?: or (white|blue|black|red|green))?$/", $words, $colors)) {
            $words = $colors[1];
            $both[] = implode('|', array_map(fn (string $color) => 'color:'.self::colorLetter($color), array_slice($colors, 2)));
        }
        if (($there = self::selectorOf($words)) === null) {
            return null;
        }
        array_push($both, ...array_values(preg_grep('/^(?:not:)?mv_/', explode('&', $there))), ...match ($what[3]) {
            '' => [],
            ' you control' => ['you'],
            default => ['opp'],
        });
        $there = array_values(array_unique([...array_diff(explode('&', $there), ['any', ...$both]), ...$both, ...($m[2] === '' ? [] : ['other'])]));

        return $some.'either{'.implode('&', $both ?: ['any']).' // '.implode('&', $there ?: ['permanent']).'}';
    }

    /**
     * What is done to a spell, or to a spell or permanent, that takes it from the stack without countering it:
     * `Return target spell to its owner's hand`, `Exile target spell`, `Put target spell or creature into its owner's library second from the top`.
     *
     * @return array|null An effect: `bounce`, `exile`, `airbend` or `tuck`.
     */
    private static function offTheStack(string $sentence): ?array
    {
        $what = '(?<what>(?:up to one )?(?:other )?target [^.]*?\bspell\b[^.]*?)';
        if (! preg_match("/^(?:(?<verb>exile|airbend) {$what}|return {$what} to its owner's (?<hand>hand)|put {$what} (?<put>on top of|on the bottom of|into) its owner's library(?: (?<nth>second|third) from the top)?|the owner of {$what} puts it (?<puts>.+))$/iJ", $sentence, $m)
            || ($kind = self::spellOrPermanent($m['what'])) === null) {
            return null;
        }
        $m += ['verb' => '', 'hand' => '', 'put' => '', 'nth' => '', 'puts' => ''];
        if ($m['verb'] !== '') {
            return ['type' => strtolower($m['verb']), 'target' => $kind];
        }
        $where = match (true) {
            $m['hand'] !== '' => [],
            $m['puts'] !== '' => self::ownersChoice($m['puts']),
            ($m['put'] === 'into') !== ($m['nth'] !== '') => null,
            $m['nth'] !== '' => ['nth' => $m['nth'] === 'second' ? 2 : 3],
            default => ['bottom' => $m['put'] !== 'on top of'],
        };

        return $where === null ? null : ['type' => $m['hand'] !== '' ? 'bounce' : 'tuck', 'target' => $kind] + $where;
    }

    /** `on their choice of the top or bottom of their library`, `into their library second from the top or on the bottom`. */
    private static function ownersChoice(string $where): ?array
    {
        return match (true) {
            preg_match('/^on (?:their choice of )?the top or bottom of their library$/i', $where) === 1 => ['either' => true],
            preg_match('/^into their library (second|third) from the top or on the bottom$/i', $where, $m) === 1 => ['either' => true, 'nth' => strtolower($m[1]) === 'second' ? 2 : 3],
            default => null,
        };
    }

    /** What spells `instant or sorcery`, `multicolored instant or sorcery` or `creature` and ` with mana value 2 or less` are, as a selector. */
    private static function spellsNamed(string $words, string $limit = ''): ?string
    {
        $terms = [];
        if (preg_match('/^(.*?) with \{X\} in its mana cost$/', " {$limit}", $m)) {
            [$limit, $terms] = [trim($m[1]) === '' ? '' : " {$m[1]}", ['x_cost']];
        }
        if (trim($words.$limit) === '') {
            return $terms === [] ? 'any' : implode('&', $terms);
        }
        if (preg_match('/^ with (flash|convoke)$/', "{$words}{$limit}", $m)) {
            return "kw:{$m[1]}";
        }
        $read = ObjectText::read(ltrim("{$words} spell{$limit}"), true);
        if ($read !== null && $read['rest'] === '' && $read['noun'] === 'spell') {
            return implode('&', [$read['selector'], ...$terms]);
        }
        // `an Adventure instant or sorcery spell`: both of these.
        if (preg_match('/^([A-Za-z]+) (.+ or .+|instant|sorcery|creature)$/', $words, $m) && ! preg_match('/^(?:instant|sorcery|artifact|creature|enchantment)$/', $m[1])
            && ($first = self::spellsNamed($m[1])) !== null && ($then = self::spellsNamed($m[2], $limit)) !== null) {
            return implode('&', [$first, $then, ...$terms]);
        }

        return null;
    }

    /** A description from start to end, as a selector. */
    private static function selectorOf(string $words): ?string
    {
        $kind = self::kindOf($words);

        return $kind === null ? null : substr($kind, 1, -1);
    }

    /** What a spell targets: `you or a creature you control`, `CARDNAME`, `creature`; see {@see StackText} for how that is written. */
    private static function whatItAims(string $words): ?string
    {
        $aims = [];
        // `a creature you control with power 7 or greater`
        $words = (string) preg_replace("/^(.+?)( you control| an opponent controls| you don't control)( with .+)$/", '$1$3$2', $words);
        foreach (preg_split('/ or (?=an? |you\b|player$)/', $words) as $one) {
            $one = (string) preg_replace('/^an? (?!opponent$)/', '', $one);
            $aim = ['CARDNAME' => 'self', 'it' => 'self', 'you' => 'player.you', 'player' => 'player.any', 'opponent' => 'player.opp', 'an opponent' => 'player.opp'][$one] ?? null;
            if ($aim === null) {
                $said = preg_match("/^(.+?)( you control| an opponent controls| you don't control)?( other than CARDNAME)?$/", $one, $m) ? self::selectorOf($m[1]) : null;
                if ($said === null) {
                    return null;
                }
                $said .= (($m[2] ?? '') === '' ? '' : ($m[2] === ' you control' ? '&you' : '&opp')).(($m[3] ?? '') === '' ? '' : '&other');
                if (preg_match('/\|.*\||[+\/{}]/', $said)) {
                    return null;
                }
                // `artifact|creature&you`: each of them, whole.
                $clauses = explode('&', $said);
                $either = preg_grep('/^(?!not:).*\|/', $clauses);
                $rest = array_diff_key($clauses, $either);
                $aim = implode('/', array_map(fn (string $term) => implode('+', array_filter([$term, ...$rest])), $either === [] ? [''] : explode('|', reset($either))));
            }
            $aims[] = $aim;
        }

        return implode('/', $aims);
    }

    /** What an ability does, with the spell or ability its event is about named in one way. */
    private static function aboutStack(string $event, string $text): string
    {
        if (! preg_match(self::ABOUT_STACK, $event) || str_contains($text, 'target spell') || str_contains($text, 'xile ')) {
            return $text;
        }
        $text = (string) preg_replace(['/,? and (?:you )?may choose new targets for (the cop(?:y|ies))\b/', '/^copy it if ([^.]+?)\./'], ['. You may choose new targets for $1', 'if $1, copy it.'], $text);
        $that = 'that (?:spell or ability|spell|ability)';
        // A creature that becomes the target of a spell is "it".
        $aimed = str_contains($event, 'targeted');
        $copied = $aimed ? $that : "(?:it|{$that}|the spell)";

        $text = (string) preg_replace(
            ['/\bthat (?:creature|permanent)( enters with \w+ additional \S+ counters?) on it\b/', "/^that spell(?= can't be countered\b)/"],
            [self::THAT.'$1', self::THAT],
            $text
        );

        return (string) preg_replace(
            ["/\\b(cop(?:y|ies)) {$copied}(?=\\b(?!'))/i", "/\\bcounter ".($aimed ? $that : "(?:it|{$that})")."(?=\\b(?!'))/i", "/\\bnew targets for (?:{$that}|the spell)\\b/i", "/\\bchange the target of {$that}(?=\\b(?!'))/i", "/\\bunless (?:(?:its|{$that}'s) controller|that player)(?= pays\\b)/"],
            ['$1 '.self::THAT, 'counter '.self::THAT, 'new targets for '.self::THAT, 'change the target of '.self::THAT, 'unless its controller'],
            $text
        );
    }

    /**
     * `Copy target instant or sorcery spell you control twice`, `copy that
     * spell, except the copy isn't legendary`, `counter target activated
     * ability`, `change the target of target spell with a single target`.
     *
     * @param string $sentence
     *
     * @return array|null An effect: `copy_spell`, `counter` or `retarget`.
     */
    private static function doneOnStack(string $sentence): ?array
    {
        // `Whenever you cast a creature spell, that creature enters with an additional +1/+1 counter on it.`
        if (preg_match('/^'.self::THAT.' enters with (?<n>\w+) additional (?<kind>\S+) counters?$/i', $sentence, $m) && is_int($n = self::amount($m['n']))) {
            return ['type' => 'enters_with', 'amount' => $n, 'kind' => $m['kind'], 'thatStack' => true];
        }
        if (preg_match('/^(?:target (?<target>[^,.]*spell)|(?<that>'.self::THAT.')) can\'t be countered(?: this turn)?$/i', $sentence, $m)) {
            $kind = $m['target'] === '' ? null : self::onStack($m['target']);

            return $m['target'] !== '' && $kind === null ? null : ['type' => 'uncounterable'] + ($kind === null ? ['thatStack' => true] : ['target' => $kind]);
        }
        // `Whenever you cast an instant spell from your hand, exile that card with a dream counter on it instead of putting it into your graveyard as it resolves.`
        if (preg_match('/^(?:exile (?:'.self::THAT.'|that (?:card|spell))(?: with an? (?<kind>\w+) counter on (?:it|CARDNAME))? instead of putting (?:it|CARDNAME) into|put (?:'.self::THAT.'|that (?:card|spell)) into (?<hand>your hand) instead of into) (?:your|its owner\'s) graveyard as (?:it|CARDNAME) resolves(?: (?<then>for plotting|for a while))?$/i', $sentence, $m)) {
            return ['type' => 'goes_to', 'thatStack' => true, 'to' => ($m['hand'] ?? '') === '' ? 'exile' : 'hand'] + (($m['kind'] ?? '') === '' ? [] : ['counters' => [$m['kind'] => 1]])
                + (['for plotting' => ['plot' => true], 'for a while' => ['back' => true]][$m['then'] ?? ''] ?? []);
        }
        // `Exile target spell. It becomes plotted.`
        if (preg_match('/^(?:it|that card|(each card exiled this way)) becomes plotted$/i', $sentence, $m)) {
            $plotted = ['type' => 'plotted', 'sameTarget' => true];

            return isset($m[1]) ? ['type' => 'each_done', 'did' => 'exile now {any}', 'effects' => [$plotted]] : $plotted;
        }
        $which = 'target (?<target>(?:[^,.]+?(?:, [^,.]+)*?)?(?:spell|ability|abilities|activated ability|triggered ability)(?: (?!if |twice\b|\w+ times\b|to (?:CARDNAME|enchanted creature)$)[^,.]+?)?)|(?<that>'.self::THAT.')';
        $aim = function (array $m): ?array {
            if (($m['target'] ?? '') === '') {
                return ['thatStack' => true];
            }

            return ($kind = self::onStack($m['target'])) === null ? null : ['target' => $kind];
        };
        $often = '(?: (?<times>twice|(?:two|three|four|five|X) times))?';
        if (preg_match("/^(?:(?<by>that player|each other player|the controller of) )?cop(?:y|ies) (?:{$which}){$often}(?:, except (?<except>.+))?$/i", $sentence, $m) && $m['by'] !== 'the controller of'
            && ($about = $aim($m)) !== null) {
            $except = [];
            if (($m['except'] ?? '') !== '' && ($except = self::copyExceptions(self::ofTheCopy($m['except']))) === null) {
                return null;
            }
            $times = match (strtolower($m['times'] ?? '')) {
                '' => [],
                'twice' => ['amount' => 2],
                'x times' => ['amount' => 'X'],
                default => ['amount' => self::amount(strtolower(explode(' ', $m['times'])[0]))],
            };

            return ['type' => 'copy_spell'] + $about + $times + ($except === [] ? [] : ['except' => $except]) + ($m['by'] === '' ? [] : ['by' => ['that player' => 'caster', 'each other player' => 'others'][strtolower($m['by'])]]);
        }
        // `You may copy CARDNAME and may choose a new target for the copy.`: the spell that says so, as it resolves.
        if (preg_match('/^copy CARDNAME( with new targets)?$/i', $sentence, $m)) {
            return ['type' => 'copy_spell', 'own' => true] + (isset($m[1]) ? ['new' => true] : []);
        }
        // `Counter all spells your opponents control and all abilities your opponents control.`, `Exile all other spells.`
        if (preg_match('/^(?<does>counter|exile) all (?<what>(?:other )?(?:spells|abilities)(?: [^,.]+?)??)(?: and all (?<more>abilities(?: [^,.]+)?))?$/i', $sentence, $m)) {
            $kinds = array_map(fn (string $words) => self::onStack((string) preg_replace(['/^other /', '/^spells\b/', '/^abilities\b/'], ['', 'spell', 'ability'], str_replace('your opponents control', 'an opponent controls', $words))), array_filter([$m['what'], $m['more'] ?? '']));

            return in_array(null, $kinds, true) || strtolower($m['does']) === 'exile' && ! str_contains($m['what'], 'spells') ? null : ['type' => 'counter_all', 'of' => array_values($kinds)] + (strtolower($m['does']) === 'exile' ? ['exiled' => true] : []);
        }
        // `The controller of target instant or sorcery spell copies it.`
        if (preg_match('/^the controller of target ([^,.]+? spell) copies it$/i', $sentence, $m) && ($kind = self::onStack($m[1])) !== null) {
            return ['type' => 'copy_spell', 'target' => $kind, 'by' => 'caster'];
        }
        if (preg_match("/^counter (?<some>up to one )?(?:{$which})(?: unless (?:its|that ability's) controller pays (?<cost>(?:\\{[^{}]+\\})+))?(?<free> if no (?:colored )?mana was spent to cast it)?$/i", $sentence, $m) && ($about = $aim($m)) !== null) {
            $free = ($m['free'] ?? '') === '' ? [] : ['ifCondition' => (string) self::condition(str_replace([' if ', 'cast it'], ['', isset($about['target']) ? 'cast AIMED' : 'cast THAT'], $m['free']))];

            return ['type' => 'counter'] + $free + (($m['some'] ?? '') === '' ? $about : ['target' => '?'.($about['target'] ?? '')]) + (($m['cost'] ?? '') === '' ? [] : ['unless' => $m['cost']]);
        }
        if (preg_match("/^(?:you may )?choose new targets for (?:{$which})$/i", $sentence, $m) && ($about = $aim($m)) !== null) {
            return ['type' => 'retarget'] + $about;
        }
        if (preg_match("/^change (?<which>the|a) targets? of (?:{$which}?)(?<to> to (?<whom>CARDNAME|enchanted creature))?$/i", $sentence, $m) && (strtolower($m['which']) === 'the' || ($m['to'] ?? '') !== '') && ($about = $aim($m)) !== null) {
            return ['type' => 'retarget', 'must' => true] + $about + (($m['to'] ?? '') === '' ? [] : ['to' => ($m['whom'] ?? '') === 'CARDNAME' ? 'self' : 'host']);
        }

        return null;
    }

    /** `the copy isn't legendary` as an exception says it of what is copied. */
    private static function ofTheCopy(string $except): string
    {
        return (string) preg_replace(['/\bthe cop(?:y is|ies are) (?=an? |the |not |\d)/', "/\\bthe copies aren't /", '/\bthe copy\b/', '/ if the spell is legendary$/', '/^it gains\b|(?<=, |and )it gains\b/'], ["it's ", "it isn't ", 'it', '', 'it has'], $except);
    }

    /**
     * What a sentence adds to the copies made before it: new targets, what
     * they target, or how they differ.
     *
     * @param string  $sentence
     * @param array[] $effects
     *
     * @return bool
     */
    private static function aboutStackCopy(string $sentence, array &$effects): bool
    {
        $last = array_key_last($effects);
        // `You may choose new targets for target instant or sorcery spell. Then copy that spell.`
        if (preg_match('/^(?:Then )?copy (?:that spell(?: or ability)?|it)$/i', $sentence) && preg_match('/^(?:spell|onstack)\{/', $effects[$last]['target'] ?? '')) {
            $effects[] = ['type' => 'copy_spell', 'sameTarget' => true];

            return true;
        }
        // `Gain control of target noncreature spell. You may choose new targets for it.`
        if ($effects[$last]['type'] === 'control' && str_starts_with($effects[$last]['target'] ?? '', 'spell{') && preg_match('/^You may choose new targets for (?:it|that spell)$/', $sentence)) {
            $effects[] = ['type' => 'retarget', 'sameTarget' => true];

            return true;
        }
        // `If a permanent's ability is countered this way, that permanent loses all abilities …`: what the countered ability was of; see effectCounter().
        if ($effects[$last]['type'] === 'counter' && preg_match("/^(?:If (?:a permanent's ability|an ability of an? (?<of>.+)) is countered this way, )?that permanent gains? (?<rule>".self::RULED.') until end of turn$/i', $sentence, $m)) {
            $of = ($m['of'] ?? '') === '' ? null : self::permanentsNamed($m['of']);
            $effects[] = ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => [$m['rule']], 'those' => true] + ($of === null ? [] : ['subtype' => $of]);

            return ($m['of'] ?? '') === '' || $of !== null;
        }
        $copy = &$effects[$last];
        // `you may pay {2}. If you do, copy that spell. You may choose new targets for the copy.`
        while (in_array($copy['type'], ['optional_cost', 'reflexive'], true) && ($copy['then'] ?? []) !== []) {
            $copy = &$copy['then'][array_key_last($copy['then'])];
        }
        // `Copy target instant or sorcery spell, then return it to its owner's hand.`
        if ($copy['type'] === 'copy_spell' && isset($copy['target']) && preg_match("/^Return that spell to its owner's hand$/", $sentence)) {
            $effects[] = ['type' => 'bounce', 'sameTarget' => true];

            return true;
        }
        if ($copy['type'] !== 'copy_spell') {
            return false;
        }
        if (preg_match('/^(?:If you do, )?(?:[Yy]ou|They|That player|Each of those players) may choose new targets for (?:the copy|the copies|that copy|those copies|their copy|the copy they control)$/', $sentence)) {
            foreach ($effects as $i => $effect) {
                if ($effect['type'] === 'copy_spell') {
                    $effects[$i]['new'] = true;
                }
            }
            $copy['new'] = true;

            return true;
        }
        if (preg_match("/^(?:If (?:it's|the copy is) a permanent spell, (?:the copy|it)|The copy) (gains|has) (.+)$/", $sentence, $m) && ($except = self::copyExceptions("it has {$m[2]}")) !== null) {
            $copy['except'] = ($copy['except'] ?? []) + $except;

            return true;
        }
        if (isset($copy['aim']) || isset($copy['new'])) {
            return false;
        }
        // `Create a 1/1 red Soldier creature token, then copy that spell. The copy targets that token.`
        if (preg_match('/^The copy targets (CARDNAME|that token)$/', $sentence, $m) && ($m[1] === 'CARDNAME' || ($effects[$last - 1]['type'] ?? '') === 'token')) {
            $copy['aim'] = $m[1] === 'CARDNAME' ? 'self' : 'made';

            return true;
        }
        if (($copy['each'] ?? null) !== null && preg_match('/^Each copy targets a different one of (?:those|them)\b[^.]*$/', $sentence)) {
            return true;
        }
        // `If CARDNAME was cast from a graveyard, copy that spell twice instead.`
        if (preg_match('/^If (.+), copy (?:that spell|it) (twice|three times) instead$/', $sentence, $m) && ($if = self::condition($m[1])) !== null && ! isset($copy['amount'])) {
            $copy += ['insteadIf' => $if, 'insteadAmount' => $m[2] === 'twice' ? 2 : 3];

            return true;
        }

        return false;
    }

    /** `Copy that spell for each other creature you control that spell could target`: one for each. */
    private static function copiesForEach(string $sentence): ?array
    {
        if (! preg_match('/^(?:(that player) )?cop(?:y|ies) (?:'.self::THAT.') for each other (.+?) (?:that )?(?:'.self::THAT.'|that (?:spell|ability)|the spell|it) could target$/i', $sentence, $m)) {
            return null;
        }
        $kind = preg_match('/^(.+?)( you control| they control)?$/', $m[2], $whose) ? self::selectorOf($whose[1]) : null;

        return $kind === null ? null : ['type' => 'copy_spell', 'thatStack' => true, 'each' => $kind.(($whose[2] ?? '') === '' ? '' : '&you')] + ($m[1] === '' ? [] : ['by' => 'caster']);
    }
}
