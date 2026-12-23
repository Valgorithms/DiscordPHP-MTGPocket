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

/** What tests of copies have in common: made up cards, and what became of them. */
abstract class CopyTestCase extends GameTestCase
{
    protected const string CLONE = 'You may have Clone enter as a copy of any creature on the battlefield';

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    protected static function reads(string $text, string $type = 'Sorcery', string $name = 'Zorp'): CardDefinition
    {
        return new CardDefinition(['name' => $name, 'type' => $type, 'text' => $text, 'manaCost' => '{2}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []));
    }

    protected function bear(int $seat, string $name = 'Bear', string $text = '', array $more = [], string $type = 'Creature — Bear', string $zone = GameObject::BATTLEFIELD): int
    {
        return $this->made($seat, $type, $text, $more + ['name' => $name, 'colors' => ['G'], 'manaCost' => '{1}{G}'], $zone);
    }

    /** Resolves the stack, saving and loading before every step, until it is done or a player must choose. */
    protected function settle(): void
    {
        for ($i = 0; $i < 12 && $this->game->stack !== [] && $this->game->choiceAwaiting() === null; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->restore();
    }

    /** Casts a free spell with a text, and resolves it. */
    protected function does(string $text, array $targets = [], int $x = 0, array $more = [], string $type = 'Sorcery'): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $this->game->cast(0, $id, $x, array_map(fn (int $target) => "o:{$target}", $targets));
        $this->settle();

        return $id;
    }

    /** Casts a free Clone with an exception, and has it copy something. */
    protected function clones(?int $what, string $text = self::CLONE.'.', int $x = 0, string $type = 'Creature — Shapeshifter', array $more = []): GameObject
    {
        $id = $this->does($text, [], $x, $more + ['name' => 'Clone', 'power' => '0', 'toughness' => '0'], $type);
        $this->answer($what);

        return $this->game->objects[$id];
    }

    protected function answer(?int $what, int $seat = 0): void
    {
        $this->assertSame('pick', $this->game->decision($seat));
        $this->game->choosePick($seat, $this->game->choiceAwaiting()['id'], $what);
        $this->settle();
    }

    /** @return GameObject[] A player's tokens, the oldest first. */
    protected function tokens(int $seat): array
    {
        return array_values(array_filter($this->game->permanents($seat), fn (GameObject $o) => $o->definition()->isToken()));
    }

    /** What something is, briefly: `Bear 2/2 G Creature — Bear`. */
    protected function is(GameObject|int $object): string
    {
        $object = is_int($object) ? $this->game->objects[$object] : $object;
        $card = $object->definition();

        return implode(' ', array_filter([$card->name, $this->game->isCreature($object) ? "{$this->game->power($object)}/{$this->game->toughness($object)}" : '', implode($card->colors), $card->typeLine]));
    }

    protected function rejects(callable $call): void
    {
        $before = $this->game->toArray();
        try {
            $call();
            $this->fail('An illegal answer was taken.');
        } catch (GameException) {
            $this->assertSame($before, $this->game->toArray());
        }
    }
}
