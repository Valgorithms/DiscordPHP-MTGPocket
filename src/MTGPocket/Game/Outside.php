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

namespace MTGPocket\Game;

/**
 * Cards outside the game: each player's side deck, in the zone `outside`,
 * which only its owner may look at, and companions (rule 702.139).
 *
 * While opening hands are kept, a player may reveal one card there whose
 * condition their deck meets. Once in the game, whenever they could cast a
 * sorcery, they may pay {3} to put it into their hand.
 *
 * @since 0.8.0
 */
trait Outside
{
    /** What an activated ability looks like on a card: a cost and a colon, a keyword that is one, or a basic land type. */
    private const string ACTIVATED_TEXT = '/^(?:[^"\n]*— )?[^"\n]*(?:\{[^}\n]+\}|\b(?:Sacrifice|Discard|Pay|Exile|Tap|Remove|Return|Reveal|Put|Mill)\b|\[)[^"\n]*: |^(?:[A-Z][\w ]* — )?(?:Equip|Reconfigure|Fortify|Crew|Saddle|Level up|(?:[A-Z]\w+ ?)?[Cc]ycling|Outlast|Scavenge|Embalm|Eternalize|Unearth|Ninjutsu|Reinforce|Transmute|Transfigure|Encore|Craft|Aura swap|Bloodrush|Forecast|Station)\b/m';

    /** The words a companion asks with; see {@see OutsideText::companion()}. */
    private static function companionAsks(CardDefinition $card): ?string
    {
        foreach (preg_filter('/^companion (?=\w+ \S)/', '', $card->keywords) as $asks) {
            return $asks;
        }

        return null;
    }

    /**
     * The cards a player may still reveal as their companion.
     *
     * @param int $seat
     *
     * @return int[]
     */
    public function companions(int $seat): array
    {
        $player = $this->players[$seat];

        return $this->stage === self::MULLIGAN && ! $player->kept && $player->companion === null ? $player->companions : [];
    }

    /** Which cards of a side deck the deck they belong to can have as its companion. */
    private function findCompanions(int $seat, int $deckMin): void
    {
        $deck = array_map(fn (GameObject $o) => $o->printed(), array_values(array_filter($this->objects, fn (GameObject $o) => $o->owner === $seat && $o->zone !== GameObject::OUTSIDE)));
        $names = [];
        foreach ($this->players[$seat]->outside as $id) {
            $card = $this->objects[$id]->printed();
            if (! isset($names[$card->name]) && ($asks = self::companionAsks($card)) !== null && $this->fitsCompanion($asks, $deck, $deckMin)) {
                $names[$card->name] = true;
                $this->players[$seat]->companions[] = $id;
            }
        }
    }

    /** @param CardDefinition[] $deck */
    private function fitsCompanion(string $asks, array $deck, int $deckMin): bool
    {
        [$which, $what] = explode(' ', $asks, 2);
        $cards = array_values(array_filter($deck, fn (CardDefinition $card) => match ($which) {
            'creatures' => $card->isCreature(),
            'permanents' => $card->isPermanentCard(),
            'nonlands' => ! $card->isLand(),
            default => true,
        }));
        $every = fn (\Closure $is): bool => array_filter($cards, fn (CardDefinition $card) => ! $is($card)) === [];

        return match ($what) {
            'more' => count($cards) >= $deckMin + 20,
            'names' => count(array_unique(array_map(fn (CardDefinition $card) => $card->name, $cards))) === count($cards),
            'types' => $cards === [] || array_filter(['Artifact', 'Battle', 'Creature', 'Enchantment', 'Instant', 'Kindred', 'Planeswalker', 'Sorcery'], fn (string $type) => $every(fn (CardDefinition $card) => $card->is($type))) !== [],
            'even' => $every(fn (CardDefinition $card) => $card->cost->manaValue() % 2 === 0),
            'odd' => $every(fn (CardDefinition $card) => $card->cost->manaValue() % 2 === 1),
            'symbols' => $every(fn (CardDefinition $card) => count(array_unique($card->cost->symbols)) === count($card->cost->symbols)),
            'activated' => $every(fn (CardDefinition $card) => $card->manaAbility !== null || preg_match(self::ACTIVATED_TEXT, $card->text) === 1),
            default => $every(fn (CardDefinition $card) => $this->matchesFilter($card, $what)),
        };
    }

    /**
     * Reveals a companion before the game begins.
     *
     * @param int $seat
     * @param int $id
     *
     * @return void
     */
    public function revealCompanion(int $seat, int $id): void
    {
        $this->expect($seat, 'mulligan');
        if (! in_array($id, $this->companions($seat), true)) {
            throw new GameException('That card cannot be your companion.');
        }
        $this->players[$seat]->companion = $id;
        $this->log("{$this->players[$seat]->name} reveals {$this->objects[$id]->name()} as their companion.", $seat, "companion {$this->objects[$id]->name()}");
    }

    /**
     * Puts a companion into its owner's hand for {3}: a special action, any
     * time they could cast a sorcery, once each game (rule 116.2g).
     *
     * @param int $seat
     * @param int $id
     *
     * @return void
     */
    public function takeCompanion(int $seat, int $id): void
    {
        $this->expect($seat, 'priority');
        if (($reason = $this->whyNotCompanion($seat, $id)) !== null) {
            throw new GameException($reason);
        }
        $after = ['kind' => 'companion', 'seat' => $seat, 'object' => $id, 'incarnation' => $this->objects[$id]->incarnation];
        if (! $this->pay($seat, $this->spendingOn(['do' => 'companion'], fn (): ?array => $this->payFor($seat, '{3}')), $after)) {
            $this->finishPaidUtility($after);
        }
    }

    private function whyNotCompanion(int $seat, int $id): ?string
    {
        if ($this->players[$seat]->companion !== $id || $this->objects[$id]->zone !== GameObject::OUTSIDE) {
            return 'That card is not your companion outside the game.';
        }
        if (! $this->sorcerySpeed($seat)) {
            return 'Take your companion only when you could cast a sorcery.';
        }

        return $this->spendingOn(['do' => 'companion'], fn (): ?array => $this->payFor($seat, '{3}')) === null ? 'You cannot pay {3}.' : null;
    }

    /**
     * The cards of a zone that is not a library, as a search looks through them.
     *
     * @param int    $owner
     * @param string $zone  `outside`, `exile`, `graveyard` or `hand`.
     *
     * @return int[]
     */
    private function searchedIn(int $owner, string $zone): array
    {
        // Only a face-up card in exile can be chosen.
        return $zone === 'exile' ? array_values(array_filter($this->exile, fn (int $id) => $this->objects[$id]->owner === $owner && self::isFaceUp($this->objects[$id]))) : $this->players[$owner]->{$zone};
    }
}
