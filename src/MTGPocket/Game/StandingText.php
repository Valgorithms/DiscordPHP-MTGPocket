<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Game;

/**
 * Reads the standing rules of a turn, each as a made-up keyword that
 * {@see Standing} asks for:
 *
 * - `enter tapped {selector}`: `Nonbasic lands your opponents control enter tapped.`;
 * - `has riot {selector}`: `Nontoken creatures you control have riot.`;
 * - `untaps along {selector}`: `Untap all artifacts you control during each other player's untap step.`;
 * - `no legend rule {selector}`, `skips any upkeep step`, `lives on you`, `draws one opp`, `draws none any`, `counters none any`, `most attackers you 2`, `more lands any 1`;
 * - `hasty {selector}`: `You may activate abilities of creatures you control as though those creatures had haste.`;
 * - `unguarded you {selector}`, `unguarded opp players`: whose hexproof the spells and abilities of a player pass by;
 * - `ward sleeps {selector}`, `withers any`, `infected you`: ward that doesn't trigger, damage dealt as though with wither or infect;
 * - `equips free you`, `equips at once you`, `way free cycling you`: what is paid with {0}, or done at any time;
 * - `way less plot 2`, `foretells always you`: `Plotting cards from your hand costs {2} less.`;
 * - `boasts twice you`, `damage stays {selector}`: boasting, and what cleanup steps leave as it is;
 * - `hand size you is 10`, `hand size opp less 2`: `Each opponent's maximum hand size is reduced by two.`
 *
 * @since 0.8.0
 */
trait StandingText
{
    /** How those keywords begin, for CommandText::RULES. */
    private const string STANDS = 'devoted$|life paid by exile |lands buried safely |powers up again |connives after a draw |flanks more |exhausts again |stations by toughness \\{|modular more |loyal more |costs least |attack (?:all|once) |loyal on \{|contraptions two |scries first there entering \{|has riot \{|enter (?:un)?tapped \{|untaps few |no legend rule \{|skips |lives on |boasts twice |damage stays \{|draws one |draws none |counters (?:none|poison) |most (?:attackers|blockers) |more lands |untaps along \{|hand size |hasty \{|unguarded |ward sleeps \{|withers any|infected |spared |equips (?:free|at once) |way (?:free|less) |foretells always |shows (?:own|first) |unpaid |unsacrificed \{|lethal by power \{';

    /**
     * A line that is such a rule.
     *
     * @param string $line
     *
     * @return string|null
     */
    private static function standingRule(string $line): ?string
    {
        $line = (string) preg_replace('/\.$/', '', $line);
        if (str_contains($line, '. ')) {
            return null;
        }
        if (preg_match('/^(?:each |all )?(?<which>.+?) enters?(?: the battlefield)? (?<how>(?:un)?tapped)$/i', $line, $m) && ! str_starts_with($line, 'CARDNAME')) {
            $which = self::whichPermanents(lcfirst($m['which'])) ?? self::whichPermanents($m['which']);

            return $which === null ? null : "enter {$m['how']} {{$which}}";
        }
        if (preg_match('/^Lethal damage dealt to (?<which>.+?) is determined by their power rather than their toughness$/', $line, $m)) {
            return ($which = self::whichPermanents($m['which'])) === null ? null : "lethal by power {{$which}}";
        }
        // `Nontoken creatures you control have riot.`: asked as each of them enters; see Entering.
        if (preg_match('/^(?<which>.+?) have riot$/', $line, $m)) {
            $which = self::whichPermanents(lcfirst($m['which'])) ?? self::whichPermanents($m['which']);

            return $which === null ? null : "has riot {{$which}}";
        }
        if (preg_match('/^The "legend rule" doesn\'t apply(?: to (?<which>.+))?$/', $line, $m)) {
            $which = match ($m['which'] ?? '') {
                '' => 'any',
                // Brothers Yamazaki.
                'permanents with this name' => 'called_is_#self,named',
                default => self::whichPermanents($m['which']),
            };

            return $which === null ? null : "no legend rule {{$which}}";
        }
        if ($line === 'If a creature an opponent controls attacks, all creatures that opponent controls attack if able') {
            return 'attack all opp';
        }
        // A battle its attacker protects doesn't count, but only a creature told to attack one does.
        if ($line === 'Each opponent must attack you or a planeswalker you control with at least one creature each combat if able') {
            return 'attack once opp';
        }
        if (preg_match('/^(?<which>.+?) aren\'t put into their owners\' graveyards for having 0 loyalty$/', $line, $m)) {
            return ($which = self::whichPermanents(lcfirst($m['which']))) === null ? null : "loyal on {{$which}}";
        }
        if ($line === 'If damage would be dealt to CARDNAME, instead that damage is dealt, but all other damage already dealt to it is healed') {
            return 'heals on damage';
        }
        if ($line === 'If you would pay life while your library has at least that many cards in it, exile that many cards from the top of your library instead') {
            return 'life paid by exile you';
        }
        if ($line === 'If a creature you control would explore, instead you scry 1, then that creature explores') {
            return 'scries first you';
        }
        // No card a deck can hold assembles a Contraption, so nothing asks this.
        if ($line === 'If a creature you control would connive, instead you draw a card, then that creature connives') {
            return 'connives after a draw you';
        }
        if ($line === 'If a Rigger you control would assemble a Contraption, it assembles two Contraptions instead') {
            return 'contraptions two you';
        }
        // Carth the Lion; see Costs::loyaltyCost().
        if (preg_match('/^Planeswalkers\' loyalty abilities you activate cost an additional \[\+(\d+)\] to activate$/', $line, $m)) {
            return "loyal more you {$m[1]}";
        }
        // `Each spell that would cost less than three mana to cast costs three mana to cast.`
        if (preg_match('/^Each spell that would cost less than (\w+) mana to cast costs \1 mana to cast$/', $line, $m) && is_int($n = self::amount($m[1]))) {
            return "costs least any {$n}";
        }
        // Altar of the Pantheon; see Game::devotion().
        if ($line === 'Your devotion to each color and each combination of colors is increased by one') {
            return 'devoted';
        }
        // Of a line that says both, WordingText makes two.
        if (preg_match('/^Spells and abilities your opponents control can\'t cause you to (sacrifice permanents|discard cards)$/', $line, $m)) {
            return 'spared '.strtok($m[1], ' ').' you';
        }
        if ($line === "Land cards in graveyards can't be the targets of spells or abilities your opponents control") {
            return 'lands buried safely you';
        }
        if ($line === 'Each power-up ability of permanents you control can be activated an additional time') {
            return 'powers up again you';
        }
        // Cavalry Master.
        if (preg_match('/^(?<which>.+) with flanking have flanking$/', $line, $m)) {
            return ($which = self::whichPermanents(lcfirst($m['which']))) === null ? null : "flanks more {{$which}}";
        }
        // Elvish Refueler.
        if ($line === "During your turn, as long as you haven't activated an exhaust ability this turn, you may activate exhaust abilities as though they haven't been activated") {
            return 'exhausts again you';
        }
        // Tapestry Warden.
        if (preg_match('/^Each (?<which>.+?) stations permanents using its toughness rather than its power$/', $line, $m)) {
            return ($which = self::whichPermanents($m['which'])) === null ? null : "stations by toughness {{$which}}";
        }
        // Zabaz, the Glimmerwasp.
        if ($line === 'If a modular triggered ability would put one or more +1/+1 counters on a creature you control, that many plus one +1/+1 counters are put on it instead') {
            return 'modular more you';
        }
        if ($line === 'Creatures you control can boast twice during each of your turns rather than once') {
            return 'boasts twice you';
        }
        if (preg_match('/^Damage isn\'t removed from (?:(?<self>CARDNAME)|(?<which>.+)) during cleanup steps$/', $line, $m)) {
            $which = $m['self'] !== '' ? 'not:other' : self::whichPermanents($m['which']);

            return $which === null ? null : "damage stays {{$which}}";
        }
        // `You can't sacrifice Treasure tokens.`: for nothing.
        if (preg_match('/^You can\'t sacrifice (?<which>[^,.]+)$/', $line, $m)) {
            return ($which = self::whichPermanents($m['which'].' you control')) === null ? null : "unsacrificed {{$which}}";
        }
        // What casting or activating can't cost.
        if (preg_match('/^Players can\'t (?:(?<life>pay life)|sacrifice (?<which>[^,.]+?)) to cast spells or (?:to )?activate abilities(?<but> that aren\'t mana abilities)?$/', $line, $m)) {
            $which = $m['life'] !== '' ? 'any' : self::whichPermanents($m['which']);

            return $which === null ? null : 'unpaid '.($m['life'] !== '' ? 'life' : 'sacrifice').(isset($m['but']) ? ' nomana' : ' ever')." {{$which}}";
        }
        $whose = ['you' => 'you', 'players' => 'any', 'each player' => 'any', 'each opponent' => 'opp', 'your opponents' => 'opp'];
        if (preg_match('/^(?:(?<who>players|each player|each opponent|your opponents) )?skips? (?:your|their) (?:(?<what>upkeep|draw|untap) steps?|(?<phase>main|combat) phases)$/i', $line, $m)) {
            return 'skips '.$whose[strtolower($m['who'] ?: 'you')].(isset($m['phase']) ? " {$m['phase']} phase" : " {$m['what']} step");
        }
        if (preg_match('/^(?<who>you|players|each player|each opponent|your opponents) (?:(?<lives>don\'t lose the game for having 0 or less life)|can\'t draw more than one card each turn)$/i', $line, $m)) {
            return (($m['lives'] ?? '') !== '' ? 'lives on ' : 'draws one ').$whose[strtolower($m['who'])];
        }
        if (preg_match('/^(?<who>you|players|each player|each opponent|your opponents) can\'t draw cards$/i', $line, $m)) {
            return 'draws none '.$whose[strtolower($m['who'])];
        }
        if (preg_match('/^(?<who>you|players|each player|each opponent|your opponents) can\'t get (?<poison>poison )?counters$/i', $line, $m)) {
            return (isset($m['poison']) ? 'counters poison ' : 'counters none ').$whose[strtolower($m['who'])];
        }
        // `If you would get one or more poison counters, instead you get one poison counter and you can't get additional poison counters this turn.`
        if (preg_match('/^If you would get one or more poison counters, instead you get one poison counter and you can\'t get additional poison counters this turn$/', $line)) {
            return 'counters poison_once you';
        }
        // Thran Portal, of itself; see ManaSources::readyWays().
        if (preg_match('/^Mana abilities of CARDNAME cost an additional (\d+) life to activate$/', $line, $m)) {
            return "mana abilities take {$m[1]} life";
        }
        // Of the permanent itself; see Game::declareAttackers().
        if ($line === 'No more than one creature can attack CARDNAME each combat') {
            return 'attacked by one';
        }
        // `No more than two creatures can attack you each combat.`
        if (preg_match('/^No more than (?<n>\w+) creatures? can (?<what>attack|block)(?<you> you)? each combat$/', $line, $m) && is_int($n = self::amount($m['n'])) && ($m['what'] === 'attack' || ! isset($m['you']))) {
            return "most {$m['what']}ers ".(isset($m['you']) ? 'you' : 'any')." {$n}";
        }
        if (preg_match('/^(?<who>you|each player) may play (?<n>an|two|three) additional lands? on each of (?:your|their) turns$/i', $line, $m)) {
            return 'more lands '.$whose[strtolower($m['who'])].' '.self::amount($m['n']);
        }
        if (preg_match('/^untap (?:(?<self>CARDNAME)|(?:all|each) (?<which>.+)) during each (?:other player|opponent)\'s untap step$/i', $line, $m)) {
            $which = $m['self'] !== '' ? 'not:other' : self::whichPermanents($m['which']);

            return $which === null ? null : "untaps along {{$which}}";
        }
        if (preg_match('/^(?<who>you|players|each player|each opponent|your opponents) can\'t untap more than (?<n>\w+) (?<which>.+) during (?:your|their) untap steps?$/i', $line, $m)) {
            $which = self::whichPermanents($m['which']);

            return $which === null || ! is_int($n = self::amount($m['n'])) ? null : 'untaps few '.$whose[strtolower($m['who'])]." {$n} {{$which}}";
        }
        if (preg_match('/^You may activate abilities of (?<which>.+?) as though (?:those creatures|they) had haste$/', $line, $m)) {
            return ($which = self::whichPermanents($m['which'])) === null ? null : "hasty {{$which}}";
        }
        // `Creatures your opponents control with hexproof can be the targets of spells and abilities you control as though they didn't have hexproof.`
        if (preg_match('/^(?<which>.+?) can be the targets of spells and abilities(?<yours> you control)? as though they didn\'t have hexproof$/', $line, $m)) {
            $by = isset($m['yours']) ? 'you' : 'any';
            if (strtolower($m['which']) === 'your opponents') {
                return "unguarded {$by} players";
            }
            $which = self::whichPermanents(lcfirst($m['which']));

            return $which === null ? null : "unguarded {$by} {{$which}}";
        }
        if (preg_match('/^Ward abilities of (?<which>.+) don\'t trigger$/', $line, $m)) {
            return ($which = self::whichPermanents($m['which'])) === null ? null : "ward sleeps {{$which}}";
        }
        if (preg_match('/^you may activate equip abilities any time you could cast an instant$/i', $line)) {
            return 'equips at once you';
        }
        if (preg_match('/^you may pay \{0\} rather than pay (?:the equip cost of the first equip ability you activate each turn|(?<way>cycling) costs|the (?<of>echo) cost for permanents you control)$/i', $line, $m)) {
            return ($m['way'] ?? '').($m['of'] ?? '') === '' ? 'equips free you' : 'way free '.$m['way'].($m['of'] ?? '').' you';
        }
        if (preg_match('/^(?<way>foretell|plot)t?ing cards from your hand costs \{(?<n>\d+)\} less$/i', $line, $m)) {
            return 'way less '.strtolower($m['way'])." {$m['n']}";
        }
        if (preg_match('/^Ninjutsu abilities you activate cost \{(\d+)\} less to activate$/', $line, $m)) {
            return "way less ninjutsu {$m[1]}";
        }
        // Keranos, God of Storms: told as `one:shown` as it is drawn.
        if (preg_match('/^Reveal the first card you draw (?:each turn|(?<own>on each of your turns))$/', $line, $m)) {
            return isset($m['own']) ? 'shows own you' : 'shows first you';
        }
        if ($line === 'Your opponents reveal each card they draw') {
            return 'shows each opp';
        }
        if ($line === 'You may foretell cards from your hand on any player\'s turn') {
            return 'foretells always you';
        }
        if (preg_match('/^All damage is dealt (?:as though its source had wither|(?<you>to you) as though its source had infect)$/i', $line, $m)) {
            return isset($m['you']) ? 'infected you' : 'withers any';
        }
        if (! preg_match('/^(?<whose>your|each player\'s|each opponent\'s|your opponents\') maximum hand sizes? (?:is|are) (?<how>increased by |reduced by |equal to |)(?<n>.+)$/i', $line, $m)) {
            return null;
        }
        $n = self::amount($m['n']);
        $n = is_int($n) ? (string) $n : ($m['how'] === 'equal to ' ? self::quantity($m['n']) : null);
        $whose = match (strtolower($m['whose'])) {
            'your' => 'you',
            "each player's" => 'any',
            default => 'opp',
        };

        return $n === null ? null : "hand size {$whose} ".(['increased by ' => 'more', 'reduced by ' => 'less'][$m['how']] ?? 'is')." {$n}";
    }
}
