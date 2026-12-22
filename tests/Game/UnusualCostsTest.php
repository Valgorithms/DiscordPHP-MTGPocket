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

use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Costs of a chosen number, of things that go together, of the card itself in
 * a hand or graveyard, what is attached to something, and `When you do, …`.
 *
 * @covers \MTGPocket\Game\CostText
 * @covers \MTGPocket\Game\Costs
 * @covers \MTGPocket\Game\ChosenX
 * @covers \MTGPocket\Game\TextParser
 * @covers \MTGPocket\Game\ElsewhereText
 */
final class UnusualCostsTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->game->priority = 0;
    }

    private function creature(int $seat, int $power, int $toughness, string $text = '', string $type = 'Creature — Elf'): int
    {
        return $this->made($seat, $type, $text, ['power' => (string) $power, 'toughness' => (string) $toughness]);
    }

    /** @return array{0: int, 1: int} */
    private function size(int $id): array
    {
        return [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
    }

    private function counters(int $id, string $kind): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    private function activate(int $id, array $targets = [], ?int $x = null, int $index = 0): void
    {
        $this->game->activate(0, $id, $index, $targets, $x);
        $this->settle();
    }

    private function answer(string $option): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('optional_cost', $choice['type'] ?? null);
        $this->game->chooseOptional($choice['seat'], 'optional_cost', $choice['id'], $option);
        $this->settle();
    }

    private function word(string $word): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertContains($word, $choice['options'] ?? []);
        $this->game->chooseWord($choice['seat'], $choice['id'], $word);
        $this->settle();
    }

    private function aimTrigger(string ...$targets): void
    {
        $this->game->chooseTriggerTargets(0, $targets);
        $this->settle();
    }

    private function refused(int $id, array $targets = [], ?int $x = null): void
    {
        try {
            $this->game->activate(0, $id, 0, $targets, $x);
        } catch (GameException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('That should not be possible.');
    }

    public function testForecastWorksFromTheHandOnceDuringItsOwnersUpkeep(): void
    {
        $card = $this->made(0, 'Sorcery', "Draw two cards.\nForecast — {U}, Reveal CARDNAME from your hand: You gain 1 life.", zone: GameObject::HAND);
        $this->lands(0, 'Island', 2);
        $this->refused($card);
        $this->passUntil(Step::Upkeep, 3);
        $this->activate($card);
        $this->assertSame(21, $this->life(0));
        $this->assertSame(GameObject::HAND, $this->zone($card));
        $this->refused($card);
    }

    public function testTwoWaysToPayAreTwoAbilities(): void
    {
        $shard = $this->made(0, 'Artifact', '{3}, {T} or {R}, {T}: CARDNAME deals 1 damage to any target.');
        $this->lands(0, 'Mountain', 1);
        $this->refused($shard, ['p:1']);
        $this->activate($shard, ['p:1'], index: 1);
        $this->assertSame(19, $this->life(1));
        $this->assertTrue($this->game->objects[$shard]->tapped);
    }

    public function testAnyNumberOfCountersIsChosenByThePlayer(): void
    {
        $lamp = $this->made(0, 'Artifact', '{T}, Remove any number of charge counters from CARDNAME: You gain 2 life for each charge counter removed this way.');
        $this->game->objects[$lamp]->addCounters('charge', 4);
        $this->assertSame([1, 2, 3, 4], $this->game->abilityXs(0, $lamp, 0));
        $this->refused($lamp, x: 5);
        $this->activate($lamp, x: 3);
        $this->assertSame(26, $this->life(0));
        $this->assertSame(1, $this->counters($lamp, 'charge'));
    }

    public function testAllCountersLeaveNoChoice(): void
    {
        $jar = $this->made(0, 'Artifact', '{T}, Remove all charge counters from CARDNAME: It deals that much damage to target player.');
        $this->game->objects[$jar]->addCounters('charge', 23);
        $this->assertSame([23], $this->game->abilityXs(0, $jar, 0));
        $this->refused($jar, ['p:1'], 5);
        $this->activate($jar, ['p:1'], 23);
        $this->assertSame(-3, $this->life(1));
    }

    public function testExtraTurnsForEachFiveCounters(): void
    {
        $sage = $this->creature(0, 1, 1, 'Remove all +1/+1 counters from CARDNAME: For each five counters removed this way, take an extra turn after this one.');
        $this->game->objects[$sage]->addCounters('+1/+1', 7);
        $this->activate($sage, x: 7);
        $turn = $this->game->turn;
        $this->passUntil(Step::Upkeep, $turn + 1);
        $this->assertSame(0, $this->game->active);
        $this->passUntil(Step::Upkeep, $turn + 2);
        $this->assertSame(1, $this->game->active);
    }

    public function testCountersFromAmongCreaturesBecomeAToken(): void
    {
        $flux = $this->made(0, 'Enchantment', 'Remove one or more +1/+1 counters from among creatures you control: Create an X/X green Ooze creature token, where X is the number of +1/+1 counters removed this way.');
        [$one, $two] = [$this->creature(0, 1, 1), $this->creature(0, 1, 1)];
        $this->refused($flux);
        $this->game->objects[$one]->addCounters('+1/+1', 2);
        $this->game->objects[$two]->addCounters('+1/+1', 1);
        $before = $this->game->battlefield;
        $this->activate($flux, x: 3);
        $token = array_values(array_diff($this->game->battlefield, $before));
        $this->assertSame([3, 3], $this->size($token[0]));
        $this->assertSame([1, 1], $this->size($one));
        $this->assertSame([1, 1], $this->size($two));
    }

    public function testTheCardItselfIsSacrificedToo(): void
    {
        $evangel = $this->creature(0, 3, 2, '{T}, Sacrifice CARDNAME and any number of other non-Eldrazi creatures: Create a 3/2 colorless Eldrazi Horror creature token for each creature sacrificed this way.');
        $this->game->objects[$evangel]->sick = false;
        $elf = $this->creature(0, 1, 1);
        $before = $this->game->battlefield;
        $this->activate($evangel, x: 1);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($evangel));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($elf));
        $this->assertCount(2, array_diff($this->game->battlefield, $before));
    }

    public function testCountersOfOtherSizes(): void
    {
        $wall = $this->creature(0, 0, 5, 'Put a -0/-1 counter on CARDNAME: You gain 1 life. Activate only once each turn.');
        $this->activate($wall);
        $this->assertSame([0, 4], $this->size($wall));
        $this->refused($wall);
        $this->game->objects[$wall]->addCounters('+2/+1', 2);
        $this->assertSame([4, 6], $this->size($wall));
    }

    public function testCardsWithTheSameNameAreDiscardedTogether(): void
    {
        $sphinx = $this->creature(0, 5, 6, 'Discard two nonland cards with the same name: Draw four cards.');
        $this->game->players[0]->hand = [];
        $this->hand(0, 'Forest');
        $this->hand(0, 'Forest');
        $this->hand(0, 'Grizzly Bears');
        $this->refused($sphinx);
        $bears = [$this->game->players[0]->hand[2], $this->hand(0, 'Grizzly Bears')];
        $hand = count($this->game->players[0]->hand);
        $this->activate($sphinx);
        $this->assertSame($hand + 2, count($this->game->players[0]->hand));
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), $bears));
    }

    public function testCreaturesWithEnoughPowerAreTapped(): void
    {
        $troll = $this->creature(0, 5, 5, 'Tap any number of untapped creatures you control other than CARDNAME with total power 10 or greater: CARDNAME gets +10/+10 and gains trample until end of turn.');
        $this->creature(0, 4, 4);
        $big = $this->creature(0, 5, 5);
        $this->refused($troll);
        $small = $this->creature(0, 1, 1);
        $this->creature(1, 9, 9);
        $this->activate($troll);
        $this->assertSame([15, 15], $this->size($troll));
        $this->assertTrue($this->game->objects[$big]->tapped);
        $this->assertTrue($this->game->objects[$small]->tapped);
        $this->assertFalse($this->game->objects[$troll]->tapped);
    }

    public function testOneCounterFromEachOfTwoCreatures(): void
    {
        $this->creature(0, 1, 1, 'Whenever CARDNAME attacks, you may remove a +1/+1 counter from each of two creatures you control. If you do, draw a card.');
        $altar = $this->made(0, 'Artifact', 'Remove a +1/+1 counter from each of two creatures you control: You gain 5 life.');
        [$one, $two] = [$this->creature(0, 1, 1), $this->creature(0, 1, 1)];
        $this->game->objects[$one]->addCounters('+1/+1', 3);
        $this->refused($altar);
        $this->game->objects[$two]->addCounters('+1/+1', 1);
        $this->activate($altar);
        $this->assertSame([2, 0], [$this->counters($one, '+1/+1'), $this->counters($two, '+1/+1')]);
        $this->assertSame(25, $this->life(0));
    }

    public function testACardGoesBackToTheLibraryAsACost(): void
    {
        $agent = $this->creature(0, 2, 2, "{T}, Put CARDNAME on the bottom of its owner's library: You gain 3 life.");
        $this->game->objects[$agent]->sick = false;
        $this->activate($agent);
        $this->assertSame($agent, $this->game->players[0]->library[0]);
        $this->lands(0, 'Forest', 2);
        $buried = $this->made(0, 'Creature — Elf', '{1}, Put CARDNAME from your graveyard on the bottom of your library: You gain 4 life.', ['power' => '1', 'toughness' => '1'], GameObject::GRAVEYARD);
        $this->activate($buried);
        $this->assertSame($buried, $this->game->players[0]->library[0]);
        $this->assertSame(27, $this->life(0));
        $still = $this->creature(0, 1, 1, '{1}, Put CARDNAME from your graveyard on the bottom of your library: You gain 4 life.');
        $this->refused($still);
    }

    public function testACardItExiledGoesToAGraveyard(): void
    {
        $maw = $this->creature(0, 4, 5, "If another creature would die, exile it instead.\nPut a card exiled with CARDNAME into its owner's graveyard: CARDNAME gets +2/+2 until end of turn.");
        $elf = $this->creature(1, 1, 1);
        $this->refused($maw);
        $bolt = $this->made(0, 'Instant', 'Destroy target creature.', zone: GameObject::HAND);
        $this->game->cast(0, $bolt, 0, ["o:{$elf}"]);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($elf));
        $this->activate($maw);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($elf));
        $this->assertSame([6, 7], $this->size($maw));
        $this->refused($maw);
    }

    public function testUntappingOthersIsNotPaidWithItself(): void
    {
        $burr = $this->creature(0, 2, 2, '{Q}, Untap two tapped creatures you control: You gain 1 life.');
        $one = $this->creature(0, 1, 1);
        foreach ([$burr, $one] as $id) {
            $this->game->objects[$id]->tapped = true;
            $this->game->objects[$id]->sick = false;
        }
        $this->refused($burr);
        $two = $this->creature(0, 1, 1);
        $this->game->objects[$two]->tapped = true;
        $this->activate($burr);
        $this->assertSame([false, false, false], array_map(fn (int $id) => $this->game->objects[$id]->tapped, [$burr, $one, $two]));
    }

    public function testWhatIsAttachedToACreature(): void
    {
        $sword = fn (int $seat, int $host): int => $this->attached($this->made($seat, 'Artifact — Equipment', 'Equipped creature gets +1/+0.'."\n".'Equip {2}'), $host);
        $ronin = $this->creature(0, 2, 2, 'Sacrifice an Equipment attached to CARDNAME: You gain 2 life.');
        $foe = $this->creature(1, 3, 9);
        $theirs = [$sword(1, $foe), $sword(1, $foe)];
        $this->refused($ronin);
        $mine = $sword(0, $ronin);
        $loose = $this->made(0, 'Artifact — Equipment', 'Equip {2}');
        $this->activate($ronin);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$mine, $loose]));
        $slag = $this->made(0, 'Instant', 'CARDNAME deals 5 damage to target creature. Destroy all Equipment attached to that creature.', zone: GameObject::HAND);
        $this->game->cast(0, $slag, 0, ["o:{$foe}"]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), $theirs));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$foe, $loose]));
    }

    private function attached(int $gear, int $host): int
    {
        $this->game->objects[$gear]->attachedTo = $host;

        return $gear;
    }

    public function testAllAurasOnATargetLand(): void
    {
        $land = $this->battlefield(1, 'Forest');
        $other = $this->battlefield(1, 'Forest');
        $growth = array_map(fn (int $host) => $this->attached($this->made(1, 'Enchantment — Aura', 'Enchant land'), $host), [$land, $other]);
        $strip = $this->made(0, 'Instant', 'Destroy all Auras attached to target land.', zone: GameObject::HAND);
        $this->game->cast(0, $strip, 0, ["o:{$land}"]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), $growth));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($land));
    }

    public function testCardsExiledAreCountedByWhatFollows(): void
    {
        $dead = array_map(fn () => $this->made(0, 'Creature — Elf', '', ['power' => '1', 'toughness' => '1'], GameObject::GRAVEYARD), range(1, 3));
        $foe = $this->creature(1, 3, 3);
        $specter = $this->made(0, 'Creature — Specter', 'When CARDNAME enters, you may exile one or more creature cards from your graveyard. When you do, CARDNAME deals X damage to target creature, where X is the number of cards exiled this way.', ['power' => '3', 'toughness' => '4'], GameObject::HAND);
        $this->game->cast(0, $specter);
        $this->settle();
        $this->word('3');
        $this->aimTrigger("o:{$foe}");
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($foe));
        $this->assertSame(array_fill(0, 3, GameObject::EXILE), array_map($this->zone(...), $dead));
    }

    public function testOneOfTwoWaysToPayOnResolution(): void
    {
        $text = 'When CARDNAME enters, you may sacrifice a Food or pay {2}. When you do, tap target creature an opponent controls.';
        [$one, $two] = [$this->creature(1, 1, 1), $this->creature(1, 1, 1)];
        $this->lands(0, 'Plains', 2);
        $food = $this->made(0, 'Artifact — Food');
        $enters = function () use ($text): void {
            $hobbit = $this->made(0, 'Creature — Halfling', $text, ['power' => '1', 'toughness' => '1'], GameObject::HAND);
            $this->game->cast(0, $hobbit);
            $this->settle();
        };
        $enters();
        $this->answer('accept');
        $this->aimTrigger("o:{$one}");
        $this->assertTrue($this->game->objects[$one]->tapped);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($food));
        // The lands are tapped: only the Food is left to give.
        $enters();
        $this->answer('accept');
        $this->aimTrigger("o:{$two}");
        $this->assertTrue($this->game->objects[$two]->tapped);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($food));
    }

    public function testWhenYouDoAfterACondition(): void
    {
        $uprising = $this->made(0, 'Enchantment', 'At the beginning of your end step, create a 1/1 red Human creature token. Then if you control exactly three permanents, you may sacrifice CARDNAME. When you do, it deals 7 damage to any target.');
        $this->passUntil(Step::End, 1);
        $this->settle();
        $this->assertNull($this->game->choiceAwaiting());
        $this->passUntil(Step::End, 3);
        $this->settle();
        $this->answer('accept');
        $this->aimTrigger('p:1');
        $this->assertSame(13, $this->life(1));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($uprising));
    }

    public function testACounterThatReachesItsNumber(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control enters, put a quest counter on CARDNAME. When you do, if it has two or more quest counters on it, put a +1/+1 counter on target creature you control.');
        $enters = function (): int {
            $elf = $this->made(0, 'Creature — Elf', '', ['power' => '1', 'toughness' => '1'], GameObject::HAND);
            $this->game->cast(0, $elf);
            $this->settle();

            return $elf;
        };
        // With one counter there is nothing to do.
        $elf = $enters();
        $this->assertSame([], $this->game->pendingTriggers);
        $this->assertSame([1, 1], $this->size($elf));
        $enters();
        $this->aimTrigger("o:{$elf}");
        $this->assertSame([2, 2], $this->size($elf));
    }

    public function testWhenYouDoIsAboutTheCreatureThatEntered(): void
    {
        $dragon = $this->creature(0, 1, 1, 'Whenever another creature you control enters, you may pay {X}. When you do, put X +1/+1 counters on that creature.');
        $this->lands(0, 'Forest', 3);
        $elf = $this->made(0, 'Creature — Elf', '', ['power' => '1', 'toughness' => '1'], GameObject::HAND);
        $this->game->cast(0, $elf);
        $this->settle();
        $this->word('2');
        $this->assertSame([3, 3], $this->size($elf));
        $this->assertSame([1, 1], $this->size($dragon));
    }

    public function testWhatIsExiledAsItLeaves(): void
    {
        $dead = $this->made(0, 'Creature — Elf', '', ['power' => '2', 'toughness' => '2'], GameObject::GRAVEYARD);
        $back = $this->made(0, 'Sorcery', 'Return target creature card from your graveyard to the battlefield. If that creature would leave the battlefield, exile it instead of putting it anywhere else.', zone: GameObject::HAND);
        $this->game->cast(0, $back, 0, ["o:{$dead}"]);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($dead));
        $unsummon = $this->made(0, 'Instant', "Return target creature to its owner's hand.", zone: GameObject::HAND);
        $this->game->cast(0, $unsummon, 0, ["o:{$dead}"]);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($dead));
    }
}
