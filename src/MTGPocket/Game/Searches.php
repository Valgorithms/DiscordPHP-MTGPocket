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

namespace MTGPocket\Game;

use MTGPocket\Game\Effects\EffectContext;

/**
 * The searches of {@see Game}, as {@see SearchText} reads them: each player
 * who searches chooses from what they may find with {@see Game::take()}, and
 * the cards then go where the effect says.
 *
 * @since 0.8.0
 */
trait Searches
{
    /** Where `look` asks a player to put what they find, for the prompt; see {@see SearchText} and {@see TopText}. */
    public const array FOUND_GOES = [
        'hand' => 'into your hand', 'top' => 'on top of your library', 'battlefield' => 'onto the battlefield', 'tapped' => 'onto the battlefield tapped',
        'graveyard' => 'into the graveyard', 'exile' => 'into exile', 'one of each' => 'onto the battlefield tapped and into your hand', 'either' => 'into your hand or graveyard',
        'bottom' => 'on the bottom of your library', 'stay' => 'aside', 'aside' => 'aside', 'pile' => 'into the first pile', 'face up' => 'into the face-up pile',
        'discard' => 'into the graveyard, discarded', 'shuffled' => 'into your library, shuffled',
    ];

    /**
     * Whether a search may find these cards together: no more of each kind
     * than it asks for, and nothing that they may not share or exceed.
     *
     * @param int[] $ids Of the cards of the pending choice.
     *
     * @return bool
     */
    public function mayTake(array $ids): bool
    {
        $choice = $this->pendingChoice;
        if (($choice['type'] ?? null) !== 'look' || count($ids) > $choice['take'] || array_diff($ids, $choice['eligible']) !== []) {
            return false;
        }
        $search = $choice['search'] ?? array_intersect_key($choice['top']['acts'][0] ?? [], ['slots' => true, 'different' => true, 'total' => true]);
        if (! isset($search['slots']) || isset($search['first'])) {
            return true;
        }
        $different = $search['different'] ?? false;
        $each = array_map(fn (int $id) => match ($different) {
            'mana value' => $this->objects[$id]->printed()->cost->manaValue(),
            'power' => $this->objects[$id]->printed()->power,
            default => $this->objects[$id]->printed()->name,
        }, $ids);
        if ($different !== false && count(array_unique($each)) < count($each)) {
            return false;
        }
        if (isset($search['total']) && array_sum(array_map(fn (int $id) => $this->objects[$id]->printed()->cost->manaValue(), $ids)) > $search['total']) {
            return false;
        }

        return count($search['slots']) < 2 || $this->fillsSlots(array_values($ids), $search['slots']);
    }

    /** Whether a search for `exactly two cards`, or an act about all of some cards or none, would end with some, but not as many. */
    public function findsTooFew(array $ids): bool
    {
        return $ids !== [] && count($ids) < ($this->pendingChoice['search']['exactly'] ?? (($this->pendingChoice['top']['acts'][0]['whole'] ?? false) ? $this->pendingChoice['take'] : 0));
    }

    /** How many of `a creature card and a land card` there are at once among some cards. */
    private function slotsFilled(array $ids, array $slots): int
    {
        $fills = [];
        $place = function (int $slot, array &$tried) use (&$place, &$fills, $ids, $slots): bool {
            foreach ($ids as $id) {
                if (! in_array($id, $tried, true) && $this->fitsSearch($this->objects[$id], $slots[$slot])) {
                    $tried[] = $id;
                    // Whatever this card was for may be another one.
                    if (! isset($fills[$id]) || $place($fills[$id], $tried)) {
                        $fills[$id] = $slot;

                        return true;
                    }
                }
            }

            return false;
        };
        foreach (array_keys($slots) as $slot) {
            $tried = [];
            $place($slot, $tried);
        }

        return count($fills);
    }

    /** Whether each card can be a different one of `an Aura card and an Equipment card`. */
    private function fillsSlots(array $ids, array $slots): bool
    {
        if (($id = array_pop($ids)) === null) {
            return true;
        }
        foreach ($slots as $i => $slot) {
            if ($this->fitsSearch($this->objects[$id], $slot) && $this->fillsSlots($ids, array_diff_key($slots, [$i => true]))) {
                return true;
            }
        }

        return false;
    }

    private function fitsSearch(GameObject $card, array $slot): bool
    {
        return (! isset($slot['names']) || in_array($card->printed()->name, $slot['names'], true))
            // `a nonland card from it or a card from their graveyard`: what fits depends on where it is.
            && (! isset($slot['in']) || isset($slot['in'][$card->zone]) && $this->matchesFilter($card->printed(), $slot['in'][$card->zone]))
            // `a card you put into your graveyard this way`: one of those; see SearchText::searchedKind().
            && (preg_match('/^one_is_([\d+]+)/', $slot['filter'], $m) === 1 ? in_array((string) $card->id, explode('+', $m[1]), true) : $this->matchesFilter($card->printed(), $slot['filter']) || isset($slot['or']) && $this->matchesFilter($card->printed(), $slot['or']));
    }

    /**
     * The cards of a library that a player gets to look through.
     *
     * @param int      $seat   Who searches.
     * @param int      $owner  Whose library it is.
     * @param int|null $causes Who controls what lets them.
     *
     * @return int[] In the order of the library.
     */
    private function searchable(int $seat, int $owner, ?int $causes = null): array
    {
        $library = $this->players[$owner]->library;
        foreach ($this->rulers() as $permanent) {
            if ($this->hasKeyword($permanent, "players can't search libraries")
                && in_array(['ignored_search_ban', $seat, $permanent->id, ''], $this->happened, true)) {
                continue;
            }
            if ($this->hasKeyword($permanent, "players can't search libraries")
                || ($causes ?? $seat) === $seat && $permanent->controller !== $seat && $this->hasKeyword($permanent, "opponents can't make themselves search")) {
                $this->log("{$this->players[$seat]->name} can't search libraries because of {$permanent->name()}.");

                return [];
            }
            if ($permanent->controller !== $seat && $this->hasKeyword($permanent, 'opponents search only the top four')) {
                $library = array_slice($library, -4);
            }
        }

        return $library;
    }

    /** Shuffles a library after someone has searched it, and tells of that. */
    private function searched(int $seat, int $owner): void
    {
        $this->shuffle($owner);
        if ($seat === $owner) {
            $this->happened[] = ['searched', $seat, 1, ''];
            $this->tell('did:searched', $seat);
        }
    }

    /** `find`: the next player who searches chooses, and the others after them. */
    private function effectFind(EffectContext $fx): void
    {
        $effect = $fx->effect;
        $seats = $effect['seats'] ?? match ($effect['who'] ?? null) {
            'target' => [$this->targetOwner($fx->target)],
            'opponent' => array_values(array_filter($this->turnOrderSeats(), fn (int $seat) => in_array($seat, $fx->opponents, true))),
            'player' => $this->turnOrderSeats(),
            default => [$fx->controller],
        };
        $seat = array_shift($seats);
        $owner = match ($effect['whose'] ?? null) {
            'target' => $this->targetOwner($fx->target),
            'opponent' => array_values($fx->opponents)[0] ?? null,
            default => $seat,
        };
        if ($seat === null || $owner === null) {
            return;
        }
        if ($seats !== []) {
            $this->nextSteps[] = [['seats' => $seats] + $effect, $fx->target];
        }
        $most = 0;
        foreach ($effect['slots'] as $i => $slot) {
            foreach (array_intersect_key($slot, ['filter' => true, 'or' => true]) as $key => $filter) {
                $slot[$key] = str_replace('named:CARDNAME', "named:{$fx->source->printed()->name}", $this->countedOut($filter, $fx->source, $fx->controller, $fx->x, $fx->sourceIncarnation));
            }
            if (isset($slot['same'])) {
                $slot['names'] = $this->namesLike($slot['same'], $fx);
            }
            $slot['count'] = $slot['count'] === 'X' ? $fx->x : $slot['count'];
            $most += $slot['count'] === 'any' ? 999 : max(0, (int) $slot['count']);
            $effect['slots'][$i] = $slot;
        }
        [$host, $cursed] = [$this->foundHost($effect, $fx), $this->cursedPlayer($effect, $fx)];
        $waiting = array_column($this->pendingEntries, 'object');
        [$cards, $copies] = [[], []];
        $zones = [...(($effect['library'] ?? true) ? ['library'] : []), ...($effect['from'] ?? [])];
        foreach ($zones as $zone) {
            foreach (array_reverse($zone === 'library' ? $this->searchable($seat, $owner, $fx->controller) : $this->searchedIn($owner, $zone)) as $id) {
                $card = $this->objects[$id];
                // No more copies of a name than can be taken, so that they don't crowd out other names.
                if (in_array($id, $waiting, true) || ($copies[$zone][$card->printed()->name] ?? 0) >= (($effect['different'] ?? false) ? 1 : $most)
                    || array_filter($effect['slots'], fn (array $slot) => $this->fitsSearch($card, $slot)) === []
                    // An Aura that can't be attached there would stay where it is (rule 303.4i).
                    || ($effect['attached'] ?? false) && $card->printed()->isAura() && ($cursed !== null ? ! $this->mayCurse($card->printed(), $cursed, $seat)
                        : $host === null || ! in_array($host->id, $this->mayEnchant($card->printed(), $seat), true))) {
                    continue;
                }
                $copies[$zone][$card->printed()->name] = ($copies[$zone][$card->printed()->name] ?? 0) + 1;
                $cards[] = $id;
            }
        }
        if ($cards === [] || $most === 0) {
            if (in_array('library', $zones, true)) {
                $this->log("{$this->players[$seat]->name} searches ".($seat === $owner ? 'their library' : "{$this->players[$owner]->name}'s library").' and finds nothing.');
                $this->searched($seat, $owner);
            }
            array_unshift($this->nextSteps, ...$this->stepsFor($effect['else'] ?? [], null));

            return;
        }
        // By name: the order they are in is not for the player to know.
        usort($cards, fn (int $a, int $b) => [$this->objects[$a]->printed()->name, $a] <=> [$this->objects[$b]->printed()->name, $b]);
        $this->askToFind($seat, $cards, min($most, count($cards)), ! ($effect['least'] ?? false), match (true) {
            $effect['to'] === 'split' => 'one of each',
            $effect['to'] === 'battlefield' && ($effect['tapped'] ?? false) => 'tapped',
            default => $effect['to'],
        }, ['by' => $seat, 'of' => $owner] + $effect, $fx->target);
    }

    /** Asks which cards are found, or which of those found go where; {@see found()} takes the answer. */
    private function askToFind(int $seat, array $cards, int $take, bool $may, string $to, array $search, ?string $aim): void
    {
        $this->pendingChoice = ['type' => 'look', 'seat' => $seat, 'cards' => $cards, 'eligible' => $cards, 'take' => $take, 'may' => $may, 'rest' => 'library', 'to' => $to,
            'reveal' => (bool) ($search['reveal'] ?? false), 'search' => $search, 'aim' => $aim];
    }

    /**
     * The names `with the same name as …` asks for.
     *
     * @return string[]
     */
    private function namesLike(string $what, EffectContext $fx): array
    {
        $ids = match ($what) {
            'graveyard' => $this->players[$fx->controller]->graveyard,
            // `Reveal a card from your hand. Search your library for a card with the same name as that card.`
            'revealed' => array_map(fn (GameObject $o) => $o->id, $this->done('revealed', '{any}', $fx->controller)),
            'creature' => array_map(fn (GameObject $o) => $o->id, array_filter($this->permanents($fx->controller), fn (GameObject $o) => $this->isCreature($o) && $o->id !== $fx->source->id)),
            default => str_starts_with((string) $fx->target, 'o:') ? [(int) explode(':', (string) $fx->target)[1]] : [],
        };

        return array_values(array_unique(array_map(fn (int $id) => $this->objects[$id]->name(), $ids)));
    }

    /** Which player the Curse found will be attached to, if it is a player. */
    private function cursedPlayer(array $effect, EffectContext $fx): ?int
    {
        return match (true) {
            ! ($effect['attached'] ?? false) => null,
            $effect['wearer'] ?? false => $fx->source->enchantedPlayer,
            str_starts_with((string) $fx->target, 'p:') => (int) substr((string) $fx->target, 2),
            default => null,
        };
    }

    /** Whether a card can enchant a player. */
    private function mayCurse(CardDefinition $card, int $player, int $controller): bool
    {
        return in_array($enchants = $card->aura['enchant'] ?? null, ['player', 'opponent'], true) && ($enchants === 'player' || $player !== $controller);
    }

    /** What the card found will be attached to. */
    private function foundHost(array $effect, EffectContext $fx): ?GameObject
    {
        $host = ! ($effect['attached'] ?? false) ? null : (isset($effect['target']) || ($effect['sameTarget'] ?? false) ? $fx->affected : $fx->self);

        return $host?->zone === GameObject::BATTLEFIELD ? $host : null;
    }

    /**
     * Answers a pending search: goes on resolving with what was found.
     *
     * @param array $choice
     * @param int[] $ids
     */
    private function takeFound(array $choice, array $ids): void
    {
        if (! $this->mayTake($ids)) {
            throw new GameException('Those cards can\'t be found together.');
        }
        if ($this->findsTooFew($ids)) {
            throw new GameException("Choose {$choice['search']['exactly']} of the cards, or none.");
        }
        $resume = $choice['resume'];
        $this->followed = $resume['followed'];
        $this->pendingChoice = null;
        $found = isset($choice['search']['first']) ? ['ids' => $choice['search']['first'], 'picked' => $ids] : ['ids' => $ids];
        array_unshift($resume['steps'], [['type' => 'found'] + $found + array_diff_key($choice['search'], ['first' => true]), $choice['aim']]);
        $this->runSteps($resume['item'], $resume['steps'], $resume['self']);
        $this->settle();
    }

    /** `found`: puts what a player found where it goes, and shuffles. */
    private function effectFound(EffectContext $fx): void
    {
        $effect = $fx->effect;
        [$ids, $seat, $owner] = [$effect['ids'], $effect['by'], $effect['of']];
        // Which of the two enters, or whether the one goes to hand; `put two onto the battlefield tapped and the other into your hand`.
        $entering = $effect['entering'] ?? 1;
        if (! isset($effect['picked']) && ($effect['to'] === 'split' && count($ids) > $entering || $effect['to'] === 'either' && $ids !== [])) {
            $this->askToFind($seat, $ids, $entering, $effect['to'] === 'either', $effect['to'] === 'either' ? (($effect['enters'] ?? false) ? 'battlefield' : 'hand') : 'tapped', ['type' => 'find', 'first' => $ids] + array_diff_key($effect, ['ids' => true]), $fx->target);

            return;
        }
        [$host, $cursed] = [$this->foundHost($effect, $fx), $this->cursedPlayer($effect, $fx)];
        $goes = [];
        foreach ($ids as $i => $id) {
            $card = $this->objects[$id];
            $picked = in_array($id, $effect['picked'] ?? [], true);
            [$to, $tapped] = match (true) {
                isset($effect['when']) && $this->matchesFilter($card->printed(), $effect['when']['filter']) => [$effect['when']['to'], $effect['when']['tapped'] ?? false],
                $effect['to'] === 'split' => $picked || count($ids) <= $entering ? ['battlefield', true] : ['hand', false],
                $effect['to'] === 'either' && ($effect['enters'] ?? false) => [$picked ? 'battlefield' : 'hand', false],
                $effect['to'] === 'either' => [$picked ? 'hand' : 'graveyard', false],
                default => [$effect['to'], $effect['tapped'] ?? false],
            };
            if ($to === 'battlefield') {
                $this->putOntoBattlefield($card, $effect['gives'] ?? false ? $this->targetOwner($fx->target) ?? $seat : $seat, tapped: $tapped, entryState: ($host === null ? [] : ['attachedTo' => $host->id]) + ($cursed === null ? [] : ['enchantedPlayer' => $cursed]) + $this->arrival(['attached' => false] + $effect, $fx));
            } elseif ($to === 'aside') {
                // `… and reveal them. An opponent chooses two of those cards.`: it stays where it is until then.
                $this->happens('found', $card->owner, $card);
            } elseif ($to === 'shuffled') {
                $this->shuffleIn([$card]);
            } elseif ($to === 'top') {
                if ($card->zone !== GameObject::LIBRARY) {
                    $this->moveTo($card, GameObject::LIBRARY);
                }
            } else {
                $this->moveTo($card, ['hand' => GameObject::HAND, 'graveyard' => GameObject::GRAVEYARD, 'exile' => GameObject::EXILE][$to]);
                $card->exiledBy = $to === 'exile' && ($effect['down'] ?? false) ? 'face down' : $card->exiledBy;
            }
            $goes[$to.($tapped ? ' tapped' : '')][] = $card->printed()->name;
        }
        $player = $this->players[$seat];
        $library = $effect['library'] ?? true;
        $searches = "{$player->name} searches ".($library ? ($seat === $owner ? 'their library' : "{$this->players[$owner]->name}'s library") : 'outside the game');
        if ($goes === []) {
            $this->log("{$searches} and takes nothing.");
        }
        foreach ($goes as $to => $names) {
            $where = ['aside' => 'aside', 'hand' => 'into their hand', 'top' => 'on top of '.($library ? 'it' : 'their library'), 'shuffled' => 'into their library', 'graveyard' => 'into the graveyard', 'exile' => 'into exile', 'battlefield' => 'onto the battlefield', 'battlefield tapped' => 'onto the battlefield tapped'][$to];
            // What nobody else gets to see is told to that player alone.
            $seen = ($effect['reveal'] ?? false) || ! in_array($to, ['hand', 'top'], true) && ! ($effect['down'] ?? false);
            $this->log($searches.' and puts '.($seen ? implode(', ', $names) : (count($names) === 1 ? 'a card' : count($names).' cards'))." {$where}.", $seat);
            if (! $seen) {
                $this->note("{$player->name} finds ".implode(', ', $names).'.', $seat);
            }
        }
        if ($library) {
            $this->searched($seat, $owner);
        }
        if (isset($goes['top'])) {
            // The first one chosen is the first to be drawn.
            $this->players[$owner]->library = [...array_values(array_diff($this->players[$owner]->library, $ids)), ...array_reverse($ids)];
        }
        $found = $ids === [] ? null : "o:{$ids[0]}:{$this->objects[$ids[0]]->incarnation}";
        $follows = $this->stepsFor($found === null ? $effect['else'] ?? [] : $this->telling($effect['then'] ?? [], 'aimed', $found), $found);
        if (isset($effect['attach']) && $ids !== []) {
            array_unshift($follows, [['type' => 'attach', 'with' => $ids[0], 'among' => $effect['attach']], null]);
        }
        array_unshift($this->nextSteps, ...$follows);
    }

    /**
     * Checks a saved search.
     *
     * @param array $choice
     *
     * @throws GameException
     */
    private function assertSavedSearch(array $choice): void
    {
        $search = $choice['search'];
        $cards = $choice['cards'] ?? null;
        $message = 'Invalid saved search.';
        if ($this->stage !== self::PLAYING || ! is_array($search) || ($search['type'] ?? null) !== 'find' || ! is_int($choice['seat'] ?? null) || ! isset($this->players[$choice['seat']])
            || ! is_array($cards) || ! array_is_list($cards) || $cards === [] || ($choice['eligible'] ?? null) !== $cards || array_filter($cards, fn (mixed $id) => ! is_int($id) || ! isset($this->objects[$id])) !== []
            || ! is_int($choice['take'] ?? null) || $choice['take'] < 1 || $choice['take'] > count($cards) || ! is_bool($choice['may'] ?? null) || ! isset(self::FOUND_GOES[$choice['to'] ?? ''])
            || ! isset($this->players[$search['by'] ?? -1], $this->players[$search['of'] ?? -1]) || isset($search['first']) && $search['first'] !== $cards
            || ! is_array($search['slots'] ?? null) || array_filter($search['slots'], fn (mixed $slot) => ! is_array($slot) || ! is_string($slot['filter'] ?? null) || ! is_string($slot['or'] ?? '') || ! is_array($slot['names'] ?? [])) !== []
            || ! is_string($choice['aim'] ?? '') || ! is_array($choice['resume'] ?? null)) {
            throw new GameException($message);
        }
        foreach ($cards as $id) {
            $card = $this->objects[$id];
            if ($card->owner !== $search['of'] || ! in_array($card->zone, [GameObject::LIBRARY, GameObject::HAND, GameObject::GRAVEYARD, GameObject::EXILE, GameObject::OUTSIDE], true) || array_filter($search['slots'], fn (array $slot) => $this->fitsSearch($card, $slot)) === []) {
                throw new GameException($message);
            }
        }
        $this->assertSavedResume($choice['resume'], $message);
    }
}
