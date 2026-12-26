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
use MTGPocket\Game\Selector;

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
                $this->draw($seat, $fx->amount, $fx->effect['beyond'] ?? []);
            }

            return;
        }
        if (isset($fx->effect['toController'])) {
            // `Return target creature to its owner's hand. Its controller draws a card.`
            $this->draw(str_starts_with((string) $fx->target, 'p:') ? (int) substr((string) $fx->target, 2) : $this->objects[(int) explode(':', (string) $fx->target)[1]]->controller, $fx->amount, $fx->effect['beyond'] ?? []);

            return;
        }
        $this->draw($fx->target !== null ? (int) substr($fx->target, 2) : (isset($fx->effect['opponent']) ? $this->opponent($fx->controller) : $fx->controller), $fx->amount, $fx->effect['beyond'] ?? []);
        if (($fx->effect['shows'] ?? false) && $this->lastDrawn !== []) {
            $this->log("{$this->players[$fx->controller]->name} reveals ".implode(', ', array_map(fn (int $id) => $this->objects[$id]->name(), $this->lastDrawn)).'.');
        }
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

    /** `explore` (rule 701.44), as often as `amount` says. */
    private function effectExplore(EffectContext $fx): void
    {
        $times = isset($fx->effect['amount']) ? $fx->amount : 1;
        if ($times < 1) {
            return;
        }
        if ($times > 1) {
            array_unshift($this->nextSteps, [['amount' => $times - 1] + array_diff_key($fx->effect, ['xIs' => true]), $fx->target]);
        }
        $seat = $fx->affected->controller ?? $fx->controller;
        // `If a creature you control would explore, instead you scry 1, then that creature explores.`: once for each that says so.
        if (! ($fx->effect['scried'] ?? false) && ($scries = count(array_filter($this->standing('scries first'), fn (array $rule) => $rule[0]->controller === $seat))) > 0) {
            array_unshift($this->nextSteps, ...array_fill(0, $scries, [['type' => 'scry', 'amount' => 1], null]), ...[[['scried' => true] + array_diff_key($fx->effect, ['amount' => true, 'xIs' => true]), $fx->target]]);

            return;
        }
        $top = end($this->players[$seat]->library);
        $land = $top !== false && $this->objects[$top]->definition()->isLand();
        // A land goes to hand; otherwise a +1/+1 counter, and its controller may put the card into their graveyard.
        if ($land) {
            $this->moveTo($this->objects[$top], GameObject::HAND);
            $this->log("{$this->players[$seat]->name} explores and puts {$this->objects[$top]->name()} into their hand.");
        } elseif ($fx->affected?->zone === GameObject::BATTLEFIELD) {
            $this->putCounters($fx->affected, '+1/+1', 1, $seat);
            $this->log("{$fx->affected->name()} explores and gets a +1/+1 counter.");
        }
        // `Whenever a creature you control explores, …`, `… explores a land card, …`
        foreach ($fx->affected !== null ? $this->watchers($seat) : [] as $permanent) {
            foreach (['creature_explores', ...$top === false ? [] : [$land ? 'creature_explores_land' : 'creature_explores_nonland']] as $event) {
                $this->trigger($permanent, $event, $permanent->controller, null, $fx->affected->id);
            }
        }
        if ($top !== false && ! $land) {
            $this->pendingChoice = ['type' => 'surveil', 'seat' => $seat, 'cards' => [$top], 'explores' => $fx->affected?->name() ?? $fx->source->name()];
        }
    }

    /** `reveal_hand` */
    private function effectRevealHand(EffectContext $fx): void
    {
        $victim = isset($fx->effect['you']) ? $fx->controller : (int) substr((string) $fx->target, 2);
        $hand = $this->players[$victim]->hand;
        $this->log("{$this->players[$victim]->name} reveals ".($hand === [] ? 'an empty hand' : implode(', ', array_map(fn (int $id) => $this->objects[$id]->name(), $hand))).'.');
    }

    /** `reveal_random`: cards at random from a hand. */
    private function effectRevealRandom(EffectContext $fx): void
    {
        $seats = match (true) {
            isset($fx->effect['target']) || ($fx->effect['sameTarget'] ?? false) => [$this->targetOwner($fx->target)],
            isset($fx->effect['each']) => $fx->effect['each'] === 'player' ? $this->turnOrderSeats() : $fx->opponents,
            default => [$fx->effect['player'] ?? $fx->controller],
        };
        foreach (array_filter($seats, is_int(...)) as $seat) {
            $cards = array_slice($this->random()->shuffleArray($this->players[$seat]->hand), 0, max(0, $fx->amount));
            foreach ($cards as $id) {
                $this->happens('revealed', $seat, $this->objects[$id]);
            }
            $this->log("{$this->players[$seat]->name} reveals ".($cards === [] ? 'nothing' : implode(', ', array_map(fn (int $id) => $this->objects[$id]->name(), $cards))).' at random.');
        }
    }

    /** `discard` */
    private function effectDiscard(EffectContext $fx): void
    {
        if (($fx->effect['chooser'] ?? null) === 'you') {
            // On the stack of a game that was saved before HandText read these.
            $act = ['slots' => [['filter' => $fx->effect['filter'] ?? 'any', 'count' => 1]], 'to' => ($fx->effect['exile'] ?? false) ? 'exile' : 'discard'] + (($fx->effect['may'] ?? false) ? ['may' => true] : []);
            array_unshift($this->nextSteps, [['type' => 'top', 'how' => 'hand', 'count' => 1, 'whose' => 'target', 'acts' => [$act]], $fx->target]);

            return;
        }
        $exile = $fx->effect['exile'] ?? false;
        $seats = match ($fx->effect['each'] ?? null) {
            'opponent' => array_values($fx->opponents),
            'player' => array_keys($this->players),
            default => [$fx->target === null ? $fx->controller : (int) substr($fx->target, 2)],
        };
        $seats = array_values(array_filter($seats, fn (int $seat) => $exile || ! $this->isSpared('discard', $seat, $fx->controller)));
        if ($fx->effect['drawn'] ?? false) {
            $this->discardCards($fx->controller, array_values(array_intersect(array_map(fn (GameObject $o) => $o->id, $this->done('drew', '{any}', $fx->controller)), $this->players[$fx->controller]->hand)));

            return;
        }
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
        // `Discard any number of cards`: each says how many.
        if ($fx->effect['upTo'] ?? false) {
            $seats = array_values(array_filter($seats, fn (int $seat) => $this->players[$seat]->hand !== []));
            if ($seats !== [] && $fx->amount > 0) {
                $this->pendingChoice = ['type' => 'discard', 'seat' => array_shift($seats), 'count' => $fx->amount, 'next' => $seats, 'may' => true, 'upTo' => true];
            }

            return;
        }
        $choosing = [];
        foreach ($seats as $seat) {
            // With no more cards than they must discard, there is nothing to choose.
            if ($fx->amount <= 0) {
                continue;
            }
            if ($this->players[$seat]->hand === []) {
                $this->happens('unable', $seat, $fx->source);
            }
            if (count($this->players[$seat]->hand) <= $fx->amount) {
                $exile ? $this->exileFromHand($seat, $this->players[$seat]->hand) : $this->discardCards($seat, $this->players[$seat]->hand);
            } elseif ($fx->effect['random'] ?? false) {
                // `discards a card at random`: from the game's seed, so a replay discards the same card.
                $this->discardCards($seat, array_slice($this->random()->shuffleArray($this->players[$seat]->hand), 0, $fx->amount));
            } else {
                $choosing[] = $seat;
            }
        }
        if ($choosing !== []) {
            $this->pendingChoice = ['type' => 'discard', 'seat' => array_shift($choosing), 'count' => $fx->amount, 'next' => $choosing] + ($exile ? ['exile' => true] : []);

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
        $milled = [];
        foreach ($seats as $seat) {
            $this->mill($seat, $fx->amount);
            array_push($milled, ...$this->lastMilled);
        }
        $this->lastMilled = $milled;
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

    /** `gy_shuffle` */
    private function effectGyShuffle(EffectContext $fx): void
    {
        if (($fx->effect['amount'] ?? null) === null) {
            $seats = match ($fx->effect['each'] ?? null) {
                'player' => $this->turnOrderSeats(),
                'opponent' => array_values($fx->opponents),
                default => [($fx->effect['owner'] ?? false) ? $fx->source->owner : ($fx->target === null || ! str_starts_with($fx->target, 'p:') ? $fx->controller : (int) substr($fx->target, 2))],
            };
            $from = $fx->effect['from'] ?? (($fx->effect['hand'] ?? false) ? ['hand', 'graveyard'] : ['graveyard']);
            $kind = $fx->effect['kind'] ?? null;
            foreach ($seats as $seat) {
                if ($fx->effect['under'] ?? false) {
                    // In a random order, and the rest of the library stays as it is.
                    foreach ($this->random()->shuffleArray($this->players[$seat]->graveyard) as $id) {
                        $this->moveTo($this->objects[$id], GameObject::LIBRARY);
                        $this->toTheBottom($id);
                    }
                    $this->log("{$this->players[$seat]->name} puts their graveyard on the bottom of their library.");

                    continue;
                }
                $objects = array_merge([], ...array_map(fn (string $zone) => match ($zone) {
                    'battlefield' => array_values(array_filter($this->permanents(), fn (GameObject $o) => $o->owner === $seat)),
                    default => array_map(fn (int $id) => $this->objects[$id], $this->players[$seat]->{$zone}),
                }, $from));
                $this->shuffleIn($kind === null ? $objects : array_filter($objects, fn (GameObject $o) => $this->objectFits($o, $kind, null, $fx->source)), $seat);
                $what = $kind === null ? implode(' and ', str_replace('battlefield', 'permanents', $from)) : 'cards from graveyard';
                $this->log("{$this->players[$seat]->name} shuffles their ".($from === [] ? 'library.' : "{$what} into their library."));
            }

            return;
        }
        // Memory's Journey: the best cards back, highest mana value nonlands first.
        $seat = (in_array($fx->effect['target'] ?? null, ['player', 'opponent'], true) || isset($fx->effect['player'])) && $fx->target !== null ? (int) substr($fx->target, 2) : $fx->controller;
        $player = $this->players[$seat];
        $cards = $player->graveyard;
        usort($cards, fn (int $a, int $b) => [$this->objects[$a]->printed()->isLand(), $this->objects[$b]->definition()->cost->manaValue()] <=> [$this->objects[$b]->printed()->isLand(), $this->objects[$a]->definition()->cost->manaValue()]);
        foreach (array_slice($cards, 0, $fx->effect['amount']) as $id) {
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
        // Leader, Super-Genius: `… instead you draw a card, then that creature connives.`, once for each that says so.
        $seat = $fx->affected->controller ?? $fx->controller;
        if (! ($fx->effect['drawn'] ?? false) && ($more = count(array_filter($this->standing('connives after a draw'), fn (array $rule) => $rule[0]->controller === $seat))) > 0) {
            array_unshift($this->nextSteps, [['type' => 'draw', 'amount' => $more], null], [['drawn' => true] + $fx->effect, $fx->target]);

            return;
        }
        // `connives X`: as many cards (rule 701.50d).
        $n = isset($fx->effect['amount']) ? $fx->amount : 1;
        if ($n < 1) {
            return;
        }
        $this->draw($fx->controller, $n);
        $hand = $this->players[$fx->controller]->hand;
        $this->log("{$this->players[$fx->controller]->name} connives.");
        if (count($hand) <= $n) {
            $this->connived($fx->affected, $hand);
            $this->discardCards($fx->controller, $hand);
        } elseif ($hand !== []) {
            $this->pendingChoice = ['type' => 'discard', 'seat' => $fx->controller, 'count' => $n, 'next' => []] + ($fx->affected === null ? [] : ['connive' => [$fx->affected->id, $fx->affected->incarnation]]);

            return;
        }
    }

    /** `scry`, `surveil` */
    private function effectScry(EffectContext $fx): void
    {
        $wider = $fx->effect['type'] === 'surveil' && $fx->amount > 0 ? 2 * count(array_filter($this->permanents($fx->controller), fn (GameObject $o) => $this->hasKeyword($o, 'surveils two more'))) : 0;
        $cards = array_reverse(array_slice($this->players[$fx->controller]->library, -$fx->amount - $wider));
        // `for each card looked at while scrying this way`
        $this->eventAmount = count($cards);
        // `Whenever you scry, …`, `Whenever you surveil, …` (rule 701.22b: not for scry 0).
        foreach ($fx->amount > 0 && ! ($fx->effect['quiet'] ?? false) ? $this->watchers($fx->controller) : [] as $permanent) {
            $this->trigger($permanent, "you_{$fx->effect['type']}", $fx->controller);
        }
        if ($fx->amount > 0) {
            $this->happened[] = [$fx->effect['type'] === 'scry' ? 'scried' : 'surveilled', $fx->controller, $fx->amount, ''];
        }
        if ($fx->amount > 0 && $cards !== []) {
            $this->pendingChoice = ['type' => $fx->effect['type'], 'seat' => $fx->controller, 'cards' => $cards];

            return;
        }
    }

    /** `split_land_search` */
    private function effectSplitLandSearch(EffectContext $fx): void
    {
        // Two representatives of each name allow finding two identical basics
        // without filling the selector with every copy in the library.
        $eligible = $names = [];
        foreach (array_reverse($this->searchable($fx->controller, $fx->controller)) as $id) {
            $card = $this->objects[$id]->printed();
            if ($this->matchesFilter($card, 'basic_land') && ($names[$card->name] ?? 0) < 2) {
                $eligible[] = $id;
                $names[$card->name] = ($names[$card->name] ?? 0) + 1;
            }
        }
        if ($eligible === []) {
            $this->log("{$this->players[$fx->controller]->name} searches their library and finds nothing.");
            $this->searched($fx->controller, $fx->controller);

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
        foreach (array_reverse($this->searchable($fx->controller, $fx->controller)) as $id) {
            $card = $this->objects[$id]->printed();
            if ($this->matchesFilter($card, $fx->effect['filter']) && ($names[$card->name] ?? 0) < $count) {
                $eligible[] = $id;
                $names[$card->name] = ($names[$card->name] ?? 0) + 1;
            }
        }
        if ($eligible === []) {
            $this->log("{$this->players[$fx->controller]->name} searches their library and finds nothing.");
            $this->searched($fx->controller, $fx->controller);

            return;
        }
        $this->pendingChoice = ['type' => 'look', 'seat' => $fx->controller, 'cards' => $eligible, 'eligible' => $eligible, 'take' => min($count, count($eligible)), 'may' => $fx->effect['filter'] !== 'any', 'rest' => 'library', 'to' => $fx->effect['to'], 'reveal' => (bool) ($fx->effect['reveal'] ?? false)];
    }

    /** `named_cards`: every card with a name in a player's hand, and perhaps their graveyard and library, is exiled or discarded; see {@see NameText::namedCards()}. */
    private function effectNamedCards(EffectContext $fx): void
    {
        if ($fx->target === null) {
            return;
        }
        // As games saved before 0.8.0 have it: `exile_named` for a target's name, `name_exile` for a chosen one.
        $effect = $fx->effect + ['do' => 'exile', 'from' => ['graveyard', 'hand', 'library'], 'owner' => true, 'chosen' => $fx->effect['type'] === 'name_exile', 'count' => $fx->effect['amount'] ?? null];
        // A countered spell is what the step before moved.
        $about = isset($effect['target']) ? null : ($this->objects[str_starts_with($fx->target, 'o:') ? (int) explode(':', $fx->target)[1] : ($this->handledLast()[0] ?? -1)] ?? null);
        $seat = match (true) {
            str_starts_with($fx->target, 'p:') => (int) substr($fx->target, 2),
            $about === null => null,
            $effect['owner'] => $about->owner,
            default => $this->statistic('seat', str_starts_with($fx->target, 'o:') ? $fx->target : "o:{$about->id}"),
        };
        $name = $effect['chosen'] && $fx->source->chosen !== null ? $fx->source->chosen : $about?->name();
        if ($seat === null || $name === null) {
            return;
        }
        $player = $this->players[$seat];
        $numbers = array_map(Selector::nameNumber(...), Selector::namesOf($name));
        $zones = ['graveyard' => $player->graveyard, 'hand' => $player->hand, 'library' => $player->library];
        $found = array_values(array_filter(
            array_merge(...array_map(fn (string $zone) => $zones[$zone], $effect['from'])),
            fn (int $id) => $id !== $about?->id && array_intersect(array_map(Selector::nameNumber(...), Selector::namesOf($this->objects[$id]->printed()->name)), $numbers) !== []
        ));
        $found = array_slice($found, 0, $effect['count']);
        $inHand = count(array_intersect($found, $player->hand));
        if ($effect['from'] !== ['graveyard', 'hand', 'library']) {
            $this->log("{$player->name} reveals their hand: ".(implode(', ', array_map(fn (int $id) => $this->objects[$id]->name(), $player->hand)) ?: 'no cards').'.');
        }
        if ($effect['do'] === 'discard') {
            $this->discardCards($seat, $found);

            return;
        }
        foreach ($found as $id) {
            $this->moveTo($this->objects[$id], GameObject::EXILE);
        }
        $this->log("{$fx->source->name()} exiles ".count($found).' card'.(count($found) === 1 ? '' : 's')." named {$name} from {$player->name}'s ".implode(', ', $effect['from']).'.');
        if (in_array('library', $effect['from'], true)) {
            $this->shuffle($seat);
        }
        if (($effect['draws'] ?? false) && $inHand > 0) {
            $this->draw($seat, $inHand);
        }
        // Necromentia: `… creates a 2/2 black Zombie creature token for each card exiled from their hand this way.`
        if (isset($effect['makes']) && $inHand > 0) {
            $this->applyEffect(['type' => 'token', 'amount' => $inHand, 'token' => $effect['makes']], $fx->source, null, $seat, 0, null, $fx->sourceIncarnation);
        }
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
