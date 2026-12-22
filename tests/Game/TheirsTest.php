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
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What is done to all of what a chosen player controls, and what doesn't untap.
 *
 * @covers \MTGPocket\Game\GroupText
 * @covers \MTGPocket\Game\UntapText
 */
final class TheirsTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function does(string $text, array $targets = [], string $type = 'Instant'): void
    {
        $this->casts($text, $targets, $type);
        $this->settle();
    }

    private function casts(string $text, array $targets = [], string $type = 'Instant'): void
    {
        $id = $this->made(0, $type, $text, [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $id, 0, $targets);
    }

    /** A creature for each player. */
    private function creatures(int $toughness = 3): array
    {
        return array_map(fn (int $seat) => $this->made($seat, 'Creature — Bear', '', ['power' => '2', 'toughness' => (string) $toughness]), [0, 1]);
    }

    /** @return bool[] Whether each of these is tapped. */
    private function tapped(array $ids): array
    {
        return array_map(fn (int $id) => $this->game->objects[$id]->tapped, $ids);
    }

    /** Until a player's next turn, with everything tapped as it begins. */
    private function untapStepOf(int $seat, array $ids): void
    {
        do {
            $this->passUntil(Step::End, $this->game->turn);
            foreach ($ids as $id) {
                $this->game->objects[$id]->tapped = true;
            }
            $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        } while ($this->game->active !== $seat);
    }

    public function testTheChosenPlayersOnly(): void
    {
        foreach ([1, 0] as $chosen) {
            $this->newGame();
            $ids = $this->creatures();
            $this->does('Tap all creatures target player controls.', ["p:{$chosen}"]);
            $this->assertSame([$chosen === 0, $chosen === 1], $this->tapped($ids));
        }
    }

    public function testAnOpponentIsNotYou(): void
    {
        $this->expectException(GameException::class);
        $this->does('Destroy all creatures target opponent controls.', ['p:0']);
    }

    public function testDamageToThePlayerAndWhatTheyControl(): void
    {
        $ids = $this->creatures(2);
        $land = $this->battlefield(1, 'Forest');
        $this->does('CARDNAME deals 2 damage to target player and each creature that player controls.', ['p:1'], 'Sorcery');
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [...$ids, $land]));
    }

    public function testHowManyTheyControl(): void
    {
        $this->creatures();
        $theirs = [$this->creatures()[1], $this->creatures()[1]];
        $this->game->objects[$theirs[0]]->tapped = true;
        $this->game->objects[$theirs[1]]->tapped = true;
        $hand = count($this->game->players[0]->hand);
        $this->does('Draw a card for each tapped creature target opponent controls.', ['p:1']);
        $this->assertCount($hand + 2, $this->game->players[0]->hand);
        $this->does('You gain 2 life for each creature target player controls.', ['p:1']);
        $this->assertSame(26, $this->life(0));
    }

    public function testCountersOnItselfForEachOfTheirs(): void
    {
        $this->creatures();
        $this->creatures();
        $id = $this->made(0, 'Creature — Giant', 'When CARDNAME enters, put a +1/+1 counter on CARDNAME for each creature target opponent controls.', ['power' => '1', 'toughness' => '1'], GameObject::HAND);
        $this->game->cast(0, $id);
        $this->settle();
        $this->assertSame(2, $this->game->objects[$id]->counter('+1/+1'));
    }

    public function testCountersCopiesAndReturning(): void
    {
        [$mine, $theirs] = $this->creatures();
        $this->does('Put a +1/+1 counter on each creature target player controls.', ['p:1']);
        $this->assertSame([0, 1], [$this->game->objects[$mine]->counter('+1/+1'), $this->game->objects[$theirs]->counter('+1/+1')]);
        $this->does("For each creature target player controls, create a token that's a copy of that creature.", ['p:1']);
        $tokens = array_filter($this->game->permanents(0), fn (GameObject $o) => $o->id !== $mine && $this->game->isCreature($o));
        $this->assertCount(1, $tokens);
        $land = $this->battlefield(1, 'Forest');
        $this->does("Return all nonland permanents target player controls to their owner's hand.", ['p:1']);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND, GameObject::BATTLEFIELD], array_map($this->zone(...), [$mine, $theirs, $land]));
    }

    public function testWhatFollowsIsAboutThatPlayer(): void
    {
        $ids = $this->creatures();
        $this->does('Tap all creatures target opponent controls. That player loses 3 life.', ['p:1']);
        $this->assertSame([false, true], $this->tapped($ids));
        $this->assertSame([20, 17], [$this->life(0), $this->life(1)]);
        $this->does('Target player loses 1 life. Destroy all creatures that player controls.', ['p:1']);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), $ids));
    }

    public function testWhoeverControlsThemAsItResolves(): void
    {
        [$mine, $theirs] = $this->creatures(1);
        $this->casts('CARDNAME deals 1 damage to each creature target opponent controls.', ['p:1']);
        $late = $this->creatures(1)[1];
        $this->game = Game::fromArray($this->saved());
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), [$mine, $theirs, $late]));
    }

    public function testThoseCreaturesStayTappedOnce(): void
    {
        $ids = $this->creatures();
        $this->does("Tap all creatures target player controls. Those creatures don't untap during that player's next untap step.", ['p:1']);
        $late = $this->creatures()[1];
        $this->untapStepOf(1, [...$ids, $late]);
        $this->assertSame([true, false], $this->tapped([$ids[1], $late]), 'Only those that were tapped by it.');
        $this->untapStepOf(1, $ids);
        $this->assertSame([false], $this->tapped([$ids[1]]));
    }

    public function testAGroupThatDoesNotUntap(): void
    {
        $ids = $this->creatures();
        $land = $this->battlefield(1, 'Forest');
        $this->does("Creatures target opponent controls don't untap during their next untap step.", ['p:1']);
        // Nothing about those creatures changed, so it is about those that are there by then.
        $late = $this->creatures()[1];
        $this->game = Game::fromArray($this->saved());
        $this->untapStepOf(1, [...$ids, $land, $late]);
        $this->assertSame([true, false, true], $this->tapped([$ids[1], $land, $late]));
        $this->untapStepOf(0, $ids);
        $this->assertFalse($this->game->objects[$ids[0]]->tapped);
        $this->untapStepOf(1, $ids);
        $this->assertFalse($this->game->objects[$ids[1]]->tapped, 'Only once.');
    }

    public function testYourOwnLands(): void
    {
        $lands = [$this->battlefield(0, 'Forest'), $this->battlefield(1, 'Forest')];
        $this->does("Draw a card. Lands you control don't untap during your next untap step.");
        $this->untapStepOf(1, $lands);
        $this->assertFalse($this->game->objects[$lands[1]]->tapped);
        $this->untapStepOf(0, $lands);
        $this->assertTrue($this->game->objects[$lands[0]]->tapped);
    }

    public function testOneTargetThatDoesNotUntap(): void
    {
        $ids = $this->creatures();
        $this->does("Target creature doesn't untap during its controller's next untap step.", ["o:{$ids[1]}"]);
        $this->assertSame([false, false], $this->tapped($ids), 'It is not tapped by it.');
        $this->untapStepOf(1, $ids);
        $this->assertTrue($this->game->objects[$ids[1]]->tapped);
    }

    public function testOnlyUnderACondition(): void
    {
        foreach ([false, true] as $holds) {
            $this->newGame();
            [$first, $second] = [$this->creatures()[1], $this->creatures()[1]];
            if ($holds) {
                $this->made(0, 'Creature — Giant', '', ['power' => '4', 'toughness' => '4']);
            }
            $this->does("Tap up to two target creatures. If you control a creature with power 4 or greater, those creatures don't untap during their controllers' next untap steps.", ["o:{$first}", "o:{$second}"]);
            $this->assertSame([true, true], $this->tapped([$first, $second]));
            $this->untapStepOf(1, [$first, $second]);
            $this->assertSame([$holds, $holds], $this->tapped([$first, $second]));
        }
    }

    public function testNeverUntaps(): void
    {
        $this->made(0, 'Enchantment', "Creatures with power 3 or greater don't untap during their controllers' untap steps.");
        $ids = [$this->made(1, 'Creature — Giant', '', ['power' => '3', 'toughness' => '3']), $this->creatures()[1]];
        $this->untapStepOf(1, $ids);
        $this->assertSame([true, false], $this->tapped($ids));
        $statue = $this->made(0, 'Artifact Creature — Golem', "CARDNAME enters tapped and doesn't untap during your untap step.", ['power' => '9', 'toughness' => '9'], GameObject::HAND);
        $this->untapStepOf(0, []);
        $this->game->cast(0, $statue);
        $this->settle();
        $this->assertSame([true], $this->tapped([$statue]));
        $this->untapStepOf(0, []);
        $this->assertSame([true], $this->tapped([$statue]));
    }

    public function testWhatTheDamagedPlayerControls(): void
    {
        $attacker = $this->made(0, 'Creature — Dragon', 'Whenever CARDNAME deals combat damage to a player, it deals that much damage to each creature that player controls.', ['power' => '3', 'toughness' => '3']);
        [$mine, $theirs] = $this->creatures();
        $this->game->objects[$attacker]->sick = false;
        $this->passUntil(Step::DeclareAttackers, $this->game->turn);
        $this->game->declareAttackers(0, [$attacker]);
        $this->passUntil(Step::PostcombatMain, $this->game->turn);
        $this->assertSame(17, $this->life(1));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), [$mine, $theirs]));
    }

    /** With two players, `each player` is you and the opponent. */
    public function testOneOfEachPlayers(): void
    {
        [$mine, $theirs] = $this->creatures();
        $id = $this->made(0, 'Creature — Giant', 'When CARDNAME enters, for each player, destroy up to one target creature that player controls.', ['power' => '4', 'toughness' => '4'], GameObject::HAND);
        $card = $this->game->objects[$id]->definition();
        $this->assertSame([], $card->unsupported);
        $this->assertSame(['?creature_you_control', '?creature_opponent'], array_column($card->triggered[0]['effects'], 'target'));
        $this->assertNotSame($mine, $theirs);
    }

    public function testNotReadWhenItIsUnclearWho(): void
    {
        foreach ([
            'Destroy target creature. Tap all creatures that player controls.',
            'Untap target creature that player controls.',
            'Draw a card for each creature target player controls and each creature you control.',
        ] as $text) {
            $card = new CardDefinition(['name' => 'Unclear', 'type' => 'Instant', 'types' => ['Instant'], 'text' => $text]);
            $this->assertNotSame([], $card->unsupported, $text);
        }
    }
}
