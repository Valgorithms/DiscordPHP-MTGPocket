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
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Extra turns, additional phases and steps, and those that are skipped.
 *
 * @covers \MTGPocket\Game\Turns
 * @covers \MTGPocket\Game\TurnText
 */
final class TurnsTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function does(string $text, array $targets = []): void
    {
        $id = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $id, 0, $targets);
        $this->settle();
    }

    /** Passes on to the next step, with no attacks and no blocks. */
    private function pass(): void
    {
        $was = [$this->game->turn, $this->game->step, $n = count($this->game->log)];
        for ($i = 0; $i < 12 && [$this->game->turn, $this->game->step] === [$was[0], $was[1]]; $i++) {
            $seat = $this->game->waitingOn()[0];
            match ($this->game->decision($seat)) {
                'attack' => $this->game->declareAttackers($seat, []),
                'block' => $this->game->declareBlockers($seat, []),
                'discard' => $this->game->discard($seat, array_slice($this->game->players[$seat]->hand, 0, count($this->game->players[$seat]->hand) - 7)),
                default => $this->game->pass($seat),
            };
        }
    }

    /** The steps from this one on, up to the end of a turn, in short; those nobody stops in are left out. */
    private function steps(): string
    {
        $all = [];
        for ($turn = $this->game->turn; $this->game->turn === $turn && count($all) < 40;) {
            $all[] = $this->game->step->value;
            $this->pass();
        }

        return implode(' ', $all);
    }

    /** Whose turns come next. */
    private function turns(int $n): array
    {
        $seats = [];
        for ($i = 0; $i < $n; $i++) {
            $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
            $seats[] = $this->game->active;
        }

        return $seats;
    }

    public function testNoneAdded(): void
    {
        $this->assertSame('main1 combat end_combat main2 end', $this->steps());
        $this->assertSame([0, 1, 0], $this->turns(3));
    }

    public function testACombatAndAMainPhaseAfterThisOne(): void
    {
        $this->does('After this main phase, there is an additional combat phase followed by an additional main phase.');
        $this->assertSame('main1 combat end_combat main2 combat end_combat main2 end', $this->steps());
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame('main1 combat end_combat main2 end', $this->steps(), 'Only that turn.');
    }

    public function testTheLastAddedComesFirst(): void
    {
        // Whoever starts draws nothing in their first turn.
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->does('After this phase, there is an additional beginning phase.');
        $this->does('There is an additional combat phase after this phase.');
        $hand = count($this->game->players[0]->hand);
        $this->game = Game::fromArray($this->saved());
        $this->assertSame('main1 combat end_combat upkeep draw combat end_combat main2 end', $this->steps());
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
    }

    public function testAfterTheSecondMainPhase(): void
    {
        $this->does("After the second main phase this turn, there's an additional combat phase followed by an additional main phase.");
        $this->assertSame('main1 combat end_combat main2 combat end_combat main2 end', $this->steps());
    }

    public function testAttackingAgain(): void
    {
        $attacker = $this->made(0, 'Creature — Angel', "Haste\nWhenever CARDNAME attacks for the first time each turn, untap all creatures you control. After this phase, there is an additional combat phase.", ['power' => '3', 'toughness' => '3']);
        $other = $this->made(0, 'Enchantment', "Whenever a creature you control attacks, if it's the first combat phase of the turn, you gain 1 life.");
        for ($combat = 1; $combat <= 2; $combat++) {
            for ($i = 0; $i < 10 && $this->game->decision(0) !== 'attack'; $i++) {
                $this->pass();
            }
            $this->game->declareAttackers(0, [$attacker]);
            if ($combat === 1) {
                $this->game = Game::fromArray($this->saved());
            }
            $this->settle();
            $this->pass();
        }
        $this->passUntil(Step::End);
        $this->assertSame([21, 14], [$this->life(0), $this->life(1)]);
        $this->assertTrue($this->game->objects[$attacker]->tapped, 'Untapped only for the first.');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($other));
    }

    public function testAtTheBeginningOfThatCombat(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $this->game->objects[$bear]->tapped = true;
        $this->does("There's an additional combat phase after this phase. At the beginning of that combat, untap all creatures you control.");
        $this->assertTrue($this->game->objects[$bear]->tapped);
        $this->pass();
        $this->settle();
        $this->assertFalse($this->game->objects[$bear]->tapped);
    }

    public function testMainPhases(): void
    {
        $this->made(0, 'Enchantment', "At the beginning of each of your postcombat main phases, you gain 1 life.\nAt the beginning of your second main phase, each opponent loses 1 life.\nAt the beginning of your first main phase, draw a card.");
        $this->does('After this main phase, there is an additional combat phase followed by an additional main phase.');
        $cards = count($this->game->players[0]->hand);
        $this->passUntil(Step::End);
        $this->assertSame([22, 19, $cards], [$this->life(0), $this->life(1), count($this->game->players[0]->hand)]);
    }

    public function testTheirExtraTurns(): void
    {
        $this->does('Target player takes an extra turn after this one.', ['p:1']);
        $this->game = Game::fromArray($this->saved());
        $this->assertSame([1, 1, 0, 1], $this->turns(4), 'Their turn still comes after it.');
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->does('Take an extra turn after this one.');
        $this->does('Target player takes two extra turns after this one.', ['p:1']);
        $this->assertSame([1, 1, 0, 1, 0], $this->turns(5), 'The last one made comes first.');
    }

    public function testATurnThatIsSkipped(): void
    {
        $this->does('You skip your next turn.');
        $this->assertSame([1, 1, 0, 1], $this->turns(4));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->does('Target opponent skips their next two turns.', ['p:1']);
        $this->game = Game::fromArray($this->saved());
        $this->assertSame([0, 0, 1], $this->turns(3));
    }

    public function testStepsAndPhasesThatAreSkipped(): void
    {
        $bear = $this->made(1, 'Creature — Bear');
        $this->game->objects[$bear]->tapped = true;
        $this->does('Each opponent skips their next untap step.');
        $this->does('Target opponent skips their next combat phase.', ['p:1']);
        $this->does('Target player skips their next draw step.', ['p:1']);
        $cards = count($this->game->players[1]->hand);
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame([1, $cards, true], [$this->game->active, count($this->game->players[1]->hand), $this->game->objects[$bear]->tapped]);
        $this->assertSame('main1 main2 end', $this->steps());
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame([1, $cards + 1, false], [$this->game->active, count($this->game->players[1]->hand), $this->game->objects[$bear]->tapped]);
        $this->assertStringStartsWith('main1 combat', $this->steps());
    }

    public function testNotDuringExtraTurns(): void
    {
        $id = $this->made(0, 'Creature — Sphinx', "Haste\nCARDNAME can't attack during extra turns.");
        $this->passUntil(Step::DeclareAttackers);
        $this->assertSame('attack', $this->game->decision(0));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->does('Take an extra turn after this one.');
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->assertSame(0, $this->game->active);
        $this->assertStringNotContainsString('attackers', $this->steps());
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($id));
    }

    public function testMoreUpkeeps(): void
    {
        $haze = $this->made(0, 'Enchantment — Aura', "Enchant player\nAt the beginning of enchanted player's first upkeep each turn, that player gets an additional upkeep step after this step.");
        $this->game->objects[$haze]->enchantedPlayer = 0;
        $this->made(0, 'Enchantment', 'At the beginning of your upkeep, you gain 1 life.');
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertSame([22, 0], [$this->life(0), $this->game->active]);
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadStaysUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Enchantment', 'text' => $text, 'manaCost' => '{1}']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'who may attack then' => ['Whenever CARDNAME attacks, there is an additional combat phase after this phase. Only creatures with flying can attack during that combat phase.'],
            'instead of a turn' => ['If a player would begin an extra turn, that player takes a nap instead.'],
            'after what' => ['Whenever CARDNAME attacks, there is an additional combat phase.'],
            'as many as' => ['Whenever CARDNAME deals combat damage to a player, you get that many additional upkeep steps after the next phase.'],
        ];
    }
}
