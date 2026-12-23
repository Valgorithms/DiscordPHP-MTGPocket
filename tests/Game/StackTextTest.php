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

/**
 * Spells and abilities on the stack: which ones a card is about, copies of
 * them, new targets for them, and countering them.
 *
 * @covers \MTGPocket\Game\StackText
 * @covers \MTGPocket\Game\OnStack
 */
final class StackTextTest extends GameTestCase
{
    private const BOLT = 'This spell deals 3 damage to any target.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Puts a free card into a player's hand and casts it, leaving it on the stack. */
    private function casts(string $text, array $targets = [], int $seat = 0, string $type = 'Instant', array $more = [], int $x = 0): int
    {
        $id = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, $x, self::aims($targets));

        return $id;
    }

    private function uses(int $id, array $targets = [], int $index = 0): void
    {
        $seat = $this->game->objects[$id]->controller;
        $this->game->priority = $seat;
        $this->game->activate($seat, $id, $index, self::aims($targets));
    }

    /** The first way a player can cast a card there is. */
    private function how(int $id): string
    {
        return array_values(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $id))[0]['how'];
    }

    /** @return string[] */
    private static function aims(array $targets): array
    {
        return array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets);
    }

    private function top(): string
    {
        return 's:'.end($this->game->stack)['id'];
    }

    /** A spell on the stack, as something to target. */
    private function spell(int $id): string
    {
        return 's:'.array_column($this->game->stack, 'id', 'object')[$id];
    }

    /** Resolves everything, with every copy keeping its targets. */
    private function resolves(): void
    {
        for ($i = 0; $i < 20 && ($this->game->stack !== [] || $this->game->pendingTriggers !== []) && $this->game->choiceAwaiting() === null; $i++) {
            $this->keepTargets();
            $this->restore();
            $this->resolveOne();
        }
        $this->keepTargets();
    }

    /** Resolves the top of the stack, after a save. */
    private function next(): void
    {
        $this->restore();
        $this->resolveOne();
        $this->restore();
    }

    private function chooses(int $seat, int|string ...$targets): void
    {
        $this->restore();
        $this->assertSame('trigger', $this->game->decision($seat));
        $this->game->chooseTriggerTargets($seat, self::aims($targets));
    }

    private function refuses(callable $action): void
    {
        $before = $this->saved();
        try {
            $action();
        } catch (GameException) {
            $this->assertSame($before, $this->saved());

            return;
        }
        $this->fail('This is not allowed.');
    }

    /** @return GameObject[] */
    private function tokens(int $seat): array
    {
        return array_values(array_filter($this->game->permanents($seat), fn (GameObject $o) => $o->printed()->isToken()));
    }

    /** @dataProvider wordings */
    public function testWordingsAreReadWhole(string $type, string $text, string $has): void
    {
        $card = new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']);
        $this->assertSame([], $card->unsupported, $text);
        $this->assertStringContainsString($has, json_encode([$card->effects, $card->triggered, $card->activated], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $text);
    }

    public static function wordings(): array
    {
        return [
            ['Instant', 'Counter target activated or triggered ability.', '"onstack{activated|triggered}"'],
            ['Instant', 'Counter target spell, activated ability, or triggered ability.', '"onstack{activated|triggered|spell}"'],
            ['Instant', 'Counter target activated ability from an artifact source.', 'onstack{activated&from:artifact}'],
            ['Instant', 'Counter target instant or Aura spell that targets a permanent you control.', 'spell{instant|sub:Aura&aims:any+you}'],
            ['Instant', "Counter target activated or triggered ability you don't control.", 'onstack{activated|triggered&opp}'],
            ['Instant', 'Change the target of target spell or ability with a single target.', '"must":true'],
            ['Instant', 'Copy target creature spell you control, except it isn\'t legendary.', '"except":{"legendary":false}'],
            ['Instant', 'Copy target triggered ability you control twice. You may choose new targets for the copies.', '"amount":2'],
            ['Enchantment', 'Whenever you cast an instant or sorcery spell from your library, copy it. You may choose new targets for the copy.', '"copy_spell"'],
            ['Enchantment', 'Whenever a player casts an enchantment spell, counter it.', '{"type":"counter","thatStack":true}'],
            ['Creature', 'Whenever this creature becomes the target of a spell or ability, counter that spell or ability unless its controller pays {2}.', 'thatStack'],
            ['Creature', 'Whenever you cast a spell while this creature is attacking, copy that spell. You may choose new targets for the copy.', '"new":true'],
        ];
    }

    /** @dataProvider unread */
    public function testWordingsThatAreNotUnderstoodStayUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Instant', 'text' => $text, 'manaCost' => '{1}']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            ['Copy target spell, then return it to its owner\'s hand.'],
            ['Counter target spell with an unusual smell.'],
            ['Copy target instant spell. The copy loses all sense.'],
        ];
    }

    public function testACopyMayGetANewTargetAndTheOriginalKeepsItsOwn(): void
    {
        $bolt = $this->casts(self::BOLT, ['p:1']);
        $this->casts('Copy target instant or sorcery spell. You may choose new targets for the copy.', [$this->top()]);
        $this->next();
        $this->assertCount(2, $this->game->stack);
        $this->assertContains('p:0', $this->game->awaitedTargets()[0]);
        $this->refuses(fn () => $this->game->chooseTriggerTargets(0, ['p:7']));
        $this->refuses(fn () => $this->game->chooseTriggerTargets(1, ['p:0']));
        $this->refuses(fn () => $this->game->pass(0));
        $this->chooses(0, 'p:0');
        $this->next();
        $this->assertSame([17, 20], [$this->life(0), $this->life(1)]);
        $this->assertSame(GameObject::STACK, $this->zone($bolt));
        $this->next();
        $this->assertSame([17, 17], [$this->life(0), $this->life(1)]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bolt));
    }

    public function testACopyMayKeepItsTargetAndIsNotCast(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you cast a spell, you gain 1 life.');
        $bolt = $this->casts(self::BOLT, ['p:1']);
        $this->casts('Copy target instant or sorcery spell. You may choose new targets for the copy.', [$this->spell($bolt)]);
        $this->resolves();
        $this->assertSame([22, 14], [$this->life(0), $this->life(1)]);
        $this->assertSame([], $this->game->stack);
    }

    public function testACopyWithoutNewTargetsAsksNothing(): void
    {
        $this->casts(self::BOLT, ['p:1']);
        $this->casts('Copy target instant or sorcery spell.', [$this->top()]);
        $this->next();
        $this->assertSame('priority', $this->game->decision(0));
        $this->assertNull($this->game->triggerAwaitingTargets());
    }

    public function testACopyKeepsTheChosenX(): void
    {
        $this->lands(0, 'Mountain', 4);
        $this->casts('This spell deals X damage to any target.', ['p:1'], 0, 'Sorcery', ['manaCost' => '{X}'], 4);
        $this->casts('Copy target instant or sorcery spell.', [$this->top()]);
        $this->resolves();
        $this->assertSame(12, $this->life(1));
    }

    public function testACopiedPermanentSpellBecomesAToken(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you cast a creature spell, you gain 1 life.');
        $elf = $this->casts('When this creature enters, you gain 5 life.', [], 0, 'Legendary Creature — Elf', ['power' => '4', 'toughness' => '4']);
        $this->next();
        $this->casts('Copy target creature spell you control, except it isn\'t legendary.', [$this->top()]);
        $this->resolves();
        $this->assertCount(1, $tokens = $this->tokens(0));
        $this->assertSame(4, $this->game->power($tokens[0]));
        $this->assertSame([[], ['Legendary']], [$tokens[0]->definition()->supertypes, $this->game->objects[$elf]->definition()->supertypes]);
        $this->assertSame(31, $this->life(0), 'Cast once, entered twice.');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($elf));
    }

    public function testActivatedAbilitiesAreCopied(): void
    {
        $gun = $this->made(0, 'Artifact', '{T}: This artifact deals 2 damage to any target.');
        $engine = $this->made(0, 'Artifact', '{T}: Copy target activated or triggered ability you control. You may choose new targets for the copy.');
        $bear = $this->made(1, 'Creature — Bear');
        $this->uses($gun, ['p:1']);
        $this->uses($engine, [$this->top()]);
        $this->next();
        $this->chooses(0, $bear);
        $this->next();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
        $this->next();
        $this->assertSame(18, $this->life(1));
    }

    public function testTriggeredAbilitiesAreCopied(): void
    {
        $engine = $this->made(0, 'Artifact', '{T}: Copy target triggered ability you control twice.');
        $this->casts('When this creature enters, you gain 3 life.', [], 0, 'Creature — Elf');
        $this->next();
        $this->uses($engine, [$this->top()]);
        $this->resolves();
        $this->assertSame(29, $this->life(0));
    }

    public function testOnlyWhatIsAskedForCanBeTargeted(): void
    {
        $gun = $this->made(0, 'Artifact', '{T}: This artifact deals 2 damage to any target.');
        $this->uses($gun, ['p:1']);
        $ability = $this->top();
        foreach (['Counter target triggered ability.', 'Counter target spell.', 'Counter target activated ability from a creature source.', 'Counter target activated ability that targets a creature.'] as $text) {
            $this->refuses(fn () => $this->castsAgainst($text, $ability));
        }
        $this->casts('Counter target activated ability from an artifact source.', [$ability], 1);
        $this->resolves();
        $this->assertSame(20, $this->life(1));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($gun), 'Its source stays.');
    }

    /** Casts a free spell of the second player at something; the card is taken back when that is refused. */
    /** A spell whose card was on the battlefield before: the copy has not been. */
    public function testCopyingASpellThatWasAPermanentBefore(): void
    {
        $bear = $this->made(0, 'Creature');
        $this->casts("Return target creature to its owner's hand.", [$bear]);
        $this->settle();
        $this->game->priority = 0;
        $this->game->cast(0, $bear);
        $this->casts('Copy target creature spell you control.', ['s:'.$this->game->stack[0]['id']]);
        $this->settle();
        $this->assertCount(2, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->name() === $this->game->objects[$bear]->name()));
    }

    private function castsAgainst(string $text, string $target): void
    {
        $id = $this->made(1, 'Instant', $text, [], GameObject::HAND);
        $this->game->priority = 1;
        try {
            $this->game->cast(1, $id, 0, [$target]);
        } finally {
            if ($this->zone($id) === GameObject::HAND) {
                $this->game = Game::fromArray($this->without($id));
            }
        }
    }

    private function without(int $id): array
    {
        $saved = $this->saved();
        $saved['objects'] = array_values(array_filter($saved['objects'], fn (array $o) => $o['id'] !== $id));
        $saved['players'][1]['hand'] = array_values(array_diff($saved['players'][1]['hand'], [$id]));
        $saved['nextId'] = $id;
        $saved['priority'] = 0;

        return $saved;
    }

    public function testChangingATarget(): void
    {
        $this->casts(self::BOLT, ['p:1']);
        $this->casts('Change the target of target spell or ability with a single target.', [$this->top()], 1);
        $this->next();
        $this->refuses(fn () => $this->game->keepTargets(1));
        $this->assertNotContains('p:1', $this->game->awaitedTargets()[0]);
        $this->chooses(1, 'p:0');
        $this->resolves();
        $this->assertSame([17, 20], [$this->life(0), $this->life(1)]);
    }

    public function testATargetThatCannotChangeStaysWhatItWas(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $this->casts('Destroy target creature.', [$bear], 1);
        $this->casts('Change the target of target spell with a single target.', [$this->top()]);
        $this->next();
        $this->assertNull($this->game->triggerAwaitingTargets(), 'There is no other creature.');
        $this->resolves();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
    }

    public function testACreatureDrawsASpellToItself(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $this->casts('Destroy target creature.', [$bear], 1);
        $flash = $this->casts('Flash
When this creature enters, change the target of target spell with a single target to this creature.', [], 0, 'Creature — Shapeshifter');
        $this->next();
        if ($this->game->decision(0) === 'trigger') {
            $this->chooses(0, 's:'.$this->game->stack[0]['id']);
        }
        $this->resolves();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($bear), $this->zone($flash)]);
    }

    public function testASpellIsCopiedForEachOtherCreatureItCouldTarget(): void
    {
        $dragon = $this->made(0, 'Creature — Dragon', 'Whenever a player casts an instant or sorcery spell that targets only this creature, that player copies that spell for each other creature they control that the spell could target. Each copy targets a different one of those creatures.');
        $others = [$this->made(0, 'Creature — Elf'), $this->made(0, 'Creature — Elf')];
        $theirs = $this->made(1, 'Creature — Elf');
        $this->casts('Target creature gets +2/+2 until end of turn.', [$dragon]);
        $this->resolves();
        $this->assertSame([4, 4, 4, 2], array_map(fn (int $id) => $this->game->power($this->game->objects[$id]), [$dragon, ...$others, $theirs]));
        $this->casts('Target creature gets +2/+2 until end of turn.', [$others[0]]);
        $this->resolves();
        $this->assertSame([4, 6, 4, 2], array_map(fn (int $id) => $this->game->power($this->game->objects[$id]), [$dragon, ...$others, $theirs]), 'It targets another creature.');
    }

    public function testEveryOtherPlayerCopiesASpell(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a player casts an instant or sorcery spell, each other player copies that spell. Each of those players may choose new targets for their copy.');
        $this->casts(self::BOLT, ['p:1']);
        $this->next();
        $this->assertSame([null, 'trigger'], [$this->game->decision(0), $this->game->decision(1)]);
        $this->chooses(1, 'p:0');
        $this->assertSame(1, end($this->game->stack)['controller']);
        $this->resolves();
        $this->assertSame([17, 17], [$this->life(0), $this->life(1)]);
    }

    public function testASpellThatLeftTheStackIsStillCopied(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you cast an instant or sorcery spell, copy that spell. You may choose new targets for the copy.');
        $this->casts(self::BOLT, ['p:1']);
        $spell = 's:'.$this->game->stack[0]['id'];
        $this->casts('Counter target spell.', [$spell], 1);
        $this->next();
        $this->assertCount(1, $this->game->stack, 'Only the trigger is left.');
        $this->resolves();
        $this->assertSame(17, $this->life(1));
    }

    public function testCounteringThatSpellOnlyWhenItsControllerDoesNotPay(): void
    {
        $this->made(1, 'Creature — Spirit', 'Whenever this creature becomes the target of a spell or ability an opponent controls, counter that spell or ability.');
        $spirit = array_key_last(array_filter($this->game->objects, fn (GameObject $o) => $o->zone === GameObject::BATTLEFIELD));
        $gun = $this->made(0, 'Artifact', '{T}: This artifact deals 2 damage to any target.');
        $this->uses($gun, [$spirit]);
        $this->resolves();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($spirit), 'The ability is countered.');
        $bolt = $this->casts(self::BOLT, [$spirit]);
        $this->resolves();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($spirit), $this->zone($bolt)]);
        $this->casts(self::BOLT, [$spirit], 1);
        $this->resolves();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($spirit), 'Its own controller may.');
    }

    public function testNewTargetsMakeThemATarget(): void
    {
        $watcher = $this->made(1, 'Creature — Spirit', 'Whenever this creature becomes the target of a spell or ability, you gain 5 life.');
        $this->casts(self::BOLT, ['p:0']);
        $this->casts('Copy target instant or sorcery spell. You may choose new targets for the copy.', [$this->top()]);
        $this->next();
        $this->assertSame(20, $this->life(1));
        $this->chooses(0, $watcher);
        $this->next();
        $this->assertSame(25, $this->life(1));
    }

    public function testWardIsPaidForNewTargetsOrTheCopyIsCountered(): void
    {
        $warded = $this->made(1, 'Creature — Spirit', 'Ward {1}');
        foreach ([GameObject::BATTLEFIELD, GameObject::GRAVEYARD] as $paid => $zone) {
            $this->casts(self::BOLT, ['p:0']);
            $this->casts('Copy target instant or sorcery spell. You may choose new targets for the copy.', [$this->top()]);
            $this->next();
            if ($paid) {
                $this->lands(0, 'Mountain', 1);
            }
            $this->chooses(0, $warded);
            $this->resolves();
            $this->assertSame($zone, $this->zone($warded));
        }
    }

    public function testStormCopiesAskForTheirTargetsOneByOne(): void
    {
        $this->casts('You gain 1 life.');
        $this->resolves();
        $this->casts('You gain 1 life.');
        $this->resolves();
        $this->casts(self::BOLT.'
Storm', ['p:1'], 0, 'Sorcery');
        while ($this->game->triggerAwaitingTargets() === null) {
            $this->next();
        }
        $this->chooses(0, 'p:0');
        $this->restore();
        $this->assertNotNull($this->game->triggerAwaitingTargets());
        $this->game->keepTargets(0);
        $this->assertNull($this->game->triggerAwaitingTargets());
        $this->resolves();
        $this->assertSame([19, 14], [$this->life(0), $this->life(1)]);
    }

    public function testCopiesForEverySpellCastBeforeIt(): void
    {
        $this->made(0, 'Enchantment', "Whenever you cast an instant or sorcery spell, copy it for each other instant and sorcery spell you've cast before it this turn. You may choose new targets for the copies.");
        foreach ([1, 3, 6] as $total) {
            $this->casts('You gain 1 life.');
            $this->resolves();
            $this->assertSame(20 + $total, $this->life(0));
        }
    }

    public function testTheNextSpellThisTurnIsCopiedOnce(): void
    {
        $this->casts('Copy the next instant or sorcery spell you cast this turn when you cast it. You may choose new targets for the copy.');
        $this->resolves();
        $this->casts('You gain 1 life.');
        $this->resolves();
        $this->assertSame(22, $this->life(0));
        $this->casts('You gain 1 life.');
        $this->resolves();
        $this->assertSame(23, $this->life(0));
    }

    public function testTheCasterMayPayToCopyAnAbility(): void
    {
        $this->made(0, 'Artifact', "Whenever you activate an ability, if it isn't a mana ability, you may pay {1}. If you do, copy that ability. You may choose new targets for the copy.");
        $gun = $this->made(0, 'Artifact', '{T}: This artifact deals 2 damage to any target.');
        $land = $this->lands(0, 'Mountain', 1)[0];
        $this->uses($gun, ['p:1']);
        $this->next();
        if (($choice = $this->game->choiceAwaiting()) !== null) {
            $this->game->chooseOptional($choice['seat'], $choice['id'], true);
        }
        $this->resolves();
        $this->assertSame(16, $this->life(1));
        $this->assertTrue($this->game->objects[$land]->tapped);
    }

    public function testACopyThatIsCounteredLeavesNothingBehind(): void
    {
        $bolt = $this->casts(self::BOLT, ['p:1']);
        $this->casts('Copy target instant or sorcery spell. You may choose new targets for the copy.', [$this->top()]);
        $this->next();
        $this->keepTargets();
        $copy = end($this->game->stack)['object'];
        $this->casts('Counter target spell.', [$this->top()], 1);
        $this->resolves();
        $this->assertSame(17, $this->life(1));
        $this->assertSame([$bolt], array_values(array_intersect($this->game->players[0]->graveyard, [$bolt, $copy])));
    }

    public function testOverloadCountersEachSpellOfTheOtherPlayer(): void
    {
        $this->casts(self::BOLT, ['p:1']);
        $this->casts(self::BOLT, ['p:1']);
        $own = $this->casts('You gain 1 life.', [], 1);
        $id = $this->made(1, 'Instant', "Counter target spell you don't control.
Overload {0}", [], GameObject::HAND);
        $this->game->priority = 1;
        $this->game->cast(1, $id, 0, [], 'overload');
        $this->next();
        $this->assertSame([$own], array_column($this->game->stack, 'object'));
        $this->resolves();
        $this->assertSame(21, $this->life(1));
    }

    public function testWhatFollowsIsAboutTheSpell(): void
    {
        $this->casts(self::BOLT, ['p:1'], 0, 'Instant', ['manaValue' => 0.0]);
        $this->lands(0, 'Mountain', 3);
        $this->casts(self::BOLT, ['p:1'], 0, 'Instant', ['manaCost' => '{2}{R}', 'manaValue' => 3.0]);
        $this->casts('Change the target of target spell with a single target. You lose life equal to that spell\'s mana value.', [$this->top()], 1);
        $this->next();
        $this->assertSame(17, $this->life(1));
        $this->chooses(1, 'p:0');
        $this->resolves();
        $this->assertSame([17, 14], [$this->life(0), $this->life(1)]);
    }

    public function testASpellIsCopiedAndReturned(): void
    {
        $bolt = $this->casts(self::BOLT, ['p:0'], 1);
        $this->casts('Copy target instant or sorcery spell, then return it to its owner\'s hand. You may choose new targets for the copy.', [$this->spell($bolt)]);
        $this->next();
        $this->chooses(0, 'p:1');
        $this->resolves();
        $this->assertSame(['hand', 20, 17], [$this->zone($bolt), $this->life(0), $this->life(1)]);
    }

    public function testASpellCopiesItselfOnlyFromTheGraveyard(): void
    {
        $text = "Return target permanent card with mana value 3 or less from your graveyard to the battlefield. If this spell was cast from a graveyard, you may copy this spell and may choose a new target for the copy.\nFlashback {0}";
        $cards = [$this->made(0, 'Creature — Bear', zone: GameObject::GRAVEYARD), $this->made(0, 'Artifact', zone: GameObject::GRAVEYARD), $this->made(0, 'Artifact', zone: GameObject::GRAVEYARD)];
        $spell = $this->casts($text, [$cards[0]], type: 'Sorcery');
        $this->resolves();
        $this->assertSame(['battlefield', null], [$this->zone($cards[0]), $this->game->choiceAwaiting()]);
        $this->game->cast(0, $spell, 0, ["o:{$cards[1]}"], 'fb');
        $this->next();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->chooses(0, $cards[2]);
        $this->resolves();
        $this->assertSame(['battlefield', 'battlefield', 'exile'], [$this->zone($cards[1]), $this->zone($cards[2]), $this->zone($spell)]);
    }

    /** @dataProvider whatIsControlled */
    public function testACopyForEachConditionThatHolds(array $types, int $tokens): void
    {
        foreach ($types as $type) {
            $this->made(0, $type);
        }
        $this->casts("When you cast this spell from your hand, copy it if you control an artifact, then copy it if you control an enchantment. You may choose new targets for the copies.\nReturn target nonland permanent to its owner's hand. You create a 2/2 white Knight creature token with vigilance.", [$this->made(1, 'Creature — Bear')]);
        $this->resolves();
        $this->assertCount($tokens, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isToken()));
    }

    public static function whatIsControlled(): array
    {
        // Copies without a legal target do nothing: only the first to resolve finds the creature.
        return ['nothing' => [[], 1], 'an artifact' => [['Artifact'], 1], 'both' => [['Artifact', 'Enchantment'], 1]];
    }

    public function testManaThatCopiesWhatItIsSpentOn(): void
    {
        $goggles = $this->made(0, 'Artifact', '{T}: Add {R}. When that mana is spent to cast a red instant or sorcery spell, copy that spell and you may choose new targets for the copy.');
        $this->casts(self::BOLT, ['p:1'], more: ['manaCost' => '{R}', 'colors' => ['R']]);
        $this->assertCount(2, $this->game->stack, 'The spell, and what the mana does.');
        $this->next();
        $this->chooses(0, 'p:1');
        $this->resolves();
        $this->assertSame(14, $this->life(1));
        $this->game->objects[$goggles]->tapped = false;
        $this->casts(self::BOLT, ['p:1'], more: ['manaCost' => '{1}', 'colors' => []]);
        $this->assertCount(1, $this->game->stack, 'It is not red.');
    }

    public function testCastingAndCopying(): void
    {
        $this->made(1, 'Creature — Human', 'Whenever an opponent casts or copies an instant or sorcery spell, they lose 1 life.');
        $mine = $this->made(0, 'Creature — Human', 'Whenever you copy an instant spell, put a +1/+1 counter on CARDNAME.');
        $bolt = $this->casts(self::BOLT, ['p:1']);
        $this->casts('Copy target instant or sorcery spell.', [$this->spell($bolt)]);
        $this->casts('Copy target instant or sorcery spell.', [$this->spell($bolt)]);
        $this->resolves();
        $this->assertSame([15, 11, 4], [$this->life(0), $this->life(1), $this->game->power($this->game->objects[$mine])], 'Three spells were cast and two copied.');
    }

    public function testACopyFromTheGraveyard(): void
    {
        $blast = $this->made(0, 'Instant', "CARDNAME deals 2 damage to any target.\n{0}, Exile CARDNAME from your graveyard: Copy target instant or sorcery spell you control. You may choose new targets for the copy.", zone: GameObject::GRAVEYARD);
        $theirs = $this->casts(self::BOLT, ['p:0'], 1);
        $this->game->priority = 0;
        $this->refuses(fn () => $this->uses($blast, [$this->spell($theirs)]));
        $mine = $this->casts(self::BOLT, ['p:1']);
        $this->uses($blast, [$this->spell($mine)]);
        $this->assertSame('exile', $this->zone($blast));
        $this->resolves();
        $this->assertSame([17, 14], [$this->life(0), $this->life(1)]);
    }

    public function testTheNextSpellIsCopiedTwiceOrOnce(): void
    {
        $this->lands(0, 'Forest', 2);
        $this->casts('When you next cast an instant or sorcery spell this turn, copy that spell X times. You may choose new targets for the copies.', more: ['manaCost' => '{X}'], x: 2);
        $this->resolves();
        $this->casts(self::BOLT, ['p:1']);
        $this->resolves();
        $this->assertSame(11, $this->life(1));
        $this->casts(self::BOLT, ['p:1']);
        $this->resolves();
        $this->assertSame(8, $this->life(1), 'Only the next one.');
    }

    public function testAnImprintedSpellIsCopiedAndCast(): void
    {
        $bolt = $this->made(0, 'Instant', self::BOLT, ['manaCost' => '{1}'], GameObject::HAND);
        $arcanist = $this->casts("When CARDNAME enters, you may exile an instant card from your hand.\n{X}, {T}: Copy the exiled card. You may cast the copy without paying its mana cost. X is the mana value of the exiled card.", type: 'Artifact');
        $this->resolves();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->assertSame('exile', $this->zone($bolt));
        $this->lands(0, 'Forest', 2);
        $this->refuses(fn () => $this->game->activate(0, $arcanist, 0, [], 0));
        $this->game->activate(0, $arcanist, 0, [], 1);
        $this->next();
        $this->assertSame('exile', $this->zone($bolt));
        $copy = array_key_last($this->game->objects);
        $this->game->cast(0, $copy, 0, ['p:1'], $this->how($copy));
        $this->resolves();
        $this->assertSame([17, 'exile'], [$this->life(1), $this->zone($bolt)]);
    }

    public function testARevealedCardIsCastForOneMana(): void
    {
        $this->made(0, 'Creature — Human', "Whenever you cast or copy an instant or sorcery spell, reveal the top card of your library. If it's a nonland card, you may cast it by paying {1} rather than paying its mana cost. If it's a land card, put it onto the battlefield.");
        $forest = $this->made(0, 'Basic Land — Forest', zone: GameObject::LIBRARY);
        $giant = $this->made(0, 'Creature — Giant', '', ['manaCost' => '{7}'], GameObject::LIBRARY);
        $this->lands(0, 'Forest', 1);
        $this->casts('You gain 1 life.');
        $this->next();
        $this->game->cast(0, $giant, 0, [], $this->how($giant));
        $this->assertSame([], array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isLand() && ! $o->tapped));
        $this->resolves();
        $this->assertSame(['battlefield', 'library'], [$this->zone($giant), $this->zone($forest)]);
        $this->casts('You gain 1 life.');
        $this->resolves();
        $this->assertSame(['battlefield', 22], [$this->zone($forest), $this->life(0)]);
    }
}
