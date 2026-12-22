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
use MTGPocket\Game\Selector;
use MTGPocket\Game\Step;

/**
 * What objects have in common (`that shares a color with it`), and targets
 * that have to go together (`with total mana value 3 or less`).
 *
 * @covers \MTGPocket\Game\AlikeText
 * @covers \MTGPocket\Game\AgreeText
 * @covers \MTGPocket\Game\Agreeing
 */
final class AlikeTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function creature(int $seat, string $kind = 'Bear', array $colors = [], array $more = []): int
    {
        return $this->made($seat, "Creature — {$kind}", $more['text'] ?? '', ['colors' => $colors] + $more + ['power' => '2', 'toughness' => '2']);
    }

    private function casts(string $text, array $targets = [], int $x = 0, string $type = 'Sorcery', array $more = []): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $this->game->cast(0, $id, $x, $targets);
        $this->settle();

        return $id;
    }

    /** @return string[] */
    private function zones(int ...$ids): array
    {
        return array_map(fn (int $id) => $this->zone($id), $ids);
    }

    private function power(int $id): int
    {
        return $this->game->power($this->game->objects[$id]);
    }

    private function toughness(int $id): int
    {
        return $this->game->toughness($this->game->objects[$id]);
    }

    /** @param int[] $ids */
    private function aim(array $ids): array
    {
        return array_map(fn (int|string $id) => is_int($id) ? "o:{$id}" : $id, $ids);
    }

    private function refused(callable $does, string $why): void
    {
        try {
            $does();
        } catch (GameException $e) {
            $this->assertStringContainsString($why, $e->getMessage());

            return;
        }
        $this->fail('It should not be allowed.');
    }

    private function accepts(int $seat, string $answer = 'accept'): void
    {
        $this->assertSame('optional_cost', $this->game->decision($seat));
        $this->restore();
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $answer);
        $this->settle();
    }

    public function testWhatIsInCommon(): void
    {
        $card = fn (string $type, array $more = []) => new CardDefinition(['name' => 'Some Card', 'type' => $type] + $more);
        $shares = fn (string $what, CardDefinition $one, CardDefinition $other) => Selector::share(Selector::likeness($one, $what), Selector::likeness($other, $what));
        [$elf, $druid, $bear, $any, $rock, $forest, $grove] = [$card('Creature — Elf Druid'), $card('Creature — Human Druid'), $card('Creature — Bear'), $card('Creature — Shapeshifter', ['text' => 'Changeling']),
            $card('Artifact'), $card('Basic Land — Forest'), $card('Land — Forest Plains'), ];
        $this->assertSame([true, false, true, true, false, false], [
            $shares('kins', $elf, $druid), $shares('kins', $elf, $bear), $shares('kins', $any, $bear), $shares('kins', $any, $any), $shares('kins', $any, $rock), $shares('kins', $forest, $grove),
        ]);
        $this->assertSame([true, false, false], [$shares('lands', $forest, $grove), $shares('lands', $forest, $elf), $shares('lands', $card('Land'), $card('Land'))]);
        $this->assertSame([true, false, false], [
            $shares('hues', $card('Instant', ['colors' => ['R', 'G']]), $card('Creature', ['colors' => ['G']])), $shares('hues', $card('Instant', ['colors' => ['R']]), $card('Creature', ['colors' => ['G']])), $shares('hues', $rock, $rock),
        ]);
        $this->assertSame([true, false], [$shares('types', $rock, $card('Artifact Creature — Golem')), $shares('types', $rock, $elf)]);
    }

    public function testRadianceSpreadsFromItsTarget(): void
    {
        [$red, $both, $blue, $grey] = [$this->creature(1, colors: ['R'], more: ['toughness' => '3']), $this->creature(0, colors: ['R', 'G']), $this->creature(1, colors: ['U']), $this->creature(1)];
        $this->casts('Radiance — CARDNAME deals 2 damage to target creature and each other creature that shares a color with it.', $this->aim([$red]));
        // The target takes it once.
        $this->assertSame(2, $this->game->objects[$red]->damage);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones($red, $both, $blue, $grey));
        // Colorless shares nothing.
        $this->casts('Radiance — Destroy target creature and each other creature that shares a color with it.', $this->aim([$grey]));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], $this->zones($red, $blue, $grey));
    }

    public function testRadianceForAWhile(): void
    {
        [$one, $two, $other] = [$this->creature(0, colors: ['W']), $this->creature(0, colors: ['W']), $this->creature(0, colors: ['B'])];
        $this->casts('Radiance — Choose a color. Target creature and each other creature that shares a color with it gain protection from the chosen color until end of turn.', $this->aim([$one]));
        $this->restore();
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'R');
        $this->settle();
        $this->casts('CARDNAME deals 1 damage to each creature.', more: ['colors' => ['R']]);
        $this->assertSame([0, 0, 1], array_map(fn (int $id) => $this->game->objects[$id]->damage, [$one, $two, $other]));
    }

    public function testPreventedOnceForEach(): void
    {
        [$one, $two] = [$this->creature(1, colors: ['W']), $this->creature(1, colors: ['W'])];
        $keeper = $this->made(0, 'Artifact', '{0}: Prevent the next 1 damage that would be dealt to target creature and each other creature that shares a color with it this turn.');
        $this->game->activate(0, $keeper, 0, $this->aim([$one]));
        $this->settle();
        $this->casts('CARDNAME deals 2 damage to each creature.');
        $this->assertSame([1, 1], [$this->game->objects[$one]->damage, $this->game->objects[$two]->damage]);
    }

    public function testWithTheSameController(): void
    {
        [$first, $second, $mine] = [$this->creature(1), $this->creature(1), $this->creature(0)];
        $this->casts('CARDNAME deals X damage to target creature and 1 damage to each other creature with the same controller.', $this->aim([$first]), 0, 'Sorcery');
        $this->assertSame([0, 1, 0], array_map(fn (int $id) => $this->game->objects[$id]->damage, [$first, $second, $mine]));
    }

    public function testAllOthersThanTheOneThatEntered(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature enters, destroy all other creatures that share a color with it.');
        [$green, $blue] = [$this->creature(1, colors: ['G']), $this->creature(1, colors: ['U'])];
        $new = $this->made(0, 'Creature — Elf', '', ['colors' => ['G'], 'power' => '1', 'toughness' => '1'], GameObject::HAND);
        $this->game->cast(0, $new);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones($green, $blue, $new));
    }

    public function testStrongerForEachOfItsKind(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature you control attacks, it gets +1/+0 until end of turn for each other attacking creature that shares a creature type with it.');
        [$bear, $cub, $elf, $home] = [$this->creature(0), $this->creature(0), $this->creature(0, 'Elf'), $this->creature(0)];
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$bear, $cub, $elf]);
        $this->settle();
        $this->assertSame([3, 3, 2, 2], array_map($this->power(...), [$bear, $cub, $elf, $home]));
    }

    public function testASpellOfAKindNotSeenBefore(): void
    {
        $this->made(0, 'Enchantment', "Whenever you cast a creature spell that doesn't share a creature type with a creature you control or a creature card in your graveyard, draw a card.");
        $this->creature(0);
        $this->made(0, 'Creature — Elf', '', [], GameObject::GRAVEYARD);
        $this->creature(1, 'Goblin');
        $drawn = [];
        foreach (['Bear', 'Elf', 'Goblin', 'Goblin'] as $kind) {
            $before = count($this->game->players[0]->library);
            $this->casts('', type: "Creature — {$kind}", more: ['power' => '1', 'toughness' => '1']);
            $drawn[] = $before - count($this->game->players[0]->library);
        }
        $this->assertSame([0, 0, 1, 0], $drawn);
    }

    public function testCounteredOnlyWhenItShares(): void
    {
        $this->creature(0, colors: ['G']);
        foreach ([['G', GameObject::GRAVEYARD, 20], ['U', GameObject::GRAVEYARD, 23]] as [$color, $zone, $life]) {
            $spell = $this->made(0, 'Instant', 'You gain 3 life.', ['colors' => [$color]], GameObject::HAND);
            $this->game->cast(0, $spell);
            $answer = $this->made(0, 'Instant', 'Counter target spell if it shares a color with a creature you control.', [], GameObject::HAND);
            $this->game->cast(0, $answer, 0, ['s:'.$this->game->stack[0]['id']]);
            $this->settle();
            $this->assertSame([$zone, $life], [$this->zone($spell), $this->life(0)]);
        }
    }

    public function testASearchForTheKindOfWhatWasSacrificed(): void
    {
        $altar = $this->made(0, 'Artifact', '{0}, Sacrifice a creature: Search your library for a creature card that shares a creature type with the sacrificed creature and has mana value equal to 1 plus that creature\'s mana value. Put that card onto the battlefield, then shuffle.');
        $this->creature(0, 'Elf', more: ['manaCost' => '{1}{G}']);
        $wanted = $this->made(0, 'Creature — Elf Warrior', '', ['manaCost' => '{2}{G}'], GameObject::LIBRARY);
        $this->made(0, 'Creature — Elf Warrior', '', ['manaCost' => '{3}{G}'], GameObject::LIBRARY);
        $this->made(0, 'Creature — Goblin', '', ['manaCost' => '{2}{R}'], GameObject::LIBRARY);
        $this->game->activate(0, $altar, 0);
        $this->settle();
        $this->restore();
        $this->assertSame([$wanted], $this->game->choiceAwaiting()['eligible']);
        $this->game->take(0, [$wanted]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($wanted));
    }

    public function testAsBigAltogether(): void
    {
        [$small, $grown] = [$this->creature(1), $this->creature(1)];
        $this->casts('Put a +1/+1 counter on target creature.', $this->aim([$grown]));
        $text = 'Destroy target creature with total power and toughness 5 or less.';
        $this->refused(fn () => $this->casts($text, $this->aim([$grown])), 'legal target');
        $this->casts($text, $this->aim([$small]));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($small));
    }

    public function testTwoOfAKind(): void
    {
        $tunnel = $this->made(0, 'Artifact', "{0}: Two target creatures you control that share a creature type can't be blocked this turn.");
        [$bear, $elf] = [$this->creature(0), $this->creature(0, 'Elf')];
        $this->assertFalse($this->game->canActivate(0, $tunnel, 0), 'No two of a kind.');
        $cub = $this->creature(0);
        $this->assertTrue($this->game->canActivate(0, $tunnel, 0));
        // Only what goes with another is offered.
        $this->assertSame($this->aim([$bear, $cub]), $this->game->nextAbilityTargets(0, $tunnel, 0, null, []));
        $this->assertSame($this->aim([$cub]), array_values(array_diff($this->game->nextAbilityTargets(0, $tunnel, 0, null, ["o:{$bear}"]), ["o:{$bear}"])));
        $this->refused(fn () => $this->game->activate(0, $tunnel, 0, $this->aim([$bear, $elf])), 'targets that share a creature type');
        $this->game->activate(0, $tunnel, 0, $this->aim([$bear, $cub]));
        $this->settle();
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], "can't be blocked"));
    }

    public function testNoMoreThanATotal(): void
    {
        $dead = array_map(fn (int $cost) => $this->made(0, 'Creature — Bear', '', ['manaCost' => "{{$cost}}", 'power' => '1', 'toughness' => '1'], GameObject::GRAVEYARD), [1, 2, 3, 1]);
        $text = 'Return up to three target creature cards with total mana value 3 or less from your graveyard to the battlefield.';
        $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->assertSame(['-', "o:{$dead[1]}", "o:{$dead[3]}"], $this->sorted(array_diff($this->game->nextCastTargets(0, $spell, '', 0, ["o:{$dead[0]}"]), ["o:{$dead[0]}"])));
        $this->refused(fn () => $this->game->cast(0, $spell, 0, $this->aim([$dead[1], $dead[2], '-'])), 'total mana value 3 or less');
        $this->game->cast(0, $spell, 0, $this->aim([$dead[0], $dead[1], '-']));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zones(...$dead));
    }

    /** @return string[] */
    private function sorted(array $targets): array
    {
        sort($targets);

        return $targets;
    }

    public function testATotalOfWhatWasPaid(): void
    {
        $this->lands(0, 'Forest', 6);
        $dead = array_map(fn (int $cost) => $this->made(0, 'Creature — Bear', '', ['manaCost' => "{{$cost}}", 'power' => '1', 'toughness' => '1'], GameObject::GRAVEYARD), [1, 2, 3]);
        $text = 'Return up to X target creature cards with total mana value X or less from your graveyard to the battlefield. They gain haste until end of turn.';
        $spell = $this->made(0, 'Sorcery', $text, ['manaCost' => '{X}'], GameObject::HAND);
        $this->refused(fn () => $this->game->cast(0, $spell, 3, $this->aim([$dead[1], $dead[2], '-'])), 'total mana value 3 or less');
        $this->game->cast(0, $spell, 3, $this->aim([$dead[0], $dead[1], '-']));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], $this->zones(...$dead));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$dead[1]], 'haste'));
    }

    public function testAsManyAsTheTotalAllows(): void
    {
        $dead = array_map(fn () => $this->made(0, 'Creature — Bear', '', ['power' => '2', 'toughness' => '2'], GameObject::GRAVEYARD), range(1, 6));
        $text = 'Return any number of target creature cards with total power 10 or less from your graveyard to the battlefield.';
        $this->refused(fn () => $this->casts($text, [...$this->aim($dead), '-', '-']), 'total power 10 or less');
        $this->casts($text, [...$this->aim(array_slice($dead, 1)), '-', '-', '-']);
        $this->assertSame([GameObject::GRAVEYARD, ...array_fill(0, 5, GameObject::BATTLEFIELD)], $this->zones(...$dead));
    }

    public function testTheXItEnteredWith(): void
    {
        $this->lands(0, 'Forest', 3);
        [$cheap, $dear] = array_map(fn (int $cost) => $this->made(1, 'Artifact', '', ['manaCost' => "{{$cost}}"]), [2, 3]);
        $this->casts("CARDNAME enters with X +1/+1 counters on it.\nWhen CARDNAME enters, destroy any number of target artifacts and/or enchantments with total mana value X or less.", x: 3, type: 'Creature — Bear', more: ['manaCost' => '{X}', 'power' => '0', 'toughness' => '0']);
        $this->assertSame('trigger', $this->game->decision(0));
        $this->restore();
        $kinds = count($this->game->triggerAwaitingTargets()['kinds']);
        $this->refused(fn () => $this->game->chooseTriggerTargets(0, array_pad($this->aim([$cheap, $dear]), $kinds, '-')), 'total mana value 3 or less');
        $this->game->chooseTriggerTargets(0, array_pad($this->aim([$dear]), $kinds, '-'));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], $this->zones($cheap, $dear));
    }

    public function testCounteredForItsOwnManaValue(): void
    {
        $this->made(1, 'Enchantment', "Whenever an opponent casts a creature spell that doesn't share a color with a creature you control, counter that spell unless that player pays {X}, where X is its mana value.");
        $this->creature(1, colors: ['G']);
        $this->lands(0, 'Forest', 3);
        $spells = [];
        foreach ([['G', '{2}'], ['R', '{1}']] as [$color, $cost]) {
            $spells[] = $this->casts('', type: 'Creature — Elf', more: ['colors' => [$color], 'manaCost' => $cost, 'power' => '1', 'toughness' => '1']);
            while ($this->game->decision(0) === 'optional_cost') {
                $this->accepts(0);
            }
        }
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], $this->zones(...$spells), 'The one that shares no color costs one more, and no land is left.');
    }

    public function testOfDifferentPlayers(): void
    {
        [$mine, $theirs, $other] = [$this->creature(0), $this->creature(1), $this->creature(1)];
        $text = "Choose two target creatures controlled by different players. Return those creatures to their owners' hands.";
        $this->refused(fn () => $this->casts($text, $this->aim([$theirs, $other])), 'different players');
        $this->casts($text, $this->aim([$theirs, $mine]));
        $this->assertSame([GameObject::HAND, GameObject::HAND, GameObject::BATTLEFIELD], $this->zones($mine, $theirs, $other));
    }

    public function testATriggerWithNoTwoThatGoTogether(): void
    {
        $text = 'When CARDNAME enters, you may exchange control of two other target creatures controlled by different players.';
        $theirs = $this->creature(1);
        $this->creature(1);
        $this->casts($text, type: 'Creature — Fox', more: ['power' => '1', 'toughness' => '1']);
        $this->assertSame(['priority', []], [$this->game->decision(0), $this->game->stack], 'Removed without asking.');
        $mine = $this->creature(0, 'Elf');
        $this->casts($text, type: 'Creature — Fox', more: ['power' => '1', 'toughness' => '1']);
        $this->assertSame('trigger', $this->game->decision(0));
        $this->restore();
        $this->refused(fn () => $this->game->chooseTriggerTargets(0, $this->aim([$theirs, $theirs + 1])), 'different players');
        $this->game->chooseTriggerTargets(0, $this->aim([$mine, $theirs]));
        $this->settle();
        $this->accepts(0);
        $this->assertSame([1, 0], [$this->game->objects[$mine]->controller, $this->game->objects[$theirs]->controller]);
    }

    public function testAnExchangeForSomethingNoDearer(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of your upkeep, you may exchange control of target nonland permanent you control and target nonland permanent an opponent controls with equal or lesser mana value.');
        $mine = $this->creature(0, more: ['manaCost' => '{3}']);
        [$cheap, $dear] = [$this->creature(1, more: ['manaCost' => '{2}']), $this->creature(1, more: ['manaCost' => '{4}'])];
        $this->passUntil(Step::Upkeep, 3);
        $this->assertSame('trigger', $this->game->decision(0));
        $this->refused(fn () => $this->game->chooseTriggerTargets(0, $this->aim([$mine, $dear])), 'equal or lesser mana value');
        $this->game->chooseTriggerTargets(0, $this->aim([$mine, $cheap]));
        $this->settle();
        $this->accepts(0, 'decline');
        $this->assertSame([0, 1], [$this->game->objects[$mine]->controller, $this->game->objects[$cheap]->controller]);
    }

    public function testCountersForAnotherOfTheSameController(): void
    {
        [$mine, $theirs, $other] = [$this->creature(0), $this->creature(1), $this->creature(1)];
        $this->casts('Put two +1/+1 counters on target creature.', $this->aim([$theirs]));
        $text = 'Move a +1/+1 counter from target creature onto another target creature with the same controller.';
        $this->refused(fn () => $this->casts($text, $this->aim([$theirs, $mine])), 'same controller');
        $this->casts($text, $this->aim([$theirs, $other]));
        $this->assertSame([2, 3, 3], array_map($this->toughness(...), [$mine, $theirs, $other]));
    }

    public function testEveryoneChangesSidesForATurn(): void
    {
        [$big, $small, $mine] = [$this->creature(1, more: ['power' => '4']), $this->creature(1), $this->creature(0, more: ['power' => '5'])];
        $this->game->objects[$big]->tapped = true;
        $this->game->objects[$mine]->tapped = true;
        $this->casts('Gain control of all creatures with power 4 or greater until end of turn. Untap those creatures. They gain haste until end of turn.');
        $this->assertSame([0, 1, 0], array_map(fn (int $id) => $this->game->objects[$id]->controller, [$big, $small, $mine]));
        $this->assertSame([false, true, false, true], [$this->game->objects[$big]->tapped, $this->game->hasKeyword($this->game->objects[$big], 'haste'), $this->game->objects[$mine]->tapped, $this->game->hasKeyword($this->game->objects[$mine], 'haste')]);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame(1, $this->game->objects[$big]->controller);
    }

    public function testLikeWhatItIsAttachedTo(): void
    {
        $banner = $this->made(0, 'Artifact — Equipment', "Creatures that share a color with equipped creature get +1/+1.\nCreatures that share a creature type with equipped creature get +1/+1.\nEquip {0}");
        [$bearer, $color, $kind, $none] = [$this->creature(0, colors: ['W']), $this->creature(1, 'Elf', ['W']), $this->creature(1, colors: ['B']), $this->creature(0, 'Elf', ['B'])];
        $this->assertSame([2, 2, 2, 2], array_map($this->power(...), [$bearer, $color, $kind, $none]));
        $this->game->activate(0, $banner, 0, $this->aim([$bearer]));
        $this->settle();
        $this->assertSame([4, 3, 3, 2], array_map($this->power(...), [$bearer, $color, $kind, $none]));
    }
}
