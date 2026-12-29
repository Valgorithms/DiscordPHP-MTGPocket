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

/**
 * Which {@see \MTGPocket\Game\Game} method applies each effect type.
 *
 * A new effect type is a method in its family's trait plus one line here;
 * an unknown type is an error, not a silent no-op.
 *
 * @since 0.8.0
 */
final class EffectTable
{
    public const array METHODS = [
        // {@see DamageEffects}
        'damage' => 'effectDamage',
        'double_damage_turn' => 'effectDoubleDamageTurn',
        'prevent_dealing' => 'effectPreventDealing',
        'fog' => 'effectFog',
        'no_prevention' => 'effectNoPrevention',
        'divided' => 'effectDivided',
        'self_damage' => 'effectSelfDamage',
        'prevent' => 'effectPrevent',
        'barrier' => 'effectBarrier',
        'forbid' => 'effectForbid',
        'choose_name' => 'effectChooseName',
        'guess' => 'effectGuess',
        'fight' => 'effectFight',
        'regenerate' => 'effectRegenerate',

        // {@see PlayerEffects}
        'gain_life' => 'effectGainLife',
        'poison' => 'effectPoison',
        'life_becomes' => 'effectLifeBecomes',
        'swap_life' => 'effectSwapLife',
        'emblem' => 'effectEmblem', 'monarch' => 'effectMonarch', 'venture' => 'effectVenture', 'counted' => 'effectCounted', 'initiative' => 'effectInitiative',
        'lose_game' => 'effectLoseGame',
        'lose_life' => 'effectLoseLife',
        'add_mana' => 'effectAddMana',
        'mana' => 'effectMana',
        'tap_or_untap' => 'effectTapOrUntap', 'turn_door' => 'effectTurnDoor',
        'turn_face' => 'effectTurnFace', 'look_under' => 'effectLookUnder',
        'energy' => 'effectEnergy',
        'counter_all' => 'effectCounterAll', 'extra_turn' => 'effectExtraTurn', 'sift' => 'effectSift', 'phases' => 'effectPhases', 'skip' => 'effectSkip', 'steer' => 'effectSteer', 'direct' => 'effectDirect',
        'flip' => 'effectFlip', 'roll' => 'effectRoll',
        'extra_land' => 'effectExtraLand',
        'ignore_search_ban' => 'effectIgnoreSearchBan',
        'end_turn' => 'effectEndTurn',
        'double_mana' => 'effectDoubleMana', 'drain_pool' => 'effectDrainPool', 'slow' => 'effectSlow', 'shed_counters' => 'effectShedCounters', 'exchange_zones' => 'effectExchangeZones',
        'ring' => 'effectRing',

        // {@see LibraryEffects}
        'draw' => 'effectDraw',
        'draw_next_upkeep' => 'effectDrawNextUpkeep',
        'discard' => 'effectDiscard',
        'mill' => 'effectMill',
        'reveal_hand' => 'effectRevealHand',
        'reveal_random' => 'effectRevealRandom',
        'suspect' => 'effectSuspect',
        'connive' => 'effectConnive',
        'scry' => 'effectScry',
        'surveil' => 'effectScry',
        'may_play' => 'effectMayPlay',
        'offered' => 'effectOffered',
        'defeated' => 'effectDefeated',
        'split_land_search' => 'effectSplitLandSearch',
        'tutor' => 'effectTutor',
        'search' => 'effectSearch',
        'shuffle' => 'effectShuffle',
        'find' => 'effectFind',
        'found' => 'effectFound',
        'top' => 'effectTop',
        'top_cards' => 'effectTopCards',
        'pile_down' => 'effectPileDown',
        'named_cards' => 'effectNamedCards',
        // In games saved before the two were one.
        'exile_named' => 'effectNamedCards',
        'name_exile' => 'effectNamedCards',
        'ingest' => 'effectIngest',
        'bottom_draw' => 'effectBottomDraw',
        'gy_shuffle' => 'effectGyShuffle',
        'explore' => 'effectExplore',

        // {@see SpellEffects}
        'copy_spell' => 'effectCopySpell', 'epic' => 'effectEpic',
        'retarget' => 'effectRetarget',
        'uncounterable' => 'effectUncounterable',
        'goes_to' => 'effectGoesTo',
        'plotted' => 'effectPlotted',
        'counter' => 'effectCounter',
        'enters_with' => 'effectEntersWith',
        'cascade' => 'effectCascade',
        'discover' => 'effectDiscover',
        'madness' => 'effectMadness',
        'exile_spell' => 'effectExileSpell',
        'hideaway' => 'effectHideaway',
        'play_hidden' => 'effectPlayHidden',

        // {@see TokenEffects}
        'token' => 'effectToken',
        'mobilize' => 'effectMobilize',
        'for_mirrodin' => 'effectForMirrodin',
        'living_weapon' => 'effectLivingWeapon',
        'embalm' => 'effectEmbalm',
        'offspring' => 'effectOffspring',
        'copy_token' => 'effectCopyToken',
        'become_copy' => 'effectBecomeCopy',
        'populate' => 'effectPopulate',
        'job_select' => 'effectJobSelect',
        'amass' => 'effectAmass',
        'incubate' => 'effectIncubate',
        'fabricate' => 'effectFabricate',

        // {@see CounterEffects}
        'adapt' => 'effectAdapt',
        'monstrosity' => 'effectMonstrosity',
        'fading' => 'effectFading',
        'vanishing' => 'effectVanishing',
        'training' => 'effectTraining',
        'renown' => 'effectRenown',
        'graft' => 'effectGraft',
        'counters' => 'effectCounters',
        'double_counters' => 'effectDoubleCounters',
        'endure' => 'effectEndure',
        'proliferate' => 'effectProliferate',
        'more_of_each' => 'effectMoreOfEach',
        'missing_counter' => 'effectMissingCounter',
        'scavenge' => 'effectScavenge',
        'backup' => 'effectBackup',
        'bolster' => 'effectBolster',
        'empower' => 'effectEmpower',
        'level' => 'effectLevel',
        'charge' => 'effectCharge',
        'class_level' => 'effectClassLevel',
        'solve' => 'effectSolve',
        'earthbend' => 'effectEarthbend',

        // {@see PermanentEffects}
        'cant_block_source' => 'effectCantBlockSource',
        'must_block_source' => 'effectMustBlockSource',
        'leave_combat' => 'effectLeaveCombat',
        'pump' => 'effectPump',
        'base_pt' => 'effectPump',
        'choose_word' => 'effectChooseWord',
        'note_life' => 'effectNoteLife',
        'choose_type' => 'effectChooseWord',
        'tap' => 'effectTap',
        'untap' => 'effectTap',
        'freeze' => 'effectFreeze',
        'hold' => 'effectHold',
        'phase_out' => 'effectPhaseOut',
        'goad' => 'effectGoad',
        'attach' => 'effectAttach', 'attach_to' => 'effectAttachTo', 'attach_player' => 'effectAttachPlayer', 'aura_swap' => 'effectAuraSwap',
        'control' => 'effectControl',
        'scramble' => 'effectScramble',
        'exchange' => 'effectExchange',
        'transform' => 'effectTransform',
        'enter' => 'effectEnter', 'as_enters' => 'effectAsEnters', 'riot' => 'effectRiot', 'unleash' => 'effectUnleash',
        'keep_chosen' => 'effectKeepChosen',
        'day_night' => 'effectDayNight',
        'meld' => 'effectMeld',
        'prepare' => 'effectPrepare',
        'unattach' => 'effectUnattach',
        'saddled' => 'effectSaddled',
        'crewed' => 'effectCrewed',
        'choose_target' => 'effectChooseTarget',
        'reflexive' => 'effectReflexive',
        'each_done' => 'effectEachDone',
        'move_counters' => 'effectMoveCounters',
        'stop' => 'effectStop',
        'tally' => 'effectTally',
        'remove_counters' => 'effectRemoveCounters',

        // {@see ZoneEffects}
        'destroy' => 'effectDestroy',
        'exile' => 'effectDestroy',
        'airbend' => 'effectAirbend',
        'sacrifice' => 'effectSacrifice',
        'exploit' => 'effectExploit',
        'edict' => 'effectEdict',
        'sacrifice_end_combat' => 'effectSacrificeEndCombat',
        'destroy_end_combat' => 'effectDestroyEndCombat',
        'bounce' => 'effectBounce',
        'later' => 'effectLater',
        'return_self' => 'effectReturnSelf',
        'bottom_self' => 'effectBottomSelf',
        'top_self' => 'effectTopSelf',
        'reanimate' => 'effectReanimate',
        'from_hand' => 'effectFromHand',
        'from_exile' => 'effectFromExile',
        'suspend' => 'effectSuspend',
        'land_from_hand' => 'effectFromHand',
        'chosen' => 'effectChosen',
        'return_own' => 'effectReturnOwn',
        'regrow' => 'effectRegrow',
        'ninjutsu' => 'effectNinjutsu',
        'unearth' => 'effectUnearth',
        'flicker' => 'effectFlicker',
        'tuck' => 'effectTuck',
        'return_card' => 'effectReturnCard',
        'return_that' => 'effectReturnThat',
        'exile_graveyard' => 'effectExileGraveyard',
        'shuffle_in' => 'effectShuffleIn',
        'shuffle_self' => 'effectShuffleSelf',
        'haunt' => 'effectHaunt',
        'exile_transformed' => 'effectExileTransformed',

        // {@see \MTGPocket\Game\Endowing}
        'endow' => 'effectEndow',
        'endow_next' => 'effectEndowNext',

        // {@see PaymentEffects}
        'cumulative_upkeep' => 'effectCumulativeUpkeep',
        'upkeep_paid' => 'effectUpkeepPaid',
        'echo' => 'effectEcho',
        'optional_recover' => 'effectOptionalRecover',
        'recover_return' => 'effectRecoverReturn',
        'ward_fixed' => 'effectWardFixed',
        'ward_paid' => 'effectWardPaid',
        'sacrifice_unless_spent' => 'effectSacrificeUnlessSpent',
        'pact' => 'effectPact',
        'pay' => 'effectPay',
    ];
}
