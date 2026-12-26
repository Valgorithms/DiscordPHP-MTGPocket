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
 * Reads `Otherwise`: `Draw a card if you control a Snail. Otherwise, …`,
 * `If it's tapped, … Otherwise, …`, `… as long as it's a Human. Otherwise, …`.
 *
 * It is written as a condition of its own, `If untrue: you control a Snail,
 * …`, which every wording with a condition then reads. As a condition it is
 * `ELSE …`, and is not asked again once the first one was: only one of the
 * two can happen, whatever the first changes. See {@see Game::runSteps()}.
 *
 * What a condition says of `it` is written as `that one is {selector}` for
 * what a trigger is about, and `prior one is {selector}` for the target
 * before it; which object that is, is told as the effects are known.
 *
 * @since 0.8.0
 */
trait OtherwiseText
{
    /**
     * A text with the condition that `Otherwise` leaves out.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function otherwise(string $text): ?string
    {
        if (substr_count($text, 'Otherwise, ') !== 1 || ! preg_match('/^(?<before>(?:.+?\. )??)(?<first>[^.]+)\. Otherwise, (?<else>.+)$/s', $text, $m) || substr_count($m['before'].$m['first'], '"') % 2 === 1) {
            return null;
        }
        if (preg_match('/^If you do, /i', $m['first'])) {
            return "{$m['before']}{$m['first']}. If you don't, {$m['else']}";
        }
        if (preg_match('/^If you win, /i', $m['first'])) {
            // Pulling Teeth: `target player discards two cards. Otherwise, that player discards a card.`
            return "{$m['before']}{$m['first']}. ".(str_starts_with($m['else'], 'that player ') ? 'If untrue: you win' : "If you don't win").", {$m['else']}";
        }
        if (preg_match('/^If you win the flip, /i', $m['first'])) {
            return "{$m['before']}{$m['first']}. If you lose the flip, {$m['else']}";
        }
        // `If it was a creature card, X. If it was a land card, Y. Otherwise, Z`: Z only for neither.
        if (preg_match('/(?:^|\. )If (it (?:was|is)|it\'s) an? (\w+) card, [^.]+\. $/', $m['before'], $one) && preg_match('/^If (it (?:was|is)|it\'s) an? (\w+) card, /', $m['first'], $other) && $one[1] === $other[1]) {
            return "{$m['before']}{$m['first']}. If untrue: {$other[1]} a {$one[2]} or {$other[2]} card, {$m['else']}";
        }
        $if = self::underCondition(ucfirst((string) preg_replace('/^Then /', '', $m['first'])), fn (string $if): ?string => self::condition($if) !== null || self::aboutIt($if) !== null ? $if : null, 'if');

        return $if === null ? null : "{$m['before']}{$m['first']}. If untrue: {$if[1]}, {$m['else']}";
    }

    /**
     * What a text with `Otherwise` reads as: all of what follows waits for it.
     *
     * @param string $text
     *
     * @return array[]|null
     */
    private static function otherwiseEffects(string $text): ?array
    {
        // `Sacrifice a creature. If you can't, …`: whenever it was not done.
        if (preg_match("/^[^\"]+\. If you can't, /", $text) && ! preg_match('/\b(?:you may|search|pay) /i', $text)) {
            return self::effects(str_replace(". If you can't, ", ". If you don't, ", $text));
        }
        $effects = ($said = self::otherwise($text)) === null ? null : self::effects($said);
        $alone = preg_match('/\bOtherwise, [^."]+\.?$/', $text) === 1 && str_contains((string) $said, 'If untrue: ');

        return $effects !== null && $alone && ! str_starts_with($effects[array_key_last($effects)]['ifCondition'] ?? '', 'ELSE ') ? null : $effects;
    }

    /**
     * An ability that holds under a condition, and another otherwise, as two
     * lines: `Enchanted creature gets +2/+2 as long as it's a Human.
     * Otherwise, it can't attack or block.`
     *
     * @param string $line
     *
     * @return string[]
     */
    private static function otherwiseLines(string $line): array
    {
        if (! preg_match("/^(?<who>CARDNAME|(?:Enchanted|Equipped) (?:creature|permanent)) (?<does>[^.\"]+?) (?:as long as (?<if>[^.\"]+)|(?<turn>during your turn))\\. Otherwise, (?<else>[^.\"]+)\\.$/", $line, $m)
            && ! preg_match('/^As long as (?<if>[^,."]+), it (?<does>[^."]+)(?<turn>)\. Otherwise, (?<else>[^."]+)\.$/', $line, $m)) {
            return [$line];
        }
        $who = $m['who'] ?? (preg_match('/\b(?:enchanted|equipped) \w+/', $m['if'], $one) ? ucfirst($one[0]) : 'CARDNAME');
        $it = lcfirst($who) === 'cARDNAME' ? 'CARDNAME' : lcfirst($who);
        $if = ($m['turn'] ?? '') !== '' ? "it's your turn" : (string) preg_replace(["/^it's (?=an? |[a-z]+$)/", '/^it (?=has |is )/', '/^its (?=\w)/', '/\bon it$/'], ["{$it} is ", "{$it} ", "{$it}'s ", "on {$it}"], $m['if']);
        $if = (string) preg_replace('/^(CARDNAME has .+ counters?) on CARDNAME$/', '$1 on it', $if);
        $else = (string) preg_replace('/^it (?=\w)/', "{$who} ", $m['else']);

        // `Otherwise, prevent all damage that would be dealt by enchanted creature.`
        $other = str_starts_with($else, 'prevent ') ? "As long as untrue: {$if}, {$else}." : ucfirst($else)." as long as untrue: {$if}.";

        return self::staticCondition($if) === null ? [$line] : ["{$who} {$m['does']} as long as {$if}.", $other];
    }

    /**
     * Whether `that creature` or `it` in a sentence can be the target that was
     * said before: not `that land` after `any target`.
     *
     * @param string $sentence
     * @param string $before
     *
     * @return bool
     */
    private static function isAboutTarget(string $sentence, string $before): bool
    {
        return ! preg_match('/\b[Ii]f (?:that|the) (land|creature|artifact|enchantment|planeswalker)(?:\'s)? /', $sentence, $m) || str_contains($before, 'chosen')
            || preg_match("/\\btarget [^.]*\\b(?:{$m[1]}|permanent)s?\\b/i", $before) === 1 || $m[1] !== 'land' && preg_match('/\b(?:any|other) target\b|\btarget \{|\b[Tt]arget [^.]*\b[A-Z]/', $before) === 1;
    }

    /**
     * What a sentence asks about `it`, with whom that is.
     *
     * @param string $text
     * @param string $who  `that`, what a trigger is about, or `prior`, the target before.
     *
     * @return string
     */
    private static function askingAbout(string $text, string $who): string
    {
        // `If the amount of mana spent to cast that spell was less than its mana value, …`
        if ($who === 'prior') {
            $text = (string) preg_replace('/(?<=\b[Ii]f )([^,.]*? spent to cast )that spell\b/', '$1PRIOR', $text);
            // `If that player has more life than you, …`: asked with that player as `you`.
            $text = (string) preg_replace_callback('/(?<=\b[Ii]f )(?:that player|its controller) (?<does>[^,.]+)(?=, |[.]|$)/', function (array $m): string {
                $if = self::whoThat($m['does']);

                // What was done `this way`, and who is poisoned, is asked in its own way.
                return $if === null || preg_match('/[,.]| OR |^(?!NOT ).*\bdid |\bpoison /', $if) ? $m[0]
                    // Nobody has more than themselves: `than you` is about another player.
                    : 'prior seat is '.str_replace(' AND ', ' AND prior seat ', (str_ends_with($m['does'], ' than you') ? 'apart ' : '').$if);
            }, $text);
        }

        return (string) preg_replace_callback('/(?<=\b[Ii]f )(?<untrue>untrue: )?(?<if>(?:it|its|that|the|THAT\'s) [^.]+?|it\'s [^.]+?|(?:you(?: don\'t)? control|you controlled|an opponent control(?:s|led)) (?:it|that (?!spell)\w+))(?=, | or if |[.]|$)/', function (array $m) use ($text, $who): string {
            $what = self::aboutIt($m['if']);
            // `If that creature has haste and CARDNAME doesn't have haste, …`: the rest is asked on its own.
            if ($what === null && preg_match('/^(?<it>.+?)(?<also> and (?:CARDNAME|you|the gift|an opponent) .+)$/', $m['if'], $two) && ($what = self::aboutIt($two['it'])) !== null) {
                return "{$m['untrue']}{$who} one is {$what}{$two['also']}";
            }

            // `… if it's an instant card`: the card it is now, not the face-down creature it was.
            if ($what !== null && ($who === 'that' || str_contains($text, 'you may turn that permanent face up')) && preg_match("/^it's an? [^,]+ card$/", $m['if'])) {
                $what = '{'.Selector::ofCard(substr($what, 1, -1)).'}';
            }

            return $what === null ? $m[0] : "{$m['untrue']}{$who} one is {$what}";
        }, $text);
    }

    /**
     * What is done with a card in a graveyard that was chosen before: `Return
     * that card to the battlefield tapped`, `Put it into your hand`.
     *
     * @param string  $sentence
     * @param array[] $effects  What came before.
     *
     * @return array[]|null
     */
    private static function withThatCard(string $sentence, array $effects): ?array
    {
        // Of several targets, the one that was chosen last.
        $aimed = array_slice(array_values(array_filter($effects, fn (array $effect) => isset($effect['target']))), -1);
        $sentence = (string) preg_replace('/^(return (?:it|that card|the chosen card)) from your graveyard (?=to )/i', '$1 ', $sentence);
        if (count($aimed) !== 1 || $aimed[0]['type'] !== 'chosen' || ! preg_match('/card|^\\??graveyard\\b/', $aimed[0]['target']) || ! preg_match('/^(?:return|put) (?:it|that card|the chosen card) (?<where>(?:to|onto|into|on top of) .+)$/i', $sentence, $m)) {
            return null;
        }
        $top = str_starts_with($m['where'], 'on top');
        $found = self::sentenceEffects($top ? "Put target creature card from your graveyard {$m['where']}" : 'Return target creature card from your graveyard '.preg_replace('/^(?:onto|into) /', 'to ', $m['where']));

        return count($found ?? []) !== 1 || ($found[0]['target'] ?? null) !== 'creature_card_yours' ? null : [['sameTarget' => true] + array_diff_key($found[0], ['target' => true])];
    }

    /**
     * `Sacrifice CARDNAME. If you do, …`, with nothing to choose: whether
     * there was anything to do it to. `If you don't` is the opposite.
     *
     * @param string  $sentence
     * @param array[] $effects  What came before.
     *
     * @return string|null The sentence with that condition said.
     */
    private static function whetherDone(string $sentence, array $effects): ?string
    {
        $last = $effects[array_key_last($effects) ?? -1] ?? null;
        // `You may exile target creature. If you do, …`: choosing the target is choosing to.
        if ($last === null || self::isFreeChoice($last) || ($last['may'] ?? false) || in_array($last['type'], ['exile', 'bounce'], true) && isset($last['target']) && $last['target'][0] !== '?' || ! preg_match("/^If (?:you|(?<they>they)) (?<not>do|don't), (?<does>.+)$/s", $sentence, $m) || $m['they'] !== '' && $last['type'] !== 'control') {
            return null;
        }
        $deed = ['control' => 'taken', 'exchange' => 'taken', 'sacrifice' => 'sacrificed', 'discard' => 'discarded', 'exile' => 'exiled', 'exile_transformed' => 'exiled', 'bounce' => 'returned', 'bottom_self' => 'tucked', 'remove_counters' => 'removed', 'move_counters' => 'removed', 'tap' => isset($last['several']) ? 'tapped' : null, 'return_card' => ($last['fromMilled'] ?? false) ? 'returned' : null][$last['type']] ?? null;
        // `Discard a card. If you do, CARDNAME deals damage equal to that card's mana value to …`
        $m['does'] = $deed === 'discarded' ? (string) preg_replace("/\bthat card's (?=mana value\b|power\b)/", "the discarded card's ", $m['does']) : $m['does'];
        if ($m['not'] === 'do') {
            return $deed === null || isset($last['ifCondition']) ? null : "If done: {$deed}, {$m['does']}";
        }
        $done = array_search($last['ifCondition'] ?? '', array_map(fn (string $deed) => self::doneCondition("done: {$deed}"), ['exiled' => 'exiled'] + array_combine(array_keys(self::DEEDS_DONE), array_keys(self::DEEDS_DONE))), true);
        if ($done !== false) {
            return "If untrue: done: {$done}, {$m['does']}";
        }

        return $deed === null || isset($last['ifCondition']) ? null : "If untrue: done: {$deed}, {$m['does']}";
    }

    /**
     * A sentence that happens only under a condition, about what the ones
     * before it did: `Choose target creature. If it's tapped, put a stun
     * counter on it.`
     *
     * @param string   $sentence
     * @param string[] $before
     * @param array[]  $effects  What those read as.
     *
     * @return array[]|null
     */
    private static function underPrior(string $sentence, array $before, array $effects): ?array
    {
        $done = self::whetherDone($sentence, $effects);
        // `If you control a Forest, those creatures …`: nothing it asks is about what came before.
        $asks = $done === null && ($effects === [] || preg_match('/^(?:Then )?if (?!it\'s (?:not )?(?:your turn|day|night)\b)(?:it|its|that|the|those|they|them)\b/i', $sentence)) && (array_column($effects, 'target') === [] || ! self::isAboutTarget($sentence, implode('. ', $before)));
        if ($asks || in_array('top', array_column($effects, 'type'), true) && ! preg_match('/^(?:If untrue: |Then if that player has )/', $sentence) || preg_match('/\binstead\b/', $sentence)) {
            return null;
        }
        [$does, $if] = self::underCondition(self::askingAbout(ucfirst((string) preg_replace(['/^Then (?=if )/', '/^Also (?=.* if )/'], '', $done ?? $sentence)), 'prior'), self::condition(...), 'if') ?? ['', ''];
        if ($does === '') {
            return null;
        }
        $does = (string) preg_replace('/^(CARDNAME |it |they |that \w+ |those \w+ )?also /', '$1', $does);
        // `If CARDNAME was kicked, it deals 3 damage to that player.`: the spell does.
        // `If {W} was spent to cast CARDNAME, the creature gains haste until end of turn.`
        $does = (string) preg_replace('/^the (creature|permanent) (?=gains |gets )/', 'that $1 ', $does);
        $does = preg_match('/^If CARDNAME(?:\'s)? /', $sentence) ? (string) preg_replace('/^it (?=deals )/', 'CARDNAME ', $does) : $does;
        // `…, that creature doesn't untap during its controller's next untap step.`: an effect of its own then.
        if (preg_match("/^(?:it|(?:that|the chosen) \\w+) doesn't untap during its controller's next untap step$/", $does) && array_column($effects, 'target') !== []) {
            return [['type' => 'freeze', 'sameTarget' => true, 'ifCondition' => $if]];
        }
        $all = self::effects(implode('. ', [...$before, ucfirst($does)]).'.');
        // `Then if …, put two +1/+1 counters on that token.`: once it is made, not as it is.
        $then = array_slice($all ?? [], 0, count($effects)) == $effects ? array_slice($all ?? [], count($effects)) : self::aboutThose($does, $effects) ?? [];
        // `Tap target creature. If it's your turn, put a stun counter on it.`: together they would be one effect, so it is read after something else.
        if ($then === [] && count($aimed = array_column($effects, 'target')) === 1) {
            $chosen = self::effects('Choose target '.(in_array($aimed[0], self::CREATURE_KINDS, true) || str_contains($aimed[0], 'creature') ? 'creature' : 'permanent').'. '.ucfirst($does).'.');
            $then = ($chosen[0]['type'] ?? null) === 'chosen' ? array_slice($chosen, 1) : [];
        }
        if ($then === [] || array_filter($then, fn (array $effect) => isset($effect['ifCondition'])) !== []) {
            return null;
        }

        return array_map(fn (array $effect) => $effect + ['ifCondition' => $if], $then);
    }

    /**
     * What is done to a target only if something is true of it: `Destroy
     * target creature if it has mana value 2 or less`. Any such target can be
     * chosen; it is asked as this resolves.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function ifItsTarget(string $sentence): ?array
    {
        if (! preg_match("/^(?<does>[^.]*\btarget [^.]+?) if (?<if>(?:it|its|it's|that \w+) .+)$/", $sentence, $m) || preg_match('/ if |\binstead\b/', $m['does']) || substr_count(strtolower($m['does']), 'target ') !== 1) {
            return null;
        }
        // `… if it's a creature or if {G}{W} was spent to cast CARDNAME`
        $if = [];
        foreach (explode(' or if ', $m['if']) as $at => $one) {
            $asks = preg_match('/^its controller is poisoned$/', $one) ? 'If poisoned one prior' : self::askingAbout("If {$one}", 'prior');
            $if[] = $at > 0 || $asks !== "If {$one}" ? self::condition(substr($asks, 3)) : null;
        }
        $if = in_array(null, $if, true) ? null : implode(' OR ', $if);
        $found = $if === null ? null : self::effects(ucfirst($m['does']).'.');
        if ($found === null || ! isset($found[0]['target']) || isset($found[0]['distinctTargets']) || array_filter($found, fn (array $effect) => isset($effect['ifCondition'])) !== []) {
            return null;
        }

        return array_map(fn (array $effect) => ['ifCondition' => isset($effect['target']) ? str_replace(['prior {', 'prior seat '], ['aimed {', 'aimed seat '], $if) : $if] + $effect, $found);
    }
}
