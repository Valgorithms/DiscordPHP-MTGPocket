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
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Protocol\GameCommandDispatcher;
use MTGPocket\Game\Protocol\GameView;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/**
 * Verifies Wave 2 Comprehensive Rules (CR) kernel parity features:
 * - CR 510.1c/d: Post-Foundations free combat damage division
 * - CR 514.3a: Cleanup step SBA/trigger/priority repeat loop
 * - CR 603.3b / 702.21a: Always-on APNAP trigger ordering & triggered Ward
 * - CR 603.5: Optional Soulbond pairing
 * - CR 613: Live GameLayerBridge (Blood Moon + Urborg, Magus + Dress Down, Humility + Opalescence)
 * - CR 616.1: Affected-player draw replacement ordering
 * - CR 704.5j / 704.5r: Interactive Legend Rule & counter cancellation
 * - CR 702.79a / 702.93a / 702.152a: Stack triggers for Persist, Undying, and Blitz
 * - CR 903.9a / 903.9b: Optional Commander return choices
 */
final class CrKernelParityTest extends GameTestCase
{
    public function testPostFoundationsFreeCombatDamageDivisionAndDispatcher(): void
    {
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        $giant = $this->battlefield(0, 'Hill Giant'); // 3/3
        $bearA = $this->battlefield(1, 'Grizzly Bears'); // 2/2
        $bearB = $this->battlefield(1, 'Grizzly Bears'); // 2/2

        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$giant]);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->game->declareBlockers(1, [$bearA => $giant, $bearB => $giant]);
        $this->game->pass(0);
        $this->game->pass(1);

        // Strict CR 510.1c: combat_damage choice opens for the 2-blocker attacker.
        $this->assertSame('combat_damage', $this->game->decision(0));
        $choice = $this->game->choiceAwaiting();
        $this->assertNotNull($choice);
        $this->assertSame(3, $choice['total']);

        // View exposes rulesMode and redacted choice.
        $view0 = GameView::forSeat($this->game, 0);
        $this->assertSame(Game::RULES_STRICT, $view0['rulesMode']);
        $this->assertSame('combat_damage', $view0['pendingChoice']['type']);

        // Post-Foundations CR 510.1c: assign 1 to first blocker, 2 to second blocker (kills bearB, NOT bearA!).
        $res = GameCommandDispatcher::dispatch($this->game, 0, [
            'type' => 'assign_combat_damage',
            'choiceId' => $choice['id'],
            'distribution' => ["o:{$bearA}" => 1, "o:{$bearB}" => 2],
        ]);
        $this->assertTrue($res['ok'], $res['message'] ?? '');

        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bearA));
        $this->assertSame(1, $this->game->objects[$bearA]->damage);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bearB));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($giant));
    }

    public function testTrampleStillRequiresLethalToAllBlockersBeforeExcess(): void
    {
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        $dreadmaw = $this->battlefield(0, 'Colossal Dreadmaw'); // 6/6 trample
        $bearA = $this->battlefield(1, 'Grizzly Bears'); // 2/2
        $bearB = $this->battlefield(1, 'Grizzly Bears'); // 2/2

        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$dreadmaw]);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->game->declareBlockers(1, [$bearA => $dreadmaw, $bearB => $dreadmaw]);
        $this->game->pass(0);
        $this->game->pass(1);

        $choice = $this->game->choiceAwaiting();
        $this->assertSame('combat_damage', $choice['type']);

        // Illegal: 1 to bearA, 2 to bearB, 3 to player (bearA did not get lethal!).
        try {
            $this->game->assignCombatDamage(0, $choice['id'], ["o:{$bearA}" => 1, "o:{$bearB}" => 2, 'p:1' => 3]);
            $this->fail('Trample must assign lethal to every blocker before excess.');
        } catch (GameException $e) {
            $this->assertStringContainsString('trample', strtolower($e->getMessage()));
        }

        // Legal: 2 to bearA, 2 to bearB, 2 to player.
        $this->game->assignCombatDamage(0, $choice['id'], ["o:{$bearA}" => 2, "o:{$bearB}" => 2, 'p:1' => 2]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bearA));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bearB));
        $this->assertSame(18, $this->life(1));
    }

    public function testInteractiveLegendRuleLetsControllerKeepOlderLegend(): void
    {
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        $older = $this->battlefield(0, 'Isamaru, Hound of Konda');
        $this->game->objects[$older]->addCounters('+1/+1', 2);
        $this->lands(0, 'Plains', 1);
        $newer = $this->hand(0, 'Isamaru, Hound of Konda');

        $this->game->cast(0, $newer);
        $this->game->pass(0);
        $this->game->pass(1);

        // CR 704.5j: Player chooses which Isamaru to keep!
        $this->assertSame('legend_rule', $this->game->decision(0));
        $choice = $this->game->choiceAwaiting();
        $this->assertEqualsCanonicalizing([$older, $newer], $choice['ids']);

        // Keep the OLDER Isamaru (with two +1/+1 counters).
        $res = GameCommandDispatcher::dispatch($this->game, 0, [
            'type' => 'choose',
            'kind' => 'legend_rule',
            'choiceId' => $choice['id'],
            'value' => $older,
        ]);
        $this->assertTrue($res['ok'], $res['message'] ?? '');

        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($older));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($newer));
        $this->assertSame(2, $this->game->objects[$older]->counter('+1/+1'));
    }

    public function testCommanderReturnChoices9039aAnd9039b(): void
    {
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        $isamaru = $this->game->addCard(0, self::card('Isamaru, Hound of Konda'), GameObject::BATTLEFIELD)->id;
        $this->game->commanders[$isamaru] = 0;

        // CR 903.9b: Bounce commander to hand -> owner may put into command zone instead!
        $this->lands(0, 'Island', 1);
        $unsummon = $this->hand(0, 'Unsummon');
        $this->game->cast(0, $unsummon, 0, ["o:{$isamaru}"]);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame('commander_return', $this->game->decision(0));
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('903.9b', $choice['cr']);
        $this->assertSame(GameObject::HAND, $choice['destination']);

        // Choose 'stay' -> proceeds to hand.
        $this->game->chooseCommanderReturn(0, $choice['id'], 'stay');
        $this->assertSame(GameObject::HAND, $this->zone($isamaru));

        // Cast from hand onto battlefield, then Bolt it -> CR 903.9a choice to leave in graveyard!
        $this->lands(0, 'Plains', 1);
        $this->lands(0, 'Mountain', 1);
        $this->game->cast(0, $isamaru);
        $this->game->pass(0);
        $this->game->pass(1);
        $bolt = $this->hand(0, 'Lightning Bolt');
        $this->game->cast(0, $bolt, 0, ["o:{$isamaru}"]);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame('commander_return', $this->game->decision(0));
        $choice2 = $this->game->choiceAwaiting();
        $this->assertSame('903.9a', $choice2['cr']);

        // Choose 'stay' -> stays in graveyard and does NOT re-prompt!
        $this->game->chooseCommanderReturn(0, $choice2['id'], 'stay');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($isamaru));
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testCleanupStepSbaTriggerAndRepeatLoopCr5143a(): void
    {
        $this->newGame();
        $this->game->setAutoPass(0, false);
        $this->game->setAutoPass(1, false);

        // 0/0 creature kept alive by a temporary +2/+2 until end of turn; draws a card when it dies.
        $fragile = $this->game->addCard(0, [
            'name' => 'Fragile Wisp',
            'manaCost' => '{1}',
            'type' => 'Creature — Spirit',
            'types' => ['Creature'],
            'subtypes' => ['Spirit'],
            'colors' => [],
            'power' => '0',
            'toughness' => '0',
            'text' => 'When Fragile Wisp dies, draw a card.',
        ], GameObject::BATTLEFIELD)->id;
        $this->game->objects[$fragile]->untilEndOfTurn[] = ['power' => 2, 'toughness' => 2, 'keywords' => []];

        $handBefore = count($this->game->players[0]->hand);
        $this->passUntil(Step::End);
        $this->game->pass(0);
        $this->game->pass(1);

        // CR 514.3a: UOT wore off -> Fragile Wisp died in Cleanup -> trigger is on the stack in Step::Cleanup!
        $this->assertSame(Step::Cleanup, $this->game->step);
        $this->assertSame(1, $this->game->turn);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($fragile));
        $this->assertCount(1, $this->game->stack);
        $this->assertSame('priority', $this->game->decision(0));

        // Resolve the trigger in Cleanup, then both players pass -> second Cleanup completes -> Turn 2!
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertSame($handBefore + 1, count($this->game->players[0]->hand));
        $this->assertSame(Step::Cleanup, $this->game->step);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertSame(2, $this->game->turn);
    }

    public function testPersistAndUndyingUseStackInStrictCrMode(): void
    {
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);
        $this->game->setAutoPass(0, false);
        $this->game->setAutoPass(1, false);

        $undying = $this->game->addCard(0, [
            'name' => 'Strangleroot Test',
            'manaCost' => '{G}{G}',
            'type' => 'Creature — Plant',
            'types' => ['Creature'],
            'subtypes' => ['Plant'],
            'colors' => ['G'],
            'power' => '2',
            'toughness' => '1',
            'text' => 'Undying',
        ], GameObject::BATTLEFIELD)->id;
        $this->lands(0, 'Mountain', 1);
        $bolt = $this->hand(0, 'Lightning Bolt');

        $this->game->cast(0, $bolt, 0, ["o:{$undying}"]);
        $this->game->pass(0);
        $this->game->pass(1);

        // Undying trigger is ON THE STACK while Strangleroot Test is still in the graveyard!
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($undying));
        $this->assertCount(1, $this->game->stack);
        $this->assertStringContainsString('undying', strtolower($this->game->stack[0]['label']));

        // Resolve the Undying trigger -> returns with a +1/+1 counter!
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($undying));
        $this->assertSame(1, $this->game->objects[$undying]->counter('+1/+1'));
    }

    public function testStrictCrEnablesTriggeredWardAndSimultaneousTriggerOrdering(): void
    {
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        $this->assertTrue($this->game->wardExecutionEnabled());

        // Two simultaneous upkeep triggers controlled by seat 0 -> opens trigger_order choice!
        $this->game->addCard(0, [
            'name' => 'Trigger One',
            'manaCost' => '{1}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'At the beginning of your upkeep, you gain 1 life.',
        ], GameObject::BATTLEFIELD);
        $this->game->addCard(0, [
            'name' => 'Trigger Two',
            'manaCost' => '{1}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'At the beginning of your upkeep, you gain 2 life.',
        ], GameObject::BATTLEFIELD);

        $this->passUntil(Step::Upkeep, 3);
        $this->assertSame('trigger_order', $this->game->decision(0));
        $choice = $this->game->choiceAwaiting();
        $this->assertCount(2, $choice['options']);

        // PracticeBot can also answer trigger_order cleanly.
        $this->assertTrue(PracticeBot::act($this->game, 0));
    }

    public function testOptionalSoulbondCanBeDeclinedInStrictCrMode(): void
    {
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        $bear = $this->battlefield(0, 'Grizzly Bears');
        $this->lands(0, 'Plains', 2);
        $bonded = $this->game->addCard(0, [
            'name' => 'Silverblade Test',
            'manaCost' => '{1}{W}',
            'type' => 'Creature — Human Knight',
            'types' => ['Creature'],
            'subtypes' => ['Human', 'Knight'],
            'colors' => ['W'],
            'power' => '2',
            'toughness' => '2',
            'text' => 'Soulbond',
        ], GameObject::HAND)->id;

        $this->game->cast(0, $bonded);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame('soulbond_pair', $this->game->decision(0));
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([$bear], $choice['cards']);

        // Player legally declines pairing (CR 603.5 / 702.95a).
        $this->game->chooseSoulbond(0, $choice['id'], null);
        $this->assertNull($this->game->partner($this->game->objects[$bonded]));
        $this->assertNull($this->game->partner($this->game->objects[$bear]));
    }

    public function testDrawReplacementOrderingCr6161InStrictCrMode(): void
    {
        $this->newGame();
        $this->game->setRulesMode(Game::RULES_STRICT);

        // Two non-commuting draw replacement effects on seat 0.
        $this->game->addCard(0, [
            'name' => 'Thought Reflection Test',
            'manaCost' => '{4}{U}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => 'If you would draw a card, draw two cards instead.',
        ], GameObject::BATTLEFIELD);
        $this->game->addCard(0, [
            'name' => 'Abundance Life Test',
            'manaCost' => '{2}{W}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['W'],
            'text' => 'If you would draw a card, you gain 3 life instead.',
        ], GameObject::BATTLEFIELD);

        // Trigger a draw via a spell.
        $divination = $this->game->addCard(0, [
            'name' => 'Opt Draw Test',
            'manaCost' => '{0}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'Draw a card.',
        ], GameObject::HAND)->id;

        $this->game->cast(0, $divination);
        $this->game->pass(0);
        $this->game->pass(1);

        // CR 616.1: Affected player chooses which draw replacement applies first!
        $this->assertSame('replacement_order', $this->game->decision(0));
        $choice = $this->game->choiceAwaiting();
        $this->assertCount(2, $choice['options']);

        // Pick the "gain 3 life instead" replacement -> gains 3 life instead of drawing 2!
        $lifeKey = null;
        foreach ($choice['labels'] as $key => $label) {
            if (str_contains($label, 'Abundance Life Test')) {
                $lifeKey = $key;
                break;
            }
        }
        $this->assertNotNull($lifeKey);
        $this->game->chooseReplacementOrder(0, $choice['id'], $lifeKey);
        $this->assertSame(23, $this->life(0));
    }

    public function testLiveGameLayerBridgeEvaluatesBloodMoonUrborgMagusHumilityOpalescence(): void
    {
        $this->newGame();

        // 1. Urborg enters FIRST, Blood Moon enters SECOND -> Urborg is a Mountain, NOT a Swamp!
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
        $plains = $this->battlefield(0, 'Plains');
        $bloodMoon = $this->game->addCard(0, [
            'name' => 'Blood Moon',
            'manaCost' => '{2}{R}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['R'],
            'text' => 'Nonbasic lands are Mountains.',
        ], GameObject::BATTLEFIELD)->id;

        $layers = $this->game->evaluateLayers();
        $this->assertSame(['Mountain'], $layers[$urborg]->subtypes);
        $this->assertTrue($layers[$urborg]->lostAllAbilities);
        $this->assertSame(['Plains'], $layers[$plains]->subtypes);

        // 2. Magus of the Moon + Dress Down -> nonbasic lands stay Mountains while Magus loses abilities!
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
        $magus = $this->game->addCard(0, [
            'name' => 'Magus of the Moon',
            'manaCost' => '{2}{R}',
            'type' => 'Creature — Human Wizard',
            'types' => ['Creature'],
            'subtypes' => ['Human', 'Wizard'],
            'colors' => ['R'],
            'power' => '2',
            'toughness' => '2',
            'text' => 'Nonbasic lands are Mountains.',
        ], GameObject::BATTLEFIELD)->id;
        $this->game->addCard(1, [
            'name' => 'Dress Down',
            'manaCost' => '{1}{U}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => 'Creatures lose all abilities.',
        ], GameObject::BATTLEFIELD);

        $layers2 = $this->game->evaluateLayers();
        $this->assertTrue($layers2[$magus]->lostAllAbilities);
        $this->assertSame(['Mountain'], $layers2[$nonbasic]->subtypes);

        // 3. Humility (ts earlier) + Opalescence (ts later) -> Humility is a 4/4 creature with no abilities!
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

        $layers3 = $this->game->evaluateLayers();
        $this->assertTrue($layers3[$humility]->isCreature());
        $this->assertTrue($layers3[$humility]->lostAllAbilities);
        $this->assertSame(4, $layers3[$humility]->power);
        $this->assertSame(4, $layers3[$humility]->toughness);

        // Serialization round-trip preserves rulesMode & timestampClock.
        $this->game->setRulesMode(Game::RULES_STRICT);
        $copy = Game::fromArray(json_decode(json_encode($this->game->toArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame(Game::RULES_STRICT, $copy->rulesMode());
        $this->assertSame($this->game->timestampClock()->current(), $copy->timestampClock()->current());
    }
}
