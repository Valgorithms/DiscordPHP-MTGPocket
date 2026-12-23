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
 * Wordings that one card or two have, each read by the family it belongs to:
 * what an opponent sacrificed or discarded, who was hit this turn, what a
 * cost was paid with, damage that stays, and the like.
 *
 * @covers \MTGPocket\Game\ObjectText
 * @covers \MTGPocket\Game\AmountText
 * @covers \MTGPocket\Game\ConditionText
 * @covers \MTGPocket\Game\Standing
 */
final class LeftOverWordingsTest extends CopyTestCase
{
    /** The other player casts a free instant. */
    private function theyDo(string $text, array $targets = []): void
    {
        $id = $this->made(1, 'Instant', $text, [], GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $id, 0, $targets);
        if ($this->game->triggerAwaitingTargets() === null) {
            $this->settle();
        }
    }

    private function says(string $option, int $seat = 0): void
    {
        $this->assertSame('optional_cost', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    private function counters(int $id): int
    {
        return $this->game->objects[$id]->counter('+1/+1');
    }

    private function attacks(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    private function damageIsDealt(array $blocks = []): void
    {
        while ($this->game->decision(1) !== 'block') {
            $this->game->pass($this->game->priority);
        }
        $this->game->declareBlockers(1, $blocks);
        $this->settle();
        $this->passUntil(Step::PostcombatMain);
        $this->restore();
    }

    /** `Whenever an opponent sacrifices a nontoken permanent, put that card onto the battlefield under your control.` */
    public function testWhatAnOpponentSacrificesComesOver(): void
    {
        $this->made(0, 'Enchantment', 'Whenever an opponent sacrifices a nontoken permanent, put that card onto the battlefield under your control.');
        $bear = $this->bear(1);
        $mine = $this->bear(0, 'Mine');
        $this->does('Each opponent sacrifices a creature of their choice.');
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($bear), $this->game->objects[$bear]->controller]);
        $this->does('Sacrifice a creature.');
        $this->answer($mine);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($mine), 'Only of an opponent.');
    }

    /** `Whenever an opponent sacrifices a nontoken permanent or discards a permanent card, you may put that card from a graveyard onto the battlefield under your control.` */
    public function testWhatAnOpponentDiscardsMayComeOver(): void
    {
        $this->made(0, 'Enchantment', 'Whenever an opponent sacrifices a nontoken permanent or discards a permanent card, you may put that card from a graveyard onto the battlefield under your control.');
        $this->game->players[1]->hand = [];
        $bear = $this->bear(1, zone: GameObject::HAND);
        $this->does('Each opponent discards a card.');
        $this->says('accept');
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($bear), $this->game->objects[$bear]->controller]);
        $spell = $this->made(1, 'Instant', 'Draw a card.', [], GameObject::HAND);
        $this->does('Each opponent discards a card.');
        $this->assertSame([GameObject::GRAVEYARD, null], [$this->zone($spell), $this->game->choiceAwaiting()], 'It is no permanent card.');
    }

    /** `put a +1/+1 counter on target creature you control other than that creature` */
    public function testAnotherThanTheOneTargeted(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control becomes the target of a spell or ability an opponent controls, put a +1/+1 counter on target creature you control other than that creature.');
        [$one, $other, $third] = [$this->bear(0, 'One'), $this->bear(0, 'Other'), $this->bear(0, 'Third')];
        $this->theyDo('Tap target creature.', ["o:{$one}"]);
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$one}"]));
        $this->game->chooseTriggerTargets(0, ["o:{$other}"]);
        $this->settle();
        $this->assertSame([0, 1, 0], [$this->counters($one), $this->counters($other), $this->counters($third)]);
    }

    /** `Destroy each nonland permanent with mana value X whose controller was dealt combat damage by CARDNAME this turn.` */
    public function testWhoWasHitByThisOne(): void
    {
        $dragon = $this->made(0, 'Artifact Creature — Dragon', '{X}: Destroy each nonland permanent with mana value X whose controller was dealt combat damage by CARDNAME this turn. Activate only once each turn.');
        [$mine, $theirs, $large] = [$this->bear(0), $this->bear(1), $this->bear(1, more: ['manaCost' => '{2}{G}'])];
        $lands = $this->lands(0, 'Forest', 4);
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$dragon]);
        $this->damageIsDealt();
        $this->game->activate(0, $dragon, 0, [], 2);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($mine), $this->zone($theirs), $this->zone($large)]);
        $this->assertCount(2, array_filter($lands, fn (int $id) => $this->game->objects[$id]->tapped));
        $again = $this->bear(1);
        $this->passUntil(Step::PrecombatMain, 5);
        $this->game->activate(0, $dragon, 0, [], 2);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($again), 'It hit nobody this turn.');
    }

    /** `target nonland permanent controlled by a player who was dealt combat damage by three or more Pirates this turn` */
    public function testWhoWasHitByThree(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of your end step, gain control of target nonland permanent controlled by a player who was dealt combat damage by three or more Pirates this turn.');
        $pirates = array_map(fn (int $n) => $this->made(0, 'Creature — Human Pirate'), range(1, 3));
        $theirs = $this->bear(1);
        foreach ([3 => [array_slice($pirates, 0, 2), 1], 5 => [$pirates, 0]] as $turn => [$attackers, $controller]) {
            $this->passUntil(Step::DeclareAttackers, $turn);
            $this->game->declareAttackers(0, $attackers);
            $this->damageIsDealt();
            $this->passUntil(Step::End);
            $this->settle();
            $this->assertSame($controller, $this->game->objects[$theirs]->controller);
        }
    }

    /** `Whenever another creature dealt damage this turn by a Spider you controlled dies, …` */
    public function testWhoDealtItDamage(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature dealt damage this turn by a Spider you controlled dies, you gain 1 life.');
        $spider = $this->made(0, 'Creature — Spider', '{T}: CARDNAME deals 1 damage to target creature.');
        $bear = $this->bear(0, 'Biter', '{T}: CARDNAME deals 1 damage to target creature.');
        [$one, $other] = [$this->bear(1), $this->bear(1)];
        $this->passUntil(Step::PrecombatMain, 3);
        $this->game->activate(0, $bear, 0, ["o:{$other}"]);
        $this->settle();
        $this->does('Destroy target creature.', [$other]);
        $this->assertSame(20, $this->life(0));
        $this->game->activate(0, $spider, 0, ["o:{$one}"]);
        $this->settle();
        $this->does('Destroy target creature.', [$one]);
        $this->assertSame(21, $this->life(0));
    }

    /** `Activate only if you've paid or lost four or more {E} this turn.` */
    public function testEnergyThatIsPaidIsCounted(): void
    {
        $box = $this->made(0, 'Artifact', "{T}: Draw a card. Activate only if you've paid or lost four or more {E} this turn.");
        $pump = $this->made(0, 'Artifact', '{E}{E}: You gain 1 life.');
        $this->game->players[0]->energy = 6;
        $this->game->activate(0, $pump, 0);
        $this->settle();
        $this->rejects(fn () => $this->game->activate(0, $box, 0));
        $this->game->activate(0, $pump, 0);
        $this->settle();
        $hand = count($this->game->players[0]->hand);
        $this->game->activate(0, $box, 0);
        $this->settle();
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
    }

    /** `This spell costs {1} less to cast for each land your opponents control that could produce {C}.` */
    public function testLandsThatCouldMakeColorless(): void
    {
        $spell = $this->made(0, 'Sorcery', "This spell costs {1} less to cast for each land your opponents control that could produce {C}.\nDraw a card.", ['manaCost' => '{2}'], GameObject::HAND);
        $this->made(1, 'Land', '{T}: Add {R}.');
        $this->made(1, 'Land', "{T}: Add {C}.\n{T}: Add {R}.");
        $this->rejects(fn () => $this->game->cast(0, $spell));
        $this->made(1, 'Land', '{T}: Add {C}{C}.');
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($spell));
    }

    /** `Whenever you cast a noncreature spell with one or more blue mana symbols in its mana cost, create that many …` */
    public function testSymbolsInTheCostOfASpell(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you cast a noncreature spell with one or more blue mana symbols in its mana cost, create that many 1/1 blue Merfolk creature tokens.');
        $this->lands(0, 'Island', 6);
        $this->does('You gain 1 life.', more: ['manaCost' => '{1}']);
        $this->assertCount(0, $this->tokens(0));
        $this->does('You gain 1 life.', more: ['manaCost' => '{1}{U}{U}']);
        $this->assertCount(2, $this->tokens(0));
    }

    /** `deals damage to any target equal to the number of red mana symbols in the sacrificed creature's mana cost` */
    public function testSymbolsInTheCostOfWhatWasSacrificed(): void
    {
        $gun = $this->made(0, 'Enchantment', "Sacrifice a creature: CARDNAME deals damage to any target equal to the number of red mana symbols in the sacrificed creature's mana cost.");
        $this->bear(0, more: ['manaCost' => '{1}{R}{R/W}{R}']);
        $this->game->activate(0, $gun, 0, ['p:1']);
        $this->settle();
        $this->assertSame(17, $this->life(1));
    }

    /** `Damage isn't removed from CARDNAME during cleanup steps.` */
    public function testDamageStays(): void
    {
        $turtle = $this->bear(0, 'Turtle', "Damage isn't removed from CARDNAME during cleanup steps.", ['toughness' => '4']);
        $this->made(0, 'Enchantment', "Damage isn't removed from creatures your opponents control during cleanup steps.");
        [$mine, $theirs] = [$this->bear(0, more: ['toughness' => '4']), $this->bear(1, more: ['toughness' => '4'])];
        $this->does('CARDNAME deals 2 damage to each creature.');
        $this->passUntil(Step::PrecombatMain, 3);
        $damage = fn (int $id): int => $this->game->objects[$id]->damage;
        $this->assertSame([2, 0, 2], [$damage($turtle), $damage($mine), $damage($theirs)]);
        $this->does('CARDNAME deals 2 damage to each creature.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($turtle), $this->zone($mine), $this->zone($theirs)]);
    }

    /** `Creatures you control can boast twice during each of your turns rather than once.` */
    public function testBoastingTwice(): void
    {
        $viking = $this->bear(0, 'Viking', 'Boast — {0}: You gain 1 life.');
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$viking]);
        $this->game->activate(0, $viking, 0);
        $this->settle();
        $this->rejects(fn () => $this->game->activate(0, $viking, 0));
        $this->made(0, 'Enchantment', 'Creatures you control can boast twice during each of your turns rather than once.');
        $this->game->activate(0, $viking, 0);
        $this->settle();
        $this->rejects(fn () => $this->game->activate(0, $viking, 0));
        $this->assertSame(22, $this->life(0));
    }

    /** `Target creature that's attacking alone gets +1/+1 until end of turn.` */
    public function testAttackingAlone(): void
    {
        [$one, $other] = [$this->bear(0), $this->bear(0)];
        $gun = $this->made(0, 'Enchantment', "{0}: Target creature that's attacking alone gets +1/+1 until end of turn.");
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$one, $other]);
        $this->rejects(fn () => $this->game->activate(0, $gun, 0, ["o:{$one}"]));
        $this->passUntil(Step::DeclareAttackers, 5);
        $this->game->declareAttackers(0, [$one]);
        $this->rejects(fn () => $this->game->activate(0, $gun, 0, ["o:{$other}"]));
        $this->game->activate(0, $gun, 0, ["o:{$one}"]);
        $this->settle();
        $this->assertSame(3, $this->game->power($this->game->objects[$one]));
    }

    /** `Whenever you investigate for the first time each turn, investigate an additional time.` */
    public function testInvestigatingOnceMore(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you investigate for the first time each turn, investigate an additional time.');
        $this->does('Investigate.');
        $this->assertCount(2, $this->tokens(0));
        $this->does('Investigate twice.');
        $this->assertCount(4, $this->tokens(0));
        $this->does('Each opponent investigates.');
        $this->assertCount(4, $this->tokens(0));
    }

    /** `Whenever you discover, discover again for the same value. This ability triggers only once each turn.` */
    public function testDiscoveringAgain(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you discover, discover again for the same value. This ability triggers only once each turn.');
        $this->game->players[0]->library = [];
        $large = $this->bear(0, more: ['manaCost' => '{4}'], zone: GameObject::LIBRARY);
        $small = [$this->bear(0, zone: GameObject::LIBRARY), $this->bear(0, zone: GameObject::LIBRARY), $this->bear(0, zone: GameObject::LIBRARY)];
        $this->does('Discover 3.');
        $this->assertCount(2, array_filter($small, fn (int $id) => $this->zone($id) !== GameObject::LIBRARY));
        $this->assertSame(GameObject::LIBRARY, $this->zone($large));
    }

    /** `exile two cards from your graveyard. If you can't, sacrifice CARDNAME and draw a card.` */
    public function testWhatCannotBeExiled(): void
    {
        $god = $this->bear(0, 'God', "At the beginning of your upkeep, exile two cards from your graveyard. If you can't, sacrifice CARDNAME and draw a card.");
        $cards = array_map(fn (int $n) => $this->bear(0, zone: GameObject::GRAVEYARD), range(1, 3));
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], array_slice($cards, 0, 2));
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD], [$this->zone($cards[0]), $this->zone($cards[1]), $this->zone($god)]);
        $this->passUntil(Step::Upkeep, 5);
        $hand = count($this->game->players[0]->hand);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, $hand + 1], [$this->zone($god), count($this->game->players[0]->hand)]);
    }

    /** `Whenever CARDNAME deals combat damage to a player, they get that many poison counters.` */
    public function testAsMuchPoison(): void
    {
        $dino = $this->bear(0, text: 'Whenever CARDNAME deals combat damage to a player, that player gets that many poison counters.', more: ['power' => '3']);
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$dino]);
        $this->damageIsDealtUntilAsked();
        $this->settle();
        $this->assertSame([3, 17], [$this->game->players[1]->poison, $this->life(1)]);
    }

    /** `return up to that many target permanents that player controls to their owner's hand` */
    public function testAsManyAsItDealt(): void
    {
        $constable = $this->bear(0, text: "Whenever CARDNAME deals combat damage to a player, return up to that many target permanents that player controls to their owner's hand.");
        $theirs = [$this->bear(1), $this->bear(1), $this->bear(1)];
        $mine = $this->bear(0);
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$constable]);
        $this->damageIsDealtUntilAsked();
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$mine}"]));
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, array_map(fn (int $id) => "o:{$id}", $theirs)));
        $this->game->chooseTriggerTargets(0, ["o:{$theirs[0]}", "o:{$theirs[1]}"]);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::HAND, GameObject::BATTLEFIELD], array_map($this->zone(...), $theirs));
    }

    private function damageIsDealtUntilAsked(): void
    {
        for ($i = 0; $i < 10 && $this->game->triggerAwaitingTargets() === null && $this->game->step !== Step::PostcombatMain; $i++) {
            if ($this->game->decision(1) === 'block') {
                $this->game->declareBlockers(1, []);

                continue;
            }
            $this->game->pass($this->game->priority);
        }
        $this->restore();
    }

    /** `Search your library for an artifact or creature card, put it onto the battlefield, then shuffle. It gains haste. Return it to your hand at the beginning of the next end step.` */
    public function testWhatWasFoundIsMeant(): void
    {
        $found = $this->bear(0, zone: GameObject::LIBRARY);
        $this->does('Search your library for an artifact or creature card, put it onto the battlefield, then shuffle. It gains haste. Return it to your hand at the beginning of the next end step.');
        $this->game->take(0, [$found]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($found), $this->game->hasKeyword($this->game->objects[$found], 'haste')]);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($found));
    }

    /** `Choose a number between 0 and 13. Each player sacrifices that many creatures of their choice.` */
    public function testAsManyAsWasChosen(): void
    {
        [$mine, $theirs] = [[$this->bear(0), $this->bear(0), $this->bear(0)], [$this->bear(1)]];
        $this->does('Choose a number between 0 and 13. Each player sacrifices that many creatures of their choice.');
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], '2');
        $this->settle();
        $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], array_slice($mine, 1));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), [...$mine, ...$theirs]));
    }

    /** `Enchanted permanent is a Treasure artifact with "…," and it loses all other abilities.` */
    public function testAPermanentThatBecomesATreasure(): void
    {
        $flyer = $this->bear(1, 'Bird', 'Flying');
        $this->does("Enchant nonland permanent\nEnchanted permanent is a Treasure artifact with \"{T}, Sacrifice this artifact: Add one mana of any color,\" and it loses all other abilities. (If it was a creature, it's no longer a creature.)", [$flyer], type: 'Enchantment — Aura');
        $object = $this->game->objects[$flyer];
        $this->assertSame(['Artifact — Treasure', false, false], [$object->definition()->typeLine, $this->game->isCreature($object), $this->game->hasKeyword($object, 'flying')]);
    }

    /** `Destroy target land that is snow or could produce {C}.` */
    public function testLandsToBreak(): void
    {
        $forest = $this->made(1, 'Basic Land — Forest', '({T}: Add {G}.)');
        [$snow, $waste] = [$this->made(1, 'Basic Snow Land — Forest', '({T}: Add {G}.)'), $this->made(1, 'Land', '{T}: Add {C}.')];
        $spell = $this->made(0, 'Sorcery', 'Destroy target land that is snow or could produce {C}.', [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$forest}"]));
        foreach ([$snow, $waste] as $land) {
            $this->does('Destroy target land that is snow or could produce {C}.', [$land]);
            $this->assertSame(GameObject::GRAVEYARD, $this->zone($land));
        }
    }

    /** `if you've played a land or cast a spell this turn from anywhere other than your hand` */
    public function testPlayedFromElsewhere(): void
    {
        $this->made(0, 'Enchantment', "At the beginning of your end step, if you've played a land or cast a spell this turn from anywhere other than your hand, you gain 1 life.");
        $this->does('You gain 1 life.');
        $this->passUntil(Step::End, 1);
        $this->settle();
        $this->assertSame(21, $this->life(0));
        $this->passUntil(Step::PrecombatMain, 3);
        $spell = $this->made(0, 'Sorcery', "Draw a card.\nFlashback {0}", [], GameObject::GRAVEYARD);
        $this->game->cast(0, $spell, 0, [], ['flashback' => true]);
        $this->settle();
        $this->passUntil(Step::End, 3);
        $this->settle();
        $this->assertSame(22, $this->life(0));
    }

    /** `if an Assassin crewed it this turn` */
    public function testWhoCrewedIt(): void
    {
        $ship = $this->made(0, 'Artifact — Vehicle', "Whenever CARDNAME attacks, if an Assassin crewed it this turn, you gain 3 life.\nCrew 1", ['power' => '3', 'toughness' => '3']);
        $human = $this->made(0, 'Creature — Human');
        $this->passUntil(Step::BeginCombat, 3);
        $this->game->activate(0, $ship, 0);
        $this->settle();
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$ship]);
        $this->settle();
        $this->assertSame(20, $this->life(0));
        $this->does('Destroy target creature.', [$human], type: 'Instant');
        $this->made(0, 'Creature — Human Assassin');
        $this->passUntil(Step::BeginCombat, 5);
        $this->game->activate(0, $ship, 0);
        $this->settle();
        $this->passUntil(Step::DeclareAttackers, 5);
        $this->game->declareAttackers(0, [$ship]);
        $this->settle();
        $this->assertSame(23, $this->life(0));
    }

    /** `Whenever a player casts a noncreature spell, CARDNAME deals damage to that player equal to the number of noncreature spells they've cast this turn.` */
    public function testSpellsTheyHaveCast(): void
    {
        $this->bear(0, 'Lizard', "Whenever a player casts a noncreature spell, CARDNAME deals damage to that player equal to the number of noncreature spells they've cast this turn.");
        $this->does('Draw a card.');
        $this->does('Draw a card.');
        $this->assertSame([17, 20], [$this->life(0), $this->life(1)]);
        $this->theyDo('Draw a card.');
        $this->assertSame([17, 19], [$this->life(0), $this->life(1)]);
    }

    /** `CARDNAME deals damage equal to the revealed card's mana value to that player and each creature that player controls.` */
    public function testDamageAsMuchAsWasRevealed(): void
    {
        [$mine, $small, $large] = [$this->bear(0), $this->bear(1), $this->bear(1, more: ['toughness' => '5'])];
        $this->bear(1, more: ['manaCost' => '{2}{G}'], zone: GameObject::LIBRARY);
        $spell = $this->made(0, 'Sorcery', "Target opponent reveals the top card of their library. CARDNAME deals damage equal to the revealed card's mana value to that player and each creature that player controls. If a land card is revealed this way, return CARDNAME to its owner's hand.", [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ['p:1']);
        $this->settle();
        $this->assertSame([17, 20], [$this->life(1), $this->life(0)]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), [$mine, $small, $large, $spell]));
    }

    /** `Whenever you gain life, you may pay {1}{W}. If you do, put a +1/+1 counter on target creature for each 1 life you gained.` */
    public function testACounterForEachLife(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you gain life, you may pay {1}{W}. If you do, put a +1/+1 counter on target creature for each 1 life you gained.');
        $bear = $this->bear(0);
        $this->lands(0, 'Plains', 2);
        $this->does('You gain 3 life.');
        $this->says('accept');
        $this->assertSame(3, $this->counters($bear));
    }

    /** `draw a card, then you may discard any number of land cards. When you discard one or more cards this way, CARDNAME deals twice that much damage to target creature.` */
    public function testTwiceAsManyAsWereDiscarded(): void
    {
        $land = fn (): int => $this->made(0, 'Land', '{T}: Add {C}.', [], GameObject::HAND);
        $lands = [$land(), $land(), $land()];
        $this->bear(1, 'Large', more: ['toughness' => '9']);
        $this->does('Draw a card, then you may discard any number of land cards. When you discard one or more cards this way, CARDNAME deals twice that much damage to target creature.');
        $this->says('accept');
        $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], array_slice($lands, 0, 2));
        $this->settle();
        $this->assertSame([4], array_values(array_map(fn (GameObject $o) => $o->damage, $this->game->permanents(1))));
    }

    /** `If her sneak cost was paid this turn, instead return that card to the battlefield.` */
    public function testWhetherItSneakedIn(): void
    {
        $text = "Sneak {0}\nWhenever CARDNAME deals combat damage to a player, return target creature card from your graveyard to your hand. If its sneak cost was paid this turn, instead return that card to the battlefield.";
        [$first, $second] = [$this->bear(0, 'Dead', zone: GameObject::GRAVEYARD), $this->bear(0, 'Gone', zone: GameObject::GRAVEYARD)];
        $attacker = $this->bear(0, 'Runner');
        $ninja = $this->bear(0, 'Ninja', $text, zone: GameObject::HAND);
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$attacker]);
        $this->passUntil(Step::DeclareBlockers, 3);
        $this->game->cast(0, $ninja, 0, [], 'sneak');
        $this->settle();
        $this->damageIsDealtUntilAsked();
        $this->game->chooseTriggerTargets(0, ["o:{$first}"]);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($first));
        $this->passUntil(Step::DeclareAttackers, 5);
        $this->game->declareAttackers(0, [$ninja]);
        $this->damageIsDealtUntilAsked();
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($second), 'It was paid two turns ago.');
    }

    public function testWhatIsReadAndWhatIsNot(): void
    {
        $this->assertSame([], self::reads('Exile target Spirit, creature with disturb, or enchantment.')->unsupported);
        $this->assertNotSame([], self::reads('Whenever another creature you control dies, you may sacrifice a permanent other than that creature. If you do, draw a card.', 'Enchantment')->unsupported);
    }
}
