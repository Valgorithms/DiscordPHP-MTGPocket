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
 * What a player gives up to pay for something (rule 601.2h, 602.2b): which
 * creature they sacrifice, which card they discard, which of two costs they pay.
 *
 * Whatever picks something for a cost orders what it could take by what is
 * worth least and hands it to {@see chosen()}, or to {@see chosenTogether()}
 * when they have to come to something together. What the player chose goes
 * first there. {@see whatToGive()} tries an action out on a copy of the game,
 * and says what its player still has to choose; {@see giving()} does it with
 * what they chose. Without either, what is worth least is taken.
 */
trait Giving
{
    /** The answer to pay the mana of `sacrifice a creature or pay {3}{B}`. */
    private const string MANA_INSTEAD = 'way:cast:mana';

    /** @var array{seat: int, picks: list<int|string>}|null Who pays with what, in the order they chose it: objects, and ways to pay. */
    private ?array $gives = null;

    /** Whether a cost is being paid now, so that what is picked is final. */
    private bool $gathering = false;

    /** Whether the action is only tried out, to find what is still to be chosen. */
    private bool $asksWhatToGive = false;

    /** @var array<int|string, true> What was chosen and is given up. */
    private array $given = [];

    /**
     * What a player still has to choose to pay for an action, or null when
     * there is nothing (more) to choose. Nothing happens in this game.
     *
     * @param int              $seat
     * @param list<int|string> $picks  What they chose so far.
     * @param callable         $action Does it in the game it is handed.
     *
     * @throws GameException When it can't be done, or not with those.
     *
     * @return CostQuestion|null
     */
    public function whatToGive(int $seat, array $picks, callable $action): ?CostQuestion
    {
        $tried = self::fromArray($this->toArray());
        $tried->gives = ['seat' => $seat, 'picks' => array_values($picks)];
        $tried->asksWhatToGive = true;
        try {
            $action($tried);
        } catch (CostQuestion $question) {
            return $question;
        }
        if (array_diff($picks, array_keys($tried->given)) !== []) {
            throw new GameException('You cannot pay with that.');
        }

        return null;
    }

    /**
     * Does something, paying with what its player chose.
     *
     * @param int              $seat
     * @param list<int|string> $picks  See {@see whatToGive()}.
     * @param callable         $action
     *
     * @throws GameException When something is still to be chosen, or was chosen that can't pay; nothing changes.
     *
     * @return void
     */
    public function giving(int $seat, array $picks, callable $action): void
    {
        if ($picks !== [] && ($question = $this->whatToGive($seat, $picks, $action)) !== null) {
            throw new GameException($question->getMessage());
        }
        $this->gives = $picks === [] ? null : ['seat' => $seat, 'picks' => array_values($picks)];
        $this->gathering = false;
        try {
            $action($this);
        } finally {
            // While damage from its mana waits for a choice, the rest is still to be paid.
            if ($this->pendingDamage === null) {
                $this->gives = null;
            }
        }
    }

    /**
     * What is taken for a cost: what its player chose, then what is worth least.
     *
     * @template T of GameObject|int
     *
     * @param int    $seat
     * @param T[]    $from  Objects or their ids, what is worth least first.
     * @param int    $count How many of them are taken.
     * @param string $deed  What is done with them.
     *
     * @return T[] All of them, those to take first.
     */
    private function chosen(int $seat, array $from, int $count = 1, string $deed = 'sacrifice'): array
    {
        $from = array_values($from);
        $picks = $this->picksOf($seat, $from);
        if ($this->gathering && $count > 0 && count($from) > $count && $this->gives !== null && $this->gives['seat'] === $seat) {
            if (count($picks) < $count && $this->asksWhatToGive && ! $this->areAlike($from)) {
                throw new CostQuestion($deed, array_map(self::idOf(...), $from), $count, $count);
            }
        }
        $this->give(array_slice($picks, 0, $count));

        return [...$picks, ...array_values(array_filter($from, fn (GameObject|int $one) => ! in_array(self::idOf($one), array_map(self::idOf(...), $picks), true)))];
    }

    /**
     * The same when any number of them pays that come to enough together.
     *
     * @template T of GameObject|int
     *
     * @param int      $seat
     * @param T[]      $from
     * @param T[]|null $usual  What is taken when nobody chooses; null when it can't be paid.
     * @param callable $enough Whether some of them are.
     * @param string   $deed
     * @param string   $need   What they have to come to, in words.
     * @param int|null $count  How many of them it takes, when it has to be just so many.
     *
     * @return T[]|null
     */
    private function chosenTogether(int $seat, array $from, ?array $usual, callable $enough, string $deed, string $need, ?int $count = null): ?array
    {
        if ($usual === null || $usual === []) {
            return $usual;
        }
        $from = array_values($from);
        $picks = $this->picksOf($seat, $from);
        if ($picks !== [] && ($count === null || count($picks) === $count) && $enough($picks)) {
            $this->give($picks);

            return $picks;
        }
        if ($this->gathering && $this->asksWhatToGive && $this->gives !== null && $this->gives['seat'] === $seat
            && ($count === null ? array_filter(array_keys($from), fn (int $left) => $enough(array_values(array_diff_key($from, [$left => true])))) !== [] : count($from) > $count && ! $this->areAlike($from))) {
            throw new CostQuestion($deed, array_map(self::idOf(...), $from), $count ?? 1, $count ?? count($from), $need);
        }

        return $usual;
    }

    /**
     * Which of several ways to pay is taken: the one its player chose, or the first.
     *
     * @param int                   $seat
     * @param string                $of   Names what is paid.
     * @param array<string, string> $ways Those that can be paid, and what is said of each.
     *
     * @return string|null
     */
    private function chosenWay(int $seat, string $of, array $ways): ?string
    {
        $picks = $this->gives !== null && $this->gives['seat'] === $seat ? $this->gives['picks'] : [];
        foreach (array_keys($ways) as $way) {
            if (in_array($answer = "way:{$of}:{$way}", $picks, true)) {
                $this->given[$answer] = true;

                return (string) $way;
            }
        }
        if ($this->gathering && $this->asksWhatToGive && count($ways) > 1 && $this->gives !== null && $this->gives['seat'] === $seat) {
            throw new CostQuestion('way', [], ways: array_combine(array_map(fn (int|string $way) => "way:{$of}:{$way}", array_keys($ways)), array_map(ucfirst(...), array_values($ways))));
        }

        return $ways === [] ? null : (string) array_key_first($ways);
    }

    /**
     * Picks something that is paid now, although the rest is not yet.
     *
     * @template T
     *
     * @param callable(): T $pick
     *
     * @return T
     */
    private function gather(callable $pick): mixed
    {
        [$before, $this->gathering] = [$this->gathering, true];
        try {
            return $pick();
        } finally {
            $this->gathering = $before;
        }
    }

    /**
     * Looks at whether something can be paid, without asking its player for what.
     *
     * @template T
     *
     * @param callable(): T $look
     *
     * @return T
     */
    private function unasked(callable $look): mixed
    {
        [$before, $this->gathering] = [$this->gathering, false];
        try {
            return $look();
        } finally {
            $this->gathering = $before;
        }
    }

    /** All is paid: whatever else is picked has nothing to do with it. */
    private function gathered(): void
    {
        [$this->gathering, $this->asksWhatToGive, $this->gives] = [false, false, null];
    }

    /** Whether its player chose to pay the mana of `… or pay {3}{B}`. */
    private function paysManaInstead(): bool
    {
        if ($this->gives === null || ! in_array(self::MANA_INSTEAD, $this->gives['picks'], true)) {
            return false;
        }

        return $this->given[self::MANA_INSTEAD] = true;
    }

    /** Those of some objects that a player chose to give up, in the order they chose them. */
    private function picksOf(int $seat, array $from): array
    {
        if ($this->gives === null || $this->gives['seat'] !== $seat) {
            return [];
        }
        $by = [];
        foreach ($from as $one) {
            $by[self::idOf($one)] = $one;
        }

        return array_values(array_filter(array_map(fn (int|string $pick) => $by[$pick] ?? null, $this->gives['picks']), fn (mixed $one) => $one !== null));
    }

    private function give(array $picks): void
    {
        if ($this->gathering) {
            $this->given += array_fill_keys(array_map(self::idOf(...), $picks), true);
        }
    }

    /** Whether it makes no difference which of them is taken, as with tokens of one kind. */
    private function areAlike(array $from): bool
    {
        $attached = array_filter(array_map(fn (int $id) => $this->objects[$id]->attachedTo, $this->battlefield));
        $seen = [];
        foreach ($from as $one) {
            $object = is_int($one) ? $this->objects[$one] : $one;
            $here = $object->zone === GameObject::BATTLEFIELD;
            if ($here && ($object->attachedTo !== null || in_array($object->id, $attached, true))) {
                return false;
            }
            $seen[json_encode([$object->name(), $object->zone, $object->owner, ! $here ? null : [$object->definition()->isToken(), $object->tapped, $object->sick, $object->damage, $object->counters,
                $this->isCreature($object) ? [$this->power($object), $this->toughness($object)] : null, $this->keywords($object), isset($this->attackers[$object->id]), isset($this->blockers[$object->id])]], JSON_THROW_ON_ERROR)] = true;
        }

        return count($seen) === 1;
    }

    private static function idOf(GameObject|int $one): int
    {
        return is_int($one) ? $one : $one->id;
    }

    /** What was chosen for a payment that a choice about its mana's damage holds up. */
    private function savedGives(): array
    {
        return $this->gives === null ? [] : ['gives' => $this->gives];
    }

    private function restoreGives(mixed $saved): void
    {
        if ($saved === null) {
            return;
        }
        if (! is_array($saved) || array_keys($saved) !== ['seat', 'picks'] || ! in_array($saved['seat'], [0, 1], true) || ! is_array($saved['picks'])
            || ! array_is_list($saved['picks']) || count($saved['picks']) > 256 || array_filter($saved['picks'], fn (mixed $pick) => ! is_int($pick) && ! (is_string($pick) && strlen($pick) <= 64)) !== []) {
            throw new GameException('Invalid saved choice of what is given up.');
        }
        $this->gives = $saved;
    }
}
