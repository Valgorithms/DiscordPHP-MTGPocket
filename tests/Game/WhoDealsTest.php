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
 * Who deals the damage of an ability that is about another creature, what is done with cards that were buried
 * or discarded this way, what is done to the target once something was paid, and what else was read in the same words.
 *
 * @covers \MTGPocket\Game\WordingText
 * @covers \MTGPocket\Game\TriggerText
 * @covers \MTGPocket\Game\HappeningText
 * @covers \MTGPocket\Game\FightText
 * @covers \MTGPocket\Game\CostText
 * @covers \MTGPocket\Game\TopText
 * @covers \MTGPocket\Game\ThisWayText
 */
final class WhoDealsTest extends CopyTestCase
{
    private const string ANY_ENTERS = 'Whenever a creature you control enters, it deals damage equal to its power to any target.';

    /** Puts a creature from a hand onto the battlefield. */
    private function enters(string $text, array $more = []): int
    {
        $id = $this->bear(0, 'Newcomer', $text, $more + ['manaCost' => '{0}'], 'Creature', GameObject::HAND);
        $this->game->cast(0, $id);
        $this->resolveOne();

        return $id;
    }

    public function testTheCreatureThatEnteredDealsTheDamage(): void
    {
        $this->bear(0, 'Surge', self::ANY_ENTERS, [], 'Enchantment');
        $this->enters('Lifelink', ['power' => '3']);
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->restore();
        $this->settle();
        $this->assertSame([23, 17], [$this->life(0), $this->life(1)], 'It has lifelink; the enchantment has not.');
    }

    public function testDeathtouchOfTheOneThatEntered(): void
    {
        $this->bear(0, 'Surge', self::ANY_ENTERS, [], 'Enchantment');
        $big = $this->bear(1, 'Big', '', ['power' => '7', 'toughness' => '7']);
        $this->enters('Deathtouch', ['power' => '1']);
        $this->game->chooseTriggerTargets(0, ["o:{$big}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($big));
    }

    public function testItDealsTheDamageOnlyIfItsControllerWants(): void
    {
        $this->bear(0, 'Storm', 'Whenever a Beast you control enters, you may have it deal 4 damage to target opponent or planeswalker.', [], 'Enchantment');
        foreach (['decline' => [20, 20], 'accept' => [24, 16]] as $answer => $lives) {
            $beast = $this->bear(0, "Beast {$answer}", 'Lifelink', ['manaCost' => '{0}'], 'Creature — Beast', GameObject::HAND);
            $this->game->cast(0, $beast);
            $this->resolveOne();
            if ($this->game->decision(0) === 'trigger') {
                $this->game->chooseTriggerTargets(0, ['p:1']);
            }
            $this->resolveOne();
            $this->restore();
            $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], $answer);
            $this->settle();
            $this->assertSame($lives, [$this->life(0), $this->life(1)]);
        }
    }

    public function testAnEnchantmentThatDealsItItselfStillDoes(): void
    {
        $this->bear(0, 'Shrine', 'Whenever a creature you control enters, CARDNAME deals 2 damage to any target.', [], 'Enchantment');
        $this->enters('Lifelink');
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->settle();
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)]);
    }

    public function testTheEquippedCreatureDealsTheDamage(): void
    {
        $sword = $this->bear(0, 'Sword', "Whenever equipped creature attacks, it deals 2 damage to any target.\nEquip {0}", [], 'Artifact — Equipment');
        $wearer = $this->bear(0, 'Wearer', 'Lifelink', ['power' => '0']);
        $this->game->activate(0, $sword, 0, ["o:{$wearer}"]);
        $this->settle();
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$wearer]);
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->settle();
        $this->assertSame([22, 18], [$this->life(0), $this->life(1)]);
    }

    public function testEnchantedCreatureHurtsItsOwner(): void
    {
        $victim = $this->bear(1, 'Victim', 'Lifelink');
        $this->does("Enchant creature\nYou control enchanted creature.\nAt the beginning of your upkeep, enchanted creature deals 1 damage to its owner.\nAt the beginning of your end step, CARDNAME deals 2 damage to enchanted creature's controller.", [$victim], 0, [], 'Enchantment — Aura');
        $this->assertSame(0, $this->game->objects[$victim]->controller);
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->assertSame([18, 20], [$this->life(0), $this->life(1)], 'Its controller was dealt 2 by the Aura.');
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertSame([19, 19], [$this->life(0), $this->life(1)], 'Lifelink of the creature is its controller\'s.');
    }

    public function testItsControllerLosesAsMuchAsTheToughnessOfWhatDied(): void
    {
        $theirs = $this->bear(1, 'Theirs', '', ['toughness' => '5']);
        $mine = $this->bear(0, 'Mine', '', ['toughness' => '3']);
        $this->bear(0, 'Grief', 'Whenever a creature dies, its controller loses life equal to its toughness.', [], 'Enchantment');
        $this->does('Destroy target creature.', [$theirs]);
        $this->assertSame([20, 15], [$this->life(0), $this->life(1)]);
        $this->does('Destroy target creature.', [$mine]);
        $this->assertSame([17, 15], [$this->life(0), $this->life(1)]);
    }

    public function testACardBuriedThisWayComesBack(): void
    {
        $before = $this->bear(0, 'Long dead', '', [], 'Creature', GameObject::GRAVEYARD);
        $mine = $this->bear(0, 'Mine');
        $theirs = $this->bear(1, 'Theirs');
        $this->does('Destroy all creatures. Return a creature card put into a graveyard this way to the battlefield under your control.');
        $this->restore();
        $this->assertSame('look', $this->game->decision(0));
        $this->rejects(fn () => $this->game->take(0, [$before]));
        $this->game->take(0, [$theirs]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($theirs), $this->game->objects[$theirs]->controller]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($mine));
    }

    public function testOnlyACardOfYourOwnGraveyardWhenItSaysSo(): void
    {
        $mine = $this->bear(0, 'Mine');
        $theirs = $this->bear(1, 'Theirs');
        $this->does('Destroy all creatures. Return a creature card put into your graveyard this way to the battlefield under your control.');
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($mine), $this->zone($theirs)]);
    }

    public function testALandDiscardedThisWay(): void
    {
        foreach ($this->game->players[1]->hand as $id) {
            $this->game->objects[$id]->zone = GameObject::EXILE;
        }
        $this->game->players[1]->hand = [];
        $old = $this->bear(1, 'Old land', '', [], 'Land', GameObject::GRAVEYARD);
        $land = $this->bear(1, 'Fresh land', '', [], 'Land', GameObject::HAND);
        $this->bear(1, 'Other card', '', [], 'Creature', GameObject::HAND);
        $mind = $this->bear(0, 'Mind', 'Target player discards two cards. Put up to one land card discarded this way onto the battlefield tapped under your control.', ['manaCost' => '{0}'], 'Sorcery', GameObject::HAND);
        $this->game->cast(0, $mind, 0, ['p:1']);
        $this->resolveOne();
        if ($this->game->decision(1) === 'discard') {
            $this->game->discard(1, $this->game->players[1]->hand);
        }
        $this->rejects(fn () => $this->game->take(0, [$old]));
        $this->game->take(0, [$land]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0, true], [$this->zone($land), $this->game->objects[$land]->controller, $this->game->objects[$land]->tapped]);
    }

    public function testWhatIsDoneToTheTargetOnceSomethingWasPaid(): void
    {
        $text = 'CARDNAME deals 2 damage to target creature. You may exile a card from your graveyard. If you do, CARDNAME also deals 3 damage to that creature\'s controller.';
        $this->bear(0, 'Fuel', '', [], 'Creature', GameObject::GRAVEYARD);
        $target = $this->bear(1, 'Target');
        $this->does($text, [$target]);
        $this->restore();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'accept');
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 17], [$this->zone($target), $this->life(1)]);
        // Nobody has to.
        $again = $this->bear(1, 'Again');
        $this->does($text, [$again]);
        if ($this->game->pendingChoice !== null) {
            $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'decline');
        }
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 17], [$this->zone($again), $this->life(1)]);
    }

    /** @dataProvider ends */
    public function testCounteredOntoTheTopOrTheBottom(string $end): void
    {
        $spell = $this->bear(0, 'Spell', 'Draw a card.', ['manaCost' => '{0}'], 'Instant', GameObject::HAND);
        $this->game->cast(0, $spell);
        $counter = $this->bear(0, 'Hinder', "Counter target spell. If that spell is countered this way, put that card on your choice of the top or bottom of its owner's library instead of into that player's graveyard.", ['manaCost' => '{0}'], 'Instant', GameObject::HAND);
        $this->game->cast(0, $counter, 0, ['s:'.$this->game->stack[0]['id']]);
        $this->resolveOne();
        $this->restore();
        $this->game->chooseWord(0, $this->game->pendingChoice['id'], $end);
        $this->settle();
        $library = $this->game->players[0]->library;
        $this->assertSame($spell, $end === 'top' ? end($library) : $library[0]);
    }

    /** @return array<string, array{string}> */
    public static function ends(): array
    {
        return ['top' => ['top'], 'bottom' => ['bottom']];
    }

    /** @dataProvider ends */
    public function testItGoesBackWhereItsControllerSays(string $end): void
    {
        $sovereign = $this->bear(0, 'Sovereign', "When CARDNAME dies, you may put it on your choice of the top or bottom of its owner's library.");
        $this->does('Destroy target creature.', [$sovereign]);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'accept');
        $this->restore();
        $this->game->chooseWord(0, $this->game->pendingChoice['id'], $end);
        $this->settle();
        $library = $this->game->players[0]->library;
        $this->assertSame($sovereign, $end === 'top' ? end($library) : $library[0]);
    }

    public function testBiggerBeforeTheFight(): void
    {
        $text = "Target creature you control fights target creature you don't control.\nFerocious — The creature you control gets +2/+2 until end of turn before it fights if you control a creature with power 4 or greater.";
        $small = $this->bear(0, 'Small');
        $foe = $this->bear(1, 'Foe', '', ['power' => '3', 'toughness' => '4']);
        $this->bear(0, 'Giant', '', ['power' => '4', 'toughness' => '4']);
        $this->does($text, [$small, $foe]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($small), $this->zone($foe)]);
    }

    public function testNobodySearchesThisTurn(): void
    {
        $this->bear(0, 'Prize', '', [], 'Creature', GameObject::LIBRARY);
        $cards = count($this->game->players[0]->hand);
        $this->does('Players can\'t search libraries this turn.');
        $this->does('Search your library for a creature card, reveal it, put it into your hand, then shuffle.');
        $this->assertNull($this->game->pendingChoice);
        $this->assertCount($cards, $this->game->players[0]->hand);
    }

    public function testAsManyAsTheSpellWasKicked(): void
    {
        $this->bear(0, 'Aftershocks', 'Whenever you cast a kicked spell, you may have CARDNAME deal damage to any target equal to the number of times that spell was kicked.', [], 'Enchantment');
        $this->lands(0, 'Forest', 3);
        $spell = $this->bear(0, 'Kicked', "Multikicker {1}\nYou gain 1 life.", ['manaCost' => '{0}'], 'Sorcery', GameObject::HAND);
        $this->game->cast(0, $spell, 0, [], 'kick2');
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->resolveOne();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'accept');
        $this->settle();
        $this->assertSame(18, $this->life(1));
    }

    public function testATokenAsBigAsTheGraveyardSays(): void
    {
        $this->bear(0, 'Dead artifact', '', [], 'Artifact Creature', GameObject::GRAVEYARD);
        $this->does('Create a green Ooze creature token with "This token\'s power is equal to the number of card types among cards in your graveyard and its toughness is equal to that number plus 1."');
        [$ooze] = array_values($this->tokens(0));
        $types = ['Artifact', 'Creature', 'Sorcery'];
        $this->assertSame([count($types), count($types) + 1], [$this->game->power($ooze), $this->game->toughness($ooze)]);
    }

    public function testOneOfThreeForEachPlace(): void
    {
        $three = array_map(fn (int $n) => $this->bear(0, "Card {$n}", '', [], 'Creature', GameObject::LIBRARY), [1, 2, 3]);
        $this->does('Look at the top three cards of your library. Put one of those cards into your hand, one into your graveyard, and one on the bottom of your library.');
        $this->game->take(0, [$three[1]]);
        $this->restore();
        $this->game->take(0, [$three[0]]);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD], [$this->zone($three[1]), $this->zone($three[0])]);
        $this->assertSame($three[2], $this->game->players[0]->library[0]);
    }

    public function testTheCreatureAndEveryAuraOnIt(): void
    {
        $creature = $this->bear(1, 'Marked');
        $other = $this->does("Enchant creature\nEnchanted creature gets +1/+1.", [$creature], 0, [], 'Enchantment — Aura');
        $mark = $this->does("Enchant creature\nAt the beginning of your upkeep, return enchanted creature and all Auras attached to that creature to their owners' hands.", [$creature], 0, [], 'Enchantment — Aura');
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertSame(array_fill(0, 3, GameObject::HAND), [$this->zone($creature), $this->zone($other), $this->zone($mark)]);
    }

    public function testCyclingItselfOrAnother(): void
    {
        $drift = "Whenever you cycle this card or cycle another card while this enchantment is on the battlefield, you may exile target creature. If you do, return that card to the battlefield under its owner's control at the beginning of the next end step.\nCycling {0}";
        $target = $this->bear(1, 'Target');
        $this->game->objects[$target]->addCounters('+1/+1', 1);
        $itself = $this->bear(0, 'Drift', $drift, [], 'Enchantment', GameObject::HAND);
        $this->bear(0, 'Still here', $drift, [], 'Enchantment');
        $another = $this->bear(0, 'Another', 'Cycling {0}', [], 'Creature', GameObject::HAND);
        $this->game->cycle(0, $another);
        $this->resolveOne();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'accept');
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($target));
        $this->restore();
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($target), $this->game->objects[$target]->counter('+1/+1')]);
        $this->game->cycle(0, $itself);
        $this->assertSame([$itself, $itself], array_slice(array_column($this->game->stack, 'object'), 0, 2), 'It sees itself being cycled.');
        $this->assertCount(3, $this->game->stack, 'So does the other one.');
    }

    public function testWhatHappensWhenNoCardIsChosen(): void
    {
        $text = "Target opponent reveals their hand. You may choose a nonland card from it. If you do, that player discards that card. If you don't, put two +1/+1 counters on a creature or Vehicle you control.";
        $mine = $this->bear(0, 'Mine');
        $card = $this->bear(1, 'Held', '', [], 'Creature', GameObject::HAND);
        foreach ([[], [$card]] as $i => $taken) {
            $spell = $this->bear(0, "Shakedown {$i}", $text, ['manaCost' => '{0}'], 'Sorcery', GameObject::HAND);
            $this->game->cast(0, $spell, 0, ['p:1']);
            $this->resolveOne();
            $this->restore();
            $this->game->take(0, $taken);
            $this->settle();
            $this->assertSame(2, $this->game->objects[$mine]->counter('+1/+1'), 'Only the first time.');
            $this->assertSame($taken === [] ? GameObject::HAND : GameObject::GRAVEYARD, $this->zone($card));
        }
    }

    public function testWhatWasExiledIsBuriedAndHurts(): void
    {
        $this->bear(0, 'Exploration', "Whenever a land you control enters, exile the top card of your library. You may play that card for as long as it remains exiled.\nAt the beginning of your end step, if there are cards exiled with this enchantment, put them into their owner's graveyard, then this enchantment deals that much damage to each opponent.", [], 'Enchantment');
        $land = $this->bear(0, 'Fresh land', '', [], 'Land', GameObject::HAND);
        $top = $this->bear(0, 'Top', '', ['manaCost' => '{9}'], 'Creature', GameObject::LIBRARY);
        $this->game->playLand(0, $land);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($top));
        $this->restore();
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 19], [$this->zone($top), $this->life(1)]);
        $this->passUntil(Step::End, 3);
        $this->settle();
        $this->assertSame(19, $this->life(1), 'Nothing is exiled with it any more.');
    }

    public function testTheEquippedAndTheirEquipmentGainIt(): void
    {
        $vial = $this->bear(0, 'Vial', '{0}, {T}, Sacrifice this artifact: Each equipped creature and Equipment you control gains deathtouch until end of turn.', [], 'Artifact');
        $sword = $this->bear(0, 'Sword', 'Equip {0}', [], 'Artifact — Equipment');
        [$wearer, $other] = [$this->bear(0, 'Wearer'), $this->bear(0, 'Other')];
        $this->game->activate(0, $sword, 0, ["o:{$wearer}"]);
        $this->settle();
        $this->game->activate(0, $vial, 0);
        $this->settle();
        $this->assertSame([true, true, false], array_map(fn (int $id) => $this->game->hasKeyword($this->game->objects[$id], 'deathtouch'), [$sword, $wearer, $other]));
    }
}
