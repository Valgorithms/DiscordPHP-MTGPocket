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
 * Offerings (rule 702.48), and other things that depend on what paid for them.
 *
 * @covers \MTGPocket\Game\Game
 * @covers \MTGPocket\Game\SpentText
 * @covers \MTGPocket\Game\AmountText
 */
final class OfferingTest extends CopyTestCase
{
    private const string OFFERING = 'Goblin offering (You may cast this spell any time you could cast an instant by sacrificing a Goblin and paying the difference in mana costs between this and the sacrificed Goblin. Mana cost includes color.)';

    private function patron(string $cost = '{4}{R}{R}'): int
    {
        return $this->made(0, 'Legendary Creature — Spirit', self::OFFERING, ['name' => 'Patron', 'manaCost' => $cost, 'power' => '5', 'toughness' => '5'], GameObject::HAND);
    }

    private function goblin(string $cost, string $name = 'Goblin', array $more = []): int
    {
        return $this->bear(0, $name, '', $more + ['manaCost' => $cost], 'Creature — Goblin');
    }

    public function testPaysTheDifferenceAtAnyTime(): void
    {
        $patron = $this->patron();
        $goblin = $this->goblin('{2}{R}');
        // {4}{R}{R} less {2}{R} is {2}{R}.
        $this->lands(0, 'Mountain', 2);
        $this->assertFalse($this->game->canCast(0, $patron, 'offering'));
        $this->lands(0, 'Mountain', 1);
        $this->passUntil(Step::Upkeep, 2);
        $this->game->pass(1);
        $this->assertFalse($this->game->canCast(0, $patron, ''));
        $this->assertContains(['id' => $patron, 'how' => 'offering'], array_map(fn (array $play) => ['id' => $play['id'], 'how' => $play['how']], $this->game->plays(0)));
        $this->restore();
        $this->game->cast(0, $patron, 0, [], 'offering');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($goblin), 'It is a cost.');
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($patron));
    }

    public function testNeedsOneOfThatKind(): void
    {
        $patron = $this->patron();
        $this->lands(0, 'Mountain', 6);
        $this->bear(0);
        $this->bear(1, 'Theirs', type: 'Creature — Goblin');
        $this->assertFalse($this->game->canCast(0, $patron, 'offering'));
        $this->assertTrue($this->game->canCast(0, $patron, ''));
        $this->bear(0, 'Shifter', 'Changeling', type: 'Creature — Shapeshifter');
        $this->assertTrue($this->game->canCast(0, $patron, 'offering'));
    }

    /** Colored mana that is not in the cost pays for generic mana, and what is left over for nothing. */
    public function testAnotherColorPaysForGenericMana(): void
    {
        $patron = $this->patron('{1}{R}{R}');
        $this->goblin('{G}{G}{G}');
        $this->lands(0, 'Mountain', 1);
        $this->assertFalse($this->game->canCast(0, $patron, 'offering'), '{R}{R} is left.');
        $this->lands(0, 'Mountain', 1);
        $this->assertTrue($this->game->canCast(0, $patron, 'offering'));
    }

    public function testOffersWhatLeavesTheLeastToPay(): void
    {
        $patron = $this->patron();
        $ids = [$this->goblin('{R}', 'Small'), $this->goblin('{3}{R}{R}', 'Large'), $this->goblin('{5}', 'Colorless')];
        $this->lands(0, 'Mountain', 1);
        $this->game->cast(0, $patron, 0, [], 'offering');
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [...$ids, $patron]));
    }

    /** Tecutlan, the Searing Rift: mana from that land, and from no other. */
    public function testAsksWhichLandTheManaIsFrom(): void
    {
        $rift = $this->made(0, 'Legendary Land — Cave', "{T}: Add {R}.\nWhenever you cast a permanent spell using mana produced by this land, you gain 1 life.");
        $other = $this->made(0, 'Land', "{T}: Add {R}.\nWhenever you cast a permanent spell using mana produced by this land, you gain 10 life.");
        $this->object($other)->tapped = true;
        $spell = fn (string $type): int => $this->made(0, $type, '', ['manaCost' => '{R}'], GameObject::HAND);
        foreach ([[$rift, 'Artifact', 21], [$other, 'Artifact', 31], [$rift, 'Sorcery', 31]] as [$land, $type, $life]) {
            [$this->object($rift)->tapped, $this->object($other)->tapped] = [$land !== $rift, $land !== $other];
            $this->game->cast(0, $spell($type), 0);
            $this->settle();
            $this->assertSame($life, $this->life(0));
        }
    }

    private function object(int $id): GameObject
    {
        return $this->game->objects[$id];
    }

    /** Yavimaya Kavu: each counts something of its own. */
    public function testPowerAndToughnessCountDifferentThings(): void
    {
        $kavu = $this->bear(0, 'Kavu', "Kavu's power is equal to the number of red creatures on the battlefield.\nKavu's toughness is equal to the number of green creatures on the battlefield.", ['colors' => ['R', 'G'], 'power' => '*', 'toughness' => '*']);
        $this->bear(1);
        $this->bear(0, 'Other');
        $this->restore();
        $this->assertSame([1, 3], [$this->game->power($this->object($kavu)), $this->game->toughness($this->object($kavu))]);
    }

    /** Fatal Attraction. */
    public function testAnAuraDealsDamageToWhatItIsOn(): void
    {
        [$bear, $other] = [$this->bear(1, 'Bear', '', ['toughness' => '7']), $this->bear(1, 'Other', '', ['toughness' => '7'])];
        $aura = $this->does("Enchant creature\nWhen this Aura enters, it deals 2 damage to enchanted creature.\nAt the beginning of your upkeep, this Aura deals 4 damage to enchanted creature.", [$bear], type: 'Enchantment — Aura');
        $this->assertSame([2, 0], [$this->object($bear)->damage, $this->object($other)->damage]);
        $this->passUntil(Step::Draw, 3);
        $this->assertSame([4, 0], [$this->object($bear)->damage, $this->object($other)->damage]);
        $this->assertSame($bear, $this->object($aura)->attachedTo);
    }

    /** Zulaport Enforcer. */
    public function testALevelChangesWhoCanBlockIt(): void
    {
        $id = $this->bear(0, 'Enforcer', "Level up {0}\nLEVEL 1-2\n3/3\nLEVEL 3+\n5/5\nThis creature can't be blocked except by black creatures.");
        [$green, $black] = [$this->bear(1), $this->bear(1, 'Black', '', ['colors' => ['B']])];
        for ($level = 0; $level < 3; $level++) {
            $this->game->activate(0, $id, 0);
            $this->settle();
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$id]);
        $this->passUntil(Step::DeclareBlockers);
        $can = fn (int $blocker): bool => $this->game->canBlock($this->object($blocker), $this->object($id));
        $this->assertSame([false, true, 5], [$can($green), $can($black), $this->game->power($this->object($id))]);
    }
}
