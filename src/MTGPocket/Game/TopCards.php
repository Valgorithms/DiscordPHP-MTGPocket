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
 * What {@see Game} does with the top cards of a library, as {@see TopText}
 * reads it: one act after the other, each a step of its own, so that a player
 * can choose and a game can be saved between any two.
 *
 * @since 0.8.0
 */
trait TopCards
{
    /** Types of lands, artifacts and enchantments, which a creature can have too. */
    private const array OTHER_TYPES = ['Forest', 'Island', 'Swamp', 'Mountain', 'Plains', 'Cave', 'Desert', 'Gate', 'Lair', 'Locus', 'Town', 'Equipment', 'Vehicle', 'Food', 'Treasure', 'Clue', 'Blood', 'Aura', 'Saga', 'Shrine', 'Curse', 'Room', 'Class', 'Case', 'Background'];

    /** `top`: looks at, reveals or exiles the cards; `top_cards` goes on with them. */
    private function effectTop(EffectContext $fx): void
    {
        $effect = $fx->effect;
        $target = $this->targetOwner($fx->target);
        $players = fn (string $which) => array_values(array_filter($this->turnOrderSeats(), fn (int $seat) => $which === 'player' || in_array($seat, $fx->opponents, true)));
        $pairs = $effect['pairs'] ?? match (true) {
            isset($effect['who']) => array_map(fn (?int $seat) => [$seat, $seat], $effect['who'] === 'target' ? [$target] : $players($effect['who'])),
            isset($effect['whose']) => array_map(fn (?int $owner) => [$fx->controller, $owner], $effect['whose'] === 'target' ? [$target] : $players($effect['whose'])),
            default => [[$fx->controller, $fx->controller]],
        };
        [$seat, $owner] = array_shift($pairs) ?? [null, null];
        if ($seat === null || $owner === null) {
            return;
        }
        $count = $effect['until']['count'] ?? $effect['count'];
        $count = match (true) {
            is_array($count) => max(0, $this->quantity($count['xIs'], $fx->source, $fx->controller, $fx->sourceIncarnation, $fx->target, $count['one'] ?? null)),
            $count === 'X' => $fx->x,
            default => $count,
        };
        // `… with mana value X or less`: the X it says, or the one that was paid.
        $x = is_array($effect['until']['count'] ?? $effect['count']) ? $count : $fx->x;
        $library = array_reverse($this->players[$owner]->library);
        // `If you sacrificed a permanent this way, return another permanent card …`
        $others = ($effect['other'] ?? false) ? [$fx->source->id, ...array_map(fn (GameObject $one) => $one->id, $this->done('sacrificed', '{any}', $fx->controller))] : [];
        $grave = $effect['how'] === 'grave' ? array_values(array_filter(($effect['milled'] ?? false) || ($effect['any'] ?? false) ? array_merge(...array_map(fn (GamePlayer $player) => $player->graveyard, array_values($this->players))) : $this->players[$owner]->graveyard, fn (int $id) => ! in_array($id, $others, true) && (! ($effect['milled'] ?? false) || in_array($id, $this->lastMilled, true)))) : null;
        $hits = [];
        if (isset($effect['until'])) {
            $cards = [];
            foreach ($count > 0 ? $library : [] as $id) {
                $cards[] = $id;
                if ($this->fitsSearch($this->objects[$id], $this->countedSlot($effect['until'], $fx, $x))) {
                    $hits[] = $id;
                }
                if (count($hits) === $count) {
                    break;
                }
            }
        } else {
            $cards = $grave ?? array_slice($library, 0, $count);
        }
        // `… until you reveal a nonland card. … that card's mana value`: that one's; else the first there is.
        $about = isset($effect['until']) ? $hits : $cards;
        $names = implode(', ', array_map(fn (int $id) => $this->objects[$id]->printed()->name, $cards));
        $whose = $seat === $owner ? 'their library' : "{$this->players[$owner]->name}'s library";
        if ($cards !== [] && $grave === null) {
            $many = count($cards) === 1 ? 'the top card' : 'the top '.count($cards).' cards';
            $this->log(match ($effect['how']) {
                'look' => "{$this->players[$seat]->name} looks at {$many} of {$whose}.",
                'exile' => "{$this->players[$seat]->name} exiles ".(($effect['down'] ?? false) ? "{$many} of {$whose} face down." : "{$names} from the top of {$whose}."),
                default => count($cards) > 5 ? "{$this->players[$seat]->name} reveals {$many} of {$whose}".($hits === [] ? '.' : ', down to '.$this->objects[end($hits)]->printed()->name.'.') : "{$this->players[$seat]->name} reveals {$names} from the top of {$whose}.",
            }, $seat, null, $effect['how'] === 'look' || ($effect['down'] ?? false) ? null : "{$this->players[$seat]->name} {$effect['how']}s {$names} from the top of {$whose}.");
        }
        foreach ($effect['how'] === 'exile' ? $cards : [] as $id) {
            $this->moveTo($this->objects[$id], GameObject::EXILE);
            if ($effect['down'] ?? false) {
                $this->objects[$id]->exiledBy = 'face down';
            }
        }
        foreach ($effect['how'] === 'reveal' ? $cards : [] as $id) {
            $this->happens('revealed', $owner, $this->objects[$id]);
        }
        if ($pairs !== []) {
            array_unshift($this->nextSteps, [['pairs' => $pairs] + $effect, $fx->target]);
        }
        array_unshift($this->nextSteps, [['type' => 'top_cards', 'how' => $effect['how'], 'by' => $seat, 'of' => $owner, 'cards' => $cards, 'seen' => $cards, 'hits' => $about, 'took' => [], 'x' => $x,
            'acts' => $effect['acts'], 'shown' => $effect['how'] !== 'look'], $fx->target]);
    }

    /** `top_cards`: the next thing that is done with the cards. */
    private function effectTopCards(EffectContext $fx): void
    {
        $state = $fx->effect;
        $act = $state['acts'][0] ?? null;
        $left = $state['cards'];
        $picked = $act['picked'] ?? null;
        if ($act === null || $picked === null && ! $this->actApplies($act, $state, $fx)) {
            if (! $state['shown'] && $left !== []) {
                // Nothing to choose, but they are looked at.
                $this->askAboutTop($state, [], 0, true, 'hand', $fx->target);
            } elseif ($act !== null) {
                array_shift($state['acts']);
                array_unshift($this->nextSteps, [(isset($act['do']) || ($act['rest'] ?? false) || isset($act['misfit']) || isset($act['when']) ? [] : ['took' => []]) + $state, $fx->target]);
            }

            return;
        }
        $next = ['acts' => array_slice($state['acts'], 1)] + $state;
        if (isset($act['do'])) {
            $one = $state['took'][0] ?? $state['hits'][0] ?? null;
            $it = $one === null ? null : $this->objectOf("o:{$one}");
            $steps = [];
            foreach ($it === null ? $act['do'] : $this->telling($act['do'], 'prior', $it) as $effect) {
                $steps[] = [$effect, isset($effect['target']) ? $fx->target : (($effect['sameTarget'] ?? false) ? $it : null)];
            }
            array_unshift($this->nextSteps, ...$steps, ...[[$next, $fx->target]]);

            return;
        }
        if (isset($act['play'])) {
            // See Permissions. They stay where they are, and are none of `the rest`.
            $playable = array_values(array_intersect($act['all'] === 'left' ? $left : $state[$act['all']], $state['seen']));
            array_unshift($this->nextSteps, [['cards' => array_values(array_diff($left, $playable))] + $next, $fx->target]);
            $this->permit($playable, $act['play'], $fx, $state['x']);

            return;
        }
        $orders = $act['to'] === 'top' && ($act['all'] ?? null) === 'left';
        if ($picked === null) {
            $may = $act['may'] ?? false;
            if (isset($act['slots'])) {
                $state['acts'][0]['slots'] = $act['slots'] = array_map(fn (array $slot) => $this->countedSlot($slot, $fx, $state['x']), $act['slots']);
                $picked = array_values(array_filter($left, fn (int $id) => $this->mayGo($id, $act['to'], $act) && array_filter($act['slots'], fn (array $slot) => $this->fitsSearch($this->objects[$id], $slot)) !== []));
                $most = min(count($picked), array_sum(array_map(fn (array $slot) => $slot['count'] === 'any' ? 999 : max(0, (int) $slot['count']), $act['slots'])));
                $most = count($act['slots']) > 1 ? min($most, $this->slotsFilled($picked, $act['slots'])) : $most;
                if ($act['random'] ?? false) {
                    $picked = array_slice($this->random()->shuffleArray($picked), 0, $most);
                } elseif (! ($act['every'] ?? false) && $most > 0 && ($may || $most < count($picked) || $act['to'] === 'top' && $most > 1)) {
                    $this->askAboutTop($state, $picked, $most, $may, $act['to'] === 'battlefield' && ($act['tapped'] ?? false) ? 'tapped' : $act['to'], $fx->target);

                    return;
                }
                $picked = $most === 0 ? [] : $picked;
                if ($picked === [] && ! $state['shown'] && $left !== []) {
                    $this->askAboutTop($state, [], 0, true, 'hand', $fx->target);

                    return;
                }
            } else {
                $picked = array_values(array_filter($act['all'] === 'left' ? $left : array_intersect($state[$act['all']], $left), fn (int $id) => $this->mayGo($id, $act['to'], $act)));
                if ($orders && count($picked) > 1) {
                    // `… back in any order`: those chosen first go on top, in that order.
                    $this->askAboutTop($state, $picked, count($picked), true, 'top', $fx->target);

                    return;
                }
            }
        } elseif ($orders) {
            $picked = [...$picked, ...array_values(array_diff($left, $picked))];
        }
        if (! ($act['rest'] ?? false)) {
            $next['took'] = $picked;
        }
        if ($act['to'] !== 'stay') {
            $next['cards'] = array_values(array_diff($left, $picked));
        }
        // What comes after happens once these are where they go, whatever their entering asks for.
        array_unshift($this->nextSteps, [$next, $fx->target]);
        $this->goesTo($picked, $act, $state, $fx);
    }

    /** Whether the cards are what an act waits for. */
    private function actApplies(array $act, array $state, EffectContext $fx): bool
    {
        if (isset($act['when']) && ($act['when'] === 'took') !== ($state['took'] !== [])) {
            return false;
        }
        $cards = array_map(fn (int $id) => $this->objects[$id], ($act['when'] ?? null) === 'took' ? $state['took'] : $state['seen']);
        $any = fn (string $filter) => array_filter($cards, fn (GameObject $card) => $this->fitsSearch($card, $this->countedSlot(['filter' => $filter], $fx, $state['x']))) !== [];
        if (isset($act['fits']) && ! $any($act['fits']) || isset($act['misfit']) && ($cards === [] || $any($act['misfit']))) {
            return false;
        }
        if (! isset($act['kin'])) {
            return true;
        }
        $family = $act['kin'] === 'yours' ? array_filter($this->permanents($fx->controller), fn (GameObject $o) => $this->isCreature($o)) : [$fx->self ?? $fx->source];

        return array_filter($cards, fn (GameObject $card) => array_filter($family, fn (GameObject $o) => self::shareCreatureType($card->printed(), $o->definition())) !== []) !== [];
    }

    /** Whether two cards share a creature type (rule 702.73: changelings have every one). */
    private static function shareCreatureType(CardDefinition $one, CardDefinition $other): bool
    {
        $types = fn (CardDefinition $card) => array_diff($card->subtypes, self::OTHER_TYPES);
        $all = fn (CardDefinition $card) => $card->hasKeyword('changeling');

        return array_intersect($types($one), $types($other)) !== [] || $all($one) && ($all($other) || $types($other) !== []) || $all($other) && $types($one) !== [];
    }

    /** A slot whose filter knows the numbers it asks for. */
    private function countedSlot(array $slot, EffectContext $fx, int $x): array
    {
        foreach (array_intersect_key($slot, ['filter' => true, 'or' => true]) as $key => $filter) {
            $slot[$key] = str_replace('named:CARDNAME', "named:{$fx->source->printed()->name}", $this->countedOut($filter, $fx->source, $fx->controller, $x, $fx->sourceIncarnation, $fx->target));
        }
        if (($slot['count'] ?? null) === 'X') {
            $slot['count'] = $x;
        }

        return $slot;
    }

    /** Only a permanent card can enter the battlefield (rule 110.4), unless it does so face down. */
    private function mayGo(int $id, string $to, array $act = []): bool
    {
        return $to !== 'battlefield' || isset($act['down']) || $this->objects[$id]->printed()->isPermanentCard();
    }

    /** Asks a player which of the cards an act is about; {@see takeTop()} takes the answer. */
    private function askAboutTop(array $state, array $eligible, int $take, bool $may, string $to, ?string $aim): void
    {
        $this->pendingChoice = ['type' => 'look', 'seat' => $state['by'], 'cards' => $state['cards'], 'eligible' => $eligible, 'take' => $take, 'may' => $may, 'rest' => 'library', 'to' => $to,
            'top' => ['shown' => true] + $state, 'aim' => $aim];
    }

    /**
     * Answers what {@see askAboutTop()} asked.
     *
     * @param array $choice
     * @param int[] $ids
     */
    private function takeTop(array $choice, array $ids): void
    {
        if (! $this->mayTake($ids)) {
            throw new GameException('Those cards can\'t be taken together.');
        }
        $resume = $choice['resume'];
        $this->followed = $resume['followed'];
        $this->pendingChoice = null;
        $state = $choice['top'];
        if ($choice['take'] > 0) {
            $state['acts'][0]['picked'] = $ids;
        }
        array_unshift($resume['steps'], [$state, $choice['aim']]);
        $this->runSteps($resume['item'], $resume['steps'], $resume['self']);
        $this->settle();
    }

    /**
     * Puts cards where an act says.
     *
     * @param int[]         $ids
     * @param array         $act
     * @param array         $state
     * @param EffectContext $fx
     */
    private function goesTo(array $ids, array $act, array $state, EffectContext $fx): void
    {
        $owner = $this->players[$state['of']];
        $to = $act['to'];
        if ($to === 'shuffle') {
            foreach ($ids as $id) {
                $this->backToLibrary($id, true);
            }
            $this->shuffle($state['of']);

            return;
        }
        if ($ids === []) {
            return;
        }
        $names = implode(', ', array_map(fn (int $id) => $this->objects[$id]->printed()->name, $ids));
        // What nobody else gets to see is not named.
        $seen = $state['how'] !== 'look' || ($act['reveal'] ?? false) || in_array($to, ['battlefield', 'graveyard', 'exile'], true);
        $seen = $seen && ! ($act['down'] ?? false);
        $what = $seen ? $names : (count($ids) === 1 ? 'a card' : count($ids).' cards');
        $player = $this->players[$state['by']]->name;
        $this->log($to === 'stay' ? ($seen ? "{$player} ".($state['how'] === 'look' ? 'reveals' : 'chooses')." {$what}." : "{$player} chooses {$what}.") : "{$player} puts {$what} ".[
            'hand' => $state['by'] === $state['of'] ? 'into their hand' : "into {$owner->name}'s hand", 'graveyard' => 'into the graveyard', 'exile' => 'into exile'.(($act['down'] ?? false) ? ' face down' : ''), 'top' => 'on top of the library', 'bottom' => 'on the bottom of the library',
            'battlefield' => 'onto the battlefield'.(($act['tapped'] ?? false) ? ' tapped' : '').(($act['down'] ?? false) ? ' face down' : ''),
        ][$to].'.', $state['by'], isset($act['slots']) ? 'took '.count($ids).'/'.count($state['seen']) : null);
        if ($to === 'bottom') {
            // The order nobody will know.
            $ids = $this->random()->shuffleArray($ids);
        }
        foreach ($to === 'top' ? array_reverse($ids) : $ids as $id) {
            $card = $this->objects[$id];
            if ($to === 'hand' && $card->zone !== GameObject::GRAVEYARD) {
                // `If you put a Town card into your hand this way, …`
                $this->happens('back', $card->owner, $card);
            }
            match ($to) {
                'stay' => null,
                'top', 'bottom' => $this->backToLibrary($id, $to === 'top'),
                'battlefield' => $this->putOntoBattlefield($card, $state['by'], tapped: $act['tapped'] ?? false, entryState: $this->arrival($act, $fx)),
                default => $this->moveTo($card, ['hand' => GameObject::HAND, 'graveyard' => GameObject::GRAVEYARD, 'exile' => GameObject::EXILE][$to]),
            };
            if ($to === 'exile' && ($act['down'] ?? false)) {
                $card->exiledBy = 'face down';
            }
        }
    }

    /** Puts a card on top or on the bottom of its owner's library, where it may be already. */
    private function backToLibrary(int $id, bool $top): void
    {
        $card = $this->objects[$id];
        $this->removeFromZone($card);
        if ($card->zone !== GameObject::LIBRARY) {
            $card->moveTo(GameObject::LIBRARY);
        }
        $library = &$this->players[$card->owner]->library;
        $library = $top ? [...$library, $id] : [$id, ...$library];
    }

    /**
     * A choice saved before {@see TopText} read these effects, as it would be asked now.
     *
     * @param array $choice
     *
     * @return array
     */
    private static function newerLook(array $choice): array
    {
        if (($choice['type'] ?? null) !== 'look' || isset($choice['top']) || isset($choice['search']) || ! in_array($choice['rest'] ?? null, ['bottom', 'graveyard', 'top'], true) || ! isset($choice['seat'], $choice['cards'], $choice['take'])) {
            return $choice;
        }
        $to = $choice['to'] ?? 'hand';
        $acts = [
            ['to' => $to === 'tapped' ? 'battlefield' : $to, 'slots' => [['filter' => 'any', 'count' => $choice['take']]], 'may' => $choice['may'] ?? false] + ($to === 'tapped' ? ['tapped' => true] : []),
            ...($choice['rest'] === 'top' ? [] : [['to' => $choice['rest'], 'all' => 'left', 'rest' => true]]),
        ];

        return ['rest' => 'library', 'to' => $to, 'aim' => null, 'top' => ['type' => 'top_cards', 'how' => 'look', 'by' => $choice['seat'], 'of' => $choice['seat'], 'cards' => $choice['cards'], 'seen' => $choice['cards'],
            'hits' => [], 'took' => [], 'x' => 0, 'acts' => $acts, 'shown' => true]] + $choice;
    }

    /**
     * Checks a saved choice about the top cards of a library.
     *
     * @param array $choice
     *
     * @throws GameException
     */
    private function assertSavedTop(array $choice): void
    {
        $message = 'Invalid saved choice of top cards.';
        $state = $choice['top'];
        $ids = fn (mixed $list) => is_array($list) && array_is_list($list) && array_filter($list, fn (mixed $id) => ! is_int($id) || ! isset($this->objects[$id])) === [];
        if ($this->stage !== self::PLAYING || ! is_array($state) || ($state['type'] ?? null) !== 'top_cards' || ! in_array($state['how'] ?? null, ['look', 'reveal', 'exile', 'grave'], true)
            || ! isset($this->players[$state['by'] ?? -1], $this->players[$state['of'] ?? -1]) || ($choice['seat'] ?? null) !== $state['by']
            || ! $ids($state['cards'] ?? null) || ! $ids($state['seen'] ?? null) || ! $ids($state['hits'] ?? null) || ! $ids($state['took'] ?? null) || ! is_array($state['acts'] ?? null) || ! array_is_list($state['acts'])
            || ($choice['cards'] ?? null) !== $state['cards'] || $state['cards'] === [] || array_diff($state['cards'], $state['seen']) !== []
            || ! $ids($choice['eligible'] ?? null) || array_diff($choice['eligible'], $state['cards']) !== []
            || ! is_int($choice['take'] ?? null) || $choice['take'] < 0 || $choice['take'] > count($choice['eligible']) || $choice['take'] > 0 && ! is_array($state['acts'][0] ?? null)
            || ! is_bool($choice['may'] ?? null) || ! isset(self::FOUND_GOES[$choice['to'] ?? '']) || ! is_int($state['x'] ?? null) || ! is_string($choice['aim'] ?? '') || ! is_array($choice['resume'] ?? null)) {
            throw new GameException($message);
        }
        foreach ($state['cards'] as $id) {
            if ($this->objects[$id]->owner !== $state['of'] && $state['how'] !== 'grave' || $this->objects[$id]->zone !== match ($state['how']) {
                'exile' => GameObject::EXILE,
                'grave' => GameObject::GRAVEYARD,
                default => GameObject::LIBRARY,
            }) {
                throw new GameException($message);
            }
        }
        $this->assertSavedResume($choice['resume'], $message);
    }
}
