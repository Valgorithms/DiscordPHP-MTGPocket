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
use MTGPocket\Game\Step;

/**
 * What is shuffled into which library, what can't be the target of what, creatures that
 * block several attackers, cards put into graveyards, and Powerstone tokens.
 *
 * @covers \MTGPocket\Game\ShuffleText
 * @covers \MTGPocket\Game\CombatText
 * @covers \MTGPocket\Game\HappeningText
 */
final class ShuffleTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function does(string $text, array $targets = [], int $seat = 0, array $more = []): int
    {
        $id = $this->made($seat, 'Instant', $text, $more, GameObject::HAND);
        $this->assertSame([], $this->game->objects[$id]->printed()->unsupported);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, $targets);
        $this->settle();

        return $id;
    }

    private function refuses(string $text, array $targets, int $seat = 0, array $more = []): void
    {
        try {
            $this->does($text, $targets, $seat, $more);
            $this->fail('That was accepted.');
        } catch (GameException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    private function creature(int $seat, string $text = '', string $zone = GameObject::BATTLEFIELD, array $more = []): int
    {
        return $this->made($seat, 'Creature — Bear', $text, $more + ['power' => '2', 'toughness' => '2', 'manaCost' => '{2}'], $zone);
    }

    /** @return string[] */
    private function zones(int ...$ids): array
    {
        return array_map($this->zone(...), $ids);
    }

    /** @return int[] How many cards are in the library, hand and graveyard of a player. */
    private function piles(int $seat): array
    {
        $player = $this->game->players[$seat];

        return [count($player->library), count($player->hand), count($player->graveyard)];
    }

    public function testItsOwnerShufflesItIntoTheirLibrary(): void
    {
        $theirs = $this->creature(1);
        $before = $this->piles(1)[0];
        $this->does('The owner of target creature shuffles it into their library, then reveals the top card of their library.', ["o:{$theirs}"]);
        $this->assertSame([GameObject::LIBRARY, $before + 1], [$this->zone($theirs), $this->piles(1)[0]]);
        [$first, $second, $land] = [$this->creature(0, '', GameObject::GRAVEYARD), $this->creature(1, '', GameObject::GRAVEYARD), $this->made(1, 'Land', '')];
        $this->does('Shuffle up to two target cards from graveyards into their owners\' libraries.', ["o:{$first}", "o:{$second}"]);
        $this->assertSame([GameObject::LIBRARY, GameObject::LIBRARY], $this->zones($first, $second));
        $this->assertContains($first, $this->game->players[0]->library);
        $this->assertContains($second, $this->game->players[1]->library);
        $this->refuses('Target nonland permanent\'s owner shuffles it into their library.', ["o:{$land}"]);
    }

    public function testCardsOfTheirChoiceFromTheirGraveyard(): void
    {
        [$bear, $other, $land] = [$this->creature(0, '', GameObject::GRAVEYARD), $this->creature(0, '', GameObject::GRAVEYARD), $this->made(0, 'Land', '', [], GameObject::GRAVEYARD)];
        $this->does('Shuffle all creature cards from your graveyard into your library.');
        $this->restore();
        $this->assertSame([GameObject::LIBRARY, GameObject::LIBRARY, GameObject::GRAVEYARD], $this->zones($bear, $other, $land));
    }

    public function testEachPlayerShufflesHandAndGraveyard(): void
    {
        $theirs = $this->creature(1, '', GameObject::GRAVEYARD);
        $total = array_map(fn (int $seat) => array_sum($this->piles($seat)), [0, 1]);
        $spell = $this->does('Each player shuffles their hand and graveyard into their library, then draws three cards.');
        $this->assertSame([GameObject::GRAVEYARD, 3, 3, 0], [$this->zone($spell), $this->piles(0)[1], $this->piles(1)[1], $this->piles(1)[2]]);
        $this->assertSame([$total[0] + 1, $total[1]], array_map(fn (int $seat) => array_sum($this->piles($seat)), [0, 1]));
        $this->assertNotSame(GameObject::GRAVEYARD, $this->zone($theirs));
    }

    public function testShuffledInsteadOfPutIntoAGraveyard(): void
    {
        $text = 'If CARDNAME would be put into a graveyard from anywhere, reveal CARDNAME and shuffle it into its owner\'s library instead.';
        [$giant, $inHand] = [$this->creature(1, $text), $this->creature(1, $text, GameObject::HAND)];
        $bear = $this->creature(1);
        $this->does('Destroy all creatures.');
        $this->assertSame([GameObject::LIBRARY, GameObject::GRAVEYARD], $this->zones($giant, $bear));
        $this->does('Target player discards their hand.', ['p:1']);
        $this->assertSame([GameObject::LIBRARY, 0], [$this->zone($inHand), $this->piles(1)[1]]);
    }

    public function testCantBeTheTargetOfSpellsOfAColor(): void
    {
        $mine = $this->creature(1, "CARDNAME can't be the target of black or red spells your opponents control.");
        $bolt = 'CARDNAME deals 1 damage to target creature.';
        $this->refuses($bolt, ["o:{$mine}"], 0, ['colors' => ['R'], 'manaCost' => '{0}']);
        $this->does($bolt, ["o:{$mine}"], 0, ['colors' => ['W'], 'manaCost' => '{0}']);
        $this->assertSame(1, $this->game->objects[$mine]->damage);
        // Its own controller may, whatever the color, and so may a red ability.
        $this->does('Target creature gets +1/+1 until end of turn.', ["o:{$mine}"], 1, ['colors' => ['R'], 'manaCost' => '{0}']);
        $pinger = $this->creature(0, '{0}: CARDNAME deals 1 damage to target creature.', GameObject::BATTLEFIELD, ['colors' => ['R']]);
        $this->game->priority = 0;
        $this->game->activate(0, $pinger, 0, ["o:{$mine}"]);
        $this->settle();
        $this->assertSame(2, $this->game->objects[$mine]->damage);
    }

    public function testCantBeTheTargetOfAbilities(): void
    {
        $mine = $this->creature(1, "CARDNAME can't be the target of abilities from artifact sources your opponents control.");
        $ability = '{0}: CARDNAME deals 1 damage to target creature.';
        [$golem, $human] = [$this->made(0, 'Artifact', $ability), $this->creature(0, $ability)];
        $this->game->priority = 0;
        $this->game->activate(0, $human, 0, ["o:{$mine}"]);
        $this->settle();
        $this->assertSame(1, $this->game->objects[$mine]->damage);
        $this->does('CARDNAME deals 0 damage to target creature.', ["o:{$mine}"]);
        $this->expectException(GameException::class);
        $this->game->priority = 0;
        $this->game->activate(0, $golem, 0, ["o:{$mine}"]);
    }

    public function testCantBeTheTargetOfWhatTheOpponentsOfItsCasterControl(): void
    {
        $theirs = $this->creature(1);
        $grow = 'Target creature gets +1/+1 until end of turn.';
        $this->does("Target creature can't be the target of spells or abilities your opponents control this turn.", ["o:{$theirs}"]);
        $this->restore();
        $this->refuses($grow, ["o:{$theirs}"], 1);
        $this->does($grow, ["o:{$theirs}"]);
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->does($grow, ["o:{$theirs}"], 1);
        $this->assertSame(3, $this->game->power($this->game->objects[$theirs]));
    }

    public function testASpellFizzlesWhenItsTargetNoLongerCanBe(): void
    {
        $theirs = $this->creature(1);
        [$kill, $save] = [$this->made(0, 'Instant', 'Destroy target creature.', ['colors' => ['B']], GameObject::HAND), $this->made(1, 'Instant', "Creatures you control can't be the targets of blue or black spells this turn.", [], GameObject::HAND)];
        $this->game->priority = 0;
        $this->game->cast(0, $kill, 0, ["o:{$theirs}"]);
        $this->game->priority = 1;
        $this->game->cast(1, $save, 0, []);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($theirs));
    }

    public function testCardsInGraveyardsCantBeTargets(): void
    {
        $card = $this->creature(0, '', GameObject::GRAVEYARD);
        $seal = $this->made(1, 'Enchantment', "Cards in graveyards can't be the targets of spells or abilities.");
        $return = 'Return target creature card from your graveyard to your hand.';
        $this->refuses($return, ["o:{$card}"]);
        $this->does('Destroy target enchantment.', ["o:{$seal}"]);
        $this->does($return, ["o:{$card}"]);
        $this->assertSame(GameObject::HAND, $this->zone($card));
    }

    public function testBlockingSeveralAttackers(): void
    {
        $attackers = [$this->creature(0), $this->creature(0), $this->creature(0), $this->creature(0)];
        [$two, $all, $one] = [$this->creature(1, "CARDNAME can block an additional creature each combat.\n{0}: CARDNAME can block an additional creature this turn."), $this->creature(1, 'CARDNAME can block any number of creatures.'), $this->creature(1)];
        $most = fn () => array_map(fn (int $id) => $this->game->mostBlocks($this->game->objects[$id]), [$two, $all, $one]);
        $this->assertSame([2, 100, 1], $most());
        foreach ([1, 2] as $_) {
            $this->game->priority = 1;
            $this->game->activate(1, $two, 0, []);
            $this->settle();
        }
        $this->assertSame([4, 100, 1], $most());
        foreach ($attackers as $id) {
            $this->game->objects[$id]->summoningSick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $attackers);
        $this->restore();
        $this->passUntil(Step::DeclareBlockers);
        foreach ([[$one => array_slice($attackers, 0, 2)], [$two => [...$attackers, $all]]] as $blocks) {
            try {
                $this->game->declareBlockers(1, $blocks);
                $this->fail('That was accepted.');
            } catch (GameException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->game->declareBlockers(1, [$all => $attackers, $two => $attackers]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(20, $this->life(1));
        $this->assertContains(GameObject::GRAVEYARD, $this->zones($two, $all));
    }

    public function testCardsPutIntoAGraveyardFromALibrary(): void
    {
        $this->made(0, 'Enchantment', 'Whenever one or more creature cards are put into your graveyard from your library, you gain 1 life.');
        $this->made(0, 'Enchantment', 'Whenever a creature card is put into an opponent\'s graveyard from anywhere, you gain 10 life.');
        foreach ([0, 0, 1] as $seat) {
            $card = $this->creature($seat, '', GameObject::HAND);
            $this->game->players[$seat]->hand = array_values(array_diff($this->game->players[$seat]->hand, [$card]));
            $this->game->objects[$card]->zone = GameObject::LIBRARY;
            $this->game->players[$seat]->library[] = $card;
        }
        $this->does('Mill two cards.');
        $this->assertSame(21, $this->life(0));
        $this->does('Target player mills a card.', ['p:1']);
        $this->assertSame(31, $this->life(0));
        $bear = $this->creature(0);
        $this->does('Destroy target creature.', ["o:{$bear}"]);
        $this->assertSame(31, $this->life(0));
        $bear = $this->creature(1);
        $this->does('Destroy target creature.', ["o:{$bear}"]);
        $this->assertSame(41, $this->life(0));
    }

    public function testThatCardFromAnywhere(): void
    {
        $this->made(0, 'Enchantment', 'Whenever another card is put into a graveyard from anywhere, exile that card.');
        $bear = $this->creature(1);
        $kill = $this->does('Destroy target creature.', ["o:{$bear}"]);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], $this->zones($bear, $kill));
    }

    public function testMilledOntoTheBattlefield(): void
    {
        $text = 'When CARDNAME is put into your graveyard from your library, you may put it onto the battlefield.';
        $card = $this->creature(0, $text, GameObject::HAND);
        $this->does('Discard a card.');
        $this->made(0, 'Land', '', [], GameObject::HAND);
        $this->assertSame([], $this->game->stack);
        $this->does('Shuffle your hand and graveyard into your library.');
        $library = array_values(array_diff($this->game->players[0]->library, [$card]));
        $this->game->players[0]->library = [...$library, $card];
        $this->does('Mill a card.');
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($card));
    }

    public function testPutIntoAGraveyardOrExile(): void
    {
        $this->made(0, 'Artifact', 'Whenever CARDNAME or another nontoken artifact you control is put into a graveyard from the battlefield or is put into exile from the battlefield, you gain 1 life.');
        $all = array_map(fn () => $this->made(0, 'Artifact', ''), range(1, 3));
        $this->does('Destroy target artifact.', ["o:{$all[0]}"]);
        $this->does('Exile target artifact.', ["o:{$all[1]}"]);
        $this->does("Return target artifact to its owner's hand.", ["o:{$all[2]}"]);
        $this->assertSame(22, $this->life(0));
    }

    public function testPowerstones(): void
    {
        $this->does('Create two tapped Powerstone tokens.');
        $stones = array_values(array_filter($this->game->battlefield, fn (int $id) => $this->game->objects[$id]->name() === 'Powerstone'));
        $this->assertCount(2, $stones);
        $this->assertTrue($this->game->objects[$stones[0]]->tapped);
        foreach ($stones as $id) {
            $this->game->objects[$id]->tapped = false;
        }
        $cost = ['manaCost' => '{2}', 'power' => '1', 'toughness' => '1'];
        [$bear, $golem] = [$this->made(0, 'Creature — Bear', '', $cost, GameObject::HAND), $this->made(0, 'Artifact Creature — Golem', '', $cost, GameObject::HAND)];
        $this->game->priority = 0;
        $this->assertSame([false, true], [$this->game->canCast(0, $bear), $this->game->canCast(0, $golem)]);
        $wand = $this->made(0, 'Enchantment', '{2}: You gain 1 life.');
        $this->assertContains([$wand, 0], $this->game->activatableAbilities(0));
    }

    /** @dataProvider unread */
    public function testUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Nobody', 'type' => 'Creature — Bear', 'text' => $text, 'manaCost' => '{0}', 'power' => '1', 'toughness' => '1']))->unsupported);
    }

    public static function unread(): array
    {
        return array_map(fn (string $text) => [$text], [
            "CARDNAME can't be the target of lucky spells.",
            'CARDNAME can block an additional creature each combat for each Equipment attached to CARDNAME.',
            'Whenever a creature card is put into a pocket from your library, draw a card.',
            'When CARDNAME enters, its owner shuffles their pockets into their library.',
            'Whenever one or more land cards are put into your graveyard from your library, put them onto the battlefield tapped.',
        ]);
    }
}
