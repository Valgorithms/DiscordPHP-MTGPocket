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

use MTGPocket\Game\Game;

/**
 * Translates active continuous effects on a live {@see Game} instance into
 * typed {@see ContinuousEffect}s and evaluates the battlefield strictly through
 * the CR 613 {@see LayerEngine} using {@see Game::objectTimestamp()}.
 *
 * @since 0.9.0
 */
final class GameLayerBridge
{
    /** Keyword counters (CR 122.1b) applied in Layer 6. */
    private const array KEYWORD_COUNTERS = [
        'flying', 'first strike', 'double strike', 'deathtouch', 'decayed',
        'exalted', 'haste', 'hexproof', 'indestructible', 'lifelink', 'menace',
        'reach', 'shadow', 'trample', 'vigilance',
    ];

    /**
     * Fast check for whether any battlefield permanent introduces a CR 613
     * cross-layer or same-layer dependency (Blood Moon, Urborg, Magus of the
     * Moon, Dryad of the Ilysian Grove, Opalescence, Painter's Servant,
     * Humility, Dress Down).
     */
    public static function hasLayerDependencyCard(Game $game): bool
    {
        foreach ($game->battlefield as $id) {
            $object = $game->objects[$id] ?? null;
            if ($object === null) {
                continue;
            }
            $card = $object->copiable();
            $name = $card->name;
            if (in_array($name, [
                'Blood Moon',
                'Magus of the Moon',
                'Urborg, Tomb of Yawgmoth',
                'Dryad of the Ilysian Grove',
                'Opalescence',
                "Painter's Servant",
                'Humility',
                'Dress Down',
            ], true)) {
                return true;
            }
            $text = strtolower($card->text);
            if (str_contains($text, 'nonbasic lands are mountains')
                || str_contains($text, 'each land is a swamp in addition to its other land types')
                || str_contains($text, 'lands you control are every basic land type in addition to their other types')
                || str_contains($text, 'each other non-aura enchantment is a creature')
                || str_contains($text, 'all creatures lose all abilities and have base power and toughness 1/1')
                || str_contains($text, 'creatures lose all abilities')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluates every permanent on `$game->battlefield` through {@see LayerEngine}.
     *
     * @param Game $game
     *
     * @return array<int, ObjectCharacteristics>
     */
    public static function evaluate(Game $game): array
    {
        $objects = [];
        foreach ($game->battlefield as $id) {
            if (isset($game->objects[$id])) {
                $objects[$id] = LayerEngine::fromGameObject($game->objects[$id]);
            }
        }

        $effects = self::collectEffects($game, $objects);

        return (new LayerEngine())->evaluate($objects, $effects);
    }

    /**
     * Extracts active continuous effects from live {@see Game} battlefield
     * permanents and temporary `untilEndOfTurn` / `controls` records.
     *
     * @param Game                              $game
     * @param array<int, ObjectCharacteristics> $objects
     *
     * @return list<ContinuousEffect>
     */
    private static function collectEffects(Game $game, array $objects): array
    {
        $effects = [];

        foreach ($game->battlefield as $id) {
            $object = $game->objects[$id] ?? null;
            if ($object === null) {
                continue;
            }
            $ts = $game->objectTimestamp($id);
            $card = $object->copiable();
            $name = $card->name;
            $text = strtolower($card->text);

            // Layer 2: Control-changing effects on this permanent ($object->controls & control Auras).
            foreach ($object->controls as $index => $control) {
                $controlSeat = (int) $control['seat'];
                $effects[] = new ContinuousEffect(
                    id: "control-{$id}-{$index}",
                    sourceId: (int) ($control['by'] ?? 0),
                    layer: Layer::Control,
                    timestamp: $ts + $index + 1,
                    duration: (string) ($control['until'] ?? 'permanent'),
                    isCda: false,
                    apply: static function (array $state) use ($id, $controlSeat): array {
                        if (isset($state[$id])) {
                            $state[$id] = $state[$id]->withController($controlSeat);
                        }

                        return $state;
                    },
                    fromStaticAbility: ($control['until'] ?? '') === 'aura',
                );
            }
            if (($card->aura['control'] ?? false) && $object->attachedTo !== null && isset($objects[$object->attachedTo])) {
                $hostId = $object->attachedTo;
                $effects[] = new ContinuousEffect(
                    id: "aura-control-{$id}",
                    sourceId: $id,
                    layer: Layer::Control,
                    timestamp: $ts,
                    duration: 'while_attached',
                    isCda: false,
                    apply: static function (array $state) use ($id, $hostId): array {
                        if (isset($state[$id], $state[$hostId])) {
                            $state[$hostId] = $state[$hostId]->withController($state[$id]->controller);
                        }

                        return $state;
                    },
                    fromStaticAbility: true,
                    abilityGroupId: "aura-control-{$id}",
                );
            }

            // Canonical Modern / Legacy CR 613 static effects:
            if ($name === 'Blood Moon' || $name === 'Magus of the Moon' || str_contains($text, 'nonbasic lands are mountains')) {
                $group = "blood-moon-{$id}";
                $effects[] = new ContinuousEffect(
                    id: "{$group}-l4",
                    sourceId: $id,
                    layer: Layer::Type,
                    timestamp: $ts,
                    duration: 'static',
                    isCda: false,
                    apply: static function (array $state): array {
                        foreach ($state as $oid => $obj) {
                            if ($obj->isNonbasicLand()) {
                                $state[$oid] = $obj->withBasicLandTypes(['Mountain'], retainExisting: false);
                            }
                        }

                        return $state;
                    },
                    fromStaticAbility: true,
                    abilityGroupId: $group,
                    affectedObjects: static fn (array $state): array => array_keys(array_filter(
                        $state,
                        static fn (ObjectCharacteristics $obj): bool => $obj->isNonbasicLand()
                    )),
                );
            }

            if ($name === 'Urborg, Tomb of Yawgmoth' || str_contains($text, 'each land is a swamp in addition to its other land types')) {
                $group = "urborg-{$id}";
                $effects[] = new ContinuousEffect(
                    id: "{$group}-l4",
                    sourceId: $id,
                    layer: Layer::Type,
                    timestamp: $ts,
                    duration: 'static',
                    isCda: false,
                    apply: static function (array $state): array {
                        foreach ($state as $oid => $obj) {
                            if ($obj->isLand()) {
                                $state[$oid] = $obj->withBasicLandTypes(['Swamp'], retainExisting: true);
                            }
                        }

                        return $state;
                    },
                    fromStaticAbility: true,
                    abilityGroupId: $group,
                    affectedObjects: static fn (array $state): array => array_keys(array_filter(
                        $state,
                        static fn (ObjectCharacteristics $obj): bool => $obj->isLand()
                    )),
                );
            }

            if ($name === 'Dryad of the Ilysian Grove' || str_contains($text, 'lands you control are every basic land type in addition to their other types')) {
                $group = "dryad-{$id}";
                $effects[] = new ContinuousEffect(
                    id: "{$group}-l4",
                    sourceId: $id,
                    layer: Layer::Type,
                    timestamp: $ts,
                    duration: 'static',
                    isCda: false,
                    apply: static function (array $state) use ($id): array {
                        $ownerSeat = $state[$id]->controller;
                        foreach ($state as $oid => $obj) {
                            if ($obj->isLand() && $obj->controller === $ownerSeat) {
                                $state[$oid] = $obj->withBasicLandTypes(['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'], retainExisting: true);
                            }
                        }

                        return $state;
                    },
                    fromStaticAbility: true,
                    abilityGroupId: $group,
                    affectedObjects: static fn (array $state): array => array_keys(array_filter(
                        $state,
                        static fn (ObjectCharacteristics $obj): bool => $obj->isLand() && $obj->controller === $state[$id]->controller
                    )),
                );
            }

            if ($name === 'Opalescence' || str_contains($text, 'each other non-aura enchantment is a creature')) {
                $group = "opalescence-{$id}";
                $selector = static fn (ObjectCharacteristics $obj): bool => $obj->objectId !== $id
                    && $obj->isEnchantment()
                    && ! $obj->hasSubtype('Aura');
                $effects[] = new ContinuousEffect(
                    id: "{$group}-l4",
                    sourceId: $id,
                    layer: Layer::Type,
                    timestamp: $ts,
                    duration: 'static',
                    isCda: false,
                    apply: static function (array $state) use ($selector): array {
                        foreach ($state as $oid => $obj) {
                            if ($selector($obj)) {
                                $state[$oid] = $obj->withAddedTypes(['Creature']);
                            }
                        }

                        return $state;
                    },
                    fromStaticAbility: true,
                    abilityGroupId: $group,
                    affectedObjects: static fn (array $state): array => array_keys(array_filter($state, $selector)),
                );
                $effects[] = new ContinuousEffect(
                    id: "{$group}-l7b",
                    sourceId: $id,
                    layer: Layer::PtSet,
                    timestamp: $ts,
                    duration: 'static',
                    isCda: false,
                    apply: static function (array $state) use ($selector): array {
                        foreach ($state as $oid => $obj) {
                            if ($selector($obj)) {
                                $state[$oid] = $obj->withPowerToughness($obj->manaValue, $obj->manaValue);
                            }
                        }

                        return $state;
                    },
                    fromStaticAbility: true,
                    abilityGroupId: $group,
                    affectedObjects: static fn (array $state): array => array_keys(array_filter($state, $selector)),
                );
            }

            if ($name === "Painter's Servant" && $object->chosen !== null) {
                $colorLetter = self::colorLetter($object->chosen);
                if ($colorLetter !== null) {
                    $group = "painters-servant-{$id}";
                    $effects[] = new ContinuousEffect(
                        id: "{$group}-l5",
                        sourceId: $id,
                        layer: Layer::Color,
                        timestamp: $ts,
                        duration: 'static',
                        isCda: false,
                        apply: static function (array $state) use ($colorLetter): array {
                            foreach ($state as $oid => $obj) {
                                $state[$oid] = $obj->withAddedColors([$colorLetter]);
                            }

                            return $state;
                        },
                        fromStaticAbility: true,
                        abilityGroupId: $group,
                        affectedObjects: static fn (array $state): array => array_keys($state),
                    );
                }
            }

            if ($name === 'Humility' || str_contains($text, 'all creatures lose all abilities and have base power and toughness 1/1')) {
                $group = "humility-{$id}";
                $effects[] = new ContinuousEffect(
                    id: "{$group}-l6",
                    sourceId: $id,
                    layer: Layer::Ability,
                    timestamp: $ts,
                    duration: 'static',
                    isCda: false,
                    apply: static function (array $state): array {
                        foreach ($state as $oid => $obj) {
                            if ($obj->isCreature()) {
                                $state[$oid] = $obj->withLostAllAbilities();
                            }
                        }

                        return $state;
                    },
                    fromStaticAbility: true,
                    abilityGroupId: $group,
                    affectedObjects: static fn (array $state): array => array_keys(array_filter(
                        $state,
                        static fn (ObjectCharacteristics $obj): bool => $obj->isCreature()
                    )),
                );
                $effects[] = new ContinuousEffect(
                    id: "{$group}-l7b",
                    sourceId: $id,
                    layer: Layer::PtSet,
                    timestamp: $ts,
                    duration: 'static',
                    isCda: false,
                    apply: static function (array $state): array {
                        foreach ($state as $oid => $obj) {
                            if ($obj->isCreature()) {
                                $state[$oid] = $obj->withPowerToughness(1, 1);
                            }
                        }

                        return $state;
                    },
                    fromStaticAbility: true,
                    abilityGroupId: $group,
                    affectedObjects: static fn (array $state): array => array_keys(array_filter(
                        $state,
                        static fn (ObjectCharacteristics $obj): bool => $obj->isCreature()
                    )),
                );
            } elseif ($name === 'Dress Down' || str_contains($text, 'creatures lose all abilities')) {
                $group = "dress-down-{$id}";
                $effects[] = new ContinuousEffect(
                    id: "{$group}-l6",
                    sourceId: $id,
                    layer: Layer::Ability,
                    timestamp: $ts,
                    duration: 'static',
                    isCda: false,
                    apply: static function (array $state): array {
                        foreach ($state as $oid => $obj) {
                            if ($obj->isCreature()) {
                                $state[$oid] = $obj->withLostAllAbilities();
                            }
                        }

                        return $state;
                    },
                    fromStaticAbility: true,
                    abilityGroupId: $group,
                    affectedObjects: static fn (array $state): array => array_keys(array_filter(
                        $state,
                        static fn (ObjectCharacteristics $obj): bool => $obj->isCreature()
                    )),
                );
            }

            // Layer 6: Keyword counters on this permanent (CR 122.1b).
            $kwCounters = array_values(array_intersect(array_keys(array_filter($object->counters)), self::KEYWORD_COUNTERS));
            if ($kwCounters !== []) {
                $effects[] = new ContinuousEffect(
                    id: "kw-counters-{$id}",
                    sourceId: 0,
                    layer: Layer::Ability,
                    timestamp: $ts,
                    duration: 'static',
                    isCda: false,
                    apply: static function (array $state) use ($id, $kwCounters): array {
                        if (isset($state[$id])) {
                            $state[$id] = $state[$id]->withAddedKeywords($kwCounters);
                        }

                        return $state;
                    },
                    fromStaticAbility: false,
                );
            }

            // Layer 6 + 7c: Simple static anthems (`Creatures you control get +P/+T and have ...`).
            foreach ($card->anthem as $idx => $anthem) {
                $powerDelta = (int) ($anthem['power'] ?? 0);
                $toughDelta = (int) ($anthem['toughness'] ?? 0);
                $keywords = array_values(array_filter(
                    (array) ($anthem['keywords'] ?? []),
                    static fn (string $kw): bool => ! str_contains($kw, ':') && ! str_starts_with($kw, '{')
                ));
                $other = (bool) ($anthem['other'] ?? false);
                $withKw = isset($anthem['withKeyword']) ? (string) $anthem['withKeyword'] : null;
                $subtype = isset($anthem['subtype']) && ! str_starts_with((string) $anthem['subtype'], '{') ? (string) $anthem['subtype'] : null;

                $matches = static function (ObjectCharacteristics $obj, int $ctrl) use ($id, $other, $withKw, $subtype): bool {
                    if ($obj->controller !== $ctrl || ! $obj->isCreature()) {
                        return false;
                    }
                    if ($other && $obj->objectId === $id) {
                        return false;
                    }
                    if ($withKw !== null && ! $obj->hasKeyword($withKw)) {
                        return false;
                    }
                    if ($subtype !== null && ! $obj->hasSubtype($subtype) && ! $obj->hasKeyword('changeling')) {
                        return false;
                    }

                    return true;
                };

                if ($keywords !== []) {
                    $effects[] = new ContinuousEffect(
                        id: "anthem-kw-{$id}-{$idx}",
                        sourceId: $id,
                        layer: Layer::Ability,
                        timestamp: $ts,
                        duration: 'static',
                        isCda: false,
                        apply: static function (array $state) use ($id, $keywords, $matches): array {
                            $ctrl = $state[$id]->controller;
                            foreach ($state as $oid => $obj) {
                                if ($matches($obj, $ctrl)) {
                                    $state[$oid] = $obj->withAddedKeywords($keywords);
                                }
                            }

                            return $state;
                        },
                        fromStaticAbility: true,
                        abilityGroupId: "anthem-{$id}-{$idx}",
                    );
                }
                if ($powerDelta !== 0 || $toughDelta !== 0) {
                    $effects[] = new ContinuousEffect(
                        id: "anthem-pt-{$id}-{$idx}",
                        sourceId: $id,
                        layer: Layer::PtModify,
                        timestamp: $ts,
                        duration: 'static',
                        isCda: false,
                        apply: static function (array $state) use ($id, $powerDelta, $toughDelta, $matches): array {
                            $ctrl = $state[$id]->controller;
                            foreach ($state as $oid => $obj) {
                                if ($matches($obj, $ctrl)) {
                                    $state[$oid] = $obj->withModifiedPowerToughness($powerDelta, $toughDelta);
                                }
                            }

                            return $state;
                        },
                        fromStaticAbility: true,
                        abilityGroupId: "anthem-{$id}-{$idx}",
                    );
                }
            }

            // Layer 7b: Aura base P/T setting effects (`Enchanted creature has base power and toughness N/M`).
            if (isset($card->aura['base']) && $object->attachedTo !== null && isset($objects[$object->attachedTo])) {
                $hostId = $object->attachedTo;
                [$auraP, $auraT] = $card->aura['base'];
                $effects[] = new ContinuousEffect(
                    id: "aura-base-{$id}",
                    sourceId: $id,
                    layer: Layer::PtSet,
                    timestamp: $ts,
                    duration: 'while_attached',
                    isCda: false,
                    apply: static function (array $state) use ($hostId, $auraP, $auraT): array {
                        if (isset($state[$hostId])) {
                            $state[$hostId] = $state[$hostId]->withPowerToughness(
                                $auraP !== null ? (int) $auraP : $state[$hostId]->power,
                                $auraT !== null ? (int) $auraT : $state[$hostId]->toughness,
                            );
                        }

                        return $state;
                    },
                    fromStaticAbility: true,
                    abilityGroupId: "aura-base-{$id}",
                );
            }

            // Layer 6 / 7b / 7c / 7d: Temporary `untilEndOfTurn` effects on this permanent.
            foreach ($object->untilEndOfTurn as $uIdx => $uot) {
                $uotTs = (int) ($uot['ts'] ?? ($ts + 1000 + $uIdx));
                if (isset($uot['base'])) {
                    $bp = $uot['base'][0] ?? null;
                    $bt = $uot['base'][1] ?? null;
                    $effects[] = new ContinuousEffect(
                        id: "uot-base-{$id}-{$uIdx}",
                        sourceId: 0,
                        layer: Layer::PtSet,
                        timestamp: $uotTs,
                        duration: 'until_end_of_turn',
                        isCda: false,
                        apply: static function (array $state) use ($id, $bp, $bt): array {
                            if (isset($state[$id])) {
                                $state[$id] = $state[$id]->withPowerToughness(
                                    $bp !== null ? (int) $bp : $state[$id]->power,
                                    $bt !== null ? (int) $bt : $state[$id]->toughness,
                                );
                            }

                            return $state;
                        },
                        fromStaticAbility: false,
                    );
                }
                $dp = (int) ($uot['power'] ?? 0);
                $dt = (int) ($uot['toughness'] ?? 0);
                if ($dp !== 0 || $dt !== 0) {
                    $effects[] = new ContinuousEffect(
                        id: "uot-pt-{$id}-{$uIdx}",
                        sourceId: 0,
                        layer: Layer::PtModify,
                        timestamp: $uotTs,
                        duration: 'until_end_of_turn',
                        isCda: false,
                        apply: static function (array $state) use ($id, $dp, $dt): array {
                            if (isset($state[$id])) {
                                $state[$id] = $state[$id]->withModifiedPowerToughness($dp, $dt);
                            }

                            return $state;
                        },
                        fromStaticAbility: false,
                    );
                }
                if (in_array(Game::SWITCHED, (array) ($uot['keywords'] ?? []), true)) {
                    $effects[] = new ContinuousEffect(
                        id: "uot-switch-{$id}-{$uIdx}",
                        sourceId: 0,
                        layer: Layer::PtSwitch,
                        timestamp: $uotTs,
                        duration: 'until_end_of_turn',
                        isCda: false,
                        apply: static function (array $state) use ($id): array {
                            if (isset($state[$id])) {
                                $state[$id] = $state[$id]->withSwitchedPowerToughness();
                            }

                            return $state;
                        },
                        fromStaticAbility: false,
                    );
                }
            }
        }

        return $effects;
    }

    private static function colorLetter(string $color): ?string
    {
        return match (strtolower(trim($color))) {
            'w', 'white' => 'W',
            'u', 'blue' => 'U',
            'b', 'black' => 'B',
            'r', 'red' => 'R',
            'g', 'green' => 'G',
            default => null,
        };
    }
}
