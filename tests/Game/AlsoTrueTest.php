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
 * `The same is true for …, landwalk, protection, and trample.`: whichever landwalk or protection the others have.
 *
 * @covers \MTGPocket\Game\ExileText
 * @covers \MTGPocket\Game\Changes
 */
final class AlsoTrueTest extends CopyTestCase
{
    private function object(int $id): GameObject
    {
        return $this->game->objects[$id];
    }

    /** @param array<string, bool> $has */
    private function assertHas(array $has, int $id): void
    {
        $this->assertSame($has, array_combine(array_keys($has), array_map(fn (string $keyword): bool => $this->game->hasKeyword($this->object($id), $keyword), array_keys($has))));
    }

    /** Cairn Wanderer. */
    public function testWhatCardsInGraveyardsHave(): void
    {
        $id = $this->bear(0, 'Wanderer', 'As long as a creature card with flying is in a graveyard, this creature has flying. The same is true for fear, first strike, double strike, deathtouch, haste, landwalk, lifelink, protection, reach, trample, shroud, and vigilance.');
        $black = $this->bear(1, 'Black', '', ['colors' => ['B']]);
        $buried = $this->bear(1, 'Knight', "Trample\nIslandwalk\nProtection from black");
        $this->made(0, 'Artifact', "Protection from red\nFlash", [], GameObject::GRAVEYARD);
        $this->assertHas(['trample' => false, 'islandwalk' => false, 'protection from black' => false], $id);
        $this->does('Destroy target creature.', [$buried]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($buried));
        $this->restore();
        $this->assertHas(['trample' => true, 'islandwalk' => true, 'swampwalk' => false, 'protection from black' => true, 'protection from red' => false, 'flying' => false, 'shroud' => false], $id);
        $this->object($id)->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$id]);
        $this->rejects(fn () => $this->game->declareBlockers(1, [$black => $id]));
    }

    /** Eater of Virtue: the creature wearing it, by what the Equipment exiled. */
    public function testWhatExiledCardsHave(): void
    {
        [$first, $second] = [$this->bear(0, 'First', "Vigilance\nProtection from red"), $this->bear(0, 'Second')];
        $eater = $this->made(0, 'Legendary Artifact — Equipment', "Whenever equipped creature dies, exile it.\nEquipped creature gets +2/+0.\nAs long as a card exiled with Eater has flying, equipped creature has flying. The same is true for first strike, lifelink, menace, protection, reach, trample, and vigilance.\nEquip {0}", ['name' => 'Eater']);
        $this->game->activate(0, $eater, 0, ["o:{$first}"]);
        $this->settle();
        $this->does('Destroy target creature.', [$first]);
        $this->assertSame(GameObject::EXILE, $this->zone($first));
        $this->assertHas(['vigilance' => false], $second);
        $this->game->activate(0, $eater, 0, ["o:{$second}"]);
        $this->settle();
        $this->restore();
        $this->assertHas(['vigilance' => true, 'protection from red' => true, 'flying' => false, 'trample' => false], $second);
        $this->assertHas(['protection from red' => false], $eater);
    }

    /** Concerted Effort: what they have as it resolves, until end of turn. */
    public function testWhatYourOtherCreaturesHave(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of each upkeep, creatures you control gain flying until end of turn if a creature you control has flying. The same is true for fear, first strike, double strike, landwalk, protection, trample, and vigilance.');
        [$plain, $knight, $theirs] = [$this->bear(0), $this->bear(0, 'Knight', "First strike\nForestwalk\nProtection from white"), $this->bear(1, 'Theirs', 'Flying')];
        $this->passUntil(Step::Draw, 2);
        $this->assertHas(['first strike' => true, 'forestwalk' => true, 'protection from white' => true, 'flying' => false], $plain);
        $this->assertHas(['first strike' => false, 'protection from white' => false], $theirs);
        $this->game->pass(1);
        $this->does('Destroy target creature.', [$knight], type: 'Instant');
        $this->assertHas(['protection from white' => true], $plain);
        $this->passUntil(Step::Draw, 3);
        $this->assertHas(['first strike' => false, 'forestwalk' => false, 'protection from white' => false], $plain);
    }
}
