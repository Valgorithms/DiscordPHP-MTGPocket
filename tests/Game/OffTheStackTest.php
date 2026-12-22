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

use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;

/**
 * Spells taken from the stack without being countered, and cards put into a
 * library second or third from the top.
 *
 * @covers \MTGPocket\Game\OnStack
 * @covers \MTGPocket\Game\StackText
 */
final class OffTheStackTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->lands(0, 'Forest', 6);
        $this->lands(1, 'Island', 6);
    }

    /** Alice's {1}{G} sorcery, on the stack. */
    private function spell(string $text = 'You gain 5 life.', string $type = 'Sorcery', array $more = []): int
    {
        $spell = $this->made(0, $type, $text, $more + ['manaCost' => '{1}{G}', 'manaValue' => 2, 'colors' => ['G']], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $spell);

        return $spell;
    }

    /** Bob answers with a {U} instant. */
    private function answers(string $text, array $targets): int
    {
        $answer = $this->made(1, 'Instant', $text, ['manaCost' => '{U}'], GameObject::HAND);
        $this->assertSame([], $this->game->objects[$answer]->printed()->unsupported);
        $this->game->priority = 1;
        $this->game->cast(1, $answer, 0, $targets);

        return $answer;
    }

    private function top(): string
    {
        return 's:'.$this->game->stack[array_key_last($this->game->stack)]['id'];
    }

    private function bear(int $seat): int
    {
        return $this->made($seat, 'Creature — Bear', '', ['power' => '2', 'toughness' => '2', 'manaCost' => '{1}{G}']);
    }

    public function testASpellIsReturnedAndDoesNothing(): void
    {
        $spell = $this->spell("This spell can't be countered.\nYou gain 5 life.");
        $this->answers("Return target spell to its owner's hand.", [$this->top()]);
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($spell));
        $this->assertSame([20, []], [$this->life(0), $this->game->stack]);
    }

    public function testASpellIsExiled(): void
    {
        $spell = $this->spell();
        $this->answers('Exile target spell with mana value 2 or less.', [$this->top()]);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($spell));
        $this->assertSame(20, $this->life(0));
    }

    public function testASpellThatDoesNotFitIsNoTarget(): void
    {
        $this->spell();
        $this->expectException(GameException::class);
        $this->answers('Exile target spell with mana value 1 or less.', [$this->top()]);
    }

    public function testASpellOrACreature(): void
    {
        $text = "Return target spell or creature to its owner's hand.";
        $bear = $this->bear(0);
        $spell = $this->spell();
        $this->answers($text, [$this->top()]);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD], [$this->zone($spell), $this->zone($bear)]);

        $this->answers($text, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($bear));
        $land = $this->lands(0, 'Forest', 1)[0];
        $this->expectException(GameException::class);
        $this->answers($text, ["o:{$land}"]);
    }

    public function testWhatIsSaidOfBothHoldsForBoth(): void
    {
        $text = "Return target spell or nonland permanent an opponent controls to its owner's hand.";
        $theirs = $this->bear(0);
        $own = $this->bear(1);
        $this->spell();
        $options = $this->game->targetOptions(1, $this->game->objects[$this->made(1, 'Instant', $text, [], GameObject::HAND)]->printed()->effects[0]['target']);
        $this->assertContains($this->top(), $options);
        $this->assertContains("o:{$theirs}", $options);
        $this->assertNotContains("o:{$own}", $options);
        $this->assertCount(2, $options);
    }

    public function testSecondAndThirdFromTheTop(): void
    {
        foreach (['second' => 2, 'third' => 3] as $word => $nth) {
            $bear = $this->bear(0);
            $before = $this->game->players[0]->library;
            $this->answers("Put target creature into its owner's library {$word} from the top.", ["o:{$bear}"]);
            $this->settle();
            $library = $this->game->players[0]->library;
            $this->assertCount(count($before) + 1, $library);
            $this->assertSame($bear, $library[count($library) - $nth]);
            $this->assertSame($before, array_values(array_diff($library, [$bear])));
        }
    }

    public function testSecondFromTheTopOfAnEmptyLibraryIsTheTop(): void
    {
        $bear = $this->bear(0);
        $this->game->players[0]->library = [];
        $this->answers("Put target creature into its owner's library second from the top.", ["o:{$bear}"]);
        $this->settle();
        $this->assertSame([$bear], $this->game->players[0]->library);
    }

    public function testTheOwnerOfASpellChoosesTheEnd(): void
    {
        foreach (['top' => -1, 'bottom' => 0] as $end => $at) {
            $spell = $this->spell();
            $this->answers("Choose target spell or permanent that's red or green. Its owner puts it on their choice of the top or bottom of their library.", [$this->top()]);
            $this->settle();
            $choice = $this->game->choiceAwaiting();
            $this->assertSame([0, ['top', 'bottom']], [$choice['seat'], $choice['options']]);
            $this->assertSame(GameObject::STACK, $this->zone($spell));
            $this->game->chooseWord(0, $choice['id'], $end);
            $this->settle();
            $this->assertSame([$spell], array_slice($this->game->players[0]->library, $at, 1));
            $this->assertSame(20, $this->life(0));
        }
    }

    public function testSecondFromTheTopOrOnTheBottom(): void
    {
        $bear = $this->bear(0);
        $this->answers('The owner of target nonland permanent puts it into their library second from the top or on the bottom.', ["o:{$bear}"]);
        $this->settle();
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['second', 'bottom'], $choice['options']);
        $this->game->chooseWord(0, $choice['id'], 'second');
        $this->settle();
        $this->assertSame([$bear], array_slice($this->game->players[0]->library, -2, 1));
    }

    public function testDamageToWhoeverCastTheSpell(): void
    {
        $this->spell();
        $this->answers("CARDNAME deals damage to target spell's controller equal to that spell's mana value.", [$this->top()]);
        $this->resolveOne();
        $this->restore();
        $this->assertSame([18, 20], [$this->life(0), $this->life(1)]);
        $this->settle();
        $this->assertSame(23, $this->life(0), 'It was not countered.');
    }

    public function testACardIsDrawnOnlyForAPermanentOfYourOwn(): void
    {
        foreach ([0 => 0, 1 => 1] as $seat => $drawn) {
            $bear = $this->bear($seat);
            $before = count($this->game->players[1]->library);
            $this->answers("Return target nonland permanent to its owner's hand. If you controlled that permanent, draw a card.", ["o:{$bear}"]);
            $this->settle();
            $this->assertSame(GameObject::HAND, $this->zone($bear));
            $this->assertCount($before - $drawn, $this->game->players[1]->library);
        }
    }

    public function testTheControllerOfTheSpellThatTargetsIt(): void
    {
        $giant = $this->made(0, 'Creature — Giant', "Whenever CARDNAME becomes the target of a spell, CARDNAME deals 2 damage to that spell's controller.", ['power' => '4', 'toughness' => '3']);
        $this->answers('Target creature gains flying until end of turn.', ["o:{$giant}"]);
        $this->settle();
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)]);
    }

    public function testYouOrAPermanentYouControl(): void
    {
        $this->made(0, 'Creature — Shapeshifter', 'Whenever you or a permanent you control becomes the target of a spell or ability an opponent controls, you gain 1 life.', ['power' => '1', 'toughness' => '1']);
        $bear = $this->bear(0);
        $this->answers('Target creature gains flying until end of turn.', ["o:{$bear}"]);
        $this->settle();
        $this->assertSame(21, $this->life(0));
        $this->answers('CARDNAME deals 1 damage to target player.', ['p:0']);
        $this->settle();
        $this->assertSame(21, $this->life(0));
        $this->answers('Target creature gains flying until end of turn.', ['o:'.$this->bear(1)]);
        $this->settle();
        $this->assertSame(21, $this->life(0));
    }
}
