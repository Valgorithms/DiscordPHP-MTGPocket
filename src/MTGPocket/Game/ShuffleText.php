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
 * What is shuffled into whose library: an object (`Target creature's owner
 * shuffles it into their library`), the effect `shuffle_in`; what is in some
 * of a player's zones (`Each player shuffles their hand, graveyard, and all
 * permanents they own into their library`), the effect `gy_shuffle` with
 * `from`; or cards that the player chooses, the effect `edict`.
 *
 * Which objects is read as for an effect that exiles or returns them.
 *
 * @since 0.8.0
 */
trait ShuffleText
{
    private const string SHUFFLERS = 'target player|target opponent|each player|each opponent|you';

    /**
     * What a sentence about one card says of it in other words, before it is read.
     *
     * @param string $line
     *
     * @return string
     */
    private static function shufflingItself(string $line): string
    {
        if (! str_contains($line, 'huffle')) {
            return $line;
        }

        return (string) preg_replace([
            // `When CARDNAME is put into a graveyard from the battlefield, its owner shuffles it into their library.`: it can be nothing else.
            '/^((?:When(?:ever)? CARDNAME|At [^,.]+, if CARDNAME) [^,.]+, )its owner shuffles it into their library\b/',
            '/(?<=, |: )CARDNAME\'s owner shuffles it into their library(?=\.)/',
            '/\bCARDNAME\'s owner shuffles it into their library(?=\.)/',
            '/\bChoose (up to \w+ target cards?) in graveyards\. The owners of those cards shuffle them into their libraries\b/',
        ], ['$1shuffle CARDNAME into its owner\'s library', 'shuffle CARDNAME into its owner\'s library', 'Shuffle CARDNAME into its owner\'s library', 'Shuffle $1 from graveyards into their owners\' libraries'], $line);
    }

    /**
     * What a sentence shuffles into a library.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function shufflesIn(string $sentence): ?array
    {
        if (preg_match('/^(?:(?<who>'.self::SHUFFLERS.') )?shuffles? (?:your|their) library$/i', $sentence, $m)) {
            return [['type' => 'gy_shuffle', 'amount' => null, 'from' => []] + self::whoShuffles($m['who'] ?? '')];
        }
        // `Target player puts all the cards from their graveyard on the bottom of their library in a random order.`
        if (preg_match('/^(?:(?<who>'.self::SHUFFLERS.') )?puts? (?:all (?:the )?)?cards from (?:your|their) graveyard on the bottom of (?:your|their) library in a random order$/i', $sentence, $m)) {
            return [['type' => 'gy_shuffle', 'amount' => null, 'from' => ['graveyard'], 'under' => true] + self::whoShuffles($m['who'] ?? '')];
        }
        // `When CARDNAME is put into a graveyard from anywhere, its owner shuffles their graveyard into their library.`
        if (preg_match('/^its owner shuffles their graveyard into their library$/i', $sentence)) {
            return [['type' => 'gy_shuffle', 'amount' => null, 'owner' => true]];
        }
        // `The owner of target creature shuffles it into their library`, `Enchanted creature's owner shuffles it into their library`
        if (preg_match('/^(?:the owner of (?<of>(?:up to one )?(?:other )?target .+)|(?<one>(?:up to one )?(?:other )?target .+|enchanted \w+|equipped \w+)\'s owner) shuffles it into their library$/i', $sentence, $m)) {
            return self::putIntoLibrary(($m['of'] ?? '') !== '' ? $m['of'] : $m['one']);
        }
        if (! preg_match('/^(?:(?<who>'.self::SHUFFLERS.') )?shuffles? (?<what>.+) into (?<whose>your|their|its owner\'s|their owners\'|their owner\'s) librar(?:y|ies)$/i', $sentence, $m)) {
            return null;
        }
        $who = $m['who'] ?? '';
        if (preg_match('/^CARDNAME and (.+)$/', $m['what'], $both) && $who === '') {
            $others = self::shufflesIn("Shuffle {$both[1]} into ".(preg_match('/^your graveyard$/', $both[1]) ? 'your library' : $m['whose'].' library'));

            return $others === null ? null : [['type' => 'shuffle_self', 'self' => true], ...$others];
        }
        if (str_contains($m['whose'], 'owner')) {
            return $who === '' ? self::putIntoLibrary($m['what']) : null;
        }
        if (($zones = self::zonesShuffled($m['what'])) !== null) {
            return [$zones + self::whoShuffles($who)];
        }
        if (in_array(strtolower($who), ['', 'you'], true) && str_contains($m['what'], 'target ')) {
            return self::putIntoLibrary($m['what']);
        }
        // `Shuffle a card from your hand into your library`, of their choice.
        $chosen = preg_match('/^(.+) from (?:your|their) (hand|graveyard)$/', $m['what'], $n) ? self::ownChoice('shuffle', "{$n[1]} from their {$n[2]} into their library") : null;

        return $chosen === null ? null : [$chosen + self::whoShuffles($who)];
    }

    /** `each player`, `target opponent` or nobody, as effects have it. */
    private static function whoShuffles(string $who): array
    {
        $who = strtolower($who);

        return match (true) {
            str_starts_with($who, 'each') => ['each' => substr($who, 5)],
            str_starts_with($who, 'target') => ['target' => self::TARGETS[$who]],
            default => [],
        };
    }

    /**
     * Objects that are shuffled into their owners' libraries, read as what is exiled.
     *
     * @param string $what `target creature`, `up to two target cards from graveyards`.
     *
     * @return array[]|null
     */
    private static function putIntoLibrary(string $what): ?array
    {
        if (preg_match('/^(?:CARDNAME|it|them|that \w+|those \w+)$/', $what) || str_contains($what, ' and target ')) {
            return null;
        }
        $found = self::sentenceEffects('Exile '.lcfirst($what)) ?? [];
        $keys = ['type' => true, 'target' => true, 'enchanted' => true, 'all' => true, 'distinctTargets' => true, 'agree' => true];
        if ($found === [] || array_filter($found, fn (array $effect) => $effect['type'] !== 'exile' || array_diff_key($effect, $keys) !== []) !== []) {
            return null;
        }

        return array_map(fn (array $effect) => ['type' => 'shuffle_in'] + $effect, $found);
    }

    /**
     * `their hand and graveyard`, `all nonland cards from your graveyard`, `their hand, graveyard, and all permanents they own`.
     *
     * @param string $what
     *
     * @return array|null
     */
    private static function zonesShuffled(string $what): ?array
    {
        $from = [];
        $kind = null;
        foreach (preg_split('/,? and |, /', $what) as $part) {
            $zone = match (true) {
                (bool) preg_match('/^(?:(?:all |all the |the )?cards from )?(?:(?:your|their) )?(hand|graveyard)$/', $part, $m) => $m[1],
                (bool) preg_match('/^all permanents (?:you|they) own$/', $part) => 'battlefield',
                (bool) preg_match('/^all (.+) cards from (?:your|their) graveyard$/', $part, $m) => ($kind = self::whatFits($m[1], false)) === null ? null : 'graveyard',
                default => null,
            };
            if ($zone === null) {
                return null;
            }
            $from[] = $zone;
        }

        return ['type' => 'gy_shuffle', 'amount' => null, 'from' => $from] + ($kind === null ? [] : ['kind' => "{{$kind}}"]);
    }
}
