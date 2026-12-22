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
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What cards do to the abilities of other objects: have them trigger an
 * additional time or not at all, keep them from being activated, and have
 * them as their own.
 *
 * @covers \MTGPocket\Game\AbilityText
 * @covers \MTGPocket\Game\OtherAbilities
 */
final class AbilityTextTest extends GameTestCase
{
    private const GAINS = 'you gain 1 life.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a free card, and resolves everything. */
    private function casts(string $type, string $text = '', array $targets = [], int $seat = 0, array $more = []): int
    {
        $id = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->resolves();

        return $id;
    }

    private function uses(int $id, int $index = 0, array $targets = []): void
    {
        $seat = $this->game->objects[$id]->controller;
        $this->game->priority = $seat;
        $this->game->activate($seat, $id, $index, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->resolves();
    }

    private function resolves(): void
    {
        for ($i = 0; $i < 12 && $this->game->stack !== [] && $this->game->choiceAwaiting() === null; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->restore();
    }

    private function gains(int $n, callable $does, string $why = ''): void
    {
        $before = $this->life(0);
        $does();
        $this->assertSame($n, $this->life(0) - $before, $why);
    }

    private function kills(int $id, int $seat = 0): void
    {
        $this->casts('Instant', 'Destroy target permanent.', [$id], $seat);
        $this->assertNotSame(GameObject::BATTLEFIELD, $this->zone($id));
    }

    /** @return string[] What a permanent's activated abilities say. */
    private function abilities(int $id): array
    {
        return array_column($this->game->objects[$id]->definition()->activated, 'text');
    }

    private function canUse(int $id, int $index = 0): bool
    {
        $seat = $this->game->objects[$id]->controller;
        $this->game->priority = $seat;

        return $this->game->canActivate($seat, $id, $index);
    }

    /** @dataProvider wordings */
    public function testWordingsAreReadWhole(string $type, string $text, string $has): void
    {
        $card = new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']);
        $this->assertSame([], $card->unsupported, $text);
        $this->assertStringContainsString($has, str_replace('\\', '', (string) json_encode([$card->keywords, $card->anthem, $card->effects, $card->triggered, $card->activated, $card->aura, $card->equipment], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $text);
    }

    public static function wordings(): array
    {
        return [
            ['Artifact', 'If an artifact or creature entering causes a triggered ability of a permanent you control to trigger, that ability triggers an additional time.', '"on":"entering","what":"{artifact|creature}"'],
            ['Creature', 'If a triggered ability of a Shaman or another Wizard you control triggers, that ability triggers an additional time.', '"other":true'],
            ['Artifact — Equipment', 'If a triggered ability of equipped creature triggers, that ability triggers an additional time.', '"of":"self"'],
            ['Creature', 'If you casting or copying an instant or sorcery spell causes a triggered ability of a permanent you control to trigger, that ability triggers an additional time.', '"on":"casting"'],
            ['Creature', "Artifacts and creatures entering the battlefield don't cause abilities to trigger.", 'stops triggers'],
            ['Artifact', "Activated abilities of artifacts and creatures can't be activated unless they're mana abilities.", "nonmana abilities can't be activated"],
            ['Enchantment — Aura', "Enchant creature\nEnchanted creature gets -1/-1, and its activated abilities can't be activated.", "abilities can't be activated"],
            ['Enchantment — Aura', "Enchant permanent\nEnchanted permanent can't attack, block, or crew Vehicles. Its activated abilities can't be activated unless they're mana abilities.", "can't crew"],
            ['Sorcery', 'Detain up to two target creatures your opponents control.', '"distinctTargets":2'],
            ['Creature', 'Reader has all activated abilities of lands your opponents control except mana abilities.', '"but":"mana"'],
            ['Enchantment', 'You may spend mana as though it were mana of any color to cast planeswalker spells.', 'any mana for spells {planeswalker}'],
            ['Creature', "{T}: Tap another target nonland permanent. Its activated abilities can't be activated for as long as it remains tapped.", 'itself tapped'],
        ];
    }

    /** @dataProvider unread */
    public function testWordingsThatAreNotUnderstoodStayUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Artifact', 'text' => $text, 'manaCost' => '{1}']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            ['If a creature sneezing causes a triggered ability of a permanent you control to trigger, that ability triggers an additional time.'],
            ["Activated abilities of permanents with a nice frame can't be activated."],
            ['Reader has all activated abilities of cards you once owned.'],
            ['You may spend mana as though it were mana of any color to impress your friends.'],
        ];
    }

    public function testEnteringHasAbilitiesTriggerAgain(): void
    {
        $this->made(0, 'Artifact', 'If an artifact or creature entering causes a triggered ability of a permanent you control to trigger, that ability triggers an additional time.');
        $this->gains(2, fn () => $this->casts('Creature — Elf', 'When this creature enters, '.self::GAINS), 'its own');
        $this->made(0, 'Enchantment', 'Whenever a creature you control enters, '.self::GAINS);
        $this->made(0, 'Enchantment', 'Landfall — Whenever a land you control enters, '.self::GAINS);
        $this->gains(2, fn () => $this->casts('Creature — Elf'), 'that of another');
        $this->gains(1, fn () => $this->game->playLand(0, $this->hand(0, 'Forest')) ?? $this->resolves(), 'a land is neither');
        $this->gains(0, fn () => $this->casts('Creature — Elf', 'Flash', [], 1), 'not yours');
        $this->made(0, 'Artifact', 'If an artifact or creature entering causes a triggered ability of a permanent you control to trigger, that ability triggers an additional time.');
        $this->gains(3, fn () => $this->casts('Creature — Elf'), 'two of them add up');
    }

    public function testOnlyTheAbilitiesOfItsControllerTriggerAgain(): void
    {
        $this->made(1, 'Artifact', 'If a permanent entering causes a triggered ability of a permanent you control to trigger, that ability triggers an additional time.');
        $this->gains(1, fn () => $this->casts('Creature — Elf', 'When this creature enters, '.self::GAINS));
    }

    public function testDyingHasAbilitiesTriggerAgain(): void
    {
        $this->made(0, 'Creature — Human', 'If a creature dying causes a triggered ability of a permanent you control to trigger, that ability triggers an additional time.');
        $this->gains(2, fn () => $this->kills($this->made(0, 'Creature — Elf', 'When this creature dies, '.self::GAINS)), 'its own');
        $this->made(0, 'Enchantment', 'Whenever a creature dies, '.self::GAINS);
        $this->gains(2, fn () => $this->kills($this->made(1, 'Creature — Elf')), 'any creature');
        $this->gains(4, fn () => $this->kills($this->made(0, 'Creature — Elf', 'When this creature leaves the battlefield, '.self::GAINS)), 'it leaves the battlefield too: one from each, twice');
    }

    public function testAttackingHasAbilitiesTriggerAgain(): void
    {
        $this->made(0, 'Creature — Fox', 'If a creature attacking causes a triggered ability of a permanent you control to trigger, that ability triggers an additional time.');
        $attacker = $this->made(0, 'Creature — Elf', 'Whenever this creature attacks, '.self::GAINS);
        $this->passUntil(Step::DeclareAttackers);
        $this->gains(2, function () use ($attacker): void {
            $this->game->declareAttackers(0, [$attacker]);
            $this->resolves();
        });
    }

    public function testAbilitiesOfSomeCreaturesTriggerAgain(): void
    {
        $this->made(0, 'Creature — Wizard', 'If a triggered ability of a Shaman or another Wizard you control triggers, that ability triggers an additional time.
Whenever you gain life, scry 1.');
        $text = 'When this creature enters, target opponent loses 1 life.';
        foreach (['Wizard' => 2, 'Shaman' => 4, 'Elf' => 5] as $type => $lost) {
            $this->casts("Creature — {$type}", $text);
            while ($this->game->triggerAwaitingTargets() !== null) {
                $this->game->chooseTriggerTargets(0, ['p:1']);
            }
            $this->resolves();
            $this->assertSame(20 - $lost, $this->life(1), $type);
        }
    }

    public function testEquippedCreatureTriggersAgain(): void
    {
        $elf = $this->made(0, 'Creature — Elf', 'Whenever you cast an instant spell, '.self::GAINS);
        $staff = $this->made(0, 'Artifact — Equipment', 'If a triggered ability of equipped creature triggers, that ability triggers an additional time.
Equip {0}');
        $this->gains(1, fn () => $this->casts('Instant', 'Scry 1.') !== 0 && $this->arranges());
        $this->uses($staff, 0, [$elf]);
        $this->gains(2, fn () => $this->casts('Instant', 'Scry 1.') !== 0 && $this->arranges());
    }

    private function arranges(): void
    {
        for ($i = 0; $i < 5 && ($this->game->stack !== [] || $this->game->choiceAwaiting() !== null); $i++) {
            if ($this->game->choiceAwaiting() !== null) {
                $this->game->arrange(0, []);
            }
            $this->resolves();
        }
    }

    public function testCreaturesEnteringOrDyingTriggerNothing(): void
    {
        $bird = $this->made(1, 'Creature — Faerie', "Creatures entering or dying don't cause abilities to trigger.");
        $this->made(0, 'Enchantment', 'Whenever a creature dies, '.self::GAINS);
        $this->gains(0, fn () => $this->casts('Creature — Elf', 'When this creature enters, '.self::GAINS));
        $this->gains(0, fn () => $this->kills($this->made(0, 'Creature — Elf')));
        $this->gains(1, fn () => $this->casts('Artifact', 'When this artifact enters, '.self::GAINS), 'an artifact does');
        $this->casts('Instant', 'Exile target creature.', [$bird]);
        $this->gains(1, fn () => $this->casts('Creature — Elf', 'When this creature enters, '.self::GAINS));
    }

    public function testOnlyTheAbilitiesOfOpponentsAreStopped(): void
    {
        $this->made(0, 'Creature — Praetor', "Permanents entering don't cause abilities of permanents your opponents control to trigger.");
        $this->gains(1, fn () => $this->casts('Creature — Elf', 'When this creature enters, '.self::GAINS));
        $this->casts('Creature — Elf', "Flash\nWhen this creature enters, you gain 5 life.", [], 1);
        $this->assertSame(20, $this->life(1));
    }

    public function testActivatedAbilitiesOfEveryArtifactAreStopped(): void
    {
        $mine = $this->made(0, 'Artifact', '{T}: You gain 1 life.');
        $theirs = $this->made(1, 'Artifact', '{T}: You gain 1 life.');
        $creature = $this->made(0, 'Creature — Elf', '{0}: You gain 1 life.');
        $rock = $this->made(0, 'Artifact', '{T}: Add {R}.');
        $silence = $this->made(1, 'Enchantment', "Activated abilities of artifacts can't be activated.");
        $this->restore();
        $this->assertSame([false, false, true], array_map($this->canUse(...), [$mine, $theirs, $creature]));
        $bolt = $this->made(0, 'Instant', 'You gain 1 life.', ['manaCost' => '{R}'], GameObject::HAND);
        $this->game->priority = 0;
        $this->assertFalse($this->game->canCast(0, $bolt), 'mana abilities too');
        $this->casts('Instant', 'Destroy target enchantment.', [$silence]);
        $this->assertTrue($this->canUse($mine));
        $this->assertTrue($this->game->canCast(0, $bolt));
        $this->assertFalse($this->game->objects[$rock]->tapped);
    }

    public function testManaAbilitiesMayBeLeftAlone(): void
    {
        $this->made(0, 'Artifact', '{T}: Add {R}.');
        $gun = $this->made(0, 'Artifact', '{T}: You gain 1 life.');
        $this->made(1, 'Artifact', "Activated abilities of artifacts and creatures can't be activated unless they're mana abilities.");
        $this->assertFalse($this->canUse($gun));
        $this->assertTrue($this->game->canCast(0, $this->made(0, 'Instant', 'You gain 1 life.', ['manaCost' => '{R}'], GameObject::HAND)));
    }

    public function testDetainLastsUntilYourNextTurn(): void
    {
        $elf = $this->made(1, 'Creature — Elf', '{0}: You gain 1 life.');
        $this->casts('Sorcery', 'Detain target creature an opponent controls.', [$elf]);
        $this->assertFalse($this->canUse($elf));
        $this->game->priority = 0;
        $this->passUntil(Step::PrecombatMain, 2);
        $this->restore();
        $this->assertFalse($this->canUse($elf));
        $this->assertNotContains($elf, $this->game->attackCandidates());
        $this->game->priority = 1;
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertTrue($this->canUse($elf));
    }

    public function testAbilitiesAreStoppedWhileItStaysTapped(): void
    {
        $gun = $this->made(1, 'Artifact', '{0}: You gain 1 life.');
        $net = $this->made(0, 'Artifact', "{T}: Tap another target nonland permanent. Its activated abilities can't be activated for as long as it remains tapped.");
        $this->uses($net, 0, [$gun]);
        $this->assertFalse($this->canUse($gun));
        $this->casts('Instant', 'Untap target permanent.', [$gun], 1);
        $this->assertTrue($this->canUse($gun));
    }

    public function testACounteredAbilityStopsItsPermanent(): void
    {
        $gun = $this->made(0, 'Artifact', "{0}: You gain 1 life.\n{0}: You gain 2 life.");
        $this->game->priority = 0;
        $this->game->activate(0, $gun, 0, []);
        $this->casts('Instant', "Counter target activated or triggered ability. If a permanent's ability is countered this way, activated abilities of that permanent can't be activated this turn.", ["s:{$this->game->stack[0]['id']}"], 1);
        $this->assertSame(20, $this->life(0));
        $this->assertFalse($this->canUse($gun));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertTrue($this->canUse($gun));
    }

    public function testACounteredAbilityIsLostWhileTheCreatureStays(): void
    {
        $elf = $this->made(0, 'Creature — Elf', "Flying\n{0}: You gain 1 life.");
        $this->game->priority = 0;
        $this->game->activate(0, $elf, 0, []);
        $id = $this->made(1, 'Creature — Merfolk', "Flash\nWhen this creature enters, counter up to one target activated or triggered ability. If an ability of an artifact, creature, or planeswalker is countered this way, that permanent loses all abilities for as long as this creature remains on the battlefield.", [], GameObject::HAND);
        $this->game->priority = 1;
        $this->game->cast(1, $id, 0, []);
        $this->resolveOne();
        $this->game->chooseTriggerTargets(1, ["s:{$this->game->stack[0]['id']}"]);
        $this->resolves();
        $this->assertSame(20, $this->life(0));
        $this->assertSame([], $this->abilities($elf));
        $this->kills($id);
        $this->assertCount(1, $this->abilities($elf));
    }

    public function testAPermanentHasTheAbilitiesOfCardsInGraveyards(): void
    {
        $ooze = $this->made(0, 'Creature — Ooze', 'As long as this creature is on the battlefield, it has all activated abilities of all creature cards in all graveyards.');
        $this->assertSame([], $this->abilities($ooze));
        $elf = $this->made(1, 'Creature — Elf', "{0}: You gain 2 life.\nWhenever you gain life, you lose 5 life.");
        $this->made(0, 'Artifact', '{0}: You gain 9 life.', [], GameObject::GRAVEYARD);
        $this->kills($elf);
        $this->assertCount(1, $this->abilities($ooze), 'Only that of the creature, and not its triggered one.');
        $this->gains(2, fn () => $this->uses($ooze));
        $this->casts('Instant', 'Exile target card from a graveyard.', [$elf]);
        $this->assertSame([], $this->abilities($ooze));
    }

    public function testAPermanentHasTheAbilitiesOfOthersOnTheBattlefield(): void
    {
        $kraj = $this->made(0, 'Creature — Ooze', 'This creature has all activated abilities of each other creature with a +1/+1 counter on it.');
        $elf = $this->made(1, 'Creature — Elf', '{T}: You gain 1 life.');
        $this->restore();
        $this->assertSame([], $this->abilities($kraj));
        $this->casts('Instant', 'Put a +1/+1 counter on target creature.', [$elf]);
        $this->assertCount(1, $this->abilities($kraj));
        $this->gains(1, fn () => $this->uses($kraj));
        $this->assertTrue($this->game->objects[$kraj]->tapped);
        $this->assertFalse($this->game->objects[$elf]->tapped, 'It taps itself.');
    }

    public function testTwoThatHaveEachOthersAbilitiesDoNotGrow(): void
    {
        $text = "This creature has all activated abilities of creatures you control that don't have the same name as this creature.";
        $first = $this->made(0, 'Creature — Toy', $text."\n{0}: You gain 1 life.");
        $second = $this->made(0, 'Creature — Toy', $text."\n{0}: You gain 2 life.");
        for ($i = 0; $i < 4; $i++) {
            $this->casts('Instant', 'You gain 1 life.');
        }
        $this->assertCount(2, $this->abilities($first));
        $this->assertCount(2, $this->abilities($second));
    }

    public function testCreaturesHaveTheAbilitiesOfWhatAnotherExiled(): void
    {
        $land = $this->made(0, 'Land', '{T}: You gain 1 life.', ['manaCost' => ''], GameObject::GRAVEYARD);
        $steward = $this->made(0, 'Creature — Elf', "{0}: Exile target land card from your graveyard.\nCreatures you control have all activated abilities of all land cards exiled with this creature.");
        $elf = $this->made(0, 'Creature — Elf');
        $theirs = $this->made(1, 'Creature — Elf');
        $this->uses($steward, 0, [$land]);
        $this->assertSame([1, 0], [count($this->abilities($elf)), count($this->abilities($theirs))]);
        $this->gains(1, fn () => $this->uses($elf));
        $this->kills($steward);
        $this->assertSame([], $this->abilities($elf));
    }

    public function testManaOfAnyColorForAbilities(): void
    {
        $this->lands(0, 'Mountain', 3);
        $elf = $this->made(0, 'Creature — Elf', '{1}{U}{U}: You gain 1 life.');
        $spell = $this->made(0, 'Instant', 'You gain 1 life.', ['manaCost' => '{U}'], GameObject::HAND);
        $this->assertFalse($this->canUse($elf));
        $this->made(0, 'Artifact', 'You may spend mana as though it were mana of any color to activate abilities of creatures you control.');
        $this->assertTrue($this->canUse($elf));
        $this->assertFalse($this->game->canCast(0, $spell), 'Not for spells.');
        $this->made(0, 'Artifact', 'You may spend mana as though it were mana of any color.');
        $this->assertTrue($this->game->canCast(0, $spell));
        $this->gains(1, fn () => $this->uses($elf));
        $this->assertFalse($this->canUse($elf), 'Three mana it still costs.');
    }

    public function testManaOfAnyColorDoesNotMakeColorsCheaper(): void
    {
        $this->lands(0, 'Mountain', 1);
        $this->made(0, 'Artifact', 'You may spend mana as though it were mana of any color.');
        $this->made(0, 'Artifact', 'Instant spells you cast cost {3} less to cast.');
        $two = $this->made(0, 'Instant', 'You gain 1 life.', ['manaCost' => '{1}{U}{U}'], GameObject::HAND);
        $one = $this->made(0, 'Instant', 'You gain 1 life.', ['manaCost' => '{1}{U}'], GameObject::HAND);
        $this->game->priority = 0;
        $this->assertSame([false, true], [$this->game->canCast(0, $two), $this->game->canCast(0, $one)]);
    }
}
