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

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Matches\MatchRecord;
use MTGPocket\Tutorial\PracticeBot;

/**
 * The top cards of a library: looked at, revealed or exiled, and where each goes.
 *
 * @covers \MTGPocket\Game\TopText
 * @covers \MTGPocket\Game\TopCards
 */
final class TopTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        foreach ($this->game->players as $player) {
            foreach ($player->library as $id) {
                $this->game->objects[$id]->moveTo(GameObject::GONE);
            }
            $player->library = [];
        }
    }

    /** Has a player cast a spell that costs nothing, up to the first choice it asks for. */
    private function does(int $seat, string $text, array $targets = [], array $more = [], string $type = 'Instant', int $x = 0): int
    {
        $spell = $this->made($seat, $type, $text, $more + ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $spell, $x, $targets);
        $this->settle();

        return $spell;
    }

    /**
     * Makes these the top cards of a library, the first one on top.
     *
     * @param string $kinds Letters: L a land, C a creature that costs 2, B a creature that costs 5, A an artifact, S a sorcery.
     *
     * @return int[]
     */
    private function top(string $kinds, int $seat = 0): array
    {
        $types = ['L' => ['Basic Land — Forest', []], 'C' => ['Creature — Elf', ['manaCost' => '{1}{G}', 'manaValue' => 2.0]], 'B' => ['Creature — Ox', ['manaCost' => '{5}', 'manaValue' => 5.0]], 'A' => ['Artifact', ['manaCost' => '{3}', 'manaValue' => 3.0]], 'S' => ['Sorcery', ['manaCost' => '{4}', 'manaValue' => 4.0]]];
        $ids = [];
        foreach (array_reverse(str_split($kinds)) as $kind) {
            [$type, $more] = $types[$kind];
            $ids[] = $this->made($seat, $type, '', $more, GameObject::LIBRARY);
        }

        return array_reverse($ids);
    }

    private function take(int ...$ids): void
    {
        $this->restore();
        $this->game->take($this->game->choiceAwaiting()['seat'], $ids);
        $this->settle();
    }

    /** @return string[] */
    private function zones(array $ids): array
    {
        return array_map($this->zone(...), $ids);
    }

    /** @return int[] A library, its top card first. */
    private function library(int $seat = 0): array
    {
        return array_reverse($this->game->players[$seat]->library);
    }

    public function testOneToHandAndTheRestToTheGraveyard(): void
    {
        $cards = $this->top('LCSBL');
        $this->does(0, 'Look at the top four cards of your library. Put one of them into your hand and the rest into your graveyard.');
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([array_slice($cards, 0, 4), 1, false], [$choice['cards'], $choice['take'], $choice['may']]);
        $this->take($cards[2]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::HAND, GameObject::GRAVEYARD, GameObject::LIBRARY], $this->zones($cards));
    }

    public function testOneOfAKindAndTheRestOnTheBottom(): void
    {
        $cards = $this->top('LCSB');
        $deep = $this->top('A')[0];
        $this->game->players[0]->library = [$deep, ...array_reverse($cards)];
        $text = 'Look at the top four cards of your library. You may reveal a creature card with mana value 3 or less from among them and put it into your hand. Put the rest on the bottom of your library in a random order.';
        $this->does(0, $text);
        $this->assertSame([[$cards[1]], true], [$this->game->choiceAwaiting()['eligible'], $this->game->choiceAwaiting()['may']]);
        $this->take($cards[1]);
        $this->assertSame([GameObject::HAND, $deep], [$this->zone($cards[1]), $this->library()[0]]);
        $this->assertEqualsCanonicalizing([$cards[0], $cards[2], $cards[3]], array_slice($this->library(), 1));
        // None, when nothing fits: they are still looked at.
        $this->does(0, $text);
        $this->assertSame([[], 0], [$this->game->choiceAwaiting()['eligible'], $this->game->choiceAwaiting()['take']]);
        $this->take();
        $this->assertNull($this->game->choiceAwaiting());
    }

    /** @dataProvider singles */
    public function testTheTopCardAndWhatItIs(string $kind, string $text, ?bool $take, string $zone, int $life = 20, bool $tapped = false): void
    {
        [$card, $next] = $this->top($kind.'L');
        $this->does(0, $text);
        for ($i = 0; $i < 3 && $this->game->choiceAwaiting() !== null; $i++) {
            $this->take(...($take && $this->game->choiceAwaiting()['take'] > 0 ? [$card] : []));
        }
        $this->assertSame([$zone, $life, $tapped], [$this->zone($card), $this->life(0), $this->game->objects[$card]->tapped]);
        $this->assertSame($zone === GameObject::LIBRARY ? $card : $next, $this->library()[0]);
    }

    public static function singles(): array
    {
        $oracle = "Reveal the top card of your library. If it's a land card, put it onto the battlefield. Otherwise, put that card into your hand.";
        $botanist = "Look at the top card of your library. If it's a land card, you may reveal it and put it into your hand. If you don't put the card into your hand, you may put it into your graveyard.";
        $beast = "Look at the top card of your library. If it's a land card, you may put it onto the battlefield tapped. If you don't put the card onto the battlefield, put it into your hand.";
        $reshaper = "Reveal the top card of your library. You may put that card onto the battlefield if it's a permanent card with mana value 3 or less. Otherwise, put that card into your hand.";
        $seer = 'Reveal the top card of your library and put that card into your hand. You lose life equal to its mana value.';
        $sorin = 'Look at the top card of your library. You may reveal that card and put it into your hand. If you do, you lose life equal to its mana value.';
        $raid = "Reveal the top card of your library. If it isn't a creature card, put it into your graveyard. Otherwise, put that card onto the battlefield.";
        $satchel = "Reveal the top card of your library. If it's a creature card, you lose 1 life. If it's a land card, put that card onto the battlefield under your control. If it's a noncreature, nonland card, you gain 2 life.";

        return [
            'a land enters' => ['L', $oracle, null, GameObject::BATTLEFIELD],
            'another goes to hand' => ['C', $oracle, null, GameObject::HAND],
            'taken' => ['L', $botanist, true, GameObject::HAND],
            'left' => ['L', $botanist, false, GameObject::LIBRARY],
            'binned' => ['C', $botanist, true, GameObject::GRAVEYARD],
            'kept' => ['C', $botanist, false, GameObject::LIBRARY],
            'enters tapped' => ['L', $beast, true, GameObject::BATTLEFIELD, 20, true],
            'or not' => ['L', $beast, false, GameObject::HAND],
            'no land' => ['S', $beast, null, GameObject::HAND],
            'a small one' => ['A', $reshaper, true, GameObject::BATTLEFIELD],
            'a small one declined' => ['A', $reshaper, false, GameObject::LIBRARY],
            'a big one' => ['B', $reshaper, null, GameObject::HAND],
            'costs life' => ['B', $seer, null, GameObject::HAND, 15],
            'chosen for life' => ['S', $sorin, true, GameObject::HAND, 16],
            'not chosen for life' => ['S', $sorin, false, GameObject::LIBRARY],
            'not a creature' => ['A', $raid, null, GameObject::GRAVEYARD],
            'a creature' => ['C', $raid, null, GameObject::BATTLEFIELD],
            'one of three' => ['C', $satchel, null, GameObject::LIBRARY, 19],
            'the second of three' => ['L', $satchel, null, GameObject::BATTLEFIELD],
            'the third of three' => ['A', $satchel, null, GameObject::LIBRARY, 22],
        ];
    }

    public function testSeveralOntoTheBattlefieldAndTheOthersToHand(): void
    {
        $cards = $this->top('LCLS');
        $this->does(0, 'Reveal the top four cards of your library. Put all land cards from among them onto the battlefield tapped and the rest into your hand.');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND, GameObject::BATTLEFIELD, GameObject::HAND], $this->zones($cards));
        $this->assertTrue($this->game->objects[$cards[0]]->tapped);
    }

    public function testUpToTwoOfThem(): void
    {
        $cards = $this->top('CCBC');
        $this->does(0, 'Look at the top four cards of your library. Put up to two creature cards with mana value 3 or less from among them onto the battlefield. Put the rest on the bottom of your library in any order.');
        $this->assertSame([[$cards[0], $cards[1], $cards[3]], 2], [$this->game->choiceAwaiting()['eligible'], $this->game->choiceAwaiting()['take']]);
        $this->take($cards[0], $cards[3]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::LIBRARY, GameObject::LIBRARY, GameObject::BATTLEFIELD], $this->zones($cards));
    }

    public function testOneOfEachKind(): void
    {
        $cards = $this->top('CLLC');
        $this->does(0, 'Look at the top four cards of your library. You may reveal a creature card and/or a land card from among them and put them into your hand. Put the rest into your graveyard.');
        $this->assertFalse($this->game->mayTake([$cards[1], $cards[2]]));
        $this->take($cards[0], $cards[2]);
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD, GameObject::HAND, GameObject::GRAVEYARD], $this->zones($cards));
    }

    public function testBackInAnyOrder(): void
    {
        [$a, $b, $c] = $this->top('LCS');
        $this->does(0, 'Look at the top three cards of your library, then put them back in any order.');
        $this->take($c, $a, $b);
        $this->assertSame([$c, $a, $b], $this->library());
        // Only what is chosen moves up.
        $this->does(0, 'Look at the top three cards of your library, then put them back in any order.');
        $this->take($b);
        $this->assertSame([$b, $c, $a], $this->library());
        $this->does(0, 'Look at the top three cards of your library, then put up to two of them back on top of your library in any order and the rest into your graveyard.');
        $this->take($a, $c);
        $this->assertSame([[$a, $c], GameObject::GRAVEYARD], [$this->library(), $this->zone($b)]);
    }

    public function testUntilACardOfAKind(): void
    {
        $cards = $this->top('LSCL');
        $text = 'Reveal cards from the top of your library until you reveal a creature card. Put that card %s and the rest %s.';
        $this->does(0, sprintf($text, 'onto the battlefield', 'into your graveyard'));
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::LIBRARY], $this->zones($cards));
        // None is there: all of them are revealed.
        $this->does(0, sprintf($text, 'into your hand', 'into your graveyard'));
        $this->assertSame([GameObject::GRAVEYARD, []], [$this->zone($cards[3]), $this->library()]);
        // Two of them, and with a limit.
        $cards = $this->top('SLCLB');
        $this->does(0, 'Reveal cards from the top of your library until you reveal two land cards. Put those land cards onto the battlefield tapped and the rest on the bottom of your library in a random order.');
        $this->assertSame([GameObject::LIBRARY, GameObject::BATTLEFIELD, GameObject::LIBRARY, GameObject::BATTLEFIELD, GameObject::LIBRARY], $this->zones($cards));
        $this->assertSame($cards[4], $this->library()[0]);
    }

    public function testAllThatWereRevealedGoToTheirGraveyard(): void
    {
        $cards = $this->top('CSLC', 1);
        $this->does(0, 'Target player reveals cards from the top of their library until they reveal a land card, then puts those cards into their graveyard.', ['p:1']);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::LIBRARY], $this->zones($cards));
    }

    public function testAnotherPlayersLibrary(): void
    {
        [$a, $b] = $this->top('CS', 1);
        $this->does(0, 'Look at the top card of target player\'s library. You may put that card into their graveyard.', ['p:1']);
        $this->assertSame([0, [$a]], [$this->game->choiceAwaiting()['seat'], $this->game->choiceAwaiting()['cards']]);
        $this->take($a);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::LIBRARY], $this->zones([$a, $b]));
        $this->assertSame([$a], $this->game->players[1]->graveyard);
        // Only to look: the player who may see it has to be shown it.
        $this->does(0, "Look at the top card of target player's library.", ['p:1']);
        $this->assertSame([0, [$b], 0], [$this->game->choiceAwaiting()['seat'], $this->game->choiceAwaiting()['cards'], $this->game->choiceAwaiting()['take']]);
        $this->take();
        $this->assertSame([$b], $this->library(1));
        // Under the control of who took it.
        $c = $this->top('C', 1)[0];
        $this->does(0, "Exile the top two cards of target opponent's library, then put a creature card from among them onto the battlefield under your control.", ['p:1']);
        $this->assertSame([GameObject::BATTLEFIELD, 0, GameObject::EXILE], [$this->zone($c), $this->game->objects[$c]->controller, $this->zone($b)]);
    }

    public function testEachPlayerDoesItWithTheirOwn(): void
    {
        [$mine, $theirs] = [$this->top('LC'), $this->top('SL', 1)];
        $this->does(0, "Each player reveals the top card of their library. If it's a land card, that player puts it onto the battlefield.");
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::LIBRARY], [$this->zone($mine[0]), $this->zone($theirs[0])]);
        $this->does(0, 'Each opponent exiles the top two cards of their library.');
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::LIBRARY], [...$this->zones($theirs), $this->zone($mine[1])]);
    }

    public function testAsManyAsACountSays(): void
    {
        $cards = $this->top('CBAL');
        $this->made(0, 'Artifact');
        $this->made(0, 'Artifact');
        $this->made(0, 'Artifact');
        $this->does(0, 'Reveal the top X cards of your library, where X is the number of artifacts you control. You may put a permanent card with mana value X or less from among them onto the battlefield. Put the rest on the bottom of your library in a random order.');
        $this->assertSame([array_slice($cards, 0, 3), [$cards[0], $cards[2]]], [$this->game->choiceAwaiting()['cards'], $this->game->choiceAwaiting()['eligible']]);
        $this->take($cards[2]);
        $this->assertSame([GameObject::BATTLEFIELD, $cards[3]], [$this->zone($cards[2]), $this->library()[0]]);
        // The X that was paid.
        $this->lands(0, 'Forest', 2);
        $this->does(0, 'Look at the top X cards of your library. Put one of them into your hand and the rest into your graveyard.', [], ['manaCost' => '{X}'], x: 2);
        $this->assertCount(2, $this->game->choiceAwaiting()['cards']);
    }

    public function testAsMuchAsTheDamage(): void
    {
        $cards = $this->top('LLLL');
        $ox = $this->made(0, 'Creature — Ox', 'Whenever CARDNAME deals combat damage to a player, look at that many cards from the top of your library. Put one of them into your hand and the rest on the bottom of your library in a random order.', ['power' => '3']);
        $this->game->objects[$ox]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$ox]);
        while ($this->game->choiceAwaiting() === null) {
            $this->game->decision(1) === 'block' ? $this->game->declareBlockers(1, []) : $this->game->pass($this->game->priority);
        }
        $this->assertSame(array_slice($cards, 0, 3), $this->game->choiceAwaiting()['cards']);
    }

    public function testKinship(): void
    {
        $elf = $this->made(0, 'Creature — Elf Druid', 'At the beginning of your upkeep, you may look at the top card of your library. If it shares a creature type with CARDNAME, you may reveal it. If you do, you gain 4 life.');
        $ability = $this->game->objects[$elf]->definition()->triggered[0]['effects'];
        $this->assertSame('top', $ability[0]['type'], 'Looking needs no question of its own.');
        foreach ([['C', true, 24], ['C', false, 20], ['B', null, 20], ['L', null, 20]] as [$kind, $reveal, $life]) {
            $this->game->players[0]->life = 20;
            $card = $this->top($kind)[0];
            $this->does(0, "{T}: Add {G}.\nWhen CARDNAME enters, you may look at the top card of your library. If it shares a creature type with CARDNAME, you may reveal it. If you do, you gain 4 life.", [], ['power' => '1', 'toughness' => '1'], 'Creature — Elf');
            $this->settle();
            $this->assertSame($reveal === null ? 0 : 1, $this->game->choiceAwaiting()['take'], $kind);
            $this->take(...($reveal ? [$card] : []));
            $this->assertSame([$life, $card], [$this->life(0), $this->library()[0]]);
        }
    }

    public function testWhatDependsOnTheCardRevealed(): void
    {
        $text = 'Look at the top card of your library. You may reveal that card. If an instant or sorcery card is revealed this way, you gain 3 life.';
        foreach ([['S', true, 23], ['S', false, 23], ['C', true, 23]] as [$kind, $reveal, $life]) {
            $card = $this->top($kind)[0];
            $this->does(0, $text);
            $this->take(...($reveal ? [$card] : []));
            $this->assertSame($life, $this->life(0));
        }
    }

    public function testNothingWasPutIntoTheHand(): void
    {
        $text = "Look at the top two cards of your library. You may reveal an artifact card from among them and put it into your hand. Put the rest on the bottom of your library in a random order. If you didn't put a card into your hand this way, you gain 4 life.";
        [$artifact] = $this->top('AL');
        $this->does(0, $text);
        $this->take($artifact);
        $this->assertSame([GameObject::HAND, 20], [$this->zone($artifact), $this->life(0)]);
        $this->top('AL');
        $this->does(0, $text);
        $this->take();
        $this->assertSame(24, $this->life(0));
        $this->top('CL');
        $this->does(0, $text);
        $this->take();
        $this->assertSame(28, $this->life(0));
    }

    public function testWhatWasPutIntoTheHand(): void
    {
        $text = 'Reveal the top two cards of your library. Put one of them into your hand and the other into your graveyard. If you put an artifact card into your hand this way, you gain 3 life.';
        [$artifact, $land] = $this->top('AL');
        $this->does(0, $text);
        $this->take($land);
        $this->assertSame([GameObject::GRAVEYARD, 20], [$this->zone($artifact), $this->life(0)]);
        [$artifact] = $this->top('AL');
        $this->does(0, $text);
        $this->take($artifact);
        $this->assertSame(23, $this->life(0));
    }

    public function testHowTheOneThatEnteredStays(): void
    {
        $text = "Reveal the top card of your library. If it's a creature card, put it onto the battlefield. That creature gains haste until end of turn. Sacrifice it at the beginning of the next end step.";
        [$elf] = $this->top('CL');
        $this->does(0, $text);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$elf], 'haste'));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($elf));
    }

    public function testNobodyGetsHasteWhenNothingEnters(): void
    {
        [$ox] = $this->top('BL');
        $this->does(0, 'Look at the top two cards of your library. You may put a creature card from among them onto the battlefield. It gains indestructible until end of turn. Put the rest on the bottom of your library in a random order.');
        $this->take();
        $this->assertSame([GameObject::LIBRARY, []], [$this->zone($ox), $this->game->objects[$ox]->untilEndOfTurn]);
        $this->does(0, 'Look at the top two cards of your library. You may put a creature card from among them onto the battlefield. It gains indestructible until end of turn. Put the rest on the bottom of your library in a random order.');
        $this->take($ox);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$ox], 'indestructible'));
    }

    public function testOnlyPermanentsEnter(): void
    {
        [$sorcery, $land] = $this->top('SL');
        $this->does(0, 'Exile the top two cards of your library. You may put any number of cards from among them onto the battlefield.');
        $this->assertSame([$land], $this->game->choiceAwaiting()['eligible']);
        $this->take($land);
        $this->assertSame([GameObject::EXILE, GameObject::BATTLEFIELD], $this->zones([$sorcery, $land]));
    }

    public function testARandomOne(): void
    {
        $cards = $this->top('CLCS');
        $this->does(0, 'Reveal the top four cards of your library. Put a random creature card from among them onto the battlefield. Put the rest on the bottom of your library in a random order.');
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertCount(1, array_keys($this->zones([$cards[0], $cards[2]]), GameObject::BATTLEFIELD, true));
        $this->assertSame([GameObject::LIBRARY, GameObject::LIBRARY], $this->zones([$cards[1], $cards[3]]));
    }

    public function testAnOptionalRevealAsksFirst(): void
    {
        $text = 'You may reveal the top card of your library and put it into your hand. If you do, you lose life equal to its mana value.';
        foreach ([false, true] as $yes) {
            [$ox] = $this->top('B');
            $this->does(0, $text);
            $choice = $this->game->choiceAwaiting();
            $this->assertSame('optional_cost', $choice['type']);
            $this->restore();
            $this->game->chooseOptional(0, 'optional_cost', $choice['id'], $yes ? 'accept' : 'decline');
            $this->settle();
            $this->assertSame($yes ? [GameObject::HAND, 15] : [GameObject::LIBRARY, 20], [$this->zone($ox), $this->life(0)]);
        }
    }

    public function testATriggerAboutAnotherCreature(): void
    {
        $this->made(0, 'Enchantment', "Whenever another Elf you control enters, look at the top card of your library. If it's a land card, you may put it onto the battlefield tapped. If you don't put the card onto the battlefield, put it into your hand.");
        [$land, $next] = $this->top('LC');
        $elf = $this->does(0, '', [], ['power' => '1', 'toughness' => '1'], 'Creature — Elf');
        $this->settle();
        $this->take($land);
        $this->assertSame([GameObject::BATTLEFIELD, true, false], [$this->zone($land), $this->game->objects[$land]->tapped, $this->game->objects[$elf]->tapped]);
        $this->does(0, '', [], ['power' => '1', 'toughness' => '1'], 'Creature — Elf');
        $this->settle();
        $this->take();
        $this->assertSame(GameObject::HAND, $this->zone($next));
    }

    public function testAfterSomethingElse(): void
    {
        [$elf, $land] = $this->top('BL');
        $this->does(0, 'Scry 1, then reveal the top card of your library. CARDNAME deals damage equal to that card\'s mana value to each opponent.');
        $this->assertSame('scry', $this->game->choiceAwaiting()['type']);
        $this->game->arrange(0, []);
        $this->settle();
        $this->assertSame([15, $elf], [$this->life(1), $this->library()[0]]);
    }

    public function testThePanelShowsTheCards(): void
    {
        $this->top('LCSB');
        $this->does(0, 'Look at the top four cards of your library. You may reveal a creature card from among them and put it into your hand. Put the rest into your graveyard.');
        $players = array_map(fn ($player) => ['id' => $player->id, 'name' => $player->name, 'deckId' => null, 'deckName' => 'Deck'], $this->game->players);
        $panel = fn (int $seat) => json_encode(MatchMessageBuilder::actions(new MatchRecord('m1', MatchRecord::PLAYING, $players, $this->game), $this->game->players[$seat]->id));
        $names = array_map(fn (int $id) => $this->game->objects[$id]->name(), $this->library());
        $this->assertStringContainsString('You may choose one to put into your hand. The rest go into the graveyard.', $panel(0));
        foreach ($names as $name) {
            $this->assertStringContainsString($name, $panel(0));
            $this->assertStringNotContainsString($name, $panel(1), 'The opponent sees none of them.');
        }
        $this->take();
        $this->top('LC');
        $this->does(0, 'Look at the top two cards of your library, then put them back in any order.');
        $this->assertStringContainsString('in the order you want to draw them', $panel(0));
    }

    public function testThePracticeBotChooses(): void
    {
        $cards = $this->top('LCB');
        $this->does(0, 'Look at the top three cards of your library. You may put a creature card from among them onto the battlefield. Put the rest on the bottom of your library in a random order.');
        $this->assertTrue(PracticeBot::act($this->game, 0));
        $this->assertSame([GameObject::LIBRARY, GameObject::LIBRARY, GameObject::BATTLEFIELD], $this->zones($cards));
    }

    /** @dataProvider brokenSaves */
    public function testASavedChoiceIsChecked(string $key, mixed $value): void
    {
        $this->top('LC');
        $this->does(0, 'Look at the top two cards of your library. Put one of them into your hand and the other into your graveyard.');
        $saved = $this->saved();
        $this->assertSame($saved, Game::fromArray($saved)->toArray());
        $target = &$saved['pendingChoice'];
        foreach (explode('.', $key) as $part) {
            $target = &$target[$part];
        }
        $target = $value;
        $this->expectException(GameException::class);
        Game::fromArray($saved);
    }

    public static function brokenSaves(): array
    {
        return [
            'another card' => ['cards', [1]],
            'cards that do not exist' => ['top.cards', [99999]],
            'too many' => ['take', 5],
            'nowhere' => ['to', 'moon'],
            'nobody' => ['top.by', 7],
            'no acts' => ['top.acts', 'none'],
        ];
    }

    /** Games saved while the older reader's choice was open. */
    public function testAnOlderSaveGoesOn(): void
    {
        [$land, $elf] = $this->top('LC');
        $this->does(0, 'Look at the top two cards of your library. Put one of them into your hand and the other into your graveyard.');
        $saved = $this->saved();
        unset($saved['pendingChoice']['top'], $saved['pendingChoice']['aim'], $saved['pendingChoice']['reveal']);
        $saved['pendingChoice']['rest'] = 'graveyard';
        $this->game = Game::fromArray($saved);
        $this->take($elf);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], $this->zones([$land, $elf]));
    }

    public function testItIsTheCardAndNotTheSource(): void
    {
        $this->top('C');
        $source = $this->made(0, 'Artifact Creature — Golem', '{0}: Reveal the top card of your library. It gains flying until end of turn.');
        $this->game->activate(0, $source, 0);
        $this->settle();
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$source], 'flying'));
    }

    public function testAllTheRevealedCardsGoToTheBottom(): void
    {
        $cards = $this->top('LLBCL');
        $source = $this->made(0, 'Creature — Goblin', "{0}: Reveal cards from the top of your library until you reveal a nonland card. CARDNAME gets +X/+0 until end of turn, where X is that card's mana value. Put the revealed cards on the bottom of your library in any order.");
        $this->game->activate(0, $source, 0);
        $this->settle();
        $this->assertSame(7, $this->game->power($this->game->objects[$source]));
        $this->assertSame([$cards[3], $cards[4]], array_slice($this->library(), 0, 2));
        $this->assertEqualsCanonicalizing(array_slice($cards, 0, 3), array_slice($this->library(), 2));
    }

    /** `with lesser mana value`, after a sacrifice: than what was sacrificed. */
    public function testLesserThanWhatWasSacrificed(): void
    {
        $cards = $this->top('BLCB');
        $this->made(0, 'Creature — Phyrexian', 'At the beginning of your end step, you may sacrifice another creature. If you do, reveal cards from the top of your library until you reveal a nonlegendary creature card with lesser mana value, put it onto the battlefield, then put the rest on the bottom of your library in a random order.', ['manaCost' => '{9}', 'manaValue' => 9.0]);
        $fodder = $this->made(0, 'Creature — Ox', '', ['manaCost' => '{4}', 'manaValue' => 4.0, 'power' => '1', 'toughness' => '1']);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($fodder));
        $this->assertSame([GameObject::LIBRARY, GameObject::LIBRARY, GameObject::BATTLEFIELD, GameObject::LIBRARY], $this->zones($cards));
    }

    /** @dataProvider unread */
    public function testWordingsThatAreNotRead(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Fixture', 'type' => 'Sorcery', 'text' => $text, 'manaCost' => '{0}']))->unsupported);
    }

    public static function unread(): array
    {
        return [
            'lesser than what' => ['Reveal cards from the top of your library until you reveal a creature card with lesser mana value. Put that card into your hand and the rest into your graveyard.'],
            'a condition nobody knows' => ["Reveal the top card of your library. If it's a lucky card, put it into your hand."],
            'two things wait' => ["Reveal the top card of your library. If it's a land card, put it into your hand and repeat this process."],
            'piles' => ['Reveal the top five cards of your library. An opponent separates those cards into two piles. Put one pile into your hand and the other into your graveyard.'],
            'at random' => ['Look at the top eight cards of your library. Exile four of them at random, then put the rest on top of your library in any order.'],
        ];
    }
}
