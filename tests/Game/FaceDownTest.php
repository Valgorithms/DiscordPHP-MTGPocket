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

use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Permanents that are face down: manifested, cloaked, cast, or turned over.
 *
 * @covers \MTGPocket\Game\FaceDown
 * @covers \MTGPocket\Game\FaceDownText
 */
final class FaceDownTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Puts a card on top of a library. */
    private function onTop(string $type, string $text = '', array $more = [], int $seat = 0): int
    {
        return $this->made($seat, $type, $text, $more, GameObject::LIBRARY);
    }

    private function casts(string $text, array $targets = [], string $type = 'Sorcery', int $seat = 0): int
    {
        $spell = $this->made($seat, $type, $text, [], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $spell, 0, array_map(fn (int $id) => "o:{$id}", $targets));
        $this->settle();

        return $spell;
    }

    private function uses(int $id, int $index = 0, array $targets = [], int $seat = 0): void
    {
        $this->game->priority = $seat;
        $this->game->activate($seat, $id, $index, array_map(fn (int $target) => "o:{$target}", $targets));
        $this->settle();
    }

    private function says(string $word): void
    {
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], $word);
        $this->settle();
    }

    /** What a permanent looks like: its name, power, toughness, and whether it is face down. */
    private function looks(int $id): array
    {
        $object = $this->game->objects[$id];

        return [$object->name(), $this->game->power($object), $this->game->toughness($object), $object->faceDown];
    }

    /** The costs a face-down permanent can be turned up for now. */
    private function ups(int $id): array
    {
        $costs = [];
        foreach ($this->game->activatableAbilities($this->game->objects[$id]->controller) as [$object, $index]) {
            if ($object === $id) {
                $costs[$index] = strstr($this->game->objects[$id]->definition()->activated[$index]['text'], ':', true);
            }
        }

        return $costs;
    }

    private function refuses(callable $does): void
    {
        $before = $this->saved();
        try {
            $does();
            $this->fail('That is not allowed.');
        } catch (GameException) {
            $this->game = Game::fromArray($before);
        }
    }

    private const array DOWN = ['Face-down creature', 2, 2, true];

    public function testAManifestedCreatureTurnsUpForItsManaCost(): void
    {
        $ogre = $this->onTop('Creature — Ogre', "Trample\nWhen this creature enters, you gain 5 life.\nWhen this creature is turned face up, you gain 1 life.", ['name' => 'Secret Ogre', 'manaCost' => '{2}{G}', 'power' => '5', 'toughness' => '4', 'colors' => ['G']]);
        $life = $this->life(0);
        $this->casts('Manifest the top card of your library.');

        $this->assertSame(self::DOWN, $this->looks($ogre));
        $object = $this->game->objects[$ogre];
        $this->assertSame([[], [], 0, false, $life], [$object->definition()->colors, $object->definition()->subtypes, $object->definition()->cost->manaValue(), $this->game->hasKeyword($object, 'trample'), $this->life(0)]);
        $this->assertStringNotContainsString('Secret Ogre', implode("\n", $this->game->log), 'Nobody is told what it is.');
        $this->assertSame([], $this->ups($ogre));

        $this->lands(0, 'Forest', 3);
        $this->assertSame(['{2}{G}'], $this->ups($ogre));
        $this->game->activate(0, $ogre, 0);
        $this->assertSame(['Secret Ogre', 5, 4, false], $this->looks($ogre), 'It does not use the stack.');
        $this->settle();
        $this->assertSame($life + 1, $this->life(0));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$ogre], 'trample'));
    }

    public function testOnlyACreatureCardTurnsUpForItsManaCost(): void
    {
        $this->lands(0, 'Forest', 5);
        $land = $this->onTop('Land', '{T}: Add {G}.', ['manaCost' => null]);
        $this->casts('Manifest the top card of your library.');
        $trick = $this->onTop('Instant', 'You gain 3 life.', ['name' => 'Secret Trick', 'manaCost' => '{G}']);
        $this->casts('Manifest the top card of your library.');

        $this->assertSame([self::DOWN, self::DOWN, [], []], [$this->looks($land), $this->looks($trick), $this->ups($land), $this->ups($trick)]);

        $up = 'Turn target face-down creature you control face up.';
        $this->casts($up, [$trick]);
        $this->assertSame(self::DOWN, $this->looks($trick), 'An instant is revealed and stays face down.');
        $this->assertStringContainsString('Secret Trick', implode("\n", $this->game->log));
        $this->casts($up, [$land]);
        $this->assertFalse($this->game->objects[$land]->faceDown);
        $this->assertTrue($this->game->objects[$land]->definition()->isLand());
    }

    public function testACloakedCardHasWard(): void
    {
        $ogre = $this->onTop('Creature — Ogre', '', ['manaCost' => '{0}', 'power' => '5']);
        $this->casts('Cloak the top card of your library.');
        $plain = $this->onTop('Creature — Ogre', '', ['manaCost' => '{0}']);
        $this->casts('Manifest the top card of your library.');

        $this->assertSame([self::DOWN, self::DOWN], [$this->looks($ogre), $this->looks($plain)]);
        $this->assertNotNull($this->game->objects[$ogre]->definition()->ward);
        $this->assertNull($this->game->objects[$plain]->definition()->ward);
        $this->uses($ogre);
        $this->assertNull($this->game->objects[$ogre]->definition()->ward);
    }

    public function testManifestDreadChoosesOneOfTwo(): void
    {
        $ogre = $this->onTop('Creature — Ogre');
        $land = $this->onTop('Land', '{T}: Add {G}.', ['manaCost' => null]);
        $this->casts('Manifest dread.');
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([[$land, $ogre], [$land, $ogre], 1], [$choice['cards'], $choice['eligible'], $choice['take']]);
        $this->refuses(fn () => $this->game->take(0, []));

        $this->game->take(0, [$land]);
        $this->settle();

        $this->assertSame([self::DOWN, GameObject::GRAVEYARD], [$this->looks($land), $this->zone($ogre)]);
    }

    public function testWithOneCardLeftThatOneIsManifested(): void
    {
        $this->game->players[0]->library = array_slice($this->game->players[0]->library, 0, 1);
        [$last] = $this->game->players[0]->library;
        $this->casts('Manifest dread.');

        $this->assertSame([self::DOWN, []], [$this->looks($last), $this->game->players[0]->library]);
    }

    public function testWhatFollowsIsAboutThatCreature(): void
    {
        $this->onTop('Creature — Ogre');
        $ogre = $this->onTop('Creature — Ogre');
        $this->casts('Manifest dread, then put two +1/+1 counters on that creature.');
        $this->game->take(0, [$ogre]);
        $this->settle();
        $this->assertSame(['Face-down creature', 4, 4, true], $this->looks($ogre));

        $second = $this->onTop('Creature — Ogre');
        $machete = $this->made(0, 'Artifact — Equipment', "When this Equipment enters, cloak the top card of your library, then attach this Equipment to it.\nEquipped creature gets +2/+1.\nEquip {4}", [], GameObject::HAND);
        $this->game->cast(0, $machete);
        $this->settle();
        $this->assertSame(['Face-down creature', 4, 3, true], $this->looks($second));
        $this->assertSame($second, $this->game->objects[$machete]->attachedTo);
    }

    public function testSeveralCardsAndTheLibraryOfAnother(): void
    {
        $two = [$this->onTop('Creature — Ogre'), $this->onTop('Creature — Ogre')];
        $this->casts('Manifest the top two cards of your library.');
        $this->assertSame([self::DOWN, self::DOWN], array_map(fn (int $id) => $this->looks($id), $two));

        $theirs = $this->onTop('Creature — Ogre', '', ['name' => 'Their Ogre'], 1);
        $bear = $this->made(1, 'Creature — Bear');
        $this->casts('Exile target creature. Its controller manifests the top card of their library.', [$bear]);
        $this->assertSame([GameObject::EXILE, self::DOWN, 1], [$this->zone($bear), $this->looks($theirs), $this->game->objects[$theirs]->controller]);
    }

    public function testACardFromTheHandIsManifested(): void
    {
        $scroll = $this->made(0, 'Artifact', '{0}: Manifest a card from your hand.');
        $this->uses($scroll);
        $this->assertNull($this->game->choiceAwaiting(), 'There is no card to manifest.');
        $trick = $this->made(0, 'Instant', 'You gain 3 life.', ['name' => 'Hidden Trick'], GameObject::HAND);
        $other = $this->made(0, 'Creature — Ogre', '', ['name' => 'Hidden Ogre'], GameObject::HAND);
        $this->uses($scroll);
        $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $trick);
        $this->settle();

        $this->assertSame([self::DOWN, GameObject::HAND], [$this->looks($trick), $this->zone($other)]);
        $this->assertStringNotContainsString('Hidden Trick', implode("\n", $this->game->log));
    }

    public function testNothingACardSaysHappensAsItEntersFaceDown(): void
    {
        $hydra = $this->onTop('Creature — Hydra', "This creature enters tapped.\nThis creature enters with three +1/+1 counters on it.", ['manaCost' => '{G}']);
        $this->casts('Manifest the top card of your library.');
        $this->assertSame([self::DOWN, false], [$this->looks($hydra), $this->game->objects[$hydra]->tapped]);
    }

    public function testAMorphCardHasTwoWaysToTurnUp(): void
    {
        $morph = $this->onTop('Creature — Beast', 'Megamorph {1}{G}', ['name' => 'Two Ways', 'manaCost' => '{4}{G}', 'power' => '4', 'toughness' => '4']);
        $this->casts('Manifest the top card of your library.');
        $this->lands(0, 'Forest', 5);
        $this->assertSame(['{1}{G}', '{4}{G}'], $this->ups($morph));

        $before = $this->saved();
        $this->uses($morph, 1);
        $this->assertSame(['Two Ways', 4, 4, false], $this->looks($morph), 'No counter: its megamorph cost was not paid.');
        $this->game = Game::fromArray($before);
        $this->uses($morph, 0);
        $this->assertSame(['Two Ways', 5, 5, false], $this->looks($morph));
    }

    public function testCountersArePutOnItAsItTurnsUp(): void
    {
        $hydra = $this->made(0, 'Creature — Snake Hydra', "This creature enters with X +1/+1 counters on it.\nMorph {0}\nAs this creature is turned face up, put five +1/+1 counters on it.", ['manaCost' => '{X}{G}{G}', 'power' => '0', 'toughness' => '0'], GameObject::HAND);
        $this->lands(0, 'Forest', 3);
        $this->game->cast(0, $hydra, 0, [], 'morph');
        $this->settle();
        $this->assertSame(self::DOWN, $this->looks($hydra));

        $this->game->activate(0, $hydra, 0);
        $this->assertSame([GameObject::BATTLEFIELD, 5], [$this->zone($hydra), $this->game->power($this->game->objects[$hydra])]);
        $this->assertSame([], $this->game->stack);
    }

    public function testCountersAsItEntersOrTurnsUp(): void
    {
        $this->made(0, 'Creature — Bear');
        $text = "As this creature enters or is turned face up, put X +1/+1 counters on it, where X is the number of other creatures you control.\nDisguise {0}";
        $cast = $this->made(0, 'Creature — Centaur', $text, [], GameObject::HAND);
        $this->game->cast(0, $cast);
        $this->settle();
        $this->assertSame(3, $this->game->power($this->game->objects[$cast]));

        $hidden = $this->onTop('Creature — Centaur', $text);
        $this->casts('Manifest the top card of your library.');
        $this->assertSame(self::DOWN, $this->looks($hidden));
        $this->uses($hidden);
        $this->assertSame(4, $this->game->power($this->game->objects[$hidden]));
    }

    public function testItIsShownWhenItLeaves(): void
    {
        $ogre = $this->onTop('Creature — Ogre', 'When this creature dies, you gain 5 life.', ['name' => 'Shown Ogre']);
        $this->casts('Manifest the top card of your library.');
        $life = $this->life(0);
        $this->casts('Destroy target creature.', [$ogre]);

        $this->assertSame([GameObject::GRAVEYARD, $life, 'Shown Ogre'], [$this->zone($ogre), $this->life(0), $this->game->objects[$ogre]->name()]);
        $this->assertStringContainsString('was Shown Ogre', implode("\n", $this->game->log));
        $this->assertNull($this->game->objects[$ogre]->veil);
    }

    public function testFaceDownCreaturesAreADescription(): void
    {
        $this->made(0, 'Enchantment', "Whenever a face-down creature you control enters, you gain 1 life.\nFace-down creatures you control get +0/+1.\nFace-down creatures you control enter with a flying counter on them.");
        $this->made(0, 'Enchantment', 'Whenever you turn a permanent face up, put a +1/+1 counter on it.');
        $life = $this->life(0);
        $bear = $this->made(0, 'Creature — Bear', '', [], GameObject::HAND);
        $this->game->cast(0, $bear);
        $this->settle();
        $this->assertSame([$life, 2], [$this->life(0), $this->game->toughness($this->game->objects[$bear])]);

        $ogre = $this->onTop('Creature — Ogre');
        $this->casts('Manifest the top card of your library.');
        $this->assertSame([$life + 1, ['Face-down creature', 2, 3, true], true], [$this->life(0), $this->looks($ogre), $this->game->hasKeyword($this->game->objects[$ogre], 'flying')]);
        $this->uses($ogre);
        $this->assertSame([3, 3], array_slice($this->looks($ogre), 1, 2));
    }

    public function testAFaceDownCreatureEnteredThisTurn(): void
    {
        $tipster = $this->made(0, 'Creature — Mole', 'At the beginning of your end step, if a face-down creature entered the battlefield under your control this turn, put a +1/+1 counter on this creature.');
        $this->made(0, 'Creature — Bear');
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(2, $this->game->power($this->game->objects[$tipster]));

        $this->passUntil(Step::PrecombatMain, 3);
        $ogre = $this->onTop('Creature — Ogre', '', ['manaCost' => '{0}']);
        $this->casts('Manifest the top card of your library.');
        $this->uses($ogre);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(3, $this->game->power($this->game->objects[$tipster]), 'It was face down as it entered.');
    }

    public function testACreatureIsTurnedFaceDown(): void
    {
        $wall = $this->made(0, 'Creature — Wall', "Defender\n{0}: Turn this creature face down.\nMorph {0}", ['power' => '0', 'toughness' => '5']);
        $this->uses($wall);
        $this->assertSame(self::DOWN, $this->looks($wall));
        $this->restore();
        $this->assertSame([self::DOWN, ['{0}']], [$this->looks($wall), $this->ups($wall)]);
        $this->uses($wall);
        $this->assertFalse($this->game->objects[$wall]->faceDown);

        $bear = $this->made(1, 'Creature — Bear', '', ['power' => '7']);
        $quanar = $this->made(0, 'Artifact', '{0}: Turn target creature face down.');
        $this->uses($quanar, 0, [$bear]);
        $this->assertSame([self::DOWN, []], [$this->looks($bear), $this->ups($bear)], 'Without a morph cost it stays that way.');
        $werewolf = $this->made(1, 'Creature — Werewolf', '', ['name' => 'Two Faces', 'layout' => 'transform', 'back' => ['name' => 'Other Face', 'type' => 'Creature — Werewolf', 'power' => '4', 'toughness' => '4']]);
        $this->uses($quanar, 0, [$werewolf]);
        $this->assertSame('Two Faces', $this->looks($werewolf)[0]);
    }

    public function testItReturnsFaceDown(): void
    {
        $phoenix = $this->made(0, 'Creature — Phoenix', "When this creature dies, return it to the battlefield face down under your control.\nMorph {0}", ['power' => '4']);
        $this->casts('Destroy target creature.', [$phoenix]);
        $this->assertSame([GameObject::BATTLEFIELD, self::DOWN], [$this->zone($phoenix), $this->looks($phoenix)]);
        $this->uses($phoenix);
        $this->assertSame(4, $this->looks($phoenix)[1]);
    }

    public function testWhoMayLookAtIt(): void
    {
        $ogre = $this->onTop('Creature — Ogre', '', [], 1);
        $this->casts('Manifest the top card of your library.', [], 'Instant', 1);
        $object = fn () => $this->game->objects[$ogre];
        $this->assertSame([false, true], [$this->game->maySeeUnder(0, $object()), $this->game->maySeeUnder(1, $object())]);

        $teller = $this->made(0, 'Creature — Shaman', '{0}: Look at target face-down creature.');
        $this->uses($teller, 0, [$ogre]);
        $this->restore();
        $this->assertTrue($this->game->maySeeUnder(0, $object()));

        $second = $this->onTop('Creature — Ogre', '', [], 1);
        $this->casts('Manifest the top card of your library.', [], 'Instant', 1);
        $this->assertFalse($this->game->maySeeUnder(0, $this->game->objects[$second]));
        $this->made(0, 'Artifact', 'You may look at the top card of your library and at face-down creatures you don\'t control any time.');
        $this->assertTrue($this->game->maySeeUnder(0, $this->game->objects[$second]));
    }

    public function testFaceDownSpellsCostLess(): void
    {
        $this->made(0, 'Enchantment', 'The first face-down creature spell you cast each turn costs {3} less to cast.');
        $this->made(0, 'Enchantment', 'Green spells you cast cost {3} less to cast.');
        $cards = array_map(fn () => $this->made(0, 'Creature — Beast', 'Morph {5}', ['manaCost' => '{6}{G}', 'colors' => ['G']], GameObject::HAND), [1, 2]);
        $can = fn (int $id) => $this->game->canCast(0, $id, 'morph');
        $this->assertSame([true, false], [$can($cards[0]), $this->game->canCast(0, $cards[0])]);

        $this->game->cast(0, $cards[0], 0, [], 'morph');
        $this->settle();
        $this->assertSame([self::DOWN, false], [$this->looks($cards[0]), $can($cards[1])], 'Face down it is not green, and the first one is cast.');
    }

    public function testACopyOfAManifestedCreatureIsAPlainOne(): void
    {
        $ogre = $this->onTop('Creature — Ogre', 'Flying', ['power' => '6', 'manaCost' => '{0}']);
        $this->casts('Cloak the top card of your library.');
        $this->casts("Create a token that's a copy of target creature you control.", [$ogre]);
        $tokens = array_values(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isToken()));

        $this->assertCount(1, $tokens);
        $this->assertSame([2, false, [], true], [$this->game->power($tokens[0]), $tokens[0]->faceDown, $tokens[0]->definition()->activated, $tokens[0]->definition()->ward !== null]);
    }

    public function testASavedVeilMustBeOne(): void
    {
        $ogre = $this->onTop('Creature — Ogre');
        $this->casts('Manifest the top card of your library.');
        $saved = $this->saved();
        foreach ($saved['objects'] as &$object) {
            if ($object['id'] === $ogre) {
                $object['veil'] = 'curtain';
            }
        }
        unset($object);
        $this->expectExceptionMessage('Invalid saved face-down permanent.');
        Game::fromArray($saved);
    }

    public function testTappingOrUntappingIsAChoice(): void
    {
        $bear = $this->made(1, 'Creature — Bear');
        $twiddle = $this->made(0, 'Artifact', '{0}: You may tap or untap target creature.');
        foreach ([['tap', true], ['neither', true], ['untap', false], ['untap', false]] as [$word, $tapped]) {
            $this->uses($twiddle, 0, [$bear]);
            $this->assertSame(['tap', 'untap', 'neither'], $this->game->choiceAwaiting()['options']);
            $this->refuses(fn () => $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'sleep'));
            $this->says($word);
            $this->assertSame($tapped, $this->game->objects[$bear]->tapped, $word);
        }
        $land = $this->battlefield(0, 'Forest');
        $must = $this->made(0, 'Artifact', '{0}: Tap or untap target permanent.');
        $this->uses($must, 0, [$land]);
        $this->assertSame(['untap', 'tap'], $this->game->choiceAwaiting()['options'], 'What helps its controller comes first.');
    }
}
