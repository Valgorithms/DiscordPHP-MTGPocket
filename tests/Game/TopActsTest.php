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
 * Cards another player chooses, what depends on something besides the cards,
 * and what is found first and put somewhere later, with the text of real cards.
 *
 * @covers \MTGPocket\Game\TopActsText
 * @covers \MTGPocket\Game\TopCards
 * @covers \MTGPocket\Game\SearchText
 */
final class TopActsTest extends CopyTestCase
{
    use TopOfLibrary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->emptyLibraries();
    }

    private function aims(string $text, string ...$targets): int
    {
        $id = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->game->cast(0, $id, 0, $targets);
        $this->settle();

        return $id;
    }

    private function asked(int $seat, array $cards, int $take, bool $may = false): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertNotNull($choice);
        $this->assertSame([$seat, $take, $may], [$choice['seat'], $choice['take'], $choice['may']]);
        $this->assertEqualsCanonicalizing($cards, $choice['eligible']);
    }

    /** Animal Magnetism, Murmurs from Beyond. */
    public function testAnOpponentChoosesACard(): void
    {
        $cards = $this->top('LCSBA');
        $this->does('Reveal the top five cards of your library. An opponent chooses a creature card from among them. Put that card onto the battlefield and the rest into your graveyard.');
        $this->asked(1, [$cards[1], $cards[3]], 1);
        $this->rejects(fn () => $this->game->take(0, [$cards[1]]));
        $this->rejects(fn () => $this->game->take(1, []));
        $this->take($cards[1]);
        $this->assertSame(['graveyard', 'battlefield', 'graveyard', 'graveyard', 'graveyard'], $this->zones($cards));
        $this->assertSame(0, $this->game->objects[$cards[1]]->controller);
        $cards = $this->top('LCS');
        $this->does('Reveal the top three cards of your library. An opponent chooses one of them. Put that card into your graveyard and the rest into your hand.');
        $this->asked(1, $cards, 1);
        $this->take($cards[2]);
        $this->assertSame(['hand', 'hand', 'graveyard'], $this->zones($cards));
        // No creature card: nobody chooses, and the rest goes where it goes.
        $cards = $this->top('LS');
        $this->does('Reveal the top five cards of your library. An opponent chooses a creature card from among them. Put that card onto the battlefield and the rest into your graveyard.');
        $this->assertSame(['graveyard', 'graveyard'], $this->zones($cards));
    }

    /** Gifts Ungiven, Intuition: found, shown, and only then put somewhere. */
    public function testWhatIsFoundIsChosenFromByAnOpponent(): void
    {
        $cards = $this->top('LCSBA');
        $this->aims('Search your library for up to four cards with different names and reveal them. Target opponent chooses two of those cards. Put the chosen cards into your graveyard and the rest into your hand. Then shuffle.', 'p:1');
        $this->assertSame(0, $this->game->choiceAwaiting()['seat']);
        $this->rejects(fn () => $this->game->take(0, $cards));
        $this->take($cards[0], $cards[1], $cards[2], $cards[4]);
        $this->asked(1, [$cards[0], $cards[1], $cards[2], $cards[4]], 2);
        $this->take($cards[1], $cards[4]);
        $this->assertSame(['hand', 'graveyard', 'hand', 'library', 'graveyard'], $this->zones($cards));
        // Two are found: both are chosen.
        [$one, $two] = $this->top('CB');
        $this->aims('Search your library for up to four cards with different names and reveal them. Target opponent chooses two of those cards. Put the chosen cards into your graveyard and the rest into your hand. Then shuffle.', 'p:1');
        $this->take($one, $two);
        $this->assertSame(['graveyard', 'graveyard'], $this->zones([$one, $two]));
    }

    /** Ecological Appreciation: from a graveyard too, and what is chosen is shuffled in. */
    public function testFoundInTwoZones(): void
    {
        $cards = $this->top('CCB');
        $grave = $this->bear(0, zone: 'graveyard');
        $this->lands(0, 'Forest', 3);
        $spell = $this->does('Search your library and graveyard for up to four creature cards with different names that each have mana value X or less and reveal them. An opponent chooses two of those cards. Shuffle the chosen cards into your library and put the rest onto the battlefield. Exile Zorp.', x: 3, more: ['name' => 'Zorp', 'manaCost' => '{X}']);
        $this->assertEqualsCanonicalizing([$cards[0], $cards[1], $grave], $this->game->choiceAwaiting()['eligible']);
        $this->take($cards[0], $cards[1], $grave);
        $this->asked(1, [$cards[0], $cards[1], $grave], 2);
        $this->take($cards[0], $grave);
        $this->assertSame(['library', 'battlefield', 'library', 'library', 'exile'], $this->zones([...$cards, $grave, $spell]));
    }

    /** Emergent Ultimatum: the others may be cast for nothing, now. */
    public function testTheOthersMayBeCast(): void
    {
        $cards = [$this->bear(0, 'Ant', zone: 'library'), $this->bear(0, 'Bee', zone: 'library'), $this->bear(0, 'Cow', '', ['colors' => ['G', 'W']], zone: 'library')];
        $this->does('Search your library for up to three monocolored cards with different names and exile them. An opponent chooses one of those cards. Shuffle that card into your library. You may cast the other cards without paying their mana costs. Exile Zorp.', more: ['name' => 'Zorp']);
        $this->assertEqualsCanonicalizing([$cards[0], $cards[1]], $this->game->choiceAwaiting()['eligible']);
        $this->take($cards[0], $cards[1]);
        $this->asked(1, [$cards[0], $cards[1]], 1);
        $this->game->take(1, [$cards[0]]);
        $this->restore();
        $this->assertSame(['library', 'exile'], $this->zones([$cards[0], $cards[1]]));
        $this->rejects(fn () => $this->game->cast(1, $cards[1], 0, [], 'mf'));
        $this->game->cast(0, $cards[1], 0, [], 'mf');
        $this->settle();
        $this->assertSame('battlefield', $this->zone($cards[1]));
    }

    /** Accumulate Wisdom, Consult the Star Charts: `instead`, asked before anything is done. */
    public function testInsteadUnderACondition(): void
    {
        $text = 'Look at the top three cards of your library. Put one of those cards into your hand and the rest on the bottom of your library in any order. Put each of those cards into your hand instead if there are three or more Lesson cards in your graveyard.';
        $cards = $this->top('LCS');
        $this->does($text);
        $this->asked(0, $cards, 1);
        $this->take($cards[1]);
        $this->assertSame(['library', 'hand', 'library'], $this->zones($cards));
        for ($i = 0; $i < 3; $i++) {
            $this->made(0, 'Sorcery — Lesson', '', [], 'graveyard');
        }
        $cards = $this->top('LCS');
        $this->does($text);
        while ($this->game->choiceAwaiting() !== null) {
            $this->take();
        }
        $this->assertSame(['hand', 'hand', 'hand'], $this->zones($cards));
    }

    /** Advice from the Fae. */
    public function testMoreCreaturesThanEachOtherPlayer(): void
    {
        $text = 'Look at the top five cards of your library. If you control more creatures than each other player, put two of those cards into your hand. Otherwise, put one of them into your hand. Then put the rest on the bottom of your library in any order.';
        foreach ([[0, 0, 1], [1, 0, 2], [0, 1, 1]] as [$mine, $theirs, $take]) {
            for ($i = 0; $i < $mine; $i++) {
                $this->bear(0);
            }
            for ($i = 0; $i < $theirs; $i++) {
                $this->bear(1);
            }
            $cards = $this->top('LCSBA');
            $this->does($text);
            $this->asked(0, $cards, $take);
            $this->take(...array_slice($cards, 0, $take));
            $this->assertSame($take, count(array_filter($this->zones($cards), fn (string $zone) => $zone === 'hand')));
            $this->emptyLibraries();
        }
    }

    /** Nine-Fingers Keene: the Gate that entered counts. */
    public function testWhatEnteredCounts(): void
    {
        foreach ([7 => 'library', 8 => 'hand'] as $gates => $where) {
            $this->newGame();
            $this->emptyLibraries();
            for ($i = 0; $i < $gates; $i++) {
                $this->made(0, 'Land — Gate');
            }
            [$one, $two] = $this->top('CS');
            $gate = $this->made(0, 'Land — Gate', '', [], GameObject::LIBRARY);
            $this->does('Look at the top nine cards of your library. You may put a Gate card from among them onto the battlefield. Then if you control nine or more Gates, put the rest into your hand. Otherwise, put the rest on the bottom of your library in a random order.');
            $this->asked(0, [$gate], 1, true);
            $this->take($gate);
            $this->assertSame(['battlefield', $where, $where], $this->zones([$gate, $one, $two]), "{$gates} Gates");
        }
    }

    /** Thunderous Debut. */
    public function testWhatIsRevealedGoesWhereTheCostSays(): void
    {
        $text = "Bargain (You may sacrifice an artifact, enchantment, or token as you cast this spell.)\nLook at the top twenty cards of your library. You may reveal up to two creature cards from among them. If this spell was bargained, put the revealed cards onto the battlefield. Otherwise, put the revealed cards into your hand. Then shuffle.";
        foreach (['' => 'hand', 'bargained' => 'battlefield'] as $how => $where) {
            $this->made(0, 'Artifact');
            $cards = $this->top('LCB');
            $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
            $ways = array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $spell);
            $way = array_values(array_filter(array_map(fn (array $play) => $play['how'] ?? '', $ways), fn (string $one) => ($how === '') === ($one === '')))[0] ?? null;
            $this->assertNotNull($way, json_encode($ways));
            $this->game->cast(0, $spell, 0, [], $way);
            $this->settle();
            $this->asked(0, [$cards[1], $cards[2]], 2, true);
            $this->take($cards[1], $cards[2]);
            $this->assertSame(['library', $where, $where], $this->zones($cards));
        }
    }

    /** Atraxa, Grand Unifier. */
    public function testOneOfEachCardType(): void
    {
        $cards = $this->top('LLCSAB');
        $this->does('Reveal the top ten cards of your library. For each card type, you may put a card of that type from among the revealed cards into your hand. Put the rest on the bottom of your library in a random order.');
        $this->asked(0, $cards, 4, true);
        $this->rejects(fn () => $this->game->take(0, [$cards[0], $cards[1]]));
        $this->rejects(fn () => $this->game->take(0, [$cards[2], $cards[5]]));
        $this->take($cards[0], $cards[2], $cards[3], $cards[4]);
        $this->assertSame(['hand', 'library', 'hand', 'hand', 'hand', 'library'], $this->zones($cards));
    }

    /** Break Out: how it enters, or into the hand. */
    public function testTheRevealedCard(): void
    {
        $text = "Look at the top six cards of your library. You may reveal a creature card from among them. If that card has mana value 2 or less, you may put it onto the battlefield and it gains haste until end of turn. If you didn't put the revealed card onto the battlefield this way, put it into your hand. Put the rest on the bottom of your library in a random order.";
        // The one of mana value 2 enters, or not; the one of 5 can't; and none is revealed.
        foreach ([[1, true, 'battlefield'], [1, false, 'hand'], [2, null, 'hand'], [null, null, 'library']] as [$which, $enters, $where]) {
            $this->emptyLibraries();
            $cards = $this->top('LCB');
            $this->does($text);
            $this->asked(0, [$cards[1], $cards[2]], 1, true);
            $this->take(...($which === null ? [] : [$cards[$which]]));
            if ($enters !== null) {
                $this->asked(0, [$cards[$which]], 1, true);
                $this->take(...($enters ? [$cards[$which]] : []));
            }
            $this->assertNull($this->game->choiceAwaiting());
            $this->assertSame($where, $this->zone($cards[$which ?? 1]));
            $this->assertSame('library', $this->zone($cards[0]));
            if ($enters) {
                $this->assertTrue($this->game->hasKeyword($this->game->objects[$cards[$which]], 'haste'));
            }
        }
    }

    /** Whiskervale Forerunner: only on your turn. */
    public function testOntoTheBattlefieldIfItIsYourTurn(): void
    {
        $text = "When this creature dies, look at the top five cards of your library. You may reveal a creature card with mana value 3 or less from among them. You may put it onto the battlefield if it's your turn. If you don't put it onto the battlefield, put it into your hand. Put the rest on the bottom of your library in a random order.";
        foreach ([0 => 'battlefield', 1 => 'hand'] as $seat => $where) {
            $this->newGame();
            $this->emptyLibraries();
            $this->top('LLLL', 1);
            $cards = $this->top('LCB');
            $mouse = $this->made(0, 'Creature — Mouse', $text);
            if ($seat === 1) {
                $this->top('LL');
                $cards = $this->top('LCB');
                $this->passUntil(Step::PrecombatMain, 2);
            }
            $bolt = $this->made($seat, 'Sorcery', 'Destroy target creature.', [], GameObject::HAND);
            $this->game->cast($seat, $bolt, 0, ["o:{$mouse}"]);
            $this->settle();
            $this->asked(0, [$cards[1]], 1, true);
            $this->take($cards[1]);
            if ($seat === 0) {
                $this->asked(0, [$cards[1]], 1, true);
                $this->take($cards[1]);
            }
            $this->assertNull($this->game->choiceAwaiting());
            $this->assertSame($where, $this->zone($cards[1]));
        }
    }

    /** Turntimber Symbiosis. */
    public function testCountersOnASmallOne(): void
    {
        $text = 'Look at the top seven cards of your library. You may put a creature card from among them onto the battlefield. If that card has mana value 3 or less, it enters with three additional +1/+1 counters on it. Put the rest on the bottom of your library in a random order.';
        foreach ([1 => 3, 2 => 0] as $which => $counters) {
            $cards = $this->top('LCB');
            $this->does($text);
            $this->take($cards[$which]);
            $this->assertSame(['battlefield', $counters], [$this->zone($cards[$which]), $this->game->objects[$cards[$which]]->counters['+1/+1'] ?? 0]);
        }
    }

    /** Telemin Performance, Mind Funeral: an opponent's library. */
    public function testAnotherPlayersLibrary(): void
    {
        $cards = $this->top('LSCL', 1);
        $this->aims('Target opponent reveals cards from the top of their library until they reveal a creature card. That player puts all noncreature cards revealed this way into their graveyard, then you put the creature card onto the battlefield under your control.', 'p:1');
        $this->assertSame(['graveyard', 'graveyard', 'battlefield', 'library'], $this->zones($cards));
        $this->assertSame([0, 1], [$this->game->objects[$cards[2]]->controller, $this->game->objects[$cards[2]]->owner]);
        $cards = $this->top('LSLLCLC', 1);
        $this->aims('Target opponent reveals cards from the top of their library until four land cards are revealed. That player puts all cards revealed this way into their graveyard.', 'p:1');
        $this->assertSame([...array_fill(0, 6, 'graveyard'), 'library'], $this->zones($cards));
    }

    /** Fathom Trawl, Aurora Awakener: several cards that are looked for. */
    public function testUntilSeveralAreRevealed(): void
    {
        $cards = $this->top('LSLCBA');
        $this->does('Reveal cards from the top of your library until you reveal three nonland cards. Put the nonland cards revealed this way into your hand, then put the rest of the revealed cards on the bottom of your library in any order.');
        $this->assertSame(['library', 'hand', 'library', 'hand', 'hand', 'library'], $this->zones($cards));
        $this->emptyLibraries();
        $this->bear(0);
        $this->bear(0, more: ['colors' => ['R']]);
        $cards = $this->top('SCLA');
        $this->does('Reveal cards from the top of your library until you reveal X permanent cards, where X is the number of colors among permanents you control. Put any number of those permanent cards onto the battlefield, then put the rest of the revealed cards on the bottom of your library in a random order.');
        $this->asked(0, [$cards[1], $cards[2]], 2, true);
        $this->take($cards[2]);
        $this->assertSame(['library', 'library', 'battlefield', 'library'], $this->zones($cards));
    }

    /** Crypt Incursion, Thought Distortion, Identity Crisis: cards of a kind, from one zone or two. */
    public function testAllCardsOfAKindAreExiled(): void
    {
        $grave = [$this->bear(1, zone: 'graveyard'), $this->bear(1, zone: 'graveyard'), $this->made(1, 'Sorcery', '', [], 'graveyard')];
        $mine = $this->bear(0, zone: 'graveyard');
        $hand = [$this->bear(1, zone: 'hand'), $this->made(1, 'Sorcery', '', [], 'hand'), $this->made(1, 'Basic Land — Forest', '', [], 'hand')];
        $this->aims("Exile all creature cards from target player's graveyard. You gain 3 life for each card exiled this way.", 'p:1');
        $this->assertSame(['exile', 'exile', 'graveyard', 'graveyard', 26], [...$this->zones([...$grave, $mine]), $this->life(0)]);
        $this->aims("Target opponent reveals their hand. Exile all noncreature, nonland cards from that player's hand and graveyard.", 'p:1');
        $this->assertSame(['exile', 'hand', 'exile', 'hand'], $this->zones([$grave[2], ...$hand]));
        $this->aims("Exile all cards from target player's hand and graveyard.", 'p:1');
        $this->assertSame([[], []], [$this->game->players[1]->hand, $this->game->players[1]->graveyard]);
    }

    /** Thassa's Oracle. */
    public function testDevotionAsLargeAsTheLibrary(): void
    {
        $text = 'Look at the top X cards of your library, where X is your devotion to blue. Put up to one of them on top of your library and the rest on the bottom of your library in a random order. If X is greater than or equal to the number of cards in your library, you win the game.';
        $this->bear(0, more: ['manaCost' => '{U}{U}', 'colors' => ['U']]);
        $cards = $this->top('LCS');
        $this->does($text);
        $this->asked(0, [$cards[0], $cards[1]], 1, true);
        $this->take($cards[1]);
        $this->assertSame([$cards[1], $cards[2], $cards[0]], $this->library());
        $this->assertNull($this->game->winner);
        $this->bear(0, more: ['manaCost' => '{U}', 'colors' => ['U']]);
        $this->does($text);
        $this->take();
        $this->assertSame(0, $this->game->winner);
    }

    /** Ponder. */
    public function testYouMayShuffle(): void
    {
        $cards = $this->top('LCSB');
        $this->does("Look at the top three cards of your library, then put them back in any order. You may shuffle.\nDraw a card.");
        $this->take($cards[2], $cards[0], $cards[1]);
        $this->assertNotNull($this->game->choiceAwaiting());
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'decline');
        $this->settle();
        $this->assertSame(['hand', [$cards[0], $cards[1], $cards[3]]], [$this->zone($cards[2]), $this->library()]);
    }

    /** Deadbridge Chant: one at random, and what it is. */
    public function testARandomCardOfAGraveyard(): void
    {
        $this->made(0, 'Enchantment', "At the beginning of your upkeep, choose a card at random in your graveyard. If it's a creature card, put it onto the battlefield. Otherwise, put it into your hand.");
        $this->top('LLLLLL');
        $this->top('LLLLLL', 1);
        $creature = $this->bear(0, zone: 'graveyard');
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertSame('battlefield', $this->zone($creature));
        $sorcery = $this->made(0, 'Sorcery', '', [], 'graveyard');
        $this->passUntil(Step::Upkeep, 5);
        $this->settle();
        $this->assertSame('hand', $this->zone($sorcery));
    }

    /** @dataProvider unread */
    public function testWordingsThatAreNotRead(string $text): void
    {
        $this->assertNotSame([], self::reads($text)->unsupported);
    }

    public static function unread(): array
    {
        return [
            'at the same time' => ['Reveal the top five cards of your library. An opponent chooses a card from among them at the same time as you. Put that card into your hand and the rest into your graveyard.'],
            'a place that is none' => ['Reveal the top five cards of your library. An opponent separates those cards into two piles. Put one pile onto the moon and the other into your graveyard.'],
            'a condition' => ['Look at the top three cards of your library. If the moon is full, put two of those cards into your hand. Otherwise, put one of them into your hand. Then put the rest on the bottom of your library in any order.'],
            'whose creatures' => ['Separate all creatures into two piles.'],
            'which cards' => ['Exile any number of cards in a face-down pile.'],
            'what it enters with' => ['Look at the top seven cards of your library. You may put a creature card from among them onto the battlefield. If that card has mana value 3 or less, it enters with moonlight on it. Put the rest on the bottom of your library in a random order.'],
            'who shuffles' => ['You may shuffle target opponent.'],
            'which kind' => ["Exile all shiny cards from target player's graveyard."],
        ];
    }
}
