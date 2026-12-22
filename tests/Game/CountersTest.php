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
use MTGPocket\Game\GameObject;

/**
 * What happens as counters are put on something: how many it becomes, and what triggers.
 *
 * @covers \MTGPocket\Game\CounterText
 * @covers \MTGPocket\Game\Counters
 * @covers \MTGPocket\Game\Effects\CounterEffects
 */
final class CountersTest extends GameTestCase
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
        $card = $more + ['name' => 'Counters Fixture '.++$made, 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
        $this->assertSame([], (new CardDefinition($card))->unsupported, $text);

        return $this->game->addCard($seat, $card, $zone)->id;
    }

    /** Resolves the stack, saving and loading before every step, until it is done or a player must choose. */
    private function settle(): void
    {
        for ($i = 0; $i < 12 && $this->game->stack !== [] && $this->game->choiceAwaiting() === null && $this->game->pendingTriggers === []; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->restore();
    }

    /** Casts a free spell with a text, and resolves it. */
    private function does(string $text, array $targets = [], string $type = 'Sorcery'): int
    {
        $id = $this->made(0, $type, $text, [], GameObject::HAND);
        $this->game->cast(0, $id, 0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();

        return $id;
    }

    /** Every counter on an object, by kind. */
    private function on(int $id): array
    {
        $counters = $this->game->objects[$id]->counters;
        ksort($counters);

        return $counters;
    }

    /**
     * @dataProvider replacements
     *
     * @param string[] $texts    What your permanents say.
     * @param int      $expected What two +1/+1 counters become on your creature.
     * @param int      $theirs   And on an opponent's, put there by you.
     */
    public function testHowManyCountersItBecomes(array $texts, int $expected, int $theirs = 2): void
    {
        foreach ($texts as $text) {
            $this->made(0, 'Enchantment', $text);
        }
        [$bear, $other] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        foreach ([$bear, $other] as $target) {
            $this->does('Put two +1/+1 counters on target creature.', [$target]);
        }
        $this->assertSame([$expected, $theirs], [$this->on($bear)['+1/+1'], $this->on($other)['+1/+1']]);
    }

    public static function replacements(): array
    {
        $plus = 'If one or more +1/+1 counters would be put on a creature you control, that many plus one +1/+1 counters are put on it instead.';
        $twice = 'If one or more +1/+1 counters would be put on a creature you control, twice that many +1/+1 counters are put on that creature instead.';

        return [
            [[$plus], 3], [[$twice], 4], [[$plus, $plus], 4], [[$twice, $twice], 8], [[$twice, $plus], 6],
            [['If you would put one or more counters on a permanent or player, put twice that many of each of those kinds of counters on that permanent or player instead.'], 4, 4],
            [['If an effect would put one or more counters on a permanent you control, it puts twice that many of those counters on that permanent instead.'], 4],
            [['If one or more +1/+1 counters would be put on an Army, Goblin, or Orc you control, that many plus one +1/+1 counters are put on it instead.'], 2],
            [['If one or more -1/-1 counters would be put on a creature you control, that many -1/-1 counters minus one are put on it instead.'], 2],
            [['If you would put one or more charge counters on an artifact you control, put twice that many charge counters on that artifact instead.'], 2],
        ];
    }

    public function testOneCounterFewerMayBeNone(): void
    {
        $this->made(0, 'Enchantment', 'If one or more -1/-1 counters would be put on a creature you control, that many -1/-1 counters minus one are put on it instead.');
        $fan = $this->made(0, 'Enchantment', 'Whenever a -1/-1 counter is put on a creature, put an oil counter on this enchantment.');
        $bear = $this->made(0, 'Creature — Bear', '', ['toughness' => '5']);
        $this->does('Put a -1/-1 counter on target creature.', [$bear]);
        $this->assertSame([[], []], [$this->on($bear), $this->on($fan)]);
        $this->does('Put three -1/-1 counters on target creature.', [$bear]);
        $this->assertSame([['-1/-1' => 2], ['oil' => 2]], [$this->on($bear), $this->on($fan)]);
    }

    public function testWhatItEntersWithIsOneReplacement(): void
    {
        $text = 'If one or more +1/+1 counters would be put on a creature you control, that many plus one +1/+1 counters are put on it instead.';
        $this->made(0, 'Enchantment', $text);
        $this->made(0, 'Enchantment', 'Other creatures you control enter with an additional +1/+1 counter on them.');
        $fan = $this->made(0, 'Enchantment', 'Whenever one or more +1/+1 counters are put on a creature you control, put an oil counter on this enchantment.');
        $id = $this->made(0, 'Creature — Elf', 'This creature enters with two +1/+1 counters on it.', [], GameObject::HAND);
        $this->game->cast(0, $id);
        $this->settle();
        $this->assertSame([['+1/+1' => 4], ['oil' => 1]], [$this->on($id), $this->on($fan)]);
    }

    public function testAsItEntersOnlyWhatIsSaidOfItselfIsAboutItself(): void
    {
        $general = $this->made(0, 'Creature — Elf', "This creature enters with a +1/+1 counter on it.\nIf one or more +1/+1 counters would be put on a creature you control, that many plus one +1/+1 counters are put on it instead.", [], GameObject::HAND);
        $this->game->cast(0, $general);
        $this->settle();
        $this->assertSame(['+1/+1' => 1], $this->on($general));
        $this->game->objects[$general]->zone === GameObject::BATTLEFIELD && $this->does('Destroy target creature.', [$general]);
        $itself = $this->made(0, 'Creature — Elf', "This creature enters with a +1/+1 counter on it.\nIf one or more +1/+1 counters would be put on this creature, that many plus one +1/+1 counters are put on it instead.", [], GameObject::HAND);
        $this->game->cast(0, $itself);
        $this->settle();
        $this->assertSame(['+1/+1' => 2], $this->on($itself));
    }

    public function testACostIsNoEffect(): void
    {
        $walker = $this->made(0, 'Planeswalker — Jace', '[+1]: You gain 1 life.', ['loyalty' => '3'], GameObject::HAND);
        $this->made(0, 'Enchantment', 'If an effect would put one or more counters on a permanent you control, it puts twice that many of those counters on that permanent instead.');
        $this->game->cast(0, $walker);
        $this->settle();
        $this->assertSame(['loyalty' => 6], $this->on($walker));
        $this->game->activate(0, $walker, 0);
        $this->assertSame(['loyalty' => 7], $this->on($walker));
    }

    public function testEnergyIsDoubledForWhoPutsIt(): void
    {
        $this->made(0, 'Enchantment', 'If you would put one or more counters on a permanent or player, put twice that many of each of those kinds of counters on that permanent or player instead.');
        $this->does('You get {E}{E}.');
        $this->assertSame(4, $this->game->players[0]->energy);
    }

    public function testTwiceThatManyTokens(): void
    {
        $this->made(0, 'Enchantment', 'If an effect would create one or more tokens under your control, it creates twice that many of those tokens instead.');
        $fan = $this->made(0, 'Enchantment', 'Whenever you create one or more tokens, put an oil counter on this enchantment.');
        $this->does('Create three 1/1 white Soldier creature tokens.');
        $tokens = fn (int $seat): int => count(array_filter($this->game->permanents($seat), fn (GameObject $o) => $o->definition()->isToken()));
        $this->assertSame([6, ['oil' => 1]], [$tokens(0), $this->on($fan)]);
        $this->does('Target opponent creates a 1/1 white Soldier creature token.', ['p:1']);
        $this->assertSame([6, 1], [$tokens(0), $tokens(1)]);
    }

    /**
     * @dataProvider triggers
     *
     * @param string $event
     * @param string $spell    What you do to your Elf, their Bear or the source, in that order of targets.
     * @param int[]  $counts   How often it triggers for your Elf, their Bear and the source.
     */
    public function testWhatTriggers(string $event, string $spell, array $counts): void
    {
        $source = $this->made(0, 'Creature — Goblin', "{$event}, you gain 1 life.");
        $all = [$this->made(0, 'Creature — Elf'), $this->made(1, 'Creature — Bear', '', ['toughness' => '9']), $source];
        foreach ($all as $i => $target) {
            $life = $this->game->players[0]->life;
            $this->does($spell, [$target]);
            $this->assertSame($counts[$i], $this->game->players[0]->life - $life, "Target {$i}.");
        }
    }

    public static function triggers(): array
    {
        $two = 'Put two +1/+1 counters on target creature.';

        return [
            ['Whenever one or more +1/+1 counters are put on this creature', $two, [0, 0, 1]],
            ['Whenever a +1/+1 counter is put on this creature', $two, [0, 0, 2]],
            ['Whenever one or more +1/+1 counters are put on this creature', 'Put a flying counter on target creature.', [0, 0, 0]],
            ['Whenever you put one or more +1/+1 counters on a creature you control', $two, [1, 0, 1]],
            ['Whenever you put one or more counters on a creature', 'Put a flying counter on target creature.', [1, 1, 1]],
            ['Whenever you put one or more counters on a creature you don\'t control', $two, [0, 1, 0]],
            ['Whenever you put a +1/+1 counter on another creature', $two, [2, 2, 0]],
            ['Whenever one or more +1/+1 counters are put on another non-Bear creature you control', $two, [1, 0, 0]],
            ['Whenever one or more +1/+1 counters are put on an Elf', $two, [1, 0, 0]],
        ];
    }

    public function testOnlyWhatYouPut(): void
    {
        $fan = $this->made(1, 'Enchantment', 'Whenever you put one or more +1/+1 counters on a creature, put an oil counter on this enchantment.');
        $this->does('Put a +1/+1 counter on target creature.', [$this->made(1, 'Creature — Bear')]);
        $this->assertSame([], $this->on($fan));
    }

    public function testSeveralAtOnceAreOneTriggerWhereItSaysSo(): void
    {
        $once = $this->made(0, 'Enchantment', 'Whenever one or more +1/+1 counters are put on one or more Elves you control, put an oil counter on this enchantment.');
        $each = $this->made(0, 'Enchantment', 'Whenever one or more +1/+1 counters are put on an Elf you control, put an oil counter on this enchantment.');
        $this->made(0, 'Creature — Elf');
        $this->made(0, 'Creature — Elf');
        $this->does('Put a +1/+1 counter on each creature you control.');
        $this->assertSame([['oil' => 1], ['oil' => 2]], [$this->on($once), $this->on($each)]);
    }

    public function testThatManyAndTheFirstTimeThisTurn(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you put one or more -1/-1 counters on a creature, create that many 1/1 black Insect creature tokens.');
        $this->does('Put three -1/-1 counters on target creature.', [$this->made(1, 'Creature — Bear', '', ['toughness' => '9'])]);
        $this->assertCount(3, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isToken()));
        $this->made(0, 'Enchantment', "Whenever one or more counters are put on a creature you control, if it's the first time counters have been put on that creature this turn, put a flying counter on that creature.");
        $bear = $this->made(0, 'Creature — Bear');
        $this->does('Put a +1/+1 counter on target creature.', [$bear]);
        $this->does('Put a +1/+1 counter on target creature.', [$bear]);
        $this->assertSame(['+1/+1' => 2, 'flying' => 1], $this->on($bear));
    }

    public function testWhatWasDoneThisTurnIsRemembered(): void
    {
        $knight = $this->made(0, 'Creature — Knight', "As long as you've put one or more +1/+1 counters on a creature this turn, this creature has trample.");
        $bear = $this->made(0, 'Creature — Bear');
        $this->does('Put a flying counter on target creature.', [$bear]);
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$knight], 'trample'));
        $this->does('Put a +1/+1 counter on target creature.', [$bear]);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$knight], 'trample'));
    }

    /**
     * @dataProvider deaths
     *
     * @param string $text
     * @param array  $counters What it dies with.
     * @param array  $expected What the target then has, or how much life is gained.
     */
    public function testWhatItDiedWith(string $text, array $counters, array|int $expected): void
    {
        $heir = $this->made(0, 'Creature — Bear');
        $dying = $this->made(0, 'Creature — Elf', $text);
        $this->game->objects[$dying]->counters = $counters;
        $life = $this->game->players[0]->life;
        $this->does('Destroy target creature.', [$dying]);
        if ($this->game->pendingTriggers !== []) {
            $this->game->chooseTriggerTargets(0, ["o:{$heir}"]);
            $this->settle();
        }
        $this->assertSame($expected, is_int($expected) ? $this->game->players[0]->life - $life : $this->on($heir));
    }

    public static function deaths(): array
    {
        $gain = fn (string $if): string => "When this creature dies, if it had {$if} on it, you gain 1 life.";
        $give = 'When this creature dies, if it had counters on it, put those counters on target creature you control.';

        return [
            [$gain('a +1/+1 counter'), ['+1/+1' => 1], 1], [$gain('a +1/+1 counter'), ['oil' => 1], 0], [$gain('counters'), ['oil' => 1], 1], [$gain('counters'), [], 0],
            [$gain('no time counters'), [], 1], [$gain('no time counters'), ['time' => 1], 0], [$gain('three or more oil counters'), ['oil' => 2], 0], [$gain('three or more oil counters'), ['oil' => 3], 1],
            [$give, ['+1/+1' => 2, 'flying' => 1], ['+1/+1' => 2, 'flying' => 1]], [$give, [], []],
        ];
    }

    public function testTheCountersOfAnotherThatDied(): void
    {
        $colony = $this->made(0, 'Creature — Insect', 'Whenever another creature you control dies, if it had counters on it, put its counters on this creature.');
        $bear = $this->made(0, 'Creature — Bear');
        $this->game->objects[$bear]->counters = ['oil' => 2, '+1/+1' => 1];
        $this->does('Destroy target creature.', [$bear]);
        $this->assertSame(['+1/+1' => 1, 'oil' => 2], $this->on($colony));
    }

    public function testCountersMove(): void
    {
        $giver = $this->made(0, 'Creature — Bear', '{0}: Move a +1/+1 counter from this creature onto target creature.');
        [$one, $two] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        $this->game->objects[$giver]->counters = ['+1/+1' => 1];
        for ($i = 0; $i < 2; $i++) {
            $this->game->activate(0, $giver, 0, ["o:{$one}"]);
            $this->settle();
        }
        $this->assertSame([[], ['+1/+1' => 1]], [$this->on($giver), $this->on($one)]);
        $this->game->objects[$one]->counters['oil'] = 2;
        $this->does('Move all counters from target creature onto another target creature.', [$one, $two]);
        $this->assertSame([[], ['+1/+1' => 1, 'oil' => 2]], [$this->on($one), $this->on($two)]);
        $this->does('Move two oil counters from target creature onto a second target creature.', [$two, $one]);
        $this->assertSame([['oil' => 2], ['+1/+1' => 1]], [$this->on($one), $this->on($two)]);
    }

    public function testCountersAreDoubledAndTakenOffAltogether(): void
    {
        [$one, $two] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        foreach ([$one, $two] as $id) {
            $this->game->objects[$id]->counters = ['+1/+1' => 2, 'oil' => 3];
        }
        $this->does('Double the number of +1/+1 counters on each creature you control.');
        $this->does('Double the number of each kind of counter on target permanent.', [$two]);
        $this->assertSame([['+1/+1' => 4, 'oil' => 3], ['+1/+1' => 4, 'oil' => 6]], [$this->on($one), $this->on($two)]);
        $this->does('Remove up to five oil counters from target creature.', [$one]);
        $this->does('Remove all counters from target permanent.', [$two]);
        $this->assertSame([['+1/+1' => 4], []], [$this->on($one), $this->on($two)]);
    }

    /**
     * @dataProvider unread
     *
     * @param string $text
     */
    public function testWhatIsNotReadStaysUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Unread Counters Fixture', 'type' => 'Enchantment', 'text' => $text]))->unsupported);
    }

    public static function unread(): array
    {
        return [
            ['If a modular triggered ability would put one or more +1/+1 counters on a creature you control, that many plus one +1/+1 counters are put on it instead.'],
            ['If one or more counters would be put on a permanent or player, twice that many are put on that permanent or player instead.'],
            ['If one or more tokens would be created under your control, those tokens plus an additional Food token are created instead.'],
            ['Whenever you put one or more counters on a permanent or player, you gain 1 life.'],
            ["Whenever one or more +1/+1 counters are put on a creature you control, if it's the first time counters have been put on that creature this turn, you gain 1 life."],
        ];
    }
}
