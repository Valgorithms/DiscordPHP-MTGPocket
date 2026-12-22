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
use MTGPocket\Tutorial\PracticeBot;

/**
 * Sentences that do several things, and what follows about whose target it was.
 *
 * @covers \MTGPocket\Game\CompoundText
 */
final class CompoundTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        foreach ([0, 1] as $seat) {
            $this->library($seat, 12);
        }
    }

    private function library(int $seat, int $cards): void
    {
        for ($i = 0; $i < $cards; $i++) {
            $this->made($seat, 'Creature', '', [], GameObject::LIBRARY);
        }
    }

    /** Casts a spell for free, at these, and resolves what there is. */
    private function casts(string $text, array $targets = [], string $type = 'Sorcery', array $more = []): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $id, 0, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->settle();

        return $id;
    }

    private function wall(int $seat = 1, int $power = 0): int
    {
        return $this->made($seat, 'Creature', '', ['power' => (string) $power, 'toughness' => '9']);
    }

    private function inHand(int $seat): int
    {
        return count($this->game->players[$seat]->hand);
    }

    /** @return int[] */
    private function stats(int $id): array
    {
        return [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
    }

    /** @dataProvider wordings */
    public function testWordingsAreReadWhole(string $type, string $text, array $does): void
    {
        $card = new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']);
        $this->assertSame([], $card->unsupported, $text);
        $this->assertSame($does, array_column($card->effects ?: $card->triggered[0]['effects'], 'type'), $text);
    }

    public static function wordings(): array
    {
        return [
            ['Sorcery', 'Target player loses 3 life and mills three cards.', ['lose_life', 'mill']],
            ['Sorcery', 'Each player loses 1 life, discards a card, sacrifices a creature of their choice, then sacrifices a land of their choice.', ['lose_life', 'discard', 'edict', 'edict']],
            ['Sorcery', 'You draw two cards, lose 2 life, then mill two cards.', ['draw', 'lose_life', 'mill']],
            ['Sorcery', 'CARDNAME deals 2 damage to any target and 3 damage to you.', ['damage', 'damage']],
            ['Sorcery', 'CARDNAME deals 4 damage to each creature and each planeswalker.', ['damage', 'damage']],
            ['Sorcery', 'Mill four cards, then you may return a permanent card from among them to your hand.', ['mill', 'return_card']],
            ['Sorcery', 'Until end of turn, target creature you control gets +1/+1 and target creature an opponent controls gets -1/-1.', ['pump', 'pump']],
            ['Sorcery', 'Counter target spell. Its controller discards a card.', ['counter', 'discard']],
            ['Creature', 'At the beginning of your upkeep, each opponent loses 1 life and you scry 1.', ['lose_life', 'scry']],
            ['Creature', 'When this creature enters, target creature you control gets +3/+0 until end of turn and up to one target creature an opponent controls gets -0/-3 until end of turn.', ['pump', 'pump']],
            ['Creature', 'When this creature enters, tap up to one target creature and put two stun counters on it.', ['tap', 'counters']],
        ];
    }

    /** @dataProvider unread */
    public function testWhatCouldMeanSomethingElseIsLeftUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Unread', 'type' => 'Sorcery', 'text' => $text, 'manaCost' => '{1}']))->unsupported);
    }

    public static function unread(): array
    {
        return [
            'a token deals it, not the spell' => ['Create a 3/3 black Horror creature token. It deals 3 damage to you.'],
            'a number for each player' => ['Each player discards their hand, then draws that many cards.'],
            'an unknown part' => ['Target player loses 3 life and ponders deeply.'],
            'no target to be about' => ['Draw a card. That player loses 2 life.'],
            'whose is not said' => ['CARDNAME deals 3 damage to any target. Its controller loses 2 life.'],
        ];
    }

    public function testTheSamePlayerDoesTheRest(): void
    {
        $this->made(1, 'Creature', '', [], GameObject::HAND);
        $before = [$this->inHand(1), count($this->game->players[1]->library)];
        $this->casts('Target player loses 3 life, mills two cards, and draws a card.', ['p:1']);
        $this->assertSame([17, $before[0] + 1, $before[1] - 3, 20], [$this->life(1), $this->inHand(1), count($this->game->players[1]->library), $this->life(0)]);
    }

    /** The controller as it was before the permanent left (rule 608.2h). */
    public function testItsControllerIsWhoeverHadIt(): void
    {
        $creature = $this->wall();
        $this->casts('Destroy target creature. Its controller loses 2 life and you gain 2 life.', [$creature]);
        $this->assertSame([GameObject::GRAVEYARD, 18, 22], [$this->zone($creature), $this->life(1), $this->life(0)]);
        // One of its owner's, under someone else's control.
        $stolen = $this->wall(0);
        $this->game->objects[$stolen]->controller = 1;
        $this->casts('Destroy target creature. CARDNAME deals 3 damage to that creature\'s controller.', [$stolen]);
        $this->assertSame([15, 22], [$this->life(1), $this->life(0)]);
        $stolen = $this->wall(0);
        $this->game->objects[$stolen]->controller = 1;
        $this->casts('Destroy target creature. Its owner gains 4 life.', [$stolen]);
        $this->assertSame([15, 26], [$this->life(1), $this->life(0)]);
    }

    public function testThatPlayerIsTheOwnerOfWhatWentToTheirHand(): void
    {
        $creature = $this->wall();
        $hand = $this->inHand(1);
        $this->casts("Return target permanent to its owner's hand, then that player discards two cards.", [$creature]);
        while (($choice = $this->game->choiceAwaiting()) !== null) {
            $this->assertSame(1, $choice['seat']);
            $this->game->discard(1, array_slice($this->game->players[1]->hand, 0, 2));
            $this->settle();
        }
        $this->assertSame(max(0, $hand + 1 - 2), $this->inHand(1));
    }

    public function testTheControllerOfASpell(): void
    {
        $this->game->priority = 1;
        $theirs = $this->made(1, 'Instant', 'You gain 5 life.', [], GameObject::HAND);
        $this->game->cast(1, $theirs);
        $this->casts('Counter target spell. CARDNAME deals 2 damage to that spell\'s controller.', ["s:{$this->game->stack[0]['id']}"], 'Instant');
        $this->assertSame([18, 20], [$this->life(1), $this->life(0)]);
    }

    public function testNothingFollowsWhenTheTargetIsGone(): void
    {
        $creature = $this->wall();
        $id = $this->made(0, 'Sorcery', 'Destroy target creature. Its controller loses 2 life.', [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $id, 0, ["o:{$creature}"]);
        (new \ReflectionMethod(Game::class, 'moveTo'))->invoke($this->game, $this->game->objects[$creature], GameObject::HAND);
        $this->settle();
        $this->assertSame(20, $this->life(1));
    }

    public function testEachPartOfDamageHasItsOwnNumber(): void
    {
        [$mine, $theirs] = [$this->wall(0), $this->wall()];
        $this->casts('CARDNAME deals 4 damage to target creature and 1 damage to you and each creature you control.', [$theirs]);
        $this->assertSame([4, 1, 19], [$this->game->objects[$theirs]->damage, $this->game->objects[$mine]->damage, $this->life(0)]);
    }

    public function testAnyOtherTargetIsAnother(): void
    {
        $text = 'CARDNAME deals 2 damage to any target and 1 damage to any other target.';
        try {
            $this->casts($text, ['p:1', 'p:1']);
            $this->fail('The same target twice.');
        } catch (GameException) {
            $this->assertSame(20, $this->life(1));
        }
        $creature = $this->wall();
        $this->casts($text, ['p:1', $creature]);
        $this->assertSame([18, 1], [$this->life(1), $this->game->objects[$creature]->damage]);
    }

    public function testAnotherTargetCreatureIsNotTheFirst(): void
    {
        [$one, $two] = [$this->wall(1, 3), $this->wall(1, 3)];
        $text = 'Until end of turn, target creature gets +0/+2 and another target creature gets -2/-0.';
        try {
            $this->casts($text, [$one, $one]);
            $this->fail('The same creature twice.');
        } catch (GameException) {
            $this->assertSame([3, 9], $this->stats($one));
        }
        $this->casts($text, [$one, $two]);
        $this->assertSame([[3, 11], [1, 9]], [$this->stats($one), $this->stats($two)]);
    }

    /** The creature deals the damage, not the spell: its power, deathtouch and lifelink. */
    public function testTheTargetDealsItsPower(): void
    {
        $mine = $this->made(0, 'Creature', 'Lifelink', ['power' => '3', 'toughness' => '3']);
        [$theirs, $other] = [$this->wall(), $this->wall()];
        $this->casts("Target creature you control gets +1/+0 until end of turn. Then it deals damage equal to its power to target creature you don't control.", [$mine, $theirs]);
        $this->assertSame([4, 0, 24], [$this->game->objects[$theirs]->damage, $this->game->objects[$mine]->damage, $this->life(0)]);
        $this->casts('Target creature you control deals damage equal to its power to each other creature and each opponent.', [$mine]);
        $this->assertSame([8, 4, 0, 16], [$this->game->objects[$theirs]->damage, $this->game->objects[$other]->damage, $this->game->objects[$mine]->damage, $this->life(1)]);
        $this->casts("Target creature you control deals damage equal to twice its power to target creature you don't control.", [$mine, $other]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($other));
        $this->casts("Target creature you control gets +0/+10 until end of turn. Then it fights up to one target creature an opponent controls.", [$mine, $this->wall(1, 2)]);
        $this->assertSame(2, $this->game->objects[$mine]->damage);
    }

    public function testWhatCameBackDealsTheDamage(): void
    {
        $dead = $this->made(1, 'Creature', '', ['power' => '5', 'toughness' => '5'], GameObject::GRAVEYARD);
        $wall = $this->wall(0);
        $this->casts('Put target creature card from a graveyard onto the battlefield under your control. That creature deals damage equal to its power to each other creature.', [$dead]);
        $this->assertSame([5, 0], [$this->game->objects[$wall]->damage, $this->game->objects[$dead]->damage]);
    }

    public function testAsManyAsThePlayerDiscards(): void
    {
        $cards = [];
        for ($i = 0; $i < 3; $i++) {
            $cards[] = $this->made(0, 'Sorcery', '', [], GameObject::HAND);
        }
        $hand = $this->inHand(0);
        $this->casts('Discard up to two cards, then draw that many cards plus one.');
        $this->restore();
        $this->assertSame('discard', $this->game->decision(0));
        try {
            $this->game->discard(0, $cards);
            $this->fail('Three are too many.');
        } catch (GameException) {
            $this->assertSame($hand, $this->inHand(0));
        }
        $this->game->discard(0, [$cards[0]]);
        $this->settle();
        $this->assertSame([$hand + 1, GameObject::GRAVEYARD], [$this->inHand(0), $this->zone($cards[0])]);
        // None is a number, too.
        $this->casts('Discard any number of cards, then draw that many cards.');
        $this->game->discard(0, []);
        $this->settle();
        $this->assertSame($hand + 1, $this->inHand(0));
        $this->casts('Discard any number of cards, then draw that many cards.');
        $this->assertTrue((new PracticeBot())->act($this->game, 0));
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testAllInHandAndThatManyAgain(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->made(0, 'Sorcery', '', [], GameObject::HAND);
        }
        $hand = $this->inHand(0);
        $this->casts('Discard all the cards in your hand, then draw that many cards minus one.');
        $this->assertSame($hand - 1, $this->inHand(0));
        $creatures = [$this->wall(0), $this->wall(0)];
        $this->casts('Sacrifice all creatures you control, then create that many 4/4 red Hellion creature tokens.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), $creatures));
        $this->assertCount(2, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->name() === 'Hellion Token'));
    }

    public function testHandAndGraveyardAreShuffledIn(): void
    {
        $dead = $this->made(1, 'Creature', '', [], GameObject::GRAVEYARD);
        $cards = array_map(fn ($player) => count($player->hand) + count($player->graveyard) + count($player->library), $this->game->players);
        $spell = $this->casts('Each player shuffles their hand and graveyard into their library, then draws seven cards.');
        $this->assertSame([7, 7], [$this->inHand(0), $this->inHand(1)]);
        $this->assertSame([[], GameObject::GRAVEYARD], [$this->game->players[1]->graveyard, $this->zone($spell)]);
        $this->assertContains($this->zone($dead), [GameObject::LIBRARY, GameObject::HAND]);
        $this->assertSame($cards, array_map(fn ($player) => count($player->hand) + count(array_diff($player->graveyard, [$spell])) + count($player->library), $this->game->players));
    }

    /** `That player` of an event, for each part. */
    public function testThePlayerAnEventIsAboutDoesAllOfIt(): void
    {
        $this->made(0, 'Enchantment', "Whenever a player casts a spell, that player draws two cards and loses 2 life.");
        $hand = [$this->inHand(0), $this->inHand(1)];
        $spell = $this->made(1, 'Instant', 'You gain 1 life.', [], GameObject::HAND);
        $this->game->priority = 1;
        $this->game->cast(1, $spell);
        $this->settle();
        $this->assertSame([$hand[0], $hand[1] + 2, 20, 19], [$this->inHand(0), $this->inHand(1), $this->life(0), $this->life(1)]);
    }

    public function testItIsStillTheCardWhenNothingElseWasNamed(): void
    {
        $id = $this->made(0, 'Creature', 'When this creature enters, put a +1/+1 counter on it and it gains flying until end of turn.', [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $id);
        $this->settle();
        $this->assertSame([1, true], [$this->game->objects[$id]->counter('+1/+1'), $this->game->hasKeyword($this->game->objects[$id], 'flying')]);
    }
}
