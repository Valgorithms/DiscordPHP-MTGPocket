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
 * Trigger events said in several parts, and the events added with them, read and played.
 *
 * Most watchers here gain their controller 1 life, so what triggered, and how often, is a life total.
 *
 * @covers \MTGPocket\Game\EventText
 * @covers \MTGPocket\Game\TriggerText
 */
final class EventTextTest extends GameTestCase
{
    /** Gone at will, without gaining life. */
    private const string SACRIFICED = 'Sacrifice this creature: Target player mills a card.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** A card made for a test, whose whole text must be read. */
    private function made(int $seat, string $type, string $text = '', array $more = [], string $zone = GameObject::BATTLEFIELD): int
    {
        static $made = 0;
        $card = $more + ['name' => 'Waiting Fixture '.++$made, 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
        $this->assertSame([], (new CardDefinition($card))->unsupported, $text);

        return $this->game->addCard($seat, $card, $zone)->id;
    }

    /** An enchantment of Alice's that gains her 1 life whenever something happens. */
    private function watch(string $event, int $seat = 0): int
    {
        return $this->made($seat, 'Enchantment', "{$event}, you gain 1 life.");
    }

    /** Casts a card for free, and lets everything resolve. */
    private function play(string $type, string $text = '', array $targets = [], array $more = [], int $x = 0): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $this->game->cast(0, $id, $x, $targets);
        $this->settle();

        return $id;
    }

    /** Resolves the stack, saving and loading before every step. */
    private function settle(): void
    {
        for ($i = 0; $i < 12 && $this->game->stack !== []; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->assertSame([], $this->game->stack);
    }

    private function assertGains(int $life, \Closure $does, string $why = '', int $seat = 0): void
    {
        $before = $this->life($seat);
        $does();
        $this->settle();
        $this->assertSame($life, $this->life($seat) - $before, $why);
    }

    private function assertStats(int $power, int $toughness, int $id, string $why = ''): void
    {
        $this->restore();
        $object = $this->game->objects[$id];
        $this->assertSame([$power, $toughness], [$this->game->power($object), $this->game->toughness($object)], $why);
    }

    /** @return array<int, array> The triggers a card has with this text. */
    private function triggers(string $text, array $more = []): array
    {
        $card = new CardDefinition($more + ['name' => 'Zorp', 'type' => 'Creature — Bear', 'text' => $text, 'power' => '2', 'toughness' => '2']);
        $this->assertSame([], $card->unsupported, $text);

        return $card->triggered;
    }

    /** @dataProvider unread */
    public function testAnEventThatIsNotWhollyReadLeavesTheLineUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Left Over', 'type' => 'Creature — Bear', 'text' => $text, 'power' => '1', 'toughness' => '1']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return array_map(fn (string $text) => [$text], [
            'Whenever Left Over enters or sneezes, draw a card.',
            'Whenever Left Over sneezes or attacks, draw a card.',
            'Whenever Left Over attacks while the moon is full, draw a card.',
            'Whenever Left Over attacks during a full moon, draw a card.',
            'When Left Over enters and whenever a player sneezes, draw a card.',
            'Whenever Left Over enters or attacks, do a dance.',
            'When you control no feelings, sacrifice Left Over.',
            // These words say when an ability works.
            'Max speed — Whenever Left Over attacks or sneezes, draw a card.',
            // No type was chosen.
            'Whenever you cast a spell of the chosen type, draw a card.',
        ]);
    }

    public function testJoinedEventsAreOneAbilityEach(): void
    {
        $this->assertSame(['enters', 'attacks'], array_column($this->triggers('Whenever this creature enters or attacks, draw a card.'), 'event'));
        $this->assertSame(['you_scry', 'you_surveil'], array_column($this->triggers('Whenever you scry or surveil, draw a card.'), 'event'));
        $this->assertSame(['attacks', 'attached_attacks'], array_column($this->triggers('Whenever this creature or equipped creature attacks, draw a card.'), 'event'));
        $this->assertSame(['cast_instant_sorcery', 'you_copy_kind'], array_column($this->triggers('Magecraft — Whenever you cast or copy an instant or sorcery spell, draw a card.'), 'event'));
        $both = $this->triggers('Vivid — When this creature enters and whenever you gain life, draw a card.');
        $this->assertSame(['enters', 'gain_life'], array_column($both, 'event'));
        // Players see the whole line.
        $this->assertSame(['Vivid — When CARDNAME enters and whenever you gain life, draw a card.'], array_unique(array_column($both, 'text')));
    }

    public function testOneEventOfTwoKindsHappensOnce(): void
    {
        $this->watch('Whenever another creature or artifact you control enters');
        $this->watch('Whenever you sacrifice an artifact or creature');
        $this->watch('Whenever you cast an artifact or creature spell');
        $golem = null;
        $this->assertGains(2, function () use (&$golem): void {
            $golem = $this->play('Artifact Creature — Golem', self::SACRIFICED);
        }, 'cast once, entered once');
        $this->assertGains(1, fn () => $this->game->activate(0, $golem, 0, ['p:0']), 'sacrificed once');
    }

    public function testDuringYourTurnAndWhile(): void
    {
        $this->watch('Whenever you draw a card during your turn');
        $this->watch('Whenever you draw a card while you control a creature');
        $this->assertGains(1, fn () => $this->play('Sorcery', 'Draw a card.'));
        $this->made(0, 'Creature — Bear');
        $this->assertGains(2, fn () => $this->play('Sorcery', 'Draw a card.'));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->pass($this->game->priority);
        $this->assertGains(1, fn () => $this->play('Instant', 'Draw a card.'), "on Bob's turn");
    }

    public function testAStateTriggersOnceUntilItIsDealtWith(): void
    {
        $island = $this->lands(0, 'Island', 1)[0];
        $serpent = $this->made(0, 'Creature — Serpent', 'When you control no Islands, sacrifice this creature.');
        $this->play('Sorcery', 'You gain 1 life.');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($serpent));
        // Bounced: it triggers, and only once while it waits.
        $this->game->cast(0, $this->made(0, 'Sorcery', "Return target land to its owner's hand.", [], GameObject::HAND), 0, ["o:{$island}"]);
        $this->resolveOne();
        $this->assertCount(1, $this->game->stack);
        $this->restore();
        $this->game->pass($this->game->priority);
        $this->assertCount(1, $this->game->stack);
        // It has already triggered: an Island now does not save it.
        $this->game->pass($this->game->priority);
        $this->assertSame([], $this->game->stack);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($serpent));
    }

    public function testCardsLeavingAndEnteringAGraveyard(): void
    {
        $this->watch('Whenever one or more cards leave your graveyard');
        $this->watch('Whenever a creature card leaves your graveyard');
        $bear = $this->made(0, 'Creature — Bear', '', [], GameObject::GRAVEYARD);
        $this->made(0, 'Artifact', '', [], GameObject::GRAVEYARD);
        $theirs = $this->made(1, 'Creature — Bear', '', [], GameObject::GRAVEYARD);
        $this->assertGains(0, fn () => $this->play('Sorcery', 'Exile target card from a graveyard.', ["o:{$theirs}"]), "Bob's graveyard");
        $this->assertGains(2, fn () => $this->play('Sorcery', 'Return target creature card from your graveyard to your hand.', ["o:{$bear}"]));

        $this->watch('Whenever a creature card is put into your graveyard from anywhere');
        $this->watch('Whenever one or more creature cards are put into your graveyard from anywhere');
        $this->watch('Whenever a card is put into an opponent\'s graveyard from anywhere');
        $this->made(0, 'Creature — Bear', '', [], GameObject::BATTLEFIELD);
        $this->made(0, 'Creature — Bear', '', [], GameObject::BATTLEFIELD);
        $mine = [$this->made(0, 'Creature — Ox'), $this->made(1, 'Creature — Ox')];
        $this->assertGains(2, fn () => $this->play('Sorcery', 'Destroy target creature.', ["o:{$mine[0]}"]), 'the sorcery is no creature card');
        $this->assertGains(1, fn () => $this->play('Sorcery', 'Destroy target creature.', ["o:{$mine[1]}"]));
        // Two at once: each, and one or more once.
        $this->assertGains(3, fn () => $this->play('Sorcery', 'Destroy all creatures.'));
    }

    public function testBecomingUntappedAndEnteringTapped(): void
    {
        $inspired = $this->made(0, 'Creature — Bear', "Inspired — Whenever this creature becomes untapped, put a +1/+1 counter on it.\nWhenever this creature becomes tapped, you gain 1 life.");
        $this->watch('Whenever a permanent you control becomes untapped');
        $this->assertGains(1, fn () => $this->play('Sorcery', 'Tap target creature.', ["o:{$inspired}"]));
        $this->assertStats(2, 2, $inspired);
        $this->assertGains(1, fn () => $this->play('Sorcery', 'Untap target creature.', ["o:{$inspired}"]));
        $this->assertStats(3, 3, $inspired);
        $this->assertGains(0, fn () => $this->play('Sorcery', 'Untap target creature.', ["o:{$inspired}"]), 'it was untapped already');
        // Leaving tapped and coming back untapped is neither.
        $this->play('Sorcery', 'Tap target creature.', ["o:{$inspired}"]);
        $this->assertGains(0, fn () => $this->play('Sorcery', "Exile target creature you control, then return it to the battlefield under its owner's control.", ["o:{$inspired}"]));
        $this->assertStats(2, 2, $inspired);
        // Entering tapped is not becoming tapped.
        $this->watch('Whenever a creature you control becomes tapped');
        $this->assertGains(0, fn () => $this->play('Creature — Bear', 'This creature enters tapped.'));
    }

    public function testCopyingASpell(): void
    {
        $this->watch('Magecraft — Whenever you cast or copy an instant or sorcery spell');
        $spell = $this->made(0, 'Sorcery', 'Draw a card.', [], GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->resolveOne();
        $id = array_values($this->game->stack)[0]['id'];
        $this->assertGains(2, fn () => $this->game->cast(0, $this->made(0, 'Instant', 'Copy target instant or sorcery spell.', [], GameObject::HAND), 0, ["s:{$id}"]), 'cast one, copied one');
    }

    public function testWhatASpellTargets(): void
    {
        $this->watch('Repartee — Whenever you cast an instant or sorcery spell that targets a creature');
        $this->watch('Whenever you cast a spell that targets a creature you don\'t control');
        [$mine, $theirs] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        $this->assertGains(1, fn () => $this->play('Sorcery', 'Untap target creature.', ["o:{$mine}"]));
        $this->assertGains(2, fn () => $this->play('Sorcery', 'Untap target creature.', ["o:{$theirs}"]));
        $this->assertGains(0, fn () => $this->play('Sorcery', 'Target player mills a card.', ['p:1']));
        $this->assertGains(0, fn () => $this->play('Creature — Bear'));
    }

    public function testDamage(): void
    {
        $this->watch('Whenever an opponent is dealt noncombat damage');
        $counting = $this->made(0, 'Creature — Bear', "Whenever an opponent is dealt damage, put that many +1/+1 counters on this creature.\nWhenever you're dealt damage, you may put that many +1/+1 counters on this creature.");
        $hurt = $this->made(0, 'Creature — Wall', 'Defender', ['toughness' => '9']);
        $this->made(0, 'Enchantment', 'Whenever a creature you control is dealt damage, put a +1/+1 counter on it.');
        $this->assertGains(1, fn () => $this->play('Sorcery', 'Zap deals 3 damage to target player.', ['p:1'], ['name' => 'Zap']));
        $this->assertStats(5, 5, $counting);
        $this->play('Sorcery', 'Zing deals 3 damage to target creature.', ["o:{$hurt}"], ['name' => 'Zing']);
        $this->assertStats(3, 10, $hurt);
        $this->assertStats(5, 5, $counting);
        // In combat: damage, but not noncombat damage.
        $this->passUntil(Step::DeclareAttackers, 1);
        $this->assertGains(0, function () use ($counting): void {
            $this->game->declareAttackers(0, [$counting]);
            $this->passUntil(Step::PostcombatMain);
        });
        $this->assertStats(10, 10, $counting);
    }

    public function testBattalionAndPackTactics(): void
    {
        $battalion = $this->made(0, 'Creature — Soldier', 'Battalion — Whenever this creature and at least two other creatures attack, you gain 1 life.');
        $tactics = $this->made(0, 'Creature — Soldier', 'Pack tactics — Whenever this creature attacks, if you attacked with creatures with total power 6 or greater this combat, you gain 1 life.');
        $third = $this->made(0, 'Creature — Soldier');
        foreach ([[1, [$battalion, $tactics], 0], [3, [$battalion, $tactics, $third], 2]] as [$turn, $attackers, $life]) {
            $this->passUntil(Step::DeclareAttackers, $turn);
            $this->assertGains($life, fn () => $this->game->declareAttackers(0, $attackers));
        }
    }

    public function testWhatItWasAsItDied(): void
    {
        $this->watch('Whenever a creature you control with toughness 4 or greater dies');
        $self = $this->made(0, 'Creature — Wall', 'Whenever a nontoken creature you control with a +1/+1 counter on it dies, you gain 1 life.', ['toughness' => '3']);
        $kill = fn (int $id) => fn () => $this->play('Sorcery', 'Destroy target creature.', ["o:{$id}"]);
        $this->assertGains(0, $kill($this->made(0, 'Creature — Bear')));
        $this->assertGains(1, $kill($this->made(0, 'Creature — Wall', '', ['toughness' => '4'])));
        // Grown as it died, by a counter; and it counts itself.
        $this->play('Sorcery', 'Put a +1/+1 counter on target creature.', ["o:{$self}"]);
        $this->assertGains(2, $kill($self));
        $this->assertGains(0, $kill($this->made(1, 'Creature — Wall', '', ['toughness' => '4'])), "Bob's");
    }

    public function testCastWithManyManaOrX(): void
    {
        $this->watch('Whenever you cast a noncreature spell, if at least four mana was spent to cast it');
        $this->made(0, 'Enchantment', 'Whenever you cast a spell with {X} in its mana cost, create a 0/0 green Hydra creature token, then put X +1/+1 counters on it.');
        $this->lands(0, 'Forest', 9);
        $this->assertGains(0, fn () => $this->play('Sorcery', 'Draw a card.', [], ['manaCost' => '{3}']));
        $this->assertGains(1, fn () => $this->play('Sorcery', 'Draw a card.', [], ['manaCost' => '{X}{G}'], 3));
        $hydra = array_values(array_filter($this->game->battlefield, fn (int $id) => str_starts_with($this->game->objects[$id]->name(), 'Hydra')));
        $this->assertCount(1, $hydra);
        $this->assertStats(3, 3, $hydra[0]);
    }

    public function testXAsItWasCast(): void
    {
        $this->lands(0, 'Forest', 4);
        $this->assertGains(3, fn () => $this->play('Creature — Bear', 'When this creature enters, you gain X life.', [], ['manaCost' => '{X}{G}'], 3));
        // Not cast, it has no X.
        $bear = $this->made(0, 'Creature — Bear', 'When this creature enters, you gain X life.', ['manaCost' => '{X}{G}'], GameObject::GRAVEYARD);
        $this->assertGains(0, fn () => $this->play('Sorcery', 'Return target creature card from your graveyard to the battlefield.', ["o:{$bear}"]));
    }

    public function testKickedAsItWasCast(): void
    {
        $this->lands(0, 'Forest', 1);
        $card = ['Creature — Bear', "Kicker {G}\nWhen you cast this spell, if it was kicked, you gain 1 life.", [], GameObject::HAND];
        $this->assertGains(0, fn () => $this->game->cast(0, $this->made(0, ...$card)));
        $this->assertGains(1, fn () => $this->game->cast(0, $this->made(0, ...$card), 0, [], 'kick'));
    }

    public function testTheChosenType(): void
    {
        $this->made(0, 'Creature — Elf');
        $this->play('Artifact', "As this artifact enters, choose a creature type.\nWhenever you cast a creature spell of the chosen type, you gain 1 life.");
        $this->assertGains(1, fn () => $this->play('Creature — Elf'));
        $this->assertGains(0, fn () => $this->play('Creature — Goblin'));
    }

    public function testWhatIsAttachedIsIt(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $this->made(0, 'Creature — Ox');
        $equip = $this->made(0, 'Artifact — Equipment', "Whenever equipped creature attacks alone, it gets +1/+1 until end of turn for each other creature you control.\nWhenever equipped creature becomes blocked, put a +1/+1 counter on it.\nWhenever equipped creature becomes tapped, untap it.\nEquip {0}");
        $wall = $this->made(1, 'Creature — Wall', 'Defender', ['power' => '0', 'toughness' => '9']);
        $this->game->activate(0, $equip, 0, ["o:{$bear}"]);
        $this->settle();
        $this->passUntil(Step::DeclareAttackers, 1);
        $this->game->declareAttackers(0, [$bear]);
        $this->settle();
        $this->assertStats(3, 3, $bear, 'one other creature');
        $this->assertFalse($this->game->objects[$bear]->tapped);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$wall => $bear]);
        $this->settle();
        $this->assertStats(4, 4, $bear);
        $this->assertSame(0, $this->game->objects[$equip]->counter('+1/+1'));
    }

    public function testPayingForAnotherCreature(): void
    {
        $this->made(0, 'Enchantment', 'Whenever another creature you control enters, you may pay {G}. If you do, put a +1/+1 counter on it.');
        $this->lands(0, 'Forest', 1);
        $bear = $this->play('Creature — Bear');
        $this->assertStats(3, 3, $bear);
    }

    public function testAnEnchantmentCreatureToken(): void
    {
        $token = $this->triggers('Inspired — Whenever this creature becomes untapped, create a 2/2 blue Bird enchantment creature token with flying.')[0]['effects'][0]['token'];
        $this->assertSame([['Enchantment', 'Creature'], ['Bird'], 'Bird Token'], [$token['types'], $token['subtypes'], $token['name']]);
    }

    public function testTappingItself(): void
    {
        $bear = $this->made(0, 'Creature — Bear', '{0}: This creature gains indestructible until end of turn. Tap it.');
        $this->game->activate(0, $bear, 0);
        $this->settle();
        $this->assertTrue($this->game->objects[$bear]->tapped);
    }

    public function testDayAndNight(): void
    {
        $this->watch('Whenever day becomes night or night becomes day');
        $day = $this->made(0, 'Creature — Bear', 'Daybound', ['name' => 'Sunny Fixture', 'back' => ['name' => 'Moonlit Fixture', 'type' => 'Creature — Wolf', 'text' => 'Nightbound', 'power' => '3', 'toughness' => '3']], GameObject::HAND);
        $this->assertGains(0, fn () => $this->game->cast(0, $day), 'it was neither');
        $this->assertSame('day', $this->game->dayNight);
        $this->assertGains(0, fn () => $this->passUntil(Step::PrecombatMain, 2), 'a spell was cast');
        $this->assertGains(1, fn () => $this->passUntil(Step::PrecombatMain, 3));
        $this->assertSame('night', $this->game->dayNight);
        $this->assertGains(0, fn () => $this->passUntil(Step::PrecombatMain, 4));
    }

    public function testEnergyAndSacrifice(): void
    {
        $this->watch('Whenever you get one or more {E}');
        $this->assertGains(1, fn () => $this->play('Sorcery', 'You get {E}{E}{E}.'));
        [$goes, $dies] = [$this->made(0, 'Creature — Bear', $text = self::SACRIFICED."\nWhen you sacrifice this creature, you gain 1 life."), $this->made(0, 'Creature — Bear', $text)];
        $this->assertGains(1, fn () => $this->game->activate(0, $goes, 0, ['p:0']));
        $this->assertGains(0, fn () => $this->play('Sorcery', 'Destroy target creature.', ["o:{$dies}"]));
    }
}
