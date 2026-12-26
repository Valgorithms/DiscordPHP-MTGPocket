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

/** The next cards that need a rule of their own, each played out. */
final class PlayedOutTest extends CopyTestCase
{
    use PlaysItOut;

    private function emptyHand(int $seat = 0): void
    {
        foreach ($this->game->players[$seat]->hand as $id) {
            $this->game->objects[$id]->zone = GameObject::GONE;
        }
        $this->game->players[$seat]->hand = [];
    }

    /** Casts a free spell at a player. */
    private function against(string $text, int $seat = 1): void
    {
        $this->game->cast(0, $this->made(0, 'Sorcery', $text, [], GameObject::HAND), 0, ["p:{$seat}"]);
        $this->settle();
    }

    /** @param string[] $types One card for each. */
    private function buried(int $seat, string ...$types): array
    {
        return array_map(fn (string $type) => $this->bear($seat, "Old {$type}", '', ['manaCost' => str_contains($type, 'Land') ? '' : '{1}'], $type, GameObject::GRAVEYARD), $types);
    }

    /** Sword of Hearth and Home: a creature of your own comes back, with a land. */
    public function testTheSwordBringsALandAndTheCreature(): void
    {
        $sword = $this->bear(0, 'Sword', "Equipped creature gets +2/+2 and has protection from green and from white.\nWhenever equipped creature deals combat damage to a player, exile up to one target creature you own, then search your library for a basic land card. Put both cards onto the battlefield under your control, then shuffle.\nEquip {2}", ['colors' => []], 'Artifact — Equipment');
        $bear = $this->bear(0);
        $other = $this->bear(0, 'Other');
        $theirs = $this->bear(1, 'Theirs');
        $lands = fn (): int => count(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isLand()));
        $this->game->objects[$sword]->attachedTo = $bear;
        $this->game->objects[$other]->addCounters('+1/+1', 1);
        $this->attacks($bear);
        $this->passUntil(Step::CombatDamage);
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$theirs}"]));
        $this->aims($other);
        $this->assertSame([1, GameObject::BATTLEFIELD, 0, 16], [$lands(), $this->zone($other), $this->counters($other), $this->life(1)]);
    }

    /** Azog, Moria's Ruin: whoever controlled it gets the Army, and you a card for your own. */
    public function testAzogDestroysAndTheyAmass(): void
    {
        foreach ([1, 0] as $seat) {
            $this->setUp();
            $victim = $this->bear($seat, 'Victim', more: ['power' => '3', 'toughness' => '3']);
            $hand = count($this->game->players[0]->hand);
            $this->does("When CARDNAME enters, destroy up to one other target creature. Its controller amasses Goblins X, where X is that creature's power. If you controlled that creature, draw a card.", more: ['name' => 'Azog'], type: 'Legendary Creature — Goblin Soldier');
            if ($this->game->triggerAwaitingTargets() !== null) {
                $this->aims($victim);
            }
            $this->assertSame([GameObject::GRAVEYARD, 3, 1 - $seat], [$this->zone($victim), $this->game->power($this->tokens($seat)[0]), count($this->game->players[0]->hand) - $hand]);
        }
    }

    /** Brutal Hordechief: their creatures block, and you say how. */
    public function testYouSayHowTheyBlock(): void
    {
        $chief = $this->bear(0, 'Chief', "Whenever a creature you control attacks, defending player loses 1 life and you gain 1 life.\n{3}{R/W}{R/W}: Creatures your opponents control block this turn if able, and you choose how those creatures block.");
        $small = $this->bear(0, 'Small', more: ['power' => '1', 'toughness' => '1']);
        $theirs = $this->bear(1, 'Theirs');
        $this->lands(0, 'Mountain', 5);
        $this->uses($chief);
        $this->attacks($chief, $small);
        $this->assertSame([19, 21], [$this->life(1) + 1, $this->life(0) - 1]);
        $this->passUntil(Step::DeclareBlockers);
        $this->assertSame(0, $this->game->decidesFor(1));
        $this->game->declareBlockers(1, [$theirs => $small]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($small), $this->zone($theirs)]);
    }

    /** Confiscation Coup: energy for what it is worth, or it stays where it is. */
    public function testEnergyTakesControl(): void
    {
        foreach ([['{4}', 'accept', 0, 0], ['{3}', 'decline', 1, 4], ['{5}', null, 1, 4]] as [$cost, $says, $controller, $energy]) {
            $this->setUp();
            $theirs = $this->bear(1, 'Theirs', more: ['manaCost' => $cost]);
            $this->does("Choose target artifact or creature. You get {E}{E}{E}{E}, then you may pay an amount of {E} equal to that permanent's mana value. If you do, gain control of it.", [$theirs]);
            if ($says !== null) {
                $this->says($says);
            }
            $this->assertSame([$controller, $energy], [$this->game->objects[$theirs]->controller, $this->game->players[0]->energy]);
        }
    }

    /** Command the Dreadhorde: cards of both graveyards, for as much damage as they cost. */
    public function testTheDreadhordeCostsLife(): void
    {
        $mine = $this->bear(0, 'Mine', zone: GameObject::GRAVEYARD);
        $theirs = $this->bear(1, 'Theirs', more: ['manaCost' => '{4}'], zone: GameObject::GRAVEYARD);
        $spell = $this->bear(1, 'Spell', type: 'Sorcery', zone: GameObject::GRAVEYARD);
        $text = 'Choose any number of target creature and/or planeswalker cards in graveyards. CARDNAME deals damage to you equal to the total mana value of those cards. Put them onto the battlefield under your control.';
        $command = $this->bear(0, 'Command', $text, ['manaCost' => '{0}'], 'Sorcery', GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $command, 0, ["o:{$spell}"]));
        $this->game->cast(0, $command, 0, ["o:{$mine}", "o:{$theirs}", '-']);
        $this->settle();
        $this->assertSame([14, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, 0], [$this->life(0), $this->zone($mine), $this->zone($theirs), $this->game->objects[$theirs]->controller]);
    }

    /** Alchemist's Gambit: an extra turn that is the last one, unless it was cleaved. */
    public function testTheGambitEndsWithTheExtraTurn(): void
    {
        foreach ([false, true] as $cleaved) {
            $this->setUp();
            $spell = $this->bear(0, 'Gambit', "Cleave {1}{R}\nTake an extra turn after this one. During that turn, damage can't be prevented. [At the beginning of that turn's end step, you lose the game.]\nExile CARDNAME.", ['manaCost' => '{R}'], 'Sorcery', GameObject::HAND);
            $this->lands(0, 'Mountain', 2);
            $this->game->cast(0, $spell, 0, [], $cleaved ? 'cleave' : '');
            $this->settle();
            $this->assertSame(GameObject::EXILE, $this->zone($spell));
            $this->passUntil(Step::PrecombatMain, 2);
            $this->assertSame([0, false], [$this->game->active, $this->game->players[0]->lost]);
            for ($i = 0; $i < 60 && $this->game->winner === null && $this->game->turn === 2; $i++) {
                $this->game->pass($this->game->priority ?? $this->game->active);
            }
            $this->assertSame(! $cleaved, $this->game->players[0]->lost);
        }
    }

    /** The Eternal Wanderer: what it exiles returns in the end step of whoever owns it. */
    public function testItReturnsInItsOwnersEndStep(): void
    {
        $text = "[+1]: Exile up to one target artifact or creature. Return that card to the battlefield under its owner's control at the beginning of that player's next end step.\n[−4]: For each player, choose a creature that player controls. Each player sacrifices all creatures they control not chosen this way.";
        foreach ([1, 0] as $seat) {
            $this->setUp();
            $walker = $this->bear(0, 'Wanderer', $text, ['loyalty' => '5'], 'Legendary Planeswalker — Wanderer');
            $bear = $this->bear($seat);
            $this->uses($walker, 0, [$bear]);
            $this->assertSame(GameObject::EXILE, $this->zone($bear));
            $this->passUntil(Step::End, 1);
            $this->settle();
            $this->assertSame($seat === 0 ? GameObject::BATTLEFIELD : GameObject::EXILE, $this->zone($bear));
            $this->passUntil(Step::End, 2);
            $this->settle();
            $this->assertSame([GameObject::BATTLEFIELD, $seat], [$this->zone($bear), $this->game->objects[$bear]->controller]);
        }
    }

    /** The Eternal Wanderer: one creature of each player stays. */
    public function testOneCreatureOfEachStays(): void
    {
        $walker = $this->bear(0, 'Wanderer', '[−4]: For each player, choose a creature that player controls. Each player sacrifices all creatures they control not chosen this way.', ['loyalty' => '5'], 'Legendary Planeswalker — Wanderer');
        $all = [$this->bear(0, 'A'), $this->bear(0, 'B'), $this->bear(1, 'C'), $this->bear(1, 'D')];
        $this->uses($walker);
        $this->picks([$all[0]]);
        $this->picks([$all[3]]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), $all));
    }

    /** Call the Spirit Dragons: five Dragons with a counter each win the game. */
    public function testFiveDragonsWin(): void
    {
        foreach ([5, 4] as $dragons) {
            $this->setUp();
            $this->bear(0, 'Call', "Dragons you control have indestructible.\nAt the beginning of your upkeep, for each color, put a +1/+1 counter on a Dragon you control of that color. If you put +1/+1 counters on five Dragons this way, you win the game.", type: 'Enchantment');
            $made = array_map(fn (string $color) => $this->bear(0, "Dragon {$color}", more: ['colors' => [$color], 'manaCost' => "{{$color}}"], type: 'Creature — Dragon'), array_slice(['W', 'U', 'B', 'R', 'G'], 0, $dragons));
            $this->passUntil(Step::Upkeep, 3);
            $this->settle();
            $this->assertSame([array_fill(0, $dragons, 1), $dragons === 5], [array_map($this->counters(...), $made), $this->game->winner === 0]);
        }
    }

    /** Suffer the Past: one life for each card that is exiled. */
    public function testLifeForEachCardExiled(): void
    {
        [$one, $two, $three] = $this->buried(1, 'Instant', 'Sorcery', 'Artifact');
        $spell = $this->bear(0, 'Suffer', 'Exile X target cards from target player\'s graveyard. For each card exiled this way, that player loses 1 life and you gain 1 life.', ['manaCost' => '{X}{B}'], 'Instant', GameObject::HAND);
        $this->lands(0, 'Swamp', 3);
        $this->game->cast(0, $spell, 2, ["o:{$one}", "o:{$two}"]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::GRAVEYARD, 18, 22], [$this->zone($one), $this->zone($two), $this->zone($three), $this->life(1), $this->life(0)]);
    }

    /** Suffer the Past: as many as one graveyard has, and it is known at once that there are no more. */
    public function testNoMoreThanOneGraveyardHas(): void
    {
        $theirs = $this->buried(1, ...array_fill(0, 14, 'Instant'));
        $mine = $this->buried(0, ...array_fill(0, 14, 'Instant'));
        $spell = $this->bear(0, 'Suffer', 'Exile X target cards from target player\'s graveyard. For each card exiled this way, that player loses 1 life and you gain 1 life.', ['manaCost' => '{X}{B}'], 'Instant', GameObject::HAND);
        $this->lands(0, 'Swamp', 18);
        $this->assertSame(range(0, 14), $this->game->castXs(0, $spell));
        $this->assertSame([], $this->game->nextCastTargets(0, $spell, '', 15, []));
        $this->assertCount(28, $this->game->nextCastTargets(0, $spell, '', 14, []));
        $this->assertSame([], array_intersect(array_map(fn (int $id) => "o:{$id}", $theirs), $this->game->nextCastTargets(0, $spell, '', 14, ["o:{$mine[0]}"])));
        $this->rejects(fn () => $this->game->cast(0, $spell, 2, ["o:{$mine[0]}", "o:{$theirs[0]}"]));
    }

    /** Sanity Grinding: each blue mana symbol of the revealed cards mills a card. */
    public function testBlueSymbolsMill(): void
    {
        $this->onTop(0, ['Blue', 'Instant', '', ['manaCost' => '{U}{U}']], ['Red', 'Instant', '', ['manaCost' => '{R}']], ['Both', 'Instant', '', ['manaCost' => '{1}{U}']]);
        $this->against('Chroma — Reveal the top three cards of your library. For each blue mana symbol in the mana costs of the revealed cards, target opponent mills a card. Then put the cards you revealed this way on the bottom of your library in any order.');
        for ($i = 0; $i < 3 && $this->game->choiceAwaiting() !== null; $i++) {
            $this->takes([$this->game->choiceAwaiting()['cards'][0]]);
        }
        $this->assertCount(3, $this->game->players[1]->graveyard);
    }

    /** Phosphorescent Feast: only the cards that are revealed count. */
    public function testGreenSymbolsOfRevealedCards(): void
    {
        $this->emptyHand();
        $green = $this->bear(0, 'Green', '', ['manaCost' => '{G}{G}'], 'Instant', GameObject::HAND);
        $this->bear(0, 'Hidden', '', ['manaCost' => '{G}'], 'Instant', GameObject::HAND);
        $this->does("Chroma — Reveal any number of cards in your hand. You gain 2 life for each green mana symbol in those cards' mana costs.");
        $this->picks([$green]);
        $this->assertSame(24, $this->life(0));
    }

    /** Vision Quest: it has haste when X is 4 or more. */
    public function testTheVisionIsHasty(): void
    {
        foreach ([[4, true], [3, false]] as [$x, $haste]) {
            $this->setUp();
            $golem = $this->bear(0, 'Golem', '', ['manaCost' => '{3}'], 'Artifact Creature — Golem', GameObject::GRAVEYARD);
            $dear = $this->bear(0, 'Dear', '', ['manaCost' => '{5}'], 'Artifact Creature — Golem', GameObject::GRAVEYARD);
            $spell = $this->bear(0, 'Quest', 'Search your library and/or graveyard for an artifact creature card with mana value X or less and put it onto the battlefield with X additional +1/+1 counters on it. If X is 4 or greater, it gains haste until end of turn. If you search your library this way, shuffle.', ['manaCost' => '{X}{U}'], 'Sorcery', GameObject::HAND);
            $this->lands(0, 'Island', 5);
            $this->game->cast(0, $spell, $x);
            $this->settle();
            $this->rejects(fn () => $this->game->take(0, [$dear]));
            $this->finds($golem);
            $this->assertSame([GameObject::BATTLEFIELD, $x, $haste], [$this->zone($golem), $this->counters($golem), $this->game->hasKeyword($this->game->objects[$golem], 'haste')]);
        }
    }

    /** Guild Feud: the two creatures fight, if there are two. */
    public function testTheTwoCreaturesFight(): void
    {
        foreach ([true, false] as $both) {
            $this->setUp();
            $this->bear(0, 'Feud', 'At the beginning of your upkeep, target opponent reveals the top three cards of their library, may put a creature card from among them onto the battlefield, then puts the rest into their graveyard. You do the same with the top three cards of your library. If two creatures are put onto the battlefield this way, those creatures fight each other.', type: 'Enchantment');
            $bystander = $this->bear(0, 'Bystander', more: ['power' => '9']);
            [$theirs] = $this->onTop(1, ['Theirs', 'Creature — Bear', '', ['power' => '3', 'toughness' => '3']], ['T1', 'Instant'], ['T2', 'Instant']);
            [$mine] = $this->onTop(0, ['Mine', 'Creature — Bear', '', ['power' => '2', 'toughness' => '2']], ['M1', 'Instant'], ['M2', 'Instant']);
            $this->passUntil(Step::Upkeep, 3);
            $this->settle();
            $this->takes([$theirs], 1);
            $this->takes($both ? [$mine] : []);
            $this->assertSame([$both ? 2 : 0, GameObject::GRAVEYARD, 0], [$this->game->objects[$theirs]->damage, $this->zone($mine), $this->game->objects[$bystander]->damage]);
        }
    }

    /** Volatile Stormdrake: abilities can't target it, and what it was exchanged for has to be paid for. */
    public function testTheStormdrakeIsExchanged(): void
    {
        $text = "Flying, hexproof from activated and triggered abilities\nWhen CARDNAME enters, exchange control of CARDNAME and target creature an opponent controls. If you do, you get {E}{E}{E}{E}, then sacrifice that creature unless you pay an amount of {E} equal to its mana value.";
        foreach ([['accept', 2, GameObject::BATTLEFIELD, 0], ['decline', 4, GameObject::GRAVEYARD, 1]] as [$says, $energy, $zone]) {
            $this->setUp();
            $theirs = $this->bear(1, 'Theirs');
            $drake = $this->does($text, more: ['name' => 'Drake', 'power' => '3', 'toughness' => '2'], type: 'Creature — Drake');
            $this->assertSame([0, 1], [$this->game->objects[$theirs]->controller, $this->game->objects[$drake]->controller]);
            $this->says($says);
            $this->assertSame([$energy, $zone, GameObject::BATTLEFIELD], [$this->game->players[0]->energy, $this->zone($theirs), $this->zone($drake)]);
        }
        $pinger = $this->bear(0, 'Pinger', '{T}: CARDNAME deals 1 damage to target creature.');
        $this->rejects(fn () => $this->game->activate(0, $pinger, 0, ["o:{$drake}"]));
        $this->does('CARDNAME deals 1 damage to target creature.', [$drake]);
        $this->assertSame(1, $this->game->objects[$drake]->damage);
    }

    /** Deceiver of Form: the others become the creature on top of the library. */
    public function testTheOthersBecomeTheTopCard(): void
    {
        foreach ([['Creature — Wurm', 'accept', 'Top'], ['Creature — Wurm', 'decline', 'Bear'], ['Instant', null, 'Bear']] as [$type, $says, $name]) {
            $this->setUp();
            $deceiver = $this->bear(0, 'Deceiver', 'At the beginning of combat on your turn, reveal the top card of your library. If a creature card is revealed this way, you may have creatures you control other than CARDNAME become copies of that card until end of turn. You may put that card on the bottom of your library.');
            $bear = $this->bear(0);
            [$top] = $this->onTop(0, ['Top', $type, '', ['power' => '6', 'toughness' => '6']]);
            $this->passUntil(Step::BeginCombat);
            $this->settle();
            if ($says !== null) {
                $this->says($says);
            }
            $this->takes([$top]);
            $this->assertSame([$name, 'Deceiver', $top], [$this->game->objects[$bear]->definition()->name, $this->game->objects[$deceiver]->definition()->name, $this->game->players[0]->library[0]]);
            $this->passUntil(Step::Upkeep, 2);
            $this->assertSame('Bear', $this->game->objects[$bear]->definition()->name);
        }
    }

    /** Portent of Calamity: a card of each type, and one of four is cast for free. */
    public function testFourCardTypesOfThePortent(): void
    {
        $text = 'Reveal the top X cards of your library. For each card type, you may exile a card of that type from among them. Put the rest into your graveyard. You may cast a spell from among the exiled cards without paying its mana cost if you exiled four or more cards this way. Then put the rest of the exiled cards into your hand.';
        foreach ([4, 3] as $taken) {
            $this->setUp();
            $cards = $this->onTop(0, ['A', 'Artifact', '', ['manaCost' => '{7}']], ['B', 'Creature — Bear'], ['C', 'Instant'], ['D', 'Land'], ['E', 'Land']);
            $spell = $this->bear(0, 'Portent', $text, ['manaCost' => '{X}{U}'], 'Sorcery', GameObject::HAND);
            $this->lands(0, 'Island', 6);
            $this->game->cast(0, $spell, 5);
            $this->settle();
            $this->rejects(fn () => $this->game->take(0, [$cards[3], $cards[4]]));
            $this->game->take(0, array_slice($cards, 0, $taken));
            $this->restore();
            if ($taken === 4) {
                $this->game->cast(0, $cards[0], 0, [], (string) $this->how($cards[0]));
            }
            $this->settle();
            $this->assertSame($taken === 4 ? [GameObject::BATTLEFIELD, GameObject::HAND, GameObject::HAND, GameObject::HAND, GameObject::GRAVEYARD]
                : [GameObject::HAND, GameObject::HAND, GameObject::HAND, GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), $cards));
        }
    }

    /** Agonizing Remorse: a nonland card of the hand, or any card of the graveyard. */
    public function testOneOfTheHandOrTheGraveyard(): void
    {
        foreach ([0, 2] as $at) {
            $this->setUp();
            $cards = [$this->bear(1, 'Spell', type: 'Instant', zone: GameObject::HAND), $this->bear(1, 'Field', type: 'Land', zone: GameObject::HAND), ...$this->buried(1, 'Land')];
            $this->against('Target opponent reveals their hand. You choose a nonland card from it or a card from their graveyard. Exile that card. You lose 1 life.');
            $this->rejects(fn () => $this->game->take(0, [$cards[1]]));
            $this->rejects(fn () => $this->game->take(0, [$cards[0], $cards[2]]));
            $this->rejects(fn () => $this->game->take(0, []));
            $this->takes([$cards[$at]]);
            $this->assertSame([GameObject::EXILE, 19], [$this->zone($cards[$at]), $this->life(0)]);
        }
    }

    /** Dreams of Steel and Oil: one card of each place. */
    public function testOneOfTheHandAndOneOfTheGraveyard(): void
    {
        $hand = $this->bear(1, 'Held', zone: GameObject::HAND);
        $more = $this->bear(1, 'More', zone: GameObject::HAND);
        [$old, $spell] = $this->buried(1, 'Artifact', 'Instant');
        $this->against('Target opponent reveals their hand. You choose an artifact or creature card from it, then choose an artifact or creature card from their graveyard. Exile the chosen cards.');
        $this->rejects(fn () => $this->game->take(0, [$hand, $more]));
        $this->rejects(fn () => $this->game->take(0, [$hand, $spell]));
        $this->rejects(fn () => $this->game->take(0, [$hand]));
        $this->takes([$hand, $old]);
        $this->assertSame([GameObject::EXILE, GameObject::HAND, GameObject::EXILE, GameObject::GRAVEYARD], array_map($this->zone(...), [$hand, $more, $old, $spell]));
    }

    /** Darksteel Garrison: it is attached to a land, and falls off when that is none. */
    public function testTheGarrisonFortifiesALand(): void
    {
        $fort = $this->bear(0, 'Garrison', "Fortified land has indestructible.\nWhenever fortified land becomes tapped, target creature gets +1/+1 until end of turn.\nFortify {3}", type: 'Artifact — Fortification');
        $bear = $this->bear(0);
        $theirs = $this->lands(1, 'Forest', 1)[0];
        [$land] = $this->lands(0, 'Plains', 4);
        $this->rejects(fn () => $this->game->activate(0, $fort, 0, ["o:{$bear}"]));
        $this->rejects(fn () => $this->game->activate(0, $fort, 0, ["o:{$theirs}"]));
        $this->game->objects[$land]->tapped = true;
        $this->uses($fort, 0, [$land]);
        $this->assertSame([$land, true], [$this->game->objects[$fort]->attachedTo, $this->game->hasKeyword($this->game->objects[$land], 'indestructible')]);
        $this->game->objects[$land]->tapped = false;
        $this->does('Tap target land.', [$land]);
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->aims($bear);
        }
        $this->assertSame(3, $this->game->power($this->game->objects[$bear]));
        $this->does("Return target land to its owner's hand.", [$land]);
        $this->assertSame([null, GameObject::BATTLEFIELD], [$this->game->objects[$fort]->attachedTo, $this->zone($fort)]);
    }

    /** Grist, the Hunger Tide: a creature card anywhere but on the battlefield. */
    public function testGristIsAnInsectElsewhere(): void
    {
        $text = "As long as CARDNAME isn't on the battlefield, it's a 1/1 Insect creature in addition to its other types.\n[+1]: Create a 1/1 black and green Insect creature token, then mill a card. If an Insect card was milled this way, put a loyalty counter on CARDNAME and repeat this process.\n[−2]: You may sacrifice a creature. When you do, destroy target creature or planeswalker.\n[−5]: Each opponent loses life equal to the number of creature cards in your graveyard.";
        $grist = $this->bear(0, 'Grist', $text, ['loyalty' => '3'], 'Legendary Planeswalker — Grist');
        $second = $this->bear(0, 'Grist Too', $text, ['loyalty' => '3'], 'Legendary Planeswalker — Grist', GameObject::GRAVEYARD);
        $this->assertSame([false, true], [$this->game->isCreature($this->game->objects[$grist]), $this->game->objects[$second]->printed()->is('Creature')]);
        $this->onTop(0, ['Plain', 'Instant'], ['Bug', 'Creature — Insect']);
        $this->uses($grist);
        $this->assertSame([2, 5], [count($this->tokens(0)), $this->game->objects[$grist]->counter('loyalty')]);
        $this->does('Return target creature card from your graveyard to the battlefield.', [$second]);
        $this->assertSame([GameObject::BATTLEFIELD, false, 3], [$this->zone($second), $this->game->isCreature($this->game->objects[$second]), $this->game->objects[$second]->counter('loyalty')]);
    }

    /** Quicksilver Fountain: each player floods a land of their own, until all are Islands. */
    public function testLandsAreFlooded(): void
    {
        $this->bear(0, 'Fountain', "At the beginning of each player's upkeep, that player puts a flood counter on target non-Island land they control of their choice. That land is an Island for as long as it has a flood counter on it.\nAt the beginning of each end step, if all lands on the battlefield are Islands, remove all flood counters from them.", type: 'Artifact');
        [$theirs] = $this->lands(1, 'Forest', 1);
        [$mine, $more] = $this->lands(0, 'Plains', 2);
        $this->passUntil(Step::Upkeep, 2);
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->rejects(fn () => $this->game->chooseTriggerTargets(1, ["o:{$mine}"]));
            $this->game->chooseTriggerTargets(1, ["o:{$theirs}"]);
        }
        $this->settle();
        $this->assertSame([1, ['Island'], ['Plains']], [$this->counters($theirs, 'flood'), $this->game->objects[$theirs]->definition()->subtypes, $this->game->objects[$mine]->definition()->subtypes]);
        $this->passUntil(Step::Upkeep, 3);
        $this->aims($mine);
        $this->passUntil(Step::PrecombatMain, 4);
        $this->assertSame(1, $this->counters($mine, 'flood'));
        $this->game->objects[$more]->zone = GameObject::GONE;
        $this->game->battlefield = array_values(array_diff($this->game->battlefield, [$more]));
        $this->passUntil(Step::End, 4);
        $this->settle();
        $this->assertSame([0, 0, ['Plains']], [$this->counters($mine, 'flood'), $this->counters($theirs, 'flood'), $this->game->objects[$mine]->definition()->subtypes]);
    }

    /** Muldrotha, the Gravetide: one of each permanent type in each of your turns. */
    public function testOneOfEachTypeFromTheGraveyard(): void
    {
        $this->bear(0, 'Muldrotha', 'During each of your turns, you may play a land and cast a permanent spell of each permanent type from your graveyard.', type: 'Legendary Creature — Elemental Avatar');
        [$first, $second, $artifact, $both, $land, $field, $spell] = $this->buried(0, 'Creature — Bear', 'Creature — Bear', 'Artifact', 'Artifact Creature — Golem', 'Land', 'Land', 'Sorcery');
        $this->lands(0, 'Forest', 6);
        $this->assertNull($this->how($spell));
        $cast = function (int $id): void {
            $this->game->cast(0, $id, 0, [], (string) $this->how($id));
            $this->settle();
            $this->assertSame(GameObject::BATTLEFIELD, $this->zone($id));
        };
        $cast($first);
        $this->assertNull($this->how($second));
        $cast($both);
        $this->assertNull($this->how($artifact));
        $this->game->playLand(0, $land);
        $this->restore();
        $this->assertSame([GameObject::BATTLEFIELD, null], [$this->zone($land), $this->how($field)]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertNotNull($this->how($second));
        $cast($artifact);
    }

    /** Call Damage Control: up to two cards, each of another kind. */
    public function testTwoKindsComeBack(): void
    {
        $text = "Choose up to two. Return those cards from your graveyard to your hand.\n• Target artifact card.\n• Target creature card.\n• Target enchantment card.\n• Target land card.";
        [$artifact, $creature, $land] = $this->buried(0, 'Artifact', 'Creature — Bear', 'Land');
        $spell = $this->bear(0, 'Control', $text, ['manaCost' => '{0}'], 'Sorcery', GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$creature}", "o:{$creature}"], 'm0+1'));
        $this->game->cast(0, $spell, 0, ["o:{$artifact}", "o:{$land}"], 'm0+3');
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD, GameObject::HAND], [$this->zone($artifact), $this->zone($creature), $this->zone($land)]);
    }

    /** Wild Shape: size, type and ability of one shape. */
    public function testAWildShape(): void
    {
        $text = "Choose one. Until end of turn, target creature you control has that base power and toughness, becomes that creature type, and gains that ability.\n• 1/3 Turtle with hexproof.\n• 1/5 Spider with reach.\n• 3/3 Elephant with trample.";
        $bear = $this->bear(0);
        $spell = $this->bear(0, 'Shape', $text, ['manaCost' => '{0}'], 'Instant', GameObject::HAND);
        $this->game->cast(0, $spell, 0, ["o:{$bear}"], 'm1');
        $this->settle();
        $this->assertSame(['Bear 1/5 G Creature — Spider', true], [$this->is($bear), $this->game->hasKeyword($this->game->objects[$bear], 'reach')]);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame('Bear 2/2 G Creature — Bear', $this->is($bear));
    }

    /** Serra Paragon: a land or a cheap permanent, which is exiled for 2 life later. */
    public function testTheParagonBringsOneBack(): void
    {
        $text = "Flying\nOnce during each of your turns, you may play a land from your graveyard or cast a permanent spell with mana value 3 or less from your graveyard. If you do, it gains \"When this permanent is put into a graveyard from the battlefield, exile it and you gain 2 life.\"";
        foreach ([true, false] as $asLand) {
            $this->setUp();
            $this->bear(0, 'Paragon', $text);
            [$bear, $land] = $this->buried(0, 'Creature — Bear', 'Land');
            $dear = $this->bear(0, 'Dear', '', ['manaCost' => '{4}'], zone: GameObject::GRAVEYARD);
            $this->lands(0, 'Forest', 5);
            $this->assertNull($this->how($dear));
            $played = $asLand ? $land : $bear;
            if ($asLand) {
                $this->game->playLand(0, $land);
            } else {
                $this->game->cast(0, $bear, 0, [], (string) $this->how($bear));
            }
            $this->settle();
            $this->assertSame([GameObject::BATTLEFIELD, null], [$this->zone($played), $this->how($asLand ? $bear : $land)]);
            $this->does('Destroy target permanent.', [$played]);
            $this->assertSame([GameObject::EXILE, 22], [$this->zone($played), $this->life(0)]);
        }
    }

    /** Vincent's Limit Break: as big as was paid for, and back when it dies. */
    public function testTheLimitBreakBringsItBack(): void
    {
        $text = "Tiered (Choose one additional cost.)\nUntil end of turn, target creature you control gains \"When this creature dies, return it to the battlefield tapped under its owner's control\" and has the chosen base power and toughness.\n• Galian Beast — {0} — 3/2.\n• Death Gigas — {1} — 5/2.\n• Hellmasker — {3} — 7/2.";
        $bear = $this->bear(0);
        $spell = $this->bear(0, 'Break', $text, ['manaCost' => '{B}'], 'Instant', GameObject::HAND);
        $this->lands(0, 'Swamp', 2);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$bear}"], 'm2'));
        $this->game->cast(0, $spell, 0, ["o:{$bear}"], 'm1');
        $this->settle();
        $this->assertSame([5, 2], [$this->game->power($this->game->objects[$bear]), $this->game->toughness($this->game->objects[$bear])]);
        $this->dies($bear);
        $this->assertSame([GameObject::BATTLEFIELD, true, 2], [$this->zone($bear), $this->game->objects[$bear]->tapped, $this->game->power($this->game->objects[$bear])]);
    }

    /** Vanish into Memory: cards for its power now, and as many as its toughness are discarded when it is back. */
    public function testItComesBackForAsManyCards(): void
    {
        $this->emptyHand();
        $theirs = $this->bear(1, 'Theirs', more: ['power' => '3', 'toughness' => '2']);
        $this->does("Exile target creature. You draw cards equal to that creature's power. At the beginning of your next upkeep, return that card to the battlefield under its owner's control. If you do, discard cards equal to that creature's toughness.", [$theirs]);
        $this->assertSame([3, GameObject::EXILE], [count($this->game->players[0]->hand), $this->zone($theirs)]);
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        while ($this->game->choiceAwaiting() !== null) {
            $this->game->discard(0, array_slice($this->game->players[0]->hand, 0, 2));
            $this->settle();
        }
        $this->assertSame([1, GameObject::BATTLEFIELD, 1], [count($this->game->players[0]->hand), $this->zone($theirs), $this->game->objects[$theirs]->controller]);
    }

    /** Light Up the Night: loyalty pays for the X of its flashback, which can't be 0. */
    public function testLoyaltyPaysForTheFlashback(): void
    {
        $text = "CARDNAME deals X damage to any target. It deals X plus 1 damage instead if that target is a creature or planeswalker.\nFlashback—{3}{R}, Remove X loyalty counters from among planeswalkers you control. If you cast this spell this way, X can't be 0. (You may cast this card from your graveyard for its flashback cost. Then exile it.)";
        $walker = $this->bear(0, 'Walker', '', ['loyalty' => '3'], 'Legendary Planeswalker — Walker');
        $spell = $this->bear(0, 'Light', $text, ['manaCost' => '{X}{R}'], 'Sorcery', GameObject::HAND);
        $bear = $this->bear(1, 'Theirs', more: ['toughness' => '5']);
        $this->lands(0, 'Mountain', 6);
        $this->game->cast(0, $spell, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame(1, $this->game->objects[$bear]->damage);
        $how = (string) $this->how($spell);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ['p:1'], $how));
        $this->rejects(fn () => $this->game->cast(0, $spell, 4, ['p:1'], $how));
        $this->game->cast(0, $spell, 2, ['p:1'], $how);
        $this->settle();
        $this->assertSame([18, 1, GameObject::EXILE], [$this->life(1), $this->game->objects[$walker]->counter('loyalty'), $this->zone($spell)]);
    }

    /** Aura Barbs: enchantments hurt their controllers, and Auras what they are on. */
    public function testEnchantmentsHurt(): void
    {
        $bear = $this->bear(1, 'Theirs', more: ['toughness' => '4']);
        $this->on($bear, 'Enchanted permanent has reach.');
        $this->bear(1, 'Glow', type: 'Enchantment');
        $land = $this->lands(1, 'Forest', 1)[0];
        $this->on($land, 'Enchanted permanent has reach.', 1);
        $this->does("Each enchantment deals 2 damage to its controller, then each Aura attached to a creature deals 2 damage to the creature it's attached to.");
        $this->assertSame([18, 16, 2, 0], [$this->life(0), $this->life(1), $this->game->objects[$bear]->damage, $this->game->objects[$land]->damage]);
    }

    /** Curse of Hospitality: whoever hits the enchanted player may play a card of theirs. */
    public function testWhoeverHitsThemPlaysTheirCard(): void
    {
        $curse = $this->bear(0, 'Curse', "Enchant player\nCreatures attacking enchanted player have trample.\nWhenever a creature deals combat damage to enchanted player, that player exiles the top card of their library. Until end of turn, that creature's controller may play that card and they may spend mana as though it were mana of any color to cast that spell.", type: 'Enchantment — Aura Curse');
        $this->game->objects[$curse]->enchantedPlayer = 1;
        $bear = $this->bear(0);
        [$top] = $this->onTop(1, ['Top', 'Creature — Bear', '', ['manaCost' => '{U}']]);
        $this->lands(0, 'Forest', 1);
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$bear], 'trample'));
        $this->attacks($bear);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'trample'));
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([GameObject::EXILE, null], [$this->zone($top), $this->how($top, 1)]);
        $this->game->cast(0, $top, 0, [], (string) $this->how($top));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($top), $this->game->objects[$top]->controller]);
    }

    /** Curse of Hospitality on yourself: it is the other player who may play your card. */
    public function testTheOtherPlayerMayPlayYourCard(): void
    {
        $curse = $this->bear(0, 'Curse', "Enchant player\nWhenever a creature deals combat damage to enchanted player, that player exiles the top card of their library. Until end of turn, that creature's controller may play that card and they may spend mana as though it were mana of any color to cast that spell.", type: 'Enchantment — Aura Curse');
        $this->game->objects[$curse]->enchantedPlayer = 0;
        $theirs = $this->bear(1, 'Theirs');
        [$top] = $this->onTop(0, ['Top', 'Creature — Bear', '', ['manaCost' => '{0}']]);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->attacks($theirs);
        $this->passUntil(Step::PostcombatMain, 2);
        $this->assertSame([GameObject::EXILE, true, false], [$this->zone($top), $this->how($top, 1) !== null, $this->how($top) !== null]);
    }

    /** Crabomination: an artifact is sacrificed for it, and one of three cards is cast. */
    public function testItEmergesFromAnArtifact(): void
    {
        $text = "Emerge from artifact {5}{B}{B}\nWhen CARDNAME enters, target opponent exiles the top card of their library, a card at random from their graveyard, and a card at random from their hand. You may cast a spell from among cards exiled this way without paying its mana cost.";
        $this->emptyHand(1);
        $crab = $this->bear(0, 'Crab', $text, ['manaCost' => '{4}{B}{B}{B}{B}{B}'], zone: GameObject::HAND);
        $bear = $this->bear(0, 'Food', more: ['manaCost' => '{6}']);
        [$top] = $this->onTop(1, ['Top', 'Creature — Bear', '', ['manaCost' => '{9}']]);
        [$old] = $this->buried(1, 'Sorcery');
        $held = $this->bear(1, 'Held', type: 'Instant', zone: GameObject::HAND);
        $this->lands(0, 'Swamp', 3);
        $this->rejects(fn () => $this->game->cast(0, $crab, 0, [], 'emerge'));
        $relic = $this->bear(0, 'Relic', more: ['manaCost' => '{4}'], type: 'Artifact');
        $this->game->cast(0, $crab, 0, [], 'emerge');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($relic), $this->zone($bear)]);
        $this->resolveOne();
        $this->resolveOne();
        $this->assertSame(array_fill(0, 3, GameObject::EXILE), array_map($this->zone(...), [$top, $old, $held]));
        $this->game->cast(0, $top, 0, [], (string) $this->how($top));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0, null], [$this->zone($top), $this->game->objects[$top]->controller, $this->how($held)]);
    }

    /** Tranquil Frillback: a mode for each time it is paid, three at most. */
    public function testAModeForEachPayment(): void
    {
        $text = "When CARDNAME enters, you may pay {G} up to three times. When you pay this cost one or more times, choose up to that many —\n• Destroy target artifact or enchantment.\n• Exile target player's graveyard.\n• You gain 4 life.";
        $relic = $this->bear(1, 'Relic', type: 'Artifact');
        $this->lands(0, 'Forest', 5);
        $this->does($text, more: ['name' => 'Frillback'], type: 'Creature — Dinosaur');
        $this->assertSame(['no', '1', '2', '3'], $this->game->choiceAwaiting()['options']);
        $this->word('2');
        $this->assertCount(7, $this->game->triggerAwaitingTargets()['options'] ?? $this->game->choiceAwaiting()['options']);
        $this->game->chooseMode(0, 5);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 24], [$this->zone($relic), $this->life(0)]);
    }
}
