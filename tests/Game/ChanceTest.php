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

/**
 * Coins and dice, and what is said of how they come up.
 *
 * @covers \MTGPocket\Game\ChanceText
 * @covers \MTGPocket\Game\Chance
 */
final class ChanceTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->lands(0, 'Forest', 8);
    }

    /** Has the next coins, or the next die with so many sides, come up as is said. */
    private function next(array $wanted, int $sides = 0): void
    {
        $found = (function () use ($wanted, $sides): bool {
            for ($from = $this->shuffles; $from < 200000; $from++) {
                $this->shuffles = $from;
                foreach ($wanted as $one) {
                    $came = $sides > 0 ? $this->random()->getInt(1, $sides) : ($this->random()->getInt(0, 1) === 1 ? 'heads' : 'tails');
                    if ($came !== $one) {
                        continue 2;
                    }
                }
                $this->shuffles = $from;

                return true;
            }

            return false;
        })->call($this->game);
        $this->assertTrue($found);
    }

    private function cast(string $text, array $targets = [], string $type = 'Sorcery'): int
    {
        $card = $this->made(0, $type, $text, ['manaCost' => '{1}'], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $card, 0, $targets);
        $this->settle();

        return $card;
    }

    private function answer(string $word): void
    {
        $this->restore();
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], $word);
        $this->settle();
    }

    private function named(string $name): int
    {
        return count(array_filter($this->game->permanents(), fn (GameObject $o) => $o->name() === $name));
    }

    public function testACoinIsWonWithHeadsAndLostWithTails(): void
    {
        $text = 'Flip a coin. If you win the flip, you gain 6 life. If you lose the flip, CARDNAME deals 2 damage to you.';
        $this->next(['heads']);
        $this->cast($text);
        $this->assertSame(26, $this->life(0));
        $this->next(['tails']);
        $this->cast($text);
        $this->assertSame(24, $this->life(0));
    }

    public function testOnlyTheFlipOfThisOneCounts(): void
    {
        $this->next(['heads', 'tails']);
        $this->cast('Flip a coin. If you win the flip, you gain 1 life.');
        $this->cast('Flip a coin. If you win the flip, you gain 6 life. Otherwise, you gain 2 life.');
        $this->assertSame(23, $this->life(0));
    }

    public function testATargetIsChosenBeforeTheCoinIsFlipped(): void
    {
        $theirs = $this->made(1, 'Artifact');
        $archaeologist = $this->made(0, 'Creature — Goblin', '{R}, {T}: Flip a coin. If you win the flip, destroy target artifact and untap CARDNAME. If you lose the flip, sacrifice CARDNAME.');
        $this->lands(0, 'Mountain', 2);
        $this->next(['heads', 'tails']);
        $this->game->activate(0, $archaeologist, 0, ["o:{$theirs}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($theirs));
        $this->assertFalse($this->game->objects[$archaeologist]->tapped);
        $other = $this->made(1, 'Artifact');
        $this->game->activate(0, $archaeologist, 0, ["o:{$other}"]);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($other));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($archaeologist));
    }

    public function testSeveralCoinsAreCounted(): void
    {
        $this->next(['heads', 'tails', 'heads']);
        $this->cast('Flip three coins. For each flip you win, create a 1/1 red Goblin creature token.');
        $this->assertSame(2, $this->named('Goblin Token'));
        $this->next(['heads', 'heads', 'tails', 'heads', 'tails']);
        $this->cast('Flip five coins. Take an extra turn after this one for each coin that comes up heads.');
        $this->assertSame([0, 0, 0], $this->game->extraTurns);
        $this->next(['tails', 'heads', 'tails', 'heads', 'tails']);
        $this->cast('Flip five coins. Target opponent skips their next X turns, where X is the number of coins that came up heads.', ['p:1']);
        $this->assertSame(['turn' => 2], $this->game->players[1]->skips);
        $this->next(['heads', 'heads']);
        $giant = $this->made(0, 'Creature — Giant', "Haste\nWhenever CARDNAME attacks, flip two coins. If both coins come up heads, CARDNAME gains double strike until end of turn. If both coins come up tails, CARDNAME gains menace until end of turn.");
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$giant]);
        $this->settle();
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$giant], 'double strike'));
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$giant], 'menace'));
    }

    public function testAsManyCoinsAsIsChosen(): void
    {
        $yusri = $this->made(0, 'Creature — Efreet', "Haste\nWhenever CARDNAME attacks, choose a number between 1 and 5. Flip that many coins. For each flip you win, draw a card. For each flip you lose, CARDNAME deals 2 damage to you. If you won five flips this way, you may cast spells from your hand this turn without paying their mana costs.");
        $this->passUntil(Step::DeclareAttackers);
        $this->next(['heads', 'tails', 'heads']);
        $this->game->declareAttackers(0, [$yusri]);
        $this->settle();
        $before = count($this->game->players[0]->hand);
        $this->answer('3');
        $this->assertSame([$before + 2, 18], [count($this->game->players[0]->hand), $this->life(0)]);
    }

    public function testFlipsUntilOneIsLost(): void
    {
        $this->next(['heads', 'heads', 'tails']);
        $this->made(0, 'Enchantment', 'Whenever a nontoken creature you control enters, flip a coin until you lose a flip. For each flip you won, create a token that\'s a copy of that creature. Those tokens gain haste. Exile them at the beginning of the next end step.');
        $bear = $this->cast('', type: 'Creature — Bear');
        $name = $this->game->objects[$bear]->name();
        $this->assertSame(3, $this->named($name));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(1, $this->named($name));
    }

    public function testEachCreatureHasACoinOfItsOwn(): void
    {
        $imp = $this->made(1, 'Creature — Imp');
        $bears = [$this->made(1, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        $this->next(['tails', 'heads']);
        $this->cast('Flip a coin for each creature that isn\'t a Demon, Devil, or Imp. Destroy each creature whose coin comes up tails.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [...$bears, $imp]));
    }

    public function testWhatIsToldOfAFlip(): void
    {
        $chance = $this->made(0, 'Enchantment', "Whenever you win a coin flip, put a luck counter on CARDNAME.\nWhenever you lose a coin flip, you lose 1 life.");
        $theirs = $this->made(1, 'Enchantment', 'Whenever you win a coin flip, put a luck counter on CARDNAME.');
        $this->next(['heads', 'tails', 'heads']);
        $this->cast('Flip three coins. For each flip you win, you gain 1 life.');
        $this->assertSame([2, 21], [$this->game->objects[$chance]->counter('luck'), $this->life(0)]);
        $this->assertSame(0, $this->game->objects[$theirs]->counter('luck'));
        // Nobody wins a coin that is only looked at.
        $this->next(['heads']);
        $this->cast('Flip a coin. If it comes up heads, you gain 5 life.');
        $this->assertSame([2, 26], [$this->game->objects[$chance]->counter('luck'), $this->life(0)]);
    }

    public function testTheFirstFlipOfATurnIsWon(): void
    {
        $this->made(0, 'Creature — Human', 'Two-Headed Coin — The first time you flip one or more coins each turn, those coins come up heads and you win those flips.');
        $this->next(['tails', 'tails', 'tails', 'tails', 'tails']);
        $this->cast('Flip two coins. For each flip you win, you gain 1 life.');
        $this->assertSame(22, $this->life(0));
        $this->next(['tails', 'tails']);
        $this->cast('Flip two coins. For each flip you win, you gain 1 life.');
        $this->assertSame(22, $this->life(0));
    }

    public function testOneOfTwoCoinsIsIgnored(): void
    {
        $this->made(0, 'Artifact', 'If you would flip a coin, instead flip two coins and ignore one.');
        $text = 'Flip two coins. For each flip you win, you gain 1 life. For each flip you lose, CARDNAME deals 2 damage to you.';
        $this->next(['heads', 'tails', 'tails', 'tails']);
        $this->cast($text);
        $this->assertSame(['heads', 'tails'], $this->game->choiceAwaiting()['options']);
        $this->assertSame(20, $this->life(0));
        $this->answer('heads');
        $this->assertSame(19, $this->life(0));
        $this->next(['tails', 'heads', 'heads', 'tails']);
        $this->cast($text);
        $this->answer('heads');
        $this->answer('tails');
        $this->assertSame(18, $this->life(0));
    }

    /** @return array[] */
    public static function rolls(): array
    {
        return [[1, 21, 0], [9, 21, 0], [10, 20, 2], [19, 20, 2], [20, 23, 3]];
    }

    /** @dataProvider rolls */
    public function testTheRowOfTheResultHappens(int $roll, int $life, int $cards): void
    {
        $this->next([$roll], 20);
        $this->cast("Roll a d20.\n1—9 | You gain 1 life.\n10—19 | Draw two cards.\n20 | You gain 3 life. Draw three cards.");
        $this->assertSame([$life, $cards], [$this->life(0), count($this->game->players[0]->hand)]);
    }

    public function testARowIsAboutWhatWasChosenBefore(): void
    {
        $text = "Choose target creature an opponent controls, then roll a d20.\n1—9 | Return it to its owner's hand.\n10—19 | Its owner puts it on their choice of the top or bottom of their library.\n20 | Gain control of it until the end of your next turn.";
        $bear = $this->made(1, 'Creature — Bear');
        $this->next([4], 20);
        $this->cast($text, ["o:{$bear}"]);
        $this->assertSame(GameObject::HAND, $this->zone($bear));
        $elf = $this->made(1, 'Creature — Elf');
        $this->next([20], 20);
        $this->cast($text, ["o:{$elf}"]);
        $turn = $this->game->turn;
        $this->assertSame(0, $this->game->objects[$elf]->controller);
        $this->passUntil(Step::Upkeep, $turn + 1);
        $this->restore();
        $this->assertSame(0, $this->game->objects[$elf]->controller);
        $this->passUntil(Step::End, $turn + 2);
        $this->assertSame(0, $this->game->objects[$elf]->controller);
        $this->passUntil(Step::Upkeep, $turn + 3);
        $this->assertSame(1, $this->game->objects[$elf]->controller);
    }

    public function testATableUnderAnAbilityWithALimit(): void
    {
        $troll = $this->made(0, 'Creature — Troll', "{3}{G}: Roll a d20. Activate only if CARDNAME is in your graveyard.\n1—9 | Put CARDNAME on top of your library.\n10—19 | Return CARDNAME to your hand.\n20 | Return CARDNAME to the battlefield tapped.", zone: GameObject::GRAVEYARD);
        $this->next([20], 20);
        $this->game->priority = 0;
        $this->game->activate(0, $troll, 0);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($troll));
        $this->assertTrue($this->game->objects[$troll]->tapped);
    }

    public function testMayDoItToTheTarget(): void
    {
        $sorcerer = "When CARDNAME enters, choose target instant or sorcery card in your graveyard, then roll a d20.\n1—9 | You may put that card on top of your library.\n10—20 | Return that card to your hand.";
        foreach ([[3, 'decline', GameObject::GRAVEYARD], [3, 'accept', GameObject::LIBRARY], [15, null, GameObject::HAND]] as [$roll, $says, $zone]) {
            $card = $this->made(0, 'Instant', 'You gain 1 life.', zone: GameObject::GRAVEYARD);
            $this->next([$roll], 20);
            $this->cast($sorcerer, type: 'Creature — Human');
            if ($this->game->pendingTriggers !== []) {
                $this->game->chooseTriggerTargets(0, ["o:{$card}"]);
                $this->settle();
            }
            if ($says !== null) {
                $this->restore();
                $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], $says);
                $this->settle();
            }
            $this->assertSame($zone, $this->zone($card), (string) $says);
            $this->game->objects[$card]->zone === GameObject::GRAVEYARD && $this->cast('Exile target card from a graveyard.', ["o:{$card}"]);
        }
    }

    public function testMoreDiceAndTheHighest(): void
    {
        $this->made(0, 'Creature — Faerie', "Grant an Advantage — If you would roll one or more dice, instead roll that many dice plus one and ignore the lowest roll.");
        $this->next([4, 6], 6);
        $this->cast('Roll a six-sided die. You gain life equal to the result.');
        $this->assertSame(26, $this->life(0));
        $this->next([5, 2], 6);
        $this->cast('Roll a d6. You gain life equal to the result.');
        $this->assertSame(31, $this->life(0));
    }

    public function testWhatIsToldOfARoll(): void
    {
        $critical = $this->made(0, 'Instant', "You gain 1 life.\nWhen you roll a natural 20, return CARDNAME from your graveyard to your hand.", zone: GameObject::GRAVEYARD);
        $devil = $this->made(0, 'Creature — Tiefling', "Whenever you roll one or more dice, CARDNAME gains flying and menace until end of turn. If any of those results was 10 or higher, draw a card.");
        $roll = 'Roll a d20. You gain life equal to the result.';
        $this->next([9], 20);
        $this->cast($roll);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$devil], 'flying'));
        $this->assertCount(0, $this->game->players[0]->hand);
        $this->next([10], 20);
        $this->cast($roll);
        $this->assertCount(1, $this->game->players[0]->hand);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($critical));
        $this->next([20], 20);
        $this->cast($roll);
        $this->assertSame(GameObject::HAND, $this->zone($critical));
        $this->assertCount(3, $this->game->players[0]->hand);
    }

    public function testTheBackOfACardEntersWithItsOwnCounters(): void
    {
        $mage = $this->made(0, 'Creature — Human', 'Whenever you cast an instant or sorcery spell during your turn, flip a coin. If you lose the flip, CARDNAME deals 1 damage to you. If you win the flip, you may exile CARDNAME. If you do, return him to the battlefield transformed under his owner\'s control.', [
            'layout' => 'transform',
            'back' => ['name' => 'Prodigy', 'type' => 'Legendary Planeswalker — Ral', 'loyalty' => '2', 'text' => 'CARDNAME enters with an additional loyalty counter on him for each instant and sorcery spell you\'ve cast this turn.'],
        ]);
        $this->next(['tails', 'heads']);
        $this->cast('You gain 1 life.');
        $this->assertSame([20, false], [$this->life(0), $this->game->objects[$mage]->transformed]);
        $this->cast('You gain 1 life.');
        $this->restore();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertTrue($this->game->objects[$mage]->transformed);
        $this->assertSame(4, $this->game->objects[$mage]->counter('loyalty'));
    }

    public function testAnyNumberOfPlayers(): void
    {
        $text = 'Any number of target players each lose 2 life and draw a card.';
        $this->cast($text, ['p:0', 'p:1']);
        $this->assertSame([18, 18], [$this->life(0), $this->life(1)]);
        $this->cast($text, ['-', 'p:1']);
        $this->assertSame([18, 16], [$this->life(0), $this->life(1)]);
        $this->assertSame([1, 2], [count($this->game->players[0]->hand), count($this->game->players[1]->hand)]);
    }
}
