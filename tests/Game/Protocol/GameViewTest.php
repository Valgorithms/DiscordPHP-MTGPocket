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

namespace MTGPocket\Tests\Game\Protocol;

use MTGPocket\Cards\TokenPictures;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Protocol\GameView;
use MTGPocket\Game\Tokens;
use PHPUnit\Framework\TestCase;

final class GameViewTest extends TestCase
{
    private static function card(string $name, string $type, ?string $cost = null, string $text = '', ?string $power = null, ?string $toughness = null, string $scryfallId = '11111111-1111-1111-1111-111111111111'): array
    {
        return array_filter([
            'uuid' => 'uuid-'.strtolower(str_replace(' ', '-', $name)),
            'scryfallId' => $scryfallId,
            'name' => $name,
            'type' => $type,
            'manaCost' => $cost,
            'text' => $text,
            'power' => $power,
            'toughness' => $toughness,
        ], static fn (mixed $v) => $v !== null);
    }

    private static function startGame(): Game
    {
        $mountain = self::card('Mountain', 'Basic Land — Mountain', null, '{T}: Add {R}.', scryfallId: 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa');
        $bolt = self::card('Lightning Bolt', 'Instant', '{R}', 'Lightning Bolt deals 3 damage to any target.', scryfallId: 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb');
        $bear = self::card('Grizzly Bears', 'Creature — Bear', '{1}{G}', '', '2', '2', scryfallId: 'cccccccc-cccc-cccc-cccc-cccccccccccc');

        $deck = array_merge(array_fill(0, 20, $mountain), array_fill(0, 20, $bolt));
        $side = [$bear];

        $game = Game::start('match-1', [
            ['id' => 'p0', 'name' => 'Alice', 'cards' => $deck, 'side' => $side],
            ['id' => 'p1', 'name' => 'Bob', 'cards' => $deck, 'side' => $side],
        ], 'deadbeef01');
        $game->keep(0);
        $game->keep(1);

        return $game;
    }

    public function testRedactsOpponentHandLibraryOutsideAndSeedUntilGameOver(): void
    {
        $game = self::startGame();

        $view0 = GameView::forSeat($game, 0, 'match-1');
        $view1 = GameView::forSeat($game, 1, 'match-1');
        $spectator = GameView::forSeat($game, null, 'match-1');

        $this->assertSame(GameView::PROTOCOL_VERSION, $view0['protocolVersion']);
        $this->assertSame('match-1', $view0['matchId']);
        $this->assertArrayNotHasKey('seed', $view0);
        $this->assertArrayNotHasKey('seed', $spectator);

        // Seat 0 sees own hand & outside, NOT seat 1's.
        $this->assertArrayHasKey('hand', $view0['players'][0]);
        $this->assertArrayHasKey('outside', $view0['players'][0]);
        $this->assertArrayNotHasKey('hand', $view0['players'][1]);
        $this->assertArrayNotHasKey('outside', $view0['players'][1]);
        $this->assertArrayNotHasKey('library', $view0['players'][0]);
        $this->assertArrayNotHasKey('library', $view0['players'][1]);
        $this->assertGreaterThan(0, $view0['players'][1]['counts']['hand']);
        $this->assertGreaterThan(0, $view0['players'][1]['counts']['library']);

        // Seat 1 sees own hand & outside, NOT seat 0's.
        $this->assertArrayNotHasKey('hand', $view1['players'][0]);
        $this->assertArrayHasKey('hand', $view1['players'][1]);
        $this->assertArrayHasKey('outside', $view1['players'][1]);

        // Spectator sees neither hand, neither outside, and no legalActions.
        $this->assertArrayNotHasKey('hand', $spectator['players'][0]);
        $this->assertArrayNotHasKey('hand', $spectator['players'][1]);
        $this->assertArrayNotHasKey('outside', $spectator['players'][0]);
        $this->assertFalse($spectator['legalActions']['canPass']);
        $this->assertSame([], $spectator['legalActions']['plays']);

        // Once the game is over, seed is revealed for replay.
        $game->concede(1);
        $overView = GameView::forSeat($game, null, 'match-1');
        $this->assertSame(Game::OVER, $overView['stage']);
        $this->assertSame(0, $overView['winner']);
        $this->assertSame('deadbeef01', $overView['seed']);
    }

    public function testRedactsFaceDownPermanentAndRespectsSeenBy(): void
    {
        $game = self::startGame();
        $morph = $game->addCard(
            0,
            self::card('Willbender', 'Creature — Human Wizard', '{1}{U}', 'Morph {1}{U}', '1', '2', scryfallId: 'dddddddd-dddd-dddd-dddd-dddddddddddd'),
            GameObject::BATTLEFIELD,
        );
        $morph->hide('morph');

        $view0 = GameView::forSeat($game, 0);
        $view1 = GameView::forSeat($game, 1);
        $spectator = GameView::forSeat($game, null);

        $perm0 = $view0['battlefield'][0];
        $perm1 = $view1['battlefield'][0];
        $permS = $spectator['battlefield'][0];

        // Controller sees cardKey/scryfallId/name; opponent & spectator see redacted face-down 2/2.
        $this->assertSame('uuid-willbender', $perm0['cardKey']);
        $this->assertSame('dddddddd-dddd-dddd-dddd-dddddddddddd', $perm0['scryfallId']);
        $this->assertTrue($perm0['faceDown']);

        $this->assertNull($perm1['cardKey']);
        $this->assertNull($perm1['scryfallId']);
        $this->assertSame('Face-down permanent', $perm1['name']);
        $this->assertSame(2, $perm1['power']);
        $this->assertSame(2, $perm1['toughness']);

        $this->assertNull($permS['cardKey']);
        $this->assertSame('Face-down permanent', $permS['name']);

        // Once seat 1 has looked at it, seat 1 can see it; spectator still cannot.
        $morph->seenBy[] = 1;
        $view1After = GameView::forSeat($game, 1);
        $specAfter = GameView::forSeat($game, null);
        $this->assertSame('uuid-willbender', $view1After['battlefield'][0]['cardKey']);
        $this->assertNull($specAfter['battlefield'][0]['cardKey']);
    }

    public function testRedactsPendingChoiceForOpponentAndNeverExposesResume(): void
    {
        $game = self::startGame();
        $game->pendingChoice = [
            'type' => 'optional_death_draw',
            'id' => 7,
            'seat' => 0,
            'object' => 1,
            'incarnation' => 0,
            'label' => 'Solemn Simulacrum',
            'options' => ['accept', 'decline'],
            'resume' => ['item' => ['object' => 1], 'steps' => [], 'self' => null, 'followed' => []],
        ];

        $view0 = GameView::forSeat($game, 0);
        $view1 = GameView::forSeat($game, 1);
        $spec = GameView::forSeat($game, null);

        $this->assertSame('optional_death_draw', $view0['pendingChoice']['type']);
        $this->assertSame(7, $view0['pendingChoice']['id']);
        $this->assertArrayHasKey('prompt', $view0['pendingChoice']);
        $this->assertArrayNotHasKey('resume', $view0['pendingChoice']);

        $this->assertSame(['type' => 'optional_death_draw', 'seat' => 0], $view1['pendingChoice']);
        $this->assertSame(['type' => 'optional_death_draw', 'seat' => 0], $spec['pendingChoice']);
    }

    public function testBattlefieldUsesCardKeyAndScryfallIdWithoutRawCardBlob(): void
    {
        $game = self::startGame();
        $bear = $game->addCard(
            0,
            self::card('Grizzly Bears', 'Creature — Bear', '{1}{G}', 'Trample', '2', '2', scryfallId: 'eeeeeeee-eeee-eeee-eeee-eeeeeeeeeeee'),
            GameObject::BATTLEFIELD,
        );
        $bear->addCounters('+1/+1', 1);

        $view = GameView::forSeat($game, 0);
        $perm = $view['battlefield'][0];

        $this->assertSame('uuid-grizzly-bears', $perm['cardKey']);
        $this->assertSame('eeeeeeee-eeee-eeee-eeee-eeeeeeeeeeee', $perm['scryfallId']);
        $this->assertSame(3, $perm['power']);
        $this->assertSame(3, $perm['toughness']);
        $this->assertContains('trample', $perm['keywords']);
        $this->assertSame(['+1/+1' => 1], $perm['counters']);
        $this->assertArrayNotHasKey('card', $perm);
    }

    public function testATokenHasAPictureAndSaysWhatChangedIt(): void
    {
        $game = self::startGame();
        $token = $game->addCard(0, ['token' => true] + Tokens::creature(['Goblin'], ['R'], '1', '1'), GameObject::BATTLEFIELD);
        $token->addCounters('+1/+1', 2);
        $token->addCounters('stun', 1);
        $token->tapped = $token->frozen = true;
        $bear = $game->addCard(0, self::card('Grizzly Bears', 'Creature — Bear', '{1}{G}', '', '2', '2', scryfallId: 'cccccccc-cccc-cccc-cccc-cccccccccccc'), GameObject::BATTLEFIELD);

        $seen = array_column(GameView::forSeat($game, 1)['battlefield'], null, 'id');

        $this->assertTrue($seen[$token->id]['token']);
        $this->assertSame(TokenPictures::idFor(Tokens::creature(['Goblin'], ['R'], '1', '1')), $seen[$token->id]['scryfallId']);
        $this->assertNotNull($seen[$token->id]['scryfallId']);
        $this->assertSame([3, 3, 1, 1], [$seen[$token->id]['power'], $seen[$token->id]['toughness'], $seen[$token->id]['printedPower'], $seen[$token->id]['printedToughness']]);
        $this->assertSame(['+1/+1' => 2, 'stun' => 1], $seen[$token->id]['counters']);
        $this->assertTrue($seen[$token->id]['frozen']);
        $this->assertFalse($seen[$bear->id]['token']);
        $this->assertFalse($seen[$bear->id]['frozen']);
    }
}
