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
 * Conditions about what happened earlier this turn.
 *
 * @covers \MTGPocket\Game\ConditionText
 * @covers \MTGPocket\Game\Game
 */
final class ThisTurnTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->lands(0, 'Forest', 8);
    }

    private function creature(int $seat, int $power, int $toughness, string $text = ''): int
    {
        return $this->made($seat, 'Creature — Elf', $text, ['power' => (string) $power, 'toughness' => (string) $toughness]);
    }

    private function cast(int $seat, string $text, array $targets = [], string $type = 'Instant'): int
    {
        $card = $this->made($seat, $type, $text, zone: GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $card, 0, $targets);
        $this->settle();
        $this->restore();

        return $card;
    }

    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    /** A permanent that gets a counter in each end step `if …`. */
    private function witness(string $if): int
    {
        return $this->made(0, 'Artifact', "At the beginning of each end step, if {$if}, put a +1/+1 counter on CARDNAME.");
    }

    /** `if CARDNAME dealt damage to an opponent this turn`: not to a creature, and not another one. */
    public function testItDealtDamageToAnOpponent(): void
    {
        $text = 'At the beginning of each end step, if CARDNAME dealt damage to an opponent this turn, put a +1/+1 counter on CARDNAME.';
        [$dervish, $other, $blocker] = [$this->creature(0, 1, 3, $text), $this->creature(0, 1, 3, $text), $this->creature(1, 0, 4)];
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$dervish, $other]);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$blocker => $other]);
        $this->passUntil(Step::End);
        $this->settle();

        $this->assertSame([1, 0], [$this->counters($dervish), $this->counters($other)]);
    }

    /** `if 4 or more damage was dealt to it this turn`: all of it together. */
    public function testHowMuchDamageItWasDealt(): void
    {
        foreach ([[2, 1, 0], [2, 2, 3]] as [$one, $other, $drawn]) {
            $zubera = $this->creature(0, 1, 3, 'When CARDNAME dies, if 4 or more damage was dealt to it this turn, draw three cards.');
            $hand = count($this->game->players[0]->hand);
            $this->cast(0, "CARDNAME deals {$one} damage to target creature.", ["o:{$zubera}"]);
            $this->cast(0, "CARDNAME deals {$other} damage to target creature.", ["o:{$zubera}"]);

            $this->assertSame(GameObject::GRAVEYARD, $this->zone($zubera));
            $this->assertSame($hand + $drawn, count($this->game->players[0]->hand));
        }
    }

    /** What other objects and players did. */
    public function testWhatHappenedBefore(): void
    {
        $theirs = $this->creature(1, 1, 4);
        $mine = $this->creature(0, 1, 4);
        $witnesses = array_map($this->witness(...), [
            'counter' => 'a +1/+1 counter was put on a permanent under your control this turn',
            'discard' => 'a player discarded a card this turn',
            'exile' => 'one or more cards were put into exile this turn',
            'excess' => 'a creature or planeswalker an opponent controlled was dealt excess damage this turn',
            'wreck' => 'an enchantment was put into your graveyard from the battlefield this turn',
            'loyal' => "you didn't activate a loyalty ability of a planeswalker this turn",
            'play' => "you didn't play a card from exile this turn",
        ]);
        $now = function () use ($witnesses): array {
            $met = new \ReflectionMethod($this->game, 'conditionMet');
            $found = array_map(fn (int $id) => $met->invoke($this->game, $this->game->objects[$id]->definition()->triggered[0]['if'], $this->game->objects[$id], 0), $witnesses);

            return array_keys(array_filter($found));
        };
        $this->assertSame(['loyal', 'play'], $now());
        $this->cast(0, 'Put a +1/+1 counter on target creature.', ["o:{$theirs}"]);
        $this->assertSame(['loyal', 'play'], $now());
        $this->cast(0, 'Put a +1/+1 counter on target creature.', ["o:{$mine}"]);
        $this->assertSame(['counter', 'loyal', 'play'], $now());
        $this->hand(1, 'Forest');
        $this->cast(0, 'Target player discards a card.', ['p:1']);
        $this->assertContains('discard', $now());
        $this->assertNotContains('excess', $now());
        $this->cast(0, 'CARDNAME deals 9 damage to target creature.', ["o:{$theirs}"]);
        $this->assertContains('excess', $now());
        $enchantment = $this->made(0, 'Enchantment', 'Flash');
        $this->assertNotContains('wreck', $now());
        $this->cast(0, 'Destroy target enchantment.', ["o:{$enchantment}"]);
        $this->assertContains('wreck', $now());
        $this->assertNotContains('exile', $now());
        $this->cast(0, 'Exile target creature.', ["o:{$mine}"]);
        $this->assertContains('exile', $now());
        $walker = $this->made(0, 'Planeswalker — Jace', '[+1]: Draw a card.', ['loyalty' => '3']);
        $this->game->priority = 0;
        $this->game->activate(0, $walker, 0);
        $this->settle();
        $this->assertNotContains('loyal', $now());
    }

    /** `Whenever a land enters under an opponent's control, if that player had another land enter …`: the second, not the first. */
    public function testAnotherLand(): void
    {
        $this->made(1, 'Creature — Elemental', "Whenever a land enters under an opponent's control, if that player had another land enter the battlefield under their control this turn, CARDNAME deals 3 damage to that player.", ['power' => '2', 'toughness' => '1']);
        $this->passUntil(Step::PrecombatMain, 3);
        foreach ([20, 17] as $life) {
            $this->cast(0, 'Search your library for a basic land card, put it onto the battlefield, then shuffle.', type: 'Sorcery');
            if ($this->game->pendingChoice !== null) {
                $this->game->choosePick(0, $this->game->pendingChoice['id'], $this->game->pendingChoice['cards'][0]);
                $this->settle();
            }

            $this->assertSame($life, $this->life(0));
        }
    }

    /** `If this ability has been activated four or more times this turn, sacrifice CARDNAME …` */
    public function testHowOftenAnAbilityWasActivated(): void
    {
        foreach ([3 => GameObject::BATTLEFIELD, 4 => GameObject::GRAVEYARD] as $times => $zone) {
            $whelp = $this->creature(0, 2, 3, '{0}: CARDNAME gets +1/+0 until end of turn. If this ability has been activated four or more times this turn, sacrifice CARDNAME at the beginning of the next end step.');
            for ($i = 0; $i < $times; $i++) {
                $this->game->priority = 0;
                $this->game->activate(0, $whelp, 0);
                $this->settle();
            }
            $whelps[$whelp] = $zone;
        }
        $this->passUntil(Step::End);
        $this->settle();

        $this->assertSame($whelps, array_combine(array_keys($whelps), array_map($this->zone(...), array_keys($whelps))));
    }

    /** `At end of combat, if CARDNAME attacked or blocked this combat, …` */
    public function testThisCombat(): void
    {
        $text = 'At end of combat, if CARDNAME attacked or blocked this combat, put a velocity counter on it. Then if it has two or more velocity counters on it, sacrifice it.';
        [$one, $idle] = [$this->creature(0, 2, 3, $text), $this->creature(0, 2, 3, $text)];
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$one]);
        $this->passUntil(Step::End);

        $this->assertSame([1, 0], [$this->counters($one, 'velocity'), $this->counters($idle, 'velocity')]);
    }
}
