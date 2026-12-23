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
 * More of what the engine does already, in the words of cards that say it
 * their own way: base power, both players' upkeeps, blinking tapped.
 *
 * @covers \MTGPocket\Game\WordingText
 * @covers \MTGPocket\Game\ObjectText
 * @covers \MTGPocket\Game\AmountText
 * @covers \MTGPocket\Game\ConditionText
 */
final class SaidAnotherWayTest extends CopyTestCase
{
    public function testGreaterThanItsBasePower(): void
    {
        $recruiter = $this->bear(0, 'Recruiter', 'At the beginning of your end step, if you control a creature with power greater than its base power, create a 1/1 white Soldier creature token.');
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertCount(0, $this->tokens(0), 'As strong as it says.');
        $this->game->objects[$recruiter]->addCounters('+1/+1', 1);
        $this->passUntil(Step::End, $this->game->turn + 2);
        $this->settle();
        $this->assertCount(1, $this->tokens(0));
    }

    public function testBasePowerIsWhatItWasSetTo(): void
    {
        [$bear, $big] = [$this->bear(0), $this->bear(0, 'Big')];
        $this->does('Target creature becomes a Dragon with base power and toughness 4/4 until end of turn.', [$big]);
        $this->does('Creatures you control with base power and toughness 2/2 get +3/+3 until end of turn.');
        $this->assertSame(['5/5', '4/4'], [$this->size($bear), $this->size($big)]);
        $this->does('Creatures you control with base power and toughness 2/2 get +1/+1 until end of turn.');
        $this->assertSame('6/6', $this->size($bear), 'What it gets does not change its base power.');
    }

    public function testEachPlayersUpkeepAsksThatPlayer(): void
    {
        $this->made(0, 'Artifact', 'At the beginning of each player\'s upkeep, if that player has no cards in hand, that player draws three cards.');
        $this->game->players[1]->hand = [];
        $turn = $this->game->turn;
        $this->bear(0, 'Kept', '', ['manaCost' => '{9}'], 'Creature', GameObject::HAND);
        $this->passUntil(Step::Draw, $turn + 1);
        $this->settle();
        $this->assertGreaterThanOrEqual(3, count($this->game->players[1]->hand));
        $this->passUntil(Step::PrecombatMain, $turn + 2);
        $this->assertCount(2, $this->game->players[0]->hand, 'That player had a card, and drew one for the turn.');
    }

    public function testComesBackTapped(): void
    {
        [$bear, $self] = [$this->bear(1), $this->bear(0, 'Displacer', '{2}: Exile another target creature, then return it to the battlefield tapped under its owner\'s control.')];
        $this->game->objects[$bear]->addCounters('+1/+1', 1);
        $this->lands(0, 'Forest', 2);
        $this->rejects(fn () => $this->game->activate(0, $self, 0, ["o:{$self}"]));
        $this->game->activate(0, $self, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, true, []], [$this->zone($bear), $this->game->objects[$bear]->tapped, $this->game->objects[$bear]->counters]);
    }

    public function testUpToTwoTargetPlayersEach(): void
    {
        $text = 'Up to two target players each draw a card.';
        $hands = fn (): array => array_map(fn ($player) => count($player->hand), $this->game->players);
        [$mine, $theirs] = $hands();
        $this->aims($text, ['p:1', '-']);
        $this->assertSame([$mine, $theirs + 1], $hands());
        $this->aims($text, ['p:0', 'p:1']);
        $this->assertSame([$mine + 1, $theirs + 2], $hands());
    }

    public function testLifeForEachCardDrawn(): void
    {
        $this->bear(0);
        $this->game->players[0]->library = array_slice($this->game->players[0]->library, -5);
        $this->does('Draw cards equal to the greatest power among creatures you control. You lose life equal to the number of cards drawn this way.');
        $this->assertSame(18, $this->life(0));
        // A draw that something else happens instead of is no card drawn.
        $this->made(0, 'Enchantment', 'If you would draw a card, you gain 1 life instead.');
        $this->does('Draw cards equal to the greatest power among creatures you control. You lose life equal to the number of cards drawn this way.');
        $this->assertSame(20, $this->life(0));
    }

    public function testCheaperForEachOfTheSameName(): void
    {
        $this->made(0, 'Artifact', 'Spells you cast cost {1} less to cast for each card with the same name as that spell in your graveyard.');
        $spell = fn (string $name, string $zone = GameObject::HAND): int => $this->made(0, 'Instant', 'You gain 1 life.', ['name' => $name, 'manaCost' => '{2}'], $zone);
        $spell('Spark', GameObject::GRAVEYARD);
        $spell('Spark', GameObject::GRAVEYARD);
        [$spark, $other] = [$spell('Spark'), $spell('Other')];
        $this->rejects(fn () => $this->game->cast(0, $other));
        $this->game->cast(0, $spark);
        $this->settle();
        $this->assertSame(21, $this->life(0));
    }

    public function testThatCreatureIsTheOneThatAttacks(): void
    {
        $bear = $this->bear(0);
        $land = $this->lands(0, 'Forest', 1)[0];
        $this->game->objects[$land]->tapped = true;
        $hammer = $this->made(0, 'Artifact — Equipment', 'Whenever equipped creature attacks, you may return a land you control to its owner\'s hand. If you do, the creature gets +2/+2 until end of turn.');
        (new \ReflectionMethod($this->game, 'attachTo'))->invoke($this->game, $this->game->objects[$hammer], $this->game->objects[$bear]);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$bear]);
        $this->resolveOne();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->assertSame([GameObject::HAND, '4/4'], [$this->zone($land), $this->size($bear)]);
    }

    public function testEachAttackerForAsManyAsAttack(): void
    {
        $this->made(1, 'Enchantment', 'Whenever one or more creatures attack, CARDNAME deals damage to each of those creatures equal to the number of attacking creatures.');
        $bears = [$this->bear(0, 'One', '', ['toughness' => '5']), $this->bear(0, 'Two', '', ['toughness' => '5']), $home = $this->bear(0, 'Home', '', ['toughness' => '5'])];
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, array_diff($bears, [$home]));
        $this->resolveOne();
        $this->assertSame([2, 2, 0], array_map(fn (int $id) => $this->game->objects[$id]->damage, $bears));
    }

    public function testOneForEachColor(): void
    {
        $cards = array_map(fn (string $color) => $this->bear(0, "Card {$color}", '', ['colors' => [$color]], 'Creature', GameObject::GRAVEYARD), ['W', 'G']);
        $text = 'For each color, return up to one target card of that color from your graveyard to your hand.';
        $this->aims($text.' Exile CARDNAME.', ["o:{$cards[0]}", '-', '-', '-', "o:{$cards[1]}"]);
        $this->assertSame([GameObject::HAND, GameObject::HAND], array_map($this->zone(...), $cards));
        $gray = $this->bear(0, 'Gray', '', [], 'Creature', GameObject::GRAVEYARD);
        $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$gray}", '-', '-', '-', '-']));
    }

    public function testAPermanentWithACounterOfTheirs(): void
    {
        $this->bear(0, 'Hunter', 'Whenever a permanent an opponent controls with a bounty counter on it is put into a graveyard from the battlefield, you gain 3 life.');
        [$plain, $wanted, $mine] = [$this->bear(1, 'Plain'), $this->bear(1, 'Wanted'), $this->bear(0, 'Mine')];
        $this->game->objects[$wanted]->addCounters('bounty', 1);
        $this->game->objects[$mine]->addCounters('bounty', 1);
        foreach ([$plain, $mine, $wanted] as $bear) {
            $this->assertSame(20, $this->life(0));
            $this->does('Destroy target creature.', [$bear]);
        }
        $this->assertSame(23, $this->life(0));
    }

    public function testCantAttackUntilYourNextTurn(): void
    {
        [$bear, $guard] = [$this->bear(1), $this->bear(1, 'Guard', 'Vigilance')];
        $text = 'Target creature without first strike, double strike, or vigilance can\'t attack or block until your next turn.';
        $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$guard}"]));
        $this->does($text, [$bear]);
        $turn = $this->game->turn;
        $this->passUntil(Step::PrecombatMain, $turn + 1);
        $this->assertTrue($this->has($bear, "can't attack"));
        $this->passUntil(Step::PrecombatMain, $turn + 2);
        $this->assertFalse($this->has($bear, "can't attack"));
    }

    public function testSharesATypeWithWhatWentBack(): void
    {
        $mine = $this->made(0, 'Artifact');
        foreach (['Artifact', 'Sorcery', 'Creature'] as $type) {
            $this->game->players[0]->library[] = $found[$type] = $this->made(0, $type, '', ['name' => "A {$type}", 'power' => '1', 'toughness' => '1'], GameObject::LIBRARY);
        }
        $this->does('Put target permanent you own on the bottom of your library. Reveal cards from the top of your library until you reveal a card that shares a card type with that permanent. Put that card onto the battlefield and the rest on the bottom of your library in a random order.', [$mine]);
        $this->assertSame([GameObject::LIBRARY, GameObject::BATTLEFIELD, GameObject::LIBRARY], array_map($this->zone(...), [$mine, $found['Artifact'], $found['Creature']]));
    }

    public function testWhatIsNotReadStaysUnread(): void
    {
        foreach ([
            'Creatures you control with base loyalty 2 get +1/+1 until end of turn.' => 'Sorcery',
            'For each color, return up to one target card of another color from your graveyard to your hand.' => 'Sorcery',
            'Whenever a source with power 3 deals damage to you, draw a card.' => 'Enchantment',
        ] as $text => $type) {
            $this->assertNotSame([], self::reads($text, $type)->unsupported, $text);
        }
    }

    /** Casts a free spell at targets that need not be objects, and resolves it. */
    private function aims(string $text, array $targets): void
    {
        $this->game->cast(0, $this->made(0, 'Sorcery', $text, [], GameObject::HAND), 0, $targets);
        $this->settle();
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
