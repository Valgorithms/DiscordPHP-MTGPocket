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

namespace MTGPocket\Tests;

use MTGPocket\Cards\AtomicCards;
use MTGPocket\Game\CardDefinition;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MTGPocket\Cards\AtomicCards
 * @covers \MTGPocket\Game\CardDefinition
 */
final class AtomicCardsTest extends TestCase
{
    public function testBothFacesAreKept(): void
    {
        $face = ['layout' => 'transform', 'type' => 'Creature — Human', 'types' => ['Creature'], 'subtypes' => ['Human'], 'colors' => ['W'], 'manaCost' => '{W}', 'manaValue' => 1, 'power' => '1', 'toughness' => '1', 'text' => 'Vigilance', 'rulings' => ['left out']];
        $card = AtomicCards::card('Day Fixture // Night Fixture', [$face, ['faceName' => 'Night Fixture', 'text' => 'Flying', 'type' => 'Creature — Bat', 'types' => ['Creature']] + $face]);
        $this->assertArrayNotHasKey('rulings', $card);
        $definition = new CardDefinition($card);
        $this->assertSame([['vigilance'], 'Night Fixture', ['flying'], []], [$definition->keywords, $definition->back?->name, $definition->back?->keywords, $definition->unsupported]);
    }

    public function testTheOtherHalfOfEachLayoutIsKept(): void
    {
        $face = ['type' => 'Creature — Human', 'types' => ['Creature'], 'subtypes' => ['Human'], 'manaCost' => '{W}', 'power' => '1', 'toughness' => '1', 'text' => 'Vigilance'];
        $other = ['faceName' => 'Other Half', 'text' => 'Draw a card.', 'type' => 'Sorcery', 'types' => ['Sorcery'], 'manaCost' => '{U}'];
        foreach (['adventure' => 'adventure', 'aftermath' => 'aftermath', 'flip' => 'back', 'split' => 'split', 'meld' => 'melded'] as $layout => $where) {
            $this->assertSame('Other Half', AtomicCards::card('First Half // Other Half', [['layout' => $layout] + $face, $other])[$where]['name'] ?? null, $layout);
        }
    }

    public function testOneFaceHasNoOther(): void
    {
        $card = AtomicCards::card('Plain Fixture', [['layout' => 'normal', 'type' => 'Instant', 'types' => ['Instant'], 'text' => 'Draw a card.']]);
        $this->assertSame([null, null], [(new CardDefinition($card))->back, $card['manaCost']]);
    }

    public function testTheSameCardIsReadOnce(): void
    {
        $card = ['name' => 'Kept Fixture', 'type' => 'Instant', 'text' => 'Draw a card.'];
        $this->assertSame(CardDefinition::of($card), CardDefinition::of($card));
        $this->assertNotSame(CardDefinition::of($card), CardDefinition::of(['text' => 'Draw two cards.'] + $card), 'Another text is another card.');
        $this->assertEquals(new CardDefinition($card), CardDefinition::of($card));
    }
}
