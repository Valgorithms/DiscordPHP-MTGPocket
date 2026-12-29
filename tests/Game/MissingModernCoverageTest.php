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

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Positive and negative-control runtime gameplay tests for newly supported
 * Modern cards and reusable engine mechanisms.
 */
final class MissingModernCoverageTest extends GameTestCase
{
    public function testTrampleOverPlaneswalkersDealsExcessToControllerAndNormalTrampleDoesNot(): void
    {
        // Positive: Thrasta, Tempest's Roar (7/7 with trample over planeswalkers) attacks a 3-loyalty PW.
        $this->newGame();
        $thrasta = $this->game->addCard(0, [
            'name' => "Thrasta, Tempest's Roar",
            'manaCost' => '{10}{G}{G}',
            'type' => 'Legendary Creature — Dinosaur',
            'types' => ['Creature'],
            'supertypes' => ['Legendary'],
            'subtypes' => ['Dinosaur'],
            'colors' => ['G'],
            'power' => '7',
            'toughness' => '7',
            'text' => "This spell costs {3} less to cast for each other spell cast this turn.\nTrample, haste, trample over planeswalkers\nThrasta has hexproof as long as it entered this turn.",
        ], GameObject::BATTLEFIELD)->id;
        $this->assertSame([], $this->game->objects[$thrasta]->printed()->unsupported);

        $pw = $this->game->addCard(1, [
            'name' => 'Test Walker',
            'manaCost' => '{2}{W}',
            'type' => 'Legendary Planeswalker — Test',
            'types' => ['Planeswalker'],
            'supertypes' => ['Legendary'],
            'subtypes' => ['Test'],
            'colors' => ['W'],
            'loyalty' => '3',
            'text' => '',
        ], GameObject::BATTLEFIELD)->id;

        $this->game->objects[$thrasta]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$thrasta], [$thrasta => $pw]);
        $this->passUntil(Step::PostcombatMain);

        $this->assertSame(GameObject::GRAVEYARD, $this->zone($pw), 'Planeswalker should die from 3 loyalty damage.');
        $this->assertSame(16, $this->life(1), '4 excess trample-over-planeswalkers damage should hit controller.');

        // Negative control: normal Trample does NOT spill over a planeswalker to its controller.
        $this->newGame();
        $trampler = $this->game->addCard(0, [
            'name' => 'Normal Trampler',
            'manaCost' => '{4}{G}',
            'type' => 'Creature — Beast',
            'types' => ['Creature'],
            'subtypes' => ['Beast'],
            'colors' => ['G'],
            'power' => '7',
            'toughness' => '7',
            'text' => 'Trample',
        ], GameObject::BATTLEFIELD)->id;
        $pw2 = $this->game->addCard(1, [
            'name' => 'Test Walker',
            'manaCost' => '{2}{W}',
            'type' => 'Legendary Planeswalker — Test',
            'types' => ['Planeswalker'],
            'supertypes' => ['Legendary'],
            'subtypes' => ['Test'],
            'colors' => ['W'],
            'loyalty' => '3',
            'text' => '',
        ], GameObject::BATTLEFIELD)->id;

        $this->game->objects[$trampler]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$trampler], [$trampler => $pw2]);
        $this->passUntil(Step::PostcombatMain);

        $this->assertSame(GameObject::GRAVEYARD, $this->zone($pw2));
        $this->assertSame(20, $this->life(1), 'Normal trample must not spill over a planeswalker onto its controller.');
    }

    public function testWerewolfPackLeaderShedsHumanSubtypeUntilEndOfTurn(): void
    {
        $this->newGame();
        $wolf = $this->game->addCard(0, [
            'name' => 'Werewolf Pack Leader',
            'manaCost' => '{G}{G}',
            'type' => 'Creature — Human Werewolf',
            'types' => ['Creature'],
            'subtypes' => ['Human', 'Werewolf'],
            'colors' => ['G'],
            'power' => '3',
            'toughness' => '3',
            'text' => "Pack tactics — Whenever Werewolf Pack Leader attacks, if you attacked with creatures with total power 6 or greater this combat, draw a card.\n{3}{G}: Until end of turn, Werewolf Pack Leader has base power and toughness 5/3, gains trample, and isn't a Human.",
        ], GameObject::BATTLEFIELD)->id;

        $this->assertSame([], $this->game->objects[$wolf]->printed()->unsupported);
        // Negative control before activation: 3/3 Human Werewolf without trample.
        $this->assertContains('Human', $this->game->objects[$wolf]->definition()->subtypes);
        $this->assertSame(3, $this->game->objects[$wolf]->definition()->power);

        $this->lands(0, 'Forest', 4);
        $this->game->activate(0, $wolf, 0);
        $this->game->pass(0);
        $this->game->pass(1);

        $def = $this->game->objects[$wolf]->definition();
        $this->assertSame(5, $def->power);
        $this->assertSame(3, $def->toughness);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$wolf], 'trample'));
        $this->assertNotContains('Human', $def->subtypes, 'Werewolf Pack Leader must shed Human subtype.');
        $this->assertContains('Werewolf', $def->subtypes, 'Werewolf subtype must remain.');
    }

    public function testAsmoranomardicadaistinaculdacarConditionalCastAndSelfDamage(): void
    {
        $this->newGame();
        $asmora = $this->game->addCard(0, [
            'name' => 'Asmoranomardicadaistinaculdacar',
            'manaCost' => '',
            'type' => 'Legendary Creature — Human Wizard',
            'types' => ['Creature'],
            'supertypes' => ['Legendary'],
            'subtypes' => ['Human', 'Wizard'],
            'colors' => ['B', 'R'],
            'power' => '3',
            'toughness' => '3',
            'text' => "As long as you've discarded a card this turn, you may pay {B/R} to cast this spell.\nWhen Asmoranomardicadaistinaculdacar enters, you may search your library for a card named The Underworld Cookbook, reveal it, put it into your hand, then shuffle.\nSacrifice two Foods: Target creature deals 6 damage to itself.",
        ], GameObject::HAND)->id;

        $this->assertSame([], $this->game->objects[$asmora]->printed()->unsupported);
        $this->lands(0, 'Mountain', 1);

        // Negative control: cannot cast Asmora before discarding a card this turn.
        $cantCast = false;
        try {
            $this->game->cast(0, $asmora, 0, [], ['alt' => 'conditional']);
        } catch (\MTGPocket\Game\GameException) {
            $cantCast = true;
        }
        $this->assertTrue($cantCast, 'Asmora must not be castable before discarding a card this turn.');

        // Discard a card this turn via a looting spell.
        $fodder = $this->hand(0, 'Plains');
        $discarder = $this->game->addCard(0, [
            'name' => 'Quick Discard',
            'manaCost' => '{0}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'Discard a card.',
        ], GameObject::HAND)->id;
        $this->game->cast(0, $discarder);
        $this->game->pass(0);
        $this->game->pass(1);
        if (($choice = $this->game->choiceAwaiting()) !== null && $choice['type'] === 'discard') {
            $this->game->discard(0, [$fodder]);
        }

        // Now Asmora can be cast for {B/R} via alt: 'conditional'.
        $this->game->cast(0, $asmora, 0, [], ['alt' => 'conditional']);
        $this->game->pass(0);
        $this->game->pass(1);
        // Resolve ETB optional search (decline).
        $this->game->pass(0);
        $this->game->pass(1);
        if (($choice = $this->game->choiceAwaiting()) !== null && $choice['type'] === 'optional_cost') {
            $this->game->chooseOptional(0, $choice['id'], false);
        }
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($asmora));

        // Put two Foods and an opponent 6/6 creature on the battlefield.
        $foodCard = [
            'name' => 'Food',
            'type' => 'Token Artifact — Food',
            'types' => ['Artifact'],
            'subtypes' => ['Food'],
            'colors' => [],
            'token' => true,
            'text' => '{2}, {T}, Sacrifice this artifact: You gain 3 life.',
        ];
        $this->game->addCard(0, $foodCard, GameObject::BATTLEFIELD);
        $this->game->addCard(0, $foodCard, GameObject::BATTLEFIELD);
        $target = $this->game->addCard(1, [
            'name' => 'Six-Six Beast',
            'manaCost' => '{4}{G}{G}',
            'type' => 'Creature — Beast',
            'types' => ['Creature'],
            'subtypes' => ['Beast'],
            'colors' => ['G'],
            'power' => '6',
            'toughness' => '6',
            'text' => 'Lifelink',
        ], GameObject::BATTLEFIELD)->id;

        $this->game->activate(0, $asmora, 0, ["o:{$target}"]);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame(GameObject::GRAVEYARD, $this->zone($target), 'Target 6/6 should die from dealing 6 damage to itself.');
        $this->assertSame(26, $this->life(1), 'Because the creature dealt the 6 damage to itself, its lifelink must trigger for its controller.');
    }

    public function testWolverineHealsPreviousDamageOnNewDamageButDiesToSingleLethalHit(): void
    {
        $this->newGame();
        $wolvie = $this->game->addCard(0, [
            'name' => 'Wolverine, Fierce Fighter',
            'manaCost' => '{1}{G}',
            'type' => 'Legendary Creature — Mutant Hero',
            'types' => ['Creature'],
            'supertypes' => ['Legendary'],
            'subtypes' => ['Mutant', 'Hero'],
            'colors' => ['G'],
            'power' => '3',
            'toughness' => '3',
            'text' => 'If damage would be dealt to Wolverine, instead that damage is dealt, but all other damage already dealt to it is healed.',
        ], GameObject::BATTLEFIELD)->id;

        $this->assertSame([], $this->game->objects[$wolvie]->printed()->unsupported);
        $this->lands(0, 'Mountain', 3);

        // Two Shocks (2 damage each) in the same turn: second Shock heals the first 2, leaving 2 marked damage -> survives!
        $shock1 = $this->hand(0, 'Shock');
        $shock2 = $this->hand(0, 'Shock');
        $this->game->cast(0, $shock1, 0, ["o:{$wolvie}"]);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertSame(2, $this->game->objects[$wolvie]->damage);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($wolvie));

        $this->game->cast(0, $shock2, 0, ["o:{$wolvie}"]);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertSame(2, $this->game->objects[$wolvie]->damage, 'Prior 2 damage must be healed before marking the new 2 damage.');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($wolvie));

        // Negative control: a single 3-damage Lightning Bolt kills Wolverine.
        $bolt = $this->hand(0, 'Lightning Bolt');
        $this->game->cast(0, $bolt, 0, ["o:{$wolvie}"]);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($wolvie), 'Single lethal 3-damage hit must still destroy Wolverine.');
    }

    public function testArcanumWingsAuraSwapExchangesWithAuraInHand(): void
    {
        $this->newGame();
        $bear = $this->battlefield(0, 'Grizzly Bears');
        $wings = $this->game->addCard(0, [
            'name' => 'Arcanum Wings',
            'manaCost' => '{1}{U}',
            'type' => 'Enchantment — Aura',
            'types' => ['Enchantment'],
            'subtypes' => ['Aura'],
            'colors' => ['U'],
            'text' => "Enchant creature\nEnchanted creature has flying.\nAura swap {2}{U}",
        ], GameObject::BATTLEFIELD)->id;
        $this->game->objects[$wings]->attachedTo = $bear;

        $this->assertSame([], $this->game->objects[$wings]->printed()->unsupported);

        $bigAura = $this->game->addCard(0, [
            'name' => 'Colossal Aura',
            'manaCost' => '{5}{G}',
            'type' => 'Enchantment — Aura',
            'types' => ['Enchantment'],
            'subtypes' => ['Aura'],
            'colors' => ['G'],
            'text' => "Enchant creature\nEnchanted creature gets +5/+5.",
        ], GameObject::HAND)->id;

        $this->lands(0, 'Island', 3);
        $this->game->activate(0, $wings, 0);
        $this->game->pass(0);
        $this->game->pass(1);

        $choice = $this->game->choiceAwaiting();
        $this->assertNotNull($choice);
        $this->assertSame('pick', $choice['type']);
        $this->assertContains($bigAura, $choice['cards']);

        $this->game->choosePick(0, $choice['id'], $bigAura);

        $this->assertSame(GameObject::HAND, $this->zone($wings), 'Arcanum Wings should return to hand.');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bigAura), 'Swapped Aura should enter battlefield.');
        $this->assertSame($bear, $this->game->objects[$bigAura]->attachedTo, 'Swapped Aura should be attached to the same creature.');
    }

    public function testTomBombadilTriggersOnlyOnFinalSagaChapterResolution(): void
    {
        $this->newGame();
        $tom = $this->game->addCard(0, [
            'name' => 'Tom Bombadil',
            'manaCost' => '{W}{U}{B}{R}{G}',
            'type' => 'Legendary Creature — God Bard',
            'types' => ['Creature'],
            'supertypes' => ['Legendary'],
            'subtypes' => ['God', 'Bard'],
            'colors' => ['W', 'U', 'B', 'R', 'G'],
            'power' => '4',
            'toughness' => '4',
            'text' => "As long as there are four or more lore counters among Sagas you control, Tom Bombadil has hexproof and indestructible.\nWhenever the final chapter ability of a Saga you control resolves, reveal cards from the top of your library until you reveal a Saga card. Put that card onto the battlefield and the rest on the bottom of your library in a random order. This ability triggers only once each turn.",
        ], GameObject::BATTLEFIELD)->id;
        $this->assertSame([], $this->game->objects[$tom]->printed()->unsupported);

        // Put a second Saga into seat 0's library below two Forests so seat 0 doesn't draw it on turn 3.
        $librarySaga = $this->game->addCard(0, [
            'name' => 'Found Saga',
            'manaCost' => '{1}{W}',
            'type' => 'Enchantment — Saga',
            'types' => ['Enchantment'],
            'subtypes' => ['Saga'],
            'colors' => ['W'],
            'text' => "I — You gain 1 life.\nII — You gain 2 life.",
        ], GameObject::LIBRARY)->id;
        $this->game->addCard(0, self::card('Forest'), GameObject::LIBRARY);
        $this->game->addCard(0, self::card('Forest'), GameObject::LIBRARY);

        $saga = $this->game->addCard(0, [
            'name' => 'Two-Chapter Saga',
            'manaCost' => '{1}{G}',
            'type' => 'Enchantment — Saga',
            'types' => ['Enchantment'],
            'subtypes' => ['Saga'],
            'colors' => ['G'],
            'text' => "I — You gain 1 life.\nII — You gain 2 life.",
        ], GameObject::HAND)->id;

        $this->lands(0, 'Forest', 2);
        $this->game->cast(0, $saga);
        $this->game->pass(0);
        $this->game->pass(1);
        // Chapter I resolves (NOT final chapter) -> Tom Bombadil must NOT trigger!
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame(GameObject::LIBRARY, $this->zone($librarySaga), 'Chapter I is not the final chapter; Tom Bombadil must not trigger.');

        // Advance to seat 0's next PrecombatMain (turn 3) so Saga gets lore counter 2 (final chapter).
        $this->passUntil(Step::PrecombatMain, 3);
        // Resolve Chapter II (final chapter) + Tom Bombadil trigger!
        for ($i = 0; $i < 8 && $this->game->stack !== []; $i++) {
            $this->game->pass($this->game->priority);
        }

        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($librarySaga), 'Final chapter resolution must trigger Tom Bombadil to put Found Saga onto the battlefield.');
    }

    public function testWiretappingTriggersOnFirstDrawStepCardAndNotMainPhaseDraw(): void
    {
        $this->newGame();
        $wire = $this->game->addCard(0, [
            'name' => 'Wiretapping',
            'manaCost' => '{4}{U}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => "Hideaway 5\nWhenever you draw your first card during each of your draw steps, draw a card. Then if you have nine or more cards in hand, you may play the exiled card without paying its mana cost.",
        ], GameObject::BATTLEFIELD)->id;
        $this->assertSame([], $this->game->objects[$wire]->printed()->unsupported);

        // Negative control: drawing a card in Main1 does NOT trigger Wiretapping.
        $handBefore = count($this->game->players[0]->hand);
        $opt = $this->game->addCard(0, [
            'name' => 'Simple Draw',
            'manaCost' => '{0}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'Draw a card.',
        ], GameObject::HAND)->id;
        $this->game->cast(0, $opt);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertCount($handBefore + 1, $this->game->players[0]->hand, 'Main phase draw must not trigger Wiretapping.');

        // Positive: advance to seat 0's next Draw step (turn 3) -> Wiretapping triggers and draws an extra card!
        $this->passUntil(Step::Upkeep, 3);
        $handBeforeDrawStep = count($this->game->players[0]->hand);
        $this->passUntil(Step::Draw, 3);
        for ($i = 0; $i < 6 && $this->game->stack !== []; $i++) {
            $this->game->pass($this->game->priority);
        }
        $this->assertCount($handBeforeDrawStep + 2, $this->game->players[0]->hand, 'First draw in draw step + Wiretapping trigger must draw 2 total cards.');
    }

    public function testOpenTheOmenpathsAddsTwoOfOneColorAndTwoOfAnother(): void
    {
        $this->newGame();
        $omen = $this->game->addCard(0, [
            'name' => 'Open the Omenpaths',
            'manaCost' => '{2}{R}',
            'type' => 'Instant',
            'types' => ['Instant'],
            'subtypes' => [],
            'colors' => ['R'],
            'text' => "Choose one —\n• Creatures you control get +1/+0 until end of turn.\n• Add two mana of any one color and two mana of any other color. Spend this mana only to cast creature or enchantment spells.",
        ], GameObject::HAND)->id;
        $this->assertSame([], $this->game->objects[$omen]->printed()->unsupported);

        $this->lands(0, 'Mountain', 3);
        $this->game->cast(0, $omen, 0, [], ['modes' => [1]]);
        $this->game->pass(0);
        $this->game->pass(1);

        $choice1 = $this->game->choiceAwaiting();
        $this->assertNotNull($choice1);
        $this->assertSame('word', $choice1['type']);
        $this->game->chooseWord(0, $choice1['id'], 'G');

        $choice2 = $this->game->choiceAwaiting();
        $this->assertNotNull($choice2);
        $this->assertSame('word', $choice2['type']);
        $this->assertNotContains('G', $choice2['options'], 'Second color choice must exclude the first chosen color.');
        $this->game->chooseWord(0, $choice2['id'], 'U');

        // Prove the 4 restricted mana ({G}{G}{U}{U}) can cast a {G}{G}{U}{U} creature spell with zero untapped lands!
        $creature = $this->game->addCard(0, [
            'name' => 'Simic Behemoth',
            'manaCost' => '{G}{G}{U}{U}',
            'type' => 'Creature — Beast',
            'types' => ['Creature'],
            'subtypes' => ['Beast'],
            'colors' => ['G', 'U'],
            'power' => '4',
            'toughness' => '4',
            'text' => '',
        ], GameObject::HAND)->id;
        $this->game->cast(0, $creature);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($creature), 'The {G}{G}{U}{U} restricted mana from Open the Omenpaths must cast a creature spell.');
    }

    public function testLeoninArbiterBlocksSearchUntilPlayerPaysTwo(): void
    {
        $this->newGame();
        $arbiter = $this->game->addCard(1, [
            'name' => 'Leonin Arbiter',
            'manaCost' => '{1}{W}',
            'type' => 'Creature — Cat Cleric',
            'types' => ['Creature'],
            'subtypes' => ['Cat', 'Cleric'],
            'colors' => ['W'],
            'power' => '2',
            'toughness' => '2',
            'text' => "Players can't search libraries. Any player may pay {2} for that player to ignore this effect until end of turn.",
        ], GameObject::BATTLEFIELD)->id;
        $this->assertSame([], $this->game->objects[$arbiter]->printed()->unsupported);

        $tutorCard = [
            'name' => 'Basic Tutor',
            'manaCost' => '{0}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'Search your library for a basic land card, reveal it, put it into your hand, then shuffle.',
        ];

        // Negative control: without paying {2}, search finds nothing and hand stays empty.
        $handBefore = count($this->game->players[0]->hand);
        $tutor1 = $this->game->addCard(0, $tutorCard, GameObject::HAND)->id;
        $this->game->cast(0, $tutor1);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertNull($this->game->choiceAwaiting(), 'Search must be blocked by Leonin Arbiter when {2} was not paid.');
        $this->assertCount($handBefore, $this->game->players[0]->hand, 'No land should be added to hand when search is blocked.');

        // Positive: pay {2} via Leonin Arbiter's any-player ability, then search succeeds!
        $this->game->addCard(0, self::card('Plains'), GameObject::LIBRARY);
        $this->lands(0, 'Plains', 2);
        $this->game->activate(0, $arbiter, 0);
        $this->game->pass(0);
        $this->game->pass(1);

        $tutor2 = $this->game->addCard(0, $tutorCard, GameObject::HAND)->id;
        $this->game->cast(0, $tutor2);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertCount($handBefore + 1, $this->game->players[0]->hand, 'After paying {2}, player should be able to search their library and put a basic land into hand.');
    }

    public function testCraftyCutpurseStealsOpponentTokensThisTurnOnly(): void
    {
        $this->newGame();
        $cutpurse = $this->game->addCard(0, [
            'name' => 'Crafty Cutpurse',
            'manaCost' => '{3}{U}',
            'type' => 'Creature — Human Pirate',
            'types' => ['Creature'],
            'subtypes' => ['Human', 'Pirate'],
            'colors' => ['U'],
            'power' => '2',
            'toughness' => '2',
            'text' => "Flash\nWhen Crafty Cutpurse enters, each token that would be created under an opponent's control this turn is created under your control instead.",
        ], GameObject::HAND)->id;
        $this->assertSame([], $this->game->objects[$cutpurse]->printed()->unsupported);

        $this->lands(0, 'Island', 4);
        $this->game->cast(0, $cutpurse);
        $this->game->pass(0);
        $this->game->pass(1);
        // Resolve ETB trigger creating the this-turn token-steal emblem.
        $this->game->pass(0);
        $this->game->pass(1);

        // Opponent casts an instant that creates a 1/1 Soldier token this turn -> stolen by seat 0!
        $makeToken = $this->game->addCard(1, [
            'name' => 'Instant Soldier',
            'manaCost' => '{0}',
            'type' => 'Instant',
            'types' => ['Instant'],
            'subtypes' => [],
            'colors' => ['W'],
            'text' => 'Create a 1/1 white Soldier creature token.',
        ], GameObject::HAND)->id;
        $this->game->pass(0);
        $this->game->cast(1, $makeToken);
        $this->game->pass(1);
        $this->game->pass(0);

        $p0Tokens = array_filter($this->game->objects, fn (GameObject $o) => $o->zone === GameObject::BATTLEFIELD && $o->controller === 0 && $o->printed()->isToken());
        $p1Tokens = array_filter($this->game->objects, fn (GameObject $o) => $o->zone === GameObject::BATTLEFIELD && $o->controller === 1 && $o->printed()->isToken());
        $this->assertCount(1, $p0Tokens, 'Seat 0 must receive the stolen token.');
        $this->assertCount(0, $p1Tokens, 'Opponent must not receive the token this turn.');
    }

    public function testEnduringAngelReplacesZeroLifeAndTransforms(): void
    {
        $this->newGame();
        $angel = $this->game->addCard(0, [
            'name' => 'Enduring Angel // Angelic Enforcer',
            'manaCost' => '{2}{W}{W}{W}',
            'type' => 'Creature — Angel',
            'types' => ['Creature'],
            'subtypes' => ['Angel'],
            'colors' => ['W'],
            'power' => '3',
            'toughness' => '3',
            'text' => "Flying, double strike\nYou have hexproof.\nIf your life total would be reduced to 0 or less, instead transform Enduring Angel and your life total becomes 3. Then if Enduring Angel didn't transform this way, you lose the game.",
            'back' => [
                'name' => 'Angelic Enforcer',
                'type' => 'Creature — Angel',
                'types' => ['Creature'],
                'subtypes' => ['Angel'],
                'colors' => ['W'],
                'power' => '4',
                'toughness' => '4',
                'text' => 'Flying',
            ],
        ], GameObject::BATTLEFIELD)->id;
        $this->assertSame([], $this->game->objects[$angel]->printed()->unsupported);

        $this->game->players[0]->life = 2;
        $this->lands(0, 'Mountain', 1);
        $bolt = $this->hand(0, 'Lightning Bolt');
        $this->game->cast(0, $bolt, 0, ['p:0']);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertTrue($this->game->objects[$angel]->transformed, 'Enduring Angel must transform when life would drop to 0 or less.');
        $this->assertSame(3, $this->life(0), 'Life total must become 3.');
        $this->assertFalse($this->game->players[0]->lost, 'Player must survive.');
    }

    public function testAshiokExilesFromLibraryInsteadOfPayingLifeWhenLibraryIsLargeEnough(): void
    {
        $this->newGame();
        $ashiok = $this->game->addCard(0, [
            'name' => 'Ashiok, Wicked Manipulator',
            'manaCost' => '{3}{B}{B}',
            'type' => 'Legendary Planeswalker — Ashiok',
            'types' => ['Planeswalker'],
            'supertypes' => ['Legendary'],
            'subtypes' => ['Ashiok'],
            'colors' => ['B'],
            'loyalty' => '5',
            'text' => "If you would pay life while your library has at least that many cards in it, exile that many cards from the top of your library instead.\n[+1]: Look at the top two cards of your library. Exile one of them and put the other into your hand.",
        ], GameObject::BATTLEFIELD)->id;
        $this->assertSame([], $this->game->objects[$ashiok]->printed()->unsupported);

        $payLifePermanent = $this->game->addCard(0, [
            'name' => 'Life Payer',
            'manaCost' => '{0}',
            'type' => 'Artifact',
            'types' => ['Artifact'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'Pay 2 life: You gain 0 life.',
        ], GameObject::BATTLEFIELD)->id;

        // Positive: library has >= 2 cards -> exiles 2 cards instead of paying 2 life!
        $libBefore = count($this->game->players[0]->library);
        $this->assertGreaterThanOrEqual(2, $libBefore);
        $this->game->activate(0, $payLifePermanent, 0);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame(20, $this->life(0), 'Ashiok must prevent life payment by exiling from library.');
        $this->assertCount($libBefore - 2, $this->game->players[0]->library, '2 cards must be exiled from top of library.');

        // Negative control: if library has only 1 card, paying 2 life cannot be replaced and subtracts 2 life!
        $this->game->players[0]->library = array_slice($this->game->players[0]->library, 0, 1);
        $this->game->activate(0, $payLifePermanent, 0);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame(18, $this->life(0), 'With only 1 card in library, 2 life must be paid normally.');
        $this->assertCount(1, $this->game->players[0]->library, 'Library must remain untouched when too small.');
    }

    public function testBattletideAlchemistParsesWholeWithZeroUnsupportedLines(): void
    {
        $def = new CardDefinition([
            'name' => 'Battletide Alchemist',
            'manaCost' => '{3}{W}{W}',
            'type' => 'Creature — Kithkin Cleric',
            'types' => ['Creature'],
            'subtypes' => ['Kithkin', 'Cleric'],
            'colors' => ['W'],
            'power' => '3',
            'toughness' => '4',
            'text' => 'If a source would deal damage to a player, you may prevent X of that damage, where X is the number of Clerics you control.',
        ]);
        $this->assertSame([], $def->unsupported);
        $this->assertNotEmpty($def->triggered);
        $this->assertSame('prevent', $def->triggered[0]['event']);
    }
}
