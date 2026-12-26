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
 * Reads where a card goes from a graveyard or a hand, the same way for every wording that moves one.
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
     * A text with what comes back at once from exile, or as something else, in the words that are read.
     *
     * @param string $text
     *
     * @return string
     */
    private static function cameBackInWords(string $text): string
    {
        if (! preg_match('/\breturns? [^.]+ to the battlefield\b/i', $text)) {
            return $text;
        }

        return (string) preg_replace([
            // `Exile up to two target creatures you control, then return them to the battlefield under their owner's control.`
            '/\b(exile (?:up to|any number of|all|two|three) [^."\n]*?)(?:, then|\. Then) return (?:them|those cards) to the battlefield under (?:its|their) owners?\'s? control\b/i',
            // `Exile target artifact or creature, then return it … with a +1/+1 counter on it.`
            '/\b(exile (?:another )?target [^."\n]*?), then return (?:it|that card) to the battlefield under its owner\'s control (with an? \S+ counter on) it\b/i',
            // `return it to the battlefield under its owner's control. It's an enchantment.`: and nothing else.
            '/(\breturn (?:it|CARDNAME|target [^."\n]*?cards?[^."\n]*?) (?:[^."\n]*? )?to the battlefield\b[^."\n]*\. It\'s an? (?:artifact|enchantment|land))(?: and not a creature)?\./i',
            '/(\breturn (?:it|CARDNAME) to the battlefield\b[^."\n]*?) and it (loses all abilities\.)/i',
        ], [
            '$1. Return all cards exiled this way to the battlefield under their owners\' control',
            '$1. Return all cards exiled this way to the battlefield under their owners\' control $2 them',
            '$1 and loses all other card types.',
            '$1. It $2',
        ], $text);
    }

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

        return self::movedFromGraveyard(strtolower($m[1]), ['target' => $target], $m[5], strtolower($m[4]) === 'your', trim($m[3]));
    }

    /**
     * `Return all artifact and enchantment cards from your graveyard to the battlefield`, `Put all creature cards from all graveyards onto the battlefield under your control`.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function allFromGraveyard(string $sentence): ?array
    {
        // `each player returns all cards named CARDNAME from their graveyard to the battlefield`
        $sentence = (string) preg_replace('/^each player returns all (.+ from )their graveyard to the battlefield$/i', 'return all $1all graveyards to the battlefield under their owners\' control', $sentence);
        if (! preg_match("/^(return|put|exile) (?:all|each) ([\\w', -]*?)cards?(?<named> (?:named|with the same name as) .+?| (?:buried|binned|that you discarded) this turn)? (?:from|in) (your graveyard|all graveyards|graveyards|each opponent's graveyard|your opponents' graveyards)\\b(.*)$/i", $sentence, $m)) {
            return null;
        }
        $whose = match (strtolower($m[4])) {
            'your graveyard' => 'your',
            'all graveyards', 'graveyards' => 'a',
            default => "an opponent's",
        };
        $words = trim($m[2]);
        $card = $words === '' ? '' : self::cardKind($words);

        // `all cards with the same name as that spell`
        $named = ($m['named'] ?? '') === '' ? null : ObjectText::read("card{$m['named']}", true);
        if ($card === null || ($m['named'] ?? '') !== '' && ($named === null || $named['rest'] !== '')) {
            return null;
        }

        return self::movedFromGraveyard(strtolower($m[1]), ['all' => self::WHOSE_GRAVEYARD[$whose].($card === '' ? '' : '&'.Selector::ofCard($card)).($named === null ? '' : "&{$named['selector']}")], $m[5], $whose === 'your', $words);
    }

    /**
     * Where what was found in a graveyard goes, and how it arrives.
     *
     * @param string $verb
     * @param array  $what  `target` or `all`.
     * @param string $where The text after the graveyard.
     * @param bool   $owned Whether it is its controller's graveyard.
     * @param string $words What kind of card it is.
     *
     * @return array|null
     */
    private static function movedFromGraveyard(string $verb, array $what, string $where, bool $owned, string $words): ?array
    {
        if ($verb === 'exile') {
            return $where === '' ? ['type' => 'exile'] + $what : null;
        }
        if (preg_match("/^ to (?:(your)|its owner's|their owners') hands?$|^ into your hand$/", $where, $to)) {
            return $owned || str_contains($to[0], 'owner') ? ['type' => 'bounce'] + $what : null;
        }
        if (preg_match("/^ on (top|the bottom|your choice of the top or bottom) of (your|its owner's) library$/", $where, $to)) {
            return isset($what['target']) && ($owned || $to[2] !== 'your') ? ['type' => 'tuck'] + $what + (str_contains($to[1], 'choice') ? ['either' => true, 'by' => 'you'] : ['bottom' => $to[1] !== 'top']) : null;
        }
        // Only a permanent card can enter the battlefield (rule 110.4); see also Game's `reanimate` effect.
        if (! preg_match("/^ (?:to|onto) the battlefield\\b(.*)$/", $where, $to) || preg_match('/^(?:instant|sorcery|instant or sorcery|nonland|)$/i', $words)) {
            return null;
        }
        $how = self::howItEnters($to[1]);

        return $how === null || ! $owned && ! isset($how['under']) ? null
            : ['type' => 'reanimate'] + $what + (($how['under'] ?? '') === 'owner' ? ['owner' => true] : []) + array_diff_key($how, ['under' => 0]);
    }

    /**
     * `You may put a creature card from your hand onto the battlefield tapped`, `Put any number of creature cards from your hand onto the battlefield`.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function fromHand(string $sentence): ?array
    {
        if (! preg_match('/^(?:then )?(you may )?put (an?|up to \w+|any number of|two(?=.* face down)|three(?=.* face down))(?: (.+?))? cards? from your hand( (?:or|and\/or) graveyard)? onto the battlefield\b(.*)$/i', $sentence, $m)
            || ($card = $m[3] === '' ? 'any' : self::cardKind($m[3])) === null) {
            return null;
        }
        $attached = str_ends_with($m[5], ' attached to CARDNAME');
        $how = self::howItEnters($attached ? substr($m[5], 0, -21) : $m[5]);
        $count = match (true) {
            str_starts_with($m[2], 'any') => 'any',
            str_starts_with($m[2], 'up to ') => self::amount(substr($m[2], 6)),
            default => self::amount($m[2]),
        };

        return $how === null || isset($how['under']) || $count === null || $count === 'X' ? null
            : ['type' => 'from_hand', 'filter' => $card, 'may' => $m[1] !== '' || ! in_array($m[2], ['a', 'an', 'two', 'three'], true)] + ($m[4] === '' ? [] : ['grave' => true]) + ($count === 1 ? [] : ['count' => $count]) + $how + ($attached ? ['attached' => true] : []);
    }

    /**
     * What kind of card it is, as a filter about what is printed on it.
     *
     * @param string $words Such as `creature`, `Angel, Demon, or Dragon creature` or `Elf`.
     * @param string $with  What is said after `card`, such as ` with mana value 3 or less`.
     *
     * @return string|null
     */
    private static function cardKind(string $words, string $with = ''): ?string
    {
        if ($with === '' && preg_match('/^[A-Z][a-z]+$/', $words) && ($type = self::subtypeOf($words)) !== null) {
            return self::typeSelector($type);
        }
        $read = ObjectText::read("{$words} card{$with}");

        return $read === null || $read['rest'] !== '' || preg_match(self::MOVING, $read['selector']) ? null : $read['selector'];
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
        $text = (string) preg_replace("/^( tapped and attacking) (?:that opponent|that player|defending player)\\b/", '$1', $text);
        while ($text !== '') {
            if (preg_match('/^ tapped( and attacking)?/', $text, $m)) {
                $how['tapped'] = true;
                if (isset($m[1])) {
                    $how['attacking'] = true;
                }
            } elseif (preg_match('/^ face down(?: (manifest|cloak)ed)?/', $text, $m)) {
                $how['down'] = $m[1] ?? 'face down';
            } elseif (! isset($how['puton']) && preg_match('/^ attached to (an? [^.,]+?)(?= under | with | tapped|$)/', $text, $m) && ($host = self::whichPermanents(substr($m[1], (int) strpos($m[1], ' ') + 1))) !== null) {
                // `… to the battlefield attached to a creature you control`: its controller chooses which as it enters.
                $how['puton'] = $host;
            } elseif (preg_match("/^ under (your|its owner's|their owner(?:s'|'s)) control/", $text, $m)) {
                $how['under'] = $m[1] === 'your' ? 'you' : 'owner';
            } elseif (preg_match('/^ (?:with|and) (\w+) (?:additional )?([+-]\d\/[+-]\d|[a-z]+) counters? on (?:it|her|him|them)/', $text, $m)
                || preg_match('/^ (?:with|and) (\w+) (?:additional )?([+-]\d\/[+-]\d|[a-z]+) counters?(?= and an? [a-z]+ counter on it)/', $text, $m)) {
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

    /**
     * `Exile up to three other target creatures from the battlefield and/or
     * creature cards from graveyards.`: read as said of those on the
     * battlefield, with targets of either kind.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function fromEitherPlace(string $sentence): ?array
    {
        if (! preg_match('/^(?<before>.*\bup to \w+ (?<other>other )?target creature)(?<many>s)? (?:from|on) the battlefield (?:and\/or|or) creature cards? (?:from|in) (?:a graveyard|graveyards)(?<after>[^.]*)$/i', $sentence, $m)) {
            return null;
        }
        $effects = self::sentenceEffects($m['before'].$m['many'].$m['after']);
        if ($effects === null || array_filter($effects, fn (array $effect) => ! in_array($effect['target'] ?? null, ['?creature', '?creature_other'], true)) !== []) {
            return null;
        }
        $kind = '?oneof{creature'.($m['other'] !== '' ? '&other' : '').' // graveyard&card:creature}';

        return array_map(fn (array $effect) => ['target' => $kind] + $effect, $effects);
    }

    /**
     * `… to target planeswalker that player controls or battle you control`:
     * read as said of each of the two, for a target of either kind.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function ofEitherSide(string $sentence): ?array
    {
        // Cut Short: `target planeswalker that was activated this turn or tapped creature`
        if (! preg_match('/^(?<before>.*\btarget )(?<one>[^.,{]+? that (?:was|were) [a-z ]+? this turn) or (?<two>[^.,{]+)(?<after>)$/i', $sentence, $m)
            && ! preg_match('/^(?<before>.*\btarget )(?<one>[^.,{]+? (?:an opponent controls|you control)|[^.,{]+? that player controls) or (?<two>[^.,{]+? (?:an opponent controls|you control))(?<after>[^.]*)$/i', $sentence, $m)) {
            return null;
        }
        $kinds = array_map(fn (string $kind) => self::whichPermanents(str_replace(' that player controls', ' an opponent controls', $kind)), [$m['one'], $m['two']]);
        $effects = self::sentenceEffects("{$m['before']}creature{$m['after']}");

        return in_array(null, $kinds, true) || $effects === null || array_column($effects, 'target') !== ['creature'] || ! isset($effects[0]['target']) ? null
            : [['target' => 'oneof{'.implode(' // ', $kinds).'}'] + $effects[0], ...array_slice($effects, 1)];
    }
}
