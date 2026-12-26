<?php

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

declare(strict_types=1);

namespace MTGPocket\Game;

/**
 * Reads what suspends a card, and what targets a card in exile (rules 702.62
 * and 115.1): `Exile it with three time counters on it. It gains suspend.`,
 * `Remove two time counters from target permanent or suspended card`, `Return
 * target exiled card with flashback you own to your hand`.
 *
 * What is suspended is the effect `suspend`: whatever exiles it, with
 * `amount` time counters. A target in exile is any selector with the term
 * `inexile` or `suspended`, and `oneof{KIND // KIND}` is a target of either
 * kind. {@see Suspending} does it.
 *
 * @since 0.20.0
 */
trait SuspendText
{
    /** How a sentence says that what is exiled is suspended, once {@see saidSuspended()} has put it in these words. */
    private const string WITH_TIME = '/^(?<does>.*?\bexile (?<what>.+?)) with (?<n>\w+) (?<gains>(?:suspending )?)time counters?(?: on (?:it|that card))?$/i';

    /**
     * Every way to say that a card is suspended in the same words.
     *
     * @param string $line
     *
     * @return string
     */
    private static function saidSuspended(string $line): string
    {
        // Riftsweeper: `choose target face-up exiled card. Its owner shuffles it into their library.`
        $line = (string) preg_replace('/\bchoose (target [^.]*\bexiled card[^.]*)\. Its owner shuffles it into their library\b/i', "put $1 into its owner's library", $line);
        if (! str_contains($line, 'time counter')) {
            return $line;
        }

        return (string) preg_replace([
            '/ time counters? on (it|that card|the exiled card|each of them)\b([^.]*?)(?:\.| and) (?:If (?:it|that card|the exiled card) doesn\'t have suspend, )?(?:it|that card) gains suspend\b/i',
            '/\b(exile (?:(?!, | and ).)+) and put (\w+ (?:suspending )?time counters? on it)\b/i',
            // `copy it, then exile the spell you cast with …`: nothing about what came before.
            '/\b(exile [^.]*? with \w+ suspending time counters?) on (?:it|that card)\b/i',
            // `If the spell is countered this way, exile it with three time counters on it instead of putting it into its owner's graveyard`
            '/\bIf the spell is countered this way(?=, exile it with )/',
        ], [' suspending time counters on $1$2', '$1 with $2', '$1', 'If that spell is countered this way'], $line);
    }

    /**
     * `Exile target creature with two suspending time counters on it`,
     * `Put four suspending time counters on the exiled card`.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function suspends(string $sentence): ?array
    {
        if (preg_match('/^Put (\w+) suspending time counters on (?:the exiled card|that card|it)$/i', $sentence, $m)) {
            return is_int($n = self::amount($m[1])) ? [['type' => 'suspend', 'amount' => $n, 'of' => 'one {any}']] : null;
        }
        if (! preg_match(self::WITH_TIME, $sentence, $m) || ! is_int($n = self::amount($m['n']))) {
            return null;
        }
        // A spell exiles itself only when it has suspend: it comes back.
        if ($m['does'] === 'Exile CARDNAME' && $m['gains'] === '') {
            return [['type' => 'suspend', 'amount' => $n, 'itself' => true]];
        }
        if ($m['gains'] === '') {
            return null;
        }
        if (preg_match('/^Exile (?:that spell|the spell you cast)$/i', $m['does'])) {
            return [['type' => 'suspend', 'amount' => $n, 'thatStack' => true]];
        }
        $effects = $m['does'] === 'exile it' || $m['does'] === 'Exile it' ? [['type' => 'exile', 'self' => true]] : self::sentenceEffects(ucfirst($m['does']));
        $last = array_key_last($effects ?? []);
        if ($last === null || $effects[$last]['type'] !== 'exile' || isset($effects[$last]['until']) || isset($effects[$last]['all'])) {
            return null;
        }
        $effects[$last] = ['type' => 'suspend', 'amount' => $n] + $effects[$last];

        return $effects;
    }

    /**
     * A sentence about `target permanent or suspended card`, or about `each
     * permanent and each suspended card`, as the one about the permanent.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function orSuspended(string $sentence): ?array
    {
        if (preg_match('/^(.*\beach permanent\b.*?) and each suspended card$/', $sentence, $m)) {
            $effects = self::sentenceEffects($m[1]);

            return $effects === null || count($effects) !== 1 || ! isset($effects[0]['all']) ? null : [$effects[0], ['all' => 'suspended'] + $effects[0]];
        }
        if (! preg_match('/^(?<before>.*\btarget [^.]+?) or suspended card(?<own> you own)?(?<after>(?: to its owner\'s hand)?)$/', $sentence, $m)) {
            return null;
        }
        $effects = self::sentenceEffects($m['before'].$m['after']);
        // `target permanent with a time counter on it`: longer than what can be read in place.
        if ($effects === null && preg_match('/^(.*\btarget )(.+)$/', $m['before'], $long) && ($read = ObjectText::read($long[2])) !== null && $read['rest'] === '') {
            $effects = self::sentenceEffects("{$long[1]}permanent{$m['after']}");
            $effects = array_column($effects ?? [], 'target') === ['permanent'] ? [['target' => $read['selector']] + $effects[0], ...array_slice($effects, 1)] : null;
        }
        if ($effects === null || count(array_column($effects, 'target')) !== 1 || str_starts_with($effects[0]['target'] ?? '?', '?')) {
            return null;
        }
        $effects[0]['target'] = "oneof{{$effects[0]['target']} // suspended".($m['own'] === '' ? '' : '&owned').'}';

        return $effects;
    }

    /**
     * What is done to a target in exile: `Put target exiled card with warp on
     * the bottom of its owner's library`, `Return target instant or sorcery
     * card from your graveyard or exiled card with flashback you own to your hand`.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function targetInExile(string $sentence): ?array
    {
        if (! preg_match('/^(?:return|put) (?<another>another )?target (?<which>(?:(?!\bto\b|\bonto\b|\binto\b|\bon the\b).)+?) (?<where>(?:to|onto|into|on) .+)$/i', $sentence, $m) || ! preg_match('/\bexiled?\b/', $m['which'])) {
            return null;
        }
        $kinds = [];
        $which = preg_match('/^(.+ card) from your graveyard or (.*\bexiled card\b.*)$/', $m['which'], $two) ? [$two[1], $two[2]] : [$m['which']];
        if (count($which) === 2) {
            $kinds[] = self::graveyardCard((string) preg_replace('/ ?card$/', '', $which[0]), 'your', false);
        }
        $kinds[] = self::inExile((string) end($which));
        $to = in_array(null, $kinds, true) ? null : self::placeFromExile($m['where']);

        return $to === null ? null : ['type' => 'from_exile', 'of' => 'aimed', 'target' => count($kinds) === 2 ? "oneof{{$kinds[0]} // {$kinds[1]}}" : $kinds[0]] + $to;
    }

    /**
     * Which card in exile, as a kind of target.
     *
     * @param string $words `face-up exiled card`, `card with flashback you own from exile`, `creature card exiled with CARDNAME`.
     *
     * @return string|null
     */
    private static function inExile(string $words): ?string
    {
        // `card you don't own in exile that has an Adventure`
        $words = (string) preg_replace('/^(.*\bcard)( you (?:don\'t )?own|) in exile\b/', '$1$2 from exile', $words);
        $words = (string) preg_replace('/ that has an Adventure$/', '', $words, 1, $adventure);
        $words = (string) preg_replace('/ you don\'t own\b/', '', $words, 1, $theirs);
        $words = (string) preg_replace('/^face-up /', '', $words, 1, $open);
        $words = (string) preg_replace('/ exiled with (?:CARDNAME|it)$/', '', $words, 1, $linked);
        $words = (string) preg_replace('/ from exile$|\bexiled (?=card\b)/', '', $words, 1, $said);
        if ($linked + $said === 0) {
            return null;
        }
        $words = (string) preg_replace('/ you own\b/', '', $words, 1, $own);
        if (preg_match('/^(.+) with an? (\w+) counter on it$/', $words, $marked)) {
            $words = $marked[1];
        }
        $terms = ['inexile', ...($marked === [] ? [] : ["counter:{$marked[2]}"]), ...($linked > 0 ? ['linked'] : []), ...($open > 0 ? ['faceup'] : []), ...($own > 0 ? ['owned'] : []), ...($theirs > 0 ? ['not:owned'] : []), ...($adventure > 0 ? ['card:adventure'] : [])];
        if (preg_match('/^(.*?)card with (flashback|warp|foretell|suspend|cycling|adventure)$/', $words, $m)) {
            $terms[] = "card:says:{$m[2]}";
            $words = $m[1].'card';
        }
        if ($words === 'card') {
            return implode('&', $terms);
        }
        // `creature card with mana value X`: X was paid.
        $read = ObjectText::read((string) preg_replace('/ card\b/', '', $words, 1));

        return $read === null || $read['rest'] !== '' || preg_match(self::MOVING, $read['selector']) || preg_match(self::LIVE, $read['selector']) || preg_match('/&(?:you|opp)$/', $read['selector']) ? null
            : implode('&', [...$terms, Selector::ofCard($read['selector'])]);
    }
}
