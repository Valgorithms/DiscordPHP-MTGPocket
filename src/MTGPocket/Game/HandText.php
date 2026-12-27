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
 * Reads what is done with the cards of a hand that is looked at or revealed,
 * or with some of them: `Target opponent reveals their hand. You choose a
 * nonland card from it. Exile that card until CARDNAME leaves the battlefield.`
 *
 * The cards of a hand are a `top` as those of a library are (`how` is `hand`),
 * so everything {@see TopText} reads about cards is read about these too. Only
 * the words in which it is said differ.
 *
 * - `private`: only the player who looks sees them.
 * - `also`: `graveyard` when the cards there can be chosen as well.
 * - the act `narrows`: the player whose hand it is reveals only so many cards
 *   of their choice, or at random, and the others are none of the rest.
 *
 * {@see TopCards} carries it out.
 *
 * @since 0.8.0
 */
trait HandText
{
    /** How such an effect starts. */
    private const string HAND_STARTS = "(?:you may look at that player's hand|look at (?:target opponent's|target player's|that player's|an opponent's|its controller's|their) hand"
        ."|(?:(?:target opponent|target player|that player|each player|each opponent|defending player|its controller|they|you) )?reveals? (?:their|your) hand"
        ."|(?:target opponent|target player|that player|defending player|its controller|they) reveals? (?:an?|\\w+|a number of|that many) cards? (?:at random )?from their hand|reveal a card at random from your hand)\\b";

    /**
     * Whose hand is seen, by whom, and what is said about it then.
     *
     * @param string $text
     *
     * @return array{0: array, 1: array}|null The effect, and what {@see topCards()} goes on with; `acts` are what is done first.
     */
    private static function handSeen(string $text): ?array
    {
        // `Target player reveals their hand and the top card of their library.`
        if (preg_match('/^(\w+ \w+ reveals their hand) and the top card of their library(\..+)$/is', $text, $m)) {
            $seen = self::handSeen($m[1].$m[2]);

            return $seen === null ? null : [['also' => 'library'] + $seen[0], $seen[1]];
        }
        $top = ['type' => 'top', 'how' => 'hand', 'count' => 1];
        $all = '(?<then>(?:[.,] | and ).+)$';
        if (preg_match("/^(?<may>you may )?look at (?<whose>target opponent's|target player's|that player's|an opponent's|its controller's|their) hand{$all}/is", $text, $m)) {
            $top['private'] = true;
            $said = ['who' => '', 'whose' => strtolower($m['whose']) === 'their' ? "that player's" : $m['whose']];
        } elseif (preg_match("/^(?:(?<who>target opponent|target player|that player|each player|each opponent|defending player|its controller|they|you) )?reveals? (?<whose>their|your) hand{$all}/is", $text, $m)) {
            $who = strtolower($m['who']);
            if (($m['whose'] === 'your') !== ($who === '' || $who === 'you')) {
                return null;
            }
            $said = ['who' => '', 'whose' => match ($who) {
                '', 'you' => 'your',
                'they' => "that player's",
                'defending player' => "an opponent's",
                default => "{$who}'s",
            }];
        } elseif (preg_match('/^(?:(?<who>target opponent|target player|that player|defending player|its controller|they) )?reveals? (?:(?<n>an?|\w+|that many) cards?|a number of cards) (?<random>at random )?from (?<hand>their|your) hand(?<random2> at random)?(?: equal to (?<equal>[^.]+?)|, where X is (?<x>[^.]+?))?(?<then>(?:\. | and (?=you ))(?:.+))$/is', $text, $m)) {
            if (($m['hand'] === 'your') !== ($m['who'] === '')) {
                return null;
            }
            $n = $m['n'] === '' ? 'X' : (in_array($m['n'], ['a', 'an'], true) ? 1 : ($m['n'] === 'that many' ? ['xIs' => 'that_many'] : self::amount($m['n'])));
            if (($amount = $m['equal'].$m['x']) !== '') {
                $x = $n === 'X' && ($x = self::quantity($amount)) !== null ? self::pointed([['type' => 'top', 'xIs' => $x]]) : null;
                $n = $x === null ? null : ['xIs' => $x[0]['xIs']];
            }
            if ($n === null || $n === 0) {
                return null;
            }
            $top['count'] = $n;
            $first = ['to' => 'stay', 'slots' => [['filter' => 'any', 'count' => is_array($n) ? 'X' : $n]], 'by' => 'owner', 'narrows' => true, 'reveal' => true] + ($m['random'].$m['random2'] === '' ? [] : ['random' => true]);
            $who = strtolower($m['who']);
            $said = ['who' => '', 'whose' => ['they' => "that player's", 'defending player' => "an opponent's", '' => 'your'][$who] ?? "{$who}'s"];
        } else {
            return null;
        }
        // `You choose a nonland card from it or a card from their graveyard. Exile that card.`, `…, then choose an artifact card from their graveyard. Exile the chosen cards.`
        if (preg_match('/^\. You choose an? (?<held>[^.]*?)cards? from it(?<or> or |, then choose )an? (?<buried>[^.]*?)cards? from their graveyard\. Exile (?:that card|the chosen cards)(?<then>.*)$/s', $m['then'], $both)) {
            [$held, $buried] = array_map(fn (string $words) => $words === '' ? 'any' : self::searchedKind("{$words}card"), [$both['held'], $both['buried']]);
            if ($held === null || $buried === null) {
                return null;
            }
            $slot = fn (array $in): array => ['filter' => 'any', 'count' => 1, 'in' => $in];
            $first = ['to' => 'exile', 'slots' => $both['or'] === ' or ' ? [$slot([GameObject::HAND => $held, GameObject::GRAVEYARD => $buried])]
                : [$slot([GameObject::HAND => $held]), $slot([GameObject::GRAVEYARD => $buried])]];
            $m['then'] = $both['then'];
            $top['also'] = 'graveyard';
        }
        $then = self::handInWords($m['then'], $top);

        return [$top, ['may' => $m['may'] ?? '', 'then' => $then, 'acts' => isset($first) ? [$first] : []] + $said];
    }

    /**
     * What is said around such a sentence, so that it can be read by itself.
     *
     * @param string $text
     *
     * @return string
     */
    private static function handsInWords(string $text): string
    {
        return ! preg_match('/\bhands?\b/', $text) ? $text : (string) preg_replace([
            // The player who was dealt damage by a creature of yours.
            '/(\bdeals combat damage to a player, [^\n]*?When you do, )that player (?=reveals their hand\b)/',
            '/\b(Choose target opponent\. If )they (?=lost life this turn, )/i',
            // `Reveal your hand and discard a card of target opponent's choice. Then that player reveals their hand and discards a card of your choice.`
            '/\b(Reveal your hand) and discard a card of target opponent\'s choice\./',
            '/\b(reveals their hand) and discards a card of your choice\./',
            // Lay Bare, after a spell was countered.
            '/\bLook at its controller\'s hand\.$/m',
            // How much is asked as it is paid; see ChosenX.
            '/\bpay any amount of life\. (Target opponent reveals )that many (?=cards from their hand\b)/',
            // `If you do or if you control another Dinosaur, you gain 3 life.`
            '/\b[Yy](ou may reveal an? [A-Z]\w+ card from your hand\. If you do) or if (you control [^,.]+), ([^.\n]+)\./',
        ], [
            '$1defending player ',
            '$1an opponent ',
            '$1. Target opponent chooses a card from it. Discard that card.',
            '$1. You choose a card from it. That player discards that card.',
            'Its controller reveals their hand.',
            'you may pay X life. If you do, $1X ',
            '$3 if $2. Otherwise, y$1, $3.',
        ], $text);
    }

    /**
     * What is said about the cards of a hand, in the words that {@see topActs()} reads.
     *
     * @param string $then
     * @param array  $top  Gets `also`.
     *
     * @return string
     */
    private static function handInWords(string $then, array &$top): string
    {
        $from = '(?:from (?:it|them|their hand|that hand)|of (?:them|those cards)|(?:they )?revealed this way)';
        $then = (string) preg_replace('/ from that player\'s (?:graveyard or hand|hand or graveyard)\b/', ' from it', $then, -1, $both);
        if ($both > 0) {
            $top['also'] = 'graveyard';
        }
        $card = self::TOP_CARD;

        return (string) preg_replace([
            // `, and they discard that card`, `. They discard that card.`
            '/\b(?:they|that player) (discard|exile|put|reveal)s? /i',
            // `You choose from it a nonland card with mana value 3 or less and …`
            '/\b(?:You )?choose from it (an? [^.]+)/',
            '/\bFor each opponent, (exile an? [^.]+?card)s? they revealed this way\b/',
            // `and discards all Trap cards`, `, then discards each nonland card revealed this way`
            "/\\bdiscards? (?:all|each) (?!of )([^.]+? cards?)(?: {$from})?((?: with [^.]+?)?)(?=\\.|\$)/i",
            // `You choose a card from it with mana value 4 or greater and exile that card.`
            "/\\b(?:you (?!may ))?(you may )?(chooses?|exile|cast) ((?:an?|one|two|three|up to \\w+) (?:[^.]+? )?(?:cards?|spell)) {$from}/i",
            '/\b(?:you (?!may ))?(you may )?choose (one|two|three) of (?:them|those cards)\b/i',
            // `If you do, that player reveals the chosen card, puts it on the bottom of their library, then draws a card.`
            '/\breveals? the chosen card, puts? it /i',
            // `Then return the exiled card …` is another matter; `until` belongs to where it goes.
            "/\\bexiles? ({$card}) (until CARDNAME leaves the battlefield)/i",
            '/\b(exile an? [^.]+? )from among them (until CARDNAME leaves the battlefield)/i',
            // `If you do, …`: whatever is done with no card is nothing.
            "/\\. If you do, (?=(?:discards?|exiles?|puts?|reveals?) {$card})/i",
            // `You gain life equal to that creature card's toughness, then that player discards that card.`
            '/\bthat creature card\'s\b/',
            "/, then (?=(?:discard|exile|put) {$card})/i",
            // `… discards that card, then draws a card`
            '/, then draws (an?|\w+) (cards?)\b/',
            '/\. (Then )?you may put /',
        ], [
            '$1 ',
            'choose $1 from among them',
            '$1 from it',
            'put all $1 from among them$2 as discarded',
            '$1$2 $3 from among them',
            '$1choose $2 of them',
            'reveal it and put it ',
            'put $1 into exile $2',
            '$1from among them into exile $2',
            '. ',
            "that card's",
            '. ',
            '. If you do, that player draws $1 $2',
            '. $1You may put ',
        ], $then);
    }

    /**
     * `You may reveal CARDNAME from your opening hand. If you do, at the
     * beginning of the first upkeep, …`: triggers as that upkeep begins, when
     * the hand is still the one the game began with, and is offered then.
     *
     * @param string $line
     *
     * @return array|null
     */
    private static function openingHand(string $line): ?array
    {
        // Gemstone Caverns: the first upkeep is the one of the player who starts.
        if (preg_match('/^(If CARDNAME is in your opening hand and you\'re not the starting player, you may begin the game with CARDNAME on the battlefield with an? (\w+) counter on it\.) If you do, (exile a card from your hand\.)$/', $line, $m)) {
            return ['text' => $line, 'event' => 'opening', 'if' => 'NOT your_turn', 'effects' => [['type' => 'optional_cost', 'text' => 'You may begin the game with CARDNAME on the battlefield with a '.$m[2].' counter on it', 'mana' => '', 'items' => [],
                'then' => [['type' => 'return_self', 'self' => true, 'counters' => [$m[2] => 1]], ...self::effects(ucfirst($m[3])) ?? []]]]];
        }
        if (! preg_match('/^You may reveal CARDNAME from your opening hand\. If you do, (?<does>.+)\.$/s', $line, $m)) {
            return null;
        }
        $does = (string) preg_replace('/^(.+) (at the beginning of your first upkeep)$/', '$2, $1', $m['does']);
        if (! preg_match('/^(?<when>at the beginning of the first upkeep|at the beginning of your first upkeep|at the beginning of your first main phase of the game|when each opponent casts their first spell of the game), (?<then>.+)$/s', $does, $m)) {
            return null;
        }
        $said = ucfirst($m['then']).'.';
        if (str_starts_with($m['when'], 'when ')) {
            $ability = self::waitingAbility('Until end of turn, whenever an opponent casts a spell, '.str_replace('unless that player pays', 'unless its controller pays', $m['then']));
            $then = $ability === null || count($ability) !== 1 ? null : [['lasts' => 'always', 'once' => true] + $ability[0]];
        } elseif (($then = self::effects($said)) !== null && $m['when'] !== 'at the beginning of the first upkeep') {
            $later = ['type' => 'later', 'when' => str_contains($m['when'], 'main phase') ? 'your first main phase' : 'your upkeep', 'text' => $said, 'effects' => $then];
            // The first upkeep is the one of the player who begins.
            $then = $later['when'] === 'your upkeep' ? [...array_map(fn (array $effect) => $effect + ['ifCondition' => 'your_turn'], $then), $later + ['ifCondition' => 'ELSE your_turn']] : [$later];
        }

        return $then === null || array_column($then, 'target') !== [] ? null
            : ['text' => $line, 'event' => 'opening', 'effects' => [['type' => 'optional_cost', 'text' => rtrim($line, '.'), 'mana' => '', 'items' => [], 'then' => $then]]];
    }
}
