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

/**
 * Curated hand-authored IR overrides for iconic Modern & CR 613 staples whose
 * continuous-effect layers, dependencies, or multi-part abilities benefit from
 * explicit, schema-validated IR definitions.
 *
 * Keyed by canonical card name; merged by {@see \MTGPocket\Game\IR\CardIrCompiler}.
 */
return [
    'Blood Moon' => [
        'overrideSource' => 'config/card-ir-overrides.php#blood-moon',
        'staticEffects' => [
            [
                'kind' => 'type_change',
                'layer' => 4,
                'selector' => 'land&not:basic',
                'setSubtypes' => ['Mountain'],
                'removesNonBasicAbilities' => true,
            ],
        ],
        'unsupported' => [],
    ],
    'Urborg, Tomb of Yawgmoth' => [
        'overrideSource' => 'config/card-ir-overrides.php#urborg-tomb-of-yawgmoth',
        'staticEffects' => [
            [
                'kind' => 'type_change',
                'layer' => 4,
                'selector' => 'land',
                'addSubtypes' => ['Swamp'],
                'inAddition' => true,
            ],
        ],
        'unsupported' => [],
    ],
    'Magus of the Moon' => [
        'overrideSource' => 'config/card-ir-overrides.php#magus-of-the-moon',
        'staticEffects' => [
            [
                'kind' => 'type_change',
                'layer' => 4,
                'selector' => 'land&not:basic',
                'setSubtypes' => ['Mountain'],
                'removesNonBasicAbilities' => true,
            ],
        ],
        'unsupported' => [],
    ],
    'Dress Down' => [
        'overrideSource' => 'config/card-ir-overrides.php#dress-down',
        'keywords' => ['flash'],
        'staticEffects' => [
            [
                'kind' => 'ability_remove',
                'layer' => 6,
                'selector' => 'creature',
                'losesAllAbilities' => true,
            ],
        ],
        'triggeredAbilities' => [
            [
                'event' => 'enters',
                'text' => 'When Dress Down enters, draw a card.',
                'effects' => [['type' => 'draw', 'amount' => 1]],
            ],
            [
                'event' => 'end_step',
                'text' => 'At the beginning of the end step, sacrifice Dress Down.',
                'effects' => [['type' => 'sacrifice', 'self' => true]],
            ],
        ],
        'unsupported' => [],
    ],
    'Humility' => [
        'overrideSource' => 'config/card-ir-overrides.php#humility',
        'staticEffects' => [
            [
                'kind' => 'ability_remove',
                'layer' => 6,
                'selector' => 'creature',
                'losesAllAbilities' => true,
            ],
            [
                'kind' => 'base_pt',
                'layer' => 7,
                'sublayer' => '7b',
                'selector' => 'creature',
                'power' => 1,
                'toughness' => 1,
            ],
        ],
        'unsupported' => [],
    ],
    'Opalescence' => [
        'overrideSource' => 'config/card-ir-overrides.php#opalescence',
        'staticEffects' => [
            [
                'kind' => 'type_change',
                'layer' => 4,
                'selector' => 'enchantment&other&not:sub:Aura',
                'addTypes' => ['Creature'],
                'inAddition' => true,
            ],
            [
                'kind' => 'base_pt',
                'layer' => 7,
                'sublayer' => '7b',
                'selector' => 'enchantment&other&not:sub:Aura',
                'power' => '#own_mv',
                'toughness' => '#own_mv',
            ],
        ],
        'unsupported' => [],
    ],
    'Dryad of the Ilysian Grove' => [
        'overrideSource' => 'config/card-ir-overrides.php#dryad-of-the-ilysian-grove',
        'keywords' => ['additional land'],
        'staticEffects' => [
            [
                'kind' => 'type_change',
                'layer' => 4,
                'selector' => 'land&you',
                'addSubtypes' => ['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'],
                'inAddition' => true,
            ],
        ],
        'unsupported' => [],
    ],
    "Painter's Servant" => [
        'overrideSource' => 'config/card-ir-overrides.php#painters-servant',
        'staticEffects' => [
            [
                'kind' => 'as_enters_choice',
                'choice' => 'color',
            ],
            [
                'kind' => 'color_change',
                'layer' => 5,
                'selector' => 'any_zone',
                'addColor' => '#chosen',
                'inAddition' => true,
            ],
        ],
        'unsupported' => [],
    ],
    'Murktide Regent' => [
        'overrideSource' => 'config/card-ir-overrides.php#murktide-regent',
        'keywords' => ['delve', 'flying'],
        'staticEffects' => [
            [
                'kind' => 'enters_with_counters',
                'counterKind' => '+1/+1',
                'count' => 'exiled_instant_or_sorcery_for_cast',
            ],
        ],
        'triggeredAbilities' => [
            [
                'event' => 'card_leaves_your_graveyard',
                'filter' => 'instant|sorcery',
                'text' => 'Whenever an instant or sorcery card leaves your graveyard, put a +1/+1 counter on Murktide Regent.',
                'effects' => [['type' => 'counters', 'self' => true, 'kind' => '+1/+1', 'amount' => 1]],
            ],
        ],
        'unsupported' => [],
    ],
    'Yawgmoth, Thran Physician' => [
        'overrideSource' => 'config/card-ir-overrides.php#yawgmoth-thran-physician',
        'keywords' => ['protection from humans'],
        'activatedAbilities' => [
            [
                'cost' => ['life' => 1, 'sacrifice' => 'creature&you&other'],
                'text' => 'Pay 1 life, Sacrifice another creature: Put a -1/-1 counter on up to one target creature and draw a card.',
                'effects' => [
                    ['type' => 'counters', 'kind' => '-1/-1', 'amount' => 1, 'target' => '?creature'],
                    ['type' => 'draw', 'amount' => 1],
                ],
            ],
            [
                'cost' => ['mana' => '{B}{B}', 'discard' => 1],
                'text' => '{B}{B}, Discard a card: Proliferate.',
                'effects' => [
                    ['type' => 'proliferate', 'amount' => 1],
                ],
            ],
        ],
        'unsupported' => [],
    ],
];
