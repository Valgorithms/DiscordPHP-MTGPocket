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
 * Reads what a player does to something of their own, of their choice:
 * `exiles a creature they control`, `sacrifices half the lands they control,
 * rounded up`, `puts a card from their hand on top of their library`,
 * `chooses three permanents they control, then sacrifices the rest`.
 *
 * As with the other things a player does ({@see OutcomeText}), the phrase is
 * swapped for losing an amount of life that stands for it, so that it is read
 * wherever a player can lose life. All of them are the effect `edict`: `do`
 * says what is done, `zone` where the choice is made, `kind` among what and
 * `amount` how many (`half` of them, `upTo` as many, or one of each of
 * `kinds`); with `rest`, it is done to all the others of `rest`.
 *
 * @since 0.8.0
 */
trait OwnChoiceText
{
    /** Where such a phrase starts, and with whom. */
    private const string OWN_CHOICE = '/(?<=player |opponent |controller |owner |, then | and |, )(?:sacrifices|exiles|returns|untaps|taps|puts|chooses|blights) |(?<=\bthey )(?:sacrifice|exile|return|untap|tap|put|blight) /';

    /** What is said about them in other words, or of one object: `Each opponent who can't …`, `Its controller sacrifices it.` */
    private const string OWN_WORDS = '/\bwho can\'t\b|\b(?:player|they) can\'t, | at random and (?:sacrific|exil)es it\b| sacrifices it\b|\bmay put .+ from their hand onto the battlefield\b/';

    /** The life lost that stands for the first of them. */
    private const int OWN_CHOICES = 80000;

    /** @var array<int, array{0: string, 1: array}> The phrases and what they mean, in the order they were found. */
    private static array $ownChoices = [];

    /** A line with what players do to something of their own swapped for losing life. */
    private static function withoutOwnChoices(string $line): string
    {
        if (preg_match(self::OWN_WORDS, $line)) {
            $line = self::inOtherWords($line);
        }
        $from = 0;
        while (preg_match(self::OWN_CHOICE, $line, $m, PREG_OFFSET_CAPTURE, $from)) {
            [$verb, $at] = $m[0];
            $from = $at + strlen($verb);
            $before = substr($line, 0, $at);
            $clause = (string) preg_replace('/^.*(?:[.:—•] )/su', '', $before);
            // Not what someone does as a cost, by choice or as an event.
            if (substr_count($before, '"') % 2 === 1 || preg_match('/\b(?:unless|if|when|whenever|until|who|may|as|would)\b[^,]*$/i', $clause)
                || ! preg_match('/\b(?:player|opponent|controller|owner|they)\b/i', $clause)) {
                continue;
            }
            $words = (string) preg_split('/\.(?=\s|$)|["•\n]/u', substr($line, $from))[0];
            $verb = rtrim($verb);
            $bare = str_ends_with($before, 'they ');
            // `Each player chooses six lands they control. Destroy all other permanents.`
            if ($verb === 'chooses' && preg_match('/^\. Destroy all other [^.]+/', substr($line, $from + strlen($words)), $n)) {
                $words .= $n[0];
            }
            while ($words !== '' && ($effect = self::ownChoice($bare ? $verb : substr($verb, 0, -1), $words)) === null) {
                $words = preg_match('/^(.+)(?:,? and |, then |, | unless | for each )/', $words, $n) ? $n[1] : '';
            }
            if ($words === '') {
                continue;
            }
            $before = (string) preg_replace_callback('/\b(each) other player(?= $)/i', fn (array $n) => "{$n[1]} opponent", $before);
            $swapped = ($bare ? 'lose ' : 'loses ').self::standsFor(($bare ? $verb : substr($verb, 0, -1))." {$words}", $effect).' life';
            $line = $before.$swapped.substr($line, $from + strlen($words));
            $from = strlen($before.$swapped);
        }

        return $line;
    }

    /**
     * Such a line as other wordings say it: who can't is asked about, and an
     * object that its controller sacrifices has a made-up counter put on it.
     */
    private static function inOtherWords(string $line): string
    {
        // Two players: the one opponent can't, or nothing happens.
        $line = (string) preg_replace(
            ['/\bIf (?:the|that) player can\'t, /', '/\bIf that player was unable to, \Kthey (?=lose|discard|sacrifice|exile)([a-z]+)/', '/\bEach opponent who can\'t (?=[a-z])/', '/\bFor each opponent who can\'t, /', '/\bEach player who can\'t discards ([^.]+)/'],
            ['If that player was unable to, ', 'that player $1s', 'If an opponent was unable to, each opponent ', 'If an opponent was unable to, ', 'If you were unable to, discard $1. If an opponent was unable to, each opponent discards $1'],
            $line
        );
        // `Each other player may put a creature card from their hand onto the battlefield.`: up to one.
        // `target opponent chooses a permanent they control at random and sacrifices it`, `Target opponent sacrifices a creature. If they can't, …`
        $line = (string) preg_replace(
            ['/\bchooses (an? [^.,"]+?) (?:they|that player) controls? at random and (sacrifices|exiles) it\b/', '/(\bsacrifices [^."]+\. )If they can\'t, (?:they|that player) loses? /'],
            ['$2 $1 they control at random', '$1If that player was unable to, that player loses '],
            $line
        );
        $line = (string) preg_replace_callback(
            '/\b((?:player|opponent|controller|owner)) may put (?:an?|(any number of)) ([^."]+? cards?) from their hand onto the battlefield\b/',
            fn (array $m) => "{$m[1]} puts ".($m[2] !== '' ? $m[2] : 'up to one')." {$m[3]} from their hand onto the battlefield",
            $line
        );
        $one = '(?:up to one )?(?:other )?[Tt]arget [^.,:]+?|[Ee]nchanted \w+|CARDNAME';
        if (! preg_match("/^(?<lead>(?:.*(?:[.:,—•] ))?)(?:(?<one>{$one})'s controller|[Tt]he controller of (?<of>{$one})) sacrifices it(?<then>\\b.*)$/su", $line, $m) || substr_count($m['lead'], '"') % 2 === 1) {
            return $line;
        }
        $put = (preg_match('/(?:^|[.:—•] )$/u', $m['lead']) ? 'Put' : 'put').' a '.self::FORFEIT.' counter on '.(string) preg_replace('/^(?!CARDNAME)./', strtolower(($m['one'] !== '' ? $m['one'] : $m['of'])[0]), $m['one'] !== '' ? $m['one'] : $m['of']);
        self::$held[$put] = substr($line, strlen($m['lead']), strlen($line) - strlen($m['lead']) - strlen($m['then']));

        // Who `that player` is, and who goes on; there can be another before it.
        return self::inOtherWords($m['lead']).$put.preg_replace(['/^,? (?:then|and) (?:that player )?(?=[a-z]+s\b)/', '/\bThat player (?=[a-z])/'], [', then its controller ', 'Its controller '], $m['then']);
    }

    /** The amount of life that stands for a phrase. */
    private static function standsFor(string $words, array $effect): int
    {
        $index = array_search([$words, $effect], self::$ownChoices, true);
        if ($index === false) {
            $index = count(self::$ownChoices);
            self::$ownChoices[] = [$words, $effect];
        }

        return self::OWN_CHOICES + $index;
    }

    /**
     * The same, said to you: `Exile a creature you control.`, `Put two cards
     * from your hand on top of your library in any order.`, `Reveal your hand
     * and discard all nonland cards.` The line says `doing` before it once nothing
     * else reads it, so an effect of its own keeps it; see {@see DoneByText::waysOfDoing()}.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function ownDeed(string $sentence): ?array
    {
        $sentence = (string) preg_replace('/(?<!^)\bdoing (?=\w)/', '', $sentence);
        if (! preg_match('/^doing (?:(?<shows>reveal your hand)(?: and |$))?(?:(?<verb>sacrifice|exile|return|put|tap|untap|choose|discard|reveal) (?<what>.+))?$/i', rtrim($sentence, '.'), $m) || ($m['shows'] ?? '') === '' && ! isset($m['verb'])) {
            return null;
        }
        $shows = ($m['shows'] ?? '') === '' ? [] : [['type' => 'reveal_hand', 'you' => true]];
        if (! isset($m['verb'])) {
            return $shows;
        }
        $verb = strtolower($m['verb']);
        // Chosen in the order they go there.
        $what = (string) preg_replace(
            ['/ in any order$/', '/^(?:all (?:of )?)?the cards (?:in|from) your hand\b/', '/^all cards in your hand\b/', '/^your (hand|graveyard)\b/', '/ and your graveyard$/', '/\byou control\b/', '/\byour\b/'],
            ['', 'all cards from your hand', 'all cards from your hand', 'all cards from your $1', '', 'they control', 'their'],
            $m['what']
        );
        $more = str_ends_with($m['what'], ' and your graveyard') && $verb === 'exile' ? [['type' => 'edict', 'do' => 'exile', 'zone' => 'graveyard', 'kind' => 'any', 'amount' => self::ANY_NUMBER, 'you' => true]] : [];
        if (preg_match('/\b(?:you|target|opponents?|players?)\b/', $what)) {
            return null;
        }
        $does = match (true) {
            // `Discard all the cards in your hand.`
            $verb === 'discard' && $what === 'all cards from their hand' => ['type' => 'discard', 'amount' => 0, 'all' => true],
            // `Discard any number of creature cards.`
            $verb === 'discard' && str_starts_with($what, 'any number of ') => ($many = self::howManyOfTheirs($what, true)) === null ? null : ['type' => 'edict', 'do' => 'discard', 'zone' => 'hand'] + $many,
            $verb === 'discard' => preg_match('/^all (.+)$/', $what, $n) && ($kind = self::kindOfTheirs($n[1], true)) !== null ? ['type' => 'edict', 'do' => 'discard', 'zone' => 'hand', 'kind' => $kind, 'amount' => self::ANY_NUMBER, 'you' => true] : null,
            // `Choose a card in your hand and discard the rest.`, `Choose up to seven cards in your hand, then shuffle the rest into your library.`
            $verb === 'choose' && preg_match('/^(.+) in their (hand|graveyard),? (?:and|then) (?:(discard)|(exile)|(shuffle)) the rest(?(5) into their library)$/', $what, $n) === 1 => ($kept = self::howManyOfTheirs($n[1], true)) === null || $n[3] !== '' && $n[2] !== 'hand' ? null
                : ['type' => 'edict', 'do' => $n[3] !== '' ? 'discard' : (($n[4] ?? '') !== '' ? 'exile' : 'library'), 'zone' => $n[2], 'rest' => 'any', 'you' => true] + $kept,
            // `Choose a permanent you control and return it to its owner's hand.`: the verbs as they are said of someone else.
            $verb === 'choose' => self::ownChoice('choose', (string) preg_replace('/ and (exile|sacrifice|return) (?=it\b|them\b)/', ' and $1s ', $what)),
            default => self::ownChoice($verb, (string) preg_replace('/ face down(?: SEEN)?$/', '', $what)),
        };
        if ($does === null) {
            return null;
        }
        if (preg_match('/ face down( SEEN)?$/', $what, $n)) {
            $does = $verb === 'exile' && isset($does['zone']) ? ['down' => isset($n[1]) ? 'seen' : true] + $does : null;
        }

        return $does === null ? null : [...$shows, ['you' => true] + $does, ...$more];
    }

    /**
     * What one phrase does.
     *
     * @param string $verb  Such as `sacrifice`.
     * @param string $words What follows it.
     *
     * @return array|null
     */
    private static function ownChoice(string $verb, string $words): ?array
    {
        // `Return half the creatures they control to their owner's hand.`, said to whoever casts it.
        if (str_contains($words, ' of YOUR choice')) {
            $picked = self::ownChoice($verb, str_replace(' of YOUR choice', '', $words));

            return $picked === null ? null : $picked + ['chooser' => 'you'];
        }
        $theirs = preg_match('/ (?:they|that player) controls?\b| of their choice\b/', $words) === 1;
        $text = (string) preg_replace('/ (?:they|that player) controls?\b| of their choice\b/', '', $words);
        if (str_ends_with($text, ' at random')) {
            // Nobody chooses these; see OwnChoices::ownChoiceOf().
            $picked = self::ownChoice($verb, substr($words, 0, -strlen(' at random')));

            return $picked === null || array_diff_key($picked, ['type' => true, 'do' => true, 'kind' => true, 'amount' => true, 'zone' => true]) !== [] ? null : $picked + ['random' => true];
        }
        if ($verb === 'choose') {
            // `chooses a creature they control and exiles it`
            if (preg_match('/^(.+) and (exile|sacrifice|return)s (?:it|them)( to (?:its|their) owner\'s hand)?$/', $text, $m)) {
                return ! $theirs ? null : self::ownChoice($m[2], "{$m[1]} they control".($m[3] ?? ''));
            }

            return ! $theirs ? null : self::keptOfTheirs($text);
        }
        if ($verb === 'blight') {
            // Blight N (Lorwyn Eclipsed): N -1/-1 counters on a creature they control.
            return ctype_digit($words) ? ['type' => 'edict', 'do' => 'blight', 'counters' => (int) $words, 'kind' => 'creature', 'amount' => 1] : null;
        }
        // `a card from their hand or a permanent they control`, `three permanents they control and/or cards from their hand`
        if ($verb === 'exile' && $theirs && preg_match('/^(?:(?<one>a) card from their hand or a permanent|(?<n>\w+) permanents and\/or cards from their hand)$/', $text, $m)) {
            return is_int($n = self::amount($m['one'] !== '' ? $m['one'] : $m['n'])) ? ['type' => 'edict', 'do' => 'exile', 'zone' => 'own', 'kind' => 'any', 'amount' => $n] : null;
        }
        // `all creature cards from their graveyard that weren't put there this way`
        $text = $verb === 'return' ? (string) preg_replace("/ from their graveyard that weren't put there this way(?= to )/", ' from their graveyard', $text, 1, $before) : $text;
        [$do, $zone, $how] = match (true) {
            $verb === 'sacrifice' => ['sacrifice', null, []],
            $verb === 'exile' && preg_match('/^(.+) from their (hand|graveyard)$/', $text, $m) === 1 => ['exile', $m[2], []],
            $verb === 'reveal' && preg_match('/^(any number of|a(?= card )) (?:other )?(.+) from their hand$/', $text, $m) === 1 => ['reveal', 'hand', []],
            $verb === 'return' && preg_match('/^(.+) from their graveyard to (?:(their hand)|the battlefield( tapped)?)$/', $text, $m) === 1 => [($m[2] ?? '') !== '' ? 'hand' : 'battlefield', 'graveyard', isset($m[3]) ? ['tapped' => true] : []],
            $verb === 'return' && preg_match('/^(.+) to (?:its|their) owners?\'s? hands?$/', $text, $m) === 1 => ['hand', null, []],
            $verb === 'put' && preg_match('/^(.+) from their (graveyard|hand) onto the battlefield( tapped)?$/', $text, $m) === 1 => ['battlefield', $m[2], isset($m[3]) ? ['tapped' => true] : []],
            $verb === 'put' && preg_match('/^(.+) from their (hand|graveyard) on (?:the )?(top|bottom) of their library$/', $text, $m) === 1 => [$m[3], $m[2], []],
            $verb === 'shuffle' && preg_match('/^(.+) from their (hand|graveyard) into their library$/', $text, $m) === 1 => ['library', $m[2], []],
            in_array($verb, ['exile', 'tap', 'untap'], true) => [$verb, null, []],
            default => [null, null, []],
        };
        if ($do === null || $zone === null && $verb !== 'sacrifice' && ! $theirs) {
            return null;
        }
        $what = self::howManyOfTheirs($do === 'reveal' ? "{$m[1]} {$m[2]}" : $m[1] ?? $text, $zone !== null);
        if (($before ?? 0) > 0 && isset($what['kind'])) {
            $what['kind'] .= '&not:now:buried';
        }

        return $what === null ? null : ['type' => 'edict', 'do' => $do] + ($zone === null ? [] : ['zone' => $zone]) + $how + $what;
    }

    /** `three permanents, then sacrifices the rest`, `any number of creatures with total power 4 or less, then sacrifices all other creatures`. */
    private static function keptOfTheirs(string $text): ?array
    {
        if (! preg_match('/^(?<what>[^.]+?)(?: from among the (?<from>[^,]+))?(?: with total power (?<total>\d+) or less)?(?:,? (?:then|and) sacrifices (?:the rest|all other (?<others>[^,]+))|\. Destroy all other (?<destroyed>[^,]+))$/', $text, $m)) {
            return null;
        }
        $kept = self::howManyOfTheirs($m['what'], false);
        $rest = match (true) {
            ($m['destroyed'] ?? '') !== '' => self::kindOfTheirs($m['destroyed'], false),
            ($m['others'] ?? '') !== '' => self::kindOfTheirs($m['others'], false),
            ($m['from'] ?? '') !== '' => self::kindOfTheirs($m['from'], false),
            // `one of each permanent type, and sacrifices the rest`: of what else, it has to say.
            str_ends_with($m['what'], ' of each permanent type') => 'permanent',
            default => $kept['kind'] ?? null,
        };

        return $kept === null || $rest === null || isset($kept['half']) || isset($kept['pick']) ? null
            : ['type' => 'edict', 'do' => isset($m['destroyed']) ? 'destroy' : 'sacrifice', 'rest' => $rest] + (($m['total'] ?? '') !== '' ? ['total' => (int) $m['total']] : []) + $kept;
    }

    /**
     * How many of what: `two lands`, `half the creatures, rounded up`, `a creature and a planeswalker`.
     *
     * @param string $text
     * @param bool   $cards Whether they are cards somewhere else than on the battlefield.
     *
     * @return array{kind?: string, kinds?: string[], amount: int, half?: string, upTo?: bool, pick?: string}|null
     */
    private static function howManyOfTheirs(string $text, bool $cards): ?array
    {
        if (preg_match('/^half the (.+), rounded (up|down)$/', $text, $m)) {
            return ($kind = self::kindOfTheirs($m[1], $cards)) === null ? null : ['kind' => $kind, 'amount' => 1, 'half' => $m[2]];
        }
        if (preg_match('/^(?:an?|the) (.+) with the (greatest|least) (power|toughness|mana value) among (.+)$/', $text, $m)) {
            $kind = self::kindOfTheirs($m[1], $cards);

            return $kind === null || self::kindOfTheirs($m[4], $cards) !== $kind ? null : ['kind' => $kind, 'amount' => 1, 'pick' => "{$m[2]} {$m[3]}"];
        }
        if (preg_match('/^(?:all|each) (other )?(.+)$/', $text, $m)) {
            return ($kind = self::kindOfTheirs($m[2], $cards)) === null || $m[1] !== '' && $cards ? null : ['kind' => ($m[1] === '' ? '' : 'other&').$kind, 'amount' => self::ANY_NUMBER];
        }
        if (preg_match('/^(any number of|up to \w+) (.+)$/', $text, $m)) {
            $n = $m[1] === 'any number of' ? self::ANY_NUMBER : self::amount(substr($m[1], 6));

            return ! is_int($n) || ($kind = self::kindOfTheirs($m[2], $cards)) === null ? null : ['kind' => $kind, 'amount' => $n, 'upTo' => true];
        }
        // `a number of lands they control equal to the number of lands controlled by the player who controls the fewest`
        if (preg_match('/^equally few (.+)$/', $text, $m)) {
            return ($kind = self::kindOfTheirs($m[1], $cards)) === null ? null : ['kind' => $kind, 'amount' => 1, 'evenly' => true];
        }
        if (preg_match('/^the chosen number of (.+)$/', $text, $m)) {
            return ($kind = self::kindOfTheirs($m[1], $cards)) === null ? null : ['kind' => $kind, 'amount' => '#X', 'xIs' => 'chosen_number'];
        }
        if ($text === 'a permanent of each permanent type') {
            return ['kinds' => ['artifact', 'battle', 'creature', 'enchantment', 'land', 'planeswalker'], 'amount' => 6];
        }
        // `an artifact, a creature, an enchantment, and a land`
        $each = preg_split('/,? and (?=an? )|, (?=an? )/', $text);
        if (count($each) > 1) {
            $kinds = array_map(fn (string $one) => preg_match('/^an? (.+)$/', $one, $m) ? self::kindOfTheirs($m[1], $cards) : null, $each);

            return in_array(null, $kinds, true) ? null : ['kinds' => $kinds, 'amount' => count($kinds)];
        }
        if (! preg_match('/^(\w+) (.+)$/', $text, $m) || ! is_int($n = self::amount($m[1])) || $n < 1 || ($kind = self::kindOfTheirs($m[2], $cards)) === null) {
            return null;
        }

        return ['kind' => $kind, 'amount' => $n];
    }

    /** What is chosen among, as a selector; for cards, as a search says it. */
    private static function kindOfTheirs(string $text, bool $cards): ?string
    {
        if ($cards && preg_match('/^cards?( not chosen this way)?$/', $text, $m)) {
            return isset($m[1]) ? 'not:now:chosen' : 'any';
        }
        // `a permanent of their choice that shares a card type with the sacrificed permanent`
        $read = ObjectText::read($text, str_contains($text, ' that shares ') || str_contains($text, ' with {X} '));
        // Who `it` is, nothing here can say.
        if ($read === null || ($read['noun'] === 'card') !== $cards || $read['noun'] === 'spell' || str_contains($read['selector'], '#event')) {
            return null;
        }

        return match ($read['rest']) {
            '' => $read['selector'],
            ' that are one or more colors', " that's one or more colors" => "{$read['selector']}&not:colorless",
            default => null,
        };
    }
}
