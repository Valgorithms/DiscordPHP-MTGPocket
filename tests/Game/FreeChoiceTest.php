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

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\OptionalChoices;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/**
 * `You may …` with nothing to pay: the player chooses as it resolves.
 *
 * @covers \MTGPocket\Game\TextParser
 * @covers \MTGPocket\Game\OptionalChoices
 */
final class FreeChoiceTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** A card made for a test, whose whole text must be read. */
    private function made(int $seat, string $type, string $text = '', array $more = [], string $zone = GameObject::BATTLEFIELD): int
    {
        static $made = 0;
        $card = $more + ['name' => 'Free Choice Fixture '.++$made, 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
        $this->assertSame([], (new CardDefinition($card))->unsupported, $text);

        return $this->game->addCard($seat, $card, $zone)->id;
    }

    private function inHand(string $type, string $text = '', array $more = []): int
    {
        return $this->made(0, $type, $text, $more, GameObject::HAND);
    }

    /** Resolves the stack, saving and loading before every step, until it is done or a player must choose. */
    private function settle(): void
    {
        for ($i = 0; $i < 12 && $this->game->stack !== [] && $this->game->choiceAwaiting() === null; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->restore();
    }

    /** Empties Alice's hand and graveyard, so what a cost takes is known. */
    private function bare(): void
    {
        foreach ([...$this->game->players[0]->hand, ...$this->game->players[0]->graveyard] as $id) {
            $this->game->objects[$id]->moveTo(GameObject::EXILE);
        }
        $this->game->players[0]->hand = $this->game->players[0]->graveyard = [];
    }

    /** Casts a free creature with a text, up to its choice. */
    private function enters(string $text, array $more = []): int
    {
        $id = $this->inHand('Creature — Bear', $text, $more);
        $this->game->cast(0, $id);
        $this->settle();

        return $id;
    }

    private function answer(string $option): void
    {
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    /** Chooses the targets, unless there was only one to choose. */
    private function aim(string ...$targets): void
    {
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, $targets);
        }
        $this->settle();
    }

    /** @dataProvider answers */
    public function testThePlayerChoosesAsItResolves(string $option, int $tokens): void
    {
        $before = count($this->game->permanents(0));
        $this->enters('When this creature enters, you may create a 1/1 green Squirrel creature token.');
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['optional_cost', 0, '', []], [$choice['type'], $choice['seat'], $choice['mana'], $choice['items']]);
        $this->assertSame(['Yes', 'No'], [OptionalChoices::text($choice, 'accept'), OptionalChoices::text($choice, 'decline')]);
        $this->assertStringEndsWith('**: You may create a 1/1 green Squirrel creature token.', OptionalChoices::text($choice, 'prompt'));
        $this->answer($option);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertCount($before + 1 + $tokens, $this->game->permanents(0));
    }

    public static function answers(): array
    {
        return ['accept' => ['accept', 1], 'decline' => ['decline', 0]];
    }

    public function testATargetIsChosenFirstAndMayStillBeSpared(): void
    {
        $theirs = $this->made(1, 'Creature');
        $text = 'When this creature enters, you may have target creature get -2/-2 until end of turn.';
        $this->enters($text, ['toughness' => '5']);
        $this->aim("o:{$theirs}");
        $spared = Game::fromArray($this->saved());
        $spared->chooseOptional(0, 'optional_cost', $spared->choiceAwaiting()['id'], 'decline');
        $this->assertSame(GameObject::BATTLEFIELD, $spared->objects[$theirs]->zone);
        $this->answer('accept');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($theirs));
    }

    public function testDestroyingWhatItTargetsIsAChoice(): void
    {
        $relic = $this->made(1, 'Artifact');
        $this->enters('When this creature enters, you may destroy target artifact.');
        $this->aim("o:{$relic}");
        $this->answer('decline');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($relic));
        $this->enters('When this creature enters, you may destroy target artifact.');
        $this->aim("o:{$relic}");
        $this->answer('accept');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($relic));
    }

    public function testItIsTheCreatureThatEntered(): void
    {
        $watcher = $this->made(0, 'Creature — Shaman', 'Whenever another creature you control enters, you may have it gain haste until end of turn.');
        $new = $this->enters('');
        $this->assertStringContainsString('it gain haste', $this->game->choiceAwaiting()['text']);
        $this->answer('accept');
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$new], 'haste'));
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$watcher], 'haste'));
        $other = $this->enters('');
        $this->answer('decline');
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$other], 'haste'));
    }

    public function testACreatureThatEntersItselfIsItAsWell(): void
    {
        $this->enters('When this creature enters, you may have it deal 2 damage to any target.');
        $this->aim('p:1');
        $this->answer('accept');
        $this->assertSame(18, $this->life(1));
    }

    public function testTheAmountIsCountedForTheChoice(): void
    {
        $this->made(0, 'Creature — Goblin');
        $this->made(0, 'Creature — Goblin');
        $this->enters('When this creature enters, you may have it deal X damage to any target, where X is the number of Goblins you control.');
        $this->aim('p:1');
        $this->answer('accept');
        $this->assertSame(18, $this->life(1));
    }

    public function testThatPlayerIsTheOneTheTriggerIsAbout(): void
    {
        $this->made(0, 'Enchantment', "At the beginning of each opponent's upkeep, if that player has no cards in hand, you may have that player lose 2 life.");
        foreach ($this->game->players[1]->hand as $id) {
            $this->game->objects[$id]->moveTo(GameObject::EXILE);
        }
        $this->game->players[1]->hand = [];
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->answer('accept');
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)]);
    }

    public function testUpToSoManyTargetsIsTheChoice(): void
    {
        [$one, $two] = [$this->made(1, 'Creature'), $this->made(1, 'Creature')];
        $this->enters("When this creature enters, you may return up to two target creatures to their owners' hands.");
        $this->aim("o:{$one}", '-');
        $this->assertNull($this->game->choiceAwaiting(), 'Not asked a second time.');
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD], [$this->zone($one), $this->zone($two)]);
    }

    public function testWhatIsExiledUntilItLeavesComesBackOnlyIfItWas(): void
    {
        $theirs = $this->made(1, 'Creature');
        $text = "When this creature enters, you may exile another target creature.\nWhen this creature leaves the battlefield, return the exiled card to the battlefield under its owner's control.";
        $hunter = $this->enters($text);
        $this->aim("o:{$theirs}");
        $this->answer('accept');
        $this->assertSame(GameObject::EXILE, $this->zone($theirs));
        $kill = $this->inHand('Instant', 'Destroy target creature.');
        $this->game->cast(0, $kill, 0, ["o:{$hunter}"]);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($theirs));

        $this->enters($text);
        $this->aim("o:{$theirs}");
        $this->answer('decline');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($theirs));
    }

    public function testThePracticeBotAnswers(): void
    {
        $this->enters('When this creature enters, you may have each opponent lose 2 life.');
        PracticeBot::act($this->game, 0);
        $this->settle();
        $this->assertSame([18, null], [$this->life(1), $this->game->choiceAwaiting()]);
    }

    /** @dataProvider unread */
    public function testWhatIsNotWhollyReadLeavesTheLineUnread(string $text): void
    {
        $card = new CardDefinition(['name' => 'Zorp', 'type' => 'Creature — Bear', 'text' => $text, 'manaCost' => '{2}', 'power' => '2', 'toughness' => '2']);
        $this->assertNotSame([], $card->unsupported, $text);
    }

    public static function unread(): array
    {
        return array_map(fn (string $text) => [$text], [
            'When Zorp enters, you may do a dance.',
            'When Zorp enters, you may have target creature do a dance.',
            // Two targets would each need their own.
            'When Zorp enters, you may tap target land and untap target creature.',
            // The Beast deals it, not Zorp.
            'Whenever a Beast you control enters, you may have it deal 4 damage to target opponent or planeswalker.',
            // Would happen to a target that was spared.
            'When Zorp enters, you may have target creature get +1/+1 until end of turn. It gains flying until end of turn.',
        ]);
    }
}
