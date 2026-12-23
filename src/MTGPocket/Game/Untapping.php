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
 * The untap step (rule 502): what untaps, and what its player chooses when
 * something may stay tapped (`You may choose not to untap CARDNAME during your
 * untap step.`) or only so many of something can untap (`Players can't untap
 * more than one creature during their untap steps.`, the standing rule
 * `untaps few WHO N {selector}` of {@see StandingText}).
 *
 * The choice is one of {@see OwnChoices}, with `few` for the limits, each the
 * permanents it is about and how many of them can untap, and `free` for what
 * doesn't have to untap although it can.
 *
 * @since 0.8.0
 */
trait Untapping
{
    /** Untaps what the player whose turn it is controls, or asks them what to untap; {@see settle()} goes on with the next step. */
    private function untapsAll(): void
    {
        $held = $this->heldDown($this->active);
        $untaps = [];
        foreach ($this->permanents($this->active) as $object) {
            $object->sick = false;
            if ($object->frozen || in_array($object->id, $held, true)) {
                $object->frozen = false;
            } elseif ($object->tapped && ! $this->hasKeyword($object, "doesn't untap") && ! $this->hasKeyword($object, "can't become untapped")) {
                $untaps[$object->id] = $object;
            }
        }
        $few = $this->untapsFew($untaps);
        $free = array_keys(array_filter($untaps, fn (GameObject $o) => $this->hasKeyword($o, 'may not untap')));
        $asked = array_values(array_unique([...$free, ...array_merge(...array_column($few, 0))]));
        foreach ($untaps as $id => $object) {
            if (! in_array($id, $asked, true)) {
                $this->setTappedByEffect($object, false);
            }
        }
        $this->untapAlong();
        if ($asked === []) {
            return;
        }
        $source = $untaps[$asked[0]];
        $most = min([count($asked), ...array_map(fn (array $limit) => count($asked) - count($limit[0]) + $limit[1], $few)]);
        $group = [
            'seat' => $this->active, 'cards' => $asked, 'incarnations' => array_combine($asked, array_map(fn (int $id) => $untaps[$id]->incarnation, $asked)),
            'count' => $most, 'least' => 0, 'selected' => $most === 0 ? [] : null, 'few' => $few, 'free' => $free,
        ];
        $item = [
            'id' => 0, 'object' => $source->id, 'incarnation' => $source->incarnation, 'controller' => $this->active, 'x' => 0, 'targets' => [],
            'kind' => 'ability', 'effects' => [], 'kinds' => [], 'label' => $source->name(), 'quiet' => true,
        ];
        $this->advanceOwnChoices([$group], ['do' => 'untap'], ['item' => $item, 'steps' => [], 'self' => null, 'followed' => []]);
    }

    /**
     * The limits on what can untap that keep anything tapped now.
     *
     * @param array<int, GameObject> $untaps What would untap, by its number.
     *
     * @return array<int, array{0: int[], 1: int}>
     */
    private function untapsFew(array $untaps): array
    {
        $few = [];
        foreach ($this->standing('untaps few') as [$ruler, $rule]) {
            [$who, $n, $which] = explode(' ', $rule, 3);
            if ($who !== 'any' && $who !== ($ruler->controller === $this->active ? 'you' : 'opp')) {
                continue;
            }
            $ids = array_keys(array_filter($untaps, fn (GameObject $o) => $this->selects($o, Selector::group($which), $ruler->controller, $ruler)));
            if (count($ids) > (int) $n) {
                $few[] = [$ids, (int) $n];
            }
        }

        return $few;
    }

    /**
     * Whether no more of anything is chosen than can untap.
     *
     * @param array<int, array{0: int[], 1: int}> $few
     * @param int[]                               $ids
     *
     * @return bool
     */
    public static function fitsFew(array $few, array $ids): bool
    {
        return array_filter($few, fn (array $limit) => count(array_intersect($ids, $limit[0])) > $limit[1]) === [];
    }

    /** Why a player can't untap just these: too many of something, or one stays tapped that has to untap. */
    private function whyNotUntapped(array $group, array $ids): ?string
    {
        if (! self::fitsFew($group['few'], $ids)) {
            return 'That is more than can untap.';
        }
        foreach (array_diff($group['cards'], $group['free'], $ids) as $id) {
            if (self::fitsFew($group['few'], [...$ids, $id])) {
                return "{$this->objects[$id]->name()} can untap as well, and has to.";
            }
        }

        return null;
    }

    /** Whether the limits of a saved choice are what they should be. */
    private static function areLimits(mixed $few): bool
    {
        return is_array($few) && array_is_list($few) && array_filter($few, fn (mixed $limit) => ! is_array($limit) || ! array_is_list($limit) || count($limit) !== 2 || ! self::areIds($limit[0]) || ! is_int($limit[1]) || $limit[1] < 0) === [];
    }
}
