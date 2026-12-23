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
 * What Auras and Equipment ask of the creature they are on, or count for it,
 * and what follows for a card that was just put onto the battlefield.
 *
 * @covers \MTGPocket\Game\ConditionText
 * @covers \MTGPocket\Game\AmountText
 * @covers \MTGPocket\Game\ObjectText
 * @covers \MTGPocket\Game\ObjectSelection
 * @covers \MTGPocket\Game\WordingText
 */
final class WornTest extends CopyTestCase
{
    private function size(int $id): string
    {
        $object = $this->game->objects[$id];

        return $this->game->power($object).'/'.$this->game->toughness($object);
    }

    private function has(int $id, string $keyword): bool
    {
        return $this->game->hasKeyword($this->game->objects[$id], $keyword);
    }

    /** An Aura of the first player on a creature. */
    private function aura(int $host, string $text, string $name = 'Aura', string $enchant = 'creature'): int
    {
        $id = $this->bear(0, $name, "Enchant {$enchant}\n{$text}", ['manaCost' => '{0}'], 'Enchantment — Aura', GameObject::HAND);
        $this->game->cast(0, $id, 0, ["o:{$host}"]);
        $this->settle();

        return $id;
    }

    /** An Equipment of the first player on a creature. */
    private function equipment(int $host, string $text, string $name = 'Gear', string $type = 'Artifact — Equipment'): int
    {
        $id = $this->bear(0, $name, trim("{$text}\nEquip {0}"), [], $type);
        $this->game->objects[$id]->attachedTo = $host;

        return $id;
    }

    public function testAsItsControllerHas(): void
    {
        $theirs = $this->bear(1, 'Theirs');
        $this->aura($theirs, 'Enchanted creature has first strike as long as its controller has no cards in hand.');
        $this->game->players[0]->hand = [];
        $this->bear(1, 'Held', '', [], 'Creature', GameObject::HAND);
        $this->assertFalse($this->has($theirs, 'first strike'), 'It is about the hand of whoever controls the creature.');
        $this->game->players[1]->hand = [];
        $this->restore();
        $this->assertTrue($this->has($theirs, 'first strike'));
    }

    public function testAloneOnItsSide(): void
    {
        $lone = $this->bear(0, 'Lone');
        $this->aura($lone, 'Enchanted creature has intimidate as long as its controller controls no other creatures.');
        $this->bear(1, 'Theirs');
        $this->assertTrue($this->has($lone, 'intimidate'));
        $this->bear(0, 'Friend');
        $this->assertFalse($this->has($lone, 'intimidate'));
    }

    public function testSmallerInsteadWithAFullGraveyard(): void
    {
        $theirs = $this->bear(1, 'Theirs', '', ['power' => '7']);
        $this->aura($theirs, 'Enchanted creature gets -2/-0. It gets -6/-0 instead as long as its controller has seven or more cards in their graveyard.');
        $this->assertSame('5/2', $this->size($theirs));
        for ($i = 0; $i < 7; $i++) {
            $this->bear(1, "Dead {$i}", '', [], 'Creature', GameObject::GRAVEYARD);
        }
        $this->assertSame('1/2', $this->size($theirs));
    }

    public function testCountedForItsController(): void
    {
        $theirs = $this->bear(1, 'Theirs');
        $this->aura($theirs, 'Enchanted creature gets +1/+1 for each card in its controller\'s hand.');
        $this->game->players[1]->hand = [];
        $this->assertSame('2/2', $this->size($theirs));
        $this->bear(1, 'One', '', [], 'Creature', GameObject::HAND);
        $this->bear(1, 'Two', '', [], 'Creature', GameObject::HAND);
        $this->assertSame('4/4', $this->size($theirs));
    }

    public function testKinOfWhatItIsOn(): void
    {
        $elf = $this->bear(0, 'Elf', '', [], 'Creature — Elf Warrior');
        $this->bear(0, 'Archer', '', [], 'Creature — Elf Archer');
        $this->bear(0, 'Orc', '', [], 'Creature — Orc');
        $this->bear(1, 'Their Elf', '', [], 'Creature — Elf');
        $gear = $this->equipment($elf, 'Equipped creature gets +1/+1 for each other creature you control that shares a creature type with it.');
        $this->assertSame('3/3', $this->size($elf));
        $this->bear(0, 'Orc Warrior', '', [], 'Creature — Orc Warrior');
        $this->assertSame('4/4', $this->size($elf));
        $this->game->objects[$gear]->attachedTo = null;
        $this->assertSame('2/2', $this->size($elf));
    }

    public function testWhileItFightsAGoblin(): void
    {
        [$hero, $goblin, $bear] = [$this->bear(0, 'Hero'), $this->bear(1, 'Goblin', '', [], 'Creature — Goblin'), $this->bear(1)];
        $this->equipment($hero, 'Equipped creature has first strike as long as it\'s blocking or blocked by a Goblin or Orc.');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$hero]);
        $this->passUntil(Step::DeclareBlockers);
        $this->assertFalse($this->has($hero, 'first strike'));
        $before = $this->game->toArray();
        $this->game->declareBlockers(1, [$bear => $hero]);
        $this->assertFalse($this->has($hero, 'first strike'), 'A Bear is no Goblin.');
        $this->game = $this->game::fromArray($before);
        $this->game->declareBlockers(1, [$goblin => $hero]);
        $this->assertTrue($this->has($hero, 'first strike'));
    }

    public function testTwoAreBetterThanOne(): void
    {
        [$one, $other] = [$this->bear(0, 'One'), $this->bear(0, 'Other')];
        $knuckles = $this->equipment($one, 'Equipped creature has double strike as long as two or more Equipment are attached to it.');
        $second = $this->equipment($other, '', 'Second');
        $this->assertFalse($this->has($one, 'double strike'));
        $this->game->objects[$second]->attachedTo = $one;
        $this->assertTrue($this->has($one, 'double strike'));
        $this->game->objects[$knuckles]->attachedTo = $other;
        $this->assertSame([false, false], [$this->has($one, 'double strike'), $this->has($other, 'double strike')]);
    }

    public function testAnotherAuraIsNeeded(): void
    {
        [$bear, $plain] = [$this->bear(0), $this->bear(0, 'Plain')];
        $coronet = $this->bear(0, 'Coronet', "Enchant creature with another Aura attached to it\nEnchanted creature gets +3/+3.", ['manaCost' => '{0}'], 'Enchantment — Aura', GameObject::HAND);
        $first = $this->aura($bear, 'Enchanted creature gets +1/+1.', 'First');
        $this->rejects(fn () => $this->game->cast(0, $coronet, 0, ["o:{$plain}"]));
        $this->game->cast(0, $coronet, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, '6/6'], [$this->zone($coronet), $this->size($bear)]);
        $this->does('Destroy target enchantment.', [$first]);
        $this->assertSame([GameObject::GRAVEYARD, '2/2'], [$this->zone($coronet), $this->size($bear)], 'It is no other Aura itself.');
    }

    public function testOnlyALegendaryEquipment(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control with a legendary Equipment attached to it attacks, you gain 1 life.');
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $this->equipment($one, '', 'Common');
        $this->equipment($two, '', 'Blade', 'Legendary Artifact — Equipment');
        $life = $this->life(0);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$one, $two]);
        $this->settle();
        $this->assertSame($life + 1, $this->life(0));
    }

    public function testTwoBonusesInEitherOrder(): void
    {
        $bear = $this->bear(0);
        $this->equipment($bear, 'Equipped creature has first strike and gets +1/+0 for each instant and sorcery card in your graveyard.');
        $this->assertSame([true, '2/2'], [$this->has($bear, 'first strike'), $this->size($bear)]);
        $this->bear(0, 'Spell', 'Draw a card.', [], 'Instant', GameObject::GRAVEYARD);
        $this->bear(0, 'Dead', '', [], 'Creature', GameObject::GRAVEYARD);
        $this->assertSame('3/2', $this->size($bear));
    }

    public function testBothAreDestroyed(): void
    {
        [$one, $foe] = [$this->bear(0), $this->bear(1, 'Foe')];
        $gear = $this->equipment($one, 'Whenever equipped creature blocks or becomes blocked by a creature, destroy both creatures.');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$one]);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$foe => $one]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($one), $this->zone($foe), $this->zone($gear)]);
    }

    public function testWhatWasPutThereIsAWolf(): void
    {
        $piper = $this->bear(0, 'Piper', '{T}: You may put a creature card from your hand onto the battlefield. If it\'s a Wolf or Werewolf, untap CARDNAME.');
        $wolf = $this->bear(0, 'Wolf', '', [], 'Creature — Wolf', GameObject::HAND);
        $bear = $this->bear(0, 'Plain', '', [], 'Creature — Bear', GameObject::HAND);
        foreach ([[$bear, true], [$wolf, false]] as [$card, $tapped]) {
            $this->game->objects[$piper]->tapped = false;
            $this->game->activate(0, $piper, 0);
            $this->settle();
            $this->restore();
            $this->answer($card);
            $this->settle();
            $this->assertSame([GameObject::BATTLEFIELD, $tapped], [$this->zone($card), $this->game->objects[$piper]->tapped]);
        }
    }

    public function testAnEquipmentIsPutOn(): void
    {
        $stark = $this->bear(0, 'Smith', '{T}: You may put an artifact card from your hand onto the battlefield. If it\'s an Equipment, attach it to CARDNAME.');
        $gear = $this->bear(0, 'Suit', "Equipped creature gets +2/+2.\nEquip {5}", [], 'Artifact — Equipment', GameObject::HAND);
        $this->game->activate(0, $stark, 0);
        $this->settle();
        $this->answer($gear);
        $this->settle();
        $this->assertSame([$stark, '4/4'], [$this->game->objects[$gear]->attachedTo, $this->size($stark)]);
    }

    public function testTwoOtherTargets(): void
    {
        [$healer, $one, $two] = [$this->bear(0, 'Healer', '{T}: Untap two other target creatures.'), $this->bear(0, 'One'), $this->bear(1, 'Two')];
        $this->rejects(fn () => $this->game->activate(0, $healer, 0, ["o:{$healer}", "o:{$one}"]));
        $this->rejects(fn () => $this->game->activate(0, $healer, 0, ["o:{$one}", "o:{$one}"]));
        $this->game->objects[$one]->tapped = $this->game->objects[$two]->tapped = true;
        $this->game->activate(0, $healer, 0, ["o:{$one}", "o:{$two}"]);
        $this->settle();
        $this->assertSame([false, false], [$this->game->objects[$one]->tapped, $this->game->objects[$two]->tapped]);
    }

    public function testWhoeverHurtsItPays(): void
    {
        $big = $this->bear(0, 'Big', 'Whenever a source deals damage to CARDNAME, that source\'s controller sacrifices that many permanents of their choice.', ['power' => '5', 'toughness' => '5']);
        $foes = [$this->bear(1, 'Foe 1'), $this->bear(1, 'Foe 2'), $this->bear(1, 'Foe 3')];
        $mine = $this->bear(0, 'Mine');
        $spell = $this->bear(1, 'Bolt', 'CARDNAME deals 2 damage to target creature.', ['manaCost' => '{0}'], 'Instant', GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $spell, 0, ["o:{$big}"]);
        for ($i = 0; $i < 4 && $this->game->pendingChoice === null; $i++) {
            $this->resolveOne();
        }
        $this->assertSame(1, $this->game->pendingChoice['seat'] ?? null);
        $this->assertSame('sacrifice', $this->game->decision(1));
        $this->game->chooseSacrifice(1, $this->game->choiceAwaiting()['id'], [$foes[0], $foes[2]]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map(fn (int $id) => $this->zone($id), [...$foes, $mine]));
    }

    public function testOutOfTheWoods(): void
    {
        $this->made(1, 'Enchantment', 'Whenever a creature attacks you, remove that creature from combat.');
        $bear = $this->bear(0);
        $life = $this->life(1);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$bear]);
        $this->settle();
        $this->assertSame([], $this->game->attackers);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame($life, $this->life(1));
    }

    public function testNoNameTwice(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a nontoken creature you control enters, if it doesn\'t have the same name as another creature you control or a creature card in your graveyard, you gain 1 life.');
        $this->bear(0, 'Here');
        $this->bear(0, 'Gone', '', [], 'Creature', GameObject::GRAVEYARD);
        $life = $this->life(0);
        foreach ([['Here', 0], ['Gone', 0], ['New', 1]] as [$name, $more]) {
            $card = $this->bear(0, $name, '', ['manaCost' => '{0}'], 'Creature', GameObject::HAND);
            $this->game->cast(0, $card, 0);
            $this->settle();
            $this->assertSame($life + $more, $this->life(0), $name);
        }
    }

    public function testCrewedByItsToughness(): void
    {
        $ox = $this->bear(0, 'Ox', '', ['power' => '0', 'toughness' => '6']);
        $cart = $this->bear(0, 'Cart', 'Crew 3', ['power' => '4', 'toughness' => '4'], 'Artifact — Vehicle');
        $this->rejects(fn () => $this->game->activate(0, $cart, 0));
        $strong = $this->bear(0, 'Giant Ox', 'This creature crews Vehicles using its toughness rather than its power.', ['power' => '0', 'toughness' => '6']);
        $this->game->activate(0, $cart, 0);
        $this->assertSame([false, true], [$this->game->objects[$ox]->tapped, $this->game->objects[$strong]->tapped]);
    }

    public function testCountersBecomeTokens(): void
    {
        $coils = $this->made(0, 'Artifact', 'At the beginning of your upkeep, if CARDNAME has five or more charge counters on it, remove all of them from it and create that many 3/1 red Elemental creature tokens with haste. Exile them at the beginning of the next end step.');
        $this->game->objects[$coils]->addCounters('charge', 4);
        $turn = $this->game->turn;
        $this->passUntil(Step::PrecombatMain, $turn + 2);
        $this->assertCount(0, $this->tokens(0));
        $this->game->objects[$coils]->addCounters('charge', 2);
        $this->passUntil(Step::PrecombatMain, $turn + 4);
        $this->assertCount(6, $this->tokens(0));
        $this->assertSame([], array_filter($this->game->objects[$coils]->counters));
        $this->passUntil(Step::Upkeep, $turn + 5);
        $this->assertCount(0, $this->tokens(0));
    }

    /** Akki War Paint, Face of Divinity, Rune of Sustenance: "it" is what the Aura is on, never the Aura. */
    public function testWhatAnAuraGivesUnderAConditionGoesToWhatItIsOn(): void
    {
        $bear = $this->bear(0, 'Bear', '');
        $paint = $this->aura($bear, 'As long as enchanted permanent is a creature, it gets +2/+1.', 'Paint', 'artifact or creature');
        $this->assertSame('4/3', $this->size($bear));

        $face = $this->aura($bear, 'As long as another Aura is attached to enchanted creature, it has first strike and lifelink.', 'Face');
        $this->assertTrue($this->has($bear, 'first strike'));
        $this->assertTrue($this->has($bear, 'lifelink'));
        $this->assertFalse($this->has($face, 'lifelink'));

        $this->game->objects[$paint]->zone = GameObject::GRAVEYARD;
        $this->game->objects[$paint]->attachedTo = null;
        $this->assertFalse($this->has($bear, 'first strike'), 'It is the only one now.');
    }

    /** Rumbling Ruin: a count of counters inside a description. */
    public function testCreaturesNoStrongerThanTheCountersOnYoursCantBlock(): void
    {
        $mine = $this->bear(0, 'Mine', '');
        $this->game->objects[$mine]->addCounters('+1/+1', 2);
        $weak = $this->bear(1, 'Weak', '');
        $strong = $this->bear(1, 'Strong', '', ['power' => '3', 'toughness' => '3']);
        $ruin = $this->bear(0, 'Ruin', "When this creature enters, count the number of +1/+1 counters on creatures you control. Creatures your opponents control with power less than or equal to that number can't block this turn.", ['manaCost' => '{0}'], 'Creature — Elemental', GameObject::HAND);
        $this->game->cast(0, $ruin, 0);
        $this->settle();
        $this->assertTrue($this->has($weak, "can't block"));
        $this->assertFalse($this->has($strong, "can't block"));
        $this->assertFalse($this->has($mine, "can't block"));
    }
}
