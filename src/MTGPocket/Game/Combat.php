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

/**
 * What attacking and blocking costs, and which bonuses wait for a power or a
 * keyword. {@see CombatText} reads the keywords this asks for.
 *
 * @since 0.8.0
 */
trait Combat
{
    /** The kind of bonus whose creatures are being looked for; see {@see givenTo()}. */
    private ?int $asking = null;

    /**
     * What it costs to attack or block with these creatures, together
     * (`can't attack you unless their controller pays {2} for each of them`).
     *
     * @param int[]  $ids
     * @param string $what `attack` or `block`.
     *
     * @return string A mana cost such as `{2}{2}`, or nothing.
     */
    public function combatCost(array $ids, string $what): string
    {
        $cost = '';
        foreach ($ids as $id) {
            foreach ($this->keywords($this->objects[$id]) as $keyword) {
                $cost .= match (1) {
                    preg_match("/^{$what} costs ((?:\\{[^{}]+\\})+)/", $keyword, $m) => $m[1],
                    // Myr Prototype's own: `{1} for each +1/+1 counter on it`.
                    preg_match("/^{$what} costs #(.+)$/", $keyword, $m) => '{'.max(0, $this->quantity($m[1], $this->objects[$id], $this->objects[$id]->controller)).'}',
                    default => '',
                };
            }
        }

        return $cost;
    }

    /**
     * What attacking or blocking with these creatures takes besides mana
     * (`can't attack unless you sacrifice two Islands`), as the items of a cost.
     *
     * @param int[]  $ids
     * @param string $what `attack` or `block`.
     *
     * @return array[]
     */
    private function combatItems(array $ids, string $what): array
    {
        $items = [];
        foreach ($ids as $id) {
            foreach ($this->keywords($this->objects[$id]) as $keyword) {
                if (str_starts_with($keyword, "{$what} takes ")) {
                    $items = [...$items, ...(array) json_decode(substr($keyword, strlen("{$what} takes ")), true)];
                }
            }
        }

        return $items;
    }

    /**
     * All that it costs to attack or block with these creatures, in words, or nothing.
     *
     * @param int[]  $ids
     * @param string $what `attack` or `block`.
     *
     * @return string
     */
    public function combatPrice(array $ids, string $what): string
    {
        return implode(' and ', array_filter([$this->combatCost($ids, $what), self::sayItems($this->combatItems($ids, $what))]));
    }

    /**
     * The creatures that block another, or that it blocks: now, or at any time this combat or this turn.
     * And what is attached to it, what convoked it, and what it is paired with.
     *
     * @param int    $id
     * @param string $how  `blocking` it, `attacking` and blocked by it, `either`, `attached`, `convoked`, or `paired`.
     * @param string $when `now`, `combat` or `turn`.
     *
     * @return int[]
     */
    private function foes(int $id, string $how, string $when): array
    {
        if ($how === 'attached') {
            if (($this->objects[$id] ?? null)?->zone === GameObject::BATTLEFIELD) {
                return array_values(array_filter($this->battlefield, fn (int $one) => $this->objects[$one]->attachedTo === $id));
            }
            // As it last was, if it left this turn.
            $worn = [];
            $left = false;
            foreach ($this->happened as [$what, , $one]) {
                if ($what === "worn by {$id}") {
                    [$worn, $left] = [[...$left ? [] : $worn, $one], false];
                }
                $left = $left || $what === 'left' && $one === $id;
            }

            return $worn;
        }
        // The other way around: what it is attached to.
        if ($how === 'wearing') {
            return array_filter([$this->objects[$id]->attachedTo ?? null]);
        }
        if ($how === 'paired') {
            return isset($this->objects[$id]) && ($partner = $this->partner($this->objects[$id])) !== null ? [$partner->id] : [];
        }
        if ($how === 'convoked') {
            return array_values(array_unique(array_column(array_filter($this->happened, fn (array $fact) => $fact[0] === "convoked {$id}"), 2)));
        }
        $foes = [];
        // Once it has left, what blocked it still does.
        $now = $when === 'now' && ($this->objects[$id] ?? null)?->zone === GameObject::BATTLEFIELD;
        if ($now) {
            foreach ($this->blockers as $blocker => $attacker) {
                $blocks = [$attacker, ...$this->extraBlocks[$blocker] ?? []];
                $foes = [...$foes, ...$how !== 'attacking' && in_array($id, $blocks, true) ? [$blocker] : [], ...$how !== 'blocking' && $blocker === $id ? $blocks : []];
            }

            return $foes;
        }
        foreach ($this->happened as [$what, , $one]) {
            if ($what === 'combat' && $when !== 'turn') {
                $foes = [];
            } elseif ($what === 'left') {
                $foes = array_diff($foes, [$one]);
            } elseif ($what === "blocker of {$id}" && $how !== 'attacking' || $what === "blocked by {$id}" && $how !== 'blocking') {
                $foes[] = $one;
            }
        }

        return array_values(array_unique($foes));
    }

    /**
     * Whether a player can pay for attacking or blocking with these creatures.
     *
     * @param int    $seat
     * @param int[]  $ids
     * @param string $what `attack` or `block`.
     *
     * @return bool
     */
    public function canPayCombat(int $seat, array $ids, string $what): bool
    {
        $cost = $this->combatCost($ids, $what);
        if (($items = $this->combatItems($ids, $what)) !== [] && $this->costPlan($seat, $this->objects[$ids[0]], $items) === null) {
            return false;
        }

        return $cost === '' || $this->combatPayment($seat, $ids, $what, $cost) !== null;
    }

    /** The payment for {@see combatCost()}, or null. An attacker that taps to attack makes no mana for it (rule 508.1). */
    private function combatPayment(int $seat, array $ids, string $what, string $cost): ?array
    {
        $tapped = $what === 'attack' ? array_filter($ids, fn (int $id) => ! $this->hasKeyword($this->objects[$id], 'vigilance')) : [];

        return $this->payFor($seat, $cost, 0, array_values($tapped));
    }

    /** Pays for attacking or blocking with these creatures. */
    private function payCombat(int $seat, array $ids, string $what): void
    {
        if (! $this->canPayCombat($seat, $ids = array_values($ids), $what)) {
            throw new GameException('You cannot '.(($cost = $this->combatCost($ids, $what)) === '' ? '' : "pay {$cost}").($cost !== '' && $this->combatItems($ids, $what) !== [] ? ' and ' : '').self::sayItems($this->combatItems($ids, $what))." to {$what} with those creatures.");
        }
        if (($cost = $this->combatCost($ids, $what)) !== '') {
            $this->pay($seat, (array) $this->combatPayment($seat, $ids, $what, $cost));
            $this->log("{$this->players[$seat]->name} pays {$cost} to {$what}.", $seat);
        }
        if (($items = $this->combatItems($ids, $what)) !== []) {
            $this->payItems($seat, $this->objects[$ids[0]], $items, $what === 'attack' ? 'attacking' : 'blocking');
        }
    }

    /**
     * The bonuses that are given to a creature, of those that ask for a power
     * or a keyword: `Creatures with flying can't attack you.` One that gives
     * a keyword or power others ask for must not wait for itself, so those
     * asking for a keyword are settled first, then those asking for a power
     * (in the order of rule 613), without the bonuses not settled yet. What
     * attacking costs is worked out here too, for the controller of its source.
     *
     * @param array[]    $anthems
     * @param GameObject $object
     * @param GameObject $source What gives them.
     *
     * @return array[]
     */
    private function givenTo(array $anthems, GameObject $object, GameObject $source): array
    {
        foreach ($anthems as $index => $anthem) {
            foreach ($anthem['keywords'] as $i => $keyword) {
                if (str_contains($keyword, ' costs ') && preg_match('/^(attack|block) costs (?:#(.+)|.+)$/', $keyword, $m)) {
                    // Each source asks for its own, so two of them add up.
                    $anthems[$index]['keywords'][$i] = (isset($m[2]) ? "{$m[1]} costs {".max(0, $this->quantity($m[2], $source, $source->controller)).'}' : $keyword)." for o{$source->id}";
                }
            }
            $anthem = $anthems[$index];
            if (! isset($anthem['asks'])) {
                continue;
            }
            $before = $this->asking;
            // Not asked for what it never gives anything: the question can be a long one.
            $theirs = $source->controller !== $object->controller;
            if ($before !== null && $anthem['asks'] >= $before || match (true) {
                $anthem['self'] ?? false => $source->id !== $object->id,
                $anthem['attached'] ?? false => $source->attachedTo !== $object->id,
                $anthem['opponents'] ?? false => ! $theirs,
                default => $theirs && ! ($anthem['everyone'] ?? false) && ! ($anthem['enchantedPlayer'] ?? false),
            }) {
                unset($anthems[$index]);

                continue;
            }
            $this->asking = $anthem['asks'];
            try {
                if (isset($anthem['per'])) {
                    $anthem['per'] = (string) $this->quantity($anthem['per'], $source, $source->controller);
                }
                if (isset($anthem['if']) && ! $this->conditionMet($anthem['if'], $source, $source->controller) || isset($anthem['subtype']) && ! $this->isOfType($object, $anthem['subtype'], $source)) {
                    unset($anthems[$index]);

                    continue;
                }
            } finally {
                $this->asking = $before;
            }
            // Answered: nothing below asks again.
            $anthems[$index] = array_diff_key($anthem, ['asks' => true, 'if' => true]) + (isset($anthem['if']) ? ['if' => 'always'] : []);
            if (isset($anthem['subtype'])) {
                $anthems[$index]['subtype'] = '{any}';
            }
        }

        return $anthems;
    }

    /** What an attacker must be blocked by if able, as a selector, or an empty one for anything; null when it need not be. */
    private function mustBeBlockedBy(GameObject $object): ?string
    {
        if ($this->hasKeyword($object, 'must be blocked if able')) {
            return '';
        }
        foreach ($this->keywords($object) as $keyword) {
            if (preg_match('/^must be blocked by \{(.+)\}$/', $keyword, $m)) {
                return $m[1];
            }
        }

        return null;
    }

    /**
     * How many attackers a creature can block: one, and more with `can block
     * an additional creature each combat`, once for each time it was said this turn.
     *
     * @param GameObject $object
     *
     * @return int
     */
    public function mostBlocks(GameObject $object): int
    {
        $kept = $this->keywords($object);
        $now = array_merge([], ...array_column($object->untilEndOfTurn, 'keywords'));
        $most = 1;
        foreach (preg_grep('/^can block (?:an|\d+) additional creatures? each combat$/', $kept) as $keyword) {
            $more = explode(' ', $keyword)[2];
            $times = count(array_keys($now, $keyword, true)) + (in_array($keyword, $object->definition()->keywords, true) ? 1 : 0);
            $most += ($more === 'an' ? 1 : (int) $more) * max(1, $times);
        }
        foreach (preg_grep('/^can block more: /', $kept) as $keyword) {
            $most += $this->quantity(substr($keyword, strlen('can block more: ')), $object, $object->controller);
        }

        return $most;
    }

    /** How much combat damage a creature assigns: `… equal to its toughness rather than its power`. */
    private function combatPower(GameObject $creature): int
    {
        return match (true) {
            $this->hasKeyword($creature, 'assigns nothing') => 0,
            $this->hasKeyword($creature, 'assigns below') => abs($this->power($creature)),
            $this->hasKeyword($creature, 'assigns toughness') => $this->toughness($creature),
            default => $this->power($creature),
        };
    }

    /** Whether a creature deals its combat damage in this step (rules 510.4 and 702.7). */
    private function strikesNow(GameObject $object, bool $first): bool
    {
        if ($object->zone !== GameObject::BATTLEFIELD || ! $this->isCreature($object)) {
            return false;
        }
        $firstStrike = $this->hasKeyword($object, 'first strike');
        $double = $this->hasKeyword($object, 'double strike');

        return $first ? ($firstStrike || $double) : ($double || ! isset($this->struckFirst[$object->id]));
    }

    /** Tells what waits for it that an attacker became blocked, by a creature or by an effect (rule 509.1h). */
    private function becameBlocked(int $id): void
    {
        $attacker = $this->objects[$id];
        $this->trigger($attacker, 'blocked', $attacker->controller);
        $this->attachedTrigger($id, 'attached_becomes_blocked');
        $this->tell('one:stopped', $attacker->controller, $attacker);
        // `Whenever a creature you control becomes blocked, …`: "it" is that creature.
        foreach ($this->watchers($attacker->controller) as $permanent) {
            $this->trigger($permanent, 'creature_becomes_blocked', $permanent->controller, null, $id);
        }
    }

    /** Writes down what a creature blocked or was blocked by: each word of its type. */
    private function faced(GameObject $creature, GameObject $other): void
    {
        $card = $other->definition();
        foreach ([...$card->supertypes, ...$card->subtypes] as $word) {
            $this->happens("faced {$word}", $creature->controller, $creature);
        }
    }

    /**
     * Deals combat damage, once the attacking player has said of each blocked
     * creature that may assign it `as though it weren't blocked` whether it does.
     *
     * @param bool $first The first-strike damage step.
     *
     * @return bool Whether it was dealt; false while a player is asked.
     */
    private function dealsCombatDamage(bool $first): bool
    {
        foreach (array_keys($this->attackers) as $id) {
            $attacker = $this->objects[$id];
            if (! isset($this->blocked[$id]) || isset($this->strikes[$id]) || ! $this->strikesNow($attacker, $first) || $this->combatPower($attacker) <= 0
                || $this->attackedBy($id) === false || ! $this->hasKeyword($attacker, 'assigns as unblocked')) {
                continue;
            }
            $this->askForWord($attacker->controller, $attacker, 'strike', ['attacked', 'blockers'], null);

            return false;
        }
        $this->combatDamage($first);
        $this->strikes = [];

        return true;
    }

    /** What a player said for {@see dealsCombatDamage()}. */
    private function strikeChosen(int $attacker, string $word): void
    {
        $this->strikes[$attacker] = $word;
        if ($this->dealsCombatDamage($this->step === Step::FirstStrikeDamage)) {
            $this->priority = $this->active;
            $this->sealDamageChoice();
        }
    }
}
