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
 * Reads what tokens a card makes: `create a tapped Treasure token and two 1/1
 * white Soldier creature tokens with flying`, `target opponent creates …`.
 *
 * Any description is read part by part, wherever a wording can create tokens;
 * see Effects\TokenEffects for what is done with it.
 *
 * @since 0.8.0
 */
trait TokenText
{
    /** The rules text of artifact tokens that are known by their name (rule 111.10). */
    private const array ARTIFACT_TOKEN_TEXT = [
        'Food' => '{2}, {T}, Sacrifice this token: You gain 3 life.',
        'Clue' => '{2}, Sacrifice this token: Draw a card.',
        'Treasure' => '{T}, Sacrifice this token: Add one mana of any color.',
        'Blood' => '{1}, {T}, Discard a card, Sacrifice this token: Draw a card.',
        'Lander' => '{2}, {T}, Sacrifice this token: Search your library for a basic land card, put it onto the battlefield tapped, then shuffle.',
        'Map' => '{1}, {T}, Sacrifice this token: Target creature you control explores. Activate only as a sorcery.',
        'Junk' => '{T}, Sacrifice this token: Exile the top card of your library. You may play that card this turn. Activate only as a sorcery.',
        'Gold' => 'Sacrifice this token: Add one mana of any color.',
        'Powerstone' => "{T}: Add {C}. This mana can't be spent to cast a nonartifact spell.",
        'Heartwood' => '{T}: Add {R} or {G}.',
        'Shard' => '{2}, Sacrifice this token: Scry 1, then draw a card.',
        'Mutagen' => '{1}, {T}, Sacrifice this token: Put a +1/+1 counter on target creature. Activate only as a sorcery.',
    ];

    /** Those of them that are enchantments and no artifacts. */
    private const array ENCHANTMENT_TOKENS = ['Shard'];

    /** Those of them that have a color. */
    private const array ARTIFACT_TOKEN_COLORS = ['Heartwood' => ['R', 'G']];

    /** The rules text of Role tokens, Auras with `Enchant creature` (rule 111.10). */
    private const array ROLE_TOKEN_TEXT = [
        'Cursed' => 'Enchanted creature has base power and toughness 1/1.',
        'Monster' => 'Enchanted creature gets +1/+1 and has trample.',
        'Royal' => 'Enchanted creature gets +1/+1 and has ward {1}.',
        'Sorcerer' => 'Enchanted creature gets +1/+1 and has "Whenever this creature attacks, scry 1."',
        'Virtuous' => 'Enchanted creature gets +1/+1 for each enchantment you control.',
        'Wicked' => "Enchanted creature gets +1/+1.\nWhen this Aura is put into a graveyard from the battlefield, each opponent loses 1 life.",
        'Young Hero' => 'Enchanted creature has "Whenever this creature attacks, if its toughness is 3 or less, put a +1/+1 counter on it."',
    ];

    private const string TOKEN_COUNT = 'an?|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|twenty|\d+|X';

    /**
     * An artifact token known by its name, as card data.
     *
     * @param string $name `Treasure`.
     *
     * @return array<string, mixed>
     */
    public static function artifactToken(string $name): array
    {
        $type = in_array($name, self::ENCHANTMENT_TOKENS, true) ? 'Enchantment' : 'Artifact';

        return ['name' => $name, 'type' => "Token {$type} — {$name}", 'types' => [$type], 'subtypes' => [$name], 'colors' => self::ARTIFACT_TOKEN_COLORS[$name] ?? [], 'text' => self::ARTIFACT_TOKEN_TEXT[$name], 'manaCost' => null];
    }

    /**
     * A sentence that creates tokens, of one kind or several, for whoever it names.
     *
     * @param string $sentence
     *
     * @return array[]|null An effect for each kind.
     */
    private static function createdTokens(string $sentence): ?array
    {
        if (! preg_match('/^(?:(you|target player|target opponent|each player|each opponent|you and target opponent each|CARDNAME\'s controller) creates?|create) (.+)$/i', $sentence, $m)) {
            return null;
        }
        if (strtolower($m[1]) === 'you and target opponent each') {
            return ($yours = self::createdTokens("create {$m[2]}")) === null || array_column($yours, 'target') !== [] ? null : [...$yours, ...(array) self::createdTokens("target opponent creates {$m[2]}")];
        }
        $for = match (strtolower($m[1])) {
            '', 'you' => [],
            'target player' => ['target' => 'player'],
            'target opponent' => ['target' => 'opponent'],
            'each player' => ['each' => 'player'],
            'each opponent' => ['each' => 'opponent'],
            // `Whenever a creature enters, its controller creates …`; see TriggerText::triggerBody().
            "cardname's controller" => ['self' => true, 'toController' => true],
        };
        // `Create a Spellgorger Weird token.`: known by its name (rule 111.10).
        if (preg_match('/^(an?|two|three) Spellgorger Weird tokens?$/', $m[2], $known)) {
            return [['type' => 'token', 'amount' => (int) self::amount($known[1]), 'token' => [
                'name' => 'Spellgorger Weird', 'type' => 'Token Creature — Weird', 'types' => ['Creature'], 'subtypes' => ['Weird'], 'colors' => ['R'], 'power' => '2', 'toughness' => '2',
                'text' => 'Whenever you cast a noncreature spell, put a +1/+1 counter on this creature.', 'manaCost' => '{2}{R}',
            ]] + $for];
        }
        $effects = [];
        foreach (preg_split('/,? and (?=(?:'.self::TOKEN_COUNT.') )|, (?=(?:'.self::TOKEN_COUNT.') )/', $m[2]) as $index => $part) {
            // `Redwing, a legendary 1/1 blue Bird Scout creature token`: its name first.
            if ($index === 0 && preg_match("/^[A-Z][\\w', -]*$/", $part) && ! str_contains($part, ' token')) {
                $name = $part;

                continue;
            }
            $token = self::createdToken($part);
            if ($token === null || $for !== [] && isset($token['target']) || isset($name) && $token['amount'] !== 1) {
                return null;
            }
            if (isset($name)) {
                $token['token']['name'] = $name;
                unset($name);
            }
            // One target, however many kinds of tokens that player creates.
            $effects[] = $token + ($effects !== [] && isset($for['target']) ? ['sameTarget' => true] : $for);
        }

        return $effects === [] || isset($name) ? null : $effects;
    }

    /**
     * One kind of token: `two tapped 1/1 white Soldier creature tokens with flying`.
     *
     * @param string $text After `create`.
     *
     * @return array|null
     */
    private static function createdToken(string $text): ?array
    {
        $colors = 'white|blue|black|red|green|colorless';
        if (! preg_match('/^('.self::TOKEN_COUNT.') ((?:tapped and attacking |tapped |legendary |snow )*)(?:(\d+|X)\/(\d+|X) )?((?:tapped |legendary )*)((?:(?:'.$colors.')(?:(?:, and |, | and )(?:'.$colors.'))*) )?([A-Z][\w\'-]*(?: [A-Z][\w\'-]*)* )?((?:(?:snow|artifact|enchantment|land|creature) )*)tokens?((?:,? (?:named|with|that\'s|that are|tapped|attached) .+)?)$/', $text, $m)
            || ($count = self::amount($m[1])) === null) {
            return null;
        }
        [, , $first, $power, $toughness, $second, $color, $subtypes, $types, $rest] = $m;
        $is = $first.$second;
        $effect = ['type' => 'token', 'amount' => $count];
        $subtypes = $subtypes === '' ? [] : explode(' ', trim($subtypes));
        $types = $types === '' ? [] : array_map('ucfirst', explode(' ', trim($types)));
        $letters = fn (string $words): array => array_values(array_filter(array_map(fn (string $word) => self::COLOR_WORDS[strtolower($word)] ?? null, preg_split('/, and |, | and /', trim($words)))));
        $color = $letters($color);
        $keywords = $lines = [];
        $name = null;
        while ($rest !== '') {
            if (preg_match("/^ named ([A-Z][\\w',-]*(?: (?:[A-Z][\\w'-]*|of|the|and|from))*)(?= with | that|$)/", $rest, $part)) {
                $name = $part[1];
            } elseif (preg_match('/^,? with (.+?)(?= that\'s | that are | named | tapped and |$)/', $rest, $part)) {
                foreach (preg_split('/,\s*(?:and\s+)?|\s+and\s+/', trim($part[1], ', ')) as $word) {
                    if (($given = self::keywordList($word)) === null || preg_grep('/^'.self::GIVEN.'/', $given) !== []) {
                        $given = null;
                        // `with training`, `with crew 1`: any line it could have as a card.
                        $kind = trim(implode(' ', $types).' — '.implode(' ', $subtypes), ' —');
                        if (! preg_match('/^[a-z]+ (?:\d+|\{[^ ]+\})$|^[a-z]+$/', $word) || ! self::isRead(ucfirst($word), $kind)) {
                            return null;
                        }
                        $lines[] = ucfirst($word);
                    }
                    $keywords = [...$keywords, ...(array) $given];
                }
            } elseif (preg_match("/^(?:,? that(?:'s| are)| tapped and attacking)(?: (tapped)?(?: and )?(attacking)?)?(?= named | with |$)/", $rest, $part) && trim($part[0]) !== "that's") {
                $effect += str_contains($part[0], 'attacking') ? ['attacking' => true] : ['tapped' => true];
            } elseif (preg_match("/^,? that(?:'s| are) (all colors|(?:{$colors})(?:(?:, and |, | and )(?:{$colors}))*)(?= named | with |$)/", $rest, $part) && $color === []) {
                $color = $part[1] === 'all colors' ? ['W', 'U', 'B', 'R', 'G'] : $letters($part[1]);
            } elseif ($count === 1 && preg_match("/^ that's blocking (.+)$/", $rest, $part)) {
                // `… creature token that's blocking target creature attacking you.`: that one is its target.
                $aimed = $part[1] === 'CARDNAME' || $part[1] === 'it' ? [] : self::plainSentence("Destroy {$part[1]}");
                if ($aimed === null || $aimed !== [] && (count($aimed) !== 1 || ! isset($aimed[0]['target']))) {
                    return null;
                }
                $effect += ['blocking' => true] + ($aimed === [] ? ['self' => true] : ['target' => $aimed[0]['target']]);
            } elseif (preg_match('/^ attached to (.+)$/', $rest, $part) && end($subtypes) === 'Role' && $count === 1) {
                $attach = match (true) {
                    in_array($part[1], ['it', 'CARDNAME'], true) => ['self' => true],
                    ($kind = self::TARGETS[strtolower($part[1])] ?? null) !== null && in_array(ltrim($kind, '?'), self::CREATURE_KINDS, true) => ['target' => $kind],
                    default => null,
                };
                if ($attach === null) {
                    return null;
                }
                $effect += ['attach' => true] + $attach;
            } else {
                return null;
            }
            $rest = substr($rest, strlen($part[0]));
        }
        if (str_contains($is, 'tapped')) {
            $effect[str_contains($is, 'attacking') ? 'attacking' : 'tapped'] = true;
        }
        if (end($subtypes) === 'Role') {
            $role = implode(' ', array_slice($subtypes, 0, -1));

            return ! isset($effect['attach']) || ! isset(self::ROLE_TOKEN_TEXT[$role]) || $types !== [] || $color !== [] || $power !== '' || [...$keywords, ...$lines] !== [] || $name !== null ? null : ['type' => 'token', 'amount' => $count, 'token' => [
                'name' => "{$role} Role", 'type' => 'Token Enchantment — Aura Role', 'types' => ['Enchantment'], 'subtypes' => ['Aura', 'Role'], 'colors' => [],
                'text' => "Enchant creature\n".self::ROLE_TOKEN_TEXT[$role], 'manaCost' => null,
            ]] + $effect;
        }
        if ($types === []) {
            // Mutable Explorer: a land token known by its name.
            if ($subtypes === ['Mutavault'] && $color === [] && $power === '' && [...$keywords, ...$lines] === [] && $name === null && ! preg_match('/legendary|snow/', $is)) {
                return ['type' => 'token', 'amount' => $count, 'token' => [
                    'name' => 'Mutavault', 'type' => 'Token Land', 'types' => ['Land'], 'subtypes' => [], 'colors' => [],
                    'text' => "{T}: Add {C}.\n{1}: This land becomes a 2/2 creature with all creature types until end of turn. It's still a land.", 'manaCost' => null,
                ]] + $effect;
            }
            // A token known by its name.
            return count($subtypes) !== 1 || ! isset(self::ARTIFACT_TOKEN_TEXT[$subtypes[0]]) || $color !== [] || $power !== '' || [...$keywords, ...$lines] !== [] || $name !== null || preg_match('/legendary|snow/', $is) ? null
                : ['type' => 'token', 'amount' => $count, 'token' => self::artifactToken($subtypes[0])] + $effect;
        }
        $creature = in_array('Creature', $types, true);
        $counted = $creature && $power === '' && array_filter($keywords, fn (string $keyword) => preg_match('/^'.self::QUOTED.'$/', $keyword) && preg_match("/power and toughness are each equal to/", self::$quotes[$keyword] ?: '')) !== [];
        // A Vehicle has a size too.
        $sized = $creature || in_array('Vehicle', $subtypes, true);
        if ($sized !== ($power !== '' || $counted) || $creature && $subtypes === [] || ! $creature && $subtypes === [] && $name === null) {
            return null;
        }
        $super = array_map('ucfirst', array_filter(['legendary', 'snow'], fn (string $word) => str_contains($is, $word) || $word === 'snow' && in_array('Snow', $types, true)));
        $types = array_values(array_diff($types, ['Snow']));
        $line = trim(implode(' ', $super).' ').($super === [] ? '' : ' ').'Token '.implode(' ', $types).($subtypes === [] ? '' : ' — '.implode(' ', $subtypes));

        return ['type' => 'token', 'amount' => $count, 'token' => [
            'name' => $name ?? implode(' ', $subtypes).' Token',
            'type' => $line, 'types' => $types, 'subtypes' => $subtypes, 'colors' => $color,
        ] + ($super === [] ? [] : ['supertypes' => $super]) + ($sized ? ['power' => $counted ? '*' : $power, 'toughness' => $counted ? '*' : $toughness] : []) + ['text' => implode("\n", array_filter([self::tokenText($keywords), ...$lines])), 'manaCost' => null]] + $effect;
    }

    /**
     * How many tokens it is instead, in `create four of those tokens instead`.
     *
     * @param string  $text
     * @param array[] $effects So far; the last one creates them.
     *
     * @return int|null
     */
    private static function moreTokens(string $text, array $effects): ?int
    {
        $last = end($effects);

        return $last !== false && $last['type'] === 'token' && is_int($last['amount']) && ! isset($last['unkicked']) && preg_match('/^(?:create (\w+) of those tokens instead|instead create (\w+) of those tokens)$/', $text, $m)
            && is_int($more = self::amount($m[2] ?? $m[1])) ? $more : null;
    }

    /**
     * Puts a card's own name back in the names of its tokens, `Koma's Coil`.
     *
     * @param CardDefinition $card
     * @param array          $read What was read.
     *
     * @return array
     */
    public static function withTokenNames(CardDefinition $card, array $read): array
    {
        if (! str_contains($card->text, ' token')) {
            return $read;
        }
        array_walk_recursive($read, function (mixed &$value, int|string $key) use ($card): void {
            if ($key !== 'name' || ! is_string($value) || ! str_contains($value, 'CARDNAME')) {
                return;
            }
            foreach (self::namesOf($card) as $name) {
                if (str_contains($card->text, $named = str_replace('CARDNAME', $name, $value))) {
                    $value = $named;

                    return;
                }
            }
        });

        return $read;
    }
}
