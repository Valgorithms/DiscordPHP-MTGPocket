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
 * Triggered abilities (rule 603), for {@see TextParser}: which event a line
 * waits for, then what it does.
 *
 * To read a new event, add a row to {@see TRIGGERS}. The first row that fits
 * wins, so a narrower wording goes above a wider one. A wording that is only
 * another way to write one that is read already goes in {@see REWORDINGS},
 * and a whole line with effects of its own in {@see FIXED}.
 */
trait TriggerText
{
    /**
     * Whole lines with effects of their own: pattern, event (or events), effects, what else the trigger holds.
     */
    private const array FIXED = [
        // Optional at resolution: declining is not the same as failing to find a land.
        ['/^When CARDNAME enters, you may search your library for a basic land card, put that card onto the battlefield tapped, then shuffle\.$/', 'enters', [['type' => 'optional_basic_land_search']]],
        ['/^When CARDNAME dies, you may search your library for a basic land card, put it onto the battlefield tapped, then shuffle\.$/', 'dies', [['type' => 'optional_basic_land_search']]],
        // Solemn Simulacrum.
        ['/^When CARDNAME dies, you may draw a card\.$/', 'dies', [['type' => 'optional_death_draw']]],
        // The artifact's battlefield mana value, before movement changes its face.
        ["/^Whenever an artifact is put into a graveyard from the battlefield, put a number of \\+1\\/\\+1 counters equal to that artifact's mana value on CARDNAME\\.$/", 'artifact_to_graveyard_any', [['type' => 'counters', 'amount' => 'departing_mana_value', 'self' => true]], ['objectKind' => 'artifact']],
        ['/^Whenever an artifact is put into a graveyard from the battlefield, put a \+1\/\+1 counter on CARDNAME and a \+1\/\+1 counter on each Golem you control\.$/', 'artifact_to_graveyard_any', [['type' => 'counters', 'amount' => 1, 'self' => true], ['type' => 'counters', 'amount' => 1, 'each' => 'yours', 'subtype' => 'Golem']], ['objectKind' => 'artifact']],
        ['/^Whenever an artifact is put into a graveyard from the battlefield, you may pay \{R\}\. If you do, create a 1\/1 red Goblin creature token\. It gains haste until end of turn\.$/', 'artifact_to_graveyard_any', [['type' => 'optional_red_goblin']], ['objectKind' => 'artifact']],
        ['/^Whenever an artifact is put into a graveyard from the battlefield, you may untap CARDNAME\.$/', 'artifact_to_graveyard_any', [['type' => 'optional_source_untap']], ['objectKind' => 'artifact']],
        ['/^Whenever an artifact is put into a graveyard from the battlefield, you may put a \+1\/\+1 counter on CARDNAME\.$/', 'artifact_to_graveyard_any', [['type' => 'optional_source_counter']], ['objectKind' => 'artifact']],
        ['/^Whenever an artifact is put into a graveyard from the battlefield, CARDNAME gets \+2\/\+0 until end of turn\.$/', 'artifact_to_graveyard_any', [['type' => 'pump', 'power' => 2, 'toughness' => 0, 'keywords' => [], 'self' => true]], ['objectKind' => 'artifact']],
        ['/^Whenever an artifact is put into a graveyard from the battlefield, you may gain 5 life\.$/', 'artifact_to_graveyard_any', [['type' => 'optional_life_gain', 'amount' => 5]], ['objectKind' => 'artifact']],
        ['/^Whenever an artifact is put into a graveyard from the battlefield, you may have target opponent lose 1 life\.$/', 'artifact_to_graveyard_any', [['type' => 'optional_life_loss', 'amount' => 1, 'target' => 'opponent']], ['objectKind' => 'artifact']],
        // The Quests: Pure Flame, Ancient Secrets, Gemblades and Gravelord, and the Expeditions.
        ['/^Whenever a source you control deals damage to an opponent, you may put a quest counter on CARDNAME\.$/', 'your_source_damages_opponent', [['type' => 'optional_source_counter', 'kind' => 'quest']]],
        ['/^Whenever a card is put into your graveyard from anywhere, you may put a quest counter on CARDNAME\.$/', 'card_to_graveyard_yours', [['type' => 'optional_source_counter', 'kind' => 'quest']]],
        ['/^Whenever a creature you control deals combat damage to a creature, you may put a quest counter on CARDNAME\.$/', 'your_creature_combat_damages_creature', [['type' => 'optional_source_counter', 'kind' => 'quest']]],
        ['/^Whenever a creature dies, you may put a quest counter on CARDNAME\.$/', ['creature_dies_other', 'creature_dies_any'], [['type' => 'optional_source_counter', 'kind' => 'quest']]],
        ['/^(?:Landfall — )?Whenever a land (?:you control enters|enters the battlefield under your control|enters under your control), you may put a quest counter on CARDNAME\.$/', 'landfall', [['type' => 'optional_source_counter', 'kind' => 'quest']]],
        // Frostwalk Bastion, Kashi-Tribe: the creature it dealt damage to; see Game::combatDamage().
        ["/^Whenever CARDNAME deals combat damage to a creature, tap that creature and it doesn't untap during its controller's next untap step\\.$/", 'combat_damage_creature', [['type' => 'tap', 'target' => 'creature', 'freeze' => true]]],
        ["/^Whenever CARDNAME deals combat damage to a creature, that creature doesn't untap during its controller's next untap step\\.$/", 'combat_damage_creature', [['type' => 'freeze', 'target' => 'creature']]],
        ["/^Whenever CARDNAME deals damage to a creature, that creature doesn't untap during its controller's next untap step\\.$/", 'damages_creature', [['type' => 'freeze', 'target' => 'creature']]],
        // Basilisks: without "combat", any damage counts and the creature is destroyed at the next end of combat.
        ['/^Whenever CARDNAME deals combat damage to a creature, destroy that creature at end of combat\.$/', 'combat_damage_creature', [['type' => 'destroy_end_combat', 'target' => 'creature']]],
        ['/^Whenever CARDNAME deals damage to a creature, destroy that creature at end of combat\.$/', 'damages_creature', [['type' => 'destroy_end_combat', 'target' => 'creature']]],
        // The werewolves of Innistrad (rule 701.28).
        ['/^At the beginning of each upkeep, if no spells were cast last turn, transform CARDNAME\.?$/', 'each_upkeep', [['type' => 'transform', 'self' => true, 'if' => 'no_spells']]],
        ['/^At the beginning of each upkeep, if a player cast two or more spells last turn, transform CARDNAME\.?$/', 'each_upkeep', [['type' => 'transform', 'self' => true, 'if' => 'two_spells']]],
    ];

    /** Wordings that mean one that is read already, changed in this order. */
    private const array REWORDINGS = [
        '/^(When(?:ever)?) (an?|one or more) (\S+ )?(counters?) (?:is|are) removed from (?![^,]* while )([^,]+), /' => '$1 $5 loses $2 $3$4, ',
        '/^Whenever you or (a|another) (permanent|creature) you control becomes the target of ([^,]+), /' => 'Whenever you become the target of $3 or $1 $2 you control becomes the target of $3, ',
        '/^(When(?:ever)?) an? ((?:\w+ )?(?:permanent|source|creature)(?: you control)?) other than CARDNAME /' => '$1 another $2 ',
        '/^(Whenever a permanent) owned by another player is put into a graveyard from the battlefield, /' => "$1 is put into an opponent's graveyard from the battlefield, ",
        '/^(Whenever you [^,]+ for the first time) during each of your turns, /' => '$1 each turn during your turn, ',
        '/^(Whenever you cast [^,]+?) during your turn (other than your first spell) that turn, /' => '$1 $2 each turn during your turn, ',
        // Other than the one that entered.
        '/^(Whenever an? ([A-Z]\w+) you control enters, if you control) (?:at least (\w+)|(\w+) or more) other ([A-Z]\w+), /' => '$1 $3$4 or more $5 other than that one, ',
        // With two players, whoever attacks attacks you, or what you control.
        '/^Whenever an opponent attacks with creatures, if (\w+) or more of those creatures are attacking you(?: and\/or planeswalkers you control)?, /' => 'Whenever $1 or more creatures an opponent controls attack, ',
        '/^(Whenever CARDNAME attacks, if defending player [^,.]+, )exile the top card of their library\b/' => '$1defending player exiles the top card of their library',
        // With two players, that is an opponent's.
        '/^(Whenever (?:(?!\bopponent\b)[^,])*? deals? combat damage to (?:a player|an opponent), (?!you may (?:cast|play) )[^."]*\btarget [^."]*? from )that player\'s graveyard\b/' => '$1an opponent\'s graveyard',
        // With two players, one is all of them.
        '/^(Whenever) one or more opponents each lose /' => '$1 an opponent loses ',
        '/^(When(?:ever)?) you play a card (from exile|exiled with CARDNAME), /' => '$1 you play a land $2 or cast a spell $2, ',
        '/^(Whenever) one or more of your opponents are attacked, /' => '$1 you attack, ',
        '/^(Whenever) one or more players discard one or more cards, /' => '$1 a player discards one or more cards, ',
        '/^(When(?:ever)?) one or more of your opponents are dealt /' => '$1 an opponent is dealt ',
        "/^(When(?:ever)?) combat damage is dealt to you(?: or a planeswalker you control)?, /" => "$1 you're dealt combat damage, ",
        '/^Whenever one or more (?:of your )?opponents lose life, /' => 'Whenever an opponent loses life, ',
        '/^(Whenever [^,]+, you may cast target .+\.) If you cast a spell this way, (?=put |draw |create )/' => '$1 If you do, ',
        '/^(Whenever CARDNAME [^,]+, you may cast target [^.]+? card with mana value less than or equal to )its (?=power from your graveyard\b)/' => '$1CARDNAME\'s ',
        // `When you draw your third card in a turn, …`, `Whenever you cast your third spell in a turn, …`
        '/^(When(?:ever)? you (?:draw|cast) your \w+ [^,]+) in a turn, /' => '$1 each turn, ',
        '/^When(?:ever)? the Ring tempts you, /' => 'Whenever you are tempted by the Ring, ',
        // `… draw a card unless that player pays {1}.`: with two players, the opponent; see UnlessText.
        '/^(Whenever [^,.]*\ban opponent\b[^,.]*, (?![^.]*\b(?:player|opponent|target|counter)\b[^.]* unless )[^.]+ unless) that (?:player|opponent) (?=pays |discards |sacrifices |has )/' => '$1 an opponent ',
        // Athreos: whoever controlled it.
        '/^(Whenever (?:a|another) (?:nontoken )?creature) you own dies, /' => '$1 is put into your graveyard from the battlefield, ',
        // Prince of Thralls: permanents are put there from nowhere else.
        '/^(Whenever a permanent an opponent controls is put into a graveyard)(?: from the battlefield)?, put that card onto /' => '$1 from the battlefield, return that card to ',
        // The God-Eternals.
        '/^(When CARDNAME dies or is) put into exile from the battlefield, /' => '$1 exiled from the battlefield, ',
        // Vengevine.
        "/^Whenever you cast a spell, if it's the (\\w+) (\\w+ )?spell you cast this turn, /" => 'Whenever you cast your $1 $2spell each turn, ',
        '/^(Whenever (?:a|another) creature(?: you control)? enters), if it entered from (?:your|a) graveyard or you cast it from your graveyard, /' => '$1 or was cast from your graveyard, ',
        // Screams from Within, the Genjus: it has gone there with what it enchanted.
        '/^(When(?:ever)? [^,]*(?:dies|graveyard[^,]*), (?:you may )?)put (it|that card) onto the battlefield/' => '$1return $2 to the battlefield',
        '/^(When enchanted \w+) is put into a graveyard, /' => '$1 is put into a graveyard from the battlefield, ',
        '/^(When enchanted \w+ (?:dies|is put into a graveyard from the battlefield), (?:you may )?return CARDNAME) from your graveyard to your hand\b/' => "$1 to its owner's hand",
        '/^(When enchanted \w+ (?:dies|is put into a graveyard from the battlefield), (?:you may )?return CARDNAME) from your graveyard /' => '$1 ',
        // The Ordeals: `… put a +1/+1 counter on it. Then if it has three or more +1/+1 counters on it, sacrifice CARDNAME.`
        '/^(Whenever enchanted creature attacks, put [^.]+ on) it\. Then if it has /' => '$1 enchanted creature. Then if enchanted creature has ',
        // What else it may be is kept as `orTo`; see Battles::insteadOfAPlayer().
        '/((?:deals|deal) combat damage to (?:a player|an opponent)|attacks (?:a player|an opponent))(?:, planeswalker,)? or (?:planeswalker|battle)\b/' => '$1',
        // Creatures attack only opponents, so their combat damage to a player is always to an opponent.
        '/^(Whenever CARDNAME deals combat damage to) an opponent,/' => '$1 a player,',
        '/^(Whenever an? [^,]+? you control deals combat damage to) an opponent,(?=.* that player\'s library)/' => '$1 a player,',
        // Nobody turns up what another player controls.
        '/^Whenever (?:you turn a permanent face up|a face-down permanent you control is turned face up), /' => 'Whenever a permanent you control is turned face up, ',
        '/ put ([+-]\d\/[+-]\d) counters on (it|that creature) equal to /' => ' put a number of $1 counters on $2 equal to ',
        // `Whenever another creature you control enters, if it has power 3 or greater, …`: read as `… with power 3 or greater enters, …`.
        '/^Whenever (another|a) creature you control enters, if it has power (\d+) or greater, /' => 'Whenever $1 creature you control with power $2 or greater enters, ',
        // `Whenever another creature you control enters, if it's a Human, …`: read as `Whenever another Human you control enters, …`.
        '/^Whenever (another|a) creature you control enters, if it\'s an? ([A-Z][a-z]+), /' => 'Whenever $1 $2 you control enters, ',
        // The first time that so much attacks is the first time that this triggers.
        '/^(Whenever you attack with creatures with total power \w+ or greater) for the first time each turn, (.+)$/' => '$1, $2 This ability triggers only once each turn.',
        '/^Whenever you attack with creatures with total power (\w+) or greater, /' => 'Whenever you attack, if you attacked with creatures with total power $1 or greater this combat, ',
        // `Whenever you attack with two or more creatures, …`: an intervening if on how many attacked.
        '/^Whenever you attack with (\w+) or more creatures, /' => 'Whenever you attack, if you attacked with $1 or more creatures this combat, ',
        // `Whenever an opponent casts a spell during your turn, …`: an intervening if.
        '/^(Whenever an opponent casts (?:a|an) [a-z ]*spell) during your turn, /' => "\$1, if it's your turn, ",
        // `Whenever CARDNAME attacks while you control a Dragon, …`: an intervening if.
        '/^Whenever CARDNAME attacks while you control (an? [A-Z][a-z]+), /' => 'Whenever CARDNAME attacks, if you control $1, ',
        '/^(When(?:ever)? a creature(?: with(?:out)? \w+)? attacks you) or a planeswalker you control, /' => '$1, ',
        "/^(Whenever you cast) a spell that's ((?:(?:white|blue|black|red|green),? (?:or )?)+(?:white|blue|black|red|green)), /" => '$1 a $2 spell, ',
        '/^(Whenever you cast) a spell, if (?:that spell|it) was kicked, /' => '$1 a kicked spell, ',
        // `Whenever you attack with two or more non-CARDNAME creatures, put a +1/+1 counter on each of those creatures.`
        '/^Whenever you attack with (\w+) or more non-CARDNAME creatures, (.+) on each of those creatures\./' => 'Whenever you attack, if you control $1 or more other attacking creatures, $2 on each other attacking creature you control.',
        // Said by an ability that something else gives it.
        '/^(Whenever CARDNAME deals (?:combat )?damage(?: to [a-z ]+)?, )its controller gains /' => '$1you gain ',
        '/^When CARDNAME enters untapped, /' => 'When CARDNAME enters, if CARDNAME is untapped, ',
        '/^(Whenever (?:a|another) creature you control) dies, if it had a \\+1\\/\\+1 counter on it, /' => '$1 with a +1/+1 counter on it dies, ',
        // `When you cast CARDNAME while you control a creature, you may copy CARDNAME.`, `When you cast CARDNAME from your hand, …`
        '/^When you cast CARDNAME while ([^,]+), /' => 'When you cast CARDNAME, if $1, ',
        '/^When you cast CARDNAME from your hand, /' => 'When you cast CARDNAME, if CARDNAME was cast from your hand, ',
        '/^(When you cast CARDNAME, (?:if [^.]+?, )?(?:you may )?copy) CARDNAME\b/' => '$1 it',
        // `Whenever a creature you control enters, if you cast it from your hand, …`: said of the creature.
        "/^(Whenever (?:a|an|another) [^,.]+? enters), if (?:it|that creature) entered from (a graveyard|your graveyard|exile) or you cast it from \\g2, /" => '$1 or was cast from $2, ',
        '/^(Whenever (?:a|an|another) [^,.]+? enters), if (it was cast|you cast it|you cast it from your hand), /' => '$1 once $2, ',
        "/^(Whenever (?:a|an|another) [^,.]+? enters), if you didn't cast it from your hand, /" => "\$1 though you didn't cast it from your hand, ",
        // Battalion: an intervening if on how many attacked.
        '/^Whenever CARDNAME and at least one other creature attack, /' => 'Whenever CARDNAME attacks, if you attacked with two or more creatures this combat, ',
        '/^Whenever CARDNAME and at least two other creatures attack, /' => 'Whenever CARDNAME attacks, if you attacked with three or more creatures this combat, ',
        // Two players: whose source it is can only be the opponent.
        '/^(Whenever a source an opponent controls deals (?:combat )?damage to you, )that player (?=\w+s\b)/' => '$1each opponent ',
        '/^(Whenever a source an opponent controls deals (?:combat )?damage to you(?: or a permanent you control)?, (?:you may have )?CARDNAME deals? \w+ damage to )that (?:player|source\'s controller)\./' => '$1each opponent.',
        "/^At the beginning of each player's end step, (?!.*\\bthat player\\b)/" => 'At the beginning of each end step, ',
        '/^(Whenever one or more \\+1\\/\\+1 counters are put on CARDNAME, )it /' => '$1CARDNAME ',
        '/^(Whenever [^,]+ attack) a player, /' => '$1, ',
        // Exert (rule 701.43): `You may exert CARDNAME as it attacks. When you do, …` is an attack trigger.
        '/^You may exert CARDNAME as it attacks\.(?=$| When you do, )/' => 'Whenever CARDNAME attacks, you may exert CARDNAME.',
        "/^If CARDNAME hasn't been exerted this turn, you may exert it as it attacks\.(?=$| When you do, )/" => "Whenever CARDNAME attacks, if CARDNAME hasn't been exerted this turn, you may exert CARDNAME.",
    ];

    /** What says something of the spell itself, in an ability that triggers as it is cast: not `tap target creature and put a counter on it`. */
    private const string THE_SPELL = '(?i:^(?:(?!target).)*\bit\b|copy|CARDNAME)';

    /** What `When CARDNAME …` waits for. */
    private const array OWN_EVENTS = [
        'enters' => 'enters', 'enters the battlefield' => 'enters', 'leaves the battlefield' => 'leaves', 'dies' => 'dies',
        'is put into a graveyard from the battlefield' => 'to_graveyard', 'is put into a graveyard from anywhere' => 'to_graveyard_anywhere', 'is put into your graveyard from your library' => 'to_graveyard_from_library',
        'attacks' => 'attacks', 'attacks alone' => 'attacks_alone', 'blocks' => 'blocks', 'becomes blocked' => 'blocked',
        'blocks a creature' => 'blocks_creature', 'becomes blocked by a creature' => 'blocked_by_creature', 'deals combat damage to a player' => 'combat_damage',
        'is turned face up' => 'turned_face_up', 'becomes tapped' => 'becomes_tapped', 'becomes untapped' => 'becomes_untapped', 'exploits a creature' => 'exploits', 'becomes monstrous' => 'monstrous', 'mutates' => 'mutates',
        'becomes the target of a spell or ability' => 'targeted',
        'becomes the target of a spell or ability an opponent controls' => 'targeted_by_opponent',
        'becomes the target of a spell or ability you control' => 'targeted_by_you',
        'becomes the target of a spell' => 'targeted_by_spell',
        'becomes the target of an Aura spell' => 'targeted_by_aura_spell',
    ];

    /** What `Whenever you cast …` waits for; see Game::castTriggers() for the zone and the kicker. */
    private const array CASTS = [
        'a noncreature spell' => 'cast_noncreature', 'an instant or sorcery spell' => 'cast_instant_sorcery', 'a spell' => 'cast_spell', 'a Spirit or Arcane spell' => 'cast_spirit_arcane',
        'a creature spell' => 'cast_creature', 'an artifact spell' => 'cast_artifact', 'an enchantment spell' => 'cast_enchantment',
        'a white spell' => 'cast_color_W', 'a blue spell' => 'cast_color_U', 'a black spell' => 'cast_color_B', 'a red spell' => 'cast_color_R', 'a green spell' => 'cast_color_G',
        'a multicolored spell' => 'cast_multicolored', 'a spell from your graveyard' => 'cast_from_graveyard',
        'a spell from exile' => 'cast_from_exile', 'a spell from anywhere other than your hand' => 'cast_not_from_hand', 'a kicked spell' => 'cast_kicked', 'a prepared spell' => 'cast_prepared',
    ];

    private const array CASTER_KIND = ['you cast' => 'you_cast_kind', 'an opponent casts' => 'opponent_cast_kind'];

    /** Words that would name the creatures a "one or more" trigger does not remember. */
    private const string THEM = 'it|its(?! owner\'s hand)|they|them|their|those creatures';

    /**
     * What each wording waits for. The last group is what the ability does. A row holds:
     *
     *  - the pattern;
     *  - the event, with `$1` for a group, or `[group, [words => event]]`; words not listed do not fit;
     *  - or, for wordings a row cannot say, the name of a method that reads them;
     *  - and options:
     *    `not`     words the rest may not use, as the trigger cannot tell what they mean;
     *    `extra`   what else the trigger holds: `$2` is a group (left out when empty), `?$2` true when the group is there, `$1=another` whether it is that, `#2` the number read by `number`;
     *    `number`  a group that is a number, in words or digits;
     *    `subtype` a group that is a creature or other subtype, in either number;
     *    `on`      `creature` or `noncreature`: only on a card that is (is not) one;
     *    `whole`   events that all trigger it, when the rest is read as it stands; `itself` adds the card's own death when it is a creature;
     *    `player`  "that player" is the one the event is about, untargeted;
     *    `reword`  a pattern and what to change it to, in the rest.
     */
    private const array TRIGGERS = [
        ['/^When CARDNAME becomes level (\d+), (.+)$/', 'class_level_$1'],
        ['/^Whenever you solve a Case, (.+)$/', 'you_solve'],
        ['/^(?:When|Whenever) CARDNAME ([^,]+?)( while saddled)?, (.+)$/', [1, self::OWN_EVENTS], ['extra' => ['saddled' => '?$2']]],
        ['/^(?:When|Whenever) CARDNAME (blocks or becomes blocked|attacks or blocks), (.+)$/', 'readTwoCombatEvents'],
        // "That player" is its controller: with two players, the opponent.
        ['/^Whenever a (nontoken )?creature an opponent controls dies, (.+)$/', 'creature_dies_any', ['reword' => ['/\bthat player\b/', 'each opponent'], 'extra' => ['nontoken' => '?$1']]],
        // Not a trigger: it happens as that is done; see Game::turnFaceUp().
        ['/^When CARDNAME is just turned face up, (put .+)$/', 'as_turned_up'],
        ['/^When you unlock (?:this|the (left|right)) door, (.+)$/', 'unlocked the $1'],
        ['/^When you cycle CARDNAME, (.+)$/', 'cycled'],
        ['/^Whenever you cycle (?:a|another) card, (.+)$/', 'you_cycle'],
        // "That player" is that opponent (or, each player's upkeep, the active player); see Game::trigger().
        ["/^At the beginning of each opponent's upkeep, (.+)$/", 'opponent_upkeep', ['player' => true]],
        ["/^At the beginning of each (?:player's )?upkeep, (?!if (?:no spells were|a player) cast )(.+)$/", 'each_upkeep', ['player' => true]],
        ["/^At the beginning of each player's end step, (.+)$/", 'each_end_step', ['player' => true]],
        ["/^At the beginning of each player's draw step, (that player loses \\w+ life and searches .+)$/", 'each_draw_step', ['player' => true]],
        ["/^At the beginning of each opponent's end step, (.+)$/", 'opponent_end_step', ['player' => true]],
        ['/^Whenever a player draws a card, (.+)$/', 'any_draw', ['player' => true]],
        ['/^Whenever an opponent draws a card, (.+)$/', 'opponent_draw', ['player' => true]],
        ['/^Whenever an opponent loses life during your turn, (.+)$/', 'opponent_loses_life_your_turn', ['player' => true]],
        ['/^Whenever an opponent loses life, (.+)$/', 'opponent_loses_life', ['player' => true]],
        ["/^Whenever a land enters (?:the battlefield )?under an opponent's control, (.+)$/", 'opponent_landfall', ['player' => true]],
        // Any damage, not only combat; see Game::dealDamage().
        ['/^Whenever CARDNAME deals damage, (.+)$/', 'deals_damage'],
        ['/^(?:When|Whenever) CARDNAME deals damage to (a player|an opponent), (.+)$/', [1, ['a player' => 'damages_player', 'an opponent' => 'damages_opponent']], ['player' => true]],
        // The card discarded is the context; see Game::discardedBy().
        ['/^Whenever you (?:cycle or )?discard an? (creature|land|artifact|enchantment|instant or sorcery) card, (.+)$/', 'you_discard_kind', ['not' => 'it|that card', 'extra' => ['objectKind' => '$1']]],
        ['/^Whenever an opponent (?:cycles or )?discards a card, (.+)$/', 'opponent_discards', ['not' => 'it|that card', 'player' => true]],
        // "One or more" triggers once for them all. A permanent is never discarded, so "another card" is any card.
        ['/^Whenever you (?:cycle or )?discard (a card|another card|one or more cards), (.+)$/', [1, ['a card' => 'you_discard', 'another card' => 'you_discard', 'one or more cards' => 'you_discard_batch']], ['not' => 'exiles? (?:it|that card)|(?:play|cast|reveal) that card']],
        // Mana abilities do not use the stack and never get to Game::activate().
        ["/^Whenever you activate (an ability that isn't a mana ability|an exhaust ability)(?: that isn't a mana ability)?, (.+)$/", [1, ['an ability that isn\'t a mana ability' => 'you_activate', 'an exhaust ability' => 'you_activate_exhaust']], ['not' => 'it|that ability']],
        // The Nth total mana spent this turn; see Game::pay().
        ['/^Whenever you expend (\d+), (.+)$/', 'expend_$1'],
        ['/^Whenever a creature you control explores, (.+)$/', 'creature_explores'],
        ['/^Whenever a creature you control explores a land card, (.+)$/', 'creature_explores_land'],
        ['/^Whenever a creature you control explores a nonland card, (.+)$/', 'creature_explores_nonland'],
        ['/^Whenever another creature you control explores, (.+)$/', 'creature_explores', ['extra' => ['objectKind' => 'creature', 'other' => true]]],
        ['/^Whenever (a|another) (permanent|creature) you control is turned face up, (.+)$/', 'permanent_turned_face_up', ['extra' => ['objectKind' => '$2', 'other' => '$1=another']]],
        // "It" is that creature; see Game::checkStateBasedActions().
        ['/^Whenever a creature you control becomes tapped, (.+)$/', 'creature_becomes_tapped'],
        ['/^Whenever (another) (creature) you control becomes tapped, (.+)$/', 'creature_becomes_tapped', ['extra' => ['objectKind' => '$2', 'other' => '$1=another']]],
        ['/^Whenever (an?|another) ([A-Z][a-z]+) you control becomes tapped, (.+)$/', 'creature_becomes_tapped', ['subtype' => 2, 'extra' => ['objectKind' => '$2', 'other' => '$1=another']]],
        ['/^Whenever a creature an opponent controls becomes tapped, (.+)$/', 'opponent_creature_becomes_tapped'],
        ['/^Whenever you commit a crime, (.+)$/', 'you_commit_crime'],
        ['/^Whenever you forage, (.+)$/', 'you_forage'],
        ['/^Whenever you play a land, (.+)$/', 'you_play_land'],
        // Itself included unless "another"; see Game::moveTo().
        ['/^Whenever (a|another) (nontoken creature|creature token|token|nontoken permanent|creature|permanent|artifact|enchantment|land|[A-Z][a-z]+) you control leaves the battlefield, (.+)$/', 'permanent_leaves_yours', ['not' => 'it|its|that creature|that permanent', 'extra' => ['objectKind' => '$2', 'other' => '$1=another']]],
        ['/^Whenever a creature dealt damage by CARDNAME this turn dies, (.+)$/', 'damaged_dies'],
        ["/^At the beginning of the (?:upkeep|end step|draw step) of enchanted (?:creature|permanent|artifact|land|enchantment)'s controller, (.+)$/", 'readHostStep'],
        ['/^At the beginning of (combat on your turn|each combat|your draw step|your upkeep|your end step|the end step|each end step), (.+)$/', [1, ['combat on your turn' => 'begin_combat', 'each combat' => 'each_combat', 'your draw step' => 'draw_step', 'your upkeep' => 'upkeep', 'your end step' => 'end_step', 'the end step' => 'each_end_step', 'each end step' => 'each_end_step']]],
        ['/^Whenever an opponent casts a spell, (.+)$/', 'opponent_cast'],
        ['/^Whenever an opponent casts their (first|second) spell each turn, (.+)$/', [1, ['first' => 'opponent_first_spell', 'second' => 'opponent_second_spell']]],
        ['/^Whenever an opponent casts an? (creature|noncreature|artifact|enchantment|instant or sorcery|multicolored) spell, (.+)$/', 'opponent_cast_kind', ['extra' => ['objectKind' => '$1']]],
        ['/^At the beginning of each of your main phases, (.+)$/', '', ['whole' => ['first_main', 'postcombat_main']]],
        ['/^At the beginning of each of your postcombat main phases, (.+)$/', 'postcombat_main'],
        ["/^At the beginning of combat on each opponent's turn, (.+)$/", 'opponent_combat', ['reword' => ['/\bthat player controls\b/', 'an opponent controls']]],
        ['/^At the beginning of your (first|precombat|second|postcombat) main phase, (.+)$/', [1, ['first' => 'first_main', 'precombat' => 'first_main', 'second' => 'second_main', 'postcombat' => 'postcombat_main']]],
        ["/^At the beginning of (?:enchanted player's (?:upkeep|first upkeep each turn|postcombat main phase)|each of enchanted player's postcombat main phases), (.+)$/", 'readCurse'],
        ['/^(?:Landfall — )?Whenever a land (?:you control enters|enters the battlefield under your control|enters under your control), (.+)$/', 'landfall'],
        ['/^Whenever CARDNAME or another Ally (?:you control enters|enters the battlefield under your control)(?: the battlefield)?, (.+)$/', '', ['whole' => ['enters', 'ally_enters_other']]],
        // "It" is that creature; see Game::attachedTrigger().
        ['/^(?:When|Whenever) (?:equipped|enchanted) creature (attacks|blocks|deals combat damage to a player|dies), (.+)$/', [1, ['attacks' => 'attached_attacks', 'blocks' => 'attached_blocks', 'deals combat damage to a player' => 'attached_combat_damage', 'dies' => 'attached_dies']]],
        ['/^(?:When|Whenever) (?:equipped|enchanted) creature (attacks alone|becomes blocked|becomes tapped), (.+)$/', [1, ['attacks alone' => 'attached_attacks_alone', 'becomes blocked' => 'attached_becomes_blocked', 'becomes tapped' => 'attached_becomes_tapped']]],
        ['/^Whenever an? (equipped|enchanted) creature you control (attacks|blocks|deals combat damage to a player), (.+)$/', [2, ['attacks' => 'creature_attacks', 'blocks' => 'creature_blocks', 'deals combat damage to a player' => 'creature_combat_damage']], ['extra' => ['objectKind' => '$1 creature', 'other' => false]]],
        ['/^Whenever (?:an?|another) (?:creature|[A-Z][a-z]+) you control(?: with [a-z0-9 ]+)? (?:attacks alone|attacks|blocks|becomes blocked|deals combat damage to a player), (.+)$/', 'readCreatureInCombat'],
        ['/^Whenever a creature (?:attacks you|an opponent controls attacks), (.+)$/', 'opponent_creature_attacks'],
        // More than at the last check; see Game::checkStateBasedActions().
        ['/^Whenever a creature (?:an opponent controls )?deals combat damage to you, (.+)$/', 'creature_combat_damages_you', ['not' => 'it|its|that creature|that player|its controller']],
        ['/^Whenever a source an opponent controls deals damage to you, (.+)$/', 'opponent_source_damages_you', ['not' => 'it|its|that source|that much|that player|its controller']],
        ['/^When ((?:you control|you have|you don\'t own|there are|CARDNAME has) .+?), (.+)$/', 'readState'],
        ["/^When CARDNAME is exiled from the battlefield while you're activating a craft ability, (.+)$/", 'crafted'],
        ['/^Whenever day becomes night or night becomes day, (.+)$/', 'day_night'],
        // Cards moving to and from a graveyard; see Game::moveTo() and Game::removeFromZone().
        ['/^Whenever (?:(one) or more|an?) (?:(creature|artifact|enchantment|land|permanent|instant or sorcery|[A-Z][a-z]+) )?cards? leaves? your graveyard, (.+)$/', 'left_graveyard_yours', ['not' => self::THEM.'|that card|those cards', 'extra' => ['objectKind' => '$2', 'batch' => '?$1']]],
        ['/^Whenever (?:(one) or more|an?) (?:(creature|artifact|enchantment|land|permanent|instant or sorcery|[A-Z][a-z]+) )?cards? leaves? an opponent\'s graveyard, (.+)$/', 'left_graveyard_theirs', ['not' => self::THEM.'|that card|those cards', 'extra' => ['objectKind' => '$2', 'batch' => '?$1']]],
        ["/^Whenever (?:(one) or more|an?) (?:(creature|artifact|enchantment|land|permanent|instant or sorcery|[A-Z][a-z]+) )?cards? (?:is|are) put into (your|an opponent's) graveyard from anywhere, (.+)$/", [3, ['your' => 'card_to_graveyard_yours', 'an opponent\'s' => 'card_to_graveyard_opponent']], ['not' => self::THEM.'|that card|those cards|that player', 'extra' => ['objectKind' => '$2', 'batch' => '?$1']]],
        // "One or more": the first of them, while the others wait with it.
        ['/^Whenever one or more (other )?([A-Z][a-z]+) you control enter(?: the battlefield)?, (.+)$/', 'permanent_enters_yours', ['not' => self::THEM, 'subtype' => 2, 'extra' => ['objectKind' => '$2', 'batch' => true, 'other' => '?$1']]],
        ['/^Whenever one or more (?:other )?(?!Zz)([A-Z][a-z]+) you control die, (.+)$/', 'creature_dies_other', ['not' => self::THEM, 'on' => 'noncreature', 'subtype' => 1, 'extra' => ['subtype' => '$1', 'batch' => true, 'other' => true]]],
        ['/^Whenever one or more (other )?([A-Z][a-z]+) you control (?:die|are put into a graveyard from the battlefield), (.+)$/', 'permanent_to_graveyard_yours', ['not' => self::THEM, 'subtype' => 2, 'extra' => ['objectKind' => '$2', 'batch' => true, 'other' => '?$1']]],
        ['/^Whenever one or more (other )?([A-Z][a-z]+) you control leave the battlefield, (.+)$/', 'permanent_leaves_yours', ['not' => self::THEM, 'subtype' => 2, 'extra' => ['objectKind' => '$2', 'batch' => true, 'other' => '?$1']]],
        ['/^Whenever one or more (?:other )?(nontoken )?creatures die, (.+)$/', 'creature_dies_other', ['not' => self::THEM, 'on' => 'noncreature', 'extra' => ['anyController' => true, 'batch' => true, 'nontoken' => '?$1']]],
        ['/^Whenever one or more other (nontoken )?creatures die, (.+)$/', 'creature_dies_other', ['not' => self::THEM, 'extra' => ['anyController' => true, 'batch' => true, 'nontoken' => '?$1']]],
        ['/^Whenever one or more ([A-Z][a-z]+) you control deal combat damage to a player, (.+)$/', 'creature_combat_damage', ['not' => self::THEM.'|that player', 'subtype' => 1, 'extra' => ['subtype' => '$1', 'batch' => true]]],
        ['/^Whenever you (sacrifice|discard) one or more (other )?([A-Z][a-z]+)( cards)?, (.+)$/', [1, ['sacrifice' => 'you_sacrifice', 'discard' => 'you_discard_kind']], ['not' => self::THEM.'|that many', 'subtype' => 3, 'extra' => ['objectKind' => '$3', 'batch' => true, 'other' => '?$2']]],
        ['/^When you sacrifice CARDNAME, (.+)$/', 'sacrificed'],
        ['/^Whenever you get one or more \{E\}, (.+)$/', 'you_get_energy'],
        // Damage outside combat, or any; see Game::dealDamage().
        ['/^Whenever a source you control deals noncombat damage to an opponent, (.+)$/', 'your_source_noncombat_damages_opponent', ['not' => 'it|that source', 'player' => true]],
        ['/^Whenever (an opponent is|one or more opponents are) dealt (noncombat )?damage, (.+)$/', [2, ['' => 'opponent_dealt_damage', 'noncombat ' => 'opponent_dealt_noncombat_damage']], ['not' => 'they', 'player' => true]],
        ["/^Whenever you're dealt damage, (.+)$/", 'you_dealt_damage'],
        ['/^Whenever (a|another) (creature|[A-Z][a-z]+) (you control|an opponent controls) is dealt damage, (.+)$/', [3, ['you control' => 'yours_dealt_damage', 'an opponent controls' => 'opponents_dealt_damage']], ['extra' => ['objectKind' => '$2', 'other' => '$1=another']]],
        // Whoever controls it.
        ['/^Whenever a (creature|[A-Z][a-z]+) attacks, (.+)$/', 'any_creature_attacks', ['extra' => ['objectKind' => '$1']]],
        ['/^Whenever (an?|another) (creature|permanent|artifact|land|[A-Z][a-z]+) you control becomes untapped, (.+)$/', 'permanent_becomes_untapped', ['extra' => ['objectKind' => '$2', 'other' => '$1=another']]],
        // Once, however many; see Game::combatDamage() and Game::declareAttackers().
        ['/^Whenever one or more creatures you control deal combat damage to a player, (.+)$/', 'you_combat_damage_batch', ['not' => 'they|those creatures|that player']],
        ['/^Whenever one or more creatures (?|you control with power (\w+) or greater|with power (\w+) or greater you control) attack, (.+)$/', 'you_attack_strongest', ['not' => self::THEM, 'number' => 1, 'extra' => ['minPower' => '#1']]],
        ['/^Whenever (?|one or more ([A-Z][a-z]+) you control attack|you attack with one or more ([A-Z][a-z]+)), (.+)$/', 'you_attack_kind', ['not' => self::THEM, 'subtype' => 1, 'extra' => ['objectKind' => '$1']]],
        ['/^Whenever an opponent attacks(?: with one or more creatures)?, (.+)$/', 'opponent_attack', ['not' => self::THEM.'|that player']],
        ['/^Whenever (?:you attack|one or more creatures you control attack), (.+)$/', 'you_attack', ['reword' => ['/^they (get|gain)/', 'attacking creatures you control $1']]],
        ['/^Whenever (?:another|a) creature (?:you control )?with power \w+ or greater enters(?: the battlefield)?(?: under your control)?, (.+)$/', 'readStrongCreatureEnters'],
        // Once for creatures dying together. Without "other" only on a noncreature, which is never among them.
        ['/^Whenever one or more other (nontoken )?creatures you control die, (.+)$/', 'creature_dies_other', ['not' => self::THEM, 'extra' => ['batch' => true, 'nontoken' => '?$1']]],
        ['/^Whenever one or more (nontoken )?creatures you control die, (.+)$/', 'creature_dies_other', ['on' => 'noncreature', 'not' => self::THEM, 'extra' => ['batch' => true, 'nontoken' => '?$1']]],
        // Only created tokens enter in batches, so nontoken creatures entering together each trigger it.
        ['/^Whenever one or more other nontoken creatures you control enter(?: the battlefield)?, (.+)$/', 'permanent_enters_yours', ['not' => self::THEM, 'extra' => ['objectKind' => 'nontoken creature', 'other' => true]]],
        ['/^Whenever one or more nontoken creatures you control enter(?: the battlefield)?, (.+)$/', 'permanent_enters_yours', ['on' => 'noncreature', 'not' => self::THEM, 'extra' => ['objectKind' => 'nontoken creature', 'other' => true]]],
        ['/^Whenever one or more other creatures (?:you control enter|enter(?: the battlefield)? under your control)(?: the battlefield)?, (.+)$/', 'creatures_enter_other', ['not' => self::THEM.'|of that crowd']],
        ['/^Whenever one or more creatures (?:you control enter|enter(?: the battlefield)? under your control)(?: the battlefield)?, (.+)$/', 'creatures_enter_other', ['on' => 'noncreature', 'not' => self::THEM.'|of that crowd']],
        ['/^Whenever another creature you control enters(?: the battlefield)?, (.+)$/', 'creature_enters_other'],
        // On a noncreature it is any other creature; on a creature, itself too.
        ['/^Whenever a creature you control enters(?: the battlefield)?, (.+)$/', 'creature_enters_other', ['on' => 'noncreature']],
        ['/^Whenever a creature you control enters(?: the battlefield)?, (.+)$/', '', ['on' => 'creature', 'not' => 'it|its|that creature(?:\'s)?', 'whole' => ['enters', 'creature_enters_other']]],
        ["/^Whenever (?:another|a) (?:nontoken )?creature (?:enters(?: the battlefield)?|an opponent controls enters|enters(?: the battlefield)? under an opponent's control), (.+)$/", 'readAnyCreatureEnters'],
        ['/^(?:When|Whenever) (a|another) (?!Creature )([A-Z][a-z]+) you control enters(?: the battlefield)?, (.+)$/', 'subtype_enters', ['extra' => ['subtype' => '$2', 'other' => '$1=another']]],
        ["/^Whenever (?:an?|another) .+ enters(?: the battlefield)?(?: under your control| under an opponent's control)?, (.+)$/", 'readPermanentEnters'],
        ['/^Whenever (a|another) (creature|permanent|artifact|enchantment|land|[A-Z][a-z]+) you control becomes the target of a spell or ability( an opponent controls| you control)?, (.+)$/', [3, ['' => 'yours_targeted', ' an opponent controls' => 'yours_targeted_by_opponent', ' you control' => 'yours_targeted_by_you']], ['not' => 'it|its|that (?:spell|ability|creature|permanent)', 'extra' => ['objectKind' => '$2', 'other' => '$1=another']]],
        ['/^Whenever (an|another) (nontoken )?artifact you control is put into a graveyard from the battlefield, (.+)$/', 'artifact_to_graveyard', ['not' => 'it|its|that artifact', 'extra' => ['objectKind' => 'artifact', 'other' => '$1=another', 'nontoken' => '?$2']]],
        ['/^Whenever (an?|another) (enchantment|land|permanent|nontoken permanent|[A-Z][a-z]+) you control is put into a graveyard from the battlefield, (.+)$/', 'permanent_to_graveyard_yours', ['not' => 'it|its|that (?:card|permanent|land|enchantment)', 'extra' => ['objectKind' => '$2', 'other' => '$1=another']]],
        // A token goes to a graveyard only from the battlefield.
        ['/^Whenever (an?|another) (Treasure|Food|Clue|Blood) you control is put into a graveyard, (.+)$/', 'permanent_to_graveyard_yours', ['not' => 'it|its|that (?:card|permanent|land|enchantment)', 'extra' => ['objectKind' => '$2', 'other' => '$1=another']]],
        ['/^Whenever (an?|another) (?!Creature |Artifact )(enchantment|land|nontoken permanent|[A-Z][a-z]+) is put into a graveyard from the battlefield, (.+)$/', 'permanent_to_graveyard_any', ['not' => 'it|its|that (?:card|permanent|land|enchantment|player)|its controller|its owner', 'extra' => ['objectKind' => '$2', 'other' => '$1=another']]],
        ['/^Whenever (you sacrifice|a player sacrifices|an opponent sacrifices) (an?|another) (permanent|creature|artifact|enchantment|land|token|nontoken creature|nontoken permanent|[A-Z][a-z]+), (.+)$/', [1, ['you sacrifice' => 'you_sacrifice', 'a player sacrifices' => 'player_sacrifices', 'an opponent sacrifices' => 'opponent_sacrifices']], ['not' => 'it|its|that (?:permanent|creature|artifact|enchantment|land|token|player|card)', 'extra' => ['objectKind' => '$3', 'other' => '$2=another']]],
        ['/^Whenever (?:an?|another) (?:nontoken )?(?!Creature |Artifact )[A-Z][a-z]+ you control dies, (.+)$/', 'readSubtypeDies'],
        // Once for another creature dying, and once for itself when it is a creature (a card, so never a token).
        ['/^Whenever a (nontoken )?creature you control dies, (.+)$/', '', ['whole' => ['creature_dies_other'], 'itself' => true, 'extra' => ['nontoken' => '?$1']]],
        ['/^Whenever a creature (token) you control dies, (.+)$/', '', ['whole' => ['creature_dies_other'], 'extra' => ['tokenOnly' => '?$1']]],
        ['/^Whenever a (nontoken )?creature dies, (.+)$/', '', ['whole' => ['creature_dies_other', 'creature_dies_any'], 'itself' => true, 'not' => 'target|it|its|that creature', 'extra' => ['nontoken' => '?$1']]],
        // Its counters and power as it last existed on the battlefield; see Game::$diedWithCounter and Game::$diedPower.
        ['/^Whenever a creature you control with a \+1\/\+1 counter on it dies, (.+)$/', '', ['whole' => ['creature_dies_other'], 'itself' => true, 'not' => 'target|it|its|that creature', 'extra' => ['diedWithCounter' => true]]],
        ['/^Whenever another creature you control with a \+1\/\+1 counter on it dies, (.+)$/', '', ['whole' => ['creature_dies_other'], 'not' => 'target|it|its|that creature', 'extra' => ['diedWithCounter' => true]]],
        ['/^Whenever a creature you control (?|with power (\w+) or greater dies|dies, if it had power (\w+) or greater), (.+)$/', '', ['whole' => ['creature_dies_other'], 'itself' => true, 'not' => 'target|it|its|that creature', 'number' => 1, 'extra' => ['diedMinPower' => '#1']]],
        ['/^Whenever another creature you control (?|with power (\w+) or greater dies|dies, if it had power (\w+) or greater), (.+)$/', '', ['whole' => ['creature_dies_other'], 'not' => 'target|it|its|that creature', 'number' => 1, 'extra' => ['diedMinPower' => '#1']]],
        ['/^Whenever another (nontoken )?creature you control dies, (.+)$/', 'creature_dies_other', ['extra' => ['nontoken' => '?$1']]],
        // `creature_dies_any` fires for other players' creatures, so this listens to both; see triggerBody().
        ['/^Whenever another (nontoken )?creature dies, (.+)$/', 'creature_dies_other', ['extra' => ['anyController' => true, 'nontoken' => '?$1']]],
        ['/^Whenever (?:you put |one or more |an? )[^,]*?counters? (?:are put |is put )?on (.+)$/', 'readCountersPut'],
        ['/^Whenever a player casts (?:a spell(?: of the chosen (?:color|type))?|an? (?:creature|noncreature|artifact|enchantment|instant or sorcery|multicolored) spell), ((?:if [^,.]+ spent to cast [^,.]+, )?(?:CARDNAME deals? \w+ damage to that player|that player loses \w+ life))\.$/', 'readAnyCaster'],
        // Any player's spell, the caster's own included; see Game::castSpell().
        ['/^Whenever a player casts a spell, (.+)$/', 'any_cast', ['not' => 'that player|its controller|that spell|it']],
        ['/^Whenever a player casts (?|an? (creature|noncreature|artifact|enchantment|instant or sorcery|multicolored|[A-Z][a-z]+) spell|a spell with (mana value \d+ or (?:greater|less))|a spell (of the chosen (?:color|type))), (.+)$/', 'any_cast_kind', ['not' => 'that player|its controller|that spell|it', 'extra' => ['objectKind' => '$1']]],
        // Kor Firewalker, the Crystal Rods.
        ['/^Whenever a player casts an? (white|blue|black|red|green) spell, (.+)$/', [1, ['white' => 'any_cast_color_W', 'blue' => 'any_cast_color_U', 'black' => 'any_cast_color_B', 'red' => 'any_cast_color_R', 'green' => 'any_cast_color_G']], ['reword' => ['/^you may gain (\w+) life\.?$/', 'you gain $1 life.']]],
        ['/^Whenever a player casts their second spell each turn, (.+)$/', '', ['not' => 'that player|they|it|that spell', 'whole' => ['second_spell', 'opponent_second_spell']]],
        ['/^Whenever you draw a card, (.+)$/', 'you_draw'],
        ['/^Whenever you draw your first card during each of your draw steps, (.+)$/', 'first_draw_step'],
        ['/^Whenever you draw your second card each turn, (.+)$/', 'second_draw'],
        ['/^Whenever the final chapter ability of a Saga you control resolves, (.+)$/', 'final_chapter'],
        ['/^Whenever you create an? (?:(creature|artifact|[A-Z][a-z]+) )?tokens?, (.+)$/', 'you_create_token', ['not' => 'it|that token|they|those tokens', 'extra' => ['objectKind' => '$1']]],
        // Once per batch of tokens; see Game::createToken().
        ['/^Whenever you create one or more tokens?, (.+)$/', 'you_create_tokens', ['not' => 'it|that token|they|those tokens']],
        ['/^Whenever one or more tokens you control enter(?: the battlefield)?, (.+)$/', 'you_create_tokens', ['not' => 'it|that token|they|those tokens|them']],
        ['/^Whenever you mill one or more cards, (.+)$/', 'you_mill'],
        ['/^Whenever you (scry|surveil), (.+)$/', 'you_$1'],
        ['/^Whenever you lose life during your turn, (.+)$/', 'you_lose_life_your_turn'],
        ['/^Whenever you lose life, (.+)$/', 'you_lose_life'],
        ['/^Whenever an opponent gains life, (.+)$/', 'opponent_gains_life', ['not' => 'that player']],
        ['/^Whenever you gain life for the first time each turn, (.+)$/', 'first_gain_life'],
        ['/^Whenever you gain life, (.+)$/', 'gain_life'],
        ['/^(?:Heroic — )?Whenever you cast a spell that targets CARDNAME, (.+)$/u', 'heroic'],
        // Once for each such spell, however many creatures it targets.
        ["/^Whenever you cast an? (?:(instant or sorcery|noncreature|creature) )?spell that targets (?:a|one or more) creatures? (you control|an opponent controls|your opponents control|you don't control), (.+)$/u", [2, ['you control' => 'heroic_any', 'an opponent controls' => 'cast_targets_opponent_creature', 'your opponents control' => 'cast_targets_opponent_creature', 'you don\'t control' => 'cast_targets_opponent_creature']], ['not' => 'it|its|that creature|that spell|those creatures', 'extra' => ['objectKind' => '$1']]],
        ['/^Whenever you cast an? (?:(instant or sorcery|noncreature|creature|[A-Z][a-z]+) )?spell that targets (?:an?|one or more) (creature|permanent|[A-Z][a-z]+)s?, (.+)$/', 'you_cast_kind', ['not' => 'that (?:creature|permanent|land|artifact)', 'extra' => ['objectKind' => '$1', 'spellTargets' => '$2']]],
        ['/^Whenever you copy an instant or sorcery spell, (.+)$/', 'you_copy_kind', ['extra' => ['objectKind' => 'instant or sorcery']]],
        ['/^Whenever you cast a (creature )?spell of the chosen (type|color), (.+)$/', 'readCastOfChosen'],
        // The kinds of spell are those of Selector::event().
        ['/^Whenever (you cast|an opponent casts) a spell (?:that has an X|with \{X\}) in its mana cost, (.+)$/', [1, self::CASTER_KIND], ['extra' => ['objectKind' => 'x spell']]],
        ["/^Whenever you cast a spell during (your|an opponent's) turn, (.+)$/", [1, ['your' => 'cast_spell_your_turn', 'an opponent\'s' => 'cast_spell_opponent_turn']]],
        ["/^Whenever you cast your first spell during each opponent's turn, (.+)$/", 'first_spell_opponent_turn'],
        ['/^Whenever you cast your (first|second|third) spell each turn, (.+)$/', [1, ['first' => 'first_spell', 'second' => 'second_spell', 'third' => 'third_spell']]],
        ['/^Whenever (you cast|an opponent casts) a (historic|legendary|colorless) spell, (.+)$/', [1, self::CASTER_KIND], ['extra' => ['objectKind' => '$2']]],
        ['/^Whenever (you cast|an opponent casts) a creature spell (?:that has|with) (flying|trample|deathtouch|lifelink|menace|reach|haste|vigilance|first strike|defender), (.+)$/', [1, self::CASTER_KIND], ['extra' => ['objectKind' => 'creature with $2']]],
        ['/^Whenever (you cast|an opponent casts) a creature spell with (power|toughness) (\w+) or greater, (.+)$/', [1, self::CASTER_KIND], ['number' => 3, 'extra' => ['objectKind' => 'creature with $2 $3 or greater']]],
        ['/^Whenever (you cast|an opponent casts) a spell with (mana value \d+ or (?:greater|less)), (.+)$/', [1, self::CASTER_KIND], ['extra' => ['objectKind' => '$2']]],
        ['/^Whenever (you cast|an opponent casts) an? (creature|noncreature|artifact|enchantment) spell with (mana value \d+ or (?:greater|less)), (.+)$/', [1, self::CASTER_KIND], ['extra' => ['objectKind' => '$2 with $3']]],
        ['/^Whenever (you cast|an opponent casts) an? (?!Spirit |Arcane )([A-Z][a-z]+) spell, (.+)$/', [1, self::CASTER_KIND], ['extra' => ['objectKind' => '$2']]],
        ['/^Whenever (?:you cast|an opponent casts) an? (?:[A-Z][a-z]+, )*[A-Z][a-z]+,? or [A-Z][a-z]+ spell, (.+)$/', 'readCastOfSubtypes'],
        ['/^Whenever you cast ([^,]+), (.+)$/', [1, self::CASTS]],
        // `When you cast this spell, draw a card.` (rule 603.2): it triggers from the stack and resolves even if the spell is countered.
        ['/^When you cast CARDNAME, ((?:if [^.]+?, )?(?:you may )?copy it\b.*)$/', 'cast_self'],
        ['/^When you cast CARDNAME, (any player may [^.]+\. If a player does, counter CARDNAME\.)$/', 'cast_self', ['reword' => ['/\bCARDNAME(?=\.$)/', 'that spell']]],
        ['/^When you cast CARDNAME, if it was kicked, (.+)$/', 'cast_self', ['not' => self::THE_SPELL, 'extra' => ['kicked' => true]]],
        ['/^When you cast CARDNAME, (if [^.,]+ spent to cast it, (?:(?!\bcopy\b|\bit\b).)+)$/', 'cast_self'],
        ['/^When you cast CARDNAME, (.+)$/', 'cast_self', ['not' => self::THE_SPELL]],
    ];

    /**
     * `Whenever a creature you control attacks, it deals 1 damage to target
     * player.`: the same trigger with damage of CARDNAME, dealt by the one the
     * event is about; see `dealer` in Game::trigger().
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function dealtByAnother(string $line, array &$result): bool
    {
        if (! preg_match('/^(When(?:ever)? (?:(?:an?|another|equipped|enchanted) (?:(?!CARDNAME)[^.,"])+|you cast an? (?:(?!CARDNAME)[^.,"])*?spell(?: (?:(?!CARDNAME)[^.,"])+)?), (?:you may have )?)(?:it|that [a-z]+|that [A-Z]\w+) (deals? [^"]+)$/', $line, $m)) {
            return false;
        }
        [$found, $before, $hit] = [$result, count($result['triggered'] ?? []), 0];
        // `it deals that much damage to each other creature`: other than the one that deals it.
        $m[2] = (string) preg_replace('/\beach other creature\b(?! you control)/', 'each creature', $m[2], count: $other);
        if (! self::triggered($m[1].'CARDNAME '.preg_replace("/\bits (power|controller)\b/", "that creature's $1", $m[2]), $found)) {
            return false;
        }
        $mark = function (array $effects) use (&$mark, &$hit, $other): array {
            foreach ($effects as $i => $effect) {
                foreach (array_intersect_key($effect, ['then' => true, 'else' => true, 'does' => true]) as $key => $more) {
                    $effect[$key] = is_array($more) ? $mark($more) : $more;
                }
                if (($effect['type'] ?? null) === 'damage' && ! isset($effect['with'])) {
                    $hit++;
                    $effect['dealtBy'] = 'event';
                    $effect = $other > 0 && ($effect['each'] ?? null) === 'creature' ? ['each' => 'creature_other'] + $effect : $effect;
                } elseif (($effect['type'] ?? null) === 'optional_cost') {
                    $effect['text'] = str_replace('You may have CARDNAME deal ', 'You may have it deal ', $effect['text']);
                }
                $effects[$i] = $effect;
            }

            return $effects;
        };
        for ($i = $before; $i < count($found['triggered']); $i++) {
            $found['triggered'][$i] = ['text' => $line, 'effects' => $mark($found['triggered'][$i]['effects'])] + $found['triggered'][$i];
        }
        // `… to each creature and each player` is damage twice, all of it by the same one.
        $many = count($found['triggered']) - $before;
        if ($hit !== $many && ($hit !== 2 * $many || preg_match('/\bCARDNAME\b|\. /', $m[2]) === 1)) {
            return false;
        }
        $result = $found;

        return true;
    }

    /**
     * `Whenever a creature enters, that creature's controller may have it deal
     * damage equal to its power to any target of their choice.`, `When
     * enchanted creature dies, its controller chooses target creature one of
     * their opponents controls.`: one ability for what is yours, and one for
     * what is an opponent's, whose targets that opponent chooses.
     */
    private static function byWhoeverHasIt(string $line, array &$result): bool
    {
        $found = $result;
        $before = count($result['triggered'] ?? []);
        if (preg_match('/^(Whenever a creature) enters, that creature\'s controller may (have it deal .+ to any target) of their choice\.$/', $line, $m)) {
            if (! self::triggered("{$m[1]} you control enters, you may {$m[2]}.", $found) || ! self::triggered("{$m[1]} an opponent controls enters, you may {$m[2]}.", $found) || count($found['triggered']) !== $before + 2) {
                return false;
            }
            $asked = $found['triggered'][$before + 1]['effects'][0];
            $found['triggered'][$before + 1]['effects'] = [['type' => 'unless', 'any' => 'opponent', 'chooser' => 'opponent', 'ways' => [['mana' => '', 'items' => [], 'text' => $m[2], 'done' => $asked['then']]], 'else' => [], 'text' => '']
                + array_diff_key($asked, ['type' => 1, 'mana' => 1, 'items' => 1, 'then' => 1, 'text' => 1])];
        } elseif (preg_match('/^(When enchanted creature dies), its controller chooses target creature one of their opponents controls\. Return CARDNAME from its owner\'s graveyard to the battlefield attached to that creature\.$/', $line, $m)) {
            foreach (['you' => 'an opponent controls', 'opp' => 'you control'] as $whose => $target) {
                if (! self::triggered("{$m[1]}, if it was under your control, return CARDNAME to the battlefield attached to target creature {$target}.", $found)) {
                    return false;
                }
                $last = array_key_last($found['triggered']);
                $found['triggered'][$last]['itIs'] = "{{$whose}}";
                $found['triggered'][$last]['effects'][0] += $whose === 'opp' ? ['chooser' => 'opponent'] : [];
            }
        } else {
            return false;
        }
        for ($i = $before; $i < count($found['triggered']); $i++) {
            $found['triggered'][$i]['text'] = $line;
        }
        $result = $found;

        return true;
    }

    /**
     * A triggered ability this engine knows the event of.
     *
     * @param string $line
     * @param array  $result
     * @param bool   $parts  Whether its event may be said in parts; see {@see EventText}.
     *
     * @return bool
     */
    private static function triggered(string $line, array &$result, bool $parts = true): bool
    {
        // `Whenever a land you control enters, you may return CARDNAME from your graveyard to the battlefield.`
        if (($there = self::worksThere($line, $result, 'triggered')) !== null) {
            return $there;
        }
        // `Whenever you cast a noncreature spell during an opponent's turn, …`: the same trigger, checked against whose turn it is.
        if (preg_match("/^(Whenever you cast an? (?!spell\b)[\w ]+? spell) during (your|an opponent's) turn, (.+)$/", $line, $m)) {
            $found = $result;
            if (! self::triggered("{$m[1]}, {$m[3]}", $found) || ($last = array_key_last($found['triggered'] ?? [])) === null || isset($found['triggered'][$last]['if'])
                || count($found['triggered']) !== count($result['triggered'] ?? []) + 1) {
                return false;
            }
            $found['triggered'][$last] = ['text' => $line, 'if' => $m[2] === 'your' ? 'your_turn' : 'opponent_turn'] + $found['triggered'][$last];
            $result = $found;

            return true;
        }
        if (self::dealtByAnother($line, $result)) {
            return true;
        }
        // `… return target creature card of an opponent's choice from your graveyard …`: only who chooses it differs; see Game::choosesTargets().
        if (substr_count($line, " of an opponent's choice") === 1 && preg_match("/\\btarget[^.,\"]* of an opponent's choice\\b/", $line)) {
            $found = $result;
            $before = count($result['triggered'] ?? []);
            if (! self::triggered(str_replace(" of an opponent's choice", '', $line), $found) || count($found['triggered'] ?? []) !== $before + 1) {
                return false;
            }
            $aimed = array_keys(array_filter($found['triggered'][$before]['effects'], fn (array $effect) => isset($effect['target'])));
            if (count($aimed) !== 1 || isset($found['triggered'][$before]['modes'])) {
                return false;
            }
            $found['triggered'][$before]['effects'][$aimed[0]]['chooser'] = 'opponent';
            $found['triggered'][$before]['text'] = $line;
            $result = $found;

            return true;
        }
        if (self::byWhoeverHasIt($line, $result)) {
            return true;
        }
        // `… deals 1 damage to the player or planeswalker it's attacking.`: whichever of them that is; see Battles::attackedInAll().
        if (str_contains($line, "the player or planeswalker it's attacking")) {
            [$found, $before, $hit] = [$result, count($result['triggered'] ?? []), 0];
            if (! self::triggered(str_replace("the player or planeswalker it's attacking", 'defending player', $line), $found)) {
                return false;
            }
            for ($i = $before; $i < count($found['triggered']); $i++) {
                array_walk_recursive($found['triggered'][$i]['effects'], function (mixed &$value, int|string $key) use (&$hit): void {
                    if ($key === 'each' && $value === 'opponent') {
                        [$value, $hit] = ['attacked', $hit + 1];
                    }
                });
                $found['triggered'][$i]['text'] = $line;
            }
            if ($hit !== 1) {
                return false;
            }
            $result = $found;

            return true;
        }
        foreach (self::FIXED as $fixed) {
            [$pattern, $events, $effects, $extra] = $fixed + [3 => []];
            if (preg_match($pattern, $line)) {
                self::addTriggers($result, $line, (array) $events, $effects, $extra);

                return true;
            }
        }
        // Valiant: `Whenever CARDNAME becomes the target of a spell or ability you control for the first time each turn, …`: see Game::trigger().
        // `Whenever …, draw a card. This ability triggers only once each turn.`: the same record.
        if (preg_match('/^(Whenever .+?) for the first time each turn, (.+)$/', $line, $once) || preg_match('/^((?:Whenever|At) [^.]+?), (.+\.) This ability triggers only (?:once( each turn)?|(twice) each turn)\.$/', $line, $once)) {
            $before = count($result['triggered'] ?? []);
            if (! self::triggered("{$once[1]}, {$once[2]}", $result)) {
                return false;
            }
            for ($i = $before; $i < count($result['triggered']); $i++) {
                $result['triggered'][$i] = ['text' => $line, 'oncePerTurn' => true] + (isset($once[4]) ? ['perTurn' => 2] : []) + (isset($once[3]) || str_contains($line, ' each turn') ? [] : ['onlyOnce' => true]) + $result['triggered'][$i];
            }

            return true;
        }
        // `Whenever …, you may draw a card. Do this only once each turn.`: they are not asked again once they did; see TextParser::countingItself().
        if (preg_match('/^(When(?:ever)? .+\.) Do this only once each turn\.$/', $line, $once)) {
            [$found, $before] = [$result, count($result['triggered'] ?? [])];
            if (! self::triggered($once[1], $found)) {
                return false;
            }
            for ($i = $before; $i < count($found['triggered']); $i++) {
                // `you may discard a card. If you do, draw a card`: asked like any other payment, so that it can be counted.
                $effects = array_map(fn (array $effect) => $effect !== ['type' => 'discard', 'amount' => 1, 'may' => true, 'draw' => 1] ? $effect : ['type' => 'optional_cost', 'text' => 'You may discard a card. If you do, draw a card', 'mana' => '',
                    'items' => [['do' => 'discard', 'n' => 1, 'text' => 'discard a card']], 'then' => [['type' => 'draw', 'amount' => 1]]], $found['triggered'][$i]['effects']);
                // `…, look at the top card of your library. You may cast that card without paying its mana cost.`: they look every time.
                if (count($effects) === 1 && $effects[0]['type'] === 'top' && $effects[0]['how'] === 'look' && ($effects[0]['acts'][0]['play']['lasts'] ?? null) === 'now' && count($effects[0]['acts']) === 1) {
                    $act = $effects[0]['acts'][0];
                    $effects[0]['acts'] = [['if' => 'NOT counts 1 times once @', 'play' => ['done' => [['type' => 'counted', 'deed' => 'once @']]] + $act['play']] + $act];
                    $found['triggered'][$i] = ['text' => $line, 'effects' => $effects] + $found['triggered'][$i];

                    continue;
                }
                $asks = array_keys(array_filter($effects, fn (array $effect) => (in_array($effect['type'], ['optional_cost', 'pay'], true) || $effect['type'] === 'may_play' && $effect['lasts'] === 'now') && ! isset($effect['ifCondition'])));
                if (count($asks) !== 1) {
                    return false;
                }
                // `…, you may cast that card. Do this only once each turn.`
                $then = $effects[$asks[0]]['type'] === 'may_play' ? 'done' : 'then';
                $effects[$asks[0]] = ['ifCondition' => 'NOT counts 1 times once @', $then => [['type' => 'counted', 'deed' => 'once @'], ...($effects[$asks[0]][$then] ?? [])]] + $effects[$asks[0]];
                $found['triggered'][$i] = ['text' => $line, 'effects' => $effects] + $found['triggered'][$i];
            }
            $result = $found;

            return true;
        }
        // `When CARDNAME dies, if it had a +1/+1 counter on it, …`: what it died with; see Game::trigger().
        if (preg_match('/^(When(?:ever)? [^,]+ dies), if it had (?:(no|an?|one or more|\w+ or more) )?(?:([+-]\d\/[+-]\d|[a-z]+) )?counters? on it, (.+)$/', $line, $had)
            && is_int($least = ['' => 1, 'no' => 0][$had[2]] ?? self::amount(explode(' ', $had[2])[0]))) {
            $found = $result;
            $before = count($found['triggered'] ?? []);
            if (self::triggered("{$had[1]}, {$had[4]}", $found) && array_filter($more = array_slice($found['triggered'], $before), fn (array $new) => ! preg_match('/^(?:dies|\w+_dies(?:_\w+)?)$/', $new['event'])) === []) {
                foreach (array_keys($more) as $i) {
                    $found['triggered'][$before + $i] = ['text' => $line, 'had' => [$had[3] === '' ? 'any' : $had[3], $least]] + $found['triggered'][$before + $i];
                }
                $result = $found;

                return true;
            }
        }
        // `Whenever CARDNAME deals combat damage to a player or planeswalker, …`: read as about a player, and `orTo` says what else.
        $orTo = self::alsoTo($line);
        $line = self::whatAttacks($line);
        foreach (self::REWORDINGS as $from => $to) {
            $line = (string) preg_replace($from, $to, $line);
        }
        $before = count($result['triggered'] ?? []);
        $read = self::triggeredWhole($line, $result) ?? self::triggeredByTable($line, $result) ?: ($parts && self::triggeredInParts($line, $result)) || self::happening($line, $result);
        for ($i = $before; $orTo !== [] && $i < count($result['triggered'] ?? []); $i++) {
            $result['triggered'][$i]['orTo'] = $orTo;
        }

        return $read;
    }

    /**
     * `Whenever one or more creatures attack you, those creatures get -1/-0`:
     * said of what is still attacking as that resolves.
     *
     * @param string $line
     *
     * @return string
     */
    private static function whatAttacks(string $line): string
    {
        return (string) preg_replace([
            '/^(Whenever one or more creatures )attack one of your opponents, /',
            '/^(Whenever one or more creatures attack )(you|an opponent)(, .*)\bthose creatures (?=gets?\b|gains?\b)/',
            '/^(Whenever one or more ((?:nontoken |[A-Z][a-z]+ )?creatures you control) attack, .*)\bthose creatures (?=gets?\b|gains?\b)/',
            '/^(Whenever one or more creatures attack, .*)\beach of those creatures\b/',
        ], ['$1attack an opponent, ', '$1$2$3creatures attacking $2 ', '$1attacking $2 ', '$1each attacking creature'], $line);
    }

    /**
     * What else than a player an event is about: `Whenever a creature attacks you or a planeswalker you control`.
     *
     * @param string $line
     *
     * @return string[]
     */
    private static function alsoTo(string $line): array
    {
        return preg_match('/^When(?:ever)? [^.]*? (?:(?:to|attack|attacks) (?:a player|an opponent)|attacks you|dealt to you)((?:,? (?:or )?(?:a )?(?:planeswalker|battle)(?: you control| that player controls)?\b)+)/', $line, $m)
            ? array_values(array_filter(['planeswalker', 'battle'], fn (string $kind) => str_contains($m[1], $kind))) : [];
    }

    /**
     * One trigger for each event, with the same effects.
     *
     * @param array    $result
     * @param string   $line
     * @param string[] $events
     * @param array[]  $effects
     * @param array    $extra
     */
    private static function addTriggers(array &$result, string $line, array $events, array $effects, array $extra = []): void
    {
        foreach ($events as $event) {
            $result['triggered'][] = ['text' => $line, 'event' => $event, 'effects' => $effects] + $extra;
        }
    }

    /**
     * Reads a line with the first row of {@see TRIGGERS} that fits it.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function triggeredByTable(string $line, array &$result): bool
    {
        foreach (self::TRIGGERS as $row) {
            [$pattern, $event, $options] = $row + [2 => []];
            if (! preg_match($pattern, $line, $m)) {
                continue;
            }
            if (is_string($event) && str_starts_with($event, 'read')) {
                if (($read = self::{$event}($line, $m, $result)) !== null) {
                    return $read;
                }

                continue;
            }
            $text = end($m);
            $event = is_array($event) ? $event[1][$m[$event[0]]] ?? null : self::filled($event, $m);
            $text = self::copyingThatOne($options['whole'][0] ?? $event ?? '', $text);
            if ($event === null || (isset($options['not']) && preg_match("/\\b(?:{$options['not']})\\b/", self::foundCards($text)))
                || (isset($options['on']) && ($options['on'] === 'creature') !== self::$creature)
                || (isset($options['number']) && ! is_int($m[$options['number']] = self::amount($m[$options['number']])))
                || (isset($options['subtype']) && ($m[$options['subtype']] = self::subtypeOf($m[$options['subtype']])) === null)) {
                continue;
            }
            $extra = self::triggerExtra($options['extra'] ?? [], $m);
            if (isset($options['whole'])) {
                $about = array_filter($options['whole'], fn (string $whole) => preg_match(self::ABOUT_ONE, $whole)) === [] ? $text : self::aboutEvent('creature_dies_other', $text);
                if (($effects = self::effects($about)) === null || self::asksFor($effects, 'sacrificed')) {
                    continue;
                }
                self::addTriggers($result, $line, $options['whole'], $effects, $extra);
                if (($options['itself'] ?? false) && self::$creature) {
                    self::addTriggers($result, $line, ['dies'], $effects, $extra);
                }

                return true;
            }
            if (isset($options['reword'])) {
                $text = (string) preg_replace($options['reword'][0], $options['reword'][1], $text);
            }
            if ($options['player'] ?? false) {
                // `At the beginning of each opponent's upkeep, if that player has no cards in hand, …`: with two players, the opponent.
                // `Whenever a land enters under an opponent's control, if that player had another land enter …`
                if (str_starts_with($text, 'if ') && (str_starts_with($event, 'opponent_') || ! str_starts_with($text, 'if that player '))
                    && ($found = self::describedIf((string) preg_replace('/^if that player /', 'if an opponent ', $text))) !== null) {
                    [$extra['if'], $text] = $found;
                }
                // `At the beginning of each player's upkeep, if that player has no cards in hand, …`: whoever's turn it is.
                if (str_starts_with($event, 'each_') && preg_match('/^if that player (has|controls) (.+)$/s', $text, $m)
                    && ($yours = self::describedIf('if you '.($m[1] === 'has' ? 'have' : 'control')." {$m[2]}")) !== null && ($theirs = self::describedIf("if an opponent {$m[1]} {$m[2]}")) !== null
                    && ! str_contains($yours[0].$theirs[0], ' OR ')) {
                    [$extra['if'], $text] = ["your_turn AND {$yours[0]} OR opponent_turn AND {$theirs[0]}", $theirs[1]];
                }
                // `Whenever an opponent draws a card, they lose 1 life.`
                $text = (string) preg_replace('/^they (lose|discard|mill|sacrifice)\b/', 'that player $1s', $text);
                if (str_contains($text, 'that player') && ! str_contains($text, 'target')) {
                    if (($effects = self::effects(str_replace('that player', 'target player', $text))) === null) {
                        return false;
                    }
                    $effects = self::aboutThatPlayer($effects, true)
                        ?? array_map(fn (array $effect) => ($effect['target'] ?? null) === 'player' ? ['thatPlayer' => true] + array_diff_key($effect, ['target' => true]) : $effect, $effects);
                    self::addTriggers($result, $line, [$event], $effects, $extra);

                    return true;
                }
            }

            return self::triggerBody($line, $event, $text, $extra, $result);
        }

        return false;
    }

    /** `create a token that's a copy of that creature`, `have CARDNAME become a copy of it`: what the event was about; see CopyText::copySource(). */
    private static function copyingThatOne(string $event, string $text): string
    {
        // `for as long as CARDNAME remains attached to it, that creature becomes a copy of …`
        $text = preg_match(self::ABOUT_ONE, $event) ? (string) preg_replace('/\bthat (?:creature|permanent|artifact|land)(?= becomes? a copy of )/i', 'THATONE', $text, 1) : $text;

        return preg_match(self::ABOUT_ONE, $event) && ! preg_match('/\btarget\b.*(?:a copy|copies) of (?:it|that) /', $text) ? (string) preg_replace('/\b(a copy|copies) of (?:it|that [a-z]+)(?=[., ]|$)/', '$1 of THATONE', $text, 1) : $text;
    }

    /** Puts the groups of a match where `$1`, `$2`, … stand. */
    private static function filled(string $words, array $m): string
    {
        return (string) preg_replace_callback('/\$(\d)/', fn (array $group) => (string) $m[(int) $group[1]], $words);
    }

    /**
     * What a trigger holds besides its event and effects; see {@see TRIGGERS}.
     *
     * @param array $extra
     * @param array $m
     *
     * @return array
     */
    private static function triggerExtra(array $extra, array $m): array
    {
        $held = [];
        foreach ($extra as $key => $value) {
            if (is_string($value) && preg_match('/^([?#]?)\$?(\d)(?:=(\w+))?$/', $value, $how) && $value !== $how[2]) {
                $group = $m[(int) $how[2]] ?? '';
                $value = match (true) {
                    isset($how[3]) => $group === $how[3],
                    $how[1] === '#' => $group,
                    $group === '' => null,
                    $how[1] === '?' => true,
                    default => $group,
                };
            } elseif (is_string($value)) {
                $value = self::filled($value, $m);
            }
            if ($value !== null) {
                $held[$key] = $value;
            }
        }

        return $held;
    }

    /**
     * Lines whose effects need reading in their own way, whatever the event.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool|null Null when it is none of them.
     */
    private static function triggeredWhole(string $line, array &$result): ?bool
    {
        // Haunt: `When CARDNAME enters or the creature it haunts dies, …` and `When the creature CARDNAME haunts dies, …`
        if (preg_match('/^When (CARDNAME enters or the creature it haunts dies|the creature CARDNAME haunts dies), (.+)\.$/', $line, $m) && ($effects = self::effects($m[2].'.')) !== null) {
            foreach (str_starts_with($m[1], 'CARDNAME enters') ? ['enters', 'haunted_dies'] : ['haunted_dies'] as $event) {
                $result['triggered'][] = ['text' => $line, 'event' => $event, 'effects' => $effects];
            }

            return true;
        }
        // `When CARDNAME enters or dies, surveil 1.`: the same ability on both events.
        if (preg_match('/^When(?:ever)? CARDNAME (enters|attacks|dies) or (attacks|dies)(?: the battlefield)?, (.+)\.$/', $line, $m) && $m[1] !== $m[2]
            && (($effects = self::effects($m[3].'.')) !== null || ! str_contains($m[3], 'target') && ($effects = self::effects(preg_replace('/\bit\b/', 'CARDNAME', $m[3]).'.')) !== null)) {
            foreach ([$m[1], $m[2]] as $event) {
                $result['triggered'][] = ['text' => $line, 'event' => self::OWN_EVENTS[$event], 'effects' => $effects];
            }

            return true;
        }
        // `Whenever CARDNAME enters or attacks, if you control an artifact, …`: as two abilities, whatever each may ask.
        if (preg_match('/^When(?:ever)? CARDNAME (enters|attacks|blocks) or (attacks|blocks|dies)(, if .+)$/', $line, $m) && $m[1] !== $m[2]) {
            $probe = $result;
            if (self::triggered("Whenever CARDNAME {$m[1]}{$m[3]}", $probe) && self::triggered("Whenever CARDNAME {$m[2]}{$m[3]}", $probe) && count($probe['triggered']) === count($result['triggered']) + 2) {
                for ($i = count($result['triggered']); $i < count($probe['triggered']); $i++) {
                    $probe['triggered'][$i]['text'] = $line;
                }
                $result = $probe;

                return true;
            }
        }
        // `Whenever CARDNAME deals damage, you gain that much life.`; see Game::dealDamage().
        if (preg_match('/^Whenever CARDNAME deals damage, (.+)\.$/', $line, $m) && substr_count($m[1], 'that much') === 1
            && ($effects = self::sentenceEffects((string) preg_replace('/\bthat much (damage|life)\b/', '1 $1', $m[1]))) !== null
            && count($effects) === 1 && ($effects[0]['amount'] ?? null) === 1 && ! isset($effects[0]['per']) && ! isset($effects[0]['target'])) {
            $result['triggered'][] = ['text' => $line, 'event' => 'deals_damage', 'effects' => [['amount' => 'that_much'] + $effects[0]]];

            return true;
        }
        // Boros Reckoner: `Whenever CARDNAME is dealt damage, it deals that much damage to any target.`; see Game::dealDamage().
        if (preg_match('/^Whenever CARDNAME is dealt damage, (.+)\.$/', $line, $m) && substr_count($m[1], 'that much') === 1
            && ($effects = self::sentenceEffects((string) preg_replace(['/^it deals that much damage\b/', '/\bthat much (damage|life)\b/'], ['CARDNAME deals 1 damage', '1 $1'], $m[1]))) !== null
            && count($effects) === 1 && ($effects[0]['amount'] ?? null) === 1 && ! isset($effects[0]['per'])) {
            $result['triggered'][] = ['text' => $line, 'event' => 'dealt_damage', 'effects' => [['amount' => 'that_much'] + $effects[0]]];

            return true;
        }
        // Enrage: `Whenever CARDNAME is dealt damage, create a Treasure token.`; see Game::dealDamage().
        if (preg_match('/^Whenever CARDNAME is dealt damage, (.+)\.$/', $line, $m) && ! str_contains($m[1], 'that much')
            // `… put a +1/+1 counter on it.`: "it" is CARDNAME.
            && ($effects = self::sentenceEffects((string) preg_replace(['/^it deals\b/', '/\b(counters?) on it$/'], ['CARDNAME deals', '$1 on CARDNAME'], $m[1]))) !== null) {
            $result['triggered'][] = ['text' => $line, 'event' => 'dealt_damage', 'effects' => $effects];

            return true;
        }
        // Hornet Nest: `Whenever CARDNAME is dealt damage, create that many …`
        if (preg_match('/^Whenever CARDNAME is dealt damage, (.+)\.$/', $line, $m) && str_contains($m[1], 'that ')
            && ($effects = self::effects(self::aboutEvent('dealt_damage', (string) preg_replace('/\bon it$/', 'on CARDNAME', $m[1])))) !== null) {
            $result['triggered'][] = ['text' => $line, 'event' => 'dealt_damage', 'effects' => $effects];

            return true;
        }
        // `Whenever CARDNAME deals combat damage to a creature, you gain that much life.`: the damage it dealt; see Game::combatDamage().
        if (preg_match('/^Whenever CARDNAME deals combat damage to a creature, (.+)\.$/', $line, $m) && substr_count($m[1], 'that much') === 1
            && ($effects = self::sentenceEffects((string) preg_replace('/\bthat much (damage|life)\b/', '1 $1', $m[1]))) !== null
            && count($effects) === 1 && ($effects[0]['amount'] ?? null) === 1 && ! isset($effects[0]['per']) && ! isset($effects[0]['target'])) {
            $result['triggered'][] = ['text' => $line, 'event' => 'combat_damage_creature', 'effects' => [['amount' => 'that_much'] + $effects[0]]];

            return true;
        }
        // `Whenever CARDNAME deals combat damage to a creature, destroy that creature.`: that creature, not targeted; see Game::combatDamage().
        if (preg_match('/^Whenever CARDNAME deals (combat )?damage to a creature, (.+)\.$/', $line, $m)
            && ($effects = self::sentenceEffects((string) preg_replace('/\bthat creature\b/', 'target creature', $m[2]))) !== null
            && count(array_filter($effects, fn (array $effect) => isset($effect['target']))) === (str_contains($m[2], 'that creature') ? 1 : 0)
            && array_filter($effects, fn (array $effect) => isset($effect['target']) && $effect['target'] !== 'creature') === []) {
            $result['triggered'][] = ['text' => $line, 'event' => $m[1] === '' ? 'damages_creature' : 'combat_damage_creature', 'effects' => $effects];

            return true;
        }
        // Court Hussar: `When CARDNAME enters, sacrifice it unless {W} was spent to cast it.`; see GameObject::$spent.
        if (preg_match('/^When CARDNAME enters(?: the battlefield)?, sacrifice it unless \{([WUBRG])\} was spent to cast it\.$/', $line, $m)) {
            $result['triggered'][] = ['text' => $line, 'event' => 'enters', 'effects' => [['type' => 'sacrifice_unless_spent', 'color' => $m[1], 'self' => true]]];

            return true;
        }
        // Cockatrice-style: `Whenever CARDNAME blocks or becomes blocked by a creature, destroy that creature at end of combat.`; see Game::$destroyAtEndOfCombat.
        if (preg_match('/^Whenever CARDNAME (blocks|becomes blocked by|blocks or becomes blocked by) a(?: non-?(\w+))? creature, destroy that creature at end of combat\.$/', $line, $m)
            && (($m[2] ?? '') === '' || in_array(strtolower($m[2]), ['wall'], true))) {
            $event = ['blocks' => 'blocks_creature', 'becomes blocked by' => 'blocked_by_creature'][$m[1]] ?? 'block_pair';
            $result['triggered'][] = ['text' => $line, 'event' => $event, 'effects' => [['type' => 'destroy_end_combat', 'each' => 'that'] + (($m[2] ?? '') === '' ? [] : ['notSubtype' => 'Wall'])]];

            return true;
        }
        // Ornery Goblin: `Whenever CARDNAME blocks or becomes blocked by a creature, CARDNAME deals 1 damage to that creature.`; see Game::declareBlockers().
        if (preg_match('/^Whenever CARDNAME (blocks|becomes blocked by|blocks or becomes blocked by) a creature, CARDNAME deals (\w+) damage to that creature\.$/', $line, $m) && is_int($n = self::amount($m[2]))) {
            $event = ['blocks' => 'blocks_creature', 'becomes blocked by' => 'blocked_by_creature'][$m[1]] ?? 'block_pair';
            $result['triggered'][] = ['text' => $line, 'event' => $event, 'effects' => [['type' => 'damage', 'amount' => $n, 'each' => 'that']]];

            return true;
        }
        // Skystinger: `Whenever CARDNAME blocks a creature with flying, CARDNAME gets +5/+0 until end of turn.`
        if (preg_match('/^Whenever CARDNAME blocks a creature with flying, (.+)\.$/', $line, $m) && ($effects = self::effects($m[1].'.')) !== null) {
            $result['triggered'][] = ['text' => $line, 'event' => 'blocks_flyer', 'effects' => $effects];

            return true;
        }
        // Fiend Hunter: `When CARDNAME leaves the battlefield, return the exiled card to the battlefield under its owner's control.`
        // makes its enters exile last until it leaves, as `exile … until CARDNAME leaves the battlefield` does.
        // Or, with `return the exiled card to its owner's hand.`, back to its owner's hand.
        if (preg_match("/^When CARDNAME leaves the battlefield, return the exiled (?:card|creature|permanent) to (the battlefield under its owner's control|its owner's hand)\\.$/", $line, $back)) {
            foreach ($result['triggered'] as $i => $ability) {
                $last = count($ability['effects']) - 1;
                $exile = $ability['effects'][$last] ?? null;
                // `You may exile …`: what follows the choice.
                $chosen = ($exile['type'] ?? null) === 'optional_cost' && count($exile['then']) === 1;
                $exile = $chosen ? $exile['then'][0] : $exile;
                if ($ability['event'] === 'enters' && $exile !== null && $exile['type'] === 'exile' && isset($exile['target']) && ! isset($exile['until'])) {
                    $exile['until'] = $back[1] === "its owner's hand" ? 'hand' : true;
                    if ($chosen) {
                        $result['triggered'][$i]['effects'][$last]['then'] = [$exile];
                    } else {
                        $result['triggered'][$i]['effects'][$last] = $exile;
                    }

                    return true;
                }
            }

            return false;
        }

        return null;
    }

    /** `Whenever CARDNAME blocks or becomes blocked, …`: once for each of the two events. */
    private static function readTwoCombatEvents(string $line, array $m, array &$result): ?bool
    {
        $effects = self::effects($m[2]) ?? (str_contains($m[2], 'target') ? null : self::effects(preg_replace('/\bit\b/', 'CARDNAME', $m[2])));
        if ($effects === null) {
            return null;
        }
        self::addTriggers($result, $line, $m[1] === 'attacks or blocks' ? ['attacks', 'blocks'] : ['blocks', 'blocked'], $effects);

        return true;
    }

    /** `At the beginning of the upkeep of enchanted creature's controller, …`: "that player" controls it, and "it" is that creature. */
    private static function readHostStep(string $line, array $m, array &$result): ?bool
    {
        $event = preg_match('/^At the beginning of the (\w+)/', $line, $step) ? "attached_{$step[1]}" : '';
        $text = $m[1];
        // `that player sacrifices that creature`: whoever controls it does.
        $does = (string) preg_replace('/^that player sacrifices (?:it|that \w+)(?=\.| unless )/', 'HOST GOES', $text);
        $sacrificed = ['type' => 'sacrifice', 'entering' => true];
        if ($does === 'HOST GOES.') {
            self::addTriggers($result, $line, [$event], [$sacrificed]);

            return true;
        }
        if (! str_contains($does, 'that player')) {
            return str_contains($does, 'HOST GOES unless they pay') && ($effects = self::effects(str_replace('HOST GOES', 'Target player loses 1 life', $does))) !== null && count($effects) === 1 && $effects[0]['type'] === 'unless'
                ? self::addHostTrigger($line, $event, [['text' => ucfirst(substr($text, 0, -1)), 'else' => [$sacrificed]] + (isset($effects[0]['xIs']) ? ['xIs' => str_replace('self mv', 'that mv', $effects[0]['xIs'])] : []) + $effects[0]], $result)
                : ! str_contains($does, 'HOST GOES') && self::triggerBody($line, $event, $text, [], $result);
        }
        $effects = str_contains($text, 'target') || preg_match('/\b(?:it|that (?!player\b)\w+)\b/', $text) ? null : self::effects(str_replace('that player', 'target player', $text));

        return $effects !== null && self::addHostTrigger($line, $event, $effects, $result);
    }

    /** What is said of target player is done to the controller of what CARDNAME is attached to. */
    private static function addHostTrigger(string $line, string $event, array $effects, array &$result): bool
    {
        if (($effects = self::aboutThatPlayer($effects, true)) === null) {
            return false;
        }
        self::addTriggers($result, $line, [$event], self::aboutThatOne($effects));

        return true;
    }

    /** A curse: "that player" is the enchanted player. */
    private static function readCurse(string $line, array $m, array &$result): ?bool
    {
        if (! in_array($result['aura']['enchant'] ?? null, ['player', 'opponent'], true)) {
            return null;
        }
        $effects = self::effects(str_replace(['that player or a planeswalker that player controls', 'that player'], 'target player', $m[1]));
        if ($effects === null || array_filter($effects, fn (array $effect) => ($effect['target'] ?? 'player') !== 'player') !== []) {
            return false;
        }
        $event = match (true) {
            str_contains($line, 'postcombat main phase') => 'enchanted_postcombat',
            str_contains($line, 'first upkeep') => 'enchanted_first_upkeep',
            default => 'enchanted_upkeep',
        };
        self::addTriggers($result, $line, [$event], array_map(fn (array $effect) => isset($effect['target']) ? ['toEnchanted' => true] + array_diff_key($effect, ['target' => true]) : $effect, $effects));

        return true;
    }

    /** `Whenever a Human you control attacks, …`: "it" is that creature; see Game::declareAttackers(), Game::declareBlockers() and Game::combatDamage(). */
    private static function readCreatureInCombat(string $line, array $m, array &$result): ?bool
    {
        $plain = (string) preg_replace('/^(Whenever (?:a|another) creature you control) with power (\w+) or greater (attacks|blocks)/', '$1 $3', $line);
        if (! preg_match('/^Whenever (a|an|another) (creature|[A-Z][a-z]+) you control(?: with (flying|trample|deathtouch|lifelink|menace|reach|haste|vigilance|first strike|defender))? (attacks alone|attacks|blocks|becomes blocked|deals combat damage to a player), (.+)$/', $plain, $m)
            || ($m[1] === 'an') !== (bool) preg_match('/^[AEIOU]/', $m[2])) {
            return null;
        }
        $another = $m[1] === 'another';
        $event = ['attacks' => 'creature_attacks', 'attacks alone' => 'creature_attacks_alone', 'blocks' => 'creature_blocks', 'becomes blocked' => 'creature_becomes_blocked', 'deals combat damage to a player' => 'creature_combat_damage'][$m[4]]
            .($another && in_array($m[4], ['attacks', 'deals combat damage to a player'], true) ? '_other' : '');
        $extra = ($another && in_array($m[4], ['blocks', 'becomes blocked'], true) || $m[3] !== '' ? ['objectKind' => $m[3] !== '' ? "creature with {$m[3]}" : 'creature', 'other' => $another] : [])
            + ($m[2] !== 'creature' ? ['subtype' => $m[2], 'other' => $another] : []);
        // `Whenever a creature you control with power 4 or greater attacks, …`: that creature's power; see Game::trigger().
        if ($plain !== $line && preg_match('/ with power (\w+) or greater /', $line, $strong) && is_int($power = self::amount($strong[1]))) {
            $extra['minPower'] = $power;
        }

        return self::triggerBody($line, $event, $m[5], $extra, $result);
    }

    /** `Whenever a creature you control with power 4 or greater enters, draw a card.`; see Game::trigger(). */
    private static function readStrongCreatureEnters(string $line, array $m, array &$result): ?bool
    {
        preg_match('/^Whenever (another|a) creature (you control )?with power (\w+) or greater enters(?: the battlefield)?( under your control)?, (.+)$/', $line, $m);
        if (($m[2] === '' && $m[4] === '') || ! is_int($power = self::amount($m[3]))) {
            return null;
        }
        if ($m[1] === 'another' || ! self::$creature) {
            return self::triggerBody($line, 'creature_enters_other', $m[5], ['minPower' => $power], $result);
        }
        // Itself too, when it enters with that much power.
        if (($effects = self::effects($m[5])) === null || preg_match('/\b(it|its)\b/', $m[5])) {
            return false;
        }
        self::addTriggers($result, $line, ['enters', 'creature_enters_other'], $effects, ['minPower' => $power]);

        return true;
    }

    /** Any player's creature (Soul Warden), or only an opponent's; see Game::putOntoBattlefield(). */
    private static function readAnyCreatureEnters(string $line, array $m, array &$result): ?bool
    {
        if (preg_match("/\\b(it|its|that creature(?:'s)?|that player)\\b/", $m[1]) || ($effects = self::effects($m[1])) === null) {
            return null;
        }
        preg_match('/^Whenever (another|a) (nontoken )?creature ([^,]+), /', $line, $words);
        $extra = $words[2] === '' ? [] : ['nontoken' => true];
        if (str_contains($words[3], 'opponent')) {
            self::addTriggers($result, $line, ['opponent_creature_enters'], $effects, $extra);

            return true;
        }
        if ($words[1] === 'a' && self::$creature) {
            self::addTriggers($result, $line, ['enters'], $effects);
        }
        self::addTriggers($result, $line, ['any_creature_enters'], $effects, $extra);

        return true;
    }

    /** The permanent that entered is the context, itself included unless "another"; see Game::putOntoBattlefield(). */
    private static function readPermanentEnters(string $line, array $m, array &$result): ?bool
    {
        // `Whenever another creature you control with flying enters, …`: as `… creature with flying you control enters …`.
        $plain = (string) preg_replace('/^(Whenever (?:a|another) creature) you control (with [a-z ]+?) enters/', '$1 $2 you control enters', $line);
        if (! preg_match("/^Whenever (an?|another) (nontoken creature|nontoken permanent|nontoken artifact|noncreature permanent|creature token|artifact creature|creature with (?:flying|trample|deathtouch|lifelink|menace|reach|haste|vigilance|first strike|defender)|permanent|artifact|enchantment|land|token|[A-Z][a-z]+) (you control enters|an opponent controls enters|enters)(?: the battlefield)?( under your control| under an opponent's control)?, (.+)$/", $plain, $m)
            || preg_match('/\b(?:controller|that player)\b/', $m[5])) {
            return null;
        }
        $whose = $m[3].$m[4];
        $whose = str_contains($whose, 'opponent') ? 'opponent' : (str_contains($whose, 'you') ? 'yours' : 'any');

        return self::triggerBody($line, "permanent_enters_{$whose}", $m[5], ['objectKind' => $m[2], 'other' => $m[1] === 'another'], $result);
    }

    /** `Whenever a Goblin you control dies, …`: another one, and itself when it is one (a nontoken card). */
    private static function readSubtypeDies(string $line, array $m, array &$result): ?bool
    {
        preg_match('/^Whenever (an?|another) (nontoken )?([A-Z][a-z]+) /', $line, $words);
        $about = (string) preg_replace('/THATONE, except .*/', '', self::copyingThatOne('creature_dies_other', $m[1]));
        $nontoken = $words[2] !== '' ? ['nontoken' => true] : [];
        if (preg_match('/\b(it|its|that creature)\b/', $about) || ! self::triggerBody($line, 'creature_dies_other', $m[1], ['subtype' => $words[3], 'other' => $words[1] === 'another'] + $nontoken, $result)) {
            return null;
        }
        if ($words[1] !== 'another' && self::$creature && in_array($words[3], self::$subtypes, true)) {
            $result['triggered'][] = ['event' => 'dies'] + array_diff_key($result['triggered'][array_key_last($result['triggered'])], ['subtype' => 0, 'other' => 0]);
        }

        return true;
    }

    /** Ruric Thar: `… CARDNAME deals 6 damage to that player.`: the caster, whoever it is; see Game::trigger(). */
    private static function readAnyCaster(string $line, array $m, array &$result): ?bool
    {
        $effects = self::effects(str_replace('that player', 'target player', preg_replace('/\bCARDNAME deal(?= )/', 'CARDNAME deals', self::aboutEvent('any_cast', $m[1]))));
        if ($effects === null || count($effects) !== 1 || ($effects[0]['target'] ?? null) !== 'player') {
            return null;
        }
        $effects = [['thatPlayer' => true] + array_diff_key($effects[0], ['target' => true])];
        preg_match('/^Whenever a player casts an? (?|(?:(.+) )?spell|spell (of the chosen .+?)), /', $line, $spell);
        self::addTriggers($result, $line, [($spell[1] ?? '') === '' ? 'any_cast' : 'any_cast_kind'], $effects, ($spell[1] ?? '') === '' ? [] : ['objectKind' => $spell[1]]);

        return true;
    }

    /** `Whenever you cast an Aura, Equipment, or Vehicle spell, …`: any of those subtypes. */
    private static function readCastOfSubtypes(string $line, array $m, array &$result): ?bool
    {
        preg_match('/^Whenever (you cast|an opponent casts) an? (.+?) spell, /', $line, $words);
        $types = array_map(self::subtypeOf(...), preg_split('/,? or |, /', $words[2]));

        return in_array(null, $types, true) ? null : self::triggerBody($line, self::CASTER_KIND[$words[1]], $m[1], ['objectKind' => 'any:'.implode('|', $types)], $result);
    }

    /**
     * Effects read with CARDNAME for the object a trigger is about: they are
     * about that object, also once its controller chooses to.
     *
     * @param array[] $effects
     *
     * @return array[]
     */
    private static function aboutThatOne(array $effects): array
    {
        // `When you do, put X +1/+1 counters on that creature`: with nothing to target it is done at once, as only this ability knows which one that is.
        $effects = array_merge([], ...array_map(fn (array $effect) => $effect['type'] === 'reflexive' && array_diff_key($effect, ['type' => 1, 'text' => 1, 'effects' => 1]) === [] && ! str_contains((string) json_encode($effect), '"target":') ? $effect['effects'] : [$effect], array_values($effects)));

        return array_map(fn (array $effect) => match (true) {
            $effect['type'] === 'optional_cost' => ['text' => str_replace('THATONE', 'it', str_contains($effect['text'], 'THATONE') ? $effect['text'] : str_replace('CARDNAME', 'it', $effect['text'])), 'then' => self::aboutThatOne($effect['then'])] + $effect,
            $effect['type'] === 'unless' => ['text' => str_replace('CARDNAME', 'it', $effect['text']), 'else' => self::aboutThatOne($effect['else'])] + $effect,
            // Another one is turned by an effect, not by the ability that turns CARDNAME up at any time.
            $effect['type'] === 'face_up' => ['entering' => true, 'type' => 'turn_face', 'up' => true] + array_diff_key($effect, ['self' => true]),
            $effect['self'] ?? false => ['entering' => true] + array_diff_key($effect, ['self' => true]),
            default => $effect,
        }, $effects);
    }

    /**
     * `Whenever CARDNAME deals combat damage to a player, that player exiles the top card
     * of their library.`: with two players, that is the opponent.
     *
     * @param string  $event
     * @param string  $line
     * @param array[] $effects
     *
     * @return array[]
     */
    private static function whosePlayer(string $event, string $line, array $effects): array
    {
        if (! preg_match('/^(?:attached_)?combat_damage$|^opponent_|^(?!any_)\w*cast/', $event) && ! str_contains($line, " during each opponent's turn, ")) {
            return $effects;
        }
        foreach ($effects as $i => $effect) {
            if (isset($effect['target'])) {
                break;
            }
            if ($effect['type'] === 'top' && ($effect['sameTarget'] ?? false)) {
                $whose = isset($effect['who']) ? 'who' : 'whose';
                $effects[$i] = [$whose => 'opponent'] + array_diff_key($effect, ['sameTarget' => true]);
            }
        }

        return $effects;
    }

    /**
     * Sentences of which each is about CARDNAME or about the one an event is
     * about, but none about both.
     *
     * @param string $text
     *
     * @return array[]|null
     */
    private static function eachAboutOne(string $text): ?array
    {
        if (! str_contains($text, 'CARDNAME') || ! preg_match('/\bthat creature\b/', $text) || str_contains($text, 'target') || str_contains($text, '"')) {
            return null;
        }
        $effects = [];
        // `If CARDNAME has five or more quest counters on it, instead …`: read with what it is done instead of.
        $sentences = [];
        foreach (self::sentences($text) as $sentence) {
            preg_match('/^If [^,]+, (?:.* )?instead\b/', $sentence) && $sentences !== [] ? $sentences[] = array_pop($sentences).". {$sentence}" : $sentences[] = $sentence;
        }
        foreach ($sentences as $sentence) {
            // Which one `it` is would be a guess.
            $that = str_contains($sentence, 'that creature');
            if ($that && str_contains((string) preg_replace('/(?<=^|\. )If CARDNAME [^,]+, /', '', $sentence), 'CARDNAME') || preg_match('/\b(?:it|its|they|them)\b|^If you do/i', (string) preg_replace('/(?<=^|\. )(If|if) [^,]+, | if [^,]+$/', '', $sentence))
                || ($found = self::effects(str_replace('that creature', 'CARDNAME', $sentence).'.')) === null) {
                return null;
            }
            array_push($effects, ...($that ? self::aboutThatOne($found) : $found));
        }

        return $effects;
    }

    /**
     * What a triggered ability does, once its event is known: its intervening
     * "if", what it may pay, and its effects.
     *
     * @param string $line
     * @param string $event
     * @param string $text   The line after the event.
     * @param array  $extra  What else the trigger holds.
     * @param array  $result
     *
     * @return bool
     */
    private static function triggerBody(string $line, string $event, string $text, array $extra, array &$result): bool
    {
        // `Whenever you cast your second spell each turn, copy it.`: the spell just cast.
        $text = self::aboutStack($event, $text);
        // `When enchanted creature dies, return that card to the battlefield under your control, then return CARDNAME …`: two cards, each read on its own.
        if ($event === 'one:died' && ($extra['is'] ?? null) === 'attached' && preg_match('/^(return that card [^."]+), then (return CARDNAME to the battlefield [^."]+)\.$/', $text, $both)) {
            [$one, $two] = [['triggered' => []] + $result, ['triggered' => []] + $result];
            if (! self::triggerBody($line, $event, "{$both[1]}.", $extra, $one) || ! self::triggerBody($line, $event, "{$both[2]}.", $extra, $two) || isset($one['triggered'][1]) || isset($two['triggered'][1])) {
                return false;
            }
            $result['triggered'][] = ['effects' => [...$one['triggered'][0]['effects'], ...$two['triggered'][0]['effects']]] + $one['triggered'][0];

            return true;
        }
        if ($event === 'enters' && preg_match("/^if tribute wasn't paid, (.+)$/", $text, $match) && preg_grep('/^tribute \d+$/', $result['keywords']) !== []) {
            $text = $match[1];
        }
        // `… return that card to the battlefield and attach CARDNAME to it.`
        if (preg_match('/^(.*\breturn (?:that card|it) to the battlefield(?: under your control)?)(?: and a|\. A)ttach CARDNAME to (?:it|that creature)\.?$/s', $text, $m)) {
            $alone = ['triggered' => []] + $result;
            if (! self::triggerBody($line, $event, "{$m[1]}.", $extra, $alone) || count($alone['triggered']) !== 1) {
                return false;
            }
            $attached = ['type' => 'each_done', 'did' => 'those', 'effects' => [['type' => 'attach', 'sameTarget' => true]]];
            if (in_array($alone['triggered'][0]['effects'][0]['type'], ['pay', 'optional_cost'], true)) {
                $alone['triggered'][0]['effects'][0]['then'][] = $attached;
            } else {
                $alone['triggered'][0]['effects'][] = $attached;
            }
            $result['triggered'][] = $alone['triggered'][0];

            return true;
        }
        // `Whenever CARDNAME attacks, attach up to one target Equipment to it.`
        if (preg_match('/^(?:[^—]+ — )?When(?:ever)? CARDNAME\b/u', $line)) {
            $text = (string) preg_replace('/^(attach (?:up to one )?target [^.]+ to )it(?=\.)/', '$1CARDNAME', $text);
        }
        // `if there are three or more cards in your graveyard`: the same as `if you have …`.
        $text = (string) preg_replace('/^if there are (\w+) or more cards in your graveyard, /', 'if you have $1 or more cards in your graveyard, ', $text);
        // `When CARDNAME enters, if {R} was spent to cast it, …`: how CARDNAME itself was cast.
        if ($event === 'enters' || $event === 'cast_self') {
            $text = (string) preg_replace(['/^if (.+?) spent to cast it, /', '/^if you cast it from your hand and /'], ['if $1 spent to cast CARDNAME, ', 'if you cast CARDNAME from your hand and '], $text);
        }
        // `Whenever CARDNAME attacks, if its toughness is 3 or less, …`
        if (preg_match('/^(?:[^—]+ — )?When(?:ever)? CARDNAME (?!dies)/u', $line)) {
            $text = (string) preg_replace('/^if its (power|toughness) is /', "if CARDNAME's $1 is ", $text);
        }
        // `When CARDNAME dies, if it isn't a token, …`; `Whenever CARDNAME attacks, it becomes a copy of …`
        if (preg_match('/^(?:[^—]+ — )?When(?:ever)? CARDNAME\b/u', $line)) {
            $text = (string) preg_replace(["/^if it(?: isn't|'s not) a token, /", '/^it becomes a copy of /', '/ gains control of it(?=\.|$)/', '/\b(target creature[^.,]*? blocks?) it (?=this (?:turn|combat) if able)/'], ["if CARDNAME isn't a token, ", 'CARDNAME becomes a copy of ', ' gains control of CARDNAME', '$1 CARDNAME '], $text);
        }
        // `When CARDNAME dies, exile it and …`: the card it is now.
        if (preg_match('/^(?:[^—]+ — )?When CARDNAME (?:dies|is put into a graveyard)/u', $line)) {
            $text = (string) preg_replace('/^(you may )?exile it(?=\.|,? and )/', '$1exile CARDNAME', $text);
        }
        // An intervening "if" clause (rule 603.4), checked as it triggers; see Game::conditionMet().
        $if = null;
        if (str_starts_with($text, 'if ') && self::effects($text) === null) {
            [$text, $itIs] = self::ifItIs($line, $event, $text, $extra);
            $extra += $itIs === null ? [] : ['itIs' => $itIs];
        }
        if (self::effects($text) === null && ($found = self::interveningIf($text)) !== null) {
            if ($found[0] === false) {
                return false;
            }
            // `Whenever a Forest you control enters, if you control at least five other Forests, …`: other than the one that entered, not than CARDNAME.
            if (preg_match('/\bcontrols_others?\b| other \d/', $found[0]) && preg_match('/^(?:Landfall — )?When(?:ever)? (?:an?|another|one) /u', $line)) {
                return false;
            }
            // `if CARDNAME isn't a creature, put a charge counter on it`, `if enchanted creature is untapped, tap it`: "it" is the one just named.
            if (preg_match('/^if (CARDNAME(?! enter)|(?:enchanted|equipped) (?:creature|permanent|land|artifact))\b/', $text, $named) && ! str_contains($text, 'target')) {
                $found[1] = self::foundCards($found[1]);
                $found[1] = (string) preg_replace('/\b(?:it|that (?:creature|permanent|land|artifact))\b/', $named[1], $found[1]);
                // `… put a velocity counter on it. Then if it has two or more velocity counters on it, …`
                $found[1] = (string) preg_replace("/(\bif {$named[1]} has [^,.]* counters on ){$named[1]}(?=,)/", '$1it', $found[1]);
            }
            [$if, $text] = $found;
        } elseif (self::effects($text) === null && preg_match("/^if (it's night|it's day|you cast it|you cast it from your hand), (.+)$/", $text, $match)
            && ($event === 'enters' || ! str_starts_with($match[1], 'you'))) {
            // Day and night (rule 726): `When CARDNAME enters, if it's night, draw a card.`; and `When CARDNAME enters, if you cast it, …`.
            $if = ['you cast it' => 'cast_it', 'you cast it from your hand' => 'cast_hand'][$match[1]] ?? substr($match[1], 5);
            $text = $match[2];
        }
        // `Whenever CARDNAME deals combat damage to a player, that player mills that many cards.`: the damage it dealt; see Game::combatDamage().
        $combat = in_array($event, ['combat_damage', 'attached_combat_damage', 'creature_combat_damage', 'creature_combat_damage_other'], true) && preg_match_all('/\bthat (?:many|much)\b/', $text) === 1;
        $once = $combat ? self::effects((string) preg_replace('/\bthat (?:many|much)\b/', '1', $text)) : null;
        $dealt = $once !== null && count($once) === 1 && ($once[0]['amount'] ?? null) === 1 && ! isset($once[0]['per']);
        if ($dealt) {
            $text = (string) preg_replace('/\bthat (?:many|much)\b/', '1', $text);
        }
        $text = self::aboutEvent($event, $text);
        // `Whenever CARDNAME attacks, you may remove an oil counter from it. …`: from CARDNAME; see CostText.
        if (preg_match('/^(?:[^—]+ — )?When(?:ever)? CARDNAME /u', $line)) {
            $text = (string) preg_replace('/^(you may (?:remove [^.]+ from|tap)) (?:it|him|her)(?=(?: and [^.]+)?\.)/', '$1 CARDNAME', $text);
        }
        // `Whenever CARDNAME deals combat damage to a player, destroy target artifact that player controls.`: with two players, the opponent's.
        if (in_array($event, ['combat_damage', 'attached_combat_damage'], true) && self::effects($text) === null && preg_match('/\btarget [a-z ,]+ that player controls\b/', $text)) {
            $text = (string) preg_replace('/\b(target [a-z ,]+) that player controls\b/', '$1 an opponent controls', $text);
        }
        // `… search that player's library for an artifact card and exile it.`: the opponent, too.
        if (in_array($event, ['combat_damage', 'attached_combat_damage'], true) && str_contains($text, "search that player's library")) {
            $text = str_replace("search that player's library", "search an opponent's library", $text);
        }
        // `Whenever CARDNAME deals combat damage to a player, that player discards a card.`: the opponent, untargeted.
        if (in_array($event, ['combat_damage', 'attached_combat_damage', 'opponent_cast', 'opponent_cast_kind', 'opponent_first_spell', 'opponent_second_spell'], true) && self::effects($text) === null && preg_match('/^that player (discards|loses|mills|sacrifices|reveals) /', $text)) {
            $text = 'each opponent '.substr($text, strlen('that player '));
        }
        // `Whenever an opponent casts a noncreature spell, CARDNAME deals 1 damage to that player.`: two players, so the opponent.
        if (in_array($event, ['opponent_cast', 'opponent_cast_kind', 'opponent_first_spell', 'opponent_second_spell'], true) && preg_match('/^CARDNAME deals (\w+) damage to that player\.?$/', $text, $match)) {
            $text = "CARDNAME deals {$match[1]} damage to each opponent";
        }
        // `Whenever CARDNAME attacks, defending player loses 1 life.`: with two players, the opponent.
        if (in_array($event, ['attacks', 'attacks_alone', 'creature_attacks', 'creature_attacks_other', 'creature_attacks_alone', 'blocked', 'blocked_by_creature', 'creature_becomes_blocked', 'one:unblocked'], true) && self::effects($text) === null && preg_match('/^defending player (discards|loses|mills|sacrifices) /', $text)) {
            $text = 'each opponent '.substr($text, strlen('defending player '));
        }
        // `Whenever CARDNAME attacks, it deals 1 damage to defending player.`
        if ((in_array($event, ['attacks', 'creature_attacks', 'creature_attacks_other', 'blocked', 'becomes_blocked'], true) || $event === 'attached_attacks' && str_contains($line, 'equipped creature attacks')) && self::effects($text) === null) {
            $text = (string) preg_replace(['/^(?:CARDNAME|it) deals (\w+) damage to defending player\b/', '/\b(deals (?:\w+ damage|damage equal to [^.]+?)) to defending player\b/'], ['CARDNAME deals $1 damage to each opponent', '$1 to each opponent'], $text);
        }
        $kicked = false;
        if (in_array($event, ['enters', 'cast_self'], true) && ($result['kicker'] !== null && preg_match('/^if (?:it|CARDNAME) was kicked, (.+)$/', $text, $match)
            || in_array('bargain', $result['keywords'], true) && preg_match('/^if it was bargained, (.+)$/', $text, $match)
            || isset($result['altCosts']['gift']) && preg_match('/^if the gift was promised, (.+)$/', $text, $match)
            || isset($result['altCosts']['evidence']) && preg_match('/^if evidence was collected, (.+)$/', $text, $match))) {
            [$kicked, $text] = [true, $match[1]];
        }
        // `…, tap target creature. If evidence was collected, put a stun counter on it.`: only what comes after it asks.
        $text = (string) preg_replace_callback(
            "/(?<=\\. )If (?:(?:CARDNAME|it) was(?<not>n't)? (?<how>kicked|bargained)|the (?<gift>gift) was(?<unsaid>n't)? promised|(?<evidence>evidence) was(?<lost>n't)? collected), (?![^.]*\\binstead\\b)/",
            fn (array $m) => match (true) {
                ($m['how'] ?? '') === 'kicked' => $result['kicker'] !== null,
                ($m['how'] ?? '') === 'bargained' => in_array('bargain', $result['keywords'], true),
                default => isset($result['altCosts'][($m['gift'] ?? '') !== '' ? 'gift' : 'evidence']),
            } ? 'If CARDNAME '.(($m['not'] ?? '').($m['unsaid'] ?? '').($m['lost'] ?? '') === '' ? 'was kicked at all, ' : "wasn't kicked, ") : $m[0],
            $text
        );
        // `Whenever you cast a noncreature spell, if at least four mana was spent to cast it, …`
        if (str_contains($event, 'cast_') && $event !== 'cast_self' && preg_match('/^if at least (\w+) mana was spent to cast (?:it|that spell), (.+)$/', $text, $match) && is_int($spent = self::amount($match[1]))) {
            [$extra['minSpent'], $text] = [$spent, $match[2]];
        }
        $asked = preg_match('/^(?:you may )?([^."]+)\. (?:If|When) you do, /', $text, $match) ? $match[1] : '';
        [$pay, $text] = self::triggerPayment($event, $text);
        // Whether to pay is its controller's to say; see OptionalChoices.
        $cost = $pay === null || $pay === 'discard' ? null : self::itselfAsCost($pay) ?? self::costOf($asked, str_ends_with($pay, ' X'));
        // `you may sacrifice another creature. If you do, you gain life equal to that creature's toughness.`
        $sacrifices = $pay !== null && str_starts_with($pay, 'sacrifice ');
        if ($sacrifices) {
            $text = (string) preg_replace("/\bthat (?:creature|permanent|artifact|land)'s (power|toughness|mana value)\b/", "the sacrificed creature's \$1", $text);
        }
        // `Whenever another creature you control enters, put a +1/+1 counter on it.`: "it" is the creature that entered.
        $entering = preg_match('/^(?:its|that creature\'s) controller creates /', $text) && in_array($event, ['creature_dies_other', 'creature_dies_any'], true) || in_array($event, ['attached_attacks', 'attached_upkeep', 'attached_end', 'attached_draw', 'attached_blocks', 'attached_combat_damage', 'permanent_enters_yours', 'permanent_enters_any', 'permanent_enters_opponent', 'creature_enters_other', 'subtype_enters', 'creature_attacks', 'creature_attacks_other', 'creature_attacks_alone', 'creature_blocks', 'creature_becomes_blocked', 'creature_becomes_tapped', 'opponent_creature_becomes_tapped', 'creature_explores', 'permanent_turned_face_up', 'opponent_creature_attacks', 'creature_combat_damage', 'creature_combat_damage_other', 'any_creature_attacks', 'attached_attacks_alone', 'attached_becomes_blocked', 'attached_becomes_tapped', 'permanent_becomes_untapped', 'yours_dealt_damage', 'opponents_dealt_damage', 'counters_put', 'counter_put'], true);
        // What an event of HappeningText is about: CARDNAME itself, the other one, or the one it names.
        if (str_starts_with($event, 'one:')) {
            $entering = isset($extra['about']) ? (bool) preg_match('/\bthat (?:creature|permanent)\b/', $text) : ($extra['is'] ?? null) !== 'self' && ! ($extra['batch'] ?? false);
        }
        // `Whenever equipped creature attacks, you may search your library for a basic land card, put it …`: what is found, not that creature.
        if ($entering) {
            // `… draw a card if its power is 3 or greater. Otherwise, …`: asked of that one as it resolves.
            if (! str_contains($text, 'target')) {
                $text = self::aboutItsCounters($text);
                // After `look at the top card of your library`, `it` is that card.
                if (! preg_match('/\b(?:top (?:\w+ )?cards?|reveals?|mills?|discards?|search(?:es)?|at random)\b/i', $text)) {
                    $text = self::askingAbout((str_contains($text, 'Otherwise, ') ? self::otherwise($text) : null) ?? $text, 'that');
                }
            } elseif (! self::isAboutTarget($text, $text)) {
                // `CARDNAME deals 1 damage to any target. If that land is a Mountain, …`: the one that entered.
                $text = self::askingAbout($text, 'that');
            }
            $text = self::foundCards($text);
        }
        // `Whenever a creature you control dies, return that card to its owner's hand.`
        if ($entering && preg_match('/^one:(?:died|buried|left|binned|sacrificed|discarded)$/', $event)) {
            $text = (string) preg_replace('/\b(return|exile) that card\b/', '$1 it', $text);
        }
        // `… you may return that card to the battlefield if CARDNAME is still on the battlefield.`: the rest is about the other one.
        $text = $entering ? str_replace(' if CARDNAME is still on the battlefield', ' if this one is still on the battlefield', $text) : $text;
        // `… create a token that's a copy of that creature`, `… have CARDNAME become a copy of it`: see CopyText::copySource().
        if ($entering) {
            $text = self::copyingThatOne($event, $text);
            // `… attach CARDNAME to that creature`, `… attach it to CARDNAME`
            $text = (string) preg_replace(['/\b(attach [^.]+? to )(?:it|that \w+)(?=[.,]|$)/', '/\b((?:un)?attach )(?:it|that \w+)(?= to |[.,]|$)/'], '$1THATONE', $text, 1);
        }
        // `… gain control of that creature for as long as you control CARDNAME`; see ControlText.
        if ($entering && str_contains($text, 'CARDNAME')) {
            // `… exile that creature until CARDNAME leaves the battlefield.`
            $text = (string) preg_replace('/\b(exile )that (?:creature|permanent)(?= until CARDNAME leaves the battlefield\b)/', '$1THATONE', $text);
            $text = (string) preg_replace('/\b(gains? control of )(?:it|that \w+)(?= for as long as | until |[.,]|$)/', '$1THATONE', $text);
        }
        // `Whenever another creature you control enters, that creature fights …`; see FightText.
        if ($entering) {
            $text = (string) preg_replace('/\b(remove )(?:that creature|it)(?= from combat\b)/', '$1THATONE', $text);
            $text = (string) preg_replace('/\b(CARDNAME fights? )(?:that creature|it)(?=[.,]|$)/', '$1THATONE', $text);
            $text = (string) preg_replace(['/(\btarget creature[^.,]*? blocks? )(?:it|that creature)(?= this (?:turn|combat) if able)/', '/(^| and )that creature fights /', '/(^| and )that creature (deals (?:twice )?damage equal to )(?:its|THAT\'s) power to /'], ['$1THATONE', '$1THATONE fights ', '$1THATONE $2its power to '], $text);
        }
        // `Whenever a creature an opponent controls is dealt excess damage, …, where X is that excess damage.`
        if ($event === 'one:hurt' && ! str_contains($text, ' this way')) {
            $text = (string) preg_replace('/\bthat excess damage\b/', 'THAT EXCESS', $text);
        }
        // `Whenever a creature attacks you, CARDNAME deals 1 damage to it.`
        if (($entering || in_array($event, ['blocks_creature', 'blocked_by_creature'], true)) && ! str_contains($text, 'target')) {
            $text = (string) preg_replace('/^((?:CARDNAME|it|each [^.,]+) deals (?:\w+ damage|damage equal to [^.]+?) to )'.($entering ? '(?:it|that (?:creature|permanent))' : 'that creature').'(?=[.,]|$| and )/', '$1THATONE', $text);
        }
        // `When another creature enters, sacrifice CARDNAME. If you do, CARDNAME deals 4 damage to that creature.`: nothing before it is about another one.
        $own = 0;
        if ($entering) {
            $text = (string) preg_replace('/^((?:sacrifice CARDNAME|draw a card|you gain \w+ life|put an? \S+ counter on CARDNAME)(?:\. (?:If [^,.]+, )?|, then )CARDNAME deals \w+ damage to )that (?:creature|permanent)(?=\.?$)/i', '$1THATONE', $text, 1, $own);
        }
        if (str_contains($text, 'THATONE') && ($effects = self::effects($text)) !== null) {
            $effects = $own > 0 ? $effects : self::aboutThatOne($effects);
            // `Whenever CARDNAME blocks (becomes blocked by) a creature, that creature gets -1/-0 …`: the other creature; "it" stays CARDNAME.
        } elseif (in_array($event, ['blocks_creature', 'blocked_by_creature'], true) && str_contains($text, 'that creature') && ! str_contains($text, 'target') && ! str_contains($text, 'CARDNAME')) {
            $effects = self::effects(str_replace('that creature', 'CARDNAME', $text));
            $effects = $effects === null ? null : self::aboutThatOne($effects);
        } elseif ($entering && ($effects = self::eachAboutOne($text)) !== null) {
            // `… put a +1/+1 counter on that creature. Otherwise, put a +1/+1 counter on CARDNAME.`
        } elseif ($entering && ! str_contains($text, 'target') && ! str_contains(preg_replace('/\b(?:each|all) other (?:\w+ )?cards? exiled with CARDNAME\b/', '', $does = explode(', where X is ', $text)[0]), 'CARDNAME')) {
            // What X is may well name CARDNAME: `… it endures X, where X is the number of counters on CARDNAME.`
            $effects = self::effects(preg_replace(['/^(?:its|that creature\'s) controller creates /', '/(?<!other than )\b(?:it|that creature)\b/'], ["CARDNAME's controller creates ", 'CARDNAME'], $does).preg_replace('/(\. If you do, put (?:X|that many) \S+ counters on )(?:it|that creature)(?=\.?$)/', '$1CARDNAME', substr($text, strlen($does))));
            $effects = $effects === null ? null : self::aboutThatOne($effects);
            // `… draw a card for each counter on it.`: on that one, too.
            if ($effects !== null && ! str_contains($text, 'CARDNAME')) {
                array_walk_recursive($effects, function (mixed &$value, int|string $key): void {
                    $value = in_array($key, ['times', 'xIs'], true) && is_string($value) ? str_replace('counters self ', 'counters that ', $value) : $value;
                });
            }
        } else {
            $effects = self::effects($text);
        }
        // `Whenever you cast an instant or sorcery spell, exile it.`: "it" is the cast spell, not CARDNAME.
        $castSpellTrigger = (str_starts_with($event, 'cast_') && $event !== 'cast_self')
            || in_array($event, ['first_spell', 'second_spell', 'third_spell', 'first_spell_opponent_turn', 'you_cast_kind'], true);
        if ($effects === null && $castSpellTrigger && preg_match('/^(you may )?exile (?:it|that spell)(?:\.?)$/i', $text, $castExile)) {
            $base = ['type' => 'exile', 'entering' => true];
            $effects = ($castExile[1] ?? '') !== ''
                ? [['type' => 'optional_cost', 'text' => 'You may exile that spell', 'mana' => '', 'items' => [], 'then' => [$base]]]
                : [$base];
        }
        // `When CARDNAME enters, suspect it.`: with nothing named before it, too.
        $itself = $effects !== null && ($effects[0]['sameTarget'] ?? false) && preg_match('/^(?:[^—]+ — )?When(?:ever)? CARDNAME\b/u', $line) && preg_match('/^[^.,]*\bit\b/', $text);
        if (($effects === null || $itself) && ! $entering && ! str_contains($text, 'target') && ! ((preg_match(self::ABOUT_ONE, $event) || $castSpellTrigger) && preg_match('/\bexile (?:it|that)\b/', $text))) {
            // "Whenever CARDNAME attacks, put a +1/+1 counter on it.": with no target, "it" is CARDNAME; but what died and is exiled is not.
            $effects = self::effects(preg_replace('/\bit\b/', 'CARDNAME', $text));
        }
        if ($effects === null && preg_match('/^(?:[^—]+ — )?When(?:ever)? (?:CARDNAME|you cycle CARDNAME)\b/u', $line)) {
            // `When CARDNAME enters, you may have it deal 2 damage to target creature.`
            $effects = self::effects((string) preg_replace(['/^you may have it /', '/^([^.]+ on )it(?=\. When you do, )/'], ['you may have CARDNAME ', '$1CARDNAME'], $text));
        }
        // `… exile it. Destroy target creature.`: what comes before any target is about the event, what follows is read on its own.
        if (($effects === null || self::aimless($effects, true)) && preg_match('/^((?:[^."]+\. )*[^."]*\b(?:it|that creature)\. )([^."]*\btarget\b.+)$/s', $text, $m) && ! str_contains($m[1], 'target')
            && ($entering ? ! str_contains($m[1], 'CARDNAME') : preg_match('/^(?:[^—]+ — )?When(?:ever)? CARDNAME\b/u', $line) && ! str_contains($m[1], 'that creature'))) {
            $first = self::effects(rtrim((string) preg_replace('/\b(?:it|that creature)\b/', 'CARDNAME', $m[1])));
            $then = self::effects($m[2]);
            $effects = $first === null || $then === null ? null : [...$entering ? self::aboutThatOne($first) : $first, ...$then];
        }
        // Gift of Immortality: first the creature comes back, later the Aura.
        if ($effects === null && $entering && preg_match('/^(return it [^."]+\. )(Return CARDNAME to the battlefield attached to that creature at the beginning of [^."]+\.)$/', $text, $m)
            && ($first = self::effects(rtrim(preg_replace('/\bit\b/', 'CARDNAME', $m[1])))) !== null && ($then = self::effects($m[2])) !== null) {
            $effects = [...self::aboutThatOne($first), ...$then];
        }
        // `… return it to your hand unless target opponent pays 3 life.`: about what the event is about, too.
        $effects ??= self::unlessInEvent(explode(', ', $line)[0], $text, function (string $does) use ($line, $event, $extra, $result): ?array {
            $alone = ['triggered' => []] + $result;

            return self::triggerBody($line, $event, $does, $extra, $alone) && count($alone['triggered']) === 1 ? $alone['triggered'][0]['effects'] : null;
        });
        $effects = $effects === null ? null : self::whosePlayer($event, $line, $effects);
        // `… destroy that creature`: of an event that says which one it is about.
        if ($effects !== null && self::aimless($effects, true)) {
            return false;
        }
        if ($effects !== null && self::asksFor($effects, 'sacrificed') && ! $sacrifices && array_filter($effects, fn (array $effect) => $effect['type'] === 'optional_cost' && self::sacrificesOne($effect['items'])) === []) {
            return false;
        }
        if ($effects !== null && $pay !== null) {
            $effects = [$cost === null ? ['type' => 'pay', 'cost' => $pay, 'then' => $effects]
                : ['type' => 'optional_cost', 'text' => rtrim('You may '.(self::itselfAsCost($pay) !== null ? preg_replace('/\bit$/', 'CARDNAME', $asked) : $asked).". If you do, ".str_replace('afterwards: ', '', $text), '.')] + $cost + ['then' => $effects]];
            // The paid-for effects' one target is chosen with the trigger; two different ones are not read yet.
            $aimed = array_unique(array_column($effects[0]['then'], 'target'));
            $divided = count(array_keys(array_column($effects[0]['then'], 'type'), 'divided', true)) > 1;
            // `When you do, …`: its targets are chosen once it is paid (rule 603.12).
            if ($aimed !== [] && str_contains($line, ' When you do, ')) {
                [$effects[0]['then'], $aimed, $divided] = [self::onceItIsPaid($effects[0]['then'], $text), [], false];
                $effects[0] = isset($effects[0]['text']) ? ['text' => str_replace('. If you do, ', '. When you do, ', $effects[0]['text'])] + $effects[0] : $effects[0];
            }
            if (count($aimed) > 1 || $divided) {
                return false;
            }
            if ($aimed !== []) {
                $effects[0]['target'] = reset($aimed);
            }
        }
        if ($effects === null
            // `gain control of that creature`: only a target would be followed.
            || str_starts_with($event, 'one:') && ! in_array('unless', array_column($effects, 'type'), true) && str_contains($json = (string) json_encode($effects), '"sameTarget":true') && ! str_contains($json, '"target":')) {
            return false;
        }
        if ($dealt) {
            if (count($effects) !== 1 || ($effects[0]['amount'] ?? null) !== 1 || isset($effects[0]['per'])) {
                return false;
            }
            $effects[0]['amount'] = 'combat_dealt';
        }
        // By then it is a card in a graveyard, which only the event knows.
        if ($event === 'one:died' && ($extra['is'] ?? null) === 'self') {
            $effects = array_map(fn (array $effect) => ($effect['self'] ?? false) && in_array($effect['type'], ['return_self', 'bounce', 'exile'], true) ? ['entering' => true] + array_diff_key($effect, ['self' => true]) : $effect, $effects);
        }
        // Returning itself, or the one that died, to the battlefield only makes sense from the graveyard (see Game::trigger()).
        if (! self::$there && ! in_array($event, ['dies', 'to_graveyard', 'to_graveyard_from_library'], true) && ! ($event === 'attached_dies' && str_contains($line, 'CARDNAME') && ! preg_match('/\b(?:return|exile) (?:it|that)\b/', $line)) && array_filter($effects, fn (array $effect) => $effect['type'] === 'return_self' && ! ((in_array($event, ['one:died', 'one:buried', 'one:binned', 'one:sacrificed', 'one:discarded'], true) || $event === 'one:left' && in_array($extra['how'] ?? null, [['to:graveyard|to:exile'], ['to:exile']], true)) && (($effect['entering'] ?? false) || ($extra['is'] ?? null) === 'attached' && str_contains($line, 'CARDNAME')))) !== []) {
            return false;
        }
        $result['triggered'][] = ['text' => $line, 'event' => $event, 'effects' => $effects] + ($kicked ? ['kicked' => true] : []) + ($if !== null ? ['if' => $if] : []) + array_diff_key($extra, ['anyController' => true]);
        if ($extra['anyController'] ?? false) {
            $result['triggered'][] = ['event' => 'creature_dies_any'] + $result['triggered'][count($result['triggered']) - 1];
        }

        return true;
    }

    /**
     * An intervening "if" about what the event is about: `if it was a Human, …`,
     * `if that creature's power is greater than CARDNAME's, …`.
     *
     * @param string $line
     * @param string $event
     * @param string $text  From the `if` on.
     * @param array  $extra
     *
     * @return array{0: string, 1: string|null} What is left to read, and what it must be, as a selector in braces.
     */
    private static function ifItIs(string $line, string $event, string $text, array $extra): array
    {
        $itself = (bool) preg_match('/^(?:[^—]+ — )?When(?:ever)? CARDNAME (?!or |and )/u', $line);
        if (! $itself && (! str_starts_with($event, 'one:') || isset($extra['batch']) && ! preg_match('/^if it entered or was cast from /', $text) || isset($extra['crowd']) || isset($extra['about']) || isset($extra['either']))) {
            return [$text, null];
        }
        for ($at = strpos($text, ', '); $at !== false; $at = strpos($text, ', ', $at + 1)) {
            $if = substr($text, 3, $at - 3);
            if (($itIs = self::aboutIt($if)) !== null) {
                return [substr($text, $at + 2), $itIs];
            }
            // `When CARDNAME enters, if its madness cost was paid, …`: said about CARDNAME as anywhere else.
            $named = $itself ? (string) preg_replace(["/^(?:it|he|she)'s (?!your|not your|day|night)|^they're /", '/^(?:its|his|her|their) /', '/^(?:it|he|she|they) (?:was|were) /', '/\bcast (?:it|them|him|her)\b/'], ['CARDNAME is ', "CARDNAME's ", 'CARDNAME was ', 'cast CARDNAME'], $if) : $if;
            if ($named !== $if && ($event !== 'cast_self') && self::condition($named) !== null) {
                return ["if {$named}".substr($text, $at), null];
            }
        }

        return [$text, null];
    }

    /**
     * `you may sacrifice it`, `you may exile it` as it dies: what pays is the
     * card itself, for as long as it is still the same one.
     *
     * @param string $pay See {@see triggerPayment()}.
     *
     * @return array{mana: string, items: array[]}|null
     */
    private static function itselfAsCost(string $pay): ?array
    {
        if (str_starts_with($pay, 'exile self, ')) {
            [$itself, $more] = [self::itselfAsCost('exile self'), self::costOf(substr($pay, 12))];

            return $more === null ? null : ['mana' => $more['mana'], 'items' => [...$itself['items'], ...$more['items']]];
        }

        return match ($pay) {
            'sacrifice self' => ['mana' => '', 'items' => [['do' => 'sacrifice', 'n' => 1, 'self' => true, 'text' => 'sacrifice CARDNAME']]],
            'exile self' => ['mana' => '', 'items' => [['do' => 'exile', 'n' => 1, 'self' => GameObject::GRAVEYARD, 'text' => 'exile CARDNAME']]],
            default => null,
        };
    }

    /** Extort (rule 702.101), each time a spell is cast. */
    private const array EXTORT = [
        'type' => 'optional_cost', 'text' => 'You may pay {W/B}. If you do, each opponent loses 1 life and you gain that much life', 'mana' => '{W/B}', 'items' => [],
        'then' => [['type' => 'lose_life', 'amount' => 1, 'each' => 'opponent'], ['type' => 'gain_life', 'amount' => 1, 'perOpponent' => true]],
    ];

    /**
     * What a game saved by an older version has on the stack: payments that
     * were made for their player, who is asked now.
     *
     * @param array $effect
     *
     * @return array
     */
    public static function olderPayment(array $effect): array
    {
        $asks = fn (string $text, array $cost, array $more): array => ['type' => 'optional_cost', 'text' => ucfirst($text)] + $cost + $more;
        $mana = ['mana' => $effect['cost'] ?? '', 'items' => []];
        switch ($effect['type']) {
            case 'extort':
                return self::EXTORT;
            case 'sac_unless':
                return $asks("sacrifice CARDNAME unless you pay {$effect['cost']}", $mana, ['then' => [], 'else' => [['type' => 'sacrifice', 'self' => true]]]);
            case 'pay_transform':
                return $asks("you may pay {$effect['cost']}. If you do, transform CARDNAME", $mana, ['then' => [['type' => 'transform', 'self' => true]]]);
        }
        if ($effect['type'] !== 'pay' || $effect['cost'] === 'discard') {
            return $effect;
        }
        $said = (string) preg_replace([
            '/^((?:\{[^}]+\})+)$/', '/^life (\d+)$/', '/^mill (\d+)$/', '/^evidence /', '/^exile grave (\d+)$/', '/^bounce land$/',
            '/^(sacrifice) (?:other sub:(\w+)|(\w+) other)$/', '/^(sacrifice) (?:sub:)?(\w+)$/', '/^tap (\w+) other$/', '/^tap (\w+)$/', '/^behold (\w+)$/',
        ], [
            'pay $1', 'pay $1 life', 'mill $1 cards', 'collect evidence ', 'exile $1 cards from your graveyard', "return a land you control to its owner's hand",
            '$1 another $2$3', '$1 a $2', 'tap another untapped $1 you control', 'tap an untapped $1 you control', 'behold a $1',
        ], $effect['cost']);
        $cost = self::itselfAsCost($effect['cost']) ?? self::costOf($said);

        return $cost === null ? $effect
            : $asks('you may '.($cost['items'][0]['self'] ?? false ? $cost['items'][0]['text'] : $said), $cost, array_diff_key($effect, ['type' => true, 'cost' => true, 'self' => true]));
    }

    /**
     * `you may pay {2}{G}. If you do, …` and the other costs a trigger may
     * ask for as it resolves; its player is asked, see `optional_cost`.
     *
     * @param string $event
     * @param string $text
     *
     * @return array{0: string|null, 1: string} The cost, and what paying it does.
     */
    private static function triggerPayment(string $event, string $text): array
    {
        // The Thriving creatures: `you may pay {2}{G}. If you do, put a +1/+1 counter on it.`; paid when it can be (see Game::applyEffect()).
        $pay = null;
        // What happens when it isn't paid; see CostText::costedEffects().
        if (preg_match("/\. (?:If|When) you do, [^.]+\. (?:If you don't|Otherwise), /", $text)) {
            return [null, $text];
        }
        // Energy too (Scrapper Champion): `you may pay {E}{E}. If you do, …`.
        if (preg_match('/^you may pay ((?:\{E\})+|'.substr(self::COST, 1).'\. (?:If|When) you do, (.+)$/u', $text, $match) && ! str_contains($match[1], 'X')) {
            [$pay, $text] = [$match[1], $match[2]];
        }
        // `you may sacrifice another creature. If you do, draw two cards.`: see Game's `pay` effect.
        // A reflexive `When you do, …` works out the same; a target is chosen with the trigger.
        if (preg_match('/^you may sacrifice (an?|another) (creature|artifact|enchantment|land|permanent)\. (?:If|When) you do, (.+)$/u', $text, $match)) {
            [$pay, $text] = ["sacrifice {$match[2]}".($match[1] === 'another' ? ' other' : ''), $match[3]];
        }
        // Sarkhan, Dragon Ascendant: `you may behold a Dragon. If you do, …`; see Game's `pay` effect.
        if (preg_match('/^you may behold an? ([A-Z][a-z]+)\. (?:If|When) you do, (.+)$/u', $text, $match)) {
            [$pay, $text] = ["behold {$match[1]}", $match[2]];
        }
        // `When CARDNAME dies, you may exile it. If you do, …`: the card it became in the graveyard; see Game's `pay` effect.
        if ((self::$there || in_array($event, ['dies', 'to_graveyard'], true)) && preg_match('/^you may exile (?:it|CARDNAME)\. If you do, (.+)$/u', $text, $match)) {
            [$pay, $text] = ['exile self', $match[1]];
        }
        // `you may exile it and collect evidence 4. If you do, …`
        if ((self::$there || in_array($event, ['dies', 'to_graveyard'], true)) && preg_match('/^you may exile (?:it|CARDNAME) and ([^.]+)\. If you do, (.+)$/u', $text, $match) && self::costOf($match[1]) !== null) {
            [$pay, $text] = ["exile self, {$match[1]}", $match[2]];
        }
        if ((self::$there || in_array($event, ['dies', 'to_graveyard'], true)) && preg_match('/^you may exile (?:it|CARDNAME)\. When you do, (.+)$/u', $text, $match)) {
            [$pay, $text] = ['exile self', "afterwards: {$match[1]}"];
        }
        // `you may exile a card from your graveyard. If you do, …`, `you may return a land you control to its owner's hand. …`: see Game's `pay` effect.
        if (preg_match("/^you may (?:exile (a|two|three) cards? from your graveyard|return a land you control to its owner's hand)\\. (?:If|When) you do, (.+)$/u", $text, $match)) {
            [$pay, $text] = [$match[1] !== '' ? 'exile grave '.self::amount($match[1] === 'a' ? 'one' : $match[1]) : 'bounce land', $match[2]];
        }
        // `you may discard a card. When you do, …`; `If you do, draw a card.` is read as a discard effect instead.
        if (preg_match('/^you may discard a card\. (?:If|When) you do, (.+)$/u', $text, $match) && self::effects($text) === null) {
            [$pay, $text] = ['discard', $match[1]];
        }
        // `you may sacrifice a Treasure (it). If you do, …`, `you may pay 2 life. …`, `you may mill two cards. …`: see Game's `pay` effect.
        if (preg_match('/^you may (?:sacrifice (?:(?:an?|another) ([A-Z][a-z]+)|(it|CARDNAME))|pay (\w+) life|mill (\w+) cards?)\. (?:If|When) you do, (.+)$/u', $text, $match)
            && (($match[1] ?? '') === '' || self::subtypeOf($match[1]) !== null)) {
            $pay = match (true) {
                $match[1] !== '' => 'sacrifice '.(str_starts_with($text, 'you may sacrifice another ') ? 'other ' : '').'sub:'.self::subtypeOf($match[1]),
                $match[2] !== '' => 'sacrifice self',
                $match[3] !== '' => 'life '.self::amount($match[3]),
                default => 'mill '.self::amount($match[4]),
            };
            $text = $match[5];
        }
        // `you may forage. If you do, …` and `you may tap an untapped creature you control. If you do, …`: see Game's `pay` effect.
        if (preg_match('/^you may forage\. (?:If|When) you do, (.+)$/u', $text, $match)) {
            [$pay, $text] = ['forage', $match[1]];
        }
        if (preg_match('/^you may tap (an|another) untapped (creature|artifact) you control\. (?:If|When) you do, (.+)$/u', $text, $match)) {
            [$pay, $text] = ["tap {$match[2]}".($match[1] === 'another' ? ' other' : ''), $match[3]];
        }
        // `you may collect evidence 6. If you do, …` (rule 701.59): see Game's `pay` effect.
        if (preg_match('/^(?:you may )?collect evidence (\d+)\. If you do, (.+)$/u', $text, $match) && ! str_contains($match[2], 'target')) {
            [$pay, $text] = ["evidence {$match[1]}", $match[2]];
        }

        return [$pay, $text];
    }
}
