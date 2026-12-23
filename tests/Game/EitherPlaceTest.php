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
 * Targets that can be on the battlefield or in a graveyard, or on either
 * side of the table, abilities that wait for one creature to die, and other
 * small wordings of single cards.
 *
 * @covers \MTGPocket\Game\GraveyardText
 * @covers \MTGPocket\Game\LaterText
 * @covers \MTGPocket\Game\ThoseText
 * @covers \MTGPocket\Game\WordingText
 */
final class EitherPlaceTest extends CopyTestCase
{
    private function main(): void
    {
        $this->passUntil(Step::PrecombatMain);
    }

    private function says(string $option, int $seat = 0): void
    {
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    /** Puts a creature onto the battlefield and aims what it does as it enters. */
    private function enters(string $text, array $targets, array $more = [], string $type = 'Creature — Fixture'): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $this->game->cast(0, $id);
        $this->settle();
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, array_map(fn (int $target) => "o:{$target}", $targets));
            $this->settle();
        }

        return $id;
    }

    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    private function zones(int ...$ids): array
    {
        return array_map($this->zone(...), $ids);
    }

    public function testTargetsAreOnTheBattlefieldAndInGraveyards(): void
    {
        $this->main();
        [$there, $mine, $theirs] = [$this->bear(1, 'There'), $this->bear(0, 'Mine', zone: GameObject::GRAVEYARD), $this->bear(1, 'Theirs', zone: GameObject::GRAVEYARD)];
        $land = $this->made(1, 'Land', '', [], GameObject::GRAVEYARD);
        $angel = $this->made(0, 'Creature — Angel', "When CARDNAME enters, you may exile up to three other target creatures from the battlefield and/or creature cards from graveyards.\nWhen CARDNAME leaves the battlefield, return the exiled cards to their owners' hands.", [], GameObject::HAND);
        $this->game->cast(0, $angel);
        $this->settle();
        // No land card, and not itself.
        foreach ([$land, $angel] as $not) {
            $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$not}"]));
        }
        $this->game->chooseTriggerTargets(0, ["o:{$there}", "o:{$mine}", "o:{$theirs}"]);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->says('accept');
        }
        $this->assertSame(array_fill(0, 3, GameObject::EXILE), $this->zones($there, $mine, $theirs));
        $this->does('Destroy target creature.', [$angel]);
        $this->assertSame(array_fill(0, 3, GameObject::HAND), $this->zones($there, $mine, $theirs));
        $this->assertContains($theirs, $this->game->players[1]->hand);
    }

    public function testACardThatLeftTheGraveyardIsNoTargetAnyMore(): void
    {
        $this->main();
        [$there, $buried] = [$this->bear(1, 'There'), $this->bear(1, 'Buried', zone: GameObject::GRAVEYARD)];
        $spell = $this->made(0, 'Instant', 'Exile up to two target creatures from the battlefield and/or creature cards from graveyards.', [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ["o:{$there}", "o:{$buried}"]);
        $saves = $this->made(0, 'Instant', "Return target creature card from a graveyard to its owner's hand.", [], GameObject::HAND);
        $this->game->cast(0, $saves, 0, ["o:{$buried}"]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::HAND], $this->zones($there, $buried));
    }

    public function testItCopiesACardInAGraveyard(): void
    {
        $this->main();
        $elf = $this->bear(1, 'Elf', 'Trample', ['power' => '5', 'toughness' => '4'], 'Creature — Elf', GameObject::GRAVEYARD);
        $mimic = $this->bear(0, 'Mimic', "At the beginning of your first main phase, until your next turn, CARDNAME becomes a copy of up to one target creature on the battlefield or creature card in a graveyard, except his name is CARDNAME and he's a legendary Human Villain creature.", [], 'Legendary Creature — Human Villain');
        $this->passUntil(Step::Draw, 3);
        $this->game->pass($this->game->priority);
        $this->game->pass($this->game->priority);
        $this->assertNotNull($this->game->triggerAwaitingTargets());
        $this->game->chooseTriggerTargets(0, ["o:{$elf}"]);
        $this->settle();
        $this->assertSame('Mimic 5/4 G Legendary Creature — Human Villain', $this->is($mimic));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$mimic], 'trample'));
        $this->passUntil(Step::Upkeep, 5);
        $this->assertSame('Mimic 2/2 G Legendary Creature — Human Villain', $this->is($mimic));
    }

    public function testOneOfThoseThatWereTappedStaysTapped(): void
    {
        $this->main();
        [$one, $two, $other] = [$this->bear(1, 'One'), $this->bear(1, 'Two'), $this->bear(1, 'Other')];
        $spell = $this->made(0, 'Sorcery', 'Tap up to three target creatures. Put a stun counter on one of them.', [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ["o:{$one}", "o:{$two}", "-"]);
        $this->settle();
        $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $other));
        $this->answer($two);
        $this->assertSame([0, 1, 0], array_map(fn (int $id) => $this->counters($id, 'stun'), [$one, $two, $other]));
    }

    public function testItDealsDamageToEitherSide(): void
    {
        $this->main();
        $battle = $this->made(0, 'Battle — Siege', '', ['defense' => '5']);
        $mine = $this->made(0, 'Planeswalker — Mine', '', ['loyalty' => '5']);
        $theirs = $this->made(1, 'Planeswalker — Theirs', '', ['loyalty' => '5']);
        $text = 'When CARDNAME enters, it deals 2 damage to target planeswalker an opponent controls or battle you control.';
        $this->enters($text, [$battle]);
        $this->enters($text, [$theirs]);
        $this->assertSame([3, 5, 3], [$this->counters($battle, 'defense'), $this->counters($mine, 'loyalty'), $this->counters($theirs, 'loyalty')]);
        $raptor = $this->made(0, 'Creature — Raptor', $text, [], GameObject::HAND);
        $this->game->cast(0, $raptor);
        $this->settle();
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$mine}"]));
    }

    public function testItComesBackWhenThatTokenDies(): void
    {
        $this->main();
        $fang = $this->made(0, 'Artifact — Equipment', "{0}, Exile CARDNAME: Create a 5/5 blue Dragon Spirit creature token with flying. Return CARDNAME to the battlefield under its owner's control when that token dies.");
        $bear = $this->bear(0);
        $this->game->activate(0, $fang, 0);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($fang));
        $dragon = $this->tokens(0)[0]->id;
        $this->does('Destroy target creature.', [$bear]);
        $this->assertSame(GameObject::EXILE, $this->zone($fang));
        // Turns later, too.
        $this->passUntil(Step::PrecombatMain, 3);
        $this->does('Destroy target creature.', [$dragon]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($fang));
        $this->assertSame([], $this->tokens(0));
    }

    public function testItAsksForTheEggAsTheCreatureDies(): void
    {
        $this->main();
        $text = 'Put an egg counter on target creature. When that creature dies, if it has an egg counter on it, draw a card.';
        [$one, $two] = [$this->bear(1, 'One'), $this->bear(1, 'Two')];
        $this->does($text, [$one]);
        $this->does($text, [$two]);
        $this->does('Remove all counters from target creature.', [$two]);
        $hand = count($this->game->players[0]->hand);
        $this->does('Destroy all creatures.');
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
    }

    public function testEachControllerGetsATokenEvenForWhatIsIndestructible(): void
    {
        $this->main();
        [$theirs, $mine, $iron] = [$this->bear(1, 'Theirs'), $this->made(0, 'Artifact'), $this->bear(1, 'Iron', 'Indestructible')];
        $this->enters('When CARDNAME enters, destroy up to three other target nonland permanents. For each of those permanents, its controller creates a 3/3 white Angel creature token with flying.', [$theirs, $mine, $iron]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones($theirs, $mine, $iron));
        $this->assertSame([1, 2], [count($this->tokens(0)), count($this->tokens(1))]);
    }

    public function testItIsPutBeneathAsManyCards(): void
    {
        $this->main();
        $this->lands(0, 'Plains', 2);
        $bear = $this->bear(1);
        $this->enters('When CARDNAME enters, put target creature into its owner\'s library just beneath the top X cards of that library, where X is the number of Plains you control.', [$bear]);
        $this->assertSame($bear, array_reverse($this->game->players[1]->library)[2]);
        $spell = $this->made(0, 'Instant', "Put target nonland permanent into its owner's library just beneath the top X cards of that library.", ['manaCost' => '{X}'], GameObject::HAND);
        $other = $this->bear(1, 'Other');
        $this->game->cast(0, $spell, 0, ["o:{$other}"]);
        $this->settle();
        $this->assertSame($other, array_reverse($this->game->players[1]->library)[0]);
    }

    public function testDealingDamageToHerIsDeadly(): void
    {
        $this->main();
        $vraska = $this->game->addCard(0, ['name' => 'Vraska the Fixture', 'type' => 'Legendary Planeswalker — Vraska', 'text' => '[+1]: Until your next turn, whenever a creature deals combat damage to Vraska, destroy that creature.', 'manaCost' => '{0}', 'loyalty' => '5'], GameObject::BATTLEFIELD)->id;
        $this->game->activate(0, $vraska, 0);
        $this->settle();
        [$at, $past] = [$this->bear(1, 'At'), $this->bear(1, 'Past')];
        $this->passUntil(Step::DeclareAttackers, 2);
        $this->game->declareAttackers(1, [$at, $past], [$at => $vraska]);
        $this->passUntil(Step::PostcombatMain);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones($at, $past));
        $this->assertSame(4, $this->counters($vraska, 'loyalty'));
    }

    public function testItIsCastFromAGraveyardAndNowhereElse(): void
    {
        $this->main();
        $text = 'You may cast CARDNAME from your graveyard, but not from anywhere else.';
        $held = $this->bear(0, 'Held', $text, ['manaCost' => '{0}'], 'Legendary Creature — Knight', GameObject::HAND);
        $buried = $this->bear(0, 'Buried', $text, ['manaCost' => '{0}'], 'Legendary Creature — Knight', GameObject::GRAVEYARD);
        $this->rejects(fn () => $this->game->cast(0, $held));
        $this->game->cast(0, $buried, 0, [], 'mp');
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($buried));
    }

    public function testDoomCountsTheSpellsItAnswers(): void
    {
        $this->main();
        $doom = $this->made(0, 'Enchantment', "CARDNAME enters with a doom counter on it.\nWhenever you cast a spell with mana value equal to the number of doom counters on CARDNAME, CARDNAME deals that much damage to any target. Then put a doom counter on CARDNAME.", [], GameObject::HAND);
        $this->game->cast(0, $doom);
        $this->settle();
        $this->lands(0, 'Forest', 5);
        $casts = function (string $cost) use (&$casts): void {
            $id = $this->made(0, 'Artifact', '', ['manaCost' => $cost], GameObject::HAND);
            $this->game->cast(0, $id);
            if ($this->game->triggerAwaitingTargets() !== null) {
                $this->game->chooseTriggerTargets(0, ['p:1']);
            }
            $this->settle();
        };
        $life = $this->life(1);
        $casts('{2}');
        $this->assertSame([$life, 1], [$this->life(1), $this->counters($doom, 'doom')]);
        $casts('{1}');
        $this->assertSame([$life - 1, 2], [$this->life(1), $this->counters($doom, 'doom')]);
        $casts('{2}');
        $this->assertSame([$life - 3, 3], [$this->life(1), $this->counters($doom, 'doom')]);
    }

    public function testItAsksOnlyOnceEachTurn(): void
    {
        $this->main();
        $this->bear(0, 'Gremlin', 'Whenever another creature you control with power 2 or less enters, you may discard a card. If you do, draw a card. Do this only once each turn.');
        $this->hand(0, 'Forest');
        $asked = fn () => ($this->game->choiceAwaiting()['type'] ?? null) === 'optional_cost';
        $this->does('', type: 'Creature — One');
        $this->assertTrue($asked());
        // Not doing it leaves it for later.
        $this->says('decline');
        $this->does('', type: 'Creature — Two');
        $this->assertTrue($asked());
        $graveyard = count($this->game->players[0]->graveyard);
        $this->says('accept');
        if ($this->game->choiceAwaiting() !== null) {
            $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$this->game->players[0]->hand[0]]);
            $this->settle();
        }
        $this->assertCount($graveyard + 1, $this->game->players[0]->graveyard);
        $this->does('', type: 'Creature — Three');
        $this->assertFalse($asked());
    }

    public function testAPlaneswalkerCrews(): void
    {
        $this->main();
        $heart = $this->made(0, 'Legendary Artifact — Vehicle', "Crew 3\nYou may remove a loyalty counter from a planeswalker you control rather than pay CARDNAME's crew cost.", ['power' => '4', 'toughness' => '4']);
        $this->rejects(fn () => $this->game->activate(0, $heart, 1));
        $walker = $this->made(0, 'Planeswalker — Mine', '', ['loyalty' => '3']);
        $this->game->activate(0, $heart, 1);
        $this->settle();
        $this->assertSame(2, $this->counters($walker, 'loyalty'));
        $this->assertTrue($this->game->isCreature($this->game->objects[$heart]));
    }

    /** Puts a card with this mana cost on top of a library. */
    private function onTop(int $seat, string $cost, string $type = 'Artifact'): int
    {
        return $this->made($seat, $type, '', ['manaCost' => $cost], GameObject::LIBRARY);
    }

    public function testItCountersWhatCostsAsMuchAsWhatIsRevealed(): void
    {
        $text = 'Whenever an opponent casts a spell, you may reveal the top card of your library. If you do, counter that spell if it has the same mana value as the revealed card.';
        $this->made(1, 'Enchantment', $text);
        $this->main();
        $this->lands(0, 'Forest', 6);
        foreach ([['{1}', '{1}', 'accept', GameObject::GRAVEYARD], ['{1}', '{2}', 'accept', GameObject::BATTLEFIELD], ['{2}', '{2}', 'decline', GameObject::BATTLEFIELD]] as [$cost, $top, $says, $then]) {
            $this->onTop(1, $top);
            $spell = $this->made(0, 'Artifact', '', ['manaCost' => $cost], GameObject::HAND);
            $this->game->cast(0, $spell);
            $this->settle();
            $this->says($says, 1);
            $this->assertSame($then, $this->zone($spell), "{$cost} {$top} {$says}");
        }
    }

    public function testSixCardsStay(): void
    {
        $text = 'When CARDNAME enters, if it was cast, each player exiles all but the bottom six cards of their library face down.';
        $this->main();
        while (count($this->game->players[1]->library) > 4) {
            array_pop($this->game->players[1]->library);
        }
        $bottom = array_slice($this->game->players[0]->library, 0, 6);
        $top = $this->game->players[0]->library[6];
        $this->made(0, 'Creature — Uncast', $text);
        $this->settle();
        $this->assertGreaterThan(6, count($this->game->players[0]->library));
        $this->enters($text, []);
        $this->assertSame($bottom, $this->game->players[0]->library);
        $this->assertCount(4, $this->game->players[1]->library);
        $this->assertSame([GameObject::EXILE, true], [$this->zone($top), $this->game->objects[$top]->exiledBy === 'face down']);
    }

    public function testLifeIsGainedWhenWhatWasHurtDiesLater(): void
    {
        $this->main();
        [$mine, $theirs, $other] = [$this->bear(0), $this->bear(1, 'Theirs', '', ['toughness' => '3']), $this->bear(1, 'Other')];
        $this->does("Target creature you control deals damage equal to its power to target creature or planeswalker you don't control. When the permanent you don't control dies this turn, you gain 2 life.", [$mine, $theirs]);
        $life = $this->life(0);
        $this->does('Destroy target creature.', [$other]);
        $this->assertSame($life, $this->life(0));
        $this->does('CARDNAME deals 1 damage to target creature.', [$theirs]);
        $this->assertSame([GameObject::GRAVEYARD, $life + 2], [$this->zone($theirs), $this->life(0)]);
        $this->does('Destroy target creature.', [$mine]);
        $this->assertSame($life + 2, $this->life(0));
    }

    public function testDoubleStrikeOrNoDamageAtAll(): void
    {
        $this->main();
        $text = "Enchant creature\nEnchanted creature has double strike as long as it's an enchantment. Otherwise, prevent all damage that would be dealt by enchanted creature.";
        [$plain, $god] = [$this->bear(0, 'Plain'), $this->bear(0, 'God', type: 'Enchantment Creature — God')];
        foreach ([$plain, $god] as $on) {
            $aura = $this->made(0, 'Enchantment — Aura', $text, [], GameObject::HAND);
            $this->game->cast(0, $aura, 0, ["o:{$on}"]);
            $this->settle();
        }
        $this->passUntil(Step::DeclareAttackers, 3);
        $life = $this->life(1);
        $this->game->declareAttackers(0, [$plain, $god]);
        $this->passUntil(Step::PostcombatMain, 3);
        $this->assertSame($life - 4, $this->life(1));
    }

    public function testManaForColoredSpellsAndForFlashback(): void
    {
        $this->main();
        $this->made(0, 'Enchantment', "Exile a card from your graveyard: Add {C}. Spend this mana only to cast a spell that's one or more colors without {X} in its mana cost.");
        $lotus = $this->made(0, 'Artifact', '{T}: Add two mana in any combination of colors. Spend this mana only to cast spells with flashback from a graveyard.');
        $this->bear(0, 'Buried', zone: GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 1);
        $costs = fn (string $cost, string $colors) => $this->made(0, 'Artifact', '', ['manaCost' => $cost, 'colors' => $colors], GameObject::HAND);
        [$gray, $any, $green] = [$costs('{2}', ''), $costs('{X}{G}', 'G'), $costs('{1}{G}', 'G')];
        $this->rejects(fn () => $this->game->cast(0, $gray));
        $this->rejects(fn () => $this->game->cast(0, $any, 1));
        $spell = fn (string $zone) => $this->made(0, 'Sorcery', "You gain 3 life.\nFlashback {U}{R}", ['manaCost' => '{U}{R}', 'colors' => 'UR'], $zone);
        $held = $spell(GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $held));
        $life = $this->life(0);
        $this->game->cast(0, $spell(GameObject::GRAVEYARD), 0, [], ['flashback' => true]);
        $this->settle();
        $this->assertSame($life + 3, $this->life(0));
        $this->assertTrue($this->game->objects[$lotus]->tapped);
        $this->assertSame(GameObject::HAND, $this->zone($green));
    }

    public function testAClashDecidesHowManyCards(): void
    {
        $this->main();
        $text = 'Clash with an opponent. If you win, target player discards two cards. Otherwise, that player discards a card.';
        foreach ([['{3}', '{1}', 2], ['{1}', '{3}', 1], ['{2}', '{2}', 1]] as [$mine, $theirs, $discarded]) {
            $this->onTop(0, $mine);
            $this->onTop(1, $theirs);
            $before = count($this->game->players[1]->graveyard);
            array_map(fn () => $this->hand(1, 'Forest'), range(1, 3));
            $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
            $this->game->cast(0, $spell, 0, ['p:1']);
            $this->settle();
            foreach ([0, 1] as $seat) {
                $this->game->take($seat, []);
            }
            $this->settle();
            while (($choice = $this->game->choiceAwaiting()) !== null) {
                $this->game->discard(1, array_slice($this->game->players[1]->hand, 0, $discarded));
                $this->settle();
            }
            $this->assertCount($before + $discarded, $this->game->players[1]->graveyard, "{$mine} {$theirs}");
        }
    }

    public function testItIsTheMutantThatCrewedIt(): void
    {
        $van = $this->made(0, 'Artifact — Vehicle', "Whenever CARDNAME attacks, put a +1/+1 counter on target creature that crewed it this turn. Then if that creature is a Mutant, Ninja, or Turtle, double the number of +1/+1 counters on it.\nCrew 1", ['power' => '4', 'toughness' => '4']);
        $this->passUntil(Step::PrecombatMain, 1);
        $turtle = $this->bear(0, 'Turtle', type: 'Creature — Turtle');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->game->activate(0, $van, 0);
        $this->settle();
        $other = $this->bear(0, 'Other');
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$van]);
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$other}"]));
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, ["o:{$turtle}"]);
        }
        $this->settle();
        $this->assertSame(2, $this->counters($turtle));
    }

    public function testItIsSacrificedOrItsControllerPays(): void
    {
        $this->main();
        $demon = $this->bear(0, 'Demon', "At the beginning of your upkeep, sacrifice a creature other than CARDNAME, then each opponent loses life equal to the sacrificed creature's power. If you can't sacrifice a creature, tap CARDNAME and you lose 7 life.");
        $food = $this->bear(0, 'Food', '', ['power' => '3']);
        [$mine, $theirs] = [$this->life(0), $this->life(1)];
        $this->passUntil(Step::Draw, 3);
        $this->assertSame([GameObject::GRAVEYARD, $mine, $theirs - 3, false], [$this->zone($food), $this->life(0), $this->life(1), $this->game->objects[$demon]->tapped]);
        $this->passUntil(Step::Draw, 5);
        $this->assertSame([GameObject::BATTLEFIELD, $mine - 7, $theirs - 3, true], [$this->zone($demon), $this->life(0), $this->life(1), $this->game->objects[$demon]->tapped]);
    }

    public function testAsManyAreExiledAsItHasCounters(): void
    {
        $this->main();
        $this->lands(0, 'Plains', 4);
        [$one, $two, $three] = [$this->bear(1, 'One'), $this->bear(1, 'Two'), $this->bear(1, 'Three')];
        $field = $this->made(0, 'Enchantment', "CARDNAME enters with X isolation counters on it.\nWhen CARDNAME enters, for each isolation counter on it, exile up to one target nonland permanent an opponent controls until CARDNAME leaves the battlefield.", ['manaCost' => '{X}{X}'], GameObject::HAND);
        $this->game->cast(0, $field, 2);
        $this->settle();
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$one}", "o:{$two}", "o:{$three}"]));
        $this->game->chooseTriggerTargets(0, ["o:{$one}", "o:{$two}"]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD], $this->zones($one, $two, $three));
        $this->does('Destroy target enchantment.', [$field]);
        $this->assertSame(array_fill(0, 3, GameObject::BATTLEFIELD), $this->zones($one, $two, $three));
    }

    public function testCostlyOnesEnterWithMoreCounters(): void
    {
        $this->main();
        $this->lands(0, 'Forest', 9);
        $this->made(0, 'Artifact — Vehicle', 'Each other Vehicle and creature you control enters with an additional +1/+1 counter on it if its mana value is 4 or less. Otherwise, it enters with three additional +1/+1 counters on it.');
        $counters = [];
        foreach ([['Creature — Small', '{4}'], ['Artifact — Vehicle', '{5}'], ['Artifact', '{0}']] as [$type, $cost]) {
            $id = $this->made(0, $type, '', ['manaCost' => $cost], GameObject::HAND);
            $this->game->cast(0, $id);
            $this->settle();
            $counters[] = $this->counters($id);
        }
        $this->assertSame([1, 3, 0], $counters);
    }

    public function testTheTrainedOneGivesBackWhatItTook(): void
    {
        $savior = $this->bear(0, 'Savior', "Training\nWhenever CARDNAME trains, exile up to one other target creature from the battlefield or creature card from a graveyard.\nWhen CARDNAME leaves the battlefield, put the exiled cards onto the battlefield under their owners' control.", ['power' => '1']);
        $big = $this->bear(0, 'Big', '', ['power' => '3']);
        $buried = $this->bear(1, 'Buried', zone: GameObject::GRAVEYARD);
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$savior, $big]);
        $this->settle();
        $this->game->chooseTriggerTargets(0, ["o:{$buried}"]);
        $this->settle();
        $this->assertSame([1, GameObject::EXILE], [$this->counters($savior), $this->zone($buried)]);
        $this->does('Destroy target creature.', [$savior], type: 'Instant');
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($buried), $this->game->objects[$buried]->controller]);
    }

    public function testThePowerIsLessUntilItsNextTurn(): void
    {
        $this->main();
        $this->bear(0, 'Arbiter', 'Whenever you discard a card, target creature an opponent controls gets -X/-0 until your next turn, where X is the number of different mana values among cards in your graveyard.');
        $bear = $this->bear(1, 'Bear', '', ['power' => '4']);
        $this->made(0, 'Artifact', '', ['manaCost' => '{4}'], GameObject::GRAVEYARD);
        $this->made(0, 'Artifact', '', ['manaCost' => '{4}'], GameObject::GRAVEYARD);
        $this->hand(0, 'Forest');
        $this->does('Discard your hand.');
        while ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, ["o:{$bear}"]);
            $this->settle();
        }
        $power = $this->game->power($this->game->objects[$bear]);
        $this->assertLessThan(4, $power);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame($power, $this->game->power($this->game->objects[$bear]));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame(4, $this->game->power($this->game->objects[$bear]));
    }

    public function testItTakesWhatBlocksItAlong(): void
    {
        $vortex = $this->bear(0, 'Vortex', '{0}: Put CARDNAME and each creature blocking or blocked by it on top of their owners\' libraries, then those players shuffle.');
        [$blocks, $stays] = [$this->bear(1, 'Blocks'), $this->bear(1, 'Stays')];
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$vortex]);
        $this->passUntil(Step::DeclareBlockers, 3);
        $this->game->declareBlockers(1, [$blocks => $vortex]);
        $this->game->activate(0, $vortex, 0);
        $this->settle();
        $this->assertSame([GameObject::LIBRARY, GameObject::LIBRARY, GameObject::BATTLEFIELD], $this->zones($vortex, $blocks, $stays));
        $this->assertContains($blocks, $this->game->players[1]->library);
    }

    public function testItChoosesACounterOnlyWhenItEscapes(): void
    {
        $this->main();
        $text = "Escape—{0}, Exile one other card from your graveyard.\nCARDNAME escapes with your choice of a +1/+1 counter or a flying counter on it.";
        $cast = $this->bear(0, 'Cast', $text, ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $cast);
        $this->settle();
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([0, 0], [$this->counters($cast), $this->counters($cast, 'flying')]);
        $escapes = $this->bear(0, 'Escapes', $text, ['manaCost' => '{0}'], zone: GameObject::GRAVEYARD);
        $this->bear(0, 'Food', zone: GameObject::GRAVEYARD);
        $this->game->cast(0, $escapes, 0, [], 'es');
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'flying');
            $this->settle();
        }
        $this->assertSame([0, 1], [$this->counters($escapes), $this->counters($escapes, 'flying')]);
    }

    public function testWhatItHurtsStaysTapped(): void
    {
        $cat = $this->bear(0, 'Cat', '', ['toughness' => '9']);
        $this->made(0, 'Artifact — Equipment', "Whenever equipped creature deals damage to a creature, tap that creature. That creature doesn't untap during its controller's untap step for as long as CARDNAME remains on the battlefield.\nWhenever equipped creature deals damage to a player, that player loses 1 life.\nEquip {0}");
        $gear = array_key_last($this->game->objects);
        $wall = $this->bear(1, 'Wall', '', ['toughness' => '9']);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->game->activate(0, $gear, 0, ["o:{$cat}"]);
        $this->settle();
        $this->does('Target creature you control deals damage equal to its power to target creature an opponent controls.', [$cat, $wall]);
        $this->assertTrue($this->game->objects[$wall]->tapped);
        $this->passUntil(Step::PrecombatMain, 4);
        $this->assertTrue($this->game->objects[$wall]->tapped);
        $this->passUntil(Step::PrecombatMain, 5);
        $this->does('Destroy target artifact.', [$gear]);
        $this->passUntil(Step::PrecombatMain, 6);
        $this->assertFalse($this->game->objects[$wall]->tapped);
    }

    public function testASmallerOneAttacksAlong(): void
    {
        $awakener = $this->bear(0, 'Awakener', "Whenever CARDNAME attacks, choose target Elemental creature card in your graveyard with toughness less than CARDNAME's toughness. Return that card to the battlefield tapped and attacking. Sacrifice it at the beginning of the next end step.");
        $elemental = fn (string $name, string $toughness) => $this->bear(0, $name, '', ['toughness' => $toughness], 'Creature — Elemental', GameObject::GRAVEYARD);
        [$small, $big] = [$elemental('Small', '1'), $elemental('Big', '2')];
        $this->passUntil(Step::DeclareAttackers, 3);
        $life = $this->life(1);
        $this->game->declareAttackers(0, [$awakener]);
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$big}"]));
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, ["o:{$small}"]);
        }
        $this->passUntil(Step::PostcombatMain, 3);
        $this->assertSame($life - 4, $this->life(1));
        $this->passUntil(Step::Upkeep, 4);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones($small, $big, $awakener));
    }

    public function testWhatIsWaitedForIsSaved(): void
    {
        $this->main();
        $fang = $this->made(0, 'Artifact', "{0}, Exile CARDNAME: Create a 5/5 blue Dragon Spirit creature token with flying. Return CARDNAME to the battlefield under its owner's control when that token dies.");
        $this->game->activate(0, $fang, 0);
        $this->settle();
        $this->restore();
        $this->does('Destroy target creature.', [$this->tokens(0)[0]->id]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($fang));
    }
}
