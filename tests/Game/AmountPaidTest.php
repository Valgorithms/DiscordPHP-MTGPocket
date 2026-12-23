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
use MTGPocket\Tutorial\PracticeBot;

/**
 * Energy and life of which a player pays as much as they like, or an amount that is counted; and exerting an attacker,
 * which is theirs to decide.
 *
 * @covers \MTGPocket\Game\CostText
 * @covers \MTGPocket\Game\Costs
 * @covers \MTGPocket\Game\ThisWayText
 * @covers \MTGPocket\Game\OtherwiseText
 * @covers \MTGPocket\Game\Later
 * @covers \MTGPocket\Game\LaterText
 * @covers \MTGPocket\Game\WordingText
 */
final class AmountPaidTest extends CopyTestCase
{
    private function pays(string $word): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('word', $choice['type']);
        $this->game->chooseWord($choice['seat'], $choice['id'], $word);
        $this->settle();
    }

    private function decides(bool $accept): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('optional_cost', $choice['type'] ?? null);
        $this->game->chooseOptional($choice['seat'], 'optional_cost', $choice['id'], $accept ? 'accept' : 'decline');
        $this->settle();
    }

    private function energy(int $seat = 0): int
    {
        return $this->game->players[$seat]->energy;
    }

    /** Galvanic Discharge: no more than there is, and any less. */
    public function testAsMuchEnergyAsThePlayerLikes(): void
    {
        $wall = $this->bear(1, 'Wall', more: ['toughness' => '5']);
        $text = 'Choose target creature or planeswalker. You get {E}{E}{E}, then you may pay any amount of {E}. CARDNAME deals that much damage to that permanent.';
        $this->does($text, [$wall]);
        $this->restore();
        $choice = $this->game->choiceAwaiting();
        $this->rejects(fn () => $this->game->chooseWord(0, $choice['id'], '4'));
        $this->pays('2');
        $this->assertSame([1, 2, GameObject::BATTLEFIELD], [$this->energy(), $this->game->objects[$wall]->damage, $this->zone($wall)]);
        $this->does($text, [$wall]);
        $this->pays('4');
        $this->assertSame([0, GameObject::GRAVEYARD], [$this->energy(), $this->zone($wall)]);
    }

    /** What was paid by a spell before is not paid this way. */
    public function testNothingPaidDoesNothing(): void
    {
        $wall = $this->bear(1, 'Wall', more: ['toughness' => '5']);
        $text = 'Choose target creature. You get {E}{E}{E}, then you may pay any amount of {E}. CARDNAME deals that much damage to that creature.';
        $this->does($text, [$wall]);
        $this->pays('3');
        $this->does($text, [$wall]);
        $this->assertSame(['no', '1', '2', '3'], $this->game->choiceAwaiting()['options']);
        $this->pays('no');
        $this->assertSame([3, 3], [$this->game->objects[$wall]->damage, $this->energy()]);
    }

    /** Jolted Awake: an amount worked out first, about a card in a graveyard; too much can't be paid. */
    public function testAsMuchAsAManaValue(): void
    {
        $text = "Choose up to one target artifact or creature card in your graveyard. You get {E}{E}. Then you may pay an amount of {E} equal to that card's mana value. If you do, return it from your graveyard to the battlefield.";
        [$two, $five] = [$this->bear(0, 'Ada', more: ['manaCost' => '{1}{G}'], zone: GameObject::GRAVEYARD), $this->bear(0, 'Bob', more: ['manaCost' => '{4}{G}'], zone: GameObject::GRAVEYARD)];
        $this->does($text, [$five]);
        $this->assertNull($this->game->choiceAwaiting(), 'Five can not be paid.');
        $this->assertSame([2, GameObject::GRAVEYARD], [$this->energy(), $this->zone($five)]);
        $this->does($text, [$two]);
        $this->decides(true);
        $this->assertSame([2, GameObject::BATTLEFIELD], [$this->energy(), $this->zone($two)]);
    }

    /** Insatiable Appetite: one thing for whoever pays, another when nothing is sacrificed, both about the same creature. */
    public function testOtherwiseItIsAboutTheSameTarget(): void
    {
        $text = 'You may sacrifice an artifact. If you do, target creature gets +3/+3 until end of turn. Otherwise, that creature gets +1/+1 until end of turn.';
        $bear = $this->bear(0, more: ['power' => '2', 'toughness' => '2']);
        $this->does($text, [$bear]);
        $this->assertStringContainsString(' 3/3 ', $this->is($bear), 'Nothing to sacrifice.');
        $this->bear(0, 'Mox', type: 'Artifact');
        $this->does($text, [$bear]);
        $this->decides(false);
        $this->assertStringContainsString(' 4/4 ', $this->is($bear));
        $this->does($text, [$bear]);
        $this->decides(true);
        $this->assertStringContainsString(' 7/7 ', $this->is($bear));
    }

    /** Exerting is a choice: declined, it untaps as always; accepted, it stays tapped and what follows happens. */
    public function testExertingIsAChoice(): void
    {
        foreach ([false, true] as $exert) {
            $this->setUp();
            $this->bear(0, 'Watcher', 'Whenever you exert a creature, you gain 1 life.');
            $naga = $this->bear(0, 'Naga', 'You may exert CARDNAME as it attacks. When you do, draw a card.');
            $this->passUntil(Step::DeclareAttackers, 3);
            $cards = count($this->game->players[0]->hand);
            $this->game->declareAttackers(0, [$naga]);
            $this->settle();
            $this->decides($exert);
            $this->assertSame([$cards + (int) $exert, 20 + (int) $exert], [count($this->game->players[0]->hand), $this->life(0)]);
            $this->passUntil(Step::Upkeep, 5);
            $this->assertSame($exert, $this->game->objects[$naga]->tapped);
        }
    }

    /** The practice bot answers all of these. */
    public function testThePracticeBotPays(): void
    {
        $wall = $this->bear(1, 'Wall', more: ['toughness' => '3']);
        $this->does('Choose target creature. You get {E}{E}{E}, then you may pay any amount of {E}. CARDNAME deals that much damage to that creature.', [$wall]);
        for ($i = 0; $i < 5 && $this->game->choiceAwaiting() !== null; $i++) {
            $this->assertTrue(PracticeBot::act($this->game, 0));
        }
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([0, GameObject::GRAVEYARD], [$this->energy(), $this->zone($wall)]);
    }

    /** Satya: a token is kept only for as much energy as it is worth, asked as the turn ends. */
    public function testATokenIsKeptForEnergy(): void
    {
        foreach ([true, false] as $pay) {
            $this->setUp();
            $ada = $this->bear(0, 'Ada', more: ['manaCost' => '{1}{G}']);
            $satya = $this->bear(0, 'Satya', "Whenever CARDNAME attacks, create a tapped and attacking token that's a copy of up to one other target nontoken creature you control. You get {E}{E}{E}. At the beginning of the next end step, sacrifice that token unless you pay an amount of {E} equal to its mana value.");
            $this->passUntil(Step::DeclareAttackers, 3);
            $this->game->declareAttackers(0, [$satya]);
            $this->game->chooseTriggerTargets(0, ["o:{$ada}"]);
            $this->settle();
            $this->assertCount(1, $this->tokens(0));
            $this->passUntil(Step::End);
            $this->settle();
            $this->assertStringContainsString('Ada', $this->game->choiceAwaiting()['text'] ?? '');
            $this->decides($pay);
            $this->assertSame([$pay ? 1 : 3, $pay ? 1 : 0], [$this->energy(), count($this->tokens(0))]);
        }
    }
}
