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
 * What both players do as they clash and what follows if one wins, what can't make a player sacrifice or
 * discard, what an attacking creature attacks, and what else was read in the same words.
 *
 * @covers \MTGPocket\Game\WordingText
 * @covers \MTGPocket\Game\ConditionText
 * @covers \MTGPocket\Game\StandingText
 * @covers \MTGPocket\Game\TriggerText
 * @covers \MTGPocket\Game\AgreeText
 * @covers \MTGPocket\Game\GraveyardText
 */
final class ClashTest extends CopyTestCase
{
    /** Puts a card with a mana value on top of a library. */
    private function onTop(int $seat, int $value): int
    {
        return $this->bear($seat, "Card worth {$value}", '', ['manaCost' => '{'.$value.'}'], 'Creature', GameObject::LIBRARY);
    }

    /** Each player says whether the card they revealed goes on the bottom. */
    private function put(bool $mine, bool $theirs): void
    {
        foreach ([$mine, $theirs] as $seat => $down) {
            $this->restore();
            $this->assertSame('look', $this->game->decision($seat));
            $this->rejects(fn () => $this->game->take(1 - $seat, []));
            $library = $this->game->players[$seat]->library;
            $this->game->take($seat, $down ? [end($library)] : []);
        }
        $this->settle();
    }

    private function top(int $seat): int
    {
        $library = $this->game->players[$seat]->library;

        return end($library);
    }

    public function testEachPlayerKeepsOrBuriesWhatTheyRevealed(): void
    {
        [$mine, $theirs] = [$this->onTop(0, 5), $this->onTop(1, 2)];
        $target = $this->bear(1, 'Target');
        $bonus = $this->bear(1, 'Bonus');
        $this->does('Destroy target creature. Clash with an opponent. If you win, you gain 4 life.', [$target]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($target));
        $this->put(false, true);
        $this->assertSame(24, $this->life(0));
        $this->assertSame($mine, $this->top(0), 'It was kept.');
        $this->assertSame($theirs, $this->game->players[1]->library[0], 'It was put on the bottom.');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bonus));
    }

    public function testNobodyWinsWithTheSameManaValue(): void
    {
        $this->onTop(0, 3);
        $this->onTop(1, 3);
        $this->does('Draw a card.', [], 0, []);
        $this->onTop(0, 3);
        $this->does('Clash with an opponent. If you win, you gain 4 life.');
        $this->put(false, false);
        $this->assertSame(20, $this->life(0));
    }

    public function testTokensMadeBeforeAClashAreGivenSomethingAfterIt(): void
    {
        $this->onTop(0, 5);
        $this->onTop(1, 2);
        $old = $this->bear(0, 'Old');
        $this->does('Create two 1/1 green Elf Warrior creature tokens. Clash with an opponent. If you win, those creatures gain deathtouch until end of turn.');
        $this->put(true, true);
        $this->assertCount(2, $this->tokens(0));
        foreach ($this->tokens(0) as $token) {
            $this->assertTrue($this->game->hasKeyword($token, 'deathtouch'));
        }
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$old], 'deathtouch'));
    }

    /** @return array<string, array{int, int, bool}> */
    public static function clashes(): array
    {
        return ['won' => [5, 2, true], 'lost' => [2, 5, false], 'neither' => [4, 4, false]];
    }

    /** @dataProvider clashes */
    public function testTriggersOnAClashAndAsksWhoWon(int $mine, int $theirs, bool $won): void
    {
        $this->bear(0, 'Trap', "Whenever you clash, tap target creature an opponent controls. If you won, that creature doesn't untap during its controller's next untap step.", [], 'Enchantment');
        $victim = $this->bear(1, 'Victim');
        $this->onTop(0, $mine);
        $this->onTop(1, $theirs);
        $this->does('Clash with an opponent.');
        $this->put(false, false);
        $this->assertTrue($this->game->objects[$victim]->tapped);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame($won, $this->game->objects[$victim]->tapped);
    }

    public function testWhatCantMakeAPlayerSacrificeOrDiscard(): void
    {
        $this->bear(1, 'Guard', "Spells and abilities your opponents control can't cause you to discard cards or sacrifice permanents.", [], 'Enchantment');
        [$mine, $theirs] = [$this->bear(0, 'Mine'), $this->bear(1, 'Theirs')];
        [$held, $theirHand] = [count($this->game->players[0]->hand), count($this->game->players[1]->hand)];
        $this->does('Each player sacrifices a creature.');
        if ($this->game->choiceAwaiting() !== null) {
            $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$mine]);
            $this->settle();
        }
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($mine), $this->zone($theirs)]);
        $this->does('Each opponent discards two cards.');
        $look = $this->made(0, 'Sorcery', 'Target player reveals their hand. You choose a creature card from it. That player discards that card.', [], GameObject::HAND);
        $this->game->cast(0, $look, 0, ['p:1']);
        $this->settle();
        $this->assertCount($theirHand, $this->game->players[1]->hand);
        $this->assertCount($held, $this->game->players[0]->hand);
        // Their own effects still do.
        $own = $this->made(1, 'Instant', 'Sacrifice a creature. Draw a card.', ['manaCost' => '{0}', 'name' => 'Own'], GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $own);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->game->chooseSacrifice(1, $this->game->choiceAwaiting()['id'], [$theirs]);
            $this->settle();
        }
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($theirs));
    }

    public function testHitsThePlaneswalkerItAttacks(): void
    {
        $this->bear(0, 'Bombardment', 'Whenever a creature you control with power 2 or less attacks, CARDNAME deals 1 damage to the player or planeswalker that creature is attacking.', [], 'Enchantment');
        [$one, $two, $big] = [$this->bear(0, 'One', '', ['power' => '1']), $this->bear(0, 'Two', '', ['power' => '1']), $this->bear(0, 'Big', '', ['power' => '3'])];
        $walker = $this->bear(1, 'Walker', '[+1]: You gain 1 life.', ['loyalty' => '5'], 'Planeswalker — Jace');
        $loyalty = $this->game->objects[$walker]->counter('loyalty');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$one, $two, $big], [$one => $walker]);
        $this->settle();
        $this->assertSame(19, $this->life(1), 'Only for the one that attacks the player.');
        $this->assertSame($loyalty - 1, $this->game->objects[$walker]->counter('loyalty'));
    }

    public function testSlimeCountersMakeEachCreatureSmaller(): void
    {
        $this->bear(0, 'Slug Lord', "At the beginning of each end step, put a slime counter on each creature you don't control.\nCreatures you don't control get -1/-1 for each slime counter on them.\nWhenever a creature you don't control with a slime counter on it dies, create a 1/1 black Slug creature token.");
        [$mine, $weak, $strong] = [$this->bear(0, 'Mine'), $this->bear(1, 'Weak', '', ['power' => '1', 'toughness' => '1']), $this->bear(1, 'Strong', '', ['power' => '5', 'toughness' => '5'])];
        $this->game->objects[$strong]->addCounters('slime', 1);
        $this->assertSame(4, $this->game->power($this->game->objects[$strong]));
        $this->passUntil(Step::End, 1);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($weak));
        $this->assertSame([3, 3], [$this->game->power($this->game->objects[$strong]), $this->game->toughness($this->game->objects[$strong])]);
        $this->assertSame(2, $this->game->power($this->game->objects[$mine]));
        $this->assertSame(['Slug Token'], array_map(fn (GameObject $o) => $o->name(), $this->tokens(0)));
    }

    public function testManaForThatSpellAtTheNextMainPhase(): void
    {
        $drain = $this->made(0, 'Instant', "Counter target spell. At the beginning of your next main phase, add an amount of {C} equal to that spell's mana value.", ['manaCost' => '{0}', 'name' => 'Drain'], GameObject::HAND);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->lands(1, 'Forest', 3);
        $giant = $this->bear(1, 'Giant', '', ['manaCost' => '{2}{G}'], 'Creature', GameObject::HAND);
        $this->game->cast(1, $giant);
        $this->game->pass(1);
        $this->game->cast(0, $drain, 0, ['s:'.$this->game->stack[0]['id']]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($giant));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->settle();
        $this->assertSame(3, $this->game->players[0]->manaPool->total());
    }

    public function testAnyAmountOfOneColorForDevotion(): void
    {
        $shrine = $this->bear(0, 'Shrine', "{T}: Add {C}.\n{2}, {T}: Choose a color. Add an amount of mana of that color equal to your devotion to that color.", ['manaCost' => '', 'colors' => []], 'Legendary Land');
        $this->lands(0, 'Mountain', 2);
        $this->bear(0, 'Devoted', '', ['manaCost' => '{1}{G}{G}{G}']);
        $dear = $this->bear(0, 'Dear', '', ['manaCost' => '{G}{G}{G}'], 'Creature', GameObject::HAND);
        $this->game->cast(0, $dear);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($dear));
        $this->assertTrue($this->game->objects[$shrine]->tapped);
    }

    public function testCardsWithDifferentNames(): void
    {
        [$one, $same, $other] = array_map(fn (string $name) => $this->bear(0, $name, '', [], 'Creature', GameObject::GRAVEYARD), ['Twin', 'Twin', 'Other']);
        $text = 'Return up to six target creature cards with different names from your graveyard to the battlefield.';
        $spell = $this->made(0, 'Sorcery', $text, ['manaCost' => '{0}', 'name' => 'Six'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$one}", "o:{$same}", '-', '-', '-', '-']));
        $this->game->cast(0, $spell, 0, ["o:{$one}", "o:{$other}", '-', '-', '-', '-']);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$one, $same, $other]));
    }

    public function testReturnsWhatWasDiscardedThisTurn(): void
    {
        $old = $this->bear(0, 'Old', '', [], 'Creature', GameObject::GRAVEYARD);
        [$discarded, $cycled, $milled] = [$this->bear(0, 'Discarded', '', [], 'Creature', GameObject::HAND), $this->bear(0, 'Cycled', 'Cycling {0}', [], 'Creature', GameObject::HAND), $this->bear(0, 'Milled', '', [], 'Creature', GameObject::LIBRARY)];
        $this->does('Mill a card.');
        $this->does('Discard a card.');
        $this->game->discard(0, [$discarded]);
        $this->settle();
        $this->game->cycle(0, $cycled);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($cycled));
        $this->does('Return to your hand all cards in your graveyard that you cycled or discarded this turn.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::HAND, GameObject::GRAVEYARD], array_map($this->zone(...), [$old, $discarded, $cycled, $milled]));
    }

    public function testYouChooseTopOrBottomOfTheirLibrary(): void
    {
        $card = $this->bear(1, 'Buried', '', [], 'Creature', GameObject::GRAVEYARD);
        $this->does("Put target card from a graveyard on your choice of the top or bottom of its owner's library.", [$card]);
        $this->assertSame('word', $this->game->decision(0), 'Not its owner.');
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'bottom');
        $this->settle();
        $this->assertSame($card, $this->game->players[1]->library[0]);
    }

    public function testCastsOnlyDuringTheirOwnTurnAndNoMoreThanTwo(): void
    {
        $this->bear(0, 'Fires', "You can cast spells only during your turn and you can cast no more than two spells each turn.\nYou may cast spells with mana value less than or equal to the number of lands you control without paying their mana costs.", [], 'Enchantment');
        $this->lands(0, 'Mountain', 2);
        $make = fn (string $name, string $cost): int => $this->made(0, 'Instant', 'You gain 1 life.', ['manaCost' => $cost, 'name' => $name], GameObject::HAND);
        [$first, $dear, $second, $third, $late] = [$make('First', '{1}{U}'), $make('Dear', '{2}{U}'), $make('Second', '{1}{U}'), $make('Third', '{0}'), $make('Late', '{0}')];
        $free = fn (int $id) => array_values(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $id));
        $this->assertSame([], $free($dear));
        foreach ([$first, $second] as $id) {
            $this->game->cast(0, $id, 0, [], $free($id)[0]['how']);
            $this->settle();
        }
        $this->assertSame(22, $this->life(0));
        $this->assertSame([], $free($third));
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([], $free($late), 'Not in the turn of someone else.');
    }

    public function testEachHalfOfASplitCardWithAnX(): void
    {
        $card = ['name' => 'Supply // Demand', 'type' => 'Sorcery', 'manaCost' => '{X}{G}{W}', 'layout' => 'split', 'text' => "Create X 1/1 green Saproling creature tokens."];
        $this->lands(0, 'Forest', 2);
        $this->lands(0, 'Plains', 2);
        $id = $this->made(0, 'Sorcery', $card['text'], $card, GameObject::HAND);
        $this->game->cast(0, $id, 2);
        $this->settle();
        $this->assertCount(2, $this->tokens(0));
    }

    public function testGivesTheSameToItselfAndToWhatItIsOn(): void
    {
        $bear = $this->bear(0, 'Bear');
        $text = "Bestow {0}\nCARDNAME and enchanted creature each get +1/+1 for each creature you control and +1/+1 for each Aura you control.";
        $eidolon = $this->bear(0, 'Eidolon', $text, ['power' => '0', 'toughness' => '0', 'manaCost' => '{8}'], 'Enchantment Creature — Spirit', GameObject::HAND);
        $this->game->cast(0, $eidolon, 0, ["o:{$bear}"], 'bestow');
        $this->settle();
        $this->assertSame(4, $this->game->power($this->game->objects[$bear]), 'One creature and one Aura.');
        $other = $this->bear(0, 'Second', $text, ['power' => '0', 'toughness' => '0']);
        $this->assertSame(3, $this->game->power($this->game->objects[$other]), 'Two creatures and one Aura.');
    }

    public function testBlocksWhatItIsToldTo(): void
    {
        [$attacker, $free] = [$this->bear(0, 'Attacker'), $this->bear(0, 'Free')];
        $blocker = $this->bear(1, 'Blocker');
        $this->does('Target creature blocks target creature this turn if able.', [$blocker, $attacker]);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker, $free]);
        for ($i = 0; $i < 4 && $this->game->decision(1) !== 'block'; $i++) {
            $this->game->pass($this->game->priority);
        }
        $this->game->declareBlockers(1, [$blocker => $free]);
        $this->assertSame([$blocker => $attacker], $this->game->blockers, 'It has to.');
    }

    public function testCountsSymbolsInAGraveyard(): void
    {
        $stalker = $this->bear(0, 'Stalker', "CARDNAME's power and toughness are each equal to the number of black mana symbols in the mana costs of cards in your graveyard.", ['power' => '*', 'toughness' => '*', 'manaCost' => '{B}'], 'Creature', GameObject::HAND);
        $this->bear(0, 'Dark', '', ['manaCost' => '{1}{B}{B/R}'], 'Creature', GameObject::GRAVEYARD);
        $this->bear(1, 'Theirs', '', ['manaCost' => '{B}{B}'], 'Creature', GameObject::GRAVEYARD);
        $this->lands(0, 'Swamp', 1);
        $this->game->cast(0, $stalker);
        $this->settle();
        $this->assertSame([2, 2], [$this->game->power($this->game->objects[$stalker]), $this->game->toughness($this->game->objects[$stalker])]);
    }

    public function testSacrificesThatManyPermanents(): void
    {
        $negator = $this->bear(0, 'Negator', 'Whenever CARDNAME is dealt damage, sacrifice that many permanents.', ['power' => '5', 'toughness' => '5']);
        $lands = $this->lands(0, 'Swamp', 3);
        $this->does('CARDNAME deals 2 damage to target creature.', [$negator]);
        $this->assertNotNull($this->game->choiceAwaiting());
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$lands[0]]));
        $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$lands[0], $lands[1]]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$lands[0], $lands[1], $lands[2], $negator]));
    }

    public function testEquipmentWithANameThatIsAttached(): void
    {
        [$bride, $groom] = [$this->bear(0, 'Bride'), $this->bear(0, 'Groom')];
        $gown = $this->bear(0, 'Gown', "Equipped creature gets +2/+0. It gets an additional +0/+2 and has first strike as long as an Equipment named Finery is attached to a creature you control.\nEquip {0}", [], 'Artifact — Equipment');
        [$finery, $sword] = [$this->bear(0, 'Finery', 'Equip {0}', [], 'Artifact — Equipment'), $this->bear(0, 'Sword', 'Equip {0}', [], 'Artifact — Equipment')];
        foreach ([[$gown, $bride], [$sword, $groom]] as [$item, $on]) {
            $this->game->activate(0, $item, 0, ["o:{$on}"]);
            $this->settle();
        }
        $this->assertSame('Bride 4/2 G Creature — Bear', $this->is($bride));
        $this->game->activate(0, $finery, 0, ["o:{$groom}"]);
        $this->settle();
        $this->assertSame('Bride 4/4 G Creature — Bear', $this->is($bride));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bride], 'first strike'));
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$groom], 'first strike'));
    }

    public function testReadsWhatIsNoClash(): void
    {
        $this->assertStringNotContainsString('won_clash', json_encode(self::reads('Flip a coin. If you win the flip, draw a card.')->effects));
        $this->assertNotSame([], self::reads("CARDNAME deals 1 damage to the player or planeswalker it's attacking.")->unsupported);
    }
}
