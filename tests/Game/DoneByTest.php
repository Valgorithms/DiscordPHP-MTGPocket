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
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\OptionalChoices;
use MTGPocket\Game\Step;

/**
 * What players are offered (`Any opponent may …`), what they are told to do
 * (`each player scries 1`), what any player may activate, and what you do with
 * your own hand.
 *
 * @covers \MTGPocket\Game\OfferText
 * @covers \MTGPocket\Game\DoneByText
 * @covers \MTGPocket\Game\DoneBy
 * @covers \MTGPocket\Game\OwnChoices
 * @covers \MTGPocket\Game\Unless
 */
final class DoneByTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a card and resolves it as far as its first question. */
    private function casts(string $text, array $targets = [], int $x = 0, string $type = 'Sorcery', array $more = []): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $this->game->cast(0, $id, $x, $targets);
        $this->settle();

        return $id;
    }

    private function creature(int $seat = 1, string $text = '', array $more = []): int
    {
        return $this->made($seat, 'Creature — Bear', $text, $more);
    }

    /** @return int[] Cards in a hand. */
    private function cards(int $seat, string ...$names): array
    {
        return array_map(fn (string $name) => $this->hand($seat, $name), $names);
    }

    private function answers(int $seat, string $option, string $about = ''): void
    {
        $this->assertSame('optional_cost', $this->game->decision($seat), 'Asked of the right player.');
        $choice = $this->game->choiceAwaiting();
        $this->assertStringContainsString($about, OptionalChoices::text($choice, 'prompt'));
        $this->game->chooseOptional($seat, 'optional_cost', $choice['id'], $option);
        $this->settle();
    }

    private function chooses(int $seat, int ...$ids): void
    {
        $this->game->chooseSacrifice($seat, $this->game->choiceAwaiting()['id'], $ids);
        $this->settle();
    }

    private function refuses(int $seat, int ...$ids): void
    {
        $before = $this->saved();
        try {
            $this->game->chooseSacrifice($seat, $this->game->choiceAwaiting()['id'], $ids);
            $this->fail('That choice was accepted.');
        } catch (GameException) {
            $this->assertSame($before, $this->saved());
        }
    }

    private function handOf(int $seat): int
    {
        return count($this->game->players[$seat]->hand);
    }

    /** @return string[] */
    private function zones(int ...$ids): array
    {
        return array_map($this->zone(...), $ids);
    }

    private function nothingWaits(): void
    {
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([], $this->game->stack);
    }

    /** @dataProvider unread */
    public function testWhatIsNotRead(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Sorcery', 'text' => $text, 'manaCost' => '{1}']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'not all of those who were asked' => ['Each player may discard a card, then each opponent who didn\'t draws a card.'],
            'what it is was said before' => ['Choose target creature. Its controller may sacrifice it. If they don\'t, draw a card.'],
            'something nobody can do' => ['Each opponent may sing a song.'],
            'something another player is told about you' => ['Each opponent sings your favorite song.'],
        ];
    }

    public function testAnyPlayerIsEnough(): void
    {
        $text = 'Any player may have CARDNAME deal 5 damage to them. If no one does, target player draws three cards.';
        $this->casts($text, ['p:0']);
        $this->answers(0, 'decline', 'deal 5 damage to you');
        $this->answers(1, 'accept');
        $this->nothingWaits();
        $this->assertSame([20, 15, 0], [$this->life(0), $this->life(1), $this->handOf(0)]);
        $this->casts($text, ['p:0']);
        $this->answers(0, 'decline');
        $this->answers(1, 'decline');
        $this->assertSame([20, 15, 3], [$this->life(0), $this->life(1), $this->handOf(0)]);
        // Nobody else is asked once someone does.
        $this->casts($text, ['p:0']);
        $this->answers(0, 'accept');
        $this->nothingWaits();
        $this->assertSame([15, 15, 3], [$this->life(0), $this->life(1), $this->handOf(0)]);
    }

    public function testEachPlayerDecidesForThemselves(): void
    {
        $this->cards(0, 'Forest', 'Forest');
        $kept = $this->cards(1, 'Island');
        $this->casts('Each player may discard their hand and draw seven cards.');
        $this->answers(0, 'accept', 'discard your hand and draw seven cards');
        $this->answers(1, 'decline');
        $this->assertSame([7, 1], [$this->handOf(0), $this->handOf(1)]);
        $this->assertSame([GameObject::HAND], $this->zones(...$kept));
    }

    public function testWhatTheOneWhoDoesPays(): void
    {
        $bear = $this->creature();
        $demon = $this->made(0, 'Creature — Demon', "Flying\nAt the beginning of each combat, any opponent may sacrifice a creature of their choice. If a player does, tap CARDNAME and put a +1/+1 counter on it.");
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        $this->answers(1, 'accept', 'sacrifice a creature');
        $this->assertSame([GameObject::GRAVEYARD, true, 3], [$this->zone($bear), $this->game->objects[$demon]->tapped, $this->game->power($this->game->objects[$demon])]);
    }

    public function testASpellCounteredByWhoeverPays(): void
    {
        $this->cards(1, 'Island', 'Island', 'Island');
        $id = $this->made(0, 'Creature — Wurm', 'When you cast CARDNAME, any player may discard three cards. If a player does, counter CARDNAME.', [], GameObject::HAND);
        $this->game->cast(0, $id);
        $this->settle();
        // Only who can pay is asked.
        $this->answers(1, 'accept', 'discard three cards');
        $this->assertSame([GameObject::GRAVEYARD, 0], [$this->zone($id), $this->handOf(1)]);
        $again = $this->made(0, 'Creature — Wurm', 'When you cast CARDNAME, any player may discard three cards. If a player does, counter CARDNAME.', [], GameObject::HAND);
        $this->game->cast(0, $again);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($again));
    }

    public function testItsControllerIsAsked(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature dies, that creature\'s controller may draw a card.');
        [$mine, $theirs] = [$this->creature(0), $this->creature(1)];
        $this->casts('Destroy target creature.', ["o:{$theirs}"]);
        $this->answers(1, 'accept', 'draw a card');
        $this->assertSame([0, 1], [$this->handOf(0), $this->handOf(1)]);
        $this->casts('Destroy target creature.', ["o:{$mine}"]);
        $this->answers(0, 'accept');
        $this->assertSame([1, 1], [$this->handOf(0), $this->handOf(1)]);
    }

    public function testEachScriesTheirOwn(): void
    {
        $tops = array_map(fn (int $seat) => $this->game->players[$seat]->library[array_key_last($this->game->players[$seat]->library)], [0, 1]);
        $this->casts('Each player scries 1, then loses 1 life.');
        $this->assertSame('scry', $this->game->decision(0));
        $this->game->arrange(0, [$tops[0]]);
        $this->settle();
        $this->assertSame([19, 20], [$this->life(0), $this->life(1)]);
        $this->assertSame('scry', $this->game->decision(1));
        $this->game->arrange(1, []);
        $this->settle();
        $this->nothingWaits();
        $this->assertSame([19, 19], [$this->life(0), $this->life(1)]);
        $this->assertSame([$tops[0], $tops[1]], [$this->game->players[0]->library[0], $this->game->players[1]->library[array_key_last($this->game->players[1]->library)]]);
    }

    public function testAsManyAsTheyDidThemselves(): void
    {
        $this->cards(0, 'Forest', 'Forest', 'Forest');
        $this->cards(1, 'Island');
        $this->casts('Each player shuffles the cards from their hand into their library, then draws that many cards.');
        $this->assertSame([3, 1], [$this->handOf(0), $this->handOf(1)]);
        $this->casts('Each player exiles all cards from their hand face down, then draws that many cards. You gain 1 life for each card exiled this way.');
        $this->assertSame([3, 1, 24], [$this->handOf(0), $this->handOf(1), $this->life(0)]);
        $this->assertCount(4, array_filter($this->game->exile, fn (int $id) => $this->game->objects[$id]->exiledBy === 'face down'));
    }

    public function testAskedOfOneAfterTheOther(): void
    {
        [$one, $two, $three] = $this->cards(0, 'Forest', 'Island', 'Swamp');
        [$four, $five] = $this->cards(1, 'Forest', 'Island');
        $this->casts('Each player discards any number of cards, then draws that many cards. Draw a card.');
        $this->assertNotNull($this->game->choiceAwaiting());
        $this->game->discard(0, [$one, $three]);
        $this->settle();
        $this->game->discard(1, []);
        $this->settle();
        $this->nothingWaits();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::GRAVEYARD, GameObject::HAND, GameObject::HAND], $this->zones($one, $two, $three, $four, $five));
        $this->assertSame([4, 2], [$this->handOf(0), $this->handOf(1)]);
    }

    public function testThatPlayerAndNobodyElse(): void
    {
        $this->made(0, 'Artifact', 'At the beginning of each player\'s draw step, that player puts the cards in their hand on the bottom of their library in any order, then draws that many cards.');
        $mine = $this->cards(0, 'Forest', 'Forest');
        $theirs = $this->cards(1, 'Island', 'Swamp');
        $this->passUntil(Step::Upkeep, 2);
        $this->game->pass($this->game->priority);
        $this->game->pass($this->game->priority);
        $this->settle();
        // With all of them to put there, there is nothing to choose.
        $this->nothingWaits();
        $this->assertSame([2, 3], [$this->handOf(0), $this->handOf(1)]);
        $this->assertSame([GameObject::HAND, GameObject::HAND, GameObject::LIBRARY, GameObject::LIBRARY], $this->zones(...$mine, ...$theirs));
        $this->assertSame([], array_diff($theirs, array_slice($this->game->players[1]->library, 0, 3)));
    }

    public function testWhoGainsControlAndWhoseManaItIs(): void
    {
        $god = $this->made(0, 'Creature — God', "Haste\nAt the beginning of each player's upkeep, that player untaps CARDNAME and gains control of it.");
        $this->made(0, 'Enchantment', 'At the beginning of each player\'s first main phase, that player adds {G}{G}.');
        $this->game->objects[$god]->tapped = true;
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->assertSame([1, false], [$this->game->objects[$god]->controller, $this->game->objects[$god]->tapped]);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->settle();
        $this->assertSame([0, 2], [$this->game->players[0]->manaPool->total(), $this->game->players[1]->manaPool->total()]);
    }

    public function testAfterwardsItIsYouAgain(): void
    {
        $this->cards(1, 'Island', 'Swamp');
        $this->casts('Target player discards a card, then loses 2 life. You gain 3 life and draw a card.', ['p:1']);
        $this->game->discard(1, [$this->game->players[1]->hand[0]]);
        $this->settle();
        $this->assertSame([23, 18, 1, 1], [$this->life(0), $this->life(1), $this->handOf(0), $this->handOf(1)]);
    }

    public function testTheControllerOfWhatIsGone(): void
    {
        $bear = $this->creature(1, '', ['manaCost' => '{3}']);
        $this->casts('Exile target nonland permanent. Its controller incubates X, where X is its mana value.', ["o:{$bear}"]);
        $tokens = array_filter($this->game->permanents(1), fn (GameObject $object) => $object->definition()->is('Artifact'));
        $this->assertCount(1, $tokens);
        $this->assertSame(3, reset($tokens)->counters['+1/+1'] ?? 0);
        $elf = $this->creature(1, '', ['manaCost' => '{G}']);
        $this->casts('Destroy target creature. If it wasn\'t attacking, its controller draws a card.', ["o:{$elf}"]);
        $this->assertSame([0, 1], [$this->handOf(0), $this->handOf(1)]);
    }

    public function testAnyPlayerMayActivateIt(): void
    {
        $storm = $this->made(0, 'Enchantment', 'Pay 4 life: Destroy CARDNAME. Any player may activate this ability.');
        $wall = $this->made(0, 'Creature — Wall', "Defender\n{0}: CARDNAME gets +1/+0 until end of turn.\n{0}: CARDNAME gets +0/+1 until end of turn. Only your opponents may activate this ability and only as a sorcery.");
        $this->game->pass(0);
        $this->assertContains([$storm, 0], array_map(fn (array $one) => [$one['object']->id ?? $one['id'] ?? $one[0], $one['index'] ?? $one[1] ?? 0], array_map(fn ($one) => (array) $one, $this->game->activatableAbilities(1))));
        foreach ([[$wall, 0], [$wall, 1]] as [$id, $index]) {
            try {
                $this->game->activate(1, $id, $index);
                $this->fail('That was allowed.');
            } catch (GameException) {
                $this->assertSame([], $this->game->stack);
            }
        }
        $this->game->activate(1, $storm, 0);
        $this->settle();
        $this->assertSame([20, 16, GameObject::GRAVEYARD], [$this->life(0), $this->life(1), $this->zone($storm)]);
        // In their own main phase, and never by whose it is.
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->activate(1, $wall, 1);
        $this->settle();
        $this->assertSame(3, $this->game->toughness($this->game->objects[$wall]));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->expectException(GameException::class);
        $this->game->activate(0, $wall, 1);
    }

    public function testCardsPutBackInTheOrderChosen(): void
    {
        [$one, $two] = $this->cards(0, 'Island', 'Swamp');
        $this->casts('Draw three cards, then put two cards from your hand on top of your library in any order.');
        $this->assertSame(5, $this->handOf(0));
        $this->refuses(0, $one);
        $this->chooses(0, $two, $one);
        $this->assertSame([$two, $one], array_slice($this->game->players[0]->library, -2), 'The last one put there is on top.');
        $this->assertSame(3, $this->handOf(0));
    }

    public function testAllOfAKindAndAllButOne(): void
    {
        [$land, $bolt, $other] = [...$this->cards(1, 'Island'), $this->made(1, 'Instant', 'Draw a card.', [], GameObject::HAND), $this->made(1, 'Instant', 'Draw a card.', [], GameObject::HAND)];
        $this->casts('Target player reveals their hand and discards all nonland cards.', ['p:1']);
        $this->nothingWaits();
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zones($land, $bolt, $other));
        [$swamp, $forest] = $this->cards(1, 'Swamp', 'Forest');
        $this->casts('Target player chooses a card in their hand and discards the rest.', ['p:1']);
        $this->chooses(1, $swamp);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::GRAVEYARD], $this->zones($land, $swamp, $forest));
    }

    public function testYourOwnPermanents(): void
    {
        [$one, $two, $theirs] = [$this->creature(0), $this->creature(0), $this->creature(1)];
        foreach ([$one, $two, $theirs] as $id) {
            $this->game->objects[$id]->tapped = true;
        }
        $id = $this->casts("Flash\nWhen CARDNAME enters, untap each other creature you control.", [], 0, 'Creature — Scout');
        $this->assertSame([false, false, true], array_map(fn (int $id) => $this->game->objects[$id]->tapped, [$one, $two, $theirs]));
        $this->casts('Flying
When CARDNAME enters, return two creatures you control to their owner\'s hand.', [], 0, 'Creature — Elemental');
        $this->refuses(0, $one, $theirs);
        $this->chooses(0, $one, $id);
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD, GameObject::HAND], $this->zones($one, $two, $id));
    }

    public function testTheCardYouExiledYourself(): void
    {
        $big = $this->made(0, 'Sorcery', 'Draw a card.', ['manaCost' => '{4}'], GameObject::GRAVEYARD);
        $this->made(0, 'Sorcery', 'Draw a card.', ['manaCost' => '{1}'], GameObject::GRAVEYARD);
        $wizard = $this->casts('When CARDNAME enters, exile an instant or sorcery card from your graveyard. Put a number of +1/+1 counters on CARDNAME equal to half that card\'s mana value, rounded up.', [], 0, 'Creature — Wizard');
        $this->chooses(0, $big);
        $this->assertSame([GameObject::EXILE, 4], [$this->zone($big), $this->game->power($this->game->objects[$wizard])]);
    }

    public function testNothingIsDoneToATargetThatNeedNotBe(): void
    {
        $text = 'When CARDNAME enters, you may exile target creature card from a graveyard. If you do, you gain 2 life.';
        $dead = $this->made(1, 'Creature — Bear', '', [], GameObject::GRAVEYARD);
        foreach ([['decline', 20, GameObject::GRAVEYARD], ['accept', 22, GameObject::EXILE]] as [$option, $life, $zone]) {
            $this->casts($text, [], 0, 'Creature — Imp');
            if ($this->game->pendingTriggers !== []) {
                $this->game->chooseTriggerTargets(0, ["o:{$dead}"]);
                $this->settle();
            }
            $this->answers(0, $option, 'You may exile');
            $this->assertSame([$life, $zone], [$this->life(0), $this->zone($dead)]);
        }
    }

    public function testOneForEachCounter(): void
    {
        $wire = $this->made(0, 'Artifact', "Fading 4\nAt the beginning of each player's upkeep, that player taps an untapped artifact, creature, or land they control for each fade counter on CARDNAME.");
        $this->game->objects[$wire]->counters['fade'] = 2;
        $lands = $this->lands(1, 'Forest', 3);
        $mine = $this->lands(0, 'Forest', 3);
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->refuses(1, $lands[0]);
        $this->refuses(1, $lands[0], $mine[0]);
        $this->chooses(1, $lands[0], $lands[2]);
        $this->assertSame([true, false, true, false], array_map(fn (int $id) => $this->game->objects[$id]->tapped, [...$lands, $mine[0]]));
    }

    public function testTheyDrawLater(): void
    {
        $this->casts('Target player draws a card at the beginning of the next turn\'s upkeep.', ['p:1']);
        $this->nothingWaits();
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->assertSame([0, 1], [$this->handOf(0), $this->handOf(1)]);
    }
}
