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

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Game\TextParser;

/**
 * Poison counters, and what makes a player win, lose or not lose the game.
 *
 * @covers \MTGPocket\Game\OutcomeText
 */
final class OutcomeTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** @param string[] $targets */
    private function casts(string $text, array $targets = [], string $type = 'Instant', int $seat = 0): int
    {
        $spell = $this->made($seat, $type, $text, [], GameObject::HAND);
        $this->game->cast($seat, $spell, 0, $targets);
        $this->settle();

        return $spell;
    }

    /** @return int[] */
    private function poison(): array
    {
        return array_map(fn ($player) => $player->poison, $this->game->players);
    }

    private function upkeep(int $turns = 2): void
    {
        $this->passUntil(Step::Upkeep, $this->game->turn + $turns);
        $this->settle();
    }

    /** @param int[] $attackers */
    private function attack(array $attackers, array $blocks = []): void
    {
        foreach ($this->game->objects as $object) {
            $object->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $attackers);
        $this->settle();
        if ($blocks !== []) {
            $this->passUntil(Step::DeclareBlockers);
            $this->game->declareBlockers(1, $blocks);
            $this->settle();
        }
        $this->passUntil(Step::PostcombatMain);
    }

    /**
     * @dataProvider poisoned
     *
     * @param string[] $targets
     * @param int[]    $poison
     */
    public function testPlayersGetPoisonCounters(string $text, array $targets, array $poison): void
    {
        $this->casts($text, $targets);
        $this->assertSame($poison, $this->poison());
        $this->assertSame([20, 20], [$this->life(0), $this->life(1)]);
    }

    public static function poisoned(): array
    {
        return [
            'an opponent' => ['Each opponent gets a poison counter.', [], [0, 1]],
            'each player' => ['Each player gets two poison counters.', [], [2, 2]],
            'you' => ['You get three poison counters.', [], [3, 0]],
            'a target' => ['Target player gets a poison counter.', ['p:0'], [1, 0]],
        ];
    }

    public function testATargetDrawsLosesLifeAndIsPoisonedInOrder(): void
    {
        $hand = count($this->game->players[1]->hand);
        $this->casts('Target player draws three cards, loses 3 life, and gets three poison counters.', ['p:1']);
        $this->assertCount($hand + 3, $this->game->players[1]->hand);
        $this->assertSame([17, [0, 3]], [$this->life(1), $this->poison()]);
    }

    public function testTheControllerOfADestroyedCreatureIsPoisoned(): void
    {
        $bird = $this->made(1, 'Creature — Bird', 'Flying');
        $this->casts('Destroy target creature with flying. Its controller gets a poison counter.', ["o:{$bird}"]);
        $this->assertSame([GameObject::GRAVEYARD, [0, 1]], [$this->zone($bird), $this->poison()]);
    }

    public function testTheTenthPoisonCounterLosesTheGame(): void
    {
        $this->game->players[1]->poison = 9;
        $this->casts('Each opponent gets a poison counter.');
        $this->assertSame([Game::OVER, 0], [$this->game->stage, $this->game->winner]);
    }

    public function testACreatureThatIsNotBlockedPoisons(): void
    {
        [$snake, $wall] = [$this->made(0, 'Creature — Snake', "Whenever this creature attacks and isn't blocked, defending player gets a poison counter."), $this->made(1, 'Creature — Wall', '', ['power' => '0', 'toughness' => '9'])];
        $this->attack([$snake]);
        $this->assertSame([0, 1], $this->poison());
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->attack([$snake], [$wall => $snake]);
        $this->assertSame([0, 1], $this->poison());
    }

    public function testThePlayerACreatureDamagesIsPoisoned(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control with deathtouch deals combat damage to a player, that player gets two poison counters.');
        $this->attack([$this->made(0, 'Creature — Snake', 'Deathtouch'), $this->made(0, 'Creature — Bear')]);
        $this->assertSame([0, 2], $this->poison());
    }

    public function testCorruptedAsksForThreePoisonCounters(): void
    {
        $text = 'Each opponent who has three or more poison counters loses 3 life.';
        $this->casts($text);
        $this->assertSame(20, $this->life(1));
        $this->game->players[1]->poison = 3;
        $this->casts($text);
        $this->assertSame([20, 17], [$this->life(0), $this->life(1)]);
    }

    public function testABonusForEachPoisonCounter(): void
    {
        $fiend = $this->made(0, 'Creature — Horror', 'This creature gets +1/+1 for each poison counter your opponents have.');
        $this->game->players[0]->poison = 5;
        $this->assertSame(2, $this->game->power($this->game->objects[$fiend]));
        $this->game->players[1]->poison = 3;
        $this->assertSame(5, $this->game->power($this->game->objects[$fiend]));
    }

    public function testToxicCreaturesAreThoseWithAnyToxic(): void
    {
        $this->made(0, 'Enchantment', 'Creatures you control with toxic have lifelink.');
        [$mite, $bear] = [$this->made(0, 'Creature — Mite', 'Toxic 2'), $this->made(0, 'Creature — Bear')];
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$mite], 'lifelink'));
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$bear], 'lifelink'));
    }

    /**
     * @dataProvider wins
     *
     * @param \Closure(self): void $ready What makes it true.
     */
    public function testAPlayerWinsAtTheirUpkeepOnlyWhenItIsSo(string $text, \Closure $ready): void
    {
        $this->made(0, 'Enchantment', $text);
        $this->upkeep();
        $this->assertSame(Game::PLAYING, $this->game->stage);
        $ready($this);
        $this->upkeep();
        $this->assertSame([Game::OVER, 0], [$this->game->stage, $this->game->winner]);
    }

    public static function wins(): array
    {
        return [
            'life' => ['At the beginning of your upkeep, if you have 40 or more life, you win the game.', fn (self $test) => $test->game->players[0]->life = 40],
            'creature cards in the graveyard' => ['At the beginning of your upkeep, if three or more creature cards are in your graveyard, you win the game.', function (self $test): void {
                foreach (range(1, 3) as $_) {
                    $test->made(0, 'Creature — Bear', '', [], GameObject::GRAVEYARD);
                }
            }],
            'different names' => ['At the beginning of your upkeep, if you control two or more Demons with different names, you win the game.', function (self $test): void {
                $test->made(0, 'Creature — Demon');
                $test->made(0, 'Creature — Demon');
            }],
        ];
    }

    public function testDemonsWithOneNameAreNotOfDifferentNames(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of your upkeep, if you control two or more Demons with different names, you win the game.');
        foreach ([1, 2] as $_) {
            $this->made(0, 'Creature — Demon', '', ['name' => 'The Same Demon']);
        }
        $this->upkeep();
        $this->assertSame(Game::PLAYING, $this->game->stage);
    }

    public function testCountersWinTheGameAsTheLastIsPut(): void
    {
        $reactor = $this->made(0, 'Artifact', 'When this artifact has three or more charge counters on it, you win the game.');
        $put = 'Put a charge counter on target artifact.';
        $this->casts($put, ["o:{$reactor}"]);
        $this->casts($put, ["o:{$reactor}"]);
        $this->assertSame(Game::PLAYING, $this->game->stage);
        $this->casts($put, ["o:{$reactor}"]);
        $this->assertSame([Game::OVER, 0], [$this->game->stage, $this->game->winner]);
    }

    public function testATargetPlayerLosesTheGame(): void
    {
        $this->casts('Target player loses the game.', ['p:0']);
        $this->assertSame([Game::OVER, 1], [$this->game->stage, $this->game->winner]);
    }

    public function testNobodyWinsAgainstOneWhoCantLose(): void
    {
        $angel = $this->made(1, 'Creature — Angel', "You can't lose the game and your opponents can't win the game.");
        $this->casts('You win the game.');
        $this->game->players[1]->life = -3;
        $this->game->players[1]->poison = 10;
        $this->casts('You gain 1 life.');
        $this->assertSame(Game::PLAYING, $this->game->stage);
        $this->casts('Destroy target creature.', ["o:{$angel}"]);
        $this->assertSame([Game::OVER, 0], [$this->game->stage, $this->game->winner]);
    }

    public function testDrawingFromAnEmptyLibraryIsForgottenByOneWhoCouldNotLoseThen(): void
    {
        $angel = $this->made(0, 'Creature — Angel', "You can't lose the game and your opponents can't win the game.");
        $this->game->players[0]->library = [];
        $this->casts('Draw a card.');
        $this->casts('Destroy target creature.', ["o:{$angel}"]);
        $this->assertSame(Game::PLAYING, $this->game->stage);
        $this->casts('Draw a card.');
        $this->assertSame([Game::OVER, 1], [$this->game->stage, $this->game->winner]);
    }

    public function testAnOpponentWhoCantLoseIsKeptAlive(): void
    {
        $this->made(0, 'Creature — Demon', "You can't win the game and your opponents can't lose the game.");
        $this->game->players[1]->life = 0;
        $this->casts('You gain 1 life.');
        $this->assertSame(Game::PLAYING, $this->game->stage);
        $this->game->players[0]->life = 0;
        $this->game->cast(0, $this->made(0, 'Instant', 'Draw a card.', [], GameObject::HAND));
        $this->assertSame([Game::OVER, 1], [$this->game->stage, $this->game->winner]);
    }

    public function testOneWhoCantLoseCanStillConcede(): void
    {
        $this->made(0, 'Creature — Angel', "You can't lose the game and your opponents can't win the game.");
        $this->game->concede(0);
        $this->assertSame([Game::OVER, 1], [$this->game->stage, $this->game->winner]);
    }

    public function testTheConditionIsAskedOnceForAllItSays(): void
    {
        $ring = $this->made(0, 'Artifact', 'At the beginning of your upkeep, put a night counter on this artifact. Then if it has two or more night counters on it, remove all of them and you gain 5 life.');
        $this->upkeep();
        $this->assertSame([20, 1], [$this->life(0), $this->game->objects[$ring]->counter('night')]);
        $this->upkeep();
        $this->assertSame([25, 0], [$this->life(0), $this->game->objects[$ring]->counter('night')]);
    }

    public function testAnAuraIsSacrificedWhenItsCreatureHasEnoughCounters(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $ordeal = $this->casts("Enchant creature\nWhenever enchanted creature attacks, put a +1/+1 counter on it. Then if it has two or more +1/+1 counters on it, sacrifice this Aura.\nWhen you sacrifice this Aura, you gain 10 life.", ["o:{$bear}"], 'Enchantment — Aura');
        $this->attack([$bear]);
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($ordeal), $this->game->objects[$bear]->counter('+1/+1')]);
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->attack([$bear]);
        $this->assertSame([GameObject::GRAVEYARD, 2, 30], [$this->zone($ordeal), $this->game->objects[$bear]->counter('+1/+1'), $this->life(0)]);
    }

    public function testTextsShownToPlayersKeepTheirWords(): void
    {
        $text = 'Whenever this creature deals damage to a player, that player gets a poison counter.';
        $snake = $this->made(0, 'Creature — Snake', $text);
        $this->assertSame(str_replace('this creature', 'CARDNAME', $text), $this->game->objects[$snake]->definition()->triggered[0]['text']);
        $this->assertNull(TextParser::effects('Each opponent gets a rad counter.'));
    }
}
