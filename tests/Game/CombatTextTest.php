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
use MTGPocket\Tutorial\PracticeBot;

/**
 * Who can't attack or block, who must, and what it costs.
 *
 * @covers \MTGPocket\Game\Combat
 * @covers \MTGPocket\Game\CombatText
 * @covers \MTGPocket\Game\DescribedText
 */
final class CombatTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** @param array<int, int|string> $targets */
    private function casts(string $text, array $targets = []): void
    {
        $spell = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    /** @param array $more */
    private function creature(int $seat, string $text = '', array $more = [], string $type = 'Creature — Bear'): int
    {
        return $this->made($seat, $type, $text, $more);
    }

    private function toCombat(): void
    {
        foreach ($this->game->objects as $object) {
            $object->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->restore();
    }

    /** @param int[] $attackers */
    private function attack(array $attackers): void
    {
        $this->toCombat();
        $this->game->declareAttackers(0, $attackers);
        $this->settle();
        $this->passUntil(Step::DeclareBlockers);
        $this->restore();
    }

    private function canBlock(int $blocker, int $attacker): bool
    {
        return $this->game->canBlock($this->game->objects[$blocker], $this->game->objects[$attacker]);
    }

    /**
     * @dataProvider evasions
     *
     * @param array{0: string, 1: array, 2?: string} $can A creature that can block it: its text, card and type.
     * @param array{0: string, 1: array, 2?: string} $not One that can't.
     */
    public function testOnlySomeCreaturesCanBlockIt(string $text, array $can, array $not): void
    {
        $attacker = $this->creature(0, $text);
        [$can, $not] = [$this->creature(1, ...$can), $this->creature(1, ...$not)];
        $this->attack([$attacker]);
        $this->assertSame([true, false], [$this->canBlock($can, $attacker), $this->canBlock($not, $attacker)]);
    }

    public static function evasions(): array
    {
        $small = ['', ['power' => '1']];
        $big = ['', ['power' => '4']];

        return [
            'except by a keyword' => ['This creature can\'t be blocked except by creatures with haste.', ['Haste', []], $small],
            'by a type or a color' => ['This creature can\'t be blocked except by artifact creatures and/or red creatures.', ['', ['colors' => ['R']]], $small],
            'by tokens' => ['This creature can\'t be blocked by enchantment creatures.', $small, ['', [], 'Enchantment Creature — God']],
            'by power' => ['This creature can\'t block or be blocked by creatures with power 2 or greater.', $small, $big],
            'as long as it is small' => ['This creature can\'t be blocked by creatures with power 3 or greater.', $small, $big],
        ];
    }

    public function testWhatItCannotBlock(): void
    {
        [$human, $golem, $bear] = [$this->creature(0, '', [], 'Creature — Human'), $this->creature(0, '', [], 'Artifact Creature — Golem'), $this->creature(0, '', ['power' => '3'])];
        $coward = $this->creature(1, "This creature can't block Humans.\nThis creature can't block artifact creatures.");
        $brave = $this->creature(1, 'This creature can\'t block or be blocked by creatures with power 3 or greater.');
        $this->attack([$human, $golem, $bear]);
        $this->assertSame([false, false, true], array_map(fn (int $attacker) => $this->canBlock($coward, $attacker), [$human, $golem, $bear]));
        $this->assertSame([true, true, false], array_map(fn (int $attacker) => $this->canBlock($brave, $attacker), [$human, $golem, $bear]));
    }

    public function testUntilEndOfTurn(): void
    {
        [$attacker, $blocker, $hasty] = [$this->creature(0), $this->creature(1), $this->creature(1, 'Haste')];
        $this->casts('Target creature gets +1/+0 until end of turn and can\'t be blocked this turn except by creatures with haste.', [$attacker]);
        $this->assertSame(3, $this->game->power($this->game->objects[$attacker]));
        $this->attack([$attacker]);
        $this->assertSame([false, true], [$this->canBlock($blocker, $attacker), $this->canBlock($hasty, $attacker)]);
        $this->game->declareBlockers(1, []);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([], preg_grep('/block/', $this->game->keywords($this->game->objects[$attacker])));
    }

    public function testAGroupThatCannotBlockThisTurn(): void
    {
        [$attacker, $small, $large, $mine] = [$this->creature(0), $this->creature(1), $this->creature(1, '', ['power' => '4']), $this->creature(0)];
        $this->casts('Creatures with power 3 or less can\'t block this turn.');
        $this->attack([$attacker]);
        $this->assertSame([false, true], [$this->canBlock($small, $attacker), $this->canBlock($large, $attacker)]);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$mine], "can't block"), 'Everyone\'s creatures.');
    }

    public function testOneItNeedNotChoose(): void
    {
        [$attacker, $blocker] = [$this->creature(0), $this->creature(1)];
        $this->casts('Up to one target creature can\'t block this turn.', [$blocker]);
        $this->casts('Up to one target creature can\'t block this turn.', ['-']);
        $this->attack([$attacker]);
        $this->assertFalse($this->canBlock($blocker, $attacker));
    }

    public function testAnAuraWithABonusToo(): void
    {
        [$bear, $other] = [$this->creature(1), $this->creature(0)];
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +2/+1 and can't block.", [], GameObject::HAND);
        $this->game->cast(0, $aura, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame(4, $this->game->power($this->game->objects[$bear]));
        $this->attack([$other]);
        $this->assertFalse($this->canBlock($bear, $other));
    }

    public function testCreaturesThatCannotAttackYou(): void
    {
        $this->made(1, 'Enchantment', 'Creatures without flying can\'t attack you.');
        [$walker, $flier, $theirs] = [$this->creature(0, 'Haste'), $this->creature(0, 'Flying, haste'), $this->creature(1)];
        $this->assertSame([$flier], $this->game->attackCandidates());
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$theirs], "can't attack"), 'Its own controller\'s creatures can.');
        $this->casts('Target creature gains flying until end of turn.', [$walker]);
        $this->assertSame([$walker, $flier], $this->game->attackCandidates(), 'It asks for the keyword as it is now.');
    }

    public function testAskingForPowerDoesNotWaitForItself(): void
    {
        $this->made(0, 'Enchantment', "Creatures you control with power 4 or greater can't be blocked.\nCreatures you control with flying get +2/+0.\nCreatures you control with power 4 or greater have flying.");
        [$bear, $flier] = [$this->creature(0), $this->creature(0, 'Flying')];
        $has = fn (int $id) => [$this->game->power($this->game->objects[$id]), $this->game->hasKeyword($this->game->objects[$id], "can't be blocked")];
        $this->assertSame([[2, false], [4, true]], [$has($bear), $has($flier)]);
        $this->casts('Target creature gets +2/+0 until end of turn.', [$bear]);
        $this->assertTrue($has($bear)[1]);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'flying'));
    }

    public function testUnlessItsPowerIsEnough(): void
    {
        $bear = $this->creature(0, "Haste\nThis creature can't attack or block unless its power is 4 or greater.");
        $this->assertSame([], $this->game->attackCandidates());
        $this->casts('Target creature gets +2/+0 until end of turn.', [$bear]);
        $this->assertSame([$bear], $this->game->attackCandidates());
    }

    public function testBonusesForWhoeverControlsThem(): void
    {
        $this->made(0, 'Enchantment', "Black creatures get +1/+1 and have menace.\nCreatures your opponents control with flying get -1/-0.");
        [$black, $flier, $plain, $mine] = [$this->creature(1, '', ['colors' => ['B']]), $this->creature(1, 'Flying'), $this->creature(1), $this->creature(0, 'Flying', ['colors' => ['B']])];
        $power = fn (int $id) => $this->game->power($this->game->objects[$id]);
        $this->assertSame([3, 1, 2, 3], array_map($power, [$black, $flier, $plain, $mine]));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$black], 'menace'));
    }

    public function testTheEnchantedCreatureThatCannotAttackYou(): void
    {
        [$mine, $theirs] = [$this->creature(0), $this->creature(1)];
        foreach ([$mine, $theirs] as $bear) {
            $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +2/+2, has flying, and can't attack you or planeswalkers you control.", [], GameObject::HAND);
            $this->game->cast(0, $aura, 0, ["o:{$bear}"]);
            $this->settle();
        }
        $this->assertSame([false, true], array_map(fn (int $id) => $this->game->hasKeyword($this->game->objects[$id], "can't attack"), [$mine, $theirs]));
        $this->assertSame(4, $this->game->power($this->game->objects[$mine]));
    }

    public function testThoseCreaturesAndGoadedOnes(): void
    {
        $this->made(0, 'Enchantment', "Goaded creatures your opponents control can't block.");
        [$attacker, $one, $two] = [$this->creature(0), $this->creature(1), $this->creature(1)];
        $this->casts('Goad target creature an opponent controls.', [$one]);
        $this->casts('Creatures your opponents control get +1/+0 until end of turn. Those creatures gain reach until end of turn.');
        $this->assertSame([3, true], [$this->game->power($this->game->objects[$two]), $this->game->hasKeyword($this->game->objects[$two], 'reach')]);
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$attacker], 'reach'));
        $this->attack([$attacker]);
        $this->assertSame([false, true], [$this->canBlock($one, $attacker), $this->canBlock($two, $attacker)]);
    }

    public function testPayingToAttack(): void
    {
        $this->made(1, 'Enchantment', 'Creatures can\'t attack you unless their controller pays {2} for each creature they control that\'s attacking you.');
        [$one, $two, $forced] = [$this->creature(0), $this->creature(0), $this->creature(0, 'This creature attacks each combat if able.')];
        $lands = $this->lands(0, 'Forest', 3);
        $this->toCombat();
        $this->assertSame('{2}{2}', $this->game->combatCost([$one, $two], 'attack'));
        try {
            $this->game->declareAttackers(0, [$one, $two]);
            $this->fail('Three lands do not pay {4}.');
        } catch (GameException $e) {
            $this->assertStringContainsString('cannot pay', $e->getMessage());
        }
        $this->assertSame([], $this->game->attackers);
        $this->game->declareAttackers(0, [$one]);
        $this->assertSame([$one], array_keys($this->game->attackers), 'What must attack if able need not pay (rule 508.1d).');
        $this->assertCount(2, array_filter($lands, fn (int $id) => $this->game->objects[$id]->tapped));
        $this->assertFalse($this->game->objects[$forced]->tapped);
    }

    public function testTwoSourcesAddUpAndOneCounts(): void
    {
        $this->made(1, 'Enchantment', 'Creatures can\'t attack you unless their controller pays {2} for each creature they control that\'s attacking you.', ['name' => 'Tax']);
        $this->made(1, 'Enchantment', 'Creatures can\'t attack you or planeswalkers you control unless their controller pays {X} for each of those creatures, where X is the number of enchantments you control.');
        $bear = $this->creature(0);
        $this->assertSame('{2}{2}', $this->game->combatCost([$bear], 'attack'));
        $this->made(1, 'Enchantment');
        $this->assertSame('{2}{3}', $this->game->combatCost([$bear], 'attack'));
    }

    public function testAnAttackerThatTapsMakesNoManaForIt(): void
    {
        $this->made(1, 'Enchantment', 'Creatures can\'t attack you unless their controller pays {1} for each of those creatures.');
        [$elf, $guard] = [$this->creature(0, '{T}: Add {G}.'), $this->creature(0, "Vigilance\n{T}: Add {G}.")];
        $this->toCombat();
        $this->assertFalse($this->game->canPayCombat(0, [$elf], 'attack') && $this->game->canPayCombat(0, [$elf, $guard], 'attack'));
        $this->assertTrue($this->game->canPayCombat(0, [$elf], 'attack'), 'The other one pays.');
    }

    public function testPayingToBlockAndAttackOnItsOwn(): void
    {
        [$attacker, $behemoth] = [$this->creature(0), $this->creature(1, 'This creature can\'t attack or block unless you pay {2}.')];
        $this->attack([$attacker]);
        $this->assertTrue($this->canBlock($behemoth, $attacker));
        $this->assertFalse($this->game->canPayCombat(1, [$behemoth], 'block'));
        $lands = $this->lands(1, 'Forest', 2);
        $this->game->declareBlockers(1, [$behemoth => $attacker]);
        $this->assertCount(2, array_filter($lands, fn (int $id) => $this->game->objects[$id]->tapped));
    }

    public function testThePracticeBotAttacksWithWhatItCanPayFor(): void
    {
        $this->made(1, 'Enchantment', 'Creatures can\'t attack you unless their controller pays {2} for each creature they control that\'s attacking you.');
        [$small, $large] = [$this->creature(0), $this->creature(0, '', ['power' => '5', 'toughness' => '5'])];
        $this->lands(0, 'Forest', 3);
        $this->toCombat();
        PracticeBot::act($this->game, 0);
        $this->assertSame([$large], array_keys($this->game->attackers));
    }

    public function testBlocksIfAble(): void
    {
        [$menace, $flier, $plain] = [$this->creature(0, 'Menace'), $this->creature(0, 'Flying'), $this->creature(0)];
        $screen = $this->creature(1, 'This creature blocks each combat if able.');
        $this->attack([$menace, $flier, $plain]);
        $this->game->declareBlockers(1, []);
        $this->assertSame([$screen => $plain], $this->game->blockers);
    }

    public function testBlocksThisTurnIfAble(): void
    {
        [$attacker, $blocker, $other] = [$this->creature(0), $this->creature(1), $this->creature(1)];
        $this->casts('Target creature blocks this turn if able.', [$blocker]);
        $this->attack([$attacker]);
        $this->game->declareBlockers(1, []);
        $this->assertSame([$blocker => $attacker], $this->game->blockers);
        $this->assertArrayNotHasKey($other, $this->game->blockers);
    }

    public function testAttackersThatChooseWhatBlocksThem(): void
    {
        $attacker = $this->creature(0, 'Whenever this creature attacks, target creature defending player controls blocks it this combat if able.');
        [$blocker] = [$this->creature(1), $this->creature(1)];
        $this->toCombat();
        $this->game->declareAttackers(0, [$attacker]);
        $this->game->chooseTriggerTargets(0, ["o:{$blocker}"]);
        $this->settle();
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, []);
        $this->assertSame([$blocker => $attacker], $this->game->blockers);
    }

    public function testOnlyManaAbilitiesAreLeft(): void
    {
        $elf = $this->creature(0, "{T}: Add {G}.\n{0}: You gain 1 life.");
        $pinger = $this->creature(0, '{0}: You gain 1 life.');
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant permanent\nEnchanted permanent can't attack or block, and its activated abilities can't be activated unless they're mana abilities.", [], GameObject::HAND);
        $this->game->cast(0, $aura, 0, ["o:{$elf}"]);
        $this->settle();
        $this->game->objects[$elf]->sick = false;
        $this->assertArrayHasKey($elf, $this->game->manaSources(0));
        $this->game->activate(0, $pinger, 0);
        $this->settle();
        $this->expectException(GameException::class);
        $this->game->activate(0, $elf, 0);
    }

    public function testAttackingAloneAndItsShortName(): void
    {
        $prowler = $this->made(0, 'Legendary Creature — Orc', "Zurgo can't be blocked as long as it's attacking alone.", ['name' => 'Zurgo Alone']);
        $friend = $this->creature(0);
        $wall = $this->creature(1);
        $this->attack([$prowler]);
        $this->assertFalse($this->canBlock($wall, $prowler));
        $this->newGame();
        $prowler = $this->made(0, 'Legendary Creature — Orc', "Zurgo can't be blocked as long as it's attacking alone.", ['name' => 'Zurgo Alone']);
        [$friend, $wall] = [$this->creature(0), $this->creature(1)];
        $this->attack([$prowler, $friend]);
        $this->assertTrue($this->canBlock($wall, $prowler));
    }

    public function testPlayersSeeTheCardsOwnWords(): void
    {
        $card = new CardDefinition(['name' => 'Words', 'type' => 'Creature — Bear', 'power' => '2', 'toughness' => '2', 'manaCost' => '{1}', 'text' => "Whenever you scry, this creature gets +1/+0 until end of turn and can't be blocked this turn.\n{1}: This creature can't be blocked this turn except by creatures with haste.\nWhen this creature enters, imagine something."]);
        $this->assertSame("Whenever you scry, CARDNAME gets +1/+0 until end of turn and can't be blocked this turn.", $card->triggered[0]['text']);
        $this->assertStringContainsString("can't be blocked this turn except by creatures with haste", $card->activated[0]['text']);
        $this->assertCount(1, $card->unsupported);
        $this->assertStringNotContainsString('zr', json_encode([$card->triggered, $card->activated, $card->unsupported], JSON_THROW_ON_ERROR));
    }

    /** @dataProvider unread */
    public function testWhatItDoesNotKnowStaysUnread(string $type, string $text): void
    {
        $card = new CardDefinition(['name' => 'Unread', 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '1', 'toughness' => '1'] : []));
        $this->assertNotSame([], $card->unsupported);
        $this->assertStringNotContainsString('zr', implode($card->unsupported));
    }

    public static function unread(): array
    {
        return [
            ['Creature — Bear', "This creature can't be blocked by creatures that don't have a name."],
            ['Creature — Bear', "This creature can't attack unless you return an enchantment you control to its owner's hand."],
            ['Enchantment', 'Each opponent must attack you with at least one creature each combat if able.'],
            ['Creature — Bear', "When this creature enters, target creature can't block for as long as you control this creature."],
            ['Instant', "Creatures controlled by that player can't block this turn."],
        ];
    }
}
