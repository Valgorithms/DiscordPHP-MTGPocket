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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Who is handed what: gifts, and what follows them, spells that change hands, all of one's creatures for another's,
 * and what someone controls but doesn't own.
 *
 * @covers \MTGPocket\Game\Control
 * @covers \MTGPocket\Game\ControlText
 */
final class HandingOverTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function creature(int $seat, string $text = '', array $more = [], string $type = 'Creature — Bear'): int
    {
        return $this->made($seat, $type, $text, $more);
    }

    /** @param array<int|string> $targets */
    private function aim(array $targets): array
    {
        return array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets);
    }

    /** @param array<int|string> $targets */
    private function casts(string $text, array $targets = [], int $seat = 0, string $type = 'Instant'): int
    {
        $spell = $this->made($seat, $type, $text, [], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $spell, 0, $this->aim($targets));

        return $spell;
    }

    /** @param array<int|string> $targets */
    private function resolves(string $text, array $targets = [], int $seat = 0): void
    {
        $this->casts($text, $targets, $seat);
        $this->settle();
    }

    private function answers(string $option, int $seat = 0): void
    {
        $this->assertSame('optional_cost', $this->game->decision($seat));
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    /** @return int[] */
    private function controllers(int ...$ids): array
    {
        return array_map(fn (int $id) => $this->game->objects[$id]->controller, $ids);
    }

    private function tokens(int $seat): int
    {
        return count(array_filter($this->game->objects, fn (GameObject $o) => $o->definition()->isToken() && $o->zone === GameObject::BATTLEFIELD && $o->controller === $seat));
    }

    public function testAGiftAndWhatFollowsIt(): void
    {
        $merchant = $this->creature(0, '{0}: Target opponent gains control of another target permanent you control. If they do, you draw a card.');
        $gift = $this->creature(0);
        $hand = count($this->game->players[0]->hand);
        $this->game->activate(0, $merchant, 0, $this->aim(['p:1', $gift]));
        $this->settle();
        $this->assertSame([1, $hand + 1], [...$this->controllers($gift), count($this->game->players[0]->hand)]);
        // Gone before it resolves: nobody gained control of it.
        $other = $this->creature(0);
        $this->game->activate(0, $merchant, 0, $this->aim(['p:1', $other]));
        $this->casts('Destroy target creature.', [$other]);
        $this->settle();
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
    }

    public function testAGiftThatIsOffered(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of combat on your turn, you may have target opponent gain control of target permanent you control. When you do, create a 1/1 white Ally creature token. Put a +1/+1 counter on that token for each permanent you own that your opponents control.');
        [$gift, $before] = [$this->creature(0), $this->creature(0)];
        $this->resolves('Target opponent gains control of target creature you control.', ['p:1', $before]);
        $this->passUntil(Step::BeginCombat);
        $this->game->chooseTriggerTargets(0, $this->aim(['p:1', $gift]));
        $this->restore();
        $this->settle();
        $this->answers('accept');
        $this->assertSame([1], $this->controllers($gift));
        $token = current(array_filter($this->game->objects, fn (GameObject $o) => $o->definition()->isToken()));
        $this->assertSame(3, $this->game->power($token), 'Two creatures of yours are theirs now.');
    }

    public function testAGiftThatIsDeclined(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of combat on your turn, you may have target opponent gain control of target permanent you control. When you do, create a 1/1 white Ally creature token.');
        $gift = $this->creature(0);
        $this->passUntil(Step::BeginCombat);
        $this->game->chooseTriggerTargets(0, $this->aim(['p:1', $gift]));
        $this->settle();
        $this->answers('decline');
        $this->assertSame([0, 0], [...$this->controllers($gift), $this->tokens(0)]);
    }

    public function testASpellChangesHands(): void
    {
        $artifact = $this->casts('{T}: Add {C}.', [], 0, 'Artifact');
        $this->casts('Gain control of target noncreature spell. You may choose new targets for it.', ['s:'.end($this->game->stack)['id']], 1);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 1, 0], [$this->zone($artifact), ...$this->controllers($artifact), $this->game->objects[$artifact]->owner]);
        // A spell that says `you` means its new controller, and goes to its owner's graveyard.
        [$mine, $theirs] = [count($this->game->players[0]->hand), count($this->game->players[1]->hand)];
        $this->game->priority = 0;
        $draws = $this->casts('Draw two cards.');
        $this->casts('Gain control of target noncreature spell. You may choose new targets for it.', ['s:'.end($this->game->stack)['id']], 1);
        $this->settle();
        $this->assertSame([$mine, $theirs + 2], [count($this->game->players[0]->hand), count($this->game->players[1]->hand)]);
        $this->assertContains($draws, $this->game->players[0]->graveyard);
    }

    public function testASpellThatChangesHandsIsAimedAnew(): void
    {
        [$mine, $theirs] = [$this->creature(0), $this->creature(1)];
        $this->casts('Destroy target creature.', [$theirs]);
        $this->casts('Gain control of target noncreature spell. You may choose new targets for it.', ['s:'.end($this->game->stack)['id']], 1);
        $this->resolveOne();
        $this->assertSame('trigger', $this->game->decision(1), 'Its new controller chooses.');
        $this->restore();
        $this->game->chooseTriggerTargets(1, ["o:{$mine}"]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($mine), $this->zone($theirs)]);
    }

    public function testAsLongAsItIsEnchanted(): void
    {
        $matriarch = $this->creature(0, '{0}: Gain control of target creature for as long as that creature is enchanted.');
        [$plain, $enchanted] = [$this->creature(1), $this->creature(1)];
        $aura = $this->made(1, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +1/+1.");
        $this->game->objects[$aura]->attachedTo = $enchanted;
        foreach ([$plain, $enchanted] as $target) {
            $this->game->activate(0, $matriarch, 0, $this->aim([$target]));
            $this->settle();
        }
        $this->assertSame([1, 0], $this->controllers($plain, $enchanted));
        $this->restore();
        $this->resolves('Destroy target enchantment.', [$aura]);
        $this->assertSame([1], $this->controllers($enchanted));
    }

    public function testAsLongAsYouControlWhatTookIt(): void
    {
        $willbreaker = $this->creature(0, 'Whenever a creature an opponent controls becomes the target of a spell or ability you control, gain control of that creature for as long as you control CARDNAME.');
        $theirs = $this->creature(1);
        $this->resolves('Untap target creature.', [$theirs]);
        $this->assertSame([0], $this->controllers($theirs));
        $this->resolves('Destroy target creature.', [$willbreaker], 1);
        $this->assertSame([1], $this->controllers($theirs));
    }

    public function testEveryoneChangesSides(): void
    {
        [$mine, $theirs, $land] = [$this->creature(0), $this->creature(1), $this->made(1, 'Land')];
        $this->game->objects[$theirs]->tapped = true;
        $this->resolves('You and target opponent each gain control of all creatures the other controls until end of turn. Untap those creatures. Those creatures gain haste until end of turn.', ['p:1']);
        $this->assertSame([1, 0, 1], $this->controllers($mine, $theirs, $land));
        $this->assertSame([false, true], [$this->game->objects[$theirs]->tapped, $this->game->hasKeyword($this->game->objects[$theirs], 'haste')]);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([0, 1, 1], $this->controllers($mine, $theirs, $land));
    }

    public function testWhoeverHasTheMost(): void
    {
        $renegade = $this->creature(0, 'At the beginning of your upkeep, if a player controls more Wizards than each other player, the player who controls the most Wizards gains control of CARDNAME.');
        $this->creature(1, type: 'Creature — Human Wizard');
        $mine = $this->creature(0, type: 'Creature — Elf Wizard');
        $this->passUntil(Step::Draw, 3);
        $this->assertSame([0], $this->controllers($renegade), 'As many.');
        $this->resolves('Destroy target creature.', [$mine]);
        $this->passUntil(Step::Draw, 5);
        $this->assertSame([1], $this->controllers($renegade));
    }

    public function testWhoeverIsLowestAndAChoiceWhenTied(): void
    {
        $keeper = $this->creature(0, 'At the beginning of your upkeep, the player with the lowest life total gains control of CARDNAME. If two or more players are tied for lowest life total, you choose one of them, and that player gains control of CARDNAME.');
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->answers('accept');
        $this->assertSame([1], $this->controllers($keeper));
        $this->game->players[0]->life = 5;
        $this->passUntil(Step::Draw, 4);
        $this->assertSame([0], $this->controllers($keeper), 'Its controller has more life now.');
    }

    public function testWhoeverHitsYouTakesIt(): void
    {
        $zone = $this->made(1, 'Land', 'Whenever a creature deals combat damage to you, that creature\'s controller gains control of CARDNAME.');
        $ball = $this->made(1, 'Artifact', 'Whenever you\'re dealt combat damage, the attacking player gains control of CARDNAME and untaps it.');
        $this->game->objects[$ball]->tapped = true;
        $thief = $this->made(0, 'Enchantment', 'Whenever an opponent gains control of a permanent from you, you create a Treasure token.');
        $bear = $this->creature(0);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$bear]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([0, 0, 0], $this->controllers($zone, $ball, $thief));
        $this->assertFalse($this->game->objects[$ball]->tapped);
        $this->assertSame(0, $this->tokens(0), 'Nobody took anything of yours.');
        $this->resolves('Gain control of target artifact.', [$ball], 1);
        $this->assertSame(1, $this->tokens(0));
    }

    public function testWhatWasAttachedToIt(): void
    {
        [$bearer, $sword, $other] = [$this->creature(1), $this->made(1, 'Artifact — Equipment', 'Equip {1}'), $this->made(1, 'Artifact — Equipment', 'Equip {1}')];
        $this->game->objects[$sword]->attachedTo = $bearer;
        $this->resolves('Destroy target creature. You gain control of all Equipment that were attached to it.', [$bearer]);
        $this->assertSame([GameObject::GRAVEYARD, 0, 1], [$this->zone($bearer), ...$this->controllers($sword, $other)]);
    }

    public function testAllOfItAtTheNextCombat(): void
    {
        $theirs = $this->creature(1, more: ['toughness' => '5']);
        $this->game->objects[$theirs]->tapped = true;
        $this->resolves('CARDNAME deals 4 damage to target creature an opponent controls. At the beginning of the next combat this turn, gain control of that creature until end of turn. Untap it. It gains haste until end of turn.', [$theirs]);
        $this->assertSame([1, true], [...$this->controllers($theirs), $this->game->objects[$theirs]->tapped], 'Not yet.');
        $this->passUntil(Step::DeclareAttackers);
        $this->assertSame([0, false], [...$this->controllers($theirs), $this->game->objects[$theirs]->tapped]);
        $this->game->declareAttackers(0, [$theirs]);
        $this->assertArrayHasKey($theirs, $this->game->attackers);
    }

    public function testWhatYouControlButDontOwn(): void
    {
        $this->made(0, 'Enchantment', "Creatures you control but don't own get +2/+2.\nWhenever a creature you control but don't own dies, you gain 3 life.");
        [$mine, $theirs, $back] = [$this->creature(0), $this->creature(1), $this->creature(0)];
        $this->resolves('Gain control of target creature.', [$theirs]);
        $this->resolves('Gain control of target creature.', [$back], 1);
        $this->assertSame([2, 4, 2], array_map(fn (int $id) => $this->game->power($this->game->objects[$id]), [$mine, $theirs, $back]));
        $life = $this->life(0);
        $this->resolves('Destroy target creature.', [$mine]);
        $this->assertSame($life, $this->life(0));
        $this->resolves('Destroy target creature.', [$theirs]);
        $this->assertSame($life + 3, $this->life(0));
        $this->resolves("Gain control of target permanent you own but don't control.", [$back]);
        $this->assertSame([0], $this->controllers($back));
        $this->expectException(\MTGPocket\Game\GameException::class);
        $this->resolves("Gain control of target permanent you own but don't control.", [$this->creature(1)]);
    }

    public function testLongerForAGreaterOne(): void
    {
        $text = 'Gain control of target creature until end of turn. If you control a Villain with greater mana value than that creature, gain control of that creature until the end of your next turn instead.';
        $this->creature(0, more: ['manaCost' => '{3}'], type: 'Creature — Villain');
        [$cheap, $dear] = [$this->creature(1, more: ['manaCost' => '{2}']), $this->creature(1, more: ['manaCost' => '{3}'])];
        $this->resolves($text, [$cheap]);
        $this->resolves($text, [$dear]);
        $this->assertSame([0, 0], $this->controllers($cheap, $dear));
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([0, 1], $this->controllers($cheap, $dear));
        $this->passUntil(Step::Upkeep, 4);
        $this->assertSame([1, 1], $this->controllers($cheap, $dear));
    }

    public function testAsManyCardsAsLifeWasLost(): void
    {
        [$this->game->players[0]->life, $this->game->players[1]->life] = [10, 7];
        $text = 'You may exchange life totals with target opponent. If you lost life this way, draw that many cards.';
        $hand = count($this->game->players[0]->hand);
        $this->resolves($text, ['p:1']);
        $this->answers('accept');
        $this->assertSame([7, 10, $hand + 3], [$this->life(0), $this->life(1), count($this->game->players[0]->hand)]);
        $this->resolves($text, ['p:1']);
        $this->answers('accept');
        $this->assertSame([10, 7, $hand + 3], [$this->life(0), $this->life(1), count($this->game->players[0]->hand)]);
    }

    public function testWhatIsEnchantedIsBorrowedAndUntapped(): void
    {
        $theirs = $this->creature(1);
        $fugue = $this->made(0, 'Enchantment — Aura', "Enchant permanent\nAt the beginning of your upkeep, gain control of enchanted permanent until end of turn. Untap that permanent. It gains haste until end of turn.");
        $this->game->objects[$fugue]->attachedTo = $theirs;
        $this->passUntil(Step::Upkeep, 3);
        $this->game->objects[$theirs]->tapped = true;
        $this->settle();
        $creature = $this->game->objects[$theirs];
        $this->assertSame([0, false, true], [$creature->controller, $creature->tapped, $this->game->hasKeyword($creature, 'haste')]);
    }

    public function testAsMuchEnergy(): void
    {
        $this->creature(0);
        $this->creature(0);
        $this->resolves('You get an amount of {E} equal to the number of creatures you control.');
        $this->assertSame(2, $this->game->players[0]->energy);
    }
}
