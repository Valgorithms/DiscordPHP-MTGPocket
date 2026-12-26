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
 * Triggers of {@see TriggerText} whose event is said in several parts: two
 * events for one ability (`Whenever CARDNAME enters or attacks, …`), and an
 * event at a time or while something is so (`… during your turn, …`).
 *
 * Each part is read as a trigger of its own, so a row in the table serves
 * every way to join it with others.
 *
 * @since 0.8.0
 */
trait EventText
{
    /** When an event must happen, as a condition. */
    private const array WHEN = [
        'during your turn' => 'your_turn',
        'during your untap step' => 'your_untap',
        'during your main phase' => 'main_phase',
        'during combat' => 'combat',
        "during an opponent's turn" => 'not_your_turn',
        "during each opponent's turn" => 'not_your_turn',
    ];

    /** Events that every ability can wait for, to see whether what it does is read; "it", "that card" and "that player" are someone in one of them. */
    private const array PLAIN_EVENTS = ['Whenever CARDNAME attacks', 'Whenever another creature you control enters', 'Whenever an opponent draws a card', 'Whenever you cast a spell', 'Whenever CARDNAME crews a Vehicle', 'Whenever enchanted creature attacks', 'Whenever a creature you control dies'];

    /**
     * A name for an ability that means nothing: `Vivid — When CARDNAME enters, …`.
     * The words that say when an ability works are left alone.
     */
    private const string FLAVOR = '/^(?!Max speed|Solved|To solve|Boast|Exhaust|Channel|Haunt|Companion)(?:[A-Z]|\d)[^\n.:—]{2,40} — (?=When |Whenever |At the beginning )/u';

    /**
     * Reads a trigger by the parts of its event.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function triggeredInParts(string $line, array &$result): bool
    {
        $plain = (string) preg_replace(self::FLAVOR, '', $line);
        if ($plain !== $line && self::readsAll([$plain], $line, null, $result)) {
            return true;
        }
        for ($at = strpos($plain, ', '); $at !== false; $at = strpos($plain, ', ', $at + 1)) {
            [$event, $does] = [substr($plain, 0, $at), substr($plain, $at)];
            // Most lines are unread for what they do, whatever the event.
            if (! preg_match('/ or | and when| and at the | while | during /', $event) || array_filter(self::PLAIN_EVENTS, fn (string $plain) => self::readsAlone($plain.$does, $result) !== []) === []) {
                continue;
            }
            foreach (self::WHEN as $words => $if) {
                if (str_ends_with($event, " {$words}") && self::readsAll([substr($event, 0, -strlen($words) - 1).$does], $line, $if, $result)) {
                    return true;
                }
            }
            if (preg_match('/^(.+) while (.+)$/', $event, $m) && ($if = self::condition((string) preg_replace(["/\\bit's\\b/", '/\bit has\b/'], ['CARDNAME is', 'CARDNAME has'], $m[2]))) !== null && self::readsAll([$m[1].$does], $line, $if, $result)) {
                return true;
            }
            if (($events = self::eventsIn($event, $does, $result)) !== null && self::readsAll(array_map(fn (string $one) => $one.$does, $events), $line, null, $result, false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The two events, or more, that one says, each as it would stand alone.
     *
     * @param string $event  Such as `Whenever you scry or surveil`.
     * @param string $does   What happens then, from the comma on.
     * @param array  $result
     *
     * @return string[]|null
     */
    private static function eventsIn(string $event, string $does, array $result): ?array
    {
        if (preg_match('/^(.+?) and (when(?:ever)?|at(?= the beginning)) (.+)$/', $event, $m)) {
            return [$m[1], ucfirst($m[2]).' '.preg_replace(['/^it /', '/ it$/'], ['CARDNAME ', ' CARDNAME'], $m[3])];
        }
        // `Whenever another creature dies, or a creature card is put into a graveyard from anywhere …, or a creature card leaves your graveyard`
        if (count($parts = explode(', or ', $event)) > 1) {
            return [array_shift($parts), ...array_map(fn (string $part) => "Whenever {$part}", $parts)];
        }
        for ($at = strpos($event, ' or '); $at !== false; $at = strpos($event, ' or ', $at + 1)) {
            [$left, $right] = [substr($event, 0, $at), substr($event, $at + 4)];
            // `blocks or becomes blocked by a white creature`: white either way.
            if (str_ends_with($left, 'blocks') && str_starts_with($right, 'becomes blocked by ')) {
                continue;
            }
            // The first may leave out how it ends (`CARDNAME or equipped creature attacks`, `you cast or copy a spell`), the second how it starts (`CARDNAME enters or attacks`).
            // `another creature or artifact you control enters` is one event: an artifact creature is both.
            $lefts = [$left];
            for ($words = preg_match('/^Whenever (?:CARDNAME|(?:equipped|enchanted) creature)$| (?:casts?|create|gain|sacrifice|deals|attacks?|blocks?)$/', $left) ? explode(' ', $right) : []; count($words) > 1;) {
                array_shift($words);
                $lefts[] = $left.' '.implode(' ', $words);
            }
            $rights = ["Whenever {$right}"];
            for ($words = explode(' ', $left); count($words) > 2;) {
                array_pop($words);
                $rights[] = implode(' ', $words)." {$right}";
            }
            $reads = fn (array $some) => array_filter(array_combine($some, array_map(fn (string $one) => self::readsAlone($one.$does, $result), $some)));
            $one = $reads($lefts);
            $other = $one === [] ? [] : $reads($rights);
            // A Samurai Warrior is `a Samurai or Warrior` once, and so is a spell that is both: one event of two kinds is for DescribedText.
            if ($other !== [] && array_intersect(reset($one), reset($other)) === [] && (! (preg_match('/\bcasts? /', key($one)) && preg_match('/\bcasts? /', key($other)))
                // No spell is an Equipment and has a target.
                || str_ends_with(key($one), ' cast an Equipment spell') && str_contains(key($other), ' spell that targets '))) {
                return [key($one), key($other)];
            }
        }

        return null;
    }

    /**
     * The events a line waits for by itself; none if it cannot be read.
     *
     * @return string[]
     */
    private static function readsAlone(string $line, array $result): array
    {
        $before = count($result['triggered']);

        return self::triggered($line, $result, false) ? array_column(array_slice($result['triggered'], $before), 'event') : [];
    }

    /**
     * Reads lines as triggers, all of them or none, that together are one line.
     *
     * @param string[]    $lines
     * @param string      $whole  What the card says.
     * @param string|null $if     A condition they all share.
     * @param array       $result
     * @param bool        $parts  Whether each may be in parts again.
     *
     * @return bool
     */
    private static function readsAll(array $lines, string $whole, ?string $if, array &$result, bool $parts = true): bool
    {
        $found = $result;
        foreach ($lines as $line) {
            if (! self::triggered($line, $found, $parts)) {
                return false;
            }
        }
        for ($i = count($result['triggered']); $i < count($found['triggered']); $i++) {
            $found['triggered'][$i]['text'] = $whole;
            if ($if !== null) {
                $found['triggered'][$i]['if'] = isset($found['triggered'][$i]['if']) ? "{$found['triggered'][$i]['if']} AND {$if}" : $if;
            }
        }
        $result = $found;

        return true;
    }

    /**
     * `When you control no Islands, sacrifice CARDNAME.`: whenever it is so
     * (rule 603.8); see Game::checkStateTriggers().
     */
    private static function readState(string $line, array $m, array &$result): ?bool
    {
        return ($if = self::condition($m[1])) === null ? null : self::triggerBody($line, 'state', $m[2], ['if' => $if], $result);
    }

    /** `Whenever you cast a (creature) spell of the chosen type, …` */
    private static function readCastOfChosen(string $line, array $m, array &$result): ?bool
    {
        return ! preg_match('/^(?:card )?'.$m[2].'\b/', (string) $result['chooses']) ? null : self::triggerBody($line, 'you_cast_kind', $m[3], ['objectKind' => '{'.($m[1] === '' ? '' : trim($m[1]).'&').($m[2] === 'color' ? 'hued' : 'kind').'_is_chosen}'], $result);
    }
}
