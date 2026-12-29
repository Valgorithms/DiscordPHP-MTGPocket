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
    'Asmoranomardicadaistinaculdacar' => [
        'overrideSource' => 'config/card-ir-overrides.php#asmoranomardicadaistinaculdacar',
        'keywords' => ['conditional when discarded'],
        'triggeredAbilities' => [
            [
                'event' => 'enters',
                'text' => 'When Asmoranomardicadaistinaculdacar enters, you may search your library for a card named The Underworld Cookbook, reveal it, put it into your hand, then shuffle.',
                'effects' => [
                    ['type' => 'find', 'filter' => 'named:The Underworld Cookbook', 'to' => 'hand', 'may' => true],
                ],
            ],
        ],
        'activatedAbilities' => [
            [
                'cost' => ['sacrifice' => 'sub:Food', 'count' => 2],
                'text' => 'Sacrifice two Foods: Target creature deals 6 damage to itself.',
                'effects' => [
                    ['type' => 'self_damage', 'target' => 'creature', 'amount' => 6],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Birthing Ritual' => [
        'overrideSource' => 'config/card-ir-overrides.php#birthing-ritual',
        'triggeredAbilities' => [
            [
                'event' => 'your_end_step',
                'if' => 'control creature',
                'text' => 'At the beginning of your end step, if you control a creature, look at the top seven cards of your library. Then you may sacrifice a creature. If you do, you may put a creature card with mana value X or less from among those cards onto the battlefield, where X is 1 plus the sacrificed creature\'s mana value. Put the rest on the bottom of your library in a random order.',
                'effects' => [
                    ['type' => 'top', 'amount' => 7, 'how' => 'look', 'acts' => [['kind' => 'creature', 'to' => 'battlefield', 'upTo' => 1]]],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Finale of Promise' => [
        'overrideSource' => 'config/card-ir-overrides.php#finale-of-promise',
        'spellEffects' => [
            ['type' => 'may_play', 'from' => 'graveyard', 'kind' => 'instant|sorcery', 'free' => true, 'maxMv' => 'X', 'exileAfter' => true],
            ['type' => 'copy_spell', 'if' => 'x >= 10', 'times' => 2],
        ],
        'unsupported' => [],
    ],
    'Leonin Arbiter' => [
        'overrideSource' => 'config/card-ir-overrides.php#leonin-arbiter',
        'keywords' => ["players can't search libraries"],
        'activatedAbilities' => [
            [
                'cost' => ['mana' => '{2}'],
                'who' => 'any',
                'text' => 'Any player may pay {2} for that player to ignore this effect until end of turn.',
                'effects' => [
                    ['type' => 'ignore_search_ban'],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Karn Liberated' => [
        'overrideSource' => 'config/card-ir-overrides.php#karn-liberated',
        'activatedAbilities' => [
            [
                'loyalty' => 4,
                'text' => '[+4]: Target player exiles a card from their hand.',
                'effects' => [
                    ['type' => 'edict', 'target' => 'player', 'do' => 'exile', 'zone' => 'hand', 'amount' => 1],
                ],
            ],
            [
                'loyalty' => -3,
                'text' => '[−3]: Exile target permanent.',
                'effects' => [
                    ['type' => 'exile', 'target' => 'permanent'],
                ],
            ],
            [
                'loyalty' => -14,
                'text' => '[−14]: Restart the game, leaving in exile all non-Aura permanent cards exiled with Karn. Then put those cards onto the battlefield under your control.',
                'effects' => [
                    ['type' => 'from_exile', 'kind' => 'permanent&not:sub:Aura', 'to' => 'battlefield'],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Strict Proctor' => [
        'overrideSource' => 'config/card-ir-overrides.php#strict-proctor',
        'keywords' => ['flying'],
        'triggeredAbilities' => [
            [
                'event' => 'etb_trigger',
                'text' => 'Whenever a permanent entering causes a triggered ability to trigger, counter that ability unless its controller pays {2}.',
                'effects' => [
                    ['type' => 'unless', 'mana' => '{2}', 'else' => [['type' => 'counter', 'thatStack' => true]]],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Kitesail Larcenist' => [
        'overrideSource' => 'config/card-ir-overrides.php#kitesail-larcenist',
        'keywords' => ['flying', 'ward {1}'],
        'triggeredAbilities' => [
            [
                'event' => 'enters',
                'text' => 'When Kitesail Larcenist enters, for each player, choose up to one other target artifact or creature that player controls. For as long as Kitesail Larcenist remains on the battlefield, the chosen permanents become Treasure artifacts with "{T}, Sacrifice this artifact: Add one mana of any color" and lose all other abilities.',
                'effects' => [
                    ['type' => 'pump', 'target' => '?artifact|creature', 'becomes' => 'Treasure', 'lasts' => 'controlled'],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Serum Powder' => [
        'overrideSource' => 'config/card-ir-overrides.php#serum-powder',
        'manaAbilities' => [
            ['count' => 1, 'colors' => ['C']],
        ],
        'replacementEffects' => [
            [
                'would' => 'mulligan',
                'who' => 'you',
                'text' => 'Any time you could mulligan and Serum Powder is in your hand, you may exile all the cards from your hand, then draw that many cards.',
                'effects' => [
                    ['type' => 'exile', 'zone' => 'hand', 'all' => 'any'],
                    ['type' => 'draw', 'amount' => 'hand_exiled'],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Omnath, Locus of All' => [
        'overrideSource' => 'config/card-ir-overrides.php#omnath-locus-of-all',
        'keywords' => ['unspent mana you becomes B'],
        'triggeredAbilities' => [
            [
                'event' => 'first_main',
                'text' => 'At the beginning of your first main phase, look at the top card of your library. You may reveal that card if it has three or more colored mana symbols in its mana cost. If you do, add three mana in any combination of its colors and put it into your hand. If you don\'t reveal it, put it into your hand.',
                'effects' => [
                    ['type' => 'top', 'amount' => 1, 'how' => 'look', 'acts' => [['to' => 'hand']]],
                    ['type' => 'mana', 'amount' => 3, 'colors' => ['W', 'U', 'B', 'R', 'G'], 'how' => 'any'],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Unbound Flourishing' => [
        'overrideSource' => 'config/card-ir-overrides.php#unbound-flourishing',
        'triggeredAbilities' => [
            [
                'event' => 'you_cast_kind',
                'objectKind' => 'permanent&x spell',
                'text' => 'Whenever you cast a permanent spell with a mana cost that contains {X}, double the value of X.',
                'effects' => [
                    ['type' => 'tally', 'doubleX' => true],
                ],
            ],
            [
                'event' => 'you_cast_kind',
                'objectKind' => 'instant|sorcery&x spell',
                'text' => 'Whenever you cast an instant or sorcery spell or activate an ability, if that spell\'s mana cost or that ability\'s activation cost contains {X}, copy that spell or ability. You may choose new targets for the copy.',
                'effects' => [
                    ['type' => 'copy_spell', 'thatStack' => true],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Enduring Angel // Angelic Enforcer' => [
        'overrideSource' => 'config/card-ir-overrides.php#enduring-angel',
        'keywords' => ['flying', 'double strike', 'you have hexproof'],
        'replacementEffects' => [
            [
                'would' => 'zero_life',
                'who' => 'you',
                'text' => 'If your life total would be reduced to 0 or less, instead transform Enduring Angel and your life total becomes 3. Then if Enduring Angel didn\'t transform this way, you lose the game.',
                'effects' => [
                    ['type' => 'transform', 'self' => true],
                    ['type' => 'life_becomes', 'amount' => 3],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'The Aetherspark' => [
        'overrideSource' => 'config/card-ir-overrides.php#the-aetherspark',
        'staticEffects' => [
            [
                'kind' => 'equipment_planeswalker',
                'layer' => 6,
                'cantBeAttackedWhileAttached' => true,
            ],
        ],
        'activatedAbilities' => [
            [
                'loyalty' => 1,
                'text' => '[+1]: Attach The Aetherspark to up to one target creature you control. Put a +1/+1 counter on that creature.',
                'effects' => [
                    ['type' => 'attach', 'target' => '?creature&you'],
                    ['type' => 'counters', 'kind' => '+1/+1', 'amount' => 1, 'sameTarget' => true],
                ],
            ],
            [
                'loyalty' => -5,
                'text' => '[−5]: Draw two cards.',
                'effects' => [
                    ['type' => 'draw', 'amount' => 2],
                ],
            ],
            [
                'loyalty' => -10,
                'text' => '[−10]: Add ten mana of any one color.',
                'effects' => [
                    ['type' => 'mana', 'amount' => 10, 'colors' => ['W', 'U', 'B', 'R', 'G'], 'how' => 'one'],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Tyvar the Bellicose' => [
        'overrideSource' => 'config/card-ir-overrides.php#tyvar-the-bellicose',
        'staticEffects' => [
            [
                'kind' => 'ability_grant',
                'layer' => 6,
                'selector' => 'creature&you',
                'grants' => ['deathtouch_to_mana_dorks', 'mana_ability_puts_plus_counters_once_per_turn'],
            ],
        ],
        'unsupported' => [],
    ],
    'Niko, Light of Hope' => [
        'overrideSource' => 'config/card-ir-overrides.php#niko-light-of-hope',
        'triggeredAbilities' => [
            [
                'event' => 'enters',
                'text' => 'When Niko, Light of Hope enters, create two Shard tokens.',
                'effects' => [
                    ['type' => 'token', 'amount' => 2, 'token' => ['name' => 'Shard', 'types' => ['Enchantment'], 'subtypes' => ['Shard']]],
                ],
            ],
        ],
        'activatedAbilities' => [
            [
                'cost' => ['mana' => '{2}', 'tap' => true],
                'text' => '{2}, {T}: Exile target nonlegendary creature you control. Shards you control become copies of it until the next end step. Return it to the battlefield under its owner\'s control at the beginning of the next end step.',
                'effects' => [
                    ['type' => 'flicker', 'target' => 'creature&you&not:legendary', 'until' => 'end_step'],
                    ['type' => 'become_copy', 'all' => 'sub:Shard&you', 'until' => 'end_step'],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Mystic Reflection' => [
        'overrideSource' => 'config/card-ir-overrides.php#mystic-reflection',
        'keywords' => ['foretell'],
        'spellEffects' => [
            ['type' => 'become_copy', 'target' => 'creature&not:legendary', 'nextEntering' => 'creature|planeswalker'],
        ],
        'unsupported' => [],
    ],
    "Lich's Mastery" => [
        'overrideSource' => 'config/card-ir-overrides.php#lichs-mastery',
        'keywords' => ['hexproof', "you can't lose the game"],
        'triggeredAbilities' => [
            [
                'event' => 'gain_life',
                'text' => 'Whenever you gain life, draw that many cards.',
                'effects' => [
                    ['type' => 'draw', 'amount' => 'that_much'],
                ],
            ],
            [
                'event' => 'you_lose_life',
                'text' => 'Whenever you lose life, for each 1 life you lost, exile a permanent you control or a card from your hand or graveyard.',
                'effects' => [
                    ['type' => 'edict', 'do' => 'exile', 'zone' => 'own', 'amount' => 'that_much'],
                ],
            ],
            [
                'event' => 'leaves',
                'text' => "When Lich's Mastery leaves the battlefield, you lose the game.",
                'effects' => [
                    ['type' => 'lose_game', 'you' => true],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Garth One-Eye' => [
        'overrideSource' => 'config/card-ir-overrides.php#garth-one-eye',
        'activatedAbilities' => [
            [
                'cost' => ['tap' => true],
                'text' => '{T}: Choose a card name that hasn\'t been chosen from among Disenchant, Braingeyser, Terror, Shivan Dragon, Regrowth, and Black Lotus. Create a copy of the card with the chosen name. You may cast the copy.',
                'effects' => [
                    ['type' => 'choose_word', 'what' => 'garth_card'],
                    ['type' => 'may_play', 'copy' => true],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Tom Bombadil' => [
        'overrideSource' => 'config/card-ir-overrides.php#tom-bombadil',
        'triggeredAbilities' => [
            [
                'event' => 'final_chapter',
                'oncePerTurn' => true,
                'text' => 'Whenever the final chapter ability of a Saga you control resolves, reveal cards from the top of your library until you reveal a Saga card. Put that card onto the battlefield and the rest on the bottom of your library in a random order. This ability triggers only once each turn.',
                'effects' => [
                    ['type' => 'top', 'how' => 'reveal', 'until' => 'sub:Saga', 'acts' => [['kind' => 'sub:Saga', 'to' => 'battlefield']]],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Lightning Storm' => [
        'overrideSource' => 'config/card-ir-overrides.php#lightning-storm',
        'spellEffects' => [
            ['type' => 'damage', 'target' => 'any', 'amount' => '3 + 2 * charge'],
        ],
        'activatedAbilities' => [
            [
                'zone' => 'stack',
                'who' => 'any',
                'cost' => ['discard' => 'land'],
                'text' => 'Discard a land card: Put two charge counters on Lightning Storm. You may choose a new target for it. Any player may activate this ability but only if Lightning Storm is on the stack.',
                'effects' => [
                    ['type' => 'counters', 'self' => true, 'kind' => 'charge', 'amount' => 2],
                    ['type' => 'retarget', 'self' => true],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Duplicant' => [
        'overrideSource' => 'config/card-ir-overrides.php#duplicant',
        'staticEffects' => [
            [
                'kind' => 'characteristic_from_exiled',
                'layer' => 7,
                'sublayer' => '7b',
                'keepSubtypes' => ['Shapeshifter'],
            ],
        ],
        'triggeredAbilities' => [
            [
                'event' => 'enters',
                'text' => 'Imprint — When Duplicant enters, you may exile target nontoken creature.',
                'effects' => [
                    ['type' => 'exile', 'target' => '?creature&nontoken', 'imprint' => true],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Vesuvan Shapeshifter' => [
        'overrideSource' => 'config/card-ir-overrides.php#vesuvan-shapeshifter',
        'keywords' => ['morph'],
        'staticEffects' => [
            [
                'kind' => 'copy_on_enter_or_turn_up',
                'layer' => 1,
                'keepUpkeepTurnDown' => true,
            ],
        ],
        'triggeredAbilities' => [
            [
                'event' => 'your_upkeep',
                'text' => 'At the beginning of your upkeep, you may turn Vesuvan Shapeshifter face down.',
                'effects' => [
                    ['type' => 'turn_face', 'self' => true, 'down' => true],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Perplexing Chimera' => [
        'overrideSource' => 'config/card-ir-overrides.php#perplexing-chimera',
        'triggeredAbilities' => [
            [
                'event' => 'opponent_cast',
                'text' => 'Whenever an opponent casts a spell, you may exchange control of Perplexing Chimera and that spell. If you do, you may choose new targets for the spell.',
                'effects' => [
                    ['type' => 'exchange', 'self' => true, 'with' => 'stack_spell'],
                    ['type' => 'retarget', 'thatStack' => true],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Hofri Ghostforge' => [
        'overrideSource' => 'config/card-ir-overrides.php#hofri-ghostforge',
        'staticEffects' => [
            [
                'kind' => 'anthem',
                'layer' => 7,
                'sublayer' => '7c',
                'selector' => 'sub:Spirit&you',
                'power' => 1,
                'toughness' => 1,
                'keywords' => ['trample', 'haste'],
            ],
        ],
        'triggeredAbilities' => [
            [
                'event' => 'creature_dies_other',
                'nontoken' => true,
                'text' => 'Whenever another nontoken creature you control dies, exile it. If you do, create a token that\'s a copy of that creature, except it\'s a Spirit in addition to its other types and has "When this token leaves the battlefield, return the exiled card to its owner\'s graveyard."',
                'effects' => [
                    ['type' => 'exile', 'entering' => true],
                    ['type' => 'copy_token', 'entering' => true, 'addSubtypes' => ['Spirit']],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Havengul Lich' => [
        'overrideSource' => 'config/card-ir-overrides.php#havengul-lich',
        'activatedAbilities' => [
            [
                'cost' => ['mana' => '{1}'],
                'text' => '{1}: You may cast target creature card in a graveyard this turn. When you cast it this turn, Havengul Lich gains all activated abilities of that card until end of turn.',
                'effects' => [
                    ['type' => 'may_play', 'target' => 'creature_card_graveyard', 'lasts' => 'turn'],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Bruna, Light of Alabaster' => [
        'overrideSource' => 'config/card-ir-overrides.php#bruna-light-of-alabaster',
        'keywords' => ['flying', 'vigilance'],
        'triggeredAbilities' => [
            [
                'event' => 'attacks_or_blocks',
                'text' => 'Whenever Bruna, Light of Alabaster attacks or blocks, you may attach to it any number of Auras on the battlefield and you may put onto the battlefield attached to it any number of Aura cards that could enchant it from your graveyard and/or hand.',
                'effects' => [
                    ['type' => 'attach_to', 'onto' => 'self', 'all' => 'sub:Aura'],
                    ['type' => 'reanimate', 'kind' => 'sub:Aura', 'attachTo' => 'self'],
                ],
            ],
        ],
        'unsupported' => [],
    ],
    'Storm Herald' => [
        'overrideSource' => 'config/card-ir-overrides.php#storm-herald',
        'keywords' => ['haste'],
        'triggeredAbilities' => [
            [
                'event' => 'enters',
                'text' => 'When Storm Herald enters, return any number of Aura cards from your graveyard to the battlefield attached to creatures you control. Exile those Auras at the beginning of your next end step. If those Auras would leave the battlefield, exile them instead of putting them anywhere else.',
                'effects' => [
                    ['type' => 'reanimate', 'kind' => 'sub:Aura', 'attachTo' => 'creature&you', 'exileEndStep' => true],
                ],
            ],
        ],
        'unsupported' => [],
    ],
];
