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
 * Wordings that one card or two have, each read by the family it belongs to:
 * what can't be sacrificed, zones that are exchanged, targets of an
 * opponent's choice, spells that can't be countered by some colors, and the like.
 *
 * @covers \MTGPocket\Game\StandingText
 * @covers \MTGPocket\Game\Standing
 * @covers \MTGPocket\Game\OutcomeText
 * @covers \MTGPocket\Game\ThoseText
 * @covers \MTGPocket\Game\WordingText
 */
final class StubbornWordingsTest extends CopyTestCase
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

    private function attacks(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    private function damageIsDealt(array $blocks = []): void
    {
        while ($this->game->decision(1) !== 'block') {
            $this->game->pass($this->game->priority);
        }
        $this->game->declareBlockers(1, $blocks);
        $this->settle();
        $this->passUntil(Step::PostcombatMain);
        $this->restore();
    }

    /** A free spell of the first player, aimed at a player. */
    private function aims(int $seat, string $text, string $type = 'Sorcery'): void
    {
        $this->game->cast(0, $this->made(0, $type, $text, [], GameObject::HAND), 0, ["p:{$seat}"]);
        $this->settle();
    }

    /** The other player casts a free instant. */
    private function theyDo(string $text, array $targets = [], array $more = []): int
    {
        $id = $this->made(1, 'Instant', $text, $more, GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $id, 0, $targets);

        return $id;
    }

    /** `CARDNAME can't be sacrificed.`: not for a cost, and not by an effect. */
    public function testWhatCannotBeSacrificed(): void
    {
        $altar = $this->made(0, 'Artifact', 'Sacrifice a creature: You gain 1 life.');
        $stuck = $this->bear(0, 'Stuck', "CARDNAME can't be sacrificed.");
        $this->rejects(fn () => $this->game->activate(0, $altar, 0));
        $this->does('Each player sacrifices a creature.');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($stuck));
        $free = $this->bear(0, 'Free');
        $this->does('Each player sacrifices a creature.');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($stuck), $this->zone($free)]);
    }

    /** `You can't sacrifice Treasure tokens.` */
    public function testTreasureTokensThatCannotBeSacrificed(): void
    {
        $quark = $this->bear(0, 'Quark', "You can't sacrifice Treasure tokens.");
        $this->does('Create a Treasure token.');
        $treasure = $this->tokens(0)[0]->id;
        $spell = $this->made(0, 'Sorcery', 'You gain 1 life.', ['manaCost' => '{1}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell));
        $this->does('Destroy target creature.', [$quark]);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertNotSame(GameObject::BATTLEFIELD, ($this->game->objects[$treasure] ?? null)?->zone);
    }

    /** Alexios: `can't attack its owner`, but whoever else has it may. */
    public function testWhatCannotAttackItsOwner(): void
    {
        $alexios = $this->bear(1, 'Alexios', "CARDNAME attacks each combat if able, can't be sacrificed, and can't attack its owner.");
        $this->does('Gain control of target creature. Untap that creature. It gains haste until end of turn.', [$alexios]);
        $this->assertSame([], $this->game->attackCandidates());
        $mine = $this->bear(0, 'Mine', 'CARDNAME can\'t attack its owner.');
        $this->assertSame([$mine], $this->game->attackCandidates());
    }

    /** Shay Cormac: what loses ward and protection. */
    public function testWhatLosesWardAndProtection(): void
    {
        $warded = $this->bear(1, 'Warded', "Ward {2}\nProtection from red");
        $source = $this->made(0, 'Enchantment', '{0}: Permanents your opponents control lose hexproof, indestructible, protection, shroud, and ward until end of turn.');
        $shot = $this->made(0, 'Sorcery', 'Destroy target creature.', ['colors' => ['R']], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $shot, 0, ["o:{$warded}"]));
        $this->game->activate(0, $source, 0);
        $this->settle();
        $this->restore();
        $this->game->cast(0, $shot, 0, ["o:{$warded}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($warded));
    }

    /** Porphyry Nodes: one of those that tie, of its controller's choice. */
    public function testOneOfTheWeakestIsChosen(): void
    {
        $small = [$this->bear(0, 'One', '', ['power' => '1']), $this->bear(1, 'Two', '', ['power' => '1'])];
        $big = $this->bear(1, 'Three');
        $this->does("Destroy the creature with the least power. It can't be regenerated. If two or more creatures are tied for least power, you choose one of them.");
        $this->rejects(fn () => $this->answer($big));
        $this->restore();
        $this->answer($small[1]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$small[0], $small[1], $big]));
    }

    /** Mordenkainen and Harness Infinity: whole zones change places. */
    public function testHandAndGraveyardChangePlaces(): void
    {
        $hand = $this->bear(0, 'Held', zone: GameObject::HAND);
        $buried = $this->bear(0, 'Buried', zone: GameObject::GRAVEYARD);
        $spell = $this->does('Exchange your hand and graveyard.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], [$this->zone($hand), $this->zone($buried)]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($spell));
        $this->restore();
    }

    /** Zimone, All-Questioning: a prime number of lands. */
    public function testAPrimeNumberOfLands(): void
    {
        $reads = fn (): bool => (new \ReflectionMethod($this->game, 'conditionMet'))->invoke($this->game, 'parity prime board you {land}', reset($this->game->objects), 0);
        $primes = [];
        foreach (range(1, 12) as $n) {
            $this->lands(0, 'Forest', 1);
            if ($reads()) {
                $primes[] = $n;
            }
        }
        $this->assertSame([2, 3, 5, 7, 11], $primes);
    }

    /** Suppress what the Spot leaves behind: its own card goes under the library, what it exiled comes back. */
    public function testWhatIsPutUnderTheLibraryPaysForWhatFollows(): void
    {
        $spot = $this->bear(0, 'Spot', "When CARDNAME dies, put him on the bottom of his owner's library. If you do, draw a card.");
        $this->bear(0, 'Top', zone: GameObject::LIBRARY);
        $this->does('Destroy target creature.', [$spot]);
        $this->assertSame([GameObject::LIBRARY, 1], [$this->zone($spot), count($this->game->players[0]->hand)]);
        $this->assertSame($spot, $this->game->players[0]->library[0]);
        // It was exiled before it could be put there.
        $gone = $this->bear(0, 'Gone', "When CARDNAME dies, put him on the bottom of his owner's library. If you do, draw a card.");
        $exile = $this->made(0, 'Instant', "Exile target player's graveyard.", [], GameObject::HAND);
        $kill = $this->made(0, 'Instant', 'Destroy target creature.', [], GameObject::HAND);
        $this->game->cast(0, $kill, 0, ["o:{$gone}"]);
        $this->resolveOne();
        $this->game->cast(0, $exile, 0, ['p:0']);
        $this->settle();
        $this->assertSame([GameObject::EXILE, 1], [$this->zone($gone), count($this->game->players[0]->hand)]);
    }

    /** Dream Leash and Enthralling Hold: only the choice as it is cast is limited. */
    public function testOnlyTappedAsItIsCast(): void
    {
        $hold = $this->made(0, 'Enchantment — Aura', "Enchant creature\nYou can't choose an untapped creature as CARDNAME's target as you cast it.\nYou control enchanted creature.", [], GameObject::HAND);
        $theirs = $this->bear(1);
        $this->rejects(fn () => $this->game->cast(0, $hold, 0, ["o:{$theirs}"]));
        $this->does('Tap target creature.', [$theirs]);
        $this->game->cast(0, $hold, 0, ["o:{$theirs}"]);
        $this->settle();
        $this->does('Untap target creature.', [$theirs]);
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($hold), $this->game->objects[$theirs]->controller]);
    }

    /** Autumn's Veil: blue and black spells can't counter, others can. */
    public function testCounteredOnlyByOtherColors(): void
    {
        $bear = $this->bear(0);
        $this->does("Spells you control can't be countered by blue or black spells this turn, and creatures you control can't be the targets of blue or black spells this turn.", type: 'Instant');
        foreach (['U' => 1, 'R' => 0] as $color => $gained) {
            $spell = $this->made(0, 'Instant', 'You gain 1 life.', [], GameObject::HAND);
            $before = $this->life(0);
            $this->game->cast(0, $spell);
            $this->theyDo('Counter target spell.', ['s:'.$this->game->stack[0]['id']], ['colors' => [$color]]);
            $this->settle();
            $this->assertSame($before + $gained, $this->life(0), $color);
        }
        $blue = $this->made(1, 'Instant', 'Destroy target creature.', ['colors' => ['U']], GameObject::HAND);
        $this->game->pass(0);
        $this->rejects(fn () => $this->game->cast(1, $blue, 0, ["o:{$bear}"]));
    }

    /** Second Guess: the second spell of the turn, whoever cast the first. */
    public function testTheSecondSpellOfTheTurn(): void
    {
        $first = $this->made(0, 'Instant', 'You gain 1 life.', [], GameObject::HAND);
        $second = $this->made(0, 'Instant', 'You gain 5 life.', [], GameObject::HAND);
        $guess = $this->made(1, 'Instant', "Counter target spell that's the second spell cast this turn.", [], GameObject::HAND);
        $this->game->cast(0, $first);
        $this->game->cast(0, $second);
        $this->game->pass(0);
        $on = array_column($this->game->stack, 'id', 'object');
        $this->rejects(fn () => $this->game->cast(1, $guess, 0, ["s:{$on[$first]}"]));
        $this->restore();
        $this->game->cast(1, $guess, 0, ["s:{$on[$second]}"]);
        $this->settle();
        $this->assertSame(21, $this->life(0));
    }

    /** Mausoleum Turnkey: an opponent chooses which card. */
    public function testAnOpponentChoosesTheTarget(): void
    {
        $cards = [$this->bear(0, 'Good', zone: GameObject::GRAVEYARD), $this->bear(0, 'Bad', zone: GameObject::GRAVEYARD)];
        $spell = $this->made(0, 'Creature — Ogre', "When CARDNAME enters, return target creature card of an opponent's choice from your graveyard to your hand.", ['power' => '3', 'toughness' => '3'], GameObject::HAND);
        $this->game->cast(0, $spell);
        while ($this->game->triggerAwaitingTargets() === null) {
            $this->game->pass($this->game->priority);
        }
        $this->restore();
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$cards[0]}"]));
        $this->game->chooseTriggerTargets(1, ["o:{$cards[1]}"]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], [$this->zone($cards[0]), $this->zone($cards[1])]);
    }

    /** Dream Salvage and Cruel Calculations: what the target lost this turn. */
    public function testWhatTheTargetLostThisTurn(): void
    {
        foreach (range(1, 9) as $n) {
            $this->bear(0, "Mine {$n}", zone: GameObject::LIBRARY);
            $this->bear(1, "Theirs {$n}", zone: GameObject::LIBRARY);
        }
        $this->aims(1, 'Target opponent draws two cards.');
        $this->aims(1, 'Target opponent discards two cards.');
        $this->game->choiceAwaiting() === null ?: $this->fail('Both cards go.');
        $this->aims(1, 'Draw cards equal to the number of cards target opponent discarded this turn.');
        $this->assertCount(2, $this->game->players[0]->hand);
        $this->aims(1, 'Target player mills three cards.');
        $this->aims(1, "Draw X cards, where X is the number of cards that were put into target player's graveyard from their library this turn.");
        $this->assertCount(5, $this->game->players[0]->hand);
        $this->aims(0, "Draw X cards, where X is the number of cards that were put into target player's graveyard from their library this turn.");
        $this->assertCount(5, $this->game->players[0]->hand);
    }

    /** Souls of the Faultless: as much both times. */
    public function testThatMuchBothTimes(): void
    {
        $souls = $this->bear(1, 'Souls', "Defender\nWhenever CARDNAME is dealt combat damage, you gain that much life and attacking player loses that much life.", ['toughness' => '4']);
        $bear = $this->bear(0, more: ['power' => '3', 'toughness' => '5']);
        $this->attacks($bear);
        $this->damageIsDealt([$souls => $bear]);
        $this->assertSame([17, 23], [$this->life(0), $this->life(1)]);
    }

    /** Madame Null: life paid as the power of what entered, and as many counters on it. */
    public function testLifeForAsManyCounters(): void
    {
        $this->bear(0, 'Null', 'Whenever another creature you control enters, you may pay life equal to its power. If you do, put that many +1/+1 counters on it.');
        foreach (['accept' => [3, 17], 'decline' => [0, 17]] as $answer => [$counters, $life]) {
            $new = $this->made(0, 'Creature — Bear', '', ['power' => '3', 'toughness' => '3'], GameObject::HAND);
            $this->game->cast(0, $new);
            $this->settle();
            $this->restore();
            $this->says($answer);
            $this->assertSame([$counters, $life], [$this->counters($new), $this->life(0)]);
        }
    }

    /** Support Mission: once it has five counters, two instead of one. */
    public function testTwoInsteadOfOneOnThatCreature(): void
    {
        $mission = $this->made(0, 'Enchantment', 'Whenever a creature you control enters, put a quest counter on CARDNAME. Put a +1/+1 counter on that creature. If CARDNAME has five or more quest counters on it, instead put two +1/+1 counters on that creature.');
        $got = [];
        foreach (range(1, 6) as $n) {
            $new = $this->made(0, 'Creature — Bear', '', ['power' => '1', 'toughness' => '1'], GameObject::HAND);
            $this->game->cast(0, $new);
            $this->settle();
            $got[] = $this->counters($new);
        }
        $this->assertSame([[1, 1, 1, 1, 2, 2], 6], [$got, $this->counters($mission, 'quest')]);
    }

    /** Kambal: a copy of each token that came at once, and once a turn. */
    public function testACopyOfEachThatEntered(): void
    {
        $this->bear(0, 'Kambal', "Whenever one or more tokens your opponents control enter, for each of them, create a tapped token that's a copy of it. This ability triggers only once each turn.");
        $this->theyDo('Create two 1/1 white Soldier creature tokens and a 3/3 green Elephant creature token.');
        $this->settle();
        $this->assertSame([3, 3, true], [count($this->tokens(1)), count($this->tokens(0)), array_filter($this->tokens(0), fn (GameObject $o) => ! $o->tapped) === []]);
        $this->assertEqualsCanonicalizing(['1/1', '1/1', '3/3'], array_map(fn (GameObject $o) => $this->game->power($o).'/'.$this->game->toughness($o), $this->tokens(0)));
        $this->theyDo('Create a 1/1 white Soldier creature token.');
        $this->settle();
        $this->assertCount(3, $this->tokens(0));
    }

    /** Battle for Bretagard: tokens with different names, each copied. */
    public function testTokensWithDifferentNamesAreCopied(): void
    {
        $this->does('Create two 1/1 white Soldier creature tokens. Create a 1/1 green Elf creature token.');
        [$one, $two, $elf] = array_map(fn (GameObject $o) => $o->id, $this->tokens(0));
        $this->does("Choose any number of artifact tokens and/or creature tokens you control with different names. For each of them, create a token that's a copy of it.");
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('sacrifice', $choice['type']);
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $choice['id'], [$one, $two]));
        $this->restore();
        $this->game->chooseSacrifice(0, $choice['id'], [$one, $elf]);
        $this->settle();
        $this->assertCount(5, $this->tokens(0));
    }
}
