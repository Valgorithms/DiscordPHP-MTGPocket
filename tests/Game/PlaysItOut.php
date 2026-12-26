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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/** Short ways to say what players do, for tests that play a card out. */
trait PlaysItOut
{
    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    private function says(string $option, int $seat = 0): void
    {
        $this->assertSame('optional_cost', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    private function word(string $word, int $seat = 0): void
    {
        $this->assertSame('word', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseWord($seat, $this->game->choiceAwaiting()['id'], $word);
        $this->settle();
    }

    /** @param int[] $ids */
    private function takes(array $ids, int $seat = 0): void
    {
        $this->game->take($seat, $ids);
        $this->settle();
    }

    /** @param int[] $ids */
    private function picks(array $ids, int $seat = 0): void
    {
        $this->assertSame('sacrifice', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseSacrifice($seat, $this->game->choiceAwaiting()['id'], $ids);
        $this->settle();
    }

    private function uses(int $id, int $index = 0, array $targets = [], int $seat = 0, ?int $x = null): void
    {
        $this->game->activate($seat, $id, $index, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets), $x);
        $this->settle();
    }

    private function attacks(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers($this->game->active, $ids);
        $this->settle();
    }

    /** Chooses the targets of what waits for them. */
    private function aims(int|string ...$targets): void
    {
        $this->assertNotNull($this->game->triggerAwaitingTargets());
        $this->game->chooseTriggerTargets(0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    /** The first way there is to cast a card now, or none. */
    private function how(int $id, int $seat = 0): ?string
    {
        return array_values(array_filter($this->game->plays($seat), fn (array $play) => $play['id'] === $id))[0]['how'] ?? null;
    }

    /** Puts cards on top of a library, the last one on top. */
    private function onTop(int $seat, array ...$cards): array
    {
        return array_map(fn (array $card) => $this->bear($seat, $card[0], $card[2] ?? '', $card[3] ?? [], $card[1] ?? 'Creature — Bear', GameObject::LIBRARY), $cards);
    }

    /** An Aura on something, which its controller has put there. */
    private function on(int $host, string $text, int $seat = 0): int
    {
        $this->game->objects[$aura = $this->made($seat, 'Enchantment — Aura', "Enchant permanent\n{$text}")]->attachedTo = $host;

        return $aura;
    }

    private function dies(int $id): void
    {
        $this->does('Destroy target creature.', [$id]);
    }

    private function finds(int $id, int $seat = 0): void
    {
        $this->restore();
        if ($this->game->choiceAwaiting() !== null) {
            $this->game->take($seat, [$id]);
        }
        $this->settle();
    }
}
