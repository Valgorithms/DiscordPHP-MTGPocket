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
 * What planeswalkers and the like say: until your next turn, switched power
 * and toughness, permanents you own, what attacks you.
 *
 * @covers \MTGPocket\Game\LaterText
 * @covers \MTGPocket\Game\Later
 * @covers \MTGPocket\Game\Game
 * @covers \MTGPocket\Game\ObjectText
 */
final class UntilYourNextTurnTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function creature(int $seat, int $power, int $toughness, string $text = ''): int
    {
        return $this->made($seat, 'Creature — Elf', $text, ['power' => (string) $power, 'toughness' => (string) $toughness]);
    }

    private function cast(string $text, array $targets = [], int $seat = 0): int
    {
        $card = $this->made($seat, 'Instant', $text, zone: GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $card, 0, $targets);
        $this->settle();

        return $card;
    }

    private function aim(int $id): string
    {
        return "o:{$id}";
    }

    /** @return array{0: int, 1: int} */
    private function size(int $id): array
    {
        return [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
    }

    private function pick(?int $card): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('pick', $choice['type'] ?? null);
        $this->game->choosePick($choice['seat'], $choice['id'], $card);
        $this->settle();
    }

    /** Attacks on that turn, and what triggers for it. */
    private function attackOn(int $turn, array $attackers, array $at = []): void
    {
        $this->passUntil(Step::DeclareAttackers, $turn);
        $this->game->declareAttackers($this->game->active, $attackers, $at);
        $this->settle();
    }

    public function testAnAbilityWaitsUntilYourNextTurn(): void
    {
        $theirs = $this->creature(1, 3, 3);
        $yours = $this->creature(0, 3, 3);
        $turn = $this->game->turn;
        $this->cast('Until your next turn, whenever a creature attacks you or a planeswalker you control, it gets -1/-0 until end of turn.');
        // Not one that attacks somebody else, but still during the next turn.
        $this->attackOn($turn, [$yours]);
        $this->assertSame([3, 3], $this->size($yours));
        $this->attackOn($turn + 1, [$theirs]);
        $this->assertSame([2, 3], $this->size($theirs));
        // Your next turn began, so it waits no more.
        $this->attackOn($turn + 3, [$theirs]);
        $this->assertSame([3, 3], $this->size($theirs));
    }

    public function testAnAbilityWaitsUntilTheEndOfYourNextTurn(): void
    {
        $yours = $this->creature(0, 1, 1);
        $turn = $this->game->turn;
        $this->cast('Until the end of your next turn, whenever a creature you control attacks, you gain 1 life.');
        $this->attackOn($turn, [$yours]);
        $this->assertSame(21, $this->life(0));
        $this->attackOn($turn + 2, [$yours]);
        $this->assertSame(22, $this->life(0));
        $this->attackOn($turn + 4, [$yours]);
        $this->assertSame(22, $this->life(0));
    }

    public function testOnlyWhatAttacksThePlayerGetsLess(): void
    {
        [$first, $second] = [$this->creature(1, 3, 3), $this->creature(1, 3, 3)];
        $walker = $this->made(0, 'Legendary Planeswalker — Jace', '[+1]: Draw a card.', ['loyalty' => '5']);
        $this->made(0, 'Artifact', 'Whenever one or more creatures attack you, those creatures get -1/-0 until end of turn.');
        $this->attackOn($this->game->turn + 1, [$first, $second], [$second => $walker]);

        $this->assertSame([[2, 3], [3, 3]], [$this->size($first), $this->size($second)]);
    }

    public function testAsManyAsAttack(): void
    {
        [$first, $second] = [$this->creature(0, 1, 1), $this->creature(0, 1, 1)];
        $this->creature(0, 1, 1);
        $this->made(0, 'Artifact', 'Whenever you attack with one or more creatures, you gain that much life.');
        $this->attackOn($this->game->turn, [$first, $second]);

        $this->assertSame(22, $this->life(0));
    }

    public function testNontokenAttackersBringSoldiers(): void
    {
        $this->cast('Create two 1/1 white Cat creature tokens with haste.');
        $tokens = array_values(array_map(fn (GameObject $o) => $o->id, array_filter($this->game->permanents(0), fn (GameObject $o) => in_array('Cat', $o->definition()->subtypes, true))));
        $yours = $this->creature(0, 1, 1);
        $this->cast('Whenever one or more nontoken creatures attack this turn, create that many 1/1 white Soldier creature tokens that are tapped and attacking.');
        $this->attackOn($this->game->turn, [$yours, ...$tokens]);

        $this->assertCount(2, $tokens);
        // Three were declared; one of them is no token.
        $this->assertCount(4, $this->game->attackers);
    }

    public function testSwitchedPowerAndToughness(): void
    {
        $wall = $this->creature(0, 1, 4);
        $this->cast("Switch target creature's power and toughness until end of turn.", [$this->aim($wall)]);
        $this->assertSame([4, 1], $this->size($wall));
        // What it gets is counted before that, whenever it came (rule 613.4d).
        $this->cast('Target creature gets +2/+0 until end of turn.', [$this->aim($wall)]);
        $this->assertSame([4, 3], $this->size($wall));
        $this->cast("Switch target creature's power and toughness until end of turn.", [$this->aim($wall)]);
        $this->assertSame([3, 4], $this->size($wall));
        $this->passUntil(Step::Upkeep, $this->game->turn + 1);
        $this->assertSame([1, 4], $this->size($wall));
    }

    public function testSwitchingANullPowerKillsIt(): void
    {
        $wall = $this->creature(1, 0, 4);
        $this->cast('Switch the power and toughness of each of up to two target creatures until end of turn.', [$this->aim($wall), '-']);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($wall));
    }

    public function testUntapsUpToSomeLands(): void
    {
        $lands = $this->lands(0, 'Forest', 3);
        foreach ($lands as $land) {
            $this->game->objects[$land]->tapped = true;
        }
        $this->cast('Untap up to two lands.');
        $this->pick($lands[0]);
        $this->pick($lands[2]);

        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([false, true, false], array_map(fn (int $land) => $this->game->objects[$land]->tapped, $lands));
    }

    public function testUntapsFewerLands(): void
    {
        [$land] = $this->lands(0, 'Forest', 1);
        $this->cast('Untap up to two lands.');
        $this->pick(null);
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testACardFromYourHandOrGraveyard(): void
    {
        $held = $this->made(0, 'Artifact', zone: GameObject::HAND);
        $buried = $this->made(0, 'Artifact', zone: GameObject::GRAVEYARD);
        $theirs = $this->made(1, 'Artifact', zone: GameObject::GRAVEYARD);
        $this->made(0, 'Enchantment', zone: GameObject::GRAVEYARD);
        $this->cast('You may put an artifact card from your hand or graveyard onto the battlefield.');
        $this->assertEqualsCanonicalizing([$held, $buried], $this->game->choiceAwaiting()['cards']);
        $this->pick($buried);

        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($held), $this->zone($buried), $this->zone($theirs)]);
    }

    public function testOneTargetBecomesACopyOfAnother(): void
    {
        [$one, $other] = [$this->creature(0, 1, 1), $this->creature(1, 5, 6)];
        $this->cast('Target creature you control becomes a copy of another target creature until end of turn.', [$this->aim($one), $this->aim($other)]);
        $this->assertSame([[5, 6], [5, 6]], [$this->size($one), $this->size($other)]);
        $this->assertSame(0, $this->game->objects[$one]->controller);
        $this->passUntil(Step::Upkeep, $this->game->turn + 1);
        $this->assertSame([1, 1], $this->size($one));
    }

    public function testWhatYouOwnWhoeverControlsIt(): void
    {
        $lent = $this->creature(0, 1, 1);
        $this->creature(1, 2, 2);
        $this->game->objects[$lent]->controller = 1;
        $card = $this->made(0, 'Instant', 'Exile target creature you own, then return it to the battlefield under your control.', zone: GameObject::HAND);
        $this->assertSame([$this->aim($lent)], $this->game->targetOptions(0, 'creature&owned', null, $card));
        $this->game->priority = 0;
        $this->game->cast(0, $card, 0, [$this->aim($lent)]);
        $this->settle();

        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($lent), $this->game->objects[$lent]->controller]);
    }

    public function testEveryoneGetsTheirOwnBack(): void
    {
        [$lent, $stolen] = [$this->creature(0, 1, 1), $this->creature(1, 2, 2)];
        $this->cast('Gain control of target creature.', [$this->aim($stolen)]);
        $this->game->objects[$lent]->controller = 1;
        $this->cast('Each player gains control of all creatures they own.');

        $this->assertSame([0, 1], [$this->game->objects[$lent]->controller, $this->game->objects[$stolen]->controller]);
    }

    public function testACounterFromAmongSeveral(): void
    {
        $creature = $this->creature(0, 1, 1);
        $this->cast('Choose up to one target creature. Put a +1/+1 counter and a counter from among flying, first strike, lifelink, or vigilance on it.', [$this->aim($creature)]);
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('word', $choice['type'] ?? null);
        $this->assertCount(4, $choice['words'] ?? $choice['options'] ?? []);
        $this->game->chooseWord(0, $choice['id'], 'lifelink');
        $this->settle();

        $this->assertSame([1, 1, 0], array_map(fn (string $kind) => $this->game->objects[$creature]->counter($kind), ['+1/+1', 'lifelink', 'flying']));
    }

    public function testALegendaryDragonForATurn(): void
    {
        $rock = $this->made(0, 'Artifact', '{0}: Until end of turn, CARDNAME becomes a legendary 4/4 red Dragon creature with flying, indestructible, and haste.');
        $this->game->priority = 0;
        $this->game->activate(0, $rock, 0, []);
        $this->settle();

        $this->assertSame([4, 4], $this->size($rock));
        $this->assertContains('Legendary', $this->game->objects[$rock]->definition()->supertypes);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$rock], 'indestructible'));
    }

    public function testAVehicleTokenWithCrew(): void
    {
        $this->cast('Create a 3/2 colorless Vehicle artifact token with crew 1.');
        $vehicle = array_values(array_filter($this->game->permanents(0), fn (GameObject $o) => in_array('Vehicle', $o->definition()->subtypes, true)))[0] ?? null;

        $this->assertNotNull($vehicle);
        $this->assertFalse($this->game->isCreature($vehicle));
        $this->assertSame([3, 2], $this->size($vehicle->id));
    }
}
