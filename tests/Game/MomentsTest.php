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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Abilities that wait for a step, for a number of counters, or for something done with a permanent or card.
 *
 * @covers \MTGPocket\Game\MomentText
 * @covers \MTGPocket\Game\HappeningText
 * @covers \MTGPocket\Game\Happenings
 */
final class MomentsTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->passUntil(Step::PrecombatMain);
    }

    private function creature(int $seat, string $text = '', int $power = 2, int $toughness = 2, string $type = 'Creature — Bear', array $more = []): int
    {
        $id = $this->made($seat, $type, $text, $more + ['power' => (string) $power, 'toughness' => (string) $toughness]);
        $this->game->objects[$id]->sick = false;

        return $id;
    }

    /** Has a player cast a free spell and lets it resolve. */
    private function does(string $text, array $targets = [], int $seat = 0, string $type = 'Instant', array $more = []): int
    {
        $spell = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $spell, 0, $targets);
        $this->settle();

        return $spell;
    }

    /** @return int[] How many cards each player has in hand. */
    private function hands(): array
    {
        return array_map(fn (int $seat) => count($this->game->players[$seat]->hand), [0, 1]);
    }

    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    /** `At the beginning of each player's draw step, that player draws an additional card.` */
    public function testEachDrawStep(): void
    {
        $mine = $this->made(0, 'Artifact', "At the beginning of each player's draw step, if CARDNAME is untapped, that player draws an additional card.");
        $this->restore();
        $before = $this->hands();
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([$before[0], $before[1] + 2], $this->hands(), 'The opponent draws two.');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame([$before[0] + 2, $before[1] + 2], $this->hands());
        $this->game->objects[$mine]->tapped = true;
        $this->game->objects[$mine]->counters['stun'] = 5;
        $this->passUntil(Step::PrecombatMain, 4);
        $this->assertSame([$before[0] + 2, $before[1] + 3], $this->hands(), 'Not while it is tapped.');
    }

    /**
     * @dataProvider steps
     *
     * @param int[] $lost How much life each player has lost by the end of turn 3, which is the first player's.
     */
    public function testWhoseStep(string $when, array $lost): void
    {
        $this->passUntil(Step::End, 1);
        $this->made(0, 'Enchantment', "{$when}, that player loses 1 life.");
        $this->passUntil(Step::End, 3);
        $this->settle();
        $this->assertSame([20 - $lost[0], 20 - $lost[1]], [$this->life(0), $this->life(1)]);
    }

    public static function steps(): array
    {
        return [
            'draw step' => ["At the beginning of each opponent's draw step", [0, 1]],
            'first main phase' => ["At the beginning of each player's first main phase", [1, 1]],
            'main phases' => ["At the beginning of each opponent's main phase", [0, 2]],
            'combat' => ["At the beginning of combat on each player's turn", [1, 1]],
            'second main phase' => ["At the beginning of each player's second main phase", [1, 1]],
        ];
    }

    /** `At end of combat, destroy each creature that blocked or was blocked this turn.` */
    public function testEndOfCombat(): void
    {
        $this->made(0, 'Enchantment', 'At end of combat, put a +1/+1 counter on each creature you control.');
        $bear = $this->creature(0);
        $this->passUntil(Step::EndCombat);
        $this->settle();
        $this->assertSame(1, $this->counters($bear));
        $this->passUntil(Step::End);
        $this->assertSame(1, $this->counters($bear));
    }

    /** `When the third plan counter is put on CARDNAME, …`: once, as it gets there. */
    public function testPlan(): void
    {
        $plan = $this->made(0, 'Enchantment', 'When the third plan counter is put on CARDNAME, draw a card.');
        [$drawn] = $this->hands();
        $this->does('Put two plan counters on target permanent.', ["o:{$plan}"]);
        $this->restore();
        $this->assertSame($drawn, $this->hands()[0]);
        $this->does('Put two plan counters on target permanent.', ["o:{$plan}"]);
        $this->assertSame($drawn + 1, $this->hands()[0], 'The third and fourth at once.');
        $this->does('Put two plan counters on target permanent.', ["o:{$plan}"]);
        $this->assertSame($drawn + 1, $this->hands()[0], 'Not again.');
        $this->does('Put three charge counters on target permanent.', ["o:{$plan}"]);
        $this->assertSame($drawn + 1, $this->hands()[0], 'Not of another kind.');
    }

    /** `When CARDNAME has no ice counters on it, sacrifice it.` */
    public function testState(): void
    {
        $ice = $this->made(0, 'Artifact', "When CARDNAME has no ice counters on it, sacrifice it. If you do, draw a card.\n{0}: Remove an ice counter from CARDNAME.");
        $this->game->objects[$ice]->counters['ice'] = 2;
        [$drawn] = $this->hands();
        $this->game->activate(0, $ice, 0, []);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($ice));
        $this->game->activate(0, $ice, 0, []);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, $drawn + 1], [$this->zone($ice), $this->hands()[0]]);
    }

    /** Suspended, each time counter that comes off, and the last one. */
    public function testTimeCounters(): void
    {
        $each = $this->made(0, 'Creature — Wurm', "Suspend 2—{0}\nWhenever a time counter is removed from CARDNAME while it's exiled, you gain 1 life.\nWhen the last time counter is removed from CARDNAME while it's exiled, draw a card.", ['manaCost' => '{8}', 'power' => '3', 'toughness' => '3'], GameObject::HAND);
        $this->game->suspend(0, $each);
        $this->restore();
        $this->passUntil(Step::Draw, 3);
        $this->settle();
        $this->assertSame([21, 1], [$this->life(0), $this->counters($each, 'time')]);
        $drawn = $this->hands()[0];
        $this->passUntil(Step::Upkeep, 5);
        while (count($this->game->stack) > 0) {
            $this->resolveOne();
        }
        $this->assertSame([22, $drawn + 1], [$this->life(0), $this->hands()[0]]);
    }

    /** `Whenever CARDNAME crews a Vehicle, that Vehicle gains first strike until end of turn.` */
    public function testCrews(): void
    {
        $car = $this->made(0, 'Artifact — Vehicle', "Crew 2\nWhenever CARDNAME becomes crewed for the first time each turn, draw a card.", ['power' => '4', 'toughness' => '4']);
        $driver = $this->creature(0, 'Whenever CARDNAME crews a Vehicle, that Vehicle gets +1/+1 and gains first strike until end of turn.');
        $other = $this->creature(0, 'Whenever CARDNAME saddles a Mount, you lose 5 life.');
        [$drawn] = $this->hands();
        $this->game->objects[$other]->tapped = true;
        $this->game->activate(0, $car, 0, []);
        $this->assertTrue($this->game->objects[$driver]->tapped);
        $this->settle();
        $this->assertTrue($this->game->isCreature($this->game->objects[$car]));
        $this->assertSame(5, $this->game->power($this->game->objects[$car]));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$car], 'first strike'));
        $this->assertSame($drawn + 1, $this->hands()[0]);
        $this->game->objects[$other]->tapped = false;
        $this->game->activate(0, $car, 0, []);
        $this->settle();
        $this->assertSame([20, $drawn + 1], [$this->life(0), $this->hands()[0]], 'Crewed twice, but this counts the first.');
    }

    /** During your main phase only. */
    public function testSaddles(): void
    {
        $mount = $this->creature(0, 'Saddle 2', 3, 3, 'Creature — Horse Mount');
        $rider = $this->creature(0, 'Whenever CARDNAME saddles a Mount or crews a Vehicle during your main phase, that Mount or Vehicle gains flying until end of turn.');
        $this->game->activate(0, $mount, 0, []);
        $this->settle();
        $this->assertTrue($this->game->objects[$rider]->tapped);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$mount], 'flying'));
    }

    /** `Whenever CARDNAME becomes unattached from a permanent, sacrifice that permanent.`: moved, off, or gone. */
    public function testUnattached(): void
    {
        $gear = $this->made(0, 'Artifact — Equipment', "Whenever CARDNAME becomes unattached from a permanent, sacrifice that permanent.\nEquipped creature gets +3/+2.\nEquip {0}");
        [$one, $two] = [$this->creature(0), $this->creature(0)];
        $this->game->activate(0, $gear, 0, ["o:{$one}"]);
        $this->settle();
        $this->assertSame(5, $this->game->power($this->game->objects[$one]));
        $this->game->activate(0, $gear, 0, ["o:{$two}"]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($one), $this->zone($two)]);
        $this->restore();
        $this->does('Destroy target artifact.', ["o:{$gear}"], 1);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($two), 'Also as it leaves the battlefield itself.');
    }

    /** Whose spell or ability it was that made its owner discard it. */
    public function testDiscarded(): void
    {
        $text = "When a spell or ability an opponent controls causes you to discard CARDNAME, return it to your hand.\nWhen you discard CARDNAME, you gain 3 life.";
        $theirs = $this->made(0, 'Creature — Rhino', $text, ['power' => '3', 'toughness' => '6'], GameObject::HAND);
        $this->does('Target player discards a card.', ['p:0'], 1);
        if ($this->game->choiceAwaiting() !== null) {
            $this->game->discard(0, [$theirs]);
            $this->settle();
        }
        $this->assertSame([GameObject::HAND, 23], [$this->zone($theirs), $this->life(0)]);
        $this->does('Discard a card.');
        $this->assertSame([GameObject::GRAVEYARD, 26], [$this->zone($theirs), $this->life(0)], 'Not when it is their own.');
    }

    /** `Whenever you tap an untapped creature an opponent controls, …` */
    public function testTapped(): void
    {
        $watch = $this->creature(0, 'Whenever you tap an untapped creature an opponent controls, put a +1/+1 counter on CARDNAME.');
        [$mine, $theirs] = [$this->creature(0), $this->creature(1)];
        $this->does('Tap target creature.', ["o:{$mine}"]);
        $this->assertSame(0, $this->counters($watch));
        $this->does('Tap target creature.', ["o:{$theirs}"]);
        $this->assertSame(1, $this->counters($watch));
        $this->does('Tap target creature.', ["o:{$theirs}"]);
        $this->assertSame(1, $this->counters($watch), 'It was tapped already.');
        $this->does('Untap target creature.', ["o:{$theirs}"]);
        $this->does('Tap target creature.', ["o:{$theirs}"], 1);
        $this->assertSame(1, $this->counters($watch), 'They tapped it themselves.');
    }

    /** `Whenever a spell or ability you control counters a spell, …` */
    public function testCounters(): void
    {
        $watch = $this->creature(0, 'Whenever a spell or ability you control counters a spell, put a +1/+1 counter on CARDNAME.');
        foreach ([[1, 0, 1], [0, 1, 1]] as [$caster, $answer, $has]) {
            $spell = $this->made($caster, 'Sorcery', 'You gain 5 life.', [], GameObject::HAND);
            $counter = $this->made($answer, 'Instant', 'Counter target spell.', [], GameObject::HAND);
            [$this->game->active, $this->game->priority] = [$caster, $caster];
            $this->game->cast($caster, $spell, 0, []);
            $this->game->priority = $answer;
            $this->game->cast($answer, $counter, 0, ['s:'.$this->game->stack[0]['id']]);
            $this->settle();
            $this->assertSame([GameObject::GRAVEYARD, 20], [$this->zone($spell), $this->life($caster)]);
            $this->assertSame($has, $this->counters($watch));
        }
    }

    /** `When CARDNAME becomes plotted, …`, `Whenever you play a land from exile or cast a spell from exile, …` */
    public function testPlotted(): void
    {
        $watch = $this->creature(0, 'Whenever you play a land from exile or cast a spell from exile, put a +1/+1 counter on CARDNAME.');
        $plotted = $this->made(0, 'Creature — Varmint', "Plot {0}\nWhen CARDNAME becomes plotted, it deals 2 damage to any target.", ['manaCost' => '{4}', 'power' => '3', 'toughness' => '3'], GameObject::HAND);
        $this->game->plot(0, $plotted);
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->settle();
        $this->assertSame([GameObject::EXILE, 18, 0], [$this->zone($plotted), $this->life(1), $this->counters($watch)]);
        $hand = $this->made(0, 'Land', '', [], GameObject::HAND);
        $this->game->playLand(0, $hand);
        $this->settle();
        $this->assertSame(0, $this->counters($watch), 'A land from the hand.');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->game->cast(0, $plotted, 0, [], 'pl');
        $this->settle();
        $this->assertSame(1, $this->counters($watch));
        $land = $this->made(0, 'Land', '', [], GameObject::LIBRARY);
        $this->does('Exile the top card of your library. You may play that card this turn.');
        $this->assertSame(GameObject::EXILE, $this->zone($land));
        $this->game->playLand(0, $land);
        $this->settle();
        $this->assertSame(2, $this->counters($watch));
    }

    /** `Whenever CARDNAME and at least one other Warrior attack, …` */
    public function testTogether(): void
    {
        $leader = $this->creature(0, 'Whenever CARDNAME and at least one other Warrior attack, put a +1/+1 counter on CARDNAME.', type: 'Creature — Human Warrior');
        [$warrior, $bear] = [$this->creature(0, type: 'Creature — Warrior'), $this->creature(0)];
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$leader, $bear]);
        $this->settle();
        $this->assertSame(0, $this->counters($leader));
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$warrior, $bear]);
        $this->settle();
        $this->assertSame(0, $this->counters($leader), 'Not without it.');
        $this->passUntil(Step::DeclareAttackers, 5);
        $this->game->declareAttackers(0, [$leader, $warrior]);
        $this->settle();
        $this->assertSame(1, $this->counters($leader));
    }

    /** What is dealt at once by one source, by what is no creature, and by another than this. */
    public function testDamage(): void
    {
        $pain = $this->made(0, 'Enchantment', 'Whenever an opponent is dealt 3 or more damage by a single source, that player loses 1 life.');
        $talon = $this->made(0, 'Artifact', 'Whenever a source you control other than CARDNAME deals damage to an opponent, put a charge counter on CARDNAME.');
        $tamanoa = $this->creature(0, 'Whenever a noncreature source you control deals damage, you gain that much life.');
        $this->does('CARDNAME deals 2 damage to target player.', ['p:1']);
        $this->assertSame([22, 18, 1], [$this->life(0), $this->life(1), $this->counters($talon, 'charge')]);
        $this->does('CARDNAME deals 3 damage to target player.', ['p:1']);
        $this->assertSame([25, 14, 2], [$this->life(0), $this->life(1), $this->counters($talon, 'charge')]);
        $this->does('CARDNAME deals 3 damage to target player.', ['p:0'], 1);
        $this->assertSame([22, 14, 2], [$this->life(0), $this->life(1), $this->counters($talon, 'charge')]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($pain));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($tamanoa));
    }

    /** `Whenever combat damage is dealt to you, …`: once, however many creatures deal it. */
    public function testDealtTogether(): void
    {
        $watch = $this->creature(0, 'Whenever combat damage is dealt to you or a planeswalker you control, put a +1/+1 counter on CARDNAME.');
        $this->game->objects[$watch]->tapped = true;
        [$one, $two] = [$this->creature(1), $this->creature(1)];
        $this->does('CARDNAME deals 1 damage to target player.', ['p:0'], 1);
        $this->assertSame(0, $this->counters($watch));
        $this->passUntil(Step::DeclareAttackers, 2);
        $this->game->declareAttackers(1, [$one, $two]);
        $this->passUntil(Step::EndCombat);
        $this->settle();
        $this->assertSame([15, 1], [$this->life(0), $this->counters($watch)]);
    }

    /** `Whenever you cast a spell you don't own, …`, `… another spell that has flash, …` */
    public function testWhichSpell(): void
    {
        $owner = $this->creature(0, "Whenever you cast a spell you don't own, put a +1/+1 counter on CARDNAME.");
        $flash = $this->creature(0, 'Whenever you cast another spell that has flash, put a +1/+1 counter on CARDNAME.');
        $this->does('You gain 1 life.');
        $this->assertSame([0, 0], [$this->counters($owner), $this->counters($flash)]);
        $this->does('Flash', type: 'Creature — Bear', more: ['power' => '1', 'toughness' => '1']);
        $this->assertSame([0, 1], [$this->counters($owner), $this->counters($flash)]);
        $theirs = $this->made(1, 'Instant', 'You gain 1 life.', [], GameObject::LIBRARY);
        $this->does("Exile the top card of target opponent's library. You may cast that card this turn.", ['p:1']);
        $play = array_values(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $theirs))[0];
        $this->game->cast(0, $theirs, 0, [], $play['how']);
        $this->settle();
        $this->assertSame([1, 1], [$this->counters($owner), $this->counters($flash)]);
    }

    /** `Whenever a creature you control with power equal to its toughness attacks, …` */
    public function testSquare(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control with power equal to its toughness attacks, it gains trample until end of turn.');
        [$square, $tall] = [$this->creature(0, '', 3, 3), $this->creature(0, '', 2, 3)];
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$square, $tall]);
        $this->settle();
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$square], 'trample'));
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$tall], 'trample'));
    }

    /** `At the beginning of your next main phase, …`, and of the next first one. */
    public function testLaterMainPhase(): void
    {
        $this->does("You gain 1 life. At the beginning of your next main phase, you gain 2 life.");
        $this->does('You gain 4 life. At the beginning of your next first main phase, you gain 8 life.');
        $this->restore();
        $this->assertSame(25, $this->life(0));
        $this->passUntil(Step::End);
        $this->assertSame(27, $this->life(0));
        $this->passUntil(Step::End, 2);
        $this->assertSame(27, $this->life(0), 'Not in the turn of the opponent.');
        $this->passUntil(Step::End, 3);
        $this->assertSame(35, $this->life(0));
    }

    /** `When CARDNAME enters and at the beginning of your upkeep, …` */
    public function testTwoMoments(): void
    {
        $this->does('When CARDNAME enters and at the beginning of your upkeep, you gain 1 life.', type: 'Enchantment');
        $this->assertSame(21, $this->life(0));
        $this->passUntil(Step::Draw, 3);
        $this->assertSame(22, $this->life(0));
    }

    /** `Whenever CARDNAME evolves, …`, `Whenever a creature you control exploits a nontoken creature, …`, `… fights, …` */
    public function testDeeds(): void
    {
        $krasis = $this->creature(0, "Evolve\nWhenever CARDNAME evolves, you gain 1 life.", 1, 1);
        $this->made(0, 'Enchantment', "Whenever a creature you control exploits a nontoken creature, you gain 10 life.\nWhenever a creature you control fights, draw a card.");
        $this->does('', type: 'Creature — Bear', more: ['power' => '2', 'toughness' => '2']);
        $this->assertSame([1, 21], [$this->counters($krasis), $this->life(0)]);
        $this->does('', type: 'Creature — Bear', more: ['power' => '1', 'toughness' => '1']);
        $this->assertSame(21, $this->life(0), 'Not a bigger one.');
        $foe = $this->creature(1, '', 1, 1);
        [$drawn] = $this->hands();
        $this->does('Target creature you control fights target creature an opponent controls.', ["o:{$krasis}", "o:{$foe}"]);
        $this->assertSame([GameObject::GRAVEYARD, $drawn + 1], [$this->zone($foe), $this->hands()[0]]);
        $this->does('Exploit', type: 'Creature — Zombie', more: ['power' => '9', 'toughness' => '9']);
        $this->assertSame(32, $this->life(0), 'It evolves once more, too.');
    }
}
