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
use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Parser + runtime gameplay regression tests for all 10 suspected wrong
 * readings identified in the post-PR #608 handoff.
 */
final class WrongReadingsRegressionTest extends GameTestCase
{
    /**
     * (1) "Whenever you cast an instant or sorcery spell, exile it."
     * "it" must exile the cast spell on the stack, NOT the enchantment itself.
     */
    public function testCastInstantOrSorceryExilesCastSpellNotSelf(): void
    {
        $this->newGame();
        $enchantment = $this->game->addCard(0, [
            'name' => 'Spell Snatcher',
            'manaCost' => '{1}{U}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => 'Whenever you cast an instant or sorcery spell, exile it.',
        ], GameObject::BATTLEFIELD)->id;

        $this->assertSame([], $this->game->objects[$enchantment]->printed()->unsupported);
        $this->assertTrue($this->game->objects[$enchantment]->printed()->triggered[0]['effects'][0]['entering'] ?? false);
        $this->assertFalse($this->game->objects[$enchantment]->printed()->triggered[0]['effects'][0]['self'] ?? false);

        $this->lands(0, 'Mountain', 1);
        $bolt = $this->hand(0, 'Lightning Bolt');
        $this->game->cast(0, $bolt, 0, ['p:1']);
        // Trigger resolves on top of Bolt and exiles Bolt, leaving Spell Snatcher on the battlefield!
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($enchantment), 'Enchantment must stay on the battlefield.');
        $this->assertSame(GameObject::EXILE, $this->zone($bolt), 'Cast spell must be exiled.');
        $this->assertSame(20, $this->life(1), 'Exiled Bolt never resolved.');
    }

    /**
     * (2) "Each player discards two cards. Draw a card for each card you discarded this way."
     * Must count ONLY the cards YOU discarded, not the opponent's discarded cards.
     */
    public function testEachPlayerDiscardsCountsOnlyCardsYouDiscarded(): void
    {
        $this->newGame();
        $spell = $this->game->addCard(0, [
            'name' => 'Self Discard Count',
            'manaCost' => '{1}{U}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => 'Each player discards two cards. Draw a card for each card you discarded this way.',
        ], GameObject::HAND)->id;

        $def = $this->game->objects[$spell]->printed();
        $this->assertSame([], $def->unsupported);
        $this->assertSame('did discarded:you {any}', $def->effects[1]['times']);

        // Seat 0 has ONLY 1 other card in hand; seat 1 has 2 cards in hand.
        $this->game->players[0]->hand = [$spell];
        $p0Card = $this->hand(0, 'Plains');
        $this->game->players[1]->hand = [];
        $p1A = $this->hand(1, 'Forest');
        $p1B = $this->hand(1, 'Forest');

        $this->lands(0, 'Island', 2);
        $this->game->cast(0, $spell);
        $this->game->pass(0);
        $this->game->pass(1);

        // Seat 0 discarded 1 card; seat 1 discarded 2 cards -> seat 0 draws 1 card (NOT 3!).
        $this->assertCount(1, $this->game->players[0]->hand, 'Must draw 1 for the 1 card seat 0 discarded, not 3.');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($p0Card));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($p1A));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($p1B));
    }

    /**
     * (3) "An opponent chooses a creature they control. Gain control of it."
     * The opponent picks one of their creatures and YOU gain control of it.
     */
    public function testOpponentChoosesCreatureAndYouGainControl(): void
    {
        $this->newGame();
        $oppBearA = $this->battlefield(1, 'Grizzly Bears');
        $oppBearB = $this->battlefield(1, 'Hill Giant');
        $spell = $this->game->addCard(0, [
            'name' => 'Ceding Decree',
            'manaCost' => '{2}{U}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => 'An opponent chooses a creature they control. Gain control of it.',
        ], GameObject::HAND)->id;

        $this->assertSame([], $this->game->objects[$spell]->printed()->unsupported);
        $this->lands(0, 'Island', 3);
        $this->game->cast(0, $spell);
        $this->game->pass(0);
        $this->game->pass(1);

        // Seat 1 (the opponent) chooses which creature they give up.
        $this->assertSame('sacrifice', $this->game->decision(1));
        $choice = $this->game->choiceAwaiting();
        $this->game->chooseSacrifice(1, $choice['id'], [$oppBearA]);

        // Seat 0 (the caster) now controls the chosen creature!
        $this->assertSame(0, $this->game->objects[$oppBearA]->controller, 'Caster must gain control of the chosen creature.');
        $this->assertSame(1, $this->game->objects[$oppBearB]->controller);
    }

    /**
     * (4) "Gain control of target creature. Sacrifice it unless you pay {2}."
     * Failing to pay sacrifices the STOLEN TARGET creature, not CARDNAME.
     */
    public function testGainControlSacrificeItUnlessPaySacrificesTargetNotSelf(): void
    {
        $this->newGame();
        $oppBear = $this->battlefield(1, 'Grizzly Bears');
        $enchantment = $this->game->addCard(0, [
            'name' => 'Bribe Engine',
            'manaCost' => '{1}{U}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => '{0}: Gain control of target creature. Sacrifice it unless you pay {2}.',
        ], GameObject::BATTLEFIELD)->id;

        $this->assertSame([], $this->game->objects[$enchantment]->printed()->unsupported);
        $this->game->activate(0, $enchantment, 0, ["o:{$oppBear}"]);
        $this->game->pass(0);
        $this->game->pass(1);

        // Decline (cannot pay {2}) -> stolen Bear is sacrificed; Bribe Engine stays on battlefield!
        if ($this->game->decision(0) === 'optional_cost') {
            $choice = $this->game->choiceAwaiting();
            $this->game->chooseOptional(0, 'optional_cost', $choice['id'], 'decline');
        }

        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($enchantment), 'Source permanent must NOT be sacrificed.');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($oppBear), 'Stolen target creature must be sacrificed.');
    }

    /**
     * (5a) "Create a token, then attach it to target creature."
     * Attaches the newly created token to the target creature, NOT the source permanent.
     */
    public function testCreateTokenThenAttachItAttachesCreatedTokenNotSelf(): void
    {
        $this->newGame();
        $bear = $this->battlefield(0, 'Grizzly Bears');
        $smith = $this->game->addCard(0, [
            'name' => 'Token Forger',
            'manaCost' => '{1}{W}',
            'type' => 'Creature — Human Artificer',
            'types' => ['Creature'],
            'subtypes' => ['Human', 'Artificer'],
            'colors' => ['W'],
            'power' => '2',
            'toughness' => '2',
            'text' => '{0}: Create a colorless Equipment artifact token named Rock, then attach it to target creature you control.',
        ], GameObject::BATTLEFIELD)->id;

        $this->assertSame([], $this->game->objects[$smith]->printed()->unsupported);
        $this->game->activate(0, $smith, 0, ["o:{$bear}"]);
        $this->game->pass(0);
        $this->game->pass(1);

        $rocks = array_values(array_filter(
            $this->game->permanents(0),
            fn (GameObject $o): bool => $o->name() === 'Rock'
        ));
        $this->assertCount(1, $rocks);
        $this->assertSame($bear, $rocks[0]->attachedTo, 'Created Equipment token must attach to target creature.');
        $this->assertNull($this->game->objects[$smith]->attachedTo, 'Source creature must NOT attach to target.');
    }

    /**
     * (5b) "Create a 2/2 green Wolf creature token. When you do, it fights target creature an opponent controls."
     * The created 2/2 Wolf token fights the target creature (NOT the sorcery/source!).
     */
    public function testCreateTokenWhenYouDoItFightsUsesCreatedToken(): void
    {
        $this->newGame();
        $oppBear = $this->battlefield(1, 'Grizzly Bears'); // 2/2
        $spell = $this->game->addCard(0, [
            'name' => 'Wolf Ambush',
            'manaCost' => '{2}{G}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => ['G'],
            'text' => 'Create a 2/2 green Wolf creature token. When you do, it fights target creature an opponent controls.',
        ], GameObject::HAND)->id;

        $this->assertSame([], $this->game->objects[$spell]->printed()->unsupported);
        $this->lands(0, 'Forest', 3);
        $this->game->cast(0, $spell);
        $this->game->pass(0);
        $this->game->pass(1);

        // Reflexive trigger resolves targeting the only opponent creature (Grizzly Bears): 2/2 Wolf and 2/2 Bears kill each other!
        if ($this->game->decision(0) === 'trigger') {
            $this->game->chooseTriggerTargets(0, ["o:{$oppBear}"]);
        }
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame(GameObject::GRAVEYARD, $this->zone($oppBear), '2/2 Wolf token must deal 2 damage and kill opposing 2/2.');
    }

    /**
     * (6) "Target creature gets +2/+2 until end of turn. Turn it face up."
     * Turns the TARGET creature face up, NOT CARDNAME.
     */
    public function testTargetCreatureTurnItFaceUpTargetsThatCreature(): void
    {
        $this->newGame();
        $morph = $this->game->addCard(0, [
            'name' => 'Hidden Grizzly',
            'manaCost' => '{2}{G}',
            'type' => 'Creature — Bear',
            'types' => ['Creature'],
            'subtypes' => ['Bear'],
            'colors' => ['G'],
            'power' => '3',
            'toughness' => '3',
            'text' => '',
        ], GameObject::BATTLEFIELD)->id;
        $this->game->objects[$morph]->hide('manifest');
        $this->assertTrue($this->game->objects[$morph]->faceDown);

        $spell = $this->game->addCard(0, [
            'name' => 'Unveil Strike',
            'manaCost' => '{G}',
            'type' => 'Instant',
            'types' => ['Instant'],
            'subtypes' => [],
            'colors' => ['G'],
            'text' => 'Target creature gets +2/+2 until end of turn. Turn it face up.',
        ], GameObject::HAND)->id;

        $this->assertSame([], $this->game->objects[$spell]->printed()->unsupported);
        $this->lands(0, 'Forest', 1);
        $this->game->cast(0, $spell, 0, ["o:{$morph}"]);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertFalse($this->game->objects[$morph]->faceDown, 'Target face-down creature must be turned face up.');
        $this->assertSame(5, $this->game->power($this->game->objects[$morph]));
    }

    /**
     * (7) "When enchanted creature dies, you may return CARDNAME to its owner's hand."
     * Must prompt via optional_cost so the player can decline instead of auto-returning.
     */
    public function testEnchantedCreatureDiesYouMayReturnPromptsOptionalChoice(): void
    {
        $this->newGame();
        $bear = $this->battlefield(0, 'Grizzly Bears');
        $aura = $this->game->addCard(0, [
            'name' => 'Rancor Choice',
            'manaCost' => '{W}',
            'type' => 'Enchantment — Aura',
            'types' => ['Enchantment'],
            'subtypes' => ['Aura'],
            'colors' => ['W'],
            'text' => "Enchant creature\nWhen enchanted creature dies, you may return Rancor Choice to its owner's hand.",
        ], GameObject::BATTLEFIELD)->id;
        $this->game->objects[$aura]->attachedTo = $bear;

        $this->assertSame([], $this->game->objects[$aura]->printed()->unsupported);

        $this->lands(0, 'Mountain', 1);
        $bolt = $this->hand(0, 'Lightning Bolt');
        $this->game->cast(0, $bolt, 0, ["o:{$bear}"]);
        $this->game->pass(0);
        $this->game->pass(1);
        // Trigger resolves -> asks optional_cost instead of auto-bouncing!
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame('optional_cost', $this->game->decision(0), 'Player must be asked whether to return the Aura.');
        $choice = $this->game->choiceAwaiting();
        $this->game->chooseOptional(0, 'optional_cost', $choice['id'], 'decline');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($aura), 'Declining keeps the Aura in the graveyard.');
    }

    /**
     * (8) "For each creature you control with power greater than its base power, put a +1/+1 counter on it."
     * Must put counters on each matching creature (NOT on the card itself!).
     */
    public function testForEachCreatureWithPowerGreaterThanBasePutsCountersOnEachMatching(): void
    {
        $this->newGame();
        $boosted = $this->battlefield(0, 'Grizzly Bears');
        $this->game->objects[$boosted]->untilEndOfTurn[] = ['power' => 1, 'toughness' => 0, 'keywords' => []];
        $plain = $this->battlefield(0, 'Grizzly Bears');

        $spell = $this->game->addCard(0, [
            'name' => 'Grow Stronger',
            'manaCost' => '{1}{G}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => ['G'],
            'text' => 'For each creature you control with power greater than its base power, put a +1/+1 counter on it.',
        ], GameObject::HAND)->id;

        $this->assertSame([], $this->game->objects[$spell]->printed()->unsupported);
        $this->lands(0, 'Forest', 2);
        $this->game->cast(0, $spell);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame(1, $this->game->objects[$boosted]->counter('+1/+1'), 'Boosted creature gets a +1/+1 counter.');
        $this->assertSame(0, $this->game->objects[$plain]->counter('+1/+1'), 'Unboosted creature gets no counter.');
    }

    /**
     * (9) "Return a creature you control to its owner's hand."
     * With 2+ creatures, must ask the player explicitly instead of picking automatically.
     */
    public function testReturnCreatureYouControlPromptsExplicitChoiceWhenMultipleExist(): void
    {
        $this->newGame();
        $bear = $this->battlefield(0, 'Grizzly Bears');
        $giant = $this->battlefield(0, 'Hill Giant');

        $spell = $this->game->addCard(0, [
            'name' => 'Self Rescue',
            'manaCost' => '{U}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => "Return a creature you control to its owner's hand.",
        ], GameObject::HAND)->id;

        $this->lands(0, 'Island', 1);
        $this->game->cast(0, $spell);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame('pick', $this->game->decision(0), 'Player must choose which creature to return.');
        $choice = $this->game->choiceAwaiting();
        $this->assertEqualsCanonicalizing([$bear, $giant], $choice['cards']);

        // Explicitly choose to bounce Hill Giant (keeping Grizzly Bears).
        $this->game->choosePick(0, $choice['id'], $giant);
        $this->assertSame(GameObject::HAND, $this->zone($giant));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
    }

    /**
     * (10a) Aether Burst: "Return up to X target creatures to their owners' hands,
     * where X is one plus the number of cards named Aether Burst in all graveyards."
     * Previously always evaluated X = 0 (zero targets!). Now computes 1 + graveyard count.
     */
    public function testAetherBurstComputesDynamicTargetCountFromGraveyards(): void
    {
        $this->newGame();
        $aetherCard = [
            'name' => 'Aether Burst',
            'manaCost' => '{1}{U}',
            'type' => 'Instant',
            'types' => ['Instant'],
            'subtypes' => [],
            'colors' => ['U'],
            'text' => "Return up to X target creatures to their owners' hands, where X is one plus the number of cards named Aether Burst in all graveyards.",
        ];
        $burstInHand = $this->game->addCard(0, $aetherCard, GameObject::HAND)->id;
        $this->game->addCard(0, $aetherCard, GameObject::GRAVEYARD);
        $oppA = $this->battlefield(1, 'Grizzly Bears');
        $oppB = $this->battlefield(1, 'Hill Giant');

        $kinds = Game::castTargetKinds($this->game->objects[$burstInHand]->printed(), '', $this->game, 0, 0, $this->game->objects[$burstInHand]);
        $this->assertSame(['?creature', '?creature'], $kinds, '1 + 1 in graveyard = up to 2 target creatures.');

        $this->lands(0, 'Island', 2);
        $this->game->cast(0, $burstInHand, 0, ["o:{$oppA}", "o:{$oppB}"]);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame(GameObject::HAND, $this->zone($oppA));
        $this->assertSame(GameObject::HAND, $this->zone($oppB));
    }

    /**
     * (10b) Windmill Slam: "Create a 4/4 colorless Windmill artifact creature token
     * with defender. When you do, it deals damage equal to its power to any target."
     * Previously dealt 0 damage (reading sorcery's power); now deals 4 damage from the Windmill token!
     */
    public function testWindmillSlamDealsCreatedTokensPowerNotSorcerysPower(): void
    {
        $this->newGame();
        $slam = $this->game->addCard(0, [
            'name' => 'Windmill Slam',
            'manaCost' => '{7}',
            'type' => 'Sorcery',
            'types' => ['Sorcery'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'Create a 4/4 colorless Windmill artifact creature token with defender. When you do, it deals damage equal to its power to any target.',
        ], GameObject::HAND)->id;

        $this->assertSame([], $this->game->objects[$slam]->printed()->unsupported);
        $this->lands(0, 'Forest', 7);
        $this->game->cast(0, $slam);
        $this->game->pass(0);
        $this->game->pass(1);

        // Choose opponent as target for the reflexive trigger from the 4/4 Windmill token.
        $this->assertSame('trigger', $this->game->decision(0));
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->game->pass(0);
        $this->game->pass(1);

        $this->assertSame(16, $this->life(1), '4/4 Windmill token must deal 4 damage to opponent.');
    }

    /**
     * (10c) Fighting Chance: "For each blocking creature, flip a coin. If you win
     * the flip, prevent all combat damage that would be dealt by that creature this turn."
     * Previously created one targetless barrier; now flips per blocking creature and
     * prevents combat damage from each winning blocker specifically.
     */
    public function testFightingChanceFlipsPerBlockingCreatureAndPreventsWinnersDamage(): void
    {
        $def = new CardDefinition([
            'name' => 'Fighting Chance',
            'manaCost' => '{R}',
            'type' => 'Instant',
            'types' => ['Instant'],
            'subtypes' => [],
            'colors' => ['R'],
            'text' => 'For each blocking creature, flip a coin. If you win the flip, prevent all combat damage that would be dealt by that creature this turn.',
        ]);
        $this->assertSame([], $def->unsupported);
        $this->assertSame('flip', $def->effects[0]['type']);
        $this->assertSame('blocking&creature', $def->effects[0]['all']);
        $this->assertSame('each_done', $def->effects[1]['type']);
        $this->assertSame('did heads {any}', $def->effects[1]['did']);

        // Runtime verification: Krark's Thumb / guaranteed first-flip win prevents blocker's combat damage!
        $this->newGame();
        $attacker = $this->battlefield(0, 'Grizzly Bears'); // 2/2
        $blocker = $this->battlefield(1, 'Grizzly Bears');  // 2/2
        $this->game->addCard(0, [
            'name' => 'Lucky Charm',
            'manaCost' => '{1}',
            'type' => 'Enchantment',
            'types' => ['Enchantment'],
            'subtypes' => [],
            'colors' => [],
            'text' => 'The first time you flip one or more coins each turn, those coins come up heads and you win those flips.',
        ], GameObject::BATTLEFIELD);
        $chance = $this->game->addCard(0, [
            'name' => 'Fighting Chance',
            'manaCost' => '{R}',
            'type' => 'Instant',
            'types' => ['Instant'],
            'subtypes' => [],
            'colors' => ['R'],
            'text' => 'For each blocking creature, flip a coin. If you win the flip, prevent all combat damage that would be dealt by that creature this turn.',
        ], GameObject::HAND)->id;
        $this->lands(0, 'Mountain', 1);

        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->game->declareBlockers(1, [$blocker => $attacker]);

        // Cast Fighting Chance during Declare Blockers; guaranteed win prevents all combat damage from blocker!
        $this->game->cast(0, $chance);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->passUntil(Step::PostcombatMain);

        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($attacker), 'Blocker combat damage was prevented; attacker survives!');
        $this->assertSame(0, $this->game->objects[$attacker]->damage);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($blocker), 'Attacker still killed the blocker.');
    }
}
