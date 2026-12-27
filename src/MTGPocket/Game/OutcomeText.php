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
 * Reads what makes a player win or lose the game, or gives them poison
 * counters: `each opponent gets a poison counter`, `you win the game`.
 *
 * Wherever a player can lose life they can get poison counters, become the
 * monarch or lose the game, so such a phrase in an unread line is swapped for losing an amount of
 * life no card names, the card is read again (see {@see CombatText::ruledAgain()}),
 * and the effects that lose that much become `poison`, `monarch` and `lose_game`.
 *
 * @since 0.8.0
 */
trait OutcomeText
{
    /** Phrases {@see withoutOutcomes()} may swap. */
    private const string OUTCOMES = '/\bgets? \w+ poison counters?\b|\bdeals (?:combat )?damage to [^.]*, [^.]*\bgets? that many poison counters\b|\bwho has \w+ or more poison counters\b|\b(?:wins?|loses?) the game\b|\bbecomes? the monarch\b|\bventures? into\b|\bslows? down\b|\bsheds? every counter\b|\brises? to nine\b|\bsifts? through time\b|\bscrambles? the battlefield\b|\btakes? the initiative\b|\bwho has the initiative\b|\b(?:repeats?|begins?) this process\b|\bexchanges? hand and\b|\brecruits?\b|\bloses? all unspent mana\b|\blets? you (?:control them during their next|choose)\b/i';

    /** The life lost that stands for winning, by an opponent, and for losing. */
    private const int WINNING = 98000;

    private const int LOSING = 97000;

    /** The life lost that stands for no poison counters; each adds one. */
    private const int POISON = 96000;

    /** The life lost that stands for becoming the monarch. */
    private const int CROWNING = 95000;

    /** What else a player does, by the life lost that stands for it: the words, and the effect. See {@see Dungeons}. */
    private const array DEEDS_OF_LIFE = [
        94000 => ['venture into the dungeon', ['type' => 'venture']],
        94001 => ['venture into Undercity', ['type' => 'venture', 'into' => 'Undercity']],
        93000 => ['take the initiative', ['type' => 'initiative']],
        94010 => ['repeat this process once', ['type' => 'repeat', 'again' => 1]],
        94011 => ['repeat this process two more times', ['type' => 'repeat', 'again' => 2]],
        94012 => ['repeat this process six more times', ['type' => 'repeat', 'again' => 6]],
        94013 => ['repeat this process X more times', ['type' => 'repeat', 'again' => 'X']],
        94014 => ['repeat this process X times in all', ['type' => 'repeat', 'inAll' => 'X']],
        94015 => ['repeat this process', ['type' => 'repeat']],
        94016 => ['begin this process anew', ['type' => 'round']],
        94017 => ['get that many poison counters', ['type' => 'poison', 'amount' => '#X', 'xIs' => 'that_many']],
        // `You control target player during that player's next turn.`, said of that player; see Steering.
        94031 => ['let you control them during their next turn with an extra turn after it', ['type' => 'steer', 'extra' => true]],
        94032 => ['let you control them during their next turn', ['type' => 'steer']],
        94033 => ['let you control them during their next combat phase', ['type' => 'steer', 'during' => 'combat']],
        // `You choose which creatures block this turn and how those creatures block.`, said of whoever would.
        94034 => ['let you choose which creatures attack this turn', ['type' => 'direct', 'what' => 'attack']],
        94035 => ['let you choose how creatures block this turn', ['type' => 'direct', 'what' => 'block']],
        94036 => ['let you choose how creatures block this combat', ['type' => 'direct', 'what' => 'block', 'during' => 'combat']],
        // `reduce that opponent's speed by 1`, not below 1.
        94039 => ['slow down', ['type' => 'slow']],
        94043 => ['shed every counter for now', ['type' => 'shed_counters']],
        // Vraska, Betrayal's Sting: as many as are missing, or none.
        94044 => ['rise to nine poison counters', ['type' => 'poison', 'amount' => '#own', 'ownIs' => '9 - poison you']],
        94040 => ['lose all unspent mana', ['type' => 'drain_pool']],
        // `Exchange your hand and graveyard.`; see TextParser::REWORDED.
        94041 => ['exchange hand and graveyard', ['type' => 'exchange_zones', 'with' => 'graveyard']],
        // Timesifter and Scrambleverse; see Turns and Control.
        94045 => ['sift through time', ['type' => 'sift']],
        94046 => ['scramble the battlefield', ['type' => 'scramble']],
        94042 => ['exchange hand and library', ['type' => 'exchange_zones', 'with' => 'library']],
        94020 => ['recruit', ['type' => 'done_by', 'says' => 'Draw a card, then discard a card. If you discarded a nonland card this way, create a 1/1 white Human Soldier creature token.']],
    ];

    /** That each opponent can venture into a dungeon only once each turn. */
    public const string VENTURE_ONCE = 'opponents venture once';

    /**
     * A line with its outcomes swapped for losing life.
     */
    private static function withoutOutcomes(string $line): string
    {
        $line = self::withoutTurns(self::withoutOwnChoices(self::withoutShares($line)));
        // A quoted ability is read on its own.
        if (! preg_match(self::OUTCOMES, $line) || str_contains($line, '"')) {
            return $line;
        }
        // Two players: the one opponent has them, or nothing happens.
        $line = (string) preg_replace(['/^((?:[A-Z][a-z]+ — )?)Each opponent who (has \w+ or more poison counters) /u', '/^(.+, )each opponent who (has \w+ or more poison counters) /'], ['$1If an opponent $2, each opponent ', '$1if an opponent $2, each opponent '], $line);
        $line = (string) preg_replace_callback('/\b(get(s?)) (\w+) poison counters?\b/', fn (array $m) => is_int($n = self::amount($m[3])) ? "lose{$m[2]} ".(self::POISON + $n).' life' : $m[0], $line);
        // Not the event, `Whenever you become the monarch`.
        $line = (string) preg_replace('/(?<!Whenever you |Whenever an opponent )\bbecome(s?) the monarch\b/', 'lose$1 '.self::CROWNING.' life', $line);
        $line = (string) preg_replace_callback('/^Each opponent can\'t venture into the dungeon more than once each turn\.$/', fn (array $m): string => 'CARDNAME has '.self::swapRule([self::VENTURE_ONCE], fn (string $name) => $name, $m[0]).'.', $line);
        foreach (self::DEEDS_OF_LIFE as $n => [$words]) {
            [$verb, $rest] = explode(' ', "{$words} ", 2);
            $rest = $rest === '' ? '' : ' '.rtrim($rest);
            // Not the event, `Whenever you take the initiative`.
            $line = (string) preg_replace(["/(?<!Whenever )\\byou {$verb}{$rest}\\b/", '/\b'.ucfirst($verb)."{$rest}\\b/", "/(?<!Whenever )\\bYou {$verb}{$rest}\\b/", "/\\b{$verb}s{$rest}\\b/", "/(?<!Whenever you )\\b{$verb}{$rest}\\b/"], ["you lose {$n} life", "You lose {$n} life", "You lose {$n} life", "loses {$n} life", "you lose {$n} life"], $line);
        }
        // Two players: the other one has it.
        $line = str_replace('Whenever you attack the player who has the initiative, ', 'Whenever you attack, if an opponent has the initiative, ', $line);
        $line = (string) preg_replace(['/\byou win the game\b/', '/\bYou win the game\b/', '/\b(loses?) the game\b/'], ['each opponent loses '.self::WINNING.' life', 'Each opponent loses '.self::WINNING.' life', '$1 '.self::LOSING.' life'], $line);

        // `When CARDNAME has twenty or more charge counters on it, …`: once it does (rule 603.8).
        return (string) preg_replace('/^When CARDNAME has (\w+ or more) (\S+) counters on it, /', 'Whenever one or more $2 counters are put on CARDNAME, if CARDNAME has $1 $2 counters on it, ', $line);
    }

    /**
     * What was read, with the outcomes where losing life stood for them.
     *
     * @param array $read What was read, or a part of it.
     *
     * @return array|null Null when one ended up where it would not be understood.
     */
    private static function withOutcomes(array $read): ?array
    {
        if (($read['type'] ?? null) === 'lose_life' && is_int($n = $read['amount'] ?? null) && ($n > self::POISON || $n === self::CROWNING || self::deedOfLife($n) !== null)) {
            // `for each`, `where X is …`: not read about these.
            if (isset($read['per']) || isset($read['times']) && $n < self::TAKING && $n >= self::ADDING) {
                return null;
            }

            $read = match (true) {
                self::deedOfLife($n) !== null => self::spelledOut(self::deedOfLife($n)[1]) + array_diff_key($read, ['amount' => true]),
                $n >= self::LOSING => ['type' => 'lose_game'] + array_diff_key($read, ['amount' => true]),
                $n === self::CROWNING => ['type' => 'monarch'] + array_diff_key($read, ['amount' => true]),
                default => ['type' => 'poison', 'amount' => $n - self::POISON] + $read,
            };
        }
        foreach ($read as $key => $value) {
            if (is_array($value)) {
                if (($read[$key] = self::withOutcomes($value)) === null) {
                    return null;
                }
            } elseif (is_string($value) && preg_match('/\b(?:8\d|9[0-8])\d{3}\b/', $value)) {
                $read[$key] = (string) preg_replace_callback(
                    '/(each opponent |you (?=lose 90))?\b(lose(s?)) ((?:8\d|9[0-8])\d{3}) life\b/i',
                    fn (array $m) => match (true) {
                        (int) $m[4] >= self::ADDING && (int) $m[4] < self::SKIPPING && ($deed = self::deedOfLife((int) $m[4])) !== null => ($m[1] === 'You ' ? ucfirst($deed[0]) : $deed[0]),
                        ($deed = self::deedOfLife((int) $m[4])) !== null => $m[1].preg_replace('/^\w+/', "\$0{$m[3]}", $deed[0]),
                        (int) $m[4] === self::WINNING => ($m[1][0] === 'E' ? 'You' : 'you').' win the game',
                        (int) $m[4] === self::CROWNING => "{$m[1]}become{$m[3]} the monarch",
                        (int) $m[4] === self::LOSING => "{$m[1]}{$m[2]} the game",
                        default => "{$m[1]}get{$m[3]} ".((int) $m[4] === self::POISON + 1 ? 'a poison counter' : (int) $m[4] - self::POISON.' poison counters'),
                    },
                    $value
                );
                // `You may repeat this process`, which was `You may you lose …`.
                $read[$key] = str_replace('ou may you ', 'ou may ', (string) $read[$key]);
            } elseif (is_int($value) && ($value > self::POISON || $value === self::CROWNING || self::deedOfLife($value) !== null) && $value <= self::WINNING) {
                return null;
            }
        }

        return $read;
    }

    /** A word for several things in a row, such as `recruit`, with what they are. */
    private static function spelledOut(array $effect): array
    {
        return isset($effect['says']) ? ['does' => self::effects($effect['says']) ?? []] + array_diff_key($effect, ['says' => true]) : $effect;
    }

    /**
     * `Target player draws three cards, loses 3 life, and mills two cards.`: one after the other, by the same player.
     *
     * @return array[]|null
     */
    private static function severalDeeds(string $sentence): ?array
    {
        $deed = '(?:discards|loses|mills|draws|sacrifices|gains) [^,]+?';
        if (! preg_match("/^(?<who>(?:target|each) (?:player|opponent)) (?<deeds>{$deed}(?:, {$deed})+),? (?:and|then|and then) (?<last>{$deed})$/i", $sentence, $m)) {
            return null;
        }
        $effects = [];
        foreach ([...explode(', ', $m['deeds']), $m['last']] as $deed) {
            $found = self::sentenceEffects("{$m['who']} {$deed}");
            if ($found === null || count($found) !== 1) {
                return null;
            }
            $effects[] = $effects !== [] && isset($found[0]['target']) ? ['sameTarget' => true] + array_diff_key($found[0], ['target' => true]) : $found[0];
        }

        return $effects;
    }

    /**
     * What any number of players do, who are targets: `Any number of target
     * players each draw two cards.` In a game of two that is up to two of
     * them, and up to one opponent.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function severalPlayers(string $sentence): ?array
    {
        if (! preg_match('/^any number of target (?<who>player|opponent)s each (?<does>.+)$/i', $sentence, $m)) {
            return null;
        }
        $verbs = 'discard|draw|lose|gain|mill|sacrifice|exile|create|scry|reveal|return|get';
        $does = (string) preg_replace("/(?:^|(?<= and )|(?<=, then )|(?<=, ))(?:{$verbs})\\b/", '$0s', $m['does']);
        $found = $does === $m['does'] ? null : self::sentenceEffects("Target {$m['who']} {$does}");
        if (count($aimed = array_column($found ?? [], 'target')) !== 1 || $aimed[0] !== $m['who'] || ! isset($found[0]['target'])) {
            return null;
        }
        $found[0]['target'] = "?{$aimed[0]}";

        return $m['who'] === 'opponent' ? $found : [['distinctTargets' => 2] + $found[0], ...array_slice($found, 1), ...$found];
    }
}
