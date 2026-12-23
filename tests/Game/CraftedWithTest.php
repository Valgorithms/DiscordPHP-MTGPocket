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
 * Craft (rule 702.167): what it is crafted with, and what comes of it.
 *
 * @covers \MTGPocket\Game\CostText
 * @covers \MTGPocket\Game\Costs
 * @covers \MTGPocket\Game\ChosenX
 * @covers \MTGPocket\Game\Exiled
 */
final class CraftedWithTest extends CopyTestCase
{
    private function crafts(string $with, string $text, string $type = 'Artifact Creature — Golem'): int
    {
        return $this->made(0, 'Artifact', "Craft with {$with} {0}", ['name' => 'Front', 'layout' => 'transform', 'back' => ['name' => 'Back', 'type' => $type, 'manaCost' => '', 'power' => '*', 'toughness' => '4', 'text' => $text]]);
    }

    private function object(int $id): GameObject
    {
        return $this->game->objects[$id];
    }

    private function craft(int $id, ?int $x = null): void
    {
        $this->restore();
        $this->game->activate(0, $id, 0, [], $x);
        $this->settle();
    }

    private function dinosaur(string $power, string $zone = GameObject::BATTLEFIELD, int $seat = 0): int
    {
        return $this->bear($seat, "Dinosaur {$power}", '', ['power' => $power], 'Creature — Dinosaur', $zone);
    }

    /** Visage of Dread: both, from either place, and never the artifact itself. */
    public function testTwoCreatures(): void
    {
        $id = $this->crafts('two creatures', 'Menace');
        $mine = $this->bear(0);
        $this->bear(1);
        $this->bear(1, zone: GameObject::GRAVEYARD);
        $this->assertFalse($this->game->canActivate(0, $id, 0), 'Only your own.');
        $buried = $this->bear(0, 'Buried', zone: GameObject::GRAVEYARD);
        $this->assertTrue($this->game->canActivate(0, $id, 0));
        $this->craft($id);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD, 'Back'], [$this->zone($mine), $this->zone($buried), $this->zone($id), $this->object($id)->name()]);
    }

    public function testItIsExiledToPay(): void
    {
        $id = $this->crafts('artifact', '');
        $this->made(0, 'Artifact', '', [], GameObject::GRAVEYARD);
        $this->game->activate(0, $id, 0);
        $this->assertSame(GameObject::EXILE, $this->zone($id), 'Nobody can destroy it in response.');
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($id));
    }

    /** Saheeli's Lattice: as many as its controller likes, but at least one. */
    public function testOneOrMore(): void
    {
        $id = $this->crafts('one or more Dinosaurs', "Back's power is equal to the total power of the exiled cards used to craft it.");
        $this->assertSame([], $this->game->abilityXs(0, $id, 0));
        $this->bear(0);
        $all = [$this->dinosaur('5', GameObject::GRAVEYARD), $this->dinosaur('3'), $this->dinosaur('2')];
        $this->assertSame([1, 2, 3], $this->game->abilityXs(0, $id, 0));
        foreach ([0, 4] as $x) {
            $this->rejects(fn () => $this->game->activate(0, $id, 0, [], $x));
        }
        $this->craft($id, 2);
        $this->assertSame([GameObject::EXILE, GameObject::BATTLEFIELD, GameObject::EXILE], array_map($this->zone(...), $all));
        $this->restore();
        $this->assertSame(7, $this->game->power($this->object($id)));
    }

    /** Sunbird Standard: anything will do. */
    public function testColorsOfWhatItWasCraftedWith(): void
    {
        $id = $this->crafts('one or more', "Back's power and toughness are each equal to the number of colors among the exiled cards used to craft it.\n{T}: For each color among the exiled cards used to craft Back, add one mana of that color.");
        $this->bear(0, 'Blue', '', ['colors' => ['U']]);
        $this->bear(0, 'Two', '', ['colors' => ['U', 'R']]);
        $this->craft($id, 2);
        $this->object($id)->sick = false;
        $this->assertSame([2, 2], [$this->game->power($this->object($id)), $this->game->toughness($this->object($id))]);
        $this->assertTrue($this->game->canCast(0, $this->made(0, 'Artifact', '', ['manaCost' => '{U}{R}'], GameObject::HAND)));
        $this->assertFalse($this->game->canCast(0, $this->made(0, 'Artifact', '', ['manaCost' => '{U}{U}'], GameObject::HAND)));
    }

    /** The Enigma Jewel: four or more with activated abilities, and it has those abilities, each once a turn. */
    public function testHasTheAbilitiesOfWhatItWasCraftedWith(): void
    {
        $id = $this->crafts('four or more nonlands with activated abilities', 'Back has each activated ability of the exiled cards used to craft it. You may activate each of those abilities only once each turn.', 'Artifact');
        $this->bear(0);
        $this->made(0, 'Land', '{T}: Add {G}.');
        foreach (['{0}: You gain 1 life.', '{0}: You gain 2 life.', '{0}: You gain 3 life.'] as $text) {
            $this->made(0, 'Artifact', $text, [], GameObject::GRAVEYARD);
        }
        $this->assertSame([], $this->game->abilityXs(0, $id, 0));
        $this->made(0, 'Artifact', '{0}: You gain 4 life. Activate only as a sorcery.');
        $this->assertSame([4], $this->game->abilityXs(0, $id, 0));
        $this->craft($id, 4);
        $this->assertCount(4, $this->object($id)->definition()->activated);
        $this->game->activate(0, $id, 0);
        $this->settle();
        $this->assertGreaterThan(20, $this->life(0));
        $this->rejects(fn () => $this->game->activate(0, $id, 0));
        $this->assertTrue($this->game->canActivate(0, $id, 1));
    }

    /** Throne of the Grim Captain: one of each, and one of them comes back to fight. */
    public function testOneOfEachKind(): void
    {
        $id = $this->crafts('a Dinosaur, a Merfolk, a Pirate, and a Vampire', 'Whenever Back attacks, each opponent sacrifices a nonland permanent of their choice. Then you may put an exiled creature card used to craft Back onto the battlefield under your control tapped and attacking.');
        $kinds = array_map(fn (string $kind) => $this->bear(0, $kind, type: "Creature — {$kind}"), ['Dinosaur', 'Merfolk', 'Pirate']);
        $this->dinosaur('9');
        $this->assertFalse($this->game->canActivate(0, $id, 0));
        $kinds[] = $this->bear(0, 'Vampire', type: 'Creature — Vampire', zone: GameObject::GRAVEYARD);
        $elsewhere = $this->bear(0, 'Elsewhere', zone: GameObject::EXILE);
        $this->craft($id);
        $this->assertSame(array_fill(0, 4, GameObject::EXILE), array_map($this->zone(...), $kinds));
        $this->object($id)->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$id]);
        $this->settle();
        $this->assertSame('pick', $this->game->decision(0));
        $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $elsewhere));
        $this->answer($kinds[2]);
        $this->assertSame([GameObject::BATTLEFIELD, true, true], [$this->zone($kinds[2]), $this->object($kinds[2])->tapped, isset($this->game->attackers[$kinds[2]])]);
    }

    /** Jadeheart Attendant. */
    public function testManaValueOfWhatItWasCraftedWith(): void
    {
        $id = $this->crafts('creature', 'When Back enters, you gain life equal to the mana value of the exiled card used to craft it.');
        $this->bear(0, 'Large', '', ['manaCost' => '{5}{G}'], zone: GameObject::GRAVEYARD);
        $this->craft($id);
        $this->assertSame(26, $this->life(0));
    }

    /** Sutured Ghoul. */
    public function testAsLargeAsTheExiledCards(): void
    {
        $this->dinosaur('3', GameObject::GRAVEYARD);
        $this->dinosaur('4', GameObject::GRAVEYARD);
        $id = $this->made(0, 'Creature — Zombie', "As this creature enters, exile any number of creature cards from your graveyard.\nGhoul's power is equal to the total power of the exiled cards and its toughness is equal to their total toughness.", ['name' => 'Ghoul', 'power' => '*', 'toughness' => '*'], GameObject::HAND);
        $this->game->cast(0, $id, 0);
        $this->settle();
        $choice = $this->game->choiceAwaiting();
        $this->assertNotNull($choice);
        $this->game->chooseSacrifice(0, $choice['id'], $this->game->players[0]->graveyard);
        $this->settle();
        $this->assertSame([7, 4], [$this->game->power($this->object($id)), $this->game->toughness($this->object($id))]);
    }
}
