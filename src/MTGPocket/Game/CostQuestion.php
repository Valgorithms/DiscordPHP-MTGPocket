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
 * What a payment stops at when it is only tried out: something its player can
 * choose and has not chosen yet. See {@see Giving}.
 */
final class CostQuestion extends \RuntimeException
{
    /**
     * @param string                $deed What is done with it: `sacrifice`, `discard`, `exile`, …; `way` for one of several ways to pay.
     * @param int[]                 $from The objects to choose from, what is worth least first.
     * @param int                   $min
     * @param int                   $max
     * @param string                $need What they have to come to together: `total power 3 or more`.
     * @param array<string, string> $ways What is said of each way to pay, by its answer.
     */
    public function __construct(
        public readonly string $deed,
        public readonly array $from,
        public readonly int $min = 1,
        public readonly int $max = 1,
        public readonly string $need = '',
        public readonly array $ways = [],
    ) {
        parent::__construct("Choose what to {$deed}.");
    }

    /** @return array{deed: string, from: int[], min: int, max: int, need: string, ways: array<string, string>} */
    public function toArray(): array
    {
        return ['deed' => $this->deed, 'from' => $this->from, 'min' => $this->min, 'max' => $this->max, 'need' => $this->need, 'ways' => $this->ways];
    }
}
