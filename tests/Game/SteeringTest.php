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
use MTGPocket\Tutorial\PracticeBot;

/**
 * `You control target player during that player's next turn.`: another person
 * answers whatever that player has to decide; the game itself goes on as ever.
 *
 * @covers \MTGPocket\Game\Steering
 * @covers \MTGPocket\Game\OutcomeText
 */
final class SteeringTest extends CopyTestCase
{
    /** Casts a free sorcery at a player. */
    private function castAt(int $player, string $text): void
    {
        $id = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ["p:{$player}"]);
        $this->settle();
    }

    /** Who decides for both players, one after the other. */
    private function deciders(): array
    {
        return [$this->game->decidesFor(0), $this->game->decidesFor(1)];
    }

    public function testOneTurnIsControlled(): void
    {
        $this->castAt(1, "You control target player during that player's next turn.");
        $this->assertSame([0, 1], $this->deciders(), 'Not before that turn.');
        $this->passUntil(Step::Upkeep, 2);
        $this->restore();
        $this->assertSame([0, 0], $this->deciders());
        [$first, $second] = [$this->game->players[0]->id, $this->game->players[1]->id];
        $this->assertSame([1, 1, null], [$this->game->seatPlayedBy($first), $this->game->seatPlayedBy($second), $this->game->seatPlayedBy('nobody')]);
        $this->game->pass(1);
        $this->assertSame(0, $this->game->seatPlayedBy($first), 'What is asked of themselves comes to them as ever.');
        // What the controlled player has is theirs still.
        $bear = $this->bear(1, zone: GameObject::HAND);
        $this->lands(1, 'Forest', 2);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->cast(1, $bear);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($bear), $this->game->objects[$bear]->controller]);
        $this->passUntil(Step::End, 2);
        $this->assertSame([0, 0], $this->deciders());
        $this->passUntil(Step::Upkeep, 3);
        $this->assertSame([0, 1], $this->deciders());
        $this->passUntil(Step::Upkeep, 4);
        $this->assertSame([0, 1], $this->deciders(), 'Only the next one.');
    }

    /** `After that turn, that player takes an extra turn.` */
    public function testAnExtraTurnFollows(): void
    {
        $this->does("When CARDNAME enters, you gain control of target opponent during that player's next turn. After that turn, that player takes an extra turn.", type: 'Enchantment');
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([0, 0], $this->deciders());
        $this->passUntil(Step::Upkeep, 3);
        $this->assertSame([1, [0, 1]], [$this->game->active, $this->deciders()]);
        $this->passUntil(Step::Upkeep, 4);
        $this->assertSame(0, $this->game->active);
    }

    /** `You control target opponent during their next combat phase.` */
    public function testACombatPhaseIsControlled(): void
    {
        $this->castAt(1, 'You control target opponent during their next combat phase.');
        $attacker = $this->bear(1);
        foreach ([[Step::PrecombatMain, 1], [Step::DeclareAttackers, 0], [Step::PostcombatMain, 1]] as [$step, $by]) {
            $this->passUntil($step, 2);
            $this->restore();
            $this->assertSame([0, $by], $this->deciders());
            if ($step === Step::DeclareAttackers) {
                $this->game->declareAttackers(1, [$attacker]);
                $this->assertSame(0, $this->game->decidesFor(1));
                $this->passUntil(Step::EndCombat, 2);
                $this->assertSame(0, $this->game->decidesFor(1));
            }
        }
        $this->passUntil(Step::DeclareAttackers, 4);
        $this->assertSame(1, $this->game->decidesFor(1));
    }

    /** Whoever controls themselves only takes their turn. */
    public function testOneselfIsNoOther(): void
    {
        $this->castAt(0, "You control target player during that player's next turn.");
        $this->passUntil(Step::Upkeep, 3);
        $this->assertSame([0, 1], $this->deciders());
    }

    /** `Equipped creature has "{15}, Exile CARDNAME: You control target opponent during their next turn. This ability costs {X} less …"` */
    public function testABracelet(): void
    {
        $bracelet = $this->made(0, 'Legendary Artifact — Equipment', "Equipped creature gets +1/+1 and has \"{15}, Exile Band: You control target opponent during their next turn. This ability costs {X} less to activate, where X is this creature's power. Activate only as a sorcery.\"\nEquip {0}", ['name' => 'Band']);
        $bear = $this->bear(0, more: ['power' => '12']);
        $this->game->activate(0, $bracelet, 0, ["o:{$bear}"]);
        $this->settle();
        $this->lands(0, 'Forest', 1);
        $this->rejects(fn () => $this->game->activate(0, $bear, 0, ['p:1']));
        $this->lands(0, 'Forest', 1);
        $this->game->activate(0, $bear, 0, ['p:1']);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($bracelet));
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([0, 0], $this->deciders());
    }

    /** The bot wastes a turn it controls, and lets its own be played. */
    public function testThePracticeBot(): void
    {
        $this->castAt(1, "You control target player during that player's next turn.");
        $bear = $this->bear(1);
        $this->passUntil(Step::Upkeep, 2);
        PracticeBot::play($this->game, 1);
        $this->assertSame([2, Step::Upkeep, 1], [$this->game->turn, $this->game->step, $this->game->priority], 'It has nothing to say this turn.');
        for ($i = 0; $i < 40 && $this->game->turn === 2; $i++) {
            PracticeBot::play($this->game, 0);
            if ($this->game->stage === Game::PLAYING && $this->game->decision(1) !== null) {
                $this->assertNotSame(0, $this->game->decidesFor(1));
            }
        }
        $this->assertSame([3, 20], [$this->game->turn, $this->life(0)]);
        $this->assertFalse($this->game->objects[$bear]->tapped);
    }
}
