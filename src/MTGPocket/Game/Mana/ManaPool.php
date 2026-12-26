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

namespace MTGPocket\Game\Mana;

/**
 * The mana a player has floating (rule 106.4). It empties at the end of
 * every step and phase.
 *
 * @since 0.3.0
 */
final class ManaPool
{
    /**
     * @var array<string, int> Type => amount, for each of {@see ManaCost::TYPES}.
     */
    private array $mana;

    /**
     * @var array<int, array{type: string, amount: int, only: string[]|null, riders: array[], source: int, stays: bool}>
     *      Mana that can only be spent on some things, does something to the spell it is spent on, is from a snow source, or does not go away as a step ends.
     */
    private array $limited = [];

    /** @var array<string, int> How much of each type a snow source made, in what {@see usable()} says can be spent. */
    private array $snow = [];

    /** @var array<string, int> How much of each type can't pay for generic mana, in the same. */
    private array $strict = [];

    /**
     * @param array<string, int> $mana
     */
    public function __construct(array $mana = [])
    {
        $this->mana = array_fill_keys(ManaCost::TYPES, 0);
        foreach ($mana as $type => $amount) {
            $this->add((string) $type, (int) $amount);
        }
    }

    /**
     * @param string $type   One of {@see ManaCost::TYPES}.
     * @param int    $amount
     *
     * @return void
     */
    public function add(string $type, int $amount = 1): void
    {
        if (! isset($this->mana[$type]) || $amount < 0) {
            throw new \InvalidArgumentException("Cannot add {$amount} {$type} mana.");
        }
        $this->mana[$type] += $amount;
    }

    /**
     * @param string $type
     * @param int    $amount
     *
     * @return void
     */
    public function remove(string $type, int $amount = 1): void
    {
        if (($this->mana[$type] ?? 0) < $amount) {
            throw new \LogicException("The pool has no {$amount} {$type} mana.");
        }
        $this->mana[$type] -= $amount;
    }

    /**
     * Adds mana that is not like any other.
     *
     * @param string        $type
     * @param int           $amount
     * @param int           $source What made it.
     * @param string[]|null $only   What it can be spent on, null for anything.
     * @param array[]       $riders What it does to a spell it is spent on.
     * @param bool          $stays  Whether it stays until the turn ends.
     *
     * @return void
     */
    public function addLimited(string $type, int $amount, int $source, ?array $only = null, array $riders = [], bool $stays = false): void
    {
        if (! isset($this->mana[$type]) || $amount < 0) {
            throw new \InvalidArgumentException("Cannot add {$amount} {$type} mana.");
        }
        if ($amount > 0) {
            $this->limited[] = ['type' => $type, 'amount' => $amount, 'only' => $only, 'riders' => $riders, 'source' => $source, 'stays' => $stays];
        }
    }

    /** @return array<int, array{type: string, amount: int, only: string[]|null, riders: array[], source: int, stays: bool}> */
    public function limited(): array
    {
        return $this->limited;
    }

    /**
     * Takes limited mana, how much from each.
     *
     * @param array<int, int> $amounts By index in {@see limited()}.
     *
     * @return void
     */
    public function removeLimited(array $amounts): void
    {
        foreach ($amounts as $index => $amount) {
            if (($this->limited[$index]['amount'] ?? 0) < $amount) {
                throw new \LogicException('The pool has no such mana.');
            }
            $this->limited[$index]['amount'] -= $amount;
        }
        $this->limited = array_values(array_filter($this->limited, fn (array $mana) => $mana['amount'] > 0));
    }

    /**
     * The mana here that can be spent on something.
     *
     * @param callable(array): bool      $fits Whether limited mana can.
     * @param callable(array): bool|null $snow Whether that is from a snow source.
     *
     * @return self
     */
    public function usable(callable $fits, ?callable $snow = null): self
    {
        $usable = new self($this->mana);
        foreach ($this->limited as $mana) {
            if ($fits($mana)) {
                $usable->add($mana['type'], $mana['amount']);
                if (in_array('symbols', $mana['only'] ?? [], true)) {
                    $usable->strict[$mana['type']] = $usable->strict($mana['type']) + $mana['amount'];
                }
                if ($snow !== null && $snow($mana)) {
                    $usable->snow[$mana['type']] = $usable->snow($mana['type']) + $mana['amount'];
                }
            }
        }

        return $usable;
    }

    /** How much mana of a type is from a snow source, of what {@see usable()} found. */
    public function snow(string $type): int
    {
        return $this->snow[$type] ?? 0;
    }

    /** How much mana of a type can't pay for generic mana, of what {@see usable()} found. */
    public function strict(string $type): int
    {
        return $this->strict[$type] ?? 0;
    }

    /**
     * Where an amount of each type is taken from, limited mana first.
     *
     * @param array<string, int>    $amounts
     * @param callable(array): bool $fits
     * @param array<string, int>    $snow    How much of each type has to be from a snow source.
     * @param callable|null         $isSnow  Whether limited mana is.
     * @param array<string, int>    $symbols How much of each type is not for generic mana.
     *
     * @return array{0: array<string, int>, 1: array<int, int>} From the rest, and from the limited by index.
     */
    public function split(array $amounts, callable $fits, array $snow = [], ?callable $isSnow = null, array $symbols = []): array
    {
        $limited = [];
        foreach ($snow === [] || $isSnow === null ? [] : $this->limited as $index => $mana) {
            $taken = min($mana['amount'], $snow[$mana['type']] ?? 0);
            if ($taken > 0 && $isSnow($mana) && $fits($mana)) {
                $limited[$index] = $taken;
                $amounts[$mana['type']] -= $taken;
                $snow[$mana['type']] -= $taken;
            }
        }
        foreach ($this->limited as $index => $mana) {
            $taken = min($mana['amount'] - ($limited[$index] ?? 0), $amounts[$mana['type']] ?? 0);
            if (in_array('symbols', $mana['only'] ?? [], true)) {
                $taken = min($taken, $symbols[$mana['type']] ?? 0);
                $symbols[$mana['type']] = ($symbols[$mana['type']] ?? 0) - $taken;
            }
            if ($taken > 0 && $fits($mana)) {
                $limited[$index] = ($limited[$index] ?? 0) + $taken;
                $amounts[$mana['type']] -= $taken;
            }
        }

        return [array_filter($amounts), $limited];
    }

    /**
     * @param string $type
     *
     * @return int
     */
    public function get(string $type): int
    {
        return $this->mana[$type] ?? 0;
    }

    /**
     * @return int
     */
    public function total(): int
    {
        return array_sum($this->mana) + array_sum(array_column($this->limited, 'amount'));
    }

    /**
     * Empties the pool, as a step ends.
     *
     * @param bool        $turn    Whether the turn ends, and with it mana that stays.
     * @param string[]    $stays   Types of mana that stay even so.
     * @param string|null $becomes What the rest becomes instead of going away.
     *
     * @return void
     */
    public function empty(bool $turn = true, array $stays = [], ?string $becomes = null): void
    {
        foreach (array_diff(ManaCost::TYPES, $stays) as $type) {
            $amount = $this->mana[$type];
            $this->mana[$type] = 0;
            if ($becomes !== null) {
                $this->mana[$becomes] += $amount;
            }
        }
        $left = [];
        foreach ($this->limited as $mana) {
            if (in_array($mana['type'], $stays, true) || $mana['stays'] && ! $turn) {
                $left[] = $mana;
            } elseif ($becomes !== null) {
                $left[] = ['type' => $becomes] + $mana;
            }
        }
        $this->limited = $left;
    }

    /** @return array<string, int> How much there is of each type. */
    public function amounts(): array
    {
        $amounts = $this->mana;
        foreach ($this->limited as $mana) {
            $amounts[$mana['type']] += $mana['amount'];
        }

        return $amounts;
    }

    /**
     * @return array<string, int|array[]> Only the types there is some of, and `limited`.
     */
    public function toArray(): array
    {
        return array_filter($this->mana) + ($this->limited === [] ? [] : ['limited' => $this->limited]);
    }

    /**
     * The pool a saved game had.
     *
     * @param array<string, mixed> $data See {@see toArray()}.
     *
     * @throws \InvalidArgumentException
     *
     * @return self
     */
    public static function fromArray(array $data): self
    {
        $pool = new self(array_diff_key($data, ['limited' => true]));
        foreach ((array) ($data['limited'] ?? []) as $mana) {
            if (! is_array($mana) || ! is_string($mana['type'] ?? null) || ! is_int($mana['amount'] ?? null) || ! is_int($mana['source'] ?? null)
                || ! is_array($mana['only'] ?? []) || ! is_array($mana['riders'] ?? null) || ! is_bool($mana['stays'] ?? null)) {
                throw new \InvalidArgumentException('Invalid saved mana.');
            }
            $pool->addLimited($mana['type'], $mana['amount'], $mana['source'], $mana['only'] ?? null, $mana['riders'], $mana['stays']);
        }

        return $pool;
    }

    /**
     * The pool as mana symbols, e.g. `{G}{G}{C}`.
     *
     * @return string
     */
    public function __toString(): string
    {
        $text = '';
        foreach ($this->mana as $type => $amount) {
            $text .= str_repeat('{'.$type.'}', $amount);
        }
        foreach ($this->limited as $mana) {
            $text .= str_repeat('{'.$mana['type'].'}', $mana['amount']).($mana['only'] === null ? '' : '*');
        }

        return $text;
    }
}
