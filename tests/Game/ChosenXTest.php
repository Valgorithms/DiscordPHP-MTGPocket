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

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * The X a player picks as they pay a cost: for an ability, for a spell, and
 * as something resolves.
 *
 * @covers \MTGPocket\Game\ChosenX
 * @covers \MTGPocket\Game\CostText
 */
final class ChosenXTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** @return string[] */
    private function aims(array $targets): array
    {
        return array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets);
    }

    private function uses(int $id, ?int $x, array $targets = [], int $index = 0): void
    {
        $this->game->priority = 0;
        $this->game->activate(0, $id, $index, $this->aims($targets), $x);
        $this->settle();
    }

    private function casts(int $id, int $x, array $targets = [], string|array $how = ''): void
    {
        $this->game->priority = 0;
        $this->game->cast(0, $id, $x, $this->aims($targets), $how);
        $this->settle();
    }

    private function says(string $word): void
    {
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], $word);
        $this->settle();
    }

    private function refuses(callable $does): void
    {
        $before = $this->saved();
        try {
            $does();
            $this->fail('That is not allowed.');
        } catch (GameException) {
            $this->game = Game::fromArray($before);
        }
    }

    /** @return int[] Cards of a player's graveyard, with these mana values. */
    private function buried(string $type, int ...$values): array
    {
        return array_map(fn (int $value) => $this->made(0, $type, '', ['manaCost' => "{{$value}}"], GameObject::GRAVEYARD), $values);
    }

    /** @dataProvider unread */
    public function testWhatIsNotUnderstoodIsLeftUnread(string $type, string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}']))->unsupported);
    }

    public static function unread(): array
    {
        return [
            'an X that nothing says' => ['Artifact', '{X}, {T}: Draw a card.'],
            'an X that nothing pays' => ['Artifact', '{2}, {T}: Draw X cards.'],
            'a choice of ways' => ['Sorcery', "As an additional cost to cast this spell, sacrifice X lands or pay 3 life.\nDraw a card."],
            'a payment nothing counts' => ['Creature', 'When this creature enters, you may pay {X}. If you do, draw a card.'],
        ];
    }

    public function testAnAbilityCostsAndDoesAsMuchAsIsPicked(): void
    {
        $lands = $this->lands(0, 'Forest', 5);
        $pinger = $this->made(0, 'Artifact', '{X}, {T}: This artifact deals X damage to any target.');
        $this->assertTrue($this->game->abilityLeavesX($pinger, 0));
        $this->assertSame([1, 2, 3, 4, 5], $this->game->abilityXs(0, $pinger, 0));
        $this->refuses(fn () => $this->uses($pinger, 6, ['p:1']));
        $this->uses($pinger, 3, ['p:1']);
        $this->assertSame(17, $this->life(1));
        $this->assertCount(3, array_filter($lands, fn (int $id) => $this->game->objects[$id]->tapped));
        // Without a word about it, the most that can be paid.
        $this->game->objects[$pinger]->tapped = false;
        $this->uses($pinger, null, ['p:1']);
        $this->assertSame(15, $this->life(1));
        $this->game->objects[$pinger]->tapped = false;
        $this->assertSame([], $this->game->abilityXs(0, $pinger, 0));
    }

    public function testAsManyTargetsAsPicked(): void
    {
        $this->lands(0, 'Forest', 6);
        $theirs = $this->lands(1, 'Forest', 3);
        $helix = $this->made(0, 'Artifact', '{X}{X}, {T}: Tap X target lands an opponent controls.');
        // Six mana pay for three of them.
        $this->assertSame([1, 2, 3], $this->game->abilityXs(0, $helix, 0));
        $this->refuses(fn () => $this->uses($helix, 2, [$theirs[0]]));
        $this->refuses(fn () => $this->uses($helix, 2, [$theirs[0], $theirs[0]]));
        $this->uses($helix, 2, [$theirs[0], $theirs[2]]);
        $this->assertSame([true, false, true], array_map(fn (int $id) => $this->game->objects[$id]->tapped, $theirs));
    }

    public function testOnlyWhatFitsXIsATarget(): void
    {
        $this->lands(0, 'Forest', 4);
        [$two, $three] = $this->buried('Creature', 2, 3);
        $caller = $this->made(0, 'Artifact', '{X}, {T}: Return target creature card with mana value X from your graveyard to the battlefield.');
        $this->assertSame([2, 3], $this->game->abilityXs(0, $caller, 0));
        $this->refuses(fn () => $this->uses($caller, 2, [$three]));
        // The X nobody said is the one that fits what is targeted.
        $this->uses($caller, null, [$two]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($two), $this->zone($three)]);
    }

    public function testCountersAndCardsPayForX(): void
    {
        $sentry = $this->made(0, 'Artifact', '{T}, Remove X charge counters from this artifact: You gain X life.');
        $this->assertSame([], $this->game->abilityXs(0, $sentry, 0));
        $this->game->objects[$sentry]->counters = ['charge' => 3];
        $this->assertSame([1, 2, 3], $this->game->abilityXs(0, $sentry, 0));
        $this->uses($sentry, 2);
        $this->assertSame([22, 1], [$this->life(0), $this->game->objects[$sentry]->counter('charge')]);

        $drinker = $this->made(0, 'Artifact', '{T}, Exile X creature cards from your graveyard: Each opponent loses X life.');
        $cards = $this->buried('Creature', 1, 1, 1);
        $land = $this->made(0, 'Land', '', [], GameObject::GRAVEYARD);
        $this->assertSame([1, 2, 3], $this->game->abilityXs(0, $drinker, 0));
        $this->uses($drinker, 2);
        $this->assertSame(18, $this->life(1));
        $this->assertCount(1, array_filter($cards, fn (int $id) => $this->zone($id) === GameObject::GRAVEYARD));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($land));
    }

    public function testACostAsksForAnObjectByX(): void
    {
        $forge = $this->made(0, 'Artifact', '{T}, Sacrifice an artifact with mana value X: This artifact deals X damage to any target.');
        $four = $this->made(0, 'Artifact', '', ['manaCost' => '{4}']);
        $one = $this->made(0, 'Artifact', '', ['manaCost' => '{1}']);
        // Not two or three, though four can be; and nothing for zero, which is itself.
        $this->assertSame([1, 4], array_values(array_diff($this->game->abilityXs(0, $forge, 0), [0])));
        $this->uses($forge, 4, ['p:1']);
        $this->assertSame([16, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->life(1), $this->zone($four), $this->zone($one)]);
    }

    public function testLoyaltyPaysForX(): void
    {
        $walker = $this->made(0, 'Legendary Planeswalker — Test', "[+1]: You gain 1 life.\n[−X]: CARDNAME deals X damage to each creature.", ['name' => 'Tess, the Tester', 'loyalty' => '5']);
        $this->game->objects[$walker]->counters = ['loyalty' => 5];
        $small = $this->made(1, 'Creature', '', ['toughness' => '2']);
        $large = $this->made(1, 'Creature', '', ['toughness' => '3']);
        $this->assertSame([1, 2, 3, 4, 5], $this->game->abilityXs(0, $walker, 1));
        $this->uses($walker, 2, [], 1);
        $this->assertSame([3, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->game->objects[$walker]->counter('loyalty'), $this->zone($small), $this->zone($large)]);
        // Once each turn.
        $this->refuses(fn () => $this->uses($walker, 1, [], 1));
    }

    public function testASpellIsPaidForWithXOfSomething(): void
    {
        $spell = $this->made(0, 'Sorcery', "As an additional cost to cast this spell, discard X cards.\nReturn X target creatures to their owners' hands.", [], GameObject::HAND);
        $hand = array_map(fn () => $this->hand(0, 'Forest'), range(1, 2));
        [$a, $b, $c] = array_map(fn () => $this->made(1, 'Creature'), range(1, 3));
        $this->assertSame([0, 1, 2], $this->game->castXs(0, $spell));
        $this->refuses(fn () => $this->casts($spell, 3, [$a, $b, $c]));
        $this->casts($spell, 2, [$a, $c]);
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD, GameObject::HAND], array_map($this->zone(...), [$a, $b, $c]));
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), $hand));
    }

    public function testLifePaysForXButNotMoreThanThereIs(): void
    {
        $this->game->players[0]->life = 4;
        $spell = $this->made(0, 'Instant', "As an additional cost to cast this spell, pay X life.\nTarget creature gets +X/+0 until end of turn.", [], GameObject::HAND);
        $bear = $this->made(0, 'Creature');
        $this->refuses(fn () => $this->casts($spell, 5, [$bear]));
        $this->casts($spell, 3, [$bear]);
        $this->assertSame([1, 5], [$this->life(0), $this->game->power($this->game->objects[$bear])]);
    }

    public function testAnotherCardPaysInsteadOfMana(): void
    {
        $this->lands(0, 'Forest', 1);
        $spell = $this->made(0, 'Instant', "You may exile a green card with mana value X from your hand rather than pay this spell's mana cost.\nYou gain X life.", ['manaCost' => '{X}{G}{G}', 'colors' => ['G']], GameObject::HAND);
        $green = $this->made(0, 'Creature', '', ['manaCost' => '{3}{G}', 'colors' => ['G']], GameObject::HAND);
        $red = $this->made(0, 'Creature', '', ['manaCost' => '{2}', 'colors' => ['R']], GameObject::HAND);
        $this->assertSame([[], [4]], [$this->game->castXs(0, $spell), $this->game->castXs(0, $spell, 'conditional')]);
        $this->casts($spell, 4, [], 'conditional');
        $this->assertSame([24, GameObject::EXILE, GameObject::HAND], [$this->life(0), $this->zone($green), $this->zone($red)]);
    }

    public function testFlashbackMiracleAndTheLike(): void
    {
        $spell = $this->made(0, 'Sorcery', "You gain X life.\nFlashback—{G}, Exile X cards from your graveyard.", ['manaCost' => '{X}{G}'], GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 1);
        $this->assertTrue(Game::castLeavesX($this->game->objects[$spell]->definition(), 'fb'));
        $others = $this->buried('Artifact', 1, 1);
        $this->assertSame([0, 1, 2], $this->game->castXs(0, $spell, 'fb'));
        $this->casts($spell, 2, [], 'fb');
        $this->assertSame([22, GameObject::EXILE, GameObject::EXILE, GameObject::EXILE], [$this->life(0), ...array_map($this->zone(...), [$spell, ...$others])]);
    }

    public function testCyclingKnowsItsX(): void
    {
        $this->lands(0, 'Forest', 4);
        $spell = $this->made(0, 'Enchantment', "Cycling {X}{1}\nWhen you cycle this card, destroy up to one target artifact with mana value X.", [], GameObject::HAND);
        $two = $this->made(1, 'Artifact', '', ['manaCost' => '{2}']);
        $three = $this->made(1, 'Artifact', '', ['manaCost' => '{3}']);
        $this->assertSame([0, 1, 2, 3], $this->game->castXs(0, $spell, 'cycle'));
        $this->refuses(fn () => $this->game->cycle(0, $spell, 4));
        $this->game->priority = 0;
        $this->game->cycle(0, $spell, 2);
        $this->restore();
        $this->refuses(fn () => $this->game->chooseTriggerTargets(0, ["o:{$three}"]));
        $this->game->chooseTriggerTargets(0, ["o:{$two}"]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($two), $this->zone($three)]);
    }

    public function testSuspendWaitsForAsManyTurns(): void
    {
        $this->lands(0, 'Forest', 4);
        $card = $this->made(0, 'Creature', 'Suspend X—{X}{G}. X can\'t be 0.', ['manaCost' => '{X}{G}{G}{G}'], GameObject::HAND);
        $this->assertSame([1, 2, 3], $this->game->castXs(0, $card, 'suspend'));
        $this->game->suspend(0, $card, 2);
        $this->restore();
        $this->assertSame([GameObject::EXILE, 2], [$this->zone($card), $this->game->objects[$card]->counter('time')]);
    }

    public function testXCannotBeZero(): void
    {
        $this->lands(0, 'Forest', 2);
        $spell = $this->made(0, 'Sorcery', 'Each opponent loses twice X life. X can\'t be 0.', ['manaCost' => '{X}'], GameObject::HAND);
        $this->assertSame([1, 2], $this->game->castXs(0, $spell));
        $this->refuses(fn () => $this->casts($spell, 0));
        $this->casts($spell, 2);
        $this->assertSame(16, $this->life(1));
    }

    public function testHowMuchToPayIsAskedAsItResolves(): void
    {
        $lands = $this->lands(0, 'Forest', 3);
        $text = 'When this creature enters, you may pay {X}. If you do, draw X cards.';
        $this->casts($this->made(0, 'Creature', $text, [], GameObject::HAND), 0);
        $asked = $this->game->choiceAwaiting();
        $this->assertSame(['no', '1', '2', '3'], array_map('strval', $asked['options']));
        $this->refuses(fn () => $this->says('4'));
        $this->says('2');
        $this->assertCount(2, $this->game->players[0]->hand);
        $this->assertCount(2, array_filter($lands, fn (int $id) => $this->game->objects[$id]->tapped));
        // And no is an answer.
        $this->casts($this->made(0, 'Creature', $text, [], GameObject::HAND), 0);
        $this->says('no');
        $this->assertCount(2, $this->game->players[0]->hand);
        $this->casts($this->made(0, 'Creature', $text, [], GameObject::HAND), 0);
        $this->says('1');
        // With nothing left to pay with, nothing is asked.
        $this->casts($this->made(0, 'Creature', $text, [], GameObject::HAND), 0);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertCount(3, $this->game->players[0]->hand);
    }

    public function testWhatFollowsChoosesItsTargetsOnceXIsPaid(): void
    {
        $this->lands(0, 'Forest', 4);
        [$two, $three] = $this->buried('Creature', 2, 3);
        $this->casts($this->made(0, 'Creature', 'When this creature enters, you may pay {X}. When you do, return target creature card with mana value X from your graveyard to the battlefield.', [], GameObject::HAND), 0);
        $this->says('3');
        $this->refuses(fn () => $this->game->chooseTriggerTargets(0, ["o:{$two}"]));
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, ["o:{$three}"]);
        }
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($two), $this->zone($three)]);
    }

    public function testOneCreatureDealsDamageToEachOfTwo(): void
    {
        $dealer = $this->made(0, 'Creature', '', ['power' => '4']);
        [$a, $b] = array_map(fn () => $this->made(1, 'Creature', '', ['power' => '1', 'toughness' => '9']), range(1, 2));
        $this->casts($this->made(0, 'Sorcery', 'Target creature you control deals damage equal to its power to each of two other target creatures.', [], GameObject::HAND), 0, [$dealer, $a, $b]);
        $this->assertSame([4, 4, 0], array_map(fn (int $id) => $this->game->objects[$id]->damage, [$a, $b, $dealer]));
    }

    public function testEachPlayerGivesUpXOfEverything(): void
    {
        $this->lands(0, 'Forest', 5);
        $this->lands(1, 'Forest', 3);
        array_map(fn () => $this->made(1, 'Creature'), range(1, 2));
        array_map(fn () => $this->hand(1, 'Forest'), range(1, 2));
        $this->casts($this->made(0, 'Sorcery', 'Each player loses X life, discards X cards, sacrifices X creatures of their choice, then sacrifices X lands of their choice.', ['manaCost' => '{X}'], GameObject::HAND), 2);
        // Both choose their lands; there is no choice of creatures.
        foreach ([0, 1] as $seat) {
            $choice = $this->game->choiceAwaiting();
            $this->game->chooseSacrifice($seat, $choice['id'], array_slice($choice['cards'], 0, 2));
        }
        $board = fn (int $seat) => count(array_filter($this->game->objects, fn (GameObject $o) => $o->zone === GameObject::BATTLEFIELD && $o->controller === $seat));
        $this->assertSame([18, 18, 3, 1], [$this->life(0), $this->life(1), $board(0), $board(1)]);
        $this->assertSame([], $this->game->players[1]->hand);
    }

    public function testProliferatesMoreThanOnce(): void
    {
        $this->lands(0, 'Forest', 3);
        $bear = $this->made(0, 'Creature');
        $this->game->objects[$bear]->counters = ['+1/+1' => 1];
        $this->casts($this->made(0, 'Sorcery', 'Proliferate twice.', [], GameObject::HAND), 0);
        $this->assertSame(3, $this->game->objects[$bear]->counter('+1/+1'));
        $this->casts($this->made(0, 'Sorcery', 'Proliferate X times.', ['manaCost' => '{X}'], GameObject::HAND), 3);
        $this->assertSame(6, $this->game->objects[$bear]->counter('+1/+1'));
    }

    public function testALegendarySorceryNeedsALegend(): void
    {
        $spell = $this->made(0, 'Legendary Sorcery', 'You gain 3 life.', [], GameObject::HAND);
        $this->made(0, 'Legendary Artifact', '', ['name' => 'Not a legend to speak of']);
        $this->refuses(fn () => $this->casts($spell, 0));
        $this->made(0, 'Legendary Creature — Elf', '', ['name' => 'A legend']);
        $this->casts($spell, 0);
        $this->assertSame(23, $this->life(0));
    }

    public function testAnotherPronounForTheCard(): void
    {
        $this->casts($this->made(0, 'Creature', 'When this creature enters, he deals 2 damage to each opponent.', [], GameObject::HAND), 0);
        $this->assertSame(18, $this->life(1));
        $attacker = $this->made(0, 'Creature', "Haste\nWhenever this creature attacks, it deals 1 damage to the player or planeswalker it's attacking.");
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        $this->resolveOne();
        $this->assertSame(17, $this->life(1));
    }
}
