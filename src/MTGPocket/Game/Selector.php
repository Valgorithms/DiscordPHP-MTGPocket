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
 * One small language for "which objects?": targets, `each …`, `all …`,
 * `for each …`, library and hand filters, and what a trigger watches.
 *
 * A selector joins terms: `&` is and, `|` is or and binds tighter, `not:`
 * negates what follows it up to the next `&`.
 *
 *     creature&opp&tapped            a tapped creature an opponent controls
 *     artifact|enchantment&mv_le_3   an artifact or enchantment with mana value 3 or less
 *     creature&not:sub:Human         a non-Human creature
 *
 * Terms about the card: a type (`creature`, `land`, `instant`, …), `basic`,
 * `basic_land`, `snow`, `legendary`, `token`, `colorless`, `multicolored`,
 * `monocolored`, `historic`, `color:W`, `sub:Elf`, `changeling`, `x_cost`, `any`, and
 * `mv_le_3`, `pow_ge_4`, `tou_lt_2`, `mv_is_1`, or a count such as `mv_le_#board,you,[land]`. Terms about the object: `you`, `opp`,
 * `owned`, `other`, `id:12`, `tapped`, `attacking`, `attacks:you` (or `attacks:opp`), `blocking`, `unblocked`, `goaded`, `suspected`, `facedown`, `commander`, `locked` (a Room with a locked door), `enchanted`, `equipped`,
 * `modified`, `countered`, `counter:charge` (or `counter:any`, `counter:charge*3`), `flier`, `kw:trample`, `graveyard`, `did:hurt` (this turn), and `card:` in
 * front of a card term for the printed card. {@see ObjectSelection} says what
 * each means for a permanent, a card and an event. An unknown term selects
 * nothing.
 *
 * New wording needs no new code here: the parser can write any selector where
 * it writes a target kind. {@see KINDS} and {@see PATTERNS} only spell out the
 * older single-word kinds, which saved games and card definitions still hold.
 *
 * @since 0.8.0
 */
final class Selector
{
    /** Kinds of target, by the names {@see TextParser::TARGETS} gives them. */
    /** In a target kind: an opponent of its controller chooses that target; see {@see OnStack::theirsToChoose()}. */
    public const string THEIRS_TO_CHOOSE = 'theirs_to_choose';

    public const array KINDS = [
        'any' => 'creature|planeswalker|battle',
        'any_other' => 'other&creature|planeswalker|battle',
        'player_or_planeswalker' => 'planeswalker',
        'player_or_battle' => 'battle',
        'permanent_or_player' => 'permanent',
        'opponent_or_battle' => 'battle',
        'opponent_or_theirs' => 'creature|planeswalker&opp',
        'creature_other' => 'creature&other',
        'creature_opponent' => 'creature&opp',
        'creature_opponents' => 'creature&opp',
        'creature_you_control' => 'creature&you',
        'creature_you_control_other' => 'creature&you&other',
        // Mutate (rule 702.140): a non-Human creature with the same owner.
        'mutate_host' => 'creature&owned&not:sub:Human',
        'creature_nonblack' => 'creature&not:color:B',
        'creature_nonartifact' => 'creature&not:artifact',
        'creature_nonartifact_nonblack' => 'creature&not:artifact&not:color:B',
        'creature_flying' => 'creature&kw:flying',
        'creature_with_flying' => 'creature&kw:flying',
        'creature_no_flying' => 'creature&not:kw:flying',
        'creature_without_flying' => 'creature&not:kw:flying',
        'creature_unenchanted' => 'creature&not:enchanted',
        'tapped_creature' => 'creature&tapped',
        'untapped_creature' => 'creature&not:tapped',
        'legendary_creature' => 'creature&legendary',
        'modified_creature' => 'creature&modified',
        'attacking' => 'creature&attacking',
        'attacking_flying' => 'creature&attacking&kw:flying',
        'attacking_no_flying' => 'creature&attacking&not:kw:flying',
        'blocking' => 'creature&blocking',
        'attacking_or_blocking' => 'creature&attacking|blocking',
        'creature_or_vehicle' => 'creature|sub:Vehicle',
        'creature_or_planeswalker' => 'creature|planeswalker',
        'creature_or_planeswalker_opponent' => 'creature|planeswalker&opp',
        'artifact_opponent' => 'artifact&opp',
        'artifact_creature' => 'artifact&creature',
        'artifact_or_creature' => 'artifact|creature',
        'artifact_or_creature_opponent' => 'artifact|creature&opp',
        'artifact_or_land' => 'artifact|land',
        'artifact_or_enchantment' => 'artifact|enchantment',
        'artifact_or_enchantment_opponent' => 'artifact|enchantment&opp',
        'artifact_enchantment_flier' => 'artifact|enchantment|flier',
        'artifact_creature_enchantment_opponent' => 'artifact|creature|enchantment&opp',
        'enchantment_opponent' => 'enchantment&opp',
        'nonaura_enchantment' => 'enchantment&not:sub:Aura',
        'land_opponent' => 'land&opp',
        'land_you_control' => 'land&you',
        'nonbasic_land' => 'land&not:basic',
        'snow_land' => 'land&snow',
        'permanent' => 'any',
        'permanent_other' => 'other',
        'permanent_opponent' => 'opp',
        'permanent_you_control' => 'you',
        'permanent_you_control_other' => 'you&other',
        'noncreature_permanent' => 'not:creature',
        'nonland_permanent' => 'not:land',
        'nonland_permanent_other' => 'not:land&other',
        'nonland_permanent_opponent' => 'not:land&opp',
        'nonland_permanent_you_control' => 'not:land&you',
        'nonland_permanent_you_control_other' => 'not:land&you&other',
        // Cards in a graveyard.
        'card_yours' => 'graveyard&owned',
        'card_graveyard' => 'graveyard',
        // `target card from defending player's graveyard`: with one opponent, theirs.
        'card_graveyard_opponent' => 'graveyard&not:owned',
        'card_graveyard_nonbasic' => 'graveyard&not:card:basic_land',
        'creature_card_graveyard' => 'graveyard&card:creature',
        'creature_card_graveyard_opponent' => 'graveyard&card:creature&not:owned',
        'creature_card_yours' => 'graveyard&card:creature&owned',
        'legendary_creature_card_yours' => 'graveyard&card:creature&card:legendary&owned',
        'instant_sorcery_card_yours' => 'graveyard&card:instant|card:sorcery&owned',
        'artifact_card_yours' => 'graveyard&card:artifact&owned',
        'enchantment_card_yours' => 'graveyard&card:enchantment&owned',
        'land_card_yours' => 'graveyard&card:land&owned',
        'permanent_card_yours' => 'graveyard&card:permanent&owned',
    ];

    /** Kinds that carry a number, a subtype or an object id. */
    private const array PATTERNS = [
        '/^sub_(\w+)$/' => 'sub:$1',
        '/^subtype_creature_([A-Z][a-z]+)$/' => 'creature&sub:$1|changeling',
        '/^subtype_you_control_([A-Z][a-z]+)$/' => 'creature&you&sub:$1|changeling',
        '/^subtype_card_yours_([A-Z][a-z]+)$/' => 'graveyard&owned&card:sub:$1|card:changeling',
        // Soulshift N: a Spirit card with mana value N or less.
        '/^spirit_card_yours_(\d+)$/' => 'graveyard&owned&card:sub:Spirit&card:mv_le_$1',
        // Mentor: an attacker with power less than N.
        '/^attacking_power_lt_(-?\d+)$/' => 'creature&attacking&pow_lt_$1',
        '/^creature_nonsub_(\w+)$/' => 'creature&not:sub:$1&not:changeling',
        '/^creature_power_(ge|le)_(\d+)$/' => 'creature&pow_$1_$2',
        '/^creature_color_([WUBRG])$/' => 'creature&color:$1',
        '/^creature_noncolor_([WUBRG])$/' => 'creature&not:color:$1',
        '/^creature_mv_le_(\d+)$/' => 'creature&mv_le_$1',
        '/^creature_opp_power_le_(\d+)$/' => 'creature&opp&pow_le_$1',
        '/^creature_opp_mv_le_(\d+)$/' => 'creature&opp&mv_le_$1',
        '/^creature_or_planeswalker_mv_le_(\d+)$/' => 'creature|planeswalker&mv_le_$1',
        '/^nonland_mv_le_(\d+)$/' => 'not:land&mv_le_$1',
        '/^nonland_opp_mv_le_(\d+)$/' => 'not:land&opp&mv_le_$1',
        // `another target …`: not the source.
        '/^creature_not_(\d+)$/' => 'creature&not:id:$1',
        '/^creature_yours_not_(\d+)$/' => 'creature&you&not:id:$1',
        '/^permanent_not_(\d+)$/' => 'not:id:$1',
        '/^permanent_yours_not_(\d+)$/' => 'you&not:id:$1',
        '/^nonland_permanent_not_(\d+)$/' => 'not:land&not:id:$1',
        '/^nonland_permanent_yours_not_(\d+)$/' => 'not:land&you&not:id:$1',
        '/^creature_card_yours_not_(\d+)$/' => 'graveyard&card:creature&owned&not:id:$1',
        '/^creature_card_yours_mv_le_(\d+)$/' => 'graveyard&card:creature&owned&card:mv_le_$1',
    ];

    /** Kinds of card a search or a discard names, where the word is not a term already. */
    private const array CARDS = [
        'nonland' => 'not:land',
        'noncreature' => 'not:creature',
        'noncreature_nonland' => 'not:creature&not:land',
        'instant_sorcery' => 'instant|sorcery',
        'creature_or_land' => 'creature|land',
        'nonland_permanent' => 'permanent&not:land',
        'card' => 'any',
        'instant or sorcery' => 'instant|sorcery',
        'creature or land' => 'creature|land',
        'white' => 'color:W',
        'blue' => 'color:U',
        'black' => 'color:B',
        'red' => 'color:R',
        'green' => 'color:G',
    ];

    /** What a trigger or a sacrifice names, as the card says it. */
    private const array EVENTS = [
        'permanent' => 'any',
        'nontoken permanent' => 'not:token',
        'nontoken creature' => 'creature&not:token',
        'nontoken artifact' => 'artifact&not:token',
        'creature token' => 'creature&token',
        'artifact creature' => 'artifact&creature',
        'noncreature' => 'not:creature',
        'noncreature permanent' => 'not:creature',
        'instant or sorcery' => 'instant|sorcery',
        'x spell' => 'x_cost',
        // `Whenever a player casts a spell of the chosen color, …`
        'of the chosen color' => 'hued_is_chosen',
        'of the chosen type' => 'kind_is_chosen',
        // `Whenever an equipped creature you control attacks, …`
        'equipped creature' => 'wears:Equipment',
        'enchanted creature' => 'wears:Aura',
    ];

    /** Words a trigger uses that are terms; any other is a subtype. */
    private const array EVENT_TERMS = ['token', 'creature', 'artifact', 'enchantment', 'land', 'historic', 'multicolored', 'legendary', 'colorless'];

    /** The permanents an `all …`, a `for each …` or an edict names. */
    private const array GROUPS = [
        'all creatures' => 'creature',
        'all other creatures' => 'creature&other',
        'all creatures with flying' => 'creature&kw:flying',
        'all creatures without flying' => 'creature&not:kw:flying',
        'all tapped creatures' => 'creature&tapped',
        'all attacking creatures' => 'creature&attacking',
        "all creatures you don't control" => 'creature&opp',
        'all creatures your opponents control' => 'creature&opp',
        'all nonland permanents' => 'not:land',
        'all artifacts' => 'artifact',
        'all enchantments' => 'enchantment',
        'all artifacts and enchantments' => 'artifact|enchantment',
        'all artifacts, creatures, and lands' => 'artifact|creature|land',
        'all artifacts, creatures, and enchantments' => 'artifact|creature|enchantment',
        'attacking creature' => 'creature&attacking',
        'creature or planeswalker' => 'creature|planeswalker',
        'artifact or creature' => 'artifact|creature',
        'nonland permanent' => 'not:land',
        'permanent' => 'any',
        'other creature' => 'creature&other',
        'countered creature' => 'creature&countered',
    ];

    /** How the characters of a count are written inside a selector. */
    private const array WITHIN = [' ' => ',', '&' => '^', '|' => '~', ':' => ';', '{' => '[', '}' => ']'];

    /** Kinds with an object id are new for each game, so the cache is emptied when it is full. */
    private const int CACHED = 2000;

    /** @var array<string, array|string> */
    private static array $cache = [];

    /**
     * The selector a kind of target stands for; a selector stands for itself.
     *
     * @param string $kind
     *
     * @return array|string See {@see parse()}.
     */
    public static function kind(string $kind): array|string
    {
        return self::cached("kind {$kind}", function () use ($kind): array|string {
            // `Enchant artifact or creature you control`: any of the kinds, with an optional controller.
            if (preg_match('/^any:([^@]+)(?:@(you|opp))?$/', $kind, $m)) {
                $any = ['or', array_map(self::kind(...), explode('|', $m[1]))];

                return isset($m[2]) ? ['and', [$any, $m[2]]] : $any;
            }

            return self::parse(self::KINDS[$kind] ?? self::expand(self::PATTERNS, $kind) ?? $kind);
        });
    }

    /**
     * The selector a filter for cards stands for, such as `nonland` or `creature|land&mv_le_3`.
     *
     * @param string $filter
     *
     * @return array|string
     */
    public static function cards(string $filter): array|string
    {
        return self::cached("card {$filter}", fn () => self::parse($filter, self::CARDS));
    }

    /**
     * The selector for what a trigger, a sacrifice or a cost names, such as
     * `nontoken creature`, `creature with power 4 or greater` or a subtype.
     *
     * @param string $kind
     *
     * @return array|string
     */
    public static function event(string $kind): array|string
    {
        return self::cached("event {$kind}", function () use ($kind): array|string {
            if (($described = self::described($kind)) !== null) {
                return $described;
            }
            // `an Aura, Equipment, or Vehicle spell`
            if (str_starts_with($kind, 'any:')) {
                return ['or', array_map(fn (string $subtype) => "sub:{$subtype}", explode('|', substr($kind, 4)))];
            }
            $selector = self::EVENTS[$kind] ?? self::expand([
                // `a spell with mana value 5 or greater`, `a creature spell with mana value 5 or greater`
                '/^mana value (\d+) or greater$/' => 'mv_ge_$1',
                '/^mana value (\d+) or less$/' => 'mv_le_$1',
                '/^(creature|artifact|enchantment) with mana value (\d+) or greater$/' => '$1&mv_ge_$2',
                '/^(creature|artifact|enchantment) with mana value (\d+) or less$/' => '$1&mv_le_$2',
                '/^noncreature with mana value (\d+) or greater$/' => 'not:creature&mv_ge_$1',
                '/^noncreature with mana value (\d+) or less$/' => 'not:creature&mv_le_$1',
                // `a creature spell with power 4 or greater`
                '/^creature with power (\d+) or greater$/' => 'creature&pow_ge_$1',
                '/^creature with toughness (\d+) or greater$/' => 'creature&tou_ge_$1',
                // `a creature you control with flying`
                '/^creature with ([a-z ]+)$/' => 'creature&kw:$1',
            ], $kind);

            return $selector !== null ? self::parse($selector) : (in_array($kind, self::EVENT_TERMS, true) ? $kind : "sub:{$kind}");
        });
    }

    /**
     * The selector for the permanents of an `all …` effect or a `for each …` count.
     *
     * @param string $group Such as `all creatures with power 3 or less`, `land` or `other sub:Elf`.
     *
     * @return array|string
     */
    public static function group(string $group): array|string
    {
        return self::cached("group {$group}", function () use ($group): array|string {
            if (preg_match('/^(other )?(\{.+\})$/', $group, $m)) {
                return $m[1] === '' ? self::described($m[2]) : ['and', ['other', self::described($m[2])]];
            }
            // `Destroy all creatures with power 3 or less.`, or with mana value.
            if (preg_match('/^(.+) with (power|mana value) (\d+) or (less|greater)$/', $group, $m)) {
                return ['and', [self::group($m[1]), ($m[2] === 'power' ? 'pow' : 'mv').($m[4] === 'less' ? '_le_' : '_ge_').$m[3]]];
            }

            return self::parse(self::GROUPS[$group] ?? self::expand([
                // `for each Mountain you control`, `for each other Elf you control`
                '/^sub:(\w+)$/' => 'sub:$1|changeling',
                '/^other sub:(\w+)$/' => 'other&sub:$1|changeling',
            ], $group) ?? $group);
        });
    }

    /**
     * The selector in `{artifact&tapped}`: a longer description, written so
     * where a creature type or another word could stand; see {@see DescribedText}.
     *
     * @param string|null $type
     *
     * @return array|string|null Null when it is a plain word.
     */
    public static function described(?string $type): array|string|null
    {
        return $type !== null && str_starts_with($type, '{') && str_ends_with($type, '}') ? self::cached($type, fn () => self::parse(substr($type, 1, -1))) : null;
    }

    /**
     * A selector about cards, as one about the cards that objects are: `card:creature|card:land`.
     *
     * @param string $selector
     *
     * @return string
     */
    public static function ofCard(string $selector): string
    {
        return (string) preg_replace('/(^|[&|]|not:)(?!not:|did:)(?=[a-z])/', '$1card:', $selector);
    }

    /**
     * Reads a selector into nested `and`, `or` and `not` lists of terms.
     *
     * @param string                $selector
     * @param array<string, string> $names    Words that stand for a selector of their own.
     *
     * @return array|string `['and', […]]`, `['or', […]]`, `['not', …]` or one term.
     */
    public static function parse(string $selector, array $names = []): array|string
    {
        if (str_contains($selector, '&')) {
            return ['and', array_map(fn (string $part) => self::parse($part, $names), explode('&', $selector))];
        }
        if (str_starts_with($selector, 'not:')) {
            return ['not', self::parse(substr($selector, 4), $names)];
        }
        if (str_contains($selector, '|')) {
            return ['or', array_map(fn (string $part) => self::parse($part, $names), explode('|', $selector))];
        }

        return isset($names[$selector]) ? self::parse($names[$selector]) : $selector;
    }

    /**
     * Whether something fits a selector.
     *
     * @param array|string           $selector See {@see parse()}.
     * @param callable(string): bool $term     Whether it fits one term.
     *
     * @return bool
     */
    public static function fits(array|string $selector, callable $term): bool
    {
        if (is_string($selector)) {
            return $term($selector);
        }
        [$operator, $parts] = $selector;
        if ($operator === 'not') {
            return ! self::fits($parts, $term);
        }
        foreach ($parts as $part) {
            if (self::fits($part, $term) === ($operator === 'or')) {
                return $operator === 'or';
            }
        }

        return $operator === 'and';
    }

    /**
     * Whether a selector asks for something with a term, wherever it stands.
     *
     * @param array|string $selector See {@see parse()}.
     * @param string       $term
     *
     * @return bool
     */
    public static function mentions(array|string $selector, string $term): bool
    {
        return is_string($selector) ? $selector === $term
            : array_filter($selector[0] === 'not' ? [$selector[1]] : $selector[1], fn (array|string $part) => self::mentions($part, $term)) !== [];
    }

    /**
     * Whether a card, on its own, fits one term.
     *
     * @param CardDefinition $card
     * @param string         $term
     *
     * @return bool
     */
    public static function cardTerm(CardDefinition $card, string $term): bool
    {
        [$name, $value] = explode(':', $term, 2) + [1 => ''];

        return match ($name) {
            'any' => true,
            'creature', 'artifact', 'enchantment', 'land', 'planeswalker', 'battle', 'instant', 'sorcery' => $card->is(ucfirst($name)),
            'permanent' => $card->isPermanentCard(),
            'basic', 'snow', 'legendary' => in_array(ucfirst($name), $card->supertypes, true),
            'basic_land' => $card->isLand() && in_array('Basic', $card->supertypes, true),
            'token' => $card->isToken(),
            'colorless' => $card->colors === [],
            'multicolored' => count($card->colors) > 1,
            'monocolored' => count($card->colors) === 1,
            // Not an Omen, which is made in the same way.
            'adventure' => ($card->card['layout'] ?? null) === 'adventure' && ! in_array('Omen', $card->faces['adventure']->subtypes ?? [], true),
            // Rule 712.1.
            'twofaced' => in_array($card->card['layout'] ?? null, ['transform', 'modal_dfc', 'meld', 'reversible_card'], true),
            'acts' => self::hasActivated($card, $value),
            // Rule 700.2: `Choose one —`, not the halves of a split card.
            'modal' => $card->modes !== [] && ! $card->split,
            'hues' => count($card->colors) === (int) $value,
            // Without reminder text; a basic land has the ability of its type.
            'vanilla' => trim((string) preg_replace('/\([^)]*\)/', '', $card->text)) === '' && ! $card->isLand(),
            'bulky' => $card->isCreature() && (int) $card->toughness > (int) $card->power,
            'square' => $card->isCreature() && (int) $card->toughness === (int) $card->power,
            // `Cycling {2}`, `Flashback—…`, `Swampcycling {2}`: at the start of a line or in a list of keywords.
            'says' => $value === 'flashback' && $card->flashback !== null || preg_match('/(?:^|, )(?:[a-z]+(?=cycling\b))?'.$value.'\b/mi', $card->text) === 1,
            // As printed: only for a card that is not on the battlefield.
            'kw' => in_array($value, $card->keywords, true) || $value === 'toxic' && preg_grep('/^toxic \d+$/', $card->keywords) !== [],
            // Rule 700.6.
            'historic' => $card->is('Artifact') || $card->isLegendary() || in_array('Saga', $card->subtypes, true),
            'x_cost' => $card->cost->xCount > 0,
            'pips' => preg_match('/\{[^{}]*'.$value.'[^{}]*\}/', (string) $card->cost) === 1,
            'phyrexian' => str_contains((string) $card->cost, '/P}'),
            'costs' => (string) $card->cost === "{{$value}}",
            'even' => $card->cost->manaValue() % 2 === 0,
            'color' => in_array($value, $card->colors, true),
            'named' => $card->name === $value,
            // What only a search asks for; see SearchText.
            'basic_type' => $card->isLand() && array_intersect($card->subtypes, ['Plains', 'Island', 'Swamp', 'Mountain', 'Forest']) !== [],
            'vanilla' => trim($card->text) === '',
            'makes_mana' => $card->manaAbility !== null,
            'enchants_creature' => $card->isAura() && preg_match('/^Enchant creature$/m', $card->text) === 1,
            'cast_again' => $card->flashback !== null || isset($card->altCosts['disturb']),
            'sub' => in_array($value, $card->subtypes, true),
            'changeling' => in_array('changeling', $card->keywords, true),
            // A creature card's printed power or toughness.
            default => match (self::number($term)[0] ?? null) {
                'mv' => self::compare($term, $card->cost->manaValue()),
                'hues' => self::compare($term, count($card->colors)),
                null => self::isCalled($card, $term) || self::isChosen($card, $term)
                    || preg_match('/^alike_(\w+?)_is_([\d+]+)$/', $term, $m) && self::share($m[2], self::likeness($card, $m[1])),
                'pow' => $card->isCreature() && is_numeric($card->power) && self::compare($term, (int) $card->power),
                'tou' => $card->isCreature() && is_numeric($card->toughness) && self::compare($term, (int) $card->toughness),
                // `total power and toughness 5 or less`
                'bpow' => $card->isCreature() && self::compare($term, (int) $card->power),
                'btou' => $card->isCreature() && self::compare($term, (int) $card->toughness),
                'size' => $card->isCreature() && self::compare($term, (int) $card->power + (int) $card->toughness),
                default => false,
            },
        };
    }

    /**
     * Whether a card has an activated ability: `any`, one that is no mana ability (`nomana`), or one with {T} in its cost (`tap`).
     * Those that work elsewhere count as well: cycling is one (rule 702.29a).
     */
    private static function hasActivated(CardDefinition $card, string $which): bool
    {
        return match ($which) {
            'tap' => $card->manaAbility !== null || array_filter($card->activated, fn (array $ability) => $ability['cost']['tap'] ?? false) !== [],
            default => $which === 'any' && $card->manaAbility !== null || $card->activated !== [] || preg_match('/^(?:[A-Z][a-z]*)?[Cc]ycling\b/m', $card->text) === 1,
        };
    }

    /**
     * What a number term compares: `['pow', 'le', 3]` for `pow_le_3`.
     *
     * @param string $term
     *
     * @return array{string, string, int}|null
     */
    public static function number(string $term): ?array
    {
        return preg_match('/^(mv|pow|tou|bpow|btou|size|hues|id|seat|owner)_(lt|le|ge|is)_(-?\d+)$/', $term, $m) ? [$m[1], $m[2], (int) $m[3]] : null;
    }

    /**
     * Whether a value fits a number term.
     *
     * @param string $term  Such as `pow_le_3`.
     * @param int    $value
     *
     * @return bool
     */
    public static function compare(string $term, int $value): bool
    {
        [, $how, $limit] = self::number($term);

        return match ($how) {
            'lt' => $value < $limit,
            'le' => $value <= $limit,
            'ge' => $value >= $limit,
            'is' => $value === $limit,
        };
    }

    /**
     * Whether a card has one of the names a term `called_is_…` asks for, each by its number.
     *
     * @param CardDefinition $card
     * @param string         $term Such as `called_is_123+456`; 0 is no name.
     *
     * @return bool
     */
    public static function isCalled(CardDefinition $card, string $term): bool
    {
        return str_starts_with($term, 'called_is_') && array_intersect(explode('+', substr($term, 10)), array_map(self::nameNumber(...), self::namesOf($card->name))) !== [];
    }

    /**
     * Whether an object is one of those a term `one_is_…` names, each by its id.
     *
     * @param int    $id
     * @param string $term Such as `one_is_12+15`; 0 is none.
     *
     * @return bool
     */
    public static function isOneOf(int $id, string $term): bool
    {
        return str_starts_with($term, 'one_is_') && in_array((string) $id, explode('+', substr($term, 7)), true);
    }

    /**
     * Whether a card is what a term about a choice asks for, once that is made:
     * `kind_is_Elf`, `kind_is_Artifact`, `hued_is_W`, `parity_is_Odd`.
     */
    private static function isChosen(CardDefinition $card, string $term): bool
    {
        [$what, $chosen] = explode('_is_', $term, 2) + [1 => ''];

        return match ($what) {
            'hued' => in_array($chosen, $card->colors, true),
            'kind' => $chosen === 'Nonland' ? ! $card->is('Land') : $card->is($chosen) || in_array($chosen, $card->subtypes, true) || Game::isCreatureType($chosen) && in_array('changeling', $card->keywords, true),
            'parity' => $card->cost->manaValue() % 2 === (['Even' => 0, 'Odd' => 1][$chosen] ?? 2),
            default => false,
        };
    }

    /**
     * The names a card has: a split card those of both halves too (rule 709.4b).
     *
     * @param string $name
     *
     * @return string[]
     */
    public static function namesOf(string $name): array
    {
        return array_values(array_unique([$name, ...explode(' // ', $name)]));
    }

    /**
     * What stands for a name where a selector asks for a number, as a name can hold anything a selector is written with.
     *
     * @param string $name
     *
     * @return int
     */
    public static function nameNumber(string $name): int
    {
        return $name === '' ? 0 : crc32(mb_strtolower($name));
    }

    /**
     * The colors, or card, creature or land types of a card, each as a number: what {@see AlikeText} asks about.
     *
     * @param CardDefinition $card
     * @param string         $what `hues`, `types`, `kins` or `lands`.
     *
     * @return string Joined by `+`; 0 for none, and 1 for every creature type there is (rule 702.73).
     */
    public static function likeness(CardDefinition $card, string $what): string
    {
        $has = match ($what) {
            'hues' => $card->colors,
            'types' => array_filter(['Artifact', 'Battle', 'Creature', 'Enchantment', 'Instant', 'Land', 'Planeswalker', 'Sorcery', 'Kindred'], fn (string $type) => $card->is($type) || $type === 'Kindred' && $card->is('Tribal')),
            'kins' => array_filter($card->subtypes, Game::isCreatureType(...)),
            'lands' => $card->isLand() ? array_filter($card->subtypes, fn (string $type) => ! Game::isCreatureType($type)) : [],
        };

        return $what === 'kins' && in_array('changeling', $card->keywords, true) ? '1' : (implode('+', array_map(self::nameNumber(...), $has)) ?: '0');
    }

    /** Whether two answers of {@see likeness()} have something in common. */
    public static function share(string $one, string $other): bool
    {
        [$one, $other] = [array_diff(explode('+', $one), ['0']), array_diff(explode('+', $other), ['0'])];

        return array_intersect($one, $other) !== [] || $one !== [] && $other !== [] && in_array('1', [...$one, ...$other], true);
    }

    /**
     * Whether something has the counters a term `counter:…` asks for: `charge`, `any`, or `charge*3` for three or more.
     *
     * @param array<string, int> $counters
     * @param string             $value
     */
    public static function hasCounters(array $counters, string $value): bool
    {
        [$kind, $n] = explode('*', $value) + [1 => 1];

        return ($kind === 'any' ? array_sum($counters) : $counters[$kind] ?? 0) >= (int) $n;
    }

    /**
     * A number term whose number has yet to be counted: `mv_le_#board,you,[land]`.
     *
     * @param string $how   Such as `mv_le`.
     * @param string $count See {@see AmountText}, and `x` for the X of a cost.
     *
     * @return string
     */
    public static function counted(string $how, string $count): string
    {
        return "{$how}_#".strtr($count, self::WITHIN);
    }

    /**
     * A text with every count in its selectors replaced by what it comes to.
     *
     * @param string                    $text
     * @param callable(string): ?string $count Gets a count and returns its number, another count, or null to leave it.
     *
     * @return string
     */
    public static function count(string $text, callable $count): string
    {
        return ! str_contains($text, '_#') ? $text : (string) preg_replace_callback('/(?<=_)#([\w,;^~\[\]*+\/-]+)/', function (array $m) use ($count): string {
            $is = $count(strtr($m[1], array_flip(self::WITHIN)));

            return match (true) {
                $is === null => $m[0],
                (bool) preg_match('/^-?\d+(?:\+\d+)*$/', $is) => $is,
                default => '#'.strtr($is, self::WITHIN),
            };
        }, $text);
    }

    /** @param array<string, string> $patterns */
    private static function expand(array $patterns, string $kind): ?string
    {
        foreach ($patterns as $pattern => $selector) {
            if (preg_match($pattern, $kind)) {
                return preg_replace($pattern, $selector, $kind);
            }
        }

        return null;
    }

    private static function cached(string $key, callable $read): array|string
    {
        if (count(self::$cache) >= self::CACHED) {
            self::$cache = [];
        }

        return self::$cache[$key] ??= $read();
    }
}
