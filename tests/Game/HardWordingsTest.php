<?php

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

declare(strict_types=1);

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/** Rules that one or two cards have for themselves, played out. */
final class HardWordingsTest extends CopyTestCase
{
    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    private function says(string $option, int $seat = 0): void
    {
        $this->assertSame('optional_cost', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    private function word(string $word, int $seat = 0): void
    {
        $this->assertSame('word', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseWord($seat, $this->game->choiceAwaiting()['id'], $word);
        $this->settle();
    }

    /** @param int[] $ids */
    private function takes(array $ids, int $seat = 0): void
    {
        $this->game->take($seat, $ids);
        $this->settle();
    }

    /** @param int[] $ids */
    private function picks(array $ids, int $seat = 0): void
    {
        $this->assertSame('sacrifice', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseSacrifice($seat, $this->game->choiceAwaiting()['id'], $ids);
        $this->settle();
    }

    private function uses(int $id, int $index = 0, array $targets = [], int $seat = 0, ?int $x = null): void
    {
        $this->game->activate($seat, $id, $index, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets), $x);
        $this->settle();
    }

    private function attacks(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers($this->game->active, $ids);
        $this->settle();
    }

    /** Chooses the targets of what waits for them. */
    private function aims(int|string ...$targets): void
    {
        $this->assertNotNull($this->game->triggerAwaitingTargets());
        $this->game->chooseTriggerTargets(0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    /** The first way there is to cast a card now, or none. */
    private function how(int $id, int $seat = 0): ?string
    {
        return array_values(array_filter($this->game->plays($seat), fn (array $play) => $play['id'] === $id))[0]['how'] ?? null;
    }

    /** Puts cards on top of a library, the last one on top. */
    private function onTop(int $seat, array ...$cards): array
    {
        return array_map(fn (array $card) => $this->bear($seat, $card[0], $card[2] ?? '', $card[3] ?? [], $card[1] ?? 'Creature — Bear', GameObject::LIBRARY), $cards);
    }

    /** Arena; Evangelize: the opponent says which of theirs, once it is on the stack. */
    public function testATargetOfAnOpponentsChoice(): void
    {
        $arena = $this->made(0, 'Land', "{T}: Tap target creature you control and target creature of an opponent's choice they control. Those creatures fight each other.");
        $mine = $this->bear(0, 'Mine', '', ['power' => '3', 'toughness' => '3']);
        [$one, $two] = [$this->bear(1, 'One'), $this->bear(1, 'Two')];
        $this->game->activate(0, $arena, 0, ["o:{$mine}", "o:{$one}"]);
        $asked = $this->game->triggerAwaitingTargets();
        $this->assertSame(1, $this->game->choosesTargets($asked));
        $this->assertSame([["o:{$mine}"], ["o:{$one}", "o:{$two}"]], $this->game->awaitedTargets());
        $this->restore();
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$mine}", "o:{$two}"]));
        $this->rejects(fn () => $this->game->chooseTriggerTargets(1, ["o:{$one}", "o:{$two}"]));
        $this->game->chooseTriggerTargets(1, ["o:{$mine}", "o:{$two}"]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($one), $this->zone($two)]);
        $this->assertSame([true, 2, false], [$this->game->objects[$mine]->tapped, $this->game->objects[$mine]->damage, $this->game->objects[$one]->tapped]);

        // Of one there is nothing to choose.
        $spell = $this->made(0, 'Sorcery', "Gain control of target creature of an opponent's choice they control.", [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$mine}"]));
        $this->game->cast(0, $spell, 0, ["o:{$one}"]);
        $this->assertNull($this->game->triggerAwaitingTargets());
        $this->settle();
        $this->assertSame(0, $this->game->objects[$one]->controller);
    }

    /** What triggers on being a target does so for the one that was chosen, and only for that one. */
    public function testOnlyTheChosenOneBecomesATarget(): void
    {
        $text = 'When CARDNAME becomes the target of a spell or ability, you gain 5 life.';
        [$one, $two] = [$this->bear(1, 'One', $text), $this->bear(1, 'Two', $text)];
        $this->game->cast(0, $this->made(0, 'Sorcery', "Gain control of target creature of an opponent's choice they control.", [], GameObject::HAND), 0, ["o:{$one}"]);
        $this->game->chooseTriggerTargets(1, ["o:{$one}"]);
        $this->settle();
        $this->assertSame([25, 0, 1], [$this->life(1), $this->game->objects[$one]->controller, $this->game->objects[$two]->controller]);
    }

    /** Leviathan; Floodtide Serpent: attacking costs something besides mana. */
    public function testAttackingCostsAPermanent(): void
    {
        $leviathan = $this->bear(0, 'Leviathan', "CARDNAME can't attack unless you sacrifice two Islands.");
        $serpent = $this->bear(0, 'Serpent', "CARDNAME can't attack unless you return an enchantment you control to its owner's hand.");
        [$island] = $this->lands(0, 'Island', 1);
        $aura = $this->made(0, 'Enchantment');
        $this->passUntil(Step::DeclareAttackers);
        $this->assertFalse($this->game->canPayCombat(0, [$leviathan], 'attack'));
        $this->assertTrue($this->game->canPayCombat(0, [$serpent], 'attack'));
        $this->rejects(fn () => $this->game->declareAttackers(0, [$leviathan]));
        [$other] = $this->lands(0, 'Island', 1);
        $this->restore();
        $this->assertSame("sacrifice two Islands and return an enchantment you control to its owner's hand", $this->game->combatPrice([$leviathan, $serpent], 'attack'));
        $this->game->declareAttackers(0, [$leviathan, $serpent]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::HAND], [$this->zone($island), $this->zone($other), $this->zone($aura)]);
        $this->assertSame([$leviathan, $serpent], array_keys($this->game->attackers));
    }

    /** Staying at home costs nothing, and nobody has to pay to attack. */
    public function testNobodyHasToPayToAttack(): void
    {
        $this->bear(0, 'Leviathan', "CARDNAME attacks each combat if able.\nCARDNAME can't attack unless you sacrifice two Islands.");
        $this->lands(0, 'Island', 2);
        $this->attacks();
        $this->assertSame([], $this->game->attackers);
        $this->assertCount(3, $this->game->permanents(0));
    }

    /** Jötun Grunt: each time from a single graveyard. */
    public function testAnUpkeepOfCardsFromASingleGraveyard(): void
    {
        $grunt = $this->bear(0, 'Grunt', "Cumulative upkeep—Put two cards from a single graveyard on the bottom of their owner's library.");
        $mine = $this->bear(0, 'Mine', '', [], 'Creature — Bear', GameObject::GRAVEYARD);
        $theirs = [$this->bear(1, 'One', '', [], 'Creature — Bear', GameObject::GRAVEYARD), $this->bear(1, 'Two', '', [], 'Creature — Bear', GameObject::GRAVEYARD)];
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->says('accept');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::LIBRARY, GameObject::LIBRARY], array_map($this->zone(...), [$mine, ...$theirs]));
        $this->assertEqualsCanonicalizing($theirs, array_slice($this->game->players[1]->library, 0, 2));
        $this->assertSame(1, $this->counters($grunt, 'age'));

        // The second time it is two of them, and three cards are only one.
        $this->bear(0, 'Mine', '', [], 'Creature — Bear', GameObject::GRAVEYARD);
        $this->bear(1, 'Three', '', [], 'Creature — Bear', GameObject::GRAVEYARD);
        $this->passUntil(Step::Upkeep, 5);
        $this->settle();
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($grunt));
    }

    /** Herald of Leshrac: a land of the opponent's, for as long as the game lasts. */
    public function testAnUpkeepThatTakesALand(): void
    {
        $herald = $this->bear(0, 'Herald', "Cumulative upkeep—Gain control of a land you don't control.\nCARDNAME gets +1/+1 for each land you control but don't own.\nWhen CARDNAME leaves the battlefield, each player gains control of each land they own that you control.");
        [$one, $two] = $this->lands(1, 'Forest', 2);
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->says('accept');
        $this->assertSame([[0, 1], 3], [[$this->game->objects[$one]->controller, $this->game->objects[$two]->controller], $this->game->power($this->game->objects[$herald])]);
        // Two of them are needed the next time, and there is one.
        $this->passUntil(Step::Upkeep, 5);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 1, 1], [$this->zone($herald), $this->game->objects[$one]->controller, $this->game->objects[$two]->controller]);
    }

    /** Balduvian Fallen: only the mana of those colors. */
    public function testManaSpentOnAnUpkeep(): void
    {
        $fallen = $this->bear(0, 'Fallen', "Cumulative upkeep {1}\nWhenever CARDNAME's cumulative upkeep is paid, it gets +1/+0 until end of turn for each {B} or {R} spent this way.");
        $this->lands(0, 'Forest', 1);
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->says('accept');
        $this->assertSame(2, $this->game->power($this->game->objects[$fallen]));
        $this->lands(0, 'Swamp', 1);
        $this->passUntil(Step::Upkeep, 5);
        $this->settle();
        $this->says('accept');
        $this->assertSame([3, 2], [$this->game->power($this->game->objects[$fallen]), $this->counters($fallen, 'age')]);
    }

    /** Dauntless Bodyguard: the one that was chosen, also once it has been sacrificed itself. */
    public function testACreatureChosenAsItEntered(): void
    {
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $theirs = $this->bear(1, 'Theirs');
        $guard = $this->bear(0, 'Guard', "As CARDNAME enters, choose another creature you control.\nSacrifice CARDNAME: The chosen creature gains indestructible until end of turn.", ['manaCost' => '{0}'], 'Creature — Human', GameObject::HAND);
        $this->game->cast(0, $guard);
        $this->settle();
        $this->assertNotSame(GameObject::BATTLEFIELD, $this->zone($guard));
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$theirs]));
        $this->picks([$two]);
        $this->uses($guard);
        $this->assertSame([false, true], array_map(fn (int $id) => $this->game->hasKeyword($this->game->objects[$id], 'indestructible'), [$one, $two]));
    }

    /** Tyrannical Pitlord: for as long as it is there, and what is chosen goes with it. */
    public function testTheChosenCreatureGoesWithIt(): void
    {
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $pitlord = $this->bear(0, 'Pitlord', "As CARDNAME enters, choose another creature you control.\nThe chosen creature gets +3/+3 and has flying.\nWhen CARDNAME leaves the battlefield, sacrifice the chosen creature.", ['manaCost' => '{0}'], 'Creature — Demon', GameObject::HAND);
        $this->game->cast(0, $pitlord);
        $this->settle();
        $this->picks([$one]);
        $this->restore();
        $this->assertSame([5, 2, 2], array_map(fn (int $id) => $this->game->power($this->game->objects[$id]), [$one, $two, $pitlord]));
        // Once it is another object it is no longer the one that was chosen.
        $this->does('Return target creature to its owner\'s hand.', [$pitlord]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($one), $this->zone($two)]);
    }

    /** A chosen creature that leaves and comes back is not the chosen one any more. */
    public function testTheChosenCreatureComesBackAsAnother(): void
    {
        $one = $this->bear(0, 'One');
        $pitlord = $this->bear(0, 'Pitlord', "As CARDNAME enters, choose another creature you control.\nThe chosen creature gets +3/+3 and has flying.", ['manaCost' => '{0}'], 'Creature — Demon', GameObject::HAND);
        $this->game->cast(0, $pitlord);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->picks([$one]);
        }
        $this->assertSame(5, $this->game->power($this->game->objects[$one]));
        $this->does('Exile target creature, then return it to the battlefield under its owner\'s control.', [$one]);
        $this->assertSame(2, $this->game->power($this->game->objects[$one]));
    }

    /** Scheming Fence: what the chosen permanent can no longer do, it can, with any mana, but no loyalty ability. */
    public function testItTakesTheAbilitiesOfWhatWasChosen(): void
    {
        $theirs = $this->made(1, 'Artifact', '{U}: You gain 2 life.');
        $other = $this->made(1, 'Artifact', '{0}: You gain 3 life.');
        $fence = $this->bear(0, 'Fence', "As CARDNAME enters, you may choose a nonland permanent.\nActivated abilities of the chosen permanent can't be activated.\nCARDNAME has all activated abilities of the chosen permanent except for loyalty abilities. You may spend mana as though it were mana of any color to activate those abilities.", ['manaCost' => '{0}'], 'Creature — Human', GameObject::HAND);
        $this->lands(0, 'Forest', 1);
        $this->lands(1, 'Island', 1);
        $this->game->cast(0, $fence);
        $this->settle();
        $this->picks([$theirs]);
        $this->uses($fence);
        $this->assertSame(22, $this->life(0));
        $this->game->pass(0);
        $this->rejects(fn () => $this->game->activate(1, $theirs, 0));
        $this->game->activate(1, $other, 0);
        $this->settle();
        $this->assertSame(23, $this->life(1));
    }

    /** Zenos yae Galvus: chosen once it is there, spared, and waited for. */
    public function testItWaitsForTheChosenCreature(): void
    {
        [$one, $two, $mine] = [$this->bear(1, 'One'), $this->bear(1, 'Two'), $this->bear(0, 'Mine')];
        $zenos = $this->bear(0, 'Zenos', "When CARDNAME enters, choose a creature an opponent controls. Until end of turn, creatures other than CARDNAME and the chosen creature get -2/-2.\nWhen the chosen creature leaves the battlefield, you gain 4 life.", ['manaCost' => '{0}'], 'Creature — Human', GameObject::HAND);
        $this->game->cast(0, $zenos);
        $this->settle();
        $this->picks([$one]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$one, $two, $mine, $zenos]));
        $this->assertSame(20, $this->life(0));
        $this->does('Destroy target creature.', [$one]);
        $this->assertSame(24, $this->life(0));
    }

    /** Grifter's Blade: attached as it enters, so nothing sees it unattached. */
    public function testAnEquipmentThatEntersAttached(): void
    {
        [$one, $two, $theirs] = [$this->bear(0, 'One'), $this->bear(0, 'Two'), $this->bear(1, 'Theirs')];
        $text = "As CARDNAME enters, choose a creature you control it could be attached to. If you do, it enters attached to that creature.\nEquipped creature gets +1/+1.\nEquip {1}";
        $blade = $this->made(0, 'Artifact — Equipment', $text, [], GameObject::HAND);
        $this->game->cast(0, $blade);
        $this->settle();
        $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $theirs));
        $this->answer($two);
        $this->assertSame([$two, 3], [$this->game->objects[$blade]->attachedTo, $this->game->power($this->game->objects[$two])]);

        // With no creature it enters all the same.
        $this->does('Destroy all creatures you control.');
        $this->game->cast(0, $other = $this->made(0, 'Artifact — Equipment', $text, [], GameObject::HAND));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, null], [$this->zone($other), $this->game->objects[$other]->attachedTo]);
    }

    /** Alpha Brawl: once to all the others, once back from all of them. */
    public function testOneAgainstAllTheOthers(): void
    {
        $big = $this->bear(1, 'Big', '', ['power' => '3', 'toughness' => '9']);
        [$one, $two] = [$this->bear(1, 'One', '', ['power' => '2', 'toughness' => '4']), $this->bear(1, 'Two', '', ['power' => '4', 'toughness' => '1'])];
        $mine = $this->bear(0, 'Mine');
        $this->does('Target creature an opponent controls deals damage equal to its power to each other creature that player controls, then each of those creatures deals damage equal to its power to that creature.', [$big]);
        $this->assertSame([6, 3, 0], array_map(fn (int $id) => $this->game->objects[$id]->damage, [$big, $one, $mine]));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($one), $this->zone($two)]);
    }

    /** Random Encounter */
    public function testCreaturesMilledOntoTheBattlefield(): void
    {
        $this->game->players[0]->library = [];
        $cards = $this->onTop(0, ['One'], ['Land', 'Land'], ['Two'], ['Three', 'Sorcery']);
        $this->does('Shuffle your library, then mill four cards. Put each creature card milled this way onto the battlefield. They gain haste. At the beginning of the next end step, return those creatures to their owner\'s hand.');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), $cards));
        $this->attacks($cards[0], $cards[2]);
        $this->assertCount(2, $this->game->attackers);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::HAND], [$this->zone($cards[0]), $this->zone($cards[2])]);
    }

    /** Greenbelt Rampager: whoever can pay does. */
    public function testWhatHasToBePaid(): void
    {
        $text = "When CARDNAME enters, pay {E}{E}. If you can't, return CARDNAME to its owner's hand and you get {E}.";
        $rampager = $this->bear(0, 'Rampager', $text, ['manaCost' => '{0}'], 'Creature — Elephant', GameObject::HAND);
        foreach ([[GameObject::HAND, 1], [GameObject::HAND, 2], [GameObject::BATTLEFIELD, 0]] as $expected) {
            $this->game->cast(0, $rampager);
            $this->settle();
            $this->assertNull($this->game->choiceAwaiting());
            $this->assertSame($expected, [$this->zone($rampager), $this->game->players[0]->energy]);
        }
    }

    /** Molten Sentry: a coin says what it is, and it is no other for as long as it is there. */
    public function testACoinSaysWhatItIs(): void
    {
        $seen = [];
        for ($i = 0; $i < 12; $i++) {
            $sentry = $this->bear(0, 'Sentry', 'As CARDNAME enters, flip a coin. If the coin comes up heads, CARDNAME enters as a 5/2 creature with haste. If it comes up tails, CARDNAME enters as a 2/5 creature with defender.', ['manaCost' => '{0}', 'power' => '*', 'toughness' => '*'], 'Creature — Elemental', GameObject::HAND);
            $this->game->cast(0, $sentry);
            $this->settle();
            $this->restore();
            $object = $this->game->objects[$sentry];
            $seen[] = $is = [$this->game->power($object), $this->game->toughness($object), $this->game->hasKeyword($object, 'haste'), $this->game->hasKeyword($object, 'defender')];
            $this->assertContains($is, [[5, 2, true, false], [2, 5, false, true]]);
        }
        $this->assertCount(2, array_unique($seen, SORT_REGULAR));
    }

    /** All Good Things... */
    public function testAllExiledCardsShareACardType(): void
    {
        foreach ([['Artifact Creature — Golem', 30], ['Sorcery', 20]] as [$type, $life]) {
            $this->setUp();
            $saga = $this->made(0, 'Enchantment', "{0}: Exile target card from a graveyard.\n{0}: If all cards exiled with CARDNAME share a card type, you gain 10 life.");
            foreach (['Creature — Bear', $type] as $one) {
                $this->uses($saga, 0, [$this->made(0, $one, '', [], GameObject::GRAVEYARD)]);
            }
            $this->uses($saga, 1);
            $this->assertSame($life, $this->life(0));
        }
    }

    /** Marchesa, Resolute Monarch */
    public function testNotHurtSinceTheLastTurn(): void
    {
        foreach ([[null, 1], [1, 0], [0, 1]] as [$hurts, $drawn]) {
            $this->setUp();
            $this->made(0, 'Enchantment', "At the beginning of your upkeep, if you haven't been dealt combat damage since your last turn, you draw a card and you lose 1 life.");
            $attacker = $this->bear(1, 'Attacker');
            $this->passUntil(Step::PrecombatMain, 2);
            if ($hurts === 1) {
                $this->attacks($attacker);
            } elseif ($hurts === 0) {
                // Damage that is not combat damage does not matter.
                $this->uses($this->made(1, 'Enchantment', '{0}: CARDNAME deals 2 damage to any target.'), 0, ['p:0'], 1);
            }
            $this->passUntil(Step::Upkeep, 3);
            $hand = count($this->game->players[0]->hand);
            $this->restore();
            $this->settle();
            $this->assertCount($hand + $drawn, $this->game->players[0]->hand);
        }
    }

    /** Curse of Surveillance: anyone but the player it enchants, for each Curse. */
    public function testOthersThanTheEnchantedPlayerDraw(): void
    {
        $text = "Enchant player\nAt the beginning of enchanted player's upkeep, any number of target players other than that player each draw cards equal to the number of Curses attached to that player.";
        foreach ([$text, 'Enchant player'] as $one) {
            $this->game->objects[$this->made(0, 'Enchantment — Aura Curse', $one)]->enchantedPlayer = 1;
        }
        $this->passUntil(Step::Upkeep, 2);
        $trigger = $this->game->triggerAwaitingTargets();
        $this->rejects(fn () => $this->aims('p:1'));
        $hands = [count($this->game->players[0]->hand), count($this->game->players[1]->hand)];
        $this->aims('p:0');
        $this->restore();
        $this->settle();
        $this->assertNotNull($trigger);
        $this->assertSame([$hands[0] + 2, $hands[1]], [count($this->game->players[0]->hand), count($this->game->players[1]->hand)]);
    }

    /** An Aura on something, which its controller has put there. */
    private function on(int $host, string $text, int $seat = 0): int
    {
        $this->game->objects[$aura = $this->made($seat, 'Enchantment — Aura', "Enchant permanent\n{$text}")]->attachedTo = $host;

        return $aura;
    }

    /** Hold for Ransom: whoever controls the creature pays, whoever controls the Aura draws. */
    public function testTheAurasControllerSacrificesItAndDraws(): void
    {
        $bear = $this->bear(1, 'Held');
        $aura = $this->on($bear, "Enchanted creature can't attack or block and has \"{0}: THISAura's controller sacrifices it and draws a card. Activate only as a sorcery.\"");
        $this->passUntil(Step::PrecombatMain, 2);
        $hands = [count($this->game->players[0]->hand), count($this->game->players[1]->hand)];
        $this->uses($bear, 0, [], 1);
        $this->restore();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($aura));
        $this->assertSame([$hands[0] + 1, $hands[1]], [count($this->game->players[0]->hand), count($this->game->players[1]->hand)]);
    }

    /** Disruption Aura */
    public function testItsManaCostEachUpkeep(): void
    {
        foreach ([['{2}{U}', 3, true, GameObject::BATTLEFIELD], ['{2}{U}', 3, false, GameObject::GRAVEYARD], ['{2}{U}', 2, null, GameObject::GRAVEYARD], ['', 3, null, GameObject::GRAVEYARD]] as [$cost, $lands, $pays, $zone]) {
            $this->setUp();
            $artifact = $this->made(1, 'Artifact', '', ['manaCost' => $cost]);
            $this->on($artifact, 'Enchanted artifact has "At the beginning of your upkeep, sacrifice CARDNAME unless you pay its mana cost."');
            $this->lands(1, 'Island', $lands);
            $this->passUntil(Step::Upkeep, 2);
            $this->settle();
            $this->assertSame($pays !== null, $this->game->choiceAwaiting() !== null);
            if ($pays !== null) {
                $this->assertSame('{2}{U}', $this->game->choiceAwaiting()['mana']);
                $this->restore();
                $this->says($pays ? 'accept' : 'decline', 1);
            }
            $this->assertSame($zone, $this->zone($artifact));
        }
    }

    /** Elemental Resonance: of a hybrid symbol a half is chosen. */
    public function testManaLikeAManaCost(): void
    {
        $this->on($this->made(0, 'Artifact', '', ['manaCost' => '{X}{2}{W}{U/B}']), "At the beginning of your first main phase, add mana equal to enchanted permanent's mana cost.");
        $this->passUntil(Step::Upkeep, 3);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->settle();
        $this->restore();
        $this->word('B');
        $pool = $this->game->players[0]->manaPool;
        $this->assertSame(4, $pool->total());
        $this->assertSame([2, 1, 0, 1], array_map(fn (string $type) => $pool->toArray()[$type] ?? 0, ['C', 'W', 'U', 'B']));
    }

    /** Pain for All: any target but the enchanted creature itself. */
    public function testTheEnchantedCreatureHurtsAnother(): void
    {
        [$bear, $other] = [$this->bear(0, 'Host', '', ['power' => '3', 'toughness' => '5']), $this->bear(1, 'Other', '', ['toughness' => '9'])];
        $aura = $this->bear(0, 'Pain', "Enchant creature you control\nWhen CARDNAME enters, enchanted creature deals damage equal to its power to any other target.", ['manaCost' => '{0}'], 'Enchantment — Aura', GameObject::HAND);
        $this->game->cast(0, $aura, 0, ["o:{$bear}"]);
        $this->resolveOne();
        $this->rejects(fn () => $this->aims($bear));
        $this->aims($other);
        $this->settle();
        $this->assertSame([3, 0], [$this->game->objects[$other]->damage, $this->game->objects[$bear]->damage]);
    }

    /** Firesong and Sunspeaker */
    public function testLifeGainedBecauseOfASpell(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a white instant or sorcery spell causes you to gain life, CARDNAME deals 3 damage to target creature or player.');
        $gain = fn (string $color) => $this->does('You gain 4 life.', more: ['colors' => [$color], 'manaCost' => '{0}']);
        $gain('R');
        $this->assertNull($this->game->triggerAwaitingTargets());
        $gain('W');
        $this->aims('p:1');
        $this->settle();
        $this->assertSame([28, 17], [$this->life(0), $this->life(1)]);
        // Nothing resolves any more.
        $this->uses($this->made(0, 'Creature — Cleric', '{0}: You gain 1 life.'));
        $this->attacks($this->bear(0, 'Link', 'Lifelink'));
        $this->passUntil(Step::End);
        $this->assertNull($this->game->triggerAwaitingTargets());
        $this->assertSame([31, 15], [$this->life(0), $this->life(1)]);
    }

    /** Imodane, the Pyrohammer */
    public function testASpellThatTargetsOnlyASingleCreature(): void
    {
        $this->made(0, 'Enchantment', 'Whenever an instant or sorcery spell you control that targets only a single creature deals damage to that creature, CARDNAME deals that much damage to each opponent.');
        [$one, $two] = [$this->bear(1, 'One', '', ['toughness' => '9']), $this->bear(1, 'Two', '', ['toughness' => '9'])];
        $this->does('CARDNAME deals 3 damage to target creature.', [$one]);
        $this->settle();
        $this->assertSame(17, $this->life(1));
        $this->does('CARDNAME deals 2 damage to each of up to two target creatures.', [$one, $two]);
        $this->does('CARDNAME deals 2 damage to each creature.');
        $this->settle();
        $this->assertSame(17, $this->life(1));
    }

    /** Pandemonium: for a creature of the opponent's, that opponent says whether and whom. */
    public function testWhoeverHasTheCreatureChoosesWhatItHurts(): void
    {
        $this->made(0, 'Enchantment', "Whenever a creature enters, that creature's controller may have it deal damage equal to its power to any target of their choice.");
        $enters = fn (int $seat) => $this->game->cast($seat, $this->bear($seat, 'New', '', ['manaCost' => '{0}', 'power' => '3'], 'Creature — Bear', GameObject::HAND));
        $enters(0);
        $this->resolveOne();
        $this->aims('p:1');
        $this->says('accept');
        $this->assertSame([20, 17], [$this->life(0), $this->life(1)]);
        $this->passUntil(Step::PrecombatMain, 2);
        foreach (['accept' => 17, 'decline' => 17] as $says => $life) {
            $enters(1);
            $this->resolveOne();
            $this->restore();
            $this->assertSame(1, $this->game->choosesTargets($this->game->triggerAwaitingTargets()));
            $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ['p:1']));
            $this->game->chooseTriggerTargets(1, ['p:0']);
            $this->settle();
            $this->says($says, 1);
            $this->assertSame([$life, 17], [$this->life(0), $this->life(1)]);
        }
    }

    private function dies(int $id): void
    {
        $this->does('Destroy target creature.', [$id]);
    }

    /** Necrotic Plague: from one side to the other. */
    public function testAPlagueGoesFromSideToSide(): void
    {
        $theirs = $this->bear(1, 'Theirs');
        [$mine, $next] = [$this->bear(0, 'Mine'), $this->bear(1, 'Next')];
        $this->bear(0, 'Spare');
        $this->bear(1, 'Spare');
        $aura = $this->on($theirs, "Enchanted creature has \"At the beginning of your upkeep, sacrifice this creature.\"\nWhen enchanted creature dies, its controller chooses target creature one of their opponents controls. Return CARDNAME from its owner's graveyard to the battlefield attached to that creature.");
        $this->dies($theirs);
        $trigger = $this->game->triggerAwaitingTargets();
        $this->assertSame(1, $this->game->choosesTargets($trigger));
        $this->rejects(fn () => $this->game->chooseTriggerTargets(1, ["o:{$next}"]));
        $this->game->chooseTriggerTargets(1, ["o:{$mine}"]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, $mine, 0], [$this->zone($aura), $this->game->objects[$aura]->attachedTo, $this->game->objects[$aura]->controller]);
        $this->dies($mine);
        $this->restore();
        $this->rejects(fn () => $this->aims($mine));
        $this->aims($next);
        $this->assertSame([GameObject::BATTLEFIELD, $next], [$this->zone($aura), $this->game->objects[$aura]->attachedTo]);
    }

    /** Reins of the Vinesteed */
    public function testAnAuraGoesOnToOneOfTheSameKind(): void
    {
        [$bear, $elf, $other, $third] = [$this->bear(0, 'One'), $this->bear(0, 'Elf', '', [], 'Creature — Elf'), $this->bear(0, 'Two'), $this->bear(1, 'Three')];
        $aura = $this->on($bear, 'When enchanted creature dies, you may return CARDNAME from your graveyard to the battlefield attached to a creature that shares a creature type with that creature.');
        $this->dies($bear);
        $this->says('accept');
        $this->restore();
        $this->assertEqualsCanonicalizing([$other, $third], $this->game->choiceAwaiting()['cards']);
        $this->answer($third);
        $this->assertSame([GameObject::BATTLEFIELD, $third], [$this->zone($aura), $this->game->objects[$aura]->attachedTo]);
        $this->dies($third);
        $this->says('accept');
        $this->assertSame($other, $this->game->objects[$aura]->attachedTo);
        $this->dies($other);
        $this->says('accept');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($aura), $this->zone($elf)]);
    }

    /** Gift of Immortality */
    public function testTheAuraFollowsTheCreatureItBroughtBack(): void
    {
        foreach ([false, true] as $again) {
            $this->setUp();
            $bear = $this->bear(1, 'Gifted');
            $aura = $this->on($bear, "When enchanted creature dies, return that card to the battlefield under its owner's control. Return CARDNAME to the battlefield attached to that creature at the beginning of the next end step.");
            $this->dies($bear);
            $this->settle();
            $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($bear), $this->zone($aura)]);
            if ($again) {
                $this->does("Exile target creature, then return that card to the battlefield under its owner's control.", [$bear]);
                $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
            }
            $this->restore();
            $this->passUntil(Step::End);
            $this->settle();
            $this->assertSame($again ? GameObject::GRAVEYARD : GameObject::BATTLEFIELD, $this->zone($aura));
            $this->assertSame($again ? null : $bear, $this->game->objects[$aura]->attachedTo);
        }
    }

    /** Glamer Spinners */
    public function testAllAurasMoveToAnotherOfTheSamePlayers(): void
    {
        [$one, $two, $mine, $land] = [$this->bear(1, 'One'), $this->bear(1, 'Two'), $this->bear(0, 'Mine'), $this->made(1, 'Land')];
        $auras = [$this->on($one, 'Enchanted permanent is a Zombie in addition to its other types.'), $this->on($one, 'Enchanted permanent has flying.', 1)];
        $this->game->objects[$narrow = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature has trample.")]->attachedTo = $one;
        $this->does('Attach all Auras enchanting target permanent to another permanent with the same controller.', [$one]);
        $this->assertEqualsCanonicalizing([$two, $land, $auras[1]], $this->game->choiceAwaiting()['cards']);
        $this->restore();
        $this->answer($land);
        // One that can't enchant a land stays.
        $this->assertSame([$land, $land, $one], array_map(fn (int $id) => $this->game->objects[$id]->attachedTo, [...$auras, $narrow]));
        $this->does('Attach all Auras enchanting target permanent to another permanent with the same controller.', [$mine]);
        $this->assertNull($this->game->choiceAwaiting());
    }

    /** Ogre Geargrabber */
    public function testItLosesTheGearAsItsControlEnds(): void
    {
        $gear = $this->made(1, 'Artifact — Equipment', "Equipped creature gets +2/+0.\nEquip {1}");
        $ogre = $this->bear(0, 'Ogre', 'Whenever CARDNAME attacks, gain control of target Equipment an opponent controls until end of turn. Attach it to CARDNAME. When you lose control of that Equipment, unattach it.');
        $this->attacks($ogre);
        $this->assertSame([0, $ogre, 4], [$this->game->objects[$gear]->controller, $this->game->objects[$gear]->attachedTo, $this->game->power($this->game->objects[$ogre])]);
        $this->restore();
        $this->passUntil(Step::Draw, 2);
        $this->assertSame([1, null, 2], [$this->game->objects[$gear]->controller, $this->game->objects[$gear]->attachedTo, $this->game->power($this->game->objects[$ogre])]);
    }

    /** Jaya, Fiery Negotiator: whenever, this turn, and it is that very creature. */
    public function testEachAttackThisTurnHurtsTheChosenCreature(): void
    {
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        [$chosen] = [$this->bear(1, 'Chosen', '', ['toughness' => '9']), $this->bear(1, 'Other', '', ['toughness' => '9'])];
        $this->does('Choose target creature an opponent controls. Whenever you attack this turn, CARDNAME deals damage equal to the number of attacking creatures to that creature.', [$chosen]);
        $this->restore();
        $this->attacks($one, $two);
        $this->assertSame(2, $this->game->objects[$chosen]->damage);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->attacks($one, $two);
        $this->assertSame(0, $this->game->objects[$chosen]->damage);
    }

    /** Meandering Towershell: it is there once attackers are declared, also when nothing else attacks. */
    public function testItComesBackAttackingOnTheNextTurn(): void
    {
        foreach ([false, true] as $other) {
            $this->setUp();
            $shell = $this->bear(0, 'Shell', 'Whenever CARDNAME attacks, exile it. Return it to the battlefield under your control tapped and attacking at the beginning of the declare attackers step on your next turn.');
            $friend = $other ? $this->bear(0, 'Friend') : null;
            $this->attacks($shell);
            $this->assertSame(GameObject::EXILE, $this->zone($shell));
            $this->passUntil(Step::PrecombatMain, 3);
            $this->assertSame(GameObject::EXILE, $this->zone($shell));
            $this->restore();
            if ($friend !== null) {
                $this->attacks($friend);
            } else {
                $this->passUntil(Step::DeclareAttackers);
                $this->settle();
            }
            $this->assertSame([GameObject::BATTLEFIELD, true, true], [$this->zone($shell), $this->game->objects[$shell]->tapped, isset($this->game->attackers[$shell])]);
            $this->passUntil(Step::End);
            $this->assertSame($other ? 16 : 18, $this->life(1));
            // It did not attack again: it is still there.
            $this->assertSame(GameObject::BATTLEFIELD, $this->zone($shell));
        }
    }

    /** Anchor to Reality; Instrument of the Bards: asked of the card that was found. */
    public function testWhatWasFoundIsAskedAbout(): void
    {
        $text = "As an additional cost to cast this spell, sacrifice an artifact or creature.\nSearch your library for an Equipment or Vehicle card, put it onto the battlefield, then shuffle. If it has mana value less than the sacrificed permanent's mana value, scry 2.";
        foreach ([['{1}', true], ['{3}', false]] as [$cost, $scries]) {
            $this->setUp();
            $this->bear(0, 'Fodder', '', ['manaCost' => '{2}']);
            $axe = $this->bear(0, 'Axe', 'Equip {1}', ['manaCost' => $cost], 'Artifact — Equipment', GameObject::LIBRARY);
            $this->does($text);
            $this->finds($axe);
            $this->assertSame(GameObject::BATTLEFIELD, $this->zone($axe));
            $this->assertSame($scries ? 'scry' : null, $this->game->choiceAwaiting()['type'] ?? null);
        }
        foreach ([['Legendary Creature — Bear', 1], ['Creature — Bear', 0]] as [$type, $treasures]) {
            $this->setUp();
            $found = $this->bear(0, 'Found', '', [], $type, GameObject::LIBRARY);
            $this->does('Search your library for a creature card, reveal it, and put it into your hand. If that card is legendary, create a Treasure token. Then shuffle.');
            $this->finds($found);
            $this->assertSame([GameObject::HAND, $treasures], [$this->zone($found), count($this->tokens(0))]);
        }
    }

    private function finds(int $id, int $seat = 0): void
    {
        $this->restore();
        if ($this->game->choiceAwaiting() !== null) {
            $this->game->take($seat, [$id]);
        }
        $this->settle();
    }

    /** Rescue from the Underworld */
    public function testTheSacrificedCardComesBackWithTheOther(): void
    {
        foreach ([false, true] as $gone) {
            $this->setUp();
            $fodder = $this->bear(0, 'Fodder');
            $dead = $this->bear(0, 'Dead', '', [], 'Creature — Bear', GameObject::GRAVEYARD);
            $spell = $this->does("As an additional cost to cast this spell, sacrifice a creature.\nChoose target creature card in your graveyard. Return that card and the sacrificed card to the battlefield under your control at the beginning of your next upkeep. Exile CARDNAME.", [$dead]);
            $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), [$spell, $fodder, $dead]));
            $this->restore();
            if ($gone) {
                $this->does('Exile target card from a graveyard.', [$fodder]);
            }
            $this->passUntil(Step::Draw, 3);
            $this->assertSame([$gone ? GameObject::EXILE : GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$fodder, $dead]));
        }
    }

    /** Patriarch's Bidding: either type, for either player. */
    public function testATypeThatAnyoneChose(): void
    {
        $dead = [];
        foreach ([[0, 'Elf'], [0, 'Goblin'], [0, 'Bear'], [1, 'Elf'], [1, 'Goblin'], [1, 'Bear']] as [$seat, $type]) {
            $dead[] = $this->bear($seat, "{$type}{$seat}", '', [], "Creature — {$type}", GameObject::GRAVEYARD);
        }
        $this->does('Each player chooses a creature type. Each player returns all creature cards of a type chosen this way from their graveyard to the battlefield.');
        $this->word('Elf');
        $this->restore();
        $this->word('Goblin', 1);
        [$back, $not] = [GameObject::BATTLEFIELD, GameObject::GRAVEYARD];
        $this->assertSame([$back, $back, $not, $back, $back, $not], array_map($this->zone(...), $dead));
        $this->assertSame([0, 1], [$this->game->objects[$dead[1]]->controller, $this->game->objects[$dead[3]]->controller]);
    }

    /** Godsend: one of those that block, and no other of that name is cast. */
    public function testOneOfThoseThatFaceItIsExiled(): void
    {
        $bear = $this->bear(0, 'Bearer', '', ['toughness' => '9']);
        [$one, $two, $three] = [$this->bear(1, 'One'), $this->bear(1, 'Two'), $this->bear(1, 'Three')];
        $sword = $this->made(0, 'Legendary Artifact — Equipment', "Whenever equipped creature blocks or becomes blocked by one or more creatures, you may exile one of those creatures.\nOpponents can't cast spells with the same name as a card exiled with CARDNAME.\nEquip {3}");
        $this->game->objects[$sword]->attachedTo = $bear;
        $this->attacks($bear);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$one => $bear, $two => $bear]);
        $this->settle();
        $this->says('accept');
        $this->restore();
        $this->assertEqualsCanonicalizing([$one, $two], $this->game->choiceAwaiting()['cards']);
        $this->answer($two);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::EXILE, GameObject::BATTLEFIELD], array_map($this->zone(...), [$one, $two, $three]));
        $this->assertNull($this->game->choiceAwaiting());
        [$same, $other] = [$this->bear(1, 'Two', '', ['manaCost' => '{0}'], 'Creature — Bear', GameObject::HAND), $this->bear(1, 'Four', '', ['manaCost' => '{0}'], 'Creature — Bear', GameObject::HAND)];
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([null, true], [$this->how($same, 1), $this->how($other, 1) !== null]);
    }

    /** Risen Executioner: {1} more for each other creature card there. */
    public function testDearerForWhatElseIsThere(): void
    {
        foreach ([2 => false, 3 => true] as $lands => $may) {
            $this->setUp();
            $risen = $this->bear(0, 'Risen', 'You may cast CARDNAME from your graveyard if you pay {1} more to cast it for each other creature card in your graveyard.', ['manaCost' => '{1}'], 'Creature — Zombie', GameObject::GRAVEYARD);
            [$this->bear(0, 'Dead', '', [], 'Creature — Bear', GameObject::GRAVEYARD), $this->bear(0, 'Gone', '', [], 'Creature — Bear', GameObject::GRAVEYARD)];
            [$this->bear(0, 'Relic', '', [], 'Artifact', GameObject::GRAVEYARD), $this->bear(1, 'Theirs', '', [], 'Creature — Bear', GameObject::GRAVEYARD)];
            $this->lands(0, 'Swamp', $lands);
            $this->restore();
            $this->assertSame($may, ($how = $this->how($risen)) !== null);
            if ($may) {
                $this->game->cast(0, $risen, how: $how);
                $this->settle();
                $this->assertSame([GameObject::BATTLEFIELD, 3], [$this->zone($risen), count(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->tapped))]);
            }
        }
    }

    /** Molten Exhale: a Dragon is beheld only when it is cast as though it had flash. */
    public function testFlashForWhatIsBeheld(): void
    {
        foreach ([[false, false], [true, false], [true, true], [false, true]] as [$dragon, $main]) {
            $this->setUp();
            $spell = $this->bear(0, 'Exhale', "You may cast CARDNAME as though it had flash if you behold a Dragon as an additional cost to cast it.\nYou gain 4 life.", ['manaCost' => '{0}'], 'Sorcery', GameObject::HAND);
            $this->bear(0, $dragon ? 'Smaug' : 'Bilbo', '', [], $dragon ? 'Creature — Dragon' : 'Creature — Halfling', GameObject::HAND);
            $this->passUntil($main ? Step::PrecombatMain : Step::Draw, $main ? 1 : 3);
            $this->restore();
            $how = $this->how($spell);
            $this->assertSame($dragon || $main, $how !== null);
            if ($how !== null) {
                $this->game->cast(0, $spell, how: $how);
                $this->settle();
                $this->assertSame(24, $this->life(0));
                $this->assertSame($dragon && ! $main, str_contains(json_encode($this->game->log), 'beholds Smaug'));
            }
        }
    }

    /** Extraordinary Journey: whose card it is plays it, not who exiled it. */
    public function testItsOwnerPlaysWhatWasExiled(): void
    {
        [$mine, $theirs, $stays] = [$this->bear(0, 'Mine', '', ['manaCost' => '{0}']), $this->bear(1, 'Theirs', '', ['manaCost' => '{0}']), $this->bear(1, 'Stays')];
        $this->lands(0, 'Island', 2);
        $this->does('Exile up to X target creatures. For each of those cards, its owner may play it for as long as it remains exiled.', [$mine, $theirs], 2, ['manaCost' => '{X}']);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD], array_map($this->zone(...), [$mine, $theirs, $stays]));
        $this->restore();
        $this->assertSame([true, false], [$this->how($mine) !== null, $this->how($theirs) !== null]);
        $this->passUntil(Step::PrecombatMain, 4);
        $this->assertSame([false, true], [$this->how($mine, 1) !== null, ($how = $this->how($theirs, 1)) !== null]);
        $this->game->cast(1, $theirs, how: $how);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($theirs), $this->game->objects[$theirs]->controller]);
    }

    /** Not of This World: a spell or ability that targets one with power 7 or greater. */
    public function testCheaperAgainstWhatAimsAtAGiant(): void
    {
        foreach ([[7, true], [6, true], [7, false]] as [$power, $mine]) {
            $this->setUp();
            $giant = $this->bear($mine ? 0 : 1, 'Giant', '', ['power' => (string) $power]);
            $spell = $this->bear(0, 'Not', "Counter target spell or ability that targets a permanent you control.\nCARDNAME costs {7} less to cast if it targets a spell or ability that targets a creature you control with power 7 or greater.", ['manaCost' => '{7}'], 'Instant', GameObject::HAND);
            $bolt = $this->bear(1, 'Bolt', 'Destroy target creature.', ['manaCost' => '{0}'], 'Instant', GameObject::HAND);
            $this->game->pass(0);
            $this->game->cast(1, $bolt, targets: ["o:{$giant}"]);
            $this->game->pass(1);
            $this->restore();
            $this->assertSame($power === 7 && $mine, ($how = $this->how($spell)) !== null);
            if ($how !== null) {
                $this->game->cast(0, $spell, targets: ["s:{$this->game->stack[0]['id']}"], how: $how);
                $this->settle();
                $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($giant), $this->zone($bolt)]);
            }
        }
    }

    /** Hauntwoods Shrieker: everyone sees it, and only a creature card is turned up. */
    public function testWhatIsUnderItIsRevealed(): void
    {
        foreach (['Creature — Bear' => true, 'Sorcery' => false] as $type => $creature) {
            $this->setUp();
            $this->onTop(0, ['Under', $type]);
            $this->does('Manifest the top card of your library.');
            $down = array_values(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->faceDown))[0]->id;
            $shrieker = $this->made(0, 'Creature — Beast', "{0}: Reveal target face-down permanent. If it's a creature card, you may turn it face up.");
            $this->uses($shrieker, 0, [$down]);
            $this->assertEqualsCanonicalizing([0, 1], $this->game->objects[$down]->seenBy);
            $this->restore();
            $this->assertSame($creature, $this->game->choiceAwaiting() !== null);
            if ($creature) {
                $this->says('accept');
            }
            $this->assertSame(! $creature, $this->game->objects[$down]->faceDown);
        }
    }

    /** Nethergoyf: as few other cards as have four card types among them. */
    public function testEscapesForTypesAmongOthers(): void
    {
        foreach ([true, false] as $enough) {
            $this->setUp();
            $goyf = $this->bear(0, 'Goyf', 'Escape—{0}, Exile any number of other cards from your graveyard with four or more card types among them.', ['manaCost' => '{9}'], 'Creature — Lhurgoyf', GameObject::GRAVEYARD);
            $others = array_map(fn (string $type) => $this->bear(0, "One {$type}", '', [], $type, GameObject::GRAVEYARD), ['Creature — Bear', 'Artifact Creature — Golem', 'Instant', 'Instant', $enough ? 'Sorcery' : 'Artifact']);
            $this->bear(1, 'Theirs', '', [], 'Enchantment', GameObject::GRAVEYARD);
            $this->restore();
            $this->assertSame($enough, ($how = $this->how($goyf)) !== null);
            if ($enough) {
                $this->game->cast(0, $goyf, how: $how);
                $this->settle();
                $gone = array_values(array_filter($others, fn (int $id) => $this->zone($id) === GameObject::EXILE));
                $this->assertSame([GameObject::BATTLEFIELD, 3], [$this->zone($goyf), count($gone)]);
                $this->assertContains($others[1], $gone);
                $this->assertContains($others[4], $gone);
            }
        }
    }

    /** Nivmagus Elemental: a spell of its own is the cost, which then never resolves. */
    public function testASpellIsWhatItCosts(): void
    {
        $elemental = $this->made(0, 'Creature — Elemental', 'Exile an instant or sorcery spell you control: Put two +1/+1 counters on CARDNAME.', ['power' => '1', 'toughness' => '2']);
        $this->rejects(fn () => $this->game->activate(0, $elemental, 0));
        [$cat, $gain] = [$this->bear(0, 'Cat', '', ['manaCost' => '{0}'], 'Creature — Cat', GameObject::HAND), $this->bear(0, 'Gain', 'You gain 4 life.', ['manaCost' => '{0}'], 'Instant', GameObject::HAND)];
        $theirs = $this->bear(1, 'Other', 'You gain 5 life.', ['manaCost' => '{0}'], 'Instant', GameObject::HAND);
        $this->game->cast(0, $cat);
        $this->rejects(fn () => $this->game->activate(0, $elemental, 0));
        $this->game->pass(0);
        $this->game->cast(1, $theirs);
        $this->game->pass(1);
        $this->rejects(fn () => $this->game->activate(0, $elemental, 0));
        $this->game->cast(0, $gain);
        $this->restore();
        $this->game->activate(0, $elemental, 0);
        $this->assertSame(GameObject::EXILE, $this->zone($gain));
        $this->settle();
        $this->assertSame([20, 25, GameObject::BATTLEFIELD, 2], [$this->life(0), $this->life(1), $this->zone($cat), $this->counters($elemental)]);
    }

    /** Mimic Vat: the one that died last is the only one left in exile. */
    public function testOnlyTheLastOneExiledStays(): void
    {
        [$one, $two, $three] = [$this->bear(0, 'One'), $this->bear(1, 'Two'), $this->bear(1, 'Three')];
        $this->made(0, 'Artifact', "Whenever a nontoken creature dies, you may exile that card. If you do, return each other card exiled with CARDNAME to its owner's graveyard.");
        $this->dies($one);
        $this->says('accept');
        $this->assertSame(GameObject::EXILE, $this->zone($one));
        $this->dies($two);
        $this->restore();
        $this->says('accept');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::EXILE], [$this->zone($one), $this->zone($two)]);
        $this->dies($three);
        $this->says('decline');
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD], [$this->zone($two), $this->zone($three)]);
    }

    /** Zack Fair: what it had goes to the other one. */
    public function testWhatItHadGoesToAnother(): void
    {
        $zack = $this->made(0, 'Creature — Human Soldier', "{0}, Sacrifice CARDNAME: Target creature you control gains indestructible until end of turn. Put CARDNAME's counters on that creature and attach an Equipment that was attached to CARDNAME to that creature.", ['power' => '0', 'toughness' => '1']);
        $this->game->objects[$zack]->addCounters('+1/+1', 3);
        [$bear, $sword, $spare] = [$this->bear(0), $this->made(0, 'Artifact — Equipment', 'Equip {3}'), $this->made(0, 'Artifact — Equipment', 'Equip {3}')];
        $this->game->objects[$sword]->attachedTo = $zack;
        $this->uses($zack, 0, [$bear]);
        $this->assertSame([3, $bear, null], [$this->counters($bear), $this->game->objects[$sword]->attachedTo, $this->game->objects[$spare]->attachedTo]);
        $this->restore();
        $this->dies($bear);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
    }

    /** Beseech the Mirror: only when bargained, and only what costs so little. */
    public function testCastWhatWasFoundOrTakeIt(): void
    {
        foreach ([[true, '{0}', true], [true, '{5}', null], [true, '{0}', false], [false, '{0}', null]] as [$bargained, $cost, $casts]) {
            $this->setUp();
            $relic = $this->made(0, 'Artifact', '');
            $wish = $this->bear(0, 'Wish', '', ['manaCost' => $cost], 'Artifact', GameObject::LIBRARY);
            $spell = $this->bear(0, 'Mirror', "Bargain\nSearch your library for a card, exile it face down, then shuffle. If this spell was bargained, you may cast the exiled card without paying its mana cost if that spell's mana value is 4 or less. Put the exiled card into your hand if it wasn't cast this way.", ['manaCost' => '{0}'], 'Sorcery', GameObject::HAND);
            $this->game->cast(0, $spell, how: $bargained ? 'bargain' : '');
            $this->settle();
            $this->game->take(0, [$wish]);
            $this->restore();
            $this->assertSame($casts !== null, $this->zone($wish) === GameObject::EXILE);
            if ($casts) {
                $this->game->cast(0, $wish, how: $this->how($wish));
            } elseif ($casts === false) {
                $this->game->pass(0);
            }
            $this->settle();
            $this->assertSame([$casts ? GameObject::BATTLEFIELD : GameObject::HAND, $bargained ? GameObject::GRAVEYARD : GameObject::BATTLEFIELD], [$this->zone($wish), $this->zone($relic)]);
        }
    }

    /** Incubation Druid: three of one type once it has a counter. */
    public function testMoreManaWithACounter(): void
    {
        foreach ([0 => [true, false], 1 => [true, true]] as $counters => $may) {
            $this->setUp();
            $druid = $this->made(0, 'Creature — Elf Druid', '{T}: Add one mana of any type that a land you control could produce. If this creature has a +1/+1 counter on it, add three mana of that type instead.');
            $this->game->objects[$druid]->addCounters('+1/+1', $counters);
            $this->lands(0, 'Forest', 1);
            foreach (['{1}{G}', '{2}{G}{G}'] as $at => $cost) {
                $this->assertSame($may[$at], $this->how($this->bear(0, "Costs {$at}", '', ['manaCost' => $cost], 'Creature — Elf', GameObject::HAND)) !== null);
            }
            $this->assertNull($this->how($this->bear(0, 'Blue', '', ['manaCost' => '{U}'], 'Creature — Elf', GameObject::HAND)));
        }
    }

    /** Enlightened Confidant: what is surveiled away comes to hand when it is cheap enough. */
    public function testWhatWasSurveiledAwayComesBack(): void
    {
        foreach (['{3}' => GameObject::HAND, '{4}' => GameObject::GRAVEYARD] as $cost => $where) {
            $this->setUp();
            $this->made(0, 'Creature — Human', 'At the beginning of your end step, if you gained life this turn, surveil 1. If you put a card with mana value less than or equal to the amount of life you gained this turn into your graveyard this way, put that card into your hand.');
            $this->does('You gain 3 life.');
            $top = $this->bear(0, 'Top', '', ['manaCost' => $cost], 'Creature — Bear', GameObject::LIBRARY);
            $this->passUntil(Step::End, 1);
            $this->settle();
            $this->assertSame('surveil', $this->game->choiceAwaiting()['type'] ?? null);
            $this->restore();
            $this->game->arrange(0, [$top]);
            $this->settle();
            if ($this->game->choiceAwaiting() !== null) {
                $this->game->take(0, [$top]);
                $this->settle();
            }
            $this->assertSame($where, $this->zone($top));
        }
    }

    /** Mistbind Clique: only once a Faerie is championed. */
    public function testWhatChampioningDoes(): void
    {
        foreach ([true, false] as $faerie) {
            $this->setUp();
            $land = $this->lands(1, 'Island', 2)[0];
            $mine = $this->lands(0, 'Swamp', 1)[0];
            $other = $this->bear(0, 'Other', '', [], $faerie ? 'Creature — Faerie' : 'Creature — Bear');
            $clique = $this->bear(0, 'Clique', "Flash\nFlying\nChampion a Faerie\nWhen a Faerie is championed with CARDNAME, tap all lands target player controls.", ['manaCost' => '{0}'], 'Creature — Faerie Wizard', GameObject::HAND);
            $this->game->cast(0, $clique);
            $this->settle();
            if ($faerie) {
                $this->says('accept');
                $this->restore();
                $this->aims('p:1');
            }
            $this->assertSame([$faerie, false], [$this->game->objects[$land]->tapped, $this->game->objects[$mine]->tapped]);
            $this->assertSame([$faerie ? GameObject::BATTLEFIELD : GameObject::GRAVEYARD, $faerie ? GameObject::EXILE : GameObject::BATTLEFIELD], [$this->zone($clique), $this->zone($other)]);
            if ($faerie) {
                $this->does('Exile target creature.', [$clique]);
                $this->assertSame(GameObject::BATTLEFIELD, $this->zone($other));
            }
        }
    }

    /** Cobra Trap: what an opponent's spell or ability destroyed, and no creature. */
    public function testCheaperOnceTheyDestroySomething(): void
    {
        foreach ([['Artifact', 1, true], ['Creature — Bear', 1, false], ['Artifact', 0, false]] as [$type, $seat, $may]) {
            $this->setUp();
            $lost = $this->bear(0, 'Lost', '', [], $type);
            $trap = $this->bear(0, 'Trap', "If a noncreature permanent under your control was destroyed this turn by a spell or ability an opponent controlled, you may pay {0} rather than pay CARDNAME's mana cost.\nYou gain 4 life.", ['manaCost' => '{6}'], 'Instant — Trap', GameObject::HAND);
            $shatter = $this->bear($seat, 'Shatter', 'Destroy target permanent.', ['manaCost' => '{0}'], 'Instant', GameObject::HAND);
            $this->assertNull($this->how($trap));
            if ($seat === 1) {
                $this->game->pass(0);
            }
            $this->game->cast($seat, $shatter, targets: ["o:{$lost}"]);
            $this->settle();
            $this->restore();
            $this->assertSame($may, $this->how($trap) !== null);
        }
    }

    /** The practice bot gives up what is worth least to it, and nothing that can't be chosen. */
    public function testThePracticeBotChoosesForItsOpponent(): void
    {
        $mine = $this->bear(0, 'Mine', '', ['manaCost' => '{0}']);
        [$dear, $cheap] = [$this->bear(1, 'Dear', '', ['manaCost' => '{6}']), $this->bear(1, 'Cheap', '', ['manaCost' => '{1}'])];
        $spell = $this->made(0, 'Sorcery', "Gain control of target creature of an opponent's choice they control.", [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ["o:{$dear}"]);
        $this->restore();
        $this->assertTrue(PracticeBot::act($this->game, 1));
        $this->assertNull($this->game->triggerAwaitingTargets());
        $this->settle();
        $this->assertSame([0, 1, 0], array_map(fn (int $id) => $this->game->objects[$id]->controller, [$cheap, $dear, $mine]));
    }

    /** Mirror of Life Trapping: the one that entered goes, all the others come back. */
    public function testAllTheOthersComeBack(): void
    {
        $this->made(0, 'Artifact', 'Whenever a creature enters, if it was cast, exile it, then return all other permanent cards exiled with CARDNAME to the battlefield under their owners\' control.');
        [$one, $two] = array_map(fn (string $name) => $this->bear(0, $name, '', ['manaCost' => '{0}'], 'Creature — Bear', GameObject::HAND), ['One', 'Two']);
        $this->game->cast(0, $one);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($one));
        $this->restore();
        $this->game->cast(0, $two);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::EXILE], [$this->zone($one), $this->zone($two)]);
    }
}
