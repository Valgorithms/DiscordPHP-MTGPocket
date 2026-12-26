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
 * Reads who gains control of what, and for how long, the same way for every wording that says it.
 *
 * `Target opponent gains control of CARDNAME`, `Gain control of target creature
 * for as long as you control CARDNAME` and `Exchange control of …` each become
 * the effect `control` or `exchange`; see {@see Control} for what they do.
 *
 * @since 0.8.0
 */
trait ControlText
{
    /** How long it lasts, as {@see Control::controlLasts()} knows it; unsaid is for good. */
    private const array CONTROL_LASTS = [
        '' => 'always',
        ' until end of turn' => null,
        ' until the end of your next turn' => 'next turn',
        ' for as long as you control CARDNAME' => 'controls',
        ' for as long as CARDNAME remains on the battlefield' => 'stays',
        ' for as long as CARDNAME remains tapped' => 'tapped',
        ' for as long as you control CARDNAME and CARDNAME remains tapped' => 'controls tapped',
    ];

    /** Of which player there is most of what, for `the player who has the most cards in hand`; `least` for the lowest. */
    private const array MOST_OF = [
        'has the most cards in hand' => 'hand',
        'has the most life' => 'lives most',
        'with the most life' => 'lives most',
        'with the highest life total' => 'lives most',
        'with the lowest life total' => 'least lives most',
    ];

    /** What says that a permanent is the one a sentence before was about. */
    private const string THAT_ONE = 'that (?:creature|permanent|artifact|land|enchantment|planeswalker|Equipment|Vehicle|Aura)';

    /**
     * Sentences that change who controls something.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function controlChanges(string $sentence): ?array
    {
        // `Exchange control of target land you control and target land an opponent controls.`, `… of CARDNAME and target …`, `… of two target creatures.`
        if (preg_match('/^exchange control of (.+)$/i', $sentence, $m)) {
            if (preg_match('/^two (other )?target (.+?)s$/', $m[1], $two)) {
                $one = self::controlled(($two[1] === '' ? '' : 'another ')."target {$two[2]}");

                return ! isset($one['target']) ? null : [['type' => 'chosen', 'distinctTargets' => 2] + $one, ['type' => 'exchange', 'with' => 'previous'] + $one];
            }
            if (! preg_match('/^(CARDNAME|that permanent|target .+?) and ((?:another )?target .+)$/', $m[1], $both) || ! isset(($second = self::controlled($both[2]))['target'])) {
                return null;
            }
            if ($both[1] === 'CARDNAME') {
                return [['type' => 'exchange', 'with' => 'self'] + $second];
            }
            if ($both[1] === 'that permanent') {
                // What the ability is about.
                return [['type' => 'exchange', 'with' => 'that', 'entering' => true] + $second];
            }

            return ! isset(($first = self::controlled($both[1]))['target']) ? null : [['type' => 'chosen'] + $first, ['type' => 'exchange', 'with' => 'previous'] + $second];
        }
        // `You and target opponent each gain control of all creatures the other controls until end of turn.`
        if (preg_match('/^you and target opponent each gain control of (all .+?) the other controls( until end of turn)?$/i', $sentence, $m) && isset(($what = self::controlled($m[1]))['all'])) {
            return [['type' => 'exchange', 'target' => 'opponent', 'every' => $what['all']] + (isset($m[2]) ? ['until' => 'turn'] : [])];
        }
        // `Untap target creature and gain control of it until end of turn.`
        if (preg_match('/^untap (target .+?) and gain control of (?:it|that creature|that permanent) until end of turn$/i', $sentence, $m)) {
            $control = self::controlChanges("Gain control of {$m[1]} until end of turn");

            return $control === null ? null : [['type' => 'untap', 'target' => $control[0]['target']], ['sameTarget' => true] + array_diff_key($control[0], ['target' => 0])];
        }
        // `Each player gains control of all creatures they own.`
        if (preg_match('/^each player gains control of ((?:all|each) .+) they own$/i', $sentence, $m) && isset(($what = self::controlled($m[1]))['all'])) {
            return [['type' => 'control', 'until' => 'always', 'to' => 'owner'] + $what];
        }
        if (! preg_match('/^(?:(?:you )?gain|(an opponent|target opponent|target player|the player (?:who|with) .+?) gains) control of (.+?)( until end of turn| until the end of your next turn| for as long as .+)?$/i', $sentence, $m)
            || ($until = self::controlUntil($m[3] ?? '')) === false || ($what = self::controlled($m[2])) === null) {
            return null;
        }
        $control = ['type' => 'control'] + ($until === null ? [] : ['until' => $until]);
        $who = strtolower($m[1]);
        if (isset($what['each'])) {
            return $who === '' ? array_map(fn (array $one) => $control + $one, $what['each']) : null;
        }
        if ($who === '') {
            return [$control + array_diff_key($what, ['stack' => true])];
        }
        // `Target opponent gains control of it`: what "it" is depends on the trigger, which reads it as CARDNAME.
        if (isset($what['stack']) || isset($what['sameTarget']) && ! preg_match('/^'.self::THAT_ONE.'$/', $m[2])) {
            return null;
        }
        if (str_starts_with($who, 'the player ')) {
            $most = self::mostOf(substr($m[1], strlen('the player ')));

            return $most === null || ! isset($what['self']) ? null : [$control + $what + ['to' => 'most', 'most' => $most]];
        }
        if ($who === 'an opponent') {
            return [$control + $what + ['to' => 'opponent']];
        }
        $player = $who === 'target player' ? 'player' : 'opponent';

        // Two targets: the player, then what they gain control of.
        return isset($what['target']) ? [['type' => 'chosen', 'target' => $player], $control + $what + ['to' => 'previous']]
            : [$control + ['target' => $player] + $what + ['to' => 'target']];
    }

    /**
     * How long control lasts, as {@see Control::controlLasts()} knows it.
     *
     * @param string $words With the space before them.
     *
     * @return string|false|null Null for this turn, false when it is not read.
     */
    private static function controlUntil(string $words): string|false|null
    {
        if (array_key_exists($words, self::CONTROL_LASTS)) {
            return self::CONTROL_LASTS[$words];
        }
        // `for as long as it has a bounty counter on it`, `for as long as that creature is enchanted`
        if (preg_match('/^ for as long as (?:it|'.self::THAT_ONE.') (?:is (?<is>[a-z]+)|has an? (?<counter>\S+) counter on it)$/', $words, $m)) {
            $read = ObjectText::read(isset($m['counter']) ? "permanent with a {$m['counter']} counter on it" : "{$m['is']} permanent");

            return $read === null || $read['rest'] !== '' ? false : "while {{$read['selector']}}";
        }

        return false;
    }

    /**
     * Of what someone has the most, as two counts: of yours, and of the opponent's.
     *
     * @param string $words `who controls the most creatures`, `with the most life`.
     *
     * @return string[]|null
     */
    private static function mostOf(string $words): ?array
    {
        if (preg_match('/^who controls the most (.+)$/', $words, $m)) {
            $read = ObjectText::read($m[1]);

            return $read === null || $read['rest'] !== '' || $read['noun'] === 'card' ? null : ["board you {{$read['selector']}}", "board opp {{$read['selector']}}"];
        }
        $of = self::MOST_OF[(string) preg_replace('/^who (?=has )/', '', $words)] ?? null;

        return match (true) {
            $of === null => null,
            str_starts_with($of, 'least ') => [substr($of, 6).' opp', substr($of, 6).' you'],
            default => ["{$of} you", "{$of} opp"],
        };
    }

    /**
     * A line about who gains control of what, said as others are.
     *
     * @param string $line
     *
     * @return string
     */
    private static function handedOver(string $line): string
    {
        if (! preg_match('/\b(?:control of|own|controls?|attached|with)\b/', $line)) {
            return $line;
        }

        // `Gain control of enchanted permanent until end of turn. Untap that permanent. It gains haste until end of turn.`
        $line = (string) preg_replace_callback('/\b(?:(?:gain control of|untap) enchanted (permanent|creature|land|artifact)\b)[^."\n]*\.(?: (?:Untap|You gain control of|It gains|That \1 gains) [^."\n]+\.)+/i', fn (array $m) => (string) preg_replace(
            ["/\\. (Untap|You gain control of) (?:that {$m[1]}|it)\\b/", "/\\. (?:That {$m[1]}|It) (?=gains )/"],
            [". \$1 enchanted {$m[1]}", ". Enchanted {$m[1]} "],
            $m[0]
        ), $line);

        return (string) preg_replace([
            // Two players: there is one other.
            '/\bChoose another player\. That player (?=gains control)/',
            "/\\b(Whenever you're dealt combat damage, )the attacking player (gains control of CARDNAME) and untaps it\\./",
            // `For as long as CARDNAME remains on the battlefield, gain control of that permanent, it loses all abilities, and it can't attack or block.`
            '/\bFor as long as ([^,.]+), gain control of ('.self::THAT_ONE."), it loses all abilities, and it can't attack or block\\./",
            // `If …, gain control of that creature until end of turn, untap it, and it gains haste until end of turn.`
            '/\b(If [^,.]+), (gain control of ('.self::THAT_ONE.') until end of turn), untap it, and it gains ([^.]+)\./i',
            // Two players: you have your own already.
            '/\beach player gains control of (each [^.,]+?) they own that you control\b/i',
            // The one who controls CARDNAME picks: that is to keep it or to give it away.
            '/\bIf two or more players are tied for lowest life total, you choose one of them, and that player gains control of CARDNAME\./',
            '/\bif a player ([^,]+) than each other player\b/',
            // `Gain control of target nonland permanent an opponent controls. That opponent draws three cards.`
            '/(\btarget [^.]*? an opponent controls\b[^.]*\. )That opponent (?=draws|loses|gains|discards|creates|mills)/',
            '/\bWhenever enchanted (creature|permanent) becomes the target of [^,]+, .*?\bcontrol of \Kthat \1\b/',
            '/\bEquipment that were (?=attached to )/',
            "/\\bwith (?:that spell's mana value|the same mana value as that spell)(?![\\w'-])/",
            // `target creature you control and target creature with power less than or equal to that creature's power an opponent controls`; see AgreeText.
            "/\\b(target \\w+ you control and target \\w+) with (power|mana value) less than or equal to that \\w+'s \\2( an opponent controls)/",
            "/\\bwith greater (power|toughness|mana value) than (that \\w+)(?!['\\w-])/",
        ], [
            'An opponent ',
            '$1an opponent $2. Untap CARDNAME.',
            "Gain control of \$2 for as long as \$1. It loses all abilities and can't attack or block for as long as \$1.",
            '$1, $2. $1, untap $3. $1, $3 gains $4.',
            "an opponent gains control of \$1 you control but don't own",
            'If two or more players are tied for lowest life total, you may have an opponent gain control of CARDNAME.',
            'if a player $1 than another player',
            '$1An opponent ',
            'enchanted creature',
            'Equipment ',
            "with mana value equal to that spell's mana value",
            '$1$3 with equal or lesser $2',
            "with \$1 greater than \$2's \$1",
        ], $line);
    }

    /**
     * What changes hands.
     *
     * @param string $words
     *
     * @return array|null `target`, `self`, `sameTarget`, `entering`, `enchanted`, `all`, `stack` for a spell, or `each` for several targets.
     */
    private static function controlled(string $words): ?array
    {
        if ($words === 'CARDNAME') {
            return ['self' => true];
        }
        // What a trigger is about; see TriggerText::triggerBody().
        if ($words === 'THATONE') {
            return ['entering' => true];
        }
        if ($words === 'it' || preg_match('/^'.self::THAT_ONE.'$/', $words)) {
            return ['sameTarget' => true];
        }
        if (preg_match('/^enchanted (?:creature|permanent|land|artifact)$/', $words)) {
            return ['enchanted' => true];
        }
        // `Gain control of target noncreature spell.`
        if (preg_match('/^target (.*\bspell\b.*)$/', $words, $m) && ($kind = self::onStack($m[1])) !== null) {
            return ['target' => $kind, 'stack' => true];
        }
        // `two target creatures`, for as many effects.
        if (preg_match('/^(?:two|three|four) (?:other )?target /', $words)) {
            $each = array_map(fn (array $one) => array_diff_key($one, ['type' => true]), $done = self::plainSentence("Destroy {$words}") ?? []);

            return count($each) < 2 || array_unique(array_column($done, 'type')) !== ['destroy'] || count(array_column($each, 'target')) !== count($each) ? null : ['each' => $each];
        }
        // Any one target or group that something can be done to; see typedEffect() for types.
        $done = preg_match('/^(?:another )?target |^(?:all|each) /', $words) ? self::plainSentence("Destroy {$words}") : null;
        $what = count($done ?? []) === 1 && $done[0]['type'] === 'destroy' ? array_diff_key($done[0], ['type' => true]) : [];

        return in_array(array_keys($what), [['target'], ['all']], true) ? $what : null;
    }
}
