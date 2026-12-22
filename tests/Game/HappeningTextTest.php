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
use MTGPocket\Game\GamePlayer;
use MTGPocket\Game\Step;

/**
 * Triggered abilities read by who does what to whom, and the conditions about it.
 *
 * @covers \MTGPocket\Game\ConditionText
 * @covers \MTGPocket\Game\HappeningText
 * @covers \MTGPocket\Game\Happenings
 */
final class HappeningTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** @param array<int, int|string> $targets */
    private function casts(string $text, array $targets = [], string $type = 'Instant', array $more = [], int $seat = 0): int
    {
        $spell = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->cast($seat, $spell, 0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();

        return $spell;
    }

    /** What an ability that gains 1 life each time did: how often it triggered. */
    private function times(\Closure $does): int
    {
        $before = $this->life(0);
        $does();
        $this->settle();

        return $this->life(0) - $before;
    }

    /** @param int[] $attackers */
    private function attack(array $attackers, array $blocks = []): void
    {
        foreach ($this->game->objects as $object) {
            $object->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $attackers);
        $this->settle();
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, $blocks);
        $this->settle();
        $this->passUntil(Step::PostcombatMain);
    }

    /**
     * @dataProvider deaths
     *
     * @param array{int, string, string, array<string, mixed>} $dying  Whose it is, its type, its text and what else its card says.
     * @param int                                              $times
     */
    public function testWhichDeathsAreSeen(string $event, array $dying, int $times): void
    {
        $this->made(0, 'Artifact', "Whenever {$event}, you gain 1 life.");
        [$seat, $type, $text, $more] = $dying + [2 => '', 3 => []];
        $creature = $this->made($seat, $type, $text, $more);
        $this->assertSame($times, $this->times(fn () => $this->casts('Destroy target permanent.', [$creature])));
    }

    public static function deaths(): array
    {
        return [
            'with flying' => ['a creature you control with flying dies', [0, 'Creature — Bird', 'Flying'], 1],
            'without' => ['a creature you control with flying dies', [0, 'Creature — Bird'], 0],
            'theirs' => ['a creature you control with flying dies', [1, 'Creature — Bird', 'Flying'], 0],
            'power' => ['a creature with power 4 or greater dies', [1, 'Creature — Bird', '', ['power' => '4', 'toughness' => '4']], 1],
            'less power' => ['a creature with power 4 or greater dies', [1, 'Creature — Bird'], 0],
            'an artifact' => ['an artifact an opponent controls is put into a graveyard from the battlefield', [1, 'Artifact'], 1],
            'no artifact' => ['an artifact an opponent controls is put into a graveyard from the battlefield', [1, 'Enchantment'], 0],
            'an outlaw' => ['an outlaw you control dies', [0, 'Creature — Human Pirate'], 1],
            'no outlaw' => ['an outlaw you control dies', [0, 'Creature — Human Knight'], 0],
            'if it was' => ['a creature dies, if it was a Human', [1, 'Creature — Human Knight'], 1],
            'if it was not' => ['a creature dies, if it was a Human', [1, 'Creature — Bear'], 0],
            'if its power was' => ['a creature dies, if its power was 3 or greater', [1, 'Creature — Bear', '', ['power' => '3']], 1],
            'if its power was not' => ['a creature dies, if its power was 3 or greater', [1, 'Creature — Bear'], 0],
        ];
    }

    /** @dataProvider states */
    public function testHowItWasAsItLeft(string $if, bool $worn, int $times): void
    {
        $bear = $this->made(0, 'Creature — Bear', "When this creature dies, if it was {$if}, you gain 1 life.");
        if ($worn) {
            $this->casts('Enchant creature', [$bear], 'Enchantment — Aura');
        }
        $this->assertSame($times, $this->times(fn () => $this->casts('Destroy target creature.', [$bear])));
    }

    public static function states(): array
    {
        return [['enchanted', true, 1], ['enchanted', false, 0], ['modified', true, 1], ['equipped', true, 0], ["a creature", false, 1]];
    }

    public function testThatPlayerIsWhoseItWas(): void
    {
        foreach ([['loses 1 life', -1], ['gains 1 life', 1], ['draws a card', 0]] as [$does, $life]) {
            $this->newGame();
            $this->made(0, 'Enchantment', "Whenever a creature dies, its controller {$does}.");
            $hands = fn () => array_map(fn (GamePlayer $player) => count($player->hand), $this->game->players);
            [$yours, $theirs, $before] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear'), $hands()];
            $drawn = $life === 0 ? 1 : 0;
            $this->casts('Destroy target creature.', [$theirs]);
            $this->assertSame([20, 20 + $life], [$this->life(0), $this->life(1)], $does);
            $this->assertSame([$before[0], $before[1] + $drawn], $hands(), $does);
            $this->casts('Destroy target creature.', [$yours]);
            $this->assertSame([20 + $life, 20 + $life], [$this->life(0), $this->life(1)], $does);
            $this->assertSame([$before[0] + $drawn, $before[1] + $drawn], $hands(), $does);
        }
    }

    public function testDamageToWhoseItIs(): void
    {
        $this->made(0, 'Enchantment', "Whenever a creature becomes tapped, this enchantment deals 2 damage to that creature's controller.");
        [$yours, $theirs] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        $this->casts('Tap target creature.', [$theirs]);
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)]);
        $this->casts('Tap target creature.', [$yours]);
        $this->assertSame([18, 18], [$this->life(0), $this->life(1)]);
    }

    public function testThatPlayerIsWhoDrew(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a player draws a card, that player gains 2 life.');
        $this->casts('Target player draws two cards.', ['p:1']);
        $this->assertSame([20, 24], [$this->life(0), $this->life(1)]);
    }

    public function testWhatEnteredGetsTheCounter(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control enters, if that creature is 1/1, put two +1/+1 counters on it.');
        $small = $this->casts('', [], 'Creature — Elf', ['power' => '1', 'toughness' => '1']);
        $large = $this->casts('', [], 'Creature — Elf');
        $this->assertSame([2, 0], [$this->game->objects[$small]->counter('+1/+1'), $this->game->objects[$large]->counter('+1/+1')]);
    }

    public function testAConditionAboutItIsAskedAgainAsItResolves(): void
    {
        $collector = $this->made(0, 'Creature — Elf', "Whenever another creature you control enters, if that creature's power is greater than this creature's, put a +1/+1 counter on this creature.", ['power' => '1', 'toughness' => '1']);
        $this->casts('', [], 'Creature — Bear');
        $this->assertSame(1, $this->game->objects[$collector]->counter('+1/+1'));
        $this->casts('', [], 'Creature — Bear');
        $this->assertSame(1, $this->game->objects[$collector]->counter('+1/+1'), 'Equal is not greater.');
        // Two enter at once: both are greater, until the first has resolved.
        $this->casts('Create two 3/3 green Beast creature tokens.', [], 'Sorcery');
        $this->assertSame(2, $this->game->objects[$collector]->counter('+1/+1'));
    }

    /** @dataProvider spells */
    public function testWhichSpellsAreSeen(string $event, string $type, array $times): void
    {
        $this->made(0, 'Artifact', "Whenever {$event}, you gain 1 life.");
        foreach ($times as $i => $expected) {
            $this->assertSame($expected, $this->times(fn () => $this->casts($type === 'Instant' ? 'Draw a card.' : '', [], $type)), "Spell {$i}");
        }
    }

    public static function spells(): array
    {
        return [
            ['you cast your second instant or sorcery spell each turn', 'Instant', [0, 1, 0]],
            ['you cast your first creature spell each turn', 'Creature — Bear', [1, 0]],
            ['you cast your first creature spell each turn', 'Instant', [0, 0]],
            ['an opponent casts a creature spell', 'Creature — Bear', [0]],
            ['you cast an artifact creature spell', 'Artifact Creature — Golem', [1, 1]],
            ['you cast an artifact creature spell', 'Creature — Bear', [0]],
        ];
    }

    /** @dataProvider attacks */
    public function testAttacks(string $event, int $attackers, int $times): void
    {
        $this->made(0, 'Artifact', "Whenever {$event}, you gain 1 life.");
        $bears = array_map(fn () => $this->made(0, 'Creature — Bear'), array_fill(0, $attackers, null));
        $this->made(1, 'Creature — Wall', '', ['power' => '0']);
        $this->assertSame($times, $this->times(fn () => $this->attack($bears)));
    }

    public static function attacks(): array
    {
        return [
            ['two or more creatures you control attack', 1, 0],
            ['two or more creatures you control attack', 2, 1],
            ['two or more creatures you control attack', 3, 1],
            ['you attack with three or more creatures', 2, 0],
            ['you attack with three or more creatures', 3, 1],
            ['a creature you control attacks', 2, 2],
            ['a creature an opponent controls attacks you', 2, 0],
        ];
    }

    public function testAttacksAndIsNotBlocked(): void
    {
        $text = "Whenever this creature attacks and isn't blocked, you gain 1 life.";
        [$one, $two, $wall] = [$this->made(0, 'Creature — Bear', $text), $this->made(0, 'Creature — Bear', $text), $this->made(1, 'Creature — Wall', '', ['power' => '0', 'toughness' => '9'])];
        $this->assertSame(1, $this->times(fn () => $this->attack([$one, $two], [$wall => $one])));
        $this->assertSame(18, $this->life(1));
    }

    public function testBlocksOrBecomesBlockedByAsksForTheOtherEitherWay(): void
    {
        $bear = $this->made(0, 'Creature — Bear', 'Whenever this creature blocks or becomes blocked by a white creature, you gain 1 life.');
        $green = $this->made(1, 'Creature — Wall', '', ['colors' => ['G'], 'power' => '0', 'toughness' => '9']);
        $white = $this->made(1, 'Creature — Wall', '', ['colors' => ['W'], 'power' => '0', 'toughness' => '9']);
        $this->assertSame(1, $this->times(fn () => $this->attack([$bear], [$green => $bear, $white => $bear])));
    }

    public function testDamageDealtAtOnceTriggersOnce(): void
    {
        $this->made(0, 'Artifact', 'Whenever a creature you control deals damage, put a charge counter on this artifact.');
        $source = $this->made(0, 'Creature — Elf', '{0}: This creature deals 1 damage to each creature.');
        [$this->made(1, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        $this->game->activate(0, $source, 0);
        $this->settle();
        $this->assertSame([1], array_values(array_filter(array_map(fn (GameObject $object) => $object->counter('charge'), $this->game->objects))));
    }

    public function testLifeForTheFirstTimeEachTurn(): void
    {
        $this->made(0, 'Artifact', 'Whenever you gain life for the first time each turn, put a charge counter on this artifact.');
        $this->casts('You gain 1 life.');
        $this->casts('You gain 1 life.');
        $this->assertSame([1], array_values(array_filter(array_map(fn (GameObject $object) => $object->counter('charge'), $this->game->objects))));
    }

    public function testBecomingAttached(): void
    {
        $brood = $this->made(0, 'Creature — Bear', 'Whenever an Aura becomes attached to this creature, you gain 1 life.');
        $other = $this->made(0, 'Creature — Bear');
        $this->assertSame(0, $this->times(fn () => $this->casts('Enchant creature', [$other], 'Enchantment — Aura')));
        $this->assertSame(1, $this->times(fn () => $this->casts('Enchant creature', [$brood], 'Enchantment — Aura')));
        $sword = $this->made(0, 'Artifact — Equipment', "Whenever this Equipment becomes attached to a creature, tap that creature.\nEquip {0}");
        $this->assertSame(0, $this->times(function () use ($sword, $brood): void {
            $this->game->activate(0, $sword, 0, ["o:{$brood}"]);
        }));
        $this->assertTrue($this->game->objects[$brood]->tapped);
    }

    public function testAnAuraAsksAboutWhatItEnchantsAsItEnters(): void
    {
        [$wolf, $bear] = [$this->made(0, 'Creature — Wolf'), $this->made(0, 'Creature — Bear')];
        $this->game->objects[$wolf]->tapped = $this->game->objects[$bear]->tapped = true;
        $howl = "Enchant creature\nWhen this Aura enters, if enchanted creature is a Wolf or Werewolf, untap that creature.";
        $this->casts($howl, [$wolf], 'Enchantment — Aura');
        $this->casts($howl, [$bear], 'Enchantment — Aura');
        $this->assertSame([false, true], [$this->game->objects[$wolf]->tapped, $this->game->objects[$bear]->tapped]);
    }

    public function testWhatWasSoLastTurn(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of each upkeep, if you lost life last turn, you gain 5 life.');
        $this->casts('You lose 2 life.');
        $this->assertSame(18, $this->life(0));
        $this->passUntil(Step::Draw, 2);
        $this->restore();
        $this->assertSame(23, $this->life(0));
        $this->passUntil(Step::Draw, 3);
        $this->assertSame(23, $this->life(0), 'None was lost on turn 2.');
    }

    /** @dataProvider lost */
    public function testHowMuchLifeWasLost(int $each, int $gained): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of each end step, if an opponent lost 3 or more life this turn, you gain 1 life.');
        $this->casts("Target player loses {$each} life.", ['p:1']);
        $this->casts("Target player loses {$each} life.", ['p:1']);
        $this->casts('Target player loses 5 life.', ['p:0']);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame(15 + $gained, $this->life(0));
    }

    public static function lost(): array
    {
        return [[1, 0], [2, 1]];
    }

    public function testHowItWasCast(): void
    {
        $text = "Surge {0}\nWhen this creature enters, if its surge cost was paid, you gain 1 life.";
        $first = $this->made(0, 'Creature — Bear', $text, [], GameObject::HAND);
        $this->assertSame(0, $this->times(fn () => $this->game->cast(0, $first)));
        $second = $this->made(0, 'Creature — Bear', $text, [], GameObject::HAND);
        $this->assertSame(1, $this->times(fn () => $this->game->cast(0, $second, 0, [], 'surge')));
    }

    public function testExileItIsAboutWhatDied(): void
    {
        $watcher = $this->made(0, 'Creature — Bear', 'Whenever a creature an opponent controls dies, exile it.');
        [$yours, $theirs] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        $this->casts('Destroy target creature.', [$theirs]);
        $this->casts('Destroy target creature.', [$yours]);
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($theirs), $this->zone($yours), $this->zone($watcher)]);
    }

    /** @dataProvider shortNames */
    public function testAShortNameIsTheCard(string $name, string $text): void
    {
        $this->assertSame([], (new CardDefinition(['name' => $name, 'type' => 'Legendary Creature — Human Pirate', 'text' => $text, 'power' => '1', 'toughness' => '1']))->unsupported);
    }

    public static function shortNames(): array
    {
        return [
            ['Kiora of Fire and Ashes', 'When Kiora enters, draw a card.'],
            ['Captain Kathryn Janeway', 'Whenever Captain Janeway or another creature you control enters, draw a card.'],
            ['Zur the Enchanter', 'Whenever Zur attacks, draw a card.'],
            ['David and Carol Marcus, Partners', 'When David and Carol Marcus enter, draw a card.'],
        ];
    }

    /** @dataProvider unread */
    public function testWhatIsNotUnderstoodStaysUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Left Over', 'type' => 'Creature — Bear', 'text' => $text, 'power' => '1', 'toughness' => '1']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return array_map(fn (string $text) => [$text], [
            'Whenever a sneezing creature you control dies, draw a card.',
            'Whenever a creature you control sneezes, draw a card.',
            'Whenever a creature you control dies while sneezing, draw a card.',
            // Which ones they were is not remembered.
            'Whenever one or more creatures an opponent controls die, exile that creature.',
            // Other than whom, it does not say.
            'Whenever a creature with flying dies, each other player draws a card.',
            'Whenever a creature enters, if it is sneezing, draw a card.',
        ]);
    }
}
