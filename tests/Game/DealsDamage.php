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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/** Damage from spells and in combat, for a {@see GameTestCase} with a game. */
trait DealsDamage
{
    /** Has a player cast a spell that costs nothing, and lets it resolve. */
    private function does(int $seat, string $text, array $targets = [], array $more = [], string $type = 'Instant'): int
    {
        $spell = $this->made($seat, $type, $text, $more + ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $spell, 0, $targets);
        $this->settle();

        return $spell;
    }

    /** Has a player's red spell deal damage to a target. */
    private function burn(int $seat, int $amount, string $target, array $more = []): void
    {
        $this->does($seat, "CARDNAME deals {$amount} damage to any target.", [$target], $more + ['colors' => ['R']]);
    }

    /** Attacks with creatures of the active player, blocked as given, through combat damage. */
    private function fight(array $attackers, array $blocks = []): void
    {
        foreach ($attackers as $id) {
            $this->game->objects[$id]->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $attackers);
        $this->settle();
        $this->passUntil(Step::DeclareBlockers);
        if ($blocks !== []) {
            $this->game->declareBlockers(1, $blocks);
        }
        $this->restore();
        $this->passUntil(Step::EndCombat);
    }

    private function hurt(int $id): int
    {
        return $this->game->objects[$id]->damage;
    }
}
