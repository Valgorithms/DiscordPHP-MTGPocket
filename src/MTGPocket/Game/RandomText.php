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
 * Reads what is chosen at random: cards from a graveyard or a hand,
 * permanents and targets.
 *
 * It is read as what is done to all of them, or to one of them, with how
 * many are picked in `random`; the engine picks with the seed of the game
 * ({@see Game::atRandom()}), so a replay picks the same.
 *
 * @since 0.8.0
 */
trait RandomText
{
    /**
     * One wording for what several say.
     *
     * @param string[] $sentences
     *
     * @return string[]
     */
    private static function sayingAtRandom(array $sentences): array
    {
        // `{1}: If CARDNAME is suspected, put a +1/+1 counter on it. Otherwise, suspect it.`: nothing else is named.
        if (! preg_match('/\b(?:target|token|card|top|reveal)/', $all = implode('. ', $sentences)) && preg_match('/^If CARDNAME (?:is|has|isn\'t) /', $sentences[0] ?? '')) {
            $sentences = array_map(fn (string $sentence) => (string) preg_replace('/\bit\b/', 'CARDNAME', $sentence), $sentences);
        }
        [$said, $revealed] = [[], false];
        for ($i = 0; $i < count($sentences); $i++) {
            // With two players, an opponent chosen at random is the opponent.
            $sentence = str_replace('target opponent chosen at random', 'target opponent', $sentences[$i]);
            if (preg_match('/^(.*, )?choose an opponent at random$/i', $sentence, $m) && preg_match('/^(CARDNAME attacks) that player (this (?:combat|turn) if able)$/', $sentences[$i + 1] ?? '', $attacks)) {
                $said[] = ($m[1] ?? '')."{$attacks[1]} {$attacks[2]}";
                $i++;

                continue;
            }
            // `CARDNAME deals 2 damage to each opponent. Those players each discard two cards at random.`: with two players, the one opponent.
            if (preg_match('/ to each opponent$/', $sentences[$i - 1] ?? '')) {
                $sentence = (string) preg_replace('/^Those players each (\w+) /', 'Each opponent $1s ', $sentence);
            }
            // `Creatures your opponents control get -2/-0 until end of turn. If any of them are suspected, they're no longer suspected.`
            if (preg_match('/^creatures( you control| your opponents control)? /i', $sentences[$i - 1] ?? '', $m)) {
                $sentence = (string) preg_replace('/^If any of them are suspected, they\'re /', 'All suspected creatures'.($m[1] ?? '').' are ', $sentence);
            }
            // `Create a 2/1 black Skeleton creature token and suspect it.`
            if (preg_match('/^((?:.*, )?create an? .+? token[^.]*?),? and suspect it$/i', $sentence, $m)) {
                array_push($said, $m[1], 'Suspect the new token');

                continue;
            }
            // `That player discards a card at random. If the player does, …`, `If the player can't, …`
            if (preg_match('/\bdiscards \w+ cards?(?: at random)?$/', $sentences[$i - 1] ?? '')) {
                $sentence = (string) preg_replace(["/^If (?:the player|they|that player) can't, /", '/^If (?:the player|they|that player) does?, they (\w+) /'], ['If untrue: done: discarded, ', 'If done: discarded, that player $1s '], $sentence);
            }
            $revealed = $revealed || preg_match('/\breveals? [\w ,-]*?cards? at random from (?:their|your) hand\b/', $sentence) === 1;
            $said[] = ! $revealed ? $sentence : (string) preg_replace(["/\\bthat card's (?=mana value|power|toughness)/", "/^If (?:it's|that card is) (an? [^,]*?card), /"], ["the revealed card's ", 'If $1 was revealed this way, '], $sentence);
        }

        return $said;
    }

    /**
     * A text whose random choices are said in other words than the rest: `Choose a creature at random that attacked this turn. Destroy that
     * creature.`, `choose one at random. Create a red and white creature token with those characteristics.` and what those are.
     */
    private static function randomInWords(string $text): string
    {
        if (! str_contains($text, ' at random')) {
            return $text;
        }
        $text = (string) preg_replace(
            [
                '/\bChoose (an? \w+) at random (that [^.]+)\. (Destroy|Exile) that \w+\./',
                '/, then reorder your graveyard as you choose\./',
            ],
            ['$3 $1 $2 chosen at random.', '.'],
            $text
        );

        return (string) preg_replace_callback(
            '/\bchoose one at random\. Create an? (?<hue>[a-z ]+) creature token with those characteristics\.(?<modes>(?:\n• \d+\/\d+ [^\n]+)+)/u',
            fn (array $m) => 'choose one at random —'.preg_replace('/\n• (\d+\/\d+) ((?:[A-Z]\w+ ?)+)(?= with )(.+?)\.?$/mu', "\n• Create a \$1 {$m['hue']} \$2 creature token\$3.", $m['modes']),
            $text
        );
    }

    /**
     * Whether effects begin with one about a target that was never chosen,
     * or need a target at random, which only a trigger gets without a player
     * having to name it.
     *
     * @param array[] $effects
     * @param bool    $trigger
     *
     * @return bool
     */
    private static function aimless(array $effects, bool $trigger = false): bool
    {
        return ($effects[0]['sameTarget'] ?? false) || ! $trigger && array_column($effects, 'atRandom') !== [];
    }

    /**
     * A spell read whole whose effects are {@see aimless()} is not read after all.
     *
     * @param CardDefinition       $card
     * @param array<string, mixed> $parsed
     *
     * @return array<string, mixed>
     */
    public static function withAim(CardDefinition $card, array $parsed): array
    {
        return $parsed['unsupported'] !== [] || ! self::aimless($parsed['effects']) ? $parsed : ['effects' => [], 'unsupported' => [$card->text]] + $parsed;
    }

    /**
     * A sentence that picks at random.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function atRandom(string $sentence): ?array
    {
        if (! str_contains($sentence, 'at random')) {
            return null;
        }
        // `Return two creature cards at random from your graveyard to your hand.`, `Exile a permanent card from your graveyard at random.`
        if (preg_match("/^(?<verb>return|put|exile) (?<n>\\w+) (?:(?<what>[^.]+?) )?cards?(?<with> with [^.]+?)?(?<at> at random)? from (?<from>your graveyard|each opponent's graveyard)(?<late> at random)?(?<to>.*)$/i", $sentence, $m)
            && (($m['at'] ?? '') !== '') !== ($m['late'] !== '') && ! str_contains($m['to'], 'at random')) {
            $n = $m['n'] === 'X' ? 'X' : self::amount(strtolower($m['n']));
            $kind = $m['what'].$m['with'] === '' ? '' : self::cardKind($m['what'], $m['with']);
            if ($n === null || $kind === null) {
                return null;
            }
            $yours = $m['from'] === 'your graveyard';
            $moved = self::movedFromGraveyard(strtolower($m['verb']), ['all' => self::WHOSE_GRAVEYARD[$yours ? 'your' : "an opponent's"].($kind === '' ? '' : '&'.Selector::ofCard($kind))], $m['to'], $yours, $m['what']);

            return $moved === null ? null : [$moved + ['random' => $n]];
        }
        if (preg_match('/^(?:(?<who>target player|target opponent|each player|each opponent) reveals|reveal) (?<n>\w+) cards? at random from (?:their|your) hand$/i', $sentence, $m)) {
            $n = $m['n'] === 'X' ? 'X' : self::amount(strtolower($m['n']));
            $who = strtolower($m['who'] ?? '');

            return $n === null ? null : [['type' => 'reveal_random', 'amount' => $n] + match (true) {
                $who === '' => [],
                str_starts_with($who, 'each') => ['each' => substr($who, 5)],
                default => ['target' => self::TARGETS[$who]],
            }];
        }
        // `Choose a creature at random, then destroy the rest.`
        if (preg_match('/^choose (?:an? )(?<what>[^.,]+?) at random, then (?<does>destroy|exile|sacrifice) the rest$/i', $sentence, $m)) {
            $kind = self::whatFits($m['what']);

            return $kind === null ? null : [['type' => strtolower($m['does']), 'all' => $kind, 'random' => -1]];
        }
        // `CARDNAME deals 2 damage to any target chosen at random.`
        if (preg_match('/^(?<does>.*\btarget\b[^.]*?),? chosen at random$/i', $sentence, $m)) {
            $found = self::sentenceEffects($m['does']);

            return $found === null || count(array_column($found, 'target')) !== 1 || array_column($found, 'atRandom') !== [] ? null
                : array_map(fn (array $effect) => isset($effect['target']) ? $effect + ['atRandom' => true] : $effect, $found);
        }
        // `CARDNAME deals 7 damage to a creature an opponent controls chosen at random.`
        if (preg_match('/^(?<does>[^.]*?)\ban? (?<what>[^.,]+?)(?<whose> an opponent controls| you control|)(?<after>) chosen at random$/i', $sentence, $m) && ($kind = self::whatFits($m['what'])) !== null) {
            $found = self::sentenceEffects("{$m['does']}target permanent");
            $found ??= self::sentenceEffects("{$m['does']}target creature");
            if ($found === null || count($found) !== 1 || ! isset($found[0]['target']) || $found[0]['target'][0] === '?') {
                return null;
            }

            return [array_diff_key($found[0], ['target' => true]) + ['among' => $kind.[' an opponent controls' => '&opp', ' you control' => '&you', '' => ''][$m['whose']], 'random' => 1]];
        }

        return null;
    }
}
