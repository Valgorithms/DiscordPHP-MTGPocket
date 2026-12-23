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
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Matches\MatchRecord;
use MTGPocket\Tutorial\PracticeBot;

/**
 * Two piles, who separates them and who chooses one, with the text of real cards.
 *
 * @covers \MTGPocket\Game\PilesText
 * @covers \MTGPocket\Game\Piles
 */
final class PilesTest extends CopyTestCase
{
    use TopOfLibrary;

    private const string FACT = 'Reveal the top five cards of your library. An opponent separates those cards into two piles. Put one pile into your hand and the other into your graveyard.';

    private const string AUGURY = 'Reveal the top five cards of your library and separate them into two piles. An opponent chooses one of those piles. Put that pile into your hand and the other into your graveyard.';

    private const string DOWN = 'Target opponent looks at the top four cards of your library and separates them into a face-down pile and a face-up pile. Put one pile into your hand and the other into your graveyard.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->emptyLibraries();
    }

    /** Who separates the cards, which go in the first pile, who chooses, and which pile. */
    private function piles(int $maker, array $first, int $chooser, string $pile): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['look', $maker], [$choice['type'], $choice['seat']]);
        $this->take(...$first);
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([$chooser, ['one', 'two']], [$choice['seat'], $choice['words'] ?? $choice['options'] ?? null]);
        $this->rejects(fn () => $this->game->chooseWord(1 - $chooser, $choice['id'], $pile));
        $this->rejects(fn () => $this->game->chooseWord($chooser, $choice['id'], 'three'));
        $this->game->chooseWord($chooser, $choice['id'], $pile);
        $this->settle();
    }

    public function testAnOpponentSeparatesAndYouChoose(): void
    {
        foreach (['one' => 'hand', 'two' => 'graveyard'] as $pile => $first) {
            $cards = $this->top('LCSBAL');
            $this->does(self::FACT);
            $this->piles(1, [$cards[0], $cards[3]], 0, $pile);
            $second = $first === 'hand' ? 'graveyard' : 'hand';
            $this->assertSame([$first, $second, $second, $first, $second, 'library'], $this->zones($cards));
            $this->assertNull($this->game->choiceAwaiting());
        }
    }

    public function testYouSeparateAndAnOpponentChooses(): void
    {
        $cards = $this->top('LCSBA');
        $this->does(self::AUGURY);
        $this->piles(0, [$cards[1]], 1, 'one');
        $this->assertSame(['graveyard', 'hand', 'graveyard', 'graveyard', 'graveyard'], $this->zones($cards));
    }

    public function testAPileMayBeEmpty(): void
    {
        $cards = $this->top('LC');
        $this->does(self::FACT);
        $this->piles(1, [], 0, 'one');
        $this->assertSame(['graveyard', 'graveyard'], $this->zones($cards));
        // Nothing to separate: nobody is asked.
        $this->does(self::FACT);
        $this->assertNull($this->game->choiceAwaiting());
    }

    /** What is in the face-down pile stays between those who saw it. */
    public function testAFaceDownPileIsNotNamed(): void
    {
        $cards = $this->top('LCSB');
        $names = [];
        foreach (['Ant', 'Bee', 'Cow', 'Dog'] as $i => $name) {
            $cards[3 - $i] = $this->bear(0, $name, zone: GameObject::LIBRARY);
            $names[$cards[3 - $i]] = $name;
        }
        $players = array_map(fn ($player) => ['id' => $player->id, 'name' => $player->name, 'deckId' => null, 'deckName' => 'Deck'], $this->game->players);
        $panel = fn (int $seat) => json_encode(MatchMessageBuilder::actions(new MatchRecord('m1', MatchRecord::PLAYING, $players, $this->game), $this->game->players[$seat]->id));
        $logged = count($this->game->log);
        $sorcery = $this->made(0, 'Sorcery', self::DOWN, [], GameObject::HAND);
        $this->game->cast(0, $sorcery, 0, ['p:1']);
        $this->settle();
        $this->assertSame(1, $this->game->choiceAwaiting()['seat']);
        $this->assertStringContainsString('Separate these into two piles', $panel(1));
        $this->assertStringContainsString('Bee', $panel(1));
        $this->assertStringNotContainsString('Bee', $panel(0));
        $this->take($cards[0]);
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['Dog', '3 cards face down'], [$this->game->pileSaid($choice['then'], 'one'), $this->game->pileSaid($choice['then'], 'two')]);
        foreach ([$panel(0), json_encode(array_slice($this->game->log, $logged))] as $said) {
            $this->assertStringContainsString('3 cards face down', $said);
            $this->assertStringContainsString('Dog', $said);
            $this->assertDoesNotMatchRegularExpression('/Ant|Bee|Cow/', $said);
        }
        $this->game->chooseWord(0, $choice['id'], 'two');
        $this->settle();
        $this->assertSame(['graveyard', 'hand', 'hand', 'hand'], $this->zones($cards));
    }

    public function testOneOfTheChosenPileAndTheOthersOnTheBottom(): void
    {
        $cards = $this->top('LCSBA');
        $this->does('Reveal the top five cards of your library and separate them into two piles. An opponent chooses one of those piles. Put a card from the chosen pile into your hand, then put all other cards revealed this way on the bottom of your library in any order.');
        $this->piles(0, [$cards[0], $cards[1]], 1, 'two');
        $this->assertSame([$cards[2], $cards[3], $cards[4]], array_values($this->game->choiceAwaiting()['eligible']));
        $this->take($cards[3]);
        $this->assertSame(['library', 'library', 'library', 'hand', 'library'], $this->zones($cards));
    }

    /** Liliana of the Veil: their permanents, separated by you, and they choose. */
    public function testAPlayerSacrificesAPile(): void
    {
        $text = 'Separate all permanents target player controls into two piles. That player sacrifices all permanents in the pile of their choice.';
        $theirs = [$this->bear(1), $this->bear(1), $this->made(1, 'Artifact')];
        $mine = $this->bear(0);
        $sorcery = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->game->cast(0, $sorcery, 0, ['p:1']);
        $this->settle();
        $this->piles(0, [$theirs[0], $theirs[2]], 1, 'one');
        $this->assertSame(['graveyard', 'battlefield', 'graveyard', 'battlefield'], $this->zones([...$theirs, $mine]));
        // Yourself: you do both.
        $sorcery = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->game->cast(0, $sorcery, 0, ['p:0']);
        $this->settle();
        $this->piles(0, [$mine], 0, 'two');
        $this->assertSame(['battlefield', 'battlefield'], $this->zones([$mine, $theirs[1]]));
    }

    /** Do or Die: nothing regenerates, and only creatures are separated. */
    public function testAPileIsDestroyed(): void
    {
        $theirs = [$this->bear(1), $this->bear(1, 'Rock', 'Indestructible'), $this->made(1, 'Artifact')];
        $sorcery = $this->made(0, 'Sorcery', "Separate all creatures target player controls into two piles. Destroy all creatures in the pile of that player's choice. They can't be regenerated.", [], GameObject::HAND);
        $this->game->cast(0, $sorcery, 0, ['p:1']);
        $this->settle();
        $this->assertSame([$theirs[0], $theirs[1]], $this->game->choiceAwaiting()['cards']);
        $this->piles(0, [$theirs[0], $theirs[1]], 1, 'one');
        $this->assertSame(['graveyard', 'battlefield', 'battlefield'], $this->zones($theirs));
    }

    public function testCreatureCardsOfAGraveyard(): void
    {
        $cards = [$this->bear(0, zone: 'graveyard'), $this->bear(0, zone: 'graveyard'), $this->made(0, 'Artifact', '', [], 'graveyard')];
        $this->does('Separate all creature cards in your graveyard into two piles. Exile the pile of an opponent\'s choice and return the other to the battlefield.');
        $this->piles(0, [$cards[0]], 1, 'one');
        $this->assertSame(['exile', 'battlefield', 'graveyard'], $this->zones($cards));
    }

    /** Boneyard Parley: cards from every graveyard, whoever owns them. */
    public function testTargetedCardsComeBackUnderYourControl(): void
    {
        $cards = [$this->bear(0, zone: 'graveyard'), $this->bear(1, zone: 'graveyard'), $this->bear(1, zone: 'graveyard'), $this->bear(1, zone: 'graveyard')];
        $sorcery = $this->made(0, 'Sorcery', "Exile up to five target creature cards from graveyards. An opponent separates those cards into two piles. Put all cards from the pile of your choice onto the battlefield under your control and the rest into their owners' graveyards.", [], GameObject::HAND);
        $this->game->cast(0, $sorcery, 0, ["o:{$cards[0]}", "o:{$cards[1]}", "o:{$cards[2]}", '-', '-']);
        $this->settle();
        $this->piles(1, [$cards[0], $cards[1]], 0, 'one');
        $this->assertSame(['battlefield', 'battlefield', 'graveyard', 'graveyard'], $this->zones($cards));
        $this->assertSame([0, 1, $cards[3]], [$this->game->objects[$cards[1]]->controller, $this->game->objects[$cards[2]]->owner, $this->game->players[1]->graveyard[0]]);
    }

    /** Intrude on the Mind: one token, with a counter for each card. */
    public function testATokenAsBigAsAPile(): void
    {
        $this->top('LCSBA');
        $cards = $this->library();
        $this->does('Reveal the top five cards of your library and separate them into two piles. An opponent chooses one of those piles. Put that pile into your hand and the other into your graveyard. Create a 0/0 colorless Thopter artifact creature token with flying, then put a +1/+1 counter on it for each card put into your graveyard this way.');
        $this->piles(0, [], 1, 'one');
        $this->assertSame([5, 1], [count($this->game->players[0]->graveyard) - 1, count($this->tokens(0))]);
        $this->assertSame(5, $this->game->power($this->tokens(0)[0]));
        $this->assertSame(array_fill(0, 5, 'graveyard'), $this->zones($cards));
    }

    /** Ghastly Conscription and Expose the Culprit: a pile that is shuffled and put down. */
    public function testAShuffledPileEntersFaceDown(): void
    {
        $cards = [$this->bear(1, 'Ant', zone: 'graveyard'), $this->bear(1, 'Bee', zone: 'graveyard'), $this->made(1, 'Artifact', '', [], 'graveyard')];
        $sorcery = $this->made(0, 'Sorcery', "Exile all creature cards from target player's graveyard in a face-down pile, shuffle that pile, then manifest those cards.", [], GameObject::HAND);
        $this->game->cast(0, $sorcery, 0, ['p:1']);
        $this->settle();
        $this->assertSame(['battlefield', 'battlefield', 'graveyard'], $this->zones($cards));
        foreach ([$cards[0], $cards[1]] as $id) {
            $this->assertSame([0, 1, 2], [$this->game->objects[$id]->controller, $this->game->objects[$id]->owner, $this->game->power($this->game->objects[$id])]);
            $this->assertSame('manifest', $this->game->objects[$id]->veil);
        }
        $this->assertCount(2, array_unique([$cards[0], $cards[1]]));
    }

    /** Jeskai Infiltrator: itself and a card nobody has seen. */
    public function testItselfAndTheTopCardEnterFaceDown(): void
    {
        $this->top('S');
        $card = $this->library()[0];
        $spy = $this->bear(0, 'Spy', 'When this creature enters, exile it and the top card of your library in a face-down pile, shuffle that pile, then manifest those cards.', [], 'Creature — Human', GameObject::HAND);
        $this->game->objects[$spy]->definition();
        $this->game->players[0]->pool = [];
        $this->does('You may put a creature card from your hand onto the battlefield.');
        $this->answerHand($spy);
        $this->assertSame(['battlefield', 'battlefield'], $this->zones([$spy, $card]));
        $this->assertSame([2, 2], [$this->game->power($this->game->objects[$spy]), $this->game->power($this->game->objects[$card])]);
    }

    private function answerHand(int $card): void
    {
        for ($i = 0; $i < 3 && ($choice = $this->game->choiceAwaiting()) !== null; $i++) {
            match ($choice['type']) {
                'look' => $this->take($card),
                'pick' => $this->answer($card),
                default => $this->fail("Asked for {$choice['type']}: ".json_encode(array_diff_key($choice, ['resume' => 1]))),
            };
        }
    }

    public function testThePracticeBotSeparatesAndChooses(): void
    {
        $cards = $this->top('LCSBA');
        $this->does(self::FACT);
        for ($i = 0; $i < 4 && ($choice = $this->game->choiceAwaiting()) !== null; $i++) {
            PracticeBot::act($this->game, $choice['seat']);
            $this->settle();
        }
        $this->assertNull($this->game->choiceAwaiting());
        $zones = array_unique($this->zones($cards));
        sort($zones);
        $this->assertSame(['graveyard', 'hand'], $zones);
    }

    /** @dataProvider broken */
    public function testASavedPileIsChecked(array $split): void
    {
        $cards = $this->top('LC');
        $this->does(self::FACT);
        $this->take($cards[0]);
        $saved = $this->game->toArray();
        $this->assertSame([[$cards[0]], [$cards[1]]], $saved['pendingChoice']['then']['acts'][0]['split']);
        $saved['pendingChoice']['then']['acts'][0]['split'] = $split;
        $this->expectException(GameException::class);
        $this->game::fromArray($saved);
    }

    public static function broken(): array
    {
        return ['one pile' => [[[]]], 'a card nobody has' => [[[987654], []]], 'no list' => [['one', 'two']]];
    }
}
