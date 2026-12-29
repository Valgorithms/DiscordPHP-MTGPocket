<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Game;

/**
 * Says keyword abilities in full, in the words of the comprehensive rules
 * (702), so that whatever reads those words reads the keyword too. Only
 * those with nothing of their own in the engine are here: `Champion a
 * Goblin`, `Rampage 2`, `Ward—Sacrifice a creature`.
 *
 * @since 0.8.0
 */
trait KeywordText
{
    /**
     * What a keyword says, after what follows it: `{n}` a number, `{cost}`
     * mana, `{what}` other words. Each line of one is an ability of its own.
     */
    private const array IN_FULL = [
        'Absorb {n}' => 'If a source would deal damage to CARDNAME, prevent {n} of that damage.',
        'Aura swap {cost}' => '{cost}: Exchange CARDNAME with an Aura card in your hand.',
        'Amplify {n}' => 'As CARDNAME enters, reveal any number of cards that share a creature type with CARDNAME from your hand. CARDNAME enters with {n} +1/+1 counters on it for each card revealed this way.',
        'Bloodthirst X' => 'CARDNAME enters with X +1/+1 counters on it, where X is the amount of damage dealt to your opponents this turn.',
        'Champion an? {what}' => "When CARDNAME enters, sacrifice it unless you exile another {what} you control.\nWhen CARDNAME leaves the battlefield, return the exiled card to the battlefield under its owner's control.",
        'Dethrone' => "Whenever CARDNAME attacks, if an opponent has at least as much life as you, put a +1/+1 counter on CARDNAME.",
        'Frenzy {n}' => "Whenever CARDNAME attacks and isn't blocked, it gets +{n}/+0 until end of turn.",
        'Gravestorm' => 'When you cast CARDNAME, copy it for each permanent put into a graveyard from the battlefield this turn. You may choose new targets for the copies.',
        'Living metal' => "During your turn, CARDNAME is an artifact creature in addition to its other types.",
        'Melee' => 'Whenever CARDNAME attacks, if you control a creature attacking an opponent, CARDNAME gets +1/+1 until end of turn.',
        'Modular—Sunburst' => "Sunburst\nModular 0",
        'Partner with {name}' => 'When CARDNAME enters, target player may search their library for a card named {name}, reveal it, put it into their hand, then shuffle.',
        'Poisonous {n}' => 'Whenever CARDNAME deals combat damage to a player, that player gets {n} poison counters.',
        'Provoke' => 'Whenever CARDNAME attacks, untap up to one target creature defending player controls. That creature blocks CARDNAME this turn if able.',
        'Rampage {n}' => 'Whenever CARDNAME becomes blocked, it gets +{n}/+{n} until end of turn for each creature blocking it beyond the first.',
        'Ripple {n}' => 'When you cast CARDNAME, you may reveal the top {n} cards of your library. You may cast any number of spells with the same name as CARDNAME from among them without paying their mana costs. Then put the rest on the bottom of your library in any order.',
        'Transfigure {cost}' => "{cost}, Sacrifice CARDNAME: Search your library for a creature card with mana value equal to CARDNAME's mana value, put that card onto the battlefield, then shuffle. Activate only as a sorcery.",
        // Two costs that a hybrid symbol says at once, for each time it is paid.
        'Cumulative upkeep \{([WUBRG])\} or \{([WUBRG])\}' => 'Cumulative upkeep {$1/$2}',
        'Equip \{(\d)\} or \{([WUBRG])\}' => 'Equip {$1/$2}',
        'Cumulative upkeep—Add (\{[WUBRGC]\})' => "At the beginning of your upkeep, put an age counter on CARDNAME. You may add \$1 for each age counter on CARDNAME. If you don't, sacrifice CARDNAME.",
        'Cumulative upkeep—Flip a coin' => "At the beginning of your upkeep, put an age counter on CARDNAME. You may flip a coin for each age counter on CARDNAME. If you don't, sacrifice CARDNAME.",
        'Cumulative upkeep—Put a \+1\/\+1 counter on a creature an opponent controls' => "At the beginning of your upkeep, put an age counter on CARDNAME. If your opponents control no creatures, sacrifice CARDNAME. If an opponent controls a creature, you may put a +1/+1 counter on a creature an opponent controls for each age counter on CARDNAME. If you don't, sacrifice CARDNAME.",
        'Cumulative upkeep—An opponent gains (\d) life' => "At the beginning of your upkeep, put an age counter on CARDNAME. You may have each opponent gain \$1 life for each age counter on CARDNAME. If you don't, sacrifice CARDNAME.",
    ];

    /** Landwalk of a kind of land (702.14), besides the basic land types. */
    private const string LANDWALK = '(?:nonbasic|snow|legendary|artifact) landwalk|desertwalk';

    /**
     * A text with the keywords that are lines of their own said in full.
     *
     * @param string $text
     *
     * @return string
     */
    private static function keywordsInFull(string $text): string
    {
        // `When a Faerie is championed with CARDNAME, …` follows what its champion ability does (702.72c).
        $text = (string) preg_replace('/^Champion (an?) ([A-Z][a-z]+)\n((?:.+\n)*?)When \1 \2 is championed with CARDNAME, (.+)$/m', "When CARDNAME enters, you may exile another \$2 you control. When you do, \$4 If you don't, sacrifice CARDNAME.\nWhen CARDNAME leaves the battlefield, return the exiled card to the battlefield under its owner's control.\n\$3", $text);
        // Whoever cast the spell or activated the ability pays (702.21a); mana and life are Game::wardCost().
        $text = (string) preg_replace_callback('/^Ward—(?!Pay \d+ life\b)([^".\n]+)\.?$/m', function (array $m): string {
            $pays = (string) preg_replace(['/, Pay (?=\d+ life)/', '/^\{/', '/ or pay (?=\{)/'], [' and ', 'Pay {', ' or pays '], $m[1]);
            $pays = (string) preg_replace_callback('/^[A-Z][a-z]+/', fn (array $verb) => lcfirst($verb[0]).'s', $pays);
            $pays = (string) preg_replace('/^pays life equal to (.+)$/', 'pays X life, where X is $1', $pays);

            return "Whenever CARDNAME becomes the target of a spell or ability an opponent controls, counter that spell or ability unless that player {$pays}.";
        }, $text);

        return (string) preg_replace_callback('/^('.self::sayable().')\.?$/m', fn (array $m) => self::sayInFull($m[1]) ?? $m[0], $text);
    }

    /**
     * The same where something is given one: `Enchanted creature has
     * poisonous 3.` gives an ability in quotes, read by {@see QuotedText}.
     *
     * @param string $text
     *
     * @return string
     */
    private static function keywordsGiven(string $text): string
    {
        return (string) preg_replace_callback('/(?<=\bhas |\bhave |\bgains |\bgain )('.self::sayable().')(?=$|[.,]| until | and )/m', function (array $m): string {
            $full = self::sayInFull(ucfirst($m[1]));

            return $full === null || str_contains($full, "\n") ? $m[0] : '"'.strtr($full, ['. CARDNAME' => '. This creature', 'CARDNAME' => 'this creature']).'"';
        }, $text);
    }

    /**
     * Backup (702.165) gives another creature the abilities printed below
     * it: each line of the card after it, on its own.
     *
     * @param CardDefinition $card
     * @param array          $result What was read.
     *
     * @return array
     */
    private static function backedUp(CardDefinition $card, array $result): array
    {
        $text = str_replace(self::namesOf($card), 'this creature', (string) preg_replace('/\s*\([^)]*\)/', '', $card->text));
        $given = preg_match('/^Backup \d+\n(.+)$/ms', $text, $m) ? array_map(ucfirst(...), array_filter(explode("\n", $m[1]), fn (string $line) => $line !== '')) : [];
        foreach ($given as $line) {
            if (! self::isRead($line, 'creature')) {
                $result['unsupported'][] = 'Backup N';

                return $result;
            }
        }
        foreach ($result['triggered'] as $i => $ability) {
            if (($ability['effects'][0]['type'] ?? '') === 'backup') {
                $result['triggered'][$i]['effects'][0]['keywords'] = array_values(array_map(fn (string $line) => self::GIVEN.$line, $given));
            }
        }

        return $result;
    }

    /** What any of those keywords looks like, for the texts that have none. */
    private static function sayable(): string
    {
        static $any = null;

        return $any ??= '(?i:'.implode('|', [self::LANDWALK, ...array_map(self::keywordPattern(...), array_keys(self::IN_FULL))]).')';
    }

    /** One of those keywords as part of a pattern, without names for what follows it. */
    private static function keywordPattern(string $keyword): string
    {
        return (string) preg_replace('/(?<!\\\\)\((?!\?)/', '(?:', strtr($keyword, ['{n}' => '\d+', '{cost}' => '(?:\{[^}]+\})+', '{what}' => '(?:[A-Z][a-z]+(?: or [A-Z][a-z]+)?|creature)', '{name}' => '(?-i:[A-Z][^."\n]+)']));
    }

    /** What one keyword says, or null when it isn't one of those. */
    private static function sayInFull(string $said): ?string
    {
        if (preg_match('/^(?:'.self::LANDWALK.')$/i', $said)) {
            $land = lcfirst((string) preg_replace('/walk$/', '', $said));

            return "CARDNAME can't be blocked as long as defending player controls ".match (true) {
                $land === 'desert' => 'a Desert',
                $land[0] === 'a' => "an {$land}",
                default => "a {$land}",
            }.'.';
        }
        foreach (self::IN_FULL as $keyword => $full) {
            if (preg_match('/^'.strtr($keyword, ['{n}' => '(?<n>\d+)', '{cost}' => '(?<cost>(?:\{[^}]+\})+)', '{what}' => '(?<what>[A-Z][a-z]+(?: or [A-Z][a-z]+)?|creature)', '{name}' => '(?<name>[A-Z].+)']).'$/', $said, $m)) {
                $full = strtr($full, ['{n}' => $m['n'] ?? '', '{cost}' => $m['cost'] ?? '', '{what}' => $m['what'] ?? '', '{name}' => $m['name'] ?? '', '$1' => $m[1] ?? '', '$2' => $m[2] ?? '']);

                return str_replace(' 1 poison counters', ' a poison counter', $full);
            }
        }

        return null;
    }
}
