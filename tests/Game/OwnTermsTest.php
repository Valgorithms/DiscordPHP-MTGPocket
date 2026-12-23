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
 * Objects described by their abilities or by what they are not, conniving more than once,
 * what a Class says at a later level, and amounts counted from a spell, a scry or what was exiled.
 *
 * @covers \MTGPocket\Game\ObjectText
 * @covers \MTGPocket\Game\Selector
 * @covers \MTGPocket\Game\AmountText
 * @covers \MTGPocket\Game\BecomeText
 * @covers \MTGPocket\Game\ConditionText
 * @covers \MTGPocket\Game\WordingText
 */
final class OwnTermsTest extends CopyTestCase
{
    private function size(int $id): string
    {
        $object = $this->game->objects[$id];

        return $this->game->power($object).'/'.$this->game->toughness($object);
    }

    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counters[$kind] ?? 0;
    }

    /** @return int[] Cards put into a player's hand, which holds nothing else then. */
    private function holds(int $seat, string ...$types): array
    {
        $this->game->players[$seat]->hand = [];

        return array_map(fn (string $type) => $this->bear($seat, "Held {$type}", '', [], $type, GameObject::HAND), $types);
    }

    /** A creature of the first player enters, and what it does then is done. */
    private function enters(string $name, string $text, array $more = [], string $type = 'Creature — Bear'): int
    {
        $id = $this->bear(0, $name, $text, $more + ['manaCost' => '{0}'], $type, GameObject::HAND);
        $this->game->cast(0, $id);
        $this->settle();

        return $id;
    }

    /** The first player attacks with these creatures. */
    private function attack(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    public function testALandWithAnAbilityThatMakesNoMana(): void
    {
        $plain = $this->bear(1, 'Plain Land', '{T}: Add {C}.', ['colors' => []], 'Land');
        $busy = $this->bear(1, 'Busy Land', "{T}: Add {C}.\n{T}: You gain 1 life.", ['colors' => []], 'Land');
        $spell = $this->bear(0, 'Wrecker', "Destroy target land with an activated ability that isn't a mana ability.", ['manaCost' => '{0}'], 'Sorcery', GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$plain}"]));
        $this->game->cast(0, $spell, 0, ["o:{$busy}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($busy));
    }

    public function testACreatureWhosePowerAndToughnessDiffer(): void
    {
        $square = $this->bear(1, 'Square');
        $tall = $this->bear(1, 'Tall', '', ['toughness' => '4']);
        $elf = $this->bear(1, 'Elf', '', ['toughness' => '3'], 'Creature — Elf');
        $spell = $this->bear(0, 'Winnow', "Destroy target non-Elf creature whose power and toughness aren't equal.", ['manaCost' => '{0}'], 'Sorcery', GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$square}"]));
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$elf}"]));
        // What it is now counts, not what is printed.
        $this->game->objects[$square]->addCounters('+1/+1', 1);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$square}"]));
        $this->game->cast(0, $spell, 0, ["o:{$tall}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($tall));
    }

    public function testDiscardsTwoUnlessItIsOneOfEitherKind(): void
    {
        $scholar = self::reads('Draw two cards. Then discard two cards unless you discard an instant or sorcery card or a creature card with flying.');
        $this->assertSame([], $scholar->unsupported);
        [$bear, $spell, $flier, $flash] = [
            $this->bear(0, 'Walker', '', [], 'Creature', GameObject::HAND), $this->bear(0, 'Spell', 'You gain 1 life.', [], 'Instant', GameObject::HAND),
            $this->bear(0, 'Flier', 'Flying', [], 'Creature — Bird', GameObject::HAND), $this->bear(0, 'Flying Thing', 'Flying', [], 'Artifact', GameObject::HAND),
        ];
        $fits = fn (int $id): bool => \Closure::bind(fn () => $this->matchesFilter($this->objects[$id]->definition(), trim($scholar->effects[1]['items'][0]['what'], '{}')), $this->game, $this->game)();
        $this->assertSame([false, true, true, false], array_map($fits, [$bear, $spell, $flier, $flash]), 'With flying is said of the creature alone.');
    }

    public function testConnivesAsManyAsDied(): void
    {
        $host = $this->bear(0, 'Schemer');
        $this->game->players[0]->hand = [];
        $dying = [$this->bear(1, 'First'), $this->bear(1, 'Second')];
        foreach ($dying as $id) {
            $this->does('Destroy target creature.', [$id], 0, ['manaCost' => '{0}']);
        }
        $land = $this->bear(0, 'Held Land', '', ['colors' => []], 'Land', GameObject::HAND);
        $card = $this->bear(0, 'Held Bear', '', [], 'Creature', GameObject::HAND);
        $before = count($this->game->players[0]->library);
        $this->does('Target creature you control connives X, where X is the number of creatures that died this turn.', [$host], 0, ['manaCost' => '{0}']);
        $this->assertCount($before - 2, $this->game->players[0]->library);
        $this->assertSame('discard', $this->game->decision(0));
        $this->rejects(fn () => $this->game->discard(0, [$card]));
        $this->game->discard(0, [$land, $card]);
        $this->settle();
        $this->assertSame(1, $this->counters($host), 'One for each nonland card.');
    }

    public function testConnivesForNothing(): void
    {
        $host = $this->bear(0, 'Schemer');
        $before = count($this->game->players[0]->library);
        $this->does('Target creature you control connives X, where X is the number of creatures that died this turn.', [$host], 0, ['manaCost' => '{0}']);
        $this->assertCount($before, $this->game->players[0]->library);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(0, $this->counters($host));
    }

    public function testAClassCostsLessOnlyAtItsLevel(): void
    {
        $class = $this->bear(0, 'Fighting School', "(Gain the next level as a sorcery to add its ability.)\n{0}: Level 2\nEquip abilities you activate cost {2} less to activate.\n{0}: Level 3\nArtifact spells you cast cost {1} less to cast.", [], 'Enchantment — Class');
        $gear = $this->bear(0, 'Gear', "Equipped creature gets +1/+1.\nEquip {2}", [], 'Artifact — Equipment');
        $host = $this->bear(0, 'Host');
        $trinket = $this->bear(0, 'Trinket', '', ['manaCost' => '{1}', 'colors' => []], 'Artifact', GameObject::HAND);
        $equip = fn () => $this->game->activate(0, $gear, 0, ["o:{$host}"]);
        $this->rejects($equip);
        $this->game->activate(0, $class, 0);
        $this->settle();
        $this->rejects(fn () => $this->game->cast(0, $trinket));
        $equip();
        $this->settle();
        $this->assertSame('3/3', $this->size($host));
        $this->game->activate(0, $class, 1);
        $this->settle();
        $this->game->cast(0, $trinket);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($trinket));
    }

    public function testAClassHasWhatALaterLevelSaysOnlyThen(): void
    {
        $class = $this->bear(0, 'Druidry', "(Gain the next level as a sorcery to add its ability.)\n{0}: Level 2\nYou may play an additional land on each of your turns.\n{0}: Level 3\nIf a source you control would deal noncombat damage to an opponent, it deals that much damage plus 2 instead.", [], 'Enchantment — Class');
        $lands = array_map(fn (string $name) => $this->bear(0, $name, '', ['manaCost' => null, 'colors' => []], 'Land', GameObject::HAND), ['First Land', 'Second Land']);
        $this->game->playLand(0, $lands[0]);
        $this->rejects(fn () => $this->game->playLand(0, $lands[1]));
        $bolt = fn () => $this->does('CARDNAME deals 1 damage to each opponent.', [], 0, ['manaCost' => '{0}', 'name' => 'Spark']);
        $life = $this->life(1);
        $this->game->activate(0, $class, 0);
        $this->settle();
        $this->game->playLand(0, $lands[1]);
        $bolt();
        $this->assertSame($life - 1, $this->life(1), 'It is not of the third level yet.');
        $this->game->activate(0, $class, 1);
        $this->settle();
        $bolt();
        $this->assertSame($life - 4, $this->life(1));
    }

    public function testStrengthForEachAndAKeywordWearOffTogether(): void
    {
        $this->bear(0, 'Captain', 'Whenever you attack, until end of turn, target attacking creature gets +1/+1 for each other attacking creature and gains double strike.');
        [$a, $b, $c] = [$this->bear(0, 'A'), $this->bear(0, 'B'), $this->bear(0, 'C')];
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$a, $b, $c]);
        $this->game->chooseTriggerTargets(0, ["o:{$a}"]);
        $this->settle();
        $this->assertSame('4/4', $this->size($a));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$a], 'double strike'));
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame('2/2', $this->size($a));
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$a], 'double strike'), 'It is until end of turn for both.');
    }

    public function testCardsForTheColorsOfASpell(): void
    {
        $this->bear(0, 'Regent', "Whenever you cast a spell, you may discard your hand. If you do, draw a card for each of that spell's colors.");
        $this->holds(0, 'Creature', 'Creature', 'Creature');
        $spell = $this->bear(0, 'Two Colors', 'You gain 1 life.', ['manaCost' => '{0}', 'colors' => ['R', 'W']], 'Sorcery', GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertCount(2, $this->game->players[0]->hand);
    }

    public function testBiggerForEachCardSeenWhileScrying(): void
    {
        $elf = $this->bear(0, 'Sage', 'Whenever you scry, CARDNAME gets +1/+1 until end of turn for each card looked at while scrying this way.');
        $this->does('Scry 3.', [], 0, ['manaCost' => '{0}']);
        $this->assertSame('2/2', $this->size($elf));
        $this->game->arrange(0, []);
        $this->settle();
        $this->assertSame('5/5', $this->size($elf));
    }

    public function testBecomesAsBigAsTheAttacker(): void
    {
        $butler = $this->bear(0, 'Butler', "Whenever CARDNAME attacks, choose up to one other target creature you control. Its base power and toughness become equal to CARDNAME's power and toughness until end of turn.", ['power' => '4', 'toughness' => '5']);
        $small = $this->bear(0, 'Small', '', ['power' => '1', 'toughness' => '1']);
        $this->game->objects[$small]->addCounters('+1/+1', 1);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$butler]);
        $this->game->chooseTriggerTargets(0, ["o:{$small}"]);
        $this->settle();
        $this->assertSame('5/6', $this->size($small), 'Counters are added to what its base is now.');
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame('2/2', $this->size($small));
    }

    public function testMayBecomeAsBigAsWhatEntered(): void
    {
        $mimic = $this->bear(0, 'Mimic', "Whenever another colorless creature you control enters, you may have CARDNAME's base power and toughness become equal to that creature's power and toughness until end of turn.", ['colors' => []]);
        $this->enters('Green', '', ['power' => '6']);
        $this->assertNull($this->game->choiceAwaiting(), 'It has a color.');
        $this->enters('Giant', '', ['power' => '7', 'toughness' => '8', 'colors' => []]);
        $this->assertNotNull($choice = $this->game->choiceAwaiting());
        $this->assertSame('2/2', $this->size($mimic));
        $this->game->chooseOptional(0, $choice['type'], $choice['id'], 'accept');
        $this->settle();
        $this->assertSame('7/8', $this->size($mimic));
    }

    public function testAFoodOrATreasure(): void
    {
        $this->bear(0, 'Provisioner', 'Whenever a land you control enters, create a Food token or a Treasure token.');
        $land = $this->bear(0, 'New Land', '', ['manaCost' => null, 'colors' => []], 'Land', GameObject::HAND);
        $this->game->playLand(0, $land);
        $this->game->chooseMode(0, 1);
        $this->settle();
        $this->assertSame(['Treasure'], array_map(fn (GameObject $token) => $token->name(), $this->tokens(0)));
    }

    public function testMovesACounterOntoItself(): void
    {
        $mutant = $this->bear(0, 'Mutant', '{0}: Move a +1/+1 counter from target creature you control onto CARDNAME.');
        $giver = $this->bear(0, 'Giver');
        $this->game->objects[$giver]->addCounters('+1/+1', 1);
        for ($i = 0; $i < 2; $i++) {
            $this->game->activate(0, $mutant, 0, ["o:{$giver}"]);
            $this->settle();
            $this->assertSame([1, 0], [$this->counters($mutant), $this->counters($giver)], 'Without a counter nothing moves.');
        }
    }

    public function testCountersForAHandThatIsDiscarded(): void
    {
        $this->holds(0, 'Creature', 'Land', 'Creature');
        $gorger = $this->enters('Gorger', "When CARDNAME enters, put a +1/+1 counter on it for each card in your hand. If you do, discard your hand.\nWhen CARDNAME leaves the battlefield, draw a card for each +1/+1 counter on it.");
        $this->assertSame([3, 0], [$this->counters($gorger), count($this->game->players[0]->hand)]);
        $this->does('Destroy target creature.', [$gorger], 0, ['manaCost' => '{0}']);
        $this->assertCount(3, $this->game->players[0]->hand);
    }

    public function testDamageForWhatItsControllerHas(): void
    {
        $theirs = $this->bear(1, 'Theirs', '', ['toughness' => '3']);
        $this->bear(0, 'Mine', '', [], 'Land');
        $this->bear(1, 'Odd', '', [], 'Land');
        $this->lands(1, 'Forest', 2);
        $this->does("CARDNAME deals damage to target creature equal to the number of nonbasic lands that creature's controller controls.", [$theirs], 0, ['manaCost' => '{0}', 'name' => 'Weight']);
        $this->assertSame(1, $this->game->objects[$theirs]->damage);
    }

    public function testMoreLandsKeepTheDamageAway(): void
    {
        $this->bear(0, 'Punisher', "At the beginning of each player's upkeep, CARDNAME deals 2 damage to that player unless they control two or more basic lands.");
        $this->lands(0, 'Mountain', 1);
        $this->lands(1, 'Forest', 2);
        [$mine, $theirs] = [$this->life(0), $this->life(1)];
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame([$mine - 2, $theirs], [$this->life(0), $this->life(1)]);
    }

    public function testDiscardingEitherKindOfCard(): void
    {
        $sifter = $this->bear(0, 'Sifter', 'Whenever you discard a Spirit card or a card with disturb, put a +1/+1 counter on CARDNAME.');
        [$bear, $spirit] = $this->holds(0, 'Creature — Bear', 'Creature — Spirit');
        $this->does('Discard a card.', [], 0, ['manaCost' => '{0}']);
        $this->game->discard(0, [$bear]);
        $this->settle();
        $this->assertSame(0, $this->counters($sifter));
        $this->does('Discard a card.', [], 0, ['manaCost' => '{0}']);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 1], [$this->zone($spirit), $this->counters($sifter)]);
    }

    public function testPowerForEachMountainOnItsOwnTurn(): void
    {
        $stomper = $this->bear(0, 'Stomper', "As long as it's your turn and you control four or more Mountains, CARDNAME gets +X/+0, where X is the number of Mountains you control.", ['power' => '0', 'toughness' => '4']);
        $this->lands(0, 'Mountain', 3);
        $this->assertSame('0/4', $this->size($stomper));
        $this->lands(0, 'Mountain', 2);
        $this->assertSame('5/4', $this->size($stomper));
        $this->passUntil(Step::Upkeep, $this->game->turn + 1);
        $this->assertSame('0/4', $this->size($stomper));
    }

    public function testRatsForWhatWasExiled(): void
    {
        $this->bear(0, 'Ruler', "If a creature an opponent controls would die, exile it instead.\nAt the beginning of each end step, create X 1/1 black Rat creature tokens with \"This token gets +1/+1 for each other Rat you control,\" where X is the number of creatures that were exiled under your opponents' control this turn.");
        foreach ([$this->bear(1, 'First'), $this->bear(1, 'Second'), $this->bear(0, 'Own')] as $id) {
            $this->does('Destroy target creature.', [$id], 0, ['manaCost' => '{0}']);
        }
        $this->passUntil(Step::End, $this->game->turn);
        $this->settle();
        $rats = $this->tokens(0);
        $this->assertSame(['2/2', '2/2'], array_map(fn (GameObject $rat) => $this->size($rat->id), $rats));
    }
}
