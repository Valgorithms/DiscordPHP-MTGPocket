<?php

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

declare(strict_types=1);

namespace MTGPocket\Game;

use MTGPocket\Game\Effects\EffectContext;

/**
 * Flips coins and rolls dice (rules 705 and 706), with the seed of the game,
 * and tells what came of it. What they are for is read by {@see ChanceText}.
 *
 * A player who flips a coin always calls heads: that wins as often as tails.
 *
 * @since 0.8.0
 */
trait Chance
{
    /** `flip`: so many coins, one for each of some objects, or until one is lost. */
    private function effectFlip(EffectContext $fx): void
    {
        $flip = $fx->effect;
        $seat = $fx->controller;
        $faces = $flip['faces'] ?? [];
        if (isset($flip['said'])) {
            $faces[] = $flip['said'];
        } elseif (isset($flip['all'])) {
            $flip['for'] = array_map(fn (GameObject $object) => $object->id, array_values($this->selected(Selector::group($flip['all']), $seat, $fx->source)));
        }
        // Which way the first coins of a turn come up may be known.
        $flip['won'] ??= $this->hasLuck($seat, 'first flips are won') && array_filter($this->happened, fn (array $fact) => in_array($fact[0], ['heads', 'tails'], true) && $fact[1] === $seat) === [];
        $n = isset($flip['for']) ? count($flip['for']) : $fx->amount;
        while (isset($flip['until']) ? ! in_array('tails', $faces, true) : count($faces) < $n) {
            $sure = $flip['won'] && (! isset($flip['until']) || $faces === []);
            $came = [];
            for ($coin = 0; $coin < 2 ** min(4, $this->hasLuck($seat, 'flips one more')); $coin++) {
                $came[] = $sure || $this->random()->getInt(0, 1) === 1 ? 'heads' : 'tails';
            }
            if (count(array_unique($came)) > 1) {
                // They ignore the others, whichever they want.
                $this->askForWord($seat, $fx->source, 'coin', ['heads', 'tails'], ['faces' => $faces] + array_diff_key($flip, ['said' => true]));

                return;
            }
            $faces[] = $came[0];
        }
        $this->flipped($seat, $fx->source, $faces, isset($flip['show']), $flip['for'] ?? []);
    }

    /**
     * Writes down and tells how coins came up.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param string[]   $faces  `heads` or `tails` for each.
     * @param bool       $show   Whether nobody wins or loses them (rule 705.2).
     * @param int[]      $for    The objects they are flipped for, if any.
     *
     * @return void
     */
    private function flipped(int $seat, GameObject $source, array $faces, bool $show, array $for): void
    {
        if ($faces === []) {
            return;
        }
        $won = count(array_keys($faces, 'heads', true));
        $this->log("{$this->players[$seat]->name} flips ".(count($faces) === 1 ? 'a coin' : count($faces).' coins')." for {$source->name()}: ".implode(', ', $faces).($show ? '' : ' ('.($faces === ['heads'] ? 'won' : ($faces === ['tails'] ? 'lost' : "{$won} won")).')').'.', $seat);
        foreach ($faces as $i => $face) {
            isset($for[$i]) ? $this->happens($face, $seat, $this->objects[$for[$i]]) : $this->happened[] = [$face, $seat, 1, ''];
            if (! $show) {
                $this->happened[] = [$face === 'heads' ? 'won_flip' : 'lost_flip', $seat, 1, ''];
                $this->tell('did:flipped', $seat, null, ['how' => [$face === 'heads' ? 'win' : 'lose']]);
            }
        }
    }

    /** `guess`: an opponent says whether something is so, and it is written down whether they were right. */
    private function effectGuess(EffectContext $fx): void
    {
        $seat = $this->opponent($fx->controller);
        if (! isset($fx->effect['said'])) {
            if (! isset($fx->effect['target']) || $fx->target !== null) {
                $this->askForWord($seat, $fx->source, 'guess', ['yes', 'no'], $fx->effect);
            }

            return;
        }
        $right = $this->conditionMet($fx->effect['is'], $fx->source, $fx->controller) === ($fx->effect['said'] === 'yes');
        $this->happened[] = [$right ? 'guessed_right' : 'guessed_wrong', $seat, 1, ''];
    }

    /** `roll`: one die, of which the highest counts when more are rolled. */
    private function effectRoll(EffectContext $fx): void
    {
        $seat = $fx->controller;
        $rolls = [];
        for ($die = 0; $die <= $this->hasLuck($seat, 'rolls one more'); $die++) {
            $rolls[] = $this->random()->getInt(1, $fx->effect['sides']);
        }
        $natural = max($rolls);
        $result = max(0, $natural - (int) ($fx->effect['less'] ?? 0));
        $this->log("{$this->players[$seat]->name} rolls ".(count($rolls) > 1 ? implode(', ', $rolls).' and keeps ' : '')."{$natural} on a d{$fx->effect['sides']} for {$fx->source->name()}".($result === $natural ? '' : ", which makes {$result}").'.', $seat);
        $this->happened[] = ['rolled', $seat, $result, ''];
        $this->tell('did:rolled', $seat, null, ['amount' => $result, 'how' => $natural === 20 ? ['natural 20'] : []]);
    }

    /** How many permanents of a player change how they flip or roll; see {@see ChanceText::LUCK}. */
    private function hasLuck(int $seat, string $how): int
    {
        return count(array_filter($this->permanents($seat), fn (GameObject $object) => $this->hasKeyword($object, $how)));
    }
}
