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
 * Cards that are suspended by an effect, time counters that come off or go
 * on, abilities of a suspended card, and cards in exile that are targeted,
 * returned, counted or waited for.
 *
 * @covers \MTGPocket\Game\SuspendText
 * @covers \MTGPocket\Game\Suspending
 * @covers \MTGPocket\Game\ExileText
 * @covers \MTGPocket\Game\Exiled
 */
final class SuspendingTest extends CopyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->game->setAutoPass(0, false);
        $this->game->setAutoPass(1, false);
    }

    /** A card in exile, suspended with time counters when there are any. */
    private function exiled(int $seat, string $name, int $time = 0, string $text = '', string $type = 'Creature — Bear', array $more = []): int
    {
        $id = $this->bear($seat, $name, $text, $more, $type, GameObject::EXILE);
        if ($time > 0) {
            $this->game->objects[$id]->exiledBy = 'suspend';
            $this->game->objects[$id]->addCounters('time', $time);
        }

        return $id;
    }

    /** @return array{0: string|null, 1: int} How a card is kept in exile, and its time counters. */
    private function waits(int $id): array
    {
        return [$this->game->objects[$id]->exiledBy, $this->game->objects[$id]->counter('time')];
    }

    /** Passes until a card is offered to a player to be cast. */
    private function untilOffered(): void
    {
        for ($i = 0; $i < 9 && ($this->game->stack[0]['effects'][0]['type'] ?? null) !== 'offered'; $i++) {
            $this->resolveOne();
        }
        $this->restore();
        $this->assertSame('offered', $this->game->stack[0]['effects'][0]['type'] ?? null);
    }

    /** Something is no legal target of a free instant with a text. */
    private function cantAim(string $text, int $at): void
    {
        $id = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $id, 0, ["o:{$at}"]));
    }

    /** How a player could cast a card now. */
    private function waysToCast(int $seat, int $id): array
    {
        return array_values(array_filter(array_column(array_filter($this->game->plays($seat), fn (array $play) => $play['id'] === $id), 'how')));
    }

    public function testASpellThatComesBack(): void
    {
        $blade = $this->does("CARDNAME deals 2 damage to any target. Exile CARDNAME with three time counters on it.\nSuspend 3—{2}{R}", [$this->bear(1, 'Foe')]);
        $this->assertSame([GameObject::EXILE, ['suspend', 3]], [$this->zone($blade), $this->waits($blade)]);
        $this->passUntil(Step::Draw, 3);
        $this->assertSame(['suspend', 2], $this->waits($blade));
        $this->passUntil(Step::Upkeep, 7);
        $this->assertSame(['suspended', 0], $this->waits($blade));
        $this->game->cast(0, $blade, 0, ['p:1'], 'sp');
        $this->settle();
        $this->assertSame([18, ['suspend', 3]], [$this->life(1), $this->waits($blade)]);
    }

    public function testAnotherCardIsSuspended(): void
    {
        [$foe, $token] = [$this->bear(1, 'Foe'), $this->tokenOf(1)];
        $text = "Exile target creature and put two time counters on it. If it doesn't have suspend, it gains suspend.";
        $this->does($text, [$foe]);
        $this->assertSame([GameObject::EXILE, ['suspend', 2]], [$this->zone($foe), $this->waits($foe)]);
        // A token is gone.
        $this->does($text, [$token]);
        $this->assertSame(GameObject::GONE, $this->zone($token));
        // It comes off in its owner's upkeep, not in that of who suspended it.
        $this->passUntil(Step::Draw, 2);
        $this->assertSame(['suspend', 1], $this->waits($foe));
        $this->passUntil(Step::Draw, 3);
        $this->assertSame(['suspend', 1], $this->waits($foe));
        $this->passUntil(Step::Upkeep, 4);
        $this->game->cast(1, $foe, 0, [], 'sp');
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 1, true], [$this->zone($foe), $this->game->objects[$foe]->controller, $this->game->hasKeyword($this->game->objects[$foe], 'haste')]);
    }

    private function tokenOf(int $seat): int
    {
        $id = $this->made(0, 'Sorcery', 'Target player creates a 1/1 white Soldier creature token.', [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ["p:{$seat}"]);
        $this->settle();

        return $this->tokens($seat)[0]->id;
    }

    /** The last one is removed by a spell, in no one's upkeep: its owner is offered it at once. */
    public function testTheLastCounterIsRemoved(): void
    {
        [$mine, $theirs, $free] = [$this->exiled(0, 'Mine', 2), $this->exiled(1, 'Theirs', 3), $this->exiled(1, 'Free')];
        $permanent = $this->made(1, 'Artifact', '', ['name' => 'Clock']);
        $this->game->objects[$permanent]->addCounters('time', 3);
        $text = 'Remove two time counters from target permanent or suspended card.';
        $spell = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->assertEqualsCanonicalizing(["o:{$mine}", "o:{$theirs}", "o:{$permanent}"], $this->game->targetOptions(0, 'oneof{permanent // suspended}'));
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$free}"]));
        $this->does($text, [$permanent]);
        $this->does($text, [$theirs]);
        $this->assertSame([1, ['suspend', 1]], [$this->game->objects[$permanent]->counter('time'), $this->waits($theirs)]);

        $this->game->cast(0, $spell, 0, ["o:{$mine}"]);
        $this->untilOffered();
        $how = $this->waysToCast(0, $mine);
        $this->assertCount(1, $how);
        $this->game->cast(0, $mine, 0, [], $how[0]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($mine), $this->game->hasKeyword($this->game->objects[$mine], 'haste')]);
    }

    public function testTheirsIsOfferedToThem(): void
    {
        $theirs = $this->exiled(1, 'Theirs', 1);
        $spell = $this->made(0, 'Instant', 'Remove a time counter from target permanent or suspended card.', [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ["o:{$theirs}"]);
        $this->untilOffered();
        $this->assertSame([], $this->waysToCast(0, $theirs));
        // Not cast now, it stays in exile for good.
        $this->settle();
        $this->assertSame([GameObject::EXILE, ['suspended', 0]], [$this->zone($theirs), $this->waits($theirs)]);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([], $this->waysToCast(1, $theirs));
    }

    /** The last time counter of something with vanishing. */
    public function testVanishing(): void
    {
        $ghost = $this->bear(1, 'Ghost', "Vanishing 3\nWhen CARDNAME dies, you gain 3 life.");
        $this->does('Remove two time counters from target permanent or suspended card.', [$ghost]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($ghost));
        $this->does('Remove two time counters from target permanent or suspended card.', [$ghost]);
        $this->assertSame([GameObject::GRAVEYARD, 23], [$this->zone($ghost), $this->life(1)]);
    }

    public function testMoreTimeForEach(): void
    {
        [$mine, $theirs, $free] = [$this->exiled(0, 'Mine', 1), $this->exiled(1, 'Theirs', 2), $this->exiled(0, 'Free')];
        [$clock, $rock] = [$this->made(1, 'Artifact', '', ['name' => 'Clock']), $this->made(1, 'Artifact', '', ['name' => 'Rock'])];
        $this->game->objects[$clock]->addCounters('time', 1);
        $this->does('Put two time counters on each permanent with a time counter on it and each suspended card.');
        $this->assertSame([3, 4, 0, 3, 0], array_map(fn (int $id) => $this->game->objects[$id]->counter('time'), [$mine, $theirs, $free, $clock, $rock]));
        $this->cantAim('Put two time counters on target permanent with a time counter on it or suspended card.', $rock);
    }

    public function testBouncedFromExile(): void
    {
        [$theirs, $land] = [$this->exiled(1, 'Theirs', 2), $this->made(1, 'Land', '', ['name' => 'Moor'])];
        $text = "Return target nonland permanent or suspended card to its owner's hand.";
        $this->does($text, [$theirs]);
        $this->assertSame([GameObject::HAND, 0], [$this->zone($theirs), $this->game->objects[$theirs]->counter('time')]);
        $this->cantAim($text, $land);
    }

    /** What a suspended card does itself, which it does nowhere else. */
    public function testAbilitiesOfASuspendedCard(): void
    {
        $text = "Suspend 9—{0}\nWhenever an opponent casts a spell, if CARDNAME is suspended, remove a time counter from it.\nSacrifice a creature: Remove a time counter from CARDNAME. Activate only if CARDNAME is suspended.";
        [$kraken, $here] = [$this->exiled(1, 'Kraken', 3, $text), $this->bear(1, 'Here', $text)];
        $this->game->objects[$here]->addCounters('time', 3);
        $this->does('Draw a card.');
        $this->assertSame([2, 3], [$this->game->objects[$kraken]->counter('time'), $this->game->objects[$here]->counter('time')]);
        $this->game->pass(0);
        $this->assertSame([[$kraken, 0]], $this->game->activatableAbilities(1));
        $this->rejects(fn () => $this->game->activate(1, $here, 0, []));
        $this->game->activate(1, $kraken, 0, []);
        $this->settle();
        $this->assertSame([1, GameObject::GRAVEYARD], [$this->game->objects[$kraken]->counter('time'), $this->zone($here)]);
        $this->assertSame([], $this->game->activatableAbilities(1));
    }

    public function testCounteredForAWhile(): void
    {
        $spell = $this->made(1, 'Instant', 'You gain 5 life.', ['name' => 'Rest'], GameObject::HAND);
        $delay = $this->made(0, 'Instant', "Counter target spell. If the spell is countered this way, exile it with three time counters on it instead of putting it into its owner's graveyard. If it doesn't have suspend, it gains suspend.", [], GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $spell);
        $this->game->pass(1);
        $this->game->cast(0, $delay, 0, ["s:{$this->game->stack[0]['id']}"]);
        $this->settle();
        $this->assertSame([20, GameObject::EXILE, ['suspend', 3]], [$this->life(1), $this->zone($spell), $this->waits($spell)]);
    }

    public function testWhenItDiesAndFromTheHand(): void
    {
        $body = $this->bear(0, 'Body', 'When CARDNAME dies, exile it with three time counters on it and it gains suspend.');
        $this->does('Destroy target creature.', [$body]);
        $this->assertSame([GameObject::EXILE, ['suspend', 3]], [$this->zone($body), $this->waits($body)]);

        $seer = $this->bear(0, 'Seer', "Exile a nonland card from your hand: Put four time counters on the exiled card. If it doesn't have suspend, it gains suspend.");
        $card = $this->bear(0, 'Card', '', [], 'Creature — Bear', GameObject::HAND);
        $this->game->activate(0, $seer, 0, []);
        $this->settle();
        $this->assertSame([GameObject::EXILE, ['suspend', 4]], [$this->zone($card), $this->waits($card)]);
    }

    public function testTargetsInExile(): void
    {
        [$mine, $theirs] = [$this->exiled(0, 'Mine', 0, 'Flashback {2}', 'Sorcery'), $this->exiled(1, 'Theirs', 0, 'Flashback {2}', 'Sorcery')];
        [$plain, $hidden] = [$this->exiled(0, 'Plain'), $this->exiled(1, 'Hidden')];
        $this->game->objects[$hidden]->exiledBy = 'face down';
        $grave = $this->made(0, 'Instant', '', ['name' => 'Grave'], GameObject::GRAVEYARD);
        foreach ([$theirs, $plain, $grave] as $no) {
            $this->cantAim('Return target exiled card with flashback you own to your hand.', $no);
        }
        $both = 'Return target instant or sorcery card from your graveyard or exiled card with flashback you own to your hand.';
        $this->cantAim($both, $plain);
        $this->does($both, [$grave]);
        $this->does($both, [$mine]);
        $this->assertSame([GameObject::HAND, GameObject::HAND], [$this->zone($mine), $this->zone($grave)]);

        $this->cantAim("Put target face-up exiled card into its owner's graveyard.", $hidden);
        $this->does("Put target face-up exiled card into its owner's graveyard.", [$theirs]);
        $this->assertSame([$theirs], $this->game->players[1]->graveyard);

        $sweeper = $this->bear(0, 'Sweeper', 'When CARDNAME enters, choose target face-up exiled card. Its owner shuffles it into their library.', ['manaCost' => '{0}'], 'Creature — Elf', GameObject::HAND);
        $this->game->cast(0, $sweeper);
        $this->resolveOne();
        $this->game->chooseTriggerTargets(0, ["o:{$plain}"]);
        $this->settle();
        $this->assertContains($plain, $this->game->players[0]->library);
    }

    /** Which cards a permanent exiled: a target among them, each other one, and what is done to those that return. */
    public function testCardsExiledWithIt(): void
    {
        $cube = $this->bear(0, 'Cube', "{X}: Put target creature card with mana value X exiled with CARDNAME into its owner's graveyard.\n{0}: Put all creature cards exiled with CARDNAME onto the battlefield under your control. They gain decayed.\n{1}: Return a creature card exiled with CARDNAME to the battlefield under your control. Return each other card exiled with CARDNAME to its owner's hand.", [], 'Creature — Ooze');
        $with = function (string $name, array $more = []) use ($cube): int {
            $id = $this->exiled(1, $name, 0, '', 'Creature — Bear', $more);
            $this->game->objects[$id]->exiledWith = ['id' => $cube, 'incarnation' => $this->game->objects[$cube]->incarnation, 'turn' => 1];

            return $id;
        };
        [$two, $three, $not] = [$with('Two'), $with('Three', ['manaCost' => '{2}{G}']), $this->exiled(1, 'Not')];
        $this->lands(0, 'Forest', 4);
        $this->assertSame([["o:{$two}"], ["o:{$three}"]], [$this->game->targetOptions(0, 'inexile&linked&card:creature&card:mv_le_2', null, $cube), $this->game->targetOptions(0, 'inexile&linked&card:creature&card:mv_ge_3', null, $cube)]);
        $this->game->activate(0, $cube, 0, ["o:{$two}"], 2);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::EXILE], [$this->zone($two), $this->zone($three)]);

        $this->game->activate(0, $cube, 1, []);
        $this->settle();
        $this->assertSame([0, true, GameObject::EXILE], [$this->game->objects[$three]->controller, $this->game->hasKeyword($this->game->objects[$three], 'decayed'), $this->zone($not)]);

        [$four, $five] = [$with('Four'), $with('Five')];
        $this->game->activate(0, $cube, 2, []);
        $this->settle();
        $this->answer($five);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND, GameObject::EXILE], [$this->zone($five), $this->zone($four), $this->zone($not)]);
    }

    /** `Whenever one or more cards are put into exile …`, from where and when. */
    public function testCardsPutIntoExile(): void
    {
        $any = $this->bear(0, 'Any', 'Whenever one or more cards are put into exile during your turn, put a +1/+1 counter on CARDNAME. This ability triggers only once each turn.');
        $from = $this->bear(0, 'From', 'Whenever one or more cards are put into exile from your library and/or your graveyard, put a +1/+1 counter on CARDNAME.');
        $gone = $this->bear(0, 'Gone', 'Whenever another creature you control dies or is put into exile, you gain 1 life.');
        $buried = [$this->made(0, 'Instant', '', ['name' => 'One'], GameObject::GRAVEYARD), $this->made(0, 'Instant', '', ['name' => 'Two'], GameObject::GRAVEYARD)];
        $count = fn (): array => array_map(fn (int $id) => $this->game->objects[$id]->counter('+1/+1'), [$any, $from]);
        $this->does('Exile all graveyards.');
        $this->assertSame([[1, 1], GameObject::EXILE], [$count(), $this->zone($buried[1])]);
        $this->does('Exile target creature.', [$this->bear(1, 'Foe')]);
        $this->assertSame([[1, 1], 20], [$count(), $this->life(0)]);
        $this->does('Exile the top two cards of your library.');
        $this->assertSame([1, 2], $count());
        $this->does('Exile target creature.', [$this->bear(0, 'Friend')]);
        $this->does('Destroy target creature.', [$this->bear(0, 'Pal')]);
        $this->assertSame(22, $this->life(0));
    }

    public function testCardsInExileThatCount(): void
    {
        $god = $this->bear(0, 'God', 'CARDNAME gets +1/+1 for each foretold card you own in exile.');
        $this->exiled(0, 'Plain');
        $told = $this->exiled(0, 'Told');
        $this->game->objects[$told]->exiledBy = 'foretell';
        $this->assertSame(3, $this->game->power($this->game->objects[$god]));
        $this->exiled(1, 'Big', 0, '', 'Creature — Wurm', ['manaCost' => '{4}{G}']);
        $worm = $this->does('CARDNAME enters with a number of +1/+1 counters on it equal to the greatest mana value among cards in exile.', [], 0, [], 'Creature — Eldrazi');
        $this->assertSame(5, $this->game->objects[$worm]->counter('+1/+1'));
    }

    /** `a card that has an Adventure that player owns from exile` is chosen, or not. */
    public function testOneOfTheirsFromExile(): void
    {
        [$karn, $silver] = [$this->made(0, 'Artifact', "{0}: Put a card you own with a silver counter on it from exile into your hand.", ['name' => 'Tool']), $this->exiled(0, 'Silver')];
        $this->exiled(0, 'Dull');
        $this->game->objects[$silver]->addCounters('silver', 1);
        $this->game->activate(0, $karn, 0, []);
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($silver));

        [$one, $two] = [$this->exiled(1, 'One'), $this->exiled(1, 'Two')];
        $veiled = $this->exiled(1, 'Veiled');
        $this->game->objects[$veiled]->exiledBy = 'face down';
        $id = $this->made(0, 'Sorcery', 'Target opponent loses 1 life. You may put a face-up exiled card they own into their graveyard.', [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ['p:1']);
        $this->settle();
        $this->rejects(fn () => $this->answer($veiled));
        $this->answer($two);
        $this->assertSame([[$two], GameObject::EXILE], [$this->game->players[1]->graveyard, $this->zone($one)]);
    }
}
