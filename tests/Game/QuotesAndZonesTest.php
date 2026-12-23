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
 * Abilities that work from a hand, from exile or from the command zone, and
 * those that one card gives another in quotes: with quotes of their own, for
 * as long as there is a counter, or twice each turn.
 *
 * @covers \MTGPocket\Game\QuotedText
 * @covers \MTGPocket\Game\CommandText
 * @covers \MTGPocket\Game\BecomeText
 * @covers \MTGPocket\Game\CostText
 * @covers \MTGPocket\Game\ManaText
 */
final class QuotesAndZonesTest extends CopyTestCase
{
    private function main(): void
    {
        $this->passUntil(Step::PrecombatMain);
    }

    /** @return array{0: int, 1: int}[] */
    private function abilitiesOf(int $id, int $seat = 0): array
    {
        return array_values(array_filter($this->game->activatableAbilities($seat), fn (array $ability) => $ability[0] === $id));
    }

    public function testALandComesFromAHandForACreature(): void
    {
        $this->main();
        $retreat = $this->made(0, 'Land', "CARDNAME enters tapped.\n{0}, Return a tapped creature you control to its owner's hand: Put CARDNAME from your hand onto the battlefield. Activate only as a sorcery.", [], GameObject::HAND);
        $bear = $this->bear(0);
        // Nothing is tapped.
        $this->assertSame([], $this->abilitiesOf($retreat));
        $this->rejects(fn () => $this->game->activate(0, $retreat, 0));
        $this->game->objects[$bear]->tapped = true;
        $this->assertSame([[$retreat, 0]], $this->abilitiesOf($retreat));
        $this->game->activate(0, $retreat, 0);
        $this->assertSame(GameObject::HAND, $this->zone($bear));
        $this->assertSame(GameObject::HAND, $this->zone($retreat));
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($retreat));
        $this->assertTrue($this->game->objects[$retreat]->tapped);
        // It works from a hand alone.
        $this->game->objects[$this->bear(0)]->tapped = true;
        $this->rejects(fn () => $this->game->activate(0, $retreat, 0));
    }

    public function testACardThatLeftTheHandIsNotPut(): void
    {
        $this->main();
        $retreat = $this->made(0, 'Land', "{0}, Return a tapped creature you control to its owner's hand: Put CARDNAME from your hand onto the battlefield.", [], GameObject::HAND);
        $this->game->objects[$this->bear(0)]->tapped = true;
        $this->game->activate(0, $retreat, 0);
        $discards = $this->made(0, 'Instant', 'Discard your hand.', [], GameObject::HAND);
        $this->game->cast(0, $discards);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($retreat));
    }

    public function testItComesFromAHandAttacking(): void
    {
        $this->main();
        $zareth = $this->bear(0, 'Zareth', "{0}, Return an unblocked attacking Rogue you control to its owner's hand: Put CARDNAME from your hand onto the battlefield tapped and attacking.", [], 'Creature — Merfolk Rogue', GameObject::HAND);
        $rogue = $this->bear(0, 'Rogue', '', [], 'Creature — Rogue');
        $bear = $this->bear(0);
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$rogue, $bear]);
        $this->settle();
        // Nothing is unblocked until blockers are declared.
        $this->rejects(fn () => $this->game->activate(0, $zareth, 0));
        $this->passUntil(Step::DeclareBlockers);
        $this->game->activate(0, $zareth, 0);
        $this->assertSame(GameObject::HAND, $this->zone($rogue));
        $this->settle();
        $this->assertTrue($this->game->objects[$zareth]->tapped);
        $life = $this->life(1);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame($life - 4, $this->life(1));
    }

    public function testACardComesBackFromExileOnly(): void
    {
        $this->main();
        $text = '{0}: Put CARDNAME from exile onto the battlefield tapped. Activate only as a sorcery.';
        $mine = $this->bear(0, 'Torrent', $text, [], 'Creature — Elemental', GameObject::EXILE);
        $theirs = $this->bear(1, 'Other Torrent', $text, [], 'Creature — Elemental', GameObject::EXILE);
        $buried = $this->bear(0, 'Third Torrent', $text, [], 'Creature — Elemental', GameObject::GRAVEYARD);
        $down = $this->bear(0, 'Fourth Torrent', $text, [], 'Creature — Elemental', GameObject::EXILE);
        $this->game->objects[$down]->faceDown = true;
        $this->assertSame([[$mine, 0]], $this->abilitiesOf($mine));
        foreach ([$theirs, $buried, $down] as $not) {
            $this->assertSame([], $this->abilitiesOf($not));
            $this->rejects(fn () => $this->game->activate(0, $not, 0));
        }
        // Not at any other time.
        $this->assertSame([], $this->abilitiesOf($theirs, 1));
        $this->game->activate(0, $mine, 0);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($mine));
        $this->assertTrue($this->game->objects[$mine]->tapped);
    }

    private function emblem(string $says): GameObject
    {
        $walker = $this->made(0, 'Legendary Planeswalker — Tester', "−2: You get an emblem with \"{$says}\"", ['loyalty' => '2']);
        $this->game->activate(0, $walker, 0);
        $this->settle();
        $emblems = $this->game->emblems(0);

        return end($emblems);
    }

    public function testAnEmblemHasAnAbilityToActivate(): void
    {
        $this->main();
        $emblem = $this->emblem('Tap an untapped artifact you control: This emblem deals 1 damage to any target.')->id;
        $this->assertSame([], $this->abilitiesOf($emblem));
        $this->made(0, 'Artifact');
        $this->made(0, 'Artifact');
        $this->assertSame([[$emblem, 0]], $this->abilitiesOf($emblem));
        // It is its owner's alone.
        $this->made(1, 'Artifact');
        $this->assertSame([], $this->abilitiesOf($emblem, 1));
        $life = $this->life(1);
        $this->game->activate(0, $emblem, 0, ['p:1']);
        $this->settle();
        $this->game->activate(0, $emblem, 0, ['p:1']);
        $this->settle();
        $this->assertSame($life - 2, $this->life(1));
        $this->rejects(fn () => $this->game->activate(0, $emblem, 0, ['p:1']));
        $this->assertSame(GameObject::COMMAND, $this->zone($emblem));
    }

    public function testQuotesWithinQuotes(): void
    {
        $this->main();
        $bear = $this->bear(0, 'Bear', '', ['power' => '3']);
        $this->emblem("Creatures you control have haste and '{T}: This creature deals damage equal to its power to any target.'");
        $life = $this->life(1);
        $this->game->activate(0, $bear, 0, ['p:1']);
        $this->settle();
        $this->assertSame($life - 3, $this->life(1));
        $this->assertTrue($this->game->objects[$bear]->tapped);
        $this->assertSame([], $this->game->objects[$this->bear(1)]->definition()->activated);
    }

    public function testItTriggersOnlyTwiceEachTurn(): void
    {
        $this->main();
        $nadu = $this->bear(0, 'Nadu', 'Whenever CARDNAME becomes the target of a spell or ability, you gain 1 life. This ability triggers only twice each turn.');
        $life = $this->life(0);
        foreach ([1, 2, 2] as $gained) {
            $this->does('Target creature gets +1/+1 until end of turn.', [$nadu]);
            $this->assertSame($life + $gained, $this->life(0));
        }
        $this->passUntil(Step::PrecombatMain, 3);
        $this->does('Target creature gets +1/+1 until end of turn.', [$nadu]);
        $this->assertSame($life + 3, $this->life(0));
    }

    public function testALandLosesItsTypesAndAbilities(): void
    {
        $this->main();
        $theirs = $this->made(1, 'Land — Urza\'s Tower', "{T}: Add {C}{C}.\n{T}: Draw a card.", ['name' => 'Tower']);
        $mine = $this->made(0, 'Land — Forest', '{T}: Draw a card.', ['name' => 'Tower']);
        $other = $this->made(1, 'Land — Forest', '{T}: Draw a card.', ['name' => 'Other Land']);
        $this->made(0, 'Enchantment', 'Lands your opponents control named Tower lose all land types and abilities, and they gain "{T}: Add one mana of any color."');
        $this->restore();
        $card = $this->game->objects[$theirs]->definition();
        $this->assertSame([], $card->subtypes);
        $this->assertSame([], array_filter($card->activated, fn (array $ability) => $ability['effects'][0]['type'] === 'draw'));
        $this->assertStringContainsString('any color', $card->text);
        $this->assertSame(['Forest'], $this->game->objects[$mine]->definition()->subtypes);
        $this->assertSame(['Forest'], $this->game->objects[$other]->definition()->subtypes);
    }

    public function testItHasAnAbilityForAsLongAsThereIsACounter(): void
    {
        $this->main();
        $bear = $this->bear(0, 'Bear', '', [], 'Creature — Bear', GameObject::GRAVEYARD);
        $this->does('Return target creature card from your graveyard to the battlefield with a mannequin counter on it. For as long as that creature has a mannequin counter on it, it has "When this creature becomes the target of a spell or ability, sacrifice it."', [$bear], 0, [], 'Instant');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->assertSame(1, $this->game->objects[$bear]->counter('mannequin'));
        $this->does('Remove a mannequin counter from target creature.', [$this->bear(0, 'Second', 'CARDNAME enters with a mannequin counter on it.')]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->does('Tap target creature.', [$bear]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
    }

    public function testTheAbilityGoesWithTheCounter(): void
    {
        $this->main();
        $bear = $this->bear(0, 'Bear', '', [], 'Creature — Bear', GameObject::GRAVEYARD);
        $this->does('Return target creature card from your graveyard to the battlefield with a mannequin counter on it. For as long as that creature has a mannequin counter on it, it has "When this creature becomes the target of a spell or ability, sacrifice it."', [$bear], 0, [], 'Instant');
        $this->does('Remove a mannequin counter from each creature.');
        $this->does('Tap target creature.', [$bear]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
    }

    public function testItIsExiledWithoutALegendaryVampire(): void
    {
        $this->main();
        $bear = $this->bear(0, 'Bear', '', [], 'Creature — Bear', GameObject::GRAVEYARD);
        $olivia = $this->bear(0, 'Olivia', 'Whenever CARDNAME attacks, return target creature card from your graveyard to the battlefield tapped and attacking. It gains "When you don\'t control a legendary Vampire, exile this creature."', ['power' => '3', 'toughness' => '4'], 'Legendary Creature — Vampire');
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$olivia]);
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, ["o:{$bear}"]);
        }
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->does('Destroy target creature.', [$olivia], 0, [], 'Instant');
        $this->assertSame(GameObject::EXILE, $this->zone($bear));
    }

    public function testASpellIsGivenWhatItsCreatureHas(): void
    {
        $this->main();
        $this->made(0, 'Creature — Lizard', "Once during each of your turns, you may cast a Dragon creature spell from your graveyard.\nWhenever you cast a Dragon creature spell from your graveyard, it gains \"When this creature dies, exile it.\"");
        $dragon = $this->bear(0, 'Dragon', '', ['manaCost' => '{0}'], 'Creature — Dragon', GameObject::GRAVEYARD);
        $this->game->cast(0, $dragon, 0, [], 'mp');
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($dragon));
        $this->does('Destroy target creature.', [$dragon]);
        $this->assertSame(GameObject::EXILE, $this->zone($dragon));
        // One from a hand is given nothing.
        $other = $this->bear(0, 'Other', '', ['manaCost' => '{0}'], 'Creature — Dragon', GameObject::HAND);
        $this->game->cast(0, $other);
        $this->settle();
        $this->does('Destroy target creature.', [$other]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($other));
    }

    public function testSomethingBecomesLegendaryWithAName(): void
    {
        $this->main();
        $hero = $this->bear(0, 'Hero', "{0}: CARDNAME becomes a Human Detective with base power and toughness 4/4 and gains vigilance.\n{0}: If CARDNAME is a Detective, it becomes a legendary creature named Mileva, the Stalwart, it has base power and toughness 5/5, and it gains \"Other creatures you control have indestructible.\"", [], 'Creature — Human');
        $bear = $this->bear(0);
        $this->game->activate(0, $hero, 1);
        $this->settle();
        $this->assertSame('Hero 2/2 G Creature — Human', $this->is($hero));
        $this->game->activate(0, $hero, 0);
        $this->settle();
        $this->game->activate(0, $hero, 1);
        $this->settle();
        $this->assertSame('Mileva, the Stalwart 5/5 G Legendary Creature — Human Detective', $this->is($hero));
        $this->does('Destroy all creatures.');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($hero));
    }

    public function testSpellsThatTargetAPlayerOrTheirsCostMore(): void
    {
        $this->main();
        $this->made(1, 'Enchantment', 'Spells your opponents cast that target you or a permanent you control cost {2} more to cast.');
        $theirs = $this->bear(1);
        $mine = $this->bear(0);
        $shock = fn () => $this->made(0, 'Instant', 'CARDNAME deals 1 damage to any target.', [], GameObject::HAND);
        foreach (['p:1', "o:{$theirs}"] as $target) {
            $spell = $shock();
            $this->rejects(fn () => $this->game->cast(0, $spell, 0, [$target]));
        }
        foreach (['p:0', "o:{$mine}"] as $target) {
            $this->game->cast(0, $shock(), 0, [$target]);
            $this->settle();
        }
        $this->lands(0, 'Forest', 2);
        $this->game->cast(0, $shock(), 0, ['p:1']);
        $this->settle();
        $this->assertSame(19, $this->life(1));
        $this->assertSame(19, $this->life(0));
    }

    public function testManaForSpellsFromElsewhere(): void
    {
        $this->main();
        $this->made(0, 'Artifact', '{T}: Add {U}. Spend this mana only to cast a spell from anywhere other than your hand.');
        $hand = $this->made(0, 'Instant', "You gain 1 life.\nFlashback {1}", ['manaCost' => '{1}'], GameObject::HAND);
        $buried = $this->made(0, 'Instant', "You gain 1 life.\nFlashback {1}", ['manaCost' => '{1}'], GameObject::GRAVEYARD);
        $this->rejects(fn () => $this->game->cast(0, $hand));
        $this->game->cast(0, $buried, 0, [], ['flashback' => true]);
        $this->settle();
        $this->assertSame(21, $this->life(0));
    }

    public function testCascadeOnlyWithAFullGraveyard(): void
    {
        $this->main();
        $text = "CARDNAME can't block.\nDelirium — CARDNAME has cascade as long as there are four or more card types among cards in your graveyard.";
        $first = $this->bear(0, 'Marauder', $text, ['manaCost' => '{3}'], 'Creature — Human Berserker', GameObject::HAND);
        $second = $this->bear(0, 'Second Marauder', $text, ['manaCost' => '{3}'], 'Creature — Human Berserker', GameObject::HAND);
        $hit = $this->made(0, 'Artifact', '', ['name' => 'Trinket'], GameObject::LIBRARY);
        $this->lands(0, 'Forest', 6);
        $this->game->cast(0, $first);
        $this->settle();
        $this->assertSame(GameObject::LIBRARY, $this->zone($hit));
        foreach (['Instant', 'Sorcery', 'Artifact Creature — Golem'] as $type) {
            $this->made(0, $type, '', [], GameObject::GRAVEYARD);
        }
        $this->game->cast(0, $second);
        $this->assertSame(GameObject::EXILE, $this->zone($hit));
        $this->assertSame('cascade', $this->game->objects[$hit]->exiledBy);
    }

    public function testTheFirstMulticoloredSpellOfEachPlayer(): void
    {
        $this->main();
        $this->made(0, 'Creature — Phyrexian', 'Whenever a player casts their first multicolored spell each turn, each other player draws a card.');
        $hands = fn (): array => [count($this->game->players[0]->hand), count($this->game->players[1]->hand)];
        $gold = fn (int $seat): int => $this->made($seat, 'Instant', 'You gain 1 life.', ['colors' => ['W', 'U'], 'manaCost' => '{0}'], GameObject::HAND);
        [$one, $two, $theirs] = [$gold(0), $gold(0), $gold(1)];
        [$mine, $other] = $hands();
        $this->game->cast(0, $one);
        $this->settle();
        $this->assertSame([$mine - 1, $other + 1], $hands());
        $this->game->cast(0, $two);
        $this->settle();
        $this->assertSame([$mine - 2, $other + 1], $hands());
        $this->game->pass(0);
        $this->game->cast(1, $theirs);
        $this->settle();
        $this->assertSame([$mine - 1, $other], $hands());
    }
}
