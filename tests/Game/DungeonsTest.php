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
use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Venturing into dungeons (rules 309 and 701.49) and the initiative (rule 725).
 *
 * @covers \MTGPocket\Game\Dungeons
 * @covers \MTGPocket\Game\OutcomeText
 */
final class DungeonsTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        // Nothing in the libraries does anything of its own.
        foreach ([0, 1] as $seat) {
            $this->assertNotSame([], $this->game->players[$seat]->library);
        }
    }

    /** Ventures as many times as there are answers, choosing those; an answer of null has nothing to choose. */
    private function venture(?string ...$rooms): void
    {
        foreach ($rooms as $room) {
            $this->does('Venture into the dungeon.');
            if ($room !== null) {
                $this->say($room);
            }
            $this->finish();
        }
    }

    /** Casts a free sorcery that does this, and lets it resolve. */
    private function does(string $text, int $seat = 0): void
    {
        $id = $this->made($seat, 'Instant', $text, [], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id);
        $this->resolveOne();
    }

    private function say(string $word, int $seat = 0): void
    {
        $this->restore();
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('word', $choice['type'] ?? null, implode("\n", array_slice($this->game->log, -4)));
        $this->assertContains($word, $choice['options']);
        $this->game->chooseWord($seat, $choice['id'], $word);
    }

    /** Lets everything resolve, with the first of whatever can be chosen. */
    private function finish(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->restore();
            $choice = $this->game->choiceAwaiting();
            if (($waiting = $this->game->triggerAwaitingTargets()) !== null) {
                $this->game->chooseTriggerTargets($waiting['controller'], [$this->game->legalTargets($waiting['controller'], $waiting['kinds'][0])[0]]);
            } elseif (($choice['type'] ?? null) === 'scry') {
                $this->game->arrange($choice['seat'], []);
            } elseif ($choice !== null || $this->game->stack === []) {
                return;
            } else {
                $this->resolveOne();
            }
        }
    }

    private function room(int $seat = 0): ?string
    {
        $dungeon = $this->game->dungeon($seat);

        return $dungeon === null ? null : "{$dungeon->name()}: {$dungeon->chosen}";
    }

    public function testEveryRoomIsReadAndLeadsSomewhere(): void
    {
        foreach (Game::DUNGEONS as $name => $rooms) {
            $reached = [array_key_first($rooms)];
            foreach ($rooms as $room => [$text, $to]) {
                $card = Game::room($name, $room);
                $this->assertSame([], $card->unsupported, "{$name}, {$room}");
                $this->assertCount(1, $card->triggered);
                $this->assertContains($room, $reached, 'Each comes after those that lead to it.');
                $this->assertSame([], array_diff($to, array_keys($rooms)));
                $this->assertSame($to === [], $room === array_key_last($rooms));
                array_push($reached, ...$to);
            }
        }
    }

    public function testThroughTheLostMine(): void
    {
        $this->permanentThatWatches();
        $this->does('Venture into the dungeon.');
        $this->assertSame(['Lost Mine of Phandelver', 'Dungeon of the Mad Mage', 'Tomb of Annihilation'], $this->game->choiceAwaiting()['options'], 'Undercity is only for the initiative.');
        $this->say('Lost Mine of Phandelver');
        $this->assertSame('Lost Mine of Phandelver: Cave Entrance', $this->room());
        $side = new \ReflectionMethod(MatchMessageBuilder::class, 'side');
        $this->assertStringContainsString('Cave Entrance (Scry 1.) Leads to Goblin Lair or Mine Tunnels.', $side->invoke(null, $this->game, 0));
        $this->finish();
        $this->venture('Goblin Lair');
        $this->assertCount(1, $this->tokens('Goblin'));
        try {
            $this->does('Venture into the dungeon.');
            $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'Fungi Cavern');
            $this->fail('That room is not next to this one.');
        } catch (GameException) {
            $this->say('Dark Pool');
        }
        $this->finish();
        $this->assertSame([21, 19], [$this->life(0), $this->life(1)]);
        $this->assertSame([], $this->game->players[0]->dungeons);
        $hand = count($this->game->players[0]->hand);
        $this->does('Venture into the dungeon.');
        // The last room's ability is on the stack; the dungeon is not complete before it has left.
        $this->assertSame('Lost Mine of Phandelver: Temple of Dumathoin', $this->room());
        $this->finish();
        $this->assertSame([null, ['Lost Mine of Phandelver'], $hand + 1], [$this->room(), $this->game->players[0]->dungeons, count($this->game->players[0]->hand)]);
        $this->assertCount(1, $this->tokens('Wolf'), 'Whenever you complete a dungeon.');
        $this->assertNull($this->room(1));
    }

    private function permanentThatWatches(): void
    {
        $this->made(0, 'Enchantment', "Whenever you complete a dungeon, create a 2/2 green Wolf creature token.");
        $this->made(1, 'Enchantment', "Whenever you complete a dungeon, create a 2/2 green Wolf creature token.");
    }

    /** @return GameObject[] */
    private function tokens(string $type): array
    {
        return array_filter($this->game->permanents(), fn (GameObject $object) => $object->definition()->isToken() && in_array($type, $object->definition()->subtypes, true));
    }

    public function testVenturingWhileTheLastRoomWaitsStartsAnother(): void
    {
        $this->venture('Lost Mine of Phandelver', 'Goblin Lair', 'Dark Pool');
        $first = $this->made(0, 'Instant', 'Venture into the dungeon.', [], GameObject::HAND);
        $second = $this->made(0, 'Instant', 'Venture into the dungeon.', [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $first);
        $this->resolveOne();
        $this->game->priority = 0;
        $this->game->cast(0, $second);
        $this->resolveOne();
        $this->say('Tomb of Annihilation');
        $this->assertSame(['Lost Mine of Phandelver'], $this->game->players[0]->dungeons);
        $hand = count($this->game->players[0]->hand);
        $this->finish();
        $this->assertSame('Tomb of Annihilation: Trapped Entry', $this->room());
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)]);
        $this->assertSame($hand + 1, count($this->game->players[0]->hand), 'The ability of the last room still resolves.');
    }

    public function testTheTombOfAnnihilation(): void
    {
        $archlich = 'When CARDNAME enters, if you haven\'t completed Tomb of Annihilation, you gain 5 life.';
        $this->made(0, 'Creature — Zombie');
        $this->made(0, 'Artifact');
        $this->venture('Tomb of Annihilation', 'Oubliette');
        $this->assertSame('sacrifice', $this->game->choiceAwaiting()['type'] ?? 'sacrifice');
        for ($i = 0; $i < 5 && ($choice = $this->game->choiceAwaiting()) !== null; $i++) {
            $this->answer($choice);
            $this->finish();
        }
        $this->assertSame([], $this->game->permanents(0));
        $this->venture(null);
        $this->assertCount(1, $this->tokens('God'));
        $this->assertSame(['Tomb of Annihilation'], $this->game->players[0]->dungeons);
        $before = $this->life(0);
        $enters = $this->made(0, 'Creature — Zombie', $archlich, [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $enters);
        $this->finish();
        $this->assertSame($before, $this->life(0));
    }

    private function answer(array $choice): void
    {
        match ($choice['type']) {
            'discard' => $this->game->discard($choice['seat'], array_slice($this->game->players[$choice['seat']]->hand, 0, $choice['count'] ?? 1)),
            'pick' => $this->game->pick($choice['seat'], $choice['id'], $choice['cards'][0]),
            default => $this->fail(json_encode($choice)),
        };
    }

    public function testConditionsAndAmounts(): void
    {
        $bear = $this->made(0, 'Creature — Bear', "As long as you've completed a dungeon, CARDNAME gets +3/+0 and has flying.");
        $emblem = '"Creatures you control have trample and haste and get +2/+2 for each differently named dungeon you\'ve completed."';
        $this->does("You get an emblem with {$emblem}");
        $power = fn () => [$this->game->power($this->game->objects[$bear]), $this->game->hasKeyword($this->game->objects[$bear], 'flying'), $this->game->hasKeyword($this->game->objects[$bear], 'trample')];
        $this->assertSame([2, false, true], $power());
        $this->game->players[1]->dungeons = ['Undercity'];
        $this->assertSame([2, false, true], $power());
        foreach ([[['Undercity'], 7], [['Undercity', 'Undercity'], 7], [['Undercity', 'Tomb of Annihilation'], 9]] as [$done, $strong]) {
            $this->game->players[0]->dungeons = $done;
            $this->restore();
            $this->assertSame([$strong, true, true], $power());
        }
    }

    public function testRoomAbilitiesTriggerAnAdditionalTime(): void
    {
        $this->made(0, 'Creature — Human', 'Room abilities of dungeons you own trigger an additional time.');
        $this->made(1, 'Creature — Human', 'Room abilities of dungeons you own trigger an additional time.');
        $this->venture('Dungeon of the Mad Mage');
        $this->assertSame(22, $this->life(0));
        // Other abilities do so once.
        $this->does('Create a Treasure token.');
        $this->assertCount(1, $this->tokens('Treasure'));
    }

    public function testAnOpponentWhoCanVentureOnlyOnceEachTurn(): void
    {
        $this->made(1, 'Creature — Dwarf', "Each opponent can't venture into the dungeon more than once each turn.");
        $this->venture('Dungeon of the Mad Mage');
        $this->does('Venture into the dungeon.');
        $this->finish();
        $this->assertSame('Dungeon of the Mad Mage: Yawning Portal', $this->room());
        // Its controller may, and so may the opponent in another turn.
        $this->does('Venture into the dungeon.', 1);
        $this->say('Dungeon of the Mad Mage', 1);
        $this->finish();
        $this->does('Venture into the dungeon.', 1);
        $this->finish();
        $this->assertSame('Dungeon of the Mad Mage: Dungeon Level', $this->room(1));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->does('Venture into the dungeon.');
        $this->assertSame('Dungeon of the Mad Mage: Dungeon Level', $this->room());
    }

    public function testCastingOneOfTheCardsDrawnLast(): void
    {
        $this->started('Dungeon of the Mad Mage', 'Deep Mines');
        $dear = $this->made(0, 'Sorcery', 'You gain 7 life.', ['manaCost' => '{7}'], GameObject::LIBRARY);
        $other = $this->made(0, 'Sorcery', 'You gain 9 life.', ['manaCost' => '{9}'], GameObject::LIBRARY);
        $held = $this->made(0, 'Sorcery', 'You gain 5 life.', ['manaCost' => '{5}'], GameObject::HAND);
        $this->does('Venture into the dungeon.');
        $this->assertSame("Dungeon of the Mad Mage: Mad Wizard's Lair", $this->room());
        $this->resolveOne();
        $ways = array_column($this->game->plays(0), 'how', 'id');
        $this->assertArrayHasKey($dear, $ways);
        $this->assertArrayHasKey($other, $ways);
        $this->assertArrayNotHasKey($held, $ways, 'It was in the hand before.');
        $this->game->cast(0, $dear, 0, [], $ways[$dear]);
        $this->assertNotContains($other, array_column($this->game->plays(0), 'id'), 'Only one of them.');
        $this->finish();
        $this->assertSame(27, $this->life(0));
        $this->assertSame(['Dungeon of the Mad Mage'], $this->game->players[0]->dungeons);
    }

    /** Puts a player in a room, as though they had come there. */
    private function started(string $name, string $room, int $seat = 0): GameObject
    {
        if ($name === 'Undercity') {
            $this->does('You take the initiative.', $seat);
            $this->resolveOne();
        } else {
            $this->does('Venture into the dungeon.', $seat);
            $this->say($name, $seat);
        }
        $dungeon = $this->game->dungeon($seat);
        $dungeon->chosen = $room;
        $this->game->stack = [];

        return $dungeon;
    }

    public function testTheInitiative(): void
    {
        $this->made(0, 'Creature — Bear', 'As long as you have the initiative, CARDNAME has flying.');
        $attacker = $this->made(1, 'Creature — Bear', 'Haste');
        $this->does('You take the initiative.');
        $this->assertSame(0, $this->game->initiative());
        $this->finish();
        $this->assertSame('Undercity: Secret Entrance', $this->room());
        $this->skipSearch();
        // Taking it again is taking it, and ventures.
        $this->does('You take the initiative.');
        $this->resolveOne();
        $this->say('Lost Well');
        $this->finish();
        $this->assertSame('Undercity: Lost Well', $this->room());
        // Their creature deals combat damage to who has it.
        $this->passUntil(Step::DeclareAttackers, 2);
        $this->game->declareAttackers(1, [$attacker]);
        for ($i = 0; $i < 12 && $this->game->initiative() === 0; $i++) {
            if ($this->game->blockersNeeded ?? false) {
                break;
            }
            $this->game->step === Step::DeclareBlockers && $this->game->priority === null ? $this->game->declareBlockers(0, []) : $this->resolveOne();
        }
        $this->assertSame(1, $this->game->initiative());
        $this->finish();
        $this->assertSame('Undercity: Secret Entrance', $this->room(1));
        $this->assertSame('Undercity: Lost Well', $this->room(), 'The dungeon stays.');
    }

    private function skipSearch(): void
    {
        $choice = $this->game->choiceAwaiting();
        if ($choice !== null) {
            $this->game->take($choice['seat'], []);
            $this->finish();
        }
    }

    public function testVenturingEachUpkeepWithTheInitiative(): void
    {
        $this->does('You take the initiative.');
        $this->finish();
        $this->skipSearch();
        $this->passUntil(Step::Upkeep, 3);
        $this->resolveOne();
        $this->say('Forge');
        $this->assertSame('Undercity: Forge', $this->room());
    }

    public function testWhoeverIsInADungeonGoesOnThereWithTheInitiative(): void
    {
        $this->venture('Dungeon of the Mad Mage');
        $this->does('You take the initiative.');
        $this->finish();
        $this->assertSame('Dungeon of the Mad Mage: Dungeon Level', $this->room());
    }

    public function testTheThroneOfTheDeadThree(): void
    {
        $this->started('Undercity', 'Archives');
        $bear = $this->made(0, 'Creature — Bear', '', [], GameObject::LIBRARY);
        $this->does('Venture into the dungeon.');
        $this->finish();
        $choice = $this->game->choiceAwaiting();
        if ($choice !== null) {
            $this->game->take($choice['seat'], [$bear]);
            $this->finish();
        }
        $object = $this->game->objects[$bear];
        $this->assertSame([GameObject::BATTLEFIELD, 5, true], [$object->zone, $this->game->power($object), $this->game->hasKeyword($object, 'hexproof')]);
        $this->assertSame(['Undercity'], $this->game->players[0]->dungeons);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$bear], 'hexproof'));
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadStaysUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Enchantment', 'text' => $text, 'manaCost' => '{1}']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'another dungeon' => ['When CARDNAME enters, venture into the Baldur\'s Gate Wilderness.'],
            'a number of times' => ['When CARDNAME enters, venture into the dungeon for each creature you control.'],
        ];
    }
}
