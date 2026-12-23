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
 * A cost paid any number of times, `{0}` paid instead of another cost, and what costs less or can be done sooner.
 *
 * @covers \MTGPocket\Game\ChosenX
 * @covers \MTGPocket\Game\Costs
 * @covers \MTGPocket\Game\Permissions
 * @covers \MTGPocket\Game\StandingText
 */
final class PaidOverTest extends CopyTestCase
{
    private const string FREE_EQUIP = 'You may pay {0} rather than pay the equip cost of the first equip ability you activate each turn.';

    private function inHand(string $text, string $type = 'Sorcery', array $more = [], int $seat = 0): int
    {
        return $this->made($seat, $type, $text, $more + ['manaCost' => '{0}'], GameObject::HAND);
    }

    private function untapped(int $seat = 0): int
    {
        return count(array_filter($this->game->permanents($seat), fn (GameObject $o) => $o->definition()->isLand() && ! $o->tapped));
    }

    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    /** Pays the cost that is asked for so many times, or not at all. */
    private function pays(int $times): void
    {
        $this->assertSame('word', $this->game->decision(0));
        $this->restore();
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], $times === 0 ? 'no' : (string) $times);
        $this->restore();
    }

    /** Intrepid Adversary. */
    public function testPaysAnyNumberOfTimes(): void
    {
        $this->lands(0, 'Plains', 5);
        $text = "When CARDNAME enters, you may pay {1}{W} any number of times. When you pay this cost one or more times, put that many valor counters on CARDNAME.\nCreatures you control get +1/+1 for each valor counter on CARDNAME.";
        $first = $this->does($text, [], 0, [], 'Creature — Human Scout');
        $this->pays(2);
        $this->settle();
        $this->assertSame([2, 1, 4], [$this->counters($first, 'valor'), $this->untapped(), $this->game->power($this->game->objects[$first])]);
        $second = $this->does($text, [], 0, [], 'Creature — Human Scout');
        $this->assertNull($this->game->choiceAwaiting(), 'One Plains does not pay {1}{W}.');
        $this->assertSame(0, $this->counters($second, 'valor'));
    }

    /** Tainted Adversary, declined. */
    public function testPaysItNotEvenOnce(): void
    {
        $this->lands(0, 'Swamp', 3);
        $id = $this->does('When CARDNAME enters, you may pay {2}{B} any number of times. When you pay this cost one or more times, put that many +1/+1 counters on CARDNAME, then create twice that many 2/2 black Zombie creature tokens.', [], 0, [], 'Creature — Zombie');
        $this->pays(0);
        $this->settle();
        $this->assertSame([0, 3, []], [$this->counters($id), $this->untapped(), $this->tokens(0)]);
    }

    /** Primal Adversary: as many targets as it was paid times, chosen once it is paid. */
    public function testTargetsAsManyAsPaid(): void
    {
        $lands = $this->lands(0, 'Forest', 5);
        $id = $this->does('When CARDNAME enters, you may pay {1}{G} any number of times. When you pay this cost one or more times, put that many +1/+1 counters on CARDNAME, then up to that many target lands you control become 3/3 Wolf creatures with haste that are still lands.', [], 0, [], 'Creature — Wolf');
        $this->pays(2);
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$lands[0]}", "o:{$lands[1]}", "o:{$lands[2]}"]));
        $this->game->chooseTriggerTargets(0, ["o:{$lands[0]}", "o:{$lands[1]}"]);
        $this->settle();
        $this->assertSame(2, $this->counters($id));
        $this->assertSame([3, true, false], [$this->game->power($this->game->objects[$lands[0]]), $this->game->isCreature($this->game->objects[$lands[1]]), $this->game->isCreature($this->game->objects[$lands[2]])]);
    }

    /** Bruenor Battlehammer. */
    public function testTheFirstEquipIsFree(): void
    {
        $this->made(0, 'Artifact', self::FREE_EQUIP);
        [$one, $two] = [$this->bear(0), $this->bear(0, 'Other')];
        $sword = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +1/+0.\nEquip {3}");
        $this->game->activate(0, $sword, 0, ["o:{$one}"]);
        $this->settle();
        $this->assertSame($one, $this->game->objects[$sword]->attachedTo);
        $this->rejects(fn () => $this->game->activate(0, $sword, 0, ["o:{$two}"]));
        $this->lands(0, 'Mountain', 3);
        $this->game->activate(0, $sword, 0, ["o:{$two}"]);
        $this->settle();
        $this->assertSame([$two, 0], [$this->game->objects[$sword]->attachedTo, $this->untapped()]);
    }

    /** Leonin Shikari, and Forge Anew on another's turn. */
    public function testEquipsAsAnInstant(): void
    {
        $bear = $this->bear(0);
        $sword = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +1/+0.\nEquip {0}");
        $this->passUntil(Step::BeginCombat);
        $this->rejects(fn () => $this->game->activate(0, $sword, 0, ["o:{$bear}"]));
        $mine = $this->made(0, 'Enchantment', 'During your turn, you may activate equip abilities any time you could cast an instant.');
        $this->game->activate(0, $sword, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame($bear, $this->game->objects[$sword]->attachedTo);
        $this->passUntil(Step::Upkeep, 2);
        $this->game->pass(1);
        $this->rejects(fn () => $this->game->activate(0, $sword, 0, ["o:{$bear}"]));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($mine));
    }

    /** New Perspectives. */
    public function testCyclesForNothingWithAFullHand(): void
    {
        $this->made(0, 'Enchantment', 'As long as you have seven or more cards in hand, you may pay {0} rather than pay cycling costs.');
        while (count($this->game->players[0]->hand) > 4) {
            $this->game->players[0]->library[] = array_pop($this->game->players[0]->hand);
        }
        $card = $this->inHand('Cycling {4}', 'Creature — Beast');
        $this->rejects(fn () => $this->game->cycle(0, $card));
        for ($i = count($this->game->players[0]->hand); $i < 7; $i++) {
            $this->inHand('You gain 1 life.');
        }
        $this->game->cycle(0, $card);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($card));
    }

    /** As Foretold: one spell each turn, up to as much as it has counters. */
    public function testCastsOneSpellEachTurnForNothing(): void
    {
        $rule = $this->made(0, 'Enchantment', 'Once each turn, you may pay {0} rather than pay the mana cost for a spell you cast with mana value X or less, where X is the number of time counters on this enchantment.');
        $this->game->objects[$rule]->addCounters('time', 2);
        $small = [$this->inHand('You gain 1 life.', more: ['manaCost' => '{1}{W}']), $this->inHand('You gain 1 life.', more: ['manaCost' => '{1}{W}'])];
        $big = $this->inHand('You gain 5 life.', more: ['manaCost' => '{2}{W}']);
        $this->rejects(fn () => $this->game->cast(0, $big, 0, [], 'mf'));
        $this->game->cast(0, $small[0], 0, [], 'mf');
        $this->settle();
        $this->assertSame(21, $this->life(0));
        $this->rejects(fn () => $this->game->cast(0, $small[1], 0, [], 'mf'));
    }

    /** Charred Foyer and Tlincalli Hunter: only what may be cast from exile anyway, and only of its kind. */
    public function testCastsFromExileForNothing(): void
    {
        $this->made(0, 'Enchantment', 'Once each turn, you may pay {0} rather than pay the mana cost for a creature spell you cast from exile.');
        $elf = $this->made(0, 'Creature — Elf', '', ['manaCost' => '{4}{G}'], GameObject::LIBRARY);
        $this->does('Exile the top card of your library. You may play it this turn.');
        $this->assertSame(GameObject::EXILE, $this->zone($elf));
        $spell = $this->made(0, 'Sorcery', 'You gain 5 life.', ['manaCost' => '{4}{G}'], GameObject::LIBRARY);
        $this->does('Exile the top card of your library. You may play it this turn.');
        $stays = $this->made(0, 'Creature — Elf', '', ['manaCost' => '{4}{G}'], GameObject::EXILE);
        foreach ([$spell, $stays] as $no) {
            $this->rejects(fn () => $this->game->cast(0, $no, 0, [], 'mf'));
        }
        $this->game->cast(0, $elf, 0, [], 'mf');
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($elf));
    }

    /** Kentaro, the Smiling Cat: any mana pays for a Samurai. */
    public function testPaysTheManaValueInstead(): void
    {
        $this->made(0, 'Creature — Cat', "You may pay {X} rather than pay the mana cost for Samurai spells you cast, where X is that spell's mana value.");
        $samurai = $this->inHand('', 'Creature — Human Samurai', ['manaCost' => '{W}{W}']);
        $human = $this->inHand('', 'Creature — Human', ['manaCost' => '{W}{W}']);
        $this->lands(0, 'Mountain', 4);
        $ways = array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $samurai), 'how');
        $this->assertCount(1, $ways);
        $this->rejects(fn () => $this->game->cast(0, $human));
        $this->game->cast(0, $samurai, 0, [], $ways[0]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 2], [$this->zone($samurai), $this->untapped()]);
    }

    /** Doc Aurlock, and Cosmos Charger on another's turn. */
    public function testPlottingAndForetellingCostLess(): void
    {
        $plotted = $this->inHand("You gain 1 life.\nPlot {2}{G}");
        $foretold = $this->inHand("You gain 1 life.\nForetell {G}");
        $this->lands(0, 'Forest', 2);
        $this->rejects(fn () => $this->game->plot(0, $plotted));
        $this->made(0, 'Creature — Bear', "Plotting cards from your hand costs {2} less.\nForetelling cards from your hand costs {1} less and can be done on any player's turn.");
        $this->game->plot(0, $plotted);
        $this->assertSame([GameObject::EXILE, 1], [$this->zone($plotted), $this->untapped()]);
        $this->passUntil(Step::Upkeep, 2);
        $this->game->pass(1);
        $this->game->foretell(0, $foretold);
        $this->assertSame([GameObject::EXILE, 0], [$this->zone($foretold), $this->untapped()]);
    }

    /** Luxurious Locomotive. */
    public function testCrewsOnlyOnceEachTurn(): void
    {
        $this->bear(0);
        $this->bear(0, 'Other');
        $car = $this->made(0, 'Artifact — Vehicle', "Whenever CARDNAME attacks, create a Treasure token for each creature that crewed it this turn.\nCrew 1. Activate only once each turn.", ['power' => '6', 'toughness' => '5']);
        $this->game->activate(0, $car, 0);
        $this->settle();
        $this->assertTrue($this->game->isCreature($this->game->objects[$car]));
        $this->rejects(fn () => $this->game->activate(0, $car, 0));
    }

    /** Blademane Baku, whose bonus is twice what it is paid. */
    public function testGetsTwiceForEachCounterRemoved(): void
    {
        $id = $this->bear(0, 'Baku', '{1}, Remove X ki counters from CARDNAME: For each counter removed, CARDNAME gets +2/+0 until end of turn.');
        $this->game->objects[$id]->addCounters('ki', 3);
        $this->lands(0, 'Forest', 1);
        $this->game->activate(0, $id, 0, [], 2);
        $this->settle();
        $this->assertSame([6, 1], [$this->game->power($this->game->objects[$id]), $this->counters($id, 'ki')]);
    }
}
