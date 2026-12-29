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

use MTGPocket\Game\IR\CardIr;
use MTGPocket\Game\IR\CardIrStore;
use MTGPocket\Game\Mana\ManaCost;

/**
 * What the rules need to know about a card, read from its pool data: its
 * cost, types, power and toughness, keywords, mana abilities and the
 * spell effects the engine understands.
 *
 * Rules text is read with {@see TextParser}; any part of it the engine
 * does not understand yet is listed in {@see $unsupported} so players can
 * be told, instead of it silently doing nothing.
 *
 * @since 0.3.0
 */
final class CardDefinition
{
    /** One exact symbolic Recover cost; not a general dynamic-cost language. */
    public const string RECOVER_HALF_LIFE = 'half your life, rounded up';

    /**
     * Keyword abilities the engine applies.
     *
     * @var string[]
     */
    public const array KEYWORDS = [
        'flying', 'reach', 'first strike', 'double strike', 'deathtouch', 'lifelink', 'trample', 'trample over planeswalkers', 'heals on damage', 'life paid by exile',
        'vigilance', 'haste', 'defender', 'menace', 'indestructible', 'hexproof', 'shroud', 'flash', 'prowess',
        'fear', 'intimidate', 'shadow', 'horsemanship', 'skulk', 'infect', 'wither', 'devoid', 'changeling',
        'look at face-down any time', 'look at exiled with', 'surveils two more', 'dies for its host', 'counters for its life', 'plainswalk', 'islandwalk', 'swampwalk', 'mountainwalk', 'forestwalk', 'exalted', 'persist', 'undying', 'phasing', 'can\'t phase out', 'permanents can\'t phase in', 'convoke', 'affinity for artifacts', 'rebound', 'cipher',
        'evolve', 'improvise', 'no maximum hand size', 'players have no maximum hand size', 'additional land', 'leyline', 'unleash', 'split second', 'split second if kicked', 'umbra armor', 'totem armor', 'delve', 'any number', 'you have hexproof', 'opponents cast nothing on your turn', 'spells have flash', 'creature spells have flash', 'lands tap for any color', 'sunburst', 'compleated', 'look at top any time', 'top revealed', 'hand revealed', 'opponents hands revealed', 'look at their top any time', 'opponents top revealed', 'all hands revealed', 'lands from top', 'play from top', 'creatures from top', 'ascend', 'storied', 'jump-start', 'retrace', 'bargain', 'flanking', 'storm', 'battle cry', 'daybound', 'nightbound', 'exile instead of graveyard', 'shuffle instead of graveyard', 'exiled if it dies', 'replicate', 'increment', 'enters prepared', 'fuse', "can't attack or block alone", "can't attack alone", "can't block alone", 'soulbond', 'decayed',
    ];

    /**
     * Restrictions kept with a permanent's keywords, from its own text
     * (`This creature can't block.`) or an Aura's (`Enchanted creature can't
     * attack or block.`).
     *
     * @var string[]
     */
    public const array RESTRICTIONS = ["can't attack", "can't block", "doesn't untap", "abilities can't be activated", "can't be blocked", 'attacks each combat if able', "can't be countered"];

    public readonly string $key;
    public readonly string $name;
    public readonly ManaCost $cost;
    public readonly string $typeLine;

    /** @var string[] */
    public readonly array $supertypes;

    /** @var string[] */
    public readonly array $types;

    /** @var string[] */
    public readonly array $subtypes;

    /** @var string[] */
    public readonly array $colors;

    public readonly ?int $power;
    public readonly ?int $toughness;
    public readonly ?int $loyalty;

    /** How many defense counters a battle enters with. */
    public readonly ?int $defense;
    public readonly string $text;

    /** @var string[] Lowercase, from {@see KEYWORDS}. */
    public readonly array $keywords;

    /** @var array{count: int, colors: string[], pain?: string[]}|null Its `{T}: Add …` abilities as one source; making a `pain` color costs 1 life. */
    public readonly ?array $manaAbility;

    public readonly bool $entersTapped;

    /** How many +1/+1 counters it enters with, `X` for the X it was cast with, or `per:` and a Game::perCount() count. */
    public readonly int|string $entersWithCounters;

    /** @var array[] What an instant or sorcery does, in order; see {@see TextParser}. Effects marked `kicked` are done only when it was kicked. */
    public readonly array $effects;

    /** @var array<int, array{text: string, effects: array[]}> A modal spell's modes. */
    public readonly array $modes;

    /** @var array{min: int, max: int, repeat?: bool, more?: array{if: string, may: bool, min: int, max: int}}|null How many modes are chosen, and how many `more` when something is true. */
    public readonly ?array $choose;

    /** @var array{mana?: string, life?: int}|null What an opponent pays to target it (rule 702.21). */
    public readonly ?array $ward;

    /** @var array[] Each true Ward keyword instance, shared by observation and opt-in execution. */
    public readonly array $wardInstances;

    /** Legacy payer clauses are held separately from true Ward in the opt-in mode. */
    public readonly array $wardLegacyClauses;

    /** Genuine targeting taxes remain casting costs in both modes. */
    public readonly array $targetingTaxes;

    /** A kicker cost (rule 702.33). */
    public readonly ?string $kicker;

    /** An entwine cost (rule 702.42): every mode for this much more. */
    public readonly ?string $entwine;

    /** How many +1/+1 counters it enters with when kicked. */
    public readonly int $kickerCounters;

    /** A flashback cost (rule 702.34). */
    public readonly ?string $flashback;

    /** A cycling cost (rule 702.29). */
    public readonly ?string $cycling;

    /** What typecycling finds instead of drawing (rule 702.29e), as a {@see Selector}: `basic&land`, `sub:Wizard|changeling`. */
    public readonly ?string $cyclingFinds;

    /** An unearth cost (rule 702.84). */
    public readonly ?string $unearth;

    /** @var array<int, array{min: int, keywords: string[]}> A Spacecraft's station thresholds; it is a creature at the highest (rule 702.184). */
    public readonly array $stationBands;

    /** @var array{power: int, toughness: int, keywords: string[]}|null What it gets and has while its controller is at max speed. */
    public readonly ?array $maxSpeed;

    /** @var array{of: string, power: bool, toughness: bool, more?: int, toughnessOf?: string}|null Power and/or toughness equal to how many lands (creatures …) its controller controls; see TextParser::countsFor(). */
    public readonly ?array $countsAs;

    /** @var array<string, string> Other ways to cast it: `dash`, `evoke`, `warp` or `plot` => cost. */
    public readonly array $altCosts;

    /** @var array<int, array{kind: string, amount: int}> Spells its controller casts cost less (`Instant and sorcery spells you cast cost {1} less to cast.`). */
    public readonly array $costReductions;

    /** @var array<int, array> What makes abilities cost less or more; see {@see CostText::abilitiesCost()}. */
    public readonly array $abilityCosts;

    /** @var array<string, array[]> What it asks for besides mana, by the way it is cast or used (`additional`, `flashback`, `cycling` …); see {@see CostText}. */
    public readonly array $costItems;

    /** @var array<string, int> Other counters it enters with (`This artifact enters with three oil counters on it.`). */
    public readonly array $entersWithOther;

    /** @var string[] Keywords it has during its controller's turn (`During your turn, this creature has first strike.`). */
    public readonly array $yourTurnKeywords;

    /** @var array{of: string, graveyard: bool, tapped: bool, except: array, if?: string}|null What it may enter as a copy of; see {@see CopyText}. */
    public readonly ?array $entersAs;

    /** @var array[] The effects of what is done as it enters, before it is there; see {@see Entering}. */
    public readonly array $asEnters;

    /** `type` or `color`: what is chosen as it enters (`As this enters, choose a creature type.`). */
    public readonly ?string $chooses;

    /** @var array{cost: string, enchant: string, power: int, toughness: int, keywords: string[]}|null Its bestow cost and what it gives as an Aura (rule 702.103). */
    public readonly ?array $bestow;

    /** @var array<int, array{power: int, toughness: int, keywords: string[], other: bool}> What it gives the creatures its controller controls (`other`: but itself). */
    public readonly array $anthem;

    /** An additional casting cost, such as `sacrifice_creature`, `sacrifice_land` or `discard`. */
    public readonly ?string $additionalCost;

    /** How many -1/-1 counters it enters with. */
    public readonly int $entersWithMinusCounters;

    /** @var array{life?: int, lands_min?: int, lands_max?: int, any?: string[]}|null What keeps a land from entering tapped: paying life, or controlling something. */
    public readonly ?array $entersTappedUnless;

    /** @var array{kind: string, cost: string}|null Morph, megamorph or disguise, and the cost to turn it face up (rule 702.37). */
    public readonly ?array $morph;

    /** @var array<int, array{min: int, max: int|null, power: int|null, toughness: int|null, keywords: string[]}> A level up creature's bands (rule 711). */
    public readonly array $levels;

    /** @var array{enchant: string, power: int, toughness: int, keywords: string[]}|null An Aura's restriction and what it gives. */
    public readonly ?array $aura;

    /** @var array{power: int, toughness: int, keywords: string[]}|null What Equipment gives the creature it is attached to. */
    public readonly ?array $equipment;

    /** @var array<int, array{text: string, event: string, effects: array[]}> Triggered abilities; see {@see TextParser}. */
    public readonly array $triggered;

    /** @var array<int, array{text: string, cost: array, effects: array[], sorcery: bool, once: bool}> Activated abilities other than mana abilities, loyalty and Equip included. */
    public readonly array $activated;

    /** @var string[] Rules text the engine does not apply yet, the back face's included. */
    public readonly array $unsupported;

    /** The back face of a transforming or modal double-faced card (rule 712). */
    public readonly ?CardDefinition $back;

    /**
     * What else it can be played as: the `back` of a modal double-faced card
     * (rule 712.11), or the `left` and `right` door of a Room, which can't be
     * played whole (rule 709.5); see {@see Faces}.
     *
     * @var array<string, CardDefinition>
     */
    public readonly array $faces;

    /** A split card (rule 709): its halves are its modes, each with its own cost; see Game::castCost(). */
    public readonly bool $split;

    /** What it melds into with its other half (rule 712.4). */
    public readonly ?CardDefinition $melded;

    /** A preparation card's prepare spell: a copy can be cast while the creature is prepared. */
    public readonly ?CardDefinition $prepare;

    /** The most definitions {@see of()} keeps. */
    private const int KEPT = 2000;

    /** @var array<string, self> The definitions used last, the latest at the end. */
    private static array $kept = [];

    /** Optional build-time compiled IR store for zero-regex runtime lookups. */
    private static ?CardIrStore $irStore = null;

    /**
     * Attaches or detaches a compiled {@see CardIrStore} for runtime IR lookups.
     */
    public static function setIrStore(?CardIrStore $store): void
    {
        self::$irStore = $store;
    }

    /**
     * Returns the currently configured {@see CardIrStore}, if any.
     */
    public static function irStore(): ?CardIrStore
    {
        return self::$irStore;
    }

    /**
     * Looks up (or compiles and caches) the compiled {@see CardIr} for `$card`
     * when an IR store is configured; returns `null` when no store is attached.
     *
     * @param array<string, mixed> $card
     */
    public static function irFor(array $card): ?CardIr
    {
        return self::$irStore?->getOrCompile($card);
    }

    /**
     * The definition of a card, read once however many copies are played and
     * however often a match is loaded: nothing in it ever changes.
     *
     * @param array $card As the constructor takes it.
     *
     * @return self
     */
    public static function of(array $card): self
    {
        $key = md5(serialize($card));
        $definition = self::$kept[$key] ?? new self($card);
        unset(self::$kept[$key]);
        self::$kept[$key] = $definition;
        if (count(self::$kept) > self::KEPT) {
            unset(self::$kept[array_key_first(self::$kept)]);
        }

        return $definition;
    }

    /** Whether it gives abilities to others or, while something is so, to itself. */
    private ?bool $gives = null;

    private ?bool $forbids = null;

    private ?bool $endows = null;

    /** Asked for once; see {@see letsCastAtOnce()}. */
    private ?bool $atOnce = null;

    /** What it is anywhere but on the battlefield, `false` when that is the same; see {@see elsewhere()}. */
    private self|false|null $elsewhere = null;

    /** Whether it is a Room card, with two doors. */
    public function isRoom(): bool
    {
        return isset($this->faces['left']);
    }

    /**
     * What a Room is on the battlefield: only its unlocked halves have a name,
     * a mana cost and abilities (rule 709.5c). The others can be unlocked.
     *
     * @param string[] $unlocked `left`, `right`.
     *
     * @return self
     */
    public function withDoors(array $unlocked): self
    {
        return self::of(self::roomCard($this->card, $unlocked, true));
    }

    /**
     * The two halves of a Room card, each as a card.
     *
     * @return array<string, array>
     */
    private static function doorsOf(array $card): array
    {
        $right = $card['split'];
        unset($card['split']);

        return [
            'left' => ['uuid' => ($card['uuid'] ?? '').'-left', 'name' => explode(' // ', (string) $card['name'])[0]] + $card,
            'right' => ['uuid' => ($card['uuid'] ?? '').'-right'] + $right + array_intersect_key($card, ['type' => 1, 'types' => 1, 'supertypes' => 1, 'subtypes' => 1]),
        ];
    }

    /**
     * A Room card with some of its halves: which door is `this door` is said
     * in each, and a locked one can be unlocked for its mana cost.
     *
     * @param array    $card
     * @param string[] $unlocked
     * @param bool     $locks
     *
     * @return array
     */
    private static function roomCard(array $card, array $unlocked, bool $locks = false): array
    {
        $doors = self::doorsOf($card);
        $lines = $colors = $names = [];
        $cost = '';
        foreach ($doors as $side => $door) {
            if (in_array($side, $unlocked, true)) {
                $lines[] = str_replace('this door', "the {$side} door", preg_replace('/\s*\([^)]*\)/', '', (string) ($door['text'] ?? '')));
                $names[] = $door['name'];
                $cost .= $door['manaCost'] ?? '';
                $colors = [...$colors, ...$door['colors'] ?? []];
            } elseif ($locks) {
                $lines[] = "{$door['manaCost']}: Unlock the {$side} door. Activate only as a sorcery.";
            }
        }
        unset($card['split'], $card['manaValue']);

        return [
            'uuid' => ($card['uuid'] ?? '').'-doors-'.implode('-', $unlocked), 'name' => $names === [] ? 'Locked Room' : implode(' // ', $names),
            'manaCost' => $cost, 'text' => implode("\n", array_filter($lines)), 'colors' => array_values(array_unique($colors)),
        ] + $card;
    }

    /**
     * This card with more abilities than its own.
     *
     * @param string[] $abilities Their texts.
     *
     * @return self
     */
    public function with(array $abilities): self
    {
        $land = self::basicLandMana($this->subtypes);
        // A basic land's mana ability is not in its text.
        $own = $land !== null && $this->manaAbility === $land ? array_map(fn (string $color) => "{T}: Add {{$color}}.", $land['colors']) : [];

        return self::of(['text' => implode("\n", array_filter([$this->text, ...$own, ...$abilities], fn (string $text) => $text !== ''))] + $this->card);
    }

    /** What a subtype belongs to when it is no creature type. */
    private const array SUBTYPES_OF = [
        'Land' => ['Forest', 'Island', 'Swamp', 'Mountain', 'Plains', 'Gate', 'Desert', 'Cave', 'Town', 'Sphere', 'Locus', 'Lair', 'Urza', "Urza's", 'Mine', 'Tower', 'Power-Plant', 'Planet'],
        'Artifact' => ['Equipment', 'Vehicle', 'Treasure', 'Food', 'Clue', 'Blood', 'Map', 'Spacecraft', 'Incubator', 'Powerstone', 'Gold', 'Junk', 'Lander', 'Fortification', 'Contraption', 'Attraction', 'Stone', 'Mutagen'],
        'Enchantment' => ['Aura', 'Saga', 'Class', 'Room', 'Shrine', 'Curse', 'Role', 'Background', 'Case', 'Cartouche', 'Rune'],
    ];

    /** The card type a subtype belongs to. */
    private static function typeOf(string $subtype): string
    {
        foreach (self::SUBTYPES_OF as $type => $subtypes) {
            if (in_array($subtype, $subtypes, true)) {
                return $type;
            }
        }

        return 'Creature';
    }

    /**
     * What this card is while it is changed (rules 613 and 205.1).
     *
     * @param array[] $changes The oldest first: `types`, `subtypes` and `colors` it becomes, whether it `adds` them to
     *                         its others or `keeps` its other types, its `power` and `toughness`, a `name`, being
     *                         `legendary` or `snow` (or not), and whether it `loses` its abilities. See {@see BecomeText}.
     *
     * @return self
     */
    public function changed(array $changes): self
    {
        $is = ['name' => $this->name, 'supertypes' => $this->supertypes, 'types' => $this->types, 'subtypes' => $this->subtypes, 'colors' => $this->colors, 'text' => $this->text];
        $size = [];
        foreach ($changes as $change) {
            $adds = $change['adds'] ?? false;
            $new = $change['subtypes'] ?? [];
            if (isset($change['types'])) {
                $only = ! $adds && ! ($change['keeps'] ?? false);
                $is['types'] = $only ? $change['types'] : array_values(array_unique([...$change['types'], ...$is['types']]));
                // It has no subtypes of a type it is no longer.
                $is['subtypes'] = $only ? array_values(array_filter($is['subtypes'], fn (string $subtype) => in_array(self::typeOf($subtype), $is['types'], true))) : $is['subtypes'];
            }
            if ($new !== []) {
                $of = array_map(self::typeOf(...), $new);
                $is['subtypes'] = array_values(array_unique([...$adds ? $is['subtypes'] : array_filter($is['subtypes'], fn (string $subtype) => ! in_array(self::typeOf($subtype), $of, true)), ...$new]));
                if (($land = self::basicLandMana($new)) !== null) {
                    // A land that becomes one of the basic types has its mana ability and no other; one that is it too has both (rule 305.7).
                    $is['text'] = $adds ? implode("\n", array_filter([$is['text'], ...$is['text'] === '' ? [] : array_map(fn (string $color) => "{T}: Add {{$color}}.", $land['colors'])])) : '';
                }
            }
            if (isset($change['colors'])) {
                $is['colors'] = array_values(array_unique([...($change['addsColors'] ?? false) ? $is['colors'] : [], ...$change['colors']]));
            }
            $is['name'] = $change['name'] ?? $is['name'];
            if (isset($change['legendary'])) {
                $is['supertypes'] = array_values(array_unique([...$change['legendary'] ? ['Legendary'] : [], ...array_diff($is['supertypes'], ['Legendary'])]));
            }
            if (isset($change['snow'])) {
                $is['supertypes'] = array_values(array_unique([...array_diff($is['supertypes'], ['Snow']), ...$change['snow'] ? ['Snow'] : []]));
            }
            if (isset($change['sheds'])) {
                // `Equipped permanent isn't a planeswalker and is a creature in addition to its other types.`
                $is['types'] = array_values(array_diff($is['types'], [$change['sheds']]));
                $is['subtypes'] = array_values(array_filter($is['subtypes'], fn (string $subtype) => $subtype !== $change['sheds'] && self::typeOf($subtype) !== $change['sheds']));
            }
            if (isset($change['landTypes'])) {
                $is['subtypes'] = array_values(array_filter($is['subtypes'], fn (string $subtype) => self::typeOf($subtype) !== 'Land'));
            }
            if (isset($change['creatureTypes'])) {
                // All of them is what changeling says (rule 702.73a).
                $is['subtypes'] = $change['creatureTypes'] ? $is['subtypes'] : array_values(array_filter($is['subtypes'], fn (string $subtype) => self::typeOf($subtype) !== 'Creature'));
                $is['text'] = trim(($change['creatureTypes'] ? "Changeling\n" : '').preg_replace('/^Changeling(?: \([^)]*\))?\n?/m', '', $is['text']));
            }
            if (isset($change['words'])) {
                [$is['text'], $is['subtypes']] = $this->withWords($change['words'], $is['text'], $is['subtypes']);
            }
            if ($change['loses'] ?? false) {
                // Blood Sun: `… except mana abilities`, which are activated and add mana.
                $is['text'] = $change['loses'] === 'but mana' ? implode("\n", preg_grep('/^[^:"•]+: (?!.*\btarget\b).*\bAdd /', explode("\n", $is['text'])) ?: []) : '';
            }
            $is['name'] = $change['name'] ?? $is['name'];
            $size = array_map(strval(...), array_intersect_key($change, ['power' => 1, 'toughness' => 1])) + $size;
        }
        if (count($size) === 2) {
            // What says how big it is no longer does.
            $is['text'] = implode("\n", preg_grep('/\b(?:power|toughness)\b.* (?:is|are each) equal to /', explode("\n", $is['text']), PREG_GREP_INVERT) ?: []);
        }
        $is['type'] = trim(implode(' ', [...$is['supertypes'], ...$is['types']]).($is['subtypes'] === [] ? '' : ' — '.implode(' ', $is['subtypes'])));

        return self::of($is + $size + $this->card);
    }

    /**
     * The text and subtypes with one word replaced wherever it stands (rule
     * 612.2): not in a name or a mana symbol, but in `islandwalk` and `nonred`.
     *
     * @param array{0: string, 1: string} $words
     * @param string                      $text
     * @param string[]                    $subtypes
     *
     * @return array{0: string, 1: string[]}
     */
    private function withWords(array $words, string $text, array $subtypes): array
    {
        [$from, $to] = $words;
        // `Plains` is one and many.
        $many = fn (string $word) => $word === 'Plains' ? $word : "{$word}s";
        $said = [$from => $to, $many($from) => $many($to), lcfirst($from) => lcfirst($to)];
        $words = implode('|', array_map(preg_quote(...), array_keys($said)));
        $parts = preg_split('/('.preg_quote($this->name, '/').'|\{[^}]+\})/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($parts as $index => $part) {
            $parts[$index] = $index % 2 === 1 ? $part : preg_replace_callback("/(?<![A-Za-z])((?:non-?|Non-?)?)({$words})(?=walk\b|\b)/", fn (array $m) => $m[1].$said[$m[2]], $part);
        }
        $text = implode('', $parts);
        if (in_array($from, $subtypes, true)) {
            // Its mana ability is that of the type it has now (rule 305.6).
            $subtypes = array_values(array_unique(array_map(fn (string $subtype) => $subtype === $from ? $to : $subtype, $subtypes)));
            $text = trim((string) preg_replace('/^\(?\{T\}: Add \{[WUBRG]\}(?: or \{[WUBRG]\})?\.\)?\n?/m', '', $text));
        }

        return [$text, $subtypes];
    }

    /** Whether something on the battlefield may have an ability, or be something else, because of it. */
    public function givesAbilities(): bool
    {
        return $this->gives ??= preg_match('/"(?:'.TextParser::GIVEN.'|'.TextParser::BECOMES.'|'.TextParser::EXILED_ABILITIES.'|'.TextParser::LENT_ABILITIES.'|'.TextParser::SHARES.'|(?:protection|hexproof) from (?:spell )?\{[^"]*_is_chosen)/', (string) json_encode([$this->keywords, $this->yourTurnKeywords, $this->aura, $this->equipment, $this->bestow, $this->anthem, $this->levels, $this->stationBands, $this->maxSpeed])) === 1;
    }

    /** Whether it gives something to spells or cards that are no permanents; see {@see EndowText}. */
    public function endows(): bool
    {
        return $this->endows ??= str_contains((string) json_encode([$this->keywords, $this->yourTurnKeywords, $this->anthem]), '"'.TextParser::ENDOWS);
    }

    /** Whether it says what can't be cast, played or activated; see {@see CastText}. */
    public function forbids(): bool
    {
        return $this->forbids ??= preg_match("/can't|not from anywhere else|cast (?:this spell|spells) only/i", $this->text) === 1 && str_contains((string) json_encode([$this->keywords, $this->yourTurnKeywords, $this->anthem]), '"'.TextParser::FORBIDS);
    }

    /**
     * @param array $card Pool card data (see {@see \MTGPocket\Cards\CardPool}) or a basic land's.
     */
    public function __construct(public readonly array $card)
    {
        $doors = is_array($card['split'] ?? null) && str_contains((string) ($card['type'] ?? ''), 'Room') ? self::doorsOf($card) : [];
        if ($doors !== []) {
            // Anywhere but on the battlefield and the stack, it is both halves at once (rule 709.4).
            $card = self::roomCard($card, ['left', 'right']);
        }
        $this->key = (string) ($card['uuid'] ?? '');
        $this->name = (string) ($card['name'] ?? 'Unknown card');
        $this->typeLine = (string) ($card['type'] ?? '');

        [$supertypes, $types, $subtypes] = self::splitTypeLine($this->typeLine);
        $this->supertypes = isset($card['supertypes']) ? array_values((array) $card['supertypes']) : $supertypes;
        $this->types = isset($card['types']) ? array_values((array) $card['types']) : $types;
        $this->subtypes = isset($card['subtypes']) ? array_values((array) $card['subtypes']) : $subtypes;
        $this->colors = array_values((array) ($card['colors'] ?? []));

        // Playtest and Un- cards print symbols that are not mana, such as {D} for a land drop: pay their mana value as generic.
        $costUnsupported = [];
        try {
            $cost = array_key_exists('manaCost', $card)
                ? ManaCost::parse($card['manaCost'])
                : ManaCost::generic((int) ($card['manaValue'] ?? 0));
        } catch (\InvalidArgumentException) {
            $cost = ManaCost::generic((int) ($card['manaValue'] ?? 0));
            $costUnsupported[] = "Mana cost {$card['manaCost']} (paid as generic mana)";
        }

        $this->power = self::stat($card['power'] ?? null);
        $this->toughness = self::stat($card['toughness'] ?? null);
        $this->loyalty = self::stat($card['loyalty'] ?? null);
        $this->defense = self::stat($card['defense'] ?? null);
        $this->text = (string) ($card['text'] ?? '');

        $parsed = TextParser::withAim($this, TextParser::withTokenNames($this, TextParser::parse($this)));
        $this->keywords = $parsed['keywords'];
        $this->manaAbility = $parsed['mana'] ?? self::basicLandMana($this->subtypes);
        $this->entersTapped = $parsed['entersTapped'];
        $this->entersWithCounters = $parsed['counters'];
        // A split card: each half is a mode with its own cost, one of them or (with fuse) both; its mana value is both halves'.
        $right = is_array($card['split'] ?? null) ? new CardDefinition(['uuid' => $this->key.'-right'] + $card['split']) : null;
        $halves = $right !== null && ! $this->isPermanentCard() && ! $right->isPermanentCard() && $parsed['modes'] === [] && $right->modes === []
            && $parsed['effects'] !== [] && $right->effects !== [];
        $this->split = $halves;
        $this->cost = $halves ? ManaCost::parse($cost.$right->cost) : $cost;
        if ($halves) {
            $left = (string) $cost;
            $parsed['modes'] = [
                ['text' => explode(' // ', $this->name)[0].': '.self::halfText($this->text), 'effects' => $parsed['effects'], 'cost' => $left],
                ['text' => "{$right->name}: ".self::halfText($right->text), 'effects' => $right->effects, 'cost' => (string) $right->cost],
            ];
            $parsed['choose'] = ['min' => 1, 'max' => in_array('fuse', $parsed['keywords'], true) ? 2 : 1];
            $parsed['effects'] = [];
        } elseif ($right !== null && $right->unsupported === [] && $parsed['unsupported'] === []) {
            // Both halves read, but not as two modes (a modal half): the card as a whole isn't.
            $parsed['unsupported'][] = "Split card: {$right->name}";
        }
        if (in_array('fuse', $parsed['keywords'], true) && $right === null) {
            $parsed['unsupported'][] = 'Fuse';
        }
        $parsed['unsupported'] = [...$parsed['unsupported'], ...array_diff($right?->unsupported ?? [], ['Fuse'])];
        $this->effects = $parsed['effects'];
        $this->modes = $parsed['modes'];
        $this->choose = $parsed['choose'];
        $this->ward = $parsed['ward'];
        $this->wardInstances = $parsed['wardInstances'];
        $this->wardLegacyClauses = $parsed['wardLegacyClauses'];
        $this->targetingTaxes = $parsed['targetingTaxes'];
        $this->kicker = $parsed['kicker'];
        $this->entwine = $parsed['entwine'];
        $this->kickerCounters = $parsed['kickerCounters'];
        $this->flashback = $parsed['flashback'];
        $this->cycling = $parsed['cycling'];
        $this->cyclingFinds = $parsed['cyclingFinds'];
        $this->unearth = $parsed['unearth'];
        $this->bestow = $parsed['bestow'];
        $this->chooses = $parsed['chooses'];
        $this->entersAs = $parsed['entersAs'];
        $this->asEnters = $parsed['asEnters'];
        $this->stationBands = $parsed['stationBands'];
        $this->maxSpeed = $parsed['maxSpeed'];
        $this->countsAs = $parsed['countsAs'];
        $this->yourTurnKeywords = $parsed['yourTurnKeywords'];
        $this->entersWithOther = $parsed['otherCounters'];
        $this->costReductions = $parsed['costReductions'];
        $this->abilityCosts = $parsed['abilityCosts'];
        $this->costItems = $parsed['costItems'];
        $this->altCosts = $parsed['altCosts'];
        $this->entersWithMinusCounters = $parsed['minusCounters'];
        $this->entersTappedUnless = $parsed['tappedUnless'];
        $this->anthem = $parsed['anthem'];
        $this->additionalCost = $parsed['additionalCost'];
        $this->morph = $parsed['morph'];
        $this->levels = $parsed['levels'];
        $this->aura = $parsed['aura'];
        $this->equipment = $parsed['equipment'];
        $this->triggered = $parsed['triggered'];
        // Transforming changes characteristics, not whether this object is a token.
        $this->back = is_array($card['back'] ?? null) ? new CardDefinition(['uuid' => $this->key, 'token' => $this->isToken()]
            // A flipped permanent has the color and mana cost it had (rule 710.1c).
            + (($card['layout'] ?? null) === 'flip' ? array_intersect_key($card, ['manaCost' => true, 'colors' => true, 'manaValue' => true]) : []) + $card['back']) : null;
        $this->faces = array_map(self::of(...), $doors) + ((($card['layout'] ?? null) === 'modal_dfc' || $this->isBattle()) && $this->back !== null ? ['back' => $this->back] : [])
            + array_filter(['adventure' => $this->besides($card, 'adventure'), 'aftermath' => $this->besides($card, 'aftermath')]);
        $this->melded = is_array($card['melded'] ?? null) ? new CardDefinition(['uuid' => $this->key] + $card['melded']) : null;
        $this->prepare = is_array($card['prepare'] ?? null) ? new CardDefinition(['uuid' => $this->key.'-prepare'] + $card['prepare']) : null;
        $prepareUnsupported = [];
        $entersPrepared = in_array('enters prepared', $parsed['keywords'], true);
        $becomesPrepared = array_filter([...$parsed['triggered'], ...$parsed['activated']], fn (array $ability) => array_filter($ability['effects'], fn (array $effect) => $effect['type'] === 'prepare' && ($effect['self'] ?? false)) !== []) !== [];
        if ($entersPrepared || $becomesPrepared) {
            // While prepared, its controller may cast a copy of the prepare spell, which unprepares it; see Preparing.
            if ($this->prepare === null) {
                $prepareUnsupported[] = $entersPrepared ? 'CARDNAME enters prepared.' : 'CARDNAME becomes prepared.';
            }
        }
        $this->activated = $parsed['activated'];
        $this->unsupported = array_map(TextParser::withoutMark(...), [...$costUnsupported, ...$parsed['unsupported'], ...$prepareUnsupported, ...($this->back?->unsupported ?? []), ...($this->melded?->unsupported ?? []), ...($this->prepare?->unsupported ?? []),
            ...($this->faces['adventure'] ?? null)?->unsupported ?? [], ...($this->faces['aftermath'] ?? null)?->unsupported ?? []]);
    }

    /**
     * The Adventure or Omen of a card, or the half of one with aftermath, which has flashback for its own cost.
     *
     * @param array  $card
     * @param string $what
     *
     * @return CardDefinition|null
     */
    private function besides(array $card, string $what): ?CardDefinition
    {
        if (! is_array($half = $card[$what] ?? null)) {
            return null;
        }
        if ($what === 'aftermath') {
            $half['text'] = preg_replace('/^Aftermath\b.*$/m', "Flashback {$half['manaCost']}", (string) ($half['text'] ?? ''), 1);
        }

        return new CardDefinition(['uuid' => "{$this->key}-{$what}"] + $half);
    }

    /**
     * Supertypes, card types and subtypes from a type line such as
     * `Legendary Creature — Elf Druid`.
     *
     * @param string $line
     *
     * @return array{0: string[], 1: string[], 2: string[]}
     */
    /**
     * A split card half's rules text without its fuse line.
     *
     * @param string $text
     *
     * @return string
     */
    private static function halfText(string $text): string
    {
        return trim(preg_replace('/\n?Fuse\b.*$/s', '', $text));
    }

    public static function splitTypeLine(string $line): array
    {
        [$left, $right] = array_pad(preg_split('/\s+[—-]\s+/u', $line, 2), 2, '');
        $supertypes = $types = [];
        foreach (preg_split('/\s+/', trim($left), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (in_array($word, ['Basic', 'Legendary', 'Snow', 'World', 'Ongoing'], true)) {
                $supertypes[] = $word;
            } else {
                $types[] = $word;
            }
        }

        return [$supertypes, $types, preg_split('/\s+/', trim($right), -1, PREG_SPLIT_NO_EMPTY)];
    }

    /**
     * A power, toughness or loyalty. `*` and other variable values count
     * as 0 until characteristic-defining abilities are applied.
     *
     * @param mixed $value
     *
     * @return int|null
     */
    private static function stat(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return preg_match('/^[+-]?\d+/', (string) $value, $match) ? (int) $match[0] : 0;
    }

    /**
     * The intrinsic mana ability of basic land types (rule 305.6).
     *
     * @param string[] $subtypes
     *
     * @return array{count: int, colors: string[]}|null
     */
    private static function basicLandMana(array $subtypes): ?array
    {
        $colors = [];
        foreach (['Plains' => 'W', 'Island' => 'U', 'Swamp' => 'B', 'Mountain' => 'R', 'Forest' => 'G'] as $type => $color) {
            if (in_array($type, $subtypes, true)) {
                $colors[] = $color;
            }
        }

        return $colors === [] ? null : ['count' => 1, 'colors' => $colors];
    }

    public function is(string $type): bool
    {
        return in_array($type, $this->types, true);
    }

    public function isLand(): bool
    {
        return $this->is('Land');
    }

    public function isCreature(): bool
    {
        return $this->is('Creature');
    }

    public function isBattle(): bool
    {
        return $this->is('Battle');
    }

    public function isPlaneswalker(): bool
    {
        return $this->is('Planeswalker');
    }

    public function isAura(): bool
    {
        return $this->is('Enchantment') && in_array('Aura', $this->subtypes, true);
    }

    public function isEquipment(): bool
    {
        return $this->is('Artifact') && in_array('Equipment', $this->subtypes, true);
    }

    /** The card as it is anywhere but on the battlefield: `As long as CARDNAME isn't on the battlefield, it's a 1/1 Insect creature …`. */
    public function elsewhere(): self
    {
        if ($this->elsewhere === null) {
            $changes = TextParser::changesAmong(array_map(
                fn (string $keyword) => str_starts_with($keyword, TextParser::ELSEWHERE) ? substr($keyword, strlen(TextParser::ELSEWHERE)) : '',
                $this->keywords
            ));
            $this->elsewhere = $changes === [] ? false : $this->changed($changes);
        }

        return $this->elsewhere ?: $this;
    }

    /** Whether it is attached to lands, as an Equipment is to creatures (rule 301.6). */
    public function isFortification(): bool
    {
        return $this->is('Artifact') && in_array('Fortification', $this->subtypes, true);
    }

    /** Whether it may let someone cast something as though it had flash; asked for every card a player could cast. */
    public function letsCastAtOnce(): bool
    {
        return $this->atOnce ??= str_contains((string) ($this->card['text'] ?? ''), 'had flash');
    }

    public function isToken(): bool
    {
        return (bool) ($this->card['token'] ?? false);
    }

    /**
     * What an Aura or Equipment gives the permanent it is attached to.
     *
     * @return array{power: int, toughness: int, keywords: string[]}|null
     */
    public function attachmentBonus(): ?array
    {
        // Equipment that only triggers, or gives something under a condition, still equips.
        return $this->aura ?? $this->equipment ?? ($this->isEquipment() ? ['power' => 0, 'toughness' => 0, 'keywords' => []] : null);
    }

    /**
     * The triggered abilities for an event.
     *
     * @param string $event `enters`, `dies`, `attacks`, `combat_damage`, `upkeep` or `end_step`.
     *
     * @return array[]
     */
    public function triggersOn(string $event): array
    {
        return array_values(array_filter($this->triggered, fn (array $ability) => $ability['event'] === $event));
    }

    /** Whether an ability of it triggers while it is in a graveyard. */
    public function watchesThere(): bool
    {
        return $this->triggered !== [] && array_column($this->triggered, 'from') !== [];
    }

    /**
     * Whether it gives a bonus while it is in a graveyard, such as Wonder.
     *
     * @return bool
     */
    public function helpsFromThere(): bool
    {
        return $this->anthem !== [] && array_column($this->anthem, 'there') !== [];
    }

    public function isLegendary(): bool
    {
        return in_array('Legendary', $this->supertypes, true);
    }

    /**
     * Instants and sorceries; everything else is a permanent card (rule 110.4a).
     *
     * @return bool
     */
    public function isPermanentCard(): bool
    {
        return ! $this->is('Instant') && ! $this->is('Sorcery');
    }

    /**
     * Whether it can be cast any time its controller has priority.
     *
     * @return bool
     */
    public function hasInstantSpeed(): bool
    {
        return $this->is('Instant') || $this->hasKeyword('flash');
    }

    public function hasKeyword(string $keyword): bool
    {
        return in_array($keyword, $this->keywords, true);
    }

    /**
     * What a spell of this card does, with the modes chosen and whether it
     * was kicked.
     *
     * @param int[] $modes
     * @param bool  $kicked
     *
     * @return array[]
     */
    public function spellEffects(array $modes = [], bool $kicked = false): array
    {
        $effects = [];
        foreach ($this->effects as $effect) {
            if ((($effect['kicked'] ?? false) && ! $kicked) || (($effect['unkicked'] ?? false) && $kicked)) {
                continue;
            }
            if ($kicked && isset($effect['kickedAmount'])) {
                $effect['amount'] = $effect['kickedAmount'];
            }
            if ($kicked && isset($effect['kickedPT'])) {
                [$effect['power'], $effect['toughness']] = $effect['kickedPT'];
            }
            unset($effect['kicked'], $effect['unkicked'], $effect['kickedAmount'], $effect['kickedPT']);
            $effects[] = $effect;
        }
        sort($modes);
        foreach ($modes as $mode) {
            array_push($effects, ...($this->modes[$mode]['effects'] ?? []));
        }

        return $effects;
    }

    /**
     * Every legal choice of modes, each in order.
     *
     * @return array<int, int[]> Just `[]` for a spell that is not modal.
     */
    public function modeChoices(): array
    {
        if ($this->choose === null) {
            return [[]];
        }

        // With what is chosen only under a condition, too; see Game::whyNotModes().
        return array_values(array_unique([...self::choices(count($this->modes), $this->choose), ...isset($this->choose['more']) ? self::choices(count($this->modes), $this->choose['more']) : []], SORT_REGULAR));
    }

    /**
     * Every set of modes that could be chosen, fewest first.
     *
     * @param int                         $count  How many modes there are.
     * @param array{min: int, max: int, repeat?: bool} $choose
     *
     * @return int[][]
     */
    public static function choices(int $count, array $choose): array
    {
        // `Choose up to five {P} worth of modes. You may choose the same mode more than once.`
        if (isset($choose['worth'])) {
            $choices = [];
            $add = function (array $choice, int $left) use (&$add, &$choices, $choose, $count): void {
                for ($mode = $choice === [] ? 0 : end($choice); $mode < $count; $mode++) {
                    if ($choose['worth'][$mode] <= $left) {
                        $choices[] = [...$choice, $mode];
                        $add([...$choice, $mode], $left - $choose['worth'][$mode]);
                    }
                }
            };
            $add([], $choose['max']);

            return $choices;
        }
        // `You may choose the same mode more than once.`: every multiset of that size, modes in order.
        if ($choose['repeat'] ?? false) {
            $choices = [[]];
            // `Choose up to four.`: those of fewer too.
            $fewer = $choose['min'] === 0 ? [[]] : [];
            for ($size = 0; $size < $choose['max']; $size++) {
                $choices = array_merge(...array_map(fn (array $choice) => array_map(fn (int $mode) => [...$choice, $mode], range($choice === [] ? 0 : end($choice), $count - 1)), $choices));
                array_push($fewer, ...$size + 1 < $choose['max'] && $size + 1 >= $choose['min'] ? $choices : []);
            }

            return [...$fewer, ...$choices];
        }
        $choices = [[]];
        for ($mode = 0; $mode < $count; $mode++) {
            foreach ($choices as $choice) {
                $choices[] = [...$choice, $mode];
            }
        }
        $choices = array_values(array_filter($choices, fn (array $choice) => count($choice) >= $choose['min'] && count($choice) <= $choose['max']));
        usort($choices, fn (array $a, array $b) => [count($a), $a] <=> [count($b), $b]);

        return $choices;
    }

    /**
     * Whether a spell of this card needs targets, an Aura's included.
     *
     * @param int[] $modes
     * @param bool  $kicked
     *
     * @return int The number of targets.
     */
    public function targetCount(array $modes = [], bool $kicked = false): int
    {
        return count($this->targetKinds($modes, $kicked));
    }

    /**
     * What each target of a spell may be, in order.
     *
     * @param int[] $modes
     * @param bool  $kicked
     *
     * @return string[] Target kinds; see {@see Game::isLegalTarget()}.
     */
    public function targetKinds(array $modes = [], bool $kicked = false): array
    {
        if ($this->aura !== null) {
            return [$this->aura['enchant']];
        }

        return array_values(array_map(fn (array $effect) => $effect['target'], array_filter($this->spellEffects($modes, $kicked), fn (array $effect) => isset($effect['target']))));
    }

    /**
     * A level up creature's band for a number of level counters.
     *
     * @param int $level
     *
     * @return array{min: int, max: int|null, power: int|null, toughness: int|null, keywords: string[]}|null
     */
    public function levelBand(int $level): ?array
    {
        foreach ($this->levels as $band) {
            if ($level >= $band['min'] && ($band['max'] === null || $level <= $band['max'])) {
                return $band;
            }
        }

        return null;
    }

    /**
     * What using this card some way costs, in words: `{1}{U}, Pay 3 life`.
     *
     * @param string $way Such as `cycling`, `flashback`, `evoke`; see {@see $costItems}.
     *
     * @return string
     */
    public function costText(string $way): string
    {
        $mana = match ($way) {
            'cycling' => $this->cycling,
            'flashback' => $this->flashback,
            'entwine' => $this->entwine,
            'kicker' => $this->kicker,
            // What is offered pays for a part of it.
            'offering' => $this->cost,
            default => $this->altCosts[$way] ?? '',
        };

        return implode(', ', array_filter([(string) $mana, ...array_map(fn (array $item) => ucfirst($item['text']), $this->costItems[$way] ?? [])]));
    }

    /**
     * Card data for this card face down: a 2/2 creature with no name or
     * text but the cost to turn it face up, and ward {2} for disguise or cloak.
     * One that was manifested or cloaked turns up for its mana cost too, if
     * it is a creature card (rule 701.40b).
     *
     * @param string|null $veil How it came to be face down; see {@see Game::VEILS}.
     *
     * @return array
     */
    public function faceDownCard(?string $veil = null): array
    {
        $costs = [
            ...$this->morph === null ? [] : [$this->morph['cost']],
            ...in_array($veil, ['manifest', 'cloak'], true) && $this->isCreature() && (string) ($this->card['manaCost'] ?? '') !== '' ? [$this->card['manaCost']] : [],
        ];
        $ward = $veil === 'cloak' || $veil === null && ($this->morph['kind'] ?? null) === 'disguise';

        return [
            'uuid' => $this->key.':face-down'.($veil === null ? '' : ":{$veil}"),
            'name' => 'Face-down creature',
            'type' => 'Creature',
            'types' => ['Creature'],
            'subtypes' => [],
            'supertypes' => [],
            'colors' => [],
            'manaCost' => null,
            'power' => '2',
            'toughness' => '2',
            'text' => implode("\n", [...array_map(fn (string $cost) => "{$cost}: Turn this permanent face up.".(isset($this->morph['less']) && $cost === $this->morph['cost'] ? " This ability costs {1} less to activate for each {$this->morph['less']}." : ''), array_unique($costs)), ...$ward ? ['Ward {2}'] : []]),
        ];
    }
}
