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
 * What players can't cast, play or activate, for how long and from where.
 *
 * @covers \MTGPocket\Game\CastText
 * @covers \MTGPocket\Game\CastLimits
 */
final class CastTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a free card, and resolves everything. */
    private function casts(string $type, string $text = '', array $targets = [], int $seat = 0, array $more = []): int
    {
        $id = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->resolves();

        return $id;
    }

    private function uses(int $id, int $index = 0, array $targets = []): void
    {
        $seat = $this->game->objects[$id]->controller;
        $this->game->priority = $seat;
        $this->game->activate($seat, $id, $index, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->resolves();
    }

    private function resolves(): void
    {
        for ($i = 0; $i < 12 && $this->game->stack !== [] && $this->game->choiceAwaiting() === null; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->restore();
    }

    /** Whether a player may cast a new free card of this type now. */
    private function mayCast(int $seat, string $type = 'Instant', array $more = [], string $zone = GameObject::HAND): bool
    {
        $id = $this->made($seat, $type, '', $more, $zone);
        $this->game->priority = $seat;

        return $this->game->canCast($seat, $id, $zone === GameObject::GRAVEYARD ? 'fb' : '');
    }

    /** @dataProvider wordings */
    public function testWordingsAreReadWhole(string $type, string $text, string $has): void
    {
        $card = new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']);
        $this->assertSame([], $card->unsupported, $text);
        $this->assertStringContainsString($has, str_replace('\\', '', (string) json_encode([$card->keywords, $card->anthem, $card->effects, $card->triggered, $card->activated], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $text);
    }

    public static function wordings(): array
    {
        return [
            ['Creature', "Noncreature spells with mana value 4 or greater can't be cast.", '"who":"all","deed":"cast","what":"{not:creature&mv_ge_4}"'],
            ['Creature', "Noncreature spells with {X} in their mana costs can't be cast.", 'x_cost'],
            ['Creature', "Your opponents can't cast spells of the chosen color.", '{hued_is_chosen}'],
            ['Creature', "Your opponents can't cast spells with even mana values.", '{even}'],
            ['Creature', "During your turn, your opponents can't cast spells or activate abilities of artifacts, creatures, or enchantments.", '"when":"your turn"'],
            ['Artifact', "Creature cards in graveyards and libraries can't enter the battlefield.", '"deed":"enter"'],
            ['Creature', "You can't cast this spell unless an opponent lost life this turn.", '"unless":"opponent_lost"'],
            ['Creature', "When this creature enters, return target creature an opponent controls to its owner's hand. That creature's owner can't cast spells with the same name as that creature until your next turn.", 'called_is_#target,named'],
            ['Instant', "Your opponents can't cast spells or activate planeswalkers' loyalty abilities this turn.", '"loyalty":true'],
            ['Sorcery', "Each opponent can't cast instant or sorcery spells during that player's next turn.", '"lasts":"their next turn"'],
        ];
    }

    public function testWhatIsNotUnderstoodIsLeftUnread(): void
    {
        foreach (["You can't cast this spell during your first, second, or third turns of the game.", "Players can't cast spells that rhyme.", "Your opponents can't cast or sing spells."] as $text) {
            $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Creature', 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']))->unsupported, $text);
        }
    }

    public function testKindsOfSpells(): void
    {
        $this->made(0, 'Enchantment', "Your opponents can't cast noncreature spells.");
        $this->assertTrue($this->mayCast(0));
        $this->assertFalse($this->mayCast(1));
        $this->assertTrue($this->mayCast(1, 'Creature', ['text' => 'Flash']));
    }

    public function testOneSpellEachTurn(): void
    {
        $this->made(1, 'Enchantment', "Each player can't cast more than one noncreature spell each turn.");
        $this->casts('Creature');
        $this->assertTrue($this->mayCast(0));
        $this->casts('Instant', 'You gain 1 life.');
        $this->assertFalse($this->mayCast(0));
        $this->assertTrue($this->mayCast(0, 'Creature'));
        $this->assertTrue($this->mayCast(1), 'Each player has their own.');
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertTrue($this->mayCast(0));
    }

    public function testDuringYourTurnOnly(): void
    {
        $this->made(0, 'Creature', "During your turn, your opponents can't cast spells or activate abilities of artifacts.");
        $tool = $this->made(1, 'Artifact', '{0}: You gain 1 life.');
        $charm = $this->made(1, 'Enchantment', '{0}: You gain 1 life.');
        $this->assertFalse($this->mayCast(1));
        $this->assertSame([false, true], [$this->game->canActivate(1, $tool, 0), $this->game->canActivate(1, $charm, 0)]);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertTrue($this->mayCast(1));
        $this->assertTrue($this->game->canActivate(1, $tool, 0));
    }

    public function testOnlyInCombat(): void
    {
        $this->made(1, 'Creature', "Players can't cast spells during combat.");
        $this->assertTrue($this->mayCast(0));
        $this->passUntil(Step::BeginCombat);
        $this->assertFalse($this->mayCast(0));
    }

    public function testForTheRestOfTheTurn(): void
    {
        $this->casts('Instant', "Target player can't cast spells this turn.", ['p:1']);
        $this->assertSame([true, false], [$this->mayCast(0), $this->mayCast(1)]);
        $this->restore();
        $this->assertFalse($this->mayCast(1));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertTrue($this->mayCast(1));
        $this->assertSame([], $this->game->bans);
    }

    public function testUntilYourNextTurn(): void
    {
        $this->casts('Sorcery', "Until your next turn, your opponents can't cast noncreature spells.");
        $this->assertFalse($this->mayCast(1));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertFalse($this->mayCast(1));
        $this->assertTrue($this->mayCast(1, 'Creature'));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertTrue($this->mayCast(1));
    }

    /** Not before that turn begins, and no longer once it is over. */
    public function testDuringThatPlayersNextTurn(): void
    {
        $this->casts('Sorcery', "Each opponent can't cast instant or sorcery spells during that player's next turn.");
        $this->assertTrue($this->mayCast(1));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertFalse($this->mayCast(1));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertTrue($this->mayCast(1));
    }

    public function testLandsCannotBePlayed(): void
    {
        $land = $this->hand(0, 'Swamp');
        $this->game->priority = 0;
        $this->assertTrue($this->game->canPlayLand(0, $land));
        $this->made(0, 'Artifact', "You can't play lands.");
        $this->assertFalse($this->game->canPlayLand(0, $land));
    }

    public function testFromSomeZonesOnly(): void
    {
        $this->made(1, 'Creature', "Your opponents can't cast spells from anywhere other than their hands.");
        $buried = ['text' => "You gain 1 life.\nFlashback {0}"];
        $this->assertTrue($this->mayCast(0, 'Instant', $buried));
        $this->assertFalse($this->mayCast(0, 'Instant', $buried, GameObject::GRAVEYARD));
        $this->assertTrue($this->mayCast(1, 'Instant', $buried, GameObject::GRAVEYARD));
    }

    /** They stay where they are, and what is cast or not a creature enters. */
    public function testCardsThatCannotEnter(): void
    {
        $cage = $this->made(1, 'Artifact', "Creature cards in graveyards and libraries can't enter the battlefield.");
        $creature = $this->made(0, 'Creature', '', [], GameObject::GRAVEYARD);
        $relic = $this->made(0, 'Artifact', '', [], GameObject::GRAVEYARD);
        $this->casts('Sorcery', 'Return target creature card from your graveyard to the battlefield.', [$creature]);
        $this->casts('Sorcery', 'Return target artifact card from your graveyard to the battlefield.', [$relic]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($creature), $this->zone($relic)]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($this->casts('Creature')));
        $this->casts('Instant', 'Destroy target artifact.', [$cage]);
        $this->casts('Sorcery', 'Return target creature card from your graveyard to the battlefield.', [$creature]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($creature));
    }

    public function testItselfUnlessSomethingHappened(): void
    {
        $lord = $this->made(0, 'Creature', "You can't cast this spell unless an opponent lost life this turn.", [], GameObject::HAND);
        $this->game->priority = 0;
        $this->assertFalse($this->game->canCast(0, $lord));
        $this->casts('Instant', 'Target player loses 1 life.', ['p:1']);
        $this->game->priority = 0;
        $this->assertTrue($this->game->canCast(0, $lord));
    }

    /** Its owner may cast everything but that, wherever the creature has gone. */
    public function testSpellsWithTheNameOfWhatWasReturned(): void
    {
        $bear = $this->made(1, 'Creature', 'Flash', ['name' => 'Bear']);
        $this->casts('Creature', "When this creature enters, return target creature an opponent controls to its owner's hand. That creature's owner can't cast spells with the same name as that creature until your next turn.");
        $this->assertSame(GameObject::HAND, $this->zone($bear));
        $this->game->priority = 1;
        $this->assertFalse($this->game->canCast(1, $bear));
        $this->assertTrue($this->mayCast(1));
        $this->assertTrue($this->mayCast(0, 'Creature', ['name' => 'Bear', 'text' => 'Flash']));
    }

    public function testTheControllerOfACounteredSpell(): void
    {
        $spell = $this->made(1, 'Instant', 'You gain 1 life.', [], GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $spell);
        $this->game->pass(1);
        $this->casts('Instant', "Counter target spell. Its controller can't cast spells this turn.", ['s:'.$this->game->stack[0]['id']]);
        $this->assertSame([true, false], [$this->mayCast(0), $this->mayCast(1)]);
    }

    public function testLoyaltyAbilities(): void
    {
        $walker = $this->made(1, 'Planeswalker', '+1: You gain 1 life.', ['loyalty' => '3']);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertTrue($this->game->canActivate(1, $walker, 0));
        $this->casts('Instant', "Your opponents can't cast spells or activate planeswalkers' loyalty abilities this turn.");
        $this->game->priority = 1;
        $this->assertFalse($this->game->canActivate(1, $walker, 0));
    }

    public function testInvalidSavedLimitsAreRefused(): void
    {
        $this->casts('Instant', "Players can't cast spells this turn.");
        $saved = $this->saved();
        $saved['bans'][0]['source'] = 99999;
        $this->expectException(GameException::class);
        \MTGPocket\Game\Game::fromArray($saved);
    }
}
