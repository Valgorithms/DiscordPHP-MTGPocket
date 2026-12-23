<?php

declare(strict_types=1);

/*
 * This file is a part of the MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Tests\Game;

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What is done with the cards of a hand that is looked at or revealed, and
 * what is revealed from an opening hand.
 *
 * @covers \MTGPocket\Game\HandText
 * @covers \MTGPocket\Game\TopCards
 */
final class HandTextTest extends CopyTestCase
{
    /** The only cards in a player's hand: a creature, a land, an instant. */
    private function handy(int $seat = 1): array
    {
        foreach ($this->game->players[$seat]->hand as $id) {
            $this->game->objects[$id]->zone = GameObject::GONE;
        }
        $this->game->players[$seat]->hand = [];

        return [
            $this->made($seat, 'Creature — Elf', '', ['name' => 'Handy Elf', 'manaCost' => '{3}{G}', 'power' => '2', 'toughness' => '3'], GameObject::HAND),
            $this->made($seat, 'Land', '', ['name' => 'Handy Land'], GameObject::HAND),
            $this->made($seat, 'Instant', 'You gain 3 life.', ['name' => 'Handy Trick', 'manaCost' => '{0}'], GameObject::HAND),
        ];
    }

    private function take(int $seat, int ...$ids): void
    {
        $this->restore();
        $this->game->take($seat, $ids);
        $this->settle();
    }

    /** Casts a free spell at the opponent, and resolves it. */
    private function atThem(string $text): void
    {
        $this->game->cast(0, $this->made(0, 'Sorcery', $text, [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
    }

    private function where(array $ids): array
    {
        return array_map($this->zone(...), $ids);
    }

    private function handSize(int $seat): int
    {
        return count($this->game->players[$seat]->hand);
    }

    public function testExiledUntilThePermanentLeaves(): void
    {
        [$elf, $land, $trick] = $this->handy();
        $bat = $this->made(0, 'Creature — Bat', "When this creature enters, look at target opponent's hand. You may exile a nonland card from it until this creature leaves the battlefield.", ['manaCost' => '{0}', 'power' => '1', 'toughness' => '1'], GameObject::HAND);
        $this->game->cast(0, $bat);
        $this->settle();
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([0, true], [$choice['seat'], $choice['may']]);
        $this->assertEqualsCanonicalizing([$elf, $trick], $choice['eligible']);
        // Only the one who looks knows what is in it.
        $this->assertStringNotContainsString('Handy', implode(' ', $this->game->log));
        $this->rejects(fn () => $this->game->take(0, [$land]));
        $this->take(0, $elf);
        $this->assertSame([GameObject::EXILE, GameObject::HAND, GameObject::HAND], $this->where([$elf, $land, $trick]));

        $this->does('Destroy target creature.', [$bat]);
        $this->assertSame(GameObject::HAND, $this->zone($elf));
    }

    public function testNothingIsExiledUntilSomethingLeavesThatHasAlready(): void
    {
        [$elf] = $this->handy();
        $bat = $this->made(0, 'Creature — Bat', 'When this creature enters, target opponent reveals their hand. You choose a creature card from it. Exile that card until this creature leaves the battlefield.', ['manaCost' => '{0}', 'power' => '1', 'toughness' => '1'], GameObject::HAND);
        $kill = $this->made(1, 'Instant', 'Destroy target creature.', ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->cast(0, $bat);
        $this->game->pass(0);
        $this->game->pass(1);
        // Its ability is on the stack.
        $this->game->pass(0);
        $this->game->cast(1, $kill, 0, ["o:{$bat}"]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], $this->where([$bat, $elf]));
    }

    public function testTheOwnerExilesOrDiscardsAndDraws(): void
    {
        [$elf, $land, $trick] = $this->handy();
        $text = "Look at target player's hand. You may choose a nonland card from it. If you do, that player discards that card, then draws a card.";
        $this->atThem($text);
        $this->take(0, $trick);
        $this->assertSame([GameObject::GRAVEYARD, 3], [$this->zone($trick), $this->handSize(1)]);

        // Without a choice there is no card either.
        $this->atThem($text);
        $this->take(0);
        $this->assertSame([GameObject::HAND, 3], [$this->zone($elf), $this->handSize(1)]);

        $this->atThem("Look at target player's hand. You may choose a nonland card from it. If you do, that player reveals the chosen card, puts it on the bottom of their library, then draws a card.");
        $this->take(0, $elf);
        $this->assertSame($elf, $this->game->players[1]->library[0]);
        $this->assertSame(3, $this->handSize(1));
        $this->assertStringContainsString('Handy Elf', implode(' ', $this->game->log));
        $this->assertSame(GameObject::HAND, $this->zone($land));
    }

    public function testAPlayerRevealsSomeOfTheirCards(): void
    {
        [$elf, $land, $trick] = $this->handy();
        $this->atThem('Target player reveals two cards from their hand. You choose one of them. That player discards that card.');
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([1, 2, false], [$choice['seat'], $choice['take'], $choice['may']]);
        $prompt = new \ReflectionMethod(MatchMessageBuilder::class, 'topPrompt');
        $this->assertStringContainsString('From your hand, these are', $prompt->invoke(null, $this->game));
        $this->take(1, $elf, $land);
        $this->assertStringContainsString("From Bob's hand, these are", $prompt->invoke(null, $this->game));
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(0, $choice['seat']);
        $this->assertEqualsCanonicalizing([$elf, $land], $choice['cards']);
        $this->assertStringNotContainsString('Handy Trick', implode(' ', $this->game->log));
        $this->take(0, $land);
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD, GameObject::HAND], $this->where([$elf, $land, $trick]));

        // No more than there are.
        $this->atThem('Target player reveals X cards from their hand, where X is the number of cards in your graveyard. You choose one of them. That player discards that card.');
        $this->take(1, $elf);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], $this->where([$elf, $trick]));
    }

    public function testOneOfEachOfTwoKinds(): void
    {
        [$elf, $land, $trick] = $this->handy();
        $this->atThem('Target opponent reveals their hand. You choose from it a nonland card with mana value 3 or less and a card with mana value 4 or greater. That player discards those cards.');
        if ($this->game->choiceAwaiting() !== null) {
            $this->rejects(fn () => $this->game->take(0, [$elf, $land]));
            $this->take(0, $elf, $trick);
        }
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::GRAVEYARD], $this->where([$elf, $land, $trick]));
    }

    public function testFromAGraveyardOrHand(): void
    {
        [$elf] = $this->handy();
        $bolt = $this->made(1, 'Instant', 'You gain 5 life.', ['manaCost' => '{R}'], GameObject::GRAVEYARD);
        $this->atThem("Target opponent reveals their hand. You choose a nonland card from that player's graveyard or hand and exile it. You may cast that card for as long as it remains exiled, and you may spend mana as though it were mana of any color to cast that spell.");
        $this->assertContains($elf, $this->game->choiceAwaiting()['eligible']);
        $this->take(0, $bolt);
        $this->assertSame(GameObject::EXILE, $this->zone($bolt));
        $this->lands(0, 'Forest', 1);
        $life = $this->life(0);
        $play = array_values(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $bolt))[0];
        $this->game->cast(0, $bolt, 0, [], $play['how']);
        $this->settle();
        $this->assertSame($life + 5, $this->life(0));
    }

    public function testAllOfAKind(): void
    {
        [$elf, $land, $trick] = $this->handy();
        $this->atThem('Target player reveals their hand and discards all nonland cards.');
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::GRAVEYARD], $this->where([$elf, $land, $trick]));
    }

    public function testEachChoosesForTheOther(): void
    {
        $mine = $this->handy(0);
        $theirs = $this->handy();
        $this->atThem("Reveal your hand and discard a card of target opponent's choice. Then that player reveals their hand and discards a card of your choice.");
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(1, $choice['seat']);
        $this->assertEqualsCanonicalizing($mine, $choice['eligible']);
        $this->take(1, $mine[0]);
        $this->assertSame(0, $this->game->choiceAwaiting()['seat']);
        $this->take(0, $theirs[1]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($mine[0]), $this->zone($theirs[1])]);
    }

    public function testASpellIsCastFromTheirHand(): void
    {
        [$elf, , $trick] = $this->handy();
        $this->game->cast(0, $this->made(0, 'Sorcery', "Look at target player's hand. You may cast a spell from among those cards without paying its mana cost.", [], GameObject::HAND), 0, ['p:1']);
        $this->resolveOne();
        $this->restore();
        $ways = array_column($this->game->plays(0), 'how', 'id');
        $this->assertSame([true, true], [isset($ways[$elf]), isset($ways[$trick])]);
        $this->assertStringNotContainsString('Handy', implode(' ', $this->game->log));
        $this->game->cast(0, $trick, 0, [], $ways[$trick]);
        $this->assertNotContains($elf, array_column($this->game->plays(0), 'id'));
        $this->settle();
        $this->assertSame([23, GameObject::GRAVEYARD, GameObject::HAND], [$this->life(0), $this->zone($trick), $this->zone($elf)]);
        // Only for now.
        $this->assertNotContains($elf, array_column($this->game->plays(0), 'id'));
    }

    public function testOtherwiseIsUnderTheOppositeCondition(): void
    {
        $this->handy();
        $text = 'Choose target opponent. If they lost life this turn, they reveal their hand, you choose a nonland card from it, and they discard that card. Otherwise, they discard a card.';
        $this->atThem($text);
        $this->assertSame(['discard', 1], [$this->game->choiceAwaiting()['type'], $this->game->choiceAwaiting()['seat']]);
        $this->game->discard(1, [$this->game->players[1]->hand[1]]);
        $this->settle();
        $this->atThem('Target player loses 1 life.');
        $this->atThem($text);
        $this->assertSame(['look', 0], [$this->game->choiceAwaiting()['type'], $this->game->choiceAwaiting()['seat']]);
        $this->take(0, $this->game->choiceAwaiting()['eligible'][0]);
        $this->assertSame(1, $this->handSize(1));
    }

    public function testACostIsOnlyOfferedUnderItsCondition(): void
    {
        $this->handy(0);
        $text = 'You may reveal an Elf card from your hand. If you do or if you control an Elf, you gain 3 life.';
        $life = $this->life(0);
        $this->does($text);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame($life + 3, $this->life(0));
        $this->bear(0, 'Scout', '', [], 'Creature — Elf');
        $this->does($text);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame($life + 6, $this->life(0));
    }

    public function testANameOfACardTheyRevealed(): void
    {
        [, , $trick] = $this->handy();
        $judge = $this->made(0, 'Creature — Sphinx', "As this creature enters, each opponent reveals their hand. You choose the name of a nonland card revealed this way.\nYour opponents can't cast spells with the chosen name.", ['manaCost' => '{0}', 'power' => '5', 'toughness' => '5'], GameObject::HAND);
        $this->game->cast(0, $judge);
        $this->settle();
        $this->restore();
        $choice = $this->game->choiceAwaiting();
        $this->assertEqualsCanonicalizing(['Handy Elf', 'Handy Trick'], $choice['options']);
        $this->rejects(fn () => $this->game->chooseWord(0, $choice['id'], 'Lightning Bolt'));
        $this->game->chooseWord(0, $choice['id'], 'Handy Trick');
        $this->settle();
        $this->game->pass(0);
        $this->rejects(fn () => $this->game->cast(1, $trick));
    }

    public function testACardTypeAfterLookingAtAHand(): void
    {
        $this->handy();
        $this->game->cast(0, $this->made(0, 'Creature — Spider', "As this creature enters, look at an opponent's hand, then choose a card type other than creature.", ['manaCost' => '{0}', 'power' => '1', 'toughness' => '1'], GameObject::HAND));
        $this->settle();
        $this->restore();
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['Handy Elf', 'Handy Land', 'Handy Trick'], $choice['seen']);
        $this->assertNotContains('Creature', $choice['options']);
    }

    public function testRevealedFromAnOpeningHand(): void
    {
        $chancellor = 'You may reveal this card from your opening hand. If you do, at the beginning of the first upkeep, ';
        $read = self::reads($chancellor.'each opponent mills seven cards.', 'Creature — Giant');
        $this->assertSame([[], 'opening'], [$read->unsupported, $read->triggered[0]['event']]);
        foreach (['Scry 3 at the beginning of your first upkeep.', 'At the beginning of your first main phase of the game, add {G}.', 'When each opponent casts their first spell of the game, counter that spell unless that player pays {1}.'] as $does) {
            $this->assertSame([], self::reads('You may reveal this card from your opening hand. If you do, '.lcfirst($does), 'Creature — Giant')->unsupported, $does);
        }
        // Not something with a target, which would have to be chosen then.
        $this->assertNotSame([], self::reads($chancellor.'destroy target creature.', 'Creature — Giant')->unsupported);
    }

    /** A game that has not begun, with one card in a hand. */
    private function opening(int $seat, string $does): int
    {
        $deck = array_fill(0, 27, self::card('Forest'));
        for ($n = 0; $n === 0 || $this->game->startingPlayer !== 0; $n++) {
            $this->game = Game::start('opening', [['id' => '1', 'name' => 'Alice', 'cards' => $deck], ['id' => '2', 'name' => 'Bob', 'cards' => $deck]], "opening-{$n}");
        }
        foreach ($this->game->players as $player) {
            $player->hand = [];
        }
        $this->game->setAutoPass(0, false);
        $this->game->setAutoPass(1, false);
        $id = $this->made($seat, 'Creature — Giant', "You may reveal this card from your opening hand. If you do, {$does}", ['name' => 'Herald', 'manaCost' => '{7}', 'power' => '6', 'toughness' => '6'], GameObject::HAND);
        $this->game->keep(0);
        $this->game->keep(1);
        $this->assertStringNotContainsString('Herald', implode(' ', $this->game->log));
        $this->settle();
        $this->assertSame($seat, $this->game->choiceAwaiting()['seat']);

        return $id;
    }

    private function reveals(string $answer = 'accept'): void
    {
        $this->restore();
        $choice = $this->game->choiceAwaiting();
        $this->game->chooseOptional($choice['seat'], 'optional_cost', $choice['id'], $answer);
        $this->settle();
    }

    public function testAsTheFirstUpkeepBegins(): void
    {
        $id = $this->opening(1, 'at the beginning of the first upkeep, each opponent loses 3 life, then you gain life equal to the life lost this way.');
        $this->assertSame([1, Step::Upkeep], [$this->game->turn, $this->game->step]);
        $this->reveals();
        $this->assertSame([17, 23, GameObject::HAND], [$this->life(0), $this->life(1), $this->zone($id)]);

        $this->opening(0, 'at the beginning of the first upkeep, each opponent loses 3 life, then you gain life equal to the life lost this way.');
        $this->reveals('decline');
        $this->assertSame([20, 20], [$this->life(0), $this->life(1)]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testInYourOwnFirstUpkeep(): void
    {
        $this->opening(1, 'at the beginning of your first upkeep, you gain 2 life.');
        $this->reveals();
        $this->assertSame(20, $this->life(1));
        $this->passUntil(Step::Draw, 2);
        $this->assertSame(22, $this->life(1));
        $this->passUntil(Step::Draw, 4);
        $this->assertSame(22, $this->life(1));

        $this->opening(0, 'you gain 2 life at the beginning of your first upkeep.');
        $this->reveals();
        $this->assertSame(22, $this->life(0));
    }

    public function testTheFirstSpellOfAnOpponent(): void
    {
        $this->opening(1, 'when each opponent casts their first spell of the game, counter that spell unless that player pays {1}.');
        $this->reveals();
        $this->passUntil(Step::PrecombatMain, 1);
        foreach ([20, 23] as $life) {
            $this->game->cast(0, $this->made(0, 'Instant', 'You gain 3 life.', ['manaCost' => '{0}'], GameObject::HAND));
            $this->settle();
            $this->assertSame($life, $this->life(0));
        }
    }
}
