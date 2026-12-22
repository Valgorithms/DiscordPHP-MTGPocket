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

/**
 * Cards that are taken from a graveyard without being a target: `Mill three
 * cards, then return a creature card from your graveyard to the battlefield.`
 *
 * @covers \MTGPocket\Game\TopCards
 * @covers \MTGPocket\Game\TopText
 */
final class GraveyardChoiceTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function buried(string $type, string $cost = '{1}', int $seat = 0, array $more = []): int
    {
        return $this->made($seat, $type, '', ['manaCost' => $cost] + $more, GameObject::GRAVEYARD);
    }

    private function onTop(string $type, string $cost = '{1}', int $seat = 0): int
    {
        return $this->made($seat, $type, '', ['manaCost' => $cost], GameObject::LIBRARY);
    }

    /** Casts a free sorcery that does this, and lets it resolve. */
    private function does(string $text, array $targets = []): void
    {
        $id = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $id, 0, $targets);
        $this->settle();
    }

    /** @return int[] Which cards can be chosen now. */
    private function offered(int $take, bool $may): array
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['look', $take, $may], [$choice['type'] ?? null, $choice['take'] ?? null, $choice['may'] ?? null], implode("\n", array_slice($this->game->log, -3)));

        return $choice['eligible'];
    }

    private function take(int ...$ids): void
    {
        $this->game->take(0, $ids);
        $this->settle();
    }

    private function refused(int ...$ids): void
    {
        try {
            $this->game->take(0, $ids);
        } catch (GameException) {
            $this->assertNotNull($this->game->choiceAwaiting());

            return;
        }
        $this->fail('Those cards were taken.');
    }

    /** @param int[] $ids */
    private function zones(array $ids): array
    {
        return array_map(fn (int $id) => $this->game->objects[$id]->zone, $ids);
    }

    public function testChosenAmongWhatIsThereOnceMilled(): void
    {
        [$old, $land, $theirs] = [$this->buried('Creature — Bear', '{1}'), $this->buried('Land', ''), $this->buried('Creature — Bear', '{1}', 1)];
        $milled = $this->onTop('Creature — Elf', '{7}');
        $this->does('Mill three cards, then return a creature card from your graveyard to the battlefield.');
        $offered = $this->offered(1, false);
        sort($offered);
        $this->assertSame([$old, $milled], $offered);
        $this->refused($land);
        $this->refused($theirs);
        $this->refused();
        $side = new \ReflectionMethod(MatchMessageBuilder::class, 'topPrompt');
        $this->assertStringStartsWith('From your graveyard, these are', $side->invoke(null, $this->game));
        // The lesser one, if that is what they want.
        $this->take($old);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zones([$old, $milled, $land]));
    }

    public function testNothingToChoose(): void
    {
        $only = $this->buried('Creature — Bear');
        $this->does('Return a creature card from your graveyard to your hand.');
        $this->assertSame(GameObject::HAND, $this->zone($only), 'The only one there is.');
        $this->does('Return a creature card from your graveyard to your hand. If you can\'t, you gain 3 life.');
        $this->assertSame(23, $this->life(0));
        $this->buried('Creature — Bear');
        $this->does('Return a creature card from your graveyard to your hand. If you can\'t, you gain 3 life.');
        $this->assertSame(23, $this->life(0));
    }

    public function testTheyMayTakeNone(): void
    {
        $bear = $this->buried('Creature — Bear');
        $this->does('You may return a creature card from your graveyard to your hand. If you do, you lose 2 life.');
        $this->assertSame([$bear], $this->offered(1, true));
        $this->take();
        $this->assertSame([GameObject::GRAVEYARD, 20], [$this->zone($bear), $this->life(0)]);
        $this->does('You may return a creature card from your graveyard to your hand. If you do, you lose 2 life.');
        $this->take($bear);
        $this->assertSame([GameObject::HAND, 18], [$this->zone($bear), $this->life(0)]);
    }

    public function testOnlyThoseMilled(): void
    {
        $old = $this->buried('Creature — Bear');
        [$one, $two] = [$this->onTop('Creature — Bear'), $this->onTop('Land', '')];
        $this->does('Mill two cards. You may put a creature card from among them into your hand.');
        $this->assertSame([$one], $this->offered(1, true));
        $this->take($one);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::GRAVEYARD], $this->zones([$old, $one, $two]));
    }

    public function testOneMilledByTheOpponentUnderYourControl(): void
    {
        $theirs = $this->onTop('Creature — Demon', '{4}', 1);
        $odd = $this->onTop('Creature — Demon', '{3}', 1);
        $this->does('Each player mills two cards. Put a creature card with an even mana value from among the milled cards onto the battlefield under your control.');
        if ($this->game->choiceAwaiting() !== null) {
            $this->assertNotContains($odd, $this->offered(1, false));
            $this->take($theirs);
        }
        $this->assertSame([GameObject::BATTLEFIELD, 0, 1], [$this->zone($theirs), $this->game->objects[$theirs]->controller, $this->game->objects[$theirs]->owner]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($odd));
    }

    public function testFromAnyGraveyard(): void
    {
        [$mine, $theirs] = [$this->buried('Creature — Bear'), $this->buried('Creature — Bear', '{1}', 1)];
        $this->does('Put a creature card from a graveyard onto the battlefield under your control. It gains haste until end of turn.');
        $this->assertEqualsCanonicalizing([$mine, $theirs], $this->offered(1, false));
        $this->take($theirs);
        $object = $this->game->objects[$theirs];
        $this->assertSame([GameObject::BATTLEFIELD, 0, true], [$object->zone, $object->controller, $this->game->hasKeyword($object, 'haste')]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($mine));
    }

    public function testOneOfEachKind(): void
    {
        [$bear, $elf, $land] = [$this->buried('Creature — Bear'), $this->buried('Creature — Elf'), $this->buried('Land', '')];
        $this->does('Mill a card, then return a creature card and a land card from your graveyard to your hand.');
        $this->offered(2, false);
        $this->refused($bear, $elf);
        $this->take($land, $elf);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::HAND], $this->zones([$bear, $elf, $land]));
    }

    public function testAsManyKindsAsThereAre(): void
    {
        [$bear, $elf] = [$this->buried('Creature — Bear'), $this->buried('Creature — Elf')];
        $this->does('Return a creature card and a land card from your graveyard to your hand.');
        $this->assertEqualsCanonicalizing([$bear, $elf], $this->offered(1, false));
        $this->take($elf);
        // One card is both, but it is only one of them.
        $both = $this->buried('Artifact Creature — Golem');
        $relic = $this->buried('Artifact');
        $this->does('Return a creature card and an artifact card from your graveyard to your hand.');
        $this->offered(2, false);
        $this->take($both, $relic);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::HAND, GameObject::HAND], $this->zones([$bear, $elf, $both, $relic]));
    }

    public function testDifferentManaValuesAndATotal(): void
    {
        [$one, $other, $two] = [$this->buried('Creature — Bear', '{1}'), $this->buried('Artifact', '{1}'), $this->buried('Creature — Elf', '{3}')];
        $this->does('Return any number of cards with different mana values from your graveyard to your hand.');
        $this->refused($one, $other);
        $this->take();
        $this->does('Return up to two creature cards with total mana value 3 or less from your graveyard to the battlefield.');
        $this->refused($one, $two);
        $this->take($two);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones([$one, $two]));
    }

    public function testAsManyAsACountSays(): void
    {
        $this->battlefield(0, 'Forest');
        $this->battlefield(0, 'Forest');
        $ids = [$this->buried('Creature — Bear'), $this->buried('Creature — Bear'), $this->buried('Creature — Bear')];
        $this->does('Return up to X permanent cards from your graveyard to your hand, where X is the number of lands you control.');
        $this->offered(2, true);
        $this->refused(...$ids);
        $this->take($ids[0], $ids[2]);
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD, GameObject::HAND], $this->zones($ids));
    }

    public function testAnotherThanTheOneSacrificed(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $old = $this->buried('Artifact');
        $rite = 'Each player sacrifices a creature of their choice. If you sacrificed a creature this way, you may return another permanent card from your graveyard to the battlefield.';
        $this->does($rite);
        $this->assertSame([$old], $this->offered(1, true));
        $this->take($old);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zones([$bear, $old]));
        // Without a creature, nothing.
        $this->does($rite);
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testHowItArrivesAndLeaves(): void
    {
        $bear = $this->buried('Creature — Bear');
        $this->does('Return a creature card from your graveyard to the battlefield tapped with a finality counter on it.');
        $this->assertSame([true, 1], [$this->game->objects[$bear]->tapped, $this->game->objects[$bear]->counter('finality')]);
        $elf = $this->buried('Creature — Elf');
        $this->does('Put a creature card from your graveyard on top of your library.');
        $this->assertSame($elf, end($this->game->players[0]->library));
    }

    public function testMilledForCombatDamage(): void
    {
        $land = $this->onTop('Land', '');
        $saga = $this->onTop('Artifact');
        $attacker = $this->made(0, 'Creature — Wolf', "Haste\nWhenever CARDNAME deals combat damage to a player, you mill that many cards. You may put an artifact card and/or a land card from among them onto the battlefield.");
        $this->passUntil(\MTGPocket\Game\Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        for ($i = 0; $i < 12 && $this->game->choiceAwaiting() === null; $i++) {
            $this->game->pass($this->game->waitingOn()[0]);
        }
        $this->assertEqualsCanonicalizing([$land, $saga], $this->offered(2, true));
        $this->take($land, $saga);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones([$land, $saga]));
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadStaysUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Sorcery', 'text' => $text, 'manaCost' => '{1}']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'of someone else\'s choice' => ['Mill two cards, then return a nonland card of an opponent\'s choice from your graveyard to your hand.'],
            'theirs, to the hand' => ['Return a creature card from a graveyard to your hand.'],
            'nothing was milled' => ['Draw a card. You may put a land card from among them into your hand.'],
            'lesser than what' => ['Return a creature card with lesser mana value from your graveyard to your hand.'],
        ];
    }
}
