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
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Permanents that phase out and in, and when loyalty abilities may be activated.
 *
 * @covers \MTGPocket\Game\Phasing
 * @covers \MTGPocket\Game\OtherAbilities
 */
final class PhasingTest extends GameTestCase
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

    private function creature(int $seat, string $text = '', int $power = 2, int $toughness = 2): int
    {
        $id = $this->made($seat, 'Creature — Bear', $text, ['power' => (string) $power, 'toughness' => (string) $toughness, 'manaCost' => '{2}']);
        $this->game->objects[$id]->sick = false;

        return $id;
    }

    /** Goes on to the next turn of a player. */
    private function turnOf(int $seat): void
    {
        $this->passUntil(Step::PrecombatMain, $this->game->turn + ($this->game->active === $seat ? 2 : 1));
        $this->assertSame($seat, $this->game->active);
    }

    /** @return string[] */
    private function zones(int ...$ids): array
    {
        return array_map(fn (int $id) => $this->zone($id), $ids);
    }

    public function testItComesBackAsItWas(): void
    {
        $bear = $this->creature(1);
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +1/+1.", []);
        $this->game->objects[$aura]->attachedTo = $bear;
        $seen = $this->made(0, 'Enchantment', 'Whenever a creature enters or leaves the battlefield, you gain 1 life.');
        $this->does('Put a +1/+1 counter on target creature. It phases out.', ["o:{$bear}"]);
        $this->restore();
        $out = $this->game->objects[$bear];
        $this->assertSame([[GameObject::PHASED, GameObject::PHASED], 1, [$seen]], [$this->zones($bear, $aura), $out->counter('+1/+1'), array_column($this->game->permanents(), 'id')]);
        $incarnation = $out->incarnation;
        // Nothing finds it: neither as a target nor as one of all creatures.
        $this->assertNotContains("o:{$bear}", $this->game->targetOptions(0, 'creature'));
        $this->does('Destroy all creatures.');
        $this->assertSame([GameObject::PHASED, GameObject::PHASED], $this->zones($bear, $aura));
        $this->turnOf(1);
        $back = $this->game->objects[$bear];
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones($bear, $aura));
        $this->assertSame([$incarnation, $bear, 4, 20], [$back->incarnation, $this->game->objects[$aura]->attachedTo, $this->game->power($back), $this->life(0)]);
        $this->assertNull($back->phased);
        // It has been there since before the turn began.
        $this->passUntil(Step::DeclareAttackers);
        $this->assertContains($bear, $this->game->attackCandidates());
    }

    public function testASpellThatTargetsItFindsNothing(): void
    {
        $bear = $this->creature(0);
        $this->made(0, 'Enchantment', '{0}: Target creature you control phases out.');
        $id = $this->made(1, 'Instant', 'Destroy target creature. You gain 5 life.', [], GameObject::HAND);
        $this->game->priority = 1;
        $this->game->cast(1, $id, 0, ["o:{$bear}"]);
        $this->game->priority = 0;
        $this->game->activate(0, ...[...$this->game->activatableAbilities(0)[0], ["o:{$bear}"]]);
        $this->settle();
        $this->assertSame([GameObject::PHASED, 20], [$this->zone($bear), $this->life(1)]);
    }

    public function testDamageAndEffectsWearOff(): void
    {
        $bear = $this->creature(1, '', 2, 5);
        $this->does('Target creature gets +3/+3 until end of turn.', ["o:{$bear}"]);
        $this->does('CARDNAME deals 6 damage to target creature.', ["o:{$bear}"]);
        $this->does('Target creature phases out.', ["o:{$bear}"]);
        $this->turnOf(1);
        $back = $this->game->objects[$bear];
        $this->assertSame([GameObject::BATTLEFIELD, 2, 0], [$back->zone, $this->game->power($back), $back->damage]);
    }

    public function testAnAttackerLeavesCombat(): void
    {
        $bear = $this->creature(0);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$bear]);
        $this->does('Target creature phases out.', ["o:{$bear}"]);
        $this->assertSame([], $this->game->attackers);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(20, $this->life(1));
    }

    public function testPhasingGoesOutAndIn(): void
    {
        $drake = $this->creature(1, "Phasing\nWhenever CARDNAME phases out, you gain 1 life.\nWhenever CARDNAME phases in, you gain 10 life.");
        $this->turnOf(1);
        $this->settle();
        $this->assertSame([GameObject::PHASED, 21], [$this->zone($drake), $this->life(1)]);
        $this->turnOf(0);
        $this->assertSame(GameObject::PHASED, $this->zone($drake));
        $this->turnOf(1);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 31], [$this->zone($drake), $this->life(1)]);
        // What others are given comes back in as well.
        $bear = $this->creature(1);
        $this->made(0, 'Enchantment', 'All creatures have phasing.');
        $this->turnOf(1);
        $this->assertSame([GameObject::PHASED, GameObject::PHASED], $this->zones($bear, $drake));
    }

    public function testATokenComesBack(): void
    {
        $this->does('Create a 1/1 white Soldier creature token.');
        [$token] = $this->game->permanents(0);
        $this->does('Target creature phases out.', ["o:{$token->id}"]);
        $this->assertSame([], $this->game->permanents(0));
        $this->turnOf(0);
        $this->assertSame([$token->id], array_column($this->game->permanents(0), 'id'));
    }

    public function testUntilItsSourceLeaves(): void
    {
        [$first, $second] = [$this->creature(0), $this->creature(1)];
        $source = $this->made(0, 'Enchantment', "When CARDNAME enters, untap all creatures, then those creatures phase out until CARDNAME leaves the battlefield. Put a time counter on CARDNAME for each creature that phased out this way.\nVanishing", ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->objects[$first]->tapped = true;
        $this->game->priority = 0;
        $this->game->cast(0, $source, 0, []);
        $this->settle();
        $this->assertSame([[GameObject::PHASED, GameObject::PHASED], 2], [$this->zones($first, $second), $this->game->objects[$source]->counter('time')]);
        $this->restore();
        $this->turnOf(0);
        $this->assertSame([[GameObject::PHASED, GameObject::PHASED], 1], [$this->zones($first, $second), $this->game->objects[$source]->counter('time')]);
        $this->turnOf(0);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones($source, $first, $second));
        $this->assertSame([false, []], [$this->game->objects[$first]->tapped, $this->game->phasedOut()]);
    }

    public function testAsLongAsYouControlIt(): void
    {
        $bear = $this->creature(1);
        $source = $this->made(0, 'Artifact', "{0}: Another target nonland permanent phases out. It can't phase in for as long as you control CARDNAME.");
        $this->game->activate(0, ...[...$this->game->activatableAbilities(0)[0], ["o:{$bear}"]]);
        $this->settle();
        $this->turnOf(1);
        $this->restore();
        $this->assertSame(GameObject::PHASED, $this->zone($bear));
        $this->does('Destroy target artifact.', ["o:{$source}"], 1);
        // Not at once: as the next untap step begins.
        $this->assertSame(GameObject::PHASED, $this->zone($bear));
        $this->turnOf(1);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
    }

    public function testNotUntilTheEndOfYourNextTurn(): void
    {
        [$bear, $mine] = [$this->creature(1), $this->creature(0)];
        $this->does("Each creature target opponent controls phases out. Until the end of your next turn, they can't phase in.", ['p:1']);
        $this->assertSame([GameObject::PHASED, GameObject::BATTLEFIELD], $this->zones($bear, $mine));
        $this->turnOf(1);
        $this->assertSame(GameObject::PHASED, $this->zone($bear));
        $this->turnOf(0);
        $this->restore();
        $this->turnOf(1);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
    }

    public function testNothingCanPhaseIn(): void
    {
        $bear = $this->creature(1);
        $this->does('All creatures phase out. Create a 0/1 white Human creature token with "Permanents can\'t phase in."');
        $human = $this->game->permanents(0)[0];
        $this->turnOf(1);
        $this->assertSame(GameObject::PHASED, $this->zone($bear));
        $this->does('Destroy target creature.', ["o:{$human->id}"], 1);
        $this->turnOf(1);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
    }

    public function testAnAuraWhoseCreatureIsGone(): void
    {
        $bear = $this->creature(0);
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\n{0}: CARDNAME phases out.");
        $this->game->objects[$aura]->attachedTo = $bear;
        $this->game->activate(0, ...$this->game->activatableAbilities(0)[0]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::PHASED], $this->zones($bear, $aura));
        $this->does('Destroy target creature.', ["o:{$bear}"]);
        $this->turnOf(0);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($aura));
    }

    public function testSeveralOfThem(): void
    {
        [$first, $second, $third] = [$this->creature(0), $this->creature(0), $this->creature(0)];
        $this->does('Any number of target nonland permanents you control phase out.', ["o:{$first}", "o:{$third}", '-']);
        $this->assertSame([GameObject::PHASED, GameObject::BATTLEFIELD, GameObject::PHASED], $this->zones($first, $second, $third));
        $this->assertStringContainsString('Phased out: ', (new \ReflectionMethod(MatchMessageBuilder::class, 'side'))->invoke(null, $this->game, 0));
    }

    private function walker(string $text = ''): int
    {
        return $this->made(0, 'Planeswalker — Jace', trim("{$text}\n[+1]: You gain 1 life.\n[−1]: You gain 10 life."), ['loyalty' => '4']);
    }

    private function using(int $walker, int $index = 0): bool
    {
        $this->game->priority = 0;
        if (! in_array([$walker, $index], $this->game->activatableAbilities(0), true)) {
            return false;
        }
        $this->game->activate(0, $walker, $index);
        $this->settle();

        return true;
    }

    public function testLoyaltyTwiceEachTurn(): void
    {
        $jace = $this->walker();
        $this->assertTrue($this->using($jace));
        $this->assertFalse($this->using($jace, 1));
        $oath = $this->made(0, 'Enchantment', 'You may activate the loyalty abilities of planeswalkers you control twice each turn rather than only once.');
        $this->assertTrue($this->using($jace));
        $this->restore();
        $this->assertFalse($this->using($jace, 1));
        // Once more, for this turn.
        $this->does('For each planeswalker you control, you may activate one of its loyalty abilities once this turn as though none of its loyalty abilities have been activated this turn.');
        $this->assertTrue($this->using($jace, 1));
        $this->assertFalse($this->using($jace, 1));
        $this->does('Destroy target enchantment.', ["o:{$oath}"]);
        $this->turnOf(0);
        $this->assertTrue($this->using($jace));
        $this->assertFalse($this->using($jace));
    }

    public function testLoyaltyAtAnyTime(): void
    {
        $jace = $this->walker("You may activate loyalty abilities of CARDNAME on any player's turn any time you could cast an instant.");
        $other = $this->walker();
        $this->turnOf(1);
        $this->assertFalse($this->using($other));
        $this->assertTrue($this->using($jace));
        $this->assertFalse($this->using($jace));
        $this->does("Until end of turn, you may activate loyalty abilities of Jace planeswalkers you control on any player's turn any time you could cast an instant.");
        $this->assertTrue($this->using($other));
        $this->turnOf(1);
        $this->assertFalse($this->using($other));
    }

    public function testLoyaltyAtAnyTimeOnlyAsItEntered(): void
    {
        $id = $this->made(0, 'Planeswalker — Jace', "Flash\nAs long as CARDNAME entered this turn, you may activate its loyalty abilities any time you could cast an instant.\n[+1]: You gain 1 life.", ['loyalty' => '4', 'manaCost' => '{0}'], GameObject::HAND);
        $this->turnOf(1);
        $this->game->priority = 0;
        $this->game->cast(0, $id, 0, []);
        $this->settle();
        $this->assertTrue($this->using($id));
        $this->turnOf(1);
        $this->assertFalse($this->using($id));
    }

    /** @dataProvider unread */
    public function testUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Nobody', 'type' => 'Creature — Bear', 'text' => $text, 'manaCost' => '{0}', 'power' => '1', 'toughness' => '1']))->unsupported);
    }

    public static function unread(): array
    {
        return array_map(fn (string $text) => [$text], [
            'When CARDNAME enters, target creature phases out until the moon rises.',
            'When CARDNAME enters, the moon phases out.',
            "Creatures can't phase in.",
            'You may activate loyalty abilities of the moon twice each turn rather than only once.',
        ]);
    }
}
