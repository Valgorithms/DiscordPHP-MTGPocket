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

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/**
 * Objects a player chooses without targeting them, and what is done to them or to all the others.
 *
 * @covers \MTGPocket\Game\ChosenText
 * @covers \MTGPocket\Game\OwnChoices
 * @covers \MTGPocket\Builders\MatchMessageBuilder
 * @covers \MTGPocket\Tutorial\PracticeBot
 */
final class ChosenTest extends CopyTestCase
{
    /** @param int[] $ids */
    private function picks(int $seat, array $ids): void
    {
        $this->game->chooseSacrifice($seat, $this->game->choiceAwaiting()['id'], $ids);
        $this->settle();
    }

    /** @param int[] $ids */
    private function assertThere(array $ids, string $zone = GameObject::BATTLEFIELD): void
    {
        foreach ($ids as $id) {
            $this->assertSame($zone, $this->zone($id), $this->game->objects[$id]->name());
        }
    }

    public function testTheRestIsDestroyed(): void
    {
        [$mine, $theirs, $other] = [$this->bear(0, 'Mine'), $this->bear(1, 'Theirs'), $this->bear(1, 'Other')];
        $land = $this->made(1, 'Land');
        $this->does('Choose up to one creature. Destroy the rest.');
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([0, 0, 1], [$choice['seat'], $choice['min'], $choice['max']]);
        $this->assertEqualsCanonicalizing([$mine, $theirs, $other], $choice['cards'], 'Anyone\'s creatures.');
        $this->assertThere([$mine, $theirs, $other]);
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $choice['id'], [$mine, $theirs]));
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $choice['id'], [$land]));
        $this->rejects(fn () => $this->game->chooseSacrifice(1, $choice['id'], [$theirs]));

        $this->restore($this->saved());
        $this->picks(0, [$theirs]);
        $this->assertThere([$theirs, $land]);
        $this->assertThere([$mine, $other], GameObject::GRAVEYARD);

        $this->does('Choose up to one creature. Destroy the rest.');
        $this->picks(0, []);
        $this->assertThere([$theirs], GameObject::GRAVEYARD);
    }

    public function testNothingToChooseDestroysNothing(): void
    {
        $land = $this->made(1, 'Land');
        $this->does('Choose up to one creature. Destroy the rest.');
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertThere([$land]);
    }

    public function testEachPlayerChoosesBeforeAnythingIsDone(): void
    {
        $creatures = [$this->bear(0, 'A'), $this->bear(0, 'B'), $this->bear(1, 'C'), $this->bear(1, 'D')];
        $this->does('Each player chooses a creature they control. Destroy the rest.');
        $this->assertSame([0, 1, 1], [$this->game->choiceAwaiting()['seat'], $this->game->choiceAwaiting()['min'], $this->game->choiceAwaiting()['max']]);
        $this->picks(0, [$creatures[1]]);
        $this->assertSame(1, $this->game->choiceAwaiting()['seat']);
        $this->rejects(fn () => $this->picks(1, [$creatures[0]]));
        $this->assertThere($creatures);
        $this->picks(1, [$creatures[2]]);
        $this->assertThere([$creatures[1], $creatures[2]]);
        $this->assertThere([$creatures[0], $creatures[3]], GameObject::GRAVEYARD);
    }

    public function testYouChooseForEachPlayer(): void
    {
        $make = fn (int $seat): array => [$this->bear($seat, "Big{$seat}"), $this->bear($seat, "Small{$seat}"), $this->made($seat, 'Artifact'), $this->made($seat, 'Land')];
        [$mine, $theirs] = [$make(0), $make(1)];
        $this->does('For each player, you choose from among the permanents that player controls an artifact, a creature, an enchantment, and a planeswalker. Then each player sacrifices all other nonland permanents they control.');
        $this->assertEqualsCanonicalizing([$mine[0], $mine[1], $mine[2]], $this->game->choiceAwaiting()['cards']);
        $this->picks(0, [$mine[0], $mine[2]]);
        $this->assertSame(0, $this->game->choiceAwaiting()['seat'], 'You choose for them too.');
        $this->rejects(fn () => $this->picks(0, [$theirs[0], $theirs[1]]));
        $this->picks(0, [$theirs[1], $theirs[2]]);
        $this->assertThere([$mine[0], $mine[2], $mine[3], $theirs[1], $theirs[2], $theirs[3]]);
        $this->assertThere([$mine[1], $theirs[0]], GameObject::GRAVEYARD);
    }

    public function testCardsOfEachGraveyardAreReturned(): void
    {
        $mine = $this->bear(0, 'Mine', zone: GameObject::GRAVEYARD);
        $theirs = [$this->bear(1, 'Theirs', zone: GameObject::GRAVEYARD), $this->bear(1, 'Other', zone: GameObject::GRAVEYARD)];
        $this->does('For each player, choose a creature or planeswalker card in that player\'s graveyard. Put those cards onto the battlefield under your control. Then each creature you control becomes a Phyrexian in addition to its other types.');
        $this->assertSame($theirs, $this->game->choiceAwaiting()['cards'], 'Of yours there is only one.');
        $this->picks(0, [$theirs[1]]);
        $this->assertThere([$theirs[0]], GameObject::GRAVEYARD);
        foreach ([$mine, $theirs[1]] as $id) {
            $this->assertThere([$id]);
            $this->assertSame(0, $this->game->objects[$id]->controller);
            $this->assertStringContainsString('Phyrexian', $this->is($id));
        }
    }

    public function testAnOpponentChoosesWhatReturns(): void
    {
        $drana = $this->bear(0, 'Drana', 'Whenever CARDNAME attacks, defending player chooses a nonlegendary creature card in your graveyard. You return that card to the battlefield with an additional +1/+1 counter on it. The creature is a Vampire in addition to its other types.');
        [$one, $two] = [$this->bear(0, 'One', zone: GameObject::GRAVEYARD), $this->bear(0, 'Two', zone: GameObject::GRAVEYARD)];
        $legend = $this->bear(0, 'Legend', type: 'Legendary Creature — Bear', zone: GameObject::GRAVEYARD);
        $this->game->objects[$drana]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$drana]);
        $this->settle();
        $this->assertSame(1, $this->game->choiceAwaiting()['seat']);
        $this->assertEqualsCanonicalizing([$one, $two], $this->game->choiceAwaiting()['cards']);
        $this->picks(1, [$two]);
        $this->assertThere([$two]);
        $this->assertThere([$one, $legend], GameObject::GRAVEYARD);
        $this->assertStringContainsString('3/3', $this->is($two));
        $this->assertStringContainsString('Vampire', $this->is($two));
        $this->assertSame(0, $this->game->objects[$two]->controller);
    }

    public function testALandOfEachBasicType(): void
    {
        $land = fn (int $seat, string $type): int => $this->made($seat, "Basic Land — {$type}");
        $lands = [$land(0, 'Plains'), $land(1, 'Plains'), $land(1, 'Island'), $this->made(1, 'Land')];
        $this->does('Choose a land of each basic land type, then destroy those lands.');
        $this->rejects(fn () => $this->picks(0, [$lands[0], $lands[1]]));
        $this->picks(0, [$lands[1], $lands[2]]);
        $this->assertThere([$lands[1], $lands[2]], GameObject::GRAVEYARD);
        $this->assertThere([$lands[0], $lands[3]]);
    }

    public function testTheOthersCantBlock(): void
    {
        $attacker = $this->bear(0, 'Attacker');
        $blockers = [$this->bear(1, 'One'), $this->bear(1, 'Two')];
        $this->game->cast(0, $this->made(0, 'Sorcery', 'Target opponent chooses a creature they control. Other creatures they control can\'t block this turn.', zone: GameObject::HAND), 0, ['p:1']);
        $this->settle();
        $this->picks(1, [$blockers[0]]);
        $this->game->objects[$attacker]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        $this->assertTrue($this->game->canBlock($this->game->objects[$blockers[0]], $this->game->objects[$attacker]));
        $this->assertFalse($this->game->canBlock($this->game->objects[$blockers[1]], $this->game->objects[$attacker]));
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$attacker], 'can\'t block'), 'Not yours.');
    }

    public function testOneIsKeptApartFromExile(): void
    {
        $bears = [$this->bear(0, 'A'), $this->bear(1, 'B')];
        $saga = 'Choose up to three creatures. You may exile all other creatures. If you do, CARDNAME deals 13 damage to you.';
        $this->does($saga);
        $this->picks(0, [$bears[0]]);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'decline');
        $this->settle();
        $this->assertThere($bears);
        $this->assertSame(20, $this->life(0));

        $this->does($saga);
        $this->picks(0, [$bears[0]]);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertThere([$bears[0]]);
        $this->assertThere([$bears[1]], GameObject::EXILE);
        $this->assertSame(7, $this->life(0));
    }

    public function testACardIsChosenOnceItIsThere(): void
    {
        [$bolt, $other] = array_map(fn (string $name) => $this->bear(0, $name, 'Draw a card.', ['manaCost' => '{0}'], 'Sorcery', GameObject::GRAVEYARD), ['Bolt', 'Other']);
        $this->does('You gain 1 life, then choose an instant or sorcery card in your graveyard. You may cast it this turn. If that spell would be put into your graveyard, exile it instead.');
        $this->picks(0, [$bolt]);
        $this->rejects(fn () => $this->game->cast(0, $other, how: 'mp'));
        $hand = count($this->game->players[0]->hand);
        $this->assertNotContains($bolt, $this->game->players[0]->hand);
        $this->game->cast(0, $bolt, how: 'mp');
        $this->settle();
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
        $this->assertThere([$bolt], GameObject::EXILE);
    }

    public function testACopyOfEachThatIsChosen(): void
    {
        $this->does('Create two 1/1 green Saproling creature tokens.');
        $tokens = array_column($this->tokens(0), 'id');
        $this->does('Choose any number of artifact tokens and/or creature tokens you control. For each of them, create a token that\'s a copy of it.');
        $this->picks(0, [$tokens[0]]);
        $this->assertCount(3, $this->tokens(0));
        $this->does('Choose up to X creatures and/or planeswalkers you control, where X is the number of lands you control. Those permanents phase out.');
        $this->assertNull($this->game->choiceAwaiting(), 'No land, no choice.');
        $this->made(0, 'Land');
        $this->made(0, 'Land');
        $this->does('Choose up to X creatures and/or planeswalkers you control, where X is the number of lands you control. Those permanents phase out.');
        $this->assertSame(2, $this->game->choiceAwaiting()['max']);
        $this->picks(0, [$tokens[0]]);
        $this->assertCount(2, $this->tokens(0));
    }

    public function testThePanelSaysWhatIsChosen(): void
    {
        $this->bear(1, 'Theirs');
        $this->bear(0, 'Mine');
        $this->does('Choose up to one creature. Destroy the rest.');
        $prompt = (new \ReflectionMethod(MatchMessageBuilder::class, 'sacrificePrompt'))->invoke(null, $this->game, []);
        $this->assertStringContainsString('Choose from 0 to 1. What the card does next', $prompt);
    }

    public function testThePracticeBotKeepsItsBest(): void
    {
        [$small, $big] = [$this->bear(1, 'Small'), $this->bear(1, 'Big', more: ['power' => '6', 'toughness' => '6'])];
        $mine = $this->bear(0, 'Mine', more: ['power' => '9', 'toughness' => '9']);
        $this->does('Each player chooses a creature. Destroy each creature chosen this way.');
        $this->picks(0, [$small]);
        $this->assertTrue(PracticeBot::act($this->game, 1));
        $this->settle();
        $this->assertThere([$small, $mine], GameObject::GRAVEYARD);
        $this->assertThere([$big]);

        $tiny = $this->bear(1, 'Tiny');
        $this->bear(0, 'New');
        $this->does('Each player chooses a creature they control. Destroy the rest.');
        $this->assertTrue(PracticeBot::act($this->game, 1));
        $this->settle();
        $this->assertThere([$big]);
        $this->assertThere([$tiny], GameObject::GRAVEYARD);
    }

    /** @dataProvider unread */
    public function testWhatIsNotRead(string $text): void
    {
        $this->assertNotSame([], self::reads($text)->unsupported);
    }

    /** @return array<string, string[]> */
    public static function unread(): array
    {
        return [
            'something else follows' => ['Choose a creature you control. Destroy all other creatures except in some way nobody knows.'],
            'if you do after none' => ['Choose up to one creature. If you do, draw a card.'],
        ];
    }
}
