<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/**
 * Cards from outside the game, which are those of a side deck: Wishes, Lessons and companions.
 *
 * @covers \MTGPocket\Game\OutsideText
 * @covers \MTGPocket\Game\Outside
 */
final class OutsideTest extends CopyTestCase
{
    private const string LEARN = 'Learn.';

    private function outside(string $type, string $name, array $more = [], int $seat = 0, string $text = ''): int
    {
        return $this->made($seat, $type, $text, $more + ['name' => $name], GameObject::OUTSIDE);
    }

    /** @param int[] $ids What is found; none declines. */
    private function finds(array $ids): void
    {
        $this->assertSame('look', $this->game->decision(0));
        $this->restore();
        $this->game->take(0, $ids);
        $this->settle();
    }

    private function log(): string
    {
        return json_encode($this->game->log, JSON_THROW_ON_ERROR);
    }

    public function testAWishTakesOneCardOfItsKindFromTheSideDeck(): void
    {
        $sorcery = $this->outside('Sorcery', 'Beacon');
        $bear = $this->outside('Creature — Bear', 'Cub');
        $theirs = $this->outside('Sorcery', 'Foreign Beacon', seat: 1);
        $library = $this->game->players[0]->library;
        $wish = $this->does('You may reveal a sorcery card you own from outside the game and put it into your hand. Exile Burning Wish.', more: ['name' => 'Burning Wish']);
        $this->rejects(fn () => $this->game->take(0, [$bear]));
        $this->rejects(fn () => $this->game->take(0, [$theirs]));
        $this->rejects(fn () => $this->game->take(1, [$sorcery]));
        $this->finds([$sorcery]);
        $this->assertSame([GameObject::HAND, GameObject::OUTSIDE, GameObject::EXILE], [$this->zone($sorcery), $this->zone($bear), $this->zone($wish)]);
        $this->assertSame([[$bear], [$theirs]], [$this->game->players[0]->outside, $this->game->players[1]->outside]);
        $this->assertSame($library, $this->game->players[0]->library, 'The library is neither searched nor shuffled.');
    }

    public function testAWishMayBeDeclinedOrFindNothing(): void
    {
        $this->does('You may reveal a sorcery card you own from outside the game and put it into your hand.');
        $this->assertNull($this->game->choiceAwaiting(), 'There is nothing to choose.');
        $sorcery = $this->outside('Sorcery', 'Beacon');
        $this->does('You may reveal a sorcery card you own from outside the game and put it into your hand.');
        $this->finds([]);
        $this->assertSame(GameObject::OUTSIDE, $this->zone($sorcery));
    }

    public function testKarnAlsoTakesFaceUpCardsFromExile(): void
    {
        $outside = $this->outside('Artifact', 'Orb');
        $exiled = $this->made(0, 'Artifact', '', ['name' => 'Lens'], GameObject::EXILE);
        $down = $this->made(0, 'Artifact', '', ['name' => 'Hidden Lens'], GameObject::EXILE);
        $this->game->objects[$down]->exiledBy = 'face down';
        $theirs = $this->made(1, 'Artifact', '', ['name' => 'Foreign Lens'], GameObject::EXILE);
        $this->does('You may reveal an artifact card you own from outside the game or choose a face-up artifact card you own in exile. Put that card into your hand.');
        foreach ([$down, $theirs] as $not) {
            $this->rejects(fn () => $this->game->take(0, [$not]));
        }
        $this->rejects(fn () => $this->game->take(0, [$outside, $exiled]));
        $this->finds([$exiled]);
        $this->assertSame([GameObject::OUTSIDE, GameObject::HAND], [$this->zone($outside), $this->zone($exiled)]);
    }

    public function testCardsAreShuffledIntoTheLibrary(): void
    {
        $ids = array_map(fn (int $n) => $this->outside('Artifact', "Orb {$n}"), range(1, 5));
        $size = count($this->game->players[0]->library);
        $this->does('Shuffle up to four cards you own from outside the game into your library.');
        $this->rejects(fn () => $this->game->take(0, $ids));
        $this->finds(array_slice($ids, 0, 4));
        $this->assertCount($size + 4, $this->game->players[0]->library);
        $this->assertSame([$ids[4]], $this->game->players[0]->outside);
    }

    public function testACardGoesOnTopOfTheLibrary(): void
    {
        $orb = $this->outside('Artifact', 'Orb');
        $library = $this->game->players[0]->library;
        $this->does('You may put a card you own from outside the game on top of your library.');
        $this->finds([$orb]);
        $this->assertSame([...$library, $orb], $this->game->players[0]->library);
    }

    /** What is found in a graveyard leaves it. */
    public function testAGraveyardCardGoesOnTopOfTheLibrary(): void
    {
        $orb = $this->made(0, 'Artifact', '', ['name' => 'Orb'], GameObject::GRAVEYARD);
        $this->does('Search your library and/or graveyard for an artifact card and reveal it. Shuffle and put that card on top of your library.');
        $this->finds([$orb]);
        $library = $this->game->players[0]->library;
        $this->assertSame([GameObject::LIBRARY, $orb, []], [$this->zone($orb), end($library), array_intersect($this->game->players[0]->graveyard, [$orb])]);
    }

    public function testALibraryAndTheSideDeckAreSearchedTogether(): void
    {
        $orb = $this->outside('Artifact', 'Orb');
        $lens = $this->made(0, 'Artifact', '', ['name' => 'Lens'], GameObject::LIBRARY);
        $this->does('Search your library and/or outside the game for an artifact card you own, reveal it, and put it into your hand. If you search your library this way, shuffle.');
        $this->assertEqualsCanonicalizing([$orb, $lens], $this->game->choiceAwaiting()['cards']);
        $this->finds([$orb]);
        $this->assertSame([GameObject::HAND, GameObject::LIBRARY], [$this->zone($orb), $this->zone($lens)]);
    }

    public function testWishLetsOneCardBePlayedThisTurn(): void
    {
        $orb = $this->outside('Artifact', 'Orb');
        $land = $this->outside('Basic Land — Forest', 'Forest');
        $this->does('You may play a card you own from outside the game this turn.', more: ['name' => 'Wish']);
        $this->restore();
        $plays = array_column($this->game->plays(0), 'id');
        $this->assertContains($orb, $plays);
        $this->assertContains($land, $plays);
        $this->assertStringNotContainsString('Orb', $this->log(), 'The side deck is nobody else\'s business.');
        $how = array_column($this->game->plays(0), 'how', 'id')[$orb];
        $this->game->cast(0, $orb, 0, [], Game::castOptions($how));
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($orb));
        $this->assertNotContains($land, array_column($this->game->plays(0), 'id'), 'Only one.');
    }

    public function testWishIsOverWithTheTurn(): void
    {
        $orb = $this->outside('Instant', 'Spark', text: 'You gain 1 life.');
        $this->does('You may play a card you own from outside the game this turn.');
        $this->assertContains($orb, array_column($this->game->plays(0), 'id'));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->restore();
        $this->assertNotContains($orb, array_column($this->game->plays(0), 'id'));
    }

    public function testTheHolodeckPlaysOnePermanentCardEachOfYourTurns(): void
    {
        $orb = $this->outside('Artifact', 'Orb');
        $spark = $this->outside('Sorcery', 'Spark');
        $lens = $this->made(0, 'Artifact', '', ['name' => 'Lens'], GameObject::GRAVEYARD);
        $this->made(0, 'Artifact', 'Once during each of your turns, you may play a permanent card you own from outside the game or from your graveyard.');
        $plays = array_column($this->game->plays(0), 'how', 'id');
        $this->assertSame([true, true, false], [isset($plays[$orb]), isset($plays[$lens]), isset($plays[$spark])]);
        $this->game->cast(0, $orb, 0, [], Game::castOptions($plays[$orb]));
        $this->settle();
        $this->assertNotContains($lens, array_column($this->game->plays(0), 'id'));
    }

    public function testSpawnsireCastsAnyNumberOfEldraziForFree(): void
    {
        $one = $this->outside('Creature — Eldrazi', 'Titan', ['manaCost' => '{10}']);
        $two = $this->outside('Creature — Eldrazi', 'Drone', ['manaCost' => '{4}']);
        $bear = $this->outside('Creature — Bear', 'Cub');
        $this->game->cast(0, $this->made(0, 'Sorcery', 'Cast any number of Eldrazi spells from among cards you own outside the game without paying their mana costs.', [], GameObject::HAND));
        $this->resolveOne();
        $this->restore();
        foreach ([$one, $two] as $id) {
            $plays = array_column($this->game->plays(0), 'how', 'id');
            $this->assertArrayNotHasKey($bear, $plays);
            $this->game->cast(0, $id, 0, [], Game::castOptions($plays[$id]));
            $this->restore();
        }
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::OUTSIDE], [$this->zone($one), $this->zone($two), $this->zone($bear)]);
    }

    public function testLearnTakesALesson(): void
    {
        $lesson = $this->outside('Sorcery — Lesson', 'Environmental Studies');
        $other = $this->outside('Sorcery', 'Homework');
        $this->does(self::LEARN);
        $this->rejects(fn () => $this->game->take(0, [$other]));
        $this->finds([$lesson]);
        $this->assertSame(GameObject::HAND, $this->zone($lesson));
        $this->assertNull($this->game->choiceAwaiting(), 'The other half is not done as well.');
    }

    public function testLearnDiscardsAndDrawsWithoutALesson(): void
    {
        foreach ([false, true] as $declines) {
            $card = $this->made(0, 'Artifact', '', [], GameObject::HAND);
            $lesson = $declines ? $this->outside('Sorcery — Lesson', 'Environmental Studies') : null;
            $this->does(self::LEARN);
            if ($lesson !== null) {
                $this->finds([]);
            }
            $hand = count($this->game->players[0]->hand);
            $this->assertSame('discard', $this->game->decision(0));
            $this->game->discard(0, [$card]);
            $this->settle();
            $this->assertSame([GameObject::GRAVEYARD, $hand], [$this->zone($card), count($this->game->players[0]->hand)]);
        }
        $this->assertStringNotContainsString('searches their library', $this->log());
    }

    public function testDevelopmentAsksTheOpponentThreeTimes(): void
    {
        $this->does('Create a 3/1 red Elemental creature token unless any opponent has you draw a card. Repeat this process two more times.');
        foreach (['accept', 'decline', 'accept'] as $answer) {
            $choice = $this->game->choiceAwaiting();
            $this->assertSame(1, $choice['seat']);
            $this->game->chooseOptional(1, 'optional_cost', $choice['id'], $answer);
            $this->restore();
        }
        $this->assertSame([2, 0, 1], [count($this->game->players[0]->hand), count($this->game->players[1]->hand), count($this->tokens(0))]);
    }

    public function testYorionReturnsWhatYouOwnAndControl(): void
    {
        $own = $this->bear(0, 'Own');
        $stolen = $this->bear(1, 'Stolen');
        $this->game->objects[$stolen]->controller = 0;
        $this->does('When CARDNAME enters, exile any number of other nonland permanents you own and control. Return those cards to the battlefield at the beginning of the next end step.', type: 'Creature — Bird');
        $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $stolen));
        $this->answer($own);
        $this->assertSame(GameObject::EXILE, $this->zone($own));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($own), $this->zone($stolen)]);
    }

    /**
     * @param array[] $deck More cards of Alice's deck, besides 60 Forests.
     * @param array[] $side
     */
    private function starts(array $deck, array $side, int $forests = 60): Game
    {
        $forest = self::card('Forest');
        for ($n = 0; ; $n++) {
            $game = Game::start('game-2', [
                ['id' => '1', 'name' => 'Alice', 'cards' => [...array_fill(0, $forests, $forest), ...$deck], 'side' => $side, 'deckMin' => 60],
                ['id' => '2', 'name' => 'Bob', 'cards' => array_fill(0, 60, $forest)],
            ], "companion-{$n}");
            if ($game->startingPlayer === 0) {
                return $game;
            }
        }
    }

    private static function data(string $name, string $type, string $cost, string $text = ''): array
    {
        return ['name' => $name, 'type' => $type, 'manaCost' => $cost, 'text' => $text] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
    }

    private static function companion(string $asks): array
    {
        return self::data('Buddy', 'Legendary Creature — Cat', '{3}', "Companion — {$asks} (If this card is your chosen companion, you may put it into your hand from outside the game for {3} as a sorcery.)");
    }

    /** @return iterable<string, array{0: string, 1: array[], 2: array[]}> What fits, and one that doesn't. */
    public function companions(): iterable
    {
        $bear = fn (string $cost, string $type = 'Creature — Bear', string $text = '', string $name = 'Cub') => self::data($name, $type, $cost, $text);
        yield 'Lurrus' => ['Each permanent card in your starting deck has mana value 2 or less.', [$bear('{1}{G}'), $bear('{5}', 'Sorcery')], $bear('{3}')];
        yield 'Keruga' => ['Your starting deck contains only cards with mana value 3 or greater and land cards.', [$bear('{3}')], $bear('{2}')];
        yield 'Gyruda' => ['Your starting deck contains only cards with even mana values.', [$bear('{2}'), $bear('{0}')], $bear('{3}')];
        yield 'Obosh' => ['Your starting deck contains only cards with odd mana values and land cards.', [$bear('{3}')], $bear('{2}')];
        yield 'Lutri' => ['Each nonland card in your starting deck has a different name.', [$bear('{2}'), $bear('{2}', name: 'Kit')], $bear('{3}')];
        yield 'Umori' => ['Each nonland card in your starting deck shares a card type.', [$bear('{2}'), $bear('{2}', 'Artifact Creature — Golem')], $bear('{2}', 'Artifact')];
        yield 'Kaheera' => ['Each creature card in your starting deck is a Cat, Elemental, Nightmare, Dinosaur, or Beast card.', [$bear('{2}', 'Creature — Cat'), $bear('{2}', 'Artifact'), $bear('{2}', 'Creature — Shapeshifter', 'Changeling')], $bear('{2}')];
        yield 'Zirda' => ['Each permanent card in your starting deck has an activated ability.', [$bear('{2}', text: '{T}: You gain 1 life.'), $bear('{2}', 'Artifact — Equipment', 'Equip {2}'), $bear('{2}', 'Artifact', '{T}: Add {C}.'), $bear('{2}', 'Sorcery')], $bear('{2}', text: 'When CARDNAME enters, you gain 1 life.')];
        yield 'Jegantha' => ['No card in your starting deck has more than one of the same mana symbol in its mana cost.', [$bear('{2}{G}{U}'), $bear('{G/U}{G}')], $bear('{G}{G}')];
    }

    /**
     * @dataProvider companions
     *
     * @param array[] $fits
     */
    public function testACompanionAsksSomethingOfTheDeck(string $asks, array $fits, array $not): void
    {
        $this->assertCount(1, $this->starts($fits, [self::companion($asks)])->companions(0));
        $this->assertSame([], $this->starts([...$fits, $not], [self::companion($asks)])->companions(0));
    }

    public function testYorionAsksForTwentyCardsMore(): void
    {
        $asks = 'Your starting deck contains at least twenty cards more than the minimum deck size.';
        $this->assertSame([], $this->starts([], [self::companion($asks)], 79)->companions(0));
        $this->assertCount(1, $this->starts([], [self::companion($asks)], 80)->companions(0));
    }

    public function testACompanionIsRevealedAndTakenOnceForThree(): void
    {
        $asks = 'Your starting deck contains only cards with even mana values.';
        $this->game = $this->starts([], [self::companion($asks), self::data('Orb', 'Artifact', '{1}')]);
        [$buddy, $orb] = $this->game->players[0]->outside;
        $this->assertSame([$buddy], $this->game->companions(0));
        $this->rejects(fn () => $this->game->revealCompanion(0, $orb));
        $this->rejects(fn () => $this->game->revealCompanion(1, $buddy));
        $this->restore();
        $this->game->revealCompanion(0, $buddy);
        $this->rejects(fn () => $this->game->revealCompanion(0, $buddy));
        $this->restore();
        $this->game->setAutoPass(0, false);
        $this->game->setAutoPass(1, false);
        $this->game->keep(0);
        $this->game->keep(1);
        $this->passUntil(Step::PrecombatMain);
        $this->rejects(fn () => $this->game->takeCompanion(0, $buddy));
        $lands = $this->lands(0, 'Forest', 3);
        $this->restore();
        $this->assertContains(['id' => $buddy, 'how' => 'companion'], $this->game->plays(0));
        $untouched = $this->saved();
        foreach (array_filter($this->game->players[0]->hand, fn (int $id) => $this->game->objects[$id]->printed()->isLand()) as $n => $land) {
            if ($n === array_key_first($this->game->players[0]->hand)) {
                $this->game->playLand(0, $land);
            }
        }
        PracticeBot::act($this->game, 0);
        $this->assertSame(GameObject::HAND, $this->zone($buddy), 'The practice bot takes it when it has nothing to cast.');
        $this->game = Game::fromArray($untouched);
        $this->rejects(fn () => $this->game->takeCompanion(0, $orb));
        $this->game->takeCompanion(0, $buddy);
        $this->restore();
        $this->assertSame([GameObject::HAND, []], [$this->zone($buddy), $this->game->stack]);
        $this->assertTrue($this->game->objects[$lands[2]]->tapped);
        $this->assertNull($this->game->players[0]->companion);
    }

    public function testACompanionWaitsForASorcerysTime(): void
    {
        $this->game = $this->starts([], [self::companion('Your starting deck contains only cards with even mana values.')]);
        $buddy = $this->game->players[0]->outside[0];
        PracticeBot::act($this->game, 0);
        $this->assertSame($buddy, $this->game->players[0]->companion, 'The practice bot reveals it.');
        $this->game->setAutoPass(0, false);
        $this->game->setAutoPass(1, false);
        $this->game->keep(0);
        $this->game->keep(1);
        $this->lands(0, 'Forest', 3);
        foreach ([[Step::Upkeep, false], [Step::PrecombatMain, true], [Step::End, false]] as [$step, $may]) {
            $this->passUntil($step);
            $this->assertSame($may, in_array($buddy, array_column($this->game->plays(0), 'id'), true), $step->name);
        }
    }

    public function testACompanionThatIsNotRevealedStaysOutside(): void
    {
        $this->game = $this->starts([], [self::companion('Your starting deck contains only cards with even mana values.')]);
        $buddy = $this->game->players[0]->outside[0];
        $this->game->keep(0);
        $this->assertSame([], $this->game->companions(0));
        $this->rejects(fn () => $this->game->revealCompanion(0, $buddy));
    }
}
