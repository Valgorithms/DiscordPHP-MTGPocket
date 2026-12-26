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
 * The library searches of {@see TextParser}: who searches what, for which
 * cards, and where those go.
 *
 * A search is the effect `find`:
 *
 * - `slots`: what may be found, each a `filter` (and `or`, another that will
 *   do) with how many: a number, `#X`, `X` or `any`. A filter `named:CARDNAME`
 *   asks for the source's own name; `same` says whose name it must have.
 * - `least` when fewer than that many is no answer; `different` when no two
 *   may share a name; `total` for the most mana value of them together.
 * - `from`: the zones besides the library that are searched too.
 * - `who`: `target` or `that` for another player searching their own library,
 *   `opponent` or `player` for each of them; `whose` for a player whose
 *   library the controller searches.
 * - `to`: `hand`, `top`, `battlefield`, `graveyard`, `exile`, `split` (one
 *   enters tapped, the other goes to hand) or `either` (hand or graveyard);
 *   `when` holds another place for the cards that fit its filter.
 *
 * {@see Searches} carries it out.
 *
 * @since 0.8.0
 */
trait SearchText
{
    /** What was found, as the text calls it. */
    private const string FOUND = '(?:it|them|that card|those cards|that \w+ card|those \w+ cards|the card)';

    /** What a sentence starts with that still belongs to the search before it. */
    private const string STILL_SEARCHING = '/^(?:Then (?:that player )?shuffles?$|That player shuffles$|Shuffle\b|Reveal (?:it|that card|those cards)\b|Put (?:it|them|that|those|one of them)\b.*(?:hand|graveyard|battlefield|library|top)\b|Otherwise, put (?:it|that card) |Then each player who searched their library this way shuffles$|Exile (?:it|that card|those cards)\b|If (?:you|they) search (?:your|their) library this way, )/';

    /**
     * A text that calls what a search finds `the card`, so that "it" can't be anything else.
     *
     * @param string $text
     *
     * @return string
     */
    private static function foundCards(string $text): string
    {
        if (! str_contains($text, 'search') && ! str_contains($text, 'the top') && ! str_contains($text, 'look at your graveyard')) {
            return $text;
        }
        [$before, $search] = preg_split('/(?=\bsearch(?:es)? )/', $text, 2) + [1 => ''];

        $text = $before.preg_replace('/\b(reveals?|puts?|exiles?|attach) (?:it|them|that card|those cards)\b/i', '$1 the card', $search);
        // The top cards of a library, too; see TopText.
        [$before, $top] = preg_split('/(?=\b(?:look(?:s)? at|reveals?|exiles?) (?:the top|cards from the top|that many cards from the top|your graveyard)\b)/i', $text, 2) + [1 => ''];

        return $before.preg_replace(['/\b(reveals?|puts?|exiles?|play|cast) (?:it|them|that card|those cards)\b/i', '/\bif it\'s\b/i', '/\bif (?:it|that card) shares\b/i', '/\b(one of) them( into your hand\. Then put any number of [\w ]+ cards from among) them\b/'], ['$1 the card', 'If the card is', 'If that card shares', '$1 the cards$2 the cards'], $top);
    }

    /**
     * What an older kind of search asks for, as a `find`.
     *
     * @param array $effect
     *
     * @return array
     */
    private static function asFind(array $effect): array
    {
        return $effect['type'] !== 'tutor' ? $effect : ['type' => 'find', 'slots' => [['filter' => $effect['filter'], 'count' => $effect['count'] ?? 1]]] + ($effect['to'] === 'tapped' ? ['to' => 'battlefield', 'tapped' => true] : ['to' => $effect['to']])
            + (($effect['reveal'] ?? false) ? ['reveal' => true] : []) + ($effect['filter'] === 'any' ? ['least' => true] : []);
    }

    private static function isSearch(array $effect): bool
    {
        return in_array($effect['type'], ['find', 'tutor', 'search', 'split_land_search'], true);
    }

    /**
     * `If there are four or more card types among cards in your graveyard, instead search your library for any card, …`: another search in its place.
     *
     * @param string  $sentence
     * @param array[] $effects
     *
     * @return bool
     */
    private static function insteadSearch(string $sentence, array &$effects): bool
    {
        $last = array_key_last($effects);
        if (! self::isSearch($effects[$last]) || isset($effects[$last]['insteadIf']) || ! preg_match('/^If (.+?), (?|instead (search .+)|(search .+) instead)$/', $sentence, $m)
            || ($if = self::condition($m[1])) === null || ($instead = self::sentenceEffects(ucfirst($m[2]))) === null || count($instead) !== 1) {
            return false;
        }
        $effects[$last] += ['insteadIf' => $if, 'instead' => $instead[0]];

        return true;
    }

    /**
     * `Then if you control four or more lands, untap that land.`: what follows about the card found.
     *
     * @param string  $sentence
     * @param array[] $effects
     *
     * @return bool
     */
    private static function aboutFound(string $sentence, array &$effects): bool
    {
        $last = array_key_last($effects);
        $find = self::asFind($effects[$last]);
        // `If it has mana value less than …, scry 2.`: asked of the one that was found.
        if ($find['type'] === 'find' && in_array($find['to'], ['battlefield', 'hand'], true) && array_column($find['slots'], 'count') === [1]
            && preg_match('/^If (?<if>(?:it|that (?:card|permanent)) [^,]+), (?<does>[^."]+)$/', rtrim($sentence, '.'), $m) && ($what = self::aboutIt($m['if'])) !== null
            && ($does = self::sentenceEffects(ucfirst($m['does']))) !== null && array_filter($does, fn (array $effect) => array_intersect_key($effect, ['target' => 1, 'ifCondition' => 1, 'sameTarget' => 1]) !== []) === []) {
            $effects[$last] = ['then' => [...$find['then'] ?? [], ...array_map(fn (array $effect) => $effect + ['ifCondition' => "aimed {$what}"], $does)]] + $find;

            return true;
        }
        if ($find['type'] !== 'find' || $find['to'] !== 'battlefield') {
            return false;
        }
        // `… put it onto the battlefield, then shuffle. It gains haste.`: the one that was found.
        if (array_column($find['slots'], 'count') === [1] && ($said = self::saidOfOne(ucfirst($sentence), true)) !== null && ($does = self::doneToOne($said)) !== null) {
            $effects[$last] = ['then' => [...$find['then'] ?? [], ...$does]] + $find;

            return true;
        }
        if (isset($find['then']) || ! preg_match('/^(?:Then )?(?:if (.+?), )?untap that land$/i', $sentence, $m)
            || isset($m[1]) && ($if = self::condition($m[1])) === null) {
            return false;
        }
        $effects[$last] = $find + ['then' => [['type' => 'untap', 'sameTarget' => true] + (isset($if) ? ['ifCondition' => $if] : [])]];

        return true;
    }

    /**
     * A search told in several sentences as the one it is.
     *
     * @param string[] $sentences
     *
     * @return string[]
     */
    private static function searchesTogether(array $sentences): array
    {
        for ($i = 0; $i < count($sentences) - 1; $i++) {
            if (! preg_match('/^(.*?)\b((?:(?:you|its controller|its owner|each (?:player|opponent)|target (?:player|opponent)|that player) (?:may )?)?search(?:es)? .+)$/i', $sentences[$i], $m) || str_contains($sentences[$i], '"')) {
                continue;
            }
            $most = $i;
            while (isset($sentences[$most + 1]) && preg_match(self::STILL_SEARCHING, $sentences[$most + 1])) {
                $most++;
            }
            for (; $most > $i; $most--) {
                $whole = $m[2].'. '.implode('. ', array_slice($sentences, $i + 1, $most - $i));
                if (self::searching($whole) !== null) {
                    array_splice($sentences, $i, $most - $i + 1, [$m[1].$whole]);

                    break;
                }
            }
        }

        return $sentences;
    }

    /**
     * A search on its own, or after something else: `Draw a card, then you may search your library for …`.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function searchEffects(string $sentence): ?array
    {
        if (($found = self::searching($sentence)) !== null) {
            return [$found];
        }
        // `…, shuffle, then discard a card at random.`
        if (preg_match('/^(.*search.+?,(?: then)? shuffles?), then (.+)$/i', $sentence, $m) && ($found = self::searching($m[1])) !== null && ($after = self::sentenceEffects(ucfirst($m[2]))) !== null) {
            return [$found, ...$after];
        }
        // `Target player gains 2 life, then searches their library for …`
        $sentence = (string) preg_replace('/, then (?=searches their library )/', ', then that player ', $sentence);
        if (! preg_match('/^(.+?)(?:,? then|,? and) ((?:you may |target player |that player )?search(?:es)? .+)$/i', $sentence, $m) || ($found = self::searching($m[2])) === null) {
            return null;
        }
        $before = self::sentenceEffects($m[1]);

        // Who searches "their library" is who did what came before.
        return $before === null || ($found['sameTarget'] ?? false) && array_column($before, 'target') === [] ? null : [...$before, $found];
    }

    /**
     * `Search your library for up to two Forest cards, put them onto the battlefield tapped, then shuffle`.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function searching(string $sentence): ?array
    {
        if (! preg_match('/^(?<who>you may |(?:target player|target opponent|that player|its controller|its owner|that \w+\'s controller|each player|each opponent) (?:may )?|)search(?:es)? (?<where>.+?) for (?<what>.+?)(?<then>(?:, | and (?=reveal|put|exile)|\. )(?:(?:and |then )?(?:reveals?|puts?|exiles?|shuffles?|that player shuffles|sets?) ?|If ).*)$/i', $sentence, $m)
            || ($zones = self::searchedZones($m['where'], $who = strtolower(trim((string) preg_replace('/\bmay $/i', '', $m['who']))))) === null
            || ($what = self::searchedFor(str_contains($m['where'], 'outside the game') ? (string) preg_replace('/ you own\b/', '', $m['what']) : $m['what'])) === null || ($then = self::afterSearch($m['then'])) === null) {
            return null;
        }
        $several = count($what['slots']) > 1 || $what['slots'][0]['count'] !== 1;
        // The second place of a split is for all but one card, and a card finds only one place to be attached.
        if ($then['to'] === 'split' && ($what['slots'][0]['count'] < 2 || count($what['slots']) > 1) || $then['to'] === 'either' && $several) {
            return null;
        }
        // Only a permanent card can enter the battlefield (rule 110.4).
        if (in_array('battlefield', [$then['to'], $then['when']['to'] ?? null], true) && array_filter($what['slots'], fn (array $slot) => preg_match('/^(?:any|instant|sorcery|instant\|sorcery)$/', $slot['filter'])) !== []) {
            return null;
        }
        if (isset($then['target']) && isset($zones['target'])) {
            return null;
        }
        // `You may search your library for a card`: finding none is choosing not to.
        if (str_contains(strtolower($m['who']), 'may')) {
            unset($what['least']);
        }

        // `… with the same name as that card`: the one named before.
        $that = in_array('target', array_column($what['slots'], 'same'), true) ? ['sameTarget' => true] : [];

        return $that !== [] && isset($then['target']) ? null : ['type' => 'find'] + $zones + $what + $then + $that;
    }

    /**
     * Whose library is searched by whom, and what else.
     *
     * @param string $where Such as `your library and/or graveyard`.
     * @param string $who   Who searches, or an empty string.
     *
     * @return array|null
     */
    private static function searchedZones(string $where, string $who): ?array
    {
        // `outside the game`, `your library, graveyard, and/or outside the game`; see OutsideText.
        if (str_contains($where, 'outside the game')) {
            $zones = preg_split('/,? and\/or |, /', str_replace(['outside the game', 'your '], ['outside', ''], strtolower($where)));

            return $who !== '' && $who !== 'you' || array_diff($zones, ['library', 'graveyard', 'hand', 'outside', 'exile']) !== [] ? null
                : ['from' => array_values(array_diff($zones, ['library']))] + (in_array('library', $zones, true) ? [] : ['library' => false]);
        }
        if (! preg_match("/^(your|their|target player's|target opponent's|that player's|an opponent's) (.+)$/i", $where, $m)) {
            return null;
        }
        $zones = preg_split('/,? and\/or |,? and |, /', strtolower($m[2]));
        if (! in_array('library', $zones, true) || array_diff($zones, ['library', 'graveyard', 'hand']) !== []) {
            return null;
        }
        $from = array_values(array_diff($zones, ['library']));
        $found = $from === [] ? [] : ['from' => $from];
        $whose = strtolower($m[1]);
        if ($whose === 'your') {
            return $who === '' || $who === 'you' ? $found : null;
        }
        if ($whose !== 'their') {
            // The cards of another player: all of them, or nothing would say which zone they are in.
            return $who !== '' && $who !== 'you' || $from !== [] ? null : match ($whose) {
                // With two players there is only one.
                "an opponent's" => ['whose' => 'opponent'],
                "that player's" => ['whose' => 'target', 'sameTarget' => true],
                default => ['whose' => 'target', 'target' => self::TARGETS[substr($whose, 0, -2)]],
            };
        }

        return match (true) {
            $who === 'target player', $who === 'target opponent' => $found + ['who' => 'target', 'target' => self::TARGETS[$who]],
            $who === 'each player', $who === 'each opponent' => $found + ['who' => substr($who, 5)],
            $who === '' || $who === 'you' => null,
            default => $found + ['who' => 'target', 'sameTarget' => true],
        };
    }

    /**
     * What is searched for: `up to X basic land cards, where X is …`, `an Aura card and/or an Equipment card`.
     *
     * @param string $what
     *
     * @return array|null `slots` and what is asked of them together.
     */
    private static function searchedFor(string $what): ?array
    {
        $found = [];
        if (preg_match('/^(.+?),? where X is (.+)$/', $what, $m)) {
            if (($count = self::quantity($m[2])) === null || ! preg_match('/^up to X /', $m[1]) || str_contains($count, 'its:')) {
                return null;
            }
            [$what, $found] = [$m[1], ['xIs' => $count]];
        }
        $what = (string) preg_replace('/,? (?:with different names|that (?:each )?have different names)(?= that each |$)/', '', $what, -1, $different);
        $what = (string) preg_replace('/ that each have (?=mana value )/', ' with ', $what);
        if ($different > 0) {
            $found['different'] = true;
        } elseif (preg_match('/^(.+?) with different (mana value|power)s$/', $what, $m)) {
            [$what, $found['different']] = [$m[1], $m[2]];
        }
        if (preg_match('/^(.+) with total (mana value) (\d+) or less$/', $what, $m)) {
            [$what, $found['total']] = [$m[1], (int) $m[3]];
        }
        // `an Island card, a Swamp card, and a Mountain card`: one of each.
        $parts = preg_split('/,? and(?:\/or)? (?=an? )|, (?=an? )/', $what);
        if (count($parts) > 1) {
            foreach ($parts as $part) {
                if (! preg_match('/^an? (.+)$/', $part, $m) || ($card = self::searchedCard($m[1])) === null) {
                    return null;
                }
                $found['slots'][] = $card + ['count' => 1];
            }

            return $found;
        }
        if (! preg_match('/^(any number of|any|an?|up to \w+|exactly \w+|\w+) ((?:.+ )?cards?\b.*)$/', $what, $m) || ($card = self::searchedCard($m[2])) === null) {
            return null;
        }
        $count = match (true) {
            $m[1] === 'any number of' => 'any',
            in_array($m[1], ['a', 'an', 'any'], true) => 1,
            default => self::amount((string) preg_replace('/^(?:up to|exactly) /', '', $m[1])),
        };
        if ($count === null || $count === 0) {
            return null;
        }
        if (str_starts_with($m[1], 'exactly ')) {
            // So many, or none at all.
            $found['exactly'] = $count;
        }
        // The rules let a player fail to find anything but `a card` (rule 701.19b).
        if (! str_starts_with($m[1], 'up to') && $count !== 'any' && $card === ['filter' => 'any']) {
            $found['least'] = true;
        }

        return $found + ['slots' => [$card + ['count' => $count === 'X' && isset($found['xIs']) ? '#X' : $count]]];
    }

    /**
     * One kind of card: `basic land card or Gate card`, `card named CARDNAME`, `instant card or a card with flash`.
     *
     * @param string $words
     *
     * @return array{filter: string, or?: string, same?: string}|null
     */
    private static function searchedCard(string $words): ?array
    {
        if (preg_match("/^cards? named ([A-Z].+)$/", $words, $m)) {
            // `a card named Heart-Piercer Bow or Vial of Dragonfire`, or `… or an Equipment card`.
            if (preg_match('/^(.+) or (an? .+ card)$/', $m[1], $or)) {
                return ($other = self::searchedCard((string) preg_replace('/^an? /', '', $or[2]))) === null || isset($other['or']) ? null : ['filter' => "named:{$or[1]}", 'or' => $other['filter']];
            }

            return ['filter' => implode('|', array_map(fn (string $name) => "named:{$name}", explode(' or ', $m[1])))];
        }
        if (preg_match('/^((?:.+ )?cards?) with the same name as (.+)$/', $words, $m) && ($card = self::searchedCard($m[1])) !== null) {
            $same = match ($m[2]) {
                'that card', 'that creature', 'that permanent', 'the exiled card' => 'target',
                'a card in your graveyard' => 'graveyard',
                'another creature you control' => 'creature',
                'the revealed card' => 'revealed',
                default => null,
            };

            return $same === null ? null : $card + ['same' => $same];
        }
        // `a snow permanent card, a legendary card, or a Saga card`
        $words = (string) preg_replace('/(?<=\bcard), (?:or )?(?=an? [^,]*\bcard\b)/', ' or ', $words);
        $kinds = preg_split('/(?<=\bcard|\bcards) (?:and\/or|or) (?:an? )?| or an? (?=.*\bcard)/', $words);
        // `artifact, creature, and/or enchantment cards`: `and/or` as it is used of cards that need be only one of them.
        $filters = array_map(fn (string $kind) => self::searchedKind((string) preg_replace('/,? and\/or /', count($kinds) > 1 ? ' and/or ' : ' or ', $kind)), $kinds);
        if (in_array(null, $filters, true) || count($filters) > 1 && ! str_contains($words, 'card')) {
            return null;
        }
        if (count($filters) === 1) {
            return ['filter' => $filters[0]];
        }
        $filters = array_map(fn (string $filter) => $filter === 'basic&land' ? 'basic_land' : $filter, $filters);
        if (preg_grep('/&/', $filters) === []) {
            return ['filter' => implode('|', $filters)];
        }

        return count($filters) === 2 ? ['filter' => $filters[0], 'or' => $filters[1]] : null;
    }

    /**
     * What is printed on a card, as a filter for {@see Game::matchesFilter()}.
     *
     * @param string $words Such as `creature card with flying` or `Dragon cards not named CARDNAME`.
     *
     * @return string|null
     */
    private static function searchedKind(string $words): ?string
    {
        $terms = [];
        while (preg_match('/^((?:.+ )?cards?) (?:with (a basic land type|flash|no abilities|a mana ability|enchant creature|flashback or disturb)|not named ([A-Z].*))$/', $words, $m)) {
            $terms[] = isset($m[3]) ? "not:named:{$m[3]}" : [
                'a basic land type' => 'basic_type', 'flash' => 'kw:flash', 'no abilities' => 'vanilla', 'a mana ability' => 'makes_mana',
                'enchant creature' => 'enchants_creature', 'flashback or disturb' => 'cast_again',
            ][$m[2]];
            $words = $m[1];
        }
        if (preg_match('/^(.+ cards?) with mana value (\d+) or (\d+)$/', $words, $m) && (int) $m[3] === (int) $m[2] + 1) {
            [$words, $terms[]] = [$m[1], "mv_ge_{$m[2]}&mv_le_{$m[3]}"];
        }
        // `creature card with deathtouch, hexproof, reach, or trample`
        if (preg_match('/^(.+ cards?) with ([a-z ]+(?:, [a-z ]+)+,? or [a-z ]+)$/', $words, $m)) {
            [$words, $terms[]] = [$m[1], 'kw:'.implode('|kw:', preg_split('/,? or |, /', $m[2]))];
        }
        if (preg_match('/^((?:.+ )?cards?) that ha(?:s|ve) an Adventure$/', $words, $m)) {
            [$words, $terms[]] = [$m[1], 'adventure'];
        }
        $words = (string) preg_replace('/\bnonlegendary /', '', $words, -1, $common);
        if ($common > 0) {
            $terms[] = 'not:legendary';
        }
        // `one of the cards you put into your graveyard this way`, of a trigger that was told which.
        if (preg_match('/^cards? of that crowd$/', $words)) {
            [$words, $terms[]] = ['card', 'one_is_#crowd'];
        }
        if (! preg_match('/^cards?$/', $words)) {
            $filter = preg_match('/^([A-Z][a-z]+) cards?$/', $words, $m) && ($type = self::subtypeOf($m[1])) !== null ? self::typeSelector($type) : null;
            if ($filter === null) {
                // `card with an odd mana value`, `legendary and/or enchantment cards`
                $any = preg_match('/^cards? with /', $words) === 1;
                $read = ObjectText::read($any ? "creature {$words}" : $words, preg_match('/ the chosen | spent to cast CARDNAME$| than (?:or equal to )?CARDNAME\'s (?:power|toughness)$/', $words) === 1);
                if ($any && $read !== null) {
                    $read['selector'] = (string) preg_replace('/^creature&/', '', $read['selector']);
                } elseif ($read === null && preg_match('/^([a-z]+) (?:and\/or|or) ([a-z]+) (cards?)$/', $words, $m)) {
                    $either = array_map(self::searchedKind(...), ["{$m[1]} {$m[3]}", "{$m[2]} {$m[3]}"]);
                    $read = in_array(null, $either, true) || preg_grep('/&/', $either) !== [] ? null : ['selector' => implode('|', $either), 'rest' => '', 'noun' => 'card'];
                }
                $filter = $read === null || $read['rest'] !== '' || $read['noun'] !== 'card' || preg_match(self::MOVING, $read['selector']) || str_contains($read['selector'], 'did:') || preg_match('/&(?:you|opp)$/', $read['selector']) ? null : $read['selector'];
            }
            if ($filter === null) {
                return null;
            }
            array_unshift($terms, $filter);
        }

        return $terms === [] ? 'any' : implode('&', $terms);
    }

    /**
     * What is done with what was found.
     *
     * @param string $then Such as `, reveal it, put it into your hand, then shuffle`.
     *
     * @return array|null
     */
    private static function afterSearch(string $then): ?array
    {
        $found = [];
        $card = self::FOUND;
        $goes = function (string $to) use (&$found): bool {
            if (isset($found['to'])) {
                return false;
            }
            $found['to'] = $to;

            return true;
        };
        while ($then !== '') {
            if (! preg_match('/^(?:,? and |, |\. )(?:and )?(?:then )?(.+)$/i', $then, $m)) {
                return null;
            }
            $then = $m[1];
            $read = match (true) {
                (bool) preg_match("/^reveals? {$card}/i", $then, $m) => $found['reveal'] = true,
                // `then shuffle and put that card on top`, `then shuffle`.
                (bool) preg_match("/^(?:that player )?shuffles? and puts? {$card} on top(?: of (?:your|their) library)?(?: in any order)?/i", $then, $m) => $goes('top'),
                (bool) preg_match('/^(?:that player |each player (?:who searched their library this way )?)?shuffles?(?=$|[,.])/i', $then, $m), (bool) preg_match('/^If (?:you|they) search (?:your|their) library this way, (?:they )?shuffle/', $then, $m) => true,
                (bool) preg_match("/^puts? {$card} into (?:your|their) hand or graveyard/i", $then, $m) => $goes('either'),
                (bool) preg_match("/^puts? {$card} onto the battlefield or into (?:your|their) hand/i", $then, $m) => $goes('either') && ($found['enters'] = true),
                (bool) preg_match("/^shuffles? {$card} into (?:your|their) library/i", $then, $m) => $goes('shuffled'),
                // From outside the game: the library stays as it was.
                (bool) preg_match("/^puts? {$card} on top of (?:your|their) library$/i", $then, $m) => $goes('top'),
                (bool) preg_match("/^puts? {$card} into (?:your|their|its owner's) (hand|graveyard)/i", $then, $m) => $goes($m[1]),
                (bool) preg_match('/^puts? (one|two) (?:of them )?onto the battlefield tapped and the (?:others?|rest) into (?:your|their) hand/i', $then, $m) => $goes('split') && (strtolower($m[1]) === 'one' || ($found['entering'] = 2)),
                // For what is said about them next; see topInWords().
                $then === 'set them aside, then shuffle' && ($m = [$then]) !== [] => $goes('aside'),
                (bool) preg_match("/^exiles? {$card}( face down)?/i", $then, $m) => $goes('exile') && (($m[1] ?? '') === '' || ($found['down'] = true)),
                (bool) preg_match('/^attach it to a creature you control/i', $then, $m) && ($found['to'] ?? null) === 'battlefield' => $found['attach'] = 'creature&you',
                (bool) preg_match("/^puts? {$card} onto the battlefield( tapped)? if (?:it's an? (.+?) card|its (mana value is \\d+ or less))\\. Otherwise, put {$card} into your hand/i", $then, $m) => self::searchedPlace($m, $found),
                (bool) preg_match("/^puts? {$card} onto the battlefield\\b([^,.]*)/i", $then, $m) => $goes('battlefield') && self::searchedEntry($m[1], $found),
                default => false,
            };
            if ($read === false) {
                return null;
            }
            $then = substr($then, strlen($m[0]));
        }

        return isset($found['to']) ? $found : null;
    }

    /** `… onto the battlefield tapped if it's a land card. Otherwise, put it into your hand`. */
    private static function searchedPlace(array $said, array &$found): bool
    {
        $filter = ($said[3] ?? '') !== '' ? 'mv_le_'.(int) preg_replace('/\D/', '', $said[3]) : self::cardKind($said[2]);
        if ($filter === null || isset($found['to'])) {
            return false;
        }
        $found += ['to' => 'hand', 'when' => ['filter' => $filter, 'to' => 'battlefield'] + ($said[1] === '' ? [] : ['tapped' => true])];

        return true;
    }

    /**
     * `For each of those permanents, you may search your library for a card
     * with the same name as that permanent and put it onto the battlefield
     * tapped`: one after the other, so that no card is found twice.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function findingNamesakes(string $sentence): ?array
    {
        if (! preg_match("/^For each (?:of those \\w+|(?<what>[^,]+?) target opponent controls), (?:you may )?search (?<whose>your|that player's) library for a card with the same name as that permanent and put (?:it|the card) onto the battlefield(?<how> tapped)?\$/", $sentence, $m)) {
            return null;
        }
        $kind = ($m['what'] ?? '') === '' ? null : ObjectText::read($m['what']);
        if (($m['what'] ?? '') !== '' && ($kind === null || $kind['rest'] !== '')) {
            return null;
        }
        $find = ['type' => 'find', 'sameTarget' => true] + ($m['whose'] === 'your' ? [] : ['whose' => 'target']) + ['slots' => [['filter' => 'any', 'same' => 'target', 'count' => 1]], 'to' => 'battlefield'] + (isset($m['how']) ? ['tapped' => true] : []);

        return [['type' => 'each_done', 'did' => $kind === null ? 'did chosen {any}' : "all {$kind['selector']}&opp", 'effects' => [$find]] + ($kind === null ? [] : ['target' => 'opponent'])];
    }

    /** How what was found enters: ` tapped`, ` attached to CARDNAME`, ` with a stun counter on it`. */
    private static function searchedEntry(string $how, array &$found): bool
    {
        if (preg_match('/^(.*) attached to (CARDNAME|it|that (?:creature|player)|enchanted player|target (?:creature(?: you control)?|player|opponent))$/', $how, $m)) {
            $how = $m[1];
            $found += match (true) {
                $m[2] === 'CARDNAME', $m[2] === 'it' => ['attached' => true],
                $m[2] === 'that creature' => ['attached' => true, 'sameTarget' => true],
                // A Curse is put on a player.
                $m[2] === 'enchanted player', $m[2] === 'that player' => ['attached' => true, 'wearer' => true],
                default => ['attached' => true, 'target' => self::TARGETS[$m[2]]],
            };
        }
        if (preg_match("/^(.*) under target (player|opponent)'s control$/", $how, $m)) {
            $how = $m[1];
            $found += ['gives' => true, 'target' => self::TARGETS["target {$m[2]}"]];
        }
        $how = self::howItEnters($how);
        if ($how === null || ($how['under'] ?? 'you') !== 'you') {
            return false;
        }
        $found += array_diff_key($how, ['under' => true]);

        return true;
    }
}
