<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What is done and chosen as a permanent enters, and what it enters with.
 *
 * @covers \MTGPocket\Game\EnteringText
 * @covers \MTGPocket\Game\Entering
 */
final class EnteringTest extends CopyTestCase
{
    private const string RIOT = 'Riot';

    /** Casts a free creature with a text; its controller may have to choose before it is there. */
    private function enters(string $text, array $more = [], int $x = 0, string $type = 'Creature — Ogre'): GameObject
    {
        return $this->game->objects[$this->does($text, [], $x, $more, $type)];
    }

    private function says(string $word, int $seat = 0): void
    {
        $this->assertSame('word', $this->game->decision($seat));
        $this->game->chooseWord($seat, $this->game->choiceAwaiting()['id'], $word);
        $this->settle();
    }

    /** @param int[] $ids What a player sacrifices, exiles, reveals or discards of their choice. */
    private function gives(array $ids, int $seat = 0): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['sacrifice', $seat], [$choice['type'], $choice['seat']]);
        $this->restore();
        $this->game->chooseSacrifice($seat, $choice['id'], $ids);
        $this->settle();
    }

    private function counters(GameObject|int $object, string $kind = '+1/+1'): int
    {
        return $this->game->objects[is_int($object) ? $object : $object->id]->counter($kind);
    }

    private function has(GameObject|int $object, string $keyword): bool
    {
        return $this->game->hasKeyword($this->game->objects[is_int($object) ? $object : $object->id], $keyword);
    }

    public function testRiotIsACounterOrHaste(): void
    {
        $one = $this->enters(self::RIOT);
        $asked = $this->game->choiceAwaiting();
        $this->assertNotSame(GameObject::BATTLEFIELD, $this->zone($one->id), 'It is not there yet.');
        $this->rejects(fn () => $this->game->chooseWord(1, $asked['id'], 'haste'));
        $this->rejects(fn () => $this->game->chooseWord(0, $asked['id'], 'flying'));
        $this->restore();
        $this->says('counter');
        $this->assertSame([1, false, 3], [$this->counters($one), $this->has($one, 'haste'), $this->game->power($this->game->objects[$one->id])]);

        $two = $this->enters(self::RIOT);
        $this->says('haste');
        $this->assertSame([0, true], [$this->counters($two), $this->has($two, 'haste')]);
        $this->passUntil(Step::Upkeep, $this->game->turn + 2);
        $this->assertTrue($this->has($two, 'haste'), 'It has haste for as long as it is there.');
    }

    public function testEachInstanceOfRiotIsAChoiceOfItsOwn(): void
    {
        $this->bear(0, 'Rhythm', 'Nontoken creatures you control have riot.', type: 'Enchantment');
        $one = $this->enters(self::RIOT);
        $this->says('haste');
        $this->says('counter');
        $this->assertSame([1, true], [$this->counters($one), $this->has($one, 'haste')]);

        $plain = $this->enters('');
        $this->says('counter');
        $this->assertSame(1, $this->counters($plain));

        $this->does('Create a 1/1 green Elf creature token.');
        $this->assertNull($this->game->choiceAwaiting(), 'A token has no riot.');
        $this->assertCount(1, $this->tokens(0));
    }

    public function testUnleashIsAChoiceAndItsCounterKeepsItFromBlocking(): void
    {
        $with = $this->enters('Unleash');
        $this->says('counter');
        $without = $this->enters('Unleash');
        $this->says('no');
        $this->assertSame([1, 0], [$this->counters($with), $this->counters($without)]);

        $attacker = $this->bear(1);
        $this->passUntil(Step::DeclareAttackers, $this->game->turn + 1);
        $this->game->declareAttackers(1, [$attacker]);
        $can = fn (GameObject $one) => $this->game->canBlock($this->game->objects[$one->id], $this->game->objects[$attacker]);
        $this->assertSame([false, true], [$can($with), $can($without)]);
    }

    public function testDevourTakesWhatItsControllerChooses(): void
    {
        [$a, $b, $c] = [$this->bear(0, 'A'), $this->bear(0, 'B'), $this->bear(0, 'C')];
        $theirs = $this->bear(1);
        $land = $this->made(0, 'Land', '{T}: Add {G}.');
        $one = $this->enters("Devour 2\nWhen this creature enters, you gain 1 life for each creature it devoured.\nThis creature has flying if it devoured a creature.");
        $asked = $this->game->choiceAwaiting();
        foreach ([[$theirs], [$land], [$one->id], [$a, $a]] as $wrong) {
            $this->rejects(fn () => $this->game->chooseSacrifice(0, $asked['id'], $wrong));
        }
        $this->gives([$a, $c]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($a), $this->zone($b), $this->zone($c)]);
        $this->assertSame([4, 22], [$this->counters($one), $this->life(0)]);
    }

    public function testDevourCanTakeNothingOrLands(): void
    {
        $bear = $this->bear(0);
        $none = $this->enters('Devour 1');
        $this->gives([]);
        $this->assertSame([0, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->counters($none), $this->zone($none->id), $this->zone($bear)]);

        $lands = [$this->made(0, 'Land', '{T}: Add {G}.'), $this->made(0, 'Land', '{T}: Add {G}.')];
        $two = $this->enters('Devour land 3');
        $asked = $this->game->choiceAwaiting();
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $asked['id'], [$bear]));
        $this->gives($lands);
        $this->assertSame(6, $this->counters($two));

        $food = [$this->bear(0), $this->bear(0), $this->bear(0)];
        $x = $this->enters('Devour X, where X is the number of creatures devoured this way');
        $this->gives($food);
        $this->assertSame(9, $this->counters($x));
    }

    public function testACardThatIsPutThereWithoutBeingCastDevoursToo(): void
    {
        $bear = $this->bear(0);
        $card = $this->bear(0, 'Hatchling', 'Devour 1', zone: GameObject::GRAVEYARD);
        $this->does('Return target creature card from your graveyard to the battlefield. You gain 3 life.', [$card]);
        $this->gives([$bear]);
        $this->assertSame([GameObject::BATTLEFIELD, 1, 23], [$this->zone($card), $this->counters($card), $this->life(0)]);
    }

    public function testCardsAreExiledFromAGraveyardAsItEnters(): void
    {
        [$mine, $theirs] = [$this->bear(0, 'A', zone: GameObject::GRAVEYARD), $this->bear(1, 'B', zone: GameObject::GRAVEYARD)];
        $one = $this->enters('As this creature enters, exile a card from a graveyard.');
        $this->assertNotSame(GameObject::BATTLEFIELD, $this->zone($one->id));
        $this->assertSame('look', $this->game->decision(0));
        $this->game->take(0, [$theirs]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::EXILE, GameObject::BATTLEFIELD], [$this->zone($mine), $this->zone($theirs), $this->zone($one->id)]);
    }

    public function testAmplifyCountsTheCardsThatAreRevealed(): void
    {
        [$ogre, $other] = [$this->bear(0, 'A', type: 'Creature — Ogre', zone: GameObject::HAND), $this->bear(0, 'B', type: 'Creature — Ogre Shaman', zone: GameObject::HAND)];
        $bear = $this->bear(0, zone: GameObject::HAND);
        $one = $this->enters('Amplify 2');
        $asked = $this->game->choiceAwaiting();
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $asked['id'], [$bear]));
        $this->gives([$ogre, $other]);
        $this->assertSame([4, GameObject::HAND], [$this->counters($one), $this->zone($ogre)]);
    }

    public function testWhatIsPaidOrRevealedAsItEntersIsOptional(): void
    {
        $text = 'As this creature enters, this creature enters with a +1/+1 counter on it if you control a Dragon. Otherwise, you may reveal a Dragon card from your hand. If you do, this creature enters with a +1/+1 counter on it.';
        $dragon = $this->bear(0, 'Drake', type: 'Creature — Dragon', zone: GameObject::HAND);
        foreach (['decline' => 0, 'accept' => 1] as $answer => $counters) {
            $one = $this->enters($text);
            $asked = $this->game->choiceAwaiting();
            $this->game->chooseOptional(0, 'optional_cost', $asked['id'], $answer);
            $this->settle();
            $this->assertSame([$counters, GameObject::HAND], [$this->counters($one), $this->zone($dragon)]);
        }
        $this->bear(0, 'Wyrm', type: 'Creature — Dragon');
        $this->assertSame(1, $this->counters($this->enters($text)));
    }

    public function testAKickedCreatureMillsAsItEnters(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->bear(0, zone: GameObject::LIBRARY);
        }
        $this->lands(0, 'Forest', 2);
        $text = "Kicker {1}\nAs this creature enters, if it was kicked, mill four cards.\nThis creature's power is equal to the number of creature cards in your graveyard.";
        $this->assertSame(0, $this->game->power($this->enters($text)));
        $id = $this->made(0, 'Creature — Leech', $text, [], GameObject::HAND);
        $this->game->cast(0, $id, 0, [], 'kick');
        $this->settle();
        $this->assertSame(4, $this->game->power($this->game->objects[$id]));
    }

    public function testAPlayerIsChosenAsItEnters(): void
    {
        $text = 'As this creature enters, choose a player.';
        $hurts = "{$text}\nWhenever this creature is dealt damage, it deals that much damage to the chosen player.\n{0}: This creature deals 1 damage to itself.";
        foreach (['You' => [19, 20], 'Opponent' => [19, 19]] as $word => $lives) {
            $doll = $this->enters($hurts);
            $this->says($word);
            $this->game->activate(0, $doll->id, 0);
            $this->settle();
            $this->assertSame($lives, [$this->life(0), $this->life(1)]);
        }
        $safe = $this->enters("{$text}\nThis creature has protection from the chosen player.");
        $this->says('Opponent');
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $bolt = $this->made(1, 'Instant', 'This spell deals 1 damage to target creature.', [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(1, $bolt, 0, ["o:{$safe->id}"]));
    }

    public function testCountersAreCountedAsItEnters(): void
    {
        $small = $this->enters('This creature enters with a number of stun counters on it equal to three minus X. If X is 2 or less, it enters tapped.', ['manaCost' => '{X}']);
        $this->assertSame([3, true], [$this->counters($small, 'stun'), $this->game->objects[$small->id]->tapped]);
        $this->lands(0, 'Forest', 8);
        $big = $this->enters('This creature enters with X +1/+1 counters on it. If X is 5 or more, it enters with an additional X +1/+1 counters on it.', ['manaCost' => '{X}'], 5);
        $this->assertSame(10, $this->counters($big));
        $some = $this->enters('This creature enters with X +1/+1 counters on it. If X is 5 or more, it enters with an additional X +1/+1 counters on it.', ['manaCost' => '{X}'], 3);
        $this->assertSame(3, $this->counters($some));

        $this->bear(1);
        $this->bear(1, 'Red', more: ['colors' => ['R']]);
        $this->bear(0, 'Red', more: ['colors' => ['R']]);
        $this->assertSame(4, $this->counters($this->enters('This creature enters with a number of page counters on it equal to the greatest number of creatures a player controls.'), 'page'), 'Three have entered, and there is a red one; the opponent has two.');
        $this->assertSame(2, $this->counters($this->enters('As this creature enters, choose an opponent. This creature enters with a -1/-1 counter on it for each creature that player controls.', ['toughness' => '5']), '-1/-1'));
        $this->assertSame(1 + 6, $this->counters($this->enters('This creature enters with a +1/+1 counter on it for each other red creature you control and a +1/+1 counter on it for each other creature you control.')));
    }

    public function testItEscapesWithMoreCounters(): void
    {
        $text = "This creature enters with two +1/+1 counters on it. It escapes with five +1/+1 counters on it instead.\nEscape—{G}, Exile one other card from your graveyard.";
        $this->assertSame(2, $this->counters($this->enters($text)));
        $id = $this->bear(0, 'Hydra', $text, zone: GameObject::GRAVEYARD);
        $this->bear(0, zone: GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 1);
        $this->game->cast(0, $id, 0, [], 'es');
        $this->settle();
        $this->assertSame(5, $this->counters($id));
    }

    public function testWhatConvokedItIsRemembered(): void
    {
        [$a, $b, $c] = [$this->bear(0, 'A'), $this->bear(0, 'B'), $this->bear(0, 'C')];
        $this->game->objects[$c]->tapped = true;
        $one = $this->enters("Convoke\nThis creature enters with two +1/+1 counters on it for each creature that convoked it.\nWhen this creature enters, put a flying counter on each creature that convoked it.", ['manaCost' => '{2}']);
        $this->assertSame([4, 1, 1, 0], [$this->counters($one), $this->counters($a, 'flying'), $this->counters($b, 'flying'), $this->counters($c, 'flying')]);
    }

    public function testTheNextCreatureSpellEntersWithMore(): void
    {
        $this->does('When you next cast a creature spell this turn, that creature enters with an additional +1/+1 counter on it.');
        $this->assertSame([1, 0], [$this->counters($this->enters('')), $this->counters($this->enters(''))]);

        $this->bear(0, 'Hound', 'Whenever you cast your first Human creature spell each turn, that creature enters with an additional +1/+1 counter on it for each Dog and/or Wolf you control.', type: 'Creature — Wolf');
        $this->bear(0, 'Dog', type: 'Creature — Dog');
        $this->assertSame(0, $this->counters($this->enters('')));
        $this->assertSame(2, $this->counters($this->enters('', type: 'Creature — Human')));
        $this->assertSame(0, $this->counters($this->enters('', type: 'Creature — Human')));
    }

    public function testWhatComesBackEntersWithMoreWhenItIsACreature(): void
    {
        $text = "Return target artifact or creature card with mana value 3 or less from your graveyard to the battlefield. If a creature enters this way, it enters with an additional +1/+1 counter on it.";
        [$bear, $rock] = [$this->bear(0, zone: GameObject::GRAVEYARD), $this->made(0, 'Artifact', '{T}: Add {C}.', [], GameObject::GRAVEYARD)];
        $this->does($text, [$bear]);
        $this->does($text, [$rock]);
        $this->assertSame([1, 0, GameObject::BATTLEFIELD], [$this->counters($bear), $this->counters($rock), $this->zone($rock)]);
    }

    public function testAllOtherCreaturesAreTurnedFaceDown(): void
    {
        [$mine, $theirs] = [$this->bear(0), $this->bear(1, 'Giant', more: ['power' => '7'])];
        $this->does('Create a 1/1 green Elf creature token.');
        $one = $this->enters("As this creature enters, turn all other nontoken creatures face down.\nThis creature's power and toughness are each equal to the number of face-down creatures on the battlefield.", ['power' => '*', 'toughness' => '*']);
        $this->assertSame([true, true, false, false], [$this->game->objects[$mine]->faceDown, $this->game->objects[$theirs]->faceDown, $this->tokens(0)[0]->faceDown, $this->game->objects[$one->id]->faceDown]);
        $this->assertSame([2, 2], [$this->game->power($this->game->objects[$theirs]), $this->game->power($this->game->objects[$one->id])]);
    }

    public function testASpellThatWaitsToEnterKeepsWhatItWasGiven(): void
    {
        $this->does('When you next cast a creature spell this turn, that creature enters with two additional +1/+1 counters on it.');
        $one = $this->enters(self::RIOT."\nWhen this creature enters, if you cast it, you gain 2 life.");
        $this->says('counter');
        $this->assertSame([3, 22], [$this->counters($one), $this->life(0)]);
    }
}
