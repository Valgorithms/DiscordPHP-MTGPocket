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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Other ways to say what the engine does already, as cards say it.
 *
 * @covers \MTGPocket\Game\WordingText
 * @covers \MTGPocket\Game\ThoseText
 * @covers \MTGPocket\Game\AmountText
 * @covers \MTGPocket\Game\ConditionText
 */
final class SmallWordingsTest extends CopyTestCase
{
    private const string VALAKUT = 'Whenever a Mountain you control enters, if you control at least five other Mountains, you may have CARDNAME deal 3 damage to any target.';

    private function mountains(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->made(0, 'Basic Land — Mountain');
        }
    }

    public function testOtherThanTheOneThatEntered(): void
    {
        $this->made(0, 'Land', self::VALAKUT);
        $this->mountains(4);
        $play = function (): int {
            $this->game->players[0]->landsPlayed = 0;
            $this->game->playLand(0, $land = $this->made(0, 'Basic Land — Mountain', '', [], GameObject::HAND));

            return $land;
        };
        $play();
        $this->assertSame([], $this->game->pendingTriggers, 'Four and the one that entered.');
        $last = $play();
        $this->assertCount(1, $this->game->pendingTriggers, 'Five and the one that entered.');
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->does('Destroy target land.', [$last], 0, [], 'Instant');
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'accept');
        $this->assertSame(17, $this->life(1), 'The one that entered is not needed any more.');
    }

    public function testItGainsOrNot(): void
    {
        $text = 'Target creature gets +1/+1 until end of turn. You may have it gain reach until end of turn.';
        $bear = $this->bear(0);
        foreach (['decline', 'accept'] as $answer) {
            $this->does($text, [$bear]);
            $this->restore();
            $this->assertStringContainsString('You may have it gain reach until end of turn', $this->game->pendingChoice['text']);
            $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], $answer);
            $this->assertSame($answer === 'accept', $this->has($bear, 'reach'));
        }
        $this->assertSame('4/4', $this->size($bear));
    }

    public function testDoublesTheCountersOnEachOfThem(): void
    {
        [$one, $two, $three] = [$this->bear(0), $this->bear(0, 'Second'), $this->bear(0, 'Third')];
        $this->game->objects[$one]->addCounters('+1/+1', 1);
        $this->game->objects[$three]->addCounters('+1/+1', 1);
        $this->does('Put a +1/+1 counter on each of up to two target creatures. Double the number of +1/+1 counters on each of them.', [$one, $two]);
        $this->assertSame([4, 2, 1], array_map(fn (int $id) => $this->game->objects[$id]->counter('+1/+1'), [$one, $two, $three]));
    }

    public function testTapsAllThatWasDealtDamage(): void
    {
        $birds = [$this->bear(1, 'Bird', 'Flying'), $this->bear(0, 'Mine', 'Flying'), $this->bear(1, 'Walker')];
        $this->does('When CARDNAME enters, it deals 1 damage to each creature with flying your opponents control. Tap those creatures.', [], 0, [], 'Creature — Dragon');
        $this->assertSame([[true, 1], [false, 0], [false, 0]], array_map(fn (int $id) => [$this->game->objects[$id]->tapped, $this->game->objects[$id]->damage], $birds));
    }

    public function testFourthFromTheTop(): void
    {
        $bear = $this->bear(1);
        for ($i = 0; $i < 5; $i++) {
            $this->bear(1, 'Card', '', [], 'Creature', GameObject::LIBRARY);
        }
        $this->does('Put target nonland permanent into its owner\'s library fourth from the top.', [$bear]);
        $this->assertSame($bear, array_reverse($this->game->players[1]->library)[3]);
    }

    public function testCountsWhatWasPutIntoYourGraveyard(): void
    {
        [$mine, $stolen, $theirs] = [$this->bear(0), $this->bear(1, 'Stolen'), $this->bear(1, 'Theirs')];
        $this->does('Gain control of target creature.', [$stolen]);
        $this->does('Destroy all creatures.');
        $this->does('Create a 3/3 green Beast creature token for each creature put into your graveyard from the battlefield this turn.');
        $this->assertCount(1, $this->tokens(0), 'One of three was mine.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), [$mine, $stolen, $theirs]));
    }

    public function testCountsWhatIsBorrowed(): void
    {
        $this->bear(0);
        $this->does('Gain control of target creature.', [$this->bear(1, 'Stolen')]);
        $hand = count($this->game->players[0]->hand);
        $this->does('Draw a card for each permanent you control but don\'t own.');
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
    }

    public function testAsManyAsWhoeverDiscardedTheMost(): void
    {
        foreach ([0, 1, 1, 1] as $seat) {
            $this->bear($seat, 'Card', '', [], 'Creature', GameObject::HAND);
        }
        $most = 3;
        $this->does('Each player discards their hand, then draws cards equal to the greatest number of cards a player discarded this way.');
        $this->assertSame([$most, $most], [count($this->game->players[0]->hand), count($this->game->players[1]->hand)]);
    }

    public function testItselfAndTheOthers(): void
    {
        $yuna = $this->bear(0, 'Yuna', 'During your turn, CARDNAME and enchantment creatures you control have trample, lifelink, and ward {2}.');
        $saga = $this->bear(0, 'Saga', '', [], 'Enchantment Creature — Spirit');
        $bear = $this->bear(0);
        $this->assertSame([true, true, false], array_map(fn (int $id) => $this->has($id, 'lifelink') && $this->has($id, 'trample'), [$yuna, $saga, $bear]));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertFalse($this->has($yuna, 'lifelink'));
    }

    public function testWhileTheTopCardIsOfAColor(): void
    {
        $lord = $this->bear(0, 'Nocturnus', 'As long as the top card of your library is black, CARDNAME and other Vampire creatures you control get +2/+1 and have flying.', [], 'Creature — Vampire');
        $other = $this->bear(0, 'Bat', '', [], 'Creature — Vampire');
        $this->assertSame(['2/2', '2/2'], [$this->size($lord), $this->size($other)]);
        $this->game->players[0]->library[] = $this->made(0, 'Sorcery', '', ['colors' => ['B']], GameObject::LIBRARY);
        $this->assertSame(['4/3', '4/3'], [$this->size($lord), $this->size($other)]);
        $this->assertTrue($this->has($other, 'flying'));
    }

    public function testTapsOrUntapsThatCreature(): void
    {
        $bear = $this->bear(1);
        $this->does('Put a -1/-1 counter on target creature. You may tap or untap that creature.', [$bear]);
        $this->restore();
        $this->game->chooseWord(0, $this->game->pendingChoice['id'], 'tap');
        $this->assertSame(['1/1', true], [$this->size($bear), $this->game->objects[$bear]->tapped]);
    }

    public function testALandBecomesACreatureOrNot(): void
    {
        $land = $this->made(0, 'Basic Land — Forest');
        $this->does('Untap target land you control. You may have it become a 3/3 Elemental creature with haste and menace until end of turn. It\'s still a land.', [$land]);
        $this->assertFalse($this->game->objects[$land]->definition()->is('Creature'));
        $this->assertStringContainsString('become a 3/3 Elemental creature', $this->game->pendingChoice['text']);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'accept');
        $this->assertSame('3/3', $this->size($land));
        $this->assertTrue($this->game->objects[$land]->definition()->isLand() && $this->has($land, 'menace'));
    }

    public function testShufflesItselfAwayFromTheGraveyard(): void
    {
        $this->lands(0, 'Forest', 1);
        $fish = $this->bear(0, 'Fish', '{G}, Discard CARDNAME: Shuffle CARDNAME into your library from your graveyard, then draw a card.', [], 'Creature — Turtle', GameObject::HAND);
        $hand = count($this->game->players[0]->hand);
        $this->game->activate(0, $fish, 0);
        $this->settle();
        $this->assertNotSame(GameObject::GRAVEYARD, $this->zone($fish));
        $this->assertCount($hand, $this->game->players[0]->hand);
    }

    public function testASacrificeByWhoeverControlsIt(): void
    {
        $wall = $this->bear(1, 'Wall', 'Indestructible');
        $reads = self::reads('Whenever CARDNAME deals combat damage to a player, choose target creature that player controls. The player sacrifices that creature.', 'Creature');
        $this->assertSame([], $reads->unsupported);
        $this->does('When CARDNAME enters, target creature an opponent controls\'s controller sacrifices it.', [], 0, [], 'Creature');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($wall));
    }

    public function testWhatIsNotReadStaysUnread(): void
    {
        foreach ([
            'CARDNAME and creatures your opponents control have trample.' => 'Creature',
            'Destroy target tapped artifact or creature.' => 'Instant',
            'Whenever a creature you control enters, if you control at least five other Mountains than that, draw a card.' => 'Enchantment',
        ] as $text => $type) {
            $this->assertNotSame([], self::reads($text, $type)->unsupported, $text);
        }
        $this->assertSame([], self::reads(self::VALAKUT, 'Land')->unsupported);
    }

    private function size(int $id): string
    {
        return "{$this->game->power($this->game->objects[$id])}/{$this->game->toughness($this->game->objects[$id])}";
    }

    private function has(int $id, string $keyword): bool
    {
        return (new \ReflectionMethod($this->game, 'hasKeyword'))->invoke($this->game, $this->game->objects[$id], $keyword);
    }
}
