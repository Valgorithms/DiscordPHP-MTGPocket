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
use MTGPocket\Tutorial\PracticeBot;

/**
 * Abilities that count how often they resolved this turn, that are done once
 * each turn, and what a player may do or leave: `You may draw a card.`
 *
 * @covers \MTGPocket\Game\ConditionText
 * @covers \MTGPocket\Game\TextParser
 * @covers \MTGPocket\Game\TriggerText
 */
final class OncePerTurnTest extends GameTestCase
{
    private const string TIMES = 'Whenever a creature you control enters, you gain 2 life if this is the first time this ability has resolved this turn. If it\'s the second time, each opponent loses 3 life. If it\'s the third time, draw a card.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** A free spell of player one that does this, as it resolves. */
    private function does(string $text, string $type = 'Sorcery', array $targets = []): int
    {
        $id = $this->made(0, $type, $text, [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $id, 0, $targets);
        $this->settle();

        return $id;
    }

    private function answer(string $how): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('optional_cost', $choice['type'] ?? null, implode("\n", array_slice($this->game->log, -3)));
        $this->game->chooseOptional($choice['seat'], 'optional_cost', $choice['id'], $how);
        $this->settle();
    }

    private function inHand(): int
    {
        return count($this->game->players[0]->hand);
    }

    public function testEachTimeDoesSomethingElse(): void
    {
        $this->made(0, 'Enchantment', self::TIMES);
        $cards = $this->inHand();
        $after = [];
        foreach (range(1, 4) as $time) {
            $this->does('', 'Creature — Bear');
            $after[] = [$this->life(0), $this->life(1), $this->inHand() - $cards];
        }
        $this->assertSame([[22, 20, 0], [22, 17, 0], [22, 17, 1], [22, 17, 1]], $after);
    }

    public function testCountedForEachObjectAndEachTurn(): void
    {
        $this->made(0, 'Enchantment', self::TIMES);
        $this->does('', 'Creature — Bear');
        // Another one counts for itself.
        $this->made(0, 'Enchantment', self::TIMES);
        $this->does('', 'Creature — Bear');
        $this->assertSame([24, 17], [$this->life(0), $this->life(1)]);
        $this->passUntil(\MTGPocket\Game\Step::PrecombatMain, $this->game->turn + 2);
        $this->does('', 'Creature — Bear');
        $this->assertSame([28, 17], [$this->life(0), $this->life(1)]);
    }

    public function testAnActivatedAbilityCountsThoseThatResolved(): void
    {
        $id = $this->made(0, 'Creature — Shaman', "{0}: Target creature gains trample until end of turn. If this is the third time this ability has resolved this turn, draw a card.\n{0}: You gain 1 life.", ['power' => '1', 'toughness' => '1']);
        $cards = $this->inHand();
        foreach ([0, 0, 1, 0] as $i => $ability) {
            $this->assertSame($cards, $this->inHand(), "{$i}");
            $this->game->activate(0, $id, $ability, $ability === 0 ? ["o:{$id}"] : []);
            $this->settle();
        }
        $this->assertSame([$cards + 1, 21], [$this->inHand(), $this->life(0)]);
    }

    public function testAsManyAsItsTimes(): void
    {
        $id = $this->made(0, 'Creature — Shaman', '{0}: CARDNAME gets +X/+0 until end of turn, where X is the number of times this ability has resolved this turn.', ['power' => '0', 'toughness' => '1']);
        foreach ([1, 3, 6] as $power) {
            $this->game->activate(0, $id, 0);
            $this->settle();
            $this->assertSame($power, $this->game->power($this->game->objects[$id]));
        }
    }

    public function testDoneOnceEachTurn(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control enters, you may draw a card. Do this only once each turn.');
        $cards = $this->inHand();
        $this->does('', 'Creature — Bear');
        $this->answer('decline');
        $this->assertSame($cards, $this->inHand());
        // Not done yet, so they are asked again.
        $this->does('', 'Creature — Bear');
        $this->game = Game::fromArray($this->saved());
        $this->answer('accept');
        $this->assertSame($cards + 1, $this->inHand());
        $this->game = Game::fromArray($this->saved());
        $this->does('', 'Creature — Bear');
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame($cards + 1, $this->inHand());
        $this->passUntil(\MTGPocket\Game\Step::PrecombatMain, $this->game->turn + 2);
        $this->does('', 'Creature — Bear');
        $this->answer('accept');
    }

    public function testTheyMayDraw(): void
    {
        $cards = $this->inHand();
        $this->does('You may draw a card. If you do, discard a card.');
        $this->answer('decline');
        $this->assertSame([$cards, 'none'], [$this->inHand(), $this->game->choiceAwaiting()['type'] ?? 'none']);
        $this->does('You may draw a card. If you do, you lose 2 life. If you don\'t, you gain 1 life.');
        $this->answer('accept');
        $this->assertSame([$cards + 1, 18], [$this->inHand(), $this->life(0)]);
        $this->does('You may draw a card. If you do, you lose 2 life. If you don\'t, you gain 1 life.');
        $this->answer('decline');
        $this->assertSame([$cards + 1, 19], [$this->inHand(), $this->life(0)]);
        $this->does('You may mill two cards.');
        $grave = count($this->game->players[0]->graveyard);
        $this->answer('accept');
        // And the sorcery that said so.
        $this->assertCount($grave + 3, $this->game->players[0]->graveyard);
        // What it does without asking.
        $this->does('Draw a card.');
        $this->assertSame($cards + 2, $this->inHand());
    }

    public function testThePracticeBotDrawsUnlessItCannot(): void
    {
        $cards = $this->inHand();
        $this->does('You may draw a card.');
        $this->assertTrue(PracticeBot::act($this->game, 0));
        $this->settle();
        $this->assertSame($cards + 1, $this->inHand());
        $this->game->players[0]->library = [];
        $this->does('You may draw a card.');
        $this->assertTrue(PracticeBot::act($this->game, 0));
        $this->settle();
        $this->assertSame($cards + 1, $this->inHand());
        $this->assertNull($this->game->winner);
    }

    public function testACostIsStillACost(): void
    {
        $card = new CardDefinition(['name' => 'Payer', 'type' => 'Creature — Bear', 'text' => 'When Payer enters, you may tap it. If you do, draw a card.', 'manaCost' => '{1}']);
        $this->assertSame([], $card->unsupported);
        $this->assertSame('tap', $card->triggersOn('enters')[0]['effects'][0]['items'][0]['do']);
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadStaysUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Enchantment', 'text' => $text, 'manaCost' => '{1}']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'nothing they may do' => ['Whenever a creature you control enters, draw a card. Do this only once each turn.'],
            'since when' => ['Whenever a creature you control enters, draw a card if this is the second time this ability has resolved this game.'],
            'the nth to do so' => ['Whenever a creature you control enters, you gain 1 life. If it\'s the second time, draw a card.'],
        ];
    }
}
