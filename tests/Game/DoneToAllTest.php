<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What is done to a target elsewhere, done to all of a group, to one its
 * controller picks or to what an Aura is on; and bonuses and amounts that
 * count opponents, graveyards and creatures with a keyword.
 *
 * @covers \MTGPocket\Game\GroupText
 * @covers \MTGPocket\Game\AmountText
 * @covers \MTGPocket\Game\Quantities
 */
final class DoneToAllTest extends CopyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->game->setAutoPass(0, false);
        $this->game->setAutoPass(1, false);
    }

    /** @return int[] Power and toughness. */
    private function size(int $id): array
    {
        return [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
    }

    /** An Aura of Alice's, on a creature already. */
    private function aura(string $name, string $text, int $on): int
    {
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\n{$text}", ['name' => $name]);
        $this->game->objects[$aura]->attachedTo = $on;

        return $aura;
    }

    public function testAllOfThem(): void
    {
        [$mine, $theirs] = [$this->bear(0, 'Mine'), $this->bear(1, 'Theirs')];
        $rock = $this->made(1, 'Artifact', '', ['name' => 'Rock']);
        $this->does("Put all creatures on the bottom of their owners' libraries.");
        $this->assertSame([$mine, $theirs, $rock], [$this->game->players[0]->library[0], $this->game->players[1]->library[0], $rock]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($rock));

        $still = $this->bear(1, 'Still');
        $loud = $this->bear(0, 'Loud', 'When CARDNAME enters, tap all other creatures.', ['manaCost' => '{0}'], 'Creature — Horse', GameObject::HAND);
        $this->game->cast(0, $loud);
        $this->settle();
        $this->assertSame([true, false], [$this->game->objects[$still]->tapped, $this->game->objects[$loud]->tapped]);
    }

    public function testCountersFromEverything(): void
    {
        [$mine, $theirs] = [$this->bear(0, 'Mine'), $this->bear(1, 'Theirs')];
        $this->game->objects[$mine]->addCounters('+1/+1', 2);
        $this->game->objects[$theirs]->addCounters('+1/+1', 1);
        $this->does('Remove all counters from all permanents.');
        $this->assertSame([[2, 2], [2, 2]], [$this->size($mine), $this->size($theirs)]);
    }

    public function testOneOfYourOwn(): void
    {
        $friend = $this->bear(0, 'Friend');
        $other = $this->bear(0, 'Other');
        $foe = $this->bear(1, 'Foe');
        $skaab = $this->bear(0, 'Skaab', "Whenever CARDNAME attacks, put another creature you control on top of its owner's library.", [], 'Creature — Zombie');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$skaab]);
        $this->resolveOne();
        $this->restore();
        foreach ([$skaab, $foe] as $no) {
            $this->rejects(fn () => $this->answer($no));
        }
        $this->answer($other);
        $this->assertSame([GameObject::LIBRARY, GameObject::BATTLEFIELD, $other], [$this->zone($other), $this->zone($friend), end($this->game->players[0]->library)]);
    }

    public function testNoneOfYourOwn(): void
    {
        $foe = $this->bear(1, 'Foe');
        $this->bear(0, 'Krotiq', "When CARDNAME enters, return another creature you control to its owner's hand.", ['manaCost' => '{0}'], 'Creature — Insect', GameObject::HAND);
        $this->game->cast(0, end($this->game->players[0]->hand));
        $this->settle();
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($foe));
    }

    public function testWhatAnAuraIsOn(): void
    {
        $foe = $this->bear(1, 'Foe');
        $wings = $this->aura('Wings', "{0}: Return enchanted creature to its owner's hand.", $foe);
        $this->game->activate(0, $wings, 0, []);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD], [$this->zone($foe), $this->zone($wings)]);
    }

    public function testAnEnchantedCreatureAttacksOrBlocks(): void
    {
        [$mine, $foe] = [$this->bear(0, 'Mine'), $this->bear(1, 'Foe')];
        $this->aura('Bond', 'Whenever enchanted creature attacks or blocks, its controller loses 3 life.', $foe);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$mine]);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->game->declareBlockers(1, [$foe => $mine]);
        $this->resolveOne();
        $this->assertSame([20, 17], [$this->life(0), $this->life(1)]);
    }

    public function testWithWhatIsAttached(): void
    {
        $foe = $this->bear(1, 'Foe');
        $mine = $this->aura('Mine', 'Enchanted creature gets +1/+1.', $foe);
        $this->does("Return target creature and all Auras attached to it to their owners' hands.", [$foe]);
        $this->assertTrue(in_array($foe, $this->game->players[1]->hand, true));
        $this->assertTrue(in_array($mine, $this->game->players[0]->hand, true));

        $knight = $this->bear(1, 'Knight');
        $sword = $this->made(1, 'Artifact — Equipment', 'Equip {1}', ['name' => 'Sword']);
        $spare = $this->made(1, 'Artifact — Equipment', 'Equip {1}', ['name' => 'Spare']);
        $this->game->objects[$sword]->attachedTo = $knight;
        $this->does('Exile target creature and all Equipment attached to it.', [$knight]);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD], [$this->zone($knight), $this->zone($sword), $this->zone($spare)]);
    }

    public function testAllButSome(): void
    {
        [$mine, $token, $theirs] = [$this->bear(0, 'Mine'), $this->bear(0, 'Copy', '', ['token' => true]), $this->bear(1, 'Theirs', '', ['token' => true])];
        $this->does('CARDNAME deals 4 damage to each creature except for tokens you control.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($mine), $this->zone($token)]);
        $this->assertNotSame(GameObject::BATTLEFIELD, $this->zone($theirs));

        $bird = $this->bear(0, 'Bird', 'Flying');
        $foe = $this->bear(1, 'Hawk', 'Flying');
        $this->does('CARDNAME deals 2 damage to each creature except for creatures you control with flying.');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($bird), $this->zone($foe)]);
        $this->assertNotSame(GameObject::BATTLEFIELD, $this->zone($token));
    }

    public function testOneKindAndOthersOfAnother(): void
    {
        $baron = $this->bear(0, 'Baron', 'Skeletons you control and other Zombies you control get +1/+1 and have deathtouch.', [], 'Creature — Zombie');
        $bones = $this->bear(0, 'Bones', '', [], 'Creature — Skeleton');
        $both = $this->bear(0, 'Both', '', [], 'Creature — Skeleton Zombie');
        $elf = $this->bear(0, 'Elf', '', [], 'Creature — Elf');
        $foe = $this->bear(1, 'Foe', '', [], 'Creature — Zombie');
        $this->assertSame([[2, 2], [3, 3], [3, 3], [2, 2], [2, 2]], array_map($this->size(...), [$baron, $bones, $both, $elf, $foe]));

        // One that is a Skeleton itself, too.
        $king = $this->bear(0, 'King', 'Skeletons you control and other Zombies you control get +1/+1.', [], 'Creature — Skeleton Zombie');
        $this->assertSame([[4, 4], [3, 3]], [$this->size($king), $this->size($baron)]);
    }

    public function testABonusForEachWithAKeyword(): void
    {
        $cat = $this->bear(0, 'Cat', "Flying\nCARDNAME gets +1/+1 for each other creature you control with flying.");
        $twin = $this->bear(0, 'Twin', "Flying\nCARDNAME gets +1/+1 for each other creature on the battlefield with flying.");
        $bird = $this->bear(1, 'Bird', 'Flying');
        $bear = $this->bear(0, 'Walker');
        $this->assertSame([[3, 3], [4, 4]], [$this->size($cat), $this->size($twin)]);
        // Flying it is given counts as well, until it is gone.
        $this->does('Target creature gains flying until end of turn.', [$bear]);
        $this->assertSame([[4, 4], [5, 5]], [$this->size($cat), $this->size($twin)]);
        $this->bear(0, 'Lord', 'Creatures you control with power 4 or greater have flying.');
        $this->assertSame([[4, 4], [5, 5]], [$this->size($cat), $this->size($twin)]);
        $this->does('Destroy target creature.', [$bird]);
        $this->assertSame([[4, 4], [4, 4]], [$this->size($cat), $this->size($twin)]);
    }

    public function testCountingOpponentsAndGraveyards(): void
    {
        $councillor = $this->bear(0, 'Councillor', 'CARDNAME gets +2/+0 for each graveyard with seven or more cards in it.');
        $this->assertSame([2, 2], $this->size($councillor));
        for ($i = 0; $i < 7; $i++) {
            $this->made(1, 'Land', '', ['name' => "Old {$i}"], GameObject::GRAVEYARD);
        }
        $this->assertSame([4, 2], $this->size($councillor));

        $hand = count($this->game->players[0]->hand);
        $this->does('Draw a card for each opponent who lost life this turn.');
        $this->assertCount($hand, $this->game->players[0]->hand);
        $this->does('Each opponent loses 2 life.');
        $this->does('Draw a card for each opponent who lost life this turn.');
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
        $this->does('You gain life equal to the total life lost by all players this turn.');
        $this->assertSame(22, $this->life(0));
    }

    public function testAskedAsItResolves(): void
    {
        $android = $this->bear(0, 'Android', 'Whenever CARDNAME attacks, draw a card if its power is 4 or greater.');
        $hand = count($this->game->players[0]->hand);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$android]);
        // Weak as it attacks, strong as the ability resolves.
        $this->game->objects[$android]->addCounters('+1/+1', 2);
        $this->resolveOne();
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
    }

    public function testOnlyOnTheRightCreature(): void
    {
        $this->lands(0, 'Forest', 4);
        [$bear, $king] = [$this->bear(0, 'Bear'), $this->bear(0, 'King', '', [], 'Legendary Creature — Human')];
        $banner = $this->made(0, 'Artifact — Equipment', "CARDNAME can be attached only to a legendary creature.\nEquipped creature gets +1/+1.\nEquip {2}", ['name' => 'Banner']);
        $this->game->activate(0, $banner, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertNull($this->game->objects[$banner]->attachedTo);
        $this->game->activate(0, $banner, 0, ["o:{$king}"]);
        $this->settle();
        $this->assertSame([$king, [3, 3]], [$this->game->objects[$banner]->attachedTo, $this->size($king)]);
    }

    public function testASpellThatIsNotCopied(): void
    {
        $spell = $this->made(0, 'Instant', "CARDNAME can't be copied.\nYou gain 3 life.", ['name' => 'Once'], GameObject::HAND);
        $this->game->cast(0, $spell);
        $fork = $this->made(0, 'Instant', 'Copy target instant or sorcery spell.', ['name' => 'Fork'], GameObject::HAND);
        $this->game->cast(0, $fork, 0, ['s:'.$this->game->stack[0]['id']]);
        $this->settle();
        $this->assertSame(23, $this->life(0));
    }

    public function testWhosePowerItIs(): void
    {
        $golem = $this->bear(1, 'Golem', '', ['colors' => [], 'power' => '5', 'toughness' => '4']);
        $this->does('Exile target colorless creature. You gain life equal to its power.', [$golem]);
        $this->assertSame(25, $this->life(0));

        [$mine, $foe] = [$this->bear(0, 'Mine'), $this->bear(1, 'Foe', '', ['toughness' => '4'])];
        $this->does('Put a +1/+1 counter on target creature you control, then it deals damage equal to its power to target creature an opponent controls.', [$mine, $foe]);
        $this->assertSame([3, GameObject::BATTLEFIELD], [$this->game->objects[$foe]->damage, $this->zone($foe)]);

        $this->game->objects[$foe]->damage = 0;
        $this->bear(1, 'Small', '', ['power' => '1']);
        $id = $this->made(0, 'Sorcery', 'Target player sacrifices a creature with the greatest power among creatures they control. You gain life equal to its power.', [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ['p:1']);
        $this->settle();
        $this->assertSame([27, GameObject::GRAVEYARD], [$this->life(0), $this->zone($foe)]);
    }
}
