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

namespace MTGPocket\Tests\Game\Seats;

use MTGPocket\Game\Game;
use MTGPocket\Game\Seats\SeatOrder;
use PHPUnit\Framework\TestCase;

final class SeatOrderTest extends TestCase
{
    public function testFourPlayerCommanderPodOrderAndApnap(): void
    {
        $order = new SeatOrder([0, 1, 2, 3]);

        $this->assertSame(4, $order->seatCount());
        $this->assertSame([0, 1, 2, 3], $order->activeSeats());
        $this->assertSame(1, $order->nextActiveSeat(0));
        $this->assertSame(0, $order->nextActiveSeat(3));
        $this->assertSame([2, 3, 0, 1], $order->apnapOrder(2));
        $this->assertSame([3, 0, 1], $order->opponentsOf(2));
        $this->assertSame([3, 0, 1], $order->attackableDefenders(2));
    }

    public function testEliminationSkipsLostSeatsInTurnAndApnapOrder(): void
    {
        $order = (new SeatOrder([0, 1, 2, 3]))->withEliminated(1);

        $this->assertSame(4, $order->seatCount());
        $this->assertSame([0, 2, 3], $order->activeSeats());
        $this->assertSame(2, $order->nextActiveSeat(0));
        $this->assertSame([0, 2, 3], $order->apnapOrder(0));
        $this->assertSame([3, 0], $order->opponentsOf(2));
        $this->assertSame([3, 0], $order->attackableDefenders(2));
    }

    public function testPlayerTargetParsingAndFormattingSupportsNSeats(): void
    {
        $order = new SeatOrder([0, 1, 2, 3]);

        $this->assertSame(0, $order->parsePlayerTarget('p:0'));
        $this->assertSame(3, $order->parsePlayerTarget('p:3'));
        $this->assertNull($order->parsePlayerTarget('p:4'));
        $this->assertNull($order->parsePlayerTarget('p:-1'));
        $this->assertNull($order->parsePlayerTarget('o:1:0'));

        $this->assertSame('p:2', $order->formatPlayerTarget(2));
    }

    public function testBuildsFromLiveGameInstance(): void
    {
        $mountain = ['uuid' => 'm', 'name' => 'Mountain', 'type' => 'Basic Land — Mountain', 'text' => '{T}: Add {R}.'];
        $deck = array_fill(0, 40, $mountain);
        $game = Game::start('seat-test', [
            ['id' => 'p0', 'name' => 'Alice', 'cards' => $deck],
            ['id' => 'p1', 'name' => 'Bob', 'cards' => $deck],
        ], 'seed-seat');

        $order = SeatOrder::fromGame($game);
        $this->assertSame(2, $order->seatCount());
        $this->assertSame([1], $order->opponentsOf(0));

        $game->concede(1);
        $after = SeatOrder::fromGame($game);
        $this->assertSame([0], $after->activeSeats());
        $this->assertSame([], $after->opponentsOf(0));
    }
}
