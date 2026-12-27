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
 * What {@see TextParser} reads about cards put onto the battlefield face down
 * (manifest, manifest dread, cloak) and about turning permanents over.
 *
 * Manifesting is written as what it does (rule 701.40): `Manifest dread` is
 * `Look at the top two cards of your library. Put one of them onto the
 * battlefield face down manifested and the rest into your graveyard`, so
 * that {@see TopText} and {@see GraveyardText} read whose card it is and what
 * follows. {@see FaceDown} says what such a permanent is.
 *
 * @since 0.8.0
 */
trait FaceDownText
{
    /**
     * `Turn target face-down creature face up`, `Turn CARDNAME face down`, `Look at target face-down creature`.
     *
     * @param string $sentence
     * @param string $targets  What can be a target, as a pattern.
     *
     * @return array|null
     */
    private static function turnedOver(string $sentence, string $targets): ?array
    {
        if (preg_match("/^turn (?:(?<one>{$targets})|(?<self>CARDNAME)|(?<that>it|that permanent)|(?<own>a permanent you control)) face (?<way>up|down)$/i", $sentence, $m)) {
            return ['type' => 'turn_face', 'up' => strtolower($m['way']) === 'up'] + match (true) {
                $m['one'] !== '' => ['target' => self::TARGETS[strtolower($m['one'])]],
                $m['self'] !== '' => ['self' => true],
                $m['that'] !== '' => ['sameTarget' => true],
                default => ['among' => $m['way'] === 'up' ? 'facedown&you' : 'not:facedown&you'],
            };
        }
        if (preg_match("/^(look at|reveal) ({$targets})$/i", $sentence, $m) && self::isPermanentTarget($m[2])) {
            return ['type' => 'look_under', 'target' => self::TARGETS[strtolower($m[2])]] + (strcasecmp($m[1], 'reveal') === 0 ? ['shows' => true] : []);
        }

        return preg_match("/^you may look at each face-down creature that's attacking or blocking$/i", $sentence) ? ['type' => 'look_under', 'all' => 'creature&facedown&attacking|creature&facedown&blocking'] : null;
    }

    /**
     * A sentence that manifests or cloaks something, as what it does.
     *
     * @param string $sentence
     *
     * @return string The same when it does not; one line for each time it does.
     */
    private static function faceDownWords(string $sentence): string
    {
        if (stripos($sentence, 'manifest') === false && stripos($sentence, 'cloak') === false || str_contains($sentence, '"')) {
            return $sentence;
        }
        if (preg_match('/^(manifest dread) twice$/i', $sentence, $m)) {
            return self::faceDownWords($m[1])."\n".self::faceDownWords($m[1]);
        }
        $who = "(?:(?<who>its controller|its owner|that player|you) )?";
        // `the top X cards` said the long way.
        $sentence = (string) preg_replace('/\ba number of cards from the top of (your) library equal to (.+)$/', 'the top X cards of $1 library, where X is $2', $sentence);
        if (! preg_match("/^(?<before>|.*?(?:, then |,? and |, |: ))(?<may>you may )?{$who}(?<how>manifest|cloak)s? (?:(?<dread>dread)|(?<top>the top (?:card|\\w+ cards) of [^.,]*?library)(?<x>, where X is .+?)?|(?<n>an?|two|three) cards? from your (?<hand>hand)s?|(?<some>one|two) of (?:them|those cards))(?<then>(?:,? then |,? and | if |, ).+)?$/i", $sentence, $m, PREG_UNMATCHED_AS_NULL)) {
            return $sentence;
        }
        $down = 'onto the battlefield face down '.(strtolower($m['how']) === 'cloak' ? 'cloaked' : 'manifested');
        $then = (string) preg_replace('/^,? (?:then|and) /i', '. Then ', (string) $m['then']);
        if (str_starts_with($then, ' if ') || str_starts_with($then, ', ')) {
            return $sentence;
        }
        $may = (string) $m['may'];
        if ($m['hand'] !== null) {
            return "{$m['before']}{$may}put {$m['n']} card".(str_starts_with(strtolower($m['n']), 'a') ? '' : 's')." from your hand {$down}{$then}";
        }
        if ($m['some'] !== null) {
            return "{$m['before']}{$may}put {$m['some']} of them {$down}{$then}";
        }
        $others = $m['who'] !== null && strtolower($m['who']) !== 'you';
        $whose = $others ? 'their' : 'your';
        $look = $may.($others ? "{$m['who']} looks at" : 'look at');
        // `each opponent's upkeep, you manifest the top card of that player's library`
        $cards = $m['dread'] !== null ? "the top two cards of {$whose} library" : $m['top'].$m['x'];

        return "{$m['before']}{$look} {$cards}. ".($m['dread'] !== null ? "Put one of them {$down} and the rest into {$whose} graveyard" : "Put them {$down}").$then;
    }
}
