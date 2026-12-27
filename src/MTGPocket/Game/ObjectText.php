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
 * Reads a description of objects as a card says it, such as `nonartifact,
 * nonblack creature`, `artifact or enchantment` or `creature or Vehicle with
 * mana value 3 or less`, into a {@see Selector}.
 *
 * It answers only when it understands every word up to where it stops, so a
 * qualifier it does not know is left in the sentence and keeps that unread.
 *
 * @since 0.8.0
 */
final class ObjectText
{
    /** Words that name what something is: any of them can stand alone. */
    private const array NOUNS = ['creature', 'artifact', 'enchantment', 'land', 'planeswalker', 'battle', 'token', 'instant', 'sorcery', 'permanent'];

    /** Words that only qualify a noun. */
    private const array ADJECTIVES = [
        'white' => 'color:W', 'blue' => 'color:U', 'black' => 'color:B', 'red' => 'color:R', 'green' => 'color:G',
        'colorless' => 'colorless', 'colored' => 'not:colorless', 'multicolored' => 'multicolored', 'monocolored' => 'monocolored', 'two-color' => 'hues:2', 'three-color' => 'hues:3', 'historic' => 'historic',
        'basic' => 'basic', 'snow' => 'snow', 'legendary' => 'legendary', 'modified' => 'modified', 'renowned' => 'renowned',
        'tapped' => 'tapped', 'untapped' => 'not:tapped', 'attacking' => 'attacking', 'blocking' => 'blocking', 'unblocked' => 'unblocked', 'blocked' => 'blocked', 'attached' => 'stuck:creature', 'enchanted' => 'enchanted', 'unenchanted' => 'not:enchanted', 'equipped' => 'equipped', 'goaded' => 'goaded', 'transformed' => 'transformed', 'suspected' => 'suspected',
        'face-down' => 'facedown', 'face-up' => 'not:facedown', 'double-faced' => 'twofaced', 'modal' => 'modal',
    ];

    /** Rule 700.12: a word for several creature types. */
    private const string OUTLAW = 'sub:Assassin|sub:Mercenary|sub:Pirate|sub:Rogue|sub:Warlock|changeling';

    /** Subtypes that are not creature types, so a changeling does not have them. */
    public const array NONCREATURE_SUBTYPES = [
        'Aura', 'Equipment', 'Vehicle', 'Treasure', 'Food', 'Clue', 'Blood', 'Map', 'Forest', 'Island', 'Swamp', 'Mountain', 'Plains', 'Saga', 'Gate', 'Desert', 'Cave', 'Town', 'Sphere',
        'Lesson', 'Class', 'Room', 'Shrine', 'Curse', 'Role', 'Background', 'Case', 'Spacecraft', 'Planet', 'Incubator', 'Powerstone', 'Gold', 'Junk', 'Lander', 'Arcane', 'Fortification',
        'Contraption', 'Adventure', 'Omen', 'Locus', 'Lair', 'Urza', 'Mine', 'Tower', 'Trap', 'Cartouche', 'Rune', 'Siege', 'Attraction', 'Stone',
    ];

    private const array BASIC_LAND_TYPES = ['Forest', 'Island', 'Swamp', 'Mountain', 'Plains'];

    /** Capitalized words that are not subtypes. */
    private const array NOT_SUBTYPES = ['Aura and Equipment', 'You', 'Your', 'CARDNAME', 'If', 'It', 'Its', 'That', 'Then', 'They', 'This', 'Target', 'Each', 'All', 'Other', 'Another', 'Put', 'Return', 'Destroy', 'Exile', 'Draw', 'Add', 'Create', 'Choose', 'Until', 'When', 'Whenever', 'Activate', 'Untap', 'Tap', 'Sacrifice', 'Search', 'Counter', 'Gain', 'Commander', 'Adventure', 'Face', 'At', 'For', 'In', 'On', 'As', 'During', 'After', 'Before', 'With', 'Where', 'Players', 'Spells', 'Cast', 'Look', 'Reveal', 'Shuffle', 'Discard', 'Mill', 'Enchant', 'Pay', 'Remove', 'Prevent', 'Regenerate', 'Goad', 'Up', 'Any', 'No', 'One', 'Two', 'Three', 'Only', 'Opponents', 'Cards', 'Attach', 'Copy', 'Double', 'Fight', 'Move', 'Play', 'Roll', 'Flip', 'Turn', 'Take', 'Switch', 'Transform', 'Amass', 'Proliferate', 'Investigate', 'Populate', 'Scry', 'Surveil', 'Spend', 'Enters', 'Distribute', 'Divide', 'Those', 'These', 'Hosted'];

    private const string KEYWORDS = 'flying|flash|trample|deathtouch|lifelink|menace|reach|haste|vigilance|skulk|first strike|double strike|defender|indestructible|hexproof|shroud|infect|shadow|horsemanship|fear|intimidate|wither|toxic|decayed|shroud|(?:island|swamp|forest|mountain|plains)walk';

    /** Keyword abilities that are looked for in the text of a card. */
    private const string SAID = 'mutate|cycling|flashback|disguise|disturb|warp|cascade|foretell|morph|madness|kicker|escape|suspend|freerunning|unearth|modular|awaken|level up|embalm|eternalize';

    /** What happened to an object this turn, or what it did; see {@see Game::didThisTurn()}. Lines say `buried` and `binned` of cards. */
    private const array THIS_TURN = [
        '(?:that (?:was|were) )?dealt damage' => 'did:hurt',
        '(?:that (?:was|were) )?dealt noncombat damage' => 'did:scorched',
        'that (?:was|were) activated' => 'did:activated',
        'that dealt damage' => 'did:hitter',
        'that dealt damage to you' => 'did:hitter:you',
        'that dealt combat damage to you' => 'did:hitter:you_combat',
        'that attacked' => 'did:attacked',
        'that attacked a battle' => 'did:attacked_battle',
        'that attacked a planeswalker' => 'did:attacked_planeswalker',
        'that blocked' => 'did:blocked',
        'that attacked or blocked' => 'did:attacked|did:blocked',
        'that blocked or (?:was|were) blocked' => 'did:blocked|did:was_blocked',
        'that entered(?: the battlefield)?' => 'did:entered',
        'that entered(?: the battlefield)? under your control' => 'did:entered:you',
        'buried' => 'did:buried',
        'binned' => 'did:binned',
        // `that wasn't put there this combat`: Storrev, Devkarin Lich.
        'unbinned' => 'not:did:binned:combat',
        'that you discarded' => 'did:discarded',
        'that you\'ve put one or more \+1\/\+1 counters on' => 'did:countered_+1/+1:you',
        'dealt damage by CARDNAME' => 'victim:self',
        'that (?:crewed|saddled) (?:it|CARDNAME)' => 'crewer:self',
        'crewed by CARDNAME' => 'crewed_by:self',
        'dealt damage by (?:enchanted|equipped) creature' => 'victim:host',
    ];

    /**
     * Reads the description at the start of a text.
     *
     * @param string $text
     * @param bool   $counts Whether `with mana value X or less` and the like may be part of it; see DescribedText::counted().
     *
     * @return array{selector: string, length: int, noun: string, plain: bool, rest: string, creatures: bool, plural: bool}|null
     *     What it selects, how much of the text it takes, `card` or `spell` when it names those, whether it is
     *     one word, what follows it, whether each is a creature, and whether it is a plural.
     */
    public static function read(string $text, bool $counts = false): ?array
    {
        // `red instant or sorcery spell`: either of them, and red.
        if (preg_match('/^(white|blue|black|red|green|colorless|multicolored) (?=instant or sorcery (?:spell|card))/', $text, $m) && ($read = self::read(substr($text, strlen($m[0])), $counts)) !== null) {
            return ['selector' => self::ADJECTIVES[$m[1]].'&'.$read['selector'], 'length' => strlen($m[0]) + $read['length'], 'plain' => false] + $read;
        }
        // `Assassin card or card with freerunning`: either of them.
        if (preg_match('/^([A-Z][a-z]+ card) or card with ('.self::SAID.')\b/', $text, $m) && ($read = self::read($m[1], $counts)) !== null && ! str_contains($read['selector'], '&')) {
            return ['selector' => "{$read['selector']}|says:{$m[2]}", 'length' => strlen($m[0]), 'plain' => false, 'rest' => substr($text, strlen($m[0]))] + $read;
        }
        $items = [[]];
        $joins = [];
        $noun = '';
        $length = 0;
        $words = 0;
        $end = '';
        [$named, $plural] = [false, false];
        $rest = $text;
        // `a card with mana value X or less`, `target spell with mana value 2`: any at all.
        if ($counts && preg_match('/^(card|spell)(s?)(?=(?: that(?: is| are|\'s|\'re| isn\'t| aren\'t))? of the chosen | of a type chosen this way\b| (?:buried|(?:un)?binned|that you discarded) this turn\b| with (?:mana value|\{[HX]\}|equal|lesser|the same name|the chosen name|that name|a name|(?:an? )?(?:'.self::SAID.')\b(?! or))| that\'s both | (?:not )?named [A-Z]| that (?:has|have|doesn\'t have|don\'t have) the same name| that (?:doesn\'t |don\'t )?shares? (?:an?|no|at least one) | that ha(?:s|ve) an Adventure\b| that are instant cards, sorcery cards, and\/or have an Adventure\b| that shares? a card type with )/', $text, $m) && ([$terms, $taken] = self::limit(substr($text, strlen($m[0])), true) ?? [null, 0]) && $terms !== null) {
            $length = strlen($m[0]) + $taken;

            return ['selector' => implode('&', $terms), 'length' => $length, 'noun' => $m[1], 'plain' => false, 'rest' => substr($text, $length), 'creatures' => false, 'plural' => $m[2] !== ''];
        }
        // The words up to the first that is not one of a description.
        while (preg_match('/^(?<join>,? and\/or |, or |, and | or | and |, | |)(?<word>[A-Za-z][A-Za-z\'-]*)/', $rest, $m) && ($length === 0) === ($m['join'] === '')) {
            // `creatures blocking enchanted creature`: what follows a noun says something else about it.
            if ($m['join'] === ' ' && ($plural || $named && (self::word($m['word'])['kind'] ?? '') === 'adjective') && ! preg_match('/^(?:cards?|spells?)$/', $m['word'])) {
                break;
            }
            // `Tapped creatures you control have …`: the first word of a sentence is capitalized.
            if ($noun !== '' || ($term = self::word($m['word']) ?? ($length === 0 ? self::word(lcfirst($m['word'])) : null)) === null) {
                if ($noun !== '' || ! preg_match('/^(card|spell)s?$/', $m['word'], $suffix) || $m['join'] !== ' ') {
                    break;
                }
                $noun = $suffix[1];
            } elseif ($m['join'] === ' ' || $m['join'] === '') {
                $items[array_key_last($items)][] = $term;
                $words++;
            } else {
                $items[] = [$term];
                $joins[] = $m['join'];
                $words++;
            }
            $length += strlen($m[0]);
            $rest = substr($text, $length);
            $end = $m['word'];
            $named = $noun === '' && $term !== null && $term['kind'] !== 'adjective';
            $plural = $named && self::isPlural($end);
        }
        if ($words === 0 || ($all = self::join($items, $joins, $noun)) === null) {
            return null;
        }
        [$parts, $last, $creatures] = $all;
        $plain = $words === 1;
        // `Skeletons and other Zombies you control`: a Skeleton can be the one that says so.
        $kind = array_values(array_diff($last, ['creature']));
        if ($parts === [] && count($kind) === 1 && str_starts_with($kind[0], 'sub:') && preg_match('/^ and other (?=[A-Z])/', $rest, $m) && ($others = self::read(substr($rest, strlen($m[0])), $counts)) !== null && $others['noun'] === '' && preg_match('/^[^&]+(?=(?:&creature)?$)/', $others['selector'], $other)) {
            return ['selector' => self::write([], ["{$kind[0]}|{$other[0]}", "{$kind[0]}|other"], [], false), 'length' => $length + strlen($m[0]) + $others['length'], 'plain' => false] + $others;
        }
        // Something it does not know belongs to the last word, or that is an ability word: `Metalcraft — Creatures you control …`.
        if (preg_match('/^(?:[\w\'-]| —)/u', $rest)) {
            return null;
        }
        $limits = [];
        while (preg_match('/^(?<controller> you control| an opponent controls| you don\'t control| your opponents control| defending player controls)?(?<limit> (?:not )?(?:chosen this way|tapped this way|chosen for CARDNAME yet|picked with CARDNAME)\b.*| of (?:that crowd|that pair just now|those just now|a type chosen this way)\b.*| you own\b.*| you (?:control but|neither own)\b.*|(?: that(?:\'s| is|\'re| are))? attacking (?:you|enchanted player|an opponent|a battle)\b.*| with .+| without .+| that was cast for its .+| whose power and toughness .+| other than (?:enchanted|equipped|that|THATONE)\b.*| that do(?:esn\'t|n\'t) have a name\b.*| that (?:is snow or )?could produce .+| (?:whose controller|controlled by a player who) was dealt combat damage by .+|(?: that(?: is| are|\'s|\'re| isn\'t| aren\'t))? of the chosen .+| (?:not )?named .+| that (?:has|have|doesn\'t have|don\'t have) the same name .+| that(?:\'s| is|\'re| are| isn\'t| aren\'t) (?!both |one or more )[\w-]+.*| that(?:\'s| is|\'re| are) (?:both|one or more colors).*| that entered or was cast from .+| that entered since your last turn ended| that(?:\'s| is|\'re| are| isn\'t| aren\'t) exactly .+|(?: that(?:\'s| is|\'re| are))? (?:blocking|blocked by|attached to|paired with) .+| wearing (?:enchanted|that) Equipment\b.*| that (?:(?:was |were )?blocked|convoked) .+| (?:CARDNAME|it|that creature) (?:was )?blocked .+| that (?:has|have) .+| that (?:doesn\'t |don\'t )?shares? (?:an?|no|at least one) .+? with .+| with the same controller as .+|(?: that| (?=dealt |crewed by )| (?=(?:buried|(?:un)?binned) this)).* this turn\b.*)/', $rest, $m) && ($limit = self::limit($m['limit'], $counts)) !== null) {
            // `artifact or creature with flying`: only the last has it, as only creatures do.
            [$terms, $taken, $onCreature] = $limit;
            if ($onCreature && ! $creatures) {
                $last = [...$last, ...$terms];
            } else {
                $limits = [...$limits, ...$terms];
            }
            $plain = false;
            // The controller stays behind for the sentence to read.
            $rest = $m['controller'].substr($m['limit'], $taken);
            $length += $taken;
            if ($m['controller'] !== '') {
                break;
            }
        }
        $selector = self::write($parts, $last, $limits, $noun !== '');
        // `an instant or sorcery card or a creature card with flying`: either of two descriptions.
        if ($selector !== null && $noun !== '' && preg_match('/^ or an? (?=[^.,]*\bwith )/', $rest, $m) && ($or = self::read(substr($rest, strlen($m[0])), $counts)) !== null && $or['noun'] === $noun
            && ! str_contains("&{$selector}&{$or['selector']}", '&not:')) {
            $both = [];
            foreach (explode('&', $selector) as $one) {
                foreach (explode('&', $or['selector']) as $other) {
                    $both[] = implode('|', array_unique([...explode('|', $one), ...explode('|', $other)]));
                }
            }

            return ['selector' => implode('&', array_unique($both)), 'length' => $length + strlen($m[0]) + $or['length'], 'plain' => false, 'creatures' => $creatures && $or['creatures']] + $or;
        }

        return $selector === null ? null : ['selector' => $selector, 'length' => $length, 'noun' => $noun, 'plain' => $plain, 'rest' => $rest, 'creatures' => $creatures, 'plural' => self::isPlural($end)];
    }

    /**
     * The descriptions in a text in words again, for players: `protection from {artifact&mv_le_3}`, `affinity for sub:Plains`.
     *
     * @param string $text
     *
     * @return string
     */
    public static function say(string $text): string
    {
        $said = (string) preg_replace_callback('/\{([a-z][^{}]*)\}/', function (array $m): string {
            [$first, $nouns, $last] = [[], [], []];
            foreach (explode('&', $m[1]) as $part) {
                $not = str_starts_with($part, 'not:');
                $kind = 'adjective';
                $words = [];
                foreach (array_diff(explode('|', $not ? substr($part, 4) : $part), ['changeling']) as $term) {
                    [$name, $value] = explode(':', $term, 2) + [1 => ''];
                    $number = Selector::number($term);
                    [$kind, $words[]] = match (true) {
                        str_starts_with($term, 'called_') => ['with', 'that name'],
                        str_starts_with($term, 'alike_') => ['who', 'that shares a '.array_flip(AlikeText::SHARED)[explode('_', $term)[1]].' with it'],
                        str_starts_with($term, 'hued_is_') => ['adjective', strtolower(Game::WORDS['color'][substr($term, 8)] ?? 'of the chosen color')],
                        str_starts_with($term, 'kind_is_') => ['noun', $term === 'kind_is_chosen' ? 'card of the chosen type' : substr($term, 8)],
                        str_starts_with($term, 'parity_is_') => ['with', strtolower(substr($term, 10)).' mana value'],
                        $name === 'named' => ['with', "the name {$value}"],
                        in_array($number[0] ?? strstr($term, '_', true), ['id', 'seat', 'owner'], true) => ['adjective', 'other'],
                        $number !== null => ['with', ['mv' => 'mana value', 'pow' => 'power', 'tou' => 'toughness', 'size' => 'total power and toughness'][$number[0]]." {$number[2]}".['ge' => ' or greater', 'le' => ' or less', 'lt' => ' or less', 'is' => ''][$number[1]]],
                        str_contains($term, '_#') => ['with', 'a '.['mv' => 'mana value', 'pow' => 'power', 'tou' => 'toughness'][strstr($term, '_', true)].' that is counted'],
                        $term === 'even' => ['with', $not ? 'an odd mana value' : 'an even mana value'],
                        $name === 'costs' => ['with', "mana cost {{$value}}"],
                        $term === 'x_cost' => ['with', '{X} in its mana cost'],
                        $name === 'did' => ['who', ['hurt' => 'that was dealt damage', 'hitter' => 'that dealt damage', 'was_blocked' => 'that was blocked', 'buried' => 'that died', 'binned' => 'put there', 'entered:you' => 'that entered'][$value] ?? "that {$value}"],
                        $name === 'kw' => ['with', $value],
                        $name === 'counter' && str_contains($value, '*') => ['with', preg_replace(['/^(.+)\*(\d+)$/', '/ any /'], ['$2 or more $1 counters', ' '], $value)],
                        $name === 'counter' => ['with', $value === 'any' ? 'a counter' : "a {$value} counter"],
                        $name === 'cast' => ['who', "that was cast for its {$value} cost"],
                        $name === 'you' => ['who', 'you control'],
                        $name === 'opp' => ['who', 'an opponent controls'],
                        $name === 'sub' => ['noun', $value],
                        in_array($name, self::NOUNS, true) => ['noun', $name],
                        default => ['adjective', (string) (array_search($term, self::ADJECTIVES, true) ?: $term)],
                    };
                }
                $phrase = implode(' or ', $words);
                match (true) {
                    $kind === 'who' => array_unshift($last, $phrase),
                    $kind === 'with' => $last[] = ($not ? 'without ' : 'with ').$phrase,
                    $not => $first[] = $phrase === 'tapped' ? 'untapped' : "non-{$phrase}",
                    $kind === 'noun' => $nouns[] = $phrase,
                    default => $first[] = $phrase,
                };
            }

            return implode(' ', [...$first, ...($nouns === [] ? ['permanent'] : $nouns), ...$last]);
        }, (string) preg_replace('/(?<= )sub:(?=[A-Z])/', '', $text));

        // `protection from red`, rather than from red permanents.
        return (string) preg_replace('/\b((?:protection|hexproof) from [\w-]+(?: [\w-]+)*?) permanent\b(?! with)/', '$1', $said);
    }

    /**
     * What one word selects.
     *
     * @return array{term: string, kind: string}|null
     */
    private static function word(string $word): ?array
    {
        $singular = match (true) {
            $word === 'sorceries' => 'sorcery',
            in_array(rtrim($word, 's'), self::NOUNS, true) => rtrim($word, 's'),
            default => $word,
        };
        if (in_array($singular, self::NOUNS, true)) {
            return ['term' => $singular === 'permanent' ? 'permanent' : $singular, 'kind' => 'noun'];
        }
        if ($singular === $word && in_array($word, ['outlaw', 'outlaws'], true)) {
            return ['term' => self::OUTLAW, 'kind' => 'subtype'];
        }
        // `Commander creatures you own have …`, `target commander`.
        if (preg_match('/^commanders?$/', $word)) {
            return ['term' => 'commander', 'kind' => 'subtype'];
        }
        if (isset(self::ADJECTIVES[$word])) {
            return ['term' => self::ADJECTIVES[$word], 'kind' => 'adjective'];
        }
        if ($word === 'non-outlaw') {
            return ['term' => 'not:'.self::OUTLAW, 'kind' => 'adjective'];
        }
        if (preg_match('/^non-?([A-Za-z]+)$/', $word, $m)) {
            $is = $m[1] === 'commander' || in_array($m[1], self::NOUNS, true) && $m[1] !== 'permanent' ? $m[1] : (self::ADJECTIVES[$m[1]] ?? (ctype_upper($m[1][0]) ? "sub:{$m[1]}" : null));

            return $is === null ? null : ['term' => (str_starts_with($is, 'sub:') && ! in_array($m[1], self::NONCREATURE_SUBTYPES, true) ? "not:{$is}|changeling" : "not:{$is}"), 'kind' => 'adjective'];
        }
        if (! ctype_upper($word[0]) || in_array($word, self::NOT_SUBTYPES, true) || self::word(lcfirst($word)) !== null || ($subtype = self::singular($word)) === null) {
            return null;
        }

        return ['term' => "sub:{$subtype}".(in_array($subtype, self::NONCREATURE_SUBTYPES, true) ? '' : '|changeling'), 'kind' => 'subtype'];
    }

    /** The subtype a word in either number names. */
    public static function singular(string $word): ?string
    {
        return match (true) {
            ! preg_match('/^[A-Z][a-z]+(?:-[A-Z][a-z]+)?$/', $word) => null,
            in_array($word, ['Plains', 'Bolas', 'Urza', 'Merfolk', 'Pegasus', 'Octopus', 'Fungus', 'Myr', 'Treefolk', 'Homunculus', 'Locus', 'Phoenix', 'Cyclops', 'Hippogriff', 'Colossus', 'Processus', 'Thrull', 'Nautilus', 'Walrus'], true) => $word,
            isset(['Elves' => 1, 'Wolves' => 1, 'Dwarves' => 1, 'Werewolves' => 1][$word]) => substr($word, 0, -3).'f',
            $word === 'Mice' => 'Mouse',
            $word === 'Oxen' => 'Ox',
            $word === 'Pegasi' => 'Pegasus',
            $word === 'Octopuses' => 'Octopus',
            $word === 'Foxes' => 'Fox',
            $word === 'Leeches' => 'Leech',
            $word === 'Sphinxes' => 'Sphinx',
            $word === 'Heroes' => 'Hero',
            $word === 'Eldrazi' => 'Eldrazi',
            in_array($word, ['Allies', 'Mercenaries', 'Harpies', 'Armies'], true) => substr($word, 0, -3).'y',
            str_ends_with($word, 's') && ! str_ends_with($word, 'ss') => substr($word, 0, -1),
            default => $word,
        };
    }

    /**
     * How the words between commas and `or`s belong together.
     *
     * @param array[]  $items Each the words said together: `tapped creature`.
     * @param string[] $joins What stands between them.
     *
     * @return array{0: array[], 1: string[], 2: bool}|null The alternatives before the last, the last, and whether all are creatures.
     */
    private static function join(array $items, array $joins, string $noun): ?array
    {
        $alternatives = [];
        $shared = [];
        $or = [];
        // `noncreature or Otter spell`, `legendary or Rat card`: either, as neither word is what it is.
        if ($noun !== '' && count($items) > 1 && self::every($items, fn (array $item) => count($item) === 1) && array_diff($joins, [', ', ' or ', ', or ']) === []
            && count(array_unique(array_map(fn (array $item) => $item[0]['kind'] === 'adjective', $items))) === 2) {
            $lists = array_map(fn (array $item) => [$item[0]['term']], $items);

            return [array_slice($lists, 0, -1), end($lists), false];
        }
        foreach ($items as $i => $item) {
            $terms = array_column($item, 'term');
            $named = array_filter($item, fn (array $word) => $word['kind'] !== 'adjective') !== [];
            if (! $named && isset($items[$i + 1])) {
                if ($joins[$i] === ', ' && count($terms) === 1 && str_starts_with($terms[0], 'not:')) {
                    // `nonartifact, nonblack creature`: both.
                    $shared[] = $terms[0];

                    continue;
                }
                // `white or blue creature`, `attacking or blocking creature`: either.
                if (count($terms) !== 1 || str_contains($joins[$i], 'and ') || str_starts_with($terms[0], 'not:')) {
                    return null;
                }
                $or[] = $terms[0];

                continue;
            }
            if ($or !== []) {
                // Its own first word is the last of them.
                if ($item[0]['kind'] !== 'adjective' || str_starts_with($terms[0], 'not:') || $alternatives !== []) {
                    return null;
                }
                $shared[] = implode('|', [...$or, array_shift($terms)]);
                $or = [];
            }
            if (! $named && $noun === '') {
                return null;
            }
            $alternatives[] = ['terms' => $terms, 'item' => $item];
        }
        if ($or !== [] || $alternatives === []) {
            return null;
        }
        if (count($alternatives) > 1) {
            $adjective = fn (array $alternative) => array_filter($alternative['item'], fn (array $word) => $word['kind'] === 'adjective') !== [];
            $basic = self::every($alternatives, fn (array $a) => array_filter($a['terms'], fn (string $term) => $term !== 'basic' && ! in_array(substr($term, 4), self::BASIC_LAND_TYPES, true)) === []);
            if ($alternatives[0]['terms'][0] === 'not:token' && $shared === [] && array_filter(array_slice($alternatives, 1), $adjective) === []) {
                // `nontoken creature or planeswalker`: neither is a token, or it would say so of the other.
                $shared[] = 'not:token';
                array_shift($alternatives[0]['terms']);
            } elseif ($basic && $alternatives[0]['terms'][0] === 'basic') {
                // `basic Swamp, Forest, or Island`: each of them basic.
                $shared[] = 'basic';
                array_shift($alternatives[0]['terms']);
            } elseif ($shared === [] && in_array($alternatives[0]['terms'][0], ['attacking', 'blocking', 'tapped', 'not:tapped'], true)
                && self::every($alternatives, fn (array $a) => str_ends_with(($kinds = array_values(array_diff($a['terms'], $a === end($alternatives) ? ['creature'] : [])))[count($kinds) - 1] ?? '', '|changeling') && count($kinds) === ($a === $alternatives[0] ? 2 : 1))) {
                // `attacking Wolf or Werewolf`, `tapped Merfolk or Kithkin creature`: creatures alike, and it is so of both.
                $shared[] = array_shift($alternatives[0]['terms']);
            } elseif ($shared !== [] || $adjective($alternatives[0]) && ! self::every($alternatives, fn (array $a) => $adjective($a))) {
                // `tapped artifact or creature`: a reader cannot tell whether both are tapped.
                return null;
            }
        }
        // `Walls and creatures with flying`: Walls are creatures already, so what follows is about the last.
        $walls = count($alternatives) > 1 && in_array('creature', $alternatives[array_key_last($alternatives)]['terms'], true)
            && array_filter(array_slice($alternatives, 0, -1), fn (array $alternative) => str_ends_with(implode('&', $alternative['terms']), '|changeling')) !== [];
        $lists = array_map(fn (array $alternative) => $alternative['terms'], $alternatives);
        $last = [...array_pop($lists), ...($lists === [] ? $shared : [])];
        $creatures = ! $walls && self::every([...$lists, $last], fn (array $terms) => array_intersect($terms, ['creature', 'sub:Vehicle']) !== []
            || array_filter($terms, fn (string $term) => str_starts_with($term, 'sub:') && str_ends_with($term, '|changeling')) !== []);

        return [$lists === [] ? [] : [...$lists, ...($shared === [] ? [] : [['&', ...$shared]])], $last, $creatures];
    }

    /** Whether a word is in the plural; `Merfolk` can be either, and is read as one. */
    private static function isPlural(string $word): bool
    {
        return in_array($word, ['Mice', 'Oxen', 'Pegasi'], true) || preg_match('/s$/', $word) === 1 && ! preg_match('/(?:ss|us|Plains|Bolas|Cyclops)$/', $word);
    }

    /**
     * Whether everything a selector asks for is a creature.
     *
     * @param string $selector
     *
     * @return bool
     */
    public static function isCreature(string $selector): bool
    {
        return array_filter(explode('&', $selector), fn (string $part) => ! str_starts_with($part, 'not:') && array_diff(explode('|', $part), ['creature', 'changeling']) === array_filter(explode('|', $part), fn (string $term) => str_starts_with($term, 'sub:') && ! in_array(substr($term, 4), self::NONCREATURE_SUBTYPES, true))) !== [];
    }

    private static function every(array $items, \Closure $is): bool
    {
        return array_filter($items, fn (array $item) => ! $is($item)) === [];
    }

    /**
     * ` with flying`, ` with mana value 3 or less`, ` without flying` …
     *
     * @return array{0: string[], 1: int, 2: bool}|null The terms, how much of the text they take, and whether only creatures have it.
     */
    private static function limit(string $text, bool $counts): ?array
    {
        if ($counts && ($counted = self::countedLimit($text) ?? NameText::limit($text) ?? AlikeText::limit($text) ?? TextParser::chosenLimit($text)) !== null) {
            return $counted;
        }
        // `a creature that entered or was cast from a graveyard`: asked as it enters, or right after.
        if (preg_match('/^ that (?:entered or was cast from (?:(?<whose>a|your) )?(?<zone>graveyard|exile|library))(?![\w\'-])/', $text, $m)) {
            return [["did:entered_{$m['zone']}".($m['whose'] === 'your' ? ':you' : '')], strlen($m[0]), false];
        }
        if (preg_match('/^ that entered since your last turn ended(?![\w\'-])/', $text, $m)) {
            return [['did:entered_lately'], strlen($m[0]), false];
        }
        // `a creature dealt damage this turn by a source you controlled`
        if (preg_match('/^ dealt damage this turn by a source you controlled(?![\w\'-])/', $text, $m)) {
            return [['victim:you'], strlen($m[0]), true];
        }
        // `another creature dealt damage this turn by a Spider you controlled`
        if (preg_match('/^ dealt damage this turn by an? ([A-Z][a-z]+) you controlled(?![\w\'-])/', $text, $m)) {
            return [["victim:you+{$m[1]}"], strlen($m[0]), true];
        }
        // `target permanent you own but don't control`, `each permanent you own that your opponents control`
        if (preg_match("/^ (?:you own (?:but don't|and don't) control|you own that (?:your opponents|an opponent) controls?|(you control but (?:don't|do not) own)|(you neither own nor control))(?![\\w'-])/", $text, $m)) {
            return [isset($m[2]) ? ['opp', 'not:owned'] : (isset($m[1]) ? ['you', 'not:owned'] : ['opp', 'owned']), strlen($m[0]), false];
        }
        // `other nonland permanents you own and control`
        if (preg_match("/^ you (?:own and control|control and own)(?![\\w'-])/", $text, $m)) {
            return [['you', 'owned'], strlen($m[0]), false];
        }
        // `target creature you own`; cards you own somewhere are read by ExileText and AmountText.
        if (preg_match('/^ you own(?=$|[.,:;]| (?:and|becomes?|gets?|gains?|has|have|to|on|into|under|until|enters?|dies)\b)/', $text)) {
            return [['owned'], 8, false];
        }
        // `target creature you control that's attacking alone`
        if (preg_match('/^ that(?:\'s| is) attacking alone(?![\w\'-])/', $text, $m)) {
            return [['attacking', 'lone'], strlen($m[0]), true];
        }
        // `creatures attacking you`, and no planeswalker of yours.
        if (preg_match('/^(?: that(?:\'s| is|\'re| are))? attacking (you|enchanted player|(?:an|one of your) opponents?)(?<too> or a planeswalker you control)?(?! or\b)(?![\w\'-])/', $text, $m)) {
            return [isset($m['too']) ? ['attacking', 'opp'] : [['you' => 'attacks:you', 'enchanted player' => 'attacks:worn'][$m[1]] ?? 'attacks:opp'], strlen($m[0]), true];
        }
        if (preg_match('/^(?: that(?:\'s| is|\'re| are))? attacking a battle(?![\w\'-])/', $text, $m)) {
            return [['attacks:battle'], strlen($m[0]), true];
        }
        if (($facing = TextParser::facing($text)) !== null) {
            return $facing;
        }
        // `that blocked or was blocked by a legendary creature this turn`; see Combat::faced().
        if (preg_match("/^ that blocked or (?:was|were) blocked by an? (?:(?<how>legendary) creature|(?<type>[A-Z][a-z]+)) this turn(?![\\w'-])/", $text, $m)) {
            return [['did:faced_'.($m['type'] ?? ucfirst($m['how']))], strlen($m[0]), false];
        }
        foreach (self::THIS_TURN as $words => $did) {
            if (preg_match("/^ {$words} this turn(?![\\w'-])/", $text, $m)) {
                return [[$did], strlen($m[0]), false];
            }
        }
        // `with flying or haste`, `that have first strike, double strike, vigilance, and/or haste`
        if (preg_match('/^ (with|without) ('.self::KEYWORDS.')((?:(?:, (?:'.self::KEYWORDS.'))+,)? (?:and\/)?or (?:'.self::KEYWORDS.'))?(?![\w\'-])/', $text, $m)) {
            $any = 'kw:'.$m[2].implode('', array_map(fn (string $keyword) => "|kw:{$keyword}", preg_split('/,? (?:and\/)?or |, /', $m[3] ?? '', -1, PREG_SPLIT_NO_EMPTY)));

            return [[$m[1] === 'with' ? $any : "not:{$any}"], strlen($m[0]), true];
        }
        // `creatures that are green and/or white`, `creature or planeswalker that's black or red`, `permanents that aren't legendary`
        if (preg_match('/^ that(?:(?:\'s| is|\'re| are)(?<not> not)?|(?<isnt> isn\'t| aren\'t)) (?<what>(?:an? )?[\w-]+(?:(?:,? (?:and\/)?or |, )(?:an? )?[\w-]+)*)(?![\w\'-]| (?!and |has |have |gets? |gains?? |to |you |an opponent |your |until |unless |if |can|does|is |are |attacks?|blocks?|under |from |in |on |with |without ))/', $text, $m)) {
            $terms = array_map(fn (string $word) => self::word((string) preg_replace('/^an? /', '', $word))['term'] ?? null, preg_split('/,? (?:and\/)?or |, /', $m['what']));
            if (! in_array(null, $terms, true) && preg_grep('/&|^not:/', $terms) === []) {
                return [[(($m['not'] ?? '').($m['isnt'] ?? '') === '' ? '' : 'not:').implode('|', $terms)], strlen($m[0]), false];
            }
        }
        if (preg_match('/^ that(?:\'s| is|\'re| are) one or more colors(?![\w\'-])/', $text, $m)) {
            return [['not:colorless'], strlen($m[0]), false];
        }
        if (preg_match('/^ that(?:\'s| is|\'re| are) both (white|blue|black|red|green) and (white|blue|black|red|green)(?![\w\'-])/', $text, $m)) {
            return [[self::ADJECTIVES[$m[1]], self::ADJECTIVES[$m[2]]], strlen($m[0]), false];
        }
        if (preg_match('/^ (?:with|that each have) toughness greater than (?:its|their) power(?![\w\'-])/', $text, $m)) {
            return [['bulky'], strlen($m[0]), false];
        }
        if (preg_match('/^ with power equal to its toughness(?![\w\'-])/', $text, $m)) {
            return [['square'], strlen($m[0]), false];
        }
        // Soulbond (702.95): `paired with a creature with soulbond`
        if (preg_match('/^(?: that\'s| that is)? paired with a creature( with soulbond)?(?![\w\'-])/', $text, $m)) {
            return [[isset($m[1]) ? 'paired:soulbond' : 'paired'], strlen($m[0]), false];
        }
        // `Aura attached to a creature you control`, `permanents attached to creatures`
        if (preg_match('/^ attached to (?:a )?(creature|permanent)s?( you control)?(?![\w\'-])/', $text, $m)) {
            return [["stuck:{$m[1]}".(isset($m[2]) ? '+you' : '')], strlen($m[0]), false];
        }
        // `Curses attached to you`, `a Curse attached to enchanted player`
        if (preg_match('/^ attached to (you|enchanted player)(?![\w\'-])/', $text, $m)) {
            return [['stuck:'.($m[1] === 'you' ? 'you' : 'worn')], strlen($m[0]), false];
        }
        // `creatures with no abilities`, `creatures with abilities`
        if (preg_match('/^ with (no )?abilities(?![\w\'-])/', $text, $m)) {
            return [[isset($m[1]) ? 'vanilla' : 'not:vanilla'], strlen($m[0]), false];
        }
        if (preg_match('/^ whose power and toughness (are|aren\'t) equal(?![\w\'-])/', $text, $m)) {
            return [[$m[1] === 'are' ? 'square' : 'not:square'], strlen($m[0]), true];
        }
        // `target creature you control other than enchanted creature`
        if (preg_match('/^ other than (?:enchanted|equipped) (?:creature|permanent)( or CARDNAME)?(?![\w\'-])/', $text, $m)) {
            return [['not:host', ...isset($m[1]) ? ['other'] : []], strlen($m[0]), false];
        }
        // `target creature you control other than that creature`, said of what an event is about.
        if ($counts && preg_match('/^ other than (?:that (?:creature|permanent|planeswalker|artifact|land)|THATONE)( or CARDNAME)?(?![\w\'-])/', $text, $m)) {
            return [['not:'.Selector::counted('id_is', 'event id'), ...isset($m[1]) ? ['other'] : []], strlen($m[0]), false];
        }
        // Only what is face down has no name (rule 708.2a).
        if (preg_match('/^ that do(?:es)?n\'t have a name(?![\w\'-])/', $text, $m)) {
            return [['facedown'], strlen($m[0]), false];
        }
        // `a spell with {H} in its mana cost`: any Phyrexian mana symbol.
        if (preg_match('/^ with \{H\} in (?:its|their) mana costs?(?![\w\'-])/', $text, $m)) {
            return [['phyrexian'], strlen($m[0]), false];
        }
        // `a noncreature spell with one or more blue mana symbols in its mana cost`
        if (preg_match('/^ with one or more (white|blue|black|red|green) mana symbols in (?:its|their) mana costs?(?![\w\'-])/', $text, $m)) {
            return [['pips:'.substr(self::ADJECTIVES[$m[1]], 6)], strlen($m[0]), false];
        }
        // `target land that is snow or could produce {C}`, `each land your opponents control that could produce {C}`
        if (preg_match('/^ that (is snow or )?could produce \{([WUBRGC])\}(?![\w\'-])/', $text, $m)) {
            return [[($m[1] === '' ? '' : 'snow|')."yields:{$m[2]}"], strlen($m[0]), false];
        }
        // Wild Pair.
        if (preg_match('/^ with the same total power and toughness(?![\w\'-])/', $text, $m)) {
            return [[Selector::counted('size_ge', 'event power + event toughness'), Selector::counted('size_le', 'event power + event toughness')], strlen($m[0]), false];
        }
        // `each nonland permanent whose controller was dealt combat damage by CARDNAME this turn`
        if (preg_match('/^ whose controller was dealt combat damage by CARDNAME this turn(?![\w\'-])/', $text, $m)) {
            return [['struck:self'], strlen($m[0]), false];
        }
        // `target nonland permanent controlled by a player who was dealt combat damage by three or more Pirates this turn`
        if (preg_match('/^ controlled by a player who was dealt combat damage by (\w+) or more ([A-Z][a-z]+) this turn(?![\w\'-])/', $text, $m) && is_int($n = TextParser::amount($m[1]))) {
            return [["struck:{$n}+".self::singular($m[2])], strlen($m[0]), false];
        }
        // `target land with an activated ability that isn't a mana ability`, `creature that has an activated ability with {T} in its cost`
        if (preg_match('/^ with activated abilities(?![\w\'-])/', $text, $m)) {
            return [['acts:any'], strlen($m[0]), false];
        }
        if (preg_match('/^ with an activated ability( that isn\'t a mana ability| with \{T\} in its cost)?(?![\w\'-]| (?:that|with) )/', $text, $m)) {
            return [['acts:'.['' => 'any', ' t' => 'nomana', ' w' => 'tap'][substr($m[1] ?? '', 0, 2)]], strlen($m[0]), false];
        }
        // `if that creature was cast for its warp cost`
        if (preg_match('/^ that was cast for its (dash|evoke|warp|blitz|prowl|surge|spectacle|emerge|mutate|escape|madness) cost(?![\w\'-])/', $text, $m)) {
            return [["cast:{$m[1]}"], strlen($m[0]), false];
        }
        // `creature with mana value less than or equal to the number of cards in its controller's graveyard`
        if (preg_match('/^ with mana value less than or equal to the number of cards in its controller\'s graveyard(?![\w\'-])/', $text, $m)) {
            return [['within:grave'], strlen($m[0]), true];
        }
        // `a creature with power greater than its base power`
        if (preg_match('/^ (?:each )?with power greater than (?:its|their) base power(?![\w\'-])/', $text, $m)) {
            return [['grown'], strlen($m[0]), true];
        }
        if (preg_match('/^ with base (power|toughness|power and toughness) (\d+)(?:\/(\d+))?(?![\w\'-])/', $text, $m) && isset($m[3]) === str_contains($m[1], ' ')) {
            $both = [...($m[1] === 'toughness' ? [] : ["bpow_ge_{$m[2]}", "bpow_le_{$m[2]}"]), ...($m[1] === 'power' ? [] : ['btou_ge_'.($m[3] ?? $m[2]), 'btou_le_'.($m[3] ?? $m[2])])];

            return [$both, strlen($m[0]), true];
        }
        // `with mana value 2 or 3`, `with power 4, 5, or 6`
        if (preg_match('/^ with (power|toughness|mana value) (\d+)(?:, (\d+))?,? or (\d+)(?![\w\'-])/', $text, $m) && (int) $m[4] === (int) $m[2] + ($m[3] === '' ? 1 : 2) && ($m[3] === '' || (int) $m[3] === (int) $m[2] + 1)) {
            $stat = ['power' => 'pow', 'toughness' => 'tou', 'mana value' => 'mv'][$m[1]];

            return [["{$stat}_ge_{$m[2]}", "{$stat}_le_{$m[4]}"], strlen($m[0]), $stat !== 'mv'];
        }
        // `creature card with mutate`, `cards with cycling`: said on the card.
        if (preg_match('/^ with (?:an? )?('.self::SAID.')(?: or ('.self::SAID.'))?(?: abilit(?:y|ies))?(?![\w\'-])/', $text, $m)) {
            // Only creature cards have disturb.
            return [["says:{$m[1]}".(isset($m[2]) ? "|says:{$m[2]}" : '')], strlen($m[0]), $m[1] === 'disturb'];
        }
        if (preg_match('/^ that are instant cards, sorcery cards, and\/or have an Adventure(?![\w\'-])/', $text, $m)) {
            return [['instant|sorcery|adventure'], strlen($m[0]), false];
        }
        // `a card that has an Adventure`, `a creature that has a -1/-1 counter on it`
        if (preg_match('/^ that ha(?:s|ve) an Adventure(?![\w\'-])/', $text, $m)) {
            return [['adventure'], strlen($m[0]), false];
        }
        if (preg_match('/^ that ha(?:s|ve)(?= )/', $text, $m) && ($with = self::limit(' with'.substr($text, strlen($m[0])), $counts)) !== null) {
            return [$with[0], $with[1] + strlen($m[0]) - strlen(' with'), $with[2]];
        }
        // `a creature card that's exactly that many colors plus one`, of what was sacrificed.
        if (preg_match('/^ with exactly one more color than the sacrificed creature(?![\w\'-])/', $text, $m)) {
            return [[Selector::counted('hues_is', '1 + sacrificed colors')], strlen($m[0]), false];
        }
        // `a spell that's exactly two colors`, `spells with exactly three colors`
        if (preg_match('/^ (?:(?:that(?:\'s| is| are|\'re)|with)|(that isn\'t|that aren\'t)) exactly (one|two|three|four|five) colors?(?![\w\'-])/', $text, $m)) {
            return [[(($m[1] ?? '') === '' ? '' : 'not:').'hues:'.TextParser::amount($m[2])], strlen($m[0]), false];
        }
        if (preg_match('/^ with (?:an )?(odd|even) mana values?(?![\w\'-])/', $text, $m)) {
            return [[$m[1] === 'even' ? 'even' : 'not:even'], strlen($m[0]), false];
        }
        // `one of those creatures`, of a trigger about one or more of them: which they are is told as it triggers; see Game::crowded().
        if (preg_match('/^ of that crowd(?![\w-])/', $text, $m)) {
            return [['one_is_#crowd'], strlen($m[0]), false];
        }
        // `Tap up to three target creatures. Put a stun counter on one of them.`: of what the step before was done to.
        if (preg_match('/^ of those just now(?![\w-])/', $text, $m)) {
            return [['one_is_#those'], strlen($m[0]), false];
        }
        // Hand of Vecna: what it is attached to, or any with that name.
        if (preg_match('/^ with it attached or named ([A-Z]\w+)(?![\w-])/', $text, $m)) {
            return [["host|named:{$m[1]}"], strlen($m[0]), false];
        }
        // `Put a stun counter on either of them. Then put a stun counter on either of them.`: both can be chosen each time.
        if (preg_match('/^ of that pair just now(?![\w-])/', $text, $m)) {
            return [['one_is_#either'], strlen($m[0]), false];
        }
        // The one that was chosen as CARDNAME entered; see EnteringText::pickedInWords().
        if (preg_match('/^ (not )?picked with CARDNAME(?![\w-])/', $text, $m)) {
            return [[(($m[1] ?? '') === '' ? '' : 'not:').Selector::counted('one_is', 'self picked')], strlen($m[0]), false];
        }
        // `creatures not chosen this way`; see ChosenText.
        if (preg_match('/^ (not )?(chosen|tapped) this way(?![\w-])/', $text, $m)) {
            return [[(($m[1] ?? '') === '' ? '' : 'not:')."now:{$m[2]}"], strlen($m[0]), false];
        }
        // `artifact card with mana cost {0} or {1}`: exactly that, not its mana value.
        if (preg_match('/^ with mana cost \{(\w)\}(?: or \{(\w)\})?(?![\w{])/', $text, $m)) {
            return [[implode('|', array_map(fn (string $one) => "costs:{$one}", array_slice($m, 1)))], strlen($m[0]), false];
        }
        if (preg_match('/^ with(out)? \{X\} in (?:its|their) mana costs?(?![\w\'-])/', $text, $m)) {
            return [[(($m[1] ?? '') === '' ? '' : 'not:').'x_cost'], strlen($m[0]), false];
        }
        if (preg_match('/^ with power (\d+) and toughness (\d+)(?![\w\'-])/', $text, $m)) {
            return [["pow_ge_{$m[1]}", "pow_le_{$m[1]}", "tou_ge_{$m[2]}", "tou_le_{$m[2]}"], strlen($m[0]), true];
        }
        if (preg_match('/^ with (power or toughness|total power and toughness|power|toughness|mana value) (\d+)(?: or (less|greater))?(?![\w\'-])/', $text, $m)) {
            $names = ['power' => ['pow'], 'toughness' => ['tou'], 'power or toughness' => ['pow', 'tou'], 'total power and toughness' => ['size'], 'mana value' => ['mv']][$m[1]];
            if (! isset($m[3])) {
                return count($names) > 1 ? null : [["{$names[0]}_ge_{$m[2]}", "{$names[0]}_le_{$m[2]}"], strlen($m[0]), $m[1] !== 'mana value'];
            }

            return [[implode('|', array_map(fn (string $name) => $name.'_'.($m[3] === 'less' ? 'le' : 'ge')."_{$m[2]}", $names))], strlen($m[0]), $m[1] !== 'mana value'];
        }
        // `creatures you control that are enchanted by Auras you control`
        if (preg_match('/^ (?:that(?: is| are|\'s) )?enchanted by (?:an Aura|Auras) you control(?![\w\'-])/', $text, $m)) {
            return [['wears:Aura+yours'], strlen($m[0]), true];
        }
        // `creature you control with a legendary Equipment attached to it`, `creature with another Aura attached to it`
        if (preg_match('/^ with an?(other)? (legendary )?([A-Z]\w+)(?: named ([A-Z][\w\' ]+?))? attached to (?:it|them)(?![\w\'-])/', $text, $m)) {
            return [['wears:'.($m[1] === '' ? '' : 'other+').($m[2] === '' ? '' : 'Legendary+').$m[3].(($m[4] ?? '') === '' ? '' : "+{$m[4]}")], strlen($m[0]), true];
        }
        if (preg_match('/^ with (?:an?|one or more) (?:([+-]\d\/[+-]\d|[a-z]+) )?counters? on (?:it|them)(?![\w\'-])/', $text, $m)
            || preg_match('/^ with (?:([+-]\d\/[+-]\d|[a-z]+) )?counters on (?:it|them)(?![\w\'-])/', $text, $m)) {
            return [[($m[1] ?? '') === 'no' ? 'not:counter:any' : 'counter:'.(($m[1] ?? '') === '' ? 'any' : $m[1])], strlen($m[0]), false];
        }

        if (preg_match('/^ (?:with no|without an?) ([+-]\d\/[+-]\d|[a-z]+) counters? on (?:it|them)(?![\w\'-])/', $text, $m)) {
            return [["not:counter:{$m[1]}"], strlen($m[0]), false];
        }
        if (preg_match('/^ with (\w+) or more (?:([+-]\d\/[+-]\d|[a-z]+) )?counters on (?:it|them)(?![\w\'-])/', $text, $m) && is_int($n = TextParser::amount($m[1]))) {
            return [['counter:'.(($m[2] ?? '') === '' ? 'any' : $m[2])."*{$n}"], strlen($m[0]), false];
        }
        if (preg_match('/^ with (?<how>fewer than|exactly) (?<n>\w+) (?:(?<kind>[+-]\d\/[+-]\d|[a-z]+) )?counters? on (?:it|them)(?![\w\'-])/', $text, $m) && is_int($n = TextParser::amount($m['n'])) && $n > 0) {
            $kind = ($m['kind'] ?? '') === '' ? 'any' : $m['kind'];

            return [$m['how'] === 'exactly' ? ["counter:{$kind}*{$n}", "not:counter:{$kind}*".($n + 1)] : ["not:counter:{$kind}*{$n}"], strlen($m[0]), false];
        }

        return null;
    }

    /**
     * ` with mana value X or less`, ` with power less than or equal to …`, ` with lesser mana value`.
     *
     * @return array{0: string[], 1: int, 2: bool}|null As for {@see limit()}.
     */
    private static function countedLimit(string $text): ?array
    {
        $stats = ['power' => 'pow', 'toughness' => 'tou', 'mana value' => 'mv'];
        if (preg_match('/^ with (equal or )?(lesser|greater) (power|toughness|mana value)(?![\w\'-])(?! than)/', $text, $m)) {
            $count = 'lesser '.($m[3] === 'mana value' ? 'mv' : $m[3]);

            return [[match (true) {
                $m[1] !== '' => Selector::counted($stats[$m[3]].($m[2] === 'lesser' ? '_le' : '_ge'), $count),
                $m[2] === 'lesser' => Selector::counted($stats[$m[3]].'_lt', $count),
                default => Selector::counted($stats[$m[3]].'_ge', "1 + {$count}"),
            }], strlen($m[0]), $m[3] !== 'mana value'];
        }
        // `a spell with mana value, power, or toughness equal to the chosen number`
        if (preg_match('/^ with mana value, power, or toughness equal to the chosen number(?![\w\'-])/', $text, $m)) {
            return [[implode('|', array_map(fn (string $stat) => Selector::counted("{$stat}_is", 'chosen_number'), array_values($stats)))], strlen($m[0]), false];
        }
        if (preg_match('/^ with (power|toughness|mana value) X(?: (plus) (\d+))?(?: or (less|greater))?(?![\w\'-])/', $text, $m)) {
            $how = ['' => 'is', 'less' => 'le', 'greater' => 'ge'][$m[4] ?? ''];

            return [[Selector::counted("{$stats[$m[1]]}_{$how}", ($m[2] ?? '') === '' ? 'x' : "{$m[3]} + x")], strlen($m[0]), $m[1] !== 'mana value'];
        }
        if (! preg_match('/^ with (power|toughness|mana value) (equal to|less than or equal to|greater than or equal to|less than|greater than) ([^.]+)/', $text, $m)) {
            return null;
        }
        // The longest text that is an amount.
        for ($words = rtrim($m[3]); $words !== ''; $words = (string) preg_replace('/,?(?: |^)[^ ]*$/', '', $words)) {
            $count = $words === 'X' ? 'x' : TextParser::quantity(preg_match('/^that (?:damage|number|much|many)$/', $words) ? 'THAT MANY' : $words);
            // `its power`: nothing here says whose.
            if ($count === null || preg_match('/\bits: /', $count) || $m[2] === 'greater than' && str_contains($count, ' - ')) {
                continue;
            }
            $how = ['equal to' => 'is', 'less than or equal to' => 'le', 'greater than or equal to' => 'ge', 'less than' => 'lt', 'greater than' => 'ge'][$m[2]];
            $count = (string) preg_replace('/\bits:(?!player\b)\w+/', 'event', $count);

            return preg_match('/\bits:/', $count) ? null
                : [[Selector::counted($stats[$m[1]]."_{$how}", ($m[2] === 'greater than' ? '1 + ' : '').$count)], strlen($m[0]) - strlen($m[3]) + strlen($words), $m[1] !== 'mana value'];
        }

        return null;
    }

    /**
     * Writes `A, B or (C and D), all with E` as terms joined by `&` with `|` inside.
     *
     * @param array[]  $before
     * @param string[] $last
     * @param string[] $limits
     * @param bool     $cards  Whether it is about cards or spells, which need not be permanents.
     *
     * @return string|null Null when a selector cannot say it.
     */
    private static function write(array $before, array $last, array $limits, bool $cards): ?string
    {
        $shared = [];
        $lists = [];
        foreach ([...$before, $last] as $terms) {
            if (($terms[0] ?? null) === '&') {
                $shared = array_slice($terms, 1);
            } else {
                $lists[] = $terms;
            }
        }
        $clauses = [[]];
        foreach ($lists as $terms) {
            $clauses = array_merge(...array_map(fn (array $clause) => array_map(fn (string $term) => [...$clause, $term], $terms), $clauses));
        }
        $parts = [];
        foreach ($clauses as $clause) {
            // `non-Elf` is two terms, and what is no Elf can still be a changeling.
            $mixed = preg_grep('/^not:.*\\|/', $clause) !== [];
            $clause = array_values(array_unique(explode('|', implode('|', array_unique($clause)))));
            if (in_array('permanent', $clause, true)) {
                $parts[] = 'permanent';

                continue;
            }
            if (count($lists) > 1) {
                // A negated term may stand in an `or`, but not first: `not:` there covers all of it.
                usort($clause, fn (string $a, string $b) => str_starts_with($a, 'not:') <=> str_starts_with($b, 'not:'));
                if (str_starts_with($clause[0], 'not:') && count($clause) > 1 || count(array_filter($clause, fn (string $term) => str_starts_with($term, 'not:'))) > 0 && $mixed) {
                    return null;
                }
            }
            $parts[] = implode('|', $clause);
        }
        $parts = array_values(array_unique([...$parts, ...$shared, ...$limits]));
        if (count($parts) > 1 && ! $cards) {
            $parts = array_values(array_diff($parts, ['permanent']));
        }

        return implode('&', $parts);
    }
}
