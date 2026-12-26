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
 * More wordings of single cards, and the small rules of the engine they need, played.
 *
 * @covers \MTGPocket\Game\WordingText
 * @covers \MTGPocket\Game\StandingText
 * @covers \MTGPocket\Game\TurnText
 * @covers \MTGPocket\Game\Turns
 * @covers \MTGPocket\Game\ReplaceText
 * @covers \MTGPocket\Game\SearchText
 * @covers \MTGPocket\Game\TopText
 */
final class StrayWordingsTest extends CopyTestCase
{
    private function object(int $id): GameObject
    {
        return $this->game->objects[$id];
    }

    private function inLibrary(int $seat, string $name, string $type = 'Creature — Bear', string $cost = '{1}{G}'): int
    {
        return $this->made($seat, $type, '', ['name' => $name, 'manaCost' => $cost], GameObject::LIBRARY);
    }

    private function inGraveyard(int $seat, string $name, string $type = 'Creature — Bear', string $cost = '{1}{G}'): int
    {
        return $this->made($seat, $type, '', ['name' => $name, 'manaCost' => $cost], GameObject::GRAVEYARD);
    }

    private function attacksWith(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    /** Takes these of the cards that are looked at or searched. */
    private function takes(int ...$ids): void
    {
        $this->game->take(0, $ids);
        $this->settle();
    }

    /** Zilortha, Strength Incarnate. */
    public function testPowerSaysWhatDamageIsLethal(): void
    {
        $this->made(0, 'Enchantment', 'Lethal damage dealt to creatures you control is determined by their power rather than their toughness.');
        [$strong, $weak, $none] = [$this->bear(0, 'Strong', '', ['power' => '7', 'toughness' => '3']), $this->bear(0, 'Weak', '', ['power' => '1', 'toughness' => '6']), $this->bear(0, 'Wall', '', ['power' => '0', 'toughness' => '4'])];
        $theirs = $this->bear(1, 'Theirs', '', ['power' => '7', 'toughness' => '3']);
        foreach ([$strong, $theirs] as $id) {
            $this->does('CARDNAME deals 4 damage to target creature.', [$id]);
        }
        $this->does('CARDNAME deals 1 damage to target creature.', [$weak]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$strong, $weak, $theirs, $none]));
        $this->does('CARDNAME deals 3 damage to target creature.', [$strong]);
        $this->does('CARDNAME deals 1 damage to target creature.', [$none]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($strong), $this->zone($none)]);
    }

    /** Y'shtola Rhul. */
    public function testAnotherEndStepComesOnce(): void
    {
        $bear = $this->bear(0);
        $before = $this->object($bear)->incarnation;
        $this->bear(0, 'Healer', "At the beginning of your end step, exile target creature you control, then return it to the battlefield under its owner's control. Then if it's the first end step of the turn, there is an additional end step after this step.");
        $this->passUntil(Step::End);
        for ($times = 1; $times <= 2; $times++) {
            $this->assertSame([Step::End, 0], [$this->game->step, $this->game->active]);
            $this->game->chooseTriggerTargets(0, ["o:{$bear}"]);
            $this->settle();
            $this->assertNotSame($before, $before = $this->object($bear)->incarnation, 'It came back as another object.');
            if ($times === 1) {
                $this->game->pass(0);
                $this->game->pass(1);
                $this->restore();
            }
        }
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame(1, $this->game->active);
    }

    /** Worldpurge. */
    public function testUnspentManaIsLost(): void
    {
        [$mountain] = $this->lands(1, 'Mountain', 1);
        $this->game->players[0]->manaPool->add('R', 3);
        $this->game->players[1]->manaPool->add('G', 2);
        $this->does('Each player loses all unspent mana.');
        $this->assertSame([0, 0], [$this->game->players[0]->manaPool->total(), $this->game->players[1]->manaPool->total()]);
        $this->assertFalse($this->object($mountain)->tapped);
    }

    /** Viewpoint Synchronization. */
    public function testTwoEnterAndTheOtherGoesToTheHand(): void
    {
        $forests = array_map(fn (string $name) => $this->inLibrary(0, $name, 'Basic Land — Forest', ''), ['One', 'Two', 'Three']);
        $this->does('Search your library for up to three basic land cards and reveal them. Put two of them onto the battlefield tapped and the other into your hand, then shuffle.');
        $this->takes(...$forests);
        $this->rejects(fn () => $this->takes($forests[0]));
        $this->takes($forests[0], $forests[2]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND, GameObject::BATTLEFIELD], array_map($this->zone(...), $forests));
        $this->assertTrue($this->object($forests[0])->tapped && $this->object($forests[2])->tapped);
    }

    /** Viewpoint Synchronization, when only two are found. */
    public function testWithNoThirdBothEnter(): void
    {
        $forests = array_map(fn (string $name) => $this->inLibrary(0, $name, 'Basic Land — Forest', ''), ['One', 'Two', 'Three']);
        $this->does('Search your library for up to three basic land cards and reveal them. Put two of them onto the battlefield tapped and the other into your hand, then shuffle.');
        $this->takes($forests[0], $forests[1]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::LIBRARY], array_map($this->zone(...), $forests));
    }

    /** Tasigur, the Golden Fang. */
    public function testAnOpponentChoosesWhatComesBack(): void
    {
        [$one, $two, $land] = [$this->inGraveyard(0, 'One'), $this->inGraveyard(0, 'Two'), $this->inGraveyard(0, 'Forest', 'Basic Land — Forest', '')];
        $id = $this->bear(0, 'Fang', "{0}: Mill two cards, then return a nonland card of an opponent's choice from your graveyard to your hand.");
        $this->game->activate(0, $id, 0);
        $this->settle();
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(1, $choice['seat'], 'The opponent is asked.');
        $this->assertNotContains($land, $choice['eligible']);
        $this->game->take(1, [$two]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], [$this->zone($one), $this->zone($two)]);
    }

    /** The Elderspell. */
    public function testCountersForEachPlaneswalkerDestroyed(): void
    {
        $walker = fn (int $seat, string $name) => $this->made($seat, 'Legendary Planeswalker — Test', '[+1]: Draw a card.', ['name' => $name, 'loyalty' => '3']);
        [$mine, $one, $two] = [$walker(0, 'Mine'), $walker(1, 'One'), $walker(1, 'Two')];
        $this->object($mine)->addCounters('loyalty', 3 - $this->object($mine)->counter('loyalty'));
        foreach ([$one, $two] as $id) {
            $this->object($id)->addCounters('loyalty', 3 - $this->object($id)->counter('loyalty'));
        }
        $this->game->cast(0, $this->made(0, 'Sorcery', 'Destroy any number of target planeswalkers. Choose a planeswalker you control. Put two loyalty counters on it for each planeswalker destroyed this way.', [], GameObject::HAND), 0, ["o:{$one}", "o:{$two}", '-']);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$mine]);
            $this->settle();
        }
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, 7], [$this->zone($one), $this->zone($two), $this->object($mine)->counter('loyalty')]);
    }

    /** Tifa's Limit Break. */
    public function testTriplesPowerAndToughness(): void
    {
        $bear = $this->bear(0, 'Bear', '', ['power' => '2', 'toughness' => '3']);
        $this->does("Triple target creature's power and toughness until end of turn.", [$bear]);
        $this->assertSame([6, 9], [$this->game->power($this->object($bear)), $this->game->toughness($this->object($bear))]);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([2, 3], [$this->game->power($this->object($bear)), $this->game->toughness($this->object($bear))]);
    }

    /** The Neutrinos. */
    public function testComesBackAttacking(): void
    {
        $friend = $this->bear(0, 'Friend');
        $id = $this->bear(0, 'Racers', 'Whenever Racers attack, exile up to one target creature you own, then return it to the battlefield under your control tapped and attacking.');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$id]);
        $this->game->chooseTriggerTargets(0, ["o:{$friend}"]);
        $this->settle();
        $this->assertTrue($this->object($friend)->tapped);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(16, $this->life(1), 'Both dealt damage.');
    }

    /** Way of the Mind Sculptor. */
    public function testOnlyAnAbilityThatCostsTwoOrMore(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you activate a loyalty ability, if you removed two or more loyalty counters to activate it, you gain 5 life.');
        foreach (['[+1]' => 20, '[−1]' => 20, '[−2]' => 25] as $cost => $life) {
            $walker = $this->made(0, 'Planeswalker — Test', "{$cost}: Each opponent loses 1 life.", ['name' => "Walker {$cost}", 'loyalty' => '4']);
            $this->object($walker)->addCounters('loyalty', 4 - $this->object($walker)->counter('loyalty'));
            $this->game->activate(0, $walker, 0);
            $this->settle();
            $this->assertSame($life, $this->life(0), $cost);
        }
    }

    /** Vizier of the Anointed. */
    public function testEmbalmingIsActivatingAnAbility(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you activate an eternalize or embalm ability, you gain 3 life.');
        $mummy = $this->bear(0, 'Mummy', 'Embalm {0}', [], 'Creature — Bear', GameObject::GRAVEYARD);
        $this->game->embalm(0, $mummy, 'embalm');
        $this->settle();
        $this->assertSame([23, 1], [$this->life(0), count($this->tokens(0))]);
        $scavenger = $this->bear(0, 'Scavenger', 'Scavenge {0}', [], 'Creature — Bear', GameObject::GRAVEYARD);
        $this->bear(0);
        $this->game->embalm(0, $scavenger, 'scavenge');
        $this->settle();
        $this->assertSame(23, $this->life(0), 'Scavenge is neither.');
    }

    /** Valgavoth's Onslaught. */
    public function testCountersOnAllThatWasManifested(): void
    {
        $bear = $this->bear(0);
        $this->lands(0, 'Forest', 2);
        for ($i = 0; $i < 4; $i++) {
            $this->inLibrary(0, "Card {$i}");
        }
        $this->does('Manifest dread X times, then put X +1/+1 counters on each of those creatures.', [], 2, ['manaCost' => '{X}']);
        while ($this->game->choiceAwaiting() !== null) {
            $this->takes($this->game->choiceAwaiting()['eligible'][0]);
        }
        $down = array_values(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->faceDown));
        $this->assertSame([2, 2], array_map(fn (GameObject $o) => $o->counter('+1/+1'), $down));
        $this->assertSame(0, $this->object($bear)->counter('+1/+1'));
    }

    /** World War Hulk. */
    public function testTheNextCreatureSpellIsFree(): void
    {
        [$blue, $first, $second] = [$this->made(0, 'Creature — Fish', '', ['name' => 'Fish', 'manaCost' => '{1}{U}', 'colors' => ['U'], 'power' => '1', 'toughness' => '1'], GameObject::HAND), ...array_map(fn (string $name) => $this->bear(0, $name, zone: GameObject::HAND), ['First', 'Second'])];
        $this->does('The next red or green creature spell you cast this turn can be cast without paying its mana cost.');
        $this->rejects(fn () => $this->game->cast(0, $blue, 0, [], 'conditional'));
        $this->game->cast(0, $first, 0, [], 'conditional');
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($first));
        $this->rejects(fn () => $this->game->cast(0, $second, 0, [], 'conditional'));
    }

    /** Rain of Gore. */
    public function testLifeFromASpellIsLostInstead(): void
    {
        $this->made(0, 'Enchantment', 'If a spell or ability would cause its controller to gain life, that player loses that much life instead.');
        $this->does('You gain 3 life.');
        $this->game->cast(0, $this->made(0, 'Sorcery', 'Target opponent gains 2 life.', [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
        $this->assertSame([17, 22], [$this->life(0), $this->life(1)], 'Only its controller loses it.');
        $this->attacksWith($this->bear(0, 'Bat', 'Lifelink'));
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(19, $this->life(0), 'No spell or ability causes what lifelink does.');
    }

    /** Plagiarize. */
    public function testDrawsWhatTheOtherWouldDraw(): void
    {
        $this->game->cast(0, $this->made(0, 'Instant', 'Until end of turn, if target player would draw a card, instead that player skips that draw and you draw a card.', [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
        foreach ([0, 0, 1, 1] as $i => $seat) {
            $this->inLibrary($seat, "Card {$i}");
        }
        $this->game->cast(0, $this->made(0, 'Sorcery', 'Target player draws two cards.', [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
        $this->assertSame([2, 0], [count($this->game->players[0]->hand), count($this->game->players[1]->hand)]);
        $this->does('Draw a card.');
        $this->assertCount(3, $this->game->players[0]->hand);
    }

    /** Sacred Ground. */
    public function testALandDestroyedByAnOpponentComesBack(): void
    {
        $this->made(1, 'Enchantment', 'Whenever a spell or ability an opponent controls causes a land to be put into your graveyard from the battlefield, return that card to the battlefield.');
        [$land] = $this->lands(1, 'Mountain', 1);
        $own = $this->made(1, 'Land', '{T}, Sacrifice this land: You gain 1 life.');
        $this->does('Destroy target land.', [$land]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($land));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->activate(1, $own, 0);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($own), 'Its owner did that.');
    }

    /** Pure Intentions, Spiritual Focus. */
    public function testDiscardedBecauseOfAnOpponent(): void
    {
        $this->made(1, 'Enchantment', 'Whenever a spell or ability an opponent controls causes you to discard a card, you gain 2 life.');
        $card = $this->bear(1, 'Card', zone: GameObject::HAND);
        $this->does('Each opponent discards a card.');
        $this->assertSame([GameObject::GRAVEYARD, 22], [$this->zone($card), $this->life(1)]);
        $this->bear(1, 'Other', zone: GameObject::HAND);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->cast(1, $this->made(1, 'Sorcery', 'Discard a card.', [], GameObject::HAND));
        $this->settle();
        $this->assertSame(22, $this->life(1), 'Their own spell is not an opponent\'s.');
    }

    /** Open the Way. */
    public function testXHasAHighestValue(): void
    {
        $this->lands(0, 'Forest', 4);
        [$one, $two, $three] = array_map(fn (string $name) => $this->inLibrary(0, $name, 'Basic Land — Forest', ''), ['One', 'Two', 'Three']);
        $text = "X can't be greater than the number of players in the game.\nReveal cards from the top of your library until you reveal X land cards. Put those land cards onto the battlefield tapped and the rest on the bottom of your library in a random order.";
        $spell = $this->made(0, 'Sorcery', $text, ['manaCost' => '{X}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 3));
        $this->game->cast(0, $spell, 2);
        $this->settle();
        $this->assertSame([GameObject::LIBRARY, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$one, $two, $three]));
    }

    /** Rottenmouth Viper. */
    public function testAskedOnceForEachCounter(): void
    {
        $viper = $this->bear(0, 'Viper', "Whenever Viper attacks, put a blight counter on it. Then for each blight counter on it, each opponent loses 4 life unless that player sacrifices a nonland permanent of their choice or discards a card.");
        $this->object($viper)->addCounters('blight', 1);
        $bear = $this->bear(1);
        $this->attacksWith($viper);
        $this->assertSame('optional_cost', $this->game->decision(1));
        $this->game->chooseOptional(1, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame(['graveyard', 16], [$this->zone($bear), $this->life(1)], 'With nothing left, the second time costs life.');
    }

    /** Sift Through Sands. */
    public function testBothSpellsWereCastThisTurn(): void
    {
        $god = $this->inLibrary(0, 'The Unspeakable');
        $text = "If you've cast a spell named Peer Through Depths and a spell named Reach Through Mists this turn, you may search your library for a card named The Unspeakable, put it onto the battlefield, then shuffle.";
        $this->does('You gain 1 life.', more: ['name' => 'Peer Through Depths']);
        $this->does($text);
        $this->assertNull($this->game->choiceAwaiting());
        $this->does('You gain 1 life.', more: ['name' => 'Reach Through Mists']);
        $this->does($text);
        if ($this->game->decision(0) === 'optional_cost') {
            $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
            $this->settle();
        }
        if ($this->game->choiceAwaiting() !== null) {
            $this->takes($god);
        }
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($god));
    }

    /** Noggle Hedge-Mage. */
    public function testTapsBothOrNeither(): void
    {
        foreach (['decline' => false, 'accept' => true] as $option => $tapped) {
            [$one, $two] = [$this->bear(1, 'One'), $this->bear(1, 'Two')];
            $id = $this->made(0, 'Creature — Noggle', 'When this creature enters, you may tap two target permanents.', ['name' => 'Mage', 'power' => '2', 'toughness' => '2'], GameObject::HAND);
            $this->game->cast(0, $id);
            $this->settle();
            $this->game->chooseTriggerTargets(0, ["o:{$one}", "o:{$two}"]);
            $this->settle();
            $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
            $this->settle();
            $this->assertSame([$tapped, $tapped], [$this->object($one)->tapped, $this->object($two)->tapped]);
        }
    }

    /** Spark Rupture. */
    public function testPlaneswalkersAreCreaturesAsBigAsTheirLoyalty(): void
    {
        $walker = $this->made(1, 'Legendary Planeswalker — Test', '[+1]: Draw a card.', ['name' => 'Walker', 'loyalty' => '4']);
        $this->object($walker)->addCounters('loyalty', 4 - $this->object($walker)->counter('loyalty'));
        $this->made(0, 'Enchantment', 'Each planeswalker with one or more loyalty counters on it loses all abilities and is a creature with power and toughness each equal to the number of loyalty counters on it.');
        $this->restore();
        $this->assertTrue($this->game->isCreature($this->object($walker)));
        $this->assertSame([4, 4], [$this->game->power($this->object($walker)), $this->game->toughness($this->object($walker))]);
        $this->does('Put two loyalty counters on target creature.', [$walker]);
        $this->assertSame(6, $this->game->power($this->object($walker)));
    }

    /** Oath of Kaya. */
    public function testWhoeverAttacksAPlaneswalkerIsHurt(): void
    {
        $this->made(1, 'Enchantment', 'Whenever an opponent attacks a planeswalker you control with one or more creatures, CARDNAME deals 2 damage to that player and you gain 2 life.');
        $walker = $this->made(1, 'Legendary Planeswalker — Test', '[+1]: Draw a card.', ['name' => 'Walker', 'loyalty' => '9']);
        $this->object($walker)->addCounters('loyalty', 9 - $this->object($walker)->counter('loyalty'));
        [$one, $two, $three] = [$this->bear(0, 'One'), $this->bear(0, 'Two'), $this->bear(0, 'Three')];
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$one, $two, $three], [$one => $walker, $two => $walker]);
        $this->settle();
        $this->assertSame([18, 22], [$this->life(0), $this->life(1)], 'Once, however many attack it.');
    }

    /** Strata Scythe. */
    public function testCountsLandsWithTheNameOfTheExiledCard(): void
    {
        $this->lands(0, 'Forest', 1);
        $this->lands(1, 'Forest', 2);
        $this->lands(1, 'Mountain', 1);
        $forest = $this->made(0, 'Basic Land — Forest', '', ['name' => 'Forest'], GameObject::LIBRARY);
        $bear = $this->bear(0);
        $scythe = $this->does("When this Equipment enters, search your library for a land card, exile it, then shuffle.\nEquipped creature gets +1/+1 for each land on the battlefield with the same name as the exiled card.", type: 'Artifact — Equipment');
        $this->takes($forest);
        $this->object($scythe)->attachedTo = $bear;
        $this->restore();
        $this->assertSame(GameObject::EXILE, $this->zone($forest));
        $this->assertSame(5, $this->game->power($this->object($bear)));
    }

    /** The Hunger Tide Rises. */
    public function testFindsACreatureThatIsNoMoreThanWhatWasSacrificed(): void
    {
        $bears = array_map(fn (string $name) => $this->bear(0, $name), ['One', 'Two', 'Three']);
        [$small, $big] = [$this->inLibrary(0, 'Small', cost: '{1}{G}'), $this->inLibrary(0, 'Big', cost: '{4}{G}')];
        $this->does('Sacrifice any number of creatures. Search your library and/or graveyard for a creature card with mana value less than or equal to the number of creatures sacrificed this way and put it onto the battlefield. If you search your library this way, shuffle.');
        $this->answer($bears[0]);
        $this->answer($bears[1]);
        $this->answer(null);
        $choice = $this->game->choiceAwaiting();
        $this->assertContains($small, $choice['eligible']);
        $this->assertNotContains($big, $choice['eligible']);
        $this->takes($small);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($small), $this->zone($bears[2])]);
    }

    /** Wicked Guardian. */
    public function testDamagesOneOfItsOwnToDraw(): void
    {
        $this->inLibrary(0, 'Card');
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $guardian = $this->does('When this creature enters, you may have it deal 2 damage to another creature you control. If you do, draw a card.', more: ['name' => 'Guardian', 'power' => '2', 'toughness' => '2'], type: 'Creature — Vampire');
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $guardian));
        $this->answer($two);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, 1], [$this->zone($one), $this->zone($two), count($this->game->players[0]->hand)]);
    }

    /** Vraska, the Silencer. */
    public function testComesBackAsATreasure(): void
    {
        $this->made(0, 'Enchantment', "Whenever a nontoken creature an opponent controls dies, you may pay {1}. If you do, return that card to the battlefield tapped under your control. It's a Treasure artifact with \"{T}, Sacrifice this artifact: Add one mana of any color,\" and it loses all other card types.");
        $this->lands(0, 'Forest', 1);
        $bear = $this->bear(1);
        $this->does('Destroy target creature.', [$bear]);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $back = $this->object($bear);
        $this->assertSame([GameObject::BATTLEFIELD, 0, true, ['Artifact']], [$back->zone, $back->controller, $back->tapped, $back->definition()->types]);
        $this->assertContains('Treasure', $back->definition()->subtypes);
    }

    /** Void. */
    public function testEverythingOfTheChosenManaValue(): void
    {
        [$two, $three] = [$this->bear(1, 'Two'), $this->bear(1, 'Three', '', ['manaCost' => '{2}{G}'])];
        [$inHand, $other] = [$this->bear(1, 'Hand Two', zone: GameObject::HAND), $this->bear(1, 'Hand Three', '', ['manaCost' => '{2}{G}'], zone: GameObject::HAND)];
        $this->game->cast(0, $this->made(0, 'Sorcery', 'Choose a number. Destroy all artifacts and creatures with mana value equal to that number. Then target player reveals their hand and discards all nonland cards with mana value equal to the number.', [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], '2');
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::HAND], array_map($this->zone(...), [$two, $three, $inHand, $other]));
    }

    /** Thought Hemorrhage. */
    public function testDamageForEachCardWithTheChosenName(): void
    {
        foreach (['Bear', 'Bear', 'Other'] as $name) {
            $this->bear(1, $name, zone: GameObject::HAND);
        }
        $this->game->cast(0, $this->made(0, 'Sorcery', 'Choose a nonland card name. Target player reveals their hand. CARDNAME deals 3 damage to that player for each card with the chosen name revealed this way.', [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'Bear');
        $this->settle();
        $this->assertSame(14, $this->life(1));
    }

    /** Requiem Monolith. */
    public function testItsControllerMayHurtItToDraw(): void
    {
        $this->inLibrary(1, 'Card');
        $bear = $this->bear(1, 'Bear', '', ['toughness' => '3']);
        $monolith = $this->made(0, 'Artifact', "{T}: Until end of turn, target creature gains \"Whenever this creature is dealt damage, you draw that many cards and lose that much life.\" That creature's controller may have this artifact deal 1 damage to it. Activate only as a sorcery.");
        $this->game->activate(0, $monolith, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame('optional_cost', $this->game->decision(1));
        $this->game->chooseOptional(1, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame([1, 1, 19, 20], [$this->object($bear)->damage, count($this->game->players[1]->hand), $this->life(1), $this->life(0)]);
    }

    /** Realmbreaker, the Invasion Tree. */
    public function testALandFromTheirGraveyardOnly(): void
    {
        $mine = $this->inGraveyard(0, 'Forest', 'Basic Land — Forest', '');
        $theirs = $this->inGraveyard(1, 'Swamp', 'Basic Land — Swamp', '');
        $id = $this->made(0, 'Artifact', '{0}, {T}: Target opponent mills three cards. Put a land card from their graveyard onto the battlefield tapped under your control. It gains "If this land would leave the battlefield, exile it instead of putting it anywhere else."');
        $this->game->activate(0, $id, 0, ['p:1']);
        $this->settle();
        $this->assertNotContains($mine, $this->game->choiceAwaiting()['eligible']);
        $this->takes($theirs);
        $this->assertSame([GameObject::BATTLEFIELD, 0, true], [$this->zone($theirs), $this->object($theirs)->controller, $this->object($theirs)->tapped]);
        $this->does('Destroy target land.', [$theirs]);
        $this->assertSame(GameObject::EXILE, $this->zone($theirs));
    }

    /** Sorcerer Class. */
    public function testManaForLevelsAndSpells(): void
    {
        $class = $this->made(0, 'Enchantment — Class', "{U}: Level 2\nCreatures you control have \"{T}: Add {U} or {R}. Spend this mana only to cast an instant or sorcery spell or to gain a Class level.\"\n{U}{R}: Level 3\nWhenever you cast an instant or sorcery spell, that spell deals damage to each opponent equal to the number of instant and sorcery spells you've cast this turn.");
        $this->lands(0, 'Island', 1);
        $bears = [$this->bear(0), $this->bear(0)];
        $levels = fn (): array => array_keys($this->object($class)->definition()->activated);
        $this->game->activate(0, $class, $levels()[0]);
        $this->settle();
        $this->game->activate(0, $class, $levels()[1]);
        $this->settle();
        $this->assertTrue($this->object($bears[0])->tapped && $this->object($bears[1])->tapped);
        $this->does('You gain 1 life.');
        $this->does('You gain 1 life.');
        $this->assertSame(17, $this->life(1), 'One for the first, two for the second.');
    }
}
