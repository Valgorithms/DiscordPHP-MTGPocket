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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Wordings of single cards, each read in the words of what the engine knows, and played.
 *
 * @covers \MTGPocket\Game\WordingText
 * @covers \MTGPocket\Game\AgreeText
 * @covers \MTGPocket\Game\Agreeing
 * @covers \MTGPocket\Game\ChosenText
 * @covers \MTGPocket\Game\LaterText
 * @covers \MTGPocket\Game\QuotedText
 */
final class SingleCardWordingsTest extends CopyTestCase
{
    private function object(int $id): GameObject
    {
        return $this->game->objects[$id];
    }

    private function sword(int $on, int $seat = 1): int
    {
        $id = $this->made($seat, 'Artifact — Equipment', 'Equipped creature gets +1/+0.');
        $this->object($id)->attachedTo = $on;

        return $id;
    }

    private function attacksWith(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    private function hits(): void
    {
        $this->passUntil(Step::PostcombatMain);
        $this->settle();
    }

    /** Fiery Annihilation. */
    public function testExilesWhatIsAttachedToTheFirstTarget(): void
    {
        $text = 'CARDNAME deals 5 damage to target creature. Exile up to one target Equipment attached to that creature. If that creature would die this turn, exile it instead.';
        [$bear, $other] = [$this->bear(1), $this->bear(1, 'Other')];
        [$sword, $loose] = [$this->sword($bear), $this->sword($other)];
        $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$bear}", "o:{$loose}"]));
        $this->does($text, [$bear, $sword]);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD], [$this->zone($bear), $this->zone($sword), $this->zone($loose)]);
        $this->game->cast(0, $this->made(0, 'Sorcery', $text, [], GameObject::HAND), 0, ["o:{$other}", '-']);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::BATTLEFIELD], [$this->zone($other), $this->zone($loose)], 'It needs no Equipment.');
    }

    /** Light of Judgment. */
    public function testDestroysAnEquipmentOfItsChoice(): void
    {
        $bear = $this->bear(1, 'Big', '', ['toughness' => '9']);
        [$one, $two, $loose] = [$this->sword($bear), $this->sword($bear), $this->sword($this->bear(1))];
        $this->does('CARDNAME deals 6 damage to target creature. Destroy up to one Equipment attached to that creature.', [$bear]);
        $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $loose));
        $this->answerOne($two);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($one), $this->zone($two), $this->zone($loose)]);
    }

    private function answerOne(?int $id): void
    {
        $choice = $this->game->choiceAwaiting();
        if ($this->game->decision(0) === 'pick') {
            $this->game->choosePick(0, $choice['id'], $id);
        } else {
            $this->game->chooseSacrifice(0, $choice['id'], $id === null ? [] : [$id]);
        }
        $this->settle();
    }

    /** Heliod's Punishment: the ability names the Aura that gives it. */
    public function testTheLastCounterDestroysTheAura(): void
    {
        $bear = $this->bear(0, 'Bear', 'Flying');
        $aura = $this->does("Enchant creature\nCARDNAME enters with two task counters on it.\nEnchanted creature can't attack or block. It loses all abilities and has \"{T}: Remove a task counter from Verdict. Then if it has no task counters on it, destroy Verdict.\"", [$bear], more: ['name' => 'Verdict'], type: 'Enchantment — Aura');
        $this->assertFalse($this->flies($bear));
        $this->restore();
        for ($left = 1; $left >= 0; $left--) {
            $this->object($bear)->tapped = false;
            $this->game->activate(0, $bear, 0);
            $this->settle();
            $this->assertSame($left === 0 ? GameObject::GRAVEYARD : GameObject::BATTLEFIELD, $this->zone($aura));
        }
        $this->assertTrue($this->flies($bear));
    }

    private function flies(int $id): bool
    {
        return (new \ReflectionMethod($this->game, 'hasKeyword'))->invoke($this->game, $this->object($id), 'flying');
    }

    /** Withercrown. */
    public function testLosesLifeUnlessItIsSacrificed(): void
    {
        $text = 'At the beginning of your upkeep, you lose 1 life unless you sacrifice this creature.';
        $id = $this->bear(0, 'Bear', $text);
        foreach (['decline' => [GameObject::BATTLEFIELD, 19], 'accept' => [GameObject::GRAVEYARD, 19]] as $option => $after) {
            $this->passUntil(Step::Upkeep, $option === 'decline' ? 3 : 5);
            $this->settle();
            $this->assertSame('optional_cost', $this->game->decision(0));
            $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
            $this->settle();
            $this->assertSame($after, [$this->zone($id), $this->life(0)]);
        }
    }

    /** Grave Betrayal. */
    public function testComesBackAsABlackZombie(): void
    {
        $this->made(0, 'Enchantment', "Whenever a creature you don't control dies, return it to the battlefield under your control with an additional +1/+1 counter on it at the beginning of the next end step. That creature is a black Zombie in addition to its other colors and types.");
        [$bear, $mine] = [$this->bear(1), $this->bear(0, 'Mine')];
        $this->does('Destroy target creature.', [$bear]);
        $this->does('Destroy target creature.', [$mine]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0, GameObject::GRAVEYARD], [$this->zone($bear), $this->object($bear)->controller, $this->zone($mine)]);
        $this->assertSame([3, ['G', 'B'], ['Bear', 'Zombie']], [$this->game->power($this->object($bear)), $this->object($bear)->definition()->colors, $this->object($bear)->definition()->subtypes]);
    }

    /** Flames of the Raze-Boar. */
    public function testDealsTwoToEachOther(): void
    {
        $text = 'CARDNAME deals 4 damage to target creature an opponent controls. Then CARDNAME deals 2 damage to each other creature that player controls if you control a creature with power 4 or greater.';
        [$aimed, $other] = [$this->bear(1, 'Big', '', ['toughness' => '9']), $this->bear(1, 'Next', '', ['toughness' => '9'])];
        $mine = $this->bear(0, 'Mine', '', ['power' => '3', 'toughness' => '9']);
        $this->does($text, [$aimed]);
        $this->assertSame([4, 0, 0], [$this->object($aimed)->damage, $this->object($other)->damage, $this->object($mine)->damage]);
        $this->bear(0, 'Strong', '', ['power' => '4']);
        $this->does($text, [$aimed]);
        $this->assertSame([8, 2, 0], [$this->object($aimed)->damage, $this->object($other)->damage, $this->object($mine)->damage]);
    }

    /** Goliath Hatchery, and a choice whose power counts instead of the source's own. */
    public function testDrawsForTheChosenCreature(): void
    {
        $toxic = $this->bear(0, 'Beast', "Toxic 1\nToxic 2", ['power' => '3']);
        foreach (['total toxic value' => 3, 'power' => 3] as $what => $drawn) {
            $hand = count($this->game->players[0]->hand);
            $this->does($what === 'power' ? 'Choose a creature you control. Draw cards equal to its power.' : 'Choose a creature you control. Draw cards equal to its total toxic value.');
            if ($this->game->choiceAwaiting() !== null) {
                $this->answerOne($toxic);
            }
            $this->assertCount($hand + $drawn, $this->game->players[0]->hand);
        }
    }

    /** Melira, Sylvok Outcast. */
    public function testGetsNoPoisonCounters(): void
    {
        $this->made(1, 'Creature — Human', "You can't get poison counters.");
        $this->does('Each player gets two poison counters.');
        $this->assertSame([2, 0], [$this->game->players[0]->poison, $this->game->players[1]->poison]);
    }

    /** Geyadrone Dihada. */
    public function testProtectedFromWhatHasACounter(): void
    {
        $id = $this->bear(0, 'Dihada', 'Protection from permanents with corruption counters on them');
        $shooter = $this->bear(0, 'Shooter', '{0}: CARDNAME deals 1 damage to target creature.');
        $this->game->activate(0, $shooter, 0, ["o:{$id}"]);
        $this->settle();
        $this->assertSame(1, $this->object($id)->damage);
        $this->object($shooter)->addCounters('corruption', 1);
        $this->rejects(fn () => $this->game->activate(0, $shooter, 0, ["o:{$id}"]));
    }

    /** Kemba's Legion. */
    public function testBlocksOneMoreForEachEquipment(): void
    {
        $legion = $this->bear(1, 'Legion', 'CARDNAME can block an additional creature each combat for each Equipment attached to CARDNAME.');
        $most = fn (): int => (new \ReflectionMethod($this->game, 'mostBlocks'))->invoke($this->game, $this->object($legion));
        $this->assertSame(1, $most());
        $this->sword($legion);
        $this->sword($legion);
        $this->assertSame(3, $most());
    }

    /** Hunter's Insight. */
    public function testDrawsAsManyAsItDealt(): void
    {
        $bear = $this->bear(0, 'Bear', '', ['power' => '3']);
        $this->does('Choose target creature you control. Whenever that creature deals combat damage to a player or planeswalker this turn, draw that many cards.', [$bear]);
        $hand = count($this->game->players[0]->hand);
        $this->attacksWith($bear);
        $this->hits();
        $this->assertSame([17, $hand + 3], [$this->life(1), count($this->game->players[0]->hand)]);
    }

    /** Roads Go Ever, Ever On. */
    public function testWheneverYouAttackThisTurn(): void
    {
        $bear = $this->bear(0);
        $this->lands(0, 'Plains', 2);
        $this->does('Whenever you attack this turn, target creature you control gets +1/+1 until end of turn for each Plains you control.');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$bear]);
        if ($this->game->pendingTriggers !== []) {
            $this->game->chooseTriggerTargets(0, ["o:{$bear}"]);
        }
        $this->settle();
        $this->assertSame(4, $this->game->power($this->object($bear)));
    }

    /** Dire Fleet Ravager. */
    public function testLosesAThirdRoundedUp(): void
    {
        $this->game->players[1]->life = 9;
        $this->does('Each player loses a third of their life, rounded up.');
        $this->assertSame([13, 6], [$this->life(0), $this->life(1)]);
    }

    /** Koya, Death from Above. */
    public function testComesBackUnlessItIsPaidFor(): void
    {
        $text = "When CARDNAME enters, exile up to one other target creature. At the beginning of the next end step, you may pay {3}{B}. If you don't, return that card to the battlefield under its owner's control.";
        foreach (['accept' => GameObject::EXILE, 'decline' => GameObject::BATTLEFIELD] as $option => $zone) {
            $this->newGame();
            $this->lands(0, 'Swamp', 4);
            $bear = $this->bear(1);
            $this->does($text, type: 'Creature — Cat');
            $this->game->chooseTriggerTargets(0, ["o:{$bear}"]);
            $this->settle();
            $this->assertSame(GameObject::EXILE, $this->zone($bear));
            $this->passUntil(Step::End);
            $this->settle();
            $this->assertSame('optional_cost', $this->game->decision(0));
            $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
            $this->settle();
            $this->assertSame($zone, $this->zone($bear), $option);
        }
    }

    /** Caustic Bronco. */
    public function testSaddledOrNot(): void
    {
        $id = $this->bear(0, 'Bronco', "Whenever CARDNAME attacks, reveal the top card of your library and put it into your hand. You lose life equal to that card's mana value if CARDNAME isn't saddled. Otherwise, each opponent loses that much life.\nSaddle 1", ['power' => '0'], 'Creature — Horse Mount');
        $this->bear(0, 'Rider');
        foreach ([[16, 20], [16, 16]] as $round => $lives) {
            $this->made(0, 'Sorcery', '', ['manaCost' => '{4}'], GameObject::LIBRARY);
            if ($round === 1) {
                $this->passUntil(Step::Draw, 3);
                $this->made(0, 'Sorcery', '', ['manaCost' => '{4}'], GameObject::LIBRARY);
                $this->passUntil(Step::PrecombatMain);
                $this->game->activate(0, $id, 0);
                $this->settle();
            }
            $this->attacksWith($id);
            $this->assertSame($lives, [$this->life(0), $this->life(1)]);
        }
    }

    /** Kaya's Ghostform, whose creature is exiled. */
    public function testReturnsFromExileToo(): void
    {
        foreach (['Destroy', 'Exile'] as $does) {
            $bear = $this->bear(0);
            $this->does("Enchant creature or planeswalker you control\nWhen enchanted permanent dies or is put into exile, return that card to the battlefield under your control.", [$bear], type: 'Enchantment — Aura');
            $this->does("{$does} target creature.", [$bear]);
            $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear), $does);
        }
    }

    /** Archon of the Wild Rose. */
    public function testEnchantedByAurasYouControl(): void
    {
        $this->bear(0, 'Archon', 'Other creatures you control that are enchanted by Auras you control have base power and toughness 4/4 and have flying.');
        [$bear, $other] = [$this->bear(0), $this->bear(0, 'Other')];
        $this->object($this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +0/+1."))->attachedTo = $bear;
        $this->object($this->made(1, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +0/+1."))->attachedTo = $other;
        $this->assertSame([[4, 5, true], [2, 3, false]], array_map(fn (int $id) => [$this->game->power($this->object($id)), $this->game->toughness($this->object($id)), $this->flies($id)], [$bear, $other]));
    }

    /** Aether Revolt. */
    public function testDealsAsMuchAsTheEnergy(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you get one or more {E}, CARDNAME deals that much damage to any target.');
        $this->does('You get {E}{E}{E}.');
        if ($this->game->pendingTriggers !== []) {
            $this->game->chooseTriggerTargets(0, ['p:1']);
        }
        $this->settle();
        $this->assertSame(17, $this->life(1));
    }

    /** Aeve, Progenitor Ooze. */
    public function testATokenCopyIsNotLegendary(): void
    {
        $id = $this->made(0, 'Legendary Creature — Ooze', "CARDNAME isn't legendary if it's a token.", ['name' => 'Aeve']);
        $this->does('Create two tokens that are copies of target creature you control.', [$id]);
        $this->assertCount(2, $this->tokens(0));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($id));
    }

    /** Blitzball. */
    public function testOnlyAfterALegendaryCreatureHit(): void
    {
        $ball = $this->made(0, 'Artifact', '{T}: Draw two cards. Activate only if an opponent was dealt combat damage by a legendary creature this turn.');
        $this->attacksWith($this->bear(0));
        $this->hits();
        $this->rejects(fn () => $this->game->activate(0, $ball, 0));
        $star = $this->bear(0, 'Star', '', [], 'Legendary Creature — Bear');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->attacksWith($star);
        $this->hits();
        $this->game->activate(0, $ball, 0);
        $this->settle();
        $this->assertTrue($this->object($ball)->tapped);
    }

    /** Glissa Sunseeker. */
    public function testComparesWithUnspentMana(): void
    {
        $glissa = $this->bear(0, 'Glissa', '{0}: Destroy target artifact if its mana value is equal to the amount of unspent mana you have.');
        $what = $this->made(1, 'Artifact', '', ['manaCost' => '{2}']);
        $this->game->activate(0, $glissa, 0, ["o:{$what}"]);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($what));
        $this->does('Add {G}{G}.');
        $this->game->activate(0, $glissa, 0, ["o:{$what}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($what));
    }

    /** Lightning Runner. */
    public function testPaysEightEnergy(): void
    {
        $id = $this->bear(0, 'Runner', 'Whenever CARDNAME attacks, you get {E}{E}, then you may pay eight {E}. If you pay, untap all creatures you control, and after this phase, there is an additional combat phase.');
        $this->does('You get {E}{E}{E}{E}{E}{E}.');
        $this->attacksWith($id);
        $this->assertTrue($this->object($id)->tapped);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame([0, false], [$this->game->players[0]->energy, $this->object($id)->tapped]);
        $this->passUntil(Step::EndCombat);
        $this->passUntil(Step::DeclareAttackers);
        $this->assertSame(1, $this->game->turn);
    }

    /** Knowledge Exploitation. */
    public function testCastsFromAnothersLibrary(): void
    {
        $spell = $this->made(1, 'Sorcery', 'You gain 5 life.', ['manaCost' => '{7}'], GameObject::LIBRARY);
        $search = $this->made(0, 'Sorcery', "Search target opponent's library for an instant or sorcery card. You may cast that card without paying its mana cost. Then that player shuffles.", [], GameObject::HAND);
        $this->game->cast(0, $search, 0, ['p:1']);
        $this->settle();
        $this->assertNotNull($this->game->choiceAwaiting());
        $this->game->take(0, [$spell]);
        $this->assertSame(GameObject::EXILE, $this->zone($spell));
        $this->game->cast(0, $spell, 0, [], 'mf');
        $this->settle();
        $this->assertSame(25, $this->life(0));
    }
}
