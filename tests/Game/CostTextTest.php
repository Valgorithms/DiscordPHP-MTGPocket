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

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/**
 * What costs ask for besides mana, and what changes them, read and paid.
 *
 * @covers \MTGPocket\Game\CostText
 * @covers \MTGPocket\Game\Costs
 */
final class CostTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private static function reads(string $text, string $type = 'Creature — Bear', array $more = []): CardDefinition
    {
        return new CardDefinition($more + ['name' => 'Zorp', 'type' => $type, 'text' => $text, 'manaCost' => '{2}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []));
    }

    /** A card made for a test, whose whole text must be read. */
    private function made(int $seat, string $type, string $text = '', array $more = [], string $zone = GameObject::BATTLEFIELD): int
    {
        static $made = 0;
        $card = $more + ['name' => 'Costly Fixture '.++$made, 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
        $this->assertSame([], (new CardDefinition($card))->unsupported, $text);

        return $this->game->addCard($seat, $card, $zone)->id;
    }

    private function inHand(string $type, string $text = '', array $more = []): int
    {
        return $this->made(0, $type, $text, $more, GameObject::HAND);
    }

    /** Resolves the stack, saving and loading before every step, until it is done or a player must choose. */
    private function settle(): void
    {
        for ($i = 0; $i < 12 && $this->game->stack !== [] && $this->game->choiceAwaiting() === null; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->restore();
    }

    /** Empties Alice's hand and graveyard, so what a cost takes is known. */
    private function bare(): void
    {
        foreach ([...$this->game->players[0]->hand, ...$this->game->players[0]->graveyard] as $id) {
            $this->game->objects[$id]->moveTo(GameObject::EXILE);
        }
        $this->game->players[0]->hand = $this->game->players[0]->graveyard = [];
    }

    private function assertRefused(\Closure $does, string $why): void
    {
        try {
            $does();
        } catch (GameException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail($why);
    }

    /** What an ability's cost asks for, briefly: `sacrifice 2 {sub:Food}`. */
    private static function asks(array $items): array
    {
        return array_map(fn (array $item) => implode(' ', array_filter([$item['do'], $item['n'] ?? null, $item['kind'] ?? null, $item['what'] ?? null, ($item['other'] ?? false) ? 'other' : null, ($item['random'] ?? false) ? 'random' : null], fn ($part) => $part !== null)), $items);
    }

    /** @dataProvider costs */
    public function testActivationCosts(string $cost, array $asks): void
    {
        $card = self::reads("{$cost}: Target player gains 1 life.");
        $this->assertSame([], $card->unsupported, $cost);
        $this->assertSame($asks, self::asks($card->activated[0]['cost']['items']), $cost);
    }

    public static function costs(): array
    {
        $costs = [
            '{1}, Sacrifice a white creature' => ['sacrifice 1 {color:W&creature}'],
            'Sacrifice another creature or an artifact' => ['sacrifice 1 {creature|artifact} other'],
            'Sacrifice Zorp and a creature' => ['sacrifice 1 {creature}'],
            '{T}, Sacrifice a creature and a Swamp' => ['sacrifice 1 {creature}', 'sacrifice 1 {sub:Swamp}'],
            'Exile a creature you control' => ['exile 1 {creature}'],
            'Tap three untapped white creatures you control' => ['tap 3 {color:W&creature}'],
            'Tap another untapped Merfolk you control' => ['tap 1 {sub:Merfolk|changeling} other'],
            'Tap three untapped Advisors, Artificers, and/or Monks you control' => ['tap 3 {sub:Advisor|changeling|sub:Artificer|sub:Monk}'],
            'Return two lands you control to their owner\'s hand' => ['return 2 {land}'],
            'Discard a land card' => ['discard 1 {land}'],
            'Discard a card at random' => ['discard 1 random'],
            'Discard your hand' => ['discard_hand 0'],
            'Exile a card from your hand' => ['exile_hand 1'],
            'Exile two creature cards from your graveyard' => ['exile_graveyard 2 {creature}'],
            'Exile the top ten cards of your library' => ['exile_library 10'],
            'Remove a counter from Zorp' => ['remove 1'],
            'Remove two +1/+1 counters from among creatures you control' => ['remove 2 +1/+1 {creature}'],
            'Put a -1/-1 counter on Zorp' => ['put 1 -1/-1'],
            'Blight 2' => ['put 2 -1/-1 {creature}'],
            'Pay eight {E}' => ['energy 8'],
            'Collect evidence 3' => ['evidence 3'],
            'Sacrifice an artifact or discard a nonland card' => ['either'],
        ];

        return array_map(fn (string $cost, array $asks) => [$cost, $asks], array_keys($costs), $costs);
    }

    /** @dataProvider unread */
    public function testACostThatIsNotWhollyReadLeavesTheLineUnread(string $text): void
    {
        $this->assertNotSame([], self::reads($text)->unsupported, $text);
    }

    public static function unread(): array
    {
        return array_map(fn (string $text) => [$text], [
            'Sacrifice a creature you dislike: Draw a card.',
            'Tap an untapped creature: Draw a card.',
            'Tap a creature you control: Draw a card.',
            'Discard a card from an opponent\'s hand: Draw a card.',
            'Exile a card from an opponent\'s hand: Draw a card.',
            'Remove a loyalty counter from Zorp: Draw a card.',
            'Put a -0/-1 counter on Zorp: Draw a card.',
            'Whenever Zorp attacks, you may sacrifice a creature you dislike. If you do, draw a card.',
            'Whenever Zorp attacks, you may discard a land card. If you do, do a dance.',
            'At the beginning of your upkeep, sacrifice Zorp unless you do a dance.',
            // Two targets would each need their own.
            'Whenever Zorp attacks, you may discard a land card. If you do, tap target land and untap target creature.',
            'Zorp costs {2} less to cast if the moon is full.',
            'Zorp costs {X} less to cast.',
            'Spells you cast that taste good cost {1} less to cast.',
            'Spells of the chosen type you cast cost {1} less to cast.',
            '{2}: Draw a card. This ability costs {1} less to activate if the moon is full.',
            'Activated abilities of creatures you dislike cost {1} less to activate.',
            'Cycling—Do a dance.',
            'Echo—Pay a compliment.',
        ]);
    }

    public function testKeywordCosts(): void
    {
        foreach ([
            ['Cycling—Pay 2 life.', 'Creature', 'cycling', ['life 2'], 'Pay 2 life'],
            ['Echo—Discard a card.', 'Creature', 'echo', ['discard 1'], 'Discard a card'],
            ['Cumulative upkeep—Sacrifice a creature.', 'Creature', 'cumulative', ['sacrifice 1 {creature}'], 'Sacrifice a creature'],
            ['Evoke—Exile a black card from your hand.', 'Creature', 'evoke', ['exile_hand 1 {color:B}'], 'Exile a black card from your hand'],
            ['Eternalize—{2}{W}{W}, Discard a card.', 'Creature', 'eternalize', ['discard 1'], '{2}{W}{W}, Discard a card'],
            ["Draw a card.\nFlashback—{1}{U}, Pay 3 life.", 'Sorcery', 'flashback', ['life 3'], '{1}{U}, Pay 3 life'],
            ["Draw a card.\nBuyback—Sacrifice a land.", 'Instant', 'buyback', ['sacrifice 1 {land}'], 'Sacrifice a land'],
            ['Sacrifice two artifacts: Return Zorp from your graveyard to your hand.', 'Creature', 'regrow', ['sacrifice 2 {artifact}'], 'Sacrifice two artifacts'],
        ] as [$text, $type, $way, $asks, $says]) {
            $card = self::reads($text, $type);
            $this->assertSame([], $card->unsupported, $text);
            $this->assertSame($asks, self::asks($card->costItems[$way]), $text);
            $this->assertSame($says, $card->costText($way), $text);
        }
        $this->assertSame('Discard a card', self::reads('Morph—Discard a card.')->morph['cost']);
        // Plain mana stays as it was.
        $this->assertSame([], self::reads('Cycling {2}')->costItems);
        $this->assertSame('{2}', self::reads('Cycling {2}')->costText('cycling'));
    }

    public function testBoastAndNamedAbilities(): void
    {
        $game = $this->game;
        $boaster = $this->made(0, 'Creature — Warrior', 'Boast — {0}: You gain 1 life.');
        $named = $this->made(0, 'Creature — Monk', 'Stunning Strike — {0}: You gain 1 life.');
        $this->assertFalse($game->canActivate(0, $boaster, 0), 'It has not attacked.');
        $this->assertTrue($game->canActivate(0, $named, 0));
        $this->passUntil(Step::DeclareAttackers, 3);
        $game->declareAttackers(0, [$boaster]);
        $game->activate(0, $boaster, 0);
        $this->settle();
        $this->assertSame(21, $this->life(0));
        $this->assertFalse($this->game->canActivate(0, $boaster, 0), 'Once each turn.');
    }

    public function testSacrificesArePaidWithWhatIsWorthLeastAndNeverWithAnOpponents(): void
    {
        $altar = $this->made(0, 'Artifact', 'Sacrifice two creatures: Draw a card.');
        $big = $this->made(0, 'Creature', '', ['power' => '5', 'toughness' => '5']);
        $theirs = $this->made(1, 'Creature', '', ['power' => '1', 'toughness' => '1']);
        $this->assertFalse($this->game->canActivate(0, $altar, 0), 'One creature is not two.');
        $small = $this->made(0, 'Creature', '', ['power' => '1', 'toughness' => '1']);
        $middle = $this->made(0, 'Creature');
        $hand = count($this->game->players[0]->hand);
        $this->game->activate(0, $altar, 0);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($small), 'Paid as it is activated.');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($middle));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($big), $this->zone($theirs)]);
        $this->settle();
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
    }

    public function testAnotherCreatureIsNeverTheOneThatAsks(): void
    {
        $eater = $this->made(0, 'Creature', 'Sacrifice another creature or an artifact: Put a +1/+1 counter on this creature.');
        $this->assertFalse($this->game->canActivate(0, $eater, 0));
        $food = $this->made(0, 'Artifact');
        $this->game->activate(0, $eater, 0);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($food));
        $this->assertSame(1, $this->game->objects[$eater]->counter('+1/+1'));
    }

    public function testTheSacrificedCreatureIsKnownToTheAbility(): void
    {
        $altar = $this->made(0, 'Artifact', "Sacrifice a red creature: You gain life equal to the sacrificed creature's power.");
        $this->made(0, 'Creature', '', ['colors' => ['G']]);
        $this->assertFalse($this->game->canActivate(0, $altar, 0));
        $small = $this->made(0, 'Creature', '', ['colors' => ['R'], 'power' => '1']);
        $this->made(0, 'Creature', '', ['colors' => ['R'], 'power' => '4']);
        $this->game->activate(0, $altar, 0);
        $this->settle();
        $this->assertSame([24, GameObject::BATTLEFIELD], [$this->life(0), $this->zone($small)], 'The one that gives the most.');
    }

    public function testCreaturesTappedForACostDoNotAlsoGiveMana(): void
    {
        $elf = $this->made(0, 'Creature — Elf Druid', '{T}: Add {G}.');
        $other = $this->made(0, 'Creature — Elf');
        $drum = $this->made(0, 'Artifact', '{1}, Tap two untapped Elves you control: Draw a card.');
        $this->assertFalse($this->game->canActivate(0, $drum, 0), 'The Druid cannot be tapped twice.');
        $this->lands(0, 'Forest', 1);
        $this->game->activate(0, $drum, 0);
        $this->assertTrue($this->game->objects[$elf]->tapped && $this->game->objects[$other]->tapped);
        $this->settle();
        $this->assertFalse($this->game->canActivate(0, $drum, 0), 'They are tapped now.');
    }

    public function testWhatIsTappedCanBeWhatAsksUnlessItTapsAnyway(): void
    {
        $scholar = $this->made(0, 'Creature — Wizard', 'Tap an untapped Wizard you control: You gain 1 life.');
        $cohort = $this->made(0, 'Creature — Ally', '{T}, Tap an untapped Ally you control: You gain 1 life.');
        $this->assertFalse($this->game->canActivate(0, $cohort, 0), 'There is no other Ally.');
        $this->game->activate(0, $scholar, 0);
        $this->settle();
        $this->assertTrue($this->game->objects[$scholar]->tapped);
        $this->assertFalse($this->game->canActivate(0, $scholar, 0));
        $this->made(0, 'Creature — Ally');
        $this->assertTrue($this->game->canActivate(0, $cohort, 0));
    }

    public function testCardsInHandGraveyardAndLibraryPay(): void
    {
        $this->bare();
        $source = $this->made(0, 'Artifact', "Discard a land card: You gain 1 life.\nExile two creature cards from your graveyard: You gain 2 life.\nExile the top two cards of your library: You gain 3 life.\nPut a card from your hand on top of your library: You gain 4 life.\nDiscard your hand: You gain 5 life.");
        $bolt = $this->inHand('Instant', 'Draw a card.');
        $this->assertFalse($this->game->canActivate(0, $source, 0), 'No land card.');
        $land = $this->inHand('Land');
        $this->game->activate(0, $source, 0);
        $this->settle();
        $this->assertSame([21, GameObject::GRAVEYARD, GameObject::HAND], [$this->life(0), $this->zone($land), $this->zone($bolt)]);
        $this->assertFalse($this->game->canActivate(0, $source, 1));
        $dead = [$this->made(0, 'Creature', '', [], GameObject::GRAVEYARD), $this->made(0, 'Creature', '', [], GameObject::GRAVEYARD)];
        $this->game->activate(0, $source, 1);
        $this->settle();
        $this->assertSame([23, GameObject::EXILE, GameObject::EXILE], [$this->life(0), ...array_map($this->zone(...), $dead)]);
        $library = $this->game->players[0]->library;
        $this->game->activate(0, $source, 2);
        $this->settle();
        $this->assertSame(array_slice($library, 0, -2), $this->game->players[0]->library, 'The end of the list is its top.');
        $this->game->activate(0, $source, 3);
        $this->settle();
        $this->assertSame($bolt, array_key_last(array_flip($this->game->players[0]->library)));
        $this->assertSame([], $this->game->players[0]->hand);
        $this->assertTrue($this->game->canActivate(0, $source, 4), 'An empty hand can be discarded.');
        $this->game->activate(0, $source, 4);
        $this->settle();
        $this->assertSame(35, $this->life(0));
    }

    public function testCountersAndLifePay(): void
    {
        $keeper = $this->made(0, 'Creature', "Remove two +1/+1 counters from among creatures you control: You gain 1 life.\nPut a -1/-1 counter on this creature: Untap this creature.", ['power' => '1', 'toughness' => '3']);
        $other = $this->made(0, 'Creature');
        $this->game->objects[$keeper]->addCounters('+1/+1', 1);
        $this->assertFalse($this->game->canActivate(0, $keeper, 0));
        $this->game->objects[$other]->addCounters('+1/+1', 1);
        $this->game->activate(0, $keeper, 0);
        $this->settle();
        $this->assertSame([0, 0, 21], [$this->game->objects[$keeper]->counter('+1/+1'), $this->game->objects[$other]->counter('+1/+1'), $this->life(0)]);
        $this->game->objects[$keeper]->tapped = true;
        $this->game->activate(0, $keeper, 1);
        $this->settle();
        $this->assertSame([1, false], [$this->game->objects[$keeper]->counter('-1/-1'), $this->game->objects[$keeper]->tapped]);

        $axe = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +3/+0.\nEquip—Pay 3 life.");
        $this->game->activate(0, $axe, 0, ["o:{$other}"]);
        $this->settle();
        $this->assertSame([18, $other], [$this->life(0), $this->game->objects[$axe]->attachedTo]);
        $this->game->players[0]->life = 2;
        $this->assertFalse($this->game->canActivate(0, $axe, 0));
    }

    public function testEquipOnlyOntoTheKindItNames(): void
    {
        $sword = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +1/+1.\nEquip legendary creature {0}");
        $plain = $this->made(0, 'Creature');
        $legend = $this->made(0, 'Legendary Creature', '', ['supertypes' => ['Legendary']]);
        $this->assertRefused(fn () => $this->game->activate(0, $sword, 0, ["o:{$plain}"]), 'Not legendary.');
        $this->game->activate(0, $sword, 0, ["o:{$legend}"]);
        $this->settle();
        $this->assertSame($legend, $this->game->objects[$sword]->attachedTo);
    }

    public function testAdditionalCostsOfSpells(): void
    {
        $this->bare();
        $spell = $this->inHand('Sorcery', "As an additional cost to cast this spell, sacrifice an artifact or discard a card.\nYou gain 5 life.");
        $this->assertFalse($this->game->canCast(0, $spell), 'It cannot discard itself.');
        $card = $this->inHand('Creature');
        $this->assertTrue($this->game->canCast(0, $spell));
        $relic = $this->made(0, 'Artifact');
        $this->game->cast(0, $spell);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], [$this->zone($relic), $this->zone($card)], 'The first of the two that can be paid.');
        $this->settle();
        $this->assertSame(25, $this->life(0));

        // Paid even when the spell is countered or does nothing, and with the mana when it can't be.
        $or = $this->inHand('Sorcery', "As an additional cost to cast this spell, pay {2} or sacrifice an artifact.\nYou gain 5 life.");
        $this->assertFalse($this->game->canCast(0, $or));
        $lands = $this->lands(0, 'Forest', 2);
        $this->game->cast(0, $or);
        $this->settle();
        $this->assertSame([30, true, true], [$this->life(0), ...array_map(fn (int $id) => $this->game->objects[$id]->tapped, $lands)]);
    }

    public function testOtherWaysToCastASpell(): void
    {
        $this->bare();
        $game = $this->game;
        $free = $this->inHand('Instant', "You may return two Islands you control to their owner's hand rather than pay this spell's mana cost.\nYou gain 2 life.", ['manaCost' => '{4}{U}']);
        $this->lands(0, 'Island', 1);
        $this->assertFalse($game->canCast(0, $free, 'conditional'));
        $this->lands(0, 'Island', 1);
        $game->cast(0, $free, 0, [], 'conditional');
        $this->settle();
        $this->assertSame([22, 2], [$this->life(0), count($this->game->players[0]->hand)]);

        $onlyThen = $this->inHand('Instant', "If it's not your turn, you may exile a blue card from your hand rather than pay this spell's mana cost.\nYou gain 2 life.", ['manaCost' => '{4}{U}', 'colors' => ['U']]);
        $this->inHand('Creature', '', ['colors' => ['U']]);
        $this->assertFalse($this->game->canCast(0, $onlyThen, 'conditional'), 'It is your turn.');

        $evoked = $this->inHand('Creature', "When this creature enters, you gain 3 life.\nEvoke—Exile a black card from your hand.", ['manaCost' => '{4}{B}', 'colors' => ['B']]);
        $this->assertFalse($this->game->canCast(0, $evoked, 'evoke'), 'It cannot exile itself.');
        $pitched = $this->inHand('Creature', '', ['colors' => ['B']]);
        $this->game->cast(0, $evoked, 0, [], 'evoke');
        $this->settle();
        $this->assertSame([25, GameObject::EXILE, GameObject::GRAVEYARD], [$this->life(0), $this->zone($pitched), $this->zone($evoked)]);
    }

    public function testFlashbackBuybackCyclingAndReturningAskForMore(): void
    {
        $this->bare();
        $back = $this->made(0, 'Sorcery', "You gain 1 life.\nFlashback—Pay 3 life.", [], GameObject::GRAVEYARD);
        $this->game->cast(0, $back, 0, [], 'fb');
        $this->settle();
        $this->assertSame([18, GameObject::EXILE], [$this->life(0), $this->zone($back)]);

        $again = $this->inHand('Instant', "You gain 1 life.\nBuyback—Sacrifice a land.");
        $this->assertFalse($this->game->canCast(0, $again, 'buyback'));
        [$land] = $this->lands(0, 'Forest', 1);
        $this->game->cast(0, $again, 0, [], 'buyback');
        $this->settle();
        $this->assertSame([19, GameObject::HAND, GameObject::GRAVEYARD], [$this->life(0), $this->zone($again), $this->zone($land)]);

        $wraith = $this->inHand('Creature', 'Cycling—Pay 2 life.');
        $this->game->cycle(0, $wraith);
        $this->settle();
        $this->assertSame([17, GameObject::GRAVEYARD], [$this->life(0), $this->zone($wraith)]);
        $poor = $this->inHand('Creature', 'Cycling—Pay 2 life.');
        $this->game->players[0]->life = 1;
        $this->assertFalse($this->game->canCycle(0, $poor));
        $this->game->players[0]->life = 20;

        $this->bare();
        $skaab = $this->made(0, 'Creature', 'Discard two cards: Return this card from your graveyard to the battlefield tapped.', [], GameObject::GRAVEYARD);
        $this->inHand('Creature');
        $this->assertRefused(fn () => $this->game->regrow(0, $skaab), 'One card is not two.');
        $this->inHand('Creature');
        $this->game->regrow(0, $skaab);
        $this->assertSame([], $this->game->players[0]->hand);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($skaab), $this->game->objects[$skaab]->tapped]);
    }

    public function testUpkeepCostsAskForMoreEachTurn(): void
    {
        $echo = $this->inHand('Creature', 'Echo—Discard a card.');
        $kraken = $this->made(0, 'Creature', 'Cumulative upkeep—Sacrifice a land.');
        $this->lands(0, 'Island', 2);
        $this->inHand('Creature');
        $this->inHand('Creature');
        $this->game->cast(0, $echo);
        $this->settle();
        $lands = fn () => count(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isLand()));
        $hand = count($this->game->players[0]->hand);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame([1, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$lands(), $this->zone($kraken), $this->zone($echo)], 'One land for one age counter.');
        $this->assertCount($hand, $this->game->players[0]->hand, 'A card drawn, a card discarded for echo.');
        $this->passUntil(Step::PrecombatMain, 5);
        $this->assertSame([1, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$lands(), $this->zone($kraken), $this->zone($echo)], 'Two lands are needed now; echo is paid only once.');
    }

    public function testAPlayerChoosesWhetherToPay(): void
    {
        $merchant = 'When this creature enters, you may sacrifice another creature. If you do, draw a card and put a +1/+1 counter on this creature.';
        $merchant = str_replace('another creature', 'another creature or artifact', $merchant);
        $food = $this->made(0, 'Artifact');
        $first = $this->inHand('Creature', $merchant);
        $this->game->cast(0, $first);
        $this->settle();
        $this->assertSame('optional_cost', $this->game->decision(0));
        $choice = $this->game->choiceAwaiting();
        $this->assertTrue($this->game->canPayOptional(0, 'optional_cost'));
        $this->assertStringContainsString('sacrifice another creature or artifact', \MTGPocket\Game\OptionalChoices::text($choice, 'prompt'));
        $this->assertRefused(fn () => $this->game->chooseOptional(1, 'optional_cost', $choice['id'], 'accept'), 'Not the opponent\'s to choose.');
        $declined = Game::fromArray($this->saved());
        $declined->chooseOptional(0, 'optional_cost', $choice['id'], 'decline');
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$declined->objects[$food]->zone, $declined->objects[$first]->counter('+1/+1')]);

        $hand = count($this->game->players[0]->hand);
        $this->game->chooseOptional(0, 'optional_cost', $choice['id'], 'accept');
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 1], [$this->zone($food), $this->game->objects[$first]->counter('+1/+1')]);
        $this->assertCount($hand + 1, $this->game->players[0]->hand);

        // With nothing to give up there is nothing to ask.
        $this->game->objects[$first]->moveTo(GameObject::EXILE);
        $lone = $this->newGame();
        $second = $this->inHand('Creature', $merchant);
        $lone->cast(0, $second);
        $this->settle();
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(0, $this->game->objects[$second]->counter('+1/+1'));
    }

    public function testManaAndMoreAreBothPaid(): void
    {
        $smelter = $this->inHand('Creature', 'When this creature enters, you may pay {1} and sacrifice an artifact. If you do, target player loses 4 life.');
        $relic = $this->made(0, 'Artifact');
        $this->game->cast(0, $smelter);
        $this->settle();
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->settle();
        $this->assertNull($this->game->choiceAwaiting(), 'There is no mana.');
        $this->assertSame([20, GameObject::BATTLEFIELD], [$this->life(1), $this->zone($relic)]);

        [$land] = $this->lands(0, 'Mountain', 1);
        $this->game->cast(0, $this->inHand('Creature', 'When this creature enters, you may pay {1} and sacrifice an artifact. If you do, target player loses 4 life.'));
        $this->settle();
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->settle();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame([16, GameObject::GRAVEYARD, true], [$this->life(1), $this->zone($relic), $this->game->objects[$land]->tapped]);
    }

    public function testWhatFollowsIsAboutTheEventAndTheSacrifice(): void
    {
        $this->made(0, 'Enchantment', "Whenever you cast an instant or sorcery spell, you may tap two untapped creatures you control. If you do, copy that spell. You may choose new targets for the copy.");
        $this->made(0, 'Creature');
        $this->made(0, 'Creature');
        $this->game->cast(0, $this->inHand('Sorcery', 'You gain 3 life.'));
        $this->settle();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame(26, $this->life(0), 'The spell and its copy.');

        $this->newGame();
        $this->made(0, 'Creature', '', ['manaCost' => '{4}']);
        $this->game->cast(0, $this->inHand('Creature', 'When this creature enters, you may sacrifice another nonland permanent. If you do, each opponent loses life equal to the mana value of the sacrificed permanent.'));
        $this->settle();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame(16, $this->life(1));
    }

    public function testUnlessItIsPaid(): void
    {
        $hawk = "When this creature enters, sacrifice it unless you return an artifact you control to its owner's hand.";
        $lost = $this->inHand('Creature', $hawk);
        $this->game->cast(0, $lost);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($lost), 'It cannot be paid, so nothing is asked.');

        $relic = $this->made(0, 'Artifact');
        $kept = $this->inHand('Creature', $hawk);
        $this->game->cast(0, $kept);
        $this->settle();
        $choice = $this->game->choiceAwaiting();
        $declined = Game::fromArray($this->saved());
        $declined->chooseOptional(0, 'optional_cost', $choice['id'], 'decline');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$declined->objects[$kept]->zone, $declined->objects[$relic]->zone]);
        // The practice bot pays when it can.
        PracticeBot::act($this->game, 0);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND], [$this->zone($kept), $this->zone($relic)]);
    }

    public function testAnUpkeepThatCountsAsksForThatMuch(): void
    {
        $geist = $this->made(0, 'Creature', 'At the beginning of your upkeep, sacrifice this creature unless you pay {1} for each other creature you control.');
        $this->made(0, 'Creature');
        $this->made(0, 'Creature');
        $this->lands(0, 'Island', 2);
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertSame('{2}', $this->game->choiceAwaiting()['mana']);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($geist));
    }

    public function testDamageUnlessItIsPaid(): void
    {
        $this->made(0, 'Creature', 'At the beginning of your upkeep, this creature deals 2 damage to you unless you pay {B}{B}.');
        $this->made(0, 'Creature', 'At the beginning of your upkeep, if your opponents control no creatures, this creature deals 4 damage to you.');
        $this->made(1, 'Creature');
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertSame([18, null], [$this->life(0), $this->game->choiceAwaiting()], 'Nothing to pay with; and an opponent has a creature.');
        $this->lands(0, 'Swamp', 2);
        $this->passUntil(Step::Upkeep, 5);
        $this->settle();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame(18, $this->life(0));
    }

    public function testThePracticeBotLeavesASpellThatThisTargetMakesDearer(): void
    {
        $attacker = $this->made(0, 'Creature');
        $blocker = $this->made(1, 'Creature');
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->made(0, 'Creature — Wizard');
        $trick = $this->inHand('Instant', "This spell costs {2} less to cast if it targets a Wizard.\nTarget creature gets +2/+2 until end of turn.", ['manaCost' => '{2}']);
        $this->game->declareAttackers(0, [$attacker]);
        $this->passUntil(Step::DeclareBlockers, 3);
        $this->game->declareBlockers(1, [$blocker => $attacker]);
        $this->assertTrue($this->game->canCast(0, $trick), 'At the Wizard.');
        PracticeBot::act($this->game, 0);
        $this->assertSame(GameObject::HAND, $this->zone($trick));
    }

    public function testATamperedCostIsRefused(): void
    {
        $this->made(0, 'Artifact');
        $this->game->cast(0, $this->inHand('Creature', 'When this creature enters, you may sacrifice another creature or artifact. If you do, draw a card.'));
        $this->settle();
        $saved = $this->saved();
        Game::fromArray($saved);
        foreach ([['items', [['do' => 'win', 'n' => 1, 'text' => '']]], ['items', 'nothing'], ['mana', 'free'], ['then', [['amount' => 1]]], ['else', 'x'], ['aim', 7], ['items', [['do' => 'life', 'n' => -20, 'text' => '']]]] as [$key, $value]) {
            $bad = $saved;
            $bad['pendingChoice'][$key] = $value;
            $this->assertRefused(fn () => Game::fromArray($bad), "{$key} is not checked.");
        }
    }

    public function testSpellsThatCostLessByThemselves(): void
    {
        $spell = $this->inHand('Instant', "This spell costs {2} less to cast if it targets a tapped creature.\nDestroy target creature.", ['manaCost' => '{2}{B}']);
        $this->lands(0, 'Swamp', 1);
        $upright = $this->made(1, 'Creature');
        $this->assertFalse($this->game->canCast(0, $spell));
        $tapped = $this->made(1, 'Creature');
        $this->game->objects[$tapped]->tapped = true;
        $this->assertTrue($this->game->canCast(0, $spell), 'It could target the tapped one.');
        $this->assertRefused(fn () => $this->game->cast(0, $spell, 0, ["o:{$upright}"]), 'The other costs {2}{B}.');
        $this->game->cast(0, $spell, 0, ["o:{$tapped}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($tapped));

        // Only colored mana: Khalni Hydra.
        $hydra = $this->inHand('Creature', 'This spell costs {G} less to cast for each green creature you control.', ['manaCost' => '{G}{G}{G}']);
        $this->made(0, 'Creature', '', ['colors' => ['G']]);
        $this->made(0, 'Creature', '', ['colors' => ['R']]);
        $this->lands(0, 'Forest', 1);
        $this->assertFalse($this->game->canCast(0, $hydra));
        $this->made(0, 'Creature', '', ['colors' => ['G']]);
        $this->assertTrue($this->game->canCast(0, $hydra));

        $total = $this->inHand('Creature', 'This spell costs {X} less to cast, where X is the total power of creatures you control.', ['manaCost' => '{8}']);
        $this->assertFalse($this->game->canCast(0, $total), 'Six power, and one Forest.');
        $this->made(0, 'Creature', '', ['power' => '1']);
        $this->assertTrue($this->game->canCast(0, $total));
    }

    public function testSpellsThatCostMoreOrLessBecauseOfOthers(): void
    {
        $this->made(0, 'Creature', 'Red spells and white spells you cast cost {1} less to cast.');
        $red = $this->inHand('Sorcery', 'You gain 1 life.', ['manaCost' => '{1}', 'colors' => ['R']]);
        $blue = $this->inHand('Sorcery', 'You gain 1 life.', ['manaCost' => '{1}', 'colors' => ['U']]);
        $this->assertTrue($this->game->canCast(0, $red));
        $this->assertFalse($this->game->canCast(0, $blue));

        // The second spell each turn, of whatever kind.
        $this->newGame();
        $this->made(0, 'Creature', 'The second spell you cast each turn costs {2} less to cast.');
        $second = $this->inHand('Sorcery', 'You gain 1 life.', ['manaCost' => '{2}']);
        $this->assertFalse($this->game->canCast(0, $second));
        $this->game->cast(0, $this->inHand('Sorcery', 'You gain 1 life.'));
        $this->settle();
        $this->assertTrue($this->game->canCast(0, $second));
        $this->game->cast(0, $second);
        $this->settle();
        $this->assertFalse($this->game->canCast(0, $this->inHand('Sorcery', 'You gain 1 life.', ['manaCost' => '{2}'])), 'This would be the third.');

        // More, for spells that target it.
        $this->newGame();
        $guarded = $this->made(1, 'Creature', 'Spells your opponents cast that target this creature cost {2} more to cast.');
        $open = $this->made(1, 'Creature');
        $bolt = $this->inHand('Instant', 'Destroy target creature.');
        $this->assertTrue($this->game->canCast(0, $bolt), 'There is another to target.');
        $this->assertRefused(fn () => $this->game->cast(0, $bolt, 0, ["o:{$guarded}"]), 'That costs {2}.');
        $this->game->cast(0, $bolt, 0, ["o:{$open}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($open));
    }

    public function testColoredReductionsTakeOnlyWhatTheySay(): void
    {
        $this->made(0, 'Creature', 'Cleric spells you cast cost {W}{B} less to cast. This effect reduces only the amount of colored mana you pay.');
        $this->assertTrue($this->game->canCast(0, $this->inHand('Creature — Cleric', '', ['manaCost' => '{W}'])));
        $this->assertFalse($this->game->canCast(0, $this->inHand('Creature — Cleric', '', ['manaCost' => '{1}{W}'])), 'Not the generic mana.');
        $this->newGame();
        $this->made(0, 'Creature', 'White spells you cast cost {W} more to cast.');
        $dear = $this->inHand('Creature', '', ['manaCost' => '{0}', 'colors' => ['W']]);
        $this->lands(0, 'Forest', 1);
        $this->assertFalse($this->game->canCast(0, $dear));
        $this->lands(0, 'Plains', 1);
        $this->assertTrue($this->game->canCast(0, $dear));
    }

    public function testAbilitiesThatCostLess(): void
    {
        $scroll = $this->made(0, 'Artifact', '{3}: You gain 1 life. This ability costs {1} less to activate for each Island you control.');
        $lands = $this->lands(0, 'Island', 1);
        $this->assertFalse($this->game->canActivate(0, $scroll, 0));
        $this->lands(0, 'Island', 1);
        $this->game->activate(0, $scroll, 0);
        $this->settle();
        $this->assertSame([21, 1], [$this->life(0), count(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->tapped))]);
        unset($lands);

        // Never below one mana.
        $this->newGame();
        $this->made(0, 'Enchantment', "Activated abilities of creatures you control cost {2} less to activate. This effect can't reduce the mana in that cost to less than one mana.");
        $bear = $this->made(0, 'Creature', '{2}: You gain 1 life.');
        $rock = $this->made(0, 'Artifact', '{2}: You gain 1 life.');
        $this->assertFalse($this->game->canActivate(0, $bear, 0));
        $this->lands(0, 'Forest', 1);
        $this->assertTrue($this->game->canActivate(0, $bear, 0));
        $this->assertFalse($this->game->canActivate(0, $rock, 0), 'Not a creature.');

        // Equip abilities that target it.
        $this->newGame();
        $champion = $this->made(0, 'Creature', 'Equip abilities you activate that target this creature cost {3} less to activate.');
        $other = $this->made(0, 'Creature');
        $axe = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +1/+0.\nEquip {3}");
        $this->assertRefused(fn () => $this->game->activate(0, $axe, 0, ["o:{$other}"]), 'That costs {3}.');
        $this->game->activate(0, $axe, 0, ["o:{$champion}"]);
        $this->settle();
        $this->assertSame($champion, $this->game->objects[$axe]->attachedTo);
    }
}
