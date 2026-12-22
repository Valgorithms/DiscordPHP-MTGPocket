<?php

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

declare(strict_types=1);

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Abilities that work while their card is in a graveyard, what a player must
 * sacrifice, and the Ring's temptations.
 *
 * @covers \MTGPocket\Game\InGraveyardText
 */
final class InGraveyardTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a card for free, at these, and resolves what there is. */
    private function casts(string $type, string $text = '', array $targets = [], array $more = [], int $seat = 0): int
    {
        $id = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->settle();

        return $id;
    }

    /** Uses an ability, and resolves what there is. */
    private function uses(int $id, array $targets = []): void
    {
        $this->game->priority = 0;
        $this->game->activate(0, $id, 0, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->settle();
    }

    private function buried(string $type, string $text, array $more = [], int $seat = 0): int
    {
        return $this->made($seat, $type, $text, $more, GameObject::GRAVEYARD);
    }

    private function creature(int $seat = 0, string $text = '', string $type = 'Creature', array $more = []): int
    {
        return $this->made($seat, $type, $text, $more);
    }

    /** Answers whether to do what may be done. */
    private function answers(string $option = 'accept', string $kind = 'optional_cost'): void
    {
        $this->assertSame($kind, $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseOptional(0, $kind, $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    private function picks(int $card): void
    {
        $this->assertSame('pick', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->choosePick($this->game->choiceAwaiting()['seat'], $this->game->choiceAwaiting()['id'], $card);
        $this->settle();
    }

    private function assertRefused(\Closure $does, string $why): void
    {
        try {
            $does();
        } catch (GameException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail($why);
    }

    /** Destroys a permanent. */
    private function destroys(int $id): void
    {
        $this->casts('Instant', 'Destroy target permanent.', [$id]);
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadStaysUnread(string $type, string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'nothing to pump there' => ['Creature', 'At the beginning of your upkeep, if this card is in your graveyard, this creature gets +1/+1 until end of turn.'],
            'face up or face down' => ['Creature', 'Whenever a permanent you control is turned face up, you may return this card from your graveyard to the battlefield face up or face down.'],
            'two places in one sentence' => ['Creature', 'At the beginning of your upkeep, this creature deals 2 damage to each opponent. This ability triggers only if this creature is on the battlefield or if this creature is in your graveyard and you control a Giant.'],
            'not the creature that died' => ['Enchantment — Aura', "Enchant creature\nWhen enchanted creature dies, return it to the battlefield under your control, then return this card to the battlefield transformed under your control."],
            'an additional cost per counter' => ['Sorcery', 'Sacrifice a creature for each card in your hand.'],
        ];
    }

    public function testItMayComeBackWithALand(): void
    {
        $ghast = $this->buried('Creature — Spirit', "This creature can't block.\nLandfall — Whenever a land you control enters, you may return this card from your graveyard to the battlefield.");
        $theirs = $this->buried('Creature — Spirit', 'Landfall — Whenever a land you control enters, you may return this card from your graveyard to the battlefield.', [], 1);
        $this->game->playLand(0, $this->hand(0, 'Forest'));
        $this->settle();
        $this->answers('decline');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($ghast));
        $this->game->players[0]->landsPlayed = 0;
        $this->game->playLand(0, $this->hand(0, 'Forest'));
        $this->settle();
        $this->answers();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($ghast), $this->zone($theirs)]);
        $this->game->players[0]->landsPlayed = 0;
        $this->game->playLand(0, $this->hand(0, 'Forest'));
        $this->assertSame([], $this->game->stack, 'It no longer works on the battlefield.');
    }

    public function testACardThatLeavesTheGraveyardStaysAway(): void
    {
        $masked = $this->buried('Creature', 'Whenever you cast a creature spell, return this card from your graveyard to the battlefield.');
        $creature = $this->made(0, 'Creature', '', [], GameObject::HAND);
        $this->game->cast(0, $creature);
        $this->assertCount(2, $this->game->stack);
        $this->casts('Instant', 'Exile target card from a graveyard.', [$masked]);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($masked));
    }

    public function testItIsPaidFor(): void
    {
        $text = 'Whenever you cast a noncreature spell, you may pay {B}. If you do, return this card from your graveyard to your hand.';
        $wraith = $this->buried('Creature', $text);
        $this->casts('Sorcery', 'You gain 1 life.');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($wraith), 'Nothing to pay with.');
        $this->lands(0, 'Swamp', 1);
        $this->casts('Sorcery', 'You gain 1 life.');
        if ($this->game->choiceAwaiting() !== null) {
            $this->answers('accept', $this->game->choiceAwaiting()['type']);
        }
        $this->assertSame(GameObject::HAND, $this->zone($wraith));
    }

    public function testASpellComesBack(): void
    {
        $fire = $this->buried('Instant', "This spell deals 2 damage to any target.\nWhenever an opponent gains life, return this card from your graveyard to your hand.");
        $this->casts('Sorcery', 'Target player gains 3 life.', ['p:1']);
        $this->assertSame(GameObject::HAND, $this->zone($fire));
        $this->game->cast(0, $fire, 0, ['p:1']);
        $this->settle();
        $this->assertSame([21, GameObject::GRAVEYARD], [$this->life(1), $this->zone($fire)]);
    }

    public function testASpellIsExiledForMore(): void
    {
        $return = $this->buried('Instant', "This spell deals 2 damage to each creature.\nWhenever you cast an Eldrazi creature spell with mana value 7 or greater, you may exile this card from your graveyard. If you do, this card deals 5 damage to each creature.");
        $theirs = $this->creature(1);
        $this->lands(0, 'Forest', 7);
        $this->casts('Creature — Eldrazi', '', [], ['manaCost' => '{7}', 'manaValue' => 7.0]);
        if ($this->game->choiceAwaiting() !== null) {
            $this->answers('accept', $this->game->choiceAwaiting()['type']);
        }
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD], [$this->zone($return), $this->zone($theirs)]);
    }

    public function testManySpellsBringItBack(): void
    {
        $phoenix = $this->buried('Creature — Phoenix', "Flying, haste\nAt the beginning of combat on your turn, if you've cast three or more instant and sorcery spells this turn, return this card from your graveyard to the battlefield.");
        $late = $this->buried('Creature — Phoenix', "At the beginning of combat on your turn, if you've cast four or more instant and sorcery spells this turn, return this card from your graveyard to the battlefield.");
        foreach (range(1, 3) as $ignored) {
            $this->casts('Instant', 'You gain 1 life.');
        }
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($phoenix), $this->zone($late)]);
    }

    public function testTheSecondCreatureSpell(): void
    {
        $vine = $this->buried('Creature — Elemental', "Haste\nWhenever you cast a spell, if it's the second creature spell you cast this turn, you may return this card from your graveyard to the battlefield.");
        $this->casts('Creature');
        $this->casts('Sorcery', 'You gain 1 life.');
        $this->assertNull($this->game->choiceAwaiting());
        $this->casts('Creature');
        $this->answers();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($vine));
    }

    public function testWhatHasJustDiedDoesNotSeeIt(): void
    {
        $forebear = 'Whenever a creature you control dies while this card is in your graveyard, return this card from your graveyard to your hand.';
        [$dying, $there] = [$this->creature(0, $forebear), $this->buried('Creature', $forebear)];
        $this->destroys($dying);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], [$this->zone($dying), $this->zone($there)]);
        $this->destroys($this->creature());
        $this->assertSame(GameObject::HAND, $this->zone($dying));
    }

    public function testOtherAbilitiesDoNotWorkThere(): void
    {
        $this->buried('Creature', "Whenever you cast a spell, you gain 1 life.\nWhenever you gain life, if this card is in your graveyard, put this card on top of your library.");
        $this->casts('Sorcery', 'Draw a card.');
        $this->assertSame(20, $this->life(0));
    }

    public function testInEitherPlace(): void
    {
        $text = 'At the beginning of your upkeep, if this creature is in your graveyard or on the battlefield, you gain 1 life.';
        $this->buried('Creature', $text);
        $this->creature(0, $text);
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertSame(22, $this->life(0));
    }

    public function testAnotherCardIsReturnedFromThere(): void
    {
        $genesis = $this->buried('Creature — Incarnation', 'At the beginning of your upkeep, if this creature is in your graveyard, you may pay {G}. If you do, return target creature card from your graveyard to your hand.');
        $dead = $this->buried('Creature', '');
        $this->lands(0, 'Forest', 1);
        $this->passUntil(Step::Upkeep, 3);
        $this->game->chooseTriggerTargets(0, ["o:{$dead}"]);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->answers('accept', $this->game->choiceAwaiting()['type']);
        }
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], [$this->zone($genesis), $this->zone($dead)]);
    }

    public function testAnAuraIsPutOnWhatEntered(): void
    {
        $breath = $this->buried('Enchantment — Aura', "Enchant creature\nEnchanted creature has haste.\nWhen a creature with mana value 6 or greater enters, you may return this card from your graveyard to the battlefield attached to that creature.");
        $this->lands(0, 'Forest', 6);
        $this->casts('Creature', '', [], ['manaCost' => '{2}', 'manaValue' => 2.0]);
        $this->assertNull($this->game->choiceAwaiting());
        $this->game->objects[$this->game->battlefield[0]]->tapped = false;
        $this->game->objects[$this->game->battlefield[1]]->tapped = false;
        foreach ($this->game->battlefield as $id) {
            $this->game->objects[$id]->tapped = false;
        }
        $dragon = $this->casts('Creature — Dragon', '', [], ['manaCost' => '{6}', 'manaValue' => 6.0]);
        $this->answers();
        $this->assertSame([GameObject::BATTLEFIELD, $dragon], [$this->zone($breath), $this->game->objects[$breath]->attachedTo]);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$dragon], 'haste'));
    }

    public function testAnAuraWithNothingToEnchantStays(): void
    {
        $boon = $this->buried('Enchantment — Aura', "Enchant creature\nEnchanted creature gets +1/+0.\n{W}: Return this card from your graveyard to the battlefield attached to target creature. Activate only as a sorcery.");
        $this->lands(0, 'Plains', 2);
        $bear = $this->creature();
        $this->game->activate(0, $boon, 0, ["o:{$bear}"]);
        $this->destroys($bear);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($boon));
        $bear = $this->creature();
        $this->uses($boon, [$bear]);
        $this->assertSame([GameObject::BATTLEFIELD, $bear], [$this->zone($boon), $this->game->objects[$boon]->attachedTo]);
    }

    public function testAnEquipmentForASmallCreature(): void
    {
        $sword = $this->buried('Artifact — Equipment', "Equipped creature gets +1/+2.\nEquip {2}\nWhenever a 1/1 creature you control enters, you may return this card from your graveyard to the battlefield, then attach it to that creature.");
        $this->casts('Creature', '', [], ['power' => '1', 'toughness' => '2']);
        $this->assertNull($this->game->choiceAwaiting());
        $small = $this->casts('Creature', '', [], ['power' => '1', 'toughness' => '1']);
        $this->answers();
        $this->assertSame([$small, 3], [$this->game->objects[$sword]->attachedTo, $this->game->toughness($this->game->objects[$small])]);
    }

    public function testItReturnsAttacking(): void
    {
        $phoenix = $this->buried('Creature — Phoenix', 'Whenever you attack with three or more creatures, you may pay {R}{R}. If you do, return this card from your graveyard to the battlefield tapped and attacking with a +1/+1 counter on it.');
        $this->lands(0, 'Mountain', 2);
        $attackers = [$this->creature(), $this->creature(), $this->creature()];
        foreach ($attackers as $id) {
            $this->game->objects[$id]->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $attackers);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->answers('accept', $this->game->choiceAwaiting()['type']);
        }
        $this->assertSame([GameObject::BATTLEFIELD, true, true, 1], [$this->zone($phoenix), $this->game->objects[$phoenix]->tapped, isset($this->game->attackers[$phoenix]), $this->game->objects[$phoenix]->counter('+1/+1')]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(11, $this->life(1));
    }

    public function testAnActivatedAbilityThere(): void
    {
        $back = $this->buried('Creature', "Delirium — {B}: Return this card from your graveyard to the battlefield with a finality counter on it. Activate only if there are four or more card types among cards in your graveyard and only as a sorcery.");
        $this->lands(0, 'Swamp', 1);
        $this->assertRefused(fn () => $this->game->activate(0, $back, 0), 'Too few card types.');
        foreach (['Land', 'Instant', 'Artifact'] as $type) {
            $this->buried($type, '');
        }
        $this->uses($back);
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($back), $this->game->objects[$back]->counter('finality')]);
        $this->destroys($back);
        $this->assertSame(GameObject::EXILE, $this->zone($back));
    }

    public function testItGoesIntoTheLibrary(): void
    {
        $worm = $this->buried('Creature', '{G}: Put this card from your graveyard into your library third from the top.');
        $this->lands(0, 'Forest', 1);
        $this->uses($worm);
        $this->assertSame($worm, array_slice($this->game->players[0]->library, -3)[0]);
        $gate = $this->buried('Creature', 'Whenever you gain life, you may put this card from your graveyard on top of your library.');
        $this->casts('Sorcery', 'You gain 1 life.');
        $this->answers();
        $this->assertSame($gate, array_slice($this->game->players[0]->library, -1)[0]);
        $god = $this->creature(0, "When this creature dies or is put into exile from the battlefield, you may put it into its owner's library third from the top.");
        $this->casts('Instant', 'Exile target creature.', [$god]);
        if ($this->game->choiceAwaiting() !== null) {
            $this->answers('accept', $this->game->choiceAwaiting()['type']);
        }
        $this->assertSame($god, array_slice($this->game->players[0]->library, -3)[0]);
    }

    public function testABonusFromThere(): void
    {
        $text = 'As long as this card is in your graveyard and you control an Island, creatures you control have flying.';
        $wonder = $this->buried('Creature — Incarnation', "Flying\n{$text}");
        [$mine, $theirs] = [$this->creature(), $this->creature(1)];
        $flies = fn (int $id) => $this->game->hasKeyword($this->game->objects[$id], 'flying');
        $this->assertFalse($flies($mine));
        $this->lands(0, 'Island', 1);
        $this->restore();
        $this->assertSame([true, false], [$flies($mine), $flies($theirs)]);
        $this->casts('Instant', 'Exile target card from a graveyard.', [$wonder]);
        $this->assertFalse($flies($mine));
        $this->creature(0, $text);
        $this->assertFalse($flies($mine), 'Not from the battlefield.');
    }

    public function testLandsTapForItFromThere(): void
    {
        $this->buried('Land', "{T}: Add {C}.\nAs long as this card is in your graveyard, lands you control have \"{T}: Add {G} or {W}.\"");
        $this->lands(0, 'Swamp', 1);
        $spell = $this->made(0, 'Sorcery', 'You gain 1 life.', ['manaCost' => '{W}'], GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame(21, $this->life(0));
    }

    public function testAnAuraFollowsWhatItEnchanted(): void
    {
        $destiny = $this->casts('Enchantment — Aura', "Enchant creature\nWhen enchanted creature dies, return this card to its owner's hand.", [$bear = $this->creature()]);
        $this->destroys($bear);
        $this->assertSame(GameObject::HAND, $this->zone($destiny));
        $screams = $this->casts('Enchantment — Aura', "Enchant creature\nEnchanted creature gets -1/-1.\nWhen enchanted creature dies, return this card from your graveyard to the battlefield.", [$bear = $this->creature()]);
        [$one, $other] = [$this->creature(1), $this->creature(1)];
        $this->destroys($bear);
        $this->picks($other);
        $this->assertSame([GameObject::BATTLEFIELD, $other, 1], [$this->zone($screams), $this->game->objects[$screams]->attachedTo, $this->game->power($this->game->objects[$other])]);
        $this->assertSame(2, $this->game->power($this->game->objects[$one]));
    }

    public function testAnEnchantedForest(): void
    {
        [$forest] = $this->lands(0, 'Forest', 3);
        $genju = $this->casts('Enchantment — Aura', "Enchant Forest\n{2}: Enchanted Forest becomes a 4/4 green Spirit creature until end of turn. It's still a land.\nWhen enchanted Forest is put into a graveyard, you may return this card from your graveyard to your hand.", [$forest]);
        $this->uses($genju);
        $this->assertSame([4, true], [$this->game->power($this->game->objects[$forest]), $this->game->objects[$forest]->definition()->isLand()]);
        $this->destroys($forest);
        if ($this->game->choiceAwaiting() !== null) {
            $this->answers('accept', $this->game->choiceAwaiting()['type']);
        }
        $this->assertSame(GameObject::HAND, $this->zone($genju));
    }

    public function testWhatCameFromAGraveyard(): void
    {
        $amalgam = $this->buried('Creature — Zombie', 'Whenever a creature enters, if it entered from your graveyard or you cast it from your graveyard, return this card from your graveyard to the battlefield tapped at the beginning of the next end step.');
        $this->casts('Creature');
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($amalgam));
        $this->passUntil(Step::PrecombatMain, 3);
        $dead = $this->buried('Creature', '');
        $this->casts('Sorcery', 'Return target creature card from your graveyard to the battlefield.', [$dead]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($amalgam));
        $this->passUntil(Step::End, 3);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($amalgam), $this->game->objects[$amalgam]->tapped]);
    }

    public function testNoncombatDamageThisTurnAndLast(): void
    {
        $stage = $this->buried('Sorcery', "Draw a card.\nAt the beginning of each upkeep, if an opponent was dealt noncombat damage last turn, return this card from your graveyard to your hand.");
        $flier = $this->creature(0, 'As long as an opponent was dealt noncombat damage this turn, this creature has flying.');
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([[], false], [$this->game->stack, $this->game->hasKeyword($this->game->objects[$flier], 'flying')]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->casts('Instant', 'This spell deals 1 damage to any target.', ['p:1']);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$flier], 'flying'));
        $this->passUntil(Step::Upkeep, 4);
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($stage));
    }

    public function testSurveillingThisTurn(): void
    {
        $agent = $this->creature(0, "As long as you've scried or surveilled this turn, this creature has deathtouch.");
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$agent], 'deathtouch'));
        $this->casts('Sorcery', 'Surveil 1.');
        $this->game->arrange(0, []);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$agent], 'deathtouch'));
    }

    public function testACreatureMustBeSacrificed(): void
    {
        $lord = $this->creature(0, "At the beginning of your upkeep, sacrifice a creature other than this creature. If you can't, this creature deals 7 damage to you.");
        [$one, $other, $theirs] = [$this->creature(), $this->creature(), $this->creature(1)];
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertEqualsCanonicalizing([$one, $other], $this->game->choiceAwaiting()['cards']);
        $this->assertFalse($this->game->choiceAwaiting()['may']);
        $this->picks($other);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, 20], [$this->zone($one), $this->zone($other), $this->life(0)]);
        $this->passUntil(Step::Upkeep, 5);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 20], [$this->zone($one), $this->life(0)]);
        $this->passUntil(Step::Upkeep, 7);
        $this->settle();
        $this->assertSame([13, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->life(0), $this->zone($lord), $this->zone($theirs)]);
    }

    public function testTheSacrificedCreaturesPower(): void
    {
        $this->creature(0, '', 'Creature', ['power' => '5', 'toughness' => '4']);
        $this->casts('Creature', 'When this creature enters, sacrifice another creature. You gain X life and draw X cards, where X is that creature\'s power.');
        $this->assertSame([25, 5], [$this->life(0), count($this->game->players[0]->hand)]);
    }

    public function testTwoLandsAreSacrificed(): void
    {
        $lands = $this->lands(0, 'Forest', 4);
        $this->casts('Creature', 'When this creature enters, sacrifice two lands.');
        $this->picks($lands[1]);
        $this->assertFalse($this->game->choiceAwaiting()['may']);
        $this->assertNotContains($lands[1], $this->game->choiceAwaiting()['cards']);
        $this->picks($lands[2]);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertCount(2, array_filter($lands, fn (int $id) => $this->zone($id) === GameObject::BATTLEFIELD));
    }

    public function testTheRingTempts(): void
    {
        $wraith = $this->buried('Creature — Wraith', 'When the Ring tempts you, return this card from your graveyard to your hand.');
        $captain = $this->creature(0, 'Whenever the Ring tempts you, if you chose a creature other than this creature as your Ring-bearer, you gain 2 life.', 'Creature', ['power' => '3']);
        $this->casts('Sorcery', 'The Ring tempts you.');
        $this->assertSame([GameObject::HAND, 20], [$this->zone($wraith), $this->life(0)], 'The strongest bears it.');
        $this->creature(0, '', 'Creature', ['power' => '6']);
        $this->casts('Sorcery', 'The Ring tempts you.');
        $this->assertSame(22, $this->life(0));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($captain));
    }

    public function testACharacterIsHeOrShe(): void
    {
        $hero = $this->creature(0, "Whenever you gain life, put a +1/+1 counter on her.\nAs long as Fixture Hero has a +1/+1 counter on her, she has flying.", 'Legendary Creature — Human', ['name' => 'Fixture Hero']);
        $this->casts('Sorcery', 'You gain 1 life.');
        $this->assertSame([3, true], [$this->game->power($this->game->objects[$hero]), $this->game->hasKeyword($this->game->objects[$hero], 'flying')]);
    }
}
