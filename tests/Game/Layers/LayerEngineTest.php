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

namespace MTGPocket\Tests\Game\Layers;

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Layers\ContinuousEffect;
use MTGPocket\Game\Layers\Layer;
use MTGPocket\Game\Layers\LayerEngine;
use MTGPocket\Game\Layers\ObjectCharacteristics;
use MTGPocket\Game\Layers\TimestampClock;
use PHPUnit\Framework\TestCase;

/**
 * Verifies CR 613 layer evaluation, timestamps (CR 613.7), dependencies
 * (CR 613.8), dependency-loop fallback (CR 613.8b), and CR 613.6 continuation
 * across canonical Modern/Legacy/Judge rules interactions.
 */
final class LayerEngineTest extends TestCase
{
    private LayerEngine $engine;

    protected function setUp(): void
    {
        $this->engine = new LayerEngine();
    }

    public function testLayerOrderingAndTimestampClock(): void
    {
        $ordered = Layer::ordered();
        $values = array_map(static fn (Layer $layer): int => $layer->value, $ordered);
        $this->assertSame([10, 20, 30, 40, 50, 60, 71, 72, 73, 74], $values);
        $this->assertFalse(Layer::Ability->isPowerToughness());
        $this->assertTrue(Layer::PtCda->isPowerToughness());
        $this->assertSame('Layer 4 (Type)', Layer::Type->label());

        $clock = new TimestampClock();
        $this->assertSame(0, $clock->current());
        $this->assertSame(1, $clock->next());
        $this->assertSame(2, $clock->next());
        $restored = TimestampClock::fromArray($clock->toArray());
        $this->assertSame(2, $restored->current());
        $this->assertSame(3, $restored->next());
    }

    public function testFromGameObjectAdapter(): void
    {
        $obj = new GameObject(42, 0, [
            'name' => 'Llanowar Elves',
            'manaCost' => '{G}',
            'type' => 'Creature — Elf Druid',
            'colors' => ['G'],
            'power' => '1',
            'toughness' => '1',
            'text' => '{T}: Add {G}.',
        ], GameObject::BATTLEFIELD, 1);
        $obj->addCounters('+1/+1', 2);

        $chars = LayerEngine::fromGameObject($obj);
        $this->assertSame(42, $chars->objectId);
        $this->assertSame('Llanowar Elves', $chars->name);
        $this->assertSame(1, $chars->controller);
        $this->assertSame(['Creature'], $chars->types);
        $this->assertSame(['Elf', 'Druid'], $chars->subtypes);
        $this->assertSame(['G'], $chars->colors);
        $this->assertSame(1, $chars->power);
        $this->assertSame(1, $chars->toughness);
        $this->assertSame(1, $chars->manaValue);
        $this->assertSame(2, $chars->counter('+1/+1'));
        $this->assertSame(['{T}: Add {G}.'], $chars->manaAbilities);

        // Evaluating with no continuous effects still applies +1/+1 counters in Layer 7c.
        $evaluated = $this->engine->evaluate([$chars], []);
        $this->assertSame(3, $evaluated[42]->power);
        $this->assertSame(3, $evaluated[42]->toughness);
    }

    /**
     * CR 613.8a: Blood Moon + Urborg, Tomb of Yawgmoth.
     * Regardless of which entered first, Urborg depends on Blood Moon because
     * Blood Moon turns Urborg into a Mountain and removes its abilities (CR 305.7).
     * Result: Urborg and all nonbasic lands are Mountains (not Swamps), while
     * basic lands remain unaffected.
     *
     * @dataProvider provideTimestampOrders
     */
    public function testBloodMoonAndUrborgDependencyRegardlessOfTimestamp(bool $bloodMoonFirst): void
    {
        $clock = new TimestampClock();
        $bloodMoon = new ObjectCharacteristics(1, 'Blood Moon', 0, types: ['Enchantment'], colors: ['R'], manaValue: 3);
        $urborg = new ObjectCharacteristics(2, 'Urborg, Tomb of Yawgmoth', 1, supertypes: ['Legendary'], types: ['Land']);
        $breedingPool = new ObjectCharacteristics(3, 'Breeding Pool', 1, types: ['Land'], subtypes: ['Forest', 'Island'], manaAbilities: ['{T}: Add {G}.', '{T}: Add {U}.']);
        $basicPlains = new ObjectCharacteristics(4, 'Plains', 0, supertypes: ['Basic'], types: ['Land'], subtypes: ['Plains'], manaAbilities: ['{T}: Add {W}.']);

        $tsBloodMoon = $bloodMoonFirst ? $clock->next() : 0;
        $tsUrborg = $clock->next();
        if (! $bloodMoonFirst) {
            $tsBloodMoon = $clock->next();
        }

        $effects = [
            $this->bloodMoonEffect($bloodMoon->objectId, $tsBloodMoon),
            $this->urborgEffect($urborg->objectId, $tsUrborg),
        ];

        $result = $this->engine->evaluate([$bloodMoon, $urborg, $breedingPool, $basicPlains], $effects);

        // Urborg is a Mountain, lost its ability, and did NOT make any land a Swamp.
        $this->assertSame(['Mountain'], $result[2]->subtypes);
        $this->assertTrue($result[2]->lostAllAbilities);
        $this->assertSame(['{T}: Add {R}.'], $result[2]->manaAbilities);

        // Breeding Pool is only a Mountain.
        $this->assertSame(['Mountain'], $result[3]->subtypes);
        $this->assertSame(['{T}: Add {R}.'], $result[3]->manaAbilities);

        // Basic Plains is untouched (NOT a Swamp).
        $this->assertSame(['Plains'], $result[4]->subtypes);
        $this->assertSame(['{T}: Add {W}.'], $result[4]->manaAbilities);
    }

    /**
     * CR 613.6: Magus of the Moon + Humility / Dress Down.
     * Magus of the Moon's static ability applies in Layer 4 before Humility or
     * Dress Down removes its abilities in Layer 6. Nonbasic lands stay Mountains!
     */
    public function testMagusOfTheMoonWithHumilityAndDressDown(): void
    {
        $clock = new TimestampClock();
        $magus = new ObjectCharacteristics(1, 'Magus of the Moon', 0, types: ['Creature'], subtypes: ['Human', 'Wizard'], colors: ['R'], power: 2, toughness: 2, manaValue: 3);
        $humility = new ObjectCharacteristics(2, 'Humility', 1, types: ['Enchantment'], colors: ['W'], manaValue: 4);
        $nonbasic = new ObjectCharacteristics(3, 'Misty Rainforest', 1, types: ['Land'], abilities: ['{T}, Pay 1 life, Sacrifice: Search.']);

        $tsMagus = $clock->next();
        $tsHumility = $clock->next();

        $effects = [
            $this->bloodMoonEffect($magus->objectId, $tsMagus, 'magus'),
            ...$this->humilityEffects($humility->objectId, $tsHumility),
        ];

        $result = $this->engine->evaluate([$magus, $humility, $nonbasic], $effects);

        // Magus lost all abilities in Layer 6 and became 1/1 in Layer 7b.
        $this->assertTrue($result[1]->lostAllAbilities);
        $this->assertSame(1, $result[1]->power);
        $this->assertSame(1, $result[1]->toughness);

        // Yet Misty Rainforest is STILL a Mountain because Layer 4 ran before Layer 6!
        $this->assertSame(['Mountain'], $result[3]->subtypes);
        $this->assertSame(['{T}: Add {R}.'], $result[3]->manaAbilities);
        $this->assertTrue($result[3]->lostAllAbilities);
    }

    /**
     * Classic Judge Question: Humility + Opalescence.
     * - Layer 4: Opalescence turns Humility (non-Aura enchantment) into a creature.
     * - Layer 6: Humility removes all abilities from creatures (including itself and Opalescence).
     * - Layer 7b: BOTH Opalescence (CR 613.6: started in Layer 4) and Humility
     *   (CR 613.6: started in Layer 6) apply in timestamp order!
     *   - Opalescence first, Humility second -> Humility is 1/1.
     *   - Humility first, Opalescence second -> Humility is 4/4 (its mana value).
     *
     * @dataProvider provideTimestampOrders
     */
    public function testHumilityAndOpalescenceTimestampResolution(bool $opalescenceFirst): void
    {
        $clock = new TimestampClock();
        $opalescence = new ObjectCharacteristics(1, 'Opalescence', 0, types: ['Enchantment'], colors: ['W'], manaValue: 4);
        $humility = new ObjectCharacteristics(2, 'Humility', 1, types: ['Enchantment'], colors: ['W'], manaValue: 4);
        $bears = new ObjectCharacteristics(3, 'Grizzly Bears', 0, types: ['Creature'], subtypes: ['Bear'], colors: ['G'], power: 2, toughness: 2, manaValue: 2);

        $tsOpalescence = $opalescenceFirst ? $clock->next() : 0;
        $tsHumility = $clock->next();
        if (! $opalescenceFirst) {
            $tsOpalescence = $clock->next();
        }

        $effects = [
            ...$this->opalescenceEffects($opalescence->objectId, $tsOpalescence),
            ...$this->humilityEffects($humility->objectId, $tsHumility),
        ];

        $result = $this->engine->evaluate([$opalescence, $humility, $bears], $effects);

        // Humility is a creature in both orders and has lost its abilities in Layer 6.
        $this->assertTrue($result[2]->isCreature());
        $this->assertTrue($result[2]->lostAllAbilities);

        // Grizzly Bears is always 1/1 with no abilities.
        $this->assertSame(1, $result[3]->power);
        $this->assertSame(1, $result[3]->toughness);
        $this->assertTrue($result[3]->lostAllAbilities);

        if ($opalescenceFirst) {
            // Humility has the newer timestamp -> Humility is 1/1.
            $this->assertSame(1, $result[2]->power);
            $this->assertSame(1, $result[2]->toughness);
        } else {
            // Opalescence has the newer timestamp -> Humility is 4/4 (mana value 4).
            $this->assertSame(4, $result[2]->power);
            $this->assertSame(4, $result[2]->toughness);
        }
    }

    /**
     * CR 613.7: Blood Moon + Dryad of the Ilysian Grove (independent Layer 4 effects).
     * - Blood Moon first, Dryad second -> nonbasic lands become Mountains, then Dryad
     *   adds all five basic land types -> all five types!
     * - Dryad first, Blood Moon second -> Dryad adds all five basic land types, then
     *   Blood Moon overwrites nonbasic lands to Mountains only!
     *
     * @dataProvider provideTimestampOrders
     */
    public function testBloodMoonAndDryadOfTheIlysianGroveByTimestamp(bool $bloodMoonFirst): void
    {
        $clock = new TimestampClock();
        $bloodMoon = new ObjectCharacteristics(1, 'Blood Moon', 0, types: ['Enchantment'], colors: ['R'], manaValue: 3);
        $dryad = new ObjectCharacteristics(2, 'Dryad of the Ilysian Grove', 1, types: ['Enchantment', 'Creature'], subtypes: ['Nymph', 'Dryad'], colors: ['G'], power: 2, toughness: 4, manaValue: 3);
        $stompingGround = new ObjectCharacteristics(3, 'Stomping Ground', 1, types: ['Land'], subtypes: ['Mountain', 'Forest']);

        $tsBloodMoon = $bloodMoonFirst ? $clock->next() : 0;
        $tsDryad = $clock->next();
        if (! $bloodMoonFirst) {
            $tsBloodMoon = $clock->next();
        }

        $effects = [
            $this->bloodMoonEffect($bloodMoon->objectId, $tsBloodMoon),
            $this->dryadEffect($dryad->objectId, $tsDryad, controller: 1),
        ];

        $result = $this->engine->evaluate([$bloodMoon, $dryad, $stompingGround], $effects);

        if ($bloodMoonFirst) {
            foreach (['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'] as $basicType) {
                $this->assertTrue($result[3]->hasSubtype($basicType), "Expected Stomping Ground to have subtype {$basicType}");
            }
        } else {
            $this->assertSame(['Mountain'], $result[3]->subtypes);
            $this->assertSame(['{T}: Add {R}.'], $result[3]->manaAbilities);
        }
    }

    /**
     * CR 613.8a in Layer 5 + Layer 6: Painter's Servant ("All cards are Blue")
     * paired with a Layer 5 effect ("Blue creatures are also Red") with an earlier
     * timestamp, plus a Layer 6 effect ("Blue creatures have flying").
     */
    public function testPaintersServantColorDependenciesAcrossLayers5And6(): void
    {
        $clock = new TimestampClock();
        $servant = new ObjectCharacteristics(1, "Painter's Servant", 0, types: ['Artifact', 'Creature'], subtypes: ['Scarecrow'], power: 1, toughness: 3, manaValue: 2);
        $bears = new ObjectCharacteristics(2, 'Grizzly Bears', 0, types: ['Creature'], subtypes: ['Bear'], colors: ['G'], power: 2, toughness: 2, manaValue: 2);

        // Even though the "Blue creatures are also Red" effect has an EARLIER timestamp,
        // it depends on Painter's Servant in Layer 5 because Painter's Servant changes its affected set!
        $tsBlueAlsoRed = $clock->next();
        $tsServant = $clock->next();
        $tsBlueFlying = $clock->next();

        $blueAlsoRed = new ContinuousEffect(
            id: 'blue-also-red',
            sourceId: 0,
            layer: Layer::Color,
            timestamp: $tsBlueAlsoRed,
            duration: 'static',
            isCda: false,
            apply: static function (array $state): array {
                foreach ($state as $id => $obj) {
                    if ($obj->isCreature() && $obj->hasColor('U')) {
                        $state[$id] = $obj->withAddedColors(['R']);
                    }
                }

                return $state;
            },
            fromStaticAbility: false,
            affectedObjects: static fn (array $state): array => array_keys(array_filter(
                $state,
                static fn (ObjectCharacteristics $obj): bool => $obj->isCreature() && $obj->hasColor('U')
            )),
        );

        $paintersServant = new ContinuousEffect(
            id: 'painters-servant-blue',
            sourceId: $servant->objectId,
            layer: Layer::Color,
            timestamp: $tsServant,
            duration: 'static',
            isCda: false,
            apply: static function (array $state): array {
                foreach ($state as $id => $obj) {
                    $state[$id] = $obj->withAddedColors(['U']);
                }

                return $state;
            },
            affectedObjects: static fn (array $state): array => array_keys($state),
        );

        $blueCreaturesFly = new ContinuousEffect(
            id: 'blue-creatures-flying',
            sourceId: 0,
            layer: Layer::Ability,
            timestamp: $tsBlueFlying,
            duration: 'static',
            isCda: false,
            apply: static function (array $state): array {
                foreach ($state as $id => $obj) {
                    if ($obj->isCreature() && $obj->hasColor('U')) {
                        $state[$id] = $obj->withAddedKeywords(['flying']);
                    }
                }

                return $state;
            },
            fromStaticAbility: false,
            affectedObjects: static fn (array $state): array => array_keys(array_filter(
                $state,
                static fn (ObjectCharacteristics $obj): bool => $obj->isCreature() && $obj->hasColor('U')
            )),
        );

        $result = $this->engine->evaluate([$servant, $bears], [$blueAlsoRed, $paintersServant, $blueCreaturesFly]);

        // Grizzly Bears became Blue (Painter's Servant), then Red (dependent Layer 5), then gained flying (Layer 6).
        $this->assertTrue($result[2]->hasColor('G'));
        $this->assertTrue($result[2]->hasColor('U'));
        $this->assertTrue($result[2]->hasColor('R'));
        $this->assertTrue($result[2]->hasKeyword('flying'));
    }

    /**
     * CR 613.8b: Mutual dependency cycle falls back to timestamp order.
     *
     * @dataProvider provideTimestampOrders
     */
    public function testDependencyCycleFallbackToTimestampOrder(bool $aFirst): void
    {
        $clock = new TimestampClock();
        $target = new ObjectCharacteristics(1, 'Target Creature', 0, types: ['Creature'], colors: ['W'], power: 2, toughness: 2);

        $tsA = $aFirst ? $clock->next() : 0;
        $tsB = $clock->next();
        if (! $aFirst) {
            $tsA = $clock->next();
        }

        // Effect A and Effect B explicitly form a 2-cycle in Layer 5.
        $effectA = new ContinuousEffect(
            id: 'cycle-a',
            sourceId: 0,
            layer: Layer::Color,
            timestamp: $tsA,
            duration: 'until_end_of_turn',
            isCda: false,
            apply: static function (array $state): array {
                $state[1] = $state[1]->withColors(['U']);

                return $state;
            },
            fromStaticAbility: false,
            dependsOn: static fn (ContinuousEffect $other): bool => $other->id === 'cycle-b',
        );

        $effectB = new ContinuousEffect(
            id: 'cycle-b',
            sourceId: 0,
            layer: Layer::Color,
            timestamp: $tsB,
            duration: 'until_end_of_turn',
            isCda: false,
            apply: static function (array $state): array {
                $state[1] = $state[1]->withColors(['R']);

                return $state;
            },
            fromStaticAbility: false,
            dependsOn: static fn (ContinuousEffect $other): bool => $other->id === 'cycle-a',
        );

        $result = $this->engine->evaluate([$target], [$effectA, $effectB]);

        // Under CR 613.8b, earliest timestamp applies first, so the NEWER timestamp wins.
        $this->assertSame($aFirst ? ['R'] : ['U'], $result[1]->colors);
    }

    /**
     * CR 613.4a–d: Full Layer 7 sublayer pipeline:
     * 7a Tarmogoyf CDA (4/5) -> 7b Base P/T set (1/1) -> 7c +1/+1 counters (+2/+2),
     * Glorious Anthem (+1/+1), Giant Growth (+3/+3), asymmetric (+2/+0) ->
     * 7d Inside Out P/T switch (9/7 -> 7/9).
     */
    public function testLayer7SublayersCdaSetModifyCountersAndSwitch(): void
    {
        $clock = new TimestampClock();
        $goyf = new ObjectCharacteristics(
            objectId: 1,
            name: 'Tarmogoyf',
            controller: 0,
            types: ['Creature'],
            subtypes: ['Lhurgoyf'],
            colors: ['G'],
            power: 0,
            toughness: 1,
            counters: ['+1/+1' => 2],
            manaValue: 2,
        );

        // Intentionally pass effects out of layer order to prove strict sublayer sorting.
        $switch = new ContinuousEffect(
            id: 'inside-out',
            sourceId: 0,
            layer: Layer::PtSwitch,
            timestamp: $clock->next(),
            duration: 'until_end_of_turn',
            isCda: false,
            apply: static function (array $state): array {
                $state[1] = $state[1]->withSwitchedPowerToughness();

                return $state;
            },
            fromStaticAbility: false,
        );

        $giantGrowth = new ContinuousEffect(
            id: 'giant-growth',
            sourceId: 0,
            layer: Layer::PtModify,
            timestamp: $clock->next(),
            duration: 'until_end_of_turn',
            isCda: false,
            apply: static function (array $state): array {
                $state[1] = $state[1]->withModifiedPowerToughness(3, 3);

                return $state;
            },
            fromStaticAbility: false,
        );

        $anthem = new ContinuousEffect(
            id: 'glorious-anthem',
            sourceId: 0,
            layer: Layer::PtModify,
            timestamp: $clock->next(),
            duration: 'static',
            isCda: false,
            apply: static function (array $state): array {
                $state[1] = $state[1]->withModifiedPowerToughness(1, 1);

                return $state;
            },
            fromStaticAbility: false,
        );

        $asymmetricBuff = new ContinuousEffect(
            id: 'infuriate-power',
            sourceId: 0,
            layer: Layer::PtModify,
            timestamp: $clock->next(),
            duration: 'until_end_of_turn',
            isCda: false,
            apply: static function (array $state): array {
                $state[1] = $state[1]->withModifiedPowerToughness(2, 0);

                return $state;
            },
            fromStaticAbility: false,
        );

        $turnToFrog = new ContinuousEffect(
            id: 'turn-to-frog-pt',
            sourceId: 0,
            layer: Layer::PtSet,
            timestamp: $clock->next(),
            duration: 'until_end_of_turn',
            isCda: false,
            apply: static function (array $state): array {
                $state[1] = $state[1]->withPowerToughness(1, 1);

                return $state;
            },
            fromStaticAbility: false,
        );

        $goyfCda = new ContinuousEffect(
            id: 'tarmogoyf-cda',
            sourceId: 1,
            layer: Layer::PtCda,
            timestamp: $clock->next(),
            duration: 'static',
            isCda: true,
            apply: static function (array $state): array {
                $state[1] = $state[1]->withPowerToughness(4, 5);

                return $state;
            },
            fromStaticAbility: true,
        );

        $result = $this->engine->evaluate(
            [$goyf],
            [$switch, $giantGrowth, $anthem, $asymmetricBuff, $turnToFrog, $goyfCda]
        );

        // 7a: 4/5 -> 7b: 1/1 -> 7c: +3/+3 +1/+1 +2/+0 +2/+2 (counters) = 9/7 -> 7d switch: 7/9.
        $this->assertSame(7, $result[1]->power);
        $this->assertSame(9, $result[1]->toughness);
    }

    /**
     * Cross-layer integration: Layer 2 (Control-changing Aura) -> Layer 4
     * (Artifact becomes Creature) -> Layer 6 (Equipment grants flying) ->
     * Layer 7c (Anthem: "Creatures you control with flying get +1/+1").
     */
    public function testLayer2ControlLayer4TypeLayer6FlyingIntoLayer7cAnthem(): void
    {
        $clock = new TimestampClock();
        // Starts as seat 1's noncreature artifact (no flying).
        $relic = new ObjectCharacteristics(1, 'Relic', 1, types: ['Artifact'], manaValue: 3);
        $controlMagic = new ObjectCharacteristics(2, 'Control Magic', 0, types: ['Enchantment'], subtypes: ['Aura'], attachedTo: 1);
        $favorableWinds = new ObjectCharacteristics(3, 'Favorable Winds', 0, types: ['Enchantment'], colors: ['U'], manaValue: 2);

        $effects = [
            // Layer 2: Control Magic gives seat 0 control of enchanted permanent.
            new ContinuousEffect(
                id: 'control-magic',
                sourceId: 2,
                layer: Layer::Control,
                timestamp: $clock->next(),
                duration: 'while_attached',
                isCda: false,
                apply: static function (array $state): array {
                    $hostId = $state[2]->attachedTo;
                    if ($hostId !== null && isset($state[$hostId])) {
                        $state[$hostId] = $state[$hostId]->withController($state[2]->controller);
                    }

                    return $state;
                },
            ),
            // Layer 4 + 7b: Animate Artifact makes Relic a 3/3 creature.
            new ContinuousEffect(
                id: 'animate-type',
                sourceId: 0,
                layer: Layer::Type,
                timestamp: $tsAnimate = $clock->next(),
                duration: 'until_end_of_turn',
                isCda: false,
                apply: static function (array $state): array {
                    $state[1] = $state[1]->withAddedTypes(['Creature']);

                    return $state;
                },
                fromStaticAbility: false,
                abilityGroupId: 'animate',
            ),
            new ContinuousEffect(
                id: 'animate-pt',
                sourceId: 0,
                layer: Layer::PtSet,
                timestamp: $tsAnimate,
                duration: 'until_end_of_turn',
                isCda: false,
                apply: static function (array $state): array {
                    $state[1] = $state[1]->withPowerToughness(3, 3);

                    return $state;
                },
                fromStaticAbility: false,
                abilityGroupId: 'animate',
            ),
            // Layer 6: Grants flying to Relic.
            new ContinuousEffect(
                id: 'grant-flying',
                sourceId: 0,
                layer: Layer::Ability,
                timestamp: $clock->next(),
                duration: 'until_end_of_turn',
                isCda: false,
                apply: static function (array $state): array {
                    $state[1] = $state[1]->withAddedKeywords(['flying']);

                    return $state;
                },
                fromStaticAbility: false,
            ),
            // Layer 7c: Favorable Winds ("Creatures you control with flying get +1/+1").
            new ContinuousEffect(
                id: 'favorable-winds',
                sourceId: 3,
                layer: Layer::PtModify,
                timestamp: $clock->next(),
                duration: 'static',
                isCda: false,
                apply: static function (array $state): array {
                    $controller = $state[3]->controller;
                    foreach ($state as $id => $obj) {
                        if ($obj->controller === $controller && $obj->isCreature() && $obj->hasKeyword('flying')) {
                            $state[$id] = $obj->withModifiedPowerToughness(1, 1);
                        }
                    }

                    return $state;
                },
            ),
        ];

        $result = $this->engine->evaluate([$relic, $controlMagic, $favorableWinds], $effects);

        $this->assertSame(0, $result[1]->controller);
        $this->assertTrue($result[1]->isCreature());
        $this->assertTrue($result[1]->hasKeyword('flying'));
        $this->assertSame(4, $result[1]->power);
        $this->assertSame(4, $result[1]->toughness);
    }

    /**
     * @return array<string, array{0: bool}>
     */
    public static function provideTimestampOrders(): array
    {
        return [
            'first-then-second' => [true],
            'second-then-first' => [false],
        ];
    }

    private function bloodMoonEffect(int $sourceId, int $timestamp, string $groupId = 'blood-moon'): ContinuousEffect
    {
        return new ContinuousEffect(
            id: "{$groupId}-layer4",
            sourceId: $sourceId,
            layer: Layer::Type,
            timestamp: $timestamp,
            duration: 'static',
            isCda: false,
            apply: static function (array $state): array {
                foreach ($state as $id => $obj) {
                    if ($obj->isNonbasicLand()) {
                        $state[$id] = $obj->withBasicLandTypes(['Mountain'], retainExisting: false);
                    }
                }

                return $state;
            },
            fromStaticAbility: true,
            abilityGroupId: $groupId,
            affectedObjects: static fn (array $state): array => array_keys(array_filter(
                $state,
                static fn (ObjectCharacteristics $obj): bool => $obj->isNonbasicLand()
            )),
        );
    }

    private function urborgEffect(int $sourceId, int $timestamp): ContinuousEffect
    {
        return new ContinuousEffect(
            id: 'urborg-layer4',
            sourceId: $sourceId,
            layer: Layer::Type,
            timestamp: $timestamp,
            duration: 'static',
            isCda: false,
            apply: static function (array $state): array {
                foreach ($state as $id => $obj) {
                    if ($obj->isLand()) {
                        $state[$id] = $obj->withBasicLandTypes(['Swamp'], retainExisting: true);
                    }
                }

                return $state;
            },
            fromStaticAbility: true,
            abilityGroupId: 'urborg',
            affectedObjects: static fn (array $state): array => array_keys(array_filter(
                $state,
                static fn (ObjectCharacteristics $obj): bool => $obj->isLand()
            )),
        );
    }

    private function dryadEffect(int $sourceId, int $timestamp, int $controller): ContinuousEffect
    {
        return new ContinuousEffect(
            id: 'dryad-layer4',
            sourceId: $sourceId,
            layer: Layer::Type,
            timestamp: $timestamp,
            duration: 'static',
            isCda: false,
            apply: static function (array $state) use ($controller): array {
                foreach ($state as $id => $obj) {
                    if ($obj->isLand() && $obj->controller === $controller) {
                        $state[$id] = $obj->withBasicLandTypes(['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'], retainExisting: true);
                    }
                }

                return $state;
            },
            fromStaticAbility: true,
            abilityGroupId: 'dryad',
            affectedObjects: static fn (array $state): array => array_keys(array_filter(
                $state,
                static fn (ObjectCharacteristics $obj): bool => $obj->isLand() && $obj->controller === $controller
            )),
        );
    }

    /**
     * @return list<ContinuousEffect>
     */
    private function humilityEffects(int $sourceId, int $timestamp): array
    {
        return [
            new ContinuousEffect(
                id: 'humility-layer6',
                sourceId: $sourceId,
                layer: Layer::Ability,
                timestamp: $timestamp,
                duration: 'static',
                isCda: false,
                apply: static function (array $state): array {
                    foreach ($state as $id => $obj) {
                        if ($obj->isCreature()) {
                            $state[$id] = $obj->withLostAllAbilities();
                        }
                    }

                    return $state;
                },
                fromStaticAbility: true,
                abilityGroupId: 'humility',
                affectedObjects: static fn (array $state): array => array_keys(array_filter(
                    $state,
                    static fn (ObjectCharacteristics $obj): bool => $obj->isCreature()
                )),
            ),
            new ContinuousEffect(
                id: 'humility-layer7b',
                sourceId: $sourceId,
                layer: Layer::PtSet,
                timestamp: $timestamp,
                duration: 'static',
                isCda: false,
                apply: static function (array $state): array {
                    foreach ($state as $id => $obj) {
                        if ($obj->isCreature()) {
                            $state[$id] = $obj->withPowerToughness(1, 1);
                        }
                    }

                    return $state;
                },
                fromStaticAbility: true,
                abilityGroupId: 'humility',
                affectedObjects: static fn (array $state): array => array_keys(array_filter(
                    $state,
                    static fn (ObjectCharacteristics $obj): bool => $obj->isCreature()
                )),
            ),
        ];
    }

    /**
     * @return list<ContinuousEffect>
     */
    private function opalescenceEffects(int $sourceId, int $timestamp): array
    {
        $selector = static fn (ObjectCharacteristics $obj) => $obj->objectId !== $sourceId
            && $obj->isEnchantment()
            && ! $obj->hasSubtype('Aura');

        return [
            new ContinuousEffect(
                id: 'opalescence-layer4',
                sourceId: $sourceId,
                layer: Layer::Type,
                timestamp: $timestamp,
                duration: 'static',
                isCda: false,
                apply: static function (array $state) use ($selector): array {
                    foreach ($state as $id => $obj) {
                        if ($selector($obj)) {
                            $state[$id] = $obj->withAddedTypes(['Creature']);
                        }
                    }

                    return $state;
                },
                fromStaticAbility: true,
                abilityGroupId: 'opalescence',
                affectedObjects: static fn (array $state): array => array_keys(array_filter($state, $selector)),
            ),
            new ContinuousEffect(
                id: 'opalescence-layer7b',
                sourceId: $sourceId,
                layer: Layer::PtSet,
                timestamp: $timestamp,
                duration: 'static',
                isCda: false,
                apply: static function (array $state) use ($selector): array {
                    foreach ($state as $id => $obj) {
                        if ($selector($obj)) {
                            $state[$id] = $obj->withPowerToughness($obj->manaValue, $obj->manaValue);
                        }
                    }

                    return $state;
                },
                fromStaticAbility: true,
                abilityGroupId: 'opalescence',
                affectedObjects: static fn (array $state): array => array_keys(array_filter($state, $selector)),
            ),
        ];
    }
}
