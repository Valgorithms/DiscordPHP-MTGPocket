<?php

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

declare(strict_types=1);

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Snow mana, what is or becomes snow, and what is gained for good.
 *
 * @covers \MTGPocket\Game\Mana\ManaPayer
 * @covers \MTGPocket\Game\Mana\ManaPool
 * @covers \MTGPocket\Game\ManaSources
 * @covers \MTGPocket\Game\BecomeText
 */
final class SnowTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** A snow land, which makes mana of `$color`. */
    private function snowy(string $color = 'G', string $text = ''): int
    {
        return $this->made(0, 'Snow Land', $text === '' ? "{T}: Add {{$color}}." : $text);
    }

    private function held(string $cost, string $text = 'You gain 1 life.', string $type = 'Instant'): int
    {
        return $this->made(0, $type, $text, ['manaCost' => $cost], GameObject::HAND);
    }

    private function can(int $card): bool
    {
        $this->game->priority = 0;

        return $this->game->canCast(0, $card);
    }

    private function cast(int $card, array $targets = []): void
    {
        $this->game->priority = 0;
        $this->game->cast(0, $card, 0, $targets);
        $this->settle();
    }

    private function activate(int $id, array $targets = [], int $index = 0): void
    {
        $this->game->priority = 0;
        $this->game->activate(0, $id, $index, $targets);
        $this->settle();
    }

    public function testOnlySnowSourcesPayForSnowMana(): void
    {
        $this->lands(0, 'Forest', 2);
        $shade = $this->made(0, 'Creature — Shade', '{S}: CARDNAME gets +1/+1 until end of turn.');
        $this->game->priority = 0;
        $this->assertFalse($this->game->canActivate(0, $shade, 0));
        $land = $this->snowy('U');
        $this->assertTrue($this->game->canActivate(0, $shade, 0));
        $this->activate($shade);
        $this->assertTrue($this->game->objects[$land]->tapped);
        $this->assertSame(3, $this->game->power($this->game->objects[$shade]));
        $this->assertFalse($this->game->canActivate(0, $shade, 0));
    }

    public function testSnowManaStillHasAColor(): void
    {
        $this->snowy('U');
        $this->lands(0, 'Forest', 1);
        $this->assertTrue($this->can($this->held('{G}{S}')));
        $this->assertTrue($this->can($this->held('{U}{1}')));
        $this->assertFalse($this->can($this->held('{U}{S}')), 'the only snow mana is the blue one');
        $this->assertFalse($this->can($this->held('{S}{S}')));
    }

    public function testCreaturesThatHelpMakeNoSnowMana(): void
    {
        $this->made(0, 'Snow Creature — Bear');
        $this->assertFalse($this->can($this->held('{S}', "Convoke\nYou gain 1 life.")));
        $this->assertTrue($this->can($this->held('{1}', "Convoke\nYou gain 1 life.")));
    }

    public function testManaOfAnyTypeIsNotSnow(): void
    {
        $this->made(0, 'Enchantment', 'You may spend mana as though it were mana of any color.');
        $this->lands(0, 'Forest', 1);
        $this->assertTrue($this->can($this->held('{U}')));
        $this->assertFalse($this->can($this->held('{S}')));
    }

    public function testSnowManaThatIsLeftStaysSnow(): void
    {
        $this->snowy(text: '{T}: Add {G}{G}.');
        $this->cast($this->held('{G}'));
        $pay = $this->held('{S}');
        $this->assertTrue($this->can($pay));
        $this->restore();
        $this->assertTrue($this->can($pay));
        $this->cast($pay);
        $this->assertSame(0, $this->game->players[0]->manaPool->total());
    }

    public function testWhatIsAddedByAnotherIsNotSnow(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you tap a land for mana, add {G}.');
        $this->snowy();
        $this->assertTrue($this->can($this->held('{S}{G}')));
        $this->assertFalse($this->can($this->held('{S}{S}')));
        $this->made(0, 'Artifact', 'If you tap a permanent for mana, it produces twice as much of that mana instead.');
        $this->assertTrue($this->can($this->held('{S}{S}')), 'the land makes both of these');
    }

    public function testWhatBecomesSnow(): void
    {
        [$forest] = $this->lands(0, 'Forest', 1);
        $pay = $this->held('{S}');
        $this->assertFalse($this->can($pay));
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant land\nEnchanted land is snow.");
        $this->game->objects[$aura]->attachedTo = $forest;
        (fn () => $this->giveAbilities())->call($this->game);
        $this->assertTrue($this->can($pay));
        $this->game->objects[$aura]->attachedTo = null;
        (fn () => $this->giveAbilities())->call($this->game);
        $this->made(0, 'Creature — Bird', 'Permanents with ice counters on them are snow.');
        $this->assertFalse($this->can($pay));
        $this->game->objects[$forest]->addCounters('ice', 1);
        (fn () => $this->giveAbilities())->call($this->game);
        $this->assertTrue($this->can($pay));
    }

    public function testWhatIsSnowNoMore(): void
    {
        $land = $this->snowy('U');
        $this->made(0, 'Artifact', '{T}: Add {U}.');
        $this->cast($this->held('{U}', "Target snow permanent isn't snow until end of turn."), ["o:{$land}"]);
        $pay = $this->held('{S}');
        $this->game->objects[$land]->tapped = false;
        $this->assertFalse($this->can($pay));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertTrue($this->can($pay));
    }

    public function testACreatureThatGrowsStepByStep(): void
    {
        // Ascendant Spirit
        for ($i = 0; $i < 9; $i++) {
            $this->snowy();
        }
        $spirit = $this->made(0, 'Snow Creature — Spirit', "{S}{S}: CARDNAME becomes a Spirit Warrior with base power and toughness 2/3.\n"
            ."{S}{S}{S}: If CARDNAME is a Warrior, put a flying counter on it and it becomes a Spirit Warrior Angel with base power and toughness 4/4.\n"
            .'{S}{S}{S}{S}: If CARDNAME is an Angel, put two +1/+1 counters on it and it gains "Whenever this creature deals combat damage to a player, draw a card."', ['power' => '1', 'toughness' => '1']);
        $this->game->objects[$spirit]->sick = false;
        $size = fn (): array => [$this->game->power($this->game->objects[$spirit]), $this->game->toughness($this->game->objects[$spirit])];
        $this->activate($spirit);
        $this->assertSame([2, 3], $size());
        $this->activate($spirit, index: 1);
        $this->assertSame([4, 4], $size());
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$spirit], 'flying'));
        $this->activate($spirit, index: 2);
        $this->assertSame([6, 6], $size());
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertSame([6, 6], $size(), 'for good');
        $held = count($this->game->players[0]->hand);
        $this->passUntil(Step::DeclareAttackers, $this->game->turn);
        $this->game->declareAttackers(0, [$spirit]);
        $this->passUntil(Step::PostcombatMain, $this->game->turn);
        $this->assertCount($held + 1, $this->game->players[0]->hand);
    }

    public function testWhatIsReturnedGainsFlyingForGood(): void
    {
        $this->lands(0, 'Forest', 1);
        $bear = $this->made(0, 'Creature — Bear', '', zone: GameObject::GRAVEYARD);
        $this->cast($this->held('{G}', 'Return target creature card from your graveyard to the battlefield. It gains flying.', 'Sorcery'), ["o:{$bear}"]);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'flying'));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'flying'));
    }

    public function testASagaThatGainsAnAbility(): void
    {
        // Down in the Valley
        $saga = $this->made(0, 'Enchantment — Saga', "I — CARDNAME gains \"Whenever a land you control enters, you gain 1 life.\"\nII — Draw a card.\nIII — Draw a card.", zone: GameObject::HAND);
        $this->cast($saga);
        $before = $this->life(0);
        $land = $this->made(0, 'Land', '{T}: Add {G}.', zone: GameObject::HAND);
        $this->game->playLand(0, $land);
        $this->settle();
        $this->assertSame($before + 1, $this->life(0));
    }
}
