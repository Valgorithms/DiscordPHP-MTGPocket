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

use MTGPocket\Game\Effects\EffectContext;

/**
 * Choices of a word rather than of an object, such as a color, while
 * something resolves. The effect that asks is done again with the answer
 * as `said`.
 *
 * @since 0.8.0
 */
trait WordChoices
{
    /** What a player can be asked for, and what each answer is called. */
    public const array WORDS = [
        'mana' => ['W' => 'White', 'U' => 'Blue', 'B' => 'Black', 'R' => 'Red', 'G' => 'Green', 'C' => 'Colorless'],
        // Any card's name, typed or one of those offered; see askForName().
        'name' => [],
        'color' => ['W' => 'White', 'U' => 'Blue', 'B' => 'Black', 'R' => 'Red', 'G' => 'Green'],
        // One color after another, as many as they like.
        'colors' => ['W' => 'White', 'U' => 'Blue', 'B' => 'Black', 'R' => 'Red', 'G' => 'Green', 'done' => 'No other color'],
        // Any creature type, typed or one of those offered.
        'type' => [],
        'land type' => ['Plains' => 'Plains', 'Island' => 'Island', 'Swamp' => 'Swamp', 'Mountain' => 'Mountain', 'Forest' => 'Forest'],
        'card type' => ['Artifact' => 'Artifact', 'Battle' => 'Battle', 'Creature' => 'Creature', 'Enchantment' => 'Enchantment', 'Instant' => 'Instant', 'Land' => 'Land', 'Planeswalker' => 'Planeswalker', 'Sorcery' => 'Sorcery'],
        // Which word of a text is replaced by which other; see RewordText.
        'replaced' => [], 'replacement' => [],
        // One of the words, numbers or abilities the card names.
        'word' => [], 'number' => [], 'ability' => [],
        // How much of what is divided one target gets; see Dividing.
        'share' => [],
        // How many counters of one kind are moved from one permanent; see CounterEffects::effectMoveCounters().
        'moved' => [],
        // Whether one more counter is put on it, or one is taken off; see CounterEffects::effectTally().
        'tally' => ['more' => 'Put another one on it', 'less' => 'Remove one from it'],
        // Which kind of counter; see CounterEffects::effectMoreOfEach().
        'counter' => [],
        // The X of a cost that may be paid, or `no`; see ChosenX.
        'x' => [],
        // Which door of a Room is locked or unlocked; see Faces.
        // Which dungeon to go into, and which room comes next; see Dungeons.
        'dungeon' => [], 'room' => [],
        // Which of two piles; see Piles.
        'pile' => ['one' => 'The first pile', 'two' => 'The second pile'],
        // Where in their library a player puts something.
        'end' => ['top' => 'On top', 'second' => 'Second from the top', 'third' => 'Third from the top', 'bottom' => 'On the bottom'],
        // Those that would be created, or which others instead; see Replacing::asksOtherTokens().
        'tokens' => [],
        // Which player an Aura is attached to; see Transforming.
        'player' => ['opponent' => 'Your opponent', 'you' => 'You'],
        // What something enters with because of riot or unleash; see Entering.
        'riot' => ['counter' => 'A +1/+1 counter', 'haste' => 'Haste'],
        'unleash' => ['counter' => 'A +1/+1 counter', 'no' => 'No counter'],
        // Which of the coins that were flipped counts; see Chance.
        'coin' => ['heads' => 'Heads', 'tails' => 'Tails'],
        // Whether something is so; see Chance::effectGuess().
        'guess' => ['yes' => 'It is so', 'no' => 'It is not so'],
        // Whom a blocked creature deals its combat damage to; see Combat::dealsCombatDamage().
        'strike' => ['attacked' => 'As though it weren\'t blocked', 'blockers' => 'What blocks it'],
        'door' => ['unlock left' => 'Unlock the left door', 'unlock right' => 'Unlock the right door', 'lock left' => 'Lock the left door', 'lock right' => 'Lock the right door'],
    ];

    /** Subtypes a card can have that are no creature types. */
    private const array NO_CREATURE_TYPES = [
        'Artifact', 'Creature', 'Enchantment', 'Instant', 'Sorcery', 'Land', 'Planeswalker', 'Battle', 'Kindred', 'Tribal', 'Legendary', 'Basic', 'Snow',
        'Plains', 'Island', 'Swamp', 'Mountain', 'Forest', 'Cave', 'Desert', 'Gate', 'Lair', 'Locus', 'Mine', 'Planet', 'Power-Plant', 'Sphere', 'Tower', 'Town', 'Urza\'s', 'Cloud',
        'Attraction', 'Blood', 'Bobblehead', 'Clue', 'Contraption', 'Equipment', 'Food', 'Fortification', 'Gold', 'Incubator', 'Infinity', 'Junk', 'Lander', 'Map', 'Powerstone', 'Spacecraft', 'Treasure', 'Vehicle',
        'Aura', 'Background', 'Cartouche', 'Case', 'Class', 'Curse', 'Role', 'Room', 'Rune', 'Saga', 'Shard', 'Shrine', 'Adventure', 'Arcane', 'Chorus', 'Lesson', 'Omen', 'Trap', 'Siege',
    ];

    /** The most names offered; any other can be typed. */
    private const int NAMES = 100;

    /** The longest name that can be typed. */
    private const int NAME_LENGTH = 150;

    /**
     * Has a player choose a word; {@see chooseWord()} takes the answer.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param string     $why     A key of {@see WORDS}.
     * @param string[]   $options
     * @param array|null $then    The effect that needs it; null when the source is entering.
     *
     * @return void
     */
    private function askForWord(int $seat, GameObject $source, string $why, array $options, ?array $then): void
    {
        $this->pendingChoice = ['type' => 'word', 'id' => $this->nextChoiceId++, 'seat' => $seat, 'object' => $source->id, 'label' => $source->name(), 'why' => $why, 'options' => array_values($options), 'then' => $then];
    }

    /**
     * Has a player choose what {@see CardDefinition::$chooses} or an effect
     * says: `type`, `color`, `word Khans|Dragons`. What is likely to serve
     * them best is offered first.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param string     $what
     * @param array|null $then   The effect that needs it; null when the source is entering.
     * @param bool       $fear   Whether it is a color to be protected from.
     *
     * @return void
     */
    private function askToChoose(int $seat, GameObject $source, string $what, ?array $then, bool $fear = false): void
    {
        if (str_starts_with($what, 'seen ')) {
            // `look at an opponent's hand, then choose …`
            $this->askToChoose($seat, $source, substr($what, 5), $then, $fear);
            $this->handSeenBy($seat);

            return;
        }
        if (str_starts_with($what, 'random ')) {
            $this->askToChoose($seat, $source, substr($what, 7), $then, $fear);
            if ($then !== null) {
                // As something resolves: `chosen` is all that what follows asks for.
                $source->chosen = $this->random()->shuffleArray($this->pendingChoice['options'])[0];
                $this->pendingChoice = null;
                $this->log("Chance chooses {$source->chosen} for {$source->name()}.");

                return;
            }
            $this->chooseWord($seat, $this->pendingChoice['id'], $this->random()->shuffleArray($this->pendingChoice['options'])[0]);

            return;
        }
        if (str_starts_with($what, 'name ')) {
            $this->askForName($seat, $source, substr($what, 5), $then);

            return;
        }
        preg_match('/^(colors?|type|land type|card type|word|number|replaced|replacement)(?: (.+))?$/', $what, $m);
        if ($m[1] === 'replacement') {
            // `one color word with another`: another one of the same sort.
            $sort = isset(self::WORDS['land type'][$m[2]]) ? self::WORDS['land type'] : array_diff(self::WORDS['color'], ['Colorless']);
            $m[2] = implode('|', array_diff($sort, [$m[2]]));
        }
        $options = isset($m[2]) ? explode('|', $m[2]) : array_map('strval', array_keys(self::WORDS[$m[1]]));
        $known = match ($m[1]) {
            'colors' => [...$this->colorsOfCards($seat), ...array_diff(array_keys(self::WORDS['color']), $this->colorsOfCards($seat))],
            'color' => $fear ? $this->colorsToFear($seat) : $this->colorsOfCards($seat),
            'type', 'card type' => $this->typesOfCards($seat, $m[1] === 'type'),
            'land type' => array_map(fn (string $color) => ['W' => 'Plains', 'U' => 'Island', 'B' => 'Swamp', 'R' => 'Mountain', 'G' => 'Forest'][$color], $this->colorsOfCards($seat)),
            default => [],
        };
        if ($m[1] === 'colors') {
            $options = $known;
        }
        $options = $m[1] === 'type' && $options === [] ? array_slice($known, 0, self::NAMES) : [...array_intersect($known, $options), ...array_diff($options, $known)];
        $this->askForWord($seat, $source, $m[1], $options, $then);
        if ($m[1] === 'type' && ! isset($m[2])) {
            $this->pendingChoice['any'] = true;
        }
    }

    /**
     * Has a player choose one of the keywords, or kinds of counter, an
     * effect names; {@see chooseWord()} does the effect with that one.
     *
     * @param int         $seat
     * @param GameObject  $source
     * @param string      $oneOf  See {@see TextParser::ONE_OF}.
     * @param array       $then
     * @param string|null $target What the effect is aimed at.
     *
     * @return void
     */
    private function askForOneOf(int $seat, GameObject $source, string $oneOf, array $then, ?string $target): void
    {
        $options = explode('|', substr($oneOf, strlen(TextParser::ONE_OF)));
        $fear = array_map(fn (string $color) => 'protection from '.strtolower(self::WORDS['color'][$color]), $this->colorsToFear($seat));
        $this->askForWord($seat, $source, 'ability', [...array_intersect($fear, $options), ...array_diff($options, $fear)], $then);
        $this->pendingChoice += ['oneOf' => $oneOf, 'aim' => $target];
    }

    /** What an effect leaves to choose among its keywords, or as its kind of counter. */
    private static function oneOfIn(array $effect): ?string
    {
        foreach ([$effect['kind'] ?? null, ...is_array($effect['keywords'] ?? null) ? $effect['keywords'] : []] as $word) {
            if (is_string($word) && str_starts_with($word, TextParser::ONE_OF)) {
                return $word;
            }
        }

        return null;
    }

    /**
     * What is left to do, with a word that was chosen put in its place.
     *
     * @param mixed  $left  Effects, or a part of one.
     * @param string $why   A key of {@see WORDS}.
     * @param string $word
     * @param string $oneOf What the word is one of, for `ability`.
     *
     * @return mixed
     */
    private static function withWord(mixed $left, string $why, string $word, string $oneOf = ''): mixed
    {
        if (is_array($left)) {
            return array_map(fn (mixed $part) => self::withWord($part, $why, $word, $oneOf), $left);
        }
        if (! is_string($left)) {
            return $left;
        }
        if ($why === 'ability') {
            return $left === $oneOf ? $word : $left;
        }
        if (in_array($why, ['replaced', 'replacement'], true)) {
            return str_replace("#{$why}", $word, $left);
        }
        if ($why === 'number') {
            return str_replace('chosen_number', $word, $left);
        }
        if ($why === 'word') {
            // `Choose land or nonland`: a kind of card.
            $left = str_replace('kind_is_chosen', "kind_is_{$word}", $left);
        }
        if ($why === 'color') {
            // An emblem's text: `You have protection from the chosen color.`
            $left = str_replace('protection from the chosen color', 'protection from '.strtolower(self::WORDS['color'][$word] ?? $word), $left);
        }
        if ($why === 'colors') {
            return str_replace('"colors":["#chosen"]', '"colors":["'.implode('","', str_split($word)).'"]', $left);
        }
        if ($why === 'type') {
            // `of a type chosen this way`: whoever chose it.
            $left = preg_replace('/(card:)?kind_is_ever/', "\$1kind_is_{$word}|\$0", $left);
        }
        [$term, $change] = $why === 'color' ? ['hued', 'colors'] : [$why === 'word' ? 'parity' : 'kind', 'subtypes'];

        return str_replace(["{$term}_is_chosen", "\"{$change}\":[\"#chosen\"]"], ["{$term}_is_{$word}", "\"{$change}\":[\"{$word}\"]"], $left);
    }

    /** `choose_word`, and `choose_type` in older saves: a color or a type for what follows, which is told by {@see chooseWord()}. */
    private function effectChooseWord(EffectContext $fx): void
    {
        if (! isset($fx->effect['said'])) {
            $this->askToChoose($fx->controller, $fx->source, $fx->effect['what'] ?? 'type', $fx->effect, $fx->effect['fear'] ?? false);
        } elseif ($fx->source->definition()->chooses === null && (preg_match('/^(?:random )?(?:word|number) /', $fx->effect['what'] ?? '') || str_contains((string) ($fx->source->definition()->card['text'] ?? ''), ' chosen '))) {
            // Its other abilities may ask for it, or what follows, however the card says it.
            $fx->source->chosen = $fx->effect['said'];
        }
    }

    /** `note_life`: `note your life total`, kept where a chosen number would be. */
    private function effectNoteLife(EffectContext $fx): void
    {
        $fx->source->chosen = (string) $this->players[$fx->controller]->life;
        $this->log("{$this->players[$fx->controller]->name}'s life total of {$fx->source->chosen} is noted.");
    }

    /** @return string[] The colors, those most common in the mana costs of a player's cards first. */
    private function colorsOfCards(int $seat): array
    {
        $counts = array_fill_keys(array_keys(self::WORDS['color']), 0);
        foreach ($this->objects as $object) {
            if ($object->owner === $seat && ! $object->definition()->isToken()) {
                preg_match_all('/[WUBRG]/', (string) ($object->printed()->card['manaCost'] ?? ''), $symbols);
                foreach ($symbols[0] as $color) {
                    $counts[$color]++;
                }
            }
        }
        arsort($counts);

        return array_keys($counts);
    }

    /** @return string[] The colors, those most common among the permanents and spells of a player's opponent first. */
    private function colorsToFear(int $seat): array
    {
        $counts = array_fill_keys(array_keys(self::WORDS['color']), 0);
        foreach ($this->permanents() as $object) {
            foreach ($object->controller === $seat ? [] : $object->definition()->colors as $color) {
                $counts[$color]++;
            }
        }
        foreach ($this->stack as $item) {
            foreach ($item['controller'] === $seat ? [] : ($this->objects[$item['object'] ?? -1] ?? null)?->definition()->colors ?? [] as $color) {
                $counts[$color] += 2;
            }
        }
        arsort($counts);

        return array_keys($counts);
    }

    /** @return string[] The creature types or card types of cards a player knows of, the most common among their own first. */
    private function typesOfCards(int $seat, bool $creature): array
    {
        [$mine, $theirs] = [[], []];
        foreach ($this->objects as $object) {
            $own = $object->owner === $seat;
            if ($object->zone === GameObject::GONE || $object->definition()->isToken() || ! $own && ($object->faceDown || ! in_array($object->zone, [GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::STACK], true))) {
                continue;
            }
            $card = $object->printed();
            foreach ($creature ? ($card->isCreature() ? $card->subtypes : []) : array_filter(array_keys(self::WORDS['card type']), $card->is(...)) as $type) {
                if (! $creature || self::isCreatureType($type)) {
                    $own ? $mine[] = $type : $theirs[] = $type;
                }
            }
        }
        $types = [];
        foreach ([$mine, $theirs] as $known) {
            $count = array_count_values($known);
            arsort($count);
            array_push($types, ...array_keys($count));
        }
        $types = array_values(array_unique($types));

        return $types !== [] ? $types : ($creature ? ['Human'] : []);
    }

    /** Whether a word can be a creature type. */
    public static function isCreatureType(string $type): bool
    {
        return preg_match('/^[A-Z][a-z]+(?:-[A-Z][a-z]+)?$/', $type) === 1 && ! in_array($type, self::NO_CREATURE_TYPES, true) && ! in_array($type, ['None', 'Odd', 'Even'], true);
    }

    /** The creature type a player typed. */
    private static function typeSaid(string $said): string
    {
        $type = ucwords(strtolower(trim($said)), '-');
        if (! self::isCreatureType($type)) {
            throw new GameException('Choose a creature type, such as Elf or Dragon.');
        }

        return $type;
    }

    /**
     * Has a player choose a card name (rule 201.4). They are offered those
     * they know of, those of the opponent's cards first, and may type any other.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param string     $filter What the card must be, such as `not:land`; `seen …` when they look at an opponent's hand first.
     * @param array|null $then   The effect that needs it; null when the source is entering.
     *
     * @return void
     */
    private function askForName(int $seat, GameObject $source, string $filter, ?array $then): void
    {
        $seen = str_starts_with($filter, 'seen ');
        // Only the name of a card that an opponent revealed.
        $shown = str_starts_with($filter, 'shown ');
        $filter = $seen || $shown ? explode(' ', $filter, 2)[1] : $filter;
        $theirs = $mine = [];
        foreach ($this->objects as $object) {
            $public = in_array($object->zone, [GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::STACK, GameObject::COMMAND], true) && ! $object->faceDown || $object->zone === GameObject::EXILE && $object->exiledBy === null;
            $card = $object->printed();
            if ($object->zone === GameObject::GONE || $card->isToken() || $shown && ($object->owner === $seat || $object->zone !== GameObject::HAND) || $object->owner !== $seat && ! $public && ! (($seen || $shown) && $object->zone === GameObject::HAND) || ! $this->matchesFilter($card, $filter)) {
                continue;
            }
            $object->owner === $seat ? $mine[] = $card->name : $theirs[] = $card->name;
        }
        $names = [];
        foreach ([$theirs, $mine] as $known) {
            // Those there are most of first.
            $count = array_count_values($known);
            arsort($count);
            array_push($names, ...array_map('strval', array_keys($count)));
        }
        $this->askForWord($seat, $source, 'name', array_slice(array_values(array_unique($names)), 0, self::NAMES), $then);
        $this->pendingChoice['filter'] = $filter;
        if ($shown) {
            // Without one there is none to choose.
            $this->pendingChoice['only'] = true;
            $this->pendingChoice['options'] = $this->pendingChoice['options'] ?: ['no name'];
        }
        if ($seen || $shown) {
            $this->handSeenBy($seat, $shown);
        }
    }

    /** Someone who chooses a word sees the hand of their opponent as they do. */
    private function handSeenBy(int $seat, bool $all = false): void
    {
        $other = $this->players[$this->opponent($seat)];
        $hand = array_map(fn (int $id) => $this->objects[$id]->printed()->name, $other->hand);
        $this->log($all ? "{$other->name} reveals ".($hand === [] ? 'an empty hand' : implode(', ', $hand)).'.' : "{$this->players[$seat]->name} looks at {$other->name}'s hand.");
        $this->pendingChoice['seen'] = $hand;
    }

    /**
     * The name a player chose, as it is written on the card when this game has one.
     *
     * @throws GameException
     */
    private function nameSaid(string $said, string $filter): string
    {
        $said = trim((string) preg_replace('/\s+/u', ' ', $said));
        if ($said === '' || mb_strlen($said) > self::NAME_LENGTH) {
            throw new GameException('Choose the name of a card.');
        }
        $number = Selector::nameNumber($said);
        foreach ($this->objects as $object) {
            $card = $object->printed();
            if (! $card->isToken() && in_array($number, array_map(Selector::nameNumber(...), Selector::namesOf($card->name)), true)) {
                if (! $this->matchesFilter($card, $filter)) {
                    throw new GameException("{$card->name} is not a card whose name you can choose for this.");
                }

                return strcasecmp($card->name, $said) === 0 ? $card->name : $said;
            }
        }

        return $said;
    }

    /** An ability that waits for something, with the name or another word chosen now: its source may be gone by then. */
    private function withNameChosen(array $ability, GameObject $source): array
    {
        if ($source->chosen === null) {
            return $ability;
        }
        $chosen = Selector::counted('called_is', 'names chosen');
        array_walk_recursive($ability, function (mixed &$part) use ($chosen, $source): void {
            foreach (is_string($part) ? [$chosen, '_is_chosen'] : [] as $words) {
                $part = str_replace($words, $this->countedOut($words, $source, $source->controller), $part);
            }
        });

        return $ability;
    }

    /** `choose_name`: the name is kept on what asked for it, and what follows asks there. */
    private function effectChooseName(EffectContext $fx): void
    {
        if (isset($fx->effect['said'])) {
            $fx->source->chosen = $fx->effect['said'];

            return;
        }
        $seat = isset($fx->effect['target']) ? (int) substr((string) $fx->target, 2) : $fx->controller;
        if ($fx->target !== null || ! isset($fx->effect['target'])) {
            $this->askForName($seat, $fx->source, $fx->effect['filter'], $fx->effect);
        }
    }

    /**
     * Answers a pending choice of a word. Stale and illegal answers change nothing.
     *
     * @param int    $seat
     * @param int    $choiceId Identity from choiceAwaiting().
     * @param string $word     One of choiceAwaiting()['options'], or any name for `name`.
     *
     * @throws GameException
     *
     * @return void
     */
    public function chooseWord(int $seat, int $choiceId, string $word): void
    {
        $choice = $this->pendingChoice;
        if ($this->stage !== self::PLAYING || $choice === null || $choice['type'] !== 'word' || $choice['seat'] !== $seat || $choice['id'] !== $choiceId) {
            throw new GameException('That choice is no longer available to you.');
        }
        $only = $choice['only'] ?? false;
        if ($only && ! in_array($word, $choice['options'], true)) {
            throw new GameException('Choose one of what is offered.');
        }
        if ($choice['why'] === 'name' && ! $only) {
            $word = $this->nameSaid($word, $choice['filter']);
            $this->log("{$this->players[$seat]->name} chooses the name {$word} for {$choice['label']}.");
        } elseif (! in_array($word, $choice['options'], true)) {
            $word = ($choice['any'] ?? false) ? self::typeSaid($word) : throw new GameException('Choose one of what is offered.');
        }
        if ($choice['why'] === 'share') {
            $this->log("{$this->players[$seat]->name} gives {$word} of {$choice['left']} to {$this->describeTarget($choice['aim'])} with {$choice['label']}.");
        } elseif ($choice['why'] === 'x') {
            $this->log("{$this->players[$seat]->name} ".($word === 'no' ? 'does not pay' : "chooses X = {$word}")." for {$choice['label']}.");
        } elseif (! in_array($choice['why'], ['name', 'mana'], true)) {
            $this->log("{$this->players[$seat]->name} chooses ".(in_array($choice['why'], ['color', 'colors'], true) ? strtolower(self::WORDS['colors'][$word]) : (in_array($choice['why'], ['pile', 'player', 'riot', 'unleash'], true) ? lcfirst(self::WORDS[$choice['why']][$word]) : $word))." for {$choice['label']}.");
        }
        if ($choice['why'] === 'colors') {
            $picked = ($choice['then']['picked'] ?? '').($word === 'done' ? '' : $word);
            if ($word !== 'done' && strlen($picked) < count(self::WORDS['color'])) {
                $left = array_diff($choice['options'], [$word, 'done']);
                $this->pendingChoice = ['id' => $this->nextChoiceId++, 'options' => ['done', ...$left], 'then' => ['picked' => $picked] + $choice['then']] + $choice;

                return;
            }
            $word = $picked;
        }
        $resume = $choice['resume'] ?? null;
        $this->followed = $resume['followed'] ?? [];
        $this->pendingChoice = null;
        if ($choice['why'] === 'share') {
            $this->shareChosen($choice, (int) $word);
        } elseif ($choice['why'] === 'strike') {
            $this->strikeChosen($choice['object'], $word);
        } elseif ($choice['then'] === null) {
            $this->pendingEntries[0]['entryState']['chosen'] = $word;
            $this->advanceEntries();
        } else {
            $then = $choice['then'];
            if (! in_array($choice['why'], ['name', 'mana', 'x', 'moved', 'tally', 'counter', 'end', 'door', 'dungeon', 'room', 'coin', 'guess', 'pile', 'player', 'riot', 'unleash', 'tokens'], true)) {
                [$then, $resume['steps']] = self::withWord([$then, $resume['steps']], $choice['why'], $word, $choice['oneOf'] ?? '');
            }
            if ($choice['why'] === 'mana') {
                // `Add one mana of any color. CARDNAME becomes that color until end of turn.`
                $resume['steps'] = self::withWord($resume['steps'], 'color', $word);
            }
            array_unshift($resume['steps'], [($choice['why'] === 'ability' ? [] : ['said' => $word]) + $then, $choice['aim'] ?? null]);
        }
        if ($resume !== null) {
            $this->runSteps($resume['item'], $resume['steps'], $resume['self']);
        }
        $this->settle();
    }

    /**
     * Checks a saved choice of a word.
     *
     * @param array $choice
     *
     * @throws GameException
     *
     * @return void
     */
    private function assertSavedWord(array $choice): void
    {
        $options = $choice['options'] ?? null;
        $entering = ($choice['then'] ?? null) === null;
        $names = ($choice['why'] ?? '') === 'name';
        $known = self::WORDS[$choice['why'] ?? ''] ?? [];
        if ($this->stage !== self::PLAYING || ! is_int($choice['id'] ?? null) || $choice['id'] < 1 || $this->nextChoiceId <= $choice['id']
            || ! is_int($choice['seat'] ?? null) || ! isset($this->players[$choice['seat']]) || ! is_int($choice['object'] ?? null) || ! isset($this->objects[$choice['object']])
            || ! is_string($choice['label'] ?? null) || ! isset(self::WORDS[$choice['why'] ?? ''])
            || ! is_array($options) || ! array_is_list($options) || $options === [] && ! $names || array_filter($options, fn (mixed $word) => ! is_string($word) || $known !== [] && ! isset($known[$word])) !== []
            || $names && ! is_string($choice['filter'] ?? null) || ! is_bool($choice['any'] ?? false) || ! is_bool($choice['only'] ?? false) || ! is_string($choice['aim'] ?? '')
            || ($choice['why'] === 'ability') !== is_string($choice['oneOf'] ?? null)
            || ($entering ? $choice['why'] === 'mana' || ! in_array($choice['why'], ['share', 'strike'], true) && ($this->pendingEntries[0]['object'] ?? null) !== $choice['object'] : ! is_string($choice['then']['type'] ?? null) || ! is_array($choice['resume'] ?? null))) {
            throw new GameException('Invalid saved choice of a word.');
        }
        if ($choice['why'] === 'pile' && ! $this->isSavedPile($choice['then'])) {
            throw new GameException('Invalid saved choice of a pile.');
        }
        if ($choice['why'] === 'share') {
            $this->assertSavedShare($choice);
        }
        if (isset($choice['resume'])) {
            $this->assertSavedResume($choice['resume'], 'Invalid saved choice of a word.');
        }
    }

    /**
     * Checks what is left to do once a choice is made.
     *
     * @param array  $resume
     * @param string $message
     *
     * @throws GameException
     *
     * @return void
     */
    private function assertSavedResume(array $resume, string $message): void
    {
        if (! is_array($resume['item'] ?? null) || ! is_int($resume['item']['object'] ?? null) || ! isset($this->objects[$resume['item']['object']])
            || ! is_int($resume['item']['controller'] ?? null) || ! isset($this->players[$resume['item']['controller']]) || ! is_array($resume['steps'] ?? null) || ! array_is_list($resume['steps'])
            || ! array_key_exists('self', $resume) || ($resume['self'] !== null && (! is_array($resume['self']) || ! isset($this->objects[$resume['self'][0] ?? -1]) || ! is_int($resume['self'][1] ?? null)))
            || ! is_array($resume['followed'] ?? null)) {
            throw new GameException($message);
        }
        self::assertSavedSteps($resume['steps'], $message);
        self::assertSavedFollowed($resume['followed'], $message);
    }
}
