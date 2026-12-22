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

namespace MTGPocket\Game\Effects;

use MTGPocket\Game\GameObject;

/**
 * Drawing, discarding, milling, searching and looking at cards.
 *
 * Used by {@see \MTGPocket\Game\Game}; each method applies the effect types named above it.
 *
 * @since 0.8.0
 */
trait LibraryEffects
{
    /** `draw` */
    private function effectDraw(EffectContext $fx): void
    {
        if (isset($fx->effect['each'])) {
            foreach (array_filter($this->turnOrderSeats(), fn (int $seat) => $fx->effect['each'] === 'player' || in_array($seat, $fx->opponents, true)) as $seat) {
                $this->draw($seat, $fx->amount);
            }

            return;
        }
        if (isset($fx->effect['toController'])) {
            // `Return target creature to its owner's hand. Its controller draws a card.`
            $this->draw(str_starts_with((string) $fx->target, 'p:') ? (int) substr((string) $fx->target, 2) : $this->objects[(int) explode(':', (string) $fx->target)[1]]->controller, $fx->amount);

            return;
        }
        $this->draw($fx->target !== null ? (int) substr($fx->target, 2) : (isset($fx->effect['opponent']) ? $this->opponent($fx->controller) : $fx->controller), $fx->amount);
    }

    /** `draw_next_upkeep` */
    private function effectDrawNextUpkeep(EffectContext $fx): void
    {
        // Created only as this effect resolves, not when its spell or ability is put on the stack.
        $this->delayedDraws[] = [
            'createdTurn' => $this->turn,
            'source' => $fx->source->id,
            'incarnation' => $fx->source->incarnation,
            'controller' => $fx->controller,
            'label' => "{$fx->source->name()}'s delayed draw",
        ];
    }

    /** `explore` */
    private function effectExplore(EffectContext $fx): void
    {
        // A land goes to hand; otherwise a +1/+1 counter, and the card stays on top.
        $top = end($this->players[$fx->controller]->library);
        if ($top !== false && $this->objects[$top]->definition()->isLand()) {
            $this->moveTo($this->objects[$top], GameObject::HAND);
            $this->log("{$this->players[$fx->controller]->name} explores and puts {$this->objects[$top]->name()} into their hand.");
        } elseif ($fx->affected !== null) {
            $this->putCounters($fx->affected, '+1/+1', 1, $fx->controller);
            $this->log("{$fx->affected->name()} explores and gets a +1/+1 counter.");
        }
        // `Whenever a creature you control explores, …`
        foreach ($fx->affected !== null ? $this->permanents($fx->affected->controller) : [] as $permanent) {
            $this->trigger($permanent, 'creature_explores', $permanent->controller, null, $fx->affected->id);
        }
    }

    /** `reveal_hand` */
    private function effectRevealHand(EffectContext $fx): void
    {
        $victim = (int) substr((string) $fx->target, 2);
        $hand = $this->players[$victim]->hand;
        $this->log("{$this->players[$victim]->name} reveals ".($hand === [] ? 'an empty hand' : implode(', ', array_map(fn (int $id) => $this->objects[$id]->name(), $hand))).'.');
    }

    /** `discard` */
    private function effectDiscard(EffectContext $fx): void
    {
        if (($fx->effect['chooser'] ?? null) === 'you') {
            // "Target opponent reveals their hand. You choose a nonland card from it. That player discards that card."
            $victim = (int) substr((string) $fx->target, 2);
            $hand = $this->players[$victim]->hand;
            $this->log("{$this->players[$victim]->name} reveals ".($hand === [] ? 'an empty hand' : implode(', ', array_map(fn (int $id) => $this->objects[$id]->name(), $hand))).'.');
            $cards = array_values(array_filter($hand, fn (int $id) => $this->matchesFilter($this->objects[$id]->definition(), $fx->effect['filter'] ?? 'any')));
            if (count($cards) === 1) {
                ($fx->effect['exile'] ?? false) ? $this->exileFromHand($victim, $cards) : $this->discardCards($victim, $cards);
            } elseif ($cards !== []) {
                $this->pendingChoice = ['type' => 'discard', 'seat' => $fx->controller, 'from' => $victim, 'count' => 1, 'cards' => $cards, 'next' => []] + (($fx->effect['exile'] ?? false) ? ['exile' => true] : []);

                return;
            }

            return;
        }
        $seats = match ($fx->effect['each'] ?? null) {
            'opponent' => array_values($fx->opponents),
            'player' => array_keys($this->players),
            default => [$fx->target === null ? $fx->controller : (int) substr($fx->target, 2)],
        };
        // `Discard your hand.`, `Each player discards their hand.`
        if ($fx->effect['all'] ?? false) {
            foreach ($seats as $seat) {
                $this->discardCards($seat, $this->players[$seat]->hand);
            }

            return;
        }
        // `You may discard a card. If you do, draw a card.`
        if ($fx->effect['may'] ?? false) {
            if ($this->players[$fx->controller]->hand !== []) {
                $this->pendingChoice = ['type' => 'discard', 'seat' => $fx->controller, 'count' => 1, 'next' => [], 'may' => true, 'draw' => (int) ($fx->effect['draw'] ?? 0)];

                return;
            }

            return;
        }
        $choosing = [];
        foreach ($seats as $seat) {
            // With no more cards than they must discard, there is nothing to choose.
            if ($fx->amount <= 0) {
                continue;
            }
            if (count($this->players[$seat]->hand) <= $fx->amount) {
                $this->discardCards($seat, $this->players[$seat]->hand);
            } elseif ($fx->effect['random'] ?? false) {
                // `discards a card at random`: from the game's seed, so a replay discards the same card.
                $this->discardCards($seat, array_slice($this->random()->shuffleArray($this->players[$seat]->hand), 0, $fx->amount));
            } else {
                $choosing[] = $seat;
            }
        }
        if ($choosing !== []) {
            $this->pendingChoice = ['type' => 'discard', 'seat' => array_shift($choosing), 'count' => $fx->amount, 'next' => $choosing];

            return;
        }
    }

    /** `mill` */
    private function effectMill(EffectContext $fx): void
    {
        $seats = match ($fx->effect['each'] ?? null) {
            'opponent' => array_values($fx->opponents),
            'player' => array_keys($this->players),
            default => match (true) {
                isset($fx->effect['toController']) => [str_starts_with((string) $fx->target, 'p:') ? (int) substr((string) $fx->target, 2) : $this->objects[(int) explode(':', (string) $fx->target)[1]]->controller],
                default => [$fx->target === null ? $fx->controller : (int) substr($fx->target, 2)],
            },
        };
        foreach ($seats as $seat) {
            $this->mill($seat, $fx->amount);
        }
    }

    /** `search` */
    private function effectSearch(EffectContext $fx): void
    {
        // `Its controller may search …`: the owner of the card the spell just destroyed or exiled.
        $seat = ($fx->effect['theirs'] ?? false) ? $this->targetOwner($fx->target) : $fx->controller;
        if ($seat !== null) {
            $this->searchForLand($seat, $fx->effect['find'], $fx->effect['to'], $fx->effect['count'] ?? 1);
        }
    }

    /** `ingest` */
    private function effectIngest(EffectContext $fx): void
    {
        $opponent = $this->opponent($fx->controller);
        if (($top = end($this->players[$opponent]->library)) !== false) {
            $this->moveTo($this->objects[$top], GameObject::EXILE);
            $this->log("Ingest: {$this->players[$opponent]->name} exiles {$this->objects[$top]->name()} from the top of their library.");
        }
    }

    /** `land_from_hand` */
    private function effectLandFromHand(EffectContext $fx): void
    {
        $land = array_values(array_filter($this->players[$fx->controller]->hand, fn (int $id) => $this->objects[$id]->printed()->isLand()))[0] ?? null;
        if ($land !== null) {
            $this->putOntoBattlefield($this->objects[$land], $fx->controller, tapped: $fx->effect['tapped'] ?? false);
            $this->log("{$this->players[$fx->controller]->name} puts {$this->objects[$land]->name()} onto the battlefield from their hand.");
        }
    }

    /** `gy_shuffle` */
    private function effectGyShuffle(EffectContext $fx): void
    {
        // The best cards back: highest mana value nonlands first.
        $seat = ($fx->effect['target'] ?? null) === 'player' && $fx->target !== null ? (int) substr($fx->target, 2) : $fx->controller;
        $player = $this->players[$seat];
        $cards = $player->graveyard;
        usort($cards, fn (int $a, int $b) => [$this->objects[$a]->printed()->isLand(), $this->objects[$b]->definition()->cost->manaValue()] <=> [$this->objects[$b]->printed()->isLand(), $this->objects[$a]->definition()->cost->manaValue()]);
        foreach (array_slice($cards, 0, $fx->effect['amount'] ?? count($cards)) as $id) {
            $this->moveTo($this->objects[$id], GameObject::LIBRARY);
        }
        $this->shuffle($seat);
        $this->log("{$player->name} shuffles cards from their graveyard into their library.");
    }

    /** `bottom_draw` */
    private function effectBottomDraw(EffectContext $fx): void
    {
        // A spare land when it holds two or more, else nothing.
        $player = $this->players[$fx->controller];
        $lands = array_values(array_filter($player->hand, fn (int $id) => $this->objects[$id]->printed()->isLand()));
        if (($fx->effect['draw'] ?? false) && count($lands) >= 2) {
            $this->moveTo($this->objects[$lands[0]], GameObject::LIBRARY);
            $player->library = [$lands[0], ...array_values(array_diff($player->library, [$lands[0]]))];
            $this->log("{$player->name} puts a card from their hand on the bottom of their library.");
            $this->draw($fx->controller, 1);
        }
    }

    /** `connive` */
    private function effectConnive(EffectContext $fx): void
    {
        // `Up to one target creature you control connives.` with no target chosen: nothing.
        if (isset($fx->effect['target']) && $fx->affected === null) {
            return;
        }
        $this->draw($fx->controller, 1);
        $hand = $this->players[$fx->controller]->hand;
        $this->log("{$this->players[$fx->controller]->name} connives.");
        if (count($hand) === 1) {
            $this->connived($fx->affected, $hand);
            $this->discardCards($fx->controller, $hand);
        } elseif ($hand !== []) {
            $this->pendingChoice = ['type' => 'discard', 'seat' => $fx->controller, 'count' => 1, 'next' => []] + ($fx->affected === null ? [] : ['connive' => [$fx->affected->id, $fx->affected->incarnation]]);

            return;
        }
    }

    /** `scry`, `surveil` */
    private function effectScry(EffectContext $fx): void
    {
        $cards = array_reverse(array_slice($this->players[$fx->controller]->library, -$fx->amount));
        // `Whenever you scry, …`, `Whenever you surveil, …` (rule 701.22b: not for scry 0).
        foreach ($fx->amount > 0 && ! ($fx->effect['quiet'] ?? false) ? $this->permanents($fx->controller) : [] as $permanent) {
            $this->trigger($permanent, "you_{$fx->effect['type']}", $fx->controller);
        }
        if ($fx->amount > 0 && $cards !== []) {
            $this->pendingChoice = ['type' => $fx->effect['type'], 'seat' => $fx->controller, 'cards' => $cards];

            return;
        }
    }

    /** `impulse` */
    private function effectImpulse(EffectContext $fx): void
    {
        // Exiled from the top; playable until the end of this turn or the controller's next.
        $until = $this->turn;
        $window = $fx->effect['until'] === 'end_step' ? ($this->active === $fx->controller ? 'this' : 'next') : $fx->effect['until'];
        if ($window !== 'this') {
            for ($seat = $this->active, $until++; ($seat = $this->opponent($seat)) !== $fx->controller && $until < $this->turn + 8; $until++);
        }
        $exiled = [];
        for ($i = 0; $i < $fx->amount && ($top = array_pop($this->players[$fx->controller]->library)) !== null; $i++) {
            $this->players[$fx->controller]->library[] = $top;
            $this->moveTo($this->objects[$top], GameObject::EXILE);
            $this->objects[$top]->exiledBy = 'impulse';
            $this->objects[$top]->exiledOn = $until;
            $this->objects[$top]->playableFrom = $window === 'during_next' ? $until : 0;
            $exiled[] = $this->objects[$top]->name();
        }
        if ($exiled !== []) {
            $this->log("{$this->players[$fx->controller]->name} exiles ".implode(', ', $exiled).' and may play '.(count($exiled) === 1 ? 'it' : 'them').match ($window) {
                'this' => ' this turn.',
                'during_next' => ' during their next turn.',
                default => ' until the end of their next turn.',
            });
        }
    }

    /** `look` */
    private function effectLook(EffectContext $fx): void
    {
        $cards = array_reverse(array_slice($this->players[$fx->controller]->library, -$fx->amount));
        if ($fx->amount > 0 && $cards !== []) {
            $eligible = array_values(array_filter($cards, fn (int $id) => $this->matchesFilter($this->objects[$id]->printed(), $fx->effect['filter'])));
            $this->pendingChoice = [
                'type' => 'look',
                'seat' => $fx->controller,
                'cards' => $cards,
                'eligible' => $eligible,
                'take' => min((int) $fx->effect['take'], count($eligible)),
                'may' => (bool) $fx->effect['may'],
                'rest' => $fx->effect['rest'],
                'to' => $fx->effect['to'] ?? 'hand',
            ];

            return;
        }
    }

    /** `split_land_search` */
    private function effectSplitLandSearch(EffectContext $fx): void
    {
        // Two representatives of each name allow finding two identical basics
        // without filling the selector with every copy in the library.
        $eligible = $names = [];
        foreach (array_reverse($this->players[$fx->controller]->library) as $id) {
            $card = $this->objects[$id]->printed();
            if ($this->matchesFilter($card, 'basic_land') && ($names[$card->name] ?? 0) < 2) {
                $eligible[] = $id;
                $names[$card->name] = ($names[$card->name] ?? 0) + 1;
            }
        }
        if ($eligible === []) {
            $this->log("{$this->players[$fx->controller]->name} searches their library and finds nothing.");
            $this->shuffle($fx->controller);

            return;
        }
        $this->pendingChoice = ['type' => 'look', 'seat' => $fx->controller, 'cards' => $eligible, 'eligible' => $eligible, 'take' => min(2, count($eligible)), 'may' => true, 'rest' => 'library', 'to' => 'split'];
    }

    /** `tutor` */
    private function effectTutor(EffectContext $fx): void
    {
        // Keep enough copies of each name to fill this search without crowding out other names.
        $count = (int) ($fx->effect['count'] ?? 1);
        $eligible = $names = [];
        foreach (array_reverse($this->players[$fx->controller]->library) as $id) {
            $card = $this->objects[$id]->printed();
            if ($this->matchesFilter($card, $fx->effect['filter']) && ($names[$card->name] ?? 0) < $count) {
                $eligible[] = $id;
                $names[$card->name] = ($names[$card->name] ?? 0) + 1;
            }
        }
        if ($eligible === []) {
            $this->log("{$this->players[$fx->controller]->name} searches their library and finds nothing.");
            $this->shuffle($fx->controller);

            return;
        }
        $this->pendingChoice = ['type' => 'look', 'seat' => $fx->controller, 'cards' => $eligible, 'eligible' => $eligible, 'take' => min($count, count($eligible)), 'may' => $fx->effect['filter'] !== 'any', 'rest' => 'library', 'to' => $fx->effect['to'], 'reveal' => (bool) ($fx->effect['reveal'] ?? false)];
    }

    /** `exile_named` */
    private function effectExileNamed(EffectContext $fx): void
    {
        // Surgical Extraction, Crumble to Dust: every card with that card's name from its owner's graveyard, hand and library.
        $named = $fx->target === null ? null : ($this->objects[(int) (explode(':', $fx->target)[1] ?? 0)] ?? null);
        if ($named !== null) {
            $owner = $this->players[$named->owner];
            $found = array_values(array_filter([...$owner->graveyard, ...$owner->hand, ...$owner->library], fn (int $id) => $id !== $named->id && $this->objects[$id]->name() === $named->name()));
            foreach ($found as $id) {
                $this->moveTo($this->objects[$id], GameObject::EXILE);
            }
            $this->shuffle($named->owner);
            $this->log("{$this->players[$fx->controller]->name} exiles ".count($found)." card(s) named {$named->name()} from {$owner->name}'s graveyard, hand and library.");
        }
    }

    /** `steal_search` */
    private function effectStealSearch(EffectContext $fx): void
    {
        // Bribery: the opponent's best matching card, onto the battlefield under the caster's control.
        $seat = $this->targetOwner($fx->target);
        if ($seat !== null) {
            $found = array_values(array_filter($this->players[$seat]->library, fn (int $id) => $this->matchesFilter($this->objects[$id]->printed(), $fx->effect['filter'])));
            usort($found, fn (int $a, int $b) => $this->objects[$b]->printed()->cost->manaValue() <=> $this->objects[$a]->printed()->cost->manaValue());
            if ($found !== []) {
                $this->putOntoBattlefield($this->objects[$found[0]], $fx->controller);
                $this->log("{$this->players[$fx->controller]->name} puts {$this->objects[$found[0]]->name()} from {$this->players[$seat]->name}'s library onto the battlefield.");
            }
            $this->shuffle($seat);
        }
    }

    /** `name_exile` */
    private function effectNameExile(EffectContext $fx): void
    {
        // `Choose a card name. Search target opponent's graveyard, hand, and library for … cards with that name and exile them.`
        $seat = (int) substr((string) $fx->target, 2);
        $this->nameExile($seat, $fx->effect['filter'], (int) $fx->effect['amount'], $fx->source);
    }

    /** `shuffle` */
    private function effectShuffle(EffectContext $fx): void
    {
        // `Then shuffle.`, or `Then that player shuffles.` after an effect on a player or their permanent.
        $seat = ($fx->effect['that'] ?? false) ? ($this->targetOwner($fx->target) ?? $fx->controller) : $fx->controller;
        $this->shuffle($seat);
        $this->log("{$this->players[$seat]->name} shuffles their library.");
    }
}
