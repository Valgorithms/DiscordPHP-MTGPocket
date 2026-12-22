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
 * What happened to a permanent or a card this turn, Cases, when a spell may be cast, and damage that several creatures deal.
 *
 * @covers \MTGPocket\Game\ObjectText
 * @covers \MTGPocket\Game\ObjectSelection
 * @covers \MTGPocket\Game\CompoundText
 */
final class ThisTurnTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function does(string $text, array $targets = [], int $seat = 0): int
    {
        $id = $this->made($seat, 'Instant', $text, [], GameObject::HAND);
        $this->assertSame([], $this->game->objects[$id]->printed()->unsupported);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, $targets);
        $this->settle();

        return $id;
    }

    private function refuses(string $text, array $targets): void
    {
        try {
            $this->does($text, $targets);
            $this->fail('That was accepted.');
        } catch (GameException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    private function creature(int $seat, int $power = 2, int $toughness = 2, string $text = '', string $zone = GameObject::BATTLEFIELD, array $more = []): int
    {
        return $this->made($seat, 'Creature — Bear', $text, $more + ['power' => (string) $power, 'toughness' => (string) $toughness, 'manaCost' => '{2}'], $zone);
    }

    /** @return string[] */
    private function zones(int ...$ids): array
    {
        return array_map($this->zone(...), $ids);
    }

    public function testDealtDamageThisTurn(): void
    {
        [$hurt, $well] = [$this->creature(1, 2, 5), $this->creature(1)];
        $destroy = 'Destroy target creature that was dealt damage this turn.';
        $this->refuses($destroy, ["o:{$hurt}"]);
        $this->does('CARDNAME deals 1 damage to target creature.', ["o:{$hurt}"]);
        $this->restore();
        $this->refuses($destroy, ["o:{$well}"]);
        $this->does($destroy, ["o:{$hurt}"]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones($hurt, $well));
    }

    public function testNotOnceTheTurnIsOver(): void
    {
        $hurt = $this->creature(1, 2, 5);
        $this->does('CARDNAME deals 1 damage to target creature.', ["o:{$hurt}"]);
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->refuses('Destroy target creature that was dealt damage this turn.', ["o:{$hurt}"]);
    }

    public function testOneThatLeftIsAnotherWhenItReturns(): void
    {
        $hurt = $this->creature(1, 2, 5);
        $this->does('CARDNAME deals 1 damage to target creature.', ["o:{$hurt}"]);
        $this->does("Exile target creature, then return it to the battlefield under its owner's control.", ["o:{$hurt}"]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($hurt));
        $this->refuses('Destroy target creature that was dealt damage this turn.', ["o:{$hurt}"]);
        $this->does('Destroy target creature that entered this turn.', ["o:{$hurt}"]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($hurt));
    }

    public function testIfItWasDealtDamage(): void
    {
        [$hurt, $well] = [$this->creature(1, 2, 5), $this->creature(1)];
        $this->does('CARDNAME deals 1 damage to target creature.', ["o:{$hurt}"]);
        $text = 'Exile target creature. If it was dealt damage this turn, you gain 3 life.';
        $this->does($text, ["o:{$well}"]);
        $this->assertSame(20, $this->life(0));
        $this->does($text, ["o:{$hurt}"]);
        $this->assertSame(23, $this->life(0));
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], $this->zones($hurt, $well));
    }

    public function testWhatDealtDamageAndToWhom(): void
    {
        [$biter, $pinger, $idle] = [$this->creature(1, 3, 3), $this->creature(1, 1, 1, '{T}: CARDNAME deals 1 damage to target player.'), $this->creature(1)];
        $mine = $this->creature(0, 1, 9);
        $this->does('Target creature you control fights target creature you don\'t control.', ["o:{$mine}", "o:{$biter}"]);
        $this->game->objects[$pinger]->summoningSick = false;
        $this->game->priority = 1;
        $this->game->activate(1, $pinger, 0, ['p:0']);
        $this->settle();
        $this->restore();
        // Damage to a creature of yours is not damage to you.
        $this->does('Destroy all creatures that dealt damage to you this turn.');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones($biter, $pinger, $idle, $mine));
        $this->does("Return each creature that dealt damage this turn to its owner's hand.");
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD, GameObject::HAND], $this->zones($biter, $idle, $mine));
    }

    public function testCardsPutThereThisTurn(): void
    {
        $old = $this->creature(0, 2, 2, '', GameObject::GRAVEYARD);
        [$died, $discarded, $land] = [$this->creature(0), $this->creature(0, 2, 2, '', GameObject::HAND), $this->hand(0, 'Forest')];
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->does('Destroy target creature.', ["o:{$died}"]);
        $this->does('Discard your hand.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zones($died, $discarded, $land));
        $this->does('Return to the battlefield all creature cards in your graveyard that were put there from the battlefield this turn.');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zones($died, $discarded, $old));
        $this->does('Return to your hand all creature cards in your graveyard that were put there from anywhere this turn.');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND, GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zones($died, $discarded, $old, $land));
    }

    public function testDamageDealtToAPlayerThisTurn(): void
    {
        $this->does('CARDNAME deals 4 damage to target player.', ['p:1']);
        $this->does('Target player loses 1 life.', ['p:1']);
        $this->does('Target player loses life equal to the damage already dealt to that player this turn.', ['p:1']);
        $this->assertSame(11, $this->life(1));
    }

    public function testEachCreatureDealsDamage(): void
    {
        [$one, $three, $target] = [$this->creature(0, 1, 1), $this->creature(0, 3, 3, 'Lifelink'), $this->creature(1, 2, 5)];
        $this->does('Each creature you control deals 1 damage to target creature.', ["o:{$target}"]);
        $this->assertSame([2, 21], [$this->game->objects[$target]->damage, $this->life(0)]);
        $this->does('Each creature you control deals damage equal to its power to each opponent.');
        $this->assertSame([16, 24], [$this->life(1), $this->life(0)]);
        $this->does('Each creature deals damage to itself equal to its power.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones($one, $three, $target));
        $this->assertSame(4, $this->game->objects[$target]->damage);
    }

    public function testOneOrTwoTargets(): void
    {
        [$one, $two] = [$this->creature(0), $this->creature(1)];
        $text = 'One or two target creatures each get +2/+1 until end of turn.';
        $this->refuses($text, ['-', '-']);
        $this->does($text, ["o:{$one}", '-']);
        $this->assertSame(4, $this->game->power($this->game->objects[$one]));
        $this->does($text, ["o:{$one}", "o:{$two}"]);
        $this->assertSame([6, 4], [$this->game->power($this->game->objects[$one]), $this->game->power($this->game->objects[$two])]);
    }

    public function testCastOnlyThen(): void
    {
        $spell = $this->made(0, 'Instant', "Cast this spell only during combat on your turn.\nYou gain 2 life.", [], GameObject::HAND);
        $this->assertFalse($this->game->canCast(0, $spell));
        $this->passUntil(Step::BeginCombat);
        $this->assertTrue($this->game->canCast(0, $spell));
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame(22, $this->life(0));

        $spell = $this->made(1, 'Instant', "Cast this spell only during the declare attackers step and only if you've been attacked this step.\nYou gain 2 life.", [], GameObject::HAND);
        $attacker = $this->creature(0);
        $this->game->objects[$attacker]->summoningSick = false;
        $this->assertFalse($this->game->canCast(1, $spell));
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        $this->game->priority = 1;
        $this->assertTrue($this->game->canCast(1, $spell));
        $mine = $this->made(0, 'Instant', "Cast this spell only during the declare attackers step and only if you've been attacked this step.\nYou gain 2 life.", [], GameObject::HAND);
        $this->game->priority = 0;
        $this->assertFalse($this->game->canCast(0, $mine));
    }

    public function testCastOnlyIf(): void
    {
        $spell = $this->made(0, 'Creature — Goblin', 'Cast this spell only if a creature died this turn.', ['power' => '5', 'toughness' => '3'], GameObject::HAND);
        $this->assertFalse($this->game->canCast(0, $spell));
        $victim = $this->creature(1);
        $this->does('Destroy target creature.', ["o:{$victim}"]);
        $this->assertTrue($this->game->canCast(0, $spell));
    }

    private function solved(int $case): bool
    {
        return ($this->game->objects[$case]->counters['class'] ?? 1) === 2;
    }

    public function testACaseIsSolvedAtTheEndStep(): void
    {
        $case = $this->made(0, 'Enchantment — Case', "When this Case enters, you gain 1 life.\nTo solve — You control three or more creatures. (If unsolved, solve at the beginning of your end step.)\nSolved — Creatures you control get +1/+0.");
        $this->assertSame([], $this->game->objects[$case]->printed()->unsupported);
        $auditor = $this->creature(0, 2, 2, 'Whenever you solve a Case, you gain 5 life.');
        $bear = $this->creature(0);
        $life = $this->life(0);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertFalse($this->solved($case));

        // Not in an opponent's end step.
        $third = $this->creature(0);
        $this->passUntil(Step::End, $this->game->turn + 1);
        $this->settle();
        $this->assertFalse($this->solved($case));
        $this->assertSame(2, $this->game->power($this->game->objects[$bear]));

        $this->passUntil(Step::End, $this->game->turn + 1);
        $this->settle();
        $this->assertTrue($this->solved($case));
        $this->restore();
        $this->assertSame(3, $this->game->power($this->game->objects[$bear]));
        $this->assertSame($life + 5, $this->life(0));

        // It stays solved, and is not solved again.
        $this->does('Destroy target creature.', ["o:{$third}"]);
        $this->passUntil(Step::End, $this->game->turn + 2);
        $this->settle();
        $this->assertSame($life + 5, $this->life(0));
        $this->assertSame([3, GameObject::BATTLEFIELD], [$this->game->power($this->game->objects[$bear]), $this->zone($auditor)]);
    }

    public function testNotSolvedWhenItIsNoLongerTrue(): void
    {
        $case = $this->made(0, 'Enchantment — Case', "To solve — You control a creature.\nSolved — {1}, Sacrifice this Case: Draw a card.");
        $only = $this->creature(0);
        $this->passUntil(Step::End);
        $this->assertCount(1, $this->game->stack);
        $this->does('Destroy target creature.', ["o:{$only}"]);
        $this->assertFalse($this->solved($case));
        $this->lands(0, 'Forest', 1);
        $this->assertSame([], array_filter($this->game->activatableAbilities(0), fn (array $ability) => $ability[0] === $case));
    }

    public function testWhatASolvedCaseLetsYouDo(): void
    {
        $case = $this->made(0, 'Enchantment — Case', "To solve — Three or more sources you controlled dealt damage this turn.\nSolved — This Case is a 4/4 Gorgon creature with deathtouch and lifelink in addition to its other types.");
        $this->assertSame([], $this->game->objects[$case]->printed()->unsupported);
        $this->does('CARDNAME deals 1 damage to target player. CARDNAME deals 1 damage to target player.', ['p:1', 'p:1']);
        $this->does('CARDNAME deals 1 damage to target player.', ['p:1']);
        $turn = $this->game->turn;
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertFalse($this->solved($case), 'The same source counts once.');
        $this->assertNotContains('Creature', $this->game->objects[$case]->definition()->types);
        $this->passUntil(Step::PrecombatMain, $turn + 2);
        foreach (range(1, 3) as $ignored) {
            $this->does('CARDNAME deals 1 damage to target player.', ['p:1']);
        }
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertTrue($this->solved($case));
        $this->restore();
        $this->assertSame(4, $this->game->power($this->game->objects[$case]));
    }

    /**
     * @dataProvider unread
     */
    public function testUnread(string $type, string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Nobody', 'type' => $type, 'text' => $text, 'manaCost' => '{0}']))->unsupported);
    }

    /** @return array<string, array{string, string}> */
    public static function unread(): array
    {
        return [
            'another deed' => ['Instant', 'Destroy target creature that sang this turn.'],
            'a library' => ['Instant', 'Search your library for a creature card that was dealt damage this turn, put it into your hand, then shuffle.'],
            'solving another way' => ['Enchantment — Case', 'To solve — Three or more creatures are bored.'],
            'no Case' => ['Enchantment', 'To solve — You control a creature.'],
            'solved no Case' => ['Enchantment', 'Solved — Whenever you cast a spell, draw a card.'],
            'another window' => ['Instant', "Cast this spell only while nobody looks.\nDraw a card."],
        ];
    }
}
