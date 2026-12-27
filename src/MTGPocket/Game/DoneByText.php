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
 * Reads what another player, or each of them, does: `Each player exiles the
 * top card of their library.`, `Target opponent scries 2, then mills a card.`
 *
 * What a card can tell you to do it can tell anyone to do, so it is read as if
 * it were said to you (`Exile the top card of your library.`) and becomes the
 * one effect `done_by`, with `does` for what is done and `target`, `each` or
 * `thatPlayer` for who does it. {@see DoneBy} has them do it. It is asked last,
 * so an effect that has its own way to say who it is about keeps it.
 *
 * @since 0.8.0
 */
trait DoneByText
{
    /** Who does it. */
    private const array DOERS = [
        'target player' => ['target' => 'player'], 'target opponent' => ['target' => 'opponent'],
        'each player' => ['each' => 'player'], 'each opponent' => ['each' => 'opponent'], 'each other player' => ['each' => 'opponent'], 'each player other than enchanted player' => ['besides' => 'enchanted'],
        // Two players: the only one there is.
        "enchanted creature's controller" => ['worn' => true], "enchanted permanent's controller" => ['worn' => true], "enchanted land's controller" => ['worn' => true],
        'enchanted player' => ['toEnchanted' => true],
        "cardname's owner" => ['owner' => true],
        // Of what was a target before.
        'its controller' => ['sameTarget' => true, 'theirs' => 'controller'],
        'an opponent' => ['each' => 'opponent'], 'defending player' => ['each' => 'opponent'],
    ];

    /** Whom a line can name for it; see waysOfDoing(). */
    private const string DOING = 'each player other than enchanted player|up to two target players(?= each )|(?:target|each|any|that) (?:player|opponent)|each other player|an opponent|defending player|its (?:controller|owner)|that (?:creature|spell or ability|spell|permanent)\'s (?:controller|owner)|enchanted (?:creature|permanent|land)\'s controller|enchanted player|the attacking player|CARDNAME\'s owner';

    /** What you can do to something of your own. */
    private const string OWN_DEEDS = 'turn|sacrifice|exile|return|put|tap|untap|transform|choose|discard|reveal';

    /** What is said of one player and is not just the verb with an `s`. */
    private const array SAID_TO_YOU = ['copies' => 'copy', 'searches' => 'search', 'scries' => 'scry', 'amasses' => 'amass', 'does' => 'do', 'has' => 'have', 'discusses' => 'discuss'];

    /** The verbs of what a player can do. */
    private const string DOES_WHAT = 'copies|skips(?= each )|searches|scries|amasses|(?:exile|return|put|draw|discard|mill|lose|gain|create|sacrifice|reveal|shuffle|choose|add|get|surveil|look|untap|tap|destroy|turn|investigate|discover|manifest|flip|roll|proliferate|venture|skip|pay|cast|play|connive|cloak|incubate|seek|take|attach|goad|regenerate)s';

    /**
     * @param string $text One or more sentences about the same player.
     *
     * @return array[]|null
     */
    private static function doneBy(string $text): ?array
    {
        // `Up to two target players each manifest two cards from their hands.`: each of them the same.
        if (preg_match('/^doing up to two target players each (\w+) (.+)$/is', $text, $m)) {
            $found = self::doneBy("doing target player {$m[1]}s ".preg_replace('/\btheir hands\b/', 'their hand', $m[2]));

            return $found === null ? null : [['target' => '?player', 'distinctTargets' => 2] + $found[0], ['target' => '?player'] + $found[0]];
        }
        // `An opponent chooses a creature they control. Gain control of it.`: opponent picks, YOU gain control.
        if (preg_match('/^doing (an opponent|target opponent) chooses (an? [^."]+?) they control\. (gain control of it(?: until end of turn)?)\.?$/i', $text, $m)) {
            $kind = self::whatFits(preg_replace('/^an? /i', '', $m[2]), false);
            if ($kind !== null) {
                $who = strtolower($m[1]) === 'target opponent' ? ['target' => 'opponent'] : ['each' => 'opponent'];
                $until = stripos($m[3], 'until end of turn') !== false ? 'turn' : 'always';

                return [
                    ['type' => 'edict', 'do' => 'choose', 'kind' => $kind, 'amount' => 1] + $who,
                    ['type' => 'each_done', 'did' => 'did chosen {any}', 'effects' => [['type' => 'control', 'until' => $until, 'sameTarget' => true]]],
                ];
            }
        }
        // `Target player creates a token that's a copy of target creature you control.`: aimed by you, done by them.
        if (preg_match('/^doing target (player|opponent) creates (a token that\'s a copy of target [^.]+)$/i', $text, $m) && ! preg_match('/\b(?:they|their|that player)\b/i', $m[2])) {
            $copy = self::alone("Create {$m[2]}.", 'sorcery');

            return $copy->unsupported !== [] || count($copy->effects) !== 1 ? null : [['type' => 'chosen', 'target' => strtolower($m[1])], ['byFirst' => true] + $copy->effects[0]];
        }
        if (! preg_match('/^doing (?<who>'.implode('|', array_keys(self::DOERS)).') (?<does>(?:may \w+|'.self::DOES_WHAT.')\b.*)$/is', $text, $m) || ($does = self::saidToYou(str_replace(', then that player ', ', then ', $m['does']))) === null) {
            return null;
        }
        foreach (self::inSentences($does) as $said) {
            $effects = self::effects($said) ?? self::effects(self::doingOwn($said));
            if ($effects !== null && $effects !== [] && ! self::aimless($effects) && ! self::targetKindsIn($effects)) {
                return [['type' => 'done_by'] + self::DOERS[strtolower($m['who'])] + ['does' => $effects]];
            }
        }

        return null;
    }

    /**
     * The same thing, then the same in two sentences wherever it could be:
     * `Sacrifice a creature, then gain 2 life.`, `Sacrifice a creature. You gain 2 life.`
     *
     * @param string $does
     *
     * @return string[]
     */
    private static function inSentences(string $does): array
    {
        $ways = [$does];
        $verbs = implode('|', self::SAID_TO_YOU).'|'.preg_replace('/^.*?\(\?:|\)s$/', '', self::DOES_WHAT);
        preg_match_all("/(?:, then |, and | and |, )(?=(?:{$verbs}) )/", $does, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$link, $at]) {
            $ways[] = substr($does, 0, $at).'. '.substr($does, $at + strlen($link));
        }

        // `Lose 3 life.` is said with who does.
        $begins = fn (string $one): string => preg_match('/^(?:lose|gain (?:\w+ )?life) /i', "{$one} ") ? 'You '.lcfirst($one) : ucfirst($one);

        return array_map(fn (string $way) => implode(' ', array_map($begins, preg_split('/(?<=\.) /', $way))), $ways);
    }

    /**
     * The ways to read a line that is not read otherwise, with `doing` before
     * whoever does something: `Doing each player exiles the top card of their library.`
     *
     * @param string  $line
     * @param array[] $ways The line with its descriptions swapped, as {@see DescribedText::standIns()} has them.
     *
     * @return array[] As many again.
     */
    private static function waysOfDoing(string $line, array $ways): array
    {
        $doing = [];
        // A player who is dealt damage has no controller.
        if (preg_match('/\bany (?:other )?target\b.*\bits controller\b/is', $line)) {
            return [];
        }
        // No card in a hand or graveyard is tapped, or attacks.
        if (preg_match('/\b(?:tapped|untapped|attacking|blocking) (?:\w+ )?cards?\b/', $line)) {
            return [];
        }
        foreach ([[$line, []], ...$ways] as [$text, $standIns]) {
            // Turn order is what they are asked in anyway.
            $text = (string) preg_replace_callback('/\b(?:Starting with you|In turn order), (e)(?=ach )/i', fn (array $m) => ctype_upper($m[0][0]) ? 'E' : 'e', $text);
            $text = (string) preg_replace('/\b(player \w+s CARDNAME and gains control of) it\b/', '$1 CARDNAME', $text);
            $said = self::doingOwn((string) preg_replace_callback('/(?<=^|— |[,.:•] |, then |[Tt]hen |, and | and )(?<who>'.self::DOING.') (?=(?:may \w+|(?:each (?:manifest|scry|surveil|put|return))|'.self::DOES_WHAT.')\b)/i', fn (array $m) => (ctype_upper($m[0][0]) ? 'Doing ' : 'doing ').lcfirst($m[0]), $text));
            if ($said !== $text) {
                // `Exile a card from your graveyard. You gain life equal to that card's mana value.`
                $said = (string) preg_replace("/(?<=\bdoing )(exile an? [^.]+ from your (?:graveyard|hand)\. [^.]+)\bthat card's (mana value|power|toughness)\b/i", '$1the greatest $2 among cards exiled this way', $said);
                $doing[] = [$said, $standIns];
            }
        }

        return $doing;
    }

    /** The same before what you do to something of your own: `Doing put a card from your hand on top of your library.`; see {@see OwnChoiceText::ownDeed()}. */
    private static function doingOwn(string $text): string
    {
        // And before what is done to all of a group: `Doing put all creatures on the bottom of their owners' libraries.`; see {@see GroupText::doneToAll()}.
        $text = (string) preg_replace_callback('/(?<=^|— |[,.:•] |, then |[Tt]hen |, and | and | may )(?:'.self::DONE_TO_ALL.') (?=(?:[^."]+ (?:on|from) )?(?:all|each|enchanted|equipped) )/i', fn (array $m) => ctype_upper($m[0][0]) ? 'Doing '.lcfirst($m[0]) : "doing {$m[0]}", $text);

        return (string) preg_replace_callback('/(?<=^|— |[,.:•] |, then |[Tt]hen |, and | and | may )(?:'.self::OWN_DEEDS.') (?!(?:it|them|that card)\b)(?![^."]*: )(?=[^."]*\b(?:your hand|your graveyard|you control)\b|any number of [a-z]+ cards|that many [a-z]+s\b)/i', fn (array $m) => ctype_upper($m[0][0]) ? 'Doing '.lcfirst($m[0]) : "doing {$m[0]}", $text);
    }

    /** What was read, without the `doing` of {@see waysOfDoing()}. */
    private static function withoutDoing(array $read): array
    {
        array_walk_recursive($read, function (mixed &$value): void {
            if (is_string($value) && stripos($value, 'doing ') !== false) {
                $value = (string) preg_replace_callback('/\b([Dd])oing (c(?=ARDNAME)|'.self::DOING.'|'.self::OWN_DEEDS.'|'.self::DONE_TO_ALL.')(?:\b|(?=ARD))/', fn (array $m) => $m[1] === 'D' || $m[2] === 'c' ? ucfirst($m[2]) : $m[2], $value);
            }
        });

        return $read;
    }

    /** Whether any of these effects has a target, at any depth. */
    private static function targetKindsIn(array $effects): bool
    {
        return str_contains((string) json_encode($effects), '"target":');
    }

    /**
     * `exiles the top card of their library, then scries 1.` as `Exile the top card of your library, then scry 1.`
     *
     * @param string $does
     *
     * @return string|null Null when it is about someone else, too.
     */
    private static function saidToYou(string $does): ?string
    {
        // `That player puts …` in the next sentence is still about them.
        $does = (string) preg_replace('/(?<=\. )(?:Then )?(?:[Tt]hat player|[Tt]he player|[Tt]hey) (?='.self::DOES_WHAT.')/', '', $does);
        $does = (string) preg_replace(["/\\b(?:that|the) player's\\b/", '/\b(?:that|the) player (control|own)s\b/', '/\b(?:that|the) player\b/'], ['their', 'they $1', 'they'], $does);
        $does = (string) preg_replace(['/\bdoing (?=they\b)/', '/(?<=\. )(?:That player|They) may /'], ['', 'they may '], $does);
        // Damage of the card itself is the same, whoever is dealt it.
        $does = (string) preg_replace('/(?<=\bOtherwise, )(CARDNAME) deals (\w+ damage) to (?:them|they)(?=\.|$)/', '$1 dealing $2 to THEM', $does);
        // Whose source deals damage does not change with who is told to do something, and `it` is what came before.
        $does = str_replace("Then they put the exiled cards that weren't cast this way", "Then put the exiled cards that weren't cast this way", $does);
        $does = str_replace("the other player's library", 'RIVALLIBRARY', $does);
        if (preg_match('/\b(?:you|your|yours|players?|opponents?|target|teammate)\b|\bCARDNAME deals\b|^\w+ (?:it|them|that \w+|those \w+)\b/i', $does)) {
            return null;
        }
        $does = (string) preg_replace_callback('/(?<=^|, |, then |, and | and | or |\. |\bthey )(?:(may )(\w+)|('.self::DOES_WHAT.'))\b/i', fn (array $m) => $m[1] !== '' ? "you may {$m[2]}" : self::SAID_TO_YOU[strtolower($m[3])] ?? substr($m[3], 0, -1), $does);
        $does = str_replace(['they you may ', ' dealing ', ' to THEM', 'RIVALLIBRARY'], ['they may ', ' deals ', ' to you', "an opponent's library"], $does);
        $does = (string) preg_replace(['/ of their choice\b/', '/ (?:they|that player) chooses?\b/', '/\btheir\b(?! mana costs\b)/', '/\btheirs\b/', '/\bthey\b/', '/\bthemsel(?:f|ves)\b/', '/\b(until you (?:exile|reveal))s\b/', '/\b([Ii]f you) (?:has|does)\b/'], ['', '', 'your', 'yours', 'you', 'yourself', '$1', '$1 do'], $does);

        $does = implode(' ', array_map(ucfirst(...), preg_split('/(?<=\.) /', $does)));

        return str_starts_with($does, 'Sacrifice ') ? (string) preg_replace("/\\bthat ((?:creature|permanent|artifact|land)'s (?:power|toughness|mana value))\\b/", 'the sacrificed $1', $does) : $does;
    }
}
