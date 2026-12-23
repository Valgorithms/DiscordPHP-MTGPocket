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
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Game\TextParser;

/**
 * What spells and abilities do later: at the next end step, upkeep or combat, or whenever something happens this turn.
 *
 * @covers \MTGPocket\Game\Later
 * @covers \MTGPocket\Game\LaterText
 */
final class LaterTextTest extends GameTestCase
{
    private const string FLICKER = 'Exile target creature. Return that card to the battlefield under its owner\'s control at the beginning of the next end step.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** @param int[] $targets */
    private function casts(string $text, array $targets = [], string $type = 'Instant', int $seat = 0): int
    {
        $spell = $this->made($seat, $type, $text, [], GameObject::HAND);
        $this->game->cast($seat, $spell, 0, array_map(fn (int $target) => "o:{$target}:{$this->game->objects[$target]->incarnation}", $targets));
        $this->settle();

        return $spell;
    }

    /** To a step, with the game saved and loaded on the way and what has triggered there resolved. */
    private function until(Step $step, ?int $turn = null): void
    {
        $this->restore();
        $this->passUntil($step, $turn);
        $this->restore();
        $this->settle();
    }

    /**
     * @param int[]           $attackers
     * @param array<int, int> $blocks
     */
    private function attack(array $attackers, array $blocks = []): void
    {
        foreach ($this->game->objects as $object) {
            $object->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $attackers);
        $this->settle();
        if ($blocks !== []) {
            $this->passUntil(Step::DeclareBlockers);
            $this->game->declareBlockers(1, $blocks);
            $this->settle();
        }
    }

    /** @return int[] Tokens on the battlefield. */
    private function tokens(): array
    {
        return array_keys(array_filter($this->game->objects, fn (GameObject $o) => $o->zone === GameObject::BATTLEFIELD && $o->definition()->isToken()));
    }

    public function testACardExiledByASpellComesBackAtTheNextEndStep(): void
    {
        $bear = $this->made(1, 'Creature — Bear');
        $this->casts(self::FLICKER, [$bear]);
        $this->assertSame(GameObject::EXILE, $this->zone($bear));
        $this->until(Step::End);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->assertSame(1, $this->game->objects[$bear]->controller);
        $this->assertSame([], $this->game->later);
    }

    public function testACardOnALineOfItsOwnComesBackWithACounter(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $this->casts("Exile target creature.\nAt the beginning of the next end step, return that card to the battlefield under its owner's control with a +1/+1 counter on it.", [$bear]);
        $this->until(Step::End);
        $this->assertSame(1, $this->game->objects[$bear]->counters['+1/+1'] ?? 0);
    }

    public function testATokenExiledDoesNotComeBack(): void
    {
        $this->casts('Create a 1/1 white Soldier creature token.');
        [$soldier] = $this->tokens();
        $this->casts(self::FLICKER, [$soldier]);
        $this->until(Step::End);
        $this->assertSame([], $this->tokens());
    }

    public function testACardThatHasLeftExileSinceDoesNotComeBack(): void
    {
        $bear = $this->made(1, 'Creature — Bear');
        $this->casts(self::FLICKER, [$bear]);
        $move = new \ReflectionMethod(Game::class, 'moveTo');
        $move->invoke($this->game, $this->game->objects[$bear], GameObject::GRAVEYARD);
        $this->until(Step::End);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
    }

    public function testBothOfTwoTargetsComeBack(): void
    {
        [$bear, $elf] = [$this->made(0, 'Creature — Bear'), $this->made(0, 'Creature — Elf')];
        $this->casts("Exile up to two target creatures you control. Return those cards to the battlefield under their owner's control at the beginning of the next end step.", [$bear, $elf]);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], [$this->zone($bear), $this->zone($elf)]);
        $this->until(Step::End);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($bear), $this->zone($elf)]);
    }

    public function testUnderYourControlIsUnderYours(): void
    {
        $bear = $this->made(1, 'Creature — Bear');
        $this->casts('Exile target creature. Return it to the battlefield tapped under your control at the beginning of the next end step.', [$bear]);
        $this->until(Step::End);
        $this->assertSame([0, true], [$this->game->objects[$bear]->controller, $this->game->objects[$bear]->tapped]);
    }

    public function testDeclinedNothingIsExiledOrSacrificed(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $this->casts('You may have target creature you control get +2/+0 and gain haste until end of turn. If you do, sacrifice it at the beginning of the next end step.', [$bear]);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'decline');
        $this->until(Step::End);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
    }

    public function testAcceptedItIsSacrificed(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $this->casts('You may have target creature you control get +2/+0 and gain haste until end of turn. If you do, sacrifice it at the beginning of the next end step.', [$bear]);
        $this->restore();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'accept');
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->until(Step::End);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
    }

    public function testOnlyItsControllerSacrificesACreature(): void
    {
        $bear = $this->made(1, 'Creature — Bear');
        $this->casts('Target creature gets +2/+0 until end of turn. Sacrifice it at the beginning of the next end step.', [$bear]);
        $this->until(Step::End);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
    }

    public function testACreatureThatLeftAndCameBackIsNotSacrificed(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $this->casts('Target creature gets +2/+0 until end of turn. Sacrifice it at the beginning of the next end step.', [$bear]);
        $this->casts('Exile target creature you control, then return it to the battlefield under its owner\'s control.', [$bear]);
        $this->until(Step::End);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
    }

    public function testTokensAreSacrificedAtYourNextUpkeepNotTheirs(): void
    {
        $this->casts('Create two 1/1 red Elemental creature tokens. Sacrifice those tokens at the beginning of your next upkeep.', [], 'Sorcery');
        $turn = $this->game->turn;
        $this->until(Step::Upkeep, $turn + 1);
        $this->assertCount(2, $this->tokens());
        $this->until(Step::Upkeep, $turn + 2);
        $this->assertSame([], $this->tokens());
    }

    public function testACardIsDrawnAtTheNextUpkeepOnce(): void
    {
        $turn = $this->game->turn;
        $this->casts('You gain 1 life. At the beginning of the next upkeep, you gain 2 life.');
        $this->until(Step::Upkeep, $turn + 1);
        $this->assertSame(23, $this->life(0));
        $this->until(Step::Upkeep, $turn + 2);
        $this->assertSame(23, $this->life(0));
    }

    public function testACreatureIsDestroyedAtEndOfCombat(): void
    {
        $wall = $this->made(1, 'Creature — Wall', 'Whenever this creature blocks a creature, destroy that creature at end of combat.', ['power' => '0', 'toughness' => '5']);
        $bear = $this->made(0, 'Creature — Bear');
        $this->attack([$bear], [$wall => $bear]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->until(Step::PostcombatMain);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($bear), $this->zone($wall)]);
    }

    public function testACreatureThatExilesItselfComesBackUnlessItIsGone(): void
    {
        $sphinx = $this->made(0, 'Creature — Sphinx', "{0}: Exile this creature. Return it to the battlefield under its owner's control at the beginning of the next end step.");
        $this->game->activate(0, $sphinx, 0);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($sphinx));
        $this->until(Step::End);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($sphinx));
    }

    public function testACardComesBackInTheNextEndStepWhenItLeavesDuringThisOne(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $this->passUntil(Step::End);
        $turn = $this->game->turn;
        $this->casts(self::FLICKER, [$bear]);
        $this->assertSame(GameObject::EXILE, $this->zone($bear));
        $this->until(Step::Upkeep, $turn + 1);
        $this->assertSame(GameObject::EXILE, $this->zone($bear));
        $this->until(Step::End, $turn + 1);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
    }

    public function testACreatureThatDiedComesBackAtTheNextEndStep(): void
    {
        $this->made(0, 'Enchantment', "Whenever another creature you control dies, return that card to its owner's hand at the beginning of the next end step.");
        [$mine, $theirs] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Elf')];
        $this->casts('Destroy target creature.', [$mine]);
        $this->casts('Destroy target creature.', [$theirs]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($mine));
        $this->until(Step::End);
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD], [$this->zone($mine), $this->zone($theirs)]);
    }

    public function testAnEnchantedCreatureThatDiedComesBackAtOnce(): void
    {
        $bear = $this->made(1, 'Creature — Bear');
        $this->casts("Enchant creature\nWhen enchanted creature dies, return that card to the battlefield under your control.", [$bear], 'Enchantment — Aura');
        $this->casts('Destroy target creature.', [$bear]);
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($bear), $this->game->objects[$bear]->controller]);
    }

    public function testWheneverACreatureDiesThisTurnIsOnlyThisTurn(): void
    {
        $this->casts('Whenever a creature dies this turn, you gain 1 life.');
        $this->restore();
        foreach ([0, 1] as $seat) {
            $this->casts('Destroy target creature.', [$this->made($seat, 'Creature — Bear')]);
        }
        $this->assertSame(22, $this->life(0));
        $this->passUntil(Step::Upkeep, $this->game->turn + 1);
        $this->assertSame([], $this->game->later);
        $this->passUntil(Step::PrecombatMain);
        $this->casts('Destroy target creature.', [$this->made(0, 'Creature — Bear')], 'Instant', 1);
        $this->assertSame(22, $this->life(0));
    }

    public function testWhenThatCreatureDiesThisTurnIsAboutThatOne(): void
    {
        [$bear, $elf] = [$this->made(0, 'Creature — Bear'), $this->made(0, 'Creature — Elf')];
        $this->casts('Target creature gets +2/+0 until end of turn. When that creature dies this turn, create a 1/1 white Spirit creature token with flying.', [$bear]);
        $this->restore();
        $this->casts('Destroy target creature.', [$elf]);
        $this->assertSame([], $this->tokens());
        $this->casts('Destroy target creature.', [$bear]);
        $this->assertCount(1, $this->tokens());
    }

    public function testATargetThatDiesThisTurnComesBackUnderYourControl(): void
    {
        $bear = $this->made(1, 'Creature — Bear');
        $valkyrie = $this->made(0, 'Creature — Angel', '{0}: When target creature other than Zorp dies this turn, return that card to the battlefield under your control.', ['name' => 'Zorp']);
        $this->game->activate(0, $valkyrie, 0, ["o:{$bear}"]);
        $this->settle();
        $this->casts('Destroy target creature.', [$bear]);
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($bear), $this->game->objects[$bear]->controller]);
        // Once only.
        $this->casts('Destroy target creature.', [$bear]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
    }

    public function testTheNextInstantOrSorceryIsCopiedAndNoOther(): void
    {
        $this->casts('When you next cast an instant or sorcery spell this turn, copy that spell. You may choose new targets for the copy.');
        $this->restore();
        $this->casts('', [], 'Creature — Bear');
        $this->casts('You gain 3 life.');
        $this->assertSame(26, $this->life(0));
        $this->casts('You gain 3 life.');
        $this->assertSame(29, $this->life(0));
    }

    public function testEachCreatureThatAttacksThisTurnGetsACounter(): void
    {
        $this->casts('Whenever a creature attacks this turn, put a +1/+1 counter on it.');
        [$bear, $elf] = [$this->made(0, 'Creature — Bear'), $this->made(0, 'Creature — Elf')];
        $this->attack([$bear]);
        $this->assertSame([1, 0], [$this->game->objects[$bear]->counters['+1/+1'] ?? 0, $this->game->objects[$elf]->counters['+1/+1'] ?? 0]);
    }

    public function testTheTargetIsChosenAtOnceAndDestroyedAtEndOfCombat(): void
    {
        $assassin = $this->made(0, 'Creature — Assassin', '{0}: Destroy target blocking creature at end of combat.');
        [$bear, $wall] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Wall', '', ['toughness' => '5'])];
        $this->attack([$bear], [$wall => $bear]);
        $this->game->activate(0, $assassin, 0, ["o:{$wall}"]);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($wall));
        $this->until(Step::PostcombatMain);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($wall));
    }

    public function testWhatWasExiledComesBackWhateverWasDoneSince(): void
    {
        $thief = $this->made(0, 'Creature — Shapeshifter', "Whenever this creature attacks, you may exile another target nontoken creature. If you do, this creature becomes a copy of that creature until end of turn. Return the exiled card to the battlefield under its owner's control at the beginning of the next end step.");
        $bear = $this->made(1, 'Creature — Bear');
        $this->attack([$thief]);
        for ($i = 0; $i < 3 && ($choice = $this->game->pendingChoice) !== null; $i++) {
            $this->game->chooseOptional(0, $choice['type'], $choice['id'], 'accept');
            $this->settle();
        }
        $this->assertSame(GameObject::EXILE, $this->zone($bear));
        $this->until(Step::End);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($bear), $this->zone($thief)]);
    }

    public function testACardMayBeReturnedAtTheNextEndStep(): void
    {
        $this->made(0, 'Creature — Angel', "Whenever an Equipment you control is put into a graveyard from the battlefield, you may return that card to its owner's hand at the beginning of the next end step.");
        $sword = $this->made(0, 'Artifact — Equipment', 'Equip {1}');
        $this->casts('Destroy target artifact.', [$sword]);
        $this->assertNull($this->game->pendingChoice);
        $this->until(Step::End);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($sword));
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'accept');
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($sword));
    }

    /**
     * Beside `Draw a card at the beginning of the next turn's upkeep.`, which {@see DelayedUpkeepDrawTest} is about.
     *
     * @dataProvider draws
     */
    public function testCardsAreDrawnAtAnUpkeepToCome(string $text, int $turns, int $cards): void
    {
        $turn = $this->game->turn;
        $this->casts($text);
        $hand = count($this->game->players[0]->hand);
        $this->until(Step::Upkeep, $turn + 1);
        if ($turns === 2) {
            $this->assertCount($hand, $this->game->players[0]->hand);
            $this->until(Step::Upkeep, $turn + 2);
        }
        $this->assertCount($hand + $cards, $this->game->players[0]->hand);
    }

    public static function draws(): array
    {
        return [
            'two' => ["Draw two cards at the beginning of the next turn's upkeep.", 1, 2],
            'you' => ["You draw a card at the beginning of the next turn's upkeep.", 1, 1],
            'yours' => ['Draw a card at the beginning of your next upkeep.', 2, 1],
        ];
    }

    public function testACardThatMayBeDrawnAtTheNextUpkeepIsAskedAboutThen(): void
    {
        $turn = $this->game->turn;
        $this->casts("You may draw a card at the beginning of the next turn's upkeep.");
        $hand = count($this->game->players[0]->hand);
        $this->assertNull($this->game->pendingChoice);
        $this->until(Step::Upkeep, $turn + 1);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'decline');
        $this->settle();
        $this->assertCount($hand, $this->game->players[0]->hand);
    }

    /** @dataProvider unread */
    public function testWhatItIsAboutHasToBeKnown(string $text): void
    {
        $this->assertNull(TextParser::effects($text));
    }

    public static function unread(): array
    {
        return [
            'nothing before' => ['Exile those cards at the beginning of the next end step.'],
            'a player before' => ['Target player draws a card. Return it to the battlefield at the beginning of the next end step.'],
            'more about it after' => ['Exile target creature. Return it to the battlefield under its owner\'s control at the beginning of the next end step. It gains haste unless you pay {1}.'],
            'not chosen, yet done anyway' => ['Tap target creature. If you do, you lose 2 life at the beginning of the next end step.'],
        ];
    }

    public function testASpellDoesNotReturnItselfLater(): void
    {
        $card = new CardDefinition(['name' => 'Zorp', 'type' => 'Instant', 'text' => "Draw a card. Return Zorp to its owner's hand at the beginning of the next end step."]);
        $this->assertNotSame([], $card->unsupported);
    }

    /** @dataProvider broken */
    public function testABrokenSaveIsRefused(array $changes): void
    {
        $this->casts('Whenever a creature dies this turn, you gain 1 life.');
        $saved = $this->saved();
        $this->assertCount(1, $saved['later']);
        $this->expectException(GameException::class);
        Game::fromArray(array_replace_recursive($saved, $changes));
    }

    public static function broken(): array
    {
        return [
            'no such source' => [['later' => [['source' => 9999]]]],
            'no such player' => [['later' => [['controller' => 7]]]],
            'no such object' => [['handled' => [[9999]]]],
        ];
    }
}
