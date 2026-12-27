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

namespace MTGPocket\Game\Layers;

use MTGPocket\Game\GameObject;

/**
 * Immutable, copy-on-write snapshot of a game object's evaluated
 * characteristics across CR 613 Layers 1–7.
 *
 * @since 0.9.0
 */
final class ObjectCharacteristics
{
    /** Basic land subtypes mapped to their intrinsic mana abilities (CR 305.6). */
    public const array BASIC_LAND_MANA = [
        'Plains' => '{T}: Add {W}.',
        'Island' => '{T}: Add {U}.',
        'Swamp' => '{T}: Add {B}.',
        'Mountain' => '{T}: Add {R}.',
        'Forest' => '{T}: Add {G}.',
    ];

    /**
     * @param int                $objectId
     * @param string             $name
     * @param int                $controller
     * @param list<string>       $supertypes
     * @param list<string>       $types
     * @param list<string>       $subtypes
     * @param list<string>       $colors
     * @param list<string>       $keywords
     * @param list<string>       $abilities
     * @param bool               $lostAllAbilities
     * @param int|null           $power
     * @param int|null           $toughness
     * @param array<string, int> $counters
     * @param list<string>       $manaAbilities
     * @param int|null           $attachedTo
     * @param int                $manaValue
     * @param string             $zone
     */
    public function __construct(
        public readonly int $objectId,
        public readonly string $name,
        public readonly int $controller,
        public readonly array $supertypes = [],
        public readonly array $types = [],
        public readonly array $subtypes = [],
        public readonly array $colors = [],
        public readonly array $keywords = [],
        public readonly array $abilities = [],
        public readonly bool $lostAllAbilities = false,
        public readonly ?int $power = null,
        public readonly ?int $toughness = null,
        public readonly array $counters = [],
        public readonly array $manaAbilities = [],
        public readonly ?int $attachedTo = null,
        public readonly int $manaValue = 0,
        public readonly string $zone = GameObject::BATTLEFIELD,
    ) {
    }

    /**
     * Builds an initial Layer-0 characteristics snapshot from a {@see GameObject}'s
     * copiable printed/face-down/merged values.
     *
     * @param GameObject $object
     *
     * @return self
     */
    public static function fromGameObject(GameObject $object): self
    {
        $card = $object->copiable();
        $manaAbilities = [];
        if ($card->manaAbility !== null) {
            foreach ($card->manaAbility['colors'] as $color) {
                $manaAbilities[] = "{T}: Add {{$color}}.";
            }
        }
        $abilities = array_values(array_filter(
            array_map('trim', explode("\n", $card->text)),
            static fn (string $line): bool => $line !== ''
        ));

        return new self(
            objectId: $object->id,
            name: $card->name,
            controller: $object->controller,
            supertypes: array_values($card->supertypes),
            types: array_values($card->types),
            subtypes: array_values($card->subtypes),
            colors: array_values($card->colors),
            keywords: array_values($card->keywords),
            abilities: $abilities,
            lostAllAbilities: false,
            power: $card->power,
            toughness: $card->toughness,
            counters: $object->counters,
            manaAbilities: array_values(array_unique($manaAbilities)),
            attachedTo: $object->attachedTo,
            manaValue: $card->cost->manaValue(),
            zone: $object->zone,
        );
    }

    public function isType(string $type): bool
    {
        return in_array($type, $this->types, true);
    }

    public function isCreature(): bool
    {
        return $this->isType('Creature');
    }

    public function isLand(): bool
    {
        return $this->isType('Land');
    }

    public function isEnchantment(): bool
    {
        return $this->isType('Enchantment');
    }

    public function isArtifact(): bool
    {
        return $this->isType('Artifact');
    }

    public function isBasicLand(): bool
    {
        return $this->isLand() && $this->hasSupertype('Basic');
    }

    public function isNonbasicLand(): bool
    {
        return $this->isLand() && ! $this->hasSupertype('Basic');
    }

    public function hasSupertype(string $supertype): bool
    {
        return in_array($supertype, $this->supertypes, true);
    }

    public function hasSubtype(string $subtype): bool
    {
        return in_array($subtype, $this->subtypes, true);
    }

    public function hasColor(string $color): bool
    {
        return in_array($color, $this->colors, true);
    }

    public function hasKeyword(string $keyword): bool
    {
        return in_array($keyword, $this->keywords, true);
    }

    public function hasAbility(string $ability): bool
    {
        return in_array($ability, $this->abilities, true);
    }

    public function counter(string $kind): int
    {
        return $this->counters[$kind] ?? 0;
    }

    /**
     * Returns a copy with selected properties replaced.
     *
     * @param array<string, mixed> $overrides
     *
     * @return self
     */
    private function copyWith(array $overrides): self
    {
        return new self(
            objectId: $overrides['objectId'] ?? $this->objectId,
            name: $overrides['name'] ?? $this->name,
            controller: $overrides['controller'] ?? $this->controller,
            supertypes: $overrides['supertypes'] ?? $this->supertypes,
            types: $overrides['types'] ?? $this->types,
            subtypes: $overrides['subtypes'] ?? $this->subtypes,
            colors: $overrides['colors'] ?? $this->colors,
            keywords: $overrides['keywords'] ?? $this->keywords,
            abilities: $overrides['abilities'] ?? $this->abilities,
            lostAllAbilities: $overrides['lostAllAbilities'] ?? $this->lostAllAbilities,
            power: array_key_exists('power', $overrides) ? $overrides['power'] : $this->power,
            toughness: array_key_exists('toughness', $overrides) ? $overrides['toughness'] : $this->toughness,
            counters: $overrides['counters'] ?? $this->counters,
            manaAbilities: $overrides['manaAbilities'] ?? $this->manaAbilities,
            attachedTo: array_key_exists('attachedTo', $overrides) ? $overrides['attachedTo'] : $this->attachedTo,
            manaValue: $overrides['manaValue'] ?? $this->manaValue,
            zone: $overrides['zone'] ?? $this->zone,
        );
    }

    public function withName(string $name): self
    {
        return $this->copyWith(['name' => $name]);
    }

    public function withController(int $controller): self
    {
        return $this->copyWith(['controller' => $controller]);
    }

    /**
     * @param list<string> $types
     */
    public function withTypes(array $types): self
    {
        return $this->copyWith(['types' => array_values(array_unique($types))]);
    }

    /**
     * @param list<string> $types
     */
    public function withAddedTypes(array $types): self
    {
        return $this->copyWith(['types' => array_values(array_unique([...$this->types, ...$types]))]);
    }

    /**
     * @param list<string> $supertypes
     */
    public function withSupertypes(array $supertypes): self
    {
        return $this->copyWith(['supertypes' => array_values(array_unique($supertypes))]);
    }

    /**
     * @param list<string> $subtypes
     */
    public function withSubtypes(array $subtypes): self
    {
        return $this->copyWith(['subtypes' => array_values(array_unique($subtypes))]);
    }

    /**
     * @param list<string> $subtypes
     */
    public function withAddedSubtypes(array $subtypes): self
    {
        return $this->copyWith(['subtypes' => array_values(array_unique([...$this->subtypes, ...$subtypes]))]);
    }

    /**
     * Sets or adds basic land subtype(s) per CR 305.7:
     * - When `$retainExisting` is false (e.g. Blood Moon, Magus of the Moon),
     *   existing land subtypes are replaced, all abilities generated from rules
     *   text are lost (`lostAllAbilities = true`), and only the intrinsic mana
     *   abilities of the new basic land types remain.
     * - When `$retainExisting` is true (e.g. Urborg, Dryad of the Ilysian Grove),
     *   the basic land subtypes and their intrinsic mana abilities are added
     *   while existing subtypes and abilities are kept.
     *
     * @param list<string> $basicLandTypes
     * @param bool         $retainExisting
     *
     * @return self
     */
    public function withBasicLandTypes(array $basicLandTypes, bool $retainExisting = false): self
    {
        $intrinsicMana = [];
        foreach ($basicLandTypes as $landType) {
            if (isset(self::BASIC_LAND_MANA[$landType])) {
                $intrinsicMana[] = self::BASIC_LAND_MANA[$landType];
            }
        }

        if ($retainExisting) {
            return $this->copyWith([
                'subtypes' => array_values(array_unique([...$this->subtypes, ...$basicLandTypes])),
                'manaAbilities' => array_values(array_unique([...$this->manaAbilities, ...$intrinsicMana])),
            ]);
        }

        $nonLandSubtypes = array_values(array_filter(
            $this->subtypes,
            static fn (string $sub): bool => ! isset(self::BASIC_LAND_MANA[$sub])
                && ! in_array($sub, ['Gate', 'Desert', 'Cave', 'Town', 'Sphere', 'Locus', 'Lair', "Urza's", 'Mine', 'Tower', 'Power-Plant', 'Planet'], true)
        ));

        return $this->copyWith([
            'subtypes' => array_values(array_unique([...$nonLandSubtypes, ...$basicLandTypes])),
            'keywords' => [],
            'abilities' => [],
            'lostAllAbilities' => true,
            'manaAbilities' => array_values(array_unique($intrinsicMana)),
        ]);
    }

    /**
     * @param list<string> $colors
     */
    public function withColors(array $colors): self
    {
        return $this->copyWith(['colors' => array_values(array_unique($colors))]);
    }

    /**
     * @param list<string> $colors
     */
    public function withAddedColors(array $colors): self
    {
        return $this->copyWith(['colors' => array_values(array_unique([...$this->colors, ...$colors]))]);
    }

    /**
     * @param list<string> $keywords
     */
    public function withAddedKeywords(array $keywords): self
    {
        return $this->copyWith(['keywords' => array_values(array_unique([...$this->keywords, ...$keywords]))]);
    }

    /**
     * @param list<string> $keywords
     */
    public function withRemovedKeywords(array $keywords): self
    {
        return $this->copyWith(['keywords' => array_values(array_diff($this->keywords, $keywords))]);
    }

    /**
     * @param list<string> $abilities
     */
    public function withAddedAbilities(array $abilities): self
    {
        return $this->copyWith(['abilities' => array_values(array_unique([...$this->abilities, ...$abilities]))]);
    }

    /**
     * Removes all abilities (Layer 6, e.g. Humility, Dress Down).
     *
     * @param bool $keepManaAbilities True for Blood Sun ("loses all abilities except mana abilities").
     *
     * @return self
     */
    public function withLostAllAbilities(bool $keepManaAbilities = false): self
    {
        return $this->copyWith([
            'keywords' => [],
            'abilities' => [],
            'lostAllAbilities' => true,
            'manaAbilities' => $keepManaAbilities ? $this->manaAbilities : [],
        ]);
    }

    public function withPowerToughness(?int $power, ?int $toughness): self
    {
        return $this->copyWith(['power' => $power, 'toughness' => $toughness]);
    }

    public function withModifiedPowerToughness(int $deltaPower, int $deltaToughness): self
    {
        if ($this->power === null && $this->toughness === null) {
            return $this;
        }

        return $this->copyWith([
            'power' => ($this->power ?? 0) + $deltaPower,
            'toughness' => ($this->toughness ?? 0) + $deltaToughness,
        ]);
    }

    public function withSwitchedPowerToughness(): self
    {
        if ($this->power === null && $this->toughness === null) {
            return $this;
        }

        return $this->copyWith([
            'power' => $this->toughness,
            'toughness' => $this->power,
        ]);
    }

    /**
     * @param array<string, int> $counters
     */
    public function withCounters(array $counters): self
    {
        return $this->copyWith(['counters' => $counters]);
    }

    /**
     * @param list<string> $manaAbilities
     */
    public function withManaAbilities(array $manaAbilities): self
    {
        return $this->copyWith(['manaAbilities' => array_values(array_unique($manaAbilities))]);
    }

    public function withAttachedTo(?int $attachedTo): self
    {
        return $this->copyWith(['attachedTo' => $attachedTo]);
    }

    /**
     * Structural equality check across all evaluated fields.
     *
     * @param self $other
     *
     * @return bool
     */
    public function equals(self $other): bool
    {
        return $this->objectId === $other->objectId
            && $this->name === $other->name
            && $this->controller === $other->controller
            && $this->supertypes === $other->supertypes
            && $this->types === $other->types
            && $this->subtypes === $other->subtypes
            && $this->colors === $other->colors
            && $this->keywords === $other->keywords
            && $this->abilities === $other->abilities
            && $this->lostAllAbilities === $other->lostAllAbilities
            && $this->power === $other->power
            && $this->toughness === $other->toughness
            && $this->counters === $other->counters
            && $this->manaAbilities === $other->manaAbilities
            && $this->attachedTo === $other->attachedTo
            && $this->manaValue === $other->manaValue
            && $this->zone === $other->zone;
    }
}
