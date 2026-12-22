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
 * What players sacrifice, exile, return, tap or keep of their own, of their choice.
 *
 * @covers \MTGPocket\Game\OwnChoices
 * @covers \MTGPocket\Game\OwnChoiceText
 */
final class OwnChoiceTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function does(string $text, array $targets = []): int
    {
        $id = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->assertSame([], $this->game->objects[$id]->printed()->unsupported);
        $this->game->priority = 0;
        $this->game->cast(0, $id, 0, $targets);
        $this->settle();

        return $id;
    }

    private function creature(int $seat, int $size = 2, string $text = '', string $zone = GameObject::BATTLEFIELD, string $cost = '{2}'): int
    {
        return $this->made($seat, 'Creature — Bear', $text, ['power' => (string) $size, 'toughness' => (string) $size, 'manaCost' => $cost], $zone);
    }

    private function choose(int $seat, int ...$ids): void
    {
        $this->game = Game::fromArray($this->saved());
        $this->assertSame('sacrifice', $this->game->decision($seat));
        $this->game->chooseSacrifice($seat, $this->game->choiceAwaiting()['id'], $ids);
        $this->settle();
    }

    private function refuse(int $seat, int ...$ids): void
    {
        $before = $this->saved();
        try {
            $this->game->chooseSacrifice($seat, $this->game->choiceAwaiting()['id'], $ids);
            $this->fail('That choice was accepted.');
        } catch (GameException $e) {
            $this->assertNotSame('', $e->getMessage());
        }
        $this->assertSame($before, $this->saved());
    }

    /** @return string[] */
    private function zones(int ...$ids): array
    {
        return array_map($this->zone(...), $ids);
    }

    public function testTheTargetPlayerChooses(): void
    {
        [$small, $big, $mine] = [$this->creature(1, 1), $this->creature(1, 5), $this->creature(0)];
        $this->does('Target player sacrifices a creature of their choice.', ['p:1']);
        $this->assertSame([$small, $big], $this->game->choiceAwaiting()['cards']);
        $this->refuse(1);
        $this->refuse(1, $mine);
        $this->refuse(1, $small, $big);
        $this->choose(1, $big);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones($small, $big, $mine));
    }

    public function testExiled(): void
    {
        [$one, $two, $land] = [$this->creature(1), $this->creature(1), $this->battlefield(1, 'Forest')];
        $this->does('Target opponent exiles a creature they control.', ['p:1']);
        $this->refuse(1, $land);
        $this->choose(1, $two);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::EXILE], $this->zones($one, $two));
        // The last one is no choice.
        $this->does('Target opponent exiles a creature they control.', ['p:1']);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(GameObject::EXILE, $this->zone($one));
        $this->does('Target opponent exiles a creature they control.', ['p:1']);
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testOnlyWhatIsDescribed(): void
    {
        [$bird, $bear, $wurm] = [$this->creature(1, 2, 'Flying'), $this->creature(1), $this->creature(1, 6, '', GameObject::BATTLEFIELD, '{6}')];
        $this->does('Each opponent sacrifices a creature of their choice with flying.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones($bird, $bear, $wurm));
        $this->does('Target player sacrifices a creature of their choice with mana value 3 or less.', ['p:1']);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones($bear, $wurm));
    }

    public function testTheGreatestAndThoseThatTie(): void
    {
        [$three, $other, $two] = [$this->creature(1, 1, '', GameObject::BATTLEFIELD, '{3}'), $this->creature(1, 9, '', GameObject::BATTLEFIELD, '{3}'), $this->creature(1, 5)];
        $text = 'Target opponent exiles a creature or planeswalker they control with the greatest mana value among creatures and planeswalkers they control.';
        $this->does($text, ['p:1']);
        $this->assertSame([$three, $other], $this->game->choiceAwaiting()['cards']);
        $this->refuse(1, $two);
        $this->choose(1, $three);
        $this->does($text, ['p:1']);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD], $this->zones($three, $other, $two));
    }

    public function testEveryoneChoosesBeforeAnythingIsReturned(): void
    {
        $lands = [$this->battlefield(0, 'Plains'), $this->battlefield(0, 'Island'), $this->battlefield(1, 'Swamp'), $this->battlefield(1, 'Forest')];
        $this->does('Each player returns a land they control to its owner\'s hand.');
        $this->choose(0, $lands[1]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($lands[1]));
        $this->choose(1, $lands[2]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND, GameObject::HAND, GameObject::BATTLEFIELD], $this->zones(...$lands));
    }

    public function testHalfOfThem(): void
    {
        $mine = [$this->creature(0), $this->creature(0), $this->creature(0)];
        $yours = $this->creature(1);
        $this->does('Each player sacrifices half the creatures they control of their choice, rounded up.');
        $this->refuse(0, $mine[0]);
        $this->choose(0, $mine[0], $mine[2]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zones(...[...$mine, $yours]));
        $this->does('Each player sacrifices half the creatures they control of their choice, rounded down.');
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($mine[1]));
    }

    public function testKeepingSomeAndSacrificingTheRest(): void
    {
        $mine = [$this->creature(0), $this->creature(0), $this->creature(0)];
        $yours = [$this->creature(1), $land = $this->battlefield(1, 'Forest')];
        $this->does('Each player chooses up to two creatures they control, then sacrifices the rest.');
        $this->assertSame([0, 2], [$this->game->choiceAwaiting()['min'], $this->game->choiceAwaiting()['max']]);
        $this->refuse(0, ...$mine);
        $this->choose(0, $mine[1]);
        $this->choose(1);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones(...[...$mine, ...$yours]));
    }

    public function testTheirTotalPowerIsLimited(): void
    {
        $mine = [$this->creature(0, 1), $this->creature(0, 3), $this->creature(0, 2), $this->creature(0, 5)];
        $this->does('Each player chooses any number of creatures they control with total power 4 or less, then sacrifices all other creatures they control.');
        $this->refuse(0, $mine[1], $mine[2]);
        $this->refuse(0, $mine[3]);
        $this->choose(0, $mine[0], $mine[1]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zones(...$mine));
    }

    public function testOneOfEachKindIsKept(): void
    {
        $golem = $this->made(1, 'Artifact Creature — Golem', '', ['power' => '4', 'toughness' => '4']);
        $bear = $this->creature(1);
        $rock = $this->made(1, 'Artifact');
        $land = $this->battlefield(1, 'Forest');
        $this->does('Each opponent chooses an artifact, a creature, and an enchantment from among the nonland permanents they control, then sacrifices the rest.');
        $this->refuse(1);
        $this->refuse(1, $rock);
        $this->refuse(1, $golem, $bear, $rock);
        $before = $this->saved();
        // It is both of them.
        $this->choose(1, $golem);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones($golem, $bear, $rock, $land));
        $this->game = Game::fromArray($before);
        $this->choose(1, $golem, $rock);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones($golem, $bear, $rock, $land));
    }

    public function testOneOfEachKindIsSacrificed(): void
    {
        $golem = $this->made(1, 'Artifact Creature — Golem', '', ['power' => '4', 'toughness' => '4']);
        $bear = $this->creature(1);
        $rock = $this->made(1, 'Artifact');
        $this->does('Target player sacrifices an artifact and a creature of their choice.', ['p:1']);
        $this->assertSame([2, 2], [$this->game->choiceAwaiting()['min'], $this->game->choiceAwaiting()['max']]);
        $this->refuse(1, $golem);
        $this->choose(1, $golem, $bear);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones($golem, $bear, $rock));
        // Only one of them is there.
        $this->does('Target player sacrifices an artifact and a creature of their choice.', ['p:1']);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($rock));
    }

    public function testTheRestIsDestroyed(): void
    {
        $lands = $this->lands(1, 'Forest', 3);
        $god = $this->creature(1, 5, 'Indestructible');
        $bear = $this->creature(1);
        $this->does('Each player chooses two lands they control. Destroy all other permanents.');
        $this->choose(1, $lands[0], $lands[2]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], $this->zones(...[...$lands, $god, $bear]));
    }

    public function testCardsOfAHandAndAGraveyard(): void
    {
        $hand = [$this->hand(1, 'Grizzly Bears'), $this->hand(1, 'Hill Giant')];
        $this->does('Target opponent puts a card from their hand on top of their library.', ['p:1']);
        $this->choose(1, $hand[1]);
        $this->assertSame($hand[1], $this->game->players[1]->library[array_key_last($this->game->players[1]->library)]);
        $this->assertStringNotContainsString('Hill Giant', json_encode(array_slice($this->game->log, -3)));
        $dead = [$this->creature(1, 2, '', GameObject::GRAVEYARD), $this->creature(1, 2, '', GameObject::GRAVEYARD), $this->made(1, 'Sorcery', '', [], GameObject::GRAVEYARD)];
        $mine = $this->creature(0, 2, '', GameObject::GRAVEYARD);
        $this->does('Target player exiles a card from their graveyard.', ['p:1']);
        $this->refuse(1, $mine);
        $this->choose(1, $dead[2]);
        $this->assertSame(GameObject::EXILE, $this->zone($dead[2]));
        $this->does('Each player puts a creature card from their graveyard onto the battlefield.');
        $this->choose(1, $dead[1]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones($dead[0], $dead[1], $mine));
        $this->assertSame([1, 0], [$this->game->objects[$dead[1]]->controller, $this->game->objects[$mine]->controller]);
        $this->does('Each player returns all creature cards from their graveyard to their hand.');
        $this->assertSame(GameObject::HAND, $this->zone($dead[0]));
    }

    public function testUntappingOneLandEachUpkeep(): void
    {
        $this->made(0, 'Enchantment', "Lands don't untap during their controllers' untap steps.\nAt the beginning of each player's upkeep, that player untaps a land they control.");
        $lands = $this->lands(1, 'Forest', 2);
        foreach ($lands as $land) {
            $this->game->objects[$land]->tapped = true;
        }
        $this->passUntil(Step::Upkeep, $this->game->turn + 1);
        $this->settle();
        $this->choose(1, $lands[1]);
        $this->assertSame([true, false], [$this->game->objects[$lands[0]]->tapped, $this->game->objects[$lands[1]]->tapped]);
    }

    public function testThoseWhoCant(): void
    {
        $text = 'Each player sacrifices a creature of their choice. Each player who can\'t discards a card.';
        [$bear, $card, $mine] = [$this->creature(0), $this->hand(1, 'Forest'), $this->hand(0, 'Forest')];
        $this->does($text);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::HAND], $this->zones($bear, $card, $mine));
        // Nothing to discard is not a creature that is missing.
        $theirs = $this->creature(1);
        $this->does($text);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zones($theirs, $mine));
        $this->does('Each opponent discards a card. Each opponent who can\'t loses 3 life.');
        $this->assertSame([20, 17], [$this->life(0), $this->life(1)]);
        $this->hand(1, 'Forest');
        $this->does('Each opponent discards a card. Each opponent who can\'t loses 3 life.');
        $this->assertSame(17, $this->life(1));
    }

    public function testTheUpkeepOfOneWhoCant(): void
    {
        $demon = $this->made(0, 'Enchantment', "At the beginning of each player's upkeep, that player sacrifices a creature of their choice. If the player can't, sacrifice CARDNAME.");
        $bear = $this->creature(1);
        $this->passUntil(Step::Draw, $this->game->turn + 1);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], $this->zones($demon, $bear));
        $this->passUntil(Step::Draw, $this->game->turn + 1);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($demon));
    }

    public function testItsControllerSacrificesIt(): void
    {
        $bear = $this->creature(1, 3);
        $this->does('Target creature\'s controller sacrifices it, then creates X 1/1 green and white Elf Warrior creature tokens, where X is that creature\'s power.', ["o:{$bear}"]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
        $this->assertCount(3, array_filter($this->game->permanents(1), fn (GameObject $o) => $o->definition()->isToken()));
        // Not destroyed.
        $god = $this->creature(1, 5, 'Indestructible');
        $this->does('The controller of target creature sacrifices it, then draws a card.', ["o:{$god}"]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($god));
        $this->assertCount(1, $this->game->players[1]->hand);
    }

    public function testWhatAnAuraWasOnIsSacrificedAsItLeaves(): void
    {
        $land = $this->battlefield(1, 'Forest');
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant permanent\nWhen CARDNAME leaves the battlefield, enchanted permanent's controller sacrifices it.");
        $this->game->objects[$aura]->attachedTo = $land;
        $this->does('Return target enchantment to its owner\'s hand.', ["o:{$aura}"]);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD], $this->zones($aura, $land));
    }

    public function testItsOwnerChoosesTheTopOrTheBottom(): void
    {
        foreach (['top', 'bottom'] as $end) {
            $bear = $this->creature(1);
            $this->does('The owner of target nonland permanent puts it on their choice of the top or bottom of their library.', ["o:{$bear}"]);
            $this->game = Game::fromArray($this->saved());
            $this->assertSame([null, 'word'], [$this->game->decision(0), $this->game->decision(1)]);
            $this->game->chooseWord(1, $this->game->choiceAwaiting()['id'], $end);
            $library = $this->game->players[1]->library;
            $this->assertSame($bear, $library[$end === 'top' ? array_key_last($library) : 0]);
        }
    }

    public function testThePracticeBotKeepsTheBestAndGivesUpTheLeast(): void
    {
        [$small, $big, $middle] = [$this->creature(1, 1), $this->creature(1, 5), $this->creature(1, 3)];
        $this->does('Target player sacrifices a creature of their choice.', ['p:1']);
        $this->assertTrue(PracticeBot::act($this->game, 1));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($small));
        $this->does('Each opponent chooses a creature they control, then sacrifices the rest.');
        $this->assertTrue(PracticeBot::act($this->game, 1));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], $this->zones($big, $middle));
        $rock = $this->made(1, 'Artifact');
        $golem = $this->made(1, 'Artifact Creature — Golem', '', ['power' => '1', 'toughness' => '1']);
        $this->does('Target player sacrifices an artifact and a creature of their choice.', ['p:1']);
        $this->assertTrue(PracticeBot::act($this->game, 1));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zones($big, $rock, $golem));
        $this->creature(1, 2);
        $this->creature(1, 3);
        $this->does('Each player chooses any number of creatures they control with total power 4 or less, then sacrifices all other creatures they control.');
        $this->assertTrue(PracticeBot::act($this->game, 1));
        $this->assertSame([3], array_map($this->game->power(...), array_values($this->game->permanents(1))));
    }

    public function testABrokenSaveIsRefused(): void
    {
        [$one, $two] = [$this->creature(1), $this->creature(1)];
        $this->does('Each opponent chooses up to one creature they control, then sacrifices the rest.');
        $saved = $this->saved();
        foreach ([
            ['does', ['do' => 'steal']], ['does', ['do' => 'top']], ['min', 1], ['max', 2], ['cards', [$one]],
        ] as [$key, $value]) {
            try {
                Game::fromArray(['pendingChoice' => [$key => $value] + $saved['pendingChoice']] + $saved);
                $this->fail("A choice with another {$key} was accepted.");
            } catch (GameException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->choose(1, $two);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones($one, $two));
    }

    /** @dataProvider notRead */
    public function testWhatIsNotRead(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Unread', 'type' => 'Enchantment', 'text' => $text]))->unsupported);
    }

    public static function notRead(): array
    {
        return [
            'both places' => ['When CARDNAME enters, each opponent exiles a card from their hand or a permanent they control.'],
            'whose' => ['When CARDNAME enters, each opponent exiles a creature you control of their choice.'],
            'another limit' => ['When CARDNAME enters, each opponent sacrifices a creature of their choice that lost a race.'],
            'not theirs' => ['When CARDNAME enters, each opponent taps a creature.'],
        ];
    }

    public function testAnEventIsStillAnEvent(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a player sacrifices a creature, you gain 1 life.');
        $this->creature(1);
        $this->does('Each opponent sacrifices a creature of their choice.');
        $this->settle();
        $this->assertSame(21, $this->life(0));
    }
}
