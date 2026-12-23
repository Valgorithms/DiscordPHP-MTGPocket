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
 * Triggers about several creatures at once that remember which they were:
 * `return one of them`, `the total power of those creatures`, and what a
 * spell targets.
 *
 * @covers \MTGPocket\Game\Game
 * @covers \MTGPocket\Game\ObjectText
 * @covers \MTGPocket\Game\Quantities
 * @covers \MTGPocket\Game\EventText
 */
final class CrowdTest extends CopyTestCase
{
    private function main(): void
    {
        $this->passUntil(Step::PrecombatMain);
    }

    private function says(string $option, int $seat = 0): void
    {
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    /** @return int[] What can be picked. */
    private function offered(): array
    {
        $this->assertSame('pick', $this->game->decision(0));
        $offered = $this->game->choiceAwaiting()['cards'] ?? $this->game->choiceAwaiting()['options'];
        sort($offered);

        return $offered;
    }

    /** Attacks with these, unblocked. */
    private function attacks(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
        for ($i = 0; $i < 12 && $this->game->step !== Step::PostcombatMain && $this->game->choiceAwaiting() === null; $i++) {
            $this->game->pass($this->game->priority);
        }
    }

    public function testOneOfThoseThatDealtDamageGoesBack(): void
    {
        $this->main();
        $this->made(0, 'Enchantment', "Whenever one or more creatures you control deal combat damage to a player, you may return one of them to its owner's hand. If you do, draw a card.");
        $one = $this->bear(0, 'One');
        $two = $this->bear(0, 'Two');
        $home = $this->bear(0, 'Home');
        $this->attacks($one, $two);
        $this->assertSame('optional_cost', $this->game->choiceAwaiting()['type']);
        $hand = count($this->game->players[0]->hand);
        $this->says('accept');
        // The one that stayed at home dealt nothing.
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($home));
        $zones = [$this->zone($one), $this->zone($two)];
        sort($zones);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND], $zones);
        $this->assertCount($hand + 2, $this->game->players[0]->hand);
    }

    public function testATokenIsMadeOfTheDamageTheyDealtTogether(): void
    {
        $this->main();
        $this->made(0, 'Enchantment', 'Whenever one or more creatures you control with trample deal combat damage to a player, create an X/X green Dinosaur Beast creature token with trample, where X is the amount of damage those creatures dealt to that player.');
        $big = $this->bear(0, 'Big', 'Trample', ['power' => '4', 'toughness' => '4']);
        $small = $this->bear(0, 'Small', 'Trample');
        // It has no trample, and what it deals does not count.
        $plain = $this->bear(0, 'Plain');
        $this->attacks($big, $small, $plain);
        $this->settle();
        $this->assertSame(['Dinosaur Beast Token 6/6 G Token Creature — Dinosaur Beast'], array_map($this->is(...), $this->tokens(0)));
    }

    public function testTheirPowerIsWhatItWasAsTheyDied(): void
    {
        $this->main();
        $this->made(0, 'Artifact', 'Whenever one or more nontoken creatures you control die, create a green Fungus Dinosaur creature token with base power and toughness each equal to the total power of those creatures.');
        $three = $this->bear(0, 'Three', '', ['power' => '3', 'toughness' => '3']);
        $this->bear(0, 'Two');
        $this->bear(1, 'Theirs', '', ['power' => '5', 'toughness' => '5']);
        $this->does('Put two +1/+1 counters on target creature.', [$three]);
        $this->does('Destroy all creatures.');
        $this->assertSame(['Fungus Dinosaur Token 7/7 G Token Creature — Fungus Dinosaur'], array_map($this->is(...), $this->tokens(0)));
        // The token is none itself.
        $this->does('Destroy all creatures.');
        $this->assertSame([], $this->tokens(0));
    }

    public function testCardsLeavingAGraveyardTogetherAreCounted(): void
    {
        $this->main();
        $vizier = $this->bear(0, 'Vizier', 'Whenever one or more cards are put into exile from your graveyard, put that many +1/+1 counters on CARDNAME.');
        $cards = array_map(fn (int $i) => $this->bear(0, "Card {$i}", zone: GameObject::GRAVEYARD), range(1, 4));
        $theirs = $this->bear(1, 'Theirs', zone: GameObject::GRAVEYARD);
        $this->does('Exile up to three target cards from a graveyard.', array_slice($cards, 0, 3));
        $this->assertSame(3, $this->game->objects[$vizier]->counter('+1/+1'));
        $this->does('Exile target card from a graveyard.', [$theirs]);
        $this->assertSame(3, $this->game->objects[$vizier]->counter('+1/+1'));
        $this->does('Return target card from your graveyard to your hand.', [$cards[3]]);
        $this->assertSame(3, $this->game->objects[$vizier]->counter('+1/+1'));
    }

    public function testWhatUntapsInTheUntapStepIsCounted(): void
    {
        $this->main();
        $calendar = $this->made(0, 'Artifact', 'Whenever you untap one or more permanents during your untap step, put that many time counters on CARDNAME.');
        $bears = [$this->bear(0, 'One'), $this->bear(0, 'Two'), $this->bear(0, 'Three')];
        foreach ($bears as $bear) {
            $this->game->objects[$bear]->tapped = true;
        }
        // Not in that step.
        $this->does('Untap target creature.', [$bears[2]]);
        $this->assertSame(0, $this->game->objects[$calendar]->counter('time'));
        $this->passUntil(Step::Draw, 3);
        $this->assertSame(2, $this->game->objects[$calendar]->counter('time'));
    }

    public function testAnUntapStepIsFollowedByOneMoreUpkeep(): void
    {
        $this->main();
        $doctor = $this->bear(0, 'Doctor', 'Whenever CARDNAME becomes untapped during your untap step, you get an additional upkeep step after this step.');
        $counts = $this->made(0, 'Enchantment', 'At the beginning of your upkeep, put a charge counter on CARDNAME.');
        $this->game->objects[$doctor]->tapped = true;
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame(2, $this->game->objects[$counts]->counter('charge'));
        // It was not tapped this time.
        $this->passUntil(Step::PrecombatMain, 5);
        $this->assertSame(3, $this->game->objects[$counts]->counter('charge'));
    }

    public function testACopyIsMadeOfOneThatCameFromAGraveyard(): void
    {
        $this->main();
        $this->bear(0, 'Diviner', 'Whenever one or more other creatures you control enter, if they entered or were cast from a graveyard, create a token that\'s a copy of one of them. This ability triggers only once each turn.');
        // One that comes from a hand is none of them.
        $this->does('', [], 0, ['name' => 'From a hand'], 'Creature — Elf');
        $this->assertSame([], $this->tokens(0));
        $cards = [$this->bear(0, 'One', zone: GameObject::GRAVEYARD), $this->bear(0, 'Two', zone: GameObject::GRAVEYARD)];
        $this->does('Return two target creature cards from your graveyard to the battlefield.', $cards);
        $this->assertSame($cards, $this->offered());
        $this->answer($cards[1]);
        $this->assertSame(['Two'], array_map(fn (GameObject $o) => $o->definition()->name, $this->tokens(0)));
    }

    public function testASpellCopiesOneOfItsTargets(): void
    {
        $this->main();
        $orvar = $this->bear(0, 'Orvar', "Whenever you cast an instant or sorcery spell, if it targets one or more other permanents you control, create a token that's a copy of one of those permanents.");
        [$one, $two, $theirs] = [$this->bear(0, 'One'), $this->bear(0, 'Two'), $this->bear(1, 'Theirs')];
        $this->does('Untap target creature.', [$orvar]);
        $this->does('Untap target creature.', [$theirs]);
        $this->assertSame([], $this->tokens(0));
        $spell = $this->made(0, 'Sorcery', 'Untap three target creatures.', [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ["o:{$one}", "o:{$theirs}", "o:{$two}"]);
        $this->settle();
        $this->assertSame([$one, $two], $this->offered());
        $this->answer($one);
        $this->assertSame(['One'], array_map(fn (GameObject $o) => $o->definition()->name, $this->tokens(0)));
    }

    public function testASingleTargetIsCopied(): void
    {
        $this->main();
        $this->made(0, 'Enchantment', "Whenever you cast a spell that targets only a single artifact or creature you control, create a token that's a copy of that artifact or creature, except it's not legendary.");
        $king = $this->bear(0, 'King', type: 'Legendary Creature — Elf');
        $bear = $this->bear(0);
        $this->does('Untap two target creatures.', [$king, $bear]);
        $this->assertSame([], $this->tokens(0));
        $this->does('Untap target creature.', [$king]);
        $this->assertSame(['King 2/2 G Creature — Elf'], array_map($this->is(...), $this->tokens(0)));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($king));
    }

    public function testCreaturesASpellTargetsFly(): void
    {
        $this->main();
        $this->bear(0, 'Storm', 'Whenever you cast a spell that targets one or more creatures, those creatures gain flying until end of turn.');
        [$one, $theirs, $other] = [$this->bear(0, 'One'), $this->bear(1, 'Theirs'), $this->bear(0, 'Other')];
        $this->does('Untap two target creatures.', [$one, $theirs]);
        $fly = fn (int $id) => $this->game->hasKeyword($this->game->objects[$id], 'flying');
        $this->assertSame([true, true, false], array_map($fly, [$one, $theirs, $other]));
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([false, false], array_map($fly, [$one, $theirs]));
    }

    public function testAllThatASpellTargetsIsTaken(): void
    {
        $this->main();
        $this->does('You get an emblem with "Whenever you cast a spell that targets one or more permanents, gain control of those permanents."');
        [$one, $two, $other] = [$this->bear(1, 'One'), $this->made(1, 'Artifact'), $this->bear(1, 'Other')];
        $this->does('Untap two target permanents.', [$one, $two]);
        $this->assertSame([0, 0, 1], array_map(fn (int $id) => $this->game->objects[$id]->controller, [$one, $two, $other]));
        $this->passUntil(Step::Upkeep, 4);
        $this->assertSame(0, $this->game->objects[$one]->controller);
    }
}
