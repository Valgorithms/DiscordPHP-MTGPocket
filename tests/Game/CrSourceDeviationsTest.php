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

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Mana\ManaCost;
use MTGPocket\Game\Mana\ManaPayer;
use MTGPocket\Game\Mana\ManaPool;
use MTGPocket\Game\Protocol\GameCommandDispatcher;
use MTGPocket\Game\Protocol\GameEvent;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/**
 * Positive and negative-control regression suite for Official MTG Comprehensive
 * Rules (CR) source-code deviation fixes audited against `origin/main` (`263fa00`).
 *
 * @see docs/cr-source-deviation-audit.md
 */
final class CrSourceDeviationsTest extends GameTestCase
{
    public function testManaPayerHandlesPoolManaWithoutNullOffsetAndCountsSpentCorrectly(): void
    {
        $pool = new ManaPool();
        $pool->add('R', 2);
        $pool->add('G', 1);

        $payment = ManaCost::parse('{1}{R}{G}')->payments()[0];
        $plan = ManaPayer::plan($payment, $pool, [
            10 => ['count' => 1, 'colors' => ['G'], 'convoke' => true],
        ]);

        $this->assertNotNull($plan);
        $this->assertSame(['R' => 2, 'G' => 1], $plan['pool']);
        $this->assertSame([], $plan['tap']);
        $this->assertSame(3, $plan['count']);

        // Negative control: convoke creature pays generic cost without contributing to `spent`.
        $pool2 = new ManaPool();
        $pool2->add('R', 1);
        $plan2 = ManaPayer::plan(ManaCost::parse('{1}{R}')->payments()[0], $pool2, [
            10 => ['count' => 1, 'colors' => ['G'], 'convoke' => true],
        ]);

        $this->assertNotNull($plan2);
        $this->assertSame(['R' => 1], $plan2['pool']);
        $this->assertSame([10], $plan2['tap']);
        $this->assertSame('R', $plan2['spent']);
        $this->assertSame(1, $plan2['count']);
    }

    public function testRoleRule7045yUsesTimestampRatherThanMaxObjectId(): void
    {
        $this->newGame();

        $bear = $this->battlefield(0, 'Grizzly Bears');
        $otherBear = $this->battlefield(0, 'Grizzly Bears');

        // Role A has a LOWER object ID than Role B.
        $roleA = $this->game->addCard(0, [
            'name' => 'Monster Role',
            'type' => 'Token Enchantment — Aura Role',
            'types' => ['Enchantment'],
            'subtypes' => ['Aura', 'Role'],
            'colors' => [],
            'manaCost' => null,
            'token' => true,
            'text' => "Enchant creature\nEnchanted creature gets +1/+1 and has trample.",
        ], GameObject::BATTLEFIELD)->id;
        $this->game->objects[$roleA]->attachedTo = $otherBear;

        $roleB = $this->game->addCard(0, [
            'name' => 'Royal Role',
            'type' => 'Token Enchantment — Aura Role',
            'types' => ['Enchantment'],
            'subtypes' => ['Aura', 'Role'],
            'colors' => [],
            'manaCost' => null,
            'token' => true,
            'text' => "Enchant creature\nEnchanted creature gets +1/+1 and has ward {1}.",
        ], GameObject::BATTLEFIELD)->id;
        $this->game->objects[$roleB]->attachedTo = $bear;

        $this->assertGreaterThan($roleA, $roleB);

        // Now attach Role A (lower ID) onto $bear AFTER Role B, giving Role A a newer CR 613.7e timestamp.
        $this->game->objects[$roleA]->attachedTo = $bear;
        $this->game->recordTimestamp($roleA);

        $this->game->pass(0);

        // CR 704.5y: Role A has the newer timestamp so Role A stays and Role B (higher ID, older timestamp) leaves!
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($roleA));
        $this->assertNotSame(GameObject::BATTLEFIELD, $this->zone($roleB));

        // Negative control: a Role controlled by opponent on the same creature does NOT remove Role A.
        $oppRole = $this->game->addCard(1, [
            'name' => 'Wicked Role',
            'type' => 'Token Enchantment — Aura Role',
            'types' => ['Enchantment'],
            'subtypes' => ['Aura', 'Role'],
            'colors' => [],
            'manaCost' => null,
            'token' => true,
            'text' => "Enchant creature\nEnchanted creature gets +1/+1.",
        ], GameObject::BATTLEFIELD)->id;
        $this->game->objects[$oppRole]->attachedTo = $bear;

        $this->game->pass(1);

        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($roleA));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($oppRole));
    }

    public function testWorldRule7045kKeepsNewestAndDropsAllOnTie(): void
    {
        $this->newGame();

        $world1 = $this->game->addCard(0, [
            'name' => 'The Abyss Test',
            'manaCost' => '{3}{B}',
            'type' => 'World Enchantment',
            'supertypes' => ['World'],
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['B'],
            'text' => '',
        ], GameObject::BATTLEFIELD)->id;

        $world2 = $this->game->addCard(1, [
            'name' => 'Nether Void Test',
            'manaCost' => '{3}{B}',
            'type' => 'World Enchantment',
            'supertypes' => ['World'],
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['B'],
            'text' => '',
        ], GameObject::BATTLEFIELD)->id;

        $this->game->pass(0);

        // CR 704.5k: world2 has the newer timestamp so world1 goes to graveyard and world2 stays.
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($world1));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($world2));

        // Tie case (CR 704.5k): if two World permanents share the same timestamp, BOTH go to graveyards.
        $this->newGame();
        $tieA = $this->game->addCard(0, [
            'name' => 'Concordant Crossroads Test',
            'manaCost' => '{G}',
            'type' => 'World Enchantment',
            'supertypes' => ['World'],
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['G'],
            'text' => '',
        ], GameObject::BATTLEFIELD)->id;
        $tieB = $this->game->addCard(1, [
            'name' => 'Hall of Gemstone Test',
            'manaCost' => '{1}{G}{G}',
            'type' => 'World Enchantment',
            'supertypes' => ['World'],
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['G'],
            'text' => '',
        ], GameObject::BATTLEFIELD)->id;

        // Force identical timestamps via reflection to simulate simultaneous entry.
        $prop = new \ReflectionProperty(Game::class, 'objectTimestamps');
        $timestamps = $prop->getValue($this->game);
        $timestamps[$tieB] = $timestamps[$tieA];
        $prop->setValue($this->game, $timestamps);

        $this->game->pass(0);

        $this->assertSame(GameObject::GRAVEYARD, $this->zone($tieA));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($tieB));
    }

    public function testSelfSacrificeCostPaidBeforeActivationCompletesCr6022h(): void
    {
        $this->newGame();
        $this->game->setAutoPass(0, false);
        $this->game->setAutoPass(1, false);

        // A creature with BOTH a self-sacrifice activated ability AND a "Whenever you activate an ability" trigger.
        // Under CR 602.2h, sacrificing itself is a cost paid BEFORE the ability finishes being activated,
        // so it is already in the graveyard and MUST NOT trigger its own `you_activate` ability!
        $selfSac = $this->game->addCard(0, [
            'name' => 'Self-Sacrifice Watcher',
            'manaCost' => '{1}',
            'type' => 'Creature — Construct',
            'types' => ['Creature'],
            'subtypes' => ['Construct'],
            'colors' => [],
            'power' => '1',
            'toughness' => '1',
            'text' => "Sacrifice Self-Sacrifice Watcher: Self-Sacrifice Watcher deals 1 damage to any target.\nWhenever you activate an ability that isn't a mana ability, you gain 5 life.",
        ], GameObject::BATTLEFIELD)->id;
        $this->game->objects[$selfSac]->sick = false;

        $this->game->activate(0, $selfSac, 0, ['p:1']);

        // Already in graveyard immediately upon activation, and NO self-triggered life-gain ability on the stack!
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($selfSac));
        $this->assertCount(1, $this->game->stack);

        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame(19, $this->life(1));
        $this->assertSame(20, $this->life(0));
    }

    public function testManaAbilityDoesNotUseStackOrEmitStackEventsCr6053b(): void
    {
        $this->newGame();
        $this->game->enableEvents(true);
        $this->game->drainEvents();

        $sphere = $this->game->addCard(0, [
            'name' => 'Chromatic Sphere Test',
            'manaCost' => '{1}',
            'type' => 'Artifact',
            'types' => ['Artifact'],
            'subtypes' => [],
            'colors' => [],
            'text' => '{T}, Sacrifice Chromatic Sphere Test: Add {G}. Draw a card.',
        ], GameObject::BATTLEFIELD)->id;

        $handBefore = count($this->game->players[0]->hand);
        $this->game->activate(0, $sphere, 0);
        $events = $this->game->drainEvents();
        $eventTypes = array_column($events, 'type');

        $this->assertSame(GameObject::GRAVEYARD, $this->zone($sphere));
        $this->assertSame(1, $this->game->players[0]->manaPool->get('G'));
        $this->assertSame($handBefore + 1, count($this->game->players[0]->hand));
        $this->assertSame([], $this->game->stack);
        $this->assertNotContains(GameEvent::STACK_PUSHED, $eventTypes);
        $this->assertNotContains(GameEvent::STACK_RESOLVED, $eventTypes);
    }

    public function testLayer6GrantedKeywordsQualifyForLayer7cWithKeywordAnthemCr613(): void
    {
        $this->newGame();

        $bear = $this->battlefield(0, 'Grizzly Bears'); // 2/2, no printed flying
        $this->game->addCard(0, [
            'name' => 'Favorable Winds',
            'manaCost' => '{1}{U}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => 'Creatures you control with flying get +1/+1.',
        ], GameObject::BATTLEFIELD);

        // Negative control: without flying, bear stays 2/2.
        $this->assertSame(2, $this->game->power($this->game->objects[$bear]));
        $this->assertSame(2, $this->game->toughness($this->game->objects[$bear]));

        // Grant flying in Layer 6 via keyword counter -> now gets +1/+1 in Layer 7c (3/3)!
        $this->game->objects[$bear]->addCounters('flying', 1);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'flying'));
        $this->assertSame(3, $this->game->power($this->game->objects[$bear]));
        $this->assertSame(3, $this->game->toughness($this->game->objects[$bear]));

        // Also works when flying is granted by another Layer 6 anthem (e.g. Levitation).
        $bear2 = $this->battlefield(0, 'Grizzly Bears');
        $this->game->addCard(0, [
            'name' => 'Levitation',
            'manaCost' => '{2}{U}{U}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => 'Creatures you control have flying.',
        ], GameObject::BATTLEFIELD);

        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear2], 'flying'));
        $this->assertSame(3, $this->game->power($this->game->objects[$bear2]));
        $this->assertSame(3, $this->game->toughness($this->game->objects[$bear2]));
    }

    public function testLayer7bBasePtTimestampOrderingBetweenAuraAndUotCr6137(): void
    {
        $this->newGame();

        $bear = $this->battlefield(0, 'Grizzly Bears'); // 2/2

        // 1. UOT base P/T 1/1 is created FIRST (earlier timestamp).
        $uotTs = $this->game->timestampClock()->next();
        $this->game->objects[$bear]->untilEndOfTurn[] = [
            'power' => 0,
            'toughness' => 0,
            'keywords' => [],
            'base' => [1, 1],
            'ts' => $uotTs,
        ];
        $this->assertSame(1, $this->game->power($this->game->objects[$bear]));
        $this->assertSame(1, $this->game->toughness($this->game->objects[$bear]));

        // 2. Aura setting base P/T 4/4 attaches LATER (newer timestamp) -> Aura MUST win (4/4)!
        $aura = $this->game->addCard(0, [
            'name' => 'Gigantiform Test',
            'manaCost' => '{2}{G}',
            'type' => 'Enchantment — Aura',
            'types' => ['Enchantment'],
            'subtypes' => ['Aura'],
            'colors' => ['G'],
            'text' => "Enchant creature\nEnchanted creature has base power and toughness 4/4.",
        ], GameObject::BATTLEFIELD)->id;
        $this->game->objects[$aura]->attachedTo = $bear;
        $this->game->recordTimestamp($aura);

        $this->assertSame(4, $this->game->power($this->game->objects[$bear]));
        $this->assertSame(4, $this->game->toughness($this->game->objects[$bear]));

        // 3. Another UOT base P/T 0/2 is created AFTER the Aura -> newer UOT wins (0/2)!
        $this->game->objects[$bear]->untilEndOfTurn[] = [
            'power' => 0,
            'toughness' => 0,
            'keywords' => [],
            'base' => [0, 2],
            'ts' => $this->game->timestampClock()->next(),
        ];

        $this->assertSame(0, $this->game->power($this->game->objects[$bear]));
        $this->assertSame(2, $this->game->toughness($this->game->objects[$bear]));
    }

    public function testLiveGameMethodsConsultLayerBridgeForDependencyCardsCr613(): void
    {
        // 1. Humility (earlier) + Opalescence (later): live power(), toughness(), isCreature(), types(), hasKeyword()!
        $this->newGame();
        $humility = $this->game->addCard(0, [
            'name' => 'Humility',
            'manaCost' => '{2}{W}{W}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['W'],
            'text' => 'All creatures lose all abilities and have base power and toughness 1/1.',
        ], GameObject::BATTLEFIELD)->id;
        $this->game->addCard(1, [
            'name' => 'Opalescence',
            'manaCost' => '{2}{W}{W}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['W'],
            'text' => 'Each other non-Aura enchantment is a creature in addition to its other types and has base power and toughness each equal to its mana value.',
        ], GameObject::BATTLEFIELD);

        $humObj = $this->game->objects[$humility];
        $this->assertTrue($this->game->isCreature($humObj));
        $this->assertSame(4, $this->game->power($humObj));
        $this->assertSame(4, $this->game->toughness($humObj));
        $this->assertContains('Creature', $this->game->types($humObj));

        // 2. Blood Moon + Urborg: live subtypes() shows Mountain (NOT Swamp)!
        $this->newGame();
        $urborg = $this->game->addCard(1, [
            'name' => 'Urborg, Tomb of Yawgmoth',
            'manaCost' => null,
            'type' => 'Legendary Land',
            'supertypes' => ['Legendary'],
            'types' => ['Land'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'Each land is a Swamp in addition to its other land types.',
        ], GameObject::BATTLEFIELD)->id;
        $this->game->addCard(0, [
            'name' => 'Blood Moon',
            'manaCost' => '{2}{R}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['R'],
            'text' => 'Nonbasic lands are Mountains.',
        ], GameObject::BATTLEFIELD);

        $this->assertSame(['Mountain'], $this->game->subtypes($this->game->objects[$urborg]));

        // 3. Magus of the Moon + Dress Down: nonbasic stays Mountain, Magus loses flying counter/abilities!
        $this->newGame();
        $nonbasic = $this->game->addCard(1, [
            'name' => 'Breeding Pool',
            'manaCost' => null,
            'type' => 'Land — Forest Island',
            'types' => ['Land'],
            'subtypes' => ['Forest', 'Island'],
            'colors' => [],
            'text' => '',
        ], GameObject::BATTLEFIELD)->id;
        $serra = $this->game->addCard(0, [
            'name' => 'Serra Angel',
            'manaCost' => '{3}{W}{W}',
            'type' => 'Creature — Angel',
            'types' => ['Creature'],
            'subtypes' => ['Angel'],
            'colors' => ['W'],
            'power' => '4',
            'toughness' => '4',
            'text' => 'Flying, vigilance',
        ], GameObject::BATTLEFIELD)->id;
        $this->game->addCard(0, [
            'name' => 'Magus of the Moon',
            'manaCost' => '{2}{R}',
            'type' => 'Creature — Human Wizard',
            'types' => ['Creature'],
            'subtypes' => ['Human', 'Wizard'],
            'colors' => ['R'],
            'power' => '2',
            'toughness' => '2',
            'text' => 'Nonbasic lands are Mountains.',
        ], GameObject::BATTLEFIELD);
        $this->game->addCard(1, [
            'name' => 'Dress Down',
            'manaCost' => '{1}{U}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => 'Creatures lose all abilities.',
        ], GameObject::BATTLEFIELD);

        $this->assertSame(['Mountain'], $this->game->subtypes($this->game->objects[$nonbasic]));
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$serra], 'flying'));
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$serra], 'vigilance'));
    }

    public function testStrictCrLifeGainReplacementOrderCr6161(): void
    {
        // Case 1: Apply Tainted Remedy FIRST -> loses 4 life (no longer gaining life, so Boon Reflection doesn't double it).
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        $this->game->addCard(0, [
            'name' => 'Boon Reflection Test',
            'manaCost' => '{4}{W}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['W'],
            'text' => 'If you would gain life, you gain twice that much life instead.',
        ], GameObject::BATTLEFIELD);
        $this->game->addCard(1, [
            'name' => 'Tainted Remedy Test',
            'manaCost' => '{2}{B}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['B'],
            'text' => 'If an opponent would gain life, that player loses that much life instead.',
        ], GameObject::BATTLEFIELD);

        $heal = $this->game->addCard(0, [
            'name' => 'Heal Test',
            'manaCost' => '{0}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'You gain 4 life.',
        ], GameObject::HAND)->id;

        $this->game->cast(0, $heal);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame('replacement_order', $this->game->decision(0));
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('gain', $choice['event']);
        $this->assertCount(2, $choice['options']);

        $remedyKey = $this->findOptionByLabel($choice['labels'], 'Tainted Remedy Test');
        $this->game->chooseReplacementOrder(0, $choice['id'], $remedyKey);
        $this->assertSame(16, $this->life(0));

        // Case 2: Apply Boon Reflection FIRST -> doubles to 8, then Tainted Remedy turns it into losing 8 life!
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);
        $this->game->addCard(0, [
            'name' => 'Boon Reflection Test',
            'manaCost' => '{4}{W}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['W'],
            'text' => 'If you would gain life, you gain twice that much life instead.',
        ], GameObject::BATTLEFIELD);
        $this->game->addCard(1, [
            'name' => 'Tainted Remedy Test',
            'manaCost' => '{2}{B}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['B'],
            'text' => 'If an opponent would gain life, that player loses that much life instead.',
        ], GameObject::BATTLEFIELD);
        $heal2 = $this->game->addCard(0, [
            'name' => 'Heal Test',
            'manaCost' => '{0}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'You gain 4 life.',
        ], GameObject::HAND)->id;

        $this->game->cast(0, $heal2);
        $this->game->pass(0);
        $this->game->pass(1);

        $choice2 = $this->game->choiceAwaiting();
        $boonKey = $this->findOptionByLabel($choice2['labels'], 'Boon Reflection Test');
        $this->game->chooseReplacementOrder(0, $choice2['id'], $boonKey);
        $this->assertSame(12, $this->life(0));
    }

    public function testStrictCrDamageBecomesReplacementOrderCr6161(): void
    {
        // Furnace of Rath (times 2) + Torbran-style (+2) on 3 damage:
        // times first => (3 * 2) + 2 = 8; plus first => (3 + 2) * 2 = 10.
        foreach (['Furnace Test' => 12, 'Torbran Test' => 10] as $firstLabel => $expectedLife) {
            $this->newGame();
            $this->game->setRulesMode(Game::RULES_STRICT);

            $this->game->addCard(0, [
                'name' => 'Furnace Test',
                'manaCost' => '{1}{R}{R}{R}',
                'type' => 'Enchantment',
                'types' => ['Enchantment'],
                'subtypes' => [],
                'colors' => ['R'],
                'text' => 'If a source would deal damage to a permanent or player, it deals double that damage to that permanent or player instead.',
            ], GameObject::BATTLEFIELD);
            $this->game->addCard(0, [
                'name' => 'Torbran Test',
                'manaCost' => '{1}{R}{R}{R}',
                'type' => 'Enchantment',
                'types' => ['Enchantment'],
                'subtypes' => [],
                'colors' => ['R'],
                'text' => 'If a red source you control would deal damage to an opponent or a permanent an opponent controls, it deals that much damage plus 2 instead.',
            ], GameObject::BATTLEFIELD);

            $this->lands(0, 'Mountain', 1);
            $bolt = $this->hand(0, 'Lightning Bolt');
            $this->game->cast(0, $bolt, 0, ['p:1']);
            $this->game->pass(0);
            $this->game->pass(1);

            // Affected player is seat 1 (the player being dealt damage)!
            $this->assertSame('replacement_order', $this->game->decision(1));
            $choice = $this->game->choiceAwaiting();
            $this->assertSame('damage_becomes', $choice['event']);
            $this->assertCount(2, $choice['options']);

            $pick = $this->findOptionByLabel($choice['labels'], $firstLabel);
            $this->game->chooseReplacementOrder(1, $choice['id'], $pick);
            $this->assertSame($expectedLife, $this->life(1), "Order starting with {$firstLabel} should leave seat 1 at {$expectedLife} life.");
        }
    }

    public function testStrictCrTokenCreationAndEnterReplacementOrderCr6161(): void
    {
        // 1. Token creation replacement order (Doubling Season + Divine Visitation).
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        $this->game->addCard(0, [
            'name' => 'Doubling Test',
            'manaCost' => '{3}{W}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['W'],
            'text' => 'If an effect would create one or more tokens under your control, it creates twice that many of those tokens instead.',
        ], GameObject::BATTLEFIELD);
        $this->game->addCard(0, [
            'name' => 'Visitation Test',
            'manaCost' => '{3}{W}{W}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['W'],
            'text' => 'If one or more tokens would be created under your control, that many 4/4 white Angel creature tokens with flying and vigilance are created instead.',
        ], GameObject::BATTLEFIELD);

        $make = $this->game->addCard(0, [
            'name' => 'Raise Test',
            'manaCost' => '{0}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'Create a 1/1 white Soldier creature token.',
        ], GameObject::HAND)->id;

        $this->game->cast(0, $make);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame('replacement_order', $this->game->decision(0));
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('create', $choice['event']);
        $this->assertCount(2, $choice['options']);

        // PracticeBot handles replacement_order cleanly.
        $this->assertTrue(PracticeBot::act($this->game, 0));
        $angels = array_filter($this->game->permanents(0), fn (GameObject $o) => $o->name() === 'Angel Token');
        $this->assertCount(2, $angels);

        // 2. Enter-the-battlefield replacement order (Containment Priest vs Gather Specimens).
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        $this->game->addCard(1, [
            'name' => 'Containment Test',
            'manaCost' => '{1}{W}',
            'type' => 'Creature — Human Cleric',
            'types' => ['Creature'],
            'subtypes' => ['Human', 'Cleric'],
            'colors' => ['W'],
            'power' => '2',
            'toughness' => '2',
            'text' => "If a nontoken creature would enter and it wasn't cast, exile it instead.",
        ], GameObject::BATTLEFIELD);
        $this->game->addCard(1, [
            'name' => 'Specimens Test',
            'manaCost' => '{3}{U}{U}{U}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => 'If a creature would enter under an opponent\'s control, it enters under your control instead.',
        ], GameObject::BATTLEFIELD);

        $bear = $this->game->addCard(0, self::card('Grizzly Bears'), GameObject::GRAVEYARD)->id;
        $reanimate = $this->game->addCard(0, [
            'name' => 'Reanimate Test',
            'manaCost' => '{0}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'Return target creature card from your graveyard to the battlefield.',
        ], GameObject::HAND)->id;

        $this->game->cast(0, $reanimate, 0, ["o:{$bear}"]);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame('replacement_order', $this->game->decision(0));
        $enterChoice = $this->game->choiceAwaiting();
        $this->assertSame('enter', $enterChoice['event']);
        $this->assertCount(2, $enterChoice['options']);

        // Affected player (seat 0) chooses Containment Test -> exiled instead of opponent stealing it!
        $exileKey = $this->findOptionByLabel($enterChoice['labels'], 'Containment Test');
        $this->game->chooseReplacementOrder(0, $enterChoice['id'], $exileKey);
        $this->assertSame(GameObject::EXILE, $this->zone($bear));
    }

    public function testOptionalDragonRevealCr6012b(): void
    {
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        // Dragon in hand + spell with optional Dragon reveal.
        $this->game->addCard(0, [
            'name' => 'Shivan Dragon',
            'manaCost' => '{4}{R}{R}',
            'type' => 'Creature — Dragon',
            'types' => ['Creature'],
            'subtypes' => ['Dragon'],
            'colors' => ['R'],
            'power' => '5',
            'toughness' => '5',
            'text' => 'Flying',
        ], GameObject::HAND);

        $this->battlefield(1, 'Grizzly Bears');
        $roar = $this->game->addCard(0, [
            'name' => 'Foul-Tongue Invocation Test',
            'manaCost' => '{2}{B}',
            'type' => 'Instant',
            'types' => ['Instant'],
            'subtypes' => [],
            'colors' => ['B'],
            'text' => "As an additional cost to cast this spell, you may reveal a Dragon card from your hand.\nTarget player sacrifices a creature. If you revealed a Dragon card or controlled a Dragon as you cast this spell, you gain 4 life.",
        ], GameObject::HAND)->id;

        $this->lands(0, 'Swamp', 3);

        // In RULES_STRICT, casting without opting in does NOT force-reveal the Dragon!
        $this->game->cast(0, $roar, 0, ['p:1']);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertSame(20, $this->life(0));

        // Casting with `reveal => true` DOES reveal the Dragon and gains 4 life!
        $this->battlefield(1, 'Grizzly Bears');
        $roar2 = $this->game->addCard(0, [
            'name' => 'Foul-Tongue Invocation Test',
            'manaCost' => '{2}{B}',
            'type' => 'Instant',
            'types' => ['Instant'],
            'subtypes' => [],
            'colors' => ['B'],
            'text' => "As an additional cost to cast this spell, you may reveal a Dragon card from your hand.\nTarget player sacrifices a creature. If you revealed a Dragon card or controlled a Dragon as you cast this spell, you gain 4 life.",
        ], GameObject::HAND)->id;
        $this->lands(0, 'Swamp', 3);
        $this->game->cast(0, $roar2, 0, ['p:1'], ['reveal' => true]);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertSame(24, $this->life(0));
    }

    public function testStrictCrOptionalPactPaymentWithPlatinumAngelCr6035(): void
    {
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        // Seat 0 has Platinum Angel ("You can't lose the game") AND enough mana to pay the Pact.
        $this->game->addCard(0, [
            'name' => 'Platinum Angel',
            'manaCost' => '{7}',
            'type' => 'Artifact Creature — Angel',
            'types' => ['Artifact', 'Creature'],
            'subtypes' => ['Angel'],
            'colors' => [],
            'power' => '4',
            'toughness' => '4',
            'text' => "Flying\nYou can't lose the game and your opponents can't win the game.",
        ], GameObject::BATTLEFIELD);
        $island1 = $this->battlefield(0, 'Island');
        $island2 = $this->battlefield(0, 'Island');

        // Queue a Pact due on seat 0's next upkeep (turn 3).
        $prop = new \ReflectionProperty(Game::class, 'pacts');
        $prop->setValue($this->game, [[
            'seat' => 0,
            'turn' => 1,
            'cost' => '{U}{U}',
            'name' => 'Pact of Negation',
            'lose' => true,
        ]]);

        $this->passUntil(Step::Upkeep, 3);

        // CR 603.5: Player is asked whether to pay, NOT force-tapped!
        $this->assertSame('pact_payment', $this->game->decision(0));
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['pay', 'decline'], $choice['options']);

        // Decline via GameCommandDispatcher -> keeps lands untapped AND does not lose because of Platinum Angel!
        $res = GameCommandDispatcher::dispatch($this->game, 0, [
            'type' => 'choose',
            'kind' => 'pact_payment',
            'choiceId' => $choice['id'],
            'value' => 'decline',
        ]);
        $this->assertTrue($res['ok'], $res['message'] ?? '');
        $this->assertSame(Game::PLAYING, $this->game->stage);
        $this->assertFalse($this->game->objects[$island1]->tapped);
        $this->assertFalse($this->game->objects[$island2]->tapped);
    }

    public function testTrampleDeathtouchIndestructibleLethalAssignmentCr7022cAnd70219b(): void
    {
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        $attacker = $this->game->addCard(0, [
            'name' => 'Glissa Trample Test',
            'manaCost' => '{2}{B}{G}',
            'type' => 'Creature — Zombie Elf',
            'types' => ['Creature'],
            'subtypes' => ['Zombie', 'Elf'],
            'colors' => ['B', 'G'],
            'power' => '4',
            'toughness' => '4',
            'text' => 'Deathtouch, trample',
        ], GameObject::BATTLEFIELD)->id;
        $this->game->objects[$attacker]->sick = false;

        $blockerA = $this->game->addCard(1, [
            'name' => 'Darksteel Wall A',
            'manaCost' => '{3}',
            'type' => 'Artifact Creature — Golem',
            'types' => ['Artifact', 'Creature'],
            'subtypes' => ['Golem'],
            'colors' => [],
            'power' => '0',
            'toughness' => '5',
            'text' => 'Indestructible',
        ], GameObject::BATTLEFIELD)->id;
        $blockerB = $this->game->addCard(1, [
            'name' => 'Darksteel Wall B',
            'manaCost' => '{3}',
            'type' => 'Artifact Creature — Golem',
            'types' => ['Artifact', 'Creature'],
            'subtypes' => ['Golem'],
            'colors' => [],
            'power' => '0',
            'toughness' => '5',
            'text' => 'Indestructible',
        ], GameObject::BATTLEFIELD)->id;

        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->game->declareBlockers(1, [$blockerA => $attacker, $blockerB => $attacker]);
        $this->game->pass(0);
        $this->game->pass(1);

        $choice = $this->game->choiceAwaiting();
        $this->assertSame('combat_damage', $choice['type']);
        // CR 702.2c + 702.19b: 1 damage from deathtouch is lethal even to 0/5 indestructible blockers!
        $this->assertSame(1, $choice['lethal']["o:{$blockerA}"]);
        $this->assertSame(1, $choice['lethal']["o:{$blockerB}"]);

        $this->game->assignCombatDamage(0, $choice['id'], [
            "o:{$blockerA}" => 1,
            "o:{$blockerB}" => 1,
            'p:1' => 2,
        ]);

        $this->assertSame(18, $this->life(1));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($blockerA));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($blockerB));
    }

    public function testFaceDownPermanentRevealedAtGameEndCr7089(): void
    {
        $this->newGame();

        $morph = $this->game->addCard(0, self::card('Grizzly Bears'), GameObject::BATTLEFIELD)->id;
        $this->game->objects[$morph]->hide('face down');

        // Deal lethal damage to opponent to end the game via SBA.
        $this->game->players[1]->life = 0;
        $this->game->pass(0);

        $this->assertSame(Game::OVER, $this->game->stage);
        $this->assertStringContainsString('Grizzly Bears', implode("\n", $this->game->log));
    }

    /** @param array<string, string> $labels */
    private function findOptionByLabel(array $labels, string $needle): string
    {
        foreach ($labels as $key => $label) {
            if (str_contains($label, $needle)) {
                return $key;
            }
        }
        $this->fail("Could not find replacement option containing '{$needle}' in: ".implode(', ', $labels));
    }
}
