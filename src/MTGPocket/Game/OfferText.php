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
 * Reads what other players may do, and what follows: `Any opponent may
 * sacrifice a creature of their choice. If a player does, tap CARDNAME.`,
 * `Target opponent may have you draw a card. If they don't, …`.
 *
 * It is the effect `unless` of {@see UnlessText}, with `paid` for what follows
 * when a player does and `else` for what follows when nobody does. What is
 * about the player who was asked has `thatPlayer`; {@see Unless} says who.
 *
 * @since 0.1.0
 */
trait OfferText
{
    /** Who may do something, besides you. */
    private const string OFFERED = "target opponent|target player|any opponent|an opponent|any player|each opponent|each player|defending player|(?:that|the) (?:creature|spell|permanent|land|artifact)'s controller|its controller";

    /** Verbs that do not just take an `s`. */
    private const array SAID_OF_THEM = ['have' => 'has', 'search' => 'searches', 'do' => 'does', 'can\'t' => 'can\'t', 'may' => 'may', 'untap' => 'untaps', 'scry' => 'scries', 'don\'t' => 'doesn\'t'];

    /**
     * @param string $text One or more sentences.
     *
     * @return array[]|null
     */
    private static function offered(string $text): ?array
    {
        if (! str_contains($text, ' may ')) {
            return null;
        }
        // `Each player may …, then each opponent who didn't draws a card.`: not of all who were asked.
        if (preg_match('/\beach (player|opponent) may\b.*\beach (?!\1)(?:player|opponent) who\b/is', strtolower($text))) {
            return null;
        }
        $text = self::sayingWhoDid($text);
        if (! preg_match('/^(?:(?<before>.+?\.) (?:Then )?)?(?<doing>doing )?(?<who>'.self::OFFERED.') may (?<does>[^."]+)\.?(?<after> .+)?$/is', $text, $m) || ($m['before'] ?? '') !== '' && preg_match('/\b(?:may|If)\b/', $m['before'])) {
            return null;
        }
        $follows = self::followsOffer(trim($m['after'] ?? ''));
        // `Choose target spell. Its controller may exile it.`: what was chosen.
        $ways = match (true) {
            $follows === null => null,
            $m['does'] === 'exile it' && str_ends_with(strtolower($m['who']), 'controller') => [['text' => $m['does'], 'mana' => '', 'items' => [], 'done' => [['type' => 'exile', 'sameTarget' => true]]]],
            default => self::waysToDo($m['does'], ($m['doing'] ?? '') !== ''),
        };
        if ($ways === null) {
            return null;
        }
        $who = strtolower($m['who']);
        $effect = ['type' => 'unless'] + match (true) {
            isset(self::UNLESS_WHO[$who]) => self::UNLESS_WHO[$who],
            str_starts_with($who, 'each ') => ['each' => substr($who, 5)],
            default => ['sameTarget' => true, 'whose' => 'controller'],
        } + ['text' => rtrim(ucfirst(trim(substr($text, strlen($m['before'] ?? '')))), '.'), 'ways' => $ways, 'else' => $follows['else']] + ($follows['paid'] === [] ? [] : ['paid' => $follows['paid']]);
        // `If no one does, target player draws three cards.`: chosen as it goes on the stack.
        $aimed = array_column([...$follows['paid'], ...$follows['else']], 'target');
        if ($aimed !== []) {
            if (count($aimed) > 1 || ! isset($effect['any'])) {
                return null;
            }
            $effect['target'] = $aimed[0];
            foreach (['paid', 'else'] as $part) {
                if (isset($effect[$part])) {
                    $effect[$part] = array_map(fn (array $one) => isset($one['target']) ? ['sameTarget' => true] + array_diff_key($one, ['target' => true]) : $one, $effect[$part]);
                }
            }
        }
        $before = ($m['before'] ?? '') === '' ? [] : self::effects($m['before']);
        if ($before === null || isset($effect['whose']) && array_column($before, 'target') === [] || ! isset($effect['whose']) && str_ends_with($m['does'], ' damage to it')) {
            return null;
        }

        return [...$before, $effect];
    }

    /** `Each player who doesn't loses 3 life.` as `If they don't, that player loses 3 life.` */
    private static function sayingWhoDid(string $text): string
    {
        $which = fn (string $word): string => str_ends_with($word, "n't") ? "If they don't" : 'If they do';

        return (string) preg_replace_callback_array([
            "/(?:, then|\\.(?: Then)?) each (?:player|opponent) who (does|doesn't|didn't|did) (?=\\w+s\\b)/i" => fn (array $m) => '. '.$which($m[1]).', that player ',
            "/\\.(?: Then)? ([^.]*? to )each (?:player|opponent) who (does|doesn't|didn't|did)\\b[^.]*/i" => fn (array $m) => '. '.$which($m[2]).", {$m[1]}that player",
            "/\\. For each (?:player|opponent) who (does|doesn't|didn't|did), /" => fn (array $m) => '. '.$which($m[1]).', ',
        ], $text);
    }

    /**
     * What follows an offer, when it is taken and when it is not.
     *
     * @param string $text
     *
     * @return array{paid: array[], else: array[]}|null
     */
    private static function followsOffer(string $text): ?array
    {
        $follows = ['paid' => [], 'else' => []];
        $if = "If (?:they|that player|the player|that opponent|a player|an opponent|any player) (?:do|does), |(?:If (?:they|that player|the player|that opponent|no one|no player|no opponent) (?:don't|doesn't|do|does), |Otherwise, )";
        while ($text !== '') {
            if (! preg_match("/^(?<if>{$if})(?<does>.+?)(?=$| (?:{$if}))/s", $text, $m)) {
                return null;
            }
            $part = preg_match("/n't, $|^Otherwise|^If no /", $m['if']) ? 'else' : 'paid';
            if ($follows[$part] !== [] || ($effects = self::doneByOther($m['does']) ?? self::doneByOther($m['does'], true)) === null) {
                return null;
            }
            $follows[$part] = $effects;
            $text = ltrim(substr($text, strlen($m[0])));
        }

        return $follows;
    }

    /**
     * What is said with `they` for a player who was asked, as effects with
     * `thatPlayer` where they are about that player.
     *
     * @param string $does
     * @param bool   $doing
     *
     * @return array[]|null
     */
    private static function doneByOther(string $does, bool $doing = false): ?array
    {
        $said = (string) preg_replace_callback("/\\b(they) (\\w+(?:'t)?)\\b(?: and (\\w+)(?= (?:\\w+ cards?|\\w+ life)\\b))?/i", fn (array $m) => 'that player '.self::saidOfThem($m[2]).(isset($m[3]) ? ' and '.self::saidOfThem($m[3]) : ''), $does);
        $said = (string) preg_replace(['/\b(?:that|the) player\b/', '/\bThat player\b/', '/\b(damage (?:equal to [^.]+? )?to) them\b/'], ['target player', 'Target player', '$1 target player'], $said);
        $effects = self::effects(ucfirst($said)) ?? ($doing ? self::effects("Doing {$said}") : null);
        if ($effects === null || self::aimless($effects)) {
            return null;
        }

        return ! preg_match('/\btarget player\b/i', $said) || preg_match('/\btarget player\b/i', $does) ? $effects : self::aboutThatPlayer($effects, true);
    }

    /** A verb said of one player: `they lose`, `that player loses`. */
    private static function saidOfThem(string $verb): string
    {
        return self::SAID_OF_THEM[$verb] ?? "{$verb}s";
    }

    /**
     * What a player may do, each way on its own: a cost, or something done by them or to them.
     *
     * @param string $does
     * @param bool   $doing Whether to read it as said to them, when it is not read otherwise; see {@see DoneByText}.
     *
     * @return array<int, array{text: string, mana: string, items: array[], then?: array[]}>|null
     */
    private static function waysToDo(string $does, bool $doing): ?array
    {
        // What `it` is was said before: `Its controller may sacrifice it.`
        if (preg_match('/^(?!have |pay )(?:may )?\w+ (?:it|them|that \w+|those \w+)\b/', $does)) {
            return null;
        }
        if (! preg_match('/^have |^draw |^put /', $does) && ($ways = self::waysToPay(str_replace('their life, rounded up', 'their life rounded up', $does))) !== null) {
            return $ways;
        }
        // `Its controller may have CARDNAME deal 1 damage to it.`: see offered(), which asks that player about it.
        if (preg_match('/^have CARDNAME deal (\w+) damage to it$/', $does, $m) && is_int($n = self::amount($m[1]))) {
            return [['text' => $does, 'mana' => '', 'items' => [], 'done' => [['type' => 'damage', 'amount' => $n, 'sameTarget' => true]]]];
        }
        $done = match (true) {
            // `have you draw a card`, `have you put that card into your graveyard`
            (bool) preg_match('/^have you (.+)$/', $does, $m) => self::effects(ucfirst($m[1]).'.'),
            // `have CARDNAME deal 4 damage to them`
            (bool) preg_match('/^have (CARDNAME|it) (\w+) (.+)$/', $does, $m) => self::doneByOther("CARDNAME {$m[2]}s {$m[3]}."),
            default => self::doneByOther((string) preg_replace_callback('/^(\w+)(.*?)(?: and (draw|discard|lose|gain|shuffle|put)\b(.*))?$/', fn (array $m) => 'that player '.self::saidOfThem($m[1]).$m[2].(isset($m[3]) ? ' and '.self::saidOfThem($m[3]).$m[4] : ''), $does).'.', $doing),
        };
        if ($done === null || $done === [] || self::aimless($done) || array_column($done, 'target') !== []) {
            return null;
        }

        return [['text' => str_replace([' to them', 'have you ', 'their '], [' to you', 'let your opponent ', 'your '], $does), 'mana' => '', 'items' => [], 'done' => $done]];
    }
}
