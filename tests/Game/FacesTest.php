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
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/**
 * Cards played as something else: the back of a modal double-faced card, and
 * the doors of a Room.
 *
 * @covers \MTGPocket\Game\Faces
 * @covers \MTGPocket\Game\CardDefinition
 */
final class FacesTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** A modal double-faced card. */
    private function twoFaced(array $front, array $back, string $zone = GameObject::HAND, int $seat = 0): int
    {
        return $this->made($seat, $front['type'], $front['text'] ?? '', $front + ['layout' => 'modal_dfc', 'back' => $back], $zone);
    }

    /** Akoum Warrior, with Akoum Teeth on its back. */
    private function warrior(string $zone = GameObject::HAND): int
    {
        return $this->twoFaced(
            ['name' => 'Akoum Warrior // Akoum Teeth', 'type' => 'Creature — Minotaur Warrior', 'manaCost' => '{5}{R}', 'text' => 'Trample', 'power' => '4', 'toughness' => '5'],
            ['name' => 'Akoum Teeth', 'type' => 'Land', 'manaCost' => null, 'text' => "This land enters tapped.\n{T}: Add {R}."],
            $zone
        );
    }

    /** A Room whose left door costs {1}{U} and right door {2}{R}. */
    private function room(string $left, string $right, string $zone = GameObject::HAND, int $seat = 0, string $name = 'Parlor // Cellar'): int
    {
        [$first, $second] = explode(' // ', $name);

        return $this->made($seat, 'Enchantment — Room', $left, [
            'name' => $name, 'manaCost' => '{1}{U}', 'colors' => ['U'], 'layout' => 'split',
            'split' => ['name' => $second, 'type' => 'Enchantment — Room', 'manaCost' => '{2}{R}', 'colors' => ['R'], 'text' => $right],
        ], $zone);
    }

    private function casts(int $id, string $how = '', array $targets = [], int $seat = 0): void
    {
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, $targets, $how);
        $this->settle();
    }

    private function opens(int $room, int $index): void
    {
        $this->game->priority = 0;
        $this->game->activate(0, $room, $index);
        $this->settle();
    }

    private function named(int $id): string
    {
        return $this->game->objects[$id]->name();
    }

    /** The door that can be unlocked, as the index of its ability. */
    private function lockedDoor(int $room): ?int
    {
        foreach ($this->game->activatableAbilities(0) as [$id, $index]) {
            if ($id === $room && ($this->game->objects[$id]->definition()->activated[$index]['effects'][0]['type'] ?? null) === 'open_door') {
                return $index;
            }
        }

        return null;
    }

    /** @return string[] The ways a card can be played now. */
    private function ways(int $id, int $seat = 0): array
    {
        return array_values(array_map(fn (array $play) => $play['how'], array_filter($this->game->plays($seat), fn (array $play) => $play['id'] === $id)));
    }

    private function refuses(callable $does): string
    {
        $before = $this->saved();
        try {
            $does();
        } catch (GameException $refused) {
            $this->game = Game::fromArray($before);

            return $refused->getMessage();
        }
        $this->fail('That is not allowed.');
    }

    // The back of a modal double-faced card.

    public function testTheBackIsPlayedAsALandAndStaysOne(): void
    {
        $warrior = $this->warrior();
        $this->assertSame(['bk'], $this->ways($warrior));

        $this->game->playLand(0, $warrior, 'bk');
        $this->restore();

        $land = $this->game->objects[$warrior];
        $this->assertSame([GameObject::BATTLEFIELD, 'Akoum Teeth', true, true], [$land->zone, $land->name(), $land->definition()->isLand(), $land->tapped]);
        $this->assertFalse($this->game->isCreature($land));
        $this->assertSame(0, (int) $land->definition()->cost->manaValue());
        // One land a turn, whichever face it is.
        $this->assertSame([], $this->ways($this->hand(0, 'Forest')));
        $this->assertSame([], $this->ways($this->warrior()));

        $land->tapped = false;
        $bear = $this->made(0, 'Creature — Bear', '', ['manaCost' => '{R}'], GameObject::HAND);
        $this->casts($bear);
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($bear), $this->game->objects[$warrior]->tapped]);
    }

    public function testTheFrontIsCastAndBothAreOffered(): void
    {
        $this->lands(0, 'Mountain', 6);
        $warrior = $this->warrior();
        $this->assertSame(['bk', ''], $this->ways($warrior));

        $this->casts($warrior);

        $this->assertSame('Akoum Warrior // Akoum Teeth', $this->named($warrior));
        $this->assertTrue($this->game->isCreature($this->game->objects[$warrior]));
        $this->assertSame([''], $this->ways($this->hand(0, 'Forest')), 'It was no land drop.');
    }

    public function testItIsItsFrontAnywhereElse(): void
    {
        $warrior = $this->warrior();
        $this->game->playLand(0, $warrior, 'bk');
        $bounce = $this->made(0, 'Instant', "Return target nonbasic land to its owner's hand.", [], GameObject::HAND);
        $this->casts($bounce, '', ["o:{$warrior}"]);

        $card = $this->game->objects[$warrior];
        $this->assertSame([GameObject::HAND, 'Akoum Warrior // Akoum Teeth', 6], [$card->zone, $card->name(), (int) $card->definition()->cost->manaValue()]);
        $this->assertNull($card->face);
    }

    public function testOnlyAModalCardHasABackToPlay(): void
    {
        $werewolf = $this->made(0, 'Creature — Human Werewolf', '', ['layout' => 'transform', 'back' => ['name' => 'Den', 'type' => 'Land', 'text' => '{T}: Add {G}.', 'manaCost' => null]], GameObject::HAND);

        $this->assertSame([''], $this->ways($werewolf));
        $this->refuses(fn () => $this->game->playLand(0, $werewolf, 'bk'));
        $forest = $this->hand(0, 'Forest');
        $this->refuses(fn () => $this->game->playLand(0, $forest, 'bk'));
        $this->refuses(fn () => $this->game->playLand(0, $this->warrior()));
        $this->refuses(fn () => $this->game->cast(0, $this->warrior(), 0, [], 'bk'));
    }

    public function testALandBackMayAskForLife(): void
    {
        $gate = $this->twoFaced(
            ['type' => 'Sorcery', 'manaCost' => '{4}{U}', 'text' => 'Draw two cards.'],
            ['name' => 'Gate, Reborn', 'type' => 'Land', 'manaCost' => null, 'text' => "As this land enters, you may pay 3 life. If you don't, it enters tapped.\n{T}: Add {U}."]
        );
        $life = $this->life(0);

        $this->game->playLand(0, $gate, 'bk');
        $this->restore();
        $this->game->chooseEntryLife(0, $this->game->choiceAwaiting()['id'], 'pay');
        $this->restore();

        $this->assertSame([GameObject::BATTLEFIELD, 'Gate, Reborn', false], [$this->zone($gate), $this->named($gate), $this->game->objects[$gate]->tapped]);
        $this->assertSame(3, $life - $this->life(0));
    }

    public function testTwoLandsAreAChoiceOfEither(): void
    {
        $pathway = fn () => $this->twoFaced(
            ['name' => 'Branch // Bolder', 'type' => 'Land', 'manaCost' => null, 'text' => '{T}: Add {G}.'],
            ['name' => 'Bolder', 'type' => 'Land', 'manaCost' => null, 'text' => '{T}: Add {W}.']
        );
        $first = $pathway();
        $this->assertSame(['', 'bk'], $this->ways($first));

        $this->game->playLand(0, $first, 'bk');
        $white = $this->made(0, 'Creature — Bear', '', ['manaCost' => '{W}'], GameObject::HAND);
        $this->casts($white);

        $this->assertSame([GameObject::BATTLEFIELD, 'Bolder'], [$this->zone($white), $this->named($first)]);
    }

    public function testABackThatIsASpellIsCastForItsOwnCostAndTargets(): void
    {
        $this->lands(0, 'Mountain', 1);
        $bear = $this->made(1, 'Creature — Bear');
        $god = $this->twoFaced(
            ['type' => 'Legendary Creature — God', 'manaCost' => '{3}{G}', 'text' => 'Trample'],
            ['name' => 'The Hammer', 'type' => 'Sorcery', 'manaCost' => '{R}', 'colors' => ['R'], 'text' => 'The Hammer deals 2 damage to target creature.']
        );
        $this->assertSame(['bk'], $this->ways($god));
        $this->refuses(fn () => $this->game->cast(0, $god));

        $this->game->cast(0, $god, 0, ["o:{$bear}"], 'bk');
        $this->restore();
        $this->assertSame(['The Hammer', ['R'], 1], [$this->named($god), $this->game->objects[$god]->definition()->colors, (int) $this->game->objects[$god]->definition()->cost->manaValue()]);
        $this->settle();

        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($bear), $this->zone($god)]);
        $this->assertSame(4, (int) $this->game->objects[$god]->definition()->cost->manaValue());
    }

    public function testABackThatIsAPermanentHasItsAbilitiesAndCanTurnOver(): void
    {
        $id = $this->twoFaced(
            ['name' => 'Eddie // Venom', 'type' => 'Creature — Human', 'manaCost' => '{5}', 'text' => '{0}: Transform this creature. Activate only as a sorcery.'],
            ['name' => 'Venom', 'type' => 'Creature — Symbiote', 'manaCost' => '{0}', 'text' => "Flying\n{0}: Transform this creature. Activate only as a sorcery.", 'power' => '5', 'toughness' => '5']
        );
        $this->casts($id, 'bk');
        $this->assertSame(['Venom', 5, true], [$this->named($id), $this->game->power($this->game->objects[$id]), $this->game->hasKeyword($this->game->objects[$id], 'flying')]);

        $this->opens($id, 0);
        $this->assertSame(['Eddie // Venom', 2, false], [$this->named($id), $this->game->power($this->game->objects[$id]), $this->game->hasKeyword($this->game->objects[$id], 'flying')]);
        $this->opens($id, 0);
        $this->assertSame(['Venom', 0], [$this->named($id), (int) $this->game->objects[$id]->definition()->cost->manaValue()]);
    }

    public function testACardThatWasRefusedIsStillItself(): void
    {
        $this->lands(0, 'Mountain', 1);
        $card = $this->twoFaced(['type' => 'Creature — Bear', 'manaCost' => '{4}'], ['name' => 'Bolt', 'type' => 'Sorcery', 'manaCost' => '{R}', 'text' => 'Bolt deals 3 damage to target creature.']);

        try {
            $this->game->cast(0, $card, 0, ['o:999'], 'bk');
            $this->fail('That is no target.');
        } catch (GameException) {
            $this->assertNull($this->game->objects[$card]->face);
            $this->assertSame(GameObject::HAND, $this->zone($card));
        }
    }

    public function testACopyOfABackIsThatBack(): void
    {
        $warrior = $this->warrior();
        $this->game->playLand(0, $warrior, 'bk');
        $copy = $this->made(0, 'Sorcery', "Create a token that's a copy of target land you control.", [], GameObject::HAND);
        $this->casts($copy, '', ["o:{$warrior}"]);

        $names = array_count_values(array_map(fn (GameObject $o) => $o->name(), $this->game->permanents(0)));
        $this->assertSame(2, $names['Akoum Teeth'] ?? 0);
    }

    public function testEitherFaceMayBePlayedFromExile(): void
    {
        $this->lands(0, 'Mountain', 1);
        $cards = [];
        $cards[] = $this->warrior(GameObject::LIBRARY);
        $cards[] = $this->room('You have no maximum hand size.', 'Creatures you control have haste.', GameObject::LIBRARY);
        $peek = $this->made(0, 'Sorcery', 'Exile the top two cards of your library. You may play them this turn.', [], GameObject::HAND);
        $this->casts($peek);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], array_map(fn (int $id) => $this->zone($id), $cards));
        $this->assertSame([['bk'], []], array_map(fn (int $id) => $this->ways($id), $cards));

        $this->lands(0, 'Island', 1);
        $how = $this->ways($cards[1]);
        $this->assertCount(1, $how);
        $this->casts($cards[1], $how[0]);
        $this->game->playLand(0, $cards[0], 'bk');
        $this->assertSame(['Akoum Teeth', 'Parlor'], array_map(fn (int $id) => $this->named($id), $cards));
    }

    public function testThePracticeBotPlaysTheBackAsALandWhileItHasFew(): void
    {
        $few = $this->warrior();
        PracticeBot::act($this->game, 0);
        $this->assertSame([GameObject::BATTLEFIELD, 'Akoum Teeth'], [$this->zone($few), $this->named($few)]);

        $this->newGame();
        $this->lands(0, 'Forest', 5);
        $many = $this->warrior();
        PracticeBot::act($this->game, 0);
        $this->assertSame(GameObject::HAND, $this->zone($many));
    }

    // Rooms.

    public function testARoomIsCastByEitherHalf(): void
    {
        $this->lands(0, 'Island', 2);
        $room = $this->room('When you unlock this door, you gain 3 life.', 'When you unlock this door, each opponent loses 2 life.');
        $this->assertSame(['dl'], $this->ways($room), 'There is no red mana, and it can not be cast whole.');
        $this->refuses(fn () => $this->game->cast(0, $room));

        $life = $this->life(0);
        $this->game->cast(0, $room, 0, [], 'dl');
        $this->restore();
        $this->assertSame(['Parlor', 2, ['U']], [$this->named($room), (int) $this->game->objects[$room]->definition()->cost->manaValue(), $this->game->objects[$room]->definition()->colors]);
        $this->settle();

        $this->assertSame([GameObject::BATTLEFIELD, 'Parlor', ['left']], [$this->zone($room), $this->named($room), $this->game->objects[$room]->doors]);
        $this->assertSame([3, 20], [$this->life(0) - $life, $this->life(1)], 'Only that door was unlocked.');
    }

    public function testTheOtherDoorIsUnlockedForItsCostAsASorcery(): void
    {
        $this->lands(0, 'Mountain', 3);
        $room = $this->room('When you unlock this door, you gain 3 life.', 'When you unlock this door, each opponent loses 2 life.');
        $this->casts($room, 'dr');
        $this->assertSame(['Cellar', 18], [$this->named($room), $this->life(1)]);
        $this->assertNull($this->lockedDoor($room), 'There is no mana left.');

        $this->lands(0, 'Island', 2);
        $index = $this->lockedDoor($room);
        $this->assertNotNull($index);
        $life = $this->life(0);
        $this->game->activate(0, $room, $index);
        $this->assertSame(['Parlor // Cellar', 5, ['U', 'R']], [$this->named($room), (int) $this->game->objects[$room]->definition()->cost->manaValue(), $this->game->objects[$room]->definition()->colors], 'It does not use the stack.');
        $this->settle();

        $this->assertSame([3, 18], [$this->life(0) - $life, $this->life(1)]);
        $this->assertNull($this->lockedDoor($room));
    }

    public function testADoorIsUnlockedOnlyInAMainPhaseOfItsControllerWithAnEmptyStack(): void
    {
        $room = $this->room('You have no maximum hand size.', 'Creatures you control have haste.');
        $this->lands(0, 'Island', 2);
        $this->casts($room, 'dl');
        $this->lands(0, 'Mountain', 3);
        $this->assertNotNull($this->lockedDoor($room));

        $spell = $this->made(0, 'Instant', 'You gain 1 life.', [], GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->assertNull($this->lockedDoor($room));
        $this->settle();
        $this->passUntil(Step::End);
        $this->assertNull($this->lockedDoor($room));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertNull($this->lockedDoor($room));
    }

    public function testOnlyUnlockedHalvesHaveAbilities(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $this->lands(0, 'Island', 2);
        $room = $this->room('Creatures you control get +1/+1.', 'Creatures you control have haste.');
        $this->casts($room, 'dl');
        $seen = fn () => [$this->game->power($this->game->objects[$bear]), $this->game->hasKeyword($this->game->objects[$bear], 'haste')];
        $this->assertSame([3, false], $seen());

        $this->lands(0, 'Mountain', 3);
        $this->opens($room, $this->lockedDoor($room));
        $this->assertSame([3, true], $seen());
    }

    public function testARoomPutOntoTheBattlefieldHasBothDoorsLocked(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $room = $this->room('Creatures you control get +1/+1.', 'When you unlock this door, draw a card.', GameObject::GRAVEYARD);
        $card = $this->game->objects[$room];
        $this->assertSame([5, ['U', 'R']], [(int) $card->definition()->cost->manaValue(), $card->definition()->colors], 'In a graveyard it is both halves.');
        $back = $this->made(0, 'Sorcery', 'Return target enchantment card from your graveyard to the battlefield.', [], GameObject::HAND);
        $this->casts($back, '', ["o:{$room}"]);

        $this->assertSame([GameObject::BATTLEFIELD, [], 0], [$this->zone($room), $this->game->objects[$room]->doors, (int) $this->game->objects[$room]->definition()->cost->manaValue()]);
        $this->assertSame([2, []], [$this->game->power($this->game->objects[$bear]), $this->game->players[0]->hand]);

        $this->lands(0, 'Mountain', 3);
        $this->opens($room, $this->lockedDoor($room));
        $this->assertCount(1, $this->game->players[0]->hand);
        $this->assertSame([2, ['right']], [$this->game->power($this->game->objects[$bear]), $this->game->objects[$room]->doors]);
    }

    public function testFullyUnlockingARoomIsAnEventOfItsOwn(): void
    {
        $this->made(0, 'Creature — Spirit', 'Eerie — Whenever an enchantment you control enters and whenever you fully unlock a Room, you gain 1 life.');
        $this->made(1, 'Creature — Spirit', 'Eerie — Whenever an enchantment you control enters and whenever you fully unlock a Room, you gain 1 life.');
        $this->lands(0, 'Island', 2);
        $room = $this->room('You have no maximum hand size.', 'Creatures you control have haste.');
        $life = $this->life(0);
        $this->casts($room, 'dl');
        $this->assertSame(1, $this->life(0) - $life, 'It entered, but only one door is unlocked.');

        $this->lands(0, 'Mountain', 3);
        $this->opens($room, $this->lockedDoor($room));
        $this->assertSame([2, 20], [$this->life(0) - $life, $this->life(1)]);
    }

    public function testManaCanBeForUnlockingDoors(): void
    {
        $this->lands(0, 'Island', 2);
        $room = $this->room('You have no maximum hand size.', 'Creatures you control have haste.');
        $this->casts($room, 'dl');
        $this->made(0, 'Artifact', '{T}: Add {R}{R}{R}. Spend this mana only to cast Room spells and unlock doors.');
        $bear = $this->made(0, 'Creature — Bear', '', ['manaCost' => '{R}'], GameObject::HAND);
        $another = $this->room('You have no maximum hand size.', 'Creatures you control have haste.', name: 'Attic // Stairs');

        $this->assertSame([], $this->ways($bear));
        $this->assertSame(['dr'], $this->ways($another));
        $this->opens($room, $this->lockedDoor($room));
        $this->assertSame(['left', 'right'], $this->game->objects[$room]->doors);
    }

    public function testAnEffectLocksOrUnlocksADoorItsControllerChooses(): void
    {
        $this->lands(0, 'Island', 2);
        $room = $this->room('Creatures you control get +1/+1.', 'When you unlock this door, draw a card.');
        $this->casts($room, 'dl');
        $marina = $this->made(0, 'Creature — Human', '{0}: Lock or unlock a door of target Room you control. Activate only as a sorcery.');
        $use = function (string $word) use ($marina, $room): void {
            $this->game->activate(0, $marina, 0, ["o:{$room}"]);
            $this->settle();
            $choice = $this->game->choiceAwaiting();
            $this->assertSame(['word', 'door'], [$choice['type'], $choice['why']]);
            $this->assertContains($word, $choice['options']);
            $this->refuses(fn () => $this->game->chooseWord(0, $choice['id'], 'unlock window'));
            $this->game->chooseWord(0, $choice['id'], $word);
            $this->settle();
        };

        $use('unlock right');
        $this->assertSame(['left', 'right'], $this->game->objects[$room]->doors);
        $this->assertCount(1, $this->game->players[0]->hand);
        $use('lock left');
        $this->assertSame([['right'], 2], [$this->game->objects[$room]->doors, $this->game->power($this->game->objects[$marina])]);
        $use('lock right');
        $this->assertSame([[], 'Locked Room'], [$this->game->objects[$room]->doors, $this->named($room)]);
        $use('unlock right');
        $this->assertCount(2, $this->game->players[0]->hand, 'It is unlocked once more.');
    }

    public function testALockedDoorIsUnlockedForFree(): void
    {
        $this->lands(0, 'Island', 2);
        $room = $this->room('You have no maximum hand size.', 'When you unlock this door, draw a card.');
        $this->casts($room, 'dl');
        $open = $this->made(0, 'Sorcery', 'Unlock a locked door of up to one target Room you control.', [], GameObject::HAND);
        $this->casts($open, '', ["o:{$room}"]);
        $this->assertSame(['left', 'right'], $this->game->objects[$room]->doors, 'With one locked door there is nothing to choose.');

        $again = $this->made(0, 'Sorcery', 'Unlock a locked door of a Room you control.', [], GameObject::HAND);
        $this->casts($again);
        $this->assertSame([GameObject::GRAVEYARD, null], [$this->zone($again), $this->game->choiceAwaiting()]);
    }

    public function testUnlockedDoorsAreCounted(): void
    {
        $this->lands(0, 'Island', 2);
        $rager = $this->made(0, 'Creature — Spirit', 'This creature gets +3/+0 as long as there are two or more unlocked doors among Rooms you control.');
        $room = $this->room('You have no maximum hand size.', 'When you unlock this door, create an X/X blue Spirit creature token with flying, where X is the number of unlocked doors among Rooms you control.');
        $this->casts($room, 'dl');
        $this->assertSame(2, $this->game->power($this->game->objects[$rager]));

        $this->lands(0, 'Mountain', 3);
        $this->opens($room, $this->lockedDoor($room));
        $this->assertSame(5, $this->game->power($this->game->objects[$rager]));
        $spirit = array_values(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->name() === 'Spirit Token'))[0];
        $this->assertSame([2, 2], [$this->game->power($spirit), $this->game->toughness($spirit)]);
    }

    public function testDoorsWithTheSameNameCountOnce(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of your end step, if there are three or more different names among unlocked doors of Rooms you control, you gain 5 life.');
        $haste = 'Creatures you control have haste.';
        $this->lands(0, 'Island', 8);
        $this->lands(0, 'Mountain', 12);
        $rooms = array_map(fn (string $name) => $this->room($haste, $haste, name: $name), ['Parlor // Cellar', 'Parlor // Cellar', 'Attic // Stairs']);
        $life = $this->life(0);
        foreach ([[0, 'dl'], [1, 'dl'], [0, null]] as [$n, $how]) {
            $how === null ? $this->opens($rooms[$n], $this->lockedDoor($rooms[$n])) : $this->casts($rooms[$n], $how);
        }
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame($life, $this->life(0));

        $this->passUntil(Step::PrecombatMain, 3);
        $this->casts($rooms[2], 'dr');
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame($life + 5, $this->life(0));
    }

    public function testACopyOfARoomHasItsDoorsLocked(): void
    {
        $this->lands(0, 'Island', 2);
        $room = $this->room('You have no maximum hand size.', 'When you unlock this door, draw a card.');
        $this->casts($room, 'dl');
        $copy = $this->made(0, 'Sorcery', "Create a token that's a copy of target enchantment you control.", [], GameObject::HAND);
        $this->casts($copy, '', ["o:{$room}"]);

        $token = array_values(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->id !== $room && $o->definition()->subtypes === ['Room']))[0];
        $this->assertSame([], $token->doors);
        $this->lands(0, 'Mountain', 3);
        $this->opens($token->id, $this->lockedDoor($token->id));
        $this->assertCount(1, $this->game->players[0]->hand);
    }

    public function testAnUnreadHalfKeepsARoomFromBeingReadWhole(): void
    {
        $card = ['name' => 'A // B', 'type' => 'Enchantment — Room', 'manaCost' => '{1}', 'text' => 'You have no maximum hand size.', 'layout' => 'split', 'split' => ['name' => 'B', 'type' => 'Enchantment — Room', 'manaCost' => '{1}', 'text' => 'Do what no card does.']];

        $this->assertSame(['Do what no card does.'], (new CardDefinition($card))->unsupported);
    }

    public function testASavedFaceMustBeOne(): void
    {
        $warrior = $this->warrior();
        $this->game->playLand(0, $warrior, 'bk');
        foreach (['face' => 'side', 'doors' => ['right', 'left']] as $key => $wrong) {
            $saved = $this->saved();
            foreach ($saved['objects'] as &$object) {
                if ($object['id'] === $warrior) {
                    $object[$key] = $wrong;
                }
            }
            unset($object);
            try {
                Game::fromArray($saved);
                $this->fail("{$key} is not checked.");
            } catch (GameException $refused) {
                $this->assertSame('Invalid saved face.', $refused->getMessage());
            }
        }
    }

    public function testThePracticeBotOpensTheOtherDoor(): void
    {
        $this->lands(0, 'Island', 4);
        $this->lands(0, 'Mountain', 3);
        $room = $this->room('You have no maximum hand size.', 'Creatures you control have haste.');
        for ($i = 0; $i < 6 && count($this->game->objects[$room]->doors) < 2; $i++) {
            PracticeBot::act($this->game, $this->game->priority ?? 0);
        }

        $this->assertSame(['left', 'right'], $this->game->objects[$room]->doors);
    }
}
