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
 * Cards that move from a graveyard, and `When you do, …`.
 *
 * @covers \MTGPocket\Game\GraveyardText
 * @covers \MTGPocket\Game\Effects\ZoneEffects
 * @covers \MTGPocket\Game\Effects\PermanentEffects
 */
final class GraveyardTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** A card made for a test, whose whole text must be read. */
    private function made(int $seat, string $type, string $text = '', array $more = [], string $zone = GameObject::GRAVEYARD): int
    {
        static $made = 0;
        $card = $more + ['name' => 'Graveyard Fixture '.++$made, 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
        $this->assertSame([], (new CardDefinition($card))->unsupported, $text);

        return $this->game->addCard($seat, $card, $zone)->id;
    }

    /** Resolves the stack, saving and loading before every step, until it is done or a player must choose. */
    private function settle(): void
    {
        for ($i = 0; $i < 12 && $this->game->stack !== [] && $this->game->choiceAwaiting() === null && $this->game->pendingTriggers === []; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->restore();
    }

    /** Casts a free spell with a text, and resolves it. */
    private function does(string $text, array $targets = [], string $type = 'Sorcery'): int
    {
        $id = $this->made(0, $type, $text, [], GameObject::HAND);
        $this->game->cast(0, $id, 0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();

        return $id;
    }

    /**
     * @dataProvider descriptions
     *
     * @param string $which What the spell asks for.
     * @param array  $fits  A card that fits: seat, type and more.
     * @param array  $other One that does not.
     */
    public function testWhichCardMayBeChosen(string $which, array $fits, array $other): void
    {
        [$right, $wrong] = array_map(fn (array $card) => $this->made($card[0], $card[1], $card[3] ?? '', $card[2] ?? []), [$fits, $other]);
        $spell = $this->made(0, 'Sorcery', "Exile target {$which} graveyard.", [], GameObject::HAND);
        try {
            $this->game->cast(0, $spell, 0, ["o:{$wrong}"]);
            $this->fail("{$which} fits the wrong card.");
        } catch (GameException $e) {
            $this->assertStringContainsString('legal target', $e->getMessage());
        }
        $this->game->cast(0, $spell, 0, ["o:{$right}"]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD], [$this->zone($right), $this->zone($wrong)]);
    }

    public static function descriptions(): array
    {
        $bear = [0, 'Creature — Bear', ['manaCost' => '{1}{G}', 'colors' => ['G']]];
        $giant = [0, 'Creature — Giant', ['manaCost' => '{4}{R}', 'colors' => ['R'], 'power' => '5']];

        return [
            'mana value' => ['creature card with mana value 3 or less from your', $bear, $giant],
            'power' => ['creature card with power 3 or less from your', $bear, $giant],
            'keyword' => ['creature card with flying from your', [0, 'Creature — Bird', [], 'Flying'], $bear],
            'color' => ['red creature card from your', $giant, $bear],
            'one of two types' => ['creature or land card from your', [0, 'Land'], [0, 'Artifact']],
            'subtype' => ['Giant card from your', $giant, $bear],
            'not a type' => ['noncreature, nonland card from your', [0, 'Instant'], $bear],
            'an opponent has it' => ["land card from an opponent's", [1, 'Land'], [0, 'Land']],
            'yours only' => ['artifact creature card from your', [0, 'Artifact Creature — Golem'], [1, 'Artifact Creature — Golem']],
            'anyone has it' => ['enchantment card from a', [1, 'Enchantment'], [1, 'Artifact']],
        ];
    }

    public function testWhereItGoes(): void
    {
        $cards = array_map(fn (int $seat) => $this->made($seat, 'Artifact Creature — Golem', '', ['manaCost' => '{3}']), [0, 0, 1, 1, 1]);
        $this->does('Put target artifact or creature card with mana value 3 or less from your graveyard on top of your library.', [$cards[0]]);
        $this->assertSame($cards[0], $this->game->players[0]->library[array_key_last($this->game->players[0]->library)]);
        $this->does('Return target artifact creature card from your graveyard to your hand.', [$cards[1]]);
        $this->assertContains($cards[1], $this->game->players[0]->hand);
        $this->does("Put target artifact, instant, or sorcery card from a graveyard on the bottom of its owner's library.", [$cards[2]]);
        $this->assertSame($cards[2], $this->game->players[1]->library[0]);
        $this->does('Put target artifact creature card from an opponent\'s graveyard onto the battlefield under your control.', [$cards[3]]);
        $this->assertSame([0, 1], [$this->game->objects[$cards[3]]->controller, $this->game->objects[$cards[3]]->owner]);
        $this->does("Put target creature card from a graveyard onto the battlefield under its owner's control.", [$cards[4]]);
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($cards[4]), $this->game->objects[$cards[4]]->controller]);
    }

    public function testHowItArrives(): void
    {
        $golem = $this->made(0, 'Creature — Golem');
        $this->does('Return target creature card from your graveyard to the battlefield tapped with two additional +1/+1 counters on it.', [$golem]);
        $object = $this->game->objects[$golem];
        $this->assertSame([true, 2, 4], [$object->tapped, $object->counter('+1/+1'), $this->game->power($object)]);
        $other = $this->made(0, 'Creature — Golem');
        $this->does('Return target creature card from your graveyard to the battlefield with a hexproof counter and an indestructible counter on it.', [$other]);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$other], 'hexproof'));
        $this->does('Destroy target creature.', [$other]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($other));
    }

    public function testAFinalityCounterExilesWhatWouldDie(): void
    {
        $golem = $this->made(0, 'Creature — Golem');
        $this->does('Return target creature card from your graveyard to the battlefield with a finality counter on it.', [$golem]);
        $this->does('Destroy target creature.', [$golem]);
        $this->assertSame(GameObject::EXILE, $this->zone($golem));
        $second = $this->made(0, 'Creature — Golem');
        $this->does('Return target creature card from your graveyard to the battlefield with a finality counter on it.', [$second]);
        $this->does("Return target creature to its owner's hand.", [$second]);
        $this->assertSame(GameObject::HAND, $this->zone($second), 'Only dying is replaced.');
    }

    public function testItArrivesAttackingOnlyInCombat(): void
    {
        $golem = $this->made(0, 'Creature — Golem');
        $this->does('Return target creature card from your graveyard to the battlefield tapped and attacking.', [$golem]);
        $this->assertSame([true, []], [$this->game->objects[$golem]->tapped, $this->game->attackers]);
        $attacker = $this->made(0, 'Creature — Nephilim', 'Whenever Yore attacks, return target creature card from your graveyard to the battlefield tapped and attacking.', ['name' => 'Yore'], GameObject::BATTLEFIELD);
        $bear = $this->made(0, 'Creature — Bear');
        $this->game->objects[$attacker]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        $this->settle();
        $this->assertSame([$attacker, $bear], array_keys($this->game->attackers));
    }

    public function testTwoTargetsMustDifferAndASecondMayBeLeftOut(): void
    {
        [$one, $two] = [$this->made(0, 'Creature — Bear'), $this->made(0, 'Creature — Bear')];
        $spell = $this->made(0, 'Sorcery', 'Return two target creature cards from your graveyard to your hand.', [], GameObject::HAND);
        try {
            $this->game->cast(0, $spell, 0, ["o:{$one}", "o:{$one}"]);
            $this->fail('One card was chosen twice.');
        } catch (GameException $e) {
            $this->assertStringContainsString('distinct', $e->getMessage());
        }
        $this->does('Return one or two target creature cards from your graveyard to your hand.', [$one, '-']);
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD], [$this->zone($one), $this->zone($two)]);
        $land = $this->made(0, 'Land');
        $this->does('Return up to one target creature card and up to one target land card from your graveyard to your hand.', [$two, $land]);
        $this->assertSame([GameObject::HAND, GameObject::HAND], [$this->zone($two), $this->zone($land)]);
    }

    public function testWhenYouDoChoosesItsTargetAfterwards(): void
    {
        $before = $this->made(0, 'Creature — Bear');
        $library = &$this->game->players[0]->library;
        $milled = $this->made(0, 'Creature — Wolf', '', [], GameObject::LIBRARY);
        $library = [...array_values(array_diff($library, [$milled])), $milled];
        unset($library);
        $this->does('When this creature enters, mill a card. When you do, return target creature card from your graveyard to your hand.', [], 'Creature — Seer');
        $this->assertSame('trigger', $this->game->decision(0));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($milled));
        $this->game->chooseTriggerTargets(0, ["o:{$milled}"]);
        $this->assertCount(1, $this->game->stack, 'It can be responded to.');
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD], [$this->zone($milled), $this->zone($before)]);
    }

    public function testWhenYouDoAfterACostThatIsNotPaid(): void
    {
        $card = $this->made(0, 'Creature — Bear');
        $butler = $this->made(0, 'Creature — Zombie', 'When Butler dies, you may exile it. When you do, return target creature card from your graveyard to your hand.', ['name' => 'Butler'], GameObject::BATTLEFIELD);
        $this->does('Destroy target creature.', [$butler]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::HAND], [$this->zone($butler), $this->zone($card)], 'The one target is chosen for the player.');
        $theater = $this->made(0, 'Land', 'When Theater enters, sacrifice it. When you do, you gain 1 life.', ['name' => 'Theater'], GameObject::HAND);
        $this->game->playLand(0, $theater);
        $this->does("Return target land to its owner's hand.", [$theater], 'Instant');
        $this->settle();
        $this->assertSame([GameObject::HAND, 20], [$this->zone($theater), $this->life(0)], 'It was gone before it could be sacrificed.');
    }

    /** @dataProvider unread */
    public function testWhatIsNotRead(string $text): void
    {
        $card = new CardDefinition(['name' => 'Zorp', 'type' => 'Sorcery', 'text' => $text, 'manaCost' => '{2}']);
        $this->assertNotSame([], $card->unsupported);
    }

    public static function unread(): array
    {
        return [
            'whose control' => ['Put target creature card from a graveyard onto the battlefield.'],
            'any card' => ['Return target card from your graveyard to the battlefield.'],
            'another\'s card to your hand' => ['Put target card from a graveyard into your hand.'],
            'something about a permanent' => ['Return target tapped creature card from your graveyard to your hand.'],
            'something else' => ['Return target creature card from your graveyard to the battlefield face down.'],
        ];
    }
}
