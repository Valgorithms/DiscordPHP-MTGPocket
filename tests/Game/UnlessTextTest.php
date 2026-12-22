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
use MTGPocket\Game\OptionalChoices;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/**
 * `… unless that player pays, discards or sacrifices …`: who is asked, in which
 * order, what counts as paying, and what happens when nobody does.
 *
 * @covers \MTGPocket\Game\UnlessText
 * @covers \MTGPocket\Game\Unless
 */
final class UnlessTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a card and resolves it as far as its first question. */
    private function casts(string $type, string $text, array $targets = [], int $x = 0, int $seat = 0, array $more = []): int
    {
        $id = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, $x, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->settle();

        return $id;
    }

    private function creature(int $seat = 1, string $text = '', array $more = []): int
    {
        return $this->made($seat, 'Creature — Bear', $text, $more);
    }

    /** Answers the question that waits, which must be this player's. */
    private function answers(int $seat, string $option, string $about = ''): void
    {
        $this->assertSame('optional_cost', $this->game->decision($seat), 'Asked of the right player.');
        $choice = $this->game->choiceAwaiting();
        $this->assertStringContainsString($about, OptionalChoices::text($choice, 'prompt'));
        $this->game->chooseOptional($seat, 'optional_cost', $choice['id'], $option);
        $this->settle();
    }

    private function asked(): bool
    {
        return $this->game->choiceAwaiting() !== null;
    }

    private function handOf(int $seat): int
    {
        return count($this->game->players[$seat]->hand);
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadStaysUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Sorcery', 'text' => $text, 'manaCost' => '{1}']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'a cost nobody knows' => ['Each opponent loses 3 life unless they sing a song.'],
            'two things that happen, one to a target' => ['Draw a card and target creature gains flying until end of turn unless target opponent pays 3 life.'],
            'two players in it' => ['Target player gains 2 life and each opponent loses 2 life unless they pay {2}.'],
            'nobody it could be' => ['Draw a card unless they pay {2}.'],
            'nothing it could be' => ['Draw a card unless its controller pays {2}.'],
        ];
    }

    public function testEachWayIsAskedAndAnyIsEnough(): void
    {
        $text = 'Each opponent loses 3 life unless that player sacrifices a nonland permanent of their choice or discards a card.';
        $bear = $this->creature();
        $card = $this->hand(1, 'Forest');
        // Declines both.
        $this->casts('Sorcery', $text);
        $this->answers(1, 'decline', 'You may sacrifice a nonland permanent. Each opponent loses 3 life unless');
        $this->answers(1, 'decline', 'You may discard a card.');
        $this->assertSame([20, 17], [$this->life(0), $this->life(1)]);
        // Discards.
        $this->casts('Sorcery', $text);
        $this->answers(1, 'decline');
        $this->answers(1, 'accept');
        $this->assertSame([17, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->life(1), $this->zone($card), $this->zone($bear)]);
        // Sacrifices: what is left to do.
        $this->casts('Sorcery', $text);
        $this->answers(1, 'accept');
        $this->assertSame([17, GameObject::GRAVEYARD], [$this->life(1), $this->zone($bear)]);
        // Neither is possible: nobody is asked.
        $this->casts('Sorcery', $text);
        $this->assertFalse($this->asked());
        $this->assertSame(14, $this->life(1));
    }

    public function testTwoThingsHappenOrNeither(): void
    {
        $this->lands(1, 'Forest', 1);
        $before = $this->handOf(0);
        $text = 'Draw a card and you gain 2 life unless target opponent pays {1}.';
        $this->casts('Sorcery', $text, ['p:1']);
        $this->answers(1, 'accept');
        $this->assertSame([20, $before], [$this->life(0), $this->handOf(0)]);
        $this->casts('Sorcery', $text, ['p:1']);
        $this->assertSame([22, $before + 1], [$this->life(0), $this->handOf(0)]);
    }

    public function testOnlyThePlayerWhoIsAskedMayAnswerAndItIsSaved(): void
    {
        $this->hand(1, 'Forest');
        $this->casts('Sorcery', 'Target opponent loses 5 life unless that player discards a card.', ['p:1']);
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(1, $choice['seat']);
        $this->assertNull($this->game->decision(0));
        try {
            $this->game->chooseOptional(0, 'optional_cost', $choice['id'], 'decline');
            $this->fail('Not theirs to choose.');
        } catch (GameException) {
            $this->restore();
        }
        $this->answers(1, 'decline');
        $this->assertSame(15, $this->life(1));
    }

    public function testASaveThatAsksTheWrongPlayerIsRefused(): void
    {
        $this->hand(1, 'Forest');
        $this->casts('Sorcery', 'Target opponent loses 5 life unless that player discards a card.', ['p:1']);
        $saved = $this->saved();
        $saved['pendingChoice']['payer'] = 0;
        $this->expectException(\Throwable::class);
        Game::fromArray($saved);
    }

    public function testWhatIsPaidIsPaidByTheOneWhoIsAsked(): void
    {
        $bear = $this->creature();
        $lands = $this->lands(1, 'Forest', 2);
        $text = "Return target creature to its owner's hand unless its controller pays {2}.";
        $this->casts('Instant', $text, [$bear]);
        $this->answers(1, 'accept');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->assertTrue($this->game->objects[$lands[0]]->tapped && $this->game->objects[$lands[1]]->tapped);
        // With no more mana, it goes.
        $this->casts('Instant', $text, [$bear]);
        $this->assertSame(GameObject::HAND, $this->zone($bear));
    }

    public function testDamageInsteadIsDealtToTheOneWhoTakesIt(): void
    {
        $bear = $this->creature(1, '', ['toughness' => '3']);
        $text = "This spell deals 3 damage to target creature unless that creature's controller has this spell deal 5 damage to them.";
        $this->casts('Instant', $text, [$bear]);
        $this->answers(1, 'accept', 'deal 5 damage to you');
        $this->assertSame([15, GameObject::BATTLEFIELD, 0], [$this->life(1), $this->zone($bear), $this->game->objects[$bear]->damage]);
        $this->casts('Instant', $text, [$bear]);
        $this->answers(1, 'decline');
        $this->assertSame([15, GameObject::GRAVEYARD], [$this->life(1), $this->zone($bear)]);
    }

    public function testYouDoSomethingUnlessTheOpponentStopsIt(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of your upkeep, draw a card unless target opponent sacrifices a creature of their choice or pays 3 life.');
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $before = $this->handOf(0);
        $this->answers(1, 'accept', 'pay 3 life');
        $this->assertSame([17, $before], [$this->life(1), $this->handOf(0)]);
    }

    public function testAnyPlayerMayPayInTurnOrder(): void
    {
        $land = $this->made(1, 'Land', '');
        $text = 'For each land, destroy that land unless any player pays 1 life.';
        $this->casts('Sorcery', $text);
        // The active player is asked first, then the other.
        $this->answers(0, 'decline');
        $this->answers(1, 'accept');
        $this->assertSame([20, 19, GameObject::BATTLEFIELD], [$this->life(0), $this->life(1), $this->zone($land)]);
        $this->casts('Sorcery', $text);
        $this->answers(0, 'decline');
        $this->answers(1, 'decline');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($land));
    }

    public function testEachCreatureIsAskedAboutWithTheXOfTheSpell(): void
    {
        $this->lands(0, 'Swamp', 4);
        [$mine, $first, $second] = [$this->creature(0), $this->creature(), $this->creature()];
        $this->casts('Sorcery', 'For each creature, its controller sacrifices it unless they pay X life.', [], 4, 0, ['manaCost' => '{X}']);
        $this->answers(0, 'decline', 'pay 4 life');
        $this->answers(1, 'accept', 'pay 4 life');
        $this->answers(1, 'decline');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), [$mine, $first, $second]));
        $this->assertSame([20, 16], [$this->life(0), $this->life(1)]);
    }

    public function testEachSpellOfTheOpponentIsCounteredUnlessPaidFor(): void
    {
        $spells = [];
        foreach (range(1, 2) as $n) {
            $spells[] = $id = $this->made(1, 'Instant', 'You gain 3 life.', [], GameObject::HAND);
            $this->game->priority = 1;
            $this->game->cast(1, $id);
        }
        $this->lands(1, 'Forest', 4);
        $this->casts('Instant', 'For each spell and ability your opponents control, counter it unless its controller pays {4}.');
        $this->answers(1, 'accept');
        $this->assertSame(23, $this->life(1));
    }

    public function testWhatTheEventIsAboutComesBackUnlessLifeIsPaid(): void
    {
        $this->made(0, 'Enchantment', 'Whenever another creature you own dies, return it to your hand unless target opponent pays 3 life.');
        [$first, $second] = [$this->creature(0), $this->creature(0)];
        $this->casts('Instant', 'Destroy target creature.', [$first]);
        $this->answers(1, 'decline');
        $this->assertSame(GameObject::HAND, $this->zone($first));
        $this->casts('Instant', 'Destroy target creature.', [$second]);
        $this->answers(1, 'accept');
        $this->assertSame([GameObject::GRAVEYARD, 17], [$this->zone($second), $this->life(1)]);
    }

    public function testAnOpponentsPermanentIsTakenUnlessTheyPay(): void
    {
        $this->creature(0, 'Whenever a permanent an opponent controls is put into a graveyard, put that card onto the battlefield under your control unless that opponent pays 3 life.');
        $bear = $this->creature();
        $this->casts('Instant', 'Destroy target creature.', [$bear]);
        $this->answers(1, 'decline');
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($bear), $this->game->objects[$bear]->controller]);
    }

    public function testACounterspellThatIsPaidForWithACard(): void
    {
        $giant = $this->creature(0, 'Whenever this creature becomes the target of a spell an opponent controls, counter that spell unless its controller discards a card.');
        $extra = $this->hand(1, 'Forest');
        $this->casts('Instant', 'Destroy target creature.', [$giant], 0, 1);
        $this->answers(1, 'accept');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($extra), $this->zone($giant)]);
        $other = $this->creature(0, 'Whenever this creature becomes the target of a spell an opponent controls, counter that spell unless its controller discards a card.');
        $this->casts('Instant', 'Destroy target creature.', [$other], 0, 1);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($other));
    }

    public function testATaxOfThePowerItHas(): void
    {
        $this->creature(0, "Whenever an opponent casts their first noncreature spell each turn, draw a card unless that player pays {X}, where X is this creature's power.", ['power' => '2', 'toughness' => '2']);
        $this->lands(1, 'Forest', 2);
        $before = $this->handOf(0);
        $this->casts('Instant', 'You gain 1 life.', [], 0, 1);
        $this->answers(1, 'accept', 'pay {2}');
        $this->assertSame($before, $this->handOf(0));
        // Only the first.
        $this->casts('Instant', 'You gain 1 life.', [], 0, 1);
        $this->assertFalse($this->asked());
        $this->assertSame($before, $this->handOf(0));
    }

    public function testACurseAsksTheEnchantedPlayer(): void
    {
        $id = $this->casts('Enchantment — Aura Curse', "Enchant player\nAt the beginning of enchanted player's upkeep, that player loses 3 life unless they sacrifice a nonland permanent of their choice or discard a card.", ['p:1']);
        $this->assertSame(1, $this->game->objects[$id]->enchantedPlayer);
        $bear = $this->creature();
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->answers(1, 'accept');
        $this->assertSame([20, GameObject::GRAVEYARD], [$this->life(1), $this->zone($bear)]);
    }

    public function testTheControllerOfWhatIsEnchantedPaysForIt(): void
    {
        $bear = $this->creature(1, '', ['manaCost' => '{1}{G}']);
        $this->casts('Enchantment — Aura', "Enchant nonland permanent\nAt the beginning of the upkeep of enchanted permanent's controller, that player sacrifices it unless they pay {X}, where X is its mana value.", [$bear]);
        $this->lands(1, 'Forest', 2);
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->answers(1, 'accept', 'pay {2}');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->passUntil(Step::Upkeep, 4);
        $this->settle();
        $this->answers(1, 'decline');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
    }

    public function testTheUpkeepOfAnEnchantedCreaturesController(): void
    {
        $bear = $this->creature(1, '', ['power' => '3', 'toughness' => '3']);
        $this->casts('Enchantment — Aura', "Enchant creature\nAt the beginning of the upkeep of enchanted creature's controller, that player loses 2 life.", [$bear]);
        $this->casts('Enchantment — Aura', "Enchant creature\nAt the beginning of the upkeep of enchanted creature's controller, put a -1/-1 counter on that creature.", [$bear]);
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->assertSame([20, 18, 2], [$this->life(0), $this->life(1), $this->game->power($this->game->objects[$bear])]);
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertSame([20, 18, 2], [$this->life(0), $this->life(1), $this->game->power($this->game->objects[$bear])], 'Not in the upkeep of the one who enchanted it.');
    }

    public function testCardsThatFollowATargetWhoMayDiscardOneOfAKind(): void
    {
        $text = 'Target player draws three cards. Then that player discards two cards unless they discard a land card.';
        $land = $this->hand(0, 'Forest');
        $before = $this->handOf(0);
        $this->casts('Sorcery', $text, ['p:0']);
        $this->answers(0, 'accept', 'discard a land card');
        $this->assertSame($before + 2, $this->handOf(0));
        $this->assertContains(GameObject::GRAVEYARD, [$this->zone($land), ...array_map($this->zone(...), $this->game->players[0]->graveyard)]);
    }

    public function testATitanStaysOnlyWhenItEscaped(): void
    {
        $titan = "When this creature enters, sacrifice it unless it escaped.\nEscape—{G}, Exile two other cards from your graveyard.";
        $cast = $this->casts('Legendary Creature — Elder Giant', $titan, [], 0, 0, ['power' => '6', 'toughness' => '6']);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($cast));
        $this->made(0, 'Sorcery', '', [], GameObject::GRAVEYARD);
        $this->made(0, 'Sorcery', '', [], GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 1);
        $this->game->priority = 0;
        $how = array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $cast), 'how');
        $this->assertSame(['es'], $how);
        $this->game->cast(0, $cast, 0, [], 'es');
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($cast));
    }

    public function testAnAttackThatCostsManaForEachCounter(): void
    {
        $myr = $this->creature(0, 'This creature can\'t attack or block unless you pay {1} for each +1/+1 counter on it.', ['power' => '2', 'toughness' => '2']);
        $this->game->objects[$myr]->counters['+1/+1'] = 2;
        $this->passUntil(Step::DeclareAttackers, 3);
        try {
            $this->game->declareAttackers(0, [$myr]);
            $this->fail('It is not paid for.');
        } catch (GameException) {
            $this->lands(0, 'Forest', 2);
        }
        $this->game->declareAttackers(0, [$myr]);
        $this->assertArrayHasKey($myr, $this->game->attackers);
    }

    public function testTheBotTakesNoDamageThatWouldKillIt(): void
    {
        $this->game->players[1]->life = 4;
        $bear = $this->creature();
        $this->casts('Instant', 'Destroy target creature unless its controller has this spell deal 4 damage to them.', [$bear]);
        $this->assertTrue(PracticeBot::act($this->game, 1));
        $this->settle();
        $this->assertSame([4, GameObject::GRAVEYARD], [$this->life(1), $this->zone($bear)]);
    }
}
