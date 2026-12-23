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
 * One counter of a kind of a player's choice, foretell that is given, what is
 * asked of a card's controller's graveyard, the first card drawn that is
 * revealed, and other wordings that few cards have.
 *
 * @covers \MTGPocket\Game\CastText
 * @covers \MTGPocket\Game\EndowText
 * @covers \MTGPocket\Game\HappeningText
 * @covers \MTGPocket\Game\StandingText
 * @covers \MTGPocket\Game\WordingText
 */
final class OddWordingsTest extends CopyTestCase
{
    private function says(string $option, int $seat = 0): void
    {
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    private function word(string $word, int $seat = 0): void
    {
        $this->assertSame('word', $this->game->decision($seat));
        $this->game->chooseWord($seat, $this->game->choiceAwaiting()['id'], $word);
        $this->settle();
    }

    private function aims(int|string ...$targets): void
    {
        $this->assertNotNull($this->game->triggerAwaitingTargets());
        $this->game->chooseTriggerTargets(0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    private function held(string $type, string $cost = '{0}', string $name = 'Held', string $text = '', int $seat = 0): int
    {
        return $this->made($seat, $type, $text, ['name' => $name, 'manaCost' => $cost], GameObject::HAND);
    }

    private function buried(int $seat, string $name = 'Bones', string $type = 'Creature — Skeleton'): int
    {
        return $this->made($seat, $type, '', ['name' => $name], GameObject::GRAVEYARD);
    }

    private function onTop(int $seat, string $type, string $name, string $text = '', string $cost = '{0}'): int
    {
        return $this->made($seat, $type, $text, ['name' => $name, 'manaCost' => $cost], GameObject::LIBRARY);
    }

    private function worn(int $id, int $on): int
    {
        $this->game->objects[$id]->attachedTo = $on;

        return $id;
    }

    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    private function cast(int $id, array $targets = [], int $x = 0, string|array $how = ''): void
    {
        $this->game->cast(0, $id, $x, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets), $how);
        $this->settle();
    }

    public function testAPlayerChoosesWhichCounterThereIsAnotherOf(): void
    {
        $bear = $this->bear(0);
        $this->game->objects[$bear]->addCounters('+1/+1', 1);
        $this->game->objects[$bear]->addCounters('oil', 2);
        $module = $this->made(0, 'Artifact', '{T}: Choose a counter on target permanent or player. Give that permanent or player another counter of that kind.');
        $this->game->activate(0, $module, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame('word', $this->game->decision(0));
        $this->rejects(fn () => $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'charge'));
        $this->word('oil');
        $this->assertSame([1, 3], [$this->counters($bear), $this->counters($bear, 'oil')]);
    }

    public function testACounterOfAKindThatIsThereGoesOnWhatHasNone(): void
    {
        $bird = $this->bear(0, 'Bird', 'Flying');
        $has = $this->bear(0, 'Has');
        $this->game->objects[$has]->addCounters('shield', 1);
        $text = 'Whenever you attack, choose a counter on a permanent you control. Put a counter of that kind on target permanent you control if it doesn\'t have a counter of that kind on it.';
        $this->made(0, 'Enchantment', $text);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$bird]);
        $this->aims($bird);
        $this->assertSame([1, 1], [$this->counters($bird, 'shield'), $this->counters($has, 'shield')]);
        // What has it already gets no other.
        $this->game = $this->newGame();
        $has = $this->bear(0, 'Has');
        $this->game->objects[$has]->addCounters('shield', 1);
        $this->made(0, 'Enchantment', $text);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$has]);
        $this->aims($has);
        $this->assertSame(1, $this->counters($has, 'shield'));
    }

    public function testCardsInAHandAreGivenForetellForLess(): void
    {
        $devourer = $this->bear(0, 'Devourer', "Each nonland card in your hand without foretell has foretell. Its foretell cost is equal to its mana cost reduced by {2}.\nWhenever you foretell a card, CARDNAME gets +2/+0 until end of turn.");
        $big = $this->held('Creature — Giant', '{3}{G}', 'Big');
        $own = $this->held('Creature — Giant', '{5}{G}', 'Own', 'Foretell {G}');
        $theirs = $this->held('Creature — Giant', '{3}{G}', 'Theirs', '', 1);
        $land = $this->held('Land', '', 'Barren');
        $costs = fn (int $id): ?string => $this->game->objects[$id]->printed()->altCosts['foretell'] ?? null;
        $this->game->plays(0);
        $this->assertSame(['{1}{G}', '{G}', null, null], array_map($costs, [$big, $own, $theirs, $land]));
        $this->lands(0, 'Forest', 2);
        $this->game->foretell(0, $big);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($big));
        $this->assertSame(4, $this->game->power($this->game->objects[$devourer]), 'It triggers.');
        $this->does('Destroy target creature.', [$devourer]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->cast($big, [], 0, 'ft');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($big), 'Two mana paid for it.');
    }

    public function testALandTappedForTwoOrMoreMakesOneColorless(): void
    {
        $this->made(0, 'Artifact', "If a land is tapped for two or more mana, it produces {C} instead of any other type and amount.\nEach spell a player casts costs {1} more to cast for each other spell that player has cast this turn.");
        $this->passUntil(Step::PrecombatMain);
        $temple = $this->made(0, 'Land', '{T}: Add {C}{C}.', ['name' => 'Temple', 'manaCost' => null]);
        $rock = $this->held('Artifact', '{2}', 'Rock');
        $this->rejects(fn () => $this->game->cast(0, $rock));
        $relic = $this->held('Artifact', '{1}', 'Relic');
        $this->cast($relic);
        $this->assertTrue($this->game->objects[$temple]->tapped);
        // A land that makes one, and an artifact that makes two, are as they were.
        $this->lands(0, 'Forest', 1);
        $this->made(0, 'Artifact', '{T}: Add {C}{C}.', ['name' => 'Ring']);
        $this->cast($rock);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($rock), 'Two, and one more as it is the second spell.');
        // The third costs two more.
        $free = $this->held('Artifact', '{0}', 'Free');
        $this->lands(0, 'Forest', 1);
        $this->rejects(fn () => $this->game->cast(0, $free));
        $this->lands(0, 'Forest', 1);
        $this->cast($free);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($free));
    }

    public function testWhatIsWithinItsControllersGraveyard(): void
    {
        $text = "Choose one —\n• Counter target spell with mana value less than or equal to the number of cards in its controller's graveyard.\n• Destroy target creature with mana value less than or equal to the number of cards in its controller's graveyard.";
        $bear = $this->bear(1);
        $this->buried(1);
        $this->buried(0, 'Mine');
        $this->buried(0, 'Also mine');
        $this->passUntil(Step::PrecombatMain);
        $loch = $this->made(0, 'Instant', $text, ['name' => 'Loch', 'manaCost' => '{0}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $loch, 0, ["o:{$bear}"], ['modes' => [1]]));
        $this->buried(1, 'Second');
        $this->cast($loch, [$bear], 0, ['modes' => [1]]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
        // A spell of its controller, who has three cards there with the one that was used.
        $spell = $this->held('Artifact', '{4}', 'Four');
        $this->lands(0, 'Forest', 4);
        $this->game->cast(0, $spell);
        $again = $this->made(0, 'Instant', $text, ['name' => 'Loch', 'manaCost' => '{0}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $again, 0, ['s:'.$this->game->stack[0]['id']], ['modes' => [0]]));
        $this->buried(0, 'Fourth');
        $this->cast($again, ['s:'.$this->game->stack[0]['id']], 0, ['modes' => [0]]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($spell));
    }

    public function testUpToTwiceXTargets(): void
    {
        $cards = [$this->buried(1), $this->buried(1, 'Two'), $this->buried(0, 'Three')];
        $this->passUntil(Step::PrecombatMain);
        $this->lands(0, 'Swamp', 1);
        $spell = $this->made(0, 'Instant', 'Exile up to twice X target cards from graveyards.', ['manaCost' => '{X}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 1, array_map(fn (int $id) => "o:{$id}", $cards)));
        $this->cast($spell, [$cards[0], $cards[2]], 1);
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD, GameObject::EXILE], array_map($this->zone(...), $cards));
    }

    public function testACreatureCardLeavesAnOpponentsGraveyard(): void
    {
        $titan = $this->made(0, 'Creature — Giant', 'Whenever a creature card leaves an opponent\'s graveyard, you may discard a card. If you do, return CARDNAME from your graveyard to your hand.', ['name' => 'Titan'], GameObject::GRAVEYARD);
        $mine = $this->buried(0, 'Mine');
        $theirs = $this->buried(1, 'Theirs');
        $noCreature = $this->buried(1, 'Scroll', 'Sorcery');
        $scrap = $this->held('Artifact');
        $this->does('Exile target card from a graveyard.', [$mine]);
        $this->assertNull($this->game->choiceAwaiting());
        $this->does('Exile target card from a graveyard.', [$noCreature]);
        $this->assertNull($this->game->choiceAwaiting());
        $this->does('Exile target card from a graveyard.', [$theirs]);
        $this->assertSame('discard', $this->game->decision(0));
        $this->game->discard(0, [$scrap]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], [$this->zone($scrap), $this->zone($titan)]);
    }

    public function testAPlayerCantGainLifeThisTurn(): void
    {
        $this->passUntil(Step::PrecombatMain);
        $spell = $this->made(0, 'Instant', 'CARDNAME deals 4 damage to target player or planeswalker. The damage can\'t be prevented. If that player or that planeswalker\'s controller would gain life this turn, that player gains no life instead.', [], GameObject::HAND);
        $this->cast($spell, ['p:1']);
        $this->does('Each player gains 3 life.');
        $this->assertSame([23, 16], [$this->life(0), $this->life(1)]);
        $this->passUntil(Step::PrecombatMain, 2);
        $gift = $this->held('Instant', '{0}', 'Gift', 'Each player gains 3 life.');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->cast($gift);
        $this->assertSame([26, 19], [$this->life(0), $this->life(1)], 'Only that turn.');
        $this->made(0, 'Enchantment', 'If a player would gain life, that player gains no life instead.');
        $this->does('Each player gains 3 life.');
        $this->assertSame([26, 19], [$this->life(0), $this->life(1)]);
    }

    public function testAtTheBeginningOfEachCombatThisTurn(): void
    {
        $bear = $this->bear(0);
        $idle = $this->bear(0, 'Idle');
        $this->game->objects[$idle]->tapped = true;
        $this->passUntil(Step::PostcombatMain);
        $this->does("After this main phase, there are two additional combat phases.\nAt the beginning of each combat this turn, untap all creatures that attacked this turn.");
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$bear]);
        $this->assertTrue($this->game->objects[$bear]->tapped);
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        $this->assertFalse($this->game->objects[$bear]->tapped);
        $this->assertTrue($this->game->objects[$idle]->tapped, 'It did not attack.');
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([], array_filter($this->game->objects, fn (GameObject $o) => $o->zone === 'command'), 'It is over with the turn.');
    }

    public function testATokenThatCountsForEachPlaneswalkerOfAName(): void
    {
        $garruk = $this->made(0, 'Planeswalker — Garruk', '[0]: Create two 2/2 black and green Wolf creature tokens with "When CARDNAME dies, put a loyalty counter on each Garruk you control."', ['name' => 'Garruk, the Loud', 'loyalty' => '3']);
        $jace = $this->made(0, 'Planeswalker — Jace', '', ['name' => 'Jace', 'loyalty' => '3']);
        $this->passUntil(Step::PrecombatMain);
        $this->game->activate(0, $garruk, 0);
        $this->settle();
        $this->assertCount(2, $this->tokens(0));
        $this->does('Destroy target creature.', [$this->tokens(0)[0]->id]);
        $this->assertSame([4, 3], [$this->counters($garruk, 'loyalty'), $this->counters($jace, 'loyalty')]);
    }

    public function testAnotherCreatureEntersAndIsDealtDamageOnce(): void
    {
        $scout = $this->bear(0, 'Scout', 'When another creature enters, sacrifice CARDNAME. If you do, CARDNAME deals 4 damage to that creature.');
        $this->passUntil(Step::PrecombatMain);
        $big = $this->made(0, 'Creature — Giant', '', ['name' => 'Big', 'power' => '5', 'toughness' => '5'], GameObject::HAND);
        $this->cast($big);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, 4], [$this->zone($scout), $this->zone($big), $this->game->objects[$big]->damage]);
        // It is gone already as the second trigger resolves.
        $two = $this->bear(0, 'Second', 'When another creature enters, sacrifice CARDNAME. If you do, CARDNAME deals 4 damage to that creature.');
        $this->does('Create two 1/1 white Soldier creature tokens.');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($two));
        $this->assertCount(1, $this->tokens(0));
    }

    public function testTwoCardsAreFoundAndSplit(): void
    {
        $one = $this->onTop(0, 'Artifact', 'First');
        $two = $this->onTop(0, 'Creature — Bear', 'Second');
        $this->passUntil(Step::PrecombatMain);
        $this->does('Search your library for two cards. Put one into your hand and the other into your graveyard. Then shuffle.');
        for ($i = 0; $i < 3 && $this->game->choiceAwaiting() !== null; $i++) {
            $choice = $this->game->choiceAwaiting();
            if ($i === 0) {
                $this->rejects(fn () => $this->game->take(0, [$one, $one]));
            }
            $this->game->take(0, $i === 0 ? [$one, $two] : [$two]);
            $this->settle();
        }
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], [$this->zone($one), $this->zone($two)]);
    }

    public function testTheOneThatWasCastFromALibraryDrawsMore(): void
    {
        $text = 'When CARDNAME enters, draw a card. If it entered from your library or was cast from your library, draw two cards instead.';
        $this->made(0, 'Enchantment', 'You may cast spells from the top of your library.');
        $this->passUntil(Step::PrecombatMain);
        $held = $this->held('Creature — Homunculus', '{0}', 'Lost', $text);
        $hand = count($this->game->players[0]->hand);
        $this->cast($held);
        $this->assertCount($hand, $this->game->players[0]->hand, 'One card for the one that was cast.');
        $top = $this->onTop(0, 'Creature — Homunculus', 'Also lost', $text);
        $this->cast($top, [], 0, 'mp');
        $this->assertCount($hand + 2, $this->game->players[0]->hand);
        $put = $this->onTop(0, 'Creature — Homunculus', 'Put', $text);
        $this->does('Reveal the top card of your library. If it\'s a creature card, put it onto the battlefield.');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($put));
        $this->assertCount($hand + 4, $this->game->players[0]->hand);
    }

    public function testProliferatesForEachLandThatIsMissing(): void
    {
        $text = 'Look at the top six cards of your library. Put up to two land cards from among them onto the battlefield tapped and the rest on the bottom of your library in a random order. If you put fewer than two lands onto the battlefield this way, proliferate a number of times equal to the difference.';
        foreach ([[0, 3], [1, 2], [2, 1]] as [$lands, $counters]) {
            $this->game = $this->newGame();
            $bear = $this->bear(0);
            $this->game->objects[$bear]->addCounters('+1/+1', 1);
            // One that was there before is not put there this way.
            $this->lands(0, 'Forest', 1);
            for ($i = 0; $i < 6; $i++) {
                $this->onTop(0, $i < 2 ? 'Basic Land — Forest' : 'Artifact', "Card {$i}");
            }
            $this->passUntil(Step::PrecombatMain);
            $found = array_slice(array_reverse($this->game->players[0]->library), 4, 2);
            $this->does($text);
            for ($i = 0; $i < 4 && $this->game->choiceAwaiting() !== null; $i++) {
                $choice = $this->game->choiceAwaiting();
                if ($choice['type'] === 'proliferate') {
                    $this->game->chooseProliferate(0, ["o:{$bear}"]);
                } else {
                    $this->game->take(0, array_slice($found, 0, $lands));
                }
                $this->settle();
            }
            $this->assertCount(1 + $lands, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->printed()->isLand()));
            $this->assertSame($counters, $this->counters($bear), "{$lands} lands");
        }
    }

    public function testMoreForOneThatWasCastForItsWarpCost(): void
    {
        $text = 'Target creature you control gets +3/+2 until end of turn. If that creature was cast for its warp cost, it also gains trample and haste until end of turn.';
        $this->passUntil(Step::PrecombatMain);
        $plain = $this->held('Creature — Alien', '{0}', 'Plain', 'Warp {0}');
        $this->cast($plain);
        $warped = $this->held('Creature — Alien', '{3}', 'Warped', 'Warp {0}');
        $this->cast($warped, [], 0, 'warp');
        $this->does($text, [$plain]);
        $this->does($text, [$warped]);
        $has = fn (int $id): array => [$this->game->power($this->game->objects[$id]), $this->game->hasKeyword($this->game->objects[$id], 'trample'), $this->game->hasKeyword($this->game->objects[$id], 'haste')];
        $this->assertSame([[5, false, false], [5, true, true]], [$has($plain), $has($warped)]);
    }

    public function testSacrificedWhileCastingWithEmerge(): void
    {
        $text = 'When you sacrifice CARDNAME while casting a spell with emerge, create a 3/2 colorless Eldrazi Horror creature token.';
        $one = $this->bear(0, 'Emissary', $text);
        $this->passUntil(Step::PrecombatMain);
        $this->does('Sacrifice a creature.');
        $this->assertSame([GameObject::GRAVEYARD, []], [$this->zone($one), $this->tokens(0)]);
        $two = $this->bear(0, 'Emissary', $text);
        $spell = $this->held('Creature — Eldrazi', '{8}', 'Emerged', 'Emerge {2}');
        $this->cast($spell, [], 0, 'emerge');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($two), $this->zone($spell)]);
        $this->assertCount(1, $this->tokens(0));
    }

    public function testTheFirstCardOfATurnIsRevealed(): void
    {
        $text = "Reveal the first card you draw on each of your turns. Whenever you reveal a land card this way, draw a card. Whenever you reveal a nonland card this way, CARDNAME deals 3 damage to any target.";
        $this->bear(0, 'Storms', $text);
        $this->passUntil(Step::PrecombatMain, 2);
        // Not on another player's turn.
        $this->onTop(0, 'Artifact', 'Trinket');
        $gift = $this->held('Instant', '{0}', 'Gift', 'Draw a card.');
        $this->game->priority = 0;
        $this->cast($gift);
        $this->assertNull($this->game->triggerAwaitingTargets());
        $this->passUntil(Step::End, 2);
        $this->onTop(0, 'Artifact', 'Second');
        $this->onTop(0, 'Artifact', 'Trinket');
        $hand = count($this->game->players[0]->hand);
        $this->passUntil(Step::Draw, 3);
        $this->aims('p:1');
        $this->assertSame([17, $hand + 1], [$this->life(1), count($this->game->players[0]->hand)]);
        $this->cast($this->held('Instant', '{0}', 'Another gift', 'Draw a card.'));
        $this->assertNull($this->game->triggerAwaitingTargets(), 'Only the first.');
        $this->passUntil(Step::End, 4);
        $this->onTop(0, 'Artifact', 'Next');
        $this->onTop(0, 'Basic Land — Forest', 'Forest');
        $hand = count($this->game->players[0]->hand);
        $this->passUntil(Step::Draw, 5);
        $this->settle();
        $this->assertCount($hand + 2, $this->game->players[0]->hand);
    }

    public function testOnlyOneMoreSpellThisTurn(): void
    {
        $this->passUntil(Step::PrecombatMain);
        $this->does('You gain 1 life.');
        $this->does('Add seven {R}. You can cast only one more spell this turn.');
        $more = [$this->held('Artifact', '{0}', 'One'), $this->held('Artifact', '{0}', 'Two')];
        $this->cast($more[0]);
        $this->rejects(fn () => $this->game->cast(0, $more[1]));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->cast($more[1]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($more[1]));
    }

    public function testASpellWorthMoreThanItsCastersLands(): void
    {
        $this->made(1, 'Creature — Wizard', 'Each opponent can\'t cast noncreature spells with mana value greater than the number of lands that player controls.');
        $this->lands(1, 'Forest', 5);
        $this->lands(0, 'Forest', 1);
        $this->passUntil(Step::PrecombatMain);
        $this->made(0, 'Artifact', '{T}: Add {C}{C}{C}.', ['name' => 'Rock']);
        $two = $this->held('Artifact', '{2}', 'Two');
        $this->rejects(fn () => $this->game->cast(0, $two));
        $bear = $this->held('Creature — Bear', '{2}', 'Cub');
        $this->cast($bear);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->lands(0, 'Forest', 2);
        $this->cast($two);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($two));
    }

    public function testPermanentsStayFaceDownDuringAnothersTurn(): void
    {
        $this->made(1, 'Creature — Dog', 'Permanents your opponents control can\'t be turned face up during your turn.');
        $this->passUntil(Step::PrecombatMain);
        $morph = $this->held('Creature — Beast', '{4}', 'Beast', 'Morph {0}');
        $this->lands(0, 'Forest', 3);
        $this->cast($morph, [], 0, ['faceDown' => true]);
        $this->assertTrue($this->game->objects[$morph]->faceDown);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->priority = 0;
        $this->rejects(fn () => $this->game->activate(0, $morph, 0));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->game->activate(0, $morph, 0);
        $this->assertFalse($this->game->objects[$morph]->faceDown);
    }

    public function testAurasThatWereAttachedAsItDied(): void
    {
        $this->made(0, 'Creature — Eidolon', 'Whenever an enchanted creature dies, draw a card for each Aura you controlled that was attached to it.');
        $this->made(0, 'Creature — Angel', 'Whenever a creature dies, if an Aura you controlled was attached to it, you gain 1 life.');
        $aura = fn (int $seat, int $on, string $name): int => $this->worn($this->made($seat, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +0/+1.", ['name' => $name]), $on);
        [$one, $two, $three] = [$this->bear(1, 'One'), $this->bear(1, 'Two'), $this->bear(1, 'Three')];
        $aura(0, $one, 'A');
        $aura(0, $one, 'B');
        $aura(1, $one, 'C');
        $aura(1, $two, 'D');
        $this->passUntil(Step::PrecombatMain);
        $hand = count($this->game->players[0]->hand);
        $this->does('Destroy target creature.', [$three]);
        $this->does('Destroy target creature.', [$two]);
        $this->assertSame([$hand, 20], [count($this->game->players[0]->hand), $this->life(0)]);
        $this->does('Destroy target creature.', [$one]);
        $this->assertSame([$hand + 2, 21], [count($this->game->players[0]->hand), $this->life(0)]);
    }

    public function testAnEquipmentThatIsNoLongerOne(): void
    {
        $bear = $this->bear(1);
        $plate = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +4/+4.\n{0}: Until end of turn, CARDNAME becomes a 4/4 Spirit artifact creature that's no longer an Equipment. Activate only if you control no creatures.\nEquip {0}", ['name' => 'Plate']);
        $this->game->objects[$plate]->attachedTo = $bear;
        $this->passUntil(Step::PrecombatMain);
        $this->assertSame(6, $this->game->power($this->game->objects[$bear]));
        $this->game->activate(0, $plate, 0);
        $this->settle();
        $this->assertSame('Plate 4/4 Artifact Creature — Spirit', $this->is($plate));
        $this->assertNull($this->game->objects[$plate]->attachedTo);
        $mine = $this->bear(0);
        $this->rejects(fn () => $this->game->activate(0, $plate, 0));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame('Plate Artifact — Equipment', $this->is($plate));
        $this->game->activate(0, $plate, 1, ["o:{$mine}"]);
        $this->settle();
        $this->assertSame(6, $this->game->power($this->game->objects[$mine]));
    }

    public function testDamageEqualToToughnessIsNoFight(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control fights, you gain 1 life.');
        $mine = $this->made(0, 'Creature — Wall', '', ['name' => 'Wall', 'power' => '0', 'toughness' => '4']);
        $theirs = $this->made(1, 'Creature — Giant', '', ['name' => 'Giant', 'power' => '5', 'toughness' => '3']);
        $this->passUntil(Step::PrecombatMain);
        $this->does('Choose target creature you control and target creature an opponent controls. Each of those creatures deals damage equal to its toughness to the other.', [$mine, $theirs]);
        $this->assertSame([3, GameObject::GRAVEYARD, 20], [$this->game->objects[$mine]->damage, $this->zone($theirs), $this->life(0)]);
    }

    public function testExiledAndEvidenceCollectedForItsReturn(): void
    {
        $text = 'When CARDNAME dies, you may exile it and collect evidence 4. If you do, return CARDNAME to the battlefield tapped.';
        $one = $this->bear(0, 'Phoenix', $text, ['manaCost' => '{4}']);
        $this->passUntil(Step::PrecombatMain);
        $this->does('Destroy target creature.', [$one]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($one), 'It is no evidence of its own.');
        $two = $this->bear(0, 'Phoenix', $text);
        $clue = $this->made(0, 'Artifact', '', ['name' => 'Clue', 'manaCost' => '{4}'], GameObject::GRAVEYARD);
        $this->does('Destroy target creature.', [$two]);
        $this->says('accept');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($two));
        $this->assertTrue($this->game->objects[$two]->tapped);
        $this->assertNotSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($clue), $this->zone($one)]);
    }

    public function testACardPlayedFromAGraveyardEntersTapped(): void
    {
        $staff = $this->made(0, 'Artifact', '{T}: You may play target snow permanent card from your graveyard this turn. If you do, it enters tapped.');
        $card = $this->made(0, 'Snow Artifact', '', ['name' => 'Icy', 'manaCost' => '{0}'], GameObject::GRAVEYARD);
        $plain = $this->made(0, 'Artifact', '', ['name' => 'Plain', 'manaCost' => '{0}'], GameObject::GRAVEYARD);
        $this->passUntil(Step::PrecombatMain);
        $this->rejects(fn () => $this->game->activate(0, $staff, 0, ["o:{$plain}"]));
        $this->game->activate(0, $staff, 0, ["o:{$card}"]);
        $this->settle();
        $this->cast($card, [], 0, 'mp');
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($card), $this->game->objects[$card]->tapped]);
    }

    public function testCreaturesTogetherExileACardThatMayBePlayed(): void
    {
        $this->bear(0, 'Thief', 'Whenever one or more creatures you control deal combat damage to a player, look at the top card of that player\'s library, then exile it face down. You may play that card for as long as it remains exiled, and mana of any type can be spent to cast that spell.');
        $bears = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $next = $this->onTop(1, 'Artifact', 'Next');
        $top = $this->onTop(1, 'Artifact', 'Loot', '', '{U}');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $bears);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([GameObject::EXILE, GameObject::LIBRARY], [$this->zone($top), $this->zone($next)], 'Once for both.');
        $this->assertSame('face down', $this->game->objects[$top]->exiledBy);
        $this->lands(0, 'Forest', 1);
        $this->cast($top, [], 0, 'ma');
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($top), $this->game->objects[$top]->controller]);
    }

    public function testDamageOfTheRevealedCardNotOfTheCreature(): void
    {
        $bear = $this->made(0, 'Creature — Giant', '', ['name' => 'Giant', 'manaCost' => '{1}', 'power' => '2', 'toughness' => '9']);
        $idle = $this->bear(0, 'Idle');
        $this->onTop(0, 'Artifact', 'Under', '', '{7}');
        $top = $this->onTop(0, 'Artifact', 'Top', '', '{4}');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$bear]);
        $judge = $this->held('Instant', '{0}', 'Judge', 'Choose target attacking or blocking creature. Scry 3, then reveal the top card of your library. CARDNAME deals damage equal to that card\'s mana value to that creature.');
        $this->rejects(fn () => $this->game->cast(0, $judge, 0, ["o:{$idle}"]));
        $this->cast($judge, [$bear]);
        $this->game->arrange(0, []);
        $this->settle();
        $this->assertSame([4, GameObject::LIBRARY], [$this->game->objects[$bear]->damage, $this->zone($top)]);
    }

    public function testACardOfTheChosenTypeOnTop(): void
    {
        $horn = $this->made(0, 'Artifact', "As this artifact enters, choose a creature type.\nAt the beginning of your upkeep, look at the top card of your library. If it's a creature card of the chosen type, you may reveal it and put it into your hand.", [], GameObject::HAND);
        $this->bear(0);
        $this->passUntil(Step::PrecombatMain);
        $this->cast($horn);
        $this->word('Bear');
        foreach ([['Creature — Elf', GameObject::LIBRARY, 3], ['Creature — Bear', GameObject::HAND, 5]] as [$type, $zone, $turn]) {
            $this->passUntil(Step::End, $turn - 1);
            $under = $this->onTop(0, 'Artifact', "Under {$turn}");
            $top = $this->onTop(0, $type, "Top {$turn}");
            $this->passUntil(Step::Upkeep, $turn);
            $this->settle();
            $this->assertSame($zone === GameObject::HAND ? [$top] : [], $this->game->choiceAwaiting()['eligible']);
            $this->game->take(0, $zone === GameObject::HAND ? [$top] : []);
            $this->settle();
            $this->assertSame([$zone, GameObject::LIBRARY], [$this->zone($top), $this->zone($under)]);
        }
    }

    public function testTappedPermanentsOfAnyOfThreeTypes(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of your end step, create a Treasure token for each tapped Assassin, Pirate, and/or Vehicle you control.');
        foreach (['Creature — Assassin Pirate', 'Artifact — Vehicle', 'Creature — Pirate', 'Creature — Elf'] as $i => $type) {
            $this->game->objects[$this->made(0, $type, '', ['name' => "Crew {$i}"])]->tapped = $i !== 2;
        }
        $this->game->objects[$this->made(1, 'Creature — Pirate', '', ['name' => 'Theirs'])]->tapped = true;
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertCount(2, $this->tokens(0));
    }

    /** @dataProvider unread */
    public function testWhatMeansSomethingElseStaysUnread(string $type, string $text): void
    {
        $this->assertNotSame([], self::reads($text, $type)->unsupported);
    }

    public static function unread(): array
    {
        return [
            'more than one more spell' => ['Sorcery', 'You can cast only two more spells this turn.'],
            'face up at any time' => ['Creature — Dog', 'Permanents with counters on them can\'t be turned face up during your turn.'],
            'a cost reduced by a color' => ['Enchantment', 'Each nonland card in your hand has foretell. Its foretell cost is equal to its mana cost reduced by {U}.'],
            'no longer something else' => ['Artifact — Equipment', '{0}: Until end of turn, CARDNAME becomes a 4/4 Spirit artifact creature that\'s no longer a Relic.'],
            'equal to something else' => ['Sorcery', 'Choose target creature you control and target creature an opponent controls. Each of those creatures deals damage equal to its mana value to the other.'],
            'batches are not remembered' => ['Enchantment', 'Whenever one or more creatures you control deal combat damage to a player, tap it.'],
        ];
    }
}
