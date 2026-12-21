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
 * Objects described at length, wherever a card names a type: read, and played with something that fits and something that does not.
 *
 * @covers \MTGPocket\Game\DescribedText
 * @covers \MTGPocket\Game\ObjectText
 */
final class DescribedTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** A card made for a test, whose whole text must be read. */
    private function made(int $seat, string $type, string $text = '', array $more = [], string $zone = GameObject::BATTLEFIELD): int
    {
        static $made = 0;
        $card = $more + ['name' => 'Described Fixture '.++$made, 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
        $this->assertSame([], (new CardDefinition($card))->unsupported, $text);

        return $this->game->addCard($seat, $card, $zone)->id;
    }

    /** Casts a spell with one target and resolves it. */
    private function castAt(string $text, int ...$targets): int
    {
        $spell = $this->made(0, 'Sorcery', $text, ['name' => 'Described Spell'], GameObject::HAND);
        $this->game->cast(0, $spell, 0, array_map(fn (int $id) => "o:{$id}", $targets));
        $this->restore();
        $this->resolveOne();

        return $spell;
    }

    private function options(string $text): array
    {
        $kinds = (new CardDefinition(['name' => 'Asking', 'type' => 'Sorcery', 'text' => $text]))->targetKinds();
        $this->assertCount(1, $kinds, $text);

        return $this->game->targetOptions(0, $kinds[0]);
    }

    /** Whatever follows from what happened: state, triggers and their resolution. */
    private function settle(): void
    {
        for ($i = 0; $i < 10 && $this->game->stack !== []; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->assertSame([], $this->game->stack);
    }

    /** @dataProvider unknownDescriptions */
    public function testALineWithAWordLeftOverStaysUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Left Over', 'type' => 'Sorcery', 'text' => $text]))->unsupported, $text);
    }

    public static function unknownDescriptions(): array
    {
        return [
            ['Destroy target tapped artifact or creature.'],
            ['Destroy target artifact or creature that was dealt damage this turn.'],
            ['Destroy all creatures and lands with the greatest mana value.'],
            ['Destroy target wingding creature with mana value 3 or less.'],
            // A card in a graveyard is not tapped.
            ['Return target tapped creature card from your graveyard to your hand.'],
        ];
    }

    public function testACardReadBeforeKeepsItsReading(): void
    {
        $card = new CardDefinition(self::card('Lightning Bolt'));
        $this->assertStringNotContainsString('Zz', json_encode([$card->effects, $card->unsupported]));
        $card = new CardDefinition(['name' => 'Words', 'type' => 'Enchantment', 'text' => "Whenever an artifact or enchantment you control enters, draw a card.\nWingdings are not read."]);
        $this->assertSame(['Wingdings are not read.'], $card->unsupported);
        $this->assertSame('Whenever an artifact or enchantment you control enters, draw a card.', $card->triggered[0]['text']);
    }

    public function testTargetsFitEveryWord(): void
    {
        $wood = $this->made(1, 'Artifact', more: ['manaCost' => '{2}']);
        $big = $this->made(1, 'Artifact', more: ['manaCost' => '{4}']);
        $bear = $this->made(1, 'Creature — Bear', more: ['manaCost' => '{2}']);
        $aura = $this->made(1, 'Enchantment', more: ['manaCost' => '{1}']);
        $text = 'Destroy target artifact or enchantment with mana value 3 or less.';
        $this->assertEqualsCanonicalizing(["o:{$wood}", "o:{$aura}"], $this->options($text));
        $this->castAt($text, $wood);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($wood));
        $spell = $this->made(0, 'Sorcery', $text, zone: GameObject::HAND);
        foreach ([$big, $bear] as $wrong) {
            try {
                $this->game->cast(0, $spell, 0, ["o:{$wrong}"]);
                $this->fail('That is not one.');
            } catch (GameException) {
                $this->assertSame(GameObject::HAND, $this->zone($spell));
            }
        }
    }

    public function testATargetThatNoLongerFitsIsNotAffected(): void
    {
        $bear = $this->made(1, 'Creature — Bear');
        $this->game->objects[$bear]->tapped = true;
        $spell = $this->made(0, 'Instant', 'Destroy target tapped nonblack creature.', zone: GameObject::HAND);
        $this->game->cast(0, $spell, 0, ["o:{$bear}"]);
        $this->game->objects[$bear]->tapped = false;
        $this->restore();
        $this->resolveOne();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($spell));
    }

    public function testSpellsOnTheStack(): void
    {
        $counter = 'Counter target artifact or enchantment spell.';
        $relic = $this->made(0, 'Artifact', zone: GameObject::HAND);
        $this->game->cast(0, $relic);
        $this->game->pass(0);
        $answer = $this->made(1, 'Instant', $counter, zone: GameObject::HAND);
        $this->game->cast(1, $answer, 0, ['s:'.$this->game->stack[0]['id']]);
        $this->restore();
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($relic));
        $bear = $this->made(0, 'Creature — Bear', zone: GameObject::HAND);
        $this->game->cast(0, $bear);
        $this->game->pass(0);
        $this->expectException(GameException::class);
        $this->game->cast(1, $this->made(1, 'Instant', $counter, zone: GameObject::HAND), 0, ['s:'.$this->game->stack[0]['id']]);
    }

    public function testCardsInAGraveyard(): void
    {
        $text = 'Return target artifact or enchantment card from your graveyard to your hand.';
        $relic = $this->made(0, 'Artifact', zone: GameObject::GRAVEYARD);
        $this->made(0, 'Creature — Bear', zone: GameObject::GRAVEYARD);
        $this->made(1, 'Artifact', zone: GameObject::GRAVEYARD);
        $this->made(0, 'Artifact');
        $this->assertSame(["o:{$relic}"], $this->options($text));
        $this->castAt($text, $relic);
        $this->assertSame(GameObject::HAND, $this->zone($relic));
    }

    public function testControlOfAnyPermanentEndsWithTheTurn(): void
    {
        $ring = $this->made(1, 'Enchantment');
        $this->castAt('Gain control of target permanent until end of turn.', $ring);
        $this->assertSame(0, $this->game->objects[$ring]->controller);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame(1, $this->game->objects[$ring]->controller);
    }

    public function testAllAndEach(): void
    {
        [$relic, $land, $dear, $bear] = [$this->made(1, 'Artifact', more: ['manaCost' => '{3}']), $this->made(0, 'Land'), $this->made(0, 'Creature — Bear', more: ['manaCost' => '{4}']), $this->made(0, 'Creature — Bear')];
        $this->castAt('Destroy all artifacts, creatures, and enchantments with mana value 3 or less.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), [$relic, $land, $dear, $bear]));
        $flier = $this->made(1, 'Creature — Bird', 'Flying');
        $this->castAt('Described Spell deals 2 damage to each creature without flying.');
        $this->assertSame([0, 2], [$this->game->objects[$flier]->damage, $this->game->objects[$dear]->damage + ($this->zone($dear) === GameObject::GRAVEYARD ? 2 : 0)]);
    }

    public function testTeamBonusesReachOnlyWhatFits(): void
    {
        $red = ['colors' => ['R']];
        [$mine, $token, $green, $theirs] = [$this->made(0, 'Creature — Bear', more: $red), $this->made(0, 'Creature — Bear', more: ['token' => true] + $red), $this->made(0, 'Creature — Bear', more: ['colors' => ['G']]), $this->made(1, 'Creature — Bear', more: $red)];
        $this->made(0, 'Enchantment', 'Nontoken red creatures you control get +1/+1.');
        $this->restore();
        $this->assertSame([3, 2, 2, 2], array_map(fn (int $id) => $this->game->power($this->game->objects[$id]), [$mine, $token, $green, $theirs]));
    }

    public function testAnotherIsNeverTheSource(): void
    {
        $source = $this->made(0, 'Artifact Creature — Golem', '{0}: Untap another target artifact.');
        $relic = $this->made(0, 'Artifact');
        $this->game->objects[$source]->tapped = $this->game->objects[$relic]->tapped = true;
        $before = $this->saved();
        try {
            $this->game->activate(0, $source, 0, ["o:{$source}"]);
            $this->fail('It is not another.');
        } catch (GameException) {
            $this->assertSame($before, $this->saved());
        }
        $this->game->activate(0, $source, 0, ["o:{$relic}"]);
        $this->settle();
        $this->assertFalse($this->game->objects[$relic]->tapped);
        $this->assertTrue($this->game->objects[$source]->tapped);
    }

    public function testAnotherTargetCreatureIsNeverTheSource(): void
    {
        $source = $this->made(0, 'Creature — Cleric', '{0}: Another target creature gets +1/+1 until end of turn.');
        $other = $this->made(0, 'Creature — Bear');
        $this->game->activate(0, $source, 0, ["o:{$other}"]);
        $this->settle();
        $this->assertSame(3, $this->game->power($this->game->objects[$other]));
        $this->expectException(GameException::class);
        $this->game->activate(0, $source, 0, ["o:{$source}"]);
    }

    public function testATriggerNamingAnotherTarget(): void
    {
        $land = $this->made(0, 'Land');
        $relic = $this->made(0, 'Artifact');
        $entering = $this->made(0, 'Artifact', 'When this artifact enters, tap another target artifact.', zone: GameObject::HAND);
        $this->game->cast(0, $entering);
        $this->resolveOne();
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->restore();
            $this->game->chooseTriggerTargets(0, ["o:{$relic}"]);
        }
        $this->settle();
        $this->assertSame([false, true, false], array_map(fn (int $id) => $this->game->objects[$id]->tapped, [$land, $relic, $entering]));
    }

    public function testEnteringTriggers(): void
    {
        $this->made(0, 'Enchantment', 'Whenever an artifact or enchantment you control enters, you gain 1 life.');
        foreach ([[0, 'Artifact', 21], [0, 'Creature — Bear', 21], [0, 'Enchantment', 22]] as [$seat, $type, $life]) {
            $this->game->cast($seat, $this->made($seat, $type, zone: GameObject::HAND));
            $this->settle();
            $this->assertSame($life, $this->life(0), $type);
        }
    }

    public function testDyingTriggersCoverWhatIsNotACreature(): void
    {
        $watcher = $this->made(0, 'Artifact Creature — Golem', 'Whenever another creature or artifact you control dies, you gain 1 life.');
        [$relic, $bear, $ring, $theirs] = [$this->made(0, 'Artifact'), $this->made(0, 'Creature — Bear'), $this->made(0, 'Enchantment'), $this->made(1, 'Artifact')];
        foreach ([[$relic, 21], [$bear, 22], [$ring, 22], [$theirs, 22], [$watcher, 22]] as [$id, $life]) {
            $this->castAt('Destroy target permanent.', $id);
            $this->settle();
            $this->assertSame(GameObject::GRAVEYARD, $this->zone($id));
            $this->assertSame($life, $this->life(0));
        }
    }

    public function testCastingTriggers(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you cast an artifact or red spell, you gain 1 life.');
        foreach ([['Artifact', [], 21], ['Creature — Bear', ['R'], 22], ['Creature — Bear', ['G'], 22]] as [$type, $colors, $life]) {
            $this->game->cast(0, $this->made(0, $type, more: ['colors' => $colors], zone: GameObject::HAND));
            $this->settle();
            $this->assertSame($life, $this->life(0));
        }
    }

    public function testAttackingTriggers(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control with power 3 or greater attacks, you gain 1 life.');
        [$large, $small] = [$this->made(0, 'Creature — Bear', more: ['power' => '3']), $this->made(0, 'Creature — Bear')];
        $this->passUntil(Step::PrecombatMain, 3);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$large, $small]);
        $this->settle();
        $this->assertSame(21, $this->life(0));
    }

    public function testConditions(): void
    {
        $watcher = $this->made(0, 'Enchantment', 'At the beginning of your end step, if you control two or more artifacts or enchantments, you gain 1 life.');
        $this->passUntil(Step::End);
        $this->assertSame([], $this->game->stack);
        $this->made(1, 'Artifact');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->made(0, 'Artifact');
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([21, GameObject::BATTLEFIELD], [$this->life(0), $this->zone($watcher)]);
    }

    public function testActivationCosts(): void
    {
        $source = $this->made(0, 'Creature — Goblin', 'Sacrifice an artifact or land: You gain 1 life.');
        $before = $this->saved();
        try {
            $this->game->activate(0, $source, 0);
            $this->fail('There is nothing to sacrifice.');
        } catch (GameException) {
            $this->assertSame($before, $this->saved());
        }
        [$relic, $ring] = [$this->made(0, 'Artifact'), $this->made(0, 'Enchantment')];
        $this->game->activate(0, $source, 0);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, 21], [$this->zone($relic), $this->zone($ring), $this->life(0)]);
    }

    public function testCounts(): void
    {
        $this->made(0, 'Artifact');
        $this->made(0, 'Enchantment');
        $this->made(0, 'Land');
        $this->made(1, 'Artifact');
        $counted = $this->made(0, 'Creature — Bear', 'This creature gets +1/+1 for each artifact and enchantment you control.');
        $this->assertSame(4, $this->game->power($this->game->objects[$counted]));
    }

    public function testRazorGolemCountsPlains(): void
    {
        $golem = $this->made(0, 'Artifact Creature — Golem', "Affinity for Plains\nVigilance", ['manaCost' => '{6}', 'power' => '3', 'toughness' => '4'], GameObject::HAND);
        $this->assertContains('affinity for sub:Plains', $this->game->objects[$golem]->definition()->keywords);
        for ($i = 0; $i < 6; $i++) {
            $this->made(0, 'Basic Land — Plains', more: ['name' => 'Plains', 'manaCost' => null]);
        }
        foreach ($this->game->battlefield as $id) {
            $this->game->objects[$id]->tapped = true;
        }
        $this->game->cast(0, $golem);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($golem));
    }
}
