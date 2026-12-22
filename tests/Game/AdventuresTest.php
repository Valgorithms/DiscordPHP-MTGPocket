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

/**
 * Second halves of cards: Adventures and Omens, aftermath, and what flip
 * cards turn into.
 *
 * @covers \MTGPocket\Game\Faces
 * @covers \MTGPocket\Game\CardDefinition
 */
final class AdventuresTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** A 4/3 Giant for {2}{R}, with a sorcery for {R} on its Adventure. */
    private function giant(string $zone = GameObject::HAND, string $kind = 'Adventure', string $text = 'Smash deals 2 damage to any target.', string $giant = ''): int
    {
        return $this->made(0, 'Creature — Giant', $giant, [
            'name' => 'Old Giant // Smash', 'manaCost' => '{2}{R}', 'manaValue' => 3, 'colors' => ['R'], 'power' => '4', 'toughness' => '3', 'layout' => 'adventure',
            'adventure' => ['name' => 'Smash', 'type' => "Sorcery — {$kind}", 'types' => ['Sorcery'], 'subtypes' => [$kind], 'manaCost' => '{R}', 'manaValue' => 1, 'colors' => ['R'], 'text' => $text],
        ], $zone);
    }

    private function casts(int $id, string $how = '', array $targets = []): void
    {
        $this->game->priority = 0;
        $this->game->cast(0, $id, 0, $targets, $how);
    }

    private function destroy(int $id): void
    {
        $this->lands(0, 'Swamp', 1);
        $this->casts($this->made(0, 'Instant', 'Destroy target creature.', ['manaCost' => '{B}'], GameObject::HAND), '', ["o:{$id}"]);
        $this->settle();
    }

    private function put(int $id, string $zone): void
    {
        (fn () => $this->moveTo($this->objects[$id], $zone))->call($this->game);
    }

    /** @return string[] */
    private function hows(int $id): array
    {
        return array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $id), 'how');
    }

    public function testTheAdventureFirstAndThenTheCreatureFromExile(): void
    {
        $giant = $this->giant();
        $this->lands(0, 'Mountain', 4);
        $this->game->priority = 0;
        $this->assertSame(['', 'av'], $this->hows($giant));
        $this->casts($giant, 'av', ['p:1']);
        $this->assertSame('Smash', $this->game->objects[$giant]->name());
        $this->settle();
        $this->assertSame(18, $this->life(1));
        $this->assertSame(GameObject::EXILE, $this->zone($giant));

        $this->restore();
        $this->game->priority = 0;
        $hows = $this->hows($giant);
        $this->assertCount(1, $hows, 'Only the creature, never the Adventure again.');
        $this->casts($giant, $hows[0]);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($giant));
        $this->assertSame([4, 3], [$this->game->power($this->game->objects[$giant]), $this->game->toughness($this->game->objects[$giant])]);
    }

    public function testTheAdventureCannotBeCastAgainFromExile(): void
    {
        $giant = $this->giant();
        $this->lands(0, 'Mountain', 4);
        $this->casts($giant, 'av', ['p:1']);
        $this->settle();
        $this->expectException(GameException::class);
        $this->casts($giant, 'mp,av', ['p:1']);
    }

    public function testTheCreatureItselfIsAnOrdinarySpell(): void
    {
        $giant = $this->giant();
        $this->lands(0, 'Mountain', 3);
        $this->casts($giant);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($giant));
        $this->assertSame(20, $this->life(1));
    }

    public function testACounteredAdventureGoesToTheGraveyard(): void
    {
        $giant = $this->giant();
        $this->lands(0, 'Mountain', 1);
        $this->lands(1, 'Island', 2);
        $counter = $this->made(1, 'Instant', 'Counter target spell.', ['manaCost' => '{1}{U}'], GameObject::HAND);
        $this->casts($giant, 'av', ['p:1']);
        $this->game->priority = 1;
        $this->game->cast(1, $counter, 0, ['s:'.$this->game->stack[0]['id']]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($giant));
        $this->assertSame(20, $this->life(1));
        $this->assertSame([], $this->hows($giant));
    }

    public function testAnAdventureWithoutATargetLeftGoesToTheGraveyard(): void
    {
        $giant = $this->giant(text: 'Smash deals 2 damage to target creature.');
        $bear = $this->made(1, 'Creature — Bear', '', ['power' => '2', 'toughness' => '2']);
        $this->lands(0, 'Mountain', 1);
        $this->casts($giant, 'av', ["o:{$bear}"]);
        $this->put($bear, GameObject::EXILE);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($giant));
    }

    public function testAnOmenIsShuffledIntoTheLibrary(): void
    {
        $giant = $this->giant(kind: 'Omen');
        $this->lands(0, 'Mountain', 1);
        $before = count($this->game->players[0]->library);
        $this->casts($giant, 'av', ['p:1']);
        $this->settle();
        $this->assertSame(18, $this->life(1));
        $this->assertSame(GameObject::LIBRARY, $this->zone($giant));
        $this->assertCount($before + 1, $this->game->players[0]->library);
    }

    public function testWhatTheAdventureCannotReadIsShown(): void
    {
        $card = new CardDefinition(['uuid' => 'x', 'name' => 'Old Giant // Smash', 'type' => 'Creature — Giant', 'types' => ['Creature'], 'power' => '4', 'toughness' => '3', 'layout' => 'adventure',
            'adventure' => ['name' => 'Smash', 'type' => 'Sorcery — Adventure', 'types' => ['Sorcery'], 'manaCost' => '{R}', 'text' => 'Smash bamboozles target wizard.']]);
        $this->assertSame(['CARDNAME bamboozles target wizard.'], $card->unsupported);
    }

    /** A sorcery for {1}{G}, with another for {1}{B} that is cast from the graveyard. */
    private function split(string $zone): int
    {
        return $this->made(0, 'Sorcery', 'You gain 3 life.', [
            'name' => 'Mend // Rend', 'manaCost' => '{1}{G}', 'colors' => ['G'], 'layout' => 'aftermath',
            'aftermath' => ['name' => 'Rend', 'type' => 'Sorcery', 'types' => ['Sorcery'], 'subtypes' => [], 'manaCost' => '{1}{B}', 'colors' => ['B'],
                'text' => "Aftermath (Cast this spell only from your graveyard. Then exile it.)\nTarget player loses 2 life."],
        ], $zone);
    }

    public function testAftermathOnlyFromTheGraveyard(): void
    {
        $split = $this->split(GameObject::HAND);
        $this->lands(0, 'Forest', 2);
        $this->lands(0, 'Swamp', 4);
        $this->game->priority = 0;
        $this->assertSame([''], $this->hows($split));
        $this->casts($split);
        $this->settle();
        $this->assertSame(23, $this->life(0));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($split));

        $this->restore();
        $this->game->priority = 0;
        $this->assertSame(['am,fb'], $this->hows($split));
        $this->casts($split, 'am,fb', ['p:1']);
        $this->settle();
        $this->assertSame(18, $this->life(1));
        $this->assertSame(GameObject::EXILE, $this->zone($split));
        $this->assertSame([], $this->hows($split));
    }

    public function testAftermathNeedsItsOwnMana(): void
    {
        $split = $this->split(GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 4);
        $this->game->priority = 0;
        $this->assertSame([], $this->hows($split));
    }

    public function testAftermathIsNotCastFromTheHand(): void
    {
        $split = $this->split(GameObject::HAND);
        $this->lands(0, 'Swamp', 4);
        $this->expectException(GameException::class);
        $this->casts($split, 'am', ['p:1']);
    }

    private function flipper(string $text, string $zone = GameObject::BATTLEFIELD): int
    {
        return $this->made(0, 'Creature — Human Monk', $text, [
            'name' => 'Young Monk // Dosan, the Old', 'manaCost' => '{2}{G}', 'manaValue' => 3, 'colors' => ['G'], 'power' => '1', 'toughness' => '1', 'layout' => 'flip',
            'back' => ['name' => 'Dosan, the Old', 'type' => 'Legendary Creature — Human Monk', 'types' => ['Creature'], 'supertypes' => ['Legendary'], 'subtypes' => ['Human', 'Monk'],
                'power' => '5', 'toughness' => '6', 'text' => 'Trample', 'colors' => ['G']],
        ], $zone);
    }

    public function testAFlipCardFlipsOnceAndKeepsItsCost(): void
    {
        $monk = $this->flipper('{T}: You gain 1 life. If you have 22 or more life, flip this creature.');
        $this->assertSame([], $this->game->objects[$monk]->printed()->unsupported);
        $this->game->objects[$monk]->sick = false;
        $this->game->priority = 0;
        $this->game->activate(0, $monk, 0, []);
        $this->settle();
        $this->assertSame('Young Monk', explode(' //', $this->game->objects[$monk]->name())[0]);

        $this->game->players[0]->life = 21;
        $this->game->objects[$monk]->tapped = false;
        $this->game->priority = 0;
        $this->game->activate(0, $monk, 0, []);
        $this->settle();
        $object = $this->game->objects[$monk];
        $this->assertSame('Dosan, the Old', $object->name());
        $this->assertSame([5, 6], [$this->game->power($object), $this->game->toughness($object)]);
        $this->assertTrue($this->game->hasKeyword($object, 'trample'));
        $this->assertSame(3, (int) $object->battlefieldManaValue());
        $this->assertSame('{2}{G}', $object->definition()->card['manaCost']);

        $this->restore();
        $this->assertSame('Dosan, the Old', $this->game->objects[$monk]->name());
        $this->put($monk, GameObject::HAND);
        $this->assertSame('Young Monk', explode(' //', $this->game->objects[$monk]->name())[0]);
    }

    public function testAFlipCardIsNotTransformedNorCastAsItsOtherHalf(): void
    {
        $monk = $this->flipper('', GameObject::HAND);
        $this->lands(0, 'Forest', 3);
        $this->game->priority = 0;
        $this->assertSame([''], $this->hows($monk));
        $this->casts($monk);
        $this->settle();
        $this->assertFalse($this->game->objects[$monk]->transformed);
    }

    public function testACardThatDiesIsCastFromTheGraveyardOnlyAsItsAdventure(): void
    {
        $giant = $this->giant(GameObject::BATTLEFIELD, giant: 'When CARDNAME dies, you may cast it from your graveyard as an Adventure until the end of your next turn.');
        $this->lands(0, 'Mountain', 4);
        $this->destroy($giant);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($giant));
        $this->restore();
        $this->game->priority = 0;
        $hows = $this->hows($giant);
        $this->assertCount(1, $hows);
        $this->assertStringContainsString('av', $hows[0]);
        $this->casts($giant, $hows[0], ['p:1']);
        $this->settle();
        $this->assertSame(18, $this->life(1));
        $this->assertSame(GameObject::EXILE, $this->zone($giant));
        $this->game->priority = 0;
        $this->assertCount(1, $this->hows($giant));
    }

    public function testCardsThatHaveAnAdventureAreCountedButOmensAreNot(): void
    {
        $this->giant(GameObject::GRAVEYARD);
        $this->giant(GameObject::GRAVEYARD, 'Omen');
        $this->made(0, 'Instant', 'Draw a card.', [], GameObject::GRAVEYARD);
        $this->made(0, 'Creature — Bear', '', ['power' => '2', 'toughness' => '2'], GameObject::GRAVEYARD);
        $this->lands(0, 'Mountain', 1);
        $bolt = $this->made(0, 'Sorcery', 'CARDNAME deals X damage to target player, where X is 2 plus the number of cards in your graveyard that are instant cards, sorcery cards, and/or have an Adventure.', ['manaCost' => '{R}'], GameObject::HAND);
        $this->casts($bolt, '', ['p:1']);
        $this->settle();
        $this->assertSame(16, $this->life(1));
    }

    public function testOnlyCardsThatHaveAnAdventureAreTakenFromWhatWasMilled(): void
    {
        $spell = $this->made(0, 'Sorcery', 'Mill three cards. Then put all cards that have an Adventure from among the milled cards into your hand.', ['manaCost' => '{R}'], GameObject::HAND);
        [$giant, $omen] = [$this->giant(), $this->giant(kind: 'Omen')];
        $this->put($giant, GameObject::LIBRARY);
        $this->put($omen, GameObject::LIBRARY);
        $this->lands(0, 'Mountain', 1);
        $this->casts($spell);
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($giant));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($omen));
    }

    public function testAFlipCardThatDiesReturnsFlipped(): void
    {
        $monk = $this->flipper('When CARDNAME dies, return it to the battlefield flipped.');
        $this->destroy($monk);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($monk));
        $this->assertSame('Dosan, the Old', $this->game->objects[$monk]->name());
    }

    public function testAShortNameIsTheCardItself(): void
    {
        $card = new CardDefinition(['uuid' => 'x', 'name' => 'Jorah the Meddler', 'type' => 'Legendary Creature — Spirit', 'types' => ['Creature'], 'supertypes' => ['Legendary'], 'subtypes' => ['Spirit'],
            'power' => '3', 'toughness' => '4', 'text' => 'Remove a ki counter from Jorah: Draw a card.']);
        $this->assertSame([], $card->unsupported);
        $other = new CardDefinition(['uuid' => 'y', 'name' => 'Tuk the Explorer', 'type' => 'Legendary Creature — Goblin', 'types' => ['Creature'], 'supertypes' => ['Legendary'], 'subtypes' => ['Goblin'],
            'power' => '1', 'toughness' => '1', 'text' => 'When Tuk the Explorer dies, create Tuk the Returned, a legendary 5/5 colorless Goblin Golem artifact creature token.']);
        $this->assertSame('Tuk the Returned', $other->triggered[0]['effects'][0]['token']['name']);
    }

    public function testTheHalvesOfRealLayoutsAreRead(): void
    {
        $card = new CardDefinition(['uuid' => 'x', 'name' => 'A // B', 'type' => 'Instant', 'types' => ['Instant'], 'manaCost' => '{R}', 'layout' => 'aftermath', 'text' => 'Draw a card.',
            'aftermath' => ['name' => 'B', 'type' => 'Sorcery', 'types' => ['Sorcery'], 'manaCost' => '{X}{B}', 'text' => "Aftermath\nDraw a card."]]);
        $this->assertSame('{X}{B}', $card->faces['aftermath']->flashback);
        $this->assertSame([], $card->unsupported);
    }
}
