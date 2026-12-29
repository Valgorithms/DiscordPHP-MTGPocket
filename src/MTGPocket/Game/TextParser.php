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
 * Reads the parts of a card's rules text the engine applies:
 *
 * - keyword lines, e.g. `Flying, vigilance` ({@see CardDefinition::KEYWORDS}),
 *   with `Ward {2}`, `Crew 3`, `Cycling {2}`, `Flashback {1}{R}`,
 *   `Kicker {2}`, `Morph {3}` (and megamorph and disguise) and `Level up {1}`
 * - mana abilities: `{T}: Add {G}.`, `{T}: Add {W} or {U}.`, `{T}: Add {C}{C}.`,
 *   `{T}: Add one mana of any color.`, several on one permanent, and the
 *   painful ones (`… CARDNAME deals 1 damage to you.`, `{T}, Pay 1 life: …`)
 * - `This land enters tapped.` and `… enters with N +1/+1 counters on it.`
 * - an Aura's `Enchant …` line and `Enchanted creature gets +N/+N` / `has …` /
 *   `can't attack or block` / `doesn't untap …`, and the same bonuses for
 *   Equipment (`Equipped creature …`) with `Equip {N}`
 * - `CARDNAME can't block.` and the like ({@see CardDefinition::RESTRICTIONS})
 * - the most common effects: damage, card draw, life gain and loss,
 *   destroy, exile, return to hand, counter, tap and untap, +N/+N until end
 *   of turn, +1/+1 counters, creature tokens, scry, surveil and regenerate
 * - modal spells: `Choose one —`, `Choose two —`, `Choose one or both —` and
 *   `Choose one or more —` with a `•` line per mode
 * - `If this spell was kicked, …` on a spell, and `When this creature enters,
 *   if it was kicked, …`
 * - those effects as triggered abilities (`When CARDNAME enters, …`,
 *   `… dies, …`, `Whenever CARDNAME attacks, …`, `… deals combat damage to a
 *   player, …`, `When CARDNAME is turned face up, …`, `At the beginning of
 *   your upkeep / end step, …`, `Whenever you cast a noncreature spell, …`),
 *   as activated abilities (`{2}, {T}, Sacrifice CARDNAME: …`) and as a
 *   planeswalker's loyalty abilities (`+1: …`)
 * - level up creatures' `LEVEL N-M` bands: their power, toughness and keywords
 *
 * An ability is applied whole or not at all: if any sentence of it is not
 * understood, the line is reported as unsupported.
 *
 * @since 0.3.0
 */
final class TextParser
{
    use ModesText;
    use AmountText;
    use CompoundText;
    use DivideText;
    use XText;
    use BecomeText;
    use ChoiceText;
    use EnteringText;
    use OutsideText;
    use EventText;
    use FightText;
    use ConditionText;
    use CostText;
    use DescribedText;
    use AttachText;
    use ChanceText;
    use DifferenceText;
    use QuotedText;
    use CombatText;
    use CopyText;
    use ControlText;
    use CounterText;
    use GraveyardText;
    use HappeningText;
    use MomentText;
    use PreventText;
    use KeywordText;
    use WordingText;
    use LaterText;
    use ManaText;
    use OfferText;
    use DoneByText;
    use OtherwiseText;
    use InsteadText;
    use UnlessText;
    use ChosenText;
    use EachWhoText;
    use ElsewhereText;
    use EndowText;
    use ThisWayText;
    use ThoseText;
    use RandomText;
    use InGraveyardText;
    use RewordText;
    use SuspectText;
    use OutcomeText;
    use RepeatText;
    use TurnText;
    use GroupText;
    use UntapText;
    use PhaseText;
    use SearchText;
    use ShuffleText;
    use PlayText;
    use ExileText;
    use FaceDownText;
    use AbilityText;
    use AgreeText;
    use CastText;
    use CommandText;
    use StackText;
    use SuspendText;
    use PilesText;
    use TopActsText;
    use TopText;
    use HandText;
    use OwnChoiceText;
    use OwnShareText;
    use ReplaceText;
    use SpentText;
    use StandingText;
    use TokenText;
    use TransformText;
    use TriggerText;

    /** The count after `where X is the number of `; see per(). */
    private const string X_COUNT = '(?:(other creatures|creatures|artifacts|lands|enchantments|[A-Z][a-z]+) you control|(creature |artifact |land |instant |sorcery |[A-Z][a-z]+ )?(cards) in your (graveyard|hand)|(opponents) you have|(attacking creatures)(?: you control)?)';

    private const array NUMBERS = [
        'a' => 1, 'an' => 1, 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5,
        'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
        'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'twenty' => 20,
    ];

    /** What a level up creature can have at some of its levels only; see Game::gained(). */
    private const array AT_LEVELS = ['triggered' => true, 'activated' => true, 'anthem' => true];

    /**
     * Target phrases => target kinds.
     */
    public const array TARGETS = [
        'any target' => 'any',
        'target creature or player' => 'any',
        'any other target' => 'any_other',
        // Of a trigger about a creature or planeswalker that was dealt damage.
        'any target other than that permanent' => 'oneof{creature|planeswalker|battle&not:id_is_#that,id // player}',
        // `any target that was dealt damage this turn`; see WordingText.
        'any wounded target' => 'oneof{creature|planeswalker|battle&did:hurt // player{you_damaged}}',
        'target creature' => 'creature',
        // Not the source itself; see Game::trigger().
        'another target creature' => 'creature_other',
        'target player' => 'player',
        'target opponent' => 'opponent',
        'target creature or planeswalker' => 'creature_or_planeswalker',
        'target player or planeswalker' => 'player_or_planeswalker',
        'target player or battle' => 'player_or_battle',
        'target opponent or battle' => 'opponent_or_battle',
        'target opponent, creature an opponent controls, or planeswalker an opponent controls' => 'opponent_or_theirs',
        'another target battle or opponent' => 'opponent_or_battle',
        'target opponent or planeswalker' => 'player_or_planeswalker',
        'target artifact' => 'artifact',
        'target enchantment' => 'enchantment',
        'target artifact or planeswalker' => 'any:artifact|planeswalker',
        'target artifact or planeswalker an opponent controls' => 'any:artifact|planeswalker@opp',
        'target artifact or planeswalker you don\'t control' => 'any:artifact|planeswalker@opp',
        'target artifact or planeswalker you control' => 'any:artifact|planeswalker@you',
        'target enchantment or planeswalker' => 'any:enchantment|planeswalker',
        'target enchantment or planeswalker an opponent controls' => 'any:enchantment|planeswalker@opp',
        'target enchantment or planeswalker you don\'t control' => 'any:enchantment|planeswalker@opp',
        'target enchantment or planeswalker you control' => 'any:enchantment|planeswalker@you',
        'target artifact, enchantment, or planeswalker' => 'any:artifact|enchantment|planeswalker',
        'target artifact, enchantment, or planeswalker an opponent controls' => 'any:artifact|enchantment|planeswalker@opp',
        'target artifact, enchantment, or planeswalker you don\'t control' => 'any:artifact|enchantment|planeswalker@opp',
        'target artifact, enchantment, or planeswalker you control' => 'any:artifact|enchantment|planeswalker@you',
        'target artifact, creature, or enchantment' => 'any:artifact|creature|enchantment',
        'target artifact, creature, or enchantment you don\'t control' => 'any:artifact|creature|enchantment@opp',
        'target artifact, creature, or enchantment you control' => 'any:artifact|creature|enchantment@you',
        'target artifact, creature, or planeswalker' => 'any:artifact|creature|planeswalker',
        'target artifact, creature, or planeswalker an opponent controls' => 'any:artifact|creature|planeswalker@opp',
        'target artifact, creature, or planeswalker you don\'t control' => 'any:artifact|creature|planeswalker@opp',
        'target artifact, creature, or planeswalker you control' => 'any:artifact|creature|planeswalker@you',
        'target creature or enchantment' => 'any:creature|enchantment',
        'target creature or enchantment an opponent controls' => 'any:creature|enchantment@opp',
        'target creature or enchantment you don\'t control' => 'any:creature|enchantment@opp',
        'target creature or enchantment you control' => 'any:creature|enchantment@you',
        'target artifact or creature you don\'t control' => 'any:artifact|creature@opp',
        'target artifact or creature you control' => 'any:artifact|creature@you',
        'target creature or land' => 'any:creature|land',
        'target creature or land an opponent controls' => 'any:creature|land@opp',
        'target creature or land you don\'t control' => 'any:creature|land@opp',
        'target creature or land you control' => 'any:creature|land@you',
        'target artifact or land an opponent controls' => 'any:artifact|land@opp',
        'target artifact or land you don\'t control' => 'any:artifact|land@opp',
        'target artifact or land you control' => 'any:artifact|land@you',
        'target artifact, enchantment, or land' => 'any:artifact|enchantment|land',
        'target artifact, enchantment, or land an opponent controls' => 'any:artifact|enchantment|land@opp',
        'target artifact, enchantment, or land you don\'t control' => 'any:artifact|enchantment|land@opp',
        'target artifact, enchantment, or land you control' => 'any:artifact|enchantment|land@you',
        'target creature, enchantment, or planeswalker' => 'any:creature|enchantment|planeswalker',
        'target creature, enchantment, or planeswalker an opponent controls' => 'any:creature|enchantment|planeswalker@opp',
        'target creature, enchantment, or planeswalker you don\'t control' => 'any:creature|enchantment|planeswalker@opp',
        'target creature, enchantment, or planeswalker you control' => 'any:creature|enchantment|planeswalker@you',
        'target artifact or enchantment' => 'artifact_or_enchantment',
        'target artifact or creature' => 'artifact_or_creature',
        'target artifact creature' => 'artifact_creature',
        'target artifact or land' => 'artifact_or_land',
        'target nonblack creature' => 'creature_nonblack',
        'target nonartifact, nonblack creature' => 'creature_nonartifact_nonblack',
        'target nonartifact creature' => 'creature_nonartifact',
        'target land' => 'land',
        'target planeswalker' => 'planeswalker',
        'target nonland permanent' => 'nonland_permanent',
        'target noncreature permanent' => 'noncreature_permanent',
        'target nonland permanent an opponent controls' => 'nonland_permanent_opponent',
        // With two players, the defending player is the opponent: `… defending player controls` reads as `… an opponent controls`.
        'target nonland permanent defending player controls' => 'nonland_permanent_opponent',
        'target nonland permanent you don\'t control' => 'nonland_permanent_opponent',
        'target artifact or creature an opponent controls' => 'artifact_or_creature_opponent',
        'target artifact or creature defending player controls' => 'artifact_or_creature_opponent',
        'target artifact an opponent controls' => 'artifact_opponent',
        'target artifact defending player controls' => 'artifact_opponent',
        'target artifact you don\'t control' => 'artifact_opponent',
        'target enchantment an opponent controls' => 'enchantment_opponent',
        'target enchantment defending player controls' => 'enchantment_opponent',
        'target enchantment you don\'t control' => 'enchantment_opponent',
        'target land an opponent controls' => 'land_opponent',
        'target land defending player controls' => 'land_opponent',
        'target land you don\'t control' => 'land_opponent',
        'target land you control' => 'any:land@you',
        'target permanent an opponent controls' => 'permanent_opponent',
        'target permanent defending player controls' => 'permanent_opponent',
        'target permanent you don\'t control' => 'permanent_opponent',
        'target artifact or enchantment an opponent controls' => 'artifact_or_enchantment_opponent',
        'target artifact or enchantment defending player controls' => 'artifact_or_enchantment_opponent',
        'target artifact or enchantment you don\'t control' => 'artifact_or_enchantment_opponent',
        'target artifact, creature, or enchantment an opponent controls' => 'artifact_creature_enchantment_opponent',
        'target artifact, creature, or enchantment defending player controls' => 'artifact_creature_enchantment_opponent',
        'target artifact, enchantment, or creature with flying' => 'artifact_enchantment_flier',
        'target permanent or player' => 'permanent_or_player',
        'target permanent' => 'permanent',
        'target creature you control' => 'creature_you_control',
        'another target creature you control' => 'creature_you_control_other',
        'target permanent you control' => 'permanent_you_control',
        'another target permanent you control' => 'permanent_you_control_other',
        'target nonland permanent you control' => 'nonland_permanent_you_control',
        'another target nonland permanent you control' => 'nonland_permanent_you_control_other',
        // Not the source; see Game::trigger().
        'another target permanent' => 'permanent_other',
        'another target nonland permanent' => 'nonland_permanent_other',
        'target creature an opponent controls' => 'creature_opponent',
        'target creature defending player controls' => 'creature_opponent',
        'target creature you don\'t control' => 'creature_opponent',
        // Only plural targets say `… your opponents control` (`up to two target creatures your opponents control`), read one at a time.
        'target creature your opponents control' => 'creature_opponent',
        'target nonland permanent your opponents control' => 'nonland_permanent_opponent',
        'target artifact your opponents control' => 'artifact_opponent',
        'target permanent your opponents control' => 'permanent_opponent',
        'target creature or planeswalker your opponents control' => 'creature_or_planeswalker_opponent',
        'target creature or planeswalker an opponent controls' => 'creature_or_planeswalker_opponent',
        'target creature or planeswalker defending player controls' => 'creature_or_planeswalker_opponent',
        'target creature or planeswalker you don\'t control' => 'creature_or_planeswalker_opponent',
        'target attacking or blocking creature' => 'attacking_or_blocking',
        'target attacking creature without flying' => 'attacking_no_flying',
        'target attacking creature with flying' => 'attacking_flying',
        'target attacking creature' => 'attacking',
        'target blocking creature' => 'blocking',
        'target creature with flying' => 'creature_flying',
        'target creature without flying' => 'creature_no_flying',
        'target tapped creature' => 'tapped_creature',
        'target untapped creature' => 'untapped_creature',
        'target creature with power 2 or greater' => 'creature_power_ge_2',
        'target creature with power 3 or greater' => 'creature_power_ge_3',
        'target creature with power 4 or greater' => 'creature_power_ge_4',
        'target creature with power 5 or greater' => 'creature_power_ge_5',
        'target creature with power 6 or greater' => 'creature_power_ge_6',
        'target creature with power 1 or less' => 'creature_power_le_1',
        'target creature with power 2 or less' => 'creature_power_le_2',
        'target creature with power 3 or less' => 'creature_power_le_3',
        'target creature with power 4 or less' => 'creature_power_le_4',
        'target creature with mana value 1 or less' => 'creature_mv_le_1',
        'target creature with mana value 2 or less' => 'creature_mv_le_2',
        'target creature with mana value 3 or less' => 'creature_mv_le_3',
        'target creature with mana value 4 or less' => 'creature_mv_le_4',
        'target creature with mana value 5 or less' => 'creature_mv_le_5',
        'target creature with mana value 1 or less an opponent controls' => 'creature_opp_mv_le_1',
        'target creature with mana value 2 or less an opponent controls' => 'creature_opp_mv_le_2',
        'target creature with mana value 3 or less an opponent controls' => 'creature_opp_mv_le_3',
        'target creature with mana value 4 or less an opponent controls' => 'creature_opp_mv_le_4',
        'target creature with mana value 5 or less an opponent controls' => 'creature_opp_mv_le_5',
        'target creature with power 1 or less an opponent controls' => 'creature_opp_power_le_1',
        'target creature an opponent controls with power 1 or less' => 'creature_opp_power_le_1',
        'target creature you don\'t control with power 1 or less' => 'creature_opp_power_le_1',
        'target creature with power 2 or less an opponent controls' => 'creature_opp_power_le_2',
        'target creature an opponent controls with power 2 or less' => 'creature_opp_power_le_2',
        'target creature you don\'t control with power 2 or less' => 'creature_opp_power_le_2',
        'target creature with power 3 or less an opponent controls' => 'creature_opp_power_le_3',
        'target creature an opponent controls with power 3 or less' => 'creature_opp_power_le_3',
        'target creature you don\'t control with power 3 or less' => 'creature_opp_power_le_3',
        'target creature with power 4 or less an opponent controls' => 'creature_opp_power_le_4',
        'target creature an opponent controls with power 4 or less' => 'creature_opp_power_le_4',
        'target creature you don\'t control with power 4 or less' => 'creature_opp_power_le_4',
        'target creature an opponent controls with mana value 1 or less' => 'creature_opp_mv_le_1',
        'target creature you don\'t control with mana value 1 or less' => 'creature_opp_mv_le_1',
        'target creature an opponent controls with mana value 2 or less' => 'creature_opp_mv_le_2',
        'target creature you don\'t control with mana value 2 or less' => 'creature_opp_mv_le_2',
        'target creature an opponent controls with mana value 3 or less' => 'creature_opp_mv_le_3',
        'target creature you don\'t control with mana value 3 or less' => 'creature_opp_mv_le_3',
        'target creature an opponent controls with mana value 4 or less' => 'creature_opp_mv_le_4',
        'target creature you don\'t control with mana value 4 or less' => 'creature_opp_mv_le_4',
        'target creature an opponent controls with mana value 5 or less' => 'creature_opp_mv_le_5',
        'target creature you don\'t control with mana value 5 or less' => 'creature_opp_mv_le_5',
        // `destroy target creature or planeswalker with mana value 3 or less`; see Game::matchesKind().
        'target creature or planeswalker with mana value 1 or less' => 'creature_or_planeswalker_mv_le_1',
        'target creature or planeswalker with mana value 2 or less' => 'creature_or_planeswalker_mv_le_2',
        'target creature or planeswalker with mana value 3 or less' => 'creature_or_planeswalker_mv_le_3',
        'target creature or planeswalker with mana value 4 or less' => 'creature_or_planeswalker_mv_le_4',
        'target creature or planeswalker with mana value 5 or less' => 'creature_or_planeswalker_mv_le_5',
        // `Destroy target nonland permanent with mana value 2 or less.`: anyone's; see Game::matchesKind().
        'target nonland permanent with mana value 1 or less' => 'nonland_mv_le_1',
        'target nonland permanent with mana value 2 or less' => 'nonland_mv_le_2',
        'target nonland permanent with mana value 3 or less' => 'nonland_mv_le_3',
        'target nonland permanent with mana value 4 or less' => 'nonland_mv_le_4',
        'target nonland permanent with mana value 5 or less' => 'nonland_mv_le_5',
        // `exile target nonland permanent an opponent controls with mana value 2 or less`; see Game::matchesKind().
        'target nonland permanent an opponent controls with mana value 1 or less' => 'nonland_opp_mv_le_1',
        'target nonland permanent you don\'t control with mana value 1 or less' => 'nonland_opp_mv_le_1',
        'target nonland permanent with mana value 1 or less an opponent controls' => 'nonland_opp_mv_le_1',
        'target nonland permanent an opponent controls with mana value 2 or less' => 'nonland_opp_mv_le_2',
        'target nonland permanent you don\'t control with mana value 2 or less' => 'nonland_opp_mv_le_2',
        'target nonland permanent with mana value 2 or less an opponent controls' => 'nonland_opp_mv_le_2',
        'target nonland permanent an opponent controls with mana value 3 or less' => 'nonland_opp_mv_le_3',
        'target nonland permanent you don\'t control with mana value 3 or less' => 'nonland_opp_mv_le_3',
        'target nonland permanent with mana value 3 or less an opponent controls' => 'nonland_opp_mv_le_3',
        'target nonland permanent an opponent controls with mana value 4 or less' => 'nonland_opp_mv_le_4',
        'target nonland permanent you don\'t control with mana value 4 or less' => 'nonland_opp_mv_le_4',
        'target nonland permanent with mana value 4 or less an opponent controls' => 'nonland_opp_mv_le_4',
        'target nonland permanent an opponent controls with mana value 5 or less' => 'nonland_opp_mv_le_5',
        'target nonland permanent you don\'t control with mana value 5 or less' => 'nonland_opp_mv_le_5',
        'target nonland permanent with mana value 5 or less an opponent controls' => 'nonland_opp_mv_le_5',
        'target nonwhite creature' => 'creature_noncolor_W',
        'target nonblue creature' => 'creature_noncolor_U',
        'target nonred creature' => 'creature_noncolor_R',
        'target nongreen creature' => 'creature_noncolor_G',
        'target white creature' => 'creature_color_W',
        'target blue creature' => 'creature_color_U',
        'target black creature' => 'creature_color_B',
        'target red creature' => 'creature_color_R',
        'target green creature' => 'creature_color_G',
        'target non-zombie creature' => 'creature_nonsub_Zombie',
        'target non-human creature' => 'creature_nonsub_Human',
        'target non-vampire creature' => 'creature_nonsub_Vampire',
        'target non-angel creature' => 'creature_nonsub_Angel',
        'target non-dragon creature' => 'creature_nonsub_Dragon',
        'target non-elf creature' => 'creature_nonsub_Elf',
        'target non-goblin creature' => 'creature_nonsub_Goblin',
        'target non-wall creature' => 'creature_nonsub_Wall',
        'target creature that isn\'t enchanted' => 'creature_unenchanted',
        'target creature card from your graveyard' => 'creature_card_yours',
        'another target creature card from your graveyard' => 'creature_card_yours_other',
        'target legendary creature card from your graveyard' => 'legendary_creature_card_yours',
        'target creature card with mana value 1 or less from your graveyard' => 'creature_card_yours_mv_le_1',
        'target creature card with mana value 2 or less from your graveyard' => 'creature_card_yours_mv_le_2',
        'target creature card with mana value 3 or less from your graveyard' => 'creature_card_yours_mv_le_3',
        'target creature card with mana value 4 or less from your graveyard' => 'creature_card_yours_mv_le_4',
        'target creature card with mana value 5 or less from your graveyard' => 'creature_card_yours_mv_le_5',
        'target creature card with mana value 6 or less from your graveyard' => 'creature_card_yours_mv_le_6',
        'target creature card from a graveyard' => 'creature_card_graveyard',
        'target card from a graveyard' => 'card_graveyard',
        'target card from an opponent\'s graveyard' => 'card_graveyard_opponent',
        'target card from defending player\'s graveyard' => 'card_graveyard_opponent',
        'target creature card from an opponent\'s graveyard' => 'creature_card_graveyard_opponent',
        'target card from your graveyard' => 'card_yours',
        'target instant or sorcery card from your graveyard' => 'instant_sorcery_card_yours',
        'target artifact card from your graveyard' => 'artifact_card_yours',
        'target permanent card from your graveyard' => 'permanent_card_yours',
        'target land card from your graveyard' => 'land_card_yours',
        'target enchantment card from your graveyard' => 'enchantment_card_yours',
        'target card in a graveyard other than a basic land card' => 'card_graveyard_nonbasic',
        'target nonbasic land' => 'nonbasic_land',
        'target spell' => 'spell',
        'target creature spell' => 'creature_spell',
        'target noncreature spell' => 'noncreature_spell',
        // `Counter target spell that targets a creature you control.`, `… that targets you.`
        'target spell that targets a creature you control' => 'spell_targets_your_creature',
        'target spell that targets you' => 'spell_targets_you',
        'target spell that targets you or a creature you control' => 'spell_targets_you_or_creature',
        'target spell with mana value 1 or less' => 'spell_mv_le_1',
        'target spell with mana value 2 or less' => 'spell_mv_le_2',
        'target spell with mana value 3 or less' => 'spell_mv_le_3',
        'target spell with mana value 4 or less' => 'spell_mv_le_4',
        'target instant or sorcery spell' => 'instant_sorcery_spell',
        'target instant or sorcery spell you control' => 'instant_sorcery_spell_yours',
    ];

    /**
     * Enchant lines => what an Aura may be attached to.
     */
    private const array ENCHANT = [
        'creature' => 'creature',
        'land' => 'land',
        'artifact' => 'artifact',
        'enchantment' => 'enchantment',
        'permanent' => 'permanent',
        'creature you control' => 'creature_you_control',
        'creature an opponent controls' => 'creature_opponent',
        'creature you don\'t control' => 'creature_opponent',
        'creature or planeswalker' => 'creature_or_planeswalker',
        'planeswalker' => 'planeswalker',
        'nonland permanent' => 'nonland_permanent',
        'artifact or creature' => 'artifact_or_creature',
        'land you control' => 'land_you_control',
        'creature or vehicle' => 'creature_or_vehicle',
        'player' => 'player',
        'opponent' => 'opponent',
        'tapped creature' => 'tapped_creature',
        'untapped creature' => 'untapped_creature',
        'creature with flying' => 'creature_flying',
        'creature without flying' => 'creature_no_flying',
        'artifact creature' => 'artifact_creature',
        'nonbasic land' => 'nonbasic_land',
        'artifact or enchantment' => 'artifact_or_enchantment',
        'artifact or land' => 'artifact_or_land',
        'nonland permanent an opponent controls' => 'nonland_permanent_opponent',
        'nonland permanent you don\'t control' => 'nonland_permanent_opponent',
        'creature or planeswalker an opponent controls' => 'creature_or_planeswalker_opponent',
        'creature or planeswalker you don\'t control' => 'creature_or_planeswalker_opponent',
        'artifact or creature an opponent controls' => 'artifact_or_creature_opponent',
    ];

    /** Whether the card being parsed is a creature. */
    private static bool $creature = false;

    /** @var string[] The subtypes of the card being parsed: `Whenever a Goblin you control dies, …` on a Goblin includes itself. */
    private static array $subtypes = [];

    /** Whether lines() drops leading ability words, for parse()'s second reading. */
    private static bool $withoutAbilityWords = false;

    /** The most texts remembered of each kind; see {@see remembered()}. */
    private const int KNOWN = 4000;

    /** @var array{effect: array<string, array|null>, effects: array<string, array|null>} */
    private static array $known = ['effect' => [], 'effects' => []];

    /** Every target phrase, as one regular expression. */
    private static ?string $targets = null;

    /**
     * Ability words (rule 207.2c), which have no rules meaning: the text after the dash says everything.
     * Not saga chapters, `Solved`, `Max speed` or keywords such as Exhaust, whose dash does mean something.
     */
    private const ABILITY_WORDS = 'Adamant|Addendum|Alliance|Battalion|Celebration|Sensational Save|Channel|Chroma|Cohort|Constellation|Converge|Corrupted|Council\'s dilemma|Coven|Delirium|Descend \d+|Domain|Eerie|Eminence|Enrage|Fateful hour|Fathomless descent|Ferocious|Flurry|Formidable|Grandeur|Hellbent|Heroic|Imprint|Inspired|Join forces|Kinship|Landfall|Lieutenant|Magecraft|Metalcraft|Morbid|Pack tactics|Paradox|Parley|Radiance|Raid|Rally|Renew|Revolt|Spell mastery|Strange new worlds|Strive|Survival|Sweep|Tempting offer|Threshold|Undergrowth|Valiant|Vivid|Void|Will of the council|Repartee|Infusion|Opus|Disappear|Federation'
        // A name an ability has for its story only: `Fear Gas — CARDNAME can\'t be blocked.`
        .'|(?!(?:Exhaust|Channel|Max speed|Power-up|Boast|Bloodrush|Renew|To solve|Solved|Forecast|Cohort|Companion|Strive|Teamwork|[IVX]+(?:, [IVX]+)*) — )[A-Z][\w\',!-]*(?: [\w\',!-]+){0,5}';

    /** Target kinds that are always a creature. */
    private const array CREATURE_KINDS = [
        'creature', 'creature_other', 'creature_you_control', 'creature_you_control_other', 'creature_opponent', 'attacking_or_blocking', 'attacking', 'attacking_flying', 'attacking_no_flying', 'blocking',
        'creature_flying', 'creature_no_flying', 'tapped_creature', 'untapped_creature',
        'creature_power_ge_2', 'creature_power_ge_3', 'creature_power_ge_4', 'creature_power_ge_5', 'creature_power_ge_6', 'creature_power_le_1', 'creature_power_le_2', 'creature_power_le_3', 'creature_power_le_4',
        'creature_mv_le_1', 'creature_mv_le_2', 'creature_mv_le_3', 'creature_mv_le_4', 'creature_mv_le_5',
        'creature_opp_mv_le_1', 'creature_opp_mv_le_2', 'creature_opp_mv_le_3', 'creature_opp_mv_le_4', 'creature_opp_mv_le_5',
        'creature_noncolor_W', 'creature_noncolor_U', 'creature_noncolor_R', 'creature_noncolor_G', 'creature_unenchanted',
        'creature_color_W', 'creature_color_U', 'creature_color_B', 'creature_color_R', 'creature_color_G',
        'creature_nonsub_Zombie', 'creature_nonsub_Human', 'creature_nonsub_Vampire', 'creature_nonsub_Angel', 'creature_nonsub_Dragon', 'creature_nonsub_Elf', 'creature_nonsub_Goblin', 'creature_nonsub_Wall',
    ];

    /**
     * `Choose …` => the least and most modes chosen (null: as many as there are).
     */
    private const array CHOOSE = [
        'one' => [1, 1],
        'two' => [2, 2],
        'three' => [3, 3],
        'one or both' => [1, 2],
        'one or more' => [1, null],
    ];

    /** A mana cost, e.g. `{2}{G/U}`. */
    private const string COST = '((?:\{[0-9WUBRGCSX\/P]+\})+)';

    /**
     * @param CardDefinition $card With its name, types and text set.
     *
     * @return array{keywords: string[], mana: array|null, entersTapped: bool, counters: int, effects: array[], modes: array[], choose: array|null, aura: array|null, equipment: array|null, triggered: array[], activated: array[], ward: array|null, wardInstances: array[], wardLegacyClauses: array[], targetingTaxes: array[], kicker: string|null, kickerCounters: int, flashback: string|null, cycling: string|null, morph: array|null, levels: array[], unsupported: string[]}
     */
    public static function parse(CardDefinition $card): array
    {
        if (self::$requoted === null && ($cleaved = self::cleaved($card)) !== null) {
            return $cleaved;
        }
        $result = [
            'keywords' => [], 'mana' => null, 'entersTapped' => false, 'counters' => 0, 'effects' => [], 'modes' => [], 'choose' => null,
            'aura' => null, 'equipment' => null, 'triggered' => [], 'activated' => [], 'wardInstances' => [], 'wardLegacyClauses' => [], 'targetingTaxes' => [],
            'ward' => null, 'kicker' => null, 'kickerCounters' => 0, 'entwine' => null, 'flashback' => null, 'cycling' => null, 'cyclingFinds' => null, 'unearth' => null, 'bestow' => null, 'chooses' => null, 'stationBands' => [], 'maxSpeed' => null, 'countsAs' => null, 'yourTurnKeywords' => [], 'otherCounters' => [], 'costReductions' => [], 'altCosts' => [], 'morph' => null, 'levels' => [],
            'entersAs' => null, 'asEnters' => [], 'minusCounters' => 0, 'tappedUnless' => null, 'anthem' => [], 'additionalCost' => null, 'costItems' => [], 'abilityCosts' => [],
            'unsupported' => [],
        ];
        $spell = ! $card->isPermanentCard();
        self::$creature = $card->is('Creature');
        self::$manaX = str_contains((string) ($card->card['manaCost'] ?? ''), '{X}');
        self::$subtypes = $card->subtypes;
        $lines = self::lines($card);
        if ($card->isBattle() && in_array('Siege', $card->subtypes, true)) {
            // What every Siege has without saying so (rule 310.11b); see Battles::effectDefeated().
            self::addTriggers($result, "When CARDNAME is defeated, exile it, then you may cast it transformed without paying its mana cost.", ['defeated'], [['type' => 'defeated', 'self' => true]]);
        }
        $classLevel = 1;
        $said = [];
        $modal = [];
        if (! $spell) {
            $lines = self::withoutModes($lines, $modal);
        }
        // `Choose target spell or permanent that's red or green. Its owner puts it on …`: one thing said twice.
        $lines = preg_replace_callback('/\b([Cc])hoose ((?:up to one )?target [^.,]+)\. Its owner puts it /', fn (array $m) => ($m[1] === 'C' ? 'T' : 't')."he owner of {$m[2]} puts it ", $lines);
        $lines = preg_replace([
            // `CARDNAME deals damage to target spell's controller equal to that spell's mana value.`: the target, and then what is done to its controller.
            "/^CARDNAME (deals (?:\d+ )?damage) to (target \w+)'s controller( equal to )that \w+'s (mana value|power|toughness)\./",
            "/^CARDNAME (deals \d+ damage) to (target \w+)'s controller\./",
        ], ['Choose $2. CARDNAME $1 to its controller$3its $4.', 'Choose $2. CARDNAME $1 to its controller.'], $lines);
        // A flip card that comes back `flipped`, and `that graveyard` of the only opponent.
        $lines = preg_replace(['/\b(return it to the battlefield) flipped\b/', '/(?<=from an opponent\'s graveyard\. If )no cards are in that graveyard/'], ["$1 transformed under its owner's control", "there are no cards in your opponents' graveyards"], $lines);
        $lines = preg_replace('/\b([Dd]iscards?) all (?:of )?the cards in (your|their) hand\b/', '$1 $2 hand', $lines);
        // `they exile cards from their hand equal to …`
        $lines = preg_replace('/\b(exiles?) cards from (your|their) hand equal to ([^.]+)\./', '$1 X cards from $2 hand, where X is $3.', array_map(self::withDifference(...), self::withResults($lines)));
        // `Kicker {G} and/or {1}{U}`: read as one kicker paying both, so either kicker's `if it was kicked with its {G} kicker` happens.
        foreach ($lines as $index => $line) {
            if (preg_match('/^Kicker '.self::COST.' and\/or '.self::COST.'$/', $line, $both)) {
                $lines[$index] = "Kicker {$both[1]}{$both[2]}";
                $lines = array_map(fn (string $other) => (string) preg_replace('/ (was|were) kicked with (?:its|their) (?:\{[^ ]+\}|both) kickers?/', ' $1 kicked', $other), $lines);
            }
        }

        $modesToo = null;
        for ($i = 0; $i < count($lines); $i++) {
            $line = $lines[$i];
            self::chooseMore($modesToo, $result);
            // `Choose one. If CARDNAME was kicked, choose any number instead.`: see chooseMore().
            if (str_starts_with($lines[$i + 1] ?? '', '•') && ! str_contains($line, ' using teamwork, ') && ($modesToo = self::otherModes($line, count(array_filter($lines, fn (string $other) => str_starts_with($other, '•'))))) !== null) {
                $line = $modesToo['line'];
            }

            // Teamwork's `Choose one. If this spell was cast using teamwork, choose both instead.`: entwined by tapping the team.
            if ($spell && isset($result['altCosts']['teamwork']) && preg_match('/^Choose one\. If CARDNAME was cast using teamwork, choose both instead\.?$/', $line)) {
                $bullets = [];
                while (isset($lines[$i + 1]) && str_starts_with($lines[$i + 1], '•')) {
                    // `• Street Justice — Exile …`: the mode's name is flavor.
                    $bullets[] = preg_replace('/^[A-Z][\w\'’ ]* — /u', '', trim(mb_substr($lines[++$i], 1)));
                }
                if (count($bullets) === 2 && self::modes($spell, 'one', $bullets, $result)) {
                    $result['entwine'] = '';
                } else {
                    $unread = array_values(array_filter($bullets, fn (string $bullet) => self::effects($bullet) === null));
                    $result['unsupported'] = [...$result['unsupported'], ...($unread === [] ? [$line] : array_map(fn ($bullet) => "• {$bullet}", $unread))];
                }

                continue;
            }
            if ($spell && ($last = self::modesWorth($lines, $i, $result)) !== null) {
                $i = $last;

                continue;
            }
            // Mystic Confluence: `Choose three. You may choose the same mode more than once.`; see CardDefinition::choices().
            if ($spell && preg_match('/^Choose (up to )?(two|three|four|five)\. You may choose the same mode more than once\.$/', $line, $match)) {
                $bullets = [];
                while (isset($lines[$i + 1]) && str_starts_with($lines[$i + 1], '•')) {
                    $bullets[] = trim(mb_substr($lines[++$i], 1));
                }
                if (self::modes($spell, 'one', $bullets, $result)) {
                    $n = self::amount($match[2]);
                    $result['choose'] = ['min' => $match[1] === '' ? $n : 0, 'max' => $n, 'repeat' => true];
                } else {
                    $unread = array_values(array_filter($bullets, fn (string $bullet) => self::effects($bullet) === null));
                    $result['unsupported'] = [...$result['unsupported'], ...($unread === [] ? [$line] : array_map(fn ($bullet) => "• {$bullet}", $unread))];
                }

                continue;
            }
            // A modal spell's `Choose one —` and its `•` modes.
            if (preg_match('/^Choose (one|two|three|one or both|one or more) —$/u', $line, $match)) {
                $bullets = [];
                while (isset($lines[$i + 1]) && str_starts_with($lines[$i + 1], '•')) {
                    $bullets[] = trim(mb_substr($lines[++$i], 1));
                }
                if (! self::modes($spell, $match[1], $bullets, $result)) {
                    // Each mode not read yet, so the coverage report counts them one by one.
                    $unread = array_values(array_filter($bullets, fn (string $bullet) => self::effects($bullet) === null));
                    $result['unsupported'] = [...$result['unsupported'], ...($unread === [] ? [$line] : array_map(fn ($bullet) => "• {$bullet}", $unread))];
                }

                continue;
            }

            // A level up creature's `LEVEL 2-6`, then its power and toughness, then its abilities at that level.
            if (preg_match('/^LEVEL (\d+)(?:-(\d+)|\+)$/', $line, $match)) {
                $band = ['min' => (int) $match[1], 'max' => isset($match[2]) ? (int) $match[2] : null, 'power' => null, 'toughness' => null, 'keywords' => []];
                if (isset($lines[$i + 1]) && preg_match('/^(\d+)\/(\d+)$/', $lines[$i + 1], $stats)) {
                    [$band['power'], $band['toughness']] = [(int) $stats[1], (int) $stats[2]];
                    $i++;
                }
                while (isset($lines[$i + 1]) && ! preg_match('/^LEVEL /', $lines[$i + 1])) {
                    $keywords = self::keywordList(str_replace(',', ', ', $lines[++$i]));
                    if ($keywords === null && preg_match("/^CARDNAME (can't be blocked)( .+)?\\.$/", $lines[$i], $match)) {
                        $keywords = isset($match[2]) ? self::combatRule($match[1].$match[2]) : ["can't be blocked"];
                    }
                    $before = $result;
                    if ($keywords === null && (self::preventing($lines[$i], $result) || self::triggered($lines[$i], $result) || self::activated($lines[$i], $result) || self::anthem($lines[$i], $result)) && array_diff_key($before, self::AT_LEVELS) === array_diff_key($result, self::AT_LEVELS)) {
                        // Any other ability it has only at that level.
                        foreach (array_keys(self::AT_LEVELS) as $key) {
                            foreach (array_slice(array_keys($result[$key]), count($before[$key])) as $index) {
                                $result[$key][$index]['band'] = [$band['min'], $band['max']];
                            }
                        }
                    } elseif ($keywords === null) {
                        $result = $before;
                        $result['unsupported'][] = "{$line}: {$lines[$i]}";
                    } else {
                        $band['keywords'] = [...$band['keywords'], ...$keywords];
                    }
                }
                $result['levels'][] = $band;

                continue;
            }

            // A Class's `{2}{G}: Level 2`, then the abilities it gains at that level (rule 716).
            if (! $spell && in_array('Class', $card->subtypes, true) && preg_match('/^((?:\{[0-9WUBRGC\/]+\})+): Level (\d+)$/', $line, $match)) {
                $classLevel = (int) $match[2];
                $result['activated'][] = ['text' => $line, 'cost' => ['mana' => $match[1]], 'effects' => [['type' => 'class_level', 'amount' => $classLevel, 'self' => true]], 'sorcery' => true, 'once' => false, 'fromLevel' => $classLevel - 1];

                continue;
            }
            // A Case (rule 719): `To solve — …` asks at its controller's end step; what follows `Solved —` it has from then on, as a Class at its second level.
            if (! $spell && preg_match('/^To solve — (.+)\.$/u', $line, $match) && in_array('Case', $card->subtypes, true)) {
                $before = $result;
                if (self::triggered('At the beginning of your end step, if '.lcfirst($match[1]).', you gain 1 life.', $result) && count($result['triggered']) === count($before['triggered']) + 1) {
                    $ability = array_pop($result['triggered']);
                    $result['triggered'][] = ['text' => $line, 'effects' => array_map(fn (array $effect) => ['type' => 'solve', 'self' => true] + $effect, $ability['effects']), 'unsolved' => true] + $ability;
                } else {
                    $result = $before;
                    $result['unsupported'][] = $line;
                }

                continue;
            }
            // `Harness CARDNAME.` is the same for an Infinity Stone, and `∞ — …` what it has from then on (rule 702.186).
            if (! $spell && (preg_match('/^Solved — (.+)$/u', $line, $match) && in_array('Case', $card->subtypes, true) || preg_match('/^∞ — (.+)$/u', $line, $match))) {
                [$classLevel, $line] = [2, $match[1]];
            }
            // Spree (rule 702.172): `+ {1} — …` modes, each an additional cost; one or more of them.
            // Tiered: `• Insight — {1} — …` modes, each an additional cost; exactly one of them.
            if ($spell && preg_match('/^(Spree|Tiered)\.?$/', $line, $kind)) {
                [$modes, $read, $tiered] = [[], true, $kind[1] === 'Tiered'];
                while (isset($lines[$i + 1]) && preg_match($tiered ? '/^• [^—]+ — '.self::COST.' — (.+)$/u' : '/^\+ '.self::COST.' — (.+)$/u', $lines[$i + 1], $match)) {
                    $i++;
                    if (str_contains($match[1], 'X') || ($effects = self::effects($match[2])) === null) {
                        $result['unsupported'][] = $lines[$i];
                        $read = false;
                    } else {
                        $modes[] = ['text' => $match[2], 'effects' => $effects, 'cost' => $match[1]];
                    }
                }
                if (! $read) {
                    continue;
                }
                if (count($modes) >= 2 && $result['modes'] === []) {
                    $result['modes'] = $modes;
                    $result['choose'] = ['min' => 1, 'max' => $tiered ? 1 : count($modes)];
                } else {
                    $result['unsupported'][] = $kind[1];
                }

                continue;
            }
            // Outlast (rule 702.107): `{cost}, {T}: Put a +1/+1 counter on CARDNAME. Activate only as a sorcery.`
            if (preg_match('/^Outlast '.self::COST.'$/', $line, $match)) {
                $line = "{$match[1]}, {T}: Put a +1/+1 counter on CARDNAME. Activate only as a sorcery.";
            }
            // `{2}{B}: Return CARDNAME from your graveyard to your hand.`: see Game::regrow().
            // Also `… to the battlefield tapped.` (Haunted Dead, Tunnel Rats).
            if (preg_match('/^([^:"]+): Return CARDNAME from your graveyard to (your hand|the battlefield(?: tapped)?)\.(?: Activate only ([^.]+)\.)?$/', $line, $match) && ($cost = preg_match('/^'.self::COST.'$/', $match[1]) ? ['mana' => $match[1], 'items' => []] : self::costOf($match[1])) !== null && ! str_contains($cost['mana'], 'X')
                && (! isset($match[3]) || ($limits = self::activationLimits($match[3])) !== null && ! $limits['once'] && ! $limits['ever'])) {
                $result['altCosts']['regrow'] = $cost['mana'];
                if ($cost['items'] !== []) {
                    $result['costItems']['regrow'] = $cost['items'];
                }
                if ($match[2] !== 'your hand') {
                    $result['altCosts']['regrowTo'] = str_replace(['the ', ' '], ['', '_'], $match[2]);
                }
                if (isset($match[3])) {
                    $result['altCosts']['regrowOnly'] = implode(' AND ', array_filter([$limits['sorcery'] ? 'sorcery' : '', $limits['only'] ?? '']));
                }

                continue;
            }
            // A static ability that a Class or a Case has only from a later level on.
            if ($classLevel > 1 && ! $spell && self::fromLevel($line, $classLevel, $result)) {
                continue;
            }
            // `You have protection from everything.`: can't be the target, and damage is prevented; see ChoiceText.
            if (self::protectsYou($line, $result)) {
                continue;
            }
            // Static lines that work like keywords.
            $statics = [
                'You have no maximum hand size.' => 'no maximum hand size', 'Players have no maximum hand size.' => 'players have no maximum hand size', 'Skip your draw step.' => 'skip your draw step', 'You may play an additional land on each of your turns.' => 'additional land', 'You may play lands from your graveyard.' => 'lands from graveyard',
                'If CARDNAME is in your opening hand, you may begin the game with it on the battlefield.' => 'leyline',
                // Read by GameMode::problems().
                'A deck can have any number of cards named CARDNAME.' => 'any number', 'A deck can have up to seven cards named CARDNAME.' => 'any number', 'A deck can have up to nine cards named CARDNAME.' => 'any number',
                'You have hexproof.' => 'you have hexproof', 'You have shroud.' => 'you have shroud',
                'CARDNAME stays attached.' => 'stays attached', 'CARDNAME keeps Auras attached.' => 'keeps auras attached',
                // Read by Game::regenerate().
                'If CARDNAME would be destroyed, regenerate it.' => 'always regenerates',
                // Read by Game::whyNotCast().
                "Your opponents can't cast spells during your turn." => 'opponents cast nothing on your turn',
                // Chromatic Lantern; read by Game::manaSources().
                'Lands you control have "{T}: Add one mana of any color."' => 'lands tap for any color',
                'You may look at the top card of your library any time.' => 'look at top any time',
                // Asked by Game::maySeeUnder().
                "You may look at face-down creatures you don't control any time." => 'look at face-down any time',
                'You may look at face-down creatures your opponents control any time.' => 'look at face-down any time',
                // Asked by Game::effectScry().
                'You may look at an additional two cards each time you surveil.' => 'surveils two more',
                // Asked by Game::umbraArmor().
                'If enchanted land would be destroyed, instead sacrifice CARDNAME and that land gains indestructible until end of turn.' => 'dies for its host',
                'If another creature you control with a +1/+1 counter on it would be destroyed, instead remove all +1/+1 counters from it and all damage already dealt to it is healed.' => 'counters for its life',
                // Asked by FaceDown::seenInExile().
                'You may look at cards exiled with CARDNAME.' => 'look at exiled with',
                // Shown on the board; see MatchMessageBuilder::side().
                'Play with the top card of your library revealed.' => 'top revealed',
                'Your opponents play with the top card of their libraries revealed.' => 'opponents top revealed',
                'Play with your hand revealed.' => 'hand revealed',
                'Your opponents play with their hands revealed.' => 'opponents hands revealed',
                'Players play with their hands revealed.' => 'all hands revealed',
                'You may look at the top card of your opponents\' libraries any time.' => 'look at their top any time',
                // Read by Game::playableFromTop().
                'You may play lands from the top of your library.' => 'lands from top',
                'You may play lands and cast spells from the top of your library.' => 'play from top',
                'You may cast creature spells from the top of your library.' => 'creatures from top',
                // Daybound sets it to day as it enters when it is neither (rule 702.145); see Game::dayNight().
                "If it's neither day nor night, it becomes day as CARDNAME enters." => 'daybound',
                "Cards in graveyards can't be the targets of spells or abilities." => "cards in graveyards can't be targets",
                'If CARDNAME would be put into a graveyard from anywhere, exile it instead.' => 'exile instead of graveyard',
                "If CARDNAME would be put into a graveyard from anywhere, reveal CARDNAME and shuffle it into its owner's library instead." => 'shuffle instead of graveyard',
                // A preparation card; see CardDefinition::$prepare.
                'CARDNAME enters prepared.' => 'enters prepared',
                'CARDNAME enters under the control of an opponent of your choice.' => 'enters theirs',
                // Both halves of a split card at once; see CardDefinition::$split.
                'Fuse' => 'fuse', 'Fuse.' => 'fuse',
                // Converge: counters for each color spent, as sunburst does for a creature.
                'Converge — CARDNAME enters with a +1/+1 counter on it for each color of mana spent to cast it.' => 'sunburst',
                // Read by Game::canBlock().
                "Creatures with power less than CARDNAME's power can't block it." => "can't be blocked by lesser power",
                "CARDNAME can't block creatures with flying." => "can't block flying",
                // Read ahead (rule 714.3a): the controller may start a Saga on a later chapter; Game always starts it on chapter I, which is one of the legal choices.
                'Read ahead' => 'read ahead',
                // Rule 502.3: untapping it anyway is always one of the legal choices, and Game always does.
                'You may choose not to untap CARDNAME during your untap step.' => 'may not untap',
                // Read by Game::declareAttackers() and Game::declareBlockers().
                "CARDNAME can't attack or block alone." => "can't attack or block alone",
                "CARDNAME can't attack alone." => "can't attack alone",
                "CARDNAME can't block alone." => "can't block alone",
                // Read by Game::gainLife().
                // Two players: who can't lose is whose opponent can't win. See Game::cantLose().
                "You can't lose the game." => "you can't lose the game",
                "You can't lose the game and your opponents can't win the game." => "you can't lose the game",
                "You can't win the game and your opponents can't lose the game." => "your opponents can't lose the game",
                // Read by Game::searchable().
                "Players can't search libraries." => "players can't search libraries",
                "Spells and abilities your opponents control can't cause their controller to search their library." => "opponents can't make themselves search",
                'If an opponent would search a library, that player searches the top four cards of that library instead.' => 'opponents search only the top four',
                // Read by Game::lifeLostTo().
                'Damage that would reduce your life total to less than 1 reduces it to 1 instead.' => 'life stays at 1',
                'As long as you have 7 or more life, damage that would reduce your life total to less than 7 reduces it to 7 instead.' => 'life stays at 7',
                "Your life total can't change." => "life can't change",
                "Permanents can't phase in." => "permanents can't phase in",
                "Players can't gain life." => "players can't gain life",
                "Your opponents can't gain life." => "opponents can't gain life",
                "You can't gain life." => "you can't gain life",
                "Each opponent can't gain life." => "opponents can't gain life",
                "Enchanted player can't gain life." => "enchanted player can't gain life",
                // Its colors are those the card has everywhere already.
                'CARDNAME is colorless.' => 'devoid',
                'CARDNAME is all colors.' => 'is all colors',
                // Read by Game::copyOnStack().
                "CARDNAME can't be copied." => "can't be copied",
            ];
            if (($companion = self::companion($line)) !== null) {
                $result['keywords'][] = $companion;

                continue;
            }
            if (! $spell && preg_match('/^CARDNAME escapes with (\w+) \+1\/\+1 counters? on it\.$/', $line, $m) && is_int($n = self::amount($m[1]))) {
                $result['keywords'][] = "escapes with {$n}";

                continue;
            }
            if (! $spell && preg_match('/^CARDNAME can be attached only to an? (.+)\.$/', $line, $m) && ($host = ObjectText::read($m[1])) !== null && $host['rest'] === '' && $host['creatures']) {
                $result['keywords'][] = "attached only to {{$host['selector']}}";

                continue;
            }
            if (isset($statics[$line]) && (! $spell || str_ends_with($statics[$line], ' instead of graveyard') || in_array($statics[$line], ['devoid', 'is all colors', "can't be copied"], true))) {
                $result['keywords'][] = $statics[$line];

                continue;
            }
            // `Delirium — CARDNAME has cascade as long as …`: see Game::cascade().
            if (preg_match('/^(?:'.self::ABILITY_WORDS.' — )?CARDNAME has cascade as long as (.+)\.$/u', $line, $m) && ($if = self::condition($m[1])) !== null) {
                $result['keywords'][] = "cascade if {$if}";
                $result['triggered'][] = ['text' => 'Cascade', 'event' => 'cascade', 'effects' => [['type' => 'cascade']]];

                continue;
            }
            if (($certain = self::uncountered($line)) !== null && (! $spell || str_contains($certain, ' own '))) {
                $result['keywords'][] = $certain;

                continue;
            }
            // `Cast CARDNAME only during combat.`, `Spend only black mana on X.`: a spell says it of itself, too.
            if (($only = self::ownLimit($line) ?? self::ownMana($line)) !== null) {
                $result['keywords'][] = $only;

                continue;
            }
            if (($flash = self::flashes($line)) !== null && (! $spell || str_starts_with($flash, 'flash own '))) {
                $result['keywords'][] = $flash;

                continue;
            }
            if (! $spell && ($loyalty = self::loyaltyRule($line)) !== null) {
                $result['keywords'][] = $loyalty;

                continue;
            }
            if (! $spell && ($unspent = self::unspentMana($line)) !== null) {
                $result['keywords'][] = $unspent;

                continue;
            }
            if (! $spell && ($more = self::moreCounters($line)) !== null) {
                $result['keywords'][] = $more;

                continue;
            }
            if (! $spell && ($bonus = self::bonusOfItsOwn($line)) !== null) {
                $result['anthem'][] = $bonus;

                continue;
            }
            if (! $spell && ($crews = self::crewing($line)) !== null) {
                $result['activated'][] = $crews;

                continue;
            }
            if (! $spell && ($stands = self::standingRule($line)) !== null) {
                $result['keywords'][] = $stands;

                continue;
            }
            if (! $spell && ($enter = self::othersEnterWithCounters($line)) !== null) {
                array_push($result['keywords'], ...$enter);

                continue;
            }
            // Wild Growth, Utopia Sprawl: `Whenever enchanted land is tapped for mana, its controller adds an additional {G}.`; see ManaSources::extraMana().
            if (! $spell && ($result['aura']['enchant'] ?? null) !== null && preg_match('/^Whenever enchanted (?:land|Plains|Island|Swamp|Mountain|Forest) is tapped for mana, its controller adds (an additional .+)\.$/', $line, $match)
                && ($more = self::moreMana($match[1])) !== null && (! str_contains($more, 'chosen') || str_starts_with((string) $result['chooses'], 'color'))) {
                $result['keywords'][] = "enchanted land adds {$more}";

                continue;
            }
            if (! $spell && self::preventing($line, $result)) {
                continue;
            }
            if (! $spell && self::goingElsewhere($line, $result)) {
                continue;
            }
            if (! $spell && self::replacing($line, $result)) {
                continue;
            }
            // `X can't be greater than the number of players in the game.`: see ChosenX::mostXToCast().
            // `A deck can have any number of cards named CARDNAME.`: read by GameMode::problems().
            if ($spell && preg_match('/^A deck can have (?:any number of|up to \w+) cards named CARDNAME\.$/', $line)) {
                continue;
            }
            if ($spell && preg_match('/^X can\'t be greater than ([^.]+)\.$/', $line, $match) && ($most = self::quantity($match[1])) !== null) {
                $result['keywords'][] = "most x {$most}";

                continue;
            }
            // Loxodon Smiter, Dodecapod; see Game::discardCards().
            if (! $spell && preg_match('/^If a spell or ability an opponent controls causes you to discard CARDNAME, put it onto the battlefield(?: with (\w+) \+1\/\+1 counters on it)? instead of putting it into your graveyard\.$/', $line, $match) && (! isset($match[1]) || is_int(self::amount($match[1])))) {
                $result['keywords'][] = 'enters when discarded '.(isset($match[1]) ? self::amount($match[1]) : 0);

                continue;
            }
            if (! $spell && ($luck = preg_replace(array_keys(self::LUCK), self::LUCK, $line)) !== $line) {
                $result['keywords'][] = $luck;

                continue;
            }
            if (! $spell && ($more = self::tappingMakes($line)) !== null) {
                array_push($result['keywords'], ...$more);

                continue;
            }
            // `If you would gain life, you gain that much life plus 1 instead.`: see Game::gainLife().
            if (! $spell && preg_match('/^If you would gain life, you gain that much life plus (\w+) instead\.$/', $line, $match) && is_int($n = self::amount($match[1]))) {
                $result['keywords'][] = "gain life plus {$n}";

                continue;
            }
            // Read separate metadata without changing the legacy recognition/payment branches below.
            if (! $spell && preg_match('/^Whenever CARDNAME becomes the target of a spell or ability an opponent controls, counter that spell or ability unless its controller pays (?:(?<mana>'.self::COST.')|(?<life>\d+) life)\.$/', $line, $wardClause)) {
                $result['wardLegacyClauses'][] = ($wardClause['mana'] ?? '') !== '' ? ['mana' => $wardClause['mana']] : ['life' => (int) $wardClause['life']];
            }
            if (! $spell && preg_match('/^Spells your opponents cast that target CARDNAME cost (?:((?:\{\d+\})+) more|an additional (\d+) life) to cast\.$/', $line, $targetingTax)) {
                $result['targetingTaxes'][] = isset($targetingTax[2]) ? ['life' => (int) $targetingTax[2]] : ['mana' => $targetingTax[1]];
            }
            // Historical Frost Titan approximation; opt-in Ward execution keeps its payer wording separate.
            if (! $spell && $result['ward'] === null && preg_match('/^Whenever CARDNAME becomes the target of a spell or ability an opponent controls, counter that spell or ability unless its controller pays (?:('.self::COST.')|(\d+) life)\.$/', $line, $match)) {
                $result['ward'] = ($match[1] ?? '') !== '' ? ['mana' => $match[1]] : ['life' => (int) $match[3]];

                continue;
            }
            // `Spells your opponents cast that target CARDNAME cost {2} more to cast.`: ward's cost without the counter; see Game::wardCost().
            if (! $spell && $result['ward'] === null && preg_match('/^Spells your opponents cast that target CARDNAME cost (?:((?:\{\d+\})+) more|an additional (\d+) life) to cast\.$/', $line, $match)) {
                $result['ward'] = (isset($match[2]) ? ['life' => (int) $match[2]] : ['mana' => $match[1]]) + ['tax' => true];

                continue;
            }
            // A characteristic-defining ability (rule 604.3): `CARDNAME's power and toughness are each equal to the number of lands you control.`
            if (! $spell && preg_match("/^CARDNAME's (power and toughness are each|power is|toughness is) equal to the number of (?:(lands|creatures|artifacts|enchantments|Forests|Islands|Mountains|Plains|Swamps) you control|cards in your (hand|graveyard)|(creature) cards in your graveyard)\\.$/", $line, $match)) {
                $of = match (true) {
                    ($match[4] ?? '') !== '' => 'creature cards in graveyard',
                    ($match[3] ?? '') !== '' => $match[3],
                    default => strtolower($match[2]),
                };
                if (! self::countsFor($result, $of, $match[1])) {
                    $result['unsupported'][] = $line;
                }

                continue;
            }
            // `CARDNAME's power is equal to the number of Rats you control.`, `… of Lesson cards in your graveyard`: counted by Game::perCount().
            if (! $spell && preg_match("/^CARDNAME's (power and toughness are each|power is|toughness is) equal to the number of (?:([A-Z][a-z]+) you control|([A-Z][a-z]+) cards in your graveyard)\\.$/", $line, $match)
                && ($type = self::subtypeOf(($match[3] ?? '') !== '' ? $match[3] : $match[2])) !== null) {
                if (! self::countsFor($result, (($match[3] ?? '') !== '' ? 'gy:{' : 'yours:{').self::typeSelector($type).'}', $match[1])) {
                    $result['unsupported'][] = $line;
                }

                continue;
            }
            // `CARDNAME gets +1/+1 for each artifact you control.`: read by Game::scaling().
            if (! $spell && preg_match('/^CARDNAME gets \+(\d+)\/\+(\d+) for each (artifact|creature|other creature|land|enchantment) you control\.$/', $line, $match)) {
                $result['keywords'][] = "gets +{$match[1]}/+{$match[2]} for each {$match[3]}";

                continue;
            }
            // `CARDNAME gets +1/+1 for each creature you control with a +1/+1 counter on it.`; see Game::countYours().
            if (! $spell && preg_match('/^CARDNAME gets \+(\d+)\/\+(\d+) for each creature you control with an? \+1\/\+1 counter on it\.$/', $line, $match)) {
                $result['keywords'][] = "gets +{$match[1]}/+{$match[2]} for each countered creature";

                continue;
            }
            // `CARDNAME gets +1/+0 for each card in your hand.`, `… for each creature card in your graveyard.`; counted by Game::perCount().
            if (! $spell && preg_match('/^CARDNAME gets \+(\d+)\/\+(\d+) for each (?:card in your hand|(creature |artifact |land |instant |sorcery |[A-Z][a-z]+ )?card in your graveyard)\.$/', $line, $match)) {
                $result['keywords'][] = "gets +{$match[1]}/+{$match[2]} for each ".(str_ends_with($line, 'hand.') ? 'hand' : self::per([3 => $match[3] ?? '', 5 => 'graveyard']));

                continue;
            }
            // `CARDNAME gets +2/+0 for each Mountain you control.`, `… for each other Elf you control.`, `… for each Aura attached to it.`
            if (! $spell && preg_match('/^CARDNAME gets \+(\d+)\/\+(\d+) for each (?:(other )?([A-Z][a-z]+) you control|(Aura|Equipment|Aura and Equipment) attached to it)\.$/', $line, $match)) {
                $result['keywords'][] = "gets +{$match[1]}/+{$match[2]} for each ".(($match[5] ?? '') !== '' ? 'attached:'.str_replace(' and ', '|', $match[5]) : $match[3].'sub:'.$match[4]);

                continue;
            }
            // `CARDNAME costs {1} less to cast for each creature in your party.`: read by Game::paymentFor().
            $eachCost = fn (string $each) => match ($each) {
                'creature in your party' => 'party',
                'opponent you have' => 'opponent',
                'card in your hand' => 'card',
                'instant and sorcery card in your graveyard' => 'graveyard_spell',
                'creature card in your graveyard' => 'graveyard_creature',
                'card in your graveyard' => 'graveyard_card',
                default => strtok($each, ' '),
            };
            $eachCostPattern = 'creature in your party|artifact you control|creature you control|land you control|card in your hand|opponent you have|instant and sorcery card in your graveyard|creature card in your graveyard|card in your graveyard';
            if (preg_match('/^(?:This spell|CARDNAME) costs \{(\d+)\} less to cast for each ('.$eachCostPattern.')\.$/', $line, $match)) {
                $result['keywords'][] = "costs {$match[1]} less for each ".$eachCost($match[2]);

                continue;
            }
            // `CARDNAME costs {1} less to cast for each Goblin you control.`, `… for each Lesson card in your graveyard.`
            if (preg_match('/^(?:This spell|CARDNAME) costs \{(\d+)\} less to cast for each ([A-Z][a-z]+) (you control|card in your graveyard)\.$/', $line, $match) && ($type = self::subtypeOf($match[2])) !== null) {
                $result['keywords'][] = "costs {$match[1]} less for each ".($match[3] === 'you control' ? 'yours:' : 'gy:').'{'.self::typeSelector($type).'}';

                continue;
            }
            // `CARDNAME costs {1} less to cast if you control a Wizard.`
            if (preg_match('/^(?:This spell|CARDNAME) costs \{(\d+)\} less to cast if you control an? ([A-Z][a-z]+|artifact|enchantment|legendary creature)\.$/', $line, $match)) {
                $result['keywords'][] = "costs {$match[1]} less if you control {$match[2]}";

                continue;
            }
            if (preg_match('/^(?:This spell|CARDNAME) costs \{(\d+)\} less to cast if (.+)\.$/', $line, $match) && ($if = self::condition($match[2])) !== null) {
                $result['keywords'][] = "costs {$match[1]} less when {$if}";
                continue;
            }
            if (preg_match('/^(?:This spell|CARDNAME) costs \{(\d+)\} less to cast if it targets a tapped creature\.$/', $line, $match)) {
                $result['keywords'][] = "costs {$match[1]} less if it targets a tapped creature";

                continue;
            }
            $kinds = ['' => 'any', 'Instant and sorcery ' => 'instant_sorcery', 'Creature ' => 'creature', 'Noncreature ' => 'noncreature', 'Artifact ' => 'artifact', 'Enchantment ' => 'enchantment'];
            // `Creature spells you cast cost {1} less to cast for each creature card in your graveyard.`
            if (! $spell && preg_match('/^(Instant and sorcery |Creature |Noncreature |Artifact |Enchantment )?[Ss]pells you cast cost \{(\d+)\} less to cast(?: for each ('.$eachCostPattern.'))?\.$/', $line, $match)) {
                $result['costReductions'][] = ['kind' => $kinds[$match[1]], 'amount' => (int) $match[2]] + (($match[3] ?? '') !== '' ? ['each' => $eachCost($match[3])] : []);

                continue;
            }
            // Thalia: `Noncreature spells cost {1} more to cast.`, every player's, or only opponents'.
            if (! $spell && preg_match('/^(Instant and sorcery |Creature |Noncreature |Artifact |Enchantment )?[Ss]pells( your opponents cast)? cost \{(\d+)\} more to cast\.$/', $line, $match)) {
                $result['costReductions'][] = ['kind' => $kinds[$match[1]], 'amount' => -(int) $match[3], 'who' => $match[2] !== '' ? 'opponents' : 'all'];

                continue;
            }
            // The Medallions and `Dragon spells you cast cost {1} less to cast.`
            if (! $spell && preg_match('/^(White|Blue|Black|Red|Green|[A-Z][a-z]+) spells you cast cost \{(\d+)\} less to cast\.$/', $line, $match)
                && ($kind = ['White' => 'color_W', 'Blue' => 'color_U', 'Black' => 'color_B', 'Red' => 'color_R', 'Green' => 'color_G'][$match[1]] ?? (($type = self::subtypeOf($match[1])) !== null ? "subtype_{$type}" : null)) !== null) {
                $result['costReductions'][] = ['kind' => $kind, 'amount' => (int) $match[2]];

                continue;
            }
            if (! $spell && preg_match("/^(?:Chef's Knife (?:-|—) )?During your turn, CARDNAME has (.+?)\\.$/u", $line, $match) && ($keywords = self::keywordList($match[1])) !== null) {
                $result['yourTurnKeywords'] = [...$result['yourTurnKeywords'], ...$keywords];

                continue;
            }
            if (! $spell && preg_match('/^Max speed — (.+)$/u', $line, $match)) {
                $before = $result;
                if (preg_match('/^CARDNAME (?:gets ([+-]\d+)\/([+-]\d+)(?: and has (.+?))?|has (.+?))\.?$/', $match[1], $has)
                    && ($keywords = self::keywordList(($has[3] ?? '') !== '' ? $has[3] : ($has[4] ?? ''))) !== null) {
                    $result['maxSpeed'] = ['power' => (int) ($has[1] ?? 0), 'toughness' => (int) ($has[2] ?? 0), 'keywords' => $keywords];
                } elseif (self::replacing($match[1], $result) || self::triggered($match[1], $result) || self::activated($match[1], $result) || self::anthem($match[1], $result)) {
                    foreach (['triggered', 'activated', 'anthem'] as $key) {
                        foreach (array_slice(array_keys($result[$key]), count($before[$key])) as $index) {
                            $result[$key][$index]['maxSpeed'] = true;
                        }
                    }
                } else {
                    $result = $before;
                    $result['unsupported'][] = $line;
                }

                continue;
            }
            // A Spacecraft's `12+ | Flying, lifelink`: what it has with that many charge counters.
            if (! $spell && preg_match('/^(\d+)\+ \| (.+)$/', $line, $match)) {
                $before = $result;
                if (($keywords = self::keywordList(rtrim($match[2], '.'))) !== null) {
                    $result['stationBands'][] = ['min' => (int) $match[1], 'keywords' => $keywords];
                } elseif (self::triggered($match[2], $result) || self::activated($match[2], $result) || self::anthem($match[2], $result)) {
                    foreach (['triggered', 'activated', 'anthem'] as $key) {
                        foreach (array_slice(array_keys($result[$key]), count($before[$key])) as $index) {
                            $result[$key][$index]['charge'] = (int) $match[1];
                        }
                    }
                    $result['stationBands'][] = ['min' => (int) $match[1], 'keywords' => []];
                } else {
                    $result = $before;
                    $result['unsupported'][] = $line;
                }

                continue;
            }
            if ($classLevel > 1) {
                $before = $result;
                if (! $spell && (self::triggered($line, $result) || self::activated($line, $result) || self::anthem($line, $result))) {
                    foreach (['triggered', 'activated', 'anthem'] as $key) {
                        foreach (array_slice(array_keys($result[$key]), count($before[$key])) as $index) {
                            $result[$key][$index]['classLevel'] = $classLevel;
                        }
                    }
                } elseif (! in_array('Case', $card->subtypes, true) || ! self::anthem('As long as CARDNAME is solved, '.lcfirst((string) preg_replace('/^(?=CARDNAME)/', '', $line)), $result)) {
                    $result = $before;
                    $result['unsupported'][] = $lines[$i];
                }

                continue;
            }

            if (self::keywords($line, $result, $spell)
                || self::makesMana($line, $result)
                || self::entersTapped($line, $result)
                || (! $spell && self::restriction($line, $result))
                || (! $spell && self::anthem($line, $result))
                || self::additionalCost($line, $result)
                || (($card->isAura() || $result['bestow'] !== null || str_contains($card->text, self::BECOMES_AN_AURA)) && self::aura($line, $result))
                || (($card->isEquipment() || $card->isFortification()) && self::equipment($line, $result))
                || (($card->isPlaneswalker() || $card->loyalty !== null) && self::loyalty($line, $result))
                || (in_array('Saga', $card->subtypes, true) && self::chapter($line, $result))
                || ((! $spell || preg_match('/^(?:[A-Z][\w ]* — )?When you cast CARDNAME\b/u', $line)) && self::triggered($line, $result))
                || ((! $spell || str_contains($line, 'Discard CARDNAME:') || preg_match('/^[^".]*Exile CARDNAME from your graveyard(?:, [^".:]+)?: /', $line) || preg_match('/^(?:Reinforce |Forecast — )/u', $line)) && self::activated($line, $result))) {
                continue;
            }

            // `You may cast creature spells from the top of your library.`, `You may cast CARDNAME from your graveyard.`; see PlayText.
            if (! $spell && ($about = self::aboutExiled($line) ?? self::spendsAnyMana($line) ?? self::lentAbilities($line)) !== null) {
                array_push($result['keywords'], ...(array) $about);

                continue;
            }
            if (! $spell && ($elsewhere = self::isElsewhere($line)) !== null) {
                $result['keywords'][] = $elsewhere;

                continue;
            }
            if (($standing = self::standingPlay($line)) !== null && (! $spell || str_contains($standing, '"self":true'))) {
                $result['keywords'][] = $standing;

                continue;
            }

            if (self::costChange($line, $result, $spell) || ! $spell && self::abilitiesCost($line, $result) || self::castingCost($line, $result, $spell)) {
                continue;
            }
            if (! $spell) {
                if (! self::lastingThere($line, $result, $card) && ! self::conditional($line, $result, $card) && ! self::counting($line, $result) && ! self::entersAsSaid($line, $result)) {
                    $result['unsupported'][] = $line;
                }

                continue;
            }

            // A haunt spell's `When the creature CARDNAME haunts dies, …`, from exile.
            // `When you cycle CARDNAME, …`, `When CARDNAME is put into your graveyard from your library, …`: of an instant or sorcery, too.
            if (preg_match('/^When (?:the creature CARDNAME haunts dies|you cycle CARDNAME|CARDNAME is put into your graveyard from your library|a spell or ability an opponent controls causes you to discard CARDNAME|you discard CARDNAME), /', $line) && self::triggered($line, $result)) {
                continue;
            }
            // Punishing Fire: `Whenever an opponent gains life, you may pay {R}. If you do, return CARDNAME from your graveyard to your hand.`
            if (self::worksThere($line, $result, 'triggered') || self::worksThere($line, $result, 'activated')) {
                continue;
            }
            // Snuff Out: `If you control a Swamp, you may pay 4 life rather than pay CARDNAME's mana cost.`, and casting free if you control a Dragon.
            if (preg_match("/^(?:If you control an? ([A-Z][a-z]+), you may (?:pay (\\w+) life rather than pay CARDNAME's mana cost|cast CARDNAME without paying its mana cost)|You may cast CARDNAME without paying its mana cost if you control an? ([A-Z][a-z]+))\\.$/", $line, $pitch)
                && (($pitch[2] ?? '') === '' || is_int(self::amount($pitch[2])))) {
                $result['altCosts']['conditional'] = '';
                $result['keywords'][] = 'conditional control '.(($pitch[1] ?? '') !== '' ? $pitch[1] : $pitch[3]);
                if (($pitch[2] ?? '') !== '') {
                    $result['keywords'][] = 'conditional life '.self::amount($pitch[2]);
                }

                continue;
            }
            // Pitch spells: `You may exile a blue card from your hand rather than pay CARDNAME's mana cost.`, or sacrifice a nontoken creature of a color; see Game::pitchFodder().
            if (preg_match("/^(If it's not your turn, )?you may (?:pay (\\w+) life and )?(exile an? (white|blue|black|red|green) card from your hand|sacrifice an? nontoken (white|blue|black|red|green) creature) rather than pay CARDNAME's mana cost\\.$/i", $line, $pitch)
                && (($pitch[2] ?? '') === '' || is_int(self::amount($pitch[2])))) {
                $color = ['white' => 'W', 'blue' => 'U', 'black' => 'B', 'red' => 'R', 'green' => 'G'][strtolower(($pitch[4] ?? '') !== '' ? $pitch[4] : $pitch[5])];
                $result['altCosts']['conditional'] = '';
                $result['keywords'][] = (($pitch[4] ?? '') !== '' ? 'conditional exile ' : 'conditional sacrifice ').$color;
                if ($pitch[1] !== '') {
                    $result['keywords'][] = 'conditional not your turn';
                }
                if (($pitch[2] ?? '') !== '') {
                    $result['keywords'][] = 'conditional life '.self::amount($pitch[2]);
                }

                continue;
            }
            // Strive: `{2}{R}` more for each target beyond the first; see Game::paymentFor().
            if (preg_match('/^Strive — CARDNAME costs '.self::COST.' more to cast for each target beyond the first\.$/u', $line, $strive)) {
                $result['altCosts']['strive'] = $strive[1];

                continue;
            }
            if (preg_match('/^For each ([^.,]+), flip a coin\. If you win the flip, (.+)$/i', $line) && ($whole = self::effects($line)) !== null) {
                array_push($result['effects'], ...$whole);

                continue;
            }
            $sentences = self::sentences($line);
            $soFar = $result;
            $skipTo = 0;
            foreach ($sentences as $at => $sentence) {
                if ($at < $skipTo) {
                    continue;
                }
                $before = $result['effects'];
                if ($sentence === "CARDNAME can't be countered") {
                    $result['keywords'][] = "can't be countered";
                } elseif (preg_match("/^(?:\w+ — )?(If .+), CARDNAME can't be countered and the damage can't be prevented$/u", $sentence, $m) && ($certain = self::uncountered("{$m[1]}, CARDNAME can't be countered.")) !== null && $result['effects'] !== []
                    && self::modifies("{$m[1]}, the damage can't be prevented", $result['effects'])) {
                    $result['keywords'][] = $certain;
                } elseif (preg_match("/^You may pay ".self::COST." rather than pay CARDNAME's mana cost$/", $sentence, $mastery)) {
                    // An alternative cost (rule 118.9), cast like surge; "If the {M} cost was paid" reads as kicked.
                    $result['altCosts']['mastery'] = $mastery[1];
                } elseif ($sentence === 'Exile CARDNAME') {
                    // The spell goes to exile instead of its owner's graveyard as it finishes resolving.
                    $result['effects'][] = ['type' => 'exile_spell'];
                } elseif (! self::kickedSentence($sentence, $result, $said) && ! self::modifies($sentence, $result['effects'])) {
                    $effects = self::isAboutTop($sentence, $result['effects']) ? null : self::sentenceEffects($sentence);
                    // `Return those cards to the battlefield … at the beginning of the next end step.`, after what an earlier line exiled.
                    if ($effects === null && ($later = self::laterAmong($sentences, $at)) !== null && ! (end($later[0])['self'] ?? false)
                        && ($whole = self::withLater($result['effects'], $later[0], $sentence)) !== null) {
                        [$result['effects'], $effects, $skipTo] = [$whole, [], $later[1]];
                    }
                    // `CARDNAME deals 5 damage instead if a creature died this turn.`
                    if ($effects === null && ($whole = self::insteadUnder($sentence, $said, $result['effects'])) !== null) {
                        [$result['effects'], $effects] = [$whole, []];
                    }
                    // `If CARDNAME was kicked, those creatures gain trample until end of turn.`
                    $effects ??= self::underPrior((string) preg_replace('/^(If CARDNAME was kicked)(?=, )/', '$1 at all', $sentence), array_column($said, 0), $result['effects'])
                        ?? self::aboutThose($sentence, $result['effects']) ?? self::doneToEvery($sentence);
                    if ($effects === null) {
                        $result['unsupported'][] = $sentence.'.';
                    } else {
                        array_push($result['effects'], ...self::sparing($sentence, $before, $effects));
                    }
                }
                $pointed = self::pointed(self::notTheSame($sentence, $before, $result['effects']));
                if ($pointed === null || self::asksFor($pointed, 'sacrificed') && ! ($result['additionalCost'] === 'items' ? self::sacrificesOne($result['costItems']['additional']) : preg_match('/^(?!exile_|discard)/', $result['additionalCost'] ?? 'exile_'))) {
                    [$pointed, $result['unsupported'][]] = [$before, "{$sentence}."];
                }
                $result['effects'] = $pointed;
                $said[] = [$sentence, count($before)];
            }
            if (count($result['unsupported']) > count($soFar['unsupported']) && ($whole = self::wholeSpell($line, $sentences)) !== null && ! self::asksFor($whole, 'sacrificed')) {
                $result = ['effects' => [...$soFar['effects'], ...$whole]] + $soFar;
                $said = [];
            }
        }

        self::chooseMore($modesToo, $result);
        $result = self::withModes($result, $modal);
        if (str_contains($card->text, self::BECOMES_AN_AURA)) {
            // Cloudform: it enchants a creature once it has become one, and is cast without a target.
            $result['aura'] = $card->isAura() ? $result['aura'] ?? ['enchant' => 'creature', 'power' => 0, 'toughness' => 0, 'keywords' => []] : null;
        }
        if ($card->isAura() && $result['aura'] === null) {
            $result['unsupported'][] = 'Enchant …';
        }
        // Bestowed, it is an Aura with enchant creature (rule 702.103); otherwise a creature.
        if ($result['bestow'] !== null) {
            $result['bestow'] += ($result['aura'] ?? []) + ['enchant' => 'creature', 'power' => 0, 'toughness' => 0, 'keywords' => []];
            $result['bestow']['enchant'] = 'creature';
            $result['aura'] = null;
        }
        if (in_array('backup', $result['keywords'], true)) {
            $result = self::backedUp($card, $result);
        }
        if (in_array('prowess', $result['keywords'], true)) {
            $result['triggered'][] = ['text' => 'Prowess', 'event' => 'cast_noncreature', 'effects' => [['type' => 'pump', 'power' => 1, 'toughness' => 1, 'keywords' => [], 'self' => true]]];
        }
        $result = self::playedFrom($result);
        // `Flurry — Whenever you cast your second spell each turn, …`: an ability word some lines aren't read with; read them again without it.
        if ($result['unsupported'] !== [] && ! self::$withoutAbilityWords && preg_match('/^(?:'.self::ABILITY_WORDS.') — /mu', $card->text)) {
            self::$withoutAbilityWords = true;
            try {
                $plain = self::parse($card);
            } finally {
                self::$withoutAbilityWords = false;
            }
            if (count($plain['unsupported']) < count($result['unsupported'])) {
                return $plain;
            }
        }
        if (! self::$withoutAbilityWords && self::$swapped === null && ($quoted = self::quotedAgain($card, $result)) !== null) {
            return $quoted;
        }
        if (isset($result['costItems']['additional'])) {
            $result['costItems']['additional'] = self::itemsFor($result['costItems']['additional'], [...$result['effects'], ...$result['modes']]);
        }
        if ($result['unsupported'] !== [] && self::$swapped === null && ! self::$withoutAbilityWords) {
            $result = self::describedAgain($card, $result, false, $kept);
            if ($result['unsupported'] !== []) {
                $result = self::ruledAgain($card, $result);
            }
            if ($result['unsupported'] !== []) {
                $result = self::toldAgain($card, $result);
            }
            if ($result['unsupported'] !== []) {
                $result = self::describedAgain($card, $result, true, $kept);
            }

            // `… that shares a color with THE OTHER THAT` is only said that way in here; see NameText.
            if (str_contains(implode("\n", array_column($result['triggered'], 'text')), 'THE OTHER THAT')) {
                array_walk_recursive($result['triggered'], function (mixed &$value, int|string $key): void {
                    $value = $key === 'text' && is_string($value) ? str_replace('THE OTHER THAT', 'it', $value) : $value;
                });
            }

            return self::sayingIt(self::castCounted($result, $card));
        }
        if (self::$swapped === null) {
            $result = self::castCounted($result, $card);
        }
        foreach (['triggered', 'activated'] as $kind) {
            $result[$kind] = array_map(fn (array $ability) => self::countingItself(self::copyingItself(self::tappingItself($ability))), $result[$kind]);
        }

        // What an ability says to players of the Equipment that gives it; see QuotedText::namingGiver().
        if (preg_match('/'.self::GIVER.'/', $card->text)) {
            array_walk_recursive($result, function (mixed &$value, int|string $key): void {
                $value = $key === 'text' ? self::sayingGiver($value) : $value;
            });
        }

        return self::sayingIt($result);
    }

    /**
     * The one a trigger is about is `THATONE` only in here: players are told
     * `it`.
     *
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private static function sayingIt(array $result): array
    {
        if (self::$swapped === null) {
            array_walk_recursive($result['triggered'], function (mixed &$value, int|string $key): void {
                $value = $key === 'text' && is_string($value) ? (string) preg_replace(['/\bTHATONE\b/', '/\ban? [\w ]+ of (?:that crowd|those just now|that pair just now)\b/'], ['it', 'one of them'], $value) : $value;
            });
        }

        return $result;
    }

    /**
     * `CARDNAME gains indestructible until end of turn. Tap it.`: with
     * nothing targeted, what an ability taps or untaps is its own permanent.
     *
     * @param array $ability
     *
     * @return array
     */
    private static function tappingItself(array $ability): array
    {
        $effects = $ability['effects'] ?? [];
        if (array_filter($effects, fn (array $effect) => isset($effect['target'])) === []) {
            $ability['effects'] = array_map(fn (array $effect) => in_array($effect['type'], ['tap', 'untap', 'regenerate'], true) && ($effect['sameTarget'] ?? false)
                ? ['self' => true] + array_diff_key($effect, ['sameTarget' => true]) : $effect, $effects);
        }

        return $ability;
    }

    /**
     * `If this spell was kicked, draw a card.` adds an effect done only
     * when kicked; `… it deals 5 damage instead.` raises the damage before it.
     *
     * @param string                              $sentence
     * @param array                               $result
     * @param array<int, array{0: string, 1: int}> $said     See InsteadText.
     *
     * @return bool
     */
    private static function kickedSentence(string $sentence, array &$result, array $said = []): bool
    {
        // `CARDNAME deals 4 damage instead if CARDNAME was kicked.`
        $sentence = (string) preg_replace('/^(.+ instead) if (CARDNAME was .+|evidence was collected|the gift was promised)$/', 'If $2, $1', $sentence);
        $unkicked = false;
        if (isset($result['altCosts']['gift']) && preg_match("/^If the gift (was|wasn't) promised, (.+)$/", $sentence, $gift)) {
            [$unkicked, $match] = [$gift[1] !== 'was', [$gift[0], $gift[2]]];
        } elseif (isset($result['altCosts']['mastery']) && preg_match("/^If that cost wasn't paid, (.+)$/", $sentence, $match)) {
            $unkicked = true;
        } elseif (in_array('bargain', $result['keywords'], true) && preg_match("/^If CARDNAME wasn't bargained, (.+)$/", $sentence, $match)) {
            $unkicked = true;
        } elseif (preg_match('/^If (?:an? ([A-Z][a-z]+) card was revealed|you revealed an? ([A-Z][a-z]+) card(?: or controlled an? \\2)?) as you cast CARDNAME, (.+)$/', $sentence, $reveal)
            || preg_match('/^If (?:an? ([A-Z][a-z]+) was beheld|you beheld an? ([A-Z][a-z]+)), (.+)$/', $sentence, $reveal)
            && in_array('reveal '.($reveal[1] !== '' ? $reveal[1] : $reveal[2]), $result['keywords'], true)) {
            // The reveal reads as kicked; `or controlled a Dragon` too (Game::revealed()).
            if (str_contains($sentence, 'or controlled')) {
                $result['keywords'][] = 'reveal or control';
            }
            $match = [$reveal[0], $reveal[3]];
        } elseif (preg_match("/^If CARDNAME's (surge|spectacle) cost was paid, (.+)$/", $sentence, $paid) && isset($result['altCosts'][$paid[1]])
            || isset($result['altCosts']['mastery']) && preg_match('/^If the (\\S+) cost was paid, (.+)$/', $sentence, $paid) && $paid[1] === $result['altCosts']['mastery']) {
            // Surge and spectacle read as kicked (see Game::cast()).
            $match = [$paid[0], $paid[2]];
        } elseif (($result['kicker'] === null || ! preg_match('/^If CARDNAME was kicked, (.+)$/', $sentence, $match))
            && (! isset($result['altCosts']['teamwork']) || ! preg_match('/^If CARDNAME was cast using teamwork, (.+)$/', $sentence, $match))
            && (! in_array('bargain', $result['keywords'], true) || ! preg_match('/^If CARDNAME was bargained, (.+)$/', $sentence, $match))
            && (! isset($result['altCosts']['evidence']) || ! preg_match('/^If evidence was collected, (.+)$/', $sentence, $match))) {
            return false;
        }
        if (! $unkicked && ($more = self::moreTokens($match[1], $result['effects'])) !== null) {
            $last = array_key_last($result['effects']);
            $result['effects'][] = ['amount' => $more, 'kicked' => true] + $result['effects'][$last];
            $result['effects'][$last]['unkicked'] = true;

            return true;
        }
        if (preg_match('/^(?:it|CARDNAME) deals (\w+) damage(?: to (?:that|this) [\w ]+)? instead$/', $match[1], $instead)) {
            $last = array_key_last($result['effects']);
            if ($last === null || $result['effects'][$last]['type'] !== 'damage' || ($amount = self::amount($instead[1])) === null) {
                return false;
            }
            $result['effects'][$last]['kickedAmount'] = $amount;

            return true;
        }
        // Stomped by the Foot: `If this spell was kicked, that creature gets -5/-5 until end of turn instead.`
        if (preg_match('/^(?:that creature|it) gets ([+-]\d+)\/([+-]\d+) until end of turn instead$/', $match[1], $instead)) {
            $last = array_key_last($result['effects']);
            if ($last === null || $result['effects'][$last]['type'] !== 'pump' || ! isset($result['effects'][$last]['target'])) {
                return false;
            }
            $result['effects'][$last]['kickedPT'] = [(int) $instead[1], (int) $instead[2]];

            return true;
        }
        // `Draw a card. If evidence was collected, draw two cards instead.`: the earlier effect only when not kicked.
        // Or a search for something else: `If CARDNAME was kicked, instead search your library for two basic land cards, …`.
        if (! $unkicked && preg_match('/^(?|instead (.+)|(.+) instead)$/', $match[1], $instead) && ($last = array_key_last($result['effects'])) !== null
            && ($alt = self::effects(ucfirst($instead[1]).'.')) !== null && count($alt) === 1 && ($alt[0]['type'] === $result['effects'][$last]['type'] || self::isSearch($alt[0]) && self::isSearch($result['effects'][$last]))
            && ! isset($result['effects'][$last]['kicked']) && ! isset($result['effects'][$last]['unkicked'])) {
            if (($alt[0]['sameTarget'] ?? false) && isset($result['effects'][$last]['target'])) {
                // The target of what is not done now is this one's.
                unset($alt[0]['sameTarget']);
                $alt[0]['target'] = $result['effects'][$last]['target'];
            }
            $result['effects'][$last]['unkicked'] = true;
            $result['effects'][] = $alt[0] + ['kicked' => true];

            return true;
        }
        // Something else altogether, which may have other targets; see InsteadText.
        if (! $unkicked && ($whole = self::insteadKicked($match[1], $said, $result['effects'])) !== null) {
            $result['effects'] = $whole;

            return true;
        }
        $effects = self::effects($match[1]) ?? self::thatCreature(preg_replace('/^(?:that creature|it) also /', 'that creature ', $match[1]), $result['effects']);
        if ($effects === null) {
            return false;
        }
        foreach ($effects as $effect) {
            $result['effects'][] = $effect + [$unkicked ? 'unkicked' : 'kicked' => true];
        }

        return true;
    }

    /**
     * The text's abilities, one per line, with the card's own name as
     * `CARDNAME` and reminder text removed.
     *
     * @param CardDefinition $card
     *
     * @return string[]
     */
    private static function lines(CardDefinition $card): array
    {
        $text = self::$requoted ?? $card->text;
        if ($text === '') {
            return [];
        }

        foreach (self::namesOf($card) as $name) {
            // `Target Assembly-Worker creature`: the creature type, not the card of that name.
            $text = in_array($name, $card->subtypes, true) ? (string) preg_replace('/(?<=non-)'.preg_quote($name, '/').'|'.preg_quote($name, '/').'(?! creatures?\b| you control\b)/', 'CARDNAME', $text) : str_replace($name, 'CARDNAME', $text);
        }
        // Exile and Regenerate are also what the cards of that name do.
        $text = (string) preg_replace('/(?<=^|\. )CARDNAME (?=target )/m', "{$card->name} ", $text);
        $text = preg_replace('/\b[Tt]his ([Ss]pell|creature|land|artifact|enchantment|card|permanent|[Aa]ura|[Ee]quipment|planeswalker|[Vv]ehicle|[Ss]aga|[Cc]lass|[Ss]pacecraft|[Ss]iege|[Mm]ount|[Bb]attle|[Rr]oom|Case|[Tt]oken|emblem)\b/', 'CARDNAME', $text);
        $text = preg_replace('/^(CARDNAME) (enters tapped) and (doesn\'t untap )/m', "$1 $2.\n$1 $3", $text);
        // `Spells you cast with mana value 5 or greater cost {1} less to cast and can't be countered.`: each on its own.
        $text = preg_replace('/\b(spells) (with \w+) (you cast)(?= cost \{| can\'t)/i', '$1 $3 $2', $text);
        $text = preg_replace('/^(.*\bspells\b.*?) (cost \{\d\} less to cast) and (can\'t be countered\.)$/mi', "$1 $2.\n$1 $3", $text);
        $text = self::randomInWords((string) $text);
        // `As long as CARDNAME has an ice counter on it, prevent all combat damage it would deal and it has defender.`
        $text = preg_replace('/^(As long as [^,."\n]+, )(prevent [^."\n]+?) and (it (?:has|gets) [^."\n]+\.)$/m', "$1$2.\n$1$3", $text);
        // `Count the number of permanents you control. Your life total becomes that number.`, `if your life total is less than your starting life total, it becomes …`
        $text = (string) preg_replace(
            ['/\bcount (the number of [^.]+)\. (Your life total becomes) that number\./i', '/\bif your life total is (less than [^,.]+), it becomes /', '/\bwhere X is the difference\.(?<=^If your life total is less than your starting life total, CARDNAME costs \{X\} less to cast, where X is the difference\.)/m'],
            ['$2 $1.', 'if your life total is $1, your life total becomes ', 'where X is your starting life total minus your life total.'],
            (string) $text
        );
        // `Pay half your life, rounded up: …`: one cost.
        $text = (string) preg_replace('/\b([Pp]ay half your life), (rounded up)(?=[^."\n]*: )/', '$1 $2', $text);
        // `CARDNAME gets an additional +5/+5 as long as …`: a line of its own.
        $text = (string) preg_replace('/^(As long as .+?\.) CARDNAME gets an additional ([+-]\d+\/[+-]\d+) as long as ([^.]+)\.$/m', "$1\nAs long as $3, CARDNAME gets $2.", $text);
        // `Each player loses half their life, then discards half the cards in their hand. Round up each time.`
        $text = implode("\n", array_map(self::roundedEach(...), explode("\n", (string) $text)));
        // A named ability such as `Gae Bolg — Equip {4}` works like the plain one.
        $text = preg_replace('/^[^\n—]+ — (Equip\b)/m', '$1', $text);
        $text = preg_replace('/\s*\([^)]*\)/', '', $text);
        $text = self::fromOutside(self::reworded(self::keywordsInFull((string) $text)));
        // `Radiance — Choose a color. Target creature …`: a choice that begins the whole of it.
        $text = preg_replace('/^Radiance — (?=Choose )/mu', '', $text);
        // `If that spell has mana value 5 or greater, …`
        $text = (string) preg_replace('/\b(if that (?:spell|card|creature|permanent)) has mana value (\d+) or (greater|less)\b/i', "$1's mana value is $2 or $3", (string) $text);
        $text = self::cameBackInWords(self::repeatsInWords($text));
        $text = self::inPiles(self::topInWords(self::handsInWords(self::copiedInWords(self::handedOver($text)))));
        $text = self::eachModeForItsCost($text);
        $text = str_contains($text, ' spent to ') ? self::forEachSpent($text) : $text;
        $text = str_replace(' you do not control', " you don't control", $text);
        // `each creature that player or that planeswalker's controller controls`, `if it's not their turn, CARDNAME deals 4 damage to them`: said one way.
        $text = (string) preg_replace(
            [
                "/\b(that player) or (?:by )?that planeswalker's controller\b/",
                '/\b((?:creatures|lands|artifacts|permanents) )controlled by that player\b/',
                "/^((?:At the beginning of each [^,.\n]+, |Whenever (?:a|an) (?:player|opponent) [^,.\n]+, )(?:if [^,.\n]+, )?CARDNAME deals \w+ damage) to them\./m",
                // Two players: it is the other one's turn, then.
                "/^Whenever a player casts a spell, if it's not their turn, (CARDNAME deals \w+ damage) to that player\.$/m",
                "/^(Whenever an opponent [^,.\n]+, if it's )not their turn, /m",
                "/\b([Ee]xile) all opponents' graveyards\b/",
                '/^([^".\n]*\bCARDNAME\b[^".\n]*: )Regenerate it\.$/m',
            ],
            ['$1', '$1that player controls', '$1 to that player.', "Whenever you cast a spell, if it's not your turn, $1 to you.\nWhenever an opponent casts a spell, if it's your turn, $1 to that player.", '$1your turn, ', "$1 each opponent's graveyard", '$1Regenerate CARDNAME.'],
            $text
        );
        // `Equipped creature gets +1/+1. As long as it's legendary, it gets an additional +2/+2. As long as it's red, it has trample.`, `… It gets an additional +0/+2 as long as …`: a line for each.
        $text = (string) preg_replace_callback('/^(?<first>(?<who>(?:Equipped|Enchanted) creature) [^.\n"]+\.)(?<more>(?!.* instead )(?: (?:It (?:gets|has) [^.\n"]+ as long as [^.\n"]+|As long as [^.,\n"]+, it (?:gets|has) [^.\n"]+)\.)+)$/m', function (array $m): string {
            $who = lcfirst($m['who']);
            $lines = array_map(function (string $more) use ($who): string {
                $more = (string) preg_replace('/^It (.+) as long as (.+)$/', 'As long as $2, it $1', trim($more));

                return (string) preg_replace(["/^As long as it's (?!your|not your|day|night)/", '/^As long as it (?=has |is )/', '/, it (?=gets|has)/'], ["As long as {$who} is ", "As long as {$who} ", ", {$who} "], $more).'.';
            }, array_filter(explode('.', $m['more']), fn (string $more) => trim($more) !== ''));

            return implode("\n", [$m['first'], ...$lines]);
        }, $text);
        // `As long as equipped creature is a Human, it gets an additional +1/+0.`, `As long as another Aura is attached to enchanted creature, it has …`
        $text = (string) preg_replace('/^(As long as (?!CARDNAME )(?:[^,\n"]+ )?(equipped|enchanted) (?:creature|permanent)(?:\'s [^,\n"]+| [^,\n"]+)?, )it (?=gets |has |assigns |can\'t |doesn\'t )(?!.+\. Otherwise, )/m', '$1$2 creature ', $text);
        // `CARDNAME and enchanted creature each get +X/+X, where X is …`
        $text = (string) preg_replace_callback('/^CARDNAME and ((?:enchanted|equipped) creature) each get ((?!.* and )[^.\n"]+\.)$/m', fn (array $m) => "CARDNAME gets {$m[2]}\n".ucfirst($m[1])." gets {$m[2]}", $text);
        // `Whenever CARDNAME transforms into CARDNAME, it deals 2 damage to target opponent and 2 damage to target creature that player controls.`
        $text = (string) preg_replace('/^((?:When|Whenever) CARDNAME [^,.:"\n]+, |[^:"\n]*\bCARDNAME\b[^:"\n]*: )it (?=deals \w+ damage to target [^."\n]+ that player controls\.)/mi', '$1CARDNAME ', $text);
        $text = self::pickedInWords(self::entersInWords($text));
        // `CARDNAME enters tapped with two +1/+1 counters on it.`
        $text = (string) preg_replace('/^(CARDNAME enters) tapped (?:and )?(with [^.\n]+\.)$/m', "$1 tapped.\n$1 $2", $text);
        // `put X counters on CARDNAME, where X is …. If X is 4 or more, …`: what X was said to be.
        $text = (string) preg_replace('/(, where X is (the [^.,"\n]+)\. )(If )X( is \w+ or (?:more|less|greater), )/', '$1$3$2$4', $text);
        // `Then if CARDNAME has seven or more ember counters on it, remove them and transform CARDNAME.`
        $text = (string) preg_replace('/\b(if CARDNAME has (?:\w+) or more ([+\/\w-]+) counters on it, )remove (?:them|all of them|those counters)\b/i', '$1remove all $2 counters from CARDNAME', $text);
        // `untap it and all Samurai you control`, `CARDNAME can't attack during extra turns.`
        $text = (string) preg_replace(['/\b([Uu]ntap) (it|CARDNAME) and (all|each) /', '/^CARDNAME can\'t attack during extra turns\.$/m'], ['$1 $2 and untap $3 ', 'CARDNAME can\'t attack as long as it\'s an extra turn.'], $text);
        // `CARDNAME deals 2 damage to target player and each creature that player controls.`, `Return all … to their owner's hand.`
        $text = (string) preg_replace(
            ['/\b((?:CARDNAME|it) deals (\d+|X) damage) to (target (?:player|opponent)) and (each [^.,"]+? (?:that player|they) controls?)\./i', '/\b([Rr]eturn (?:all|each) [^."]+ to) their owner\'s hand\b/'],
            ['$1 to $3. CARDNAME deals $2 damage to $4.', '$1 their owners\' hands'],
            $text,
        );
        // `As long as a creature card with flying is in a graveyard, CARDNAME has flying. The same is true for first strike and haste.`: once more for each of them.
        $text = (string) preg_replace_callback('/^(?<lead>(?:At|When|Whenever) [^\n,]+, |)(?<said>[^\n."]*?\b(?<first>flying|first strike)\b[^\n."]*)\. The same is true for (?<rest>[a-z ,]+)\.$/m', function (array $m): string {
            $words = preg_split('/, and |, | and /', $m['rest']);
            if (array_diff($words, CardDefinition::KEYWORDS) !== [] || $m['lead'] === '' && ! preg_match('/^As long as /', $m['said'])) {
                return $m[0];
            }
            $said = array_map(fn (string $word) => preg_replace("/\b{$m['first']}\b/", $word, $m['said']).'.', [$m['first'], ...$words]);

            return $m['lead'] === '' ? implode("\n", $said) : $m['lead'].implode(' ', [$said[0], ...array_map('ucfirst', array_slice($said, 1))]);
        }, $text);
        // `Creatures you control are Elves in addition to their other types. The same is true for creature spells you control and creature cards you own that aren't on the battlefield.`; see EndowText.
        $text = (string) preg_replace("/^([^\n.]+? you control (are [^\n.]+)\.) The same is true for (?:[\w ]+ )?spells you control and ([\w ]+ cards you own that aren't on the battlefield)\.$/m", "$1\nOf $3: they $2.", $text);
        // `each creature you control that's a Soldier or a Knight`
        $text = (string) preg_replace("/\b(that's an? [A-Z][a-z]+) or an? (?=[A-Z][a-z]+\b)/", '$1 or ', $text);
        // `Enchanted creature has protection from red. This effect doesn't remove CARDNAME.`; see Game::shedBy().
        $text = (string) preg_replace(["/ This effect doesn't remove CARDNAME(?:\.|(?= and))/", "/ This effect doesn't remove Auras\./"], ["\nCARDNAME stays attached.", "\nCARDNAME keeps Auras attached."], $text);
        // `You and creatures you control have protection from …`
        $text = (string) preg_replace('/^You and ([^.]+?) (?:have|gain) ((?:protection|hexproof)[^.]*)\.$/m', "You have $2.\n$1 have $2.", $text);
        // `CARDNAME deals 2 damage to each opponent and each creature they control.`
        $text = (string) preg_replace('/\b(each opponent and each (?:other )?(?:\w+ )?(?:creature|planeswalker|permanent)(?: and planeswalker)?) they control\b/', '$1 your opponents control', $text);
        // `target creature card in your graveyard that was put there from the battlefield this turn`: said of the card first.
        $text = (string) preg_replace_callback(
            '/\b(cards?) ((?:in|from) (?:your|a|an opponent\'s|all|their|your opponents\'|target (?:player|opponent)\'s) graveyards?) that (?:was|were) put there(?: from (?:the (battlefield)|anywhere))? this turn\b/',
            fn (array $m) => "{$m[1]} ".(isset($m[3]) ? 'buried' : 'binned')." this turn {$m[2]}",
            $text
        );
        // `Return to your hand all creature cards in your graveyard`: as other cards say it.
        $text = (string) preg_replace(
            ['/\bReturn (to your hand|to the battlefield) (all (?:[^."]+ )?cards(?: (?:buried|binned) this turn)?) in your graveyard(?=\.)/', '/\breturn (to your hand|to the battlefield) (all (?:[^."]+ )?cards(?: (?:buried|binned) this turn)?) in your graveyard(?=\.)/'],
            ['Return $2 from your graveyard $1', 'return $2 from your graveyard $1'],
            $text
        );
        // `You may have CARDNAME assign its combat damage as though it weren't blocked.`: its player is asked each time; see Combat::dealsCombatDamage().
        $text = (string) preg_replace([
            "/\bFor each (\w[^.,]*? )?creature you control( [^.,]+)?, you may have that creature assign its combat damage as though it weren't blocked/i",
            "/\bEnchanted creature's controller may have it assign its combat damage as though it weren't blocked/",
            "/\bYou may have (creatures you control[^.,]*?|[Ss]hapeshifters? you control) assign their combat damage( this turn)? as though they weren't blocked/",
            "/\bYou may have (CARDNAME|this creature) assign (?:its|his|her|their) combat damage( this turn)? as though (?:it|he|she|they) weren't blocked/",
        ], ['$1creatures you control$2 assign combat damage as though unblocked', 'Enchanted creature assigns combat damage as though unblocked', '$1 assign combat damage as though unblocked$2', '$1 assigns combat damage as though unblocked$2'], $text);
        $text = (string) preg_replace_callback('/^\w[^.,]*(?= assign combat damage as though unblocked)/m', fn (array $m) => ucfirst($m[0]), $text);
        // `Each creature you control deals damage equal to its power to …`: its own power each time, no amount of the ability; see CompoundText::byEachOfThem().
        $text = (string) preg_replace(['/\b([Ee]ach (?:(?! deals )[^.,"])+ deals) damage equal to its power to /', '/\b([Ee]ach (?:(?! deals )[^.,"])+ deals) damage to itself equal to its power\b/'], ['$1 power damage to ', '$1 power damage to itself'], $text);
        // `gets +3/+3 until end of turn and must be blocked this turn if able`: with how long it lasts said last.
        $text = (string) preg_replace([
            '/\b(get)(s?)( [+-]\w+\/[+-]\w+) until end of turn and must be blocked this turn if able\b/',
            '/\b(gains? [^.,"]+?) until end of turn and must be blocked this turn if able\b/',
        ], ['$1$2$3 and gain$2 must be blocked if able until end of turn', '$1 and must be blocked if able until end of turn'], $text);
        // `If CARDNAME was kicked, it also deals 4 damage to target player.`
        $text = (string) preg_replace('/\b(If CARDNAME was kicked, (?:it|CARDNAME)) also (?=deals\b)/', '$1 ', $text);
        // `If CARDNAME was kicked, it enters with two +1/+1 counters on it and with haste.`: for as long as it is there.
        $text = (string) preg_replace(
            ['/^(If CARDNAME was kicked, it enters with .+? on it) and with ([^.]+?)(?:\.|\.(?="$)|(?<=\.)(?="))$/m', '/^(If CARDNAME was kicked, it enters with .+? on it) and with (".+")$/m', '/\bas long as it was kicked\b/'],
            ["$1.\nAs long as CARDNAME was kicked at all, CARDNAME has $2.", "$1.\nAs long as CARDNAME was kicked at all, CARDNAME has $2.", 'as long as CARDNAME was kicked at all'],
            $text
        );
        // `If CARDNAME was kicked, it enters with three additional time counters on it.`: anything but +1/+1 counters, or for each of something.
        $text = (string) preg_replace_callback('/^If CARDNAME was kicked, it (enters with [^.]+)\.$/m', fn (array $m) => preg_match('/^enters with \w+ (?:additional )?\+1\/\+1 counters? on it$/', $m[1]) ? $m[0]
            : 'CARDNAME '.preg_replace('/ additional (?=[a-z]+ counters?\b)/', ' ', $m[1]).' if CARDNAME was kicked at all.', $text);
        // `return all creatures to their owners' hands except for Merfolk, Krakens, and Serpents`: all that are none of them.
        $text = (string) preg_replace_callback("/\b([Rr]eturn|[Dd]estroy|[Ee]xile|[Tt]ap) all ((?:other )?)(creatures|permanents)( to their owners' hands)? except for ((?:[\w]+, )*(?:and )?\w+)(?=\.)/", function (array $m): string {
            $kinds = array_map(fn (string $kind) => ['lands' => 'nonland', 'tokens' => 'nontoken'][$kind] ?? (($one = self::subtypeOf($kind) ?? self::subtypeOf(rtrim($kind, 's'))) === null ? null : "non-{$one}"), preg_split('/,? and |, /', $m[5]));

            return in_array(null, $kinds, true) ? $m[0] : "{$m[1]} all {$m[2]}".implode(', ', $kinds)." {$m[3]}{$m[4]}";
        }, $text);
        $text = (string) preg_replace('/^(Until end of turn, target [^.]+? gets [^ ]+ and gains [\w ]+?)(?:, and all creatures able to block it this turn| and has all creatures able to block it) do so\b/m', '$1 and all creatures able to block it do so', $text);
        $text = (string) preg_replace('/^All creatures able to block CARDNAME or enchanted creature do so\./m', "All creatures able to block CARDNAME do so.\nEnchanted creature has all creatures able to block it do so.", $text);
        // `Return all creatures blocking or blocked by target creature to their owners' hands.`: that one is chosen first.
        $text = (string) preg_replace('/^(\w+ (?:all|each) creatures? (?:blocking or blocked by|blocking|blocked by) )(target (?:[\w-]+ )*?creature)\b([^.]*\.)$/m', 'Choose $2. $1that creature$3', $text);
        // `Creature spells you cast this turn can't be countered.`
        $text = (string) preg_replace("/\b([Ss]pells|(?:[A-Z][a-z]+|[a-z]+) spells) you cast this turn can't be countered(?=\.)/", "$1 you control can't be countered this turn", $text);
        // `Until your next turn, up to one target creature gets -3/-0.`: how long is said last.
        $text = (string) preg_replace_callback(
            '/(?<=^|\. |: |, |— |• )([Uu])ntil your next turn, ((?!whenever|when|if|prevent|you)[^.,":]*?\b(?:gets? [+-][^.":]*|creatures your opponents control attack each combat if able|each creature attacks each combat if able))(?=\.)/m',
            fn (array $m) => str_contains($m[2], 'until ') ? $m[0] : ($m[1] === 'U' ? ucfirst($m[2]) : $m[2]).' until your next turn',
            $text
        );
        // Lure: `All creatures able to block target creature this turn do so.`: something that creature has; see Game::declareBlockers().
        $text = (string) preg_replace([
            '/\b[Aa]ll creatures able to block (target creature|that creature|it|CARDNAME) this turn do so\b/',
            '/^All creatures able to block e(nchanted|quipped) creature do so\b/m',
            '/\ball creatures able to block (enchanted|equipped) creature do so\b/',
            '/(?<=[Cc]reature gets |it gets )([^.,]+),? and all creatures able to block it do so\b/',
        ], ['$1 gains all creatures able to block it do so until end of turn', 'E$1 creature has all creatures able to block it do so', '$1 creature has all creatures able to block it do so', '$1 and has all creatures able to block it do so'], $text);
        // `When CARDNAME enters, if you revealed a Dragon card or controlled a Dragon as you cast CARDNAME, …`: beholding one, in all but name.
        if (preg_match('/^As an additional cost to cast CARDNAME, you may reveal an? (\w+) card from your hand\.$/m', $text, $of)
            && ($told = (string) preg_replace("/(^When CARDNAME enters, if |\bon it if |^If )you revealed an? {$of[1]} card or controlled an? {$of[1]} as you cast CARDNAME(?=\.$|, (?!.*\binstead\b))/m", '$1CARDNAME was kicked at all', $text)) !== $text) {
            $text = (string) preg_replace('/^(As an additional cost to cast CARDNAME, you may) reveal (an? \w+) card from your hand\.$/m', '$1 behold $2.', $told);
        }
        // What an additional cost was paid with, and whether it was; see optionalCost().
        if (str_contains($text, 'additional cost to cast CARDNAME')) {
            $text = (string) preg_replace([
                '/^(As an additional cost to cast CARDNAME, you may) (?:reveal an? (\w+) card from your hand or choose an? \2 you control)\.$/m',
                '/\bIf you revealed an? (\w+) card or chose an? \1 as you cast CARDNAME, (.+) equal to the power of that card or creature instead\./',
                '/\bthe power of the creature you chose or the card you revealed\b/',
                '/\bthe creature tapped to pay CARDNAME\'s additional cost\b/',
                '/^(As an additional cost to cast CARDNAME, you may [^.]+) and copy CARDNAME\b/m',
            ], ['$1 behold a $2.', 'If a $1 was beheld, $2 to that permanent equal to the revealed card\'s power instead.', 'the revealed card\'s power', 'each creature tapped this way', '$1'], $text);
            if (preg_match('/^As an additional cost to cast CARDNAME, you may /m', $text)) {
                // One mode, or all with it paid, as entwine says it.
                $text = (string) preg_replace("/^As an additional cost to cast CARDNAME, you may ([^.]+)\.\n(Choose one)\. If CARDNAME's additional cost was paid, choose both instead\./m", "Entwine—$1.\n$2 —", $text);
                $text = (string) preg_replace_callback("/([^.\n ][^.\n]*) instead if CARDNAME's additional cost was paid\./", fn (array $m) => 'If CARDNAME was kicked, '.(str_starts_with($m[1], 'CARDNAME') ? $m[1] : lcfirst($m[1])).' instead.', $text);
                $text = (string) preg_replace("/\b([Ii]f) CARDNAME's additional cost was paid\b/", '$1 CARDNAME was kicked', $text);
            }
        }
        // `Exile the top two cards of your library. If CARDNAME was kicked, exile the top three cards instead.`: one more for it.
        $text = (string) preg_replace('/\b(Exile the top) two (cards of your library)\. If CARDNAME was kicked, exile the top three cards instead\./', '$1 X $2, where X is 2 plus the number of times CARDNAME was kicked.', $text);
        // `Target creature gets +3/+0 until end of turn. For each Spirit sacrificed this way, that creature gets an additional +3/+0 until end of turn.`, `loses 2 life plus 2 life for each Spirit sacrificed this way`
        $often = fn (string $n): string => ['1' => 'one time', '2' => 'twice', '3' => 'three times', '4' => 'four times'][$n] ?? "{$n} times";
        $text = (string) preg_replace_callback(
            '/\bgets \+(\d)\/\+0 until end of turn\. For each ([\w ]+ this way), that creature gets an additional \+\1\/\+0 until end of turn\.|\bloses (\d) life plus \3 life for each ([\w ]+ this way)\./',
            fn (array $m) => $m[1] !== '' ? "gets +X/+0 until end of turn, where X is {$m[1]} plus {$often($m[1])} the number of ".self::manyOf($m[2]).'.' : "loses X life, where X is {$m[3]} plus {$often($m[3])} the number of ".self::manyOf($m[4]).'.',
            $text
        );
        // Whatever else gets an additional bonus: it is all added up.
        $text = (string) preg_replace('/\b(gets?) an additional (?=[+-]\d)/', '$1 ', $text);
        $text = (string) preg_replace('/\b(loses X life), (where X is [^.]+)\. You gain that much life\./', '$1 and you gain X life, $2.', $text);
        // `up to two target creature cards each with mana value 2 or less`
        $text = (string) preg_replace('/\b(target [\w ]+ cards) each (?=with )/', '$1 ', $text);
        // `As long as …, you may play the top card of your library.`
        // `You may look at the top card of your library any time, and you may play lands from the top of your library.`: each on its own.
        $text = (string) preg_replace('/^((?:[A-Z][a-z]+ — )?)(You may look at the top card of your library any time),? and (you may (?:play|cast) .+)$/m', "$1$2.\n$1Y\$3", $text);
        $text = (string) preg_replace(['/^((?:[A-Z][a-z]+ — )?)Yyou may /m', '/\b(until end of turn, )(you may look at the top card of your library any time),? and (?=you may (?:play|cast) )/i'], ['$1You may ', '$1$2. Until end of turn, '], $text);
        // `you may copy the exiled card. If you do, you may cast the copy`: that is one thing to do.
        $text = (string) preg_replace('/\b(Y|y)ou may copy the exiled card\. If you do, you may cast the copy\b/', '$1Zcopy the exiled card. You may cast the copy', $text);
        $text = str_replace(['YZcopy', 'yZcopy'], ['Copy', 'copy'], $text);
        // `As long as CARDNAME is on the battlefield, you may cast Knight spells from your graveyard.`
        $text = (string) preg_replace('/^As long as CARDNAME is on the battlefield, you may (?=cast|play)/m', 'You may ', $text);
        // `sacrifice any number of other creatures, then draw X cards, where X is their total power`
        $text = (string) preg_replace('/(\bsacrifices? any number of (?:other )?creatures\b[^.]*\bwhere X is )their (total power)\b/i', '$1the $2 of the sacrificed creatures', $text);
        // `Whenever you discard a noncreature, nonland card, …`: both of it.
        $text = (string) preg_replace('/^(When(?:ever)? [^,.]*\bnon-?\w+), (?=non-?\w+ (?:cards?|permanents?|spells?)\b)/m', '$1 ', $text);
        $text = (string) preg_replace('/^(Whenever you discard an? (?:[\w ]+ )?card, (?:you may )?exile) that card\b/m', '$1 it', $text);
        // `for each opponent, you may cast up to one target instant or sorcery card from that player's graveyard`: with two players there is one.
        $text = (string) preg_replace('/\bfor each opponent, (?=you may cast up to one target [^.]+ from that player\'s graveyard)/', '', $text);
        // `If that spell would be put into your graveyard, exile it instead.`: the spell, not what a trigger is about.
        $text = (string) preg_replace('/^(Whenever (?:equipped|enchanted) creature .*\bspell(?: cast this way)? would be put into (?:your|a) graveyard, exile) it instead\b/m', '$1 that spell instead', $text);
        // `Whenever one or more Rogues you control deal combat damage to a player, exile the top card of that player's library.`: the only opponent there is.
        $text = (string) preg_replace('/^(Whenever one or more [^,.]+ you control deal combat damage to a player, (?:(?!that player)[^"])*?\bexile the top (?:\w+ )?cards? of )that player\'s library\b(?![^"]*\bthat player\b)/m', '$1an opponent\'s library', $text);
        // `Cast any number of red instant and/or sorcery cards from your graveyard without paying their mana costs.`
        $text = (string) preg_replace('/\bCast (any number of (?:[a-z]+ )*?instant and\/or sorcery) cards( from your graveyard without paying their mana costs)\./', 'You may cast $1 spells$2.', $text);
        // `…, and if it would die this turn, exile it instead.`, `…, and if a card would be put into your graveyard …, exile it instead.`: said on its own.
        $text = (string) preg_replace(['/ can\'t be regenerated this turn, and if it would die this turn,/', '/, and if (a card would be put into your graveyard from anywhere this turn, )/'], [' can\'t be regenerated this turn. If that creature would die this turn,', '. If $1'], $text);
        $text = (string) preg_replace('/\bUntil end of turn, you may cast (target [^.]+? card from your graveyard)( without paying its mana cost)?\./', 'You may cast $1 this turn$2.', $text);
        // `Choose target artifact card in your graveyard. You may cast that card this turn.`
        $text = (string) preg_replace('/\bChoose (target [^.]+? card) in (your graveyard)\. (If [^.,]+, )?you may (cast|play) that card\b/i', '$3you may $4 $1 from $2', $text);
        $text = (string) preg_replace('/(?<=: )(if|you) /', '$1 ', $text);
        // `Whenever you discard a card, you may exile that card from your graveyard.`; each of them, when there are more.
        $text = (string) preg_replace(['/^(Whenever you discard a card, (?:you may )?exile (?:that card|it)) from your graveyard\b/m', '/^Whenever you discard one or more cards, exile them from your graveyard\.$/m'], ['$1', 'Whenever you discard a card, exile it.'], $text);
        // `Shuffle your library, then exile the top card.`
        $text = (string) preg_replace('/\b(shuffle your library, then (?:exile|reveal) the top card)\./i', '$1 of your library.', $text);
        // `exile cards equal to its power from the top of its owner's library`
        $text = (string) preg_replace('/\b(exiles?|mills?|reveals?) cards equal to ([^.,]+?) from the top of ([^.,]+? library)\b/', '$1 the top X cards of $3, where X is $2', $text);
        $text = (string) preg_replace('/\b(you may) play the top card of your library\.$/im', '$1 play lands and cast spells from the top of your library.', $text);
        $text = implode("\n", array_map(self::shufflingItself(...), explode("\n", $text)));
        $text = (string) preg_replace([
            // A Siege with two players is protected by its controller's opponent; see Battles::protectorOf().
            '/(?<=\bIf )an opponent protects it(?=, )/', '/\bbattle (?:they protect|that player protects)\b/',
            '/\b([Dd]ouble) its (power and toughness|power|toughness)\b/',
            // Awakened Skyclave: a creature that is a land, too.
            '/^As long as CARDNAME is on the battlefield, it\'s (?=an? \w+ in addition to its other types\.$)/m',
        ], ['you control it', 'battle you control', '$1 the $2 of it', 'CARDNAME is '], $text);
        // `During your turn, spells your opponents cast cost {1} more to cast and abilities your opponents activate cost {1} more to activate …`: each on its own.
        $text = (string) preg_replace('/^During your turn, (.+?) and ((?:equip )?abilities [^.]+ to activate)\b/m', "During your turn, $1.\nDuring your turn, $2", $text);
        // `sacrifice CARDNAME unless it attacked this turn`: nothing else can be meant.
        $text = (string) preg_replace('/\b(sacrifice CARDNAME unless) it (?=(?:attacked|entered|blocked)\b)/', '$1 CARDNAME ', $text);
        // `… if this is the first time this ability has resolved this turn. If it's the second time, …`
        if (str_contains($text, 'time this ability has resolved this turn')) {
            $text = (string) preg_replace("/\b([Ii]f )it's (the \w+ time)(?=, )/", '$1this is $2 this ability has resolved this turn', $text);
        }
        // `Whenever CARDNAME or another creature you control dies`: the same as "a creature you control", which includes itself.
        $text = preg_replace_callback('/\bCARDNAME or another (nontoken creature|creature|[A-Z][a-z]+) you control\b/', function (array $m) {
            $kind = str_ends_with($m[1], 'creature') ? self::$creature : in_array($m[1], self::$subtypes, true);

            return $kind ? (preg_match('/^[AEIOU]/i', $m[1]) ? 'an ' : 'a ').$m[1].' you control' : $m[0];
        }, $text);
        // `When CARDNAME enters, he deals 2 damage …`: a character's own pronoun. `X can't be 0.` of a spell is for Game::castXs().
        $text = (string) preg_replace(
            ['/(?<=When you do, )(?:he|she)(?= deals\b)|^When(?:ever)? CARDNAME (?!deals)[^.\n]+\. When you do, \Kit(?= deals\b)/m', '/\b(?:he|she) deals\b/', '/\b(?:He|She) deals\b/', '/\btwo times X\b/', '/^(Suspend X—\S+|[^:\n]+\.) X can\'t be 0\.$/mu'],
            ['CARDNAME', 'it deals', 'It deals', 'twice X', '$1'],
            $text,
        );
        // Every other `he`, `her` or `himself` is a character, too: players are always `they`.
        $text = (string) preg_replace(
            ['/\b(?:he|she)\b/', '/\b(?:He|She)\b/', '/\b(?:his|her)(?= (?:owner|controller|power|toughness|loyalty|name|mana|abilities|base|sneak|other types)\b)/', '/\b(?:him|her)\b/', '/\b(?:himself|herself)\b/'],
            ['it', 'It', 'its', 'it', 'itself'],
            $text,
        );
        $text = self::saidTransforming($text);
        // `Enchanted Forest`, of an Aura that enchants a Forest, and `a 1/1 creature you control`.
        $text = (string) preg_replace(
            // `Sacrifice another creature. You gain X life, where X is that creature's power.`: the one that was sacrificed.
            ['/\b([Ee])nchanted (?:Forest|Island|Mountain|Plains|Swamp)\b/', '/\b(a|each) (\d+)\/(\d+) creature you control\b/', '/(?<!may )(\b[Ss]acrifice (?:an?|another) (creature|artifact|permanent|land)\b[^.:"\n]*(?:\. [^."\n]*|, ))(?:that|the sacrificed) \2\'s (power|toughness|mana value)\b/'],
            ['$1nchanted land', '$1 creature you control with power $2 and toughness $3', '$1the $3 of the $2 sacrificed this way'],
            $text,
        );
        // Hooded Hydra: `As CARDNAME is turned face up, put five +1/+1 counters on it.`; see Game::turnFaceUp().
        $text = (string) preg_replace(
            ['/^You may look at the top card of your library and at face-down creatures you don\'t control any time\.$/m', '/^As CARDNAME enters or is turned face up, put (.+? counters?) on it\b(.*)$/m', '/^As CARDNAME is turned face up, (?=put )/m'],
            ["You may look at the top card of your library any time.\nYou may look at face-down creatures you don't control any time.", "CARDNAME enters with $1 on it$2\nWhen CARDNAME is just turned face up, put $1 on it$2", 'When CARDNAME is just turned face up, '],
            $text,
        );
        if (self::$withoutAbilityWords) {
            $text = preg_replace('/^(?:'.self::ABILITY_WORDS.') — /mu', '', $text);
        }

        $lines = array_merge([], ...array_map(self::sameForEach(...), array_values(array_filter(array_map('trim', explode("\n", $text)), fn ($line) => $line !== ''))));
        $lines = array_merge([], ...array_map(self::otherwiseLines(...), array_merge([], ...array_map(self::insteadLines(...), $lines))));

        $lines = self::withoutModeNames(array_map(self::sayingKeywordX(...), array_map(self::sayingChosen(...), $lines)));
        if (self::$ruled !== null) {
            $lines = array_map(fn (string $line) => self::$ruled[$line] ?? $line, $lines);
        }

        return self::$swapped === null ? $lines : array_map(fn (string $line) => self::$swapped[$line] ?? $line, $lines);
    }

    /**
     * What a card calls itself, the longest first.
     *
     * @param CardDefinition $card
     *
     * @return string[]
     */
    private static function namesOf(CardDefinition $card): array
    {
        // A double-faced or split card's face is named before ` // `.
        $face = explode(' // ', $card->name)[0];

        $names = [$card->name, $face, explode(',', $face)[0]];
        // `Dr. Beverly Crusher`: "Dr. Crusher".
        if (preg_match('/^(Dr\.|Mr\.|Mrs\.|Ms\.) \S+ (\S+)$/', $face, $titled)) {
            $names[] = "{$titled[1]} {$titled[2]}";
        }
        // `Zurgo Bellstriker`: "Zurgo can't block …", and `Captain Kathryn Janeway`: "Captain Janeway enters", are about itself.
        $words = explode(' ', $face);
        // `King Darien XLVIII`: "Sacrifice King Darien".
        if ($card->isLegendary() && preg_match('/^(\S+ .+) [IVXL]+$/', $face, $numbered)) {
            $names[] = $numbered[1];
        }
        // `Jaraku the Interloper`: "Remove a ki counter from Jaraku".
        // `Vraska the Unseen`: "deals combat damage to Vraska", though that is a planeswalker type too.
        if ($card->isLegendary() && in_array($words[1] ?? '', ['the', 'of'], true) && (! in_array($words[0], $card->subtypes, true) || preg_match('/\bdamage to '.preg_quote($words[0], '/').'(?=[,.])/', $card->text))
            && ! preg_match('/\b'.preg_quote($words[0], '/').' (?:the|of) /', str_replace($face, '', $card->text))) {
            $names[] = $words[0];
        } elseif ($card->isLegendary() && count($words) > 1) {
            $verbs = "can't|attacks?|blocks?|gets?|gains?|has|have|deals?|enters?|becomes?|fights?|dies?|or another|and at least|leaves|transforms|untaps?|is|are|was|entered";
            foreach (array_unique([$words[0].' '.$words[1], $words[0].' '.end($words), $words[0], end($words)]) as $short) {
                if ($short !== $face && strlen($short) > 2 && preg_match('/^[A-Z]|^[^\x00-\x7F]/', $short) && (! in_array($short, $card->subtypes, true) || $card->is('Planeswalker'))
                    && preg_match('/(?:^|\. |, | — |: |\b[Ww]hen |\b[Ww]henever |\b[Ii]f |\bX is |\b[Yy]ou may have )'.preg_quote($short, '/')."(?: (?:{$verbs})\\b|'s (?:base )?(?:power|toughness|mana value)\\b)|\\b(?:[Tt]ransform|[Ss]acrifice|[Uu]ntap|counters? on) ".preg_quote($short, '/').'(?=[.,])/mu', $card->text)) {
                    $names[] = $short;
                    break;
                }
            }
        }

        return array_unique(array_filter($names, fn ($name) => strlen(trim($name)) > (str_starts_with($face, "{$name}, ") ? 1 : 2)));
    }

    /**
     * @param string $line
     *
     * @return string[] Without their final periods.
     */
    private static function sentences(string $line): array
    {
        // `tap target creature an opponent controls and put a stun counter on it.`: two sentences, see modifies().
        $line = preg_replace('/\b(tap target [^.]+?) and put (\w+) stun counters? on it\./i', '$1. Put $2 stun counters on it.', $line);
        // Living End: `Each player exiles …, then sacrifices all creatures they control, then puts all cards they exiled this way onto the battlefield.`
        $line = (string) preg_replace(
            "/\\beach player exiles all ([\\w ]+ cards) from their graveyard, then sacrifices all creatures they control, then puts all cards they exiled this way onto the battlefield\\./i",
            'Exile all $1 from all graveyards. Each player sacrifices all creatures. Put all cards exiled this way onto the battlefield under their owners\' control.',
            $line
        );
        // `Exile target creature. Then if there are three or more cards exiled with CARDNAME, transform it.`
        $line = (string) preg_replace('/\b(if [^.]* exiled with CARDNAME, [^.]*\b(?:transform|sacrifice)) it\b/i', '$1 CARDNAME', $line);
        // `Destroy each other creature`: all but itself.
        $line = (string) preg_replace('/\b(destroy|exile) each other (creature|permanent|artifact|enchantment|land|planeswalker)(?= (?:with|of|you|your|an|that)\b|\.)/i', '$1 all other $2s', $line);
        // `CARDNAME and up to one other target creature you control both gain haste until end of turn.`
        $line = (string) preg_replace_callback(
            '/(^|: |\. |, )CARDNAME and ((?:up to one other |another )?target creature(?: you control| an opponent controls)?) (?:both |each )?(gain|get) ([^.]+)\.$/i',
            fn (array $m) => "{$m[1]}CARDNAME {$m[3]}s {$m[4]}. ".ucfirst($m[2])." {$m[3]}s {$m[4]}.",
            $line
        );
        $line = self::saidSuspended($line);
        // `Exile target card from a graveyard and copy it.`
        $line = (string) preg_replace('/\b(exile [^.]+?) and copy (it|them|those cards)\. /i', '$1. Copy $2. ', $line);
        // `Gain control of target creature until end of turn, untap that creature, and it gains haste until end of turn.`: one sentence for each.
        $line = (string) preg_replace_callback('/\b(gain control of [^,.]+ until end of turn), untap (it|that creature|that permanent), and (it|that creature) gains /i', fn (array $m) => "{$m[1]}. Untap {$m[2]}. ".ucfirst($m[3]).' gains ', $line);

        return self::sayingThisWay(self::sayingAtRandom(self::choosingFirst(self::topTogether(self::copiesTogether(self::playsTogether(self::searchesTogether(array_values(array_filter(array_map(fn ($s) => trim($s, " .\t"), preg_split('/(?<=\.)\s+/', $line)), fn ($s) => $s !== '')))))))));
    }

    /**
     * A line of keywords, which may include the ones with a cost or number:
     * `Flying, ward {2}`, `Crew 3`, `Cycling {2}`, `Kicker {1}{G}` …
     *
     * @param string $line
     * @param array  $result
     * @param bool   $spell
     *
     * @return bool
     */
    private static function keywords(string $line, array &$result, bool $spell): bool
    {
        $found = $result;
        // Escape (rule 702.138): `Escape—{4}{B}, Exile five other cards from your graveyard.`
        if (preg_match('/^Escape—'.self::COST.', Exile (\w+) other cards? from your graveyard\.?$/u', $line, $m) && is_int($n = self::amount($m[2])) && ! str_contains($m[1], 'X')) {
            $result['altCosts']['escape'] = $m[1];
            $result['keywords'][] = "escape {$n}";

            return true;
        }
        // Nethergoyf: `Escape—{2}{B}, Exile any number of other cards from your graveyard with four or more card types among them.`
        if (preg_match('/^Escape—'.self::COST.', (Exile any number of other cards from your graveyard with .+?)\.?$/u', $line, $m) && ! str_contains($m[1], 'X') && ($item = self::costItem($m[2])) !== null) {
            $result['altCosts']['escape'] = $m[1];
            $result['costItems']['escape'] = [$item];
            $result['keywords'][] = 'escape 0';

            return true;
        }
        // Bloodrush (an ability word): `Bloodrush — {R}, Discard CARDNAME: Target attacking creature gets +4/+4 until end of turn.`; see Game::bloodrush().
        if (preg_match('/^Bloodrush — '.self::COST.', Discard CARDNAME: (Target attacking creature gets .+)\.$/u', $line, $m) && ! str_contains($m[1], 'X')
            && ($effects = self::effects($m[2])) !== null && count($effects) === 1 && $effects[0]['type'] === 'pump' && ($effects[0]['target'] ?? null) === 'attacking') {
            $result['altCosts']['bloodrush'] = $m[1];
            $result['altCosts']['bloodrushText'] = $m[2];

            return true;
        }
        // Recover (rule 702.59): see RecoverResolution (queued graveyard trigger).
        // Garza's exact life-cost wording; its value is evaluated only when paying at resolution.
        if ($line === 'Recover—Pay half your life, rounded up.') {
            $result['altCosts']['recover'] = CardDefinition::RECOVER_HALF_LIFE;

            return true;
        }
        if (preg_match('/^Recover '.self::COST.'\.?$/u', $line, $m) && ! str_contains($m[1], 'X')) {
            $result['altCosts']['recover'] = $m[1];

            return true;
        }
        // Mayhem: cast from your graveyard the turn you discarded it; see Game::whyNotFromGraveyard().
        if (preg_match('/^Mayhem '.self::COST.'\.?$/u', $line, $m) && ! str_contains($m[1], 'X')) {
            $result['altCosts']['mayhem'] = $m[1];

            return true;
        }
        // Sneak (rule 702.190): cast during the declare blockers step by returning an unblocked attacker; see Game::whyNotCast().
        if (preg_match('/^Sneak '.self::COST.'\.?$/u', $line, $m) && ! str_contains($m[1], 'X')) {
            $result['altCosts']['sneak'] = $m[1];

            return true;
        }
        // Craft (rule 702.167): exile it and what it is crafted with, from the battlefield or your graveyard, and it comes back transformed.
        if (preg_match('/^Craft with (.+) '.self::COST.'$/i', $line, $m) && ($items = self::craftedWith($m[1])) !== null) {
            $result['activated'][] = ['text' => $line, 'cost' => ['mana' => $m[2], 'exileBattlefield' => true, 'items' => $items],
                'effects' => [['type' => 'return_self', 'self' => true, 'transformed' => true, 'crafted' => true]], 'sorcery' => true, 'once' => false];

            return true;
        }
        // `Goblin offering` (rule 702.48): cast at any time by sacrificing one, which pays as much as its own mana cost; see Game::offered().
        if (preg_match('/^([A-Z][a-z]+) offering$/', $line, $m)) {
            $result['altCosts']['offering'] = "{sub:{$m[1]}|changeling}";

            return true;
        }
        // Emerge (rule 702.119): cast for this cost by sacrificing a creature, or an artifact when it is from those, less its mana value; see Game::emergeFodder().
        if (preg_match('/^Emerge (?:from (?<from>artifact) )?'.self::COST.'\.?$/u', $line, $m) && ! str_contains($m[2], 'X')) {
            $result['altCosts']['emerge'] = $m[2];
            array_push($result['keywords'], ...$m['from'] === '' ? [] : ["emerge from {$m['from']}"]);

            return true;
        }
        // Miracle (rule 702.94): cast for this cost as the first card its owner draws in a turn; see Game::draw().
        if (preg_match('/^Miracle '.self::COST.'\.?$/u', $line, $m)) {
            $result['altCosts']['miracle'] = $m[1];

            return true;
        }
        // Splice onto Arcane (rule 702.47): revealed from hand as an Arcane spell is cast, adding its effects for this cost; see Game::splicers().
        if ($spell && preg_match('/^Splice onto (Arcane|instant or sorcery) '.self::COST.'\.?$/iu', $line, $m) && ! str_contains($m[2], 'X')) {
            $result['altCosts']['splice'] = $m[2];
            if ($m[1] !== 'Arcane') {
                $result['keywords'][] = 'splice onto instant or sorcery';
            }

            return true;
        }
        // Harmonize (rule 702.180): cast from your graveyard, tapping a creature for its power off the cost, then exiled.
        if ($spell && preg_match('/^Harmonize '.self::COST.'\.?$/u', $line, $m)) {
            $result['altCosts']['harmonize'] = $m[1];

            return true;
        }
        // Disturb (rule 702.146): cast transformed from your graveyard.
        if (preg_match('/^Disturb '.self::COST.'$/u', $line, $m) && ! str_contains($m[1], 'X')) {
            $result['altCosts']['disturb'] = $m[1];

            return true;
        }
        // `Hexproof from artifacts, creatures, and enchantments`: one keyword.
        $line = (string) preg_replace('/\b(hexproof from \w+), (\w+), and (\w+)\.?$/i', '$1 and $2 and $3', $line);
        // `Convoke.` and `Rebound.` are written with a period in some sets.
        foreach (array_map('trim', preg_split('/[,;]\s*/', self::protections(rtrim($line, '.')))) as $part) {
            $word = strtolower($part);
            if (in_array($word, CardDefinition::KEYWORDS, true) && ! in_array($word, ['evolve', 'unleash'], true)) {
                $found['keywords'][] = $word;
            } elseif (preg_match('/^(bushido|toxic|bloodthirst|dredge) (\d+)$/', $word, $m)) {
                // Dredge (rule 702.52): see Game::draw().
                $found['keywords'][] = "{$m[1]} {$m[2]}";
            } elseif (preg_match('/^afflict (\d+)$/', $word, $m) && ! $spell) {
                // Afflict (rule 702.130): the defending player loses N life when it becomes blocked.
                $found['triggered'][] = ['text' => $part, 'event' => 'blocked', 'effects' => [['type' => 'lose_life', 'amount' => (int) $m[1], 'each' => 'opponent']]];
            } elseif (preg_match('/^ward '.self::COST.'$/i', $part, $m)) {
                $found['ward'] = ['mana' => $m[1]];
                $found['wardInstances'][] = $found['ward'];
            } elseif (preg_match('/^ward—pay (\d+) life\.?$/iu', $part, $m)) {
                $found['ward'] = ['life' => (int) $m[1]];
                $found['wardInstances'][] = $found['ward'];
            } elseif (preg_match('/^ward—discard a card\.?$/iu', $part)) {
                $found['ward'] = ['discard' => 1];
                $found['wardInstances'][] = $found['ward'];
            } elseif (preg_match('/^kicker '.self::COST.'$/i', $part, $m)) {
                $found['kicker'] = $m[1];
            } elseif (preg_match('/^multikicker '.self::COST.'$/i', $part, $m)) {
                // Multikicker (rule 702.33c): kicker paid any number of times; see Game::castOptions().
                $found['kicker'] = $m[1];
                $found['keywords'][] = 'multikicker';
            } elseif (preg_match('/^replicate '.self::COST.'\.?$/i', $part, $m) && $spell && ! isset($found['kicker'])) {
                // Replicate (rule 702.56): paid like multikicker, a copy for each payment; see Game::castTriggers().
                $found['kicker'] = $m[1];
                $found['keywords'][] = 'multikicker';
                $found['keywords'][] = 'replicate';
            } elseif (preg_match('/^teamwork (\d+)$/i', $part, $m) && $spell) {
                // Teamwork: tap creatures with that much total power as you cast it; see Game::teamworkFodder().
                $found['altCosts']['teamwork'] = $m[1];
            } elseif (preg_match('/^Affinity for ([A-Z][a-z]+)$/', ucfirst($part), $m) && strtolower($m[1]) !== 'artifacts' && ($type = $m[1] === 'Equipment' ? 'Equipment' : self::subtypeOf($m[1])) !== null) {
                // Affinity for Equipment, Slivers …: {1} less for each one you control; see Game::paymentFor().
                $found['keywords'][] = "affinity for sub:{$type}";
            } elseif (preg_match('/^gift (a card|a food|a treasure|a clue|a tapped fish)$/i', $part, $m)) {
                // Gift (rule 702.174): an opponent gets it as the spell resolves, if it was promised; see Game::giveGift().
                $found['altCosts']['gift'] = substr(strtolower($m[1]), 2);
            } elseif (preg_match('/^entwine '.self::COST.'$/i', $part, $m) && $spell) {
                // Entwine (rule 702.42): every mode, for this much more.
                $found['entwine'] = $m[1];
            } elseif (preg_match('/^flashback '.self::COST.'$/i', $part, $m) && $spell) {
                $found['flashback'] = $m[1];
            } elseif (preg_match('/^bestow '.self::COST.'$/i', $part, $m) && ! $spell) {
                $found['bestow'] = ['cost' => $m[1]];
            } elseif (preg_match('/^unearth '.self::COST.'$/i', $part, $m) && ! $spell) {
                $found['unearth'] = $m[1];
            } elseif (preg_match('/^scavenge '.self::COST.'$/i', $part, $m) && ! $spell && ! str_contains($m[1], 'X')) {
                // Scavenge (rule 702.97): exile it from your graveyard, as a sorcery, for +1/+1 counters equal to its power.
                $found['altCosts']['scavenge'] = $m[1];
            } elseif (preg_match('/^cycling '.self::COST.'$/i', $part, $m)) {
                $found['cycling'] = $m[1];
            } elseif (preg_match('/^((?:[a-z]+ )?land|[a-z]+)cycling '.self::COST.'$/i', $part, $m) && ($finds = ObjectText::read(str_ends_with($m[1], ' land') ? strtolower($m[1]) : ucfirst(strtolower($m[1])))) !== null && $finds['rest'] === '') {
                // Typecycling (rule 702.29e): search for that card instead of drawing.
                $found['cycling'] = $m[2];
                $found['cyclingFinds'] = $finds['selector'];
            } elseif (strtolower($part) === 'job select' && ! $spell) {
                $found['triggered'][] = ['text' => 'Job select', 'event' => 'enters', 'effects' => [['type' => 'job_select', 'self' => true]]];
            } elseif (preg_match('/^(morph|megamorph|disguise) '.self::COST.'$/i', $part, $m) && ! $spell) {
                $found['morph'] = ['kind' => strtolower($m[1]), 'cost' => $m[2]];
            } elseif (preg_match('/^crew (\d+)$/i', $part, $m) && ! $spell) {
                $found['activated'][] = ['text' => $part, 'cost' => ['crew' => (int) $m[1]], 'effects' => [['type' => 'crewed', 'self' => true]], 'sorcery' => false, 'once' => false];
            } elseif (strtolower($part) === 'start your engines!' && ! $spell) {
                // Speed (rule 702.179): see Game::updateSpeed().
                $found['keywords'][] = 'start your engines';
            } elseif (strtolower($part) === 'station' && ! $spell) {
                // Station (rule 702.184): tap another creature for charge counters equal to its power, as a sorcery.
                $found['activated'][] = ['text' => 'Station', 'cost' => ['station' => true], 'effects' => [['type' => 'charge', 'amount' => 0, 'self' => true]], 'sorcery' => true, 'once' => false];
            } elseif (preg_match('/^soulshift (\d+)$/i', $part, $m) && ! $spell) {
                // Soulshift (rule 702.46): when it dies, return a Spirit card with mana value N or less.
                $found['triggered'][] = ['text' => $part, 'event' => 'dies', 'effects' => [['type' => 'bounce', 'target' => "spirit_card_yours_{$m[1]}"]]];
            } elseif (preg_match('/^hideaway (\d+)$/i', $part, $m) && ! $spell) {
                // Hideaway (rule 702.75): one of the top N exiled face down for later; see Game::hideaway().
                $found['triggered'][] = ['text' => $part, 'event' => 'enters', 'effects' => [['type' => 'hideaway', 'amount' => (int) $m[1], 'self' => true]]];
            } elseif (preg_match('/^fabricate (\d+)$/i', $part, $m) && ! $spell) {
                // Fabricate (rule 702.123): choose counters or Servos as the ability resolves.
                $found['triggered'][] = ['text' => $part, 'event' => 'enters', 'effects' => [['type' => 'fabricate', 'amount' => (int) $m[1], 'self' => true]]];
            } elseif (preg_match('/^renown (\d+)$/i', $part, $m) && ! $spell) {
                // Renown (rule 702.112): the first time it deals combat damage to a player.
                $found['triggered'][] = ['text' => $part, 'event' => 'combat_damage', 'effects' => [['type' => 'renown', 'amount' => (int) $m[1], 'self' => true]]];
            } elseif (preg_match('/^modular (\d+)$/i', $part, $m) && ! $spell) {
                // Modular (rule 702.43): its +1/+1 counters move to an artifact creature as it dies.
                $found['counters'] = (int) $found['counters'] + (int) $m[1];
                $found['triggered'][] = ['text' => $part, 'event' => 'dies', 'effects' => [['type' => 'counters', 'amount' => 'counters', 'target' => 'artifact_creature', 'modular' => true]]];
            } elseif ($word === 'evolve' && ! $spell) {
                // Evolve (rule 702.100): see Game::putOntoBattlefield().
                $found['keywords'][] = 'evolve';
                $found['triggered'][] = ['text' => 'Evolve', 'event' => 'evolve', 'effects' => [['type' => 'counters', 'amount' => 1, 'self' => true, 'evolves' => true]]];
            } elseif ($word === 'for mirrodin!' && ! $spell) {
                // For Mirrodin! (rule 702.163): a 2/2 red Rebel token to carry it.
                $found['triggered'][] = ['text' => 'For Mirrodin!', 'event' => 'enters', 'effects' => [['type' => 'for_mirrodin', 'self' => true]]];
            } elseif (preg_match('/^awaken (\d+)—'.self::COST.'$/iu', $part, $m) && $spell) {
                // Awaken (rule 702.113): see Game::awaken().
                $found['altCosts']['awaken'] = $m[2];
                $found['keywords'][] = "awaken {$m[1]}";
            } elseif ($word === 'conspire' && $spell) {
                // Conspire (rule 702.78): see Game::conspirators().
                $found['keywords'][] = 'conspire';
            } elseif (preg_match('/^casualty (\d+)$/', $word, $m) && $spell) {
                // Casualty (rule 702.153): see Game::castOptions().
                $found['keywords'][] = "casualty {$m[1]}";
            } elseif ($word === 'ravenous' && ! $spell && $found['counters'] === 0) {
                // Ravenous (rule 702.156): X +1/+1 counters, and a card when it enters if X is 5 or more; see Game::putOntoBattlefield().
                $found['counters'] = 'X';
                $found['triggered'][] = ['text' => 'Ravenous', 'event' => 'ravenous', 'effects' => [['type' => 'draw', 'amount' => 1]]];
            } elseif ($word === 'living weapon' && ! $spell) {
                // Living weapon (rule 702.92): a 0/0 Germ token to carry it.
                $found['triggered'][] = ['text' => 'Living weapon', 'event' => 'enters', 'effects' => [['type' => 'living_weapon', 'self' => true]]];
            } elseif ($word === 'extort' && ! $spell) {
                $found['triggered'][] = ['text' => 'Extort', 'event' => 'cast_spell', 'effects' => [self::EXTORT]];
            } elseif (preg_match('/^overload '.self::COST.'$/i', $part, $m) && $spell) {
                // Overload (rule 702.96): see Game::castOptions().
                $found['altCosts']['overload'] = $m[1];
            } elseif (preg_match('/^(eternalize|embalm) '.self::COST.'$/i', $part, $m) && ! $spell) {
                // Eternalize and embalm: see Game::embalm().
                $found['altCosts'][strtolower($m[1])] = $m[2];
            } elseif ($word === 'increment' && ! $spell) {
                // Increment: a +1/+1 counter when you cast a spell with more mana than its power or toughness; see Game::castTriggers().
                $found['keywords'][] = 'increment';
            } elseif ($word === 'enlist' && ! $spell) {
                $found['keywords'][] = 'enlist';
            } elseif (preg_match('/^protection from (white|blue|black|red|green|artifacts|creatures|enchantments|instants|sorceries|planeswalkers)$/', $word) && ! $spell) {
                // Protection from a color or a card type (rule 702.16): see Game::protectedFrom().
                $found['keywords'][] = $word;
            } elseif ($word === 'hexproof from activated and triggered abilities' && ! $spell) {
                $found['keywords'][] = 'untargetable ability opp {any}';
            } elseif (preg_match('/^hexproof from (.+)$/', $word, $m) && ! $spell && ($from = self::fromWhat($m[1])) !== null) {
                // Hexproof from a quality (rule 702.11d): see Game::hexproofFrom().
                $found['keywords'][] = "hexproof from {{$from}}";
            } elseif (preg_match('/^[Pp]rotection from (.+)$/', $part, $m) && ! $spell && ($from = self::protection($m[1])) !== null) {
                // `Protection from Assassins`, `from multicolored`; see ChoiceText.
                $found['keywords'][] = $from;
            } elseif (preg_match('/^impending (\d+) ?— ?'.self::COST.'$/iu', $part, $m) && ! $spell) {
                // Impending (rule 702.176): cast for less, a non-creature until its time counters are gone; see Game::isCreature().
                $found['altCosts']['impending'] = $m[2];
                $found['keywords'][] = "impending {$m[1]}";
            } elseif (preg_match('/^prototype '.self::COST.' — (\d+)\/(\d+)$/iu', $part, $m) && ! $spell) {
                // Prototype (rule 702.160): cast smaller for less, see Game::prototype().
                $found['altCosts']['prototype'] = $m[1];
                $found['keywords'][] = "prototype {$m[2]}/{$m[3]}";
            } elseif (preg_match('/^tribute (\d+)$/', $word, $m) && ! $spell) {
                // Tribute (rule 702.104): the opponent never pays it, so `if tribute wasn't paid` always happens.
                $found['keywords'][] = "tribute {$m[1]}";
            } elseif (preg_match('/^buyback '.self::COST.'$/i', $part, $m) && $spell) {
                // Buyback (rule 702.27): an additional cost that returns the spell to its owner's hand.
                $found['altCosts']['buyback'] = $m[1];
            } elseif (preg_match('/^escalate '.self::COST.'$/i', $part, $m) && $spell) {
                // Escalate (rule 702.120): paid for each mode chosen beyond the first; see Game::castCost().
                $found['altCosts']['escalate'] = $m[1];
            } elseif ($word === 'ingest' && ! $spell) {
                // Ingest (rule 702.115): the damaged player exiles the top card of their library.
                $found['triggered'][] = ['text' => 'Ingest', 'event' => 'combat_damage', 'effects' => [['type' => 'ingest']]];
            } elseif (preg_match('/^transmute '.self::COST.'$/i', $part, $m)) {
                // Transmute (rule 702.53): discard it as a sorcery to search for a card with the same mana value; see Game::transmute().
                $found['altCosts']['transmute'] = $m[1];
            } elseif (preg_match('/^(dash|evoke|warp|plot|blitz|freerunning|prowl|surge|spectacle|cleave|web-slinging|mutate) '.self::COST.'$/i', $part, $m)) {
                // Other ways to cast it: see Game::castOptions().
                $found['altCosts'][str_replace('-', '', strtolower($m[1]))] = $m[2];
            } elseif (preg_match('/^echo (?:'.self::COST.'|as much as your life total)$/i', $part, $m) && ! $spell) {
                // Echo (rule 702.30): see Game::applyEffect().
                // Volcano Hellion: worked out as it is paid.
                $found['altCosts']['echo'] = $m[1] ?? '#life';
                $found['triggered'][] = ['text' => $part, 'event' => 'upkeep', 'effects' => [['type' => 'echo', 'self' => true]]];
            } elseif ($word === 'epic' && $spell) {
                $found['effects'][] = ['type' => 'epic'];
            } elseif ($word === 'haunt') {
                // Haunt (rule 702.55): exiled haunting a creature as it dies (or as the spell resolves); see Game::haunt().
                $found['keywords'][] = 'haunt';
                if (! $spell) {
                    $found['triggered'][] = ['text' => 'Haunt', 'event' => 'dies', 'effects' => [['type' => 'haunt', 'self' => true]]];
                }
            } elseif ($word === 'paradigm' && $spell) {
                // Paradigm: exiled as it resolves, then copied for free each first main phase; see Game::spellLeavesStack().
                $found['keywords'][] = 'paradigm';
            } elseif ($word === 'cascade') {
                // Cascade (rule 702.85): see Game::cascade().
                $found['keywords'][] = 'cascade';
                $found['triggered'][] = ['text' => 'Cascade', 'event' => 'cascade', 'effects' => [['type' => 'cascade']]];
            } elseif (preg_match('/^cumulative upkeep '.self::COST.'$/i', $part, $m) && ! $spell) {
                // Cumulative upkeep (rule 702.24): an age counter each upkeep, then pay for each or sacrifice it.
                $found['altCosts']['cumulative'] = $m[1];
                $found['triggered'][] = ['text' => $part, 'event' => 'upkeep', 'effects' => [['type' => 'cumulative_upkeep', 'self' => true]]];
            } elseif (preg_match('/^foretell '.self::COST.'$/i', $part, $m)) {
                // Foretell (rule 702.143): exiled face down for {2} on your turn, cast on a later turn for this.
                $found['altCosts']['foretell'] = $m[1];
            } elseif (preg_match('/^madness '.self::COST.'$/i', $part, $m)) {
                // Madness (rule 702.35): discarded, it is exiled and may be cast for this while its trigger waits.
                $found['altCosts']['madness'] = $m[1];
                $found['triggered'][] = ['text' => 'Madness', 'event' => 'madness', 'effects' => [['type' => 'madness']]];
            } elseif (preg_match('/^suspend (\d+|X)—'.self::COST.'$/iu', $part, $m) && ($m[1] === 'X') === str_contains($m[2], '{X}')) {
                // Suspend (rule 702.62): see Game::suspend().
                $found['altCosts']['suspend'] = $m[2];
                $found['keywords'][] = "suspend {$m[1]}";
            } elseif (preg_match('/^ninjutsu '.self::COST.'$/i', $part, $m) && ! $spell) {
                // Ninjutsu (rule 702.49): see Game::ninjutsu().
                $found['altCosts']['ninjutsu'] = $m[1];
            } elseif (preg_match('/^offspring '.self::COST.'$/i', $part, $m) && ! $spell && $found['kicker'] === null) {
                // Offspring (rule 702.175): an optional additional cost, like kicker; a 1/1 token copy when it enters.
                $found['kicker'] = $m[1];
                $found['keywords'][] = 'offspring';
                $found['triggered'][] = ['text' => $part, 'event' => 'enters', 'kicked' => true, 'effects' => [['type' => 'offspring']]];
            } elseif (preg_match('/^afterlife (\d+)$/i', $part, $m) && ! $spell && ($spirit = self::effect('create a 1/1 white and black Spirit creature token with flying')) !== null) {
                // Afterlife (rule 702.135): flying Spirits when it goes to the graveyard from the battlefield.
                $found['triggered'][] = ['text' => $part, 'event' => 'to_graveyard', 'effects' => [['amount' => (int) $m[1]] + $spirit]];
            } elseif (preg_match('/^annihilator (\d+)$/i', $part, $m) && ! $spell) {
                // Annihilator (rule 702.86): the defending player sacrifices that many permanents, their weakest.
                $found['triggered'][] = ['text' => $part, 'event' => 'attacks', 'effects' => [['type' => 'edict', 'amount' => (int) $m[1]]]];
            } elseif (preg_match('/^backup (\d+)$/i', $part, $m) && ! $spell) {
                // Backup (rule 702.165): counters on target creature; another one gains this creature's keywords until end of turn.
                $found['keywords'][] = 'backup';
                $found['triggered'][] = ['text' => $part, 'event' => 'enters', 'effects' => [['type' => 'backup', 'amount' => (int) $m[1], 'target' => 'creature']]];
            } elseif (preg_match('/^mobilize (\d+)$/i', $part, $m) && ! $spell) {
                // Mobilize (rule 702.181): attacking Warrior tokens, sacrificed at the end step.
                $found['triggered'][] = ['text' => $part, 'event' => 'attacks', 'effects' => [['type' => 'mobilize', 'amount' => (int) $m[1]]]];
            } elseif (preg_match('/^firebending (\d+)$/i', $part, $m) && ! $spell) {
                // Firebending (rule 702.188): {R} for each, when it attacks.
                $found['triggered'][] = ['text' => $part, 'event' => 'attacks', 'effects' => [['type' => 'add_mana', 'color' => 'R', 'amount' => (int) $m[1], 'bends' => true]]];
            } elseif (preg_match('/^graft (\d+)$/i', $part, $m) && ! $spell) {
                // Graft (rule 702.58): its counters move, one at a time, to your creatures as they enter.
                $found['counters'] = (int) $found['counters'] + (int) $m[1];
                $found['keywords'][] = 'graft';
                $found['triggered'][] = ['text' => $part, 'event' => 'graft', 'effects' => [['type' => 'graft', 'self' => true]]];
            } elseif (! $spell && ($does = self::devours($part)) !== null) {
                // Devour (rule 702.82): see EnteringText.
                $found['keywords'][] = strtolower($part);
                array_push($found['asEnters'], ...$does);
            } elseif (in_array($word, ['unleash', 'riot'], true) && ! $spell) {
                // Unleash (rule 702.98) and riot (rule 702.136): its controller chooses; see Entering.
                $found['asEnters'][] = ['type' => $word];
                $found['keywords'][] = $word;
            } elseif (preg_match('/^fading (\d+)$/i', $part, $m) && ! $spell) {
                // Fading (rule 702.32): sacrifice only when an upkeep cannot remove a fade counter.
                $found['keywords'][] = "fading {$m[1]}";
                $found['otherCounters']['fade'] = ($found['otherCounters']['fade'] ?? 0) + (int) $m[1];
                $found['triggered'][] = ['text' => $part, 'event' => 'upkeep', 'effects' => [['type' => 'fading', 'self' => true]]];
            } elseif (preg_match('/^vanishing(?: (\d+))?$/i', $part, $m) && ! $spell) {
                // Vanishing (rule 702.63): time counters, one removed each upkeep; sacrificed when the last goes. Without a number it enters with none.
                $found['keywords'][] = 'vanishing '.($m[1] ?? 0);
                $found['triggered'][] = ['text' => $part, 'event' => 'upkeep', 'effects' => [['type' => 'vanishing', 'self' => true]]];
            } elseif ($word === 'mentor' && ! $spell) {
                // Mentor (rule 702.134): a +1/+1 counter on an attacking creature with lesser power.
                $found['triggered'][] = ['text' => 'Mentor', 'event' => 'attacks', 'effects' => [['type' => 'counters', 'amount' => 1, 'target' => 'attacking_lesser']]];
            } elseif ($word === 'training' && ! $spell) {
                // Training (rule 702.149): a +1/+1 counter when it attacks with a creature with greater power.
                $found['triggered'][] = ['text' => 'Training', 'event' => 'attacks', 'effects' => [['type' => 'training', 'self' => true]]];
            } elseif ($word === 'exploit' && ! $spell) {
                // Exploit (rule 702.110): see Game::applyEffect().
                $found['triggered'][] = ['text' => 'Exploit', 'event' => 'enters', 'effects' => [['type' => 'exploit', 'self' => true]]];
            } elseif (preg_match('/^saddle (\d+)$/i', $part, $m) && ! $spell) {
                // Saddle (rule 702.171): like crew, but only as a sorcery, and it stays a creature.
                $found['activated'][] = ['text' => $part, 'cost' => ['crew' => (int) $m[1]], 'effects' => [['type' => 'saddled', 'self' => true]], 'sorcery' => true, 'once' => false];
            } elseif (preg_match('/^level up '.self::COST.'$/i', $part, $m) && ! $spell) {
                $found['activated'][] = ['text' => $part, 'cost' => ['mana' => $m[1]], 'effects' => [['type' => 'level', 'self' => true]], 'sorcery' => true, 'once' => false];
            } else {
                return false;
            }
        }
        foreach ($found['altCosts'] as $way => $cost) {
            // An X is chosen for these; see ChosenX.
            if (str_contains($cost, 'X') && ! in_array($way, ['dash', 'evoke', 'warp', 'overload', 'freerunning', 'prowl', 'surge', 'spectacle', 'cleave', 'madness', 'foretell', 'suspend'], true)) {
                return false;
            }
        }
        foreach (['entwine', 'morph', 'unearth'] as $cost) {
            if ($found[$cost] !== null && str_contains(is_array($found[$cost]) ? $found[$cost]['cost'] : $found[$cost], 'X')) {
                return false;
            }
        }
        $found['keywords'] = array_values(array_unique($found['keywords']));
        $result = $found;

        return true;
    }

    /**
     * A mana ability, or another one on the same permanent: a painland's
     * `{T}: Add {C}.` and `{T}: Add {R} or {G}. CARDNAME deals 1 damage to
     * you.` make one source of {C}, {R} or {G} that hurts for the colors.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function manaAbility(string $line, array &$result): bool
    {
        // Hushwood Verge: `{T}: Add {W}. Activate only if you control a Forest or a Plains.`; see Game::manaOf().
        if (preg_match('/^(\{T\}(?:, Pay 1 life)?: Add .+?\.) Activate only if (.+)\.$/', $line, $match)) {
            $probe = ['mana' => null] + $result;
            $before = array_diff_key($result['mana'] ?? [], ['onlyIf' => true]);
            if (($before['count'] ?? 0) !== 0 && ! self::isPlainMana($before) || ! is_string($if = self::interveningIf("if {$match[2]}, x")[0] ?? null)
                || ! self::manaAbility($match[1], $probe) || ! self::isPlainMana($probe['mana'])) {
                return false;
            }
            $result['mana'] ??= ['count' => 0, 'colors' => []];
            $result['mana']['onlyIf'][] = ['if' => $if] + $probe['mana'];

            return true;
        }
        if (isset($result['mana']['onlyIf'])) {
            $probe = ['mana' => $result['mana']['count'] === 0 ? null : array_diff_key($result['mana'], ['onlyIf' => true])] + $result;
            if (! self::manaAbility($line, $probe) || ! self::isPlainMana($probe['mana'])) {
                return false;
            }
            $result['mana'] = $probe['mana'] + ['onlyIf' => $result['mana']['onlyIf']];

            return true;
        }
        // Beastcaller Savant: `{T}: Add one mana of any color. Spend this mana only to cast a creature spell.`; see Game::payFor().
        if (preg_match('/^(.+\.) Spend this mana only to cast (?:an? )?(creature|artifact) spells?\.$/', $line, $match)) {
            if ($result['mana'] !== null) {
                return false;
            }
            if (! self::manaAbility($match[1], $result) || ($result['mana']['noTap'] ?? false) || ($result['mana']['filter'] ?? false)) {
                $result['mana'] = null;

                return false;
            }
            $result['mana']['only'] = ['cast {'.$match[2].'}'];

            return true;
        }
        // `{2}: Add one mana of any color.` and `{1}: … Activate only once each turn.`: a filter that doesn't tap; see Game::payFor().
        if (preg_match('/^\{(\d)\}: Add one mana of any colou?r\.( Activate only once each turn\.)?$/', $line, $match)) {
            if ($result['mana'] !== null) {
                return false;
            }
            $result['mana'] = ['count' => 0, 'colors' => ['C'], 'filter' => true, 'noTap' => true] + ((int) $match[1] !== 1 ? ['filterCost' => (int) $match[1]] : []) + (($match[2] ?? '') !== '' ? ['once' => true] : []);

            return true;
        }
        // The Devotees: `{1}: Add {R}, {W}, or {B}. Activate only once each turn.`
        if (preg_match('/^\{(\d)\}: Add (\{[WUBRG]\}(?:,? (?:or )?\{[WUBRG]\})+)\.( Activate only once each turn\.)?$/', $line, $match)) {
            if ($result['mana'] !== null) {
                return false;
            }
            preg_match_all('/\{([WUBRG])\}/', $match[2], $symbols);
            $result['mana'] = ['count' => 0, 'colors' => ['C'], 'filter' => true, 'noTap' => true, 'filterAs' => ['count' => 1, 'colors' => array_values(array_unique($symbols[1]))]]
                + ((int) $match[1] !== 1 ? ['filterCost' => (int) $match[1]] : []) + (($match[3] ?? '') !== '' ? ['once' => true] : []);

            return true;
        }
        if ($result['mana']['noTap'] ?? false) {
            return false;
        }
        // `{1}, {T}: Add one mana of any color.`: see Game::payFor().
        if (preg_match('/^\{1\}, \{T\}: Add one mana of any colou?r\.$/', $line)) {
            if ($result['mana'] === null) {
                $result['mana'] = ['count' => 0, 'colors' => ['C'], 'filter' => true];
            } elseif (($result['mana']['filter'] ?? false) || ($result['mana']['sacrifice'] ?? false)) {
                return false;
            } else {
                $result['mana']['filter'] = true;
            }

            return true;
        }
        // A Signet's `{1}, {T}: Add {W}{U}.`: two mana for {1}, see Game::payFor().
        if (preg_match('/^\{1\}, \{T\}: Add \{([WUBRGC])\}\{([WUBRGC])\}\.$/', $line, $match)) {
            $two = ['count' => 2, 'colors' => array_values(array_unique([$match[1], $match[2]])), 'fixed' => [[$match[1]], [$match[2]]]];
            if ($result['mana'] === null) {
                $result['mana'] = ['count' => 0, 'colors' => ['C'], 'filter' => true, 'filterAs' => $two];
            } elseif (($result['mana']['filter'] ?? false) || ($result['mana']['sacrifice'] ?? false) || isset($result['mana']['fixed'])) {
                return false;
            } else {
                $result['mana'] += ['filter' => true, 'filterAs' => $two];
            }

            return true;
        }
        // A filter land's `{W/U}, {T}: Add {W}{W}, {W}{U}, or {U}{U}.`: like a Signet, its cost paid with either color.
        if (preg_match('/^\{([WUBRG])\/([WUBRG])\}, \{T\}: Add \{(\w)\}\{(\w)\}, \{(\w)\}\{(\w)\}, or \{(\w)\}\{(\w)\}\.$/', $line, $match)
            && [$match[3], $match[4], $match[5], $match[6], $match[7], $match[8]] === [$match[1], $match[1], $match[1], $match[2], $match[2], $match[2]]) {
            $pair = [$match[1], $match[2]];
            $two = ['count' => 2, 'colors' => $pair, 'fixed' => [$pair, $pair]];
            if ($result['mana'] === null) {
                $result['mana'] = ['count' => 0, 'colors' => ['C'], 'filter' => true, 'filterAs' => $two, 'filterPays' => $pair];
            } elseif (($result['mana']['filter'] ?? false) || ($result['mana']['sacrifice'] ?? false) || isset($result['mana']['fixed'])) {
                return false;
            } else {
                $result['mana'] += ['filter' => true, 'filterAs' => $two, 'filterPays' => $pair];
            }

            return true;
        }
        // Elvish Archdruid: `{T}: Add {G} for each Elf you control.`; see Game::manaSources().
        if (preg_match('/^\{T\}: Add \{([WUBRGC])\} for each (creature|artifact|[A-Z][a-z]+) you control\.$/', $line, $match) && $result['mana'] === null
            && ($kind = $match[2] === 'creature' ? 'Creature' : ($match[2] === 'artifact' ? 'Artifact' : self::subtypeOf($match[2]))) !== null) {
            $result['mana'] = ['count' => 1, 'colors' => [$match[1]], 'same' => true, 'countPer' => $kind];

            return true;
        }
        // Serra's Sanctum: `{T}: Add {W} for each enchantment you control.`, whatever is counted.
        if ($result['mana'] === null && preg_match('/^\{T\}: Add (?:\{([WUBRGC])\} for each|an amount of \{([WUBRGC])\} equal to) (.+)\.$/', $line, $match)
            && ($count = $match[1] !== '' ? self::numberOf($match[3]) : self::quantity($match[3])) !== null && ! preg_match('/\bits:\w|\b(?:sacrificed|that)\b/', $count)) {
            $result['mana'] = ['count' => 1, 'colors' => [$match[1] !== '' ? $match[1] : $match[2]], 'same' => true, 'counts' => str_replace('its:', 'self', $count)];

            return true;
        }
        // Topiary Lecturer: `{T}: Add an amount of {G} equal to CARDNAME's power.`; see Game::manaSources().
        if (preg_match("/^\{T\}: Add an amount of \{([WUBRGC])\} equal to CARDNAME's power\.$/", $line, $match) && $result['mana'] === null) {
            $result['mana'] = ['count' => 1, 'colors' => [$match[1]], 'same' => true, 'powerCount' => true];

            return true;
        }
        // Springleaf Drum: `{T}, Tap an untapped creature you control: Add one mana of any color.`; see Game::manaSources().
        if (preg_match('/^\{T\}, Tap an untapped creature you control: Add one mana of any colou?r\.$/', $line)) {
            $any = ['count' => 1, 'colors' => ['W', 'U', 'B', 'R', 'G']];
            if ($result['mana'] === null) {
                $result['mana'] = $any + ['tapCreature' => true];
            } elseif ($result['mana']['count'] === 1 && ! isset($result['mana']['withCreature']) && array_diff(array_keys($result['mana']), ['count', 'colors']) === []) {
                // Scene of the Crime: `{T}: Add {C}.` too, so either.
                $result['mana']['withCreature'] = $any;
            } else {
                return false;
            }

            return true;
        }
        // Wild Cantor: `Sacrifice CARDNAME: Add one mana of any color.`, with no {T}, so even while tapped or summoning sick.
        $untapped = (bool) preg_match('/^Sacrifice CARDNAME: Add /', $line);
        if ($untapped) {
            $line = '{T}, '.$line;
        }
        if (! preg_match('/^\{T\}(, Pay 1 life|, Sacrifice CARDNAME|, Remove an? (?:charge|storage|oil) counter from CARDNAME)?: Add (.+?)\.?(?: CARDNAME deals 1 damage to you\.)?$/', $line, $match)) {
            return false;
        }
        $sacrifice = ($match[1] ?? '') === ', Sacrifice CARDNAME';
        // `{T}, Remove a charge counter from CARDNAME: Add one mana of any color.`: see Game::manaSources().
        $counter = preg_match('/Remove an? (\w+) counter/', $match[1] ?? '', $c) ? $c[1] : null;
        $plain = fn (?array $mana) => $mana !== null && $mana['count'] === 1 && array_diff(array_keys($mana), ['count', 'colors']) === [];
        if ($counter !== null && $result['mana'] !== null && ! $plain($result['mana'])) {
            return false;
        }
        $pain = (($match[1] ?? '') !== '' && ! $sacrifice && $counter === null) || str_ends_with($line, 'deals 1 damage to you.');
        $what = $match[2];
        $ability = null;
        if (preg_match('/^one mana of any colou?r$/i', $what)) {
            $ability = ['count' => 1, 'colors' => ['W', 'U', 'B', 'R', 'G']];
        } elseif (preg_match('/^(two|three|four|five) mana of any one colou?r$/i', $what, $n)) {
            // Gilded Lotus: all of one color; see ManaPayer::plan().
            $ability = ['count' => self::amount($n[1]), 'colors' => ['W', 'U', 'B', 'R', 'G'], 'same' => true];
        } elseif (preg_match('/^(two|three) mana in any combination of (colou?rs|\{[WUBRG]\} and\/or \{[WUBRG]\})$/i', $what, $n)) {
            // `Add two mana in any combination of colors.`, `… of {R} and/or {G}.`: each one of them; see ManaPayer::plan().
            preg_match_all('/\{([WUBRG])\}/', $n[2], $symbols);
            $ability = ['count' => self::amount($n[1]), 'colors' => $symbols[1] !== [] ? array_values(array_unique($symbols[1])) : ['W', 'U', 'B', 'R', 'G']];
        } elseif (preg_match('/^one mana of the chosen color$/i', $what) && str_starts_with((string) $result['chooses'], 'color')) {
            // See Game::manaSources().
            $ability = ['count' => 1, 'colors' => ['W', 'U', 'B', 'R', 'G'], 'chosen' => true];
        } elseif (preg_match('/^(\{[WUBRGC]\})+$/', $what)) {
            preg_match_all('/\{([WUBRGC])\}/', $what, $symbols);
            $ability = count(array_unique($symbols[1])) === 1
                ? ['count' => count($symbols[1]), 'colors' => [$symbols[1][0]]]
                // A bounce land's `{W}{U}`: one of each.
                : ['count' => count($symbols[1]), 'colors' => array_values(array_unique($symbols[1])), 'fixed' => array_map(fn (string $color) => [$color], $symbols[1])];
        } elseif (preg_match('/^\{[WUBRGC]\}(?:,? (?:or )?\{[WUBRGC]\})+$/', $what)) {
            preg_match_all('/\{([WUBRGC])\}/', $what, $symbols);
            $ability = ['count' => 1, 'colors' => array_values(array_unique($symbols[1]))];
        }
        if ($ability === null) {
            return false;
        }
        if ($pain) {
            $ability['pain'] = $ability['colors'];
        }
        if ($counter !== null) {
            // Vivid Crag / Tendo Ice Bridge: `{T}: Add {R}.` as well, so the counter is only spent for the other colors.
            $result['mana'] = $result['mana'] !== null && $ability['count'] === 1 && ! isset($ability['pain'])
                ? $result['mana'] + ['withCounter' => [$counter, $ability['colors']]]
                : $ability + ['counter' => $counter];

            return true;
        }
        if ($sacrifice) {
            // A Treasure: one use.
            if ($result['mana'] !== null) {
                return false;
            }
            $result['mana'] = $ability + ['sacrifice' => true] + ($untapped ? ['noTap' => true] : []);

            return true;
        }

        $existing = $result['mana'];
        if (($existing['tapCreature'] ?? false) && $ability['count'] === 1 && array_diff(array_keys($ability), ['count', 'colors']) === []) {
            // The creature-tapping ability came first.
            $result['mana'] = $ability + ['withCreature' => array_diff_key($existing, ['tapCreature' => true])];

            return true;
        }
        if ($existing !== null && (isset($existing['tapCreature']) || isset($existing['withCreature']))) {
            return false;
        }
        if ($existing !== null && $existing['count'] === 0) {
            // The filter ability came first.
            $ability += array_intersect_key($existing, ['filter' => true, 'filterAs' => true, 'filterPays' => true]);
            $existing = null;
        }
        if ($existing === null) {
            $result['mana'] = $ability;

            return true;
        }
        if (isset($existing['fixed']) || isset($ability['fixed']) || isset($existing['counter'])) {
            return false;
        }
        // Two abilities of one mana each: one source of either, the painless colors first.
        if ($existing['count'] !== 1 || $ability['count'] !== 1) {
            return false;
        }
        $pain = array_values(array_unique([...($existing['pain'] ?? []), ...($ability['pain'] ?? [])]));
        $colors = array_values(array_unique([...$existing['colors'], ...$ability['colors']]));
        // A color one ability makes without pain is never painful.
        $painless = array_values(array_unique([...array_diff($existing['colors'], $existing['pain'] ?? []), ...array_diff($ability['colors'], $ability['pain'] ?? [])]));
        $pain = array_values(array_diff($pain, $painless));
        usort($colors, fn (string $a, string $b) => in_array($a, $pain, true) <=> in_array($b, $pain, true));
        $result['mana'] = ['count' => 1, 'colors' => $colors] + ($pain === [] ? [] : ['pain' => $pain]) + (($existing['filter'] ?? false) ? ['filter' => true] : []);

        return true;
    }

    /** Whether a mana ability (or none) taps for one mana and does nothing else, bar hurting. */
    private static function isPlainMana(?array $mana): bool
    {
        return $mana === null || $mana['count'] === 1 && array_diff(array_keys($mana), ['count', 'colors', 'pain']) === [];
    }

    private static function entersTapped(string $line, array &$result): bool
    {
        if (preg_match('/^CARDNAME enters(?: the battlefield)? tapped\.?$/', $line)) {
            $result['entersTapped'] = true;

            return true;
        }
        // Chancellor of the Tangle; see HandText.
        if (self::asItTransforms($line, $result)) {
            return true;
        }
        if (($opening = self::openingHand($line)) !== null) {
            $result['triggered'][] = $opening;

            return true;
        }
        // Clone: what it enters as is chosen as it enters; see CopyText.
        if (($as = self::othersEnterAs($line)) !== null) {
            $result['keywords'][] = $as;

            return true;
        }
        if (($as = self::entersAsCopy($line)) !== null) {
            $result['entersAs'] = $as;

            return true;
        }
        // `As CARDNAME enters, choose a nonland card name.`: its controller is asked before it does; see WordChoices.
        // `As CARDNAME enters, each opponent reveals their hand. You choose the name of a nonland card revealed this way.`
        if (preg_match('/^As CARDNAME enters, each opponent reveals their hand\. You choose the name of an? (.+? )?card revealed this way\.$/', $line, $match)
            && ($kind = self::searchedKind(($match[1] ?? '').'card')) !== null) {
            $result['chooses'] = "name shown {$kind}";

            return true;
        }
        if (preg_match('/^As CARDNAME enters, look at an opponent\'s hand, then choose ([^.]+)\.$/', $line, $match) && ($chosen = self::chosenAsItEnters($match[1])) !== null) {
            $result['chooses'] = "seen {$chosen}";

            return true;
        }
        if (preg_match('/^As CARDNAME enters(?: the battlefield)?, (look at an opponent\'s hand, then )?(choose .+)\.$/', $line, $match) && ($name = NameText::chosen($match[2])) !== null) {
            $result['chooses'] = 'name '.($match[1] !== '' ? 'seen ' : '').$name['filter'];

            return true;
        }
        // "As CARDNAME enters, choose a creature type." (rule 614.12): chosen as it enters.
        if (preg_match('/^(CARDNAME enters(?: the battlefield)? tapped\. )?(?:[A-Z][\w ]+ — )?As (?:CARDNAME|it) enters(?: the battlefield)?, choose ([^.]+?)\.?$/u', $line, $match) && ($chosen = self::chosenAsItEnters($match[2])) !== null) {
            $result['entersTapped'] = $result['entersTapped'] || $match[1] !== '';
            $result['chooses'] = $chosen;

            return true;
        }
        if (preg_match('/^As CARDNAME enters(?: the battlefield)?, you may pay (\d+) life\. If you don\'t, it enters(?: the battlefield)? tapped\.?$/', $line, $match)) {
            $result['tappedUnless'] = ['life' => (int) $match[1]];

            return true;
        }
        // Ancient Amphitheater: `As CARDNAME enters, you may reveal a Giant card from your hand. If you don't, CARDNAME enters tapped.`
        if (preg_match('/^As CARDNAME enters(?: the battlefield)?, you may reveal an? ([A-Z][a-z]+) card from your hand\. If you don\'t, (?:CARDNAME|it) enters(?: the battlefield)? tapped\.?$/', $line, $match)) {
            $result['tappedUnless'] = ['reveal' => $match[1]];

            return true;
        }
        // Fortified Beachhead: `As CARDNAME enters, you may reveal a Soldier card from your hand. CARDNAME enters tapped unless you revealed a Soldier card this way or you control a Soldier.`
        // Theorist's Sanctum: `As CARDNAME enters, you may behold a Jace. If you don't, CARDNAME enters tapped.`
        if (preg_match('/^As CARDNAME enters, you may reveal an? ([A-Z][a-z]+) card from your hand\. CARDNAME enters tapped unless you revealed an? \1 card this way or you control an? \1\.?$/', $line, $match)
            || preg_match('/^As CARDNAME enters, you may behold an? ([A-Z][a-z]+)\. If you don\'t, CARDNAME enters tapped\.$/', $line, $match)) {
            $result['tappedUnless'] = ['reveal' => $match[1], 'any' => [$match[1]]];

            return true;
        }
        // `As CARDNAME enters, mill four cards.`: done before it is there; see Entering.
        if (self::asItEnters($line, $result)) {
            return true;
        }
        if (preg_match('/^CARDNAME enters(?: the battlefield)? tapped unless a player has (\d+) or less life\.?$/', $line, $match)) {
            $result['tappedUnless'] = ['player_life' => (int) $match[1]];

            return true;
        }
        if (preg_match('/^CARDNAME enters(?: the battlefield)? tapped unless you control (.+?)\.?$/', $line, $match) && ($unless = self::tappedUnless($match[1])) !== null) {
            $result['tappedUnless'] = $unless;

            return true;
        }
        if (preg_match('/^CARDNAME enters(?: the battlefield)? with (\w+) -1\/-1 counters? on it\.?$/', $line, $match) && is_int($n = self::amount($match[1]))) {
            $result['minusCounters'] = $n;

            return true;
        }
        // Vivid lands: `This land enters tapped with two charge counters on it.`
        if (preg_match('/^CARDNAME enters(?: the battlefield)?( tapped)? with (\w+) (oil|charge|time|lore|loyalty|verse|fade|ice|age|quest|study|storage|page|shield|javelin|brick|stun) counters? on it\.?$/', $line, $match) && ($n = self::amount($match[2])) !== null) {
            $result['otherCounters'][$match[3]] = $n;
            $result['entersTapped'] = $result['entersTapped'] || $match[1] !== '';

            return true;
        }
        // Chalice of the Void: `Whenever a player casts a spell with mana value equal to the number of charge counters on CARDNAME, counter that spell.`; see Game::castTriggers().
        if ($line === 'Whenever a player casts a spell with mana value equal to the number of charge counters on CARDNAME, counter that spell.') {
            $result['keywords'][] = 'chalice';

            return true;
        }
        // Raid: `CARDNAME enters with a +1/+1 counter on it if you attacked this turn.`; see Game::resolve().
        if (preg_match('/^Raid — CARDNAME enters(?: the battlefield)? with (an?|\w+) \+1\/\+1 counters? on it if you attacked this turn\.?$/u', $line, $match) && is_int($n = self::amount($match[1]))) {
            $result['keywords'][] = "raid counters {$n}";

            return true;
        }
        // `CARDNAME enters with two +1/+1 counters on it if you control another Elf.`: checked as it enters; see Game::resolve().
        if (preg_match('/^CARDNAME enters(?: the battlefield)? with (an?|\w+)(?: additional)? \+1\/\+1 counters? on it if (.+?)\.?$/u', $line, $match) && is_int($n = self::amount($match[1]))
            && ($if = self::staticCondition($match[2])) !== null && ! in_array($if, ['untapped', 'tapped', 'attacking', 'has_counter'], true)) {
            $result['keywords'][] = "enters counters {$n} if {$if}";

            return true;
        }
        if (preg_match('/^CARDNAME enters(?: the battlefield)? with (\w+) \+1\/\+1 counters? on it\.?$/', $line, $match) && ($n = self::amount($match[1])) !== null) {
            $result['counters'] = $n;

            return true;
        }
        if (self::entersWithCounters($line, $result)) {
            return true;
        }
        // `CARDNAME enters with a +1/+1 counter on it for each other creature you control.`: counted as it enters; see Game::perCount().
        if ($result['counters'] === 0 && preg_match('/^CARDNAME enters(?: the battlefield)? with an? \+1\/\+1 counter on it for each (?:(other creature|creature|artifact|land|enchantment|[A-Z][a-z]+) you control|(creature |artifact |land |instant |sorcery )?(card) in your (graveyard|hand)|(opponent) you have|(creature that died this turn))\.?$/', $line, $match)
            && ($per = ($match[6] ?? '') !== '' ? 'died' : self::per([null, null, $match[1], $match[2] ?? '', $match[3] ?? '', $match[4] ?? '', $match[5] ?? ''])) !== null) {
            $result['counters'] = "per:{$per}";

            return true;
        }
        if (in_array('multikicker', $result['keywords'], true) && preg_match('/^CARDNAME enters(?: the battlefield)? with an? \+1\/\+1 counter on it for each time it was kicked\.?$/', $line)) {
            $result['kickerCounters'] = 1;

            return true;
        }
        if ($result['kicker'] !== null && preg_match('/^If CARDNAME was kicked, it enters(?: the battlefield)? with (\w+) (?:additional )?\+1\/\+1 counters? on it\.?$/', $line, $match) && is_int($n = self::amount($match[1]))) {
            $result['kickerCounters'] = $n;

            return true;
        }

        return false;
    }

    /**
     * `Creatures you control get +1/+1.`, `Other creatures you control get
     * +1/+0 and have haste.`: a static bonus to its controller's creatures.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function anthem(string $line, array &$result): bool
    {
        if (preg_match('/^Creatures enchanted player controls get ([+-]\d+)\/([+-]\d+)\.?$/', $line, $m) && in_array($result['aura']['enchant'] ?? null, ['player', 'opponent'], true)) {
            $result['anthem'][] = ['power' => (int) $m[1], 'toughness' => (int) $m[2], 'keywords' => [], 'other' => false, 'enchantedPlayer' => true];

            return true;
        }
        // `Creatures your opponents control get -1/-1.` (see Game::anthems()).
        if (preg_match('/^Creatures your opponents control get ([+-]\d+)\/([+-]\d+)(?: and have (.+?))?\.?$/', $line, $m) && ($keywords = self::keywordList($m[3] ?? '')) !== null) {
            $result['anthem'][] = ['power' => (int) $m[1], 'toughness' => (int) $m[2], 'keywords' => $keywords, 'other' => false, 'opponents' => true];

            return true;
        }
        // Soulbond (rule 702.95): `As long as CARDNAME is paired with another creature, each of those creatures gets +1/+1 (and has flying).`
        if (preg_match('/^As long as CARDNAME is paired with another creature, (?:each of those creatures|both creatures) (?:gets? \+(\d+)\/\+(\d+)(?: and ha(?:s|ve) (.+?))?|ha(?:s|ve) (.+?))\.?$/', $line, $m)) {
            if (($keywords = self::keywordList(($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? ''))) === null) {
                return false;
            }
            $result['anthem'][] = ['power' => (int) ($m[1] ?? 0), 'toughness' => (int) ($m[2] ?? 0), 'keywords' => $keywords, 'other' => false, 'paired' => true];

            return true;
        }
        // `Each creature you control with a +1/+1 counter on it has trample.`
        // `Each creature you control with a counter on it has trample.`: any kind of counter.
        if (preg_match('/^(?:Each (other )?creature you control with an? (\+1\/\+1 )?counter on it has|(Other )?[Cc]reatures you control with (\+1\/\+1 )?counters on them have) (.+?)\.?$/', $line, $m)) {
            if (($keywords = self::keywordList($m[5])) === null) {
                return false;
            }
            $result['anthem'][] = ['power' => 0, 'toughness' => 0, 'keywords' => $keywords, 'other' => $m[1] !== '' || $m[3] !== '', 'withCounter' => $m[2] !== '' || $m[4] !== '' ? true : 'any'];

            return true;
        }
        // `During your turn, CARDNAME gets +2/+0.` and `As long as …, CARDNAME has flying.`: the same, condition last.
        // `As long as CARDNAME has a +1/+1 counter on it, it has flying.`: the condition about itself as `it …`.
        if (preg_match('/^(?:([A-Z][a-z]+(?: [a-z]+)? — ))?(?:During your turn|As long as (.+?)), ((?:CARDNAME|it) (?:gets|has) .+?)\.$/u', $line, $m)) {
            $condition = (string) preg_replace(['/^CARDNAME is /', '/^CARDNAME has /'], ["it's ", 'it has '], $m[2]);
            $line = $m[1].preg_replace('/^it /', 'CARDNAME ', $m[3]).' as long as '.($m[2] !== '' ? $condition : "it's your turn").'.';
        }
        // `Creatures you control get +1/+0 as long as it's your turn.` and `During your turn, other creatures you control have first strike.`:
        // a condition about the game or the controller, not the creature.
        $line = (string) preg_replace('/^During your turn, ((?:other )?creatures you control (?:get|have) .+?)\.$/', "\$1 as long as it's your turn.", $line);
        if (preg_match('/^(?:[A-Z][a-z]+(?: [a-z]+)? — )?((?:[Oo]ther )?)[Cc]reatures you control (?:get ([+-]\d+)\/([+-]\d+)(?: and have (.+?))?|have (.+?)) as long as (.+?)\.$/u', ucfirst($line), $m)
            && ($keywords = self::keywordList(($m[5] ?? '') !== '' ? $m[5] : ($m[4] ?? ''))) !== null && ($if = self::lastingCondition($m[6])) !== null
            && ! in_array($if, ['untapped', 'tapped', 'attacking', 'has_counter'], true)) {
            $result['anthem'][] = ['power' => (int) $m[2], 'toughness' => (int) $m[3], 'keywords' => $keywords, 'other' => $m[1] !== '', 'if' => $if];

            return true;
        }
        // Metalcraft, Threshold: `CARDNAME gets +2/+2 as long as you control three or more artifacts.`; see Game::conditionMet().
        if (preg_match('/^(?:[A-Z][a-z]+(?: [a-z]+)? — )?CARDNAME gets ([+-]\d+)\/([+-]\d+)(?: and has (.+?))? as long as (.+?)\.$/u', $line, $m)
            && ($keywords = self::keywordList($m[3] ?? '')) !== null && ($if = self::lastingCondition($m[4])) !== null) {
            $result['anthem'][] = ['power' => (int) $m[1], 'toughness' => (int) $m[2], 'keywords' => $keywords, 'other' => false, 'self' => true, 'if' => $if];

            return true;
        }
        // `CARDNAME has protection from the chosen color.`: see ChoiceText.
        if (preg_match('/^CARDNAME has ([^.]+ the chosen [^.]+|protection from each of the exiled card\'s card types)\.$/', $line, $m) && ($keywords = self::keywordList($m[1])) !== null) {
            $result['anthem'][] = ['power' => 0, 'toughness' => 0, 'keywords' => $keywords, 'other' => false, 'self' => true, 'if' => 'always'];

            return true;
        }
        // `CARDNAME is the chosen type in addition to its other types.`: with nothing to wait for.
        if (preg_match('/^CARDNAME has ('.self::RULED.')\.$/', $line, $m) && preg_match('/^(?:'.self::BECOMES.'|'.self::TRIGGERS_AGAIN.'|'.self::NEVER_TRIGGERS.'|'.self::FORBIDS.'|'.self::ENDOWS.'|'.self::VENTURE_ONCE.')/', self::$rules[$m[1]]['keywords'][0] ?? '')) {
            $result['anthem'][] = ['power' => 0, 'toughness' => 0, 'keywords' => [$m[1]], 'other' => false, 'self' => true, 'if' => 'always'];

            return true;
        }
        // `CARDNAME has hexproof as long as it's untapped.`
        if (preg_match('/^(?:[A-Z][a-z]+(?: [a-z]+)? — )?CARDNAME has (.+?) as long as (.+?)\.$/u', $line, $m)
            && ($keywords = self::keywordList($m[1])) !== null && ($if = self::lastingCondition($m[2])) !== null) {
            $result['anthem'][] = ['power' => 0, 'toughness' => 0, 'keywords' => $keywords, 'other' => false, 'self' => true, 'if' => $if];

            return true;
        }
        // `Other green creatures you control get +1/+1.` (the Lieges), `Attacking creatures you control get +1/+0.` (Goblin Oriflamme) and `Equipped creatures you control have vigilance.`; see Game::anthems().
        if (preg_match('/^(Other )?(white|blue|black|red|green|[Aa]ttacking|[Aa]rtifact|[Ee]quipped|[Ee]nchanted) creatures you control (?:get ([+-]\d+)\/([+-]\d+)(?: and have (.+?))?|have (.+?))\.?$/', $line, $m)) {
            $keywords = self::keywordList(($m[6] ?? '') !== '' ? $m[6] : ($m[5] ?? ''));
            if ($keywords === null) {
                return false;
            }
            $which = in_array(strtolower($m[2]), ['attacking', 'artifact', 'equipped', 'enchanted'], true) ? [strtolower($m[2]) => true] : ['color' => ['white' => 'W', 'blue' => 'U', 'black' => 'B', 'red' => 'R', 'green' => 'G'][$m[2]]];
            $result['anthem'][] = ['power' => (int) ($m[3] ?? 0), 'toughness' => (int) ($m[4] ?? 0), 'keywords' => $keywords, 'other' => $m[1] !== ''] + $which;

            return true;
        }
        // `Creature tokens you control get +1/+1.` and `Nontoken creatures you control have vigilance.`; see Game::anthems().
        if (preg_match('/^(Other )?([Cc]reature tokens|[Nn]ontoken creatures) you control (?:get ([+-]\d+)\/([+-]\d+)(?: and have (.+?))?|have (.+?))\.?$/', $line, $m)) {
            $keywords = self::keywordList(($m[6] ?? '') !== '' ? $m[6] : ($m[5] ?? ''));
            if ($keywords === null) {
                return false;
            }
            $result['anthem'][] = ['power' => (int) ($m[3] ?? 0), 'toughness' => (int) ($m[4] ?? 0), 'keywords' => $keywords, 'other' => $m[1] !== '', 'token' => strtolower($m[2]) === 'creature tokens'];

            return true;
        }
        // The Slivers: `All Sliver creatures get +1/+1.` and `All Slivers have haste.`, every player's; see Game::anthems().
        if (preg_match('/^All ([A-Z][a-z]+)(?: creatures)? (?:get ([+-]\d+)\/([+-]\d+)(?: and have (.+?))?|have (.+?))\.?$/', $line, $m)
            && ($type = self::subtypeOf($m[1])) !== null && ($keywords = self::keywordList(($m[5] ?? '') !== '' ? $m[5] : ($m[4] ?? ''))) !== null) {
            $result['anthem'][] = ['power' => (int) ($m[2] ?? 0), 'toughness' => (int) ($m[3] ?? 0), 'keywords' => $keywords, 'other' => false, 'subtype' => $type, 'everyone' => true];

            return true;
        }
        // `Each other creature you control that's a Wizard gets +1/+1.`: read as `Other Wizard creatures you control get +1/+1.`
        if (preg_match("/^Each (other )?creature you control that's an? ([A-Z][a-z]+) (gets|has) (.+)$/", $line, $m)) {
            $line = ($m[1] !== '' ? 'Other ' : '')."{$m[2]} creatures you control ".($m[3] === 'gets' ? 'get' : 'have')." {$m[4]}";
        }
        // `During your turn, Mounts you control have hexproof.`, `Goblins you control get +1/+0 as long as …`: a condition about the game or the controller.
        if (preg_match('/^(?:During your turn, )?((?:[Oo]ther )?[A-Z][a-z]+ you control (?:get|have) .+?)(?: as long as (.+?))?\.$/', $line, $m)
            && (isset($m[2]) xor str_starts_with($line, 'During')) && ($if = isset($m[2]) ? self::lastingCondition($m[2]) : 'your_turn') !== null && ! in_array($if, ['untapped', 'tapped', 'attacking', 'has_counter'], true)) {
            $before = count($result['anthem']);
            if (self::anthem(ucfirst($m[1]).'.', $result) && count($result['anthem']) === $before + 1) {
                $result['anthem'][$before]['if'] = $if;

                return true;
            }

            return false;
        }
        // A lord: `Other Kithkin you control get +1/+1.`, `Elf creatures you control get +1/+1 and have trample.`
        if (preg_match('/^(Other )?([A-Z][a-z]+(?:-[a-z]+)?)(?: creatures)? you control (?:get ([+-]\d+)\/([+-]\d+)(?: and have (.+?))?|have (.+?))\.?$/', $line, $m)
            && ($type = self::subtypeOf($m[2])) !== null) {
            $keywords = self::keywordList(($m[6] ?? '') !== '' ? $m[6] : ($m[5] ?? ''));
            if ($keywords === null) {
                return false;
            }
            $result['anthem'][] = ['power' => (int) ($m[3] ?? 0), 'toughness' => (int) ($m[4] ?? 0), 'keywords' => $keywords, 'other' => $m[1] !== '', 'subtype' => $type];

            return true;
        }
        // `Other creatures you control with flying get +1/+1.`
        if (preg_match('/^(Other )?[Cc]reatures you control with (flying|haste|trample|vigilance|deathtouch|lifelink) get ([+-]\d+)\/([+-]\d+)\.?$/', $line, $m)) {
            $result['anthem'][] = ['power' => (int) $m[3], 'toughness' => (int) $m[4], 'keywords' => [], 'other' => $m[1] !== '', 'withKeyword' => $m[2]];

            return true;
        }
        if (preg_match('/^(Other )?[Cc]reatures you control get ([+-]\d+)\/([+-]\d+)(?: and have (.+?))?\.?$/', $line, $m)) {
            [$power, $toughness, $keywords] = [(int) $m[2], (int) $m[3], self::keywordList($m[4] ?? '')];
        } elseif (preg_match('/^(Other )?[Cc]reatures you control have (.+?)\.?$/', $line, $m)) {
            [$power, $toughness, $keywords] = [0, 0, self::keywordList($m[2])];
        } else {
            return self::describedBonus($line, $result);
        }
        if ($keywords === null) {
            return false;
        }
        $result['anthem'][] = ['power' => $power, 'toughness' => $toughness, 'keywords' => $keywords, 'other' => $m[1] !== ''];

        return true;
    }

    /**
     * A condition of a static ability, as Game::conditionMet() reads it:
     * `you control three or more artifacts`, `seven or more cards are in
     * your graveyard`, `you have 25 or more life`, `it's your turn`.
     *
     * @param string $text
     *
     * @return ?string
     */
    private static function staticCondition(string $text): ?string
    {
        // What `Otherwise` waits for; see OtherwiseText.
        if (str_starts_with($text, 'untrue: ')) {
            return ($if = self::staticCondition(substr($text, 8))) === null || array_intersect(preg_split('/ (?:AND|OR) /', $if), self::ABOUT_IT) !== [] ? null : "ELSE {$if}";
        }
        if (preg_match('/^(that|prior) one is (\{.+\})$/', $text, $m)) {
            return "{$m[1]} {$m[2]}";
        }
        // `If that creature's power is 2 or less or if you control another Lizard, …`
        if (preg_match('/^((?:(?! or if ).)+) or if ((?:(?! or if ).)+)$/', $text, $m)) {
            [$one, $other] = [self::staticCondition($m[1]), self::staticCondition($m[2])];

            return $one === null || $other === null || str_contains("{$one} {$other}", ' AND ') ? null : "{$one} OR {$other}";
        }

        return match (true) {
            (bool) preg_match('/^you control (\w+) or more (artifacts|lands|enchantments)$/', $text, $m) && is_int($n = self::amount($m[1])) => rtrim($m[2], 's')."s {$n}",
            (bool) preg_match('/^you control an? (artifact|enchantment)$/', $text, $m) => "{$m[1]}s 1",
            (bool) preg_match('/^(?:(\w+) or more cards are in your graveyard|there are (\w+) or more cards in your graveyard)$/', $text, $m) && is_int($n = self::amount($m[1] !== '' ? $m[1] : $m[2])) => "graveyard {$n}",
            // `as long as you control two or more (other) Gates`, `if you control no Goblins`; a longer description too, see DescribedText.
            (bool) preg_match('/^you control (\w+) or more (other )?([A-Z][a-z]+)$/', $text, $m) && is_int($n = self::amount($m[1])) && ($type = self::subtypeOf($m[3])) !== null => ($m[2] === '' ? 'controls ' : 'controls_others ').'{'.self::typeSelector($type)."}_{$n}",
            (bool) preg_match('/^you control no (other )?([A-Z][a-z]+)$/', $text, $m) && ($type = self::subtypeOf($m[2])) !== null => ($m[1] === '' ? 'no_controls ' : 'no_controls_other ').'{'.self::typeSelector($type).'}',
            $text === "it's untapped" => 'untapped',
            $text === "it's tapped" => 'tapped',
            (bool) preg_match('/^you have (\w+) or more life$/', $text, $m) && is_int($n = self::amount($m[1])) => "life {$n}",
            $text === "it's your turn" => 'your_turn',
            $text === "it's night" => 'night',
            $text === "it's day" => 'day',
            $text === "it's attacking" => 'attacking',
            // Kird Ape: `as long as you control a Forest`.
            (bool) preg_match('/^you control an? ([A-Z][a-z]+)$/', $text, $m) => "controls {$m[1]}",
            // `as long as you control another Elf`: not counting itself.
            (bool) preg_match('/^you control another ([A-Z][a-z]+|creature|artifact|enchantment)$/', $text, $m) && ($type = ucfirst($m[1])) !== '' => 'controls_other '.(self::subtypeOf($type) ?? $type),
            $text === "it's not your turn" => 'not_your_turn',
            (bool) preg_match('/^you have (\w+) or fewer cards in hand$/', $text, $m) && is_int($n = self::amount($m[1])) => "hand_le {$n}",
            (bool) preg_match('/^there are (\w+) or more card types among cards in your graveyard$/', $text, $m) && is_int($n = self::amount($m[1])) => "delirium {$n}",
            // Descend 4: `as long as there are four or more permanent cards in your graveyard`.
            (bool) preg_match('/^there are (\w+) or more (permanent|creature|land|artifact|enchantment) cards in your graveyard$/', $text, $m) && is_int($n = self::amount($m[1])) => "gy_{$m[2]} {$n}",
            (bool) preg_match('/^you control (\w+) or more creatures$/', $text, $m) && is_int($n = self::amount($m[1])) => "creatures {$n}",
            (bool) preg_match('/^you have (\w+) or more cards in your graveyard$/', $text, $m) && is_int($n = self::amount($m[1])) => "graveyard {$n}",
            (bool) preg_match('/^you have (\w+) or more cards in hand$/', $text, $m) && is_int($n = self::amount($m[1])) => "hand_ge {$n}",
            $text === 'you have no cards in hand' => 'hand_le 0',
            (bool) preg_match('/^an opponent has (\w+) or less life$/', $text, $m) && is_int($n = self::amount($m[1])) => "opp_life_le {$n}",
            // `as long as an opponent has seven or more cards in their graveyard`.
            (bool) preg_match('/^(?:an opponent|defending player) has (\w+) or more cards in their graveyard$/', $text, $m) && is_int($n = self::amount($m[1])) => "opp_graveyard {$n}",
            $text === 'you gained life this turn' => 'gained 1',
            $text === 'you attacked this turn' => 'attacked',
            $text === "you've committed a crime this turn" => 'crime',
            $text === 'a creature died this turn' => 'died 1',
            $text === 'an opponent lost life this turn' => 'opponent_lost',
            $text === 'it has a +1/+1 counter on it' => 'has_counter',
            // `As long as CARDNAME is equipped, it has first strike.`: an Aura or Equipment attached to it.
            $text === "it's enchanted" => 'enchanted',
            $text === "it's equipped" => 'equipped',
            $text === 'you control no other creatures' => 'alone',
            // `as long as you have 5 or less life`, `… you've cast two or more spells this turn`, `… you have more life than each opponent`.
            (bool) preg_match('/^you have (\w+) or less life$/', $text, $m) && is_int($n = self::amount($m[1])) => "life_le {$n}",
            (bool) preg_match('/^you(?:\'ve)? cast (\w+) or more spells this turn$/', $text, $m) && is_int($n = self::amount($m[1])) => "spells_cast {$n}",
            $text === 'two or more nonland permanents entered the battlefield under your control this turn' => 'celebration',
            $text === 'you have more life than each opponent' => 'life_lead',
            $text === 'an opponent has more life than you' => 'life_behind',
            // `as long as an opponent controls more creatures than you`: see Game::conditionMet().
            $text === 'an opponent controls more creatures than you' => 'creatures_behind',
            $text === 'an opponent controls more lands than you' => 'lands_behind',
            (bool) preg_match('/^you control no other (artifacts|enchantments)$/', $text, $m) => 'no_other '.ucfirst(rtrim($m[1], 's')),
            default => self::describedCondition($text),
        };
    }

    /**
     * A creature type as a lord names it, singular: `Elves` is `Elf`,
     * `Kithkin` stays. Null for words that are not a creature type.
     *
     * @param string $word
     *
     * @return string|null
     */
    /**
     * The count a `for each …` or `where X is the number of …` tail names, for Game::perCount().
     *
     * @param array $m Groups 2 (permanents you control), 3 and 4 (a card type and `card`), 5 (hand or graveyard) and 6 (opponents).
     *
     * @return string|null
     */
    private static function per(array $m): ?string
    {
        $kind = rtrim(strtolower($m[2] ?? ''), 's') === 'other creature' ? 'other creature' : rtrim($m[2] ?? '', 's');

        return match (true) {
            ($m[6] ?? '') !== '' => 'opponents',
            // `each opponent loses 1 life for each attacking creature`: counted as it resolves.
            ($m[7] ?? '') !== '' => 'attacking',
            ($m[5] ?? '') === 'hand' => ($m[3] ?? '') === '' ? 'hand' : null,
            ($m[5] ?? '') === 'graveyard' && ctype_upper(($m[3] ?? '')[0] ?? 'a') => ($type = self::subtypeOf(trim($m[3]))) === null ? null : 'gy:{'.self::typeSelector($type).'}',
            ($m[5] ?? '') === 'graveyard' => 'gy:'.(trim($m[3] ?? '') === '' ? 'card' : trim($m[3])),
            in_array(strtolower($kind), ['other creature', 'creature', 'artifact', 'land', 'enchantment'], true) => 'yours:'.strtolower($kind),
            // `for each other Elf you control`: see Game::countYours().
            (bool) preg_match('/^other ([A-Z][a-z]+)$/', $m[2] ?? '', $other) && ($type = self::subtypeOf($other[1])) !== null => 'yours:other sub:'.$type,
            $kind !== '' && ($type = self::subtypeOf($m[2])) !== null => 'yours:sub:'.$type,
            default => null,
        };
    }

    /**
     * `Equipped (Enchanted) creature gets +1/+1 for each artifact you control.`: the bonus for each, and what to count.
     *
     * @param string $line
     * @param string $word `Enchanted` or `Equipped`.
     *
     * @return array{perPower: int, perToughness: int, per: string}|null
     */
    private static function attachedPer(string $line, string $word): ?array
    {
        // `… for each creature card in your graveyard.` and `… for each card in your hand.` count the same way.
        // `Enchanted creature gets +1/+1 for each Aura attached to it.`: counted on the creature; see Game::perCount().
        if (preg_match('/^'.$word.' creature gets \+(\d+)\/\+(\d+) for each (Aura|Equipment|Aura and Equipment) attached to it\.?$/', $line, $m)) {
            return ['perPower' => (int) $m[1], 'perToughness' => (int) $m[2], 'per' => 'attached:'.str_replace(' and ', '|', $m[3])];
        }
        if (! preg_match('/^'.$word.' creature gets \+(\d+)\/\+(\d+) for each (?:(other creature|creature|artifact|land|enchantment|[A-Z][a-z]+) you control|(creature |artifact |land |instant |sorcery )?card in your (graveyard|hand))\.?$/', $line, $m)) {
            return null;
        }
        $per = self::per([null, null, $m[3], $m[4] ?? '', 'card', $m[5] ?? '']);

        return $per === null ? null : ['perPower' => (int) $m[1], 'perToughness' => (int) $m[2], 'per' => $per];
    }

    /**
     * What a creature or other subtype selects; see {@see Selector}.
     *
     * @param string $subtype
     *
     * @return string
     */
    private static function typeSelector(string $subtype): string
    {
        return "sub:{$subtype}".(in_array($subtype, ObjectText::NONCREATURE_SUBTYPES, true) ? '' : '|changeling');
    }

    /**
     * An effect on a card of a type (`Return target Elf card from your graveyard
     * to the battlefield`) or on every permanent of one (`Destroy all Walls`,
     * `CARDNAME deals 2 damage to each Goblin`, `Untap all Merfolk you control`):
     * read as the same about creatures, then narrowed to the type.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function typedEffect(string $sentence): ?array
    {
        if (substr_count($sentence, 'arget ') === 1 && preg_match('/\b[Tt]arget ([A-Z][a-z]+) (cards?)\b/', $sentence, $m) && ($type = self::subtypeOf($m[1])) !== null) {
            $effect = self::effect(str_replace(" {$m[1]} {$m[2]}", " creature {$m[2]}", $sentence));
            $where = ['creature_card_yours' => 'graveyard&owned', 'creature_card_yours_other' => 'graveyard&owned&other', 'creature_card_graveyard' => 'graveyard', 'creature_card_graveyard_opponent' => 'graveyard&not:owned'];
            $kind = ltrim($effect['target'] ?? '', '?');

            return isset($where[$kind]) ? ['target' => (str_starts_with($effect['target'], '?') ? '?' : '')."{$where[$kind]}&".Selector::ofCard(self::typeSelector($type))] + $effect : null;
        }
        // An edict: `Each opponent sacrifices a Goblin of their choice.`
        if (preg_match('/^(.+ sacrifices (?:an?|one|two|three)) ([A-Z][a-z]+)( of their choice)?$/', $sentence, $m) && ($type = self::subtypeOf($m[2])) !== null) {
            $effect = self::effect("{$m[1]} creature".(str_ends_with($m[1], ' two') || str_ends_with($m[1], ' three') ? 's' : '').($m[3] ?? ''));

            return ($effect['type'] ?? null) === 'edict' && ($effect['kind'] ?? null) === 'creature' ? ['kind' => self::typeSelector($type)] + $effect : null;
        }
        if (! preg_match('/^(.*\b)?([Aa]ll|[Ee]ach) (other )?([A-Z][a-z]+)\b(?! cards?\b| spells?\b| player\b| creatures?\b)(.*)$/', $sentence, $m) || ($type = self::subtypeOf($m[4])) === null || str_contains($m[1].$m[5], 'creature')) {
            return null;
        }
        $effect = self::effect("{$m[1]}{$m[2]} {$m[3]}creature".(strtolower($m[2]) === 'all' ? 's' : '').$m[5]);
        $group = $effect['all'] ?? $effect['each'] ?? null;
        if (! in_array($effect['type'] ?? null, ['destroy', 'exile', 'bounce', 'tap', 'untap', 'damage', 'counters', 'pump', 'control'], true) || isset($effect['subtype']) || isset($effect['withKeyword']) || isset($effect['withCounter'])
            || ! in_array($group, ['all', 'yours', 'opponents', 'theirs', 'creature', 'creature_other', 'creature_opponents', 'all creatures', 'all other creatures', "all creatures you don't control", 'all creatures your opponents control'], true)) {
            return null;
        }
        $terms = [self::typeSelector($type)];
        if ($m[3] !== '') {
            $terms[] = 'other';
        }
        if ($group === 'yours' || in_array($group, ['opponents', 'theirs', 'creature_opponents', "all creatures you don't control", 'all creatures your opponents control'], true)) {
            $terms[] = $group === 'yours' ? 'you' : 'opp';
        }

        return ['all' => implode('&', $terms)] + array_diff_key($effect, ['each' => 0, 'other' => 0]);
    }

    private static function subtypeOf(string $word): ?string
    {
        if (in_array($word, ['Other', 'Source', 'Sources', 'Instant', 'Sorcery', 'Planeswalker', 'Planeswalkers', 'Battle', 'Battles', 'Permanent', 'Historic', 'Basic', 'Nonbasic', 'Creatures', 'Artifact', 'Artifacts', 'Enchantment', 'Legendary', 'Token', 'Tokens', 'Nontoken', 'Attacking', 'Blocking', 'Tapped', 'Untapped', 'White', 'Blue', 'Black', 'Red', 'Green', 'Colorless', 'Multicolored', 'Monocolored', 'Snow', 'Land', 'Lands', 'Permanents', 'Equipped', 'Enchanted', 'Modified', 'Commander', 'Commanders', 'Outlaw', 'Outlaws', 'Nonlegendary', 'Face-down', 'Face-up'], true)) {
            return null;
        }

        return $word === 'Those' ? null : ObjectText::singular($word) ?? $word;
    }

    /** `Spirit sacrificed this way`, said of several. */
    private static function manyOf(string $one): string
    {
        return (string) preg_replace('/^((?:\w+ )*?\w+)(?= \w+ this way$)/', '$1s', $one);
    }

    /**
     * `As an additional cost to cast this spell, sacrifice a creature.`,
     * `… discard a card.` or `… exile a creature card from your graveyard.`
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function additionalCost(string $line, array &$result): bool
    {
        // `As an additional cost to cast CARDNAME, sacrifice a Goblin.`: any type; see Game::payAdditionalCost().
        if (preg_match('/^As an additional cost to cast CARDNAME, sacrifice an? ([A-Z][a-z]+)(?: or pay ((?:\{[^}]+\})+))?\.?$/', $line, $m) && ($type = self::subtypeOf($m[1])) !== null) {
            if (isset($m[2])) {
                $result['keywords'][] = "or pay {$m[2]}";
            }
            $result['additionalCost'] = self::typeSelector($type);

            return true;
        }
        // Collect evidence (rule 701.59): `As an additional cost to cast CARDNAME, you may collect evidence 6.`; reads as kicked (see Game::evidence()).
        if (preg_match('/^As an additional cost to cast CARDNAME, you may collect evidence (\d+)\.$/', $line, $m)) {
            $result['altCosts']['evidence'] = $m[1];

            return true;
        }
        // Dragons of Tarkir: `As an additional cost to cast CARDNAME, you may reveal a Dragon card from your hand.`; revealed whenever one can be (see Game::cast()).
        if (preg_match('/^As an additional cost to cast CARDNAME, you may reveal an? ([A-Z][a-z]+) card from your hand\.$/', $line, $m)) {
            $result['keywords'][] = "reveal {$m[1]}";

            return true;
        }
        // Behold (Tarkir: Dragonstorm): `As an additional cost to cast CARDNAME, you may behold a Dragon.`, a Dragon card in your hand or a Dragon you control; reads as the reveal above.
        if (preg_match('/^As an additional cost to cast CARDNAME, you may behold an? ([A-Z][a-z]+)\.$/', $line, $m)) {
            array_push($result['keywords'], "reveal {$m[1]}", 'reveal or control');

            return true;
        }
        // `As an additional cost to cast CARDNAME, behold a Dragon or pay {2}.`; see Game::orPay().
        if (preg_match('/^As an additional cost to cast CARDNAME, behold an? ([A-Z][a-z]+) or pay ((?:\{[^}]+\})+)\.$/', $line, $m)) {
            array_push($result['keywords'], "reveal or pay {$m[1]}", "or pay {$m[2]}", 'reveal or control');

            return true;
        }
        // Lorwyn: `As an additional cost to cast CARDNAME, reveal an Elemental card from your hand or pay {3}.`; see Game::orPay().
        if (preg_match('/^As an additional cost to cast CARDNAME, reveal an? ([A-Z][a-z]+) card from your hand or pay ((?:\{[^}]+\})+)\.$/', $line, $m)) {
            array_push($result['keywords'], "reveal or pay {$m[1]}", "or pay {$m[2]}");

            return true;
        }
        if (! preg_match('/^As an additional cost to cast CARDNAME, (sacrifice a creature|sacrifice an artifact or creature|sacrifice an artifact|sacrifice a land|discard a card|exile a creature card from your graveyard|exile a card from your graveyard)(?: or pay ((?:\{[^}]+\})+))?\.?$/', $line, $m)) {
            return self::optionalCost($line, $result) || preg_match('/^As an additional cost to cast CARDNAME, ([^.]+)\.$/', $line, $m) && self::additionalItems($m[1], $result);
        }
        if (isset($m[2])) {
            $result['keywords'][] = "or pay {$m[2]}";
        }
        $result['additionalCost'] = match ($m[1]) {
            'sacrifice a creature' => 'sacrifice_creature',
            'sacrifice an artifact or creature' => 'sacrifice_artifact_or_creature',
            'sacrifice an artifact' => 'sacrifice_artifact',
            'sacrifice a land' => 'sacrifice_land',
            'exile a creature card from your graveyard' => 'exile_creature_card',
            'exile a card from your graveyard' => 'exile_card',
            default => 'discard',
        };

        return true;
    }

    /**
     * What a land needs you to control to enter untapped: `two or more other
     * lands`, `two or fewer other lands`, `a Forest or an Island`, `a basic
     * land`, `a planeswalker`, `a Mount or Vehicle` …
     *
     * @param string $text
     *
     * @return array{lands_min?: int, lands_max?: int, any?: string[]}|null
     */
    private static function tappedUnless(string $text): ?array
    {
        if (preg_match('/^(\w+) or (more|fewer) other lands$/', $text, $match) && is_int($n = self::amount($match[1]))) {
            return [$match[2] === 'more' ? 'lands_min' : 'lands_max' => $n];
        }
        // The Battlebond lands: `… unless you control two or more basic lands.`
        if (preg_match('/^(\w+) or more basic lands$/', $text, $match) && is_int($n = self::amount($match[1]))) {
            return ['basics_min' => $n];
        }
        $any = [];
        foreach (preg_split('/,? or |, /', $text) as $noun) {
            $noun = preg_replace('/^an? /', '', trim($noun));
            if (! preg_match('/^(basic land|legendary creature|[A-Za-z]+)$/', $noun)) {
                return null;
            }
            $any[] = $noun;
        }

        return $any === [] ? null : ['any' => $any];
    }

    /**
     * `can't attack or block, and its activated abilities can't be
     * activated` and the like, as {@see CardDefinition::RESTRICTIONS}.
     *
     * @param string $text
     *
     * @return string[]|null
     */
    private static function restrictions(string $text): ?array
    {
        $text = $whole = rtrim(trim($text), '.');
        $found = [];
        if (preg_match('/^(.*?),? and its activated abilities can\'t be activated( unless they\'re mana abilities)?$/', $text, $match)) {
            $found[] = isset($match[2]) ? "nonmana abilities can't be activated" : "abilities can't be activated";
            $text = $match[1];
        }
        if (preg_match('/^(.*?),? and (can\'t be blocked by creatures with power \d+ or (?:greater|less)|can block only creatures with flying)$/', $text, $match)) {
            $text = $match[1];
            $found = [...$found, ...(self::restrictions($match[2]) ?? [null])];
        }
        // `can't attack unless you control another creature`, `can't block unless you control a Dragon`: read by Game::attackAllowedByLands() and canBlock().
        if (preg_match('/^can\'t (attack|block|attack or block) unless you control (another|an?) (artifact|creature|enchantment|[A-Z][a-z]+)$/', $text, $match)
            && (in_array($match[3], ['artifact', 'creature', 'enchantment'], true) || self::subtypeOf($match[3]) !== null)) {
            $kind = in_array($match[3], ['artifact', 'creature', 'enchantment'], true) ? ucfirst($match[3]) : self::subtypeOf($match[3]);
            $needs = ($match[2] === 'another' ? 'another ' : '').$kind;

            return [...$found, ...array_map(fn (string $what) => "can't {$what} unless you control {$needs}", $match[1] === 'attack or block' ? ['attack', 'block'] : [$match[1]])];
        }
        // `can't be blocked as long as defending player controls an artifact`; a basic land type is landwalk (rule 702.14). Read by Game::canBlock().
        if (preg_match('/^can\'t be blocked as long as defending player controls (?:an? )?(artifact|enchantment|Plains|Island|Swamp|Mountain|Forest|(white|blue|black|red|green) permanent)$/', $text, $match)) {
            return [...$found, match (true) {
                in_array($match[1], ['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'], true) => strtolower($match[1]).'walk',
                default => "unblockable if defender controls {$match[1]}",
            }];
        }
        if (preg_match('/^assigns? combat damage as though unblocked$/', $text)) {
            return [...$found, 'assigns as unblocked'];
        }
        if ($text === 'assigns combat damage as though its power were positive') {
            return [...$found, 'assigns below'];
        }
        // `can attack as though it didn't have defender`, `assigns combat damage equal to its toughness rather than its power`; see Combat.
        if (preg_match("/^(?:(can attack as though (?:it|they) didn't have defender)|assigns? combat damage equal to (?:its|their) toughness rather than (?:its|their) power)$/", $text, $match)) {
            return [...$found, isset($match[1]) ? 'attacks with defender' : 'assigns toughness'];
        }
        // `can block creatures with shadow as though they didn't have shadow`, `can block Dragons as though it had reach`; read by Game::canBlock().
        if (preg_match('/^can block (?:creatures with (?<what>shadow|landwalk)(?: abilities)? as though they didn\'t have (?:shadow|those abilities)|(?<which>.+) as though it had reach|as though (?:it|they) were (?<un>untapped))$/', $text, $match)) {
            $which = ($match['which'] ?? '') === '' ? null : self::whichPermanents($match['which']);

            return ($match['which'] ?? '') !== '' && $which === null ? null : [...$found, match (true) {
                $which !== null => "reaches {{$which}}",
                isset($match['un']) => 'blocks tapped',
                default => "blocks {$match['what']}",
            }];
        }
        // The Mare cycle: `can't be blocked by black creatures`; read by Game::canBlock().
        if (preg_match('/^can\'t be blocked by (white|blue|black|red|green|artifact) creatures$/', $text, $match)) {
            return [...$found, "can't be blocked by {$match[1]} creatures"];
        }
        // Treetop Rangers: `can't be blocked except by creatures with flying`; `… by creatures with flying` without "except". Read by Game::canBlock().
        if (preg_match('/^can\'t be blocked (except )?by creatures with (flying|reach|defender|flying or reach|horsemanship)$/', $text, $match)) {
            return [...$found, ($match[1] !== '' ? 'blockable only by kw:' : "can't be blocked by kw:").str_replace(' or ', '|', $match[2])];
        }
        // `can't block or be blocked by non-Spirit creatures`.
        if (preg_match('/^can\'t block or be blocked by non-([A-Z][a-z]+) creatures$/', $text, $match)) {
            return [...$found, "blockable only by sub:{$match[1]}", "can block only sub:{$match[1]}"];
        }
        // `can't be blocked except by Walls`.
        if (preg_match('/^can\'t be blocked except by ([A-Z][a-z]+s)$/', $text, $match) && ($type = self::subtypeOf($match[1])) !== null) {
            return [...$found, "blockable only by sub:{$type}"];
        }
        // Juggernaut: `can't be blocked by Walls`.
        if (preg_match('/^can\'t be blocked by ([A-Z][a-z]+s)$/', $text, $match) && ($type = self::subtypeOf($match[1])) !== null) {
            return [...$found, "can't be blocked by sub:{$type}"];
        }
        if (preg_match('/^can\'t be blocked by creatures with power (\d+) or (greater|less)$/', $text, $match)) {
            // Read by Game::canBlock().
            return [...$found, "can't be blocked by power {$match[1]} or {$match[2]}"];
        }
        if (preg_match('/^can\'t block creatures with power (\d+) or (greater|less)$/', $text, $match)) {
            // Read by Game::canBlock().
            return [...$found, "can't block power {$match[1]} or {$match[2]}"];
        }
        $found = [...$found, ...match ($text) {
            'can block only creatures with flying' => ['can block only creatures with flying'],
            // Read by Game::crew().
            'crews Vehicles as though its power were 2 greater' => ['crews with 2 more power'],
            'saddles Mounts and crews Vehicles using its toughness rather than its power' => ['crews with its toughness', 'saddles with its toughness'],
            'crews Vehicles using its toughness rather than its power' => ['crews with its toughness'],
            'saddles Mounts and crews Vehicles as though its power were 2 greater' => ['crews with 2 more power', 'saddles with 2 more power'],
            "can't attack" => ["can't attack"],
            "can't block" => ["can't block"],
            "can't attack or block" => ["can't attack", "can't block"],
            // Read by Game::crew().
            "can't attack, block, or crew Vehicles" => ["can't attack", "can't block", "can't crew"],
            // Read by Transforming::canTransform().
            "can't transform" => ["can't transform"],
            "can't attack, block, or transform" => ["can't attack", "can't block", "can't transform"],
            "doesn't untap during its controller's untap step", "doesn't untap during your untap step",
            "don't untap during their controllers' untap steps", "don't untap during their controller's untap step" => ["doesn't untap"],
            "can't be blocked" => ["can't be blocked"],
            "can't be blocked by more than one creature" => ["can't be blocked by more than one creature"],
            // Read by Game::minBlockers().
            "can't be blocked except by two or more creatures" => ['menace'],
            "can't be blocked except by three or more creatures" => ["can't be blocked except by 3 or more creatures"],
            "can't be blocked except by four or more creatures" => ["can't be blocked except by 4 or more creatures"],
            "attacks each combat if able" => ["attacks each combat if able"],
            // Read by Game::declareBlockers().
            'must be blocked if able' => ['must be blocked if able'],
            'can block an additional creature each combat' => ['can block an additional creature each combat'],
            // Read by Game::attackCandidates().
            "can't attack unless defending player controls an Island" => ["can't attack unless defending player controls an Island"],
            "can't attack unless defending player controls a Swamp" => ["can't attack unless defending player controls a Swamp"],
            "can't attack unless defending player controls a Mountain" => ["can't attack unless defending player controls a Mountain"],
            "can't attack unless defending player controls a Forest" => ["can't attack unless defending player controls a Forest"],
            "can't attack unless defending player controls a Plains" => ["can't attack unless defending player controls a Plains"],
            "can't be countered" => ["can't be countered"],
            // Read by Game::regenerate().
            "can't be regenerated" => ["can't be regenerated"],
            // Asked as a cost is paid; see CostText::castingCost().
            "can't be beamed up" => ["can't be beamed up"],
            "doesn't untap during its controller's untap step and can't be beamed up" => ["doesn't untap", "can't be beamed up"],
            '' => [],
            default => [null],
        }];

        return in_array(null, $found, true) || $found === [] ? self::combatRule($whole) : $found;
    }

    /**
     * `CARDNAME can't block.` and the like, as keywords.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function restriction(string $line, array &$result): bool
    {
        // The Theros gods: `As long as your devotion to white is less than five, CARDNAME isn't a creature.`; see Game::isCreature().
        if (preg_match("/^As long as your devotion to (white|blue|black|red|green)(?: and (white|blue|black|red|green))? is less than (\\w+), CARDNAME isn't a creature\\.$/", $line, $m) && is_int($n = self::amount($m[3]))) {
            $colors = implode('', array_map(fn (string $color) => self::COLOR_WORDS[$color], array_filter([$m[1], $m[2] ?? ''])));
            $result['keywords'][] = "devotion {$colors} {$n}";

            return true;
        }
        // Lure: every creature able to block it must (see Game::declareBlockers()).
        if (preg_match('/^All creatures able to block CARDNAME do so\.?$/', $line)) {
            $result['keywords'] = array_values(array_unique([...$result['keywords'], 'all creatures able to block it do so']));

            return true;
        }
        if (! preg_match('/^CARDNAME (.+)$/', $line, $match) || ($found = self::restrictions($match[1])) === null) {
            return false;
        }
        $result['keywords'] = array_values(array_unique([...$result['keywords'], ...$found]));

        return true;
    }

    /**
     * A combined Enchant line such as `creature or land`, `red or green creature`
     * or `artifact, creature, or planeswalker you control`, as `any:a|b@you`
     * (see Game::matchesKind()). A single subtype such as `Forest` is `sub_Forest`.
     */
    private static function enchantKind(string $text): ?string
    {
        if (preg_match('/^[A-Z][a-z]+$/', $text)) {
            return 'sub_'.$text;
        }
        $who = '';
        if (preg_match('/^(.+) (you control|an opponent controls|you don\'t control)$/', $text, $m)) {
            [$text, $who] = [$m[1], $m[2] === 'you control' ? '@you' : '@opp'];
        }
        // `Enchant creature with another Aura attached to it`: as any other description.
        if (str_ends_with($text, ' attached to it')) {
            $read = ObjectText::read($text);

            return $read === null || $read['rest'] !== '' || $who !== '' ? null : $read['selector'];
        }
        $parts = preg_split('/,? or (?!less|greater)|, /', $text);
        $noun = null;
        $atoms = [];
        foreach (array_reverse($parts) as $part) {
            $atom = self::enchantAtom($part);
            // `red or green creature`: a bare color borrows the noun after it.
            if ($atom === null && $noun !== null && isset(self::COLOR_WORDS[$part])) {
                $atom = $noun === 'creature' ? 'creature_color_'.self::COLOR_WORDS[$part] : null;
            }
            if ($atom === null) {
                return null;
            }
            $noun ??= preg_match('/(creature|land|permanent)$/', $part, $n) ? $n[1] : null;
            $atoms[] = $atom;
        }

        return 'any:'.implode('|', array_reverse($atoms)).$who;
    }

    private const array COLOR_WORDS = ['white' => 'W', 'blue' => 'U', 'black' => 'B', 'red' => 'R', 'green' => 'G'];

    /** One kind inside a combined Enchant line, or null when it isn't understood. */
    private static function enchantAtom(string $part): ?string
    {
        $simple = ['creature', 'land', 'artifact', 'enchantment', 'planeswalker', 'permanent', 'battle', 'artifact creature', 'nonbasic land',
            'basic land' => 'basic_land', 'snow land' => 'snow_land', 'legendary creature' => 'legendary_creature', 'modified creature' => 'modified_creature',
            'non-Aura enchantment' => 'nonaura_enchantment', 'nonland permanent' => 'nonland_permanent', 'tapped creature' => 'tapped_creature', 'untapped creature' => 'untapped_creature'];
        foreach ($simple as $key => $value) {
            if ($part === (is_int($key) ? $value : $key)) {
                return str_replace(' ', '_', $value);
            }
        }
        if (preg_match('/^(white|blue|black|red|green) creature$/', $part, $m)) {
            return 'creature_color_'.self::COLOR_WORDS[$m[1]];
        }
        if (preg_match('/^non(white|blue|black|red|green) creature$/', $part, $m)) {
            return 'creature_noncolor_'.self::COLOR_WORDS[$m[1]];
        }
        if (preg_match('/^creature with power (\d+) or (greater|less)$/', $part, $m)) {
            return 'creature_power_'.($m[2] === 'greater' ? 'ge' : 'le').'_'.$m[1];
        }
        if (preg_match('/^creature with mana value (\d+) or less$/', $part, $m)) {
            return 'creature_mv_le_'.$m[1];
        }
        if (preg_match('/^[A-Z][a-z]+$/', $part)) {
            return 'sub_'.$part;
        }

        return null;
    }

    private static function aura(string $line, array &$result): bool
    {
        // `Enchant Forest` or `Enchant Vehicle`: a permanent with that subtype.
        if (preg_match('/^Enchant (.+)$/', $line, $match) && ($kind = self::ENCHANT[strtolower($match[1])] ?? self::enchantKind($match[1])) !== null) {
            $result['aura'] ??= ['enchant' => 'creature', 'power' => 0, 'toughness' => 0, 'keywords' => []];
            $result['aura']['enchant'] = $kind;

            return true;
        }
        // `You can't choose an untapped creature as CARDNAME's target as you cast it.`: untapping it later changes nothing.
        if (isset($result['aura']['enchant']) && preg_match("/^You can't choose an untapped (?:creature|permanent) as CARDNAME's target as you cast it\\.$/", $line)) {
            $result['aura']['cast'] = $result['aura']['enchant'].'&tapped';

            return true;
        }
        // "You control enchanted creature.": see Game::updateControl().
        if (preg_match('/^You control enchanted (?:creature|permanent|artifact|land|planeswalker|Equipment)\.?$/', $line)) {
            $result['aura'] ??= ['enchant' => 'creature', 'power' => 0, 'toughness' => 0, 'keywords' => []];
            $result['aura']['control'] = true;

            return true;
        }
        if (($result['aura']['enchant'] ?? null) !== null && preg_match("/^When enchanted (?:land|creature) dies, return that card to its owner's hand\\.$/", $line)) {
            $result['triggered'][] = ['text' => $line, 'event' => 'enchanted_dies', 'effects' => [['type' => 'return_that', 'each' => 'that']]];

            return true;
        }
        // `Enchanted creature gets +1/+1 for each creature you control.`; see Game::attachmentPower().
        if (($per = self::attachedPer($line, 'Enchanted') ?? (isset($result['aura']['per']) ? null : self::attachedCount($line))) !== null) {
            $per += ['keywords' => []];
            $per['keywords'] = array_values(array_unique([...$result['aura']['keywords'] ?? [], ...$per['keywords']]));
            $result['aura'] = $per + ($result['aura'] ?? ['enchant' => 'creature', 'power' => 0, 'toughness' => 0, 'keywords' => []]);

            return true;
        }
        // `Enchanted creature has base power and toughness 1/1.`; see Game::baseFromAuras().
        if (preg_match('/^Enchanted creature has base power and toughness (\d+)\/(\d+)\.?$/', $line, $match)) {
            $result['aura'] = ['base' => [(int) $match[1], (int) $match[2]]] + ($result['aura'] ?? ['enchant' => 'creature', 'power' => 0, 'toughness' => 0, 'keywords' => []]);

            return true;
        }
        $keywords = null;
        // `gets +1/+2, has reach, and has flying`
        $line = (string) preg_replace_callback('/^(Enchanted creature gets [^ ,]+), has (.+)$/', fn (array $m) => "{$m[1]} and has ".preg_replace('/,? and has /', ' and ', $m[2]), $line);
        if (preg_match('/^Enchanted creature gets ([+-]\d+)\/([+-]\d+)(?: and has (.+?))?\.?$/', $line, $match)
            || preg_match('/^Enchanted (?:creature|permanent|land|artifact|[A-Z][a-z]+) (has) (.+?)\.?$/', $line, $match)) {
            $keywords = self::keywordList($match[1] === 'has' ? $match[2] : ($match[3] ?? ''));
        } elseif (preg_match('/^Enchanted (?:creature|permanent|artifact|land) (.+)$/', $line, $match)) {
            $keywords = self::restrictions($match[1]);
            $match = [null, 'has'];
        } elseif (preg_match("/^Its activated abilities can't be activated( unless they're mana abilities)?\\.?$/", $line, $match)) {
            $keywords = [isset($match[1]) ? "nonmana abilities can't be activated" : "abilities can't be activated"];
            $match = [null, 'has'];
        }
        if ($keywords === null) {
            return false;
        }
        $aura = $result['aura'] ?? ['enchant' => 'creature', 'power' => 0, 'toughness' => 0, 'keywords' => []];
        if ($match[1] !== 'has') {
            $aura['power'] += (int) $match[1];
            $aura['toughness'] += (int) $match[2];
        }
        $aura['keywords'] = array_values(array_unique([...$aura['keywords'], ...$keywords]));
        $result['aura'] = $aura;

        return true;
    }

    /**
     * `Equipped creature gets +N/+N (and has …)` and `Equip {N}`.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function equipment(string $line, array &$result): bool
    {
        // Reconfigure (rule 702.151): attach to another creature you control, or unattach, as a sorcery.
        if (preg_match('/^Reconfigure ((?:\{[0-9WUBRGC\/P]+\})+)$/', $line, $match)) {
            foreach ([['type' => 'attach', 'target' => 'creature_you_control'], ['type' => 'unattach', 'self' => true]] as $effect) {
                $result['activated'][] = ['text' => $line, 'cost' => ['mana' => $match[1]], 'effects' => [$effect], 'sorcery' => true, 'once' => false];
            }

            return true;
        }
        // `Equip Wizard {1}`: only onto a Wizard you control.
        if (preg_match('/^Equip ([A-Z][a-z]+) ((?:\{[0-9WUBRGC\/P]+\})+)$/', $line, $match) && $match[1] !== 'Legendary') {
            $result['activated'][] = ['text' => $line, 'cost' => ['mana' => $match[2]], 'effects' => [['type' => 'attach', 'target' => "any:sub_{$match[1]}@you"]], 'sorcery' => true, 'once' => false];

            return true;
        }
        // `Equip legendary creature {2}`: only onto one.
        if (preg_match('/^Equip ([a-z].+?) ((?:\{[0-9WUBRGC\/P]+\})+)$/', $line, $match) && ($read = ObjectText::read($match[1])) !== null && $read['rest'] === '' && $read['noun'] === '') {
            $result['activated'][] = ['text' => $line, 'cost' => ['mana' => $match[2]], 'effects' => [['type' => 'attach', 'target' => "{$read['selector']}&you"]], 'sorcery' => true, 'once' => false];

            return true;
        }
        // Hand of Vecna: as much as there is, so nothing to choose.
        if ($line === 'Equip—Pay 1 life for each card in your hand.') {
            $result['activated'][] = ['text' => $line, 'cost' => ['mana' => '', 'items' => self::costOf('Pay X life', true)['items'] ?? []], 'effects' => [['type' => 'attach', 'target' => 'creature_you_control']],
                'sorcery' => true, 'once' => false, 'xIs' => 'hand you'];

            return true;
        }
        // `Equip—Pay 3 life.`, `Equip {3}. This ability costs {1} less to activate for each other Equipment you control.`
        if (preg_match('/^Equip(?: |—)(.+?)\.(?: (This ability costs .+\.)| Activate only (once) each turn\.)?$/u', $line, $match) && ($cost = self::costOf($match[1])) !== null) {
            if (($match[2] ?? '') !== '' && ($less = self::abilityChange($match[2])) === null) {
                return false;
            }
            $result['activated'][] = [
                'text' => $line, 'cost' => ['mana' => $cost['mana']] + ($cost['items'] !== [] ? ['items' => $cost['items']] : []),
                'effects' => [['type' => 'attach', 'target' => 'creature_you_control']], 'sorcery' => true, 'once' => isset($match[3]),
            ] + (isset($less) ? ['less' => $less] : []);

            return true;
        }
        if (preg_match('/^Equip ((?:\{[0-9WUBRGC\/P]+\})+)$/', $line, $match)) {
            $result['activated'][] = [
                'text' => $line,
                'cost' => ['mana' => $match[1]],
                'effects' => [['type' => 'attach', 'target' => 'creature_you_control']],
                'sorcery' => true,
                'once' => false,
            ];

            return true;
        }
        if (($per = self::attachedPer($line, 'Equipped') ?? (isset($result['equipment']['per']) ? null : self::attachedCount($line))) !== null) {
            $per += ['keywords' => []];
            $per['keywords'] = array_values(array_unique([...$result['equipment']['keywords'] ?? [], ...$per['keywords']]));
            $result['equipment'] = $per + ($result['equipment'] ?? ['power' => 0, 'toughness' => 0, 'keywords' => []]);

            return true;
        }
        // `gets +1/+2, has reach, and has flying`
        $line = (string) preg_replace_callback('/^(Equipped creature gets [^ ,]+), has (.+)$/', fn (array $m) => "{$m[1]} and has ".preg_replace('/,? and has /', ' and ', $m[2]), $line);
        if (preg_match('/^Equipped creature gets ([+-]\d+)\/([+-]\d+)(?: and has (.+?))?\.?$/', $line, $match)
            || preg_match('/^Equipped creature (has) (.+?)\.?$/', $line, $match)) {
            $keywords = self::keywordList($match[1] === 'has' ? $match[2] : ($match[3] ?? ''));
            if ($keywords === null) {
                return false;
            }
            $bonus = $result['equipment'] ?? ['power' => 0, 'toughness' => 0, 'keywords' => []];
            if ($match[1] !== 'has') {
                $bonus['power'] += (int) $match[1];
                $bonus['toughness'] += (int) $match[2];
            }
            $bonus['keywords'] = array_values(array_unique([...$bonus['keywords'], ...$keywords]));
            $result['equipment'] = $bonus;

            return true;
        }

        return false;
    }

    /**
     * A Saga's chapter ability (rule 714), e.g. `I, II — Create a 1/1 …`:
     * it triggers when its lore counter is added. The last chapter is kept
     * as the keyword `saga N`.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function chapter(string $line, array &$result): bool
    {
        $numerals = ['I' => 1, 'II' => 2, 'III' => 3, 'IV' => 4, 'V' => 5, 'VI' => 6];
        if (! preg_match('/^((?:I|II|III|IV|V|VI)(?:, (?:I|II|III|IV|V|VI))*) — (.+)$/u', $line, $match)
            // `I — Judgment Bolt — CARDNAME deals damage …`: a name for it says nothing.
            || ($effects = self::effects($match[2]) ?? self::effects((string) preg_replace("/^(?!Choose |.*choice — )[A-Z][\\p{L}' -]+ — /u", '', $match[2]))) === null) {
            return false;
        }
        $chapters = array_map(fn (string $numeral) => $numerals[$numeral], explode(', ', $match[1]));
        foreach ($chapters as $n) {
            $result['triggered'][] = ['text' => $line, 'event' => "chapter_{$n}", 'effects' => $effects];
        }
        $last = max([...$chapters, ...array_map(fn (string $keyword) => (int) substr($keyword, 5), preg_grep('/^saga \d+$/', $result['keywords']))]);
        $result['keywords'] = [...array_values(preg_grep('/^saga \d+$/', $result['keywords'], PREG_GREP_INVERT)), "saga {$last}"];

        return true;
    }

    /**
     * A planeswalker's loyalty ability, e.g. `+1: You gain 2 life.` or
     * `−3: Destroy target creature.`
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function loyalty(string $line, array &$result): bool
    {
        // Printed as `+1: …` or, in newer card text, `[+1]: …`.
        // Each mode of one is an ability of its own; see ModesText::eachModeForItsCost().
        $line = self::withoutMark($line);
        if (! preg_match('/^\[?([+−-]?)(\d+|X)\]?: (.+)$/u', $line, $match) || ($effects = self::effects($match[3])) === null
            || $match[2] === 'X' && ($match[1] === '+' || $match[1] === '' || ! self::saysX($effects))) {
            return false;
        }
        $result['activated'][] = [
            'text' => $line,
            'cost' => ['loyalty' => $match[2] === 'X' ? '-X' : ($match[1] === '+' || $match[1] === '' ? 1 : -1) * (int) $match[2]],
            'effects' => $effects,
            'sorcery' => true,
            'once' => true,
        ];

        return true;
    }

    /**
     * An activated ability: a cost of mana, `{T}`, `Sacrifice CARDNAME`
     * and `Pay N life`, then its effect, then optionally `Activate only as
     * a sorcery.` or `Activate only once each turn.`
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function activated(string $line, array &$result): bool
    {
        // `{8}: Return CARDNAME from your graveyard to the battlefield tapped with a finality counter on it.`
        if (($there = self::worksThere($line, $result, 'activated')) !== null) {
            return $there;
        }
        // `{3}{B/G}: Put CARDNAME from exile onto the battlefield tapped.`: as from a graveyard, where that is.
        if (preg_match('/^(?<cost>[^:"]+: )Put CARDNAME from (?<zone>your hand|exile) onto the battlefield(?<how>(?: tapped(?: and attacking)?)?\. ?[^"]*)$/', $line, $m)) {
            $read = ['activated' => []] + $result;
            if (! self::activated("{$m['cost']}Return CARDNAME from your graveyard to the battlefield{$m['how']}", $read) || count($read['activated']) !== 1) {
                return false;
            }
            $result['activated'][] = ['text' => $line] + ($m['zone'] === 'exile' ? ['exiled' => true] : ['hand' => true, 'entersFrom' => true]) + array_diff_key($read['activated'][0], ['graveyard' => true]);

            return true;
        }
        // Exhaust (rule 702.177): `Exhaust — {cost}: …` activates only once.
        [$ever, $exhaust] = [false, false];
        if (str_starts_with($line, 'Exhaust — ')) {
            [$ever, $exhaust, $line] = [true, true, substr($line, strlen('Exhaust — '))];
        }
        // Power-up: once, as a sorcery (the discount when it entered this turn is not taken).
        $powerUp = false;
        if (str_starts_with($line, 'Power-up — ')) {
            [$ever, $powerUp, $line] = [true, true, substr($line, strlen('Power-up — '))];
        }
        // Boast (rule 702.142): once each turn, and only if it attacked this turn.
        $boast = str_starts_with($line, 'Boast — ');
        if ($boast) {
            $line = substr($line, strlen('Boast — '));
        }
        // `Stunning Strike — {1}{W}, {T}: Tap target creature.`: the ability's name is flavor.
        $line = (string) preg_replace('/^(?!Max speed|Solved|To solve|Forecast|Companion|Renew|Cycling|Equip|Ward)[A-Z][^\n.:—{]{2,40} — (?=\{[^:"]+: )/u', '', $line);
        // Channel: `Channel — {1}{G}, Discard CARDNAME: …`, activated from your hand; see Game::whyNotActivate().
        if (str_starts_with($line, 'Channel — ')) {
            $line = substr($line, strlen('Channel — '));
        }
        // Forecast (rule 702.57): only during your upkeep, and once each turn.
        if (str_starts_with($line, 'Forecast — ')) {
            $line = substr($line, strlen('Forecast — ')).(str_contains($line, 'Activate only') ? '' : ' Activate only during your upkeep and only once each turn.');
        }
        // `{3}, {T} or {R}, {T}: …`: one ability for each.
        if (preg_match('/^((?:\{\w+\})+, \{T\}) or ((?:\{\w+\})+, \{T\})(: .+)$/', $line, $ways)) {
            $both = $result;
            if (! self::activated($ways[1].$ways[3], $both) || ! self::activated($ways[2].$ways[3], $both)) {
                return false;
            }
            $result = $both;

            return true;
        }
        // `{X}: … Spend only black mana on X.`
        if (preg_match('/^(\{X\}.*\.) (Spend only [^.]+ mana on X\.)$/', $line, $x) && ($as = self::manaForX($x[2])) !== null) {
            $found = $result;
            $before = count($found['activated'] ?? []);
            if (! self::activated($x[1], $found)) {
                return false;
            }
            for ($i = $before; $i < count($found['activated']); $i++) {
                $found['activated'][$i]['cost']['xAs'] = $as;
                $found['activated'][$i]['text'] = $line;
            }
            $result = $found;

            return true;
        }
        // Reinforce (rule 702.77): `Reinforce 2—{1}{W}`.
        if (preg_match('/^Reinforce (\w+)—((?:\{[0-9WUBRGCX\/]+\})+)\.?$/u', $line, $reinforce) && (is_int($n = self::amount($reinforce[1])) || $n === 'X' && str_contains($reinforce[2], '{X}'))) {
            $line = "{$reinforce[2]}, Discard CARDNAME: Put {$reinforce[1]} +1/+1 counter".($n === 1 ? '' : 's').' on target creature.';
        }
        if (! preg_match('/^([^:"]+): (.+)$/', $line, $match)) {
            return false;
        }
        // `Remove any number of charge counters from CARDNAME`: an X; see chosenNumber().
        [$match[1], $match[2]] = self::chosenNumber($match[1], $match[2]) ?? [$match[1], $match[2]];
        // `Remove three study counters from CARDNAME and sacrifice it`
        $match[1] = (string) preg_replace(
            ['/ from CARDNAME and sacrifice it$/', "/ from CARDNAME and return it to its owner's hand$/", '/(^|, )(Remove [^,]+) and sacrifice CARDNAME$/', '/\b(an?) (\w+), (\w+), (\w+), or (\w+) you control$/', '/\bfrom among ((?:other )?\w+), (\w+), and (\w+) you control$/'],
            [' from CARDNAME, Sacrifice CARDNAME', " from CARDNAME, Return CARDNAME to its owner's hand", '$1$2, Sacrifice CARDNAME', '$1 $2 or $3 or $4 or $5 you control', 'from among $1 or $2 or $3 you control'],
            $match[1]
        );
        $cost = [];
        // `Tap three untapped Advisors, Artificers, and/or Monks you control` is one part.
        $match[1] = (string) preg_replace('/\b([A-Z]\w+), ([A-Z]\w+), (?:and\/or|or) (?=[A-Z])/', '$1 or $2 or ', $match[1]);
        // `Sacrifice a green creature, a white creature, and a blue creature`
        $match[1] = (string) preg_replace('/\bSacrifice (an? [^,]+), (an? [^,]+), and (an? [^,]+)$/', 'Sacrifice $1, Sacrifice $2, Sacrifice $3', $match[1]);
        foreach (array_map('trim', explode(',', $match[1])) as $part) {
            if ($part === '{T}') {
                $cost['tap'] = true;
            } elseif ($part === '{Q}') {
                // Only while it is tapped; see Game::whyNotActivate().
                $cost['untap'] = true;
            } elseif (preg_match('/^(\{[0-9WUBRGCSX\/P]+\})+$/', $part) && ! isset($cost['waterbend'])) {
                $cost['mana'] = ($cost['mana'] ?? '').$part;
            } elseif (preg_match('/^[Ww]aterbend (\{(?:\d+|X)\})$/', $part, $water) && ! isset($cost['mana'])) {
                // Waterbend (TLA): untapped artifacts and creatures can be tapped for {1} each; see Game::abilityPayment().
                [$cost['mana'], $cost['waterbend']] = [$water[1], true];
            } elseif (preg_match('/^convoke (\{\d+\})$/', $part, $water) && ! isset($cost['mana'])) {
                // Heirloom Epic: `For each mana in this ability's activation cost, you may tap an untapped creature you control rather than pay that mana.`
                [$cost['mana'], $cost['convoke']] = [$water[1], true];
            } elseif ($part === 'Sacrifice CARDNAME') {
                $cost['sacrifice'] = true;
            } elseif (preg_match('/^Remove (a quest counter|(?:three|four|five) quest counters) from CARDNAME and sacrifice it$/', $part, $quest)) {
                $cost += ['remove' => ['quest', self::amount(explode(' ', $quest[1])[0])], 'sacrifice' => true];
            } elseif ($part === 'Discard CARDNAME') {
                $cost['discardSelf'] = true;
            } elseif ($part === 'Exile CARDNAME') {
                // Like sacrificing it, but to exile: it leaves the battlefield as the ability is activated.
                $cost['exileBattlefield'] = true;
            } elseif (preg_match("/^Put CARDNAME (from your graveyard )?on the bottom of (?:your|its owner's) library$/", $part, $from)) {
                $cost['items'][] = ['do' => 'bury', 'n' => 1, 'self' => isset($from[1]) ? GameObject::GRAVEYARD : GameObject::BATTLEFIELD, 'text' => lcfirst($part)];
            } elseif ($part === 'Exile CARDNAME from your hand') {
                $cost += ['exileSelf' => true, 'fromHand' => true];
            } elseif ($part === 'Exile CARDNAME from your graveyard') {
                // Renew and the like: activated from your graveyard; see Game::activatable().
                $cost['exileSelf'] = true;
            } elseif (preg_match('/^Sacrifice (an?|another) (creature|artifact|enchantment|land|permanent|token|nontoken creature|[A-Z][a-z]+)$/', $part, $sac)) {
                // Nantuko Husk: the weakest creature (or artifact, Food, …); see Game::fodder().
                $cost['fodder'] = ($sac[1] === 'another' ? 'other' : 'any').' '.$sac[2];
            } elseif (preg_match('/^Sacrifice (two|three|four|five) (other )?(creature|artifact|land|permanent|[A-Z][a-z]+)s$/', $part, $sac)) {
                $cost += ['fodder' => ($sac[2] !== '' ? 'other' : 'any').' '.$sac[3], 'fodderCount' => self::amount($sac[1])];
            } elseif (preg_match('/^Discard (two|three) cards$/', $part, $discards)) {
                $cost['discard'] = self::amount($discards[1]);
            } elseif (preg_match('/^Mill (a|two|three|four|five) cards?$/', $part, $mills)) {
                $cost['mill'] = $mills[1] === 'a' ? 1 : self::amount($mills[1]);
            } elseif (preg_match('/^((?:\{E\})+)$/', $part, $energy)) {
                $cost['energy'] = substr_count($energy[1], '{E}');
            } elseif (preg_match('/^Exile an? (creature|artifact|land|instant or sorcery|enchantment|[A-Z][a-z]+) card from your graveyard$/', $part, $grave)) {
                $cost += ['exileGrave' => 1, 'exileGraveKind' => $grave[1]];
            } elseif (preg_match('/^Exile (\w+) cards? from your graveyard$/', $part, $grave) && is_int($n = self::amount($grave[1]))) {
                $cost['exileGrave'] = $n;
            } elseif ($part === "Return CARDNAME to its owner's hand") {
                $cost['bounceSelf'] = true;
            } elseif (preg_match("/^Return (an?|another) (untapped )?(creature|artifact|enchantment|land|[A-Z][a-z]+) you control to its owner's hand$/", $part, $bounce)) {
                // Paid with a tapped one first; see Game::bounceFodder().
                $cost['bounce'] = [($bounce[1] === 'another' ? 'other' : 'any').' '.$bounce[3], $bounce[2] !== ''];
            } elseif (preg_match('/^Remove (a|an|one|two|three) ([+-]\d\/[+-]\d|\w+) counters? from (a|another) (creature|artifact|permanent) you control(?<suspended> or suspended card you own)?$/', $part, $remove) && is_int($n = in_array($remove[1], ['a', 'an'], true) ? 1 : self::amount($remove[1]))) {
                // From the permanent with the most of them; see Game::counterHost().
                $cost['removeAny'] = [$remove[2], $n, $remove[4].(isset($remove['suspended']) ? ' or suspended' : ''), $remove[3] === 'another'];
            } elseif ($part === 'Forage') {
                // Forage (Bloomburrow): exile three cards from your graveyard or sacrifice a Food.
                $cost['forage'] = true;
            } elseif ($part === 'Discard a card') {
                // Paid with the cheapest card in hand; see Game::discardCheapest().
                $cost['discard'] = 1;
            } elseif (preg_match('/^Pay (\d+) life$/', $part, $life)) {
                $cost['life'] = (int) $life[1];
            } elseif (preg_match('/^Pay ((?:\{E\})+)$/', $part, $energy)) {
                $cost['energy'] = substr_count($energy[1], '{E}');
            } elseif (preg_match('/^Remove (\w+) ([+-]\d\/[+-]\d|\w+) counters? from CARDNAME$/', $part, $remove) && is_int($n = self::amount($remove[1])) && $remove[2] !== 'loyalty') {
                $cost['remove'] = [$remove[2], $n];
            } elseif (preg_match('/^(Sacrifice|Exile) (?:CARDNAME and (.+)|(.+) and CARDNAME)$/', $part, $both) && ($other = self::costOf("{$both[1]} ".($both[2] !== '' ? $both[2] : $both[3]), true)) !== null) {
                // `Sacrifice CARDNAME and a creature you control`
                $cost[$both[1] === 'Sacrifice' ? 'sacrifice' : 'exileBattlefield'] = true;
                $cost['items'] = [...$cost['items'] ?? [], ...$other['items']];
            } elseif (($other = self::costOf($part, true)) !== null && $other['mana'] === '') {
                $cost['items'] = [...$cost['items'] ?? [], ...$other['items']];
            } else {
                return false;
            }
        }
        if (isset($cost['items']) && array_intersect_key($cost, $apart = ['fodder' => 1, 'discard' => 1, 'exileGrave' => 1, 'bounce' => 1]) !== []) {
            // Each would be picked without a look at the other: all of them as items, then.
            $cost = array_diff_key($cost, $apart + ['fodderCount' => 1, 'exileGraveKind' => 1]);
            $cost['items'] = [];
            foreach (array_map('trim', explode(',', $match[1])) as $part) {
                if (preg_match('/^(?:Sacrifice|Discard|Exile|Return|Tap|Untap|Remove|Pay|Reveal|Put|Mill) /', $part) && ! preg_match('/^(?:Sacrifice CARDNAME|Exile CARDNAME.*|Discard CARDNAME|Return CARDNAME .+|Mill .+|Pay \d+ life|Pay (?:\{E\})+)$/', $part)) {
                    if (($other = self::costOf($part, true)) === null || $other['mana'] !== '') {
                        return false;
                    }
                    array_push($cost['items'], ...$other['items']);
                }
            }
            $cost = array_diff_key($cost, ['remove' => 1, 'removeAny' => 1]);
        }
        if (isset($cost['items'])) {
            // `{T}, Tap an untapped Ally you control`, `{Q}, Untap two tapped creatures you control`: another one.
            $cost['items'] = array_map(fn (array $item) => isset($cost[$item['do']]) && in_array($item['do'], ['tap', 'untap'], true) ? $item + ['other' => true] : $item, $cost['items']);
        }
        // `{X}{R}: CARDNAME gets +X/+0 until end of turn.`: its controller chooses X; see ChosenX.
        $xCost = Game::leavesX($cost);

        $text = $match[2];
        $sorcery = $once = false;
        $perTurn = null;
        // `Activate only as a sorcery.`, `… once each turn.`, `… during your turn and only if you control an artifact.`: when and how often; see Game::conditionMet().
        $only = $less = null;
        if (preg_match('/^(.+?)\s*(This ability costs [^.]+ to activate[^.]*\.)(.*)$/', $text, $costs)) {
            if (($less = self::abilityChange($costs[2])) === null) {
                return false;
            }
            $text = $costs[1].$costs[3];
        }
        // Modes with one limit for all of them; see ModesText::eachModeForItsCost().
        $together = $mode = false;
        // `Any player may activate this ability but only as a sorcery.`: who else may; see Game::mayActivate().
        $who = null;
        if (preg_match('/^(.+?)\s*(Any player|Only your opponents|Any opponent) may activate this ability(?:(?: but| and) (only [^.]+))?\.$/', $text, $limit)) {
            $who = $limit[2] === 'Any player' ? 'any' : 'opp';
            $text = $limit[1].(isset($limit[3]) ? ' Activate '.str_replace('during their turn', 'during your turn', $limit[3]).'.' : '');
        }
        if (preg_match('/^(.+?)\s*Activate only ([^.]+)\.$/', $text, $limit)) {
            if (($limits = self::activationLimits($limit[2])) === null) {
                return false;
            }
            [$text, $sorcery, $once, $only] = [$limit[1], $limits['sorcery'], $limits['once'], $limits['only']];
            $ever = $ever || $limits['ever'];
            $together = $limits['together'];
            $mode = $limits['mode'];
            $line = self::withoutMark($line);
        } elseif (preg_match('/^(.+?)\s*Activate no more than (twice|three times) each turn\.$/', $text, $limit)) {
            // See Game::whyNotActivate() and GameObject::$activations.
            [$text, $perTurn] = [$limit[1], $limit[2] === 'twice' ? 2 : 3];
        }
        if ($boast) {
            [$once, $only] = [true, $only === null ? 'self_attacked' : "self_attacked AND {$only}"];
        }
        if (($cost['sacrifice'] ?? false) || ($cost['discardSelf'] ?? false) || (isset($cost['remove']) && array_diff(array_keys($cost), ['mana', 'tap', 'remove']) === [])
            || array_column($cost['items'] ?? [], 'do') === ['remove'] && ! isset($cost['items'][0]['what']) && array_diff(array_keys($cost), ['mana', 'tap', 'items']) === []) {
            // A self-sacrifice or an unambiguous self-counter cost followed by `It deals` refers to the source.
            $text = preg_replace('/^It (?=deals |gains zr)/', 'CARDNAME ', $text);
        }
        if (($cost['untap'] ?? false) && array_diff(array_keys($cost), ['mana', 'untap', 'items']) !== []) {
            return false;
        }
        // `X can't be 0.`: Game::abilityXs() never offers it.
        $text = $xCost ? (string) preg_replace('/ X can\'t be 0\.$/', '', $text) : $text;
        // `X is the mana value of that card.`: there is only one X to choose.
        $fixedX = $xCost && preg_match('/^(.+\.) X is (the mana value of (?:that|the exiled) card|the number of cards in your hand)\.$/', $text, $m) ? self::quantity(str_replace('that card', 'the exiled card', $m[2])) : null;
        $text = $fixedX === null ? $text : $m[1];
        $effects = self::effects($text);
        // An X that nothing says is no number, and one that is paid does something.
        if ($effects === null || self::aimless($effects, true) || preg_match($xCost ? '/"distinctTargets":"X","targets"/' : '/"distinctTargets":"X"|"type":"(?:add_)?mana",[^{}]*"amount":"X"/', (string) json_encode($effects))
            || ! $xCost && in_array('X', array_column($effects, 'amount'), true)
            // `Morph {X}{B}{B}`: what follows says what X does; see Game::activate().
            || $xCost && $fixedX === null && ! self::saysX($effects) && ($effects[0]['type'] ?? null) !== 'face_up' && ! (self::$swapped !== null && preg_match('/\bZz[a-z]\b/', $text))
            // `the sacrificed creature's power`: of the one it costs.
            || self::asksFor($effects, 'sacrificed') && (isset($cost['fodder']) ? ($cost['fodderCount'] ?? 1) !== 1 : ! self::sacrificesOne($cost['items'] ?? []))) {
            return false;
        }
        if (isset($cost['items'])) {
            $cost['items'] = self::itemsFor($cost['items'], $effects);
        }
        // Whoever activates it pays for it: a cost of the permanent itself is not theirs to pay, and mana is worked out for its controller alone.
        if ($who !== null && (Game::isManaAbility(['effects' => $effects, 'cost' => $cost]) || array_diff(array_keys($cost), ['mana', 'items', 'life', 'discard', 'fodder', 'fodderCount']) !== [] || array_filter($cost['items'] ?? [], fn (array $item) => isset($item['self'])) !== [])) {
            return false;
        }
        $result['activated'][] = ['text' => $line, 'cost' => $cost, 'effects' => $effects, 'sorcery' => $sorcery || $powerUp, 'once' => $once] + ($fixedX === null ? [] : ['xIs' => $fixedX]) + ($together ? ['together' => -2 - (crc32($match[1]) % 1000000000)] : []) + ($who !== null ? ['who' => $who] : []) + ($mode ? ['mode' => true] : []) + ($boast ? ['boast' => true] : []) + ($powerUp ? ['power-up' => true] : []) + ($less !== null ? ['less' => $less] : []) + ($ever ? ['ever' => true] : []) + ($exhaust ? ['exhaust' => true] : []) + (($cost['discardSelf'] ?? $cost['fromHand'] ?? in_array(GameObject::HAND, array_column($cost['items'] ?? [], 'self'), true)) ? ['hand' => true] : []) + (($cost['exileSelf'] ?? false) && ! isset($cost['fromHand']) || in_array(GameObject::GRAVEYARD, array_column($cost['items'] ?? [], 'self'), true) ? ['graveyard' => true] : []) + ($only !== null ? ['if' => $only] : []) + ($perTurn !== null ? ['perTurn' => $perTurn] : []);

        return true;
    }

    /** An intervening "if" with any condition of {@see condition()}, which may have commas of its own. */
    private static function describedIf(string $text): ?array
    {
        if (str_starts_with($text, 'if ')) {
            for ($at = strpos($text, ', '); $at !== false; $at = strpos($text, ', ', $at + 1)) {
                if (($if = self::condition(substr($text, 3, $at - 3))) !== null && ! str_contains($if, ' that spent')) {
                    return [$if, substr($text, $at + 2)];
                }
            }
        }

        return null;
    }

    /**
     * An intervening "if" clause (rule 603.4) at the start of a trigger's
     * effect text, as a Game::conditionMet() condition and the rest of the
     * text; false for a clause it matches but cannot express.
     *
     * @param string $text Such as `if you control an artifact, draw a card.`
     *
     * @return array{0: string|false, 1: string}|null
     */
    private static function interveningIf(string $text): ?array
    {
        if (! preg_match("/^if (CARDNAME isn't prepared|you control three or more creatures with different powers|you control (\\w+) or more lands|(\\w+) or more creatures died this turn|an opponent has more cards in hand than you|you gained (\\w+) or more life this turn|you gained life this turn|a creature died this turn|you attacked this turn|CARDNAME attacked this turn|an opponent lost life this turn|you have (\\w+) or more life|you control a legendary creature|you've committed a crime this turn|you control an? (artifact|enchantment|[A-Z][a-z]+)|you control (\\w+) or more (creatures|artifacts|enchantments)|you have (\\w+) or more cards in your graveyard|you have (no|one or fewer|two or fewer) cards in hand|it's not your turn|it's your turn|you've cast a noncreature spell this turn|CARDNAME is tapped|CARDNAME is untapped|a nonland permanent left the battlefield this turn or a spell was warped this turn|you control no (?:other )?creatures|an opponent controls more (?:lands|creatures) than you|an opponent has more life than you|you control another (?<other>artifact|enchantment|creature|[A-Z][a-z]+)|you control (?<count>\\w+) or more other (?<others>creatures|artifacts|[A-Z][a-z]+)|an opponent controls an? (?<theirs>creature with flying|artifact|enchantment|[A-Z][a-z]+)|you attacked with (?<attackers>\\w+) or more creatures this (?:combat|turn)|you control a creature with power (?<power>\\w+) or greater|you have (?<lifeLe>\\w+) or less life|you have more life than each opponent|you control no other (?<noOther>artifacts|enchantments)|you(?:'ve)? cast (?<spells>\\w+) or more spells this turn|two or more nonland permanents entered the battlefield under your control this turn), (?<rest>.+)$/", $text, $match)) {
            // `if you control two or more Gates`, `if you control no Snakes`
            return preg_match('/^if (you control (?:\w+ or more|no) (?:other )?[A-Z][a-z]+), (.+)$/s', $text, $match) && ($if = self::staticCondition($match[1])) !== null ? [$if, $match[2]] : self::describedIf($text);
        }
        $if = match (true) {
            $match[1] === 'you control no creatures' => 'no_creatures',
            $match[1] === 'you control no other creatures' => 'no_other_creatures',
            $match[1] === 'you control a legendary creature' => 'legendary_creature',
            $match[1] === "you've committed a crime this turn" => 'crime',
            // Ferocious: `if you control a creature with power 4 or greater`.
            ($match['power'] ?? '') !== '' => 'power_ge '.self::amount($match['power']),
            // Coven: `if you control three or more creatures with different powers`.
            $match[1] === 'you control three or more creatures with different powers' => 'coven',
            $match[1] === "CARDNAME isn't prepared" => 'unprepared',
            $match[1] === 'you gained life this turn' => 'gained 1',
            $match[1] === 'a creature died this turn' => 'died 1',
            $match[1] === 'you attacked this turn' => 'attacked',
            $match[1] === 'CARDNAME attacked this turn' => 'self_attacked',
            $match[1] === 'an opponent lost life this turn' => 'opponent_lost',
            $match[1] === "it's not your turn" => 'not_your_turn',
            $match[1] === "it's your turn" => 'your_turn',
            // Survival: `At the beginning of your second main phase, if CARDNAME is tapped, …`.
            $match[1] === 'CARDNAME is tapped' => 'tapped',
            $match[1] === 'CARDNAME is untapped' => 'untapped',
            $match[1] === 'a nonland permanent left the battlefield this turn or a spell was warped this turn' => 'void',
            $match[1] === "you've cast a noncreature spell this turn" => 'cast_noncreature',
            // Knight of the White Orchid: `if an opponent controls more lands than you`.
            $match[1] === 'an opponent controls more lands than you' => 'lands_behind',
            $match[1] === 'an opponent controls more creatures than you' => 'creatures_behind',
            $match[1] === 'an opponent has more life than you' => 'life_behind',
            // Celebration: `if two or more nonland permanents entered the battlefield under your control this turn`.
            $match[1] === 'two or more nonland permanents entered the battlefield under your control this turn' => 'celebration',
            $match[1] === 'you have more life than each opponent' => 'life_lead',
            // `if you have 10 or less life`.
            ($match['lifeLe'] ?? '') !== '' => 'life_le '.self::amount($match['lifeLe']),
            // `if you've cast two or more spells this turn`; see GamePlayer::$cast.
            ($match['spells'] ?? '') !== '' => 'spells_cast '.self::amount($match['spells']),
            // `if you control no other artifacts`.
            ($match['noOther'] ?? '') !== '' => 'no_other '.ucfirst(rtrim($match['noOther'], 's')),
            // Lorwyn: `When this creature enters, if you control another Elf, …`.
            ($match['other'] ?? '') !== '' => 'controls_other '.ucfirst($match['other']),
            // `if an opponent controls a creature with flying` / `… an artifact`.
            ($match['theirs'] ?? '') !== '' => $match['theirs'] === 'creature with flying' ? 'opp_flier' : 'opp_controls '.ucfirst($match['theirs']),
            // `if you attacked with three or more creatures this combat`; see Game::declareAttackers().
            ($match['attackers'] ?? '') !== '' => 'attackers '.self::amount($match['attackers']),
            ($match['others'] ?? '') !== '' => 'controls_others '.($match['others'] === 'creatures' ? 'Creature' : ($match['others'] === 'artifacts' ? 'Artifact' : self::subtypeOf($match['others']))).'_'.self::amount($match['count']),
            ($match[7] ?? '') !== '' => strtolower($match[8]).' '.self::amount($match[7]),
            ($match[9] ?? '') !== '' => 'graveyard '.self::amount($match[9]),
            ($match[10] ?? '') !== '' => 'hand_le '.match ($match[10]) {
                'no' => 0,
                'one or fewer' => 1,
                default => 2,
            },
            ($match[5] ?? '') !== '' => 'life '.self::amount($match[5]),
            ($match[6] ?? '') !== '' => 'controls '.ucfirst($match[6]),
            $match[2] !== '' => 'lands '.self::amount($match[2]),
            $match[3] !== '' => 'died '.self::amount($match[3]),
            $match[4] !== '' => 'gained '.self::amount($match[4]),
            default => 'hand_behind',
        };

        return [preg_match('/^\w+( \w+)?$/', $if) ? $if : false, $match['rest']];
    }

    /**
     * Every sentence of an ability's text as effects, or null when any is
     * not understood.
     *
     * @param string $text
     *
     * @return array[]|null
     */
    public static function effects(string $text): ?array
    {
        return self::remembered('effects', $text);
    }

    /**
     * What a text reads as. An unread line is read again and again in other
     * ways, and cards share sentences, so each is only worked out once.
     *
     * @param string $as   `effect` or `effects`.
     * @param string $text
     *
     * @return array|null
     */
    private static function remembered(string $as, string $text): ?array
    {
        if (! array_key_exists($text, self::$known[$as])) {
            $said = $as === 'effect' ? $text : self::sayingItsCost(self::aboutItsCounters($text));
            $read = $said !== $text ? self::effects($said) : null;
            $read ??= $as === 'effect' ? self::readEffect($text) : self::rolledEffects($text) ?? self::readEffects($text) ?? self::costedEffects($text) ?? self::optionalTarget($text) ?? self::offered($text) ?? self::unlessThen($text) ?? self::doneBy($text) ?? self::reflexive($text) ?? self::laterEffects($text)
                ?? self::otherwiseEffects($text);
            // Bounded: the bot runs for weeks.
            if (count(self::$known[$as]) >= self::KNOWN) {
                self::$known[$as] = [];
            }
            self::$known[$as][$text] = $read;
        }

        return self::$known[$as][$text];
    }

    /**
     * Cleave (rule 702.148): the card with its whole text, or without the
     * words in square brackets when it is cast for its cleave cost. Each is
     * read as a card of its own, and the second is read as kicked; see
     * {@see Game::cast()}.
     *
     * @param CardDefinition $card
     *
     * @return array|null What {@see parse()} returns, or null when it is not such a card, or either is not read whole.
     */
    private static function cleaved(CardDefinition $card): ?array
    {
        if (! str_contains($card->text, '[') || preg_match('/^Cleave \{/m', $card->text) !== 1) {
            return null;
        }
        $ways = [
            // `… and you gain X life. [X is the number of creatures you control.]`
            str_replace(['[', ']'], '', (string) preg_replace('/\. \[X is (?=[^\]]+\]$)/m', ', where X is ', $card->text)),
            (string) preg_replace(['/ *\[[^\]\n]*\]/', '/ +([.,])/'], ['', '$1'], $card->text),
        ];
        try {
            foreach ($ways as $index => $text) {
                self::$requoted = $text;
                $ways[$index] = self::parse($card);
            }
        } finally {
            self::$requoted = null;
        }
        if ($ways[0]['unsupported'] !== [] || $ways[1]['unsupported'] !== [] || $ways[0]['modes'] !== []) {
            return null;
        }
        $whole = array_map(fn (array $effect) => $effect + ['unkicked' => true], $ways[0]['effects']);

        return ['effects' => [...$whole, ...array_map(fn (array $effect) => $effect + ['kicked' => true], $ways[1]['effects'])]] + $ways[0];
    }

    /**
     * What follows a payment with `When you do`, as a trigger of its own.
     *
     * @param array[] $effects What it does.
     * @param string  $text
     *
     * @return array[]
     */
    private static function onceItIsPaid(array $effects, string $text): array
    {
        return [['type' => 'reflexive', 'text' => ucfirst(rtrim(str_replace('afterwards: ', '', $text), '.')).'.', 'effects' => $effects]];
    }

    /**
     * `Mill four cards. When you do, return target creature card …`: a
     * triggered ability of its own (rule 603.12), whose targets are chosen
     * once the first part is done.
     *
     * @param string $text
     *
     * @return array[]|null
     */
    private static function reflexive(string $text): ?array
    {
        // What a choice or a payment leads to; see below.
        if (preg_match('/^afterwards: (.+)$/s', $text, $m)) {
            // `When you do, it deals 7 damage to any target`: with nothing else named, that is the card itself.
            $itself = (string) preg_replace(['/^(if [^,]+, )?it (?=deals |fights )/', '/\bif it has\b/'], ['$1CARDNAME ', 'if CARDNAME has'], $m[1]);
            $then = self::effects(ucfirst($itself)) ?? self::effects(ucfirst($m[1]));
            // What only the first part or its trigger knows is not passed on.
            if ($then === null || preg_match('/"(?:entering|thatPlayer|thatSpell|thatObject)"|that_much|combat_dealt|sacrificed|milled|THATONE/i', (string) json_encode($then)) || ($then[0]['sameTarget'] ?? false)) {
                return null;
            }

            return [['type' => 'reflexive', 'text' => ucfirst($m[1]), 'effects' => $then]];
        }
        // `Exile the top card of your library. … When you exile a nonland card this way, …`
        if (($found = self::whenDoneThisWay($text)) !== null) {
            return $found;
        }
        if (! preg_match('/^((?:.+?\. )??)([^.]+)\. When you do, (.+)$/s', $text, $m)) {
            return null;
        }
        if (preg_match('/^you may discard a card$/i', $m[2])) {
            $then = self::effects("afterwards: {$m[3]}");
            $before = $m[1] === '' ? [] : self::effects($m[1]);

            return $then === null || $before === null ? null : [...$before, ['type' => 'pay', 'cost' => 'discard', 'then' => $then]];
        }
        // `Tap any number of untapped creatures you control. When you do, …`: none is as good as not doing it.
        if (preg_match('/^(?:tap|exile|discard|sacrifice|reveal) (?:any number of|one or more) (?!target)/i', $m[2]) && ! str_contains($m[2], ' and ') && ! str_contains($m[2], ', ')) {
            $m[2] = 'you may '.lcfirst($m[2]);
        }
        if (preg_match('/^you may /i', $m[2]) && ($found = self::costedEffects("{$m[1]}{$m[2]}. If you do, afterwards: {$m[3]}")) !== null) {
            return $found;
        }
        // `Then if you control exactly thirteen permanents, you may sacrifice CARDNAME. When you do, …`: read with another sentence in its place.
        if (preg_match('/^(?:Then )?(?:if [^,]+, )?you may /i', $m[2]) && ! preg_match('/\bdraws? /', $m[2])
            && ($first = self::effects("{$m[1]}{$m[2]}. If you do, draw a card.")) !== null && ($then = self::effects("afterwards: {$m[3]}")) !== null) {
            $last = array_key_last($first);
            $does = $first[$last]['then'] ?? [];
            if (array_pop($does) === ['type' => 'draw', 'amount' => 1]) {
                $says = isset($first[$last]['text']) ? ['text' => str_replace('If you do, draw a card', 'When you do, '.rtrim($m[3], '.'), $first[$last]['text'])] : [];
                $first[$last] = $says + ['then' => [...$does, ...$then]] + $first[$last];

                return $first;
            }

            return null;
        }
        if (preg_match('/^you may /i', $m[2])) {
            return null;
        }
        $first = self::effects("{$m[1]}{$m[2]}.") ?? self::effects("doing {$m[1]}{$m[2]}.");
        $last = $first === null ? [] : $first[array_key_last($first)];
        $alone = count($aimed = array_column($first ?? [], 'target')) === 1 && $aimed[0][0] !== '?';
        // `Return target creature card … to the battlefield. When you do, it fights …`: what the first part was done to.
        $fighter = $alone && isset($last['target']) && preg_match('/^(?:it|that creature) (?=fights )/', $m[3]) ? self::effects((string) preg_replace('/^(?:it|that creature)/', 'THATONE', $m[3])) : null;
        $createdActor = ($last['type'] ?? null) === 'token' && preg_match('/^(?:it|that token) (?=fights |deals )/', $m[3]) === 1;
        $then = $fighter === null ? self::effects("afterwards: {$m[3]}") : [['type' => 'reflexive', 'sameTarget' => true, 'text' => ucfirst($m[3]), 'effects' => array_map(fn (array $effect) => array_diff_key($effect, ['entering' => true]), $fighter)]];
        if ($createdActor && $then !== null) {
            $then[0]['createdActor'] = true;
        }
        // `Exile another card from a graveyard. When you do, …`: only if there was one.
        if ($then !== null && ($last['type'] ?? null) === 'top' && $last['how'] === 'grave' && count($last['acts']) === 1 && ($did = ['exile' => 'exiled', 'hand' => 'back', 'battlefield' => 'back'][$last['acts'][0]['to'] ?? ''] ?? null) !== null) {
            return [...$first, ['ifCondition' => "counts 1 did {$did} {any}"] + $then[0]];
        }
        // `Remove that many +1/+1 counters from CARDNAME. When you do, …`: only if there were any.
        if ($then !== null && ($last['type'] ?? null) === 'remove_counters' && ($last['self'] ?? false) && ! isset($last['ifCondition']) && ($did = self::doneCondition('done: removed')) !== null) {
            return [...$first, ['ifCondition' => $did] + $then[0]];
        }
        // With one target, nothing at all happens when that is gone.
        $does = ['mill', 'token', 'surveil', 'scry', 'amass', 'counters', 'draw', 'sacrifice', 'add_mana', 'earthbend', ...$alone ? ['exile', 'attach', 'attach_to', 'reanimate'] : []];
        if ($then === null || ! in_array($last['type'] ?? null, $does, true) || isset($last['target']) && in_array($last['type'], ['counters', 'sacrifice'], true)) {
            return null;
        }

        return [...$first, ($last['type'] === 'sacrifice' ? ['once' => 'sacrificed'] : []) + $then[0]];
    }

    /**
     * `Return target creature card … to the battlefield. If …, that creature
     * enters with two additional +1/+1 counters on it.`: with them under the
     * condition, without them otherwise.
     *
     * @param string  $sentence
     * @param array[] $effects  What came before.
     *
     * @return array[]|null All of them.
     */
    private static function returnedWithMore(string $sentence, array $effects): ?array
    {
        $last = $effects[array_key_last($effects) ?? -1] ?? null;
        if (($last['type'] ?? null) !== 'reanimate' || ! isset($last['target']) || isset($last['distinctTargets']) || isset($last['ifCondition']) || isset($last['counters']) || count(array_column($effects, 'target')) !== 1
            || ! preg_match('/^(?:If (?<if>[^,]+), )?(?:it|that creature|that permanent) enters with (?<n>\w+) additional (?<kind>\S+) counters? on it(?: if (?<also>[^,]+))?$/i', $sentence, $m) || ! is_int($n = self::amount($m['n']))) {
            return null;
        }
        $said = ($m['also'] ?? '') !== '' ? $m['also'] : $m['if'];
        $more = ['counters' => [$m['kind'] => $n]];
        if ($said === '') {
            return [...array_slice($effects, 0, -1), $more + $last];
        }
        $if = ($m['also'] ?? '') !== '' && $m['if'] !== '' ? null : self::condition(substr(self::askingAbout("If {$said}", 'prior'), 3));

        return $if === null ? null : [
            ...array_slice($effects, 0, -1),
            ['ifCondition' => 'ELSE '.str_replace('prior {', 'aimed {', $if)] + $last,
            ['ifCondition' => $if, 'sameTarget' => true] + $more + array_diff_key($last, ['target' => true]),
        ];
    }

    /**
     * What is done to the first of two targets, `the creature you control`,
     * after `Target creature you control fights target creature you don't
     * control.` It has `first`; see {@see Game::resolve()}.
     *
     * @param string  $sentence
     * @param array[] $effects  What came before.
     *
     * @return array[]|null
     */
    private static function aboutTheFirst(string $sentence, array $effects): ?array
    {
        $aims = array_map(fn (string $kind) => $kind === 'creature&opp&'.Selector::THEIRS_TO_CHOOSE ? 'creature_opponent' : $kind, array_column($effects, 'target'));
        // `Then those creatures fight each other.`, `Each of those creatures deals damage equal to its power to the other.`
        if (count($aims) === 2 && array_diff($aims, self::CREATURE_KINDS) === [] && array_column($effects, 'type')[0] === 'chosen'
            && preg_match('/^(?:Then )?(?:(?:those creatures|they) fight each other|each of those creatures deals damage equal to its (?<stat>power|toughness) to the other)$/i', $sentence, $m)) {
            return [['type' => 'fight', 'with' => 'first', 'mutual' => true, 'sameTarget' => true] + (isset($m['stat']) ? ['stat' => $m['stat']] : [])];
        }
        // `Put a +1/+1 counter on the creature you control if the gift was promised.`
        if (preg_match('/^(.+) if the gift was promised$/', $sentence, $m)) {
            return ($found = self::aboutTheFirst($m[1], $effects)) === null ? null : array_map(fn (array $effect) => $effect + ['kicked' => true], $found);
        }
        if (count($aims) !== 2 || $aims[0] !== 'creature_you_control' || $aims[1] === $aims[0] || ! preg_match('/\bthe creature you control\b/i', $sentence)) {
            return null;
        }
        // `The creature you control deals damage equal to its power to the creature an opponent controls.`
        if (preg_match("/^The creature you control deals damage equal to its power to the creature (?:an opponent controls|you don't control)$/", $sentence)) {
            return [['type' => 'damage', 'amount' => 1, 'with' => 'first', 'sameTarget' => true]];
        }
        if (preg_match('/^sacrifice the creature you control$/i', $sentence)) {
            return [['type' => 'sacrifice', 'sameTarget' => true, 'first' => true, 'ifYours' => true]];
        }
        $found = self::effects('Choose target creature you control. '.ucfirst((string) preg_replace('/\bthe creature you control\b/i', 'that creature', $sentence)).'.');
        if (($found[0]['type'] ?? null) !== 'chosen' || count($found) < 2 || count(array_column($found, 'target')) > 1) {
            return null;
        }

        return array_map(fn (array $effect) => ($effect['sameTarget'] ?? false) || str_contains($effect['ifCondition'] ?? '', 'prior ') ? $effect + ['first' => true] : $effect, array_slice($found, 1));
    }

    /**
     * `It gets -1/-1 until end of turn for each Desert you control.`, after
     * one target creature: read as it would be of a target of its own.
     *
     * @param string  $sentence
     * @param array[] $effects  What came before.
     *
     * @return array[]|null
     */
    private static function getsToo(string $sentence, array $effects): ?array
    {
        $aimed = array_column($effects, 'target');
        if (count($aimed) !== 1 || ! in_array(ltrim($aimed[0], '?'), self::CREATURE_KINDS, true) || ! preg_match('/^(?<until>Until end of turn, )?(?:it|that creature) (?<does>(?:gets [+-]|gains (?!control|life|\w+ life))(?!.*\b(?:it|its|that)\b).+)$/i', $sentence, $m)) {
            return null;
        }
        $found = self::sentenceEffects("Target creature {$m['does']}".($m['until'] === '' ? '' : ' until end of turn'));

        return $found === null || count($found) !== 1 || $found[0]['type'] !== 'pump' || ($found[0]['target'] ?? null) !== 'creature' ? null : [['sameTarget' => true] + array_diff_key($found[0], ['target' => true])];
    }

    /**
     * `Counter that spell unless its controller pays {1} for each {E} paid this
     * way.`, after `Choose target spell.`: read as it would be of a target of its own.
     *
     * @param string  $sentence
     * @param array[] $effects  What came before.
     *
     * @return array[]|null
     */
    private static function countersThat(string $sentence, array $effects): ?array
    {
        $aimed = array_column($effects, 'target');
        if (count($aimed) !== 1 || ! preg_match('/^(?:spell|onstack)\b/', $aimed[0]) || ! preg_match('/^(?<if>If [^,]+, )?counter (?:that spell|it)\b(?<more>.*)$/i', $sentence, $m)) {
            return null;
        }
        $found = self::sentenceEffects($m['if'].($m['if'] === '' ? 'Counter' : 'counter')." target spell{$m['more']}");

        return $found === null || count($found) !== 1 || $found[0]['type'] !== 'counter' ? null : [['sameTarget' => true] + array_diff_key($found[0], ['target' => true])];
    }

    /** Reads a text for {@see effects()}. */
    private static function readEffects(string $text): ?array
    {
        if (trim($text) === 'If any source you control would deal damage to a permanent or player this turn, it deals double that damage to that permanent or player instead.') {
            return [['type' => 'double_damage_turn']];
        }
        // `For each blocking creature, flip a coin. If you win the flip, prevent all combat damage that would be dealt by that creature this turn.` (Fighting Chance)
        if (preg_match('/^For each ([^.,]+), flip a coin\. If you win the flip, (.+)$/i', trim($text), $fc)
            && ($fcRead = ObjectText::read($fc[1])) !== null && $fcRead['rest'] === '') {
            $then = self::effects('Target creature gets +0/+0 until end of turn. '.ucfirst(rtrim($fc[2], '.')).'.');
            if ($then !== null && count($then) >= 2) {
                $perWin = array_slice($then, 1);
                if (array_filter($perWin, fn (array $e) => isset($e['target'])) === []) {
                    return [
                        ['type' => 'flip', 'all' => $fcRead['selector']],
                        ['type' => 'each_done', 'did' => 'did heads {any}', 'effects' => $perWin],
                    ];
                }
            }
        }
        // `Look at the top card of your library. You may put that card into your graveyard.`: surveil 1 in all but name, so no `Whenever you surveil` triggers.
        if (preg_match('/^[Ll]ook at the top card of your library\. You may put (?:that card|it) into your graveyard\.?$/', trim($text))) {
            return [['type' => 'surveil', 'amount' => 1, 'quiet' => true]];
        }
        $effects = [];
        $sentences = self::sentences($text);
        $said = [];
        foreach ($sentences as $index => $sentence) {
            $said[] = [$sentence, count($effects)];
            if (self::modifies($sentence, $effects)) {
                continue;
            }
            if (($chosen = self::doneToChosenOne($sentence, array_slice($sentences, $index + 1))) !== null) {
                return [...$effects, ...$chosen];
            }
            if (($chosen = self::chosenOnes($sentence, array_slice($sentences, $index + 1)) ?? self::untapsMine($sentence, array_slice($sentences, $index + 1))) !== null) {
                return [...$effects, ...$chosen];
            }
            $following = isset($sentences[$index + 1]);
            // `If you discard a creature card this way, … equal to that card's power`: the card that was discarded.
            if (preg_match('/^If .+? (discard|sacrifice|exile|mill|return)(?:s|e?d)?\b[^,]* this way, .*\bthat card\'s /', $sentence, $it)) {
                $sentence = str_replace("that card's ", 'the '.['discard' => 'discarded', 'sacrifice' => 'sacrificed', 'exile' => 'exiled', 'mill' => 'milled', 'return' => 'returned'][$it[1]]." card's ", $sentence);
            }
            // `Whenever CARDNAME attacks, prevent all damage that would be dealt to it this turn.`: with nothing else it could be.
            if (preg_match('/^(prevent .+ (?:to|by) )it\b(.*)$/i', $sentence, $it) && array_filter($effects, fn (array $effect) => isset($effect['target'])) === []) {
                $sentence = "{$it[1]}CARDNAME{$it[2]}";
            }
            if (self::isAboutTop($sentence, $effects)) {
                return null;
            }
            // In an ability, "it" at the start means the card itself: "When CARDNAME enters, it deals 4 damage …".
            // `CARDNAME deals 2 damage to any target. CARDNAME deals 1 damage to any other target.`: than the first.
            $reads = array_column($effects, 'target') === [] ? $sentence : (string) preg_replace(['/ any other target$/', '/ each of up to (\w+) other targets$/'], [' any target', ' each of up to $1 targets'], $sentence);
            $found = self::fights($reads, $effects) ?? self::sentenceEffects(preg_replace('/^it /', 'CARDNAME ', $reads));
            // `You may return target creature card … to the battlefield. It gains haste.`: with more about the target than the choice holds, choosing it is choosing to.
            if (($found === null || $following && self::isFreeChoice($found[0]) && isset($found[0]['target'])) && preg_match('/^you may ((?:return|exile|tap|untap|destroy) (?:up to one )?(?:another )?target .+)$/i', $sentence, $may)) {
                $found = self::sentenceEffects(ucfirst($may[1]));
                // Of two targets, neither is the choice.
                $found = count(array_column($found ?? [], 'target')) > 1 ? null : $found;
            }
            // `Then create a Food token.`: after what the sentence before does, as always.
            if ($found === null && $effects !== [] && str_starts_with($sentence, 'Then ')) {
                $found = self::sentenceEffects(ucfirst(substr($sentence, 5)));
            }
            // `Put a +1/+1 counter on CARDNAME. It gains flying until end of turn.`: still about CARDNAME.
            if ($found === null && ($effects[array_key_last($effects) ?? -1]['self'] ?? false) && ($about = (string) preg_replace(['/^(Then )?(?:it|he|she|they) (?=\w)/i', '/\b(on|from) (?:it|him|her|them)$/'], ['CARDNAME ', '$1 CARDNAME'], $sentence)) !== $sentence) {
                $found = self::sentenceEffects((string) preg_replace('/^CARDNAME (gain|get|have|become)(?= )/', 'CARDNAME $1s', $about));
            }
            if ($effects !== []) {
                $found ??= self::aboutTheirPlayer($sentence, $effects, $sentences[$index - 1] ?? '')
                    ?? (($many = self::thatManyDone($sentence, $sentences[$index - 1] ?? '')) === null ? null : self::sentenceEffects($many));
            }
            // `Then if CARDNAME has three or more counters on it, transform it.`
            if ($found === null && $effects !== [] && array_column($effects, 'target') === [] && preg_match('/^((?:Then )?if CARDNAME [^,]+, )(.+)$/i', $sentence, $if) && ($itself = (string) preg_replace('/\bit\b/', 'CARDNAME', $if[2])) !== $if[2]) {
                $found = self::sentenceEffects(ucfirst((string) preg_replace('/^Then /', '', $if[1])).$itself);
            }
            if ($found === null && ($whole = self::insteadUnder($sentence, array_slice($said, 0, -1), $effects)) !== null) {
                $effects = $whole;
                continue;
            }
            if ($found === null && ($whole = self::returnedWithMore($sentence, $effects)) !== null) {
                $effects = $whole;
                continue;
            }
            $found ??= self::targetOfTheirs($sentence, $effects) ?? self::underPrior($sentence, array_slice($sentences, 0, $index), $effects) ?? self::aboutTheFirst($sentence, $effects);
            // `Choose target creature card in your graveyard. … Return it to the battlefield.`
            $found ??= self::withThatCard($sentence, $effects) ?? self::attachesThat($sentence, $effects) ?? self::aboutThose($sentence, $effects) ?? self::doneToThat($sentence, array_slice($sentences, 0, $index), $effects) ?? self::getsToo($sentence, $effects) ?? self::countersThat($sentence, $effects);
            $found ??= self::doneToEvery($sentence);
            if ($found === null) {
                // `It gains flying and you gain 2 life.`: each part after what was said before; see CompoundText.
                foreach ($effects === [] ? [] : self::takenApart($sentence) as $apart) {
                    $said = [...array_slice($sentences, 0, $index), $apart, ...array_slice($sentences, $index + 1)];
                    if (($read = self::effects(implode('. ', $said).'.')) !== null && ! self::losesTrack($text, $read)) {
                        return $read;
                    }
                }

                return null;
            }
            // `If it's a Spacecraft, put ten counters on it. If you do, …`: under the same condition.
            if (str_starts_with($sentence, 'If you do, ') && isset($effects[array_key_last($effects) ?? -1]['ifCondition'])) {
                $found = array_map(fn (array $effect) => $effect + ['ifCondition' => $effects[array_key_last($effects)]['ifCondition']], $found);
            }
            $effects = self::notTheSame($sentence, $effects, [...$effects, ...self::sparing($sentence, $effects, $found)]);
        }

        foreach ($effects as $index => $effect) {
            // `That player may search their library …`: nothing says who.
            if ($effect['type'] === 'find' && ($effect['sameTarget'] ?? false) && array_column(array_slice($effects, 0, $index), 'target') === []) {
                return null;
            }
            // What follows a choice about its target would happen without it, too.
            if (self::isFreeChoice($effect) && array_filter(array_slice($effects, $index + 1), fn (array $after) => $after['sameTarget'] ?? false) !== []) {
                return null;
            }
        }

        return $effects === [] ? null : self::pointed($effects);
    }

    /**
     * The cards a phrase like `creature or land`, `Dwarf or Equipment` or
     * `nonland permanent` names, as a filter for {@see Game::matchesFilter()}:
     * kinds joined by `|`, subtypes as `sub:Dwarf`.
     *
     * @param string $words
     *
     * @return string|null
     */
    private static function cardFilter(string $words): ?string
    {
        // Clay-Fired Bricks requires both a Basic supertype and the Plains subtype.
        // Keep mixed subtype alternatives unread until their grouping is supported.
        if ($words === 'basic Plains') {
            return 'basic_land&sub:Plains';
        }
        $kinds = [
            'creature' => 'creature', 'land' => 'land', 'artifact' => 'artifact', 'enchantment' => 'enchantment', 'instant' => 'instant',
            'sorcery' => 'sorcery', 'planeswalker' => 'planeswalker', 'permanent' => 'permanent', 'nonland' => 'nonland',
            'noncreature' => 'noncreature', 'nonland permanent' => 'nonland_permanent', 'battle' => 'battle', 'colorless' => 'colorless',
        ];
        $pieces = [];
        foreach (preg_split('/,? or |, /', $words) as $piece) {
            if (isset($kinds[$piece])) {
                $pieces[] = $kinds[$piece];
            } elseif (preg_match('/^[A-Z][a-z]+$/', $piece)) {
                $pieces[] = "sub:{$piece}";
            } else {
                return null;
            }
        }

        return implode('|', $pieces);
    }

    /**
     * Expand one target clause, retaining its distinct-target boundary.
     *
     * @param array $effect
     * @param int   $count
     *
     * @return array[]
     */
    private static function repeatedTargets(array $effect, int $count): array
    {
        $effects = array_fill(0, $count, $effect);
        // One occurrence of "target" chooses distinct objects, unlike separate clauses.
        $effects[0]['distinctTargets'] = $count;

        return $effects;
    }

    /**
     * `Two target creatures gain flying`, `CARDNAME deals 2 damage to each of
     * up to three targets`: as what is done to one of them, for each.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function manyTargets(string $sentence): ?array
    {
        if (preg_match('/^(?<does>.+ damage to )each of (?<upTo>up to )?(?<n>two|three|four|five|six) (?<what>targets|(?:other )?target .+)$/i', $sentence, $m)) {
            // Some of them can be left out; without `up to`, none can.
            $found = $m['what'] === 'targets' ? self::sentenceEffects("{$m['does']}any target") : self::sentenceEffects("{$m['does']}up to one ".preg_replace('/s$/', '', $m['what']));
            $found = $found === null || count($found) !== 1 || ! isset($found[0]['target']) ? null : self::repeatedTargets(['target' => '?'.ltrim($found[0]['target'], '?')] + $found[0], (int) self::amount($m['n']));
        } elseif (preg_match('/^(?<n>two|three|four|five|six|seven|eight) (?<what>(?:other )?target .+)$/i', $sentence, $m)) {
            $found = self::sentenceEffects("Up to {$m['n']} {$m['what']}");
        }

        return isset($found) ? array_map(fn (array $effect) => ($m['upTo'] ?? '') !== '' || ! isset($effect['target']) ? $effect : ['target' => ltrim($effect['target'], '?')] + $effect, $found) : null;
    }

    /**
     * What one sentence does: as it is, or as something its controller may do.
     *
     * @param string $sentence Without its period.
     *
     * @return array[]|null
     */
    private static function sentenceEffects(string $sentence): ?array
    {
        $sentence = (string) preg_replace('/\b([Dd]iscards?) all the cards in (your|their) hand\b/', '$1 $2 hand', $sentence);
        $sentence = self::sayingWhatIsPaid($sentence);
        // `Target unblocked attacking creature becomes blocked.`, `Attacking creatures become blocked.`
        if (preg_match('/^(?<who>(?:up to one )?target .+) becomes blocked$/i', $sentence, $m) && isset(self::TARGETS[strtolower($m['who'])])) {
            return [['type' => 'stop', 'target' => self::TARGETS[strtolower($m['who'])]]];
        }
        if (preg_match('/^(?<who>[^,.]*\battacking creatures) become blocked$/i', $sentence, $m) && ! str_contains($m['who'], 'target') && ($group = self::whichPermanents(lcfirst($m['who']))) !== null) {
            return [['type' => 'stop', 'all' => $group]];
        }
        if ((str_contains($sentence, 'huffle') || str_contains($sentence, 'on the bottom of')) && ($shuffled = self::shufflesIn((string) preg_replace('/^[Tt]hen /', '', $sentence))) !== null) {
            return $shuffled;
        }
        // `Draw a card and you gain 2 life unless …`: neither of them, then.
        if (preg_match(self::UNLESS_PAYS, $sentence, $m) && str_contains($m['does'], ' and ')) {
            return self::unlessPaid($sentence);
        }
        // Evangelize: `Gain control of target creature of an opponent's choice they control.`: only who chooses it differs.
        if (substr_count($sentence, " of an opponent's choice they control") === 1 && preg_match("/\\btarget [^.,\"]* of an opponent's choice they control\\b/", $sentence)) {
            $found = self::sentenceEffects(str_replace(" of an opponent's choice they control", ' an opponent controls', $sentence)) ?? [];
            $theirs = array_keys(array_filter($found, fn (array $effect) => in_array('opp', explode('&', Selector::KINDS[$effect['target'] ?? ''] ?? $effect['target'] ?? ''), true)));
            if (count($theirs) !== 1) {
                return null;
            }
            $kind = $found[$theirs[0]]['target'];
            $found[$theirs[0]]['target'] = (Selector::KINDS[$kind] ?? $kind).'&'.Selector::THEIRS_TO_CHOOSE;

            return $found;
        }
        // `You may return up to two target creatures …`: one choice, not one for each.
        $several = preg_match('/^you may (?!have ).*\bup to \w+ (?:other )?target /i', $sentence) === 1;

        return self::byGiver($sentence) ?? self::findingNamesakes($sentence) ?? self::byChance($sentence) ?? self::turnsCounted($sentence) ?? self::severalPlayers($sentence) ?? self::attaches($sentence) ?? self::choosingSentence($sentence) ?? ($several ? self::optionalSentence($sentence) : null) ?? self::plainSentence($sentence) ?? self::optionalSentence($sentence) ?? self::unlessPaid($sentence) ?? self::endowsNow($sentence) ?? self::groupOfPlayer($sentence) ?? self::byEachOfThem($sentence) ?? self::oneOrTwo($sentence) ?? self::doublesPower($sentence) ?? self::eachWho($sentence);
    }

    /** `Double target creature's power and toughness until end of turn.`: read as what gives +1/+1, of which each gets as much as it has. */
    private static function doublesPower(string $sentence): ?array
    {
        $what = 'power and toughness|power|toughness';
        if (! preg_match("/^(?<first>until end of turn, )?(?<much>double|triple) (?:the (?<a>{$what}) of (?<of>(?:(?! until end of turn| and it gains ).)+)|(?<whose>.+?)(?:'s|(?<=s)') (?<b>{$what}))(?<and> and it gains .+?)?(?<last> until end of turn)?$/i", $sentence, $m)
            || ($m['first'] !== '') === (($m['last'] ?? '') !== '')) {
            return null;
        }
        [$who, $double] = $m['of'] !== '' ? [$m['of'], $m['a']] : [$m['whose'], $m['b']];
        $found = self::sentenceEffects(ucfirst($who).' gets +1/+1'.str_replace(' and it gains ', ' and gains ', $m['and'] ?? '').' until end of turn');
        if ($found === null || count($found) !== 1 || $found[0]['type'] !== 'pump' || [$found[0]['power'], $found[0]['toughness']] !== [1, 1]) {
            return null;
        }

        return [['double' => explode(' and ', $double)] + (strtolower($m['much']) === 'triple' ? ['tripled' => true] : []) + ['power' => 0, 'toughness' => 0] + $found[0]];
    }

    /** `One or two target creatures each get +2/+1 until end of turn.`: as up to two, but the first has to be chosen. */
    private static function oneOrTwo(string $sentence): ?array
    {
        if (! preg_match('/\b([Oo])ne or two (?=(?:other )?target)/', $sentence, $m) || str_contains($sentence, ' among ')) {
            return null;
        }
        $found = self::sentenceEffects(str_replace($m[0], $m[1] === 'O' ? 'Up to two ' : 'up to two ', $sentence));
        $aimed = array_filter($found ?? [], fn (array $effect) => str_starts_with($effect['target'] ?? '', '?'));
        if (count($aimed) !== 2) {
            return null;
        }
        $found[array_key_first($aimed)]['target'] = substr($aimed[array_key_first($aimed)]['target'], 1);

        return $found;
    }

    /** Whether an effect is something its controller may do for nothing. */
    private static function isFreeChoice(array $effect): bool
    {
        return $effect['type'] === 'optional_cost' && $effect['items'] === [] && $effect['mana'] === '';
    }

    /**
     * `You may untap CARDNAME.`, `You may have target creature get -1/-1 until
     * end of turn.`: a choice as it resolves, with nothing to pay.
     */
    private static function optionalSentence(string $sentence): ?array
    {
        if (! preg_match('/^you may (.+)$/i', $sentence, $m)) {
            return null;
        }
        // `You may return up to two target creatures to their owners' hands.`: choosing no target is choosing not to.
        if (preg_match('/\bup to \w+ (?:other )?target /', $m[1]) && ! str_starts_with($m[1], 'have ')) {
            return self::plainSentence(ucfirst($m[1]));
        }
        // Which one "it" is depends on what the ability is about; see TriggerText::triggerBody().
        // `You may draw a card at the beginning of the next turn's upkeep.`: chosen then, not now.
        if (preg_match('/^\w+ (?:it\b|that creature\b|that permanent face )| at the beginning of /', $m[1])) {
            return null;
        }
        $then = null;
        if (preg_match("/^have (.+?)'s base (power and toughness|power|toughness) become (.+)$/", $m[1], $have)) {
            $then = self::plainSentence(ucfirst($have[1])." has base {$have[2]} {$have[3]}");
        } elseif (preg_match('/^have (two target players exchange life totals)$/', $m[1], $have)) {
            $then = self::plainSentence(ucfirst($have[1]));
        } elseif (preg_match('/^have (.+?) (deal|gain|lose|draw|get|fight|discard|mill|become|explore|connive)\b(.*)$/', $m[1], $have)) {
            // `Target creature gets …`, or `Creatures you control get …`.
            $who = ucfirst($have[1]);
            $then = self::plainSentence("{$who} {$have[2]}s".str_replace(' and gain ', ' and gains ', $have[3])) ?? self::plainSentence("{$who} {$have[2]}{$have[3]}");
        } elseif (! preg_match('/^(?:have|pay|cast|play|search|choose|look) /', $m[1])) {
            $then = self::attaches(ucfirst($m[1])) ?? self::plainSentence(ucfirst($m[1])) ?? ($m[1] === 'shuffle your library' ? self::sentenceEffects('Shuffle your library') : null) ?? self::plainSentence('You '.$m[1]);
        }
        // `You may attach target Equipment you control to target creature you control.`, `You may exchange control of …`: both are chosen first.
        if (count($then ?? []) === 2 && $then[0]['type'] === 'chosen' && in_array($then[1]['type'], ['attach', 'exchange', 'swap_life', 'control'], true)) {
            return self::optionalPair('You may '.$m[1], $then);
        }
        // `You may tap two target permanents.`: both of them, or neither.
        if (count($then ?? []) === 2 && in_array($then[0]['type'], ['tap', 'untap'], true) && $then[0] == $then[1] + ['distinctTargets' => 2] && isset($then[1]['target'])) {
            $does = ['type' => $then[0]['type'], 'sameTarget' => true];

            return [
                ['type' => 'chosen', 'target' => $then[0]['target'], 'distinctTargets' => 2],
                ['type' => 'optional_cost', 'text' => 'You may '.$m[1], 'mana' => '', 'items' => [], 'with' => 'previous', 'then' => [$does, $does], 'target' => $then[1]['target']],
            ];
        }
        $aimed = array_column($then ?? [], 'target');
        if ($then === null || count($aimed) > 1 || in_array('optional_cost', array_column($then, 'type'), true)) {
            return null;
        }

        return [['type' => 'optional_cost', 'text' => 'You may '.$m[1], 'mana' => '', 'items' => [], 'then' => $then] + ($aimed === [] ? [] : ['target' => $aimed[0]])];
    }

    /** What a player may do to a second target with the first, both chosen before they are asked. */
    private static function optionalPair(string $text, array $then): array
    {
        return [$then[0], ['type' => 'optional_cost', 'text' => $text, 'mana' => '', 'items' => [], 'with' => 'previous', 'then' => array_slice($then, 1), 'target' => $then[1]['target']]];
    }

    /** `You may exile target creature. If you do, you gain 2 life.`: one thing to do or not to do. */
    private static function optionalTarget(string $text): ?array
    {
        // `You may have target opponent gain control of target permanent you control. If you do, …`
        $said = (string) preg_replace('/^you may have (target (?:opponent|player)) gain (?=control of target )/i', 'You may $1 gains ', $text);
        // `You may transform CARDNAME. If you do, attach it to target creature …`: chosen before that is decided, too.
        if (! preg_match('/^you may ((?!have )[^.]*\btarget\b[^.]*|transform CARDNAME)\. If you do, (.+)$/is', $said, $m)
            || ($then = self::effects(ucfirst($m[1]).'. '.ucfirst($m[2]))) === null
            || ($aimed = array_column($then, 'target')) === []) {
            return null;
        }
        if (count($aimed) === 2 && $then[0]['type'] === 'chosen' && isset($then[1]['target']) && in_array($then[1]['type'], ['exchange', 'control'], true)) {
            return self::optionalPair(ucfirst(rtrim($text, '.')), $then);
        }
        if (count($aimed) !== 1) {
            return null;
        }

        return [['type' => 'optional_cost', 'text' => ucfirst(rtrim($text, '.')), 'mana' => '', 'items' => [], 'then' => $then, 'target' => $aimed[0]]];
    }

    /**
     * One sentence as effects: one, or two joined by `, then` (`Draw two
     * cards, then discard a card`).
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function plainSentence(string $sentence): ?array
    {
        // `You get an emblem with "…" and "…"`: before anything splits it; see CommandText.
        if (($given = self::commandEffects($sentence)) !== null) {
            return $given;
        }
        // `Two target players exchange life totals.`
        if (preg_match('/^two target players exchange life totals$/i', $sentence)) {
            return [['type' => 'chosen', 'target' => 'player', 'distinctTargets' => 2], ['type' => 'swap_life', 'target' => 'player', 'with' => 'previous']];
        }
        // `Create a 1/1 green Snake creature token, a 2/2 green Wolf creature token, and …`: before anything splits it; see TokenText.
        if (($tokens = self::createdTokens($sentence)) !== null) {
            return $tokens;
        }
        // `Prevent all damage that would be dealt to you this turn.`, unless one of the effects below says it; see PreventText.
        if (preg_match('/^(?:prevent|the next time|until your next turn, (?:prevent|all)|(?:combat )?damage|each time|(?:all|the next \w+) (?:(?:non)?combat )?damage|if .+ would (?:deal|be dealt) .*damage\b.* instead\b|if .*damage would be dealt\b.* instead\b)(?: |$)/i', $sentence) && self::effect($sentence) === null && ($barriers = self::barriers($sentence)) !== null) {
            return $barriers;
        }
        // `Search your library for up to two Forest cards, put them onto the battlefield tapped, then shuffle.`, after something else or not; see SearchText.
        if (preg_match('/\bsearch(?:es)? /i', $sentence) && self::effect($sentence) === null && ($searching = self::searchEffects($sentence)) !== null) {
            return $searching;
        }
        if (($pile = self::pileFaceDown($sentence)) !== null) {
            return $pile;
        }
        // `Look at the top four cards of your library. Put one of them into your hand and the rest into your graveyard.`; see TopText.
        if (preg_match('/\b(?:top|cards from the top) of |\bthe (?:top|bottom) |^separate all |^take the (?:(?:found|exiled|aimed) cards|cards they own )|\bseparates? those cards into two piles|\b(?:return|put) (?!target).+ (?:from (?:your|a) graveyard|(?:put into (?:your|a) graveyard|discarded) this way|from among|milled this way) |\bexile (?!target|all ).+ from (?:a|an opponent\'s) graveyard$|\blook at (?:your graveyard|a graveyard|an opponent\'s graveyard|other cards in|the milled cards)|\b(?:look at|reveals?) .*\bhand\b/i', $sentence) && self::effect($sentence) === null && ($top = self::topEffects($sentence)) !== null) {
            return $top;
        }
        // `Target opponent exiles a card from their hand.`: chosen and moved as a discard is.
        if (preg_match('/^(.+? )?exiles? (an?|\w+) (cards?) from (?:their|your) hand$/i', $sentence, $m) && ($exiled = self::sentenceEffects(ucfirst($m[1].($m[1] === '' ? 'discard' : 'discards')." {$m[2]} {$m[3]}"))) !== null
            && count($exiled) === 1 && $exiled[0]['type'] === 'discard' && ! isset($exiled[0]['draw'])) {
            return [$exiled[0] + ['exile' => true]];
        }
        // `You may play that card this turn.`, `You may cast target instant card from your graveyard without paying its mana cost.`; see PlayText.
        // `Target Mount you control becomes saddled until end of turn.`: whichever creature could gain a keyword.
        if (preg_match('/^(?<who>[^,.]+) becomes saddled until end of turn$/i', $sentence, $m) && ($gains = self::sentenceEffects("{$m['who']} gains vigilance until end of turn")) !== null && count($gains) === 1 && $gains[0]['type'] === 'pump') {
            return [['type' => 'saddled'] + array_diff_key($gains[0], ['power' => true, 'toughness' => true, 'keywords' => true])];
        }
        // `Draw three cards and reveal them.`
        if (preg_match('/^(draw \w+ cards?) and reveal (?:it|them)$/i', $sentence, $m) && ($draw = self::effects("{$m[1]}.")) !== null) {
            return [['shows' => true] + $draw[0]];
        }
        // `you may exile an instant card with mana value 2 or less from your hand`
        if (preg_match('/^you may (exile an? [^.]*?\bcard(?: with [^.]+)? from your hand)$/i', $sentence, $m) && ($cost = self::costOf($m[1])) !== null && count($cost['items']) === 1 && $cost['mana'] === '') {
            return [['type' => 'optional_cost', 'text' => 'You may '.$m[1], 'mana' => '', 'items' => $cost['items'], 'then' => []]];
        }
        if (preg_match('/ may (?:play|cast) |^cast any number of /i', $sentence) && ($plays = self::playEffects($sentence)) !== null) {
            return $plays;
        }
        // `Until end of turn, target creature gets +1/+0 and gains trample.`: most cards say it at the end.
        if (preg_match('/^until end of turn, (?!it becomes a copy)(.+)$/i', $sentence, $m) && ($found = self::sentenceEffects(ucfirst((string) preg_replace('/^it /', 'CARDNAME ', $m[1])).' until end of turn')) !== null) {
            return $found;
        }
        // `CARDNAME deals X damage to each creature and each player, where X is …`: one X for both, before anything splits them.
        if (preg_match('/ X .*(?: and |, then ).*, where X is /', $sentence) && ($counted = self::countedEffects($sentence)) !== null) {
            return $counted;
        }
        // `… for each creature you control with a +1/+1 counter on it.`: read as `for each creature you control`, then narrowed; see Game::countYours().
        if (preg_match('/^(.+ for each creature you control) with an? \+1\/\+1 counter on it$/', $sentence, $m) && ($found = self::sentenceEffects($m[1])) !== null
            && count($found) === 1 && ($found[0]['per'] ?? null) === 'yours:creature') {
            return [['per' => 'yours:countered creature'] + $found[0]];
        }
        // `Draw a card and lose 1 life.`: as `You draw a card and you lose 1 life.`
        if (preg_match('/^[Dd]raw (\w+ cards?) and lose (\w+) life$/', $sentence, $m)) {
            return self::sentenceEffects("You draw {$m[1]} and you lose {$m[2]} life");
        }
        // `You gain 1 life and you scry 1.`: as `You gain 1 life and scry 1.`
        if (preg_match('/^((?:[Yy]ou )?(?:gain|lose) \w+ life) and you (scry|surveil|draw) (.+)$/', $sentence, $m)) {
            return self::sentenceEffects("{$m[1]} and {$m[2]} {$m[3]}");
        }
        // `Each opponent discards a card and loses 2 life.`: one action, then the other, by the same players.
        if (preg_match('/^([Ee]ach (?:opponent|player)) (discards|loses|mills|draws|sacrifices|gains) (.+?) and (discards|loses|mills|draws|sacrifices|gains) (.+)$/', $sentence, $m)
            && ($first = self::sentenceEffects("{$m[1]} {$m[2]} {$m[3]}")) !== null && ($second = self::sentenceEffects("{$m[1]} {$m[4]} {$m[5]}")) !== null) {
            return [...$first, ...$second];
        }
        // Reforge the Soul: `Each player discards their hand, then draws seven cards.`; `Discard your hand, then draw four cards.`
        if (preg_match('/^([Dd]iscard your hand|Each player discards their hand)(?:, then (draws?) (\w+) cards?)?$/', $sentence, $m)
            && (! isset($m[2]) || ($m[2] === 'draw') === ! str_starts_with($m[1], 'Each')) && (! isset($m[3]) || is_int(self::amount($m[3])))) {
            $each = str_starts_with($m[1], 'Each') ? ['each' => 'player'] : [];

            return [['type' => 'discard', 'amount' => 0, 'all' => true] + $each, ...(isset($m[3]) ? [['type' => 'draw', 'amount' => self::amount($m[3])] + $each] : [])];
        }
        // Airbend (TLA): exile the permanent; its owner may cast it for {2} while it stays exiled. See Game's `airbend` effect.
        if (preg_match('/^([Aa])irbend (.+)$/', $sentence, $m) && ($found = self::sentenceEffects(($m[1] === 'A' ? 'E' : 'e')."xile {$m[2]}")) !== null
            && count($found) === 1 && $found[0]['type'] === 'exile' && array_keys($found[0]) === ['type', 'target'] && ! preg_match('/card|spell|player|opponent|^\??any$/', $found[0]['target'])) {
            return [['type' => 'airbend'] + $found[0]];
        }
        if (preg_match('/^([Aa])irbend all other creatures$/', $sentence)) {
            return [['type' => 'each_done', 'did' => 'all creature&other', 'effects' => [['type' => 'airbend', 'sameTarget' => true]]]];
        }
        // `It deals 1 damage to each opponent and each creature your opponents control.`: one damage effect for each group.
        if (preg_match('/^(.+ deals? \w+ damage to) (each (?:(?!\band\b).)+) and (each .+)$/', $sentence, $m)
            && ($first = self::sentenceEffects("{$m[1]} {$m[2]}")) !== null && ($second = self::sentenceEffects("{$m[1]} {$m[3]}")) !== null
            && count($first) === 1 && count($second) === 1 && $first[0]['type'] === 'damage' && $second[0]['type'] === 'damage' && isset($first[0]['each'], $second[0]['each'])) {
            return [$first[0], $second[0]];
        }
        // Lure for a turn: `Target creature must be blocked this turn if able.`, `It must be blocked this turn if able.`
        if (preg_match('/^(.+?) must be blocked this turn if able$/', $sentence, $m) && preg_match('/^(?:[Tt]arget creature(?: you control)?|It|That creature|CARDNAME)$/', $m[1])) {
            return self::sentenceEffects("{$m[1]} gains must be blocked if able until end of turn");
        }
        // `Each creature you control gets +1/+1 until end of turn.`: read as `Creatures you control get …`; `Each creature gets …` as `All creatures get …`; also `… you don't control …`.
        if (preg_match("/^([Ee])ach (other )?creature( you control| your opponents control| you don't control)? (gets|gains) (.+)$/", $sentence, $m) && ($m[2] === '' || $m[3] !== '')) {
            $subject = $m[3] === '' ? 'All creatures' : ($m[2] !== '' ? 'Other creatures' : 'Creatures').$m[3];

            return self::sentenceEffects(($m[1] === 'e' ? lcfirst($subject) : $subject).' '.substr($m[4], 0, -1).' '.$m[5]);
        }
        // `Counter target Aura spell.`: read as `target spell`, then narrowed; see Game::isLegalTarget().
        if (preg_match('/\btarget ([A-Z][a-z]+) spell(?! or| and|,)/', $sentence, $typed) && substr_count($sentence, 'arget ') === 1 && self::subtypeOf($typed[1]) === $typed[1]) {
            $effects = self::sentenceEffects(str_replace($typed[0], 'target spell', $sentence));

            if ($effects !== null && in_array('spell', array_column($effects, 'target'), true)) {
                return array_map(fn (array $effect) => ($effect['target'] ?? null) === 'spell' ? ['target' => "spell{sub:{$typed[1]}}"] + $effect : $effect, $effects);
            }
        }
        // `Target Elf you control gets +2/+2 until end of turn.` and `Destroy target Dragon.`: read as a creature (you control), then narrowed to that type.
        if (preg_match('/\b[Tt]arget ([A-Z][a-z]+)( you control)?\b(?! card| spell| or| and(?! that.s tapped)|,(?! except ))/', $sentence, $typed) && substr_count($sentence, 'arget ') === 1 && ($subtype = self::subtypeOf($typed[1])) === $typed[1]
            && ! in_array($subtype, ['Creature', 'Permanent', 'Nonland', 'Noncreature', 'Aura', 'Equipment', 'Vehicle', 'Treasure', 'Food', 'Clue', 'Blood', 'Map', 'Forest', 'Island', 'Swamp', 'Mountain', 'Plains', 'Saga', 'Gate', 'Desert', 'Cave', 'Town', 'Sphere', 'Lesson', 'Class', 'Room', 'Shrine', 'Curse', 'Role', 'Background', 'Case', 'Spacecraft', 'Planet', 'Incubator', 'Powerstone', 'Gold', 'Junk', 'Lander', 'Planeswalker', 'Battle', 'Player', 'Opponent', 'Spell', 'Card'], true)) {
            $kind = ($typed[2] ?? '') !== '' ? 'creature_you_control' : 'creature';
            $effects = self::sentenceEffects((string) preg_replace('/\b([Tt])arget [A-Z][a-z]+'.(($typed[2] ?? '') !== '' ? ' you control' : '').'\b/', '$1arget '.str_replace('_', ' ', $kind), $sentence, 1));
            // `You may have target Elf get …`: what follows from the choice, and its words, as well.
            [$swapped, $words] = [str_replace('_', ' ', "target {$kind}"), lcfirst($typed[0])];
            $narrow = fn (array $effect) => in_array($effect['target'] ?? null, [$kind, "?{$kind}", "{$kind}_other", "?{$kind}_other"], true);

            $narrowed = function (array $effect) use (&$narrowed, $narrow, $kind, $subtype, $swapped, $words): array {
                return ! $narrow($effect) ? $effect
                : ['target' => strtr($effect['target'], ["{$kind}_other" => ($kind === 'creature' ? '' : 'you&')."other&sub:{$subtype}|changeling", $kind => $kind === 'creature' ? "subtype_creature_{$subtype}" : "subtype_you_control_{$subtype}"])]
                + ($effect['type'] !== 'optional_cost' ? [] : ['text' => str_replace($swapped, $words, $effect['text']), 'then' => array_map($narrowed, $effect['then'])]) + $effect;
            };

            return $effects === null || ! in_array(true, array_map($narrow, $effects), true) ? null : array_map($narrowed, $effects);
        }
        if (($effect = self::effect($sentence)) !== null || ($effect = self::typedEffect($sentence)) !== null) {
            return [$effect];
        }
        if (($effects = self::countersOn($sentence) ?? self::countersChanged($sentence) ?? self::controlChanges($sentence) ?? self::targetBecomesCopy($sentence)) !== null) {
            return $effects;
        }
        // `When CARDNAME dies, you gain life equal to its toughness.`: its own power or toughness as it last was (a target's is read in modifies()).
        if (preg_match("/^((?:.+ )?(?:[Gg]ains?|[Ll]oses?|[Dd]raws?)) (life|cards) equal to (?:its|CARDNAME's) (power|toughness)$/", $sentence, $m)
            && ($found = self::effect("{$m[1]} 1 ".($m[2] === 'cards' ? 'card' : 'life'))) !== null && in_array($found['type'], ['gain_life', 'lose_life', 'draw'], true) && ($found['amount'] ?? null) === 1) {
            return [['amount' => 'self_'.$m[3]] + $found];
        }
        // `Put a +1/+1 counter on target creature, then double the number of +1/+1 counters on it.`
        if (preg_match('/^(.+), then double the number of \\+1\\/\\+1 counters on (?:it|that creature)$/i', $sentence, $m)
            && ($first = self::sentenceEffects($m[1])) !== null && count($first) === 1 && in_array($first[0]['target'] ?? null, self::CREATURE_KINDS, true)) {
            return [$first[0], ['type' => 'double_counters', 'sameTarget' => true]];
        }
        // `Create a number of 1/1 … tokens equal to the number of Elves you control.`: read as `Create X …, where X is the number of …`.
        if (preg_match('/^([Cc]reate) a number of (.+ tokens) equal to the number of ('.self::X_COUNT.')$/', $sentence, $m)) {
            return self::sentenceEffects("{$m[1]} X {$m[2]}, where X is the number of {$m[3]}");
        }
        // `Target opponent loses life equal to the number of cards in their hand.`, Sudden Impact's `… deals damage to target player equal to the number of cards in that player's hand.`
        if ((preg_match('/^([Tt]arget (?:player|opponent) loses) life equal to the number of cards in their hand$/', $sentence, $m)
                || preg_match('/^(CARDNAME deals) damage to (target (?:player|opponent)) equal to the number of cards in (?:that player\'s|their) hand$/', $sentence, $m))
            && ($found = self::effect(isset($m[2]) ? "{$m[1]} 1 damage to {$m[2]}" : "{$m[1]} 1 life")) !== null && in_array($found['target'] ?? null, ['player', 'opponent'], true) && ! isset($found['per'])) {
            return [['per' => 'their_hand'] + $found];
        }
        // `Each opponent loses life equal to the number of creatures you control.`: read as `… X life, where X is the number of …`.
        if (preg_match('/^((?:.+ )?(?:[Gg]ains?|[Ll]oses?|[Dd]raws?|[Mm]ills?)) (life|cards) equal to the number of ('.self::X_COUNT.')$/', $sentence, $m)
            || preg_match('/^(.+ deals?) (damage) equal to the number of ('.self::X_COUNT.') (?<to>to .+)$/', $sentence, $m)) {
            return self::sentenceEffects("{$m[1]} X {$m[2]}".(isset($m['to']) ? " {$m['to']}" : '').", where X is the number of {$m[3]}");
        }
        // `Draw a card for each creature you control.`, `Create a 1/1 … token for each creature card in your graveyard.`: counted as it resolves (see Game::perCount()).
        // `Create X 1/1 … tokens, where X is the number of lands you control.` reads the same way.
        if ((preg_match('/^(.+) for each (?:(other creature|creature|artifact|land|enchantment|(?:other )?[A-Z][a-z]+) you control|(creature |artifact |land |instant |sorcery |[A-Z][a-z]+ )?(card) in your (graveyard|hand)|(opponent)(?: you have)?|(attacking creature)(?: you control)?)$/', $sentence, $m)
                || (preg_match('/^(.+), where X is the number of '.self::X_COUNT.'$/', $sentence, $m)
                    && str_contains($m[1], ' X ') && ($m[1] = preg_replace('/\b(create|draw|gain|loses?|deals?|mills?) X\b/i', '$1 1', $m[1], 1, $swapped)) !== null && $swapped === 1))
            && ($found = self::effect($m[1])) !== null && in_array($found['type'], ['draw', 'gain_life', 'lose_life', 'token', 'damage', 'mill'], true)
            && ! isset($found['per']) && is_int($found['amount'] ?? 1) && ($per = self::per($m)) !== null) {
            return [['per' => $per] + $found];
        }
        // `Target creature gets -X/-X until end of turn, where X is the number of Swamps you control.`: X counted as it resolves.
        if (preg_match('/^(.+ gets? [+-]X\/[+-](?:X|0) until end of turn), where X is the number of '.self::X_COUNT.'$/', $sentence, $m)
            && ($found = self::effect($m[1])) !== null && isset($found['xPump']) && ! isset($found['amount']) && ($per = self::per($m)) !== null) {
            return [['amount' => 1, 'per' => $per] + $found];
        }
        // `Target creature gets +1/+1 until end of turn for each Elf you control.`: an X pump, N for each, counted as it resolves.
        if (preg_match('/^(.+ gets?) ([+-])(\d+)\/([+-])(\d+) until end of turn for each (other creature|creature|artifact|land|enchantment|(?:other )?[A-Z][a-z]+) you control$/', $sentence, $m)
            && ($found = self::effect("{$m[1]} {$m[2]}X/{$m[4]}X until end of turn")) !== null && isset($found['xPump']) && ! isset($found['amount']) && ($per = self::per([2 => $m[6]])) !== null) {
            return [['amount' => 1, 'per' => $per, 'xPump' => [(int) ($m[2].$m[3]), (int) ($m[4].$m[5])]] + $found];
        }
        // `Choose target creature card in your graveyard.`: what is done with it follows.
        if (preg_match('/^choose ((?:up to one )?(?:another )?target [^,]*?\bcard) in (your|an opponent\'s|a) graveyard$/i', $sentence, $m)) {
            $found = self::sentenceEffects("Exile {$m[1]} from {$m[2]} graveyard");

            return count($found ?? []) !== 1 || array_keys($found[0]) !== ['type', 'target'] ? null : [['type' => 'chosen', 'target' => $found[0]['target']]];
        }
        if (($picked = self::atRandom($sentence) ?? self::suspects($sentence) ?? self::changesWords($sentence)) !== null) {
            return $picked;
        }
        // `Switch target creature's power and toughness until end of turn.`: a bonus of nothing that switches them.
        if (preg_match('/^switch (?:the power and toughness of (?:each of )?(?<of>.+)|(?<whose>.+)\'s power and toughness) until end of turn$/i', $sentence, $m)) {
            $who = $m['of'] === '' ? $m['whose'] : $m['of'];
            $found = self::plainSentence(ucfirst($who).(preg_match('/^(?:up to|any number|all) /', $who) ? ' each get' : ' gets').' +0/+0 until end of turn');

            return $found === null || array_filter($found, fn (array $effect) => $effect['type'] !== 'pump') !== [] ? null
                : array_map(fn (array $effect) => ['keywords' => [Game::SWITCHED]] + $effect, $found);
        }
        if (($several = self::severalOf($sentence) ?? self::sacrificesOwn($sentence)) !== null) {
            return $several;
        }
        // `Players can't gain life this turn.`; see CommandText.
        if (($now = self::rulesForNow($sentence)) !== null) {
            return $now;
        }
        // `It becomes night.`
        if (preg_match('/^(?:it|the time) becomes (day|night)$/i', $sentence, $m)) {
            return [['type' => 'day_night', 'to' => $m[1]]];
        }
        // Peppersmoke: `If you control a Faerie, draw a card.`; checked as it resolves (see Game::runSteps()).
        if (preg_match('/^If you control an? ([A-Z][a-z]+|artifact|enchantment|creature|planeswalker), (.+)$/', $sentence, $m) && ($then = self::sentenceEffects($m[2])) !== null
            && array_filter($then, fn (array $effect) => isset($effect['target'])) === []) {
            return array_map(fn (array $effect) => $effect + ['ifCondition' => self::condition("you control a {$m[1]}") ?? 'controls '.ucfirst($m[1])], $then);
        }
        // `If it's your turn, scry 1.`, `If you control two or more artifacts, draw a card.`: a game condition checked as it resolves.
        if (preg_match('/^If (.+?), (.+)$/', $sentence, $m) && ($if = self::staticCondition($m[1])) !== null && ! in_array($if, ['untapped', 'tapped', 'attacking', 'has_counter'], true)
            && ($then = self::sentenceEffects($m[2])) !== null && array_filter($then, fn (array $effect) => isset($effect['target']) || isset($effect['ifCondition'])) === []) {
            return array_map(fn (array $effect) => $effect + ['ifCondition' => $if], $then);
        }
        // Tarkir: `If you cast CARDNAME during your main phase, …`; checked as it resolves.
        if (preg_match('/^If you cast CARDNAME during your main phase, (.+)$/', $sentence, $m) && ($then = self::sentenceEffects($m[1])) !== null) {
            return array_map(fn (array $effect) => $effect + ['ifCondition' => 'main_phase'], $then);
        }
        // `For each creature you control, put a +1/+1 counter on it.`: as `Put a +1/+1 counter on each creature you control.`
        if (preg_match('/^for each (other )?creature you control, put (\w+) \+1\/\+1 counters? on (?:it|that creature)$/i', $sentence, $m)) {
            return self::sentenceEffects("Put {$m[2]} +1/+1 counter".($m[2] === 'a' ? '' : 's')." on each {$m[1]}creature you control");
        }
        // `The exiled card's owner creates an X/X blue Illusion creature token, where X is …`
        if (preg_match("/^the exiled (?:card|creature)'s owner (creates|draws|manifests dread|gains|loses) ?(.*)$/i", $sentence, $m)) {
            $said = ucfirst(trim(preg_replace('/s\b/', '', $m[1], 1)." {$m[2]}"));
            $does = self::sentenceEffects($said) ?? self::effects("{$said}.");

            return $does === null || array_filter($does, fn (array $effect) => isset($effect['target']) || isset($effect['sameTarget'])) !== [] ? null : array_map(fn (array $effect) => $effect + ['byItsOwner' => true], $does);
        }
        // `For each Rat you control, create a Wicked Role token attached to that Rat.`: one of them for each.
        if (preg_match('/^for each (?<what>[^,]+), (?<does>create [^"]+ token attached to) (?:it|that \w+)$/i', $sentence, $m)) {
            [$which, $does] = [self::whichPermanents($m['what']), self::doneToOne(ucfirst($m['does']).' that creature')];

            return $which === null || $does === null || str_contains($which, '#') ? null : [['type' => 'each_done', 'did' => "all {$which}", 'effects' => $does]];
        }
        // `For each Shrine you control, create a 1/1 red Monk creature token.`
        if (preg_match('/^for each ([^,]+), (?:you )?(create .+)$/i', $sentence, $m)) {
            return self::countedEffects("{$m[2]} for each {$m[1]}");
        }
        // `For each creature you control with power greater than its base power, put a +1/+1 counter on it.`
        if (preg_match('/^for each (.+?), put an? (?:(\S+) )?counter on (?:it|that \w+)$/i', $sentence, $m)) {
            $counterKind = ($m[2] ?? '') !== '' ? $m[2] : '+1/+1';
            if (($per = self::sentenceEffects("Put a {$counterKind} counter on each {$m[1]}")) !== null) {
                return $per;
            }
        }
        // `For each creature card exiled this way, each opponent loses 1 life and you gain 1 life.`
        if (preg_match('/^for each ([^,]+), ([^,]+)$/i', $sentence, $m) && ! preg_match('/\b(?:target|it|its|they|their|that|those|them|choose|may|for each|instead)\b/i', $m[2])) {
            $found = array_map(fn (string $part) => self::countedEffects(ucfirst($part)." for each {$m[1]}"), preg_split('/ and (?=you |each )/', $m[2]));

            return in_array(null, $found, true) ? null : array_merge(...$found);
        }
        // Support N (rule 701.41): a +1/+1 counter on each of up to N other target creatures.
        if (preg_match('/^support (\w+)$/i', $sentence, $m) && is_int($n = self::amount($m[1])) && $n >= 1 && $n <= 10) {
            return self::repeatedTargets(['type' => 'counters', 'amount' => 1, 'target' => '?creature_other'], $n);
        }
        // A bounce land's `When this land enters, return a land you control to its owner's hand.`
        if (preg_match("/^return an? (land|creature|nonland permanent) you control to its owner's hand$/i", $sentence, $m)) {
            return [['type' => 'return_own', 'filter' => str_replace(' ', '_', strtolower($m[1]))]];
        }
        // `return a Gate you control to its owner's hand`
        if (preg_match("/^return an? ([A-Z][a-z]+) you control to its owner's hand$/i", $sentence, $m) && ctype_upper($m[1][0]) && ($type = self::subtypeOf($m[1])) !== null) {
            return [['type' => 'return_own', 'filter' => self::typeSelector($type)]];
        }
        // Stampeding Wildebeests: `return a green creature you control to its owner's hand`.
        if (preg_match("/^return an? (white|blue|black|red|green) creature you control to its owner's hand$/i", $sentence, $m)) {
            return [['type' => 'return_own', 'filter' => 'creature', 'color' => self::COLOR_WORDS[strtolower($m[1])]]];
        }
        // `Create a token, then attach it to target creature ...`: attach the created token, not CARDNAME.
        $targets = self::$targets ??= implode('|', array_map(fn ($phrase) => preg_quote($phrase, '/'), array_keys(self::TARGETS)));
        if (preg_match("/^(create an? .+ token\\b.*?)(?:, then| and) attach it to ({$targets})$/i", $sentence, $m) && self::isPermanentTarget($m[2])
            && ($found = self::sentenceEffects($m[1])) !== null && count($found) === 1 && $found[0]['type'] === 'token' && ($found[0]['amount'] ?? 1) === 1) {
            return [$found[0], ['type' => 'attach', 'with' => 'created', 'target' => self::TARGETS[strtolower($m[2])]]];
        }
        // Dwarven Shortsword: `create a 2/2 red Dwarf creature token, then attach CARDNAME to it` (an Equipment carried in).
        if (preg_match('/^(create an? .+ creature token\b.*?)(?:, then| and) attach CARDNAME to it$/i', $sentence, $m) && ($found = self::sentenceEffects($m[1])) !== null
            && count($found) === 1 && $found[0]['type'] === 'token' && ($found[0]['amount'] ?? 1) === 1) {
            return [$found[0] + ['attachSelf' => true]];
        }
        // Zaxara, the Exemplary: `create a 0/0 green Hydra creature token, then put X +1/+1 counters on it`: before it can die.
        if (preg_match('/^(create an? .+ token), then put (\w+) \+1\/\+1 counters? on it$/i', $sentence, $m) && ($n = self::amount($m[2])) !== null && ($found = self::sentenceEffects($m[1])) !== null
            && count($found) === 1 && $found[0]['type'] === 'token' && ($found[0]['amount'] ?? 1) === 1 && ! isset($found[0]['counters'])) {
            return [$found[0] + ['counters' => $n]];
        }
        // `CARDNAME deals 2 damage divided as you choose among one or two targets.`; see DivideText.
        if (($divided = self::dividedEffects($sentence)) !== null) {
            return $divided;
        }
        // `two target creatures that share a creature type`, `cards with total mana value 3 or less`; see AgreeText.
        if (($together = self::agreeingTargets($sentence)) !== null) {
            return $together;
        }
        // `Two target players each draw a card.`
        if (preg_match('/^(up to )?two target players (each .+)$/i', $sentence, $m)) {
            $found = self::sentenceEffects("Any number of target players {$m[2]}");

            return ($m[1] ?? '') !== '' || $found === null ? $found : array_map(fn (array $effect) => isset($effect['target']) ? ['target' => ltrim($effect['target'], '?')] + $effect : $effect, $found);
        }
        // `Exile any number of target players' graveyards.`
        if (preg_match("/^exile any number of target players' graveyards$/i", $sentence)) {
            return [['type' => 'exile_graveyard', 'target' => '?player', 'distinctTargets' => 2], ['type' => 'exile_graveyard', 'target' => '?player']];
        }
        // Strive: `any number of target creatures`, read as up to three (a choice the game offers as optional targets).
        if (preg_match('/(?<!among )\bany number of (?:other )?target /i', $sentence)) {
            return self::sentenceEffects(preg_replace_callback('/\b(a)ny number of (other )?target /i', fn (array $m) => ($m[1] === 'A' ? 'U' : 'u').'p to three '.($m[2] ?? '').'target ', $sentence));
        }
        // "Tap up to two target creatures": optional targets, `?kind` (see Game::isLegalTarget()).
        if (preg_match('/^(tap|untap) up to (\w+) target (.+)$/i', $sentence, $m) && is_int($n = self::amount($m[2])) && $n >= 1 && $n <= 10
            && isset(self::TARGETS[$phrase = 'target '.preg_replace('/s\b/', '', strtolower($m[3]))]) && self::isPermanentTarget($phrase)) {
            return self::repeatedTargets(['type' => strtolower($m[1]), 'target' => '?'.self::TARGETS[$phrase]], $n);
        }
        // `Up to two target creatures (each) get +2/+2 until end of turn.`: as `… target creatures gets …`.
        if (preg_match('/^((?:up to )?(?:two|three|four|five|six|seven|eight) (?:other )?target \w+(?: [^.]*?)??) (?:each )?(get|gain) (.+)$/i', $sentence, $m)) {
            return self::sentenceEffects("{$m[1]} {$m[2]}s ".preg_replace('/^(\S+ and) gain /', '$1 gains ', $m[3]));
        }
        // `Return up to one target creature card and up to one target land card from your graveyard to your hand.`: one after the other.
        if (preg_match('/^((?:return|exile|put) )((?:up to one )?target [^.]*?cards?) and ((?:up to one )?target [^.]*?cards?)( from (?:your|a) graveyard\b[^,.]*)$/i', $sentence, $m)
            && ($one = self::sentenceEffects($m[1].$m[2].$m[4])) !== null && ($two = self::sentenceEffects($m[1].$m[3].$m[4])) !== null) {
            return [...$one, ...$two];
        }
        // `Exile up to three target cards from a single graveyard.`: any graveyard, and the same one for all of them.
        if (preg_match('/ target (?:[^.]+ )?cards from (a single graveyard|graveyards)\b/i', $sentence, $m)) {
            $found = self::sentenceEffects(str_replace("from {$m[1]}", 'from a graveyard', $sentence));
            if (! isset($found[0]['distinctTargets'])) {
                return null;
            }

            return $m[1] === 'graveyards' ? $found : self::withRule($found, 0, 'graveyard');
        }
        // `Return two target creature cards …`, `Exile one or two target cards …`: so many different targets.
        if (preg_match('/^((?:return|exile|put|destroy|tap|untap) )(one or )?(two|three|four|five|six|seven|eight) (?:(other) )?(target .+)$/i', $sentence, $m)
            && ($found = self::sentenceEffects($m[1].($m[4] === '' ? '' : 'another ').str_replace(["to their owners' hands", "of their owners' libraries", "of their owner's library"], ["to its owner's hand", "of its owner's library", "of its owner's library"], (string) preg_replace('/^((?:[\w\/-]+ )*?)(\w+)s\b/', '$1$2', $m[5])))) !== null
            && count($found) === 1 && isset($found[0]['target']) && ! str_starts_with($found[0]['target'], '?')) {
            $found = self::repeatedTargets($found[0], (int) self::amount($m[3]));

            return $m[2] === '' ? $found : array_map(fn (array $effect, int $i) => $i === 0 ? $effect : ['target' => "?{$effect['target']}"] + $effect, $found, array_keys($found));
        }
        // "Return up to two target creature cards from your graveyard to your hand": that many optional targets.
        if (preg_match('/^(.*)\bup to (two|three|four|five|six|seven|eight) (other )?target (.+)$/i', $sentence, $m) && is_int($n = self::amount($m[2]))
            && ($found = self::sentenceEffects($m[1].($m[3] === '' ? 'target ' : 'another target ').str_replace("to their owners' hands", "to its owner's hand", preg_replace('/^((?:\w+ )*?)(\w+)s\b/', '$1$2', $m[4])))) !== null
            && count($withTarget = array_keys(array_filter($found, fn (array $effect) => isset($effect['target'])))) === 1) {
            $effect = $found[$withTarget[0]];
            $effect['target'] = '?'.$effect['target'];
            // What else happens to that target happens to each of them.
            $more = array_slice($found, $withTarget[0] + 1);
            $more = $more !== [] && count(array_column($more, 'sameTarget')) === count($more) ? $more : [];
            array_splice($found, $withTarget[0], 1 + count($more), array_merge(...array_map(fn (array $each) => [$each, ...$more], self::repeatedTargets($effect, $n))));

            return $found;
        }
        // "… to up to one target creature": the same effect with its one target optional.
        // "up to one other target …" is the optional form of "another target …".
        $sentence = (string) preg_replace('/^Up to one (?=(?:other )?target )/', 'up to one ', $sentence);
        if (str_contains($sentence, 'up to one other target ') && ($found = self::sentenceEffects(preg_replace('/\bup to one other target /', 'another target ', $sentence, 1))) !== null
            && count($withTarget = array_keys(array_filter($found, fn (array $effect) => isset($effect['target'])))) === 1) {
            $found[$withTarget[0]]['target'] = '?'.$found[$withTarget[0]]['target'];

            return $found;
        }
        if (str_contains($sentence, 'up to one target ') && ($found = self::sentenceEffects(preg_replace('/\bup to one target /', 'target ', $sentence, 1))) !== null
            && count($withTarget = array_keys(array_filter($found, fn (array $effect) => isset($effect['target'])))) === 1) {
            $found[$withTarget[0]]['target'] = '?'.$found[$withTarget[0]]['target'];

            return $found;
        }
        $targets = self::$targets ??= implode('|', array_map(fn ($phrase) => preg_quote($phrase, '/'), array_keys(self::TARGETS)));
        // Fight (rule 701.14), or one-sided: "… deals damage equal to its power to …". The second effect uses the first one's target too.
        if (preg_match("/^target creature you control (fights|deals damage equal to its power to) ({$targets})$/i", $sentence, $m)
            && in_array($kind = self::TARGETS[strtolower($m[2])], ['creature', 'creature_opponent', 'creature_or_planeswalker', 'creature_or_planeswalker_opponent'], true)
            && ($m[1] === 'deals damage equal to its power to' || ! str_contains($kind, 'planeswalker'))) {
            return [['type' => 'chosen', 'target' => 'creature_you_control'], ['type' => 'fight', 'target' => $kind, 'mutual' => strtolower($m[1]) === 'fights']];
        }
        // `Target player draws two cards, then discards a card.`: that player chooses what to discard.
        if (preg_match('/^(target player|target opponent) draws (\w+) cards?, then discards (\w+) cards?$/i', $sentence, $m) && is_int($draw = self::amount($m[2])) && is_int($discard = self::amount($m[3]))) {
            return [['type' => 'draw', 'amount' => $draw, 'target' => self::TARGETS[strtolower($m[1])]], ['type' => 'discard', 'amount' => $discard, 'sameTarget' => true]];
        }
        if (preg_match('/^you draw (\w+) cards? and (?:you )?(gain|lose) (\w+) life$/i', $sentence, $m) && ($draw = self::amount($m[1])) !== null && ($life = self::amount($m[3])) !== null) {
            return [['type' => 'draw', 'amount' => $draw], strtolower($m[2]) === 'gain' ? ['type' => 'gain_life', 'amount' => $life] : ['type' => 'lose_life', 'amount' => $life, 'you' => true]];
        }
        // `You and target opponent each draw a card.`, `You and target player each gain 2 life.`: you first.
        if (preg_match('/^you and (target player|target opponent) each (draw|gain) (\w+) (cards?|life)$/i', $sentence, $m) && is_int($n = self::amount($m[3])) && (strtolower($m[2]) === 'draw') === str_starts_with(strtolower($m[4]), 'card')) {
            $type = strtolower($m[2]) === 'draw' ? 'draw' : 'gain_life';

            return [['type' => $type, 'amount' => $n], ['type' => $type, 'amount' => $n, 'target' => self::TARGETS[strtolower($m[1])]]];
        }
        if (preg_match('/^(target player|target opponent) draws (\w+) cards? and loses (\w+) life$/i', $sentence, $m) && ($draw = self::amount($m[2])) !== null && ($life = self::amount($m[3])) !== null) {
            return [['type' => 'draw', 'amount' => $draw, 'target' => self::TARGETS[strtolower($m[1])]], ['type' => 'lose_life', 'amount' => $life, 'sameTarget' => true]];
        }
        if (preg_match('/^(.+?), then (.+)$/', $sentence, $match) && ($first = self::effect($match[1])) !== null && ($second = self::effect($match[2])) !== null
            // `…, then it fights …`: the target before it does, not CARDNAME.
            && ! (isset($first['target']) && ($second['selfFight'] ?? false))) {
            return [$first, $second];
        }
        // Two whole effects joined by "and": "untap CARDNAME and put a +1/+1 counter on CARDNAME". `You may A and B` is one choice.
        $parts = preg_match('/^you may (?!.* and you may )/i', $sentence) ? [$sentence] : explode(' and ', $sentence);
        for ($i = 1; $i < count($parts); $i++) {
            $first = self::effect(implode(' and ', array_slice($parts, 0, $i)));
            $second = $first === null ? null : self::effect(implode(' and ', array_slice($parts, $i)));
            if ($second !== null && ! isset($second['target'])) {
                return [$first, $second];
            }
        }

        $said = self::bonusFirst($sentence);

        return ($said === $sentence ? null : self::sentenceEffects(ucfirst($said)))
            ?? self::suspends($sentence) ?? self::orSuspended($sentence) ?? self::fromEitherPlace($sentence) ?? self::ofEitherSide($sentence) ?? self::countedEffects($sentence) ?? self::conditionalEffects($sentence) ?? self::costedEffects($sentence) ?? self::offered($sentence) ?? self::severalDeeds($sentence) ?? self::joinedEffects($sentence) ?? self::manyTargets($sentence) ?? self::paidX($sentence) ?? self::compoundEffects($sentence) ?? self::ifItsTarget($sentence) ?? self::doneBy($sentence) ?? self::ownDeed($sentence) ?? self::doneToAll($sentence);
    }

    /**
     * Two sentences in one, `Create a Food token and exile up to one target
     * card from a graveyard`, when the second says nothing about the first.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function joinedEffects(string $sentence): ?array
    {
        // `You may A and B` is one choice; see optionalSentence().
        preg_match_all(preg_match('/^you may (?!.* and you may )/i', $sentence) ? '/, then /' : '/, then |,? and /', $sentence, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$joint, $at]) {
            $second = substr($sentence, $at + strlen($joint));
            if (preg_match('/\b(?:it|its|they|them|their|that|those|this way)\b/', $second) || ($then = self::sentenceEffects($second)) === null
                // `You gain 5 life, untap CARDNAME, and draw a card.`: a list, whose last two are joined like that.
                || ($first = self::sentenceEffects(substr($sentence, 0, $at)) ?? ($joint === ', and ' ? self::sentenceEffects((string) preg_replace('/, (?=[^,]+$)/', ' and ', substr($sentence, 0, $at))) : null)) === null) {
                continue;
            }
            // Which of two targets something is about would be unclear.
            if (count(array_column([...$first, ...$then], 'target')) < 2) {
                return [...$first, ...$then];
            }
        }

        return null;
    }

    /**
     * `that creature gets an additional +2/+2 …` after an effect on target
     * creature: the same effect on that creature again; `CARDNAME deals 3
     * damage to that creature's controller`.
     *
     * @param string  $text
     * @param array[] $effects So far.
     *
     * @return array[]|null
     */
    private static function thatCreature(string $text, array $effects): ?array
    {
        if (array_intersect(array_column($effects, 'target'), self::CREATURE_KINDS) === []) {
            return null;
        }
        if (preg_match("/^CARDNAME deals (\\w+) damage to that creature's controller$/", $text, $m) && is_int($n = self::amount($m[1]))) {
            return [['type' => 'damage', 'amount' => $n, 'sameTarget' => true, 'toController' => true]];
        }
        if (! preg_match('/^that creature (.+)$/', $text, $m)) {
            return null;
        }
        $found = self::effects('target creature '.preg_replace('/^gets an additional /', 'gets ', $m[1]));
        if ($found === null || count($found) !== 1 || ($found[0]['target'] ?? null) !== 'creature') {
            return null;
        }
        unset($found[0]['target']);

        return [$found[0] + ['sameTarget' => true]];
    }

    /**
     * A sentence that changes the effect before it: `It can't be
     * regenerated.` after destroy, `It gains haste until end of turn.`
     * after creating a token.
     *
     * @param string  $sentence
     * @param array[] $effects  So far; the last one may change.
     *
     * @return bool
     */
    private static function modifies(string $sentence, array &$effects): bool
    {
        // `Untap target creature. Until end of turn, it gains flying.`: that creature, as in `It gains flying until end of turn.`
        if (preg_match('/^Until end of turn, (it|that \w+) (?!becomes a copy)([^"]+|gains ".+")$/', $sentence, $it) && array_column($effects, 'target') !== []) {
            $sentence = ucfirst($it[1])." {$it[2]} until end of turn";
        }
        $last = array_key_last($effects);
        if ($last === null) {
            return false;
        }
        if (self::aboutMana($sentence, $effects) || self::aboutFound($sentence, $effects) || self::insteadSearch($sentence, $effects) || self::dividedInstead($sentence, $effects) || self::aboutPrevented($sentence, $effects) || self::aboutThisWay($sentence, $effects)) {
            return true;
        }
        // `You may put a creature card from your hand onto the battlefield. If that card is an enchantment card, it enters tapped and attacking.`
        if ($effects[$last]['type'] === 'from_hand' && ! isset($effects[$last]['attacking']) && preg_match('/^If (?:that card is|it\'s) an? (.+ card), it enters tapped and attacking$/', $sentence, $m) && ($kind = self::searchedKind($m[1])) !== null) {
            $effects[$last]['charges'] = $kind;

            return true;
        }
        // `Gain control of target creature. Sacrifice it unless you pay {2}.`: sacrifice that target, not CARDNAME.
        if (preg_match('/^Sacrifice (?:it|that (?:creature|permanent|artifact|enchantment|land)) unless you ([^.]+)$/i', $sentence, $m)
            && array_filter($effects, fn (array $effect) => isset($effect['target'])) !== []
            && ($cost = self::costOf($m[1])) !== null) {
            $effects[] = ['type' => 'optional_cost', 'text' => ucfirst(rtrim($sentence, '.')), 'sameTarget' => true] + $cost + ['then' => [], 'else' => [['type' => 'sacrifice', 'sameTarget' => true]]];

            return true;
        }
        // `Tap target creature. If that creature is a Zombie, exile it.`
        if (preg_match('/^exile (?:it|that (?:creature|permanent|artifact|land))$/i', $sentence) && ($aimed = array_filter($effects, fn (array $effect) => isset($effect['target']))) !== []
            && ! preg_match('/card|spell|stack|graveyard|^\??(?:player|opponent|any)\b/', (string) end($aimed)['target'])
            // One is not what was destroyed with all others: `Choose target creature. Exile all Equipment attached to that creature. Exile that creature.`
            && array_intersect(array_column(array_filter($effects, fn (array $effect) => ! isset($effect['all'])), 'type'), ['token', 'copy_token', 'find', 'top', 'reanimate', 'exile', 'bounce', 'destroy', 'sacrifice']) === []) {
            $effects[] = ['type' => 'exile', 'sameTarget' => true];

            return true;
        }
        // `Choose target creature. … Return it to its owner's hand.`
        if (preg_match("/^return (?:it|that (?:creature|permanent|artifact|land)) to its owner's hand$/i", $sentence) && count($aimed = array_column($effects, 'target')) === 1
            && ! preg_match('/card|spell|stack|graveyard|^\??(?:player|opponent|any)\b/', (string) $aimed[0])
            && array_diff(array_column(array_filter($effects, fn (array $effect) => ! isset($effect['all'])), 'type'), ['chosen', 'roll', 'flip', 'tap', 'untap', 'damage', 'pump']) === []) {
            $effects[] = ['type' => 'bounce', 'sameTarget' => true];

            return true;
        }
        // `Target creature you control deals damage equal to its power to target creature …. If the creature you control has trample, excess damage is dealt to that creature's controller instead.`
        if ($effects[$last]['type'] === 'fight' && ($effects[$last]['mutual'] ?? true) === false && count($effects) === 2 && $effects[0]['type'] === 'chosen'
            && preg_match("/^If the creature you control has (trample), excess damage is dealt to that creature's controller instead$/", $sentence, $m)) {
            $effects[$last] = ['type' => 'damage', 'target' => $effects[$last]['target'], 'amount' => 1, 'with' => 'previous', 'excess' => 'controller', 'excessWith' => $m[1]];

            return true;
        }
        // Excess damage (rule 120.4a): `If excess damage was dealt this way, draw a card.`; `Excess damage is dealt to that creature's controller instead.` See Game::runSteps().
        if ($effects[$last]['type'] === 'damage' && is_int($effects[$last]['amount'] ?? null) && in_array($effects[$last]['target'] ?? null, ['creature', 'creature_opponent'], true) && ! isset($effects[$last]['excess'])) {
            if ($sentence === "Excess damage is dealt to that creature's controller instead") {
                $effects[$last]['excess'] = 'controller';

                return true;
            }
            if (preg_match('/^If excess damage was dealt this way, (.+)$/', $sentence, $m) && ($then = self::sentenceEffects(ucfirst($m[1]))) !== null
                && array_filter($then, fn (array $effect) => isset($effect['target']) || isset($effect['sameTarget'])) === []) {
                $effects[$last]['excess'] = 'if';
                array_push($effects, ...array_map(fn (array $effect) => $effect + ['ifExcess' => true], $then));

                return true;
            }
        }
        // Wrath-style sweepers: `Exile all creatures. You gain 1 life for each creature exiled this way.`; see Game::applyEffect().
        if (preg_match('/^You gain (\w+) life for each (?:creature|permanent|artifact|enchantment|nonland permanent) (destroyed|exiled) this way$/', $sentence, $m) && is_int($n = self::amount($m[1]))
            && isset($effects[$last]['all']) && $effects[$last]['type'] === ($m[2] === 'destroyed' ? 'destroy' : 'exile') && ! isset($effects[$last]['gainEach'])) {
            $effects[$last]['gainEach'] = $n;

            return true;
        }
        // `Each opponent loses 3 life. You gain life equal to the life lost this way.`
        if ($sentence === 'You gain life equal to the life lost this way' && $effects[$last]['type'] === 'lose_life' && ($effects[$last]['each'] ?? null) === 'opponent' && is_int($effects[$last]['amount'])) {
            $effects[] = ['type' => 'gain_life', 'amount' => $effects[$last]['amount'], 'perOpponent' => true];

            return true;
        }
        // A manland: `… becomes a 3/3 … creature until end of turn. It's still a land.`
        // `Create a 0/0 green Fractal creature token. Put X +1/+1 counters on it, where X is …`: before it can die.
        if ($effects[$last]['type'] === 'token' && ! isset($effects[$last]['counters']) && ! isset($effects[$last]['xIs']) && ($effects[$last]['amount'] ?? 1) === 1
            && preg_match('/^Put (\w+) \+1\/\+1 counters? on (?:it|that token)(?:, where X is (.+))?$/', (string) preg_replace('/^Put a (\+1\/\+1) counter on (it|that token) for each /', 'Put X $1 counters on $2, where X is the number of ', $sentence), $m) && ($n = self::amount($m[1])) !== null) {
            if (isset($m[2])) {
                if ($n !== 'X' || ($count = self::quantity($m[2])) === null || str_contains($count, 'its:')) {
                    return false;
                }
                // Counted once the token is there: it may be one of what is counted.
                $n = ['amount' => '#X', 'xIs' => $count];
            }
            $effects[$last]['counters'] = $n;

            return true;
        }
        // `Create a 3/3 green Beast creature token. Put your choice of a reach counter or a trample counter on it.`
        if ($effects[$last]['type'] === 'token' && ! isset($effects[$last]['counters']) && ! isset($effects[$last]['xIs']) && ($effects[$last]['amount'] ?? 1) === 1
            && preg_match('/^Put ((?:your choice of )?an? (?!'.self::MADE_UP.').+?) on (?:it|that token)$/', $sentence, $m) && count($kinds = self::counterList($m[1]) ?? []) === 1 && is_int($kinds[0][0])) {
            [$effects[$last]['counters'], $effects[$last]['kind']] = $kinds[0];

            return true;
        }
        // Tenacity: `Creatures you control get +1/+1 … until end of turn. Untap those creatures.`
        if ($sentence === 'Untap those creatures' && $effects[$last]['type'] === 'pump' && ($effects[$last]['each'] ?? null) === 'yours') {
            $effects[] = ['type' => 'untap', 'each' => 'yours'];

            return true;
        }
        // `Untap all creatures, then those creatures phase out.`: the same ones.
        if (preg_match('/^Put an? (?!'.self::HOAR.')[\w\/+-]+ counter on each of (?:them|those \w+)$/', $sentence) && in_array($effects[$last]['type'], ['tap', 'untap'], true) && is_string($all = $effects[$last]['all'] ?? null)
            && ($put = self::sentenceEffects((string) preg_replace('/ each of .+$/', ' each creature', $sentence))) !== null && count($put) === 1) {
            $effects[] = ['all' => $all] + array_diff_key($put[0], ['each' => true]);

            return true;
        }
        // `Creatures your opponents control get -1/-1 until end of turn. Those creatures attack this turn if able.`: the same ones.
        if (preg_match('/^(?:Those creatures|They) (?:also )?((?:get|gain) .+ until end of turn)$/', $sentence, $m) && in_array($effects[$last]['type'], ['pump', 'counters', 'untap', 'tap'], true)
            && ($group = array_intersect_key($effects[$last], ['each' => 0, 'all' => 0, 'other' => 0, 'subtype' => 0])) !== [] && ! isset($effects[$last]['withKeyword']) && ! isset($effects[$last]['withCounter'])
            && ($group['each'] ?? 'yours') !== 'player' && ($more = self::effect("Creatures you control {$m[1]}")) !== null && $more['type'] === 'pump' && ($more['each'] ?? null) === 'yours') {
            $effects[] = $group + array_diff_key($more, ['each' => 0]);

            return true;
        }
        // `Gain control of up to two target creatures until end of turn. Untap those creatures. They gain haste until end of turn.`:
        // the follow-up for each of them, right after it (see Game::resolve(), which reads `sameTarget` as the previous target).
        if (preg_match('/^(?:Untap those creatures|They gain (.+) until end of turn)$/', $sentence, $m)) {
            $follow = isset($m[1]) ? (($keywords = self::keywordList($m[1])) === null ? null : ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => $keywords, 'sameTarget' => true])
                : ['type' => 'untap', 'sameTarget' => true];
            $targeted = [];
            for ($i = $last; $i >= 0 && (isset($effects[$i]['target']) || ($effects[$i]['sameTarget'] ?? false)); $i--) {
                if (isset($effects[$i]['target'])) {
                    $targeted[] = $i;
                }
            }
            if ($follow !== null && count($targeted) >= 2 && count(array_unique(array_map(fn (int $i) => $effects[$i]['type'], $targeted))) === 1) {
                $rebuilt = [];
                foreach ($effects as $i => $effect) {
                    $rebuilt[] = $effect;
                    $next = $effects[$i + 1] ?? null;
                    // After a targeted effect's own follow-ups.
                    if ($i >= min($targeted) && ($next === null || isset($next['target']))) {
                        $rebuilt[] = $follow;
                    }
                }
                $effects = $rebuilt;

                return true;
            }
        }
        // "If that creature would die this turn, exile it instead." after damage.
        if (preg_match('/^If (?<who>that creature(?: or planeswalker)?|that permanent|the creature (?:an opponent controls|you don\'t control)|an? (?:creature|permanent)(?: or planeswalker)? dealt damage (?:this way|by CARDNAME)|it) would die this turn, exile it instead$/', $sentence, $m)) {
            // Or after a targeted -N/-N: `Target creature gets -3/-3 until end of turn. If that creature would die this turn, exile it instead.`
            $damages = array_keys(array_filter($effects, fn (array $effect) => $effect['type'] === 'damage' || ($effect['type'] === 'pump' && isset($effect['target']) && ($effect['toughness'] ?? 0) < 0)));
            foreach ($damages as $i) {
                // `If it's a creature, it can't be regenerated this turn, and if it would die this turn, …`
                $effects[$i]['exileIfDies'] = $m['who'] === 'that creature' && ($effects[$i]['target'] ?? '') === 'any' ? 'creature' : true;
            }
            if ($damages !== []) {
                return true;
            }
            // After anything else, such as a fight.
            $sentence = (str_contains($m['who'], ' damage ') ? ucfirst($m['who']) : ($m['who'] === 'it' ? 'It' : 'That creature')).' gains exiled if it dies until end of turn';
        }
        if (self::aboutStackCopy($sentence, $effects)) {
            return true;
        }
        // "Destroy target creature. Its controller loses 2 life.", "… Its controller draws a card.", also after a permanent or a spell.
        if (isset($effects[$last]['target']) && ! in_array(ltrim($effects[$last]['target'], '?'), ['any', 'any_other', 'player', 'opponent', 'player_or_planeswalker', 'permanent_or_player', 'player_or_battle', 'opponent_or_battle', 'opponent_or_theirs'], true) && ! str_contains($effects[$last]['target'], 'card')
            && preg_match('/^Its controller (loses (\w+) life|mills (\w+) cards?|draws (\w+) cards?)$/', $sentence, $m) && is_int($n = self::amount($m[2] !== '' ? $m[2] : (($m[3] ?? '') !== '' ? $m[3] : $m[4])))) {
            $effects[] = ['type' => $m[2] !== '' ? 'lose_life' : (($m[3] ?? '') !== '' ? 'mill' : 'draw'), 'amount' => $n, 'sameTarget' => true, 'toController' => true];

            return true;
        }
        // Swords to Plowshares: `Exile target creature. Its controller gains life equal to its power.`
        if (isset($effects[$last]['target']) && in_array(ltrim($effects[$last]['target'], '?'), self::CREATURE_KINDS, true)
            && preg_match('/^(Its controller gains|You gain) life equal to (?:its|that creature\'s) (power|toughness)$/', $sentence, $m)) {
            $effects[] = ['type' => 'gain_life', 'amount' => 'target_'.$m[2], 'sameTarget' => true] + ($m[1] === 'You gain' ? [] : ['toController' => true]);

            return true;
        }
        // `Destroy target artifact or enchantment. Its controller gains 3 life.`
        if (isset($effects[$last]['target']) && ! str_contains($effects[$last]['target'], 'card') && ! in_array(ltrim($effects[$last]['target'], '?'), ['any', 'any_other', 'player', 'opponent', 'player_or_planeswalker', 'permanent_or_player', 'player_or_battle', 'opponent_or_battle', 'opponent_or_theirs', 'spell', 'creature_spell', 'noncreature_spell', 'spell_targets_your_creature', 'spell_targets_you', 'spell_targets_you_or_creature'], true)
            && preg_match('/^Its controller gains (\w+) life$/', $sentence, $m) && is_int($n = self::amount($m[1]))) {
            $effects[] = ['type' => 'gain_life', 'amount' => $n, 'sameTarget' => true, 'toController' => true];

            return true;
        }
        // Beast Within: `Destroy target permanent. Its controller creates a 3/3 green Beast creature token.`
        if (isset($effects[$last]['target']) && ! str_contains($effects[$last]['target'], 'card') && ! in_array(ltrim($effects[$last]['target'], '?'), ['any', 'any_other', 'player', 'opponent', 'player_or_planeswalker', 'permanent_or_player', 'player_or_battle', 'opponent_or_battle', 'opponent_or_theirs'], true)
            && preg_match("/^(?:Its|That \w+'s) controller creates (.+)$/", $sentence, $m) && ($tokens = self::createdTokens('create '.$m[1])) !== null && array_column($tokens, 'target') === []) {
            array_push($effects, ...array_map(fn (array $token) => $token + ['sameTarget' => true, 'toController' => true], $tokens));

            return true;
        }
        // `That player shuffles, then draws a card for each card exiled from their hand this way.`
        if ($effects[$last]['type'] === 'named_cards' && preg_match('/^(?:Then )?that player shuffles, then draws a card for each card exiled from their hand this way$/i', $sentence)) {
            $effects[$last]['draws'] = true;

            return true;
        }
        if ($effects[$last]['type'] === 'named_cards' && preg_match('/^(?:Then )?that player shuffles, then creates (an? .+ token) for each card exiled from their hand this way$/i', $sentence, $m)
            && count($tokens = self::createdTokens("create {$m[1]}") ?? []) === 1 && array_diff_key($tokens[0], ['type' => 1, 'amount' => 1, 'token' => 1]) === []) {
            $effects[$last]['makes'] = $tokens[0]['token'];

            return true;
        }
        // `Return target creature card from your graveyard to the battlefield. It gains haste.`
        if ($effects[$last]['type'] === 'reanimate' && preg_match('/^(?:It|That creature) gains haste$/', $sentence)) {
            $effects[] = ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => ['haste'], 'sameTarget' => true];

            return true;
        }
        // `… It gains "If CARDNAME would die, exile it instead."`: for as long as it is there.
        if ($effects[$last]['type'] === 'reanimate' && preg_match('/^(?:It|That creature) gains ((?:(?! until |"$).)+"?)$/', $sentence, $m) && ($keywords = self::keywordList($m[1])) !== null) {
            $effects[] = ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => [self::LASTS.'always', ...$keywords], 'sameTarget' => true];

            return true;
        }
        // `You may create a token that's a copy of … . That token gains haste. Exile it …`: about the token, when there is one.
        if ($effects[$last]['type'] === 'optional_cost' && self::isFreeChoice($effects[$last]) && in_array(end($effects[$last]['then'])['type'] ?? null, ['token', 'copy_token'], true)
            && preg_match('/\b(?:(?:That|that|The|the) tokens?|(?:Those|those) tokens|[Ii]t|[Tt]hem|They)\b/', $sentence) && ! str_starts_with($sentence, 'If ') && self::modifies($sentence, $effects[$last]['then'])) {
            return true;
        }
        // `Create a token that's a copy of … . The token enters tapped and attacking.`
        if ($effects[$last]['type'] === 'copy_token' && preg_match('/^(?:The|That) token enters tapped( and attacking)?$/', $sentence, $m)) {
            $effects[$last][isset($m[1]) ? 'attacking' : 'tapped'] = true;

            return true;
        }
        if ((isset($effects[$last]['target']) || isset($effects[$last]['sameTarget'])) && preg_match('/ (?:a copy|copies) of /', $sentence) && self::aimedCopies($sentence, $effects)) {
            return true;
        }
        // `Exile target creature card from a graveyard. CARDNAME becomes a copy of that card.`, `… Create a token that's a copy of it.`
        if (isset($effects[$last]['target']) && self::isObjectTarget($effects[$last]['target'])
            && preg_match('/^(?:If you exiled a card this way, )?(.+ (?:a copy|copies) of )(?:it|that (?:card|creature|permanent|artifact|enchantment|land)|the exiled card)(?=,|$| until | for as long as )(.*)$/', $sentence, $m)
            && ($copy = self::copiedToken("{$m[1]}THATONE{$m[2]}") ?? self::becomesCopy("{$m[1]}THATONE{$m[2]}")) !== null) {
            $effects[] = ['sameTarget' => true] + array_diff_key($copy, ['entering' => true]);

            return true;
        }
        if (preg_match("/^If you (?:do|don't)\b/", $sentence)) {
            $effects[$last] = self::asFind($effects[$last]);
        }
        if (in_array($effects[$last]['type'], ['from_hand', 'from_exile'], true) || $effects[$last]['type'] === 'find' && ! isset($effects[$last]['who'])) {
            if (preg_match('/^(?:It|That (?:creature|permanent|artifact)) gains haste(?: until end of turn)?$/', $sentence) && ($effects[$last]['to'] ?? 'battlefield') === 'battlefield') {
                $effects[$last]['haste'] = true;

                return true;
            }
            // `If it's a Wolf or Werewolf, …`, `If you put a Cave onto the battlefield this way, …`: about the one that was put there.
            if ($effects[$last]['type'] === 'from_hand' && array_intersect_key($effects[$last], ['count' => 0, 'then' => 0]) === []
                && preg_match('/^If (?:it\'s|that card is|you put) (an? [^,]+?)(?: onto the battlefield this way)?, (.+)$/', $sentence, $m)) {
                $then = array_slice(self::effects("Untap target permanent. If it's {$m[1]}, {$m[2]}.") ?? [], 1);
                if ($then === [] || array_column($then, 'target') !== []) {
                    return false;
                }
                $effects[$last] += ['then' => $then, 'about' => true];

                return true;
            }
            // `If you don't put a card into your hand this way, create a Food token.`
            if ($effects[$last]['type'] === 'find') {
                $sentence = (string) preg_replace("/^If you (do|don't) (?:put|find|reveal) an? (?:[a-z]+ )?card (?:into your hand |onto the battlefield )?this way, /", 'If you $1, ', $sentence);
            }
            // `If you do, draw a card.`, `If you don't, draw a card.`: about nothing else that happened.
            if (preg_match("/^If you (do|don't), (.+)$/", $sentence, $m) && ! isset($effects[$last][$m[1] === 'do' ? 'then' : 'else']) && ($follows = self::effects(ucfirst($m[2]).'.')) !== null
                && array_column($follows, 'target') === [] && array_column($follows, 'sameTarget') === []) {
                $effects[$last][$m[1] === 'do' ? 'then' : 'else'] = $follows;

                return true;
            }
        }
        // Kiki-Jiki: `Create a token that's a copy of target creature you control. It gains haste.`
        if ($effects[$last]['type'] === 'copy_token' && preg_match('/^(?:(?:It|That token) gains|They gain|Those tokens gain) haste(?: until end of turn)?$/', $sentence)) {
            $effects[$last]['haste'] = true;

            return true;
        }
        if ($effects[$last]['type'] === 'each_done' && array_column($effects[$last]['effects'], 'type') === ['copy_token'] && preg_match('/^(?:They|Those tokens) gain haste$/', $sentence)) {
            $effects[$last]['effects'][0]['haste'] = true;

            return true;
        }
        // "It gains haste. Exile it at the beginning of the next end step." after a token or a creature returned to the battlefield.
        $isPump = fn (array $effect): bool => $effect['type'] === 'pump' && ($effect['sameTarget'] ?? $effect['those'] ?? false) || $effect['type'] === 'each_done' && array_column($effect['effects'], 'type') === ['pump'];
        for ($made = $last; $made > 0 && $isPump($effects[$made]); $made--);
        // `For each of them, create a token that's a copy of it. … Exile them at the beginning of the next end step.`
        if ($effects[$made]['type'] === 'each_done' && array_column($effects[$made]['effects'], 'type') === ['copy_token']
            && preg_match('/^(Exile|Sacrifice) (?:them|those tokens|the tokens) at the beginning of the next end step$|^At the beginning of the next end step, (exile|sacrifice) (?:them|those tokens|the tokens)$/', $sentence, $m)) {
            $effects[$made]['effects'][0]['endStep'] = strtolower($m[2] ?? $m[1]);

            return true;
        }
        if (in_array($effects[$made]['type'], ['token', 'reanimate', 'copy_token', 'from_hand', ...(($effects[$made]['to'] ?? '') === 'battlefield' ? ['find', 'from_exile'] : [])], true)
            && preg_match('/^(Exile|Sacrifice) (?:it|them|that token|those tokens|the tokens?|that (?:creature|permanent|artifact)) at the beginning of the next end step$|^At the beginning of the next end step, (exile|sacrifice) (?:it|them|that (?:creature|permanent|artifact|token))$/', $sentence, $m)) {
            $effects[$made]['endStep'] = strtolower($m[2] ?? $m[1]);
            // `Put up to two target creature cards … onto the battlefield. … Sacrifice them …`
            foreach (preg_match('/\b(?:them|those tokens)\b/', $sentence) ? $effects : [] as $i => $effect) {
                if ($effect['type'] === 'reanimate' && $effects[$made]['type'] === 'reanimate') {
                    $effects[$i]['endStep'] = $effects[$made]['endStep'];
                }
            }

            return true;
        }
        if (preg_match('/^If you do, draw (\w+) cards?$/', $sentence, $m) && is_int($n = self::amount($m[1])) && $effects[$last]['type'] === 'discard' && ($effects[$last]['may'] ?? false)) {
            $effects[$last]['draw'] = $n;

            return true;
        }
        // `Target player loses 2 life. Tap all creatures that player controls.`
        if (($group = self::groupOfPlayer($sentence, $effects)) !== null) {
            array_push($effects, ...$group);

            return true;
        }
        // `You may draw a card. If you do, discard a card.`, `… If you don't, scry 1.`: they are asked once, about all of it.
        // Something that can be paid (`You may tap CARDNAME.`) is a cost instead; see CostText.
        if (preg_match("/^If you (do|don't), (.+)$/", $sentence, $m) && self::isFreeChoice($effects[$last]) && ! isset($effects[$last]['else'])
            && self::costedEffects(rtrim($effects[$last]['text'], '.').'. If you do, draw a card') === null
            && ($more = self::effects(ucfirst($m[2]))) !== null && array_column($more, 'target') === []) {
            $effects[$last]['text'] = rtrim($effects[$last]['text'], '.').'. '.$sentence;
            $effects[$last] = $m[1] === 'do' ? ['then' => [...$effects[$last]['then'], ...$more]] + $effects[$last] : $effects[$last] + ['else' => $more];

            return true;
        }
        // `Then it fights target creature an opponent controls.`
        if (($fought = self::fights($sentence, $effects)) !== null) {
            array_push($effects, ...$fought);

            return true;
        }
        // `Put a +1/+1 counter on each creature you control. Those creatures gain trample until end of turn.`: the same creatures.
        if (preg_match('/^Those creatures ((?:gain|get) .+ until end of turn)$/', $sentence, $m) && ($effects[$last]['type'] ?? null) === 'counters' && ($effects[$last]['each'] ?? null) === 'yours'
            && ! ($effects[$last]['other'] ?? false) && ($team = self::effects('Creatures you control '.$m[1])) !== null) {
            array_push($effects, ...$team);

            return true;
        }
        // `Exile target card from a graveyard. If it was a creature card, you gain 2 life.`: checked against the card exiled.
        if (preg_match('/^If it was an? (creature|land|artifact|enchantment|instant|sorcery|noncreature|nonland) card, (.+)$/', $sentence, $m)
            && ($effects[$last]['type'] ?? null) === 'exile' && in_array(ltrim($effects[$last]['target'] ?? '', '?'), ['card_graveyard', 'creature_card_graveyard', 'card_graveyard_nonbasic', 'card_graveyard_opponent', 'creature_card_graveyard_opponent'], true)
            && ($then = self::effects($m[2])) !== null && array_filter($then, fn (array $effect) => isset($effect['target'])) === []) {
            foreach ($then as $effect) {
                $effects[] = $effect + ['ifItWas' => $m[1]];
            }

            return true;
        }
        // `Clash with an opponent. If you win, …`: those effects only when the clash is won.
        if (preg_match("/^If you (win|don't win), (.+)$/", $sentence, $m) && in_array('clash', array_column($effects, 'type'), true)
            && (($won = self::effects($m[2])) !== null || ($won = self::thatCreature($m[2], $effects)) !== null)) {
            foreach ($won as $effect) {
                $effects[] = $effect + ['ifWon' => $m[1] === 'win'];
            }

            return true;
        }
        // `Create two … tokens. Clash with an opponent. If you win, those creatures gain …`: what came before the clash.
        if ($last > 0 && $effects[$last]['type'] === 'clash' && preg_match('/^If you win, (those .+)$/', $sentence, $m)) {
            $so = array_slice($effects, 0, -1);
            if (self::modifies(ucfirst($m[1]), $so) && count($so) === count($effects)) {
                $effects[] = end($so) + ['ifWon' => true];

                return true;
            }
        }
        // `You may clash with an opponent. If you win, …`: only what comes after a clash that they chose.
        if (preg_match('/^If you win, (.+)$/', $sentence, $m) && $effects[$last]['type'] === 'optional_cost' && self::isFreeChoice($effects[$last]) && end($effects[$last]['then'])['type'] === 'clash'
            && ($won = self::effects($m[1])) !== null && array_column($won, 'target') === []) {
            $effects[$last]['then'] = [...$effects[$last]['then'], ...array_map(fn (array $effect) => $effect + ['ifWon' => true], $won)];
            $effects[$last]['text'] .= '. '.rtrim($sentence, '.');

            return true;
        }
        // Fire Prophecy: `You may put a card from your hand on the bottom of your library. If you do, draw a card.`
        if ($sentence === 'You may put a card from your hand on the bottom of your library') {
            $effects[] = ['type' => 'bottom_draw', 'draw' => false];

            return true;
        }
        if ($sentence === 'If you do, draw a card' && ($effects[$last]['type'] ?? '') === 'bottom_draw') {
            $effects[$last]['draw'] = true;

            return true;
        }
        // The Pacts: `At the beginning of your next upkeep, pay {2}{G}{G}. If you don't, you lose the game.`; see Game::$pacts.
        if (preg_match("/^If you don't, you lose the game$/", $sentence) && $effects[$last]['type'] === 'pact') {
            $effects[$last]['lose'] = true;

            return true;
        }
        // `Prevent the next 3 damage … You gain life equal to the damage prevented this way.`: see Game::dealDamage().
        if ($sentence === 'You gain life equal to the damage prevented this way' && $effects[$last]['type'] === 'prevent') {
            $effects[$last]['gain'] = true;

            return true;
        }
        if ($sentence === 'Then shuffle' || $sentence === 'Then that player shuffles') {
            $effects[] = ['type' => 'shuffle'] + ($sentence === 'Then shuffle' ? [] : ['that' => true, 'sameTarget' => true]);

            return true;
        }
        if (preg_match("/^(?:(?:It|They|CARDNAME|That (?:creature|permanent)) can't be regenerated|(?:If it's a creature, it|It|That creature) can't be regenerated this turn)$/", $sentence) && in_array($effects[$last]['type'], ['destroy', 'damage'], true)) {
            $effects[$last]['noRegen'] = true;

            return true;
        }
        // "Those creatures don't untap during their controller's next untap step." / "Put a stun counter on each of them." after tapping.
        $tapped = [];
        // `When this Aura enters, tap enchanted creature. It doesn't untap …` reads the same way.
        for ($i = $last; isset($effects[$i]) && $effects[$i]['type'] === 'tap' && (isset($effects[$i]['target']) || isset($effects[$i]['all']) || isset($effects[$i]['each']) || ($effects[$i]['enchanted'] ?? false)); $i--) {
            $tapped[] = $i;
        }
        $freeze = preg_match("/^(?:It|They|That creature|Those creatures|That permanent|Those permanents) (?:doesn't|don't) untap during (?:its|their) (?:controller's next untap step|controllers' next untap steps)$/i", $sentence);
        // `At end of combat, tap each creature … . Those creatures don't untap …`
        if ($freeze && in_array($effects[$last]['type'], ['later', 'each_done'], true) && isset($effects[$last]['effects'])) {
            return self::modifies($sentence, $effects[$last]['effects']);
        }
        // `If you control a Forest, those creatures don't untap …`; see UntapText.
        if ((count($tapped) > 1 || isset($effects[$last]['distinctTargets'])) && preg_match('/^If (.+), put a '.self::HOAR.' counter on each of them$/', $sentence, $m) && ($if = self::condition($m[1])) !== null) {
            foreach ($tapped as $i) {
                $effects[$i]['freeze'] = $if;
            }

            return true;
        }
        $freeze = $freeze || preg_match('/^Put a '.self::HOAR.' counter on (?:it|that \w+|each of them)$/', $sentence);
        if ($tapped !== [] && ($freeze || preg_match('/^Put (?:a stun counter|a stun counters) on (?:it|that creature|that permanent|each of them)$/i', $sentence))) {
            foreach ($tapped as $i) {
                $effects[$i][$freeze ? 'freeze' : 'stun'] = $freeze ? true : 1;
            }

            return true;
        }
        if (preg_match('/^(?:It|They|That token|Those tokens) gains? haste until end of turn$/', $sentence) && $effects[$last]['type'] === 'token') {
            $effects[$last]['haste'] = true;

            return true;
        }
        // `Untap target creature. Put a +1/+1 counter and a flying counter on it.`: on the target before.
        if ((isset($effects[$last]['target']) && self::isObjectTarget($effects[$last]['target']) || ($effects[$last]['sameTarget'] ?? false)) && ! isset($effects[$last]['distinctTargets'])
            && preg_match('/^(?:Then )?([Pp]ut|[Rr]emove) (.+? counters?(?: from among [a-z ,]+)?) (?:on|from) (?:it|that (?:creature|permanent|land|artifact|planeswalker|Vehicle))$/', $sentence, $m)
            && ($put = self::countersOn(ucfirst($m[1])." {$m[2]} ".(strtolower($m[1]) === 'put' ? 'on' : 'from').' CARDNAME')) !== null) {
            array_push($effects, ...array_map(fn (array $effect) => ['sameTarget' => true] + array_diff_key($effect, ['self' => true]), $put));

            return true;
        }
        // `Tap target creature. Remove all counters from it.`
        if ((isset($effects[$last]['target']) && ! self::isAboutPlayer($effects[$last]['target']) || ($effects[$last]['sameTarget'] ?? false)) && preg_match('/^Remove all (?:([+-]\d\/[+-]\d|[a-z]+) )?counters from (?:it|that \w+)$/i', $sentence, $m)) {
            $effects[] = ['type' => 'remove_counters', 'amount' => 'all', 'kind' => ($m[1] ?? '') === '' ? 'any' : $m[1], 'sameTarget' => true];

            return true;
        }
        // `Transform target Incubator token you control. Double the number of +1/+1 counters on it.`
        if ((isset($effects[$last]['target']) && ! self::isAboutPlayer($effects[$last]['target']) || ($effects[$last]['sameTarget'] ?? false)) && preg_match('/^Double the number of (\S+) counters on (?:it|that \w+)$/i', $sentence, $m)) {
            $effects[] = ['type' => 'double_counters', 'sameTarget' => true] + ($m[1] === '+1/+1' ? [] : ['kind' => $m[1]]);

            return true;
        }
        // `Put a -1/-1 counter on target creature. You may tap or untap that creature.`
        if ((isset($effects[$last]['target']) && self::isObjectTarget($effects[$last]['target']) || ($effects[$last]['sameTarget'] ?? false)) && preg_match('/^(You may t|T)ap or untap (?:it|that \w+)$/', $sentence, $m)) {
            $effects[] = ['type' => 'tap_or_untap', 'may' => $m[1] !== 'T', 'sameTarget' => true];

            return true;
        }
        // `… Create a Monster Role token attached to it.`: to the target before.
        if ((isset($effects[$last]['target']) && ! self::isAboutPlayer($effects[$last]['target']) || ($effects[$last]['sameTarget'] ?? false)) && preg_match('/^(Create .+) attached to (?:it|that creature)$/', $sentence, $m)
            && ($role = self::createdTokens("{$m[1]} attached to CARDNAME")) !== null) {
            $effects[] = ['sameTarget' => true] + array_diff_key($role[0], ['self' => true]);

            return true;
        }
        // `Create two 1/1 … tokens. If you control a Forest, create three of those tokens instead.`
        if (preg_match('/^If (.+?), ((?:instead )?create .+)$/', $sentence, $m) && ! isset($effects[$last]['insteadIf']) && ($more = self::moreTokens($m[2], $effects)) !== null
            && ($if = self::staticCondition($m[1])) !== null && ! in_array($if, ['untapped', 'tapped', 'attacking', 'has_counter'], true)) {
            $effects[$last] += ['insteadIf' => $if, 'insteadAmount' => $more];

            return true;
        }
        // `… that's tapped and attacking. Exile that token at end of combat.`
        if (in_array($effects[$last]['type'], ['token', 'copy_token'], true) && preg_match('/^(Exile|Sacrifice) (?:it|them|that token|those tokens|the tokens?) at end of combat$/', $sentence, $m)) {
            $effects[$last]['endCombat'] = strtolower($m[1]);

            return true;
        }
        // `Target creature you control gets +1/+1 until end of turn. It endures 1.`: that creature, not the spell.
        if ((in_array($effects[$last]['target'] ?? null, self::CREATURE_KINDS, true) || $effects[$last]['type'] === 'reanimate' && isset($effects[$last]['target']) || ($effects[$last]['sameTarget'] ?? false))
            && preg_match('/^(?:It|That creature) (endures \w+|explores)$/i', $sentence, $m) && ($does = self::effect('CARDNAME '.lcfirst($m[1]))) !== null) {
            $effects[] = ['sameTarget' => true] + array_diff_key($does, ['self' => true]);

            return true;
        }
        // `If it's a Human, it also gains indestructible until end of turn.`: only when the same creature has that type as this resolves.
        if (preg_match("/^If it's an? ([A-Z][a-z]+), (it|that creature) also ((?:gets|gains) .+ until end of turn)$/", $sentence, $m) && ($subtype = self::subtypeOf($m[1])) !== null
            && (isset($effects[$last]['target']) || ($effects[$last]['sameTarget'] ?? false)) && self::modifies(ucfirst($m[2]).' '.$m[3], $effects)) {
            $effects[array_key_last($effects)]['ifTargetSubtype'] = $subtype;

            return true;
        }
        // `CARDNAME deals 2 damage to any target. If you control a Goblin, it deals 3 damage instead.`: the larger amount when the condition holds as it resolves.
        if (preg_match('/^If (.+?), (?:it|CARDNAME) deals (\w+) damage instead$/', $sentence, $m) && ($effects[$last]['type'] ?? null) === 'damage' && is_int($effects[$last]['amount'] ?? null)
            && is_int($n = self::amount($m[2])) && ($if = self::staticCondition($m[1])) !== null
            && ! in_array($if, ['untapped', 'tapped', 'attacking', 'has_counter'], true)) {
            $effects[$last] += ['insteadIf' => $if, 'insteadAmount' => $n];

            return true;
        }
        // `Draw a card. If you control three or more artifacts, draw two cards instead.`, `… put two +1/+1 counters on it instead.`: the same effect with the larger amount.
        if (preg_match('/^If (.+?), (.+) instead$/', $sentence, $m) && is_int($effects[$last]['amount'] ?? null) && ! isset($effects[$last]['insteadIf'])
            && ($if = self::staticCondition($m[1])) !== null && ! in_array($if, ['untapped', 'tapped', 'attacking', 'has_counter'], true)
            && ($then = self::sentenceEffects(isset($effects[$last]['target']) ? (string) preg_replace(['/ on \K(?:it|that creature)$/', '/^that player(?= )/'], (string) array_search($effects[$last]['target'], self::TARGETS, true), $m[2]) : $m[2])) !== null
            && count($then) === 1 && is_int($then[0]['amount'] ?? null) && array_diff_key($then[0], ['amount' => true]) == array_diff_key($effects[$last], ['amount' => true])) {
            $effects[$last] += ['insteadIf' => $if, 'insteadAmount' => $then[0]['amount']];

            return true;
        }
        // `Target creature gets -1/-1 until end of turn. If you control a Zombie, that creature gets -3/-3 until end of turn instead.`: the larger pump.
        if (preg_match('/^If (.+?), (?:it|that creature) (gets [+-]\d+\/[+-]\d+ until end of turn) instead$/', $sentence, $m) && ($effects[$last]['type'] ?? null) === 'pump'
            && isset($effects[$last]['target']) && ! isset($effects[$last]['insteadIf']) && ($if = self::staticCondition($m[1])) !== null && ! in_array($if, ['untapped', 'tapped', 'attacking', 'has_counter'], true)
            && ($then = self::sentenceEffects('Target creature '.$m[2])) !== null && count($then) === 1 && ($then[0]['type'] ?? null) === 'pump' && ($then[0]['keywords'] ?? []) === []) {
            $effects[$last] += ['insteadIf' => $if, 'instead' => ['power' => $then[0]['power'], 'toughness' => $then[0]['toughness']]];

            return true;
        }
        // `If it's your turn, it also gains first strike …`, `If you control a Knight, it also gets …`: a condition about the game, checked as it resolves.
        if (preg_match("/^If (.+?), (it|that creature) also ((?:gets|gains) .+ until end of turn)$/", $sentence, $m) && ($if = self::staticCondition($m[1])) !== null
            && ! in_array($if, ['untapped', 'tapped', 'attacking', 'has_counter'], true)
            && (isset($effects[$last]['target']) || ($effects[$last]['sameTarget'] ?? false)) && self::modifies(ucfirst($m[2]).' '.$m[3], $effects)) {
            $effects[array_key_last($effects)]['ifCondition'] = $if;

            return true;
        }
        // `If it isn't a creature, it becomes a 0/0 creature …`: asked of what the step before was about, as it is now.
        if (preg_match("/^If (?:it|that \\w+|the token)(?:'s| is|( isn't| is not)) (?:an? )?([^,]+), ((?:it|that \\w+) )(?:also )?(gains .+)$/", $sentence, $m) && ($about = ObjectText::read($m[2], true)) !== null
            && $about['length'] === strlen($m[2]) && $about['noun'] === '' && ! preg_match('/#|^other/', $about['selector'])) {
            $so = $effects;
            if (self::modifies(ucfirst($m[3]).$m[4], $so)) {
                $effects = $so;
                $effects[array_key_last($effects)]['ifIt'] = ($m[1] !== '' ? 'not:' : '').$about['selector'];

                return true;
            }
        }
        // `You may put three +1/+1 counters on target land you control. If you do, that land becomes …`
        if (preg_match('/^If you do, ((?:it|that \w+) gains .+|put .+ counters? on (?:it|that \w+))$/', $sentence, $m) && self::isFreeChoice($effects[$last]) && isset($effects[$last]['target'])) {
            $then = $effects[$last]['then'];
            if (self::modifies(ucfirst($m[1]), $then) && count($then) === count($effects[$last]['then']) + 1) {
                $effects[$last]['then'] = $then;

                return true;
            }
        }
        // `Return it to the battlefield under your control. That creature becomes …`: what the step before made or moved.
        if ((in_array($effects[$last]['type'], self::MAKERS, true) || $effects[$last]['type'] === 'top' && in_array('battlefield', array_column($effects[$last]['acts'], 'to'), true)) && ! isset($effects[$last]['target']) && ! ($effects[$last]['sameTarget'] ?? false)
            && preg_match('/^(?:It|They|(?:That|The|Those) \w+|Each of (?:them|those \w+)) gains? (.+?) until end of turn$/', $sentence, $m) && ($keywords = self::keywordList($m[1])) !== null) {
            $effects[] = ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => $keywords, 'those' => true];

            return true;
        }
        // "It gains haste until end of turn." after an effect with a target: the same creature. `It must be blocked this turn if able.` reads the same way.
        $sentence = (string) preg_replace('/^(It|That creature) must be blocked this turn if able$/', '$1 gains must be blocked if able until end of turn', $sentence);
        if ((isset($effects[$last]['target']) || ($effects[$last]['sameTarget'] ?? false))
            && preg_match('/^(?:Then )?(?:[Ii]t|[Tt]hat (?:creature|land|artifact|permanent|enchantment|planeswalker|Vehicle|token)) (?:gets ([+-]\d+)\/([+-]\d+)(?: and gains (.+?))?|gains (.+?)) until end of turn$/', $sentence, $m)
            && ($keywords = self::keywordList(($m[3] ?? '') !== '' ? $m[3] : ($m[4] ?? ''))) !== null) {
            $effects[] = ['type' => 'pump', 'power' => (int) ($m[1] ?? 0), 'toughness' => (int) ($m[2] ?? 0), 'keywords' => $keywords, 'sameTarget' => true];

            return true;
        }

        return false;
    }

    /** Keywords that are abilities of their own, not something the engine asks a permanent for. */
    private const string ABILITY_KEYWORDS = '/^(vanishing|annihilator|firebending|afflict|afterlife|mobilize|soulshift|outlast|extort|mentor|training|ingest|equip|crew)(?: \d+|(?: [A-Z][a-z]+)? (?:\{[\w\/]+\})+)?$/';

    /**
     * `flying and first strike` => keywords, or null when one is not a keyword.
     *
     * @param string $text
     *
     * @return string[]|null
     */
    private static function keywordList(string $text): ?array
    {
        if (trim($text) === '') {
            return [];
        }
        $text = self::protections($text);
        // `haste and your choice of flying or trample`, `protection from the chosen color`; see ChoiceText.
        if (preg_match('/^(?:(.+?),? and )?(your choice of .+|protection from \w+ or from the color of your choice)$/', $text, $m)) {
            return ($others = self::keywordList($m[1])) === null || ($one = self::oneOfKeywords($m[2])) === null ? null : [...$others, $one];
        }
        $words = array_map(function (string $word): string {
            $word = trim($word);
            if (preg_match('/^protection from (?!\{)(.+)$/i', $word, $m)) {
                return self::protection($m[1]) ?? strtolower($word);
            }
            if (preg_match('/^hexproof from (?!\{)(.+)$/i', $word, $m) && ($from = self::fromWhat($m[1])) !== null) {
                return "hexproof from {{$from}}";
            }

            return str_contains($word, '{') ? $word : strtolower($word);
        }, preg_split('/,\s*(?:and\s+)?|\s+and\s+/', $text));
        foreach ($words as $word) {
            // An ability in quotes or a phrase about combat; see QuotedText and CombatText.
            if (preg_match('/^(?:'.self::QUOTED.'|'.self::RULED.')$/', $word)) {
                continue;
            }
            // See Game::protectedFrom().
            if (preg_match('/^protection from (?:white|blue|black|red|green|colorless|artifacts|creatures|enchantments|instants|sorceries|planeswalkers|sub:\w+|(?:spell )?\{[^{}]*\})$|^hexproof from \{/', $word)) {
                continue;
            }
            if (preg_match('/^(?:(?:toxic|bushido) \d+|'.self::SHARES.'(?:landwalk|protection) of (?:grave|exiled|yours))$/', $word)) {
                continue;
            }
            // A granted ward: see Game::wardCost().
            if (preg_match('/^ward \{\d+\}$/', $word)) {
                continue;
            }
            // `afflict 1`, `extort`, `outlast {2}`: an ability written as one word, given as any other; see QuotedText.
            if (preg_match(self::ABILITY_KEYWORDS, $word, $kind) && self::isRead(ucfirst($word), $kind[1] === 'equip' ? 'artifact — Equipment' : ($kind[1] === 'crew' ? 'artifact — Vehicle' : 'creature'))) {
                $words[array_search($word, $words, true)] = self::GIVEN.ucfirst($word);

                continue;
            }
            // `It must be blocked this turn if able.`: read as a keyword until end of turn (see TextParser::sentenceEffects() and Game::blockersAllowed()).
            if (! in_array($word, CardDefinition::KEYWORDS, true) && ! in_array($word, ['must be blocked if able', 'all creatures able to block it do so'], true)) {
                return null;
            }
        }

        return $words;
    }

    /**
     * An amount: `3`, `three`, `a` or `X`.
     *
     * @param string $text
     *
     * @return int|string|null An int, `X`, or null when it is not an amount.
     */
    public static function amount(string $text): int|string|null
    {
        $text = strtolower($text);
        if (ctype_digit($text)) {
            return (int) $text;
        }
        if ($text === 'x') {
            return 'X';
        }

        return self::NUMBERS[$text] ?? null;
    }

    /**
     * An ability that asks how often it has resolved this turn, or that is
     * done once each turn: with something of its own for the `@` that stands
     * for `this ability`, and writing down each time that it resolves.
     *
     * @param array $ability
     *
     * @return array
     */
    private static function countingItself(array $ability): array
    {
        $said = (string) json_encode($ability['effects'] ?? []);
        if (! str_contains($said, ' @')) {
            return $ability;
        }
        $effects = str_contains($said, 'times resolved @') ? [['type' => 'counted', 'deed' => 'resolved @'], ...$ability['effects']] : $ability['effects'];
        $key = (string) crc32($ability['text']);
        array_walk_recursive($effects, function (mixed &$value) use ($key): void {
            $value = is_string($value) ? (string) preg_replace('/\b(resolved|once|activated) @/', "$1 {$key}", $value) : $value;
        });

        return ['effects' => $effects] + $ability;
    }

    /**
     * One sentence of an instant or sorcery as an effect.
     *
     * @param string $sentence Without its final period.
     *
     * @return array|null
     */
    public static function effect(string $sentence): ?array
    {
        return self::remembered('effect', $sentence);
    }

    /** Reads a sentence for {@see effect()}. */
    private static function readEffect(string $sentence): ?array
    {
        $targets = self::$targets ??= implode('|', array_map(fn ($phrase) => preg_quote($phrase, '/'), array_keys(self::TARGETS)));
        $s = $sentence;

        // Adapt and monstrosity (rules 701.46 and 701.37).
        if (preg_match('/^(adapt|monstrosity) (\d+)$/i', $s, $m)) {
            return ['type' => strtolower($m[1]), 'amount' => (int) $m[2], 'self' => true];
        }
        if ($s === 'sacrifice CARDNAME' || $s === 'Sacrifice CARDNAME' || $s === 'sacrifice it' || $s === 'Sacrifice it') {
            return ['type' => 'sacrifice', 'self' => true];
        }
        if (preg_match('/^exile CARDNAME$/i', $s)) {
            return ['type' => 'exile', 'self' => true];
        }
        // `Draw a card and reveal it. If it isn't a land card, discard it.`
        if (preg_match('/^discard the drawn card$/i', $s)) {
            return ['type' => 'discard', 'amount' => 1, 'drawn' => true];
        }
        // The God-Eternals: `put it into its owner's library third from the top`.
        if (preg_match("/^put CARDNAME into (?:its owner's|your) library (second|third|fourth|fifth|sixth|seventh) from the top$/i", $s, $m)) {
            return ['type' => 'top_self', 'self' => true, 'under' => array_search(strtolower($m[1]), ['', 'second', 'third', 'fourth', 'fifth', 'sixth', 'seventh'], true)];
        }
        // Explore (rule 701.44).
        if (preg_match('/^(?:CARDNAME|target creature(?<yours> you control)?) explores(?<x> X times)?$/i', $s, $m)) {
            return ['type' => 'explore'] + (str_starts_with($s, 'CARDNAME') ? ['self' => true] : ['target' => ($m['yours'] ?? '') === '' ? 'creature' : 'creature_you_control']) + (isset($m['x']) ? ['amount' => 'X'] : []);
        }
        if (preg_match("/^CARDNAME deals (\\w+) damage to ({$targets})$/i", $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'damage', 'amount' => $n, 'target' => self::TARGETS[strtolower($m[2])]];
        }
        // Serendib Efreet: "you" is the spell or ability's controller, without targeting them.
        // `CARDNAME deals 2 damage to another creature you control`: whoever controls it chooses which.
        if (preg_match('/^CARDNAME deals (\w+) damage to (?:an?|(another)) (.+ you control)$/i', $s, $m) && is_int($n = self::amount($m[1])) && ($which = self::whichPermanents($m[3])) !== null) {
            return ['type' => 'damage', 'amount' => $n, 'among' => $which.($m[2] === '' ? '' : '&other')];
        }
        if (preg_match('/^CARDNAME deals (\w+) damage to you$/i', $s, $m) && is_int($n = self::amount($m[1]))) {
            return ['type' => 'damage', 'amount' => $n, 'you' => true];
        }
        // Explore (the sorcery): `You may play an additional land this turn.`
        if (preg_match('/^you may play (?:an|(?:up to )?(\w+)) additional lands? this turn$/i', $s, $m) && (is_int($n = self::amount($m[1] ?? 'one')) || $n === 'X')) {
            return ['type' => 'extra_land'] + ($n === 1 ? [] : ['amount' => $n]);
        }
        // `When CARDNAME enters, it fights up to one target creature you don't control.` / `… you may have it fight target creature …`: choosing no target declines.
        if (preg_match("/^(?:(?:CARDNAME|it) fights (up to one )?|you may have (?:CARDNAME|it) fight (?:up to one )?)(target creature you don't control|target creature an opponent controls|another target creature|target creature)$/i", $s, $m)) {
            $optional = ($m[1] ?? '') !== '' || stripos($s, 'you may') === 0;

            return ['type' => 'fight', 'target' => ($optional ? '?' : '').self::TARGETS[strtolower($m[2])], 'mutual' => true, 'selfFight' => true];
        }
        // `Double the number of +1/+1 counters on target creature.`
        if (preg_match("/^double the number of \\+1\\/\\+1 counters on ({$targets}|CARDNAME)$/i", $s, $m)
            && ($m[1] === 'CARDNAME' || in_array(self::TARGETS[strtolower($m[1])], self::CREATURE_KINDS, true))) {
            return ['type' => 'double_counters'] + ($m[1] === 'CARDNAME' ? ['self' => true] : ['target' => self::TARGETS[strtolower($m[1])]]);
        }
        // Infernal Phantom: `When CARDNAME dies, it deals damage equal to its power to any target.` (its power as it last was).
        if (preg_match("/^(?:CARDNAME|it) deals damage equal to its power to ({$targets})$/i", $s, $m)) {
            return ['type' => 'damage', 'amount' => 'self_power', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        // Rumbling Rockslide: `CARDNAME deals damage to target creature equal to the number of lands you control.`
        if (preg_match("/^CARDNAME deals damage to ({$targets}) equal to the number of (lands|creatures|artifacts|enchantments|Forests|Islands|Mountains|Plains|Swamps) you control$/i", $s, $m)) {
            return ['type' => 'damage', 'amount' => 'yours:'.$m[2], 'target' => self::TARGETS[strtolower($m[1])]];
        }
        if (preg_match('/^CARDNAME deals (\w+) damage to each (opponent|player)$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'damage', 'amount' => $n, 'each' => strtolower($m[2])];
        }
        // `CARDNAME deals 2 damage to each other creature.`: not CARDNAME itself.
        if (preg_match('/^CARDNAME deals (\w+) damage to each other creature$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'damage', 'amount' => $n, 'each' => 'creature_other'];
        }
        if (preg_match('/^CARDNAME deals (\w+) damage to each creature( without flying| with flying| your opponents control)?$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'damage', 'amount' => $n, 'each' => match ($m[2] ?? '') {
                ' without flying' => 'creature_without_flying',
                ' with flying' => 'creature_with_flying',
                ' your opponents control' => 'creature_opponents',
                default => 'creature',
            }];
        }
        if (preg_match('/^(?:you )?draw (\w+) cards?$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'draw', 'amount' => $n];
        }
        // Slow cantrips: a one-shot triggered draw, not a draw now or in the draw step.
        if (strcasecmp($s, "draw a card at the beginning of the next turn's upkeep") === 0) {
            return ['type' => 'draw_next_upkeep'];
        }
        // `Each player draws a card.`, `Each opponent gains 2 life.`: in turn order; see Game::applyEffect(). "Each other player" is each opponent.
        if (preg_match('/^each (player|opponent|other player) (draws (\w+) cards?|gains (\w+) life)$/i', $s, $m) && ($n = self::amount($m[3] !== '' ? $m[3] : $m[4])) !== null) {
            return ['type' => $m[3] !== '' ? 'draw' : 'gain_life', 'amount' => $n, 'each' => strtolower($m[1]) === 'player' ? 'player' : 'opponent'];
        }
        if (preg_match('/^target (player|opponent) draws (\w+) cards?$/i', $s, $m) && ($n = self::amount($m[2])) !== null) {
            return ['type' => 'draw', 'amount' => $n, 'target' => strtolower($m[1])];
        }
        // Baleful Mastery: `an opponent draws a card` (the next opponent; see Game::opponent()).
        if (preg_match('/^an opponent draws (\w+) cards?$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'draw', 'amount' => $n, 'opponent' => true];
        }
        if (preg_match('/^you gain (\w+) life$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'gain_life', 'amount' => $n];
        }
        if (preg_match('/^target player gains (\w+) life$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'gain_life', 'amount' => $n, 'target' => 'player'];
        }
        if (preg_match('/^(target player|target opponent) loses (\w+) life$/i', $s, $m) && ($n = self::amount($m[2])) !== null) {
            return ['type' => 'lose_life', 'amount' => $n, 'target' => self::TARGETS[strtolower($m[1])]];
        }
        if (preg_match('/^each opponent loses (\w+) life$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'lose_life', 'amount' => $n, 'each' => 'opponent'];
        }
        if (preg_match('/^each player loses (\w+) life$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'lose_life', 'amount' => $n, 'each' => 'player'];
        }
        if (preg_match("/^destroy ({$targets})$/i", $s, $m) && self::isPermanentTarget($m[1])) {
            return ['type' => 'destroy', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        if (preg_match('/^(exile|destroy) enchanted (?:creature|permanent|land|artifact|planeswalker)$/i', $s, $m)) {
            return ['type' => strtolower($m[1]), 'enchanted' => true];
        }
        // `Whenever CARDNAME becomes blocked by a creature, exile that creature until CARDNAME leaves the battlefield.`
        if (preg_match('/^exile THATONE until CARDNAME leaves the battlefield$/i', $s)) {
            return ['type' => 'exile', 'entering' => true, 'until' => true];
        }
        // `Exile all other artifacts until CARDNAME leaves the battlefield.`
        if (preg_match('/^(exile (?:all|each) .+) until CARDNAME leaves the battlefield$/i', $s, $m) && ($all = self::effect($m[1])) !== null && ($all['type'] ?? null) === 'exile' && isset($all['all'])) {
            return $all + ['until' => true];
        }
        if (preg_match("/^exile ({$targets})( until CARDNAME leaves the battlefield)?$/i", $s, $m) && (self::isPermanentTarget($m[1]) || (in_array(self::TARGETS[strtolower($m[1])], ['card_graveyard', 'creature_card_graveyard', 'card_graveyard_nonbasic', 'card_graveyard_opponent', 'creature_card_graveyard_opponent'], true) && ($m[2] ?? '') === ''))) {
            return ['type' => 'exile', 'target' => self::TARGETS[strtolower($m[1])]] + (($m[2] ?? '') !== '' ? ['until' => true] : []);
        }
        // Hideaway's payoff: `You may play the exiled card without paying its mana cost if each player has no cards in hand.`
        if (preg_match('/^(?:you may )?play the exiled card without paying its mana cost(?: if (.+))?$/i', $s, $m)) {
            $if = match (strtolower($m[1] ?? '')) {
                '' => '',
                'your library has twenty or fewer cards in it' => 'library_le 20',
                'each player has no cards in hand' => 'no_hands',
                'creatures you control have total power 10 or greater' => 'total_power 10',
                'you attacked with three or more creatures this turn' => 'attackers 3',
                'a library has twenty or fewer cards in it' => 'library_le 20 OR opp_library_le 20',
                default => self::condition($m[1]),
            };
            if ($if !== null) {
                return ['type' => 'play_hidden'] + ($if === '' ? [] : ['if' => $if]);
            }
        }
        if (preg_match('/^at the beginning of your next upkeep, pay '.self::COST.'$/i', $s, $m) && ! str_contains($m[1], 'X')) {
            return ['type' => 'pact', 'cost' => $m[1]];
        }
        // `Prevent all damage target creature would deal this turn.`; see Game::dealDamage().
        if (preg_match('/^prevent all damage (?:target creature would deal|that would be dealt by target creature) this turn$/i', $s)) {
            return ['type' => 'prevent_dealing', 'target' => 'creature'];
        }
        if (preg_match('/^prevent all combat damage that would be dealt this turn$/i', $s)) {
            return ['type' => 'fog'];
        }
        // The Ring tempts you (rule 701.54): see Game::temptWithRing().
        if (preg_match('/^the ring tempts you$/i', $s)) {
            return ['type' => 'ring'];
        }
        if (preg_match("/^damage can't be prevented this turn$/i", $s)) {
            return ['type' => 'no_prevention'];
        }
        if (preg_match("/^prevent (the next (\\d+|one|two|three|four|five)|all) damage that would be dealt to ({$targets}|CARDNAME|you) this turn$/i", $s, $m)
            && (in_array(strtolower($m[3]), ['cardname', 'you'], true) || in_array(self::TARGETS[strtolower($m[3])] ?? '', ['any', ...self::CREATURE_KINDS], true))) {
            $amount = strtolower($m[1]) === 'all' ? 'all' : self::amount($m[2]);
            $who = strtolower($m[3]);

            return ['type' => 'prevent', 'amount' => $amount] + match ($who) {
                'cardname' => ['self' => true],
                'you' => ['you' => true],
                default => ['target' => self::TARGETS[$who]],
            };
        }
        if (($turned = self::turnsOver($s)) !== null) {
            return $turned;
        }
        // An Infinity Stone; see effectSolve().
        if (preg_match('/^harness CARDNAME$/i', $s)) {
            return ['type' => 'solve', 'self' => true, 'harness' => true];
        }
        // A preparation card's later way to become prepared again; see CardDefinition::$prepare.
        if (preg_match('/^(?:CARDNAME|it) becomes prepared$/i', $s)) {
            return ['type' => 'prepare', 'self' => true];
        }
        if (preg_match("/^(?:you may )?shuffle (?:CARDNAME|it) into its owner's library$/i", $s)) {
            return ['type' => 'shuffle_self', 'self' => true];
        }
        // From where the cost has put it.
        if (preg_match('/^shuffle CARDNAME into your library from your graveyard$/i', $s)) {
            return ['type' => 'shuffle_self', 'self' => true, 'from' => GameObject::GRAVEYARD];
        }
        // `When CARDNAME dies, return it to the battlefield tapped under its owner's control.`: see Game::trigger().
        if (($returned = self::returned($s) ?? self::chooses($s)) !== null) {
            return $returned;
        }
        if (preg_match("/^put CARDNAME on your choice of the top or bottom of its owner's library$/i", $s)) {
            return ['type' => 'top_self', 'self' => true, 'either' => true];
        }
        if (preg_match("/^put CARDNAME on (the bottom|top) of its owner's library$/i", $s, $m)) {
            return ['type' => strtolower($m[1]) === 'top' ? 'top_self' : 'bottom_self', 'self' => true];
        }
        // `you may return CARDNAME to its owner's hand`: ask via optional_cost so the player may decline.
        if (preg_match("/^(you may )?return CARDNAME to its owner's hand$/i", $s, $m)) {
            if ($m[1] !== '') {
                return ['type' => 'optional_cost', 'text' => "You may return CARDNAME to its owner's hand", 'mana' => '', 'items' => [], 'then' => [['type' => 'bounce', 'self' => true]]];
            }

            return ['type' => 'bounce', 'self' => true];
        }
        if (preg_match("/^return ({$targets}) to its owner's hand$/i", $s, $m) && self::isPermanentTarget($m[1])) {
            return ['type' => 'bounce', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        if (preg_match('/^counter (target spell|target creature spell|target noncreature spell|target spell with mana value [1-4] or less|target spell that targets (?:you or )?a creature you control|target spell that targets you)$/i', $s, $m)) {
            return ['type' => 'counter', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        // Signed X: `Target creature gets -X/-X until end of turn.`
        // `…, where X is the number of creatures you control.`: X counted as it resolves.
        if (preg_match("/^({$targets}|CARDNAME) gets ([+-])X\/([+-])(X|0) until end of turn(?:, where X is the number of (creatures|lands|artifacts|enchantments) you control)?$/i", $s, $m)
            && ($m[1] === 'CARDNAME' || in_array(self::TARGETS[strtolower($m[1])], self::CREATURE_KINDS, true))) {
            return ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => [], 'xPump' => [$m[2] === '-' ? -1 : 1, $m[4] === '0' ? 0 : ($m[3] === '-' ? -1 : 1)]]
                + (($m[5] ?? '') !== '' ? ['amount' => 'yours:'.strtolower($m[5])] : [])
                + ($m[1] === 'CARDNAME' ? ['self' => true] : ['target' => self::TARGETS[strtolower($m[1])]]);
        }
        // `Target creature has base power and toughness 0/1 until end of turn.` (rule 613.4b); see Game::power().
        if (preg_match('/^CARDNAME has base power and toughness (\d+)\/(\d+) until end of turn$/', $s, $m)) {
            return ['type' => 'base_pt', 'power' => 0, 'toughness' => 0, 'keywords' => [], 'base' => [(int) $m[1], (int) $m[2]], 'self' => true];
        }
        if (preg_match("/^({$targets}) has base power and toughness (\\d+)\\/(\\d+) until end of turn$/i", $s, $m)
            && in_array(self::TARGETS[strtolower($m[1])], self::CREATURE_KINDS, true)) {
            return ['type' => 'base_pt', 'power' => 0, 'toughness' => 0, 'keywords' => [], 'base' => [(int) $m[2], (int) $m[3]], 'target' => self::TARGETS[strtolower($m[1])]];
        }
        // One of the two; see BecomeText::changedAsMuch().
        if (preg_match("/^(CARDNAME|that creature|{$targets}) becomes with base (power|toughness) (\d+) until end of turn$/i", $s, $m)) {
            return ['type' => 'base_pt', 'power' => 0, 'toughness' => 0, 'keywords' => [], 'base' => $m[2] === 'power' ? [(int) $m[3], null] : [null, (int) $m[3]]]
                + match (true) {
                    $m[1] === 'CARDNAME' => ['self' => true],
                    strtolower($m[1]) === 'that creature' => ['sameTarget' => true],
                    default => ['target' => self::TARGETS[strtolower($m[1])]],
                };
        }
        if (preg_match("/^({$targets}) gets ([+-]\\w+)\\/([+-]\\w+)(?: and gains (.+?))? until end of turn$/i", $s, $m)
            && in_array(self::TARGETS[strtolower($m[1])], self::CREATURE_KINDS, true)) {
            $power = self::signed($m[2]);
            $toughness = self::signed($m[3]);
            $keywords = self::keywordList($m[4] ?? '');
            if ($power !== null && $toughness !== null && $keywords !== null) {
                return ['type' => 'pump', 'power' => $power, 'toughness' => $toughness, 'keywords' => $keywords, 'target' => self::TARGETS[strtolower($m[1])]];
            }
        }
        if (preg_match('/^CARDNAME gets ([+-]\d+)\/([+-]\d+)(?: and gains (.+?))? until end of turn$/i', $s, $m)
            && ($keywords = self::keywordList($m[3] ?? '')) !== null) {
            return ['type' => 'pump', 'power' => (int) $m[1], 'toughness' => (int) $m[2], 'keywords' => $keywords, 'self' => true];
        }
        if (preg_match('/^CARDNAME gains (.+?) until end of turn$/i', $s, $m) && ($keywords = self::keywordList($m[1])) !== null) {
            return ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => $keywords, 'self' => true];
        }
        // Incubate (rule 701.53): an Incubator token with N +1/+1 counters and `{2}: Transform this artifact.`
        // `Put target creature on top of its owner's library.` / `… on the bottom …`
        if (preg_match("/^put ({$targets}) on (top|the bottom) of its owner's library$/i", $s, $m) && self::isPermanentTarget($m[1])) {
            return ['type' => 'tuck', 'target' => self::TARGETS[strtolower($m[1])], 'bottom' => strtolower($m[2]) !== 'top'];
        }
        if (preg_match("/^put ({$targets}) into its owner's library (second|third|fourth|fifth|sixth|seventh) from the top$/i", $s, $m) && self::isPermanentTarget($m[1])) {
            return ['type' => 'tuck', 'target' => self::TARGETS[strtolower($m[1])], 'nth' => ['second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'seventh' => 7][strtolower($m[2])]];
        }
        // Quarry Colossus.
        if (preg_match("/^put ({$targets}) into its owner's library just beneath the top (\\w+) cards of that library$/i", $s, $m) && self::isPermanentTarget($m[1]) && is_int($n = self::amount($m[2]))) {
            return ['type' => 'tuck', 'target' => self::TARGETS[strtolower($m[1])], 'beneath' => $n];
        }
        // What is taken from the stack without being countered; see StackText.
        if (($gone = self::offTheStack($s)) !== null) {
            return $gone;
        }
        // `Exile up to one target creature you own, then return it …`: any description of one target.
        if (preg_match("/^(exile (?:up to one )?(?:another |other )?target [^,]+), then return (?:that card|it) to the battlefield (?<tapped>tapped )?under (its owner's|your) control(?<attacks> tapped and attacking)?$/i", $s, $m) && ($m['tapped'].($m['attacks'] ?? '') !== '' || ! preg_match("/^exile {$targets}$/i", $m[1]))
            && count($exiled = self::plainSentence($m[1]) ?? []) === 1 && count($exiled[0]) === 2 && $exiled[0]['type'] === 'exile' && isset($exiled[0]['target']) && self::isObjectTarget($exiled[0]['target'])) {
            return ['type' => 'flicker', 'target' => $exiled[0]['target']] + ($m[3] === 'your' ? ['yours' => true] : []) + ($m['tapped'] === '' ? [] : ['tapped' => true]) + (($m['attacks'] ?? '') === '' ? [] : ['tapped' => true, 'attacking' => true]);
        }
        // Flicker: `Exile target creature you control, then return that card to the battlefield under its owner's control.`
        if (preg_match("/^exile ({$targets}), then return (?:that card|it) to the battlefield under (its owner's|your) control$/i", $s, $m) && self::isPermanentTarget($m[1])) {
            return ['type' => 'flicker', 'target' => self::TARGETS[strtolower($m[1])]] + ($m[2] === 'your' ? ['yours' => true] : []);
        }
        if (preg_match("/^exile CARDNAME, then return (?:that card|it|CARDNAME) to the battlefield (tapped |face down )?under (its owner's|your|an opponent's) control$/i", $s, $m)) {
            return ['type' => 'flicker', 'self' => true] + ($m[1] === 'face down ' ? ['down' => 'face down'] : []) + (['your' => ['yours' => true], 'an opponent\'s' => ['under' => true]][strtolower($m[2])] ?? []) + ($m[1] !== 'tapped ' ? [] : ['tapped' => true]);
        }
        // Scaled Herbalist: `You may put a land card from your hand onto the battlefield.`; see GraveyardText.
        if (($put = self::fromHand($s)) !== null) {
            return $put;
        }
        // Cackling Counterpart: `Create a token that's a copy of target creature you control.`
        // `CARDNAME becomes a copy of target land.`; see CopyText.
        if (($copy = self::copiedToken($s) ?? self::becomesCopy($s)) !== null) {
            return $copy;
        }
        // Populate (rule 701.32): which token is its controller's choice.
        if (preg_match('/^populate$/i', $s)) {
            return ['type' => 'populate'];
        }
        if (($worn = self::dealtToTheWearer($s)) !== null) {
            return $worn;
        }
        // Justice Strike: `Target creature deals damage to itself equal to its power.`
        // Asmoranomardicadaistinaculdacar: `Target creature deals 6 damage to itself.`
        if (preg_match("/^({$targets}) deals damage to itself equal to its power$/i", $s, $m) && in_array(self::TARGETS[strtolower($m[1])] ?? '', self::CREATURE_KINDS, true)) {
            return ['type' => 'self_damage', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        if (preg_match("/^({$targets}) deals (\\w+) damage to itself$/i", $s, $m) && in_array(self::TARGETS[strtolower($m[1])] ?? '', self::CREATURE_KINDS, true) && is_int($n = self::amount($m[2])) && $n > 0 && $n !== self::STAND_IN) {
            return ['type' => 'self_damage', 'target' => self::TARGETS[strtolower($m[1])], 'amount' => $n];
        }
        if ($s === 'Exchange CARDNAME with an Aura card in your hand') {
            return ['type' => 'aura_swap'];
        }
        if ($s === "Ignore CARDNAME's search prevention until end of turn") {
            return ['type' => 'ignore_search_ban'];
        }
        // `The owner of target nonland permanent puts it on their choice of the top or bottom of their library.`
        if (preg_match("/^(?:({$targets})'s owner|the owner of ({$targets})) puts it (.+)$/i", $s, $m) && self::isPermanentTarget($m[1] !== '' ? $m[1] : $m[2]) && ($where = self::ownersChoice($m[3])) !== null) {
            return ['type' => 'tuck', 'target' => self::TARGETS[strtolower($m[1] !== '' ? $m[1] : $m[2])]] + $where;
        }
        // Amass (rule 701.47): `Amass Orcs 2`, or the older `Amass 2` (Zombies).
        if (preg_match('/^amass (?:([A-Z][a-z]+) )?(\w+)$/i', $s, $m) && is_int($n = self::amount($m[2])) && $n > 0) {
            return ['type' => 'amass', 'amount' => $n, 'subtype' => $m[1] !== '' ? ucfirst(preg_replace('/s$/', '', $m[1])) : 'Zombie'];
        }
        // Earthbend (TLA): see Game's `earthbend` effect.
        if (preg_match('/^earthbend (\w+)$/i', $s, $m) && is_int($n = self::amount($m[1])) && $n > 0) {
            return ['type' => 'earthbend', 'amount' => $n, 'target' => self::TARGETS['target land you control']];
        }
        if (preg_match('/^incubate (\w+)(?: (twice|\w+ times))?$/i', $s, $m) && is_int($n = self::amount($m[1]))
            && is_int($times = ['' => 1, 'twice' => 2][$m[2] ?? ''] ?? self::amount(explode(' ', $m[2])[0]))) {
            return ['type' => 'incubate', 'amount' => $n] + ($times === 1 ? [] : ['often' => $times]);
        }
        // Connive (rule 701.50): draw a card, then discard a card; a nonland discard puts a +1/+1 counter on it.
        if (preg_match('/^(?:CARDNAME|it) connives(?: (\w+))?$/i', $s, $m) && (! isset($m[1]) || self::amount($m[1]) !== null)) {
            return ['type' => 'connive', 'self' => true] + (isset($m[1]) ? ['amount' => self::amount($m[1])] : []);
        }
        // `Target creature you control connives.`: its controller (you) draws and discards.
        if (preg_match('/^(up to one )?target ((?:attacking )?creature you control|attacking creature) connives(?: (\w+))?$/i', $s, $m) && (! isset($m[3]) || self::amount($m[3]) !== null)) {
            return ['type' => 'connive', 'target' => ($m[1] === '' ? '' : '?').(str_starts_with($m[2], 'attacking') ? '{creature&attacking&you}' : self::TARGETS['target creature you control'])] + (isset($m[3]) ? ['amount' => self::amount($m[3])] : []);
        }
        if (preg_match('/^you lose (\w+) life$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'lose_life', 'amount' => $n, 'you' => true];
        }
        if (preg_match('/^(?:you may )?put (\w+) (spore|charge|age|time|ki|oil|verse|fade|quest|storage|page|lore) counters? on CARDNAME$/i', $s, $m) && is_int($n = self::amount($m[1]))) {
            return ['type' => 'counters', 'amount' => $n, 'self' => true, 'kind' => strtolower($m[2])];
        }
        if (preg_match("/^(?:you may )?put (\w+) \+1\/\+1 counters? on ({$targets}|CARDNAME)$/i", $s, $m) && ($n = self::amount($m[1])) !== null) {
            if ($m[2] === 'CARDNAME') {
                return ['type' => 'counters', 'amount' => $n, 'self' => true];
            }
            if (in_array(self::TARGETS[strtolower($m[2])], self::CREATURE_KINDS, true)) {
                return ['type' => 'counters', 'amount' => $n, 'target' => self::TARGETS[strtolower($m[2])]];
            }
        }
        // `Put a -1/-1 counter on target creature.`
        if (preg_match("/^(?:you may )?put (\w+) -1\/-1 counters? on ({$targets})$/i", $s, $m) && is_int($n = self::amount($m[1]))
            && in_array(self::TARGETS[strtolower($m[2])], self::CREATURE_KINDS, true)) {
            return ['type' => 'counters', 'amount' => $n, 'target' => self::TARGETS[strtolower($m[2])], 'kind' => '-1/-1'];
        }
        // `Put a -1/-1 counter on each creature your opponents control.` / `… on each other creature.`
        if (preg_match("/^[Pp]ut (\w+) -1\/-1 counters? on each (other )?creature( your opponents control| you don't control)?$/", ucfirst($s), $m) && is_int($n = self::amount(strtolower($m[1])))) {
            return ['type' => 'counters', 'amount' => $n, 'kind' => '-1/-1', 'each' => ($m[3] ?? '') === '' ? 'all' : 'opponents'] + (($m[2] ?? '') !== '' ? ['other' => true] : []);
        }
        // `Put a +1/+1 counter on each creature you control.` / `… each other creature you control.`
        // `… each creature you control with flying.`: only those with the keyword.
        if (preg_match('/^[Pp]ut (\w+) \+1\/\+1 counters? on each (other )?(creature|[A-Z][a-z]+) you control( with (flying|reach|vigilance|trample|lifelink|deathtouch|haste|menace|an? \+1\/\+1 counter on it))?$/', ucfirst($s), $m) && is_int($n = self::amount(strtolower($m[1])))
            && ($m[3] === 'creature' || ($subtype = self::subtypeOf($m[3])) !== null)) {
            return ['type' => 'counters', 'amount' => $n, 'each' => 'yours'] + (($m[2] ?? '') !== '' ? ['other' => true] : []) + ($m[3] !== 'creature' ? ['subtype' => $subtype] : []) + (($m[5] ?? '') === '' ? [] : (str_contains($m[5], 'counter') ? ['withCounter' => true] : ['withKeyword' => $m[5]]));
        }
        // `Put a +1/+1 counter on each other attacking creature.`: whoever controls them.
        if (preg_match('/^[Pp]ut (\w+) \+1\/\+1 counters? on each (other )?attacking creature$/', ucfirst($s), $m) && is_int($n = self::amount(strtolower($m[1])))) {
            return ['type' => 'counters', 'amount' => $n, 'each' => 'attacking'] + (($m[2] ?? '') !== '' ? ['other' => true] : []);
        }
        // A ritual: `Add {R}{R}{R}.`
        if (preg_match('/^add ((\{[WUBRGC]\})\2*)$/i', $s, $m)) {
            return ['type' => 'add_mana', 'color' => strtoupper($m[2][1]), 'amount' => intdiv(strlen($m[1]), 3)];
        }
        if (($mana = self::manaEffect($s)) !== null) {
            return $mana;
        }
        if (preg_match("/^(tap|untap) ({$targets})$/i", $s, $m) && self::isPermanentTarget($m[2])) {
            return ['type' => strtolower($m[1]), 'target' => self::TARGETS[strtolower($m[2])]];
        }
        if (preg_match('/^(scry|surveil) (\d+)$/i', $s, $m)) {
            return ['type' => strtolower($m[1]), 'amount' => (int) $m[2]];
        }
        if (preg_match('/^regenerate (?:enchanted|equipped) creature$/i', $s)) {
            return ['type' => 'regenerate', 'enchanted' => true];
        }
        if (preg_match('/^regenerate CARDNAME$/i', $s)) {
            return ['type' => 'regenerate', 'self' => true];
        }
        if (preg_match("/^regenerate ({$targets})$/i", $s, $m) && in_array(self::TARGETS[strtolower($m[1])], self::CREATURE_KINDS, true)) {
            return ['type' => 'regenerate', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        // `Target opponent reveals their hand.` on its own: everyone sees it (see Game::log()).
        if (preg_match('/^(target opponent|target player) reveals (?:their|his or her) hand$/i', $s, $m)) {
            return ['type' => 'reveal_hand', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        // `Look at target opponent's hand.`: in a two-player game only that player and you play, so it is shown like a reveal.
        if (preg_match("/^look at (target opponent|target player)'s hand$/i", $s, $m)) {
            return ['type' => 'reveal_hand', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        if (preg_match('/^(tap|untap) CARDNAME$/i', $s, $m)) {
            return ['type' => strtolower($m[1]), 'self' => true];
        }
        // `Goad target creature an opponent controls.` (rule 701.15): it attacks each combat if able until your next turn.
        if (preg_match("/^goad ({$targets})$/i", $s, $m) && in_array(self::TARGETS[strtolower($m[1])], self::CREATURE_KINDS, true)) {
            return ['type' => 'goad', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        // `Whenever CARDNAME blocks a creature, that creature doesn't untap during its controller's next untap step.`: tapped or not.
        if ($s === "CARDNAME doesn't untap during its controller's next untap step") {
            return ['type' => 'freeze', 'self' => true];
        }
        // `When CARDNAME enters, enchanted creature gains first strike until end of turn.`
        if (preg_match('/^(?:enchanted (?:creature|land|permanent|artifact)|equipped creature) (?:gets ([+-]\d+)\/([+-]\d+)(?: and gains (.+?))?|gains (.+?)) until end of turn$/i', $s, $m)
            && ($keywords = self::keywordList(($m[4] ?? '') !== '' ? $m[4] : ($m[3] ?? ''))) !== null) {
            return ['type' => 'pump', 'power' => (int) $m[1], 'toughness' => (int) $m[2], 'keywords' => $keywords, 'enchanted' => true];
        }
        // `When this Aura enters, put a +1/+1 counter on enchanted creature.`
        if (preg_match('/^put (\w+) \+1\/\+1 counters? on (?:enchanted|equipped) creature$/i', $s, $m) && is_int($n = self::amount(strtolower($m[1])))) {
            return ['type' => 'counters', 'amount' => $n, 'enchanted' => true];
        }
        if (preg_match('/^(tap|untap) enchanted (?:creature|permanent|artifact|land)$/i', $s, $m)) {
            return ['type' => strtolower($m[1]), 'enchanted' => true];
        }
        // Twiddle: which of the two, or neither, is its controller's choice.
        if (preg_match("/^(you may )?tap or untap ({$targets}|equipped creature|enchanted creature)$/i", $s, $m) && (! isset(self::TARGETS[strtolower($m[2])]) || self::isPermanentTarget($m[2]))) {
            return ['type' => 'tap_or_untap', 'may' => $m[1] !== ''] + (isset(self::TARGETS[strtolower($m[2])]) ? ['target' => self::TARGETS[strtolower($m[2])]] : ['enchanted' => true]);
        }
        // A Room's locked door; see CardDefinition::withDoors().
        if (preg_match('/^unlock the (left|right) door$/i', $s, $m)) {
            return ['type' => 'open_door', 'door' => strtolower($m[1]), 'self' => true];
        }
        // Keys to the House: `Lock or unlock a door of target Room you control.`
        if (preg_match("/^(lock or unlock a|unlock a locked) door of ({$targets})$/i", $s, $m) && self::isPermanentTarget($m[2])) {
            return ['type' => 'turn_door', 'either' => strtolower($m[1]) === 'lock or unlock a', 'target' => self::TARGETS[strtolower($m[2])]];
        }
        if (preg_match('/^unlock a locked door of a Room you control$/i', $s)) {
            return ['type' => 'turn_door', 'either' => false, 'among' => 'sub:Room&you&locked'];
        }
        if (preg_match('/^turn CARDNAME face up$/i', $s)) {
            return ['type' => 'face_up', 'self' => true];
        }
        if (($turned = self::turnedOver($s, $targets)) !== null) {
            return $turned;
        }
        if (($tokens = self::createdTokens($s)) !== null && count($tokens) === 1) {
            return $tokens[0];
        }
        if (preg_match('/^counter (target spell|target creature spell|target noncreature spell) unless its controller pays \{(\d+|X)\}$/i', $s, $m)) {
            return ['type' => 'counter', 'target' => self::TARGETS[strtolower($m[1])], 'unless' => '{'.$m[2].'}'];
        }
        $each = ['creatures you control' => 'yours', 'creatures your opponents control' => 'opponents', 'creatures you don\'t control' => 'opponents', 'creatures defending player controls' => 'opponents', 'all creatures' => 'all', 'creatures without flying' => 'without_flying', 'attacking creatures' => 'attacking', 'attacking creatures you control' => 'attacking_yours'];
        $group = implode('|', array_keys($each));
        // Consume the Meek: "each creature" selects the same objects as "all creatures".
        $s = (string) preg_replace('/^(destroy|exile) each creature\b/i', '$1 all creatures', $s);
        // Culling Ritual, Pernicious Deed: `Destroy each nonland permanent with mana value 2 or less.`
        $s = (string) preg_replace(['/^(destroy|exile) each nonland permanent\b/i', '/^(destroy|exile) each artifact, creature, and enchantment\b/i'], ['$1 all nonland permanents', '$1 all artifacts, creatures, and enchantments'], $s);
        if (preg_match('/^(destroy|exile) (all creatures|all creatures you don\'t control|all creatures your opponents control|all artifacts|all enchantments|all nonland permanents|all artifacts and enchantments|all artifacts, creatures, and lands|all other creatures|all creatures with flying|all creatures without flying|all tapped creatures|all creatures with power \d+ or (?:less|greater)|all (?:creatures|nonland permanents|artifacts, creatures, and enchantments) with mana value \d+ or (?:less|greater)|all artifacts, creatures, and enchantments)$/i', $s, $m)) {
            return ['type' => strtolower($m[1]), 'all' => strtolower($m[2])];
        }
        // Evacuation, Aetherize-style sweepers: `Return all creatures to their owners' hands.`
        if (preg_match('/^return (all creatures|all creatures you don\'t control|all creatures your opponents control|all nonland permanents|all other creatures|all attacking creatures|all creatures with flying|all creatures without flying|all artifacts|all enchantments) to their owners\' hands$/i', $s, $m)) {
            return ['type' => 'bounce', 'all' => strtolower($m[1])];
        }
        // Time Stop, Ultima: `End the turn.`; see Game::endTheTurn().
        if (preg_match('/^end the turn$/i', $s)) {
            return ['type' => 'end_turn'];
        }
        if (preg_match('/^double the amount of each type of unspent mana you have$/i', $s)) {
            return ['type' => 'double_mana'];
        }
        // `Other Elves you control get +1/+1 until end of turn.` and `Elves you control gain hexproof until end of turn.`
        if (preg_match('/^([Oo]ther )?([A-Z][a-z]+s?) you control (?:get ([+-]\d+)\/([+-]\d+)(?: and gain (.+?))?|gain (.+?)) until end of turn$/', $s, $m) && ($type = self::subtypeOf($m[2])) !== null
            && ($keywords = self::keywordList(($m[6] ?? '') !== '' ? $m[6] : ($m[5] ?? ''))) !== null) {
            return ['type' => 'pump', 'power' => (int) $m[3], 'toughness' => (int) $m[4], 'keywords' => $keywords, 'each' => 'yours', 'subtype' => $type] + ($m[1] !== '' ? ['other' => true] : []);
        }
        // `each other attacking creature gets +1/+0 until end of turn.`
        $s = (string) preg_replace('/^each other attacking creature gets /i', 'other attacking creatures get ', $s);
        // `Other attacking creatures you control get +1/+0 until end of turn.`: all but CARDNAME.
        $other = preg_match('/^other (creatures you control|attacking creatures you control|attacking creatures) (get|gain) /i', $s) === 1;
        $s = $other ? substr($s, 6) : $s;
        if (preg_match("/^({$group}) get ([+-]\\d+)\\/([+-]\\d+)(?: and gain (.+?))? until end of turn$/i", $s, $m)
            && ($keywords = self::keywordList($m[4] ?? '')) !== null) {
            return ['type' => 'pump', 'power' => (int) $m[2], 'toughness' => (int) $m[3], 'keywords' => $keywords, 'each' => $each[strtolower($m[1])]] + ($other ? ['other' => true] : []);
        }
        // `Creatures you control get +X/+X until end of turn, where X is …` (see sentenceEffects()).
        if (preg_match("/^({$group}) get ([+-])X\\/([+-])(X|0) until end of turn$/i", $s, $m)) {
            return ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => [], 'xPump' => [$m[2] === '-' ? -1 : 1, $m[4] === '0' ? 0 : ($m[3] === '-' ? -1 : 1)], 'each' => $each[strtolower($m[1])]] + ($other ? ['other' => true] : []);
        }
        if (preg_match("/^({$group}) gain (.+?) until end of turn$/i", $s, $m) && ($keywords = self::keywordList($m[2])) !== null) {
            return ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => $keywords, 'each' => $each[strtolower($m[1])]] + ($other ? ['other' => true] : []);
        }
        if (($pump = self::describedPump(($other ? 'other ' : '').$s)) !== null) {
            return $pump;
        }
        if ($other) {
            return null;
        }
        // Shrewd Hatchling: `Target creature can't block CARDNAME this turn.`
        if (preg_match("/^({$targets}) can't block CARDNAME this turn$/i", $s, $m) && in_array(self::TARGETS[strtolower($m[1])], self::CREATURE_KINDS, true)) {
            return ['type' => 'cant_block_source', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        // "Target creature can't block this turn": a restriction until end of turn.
        if (preg_match("/^({$targets}|CARDNAME|{$group}) (can't block|can't be blocked|can't be regenerated) this turn$/i", $s, $m)) {
            $restriction = [strtolower($m[2])];
            if ($m[1] === 'CARDNAME') {
                return ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => $restriction, 'self' => true];
            }
            if (isset($each[strtolower($m[1])])) {
                return ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => $restriction, 'each' => $each[strtolower($m[1])]];
            }
            if (in_array(self::TARGETS[strtolower($m[1])], self::CREATURE_KINDS, true)) {
                return ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => $restriction, 'target' => self::TARGETS[strtolower($m[1])]];
            }
        }
        // Memory's Journey: `Target player shuffles up to three target cards from their graveyard into their library.` The caster picks themself.
        if (preg_match('/^target player shuffles up to (\w+) target cards? from their graveyard into their library$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'gy_shuffle', 'amount' => $n];
        }
        if (preg_match('/^(target player|target opponent) mills (\w+) cards?$/i', $s, $m) && ($n = self::amount($m[2])) !== null) {
            return ['type' => 'mill', 'amount' => $n, 'target' => self::TARGETS[strtolower($m[1])]];
        }
        if (preg_match('/^mill (\w+) cards?$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'mill', 'amount' => $n];
        }
        if (preg_match('/^each (opponent|player) mills (\w+) cards?$/i', $s, $m) && ($n = self::amount($m[2])) !== null) {
            return ['type' => 'mill', 'amount' => $n, 'each' => strtolower($m[1])];
        }
        if (preg_match('/^discover (\w+)$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'discover', 'amount' => $n];
        }
        // Goblin Piledriver: `it gets +2/+0 until end of turn for each other attacking Goblin`.
        // `it gets +1/+0 until end of turn for each other attacking creature`: any of them.
        if (preg_match('/^(?:CARDNAME|it) gets \+(\d+)\/\+(\d+) until end of turn for each other attacking ([A-Z][a-z]+|creature)$/', $s, $m) && ($type = $m[3] === 'creature' ? 'creature' : self::subtypeOf($m[3])) !== null) {
            return ['type' => 'pump', 'power' => (int) $m[1], 'toughness' => (int) $m[2], 'keywords' => [], 'self' => true, 'perAttacking' => $type];
        }
        // `Whenever CARDNAME attacks, it gets +1/+0 until end of turn for each Aura and Equipment attached to it.`
        if (preg_match('/^(?:CARDNAME|it) gets \+(\d+)\/\+(\d+) until end of turn for each (Aura|Equipment|Aura and Equipment) attached to it$/', $s, $m)) {
            return ['type' => 'pump', 'power' => (int) $m[1], 'toughness' => (int) $m[2], 'keywords' => [], 'self' => true, 'perAttached' => str_replace(' and ', '|', $m[3])];
        }
        // Drifter il-Dal: `At the beginning of your upkeep, sacrifice CARDNAME unless you pay {U}.`
        if (preg_match('/^sacrifice (?:CARDNAME|it) unless you pay ((?:\{[0-9WUBRGC]\})+)$/i', $s, $m)) {
            return ['type' => 'optional_cost', 'text' => ucfirst((string) preg_replace('/^(sacrifice) it/i', '$1 CARDNAME', $s)), 'mana' => $m[1], 'items' => [], 'then' => [], 'else' => [['type' => 'sacrifice', 'self' => true]]];
        }
        // Godsend: chosen as it resolves, among those that face it.
        if (preg_match('/^(exile|destroy) one of the creatures blocking or blocked by equipped creature$/i', $s, $m)) {
            return ['type' => strtolower($m[1]), 'among' => 'creature&'.Selector::counted('one_is', 'host foes either now')];
        }
        // Disruption Aura
        if ($s === 'sacrifice CARDNAME unless you pay its mana cost') {
            return ['type' => 'optional_cost', 'text' => ucfirst($s), 'mana' => self::OWN_COST, 'items' => [], 'then' => [], 'else' => [['type' => 'sacrifice', 'self' => true]]];
        }
        // `When CARDNAME enters, it endures 2.`
        if (preg_match('/^(?:CARDNAME|it) endures (\w+)$/i', $s, $m) && is_int($n = self::amount($m[1]))) {
            return ['type' => 'endure', 'amount' => $n, 'self' => true];
        }
        // `Target creature you control endures 1.`
        if (preg_match('/^target creature you control endures (\w+)$/i', $s, $m) && is_int($n = self::amount($m[1]))) {
            return ['type' => 'endure', 'amount' => $n, 'target' => self::TARGETS['target creature you control']];
        }
        if (preg_match('/^you get ((?:\{E\})+)$/i', $s, $m)) {
            return ['type' => 'energy', 'amount' => substr_count($m[1], '{E}')];
        }
        if (preg_match('/^you get (\w+) \{E\}$/i', $s, $m) && is_int($n = self::amount($m[1]))) {
            return ['type' => 'energy', 'amount' => $n];
        }
        // `Investigate twice.`: a Clue each time.
        if (preg_match('/^investigate(?: (twice|three times|(\w+) times))?$/i', $s, $m) && is_int($n = match ($m[1] ?? '') {
            '' => 1, 'twice' => 2, 'three times' => 3, default => self::amount($m[2])
        })) {
            return ['type' => 'token', 'amount' => $n, 'token' => self::artifactToken('Clue'), 'investigates' => true];
        }
        if (($control = self::controlChanges($s)) !== null && count($control) === 1) {
            return $control[0];
        }
        if (preg_match('/^attach (?:it|CARDNAME) to target creature you control$/', $s)) {
            return ['type' => 'attach', 'target' => 'creature_you_control'];
        }
        if (preg_match('/^(untap|tap|destroy|regenerate) (that (?:creature|permanent|artifact|land|planeswalker|Vehicle)|it)$/i', $s, $m)) {
            return ['type' => strtolower($m[1]), 'sameTarget' => true];
        }
        // What was just taken: only its controller can sacrifice it (rule 701.21a).
        if (preg_match('/^sacrifice that (?:creature|permanent|artifact|land)$/i', $s)) {
            return ['type' => 'sacrifice', 'sameTarget' => true, 'ifYours' => true];
        }
        // `For each kind of counter on target permanent or player, give that permanent or player another counter of that kind.`
        if (preg_match('/^for each kind of counter on (target permanent(?: or player)?), (?:give that permanent or player another counter of that kind|put another counter of that kind on (?:it|that permanent))$/i', $s, $m)) {
            return ['type' => 'more_of_each', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        if (preg_match('/^destroy CARDNAME$/i', $s)) {
            return ['type' => 'destroy', 'self' => true];
        }
        // `Whenever a creature attacks you, CARDNAME deals 1 damage to it.`, `… 1 damage to itself.`
        if (preg_match('/^(?:CARDNAME|it) deals (\w+) damage to (that creature|that permanent|it|itself|THATONE|enchanted creature)$/i', $s, $m) && is_int($n = self::amount($m[1]))) {
            return ['type' => 'damage', 'amount' => $n, ['itself' => 'self', 'THATONE' => 'entering', 'enchanted creature' => 'enchanted'][$m[2]] ?? 'sameTarget' => true];
        }
        // `Return target creature card with mana value 3 or less from your graveyard to the battlefield.`; see GraveyardText.
        if (($moved = self::fromGraveyard($s) ?? self::allFromGraveyard($s) ?? self::fromExile($s) ?? self::targetInExile($s) ?? self::castCopies($s)) !== null) {
            return $moved;
        }
        if (preg_match('/^empower jace (\w+)$/i', $s, $m) && is_int($n = self::amount($m[1]))) {
            return ['type' => 'empower', 'amount' => $n];
        }
        // `Copy target instant or sorcery spell.`, `Counter target activated ability.`; see StackText.
        if (($done = self::copiesForEach($s) ?? self::doneOnStack($s) ?? self::forbidden($s)) !== null) {
            return $done;
        }
        // Clash (rule 701.23); `If you win, …` follows (see TextParser::modifies()).
        if (preg_match('/^clash with an opponent$/i', $s)) {
            return ['type' => 'clash'];
        }
        // `Choose a nonland card name.`: the search after it uses the name; see TextParser::modifies().
        if (($name = NameText::chosen($s)) !== null) {
            return $name;
        }
        // `When CARDNAME dies, put its counters on target creature you control.`: its +1/+1 counters, as modular moves them.
        if (preg_match('/^put its counters on target creature you control$/i', $s)) {
            return ['type' => 'counters', 'amount' => 'counters', 'target' => 'creature_you_control'];
        }
        // Ahn-Crop Champion: `untap all other creatures you control`; all but the source.
        if (preg_match('/^(tap|untap) all (other )?creatures (you control|your opponents control)$/i', $s, $m) && ($m[2] === '' || strtolower($m[3]) === 'you control')) {
            return ['type' => strtolower($m[1]), 'each' => strtolower($m[3]) === 'you control' ? 'yours' : 'theirs'] + ($m[2] !== '' ? ['other' => true] : []);
        }
        // `Untap all attacking creatures.`, `Regenerate each creature you control.`
        if (preg_match('/^(tap|untap|regenerate) (all|each) ([^".]+)$/i', $s, $m) && ! str_contains($m[3], 'target') && ($what = self::whatFits($m[3])) !== null) {
            return ['type' => strtolower($m[1]), 'all' => "{{$what}}"];
        }
        // `Whenever CARDNAME attacks, mobilize 1.` as an effect: see the Mobilize keyword (rule 702.181).
        if (preg_match('/^mobilize (\w+)$/i', $s, $m) && is_int($n = self::amount($m[1])) && $n > 0) {
            return ['type' => 'mobilize', 'amount' => $n];
        }
        // Bolster (rule 701.39): counters on your creature with the least toughness.
        if (preg_match('/^bolster (\w+)$/i', $s, $m) && is_int($n = self::amount($m[1])) && $n > 0) {
            return ['type' => 'bolster', 'amount' => $n];
        }
        // Blight N (Lorwyn Eclipsed); see OwnChoiceText for other players.
        if (preg_match('/^blight (\d+)$/i', $s, $m)) {
            return ['type' => 'counters', 'amount' => (int) $m[1], 'kind' => '-1/-1', 'among' => 'creature&you'];
        }
        if (preg_match('/^proliferate(?: (?:(twice)|(\w+) times))?$/i', $s, $m) && ($n = isset($m[1]) ? ($m[1] !== '' ? 2 : self::amount($m[2])) : 1) !== null) {
            return ['type' => 'proliferate'] + ($n === 1 ? [] : ['amount' => $n]);
        }
        if (preg_match("/^return CARDNAME to its owner's hand$/i", $s)) {
            return ['type' => 'bounce', 'self' => true];
        }
        // Surgical Extraction: `Choose target card in a graveyard other than a basic land card.`
        if (preg_match("/^choose ({$targets})$/i", $s, $m) && (self::TARGETS[strtolower($m[1])] ?? null) === 'card_graveyard_nonbasic') {
            return ['type' => 'choose_target', 'target' => 'card_graveyard_nonbasic'];
        }
        if (($named = NameText::namedCards($s, self::TARGETS)) !== null) {
            return $named;
        }
        // Path to Exile: `Its controller may search their library for a basic land card, put that card onto the battlefield tapped, then shuffle.`
        if (preg_match('/^its controller may search their library for a basic land card, put (?:it|that card) (onto the battlefield tapped|onto the battlefield), then shuffle$/i', $s, $m)) {
            return ['type' => 'search', 'find' => 'basic land', 'to' => strtolower($m[1]) === 'onto the battlefield' ? 'battlefield' : 'tapped', 'theirs' => true, 'sameTarget' => true];
        }
        // Burnished Hart / Harrow: choose zero, one or two basics, then shuffle once.
        if (preg_match('/^Search your library for up to two basic land cards, put them onto the battlefield( tapped)?, then shuffle$/i', $s, $m)) {
            return ['type' => 'tutor', 'filter' => 'basic_land', 'count' => 2, 'to' => isset($m[1]) ? 'tapped' : 'battlefield', 'reveal' => false];
        }
        // Other legacy up-to searches retain their existing policy.
        if (preg_match('/^(?:you may )?search your library for up to (\w+) basic land cards, (?:reveal them, )?put them (into your hand|onto the battlefield tapped|onto the battlefield), then shuffle$/i', $s, $m) && is_int($n = self::amount($m[1])) && $n > 0) {
            return ['type' => 'search', 'find' => 'basic land', 'count' => $n, 'to' => match (strtolower($m[2])) {
                'into your hand' => 'hand',
                'onto the battlefield tapped' => 'tapped',
                default => 'battlefield',
            }];
        }
        // Rampant Growth / Evolving Wilds: mandatory search with a choice, including failure to find.
        if (preg_match('/^search your library for a basic land card, put (?:it|that card) onto the battlefield tapped, then shuffle$/i', $s)) {
            return ['type' => 'tutor', 'filter' => 'basic_land', 'to' => 'tapped', 'reveal' => false];
        }

        // Spider-Bot: `… search your library for a basic land card, reveal it, then shuffle and put that card on top.`
        if (preg_match('/^(?:you may )?search your library for an? (basic land|plains|island|swamp|mountain|forest) card, reveal it, then shuffle and put that card on top$/i', $s, $m)) {
            return ['type' => 'search', 'find' => strtolower($m[1]) === 'basic land' ? 'basic land' : ucfirst(strtolower($m[1])), 'to' => 'top'];
        }
        // Cultivate: `… for up to two basic land cards, reveal those cards, put one onto the battlefield tapped and the other into your hand, then shuffle.`
        if (strcasecmp($s, 'Search your library for up to two basic land cards, reveal those cards, put one onto the battlefield tapped and the other into your hand, then shuffle') === 0) {
            return ['type' => 'split_land_search'];
        }
        if (preg_match('/^you may search your library for up to two basic land cards, reveal those cards, put one onto the battlefield tapped and the other into your hand, then shuffle$/i', $s)) {
            return ['type' => 'search', 'find' => 'basic land', 'count' => 2, 'to' => 'split'];
        }
        if (preg_match('/^(?:you may )?search your library for an? (basic land|plains|island|swamp|mountain|forest) card, (?:reveal it, )?put it (into your hand|onto the battlefield tapped|onto the battlefield), then shuffle$/i', $s, $m)) {
            return ['type' => 'search', 'find' => strtolower($m[1]) === 'basic land' ? 'basic land' : ucfirst(strtolower($m[1])), 'to' => match (strtolower($m[2])) {
                'into your hand' => 'hand',
                'onto the battlefield tapped' => 'tapped',
                default => 'battlefield',
            }];
        }
        // The Harbingers: `… search your library for a Goblin card, reveal it, then shuffle and put that card on top.`
        if (preg_match('/^(?:you may )?search your library for an? (.+?) card, reveal it, then shuffle and put that card on top$/i', $s, $m) && ($filter = self::cardFilter($m[1])) !== null) {
            return ['type' => 'tutor', 'filter' => $filter, 'to' => 'top', 'reveal' => true];
        }
        // A tutor: `Search your library for a creature card, reveal it, put it into your hand, then shuffle.`
        // `… for a creature card with mana value 3 or less, …` and `… with power 2 or less, …`: as printed.
        if (preg_match('/^(?:you may )?search your library for an? (?:(.+?) )?card(?: with (mana value|power|toughness) (\d+) or (less|greater))?, (?:reveal it, )?put (?:it|that card) (into your hand|onto the battlefield tapped|onto the battlefield), then shuffle$/i', $s, $m)
            && ($filter = ($m[1] ?? '') === '' ? 'any' : self::cardFilter($m[1])) !== null) {
            if (($m[2] ?? '') !== '') {
                $filter = ($filter === 'any' ? '' : "{$filter}&").['mana value' => 'mv', 'power' => 'pow', 'toughness' => 'tou'][strtolower($m[2])].'_'.(strtolower($m[4]) === 'less' ? 'le' : 'ge')."_{$m[3]}";
            }

            return ['type' => 'tutor', 'filter' => $filter, 'reveal' => stripos($s, ', reveal it, ') !== false, 'to' => match (strtolower($m[5])) {
                'into your hand' => 'hand',
                'onto the battlefield tapped' => 'tapped',
                default => 'battlefield',
            }];
        }
        // Whoever has the Equipment has it sacrificed only if it is theirs.
        if (preg_match('/^sacrifice (?:enchanted|equipped) creature$/i', $s)) {
            return ['type' => 'sacrifice', 'enchanted' => true, 'ifYours' => true];
        }
        if (preg_match('/^sacrifice (?:it|CARDNAME) at end of combat$/i', $s)) {
            return ['type' => 'sacrifice_end_combat', 'self' => true];
        }
        // `Discard up to two cards`, `Target player discards any number of cards`.
        if (preg_match('/^(?:(target (?:player|opponent)|each (?:player|opponent)) discards|discard) (?:up to (\w+)|any number of) cards$/i', $s, $m) && (($m[2] ?? '') === '' || is_int(self::amount($m[2])))) {
            return ['type' => 'discard', 'amount' => ($m[2] ?? '') === '' ? self::ANY_NUMBER : self::amount($m[2]), 'upTo' => true]
                + (($m[1] ?? '') === '' ? [] : (str_starts_with(strtolower($m[1]), 'each') ? ['each' => substr($m[1], 5)] : ['target' => self::TARGETS[strtolower($m[1])]]));
        }
        // `Target player discards their hand.`
        if (preg_match('/^(target (?:player|opponent)|each opponent) discards their hand$/i', $s, $m)) {
            return ['type' => 'discard', 'amount' => 0, 'all' => true] + (str_starts_with(strtolower($m[1]), 'each') ? ['each' => 'opponent'] : ['target' => self::TARGETS[strtolower($m[1])]]);
        }
        if (preg_match('/^discard (\w+) cards?( at random)?$/i', $s, $m) && ($n = self::amount($m[1])) !== null) {
            return ['type' => 'discard', 'amount' => $n] + (isset($m[2]) ? ['random' => true] : []);
        }
        // An edict: `Target player sacrifices a creature of their choice.`, `Each opponent sacrifices a creature or planeswalker.`
        if (preg_match("/^(target player|target opponent|each opponent|each player) sacrifices (\w+) (creature|artifact|enchantment|land|permanent|nonland permanent|creature or planeswalker|artifact or creature|attacking creature)s?(?: of their choice)?$/i", $s, $m)
            && ($n = strtolower($m[2]) === 'all' ? 999 : self::amount($m[2])) !== null) {
            $who = strtolower($m[1]);

            return ['type' => 'edict', 'amount' => $n, 'kind' => strtolower($m[3])] + (str_starts_with($who, 'target') ? ['target' => self::TARGETS[$who]] : ['each' => substr($who, 5)]);
        }
        // Liliana of the Veil, Pale Wanderer: `Target player sacrifices a creature with the greatest power among creatures they control.`
        if (preg_match("/^(target player|target opponent|each opponent|each player) sacrifices (?:a|the) creature with the (greatest|least) (power|mana value) among (?:creatures|the creatures) (?:they control|that player controls|they controls)$/i", $s, $m)) {
            $who = strtolower($m[1]);

            return ['type' => 'edict', 'amount' => 1, 'kind' => 'creature', 'pick' => strtolower($m[2]).' '.strtolower($m[3])]
                + (str_starts_with($who, 'target') ? ['target' => self::TARGETS[$who]] : ['each' => substr($who, 5)]);
        }
        // Graveyard hate: `Exile target player's graveyard.`, `Exile each opponent's graveyard.`, `Exile all graveyards.`
        if (preg_match("/^exile (?:all cards from )?(target player|target opponent)'s graveyard$/i", $s, $m)) {
            return ['type' => 'exile_graveyard', 'target' => self::TARGETS[strtolower($m[1])]];
        }
        // `Exile all creature cards from target player's graveyard.`, `Exile all noncreature, nonland cards from that player's hand and graveyard.`
        if (preg_match("/^Exile all ([\\w', -]*?)cards from (target player|target opponent|that player)'s (graveyard|hand|library)(?: and (graveyard|hand|library))?$/i", $s, $m)
            && ($kind = $m[1] === '' ? '' : self::cardKind(trim($m[1]))) !== null) {
            return ['type' => 'exile_graveyard'] + (strtolower($m[2]) === 'that player' ? ['sameTarget' => true] : ['target' => self::TARGETS[strtolower($m[2])]])
                + ['zones' => array_map('strtolower', array_slice($m, 3))] + ($kind === '' ? [] : ['kind' => $kind]);
        }
        if (preg_match("/^exile (each opponent's graveyard|all graveyards)$/i", $s, $m)) {
            return ['type' => 'exile_graveyard', 'each' => str_starts_with(strtolower($m[1]), 'each') ? 'opponent' : 'player'];
        }
        // Learn (rule 701.48): a Lesson card from outside the game, or else discard a card and draw one, or neither.
        if (preg_match('/^learn$/i', $s)) {
            return ['type' => 'find', 'from' => ['outside'], 'library' => false, 'slots' => [['filter' => 'sub:Lesson', 'count' => 1]], 'reveal' => true, 'to' => 'hand', 'else' => [['type' => 'discard', 'amount' => 1, 'may' => true, 'draw' => 1]]];
        }
        // `You may discard a card. If you do, draw a card.`: see TextParser::modifies() for the draw.
        if (preg_match('/^you may discard a card$/i', $s)) {
            return ['type' => 'discard', 'amount' => 1, 'may' => true];
        }
        // `Target player discards a card at random.`: see Game::applyEffect().
        if (preg_match('/^(target player|target opponent) discards (\w+) cards?( at random)?$/i', $s, $m) && ($n = self::amount($m[2])) !== null) {
            return ['type' => 'discard', 'amount' => $n, 'target' => self::TARGETS[strtolower($m[1])]] + (($m[3] ?? '') !== '' ? ['random' => true] : []);
        }
        if (preg_match('/^each (opponent|player) discards (\w+) cards?( at random)?$/i', $s, $m) && ($n = self::amount($m[2])) !== null) {
            return ['type' => 'discard', 'amount' => $n, 'each' => strtolower($m[1])] + (($m[3] ?? '') !== '' ? ['random' => true] : []);
        }
        if (preg_match("/^({$targets}) gains (.+?) until end of turn$/i", $s, $m)
            && in_array(self::TARGETS[strtolower($m[1])], self::CREATURE_KINDS, true)
            && ($keywords = self::keywordList($m[2])) !== null) {
            return ['type' => 'pump', 'power' => 0, 'toughness' => 0, 'keywords' => $keywords, 'target' => self::TARGETS[strtolower($m[1])]];
        }

        return null;
    }

    /**
     * The text of a token with keywords, and with abilities in quotes on lines of their own.
     *
     * @param string[] $keywords
     *
     * @return string
     */
    private static function tokenText(array $keywords): string
    {
        $quoted = array_filter($keywords, fn (string $keyword) => preg_match('/^'.self::QUOTED.'$/', $keyword));

        return implode("\n", array_filter([implode(', ', array_map('ucfirst', array_diff($keywords, $quoted))), ...array_map(fn (string $ability) => "={$ability}", $quoted)]));
    }

    /**
     * `+3` or `-X` as a number; X is not supported here.
     *
     * @param string $text
     *
     * @return int|null
     */
    private static function signed(string $text): ?int
    {
        return preg_match('/^[+-]\d+$/', $text) ? (int) $text : null;
    }

    /** Whether a kind of target is an object rather than a player, or a spell. */
    private static function isObjectTarget(string $kind): bool
    {
        return ! in_array(ltrim($kind, '?'), ['any', 'any_other', 'player', 'opponent', 'player_or_planeswalker', 'permanent_or_player', 'player_or_battle', 'opponent_or_battle', 'opponent_or_theirs'], true) && ! preg_match('/spell/', $kind);
    }

    private static function isPermanentTarget(string $phrase): bool
    {
        return ! in_array(self::TARGETS[strtolower($phrase)], ['any', 'any_other', 'player', 'opponent', 'player_or_planeswalker', 'permanent_or_player', 'player_or_battle', 'opponent_or_battle', 'opponent_or_theirs', 'spell', 'creature_spell', 'noncreature_spell', 'spell_targets_your_creature', 'spell_targets_you', 'spell_targets_you_or_creature', 'instant_sorcery_spell', 'instant_sorcery_spell_yours', 'creature_card_yours', 'legendary_creature_card_yours', 'card_yours', 'card_graveyard_nonbasic', 'instant_sorcery_card_yours', 'artifact_card_yours', 'land_card_yours', 'enchantment_card_yours', 'permanent_card_yours', 'creature_card_graveyard', 'card_graveyard', 'creature_card_yours_other', 'card_graveyard_opponent', 'creature_card_graveyard_opponent'], true)
            && ! str_starts_with(self::TARGETS[strtolower($phrase)], 'creature_card_yours_mv_le_') && ! str_starts_with(self::TARGETS[strtolower($phrase)], 'spell_mv_le_');
    }
}
