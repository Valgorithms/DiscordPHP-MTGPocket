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

namespace MTGPocket\Game\Effects;

use MTGPocket\Game\GameObject;

/**
 * One effect being applied: what it says, who controls it and what it affects.
 *
 * {@see \MTGPocket\Game\Game::applyEffect()} works these out once, so the
 * method of an effect type only does what is particular to that type.
 *
 * @since 0.8.0
 */
final class EffectContext
{
    /**
     * @param array           $effect            See {@see \MTGPocket\Game\TextParser::effect()}.
     * @param GameObject      $source            The spell, or the source of the ability.
     * @param GameObject|null $self              The source, while it is still the same permanent.
     * @param int             $controller        Seat of the spell's or ability's controller.
     * @param int             $x                 The chosen X.
     * @param string|null     $target            `p:SEAT`, `o:ID…` or `s:ID`, or null.
     * @param int|null        $sourceIncarnation Resolving source identity, retained through nested effects.
     * @param int             $amount            The effect's `amount`, counted as it resolves.
     * @param int[]           $opponents         Seats of the controller's opponents.
     * @param GameObject|null $affected          The one object the effect names, if it still exists.
     */
    public function __construct(
        public array $effect,
        public readonly GameObject $source,
        public readonly ?GameObject $self,
        public readonly int $controller,
        public readonly int $x,
        public readonly ?string $target,
        public readonly ?int $sourceIncarnation,
        public int $amount,
        public readonly array $opponents,
        public readonly ?GameObject $affected,
    ) {
    }
}
