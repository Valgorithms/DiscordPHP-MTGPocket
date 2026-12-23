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
 * What happens only under a condition, and what happens `Otherwise`.
 *
 * @covers \MTGPocket\Game\OtherwiseText
 * @covers \MTGPocket\Game\ConditionText
 */
final class OtherwiseTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a spell for free, at these, and resolves what there is. */
    private function casts(string $text, array $targets = [], string $type = 'Sorcery', int $seat = 0): int
    {
        $id = $this->made($seat, $type, $text, [], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->settle();

        return $id;
    }

    /** Uses an ability, and resolves what there is. */
    private function uses(int $id, array $targets = [], int $index = 0): void
    {
        $this->game->priority = 0;
        $this->game->activate(0, $id, $index, array_map(fn (int $one) => "o:{$one}", $targets));
        $this->settle();
    }

    /** Answers `You may …`. */
    private function answers(string $option): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->game->chooseOptional(0, $choice['type'], $choice['id'], $option);
        $this->settle();
    }

    /** Goes on to a step, whose triggers resolve. */
    private function until(Step $step, ?int $turn = null): void
    {
        $this->passUntil($step, $turn);
        $this->settle();
    }

    private function inHand(int $seat = 0): int
    {
        return count($this->game->players[$seat]->hand);
    }

    /** @return int[] */
    private function stats(int $id): array
    {
        return [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
    }

    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counters[$kind] ?? 0;
    }

    /** How many tokens of a type a player controls. */
    private function tokens(string $type, int $seat = 0): int
    {
        return count(array_filter($this->game->objects, fn (GameObject $one) => $one->definition()->isToken() && $one->zone === GameObject::BATTLEFIELD && $one->controller === $seat && in_array($type, $one->definition()->subtypes, true)));
    }

    /** What a card's one ability or spell does, and under what condition. */
    private static function conditions(string $type, string $text): array
    {
        $card = new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']);
        self::assertSame([], $card->unsupported, $text);

        return array_map(fn (array $effect) => [$effect['type'], $effect['ifCondition'] ?? $effect['if'] ?? null], $card->effects ?: $card->triggered[0]['effects'] ?? $card->activated[0]['effects']);
    }

    /** @dataProvider wordings */
    public function testWordingsAreRead(string $type, string $text, array $does): void
    {
        $this->assertSame($does, self::conditions($type, $text), $text);
    }

    public static function wordings(): array
    {
        return [
            'first the condition' => ['Sorcery', 'If you control an artifact, draw two cards. Otherwise, draw a card.', [['draw', 'artifacts 1'], ['draw', 'ELSE artifacts 1']]],
            'last the condition' => ['Creature', 'At the beginning of your end step, you gain 3 life if this creature is untapped. Otherwise, each opponent loses 3 life.', [['gain_life', 'self {not:tapped}'], ['lose_life', 'ELSE self {not:tapped}']]],
            'several otherwise' => ['Creature', 'When this creature enters, exile target card from a graveyard. If it was a land card, you gain 1 life. Otherwise, you gain 2 life and this creature deals 2 damage to each opponent.', [['exile', null], ['gain_life', null], ['gain_life', 'ELSE prior {land}'], ['damage', 'ELSE prior {land}']]],
            'neither of two' => ['Sorcery', 'Exile target card from a graveyard. If it was a creature card, draw a card. If it was a land card, you gain 1 life. Otherwise, you gain 3 life.', [['exile', null], ['draw', null], ['gain_life', 'prior {land}'], ['gain_life', 'ELSE prior {creature|land}']]],
            'the top card, not the one that entered' => ['Creature', "Whenever another creature you control enters, look at the top card of your library. If it's a land card, you may put it onto the battlefield tapped.", [['top', null]]],
        ];
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadStaysUnread(string $type, string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'nothing it is the opposite of' => ['Sorcery', 'Draw a card. Otherwise, you lose 1 life.'],
            'a condition nobody knows' => ['Sorcery', 'If the moon is full, draw a card. Otherwise, you lose 1 life.'],
            'an else nobody knows' => ['Sorcery', 'If you control an artifact, draw a card. Otherwise, wave your hands.'],
            'whose' => ['Sorcery', "If it's tapped, draw a card. Otherwise, you lose 1 life."],
        ];
    }

    public function testOnlyOneOfTheTwoHappens(): void
    {
        $text = 'If you control an artifact, draw two cards. Otherwise, you gain 5 life.';
        [$cards, $life] = [$this->inHand(), $this->life(0)];
        $this->casts($text);
        $this->assertSame([$cards, $life + 5], [$this->inHand(), $this->life(0)]);
        $this->made(0, 'Artifact');
        $this->casts($text);
        $this->assertSame([$cards + 2, $life + 5], [$this->inHand(), $this->life(0)]);
    }

    public function testWhatTheFirstChangesDoesNotBringOnTheSecond(): void
    {
        $text = "Choose target creature. If it's tapped, untap it. Otherwise, tap it.";
        $wall = $this->made(1, 'Creature');
        $this->casts($text, [$wall]);
        $this->assertTrue($this->game->objects[$wall]->tapped);
        $this->casts($text, [$wall]);
        $this->assertFalse($this->game->objects[$wall]->tapped, 'Untapped by the first, and not tapped again.');

        $snails = "Create a 1/1 black Snail creature token if you don't control a Snail. Otherwise, put a +1/+1 counter on a Snail you control.";
        $this->casts($snails);
        $this->assertSame(1, $this->tokens('Snail'));
        $snail = array_key_last($this->game->objects);
        $this->assertSame(0, $this->counters($snail));
    }

    public function testTheAnswerIsKeptThroughAChoiceInBetween(): void
    {
        $this->casts('If you control an artifact, draw a card. Otherwise, scry 2, then create a Treasure token, then draw two cards.');
        $this->assertSame('scry', $this->game->choiceAwaiting()['type'] ?? $this->game->decision(0));
        $cards = $this->inHand();
        $this->restore();
        $this->game->arrange(0, []);
        $this->settle();
        $this->assertSame([$cards + 2, 1], [$this->inHand(), $this->tokens('Treasure')], 'The Treasure is an artifact, and came after the question.');
    }

    public function testTheOneThatEntered(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control enters, draw a card if its power is 3 or greater. Otherwise, put two +1/+1 counters on it.');
        $cards = $this->inHand();
        $small = $this->casts('', [], 'Creature');
        $this->assertSame([[4, 4], $cards], [$this->stats($small), $this->inHand()], 'Four power now, but not when it was asked.');

        $big = $this->made(0, 'Creature', '', ['power' => '3'], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $big, 0, []);
        $this->settle();
        $this->assertSame([0, $cards + 1], [$this->counters($big), $this->inHand()]);
    }

    public function testTheOneThatLeftBeforeItIsAskedAbout(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control enters, draw a card if its power is 3 or greater. Otherwise, you gain 2 life.');
        [$cards, $life] = [$this->inHand(), $this->life(0)];
        $ogre = $this->made(0, 'Creature', '', ['power' => '1'], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $ogre, 0, []);
        $this->resolveOne();
        $this->game->priority = 0;
        $this->casts('Target creature gets +3/+0 until end of turn. Destroy target creature.', [$ogre, $ogre], 'Instant');
        $this->assertSame([GameObject::GRAVEYARD, $cards + 1, $life], [$this->zone($ogre), $this->inHand(), $this->life(0)], 'It had 4 power as it left.');
    }

    public function testTheOneThatDied(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control dies, draw a card if it was tapped. Otherwise, each opponent loses 1 life.');
        [$cards, $life] = [$this->inHand(), $this->life(1)];
        $up = $this->made(0, 'Creature');
        $tapped = $this->made(0, 'Creature');
        $this->game->objects[$tapped]->tapped = true;
        $this->casts('Destroy target creature.', [$up]);
        $this->assertSame([$cards, $life - 1], [$this->inHand(), $this->life(1)]);
        $this->casts('Destroy target creature.', [$tapped]);
        $this->assertSame([$cards + 1, $life - 1], [$this->inHand(), $this->life(1)]);
    }

    public function testAFaceDownCreatureThatDiedIsAskedAboutAsTheCardItIs(): void
    {
        $this->made(0, 'Enchantment', "Whenever a face-down creature you control dies, return it to the battlefield face down under its owner's control if it's a permanent card, then turn it face up.");
        foreach (['Creature' => GameObject::BATTLEFIELD, 'Instant' => GameObject::GRAVEYARD] as $type => $zone) {
            $card = $this->made(0, $type, '', [], GameObject::LIBRARY);
            $this->casts('Manifest the top card of your library.');
            $this->assertTrue($this->game->objects[$card]->faceDown);
            $this->casts('Destroy target creature.', [$card]);
            $this->assertSame([$zone, false], [$this->zone($card), $this->game->objects[$card]->faceDown], $type);
        }
    }

    public function testTheTargetAsItWas(): void
    {
        $text = 'Destroy target creature. If its mana value was 3 or less, draw a card. Otherwise, you gain 1 life.';
        [$cards, $life] = [$this->inHand(), $this->life(0)];
        $this->casts($text, [$this->made(1, 'Creature', '', ['manaCost' => '{4}'])]);
        $this->assertSame([$cards, $life + 1], [$this->inHand(), $this->life(0)]);
        $this->casts($text, [$this->made(1, 'Creature', '', ['manaCost' => '{3}'])]);
        $this->assertSame([$cards + 1, $life + 1], [$this->inHand(), $this->life(0)]);

        $this->casts('Create a 1/1 white Soldier creature token.');
        $token = array_key_last($this->game->objects);
        $this->casts("Return target creature to its owner's hand. If it was a token, draw two cards.", [$token]);
        $this->assertSame($cards + 3, $this->inHand());
    }

    public function testUpToOneTargetAndNone(): void
    {
        $text = "When this creature enters, return up to one other target creature you control to its owner's hand. If you do, put a +1/+1 counter on this creature.";
        $alone = $this->casts($text, [], 'Creature');
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, []);
            $this->settle();
        }
        $this->assertSame(0, $this->counters($alone));

        $second = $this->casts($text, [], 'Creature');
        $this->game->chooseTriggerTargets(0, ["o:{$alone}"]);
        $this->settle();
        $this->assertSame([GameObject::HAND, 1], [$this->zone($alone), $this->counters($second)]);
    }

    public function testInsteadOfWhatItWouldBe(): void
    {
        $hydra = $this->made(0, 'Creature', "Landfall — Whenever a land you control enters, put a +1/+1 counter on this creature. If that land is a Forest, put two +1/+1 counters on this creature instead.");
        foreach (['Mountain' => 1, 'Forest' => 3] as $land => $counters) {
            $this->game->players[0]->landsPlayed = 0;
            $this->game->priority = 0;
            $this->game->playLand(0, $this->hand(0, $land));
            $this->settle();
            $this->assertSame($counters, $this->counters($hydra), $land);
        }
    }

    public function testIfYouDoAndThereWasNothingToDoItTo(): void
    {
        $looter = $this->made(0, 'Artifact', '{0}: Discard a card. If you do, draw two cards.');
        $this->assertSame(0, $this->inHand());
        $this->uses($looter);
        $this->assertSame(0, $this->inHand(), 'No card to discard.');
        $card = $this->made(0, 'Creature', '', [], GameObject::HAND);
        $this->uses($looter);
        if ($this->game->decision(0) === 'discard') {
            $this->game->discard(0, [$card]);
            $this->settle();
        }
        $this->assertSame([GameObject::GRAVEYARD, 2], [$this->zone($card), $this->inHand()]);
    }

    public function testIfYouDontPay(): void
    {
        $text = "At the beginning of your end step, you may sacrifice an artifact. If you do, put a +1/+1 counter on this creature. If you don't, tap this creature.";
        $vampire = $this->made(0, 'Creature', $text);
        $artifact = $this->made(0, 'Artifact');
        $this->until(Step::End);
        $before = $this->saved();
        $this->answers('decline');
        $this->assertSame([GameObject::BATTLEFIELD, 0, true], [$this->zone($artifact), $this->counters($vampire), $this->game->objects[$vampire]->tapped]);

        $this->game = Game::fromArray($before);
        $this->answers('accept');
        $this->assertSame([GameObject::GRAVEYARD, 1, false], [$this->zone($artifact), $this->counters($vampire), $this->game->objects[$vampire]->tapped]);
    }

    public function testNothingToPayWithIsNotPaying(): void
    {
        $vampire = $this->made(0, 'Creature', "At the beginning of your end step, you may sacrifice an artifact. If you don't, tap this creature.");
        $this->until(Step::End);
        if ($this->game->choiceAwaiting() !== null) {
            $this->answers('decline');
        }
        $this->assertTrue($this->game->objects[$vampire]->tapped);
    }

    public function testCountersRemovedThisWay(): void
    {
        $luxa = $this->made(0, 'Artifact', '{0}: Remove all flood counters from this artifact. If no counters were removed this way, put a flood counter on this artifact and draw a card. Otherwise, you gain 4 life.');
        [$cards, $life] = [$this->inHand(), $this->life(0)];
        $this->uses($luxa);
        $this->assertSame([1, $cards + 1, $life], [$this->counters($luxa, 'flood'), $this->inHand(), $this->life(0)]);
        $this->uses($luxa);
        $this->assertSame([0, $cards + 1, $life + 4], [$this->counters($luxa, 'flood'), $this->inHand(), $this->life(0)]);
    }

    public function testWhatWasMilledThisWay(): void
    {
        $mill = 'Mill a card. If a land card was milled this way, you gain 1 life. Otherwise, each opponent loses 2 life.';
        [$mine, $theirs] = [$this->life(0), $this->life(1)];
        $this->casts($mill);
        $this->assertSame([$mine + 1, $theirs], [$this->life(0), $this->life(1)]);
        $this->made(0, 'Instant', '', [], GameObject::LIBRARY);
        $this->casts($mill);
        $this->assertSame([$mine + 1, $theirs - 2], [$this->life(0), $this->life(1)], 'The land of the first spell was not milled by the second.');
    }

    public function testAnAuraForOneAndForAnyOther(): void
    {
        $aura = "Enchant creature\nEnchanted creature gets +2/+2 as long as it's a Human. Otherwise, it can't attack or block.";
        $human = $this->made(1, 'Creature — Human');
        $elf = $this->made(1, 'Creature — Elf');
        $attacker = $this->made(0, 'Creature');
        $this->casts($aura, [$human], 'Enchantment — Aura');
        $this->casts($aura, [$elf], 'Enchantment — Aura');
        $this->assertSame([[4, 4], [2, 2]], [$this->stats($human), $this->stats($elf)]);
        $this->game->objects[$attacker]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        $this->passUntil(Step::DeclareBlockers);
        $blocks = fn (int $id): bool => $this->game->canBlock($this->game->objects[$id], $this->game->objects[$attacker]);
        $this->assertSame([true, false], [$blocks($human), $blocks($elf)]);
    }

    public function testAnAbilityForAFewCountersAndForMore(): void
    {
        $frog = $this->made(0, 'Creature', 'This creature has trample as long as it has two or fewer oil counters on it. Otherwise, it has hexproof.');
        foreach ([0 => 'trample', 2 => 'trample', 3 => 'hexproof'] as $oil => $has) {
            $this->game->objects[$frog]->counters = ['oil' => $oil];
            $this->assertSame([$has === 'trample', $has === 'hexproof'], [$this->game->hasKeyword($this->game->objects[$frog], 'trample'), $this->game->hasKeyword($this->game->objects[$frog], 'hexproof')], "{$oil}");
        }
    }

    public function testACardChosenInAGraveyard(): void
    {
        $text = "Choose target creature card in your graveyard. Return that card to the battlefield if its mana value is less than or equal to the number of lands you control. Otherwise, put it into your hand.";
        $this->lands(0, 'Forest', 2);
        foreach (['{2}' => GameObject::BATTLEFIELD, '{3}' => GameObject::HAND] as $cost => $zone) {
            $card = $this->made(0, 'Creature', '', ['manaCost' => $cost], GameObject::GRAVEYARD);
            $this->casts($text, [$card]);
            $this->assertSame($zone, $this->zone($card), $cost);
        }
    }

    public function testDayAndNight(): void
    {
        $clock = $this->made(0, 'Artifact', "{0}: If it's night, it becomes day. Otherwise, it becomes night.\nWhenever day becomes night or night becomes day, you gain 1 life.");
        $life = $this->life(0);
        $this->assertNull($this->game->dayNight);
        $this->uses($clock);
        $this->assertSame(['night', $life], [$this->game->dayNight, $this->life(0)], 'It was neither before.');
        $this->uses($clock);
        $this->assertSame(['day', $life + 1], [$this->game->dayNight, $this->life(0)], 'It becomes day once, and not night again.');
    }

    public function testWhatFollowsATargetIsAboutIt(): void
    {
        $bear = $this->made(0, 'Creature');
        $this->game->objects[$bear]->tapped = true;
        $this->casts('Untap target creature. Until end of turn, it gains trample.', [$bear]);
        $this->assertSame([false, true], [$this->game->objects[$bear]->tapped, $this->game->hasKeyword($this->game->objects[$bear], 'trample')]);
    }

    public function testTheCardThatWasDiscarded(): void
    {
        $this->made(0, 'Creature', '', ['power' => '5'], GameObject::HAND);
        $life = $this->life(1);
        $this->casts("When this creature enters, discard a card at random. If you discard a creature card this way, this creature deals damage equal to that card's power to target player.", [], 'Creature');
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, ['p:1']);
            $this->settle();
        }
        $this->assertSame($life - 5, $this->life(1));
    }

    public function testCountersOnWhatWasSacrificedInstead(): void
    {
        $saur = $this->made(0, 'Creature', "At the beginning of your end step, you may remove a +1/+1 counter from this creature. If you don't, sacrifice this creature and it deals damage equal to the number of +1/+1 counters on it to each creature without flying and each player.");
        $this->game->objects[$saur]->counters = ['+1/+1' => 3];
        $other = $this->made(1, 'Creature', '', ['toughness' => '3']);
        $life = $this->life(1);
        $this->until(Step::End);
        $this->answers('decline');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, $life - 3], [$this->zone($saur), $this->zone($other), $this->life(1)]);
    }

    public function testAsManyAsItsToughnessWas(): void
    {
        $rider = $this->made(0, 'Creature', "At the beginning of your end step, return this creature to its owner's hand. If you do, create a number of 1/1 white Soldier creature tokens equal to its toughness.", ['toughness' => '2']);
        $this->game->objects[$rider]->counters = ['+1/+1' => 1];
        $this->until(Step::End);
        $this->assertSame([GameObject::HAND, 3], [$this->zone($rider), $this->tokens('Soldier')]);
    }

    public function testBecomingTheCardThatWasRevealed(): void
    {
        $drifter = $this->made(0, 'Creature', "Flying\nAt the beginning of your end step, you may reveal the top card of your library. If you reveal a creature card this way, this creature becomes a copy of that card until end of turn, except it has flying.");
        $this->made(0, 'Creature', 'Trample', ['power' => '7', 'toughness' => '6'], GameObject::LIBRARY);
        $this->until(Step::End);
        $this->answers('accept');
        $this->assertSame([[7, 6], true, true], [$this->stats($drifter), $this->game->hasKeyword($this->game->objects[$drifter], 'flying'), $this->game->hasKeyword($this->game->objects[$drifter], 'trample')]);
    }

    public function testNotBecomingALand(): void
    {
        $drifter = $this->made(0, 'Creature', 'At the beginning of your end step, you may reveal the top card of your library. If you reveal a creature card this way, this creature becomes a copy of that card until end of turn.');
        $this->until(Step::End);
        $this->answers('accept');
        $this->assertSame([2, 2], $this->stats($drifter));
    }

    public function testWhatIsDoneLaterWaitsForTheSameCondition(): void
    {
        $text = "Untap target creature. If it's an Elf, put three charge counters on it. If you do, remove three charge counters from it at the beginning of the next end step.";
        $elf = $this->made(0, 'Creature — Elf');
        $ogre = $this->made(0, 'Creature — Ogre');
        $this->game->objects[$ogre]->counters = ['charge' => 3];
        $this->casts($text, [$elf]);
        $this->casts($text, [$ogre]);
        $this->assertSame([3, 3], [$this->counters($elf, 'charge'), $this->counters($ogre, 'charge')]);
        $this->until(Step::End);
        $this->assertSame([0, 3], [$this->counters($elf, 'charge'), $this->counters($ogre, 'charge')]);
    }

    public function testMoreOnTheOneThatEnteredInstead(): void
    {
        $this->lands(0, 'Forest', 4);
        $this->made(0, 'Creature', 'Whenever another creature you control enters, you may pay {G}. If you do, put a +1/+1 counter on it. If it\'s a Unicorn, put two +1/+1 counters on it instead.');
        foreach (['Creature — Elf' => 1, 'Creature — Unicorn' => 2] as $type => $counters) {
            $one = $this->casts('', [], $type);
            $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
            $this->assertSame($counters, $this->counters($one), $type);
        }
    }

    public function testEachSentenceAboutAnotherOne(): void
    {
        $shelinda = $this->made(0, 'Creature', "Whenever another creature you control enters, put a +1/+1 counter on that creature if its power is less than this creature's power. Otherwise, put a +1/+1 counter on this creature.");
        $first = $this->casts('', [], 'Creature');
        $this->assertSame([0, 1], [$this->counters($first), $this->counters($shelinda)], 'Neither is stronger.');
        $second = $this->casts('', [], 'Creature');
        $this->assertSame([1, 1], [$this->counters($second), $this->counters($shelinda)]);
    }

    public function testWhatAPlayerSacrificedThisWay(): void
    {
        $text = 'Target player sacrifices a creature of their choice. If a Goblin is sacrificed this way, that player creates two 1/1 black Goblin Rogue creature tokens.';
        $this->made(1, 'Creature — Elf');
        $this->casts($text, ['p:1']);
        $this->assertSame([0, 0], [$this->tokens('Goblin'), $this->tokens('Goblin', 1)]);
        $this->made(1, 'Creature — Goblin');
        $this->casts($text, ['p:1']);
        $this->assertSame([0, 2], [$this->tokens('Goblin'), $this->tokens('Goblin', 1)]);
    }

    public function testAnAttackerThatLeft(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control dies, draw a card if it was attacking. Otherwise, each opponent loses 1 life.');
        [$attacker, $home] = [$this->made(0, 'Creature'), $this->made(0, 'Creature')];
        $this->game->objects[$attacker]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        [$cards, $life] = [$this->inHand(), $this->life(1)];
        $this->casts('Destroy target creature.', [$attacker], 'Instant');
        $this->assertSame([$cards + 1, $life], [$this->inHand(), $this->life(1)]);
        $this->casts('Destroy target creature.', [$home], 'Instant');
        $this->assertSame([$cards + 1, $life - 1], [$this->inHand(), $this->life(1)]);
    }

    public function testAnAuraOnAnothersCreatureAndOnYourOwn(): void
    {
        $aura = "Enchant creature\nAs long as another player controls enchanted creature, it can't attack or block. Otherwise, this Aura has umbra armor.";
        [$theirs, $mine] = [$this->made(1, 'Creature'), $this->made(0, 'Creature')];
        $this->casts($aura, [$theirs], 'Enchantment — Aura');
        $umbra = $this->casts($aura, [$mine], 'Enchantment — Aura');
        $this->casts('Destroy target creature.', [$mine]);
        $this->casts('Destroy target creature.', [$theirs]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($mine), $this->zone($umbra), $this->zone($theirs)]);
    }

    public function testASavedPermanentThatLeftSaysHowItWas(): void
    {
        $wall = $this->made(1, 'Creature');
        $this->game->objects[$wall]->tapped = true;
        $this->casts("Return target creature to its owner's hand. If it was tapped, scry 1, then draw a card.", [$wall]);
        $saved = $this->saved();
        $at = array_search($wall, array_column($saved['objects'], 'id'), true);
        $left = array_key_first($saved['objects'][$at]['lastKnownDamage']);
        $this->assertSame(['tapped'], $saved['objects'][$at]['lastKnownDamage'][$left]['was']);

        $saved['objects'][$at]['lastKnownDamage'][$left]['was'] = ['invisible'];
        $this->expectException(GameException::class);
        Game::fromArray($saved);
    }
}
