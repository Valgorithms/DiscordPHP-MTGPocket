<?php

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

declare(strict_types=1);

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/** Cards that were found, exiled or aimed at, and who then says where each of them goes. */
final class FoundCardsTest extends CopyTestCase
{
    use PlaysItOut;

    /** Blessed Reincarnation: a creature is replaced by the next one, and again a turn later. */
    public function testAnExiledCreatureIsReplaced(): void
    {
        $bear = $this->bear(1, 'Old');
        [$under, $new, $over] = $this->onTop(1, ['Under'], ['New'], ['Plot', 'Land']);
        $spell = $this->does("Exile target creature an opponent controls. That player reveals cards from the top of their library until a creature card is revealed. The player puts that card onto the battlefield, then shuffles the rest into their library.\nRebound", [$bear], type: 'Instant');
        $this->assertSame([GameObject::EXILE, GameObject::BATTLEFIELD, GameObject::LIBRARY, GameObject::LIBRARY, GameObject::EXILE], array_map($this->zone(...), [$bear, $new, $over, $under, $spell]));
        $this->assertSame(1, $this->game->objects[$new]->controller);
    }

    /** Indomitable Creativity: for each that was destroyed, and for no other. */
    public function testAsManyAreRevealedAsWereDestroyed(): void
    {
        [$mine, $theirs, $safe] = [$this->bear(0, 'Mine'), $this->made(1, 'Artifact'), $this->bear(1, 'Safe', 'Indestructible')];
        [$mineToo, $new] = $this->onTop(0, ['Mine too'], ['New']);
        [$second, $relic, $plot] = $this->onTop(1, ['Second'], ['Relic', 'Artifact'], ['Plot', 'Land']);
        $this->lands(0, 'Mountain', 3);
        $this->does('Destroy X target artifacts and/or creatures. For each permanent destroyed this way, its controller reveals cards from the top of their library until an artifact or creature card is revealed and exiles that card. Those players put the exiled cards onto the battlefield, then shuffle.', [$mine, $theirs, $safe], 3, ['manaCost' => '{X}']);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$mine, $theirs, $safe]));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::LIBRARY, GameObject::LIBRARY, GameObject::LIBRARY], array_map($this->zone(...), [$new, $relic, $mineToo, $second, $plot]));
        $this->assertSame([0, 1], [$this->game->objects[$new]->controller, $this->game->objects[$relic]->controller]);
    }

    /** Chaotic Transformation: what comes shares a card type with what went. */
    public function testEachIsReplacedByOneOfItsKind(): void
    {
        [$rock, $bear, $land] = [$this->made(1, 'Artifact'), $this->bear(1, 'Old'), $this->bear(0, 'Plot', '', [], 'Land')];
        [$relic, $new] = $this->onTop(1, ['Relic', 'Artifact'], ['New']);
        [$field, $charm] = $this->onTop(0, ['Field', 'Land'], ['Charm', 'Enchantment']);
        $id = $this->made(0, 'Sorcery', 'Exile up to one target artifact, up to one target creature, up to one target enchantment, up to one target planeswalker, and/or up to one target land. For each permanent exiled this way, its controller reveals cards from the top of their library until they reveal a card that shares a card type with it, puts that card onto the battlefield, then shuffles.', [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ["o:{$rock}", "o:{$bear}", '-', '-', "o:{$land}"]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), [$rock, $bear, $land]));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::LIBRARY], array_map($this->zone(...), [$relic, $new, $field, $charm]));
    }

    /** Distant Memories: an opponent gives the card, or its player draws three. */
    public function testAnOpponentGivesTheCardOrThreeAreDrawn(): void
    {
        foreach (['accept' => [GameObject::HAND, 1], 'decline' => [GameObject::EXILE, 3]] as $says => [$zone, $more]) {
            $this->setUp();
            [$wanted] = $this->onTop(0, ['Wanted']);
            $hand = count($this->game->players[0]->hand);
            $this->does('Search your library for a card, exile it, then shuffle. Any opponent may have you put that card into your hand. If no player does, you draw three cards.');
            $this->takes([$wanted]);
            $this->assertSame(GameObject::EXILE, $this->zone($wanted));
            $this->rejects(fn () => $this->says($says));
            $this->says($says, 1);
            $this->assertSame($zone, $this->zone($wanted));
            $this->assertCount($hand + $more, $this->game->players[0]->hand);
        }
    }

    /** Dragon's Approach; Sphinx's Approach: this spell and four of its name. */
    public function testFourOfTheSameNameBringADragon(): void
    {
        $text = "CARDNAME deals 3 damage to each opponent. You may exile this spell and four cards named CARDNAME from your graveyard. If you do, search your library for a Dragon creature card, put it onto the battlefield, then shuffle.\nA deck can have any number of cards named CARDNAME.";
        [$dragon, $bear] = $this->onTop(0, ['Dragon', 'Creature — Dragon'], ['Bear']);
        $dead = [];
        for ($i = 0; $i < 3; $i++) {
            $dead[] = $this->bear(0, 'Approach', $text, [], 'Sorcery', GameObject::GRAVEYARD);
        }
        $first = $this->does($text, more: ['name' => 'Approach']);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([17, GameObject::GRAVEYARD], [$this->life(1), $this->zone($first)]);
        $other = $this->bear(0, 'Other', $text, [], 'Sorcery', GameObject::GRAVEYARD);
        $second = $this->does($text, more: ['name' => 'Approach']);
        $this->says('accept');
        $this->rejects(fn () => $this->takes([$bear]));
        $this->takes([$dragon]);
        $this->assertSame([14, GameObject::BATTLEFIELD, GameObject::EXILE, GameObject::EXILE, GameObject::GRAVEYARD], [$this->life(1), ...array_map($this->zone(...), [$dragon, $second, $dead[0], $other])]);

        $text = "Draw two cards. Then you may exile this spell and four cards named CARDNAME from your graveyard. If you do, search your library for a Sphinx creature card, put it onto the battlefield, then shuffle.\nA deck can have any number of cards named CARDNAME.";
        [$sphinx] = $this->onTop(0, ['Sphinx', 'Creature — Sphinx'], ['One'], ['Two']);
        for ($i = 0; $i < 4; $i++) {
            $this->bear(0, 'Riddle', $text, [], 'Instant', GameObject::GRAVEYARD);
        }
        $third = $this->does($text, more: ['name' => 'Riddle'], type: 'Instant');
        $this->says('decline');
        $this->assertSame([GameObject::LIBRARY, GameObject::GRAVEYARD], [$this->zone($sphinx), $this->zone($third)]);
    }

    /** Neverending Torment: as many cards as are in hand, and once more in each upkeep. */
    public function testAsManyCardsAsInHandAreExiled(): void
    {
        $text = "Search target player's library for X cards, where X is the number of cards in your hand, and exile them. Then that player shuffles.\nEpic";
        foreach ($this->game->players[0]->hand as $id) {
            $this->game->objects[$id]->zone = GameObject::GONE;
        }
        $this->game->players[0]->hand = [];
        $this->bear(0, 'One', zone: GameObject::HAND);
        $this->bear(0, 'Two', zone: GameObject::HAND);
        [$a, $b, $c] = $this->onTop(1, ['A'], ['B'], ['C']);
        $id = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ['p:1']);
        $this->settle();
        $this->rejects(fn () => $this->takes([$a, $b, $c]));
        $this->takes([$a, $c]);
        $this->assertSame([GameObject::EXILE, GameObject::LIBRARY, GameObject::EXILE], array_map($this->zone(...), [$a, $b, $c]));
        $this->passUntil(Step::Upkeep, 3);
        $this->resolveOne();
        $this->restore();
        $this->aims('p:1');
        $asked = $this->game->choiceAwaiting();
        $this->takes($found = array_slice($asked['eligible'], 0, count($this->game->players[0]->hand)));
        $this->assertSame([[GameObject::EXILE], 1], [array_values(array_unique(array_map($this->zone(...), $found))), $this->game->objects[$found[0]]->owner]);
        $this->rejects(fn () => $this->game->cast(0, $this->game->players[0]->hand[0]));
    }

    /** Winds of Abandon: each whose creature went finds a land, whether one went or all of them. */
    public function testEachExiledCreatureIsWorthALand(): void
    {
        $text = "Exile target creature you don't control. For each creature exiled this way, its controller searches their library for a basic land card. Those players put those cards onto the battlefield tapped, then shuffle.\nOverload {4}";
        [$one, $two, $mine] = [$this->bear(1, 'One'), $this->bear(1, 'Two'), $this->bear(0, 'Mine')];
        [$first, $second, $third] = $this->onTop(1, ['Forest', 'Basic Land — Forest'], ['Island', 'Basic Land — Island'], ['Field', 'Land']);
        $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$mine}"]));
        $this->does($text, [$one]);
        $this->rejects(fn () => $this->takes([$third], 1));
        $this->takes([$first], 1);
        $this->assertSame([GameObject::EXILE, GameObject::BATTLEFIELD, true, 1], [$this->zone($one), $this->zone($first), $this->game->objects[$first]->tapped, $this->game->objects[$first]->controller]);
        $three = $this->bear(1, 'Three');
        [$fourth] = $this->onTop(1, ['Swamp', 'Basic Land — Swamp']);
        $this->lands(0, 'Plains', 4);
        $this->game->cast(0, $spell, 0, [], 'overload');
        $this->settle();
        $this->takes([$second], 1);
        $this->takes([$fourth], 1);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$two, $three, $mine, $second, $fourth]));
    }

    /** Treasure Chest: the best row finds a card, which may enter if it is an artifact. */
    public function testATreasureChestIsOpened(): void
    {
        $text = "{4}, Sacrifice this artifact: Roll a d20.\n1 | Trapped! — You lose 3 life.\n2—9 | Create five Treasure tokens.\n10—19 | You gain 3 life and draw three cards.\n20 | Search your library for a card. If it's an artifact card, you may put it onto the battlefield. Otherwise, put that card into your hand. Then shuffle.";
        foreach ([[1, 17, 0, 0], [9, 20, 5, 0], [10, 23, 0, 3]] as [$roll, $life, $tokens, $cards]) {
            $this->setUp();
            $this->lands(0, 'Island', 4);
            $hand = count($this->game->players[0]->hand);
            $chest = $this->made(0, 'Artifact', $text);
            $this->comesUp([$roll], 20);
            $this->uses($chest);
            $this->assertSame([$life, $tokens, $hand + $cards], [$this->life(0), count($this->tokens(0)), count($this->game->players[0]->hand)], "{$roll}");
        }
        foreach ([['Relic', 'accept', GameObject::BATTLEFIELD], ['Relic', 'decline', GameObject::HAND], ['Bear', null, GameObject::HAND]] as [$name, $says, $zone]) {
            $this->setUp();
            $this->lands(0, 'Island', 4);
            $chest = $this->made(0, 'Artifact', $text);
            $found = array_combine(['Relic', 'Bear'], $this->onTop(0, ['Relic', 'Artifact'], ['Bear']))[$name];
            $this->comesUp([20], 20);
            $this->uses($chest);
            $this->takes([$found]);
            if ($says !== null) {
                $this->takes($says === 'accept' ? [$found] : []);
            }
            $this->assertNull($this->game->choiceAwaiting());
            $this->assertSame($zone, $this->zone($found), "{$name} {$says}");
        }
    }

    /** Ruin in Their Wake: onto the battlefield only with a Wastes, and only if its player likes. */
    public function testALandGoesToTheBattlefieldOnlyWithWastes(): void
    {
        $text = "Devoid\nSearch your library for a basic land card and reveal it. You may put that card onto the battlefield tapped if you control a land named Wastes. Otherwise, put that card into your hand. Then shuffle.";
        [$first, $second, $third] = $this->onTop(0, ['Forest', 'Basic Land — Forest'], ['Island', 'Basic Land — Island'], ['Swamp', 'Basic Land — Swamp']);
        $this->does($text);
        $this->takes([$first]);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(GameObject::HAND, $this->zone($first));
        $this->bear(0, 'Wastes', '', [], 'Basic Land');
        $this->does($text);
        $this->takes([$second]);
        $this->takes([$second]);
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($second), $this->game->objects[$second]->tapped]);
        $this->does($text);
        $this->takes([$third]);
        $this->takes([]);
        $this->assertSame(GameObject::HAND, $this->zone($third));
    }

    /** Verdant Mastery: the opponent gets a land only from the cheaper spell. */
    public function testAnOpponentGetsALandFromTheCheaperSpell(): void
    {
        $text = "You may pay {3} rather than pay this spell's mana cost.\nSearch your library for up to four basic land cards and reveal them. Put one of them onto the battlefield tapped under an opponent's control if the {3} cost was paid. Put two of them onto the battlefield tapped under your control and the rest into your hand. Then shuffle.";
        foreach (['', 'mastery'] as $how) {
            $this->setUp();
            $this->lands(0, 'Forest', 6);
            $found = $this->onTop(0, ...array_map(fn (string $name) => [$name, "Basic Land — {$name}"], ['Forest', 'Island', 'Swamp', 'Plains']));
            $this->game->cast(0, $this->made(0, 'Sorcery', $text, ['manaCost' => '{6}'], GameObject::HAND), 0, [], $how);
            $this->settle();
            $this->takes($found);
            [$a, $b, $c, $d] = $found;
            if ($how !== '') {
                $this->takes([$a]);
            }
            $this->takes([$b, $c]);
            $this->assertNull($this->game->choiceAwaiting());
            $this->assertSame([$how === '' ? GameObject::HAND : GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::HAND], array_map($this->zone(...), $found));
            $this->assertSame([$how === '' ? 0 : 1, 0], [$this->game->objects[$a]->controller, $this->game->objects[$b]->controller]);
            $this->assertTrue($this->game->objects[$b]->tapped);
        }
    }

    /** Burning-Rune Demon: two or none, with different names, and an opponent says which is kept. */
    public function testAnOpponentChoosesWhichOfTwoFoundCardsIsKept(): void
    {
        $text = "When CARDNAME enters, you may search your library for exactly two cards not named CARDNAME that have different names. If you do, reveal those cards. An opponent chooses one of them. Put the chosen card into your hand and the other into your graveyard, then shuffle.";
        [$twin, $one, $two, $self] = $this->onTop(0, ['One'], ['One'], ['Two'], ['Demon']);
        $this->does($text, more: ['name' => 'Demon'], type: 'Creature — Demon');
        $this->rejects(fn () => $this->takes([$one]));
        $this->rejects(fn () => $this->takes([$one, $twin]));
        $this->rejects(fn () => $this->takes([$one, $self]));
        $this->takes([$one, $two]);
        $this->rejects(fn () => $this->takes([$one]));
        $this->takes([$two], 1);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::LIBRARY], array_map($this->zone(...), [$one, $two, $twin]));
        $this->does($text, more: ['name' => 'Demon'], type: 'Creature — Demon');
        $this->takes([]);
        $this->assertNull($this->game->choiceAwaiting());
    }

    /** Dubious Challenge: the opponent takes one of the creatures, or neither. */
    public function testAnOpponentTakesOneOfTheExiledCreatures(): void
    {
        $text = 'Look at the top ten cards of your library, exile up to two creature cards from among them, then shuffle. Target opponent may choose one of the exiled cards and put it onto the battlefield under their control. Put the rest onto the battlefield under your control.';
        foreach ([true, false] as $takes) {
            $this->setUp();
            [$small, $big, $plot] = $this->onTop(0, ['Small'], ['Big'], ['Plot', 'Land']);
            $this->game->cast(0, $this->made(0, 'Sorcery', $text, [], GameObject::HAND), 0, ['p:1']);
            $this->settle();
            $this->rejects(fn () => $this->takes([$plot]));
            $this->takes([$small, $big]);
            $this->assertSame([GameObject::EXILE, GameObject::EXILE], [$this->zone($small), $this->zone($big)]);
            $this->rejects(fn () => $this->takes([$big]));
            $this->takes($takes ? [$big] : [], 1);
            $this->assertNull($this->game->choiceAwaiting());
            $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, 0, $takes ? 1 : 0], [$this->zone($small), $this->zone($big), $this->game->objects[$small]->controller, $this->game->objects[$big]->controller]);
        }
    }

    /** Extrapolate the Impossible: two cards from the side deck, and one of them is kept. */
    public function testAnOpponentChoosesOneOfTheSideDeck(): void
    {
        $text = 'You may reveal exactly two cards you own with different names from outside the game. An opponent chooses one of them. You put that card into your hand.';
        [$one, $twin, $two] = array_map(fn (string $name) => $this->bear(0, $name, zone: GameObject::OUTSIDE), ['One', 'One', 'Two']);
        $theirs = $this->bear(1, 'Theirs', zone: GameObject::OUTSIDE);
        $this->does($text);
        // Of two with the same name only one is offered.
        [$one, $twin] = in_array($one, $this->game->choiceAwaiting()['eligible'], true) ? [$one, $twin] : [$twin, $one];
        $this->rejects(fn () => $this->takes([$one, $twin]));
        $this->rejects(fn () => $this->takes([$one, $theirs]));
        $this->takes([$one, $two]);
        $this->takes([$one], 1);
        $this->assertSame([GameObject::HAND, GameObject::OUTSIDE, GameObject::OUTSIDE], array_map($this->zone(...), [$one, $two, $twin]));
    }

    /** Turtles Forever: from both places at once; what comes from outside may end up in the library. */
    public function testFourLegendsComeFromTwoPlaces(): void
    {
        $text = 'Search your library and/or outside the game for exactly four legendary creature cards you own with different names, then reveal those cards. An opponent chooses two of them. Put the chosen cards into your hand and shuffle the rest into your library.';
        $type = 'Legendary Creature — Turtle';
        [$leo, $don, $bear] = $this->onTop(0, ['Leo', $type], ['Don', $type], ['Bear']);
        [$raph, $mike, $spare] = array_map(fn (string $name) => $this->bear(0, $name, type: $type, zone: GameObject::OUTSIDE), ['Raph', 'Mike', 'Leo']);
        $this->does($text, type: 'Instant');
        $this->rejects(fn () => $this->takes([$leo, $don, $raph]));
        $this->rejects(fn () => $this->takes([$leo, $don, $raph, $spare]));
        $this->rejects(fn () => $this->takes([$leo, $don, $raph, $bear]));
        $this->takes([$leo, $don, $raph, $mike]);
        $this->rejects(fn () => $this->takes([$leo], 1));
        $this->takes([$leo, $raph], 1);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([GameObject::HAND, GameObject::HAND, GameObject::LIBRARY, GameObject::LIBRARY, GameObject::OUTSIDE], array_map($this->zone(...), [$leo, $raph, $don, $mike, $spare]));
        $this->assertContains($mike, $this->game->players[0]->library);
        $this->assertNotContains($mike, $this->game->players[0]->outside);
    }

    /** Supper for Spiders: creatures that died this turn come back as Food. */
    public function testTheDeadComeBackAsFood(): void
    {
        $old = $this->bear(1, 'Old', zone: GameObject::GRAVEYARD);
        [$dead, $mine] = [$this->bear(1, 'Dead', 'Flying'), $this->bear(0, 'Mine')];
        $this->dies($dead);
        $this->dies($mine);
        $this->does("Put onto the battlefield under your control all creature cards in your opponents' graveyards that were put there from the battlefield this turn. They are Food artifacts with \"{2}, {T}, Sacrifice this artifact: You gain 3 life.\" (They lose all other types and subtypes.)", type: 'Instant');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), [$old, $dead, $mine]));
        $this->assertSame('Dead G Artifact — Food', $this->is($dead));
        $this->assertSame(0, $this->game->objects[$dead]->controller);
        $this->lands(0, 'Swamp', 2);
        $this->uses($dead);
        $this->assertSame([23, GameObject::GRAVEYARD], [$this->life(0), $this->zone($dead)]);
    }

    /** Delina: copies that attack too, and as many rolls as the die allows. */
    public function testMoreCopiesForAHighRoll(): void
    {
        $delina = $this->bear(0, 'Delina', "Whenever CARDNAME attacks, choose target creature you control, then roll a d20.\n1—14 | Create a tapped and attacking token that's a copy of that creature, except it's not legendary and it has \"At end of combat, exile this token.\"\n15—20 | Create one of those tokens. You may roll again.", type: 'Legendary Creature — Elf Shaman');
        $bear = $this->bear(0, 'Bear', type: 'Legendary Creature — Bear');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$delina]);
        $this->comesUp([15], 20);
        $this->aims($bear);
        $this->assertCount(1, $this->tokens(0));
        $this->comesUp([3], 20);
        $this->says('accept');
        $this->assertNull($this->game->choiceAwaiting());
        [$first, $second] = $this->tokens(0);
        $this->assertSame(['Bear 2/2 G Creature — Bear', true], [$this->is($first), $first->tapped]);
        $this->assertTrue(isset($this->game->attackers[$first->id], $this->game->attackers[$second->id]));
        $this->passUntil(Step::PostcombatMain);
        $this->settle();
        $this->assertSame([16 - 2, 0], [$this->life(1), count($this->tokens(0))]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
    }

    /** The Deck of Many Things: the size of the hand is taken off, down to the worst that can happen. */
    public function testTheResultIsLessForEachCardInHand(): void
    {
        $text = "{2}, {T}: Roll a d20 and subtract the number of cards in your hand. If the result is 0 or less, discard your hand.\n1—9 | Return a card at random from your graveyard to your hand.\n10—19 | Draw two cards.\n20 | Put a creature card from any graveyard onto the battlefield under your control. When that creature dies, its owner loses the game.";
        foreach ([[2, 2, 0], [2, 1, 0], [2, 3, 3], [2, 11, 3], [2, 12, 4], [0, 1, 1], [0, 19, 2], [0, 20, 0]] as [$held, $roll, $hand]) {
            $this->setUp();
            foreach ($this->game->players[0]->hand as $id) {
                $this->game->objects[$id]->zone = GameObject::GONE;
            }
            $this->game->players[0]->hand = [];
            $this->lands(0, 'Island', 2);
            $deck = $this->made(0, 'Legendary Artifact', $text);
            [$mine, $theirs] = [$this->made(0, 'Instant', 'Draw a card.', [], GameObject::GRAVEYARD), $this->bear(1, 'Theirs', zone: GameObject::GRAVEYARD)];
            for ($i = 0; $i < $held; $i++) {
                $this->bear(0, "Held {$i}", zone: GameObject::HAND);
            }
            $this->comesUp([$roll], 20);
            $this->uses($deck);
            if ($roll === 20) {
                $this->finds($theirs);
                $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($theirs), $this->game->objects[$theirs]->controller]);
                $this->dies($theirs);
                $this->assertSame(0, $this->game->winner);
            }
            $this->assertCount($hand, $this->game->players[0]->hand, "{$held} {$roll}");
            $this->assertSame($hand === $held + 1 ? GameObject::HAND : GameObject::GRAVEYARD, $this->zone($mine));
        }
    }

    /** Clarion Ultimatum: one more of each of five permanents, tapped. */
    public function testMoreOfFivePermanents(): void
    {
        $own = [$this->bear(0, 'A'), $this->bear(0, 'B'), $this->bear(0, 'C'), $this->bear(0, 'D'), $this->bear(0, 'E'), $this->bear(0, 'F')];
        [$a, $b, $c, $d, $f] = $this->onTop(0, ['A'], ['B'], ['C'], ['D'], ['F']);
        $this->does('Choose five permanents you control. For each of those permanents, you may search your library for a card with the same name as that permanent. Put those cards onto the battlefield tapped, then shuffle.');
        $this->rejects(fn () => $this->picks(array_slice($own, 0, 4)));
        $this->picks(array_slice($own, 0, 5));
        foreach ([$a, $b, $c, $d] as $id) {
            $this->assertNotNull($this->game->choiceAwaiting());
            if ($this->game->decision(0) === 'optional_cost') {
                $this->says('accept');
            }
            $this->rejects(fn () => $this->takes([$f]));
            $this->takes($id === $c ? [] : [$id]);
        }
        while ($this->game->decision(0) === 'optional_cost') {
            $this->says('decline');
        }
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::LIBRARY, GameObject::BATTLEFIELD, GameObject::LIBRARY], array_map($this->zone(...), [$a, $b, $c, $d, $f]));
        $this->assertTrue($this->game->objects[$a]->tapped);
    }

    /** Dichotomancy: only what is tapped and no land. */
    public function testMoreOfWhatAnOpponentHasTapped(): void
    {
        [$tapped, $fresh, $land] = [$this->bear(1, 'Tapped'), $this->bear(1, 'Fresh'), $this->bear(1, 'Plot', '', [], 'Land')];
        $this->game->objects[$tapped]->tapped = $this->game->objects[$land]->tapped = true;
        [$one, $two, $plot] = $this->onTop(1, ['Tapped'], ['Fresh'], ['Plot', 'Land']);
        $this->game->cast(0, $this->made(0, 'Sorcery', "For each tapped nonland permanent target opponent controls, search that player's library for a card with the same name as that permanent. Put those cards onto the battlefield under your control, then that player shuffles.", [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
        $this->rejects(fn () => $this->takes([$two]));
        $this->takes([$one]);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([GameObject::BATTLEFIELD, 0, GameObject::LIBRARY, GameObject::LIBRARY], [$this->zone($one), $this->game->objects[$one]->controller, $this->zone($two), $this->zone($plot)]);
    }

    /** Haunting Echoes: everything of the names that were in the graveyard, but for basic lands. */
    public function testWhatWasInAGraveyardIsNoLongerInTheLibrary(): void
    {
        [$dead, $basic, $field] = [$this->bear(1, 'Dead', zone: GameObject::GRAVEYARD), $this->bear(1, 'Forest', '', [], 'Basic Land — Forest', GameObject::GRAVEYARD), $this->bear(1, 'Field', '', [], 'Land', GameObject::GRAVEYARD)];
        [$one, $two, $forest, $other, $more] = $this->onTop(1, ['Dead'], ['Dead'], ['Forest', 'Basic Land — Forest'], ['Other'], ['Field', 'Land']);
        $held = $this->bear(1, 'Dead', zone: GameObject::HAND);
        $this->game->cast(0, $this->made(0, 'Sorcery', "Exile all cards from target player's graveyard other than basic land cards. For each card exiled this way, search that player's library for all cards with the same name as that card and exile them. Then that player shuffles.", [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
        while ($this->game->choiceAwaiting() !== null) {
            $this->takes($this->game->choiceAwaiting()['eligible']);
        }
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD, GameObject::EXILE], array_map($this->zone(...), [$dead, $basic, $field]));
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::LIBRARY, GameObject::LIBRARY, GameObject::EXILE, GameObject::HAND], array_map($this->zone(...), [$one, $two, $forest, $other, $more, $held]));
    }

    /** Reap Intellect: as many as X from the hand, and the same names wherever else they are. */
    public function testWhatIsTakenFromAHandIsTakenEverywhere(): void
    {
        foreach ($this->game->players[1]->hand as $id) {
            $this->game->objects[$id]->zone = GameObject::GONE;
        }
        $this->game->players[1]->hand = [];
        [$a, $again, $b, $plot] = [$this->bear(1, 'A', zone: GameObject::HAND), $this->bear(1, 'A', zone: GameObject::HAND), $this->bear(1, 'B', zone: GameObject::HAND), $this->bear(1, 'Plot', '', [], 'Land', GameObject::HAND)];
        [$inLibrary, $other] = $this->onTop(1, ['A'], ['B']);
        $dead = $this->bear(1, 'A', zone: GameObject::GRAVEYARD);
        $this->lands(0, 'Island', 1);
        $this->game->cast(0, $this->made(0, 'Sorcery', "Target opponent reveals their hand. You choose up to X nonland cards from it and exile them. For each card exiled this way, search that player's graveyard, hand, and library for any number of cards with the same name as that card and exile them. Then that player shuffles.", ['manaCost' => '{X}'], GameObject::HAND), 1, ['p:1']);
        $this->settle();
        $this->rejects(fn () => $this->takes([$plot]));
        $this->rejects(fn () => $this->takes([$a, $b]));
        $this->takes([$a]);
        while ($this->game->choiceAwaiting() !== null) {
            $this->takes($this->game->choiceAwaiting()['eligible']);
        }
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), [$a, $again, $inLibrary, $dead]));
        $this->assertSame([GameObject::HAND, GameObject::HAND, GameObject::LIBRARY], array_map($this->zone(...), [$b, $plot, $other]));
    }

    /** Howl of the Horde: one copy of the next spell, and a second one after an attack. */
    public function testTheNextSpellIsCopiedOnceOrTwice(): void
    {
        $text = "When you next cast an instant or sorcery spell this turn, copy that spell. You may choose new targets for the copy.\nRaid — If you attacked this turn, when you next cast an instant or sorcery spell this turn, copy that spell an additional time. You may choose new targets for the copy.";
        foreach ([false, true] as $attacked) {
            $this->setUp();
            $bear = $this->bear(0);
            if ($attacked) {
                $this->attacks($bear);
                $this->passUntil(Step::PostcombatMain);
            }
            $this->does($text);
            $this->does('You gain 1 life.');
            $this->assertSame($attacked ? 23 : 22, $this->life(0));
            $this->does('You gain 1 life.');
            $this->assertSame($attacked ? 24 : 23, $this->life(0));
        }
    }

    /** Repeated Reverberation: whichever comes first, a spell or a loyalty ability, and only once. */
    public function testTheNextSpellOrLoyaltyAbilityIsCopiedTwice(): void
    {
        $text = 'When you next cast an instant spell, cast a sorcery spell, or activate a loyalty ability this turn, copy that spell or ability twice. You may choose new targets for the copies.';
        $this->does($text, type: 'Instant');
        $this->does('You gain 1 life.');
        $this->assertSame(23, $this->life(0));
        $walker = $this->made(0, 'Legendary Planeswalker — Zorp', '+1: You gain 10 life.', ['loyalty' => '3']);
        $this->uses($walker);
        $this->assertSame(33, $this->life(0));

        $this->setUp();
        $walker = $this->made(0, 'Legendary Planeswalker — Zorp', '+1: You gain 10 life.', ['loyalty' => '3']);
        $this->does($text, type: 'Instant');
        $this->uses($walker);
        $this->assertSame([50, 4], [$this->life(0), $this->game->objects[$walker]->counter('loyalty')]);
        $this->does('You gain 1 life.');
        $this->assertSame(51, $this->life(0));

        $this->setUp();
        $this->does($text, type: 'Instant');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->does('You gain 1 life.');
        $this->assertSame(21, $this->life(0));
    }

    /** Dance of the Manse: X is how many, how big and what they become. */
    public function testArtifactsReturnAndBecomeCreatures(): void
    {
        $text = 'Return up to X target artifact and/or non-Aura enchantment cards each with mana value X or less from your graveyard to the battlefield. If X is 6 or more, those permanents are 4/4 creatures in addition to their other types.';
        foreach ([2 => 'Relic G Artifact', 6 => 'Relic 4/4 G Creature Artifact'] as $x => $is) {
            $this->setUp();
            $this->lands(0, 'Island', $x);
            [$relic, $charm, $big, $aura, $bear] = [
                $this->bear(0, 'Relic', type: 'Artifact', zone: GameObject::GRAVEYARD),
                $this->bear(0, 'Charm', 'When CARDNAME enters, you gain 1 life.', type: 'Enchantment', zone: GameObject::GRAVEYARD),
                $this->bear(0, 'Big', '', ['manaCost' => '{7}'], 'Artifact', GameObject::GRAVEYARD),
                $this->bear(0, 'Curse', "Enchant creature\nEnchanted creature gets +1/+1.", [], 'Enchantment — Aura', GameObject::GRAVEYARD),
                $this->bear(0, zone: GameObject::GRAVEYARD),
            ];
            $id = $this->made(0, 'Sorcery', $text, ['manaCost' => '{X}'], GameObject::HAND);
            foreach ([$big, $aura, $bear] as $wrong) {
                $this->rejects(fn () => $this->game->cast(0, $id, $x, ["o:{$relic}", "o:{$wrong}", ...array_fill(0, $x - 2, '-')]));
            }
            $this->game->cast(0, $id, $x, ["o:{$relic}", "o:{$charm}", ...array_fill(0, $x - 2, '-')]);
            $this->settle();
            $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, 21], [$this->zone($relic), $this->zone($charm), $this->life(0)]);
            $this->assertSame($is, $this->is($relic));
            $this->passUntil(Step::PrecombatMain, 3);
            $this->assertSame($is, $this->is($relic));
        }
    }

    /** Semester's End: each comes back better at what it is. */
    public function testWhatReturnsEntersWithACounterOfItsKind(): void
    {
        $text = "Exile any number of target creatures and/or planeswalkers you control. At the beginning of the next end step, return each of them to the battlefield under its owner's control. Each of them enters with an additional +1/+1 counter on it if it's a creature and an additional loyalty counter on it if it's a planeswalker.";
        [$bear, $walker, $other] = [$this->bear(0), $this->made(0, 'Legendary Planeswalker — Zorp', '+1: You gain 10 life.', ['loyalty' => '3']), $this->bear(0, 'Other')];
        $id = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ["o:{$bear}", "o:{$walker}", '-']);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD], array_map($this->zone(...), [$bear, $walker, $other]));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($bear), $this->zone($walker)]);
        $this->assertSame([1, 0, 4, 0, 0], [$this->counters($bear), $this->counters($bear, 'loyalty'), $this->counters($walker, 'loyalty'), $this->counters($walker), $this->counters($other)]);
    }

    /** Wake to Slaughter: the opponent says which card goes to the hand. */
    public function testAnOpponentChoosesWhatOnlyGoesToTheHand(): void
    {
        $text = 'Choose up to two target creature cards in your graveyard. An opponent chooses one of them. Return that card to your hand. Return the other to the battlefield under your control. It gains haste. Exile it at the beginning of the next end step.';
        [$one, $two, $left] = array_map(fn (string $name) => $this->bear(0, $name, zone: GameObject::GRAVEYARD), ['One', 'Two', 'Left']);
        $this->does($text, [$one, $two]);
        $this->rejects(fn () => $this->takes([$one]));
        $this->rejects(fn () => $this->takes([$left], 1));
        $this->takes([$one], 1);
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), [$one, $two, $left]));
        $this->attacks($two);
        $this->assertTrue(isset($this->game->attackers[$two]));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::HAND], [$this->zone($two), $this->zone($one)]);
        // Only one: it goes to the hand.
        $this->passUntil(Step::PrecombatMain, 3);
        $id = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ["o:{$left}", '-']);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->takes([$left], 1);
        }
        $this->assertSame(GameObject::HAND, $this->zone($left));
    }

    /** Trial of Agony: their player says which of the two is hurt. */
    public function testAnOpponentChoosesWhichCreatureIsHurt(): void
    {
        $text = "Choose two target creatures controlled by the same opponent. That player chooses one of those creatures. CARDNAME deals 5 damage to that creature, and the other can't block this turn.";
        [$one, $two, $mine] = [$this->bear(1, 'One'), $this->bear(1, 'Two'), $this->bear(0, 'Mine')];
        $id = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $id, 0, ["o:{$one}", "o:{$mine}"]));
        $this->game->cast(0, $id, 0, ["o:{$one}", "o:{$two}"]);
        $this->settle();
        $this->takes([$one], 1);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($one), $this->zone($two)]);
        $this->attacks($mine);
        $this->passUntil(Step::DeclareBlockers);
        $this->assertFalse($this->game->canBlock($this->game->objects[$two], $this->game->objects[$mine]));
    }

    /** Deliver Unto Evil: all four with Bolas, else only those the opponent does not leave there. */
    public function testAnOpponentLeavesTwoCardsInTheGraveyard(): void
    {
        $text = "Choose up to four target cards in your graveyard. If you control a Bolas planeswalker, return those cards to your hand. Otherwise, an opponent chooses two of them. Leave the chosen cards in your graveyard and put the rest into your hand.\nExile CARDNAME.";
        foreach ([false, true] as $bolas) {
            $this->setUp();
            if ($bolas) {
                $this->made(0, 'Legendary Planeswalker — Bolas', '+1: You gain 10 life.', ['loyalty' => '3']);
            }
            [$a, $b, $c, $d] = array_map(fn (string $name) => $this->bear(0, $name, zone: GameObject::GRAVEYARD), ['A', 'B', 'C', 'D']);
            $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
            $this->game->cast(0, $spell, 0, array_map(fn (int $id) => "o:{$id}", [$a, $b, $c, $d]));
            $this->settle();
            if (! $bolas) {
                $this->rejects(fn () => $this->takes([$a], 1));
                $this->takes([$a, $c], 1);
            }
            $this->assertNull($this->game->choiceAwaiting());
            $this->assertSame([$bolas ? GameObject::HAND : GameObject::GRAVEYARD, GameObject::HAND, $bolas ? GameObject::HAND : GameObject::GRAVEYARD, GameObject::HAND, GameObject::EXILE], array_map($this->zone(...), [$a, $b, $c, $d, $spell]));
        }
    }

    /** Memories Returning: both players take turns with five cards. */
    public function testTwoPlayersTakeTurnsWithFiveCards(): void
    {
        [$a, $b, $c, $d, $e] = $this->onTop(0, ['A'], ['B'], ['C'], ['D'], ['E']);
        $this->does('Reveal the top five cards of your library. Put one of them into your hand. Then choose an opponent. They put one on the bottom of your library. Then you put one into your hand. Then they put one on the bottom of your library. Put the other into your hand.');
        $this->takes([$a]);
        $this->rejects(fn () => $this->takes([$b]));
        $this->takes([$b], 1);
        $this->takes([$c]);
        $this->takes([$d], 1);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([GameObject::HAND, GameObject::LIBRARY, GameObject::HAND, GameObject::LIBRARY, GameObject::HAND], array_map($this->zone(...), [$a, $b, $c, $d, $e]));
        $this->assertEqualsCanonicalizing([$b, $d], array_slice($this->game->players[0]->library, 0, 2));
    }

    /** Friendly Fire: a card of their own hand says how much. */
    public function testARandomCardOfTheirHandSaysHowMuchItHurts(): void
    {
        foreach ($this->game->players[1]->hand as $id) {
            $this->game->objects[$id]->zone = GameObject::GONE;
        }
        $this->game->players[1]->hand = [];
        [$big, $bear] = [$this->bear(1, 'Big', '', ['power' => '5', 'toughness' => '5']), $this->bear(1)];
        $text = "Target creature's controller reveals a card at random from their hand. CARDNAME deals damage to that creature and that player equal to the revealed card's mana value.";
        $this->does($text, [$bear], type: 'Instant');
        $this->assertSame([GameObject::BATTLEFIELD, 20], [$this->zone($bear), $this->life(1)]);
        $held = $this->bear(1, 'Held', '', ['manaCost' => '{4}'], zone: GameObject::HAND);
        $this->does($text, [$big], type: 'Instant');
        $this->assertSame([GameObject::BATTLEFIELD, 16, GameObject::HAND], [$this->zone($big), $this->life(1), $this->zone($held)]);
        $this->does($text, [$bear], type: 'Instant');
        $this->assertSame([GameObject::GRAVEYARD, 12], [$this->zone($bear), $this->life(1)]);
    }

    /** Thieving Amalgam: whoever owns the creature pays for its death. */
    public function testTheOwnerOfADeadCreatureLosesLife(): void
    {
        $this->bear(0, 'Amalgam', "At the beginning of each opponent's upkeep, you manifest the top card of that player's library.\nWhenever a creature you control but don't own dies, its owner loses 2 life and you gain 2 life.");
        [$top] = $this->onTop(1, ['Top']);
        $this->dies($this->bear(0, 'Mine'));
        $this->dies($this->bear(1, 'Theirs'));
        $this->assertSame([20, 20], [$this->life(0), $this->life(1)]);
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0, true], [$this->zone($top), $this->game->objects[$top]->controller, $this->game->objects[$top]->faceDown]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->dies($top);
        $this->assertSame([22, 18], [$this->life(0), $this->life(1)]);
    }
}
