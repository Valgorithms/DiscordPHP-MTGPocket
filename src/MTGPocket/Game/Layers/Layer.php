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

namespace MTGPocket\Game\Layers;

/**
 * The Comprehensive Rules 613 continuous-effect layers and power/toughness
 * sublayers (CR 613.1a–g and CR 613.4a–d), ordered strictly by numeric value.
 *
 * @since 0.9.0
 */
enum Layer: int
{
    /** Layer 1: Copy effects and face-down status (CR 613.1a). */
    case Copy = 10;

    /** Layer 2: Control-changing effects (CR 613.1b). */
    case Control = 20;

    /** Layer 3: Text-changing effects (CR 613.1c). */
    case Text = 30;

    /** Layer 4: Type-changing effects (CR 613.1d). */
    case Type = 40;

    /** Layer 5: Color-changing effects (CR 613.1e). */
    case Color = 50;

    /** Layer 6: Ability-adding, ability-removing, and "can't have" effects (CR 613.1f). */
    case Ability = 60;

    /** Layer 7a: Characteristic-defining abilities that define power and/or toughness (CR 613.4a). */
    case PtCda = 71;

    /** Layer 7b: Effects that set power and/or toughness to a specific number or value (CR 613.4b). */
    case PtSet = 72;

    /** Layer 7c: Effects and counters that modify power and/or toughness without setting them (CR 613.4c). */
    case PtModify = 73;

    /** Layer 7d: Effects that switch a creature's power and toughness (CR 613.4d). */
    case PtSwitch = 74;

    /**
     * All layers and sublayers in strict CR 613 evaluation order.
     *
     * @return list<self>
     */
    public static function ordered(): array
    {
        return self::cases();
    }

    /**
     * Whether this layer is one of the Layer 7 power/toughness sublayers.
     *
     * @return bool
     */
    public function isPowerToughness(): bool
    {
        return $this->value >= 71;
    }

    /**
     * Human-readable CR label for diagnostics and test output.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::Copy => 'Layer 1 (Copy)',
            self::Control => 'Layer 2 (Control)',
            self::Text => 'Layer 3 (Text)',
            self::Type => 'Layer 4 (Type)',
            self::Color => 'Layer 5 (Color)',
            self::Ability => 'Layer 6 (Ability)',
            self::PtCda => 'Layer 7a (P/T CDA)',
            self::PtSet => 'Layer 7b (P/T Set)',
            self::PtModify => 'Layer 7c (P/T Modify)',
            self::PtSwitch => 'Layer 7d (P/T Switch)',
        };
    }
}
