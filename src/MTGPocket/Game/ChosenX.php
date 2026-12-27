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

use MTGPocket\Game\Mana\ManaCost;

/**
 * The X a player chooses as they pay a cost (rule 107.3a): `{X}, {T}: …`,
 * `Remove X charge counters from CARDNAME: …`, `[−X]: …`, `As an additional
 * cost to cast CARDNAME, discard X cards.`, `you may pay {X}`.
 *
 * A cost that leaves an X says so itself, as {@see CostText} reads it: `{X}`
 * in its mana, `X` for how many an item takes, or a count `x` in what it
 * takes (`a card with mana value X`). Once X is chosen, {@see costWithX()}
 * puts the number there, and what is paid is an ordinary cost.
 *
 * @since 0.8.0
 */
trait ChosenX
{
    /** The most X can be. */
    public const int MOST_X = 20;

    /** Whether a cost leaves an X to the player who pays it. */
    public static function leavesX(array $cost): bool
    {
        return ($cost['loyalty'] ?? null) === '-X' || str_contains((string) ($cost['mana'] ?? ''), '{X}') || self::itemsLeaveX($cost['items'] ?? []);
    }

    /**
     * Whether things a cost has a player do leave an X.
     *
     * @param array[] $items
     * @param bool    $value Only whether one asks for an object by X, such as `an artifact with mana value X`: then not every X up to the most can be paid.
     */
    private static function itemsLeaveX(array $items, bool $value = false): bool
    {
        return array_filter($items, fn (array $item) => ($item['every'] ?? ! $value) && ($item['n'] ?? null) === 'X' || preg_match('/_#(?:\d+,\+,)?x\b/', $item['what'] ?? '') === 1) !== [];
    }

    /**
     * Things a cost has a player do, with X chosen.
     *
     * @param array[] $items
     *
     * @return array[]
     */
    private static function itemsWithX(array $items, int $x): array
    {
        return array_map(fn (array $item) => ! self::itemsLeaveX([$item]) ? $item : [
            'n' => $item['n'] === 'X' ? $x : $item['n'],
            'text' => (string) preg_replace('/\bX\b/', (string) $x, $item['text']),
        ] + (isset($item['what']) ? ['what' => self::kindsForX([$item['what']], $x)[0]] : []) + $item, $items);
    }

    /** A cost with X chosen. `x` stays, for what cares whether it had one, `xAs` is the only mana it can be paid with, and `xPays` what is paid X times. */
    private static function costWithX(array $cost, int $x): array
    {
        return self::leavesX($cost) ? ['x' => $x] + (isset($cost['mana']) ? ['mana' => str_replace('{X}', $x > 0 && isset($cost['xPays']) ? str_repeat($cost['xPays'], $x) : (isset($cost['xAs']) && $x > 0 ? str_repeat("{{$cost['xAs']}}", $x) : "{{$x}}"), $cost['mana'])] : [])
            + (isset($cost['items']) ? ['items' => self::itemsWithX($cost['items'], $x)] : [])
            + (($cost['loyalty'] ?? null) === '-X' ? ['loyalty' => -$x] : []) + $cost : $cost;
    }

    /** An ability with X chosen: its cost, and as many targets as `X target creatures` has. */
    private static function abilityWithX(array $ability, int $x): array
    {
        return self::leavesX($ability['cost']) ? ['cost' => self::costWithX($ability['cost'], $x), 'effects' => self::forX($ability['effects'], $x)] + $ability : $ability;
    }

    /**
     * Whether a player chooses an X for an ability.
     *
     * @param int $id
     * @param int $index Among the card's {@see CardDefinition::$activated}.
     *
     * @return bool
     */
    public function abilityLeavesX(int $id, int $index): bool
    {
        return self::leavesX($this->objects[$id]->definition()->activated[$index]['cost'] ?? []);
    }

    /**
     * Each X a player could choose for an ability now: it can be paid, and
     * there is something to target. 0 only when it does something.
     *
     * @param int      $seat
     * @param int      $id
     * @param int      $index
     * @param int|null $first How many to look for, from the lowest; null for all.
     *
     * @return int[]
     */
    public function abilityXs(int $seat, int $id, int $index, ?int $first = null): array
    {
        $object = $this->objects[$id];
        $ability = $object->definition()->activated[$index];
        $gaps = self::itemsLeaveX($ability['cost']['items'] ?? [], true);
        $found = $aimed = [];
        // `Remove all counters`: as many as there are.
        $most = array_column($ability['cost']['items'] ?? [], 'every') === [] ? self::MOST_X : max(self::MOST_X, array_sum($object->counters));
        // `X is the mana value of that card.`
        $only = $this->onlyX($seat, $id, $index);
        for ($x = $only ?? self::leastX($ability); $x <= ($only ?? $most) && ($first === null || count($found) < $first); $x++) {
            $with = self::abilityWithX($ability, $x);
            if (! $this->canPayApartFromMana($seat, $object, $with['cost']) || $this->abilityPayment($seat, $object, $with) === null) {
                if ($gaps) {
                    continue;
                }
                break;
            }
            if ($this->hasTargetsFor($seat, $id, $with['effects'], $x, $aimed)) {
                $found[] = $x;
            }
        }

        return $found;
    }

    /** The X an ability says that it has, if it does. */
    private function onlyX(int $seat, int $id, int $index): ?int
    {
        $says = $this->objects[$id]->definition()->activated[$index]['xIs'] ?? null;

        return $says === null ? null : max(0, $this->quantity($says, $this->objects[$id], $seat));
    }

    /**
     * Whether there is something to choose for each target of effects, and
     * enough different ones for `X target creatures`.
     *
     * @param int                $seat
     * @param int                $id
     * @param array[]            $effects With X chosen; see {@see forX()}.
     * @param int                $x
     * @param array<string, int> $known   How many can be chosen, by kind: the same for every X.
     *
     * @return bool
     */
    private function hasTargetsFor(int $seat, int $id, array $effects, int $x, array &$known): bool
    {
        $left = 0;
        $needed = [];
        foreach ($effects as $effect) {
            if (! isset($effect['target'])) {
                continue;
            }
            if ($left === 0) {
                $needed = [];
                $left = max(1, (int) ($effect['distinctTargets'] ?? 1));
            }
            $left--;
            $kind = self::kindsForX([$effect['target']], $x)[0];
            $needed[$kind] = ($needed[$kind] ?? 0) + 1;
            $known[$kind] ??= count($this->targetOptions($seat, $kind, null, $id));
            if ($known[$kind] < ($kind[0] === '?' ? 1 : $needed[$kind])) {
                return false;
            }
        }

        return self::agreeingClauses($effects) === [] || $this->goTogether($effects, array_map(fn (string $kind) => $this->targetOptions($seat, $kind, null, $id), self::kindsForX(self::targetKindsOf($effects), $x)));
    }

    /** The most X that can be paid for an ability and fits the targets chosen for it, for a player who did not say. */
    private function xForTargets(int $seat, int $id, int $index, array $targets): int
    {
        $xs = array_reverse($this->abilityXs($seat, $id, $index));
        $effects = $this->objects[$id]->definition()->activated[$index]['effects'];
        foreach ($xs as $x) {
            $kinds = self::kindsForX(self::targetKindsOf(self::forX($effects, $x)), $x);
            if (count($kinds) === count($targets) && array_filter($kinds, fn (string $kind, int $slot) => ! $this->isLegalTarget($kind, $targets[$slot], $seat, null, $this->objects[$id]), ARRAY_FILTER_USE_BOTH) === []) {
                return $x;
            }
        }

        return $xs[0] ?? 0;
    }

    /** The lowest X that does anything: 0 where a mana value or power is compared with it. */
    private static function leastX(array $ability): int
    {
        // `Craft with four or more …`
        $least = max([0, ...array_column($ability['cost']['items'] ?? [], 'least')]);

        return $least > 0 ? $least : (preg_match('/X can\'t be 0/', $ability['text'] ?? '') !== 1 && preg_match('/_#(?:[^"]*,)?x\b/', (string) json_encode([$ability['effects'] ?? $ability['then'] ?? [], $ability['cost']['items'] ?? $ability['items'] ?? []])) ? 0 : 1);
    }

    /** Whether a player can pay what a cost with its X chosen asks for besides mana. */
    private function canPayApartFromMana(int $seat, GameObject $object, array $cost): bool
    {
        $cost = $this->loyaltyCost($seat, $cost);

        return ! (($cost['loyalty'] ?? 0) < 0 && $object->counter('loyalty') < -$cost['loyalty'])
            && $this->costPlan($seat, $object, $cost['items'] ?? [], self::givesUpItself($cost)) !== null;
    }

    /**
     * Each X a player could choose for `you may pay {X}. If you do, …` as it
     * resolves: with it, what was targeted is still what it says.
     *
     * @param array       $effect An `optional_cost`.
     * @param string|null $target
     *
     * @return int[]
     */
    private function optionalXs(int $seat, GameObject $source, array $effect, ?string $target): array
    {
        $kind = $target === null ? null : $effect['target'] ?? null;
        $found = [];
        $most = isset($effect['mostX']) ? min(self::MOST_X, $this->quantity($effect['mostX'], $source, $seat)) : self::MOST_X;
        for ($x = self::leastX($effect); $x <= $most; $x++) {
            if ($this->canPayChoice($seat, $source, self::costWithX($effect, $x))
                && ($kind === null || ($now = self::kindsForX([$kind], $x)[0]) === $kind || $this->isLegalTarget($now, $target, $seat, null, $source))) {
                $found[] = $x;
            }
        }

        return $found;
    }

    /** The kinds of target effects need as a triggered ability goes on the stack: an X that is paid only as it resolves can still be anything. */
    private static function kindsBeforeX(array $effects, int $x): array
    {
        $kinds = [];
        foreach ($effects as $effect) {
            if (isset($effect['target'])) {
                $later = $effect['type'] === 'optional_cost' && self::leavesX($effect);
                $kinds[] = self::kindsForX([$effect['target']], $later ? self::MOST_X : $x, $later)[0];
            }
        }

        return $kinds;
    }

    /**
     * Whether a player chooses an X as they cast a card a given way.
     *
     * @param CardDefinition $card
     * @param string|array   $how  See {@see plays()}.
     *
     * @return bool
     */
    public static function castLeavesX(CardDefinition $card, string|array $how): bool
    {
        $card = self::faceOf($card, $how);
        if (in_array($how, self::SPECIAL_PLAYS, true)) {
            return str_contains(self::specialCost($card, $how), '{X}');
        }
        $options = self::castOptions($how);

        return ManaCost::parse(self::castCost($card, $options))->xCount > 0 || self::itemsLeaveX(self::itemsToCast($card, $options));
    }

    /** The lowest X a card can be cast with: `X can't be 0.`, or only `If you cast this spell this way`, with flashback. */
    private static function leastXToCast(CardDefinition $card, bool $flashback): int
    {
        return preg_match($flashback ? '/^Flashback\b[^\n]*\bX can\'t be 0\.|^[^:\n—]+\. X can\'t be 0\.$/m' : '/^[^:\n—]+\. X can\'t be 0\.$/m', $card->text);
    }

    /** The highest X a card can be cast with: `X can't be greater than the number of players in the game.` */
    private function mostXToCast(int $seat, GameObject $object): int
    {
        $most = array_map(fn (string $limit) => $this->quantity(substr($limit, 7), $object, $seat), preg_grep('/^most x /', $object->printed()->keywords) ?: []);

        return min([self::MOST_X, ...$most]);
    }

    /** The mana cost of what else can be done with a card and may have an X: cycling and suspend. */
    private static function specialCost(CardDefinition $card, string $how): string
    {
        return (string) match ($how) {
            'cycle' => $card->cycling,
            'suspend' => $card->altCosts['suspend'] ?? '',
            default => '',
        };
    }

    /**
     * What cycling or suspending a card costs with an X chosen, or with the most that can be paid.
     *
     * @throws GameException
     *
     * @return array{0: string, 1: int} The mana, and X.
     */
    private function specialWithX(int $seat, int $id, string $how, ?int $x): array
    {
        $card = $this->objects[$id]->printed();
        if (! self::castLeavesX($card, $how)) {
            return $x === null || $x === 0 ? [self::specialCost($card, $how), 0] : throw new GameException("{$card->name} has no X to choose.");
        }
        $xs = $this->castXs($seat, $id, $how);
        $x ??= $xs === [] ? 0 : max($xs);
        if (! in_array($x, $xs, true)) {
            throw new GameException("You cannot pay ".self::specialCost($card, $how)." with X = {$x}.");
        }

        return [str_replace('{X}', "{{$x}}", self::specialCost($card, $how)), $x];
    }

    /** Whether a card costs less for each object that its cost with an X takes: then more can be paid where less can't. */
    private static function cheaperByX(CardDefinition $card): bool
    {
        return preg_grep('/^costs \d+ less for each x$/', $card->keywords) !== [];
    }

    /** Whether what a spell targets, cast this way, depends on its X: `X target creatures`, `target creature with mana value X`. */
    private static function aimsByX(CardDefinition $card, array $options): bool
    {
        return ! $options['faceDown'] && ! $options['bestowed'] && $card->aura === null && ! in_array($options['alt'], ['overload', 'mutate'], true)
            && preg_match('/"distinctTargets":"X"(?!,"targets")|"target":"[^"]*_#(?:[^"]*,)?x\b/', (string) json_encode($card->spellEffects($options['modes'], $options['kicked']))) === 1;
    }

    /**
     * Each X a player could pay for a card, up to a limit, with enough for it to target.
     *
     * @param int          $seat
     * @param int          $id
     * @param string|array $how
     * @param int          $limit
     *
     * @return int[]
     */
    public function castXs(int $seat, int $id, string|array $how = '', int $limit = self::MOST_X): array
    {
        if (in_array($how, self::SPECIAL_PLAYS, true)) {
            $cost = self::specialCost($this->objects[$id]->printed(), $how);

            // `Suspend X—{X}{W}{W}. X can't be 0.`
            return array_values(array_filter(range($how === 'suspend' ? 1 : 0, $limit), fn (int $x) => $this->payFor($seat, str_replace('{X}', "{{$x}}", $cost)) !== null));
        }
        $options = self::castOptions($how);
        if ($this->objects[$id]->face === null && isset($this->objects[$id]->printed()->faces[$options['face']])) {
            return $this->withFace($id, $options['face'], fn () => $this->castXs($seat, $id, $options, $limit));
        }
        $gaps = self::cheaperByX($this->objects[$id]->printed()) || self::itemsLeaveX(self::itemsToCast($this->objects[$id]->printed(), $options), true);
        $aims = self::aimsByX($this->objects[$id]->printed(), $options);
        $found = $aimed = [];
        $limit = min($limit, $this->mostXToCast($seat, $this->objects[$id]));
        for ($x = self::leastXToCast($this->objects[$id]->printed(), $options['flashback']); $x <= $limit; $x++) {
            if ($this->costPlan($seat, $this->objects[$id], $this->castItems($seat, $this->objects[$id], $options, $x)) !== null && $this->paymentFor($seat, $id, $x, $options) !== null) {
                if (! $aims || $this->hasTargetsFor($seat, $id, self::effectsCast($this->objects[$id]->printed(), $options, $x), $x, $aimed)) {
                    $found[] = $x;
                }
            } elseif (! $gaps) {
                break;
            }
        }

        return $found;
    }
}
