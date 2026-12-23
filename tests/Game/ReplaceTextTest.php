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
 * What happens instead of drawing, gaining or losing life, creating tokens,
 * entering and losing the game, with the text of real cards.
 *
 * @covers \MTGPocket\Game\ReplaceText
 * @covers \MTGPocket\Game\Replacing
 */
final class ReplaceTextTest extends CopyTestCase
{
    use TopOfLibrary;

    private const string TWO = 'If you would draw a card, draw two cards instead.';

    private const string ARCHIVE = 'If you would draw a card except the first one you draw in each of your draw steps, draw two cards instead.';

    private const string LICH = 'If you would draw a card, instead look at the top three cards of your library, then put one into your hand and the rest into your graveyard.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->emptyLibraries();
    }

    private function has(string $text, int $seat = 0, string $type = 'Enchantment', array $more = []): int
    {
        return $this->made($seat, $type, $text, $more);
    }

    private function inHand(int $seat = 0): int
    {
        return count($this->game->players[$seat]->hand);
    }

    public function testTwoCardsInstead(): void
    {
        $this->top('LLLLLLLL');
        $hand = $this->inHand();
        $this->has(self::TWO);
        $this->does('Draw a card.');
        $this->assertSame($hand + 2, $this->inHand());
        // Two of them: each replaces every card once.
        $this->has(self::TWO);
        $this->does('Draw a card.');
        $this->assertSame($hand + 6, $this->inHand());
        // The opponent draws as always.
        $this->top('LL', 1);
        $theirs = $this->inHand(1);
        $this->does('Each opponent draws a card.');
        $this->assertSame($theirs + 1, $this->inHand(1));
    }

    public function testExceptTheFirstOfTheirDrawStep(): void
    {
        $this->top('LLLLLLLLLL');
        $this->top('LLLL', 1);
        $this->has(self::ARCHIVE);
        $this->passUntil(Step::Upkeep, 3);
        $hand = $this->inHand();
        $this->passUntil(Step::Draw, 3);
        $this->assertSame($hand + 1, $this->inHand());
        $this->restore();
        $this->made(0, 'Artifact', '{T}: Draw a card.');
        $this->game->activate(0, array_key_last($this->game->objects), 0);
        $this->settle();
        $this->assertSame($hand + 3, $this->inHand(), 'The second one of the same step is replaced.');
    }

    /** Underrealm Lich: asked for every card, also in the middle of something else. */
    public function testEachCardIsChosen(): void
    {
        $cards = $this->top('LCSBALCS');
        $this->has(self::LICH);
        $life = $this->life(0);
        $this->does('Draw two cards. You gain 3 life.');
        $this->assertSame($life, $this->life(0), 'What follows waits.');
        $this->assertSame(array_slice($cards, 0, 3), $this->game->choiceAwaiting()['cards']);
        $this->take($cards[1]);
        $this->assertSame(array_slice($cards, 3, 3), $this->game->choiceAwaiting()['cards']);
        $this->take($cards[5]);
        $this->assertSame(['graveyard', 'hand', 'graveyard', 'graveyard', 'graveyard', 'hand', 'library', 'library'], $this->zones($cards));
        $this->assertSame($life + 3, $this->life(0));
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testEachPlayerDrawsAndOneChooses(): void
    {
        $cards = $this->top('LCSB');
        $theirs = $this->top('LC', 1);
        $this->has(self::LICH);
        $this->does('Each player draws a card.');
        $this->assertSame(0, $this->game->choiceAwaiting()['seat']);
        $this->take($cards[0]);
        $this->assertSame(['hand', 'hand', 'library'], [$this->zone($cards[0]), ...$this->zones($theirs)]);
    }

    /** The draw of a draw step is part of nothing that resolves. */
    public function testTheDrawStepAsksToo(): void
    {
        $this->top('LLLL', 1);
        $cards = $this->top('LCSB');
        $this->has(self::LICH);
        $this->made(0, 'Enchantment', 'At the beginning of your draw step, you gain 1 life.');
        $this->passUntil(Step::Upkeep, 3);
        for ($i = 0; $i < 3 && $this->game->choiceAwaiting() === null; $i++) {
            $this->game->pass($this->game->priority);
        }
        $this->assertSame([Step::Draw, 0], [$this->game->step, $this->game->choiceAwaiting()['seat'] ?? null]);
        $this->take($cards[2]);
        $this->assertSame(['graveyard', 'graveyard', 'hand', 'library'], $this->zones($cards));
        $this->assertSame([21, null], [$this->life(0), $this->game->choiceAwaiting()]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame(0, $this->game->priority);
    }

    /** Thought Reflection with Underrealm Lich: twice as many, and each of them is chosen. */
    public function testDrawingMoreComesFirst(): void
    {
        $cards = $this->top('LCSBAL');
        $this->has(self::LICH);
        $this->has(self::TWO);
        $this->does('Draw a card.');
        $this->take($cards[0]);
        $this->take($cards[3]);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(['hand', 'graveyard', 'graveyard', 'hand', 'graveyard', 'graveyard'], $this->zones($cards));
    }

    /** Enduring Renewal: the card it draws after all is not replaced again. */
    public function testDrawingItAfterAll(): void
    {
        $cards = $this->top('CLC');
        $this->has("If you would draw a card, reveal the top card of your library instead. If it's a creature card, put it into your graveyard. Otherwise, draw a card.");
        $this->does('Draw a card.');
        $this->assertSame(['graveyard', 'library', 'library'], $this->zones($cards));
        $this->does('Draw a card.');
        $this->assertSame(['graveyard', 'hand', 'library'], $this->zones($cards));
    }

    /** Pursuit of Knowledge, Ormos, Asmodeus: about the permanent that says so, whatever has them draw. */
    public function testAboutThePermanentItself(): void
    {
        $cards = $this->top('LCSB');
        $study = $this->has('If you would draw a card, you may put a study counter on Pursuit instead.', more: ['name' => 'Pursuit']);
        $bear = $this->bear(0);
        $this->does('Draw a card. Put a +1/+1 counter on target creature.', [$bear]);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame([1, 'library', 1], [$this->game->objects[$study]->counter('study'), $this->zone($cards[0]), $this->game->objects[$bear]->counter('+1/+1')]);
        $this->game->battlefield = array_values(array_diff($this->game->battlefield, [$study]));
        $fiend = $this->has('If you would draw a card, exile the top card of your library face down instead.'."\n".'{0}: Return all cards exiled with Asmodeus to their owners\' hands.', type: 'Creature — Devil', more: ['name' => 'Asmodeus', 'power' => '6', 'toughness' => '6']);
        $this->does('Draw two cards.');
        $this->assertSame(['exile', 'exile', 'library'], $this->zones(array_slice($cards, 0, 3)));
        $this->game->activate(0, $fiend, 0);
        $this->settle();
        $this->assertSame(['hand', 'hand'], $this->zones(array_slice($cards, 0, 2)));
    }

    /** Archmage Ascension. */
    public function testItMayBeLeftAsItIs(): void
    {
        $cards = $this->top('LCS');
        $quest = $this->has('As long as Ascent has six or more quest counters on it, if you would draw a card, you may instead search your library for a card, put that card into your hand, then shuffle.', more: ['name' => 'Ascent']);
        $this->does('Draw a card.');
        $this->assertSame('hand', $this->zone($cards[0]));
        $this->game->objects[$quest]->addCounters('quest', 6);
        $this->does('Draw a card.');
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'decline');
        $this->settle();
        $this->assertSame(['hand', 'library'], [$this->zone($cards[1]), $this->zone($cards[2])]);
        $this->does('Draw a card.');
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->take($cards[2]);
        }
        $this->assertSame('hand', $this->zone($cards[2]));
    }

    /** Eruth, Notion Thief, Possessed Portal. */
    public function testOtherThingsInstead(): void
    {
        $cards = $this->top('LCS');
        $eruth = $this->has('If you would draw a card, exile the top two cards of your library instead. You may play those cards this turn.');
        $this->does('Draw a card.');
        $this->assertSame(['exile', 'exile', 'library'], $this->zones($cards));
        $this->assertContains($cards[0], array_column($this->game->plays(0), 'id'));
        $this->game->objects[$eruth]->moveTo(GameObject::GONE);
        $this->game->battlefield = array_values(array_diff($this->game->battlefield, [$eruth]));

        $theirs = $this->top('LL', 1);
        $thief = $this->has('If an opponent would draw a card except the first one they draw in each of their draw steps, instead that player skips that draw and you draw a card.');
        $this->does('Each opponent draws a card.');
        $this->assertSame(['library', 'hand'], [$this->zone($theirs[0]), $this->zone($cards[2])]);
        $this->game->battlefield = array_values(array_diff($this->game->battlefield, [$thief]));

        $this->has('If a player would draw a card, that player skips that draw instead.');
        $this->does('Each player draws a card.');
        $this->assertSame('library', $this->zone($theirs[0]));
    }

    /** Laboratory Maniac, Living Conundrum. */
    public function testWithNoCardsInTheLibrary(): void
    {
        $skip = $this->has('If you would draw a card while your library has no cards in it, skip that draw instead.');
        [$card] = $this->top('L');
        $this->does('Draw two cards.');
        $this->assertSame(['hand', null], [$this->zone($card), $this->game->winner]);
        $this->assertFalse($this->game->players[0]->lost);
        $this->game->battlefield = array_values(array_diff($this->game->battlefield, [$skip]));
        $this->has('If you would draw a card while your library has no cards in it, you win the game instead.');
        $this->does('Draw a card.');
        $this->assertSame(0, $this->game->winner);
    }

    /** Quantum Riddler, Blood Scrivener. */
    public function testAsLongAsTheHandIsSmall(): void
    {
        foreach ($this->game->players[0]->hand as $id) {
            $this->game->objects[$id]->moveTo(GameObject::GONE);
        }
        $this->game->players[0]->hand = [];
        $this->top('LLLLLLLLLLLL');
        $this->has('As long as you have one or fewer cards in hand, if you would draw one or more cards, you draw that many cards plus one instead.');
        $this->does('Draw two cards.');
        $this->assertSame(3, $this->inHand());
        $this->does('Draw two cards.');
        $this->assertSame(5, $this->inHand());
        $this->game->players[0]->hand = [];
        $this->game->battlefield = [];
        $this->has('If you would draw a card while you have no cards in hand, instead you draw two cards and you lose 1 life.');
        $this->does('Draw two cards.');
        $this->assertSame([3, 19], [$this->inHand(), $this->life(0)]);
    }

    /** Bloodletter of Aclazotz, Tainted Remedy, Phial of Galadriel. */
    public function testLife(): void
    {
        $this->has('If an opponent would lose life during your turn, they lose twice that much life instead.');
        $this->does('Each player loses 2 life.');
        $this->assertSame([18, 16], [$this->life(0), $this->life(1)]);
        $this->does('Zorp deals 3 damage to each player.', more: ['name' => 'Zorp']);
        $this->assertSame([15, 10], [$this->life(0), $this->life(1)]);
        $this->has('If an opponent would gain life, that player loses that much life instead.');
        $this->does('Each player gains 1 life.');
        $this->assertSame([16, 8], [$this->life(0), $this->life(1)]);
        $this->has('If you would gain life while you have 5 or less life, you gain twice that much life instead.');
        $this->does('You gain 2 life.');
        $this->assertSame(18, $this->life(0));
        $this->does('You lose 13 life. You gain 2 life. You gain 2 life.');
        $this->assertSame(11, $this->life(0));
    }

    /** @return string[] */
    private function kinds(int $seat = 0): array
    {
        $names = array_count_values(array_map(fn (GameObject $o) => str_replace(' Token', '', $o->definition()->name), $this->tokens($seat)));
        ksort($names);

        return $names;
    }

    /** Chatterfang, Worldwalker Helm, Academy Manufactor, Divine Visitation. */
    public function testTokens(): void
    {
        $this->has('If one or more tokens would be created under your control, those tokens plus that many 1/1 green Squirrel creature tokens are created instead.');
        $this->does('Create two 1/1 white Soldier creature tokens.');
        $this->assertSame(['Soldier' => 2, 'Squirrel' => 2], $this->kinds());
        $this->does('Each opponent creates a 1/1 white Soldier creature token.');
        $this->assertSame([['Soldier' => 2, 'Squirrel' => 2], ['Soldier' => 1]], [$this->kinds(), $this->kinds(1)]);
        $this->does('Investigate.');
        $this->assertSame(['Clue' => 1, 'Soldier' => 2, 'Squirrel' => 3], $this->kinds());
    }

    public function testTokensOfAKind(): void
    {
        $this->has('If you would create one or more artifact tokens, instead create those tokens plus an additional Map token.');
        $this->does('Create a 1/1 white Soldier creature token.');
        $this->assertSame(['Soldier' => 1], $this->kinds());
        $this->does('Create two Treasure tokens.');
        $this->assertSame(['Map' => 1, 'Soldier' => 1, 'Treasure' => 2], $this->kinds());
        $this->has('If you would create a Clue, Food, or Treasure token, instead create one of each.');
        $this->does('Create a Food token.');
        $this->assertSame(['Clue' => 1, 'Food' => 1, 'Map' => 2, 'Soldier' => 1, 'Treasure' => 3], $this->kinds());
    }

    public function testOtherTokensInstead(): void
    {
        $this->has('If one or more creature tokens would be created under your control, that many 4/4 white Angel creature tokens with flying and vigilance are created instead.');
        $this->has('If one or more creature tokens would be created under your control, three times that many of those tokens are created instead.');
        $this->does('Create a tapped 1/1 white Soldier creature token.');
        $this->assertSame(['Angel' => 3], $this->kinds());
        foreach ($this->tokens(0) as $angel) {
            $this->assertSame([4, true, true], [$this->game->power($angel), $angel->tapped, $this->game->hasKeyword($angel, 'flying')]);
        }
        $this->does('Create a Treasure token.');
        $this->assertSame(['Angel' => 3, 'Treasure' => 1], $this->kinds());
    }

    /** Containment Priest, Hallowed Moonlight, Gather Specimens. */
    public function testEntering(): void
    {
        $grave = $this->bear(0, zone: GameObject::GRAVEYARD);
        $priest = $this->has("If a nontoken creature would enter and it wasn't cast, exile it instead.");
        $this->does('Return all creature cards from your graveyard to the battlefield.');
        $this->assertSame('exile', $this->zone($grave));
        $cast = $this->does('', type: 'Creature — Bear', more: ['power' => '2', 'toughness' => '2']);
        $this->assertSame('battlefield', $this->zone($cast));
        $this->does('Create a 1/1 white Soldier creature token.');
        $this->assertCount(1, $this->tokens(0));
        $this->game->battlefield = array_values(array_diff($this->game->battlefield, [$priest]));

        $this->does("Until end of turn, if a creature would enter and it wasn't cast, exile it instead.");
        $this->does('Create a 1/1 white Soldier creature token.');
        $this->assertCount(1, $this->tokens(0));
        $this->top('LLLL');
        $this->top('LLLL', 1);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->does('If a creature would enter the battlefield under an opponent\'s control this turn, it enters under your control instead.');
        $this->does('Each player creates a 1/1 white Soldier creature token.');
        $this->assertSame([3, 0], [count($this->tokens(0)), count($this->tokens(1))]);
    }

    /** Loxodon Smiter, Dodecapod: only when an opponent has it discarded. */
    public function testDiscardedOntoTheBattlefield(): void
    {
        $text = 'If a spell or ability an opponent controls causes you to discard this card, put it onto the battlefield with two +1/+1 counters on it instead of putting it into your graveyard.';
        foreach ([1 => 'battlefield', 0 => 'graveyard'] as $seat => $zone) {
            foreach ($this->game->players[1]->hand as $id) {
                $this->game->objects[$id]->moveTo(GameObject::GONE);
            }
            $this->game->players[1]->hand = [];
            $smiter = $this->made($seat === 1 ? 1 : 0, 'Artifact Creature — Golem', $text, ['power' => '3', 'toughness' => '3'], GameObject::HAND);
            foreach ($seat === 0 ? array_diff($this->game->players[0]->hand, [$smiter]) : [] as $id) {
                $this->game->objects[$id]->moveTo(GameObject::GONE);
            }
            $this->game->players[0]->hand = $seat === 0 ? [$smiter] : $this->game->players[0]->hand;
            $this->does($seat === 1 ? 'Each opponent discards a card at random.' : 'Discard your hand.');
            $this->assertSame([$zone, $seat === 1 ? 5 : 3], [$this->zone($smiter), $seat === 1 ? $this->game->power($this->game->objects[$smiter]) : 3]);
        }
    }

    /** Exquisite Archangel, Lich's Mirror. */
    public function testLosingTheGame(): void
    {
        $angel = $this->has('If you would lose the game, instead exile Zorp and your life total becomes equal to your starting life total.', type: 'Creature — Angel', more: ['name' => 'Zorp', 'power' => '5', 'toughness' => '5']);
        $this->does('You lose 25 life.');
        $this->assertSame([20, 'exile', false], [$this->life(0), $this->zone($angel), $this->game->players[0]->lost]);
        $this->top('LLLLLLLL');
        $this->has('If you would lose the game, instead shuffle your hand, your graveyard, and all permanents you own into your library, then draw seven cards and your life total becomes 20.', type: 'Artifact');
        $bear = $this->bear(0);
        $this->does('You lose 25 life.');
        $this->assertSame([20, 7, []], [$this->life(0), $this->inHand(), $this->game->permanents(0)]);
        $this->assertContains($this->zone($bear), ['library', 'hand']);
        $this->does('You lose 25 life.');
        $this->assertTrue($this->game->players[0]->lost);
    }

    /** Ugin's Nexus, Tekuthal, Izzet Generatorium. */
    public function testExtraTurnsProliferateAndEnergy(): void
    {
        $this->has('If a player would begin an extra turn, that player skips that turn instead.');
        $this->has('If you would proliferate, proliferate twice instead.');
        $this->has('If you would get one or more {E}, you get that many plus one {E} instead.');
        $bear = $this->bear(0);
        $this->game->objects[$bear]->addCounters('+1/+1', 1);
        $this->does('Proliferate.');
        $this->assertSame(3, $this->game->objects[$bear]->counter('+1/+1'));
        $this->does('You get {E}{E}.');
        $this->assertSame(3, $this->game->players[0]->energy);
        $this->top('LLLL');
        $this->top('LLLL', 1);
        $this->does('Take an extra turn after this one.');
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame(1, $this->game->active);
    }

    /** @dataProvider unread */
    public function testWhatItDoesNotKnowStaysUnread(string $text): void
    {
        $this->assertNotSame([], self::reads($text, 'Enchantment')->unsupported);
    }

    public static function unread(): array
    {
        return [
            'no instead' => ['If you would draw a card, draw two cards.'],
            'what another player does' => ['If a player would draw a card, that player exiles that card face up instead.'],
            'a condition' => ['If you would draw a card while the moon is full, draw two cards instead.'],
            'a token that is none' => ['If one or more tokens would be created under your control, those tokens plus a moonbeam are created instead.'],
            'how it enters' => ['If a creature would enter, it enters upside down instead.'],
            'a target' => ['If you would draw a card, destroy target creature instead.'],
            'a choice of tokens' => ['If you would create one or more tokens, you may instead create that many 2/2 green Cat creature tokens with haste or that many 3/1 green Dog creature tokens with vigilance.'],
            'losing' => ['If you would lose the game, instead destroy target creature.'],
        ];
    }
}
