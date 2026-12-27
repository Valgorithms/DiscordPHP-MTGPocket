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
 * The amounts of {@see TextParser}: what `where X is …`, `equal to …` and
 * `for each …` count, in every wording that can hold one.
 *
 * {@see quantity()} reads the words into a count that
 * {@see Quantities::quantity()} works out:
 *
 *  - a number, and sums: `2 + Q`, `7 - Q`, `2 * Q`, `half_up Q`, `half_down Q`;
 *  - `board WHO {sel}`, `grave WHO {sel}`, `hand WHO`, `library WHO`, `named WHO grave`, `named WHO {sel}`: how many there are;
 *  - `did DEED {sel}`: how many of them the spell or ability has discarded, milled, … itself;
 *  - `most STAT WHO {sel}`, `various STAT WHO {sel}`: the greatest, and how many different ones;
 *  - `alike WHO {sel}`: how many of them at most share a creature type;
 *  - `WHICH STAT`: that of one object;
 *  - `happened …`, `gained`, `life`, `devotion WU`, `domain`, `party`, `counters WHICH oil` and the like.
 *
 * WHO is `you`, `opp`, `all` or a WHICH, for its controller or that player.
 * WHICH is `self`, `host` (what it is attached to), `target`, `prior` (the
 * target before), `that` (what a trigger is about) or `sacrificed` (as a cost).
 * STAT is `power`, `toughness`, `mv`, `colors`, `spent` (mana), `subtypes` or `name`.
 *
 * A sentence with an amount is read with a number in its place, so whatever
 * reads `Draw two cards` reads `Draw X cards, where X is …` too.
 *
 * @since 0.8.0
 */
trait AmountText
{
    /** The number read in place of X: one that no card has. */
    private const int STAND_IN = 97;

    private const array STATS = ['power' => 'power', 'toughness' => 'toughness', 'mana value' => 'mv', 'mana cost' => 'cost'];

    /** Amounts with no parts. */
    private const array QUANTITIES = [
        'your life total' => 'life',
        'your starting life total' => 'starting_life',
        'the highest life total among all players' => 'lives most all',
        'the highest life total among your opponents' => 'lives most opp',
        'the highest life total among players' => 'lives most all',
        'the life total of an opponent with the most life' => 'lives most opp',
        'the lowest life total among all players' => 'lives least all',
        'your speed' => 'speed',
        'the amount of life you gained this turn' => 'gained',
        'the amount of life you lost this way' => 'way lost_life you',
        "the amount of life you've gained this turn" => 'gained',
        'the amount of mana spent to cast CARDNAME' => 'self spent',
        // Scarlet Spider, Ben Reilly: the one its web-slinging took.
        'the mana value of the returned creature' => 'slung self',
        'the amount of mana spent to cast that spell' => 'its:spell spent',
        'the amount of mana spent to cast THAT' => 'that spent',
        // What a trigger is about; see aboutEvent().
        'the amount of damage dealt' => 'that_many',
        'the same value' => 'that_many',
        'THAT MANY' => 'that_many',
        'THAT EXCESS' => 'that_excess',
        // Of a trigger about several at once; see Game::crowded().
        'the size of that crowd' => 'crowd many #crowd',
        'the total power of that crowd' => 'crowd power #crowd',
        'the damage of that crowd' => 'crowd harm #harm',
        "the amassed Army's power" => 'most power did amassed {any}',
        "the amassed Army's toughness" => 'most toughness did amassed {any}',
        'the greatest number of creatures you control that have a creature type in common' => 'alike you {creature}',
        "the number of cards you've drawn this turn" => 'drawn you',
        'the number of cards your opponents have drawn this turn' => 'drawn opp',
        // Of numbers, chosen as it enters or by the sentence before; see ChoiceText.
        'the chosen number' => 'chosen_number',
    ];

    /** `the discarded card's mana value`: what a spell or ability did itself, as Game::happens() writes it down. */
    private const array DEEDS_DONE = ['taken' => 'taken', 'discovered' => 'discovered', 'drawn' => 'drew', 'discarded' => 'discarded', 'milled' => 'milled', 'revealed' => 'revealed', 'sacrificed' => 'sacrificed', 'destroyed' => 'left', 'returned' => 'back', 'removed' => 'uncountered', 'dealt damage' => 'hurt', 'tapped' => 'tapped', 'tucked' => 'tucked', 'put into a graveyard' => 'buried', 'put into graveyards' => 'buried', 'binned' => 'binned', 'phased out' => 'faded', 'shuffled into your library' => 'shuffled_in', 'put into your library' => 'tucked', 'put onto the battlefield' => 'entered', 'manifested' => 'entered'];

    /** What `the number of …` and `for each …` count, with no parts. The words are in either number. */
    private const array COUNTS = [
        'basic land types? among lands you control' => 'domain',
        'creatures? in your party' => 'party',
        'colors? of mana spent to cast (?:CARDNAME|it)' => 'self spent_colors',
        'mana spent to cast (?:CARDNAME|it)' => 'self spent',
        'colors? of mana spent to cast that spell' => 'its:spell spent_colors',
        'cards? you\'ve drawn this turn' => 'drawn you',
        'times? you(?:\'ve)? descended this turn' => 'happened you descended - {any}',
        'cards? (?:they|that player)(?:\'ve| have| has) drawn this turn' => 'drawn its:player',
        'cards? your opponents have drawn this turn' => 'drawn opp',
        'cards? looked at while scrying this way' => 'that_many',
        'Auras? you controlled that (?:was|were) attached to (?:it|CARDNAME)' => 'that_wore',
        'dilemmas? you\'ve faced this turn' => 'happened you dilemma - {any}',
        'cards? you\'ve cycled or discarded this turn' => 'happened you discarded - {any}',
        'opponents?(?: you have)?' => 'opponents',
        'players in the game' => 'opponents + 1',
        'times? (?:CARDNAME|it) was kicked' => 'kicked',
        'times? that spell was kicked' => 'that kicked',
        'times? a mode was chosen for that spell' => 'that modes',
        'times? CARDNAME has mutated' => 'mutated',
        'times? this ability has resolved this turn' => 'times resolved @',
        'colors that (?:creature|permanent) was' => 'its: colors',
        'colors of that (?:creature|permanent)' => 'its: colors',
        'colors the \w+ sacrificed this way was' => 'most colors did sacrificed {any}',
        'of its colors' => 'its: colors',
        '1 life your opponents have lost this turn' => 'lost opp',
        '1 life you\'ve lost this turn' => 'lost you',
        'of that spell\'s colors' => 'its:spell colors',
        'of THAT\'s colors' => 'that colors',
        'damage dealt to CARDNAME this turn' => 'self harmed',
        'attacking creatures?' => 'attacking',
        'cards? in each opponent\'s hand' => 'hand opp',
        // Two players: there is one opponent.
        'cards in the hand of the opponent with the most cards in hand' => 'hand opp',
        'cards in all players\' hands' => 'hand all',
        '1 life lost by all players this turn' => 'lost all',
        'differently named dungeons? you\'ve completed' => 'dungeons',
    ];

    /**
     * An amount in words, as a count.
     *
     * @param string $text
     *
     * @return string|null
     */
    public static function quantity(string $text): ?string
    {
        // `the number of Curses attached to them`: to the player it enchants.
        if (in_array($text, ['the number of Curses attached to them', 'the number of Curses attached to enchanted player'], true)) {
            return 'curses';
        }
        // It is counted when it resolves, or as near to it as makes no difference.
        $text = (string) preg_replace(['/\bone plus\b(?: the total(?= number of ))?/', '/ as (?:this ability resolves|you activate this ability|you cast CARDNAME)$/', '/ attached to (?:him|her|them)$/', '/^(?:his|her) (?=power$|toughness$|mana value$)/'], ['1 plus', '', ' attached to it', 'its '], $text);
        if (($much = self::amountDone($text) ?? self::amountByChance($text)) !== null) {
            return $much;
        }
        if (($apart = self::apart($text)) !== null) {
            return $apart;
        }
        if (isset(self::QUANTITIES[$text])) {
            return self::QUANTITIES[$text];
        }
        if (preg_match('/ spent (?:to|this way)\b/', $text) && ($spent = self::spentAmount($text)) !== null) {
            return $spent;
        }
        // Gaea's Liege: two counts, by whether it is attacking.
        if (preg_match('/^(.+) while CARDNAME is attacking and (.+) while it isn\'t$/', $text, $m)) {
            return ($one = self::quantity($m[1])) === null || ($other = self::quantity($m[2])) === null ? null : "{$one} when self {attacking} else {$other}";
        }
        if (preg_match('/^(.+) minus (\w+)$/', $text, $m) && is_int($n = self::amount($m[2]))) {
            return ($of = self::quantity($m[1])) === null || str_contains($of, ' + ') ? null : "{$of} - {$n}";
        }
        // `your starting life total minus your life total`
        if (preg_match('/^(.+) minus (.+)$/', $text, $m) && ($of = self::quantity($m[1])) !== null && ($less = self::quantity($m[2])) !== null && ! preg_match('/ [-+*] | less /', $of.$less)) {
            return "{$of} less {$less}";
        }
        if (preg_match('/^(half|a third of) (.+?),? rounded (up|down)$/', $text, $m)) {
            return ($of = self::quantity($m[2])) === null || str_contains($of, ' + ') ? null : ($m[1] === 'half' ? 'half' : 'third')."_{$m[3]} {$of}";
        }
        if (preg_match('/^(twice|three times) (.+)$/', $text, $m)) {
            return ($of = self::quantity($m[2])) === null || str_contains($of, ' + ') ? null : ($m[1] === 'twice' ? 2 : 3)." * {$of}";
        }
        if (preg_match('/^(\w+) (plus|minus) (.+)$/', $text, $m) && is_int($n = self::amount($m[1]))) {
            return ($of = $m[3] === 'X' ? 'x' : self::quantity($m[3])) === null || $m[2] === 'minus' && str_contains($of, ' + ') ? null : $n.($m[2] === 'plus' ? ' + ' : ' - ').$of;
        }
        if (str_contains($text, ' plus ')) {
            [$one, $other] = explode(' plus ', $text, 2);
            $other = is_int($n = self::amount($other)) ? (string) $n : $other;

            return ($one = self::quantity($one)) === null || ($other = ctype_digit($other) ? $other : self::quantity($other)) === null ? null : "{$one} + {$other}";
        }
        // `the number of black mana symbols in the mana costs of cards in your graveyard`
        if (preg_match('/^the number of (white|blue|black|red|green) mana symbols in the mana costs of cards in your graveyard$/', $text, $m)) {
            return 'pips grave '.self::colorLetter($m[1]);
        }
        // `the number of green mana symbols in the mana costs of cards revealed this way`
        if (preg_match('/^the number of (white|blue|black|red|green) mana symbols in the mana costs of cards revealed this way$/', $text, $m)) {
            return 'total pips_'.self::colorLetter($m[1]).' did revealed {any}';
        }
        // `the number of blue mana symbols in that spell's mana cost`
        if (preg_match('/^the number of (white|blue|black|red|green) mana symbols in (CARDNAME|THAT|that spell|the sacrificed \w+)\'s mana cost$/', $text, $m)) {
            return (['CARDNAME' => 'self', 'THAT' => 'that', 'that spell' => 'its:spell'][$m[2]] ?? 'sacrificed').' pips_'.self::colorLetter($m[1]);
        }
        if (preg_match('/^your Ring-bearer\'s (power|toughness)$/', $text, $m)) {
            return 'ring '.self::STATS[$m[1]];
        }
        if (preg_match('/^your devotion to (white|blue|black|red|green)(?: and (white|blue|black|red|green))?$/', $text, $m)) {
            return 'devotion '.implode('', array_map(self::colorLetter(...), array_slice($m, 1)));
        }
        if (preg_match('/^the greatest number of (.+) a player controls$/', $text, $m)) {
            return ($of = self::countOf("{$m[1]} you control")) === null || ! str_starts_with($of, 'board you ') ? null : 'mostly'.substr($of, 9);
        }
        if (preg_match('/^the (?:total )?number of (.+)$/', $text, $m)) {
            return self::numberOf($m[1]);
        }
        if (preg_match('/^the (?:total )?(?:amount of )?life (?:lost by )?(you|your opponents|that player|all players)(?: lost| have lost|\'ve lost)? this turn$/', $text, $m)) {
            return 'lost '.['you' => 'you', 'your opponents' => 'opp', 'that player' => 'its:player', 'all players' => 'all'][$m[1]];
        }
        if (preg_match('/^the (?:total )?(?:amount of )?damage (?:already )?dealt to (you|your opponents|that player)(?: so far)? this turn$/', $text, $m)) {
            return 'hurt '.['you' => 'you', 'your opponents' => 'opp', 'that player' => 'its:player'][$m[1]];
        }
        if (preg_match('/^the (?:total )?amount of noncombat damage dealt to (you|your opponents) this turn$/', $text, $m)) {
            return 'burned '.($m[1] === 'you' ? 'you' : 'opp');
        }
        if ($text === 'the greatest number of cards a player discarded this way') {
            return 'did_most discarded {any}';
        }
        // `the amount of damage dealt to it this turn`
        if (preg_match('/^the (?:total )?(?:amount of )?damage dealt to (it|CARDNAME) this turn$/', $text, $m)) {
            return ($m[1] === 'it' ? 'its:' : 'self').' harmed';
        }
        // `the discarded card's mana value`, `the toughness of the card returned this way`; the card sacrificed as a cost is said below.
        $deeds = implode('|', array_keys(self::DEEDS_DONE));
        if (preg_match("/^the (?<deed>{$deeds}) (?:card|creature|permanent|artifact)'s (?<stat>power|toughness|mana value)$/", $text, $m) && $m['deed'] !== 'sacrificed'
            || preg_match("/^the (?<stat>power|toughness|mana value) of the (?:card|creature|permanent|artifact) (?<deed>{$deeds}) this way$/", $text, $m)) {
            return 'most '.self::STATS[$m['stat']].' did '.self::DEEDS_DONE[$m['deed']].' {any}';
        }
        // `the greatest power among creature cards put into your graveyard this way`
        if (preg_match('/^the greatest (power|toughness|mana value) among (?:the )?(.+ this way)$/', $text, $m) && ($did = self::countOfDone($m[2])) !== null && str_starts_with($did, 'did ')) {
            return 'most '.self::STATS[$m[1]]." {$did}";
        }
        if ($text === 'the amount of unspent mana you have') {
            return 'pool any';
        }
        if (preg_match('/^the greatest power (?:and\/)?or toughness among (.+)$/', $text, $m)) {
            return ($among = self::countOf($m[1])) === null || ! str_starts_with($among, 'board ') ? null : 'most size '.substr($among, 6);
        }
        if (preg_match('/^the (?:greatest|highest) (power|toughness|mana value) among (.+)$/', $text, $m)) {
            return ($among = self::countOf($m[2])) === null || ! preg_match('/^(?:board|exile|grave|did) /', $among) ? null : 'most '.self::STATS[$m[1]].' '.(string) preg_replace('/^board /', '', $among);
        }
        if (preg_match('/^the (?:least|lowest) (power|toughness|mana value) among (.+)$/', $text, $m)) {
            return ($among = self::countOf($m[2])) === null || ! str_starts_with($among, 'board ') ? null : 'slightest '.self::STATS[$m[1]].' '.substr($among, 6);
        }
        if ($text === 'the difference between the powers of the creatures chosen this way') {
            return 'most power did chosen {any} less slightest power did chosen {any}';
        }
        // `its power`, of the one that was chosen; see ChosenText.
        if (preg_match('/^the total (power|toughness|mana value|toxic value) of the chosen creature$/', $text, $m)) {
            return 'total '.(self::STATS[$m[1]] ?? 'toxic').' did chosen {any}';
        }
        if (preg_match('/^the total (power|toughness|mana value) of (.+)$/', $text, $m)) {
            return ($among = self::countOf($m[2]) ?? self::countOfDone((string) preg_replace('/^the (\w+) (creatures|cards|permanents)$/', '$2 $1 this way', $m[2]))) === null || ! preg_match('/^(?:board|exile|grave|did) /', $among) ? null : 'total '.self::STATS[$m[1]].' '.(string) preg_replace('/^board /', '', $among);
        }
        // The one card in exile that is meant; see ExileText.
        if (preg_match("/^the exiled (?:card|creature|permanent)'s (power|toughness|mana value)$/", $text, $m) || preg_match('/^the (power|toughness|mana value) of the exiled (?:card|creature|permanent)$/', $text, $m)) {
            return 'total '.self::STATS[$m[1]].' exile one {any}';
        }
        if (preg_match('/^the (power|toughness|mana value) of (the sacrificed \w+|CARDNAME)$/', $text, $m)) {
            $text = "{$m[2]}'s {$m[1]}";
        }
        if (preg_match("/^(CARDNAME's|its|THAT's|PRIOR's|that (\w+)'s|the sacrificed \w+'s|(?:equipped|enchanted) creature's) (power|toughness|mana value)$/", $text, $m)) {
            return match (true) {
                $m[1] === "CARDNAME's" => 'self',
                $m[1] === "THAT's" => 'that',
                $m[1] === "PRIOR's" => 'prior',
                $m[1] === 'its', $m[2] !== '' => "its:{$m[2]}",
                str_starts_with($m[1], 'the sacrificed') => 'sacrificed',
                default => 'host',
            }.' '.self::STATS[$m[3]];
        }

        return null;
    }

    /** What follows `the number of` or `for each`. */
    private static function numberOf(string $text): ?string
    {
        if (preg_match('/ spent (?:to|this way)\b/', $text) && ($spent = self::spentAmount($text)) !== null) {
            return $spent;
        }
        foreach (self::COUNTS as $words => $count) {
            if (preg_match("/^{$words}$/", $text)) {
                return $count;
            }
        }
        // `for each Artificer you control and each Artificer card in your graveyard`
        if (str_contains($text, ' and each ')) {
            [$one, $other] = explode(' and each ', $text, 2);

            return ($one = self::numberOf($one)) === null || ($other = self::numberOf($other)) === null ? null : "{$one} + {$other}";
        }
        if (preg_match('/^(?:([+-]\d\/[+-]\d|[a-z]+) )?counters? on (CARDNAME|it)$/', $text, $m)) {
            return 'counters '.($m[2] === 'it' ? 'its:' : 'self').' '.($m[1] === '' ? 'any' : $m[1]);
        }
        // `for each unspent green mana you have`
        if (preg_match('/^unspent (?:(white|blue|black|red|green) )?mana you have$/', $text, $m)) {
            return 'pool '.(isset($m[1]) ? self::colorLetter($m[1]) : 'any');
        }
        // Two players: there is one opponent.
        if (preg_match('/^poison counters? (your opponents have|an opponent has|they have|that player has)$/', $text, $m)) {
            return 'poison '.(str_contains($m[1], 'opponent') ? 'opp' : 'its:player');
        }
        if (preg_match('/^(Auras?|Equipment|Auras? and Equipment) attached to (CARDNAME|it)$/', $text, $m)) {
            return 'attached '.($m[2] === 'it' ? 'its:' : 'self').' '.str_replace([' and ', 'Auras'], ['|', 'Aura'], $m[1]);
        }
        if (preg_match('/^(white|blue|black|red|green) mana symbols? in the mana costs? of permanents you control$/', $text, $m)) {
            return 'devotion '.self::colorLetter($m[1]);
        }
        // `for each +1/+1 counter you've put on creatures under your control this turn`
        if (preg_match('/^([+-]\d\/[+-]\d|[a-z]+) counters? you\'ve put on creatures under your control this turn$/', $text, $m)) {
            return "given {$m[1]}";
        }
        if (preg_match('/^(?:different )?kinds? of counters? (?:among|on) (.+)$/', $text, $m)) {
            $on = $m[1] === 'CARDNAME' ? 'not:other' : self::whichPermanents($m[1]);

            return $on === null ? null : "tallies {{$on}}";
        }
        // `the number of abilities from among flying, first strike, … and vigilance found among creatures you control`: each of them once.
        if (preg_match('/^abilities from among ([a-z][a-z, ]+),? and ([a-z ]+) found among (.+)$/', $text, $m)) {
            $on = self::whichPermanents($m[3]);

            return $on === null ? null : "abilities {{$on}} ".str_replace([', ', ' '], [',', '_'], rtrim($m[1], ',').", {$m[2]}");
        }
        if (preg_match('/^card types? among cards in (your graveyard|all graveyards|your opponents\' graveyards)$/', $text, $m)) {
            return 'cardtypes '.(['your graveyard' => 'you', 'all graveyards' => 'all'][$m[1]] ?? 'opp');
        }
        // Happily Ever After: on the battlefield and in the graveyard together.
        if ($text === 'card types among permanents you control and/or cards in your graveyard') {
            return 'cardtypes both {any}';
        }
        if (preg_match('/^card types? among (.*\bpermanents? you control)$/', $text, $m)) {
            return ($among = self::countOf($m[1])) === null || ! str_starts_with($among, 'board ') ? null : "cardtypes {$among}";
        }
        if (preg_match("/^card types? among spells you've cast this turn$/", $text)) {
            return 'cardtypes cast you';
        }
        // `the number of card types the discarded card has`
        if (preg_match('/^card types? the (discarded|revealed|milled|sacrificed) card has$/', $text, $m)) {
            return 'cardtypes did '.self::DEEDS_DONE[$m[1]].' {any}';
        }
        // `card type among cards discarded this way`
        if (preg_match('/^card types? among (?:the )?((?:milled |discarded )?cards?(?: .+ this way)?)$/', $text, $m) && ($done = self::countOfDone((string) preg_replace('/^(milled|discarded) (cards?)$/', '$2 $1 this way', $m[1]))) !== null) {
            return "cardtypes {$done}";
        }
        if (preg_match('/^card types? among (cards? exiled .+)$/', $text, $m)) {
            return ($among = self::exiledCards($m[1])) === null ? null : "cardtypes {$among}";
        }
        if (preg_match('/^(?:different (power|toughness|mana value|mana cost)s?|(colors?)) among (.+)$/', $text, $m) || preg_match('/^(?:differently named)()() (.+)$/', $text, $m)) {
            // `different mana values among cards in your hand`
            $among = $m[3] === 'cards in your hand' ? 'held you {any}' : self::countOf($m[3]);

            return $among === null || ! preg_match('/^(?:board|grave|exile|held) /', $among) ? null
                : 'various '.(self::STATS[$m[1]] ?? ($m[2] !== '' ? 'colors' : 'name'))." {$among}";
        }
        // Niv-Mizzet, Guildpact: what is of any other number of colors has no pair.
        if (preg_match('/^(?:different )?color pairs? among (.+?) that are exactly two colors$/', $text, $m)) {
            return ($among = self::countOf($m[1])) === null || ! str_starts_with($among, 'board ') ? null : "various pair {$among}";
        }
        if (preg_match("/^cards? in (your|their|that player's|your opponents'|that \w+'s controller's) (hand|library)s?$/", $text, $m)) {
            return "{$m[2]} ".match (true) {
                $m[1] === 'your' => 'you',
                $m[1] === "your opponents'" => 'opp',
                str_ends_with($m[1], "controller's") => 'its:',
                default => 'its:player',
            };
        }
        // Rampaging Soulrager: `unlocked doors among Rooms you control`; Central Elevator counts the names.
        if (preg_match('/^(different names among )?unlocked doors (?:among|of) (.+)$/', $text, $m)) {
            return ($among = self::countOf($m[2])) === null || ! str_starts_with($among, 'board ') ? null : 'doors '.($m[1] === '' ? 'all' : 'named')." {$among}";
        }
        // `creature types among non-Borg creatures you control`, `planeswalker types among planeswalkers you control`
        if (preg_match('/^(?:creature|planeswalker) types? among (.+)$/', $text, $m)) {
            return ($among = self::countOf($m[1])) === null || ! str_starts_with($among, 'board ') ? null : "various subtypes {$among}";
        }
        if (preg_match('/^(?:([+-]\d\/[+-]\d|[a-z]+) )?counters? (?:on|among) (.+)$/', $text, $m) && ($among = self::countOf($m[2])) !== null && str_starts_with($among, 'board ')) {
            return 'countered '.($m[1] === '' ? 'any' : $m[1]).' '.substr($among, 6);
        }
        // `for each graveyard with seven or more cards in it`
        if (preg_match('/^graveyards? with (\w+) or more cards in (?:it|them)$/', $text, $m) && is_int($n = self::amount($m[1]))) {
            return "full_graves {$n}";
        }
        // `You gain 1 life for each player.`: there are two.
        if ($text === 'player' || $text === 'players') {
            return '2';
        }
        // `for each opponent who lost life this turn`: there is one, of whom it is so or not.
        if (preg_match('/^opponents? who (.+)$/', $text, $m) && ($if = self::condition('an opponent '.(string) preg_replace(['/^(control|have)\b/', '/^haves\b/'], ['$1s', 'has'], $m[1]))) !== null && ! str_contains($if, '{') === ! str_contains($if, '}')) {
            return "met {$if}";
        }
        $count = self::countOfThoseWho($text) ?? self::countOfDone($text) ?? self::amountByChance($text) ?? self::countOf($text) ?? self::countOfHappened($text);
        // `for each legendary creature and planeswalker you control`: what is both is counted once.
        if ($count === null && preg_match('/^([\w ]*?(\w+)) and (\w+) you control$/', $text, $m) && ($one = self::countOf("{$m[1]} you control")) !== null && ($other = self::countOf("non{$m[2]} {$m[3]} you control")) !== null) {
            return "{$one} + {$other}";
        }

        return $count;
    }

    /** What a creature says of itself, for {@see bonusOfItsOwn()}. */
    private const array OF_ITS_OWN = [
        'of its colors' => 'self colors',
        'of its creature types' => 'self kinds',
        'point of bushido it has' => 'self bushido',
        'time it has attacked this turn' => 'self attacks',
        'white mana symbol in its mana cost' => 'self pips_W',
    ];

    /**
     * A bonus that is worked out for each creature that gets it, as `each`: `Each creature gets
     * +1/+1 for each other creature on the battlefield that shares a creature type with it.`
     *
     * @param string $line
     *
     * @return array|null
     */
    private static function bonusOfItsOwn(string $line): ?array
    {
        // `Enchanted creature gets +1/+1 for each other creature that shares a creature type with it.`, `… for each card in its controller's hand.`
        if (preg_match('/^(?:Enchanted|Equipped) creature gets ([+-]\d+)\/([+-]\d+) for each ((?!other (?!creature))[^.]+)\.$/', $line, $m)) {
            $theirs = (string) preg_replace(['/\bits controller controls\b/', '/\bin its controller\'s (?=hand|graveyard)/'], ['you control', 'in your '], $m[3]);
            // Any other count is the same for whatever wears it.
            $count = str_contains($line, 'CARDNAME') || $theirs === $m[3] && ! str_ends_with($theirs, ' with it') ? null : self::countOf((string) preg_replace('/ with it$/', ' with CARDNAME', $theirs))
                ?? self::quantity('the number of '.preg_replace('/\bcard(?= in )/', 'cards', $theirs));

            return $count === null || preg_match(self::LIVE, $count) ? null : ['power' => (int) $m[1], 'toughness' => (int) $m[2], 'keywords' => [], 'other' => false, 'attached' => true, 'each' => $count]
                + ($theirs === $m[3] ? [] : ['theirs' => true]);
        }
        if (! preg_match('/^(?:Chroma — )?(?<who>Each .+?) gets (?<much>[+-]\d+\/[+-]\d+) for each (?<each>[^.]+?)(?:, to a maximum of (?<most>\d+))?\.$/', $line, $m)) {
            return null;
        }
        $each = (string) preg_replace(['/\bat least one (?=[\w ]+ type with)/', '/ with (?:it|that creature)$/', '/ with the same name as that creature$/'], ['a ', ' with CARDNAME', ' with the same name as CARDNAME'], $m['each']);
        // `for each slime counter on it`
        $own = self::OF_ITS_OWN[$each] ?? (preg_match('/^([a-z]+|[+-]\d\/[+-]\d) counter on it$/', $each, $n) ? "counters self {$n[1]}" : null);
        $count = $own ?? self::countOf($each);
        if ($count === null || $own === null && ! str_starts_with($count, str_contains($m['who'], ' you control') ? 'board ' : 'board all ') || preg_match(self::LIVE, $count)) {
            return null;
        }
        $gets = self::alone("{$m['who']} gets {$m['much']}.", 'enchantment');

        return $gets->unsupported !== [] || count($gets->anthem) !== 1 ? null : $gets->anthem[0] + ['each' => $count] + (($m['most'] ?? '') === '' ? [] : ['most' => (int) $m['most']]);
    }

    /** `creatures you control`, `artifacts your opponents control`, `Goblins on the battlefield`, `land cards in all graveyards`. */
    private static function countOf(string $text): ?string
    {
        // How many a player chose to pay; see CostText::chosenNumber().
        if (preg_match('/^CHOSENX( plus one)?$/', $text, $m)) {
            return isset($m[1]) ? '1 + x' : 'x';
        }
        // `for each modified creature you controlled as you cast CARDNAME`
        if (preg_match('/^(.+) you controlled as you cast CARDNAME$/', $text, $m)) {
            return ($what = self::whatFits($m[1])) === null ? null : "as_cast {{$what}}";
        }
        // `for each creature it devoured`; see EnteringText.
        if (preg_match('/^(.+) (?:it|CARDNAME) devoured$/', $text, $m)) {
            return ($what = self::whatFits($m[1], false)) === null ? null : "devoured {{$what}}";
        }
        // `for each creature blocking it beyond the first`
        if (preg_match('/^(.+) beyond the first$/', $text, $m)) {
            return ($of = self::countOf($m[1])) === null || str_contains($of, ' + ') ? null : "{$of} - 1";
        }
        // `for each five counters removed this way`
        if (preg_match('/^(two|three|four|five|six|seven|eight|nine|ten) (.+)$/', $text, $m)) {
            // `for each five creature types among creatures you control`: counted as `for each creature type among …` is.
            $of = self::countOf($m[2]) ?? (str_contains($m[2], ' types among ') ? self::quantity("the number of {$m[2]}") : null);

            return $of === null || str_contains($of, ' + ') ? null : 'each_'.self::amount($m[1])." {$of}";
        }
        // `cards in your graveyard that have an Adventure`, `cards you own in exile and in your graveyard that …`
        $text = (string) preg_replace("/ that(?:'s| is) an instant card, a sorcery card, or a card that has an Adventure$/", ' that are instant cards, sorcery cards, and/or have an Adventure', $text);
        // `cards with cycling in your graveyard`
        $text = (string) preg_replace('/^(cards?)( with [\w ]+?)( in your graveyard)$/', '$1$3$2', $text);
        if (preg_match('/^(cards?) (you own in exile and )?in your graveyard( (?:that|with) .+)$/', $text, $m) && ($read = ObjectText::read($m[1].$m[3], true)) !== null && $read['rest'] === '' && ! preg_match(self::LIVE, $read['selector'])) {
            return ($m[2] === '' ? '' : "exile you {{$read['selector']}} + ")."grave you {{$read['selector']}}";
        }
        // `for each other creature on the battlefield with flying`
        $text = (string) preg_replace('/^(.+?)( on the battlefield)( (?:with(?:out)?|that) .+)$/', '$1$3$2', $text);
        // `permanent you control but don't own`
        if (preg_match("/^(.+? you control)(?: but| that you)? don't own$/", $text, $m)) {
            return ($all = self::countOf($m[1])) === null ? null : substr($all, 0, -1).'&not:owned}';
        }
        // `permanents you own that your opponents control`
        if (preg_match('/^(.+?) you own that (your opponents control)$/', $text, $m)) {
            return ($all = self::countOf("{$m[1]} {$m[2]}")) === null ? null : substr($all, 0, -1).'&owned}';
        }
        // `for each land on the battlefield with the same name as the exiled card` is not about what is in exile.
        if (str_contains($text, 'exile') && ! str_contains($text, ' with the same name as the exiled card')) {
            // `instant and sorcery cards you own in exile and in your graveyard`
            if (preg_match('/^(.+?) you own in exile and in your graveyard$/', $text, $m)) {
                return ($exiled = self::exiledCards("{$m[1]} you own in exile")) === null || ($buried = self::countOf("{$m[1]} in your graveyard")) === null ? null : "{$exiled} + {$buried}";
            }

            return self::exiledCards($text);
        }
        if (preg_match('/^(.+) on the battlefield named CARDNAME$/', $text, $m)) {
            return ($all = self::countOf("{$m[1]} on the battlefield")) === null ? null : (string) preg_replace('/^board/', 'named', $all);
        }
        // `permanents named Food Fight you control`, `cards named Sound the Call in each graveyard`
        if (preg_match('/^(.+?) named (?!CARDNAME\b)([A-Z][^"]+?)( you control| on the battlefield| in (?:your|each) graveyard| in all graveyards)$/', $text, $m)) {
            return ($all = self::countOf($m[1].$m[3])) === null || ! str_ends_with($all, '}') ? null : str_replace('{any&', '{', substr($all, 0, -1)."&named:{$m[2]}}");
        }
        if (preg_match('/^cards? named CARDNAME in (your graveyard|all graveyards|each graveyard)$/', $text, $m)) {
            return 'named '.($m[1] === 'your graveyard' ? 'you' : 'all').' grave';
        }
        // `land cards in your hand`
        if (preg_match('/^(.+) cards? in your hand$/', $text, $m)) {
            return ($what = self::whatFits(str_replace('and/or', 'or', $m[1]), false)) === null ? null : "held you {{$what}}";
        }
        if (preg_match("/^(other )?(?:(.+?) )?cards? in (your|its controller's|their|that player's|your opponents'|all|each) graveyards?$/", $text, $m)) {
            $what = $m[2] === '' ? 'any' : self::whatFits(str_replace('and/or', 'or', $m[2]), false);
            $what = $what === null || $m[1] === '' ? $what : ($what === 'any' ? 'other' : "{$what}&other");

            return $what === null ? null : 'grave '.(['your' => 'you', 'all' => 'all', 'each' => 'all', "your opponents'" => 'opp', "its controller's" => 'its:'][$m[3]] ?? 'its:player')." {{$what}}";
        }
        // `for each creature that crewed it this turn`
        if (preg_match('/^creatures? that (?:crewed|saddled) (?:it|CARDNAME) this turn$/', $text)) {
            return 'board all {creature&crewer:self}';
        }
        // `permanents you control that are creatures and/or Vehicles`
        $text = (string) preg_replace('/^permanents ((?:you|your opponents) control) that are (.+)$/', '$2 $1', $text);
        $named = (bool) preg_match('/^(.+?) you control named CARDNAME$/', $text, $m);
        $text = $named ? "{$m[1]} you control" : $text;
        // `attacking creatures you control`, `creatures you control with flying`: the controller stands before or after what else is said.
        $other = str_starts_with($text, 'other ');
        $text = $other ? substr($text, 6) : $text;
        $read = preg_match('/^permanents? (.+)$/', $text, $m) && ! preg_match('/^(?:with|of the chosen) /', $m[1]) ? ['selector' => 'permanent', 'noun' => '', 'rest' => " {$m[1]}"] : ObjectText::read($text, preg_match('/ of the chosen | shares? | the same name as (?:CARDNAME|the exiled card)\b/', $text) === 1);
        if ($read === null || $read['noun'] !== '') {
            return null;
        }
        // `… that shares a creature type with it`: only a trigger knows which one that is.
        if (str_contains($read['selector'], '_#event,')) {
            if (! str_contains($text, 'THAT')) {
                return null;
            }
            $read['selector'] = str_replace('_#event,', '_#that,', $read['selector']);
        }
        $who = [
            ' you control' => 'you', ' your opponents control' => 'opp', ' an opponent controls' => 'opp', ' on the battlefield' => 'all',
            ' they control' => 'its:player', ' that player controls' => 'its:player', ' its controller controls' => 'its:', " that creature's controller controls" => 'its:',
        ][$read['rest']] ?? null;
        // `attacking creatures`: those are on the battlefield.
        $who ??= $read['rest'] === '' && (preg_match('/^(?:tapped |untapped )?(?:attacking|blocking) /', $text) || str_contains($read['selector'], ',foes,') || str_contains($read['selector'], '&attacks:')) ? 'all' : null;

        return $who === null ? null : ($named ? 'named' : 'board')." {$who} {".($other ? 'other&' : '')."{$read['selector']}}";
    }

    /** What happened this turn; see Game::timesHappened(). */
    private static function countOfHappened(string $text): ?string
    {
        if (! str_ends_with($text, ' this turn')) {
            return null;
        }
        $other = str_starts_with($text, 'other ') ? 'other' : '-';
        $text = (string) preg_replace('/^other /', '', substr($text, 0, -10));
        // `for each other instant and sorcery spell you've cast before it this turn`; see Game::trigger().
        [$text, $other] = str_ends_with($text, ' cast before it') ? [substr($text, 0, -10), 'before:that'] : [$text, $other];
        [$who, $did, $own] = match (true) {
            (bool) preg_match('/^(?<what>.+) that entered(?: the battlefield)? under your control$/', $text, $m) => ['you', 'entered'],
            (bool) preg_match('/^(?<what>.+) that died under your control$/', $text, $m) => ['you', 'buried'],
            (bool) preg_match('/^(?<what>.+) that left the battlefield under your control$/', $text, $m) => ['you', 'left'],
            (bool) preg_match('/^(?<what>.+?) (?:that died|(?:that were )?put into (?:a graveyard|graveyards) from the battlefield)$/', $text, $m) => ['any', 'buried'],
            (bool) preg_match('/^(?<what>.+) that (?:was|were) exiled under your opponents\' control$/', $text, $m) => ['opp', 'expelled'],
            // Whose card it is, whoever controlled it.
            (bool) preg_match('/^(?<what>.+?) (?:that (?:was|were) )?put into your graveyard from the battlefield$/', $text, $m) => ['any', 'buried', 'owned'],
            (bool) preg_match('/^(?:(?<what>.+) )?cards? (?:that (?:was|were) )?put into your graveyard from anywhere$/', $text, $m) => ['you', 'binned'],
            (bool) preg_match('/^(?:(?<what>.+) )?cards? (?:that (?:was|were) )?put into your graveyard from your library$/', $text, $m) => ['you', 'sunk'],
            (bool) preg_match("/^(?<what>.+) you(?:'ve)? sacrificed$/", $text, $m) => ['you', 'sacrificed'],
            (bool) preg_match('/^(?<what>.+) sacrificed$/', $text, $m) => ['any', 'sacrificed'],
            (bool) preg_match('/^(?<what>.+) you attacked with$/', $text, $m) => ['you', 'attacked'],
            (bool) preg_match('/^(?<what>.+) that attacked$/', $text, $m) => ['any', 'attacked'],
            (bool) preg_match("/^(?:(?<what>.+) )?cards? you(?:'ve)? discarded$/", $text, $m) => ['you', 'discarded'],
            (bool) preg_match("/^(?:(?<what>.+) )?spells? you(?:'ve)? cast$/", $text, $m) => ['you', 'cast'],
            (bool) preg_match('/^(?:(?<what>.+) )?spells? cast$/', $text, $m) => ['any', 'cast'],
            default => [null, null],
        } + [2 => null];
        if ($who === null || ($what = ($m['what'] ?? '') === '' ? 'any' : self::whatFits($m['what'], ! in_array($did, ['binned', 'sunk', 'discarded', 'cast'], true))) === null || preg_match(self::LIVE, $what)) {
            return null;
        }

        return "happened {$who} {$did} {$other} {{$what}".($own === null ? '' : "&{$own}").'}';
    }

    private static function colorLetter(string $color): string
    {
        return ['white' => 'W', 'blue' => 'U', 'black' => 'B', 'red' => 'R', 'green' => 'G'][$color];
    }

    /**
     * Has a creature's power, its toughness or both count something. Each can count something else.
     *
     * @param array  $result
     * @param string $of
     * @param string $stat   What is said of it: `power is`, `toughness is` or `power and toughness are each`.
     * @param int    $more   How much more its toughness is.
     *
     * @return bool Whether nothing else is said of it already.
     */
    private static function countsFor(array &$result, string $of, string $stat, int $more = 0): bool
    {
        $counts = ['of' => $of, 'power' => $stat !== 'toughness is', 'toughness' => $stat !== 'power is'] + ($more > 0 ? ['more' => $more] : []);
        if (($before = $result['countsAs']) !== null) {
            if ($before['power'] && $counts['power'] || $before['toughness'] && $counts['toughness']) {
                return false;
            }
            [$power, $toughness] = $counts['power'] ? [$counts, $before] : [$before, $counts];
            $counts = ['of' => $power['of'], 'power' => true, 'toughness' => true, 'toughnessOf' => $toughness['of']];
        }
        $result['countsAs'] = $counts;

        return true;
    }

    /**
     * Whether a count may feed a bonus that lasts: one that asks for a power
     * or a keyword would have to wait for itself.
     *
     * @param string $count
     *
     * @return bool
     */
    private static function isSteady(string $count): bool
    {
        // The power of a card in a graveyard or in exile is what is printed on it.
        $live = (string) preg_replace('/\b(?:most|total|various) (?:power|toughness) (?=grave |exile )/', '', $count);

        return ! preg_match('/\b(?:power|toughness|size)\b|'.substr(self::FED_BACK, 1, -1).'/', str_replace('{', '&', $live)) && ! preg_match('/\b(?:that|target|prior|sacrificed|that_many)\b/', $count);
    }

    /** What a bonus with this count has to wait for: 1 for keywords, nothing if it can't be a bonus. A power would have to wait for itself. */
    private static function asksOf(string $count): array
    {
        return preg_match('/\b(?:that|target|prior|sacrificed|that_many)\b|[{&|:](?:pow_|tou_|bulky|square|grown)|\b(?:power|toughness|size)\b/', $count) === 1 ? [] : ['asks' => 1];
    }

    /**
     * The longest amount a text starts with, up to `, then …`, ` to …` or ` and …`.
     *
     * @param string                    $text
     * @param \Closure(string): ?string $read
     *
     * @return array{0: string, 1: string}|null The count, and what is left.
     */
    private static function amountUpTo(string $text, \Closure $read): ?array
    {
        if (($count = $read($text)) !== null) {
            return [$count, ''];
        }
        preg_match_all('/, then | to | and | if /', $text, $found, PREG_OFFSET_CAPTURE);
        foreach (array_reverse($found[0]) as [, $at]) {
            if (($count = $read(substr($text, 0, $at))) !== null) {
                return [$count, substr($text, $at)];
            }
        }

        return null;
    }

    /**
     * A sentence whose amount is counted as it resolves: `Draw X cards, where
     * X is …`, `You gain life equal to …`, `Create a … token for each …`.
     * What it does then holds `xIs`, the count to put for each X, or `times`,
     * how often to do it. See Game::settled().
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function countedEffects(string $sentence): ?array
    {
        $subject = function (string $count) use ($sentence): string {
            if (preg_match('/^(?:CARDNAME|[Ii]t) /', $sentence)) {
                $count = str_replace('its: ', 'self ', $count);
            }

            // `… deals damage equal to that card's power to target creature`: named before the target, so not the target.
            return preg_match("/ that \w+'s .*\btarget /", $sentence) ? str_replace('its:', 'earlier:', $count) : $count;
        };
        // `Counter target spell unless its controller pays {1} for each card in your hand.`
        $sentence = (string) preg_replace('/pays? \K\{1\} for each (.+)$/', '{X}, where X is the number of $1', $sentence);
        // `Create an X/Y black Zombie creature token, where X is that card's power and Y is that card's toughness.`
        if (preg_match('/^(.+ )X\/Y (.+ tokens?\b[^,]*, where X is )(.+) and Y is (.+)$/', $sentence, $m)) {
            [$one, $two] = array_map(fn (string $count) => self::countedEffects("{$m[1]}X/X {$m[2]}{$count}"), [$m[3], $m[4]]);
            if (($one[0]['token']['toughness'] ?? null) !== '$X' || ! is_string($two[0]['xIs'] ?? null)) {
                return null;
            }
            $one[0]['token']['toughness'] = '$Y';

            return [['yIs' => $two[0]['xIs']] + $one[0], ...array_slice($one, 1)];
        }
        if (preg_match('/^(.+?),? where X is (.+)$/', $sentence, $m)) {
            return ($found = self::amountUpTo($m[2], self::quantity(...))) === null ? null : self::withStandIn($m[1].$found[1], $subject($found[0]));
        }
        if (preg_match('/^(.+?) equal to (.+)$/', $sentence, $m) && ($found = self::amountUpTo($m[2], self::quantity(...))) !== null) {
            $does = match (true) {
                (bool) preg_match('/^(.+ deals?) damage( to .+)?$/', $m[1], $does) => "{$does[1]} X damage".($does[2] ?? ''),
                (bool) preg_match('/^(.*\b(?:gains?|loses?)) life$/i', $m[1], $does) => "{$does[1]} X life",
                (bool) preg_match('/^(.*\b(?:draws?|mills?|discards?)) cards$/i', $m[1], $does) => "{$does[1]} X cards",
                (bool) preg_match('/^(.+) a number of (.+)$/', $m[1], $does) => "{$does[1]} X {$does[2]}",
                (bool) preg_match('/^(.*\bget) an amount of \{E\}$/', $m[1], $does) => "{$does[1]} X {E}",
                default => null,
            };

            return $does === null ? null : self::withStandIn($does.$found[1], $subject($found[0]));
        }
        if (preg_match('/^(.+?) for each (.+)$/', $sentence, $m) && ($found = self::amountUpTo($m[2], self::numberOf(...))) !== null && ($found[1] === '' || str_starts_with($found[1], ', then '))) {
            $effects = self::sentenceEffects($m[1]);
            if (($effects[0]['type'] ?? null) === 'token' && ($effects[0]['counters'] ?? null) === 1 && $found[1] === '') {
                // `Create a … token, then put a +1/+1 counter on it for each …`: one token, with as many counters.
                return self::withStandIn((string) preg_replace('/ an? (\S+) counter on it$/', ' X $1 counters on it', $m[1]), $subject($found[0]));
            }
            $then = $found[1] === '' ? [] : self::sentenceEffects(substr($found[1], 7));
            // `Draw a card and gain 1 life for each …` would not say how much is counted.
            if ($effects === null || $then === null || count($effects) !== 1 || array_intersect_key($effects[0], ['xIs' => true, 'times' => true, 'per' => true]) !== []
                || ! (is_int($effects[0]['amount'] ?? null) || in_array($effects[0]['type'], ['token', 'copy_spell'], true) && ! isset($effects[0]['amount']) || self::isPlainPump($effects[0]))) {
                return null;
            }

            return [$effects[0] + ['times' => $subject($found[0])], ...$then];
        }

        return null;
    }

    private static function isPlainPump(array $effect): bool
    {
        return $effect['type'] === 'pump' && ! isset($effect['xPump']) && is_int($effect['power'] ?? null) && is_int($effect['toughness'] ?? null) && ($effect['power'] !== 0 || $effect['toughness'] !== 0);
    }

    /**
     * Reads a sentence with a number for its X, then puts the X back.
     *
     * @param string $sentence
     * @param string $count    What X is.
     *
     * @return array[]|null
     */
    private static function withStandIn(string $sentence, string $count): ?array
    {
        $read = (string) preg_replace(['/\ban X\//', '/(?<![A-Za-z])X(?![A-Za-z])/'], ['a X/', (string) self::STAND_IN], $sentence, -1, $wanted);
        if ($wanted === 0 || ($effects = self::sentenceEffects($read)) === null) {
            return null;
        }
        $found = 0;
        foreach ($effects as &$effect) {
            $here = 0;
            $effect = self::putBackX($effect, $here);
            // What it targets is chosen before the count is known.
            if ($effect === null || str_contains((string) ($effect['target'] ?? ''), '$X')) {
                return null;
            }
            if ($here > 0) {
                $effect['xIs'] = $count;
                $found += $here;
            }
        }
        unset($effect);

        // An X that is not found again was read as something else.
        return $found < preg_match_all('/(?<![A-Za-z])X(?![A-Za-z])/', $sentence) || preg_match('/(?<!\d)'.self::STAND_IN.'(?!\d)/', (string) json_encode($effects)) ? null : $effects;
    }

    /**
     * `#X` and `-#X` for a number, `$X` in a text; see Game::settled().
     *
     * @param array $effect
     * @param int   $found  Counts them.
     *
     * @return array|null Null when it already holds a count.
     */
    private static function putBackX(array $effect, int &$found): ?array
    {
        if (isset($effect['xIs']) || isset($effect['times']) || isset($effect['per'])) {
            return null;
        }
        array_walk_recursive($effect, function (&$value) use (&$found): void {
            if ($value === self::STAND_IN || $value === -self::STAND_IN) {
                $value = $value < 0 ? '-#X' : '#X';
                $found++;
            } elseif (is_string($value)) {
                $value = (string) preg_replace('/(?<![A-Za-z0-9-])'.self::STAND_IN.'(?![A-Za-z0-9-])|(?<=_)'.self::STAND_IN.'\b/', '\$X', $value, -1, $n);
                $found += $n;
            }
        });

        return $effect;
    }

    /**
     * Says whose power `its` and `that creature's` ask for, once all of a
     * text is read: the target's, the one's before, or the card's own.
     *
     * @param array[] $effects
     *
     * @return array[]|null Null when it cannot tell.
     */
    private static function pointed(array $effects): ?array
    {
        // What is paid for first is aimed at one target only.
        if (array_filter($effects, fn (array $effect) => count(array_keys(array_column($effect['then'] ?? [], 'type'), 'divided', true)) > 1) !== []) {
            return null;
        }
        if (($effects = self::sameX($effects)) === null) {
            return null;
        }
        $before = null;
        $finds = false;
        foreach ($effects as &$effect) {
            $own = $effect['target'] ?? null;
            foreach (['xIs', 'yIs', 'times'] as $key) {
                if (! isset($effect[$key]) || ! preg_match('/\b(?:its|(earlier)):(\w*)/', $effect[$key], $m)) {
                    continue;
                }
                $own = $m[1] === '' ? $own : null;
                $fits = fn (?string $target) => $target !== null && match ($m[2]) {
                    '' => ! self::isAboutPlayer($target),
                    'player' => ! str_contains($target, 'card') && ! in_array(ltrim($target, '?'), ['any', 'any_other'], true),
                    'card' => str_contains($target, 'card'),
                    'spell' => str_contains($target, 'spell'),
                    default => ! self::isAboutPlayer($target) && ! str_contains($target, 'spell'),
                };
                $which = match (true) {
                    // `Target player creates two Zombies, then target creature gets -1/-1 … for each Zombie that player controls.`
                    $m[2] === 'player' && $own !== null && ! self::isAboutPlayer($own) && in_array($before, ['player', 'opponent'], true) => 'prior',
                    // Both could be meant.
                    $fits($own) && $fits($before) => null,
                    $fits($own) => 'target',
                    $fits($before) => 'prior',
                    $m[2] === 'player' && ($effect['each'] ?? null) === 'opponent' => 'opp',
                    // `Search … for a card and exile it. You gain life equal to its mana value.`: that card's.
                    $m[2] === '' => $finds ? null : 'self',
                    default => null,
                };
                if ($which === null) {
                    return null;
                }
                $effect[$key] = str_replace($m[0], $which, $effect[$key]);
            }
            $finds = $finds || in_array($effect['type'], ['find', 'top'], true);
            $before = $effect['target'] ?? $before;
        }

        return $effects;
    }

    private static function isAboutPlayer(string $target): bool
    {
        return in_array(ltrim($target, '?'), ['any', 'any_other', 'player', 'opponent', 'player_or_planeswalker', 'permanent_or_player', 'player_or_battle', 'opponent_or_battle', 'opponent_or_theirs'], true);
    }

    /**
     * Whether effects, or those they lead to, count something of a sacrificed
     * permanent (or another one an ability must supply).
     *
     * @param array[] $effects
     * @param string  $which
     *
     * @return bool
     */
    private static function asksFor(array $effects, string $which): bool
    {
        return (bool) preg_match('/"(?:xIs|times)":"(?:[^"]* )?'.$which.' (?:power|toughness|mv|colors|kicked)|_#(?:[^"]*,)?'.$which.',(?:power|toughness|mv)/', (string) json_encode($effects));
    }

    /**
     * A trigger's text with what it is about named: `that creature's power`,
     * `that many`.
     *
     * @param string $event
     * @param string $text
     *
     * @return string
     */
    private static function aboutEvent(string $event, string $text): string
    {
        $text = (string) preg_replace('/^you mill /', 'mill ', self::aboutStack($event, $text));
        if (preg_match(self::ABOUT_ONE, $event) && ! preg_match('/\btarget (?!player\b|opponent\b)/', $text)) {
            $text = (string) preg_replace("/\\bthat (?:creature|permanent|artifact|enchantment|land|card|token)'s (power|toughness|mana value)\\b/", "THAT's \$1", $text);
            // `… put X +1/+1 counters on it, where X is its power.`: with nothing else named, "it" is the other one.
            if (! str_contains($text, 'CARDNAME')) {
                $text = (string) preg_replace('/(?<=where X is |equal to |the difference between )its (power|toughness|mana value)\b/', "THAT's \$1", $text);
            }
        }
        if (preg_match(self::ABOUT_ONE, $event) || preg_match(self::ABOUT_SPELL, $event)) {
            $text = (string) preg_replace('/\b(shares? (?:an?|no|at least one) (?:'.AlikeText::WHAT.')s? with) (?:it|that (?:spell|card|creature|permanent))\b/', '$1 THAT', $text);
            // `for each other attacking creature that shares a creature type with it`: other than that one.
            $text = (string) preg_replace('/\b(all|each) other ((?:[\w-]+ )+?that shares? [\w ]+? with )THAT\b/', '$1 $2THE OTHER THAT', $text);
        }
        if (preg_match('/dies/', $event)) {
            $text = (string) preg_replace('/\bthe (power|toughness|mana value) of the creature that died\b/', "THAT's $1", $text);
        }
        if (preg_match(self::ABOUT_SPELL, $event) && ! str_contains($text, 'target spell')) {
            $text = (string) preg_replace(["/(?<!\w)((?:mana|\{[WUBRGCS]\})(?: (?:from|of) [a-z ]+?)?(?: (?:was|were|wasn't))? spent to cast )(?:that spell|it)\b/i", '/\b(the amount of mana spent to cast )(?:that spell|it)( (?:was|is) (?:less|greater) than )/'], ['$1THAT', '$1THAT$2'], $text);
            $text = (string) preg_replace("/\\b(mana symbols in )that spell's(?= mana cost\\b)/", "$1THAT's", $text);
            // `If eight or more mana was spent to cast that spell, … it deals that much damage to each opponent.`
            $text = (string) preg_replace('/(\bIf \w+ or more mana was spent to cast THAT, [^.]*\bdeals )that much damage( to [^.,]+)/', '$1damage$2 equal to the amount of mana spent to cast THAT', $text);
            // `…, if no mana was spent to cast it, counter that spell`: asked as it resolves, of what cannot change.
            $text = str_starts_with($text, 'if ') && preg_match('/^if [^.]*? spent to cast THAT(?: (?:was|is) (?:less|greater) than [^,]+)?, /', $text) ? ucfirst($text) : $text;
            $text = (string) preg_replace('/(\bthat spell\b[^.]*, where X is )its(?= mana value)/', "$1that spell's", $text);
            $text = str_replace(["that spell's mana value", "for each of that spell's colors", "where X is the spell's mana value", 'mana spent to cast that spell'], ["THAT's mana value", "for each of THAT's colors", "where X is THAT's mana value", 'mana spent to cast THAT'], $text);
        }
        // `add that much {R}. Until end of turn, you don't lose this mana …`: the amount is in the first of them.
        [$text, $after] = preg_match('/^(.+\.)( Until end of turn, you don\'t lose this mana as steps and phases end\.)$/', $text, $m) ? [$m[1], $m[2]] : [$text, ''];
        if (in_array($event, self::ABOUT_AMOUNT, true)) {
            $text = (string) preg_replace('/\bwhere X is the amount of (?:damage (?:it|CARDNAME|those creatures) dealt to that player|life you gained|life (?:you|that player|they) lost)(?=[.,]|$)/', 'where X is THAT MANY', $text);
        }
        // `you may pay {X}. If you do, draw X cards. X can't be greater than the amount of life you gained.`
        $text = in_array($event, self::ABOUT_AMOUNT, true) ? (string) preg_replace('/(?<= X can\'t be greater than )the amount of life you gained(?=\.|$)/', 'THAT MANY', $text) : $text;
        // `draw that many cards. You lose that much life.`: as much both times.
        if (in_array($event, self::ABOUT_AMOUNT, true) && preg_match('/^(draw) that many cards\. You lose that much life\.?$/', $text, $m)) {
            return "{$m[1]} X cards, where X is THAT MANY. You lose X life, where X is THAT MANY.";
        }
        if (in_array($event, self::ABOUT_AMOUNT, true) && preg_match('/^([^."]*)\bthat (?:many|much)\b((?:(?!\bthat (?:many|much)\b)[^."])*?)(?: and |\. )([^."]*)\bthat (?:many|much)\b((?:(?!\bthat (?:many|much)\b)[^."])*)\.?$/', $text, $m) && ! preg_match('/\bX\b/', $text)) {
            return "{$m[1]}X{$m[2]}, where X is THAT MANY. ".ucfirst($m[3])."X{$m[4]}, where X is THAT MANY.".$after;
        }
        if (in_array($event, self::ABOUT_AMOUNT, true) && preg_match_all('/\bthat (?:many|much)\b/', $text) === 1 && substr_count(rtrim($text, '.'), '.') === 0 && ! str_contains($text, 'where X')) {
            $text = preg_replace('/\bthat (?:many|much)\b/', 'X', rtrim($text, '.')).', where X is THAT MANY'.($after === '' ? '' : '.');
        } elseif (in_array($event, self::ABOUT_AMOUNT, true) && preg_match_all('/\bthat (?:many|much)\b/', $text) === 1 && ! preg_match('/"[^"]*\bthat (?:many|much)\b|\bX\b|\bthat many cards from the top\b/', $text)) {
            // `mill that many cards. You may put …`: said in the sentence it is in.
            $text = (string) preg_replace('/^([^.]*)\bthat (?:many|much)\b([^.]*)\. /', '$1X$2, where X is THAT MANY. ', $text);
        }

        return $text.$after;
    }

    /** Events whose context is another object; see Game::trigger(). */
    private const string ABOUT_ONE = '/^(?:one:(?!cast|activated)\w+|yours_targeted_by_opponent|creature_(?:enters_other|attacks|attacks_other|attacks_alone|blocks|becomes_blocked|combat_damage|combat_damage_other|dies_other|dies_any|becomes_tapped)|any_creature_attacks|attached_\w+|permanent_(?:becomes_untapped|enters_yours|enters_any|enters_opponent|turned_face_up|leaves_yours|to_graveyard_yours|to_graveyard_any)|any_creature_enters|opponent_creature_enters|opponent_creature_attacks|subtype_enters|attached_\w+|enchanted_dies|damaged_dies|counters?_put|(?:you|opponent|player)_sacrifices?|artifact_to_graveyard(?:_any)?)$/';

    /** Events that are the casting of a spell. */
    private const string ABOUT_SPELL = '/^(?:one:cast|cast_(?!self|targets)\w+|first_spell|second_spell|you_cast_kind|opponent_cast_kind|any_cast|any_cast_kind|opponent_cast|heroic_any|cast_targets_opponent_creature)$/';

    /** Events that are about a number; see Game::$eventAmount. */
    private const array ABOUT_AMOUNT = ['one:shed', 'you_attack', 'you_attack_kind', 'did:gained', 'did:energized', 'did:discovered', 'did:countered', 'did:lost', 'did:paid', 'did:discarded', 'one:counted', 'did:hurt', 'one:hurt', 'one:hit', 'gain_life', 'first_gain_life', 'opponent_gains_life', 'you_lose_life', 'you_lose_life_your_turn', 'opponent_loses_life', 'opponent_loses_life_your_turn', 'you_discard_batch', 'you_create_tokens', 'counters_put', 'opponent_source_damages_you',
        'dealt_damage', 'deals_damage', 'opponent_dealt_damage', 'opponent_dealt_noncombat_damage', 'your_source_noncombat_damages_opponent', 'you_dealt_damage', 'combat_damage', 'attached_combat_damage', 'creature_combat_damage', 'creature_combat_damage_other'];

    /**
     * A permanent's lasting bonus or entering counters that count something,
     * for the lines nothing else reads: `CARDNAME gets +1/+1 for each …`,
     * `CARDNAME's power is equal to …`, `CARDNAME enters with …`.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function counting(string $line, array &$result): bool
    {
        $line = (string) preg_replace(['/^(?:'.self::ABILITY_WORDS.') — /u', '/\.$/'], '', $line);
        $itself = fn (?string $count) => $count === null || preg_match('/\bits:\w/', $count) ? null : str_replace('its:', 'self', $count);
        if (str_contains($line, '. ')) {
            return false;
        }
        if (preg_match('/^CARDNAME enters with (.+)$/', $line, $m)) {
            [$n, $kind, $count] = match (true) {
                (bool) preg_match('/^(\w+)(?: additional)? (\+1\/\+1|-1\/-1|[a-z]+) counters? on it for each (.+)$/', $m[1], $c) => [self::amount($c[1]), $c[2], self::numberOf($c[3])],
                (bool) preg_match('/^X(?: additional)? (\+1\/\+1|-1\/-1|[a-z]+) counters on it, where X is (.+)$/', $m[1], $c) => [1, $c[1], self::quantity($c[2])],
                (bool) preg_match('/^a number of(?: additional)? (\+1\/\+1|-1\/-1|[a-z]+) counters on it equal to (.+)$/', $m[1], $c) => [1, $c[1], self::quantity($c[2])],
                // `a +1/+1 counter on it plus an additional +1/+1 counter on it for each other creature you control`
                (bool) preg_match('/^an? (\+1\/\+1) counter on it plus an additional \1 counter on it for each (.+)$/', $m[1], $c) => [1, $c[1], ($each = self::numberOf($c[2])) === null ? null : "1 + {$each}"],
                default => [null, '', null],
            };
            $count = $itself($count);
            if (! is_int($n) || $count === null || $kind === '+1/+1' && $result['counters'] !== 0 || $kind === '-1/-1' || isset($result['otherCounters'][$kind]) || preg_match('/\b(?:that|sacrificed|counters)\b/', $count) || $n > 1 && str_contains($count, ' + ')) {
                return false;
            }
            $count = 'per:'.($n > 1 ? "{$n} * " : '').$count;
            if ($kind === '+1/+1') {
                $result['counters'] = $count;
            } else {
                $result['otherCounters'][$kind] = $count;
            }

            return true;
        }
        // Tarmogoyf: `CARDNAME's power is equal to … and its toughness is equal to that number plus 1.`
        if (preg_match("/^CARDNAME's (power and toughness are each|power is|toughness is) equal to (.+?)( and its toughness is equal to that number plus 1)?$/", $line, $m)
            && ($count = $itself(self::quantity($m[2]))) !== null && self::isSteady($count)) {
            return self::countsFor($result, $count, isset($m[3]) ? 'power and toughness are each' : $m[1], isset($m[3]) ? 1 : 0);
        }
        if (preg_match('/^CARDNAME gets ([+-]\d+)\/([+-]\d+) for each (.+)$/', $line, $m) && ($count = $itself(self::numberOf($m[3]))) !== null) {
            // `for each other creature you control with flying`: the others' keywords and powers first; see Combat::givenTo().
            if (! self::isSteady($count)) {
                if (($asks = self::asksOf($count)) === []) {
                    return false;
                }
                $result['anthem'][] = ['power' => (int) $m[1], 'toughness' => (int) $m[2], 'keywords' => [], 'other' => false, 'self' => true, 'if' => 'always', 'per' => $count] + $asks;

                return true;
            }
            $result['keywords'][] = "gets {$m[1]}/{$m[2]} for each {$count}";

            return true;
        }
        if (preg_match('/^CARDNAME gets ([+-])(X|0)\/([+-])(X|0), where X is (.+)$/', $line, $m) && ($count = $itself(self::quantity($m[5]))) !== null && self::isSteady($count)) {
            $result['keywords'][] = 'gets '.$m[1].($m[2] === 'X' ? 1 : 0).'/'.$m[3].($m[4] === 'X' ? 1 : 0)." for each {$count}";

            return true;
        }
        // `… have trample and haste and get +2/+2 for each …`: the bonus first.
        $line = (string) preg_replace('/^([^."]+?) have ([^."]+?) and get ([+-]\d+\/[+-]\d+ for each [^."]+)$/', '$1 get $3 and have $2', $line);
        // `Other Elf creatures you control get +1/+1 for each +1/+1 counter on CARDNAME.`: the bonus itself is read as any other.
        if (preg_match('/^(.+ get [+-](?:\d+|X)\/[+-](?:\d+|X))(, where X is | for each )(.+?)( and have [^.]+)?$/', $line, $m)) {
            $x = $m[2] !== ' for each ';
            $count = $itself($x ? self::quantity($m[3]) : self::numberOf($m[3]));
            $asks = $count === null || self::isSteady($count) ? [] : self::asksOf($count);
            if ($count === null || $asks === [] && ! self::isSteady($count) || $x !== (bool) preg_match('/[+-]X/', $m[1])) {
                return false;
            }
            $before = count($result['anthem']);
            if (! self::anthem((string) preg_replace('/(?<=[+-])X/', '1', $m[1]).($m[4] ?? '').'.', $result) || count($result['anthem']) !== $before + 1) {
                return false;
            }
            $result['anthem'][$before]['per'] = $count;
            if ($asks !== []) {
                $result['anthem'][$before]['asks'] = max($asks['asks'], $result['anthem'][$before]['asks'] ?? 0);
            }

            return true;
        }
        if (preg_match('/^(?:This spell|CARDNAME) costs \{(\d+|X)\} less to cast(?: for each |, where X is )(.+)$/', $line, $m)
            && ($count = $itself($m[1] === 'X' ? self::quantity($m[2]) : self::numberOf($m[2]))) !== null && ! preg_match('/\b(?:self|counters|kicked)\b/', $count)) {
            $result['keywords'][] = 'costs '.($m[1] === 'X' ? 1 : $m[1])." less for each {$count}";

            return true;
        }

        return false;
    }

    /**
     * `Equipped (Enchanted) creature gets +1/+1 for each …`, with what else it has.
     *
     * @param string $line
     *
     * @return array{perPower: int, perToughness: int, per: string, keywords: string[]}|null
     */
    private static function attachedCount(string $line): ?array
    {
        $line = rtrim($line, '.');
        if (! preg_match('/^(?:Equipped|Enchanted) creature gets ([+-])(\d+|X)\/([+-])(\d+|X)(?: for each |, where X is )(.+?)(?: and has (.+))?$/', $line, $m)) {
            return null;
        }
        $x = $m[2] === 'X' || $m[4] === 'X';
        $count = $x ? self::quantity($m[5]) : self::numberOf($m[5]);
        $keywords = self::keywordList($m[6] ?? '');
        $count = $count === null || preg_match('/\bits:\w/', $count) ? null : str_replace('its:', 'host', $count);
        if ($count === null || $keywords === null || ! self::isSteady($count) || $x !== str_contains($line, 'where X is')) {
            return null;
        }
        $each = fn (string $sign, string $n) => ($sign === '-' ? -1 : 1) * ($n === 'X' ? 1 : (int) $n);

        return ['perPower' => $each($m[1], $m[2]), 'perToughness' => $each($m[3], $m[4]), 'per' => $count, 'keywords' => $keywords];
    }
}
