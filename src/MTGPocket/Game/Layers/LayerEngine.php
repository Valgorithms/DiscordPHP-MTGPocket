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
 * Pure CR 613 continuous-effect evaluation pipeline.
 *
 * Evaluates all active {@see ContinuousEffect}s strictly in CR 613.1 / 613.4
 * layer order (1 -> 2 -> 3 -> 4 -> 5 -> 6 -> 7a -> 7b -> 7c -> 7d), honoring:
 * - CR 613.3: Characteristic-defining abilities apply first within their layer.
 * - CR 613.4c: P/T-modifying counters apply in Layer 7c.
 * - CR 613.6: An effect that started applying in an earlier layer continues
 *   applying in later layers even if its source loses abilities in Layer 6.
 * - CR 613.7: Independent effects in the same layer apply in timestamp order.
 * - CR 613.8: Layer-scoped dependency resolution with loop fallback to
 *   timestamp order (CR 613.8b).
 *
 * @since 0.9.0
 */
final class LayerEngine
{
    /**
     * Adapter converting a {@see GameObject} into its Layer-0
     * {@see ObjectCharacteristics} snapshot for Wave 2 integration with Game.
     *
     * @param GameObject $object
     *
     * @return ObjectCharacteristics
     */
    public static function fromGameObject(GameObject $object): ObjectCharacteristics
    {
        return ObjectCharacteristics::fromGameObject($object);
    }

    /**
     * Evaluates all continuous effects against the supplied Layer-0 object
     * snapshots and returns the final evaluated characteristics keyed by
     * object ID.
     *
     * @param array<int, ObjectCharacteristics> $objects Keyed by object ID (or list of snapshots).
     * @param list<ContinuousEffect>            $effects All active continuous effects across any layers.
     *
     * @return array<int, ObjectCharacteristics>
     */
    public function evaluate(array $objects, array $effects): array
    {
        /** @var array<int, ObjectCharacteristics> $state */
        $state = [];
        foreach ($objects as $object) {
            $state[$object->objectId] = $object;
        }

        /** @var array<string, true> $startedGroups Groups that already started applying in an earlier layer (CR 613.6). */
        $startedGroups = [];

        foreach (Layer::ordered() as $layer) {
            $layerEffects = array_values(array_filter(
                $effects,
                static fn (ContinuousEffect $effect): bool => $effect->layer === $layer
            ));

            // CR 613.3: CDAs apply first within their layer, then non-CDAs.
            $cdas = array_values(array_filter($layerEffects, static fn (ContinuousEffect $e): bool => $e->isCda));
            $nonCdas = array_values(array_filter($layerEffects, static fn (ContinuousEffect $e): bool => ! $e->isCda));

            if ($cdas !== []) {
                $state = $this->applyPartition($state, $cdas, $startedGroups);
            }
            if ($nonCdas !== []) {
                $state = $this->applyPartition($state, $nonCdas, $startedGroups);
            }

            // CR 613.4c: Counters that modify power/toughness apply in Layer 7c.
            if ($layer === Layer::PtModify) {
                $state = $this->applyCounterModifications($state);
            }
        }

        return $state;
    }

    /**
     * Applies one same-layer, same-CDA-class partition using CR 613.8
     * dependency resolution and CR 613.7 timestamp ordering.
     *
     * @param array<int, ObjectCharacteristics> $state
     * @param list<ContinuousEffect>            $partition
     * @param array<string, true>               $startedGroups
     *
     * @return array<int, ObjectCharacteristics>
     */
    private function applyPartition(array $state, array $partition, array &$startedGroups): array
    {
        // Sort deterministically by timestamp (tie-break by effect ID).
        usort($partition, static fn (ContinuousEffect $a, ContinuousEffect $b): int => ($a->timestamp <=> $b->timestamp) ?: strcmp($a->id, $b->id));

        /** @var array<string, ContinuousEffect> $remaining */
        $remaining = [];
        foreach ($partition as $effect) {
            $remaining[$effect->id] = $effect;
        }

        while ($remaining !== []) {
            $applicable = [];
            foreach ($remaining as $id => $effect) {
                if ($this->isApplicable($effect, $state, $startedGroups)) {
                    $applicable[$id] = $effect;
                }
            }

            if ($applicable === []) {
                break;
            }

            $next = $this->selectNextEffect($applicable, $state, $startedGroups);
            unset($remaining[$next->id]);

            $state = $next->applyTo($state);
            $startedGroups[$next->groupKey()] = true;
        }

        return $state;
    }

    /**
     * Whether an effect exists and can apply in the current layer state.
     *
     * Under CR 613.6, if a continuous effect from a static ability already
     * started applying in an earlier layer, it continues applying in later
     * layers even if its source loses all abilities in Layer 6.
     *
     * @param ContinuousEffect                  $effect
     * @param array<int, ObjectCharacteristics> $state
     * @param array<string, true>               $startedGroups
     *
     * @return bool
     */
    private function isApplicable(ContinuousEffect $effect, array $state, array $startedGroups): bool
    {
        if ($effect->fromStaticAbility && $effect->sourceId !== 0 && ! isset($startedGroups[$effect->groupKey()])) {
            $source = $state[$effect->sourceId] ?? null;
            if ($source === null || $source->lostAllAbilities) {
                return false;
            }
        }

        return $effect->conditionHolds($state);
    }

    /**
     * Selects the next effect to apply among currently applicable effects in
     * the same layer/partition per CR 613.8a–b and CR 613.7.
     *
     * @param array<string, ContinuousEffect>   $applicable    Sorted by timestamp.
     * @param array<int, ObjectCharacteristics> $state
     * @param array<string, true>               $startedGroups
     *
     * @return ContinuousEffect
     */
    private function selectNextEffect(array $applicable, array $state, array $startedGroups): ContinuousEffect
    {
        if (count($applicable) === 1) {
            return reset($applicable);
        }

        // Precompute state after each candidate B applies once.
        /** @var array<string, array<int, ObjectCharacteristics>> $afterEach */
        $afterEach = [];
        foreach ($applicable as $id => $candidate) {
            $afterEach[$id] = $candidate->applyTo($state);
        }

        // Find effects with NO unapplied dependency among the applicable set.
        $independent = [];
        foreach ($applicable as $idA => $effectA) {
            $hasDependency = false;
            foreach ($applicable as $idB => $effectB) {
                if ($idA === $idB) {
                    continue;
                }
                if ($this->dependsOn($effectA, $effectB, $state, $afterEach[$idB], $startedGroups)) {
                    $hasDependency = true;
                    break;
                }
            }
            if (! $hasDependency) {
                $independent[] = $effectA;
            }
        }

        // If at least one independent effect exists, apply the earliest by timestamp (CR 613.7).
        if ($independent !== []) {
            return $independent[0];
        }

        // CR 613.8b: Dependency loop — ignore the loop and apply the earliest by timestamp.
        return reset($applicable);
    }

    /**
     * Determines whether Effect A depends on Effect B in the same layer and
     * CDA partition (CR 613.8a).
     *
     * A depends on B if:
     * 1. A explicitly declares a dependency on B, OR
     * 2. Applying B changes whether A exists / is applicable (e.g. Blood Moon
     *    removing Urborg's ability via CR 305.7), OR
     * 3. Applying B changes the set of objects A applies to (e.g. Painter's
     *    Servant adding a color that changes what a color-filtered effect hits).
     *
     * @param ContinuousEffect                  $effectA
     * @param ContinuousEffect                  $effectB
     * @param array<int, ObjectCharacteristics> $state
     * @param array<int, ObjectCharacteristics> $stateAfterB
     * @param array<string, true>               $startedGroups
     *
     * @return bool
     */
    private function dependsOn(
        ContinuousEffect $effectA,
        ContinuousEffect $effectB,
        array $state,
        array $stateAfterB,
        array $startedGroups,
    ): bool {
        if ($effectA->explicitlyDependsOn($effectB, $state)) {
            return true;
        }

        // 1. Existence check: does applying B cause A to cease being applicable?
        $aBefore = $this->isApplicable($effectA, $state, $startedGroups);
        $aAfter = $this->isApplicable($effectA, $stateAfterB, $startedGroups);
        if ($aBefore !== $aAfter) {
            return true;
        }

        // 2. Affected-set check: does applying B change what objects A applies to?
        $affectedBefore = $effectA->resolveAffectedObjects($state);
        $affectedAfter = $effectA->resolveAffectedObjects($stateAfterB);
        if ($affectedBefore !== null && $affectedAfter !== null && $affectedBefore !== $affectedAfter) {
            return true;
        }

        return false;
    }

    /**
     * Applies P/T-modifying counters (+1/+1, -1/-1, +2/+2, etc.) in Layer 7c (CR 613.4c).
     *
     * @param array<int, ObjectCharacteristics> $state
     *
     * @return array<int, ObjectCharacteristics>
     */
    private function applyCounterModifications(array $state): array
    {
        foreach ($state as $id => $object) {
            if (! $object->isCreature() || $object->counters === []) {
                continue;
            }
            $deltaP = 0;
            $deltaT = 0;
            foreach ($object->counters as $kind => $count) {
                if ($count !== 0 && preg_match('/^([+-]\d+)\/([+-]\d+)$/', (string) $kind, $m) === 1) {
                    $deltaP += (int) $m[1] * $count;
                    $deltaT += (int) $m[2] * $count;
                }
            }
            if ($deltaP !== 0 || $deltaT !== 0) {
                $state[$id] = $object->withModifiedPowerToughness($deltaP, $deltaT);
            }
        }

        return $state;
    }
}
