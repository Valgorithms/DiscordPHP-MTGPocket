<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Prepared creatures and the copies of their prepare spells, which are cast from exile.
 *
 * @covers \MTGPocket\Game\Preparing
 * @covers \MTGPocket\Game\SuspectText
 */
final class PreparingTest extends CopyTestCase
{
    /** A creature with a prepare spell. */
    private function mage(string $spell = 'You gain 3 life.', array $more = [], string $text = '', int $seat = 0): int
    {
        return $this->bear($seat, 'Mage', $text, ['prepare' => $more + ['name' => 'Lesson Plan', 'type' => 'Sorcery', 'manaCost' => '{0}', 'colors' => ['G'], 'text' => $spell]]);
    }

    /** @return int[] The copies of prepare spells in exile. */
    private function copies(): array
    {
        return array_values(array_filter($this->game->exile, fn (int $id) => $this->game->objects[$id]->printed()->isToken()));
    }

    private function how(int $id, int $seat = 0): ?string
    {
        return array_column($this->game->plays($seat), 'how', 'id')[$id] ?? null;
    }

    private function castCopy(int $x = 0, array $targets = []): int
    {
        [$copy] = $this->copies();
        $how = $this->how($copy);
        $this->assertNotNull($how);
        $this->game->cast(0, $copy, $x, $targets, Game::castOptions($how));

        return $copy;
    }

    public function testTheCopyIsCastFromExileAndUnpreparesTheCreature(): void
    {
        $watcher = $this->bear(0, 'Watcher', 'Whenever you cast a sorcery spell, put a +1/+1 counter on CARDNAME.');
        $mage = $this->mage();
        $this->does('Target creature becomes prepared.', [$mage]);
        $this->assertTrue($this->game->objects[$mage]->prepared);
        $this->assertCount(1, $this->copies());
        $this->does('Target creature becomes prepared.', [$mage]);
        $this->assertCount(1, $this->copies(), 'It is prepared once.');
        $counters = $this->game->objects[$watcher]->counter('+1/+1');
        $copy = $this->castCopy();
        $this->assertFalse($this->game->objects[$mage]->prepared, 'At once, before the spell resolves.');
        $this->settle();
        $this->assertSame([23, $counters + 1, []], [$this->life(0), $this->game->objects[$watcher]->counter('+1/+1'), $this->copies()]);
        $this->assertNull($this->how($copy));
        $this->assertNotContains($copy, $this->game->players[0]->graveyard, 'A copy is no card.');
    }

    public function testASorceryIsCastAtItsTime(): void
    {
        $mage = $this->mage();
        $quick = $this->mage(more: ['type' => 'Instant', 'name' => 'Quick Plan']);
        $this->does('Each creature you control becomes prepared.');
        $this->assertSame([true, true], [$this->game->objects[$mage]->prepared, $this->game->objects[$quick]->prepared]);
        [$slow, $fast] = $this->copies();
        $this->passUntil(Step::End);
        $this->assertSame([false, true], [$this->how($slow) !== null, $this->how($fast) !== null]);
    }

    public function testXAndModesAreChosenAsForAnySpell(): void
    {
        $this->lands(0, 'Forest', 4);
        $mage = $this->mage('Target player gains X life.', ['manaCost' => '{X}{G}']);
        $this->does('Target creature becomes prepared.', [$mage]);
        $this->castCopy(3, ['p:0']);
        $this->settle();
        $this->assertSame(23, $this->life(0));
    }

    public function testUnpreparingOrLeavingEndsTheCopy(): void
    {
        $mage = $this->mage();
        $this->does('Target creature becomes unprepared.', [$mage]);
        $this->does('Target creature becomes prepared.', [$mage]);
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nWhen CARDNAME enters, tap enchanted creature. It becomes unprepared.", [], GameObject::HAND);
        $this->game->cast(0, $aura, 0, ["o:{$mage}"]);
        $this->settle();
        $this->assertSame([true, false, []], [$this->game->objects[$mage]->tapped, $this->game->objects[$mage]->prepared, $this->copies()]);
        $this->does('Target creature becomes prepared.', [$mage]);
        $this->assertCount(1, $this->copies());
        $this->does('Destroy target creature.', [$mage]);
        $this->assertSame([], $this->copies());
    }

    public function testNothingHappensWithoutAPrepareSpell(): void
    {
        $bear = $this->bear(0);
        $this->does('Target creature becomes prepared.', [$bear]);
        $this->assertSame([false, []], [$this->game->objects[$bear]->prepared, $this->copies()]);
    }

    public function testWhoeverControlsTheCreatureCastsTheCopy(): void
    {
        $mage = $this->mage(seat: 1);
        $this->does('Target creature becomes prepared.', [$mage]);
        [$copy] = $this->copies();
        $this->assertNull($this->how($copy));
        $this->does('Gain control of target creature.', [$mage]);
        $this->assertNotNull($this->how($copy));
        $this->castCopy();
        $this->settle();
        $this->assertSame([23, 20], [$this->life(0), $this->life(1)]);
    }

    public function testCodieCopiesAPreparedSpell(): void
    {
        $this->made(0, 'Artifact', 'Whenever you cast a prepared spell, copy it. You may choose new targets for the copy.');
        $this->does('You gain 1 life.');
        $this->assertSame(21, $this->life(0), 'That spell was not prepared.');
        $mage = $this->mage();
        $this->does('Target creature becomes prepared.', [$mage]);
        $this->castCopy();
        $this->settle();
        $this->assertSame(27, $this->life(0));
    }

    public function testManaThatCanNotBeSpentOnSpellsFromYourHand(): void
    {
        $this->made(0, 'Artifact', "{T}: Add {C}. This mana can't be spent to cast spells from your hand.");
        $card = $this->made(0, 'Artifact', '', ['manaCost' => '{1}'], GameObject::HAND);
        $mage = $this->mage(more: ['manaCost' => '{1}']);
        $this->does('Target creature becomes prepared.', [$mage]);
        $this->assertNull($this->how($card));
        $this->castCopy();
        $this->settle();
        $this->assertSame(23, $this->life(0));
    }

    public function testAHeartwoodTokenIsRedAndGreen(): void
    {
        $this->does('Create a Heartwood token.');
        [$token] = $this->tokens(0);
        $this->assertSame(['R', 'G'], $token->definition()->colors);
        $card = $this->made(0, 'Artifact', '', ['manaCost' => '{R}'], GameObject::HAND);
        $this->assertSame('', $this->how($card));
    }
}
