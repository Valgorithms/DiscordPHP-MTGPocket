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
 * Reads abilities one card gives another, in quotes: `Equipped creature gets
 * +1/+1 and has "Whenever this creature attacks, draw a card."`.
 *
 * Every wording that gives something can already give keywords, so a quoted
 * ability that is read on its own is swapped for a made-up keyword and the
 * card is read again. Where that keyword ends up, {@see GIVEN} and the
 * ability's text are put; {@see Game::giveAbilities()} writes that text on
 * whatever has the keyword. A token made with one simply has it as its text.
 *
 * @since 0.8.0
 */
trait QuotedText
{
    /** What the keyword that stands for a given ability starts with; its text follows. */
    public const string GIVEN = 'ability: ';

    /** What stands for a quoted ability while a line is read. */
    private const string QUOTED = 'zq[a-p]{12}';

    /**
     * How an ability in quotes names the Equipment or Aura that gives it (`{T}, Unattach
     * Leonin Bola: …`); its number follows once something gives it, see {@see byGiver()}.
     */
    private const string GIVER = '\bTHIS(?:Equipment|Aura)(\d*)\b';

    /** The card's text with the quoted abilities swapped, while that is read. */
    private static ?string $requoted = null;

    /** @var array<string, string|false> Quoted abilities by what stands for them; false for one that is not read. */
    private static array $quotes = [];

    /**
     * Reads a card again with its quoted abilities swapped for keywords.
     *
     * @param CardDefinition $card
     * @param array          $result What was read the first time.
     *
     * @return array|null What was read then, when that is more.
     */
    private static function quotedAgain(CardDefinition $card, array $result): ?array
    {
        if (self::$requoted !== null || ! str_contains($unread = implode("\n", $result['unsupported']), '"') && ! preg_match(self::CHOOSING, $unread) && ! str_contains($unread, ' would leave the battlefield, exile it instead ')
            && self::keywordsGiven($unread) === $unread) {
            return null;
        }
        $text = self::requoted($card);
        if ($text === null) {
            return null;
        }
        self::$requoted = $text;
        try {
            $again = self::parse($card);
        } finally {
            self::$requoted = null;
        }
        if (count($again['unsupported']) >= count($result['unsupported'])) {
            return null;
        }
        array_walk_recursive($again, function (mixed &$value): void {
            if (is_string($value) && preg_match('/'.self::QUOTED.'/i', $value)) {
                $value = self::unquoted($value);
            }
        });

        return $again;
    }

    /** The text of a card with every quoted ability that is read swapped, or null when there is none. */
    private static function requoted(CardDefinition $card): ?string
    {
        $names = self::namesOf($card) ?: [$card->name];
        $printed = (string) preg_replace('/\s*\([^)]*\)/', '', $card->text);
        $text = self::exiledAsItLeaves(self::rechosen(self::keywordsGiven($printed)));
        $swapped = $text !== $printed;
        $text = (string) preg_replace_callback('/"([^"]+)"(?=(.?.?))/su', function (array $m) use ($text, $names, &$swapped): string {
            [$quote, $after] = [$m[1], $m[2]];
            $ends = (bool) preg_match('/[.!]$/', $quote);
            $quote = rtrim($quote, ', ');
            $quote .= preg_match('/[.!]$/', $quote) ? '' : '.';
            $quote = self::namingGiver($quote, substr($text, 0, (int) strpos($text, $m[0])), $names);
            // Firion, Wild Rose Warrior: what the copy says of itself.
            if (preg_match("/ token that's a copy of (?:it|that Equipment), except it has \$/", substr($text, 0, (int) strpos($text, $m[0])))) {
                $quote = (string) preg_replace('/\b([Tt]his) Equipment\b/', '$1 artifact', $quote);
            }
            // The card that was exiled by what gives the ability is not one that has it knows of.
            if (preg_match('/\b[Tt]his (?:Aura|Equipment)\b/', $quote) || str_contains($quote, 'the exiled card') && ! preg_match('/\b[Ee]xiles?\b/', $quote)) {
                return $m[0];
            }
            // `Create Redwing, a legendary … token with "Whenever Redwing attacks, surveil 1."`: the token's own name.
            if (preg_match('/\b[Cc]reates? ([A-Z][^".]*?), a legendary [^".]*$/', substr($text, 0, (int) strpos($text, $m[0])), $named)) {
                $quote = str_replace($named[1], 'this creature', (string) preg_replace('/(^|[.:] )'.preg_quote($named[1], '/').'/', '$1This creature', $quote));
            }
            // `gains "{2}, {T}: Create a … token with 'This token gets …'"`
            $quote = (string) preg_replace("/(?<= with )'([A-Z][^'\"]+\\.)'(?=\\.?$)/", '"$1"', $quote);
            // Koth's `You get an emblem with "Mountains you control have '{T}: …'"`.
            $emblem = (bool) preg_match('/ emblem with (?:"[^"]*" and )?$/', substr($text, 0, (int) strpos($text, $m[0])));
            $quote = (string) preg_replace("/(?<= have | has | and |^You have )'([^']+)'(?=[., ]|$)/", '"$1"', $quote);
            $type = match (true) {
                str_starts_with($quote, 'Equipped creature ') => 'artifact — Equipment',
                (bool) preg_match('/\b[Tt]his land\b/', $quote) => 'land',
                (bool) preg_match('/\b[Tt]his (?:artifact|enchantment)\b/', $quote, $kind) => substr(strtolower($kind[0]), 5),
                (bool) preg_match('/\b[Tt]his permanent\b/', $quote) => 'permanent',
                // `Planeswalkers you control have "[−4]: …"`
                (bool) preg_match('/^\[?[+−-]?(?:\d+|X)\]?: /u', $quote) => 'planeswalker',
                default => 'creature',
            };
            // `Return a card named Deathpact Angel from your graveyard to the battlefield.`: any card of that name, whoever says so.
            $quote = str_replace("named {$names[0]}", "named \0", $quote);
            // `put a loyalty counter on each Garruk you control`: a type here, not the card with that name.
            foreach ($names as $at => $name) {
                $quote = str_replace("each {$name} you control", "each \1{$at} you control", $quote);
            }
            foreach ($emblem ? [] : $names as $name) {
                if (str_contains($quote, $name)) {
                    // Its own name in an ability it gives itself is itself; in one it gives another, it is still the giver.
                    $before = substr($text, 0, (int) strpos($text, $m[0]));
                    if (! preg_match('/(?:'.preg_quote($name, '/').'|\b[Tt]his \w+|\bIf '.preg_quote($name, '/').' (?:is|has) [^,."]+, (?:it|he|she|they)) (?:gets?|gains?|has|have|becomes?)\b[^".]*$/', $before)
                        // Sakashima the Impostor: what it has as a copy.
                        && ! preg_match('/\bYou may have '.preg_quote($name, '/').' enter as a copy of [^".]*$/', $before)) {
                        return $m[0];
                    }
                    $quote = (string) preg_replace('/(^|[.:] )'.preg_quote($name, '/').'/', "\$1This {$type}", $quote);
                    $quote = str_replace($name, "this {$type}", $quote);
                }
            }
            $quote = str_replace("named \0", "named {$names[0]}", $quote);
            foreach ($names as $at => $name) {
                $quote = str_replace("each \1{$at} you control", "each {$name} you control", $quote);
            }
            $standIn = 'zq'.strtr(substr(md5(($emblem ? 'emblem ' : '').$quote), 0, 12), '0123456789abcdef', 'abcdefghijklmnop');
            self::$quotes[$standIn] ??= ($emblem ? self::isEmblem($quote) : self::isRead($quote, $type)) ? $quote : false;
            if (self::$quotes[$standIn] === false) {
                return $m[0];
            }
            $swapped = true;

            // The quote's own period ends the sentence it is in as well.
            return $standIn.(str_ends_with($m[1], ',') ? ',' : ($ends && ($after === '' || preg_match('/^(?:\n| [A-Z•])/u', $after)) ? '.' : ''));
        }, $text);
        // `Create a 0/1 colorless Eldrazi Spawn creature token. It has "…"`
        $text = (string) preg_replace('/(\btokens?(?: named [^.]+?)?) with ([^.]+)\. (?:It has|They have|That token has|Those tokens have) (?=[^.]*'.self::QUOTED.')/', '$1 with $2 and ', $text);
        $text = (string) preg_replace('/(\btokens?(?: named [^.]+?)?)\. (?:It has|They have|That token has|Those tokens have) (?=[^.]*'.self::QUOTED.')/', '$1 with ', $text);
        // How many there are stands between them.
        $text = (string) preg_replace('/(\btokens?)((?:, where X is| for each) [^.]+)\. (?:The tokens|They|Those tokens) have ('.self::QUOTED.')\.?/', '$1 with $3$2.', $text);

        return $swapped ? $text : null;
    }

    /**
     * An ability that an Equipment or Aura gives to what it is attached to,
     * with a word for itself where the ability names it.
     *
     * @param string   $quote
     * @param string   $before What the card says before it.
     * @param string[] $names  Of the card.
     *
     * @return string
     */
    private static function namingGiver(string $quote, string $before, array $names): string
    {
        // An ability before it in quotes: `… has "{T}: Put an aim counter on Hankyu" and "{T}, …"`.
        $before = (string) preg_replace('/"[^"]*"/', 'QUOTED', $before);
        if (! preg_match('/\b(Equipped|Enchanted) \w+ (?:[^".\n]*\. It )?[^".\n]*\b(?:has|have) (?:[^".\n]* and )?$/', $before, $m)) {
            return $quote;
        }
        $giver = $m[1] === 'Equipped' ? 'THISEquipment' : 'THISAura';
        $said = str_replace($names, $giver, (string) preg_replace('/\b[Tt]his (?:Equipment|Aura)\b/', $giver, $quote));

        // `{T}, Unattach Razor Boomerang: It deals 1 damage to any target.`
        return (string) preg_replace("/^([^:]*\b(?:Unattach|Sacrifice) {$giver}: )It (?=deals )/", "\$1{$giver} ", $said);
    }

    /** The text of an ability as players read it. */
    public static function sayingGiver(string $text): string
    {
        return (string) preg_replace('/\bTHIS(Equipment|Aura)\d*\b/', 'this $1', $text);
    }

    /** A keyword that gives an ability, with which Equipment or Aura it is that gives it. */
    public static function givenBy(string $keyword, int $giver): string
    {
        return str_starts_with($keyword, self::GIVEN) ? (string) preg_replace('/\b(THIS(?:Equipment|Aura))\b/', "\${1}{$giver}", $keyword) : $keyword;
    }

    /**
     * What is done to, or by, the Equipment or Aura that gives an ability:
     * `Return Razor Boomerang to its owner's hand.`
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function byGiver(string $sentence): ?array
    {
        if (! preg_match('/'.self::GIVER.'/', $sentence, $m) || str_contains($sentence, 'CARDNAME')) {
            return null;
        }
        // Hold for Ransom: whoever controls the creature.
        if (preg_match('/^'.self::GIVER.'\'s controller sacrifices it and draws a card$/', $sentence)) {
            return [['type' => 'sacrifice', 'thatObject' => (int) $m[1], 'draws' => 1]];
        }
        // `Then if it has no task counters on it, destroy Heliod's Punishment.`
        $sentence = (string) preg_replace('/^(?:Then )?(i)f it has (?=[^,]+ on it, )/i', '$1f CARDNAME has ', (string) preg_replace('/'.self::GIVER.'/', 'CARDNAME', $sentence));
        $found = self::sentenceEffects($sentence) ?? (str_starts_with(strtolower($sentence), 'if ') ? self::effects("{$sentence}.") : null);
        foreach ($found ?? [] as $i => $effect) {
            if (isset($effect['ifCondition'])) {
                if (preg_match('/ (?:AND|OR) |^ELSE /', $effect['ifCondition'])) {
                    return null;
                }
                $effect['ifCondition'] = "giver {$m[1]} {$effect['ifCondition']}";
            }
            $found[$i] = match (true) {
                $effect['type'] === 'attach' && ! isset($effect['with']) => ['with' => (int) $m[1]] + $effect,
                $effect['type'] === 'damage' && ! isset($effect['with']) => ['dealer' => (int) $m[1]] + $effect,
                $effect['self'] ?? false => ['thatObject' => (int) $m[1]] + array_diff_key($effect, ['self' => true]),
                default => null,
            };
        }

        return in_array(null, $found ?? [], true) ? null : $found;
    }

    /**
     * Whether an ability is read whole on something of a type, also while another card is being read.
     *
     * @param string $ability
     * @param string $type    `creature`, or `Artifact — Equipment`.
     *
     * @return bool
     */
    private static function isRead(string $ability, string $type): bool
    {
        return self::alone($ability, $type)->unsupported === [];
    }

    /** What a text is on something of a type, also while another card is being read. */
    private static function alone(string $ability, string $type): CardDefinition
    {
        $reading = [self::$creature, self::$subtypes, self::$requoted, self::$ruled, self::$swapped];
        [self::$requoted, self::$ruled, self::$swapped] = [null, null, null];
        try {
            return new CardDefinition([
                'name' => 'What has it', 'type' => ucfirst($type === 'permanent' ? 'artifact' : $type), 'text' => $ability, 'manaCost' => '{0}',
            ] + (stripos($type, 'creature') !== false || str_contains($type, 'Vehicle') ? ['power' => '1', 'toughness' => '1'] : []));
        } finally {
            [self::$creature, self::$subtypes, self::$requoted, self::$ruled, self::$swapped] = $reading;
        }
    }

    /** Puts quoted abilities back: a keyword of its own gives it, and one after `=` is a token's own text. */
    private static function unquoted(string $value): string
    {
        if (preg_match('/^'.self::QUOTED.'$/i', $value)) {
            return self::GIVEN.self::$quotes[strtolower($value)];
        }

        return (string) preg_replace_callback('/(=?)('.self::QUOTED.')/i', fn (array $m) => $m[1] !== '' ? self::$quotes[strtolower($m[2])] : '"'.self::$quotes[strtolower($m[2])].'"', $value);
    }

    /**
     * Reads a line that is a static ability a permanent has only from a level on: what it says costs more or less,
     * a rule about damage, or anything that is a keyword.
     *
     * @param string $line
     * @param int    $level
     * @param array  $result
     *
     * @return bool
     */
    private static function fromLevel(string $line, int $level, array &$result): bool
    {
        $static = self::alone($line, 'enchantment');
        $rules = array_filter($static->triggered, fn (array $ability) => isset($ability['rule']));
        if ($static->unsupported !== [] || $rules !== $static->triggered || $static->activated !== [] || $static->anthem !== []
            || [$static->costReductions, $static->abilityCosts, $static->keywords, $rules] === [[], [], [], []]) {
            return false;
        }
        foreach (['costReductions', 'abilityCosts', 'triggered'] as $key) {
            array_push($result[$key], ...array_map(fn (array $one) => $one + ['classLevel' => $level], $static->$key));
        }
        if ($static->keywords !== []) {
            $result['anthem'][] = ['power' => 0, 'toughness' => 0, 'keywords' => $static->keywords, 'other' => false, 'self' => true, 'if' => 'always', 'classLevel' => $level];
        }

        return true;
    }

    /**
     * The abilities among keywords.
     *
     * @param string[] $keywords
     *
     * @return string[] Their texts.
     */
    public static function givenAbilities(array $keywords): array
    {
        return array_values(array_map(fn (string $keyword) => substr($keyword, strlen(self::GIVEN)), array_filter($keywords, fn (string $keyword) => str_starts_with($keyword, self::GIVEN))));
    }
}
