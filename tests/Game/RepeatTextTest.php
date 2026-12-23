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

use MTGPocket\Game\GameObject;
use MTGPocket\Tutorial\PracticeBot;

/** Processes that are repeated, and what they did each time and in all; see {@see \MTGPocket\Game\RepeatText}. */
final class RepeatTextTest extends CopyTestCase
{
    use TopOfLibrary;

    protected function setUp(): void
    {
        parent::setUp();
        $this->emptyLibraries();
    }

    private function says(string $answer, int $seat = 0): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame($seat, $choice['seat']);
        $this->game->chooseOptional($seat, $choice['type'], $choice['id'], $answer);
        $this->settle();
    }

    private function forests(int $seat, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->made($seat, 'Basic Land — Forest', '{T}: Add {G}.');
        }
    }

    /** A free sorcery that targets the opponent. */
    private function onOpponent(string $text): void
    {
        $this->game->cast(0, $this->made(0, 'Sorcery', $text, [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
    }

    public function testWhateverIsRepeatedIsReadWithWhenAndHowOften(): void
    {
        foreach ([
            'Draw a card. Repeat this process once.' => ['type' => 'repeat', 'again' => 1, 'you' => true],
            'Draw a card. Then repeat this process X more times.' => ['type' => 'repeat', 'again' => 'X', 'you' => true],
            'Repeat the following process X times. Draw a card.' => ['type' => 'repeat', 'inAll' => 'X', 'you' => true],
            'Mill a card. If a land card was milled this way, repeat this process.' => ['type' => 'repeat', 'you' => true, 'ifCondition' => 'counts 1 did milled {land}'],
        ] as $text => $effect) {
            $card = self::reads($text);
            $this->assertSame([], $card->unsupported, $text);
            $this->assertEquals($effect, $card->effects[1], $text);
        }
        foreach ([
            'Draw a card. Repeat this process until you are happy.',
            'Draw a card. Repeat this process except that you can\'t draw a card.',
            'Draw a card. Then repeat this process for an enchantment.',
            'Repeat the following process for each opponent in turn order. Draw a card.',
        ] as $text) {
            $this->assertNotSame([], self::reads($text)->unsupported, $text);
        }
    }

    public function testAProcessGoesOnWhileItsConditionHoldsThatTime(): void
    {
        $ids = $this->top('LLCLL');
        $this->does('Mill a card. If a land card was milled this way, you gain 2 life and repeat this process. Then you draw a card.');

        // The third was no land, whatever was milled before it; the draw comes once, at the end.
        $this->assertSame(['graveyard', 'graveyard', 'graveyard', 'hand', 'library'], $this->zones($ids));
        $this->assertSame(24, $this->life(0));
    }

    public function testWhatFollowsTheProcessCountsAllOfIt(): void
    {
        $ids = $this->top('BLBLCB');
        $this->does('Exile cards from the top of your library until you exile a nonland card, then put that card into your hand. If the card\'s mana value is 4 or greater, repeat this process. CARDNAME deals 1 damage to you for each card put into your hand this way.');

        $this->assertSame(['hand', 'exile', 'hand', 'exile', 'hand', 'library'], $this->zones($ids));
        $this->assertSame(17, $this->life(0));
    }

    public function testWhatFollowsACardThatFitsIsDoneInAnyCase(): void
    {
        $this->top('LC');
        $this->does('Reveal the top card of your library. If it\'s a creature card, draw a card. You lose 1 life.');
        $this->assertSame(19, $this->life(0));
        $this->assertCount(2, $this->game->players[0]->library);
    }

    public function testTokensAreMadeForEachCardOfEveryTime(): void
    {
        $ids = $this->top('CLCCCLC');
        $one = 'Exile the top card of your library.';
        $this->does("{$one} {$one} {$one} If the last card exiled isn't a land card, repeat this process. Create a 1/1 red Warrior creature token for each nonland card exiled this way.");

        $this->assertSame([...array_fill(0, 6, 'exile'), 'library'], $this->zones($ids));
        $this->assertCount(4, $this->tokens(0));
    }

    public function testANumberOfTimesMoreIsNotAskedAgain(): void
    {
        $ids = $this->top('CCCCC');
        $this->does('Draw a card. Repeat this process two more times.');
        $this->assertSame(['hand', 'hand', 'hand', 'library', 'library'], $this->zones($ids));
    }

    public function testTimesInAllMayBeNone(): void
    {
        $this->bear(1);
        $each = 'Repeat the following process X times. Each opponent loses 3 life unless that player sacrifices a nonland permanent of their choice or discards a card.';
        $mana = ['manaCost' => '{X}'];
        $this->does($each, [], 0, $mana);
        $this->assertSame(20, $this->life(1));

        $this->forests(0, 2);
        $this->does($each, [], 2, $mana);
        // Both times the opponent is asked anew.
        $this->says('decline', 1);
        $this->assertSame(17, $this->life(1));
        $this->says('decline', 1);
        $this->assertSame(14, $this->life(1));
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testATargetStaysTheSame(): void
    {
        $this->bear(1);
        $this->onOpponent("Target opponent loses 5 life unless that player discards two cards or sacrifices a creature or planeswalker of their choice. Repeat this process once.");
        $this->says('decline', 1);
        $this->says('decline', 1);

        $this->assertSame([20, 10], [$this->life(0), $this->life(1)]);
    }

    public function testWhoeverMayRepeatItIsAskedAfterEachTime(): void
    {
        $ids = $this->top('BCLB');
        $this->does('Reveal the top card of your library and put that card into your hand. You lose life equal to its mana value. You may repeat this process any number of times.');
        $this->assertSame(15, $this->life(0));
        $this->says('accept');
        $this->assertSame(13, $this->life(0));
        $this->says('decline');

        $this->assertSame(['hand', 'hand', 'library', 'library'], $this->zones($ids));
        $this->assertSame(13, $this->life(0));
    }

    public function testThePracticeBotDoesNotGoOnForever(): void
    {
        $this->top('CC');
        $this->does('Reveal the top card of your library and put that card into your hand. You lose life equal to its mana value. You may repeat this process any number of times.');
        $this->assertTrue(PracticeBot::act($this->game, 0));

        $this->assertSame(18, $this->life(0));
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testALandPutOntoTheBattlefieldLetsItGoOn(): void
    {
        $this->top('CCC');
        $hand = array_map(fn () => $this->made(0, 'Basic Land — Forest', '', [], GameObject::HAND), [1, 2]);
        $this->does('When CARDNAME enters, you may put a land card from your hand onto the battlefield tapped. If you do, draw a card and repeat this process.', [], 0, ['power' => '1', 'toughness' => '1'], 'Creature — Plant');
        $before = count($this->game->players[0]->library);
        $this->answer($hand[0]);
        $this->answer($hand[1]);

        $this->assertSame(['battlefield', 'battlefield'], $this->zones($hand));
        $this->assertSame($before - 2, count($this->game->players[0]->library));
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer(null);
        }
        $this->assertSame($before - 2, count($this->game->players[0]->library));
    }

    public function testTheOneThatIsRepeatedOnceAsksItsConditionAgain(): void
    {
        $this->forests(1, 1);
        $ids = $this->top('LLL');
        $this->does('If an opponent controls more lands than you, you may search your library for a Forest card and put it onto the battlefield tapped. Then if an opponent controls more lands than you, repeat this process once. If you search your library this way, shuffle.');
        for ($i = 0; $i < 4 && $this->game->choiceAwaiting() !== null; $i++) {
            PracticeBot::act($this->game, 0);
            $this->settle();
        }

        // With one land each, there is nothing to catch up with.
        $this->assertSame(1, count(array_keys($this->zones($ids), 'battlefield', true)));
    }

    public function testCardsThatShareSomethingAreAskedTogether(): void
    {
        // Two that are green, then a green one and an artifact.
        $green = ['colors' => ['G']];
        $ids = array_reverse(array_map(fn (array $card) => $this->made(1, $card[0], '', $card[1], GameObject::LIBRARY), [
            ['Artifact', []], ['Artifact', []], ['Creature — Elf', $green], ['Instant', $green], ['Creature — Elf', $green],
        ]));
        $this->onOpponent('Target opponent mills two cards. If two nonland cards that share a color were milled this way, repeat this process.');

        $this->assertSame(['graveyard', 'graveyard', 'graveyard', 'graveyard', 'library'], $this->zones($ids));
    }

    public function testCardsOfOneNameAreAskedTogether(): void
    {
        $ids = array_reverse(array_map(fn (string $name) => $this->made(1, 'Sorcery', '', ['name' => $name], GameObject::LIBRARY), ['Ash', 'Oak', 'Elm', 'Oak', 'Oak', 'Fir']));
        $this->onOpponent('Target opponent exiles the top two cards of their library. If two or more of those cards have the same name, repeat this process.');
        $this->assertSame(['exile', 'exile', 'library', 'library', 'library', 'library'], $this->zones($ids));

        $this->onOpponent('Target opponent exiles the top three cards of their library. If two or more of those cards have the same name, repeat this process.');
        $this->assertSame(array_fill(0, 6, 'exile'), $this->zones($ids));
    }

    public function testTheSameForOtherThings(): void
    {
        $this->top('CCCC');
        $aura = $this->made(1, 'Enchantment');
        $this->onOpponent('Target opponent sacrifices a creature of their choice. If they can\'t, they lose 2 life and you draw a card. Then repeat this process for an enchantment and a planeswalker.');

        $this->assertSame('graveyard', $this->zone($aura));
        $this->assertSame(16, $this->life(1));
        $this->assertCount(2, $this->game->players[0]->library);

        $texts = self::reads('Search your library for an instant card with mana value 3, reveal it, and put it into your hand. Then repeat this process for instant cards with mana values 2 and 1. Then shuffle.');
        $this->assertSame([], $texts->unsupported);
        $this->assertSame(['instant&mv_ge_3&mv_le_3', 'instant&mv_ge_2&mv_le_2', 'instant&mv_ge_1&mv_le_1'], array_column(array_merge(...array_column($texts->effects, 'slots')), 'filter'));
    }

    public function testAPermanentAtRandomIsNotChosen(): void
    {
        $this->forests(1, 1);
        $bears = [$this->bear(1), $this->bear(1, 'Cub')];
        $this->onOpponent('Target opponent chooses a permanent they control at random and sacrifices it. If a nonland permanent is sacrificed this way, repeat this process.');

        // It goes on until the land is gone.
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([], array_filter($this->game->permanents(1), fn (GameObject $o) => $o->definition()->isLand()));
        $this->assertLessThanOrEqual(2, count($this->game->permanents(1)));
        $this->assertCount(2, $bears);
    }

    public function testSeveralGoToExileAndComeBack(): void
    {
        $bears = [$this->bear(0), $this->bear(0, 'Cub')];
        $before = array_map(fn (int $id) => $this->game->objects[$id]->incarnation, $bears);
        $this->does("Exile up to two target creatures you control, then return them to the battlefield under their owner's control.", $bears);
        $this->assertSame(['battlefield', 'battlefield'], $this->zones($bears));
        foreach ($bears as $i => $id) {
            $this->assertGreaterThan($before[$i], $this->game->objects[$id]->incarnation);
        }

        $this->does("Exile target artifact or creature, then return it to the battlefield under its owner's control with a +1/+1 counter on it.", [$bears[0]]);
        $this->assertSame([1, 0], array_map(fn (int $id) => $this->game->objects[$id]->counter('+1/+1'), $bears));
    }

    public function testItComesBackAsAnEnchantmentAndNothingElse(): void
    {
        $id = $this->bear(0, 'Glimmer', "When CARDNAME dies, if it was a creature, return it to the battlefield under its owner's control. It's an enchantment.", [], 'Enchantment Creature — Glimmer');
        $this->does('Destroy target creature.', [$id]);

        $this->assertSame('battlefield', $this->zone($id));
        $this->assertFalse($this->game->isCreature($this->game->objects[$id]));
        $this->assertTrue($this->game->objects[$id]->definition()->is('Enchantment'));
    }
}
