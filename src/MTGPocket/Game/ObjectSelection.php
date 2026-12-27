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

/** What each {@see Selector} term means for a permanent, a card and an event. */
trait ObjectSelection
{
    /**
     * The permanents that fit a selector, in the order they entered, or the
     * cards in graveyards when it is about those.
     *
     * @param array|string    $selector   See {@see Selector::parse()}.
     * @param int             $controller Whose `you` it is.
     * @param GameObject|null $source     What `other` leaves out.
     *
     * @return GameObject[]
     */
    private function selected(array|string $selector, int $controller, ?GameObject $source = null): array
    {
        $among = match (self::zoneOf($selector)) {
            GameObject::GRAVEYARD => array_map(fn (int $id) => $this->objects[$id], array_merge(...array_map(fn (GamePlayer $player) => $player->graveyard, array_values($this->players)))),
            GameObject::EXILE => array_map(fn (int $id) => $this->objects[$id], $this->exile),
            default => $this->permanents(),
        };

        return array_filter($among, fn (GameObject $object) => $this->selects($object, $selector, $controller, $source));
    }

    /**
     * Whether an object, as it is now, fits a selector.
     *
     * @param GameObject      $object
     * @param array|string    $selector
     * @param int             $controller
     * @param GameObject|null $source
     *
     * @return bool
     */
    private function selects(GameObject $object, array|string $selector, int $controller, ?GameObject $source = null): bool
    {
        return Selector::fits($selector, function (string $term) use ($object, $controller, $source): bool {
            $term = $this->countedOut($term, $source, $controller, asked: $object);
            [$name, $value] = explode(':', $term, 2) + [1 => ''];

            return match ($name) {
                'creature' => $this->isCreature($object),
                // A bestowed permanent is an Aura, and none of the creatures it is by itself (rule 702.103b).
                'sub' => $object->bestowed && $object->attachedTo !== null ? $value === 'Aura' : Selector::cardTerm($object->definition(), $term),
                'permanent' => true,
                'you' => $object->controller === $controller,
                'opp' => $object->controller !== $controller,
                'owned' => $object->owner === $controller,
                // `a spell they don't own`, whoever `they` are.
                'borrowed' => $object->owner !== $object->controller,
                // `Create X … tokens. … destroy all other creatures.`: a spell is no creature, so other than those.
                'host' => $object->id === $source?->attachedTo,
                'other' => $object->id !== $source?->id && ! ($source?->zone === GameObject::STACK && in_array($object->id, $this->handledLast(), true)),
                'id' => $object->id === (int) $value,
                'tapped' => $object->tapped,
                // Who chooses this target; see OnStack::theirsToChoose().
                Selector::THEIRS_TO_CHOOSE => true,
                'attacking' => isset($this->attackers[$object->id]),
                'attacks' => $value === 'battle' ? isset($this->attackers[$object->id]) && ($this->attackedBy($object->id) ?: null)?->definition()->is('Battle') === true : isset($this->attackers[$object->id]) && ($value === 'worn' ? $source?->enchantedPlayer === $this->opponent($object->controller) : ($object->controller !== $controller) === ($value === 'you')) && $this->attackedBy($object->id) === null,
                'lone' => count($this->attackers) === 1,
                'blocking' => isset($this->blockers[$object->id]),
                // Once blockers are declared (rule 509.1h).
                'unblocked' => isset($this->attackers[$object->id]) && ! isset($this->blocked[$object->id]) && in_array($this->step, [Step::DeclareBlockers, Step::FirstStrikeDamage, Step::CombatDamage], true),
                'blocked' => isset($this->attackers[$object->id], $this->blocked[$object->id]),
                'renowned' => $object->renowned,
                'goaded' => $object->goadedBy !== null,
                'transformed' => $object->transformed,
                'suspected' => $object->suspected,
                'facedown' => $object->faceDown,
                'vanilla' => $this->isVanilla($object),
                'stuck' => $this->isStuckTo($object, $value, $controller, $source),
                'cast' => in_array((string) $value, explode(' ', $object->castAs), true),
                'within' => $object->battlefieldManaValue() <= count($this->players[$object->controller]->graveyard),
                'bulky' => $this->isCreature($object) && $this->toughness($object) > $this->power($object),
                'paired' => ($partner = $this->partner($object)) !== null && ($value === '' || $this->hasKeyword($partner, $value)),
                'square' => $this->isCreature($object) && $this->toughness($object) === $this->power($object),
                'grown' => $this->isCreature($object) && $this->power($object) > $this->basePower($object),
                'commander' => $this->isCommander($object),
                'locked' => self::doorsToTurn($object, false) !== [],
                'graveyard' => $object->zone === GameObject::GRAVEYARD,
                'inexile' => $object->zone === GameObject::EXILE,
                'suspended' => $this->isSuspended($object),
                'faceup' => self::isFaceUp($object),
                // `card exiled with CARDNAME`
                'linked' => $source !== null && $this->isLinked($object, $source),
                'now' => $this->wasNow($object, $value),
                'did' => $this->didThisTurn($object, $value, $controller),
                'victim' => $source !== null && $this->isVictim($object->damagedBy, $value, $source),
                'struck' => $source !== null && $this->wasStruck($object->controller, $value, $source),
                'yields' => $object->definition()->isLand() && in_array($value, $this->typesFrom($object), true),
                // `creature that crewed it this turn`
                'crewer' => $source !== null && $this->didThisTurn($object, "crew of {$source->id}/{$source->incarnation}", $controller),
                // `a Vehicle crewed by CARDNAME this turn`
                'crewed_by' => $source !== null && $this->didThisTurn($source, "crew of {$object->id}/{$object->incarnation}", $controller),
                'kw' => $this->hasKeyword($object, $value),
                'flier' => $this->isCreature($object) && $this->hasKeyword($object, 'flying'),
                'changeling' => $this->isCreature($object) && Selector::cardTerm($object->definition(), $term),
                'countered' => $object->counter('+1/+1') > 0,
                'counter' => Selector::hasCounters($object->counters, $value),
                'enchanted' => array_filter($this->permanents(), fn (GameObject $o) => $o->attachedTo === $object->id && $o->definition()->isAura()) !== [],
                'equipped' => array_filter($this->attachments($object), fn (GameObject $o) => in_array('Equipment', $o->definition()->subtypes, true)) !== [],
                'wears' => $this->wears($object, (string) $value, $source),
                // Modified (rule 700.9): counters, or Equipment or an Aura its controller controls.
                'modified' => array_filter($object->counters) !== []
                    || array_filter($this->permanents($object->controller), fn (GameObject $o) => $o->attachedTo === $object->id) !== [],
                'card' => Selector::cardTerm($object->printed(), $value),
                default => match (Selector::number($term)[0] ?? null) {
                    'mv' => Selector::compare($term, $object->battlefieldManaValue()),
                    'pow' => Selector::compare($term, $this->power($object)),
                    'tou' => Selector::compare($term, $this->toughness($object)),
                    'size' => Selector::compare($term, $this->power($object) + $this->toughness($object)),
                    'bpow' => $this->isCreature($object) && Selector::compare($term, $this->basePower($object)),
                    'btou' => $this->isCreature($object) && Selector::compare($term, $this->baseToughness($object)),
                    'id' => Selector::compare($term, $object->id),
                    'seat' => Selector::compare($term, $object->controller),
                    'owner' => Selector::compare($term, $object->owner),
                    default => Selector::isOneOf($object->id, $term) || Selector::cardTerm($object->definition(), $term),
                },
            };
        });
    }

    /**
     * Whether a permanent (or, for the kinds of card, a graveyard card) is of
     * a kind of target, whoever may target it.
     *
     * @param GameObject $object
     * @param string     $kind       A kind from {@see TextParser::TARGETS}, or any selector.
     * @param int        $controller
     * @param GameObject|null $source  What `another target …` leaves out.
     *
     * @return bool
     */
    private function matchesKind(GameObject $object, string $kind, int $controller, ?GameObject $source = null): bool
    {
        return $this->selects($object, Selector::kind($kind), $controller, $source);
    }

    /**
     * Whether an object is of a type, which may be a longer description; see {@see Selector::described()}.
     *
     * @param GameObject $object
     * @param string     $type   A subtype such as `Elf`, a card type such as `Artifact`, or `{artifact&tapped}`.
     * @param GameObject $source Whose `you` and `other` it is.
     *
     * @return bool
     */
    private function isOfType(GameObject $object, string $type, GameObject $source): bool
    {
        $described = Selector::described($type);

        return $described !== null ? $this->selects($object, $described, $source->controller, $source)
            : in_array($type, $object->definition()->subtypes, true) || $object->definition()->is($type);
    }

    /** Whether something such is attached to it: `Aura`, `Legendary+Equipment`, `Equipment+` and its name, or `other+Aura` than the one that asks, or `Aura+yours`. */
    private function wears(GameObject $object, string $what, ?GameObject $source): bool
    {
        return array_filter($this->attachments($object), fn (GameObject $o) => array_diff(explode('+', $what), $o->definition()->subtypes, $o->definition()->supertypes, [$o->definition()->name], $o->id === $source?->id ? [] : ['other'], $o->controller === $source?->controller ? ['yours'] : []) === []) !== [];
    }

    /** How many of those were attached to it as it left the battlefield; see {@see foes()}. */
    private function wore(GameObject $object, string $what, ?GameObject $source): int
    {
        $worn = $this->foes($object->id, 'attached', 'now');
        $yours = array_column(array_filter($this->happened, fn (array $fact) => $fact[0] === "worn by {$object->id}" && $fact[1] === $source?->controller), 2);

        return count(array_filter($worn, function (int $id) use ($what, $source, $yours): bool {
            $is = $this->objects[$id]->definition();

            return array_diff(explode('+', $what), $is->subtypes, $is->supertypes, [$is->name], $id === $source?->id ? [] : ['other'], in_array($id, $yours, true) ? ['yours'] : []) === [];
        }));
    }

    /**
     * The zone whose objects a selector is about.
     *
     * @param array|string $selector
     *
     * @return string
     */
    private static function zoneOf(array|string $selector): string
    {
        return match (true) {
            Selector::mentions($selector, 'graveyard') => GameObject::GRAVEYARD,
            Selector::mentions($selector, 'inexile'), Selector::mentions($selector, 'suspended') => GameObject::EXILE,
            default => GameObject::BATTLEFIELD,
        };
    }

    /**
     * Whether a card fits a filter such as `nonland`, as printed.
     *
     * @param CardDefinition $card
     * @param string         $filter
     *
     * @return bool
     */
    private function matchesFilter(CardDefinition $card, string $filter): bool
    {
        return Selector::fits(Selector::cards($filter), fn (string $term) => Selector::cardTerm($card, $term));
    }

    /**
     * Whether the permanent a trigger is about (sacrificed, or put into a
     * graveyard, or a spell cast) is the kind it names: `Whenever you sacrifice a Food, …`.
     *
     * @param GameObject                    $object
     * @param string                        $kind            See {@see Selector::event()}.
     * @param DepartureCharacteristics|null $characteristics Battlefield definition/status for departure type/subtype observers; other filters still use current object state.
     * @param GameObject|null               $source          Whose `you` it is, for a longer description.
     *
     * @return bool
     */
    private function objectFits(GameObject $object, string $kind, ?DepartureCharacteristics $characteristics = null, ?GameObject $source = null): bool
    {
        if ($characteristics === null && $object->zone === GameObject::BATTLEFIELD && ($described = Selector::described($kind)) !== null) {
            return $this->selects($object, $described, $source?->controller ?? $object->controller, $source);
        }
        $card = $characteristics?->definition ?? $object->definition();
        $creature = $characteristics?->isCreature ?? $card->isCreature();
        // What has just left the battlefield, as it was there.
        $gone = $characteristics !== null && $object->zone !== GameObject::BATTLEFIELD;
        $known = $gone ? $object->lastKnownStatistics[array_key_last($object->lastKnownStatistics)] ?? [] : [];
        $left = $object->zone === GameObject::BATTLEFIELD ? [] : $object->lastKnownDamage[array_key_last($object->lastKnownDamage) ?? -1] ?? [];
        $counters = $gone ? $left['object']['counters'] ?? [] : $object->counters;
        $controller = $gone ? $left['object']['controller'] ?? $object->controller : $object->controller;

        return Selector::fits(Selector::event($kind), function (string $term) use ($object, $card, $creature, $source, $characteristics, $known, $counters, $left, $controller): bool {
            $term = $source === null ? $term : $this->countedOut($term, $source, $source->controller, asked: $object);
            [$name, $value] = explode(':', $term, 2) + [1 => ''];
            $onField = $object->zone === GameObject::BATTLEFIELD;

            return match ($name) {
                'creature' => $creature,
                'you' => $controller === $source?->controller,
                'owned' => $object->owner === $source?->controller,
                'borrowed' => $object->owner !== $controller,
                'opp' => $source !== null && $controller !== $source->controller,
                'counter' => Selector::hasCounters($counters, $value),
                'commander' => $this->isCommander($object),
                'now' => $this->wasNow($object, $value),
                'did' => $this->didThisTurn($object, $value, $source?->controller ?? $object->controller),
                'crewed_by' => $source !== null && $this->didThisTurn($source, "crew of {$object->id}/{$object->incarnation}", $source->controller),
                // `if it exploited that creature`
                'exploited' => $source !== null && array_filter($this->happened, fn (array $fact) => $fact[0] === "exploited by {$source->id}/{$source->incarnation}" && $fact[2] === $object->id) !== [],
                'card' => Selector::cardTerm($object->printed(), $value),
                'victim' => $source !== null && $this->isVictim($onField ? $object->damagedBy : $left['object']['damagedBy'] ?? [], $value, $source),
                'host' => $object->id === $source?->attachedTo,
                'kw' => $this->hasKeyword($object, $value),
                'stuck' => $onField && $this->isStuckTo($object, $value, $controller ?? $object->controller, $source),
                'vanilla' => $onField ? $this->isVanilla($object) : Selector::cardTerm($object->printed(), 'vanilla'),
                'bulky' => $creature && ($onField ? $this->toughness($object) > $this->power($object) : (int) ($known['toughness'] ?? $card->toughness) > (int) ($known['power'] ?? $card->power)),
                'square' => $creature && ($onField ? $this->toughness($object) === $this->power($object) : (int) ($known['toughness'] ?? $card->toughness) === (int) ($known['power'] ?? $card->power)),
                'grown' => $creature && $onField && $this->selects($object, $name, $object->controller, $source),
                'paired' => $onField && $this->selects($object, $term, $object->controller, $source),
                // How it is on the battlefield, or was as it left.
                'tapped', 'attacking', 'blocking', 'unblocked', 'blocked', 'enchanted', 'equipped', 'modified', 'renowned', 'goaded', 'suspected', 'facedown', 'transformed' => $onField
                    ? $this->selects($object, $name, $object->controller, $source) : in_array($name, $left['was'] ?? [], true),
                'attacks' => $source !== null && $onField && $this->selects($object, $term, $source->controller, $source),
                'wears' => $onField ? $this->isCreature($object) && $this->wears($object, (string) $value, $source) : $this->wore($object, (string) $value, $source) > 0,
                default => match (Selector::number($term)[0] ?? null) {
                    // X counts on the stack (rule 202.3e).
                    'mv' => Selector::compare($term, $characteristics?->manaValue ?? $card->cost->manaValue($this->xOnStack($object))),
                    // As printed, or as it is on the battlefield.
                    'pow' => Selector::compare($term, $onField ? $this->power($object) : (int) ($characteristics?->power ?? $known['power'] ?? $card->power)),
                    'tou' => Selector::compare($term, $onField ? $this->toughness($object) : (int) ($characteristics?->toughness ?? $known['toughness'] ?? $card->toughness)),
                    'bpow' => Selector::compare($term, $onField ? $this->basePower($object) : (int) $card->power),
                    'btou' => Selector::compare($term, $onField ? $this->baseToughness($object) : (int) $card->toughness),
                    'size' => Selector::compare($term, $onField ? $this->power($object) + $this->toughness($object) : (int) $card->power + (int) $card->toughness),
                    'id' => Selector::compare($term, $object->id),
                    'seat' => Selector::compare($term, $object->controller),
                    'owner' => Selector::compare($term, $object->owner),
                    default => Selector::isOneOf($object->id, $term) || Selector::cardTerm($card, $term),
                },
            };
        });
    }

    /**
     * Whether something was dealt damage this turn by a source (`self`), by what that is attached to (`host`),
     * by one an effect was about (`=ID`), or by any its controller has (`you`).
     *
     * @param int[] $by
     */
    private function isVictim(array $by, string $of, GameObject $source): bool
    {
        return match (true) {
            $of === 'self' => in_array($source->id, $by, true),
            $of[0] === '=' => in_array((int) substr($of, 1), $by, true),
            $of === 'host' => $source->attachedTo !== null && in_array($source->attachedTo, $by, true),
            // `you`, or `you+Spider` for one of a kind.
            default => array_filter($by, fn (int $id) => ($this->objects[$id] ?? null)?->controller === $source->controller
                && ($of === 'you' || $this->isOfType($this->objects[$id], substr($of, 4), $source))) !== [],
        };
    }

    /** Whether a player was dealt combat damage this turn by an object (`self`), or by as many of a kind as `3+Pirate` says. */
    private function wasStruck(int $seat, string $by, GameObject $source): bool
    {
        $by === 'self' || [$least, $type] = explode('+', $by);
        $hitters = array_filter($this->happened, fn (array $fact) => $fact[0] === "hitter of {$seat}" && str_contains((string) $fact[3], 'c')
            && ($by === 'self' ? $fact[2] === $source->id : $this->isOfType($this->objects[$fact[2]], $type, $source)));

        return count(array_unique(array_column($hitters, 2))) >= (int) ($least ?? 1);
    }

    /**
     * Whether one an effect was told about is what a condition says, as it is
     * now, or as it was when that one left the battlefield.
     *
     * @param string     $one    `o:ID` or `o:ID:INCARNATION`.
     * @param string     $kind   A selector in braces.
     * @param GameObject $source
     *
     * @return bool
     */
    private function wasOrIs(string $one, string $kind, GameObject $source): bool
    {
        [, $id, $incarnation] = explode(':', $one) + [2 => null];
        $object = $this->objects[(int) $id] ?? null;
        $known = $incarnation === null ? null : ($object?->lastKnownStatistics[(int) $incarnation] ?? null);
        if ($object === null || $known === null || $object->zone === GameObject::BATTLEFIELD) {
            return $object !== null && $this->objectFits($object, $kind, null, $source);
        }
        $was = GameObject::fromArray($object->lastKnownDamage[(int) $incarnation]['object']);

        return $this->objectFits($object, $kind, new DepartureCharacteristics($was->definition(), $was->definition()->isCreature(), $known['power'], $known['toughness'], $was->battlefieldManaValue()), $source);
    }

    /** The X a spell on the stack was cast with. */
    private function xOnStack(GameObject $object): int
    {
        $x = 0;
        foreach ($this->stack as $item) {
            if (($item['object'] ?? null) === $object->id) {
                $x = (int) ($item['x'] ?? 0);
            }
        }

        return $x;
    }

    /** Whether a permanent has no abilities: neither text of its own nor a keyword it was given. */
    private function isVanilla(GameObject $object): bool
    {
        return Selector::cardTerm($object->definition(), 'vanilla') && preg_grep('/^(?:protection|ward|toxic|hexproof|\w+cycling|tapping) /', $words = $this->keywords($object)) === []
            && array_intersect($words, CardDefinition::KEYWORDS) === [];
    }

    /** Whether something is attached to a `creature` or a `permanent`, `+you` for one that player controls. */
    private function isStuckTo(GameObject $object, string $what, int $controller, ?GameObject $source): bool
    {
        // `Curses attached to you`, `a Curse attached to enchanted player`
        if ($what === 'you' || $what === 'worn') {
            return $object->enchantedPlayer !== null && $object->enchantedPlayer === ($what === 'you' ? $controller : $source?->enchantedPlayer);
        }
        [$kind, $whose] = explode('+', $what) + [1 => ''];
        $host = $object->attachedTo === null ? null : ($this->objects[$object->attachedTo] ?? null);

        return $host !== null && $host->zone === GameObject::BATTLEFIELD && ($kind === 'permanent' || $this->isCreature($host)) && ($whose === '' || $host->controller === $controller);
    }
}
