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
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Attacking planeswalkers and battles, Sieges and what becomes of them, and doubled power.
 *
 * @covers \MTGPocket\Game\Battles
 * @covers \MTGPocket\Game\Combat
 */
final class BattlesTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function does(string $text, array $targets = [], int $seat = 0, array $more = []): int
    {
        $id = $this->made($seat, 'Instant', $text, $more, GameObject::HAND);
        $this->assertSame([], $this->game->objects[$id]->printed()->unsupported);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, $targets);
        $this->settle();

        return $id;
    }

    private function creature(int $seat, int $power = 2, int $toughness = 2, string $text = ''): int
    {
        $id = $this->made($seat, 'Creature — Bear', $text, ['power' => (string) $power, 'toughness' => (string) $toughness, 'manaCost' => '{2}']);
        $this->game->objects[$id]->summoningSick = false;
        $this->game->objects[$id]->sick = false;

        return $id;
    }

    private function walker(int $seat, int $loyalty = 4): int
    {
        return $this->made($seat, 'Planeswalker — Jace', '[−1]: Draw a card.', ['loyalty' => (string) $loyalty]);
    }

    /** A Siege whose back is what is given. */
    private function siege(int $seat, array $back = ['type' => 'Creature — Angel', 'text' => 'Flying', 'power' => '4', 'toughness' => '4'], int $defense = 4, string $text = 'When this Siege enters, you gain 1 life.', string $zone = GameObject::BATTLEFIELD): int
    {
        return $this->made($seat, 'Battle — Siege', $text, ['defense' => (string) $defense, 'manaCost' => '{0}', 'layout' => 'transform', 'back' => $back + ['name' => 'What Came After', 'manaCost' => '']], $zone);
    }

    /** Resolves what is on the stack up to the offer to cast a defeated Siege, and says how it can be cast. */
    private function offered(int $siege): array
    {
        for ($i = 0; $i < 9 && ($this->game->stack[0]['effects'][0]['type'] ?? null) !== 'offered'; $i++) {
            $this->resolveOne();
        }
        $this->restore();

        return array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $siege), 'how');
    }

    private function burn(int $siege, int $damage): void
    {
        $id = $this->made(0, 'Instant', "CARDNAME deals {$damage} damage to target player or battle.", [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $id, 0, ["o:{$siege}"]);
    }

    private function attack(array $ids, array $at = []): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids, $at);
        $this->settle();
    }

    private function hit(array $blocks = []): void
    {
        for ($i = 0; $i < 9 && $this->game->step !== Step::PostcombatMain && $this->game->choiceAwaiting() === null; $i++) {
            if ($this->game->decision(1) === 'block') {
                $this->game->declareBlockers(1, $blocks);
                $this->restore();
            } elseif ($this->game->stack !== [] && $this->game->step === Step::CombatDamage) {
                break;
            } else {
                $this->resolveOne();
            }
        }
    }

    public function testAttackingAPlaneswalker(): void
    {
        [$first, $second, $third] = [$this->creature(0, 3, 3), $this->creature(0), $this->creature(0)];
        [$theirs, $mine] = [$this->walker(1), $this->walker(0)];
        $this->passUntil(Step::DeclareAttackers);
        $this->assertSame([$theirs], $this->game->attackTargets());
        foreach ([$mine, $first] as $wrong) {
            try {
                $this->game->declareAttackers(0, [$first], [$first => $wrong]);
                $this->fail('That was accepted.');
            } catch (GameException $e) {
                $this->assertStringContainsString('cannot be attacked', $e->getMessage());
            }
        }
        $this->game->declareAttackers(0, [$first, $second, $third], [$first => $theirs, $second => $theirs]);
        $this->restore();
        $this->assertSame([$theirs, null], [$this->game->attackedBy($first)->id, $this->game->attackedBy($third)]);
        $this->hit([$this->creatureThatBlocks() => $second]);
        $this->assertSame([1, 18], [$this->game->objects[$theirs]->counter('loyalty'), $this->life(1)]);
    }

    private function creatureThatBlocks(): int
    {
        return $this->creature(1, 0, 9);
    }

    public function testAPlaneswalkerThatDiesOrLeaves(): void
    {
        [$first, $second] = [$this->creature(0, 5, 5), $this->creature(0, 2, 2, 'Trample')];
        [$jace, $other] = [$this->walker(1), $this->walker(1)];
        $this->attack([$first, $second], [$first => $jace, $second => $other]);
        $this->does("Return target planeswalker to its owner's hand.", ["o:{$other}"], 0);
        $this->hit();
        // Nothing goes on to the player.
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, 20], [$this->zone($jace), $this->zone($other), $this->life(1)]);
    }

    public function testTrampleOverABlocker(): void
    {
        $first = $this->creature(0, 5, 5, 'Trample');
        $jace = $this->walker(1, 6);
        $wall = $this->creature(1, 0, 2);
        $this->attack([$first], [$first => $jace]);
        $this->hit([$wall => $first]);
        $this->assertSame([3, 20], [$this->game->objects[$jace]->counter('loyalty'), $this->life(1)]);
    }

    public function testWhoHearsOfIt(): void
    {
        $first = $this->creature(0, 1, 1, 'Whenever CARDNAME deals combat damage to a player, you gain 1 life.');
        $second = $this->creature(0, 1, 1, 'Whenever CARDNAME deals combat damage to a player or planeswalker, you gain 10 life.');
        $third = $this->creature(0, 1, 1, 'Whenever CARDNAME attacks a battle, you gain 100 life.');
        $jace = $this->walker(1, 9);
        $this->made(1, 'Enchantment', 'Whenever a creature attacks you, you gain 1 life.');
        $this->made(1, 'Enchantment', 'Whenever a creature attacks you or a planeswalker you control, you gain 10 life.');
        $this->attack([$first, $second, $third], [$first => $jace, $second => $jace]);
        while ($this->game->choiceAwaiting() !== null) {
            $this->game->chooseNextTrigger($this->game->choiceAwaiting()['seat'], $this->game->choiceAwaiting()['id'], $this->game->choiceAwaiting()['options'][0]);
            $this->settle();
        }
        // Three attacks, one of them on the player.
        $this->assertSame([20, 51], [$this->life(0), $this->life(1)]);
        $this->hit();
        $this->settle();
        $this->assertSame([30, 50], [$this->life(0), $this->life(1)]);
    }

    public function testASiegeIsAttackedByItsControllerAndDefeated(): void
    {
        $first = $this->creature(0, 4, 4);
        $siege = $this->siege(0, zone: GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $siege, 0, []);
        $this->settle();
        $this->assertSame([21, 4], [$this->life(0), $this->game->objects[$siege]->counter('defense')]);
        $theirs = $this->siege(1);
        $this->attack([$first], [$first => $siege]);
        $this->assertSame([$siege], $this->game->attackTargets());
        $this->assertNotContains($theirs, $this->game->attackTargets());
        $this->hit();
        $this->assertSame([20, GameObject::BATTLEFIELD], [$this->life(1), $this->zone($siege)]);
        // Exiled, and cast transformed for free, or not at all.
        $plays = $this->offered($siege);
        $this->assertSame(GameObject::EXILE, $this->zone($siege));
        $this->assertCount(1, $plays);
        $this->assertStringContainsString('bk', $plays[0]);
        $this->game->cast(0, $siege, 0, [], $plays[0]);
        $this->settle();
        $angel = $this->game->objects[$siege];
        $this->assertSame([GameObject::BATTLEFIELD, 'What Came After', 4, true, 0], [$angel->zone, $angel->name(), $this->game->power($angel), $angel->transformed, $angel->counter('defense')]);
        $this->assertFalse($this->game->canCast(0, $siege, 'bk'));
        // It turns back into a battle with no defense, which is put into the graveyard.
        $this->does("Return target creature to its owner's hand.", ["o:{$siege}"]);
        $this->assertSame([GameObject::HAND, 'Battle'], [$this->zone($siege), $this->game->objects[$siege]->definition()->types[0]]);
        $this->assertFalse($this->game->canCast(0, $siege, 'bk'));
    }

    public function testADefeatedSiegeThatIsNotCastStaysInExile(): void
    {
        $siege = $this->siege(0);
        $this->burn($siege, 4);
        $this->assertNotSame([], $this->offered($siege));
        $this->resolveOne();
        $this->restore();
        $this->assertSame([GameObject::EXILE, []], [$this->zone($siege), array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $siege)]);
    }

    public function testASorceryOnTheBack(): void
    {
        $siege = $this->siege(0, ['type' => 'Sorcery', 'text' => 'You gain 7 life.', 'name' => 'Awaken']);
        $this->burn($siege, 5);
        $how = $this->offered($siege)[0];
        $this->game->cast(0, $siege, 0, [], $how);
        $this->settle();
        $this->assertSame([27, GameObject::GRAVEYARD], [$this->life(0), $this->zone($siege)]);
    }

    public function testABattleWithoutASiegeAbility(): void
    {
        $battle = $this->made(1, 'Battle', '', ['defense' => '2']);
        $this->does('CARDNAME deals 1 damage to target battle.', ["o:{$battle}"]);
        $this->assertSame(1, $this->game->objects[$battle]->counter('defense'));
        $this->does('CARDNAME deals 1 damage to target battle.', ["o:{$battle}"]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($battle));
    }

    public function testDoubledPower(): void
    {
        [$bear, $other] = [$this->creature(0, 2, 3), $this->creature(0, 1, 4)];
        $this->does('Double the power and toughness of target creature you control until end of turn.', ["o:{$bear}"]);
        $of = fn (int $id) => [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
        $this->assertSame([[4, 6], [1, 4]], [$of($bear), $of($other)]);
        $this->does('Double the power of each creature you control until end of turn.');
        $this->restore();
        $this->assertSame([[8, 6], [2, 4]], [$of($bear), $of($other)]);
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame([2, 3], $of($bear));
    }

    public function testCardsWithAnAdventureAndColorsCounted(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you cast a creature spell that has an Adventure, you gain 1 life.');
        foreach (['adventure' => 21, 'normal' => 21] as $layout => $life) {
            $id = $this->made(0, 'Creature — Bear', '', ['manaCost' => '{0}', 'power' => '1', 'toughness' => '1', 'layout' => $layout], GameObject::HAND);
            $this->game->priority = 0;
            $this->game->cast(0, $id, 0, []);
            $this->settle();
            $this->assertSame($life, $this->life(0));
        }
        [$two, $three] = [$this->made(1, 'Artifact', '', ['colors' => ['W', 'U']]), $this->made(1, 'Artifact', '', ['colors' => ['W', 'U', 'B']])];
        $this->does("Exile target nonland permanent an opponent controls that isn't exactly two colors.", ["o:{$three}"]);
        $this->expectException(GameException::class);
        $this->does("Exile target nonland permanent an opponent controls that isn't exactly two colors.", ["o:{$two}"]);
    }

    /** @dataProvider unread */
    public function testUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Nobody', 'type' => 'Creature — Bear', 'text' => $text, 'manaCost' => '{0}', 'power' => '1', 'toughness' => '1']))->unsupported);
    }

    public static function unread(): array
    {
        return array_map(fn (string $text) => [$text], [
            "CARDNAME can't attack planeswalkers.",
            'Whenever CARDNAME attacks a pocket, draw a card.',
            'Whenever CARDNAME attacks, double its luck until end of turn.',
            'Whenever CARDNAME attacks, double its power.',
        ]);
    }
}
