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

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Permanents that become something else: their types, colors, size and abilities.
 *
 * @covers \MTGPocket\Game\BecomeText
 * @covers \MTGPocket\Game\Changes
 */
final class BecomeTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** @param int[] $targets */
    private function casts(string $text, array $targets = []): void
    {
        $spell = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $spell, 0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    /** @param int[] $targets */
    private function activates(int $source, array $targets = [], int $index = 0): void
    {
        $this->game->priority = 0;
        $this->game->activate(0, $source, $index, array_map(fn (int $target) => "o:{$target}", $targets));
        $this->settle();
    }

    private function creature(int $seat, string $text = '', array $more = [], string $type = 'Creature — Bear'): int
    {
        return $this->made($seat, $type, $text, $more + ['power' => '2', 'toughness' => '2']);
    }

    private function what(int $id): CardDefinition
    {
        return $this->game->objects[$id]->definition();
    }

    /** @return array{0: int, 1: int} */
    private function size(int $id): array
    {
        return [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
    }

    private function has(int $id, string $keyword): bool
    {
        return $this->game->hasKeyword($this->game->objects[$id], $keyword);
    }

    private function isCreature(int $id): bool
    {
        return $this->game->isCreature($this->game->objects[$id]);
    }

    private function nextTurn(int $turns = 1): void
    {
        $this->passUntil(Step::Upkeep, $this->game->turn + $turns);
        $this->settle();
    }

    public function testALandBecomesACreatureOfColorsAndTypesUntilEndOfTurn(): void
    {
        $land = $this->made(0, 'Land', "{T}: Add {G}.\n{0}: Until end of turn, this land becomes a 4/3 white and blue Elemental creature with flying. It's still a land.");
        $this->assertFalse($this->isCreature($land));
        $this->activates($land, [], 0);
        $this->assertSame([['Creature', 'Land'], ['Elemental'], ['W', 'U'], [4, 3]], [$this->what($land)->types, $this->what($land)->subtypes, $this->what($land)->colors, $this->size($land)]);
        $this->assertTrue($this->isCreature($land) && $this->has($land, 'flying'));
        $this->assertSame(['G'], $this->game->manaSources(0)[$land]['colors']);
        $this->nextTurn();
        $this->assertSame([['Land'], [], [], false], [$this->what($land)->types, $this->what($land)->subtypes, $this->what($land)->colors, $this->isCreature($land)]);
        $this->assertSame([], $this->game->objects[$land]->changes());
    }

    public function testACreatureLandCanAttackWithABonusAndDie(): void
    {
        $land = $this->made(0, 'Land', "{0}: This land becomes a 2/2 Assembly-Worker artifact creature until end of turn. It's still a land.");
        $this->game->objects[$land]->sick = false;
        $this->activates($land);
        $this->casts('Target creature gets +1/+1 until end of turn.', [$land]);
        $this->assertSame([3, 3], $this->size($land));
        $this->assertSame(['Artifact', 'Creature', 'Land'], $this->what($land)->types);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$land]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(17, $this->life(1));
        $this->casts('Destroy target creature.', [$land]);
        $this->assertSame([GameObject::GRAVEYARD, ['Land']], [$this->zone($land), $this->what($land)->types]);
    }

    public function testAnArtifactBecomesACreatureForGood(): void
    {
        $rock = $this->made(1, 'Artifact', '{T}: Add {C}.');
        $this->casts('Target artifact becomes a 5/5 artifact creature.', [$rock]);
        $this->nextTurn(2);
        $this->assertSame([true, [5, 5], ['Artifact', 'Creature']], [$this->isCreature($rock), $this->size($rock), $this->what($rock)->types]);
        $this->casts("Return target artifact to its owner's hand.", [$rock]);
        $this->assertSame([GameObject::HAND, ['Artifact']], [$this->zone($rock), $this->what($rock)->types]);
    }

    public function testBaseSizeIsBeforeCountersAndTheNewestWins(): void
    {
        $bear = $this->creature(0);
        $this->game->objects[$bear]->counters['+1/+1'] = 1;
        $this->casts('Target creature gets +2/+0 until end of turn.', [$bear]);
        $this->casts('Target creature has base power and toughness 0/1 until end of turn.', [$bear]);
        $this->assertSame([3, 2], $this->size($bear));
        $this->casts('Target creature has base power 7 until end of turn.', [$bear]);
        $this->assertSame([10, 2], $this->size($bear));
        $this->nextTurn();
        $this->assertSame([3, 3], $this->size($bear));
    }

    public function testLosingAllAbilitiesTakesKeywordsTriggersAndActivatedOnes(): void
    {
        $angel = $this->creature(1, "Flying, lifelink\nWhenever this creature becomes tapped, you gain 5 life.\n{0}: You gain 1 life.", ['power' => '4', 'toughness' => '4']);
        $this->casts('Target creature loses all abilities until end of turn.', [$angel]);
        $this->assertSame([false, false, [], []], [$this->has($angel, 'flying'), $this->has($angel, 'lifelink'), $this->what($angel)->triggered, $this->what($angel)->activated]);
        $this->casts('Tap target creature.', [$angel]);
        $this->assertSame(20, $this->life(1));
        // What it gets afterwards stays.
        $this->casts('Target creature gains trample until end of turn.', [$angel]);
        $this->assertTrue($this->has($angel, 'trample'));
        $this->nextTurn();
        $this->assertTrue($this->has($angel, 'flying') && ! $this->has($angel, 'trample') && $this->what($angel)->triggered !== []);
    }

    public function testWhatIsNoAbilityIsNotLost(): void
    {
        $bear = $this->creature(1);
        $this->casts("Target creature gains flying until end of turn.\nTarget creature can't block this turn.", [$bear, $bear]);
        $this->casts('Target creature loses all abilities until end of turn.', [$bear]);
        $this->assertSame([false, true], [$this->has($bear, 'flying'), $this->has($bear, "can't block")]);
    }

    public function testAnAuraMakesItSomethingElseWhileItIsAttached(): void
    {
        $angel = $this->creature(1, 'Flying', ['power' => '4', 'toughness' => '4', 'colors' => ['W']], 'Creature — Angel');
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature loses all abilities and is a blue Frog creature with base power and toughness 1/1.", [], GameObject::HAND);
        $this->game->cast(0, $aura, 0, ["o:{$angel}"]);
        $this->settle();
        $this->assertSame([['Frog'], ['U'], [1, 1], false], [$this->what($angel)->subtypes, $this->what($angel)->colors, $this->size($angel), $this->has($angel, 'flying')]);
        $this->restore();
        $this->assertSame([['Frog'], [1, 1], false], [$this->what($angel)->subtypes, $this->size($angel), $this->has($angel, 'flying')]);
        $this->casts('Destroy target enchantment.', [$aura]);
        $this->assertSame([['Angel'], ['W'], [4, 4], true], [$this->what($angel)->subtypes, $this->what($angel)->colors, $this->size($angel), $this->has($angel, 'flying')]);
    }

    public function testInAdditionToItsOtherTypesAndColors(): void
    {
        $bear = $this->creature(0, '', ['colors' => ['G']]);
        $this->casts('Target creature gets +1/+1 and becomes a black Zombie in addition to its other colors and types until end of turn.', [$bear]);
        $this->assertSame([['Bear', 'Zombie'], ['G', 'B'], [3, 3]], [$this->what($bear)->subtypes, $this->what($bear)->colors, $this->size($bear)]);
    }

    public function testAGroupIsSomethingWhileItsSourceIsThere(): void
    {
        $bear = $this->creature(0);
        $theirs = $this->creature(1);
        $lord = $this->made(0, 'Enchantment', "Creatures you control are Knights in addition to their other types.\nKnights you control have first strike.");
        $this->settle();
        $this->assertSame([['Bear', 'Knight'], ['Bear']], [$this->what($bear)->subtypes, $this->what($theirs)->subtypes]);
        $this->assertSame([true, false], [$this->has($bear, 'first strike'), $this->has($theirs, 'first strike')]);
        $late = $this->creature(0);
        $this->settle();
        $this->assertSame(['Bear', 'Knight'], $this->what($late)->subtypes);
        $this->casts('Destroy target enchantment.', [$lord]);
        $this->assertSame([['Bear'], false], [$this->what($bear)->subtypes, $this->has($bear, 'first strike')]);
    }

    public function testWhatItMakesOfThemDoesNotUndoItself(): void
    {
        $rock = $this->made(1, 'Artifact', '', ['manaCost' => '{3}']);
        $this->made(0, 'Enchantment', 'Each noncreature artifact is an artifact creature with power and toughness each equal to its mana value.');
        $this->settle();
        $this->settle();
        $this->assertSame([true, [3, 3]], [$this->isCreature($rock), $this->size($rock)]);
    }

    public function testALandOfAnotherTypeHasOnlyThatMana(): void
    {
        $land = $this->made(1, 'Land', "{T}: Add {G}.\n{T}, Sacrifice this land: Draw a card.");
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant land\nEnchanted land is an Island.", [], GameObject::HAND);
        $this->game->cast(0, $aura, 0, ["o:{$land}"]);
        $this->settle();
        $this->assertSame([['Island'], []], [$this->what($land)->subtypes, $this->what($land)->activated]);
        $this->assertSame(['U'], $this->game->manaSources(1)[$land]['colors']);
    }

    public function testEveryBasicLandType(): void
    {
        $forest = $this->battlefield(0, 'Forest');
        $this->made(0, 'Enchantment', 'Lands you control are every basic land type in addition to their other types.');
        $this->settle();
        $this->assertEqualsCanonicalizing(['Forest', 'Plains', 'Island', 'Swamp', 'Mountain'], $this->what($forest)->subtypes);
        $bolt = $this->made(0, 'Sorcery', 'You gain 3 life.', ['manaCost' => '{W}'], GameObject::HAND);
        $this->game->cast(0, $bolt);
        $this->settle();
        $this->assertSame([23, true], [$this->life(0), $this->game->objects[$forest]->tapped]);
    }

    public function testUntilYourNextTurn(): void
    {
        $bear = $this->creature(1, 'Flying');
        $this->casts('Until your next turn, target creature loses all abilities and has base power and toughness 0/3.', [$bear]);
        $this->nextTurn();
        $this->assertSame([1, [0, 3], false], [$this->game->active, $this->size($bear), $this->has($bear, 'flying')]);
        $this->restore();
        $this->nextTurn();
        $this->assertSame([0, [2, 2], true], [$this->game->active, $this->size($bear), $this->has($bear, 'flying')]);
    }

    public function testForAsLongAsItsSourceStays(): void
    {
        $bear = $this->creature(1);
        $source = $this->made(0, 'Artifact', '{0}: Target creature has base power and toughness 1/1 for as long as this artifact remains on the battlefield.');
        $this->activates($source, [$bear]);
        $this->nextTurn();
        $this->assertSame([1, 1], $this->size($bear));
        $this->nextTurn();
        $this->casts('Destroy target artifact.', [$source]);
        $this->assertSame([2, 2], $this->size($bear));
    }

    public function testForAsLongAsItHasACounter(): void
    {
        $bear = $this->creature(1, 'Flying');
        $source = $this->made(0, 'Artifact', '{0}: Put an ice counter on target creature. It loses all abilities for as long as it has an ice counter on it.');
        if ($this->what($source)->unsupported !== []) {
            $this->fail(implode($this->what($source)->unsupported));
        }
        $this->activates($source, [$bear]);
        $this->nextTurn();
        $this->assertFalse($this->has($bear, 'flying'));
        unset($this->game->objects[$bear]->counters['ice']);
        $this->nextTurn();
        $this->assertTrue($this->has($bear, 'flying'));
    }

    public function testTheXThatWasPaid(): void
    {
        $this->lands(0, 'Forest', 4);
        $rock = $this->made(0, 'Artifact', '{X}: This artifact becomes an X/X Golem artifact creature until end of turn.');
        $this->activates($rock);
        $this->assertSame([4, 4], $this->size($rock));
    }

    public function testACountIsWorkedOutAsItResolves(): void
    {
        $bear = $this->creature(0);
        $this->casts('Target creature has base power and toughness X/X until end of turn, where X is the number of creatures you control.', [$bear]);
        $this->assertSame([1, 1], $this->size($bear));
        $this->creature(0);
        $this->settle();
        $this->assertSame([1, 1], $this->size($bear));
    }

    public function testCreaturesOfATargetPlayer(): void
    {
        [$mine, $theirs] = [$this->creature(0), $this->creature(1)];
        $this->casts('Creatures target player controls have base power and toughness 1/1 until end of turn.', ['p:1']);
        $this->assertSame([[2, 2], [1, 1]], [$this->size($mine), $this->size($theirs)]);
    }

    public function testAReturnedCreatureIsAZombieToo(): void
    {
        $dead = $this->made(0, 'Creature — Bear', '', ['power' => '2', 'toughness' => '2', 'colors' => ['G']], GameObject::GRAVEYARD);
        $this->casts('Return target creature card from your graveyard to the battlefield. That creature is a black Zombie in addition to its other colors and types.', [$dead]);
        $this->assertSame([GameObject::BATTLEFIELD, ['Bear', 'Zombie'], ['G', 'B']], [$this->zone($dead), $this->what($dead)->subtypes, $this->what($dead)->colors]);
        $this->nextTurn();
        $this->assertSame(['Bear', 'Zombie'], $this->what($dead)->subtypes);
    }

    public function testThePanelSaysWhatItBecame(): void
    {
        $rock = $this->made(0, 'Artifact', '{0}: This artifact becomes a 3/3 blue Shark artifact creature with trample until end of turn.');
        $this->activates($rock);
        $panel = MatchMessageBuilder::permanent($this->game, $this->game->objects[$rock]);
        $this->assertStringContainsString('now Artifact Creature — Shark, trample', $panel);
        $this->assertStringNotContainsString('becomes: ', $panel);
    }

    public function testBrokenSavesAreRejected(): void
    {
        $bear = $this->creature(0);
        $data = $this->game->objects[$bear]->toArray();
        $this->expectException(GameException::class);
        GameObject::fromArray(['changes' => ['types' => 'Land']] + $data);
    }

    public function testPlayersSeeTheCardsOwnWords(): void
    {
        $card = new CardDefinition(['name' => 'Words', 'type' => 'Land', 'text' => "{2}: Until end of turn, this land becomes a 3/3 blue Shark creature with trample. It's still a land."]);
        $this->assertSame("{2}: Until end of turn, CARDNAME becomes a 3/3 blue Shark creature with trample. It's still a land.", $card->activated[0]['text']);
        $this->assertSame([], $card->unsupported);
    }

    /** @dataProvider unread */
    public function testWhatItDoesNotKnowStaysUnread(string $type, string $text): void
    {
        $card = new CardDefinition(['name' => 'Unread', 'type' => $type, 'text' => $text, 'manaCost' => '{0}']);
        $this->assertNotSame([], $card->unsupported);
        $this->assertStringNotContainsString('zr', implode($card->unsupported));
    }

    public static function unread(): array
    {
        return [
            'a choice' => ['Instant', 'Target creature becomes the color of your choice until end of turn.'],
            'another time' => ['Instant', 'Target creature becomes a Frog for as long as it remains enchanted.'],
            'a size only its event knows' => ['Instant', "Target creature's base power becomes equal to the sacrificed creature's power until end of turn."],
        ];
    }
}
