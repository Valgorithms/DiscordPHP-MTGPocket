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
 * Reads where a card goes from a graveyard, the same way for every wording that moves one.
 *
 * `Return target creature card from your graveyard to the battlefield tapped`
 * says which card, whose graveyard, where to, and how it arrives. Each part is
 * read on its own, so a new part works with all others.
 *
 * @since 0.8.0
 */
trait GraveyardText
{
    /** Whose graveyard, as a selector about its cards. */
    private const array WHOSE_GRAVEYARD = ['your' => 'graveyard&owned', 'a' => 'graveyard', 'an opponent\'s' => 'graveyard&not:owned', 'defending player\'s' => 'graveyard&not:owned'];

    /**
     * `Return target land card from your graveyard to the battlefield tapped`, `Put target card from a graveyard on the bottom of its owner's library`.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function fromGraveyard(string $sentence): ?array
    {
        if (! preg_match("/^(return|put|exile) (another )?target ([\\w', -]*?)cards? (?:from|in) (your|an?|an opponent's|defending player's) graveyard\\b(.*)$/i", $sentence, $m)
            || ($target = self::graveyardCard(trim($m[3]), strtolower($m[4]), $m[2] !== '')) === null) {
            return null;
        }
        [$verb, $where] = [strtolower($m[1]), $m[5]];
        if ($verb === 'exile') {
            return $where === '' ? ['type' => 'exile', 'target' => $target] : null;
        }
        $owned = strtolower($m[4]) === 'your';
        if (preg_match("/^ to (?:(your)|its owner's) hand$|^ into your hand$/", $where, $to)) {
            return $owned || str_contains($to[0], 'owner') ? ['type' => 'bounce', 'target' => $target] : null;
        }
        if (preg_match("/^ on (top|the bottom) of (your|its owner's) library$/", $where, $to)) {
            return $owned || $to[2] !== 'your' ? ['type' => 'tuck', 'target' => $target, 'bottom' => $to[1] !== 'top'] : null;
        }
        // Only a permanent card can enter the battlefield (rule 110.4); see also Game's `reanimate` effect.
        if (! preg_match("/^ (?:to|onto) the battlefield\\b(.*)$/", $where, $to) || preg_match('/^(?:instant|sorcery|instant or sorcery|nonland|)$/i', trim($m[3]))) {
            return null;
        }
        $how = self::howItEnters($to[1]);

        return $how === null || ! $owned && ! isset($how['under']) ? null
            : ['type' => 'reanimate', 'target' => $target] + (($how['under'] ?? '') === 'owner' ? ['owner' => true] : []) + array_diff_key($how, ['under' => 0]);
    }

    /**
     * Which card in a graveyard, as a kind of target.
     *
     * @param string $words Such as `creature`, `instant or sorcery` or `Elf`; empty for any card.
     * @param string $whose
     * @param bool   $other
     *
     * @return string|null
     */
    private static function graveyardCard(string $words, string $whose, bool $other): ?string
    {
        $graveyard = self::WHOSE_GRAVEYARD[$whose === 'an' ? 'a' : $whose].($other ? '&other' : '');
        // Older kinds, which saved games and tests know.
        $known = self::TARGETS[($other ? 'another ' : '').'target '.strtolower($words).($words === '' ? '' : ' ')."card from {$whose} graveyard"] ?? null;
        if ($known !== null) {
            return $known;
        }
        if ($words === '') {
            return $graveyard;
        }
        $type = preg_match('/^[A-Z][a-z]+$/', $words) ? self::subtypeOf($words) : null;
        if ($type !== null) {
            return "{$graveyard}&".Selector::ofCard(self::typeSelector($type));
        }
        $read = ObjectText::read("{$words} card");

        return $read === null || $read['rest'] !== '' || preg_match(self::LIVE, $read['selector']) ? null : "{$graveyard}&".Selector::ofCard($read['selector']);
    }

    /**
     * ` tapped and attacking`, ` under your control with a finality counter on it`.
     *
     * @param string $text What follows `the battlefield`.
     *
     * @return array|null Null when there is something it does not know.
     */
    private static function howItEnters(string $text): ?array
    {
        $how = [];
        while ($text !== '') {
            if (preg_match('/^ tapped( and attacking)?/', $text, $m)) {
                $how['tapped'] = true;
                if (isset($m[1])) {
                    $how['attacking'] = true;
                }
            } elseif (preg_match("/^ under (your|its owner's) control/", $text, $m)) {
                $how['under'] = $m[1] === 'your' ? 'you' : 'owner';
            } elseif (preg_match('/^ (?:with|and) (\w+) (?:additional )?([+-]1\/[+-]1|[a-z]+) counters? on (?:it|her|him|them)/', $text, $m)
                || preg_match('/^ (?:with|and) (\w+) (?:additional )?([+-]1\/[+-]1|[a-z]+) counters?(?= and an? [a-z]+ counter on it)/', $text, $m)) {
                if (! is_int($n = self::amount($m[1])) || isset($how['counters'][$m[2]])) {
                    return null;
                }
                $how['counters'][$m[2]] = $n;
            } else {
                return null;
            }
            $text = substr($text, strlen($m[0]));
        }

        return $how;
    }
}
