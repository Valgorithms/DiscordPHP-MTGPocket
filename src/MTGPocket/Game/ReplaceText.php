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
 * Reads what happens instead of something that would happen to a player or
 * to what they make: drawing a card, gaining or losing life, creating a
 * token, a permanent entering, and losing the game.
 *
 * Each is one rule, kept among the triggered abilities with the event
 * `replaced`, which never triggers:
 * - `would`: `draw`, `gain`, `lose`, `create`, `enter` or `end`;
 * - `who`: `you`, `opp` or `any`, the player it would happen to;
 * - `holds`: a condition, asked of the permanent with the rule;
 * - `effects`: what its controller does instead, read as any other text;
 * - `may`: they can also let it happen;
 * - what else depends on what would happen: see each reader below.
 *
 * {@see Replacing} applies them. What prevents damage is read by
 * {@see PreventText}, and what goes elsewhere than to a graveyard by
 * {@see ElsewhereText}.
 *
 * @since 0.8.0
 */
trait ReplaceText
{
    /**
     * A line that is such a rule.
     *
     * @param string $line
     * @param array  $result Gets the rule.
     *
     * @return bool Whether it was one, and is read.
     */
    private static function replacing(string $line, array &$result): bool
    {
        if (! str_contains($line, ' would ')) {
            return false;
        }
        [$holds, $first] = [null, false];
        if (preg_match('/^As long as ([^,]+), if (.+)$/', $line, $m)) {
            [$holds, $said] = [$m[1], $m[2]];
        } elseif (preg_match('/^(?:If|(The first time|As long as CARDNAME is attached to a creature, the first time)) (.+)$/', $line, $m)) {
            $said = $m[2];
            $first = $m[1] !== '';
        } else {
            return false;
        }
        $rule = $first ? self::insteadOfTheFirstTokens($said) : self::insteadOfDrawing($said, $holds) ?? self::insteadOfLife($said, $holds) ?? self::insteadOfTokens($said) ?? self::insteadOfEntering($said) ?? self::insteadOfLosing($said);
        if ($rule === null) {
            return false;
        }
        if ($holds !== null) {
            $rule['holds'] = self::condition($holds);
            if ($rule['holds'] === null) {
                return false;
            }
        }
        $result['triggered'][] = ['text' => $line, 'event' => 'replaced'] + $rule + ['effects' => []];

        return true;
    }

    /** What is said to happen instead, without the word; null when it is not said. */
    private static function saysInstead(string $does): ?string
    {
        $does = (string) preg_replace(['/^instead /', '/ instead(?=[.,]|$)/'], '', $does, 1, $found);

        return $found === 1 ? $does : null;
    }

    /**
     * `you would draw a card while you have no cards in hand, draw two cards instead.`
     *
     * `but` is `first` when the first card of their draw step is drawn as
     * always, and `more` is how many are added to however many it would be.
     *
     * @param string      $said
     * @param string|null $holds Gets the condition that is said after what would happen.
     *
     * @return array|null
     */
    private static function insteadOfDrawing(string $said, ?string &$holds): ?array
    {
        if (! preg_match('/^(?<who>you|an opponent|a player) would draw (?:a card|(?<many>one or more cards))(?: while (?<while>[^,]+))?(?<but> except the first one (?:you|they) draw in each of (?:your|their) draw steps)?, (?<may>you may )?(?<does>.+)$/', $said, $m, PREG_UNMATCHED_AS_NULL)
            || ($does = self::saysInstead($m['does'])) === null) {
            return null;
        }
        $rule = ['would' => 'draw', 'who' => ['you' => 'you', 'an opponent' => 'opp', 'a player' => 'any'][$m['who']]] + ($m['but'] === null ? [] : ['but' => 'first']) + ($m['may'] === null ? [] : ['may' => true]);
        $holds = $m['while'] ?? $holds;
        if ($m['many'] !== null) {
            return preg_match('/^you draw that many cards plus (\w+)\.$/', $does, $more) && is_int($n = self::amount($more[1])) ? $rule + ['more' => $n] : null;
        }
        // Drawing nothing at all, and perhaps something else.
        if (preg_match('/^(?:(?:that player|you) skips? that draw|skip that draw)(?: and (.+)|(\.))$/', $does, $skip)) {
            $does = $skip[1];
        } elseif ($rule['who'] !== 'you') {
            // `a player would draw a card, that player exiles that card face up instead.`: done by that player, as `them`.
            // `… that player does as follows: …`: said as it would be to them.
            if (preg_match('/^that player does as follows: (.+)$/i', $does, $theirs)) {
                $does = $theirs[1];
            } elseif (! preg_match('/^(?:that player|they) (.+)$/i', $does, $theirs) || ($does = self::saidToYou($theirs[1])) === null) {
                return null;
            }
            $rule['them'] = true;
        }
        $effects = match ($does) {
            '' => [],
            'you win the game.' => [['type' => 'lose_game', 'each' => 'opponent']],
            default => self::effects(ucfirst($does)),
        };

        return $effects === null || array_filter($effects, fn (array $effect) => isset($effect['target'])) !== [] ? null : $rule + ['effects' => $effects];
    }

    /**
     * `an opponent would lose life during your turn, they lose twice that much life instead.`
     *
     * `times` is how many times as much, and `turned` makes a gain a loss.
     *
     * @param string      $said
     * @param string|null $holds
     *
     * @return array|null
     */
    private static function insteadOfLife(string $said, ?string &$holds): ?array
    {
        // `If a spell or ability would cause its controller to gain life, …`: not the damage of what has lifelink.
        if (preg_match('/^a spell or ability would cause its controller to gain life, that player loses that much life instead\.$/', $said)) {
            return ['would' => 'gain', 'who' => 'any', 'caused' => true, 'turned' => true];
        }
        // Enduring Angel: `If your life total would be reduced to 0 or less, instead transform CARDNAME and your life total becomes 3. Then if CARDNAME didn't transform this way, you lose the game.`
        if (preg_match('/^your life total would be reduced to 0 or less, instead transform CARDNAME and your life total becomes (\d+)\. Then if CARDNAME didn\'t transform this way, you lose the game\.$/', $said, $m)) {
            return ['would' => 'zero_life', 'who' => 'you', 'life' => (int) $m[1], 'transformSelf' => true, 'loseIfNot' => true];
        }
        if (! preg_match('/^(you|an opponent) would (gain|lose) life(?: (during your turn)| while ([^,]+))?, (?:you|they|that player) (gain|lose)s? (twice )?that much life instead\.$/', $said, $m) || ($m[2] === $m[5]) !== (($m[6] ?? '') !== '')) {
            return null;
        }
        $holds = ($m[3] ?? '') !== '' ? "it's your turn" : (($m[4] ?? '') !== '' ? $m[4] : $holds);

        return $m[2] === 'lose' && $m[5] === 'gain' ? null : ['would' => $m[2], 'who' => $m[1] === 'you' ? 'you' : 'opp'] + (($m[6] ?? '') !== '' ? ['times' => 2] : ['turned' => true]);
    }

    /**
     * `one or more creature tokens would be created under your control, those tokens plus a 1/1 white Soldier creature token are created instead.`
     *
     * `kind` is which tokens, `times` how many times as many are made, `as`
     * what each of them is instead (several are one of each), and `plus` what
     * is made besides, with `each` when it is as many.
     *
     * @param string $said
     *
     * @return array|null
     */
    private static function insteadOfTokens(string $said): ?array
    {
        if ($said === 'an opponent would create one or more tokens, those tokens are created under your control instead.') {
            return ['would' => 'create', 'who' => 'opp', 'steal' => true];
        }
        if (! preg_match('/^(?:one or more (?<kind>[\w ]+? )?tokens would be created under your control|you would create (?:one or more (?<kind2>[\w ]+? )?tokens|an? (?<list>[\w, ]+?) token)), (?<does>.+)$/', $said, $m, PREG_UNMATCHED_AS_NULL)
            || ($does = self::saysInstead((string) preg_replace('/^you may (?=instead create that many )/', '', rtrim($m['does'], '.'), 1, $may))) === null) {
            return null;
        }
        $made = function (string $what): ?array {
            $effects = self::sentenceEffects("Create {$what}");

            return $effects === null || count($effects) !== 1 || $effects[0]['type'] !== 'token' || ($effects[0]['amount'] ?? null) !== 1 || array_diff_key($effects[0], ['type' => 1, 'amount' => 1, 'token' => 1]) !== [] ? null : $effects[0]['token'];
        };
        $rule = ['would' => 'create', 'who' => 'you'];
        // `you may instead create that many … tokens or that many … tokens`: asked as they would be created; see Replacing::asksOtherTokens().
        if ($may > 0) {
            $what = array_map(fn (string $what) => $made('a '.str_replace(' tokens', ' token', $what)), preg_split('/(?:^create| or) that many /', $does, -1, PREG_SPLIT_NO_EMPTY));

            return $m['kind'] !== null || $m['kind2'] !== null || $m['list'] !== null || in_array(null, $what, true) ? null : $rule + ['may' => $what];
        }
        if ($m['list'] !== null) {
            // `a Clue, Food, or Treasure token`
            $names = preg_split('/, or |, | or /', $m['list']);
            $as = array_map(fn (string $name) => $made("a {$name} token"), $names);

            return $does !== 'create one of each' || in_array(null, $as, true) ? null : $rule + ['kind' => implode('|', array_map(self::typeSelector(...), $names)), 'as' => $as];
        }
        $kind = trim((string) ($m['kind'] ?? $m['kind2']));
        if ($kind !== '') {
            $type = self::whichPermanents($kind);
            if ($type === null) {
                return null;
            }
            $rule['kind'] = $type;
        }
        $does = (string) preg_replace(['/^create /', '/ are created$/'], '', $does, 1, $found);
        if ($found !== 1) {
            return null;
        }
        if (preg_match('/^(twice|three times) that many of those tokens$/', $does, $times)) {
            return $rule + ['times' => $times[1] === 'twice' ? 2 : 3];
        }
        if (preg_match('/^those tokens plus (?:(that many) (.+)|an additional (.+)|(an? .+))$/', $does, $plus, PREG_UNMATCHED_AS_NULL)) {
            $what = $made($plus[4] ?? 'a '.str_replace(' tokens', ' token', $plus[2] ?? $plus[3]));

            return $what === null ? null : $rule + ['plus' => $what] + ($plus[1] === null ? [] : ['each' => true]);
        }
        if (preg_match('/^that many (.+)$/', $does, $as)) {
            $what = $made('a '.str_replace(' tokens', ' token', $as[1]));

            return $what === null ? null : $rule + ['as' => [$what]];
        }

        return null;
    }

    /**
     * `you would create one or more tokens each turn, you may instead create that many tokens that are copies of enchanted permanent.`
     *
     * @param string $said Without `The first time`.
     *
     * @return array|null
     */
    private static function insteadOfTheFirstTokens(string $said): ?array
    {
        return preg_match('/^you would create one or more tokens each turn, you may instead create that many tokens that are copies of (?:enchanted|equipped) \w+\.$/', $said) !== 1 ? null
            : ['would' => 'create', 'who' => 'you', 'first' => true, 'may' => ['host']];
    }

    /**
     * `a nontoken creature would enter and it wasn't cast, exile it instead.`
     *
     * `kind` is what it would be, `uncast` that it was not cast, and `how` what
     * happens: it is exiled, enters under `your control`, or `attacking`.
     *
     * @param string $said
     *
     * @return array|null
     */
    private static function insteadOfEntering(string $said): ?array
    {
        if (! preg_match('/^an? (?<token>nontoken )?(?<kind>[\w ]+?)(?<whose> you control)? would enter(?: the battlefield)?(?<theirs> under an opponent\'s control)?(?<uncast> and it wasn\'t cast)?(?: while (?<while>[^,]+))?, (?<does>.+)\.$/', $said, $m, PREG_UNMATCHED_AS_NULL)
            || ($does = self::saysInstead($m['does'])) === null || ($kind = self::whichPermanents($m['kind'])) === null) {
            return null;
        }
        $how = ['exile it' => 'exiled', 'it enters under your control' => 'yours', 'it enters tapped and attacking' => 'attacking'][$does] ?? null;
        $holds = $m['while'] === null ? null : self::condition($m['while']);
        if ($how === null || $m['while'] !== null && $holds === null) {
            return null;
        }

        return ['would' => 'enter', 'who' => $m['whose'] !== null ? 'you' : ($m['theirs'] !== null ? 'opp' : 'any'), 'kind' => $kind, 'how' => $how]
            + ($m['token'] === null ? [] : ['nontoken' => true]) + ($m['uncast'] === null ? [] : ['uncast' => true]) + ($holds === null ? [] : ['holds' => $holds]);
    }

    /** `you would lose the game, instead exile CARDNAME and your life total becomes equal to your starting life total.` */
    private static function insteadOfLosing(string $said): ?array
    {
        if (! preg_match('/^you would lose the game, instead (.+)\.$/', $said, $m)) {
            return null;
        }
        $effects = [];
        foreach (preg_split('/(?: and|, then) (?=draw |your life )/', $m[1]) as $does) {
            $read = self::effects(ucfirst($does).'.') ?? (($alone = self::alone(ucfirst($does).'.', 'Sorcery'))->unsupported === [] ? $alone->effects : null);
            if ($read === null || array_filter($read, fn (array $effect) => ! in_array($effect['type'], ['exile', 'draw', 'gy_shuffle', 'life_becomes', 'set_life'], true) || isset($effect['target'])) !== []) {
                return null;
            }
            array_push($effects, ...$read);
        }

        return ['would' => 'end', 'who' => 'you', 'effects' => $effects];
    }
}
