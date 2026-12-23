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

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * How many turns a player has begun, the least and the greatest there is, what follows from a payment
 * for the player it is about, and what depends on a target that an earlier sentence chose.
 *
 * @covers \MTGPocket\Game\WordingText
 * @covers \MTGPocket\Game\HappeningText
 * @covers \MTGPocket\Game\ConditionText
 * @covers \MTGPocket\Game\OtherwiseText
 * @covers \MTGPocket\Game\InsteadText
 * @covers \MTGPocket\Game\CastText
 */
final class OwnTurnsTest extends CopyTestCase
{
    private const string EARLY = "You can't cast CARDNAME during your first, second, or third turns of the game.";

    /** @return int[] Cards put into a player's hand, which holds nothing else then. */
    private function holds(int $seat, int $count): array
    {
        $this->game->players[$seat]->hand = [];

        return $count === 0 ? [] : array_map(fn (int $n) => $this->bear($seat, "Held {$n}", '', [], 'Creature', GameObject::HAND), range(1, $count));
    }

    /** What the first player is asked to pay as something resolves. */
    private function answers(string $how, int $seat = 0): void
    {
        $this->assertSame('optional_cost', $this->game->decision($seat));
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $how);
        $this->settle();
    }

    private function sized(int $seat, string $name, int $power): int
    {
        return $this->bear($seat, $name, '', ['power' => (string) $power]);
    }

    public function testCantBeCastDuringTheFirstThreeOwnTurns(): void
    {
        $angel = $this->bear(0, 'Avenger', self::EARLY, ['manaCost' => '{0}'], 'Creature — Angel', GameObject::HAND);
        foreach ([1, 3, 5] as $turn) {
            $this->passUntil(Step::PrecombatMain, $turn);
            $this->restore();
            $this->rejects(fn () => $this->game->cast(0, $angel));
        }
        $this->passUntil(Step::PrecombatMain, 7);
        $this->assertSame(4, $this->game->players[0]->turns);
        $this->assertSame(3, $this->game->players[1]->turns);
        $this->game->cast(0, $angel);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($angel));
    }

    public function testAnotherPlayersTurnIsNoneOfTheFirstThree(): void
    {
        $angel = $this->bear(0, 'Swift Avenger', 'Flash'."\n".self::EARLY, ['manaCost' => '{0}'], 'Creature — Angel', GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $angel));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->pass(1);
        $this->game->cast(0, $angel);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($angel));
    }

    public function testAnOlderSaveCountsItsTurns(): void
    {
        $this->passUntil(Step::PrecombatMain, 5);
        $saved = $this->saved();
        foreach (array_keys($saved['players']) as $seat) {
            unset($saved['players'][$seat]['turns']);
        }
        $game = Game::fromArray($saved);
        $this->assertSame([3, 2], [$game->players[0]->turns, $game->players[1]->turns]);
    }

    public function testDestroysOnlyWhatHasTheLeastPower(): void
    {
        [$small, $large] = [$this->sized(1, 'Small', 1), $this->sized(1, 'Large', 4)];
        $tied = $this->sized(0, 'Tied', 1);
        $text = 'Destroy target creature if it has the least power or is tied for least power among creatures on the battlefield.';
        $this->does($text, [$large]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($large), 'It can be the target, but nothing happens to it.');
        $this->does($text, [$small]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($small));
        // What has the least now is asked, not what is printed.
        $this->game->objects[$tied]->addCounters('+1/+1', 5);
        $this->does($text, [$large]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($large));
    }

    public function testOnlyWhatIsWorthTheMostIsProtected(): void
    {
        $this->bear(0, 'Favor', 'Each creature with the greatest mana value has protection from each color.', ['manaCost' => '{8}'], 'Enchantment');
        $cheap = $this->bear(1, 'Cheap', '', ['manaCost' => '{G}']);
        [$dear, $tied] = [$this->bear(1, 'Dear', '', ['manaCost' => '{4}{G}']), $this->bear(0, 'Tied', '', ['manaCost' => '{3}{G}{G}'])];
        $bolt = $this->bear(0, 'Bolt', 'Destroy target creature.', ['manaCost' => '{0}', 'colors' => ['R']], 'Instant', GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $bolt, 0, ["o:{$dear}"]));
        $this->rejects(fn () => $this->game->cast(0, $bolt, 0, ["o:{$tied}"]));
        $this->game->cast(0, $bolt, 0, ["o:{$cheap}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($cheap));
    }

    public function testReturnsOneOfThoseTiedForTheGreatestPower(): void
    {
        $make = fn (string $name, int $power): int => $this->bear(0, $name, '', ['power' => (string) $power], 'Creature', GameObject::GRAVEYARD);
        [$small, $first, $second] = [$make('Small', 1), $make('First', 4), $make('Second', 4)];
        $this->does('When CARDNAME enters, return to your hand the creature card in your graveyard with the greatest power. If two or more cards are tied for greatest power, you choose one of them.', [], 0, [], 'Creature — Hag');
        $this->assertSame('look', $this->game->decision(0), 'Its player chooses which.');
        $this->rejects(fn () => $this->game->take(0, [$small]));
        $this->game->take(0, [$second]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::HAND], array_map($this->zone(...), [$small, $first, $second]));
    }

    public function testDrawsForEachPlayerAndHurtsOnlyTheOpponent(): void
    {
        $this->bear(0, 'Visions', "At the beginning of each player's end step, that player draws a card. If the player is your opponent and has four or more cards in hand, CARDNAME deals 2 damage to that player.", [], 'Enchantment');
        $this->holds(0, 6);
        $this->holds(1, 2);
        $this->passUntil(Step::End, 1);
        $this->settle();
        $this->assertCount(7, $this->game->players[0]->hand);
        $this->assertSame(20, $this->life(0));
        $this->passUntil(Step::End, 2);
        $this->settle();
        $this->assertCount(4, $this->game->players[1]->hand, 'The one of the draw step, and this one.');
        $this->assertSame(18, $this->life(1), 'Four after the draw.');
    }

    public function testHurtsWithTooFewOrTooManyCards(): void
    {
        $this->bear(0, 'Cage', "At the beginning of each opponent's upkeep, CARDNAME deals 2 damage to that player unless they have exactly three or exactly four cards in hand.", [], 'Artifact');
        $this->holds(1, 3);
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->assertSame(20, $this->life(1));
        $this->holds(1, 1);
        $this->passUntil(Step::Upkeep, 4);
        $this->settle();
        $this->assertSame(18, $this->life(1));
        $this->holds(1, 5);
        $this->passUntil(Step::Upkeep, 6);
        $this->settle();
        $this->assertSame(16, $this->life(1));
        $this->assertSame(20, $this->life(0));
    }

    public function testASpellPutIntoAGraveyardFromALibrary(): void
    {
        $text = "CARDNAME deals 3 damage to each opponent and you gain 3 life.\nWhen CARDNAME is put into your graveyard from your library, you may exile it. If you do, CARDNAME deals 3 damage to each opponent and you gain 3 life.";
        $chill = $this->bear(0, 'Chill', $text, [], 'Sorcery', GameObject::LIBRARY);
        $this->does('Mill a card.');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($chill));
        $this->answers('accept');
        $this->assertSame([GameObject::EXILE, 17, 23], [$this->zone($chill), $this->life(1), $this->life(0)]);

        // Discarding it is something else.
        $other = $this->bear(0, 'Other Chill', $text, [], 'Sorcery', GameObject::HAND);
        $this->does('Discard a card.');
        if ($this->game->decision(0) === 'discard') {
            $this->game->discard(0, [$other]);
            $this->settle();
        }
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($other));
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(17, $this->life(1));
    }

    /** @return array{int, int} */
    private function specter(): array
    {
        $specter = $this->bear(0, 'Specter', 'Whenever CARDNAME deals combat damage to a player, you may sacrifice it. If you do, that player discards two cards.');
        $held = $this->holds(1, 3);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$specter]);
        $this->passUntilAsked();
        $this->assertSame([18, 20], [$this->life(1), $this->life(0)]);

        return [$specter, count($held)];
    }

    /** Passes, blocking with nothing, until a player is asked for something. */
    private function passUntilAsked(): void
    {
        for ($i = 0; $i < 20 && $this->game->choiceAwaiting() === null; $i++) {
            if ($this->game->decision(1) === 'block') {
                $this->game->declareBlockers(1, []);

                continue;
            }
            $this->game->pass($this->game->priority);
        }
        $this->restore();
    }

    public function testSacrificesItAndThatPlayerDiscards(): void
    {
        [$specter] = $this->specter();
        $this->answers('accept');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($specter));
        $this->assertSame('discard', $this->game->decision(1), 'The player that was dealt damage discards, and chooses what.');
        $this->game->discard(1, array_slice($this->game->players[1]->hand, 0, 2));
        $this->settle();
        $this->assertCount(1, $this->game->players[1]->hand);
    }

    public function testKeepsItAndThatPlayerKeepsTheirCards(): void
    {
        [$specter, $held] = $this->specter();
        $this->answers('decline');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($specter));
        $this->assertCount($held, $this->game->players[1]->hand);
    }

    public function testReturnsItToTheBattlefieldInstead(): void
    {
        $text = 'Return target permanent card with mana value 3 or less from your graveyard to your hand. Return that card to the battlefield instead if you control a Mount.';
        [$first, $second] = [$this->bear(0, 'First', '', [], 'Creature', GameObject::GRAVEYARD), $this->bear(0, 'Second', '', [], 'Creature', GameObject::GRAVEYARD)];
        $this->does($text, [$first]);
        $this->assertSame(GameObject::HAND, $this->zone($first));
        $this->bear(1, 'Their Mount', '', [], 'Creature — Mount');
        $this->bear(0, 'Mount', '', [], 'Creature — Horse Mount');
        $this->does($text, [$second]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($second));
        $this->assertNotContains($second, $this->game->players[0]->hand);
    }

    public function testTriggersFromTheGraveyardOnlyWithAGiant(): void
    {
        $text = 'At the beginning of your upkeep, CARDNAME deals 2 damage to each opponent. This ability triggers only if CARDNAME is on the battlefield or if CARDNAME is in your graveyard and you control a Giant.';
        $bringer = $this->bear(0, 'Bringer', $text, [], 'Creature — Giant');
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertSame(18, $this->life(1), 'Once, though it is a Giant itself.');
        $this->does('Destroy target creature.', [$bringer], 0, [], 'Instant');
        $this->passUntil(Step::Upkeep, 5);
        $this->settle();
        $this->assertSame(18, $this->life(1));
        $this->bear(0, 'Giant', '', [], 'Creature — Giant');
        $this->passUntil(Step::Upkeep, 7);
        $this->settle();
        $this->assertSame(16, $this->life(1));
    }

    public function testLosesLifeUnlessItsControllerPays(): void
    {
        $this->bear(0, 'Charmer', "Whenever CARDNAME deals combat damage to a creature, that creature's controller loses 2 life unless they pay {2}.");
        $charmer = array_key_last($this->game->objects);
        $wall = $this->bear(1, 'Wall', '', ['toughness' => '6']);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$charmer]);
        for ($i = 0; $i < 4 && $this->game->decision(1) !== 'block'; $i++) {
            $this->game->pass($this->game->priority);
        }
        $this->game->declareBlockers(1, [$wall => $charmer]);
        $this->passUntil(Step::PostcombatMain, 1);
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)], 'The one who controls the creature that was hit, who has no mana.');
    }

    public function testCountsEachCardTypeAmongWhatWasDiscarded(): void
    {
        $this->game->players[0]->hand = [];
        $this->bear(0, 'Thing', '', [], 'Artifact Creature — Golem', GameObject::HAND);
        $this->bear(0, 'Beast', '', [], 'Creature', GameObject::HAND);
        $this->bear(0, 'Field', '', ['colors' => []], 'Land', GameObject::HAND);
        $before = $this->life(0);
        $this->does('Discard your hand. You gain 1 life for each card type among cards discarded this way.');
        $this->assertSame($before + 3, $this->life(0), 'An artifact, a creature and a land.');
    }

    public function testReadsWhatItMustNotMistake(): void
    {
        // `instead` of what was read before is not a sentence of its own.
        $kicked = self::reads("Kicker {2}\nWhen CARDNAME enters, draw a card. If it was kicked, draw three cards instead.", 'Creature');
        $this->assertSame([], $kicked->unsupported);
        $this->assertCount(2, $kicked->triggered[0]['effects']);
        $this->assertStringContainsString('ELSE', json_encode($kicked->triggered[0]['effects'][0]));
        // Only the cost of an ability names the card, not what a target does.
        $this->assertStringNotContainsString('"self":true', json_encode(self::reads('Target creature gains trample until end of turn. It gets +1/+1 until end of turn.')->effects));
    }
}
