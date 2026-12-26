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

use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Enchantments that become Auras, what was so as a spell was cast, who
 * decides on attacks and blocks, and other wordings that few cards have.
 *
 * @covers \MTGPocket\Game\BecomeText
 * @covers \MTGPocket\Game\ConditionText
 * @covers \MTGPocket\Game\CounterText
 * @covers \MTGPocket\Game\Steering
 * @covers \MTGPocket\Game\WordingText
 */
final class RareWordingsTest extends CopyTestCase
{
    private function says(string $option, int $seat = 0): void
    {
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    private function aims(int|string ...$targets): void
    {
        $this->assertNotNull($this->game->triggerAwaitingTargets());
        $this->game->chooseTriggerTargets(0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    private function held(string $type, string $cost = '{0}', string $name = 'Held', string $text = '', int $seat = 0): int
    {
        return $this->made($seat, $type, $text, ['name' => $name, 'manaCost' => $cost], GameObject::HAND);
    }

    private function buried(int $seat, string $name = 'Bones', string $type = 'Creature — Skeleton', string $cost = '{1}{B}'): int
    {
        return $this->made($seat, $type, '', ['name' => $name, 'manaCost' => $cost, 'colors' => ['B']], GameObject::GRAVEYARD);
    }

    private function onTop(int $seat, string $type, string $name, string $text = '', string $cost = '{0}'): int
    {
        return $this->made($seat, $type, $text, ['name' => $name, 'manaCost' => $cost], GameObject::LIBRARY);
    }

    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    private function counted(int $id, string $kind, int $many = 1): int
    {
        $this->game->objects[$id]->addCounters($kind, $many);

        return $id;
    }

    private function uses(int $id, int $index = 0, array $targets = [], ?int $x = null, int $seat = 0): void
    {
        $this->game->activate($seat, $id, $index, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets), $x);
        $this->settle();
    }

    private function goes(int $id, array $targets = [], int $x = 0, string|array $how = ''): void
    {
        $this->game->cast(0, $id, $x, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets), $how);
        $this->settle();
    }

    public function testAnEnchantmentBecomesAnAuraOnWhatItManifests(): void
    {
        $top = $this->onTop(0, 'Creature — Giant', 'Giant', '', '{4}{G}');
        $form = $this->does("When CARDNAME enters, it becomes an Aura with enchant creature. Manifest the top card of your library and attach CARDNAME to it.\nEnchanted creature has flying and lifelink.", [], 0, ['name' => 'Form'], 'Enchantment');
        $this->assertSame($top, $this->game->objects[$form]->attachedTo);
        $this->assertTrue($this->game->objects[$top]->faceDown);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$top], 'lifelink'));
        $this->assertContains('Aura', $this->game->objects[$form]->definition()->subtypes);
        // As any Aura it goes with the creature it is on.
        $this->does('Destroy target creature.', [$top]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($top), $this->zone($form)]);
    }

    public function testForestsAndSaprolingsAreBoth(): void
    {
        $forest = $this->battlefield(0, 'Forest');
        $token = $this->made(1, 'Token Creature — Saproling', '', ['name' => 'Saproling', 'power' => '3', 'toughness' => '3']);
        $this->made(0, 'Enchantment', 'All Forests and all Saprolings are 1/1 green Saproling creatures and Forest lands in addition to their other types.');
        foreach ([$forest, $token] as $id) {
            $object = $this->game->objects[$id];
            $this->assertSame([1, 1], [$this->game->power($object), $this->game->toughness($object)]);
            $this->assertSame([], array_diff(['Saproling', 'Forest'], $object->definition()->subtypes));
            $this->assertSame([], array_diff(['Land', 'Creature'], $object->definition()->types));
        }
    }

    public function testAPlaneswalkerWithASwordIsOneNoMore(): void
    {
        $walker = $this->made(0, 'Legendary Planeswalker — Zorp', "[+1]: You gain 1 life.\n[−7]: Draw a card.", ['name' => 'Zorp', 'loyalty' => '4']);
        $sword = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +1/+1 for each counter on it.\nEquipped permanent isn't a planeswalker and is a creature in addition to its other types.\nEquip planeswalker {0}", ['name' => 'Sword']);
        $this->uses($sword, 0, [$walker]);
        $worn = $this->game->objects[$walker];
        $this->assertSame($walker, $this->game->objects[$sword]->attachedTo);
        $this->assertSame([false, true], [$worn->definition()->isPlaneswalker(), $this->game->isCreature($worn)]);
        $this->assertSame(4, $this->game->power($worn));
        // Its loyalty abilities are still there, and one more counter makes it bigger.
        $this->uses($walker);
        $this->assertSame([21, 5], [$this->life(0), $this->game->power($worn)]);
    }

    public function testTheModifiedCreaturesThereWereAsItWasCast(): void
    {
        $this->counted($mine = $this->bear(0), '+1/+1');
        $this->counted($this->bear(0, 'Other'), 'oil');
        $big = $this->bear(1, 'Big', '', ['power' => '6', 'toughness' => '6']);
        $spell = $this->held('Instant', '{0}', 'Exploit', 'Target creature gets -2/-2 until end of turn. It gets an additional -1/-1 until end of turn for each modified creature you controlled as you cast CARDNAME.');
        $this->game->cast(0, $spell, 0, ["o:{$big}"]);
        // What is modified later, or no more, doesn't count.
        $this->game->objects[$mine]->addCounters('+1/+1', -1);
        $this->settle();
        $this->assertSame(2, $this->game->power($this->game->objects[$big]));
    }

    public function testACardIsDrawnWhenTheModifiedCreatureWasSacrificed(): void
    {
        foreach ([true, false] as $modified) {
            $this->game = $this->newGame();
            $mine = $this->bear(0);
            if ($modified) {
                $this->counted($mine, '+1/+1');
            }
            $theirs = $this->bear(1);
            $hand = count($this->game->players[0]->hand);
            $spell = $this->held('Sorcery', '{0}', 'Throwdown', "As an additional cost to cast this spell, sacrifice a creature or sacrifice a modified creature.\nDestroy target creature or planeswalker. If the modified creature was sacrificed, draw a card.");
            $this->goes($spell, [$theirs]);
            $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($mine), $this->zone($theirs)]);
            $this->assertCount($hand + ($modified ? 1 : 0), $this->game->players[0]->hand);
        }
    }

    public function testASpellCostsLessForWhoseGraveyardIsFull(): void
    {
        $text = "CARDNAME costs {3} less to cast if it targets a creature whose controller has eight or more cards in their graveyard.\nGain control of target creature with mana value X.";
        $this->lands(0, 'Island', 3);
        $theirs = $this->bear(1, 'Free', '', ['manaCost' => '{0}']);
        $spell = $this->held('Sorcery', '{X}{3}{U}{U}{U}', 'Domination', $text);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$theirs}"]));
        for ($i = 0; $i < 8; $i++) {
            $this->buried(1, "Bones {$i}");
        }
        $this->goes($spell, [$theirs]);
        $this->assertSame(0, $this->game->objects[$theirs]->controller);
    }

    public function testCreaturesEnterAsMutantsWithCounters(): void
    {
        $this->bear(0, 'Biomancer', "Each other creature you control enters with a number of additional +1/+1 counters on it equal to CARDNAME's power and as a Mutant in addition to its other types.");
        $bear = $this->held('Creature — Bear', '{0}', 'Cub');
        $this->goes($bear);
        $this->assertSame(2, $this->counters($bear));
        $this->assertSame(['Bear', 'Mutant'], $this->game->objects[$bear]->definition()->subtypes);
        $this->does('Return target creature to its owner\'s hand.', [$bear]);
        $this->assertSame(['Bear'], $this->game->objects[$bear]->definition()->subtypes);
    }

    public function testWhatIsExiledToCraftWithIsToldOfIt(): void
    {
        $gnome = $this->bear(0, 'Gnome', "When CARDNAME dies, you gain 1 life and draw a card.\nWhen CARDNAME is exiled from the battlefield while you're activating a craft ability, you gain 1 life and draw a card.", [], 'Artifact Creature — Gnome');
        $other = $this->bear(0, 'Second', "When CARDNAME is exiled from the battlefield while you're activating a craft ability, you gain 1 life and draw a card.", [], 'Artifact Creature — Gnome');
        $this->does('Exile target creature.', [$other]);
        $this->assertSame(20, $this->life(0));
        $relic = $this->made(0, 'Artifact', 'Craft with artifact {0}', ['name' => 'Relic', 'layout' => 'transform', 'back' => ['name' => 'Risen', 'type' => 'Artifact', 'manaCost' => '', 'text' => '']]);
        $hand = count($this->game->players[0]->hand);
        $this->uses($relic);
        $this->assertSame([GameObject::EXILE, 21], [$this->zone($gnome), $this->life(0)]);
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
    }

    public function testOnePoisonCounterAndNoMoreThisTurn(): void
    {
        $this->bear(1, 'Cure', 'If you would get one or more poison counters, instead you get one poison counter and you can\'t get additional poison counters this turn.');
        $poison = fn (int $seat) => $this->goes($this->held('Instant', '{0}', 'Venom', 'Target player gets three poison counters.'), ["p:{$seat}"]);
        $poison(0);
        $poison(1);
        $this->assertSame([3, 1], array_map(fn (int $seat) => $this->game->players[$seat]->poison, [0, 1]));
        $poison(1);
        $this->assertSame(1, $this->game->players[1]->poison);
        // The next turn there can be another.
        $this->passUntil(Step::PrecombatMain, 3);
        $poison(1);
        $this->assertSame(2, $this->game->players[1]->poison);
    }

    public function testAnotherPlayersBlocksAreChosen(): void
    {
        $this->bear(0, 'Odric', 'Whenever CARDNAME and at least three other creatures attack, you choose which creatures block this combat and how those creatures block.');
        $odric = array_key_last($this->game->objects);
        $others = [$this->bear(0, 'One'), $this->bear(0, 'Two'), $this->bear(0, 'Three')];
        $wall = $this->bear(1, 'Wall');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$odric, ...$others]);
        $this->assertSame(1, $this->game->decidesFor(1));
        $this->settle();
        $this->assertSame(1, $this->game->decidesFor(1), 'Only its blocks are not its own.');
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertSame('block', $this->game->decision(1));
        $this->assertSame(0, $this->game->decidesFor(1));
        $this->restore();
        $this->assertSame(0, $this->game->decidesFor(1));
        $this->game->declareBlockers(1, [$wall => $others[0]]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([0, 1], [$this->game->decidesFor(0), $this->game->decidesFor(1)]);
    }

    public function testACardGoesThirdFromTheTop(): void
    {
        $card = $this->held('Sorcery', '{4}', 'Plan', '', 1);
        $this->made(1, 'Land', '', ['name' => 'Barren'], GameObject::HAND);
        $spell = $this->held('Sorcery', '{0}', 'Hours', 'Target player reveals their hand. You choose a nonland card from it. That player puts that card into their library third from the top.');
        $this->goes($spell, ['p:1']);
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($card);
        }
        $library = $this->game->players[1]->library;
        $this->assertSame($card, $library[count($library) - 3]);
    }

    public function testAsManyCardsAsAPowerOfTwo(): void
    {
        foreach ([0 => 1, 3 => 8] as $x => $cards) {
            $this->game = $this->newGame();
            $this->lands(0, 'Island', 2 * $x);
            $spell = $this->held('Sorcery', '{X}{X}', 'Mathemagics', 'Target player draws 2ˣ cards.');
            $hand = count($this->game->players[0]->hand);
            $this->goes($spell, ['p:0'], $x);
            $this->assertCount($hand - 1 + $cards, $this->game->players[0]->hand);
        }
    }

    public function testEightThingsOfOneNameWinTheGame(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->made(0, 'Artifact', '', ['name' => 'Cog']);
        }
        $this->made(0, 'Artifact', '', ['name' => 'Other']);
        $cog = $this->made(0, 'Artifact', '', ['name' => 'Cog']);
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant artifact you control\nAt the beginning of your upkeep, create a token that's a copy of enchanted artifact. Then if you control eight or more artifacts with the same name as one another, you win the game.", ['name' => 'Production']);
        $this->game->objects[$aura]->attachedTo = $cog;
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertSame(0, $this->game->winner);
    }

    public function testAttacksAreChosenForAWholeTurn(): void
    {
        $this->goes($this->held('Instant', '{0}', 'Warcraft', "Cast this spell only before attackers are declared.\nYou choose which creatures attack this turn.\nYou choose which creatures block this turn and how those creatures block."));
        $this->bear(0);
        $wall = $this->bear(1);
        $theirs = $this->held('Instant', '{0}', 'Second', "Cast this spell only before attackers are declared.\nYou choose which creatures attack this turn.", 1);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame(1, $this->game->decidesFor(1), 'It was for one turn.');
        // The other player's turn: who cast it says what attacks.
        $mine = $this->held('Instant', '{0}', 'Third', "Cast this spell only before attackers are declared.\nYou choose which creatures attack this turn.");
        $this->game->pass(1);
        $this->goes($mine);
        $this->passUntil(Step::DeclareAttackers, 2);
        $this->assertSame(['attack', 0], [$this->game->decision(1), $this->game->decidesFor(1)]);
        $this->game->declareAttackers(1, [$wall]);
        $this->assertSame(1, $this->game->decidesFor(1));
        $this->rejects(fn () => $this->game->cast(1, $theirs));
    }

    public function testVanishingOnceItIsTurnedFaceUp(): void
    {
        $this->lands(0, 'Island', 3);
        $djinn = $this->held('Creature — Djinn', '{7}{U}', 'Djinn', "Flying\nMorph {2}{U}\nWhen CARDNAME is turned face up, put two time counters on it and it gains vanishing.");
        $this->game->cast(0, $djinn, 0, [], 'morph');
        $this->settle();
        $this->passUntil(Step::PrecombatMain, 3);
        $this->game->activate(0, $djinn, 0);
        $this->settle();
        $this->assertSame(2, $this->counters($djinn, 'time'));
        $this->passUntil(Step::PrecombatMain, 5);
        $this->assertSame([1, GameObject::BATTLEFIELD], [$this->counters($djinn, 'time'), $this->zone($djinn)]);
        $this->passUntil(Step::PrecombatMain, 7);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($djinn));
    }

    public function testNegativePowerDealsDamageAsIfPositive(): void
    {
        $loot = $this->bear(0, 'Loot', 'If CARDNAME\'s power is negative, he assigns combat damage as though his power were positive.', ['power' => '-3', 'toughness' => '4']);
        $plain = $this->bear(0, 'Plain', '', ['power' => '-1']);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$loot, $plain]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(17, $this->life(1));
    }

    public function testEitherWayWithAsManySwamps(): void
    {
        $this->lands(0, 'Swamp', 2);
        $theirs = $this->bear(1, 'Theirs');
        $mine = $this->bear(0);
        foreach ([[$theirs, 1], [$mine, 0]] as [$target, $mode]) {
            $walker = $this->made(0, 'Legendary Planeswalker — Liliana', '[−3]: Target creature gets +X/+X or -X/-X until end of turn, where X is the number of Swamps you control.', ['name' => "Liliana {$mode}", 'loyalty' => '4']);
            $definition = $this->game->objects[$walker]->definition();
            $this->assertCount(2, $definition->activated);
            $this->uses($walker, $mode, [$target]);
            $this->assertSame(1, $this->counters($walker, 'loyalty'));
        }
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($theirs));
        $this->assertSame(4, $this->game->power($this->game->objects[$mine]));
    }

    public function testEachOfThoseDealsDamageBack(): void
    {
        $inferno = $this->bear(0, 'Inferno', '{T}: CARDNAME deals damage equal to its power divided as you choose among any number of target creatures. Each of those creatures deals damage equal to its power to CARDNAME.', ['power' => '4', 'toughness' => '5']);
        [$one, $two] = [$this->bear(1, 'One'), $this->bear(1, 'Two', '', ['power' => '1', 'toughness' => '3'])];
        $this->game->activate(0, $inferno, 0, ["o:{$one}", "o:{$two}", ...array_fill(0, 4, '-')]);
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], '2');
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 2, 3], [$this->zone($one), $this->game->objects[$two]->damage, $this->game->objects[$inferno]->damage]);
    }

    public function testASpellWithSplitSecondOnlyWhenItIsKicked(): void
    {
        foreach (['kicker' => false, '' => true] as $how => $answered) {
            $this->game = $this->newGame();
            $this->lands(0, 'Mountain', 3);
            $spell = $this->held('Sorcery', '{X}{R}', 'Disaster', "Kicker {R}\nIf CARDNAME was kicked, it has split second.\nCARDNAME deals X damage to each creature without flying and each player.");
            $answer = $this->held('Instant', '{0}', 'Answer', 'You gain 1 life.', 1);
            $this->game->cast(0, $spell, 1, [], $how === '' ? '' : 'kick');
            $this->restore();
            $this->game->pass(0);
            try {
                $this->game->cast(1, $answer);
                $this->assertTrue($answered);
            } catch (GameException) {
                $this->assertFalse($answered);
            }
            $this->settle();
            $this->assertSame([19, $answered ? 20 : 19], [$this->life(0), $this->life(1)]);
        }
    }

    public function testWhatHasTheSameNameEverywhereIsExiled(): void
    {
        $stone = $this->made(0, 'Artifact', '{0}, {T}, Sacrifice CARDNAME: Exile target nonland card from a graveyard, all other cards from graveyards with the same name as that card, and all permanents with that name.', ['name' => 'Stone']);
        $rats = [$this->buried(0, 'Rat'), $this->buried(0, 'Rat'), $this->buried(1, 'Rat'), $this->bear(1, 'Rat'), $this->bear(0, 'Rat')];
        $others = [$this->buried(1, 'Bat'), $this->bear(1, 'Bat')];
        $this->uses($stone, 0, [$rats[0]]);
        $this->assertSame(array_fill(0, 5, GameObject::EXILE), array_map($this->zone(...), $rats));
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), $others));
    }

    public function testNineLandsWithDifferentNames(): void
    {
        $monument = $this->made(0, 'Artifact', '{0}: CARDNAME becomes a 9/9 Phyrexian Construct artifact creature, loses all abilities, and gains indestructible and toxic 9. Activate only if there are nine or more lands with different names among the basic, Sphere, and Locus lands you control.', ['name' => 'Monument']);
        foreach (['Plains', 'Island', 'Swamp', 'Mountain', 'Forest', 'Forest'] as $name) {
            $this->battlefield(0, $name);
        }
        $this->made(0, 'Land — Sphere', '', ['name' => 'Hub']);
        $this->made(0, 'Land — Sphere', '', ['name' => 'Rim']);
        $this->made(0, 'Land — Desert', '', ['name' => 'Dune']);
        $this->made(0, 'Land — Locus', '', ['name' => 'Post']);
        $this->assertFalse($this->game->canActivate(0, $monument, 0), 'Eight names, and a Desert.');
        $this->made(0, 'Land — Locus', '', ['name' => 'Glade']);
        $this->uses($monument);
        $this->assertSame(9, $this->game->power($this->game->objects[$monument]));
    }

    public function testCountersForWhoeverIsAttackedAPlaneswalkerOf(): void
    {
        $this->bear(1, 'Mila', "Whenever an opponent attacks one or more planeswalkers you control, put a loyalty counter on each planeswalker you control.");
        $walker = $this->made(1, 'Legendary Planeswalker — Zorp', '[+1]: You gain 1 life.', ['name' => 'Zorp', 'loyalty' => '4']);
        $bear = $this->bear(0);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$bear], [$bear => $walker]);
        $this->settle();
        $this->assertSame(5, $this->counters($walker, 'loyalty'));
        $this->game = $this->newGame();
        $this->bear(1, 'Mila', 'Whenever an opponent attacks one or more planeswalkers you control, put a loyalty counter on each planeswalker you control.');
        $walker = $this->made(1, 'Legendary Planeswalker — Zorp', '[+1]: You gain 1 life.', ['name' => 'Zorp', 'loyalty' => '4']);
        $bear = $this->bear(0);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$bear]);
        $this->settle();
        $this->assertSame(4, $this->counters($walker, 'loyalty'));
    }

    public function testAHandThatWasEmptyAsTheTurnBegan(): void
    {
        $text = 'At the beginning of your upkeep, draw a card if you had no cards in hand at the beginning of this turn. If you had a card in hand, CARDNAME deals 1 damage to you.';
        foreach ([true, false] as $empty) {
            $this->game = $this->newGame();
            $this->made(0, 'Artifact', $text, ['name' => 'Crown']);
            if (! $empty) {
                $this->held('Sorcery', '{9}');
            }
            $this->passUntil(Step::PrecombatMain, 3);
            $this->assertSame($empty ? 20 : 19, $this->life(0));
            $this->assertCount(2, $this->game->players[0]->hand);
        }
    }

    public function testEverythingIsColorlessAndPaidWithAnything(): void
    {
        $lattice = $this->made(0, 'Artifact', "All permanents are artifacts in addition to their other types.\nAll cards that aren't on the battlefield, spells, and permanents are colorless.\nPlayers may spend mana as though it were mana of any color.", ['name' => 'Lattice']);
        $theirs = $this->bear(1);
        $held = $this->held('Creature — Bear', '{U}', 'Fish', '', 1);
        $buried = $this->buried(1);
        $island = $this->battlefield(1, 'Mountain');
        $this->game->plays(0);
        foreach ([$theirs, $held, $buried] as $id) {
            $this->assertSame([], $this->game->objects[$id]->definition()->colors);
        }
        $this->assertContains('Artifact', $this->game->objects[$theirs]->definition()->types);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->cast(1, $held);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($held), $this->game->objects[$island]->tapped]);
        $this->game->pass(1);
        $this->does('Destroy target artifact.', [$lattice], 0, [], 'Instant');
        $this->game->plays(0);
        $this->assertSame(['B'], $this->game->objects[$buried]->definition()->colors);
    }

    public function testOnlyWhatWasDealtDamageThisTurnCanBeATarget(): void
    {
        $drop = 'CARDNAME deals 1 damage to any target that was dealt damage this turn.';
        $hurt = $this->bear(1, 'Hurt', '', ['toughness' => '3']);
        $well = $this->bear(1, 'Well');
        $spell = $this->held('Instant', '{0}', 'Drop', $drop);
        foreach (["o:{$hurt}", "o:{$well}", 'p:1'] as $target) {
            $this->rejects(fn () => $this->game->cast(0, $spell, 0, [$target]));
        }
        $this->does('CARDNAME deals 1 damage to target creature.', [$hurt]);
        $this->goes($this->held('Instant', '{0}', 'Bolt', 'CARDNAME deals 1 damage to target player.'), ['p:1']);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$well}"]));
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ['p:0']));
        $this->goes($spell, ['p:1']);
        $this->goes($this->held('Instant', '{0}', 'Drop', $drop), [$hurt]);
        $this->assertSame([18, 2], [$this->life(1), $this->game->objects[$hurt]->damage]);
    }

    public function testZombiesForWhatWasInTheHand(): void
    {
        $gone = [$this->held('Creature — Rat', '{0}', 'Rat', '', 1), $this->held('Creature — Rat', '{0}', 'Rat', '', 1), $this->buried(1, 'Rat'), $this->onTop(1, 'Creature — Rat', 'Rat')];
        $this->goes($this->held('Sorcery', '{0}', 'Necromentia', 'Choose a card name other than a basic land card name. Search target opponent\'s graveyard, hand, and library for any number of cards with that name and exile them. That player shuffles, then creates a 2/2 black Zombie creature token for each card exiled from their hand this way.'), ['p:1']);
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'Rat');
        $this->settle();
        $this->assertSame(array_fill(0, 4, GameObject::EXILE), array_map($this->zone(...), $gone));
        $this->assertSame(['Zombie Token 2/2 B Token Creature — Zombie', 'Zombie Token 2/2 B Token Creature — Zombie'], array_map($this->is(...), $this->tokens(1)));
    }

    public function testProtectionFromTheTypesOfTheExiledCard(): void
    {
        $relic = $this->buried(1, 'Relic', 'Artifact Creature — Golem');
        $golem = $this->does("Imprint — When CARDNAME enters, you may exile target card from a graveyard.\nCARDNAME has protection from each of the exiled card's card types.", [], 0, ['name' => 'Mirror'], 'Artifact Creature — Golem');
        $this->says('accept');
        $this->assertSame(GameObject::EXILE, $this->zone($relic));
        $power = $this->bear(0, 'Pinger', '{0}: CARDNAME deals 1 damage to target creature.');
        $this->rejects(fn () => $this->game->activate(0, $power, 0, ["o:{$golem}"]));
        $this->does('Destroy target creature.', [$golem]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($golem), 'A sorcery is no artifact or creature.');
    }

    public function testDamageOfASourceThatSharesAColor(): void
    {
        $shield = $this->made(0, 'Artifact', "Imprint — When CARDNAME enters, you may exile target card from a graveyard.\n{0}: Prevent all damage that would be dealt this turn by a source of your choice that shares a color with the exiled card.", ['name' => 'Shield'], GameObject::HAND);
        $card = $this->buried(1, 'Card');
        $this->goes($shield);
        $this->says('accept');
        $black = $this->made(1, 'Creature — Rat', '', ['name' => 'Black', 'manaCost' => '{B}', 'colors' => ['B'], 'power' => '2', 'toughness' => '2']);
        $other = $this->made(1, 'Creature — Rat', '', ['name' => 'Other', 'manaCost' => '{B}', 'colors' => ['B'], 'power' => '2', 'toughness' => '2']);
        $green = $this->bear(1, 'Green');
        $this->uses($shield);
        $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $green));
        $this->answer($black);
        // Of the two that share the color, only the chosen one deals no damage.
        foreach ([[$black, 0], [$other, 2], [$green, 2]] as [$who, $damage]) {
            $hit = $this->bear(0, "Hit {$who}", '', ['toughness' => '9']);
            $this->does('Target creature deals damage equal to its power to target creature you control.', [$who, $hit]);
            $this->assertSame($damage, $this->game->objects[$hit]->damage);
        }
    }

    public function testABlueCreatureThatIsNoArtifact(): void
    {
        $golem = $this->bear(1, 'Golem', '', [], 'Artifact Creature — Golem');
        $this->uses($this->bear(0, 'Transmuter', '{0}: Until end of turn, target artifact creature becomes blue and isn\'t an artifact.'), 0, [$golem]);
        $this->assertSame('Golem 2/2 U Creature — Golem', $this->is($golem));
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame('Golem 2/2 G Artifact Creature — Golem', $this->is($golem));
    }

    public function testAsManyLandsMoreAsWereSacrificed(): void
    {
        $lands = $this->lands(0, 'Mountain', 4);
        $spell = $this->held('Sorcery', '{X}', 'Lithoforming', 'Sacrifice X lands. For each land sacrificed this way, draw a card. You may play X additional lands this turn. Lands you control enter tapped this turn.');
        $new = [$this->hand(0, 'Forest'), $this->hand(0, 'Forest'), $this->hand(0, 'Forest'), $this->hand(0, 'Forest')];
        $hand = count($this->game->players[0]->hand);
        $this->goes($spell, [], 2);
        $this->assertSame('sacrifice', $this->game->decision(0));
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$lands[0]]));
        $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$lands[0], $lands[1]]);
        $this->settle();
        $this->assertCount($hand - 1 + 2, $this->game->players[0]->hand);
        foreach ([0, 1, 2] as $at) {
            $this->game->playLand(0, $new[$at]);
            $this->assertTrue($this->game->objects[$new[$at]]->tapped);
        }
        $this->rejects(fn () => $this->game->playLand(0, $new[3]));
    }

    public function testNoFourModesAreNeeded(): void
    {
        $one = $this->bear(1, 'One');
        $back = $this->buried(0);
        $text = "Choose up to four. You may choose the same mode more than once.\n• Destroy target nonland permanent.\n• Return target nonland permanent card from your graveyard to the battlefield.";
        $spell = $this->held('Sorcery', '{0}', 'Reckoning', $text);
        $this->goes($spell, [$one, $back], 0, ['modes' => [0, 1]]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($one), $this->zone($back)]);
    }

    public function testMutavaultIsATokenLand(): void
    {
        $this->does("When CARDNAME enters, create a tapped Mutavault token.", [], 0, ['name' => 'Explorer'], 'Creature — Shapeshifter');
        [$token] = $this->tokens(0);
        $this->assertSame(['Mutavault Token Land', true], [$this->is($token), $token->tapped]);
        $this->lands(0, 'Island', 1);
        $this->uses($token->id);
        $this->assertSame(2, $this->game->power($this->game->objects[$token->id]));
    }

    public function testWhatIsChosenComesBackWhenItDiesThisTurn(): void
    {
        $cure = $this->bear(0, 'Cure', "Exile CARDNAME: Choose another target creature or artifact. When it's put into a graveyard this turn, return that card to the battlefield under its owner's control.");
        $theirs = $this->bear(1);
        $this->uses($cure, 0, [$theirs]);
        $this->assertSame(GameObject::EXILE, $this->zone($cure));
        $before = $this->game->objects[$theirs]->incarnation;
        $this->does('Destroy target creature.', [$theirs]);
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($theirs), $this->game->objects[$theirs]->controller]);
        $this->assertNotSame($before, $this->game->objects[$theirs]->incarnation);
        $this->does('Destroy target creature.', [$theirs]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($theirs), 'Only once.');
    }

    public function testEveryoneMayPayForTheirDead(): void
    {
        $this->made(0, 'Legendary Enchantment', "Whenever a creature you control dies, you may pay 3 life. If you do, return that card under your control with a finality counter on it.\nWhenever a creature an opponent controls dies, they may pay 3 life. If they don't, return that card under your control with a finality counter on it.", ['name' => 'Massacre']);
        [$mine, $theirs, $kept] = [$this->bear(0), $this->bear(1), $this->bear(1, 'Kept')];
        $this->does('Destroy target creature.', [$mine]);
        $this->says('accept');
        $this->assertSame([17, GameObject::BATTLEFIELD, 1], [$this->life(0), $this->zone($mine), $this->counters($mine, 'finality')]);
        $this->does('Destroy target creature.', [$theirs]);
        $this->says('decline', 1);
        $this->assertSame([20, 0, 1], [$this->life(1), $this->game->objects[$theirs]->controller, $this->counters($theirs, 'finality')]);
        $this->does('Destroy target creature.', [$kept]);
        $this->says('accept', 1);
        $this->assertSame([17, GameObject::GRAVEYARD], [$this->life(1), $this->zone($kept)]);
    }

    public function testTheTurnAfterSevenVerses(): void
    {
        foreach ([7 => 1, 6 => 2] as $verses => $turns) {
            $this->game = $this->newGame();
            $calling = $this->counted($this->made(0, 'Enchantment', "{0}, Exile CARDNAME: Draw a card for each verse counter on CARDNAME. If it had seven or more verse counters on it, take an extra turn after this one. Activate only as a sorcery.", ['name' => 'Calling']), 'verse', $verses);
            $hand = count($this->game->players[0]->hand);
            $this->uses($calling);
            $this->assertCount($hand + $verses, $this->game->players[0]->hand);
            $this->passUntil(Step::PrecombatMain, 2);
            $this->assertSame($turns === 1 ? 0 : 1, $this->game->active);
        }
    }

    public function testLessThanEightLifeLostThisTurn(): void
    {
        $this->made(0, 'Legendary Planeswalker — Lolth', '[−8]: You get an emblem with "Whenever an opponent is dealt combat damage by one or more creatures you control, if that player lost less than 8 life this turn, they lose life equal to the difference."', ['name' => 'Lolth', 'loyalty' => '8']);
        $this->uses(array_key_last($this->game->objects));
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$one, $two]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(12, $this->life(1));
    }

    public function testLandsThatAreCreaturesWhileTheyHaveTheirCounter(): void
    {
        [$one, $two, $three] = $this->lands(0, 'Forest', 3);
        $liege = $this->bear(0, 'Liege', "Whenever CARDNAME deals combat damage to a player, you may choose any number of target lands you control and put an awakening counter on each of them. Each of those lands is an 8/8 green Elemental creature for as long as it has an awakening counter on it. They're still lands.");
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$liege]);
        for ($i = 0; $i < 20 && $this->game->triggerAwaitingTargets() === null; $i++) {
            $this->game->pass((int) $this->game->priority);
        }
        $this->aims($one, $two, ...array_fill(0, count($this->game->triggerAwaitingTargets()['kinds'] ?? range(1, 6)) - 2, '-'));
        if ($this->game->choiceAwaiting() !== null) {
            $this->says('accept');
        }
        $power = fn (int $id): ?int => $this->game->isCreature($this->game->objects[$id]) ? $this->game->power($this->game->objects[$id]) : null;
        $this->assertSame([8, 8, null], array_map($power, [$one, $two, $three]));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame(8, $power($one));
        $this->does('Remove an awakening counter from target land.', [$one]);
        $this->assertSame([null, 8], array_map($power, [$one, $two]));
    }
}
