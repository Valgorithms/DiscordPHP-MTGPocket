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
 * Reads a condition, such as `you control two or more artifacts`, `another
 * creature died this turn` or `you have the city's blessing`, for
 * Game::conditionMet(). Every wording that can hold a condition reads it here:
 * `if …`, `as long as …`, `unless …` and `Activate only if …`.
 *
 * A condition is a word and what it needs, or several joined by ` AND ` or
 * ` OR `, each of which may start with `NOT `. Objects in it are a selector in
 * braces; see {@see ObjectText}.
 *
 * @since 0.8.0
 */
trait ConditionText
{
    /** Conditions about the object a sentence calls `it`, which only a static ability of that object can mean itself by. */
    private const array ABOUT_IT = ['untapped', 'tapped', 'attacking', 'has_counter', 'enchanted', 'equipped'];

    /** What a number of things is asked for with; see {@see many()}. */
    private const string MANY = '(?<many>an?|another|no|no other|(?:at least |exactly )?\w+(?: or (?:more|fewer))?(?: other)?) ';

    /** When an ability may be activated: `Activate only during your turn.` */
    private const array ACTIVATION_WINDOWS = [
        'during your turn' => 'your_turn',
        "during an opponent's turn" => 'opponent_turn',
        'during combat' => 'combat',
        'before blockers are declared' => 'before_blockers',
        'during your upkeep' => 'your_upkeep',
        'during any upkeep step' => 'upkeep',
        "during an opponent's upkeep" => 'upkeep AND opponent_turn',
        'during your end step' => 'step end AND your_turn',
        'during combat on your turn' => 'combat AND your_turn',
        "during combat on an opponent's turn" => 'combat AND opponent_turn',
        'during combat before blockers are declared' => 'step combat attackers',
        'during combat on your turn before blockers are declared' => 'step combat attackers AND your_turn',
        'during combat after blockers are declared' => 'step blockers first_strike damage end_combat',
        'during the declare attackers step' => 'step attackers',
        'during your declare attackers step' => 'step attackers AND your_turn',
        'during the declare blockers step' => 'step blockers',
        'during the end of combat step' => 'step end_combat',
        "during the declare blockers step on an opponent's turn" => 'step blockers AND opponent_turn',
        'before attackers are declared' => 'step untap upkeep draw main1 combat',
        "during an opponent's turn, before attackers are declared" => 'step untap upkeep draw main1 combat AND opponent_turn',
        'before the combat damage step' => 'step untap upkeep draw main1 combat attackers blockers',
        'after combat' => 'step main2 end cleanup',
        // Two players: whoever is attacked is attacked by the other.
        "if you've been attacked this step" => 'counts 1 board opp {attacking}',
    ];

    /**
     * Whole conditions without a number or a description.
     */
    private const array CONDITIONS = [
        "you have the city's blessing" => 'blessed',
        'you have an enduring story' => 'storied',
        'there are no cards in your library' => 'library_le 0',
        'CARDNAME was cast' => 'cast_it',
        'CARDNAME is saddled' => 'self {kw:saddled}',
        'you don\'t own CARDNAME' => 'self {not:owned}',
        'an opponent controls CARDNAME' => 'self {not:you}',
        "CARDNAME isn't saddled" => 'NOT self {kw:saddled}',
        'CARDNAME is your Ring-bearer' => 'ring_bearer',
        'you control a Ring-bearer' => 'has_ring_bearer',
        "you don't control a Ring-bearer" => 'NOT has_ring_bearer',
        "CARDNAME hasn't dealt damage yet" => 'NOT dealt any',
        "CARDNAME hasn't dealt combat damage yet" => 'NOT dealt combat',
        'enchanted creature is attacking alone' => 'worn {attacking} AND NOT counts 2 board all {attacking}',
        'equipped creature didn\'t deal combat damage to a creature this turn' => 'NOT worn {did:mauler}',
        'equipped creature is attacking alone' => 'worn {attacking} AND NOT counts 2 board all {attacking}',
        'you have max speed' => 'speed 4',
        "you're the monarch" => 'monarch you',
        "you're not the monarch" => 'NOT monarch you',
        'an opponent is the monarch' => 'monarch opp',
        'there is no monarch' => 'monarch none',
        'you have the initiative' => 'initiative you',
        "it's the first combat phase of the turn" => 'first_combat',
        'this is the first combat phase of the turn' => 'first_combat',
        "it's the first combat phase of your turn" => 'first_combat AND your_turn',
        "it's your main phase" => 'main_phase',
        "it isn't your main phase" => 'NOT main_phase',
        "it's your end step" => 'step end AND your_turn',
        "it's your combat phase" => 'combat AND your_turn',
        "it's the first end step of the turn" => 'first_end',
        "it's an extra turn" => 'extra_turn',
        'an opponent has the initiative' => 'initiative opp',
        // Two players: whoever attacks attacks the other.
        "you or a player you're attacking has the initiative" => 'initiative you OR initiative opp',
        "you've completed a dungeon" => 'counts 1 dungeons',
        "you haven't completed a dungeon" => 'NOT counts 1 dungeons',
        'you control fewer creatures than each opponent' => 'creatures_behind',
        "you haven't cast a spell this turn" => 'NOT spells_cast 1',
        "CARDNAME is the first spell you've cast this game" => 'NOT cast_this_game',
        'a creature is attacking you' => 'counts 1 board opp {attacking}',
        'you have a card in hand' => 'hand_ge 1',
        'a player has no cards in hand' => 'any_hand_le 0',
        "CARDNAME didn't attack this turn" => 'NOT self {did:attacked}',
        'CARDNAME attacked an opponent this turn' => 'self {did:attacked_player}',
        "CARDNAME hasn't been exerted this turn" => 'NOT self {did:exerted}',
        'you have more cards in hand than each opponent' => 'hand_lead',
        'an opponent has more cards in hand than you' => 'hand_behind',
        'your life total is greater than or equal to your starting life total' => 'life_over 0',
        'your library has no cards in it' => 'NOT counts 1 library you',
        'your life total is less than or equal to half your starting life total' => 'low_life you 0',
        'your life total is less than half your starting life total' => 'low_life you 1',
        "an opponent's life total is less than half their starting life total" => 'low_life opp 1',
        "a player's life total is less than or equal to half their starting life total" => 'low_life all 0',
        'defending player has more cards in hand than you' => 'hand_behind',
        'defending player is poisoned' => 'opp_poison 1',
        'an opponent is poisoned' => 'opp_poison 1',
        'you lost life this turn' => 'lost_life',
        'you gained or lost life this turn' => 'gained 1 OR lost_life',
        'you gained and lost life this turn' => 'gained 1 AND lost_life',
        'an opponent was dealt damage this turn' => 'opp_damaged',
        'an opponent has been dealt damage this turn' => 'opp_damaged',
        'an opponent cast a spell this turn' => 'happened opp cast - 1 {any}',
        'an opponent has cast a spell this turn' => 'happened opp cast - 1 {any}',
        "you didn't cast a spell this turn" => 'NOT spells_cast 1',
        "you didn't attack with a creature this turn" => 'NOT attacked',
        "you didn't lose life this turn" => 'NOT lost_life',
        "CARDNAME wasn't kicked" => 'NOT was_kicked',
        // After a clash.
        'you win' => 'won_clash',
        'you won' => 'won_clash',
        "it's your first turn of the game" => 'your_turn AND NOT turns_begun 2',
        "it's your first, second, or third turn of the game" => 'your_turn AND NOT turns_begun 4',
        "you haven't cast a spell from your hand this turn" => 'NOT happened you cast_hand - 1 {any}',
        'you faced a dilemma this turn' => 'happened you dilemma - 1 {any}',
        'you descended this turn' => 'happened you descended - 1 {any}',
        'you control the creature with the greatest power or tied for the greatest power' => 'greatest power',
        'you control a creature with the greatest power among creatures on the battlefield' => 'greatest power',
        'you control each creature on the battlefield with the greatest power' => 'counts 1 most power you {creature} less most power opp {creature}',
        'you control a creature with the greatest toughness among creatures on the battlefield' => 'greatest toughness',
        'you control the creature with the greatest toughness or tied for the greatest toughness' => 'greatest toughness',
        'you control a creature with a +1/+1 counter on it' => 'controls {creature&counter:+1/+1}',
        'CARDNAME entered this turn' => 'entered_self',
        "CARDNAME didn't enter the battlefield this turn" => 'NOT entered_self',
        'CARDNAME is attacking alone' => 'attacking_alone',
        'CARDNAME is renowned' => 'renowned',
        'CARDNAME is monstrous' => 'monstrous',
        'you have a full party' => 'full_party',
        "you're the defending player" => 'not_your_turn',
        'no mana was spent to cast CARDNAME' => 'spent_none',
        // Silumgar Scavenger.
        'CARDNAME exploited that creature' => 'that {exploited}',
        // Satoru, the Infiltrator: of what the event is about, together.
        'no mana was spent to cast that crowd' => 'NOT counts 1 crowd spent #crowd',
        'a nonland permanent left the battlefield this turn or a spell was warped this turn' => 'void',
        "an opponent didn't cast a creature spell this turn" => 'NOT happened opp cast - 1 {creature}',
        "CARDNAME wasn't cast" => 'NOT cast_it',
        'you cast CARDNAME' => 'cast_it',
        'you cast CARDNAME from your hand' => 'cast_hand',
    ];

    /**
     * `Put a point counter on CARDNAME. Then if it has ten or more point
     * counters on it, remove them all and draw a card.`: with CARDNAME for
     * every "it" of it, which nothing else can be.
     */
    private static function aboutItsCounters(string $text): string
    {
        if (! preg_match('/^((?:.+\. )?[^.]*\b(?:on|from) CARDNAME)\. Then if (?:it has|there (?:is|are)) ([^,]* (\S+) counters?) on it, (.+)$/s', $text, $m) || str_contains($m[4], 'target')) {
            return $text;
        }

        return "{$m[1]}. Then if CARDNAME has {$m[2]} on it, ".(string) preg_replace(['/\bremove (?:them all|all of them|them|those counters)\b/', '/\bit\b/'], ["remove all {$m[3]} counters from CARDNAME", 'CARDNAME'], $m[4]);
    }

    /**
     * Reads a condition about the game, its controller, or a permanent it names.
     *
     * @param string $text Without `if` and the comma after it.
     *
     * @return string|null
     */
    private static function condition(string $text): ?string
    {
        // `a blue permanent other than CARDNAME`
        $text = (string) preg_replace('/^(you control )an? ([^,]+) other than CARDNAME$/', '$1another $2', $text);
        $if = self::staticCondition($text);

        return $if !== null && array_intersect(preg_split('/ (?:AND|OR) /', $if), self::ABOUT_IT) !== [] ? null : $if;
    }

    /**
     * A condition of a static ability. One that asks for what the ability
     * itself may change, such as a power, would have to wait for itself.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function lastingCondition(string $text): ?string
    {
        $if = self::staticCondition($text);

        return $if !== null && preg_match('/\b(?:greatest|total_power|power_ge|coven)\b|(?<!card:)kw:|\b(?:pow|tou)_/', (string) preg_replace('/\b(?:exile|grave) \w+ \{[^}]*\}/', '', $if)) ? null : $if;
    }

    /**
     * What an Aura or Equipment asks of what it is attached to: `enchanted creature's controller
     * has no cards in hand`, `equipped creature is blocking a Goblin`, `two or more Auras are attached to CARDNAME`.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function aboutWhatIsWorn(string $text): ?string
    {
        if (preg_match("/^(?:enchanted|equipped) (?:creature|permanent)'s controller ((?:has|controls) .+)$/", $text, $m)) {
            $if = preg_match('/\byour?\b/', $m[1]) ? null : self::staticCondition('you '.preg_replace(['/^has\b/', '/^controls\b/', '/\btheir\b/'], ['have', 'control', 'your'], $m[1]));

            return $if === null || preg_match('/ (?:AND|OR) /', $if) ? null : "holder {$if}";
        }
        // `enchanted creature is blocking or blocked by a Goblin or Orc`: whether any of those is one.
        if (preg_match('/^(?:(CARDNAME)|(?:enchanted|equipped) creature) is (blocking or blocked by|blocking|blocked by) an? (.+)$/', $text, $m)) {
            $foes = ['blocking or blocked by' => 'either', 'blocking' => 'attacking', 'blocked by' => 'blocking'][$m[2]];

            return ($what = self::whatFits($m[3], false)) === null ? null : "counts 1 board all {{$what}&".Selector::counted('one_is', ($m[1] === '' ? 'host' : 'self')." foes {$foes} now").'}';
        }
        // `two or more Equipment are attached to equipped creature`, `another Aura is attached to enchanted creature`
        if (preg_match('/^(?:(?<n>\w+) or more (?<what>Equipment|Auras) are|(?<one>an|another) (?<kind>Equipment|Aura) is) attached to (?<whom>CARDNAME|(?:enchanted|equipped) creature)$/', $text, $m)
            && is_int($n = $m['n'] === '' ? 1 : self::amount($m['n']))) {
            $count = self::quantity('the number of '.match ($m['one'] ?? '') {
                '' => $m['what'],
                default => ($m['one'] === 'another' ? 'other ' : '').($m['kind'] === 'Aura' ? 'Auras' : 'Equipment'),
            }." attached to {$m['whom']}");

            return $count === null ? null : "counts {$n} {$count}";
        }

        return null;
    }

    /**
     * The conditions {@see staticCondition()} has no row for.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function describedCondition(string $text): ?string
    {
        if (isset(self::CONDITIONS[$text])) {
            return self::CONDITIONS[$text];
        }
        // `you've lost life this turn`: the same as `you lost`.
        if (str_starts_with($text, "you've ") && isset(self::CONDITIONS[$plain = 'you '.substr($text, 7)])) {
            return self::CONDITIONS[$plain];
        }
        if (($differs = self::differs($text)) !== null) {
            return $differs;
        }
        if (($worn = self::aboutWhatIsWorn($text)) !== null) {
            return $worn;
        }
        $with = fn (string $condition, string $words) => is_int($n = self::amount($words)) ? "{$condition} {$n}" : null;
        $if = match (true) {
            // `4 or more damage was dealt to CARDNAME this turn`
            (bool) preg_match('/^(\w+) or more damage was dealt to (?:CARDNAME|it) this turn$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} self harmed",
            $text === 'CARDNAME dealt combat damage to you this turn' => 'self {did:hitter:you_combat}',
            // Only opponents are attacked, and there is one.
            (bool) preg_match('/^an opponent was dealt combat damage by an? ([^,]+) this turn$/', $text, $m) => ($by = self::whatFits($m[1], false)) === null ? null : "happened you hit_player - 1 {{$by}}",
            (bool) preg_match('/^CARDNAME dealt damage to (an opponent|you) this turn$/', $text, $m) => 'self {did:hitter:'.($m[1] === 'you' ? 'you' : 'opp').'}',
            (bool) preg_match('/^you put (?:an?|one or more) (?:([+-]\d\/[+-]\d|[a-z]+) )?counters? on CARDNAME this turn$/', $text, $m) => 'self {did:countered'.(($m[1] ?? '') === '' ? '' : "_{$m[1]}").':you}',
            // See TransformText::saidMelding().
            (bool) preg_match('/^CARDNAME could meld with the (attacking )?(creature|land|artifact) (.+)$/', $text, $m) => 'self {you&owned} AND controls {'.$m[2].'&owned&called_is_'
                .Selector::nameNumber(str_replace(self::NAME_COMMA, ',', $m[3])).($m[1] === '' ? '' : '&attacking').'}',
            (bool) preg_match('/^this ability has resolved (\w+) or more times this turn$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} times resolved @",
            (bool) preg_match('/^this ability has been activated (\w+) or more times this turn$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} times activated @",
            (bool) preg_match('/^CARDNAME (attacked|blocked|attacked or blocked) this combat$/', $text, $m) => 'self {'.implode('|', array_map(fn (string $did) => "did:{$did}:combat", explode(' or ', $m[1]))).'}',
            // `an opponent has at least four more cards in hand than you`
            (bool) preg_match('/^(?:an opponent|defending player) has (?:at least (\w+)|(\w+) or more) more cards in hand than you$/', $text, $m) && is_int($n = self::amount(($m[1] ?? '') !== '' ? $m[1] : $m[2])) => "counts {$n} hand opp less hand you",
            (bool) preg_match("/^you(?:'ve been| were) dealt (\\w+) or more damage this turn$/", $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} hurt you",
            // Two players: one of them does, unless it is as much; see ControlText.
            (bool) preg_match('/^a player (has|controls) more (.+) than (?:another|each other) player$/', $text, $m) => ($most = self::mostOf(($m[1] === 'has' ? 'who has the most ' : 'who controls the most ').$m[2])) === null ? null : "counts 1 {$most[0]} versus {$most[1]}",
            // `an opponent has at least as much life as you`: you don't have more.
            (bool) preg_match('/^(you|an opponent) ha(?:s|ve) (more|less|at least as much) life (?:than|as) (?:you|an opponent|each opponent)$/', $text, $m) => ($m[2] === 'at least as much' ? 'NOT ' : '')
                .(($m[1] === 'you') === ($m[2] === 'more') ? 'counts 1 lives most you less lives most opp' : 'counts 1 lives most opp less lives most you'),
            (bool) preg_match('/^you control a prime number of (.+)$/', $text, $m) && ($what = self::whatFits($m[1])) !== null => "parity prime board you {{$what}}",
            (bool) preg_match('/^(?:CARDNAME|it) has an (even|odd) number of (?:(\S+) )?counters on it$/', $text, $m) => "parity {$m[1]} counters self ".(($m[2] ?? '') === '' ? 'any' : $m[2]),
            $text === 'you have the most life or are tied for most life' => 'NOT counts 1 lives most opp less lives most you',
            $text === "CARDNAME isn't attacking or blocking" => 'NOT self {attacking|blocking}',
            // Mindblaze: `the number of cards with the chosen name revealed this way is equal to the chosen number`
            (bool) preg_match('/^(the number of .+) is equal to the chosen number$/', $text, $m) && ($count = self::quantity($m[1])) !== null => "NOT counts 1 {$count} versus chosen_number",
            $text === 'two or more players are tied for lowest life total' => 'NOT counts 1 lives most you versus lives most opp',
            // From exile, lands and spells alike.
            (bool) preg_match("/^you (played|didn't play) a card from exile this turn$/", $text, $m) => $m[1] === 'played' ? 'happened you played_exile - 1 {any} OR happened you cast_exile - 1 {any}'
                : 'NOT happened you played_exile - 1 {any} AND NOT happened you cast_exile - 1 {any}',
            (bool) preg_match("/^you (activated|didn't activate) a loyalty ability of a planeswalker this turn$/", $text, $m) => ($m[1] === 'activated' ? '' : 'NOT ').'happened you loyal - 1 {any}',
            $text === 'one or more cards were put into exile this turn' => 'happened any banished - 1 {any}',
            // The land the trigger is about is one of them.
            (bool) preg_match('/^(?:that player|target player|an opponent) had another land enter the battlefield under their control this turn$/', $text) => 'happened opp entered - 2 {land}',
            // A Case, see TextParser::parse().
            $text === 'CARDNAME is solved' => 'counters class 2',
            (bool) preg_match('/^there are (\w+) ((?:or more )?(?:card types|colors) among .+|basic land types among lands you control)$/', $text, $m) && is_int($n = self::amount($m[1])) && ($count = self::quantity('the number of '.str_replace('or more ', '', $m[2]))) !== null => "counts {$n} {$count}",
            (bool) preg_match('/^you have (\w+) or more cards in hand$/', $text, $m) => $with('hand_ge', $m[1]),
            (bool) preg_match('/^you have exactly (\w+) cards? in (?:your )?hand$/', $text, $m) && is_int($n = self::amount($m[1])) => "hand_ge {$n} AND hand_le {$n}",
            (bool) preg_match('/^you have (\w+) or more cards in your library$/', $text, $m) && is_int($n = self::amount($m[1])) => 'NOT library_le '.($n - 1),
            $text === 'CARDNAME has a counter on it' => 'counters any 1',
            (bool) preg_match('/^(?:there are (\w+) or more counters on CARDNAME|CARDNAME has (\w+) or more counters on it)$/', $text, $m) && is_int($n = self::amount($m[2] ?? $m[1])) => "counters any {$n}",
            (bool) preg_match('/^there are (\w+) or more ([+-]\d\/[+-]\d|[a-z]+) counters on CARDNAME$/', $text, $m) && is_int($n = self::amount($m[1])) => "counters {$m[2]} {$n}",
            (bool) preg_match('/^(?:defending player|an opponent) has (\w+) or (fewer|more) cards in hand$/', $text, $m) => $with($m[2] === 'fewer' ? 'opp_hand_le' : 'opp_hand_ge', $m[1]),
            in_array($text, ['defending player has no cards in hand', 'an opponent has no cards in hand'], true) => 'opp_hand_le 0',
            (bool) preg_match('/^you have at least (\w+) life more than your starting life total$/', $text, $m) || preg_match('/^your life total is at least (\w+) greater than your starting life total$/', $text, $m) => $with('life_over', $m[1]),
            // `you have seven or more land cards in your hand`
            (bool) preg_match('/^you have '.self::MANY.'(?<what>.+?) cards? in (?:your )?hand$/', $text, $m) && ($many = self::many($m['many'])) !== null && ! $many['other']
                => ($count = self::quantity("the number of {$m['what']} cards in your hand")) === null ? null : self::counted(fn (int $n) => "counts {$n} {$count}", $many),
            $text === 'you own a card named CARDNAME in exile, in your hand, in your graveyard, and on the battlefield'
                => implode(' AND ', array_map(fn (string $where) => "counts 1 {$where} {called_is_#self,named".($where === 'board all' ? '&owned' : '').'}', ['exile you', 'held you', 'grave you', 'board all'])),
            // Etrata, the Silencer.
            (bool) preg_match('/^an opponent owns (\w+) or more exiled cards with (\w+) counters on them$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} exile opp {counter:{$m[2]}}",
            // `you own a card in exile that has an Adventure`
            (bool) preg_match('/^you own an? (.*?)card in exile( that has an Adventure)?$/', $text, $m) && ($read = ObjectText::read("{$m[1]}card".($m[2] ?? ''), true)) !== null && $read['rest'] === '' => "counts 1 exile you {{$read['selector']}}",
            // `if you control three or more creatures that share a creature type`
            (bool) preg_match('/^you control (?:at least )?(\w+)(?: or more)? creatures that share a creature type$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} alike you {creature}",
            // `eight or more artifacts with the same name as one another`
            (bool) preg_match('/^you control (\w+) or more ([\w, ]+?) with the same name as one another$/', $text, $m) && is_int($n = self::amount($m[1])) && ($what = self::whatFits($m[2])) !== null => "counts {$n} namesakes you {{$what}}",
            // `Exile CARDNAME: … If CARDNAME had seven or more verse counters on it, …`: as it left.
            (bool) preg_match('/^CARDNAME had (\w+) or more (\S+) counters on it$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} counters self {$m[2]}",
            // `if you had no cards in hand at the beginning of this turn`
            $text === 'you had no cards in hand at the beginning of this turn' => 'began_empty',
            // Two players: each of them, or either.
            (bool) preg_match('/^each player has (\w+) or less life$/', $text, $m) && is_int($n = self::amount($m[1])) => "life_le {$n} AND opp_life_le {$n}",
            (bool) preg_match('/^a player has (\w+) or fewer cards in hand$/', $text, $m) => $with('any_hand_le', $m[1]),
            (bool) preg_match('/^a player was dealt (\w+) or more combat damage this turn$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} struck you OR counts {$n} struck opp",
            // What dealt it is known as it was then; see Game::dealDamage().
            (bool) preg_match('/^(white|blue|black|red|green) sources you controlled dealt (\w+) or more noncombat damage this turn$/', $text, $m) && is_int($n = self::amount($m[2]))
                => "counts {$n} burnt ".['white' => 'W', 'blue' => 'U', 'black' => 'B', 'red' => 'R', 'green' => 'G'][$m[1]],
            (bool) preg_match('/^(?:it|CARDNAME) has dealt (\w+) or more damage to that player this turn$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} self hits_out",
            (bool) preg_match('/^CARDNAME has dealt (\w+) or more damage this turn$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} self dealt_out",
            (bool) preg_match('/^there are (\w+) or more permanent types among cards in your graveyard$/', $text, $m) => $with('permanent_types', $m[1]),
            // Whatever has become of the others since; see CombatText.
            (bool) preg_match('/^CARDNAME and at least (\w+) other creatures attacked this combat$/', $text, $m) && is_int($n = self::amount($m[1])) => 'self {did:attacked:combat} AND counts '.($n + 1).' raiders',
            (bool) preg_match('/^cards with (\w+) or more different mana values are exiled with CARDNAME$/', $text, $m) => self::condition("there are {$m[1]} or more different mana values among cards exiled with CARDNAME"),
            (bool) preg_match('/^you control (\w+ or more creatures) that each have toughness greater than their power$/', $text, $m) => self::condition("you control {$m[1]} with toughness greater than their power"),
            (bool) preg_match('/^you have (\w+) or more unspent mana$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} pool any",
            (bool) preg_match('/^an opponent has (\w+) or more poison counters$/', $text, $m) => $with('opp_poison', $m[1]),
            (bool) preg_match("/^you've drawn (\w+) or more cards this turn$/", $text, $m) => $with('drawn', $m[1]),
            $text === "you've drawn more than one card this turn" => 'drawn 2',
            (bool) preg_match("/^you(?:'ve)? gained (\w+) or more life this turn$/", $text, $m) => $with('gained', $m[1]),
            (bool) preg_match('/^(\w+) or more creatures died this turn$/', $text, $m) => $with('died', $m[1]),
            (bool) preg_match('/^(\w+) or more cards are in your graveyard$/', $text, $m) => $with('graveyard', $m[1]),
            (bool) preg_match('/^creatures you control have total power (\w+) or greater$/', $text, $m) => $with('total_power', $m[1]),
            (bool) preg_match('/^creatures you control have total toughness (\w+) or greater$/', $text, $m) => $with('total_toughness', $m[1]),
            (bool) preg_match('/^you attacked with creatures with total power (\w+) or greater this combat$/', $text, $m) => $with('attack_power', $m[1]),
            // The X that was paid; see XText.
            (bool) preg_match('/^X is (\d+)(?: or (\d+) or more)?$/', $text, $m) => "counts {$m[1]} x AND NOT counts ".((int) $m[1] + 1).' x'.(isset($m[2]) ? " OR counts {$m[2]} x" : ''),
            (bool) preg_match('/^X is (\w+) or (more|greater|less)$/', $text, $m) && is_int($n = self::amount($m[1])) => $m[2] === 'less' ? 'NOT counts '.($n + 1).' x' : "counts {$n} x",
            (bool) preg_match('/^a library has (\w+) or fewer cards in it$/', $text, $m) && is_int($n = self::amount($m[1])) => "library_le {$n} OR opp_library_le {$n}",
            (bool) preg_match('/^there are (\w+) or more cards in a single graveyard$/', $text, $m) && is_int($n = self::amount($m[1])) => "graveyard {$n} OR opp_graveyard {$n}",
            (bool) preg_match('/^(an? \w+ card) and (an? \w+ card) are in your graveyard$/', $text, $m) => self::condition("there's {$m[1]} in your graveyard and there's {$m[2]} in your graveyard"),
            (bool) preg_match('/^the top card of your library is an? (.+) card$/', $text, $m) && ($what = self::whatFits($m[1], false)) !== null => "top {{$what}}",
            (bool) preg_match('/^the top card of your library is (white|blue|black|red|green|colorless)$/', $text, $m) => self::condition("the top card of your library is a {$m[1]} card"),
            // `a creature has a -1/-1 counter on it`
            (bool) preg_match('/^an? (creature|permanent) has an? (.+ counter) on it$/', $text, $m) => self::controlCondition("there is a {$m[1]} with a {$m[2]} on it on the battlefield"),
            // What CARDNAME itself is, as it is now.
            (bool) preg_match('/^CARDNAME is (attacking|blocking|tapped|suspected|enchanted|equipped)$/', $text, $m) => "self {{$m[1]}}",
            (bool) preg_match('/^CARDNAME (attacked(?: a (?:battle|planeswalker))?|blocked|attacked or blocked|was dealt damage|dealt damage) this turn$/', $text, $m) => 'self {'.(ObjectText::read("permanent that {$m[1]} this turn", true)['selector'] ?? '').'}',
            $text === 'CARDNAME is on the battlefield' => 'self {any}',
            $text === 'CARDNAME is untapped' => 'self {not:tapped}',
            $text === 'CARDNAME is not suspected' => 'self {not:suspected}',
            (bool) preg_match('/^CARDNAME is enchanted by (\w+) or more Auras$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} attached self Aura",
            (bool) preg_match("/^there are no cards in (your graveyard|your opponents' graveyards)$/", $text, $m) => 'NOT counts 1 grave '.($m[1] === 'your graveyard' ? 'you' : 'opp').' {any}',
            $text === 'CARDNAME is enchanted or equipped' => 'self {enchanted|equipped}',
            (bool) preg_match("/^CARDNAME isn't an? (creature|artifact|enchantment|land)$/", $text, $m) => "NOT self {{$m[1]}}",
            (bool) preg_match('/^CARDNAME has no ([+-]\d\/[+-]\d|[a-z]+) counters on it$/', $text, $m) => "NOT counters {$m[1]} 1",
            (bool) preg_match('/^there are no ([+-]\d\/[+-]\d|[a-z]+) counters on CARDNAME$/', $text, $m) => "NOT counters {$m[1]} 1",
            // How it was cast; see GameObject::$castAs.
            (bool) preg_match("/^CARDNAME's (madness|surge|spectacle|freerunning|prowl|sneak|blitz|dash|overload|mayhem) cost was paid$/", $text, $m) => "cast_as {$m[1]}",
            in_array($text, ['CARDNAME was cast from a graveyard', 'CARDNAME was cast from your graveyard'], true) => 'cast_as graveyard',
            $text === 'CARDNAME was cast from anywhere other than your hand', $text === "CARDNAME wasn't cast from your hand" => 'ELSE cast_as hand',
            (bool) preg_match('/^CARDNAME entered from your (graveyard|exile|library) or was cast from your \g1$/', $text, $m) => "self {did:entered_{$m[1]}:you}",
            $text === 'CARDNAME was foretold' => 'cast_as foretell',
            $text === 'CARDNAME escaped' => 'cast_as escape',
            (bool) preg_match("/^you('ve| haven't) completed ([A-Z][\\w' ]+)$/", $text, $m) => ($m[1] === "'ve" ? '' : 'NOT ')."completed {$m[2]}",
            $text === 'CARDNAME was cast using teamwork' => 'cast_as team',
            (bool) preg_match('/^(\w+) or more colors of mana were spent to cast CARDNAME$/', $text, $m) => is_int($n = self::amount($m[1])) ? "counts {$n} self spent_colors" : null,
            (bool) preg_match('/^you control an? (\d+)\/(\d+) creature$/', $text, $m) => self::condition("you control a creature with power {$m[1]} and toughness {$m[2]}"),
            (bool) preg_match('/^there are (\w+) or more mana values among (.+)$/', $text, $m) => self::condition("there are {$m[1]} or more different mana values among {$m[2]}"),
            // See InsteadText::insteadUnder().
            (bool) preg_match('/^poisoned (\w+) prior$/', $text, $m) => $with('poisoned', $m[1]).' prior {any}',
            // What is asked of the player before; see OtherwiseText::askingAbout().
            (bool) preg_match('/^prior seat is (.+)$/', $text, $m) => "prior seat {$m[1]}",
            $text === 'CARDNAME was kicked at all' => 'was_kicked',
            (bool) preg_match("/^the discovered card's mana value is less than (\\w+)$/", $text, $m) && is_int($n = self::amount($m[1])) => 'counts 1 did discovered {mv_le_'.($n - 1).'}',
            // Sigarda's Splendor.
            $text === 'your life total is greater than or equal to the last noted life total for CARDNAME' => 'NOT counts 1 chosen_number less life',
            $text === 'CARDNAME was the second spell you cast this turn' => 'cast_nth 2',
            $text === 'CARDNAME was cast from your hand' => 'cast_as hand',
            (bool) preg_match("/^you didn't cast CARDNAME(?<hand> from your hand)?$/", $text, $m) => isset($m['hand']) ? 'NOT cast_hand' : 'NOT cast_it',
            // Known as it is cast; see Game::cast().
            (bool) preg_match('/^you controlled an? (.+) as you cast CARDNAME$/', $text, $m) => ($what = self::whatFits($m[1])) === null ? null : "cast_had {{$what}}",
            // `THAT` is the spell that was cast, `AIMED` the target; see InsteadText and AmountText::aboutThatOne().
            (bool) preg_match('/^(\w+) or more mana was spent to cast (THAT|AIMED)$/', $text, $m) => is_int($n = self::amount($m[1])) ? "counts {$n} ".strtolower($m[2]).' spent' : null,
            (bool) preg_match('/^(\w+) or more colors of mana were spent to cast (THAT|AIMED)$/', $text, $m) => is_int($n = self::amount($m[1])) ? "counts {$n} ".strtolower($m[2]).' spent_colors' : null,
            (bool) preg_match('/^no (colored )?mana was spent to cast (THAT|AIMED)$/', $text, $m) => 'NOT counts 1 '.strtolower($m[2]).' '.($m[1] === '' ? 'spent' : 'spent_colors'),
            // `if the sacrificed creature's toughness was 4 or greater`: as it last was.
            (bool) preg_match("/^the sacrificed (?=\w+'s (?:power|toughness|mana value) )(.+)$/", $text, $m) => ($one = self::aboutIt("that {$m[1]}")) === null ? null : "sacrificed {$one}",
            in_array($text, ['you cast CARDNAME during your main phase', 'CARDNAME was cast during your main phase'], true) => 'cast_as main',
            $text === 'CARDNAME was cast using web-slinging' => 'cast_as webslinging',
            (bool) preg_match('/^the chosen (?:word|type) is (.+)$/', $text, $m) => "chosen {$m[1]}",
            $text === 'CARDNAME was kicked twice' => 'cast_as kicked2',
            in_array($text, ["you haven't begun an extra turn this game", "haven't begun an extra turn this game"], true) => 'NOT ever 1 extra turn',
            // Of the whole game: with itself, which is one of them by now; see GamePlayer::$ever.
            $text === "you've cast another spell named CARDNAME this game" => 'ever 2 cast self',
            (bool) preg_match('/^you\'ve cycled a card named CARDNAME (fewer than )?(\w+)(?: or more)? times this game$/', $text, $m) && is_int($n = self::amount($m[2])) => ($m[1] === '' ? '' : 'NOT ')."ever {$n} cycled self",
            in_array($text, ['CARDNAME was cast from your graveyard', 'you cast CARDNAME from your graveyard'], true) => 'cast_as graveyard',
            // `enchanted creature is untapped`, `equipped creature's power is 4 or greater`
            (bool) preg_match("/^(?:enchanted|equipped) (creature|permanent|artifact|land)(?= is |'s | has )(.+)$/", $text, $m) && ($worn = self::aboutIt("that {$m[1]}{$m[2]}")) !== null => "worn {$worn}",
            (bool) preg_match('/^(you|another player|an opponent) controls? enchanted (?:creature|permanent|land|artifact)$/', $text, $m) => 'worn {permanent&'.($m[1] === 'you' ? 'you' : 'opp').'}',
            // `@` is the ability that asks; see TextParser::countingItself().
            (bool) preg_match('/^this is the (first|second|third|fourth|fifth)(?: or (second|third))? time this ability has resolved this turn$/', $text, $m) => (function () use ($m): string {
                $which = ['first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5];

                return ($which[$m[1]] > 1 ? "counts {$which[$m[1]]} times resolved @ AND " : '').'NOT counts '.($which[$m[2] ?? $m[1]] + 1).' times resolved @';
            })(),
            (bool) preg_match('/^you have exactly (\w+) life$/', $text, $m) && is_int($n = self::amount($m[1])) => "life {$n} AND life_le {$n}",
            (bool) preg_match('/^CARDNAME has exactly (\w+) ([+-]\d\/[+-]\d|[a-z]+) counters? on it$/', $text, $m) && is_int($n = self::amount($m[1])) => "NOT counts 1 counters self {$m[2]} versus {$n}",
            // `if a Pirate and a Vehicle attacked this combat`: each of them did.
            (bool) preg_match('/^an? ([^,.]+?) and an? ([^,.]+?) attacked this combat$/', $text, $m) && ($one = self::describedKind($m[1])) !== null && ($two = self::describedKind($m[2])) !== null
                => 'counts 1 board all '.substr($one, 0, -1).'&did:attacked:combat} AND counts 1 board all '.substr($two, 0, -1).'&did:attacked:combat}',
            (bool) preg_match('/^(you|an opponent) lost (\w+) or more life this turn$/', $text, $m) => $with($m[1] === 'you' ? 'lost_life you' : 'lost_life opp', $m[2]),
            (bool) preg_match('/^a player lost (\w+) or more life this turn$/', $text, $m) && is_int($n = self::amount($m[1])) => "lost_life you {$n} OR lost_life opp {$n}",
            // Two players: one of them did.
            (bool) preg_match('/^a player cast (\w+) or more spells last turn$/', $text, $m) && is_int($n = self::amount($m[1])) => "before happened you cast - {$n} {any} OR before happened opp cast - {$n} {any}",
            // What was so last turn, said as it would be of this one.
            str_ends_with($text, ' last turn') && ($then = self::turnCondition(substr($text, 0, -10).' this turn') ?? ['you lost life last turn' => 'lost_life you 1', 'an opponent lost life last turn' => 'lost_life opp 1'][$text] ?? null) !== null && ! str_contains($then, ' AND ') => "before {$then}",
            $text === "CARDNAME isn't a token" => 'nontoken',
            $text === 'you chose a creature other than CARDNAME as your Ring-bearer' => 'ring_bearer_other',
            (bool) preg_match("/^(you|an opponent)(?: was| were| has been| have been|'ve been) dealt (non)?combat damage (this|last) turn$/", $text, $m) => ($m[3] === 'last' ? 'before ' : '').'fact '.($m[1] === 'you' ? 'you' : 'opp').($m[2] === '' ? ' combat_hurt' : ' burned'),
            // Two players: the turn before was the opponent's.
            $text === "you haven't been dealt combat damage since your last turn" => 'NOT before fact you combat_hurt AND NOT fact you combat_hurt',
            // Of the player it is asked about.
            $text === 'you are enchanted player' => 'cursed',
            $text === "you aren't enchanted player" => 'NOT cursed',
            (bool) preg_match("/^you(?:'ve)? (scried|surveilled)( or surveilled)? this turn$/", $text, $m) => "fact you {$m[1]}".(isset($m[2]) ? ' OR fact you surveilled' : ''),
            // Bent all four elements; see Happenings::bends().
            $text === "you've done all four this turn" => 'fact you bent_water AND fact you bent_earth AND fact you bent_fire AND fact you bent_air',
            $text === 'CARDNAME is attached to a creature' => 'worn {creature}',
            $text === 'CARDNAME is attached to a creature you control' => 'worn {creature&you}',
            $text === "CARDNAME isn't your Ring-bearer" => 'NOT ring_bearer',
            $text === 'you have no cards in your library' => 'library_le 0',
            $text === 'you have exactly zero or seven cards in hand' => 'hand_le 0 OR hand_ge 7 AND hand_le 7',
            // Two players: one of them does.
            (bool) preg_match('/^a player controls no (.+)$/', $text, $m) && ($kind = self::describedKind($m[1])) !== null => "NOT controls {$kind} OR NOT opp_controls {$kind}",
            (bool) preg_match('/^you control an? ([^,.]+?) other than that creature or CARDNAME$/', $text, $m) && ($kind = self::describedKind($m[1])) !== null => 'controls_other '.substr($kind, 0, -1).'&not:one_is_#those}',
            $text === "you've activated a loyalty ability this turn" => 'happened you loyal - 1 {any}',
            // `if the Ring has tempted you four or more times this game`
            (bool) preg_match('/^the Ring has tempted you (\w+) or more times this game$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} tempted",
            (bool) preg_match("/^you've paid or lost (\\w+) or more \\{E\\} this turn$/", $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} used you",
            // `if an Assassin crewed it this turn`
            (bool) preg_match('/^an? (.+) (crewed|saddled) (?:it|CARDNAME) this turn$/', $text, $m) => ($what = self::whatFits($m[1])) === null ? null : "counts 1 board all {crewer:self&{$what}}",
            $text === "you've played a land or cast a spell this turn from anywhere other than your hand"
                => 'counts 1 happened you cast - {any} less happened you cast_hand - {any} OR happened you played_graveyard - 1 {any} OR happened you played_exile - 1 {any} OR happened you played_library - 1 {any}',
            (bool) preg_match('/^CARDNAME is an? (creature|artifact|enchantment|land)$/', $text, $m) => "self {{$m[1]}}",
            (bool) preg_match("/^CARDNAME's (power|toughness) is (\d+) or (greater|less)$/", $text, $m) => 'self {'.substr($m[1], 0, 3).'_'.($m[3] === 'greater' ? 'ge' : 'le')."_{$m[2]}}",
            (bool) preg_match('/^CARDNAME (has|doesn\'t have) an? ([+-]\d\/[+-]\d|[a-z]+) counter on it$/', $text, $m) => ($m[1] === 'has' ? '' : 'NOT ')."counters {$m[2]} 1",
            (bool) preg_match('/^CARDNAME has (?:(\w+) or more|(fewer than) (\w+)) ([+-]\d\/[+-]\d|[a-z]+) counters on it$/', $text, $m)
                && is_int($n = self::amount($m[1] !== '' ? $m[1] : $m[3])) => ($m[1] !== '' ? '' : 'NOT ')."counters {$m[4]} {$n}",
            (bool) preg_match('/^CARDNAME has (\w+) or fewer ([+-]\d\/[+-]\d|[a-z]+) counters on it$/', $text, $m) && is_int($n = self::amount($m[1])) => "NOT counters {$m[2]} ".($n + 1),
            $text === 'your life total is greater than your starting life total' => 'life_over 1',
            $text === 'your life total is less than your starting life total' => 'NOT life_over 0',
            (bool) preg_match('/^your life total is less than (\w+)$/', $text, $m) && is_int($n = self::amount($m[1])) => "NOT life {$n}",
            (bool) preg_match('/^your life total is (\w+) or (less|greater|more)$/', $text, $m) => self::condition("you have {$m[1]} or ".($m[2] === 'less' ? 'less' : 'more').' life'),
            // Two players: there is one opponent.
            (bool) preg_match('/^an opponent (?:has drawn|drew) (\w+) or more cards this turn$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} drawn opp",
            (bool) preg_match('/^an opponent (?:was|has been) dealt (\w+) or more damage this turn$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} hurt opp",
            $text === 'an opponent gained life this turn' => 'fact opp gained_life',
            $text === 'an opponent searched their library this turn' => 'fact opp searched',
            (bool) preg_match("/^(?:you've been|you were) dealt damage by (\w+) or more creatures this turn$/", $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} hitters",
            // `the number of cards in your library is less than or equal to your devotion to blue`
            (bool) preg_match('/^((?:the number|your devotion) .+?) is (greater|less) than (or equal to )?((?:the number|your devotion) .+)$/', $text, $m) => ($more = self::quantity($m[2] === 'greater' ? "{$m[1]} minus {$m[4]}" : "{$m[4]} minus {$m[1]}")) === null || ($less = self::quantity($m[2] === 'greater' ? "{$m[4]} minus {$m[1]}" : "{$m[1]} minus {$m[4]}")) === null
                ? null : ($m[3] === '' ? "counts 1 {$more}" : "NOT counts 1 {$less}"),
            (bool) preg_match('/^you control more (.+) than (?:each (?:other player|opponent)|an opponent|defending player)$/', $text, $m) && ($read = ObjectText::read($m[1])) !== null && $read['rest'] === '' && $read['noun'] === '' => "counts 1 leading {{$read['selector']}}",
            (bool) preg_match('/^an opponent controls more (.+) than you$/', $text, $m) && ($what = self::describedKind($m[1])) !== null => "counts 1 board opp {$what} less board you {$what}",
            (bool) preg_match('/^an opponent controls at least (\w+) more creatures than you$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} ahead {creature}",
            (bool) preg_match('/^a graveyard has (\w+) or more cards in it$/', $text, $m) && is_int($n = self::amount($m[1])) => "graveyard {$n} OR opp_graveyard {$n}",
            // `{R} was spent to cast CARDNAME`, `at least three red mana was spent to cast CARDNAME` (adamant).
            (bool) preg_match('/^((?:\{[WUBRG]\})+) was spent to cast CARDNAME$/', $text, $m) => 'spent '.str_replace(['{', '}'], '', $m[1]),
            (bool) preg_match('/^at least (\w+) (white|blue|black|red|green) mana was spent to cast CARDNAME$/', $text, $m) && is_int($n = self::amount($m[1]))
                => 'spent '.str_repeat(['white' => 'W', 'blue' => 'U', 'black' => 'B', 'red' => 'R', 'green' => 'G'][$m[2]], $n),
            default => null,
        };

        return $if ?? self::spentCondition($text) ?? self::controlCondition($text) ?? self::graveyardCondition($text) ?? self::turnCondition($text) ?? self::exileCondition($text) ?? self::doneCondition($text) ?? self::joinedCondition($text) ?? self::amountCondition($text) ?? self::itselfCondition($text);
    }

    /** `CARDNAME is modified`, `CARDNAME has defender`: what can be asked of any permanent, of itself. */
    private static function itselfCondition(string $text): ?string
    {
        return preg_match("/^CARDNAME(?= (?:is|isn't|has|doesn't have) |'s )(.+)$/", $text, $m) && ($is = self::aboutIt("that permanent{$m[1]}")) !== null ? "self {$is}" : null;
    }

    /**
     * `a land card was milled this way`, `you discarded an instant or sorcery
     * card this way`, `no counters were removed this way`: what this spell or
     * ability did itself so far. As a stand-in for `If you do`, `done: sacrificed`.
     */
    private static function doneCondition(string $text): ?string
    {
        if (preg_match('/^done: (\w+)$/', $text, $m)) {
            // An exiled token is no longer in exile, but has left.
            return $m[1] === 'exiled' ? 'counts 1 exile now {any} OR counts 1 did left {any}' : 'counts 1 did '.self::DEEDS_DONE[$m[1]].' {any}';
        }
        // `Each opponent sacrifices a creature of their choice. If an opponent was unable to, …`; see OwnChoiceText.
        if (preg_match('/^(an opponent|you|(?:that|target) player) (?:was|were) unable to$/', $text, $m)) {
            return 'counts 1 did unable'.(['an opponent' => ':opp', 'you' => ':you'][$m[1]] ?? '').' {any}';
        }
        if (($at = self::wasDoneAtAll($text) ?? self::pairDone($text) ?? self::chanceCondition($text)) !== null) {
            return $at;
        }
        // `If the sacrificed creature was a Human`, `If the discarded card wasn't a land card`: what paid for it.
        $text = (string) preg_replace_callback("/^the (sacrificed|discarded) (creature|permanent|artifact|land|card) was(n't)? (an? )?([^,]+)$/", fn (array $m) => ($m[3] === '' ? 'a ' : 'no ').$m[5].($m[4] === '' || $m[2] === 'creature' && ! str_contains($m[5], 'creature') ? " {$m[2]}" : '')." was {$m[1]} this way", $text);
        $text = (string) preg_replace("/^(?:you returned (.+)|(.+) (?:is|was|were) returned) to (?:your hand|(?:its|their) owners?'s? hands?)(?= this way$)/", '$1$2 was returned', $text);
        // `If that creature dies this way`: the one target of what came before.
        $text = (string) preg_replace('/^that (creature|artifact|permanent|land) (?:dies|is put into a graveyard|is destroyed|was destroyed) this way$/', 'a $1 was put into a graveyard this way', $text);
        $text = (string) preg_replace("/ cards? \\K((?:is|are|was|were) )put into (?:your|their|a|that player's) graveyards?(?= this way$)/", '$1binned', $text);
        // `a creature you controlled was destroyed this way`
        if (preg_match('/^(.+?) (you|that player|your opponents) controlled ((?:is|are|was|were) (?:destroyed|sacrificed|returned) this way)$/', $text, $m)) {
            return ($did = self::doneCondition("{$m[1]} {$m[3]}")) === null ? null : preg_replace('/\bdid \w+/', '$0:'.($m[2] === 'you' ? 'you' : 'opp'), $did);
        }
        $deeds = implode('|', array_keys(self::DEEDS_DONE));
        // `an opponent discarded a card that shares a card type with the card you discarded this way`
        if (preg_match('/^an opponent discarded an? (.*\bcard\b.*) this way$/', $text, $m)) {
            $read = ObjectText::read($m[1], true);

            return $read === null || $read['rest'] !== '' || $read['noun'] !== 'card' ? null : "counts 1 did discarded:opp {{$read['selector']}}";
        }
        // `you put no cards into your hand this way`
        $text = (string) preg_replace('/^you put (.+) into your hand this way$/', '$1 were returned this way', $text);
        $text = (string) preg_replace('/^you (?:draw|drew) (.+) this way$/', '$1 was drawn this way', $text);
        // `you put +1/+1 counters on five Dragons this way`
        if (preg_match('/^you put \+1\/\+1 counters on (\w+) (\w+) this way$/', $text, $m) && is_int($n = self::amount($m[1])) && ($what = self::whatFits($m[2])) !== null) {
            return "counts {$n} did countered:you {{$what}}";
        }
        // `you don't discard a card this way`
        if ($text === 'a spell was countered this way') {
            return 'counts 1 way countered_all any';
        }
        $text = (string) preg_replace('/^you (?:don\'t|didn\'t) (discard|mill|reveal|sacrifice|destroy|return|remove|draw) an? (.+) this way$/', 'you $1 no $2 this way', $text);
        $text = (string) preg_replace('/^you draw (.+) this way$/', '$1 was drawn this way', $text);
        $text = (string) preg_replace_callback('/^you (discard|mill|reveal|sacrifice|destroy|return|remove)(?:e?d)? (.+) this way$/', fn (array $m) => "{$m[2]} was ".(str_ends_with($m[1], 'e') || $m[1] === 'reveal' ? $m[1] : $m[1]).(str_ends_with($m[1], 'e') ? 'd' : 'ed').' this way', $text);
        if (! preg_match('/^'.self::MANY."(?<what>.+?) (?:is|are|was|were) (?<deed>{$deeds}) this way$/", $text, $m) || ($many = self::many($m['many'])) === null) {
            return null;
        }
        $count = self::quantity("the number of {$m['what']} {$m['deed']} this way") ?? (($what = self::whatFits($m['what'])) === null || preg_match(self::LIVE, str_replace(['suspected', ...($m['deed'] === 'sacrificed' ? ['modified'] : [])], '', $what)) ? null : 'did '.self::DEEDS_DONE[$m['deed']]." {{$what}}");

        // `another Desert was returned this way`
        if ($many['other']) {
            if ($count === null || ! preg_match('/^did \w+ \{[^{}|]+\}$/', $count)) {
                return null;
            }
            [$count, $many['other']] = [substr($count, 0, -1).'&other}', false];
        }

        return $count === null ? null : self::counted(fn (int $n) => "counts {$n} {$count}", $many);
    }

    /** `there are two or more unlocked doors among Rooms you control`: at least that much of any amount that is read. */
    private static function amountCondition(string $text): ?string
    {
        // `the amount of mana spent to cast that spell is 4 or more`
        if (preg_match('/^(?<of>the amount of .+|(?:CARDNAME|THAT)\'s mana value) is (?<n>\w+) or (?:more|greater)$/', $text, $m) && is_int($n = self::amount($m['n'])) && ($count = self::quantity($m['of'])) !== null) {
            return "counts {$n} {$count}";
        }
        if (! preg_match('/^there are (?<n>\w+) or more (?<of>.+)$/', $text, $m) && ! preg_match('/^the number of (?<of>.+) is (?<n>\w+) or (?:more|greater)$/', $text, $m)) {
            return null;
        }
        $count = self::quantity('the number of '.str_replace(' total in all graveyards', ' in all graveyards', $m['of']));

        return is_int($n = self::amount($m['n'])) && $count !== null && self::isSteady($count) ? "counts {$n} {$count}" : null;
    }

    /**
     * What an intervening "if" asks about the one an event is about: `it was
     * a Human`, `that creature's power is 4 or greater`, `it has a counter on it`.
     *
     * @param string $text With `it`, `its` or `that creature` for that one.
     *
     * @return string|null A selector in braces.
     */
    private static function aboutIt(string $text): ?string
    {
        $it = '(?:it|(?:that|the) (?:creature|permanent|artifact|land|enchantment|card|target))';
        // `If that creature is another Hero`
        if (preg_match("/^((?:it's|{$it} (?:is|was)) )another (.+)$/", $text, $m)) {
            $is = self::aboutIt($m[1].(preg_match('/^[AEIOU]/i', $m[2]) ? 'an ' : 'a ').$m[2]);

            return $is === null || str_contains($is, '|') && str_contains($is, '&') ? null : substr($is, 0, -1).'&other}';
        }
        // `If you controlled that creature`, `if it was under an opponent's control`
        if (preg_match("/^(?:{$it} was under (your|an opponent's) control|(you|an opponent) controlled {$it})$/", $text, $m)) {
            return str_starts_with($m[2] ?? $m[1], 'you') ? '{you}' : '{opp}';
        }
        // `it doesn't have the same name as another creature you control or a creature card in your graveyard`: neither.
        if (preg_match("/^({$it} doesn't have the same name as )(an?(?:other)? [^,]+?) or (an?(?:other)? [^,]+)$/", $text, $m)) {
            [$one, $other] = [self::aboutIt($m[1].$m[2]), self::aboutIt($m[1].$m[3])];

            return $one === null || $other === null ? null : substr($one, 0, -1).'&'.substr($other, 1);
        }
        // `it was a legendary spell`, `that spell was an artifact`: what it is, wherever it is by then.
        $text = (string) preg_replace_callback('/^(it|that spell) (is|was|isn\'t|wasn\'t)( not)? an? (?:([^,]+) spell|(artifact|creature|enchantment|instant|sorcery|planeswalker))$/', fn (array $m) => "it {$m[2]}{$m[3]} ".(isset($m[5]) ? "a {$m[5]}" : 'a '.$m[4].(ObjectText::read($m[4], true) === null ? ' permanent' : '')), $text);
        // `a Bird, Frog, Otter, or Rat`, as REWORDED has it.
        // `a Human or an Angel`
        $text = (string) preg_replace('/^([^,]*\ban? [A-Z]\w+) or an? (?=[A-Z]\w+$)/', '$1 or ', $text);
        // Said as a description of a permanent that it must fit; `not` for the opposite.
        [$what, $not] = match (true) {
            (bool) preg_match("/^(?:it's|{$it} (?:is|was)) (\\d+)\\/(\\d+)$/", $text, $m) => ["creature with power {$m[1]}", false],
            (bool) preg_match("/^(?:it's|{$it} (?:is|was))( not)? an? ([^,]+)$/", $text, $m) => [$m[2], $m[1] !== ''],
            // `red or green`
            (bool) preg_match("/^(?:it's|{$it} (?:is|was)) ((?:white|blue|black|red|green) (?:and\\/)?or (?:white|blue|black|red|green))$/", $text, $m) => [str_replace('and/or', 'or', $m[1]).' permanent', false],
            (bool) preg_match("/^{$it} (?:isn't|wasn't) an? ([^,]+)$/", $text, $m) => [$m[1], true],
            (bool) preg_match("/^(?:it's|{$it} (?:is|was))( not)? (tapped|untapped|attacking|blocking|suspected|legendary|historic|modified|renowned|enchanted|equipped|basic|nonbasic|multicolored|colorless|white|blue|black|red|green|enchanted or equipped)$/", $text, $m) => ["{$m[2]} permanent", $m[1] !== ''],
            (bool) preg_match("/^{$it} (?:isn't|wasn't) (tapped|untapped|attacking|blocking|suspected|legendary|historic|modified|renowned|enchanted|equipped|basic|nonbasic|multicolored|colorless|white|blue|black|red|green)$/", $text, $m) => ["{$m[1]} permanent", true],
            (bool) preg_match("/^{$it} (has|had|doesn't have|didn't have) ([^,]+)$/", $text, $m) && ! preg_match('/ or (?!more |greater$|less$)/', $m[2]) => ["permanent with {$m[2]}", str_contains($m[1], "n't")],
            (bool) preg_match("/^(?:it's|{$it} (?:is|was)) (attacking a battle|paired with a creature(?: with soulbond)?)$/", $text, $m) => ["permanent {$m[1]}", false],
            // `If that creature wasn't dealt damage this turn, …`
            (bool) preg_match("/^{$it} (was(n't)? dealt (?:noncombat )?damage|dealt damage|attacked|entered|blocked|attacked or blocked) this turn$/", $text, $m) => ['permanent that '.str_replace("n't", '', $m[1]).' this turn', ($m[2] ?? '') !== ''],
            (bool) preg_match("/^{$it} was (enchanted by an Aura you control)$/", $text, $m) => ["permanent that is {$m[1]}", false],
            (bool) preg_match("/^{$it} was (cast for its \w+ cost)$/", $text, $m) => ["permanent that was {$m[1]}", false],
            // `… if it entered from your graveyard or you cast it from your graveyard`
            (bool) preg_match("/^{$it} (?:entered from (?<whose>a|your) (?<zone>graveyard|exile|library) or (?:you cast it|was cast) from \\g{whose} \\g{zone}|entered or was cast from (?:(?<of>a|your) )?(?<there>graveyard|(?<!a |your )exile))$/", $text, $m)
                => ['permanent that entered or was cast from '.ltrim(($m['of'] ?? $m['whose']).' ').($m['there'] ?? $m['zone']), false],
            // `if it shares a card type with the exiled card`; see AlikeText.
            (bool) preg_match("/^(?:it|(?:that|the) (?:creature|permanent|artifact|land|enchantment|card|target|spell)) (?:(doesn't|didn't) )?shares? ((?:an?|at least one) (?:".AlikeText::WHAT.')s? with [^,]+)$/', $text, $m) => ["permanent that shares {$m[2]}", $m[1] !== ''],
            // `If you controlled it, …`
            (bool) preg_match('/^you control(?:led)? (?:it|that \w+)$/', $text) => ['permanent you control', false],
            (bool) preg_match('/^(?:you don\'t control|an opponent controls) (?:it|that \w+)$/', $text) => ['permanent an opponent controls', false],
            (bool) preg_match("/^{$it} has greater power or toughness than CARDNAME$/", $text) || preg_match("/^its power is greater than CARDNAME's(?: power)? or its toughness is greater than CARDNAME's(?: toughness)?$/", $text) === 1
                => [["permanent with power greater than CARDNAME's power", "permanent with toughness greater than CARDNAME's toughness"], false],
            (bool) preg_match("/^(?:its|THAT's|(?:that|the) \\w+'s) (power|toughness|mana value) (?:is|was) (.+)$/", $text, $m) => ['permanent with '.$m[1].' '.preg_replace(["/^(greater|less) than CARDNAME's(?: \w+)?$/", '/^less than 1$/'], ["\$1 than CARDNAME's {$m[1]}", '0 or less'], $m[2]), false],
            default => [null, false],
        };
        if ($what === null) {
            return null;
        }
        $terms = [];
        foreach ((array) $what as $one) {
            $read = ObjectText::read($one, true);
            $whose = ['' => '', ' you control' => '&you', ' an opponent controls' => '&opp'][$read['rest'] ?? '-'] ?? null;
            if ($whose === null || ! in_array($read['noun'], ['', 'card'], true)) {
                return null;
            }
            $terms[] = $read['selector'].$whose;
        }
        $selector = implode('|', $terms).(preg_match('/ \d+\/(\d+)$/', $text, $m) ? "&tou_is_{$m[1]}" : '');
        // Neither the opposite of several things at once, nor one of two that is several.
        if (($not || count($terms) > 1) && str_contains($selector, '&') || $not && str_starts_with($selector, 'not:')) {
            return null;
        }

        return '{'.($not ? 'not:' : '').$selector.'}';
    }

    /** `you control another Elf`, `an opponent controls four or more lands`, `there is a Mountain on the battlefield`. */
    private static function controlCondition(string $text): ?string
    {
        // `you don't control a Demon`: the same as controlling none.
        if (preg_match("/^(you|defending player) (?:don't|doesn't) control an? (.+)$/", $text, $m)) {
            $text = $m[1].($m[1] === 'you' ? ' control' : ' controls')." no {$m[2]}";
        }
        // `a creature you control has flying`
        $text = (string) preg_replace('/^an? (creature|permanent) you control has ([a-z ]+)$/', 'you control a $1 with $2', $text);
        if ($text === 'you control no other permanents') {
            return 'NOT controls_other {permanent}';
        }
        // `you control four or more Demons with different names`
        if (preg_match('/^you control (\w+) or more (.+) with different names$/', $text, $m)) {
            return is_int($n = self::amount($m[1])) && ($what = self::whatFits($m[2])) !== null ? "names {$n} {{$what}}" : null;
        }
        // `you control five or more Mountains other than that one`; see TriggerText::REWORDINGS.
        if (preg_match('/^(you control .+) other than that one$/', $text, $m)) {
            return ($all = self::controlCondition($m[1])) === null ? null : str_replace('}', '&not:id:subject}', $all);
        }
        // `you control three or more creatures with different powers`
        if (preg_match('/^you control (\w+) or more (.+) with different (power|toughness|mana value)s$/', $text, $m)) {
            return is_int($n = self::amount($m[1])) && ($what = self::whatFits($m[2])) !== null ? "counts {$n} various ".self::STATS[$m[3]]." board you {{$what}}" : null;
        }
        // `you control artifacts named Crown of Empires and Throne of Empires`: one of each.
        if (preg_match('/^you control (\w+?)s named ([^,]+?) and ([^,]+)$/', $text, $m) && ($one = self::controlCondition("you control a {$m[1]} named {$m[2]}")) !== null && ($two = self::controlCondition("you control a {$m[1]} named {$m[3]}")) !== null) {
            return "{$one} AND {$two}";
        }
        $who = match (true) {
            (bool) preg_match('/^you control '.self::MANY.'(?<what>.+)$/', $text, $m) => 'controls',
            (bool) preg_match('/^(?:an opponent|defending player) controls '.self::MANY.'(?<what>.+)$/', $text, $m) => 'opp_controls',
            // Two players: there is one opponent.
            (bool) preg_match('/^your opponents control '.self::MANY.'(?<what>.+)$/', $text, $m) => 'opp_controls',
            (bool) preg_match('/^there (?:is|are) '.self::MANY.'(?<what>.+) on the battlefield$/', $text, $m) => 'all_controls',
            (bool) preg_match('/^any player controls '.self::MANY.'(?<what>.+)$/', $text, $m) => 'all_controls',
            (bool) preg_match('/^(?<many>no) (?<what>.+) are on the battlefield$/', $text, $m) => 'all_controls',
            // `two or more creatures are attacking`
            (bool) preg_match('/^'.self::MANY.'(?<what>.+) (?:is|are) (?<doing>attacking|blocking)$/', $text, $m) => 'all_controls',
            default => null,
        };
        if ($who === null || ($many = self::many($m['many'])) === null || ($what = preg_match("/^Urza's (Mine|Tower|Power-Plant)$/", $m['what'], $urza) ? "sub:Urza's&sub:{$urza[1]}" : self::whatFits($m['what'])) === null) {
            return null;
        }
        $what .= isset($m['doing']) ? "&{$m['doing']}" : '';
        $some = fn (int $n) => $who.($many['other'] ? ($n === 1 ? '_other' : '_others') : '')." {{$what}}".($n === 1 ? '' : "_{$n}");

        return self::counted($some, $many);
    }

    /** `there are three or more creature cards in your graveyard`, `there's a Lesson card in your graveyard`. */
    private static function graveyardCondition(string $text): ?string
    {
        $text = (string) preg_replace('/^(\w+ or more .+ cards) are in your graveyard$/', 'there are $1 in your graveyard', $text);
        // `a creature card in your graveyard has flying`, `a creature card with flying is in a graveyard`
        if (preg_match('/^(?<many>an?|\w+ or more) (?<what>.+? cards?) (?:in (?<whose>your|a|all) graveyards? (?:has|have) (?<kw>[a-z ]+)|(?<with>with [a-z ]+ )(?:is|are) in (?<where>your|a|all) graveyards?)$/', $text, $m)) {
            $read = ObjectText::read($m['what'].' '.(($m['kw'] ?? '') !== '' ? "with {$m['kw']}" : trim($m['with'])));
            $n = preg_match('/^an?$/', $m['many']) ? 1 : self::amount(strtok($m['many'], ' '));

            return $read === null || $read['rest'] !== '' || $read['noun'] !== 'card' || ! is_int($n) ? null : "counts {$n} grave ".(($m['whose'] ?: $m['where'] ?? '') === 'your' ? 'you' : 'all')." {{$read['selector']}}";
        }
        if (! preg_match("/^(?:there(?:'s| is| are)|you have) ".self::MANY.'(?<what>.+?) cards? in your graveyard$/', $text, $m)
            || ($many = self::many($m['many'])) === null || $many['other'] || ($what = self::whatFits(str_replace('and/or', 'or', $m['what']), false)) === null) {
            return null;
        }

        return self::counted(fn (int $n) => "gy {$n} {{$what}}", $many);
    }

    /**
     * What happened this turn; see Game::happened().
     */
    private static function turnCondition(string $text): ?string
    {
        // `CARDNAME or another artifact entered …`: it is one itself.
        $text = (string) preg_replace_callback('/^CARDNAME or another (?=(\w+) entered )/', fn (array $m) => preg_match('/^[aeiou]/i', $m[1]) ? 'an ' : 'a ', $text);
        $text = (string) preg_replace('/^the number of (.+?) you(?:\'ve)? sacrificed this turn is (\w+ or more)$/', 'you sacrificed $2 $1 this turn', $text);
        $text = (string) preg_replace(
            ['/^(an?|\w+ or more) (\w+) entered the battlefield face down under your control this turn$/', "/^you've /", '/^you had (.+) enter the battlefield under your control this turn$/', '/^an opponent had (.+) enter the battlefield under their control this turn$/', '/^a permanent you controlled left the battlefield this turn$/'],
            ['$1 face-down $2 entered the battlefield under your control this turn', 'you ', '$1 entered the battlefield under your control this turn', '$1 entered the battlefield under an opponent\'s control this turn', 'a permanent left the battlefield under your control this turn'],
            $text
        );
        [$who, $did] = match (true) {
            (bool) preg_match('/^'.self::MANY.'(?<what>.+) entered the battlefield under (?<who>your|an opponent\'s) control this turn$/', $text, $m) => [$m['who'] === 'your' ? 'you' : 'opp', 'entered'],
            (bool) preg_match('/^'.self::MANY.'(?<what>.+) left the battlefield under your control this turn$/', $text, $m) => ['you', 'left'],
            (bool) preg_match('/^'.self::MANY.'(?<what>.+) died under your control this turn$/', $text, $m) => ['you', 'buried'],
            (bool) preg_match('/^'.self::MANY.'(?<what>.+) under your control was destroyed this turn by a spell or ability an opponent controlled$/', $text, $m) => ['you', 'ravaged'],
            (bool) preg_match('/^'.self::MANY.'(?<what>.+) (?:died|was put into a graveyard from the battlefield|were put into graveyards from the battlefield) this turn$/', $text, $m) => ['any', 'buried'],
            (bool) preg_match('/^'.self::MANY.'(?:(?<what>.+) )?cards? left your graveyard this turn$/', $text, $m) => ['you', 'left_graveyard'],
            (bool) preg_match('/^'.self::MANY.'(?:(?<what>.+) )?cards? (?:was|were) put into exile this turn$/', $text, $m) => ['any', 'exiled'],
            (bool) preg_match('/^'.self::MANY.'(?<what>.+) attacked this turn$/', $text, $m) => ['any', 'attacked'],
            (bool) preg_match('/^'.self::MANY.'sources? you controlled dealt damage this turn$/', $text, $m) => ['you', 'hitter'],
            (bool) preg_match('/^'.self::MANY.'(?:(?<what>.+) )?cards? (?:was|were) put into (?:a graveyard|graveyards) from anywhere this turn$/', $text, $m) => ['any', 'binned'],
            (bool) preg_match('/^'.self::MANY.'(?:(?<what>.+) )?cards? (?:was|were) put into your graveyard from anywhere this turn$/', $text, $m) => ['you', 'binned'],
            (bool) preg_match('/^an opponent had '.self::MANY.'(?:(?<what>.+) )?cards? put into their graveyard from anywhere this turn$/', $text, $m) => ['opp', 'binned'],
            (bool) preg_match('/^'.self::MANY.'(?:(?<what>.+) )?spells? you cast this turn was countered by a spell or ability an opponent controlled$/', $text, $m) => ['you', 'thwarted'],
            (bool) preg_match('/^you played '.self::MANY.'(?<what>lands?) this turn$/', $text, $m) => ['you', 'played'],
            (bool) preg_match('/^you sacrificed '.self::MANY.'(?<what>.+) this turn$/', $text, $m) => ['you', 'sacrificed'],
            (bool) preg_match('/^you turned '.self::MANY.'(?<what>.+) face up this turn$/', $text, $m) => ['you', 'shown'],
            (bool) preg_match('/^you discarded '.self::MANY.'(?:(?<what>.+) )?cards? this turn$/', $text, $m) => ['you', 'discarded'],
            (bool) preg_match('/^you attacked with '.self::MANY.'(?<what>.+) this turn$/', $text, $m) => ['you', 'attacked'],
            (bool) preg_match("/^".self::MANY."(?<what>.+) was (?:returned to|put into) your hand from the battlefield this turn$/", $text, $m) => ['you', 'returned'],
            (bool) preg_match("/^".self::MANY."(?<what>.+) died under an opponent's control this turn$/", $text, $m) => ['opp', 'buried'],
            (bool) preg_match('/^(?<who>you|an opponent) cast '.self::MANY.'(?:(?<what>.+) )?spells? (?<with>with mana value \d+ or (?:greater|less)) this turn$/', $text, $m) => [$m['who'] === 'you' ? 'you' : 'opp', 'cast'],
            (bool) preg_match('/^(?<who>a player|an opponent) discarded '.self::MANY.'(?:(?<what>.+) )?cards? this turn$/', $text, $m) => [$m['who'] === 'a player' ? 'any' : 'opp', 'discarded'],
            (bool) preg_match('/^'.self::MANY.'(?<what>.+) was put into your graveyard from the battlefield this turn$/', $text, $m) => ['you', 'wrecked'],
            (bool) preg_match('/^'.self::MANY.'(?<what>.+?) (?<whose>you|an opponent) controlled was dealt excess damage this turn$/', $text, $m) => [$m['whose'] === 'you' ? 'you' : 'opp', 'overkilled'],
            // `a +1/+1 counter was put on a permanent under your control this turn`: whoever put it there.
            (bool) preg_match('/^(?:an?|one or more) (?:(?<kind>[+-]\d\/[+-]\d|[a-z]+) )?counters? (?:was|were) put on '.self::MANY.'(?<what>.+) under your control this turn$/', $text, $m) => ['you', 'got'.($m['kind'] === '' ? '' : ":{$m['kind']}")],
            // `you put one or more +1/+1 counters on a creature this turn`
            (bool) preg_match('/^you put (?:an?|one or more) (?:(?<kind>[+-]\d\/[+-]\d|[a-z]+) )?counters? on '.self::MANY.'(?<what>.+) this turn$/', $text, $m) => ['you', 'countered'.($m['kind'] === '' ? '' : ":{$m['kind']}")],
            // `an oil counter was removed from a permanent you controlled this turn`, `a permanent with an oil counter on it was put into a graveyard this turn`
            (bool) preg_match('/^an? (?<kind>\S+) counter was removed from '.self::MANY.'(?<what>.+) you controlled this turn$/', $text, $m) => ['you', "shed:{$m['kind']}"],
            (bool) preg_match('/^'.self::MANY.'(?<what>.+) with an? (?<kind>\S+) counter on it was put into a graveyard this turn$/', $text, $m) => ['any', "buried_with:{$m['kind']}"],
            (bool) preg_match('/^(?<who>you|an opponent) cast '.self::MANY.'(?:(?<what>.+) )?spells? this turn$/', $text, $m) => [$m['who'] === 'you' ? 'you' : 'opp', 'cast'],
            default => [null, null],
        };
        // `you've cast a spell named Peer Through Depths this turn`
        if (preg_match('/^you(?:\'ve)? cast a spell( named [^,]+) this turn$/', $text, $named) && ($name = NameText::limit($named[1])) !== null && $name[1] === strlen($named[1])) {
            return 'happened you cast - 1 {'.$name[0][0].'}';
        }
        // Grim Reminder: `you cast a spell with the same name as the found card this turn`.
        if (preg_match('/^you cast a spell( with the same name as .+) this turn$/', $text, $named) && ($name = NameText::limit($named[1])) !== null && $name[1] === strlen($named[1])) {
            return 'happened you cast - 1 {'.implode('&', $name[0]).'}';
        }
        // `an opponent cast a red instant or sorcery spell this turn`: the color is said of both.
        if ($did === 'cast' && preg_match('/^(white|blue|black|red|green) (instant or sorcery)$/', $m['what'] ?? '', $both) && ($m['with'] ?? '') === '') {
            return "happened {$who} cast - 1 {color:".self::colorLetter($both[1]).'&instant|sorcery}';
        }
        if ($who === null || ($many = self::many($m['many'])) === null
            || ($what = ($m['with'] ?? '') !== '' ? (ObjectText::read(ltrim("{$m['what']} card {$m['with']}"), true)['selector'] ?? null) : null) === null && ($what = ($m['what'] ?? '') === '' ? 'any' : self::whatFits($m['what'], in_array(explode(':', $did)[0], ['entered', 'left', 'buried', 'sacrificed', 'countered'], true))) === null
            // What it was then is not kept: only what its card says.
            || preg_match(self::LIVE, str_replace('facedown', '', $what))) {
            return null;
        }

        return self::counted(fn (int $n) => "happened {$who} {$did} ".($many['other'] ? 'other' : '-')." {$n} {{$what}}", $many);
    }

    /** `you control a Desert or there is a Desert card in your graveyard`: each side a condition of its own. */
    private static function joinedCondition(string $text): ?string
    {
        // `you control an artifact and an enchantment`, `you control a Forest or a Plains`: the subject counts for both.
        if (preg_match('/^(you control|you cast|you\'ve cast(?: both)?) ((?:an?|another) [\w\' -]+?) (and|or) (an? [\w\' -]+)$/', $text, $m)) {
            $subject = str_replace(' both', '', $m[1]);
            $end = preg_match('/ spell(?: named [^,]+)? this turn$/', $m[4]) ? ' this turn' : '';
            $sides = [self::describedOnly("{$subject} {$m[2]}".($end !== '' && ! preg_match('/ spell(?: named |$)/', $m[2]) ? ' spell' : '').$end), self::describedOnly("{$subject} {$m[4]}")];
            if (! in_array(null, $sides, true)) {
                return implode($m[3] === 'and' ? ' AND ' : ' OR ', $sides);
            }
        }
        foreach ([' or if ' => ' OR ', ' or ' => ' OR ', ' and ' => ' AND '] as $word => $join) {
            for ($at = strpos($text, $word); $at !== false; $at = strpos($text, $word, $at + 1)) {
                $sides = [self::condition(substr($text, 0, $at)), self::condition(substr($text, $at + strlen($word)))];
                // One kind of join at a time: which comes first would not be said.
                if (! in_array(null, $sides, true) && ! preg_match('/ (?:AND|OR) /', str_replace($join, ' ', implode($join, $sides)))) {
                    return implode($join, $sides);
                }
            }
        }

        return null;
    }

    private static function describedOnly(string $text): ?string
    {
        return self::controlCondition($text) ?? self::turnCondition($text);
    }

    /**
     * What a description selects, or null when it is not one from start to end.
     *
     * @param string $words
     * @param bool   $permanents Whether it is about permanents, rather than cards or spells.
     *
     * @return string|null
     */
    private static function whatFits(string $words, bool $permanents = true): ?string
    {
        if ($words === 'permanent' || $words === 'permanents') {
            return 'permanent';
        }
        $read = ObjectText::read($permanents ? $words : "{$words} card", str_contains($words, ' named '));
        if ($read === null || $read['rest'] !== '' || ($read['noun'] === '') !== $permanents || ! $permanents && preg_match(self::LIVE, $read['selector'])) {
            return null;
        }

        return $read['selector'];
    }

    /**
     * `another`, `two or more other`, `no`, `exactly one` …
     *
     * @return array{least: int|null, most: int|null, other: bool}|null
     */
    private static function many(string $words): ?array
    {
        $other = $words === 'another' || str_ends_with($words, ' other');
        $words = $words === 'another' ? 'a' : (string) preg_replace('/ other$/', '', $words);

        return match (true) {
            $words === 'a' || $words === 'an' => ['least' => 1, 'most' => null, 'other' => $other],
            $words === 'no' => ['least' => null, 'most' => 0, 'other' => $other],
            (bool) preg_match('/^(?:at least (\w+)|(\w+) or more)$/', $words, $m) && is_int($n = self::amount($m[2] ?? $m[1])) && $n > 0 => ['least' => $n, 'most' => null, 'other' => $other],
            (bool) preg_match('/^(\w+) or fewer$/', $words, $m) && is_int($n = self::amount($m[1])) && $n > 0 => ['least' => null, 'most' => $n, 'other' => $other],
            (bool) preg_match('/^exactly (\w+)$/', $words, $m) && is_int($n = self::amount($m[1])) && $n > 0 => ['least' => $n, 'most' => $n, 'other' => $other],
            default => null,
        };
    }

    /**
     * At least and at most so many, given the condition for at least `$n`.
     *
     * @param \Closure(int): string $some
     * @param array                 $many
     *
     * @return string
     */
    private static function counted(\Closure $some, array $many): string
    {
        return implode(' AND ', [...($many['least'] === null ? [] : [$some($many['least'])]), ...($many['most'] === null ? [] : ['NOT '.$some($many['most'] + 1)])]);
    }

    /**
     * `Activate only as a sorcery and only if you control an artifact.`: when and how often.
     *
     * @param string $limits After `Activate only`.
     *
     * @return array{sorcery: bool, once: bool, ever: bool, together: bool, mode: bool, only: string|null}|null
     */
    private static function activationLimits(string $limits): ?array
    {
        $found = ['sorcery' => false, 'once' => false, 'ever' => false, 'together' => false, 'mode' => false, 'only' => null];
        foreach (explode(' and only ', $limits) as $limit) {
            $flag = ['as a sorcery' => 'sorcery', 'once each turn' => 'once', 'once' => 'ever', 'one of them' => 'together', 'as a mode' => 'mode'][$limit] ?? null;
            if ($flag !== null) {
                $found[$flag] = true;

                continue;
            }
            $if = self::ACTIVATION_WINDOWS[$limit] ?? (str_starts_with($limit, 'if ') ? self::wholeCondition((string) preg_replace('/^if it has /', 'if CARDNAME has ', $limit)) : null);
            // Alternatives beside another condition would not say which goes with it.
            if (! is_string($if) || $found['only'] !== null && str_contains("{$found['only']}{$if}", ' OR ')) {
                return null;
            }
            $found['only'] = $found['only'] === null ? $if : "{$found['only']} AND {$if}";
        }

        return $found;
    }

    /** A condition with its `if` as {@see interveningIf()} reads it, all of it: also one with commas of its own. */
    private static function wholeCondition(string $text): string|false|null
    {
        $read = self::interveningIf("{$text}, x");

        return ($read[1] ?? '') === 'x' ? $read[0] : self::condition(substr($text, 3));
    }

    /** The opposite of a condition, as `unless` asks. */
    private static function unmet(string $if): string
    {
        return implode('', array_map(fn (string $part) => match (true) {
            $part === ' AND ' => ' OR ',
            $part === ' OR ' => ' AND ',
            str_starts_with($part, 'NOT ') => substr($part, 4),
            default => "NOT {$part}",
        }, preg_split('/( AND | OR )/', $if, flags: PREG_SPLIT_DELIM_CAPTURE)));
    }

    /**
     * A sentence and the condition it holds under, whichever comes first:
     * `As long as X, …`, `If X, …`, `… as long as X`, `… if X` and `… unless X`.
     * The condition comes first only in a whole sentence: after a trigger's event it asks as it triggers, too.
     *
     * @param string                    $sentence
     * @param \Closure(string): ?string $condition Reads the condition.
     * @param string                    $words     The words it may start with, as a pattern.
     *
     * @return array{0: string, 1: string}|null The sentence, and the condition.
     */
    private static function underCondition(string $sentence, \Closure $condition, string $words = 'as long as|if|unless'): ?array
    {
        if (preg_match("/^(?:{$words}) /i", $sentence, $m) && ctype_upper($sentence[0])) {
            for ($at = strpos($sentence, ', '); $at !== false; $at = strpos($sentence, ', ', $at + 1)) {
                if (($if = $condition(substr($sentence, strlen($m[0]), $at - strlen($m[0])))) !== null) {
                    return [substr($sentence, $at + 2), strcasecmp($m[0], 'unless ') === 0 ? self::unmet($if) : $if];
                }
            }
        }
        if (preg_match_all("/ ({$words}) /", $sentence, $found, PREG_OFFSET_CAPTURE)) {
            foreach ($found[0] as $i => [$word, $at]) {
                if (($if = $condition(substr($sentence, $at + strlen($word)))) !== null) {
                    return [substr($sentence, 0, $at), $found[1][$i][0] === 'unless' ? self::unmet($if) : $if];
                }
            }
        }

        return null;
    }

    /**
     * A permanent's ability that holds only under a condition, for the lines
     * nothing else reads: `CARDNAME can't attack unless …`, `As long as …,
     * creatures you control get +1/+1.`, `Equipped creature has flying as long
     * as …`, `CARDNAME enters with a +1/+1 counter on it if …`.
     *
     * @param string         $line
     * @param array          $result
     * @param CardDefinition $card
     *
     * @return bool
     */
    private static function conditional(string $line, array &$result, CardDefinition $card): bool
    {
        $line = (string) preg_replace(
            ['/^(?:'.self::ABILITY_WORDS.'|Adamant) — /u', '/\.$/', '/^During your (?=(?:turn|end step), )/', '/^During turns other than yours, /', '/^If (?=[^,]+, damage that would reduce your life total )/'],
            ['', '', "As long as it's your ", "As long as it's not your turn, ", 'As long as '],
            $line
        );
        if (str_contains($line, '. ')) {
            return false;
        }
        $line = (string) preg_replace([
            // `During your turn, as long as CARDNAME is equipped, …`
            '/^(As long as [^,]+), as long as /',
            '/^(As long as (?:it\'s (?:not )?your turn and )?CARDNAME(?:\'s)? [^,]+, )it(\'s)? /',
            // `Creatures you control also get …`, `it gets an additional +1/+1`: it is all added up.
            '/^((?:As long as [^,]+, )?[^,]+?) also (?=(?:gets?|ha(?:s|ve)) )/',
            '/\b(gets?) an additional (?=[+-]\d)/',
            '/^(As long as you control exactly one creature, )that creature gets (.+?) and has /',
            '/^Each (Vehicle|land) (you control )?gets (\S+) as long as it\'s a creature$/',
        ], ['$1 and ', '$1CARDNAME$2 ', '$1 ', '$1 ', '$1creatures you control get $2 and have ', 'Each $1 creature $2gets $3'], $line);
        if (preg_match('/^Each (?:Vehicle|land) creature /', $line)) {
            return self::anthem("{$line}.", $result);
        }
        // `Enchanted creature can't be blocked as long as it's attacking alone.`: "it" is that one.
        if (preg_match('/^(Enchanted|Equipped) (creature|permanent) [^,]+? as long as (?:it(?:\'s|s? )|.+ attached to it$)/', $line, $m)) {
            $worn = lcfirst($m[1])." {$m[2]}";
            $line = (string) preg_replace(["/ as long as it's (?!your|not your|day|night)/", '/ as long as its /', '/ as long as it (?=has |is )/', '/ attached to it$/'], [" as long as {$worn} is ", " as long as {$worn}'s ", " as long as {$worn} ", " attached to {$worn}"], $line);
        }
        // `CARDNAME and land creatures you control get +2/+2`, `you and other Heroes you control have hexproof`: each on its own.
        if (preg_match('/^(?<if>As long as [^,]+, |)(?<one>CARDNAME|you) and (?<all>(?:other )?[\w -]+? you control) (?<do>get|have) (?<what>[^"]+?)(?<last> as long as .+|)$/i', $line, $m)) {
            $both = $result;
            $does = $m['do'] === 'get' ? 'gets' : 'has';
            $alone = strtolower($m['one']) === 'you' ? "{$m['one']} {$m['do']}" : "CARDNAME {$does}";
            if (self::conditional("{$m['if']}{$alone} ".str_replace(' and have ', ' and has ', $m['what']).$m['last'].'.', $both, $card)
                && self::conditional($m['if'].($m['if'] === '' ? ucfirst($m['all']) : $m['all'])." {$m['do']} {$m['what']}{$m['last']}.", $both, $card)) {
                $result = $both;

                return true;
            }

            return false;
        }
        // `CARDNAME can't attack unless it's equipped.`: with nothing else before it, "it" is CARDNAME.
        $itself = str_starts_with($line, 'CARDNAME ');
        $read = fn (\Closure $condition) => fn (string $if) => $condition($itself ? (string) preg_replace(["/^it's (?!your|not your|day|night)/", '/^its /', '/^it /', '/\bcast it\b/', '/ attached to it$/'], ['CARDNAME is ', "CARDNAME's ", 'CARDNAME ', 'cast CARDNAME', ' attached to CARDNAME'], $if) : $if);
        // As it enters.
        if (preg_match('/(?:^|, )CARDNAME enters /', $line)) {
            [$does, $if] = self::underCondition($line, $read(self::condition(...))) ?? ['', ''];
            if ($does === 'CARDNAME enters tapped' && $result['tappedUnless'] === null) {
                $result['tappedUnless'] = ['if' => self::unmet($if)];

                return true;
            }
            if (preg_match('/^CARDNAME enters with (.+ counters?) on it$/', $does, $m) && ($kinds = self::counterList($m[1])) !== null && ! in_array('X', array_column($kinds, 0), true)) {
                foreach ($kinds as [$n, $kind]) {
                    if (str_starts_with($kind, self::ONE_OF)) {
                        // `with your choice of a +1/+1 counter or a flying counter on it`: asked as it enters.
                        $result['asEnters'][] = ['type' => 'as_enters', 'amount' => $n, 'kind' => $kind, 'ifCondition' => $if];

                        continue;
                    }
                    $result['keywords'][] = 'enters counters '.match ($kind) {
                        '+1/+1' => $n,
                        '-1/-1' => "minus {$n}",
                        default => "{$n} {$kind}",
                    }." if {$if}";
                }

                return true;
            }

            return false;
        }
        [$does, $if] = self::underCondition($line, $read(self::lastingCondition(...))) ?? [null, ''];
        // Who can attack or block may depend on a power or a keyword: neither waits for that.
        if ($does === null && ([$does, $if] = self::underCondition($line, $read(fn (string $text) => self::staticCondition($text) ?? self::aboutOne($text))) ?? [null, '']) && $does !== null) {
            $asks = ['asks' => preg_match('/^(?:self|worn) \{(?!.*(?:pow_|tou_|bulky|square|grown))/', $if) ? 1 : 2];
        }
        $settled = preg_match('/^(?:self|worn) /', (string) $if) === 1;
        if ($does === null || ! $itself && array_intersect(preg_split('/ (?:AND|OR) /', $if), [...self::ABOUT_IT, ...array_map(fn (string $about) => "NOT {$about}", self::ABOUT_IT)]) !== []) {
            return false;
        }
        // `As long as it's your turn and you control four or more Mountains, CARDNAME gets +X/+0, where X is the number of Mountains you control.`
        if (preg_match('/^CARDNAME gets (?:([+-])([X0])\/([+-])([X0]), where X is (.+)|([+-]\d+)\/([+-]\d+) for each (.+))$/', $does, $m) && ! isset($asks)) {
            $count = $m[1] !== '' ? self::quantity($m[5]) : self::numberOf($m[8]);
            $count = $count === null || preg_match('/\bits:\w/', $count) ? null : str_replace('its:', 'self', $count);
            if ($count === null || ! self::isSteady($count)) {
                return false;
            }
            $size = $m[1] !== '' ? [$m[2] === 'X' ? (int) "{$m[1]}1" : 0, $m[4] === 'X' ? (int) "{$m[3]}1" : 0] : [(int) $m[6], (int) $m[7]];
            $result['anthem'][] = ['power' => $size[0], 'toughness' => $size[1], 'keywords' => [], 'other' => false, 'self' => true, 'if' => $if, 'per' => $count];

            return true;
        }
        // About one creature: itself, or what it is attached to.
        if (preg_match('/^(?:(CARDNAME)|[Ee]nchanted creature|[Ee]quipped creature) (.+)$/', $does, $m) && ! str_contains($does, ', where X is ')) {
            if ($m[1] === '' && ! $card->isAura() && ! $card->isEquipment()) {
                return false;
            }
            $bonus = array_values(self::bonus($m[2]) ?? [0, 0, self::restrictions($m[2])]);
            // Not a keyword a creature has: how it untaps and is cast is asked of the card.
            if ($bonus[2] === null || array_intersect($bonus[2], ["can't be countered"]) !== [] || isset($asks) && ! $settled && ! self::onlyCombat(...$bonus)) {
                return false;
            }
            $result['anthem'][] = ['power' => $bonus[0], 'toughness' => $bonus[1], 'keywords' => $bonus[2], 'other' => false, $m[1] !== '' ? 'self' : 'attached' => true, 'if' => $if] + ($asks ?? []);

            return true;
        }
        // About several: a bonus of its own, that waits for the condition.
        $probe = ['anthem' => []] + $result;
        if (self::anthem(ucfirst($does).'.', $probe) && count($probe['anthem']) === 1 && (! isset($asks) || self::onlyCombat(...array_values(array_intersect_key($probe['anthem'][0], ['power' => 0, 'toughness' => 0, 'keywords' => 0])))) && ! isset($probe['anthem'][0]['if']) && array_diff_key($probe, ['anthem' => true]) == array_diff_key($result, ['anthem' => true])) {
            $result['anthem'][] = $probe['anthem'][0] + ['if' => $if] + ($asks ?? []);

            return true;
        }
        // `As long as an opponent has cast a spell this turn, you may cast spells as though they had flash.`; see CommandText.
        $rules = str_contains($does, 'CARDNAME') || isset($asks) ? null : self::rulesIn(ucfirst($does).'.');
        if ($rules !== null && $rules->keywords !== [] && [$rules->triggered, $rules->anthem, $rules->costReductions] === [[], [], []]) {
            $result['anthem'][] = ['power' => 0, 'toughness' => 0, 'keywords' => $rules->keywords, 'other' => false, 'self' => true, 'if' => $if];

            return true;
        }

        return false;
    }

    /**
     * `CARDNAME's power is 5 or greater`, `enchanted creature has vigilance`: about one creature as it is now.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function aboutOne(string $text): ?string
    {
        return ($if = self::condition($text)) !== null && preg_match('/^(?:self|worn) \{[^{}]+\}$/', $if) ? $if : null;
    }

    /**
     * What a sentence does only under a condition, checked as it resolves:
     * `Draw a card if you control an artifact.`, `You lose 1 life unless …`.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function conditionalEffects(string $sentence): ?array
    {
        [$does, $if] = self::underCondition($sentence, self::condition(...), 'if|unless') ?? [null, ''];
        // `If X is 10 or more, also create …`: after what came before, as always.
        $does = $does === null ? null : (string) preg_replace('/^(CARDNAME )?also /', '$1', $does);
        if ($does === null || str_starts_with($does, 'instead') || str_ends_with($does, 'instead') || ($effects = self::sentenceEffects($does)) === null
            // `Draw a card and lose 1 life unless …` would not say how much waits.
            || ! str_starts_with($sentence, 'If ') && count($effects) !== 1
            || array_filter($effects, fn (array $effect) => isset($effect['ifCondition'])) !== []) {
            return null;
        }

        return array_map(fn (array $effect) => $effect + ['ifCondition' => $if], $effects);
    }
}
