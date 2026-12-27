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
 * Reads what a spell or ability says about what it did itself: `the life
 * lost this way`, `When you discard a nonland card this way, …`, `For each
 * creature destroyed this way, its controller …`.
 *
 * What was done is written down as it happens ({@see Game::happens()}), and
 * asked for as a count: `did DEED {kind}` for the objects something was done
 * to ({@see Quantities::done()}), `way WHAT WHOSE` for how much there was of
 * damage or life ({@see Quantities::muchDone()}).
 *
 * @since 0.8.0
 */
trait ThisWayText
{
    /**
     * How much of something there was: `the excess damage dealt to that creature this way`.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function amountDone(string $text): ?string
    {
        return match (true) {
            $text === 'the amount of {E} paid this way' => 'way energy you',
            (bool) preg_match('/^the (?:total )?(?:amount of )?life lost this way$/', $text) => 'way lost_life any',
            (bool) preg_match('/^the (?:total )?(?:amount of )?damage dealt(?: to [^,]+)? this way$/', $text) => 'way dealt any',
            (bool) preg_match('/^the (?:total )?(?:amount of )?excess damage(?: dealt(?: to [^,]+)? this way)?$/', $text), (bool) preg_match('/^that (?:amount of )?excess damage$/', $text) => 'way excess any',
            default => null,
        };
    }

    /**
     * How many it was done to: `creatures destroyed this way`, `creatures you
     * controlled that were destroyed this way`, `oil counters removed this way`.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function countOfDone(string $text): ?string
    {
        if (! str_ends_with($text, ' this way')) {
            return null;
        }
        // While scrying or surveilling: what was left on top.
        if (preg_match('/^cards? you put on top of your library this way$/', $text)) {
            return 'way topped you';
        }
        if ($text === '{E} paid this way') {
            return 'way energy you';
        }
        // `each one they gained control of this way`
        $text = (string) preg_replace('/^(?:(permanents?|creatures?|artifacts?|lands?)|ones?) (?:you|they|that player) gained control of(?= this way$)/', '$1 taken', $text);
        $text = (string) preg_replace('/^ taken /', 'permanents taken ', $text);
        if (preg_match('/^(?:(\S+) )?counters? removed(?: from [^,]+)? this way$/', $text, $m)) {
            return 'way uncounted'.(($m[1] ?? '') === '' ? '' : ":{$m[1]}").' any';
        }
        // `for each spell and ability countered this way`
        if (preg_match('/^(?:spells?|abilit(?:y|ies)|spells? and abilit(?:y|ies)) countered this way$/', $text)) {
            return 'way countered_all any';
        }
        $text = (string) preg_replace("/\\breturned\\K to (?:your hand|(?:its|their) owners?'s? hands?)(?= this way$)/", '', $text);
        $text = (string) preg_replace('/\bput into your hand(?= this way$)/', 'returned', $text);
        // `creature cards put into your graveyard this way`: from anywhere, but no tokens.
        $text = (string) preg_replace('/(?:^| )cards? \Kput into (?:your|their|a|that player\'s) graveyards?(?= this way$)/', 'binned', $text);
        $text = str_replace(' that phased out this way', ' phased out this way', $text);
        if (preg_match('/^(.+?) (you|your opponents|that player) controlled (?:that were )?((?:destroyed|sacrificed|returned) this way)$/', $text, $m) && ($did = self::countOfDone("{$m[1]} {$m[3]}")) !== null) {
            return preg_replace('/^did \w+/', '$0:'.($m[2] === 'you' ? 'you' : 'opp'), $did);
        }
        $deeds = implode('|', array_keys(self::DEEDS_DONE));
        // `cards you discarded this way`, `card you milled this way`: count only that player's cards.
        if (preg_match("/^(?:(.+?) )?cards? (you|your opponents|that player|an opponent) ({$deeds}) this way$/", $text, $m)) {
            $more = $m[1] === '' ? 'any' : self::whatFits(str_replace('and/or', 'or', $m[1]), false);
            if ($more !== null) {
                return 'did '.self::DEEDS_DONE[$m[3]].':'.($m[2] === 'you' ? 'you' : 'opp')." {{$more}}";
            }
        }
        // `cards with the chosen name revealed this way`
        if (preg_match("/^cards? with the chosen name ({$deeds}) this way$/", $text, $m)) {
            return 'did '.self::DEEDS_DONE[$m[1]].' {'.Selector::counted('called_is', 'names chosen').'}';
        }
        // `cards of the chosen color milled this way`
        if (preg_match("/^cards? of the chosen (color|type|card type) ({$deeds}) this way$/", $text, $m)) {
            return 'did '.self::DEEDS_DONE[$m[2]].($m[1] === 'color' ? ' {hued_is_chosen}' : ' {kind_is_chosen}');
        }
        // `cards with mana value 4 or greater discarded this way`
        if (preg_match("/^(.*\\bcards? with .+) ({$deeds}) this way$/", $text, $m)) {
            $read = ObjectText::read($m[1], true);

            return $read === null || $read['rest'] !== '' || preg_match(self::LIVE, $read['selector']) ? null : 'did '.self::DEEDS_DONE[$m[2]]." {{$read['selector']}}";
        }
        if (! preg_match("/^(?:(.+?) )?(?:cards?|(creature|artifact|enchantment|land|planeswalker)s?|permanents?) ({$deeds}) this way$/", $text, $m)) {
            // `Spirits sacrificed this way`
            return preg_match("/^([A-Z]\\w+) ({$deeds}) this way$/", $text, $m) && ($what = self::whatFits($m[1], false)) !== null ? 'did '.self::DEEDS_DONE[$m[2]]." {{$what}}" : null;
        }
        $what = $m[2] === '' ? 'any' : $m[2];
        $more = $m[1] === '' ? 'any' : self::whatFits(str_replace('and/or', 'or', $m[1]), false);

        return $more === null ? null : 'did '.self::DEEDS_DONE[$m[3]].' {'.implode('&', array_unique(array_diff([$what, $more], ['any'])) ?: ['any']).'}';
    }

    /**
     * The same as something that happened or did not: `excess damage was dealt this way`.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function wasDoneAtAll(string $text): ?string
    {
        return match (true) {
            (bool) preg_match('/^(?:excess damage (?:is|was) dealt(?: to [^,]+)?|(?:it|CARDNAME) deals excess damage) this way$/', $text) => 'counts 1 way excess any',
            (bool) preg_match('/^a player (?:is|was) dealt damage this way$/', $text) => 'counts 1 way hurt_player any',
            (bool) preg_match('/^(you were|an opponent was) dealt damage this way$/', $text, $m) => 'counts 1 way hurt_player '.($m[1] === 'you were' ? 'you' : 'opp'),
            $text === 'you lost life this way' => 'counts 1 way lost_life you',
            (bool) preg_match('/^(?:you paid (\w+) or more \{E\}|(\w+) or more \{E\} was paid) this way$/', $text, $m) && is_int($n = self::amount($m[2] ?? $m[1])) => "counts {$n} way energy you",
            // `Each player may put a land card from their hand onto the battlefield. If a player put a card onto the battlefield this way, …`
            $text === 'a player put a card onto the battlefield this way' => 'counts 1 did entered {any}',
            default => null,
        };
    }

    /**
     * Whether two of them go together: `two nonland cards that share a color
     * were milled this way`, `two or more of those cards have the same name`,
     * as `pair hues did milled {not:land}`.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function pairDone(string $text): ?string
    {
        if (preg_match('/^two or more of (?:those|the exiled) cards have the same name$/', $text)) {
            return 'pair names exile now {any}';
        }
        if (! preg_match('/^two (?<what>(?:\w+ )?)cards that share an? (?<shared>'.AlikeText::WHAT.') (?:are|were) (?<deed>milled|discarded|revealed) this way$/', $text, $m)) {
            return null;
        }
        $kind = trim($m['what']) === '' ? 'any' : self::searchedKind(trim($m['what']).' card');

        return $kind === null ? null : 'pair '.AlikeText::SHARED[$m['shared']].' did '.self::DEEDS_DONE[$m['deed']]." {{$kind}}";
    }

    /**
     * One wording for what several say.
     *
     * @param string[] $sentences
     *
     * @return string[]
     */
    private static function sayingThisWay(array $sentences): array
    {
        foreach ($sentences as $i => $sentence) {
            if (! str_contains($sentence, ' this way')) {
                continue;
            }
            $before = $sentences[$i - 1] ?? '';
            $sentence = (string) preg_replace([
                // `Mill three cards. You may put a land card from among the cards milled this way into your hand.`
                '/ from among the cards milled this way\b|(?<=\bcard) milled this way(?= into your hand$)|(?<=\bcards) milled this way(?= into your hand$)/',
                // `A creature dealt damage this way can't block this turn.`
                "/^A (creature|permanent) dealt damage this way (?=can't )/",
                // `If you lost life this way, draw that many cards.`
                '/^(If you lost life this way, draw) that many cards$/',
            ], [' from among them', 'If a $1 is dealt damage this way, that creature ', '$1 cards equal to the amount of life you lost this way'], $sentence);
            // `Draw a card if you control a creature with a counter on it. If you don't draw a card this way, …`
            if (preg_match('/^(?:.*, )?draw a card if /i', $before)) {
                $sentence = (string) preg_replace("/^If you don't draw a card this way, /", 'Otherwise, ', $sentence);
            }
            $sentences[$i] = $sentence;
        }

        return $sentences;
    }

    /**
     * `When you discard a nonland card this way, …`: a triggered ability of
     * its own, as with `When you do, …`, that also asks what it was.
     *
     * @param string $text
     *
     * @return array[]|null
     */
    private static function whenDoneThisWay(string $text): ?array
    {
        if (! preg_match('/^(?<first>.+)\. When (?<what>[^.,]+?) this way, (?<then>.+)$/s', $text, $m)) {
            return null;
        }
        $sure = (bool) preg_match('/^(?:it|CARDNAME) connives$|^you search your library$/', $m['what']);
        $if = $sure ? null : self::exileCondition((string) preg_replace('/^you exile (.+)$/', '$1 was exiled', $m['what']).' this way') ?? self::doneCondition("{$m['what']} this way");
        // Inferno of the Star Mounts: `When its power becomes 20 this way, …`
        $if ??= preg_match('/^its power becomes (\d+)$/', $m['what'], $power) ? "self {pow_ge_{$power[1]}&pow_le_{$power[1]}}" : null;
        if ($if === null && ! $sure) {
            return null;
        }
        $then = $m['then'];
        // `… damage equal to that card's mana value`: the card it was done to.
        if (preg_match('/^you (discard|reveal|mill|return)s? an? [^.,]*\bcard$/', $m['what'], $did)) {
            $done = ['discard' => 'discarded', 'reveal' => 'revealed', 'mill' => 'milled', 'return' => 'returned'][$did[1]];
            $then = (string) preg_replace("/\\b(?:that card's|its) (?=mana value|power|toughness)/", "the {$done} card's ", $then);
        }
        $first = self::effects("{$m['first']}.");
        $then = $first === null ? null : self::effects("afterwards: {$then}");

        return $then === null ? null : [...$first, $then[0] + ($if === null ? [] : ['ifCondition' => $if])];
    }

    /**
     * What a sentence says about what the ones before it did.
     *
     * @param string  $sentence
     * @param array[] $effects  So far; the last one may change.
     *
     * @return bool
     */
    private static function aboutThisWay(string $sentence, array &$effects): bool
    {
        $last = array_key_last($effects);
        if ($last === null || ! str_contains($sentence, ' this way')) {
            return false;
        }
        // `If that spell is countered this way, put it into its owner's hand instead of into that player's graveyard.`
        if ($effects[$last]['type'] === 'counter' && ! isset($effects[$last]['counteredTo'])
            && preg_match("/^If (?:that spell|(?<what>an? .*?spell)) is countered this way, (?:exile it(?: with (?<time>\w+) suspending time counters)?|put it (?:into (?<hand>its owner's hand)|on (?:top of|(?<either>your choice of the top or bottom of)) (?<top>its owner's library))) instead of (?:putting it )?into (?:its owner's|that player's) graveyard$/", $sentence, $m)) {
            $what = ($m['what'] ?? '') === '' ? null : self::whatFits((string) preg_replace('/^an? |\s*spell$/', '', $m['what']), false);
            if (($m['what'] ?? '') !== '' && $what === null) {
                return false;
            }
            $effects[$last]['counteredTo'] = match (true) {
                ($m['hand'] ?? '') !== '' => GameObject::HAND,
                ($m['top'] ?? '') !== '' => GameObject::LIBRARY,
                default => GameObject::EXILE,
            };
            if (($m['either'] ?? '') !== '') {
                $effects[$last]['either'] = true;
            }
            if ($what !== null) {
                $effects[$last]['counteredKind'] = "{{$what}}";
            }
            if (($m['time'] ?? '') !== '') {
                $effects[$last]['suspend'] = (int) self::amount($m['time']);
            }

            return true;
        }
        // `Creatures dealt damage this way can't be regenerated this turn.`
        if (preg_match("/^(?:Creatures dealt damage this way|If a creature is dealt damage this way, that creature) can't be regenerated this turn$/", $sentence) && $effects[$last]['type'] === 'damage') {
            // `… 3 damage to each creature and each player`: all of what was read from it.
            for ($i = $last; $i >= 0 && $effects[$i]['type'] === 'damage'; $i--) {
                $effects[$i]['noRegen'] = true;
            }

            return true;
        }
        // `… deals 2 damage to any target and you gain 2 life. If a player is dealt damage this way, …`: the last target is what was hit.
        $aimed = array_filter($effects, fn (array $effect) => isset($effect['target']));
        $hits = $aimed !== [] && end($aimed)['type'] === 'damage';
        // `If a player is dealt damage this way, they discard a card.`
        if ($hits && preg_match('/^If a player is dealt damage this way, (?:they|that player) ([\w\']+)(.*)$/', $sentence, $m)) {
            $does = "Target player {$m[1]}".(str_ends_with($m[1], 's') || $m[1] === "can't" ? '' : 's')."{$m[2]}.";
            $found = self::effects($does);
            if ($found === null || count($found) !== 1 || ($found[0]['target'] ?? null) !== 'player') {
                return false;
            }
            $effects[] = ['sameTarget' => true, 'ifCondition' => 'counts 1 way hurt_player any'] + array_diff_key($found[0], ['target' => true]);

            return true;
        }
        // `If a Dragon is dealt damage this way, destroy it.`, `A creature dealt damage this way can't block this turn.`
        if ($hits && preg_match('/^If (?<what>an? [^,]+? (?:is|was) dealt damage this way), (?<does>.*\b(?:it|that creature)\b.*)$/', $sentence, $m)
            && ! str_contains($m['does'], 'CARDNAME') && ($when = self::condition($m['what'])) !== null) {
            $found = self::doneToOne(ucfirst($m['does']));
            if ($found === null || array_filter($found, fn (array $effect) => isset($effect['ifCondition'])) !== []) {
                return false;
            }
            array_push($effects, ...array_map(fn (array $effect) => $effect + ['ifCondition' => $when], $found));

            return true;
        }
        // `Creatures dealt damage this way can't block this turn.`
        if (preg_match('/^(?:(?:Each creature|Creatures) dealt damage this way (?<does>.+)|(?<verb>Tap|Destroy|Exile) each creature dealt damage this way)$/', $sentence, $m)) {
            $found = self::doneToOne(isset($m['verb']) ? "{$m['verb']} that creature" : "That creature {$m['does']}");
            if ($found === null) {
                return false;
            }
            $effects[] = ['type' => 'each_done', 'did' => 'did hurt {creature}', 'effects' => $found];

            return true;
        }
        // `Put a +1/+1 counter on each creature tapped this way.`
        if (preg_match('/^(?<does>Put an? \S+ counter on|Untap|Destroy|Exile) each (?<what>\w+ (?:tapped|revealed|exiled|card discarded) this way)$/', $sentence, $m)) {
            $did = self::quantity("the number of {$m['what']}");
            $found = $did === null || ! preg_match('/^(?:did|exile now) /', $did) ? null : (self::doneToOne("{$m['does']} that creature") ?? self::doneToOne("{$m['does']} it", 'Exile target card from a graveyard'));
            if ($found === null) {
                return false;
            }
            $effects[] = ['type' => 'each_done', 'did' => $did, 'effects' => $found];

            return true;
        }
        // `For each card exiled this way, search that player's library for all cards with the same name as that card and exile them.`
        if (preg_match("/^For each card exiled this way, search that player's (?<rest>(?:graveyard, hand, and )?library for (?:all|any number of) cards with the same name as that card and exile them)$/", $sentence, $m)) {
            $found = self::doneToOne("Search its owner's {$m['rest']}", 'Exile target card from a graveyard');
            if ($found === null) {
                return false;
            }
            $effects[] = ['type' => 'each_done', 'did' => 'exile now {any}', 'effects' => $found];

            return true;
        }
        // `For each creature destroyed this way, its controller creates a 4/4 red Dragon creature token with flying.`
        if (preg_match('/^For each (?<what>[^,]+ this way), its (?<who>controller) (?<does>[^.]+)$/', $sentence, $m)) {
            // What was exiled left the battlefield too, and that says who controlled it.
            $did = self::quantity('the number of '.(str_contains($m['what'], ' card') ? $m['what'] : str_replace(' exiled this way', ' destroyed this way', $m['what'])));
            $found = $did === null || ! str_starts_with($did, 'did ') ? null : self::doneToOne("Its {$m['who']} {$m['does']}", 'Destroy target permanent');
            if ($found === null) {
                return false;
            }
            $effects[] = ['type' => 'each_done', 'did' => $did, 'effects' => $found];

            return true;
        }

        return false;
    }

    /**
     * What a sentence says about the one target of another, as effects that
     * are about the one something was done to.
     *
     * @param string $does
     * @param string $first
     *
     * @return array[]|null
     */
    private static function doneToOne(string $does, string $first = 'CARDNAME deals 1 damage to target creature'): ?array
    {
        // What it can't do is read as a keyword, and said in full again; see CombatText.
        $found = self::effects(self::withoutRules("{$first}. {$does}."));
        $found = $found === null ? null : self::withRules(array_slice($found, 1));

        return $found === null || $found === [] || array_filter($found, fn (array $effect) => ! ($effect['sameTarget'] ?? false) || isset($effect['target'])) !== [] ? null : $found;
    }

    /**
     * `Tap any number of untapped creatures you control`, `Sacrifice up to
     * three lands`: chosen one after another as it resolves, not targeted.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function severalOf(string $sentence): ?array
    {
        if (! preg_match("/^(?:you may )?(?<does>tap|untap|sacrifice|exile|return) (?:any number of|up to (?<most>\\w+)) (?!target|other target)(?<what>[^,.\"]+?|(?:[a-z]+s, )+(?:and|or) [a-z]+s)(?<to> to their owners?'s? hands?)?(?<until> until CARDNAME leaves the battlefield)?$/i", $sentence, $m)
            || ($m['until'] ?? '') !== '' && strtolower($m['does']) !== 'exile'
            || ((strtolower($m['does']) === 'return') !== (($m['to'] ?? '') !== ''))
            || ($m['most'] ?? '') !== '' && ! is_int($most = self::amount($m['most']))) {
            return null;
        }
        $what = strtolower($m['does']) === 'sacrifice' && ! str_contains($m['what'], ' you control') ? "{$m['what']} you control" : $m['what'];
        $other = str_starts_with($what, 'other ');
        $found = ObjectText::read($other ? substr($what, 6) : $what);
        $which = match (true) {
            preg_match('/^(?:other )?permanents you control$/', $what) === 1 => 'permanent&you',
            $found !== null && $found['plural'] && $found['noun'] === '' && $found['rest'] === ' you control' => $found['selector'].'&you',
            $found !== null && $found['plural'] && $found['noun'] === '' && $found['rest'] === '' && str_ends_with($what, ' you own and control') => $found['selector'],
            // `Untap up to four lands.`: whoever controls them.
            $found !== null && $found['plural'] && $found['noun'] === '' && $found['rest'] === '' && preg_match('/^(?:un)?tap$/i', $m['does']) === 1 => $found['selector'],
            default => null,
        };
        if ($which === null) {
            return null;
        }
        $type = ['tap' => 'tap', 'untap' => 'untap', 'sacrifice' => 'sacrifice', 'exile' => 'exile', 'return' => 'bounce'][strtolower($m['does'])];

        return [['type' => $type, 'among' => $which.($other ? '&other' : ''), 'several' => $most ?? 'any'] + ($type === 'exile' && ($m['until'] ?? '') !== '' ? ['until' => true] : [])];
    }

    /**
     * What its controller must give up of their own: `Sacrifice a creature.`,
     * `sacrifice another artifact`, `sacrifice two lands`, one after another.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function sacrificesOwn(string $sentence): ?array
    {
        // `Sacrifice X lands.`
        if (preg_match('/^(?:you )?sacrifice X (?<what>(?!target)[^,."]+)$/i', $sentence, $m)) {
            $found = ObjectText::read($m['what']);

            return $found === null || $found['rest'] !== '' || $found['noun'] !== '' || ! $found['plural'] ? null : [['type' => 'edict', 'amount' => 'X', 'kind' => $found['selector'], 'you' => true]];
        }
        if (! preg_match('/^(?:you )?sacrifice (?<many>an?|another|two|three|four) (?<what>(?!target)[^,."]+?)(?<other> other than CARDNAME)?(?: of your choice)?(?: you control)?$/i', $sentence, $m)) {
            return null;
        }
        $n = strtolower($m['many']) === 'another' ? 1 : self::amount($m['many']);
        $found = ObjectText::read($m['what']);
        if (! is_int($n) || $found === null || $found['rest'] !== '' || $found['noun'] !== '' || $found['plural'] !== ($n > 1)) {
            return null;
        }
        $among = "{$found['selector']}&you".(strtolower($m['many']) === 'another' || ($m['other'] ?? '') !== '' ? '&other' : '');

        return [['type' => 'sacrifice', 'among' => $among] + ($n > 1 ? ['several' => $n, 'must' => true] : [])];
    }
}
