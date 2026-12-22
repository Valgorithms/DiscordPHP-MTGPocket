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
 * Conditions wherever a card can hold one: read, and played while they hold and while they do not.
 *
 * @covers \MTGPocket\Game\ConditionText
 */
final class ConditionTextTest extends GameTestCase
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
        $card = $more + ['name' => 'Conditional Fixture '.++$made, 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
        $this->assertSame([], (new CardDefinition($card))->unsupported, $text);

        return $this->game->addCard($seat, $card, $zone)->id;
    }

    /** A permanent whose ability may be activated only if something is so. */
    private function asking(string $if, string $type = 'Creature — Bear'): int
    {
        return $this->made(0, $type, "{0}: You gain 1 life. Activate only if {$if}.");
    }

    private function assertAsks(bool $holds, int $asker, string $why = ''): void
    {
        $this->restore();
        $this->assertSame($holds, $this->game->canActivate(0, $asker, 0), $why);
    }

    /** Casts a card for free, and lets everything resolve. */
    private function play(string $type, string $text = '', array $targets = [], array $more = []): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $this->game->cast(0, $id, 0, $targets);
        $this->settle();

        return $id;
    }

    private function settle(): void
    {
        for ($i = 0; $i < 10 && $this->game->stack !== []; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->assertSame([], $this->game->stack);
    }

    private function kill(int $id): void
    {
        $this->play('Sorcery', 'Destroy target permanent.', ["o:{$id}"]);
    }

    /** @dataProvider unread */
    public function testAConditionThatIsNotWhollyReadLeavesTheLineUnread(string $type, string $text): void
    {
        $unsupported = (new CardDefinition(['name' => 'Left Over', 'type' => $type, 'text' => $text, 'power' => '1', 'toughness' => '1']))->unsupported;
        $this->assertContains(str_replace('This creature', 'CARDNAME', $text), $unsupported);
    }

    public static function unread(): array
    {
        return [
            ['Creature — Bear', "This creature can't attack unless you control a wingding creature."],
            ['Creature — Bear', "This creature can't attack unless you control two or more Elves that are green."],
            // Its own power would wait for itself.
            ['Creature — Bear', 'This creature gets +2/+2 as long as its power is 4 or greater.'],
            ['Enchantment', 'Creatures you control get +1/+1 as long as creatures you control have total power 8 or greater.'],
            // "It" is the creature, not the Aura.
            ['Enchantment — Aura', "Enchanted creature has shroud as long as it's untapped."],
            // Other than the Forest that entered, which the engine does not leave out.
            ['Creature — Bear', 'Whenever a Forest you control enters, if you control at least five other Forests, draw a card.'],
            // Neither "and" nor "or" first is said.
            ['Artifact', '{T}: Draw a card. Activate only if you control a Swamp or a Forest and only if you gained life this turn.'],
            ['Artifact', '{T}: Draw a card. Activate only if a creature card is tapped in your graveyard.'],
        ];
    }

    public function testWhatIsReadAlreadyKeepsItsWords(): void
    {
        $card = new CardDefinition(['name' => 'Elf Friend', 'type' => 'Creature — Elf', 'text' => "When this creature enters, if you control another Elf, draw a card.\nThis creature gets +1/+1 as long as you control three or more artifacts."]);
        $this->assertSame('controls_other Elf', $card->triggered[0]['if']);
        $this->assertSame('artifacts 3', $card->anthem[0]['if']);
    }

    /** @dataProvider onTheBattlefield */
    public function testWhatIsControlled(string $if, array $before, array $then): void
    {
        $asker = $this->asking($if);
        foreach ($before as [$seat, $type]) {
            $this->made($seat, $type);
        }
        $this->assertAsks(false, $asker, "{$if} before");
        foreach ($then as [$seat, $type]) {
            $this->made($seat, $type);
        }
        $this->assertAsks(true, $asker, "{$if} then");
    }

    public static function onTheBattlefield(): array
    {
        return [
            // The asker is a Bear itself.
            ['you control another Bear', [[1, 'Creature — Bear'], [0, 'Creature — Elf']], [[0, 'Creature — Bear']]],
            ['you control two or more other artifacts', [[0, 'Artifact'], [1, 'Artifact']], [[0, 'Artifact']]],
            ['you control a Knight or a Soldier', [[0, 'Creature — Elf'], [1, 'Creature — Knight']], [[0, 'Creature — Soldier']]],
            ['you control an artifact and an enchantment', [[0, 'Artifact'], [1, 'Enchantment']], [[0, 'Enchantment']]],
            ['an opponent controls four or more artifacts', [[1, 'Artifact'], [1, 'Artifact'], [1, 'Artifact'], [0, 'Artifact']], [[1, 'Artifact']]],
            ['there are three or more artifacts on the battlefield', [[0, 'Artifact'], [1, 'Artifact']], [[1, 'Artifact']]],
            ['you control exactly two artifacts', [[0, 'Artifact']], [[0, 'Artifact']]],
        ];
    }

    public function testNoneAndExactly(): void
    {
        $none = $this->asking("you don't control an artifact", 'Creature — Elf');
        $exactly = $this->asking('you control exactly one artifact', 'Creature — Elf');
        $this->assertAsks(true, $none);
        $this->assertAsks(false, $exactly);
        $this->made(0, 'Artifact');
        $this->assertAsks(false, $none);
        $this->assertAsks(true, $exactly);
        $this->made(0, 'Artifact');
        $this->assertAsks(false, $exactly);
    }

    public function testCardsInYourGraveyard(): void
    {
        $asker = $this->asking('there are two or more instant and/or sorcery cards in your graveyard');
        $this->made(0, 'Instant', zone: GameObject::GRAVEYARD);
        $this->made(0, 'Creature — Bear', zone: GameObject::GRAVEYARD);
        $this->made(1, 'Sorcery', zone: GameObject::GRAVEYARD);
        $this->assertAsks(false, $asker);
        $this->made(0, 'Sorcery', zone: GameObject::GRAVEYARD);
        $this->assertAsks(true, $asker);
    }

    public function testHandsAndLives(): void
    {
        $exactly = $this->asking('you have exactly two cards in hand');
        $lead = $this->asking('you have more cards in hand than each opponent');
        $empty = $this->asking('a player has no cards in hand');
        $rich = $this->asking('you have at least 7 life more than your starting life total');
        $poisoned = $this->asking('an opponent has three or more poison counters');
        $this->assertAsks(true, $empty);
        $this->assertAsks(false, $lead);
        $this->hand(1, 'Shock');
        $this->hand(0, 'Shock');
        $this->assertAsks(false, $empty);
        $this->assertAsks(false, $lead);
        $this->assertAsks(false, $exactly);
        $this->hand(0, 'Shock');
        $this->assertAsks(true, $lead);
        $this->assertAsks(true, $exactly);
        $this->hand(0, 'Shock');
        $this->assertAsks(false, $exactly);
        $this->game->players[0]->life = 26;
        $this->game->players[1]->poison = 2;
        $this->game->players[0]->poison = 3;
        $this->assertAsks(false, $rich);
        $this->assertAsks(false, $poisoned);
        $this->game->players[0]->life = 27;
        $this->game->players[1]->poison = 3;
        $this->assertAsks(true, $rich);
        $this->assertAsks(true, $poisoned);
    }

    public function testStartingLifeOfAGameSavedBefore(): void
    {
        $asker = $this->asking('your life total is greater than or equal to your starting life total');
        $saved = $this->saved();
        unset($saved['startingLife'], $saved['happened']);
        $this->game = \MTGPocket\Game\Game::fromArray($saved);
        $this->assertSame(20, $this->game->startingLife);
        $this->assertAsks(true, $asker);
        $this->game->players[0]->life = 19;
        $this->assertAsks(false, $asker);
    }

    public function testWhatDiedOrLeftThisTurn(): void
    {
        $died = $this->asking('another creature died this turn');
        $human = $this->asking('a non-Skeleton creature died under your control this turn');
        $left = $this->asking('a permanent left the battlefield under your control this turn');
        $buried = $this->asking('an artifact or creature was put into a graveyard from the battlefield this turn');
        $theirs = $this->made(1, 'Creature — Bear');
        $relic = $this->made(0, 'Artifact');
        $skeleton = $this->made(0, 'Creature — Skeleton');
        $bear = $this->made(0, 'Creature — Bear');
        $this->kill($relic);
        $this->assertAsks(false, $died);
        $this->assertAsks(true, $left);
        $this->assertAsks(true, $buried);
        $this->kill($theirs);
        $this->assertAsks(true, $died);
        $this->assertAsks(false, $human);
        $this->kill($skeleton);
        $this->assertAsks(false, $human);
        $this->kill($bear);
        $this->assertAsks(true, $human);
        $this->passUntil(Step::PrecombatMain, 3);
        foreach ([$died, $human, $left, $buried] as $asker) {
            $this->assertAsks(false, $asker, 'A new turn.');
        }
    }

    public function testReturningToHandIsLeavingButNotDying(): void
    {
        $died = $this->asking('another creature died this turn');
        $left = $this->asking('a permanent you controlled left the battlefield this turn');
        $bear = $this->made(0, 'Creature — Bear');
        $this->play('Sorcery', "Return target creature to its owner's hand.", ["o:{$bear}"]);
        $this->assertAsks(false, $died);
        $this->assertAsks(true, $left);
    }

    public function testATokenThatDiedCounts(): void
    {
        $token = $this->asking('a creature died under your control this turn');
        $nontoken = $this->asking('a nontoken creature died under your control this turn');
        $this->play('Sorcery', 'Create a 1/1 white Soldier creature token.');
        $soldier = $this->game->battlefield[array_key_last($this->game->battlefield)];
        $this->kill($soldier);
        $this->assertAsks(true, $token);
        $this->assertAsks(false, $nontoken);
    }

    public function testWhatEnteredThisTurn(): void
    {
        $asker = $this->asking('you had another creature enter the battlefield under your control this turn');
        $two = $this->asking('two or more creatures entered the battlefield under your control this turn');
        $self = $this->asking('CARDNAME entered this turn');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->play('Artifact');
        $this->assertAsks(false, $asker);
        $this->play('Creature — Bear');
        $this->assertAsks(true, $asker);
        $this->assertAsks(false, $two);
        $this->play('Creature — Bear');
        $this->assertAsks(true, $two);
        $this->assertAsks(false, $self);
        $fresh = $this->play('Creature — Bear', '{0}: You gain 1 life. Activate only if this creature entered this turn.');
        $this->assertAsks(true, $fresh);
        $this->passUntil(Step::PrecombatMain, 5);
        $this->assertAsks(false, $fresh);
    }

    public function testWhatYouDidThisTurn(): void
    {
        $sacrificed = $this->asking("you've sacrificed an artifact this turn");
        $discarded = $this->asking("you've discarded a card this turn");
        $cast = $this->asking("you've cast an instant or sorcery spell this turn");
        $twice = $this->asking("you've cast two or more noncreature spells this turn");
        $descended = $this->asking('you descended this turn');
        $gone = $this->asking('a card left your graveyard this turn');
        $relic = $this->made(0, 'Artifact', 'Sacrifice this artifact: You gain 1 life.');
        $this->play('Creature — Bear');
        $this->assertAsks(false, $cast);
        $this->game->activate(0, $relic, 0);
        $this->settle();
        $this->assertAsks(true, $sacrificed);
        $this->assertAsks(true, $descended, 'A permanent card.');
        $this->assertAsks(false, $gone);
        $this->play('Sorcery', 'Return target artifact card from your graveyard to your hand.', ["o:{$relic}"]);
        $this->assertAsks(true, $gone);
        $this->assertAsks(true, $cast);
        $this->assertAsks(false, $twice);
        $this->assertAsks(false, $discarded);
        $this->play('Sorcery', 'Discard your hand.');
        $this->assertAsks(true, $discarded);
        $this->assertAsks(true, $twice);
    }

    public function testCastingAnotherSpellMakesOneCheaper(): void
    {
        $spell = $this->made(0, 'Sorcery', "This spell costs {2} less to cast if you've cast another spell this turn.\nDraw a card.", ['manaCost' => '{2}'], GameObject::HAND);
        $this->assertFalse($this->castable($spell));
        $this->play('Artifact');
        $this->assertTrue($this->castable($spell));
    }

    private function castable(int $id): bool
    {
        $this->restore();

        return in_array($id, array_column($this->game->plays(0), 'id'), true);
    }

    public function testCannotAttackUnless(): void
    {
        $serpent = $this->made(0, 'Creature — Serpent', "This creature can't attack unless there are two or more Islands on the battlefield.");
        $guard = $this->made(0, 'Creature — Bear', "This creature can't attack or block unless it's equipped.");
        $this->passUntil(Step::BeginCombat);
        $this->assertSame([], $this->game->attackCandidates());
        $this->battlefield(0, 'Island');
        $this->battlefield(1, 'Island');
        $sword = $this->made(0, 'Artifact — Equipment', 'Equip {1}');
        $this->restore();
        $this->assertSame([$serpent], $this->ids($this->game->attackCandidates()));
        $this->game->objects[$sword]->attachedTo = $guard;
        $this->restore();
        $this->assertSame([$serpent, $guard], $this->ids($this->game->attackCandidates()));
    }

    /** @return int[] */
    private function ids(array $objects): array
    {
        return array_values(array_map(fn ($object) => $object instanceof GameObject ? $object->id : $object, $objects));
    }

    public function testCannotBeBlockedAsLongAs(): void
    {
        $runner = $this->made(0, 'Creature — Bear', "This creature can't be blocked as long as you've sacrificed an artifact this turn.");
        $blocker = $this->made(1, 'Creature — Bear');
        $relic = $this->made(0, 'Artifact', 'Sacrifice this artifact: You gain 1 life.');
        $can = fn () => $this->game->canBlock($this->game->objects[$blocker], $this->game->objects[$runner]);
        $this->passUntil(Step::BeginCombat);
        $this->resolveOne();
        $this->game->declareAttackers(0, [$runner]);
        $this->assertTrue($can());
        $this->game->activate(0, $relic, 0);
        $this->settle();
        $this->assertFalse($can());
    }

    public function testWhatEquippedCreatureHasOnYourTurn(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $other = $this->made(0, 'Creature — Bear');
        $lance = $this->made(0, 'Artifact — Equipment', "During your turn, equipped creature gets +1/+0 and has first strike.\nEquip {1}");
        $this->game->objects[$lance]->attachedTo = $bear;
        $this->restore();
        $has = fn (int $id) => [$this->game->power($this->game->objects[$id]), $this->game->hasKeyword($this->game->objects[$id], 'first strike')];
        $this->assertSame([3, true], $has($bear));
        $this->assertSame([2, false], $has($other));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([2, false], $has($bear));
    }

    public function testAnAuraOnTheirCreatureAsksAboutYou(): void
    {
        $theirs = $this->made(1, 'Creature — Bear');
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature can't block as long as you control an artifact.");
        $this->game->objects[$aura]->attachedTo = $theirs;
        $this->made(1, 'Artifact');
        $this->restore();
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$theirs], "can't block"));
        $this->made(0, 'Artifact');
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$theirs], "can't block"));
    }

    public function testABonusThatWaits(): void
    {
        $banner = $this->made(0, 'Enchantment', 'As long as CARDNAME has two or more quest counters on it, creatures you control get +5/+5.');
        $bear = $this->made(0, 'Creature — Bear');
        $this->game->objects[$banner]->addCounters('quest', 1);
        $this->assertSame(2, $this->game->power($this->game->objects[$bear]));
        $this->game->objects[$banner]->addCounters('quest', 1);
        $this->restore();
        $this->assertSame(7, $this->game->power($this->game->objects[$bear]));
    }

    public function testManaOnlyWhileSomethingIsSo(): void
    {
        $verge = $this->made(0, 'Land', "{T}: Add {W}.\n{T}: Add {G}. Activate only if you control a Forest or a Plains.");
        $mox = $this->made(0, 'Artifact', '{T}: Add one mana of any color. Activate only if you control three or more artifacts.');
        $this->assertSame([$verge], array_keys($this->game->manaSources(0)));
        $this->assertSame(['W'], $this->game->manaSources(0)[$verge]['colors']);
        $this->made(0, 'Artifact');
        $this->made(0, 'Artifact');
        $this->battlefield(0, 'Forest');
        $this->restore();
        $sources = $this->game->manaSources(0);
        $this->assertSame(['W', 'G'], $sources[$verge]['colors']);
        $this->assertCount(5, $sources[$mox]['colors']);
        $spell = $this->made(0, 'Sorcery', 'You gain 3 life.', ['manaCost' => '{G}{R}'], GameObject::HAND);
        $this->game->objects[array_key_last($this->game->manaSources(0))]->tapped = true;
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame(23, $this->life(0));
        $this->assertTrue($this->game->objects[$mox]->tapped);
    }

    public function testManaSpentToCastIt(): void
    {
        $card = new CardDefinition(['name' => 'Two Colors', 'type' => 'Sorcery', 'text' => 'If {B} was spent to cast this spell, you gain 5 life.']);
        $this->assertSame('spent B', $card->effects[0]['ifCondition']);
        foreach ([['Swamp', 25], ['Mountain', 25]] as [$land, $life]) {
            $source = $this->battlefield(0, $land);
            $this->play('Sorcery', 'If {B} was spent to cast this spell, you gain 5 life.', more: ['manaCost' => '{1}']);
            $this->assertSame($life, $this->life(0));
            $this->assertTrue($this->game->objects[$source]->tapped);
        }
    }

    public function testAdamant(): void
    {
        $text = 'Adamant — If at least three red mana was spent to cast this spell, this creature enters with a +1/+1 counter on it.';
        $this->lands(0, 'Mountain', 2);
        $this->lands(0, 'Swamp', 1);
        $mixed = $this->play('Creature — Knight', $text, more: ['manaCost' => '{3}']);
        $this->assertSame(0, $this->game->objects[$mixed]->counter('+1/+1'));
        $this->lands(0, 'Mountain', 3);
        $red = $this->play('Creature — Knight', $text, more: ['manaCost' => '{3}']);
        $this->assertSame(1, $this->game->objects[$red]->counter('+1/+1'));
    }

    public function testEntersTappedOrNot(): void
    {
        $shy = 'If you control two or more other lands, this land enters tapped.';
        $bold = "This land enters tapped unless it's your turn.";
        foreach ([$shy, $bold] as $text) {
            $land = $this->made(0, 'Land', $text, zone: GameObject::HAND);
            $this->game->players[0]->landsPlayed = 0;
            $this->game->playLand(0, $land);
            $this->assertFalse($this->game->objects[$land]->tapped, $text);
        }
        $third = $this->made(0, 'Land', $shy, zone: GameObject::HAND);
        $this->game->players[0]->landsPlayed = 0;
        $this->game->playLand(0, $third);
        $this->assertTrue($this->game->objects[$third]->tapped);
    }

    public function testCountersHoweverItEnters(): void
    {
        $text = 'Revolt — This creature enters with two +1/+1 counters on it if a permanent left the battlefield under your control this turn.';
        $before = $this->play('Creature — Bear', $text);
        $this->assertSame(0, $this->game->objects[$before]->counter('+1/+1'));
        $dead = $this->made(0, 'Creature — Bear', $text, zone: GameObject::GRAVEYARD);
        $this->kill($before);
        $this->play('Sorcery', 'Return target creature card from your graveyard to the battlefield.', ["o:{$dead}"]);
        $this->assertSame(2, $this->game->objects[$dead]->counter('+1/+1'));
    }

    public function testAnInterveningIfAsksTwice(): void
    {
        $text = 'When this creature enters, if you control an artifact and an enchantment, you gain 3 life.';
        $this->play('Creature — Bear', $text);
        $this->assertSame(20, $this->life(0));
        $relic = $this->made(0, 'Artifact');
        $this->made(0, 'Enchantment');
        $this->play('Creature — Bear', $text);
        $this->assertSame(23, $this->life(0));
        $bear = $this->made(0, 'Creature — Bear', $text, zone: GameObject::HAND);
        $this->game->cast(0, $bear);
        $this->resolveOne();
        $this->assertCount(1, $this->game->stack);
        // Gone before it resolves: nothing happens (rule 603.4).
        $answer = $this->made(0, 'Instant', 'Destroy target artifact.', zone: GameObject::HAND);
        $this->game->cast(0, $answer, 0, ["o:{$relic}"]);
        $this->settle();
        $this->assertSame(23, $this->life(0));
    }

    public function testEntersOrAttacksIf(): void
    {
        $priest = $this->play('Creature — Vampire', 'Whenever this creature enters or attacks, if you have no cards in hand, you gain 2 life.');
        $this->assertSame(22, $this->life(0));
        $this->game->objects[$priest]->sick = false;
        $this->hand(0, 'Shock');
        $this->passUntil(Step::BeginCombat);
        $this->resolveOne();
        $this->game->declareAttackers(0, [$priest]);
        $this->assertSame([], $this->game->stack);
    }

    public function testAnOpponentsUpkeep(): void
    {
        $this->made(0, 'Artifact', "At the beginning of each opponent's upkeep, if that player has two or fewer cards in hand, this artifact deals 2 damage to that player.");
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->assertSame(18, $this->life(1));
        array_map(fn () => $this->hand(1, 'Shock'), range(1, 5));
        $this->passUntil(Step::Upkeep, 4);
        $this->assertSame([], $this->game->stack);
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)]);
    }

    public function testUnlessAndIfAfterAnEffect(): void
    {
        $this->play('Creature — Pirate', 'When this creature enters, you lose 2 life unless you control another Pirate.');
        $this->assertSame(18, $this->life(0));
        $this->play('Creature — Pirate', 'When this creature enters, you lose 2 life unless you control another Pirate.');
        $this->assertSame(18, $this->life(0));
        $this->play('Sorcery', 'You gain 3 life if you control a Bat.');
        $this->assertSame(18, $this->life(0));
        $this->made(0, 'Creature — Bat');
        $this->play('Sorcery', 'You gain 3 life if you control a Bat.');
        $this->assertSame(21, $this->life(0));
    }

    public function testSeveralLimitsAtOnce(): void
    {
        $asker = $this->made(0, 'Creature — Bear', '{0}: You gain 1 life. Activate only as a sorcery and only once each turn.');
        $turn = $this->made(0, 'Creature — Bear', '{0}: You gain 1 life. Activate only during your turn and only if you control an artifact.');
        $this->assertAsks(false, $turn);
        $this->made(0, 'Artifact');
        $this->assertAsks(true, $turn);
        $this->game->activate(0, $asker, 0);
        $this->assertAsks(false, $asker);
        $this->settle();
        $this->assertAsks(false, $asker, 'Once each turn.');
        $this->passUntil(Step::Upkeep, 3);
        $this->assertAsks(false, $asker, 'Not a main phase.');
        $this->assertAsks(true, $turn);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertAsks(true, $asker);
    }

    public function testReturningFromTheGraveyardOnlyIf(): void
    {
        $trudge = $this->made(0, 'Creature — Fungus', '{0}: Return this card from your graveyard to your hand. Activate only if you gained life this turn.', zone: GameObject::GRAVEYARD);
        try {
            $this->game->regrow(0, $trudge);
            $this->fail('No life was gained.');
        } catch (GameException) {
            $this->assertSame(GameObject::GRAVEYARD, $this->zone($trudge));
        }
        $this->play('Sorcery', 'You gain 1 life.');
        $this->game->regrow(0, $trudge);
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($trudge));
    }
}
