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
use MTGPocket\Tutorial\PracticeBot;

/**
 * Abilities with modes: which can be chosen, how many, and what is done then.
 *
 * @covers \MTGPocket\Game\ModesText
 * @covers \MTGPocket\Game\CardDefinition
 */
final class ModesTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function enters(string $text, array $more = [], int $x = 0): int
    {
        $id = $this->made(0, 'Creature — Scout', $text, $more, GameObject::HAND);
        $this->game->cast(0, $id, $x);
        $this->settle();

        return $id;
    }

    /** @return int[][] The sets of modes that are offered now. */
    private function offered(int $seat = 0): array
    {
        $this->assertSame('mode', $this->game->decision($seat));

        return $this->game->choiceAwaiting()['options'];
    }

    private function choose(int ...$modes): void
    {
        $this->restore();
        $at = array_search($modes, $this->offered(), true);
        $this->assertIsInt($at, 'That can be chosen.');
        $this->game->chooseMode(0, $at);
        $this->settle();
    }

    private function handOf(int $seat): int
    {
        return count($this->game->players[$seat]->hand);
    }

    /** @dataProvider unread */
    public function testWhatIsNotRead(string $type, string $text, array $unread): void
    {
        $this->assertSame($unread, (new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}']))->unsupported);
    }

    public static function unread(): array
    {
        return [
            'one mode' => ['Artifact', "Whenever you draw a card, choose one —\n• You gain 1 life.\n• Sing a song.", ['• Sing a song.']],
            'the event' => ['Artifact', "Whenever you sing, choose one —\n• You gain 1 life.\n• Draw a card.", ['Whenever you sing, choose one —']],
            'a cost' => ['Artifact', "Sing a song: Choose one —\n• You gain 1 life.\n• Draw a card.", ['Sing a song: You gain 1 life.', 'Sing a song: Draw a card.']],
            'one worth two' => ['Sorcery', "Choose up to five {P} worth of modes. You may choose the same mode more than once.\n{P} — Draw a card.\n{P}{P} — Sing a song.", ['• Sing a song.']],
        ];
    }

    public function testOneCostForEachMode(): void
    {
        $creature = $this->made(1, 'Creature — Bear');
        $jitte = $this->made(0, 'Artifact', "Remove a charge counter from CARDNAME: Choose one —\n• Target creature gets -1/-1 until end of turn.\n• You gain 2 life.");
        $this->game->objects[$jitte]->counters['charge'] = 2;
        $this->game->activate(0, $jitte, 0, ["o:{$creature}"]);
        $this->game->activate(0, $jitte, 1);
        $this->settle();
        $this->assertSame([22, 1, 0], [$this->life(0), $this->game->power($this->game->objects[$creature]), $this->game->objects[$jitte]->counters['charge'] ?? 0]);
        $this->expectException(GameException::class);
        $this->game->activate(0, $jitte, 1);
    }

    public function testEachModeOnceEachTurnOrEver(): void
    {
        $turn = $this->made(0, 'Artifact', "{0}: Choose one that hasn't been chosen this turn —\n• You gain 1 life.\n• You gain 10 life.");
        $ever = $this->made(0, 'Artifact', "{0}: Choose one that hasn't been chosen —\n• You gain 100 life.\n• You gain 1000 life.");
        foreach ([[$turn, 0], [$turn, 1], [$ever, 0]] as [$id, $mode]) {
            $this->game->activate(0, $id, $mode);
            $this->settle();
            try {
                $this->game->activate(0, $id, $mode);
                $this->fail('Twice.');
            } catch (GameException) {
                $this->assertSame([], $this->game->stack);
            }
        }
        $this->assertSame(131, $this->life(0));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->game->activate(0, $turn, 0);
        $this->game->activate(0, $ever, 1);
        $this->settle();
        $this->assertSame(1132, $this->life(0));
        $this->expectException(GameException::class);
        $this->game->activate(0, $ever, 0);
    }

    private function cannotActivate(int $id, int $index): void
    {
        try {
            $this->game->activate(0, $id, $index);
        } catch (GameException $e) {
            $this->assertStringContainsString('already activated', $e->getMessage());

            return;
        }
        $this->fail('Activated again.');
    }

    public function testOneLimitForAllModes(): void
    {
        $turn = $this->made(0, 'Artifact', "{0}: Choose one. Activate only once each turn.\n• You gain 1 life.\n• You gain 10 life.");
        $ever = $this->made(0, 'Artifact', "{0}: Choose one. Activate only once.\n• You gain 100 life.\n• You gain 1000 life.");
        foreach ([$turn, $ever] as $id) {
            $this->game->activate(0, $id, 0);
            $this->settle();
            $this->cannotActivate($id, 1);
        }
        $this->restore();
        $this->passUntil(Step::PrecombatMain, 3);
        $this->cannotActivate($ever, 1);
        $this->game->activate(0, $turn, 1);
        $this->settle();
        $this->assertSame(131, $this->life(0));
        $this->cannotActivate($turn, 0);
    }

    public function testThePactRunsOut(): void
    {
        $this->made(0, 'Enchantment', "At the beginning of your upkeep, choose one that hasn't been chosen —\n• You gain 4 life.\n• Draw two cards.\n• You lose the game.");
        $this->passUntil(Step::Upkeep, 3);
        $this->assertSame([[0], [1], [2]], $this->offered());
        $this->choose(1);
        $this->passUntil(Step::Upkeep, 5);
        $this->assertSame([[0], [2]], $this->offered());
        $this->choose(0);
        $this->assertSame(24, $this->life(0));
        // One is left: there is nothing to choose.
        $this->passUntil(Step::Upkeep, 7);
        $this->settle();
        $this->assertTrue($this->game->players[0]->lost);
    }

    public function testChosenAgainOnlyNextTurn(): void
    {
        $this->made(0, 'Artifact', "Alliance — Whenever another creature you control enters, choose one that hasn't been chosen this turn —\n• You gain 1 life.\n• You gain 10 life.");
        $this->enters('Flying');
        $this->choose(1);
        $this->enters('Flying');
        $this->assertSame(31, $this->life(0), 'The other one.');
        $this->enters('Flying');
        $this->assertSame([31, []], [$this->life(0), $this->game->stack], 'None is left.');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->enters('Flying');
        $this->assertSame([[0], [1]], $this->offered());
    }

    public function testAnyNumberAndNone(): void
    {
        $text = "When CARDNAME enters, choose any number —\n• You gain 1 life.\n• Each opponent loses 2 life.\n• Destroy target artifact.";
        $this->enters($text);
        // Nothing to destroy.
        $this->assertSame([[], [0], [1], [0, 1]], $this->offered());
        $this->choose();
        $this->assertSame([[], [], [20, 20]], [$this->game->stack, $this->game->pendingTriggers, [$this->life(0), $this->life(1)]]);
        $gem = $this->made(1, 'Artifact', '{T}: Add {C}.');
        $this->enters($text);
        $this->assertContains([0, 1, 2], $this->offered());
        PracticeBot::play($this->game, 0);
        $this->settle();
        $this->assertSame([21, 18, GameObject::GRAVEYARD], [$this->life(0), $this->life(1), $this->zone($gem)]);
    }

    public function testUpToAsManyAsThereAre(): void
    {
        $text = "When CARDNAME enters, choose up to X, where X is the number of artifacts you control —\n• You gain 1 life.\n• You gain 10 life.\n• You gain 100 life.";
        $this->enters($text);
        $this->assertSame([20, []], [$this->life(0), $this->game->stack], 'None at all.');
        $this->made(0, 'Artifact');
        $this->made(0, 'Artifact');
        $this->enters($text);
        $this->assertSame([[], [0], [1], [2], [0, 1], [0, 2], [1, 2]], $this->offered());
        $this->choose(0, 2);
        $this->assertSame(121, $this->life(0));
    }

    public function testUpToX(): void
    {
        $this->lands(0, 'Forest', 2);
        $this->enters("When CARDNAME enters, choose up to X —\n• You gain 1 life.\n• You gain 10 life.\n• You gain 100 life.", ['manaCost' => '{X}'], 2);
        $this->assertCount(7, $this->offered());
        $this->choose(1, 2);
        $this->assertSame(130, $this->life(0));
    }

    public function testADifferentPlayerForEachMode(): void
    {
        $text = "At the beginning of combat on your turn, you may choose two. Each mode must target a different player.\n• Target player gains 1 life.\n• Target player draws a card and loses 1 life.\n• Target player gains 10 life.";
        $this->made(0, 'Creature — Dragon', $text);
        $this->passUntil(Step::BeginCombat);
        $this->assertSame([[], [0, 1], [0, 2], [1, 2]], $this->offered());
        $this->choose(1, 2);
        try {
            $this->game->chooseTriggerTargets(0, ['p:0', 'p:0']);
            $this->fail('The same player twice.');
        } catch (GameException) {
            $this->assertSame([], $this->game->stack);
        }
        $this->game->chooseTriggerTargets(0, ['p:0', 'p:1']);
        $this->settle();
        $this->assertSame([19, 30, 1, 0], [$this->life(0), $this->life(1), $this->handOf(0), $this->handOf(1)]);
    }

    public function testThreeModesNeedThreePlayers(): void
    {
        $this->enters("When CARDNAME enters, choose one or more. Each mode must target a different player.\n• Target opponent discards two cards.\n• Target opponent loses 5 life.");
        $this->assertSame([[0], [1]], $this->offered(), 'There is one opponent.');
        $this->choose(1);
        $this->assertSame(15, $this->life(1));
    }

    public function testAtRandomAndWhateverElseItDoes(): void
    {
        $this->enters("When CARDNAME enters, choose one at random —\n• You gain 1 life.\n• You gain 10 life.");
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertContains($this->life(0), [21, 30]);
        $life = $this->life(0);
        $this->enters("When CARDNAME enters, choose one that hasn't been chosen and you lose 2 life —\n• Draw a card.\n• Draw three cards.");
        $this->choose(1);
        $this->assertSame([$life - 2, 3], [$this->life(0), $this->handOf(0)]);
    }

    public function testOnlyWhenItIsPaidFor(): void
    {
        $text = "When CARDNAME enters, you may sacrifice another creature. When you do, choose two —\n• You gain 1 life.\n• Target opponent loses 5 life.\n• You gain 10 life.";
        $this->enters($text);
        $this->assertSame([[], 20], [$this->game->stack, $this->life(0)], 'Nothing to sacrifice.');
        $small = $this->made(0, 'Creature — Elf', '', ['power' => '1', 'toughness' => '1']);
        $this->enters($text);
        $choice = $this->game->choiceAwaiting();
        if ($choice !== null && $choice['type'] === 'optional_cost') {
            $this->game->chooseOptional(0, 'optional_cost', $choice['id'], 'accept');
            $this->settle();
        }
        $this->assertSame([[0, 1], [0, 2], [1, 2]], $this->offered());
        $this->choose(1, 2);
        $this->assertSame([30, 15, GameObject::GRAVEYARD], [$this->life(0), $this->life(1), $this->zone($small)]);
    }

    public function testWhatTheEventIsAbout(): void
    {
        $this->made(0, 'Artifact', "Whenever a creature you control enters, choose one —\n• Put a +1/+1 counter on that creature.\n• Target creature you control gets +5/+0 until end of turn.");
        $scout = $this->enters('Flying');
        $this->choose(0);
        $this->assertSame(3, $this->game->power($this->game->objects[$scout]));
        // Another one than the one that has the ability.
        $lord = $this->enters("When CARDNAME enters, choose up to one —\n• Tap another target creature you control.\n• You gain 1 life.");
        while ($this->game->decision(0) === 'mode') {
            $this->choose(0);
            if ($this->game->decision(0) === 'trigger') {
                $this->fail('There is only one other creature.');
            }
        }
        $this->assertSame([true, false], [$this->game->objects[$scout]->tapped, $this->game->objects[$lord]->tapped]);
    }

    public function testAChapterWithModes(): void
    {
        $this->made(0, 'Enchantment — Saga', "I, II — Choose one —\n• You gain 1 life.\n• You gain 10 life.\nIII — You gain 100 life.", [], GameObject::HAND);
        $this->game->cast(0, $this->game->players[0]->hand[0]);
        $this->settle();
        $this->choose(1);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->choose(0);
        $this->assertSame(31, $this->life(0));
    }

    public function testAsManyAsTheyAreWorth(): void
    {
        $season = $this->made(0, 'Sorcery', "Choose up to five {P} worth of modes. You may choose the same mode more than once.\n{P} — You gain 1 life.\n{P}{P} — Draw a card.\n{P}{P}{P} — Each opponent loses 3 life.", [], GameObject::HAND);
        $ways = $this->game->objects[$season]->definition()->modeChoices();
        $this->assertCount(15, $ways);
        $this->assertNotContains([0, 1, 2], $ways);
        $this->assertNotContains([], $ways);
        $cast = fn (int ...$modes) => $this->game->cast(0, $season, 0, [], ['modes' => $modes]);
        try {
            $cast(2, 2);
            $this->fail('Six is too many.');
        } catch (GameException) {
            $this->assertSame([], $this->game->stack);
        }
        $cast(0, 0, 2);
        $this->settle();
        $this->assertSame([22, 17, 0], [$this->life(0), $this->life(1), $this->handOf(0)]);
    }

    public function testBackUnderTheOthersControl(): void
    {
        $demon = $this->made(0, 'Creature — Demon', "At the beginning of your end step, choose one that hasn't been chosen —\n• You gain 1 life.\n• Exile CARDNAME, then return it to the battlefield under an opponent's control.");
        $this->passUntil(Step::End);
        $this->choose(1);
        $this->assertSame([1, 0], [$this->game->objects[$demon]->controller, $this->game->objects[$demon]->owner]);
        // It is a new object: all can be chosen again, by its new controller.
        $this->passUntil(Step::End, 2);
        $this->assertSame([[0], [1]], $this->offered(1));
    }
}
