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
 * What {@see TextParser} reads about playing cards from exile or a graveyard:
 * who may play which of them, for how long, for free, with mana of any type,
 * and what happens to them if nobody does.
 *
 * `You may play that card this turn.`, `Until the end of your next turn, you
 * may play one of those cards.`, `You may cast any number of spells from among
 * them without paying their mana costs.`, `You may cast target instant card
 * from your graveyard. If that spell would be put into your graveyard, exile
 * it instead.`
 *
 * A rule is what {@see Permissions} gives the cards:
 * - `lasts`: one of {@see self::PLAY_WHILE}, or `now` while the spell or
 *   ability is all there is to do (rule 608.2g).
 * - `cast` when lands are left out, `free`, `any` for mana of any type, `more`
 *   for what it costs besides, `filter` for which of them, and `most` for how
 *   many of them.
 * - `owner` when each card's owner may play it, not who controls the effect; `opp` for that player's opponent.
 * - `as`: the one face it can be cast as, its Adventure.
 * - `after`: `exile` when the spell goes there and not to a graveyard.
 * - `else`: where a card goes that was not played, with `now` only.
 *
 * A permanent can say so for as long as it is there, and a card about itself:
 * `You may cast creature spells from the top of your library.`, `Once during
 * each of your turns, you may cast an artifact spell from your graveyard.`,
 * `You may cast CARDNAME from your graveyard by discarding a card in addition
 * to paying its other costs.` That is a keyword, {@see self::MAY_PLAY} and the
 * rule, which then says `from` where, and `self`, `once` each turn, `yours`
 * for in its controller's turn only, `if` a condition holds, what it costs
 * (`items`, `mana`, `lifeValue`) and with which counters it `enters`.
 *
 * @since 0.14.0
 */
trait PlayText
{
    /** What a keyword starts with that is a rule about playing cards, as JSON. */
    public const string MAY_PLAY = 'may play ';

    /** How long a card may be played, in words, and as {@see Permissions} knows it. */
    private const array PLAY_WHILE = [
        'this turn' => 'turn', 'until end of turn' => 'turn', 'until the end of the turn' => 'turn',
        'until the end of your next turn' => 'next turn', 'until end of your next turn' => 'next turn',
        // Of a card that its owner may play.
        'until the end of their next turn' => 'next turn',
        'until your next end step' => 'end step',
        'until your next turn' => 'before your turn',
        'during your next turn' => 'your turn',
        'for as long as it remains exiled' => 'exiled', 'for as long as that card remains exiled' => 'exiled', 'for as long as they remain exiled' => 'exiled', 'for as long as those cards remain exiled' => 'exiled',
        'for as long as you control CARDNAME' => 'controls',
        'for as long as CARDNAME remains on the battlefield' => 'stays',
        'until you exile another card with CARDNAME' => 'another',
    ];

    /** Which cards, when it is all of those there are. */
    private const string PLAY_THEM = '(?:it|them|CARDNAME|(?:that|the|those)(?: (?:exiled|chosen))?(?: nonland)? cards?|(?:the )?(?:nonland )?cards (?:you own )?exiled this way|(?:that|the) card exiled this way|the discarded card)';

    private const string PLAY_AMONG = '(?:from among (?:them|(?:those|the)(?: exiled)? cards|(?:the )?(?:nonland )?cards (?:you own )?(?:exiled|revealed) this way|(?<linked>(?:the )?cards (?:you own )?exiled with (?:CARDNAME|it))|(?<kept>(?:face-up )?cards (?:you|your opponents) own in exile(?: with (?:an? )?\w+ counters? on (?:them|it))?)|the other cards)|(?<all>from your hand or graveyard or from among cards you own in exile)|(?<both>from your (?:graveyard (?:and\/)?or hand|hand (?:and\/)?or graveyard))|(?<grave>from your graveyard)|(?<hand>from your hand)|(?<theirs>from (?:that player\'s|(?:an|each|target) opponent\'s) graveyard)|(?<graves>from a graveyard))';

    /** Where cards may be cast from that nothing was done to before. */
    private const array PLAY_ZONES = ['grave' => true, 'hand' => true, 'theirs' => true, 'graves' => true, 'of' => true];

    /** `you may cast target instant card from your graveyard`: the card a spell or ability aims at. */
    private const string PLAY_TARGET = '/^(you may (?:cast|play) )((?:up to one )?target .+? card(?: with [^.]+?)? from (?:your|a|an opponent\'s|that player\'s) graveyard|target [^.]*?card exiled with CARDNAME)(.*)$/is';

    /** What a sentence after `you may play …` starts with when it is about the same cards. */
    private const string STILL_PLAYING = '/^(?:Afterwards, |If (?:that|an?|those) (?:instant or sorcery )?spells?(?: cast this way)? would |If you do, |It gains |If you don\'t(?: (?:cast|play) [^,]+)?, |If you cast a spell this way, (?:pay life|mana of any|you may spend mana) |You may cast [\w ]+ spells this way without |Otherwise, put |(?:Then )?put (?:the exiled|all(?: the)? (?:revealed|exiled)) cards |(?:A|Each) spell cast (?:by an opponent )?this way |Spells (?:you )?cast this way |Each land played this way |When(?:ever)? you (?:play a card|cast a spell) this way, |(?:You may spend )?mana (?:of any type can be spent|as though) )/i';

    /**
     * Several sentences about playing the same cards, as the one they are.
     *
     * @param string[] $sentences
     *
     * @return string[]
     */
    private static function playsTogether(array $sentences): array
    {
        // `Whenever you cast …, you may cast a spell … that shares a card type with it`: the one that was cast.
        $sentences = preg_replace('/^(When(?:ever)? [^,]*\bcasts? .*\bshares a card type with) (?:it|CARDNAME)(?=[ ,.]|$)/', '$1 that spell', $sentences);
        for ($i = 0; $i < count($sentences) - 1; $i++) {
            // `Until end of turn, you may cast creature spells from your graveyard. If a spell cast this way …`
            $sentences[$i] = (string) preg_replace('/^You may (cast an? [^.]+? spell from your graveyard) this turn$/i', 'Until end of turn, once each turn, you may $1', $sentences[$i]);
            if (preg_match('/^until end of turn, (?:once each turn, )?you may (?:play|cast) .+ from (?:the top of your library|your graveyard|any graveyard)\b/i', $sentences[$i]) && preg_match('/^If (?:you do, it enters |you cast a spell this way, |a spell cast this way )/', $sentences[$i + 1])
                && self::rulesForNow("{$sentences[$i]}. {$sentences[$i + 1]}") !== null) {
                array_splice($sentences, $i, 2, ["{$sentences[$i]}. {$sentences[$i + 1]}"]);

                continue;
            }
            if (! preg_match('/^(.*?)((?:(?:(?<!\w )|(?<=then ))(?:'.self::playWhile().'|during any turn you [^,.]+), )?(?:you|its owner) may (?:play|cast) .+)$/i', $sentences[$i], $m)) {
                continue;
            }
            // `Each opponent mills three cards, then you may cast …`: two things, one after the other.
            if (preg_match('/^(.+), then $/i', $m[1], $first) && preg_match(self::STILL_PLAYING, $sentences[$i + 1])) {
                array_splice($sentences, $i, 1, [$first[1], ucfirst($m[2])]);

                continue;
            }
            for ($most = $i; preg_match(self::STILL_PLAYING, $sentences[$most + 1] ?? '');) {
                $most++;
            }
            for (; $most > $i; $most--) {
                $whole = $m[2].'. '.implode('. ', array_slice($sentences, $i + 1, $most - $i));
                $said = (string) preg_replace(self::PLAY_TARGET, '$1that card$3', $whole);
                if ((self::mayPlay($said)[1] ?? 0) === strlen($said)) {
                    array_splice($sentences, $i, $most - $i + 1, [$m[1].$whole]);

                    break;
                }
            }
        }

        return $sentences;
    }

    /** Says whose mana value or card types a spell to cast is held against, or whom creatures block, where no description said it; see DescribedText. */
    private static function castCounted(array $read, CardDefinition $card): array
    {
        if (! preg_match('/"filter":"[^"]*_#(?:event|lesser),|_#(?:it|event),foes,/', (string) json_encode([$read['triggered'], $read['activated'], $read['effects'], $read['modes']]))) {
            return $read;
        }

        return self::countedFor($read, $card) ?? ['unsupported' => [...$read['unsupported'], $card->text]] + $read;
    }

    private static function playWhile(): string
    {
        return '(?:'.implode('|', array_keys(self::PLAY_WHILE)).')';
    }

    /**
     * An effect of its own: about what was just exiled, or about a card in a graveyard.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function playEffects(string $sentence): ?array
    {
        // `When CARDNAME leaves the battlefield, the exiled card's owner may cast that card …`
        if (preg_match('/^the exiled card\'s (owner may cast )that card\b(.*)$/i', $sentence, $m)) {
            $rule = self::mayPlay("its {$m[1]}that card{$m[2]}");

            return ($rule[1] ?? null) !== strlen(rtrim("its {$m[1]}that card{$m[2]}", '.')) ? null : [['type' => 'may_play', 'linked' => true] + $rule[0]];
        }
        // `Until end of turn, each legendary card in your graveyard gains "You may play CARDNAME from your graveyard."`: the ones there now.
        if (preg_match('/^until end of turn, each (?<what>(?:[^"]+ )?card) in your graveyard gains "You may (?<verb>play|cast) CARDNAME from your graveyard\."?"?$/i', rtrim($sentence, '.'), $m)) {
            $filter = $m['what'] === 'card' ? 'any' : self::cardsToPlay($m['what']);

            return $filter === null ? null : [['type' => 'may_play', 'grave' => true, 'lasts' => 'turn'] + ($filter === 'any' ? [] : ['filter' => $filter]) + ($m['verb'] === 'cast' ? ['cast' => true] : [])];
        }
        // What may be played from a graveyard until the turn ends is a rule, also about cards that come there later.
        if (preg_match('/\byou may play lands and cast spells from your graveyard\b/i', $sentence)) {
            return null;
        }
        // `If you haven't cast a spell this turn, you may cast target … card from your graveyard. If you do, …`
        if (preg_match('/^If ([^.]+?), (you may (?:cast|play) .+)$/', $sentence, $m) && ($if = self::staticCondition($m[1])) !== null) {
            $found = self::playEffects($m[2]);

            return $found === null ? null : [$found[0] + ['ifCondition' => $if]];
        }
        // `You may play a card you own from outside the game this turn.`, `Cast any number of Eldrazi spells from among cards you own outside the game …`
        if (preg_match('/^you may (?<verb>play|cast) an? (?<what>[^.]*?card) you own from outside the game this turn\.?$/i', $sentence, $m)) {
            $filter = $m['what'] === 'card' ? 'any' : self::cardsToPlay($m['what']);

            return $filter === null ? null : [['type' => 'may_play', 'outside' => true, 'lasts' => 'turn', 'most' => 1] + ($filter === 'any' ? [] : ['filter' => $filter]) + ($m['verb'] === 'cast' ? ['cast' => true] : [])];
        }
        if (preg_match('/^(?:you may )?cast any number of (?<what>[^.]*?)spells from among cards you own (?:from )?outside the game without paying their mana costs\.?$/i', $sentence, $m)) {
            $filter = $m['what'] === '' ? 'any' : self::cardsToPlay("{$m['what']}card");

            return $filter === null ? null : [['type' => 'may_play', 'outside' => true, 'lasts' => 'now', 'cast' => true, 'free' => true] + ($filter === 'any' ? [] : ['filter' => $filter])];
        }
        // Triple Triad: your own card, and those that are worth less than it.
        if (preg_match('/^until end of turn, you may play the card you own exiled this way and each other card exiled this way with lesser mana value than it without paying their mana costs\.?$/i', $sentence)) {
            $rule = ['type' => 'may_play', 'exiled' => true, 'lasts' => 'turn', 'free' => true];

            return [$rule + ['owned' => true], $rule + ['filter' => 'not:owned&'.Selector::counted('mv_lt', 'total mv exile now {owned}')]];
        }
        if (preg_match(self::PLAY_TARGET, $sentence, $m)) {
            // The one just dealt damage, or attacked: there is only one opponent.
            $target = str_ends_with($m[2], ' exiled with CARDNAME') ? (($kind = self::inExile(substr($m[2], strlen('target ')))) === null ? null : [['type' => 'exile', 'target' => $kind]])
                : self::effects('Exile '.str_replace("that player's", "an opponent's", $m[2]).'.');
            $rule = self::mayPlay("{$m[1]}that card{$m[3]}");

            return count($target ?? []) !== 1 || array_keys($target[0]) !== ['type', 'target'] || $target[0]['type'] !== 'exile' || ($rule[1] ?? null) !== strlen("{$m[1]}that card{$m[3]}") || $rule[0]['lasts'] === 'exiled'
                ? null : [['type' => 'may_play', 'target' => $target[0]['target']] + $rule[0]];
        }
        if (preg_match('/^you may cast the discarded card\b/i', $sentence) && ($rule = self::mayPlay($sentence)) !== null && $rule[1] === strlen(rtrim($sentence, '.'))) {
            return [['type' => 'may_play', 'discarded' => true] + $rule[0]];
        }
        // That is about the card a hideaway land has.
        $rule = preg_match('/^you may play the exiled card without paying its mana cost(?: if .+)?$/i', rtrim($sentence, '.')) ? null : self::mayPlay($sentence);

        // A card that comes to the graveyard later could be cast from there too, until the turn ends.
        return $rule === null || $rule[1] !== strlen(rtrim($sentence, '.')) || array_intersect_key($rule[0], self::PLAY_ZONES) !== [] && $rule[0]['lasts'] !== 'now' ? null
            : [['type' => 'may_play'] + (preg_match('/\bcards you own exiled (?:this way|with (?:CARDNAME|it))/', $sentence) ? ['owned' => true] : []) + (array_intersect_key($rule[0], self::PLAY_ZONES) !== [] || isset($rule[0]['linked']) ? [] : [preg_match('/ may (?:cast|play) CARDNAME /', $sentence) ? 'itself' : 'exiled' => preg_match('/\bcards? (?:you own )?exiled this way\b/', $sentence) === 1 ? 'said' : true]) + $rule[0]];
    }

    /**
     * Says for each `you may play that card` which cards those are: what was
     * exiled before it, or else milled.
     *
     * @param array $read What {@see TextParser::parse()} read.
     *
     * @return array With what nothing comes before as unsupported.
     */
    private static function playedFrom(array $read): array
    {
        $there = false;
        $within = function (array $part, ?string &$from, bool &$clear) use (&$within, &$there): array {
            if (($part['type'] ?? null) === 'may_play' && ($part['exiled'] ?? null) === 'said') {
                // `Exile all cards from your hand, then draw that many cards. You may play cards exiled this way.`
                return ['exiled' => true] + $part;
            }
            if (($part['type'] ?? null) === 'may_play' && ($part['exiled'] ?? false) && $from === null && $there) {
                // `… if CARDNAME is in your graveyard …, you may cast it from your graveyard this turn.`, `When CARDNAME dies, you may cast it …`
                return ['itself' => true] + array_diff_key($part, ['exiled' => true]);
            }
            if (($part['type'] ?? null) === 'may_play' && ($part['exiled'] ?? false)) {
                $clear = $clear && $from !== null;

                return $from === 'exiled' || $from === null ? $part : [$from => true] + array_diff_key($part, ['exiled' => true]);
            }
            // What a player exiles of their own still stands as life lost; see OwnChoiceText.
            $deed = ($part['type'] ?? null) === 'lose_life' && is_int($part['amount'] ?? null) ? self::deedOfLife($part['amount'])[1] ?? [] : $part;
            $from = match (true) {
                in_array('exile', [$part['type'] ?? null, $part['to'] ?? null, $part['how'] ?? null, $deed['do'] ?? null], true) || ($part['type'] ?? null) === 'exile_graveyard' || ($part['exile'] ?? false) === true || ($part['counteredTo'] ?? null) === GameObject::EXILE => 'exiled',
                ($part['type'] ?? null) === 'mill' => 'milled',
                ($part['type'] ?? null) === 'draw' && array_diff_key($part, ['type' => true, 'amount' => true, 'shows' => true]) === [] => 'drawn',
                default => $from,
            };
            foreach ($part as $key => $inner) {
                $part[$key] = is_array($inner) ? $within($inner, $from, $clear) : $inner;
            }

            return $part;
        };
        foreach (['triggered', 'activated', 'modes'] as $kind) {
            foreach ($read[$kind] as $i => $ability) {
                [$from, $clear, $there] = [null, true, isset($ability['from']) || ($ability['event'] ?? '') === 'dies'];
                $read[$kind][$i]['effects'] = $within($ability['effects'] ?? [], $from, $clear);
                if (! $clear) {
                    $read['unsupported'][] = $ability['text'];
                }
            }
        }
        [$from, $clear, $there] = [null, true, false];
        $read['effects'] = $within($read['effects'], $from, $clear);
        if (! $clear && $read['unsupported'] === []) {
            $read['unsupported'][] = 'You may play that card.';
        }

        return $read;
    }

    /**
     * Which mana can be spent as though it were of any color: all of it, or
     * only that from snow sources (Draugr Necromancer) or without a color
     * (Abstruse Appropriation).
     *
     * @param string $said
     *
     * @return bool|string
     */
    private static function spentAsAny(string $said): bool|string
    {
        return str_contains($said, 'snow sources') ? 'snow' : (str_contains($said, 'colorless mana') ? 'colorless' : true);
    }

    /**
     * What the start of a text lets someone play.
     *
     * @param string $text Such as `you may play those cards this turn. Put the rest …`.
     *
     * @return array{0: array, 1: int}|null The rule, and how much of the text it is.
     */
    private static function mayPlay(string $text): ?array
    {
        $while = self::playWhile();
        if (! preg_match("/^(?:(?<first>{$while}), |during any turn (?<during>you [^,.]+), )?(?<who>you|its owner(?:'s opponent)?|each card's owner) may (?<verb>play|cast) (?<what>(?:(?!\\bwithout paying\\b|\\bif\\b)[^.,]|, (?=(?:\\w+, )*(?:and\\/)?or \\w+ spells? ))+?)(?: from exile| from your graveyard(?= this turn\\b| as an Adventure\\b| {$while}))?(?<as> as an Adventure)?(?: (?<second>{$while}))?"
            ."(?<free> without paying (?:its|their) mana costs?)?(?: by (?:(?<more>[^.]+?) in addition to paying its other costs|(?<else>[^.]+?) rather than paying its mana cost))?(?: (?<third>{$while}))?(?: if (?:(?:(?:that|the) spell's|its) (?<mv>mana value is [^.,]+?)|it's (?<kind>an? [^.,]+? spell|a spell with [^.,]+?)|(?<must>you must)|(?<cond>you control [^.,]+?|CARDNAME is still on the battlefield)))?"
            .'(?<any>,? and (?:mana of any type can be spent|you may spend (?:mana|mana from snow sources|colorless mana) as though it were mana of any (?:color|type)) to cast (?:it|them|that spell|those spells|that card))?(?=$|\.(?: |$)|, )/i', $text, $m)) {
            return null;
        }
        // `During any turn you attacked with a Rogue, you may cast that card.`: asked as it is cast.
        $if = ($m['during'] ?? '') === '' ? null : self::condition("{$m['during']} this turn");
        if (($m['during'] ?? '') !== '' && ($if === null || $m['first'].($m['second'] ?? '').($m['third'] ?? '').($m['cond'] ?? '') !== '')) {
            return null;
        }
        $m += ['second' => '', 'free' => '', 'more' => '', 'else' => '', 'third' => '', 'mv' => '', 'kind' => '', 'cond' => '', 'any' => ''];
        if ($m['what'] === 'CARDNAME' && ($m['free'] !== '' || $m['second'].$m['third'].$m['first'] === '')) {
            // `You may cast CARDNAME without paying its mana cost.`: a way to cast it, not something to do now.
            return null;
        }
        $said = array_values(array_filter([$m['first'], $m['second'], $m['third']], fn (string $one) => $one !== ''));
        $what = self::whatToPlay($m['what'], strtolower($m['verb']) === 'cast');
        if ($what === null || count($said) > 1) {
            return null;
        }
        $rule = ['lasts' => 'now'];
        foreach ($said === [] ? [] : self::PLAY_WHILE as $words => $lasts) {
            $rule = strcasecmp($words, $said[0]) === 0 ? ['lasts' => $lasts] : $rule;
        }
        $rule += $what + (($m['as'] ?? '') !== '' ? ['as' => 'adventure'] : []);
        $rule = $if === null ? $rule : ['lasts' => 'exiled', 'if' => $if] + $rule;
        if ($m['kind'] !== '') {
            // `… if it's an instant or sorcery spell`
            $m['mv'] = $m['kind'];
            $limit = self::searchedKind('nonland '.preg_replace(['/^an? /', '/\bspell\b/'], ['', 'card'], $m['kind']));
        } elseif ($m['mv'] !== '') {
            // `… if that spell's mana value is 8 or less`
            $limit = self::cardsToPlay('nonland card with '.preg_replace(['/^mana value is /', '/^mana value (less|greater|equal) /'], ['mana value ', 'mana value $1 '], $m['mv']));
        }
        if ($m['mv'] !== '') {
            if ($limit === null || isset($rule['filter'])) {
                return null;
            }
            $rule['filter'] = $limit;
        }
        if ($m['cond'] !== '') {
            if (($rule['if'] = $m['cond'] === 'CARDNAME is still on the battlefield' ? 'still there' : self::condition($m['cond'])) === null) {
                return null;
            }
        }
        $rule += ($m['free'] !== '' ? ['free' => true] : []) + ($m['any'] !== '' ? ['any' => self::spentAsAny($m['any'])] : []) + (strcasecmp($m['who'], 'you') !== 0 ? ['owner' => str_ends_with($m['who'], 'opponent') ? 'opp' : true] : []);
        // `Cast it if able`, as WordingText has it.
        $rule += ($m['must'] ?? '') !== '' ? ['must' => true] : [];
        $length = strlen($m[0]);
        if ($m['else'] === 'paying an amount of {E} equal to its mana value') {
            $rule += ['free' => true, 'energyValue' => true];
        } elseif ($m['more'].$m['else'] !== '') {
            // `by discarding a card rather than paying its mana cost`
            $cost = self::costOf(self::asCost($m['more'].$m['else']));
            if ($cost === null || $m['else'] === '' && $cost['mana'] !== '' || isset($rule['free'])) {
                return null;
            }
            // `by paying {1} rather than paying its mana cost`
            $rule += ['items' => $cost['items']] + match (true) {
                $m['else'] === '' => [],
                $cost['mana'] === '' => ['free' => true],
                default => ['mana' => $cost['mana']],
            };
        }
        while (preg_match('/^\. (?=\S)(.+)$/s', substr($text, $length), $more) && preg_match(self::STILL_PLAYING, $more[1])) {
            [$found, $m] = [null, []];
            if (preg_match('/^If (?:that spell|those spells|a spell cast this way) would be put into (?:your|a|its owner\'s|that player\'s) graveyard, exile (?:it|them|that spell) instead(?=$|\.)/i', $more[1], $m)) {
                $found = ['after' => 'exile'];
            } elseif (preg_match('/^If an instant or sorcery spell cast this way would be put into (?:your|a) graveyard, exile (?:it|that spell) instead(?=$|\.)/i', $more[1], $m)) {
                // Any other goes to the graveyard only after it was on the battlefield.
                $found = ['after' => 'exile spells'];
            } elseif ($rule['lasts'] === 'now' && preg_match('/^(?:If you don\'t(?: (?:cast|play) (?:it|that card|the card)(?: this way)?)?|Otherwise), put (?:it|that card|the card|the exiled card) ('.self::TOP_PLACE.')(?=$|\.)/i', $more[1], $m)) {
                $found = ($to = self::topPlace($m[1])) === null || count($to) > 1 || $to['to'] === 'battlefield' ? null : ['else' => $to['to']];
            } elseif ($rule['lasts'] === 'now' && preg_match('/^If you don\'t(?: (?:cast|play) (?:it|that card|the card)(?: this way)?)?, exile (?:it|that card|the card)(?=$|\.)/i', $more[1], $m)) {
                $found = ['else' => 'exile'];
            } elseif (preg_match('/^If you cast a spell this way, pay life equal to its mana value rather than pay(?:ing)? its mana cost(?=$|\.)/i', $more[1], $m)) {
                $found = ['free' => true, 'lifeValue' => true];
            } elseif ($rule['lasts'] === 'now' && preg_match('/^(?:Then )?put (?:the exiled|all(?: the)? (?:revealed|exiled)) cards (?:that weren\'t|not) cast this way (on the bottom of (?:your|that|their) library(?: in a random order| in any order)?)(?=$|\.)/i', $more[1], $m)) {
                $found = ['else' => 'bottom', 'rest' => true];
            } elseif (preg_match('/^If (?:that spell|a spell cast this way) would be put into (?:your|a|its owner\'s|that player\'s) graveyard, put it on the bottom of its owner\'s library instead(?=$|\.)/i', $more[1], $m)) {
                $found = ['after' => 'bottom'];
            } elseif (preg_match('/^If you cast a spell this way, (?:mana of any type can be spent|you may spend mana as though it were mana of any (?:color|type)) to cast it(?=$|\.)/i', $more[1], $m)) {
                $found = ['any' => true];
            } elseif ($rule['lasts'] !== 'now' && preg_match('/^You may cast ([\w ]+) spells this way without paying their mana costs(?=$|\.)/i', $more[1], $m)) {
                $found = ($kind = self::cardsToPlay("{$m[1]} card")) === null ? null : ['also' => ['cast' => true, 'free' => true, 'filter' => $kind]];
            } elseif (preg_match('/^(?:Each land played this way|If you do, it) enters tapped(?=$|\.)/i', $more[1], $m)) {
                $found = ['tapped' => true];
            } elseif ($rule['lasts'] !== 'now' && preg_match('/^When(?:ever)? you (?:play a card|cast a spell) this way, ([^.]+)(?=$|\.)/i', $more[1], $m)) {
                $does = self::effects(ucfirst($m[1]).'.');
                $found = $does === null || str_contains((string) json_encode($does), '"target"') ? null : ['follows' => ['text' => $m[0].'.', 'effects' => $does]];
            } elseif (preg_match('/^(?:A|Each) spell cast this way costs \{(\d)\} more to cast(?=$|\.)/i', $more[1], $m)) {
                $found = ['more' => (int) $m[1]];
            } elseif (preg_match('/^A spell cast by an opponent this way costs \{(\d)\} more to cast(?=$|\.)/i', $more[1], $m)) {
                $found = ['moreForOthers' => (int) $m[1]];
            } elseif (preg_match('/^(?:Mana of any type can be spent|You may spend mana as though it were mana of any (?:color|type)) to cast (?:spells this way|those spells|that spell|it|them)(?=$|\.)/i', $more[1], $m)) {
                $found = ['any' => true];
            }
            if ($found === null && $rule['lasts'] === 'now' && preg_match('/^Afterwards, (put all cards exiled with CARDNAME on the bottom of your library in a random order)(?=$|\.)/', $more[1], $m) && ($then = self::effects(ucfirst($m[1]).'.')) !== null) {
                // In any case, but not before they have cast it.
                $found = ['done' => $then, 'undone' => $then];
            }
            if ($found === null && $rule['lasts'] === 'now' && preg_match('/^If you (do|don\'t)(?: cast a spell this way)?, (?=\w)/', $more[1], $so)) {
                // `If you don't, scry 1.`: any effect that is read on its own, and as many sentences as are about it.
                for ($said = explode('. ', substr($more[1], strlen($so[0]))); $said !== []; array_pop($said)) {
                    if (($then = self::effects(ucfirst(rtrim(implode('. ', $said), '.')).'.')) !== null && ! str_contains((string) json_encode($then), '"target"')) {
                        $found = [$so[1] === 'do' ? 'done' : 'undone' => $then];
                        $m = [$so[0].rtrim(implode('. ', $said), '.')];

                        break;
                    }
                }
            }
            if ($found === null || array_intersect_key($found, $rule) !== []) {
                break;
            }
            $rule += $found;
            $length += 2 + strlen($m[0]);
        }

        // Nothing is said about a spell paid for in another way, and only a spell costs more.
        return [$rule, $length];
    }

    /**
     * Which of the cards: all, one of them, or `up to two spells from among them`.
     *
     * @param string $words
     * @param bool   $cast  Whether they are cast, so that no land is meant.
     *
     * @return array|null
     */
    private static function whatToPlay(string $words, bool $cast): ?array
    {
        $cast = $cast ? ['cast' => true] : [];
        [$them, $among] = [self::PLAY_THEM, self::PLAY_AMONG];
        // `a spell from your hand with mana value 2 or less`
        $words = (string) preg_replace('/^(.+?\bspells?)( from (?:your (?:hand|graveyard)|among (?:them|(?:those|the exiled) cards)))( with .+)$/i', '$1$3$2', $words);
        if (preg_match("/^{$them}$/i", $words)) {
            return $cast;
        }
        if (preg_match('/^an? card exiled with (?:CARDNAME|it)$/i', $words)) {
            return $cast + ['most' => 1, 'linked' => true];
        }
        // `Choose a card in your hand. … you may cast the chosen card`
        if ($cast !== [] && preg_match('/^the chosen card in your hand$/i', $words)) {
            return $cast + ['hand' => true, 'chosen' => true];
        }
        if (preg_match("/^one of {$them}$/i", $words)) {
            return $cast + ['most' => 1];
        }
        // Knowledge Pool: not the one that was exiled just now.
        if ($cast !== [] && preg_match('/^a spell from among other cards exiled with CARDNAME$/i', $words)) {
            return $cast + ['most' => 1, 'linked' => true, 'before' => true];
        }
        // `up to two of those cards`: at most so many of them.
        if (preg_match("/^(?:up to )?(two|three) of {$them}$/i", $words, $m)) {
            return $cast + ['most' => self::amount($m[1])];
        }
        if ($cast === [] && preg_match("/^lands and cast spells {$among}$/i", $words)) {
            return [];
        }
        if ($cast === [] && preg_match('/^lands from among (?:them|those cards)$/i', $words)) {
            return ['filter' => 'land'];
        }
        // `up to two sorcery spells with total mana value 6 or less from among them`
        $total = preg_match('/ with total mana value (\w+) or less(?= from )/', $words, $m) ? self::amount($m[1]) : 0;
        $words = str_replace($m[0] ?? '#', '', $words);
        if (! is_int($total)) {
            return null;
        }
        if ($cast === [] || ! preg_match("/^(?:(?<most>an?|up to \\w+|any number of) )?(?<kind>(?:[\\w\\/, -]+ )?)(?<many>spells?)(?<with> (?:with|that shares?) [^.]+?)? {$among}$/i", $words, $m)) {
            return null;
        }
        $m += ['with' => ''];
        $most = strtolower($m['most']);
        // `any number of spells`; `noncreature spells from among those cards`: as many as there are.
        $most = match (true) {
            $most === '', $most === 'any number of' => 'any',
            in_array($most, ['a', 'an'], true) => 1,
            default => self::amount(substr($most, 6)),
        };
        $filter = trim($m['kind'].$m['with']) === '' ? 'any' : self::cardsToPlay("{$m['kind']}card{$m['with']}");
        if ($most === null || $most === 'X' || $filter === null || $m['most'] === '' && $m['many'] === 'spell') {
            return null;
        }

        return $cast + ($most === 'any' ? [] : ['most' => $most]) + ($total === 0 ? [] : ['total' => $total]) + ($filter === 'any' ? [] : ['filter' => $filter])
            + (($m['kept'] ?? '') !== '' ? ['of' => (str_contains($m['kept'], 'opponents') ? 'opp {' : 'you {').(preg_match('/ (\w+) counters? on /', $m['kept'], $on) ? "counter:{$on[1]}" : (str_starts_with($m['kept'], 'face-up') ? 'faceup' : 'any')).'}'] : [])
            + (($m['all'] ?? '') !== '' ? ['grave' => true, 'hand' => true, 'of' => 'you {any}'] : [])
            + (($m['linked'] ?? '') !== '' ? ['linked' => true] : []) + (($m['grave'] ?? '').($m['both'] ?? '') !== '' ? ['grave' => true] : []) + (($m['hand'] ?? '').($m['both'] ?? '') !== '' ? ['hand' => true] : []) + (($m['graves'] ?? '') !== '' ? ['graves' => true] : []) + (($m['theirs'] ?? '') !== '' ? ['theirs' => true] : []);
    }

    /**
     * Which cards are meant, with what is counted as they are asked for:
     * `instant or sorcery card with mana value X or less`.
     *
     * @param string $words
     *
     * @return string|null A selector.
     */
    private static function cardsToPlay(string $words): ?string
    {
        $words = (string) preg_replace(['/,? and\/or /', '/^((?:white|blue|black|red|green|colorless) )instant or sorcery /'], [' or ', '$1instant or $1sorcery '], $words);
        if (($kind = self::searchedKind($words)) !== null) {
            return $kind;
        }
        $read = ObjectText::read($words, true);

        return $read === null || $read['rest'] !== '' || $read['noun'] !== 'card' || str_contains($read['selector'], 'did:') ? null : $read['selector'];
    }

    /**
     * What a permanent, or a card about itself, always lets its player play.
     *
     * @param string $line
     *
     * @return string|null A keyword.
     */
    private static function standingPlay(string $line): ?string
    {
        $text = rtrim((string) preg_replace('/^(?:'.self::ABILITY_WORDS.') — /u', '', $line), '.');
        // Weftwalking: whoever's turn it is, from their own hand.
        if ($text === 'The first spell each player casts during each of their turns may be cast without paying its mana cost') {
            return self::MAY_PLAY.json_encode(['text' => $text, 'from' => 'hand', 'free' => true, 'cast' => true, 'yours' => true, 'each' => true, 'if' => 'NOT happened you cast - 1 {any}']);
        }
        // As Foretold and Charred Foyer: `Once each turn, you may pay {0} rather than pay the mana cost for a spell you cast from exile.`, one that may be cast anyway.
        $free = '/^(Once each turn, you may) pay \{0\} rather than pay the mana cost for (an? (?:\w+ )?spell) you cast/i';
        if (preg_match($free, $text) === 1) {
            $text = (string) preg_replace([$free, '/ with mana value X or less, where X is (the number of [^,.]+)$/'], ['$1 cast $2', ' with mana value less than or equal to $1'], $text);
            if (preg_match('/ cast an? (\w+ )?spell from exile$/', $text, $m)) {
                $what = isset($m[1]) ? self::standingKinds("cast {$m[1]}spells") : [];

                return $what === null ? null : self::MAY_PLAY.json_encode(['text' => rtrim($line, '.'), 'from' => 'allowed', 'once' => true, 'free' => true, 'cast' => true] + $what, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $text .= ' from your hand without paying its mana cost';
        }
        if (! preg_match('/(?:^|, (?:and )?)you may (?:play|cast) /i', $text)) {
            return null;
        }
        [$text, $after] = explode('. ', $text, 2) + [1 => ''];
        $rule = [];
        // `Once for artifacts during each of your turns, …`: once for each of those; see WordingText.
        if (preg_match('/^(once each turn|once(?: for (?<sort>\w+))? during each of your turns|during (?:each of )?your turns?), (?<then>.+)$/i', $text, $m)) {
            $m[2] = $m['then'];
            $rule = (stripos($m[1], 'once') === 0 ? ['once' => $m['sort'] === '' ? true : $m['sort']] : []) + (stripos($m[1], 'your turn') !== false ? ['yours' => true] : []);
            $text = (string) preg_replace(isset($rule['once']) ? '/^You may play a land(?: or cast a ((?:permanent )?)spell((?: with mana value \d+ or less)?))? from /' : '/(?!)/', ['You may play lands from ', 'You may play lands and cast $1spells$2 from '][(int) str_contains($m[2], ' or cast a ')], ucfirst($m[2]));
        }
        // `… play cards you don't own with stash counters on them from exile`, `… a card from exile with a collection counter on it if it was exiled by an ability you controlled`
        $text = (string) preg_replace(
            ['/\bfrom among cards in exile your opponents own (?=with )/', '/^(you may) play cards( you (?:own|don\'t own))? (with \w+ counters on them) from exile\b/i', '/^(you may) play a card from exile (with an? \w+ counter on it) if it was exiled by an ability you controlled\b/i'],
            ["from among cards your opponents own in exile ", '$1 play lands and cast spells from among cards$2 in exile $3', '$1 play lands and cast spells from among cards in exile $2 BY YOU'],
            $text
        );
        $text = str_replace(' BY YOU', '', $text, $mine);
        $rule += $mine === 1 ? ['mine' => true] : [];
        // `You may cast CARDNAME from your graveyard if you pay {1} more to cast it for each other creature card in your graveyard.`
        if (preg_match('/^(you may cast CARDNAME from your graveyard) if you pay \{(\d+)\} more to cast it(?: for each (.+))?$/i', $text, $m)) {
            $each = isset($m[3]) ? self::countOf($m[3]) : null;
            if (isset($m[3]) && $each === null) {
                return null;
            }
            $text = $m[1];
            $rule += ['more' => (int) $m[2]] + ($each === null ? [] : ['moreEach' => $each]);
        }
        if (preg_match('/^As long as |^If | if | as long as /', $text)) {
            [$text, $if] = self::underCondition($text, self::condition(...), 'as long as|if') ?? [null, null];
            if ($text === null) {
                return null;
            }
            $rule['if'] = $if;
        }
        // `You may look at the cards exiled with CARDNAME, and you may play lands and cast spells from among those cards.`: whoever may play them may look.
        $text = (string) preg_replace('/^you may look at the cards exiled with CARDNAME, and (you may play lands and cast spells from among )those cards$/i', '$1cards exiled with CARDNAME', $text);
        // Dracogenesis: `You may cast Dragon spells without paying their mana costs.`
        $text = (string) preg_replace('/^(you may cast (?:(?! from ).)*spells(?: with (?:(?! from ).)+?)?)(?= without paying their mana costs$| by .+ rather than paying their mana costs$)/i', '$1 from your hand', $text);
        // `During your turn, you may cast cards exiled with CARDNAME and you may cast them as though they had flash.`
        $text = (string) preg_replace('/^(you may .+) and (?:you may cast (?:them|it)|cast (?:them|it)) as though (?:they|it) had flash$/i', '$1', $text, 1, $flash);
        $rule += $flash === 1 ? ['flash' => true] : [];
        // `You may cast CARDNAME from your graveyard using its blitz ability.`: only that way.
        if (preg_match('/^(you may cast .+ from your graveyard) using (?:its|their) (blitz|warp|bestow|mutate|sneak|dash|evoke) abilit(?:y|ies)$/i', $text, $m)) {
            [$text, $rule['alt']] = [$m[1], $m[2]];
        }
        if (preg_match('/^(?<may>.+), and (?<any>mana of any type can be spent|you may spend (?:mana|mana from snow sources|colorless mana) as though it were mana of any (?:color|type)) to cast (?:that spell|those spells|it|them)$/i', $text, $m)) {
            [$text, $rule['any']] = [$m['may'], self::spentAsAny($m['any'])];
        }
        $text = (string) preg_replace(['/^(you may (?:play|cast)) (?:the exiled cards?|cards exiled with CARDNAME)$/i', '/^(you may) play cards from /i'], ['$1 SPELLS from among the cards exiled with CARDNAME', '$1 play lands and cast spells from '], $text);
        $text = str_replace(['cast SPELLS', 'play SPELLS'], ['cast spells', 'play lands and cast spells'], $text);
        // `play a permanent card you own from outside the game`
        $text = (string) preg_replace('/^(you may) play an? permanent card you own from /i', '$1 play lands and cast permanent spells from ', $text);
        if (! preg_match('/^you may (?<what>.+?) from (?<from>outside the game or from your graveyard|your hand or the top of your library|your hand|any graveyard|the top of your library|your opponents\' hands|the top of your opponents\' libraries|your graveyard or from exile|your graveyard|exile|among (?:the )?cards (?:you own )?exiled with CARDNAME|among cards(?<whose> you own| you don\'t own| your opponents own)? in exile with (?:an? )?(?<counter>\w+) counters? on (?:them|it))(?: (?<new>this turn))?(?<free> without paying (?:its|their) mana costs?)?'
            .'(?: by (?:(?<more>.+?) in addition to (?:paying )?(?:its|their) other costs|(?<else>.+?) rather than paying (?:its|their) mana costs?))?$/i', $text, $m)) {
            return null;
        }
        $rule += ['from' => ['outside the game or from your graveyard' => 'outside graveyard', 'your hand' => 'hand', 'your hand or the top of your library' => 'hand top', 'any graveyard' => 'graveyards', 'the top of your library' => 'top', 'your opponents\' hands' => 'theirs', 'the top of your opponents\' libraries' => 'their_top', 'your graveyard or from exile' => 'graveyard exile', 'your graveyard' => 'graveyard', 'exile' => 'exile'][$m['from']] ?? (($m['counter'] ?? '') === '' ? 'linked' : 'kept')]
            + (str_contains($m['from'], ' you own exiled with ') ? ['owned' => true] : [])
            + (($m['counter'] ?? '') === '' ? [] : ['counter' => $m['counter']] + ([' you own' => ['owned' => true], '' => []][$m['whose']] ?? ['owned' => false]));
        $m += ['new' => '', 'free' => '', 'more' => '', 'else' => ''];
        // Playing it from there needs no leave.
        if ($m['new'] !== '' && $rule['from'] !== 'linked' || str_starts_with($rule['from'], 'hand') && $m['free'].$m['else'] === '') {
            return null;
        }
        $rule += ($m['new'] !== '' ? ['new' => true] : []) + ($m['free'] !== '' ? ['free' => true] : []);
        if ($m['what'] === 'cast CARDNAME') {
            $rule += ['self' => true, 'cast' => true];
        } elseif (str_contains($rule['from'], 'exile') || ($what = self::standingKinds($m['what'])) === null) {
            return null;
        } else {
            $rule += $what;
        }
        if ($m['more'].$m['else'] !== '') {
            // `by paying {3}{R} and exiling four other cards from your graveyard`
            $cost = self::costOf(self::asCost($m['more'].$m['else']));
            if ($cost === null || $m['more'] !== '' && $cost['mana'] !== '' || isset($rule['free'])) {
                return null;
            }
            // `by paying {E} rather than paying their mana costs`
            $rule += $m['else'] !== '' && $cost['mana'] === '' ? ['free' => true] : [];
            $rule += ($cost['items'] === [] ? [] : ['items' => $cost['items']]) + ($cost['mana'] === '' ? [] : ['mana' => $cost['mana']]);
        }
        foreach ($after === '' ? [] : explode('. ', $after) as $sentence) {
            $also = match (true) {
                (bool) preg_match('/^If a spell cast this way would be put into (?:your|a) graveyard, exile (?:it|that spell) instead$/', $sentence) => ['after' => 'exile'],
                (bool) preg_match('/^If you cast a spell this way, pay life equal to its mana value rather than pay(?:ing)? its mana cost$/', $sentence) => ['free' => true, 'lifeValue' => true],
                (bool) preg_match('/^If you (?:do|cast a (?:creature )?spell this way), (?:it|CARDNAME|that (?:artifact |creature )*(?:artifact|creature|permanent)) enters with (.+ counters?) on it(?: and is an? ([A-Z]\w+) in addition to its other types)?$/', $sentence, $m) => self::entersThisWay($m[1], $m[2] ?? ''),
                // `If you do, it gains "When this permanent is put into a graveyard from the battlefield, exile it and you gain 2 life."`
                (bool) preg_match('/^If you do, it gains (.+)$/', $sentence, $m) => ($gains = self::keywordList($m[1])) === null ? null : ['gains' => array_map(self::unquoted(...), $gains)],
                $sentence === "You can't cast more than one spell this way each turn" => ['once' => true],
                $sentence === 'If you cast a spell this way, you may cast it as though it had flash' => ['flash' => true],
                (bool) preg_match('/^Mana of any type can be spent to cast (?:those spells|spells this way)$/', $sentence) => ['any' => true],
                default => null,
            };
            if ($also === null || array_intersect_key($also, $rule) !== []) {
                return null;
            }
            $rule += $also;
        }

        // A quote is no part of what it says of itself.
        return self::MAY_PLAY.json_encode(['text' => isset($rule['gains']) ? strstr($line, '. ', true) : rtrim($line, '.')] + $rule, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** `discarding a card` as the cost it is: `discard a card`. */
    private static function asCost(string $words): string
    {
        $verbs = ['paying' => 'pay', 'discarding' => 'discard', 'sacrificing' => 'sacrifice', 'exiling' => 'exile', 'removing' => 'remove', 'tapping' => 'tap', 'returning' => 'return', 'foraging' => 'forage'];

        return (string) preg_replace_callback('/\b(?:'.implode('|', array_keys($verbs)).')\b/', fn (array $verb) => $verbs[$verb[0]], $words);
    }

    /** `a finality counter`, `an additional +1/+1 counter`: what a spell cast this way enters with, and what else it is then. */
    private static function entersThisWay(string $words, string $type): ?array
    {
        $kinds = self::counterList((string) preg_replace('/^an additional /', 'a ', $words));

        return $kinds === null || array_filter($kinds, fn (array $kind) => ! is_int($kind[0])) !== [] ? null : ['enters' => $kinds] + ($type === '' ? [] : ['becomes' => $type]);
    }

    /**
     * `play historic lands and cast historic spells`, `cast artifact spells and colorless spells`: which cards.
     *
     * @param string $words
     *
     * @return array|null
     */
    private static function standingKinds(string $words): ?array
    {
        if (! preg_match('/^(?:play (?<lands>(?:[a-z]+ )?)lands)?(?:(?:^| and )cast (?<spells>.+))?$/i', $words, $m, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        $lands = $m['lands'] === null ? null : (trim($m['lands']) === '' ? 'any' : self::searchedKind(trim($m['lands']).' card'));
        if ($m['lands'] !== null && $lands === null) {
            return null;
        }
        $rule = $lands === null ? ['cast' => true] : ($lands === 'any' ? [] : ['lands' => $lands]);
        if ($m['spells'] === null) {
            return $lands === null ? null : $rule + ['filter' => 'land'];
        }
        $filters = [];
        // `Spider spells and noncreature spells`, `an Aura or Equipment spell`
        foreach ((array) preg_split('/(?<=spells) and /', $m['spells']) as $kind) {
            if (! preg_match('/^(?:an? )?((?:[^.]+? )?)spells?((?: (?:with|of the chosen|that shares? an?) [^.]+)?)$/', $kind, $k)) {
                return null;
            }
            $filters[] = trim($k[1].$k[2]) === '' ? 'any' : self::cardsToPlay("{$k[1]}card{$k[2]}");
        }
        if (in_array(null, $filters, true) || count($filters) > 2 || preg_grep('/#(?!(?:\w+,)?(?:board,you|grave,you|exile,with|counters,self))/', $filters) !== [] || str_contains($filters[1] ?? '', '#')) {
            return null;
        }

        return $rule + ($filters === ['any'] ? [] : ['filter' => $filters[0]]) + (isset($filters[1]) ? ['or' => $filters[1]] : []);
    }
}
