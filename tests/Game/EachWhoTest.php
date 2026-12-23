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

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/**
 * What happens only to each player who …, how many of them there are, and rules about how many creatures attack or
 * block and with whom.
 *
 * @covers \MTGPocket\Game\EachWhoText
 * @covers \MTGPocket\Game\DoneBy
 * @covers \MTGPocket\Game\Combat
 * @covers \MTGPocket\Game\CombatText
 * @covers \MTGPocket\Game\Standing
 * @covers \MTGPocket\Game\StandingText
 * @covers \MTGPocket\Tutorial\PracticeBot
 */
final class EachWhoTest extends CopyTestCase
{
    /** @return int[] */
    private function lives(): array
    {
        return [$this->life(0), $this->life(1)];
    }

    /** @param int[] $attackers */
    private function attacks(array $attackers): void
    {
        $this->game->declareAttackers(0, $attackers);
        $this->settle();
    }

    private function toAttackers(): void
    {
        foreach ($this->game->permanents() as $permanent) {
            $permanent->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
    }

    private function toBlockers(int ...$attackers): void
    {
        $this->toAttackers();
        $this->game->declareAttackers(0, $attackers);
        $this->passUntil(Step::DeclareBlockers);
    }

    public function testOnlyThoseOfWhomItIsSo(): void
    {
        $this->bear(1);
        $this->does('Each player who controls a creature loses 2 life.');
        $this->assertSame([20, 18], $this->lives());
        $this->does('CARDNAME deals 3 damage to each player who controls a creature.');
        $this->assertSame([20, 15], $this->lives());
        $this->made(1, 'Land', zone: GameObject::HAND);
        $this->does('Each opponent with no cards in hand loses 4 life.');
        $this->assertSame([20, 15], $this->lives(), 'They have a card.');
        $this->game->players[1]->hand = [];
        $this->does('Each opponent with no cards in hand loses 4 life.');
        $this->assertSame([20, 11], $this->lives());
    }

    /** Of whom it is so is asked once, before anything is done to them. */
    public function testAsManyAsAnotherHasIsTheMostToo(): void
    {
        [$mine, $theirs] = [$this->bear(0), $this->bear(1)];
        $this->does('Each player who controls the most creatures loses 1 life.');
        $this->assertSame([19, 19], $this->lives());
        $this->bear(1, 'Wolf');
        $this->does('Each player who controls the most creatures loses 1 life.');
        $this->assertSame([19, 18], $this->lives());
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($mine), $this->zone($theirs)]);
    }

    /** Something done this way counts only for whoever did it. */
    public function testWhoeverDidItThisWay(): void
    {
        $this->bear(1);
        $this->does('Destroy all creatures. Each player who controlled a creature destroyed this way draws a card.');
        $this->assertSame([], $this->game->permanents());
        $hands = [count($this->game->players[0]->hand), count($this->game->players[1]->hand)];
        $this->bear(0);
        $this->does('Destroy all creatures. Each player who controlled a creature destroyed this way draws a card.');
        $this->assertSame([$hands[0] + 1, $hands[1]], [count($this->game->players[0]->hand), count($this->game->players[1]->hand)]);
    }

    public function testHowManyOfThemThereAre(): void
    {
        $text = 'You gain 2 life for each opponent who controls fewer creatures than you.';
        $this->does($text);
        $this->assertSame([20, 20], $this->lives());
        $this->bear(0);
        $this->does($text);
        $this->assertSame([22, 20], $this->lives());
    }

    /** More life, or more creatures, is not the same as another number of them. */
    public function testWhoHasMore(): void
    {
        $text = 'If an opponent has more life than you, draw a card. If you have more life than an opponent, you gain 5 life. If an opponent controls more creatures than you, each opponent loses 1 life.';
        $cards = fn (): int => count($this->game->players[0]->hand);
        [$before, $this->game->players[0]->life] = [$cards(), 18];
        $this->bear(0);
        $this->does($text);
        $this->assertSame([$before + 1, 18, 20], [$cards(), ...$this->lives()]);
        $this->game->players[0]->life = 22;
        $this->bear(1);
        $this->bear(1, 'Wolf');
        $this->does($text);
        $this->assertSame([$before + 1, 27, 19], [$cards(), ...$this->lives()]);
    }

    /** What nobody can judge is left unread, not taken for everyone. */
    public function testWhatIsNotUnderstoodIsNotRead(): void
    {
        $this->assertNotSame([], self::reads('Each player who has seen the sea loses 2 life.')->unsupported);
        $this->assertNotSame([], self::reads('Draw a card for each opponent who has seen the sea.')->unsupported);
    }

    /** Crawlspace: only so many can attack its controller. */
    public function testNoMoreThanTwoCanAttack(): void
    {
        $bears = array_map(fn (string $name) => $this->bear(0, $name), ['Ada', 'Bob', 'Cid']);
        $this->bear(1, 'Crawlspace', 'No more than two creatures can attack you each combat.', type: 'Artifact');
        $this->toAttackers();
        $this->rejects(fn () => $this->attacks($bears));
        $this->restore();
        $this->attacks(array_slice($bears, 0, 2));
        $this->assertCount(2, $this->game->attackers);
    }

    /** Dueling Grounds: also no more than one can block; and the practice bot keeps to both. */
    public function testNoMoreThanOneCanBlock(): void
    {
        $this->bear(0, 'Grounds', "No more than one creature can attack each combat.\nNo more than one creature can block each combat.", type: 'Enchantment');
        [$one, $two] = [$this->bear(0, 'Ada', more: ['power' => '9', 'toughness' => '9']), $this->bear(0, 'Bob', more: ['power' => '9', 'toughness' => '9'])];
        [$mine, $other] = [$this->bear(1, 'Cid'), $this->bear(1, 'Dan')];
        $this->toAttackers();
        $this->rejects(fn () => $this->attacks([$one, $two]));
        PracticeBot::act($this->game, 0);
        $this->assertCount(1, $this->game->attackers);
        $this->passUntil(Step::DeclareBlockers);
        $attacker = array_key_first($this->game->attackers) ?? 0;
        $attacker = in_array($one, [$attacker, ...$this->game->attackers], true) ? $one : $two;
        $this->rejects(fn () => $this->game->declareBlockers(1, [$mine => $attacker, $other => $attacker]));
        $this->game->declareBlockers(1, [$mine => $attacker]);
        $this->assertCount(1, $this->game->blockers);
    }

    /** Okk: something stronger has to come along, for an attack and for a block. */
    public function testOnlyBesideSomethingStronger(): void
    {
        $text = "CARDNAME can't attack unless a creature with greater power also attacks.\nCARDNAME can't block unless a creature with greater power also blocks.";
        [$okk, $weak, $strong] = [$this->bear(0, 'Okk', $text, ['power' => '4']), $this->bear(0, 'Ada', more: ['power' => '4']), $this->bear(0, 'Bob', more: ['power' => '5'])];
        $this->toAttackers();
        $before = $this->saved();
        foreach ([[[$okk], []], [[$okk, $weak], [$weak]], [[$okk, $strong], [$okk, $strong]]] as [$sent, $attack]) {
            $this->game = Game::fromArray($before);
            $this->attacks($sent);
            $this->assertSame($attack, array_keys($this->game->attackers));
        }
    }

    public function testItBlocksOnlyBesideSomethingStronger(): void
    {
        [$one, $two] = [$this->bear(0, 'Ada'), $this->bear(0, 'Bob')];
        $okk = $this->bear(1, 'Okk', "CARDNAME can't block unless a creature with greater power also blocks.", ['power' => '4']);
        $strong = $this->bear(1, 'Cid', more: ['power' => '5']);
        $this->toBlockers($one, $two);
        $this->rejects(fn () => $this->game->declareBlockers(1, [$okk => $one]));
        $this->game->declareBlockers(1, [$okk => $one, $strong => $two]);
        $this->assertCount(2, $this->game->blockers);
    }

    /** Tromokratis: all of them, or none. */
    public function testItIsBlockedByAllOrByNone(): void
    {
        $kraken = $this->bear(0, 'Kraken', "CARDNAME has hexproof unless it's attacking or blocking.\nCARDNAME can't be blocked unless all creatures defending player controls block it.", ['power' => '8', 'toughness' => '8']);
        [$one, $two] = [$this->bear(1, 'Ada'), $this->bear(1, 'Bob')];
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$kraken], 'hexproof'));
        $this->toBlockers($kraken);
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$kraken], 'hexproof'));
        $this->rejects(fn () => $this->game->declareBlockers(1, [$one => $kraken]));
        $this->game->declareBlockers(1, [$one => $kraken, $two => $kraken]);
        $this->assertCount(2, $this->game->blockers);
    }

    /** Master of Cruelties and those like it: alone, or not at all. */
    public function testItCanOnlyAttackAlone(): void
    {
        [$alone, $other] = [$this->bear(0, 'Master', 'CARDNAME can only attack alone.'), $this->bear(0)];
        $this->toAttackers();
        $before = $this->saved();
        foreach ([[[$alone, $other], [$other]], [[$alone], [$alone]]] as [$sent, $attack]) {
            $this->game = Game::fromArray($before);
            $this->attacks($sent);
            $this->assertSame($attack, array_keys($this->game->attackers));
        }
    }

    /** Ophidian: a card instead of its combat damage, when its player wants. */
    public function testItAssignsNoCombatDamage(): void
    {
        foreach (['accept' => 0, 'decline' => 2] as $answer => $damage) {
            $this->setUp();
            $snake = $this->bear(0, 'Ophidian', "Whenever CARDNAME attacks and isn't blocked, you may draw a card. If you do, CARDNAME assigns no combat damage this turn.");
            $this->toAttackers();
            $cards = count($this->game->players[0]->hand);
            $this->attacks([$snake]);
            while ($this->game->choiceAwaiting() === null) {
                $this->game->pass($this->game->priority);
            }
            $choice = $this->game->choiceAwaiting();
            $this->game->chooseOptional(0, $choice['type'], $choice['id'], $answer);
            $this->passUntil(Step::EndCombat);
            $this->assertSame([20 - $damage, $cards + ($answer === 'accept' ? 1 : 0)], [$this->life(1), count($this->game->players[0]->hand)], $answer);
        }
    }

    /** Maralen of the Mornsong: nobody draws; whoever's turn it is pays life for a card of their choice. */
    public function testNobodyDrawsAndEachSearches(): void
    {
        $this->bear(0, 'Maralen', "Players can't draw cards.\nAt the beginning of each player's draw step, that player loses 3 life, searches their library for a card, puts it into their hand, then shuffles.");
        $hands = [count($this->game->players[0]->hand), count($this->game->players[1]->hand)];
        $this->does('Each player draws two cards.');
        $this->assertSame($hands, [count($this->game->players[0]->hand), count($this->game->players[1]->hand)]);
        $this->passUntil(Step::Draw, 2);
        $this->settle();
        $this->assertSame([20, 17], $this->lives());
        $this->assertSame(1, $this->game->choiceAwaiting()['seat'], 'They choose the card themselves.');
        $this->game->take(1, [$this->game->choiceAwaiting()['eligible'][0]]);
        $this->settle();
        $this->assertCount($hands[1] + 1, $this->game->players[1]->hand);
    }

    /** Solemnity: no counters for players, nor on most permanents. */
    public function testNobodyGetsCounters(): void
    {
        $bear = $this->bear(0);
        $this->bear(1, 'Solemnity', "Players can't get counters.\nCounters can't be put on artifacts, creatures, enchantments, or lands.", type: 'Enchantment');
        $this->does('Each player gets a poison counter. You get {E}{E}.');
        $this->does('Put a +1/+1 counter on target creature.', [$bear]);
        $this->assertSame([0, 0, 0, 0], [$this->game->players[0]->poison, $this->game->players[1]->poison, $this->game->players[0]->energy, $this->game->objects[$bear]->counter('+1/+1')]);
    }

    /** Veil of Summer: hexproof from two colors only, for a player and their permanents; not from their own spells. */
    public function testHexproofFromTwoColors(): void
    {
        $bear = $this->bear(1);
        $this->bear(1, 'Veil', "You have hexproof from blue and from black.\nPermanents you control have hexproof from blue and from black.", type: 'Enchantment');
        $spellOf = fn (string $color): int => $this->made(0, 'Instant', 'Target opponent loses 1 life.', ['colors' => [$color], 'manaCost' => '{0}'], GameObject::HAND);
        $cast = $spellOf('B');
        $this->rejects(fn () => $this->game->cast(0, $cast, 0, ['p:1']));
        $this->game->cast(0, $spellOf('R'), 0, ['p:1']);
        $this->settle();
        $this->assertSame(19, $this->life(1));
        $spell = $this->made(0, 'Instant', 'Destroy target creature.', ['colors' => ['U'], 'manaCost' => '{0}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$bear}"]));
    }

    /** The Soul Stone: what follows the infinity sign only from the harnessing on; a second time changes nothing. */
    public function testAnInfinityStoneIsHarnessed(): void
    {
        $stone = $this->bear(0, 'Stone', "{0}: Harness CARDNAME.\n∞ — At the beginning of your end step, you gain 3 life.", type: 'Legendary Artifact — Infinity Stone');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame(20, $this->life(0));
        $this->game->activate(0, $stone, 0, []);
        $this->settle();
        $this->restore();
        $this->game->activate(0, $stone, 0, []);
        $this->settle();
        $this->passUntil(Step::PrecombatMain, 5);
        $this->assertSame(23, $this->life(0));
    }

    /** Urza's Saga: abilities it gains chapter by chapter, and a search by mana cost, not mana value. */
    public function testUrzasSaga(): void
    {
        $saga = $this->bear(0, 'Saga', "I — CARDNAME gains \"{T}: Add {C}.\"\nII — CARDNAME gains \"{0}, {T}: Create a 0/0 colorless Construct artifact creature token with 'This token gets +1/+1 for each artifact you control.'\"\nIII — Draw a card.", type: 'Enchantment Land — Urza\'s Saga');
        foreach ([3, 5] as $turn) {
            $this->passUntil(Step::PrecombatMain, $turn);
            $this->settle();
        }
        $this->bear(0, 'Mox', type: 'Artifact');
        $this->assertCount(1, $this->game->manaSources(0), 'What it gained at first is there still.');
        $this->game->activate(0, $saga, 0, []);
        $this->settle();
        $this->assertStringContainsString(' 2/2 ', $this->is($this->tokens(0)[0]), 'Itself and the Mox.');
        $library = &$this->game->players[0]->library;
        $library = [];
        $free = $this->made(0, 'Artifact', '', ['manaCost' => '{0}'], GameObject::LIBRARY);
        $colored = $this->made(0, 'Artifact', '', ['manaCost' => '{W}'], GameObject::LIBRARY);
        $one = $this->made(0, 'Artifact', '', ['manaCost' => '{1}'], GameObject::LIBRARY);
        $this->does('Search your library for an artifact card with mana cost {0} or {1}, put it onto the battlefield, then shuffle.');
        $this->assertEqualsCanonicalizing([$free, $one], $this->game->choiceAwaiting()['eligible'], 'Not one that costs {W}.');
        $this->assertNotContains($colored, $this->game->choiceAwaiting()['eligible']);
    }
}
