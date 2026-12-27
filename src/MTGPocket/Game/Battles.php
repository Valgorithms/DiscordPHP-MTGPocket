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
 * What creatures attack besides the player, planeswalkers and battles, and
 * what becomes of a battle (rules 508.1b, 310 and 719).
 *
 * {@see Game::$attackers} says of each attacker `true` for the defending
 * player, or the planeswalker or battle as a target (`o:ID:N`). With two
 * players, the protector of a Siege is always its controller's opponent, so
 * it is its controller who attacks it.
 *
 * @since 0.8.0
 */
trait Battles
{
    /** What is being attacked or dealt combat damage in place of a player, while triggers are asked. */
    private ?string $notAPlayer = null;

    /** Who protects a battle: whoever its controller chose for a Siege, or its controller (rule 310.8). */
    public function protectorOf(GameObject $battle): int
    {
        return in_array('Siege', $battle->definition()->subtypes, true) ? $this->opponent($battle->controller) : $battle->controller;
    }

    /**
     * The planeswalkers and battles the active player's creatures can attack.
     *
     * @return int[]
     */
    public function attackTargets(): array
    {
        $defender = $this->defender();

        return array_values(array_map(fn (GameObject $o) => $o->id, array_filter($this->permanents(), fn (GameObject $o) => match (true) {
            $o->definition()->isPlaneswalker() => $o->controller === $defender,
            $o->definition()->isBattle() => $this->protectorOf($o) === $defender,
            default => false,
        })));
    }

    /**
     * What an attacker attacks, when that is no player.
     *
     * @param int $attacker
     *
     * @return GameObject|null|false Null for the player, false for what is no longer there to be attacked (rule 506.4c).
     */
    public function attackedBy(int $attacker): GameObject|null|false
    {
        $at = $this->attackers[$attacker] ?? true;
        if ($at === true) {
            return null;
        }
        $object = $this->targetObject($at);

        return $object !== null && in_array($object->id, $this->attackTargets(), true) ? $object : false;
    }

    /**
     * The player or permanent an attacker attacks, as something that is dealt damage.
     *
     * @param int $attacker
     *
     * @return string|null Null for what is no longer there, or attacks nothing.
     */
    private function attackedInAll(int $attacker): ?string
    {
        if (! isset($this->attackers[$attacker]) || ($at = $this->attackedBy($attacker)) === false) {
            return null;
        }

        return $at === null ? "p:{$this->defender()}" : "o:{$at->id}:{$at->incarnation}";
    }

    /**
     * What each attacker is to attack, as {@see Game::$attackers} keeps it.
     *
     * @param int[]           $ids
     * @param array<int, int> $at  Attacker id => the planeswalker or battle.
     *
     * @throws GameException When that can't be attacked.
     *
     * @return array<int, string|true>
     */
    private function attacksAt(array $ids, array $at): array
    {
        $targets = $at === [] ? [] : $this->attackTargets();
        $attacks = [];
        foreach ($ids as $id) {
            $target = $at[$id] ?? null;
            if ($target !== null && ! in_array($target, $targets, true)) {
                throw new GameException(($this->objects[$target] ?? null)?->name().' cannot be attacked.');
            }
            $attacks[$id] = $target === null ? true : $this->pinTarget("o:{$target}");
        }

        return $attacks;
    }

    /**
     * What a creature attacks if able: the player (true), or what it is told to attack.
     *
     * @param GameObject $creature
     * @param int|true   $at       What it was going to attack.
     *
     * @return int|true|null Null when it need not attack.
     */
    private function hasToAttack(GameObject $creature, int|true $at): int|true|null
    {
        $has = $this->hasKeyword($creature, 'attacks each combat if able') ? $at : null;
        foreach (preg_grep('/^attacks (?:o\d+|the player) if able$/', $this->keywords($creature)) as $keyword) {
            $target = (int) substr($keyword, strlen('attacks o'));
            if ($keyword === 'attacks the player if able' || in_array($target, $this->attackTargets(), true)) {
                return $target ?: true;
            }
        }

        return $has;
    }

    /**
     * `Each opponent must attack you … with at least one creature each combat if able.`
     *
     * @return int[] Those one of which the active player has to attack with; none when they need not, or when it would cost them something.
     */
    public function oneMustAttack(): array
    {
        return ! $this->isRuled('attack once', $this->active) ? [] : array_values(array_filter(
            $this->attackCandidates(),
            fn (int $id) => $this->combatPrice([$id], 'attack') === ''
                && array_intersect(["can't attack or block alone", "can't attack alone", "can't attack unless a creature with greater power also attacks"], $this->keywords($this->objects[$id])) === []
        ));
    }

    /** `planeswalker` or `battle`: what a permanent is to those who attack it. */
    private static function attackedAs(GameObject $object): string
    {
        return $object->definition()->isBattle() ? 'battle' : 'planeswalker';
    }

    /**
     * Asks triggers that wait for a player about a planeswalker or battle:
     * only those that say `or planeswalker` or `or battle` hear of it.
     *
     * @param GameObject|null $object Null for a player after all.
     * @param callable        $does
     */
    private function insteadOfAPlayer(?GameObject $object, callable $does): void
    {
        $before = $this->notAPlayer;
        $this->notAPlayer = $object === null ? null : self::attackedAs($object);
        try {
            $does();
        } finally {
            $this->notAPlayer = $before;
        }
    }

    /**
     * A battle with no defense left (rule 704.5v): a Siege is defeated first, and leaves by its own ability.
     *
     * @return string|null Why it is put into its owner's graveyard, if it is.
     */
    private function battleLost(GameObject $battle): ?string
    {
        if ($battle->counter('defense') > 0) {
            return null;
        }
        if (! $battle->defeated) {
            $battle->defeated = true;
            $this->log("{$battle->name()} is defeated.");
            $this->trigger($battle, 'defeated', $battle->controller);
        }

        return $this->waitsOn($battle) ? null : "{$battle->name()} has no defense left";
    }

    /** `defeated`: exile it, then its controller may cast it transformed without paying its mana cost (rule 310.11b). */
    private function effectDefeated(EffectContext $fx): void
    {
        $battle = $fx->self;
        if ($battle === null || $battle->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        $this->moveTo($battle, GameObject::EXILE);
        if ($battle->zone === GameObject::EXILE && $battle->printed()->back !== null) {
            $this->permit([$battle->id], ['lasts' => 'now', 'cast' => true, 'free' => true, 'turned' => true], $fx);
        }
    }
}
