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
use MTGPocket\Tutorial\PracticeBot;

/**
 * What a player untaps when not everything can or has to untap, what Auras are moved and destroyed, several colors
 * at once, and what a spell may be paid with.
 *
 * @covers \MTGPocket\Game\Untapping
 * @covers \MTGPocket\Game\StandingText
 * @covers \MTGPocket\Game\AttachText
 * @covers \MTGPocket\Game\WordChoices
 * @covers \MTGPocket\Game\ManaText
 * @covers \MTGPocket\Game\ManaSources
 * @covers \MTGPocket\Game\PlayText
 * @covers \MTGPocket\Game\AgreeText
 * @covers \MTGPocket\Game\ObjectSelection
 */
final class UntappingTest extends CopyTestCase
{
    private const string ONE_LAND = 'Players can\'t untap more than one land during their untap steps.';

    private const string ONE_CREATURE = 'Players can\'t untap more than one creature during their untap steps.';

    /** Taps some permanents and goes on to the next turn of their controller, player 0. */
    private function nextTurn(int ...$ids): void
    {
        $this->passUntil(Step::PrecombatMain, 2);
        foreach ($ids as $id) {
            $this->game->objects[$id]->tapped = true;
        }
        for ($i = 0; $i < 60 && $this->game->turn < 3; $i++) {
            $this->game->pass($this->game->priority);
        }
        $this->restore();
    }

    /** @return int[] Which of these are tapped. */
    private function tapped(int ...$ids): array
    {
        return array_values(array_filter($ids, fn (int $id) => $this->game->objects[$id]->tapped));
    }

    private function untaps(int ...$ids): void
    {
        $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], $ids);
        $this->restore();
    }

    public function testOnlyOneLandUntapsAndItsPlayerChoosesWhich(): void
    {
        $this->bear(1, 'Orb', self::ONE_LAND, [], 'Artifact');
        [$one, $two, $three] = $this->lands(0, 'Forest', 3);
        $bear = $this->bear(0);
        $this->nextTurn($one, $two, $three, $bear);
        $this->assertSame([$one, $two, $three], $this->tapped($one, $two, $three, $bear), 'The creature untapped already.');
        $this->assertSame(Step::Untap, $this->game->step);
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$one, $two]));
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], []));
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$bear]));
        $this->untaps($two);
        $this->assertSame([$one, $three], $this->tapped($one, $two, $three));
        $this->assertSame(Step::Upkeep, $this->game->step);
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testTheLimitHoldsOnlyWhileItIsUntapped(): void
    {
        $orb = $this->bear(1, 'Orb', 'As long as CARDNAME is untapped, players can\'t untap more than one land during their untap steps.', [], 'Artifact');
        $lands = $this->lands(0, 'Forest', 2);
        $this->nextTurn($orb, ...$lands);
        $this->assertSame([], $this->tapped(...$lands));
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testNothingIsAskedWhenAllCanUntap(): void
    {
        $this->bear(1, 'Orb', self::ONE_LAND, [], 'Artifact');
        [$land] = $this->lands(0, 'Forest', 2);
        $this->nextTurn($land);
        $this->assertSame([], $this->tapped($land));
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testTwoLimitsAreKeptAtOnce(): void
    {
        $this->bear(1, 'Orb', self::ONE_LAND, [], 'Artifact');
        $this->bear(1, 'Smoke', self::ONE_CREATURE, [], 'Enchantment');
        [$one, $two] = $this->lands(0, 'Forest', 2);
        [$bear, $wolf] = [$this->bear(0), $this->bear(0, 'Wolf')];
        $this->nextTurn($one, $two, $bear, $wolf);
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$one, $two]));
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$one]));
        $this->untaps($one, $wolf);
        $this->assertSame([$two, $bear], $this->tapped($one, $two, $bear, $wolf));
    }

    public function testAnEmblemLimitsOnlyOpponents(): void
    {
        $this->does('You get an emblem with "Your opponents can\'t untap more than two permanents during their untap steps."');
        $lands = $this->lands(0, 'Forest', 3);
        $this->nextTurn(...$lands);
        $this->assertSame([], $this->tapped(...$lands));
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testAPlayerMayLeaveSomethingTapped(): void
    {
        $stays = $this->bear(0, 'Statue', 'You may choose not to untap CARDNAME during your untap step.');
        $other = $this->bear(0);
        $this->nextTurn($stays, $other);
        $this->assertSame([$stays], $this->tapped($stays, $other));
        $this->untaps();
        $this->assertSame([$stays], $this->tapped($stays, $other));
        $this->assertSame(Step::Upkeep, $this->game->step);
    }

    public function testAPlayerMayUntapItAllTheSame(): void
    {
        $stays = $this->bear(0, 'Statue', 'You may choose not to untap CARDNAME during your untap step.');
        $this->nextTurn($stays);
        $this->untaps($stays);
        $this->assertSame([], $this->tapped($stays));
    }

    public function testThePracticeBotGivesAnAnswerThatIsTaken(): void
    {
        $this->bear(1, 'Orb', self::ONE_LAND, [], 'Artifact');
        $lands = $this->lands(0, 'Forest', 3);
        $this->nextTurn(...$lands);
        (new PracticeBot())->act($this->game, 0);
        $this->assertCount(2, $this->tapped(...$lands));
    }

    public function testAnAuraMovesToAnotherCreature(): void
    {
        [$mine, $theirs, $other] = [$this->bear(0), $this->bear(1), $this->bear(1, 'Other')];
        $aura = $this->bear(0, 'Strength', "Enchant creature\nEnchanted creature gets +2/+2.", [], 'Enchantment — Aura');
        $this->game->objects[$aura]->attachedTo = $theirs;
        $this->does('Attach target Aura attached to a creature to another creature.', [$aura]);
        $this->assertEqualsCanonicalizing([$mine, $other], $this->game->choiceAwaiting()['cards'] ?? $this->game->choiceAwaiting()['options']);
        $this->answer($mine);
        $this->assertSame([$mine, null], [$this->game->objects[$aura]->attachedTo, $this->game->objects[$mine]->attachedTo]);

        $this->does('Attach target Aura attached to a permanent to another permanent with the same controller.', [$aura]);
        $this->assertSame($mine, $this->game->objects[$aura]->attachedTo, 'Nothing else of that player can be enchanted.');
    }

    public function testAnEquipmentMovesToTheChosenCreature(): void
    {
        [$one, $two] = [$this->bear(0), $this->bear(0, 'Other')];
        $sword = $this->bear(0, 'Sword', "Equipped creature gets +2/+2.\nEquip {1}", [], 'Artifact — Equipment');
        $this->does('Attach target Equipment you control to a creature you control.', [$sword]);
        $this->answer($two);
        $this->assertSame([$two, null], [$this->game->objects[$sword]->attachedTo, $this->game->objects[$one]->attachedTo]);
    }

    public function testWhatIsAttachedGoesWithTheCreatures(): void
    {
        [$bear, $land] = [$this->bear(0), $this->lands(0, 'Forest', 1)[0]];
        $aura = $this->bear(0, 'Strength', "Enchant creature\nEnchanted creature gets +2/+2.", [], 'Enchantment — Aura');
        $this->game->objects[$aura]->attachedTo = $bear;
        $growth = $this->bear(0, 'Growth', "Enchant land\nEnchanted land has \"{T}: Add {G}{G}.\"", [], 'Enchantment — Aura');
        $this->game->objects[$growth]->attachedTo = $land;
        [$worn, $loose] = array_map(fn (string $name) => $this->bear(0, $name, "Equipped creature gets +2/+2.\nEquip {1}", [], 'Artifact — Equipment'), ['Worn', 'Loose']);
        $this->game->objects[$worn]->attachedTo = $bear;
        $this->does('Destroy all creatures and all permanents attached to creatures.');
        $this->assertSame(
            [GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD],
            array_map($this->zone(...), [$bear, $aura, $worn, $growth, $loose])
        );
    }

    public function testARoleForEachOfThem(): void
    {
        [$one, $two] = [$this->bear(0), $this->bear(0, 'Other')];
        $this->does('One or two target creatures each gain haste until end of turn. For each of those creatures, create a Monster Role token attached to it.', [$one, $two]);
        $this->assertEqualsCanonicalizing([$one, $two], array_column($this->tokens(0), 'attachedTo'));
        $this->assertSame([3, 3], [$this->game->power($this->game->objects[$one]), $this->game->power($this->game->objects[$two])]);
    }

    public function testARoleForEachCreatureOfAKind(): void
    {
        [$rat, $bear] = [$this->bear(0, 'Rat', '', [], 'Creature — Rat'), $this->bear(0)];
        $this->does('For each Rat you control, create a Wicked Role token attached to that Rat.');
        $this->assertSame([$rat], array_column($this->tokens(0), 'attachedTo'));
        $this->assertSame([3, 2], [$this->game->power($this->game->objects[$rat]), $this->game->power($this->game->objects[$bear])]);
    }

    public function testSeveralColorsAreChosenOneAfterAnother(): void
    {
        $bear = $this->bear(1);
        $this->does('Target creature becomes the color or colors of your choice until end of turn.', [$bear]);
        foreach (['U', 'R', 'done'] as $word) {
            $this->restore();
            $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], $word);
        }
        $this->settle();
        $this->assertEqualsCanonicalizing(['U', 'R'], $this->game->objects[$bear]->definition()->colors);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame(['G'], $this->game->objects[$bear]->definition()->colors);
    }

    public function testAtLeastOneColorIsChosen(): void
    {
        $bear = $this->bear(1);
        $this->does('Target creature becomes the color or colors of your choice until end of turn.', [$bear]);
        $this->rejects(fn () => $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'done'));
    }

    public function testBlitzFromTheGraveyardButNothingElse(): void
    {
        $dog = $this->bear(0, 'Dog', "Blitz—{2}{B}{B}, Pay 2 life.\nYou may cast CARDNAME from your graveyard using its blitz ability.", ['manaCost' => '{B}', 'colors' => ['B']], zone: GameObject::GRAVEYARD);
        $this->lands(0, 'Swamp', 4);
        $this->rejects(fn () => $this->game->cast(0, $dog));
        $ways = array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $dog), 'how');
        $this->assertCount(1, $ways);
        $this->game->cast(0, $dog, 0, [], $ways[0]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 18], [$this->zone($dog), $this->life(0)]);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$dog], 'haste'));
    }

    public function testOnlyCreaturesWithoutAbilitiesGetTheBonus(): void
    {
        [$bear, $flyer] = [$this->bear(0), $this->bear(1, 'Flyer', 'Flying')];
        $this->bear(0, 'Petroglyphs', 'Creatures with no abilities get +2/+2.', [], 'Enchantment');
        $this->assertSame([4, 2], [$this->game->power($this->game->objects[$bear]), $this->game->power($this->game->objects[$flyer])]);
        $this->does('Target creature gains trample until end of turn.', [$bear]);
        $this->assertSame(2, $this->game->power($this->game->objects[$bear]), 'It has an ability now.');
    }

    public function testOnlyAPlayerWhoWasDealtDamageByItIsATarget(): void
    {
        $akuba = $this->bear(0, 'Akuba', '{0}: Target player dealt damage by CARDNAME this turn loses 1 life.');
        $this->rejects(fn () => $this->game->activate(0, $akuba, 0, ['p:1']));
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$akuba]);
        $this->passUntil(Step::EndCombat);
        $this->rejects(fn () => $this->game->activate(0, $akuba, 0, ['p:0']));
        $this->game->activate(0, $akuba, 0, ['p:1']);
        $this->settle();
        $this->assertSame([20, 17], [$this->life(0), $this->life(1)]);
    }

    public function testItIsRememberedWhenItIsSacrificed(): void
    {
        $hope = $this->bear(0, 'Hope', 'Sacrifice CARDNAME: Until your next turn, target player who was dealt combat damage by CARDNAME this turn can\'t cast noncreature spells.');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$hope]);
        $this->passUntil(Step::EndCombat);
        $this->game->activate(0, $hope, 0, ['p:1']);
        $this->settle();
        $bolt = $this->bear(1, 'Bolt', 'You gain 3 life.', ['manaCost' => '{0}'], 'Instant', GameObject::HAND);
        $this->game->pass(0);
        $this->rejects(fn () => $this->game->cast(1, $bolt));
    }

    public function testOnlyManaOfCreaturesPaysForIt(): void
    {
        $myr = $this->bear(0, 'Myr', 'Spend only mana produced by creatures to cast this spell.', ['manaCost' => '{2}', 'colors' => []], zone: GameObject::HAND);
        $this->lands(0, 'Forest', 3);
        $elf = $this->bear(0, 'Elf', '{T}: Add {G}.');
        $this->rejects(fn () => $this->game->cast(0, $myr));
        $other = $this->bear(0, 'Druid', '{T}: Add {G}.');
        $this->game->cast(0, $myr);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($myr));
        $this->assertSame([$elf, $other], $this->tapped($elf, $other));
    }

    public function testNoManaPaysForItButConvokeAndDelveDo(): void
    {
        $necropolis = $this->bear(0, 'Necropolis', "You can't spend mana to cast this spell.\nConvoke, delve\nTrample", ['manaCost' => '{3}{B/G}{B/G}', 'colors' => ['B', 'G']], zone: GameObject::HAND);
        $this->lands(0, 'Forest', 7);
        $this->rejects(fn () => $this->game->cast(0, $necropolis));
        $this->bear(0);
        $this->bear(0, 'Second');
        foreach (range(1, 3) as $n) {
            $this->bear(0, "Dead {$n}", zone: GameObject::GRAVEYARD);
        }
        $this->game->cast(0, $necropolis);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($necropolis));
        $this->assertCount(0, $this->tapped(...array_map(fn (GameObject $o) => $o->id, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->printed()->isLand()))));
    }

    public function testOnlyBlackManaPaysForX(): void
    {
        $rats = $this->bear(0, 'Rats', '{X}: CARDNAME deals X damage to each creature and each player. Spend only black mana on X.', ['toughness' => '9']);
        $this->lands(0, 'Swamp', 2);
        $this->lands(0, 'Forest', 3);
        $this->rejects(fn () => $this->game->activate(0, $rats, 0, [], 3));
        $this->game->activate(0, $rats, 0, [], 2);
        $this->settle();
        $this->assertSame([18, 18], [$this->life(0), $this->life(1)]);
    }

    public function testASpellWhoseXIsBlack(): void
    {
        $drain = $this->bear(0, 'Drain', "Spend only black mana on X.\nCARDNAME deals X damage to any target and you gain X life.", ['manaCost' => '{X}{1}{B}', 'colors' => ['B']], 'Sorcery', GameObject::HAND);
        $this->lands(0, 'Swamp', 3);
        $this->lands(0, 'Forest', 3);
        $this->rejects(fn () => $this->game->cast(0, $drain, 3, ['p:1']));
        $this->game->cast(0, $drain, 2, ['p:1']);
        $this->settle();
        $this->assertSame([22, 18], [$this->life(0), $this->life(1)]);
    }

    public function testWhatSharesACardTypeWithTheExiledCardCostsLess(): void
    {
        $anvil = $this->bear(0, 'Anvil', "Imprint — When CARDNAME enters, you may exile a nonland card from your hand.\nSpells you cast that share a card type with the exiled card cost {2} less to cast.", ['manaCost' => '{0}'], 'Artifact', GameObject::HAND);
        $gone = $this->bear(0, 'Gone', zone: GameObject::HAND);
        $this->game->cast(0, $anvil);
        $this->settle();
        for ($i = 0; $i < 3 && $this->game->choiceAwaiting() !== null; $i++) {
            $this->game->decision(0) === 'pick'
                ? $this->answer($gone)
                : $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
            $this->settle();
        }
        $this->assertSame(GameObject::EXILE, $this->zone($gone));
        $big = $this->bear(0, 'Big', more: ['manaCost' => '{3}'], zone: GameObject::HAND);
        $rite = $this->bear(0, 'Rite', 'Draw a card.', ['manaCost' => '{3}'], 'Sorcery', GameObject::HAND);
        $this->lands(0, 'Forest', 1);
        $this->rejects(fn () => $this->game->cast(0, $rite));
        $this->game->cast(0, $big);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($big));
    }

    public function testAPlayerIsHitForPlayingWhatSharesATypeWithTheExiledCard(): void
    {
        $this->bear(1, 'Dead', zone: GameObject::GRAVEYARD);
        $this->does("When CARDNAME enters, exile a card from a graveyard.\nWhenever a player plays a land or casts a spell, if it shares a card type with the exiled card, CARDNAME deals 2 damage to that player.", type: 'Creature — Vampire', more: ['power' => '2', 'toughness' => '2']);
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer(array_values($this->game->choiceAwaiting()['cards'])[0]);
        }
        $this->does('You gain 1 life.');
        $this->assertSame(21, $this->life(0), 'A sorcery is no creature.');
        $bear = $this->bear(0, 'Free', '', ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $bear);
        $this->settle();
        $this->assertSame(19, $this->life(0));
        $land = $this->made(0, 'Basic Land — Forest', '', ['name' => 'Forest'], GameObject::HAND);
        $this->game->playLand(0, $land);
        $this->settle();
        $this->assertSame(19, $this->life(0));
    }

    public function testOneCreatureOfEachColorComesBack(): void
    {
        [$green, $blue, $second] = [
            $this->bear(0, 'Green', zone: GameObject::GRAVEYARD),
            $this->bear(0, 'Blue', more: ['colors' => ['U'], 'manaCost' => '{U}'], zone: GameObject::GRAVEYARD),
            $this->bear(0, 'Second', zone: GameObject::GRAVEYARD),
        ];
        $gallery = $this->bear(0, 'Gallery', 'For each color, return up to one target creature card of that color from your graveyard to your hand.', ['manaCost' => '{0}'], 'Sorcery', GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $gallery, 0, ['-', '-', '-', '-', "o:{$blue}"]));
        $this->game->cast(0, $gallery, 0, ['-', "o:{$blue}", '-', '-', "o:{$green}"]);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::HAND, GameObject::GRAVEYARD], array_map($this->zone(...), [$green, $blue, $second]));
    }

    public function testAurasOnOnesOwnPermanentsHaveUmbraArmor(): void
    {
        $this->bear(0, 'Mystic', 'Auras attached to permanents you control have umbra armor.');
        [$mine, $theirs] = [$this->bear(0), $this->bear(1)];
        $auras = [];
        foreach ([$mine, $theirs] as $host) {
            $auras[] = $aura = $this->bear(0, "Strength {$host}", "Enchant creature\nEnchanted creature gets +2/+2.", [], 'Enchantment — Aura');
            $this->game->objects[$aura]->attachedTo = $host;
        }
        $this->does('Destroy target creature.', [$mine]);
        $this->does('Destroy target creature.', [$theirs]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), [$mine, $auras[0], $theirs]));
    }

    public function testTheBattlefieldAndTheGraveyards(): void
    {
        [$small, $big] = [$this->bear(1), $this->bear(1, 'Big', more: ['manaCost' => '{4}', 'power' => '4', 'toughness' => '4'])];
        [$dead, $deadBig, $spell] = [
            $this->bear(1, 'Dead', zone: GameObject::GRAVEYARD),
            $this->bear(0, 'Dead big', more: ['manaCost' => '{4}'], zone: GameObject::GRAVEYARD),
            $this->bear(0, 'Spell', 'Draw a card.', [], 'Sorcery', GameObject::GRAVEYARD),
        ];
        $this->does('Exile all creatures and planeswalkers with mana value 3 or less from the battlefield and all creature and planeswalker cards with mana value 3 or less from all graveyards.');
        $this->assertSame(
            [GameObject::EXILE, GameObject::BATTLEFIELD, GameObject::EXILE, GameObject::GRAVEYARD, GameObject::GRAVEYARD],
            array_map($this->zone(...), [$small, $big, $dead, $deadBig, $spell])
        );
        $this->does('Return all creatures on the battlefield and all creature cards in graveyards to their owners\' hands.');
        $this->assertSame([GameObject::HAND, GameObject::HAND, GameObject::GRAVEYARD], array_map($this->zone(...), [$big, $deadBig, $spell]));
    }

    public function testThoseThatShareATypeWithTheExiledCardGetACounter(): void
    {
        $dead = $this->bear(0, 'Dead', zone: GameObject::GRAVEYARD);
        [$bear, $elf] = [$this->bear(0), $this->bear(0, 'Elf', '', [], 'Creature — Elf')];
        $this->does("When CARDNAME enters or dies, you may exile another creature card from your graveyard. When you do, put a +1/+1 counter on each creature you control other than CARDNAME that shares a creature type with the exiled card.", type: 'Creature — Bear', more: ['power' => '2', 'toughness' => '2']);
        for ($i = 0; $i < 3 && $this->game->choiceAwaiting() !== null; $i++) {
            $this->game->decision(0) === 'pick'
                ? $this->answer($dead)
                : $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
            $this->settle();
        }
        $this->assertSame(GameObject::EXILE, $this->zone($dead));
        $this->assertSame([3, 2], [$this->game->power($this->game->objects[$bear]), $this->game->power($this->game->objects[$elf])]);
    }

    public function testCountersForOnesOwnHandAndFewerForTheirs(): void
    {
        $this->passUntil(Step::PrecombatMain, 2);
        $monk = $this->bear(0, 'Monk', 'At the beginning of your upkeep, put a +1/+1 counter on CARDNAME for each card in your hand, then remove a +1/+1 counter from CARDNAME for each card in target opponent\'s hand.');
        $this->passUntil(Step::Upkeep, 3);
        [$mine, $theirs] = [count($this->game->players[0]->hand), count($this->game->players[1]->hand)];
        $this->settle();
        $this->assertSame(max(0, $mine - $theirs), $this->game->objects[$monk]->counters['+1/+1'] ?? 0);
    }
}
