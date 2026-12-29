<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Game;

/**
 * Says a line in the words the other readers know, where a card says the same
 * thing in another way: `proliferate, then proliferate again` is
 * `proliferate twice`, and `CARDNAME gets +1/-1 or -1/+1 until end of turn` is
 * a choice of one of two.
 *
 * A row here never teaches the game anything: what it says instead has to be
 * read already, and mean the very same.
 *
 * @since 0.8.0
 */
trait WordingText
{
    /** One target after another, in a list. */
    private const string SEVERAL = '(?:(?:any number of |up to )?(?:one or )?(?:two|three|four|five|X)|any number of|one or more)';

    /** What is said without `you`, elsewhere. */
    private const string YOURS = 'mill|incubate|investigate|surveil|proliferate|discover|scry';

    /** Ways to say something, by what is read already. */
    private const array REWORDED = [
        // Confusion in the Ranks: one ability for what is yours, and one for what is not.
        // Leonin Arbiter: standing search ban + any-player {2} ignore ability.
        "/^Players can't search libraries\\. Any player may pay \\{2\\} for that player to ignore this effect until end of turn\\.$/m" => "Players can't search libraries.\n{2}: Ignore CARDNAME's search prevention until end of turn. Any player may activate this ability.",
        '/^(Whenever an? [^.\n]+?) enters, its controller chooses (target \w+) another player controls( that shares an? [\w ]+ with it)\. Exchange control of those permanents\.$/m' => "$1 you control enters, exchange control of that permanent and $2 an opponent controls$3.\n$1 an opponent controls enters, exchange control of that permanent and $2 you control$3 of an opponent's choice.",
        // Spirit-Sister's Call: the card is the target of all of it.
        '/\bchoose target permanent card in your graveyard\. (You may sacrifice a permanent that shares a card type with )the chosen card\. If you do, return the chosen card (from your graveyard to the battlefield) and it gains /' => '$1the targeted card. If you do, return target permanent card $2. It gains ',
        // Creeping Dread.
        '/\bEach opponent who (discarded a card that shares a card type with the card you discarded) loses /' => 'If an opponent $1 this way, each opponent loses ',
        // Braids, Arisen Nightmare: what was sacrificed for it.
        '/(?<=If you do, each opponent may sacrifice a permanent) of their choice (that shares a card type with )it\b/' => ' $1the sacrificed permanent',
        // Eye of the Storm: a copy that is cast is no card.
        '/^(Whenever a player casts a)n (instant or sorcery) card, (exile it\. Then that player copies each \2 card exiled with CARDNAME\. )For each copy, the player may cast the copy without paying its mana cost\./m' => '$1 nontoken $2 spell, $3That player may cast the copies without paying their mana costs.',
        // Omen Machine; Wild Evocation; Spelltwine: offered, and not to be declined.
        '/\b(the player|that player|they) casts it (without paying its mana cost) if able\b/' => '$1 may cast it $2 if they must',
        '/(?<=^|\. )Cast (the copies) if able (without paying their mana costs)\./m' => 'You may cast $1 $2 if you must.',
        // Conundrum Sphinx: nothing that one player reveals tells the other about their own.
        '/\b(each player chooses a card name)\. Then each player (reveals the top card of their library\. )If the card a player revealed has the name they chose, (that player puts it into their hand\. )If it doesn\'t, /' => '$1, then $2If that card has the chosen name, $3Otherwise, ',
        // Liar's Pendulum.
        '/\b(You may reveal your hand\. If you do) and (your opponent guessed wrong), draw a card\./' => '$1, draw a card if $2.',
        // Master of Predicaments.
        '/\b(If the player guessed wrong, you may cast the) card\b/' => '$1 chosen card in your hand',
        // Gollum, Scheming Guide.
        '/(guesses whether the top card of your library is the chosen kind\. )Reveal that card\./' => '$1Reveal the top card of your library.',
        // Ruric Thar, Magecrusher, who is they.
        '/^(CARDNAME has [^.]+ as long as )they haven\'t (dealt combat damage yet\.)$/m' => '$1it hasn\'t $2',
        // Hauntwoods Shrieker.
        "/\\b(Reveal target face-down permanent\\. If it's a creature card, you may turn )it( face up\\.)/" => '$1that permanent$2',
        // Extraordinary Journey.
        '/\bFor each of those cards, its owner may play it for as long as it remains exiled\./' => 'Each card\'s owner may play those cards for as long as they remain exiled.',
        // Beseech the Mirror.
        '/^(Search your library for a card, exile it face down, then shuffle\. If CARDNAME was )bargained, you may cast the exiled card without paying its mana cost if that spell\'s mana value is (\d+ or less)\. Put the exiled card into your hand if it wasn\'t cast this way\./m' => '$1kicked, you may cast a spell with mana value $2 from among cards exiled this way without paying its mana cost. If you don\'t, put it into your hand. If CARDNAME wasn\'t kicked, put the exiled card into your hand.',
        // Enlightened Confidant.
        '/\b(surveil 1\. )If you put a card (with mana value [^,.]+?) into your graveyard this way, put that card into your hand\./' => '$1Return a card $2 put into your graveyard this way to your hand.',
        // Incubation Druid: one ability or the other.
        '/^(\{T\}: Add )one( mana of any type that a land you control could produce\.) If CARDNAME has (a \+1\/\+1 counter) on it, add three mana of that type instead\.$/m' => "$1one$2 Activate only if CARDNAME doesn't have $3 on it.\n$1three mana of any one type that a land you control could produce. Activate only if CARDNAME has $3 on it.",
        // Zack Fair.
        '/\bTarget creature you control (gains indestructible until end of turn\. )(Put CARDNAME\'s counters on )that creature and attach an Equipment that was (attached to CARDNAME to that creature\.)/' => '$2target creature you control. It $1Attach an Equipment $3',
        // Mimic Vat.
        '/\breturn (each other card exiled with CARDNAME )to (its owner\'s graveyard)\b/' => 'put $1into $2',
        // Singularity Rupture.
        '/^(Destroy all creatures), then any (number of target players each mill )/m' => '$1. Any $2',
        // Shark Shredder.
        '/ onto the battlefield under your control\. It enters tapped and attacking that player\./' => ' onto the battlefield tapped and attacking under your control.',
        // Necrodominance.
        '/\byou may pay any amount of life\. If you do, draw that many cards\./' => 'you may pay X life. If you do, draw X cards.',
        // What something is crafted with is exiled with it; see TextParser::craftedWith().
        '/\bthe exiled cards used to craft (?:it|CARDNAME)\b/' => 'cards exiled with CARDNAME',
        '/\bthe exiled card used to craft (?:it|CARDNAME)\b/' => 'the exiled card',
        '/\ban exiled (creature card) used to craft (?:it|CARDNAME)\b/' => 'a $1 exiled with CARDNAME',
        // Locus of Enlightenment.
        '/^(CARDNAME has )each activated ability of (cards exiled with )CARDNAME\. You may activate each of those abilities (only once each turn\.)$/m' => '$1all activated abilities of all $2it $3',
        // Sutured Ghoul.
        '/^(CARDNAME\'s )(power is equal to the total power of )the exiled cards and its (toughness is equal to )their (total toughness)\.$/m' => "$1$2cards exiled with CARDNAME.\n$1$3the $4 of cards exiled with CARDNAME.",
        // Tecutlan, the Searing Rift.
        '/^(Whenever you cast an? [^,\n]*?spell) using mana produced by CARDNAME, /m' => '$1, if mana from CARDNAME was spent to cast it, ',
        // What an Aura does to what it is on, said another way.
        '/^(When CARDNAME enters, )it (deals \d+ damage to enchanted creature\.)$/m' => '$1CARDNAME $2',
        // Whether it is the first of the turn, said of the phase; what `it` is there is no matter.
        "/\\. If it's the first combat phase of the turn, /" => '. If this is the first combat phase of the turn, ',
        '/\bAt the end of the first combat phase on your turn, /' => "At end of combat on your turn, if it's the first combat phase of the turn, ",
        // Bruce Banner.
        // Lightning Runner.
        '/, then you may pay eight \{E\}\. If you (?:pay|do), /' => '. Then you may pay {E}{E}{E}{E}{E}{E}{E}{E}. If you do, ',
        // Minimus Containment, its ability in quotes read already; see QuotedText.
        '/^(Enchanted permanent) (is an? [A-Z]\w+ artifact with '.self::QUOTED.'),? and it loses all other abilities\.$/m' => '$1 loses all abilities and $2.',
        // Nantuko Cultivator.
        '/\b(you may discard any number of land cards\. Put )that many (\+1\/\+1 counter)s (on CARDNAME) and draw that many cards\./' => '$1a $2 $3 for each card discarded this way, then draw a card for each card discarded this way.',
        // Loyal Inventor.
        '/^(When CARDNAME enters, )(you may search your library for an artifact card, reveal it, )then shuffle\. Put that card into your hand if (you )(control an Assassin)\. Otherwise, put that card on top of your library\.$/m'
            => "$1if $3$4, $2put it into your hand, then shuffle.\n$1if $3don't $4, $2then shuffle and put that card on top.",
        // Thraben Exorcism.
        '/\btarget Spirit, creature with disturb, or enchantment\./' => 'target Spirit, enchantment, or creature with disturb.',
        // Revenge of the Hunted.
        '/( gains trample), and (?=all creatures able to block it this turn do so\.)/' => '$1. ',
        // Kinzu of the Bleak Coven.
        '/\b(you may pay 2 life) and (exile it)\. (If you do, )(create )/' => '$1. $3$2 and $4',
        // Namor the Sub-Mariner.
        '/^(Whenever you cast [^,\n]*\bspell with one or more )(\w+ mana symbols)( in its mana cost, create )that many ([^.\n]+)\.$/m' => '$1$2$3X $4, where X is the number of $2 in that spell\'s mana cost.',
        // Profaner of the Dead: whatever it exploits is a creature.
        '/^(When CARDNAME exploits a )creature, (return )to their owners\' hands (all [^.\n]+ less than )the exploited creature(\'s toughness)\./m' => '$1permanent, $2$3that permanent$4 to their owners\' hands.',
        // It That Betrays; Tergrid, God of Fright.
        '/^(Whenever an opponent (?:sacrifices|discards) [^,\n]+, (?:you may )?)put that card (?:from a graveyard )?onto (the battlefield under your control\.)$/m' => '$1return that card to $2',
        // Karai, Future of the Foot: this turn is the turn it entered.
        '/\. If (?:its|his|her) (sneak cost was paid) this turn, instead (return that card to the battlefield)\./' => '. If CARDNAME\'s $1 and CARDNAME entered this turn, instead $2.',
        // Cradle of Vitality.
        '/\bput a \+1\/\+1 counter (on target creature) for each 1 life you gained\./' => 'put X +1/+1 counters $1, where X is the amount of life you gained.',
        // Archaic's Agony.
        '/\bExile cards from the top of your library equal to (the excess damage dealt to that creature this way)\./' => 'Exile the top X cards of your library, where X is $1.',
        // Bloodthorn Flail.
        '/^Equip—Pay (\{\d+\}) or discard a card\.$/m' => "Equip $1\nEquip—Discard a card.",
        // Borborygmos and Fblthp.
        '/\b(you may discard any number of land cards\. When you discard one or more cards this way, CARDNAME deals )twice that much damage (to target creature)\./i' => '$1X damage $2, where X is twice the number of cards discarded this way.',
        // By Invitation Only.
        '/^(Choose a number between 0 and \d+\. Each player sacrifices )that many (creatures of their choice)\.$/m' => '$1X $2, where X is the chosen number.',
        // Cephalid Constable.
        '/^(Whenever CARDNAME deals combat damage to a player, return up to )that many (target permanents that player controls to their owner)s?(\'s?) hands?\.$/m' => '$1X $2$3 hand, where X is the amount of damage dealt.',
        // Nicol Bolas, the Arisen.
        '/\bExile all but the bottom card of target player\'s library\./' => 'Exile the top X cards of target player\'s library, where X is the number of cards in their library minus one.',
        // Cerebral Eruption.
        '/\b(CARDNAME deals damage equal to the revealed card\'s mana value to )that player and (each creature that player controls\.)/' => '$1that player. $1$2',
        // Erdwal Illuminator, Curator of Sun's Creation.
        '/^(Whenever you investigate for the first time each turn, investigate) an additional time\.$/m' => '$1.',
        '/^(Whenever you discover, discover) again for the same value\./m' => '$1 X, where X is the same value.',
        // Egon, God of Death.
        '/\b(exile two cards from your graveyard\. )If you can\'t, sacrifice CARDNAME and draw a card\./' => '$1If untrue: two or more cards are exiled this way, sacrifice CARDNAME and draw a card.',
        // Charnel Troll.
        '/\b(exile a creature card from your graveyard\. )If you do, (put a \+1\/\+1 counter on CARDNAME\. Otherwise, sacrifice )it\./' => '$1If one or more cards are exiled this way, $2CARDNAME.',
        // Mindslaver, Emrakul, the Promised End, and Secret of Bloodbending: said of the player who is controlled.
        '/(?<=^|\. |: |— )You control target (player|opponent) during (?:that player\'s|their) next (turn|combat phase)(?=\.)/m' => 'Target $1 lets you control them during their next $2',
        '/\byou (?:gain )?control (?:of )?target (player|opponent) during (?:that player\'s|their) next turn\. After that turn, that player takes an extra turn\./' => 'target $1 lets you control them during their next turn with an extra turn after it.',
        '/\byou control target (player|opponent) during (?:that player\'s|their) next turn(?=\.)/' => 'target $1 lets you control them during their next turn',
        '/\byou control that player during their next turn instead\./' => 'that player lets you control them during their next turn instead.',
        // Alpine Moon.
        '/^([^.\n"]+ lose all land types and abilities), and they gain /m' => '$1 and have ',
        // Obsidian Fireheart, Makeshift Mannequin.
        '/\bFor as long as that (?:land|creature|permanent) has an? (\w+) counter on it, it (?:has|gains) ('.self::QUOTED.'|[a-z ]+)\./' => 'It gains $2 for as long as it has a $1 counter on it.',
        // Olivia, Crimson Bride.
        '/^When you don\'t control an? ([^,.\n]+), (?=(?:exile|sacrifice) CARDNAME\.)/m' => 'When you control no $1s, ',
        // Ms. Marvel, Kamala Khan.
        '/^CARDNAME\'s base power is equal to (?=the number of )/m' => 'CARDNAME has base power equal to ',
        // Requiem Monolith.
        '/\byou draw that many cards and lose that much life\./' => 'draw that many cards. You lose that much life.',
        // Rivaz of the Claw.
        '/^(Whenever you cast an? [^,.\n]*creature spell[^,.\n]*, )it gains (?='.self::QUOTED.'|[a-z ]+\.)/m' => '$1that spell gains ',
        // Tenth District Hero: how what becomes something with a name is put.
        '/\b(it becomes a legendary creature named \w+), (the \w+), it has (base power and toughness \d+\/\d+), and it gains /' => '$1_$2 with $3 and gains ',
        // Fangorn, Tree Shepherd.
        '/^(Whenever one or more (\w+) you control attack, add )twice that much (\{[WUBRGC]\})\.$/m' => '$1an amount of $3 equal to twice the number of attacking $2 you control.',
        // Linessa, Zephyr Mage.
        '/\b(Target player returns )a creature( they control to its owner\'s hand, then) repeats this process for an artifact, an enchantment, and a land\./' => '$1a creature$2 returns an artifact$2 returns an enchantment$2 returns a land they control to its owner\'s hand.',
        // Zenith Chronicler: each player's trigger is of the other one, of two players.
        '/^Whenever a player casts their first (\w+) spell each turn, each other player draws a card\.$/m' => "Whenever you cast your first $1 spell each turn, each opponent draws a card.\nWhenever an opponent casts their first $1 spell each turn, you draw a card.",
        // Kaito, Dancing Shadow; Zurgo and Ojutai; Twilight Diviner: one of those the trigger is about, see Game::crowded().
        '/^(Whenever one or more [^\n]*? you control (?:deal combat damage|enter)\b[^\n]*?[Yy]ou may return )one of (?:them|those \w+) (to its owner\'s hand)/m' => '$1a permanent of that crowd you control $2',
        '/^(Whenever one or more [^\n]*? you control enter\b[^\n]*? create a token that\'s a copy of )one of them\./m' => '$1a permanent of that crowd you control.',
        '/\b(If you do, you may activate loyalty abilities of )CARDNAME( twice this turn rather than only once\.)(?=\n\[?\+1\]?: Up to one target creature can\'t attack or block)/' => '$1planeswalkers you control named Kaito, Dancing Shadow$2',
        '/^(Whenever one or more [^\n,]*? enter, if )(?:they entered or were|one or more of them entered from exile or was) (?=cast from )/m' => '$1it entered or was ',
        // Orvar, the All-Form; Storm, Windrider; Dack Fayden: what the spell targets.
        '/^(Whenever you cast an instant or sorcery spell), if it (targets one or more other permanents you control, create a token that\'s a copy of )one of those permanents\./m' => '$1 that $2another permanent of that crowd you control.',
        '/\b([Ww]henever you cast a spell that targets one or more creatures, )those creatures (?=gain )/' => '$1creatures of that crowd ',
        '/\b([Ww]henever you cast a spell that targets one or more permanents, gain control of )those permanents\./' => '$1all permanents of that crowd.',
        // Aerith Rescue Mission.
        '/\b([Tt]ap up to three target creatures\. Put a stun counter on )one of them\./' => '$1a creature of those just now.',
        // Ambitious Augmenter.
        '/(, then put CARDNAME\'s counters on )that token\./' => '$1a creature of those just now.',
        // Counterbalance.
        '/\b(you may reveal the top card of your library\. If you do, )counter that spell if it has the same mana value as the revealed card\./' => '$1if the revealed card\'s mana value is equal to that spell\'s mana value, counter that spell.',
        // Doomsday Excruciator.
        '/\beach player exiles all but the bottom (\w+) cards of their library face down\./' => 'each player exiles the top X cards of their library face down, where X is the number of cards in their library minus $1.',
        // Etali, Primal Sickness.
        '/^(Whenever CARDNAME deals combat damage to a player, )they get that many poison counters\./m' => '$1that player gets that many poison counters.',
        // Emergent Sequence.
        '/\b(for each land )you had enter the battlefield (under your control this turn)\./' => '$1that entered the battlefield $2.',
        // Cosmium Confluence.
        '/\bPut three \+1\/\+1 counters on a Cave you control\. (?=It becomes a 0\/0 )/' => 'Choose a Cave you control. Put three +1/+1 counters on it. ',
        // Devouring Tendrils.
        '/^(Target creature you control deals damage equal to its power to target creature or planeswalker you don\'t control\. When )the permanent you don\'t control( dies this turn, )/m' => '$1that permanent$2',
        // Haakon, Stromgald Scourge.
        '/^(You may cast CARDNAME from your graveyard), but not from anywhere else\.$/m' => "$1.\nYou can't cast CARDNAME from anywhere other than your graveyard.",
        // Imminent Doom.
        '/^(Whenever you cast a spell with mana value equal to the number of doom counters on CARDNAME, CARDNAME deals )that much damage to any target\./m' => '$1damage to any target equal to that spell\'s mana value.',
        // Liliana, the Necromancer.
        '/^(\[−\d+\]: Destroy up to two target creatures)\. Put up to two creature cards from graveyards /m' => '$1, then put up to two creature cards from graveyards ',
        // Oriq Loremage.
        '/(earch your library for a card, put it into your graveyard, then shuffle\.) If it\'s an instant or sorcery card, /' => '$1 If an instant or sorcery card is put into your graveyard this way, ',
        // Nezumi Shortfang.
        '/\bthat player loses 1 life for each card fewer than three in their hand\./' => 'that player loses X life, where X is three minus the number of cards in their hand.',
        // Neko-Te.
        '/, tap that creature\. That creature (doesn\'t untap during its controller\'s untap step for as long as )/' => ', tap that creature. It $1',
        // Quarantine Field.
        '/^(When CARDNAME enters, )for each (\w+ counter)s? on it, exile up to one target nonland permanent an opponent controls until CARDNAME leaves the battlefield\.$/m' => '$1exile up to X target nonland permanents your opponents control until CARDNAME leaves the battlefield, where X is the number of $2s on CARDNAME.',
        // Sun-Blessed Guardian.
        '/\bPut a (\+1\/\+1 counter) on that token for each \1 on CARDNAME\./' => 'Put X $1s on that token, where X is the number of $1s on CARDNAME.',
        // Thunderkin Awakener.
        '/\bchoose (target \w+ creature card) in your graveyard with toughness less than CARDNAME\'s toughness\. Return that card to the battlefield tapped and attacking\./' => 'return $1 with lesser toughness from your graveyard to the battlefield tapped and attacking.',
        // Thunderous Velocipede.
        '/^(Each other Vehicle and creature you control )(enters with an additional \+1\/\+1 counter on it) if its mana value is 4 or less\. Otherwise, it (enters with three additional \+1\/\+1 counters on it\.)$/m' => "$1with mana value 4 or less $2.\n$1with mana value 5 or greater $3",
        // Vaan, Street Thief.
        '/^Whenever one or more (\w+, \w+, )and (\w+ you control deal )/m' => 'Whenever one or more $1and/or $2',
        // Vortex Elemental.
        '/\bPut (CARDNAME and each creature blocking or blocked by it) on top of their owners\' libraries, then those players shuffle\./' => 'Shuffle $1 into their owners\' libraries.',
        // Xathrid Demon.
        '/\bsacrifice a creature other than CARDNAME, then (each opponent loses life equal to the sacrificed creature\'s power)\. If you can\'t sacrifice a creature, /' => 'sacrifice another creature. If you do, $1. If you can\'t, ',
        // Vesuvan Duplimancy.
        '/^(Whenever you cast a spell that targets only a single artifact or creature you control, create a token that\'s a copy of )that artifact or creature(, except it)\'s not (legendary\.)$/m' => '$1a permanent of that crowd you control$2 isn\'t $3',
        // Turtle Van.
        '/\bThen if (that creature is an? \w+), (\w+), or (\w+), /' => 'Then if $1 or $2 or $3, ',
        // Rakshasa Vizier.
        '/^(Whenever one or more cards are put into exile from your graveyard, put )that many (\S+ counters on CARDNAME)\.$/m' => '$1X $2, where X is the size of that crowd.',
        // The Skullspore Nexus.
        '/^(Whenever one or more nontoken creatures you control die, create )an? ([^\n]*?creature token) with base power and toughness each equal to the total power of those creatures\./m' => '$1an X/X $2, where X is the total power of that crowd.',
        // Quartzwood Crasher.
        '/^(Whenever one or more creatures you control with trample deal combat damage to a player, [^\n]*? where X is the )amount of damage those creatures dealt to that player\./m' => '$1damage of that crowd.',
        // The Millennium Calendar.
        '/^Whenever you untap one or more permanents during your untap step, put that many (time counters on CARDNAME)\.$/m' => 'Whenever one or more permanents you control become untapped during your untap step, put X $1, where X is the size of that crowd.',
        // Vraska the Unseen.
        '/\b(whenever a creature deals combat damage to CARDNAME, destroy )that creature\./i' => '$1it.',
        // Tatsumasa, the Dragon's Fang.
        '/(?<=\. )Return (CARDNAME to the battlefield under its owner\'s control) when that token dies\./' => 'When that token dies, return $1.',
        // Tizerus Charger.
        '/^CARDNAME escapes (with your choice of an? \S+ counter or an? \S+ counter on it)\.$/m' => 'If CARDNAME escaped, CARDNAME enters $1.',
        // Fa'adiyah Seer, Sindbad.
        '/(?<=\b[Dd]raw a card and reveal it\. )If it isn\'t a land card, discard it\./' => 'If a nonland card was drawn this way, discard the drawn card.',
        // Pact Weapon.
        // Without `it`, which would be the creature.
        '/\b(draw a card and reveal) it\. The creature (gets \+X\/\+X until end of turn) and you lose X life, where X is that card\'s mana value\./' => '$1 them. Equipped creature $2, where X is the drawn card\'s mana value. You lose life equal to the drawn card\'s mana value.',
        // Jace, Mirror Mage.
        '/(?<=\b[Dd]raw a card and reveal it\. )Remove a number of loyalty counters equal to that card\'s mana value from CARDNAME\./' => 'Remove X loyalty counters from CARDNAME, where X is the drawn card\'s mana value.',
        // Exponential Growth.
        '/^Until end of turn, double target creature\'s power X times\.$/m' => 'If X is 1 or more, double target creature\'s power until end of turn. Repeat this process X times in all.',
        // Altar of the Pantheon.
        '/\bIf you control a God, a Demigod, or (?=a legendary enchantment\b)/' => 'If you control a God or Demigod or ',
        // Andúril, Flame of the West.
        '/(?<=\bcreate two tapped 1\/1 white Spirit creature tokens with flying\. )If that creature is legendary, instead create two of those tokens that are tapped and attacking\./' => 'If equipped creature is legendary, instead create two 1/1 white Spirit creature tokens with flying that are tapped and attacking.',
        // Dark Dabbling.
        '/(?<=, )also (?=regenerate each other creature you control\.)/' => '',
        // Angel of Jubilation, Yasharn, Implacable Earth: a line for each.
        '/^(Players can\'t )(pay life) or (sacrifice [^,.\n]+?)( to cast spells or activate abilities\.)$/m' => "$1$2$4\n$1$3$4",
        // Brothers Yamazaki.
        '/^If (there are exactly two permanents named CARDNAME on the battlefield, the "legend rule" doesn\'t apply to )them\.$/m' => 'As long as $1permanents with this name.',
        // Candles of Leng.
        '/(\bReveal the top card of your library\. If it)( has the same name as a card in your graveyard, )/' => '$1\'s a card with the same name as a card in your graveyard, ',
        // Captured by the Consulate.
        '/^(Whenever an opponent casts a spell), if it has a single target, change the target to enchanted creature if able\.$/m' => '$1 with a single target, change the target of that spell to enchanted creature.',
        // Captivating Glance: with two players, the opponent it clashed with.
        '/(, clash with an opponent\. If you win, [^.]+\. Otherwise, )that player(?= gains control of enchanted creature\.)/' => '$1an opponent',
        // The Incredible Hulk.
        '/(\bWhenever CARDNAME is dealt damage, put a \+1\/\+1 counter on (?:it|him|her)\. )If (?:it|he|she)\'s attacking, untap (?:it|him|her) and /' => '$1If CARDNAME is attacking, untap CARDNAME and ',
        // Champion of Lambholt: with two players, only what an opponent controls could block those.
        '/^Creatures with power less than CARDNAME\'s power can\'t block creatures you control\.$/m' => 'Creatures your opponents control with power less than CARDNAME\'s power can\'t block.',
        // Boros Battleshaper, Hustle // Bustle.
        '/\b([Tt]arget creature attacks) or blocks this (turn|combat) if able\b/' => '$1 this $2 if able and blocks this $2 if able',
        // Cloudstone Curio: another than the one that entered.
        '/^(Whenever a nonartifact permanent you control enters, you may return a)nother (permanent you control that shares a (?:card|permanent) type with )it (?=to its owner\'s hand\.$)/m' => '$1 $2THE OTHER THAT ',
        // Chandra's Phoenix: an ability for each way.
        '/^Whenever an opponent is dealt damage by (a red instant or sorcery spell you control) or by (a red planeswalker you control), ([^.\n]+\.)$/m' => "Whenever $1 deals damage to an opponent, $3\nWhenever $2 deals damage to an opponent, $3",
        // Coalition Victory.
        '/(?<=\bif )you control a land of each basic land type and a creature of each color\b/' => 'there are five basic land types among lands you control and there are five colors among creatures you control',
        // Palantír of Orthanc.
        '/(\bIf that player doesn\'t, )you (?=mill X cards, where X is )/' => '$1',
        // Combustible Gearhulk: with two players, that player is each opponent.
        '/(\bIf the player doesn\'t, )(?:you )?(mill three cards), then CARDNAME deals damage to that player equal to the total mana value of those cards\./' => '$1$2. CARDNAME deals damage to each opponent equal to the total mana value of the milled cards.',
        // Chandra, Chill of Compliance.
        '/(\bSurveil 1\. )If you put (a noncreature, nonland card) into your graveyard this way, put that card into your hand\./' => '$1Return $2 put into your graveyard this way to your hand.',
        // Corrupted Grafstone.
        '/\bChoose a color of a card in your graveyard\. Add one mana of (?:that|the chosen) color\./' => 'Add one mana of any color among cards in your graveyard.',
        // Cut Propulsion.
        '/\b(Target creature deals damage) to itself (equal to its power)\. If that creature has flying, it deals twice that much damage to itself instead\./' => '$1 $2 to itself. If it has flying, it deals damage equal to twice its power to itself instead.',
        // Crown of Convergence: the card is revealed all the time.
        '/(?<=^As long as the top card of your library is a creature card, creatures you control that share a color with )that card\b/m' => 'the top card of your library',
        '/(?<=: )Put the top card of your library on the bottom of your library\.(?<=^\{G\}\{W\}: Put the top card of your library on the bottom of your library\.)/m' => 'Reveal the top card of your library. Put that card on the bottom of your library.',
        // Dawn's Truce.
        '/(?<=If the gift was promised, permanents you control )also (?=gain )/' => '',
        // Duel for Dominance.
        '/(put a \+1\/\+1 counter on the )chosen (creature you control\. Then )the chosen creatures(?= fight each other)/' => '$1$2those creatures',
        // Embermouth Sentinel.
        '/(you may search your library for a basic land card, reveal it, then shuffle and put that card on top\. If you control a Dragon, )put that card onto the battlefield tapped instead\./' => '$1instead you may search your library for a basic land card, put it onto the battlefield tapped, then shuffle.',
        // Epic Experiment.
        '/\bThen put all cards exiled this way that weren\'t cast into your graveyard\.$/m' => 'Put the rest into your graveyard.',
        // Erratic Mutation.
        '/^Choose target creature\. (Reveal cards from the top of your library until you reveal a nonland card\. )That (?=creature gets \+X\/-X )/m' => '$1Target ',
        // Dakra Mystic.
        '/(?<=^\{U\}, \{T\}: Each player reveals the top card of their library\. )You may put the revealed cards into their owners\' graveyards\./m' => 'Then you may have each player mill a card.',
        // Edward Kenway.
        '/\bfor each tapped ([A-Z]\w+), ([A-Z]\w+), and\/or ([A-Z]\w+) you control\b/' => 'for each tapped permanent you control that\'s an $1, $2, or $3',
        // Essence Burn.
        '/\btarget (white|blue|black|red|green) or (white|blue|black|red|green) creature or planeswalker\b/' => 'target creature or planeswalker that\'s $1 or $2',
        // Dathon, His Heart Open.
        '/(?<=^Whenever you cast an enchantment spell, draw a card\. If it\'s a Saga) spell(?=,)/m' => '',
        // Elven Passage: the land that is found is the only one it can be about.
        '/(?<=: )(Search your library for a basic land card, put it onto the battlefield) tapped(, then shuffle\.) You may behold an Elf\. If you do, untap that land\./' => 'You may behold an Elf. If you do, $1$2 If you don\'t, $1 tapped$2',
        // Rev, Tithe Extractor.
        '/(?<=look at the top card of that player\'s library) and (?=exile it face down\.)/' => ', then ',
        // Dathon, Animation Module, Ichormoon Gauntlet: one kind of counter that it has.
        '/\bChoose a counter on (target (?:[^.,]+?))\. (?:Put an(?:other| additional) counter of that kind on (?:it|that permanent)|Give that permanent or player another counter of that kind)\./' => 'Put another counter of one kind already on $1 on it.',
        '/\bchoose a counter on (target (?:[^.,]+?))\. (?:Put an(?:other| additional) counter of that kind on (?:it|that permanent)|Give that permanent or player another counter of that kind)\./' => 'put another counter of one kind already on $1 on it.',
        // Aven Courier.
        '/\bchoose a counter on a permanent you control\. Put a counter of that kind on target permanent you control if it doesn\'t have a counter of that kind on it\./' => 'put a counter of a kind among permanents you control that it doesn\'t have on target permanent you control.',
        // Sulfuric Vortex, Flames of the Blood Hand.
        '/^If a player would gain life, that player gains no life instead\.$/m' => 'Players can\'t gain life.',
        '/\bIf that player(?: or that planeswalker\'s controller)? would gain life this turn, that player gains no life instead\./' => 'That player can\'t gain life this turn.',
        // Explosive Revelation.
        '/^Choose any target\. (Reveal cards from the top of your library until you reveal a nonland card\. CARDNAME deals damage equal to that card\'s mana value to )that permanent or player\. Put the nonland card /m' => '$1any target. Put that card ',
        // Fable of the Mirror-Breaker.
        '/\bYou may discard up to (\w+) cards\. If you do, draw that many cards\./' => 'Discard up to $1 cards, then draw that many cards.',
        // Garnet, Princess of Alexandria.
        '/\byou may remove a (\w+) counter from each of any number of (\w+) you control\. /' => 'remove up to one $1 counter from each $2 you control. ',
        // Evershrike.
        '/(?<=Return CARDNAME from your graveyard to the battlefield\. You may put an Aura card with mana value X or less from your hand onto the battlefield attached to )it\b/' => 'CARDNAME',
        // Gaea's Liege.
        '/(?<=: Target land becomes a Forest )until CARDNAME leaves the battlefield\./' => 'for as long as CARDNAME remains on the battlefield.',
        // Dawn Evangel.
        '/\bif an Aura you controlled was attached to it(?=, )/' => 'if it was enchanted by an Aura you control',
        // Dancing Sword.
        '/\b(you may have CARDNAME become an? [^.]*?\bartifact creature)( with [^.]+)?\. If you do, it isn\'t an Equipment\./' => "$1 that's no longer an Equipment$2.",
        // Keranos, God of Storms.
        '/(?<=\.)(?<! as you draw it\.) (?=Whenever you reveal an? (?:[\w ]+ )?card this way, )/' => "\n",
        // Judge Unworthy.
        '/^Choose (target attacking or blocking creature)\. (Scry \d+, then reveal the top card of your library\. CARDNAME deals damage equal to that card\'s mana value to )that creature\.$/m' => '$2$1.',
        // Kraul Harpooner.
        '/\bchoose (up to one target creature you don\'t control with flying)\. (CARDNAME gets [^.]+ until end of turn, where X is [^.,]+), then you may have CARDNAME fight that creature\./' => '$2. You may have CARDNAME fight $1.',
        // Kusari-Gama.
        '/(?<=deals that much damage to )each other creature defending player controls(?=\.)/' => 'each creature an opponent controls other than that creature',
        // Invert Polarity.
        '/^Choose target spell, then flip a coin\. (If you win the flip, gain control of )that spell( and you may choose new targets for it\.)/m' => 'Flip a coin. $1target spell$2',
        // Liege of the Tangle.
        '/\byou may choose any number of target lands you control and put an? (\w+) counter on each of them(?=\. Each of those lands is )/' => 'put a $1 counter on each of any number of target lands you control',
        // Life and Limb.
        '/^All Forests and all Saprolings are (1\/1 green )(Saproling creature)s and (Forest land)s in addition to their other types\.$/m' => "Each Forest is a $1$2 in addition to its other types.\nEach Saproling is a $1$3 in addition to its other types.",
        // Leyline Tyrant.
        '/\byou may pay any amount of (\{[WUBRGC]\})\. (When you do, (?:CARDNAME|it) deals )that much damage\b/' => 'you may pay {X} as $1. $2X damage',
        // Magitek Scythe.
        '/\byou may attach it to target creature you control\. If you do, that creature gains ([\w ]+?) until end of turn and must be blocked this turn if able\./' => 'attach it to up to one target creature you control. That creature gains $1 until end of turn and must be blocked this turn if able.',
        // Lost Isle Calling.
        '/^([^\n:"]*\bExile CARDNAME: [^\n]*\. If )it (had \w+ or more \w+ counters on it, )/m' => '$1CARDNAME $2',
        // Living Lore.
        '/(?<=^As CARDNAME enters, exile an instant or sorcery card from your graveyard\.\n)((?:.+\n)?.+\byou may cast )the exiled card\b/m' => '$1a card exiled with CARDNAME',
        // Lukka, Coppercoat Outcast.
        '/\bCreature cards exiled this way gain "You may cast CARDNAME from exile as long as you control a CARDNAME planeswalker\."/' => 'For as long as those cards remain exiled, you may cast creature spells from among them if you control a Lukka planeswalker.',
        // Liliana of the Dark Realms.
        '/^(\[[^\]\n]+\]: )(Target creature gets )(\+X\/\+X) or (-X\/-X)( until end of turn, where X is [^.\n]+\.)$/m' => "$1Choose one —\n• $2$3$5\n• $2$4$5",
        // Living Inferno.
        '/\bCARDNAME deals damage equal to its power (divided as you choose among any number of target creatures)\./' => 'CARDNAME deals X damage $1, where X is its power.',
        // Lolth, Spider Queen.
        '/\bWhenever an opponent is dealt combat damage by one or more creatures you control, /' => 'Whenever one or more creatures you control deal combat damage to a player, ',
        // Luxior, Giada's Gift.
        '/^Equipped permanent isn\'t a planeswalker and is a creature (in addition to its other types\.)$/m' => 'Equipped creature is a creature that\'s no longer a Planeswalker $1',
        // Mark for Death.
        '/^T(arget creature an opponent controls) (blocks this turn if able)\. Untap that creature\. Other creatures that player controls can\'t block this turn\./m' => 'Untap t$1. Each other creature that player controls can\'t block this turn. That creature $2.',
        // Meathook Massacre II.
        '/\breturn that card (?=under your control with )/' => 'return that card to the battlefield ',
        // Melira, the Living Cure.
        '/(?<=^Exile CARDNAME: Choose another target creature or artifact\. When )it\'s put into a graveyard this turn\b/m' => 'that permanent is put into a graveyard this turn',
        // Medomai's Prophecy.
        '/\bWhen you cast a spell with the chosen name for the first time this turn, /' => 'When you next cast a spell with the chosen name this turn, ',
        // Maelstrom Djinn (rule 702.63).
        '/\bput two time counters on it and it gains vanishing\./' => 'put two time counters on it. It gains vanishing.',
        // Lolth, Spider Queen: with two players that player is the opponent.
        '/\bif that player lost less than (\w+) life this turn, they lose life equal to the difference\b/' => 'if an opponent lost less than $1 life this turn, each opponent loses life equal to the difference',
        // Maximum Carnage: with two players there is nobody else to attack.
        '/\beach creature attacks each combat if able and attacks a player other than you if able\b/' => 'each creature attacks each combat if able',
        // Lethal Throwdown.
        '/, sacrifice a creature or sacrifice a modified creature\.\n(.*\bIf )the modified creature was sacrificed, /' => ", sacrifice a creature.\n$1the sacrificed creature was modified, ",
        // Lightning, Army of One.
        '/\bif a source would deal damage to that player or a permanent that player controls, it deals double that damage instead\./' => 'if a source would deal damage to an opponent or a permanent an opponent controls, it deals double that damage instead.',
        // Loot, the Anomaly.
        '/^If CARDNAME\'s power is negative, (?:it|he|she) assigns combat damage as though (?:its|his|her) power were positive\.$/m' => 'CARDNAME assigns combat damage as though its power were positive.',
        // Master Warcraft and Odric, Master Tactician: with two players the other one would.
        '/^You choose which creatures attack this turn\./m' => 'Each opponent lets you choose which creatures attack this turn.',
        '/^You choose which creatures block this (turn|combat) and how those creatures block\./m' => 'Each opponent lets you choose how creatures block this $1.',
        '/\byou choose which creatures block this (turn|combat) and how those creatures block\./' => 'each opponent lets you choose how creatures block this $1.',
        // Molten Disaster.
        '/^If CARDNAME was kicked, it has split second\.$/m' => 'Split second if kicked',
        // Molten Psyche.
        '/\b(Each player shuffles )the cards from (their hand into their library, then draws that many cards\.)(?:(\n)Metalcraft — (?=If ))?/' => '$1$2$3',
        // Moratorium Stone.
        '/\b(Exile target nonland card from a graveyard), all other cards from graveyards (with the same name as that card), and all permanents with that name\./' => '$1. Exile all cards with the same name as THE TARGET from all graveyards. Then exile all permanents $2.',
        // Monument to Perfection.
        '/\bfor a basic, Sphere, or Locus land card\b/' => 'for a basic land card, a Sphere card, or a Locus card',
        '/\bthere are (\w+) or more lands with different names among the basic, Sphere, and Locus lands you control\b/' => 'you control $1 or more lands that are basic, Sphere, or Locus with different names',
        // Nacatl War-Pride.
        '/^CARDNAME must be blocked by exactly one creature if able\.$/m' => "CARDNAME must be blocked if able.\nCARDNAME can't be blocked by more than one creature.",
        // Nahiri, the Unforgiving: with two players there is only one to attack.
        '/\bUntil your next turn, up to one (target creature attacks) a player (each combat if able)\./' => 'Up to one $1 $2 until your next turn.',
        '/(?<=with mana value less than )CARDNAME\'s loyalty\b/' => 'the number of loyalty counters on CARDNAME',
        // Lukka, Wayward Bonder.
        '/\bIf you do, draw a card\. (If an? \w+ card was discarded this way, draw )two cards instead\./' => 'If you do, draw a card. $1another card.',
        // Mjölnir, Hammer of Thor.
        '/^Double all damage equipped creature would deal\.$/m' => 'If equipped creature would deal damage, it deals double that damage instead.',
        '/^Equip worthy (?=\{)/m' => 'Equip legendary non-Villain red and/or white creature ',
        // Mindstorm Crown.
        '/\bdraw a card if (you had no cards in hand at the beginning of this turn)\. If you had a card in hand, /' => 'draw a card if $1. Otherwise, ',
        // Monk Class.
        '/\bFor as long as it remains exiled, it has "You may cast CARDNAME from exile as long as you\'ve cast another spell this turn\."/' => 'For as long as it remains exiled, you may cast it if you\'ve cast another spell this turn.',
        // Mitotic Manipulation.
        '/\bYou may put one of those cards onto the battlefield if it has the same name as a permanent\./' => 'You may put a card with the same name as a permanent from among them onto the battlefield.',
        // Mycosynth Lattice, Painter's Servant.
        '/^All cards that aren\'t on the battlefield, spells, and permanents are ([^.]+)\.$/m' => "All permanents are $1.\nOf all cards that aren't on the battlefield: they are $1.",
        '/^Players may spend mana as though it were mana of any color\.$/m' => 'Each player may spend mana as though it were mana of any color.',
        // Needle Drop.
        '/\bto any target that was dealt damage this turn\b/' => 'to any wounded target',
        // Nissa's Pilgrimage.
        '/^Search (your library for up to )(\w+)( [^.,]+)(, [^.]+)\. Then shuffle\.\nSpell mastery — If ([^.,]+), search \1(\w+)\3 instead of \2\.$/m' => 'If $5, search $1$6$3$4, then shuffle. Otherwise, search $1$2$3$4, then shuffle.',
        // Nissa's Triumph.
        '/\bSearch (your library for [^.]+)\. If ([^.,]+), instead search (your library for [^.]+)\. Reveal those cards, put them into your hand, then shuffle\./' => 'If $2, search $3, reveal those cards, put them into your hand, then shuffle. Otherwise, search $1, reveal those cards, put them into your hand, then shuffle.',
        // Patron of the Nezumi: a permanent is only on the battlefield.
        '/^(Whenever a permanent is put into (?:an opponent\'s|your) graveyard)(?=, )/m' => '$1 from the battlefield',
        // Relive the Past.
        '/\bReturn (up to one target [^.,]+ card), (up to one target [^.,]+ card), and (up to one target [^.,]+ card) from your graveyard to the battlefield\. They are (an? )?(\S+ [A-Z]\w+) creatures in addition to their other types\./' => 'Return $1 from your graveyard to the battlefield. Return $2 from your graveyard to the battlefield. Return $3 from your graveyard to the battlefield. Each of them is a $5 creature in addition to its other types.',
        // Realmbreaker, the Invasion Tree.
        '/\b([Tt]arget opponent mills \w+ cards\. Put an? \w+ card from )their (?=graveyard onto the battlefield )/' => '$1an opponent\'s ',
        // Rocco, Street Chef.
        '/^(Whenever [^,\n]+, )you (?=put a \+1\/\+1 counter on target creature\b)/m' => '$1',
        '/\beach player may play the card they exiled this way(?=\.)/' => 'each card\'s owner may play it',
        // Scheming Symmetry: with two players, both of them.
        '/^Choose two target players\. Each of them (?=searches )/m' => 'Choose target opponent. Each player ',
        // Selective Snare.
        '/\b(X target creatures) of the creature type of your choice(?= to )/' => '$1 that share a creature type',
        // Sage's Reverie.
        '/\b(Auras? you control) that(?:\'s|\'re| are) (?=attached to )/' => '$1 ',
        // Serpentine Spike.
        '/\bCARDNAME deals (\d+) damage to target creature, (\d+) damage to another target creature, and (\d+) damage to a third target creature\./' => 'CARDNAME deals $1 damage to target creature. CARDNAME deals $2 damage to another target creature. CARDNAME deals $3 damage to another target creature.',
        // Silvan Reveler.
        '/\bIf you discard a land card this way, put it from your graveyard onto the battlefield tapped\./' => 'Put a land card discarded this way onto the battlefield tapped.',
        // Turncoat Kunoichi.
        '/\bchoose (target creature an opponent controls)\. Exile that creature (until CARDNAME leaves the battlefield\. If CARDNAME\'s sneak cost was paid, instead exile )the chosen creature\./' => 'exile $1 $2that creature.',
        // Ugin, the Ineffable.
        '/\bExile the top card of your library face down and look at it\./' => 'Look at the top card of your library, then exile it face down.',
        // Vaan, Street Thief.
        '/^(Whenever one or more \w+, \w+, and\/or \w+ you control deal combat damage to a player, exile the top card of that player\'s library\. You may cast )it\./m' => '$1that card.',
        // Valgavoth's Onslaught.
        '/\b(Manifest dread) (X) times, then put (X \+1\/\+1 counters on each) of those creatures\./' => "Repeat the following process $2 times. $1.\nPut $3 creature put onto the battlefield this way.",
        // Vraska, the Silencer.
        '/(\. It\'s a Treasure artifact with [^,.]+?),? and it (loses all other card types\.)/' => '$1 and $2',
        // Way of the Mind Sculptor.
        '/^Whenever you activate a loyalty ability, if you removed (two or more loyalty counters to activate )it, /m' => 'Whenever you remove $1a loyalty ability, ',
        // World War Hulk.
        '/\bChoose (target creature you control)\. Until end of turn, double (?:the power and toughness of it|its power and toughness) and it gains (\w+)\./' => 'Double the power and toughness of $1 until end of turn. That creature gains $2 until end of turn.',
        // Blast of Genius, Riddle of Lightning.
        '/^Choose any target\. ([^\n]*\bCARDNAME deals damage equal to [^.\n]+) to that permanent or player\.$/m' => '$1 to any target.',
        // Airtight Alibi.
        '/^(When CARDNAME enters, untap enchanted creature\. )It (gains hexproof until end of turn\. )If it\'s suspected, it\'s( no longer suspected\.)$/m' => '$1Enchanted creature $2Enchanted creature is$3',
        // Doors of Durin.
        '/\bUntil your next turn, it gains (\w+) if (you control an? \w+) and (\w+) if (you control an? \w+)\./' => 'If $2, it gains $1 until your next turn. If $4, it gains $3 until your next turn.',
        // Brood Birthing.
        '/\b(create )(\w+)( [^.\n]+ creature token)s with (zq[a-p]{12})\. Otherwise, create one of those tokens\./' => '$1$2$3s with $4. Otherwise, create a$3 with $4.',
        // Hallowed Respite: it is still there, so whoever controls it now is under whose control it entered.
        '/(\bExile target nonlegendary creature, then return it to the battlefield under its owner\'s control\. )If it entered under your control, /' => '$1If you control it, ',
        // Chocobo Kick.
        '/^(Target creature you control deals damage equal to )((its power to target creature an opponent controls)\.) If CARDNAME was kicked, the creature you control deals twice that much damage instead\.$/m' => '$1$2 If CARDNAME was kicked, target creature you control deals damage equal to twice $3 instead.',
        // Deathmist Raptor.
        '/( you may return CARDNAME from your graveyard to the battlefield) face up or face down\./' => '$1. If you don\'t,$1 face down.',
        // Analyze the Pollen.
        '/^Search your library for (a basic land card)\. If evidence was collected, instead search your library for ([^.\n]+)\. Reveal that card, put it into your hand, then shuffle\.$/m' => 'If evidence was collected, search your library for $2, reveal it, put it into your hand, then shuffle. If CARDNAME wasn\'t kicked, search your library for $1, reveal it, put it into your hand, then shuffle.',
        // Aang's Journey.
        '/(?<=^|\n)(If CARDNAME was kicked, search [^.\n]+\.) Otherwise, (?=search )/' => '$1 If CARDNAME wasn\'t kicked, ',
        // Flood of Tears.
        '/(?<= )If you return (\w+ or more nontoken permanents) you control this way, /' => 'If $1 you controlled were returned this way, ',
        // Magus of the Abyss: whoever's upkeep it is chooses among their own.
        '/^At the beginning of each player\'s upkeep, destroy target (nonartifact creature) that player controls of their choice\. It can\'t be regenerated\.$/m' => "At the beginning of your upkeep, destroy target $1 you control. It can't be regenerated.\nAt the beginning of each opponent's upkeep, destroy target $1 an opponent controls of an opponent's choice. It can't be regenerated.",
        // Hibernation's End.
        '/^Whenever you pay CARDNAME\'s cumulative upkeep, /m' => 'Whenever CARDNAME\'s cumulative upkeep is paid, ',
        // Harness Infinity, Mordenkainen.
        '/\bExchange your hand and (graveyard|library), then shuffle\b/' => 'You exchange hand and $1. Shuffle your library',
        '/\bExchange your hand and (graveyard|library)\b/' => 'You exchange hand and $1',
        // Determined: it has left the stack once it is done.
        '/^Other s(pells you control can\'t be countered this turn)/' => 'S$1',
        // Aura Graft: there are no others.
        '/\btarget Aura that\'s attached to a permanent\b/' => 'target Aura',
        // Ashiok, Nightmare Weaver.
        '/\bExile all cards from all opponents\' hands and graveyards\b/' => 'Each opponent exiles their hand. Exile each opponent\'s graveyard',
        // Azog, Moria's Ruin.
        '/\. If it was under your control, /' => '. If you controlled it, ',
        // Aura Graft.
        '/\bAttach it to another permanent it can enchant\b/' => 'Attach it to another permanent',
        // Hustle.
        '/\b([Yy]ou may turn a )(creature you control face up)\b/' => '$1face-down $2',
        // Gandalf, Wandering Wizard.
        '/\bCARDNAME\'s owner shuffles (?:it|him|her) into their library and draws (\w+) cards\b/' => 'CARDNAME\'s owner shuffles it into their library. CARDNAME\'s owner draws $1 cards',
        // Fblthp, Impossibly Lost.
        '/\bCARDNAME\'s owner shuffles (?:him|her) into their library\b/' => 'CARDNAME\'s owner shuffles it into their library',
        // Display of Power.
        '/\b(any number of target instant )and\/(or sorcery spells)\b/' => '$1$2',
        // Haphazard Bombardment.
        '/\bif two or more permanents you don\'t control have an? (\w+) counter on them, destroy one of those permanents at random\b/' => 'if your opponents control two or more permanents with a $1 counter on them, destroy a permanent with a $1 counter on it an opponent controls chosen at random',
        // Atemsis, All-Seeing: all of them are.
        '/\bIf cards with at least (\w+) different mana values are revealed this way, /' => 'If there are $1 or more different mana values among cards in your hand, ',
        // Avatar Destiny.
        '/\b(Return CARDNAME to its owner\'s hand) and (up to one creature card milled this way to the battlefield under your control\.)/' => '$1. Return $2',
        // Dovescape: one for each of the two players.
        '/^Whenever a player casts (a noncreature spell, counter that spell\.) That player creates ([^\n]+)$/m' => "Whenever you cast $1 You create $2\nWhenever an opponent casts $1 That player creates $2",
        // Aurelia's Fury.
        '/\bPlayers dealt damage this way (can\'t cast [\w ]+ this turn)\./' => 'If you were dealt damage this way, you $1. If an opponent was dealt damage this way, each opponent $1.',
        // Kambal, Profiteering Mayor.
        '/^(Whenever one or more tokens your opponents control enter, for each )of them(, create a tapped token that\'s a copy of )it\b/m' => '$1permanent of that crowd$2that permanent',
        // Krenko's Buzzcrusher.
        '/\bfor each player, destroy up to one (nonbasic land) that player controls\. For each land destroyed this way, its controller may /' => 'for each player, choose up to one $1 that player controls. Destroy those lands. Each player who controlled a land destroyed this way may ',
        // Alexios, Deimos of Kosmos.
        '/^(CARDNAME attacks each combat if able), (can\'t be sacrificed), and (can\'t attack its owner)\.$/m' => "$1.\nCARDNAME $2.\nCARDNAME $3.",
        // Trepanation Blade: which creature, and where the cards go, may as well be said first.
        '/^(Whenever equipped creature attacks, defending player reveals cards from the top of their library until they reveal a land card)\. The creature (gets \+1\/\+0 until end of turn for each card revealed this way)\. That player puts the revealed cards into their graveyard\.$/m' => '$1, then puts all cards revealed this way into their graveyard. Equipped creature $2.',
        // Treacherous Urge.
        '/^(Target opponent reveals their hand\. You may) put (a creature card from it) onto (the battlefield under your control\.)/m' => '$1 choose $2. Put that card onto $3',
        // Thelon of Havenwood: where else.
        '/\b([Pp]ut an? \S+ counter on each [\w ]+?) on the battlefield(?=[.,])/' => '$1',
        // Volatile Arsonist: one of each, whichever there are.
        '/\b(deals \d+ damage to )each of (up to one target creature, up to one target player, and)\/or (up to one target planeswalker)\b/' => '$1$2 $3',
        // Widespread Brutality.
        '/^(Amass \w+ \d+), then the Army you amassed deals damage equal to its power to /m' => '$1, then CARDNAME deals damage equal to the amassed Army\'s power to ',
        // Zimone, All-Questioning.
        '/\b(you control a prime number of lands, create [^.]+?), then put that many (\+1\/\+1) counters on it\./' => '$1, then put a number of $2 counters on it equal to the number of lands you control.',
        // Vindictive Triumph: what it was exiled as is known.
        '/^(Exile target [^.]+\. If )that permanent\'s (mana value was \d+ or less, return )it (to the battlefield tapped under your control\.)/m' => '$1its $2the exiled card $3',
        // Peace in Our Time.
        '/\bIf they do, they can\'t attack this turn and you put\b/' => 'If they do, creatures they control can\'t attack this turn and you put',
        // Psychic Rebuttal.
        '/\byou may copy the spell countered this way\b/' => 'you may copy it',
        // Porphyry Nodes: chosen as it resolves, whether there is a tie or not.
        '/\b([Dd])estroy the creature with (?:the least power|power equal to the least power among creatures on the battlefield)\. It can\'t be regenerated\. If two or more creatures are tied for least power, you choose one of them\./' => 'choose a creature with power equal to the least power among creatures on the battlefield. Destroy it. It can\'t be regenerated.',
        // Madame Null, Power Broker: as many as life was paid.
        '/(\byou may pay life equal to its power\. If you do, put )that many (\+1\/\+1 counters on it\.)/' => '$1X $2',
        // Souls of the Faultless, a defender: the attacking player is an opponent.
        '/^(Whenever CARDNAME is dealt combat damage, you gain that much life and )attacking player( loses that much life\.)$/m' => '$1each opponent$2',
        // Ignorant Bliss.
        '/\b(Exile all cards from your hand face down\. At the beginning of the next end step, return )those cards( to your hand)/' => '$1each card exiled with CARDNAME$2',
        // Dead Reckoning: whether to is decided as the card is chosen.
        '/^You may put (target creature card) from (your graveyard) on top of your library\. If you do, (CARDNAME deals damage equal to that card\'s power to target creature\.)$/m' => 'Choose up to one $1 in $2. Put it on top of your library. $3',
        // Expel the Unworthy.
        '/^Choose (target creature)( with mana value \d+ or less)\. If CARDNAME was kicked, instead choose \1\. Exile the chosen creature, (then its controller gains life equal to its mana value)\.$/m' => 'Exile $1$2, $3. If CARDNAME was kicked, exile $1, $3 instead.',
        // Emergent Sequence.
        '/\bPut a (\+1\/\+1) counter on it for each land that entered the battlefield under your control this turn\./' => 'Put X $1 counters on it, where X is the number of lands that entered the battlefield under your control this turn.',
        // Kai Winn, Faithless Leader: whatever it is of.
        '/\b(activates an ability of a )source( with the chosen name)\b/' => '$1permanent$2',
        // Slime Against Humanity, which is no Ooze itself.
        '/\bthe total number of cards you own in exile and in your graveyard that are ([A-Z][a-z]+)s or are named CARDNAME\b/' => 'the number of $1 cards you own in exile and in your graveyard plus the number of cards named CARDNAME you own in exile and in your graveyard',
        // Searing Blaze: each of the two instead of its own.
        '/^(CARDNAME deals \w+ damage to target player or planeswalker) and (\w+ damage to target creature that player or that planeswalker\'s controller controls)\.\n(?:Landfall — )?(If you had a land enter the battlefield under your control this turn), CARDNAME deals (\w+ damage to that player or planeswalker) and (\w+ damage to that creature) instead\.$/mu' => '$1. $3, it deals $4 instead. CARDNAME deals $2. $3, it deals $5 instead.',
        // Furnace-Blessed Conqueror: which of the two is said first doesn't matter.
        '/\bPut X (\+1\/\+1) counters on that token, where X is the number of \1 counters on CARDNAME\. (Sacrifice that token at the beginning of the next end step\.)/' => '$2 Put X $1 counters on that token, where X is the number of $1 counters on CARDNAME.',
        // `Sacrifice a creature. Return up to X cards …, where X is the number of colors that creature was.`: the one that was sacrificed.
        '/^(Sacrifice a (creature)\. [^.]*\bwhere X is the number of colors )that creature was\b/m' => '$1the $2 sacrificed this way was',
        // Sadistic Shell Game.
        '/(\beach player chooses a creature you don\'t control\. Destroy )the chosen creatures\.$/m' => '$1each creature chosen this way.',
        // Etched Slith: which kind it is, is asked with how many.
        '/\byou may remove a counter from (another target permanent or opponent)\b/' => 'remove up to one counter from $1',
        // World Queller.
        '/(\byou may choose a card type\. If you do, each player sacrifices a permanent) of their choice of that type\./' => '$1 of the chosen type.',
        // Shah of Naar Isle: one after the other, and none after they stop.
        '/\beach opponent may draw up to three cards\./' => 'each opponent may draw a card. If they do, they may draw a card. If they do, they may draw a card.',
        // Foraging Wickermaw.
        '/(: )Add one mana of any color\. (CARDNAME becomes that color until end of turn\.)/' => '$1Choose a color. Add one mana of that color. $2',
        // Nine-Lives Familiar.
        '/\breturn it to the battlefield with one fewer (\w+) counter on it (at the beginning of the next end step)\./' => '$2, return it to the battlefield with X $1 counters on it, where X is the number of $1 counters on it minus 1.',
        // Wicked Slumber: of what was just tapped, whether it was one or both.
        '/\b(counter) on either of them\b/' => '$1 on a creature of that pair just now',
        // Toph, Hardheaded Teacher: one more counter for a Lesson.
        '/^Whenever you cast a spell, earthbend 1\. If that spell is a Lesson, put an additional \+1\/\+1 counter on that land\.$/m' => "Whenever you cast a non-Lesson spell, earthbend 1.\nWhenever you cast a Lesson spell, earthbend 2.",
        // Leyline of Combustion: both at once are one spell that targets.
        '/^Whenever you and\/or at least one permanent you control becomes (the target of a spell or ability an opponent controls, .+) to that player\.$/m' => 'Whenever you with all you control become $1 to each opponent.',
        // Zoyowa's Justice: whose it was is its owner.
        '/^(The owner of target [^.]+ shuffles it into their library\. )Then that player (discovers X, where X is its mana value\.)/m' => '$1Its owner $2',
        // Split the Party: whoever casts it chooses them.
        '/^Choose target player\. Return (half the creatures) they control to their owner\'s hand, rounded up\.$/m' => 'Target player returns $1 they control, rounded up of YOUR choice to their owner\'s hand.',
        // Fall of the Impostor.
        '/\b(Destroy|Exile) a creature with the greatest power among creatures (?:target opponent controls|your opponents control)\./' => 'Choose a creature with power equal to the greatest power among creatures your opponents control. $1 it.',
        // Thirsting Axe.
        '/^(At the beginning of your end step, if equipped creature didn\'t deal combat damage to a creature this turn, )sacrifice it\.$/m' => '$1sacrifice equipped creature.',
        // Verity Circle.
        '/^(Whenever [^,.]+ becomes tapped), if it isn\'t being declared as an attacker, /m' => '$1 without being declared as an attacker, ',
        // Curse of Shaken Faith.
        '/^Whenever enchanted player casts a spell other than the first spell they cast each turn or copies a spell, (.+) to them\.$/m' => "Whenever enchanted player casts a spell other than your first spell each turn, $1 to that player.\nWhenever enchanted player copies a spell, $1 to that player.",
        // The size of a token said in a sentence of its own.
        '/\b[Cc]reate a ((?:black|red|green|white|blue|colorless) [^.]*? token(?: named \w+ that\'s attacking)?)\. Its power is equal to ([^.]+?\'s power) and its toughness is equal to ([^.]+?\'s toughness)\./' => 'create an X/Y $1, where X is $2 and Y is $3.',
        '/\bChoose target permanent card in your graveyard\. If it has mana value 3 or less, you may put it onto the battlefield\. If you don\'t put it onto the battlefield, put it into your hand\./' => 'Return target permanent card from your graveyard to your hand. If it has mana value 3 or less, you may put it onto the battlefield instead.',
        '/^(Look at the top five cards of your library\. )You may put (any number of them into your hand and the rest into your graveyard\. You lose 3 life for each card )you (put into your hand this way\.)$/m' => '$1Put $2$3',
        '/\b(If CARDNAME was kicked, )(untap all Forests put onto the battlefield this way\. )They (become 3\/3 green creatures with haste that are still lands\.)$/m' => '$1those lands $3 $1untap those lands.',
        '/\b(Target creature gets \+2\/\+2 until end of turn\. )If it\'s paired with a creature, that creature also (gets \+2\/\+2 until end of turn\.)/' => '$1Each creature paired with that creature $2',
        // Two players: a creature of yours never attacks you.
        '/^Each creature that\'s enchanted by an Aura you control can\'t attack you or planeswalkers you control\.$/m' => 'Each creature an opponent controls that\'s enchanted by an Aura you control can\'t attack.',
        // Two players: whom creatures attack is their controller's opponent, or a planeswalker of theirs.
        '/\b([Tt]arget creature an opponent controls attacks|[Cc]reatures your opponents control attack) you (?=(?:this turn|each combat) if able\b)/' => '$1 their opponent ',
        '/\bUp to one target creature an opponent controls attacks CARDNAME during its controller\'s next turn if able\./' => 'Up to one target creature an opponent controls attacks CARDNAME each combat if able until your next turn.',
        '/\bDuring target opponent\'s next turn, creatures that player controls attack CARDNAME if able\./' => 'Creatures target opponent controls attack CARDNAME each combat if able until your next turn.',
        '/^All creatures attack enchanted creature\'s controller each combat if able\.$/m' => "As long as you control enchanted creature, creatures your opponents control attack their opponent each combat if able.\nAs long as an opponent controls enchanted creature, creatures you control attack their opponent each combat if able.",
        // Whoever exiled it may see it there; see FaceDown::seenInExile().
        '/(?<= face down)\. You may look at (?:it|that card|those cards) for as long as (?:it|they|those cards) remains? exiled\.(?! You may play\b)/' => ' SEEN.',
        '/(?<=\bAt the beginning of the next end step, )if any of those cards remain exiled, (?:put them into your graveyard(?=, then )|return them to their owners\' graveyards)/' => 'put all cards exiled with CARDNAME into their owners\' graveyards',
        '/(?<=\b[Tt]urn the exiled card face up\. )If it\'s a creature card, put it (?=onto\b)/' => 'If the exiled card is a creature card, put the exiled card ',
        '/(?<=\b[Tt]urn the exiled card face up\. )If it\'s a creature card, you lose life equal to its mana value\./' => 'If the exiled card is a creature card, you lose life equal to the exiled card\'s mana value.',
        // Each card goes to its owner's side.
        '/\bEach player turns face up all cards they own exiled with CARDNAME, then puts all permanent cards among them onto the battlefield\./' => 'Turn all cards exiled with CARDNAME face up. Each player puts all permanent cards they own exiled with CARDNAME onto the battlefield.',
        '/(?<=\bTurn all cards exiled with CARDNAME face up\. Counter all spells with )those names\./' => 'the same name as a card exiled with CARDNAME.',
        // It is no longer the exiled card once it is on the battlefield.
        '/\bYou may put the exiled card onto the battlefield if it\'s a creature card\. If you don\'t put it onto the battlefield, put it into its owner\'s hand\./' => 'If the exiled card is a creature card, you may put the exiled card onto the battlefield. Put the exiled card into its owner\'s hand.',
        // Two players: a team of one.
        '/\byour team controls\b/' => 'you control',
        '/\bif your team gained life\b/' => 'if you gained life',
        // Two players: what it blocks, or what blocks it, is always the opponent's.
        '/^(Whenever CARDNAME blocks or becomes blocked by a creature, )(CARDNAME deals \d+ damage to )that creature and (\d+ damage to )that creature\'s controller\.$/m' => '$1$2that creature. CARDNAME deals $3each opponent.',
        '/\b(reveals a card at random from their hand\. )If that card has the chosen name, (that player discards it)\b/' => '$1If it\'s a card with the chosen name, $2',
        // Two players: the target opponent is the only one.
        '/^(Target opponent reveals their hand\. You may choose [^.]+ from it\. )If you do, that player discards that card\. If you don\'t, that player (discards|loses) /m' => '$1That player discards that card. If no cards were discarded this way, each opponent $2 ',
        '/\b(you may have it deal damage equal to its power to target creature [^.]+)\. If you do, that creature deals damage equal to its power to CARDNAME\./' => '$1 and that creature deals damage equal to its power to CARDNAME.',
        '/\b(Then if there are (?:\w+) or more \w+ counters on )(?:it|CARDNAME), sacrifice (?:it|CARDNAME)\. If you do, /' => '$1CARDNAME, sacrifice CARDNAME, ',
        '/\. Then you may return any number of creatures that saddled (?:it|CARDNAME) this turn to their owner\'s hand\./' => '. Choose any number of creatures that saddled CARDNAME this turn. Return those creatures to their owner\'s hand.',
        // Said of the condition, not of what follows it.
        '/\bexile (that token) unless CARDNAME is your Ring-bearer\./' => 'if CARDNAME isn\'t your Ring-bearer, exile $1.',
        '/\bPut an? (\w+) counter on it if (you control an? [^.]+ other than that creature or CARDNAME)\./' => 'If $2, put a $1 counter on it.',
        '/\b(Create an? )(\w+ \w+ creature token) with power equal to that card\'s power and toughness equal to that card\'s toughness\./' => '$1X/Y $2, where X is that card\'s power and Y is that card\'s toughness.',
        '/\bDestroy up to three target creatures and\/or other planeswalkers\./' => 'Destroy up to three other target creatures and/or planeswalkers.',
        '/\bReturn each card put into a graveyard this way to the battlefield under your control\./' => 'Put all permanent cards put into a graveyard this way onto the battlefield under your control.',
        '/\bWhenever a land you control enters, you may pay (\{[^ ]+\}) if CARDNAME is attached to a creature you control\. If you do, create a token that\'s a copy of that creature\. If you didn\'t create a token this way, /' => 'Whenever a land you control enters, you may pay $1 if CARDNAME is attached to a creature you control. If you do, create a token that\'s a copy of enchanted creature. If you don\'t, ',
        '/\bThen if your library has no cards in it, exile CARDNAME and put (\w+ cards from your graveyard on top of your library in any order)\./' => 'Then if your library has no cards in it, exile CARDNAME. If your library has no cards in it, put $1.',
        '/^Each other creature you control has hexproof from each of its colors\.$/m' => "Each other white creature you control has hexproof from white.\nEach other blue creature you control has hexproof from blue.\nEach other black creature you control has hexproof from black.\nEach other red creature you control has hexproof from red.\nEach other green creature you control has hexproof from green.",
        '/\bLegendary creatures you control gain protection from each of that creature\'s colors until end of turn\./' => 'If it was white, legendary creatures you control gain protection from white until end of turn. If it was blue, legendary creatures you control gain protection from blue until end of turn. If it was black, legendary creatures you control gain protection from black until end of turn. If it was red, legendary creatures you control gain protection from red until end of turn. If it was green, legendary creatures you control gain protection from green until end of turn.',
        '/^As long as enchanted creature is face down, (?:it|enchanted creature) can\'t be turned face up\.$/m' => 'Enchanted creature can\'t be turned face up.',
        // Into a graveyard it is seen all the same.
        '/\b(Target player) puts the bottom card of their library into their graveyard\. If it\'s /' => '$1 reveals the bottom card of their library and puts it into their graveyard. If it\'s ',
        '/\bPut the bottom card of your library into your graveyard\. If it\'s (a creature card with power less than or equal to CARDNAME\'s power), put it onto the battlefield\./' => 'Reveal the bottom card of your library. Put it into your graveyard. If it\'s $1, put it onto the battlefield.',
        '/\bThen for each card you put on top of your library, you draw a card and you lose (\w+) life\./' => 'Draw a card for each card you put on top of your library this way. You lose $1 life for each card you put on top of your library this way.',
        '/\bChoose target spell\. Surveil 2, then counter the chosen spell unless its controller pays (\{\w+\} for each card in your graveyard)\./' => 'Surveil 2, then counter target spell unless its controller pays $1.',
        '/\ba card that shares a creature type with it from among them\b/' => 'a card that shares a creature type with CARDNAME from among them',
        '/^Each player may exile their hand and draw /m' => 'Each player may exile their hand. Each player who does draws ',
        '/\bReturn that card to the battlefield under its owner\'s control at the beginning of the next end step\. If it enters as a creature, it enters with an additional \+1\/\+1 counter on it\./' => 'At the beginning of the next end step, return that card to the battlefield under its owner\'s control with a +1/+1 counter on it if it\'s a creature. At the beginning of the next end step, return that card to the battlefield under its owner\'s control if it isn\'t a creature.',
        // The one that is left stays on top otherwise.
        '/^(Look at the top two cards of your library\. Manifest one of those cards), then put the other on the top or bottom of your library\.$/m' => '$1. You may put a card from among them on the bottom of your library.',
        '/^(You draw|Exile|[^\n]*?)\bIf seven or more \{E\} was paid this way, you may play cards you own exiled this way until the end of your next turn\.$/m' => '$1If seven or more {E} was paid this way, until the end of your next turn, you may play cards you own exiled this way.',
        // "Its" is the one that deals the damage, not the target.
        '/^(When(?:ever)? CARDNAME (?:attacks|blocks|becomes blocked|deals|dies|enters)\b[^.]*?, you may have (?:it|CARDNAME) deal damage equal to )its (?=power to (?:any |target ))/m' => '$1CARDNAME\'s ',
        // Breeches, the Blastmaker.
        '/\bflip a coin\. When you win the flip, (copy that spell\. You may choose new targets for the copy\.) When you lose the flip, /' => 'flip a coin. If you win the flip, $1 If you lose the flip, ',
        // Bruce Banner.
        // Gimli, Mournful Avenger.
        '/\. When this ability resolves for the (third) time this turn, /' => '. If this is the $1 time this ability has resolved this turn, when you do, ',
        // Scout's Warning.
        '/^The next creature card you play this turn can be played as though it had flash\./m' => 'The next creature spell you cast this turn can be cast as though it had flash.',
        // Ghostly Dancers.
        '/^(When CARDNAME enters, )(return an enchantment card from your graveyard to your hand) or (unlock a locked door of a Room you control\.)$/m' => "$1choose one —\n• $2.\n• $3",
        // Captain America, Living Legend.
        '/^Whenever a creature you control becomes tapped during your turn, if it\'s the first time that creature has become tapped this turn, /m' => 'Whenever a creature you control becomes tapped for the first time each turn, if it\'s your turn, ',
        // Spectral Searchlight, Valleymaker: with two players, one or the other.
        '/^(\{T\}[^:]*: )Choose a player\. That player adds (one mana of any color) they choose\.$/m' => "$1Choose one —\n• Add $2.\n• Each opponent adds $2 they choose.",
        '/^(\{T\}[^:]*: )Choose a player\. That player adds ((?:\{\w\})+)\.$/m' => "$1Choose one —\n• Add $2.\n• Each opponent adds $2.",
        // Grist, Voracious Larva.
        '/\b(Create an? [^.]+? creature token), then mill two cards\. Put a deathtouch counter on the token if a black card was milled this way\./' => '$1. Mill two cards. If a black card was milled this way, put a deathtouch counter on a creature of those just now.',
        // Goblin Charbelcher.
        '/\bIf the revealed (land) card was an? (Mountain), (?=CARDNAME deals double )/' => 'If a $2 card was revealed this way, ',
        // Stomping Slabs is read; Fire Lord Sozin.
        '/^(Whenever CARDNAME deals combat damage to a player, you may pay \{X\}\. When you do, put any number of target creature cards with total mana value X or less from )that player\'s graveyard /m' => '$1an opponent\'s graveyard ',
        // Creepy Puppeteer.
        '/^Whenever CARDNAME attacks, if you attacked with exactly one other creature this combat, you may have that creature\'s (base power and toughness) become /m' => 'Whenever CARDNAME attacks, if exactly one other creature is attacking, you may have each other attacking creature have $1 ',
        // Magma Pummeler.
        '/\bremove that many (\S+) counters from it\. When one or more counters are removed from CARDNAME this way, it deals that much damage to /' => 'remove that many $1 counters from CARDNAME. When you do, CARDNAME deals damage equal to the number of $1 counters removed this way to ',
        // Bronze Bombshell: whoever controls it is not its owner.
        '/^When a player other than CARDNAME\'s owner controls it, that player sacrifices it\. If the player does, CARDNAME deals (\d+) damage to the player\.$/m' => 'When you don\'t own CARDNAME, sacrifice CARDNAME. If you do, CARDNAME deals $1 damage to you.',
        // `Mill three cards. You lose life equal to the total mana value of those cards.`
        '/\b([Mm]ill (?:\w+|X) cards(?:, where X is [^,.]+)?(?:,? and |\. )[^.]*?\b(?:total|greatest) mana value (?:of|among) )those cards\b/' => '$1cards milled this way',
        '/\b((?:total|greatest) (?:mana value|power) (?:of|among) )the (?=cards (?:milled|exiled|revealed|discarded) this way)/' => '$1',
        '/\b([Pp]ut (?:one|two|three) of (?:them|those cards) into your hand and )exile the rest\b/' => '$1the rest into exile',
        // Plunge into Darkness.
        '/\bPay any amount of life, then look at that many cards from the top of your library\./' => 'You may pay X life. If you do, look at the top X cards of your library.',
        // Palantír of Orthanc.
        '/\b(If that player doesn\'t, mill X cards, where X is [^,.]+), and that player loses /' => '$1. That player loses ',
        // Pale Wayfarer.
        '/\bTarget creature gains protection from the color of its controller\'s choice until end of turn\./' => 'Choose target creature. Its controller chooses a color. That creature gains protection from the chosen color until end of turn.',
        // Farsight Ritual: what is done with them is the same either way.
        '/\bLook at the top four cards of your library\. If CARDNAME was bargained, look at the top eight cards of your library instead\. (Put two of them into your hand and the rest on the bottom of your library in a random order\.)/' => "If CARDNAME was bargained, look at the top eight cards of your library. $1\nIf CARDNAME wasn't bargained, look at the top four cards of your library. $1",
        // Once and Future.
        '/^(Return target card from your graveyard to your hand\.) Put (up to one other target card) from your graveyard on top of your library\. Exile CARDNAME\.\n(?:Adamant — )?If at least three green mana was spent to cast CARDNAME, instead return those cards to your hand and exile CARDNAME\.$/m' => "$1 Choose $2 in your graveyard. If at least three green mana was spent to cast CARDNAME, return that card to your hand. Otherwise, put that card on top of your library.\nExile CARDNAME.",
        // Talent of the Telepath.
        '/(?<=\. )(You may cast an instant or sorcery spell from among them without paying its mana cost\.) (Then that player puts the rest into their graveyard\.)\n(?:Spell mastery — )?If ([^,\n]+), you may cast up to two instant and\/or sorcery spells from among the revealed cards instead of one\.$/m' => 'If $3, you may cast up to two instant and/or sorcery spells from among them without paying their mana costs. Otherwise, you may cast an instant or sorcery spell from among them without paying its mana cost. $2',
        // Faith's Shield.
        '/^(Target permanent you control gains protection from the color of your choice until end of turn\.)\n(?:Fateful hour — )?If you have 5 or less life, instead you and each permanent you control gain protection from the color of your choice until end of turn\.$/m' => '$1 If you have 5 or less life, each other permanent you control gains protection from that color until end of turn. If you have 5 or less life, you gain protection from the chosen color until end of turn.',
        // Caravan Vigil.
        '/^(Search your library for a basic land card, reveal it, )put it into your hand, then shuffle\.\n(?:Morbid — )?You may put that card onto the battlefield instead of putting it into your hand if ([^.\n]+)\.$/m' => 'If $2, search your library for a basic land card, reveal it, put it onto the battlefield or into your hand, then shuffle. Otherwise, search your library for a basic land card, reveal it, put it into your hand, then shuffle.',
        // Mercurial Transformation, and Alacrian Armory, whose target is one or the other.
        '/^Until end of turn, (target nonland permanent loses all abilities and becomes) your choice of (a [^.]+?) or (a [^.]+)\.$/m' => "Choose one —\n• Until end of turn, $1 $2.\n• Until end of turn, $1 $3.",
        '/\bchoose up to one target Mount or Vehicle you control\. Until end of turn, that permanent becomes saddled if it\'s a Mount and becomes an artifact creature if it\'s a Vehicle\./' => "choose one —\n• Up to one target Mount you control becomes saddled until end of turn.\n• Up to one target Vehicle you control becomes an artifact creature until end of turn.",
        // Spikeshell Harrier, whose effect asks for the rest itself.
        "/\bIf that opponent's speed is greater than each other player's speed, reduce that opponent's speed by 1\. This effect can't reduce their speed below 1\./" => 'Its controller slows down.',
        // Ambitious Augmenter.
        "/\b(create an? [^.\"]+ token), then put CARDNAME's counters on (?:that token|a creature of those just now)\./" => '$1, then put its counters on a creature of those just now.',
        // Paranormal Analyst.
        '/^(Whenever you manifest dread), put a card you put into your graveyard this way into your hand\.$/m' => '$1, look at your graveyard. Put a card of that crowd from among them into your hand.',
        // Scarlet Spider, Ben Reilly.
        '/\bIf CARDNAME was ([^,.\n]+), (?:it|he|she) (enters with X \S+ counters on )(?:it|him|her), where /' => 'CARDNAME $2it if it was $1, where ',
        // Sunforger.
        '/\b(Search your library for an? [^."]+? card(?: with [^."]+?)?) and cast that card without paying its mana cost\. Then shuffle\./' => '$1 and exile it. You may cast that card without paying its mana cost. Then shuffle.',
        // Coiling Rebirth: what is asked of the creature first.
        '/\bThen if the gift was promised and (that creature [^,.]+), /' => 'If $1 and CARDNAME was kicked at all, ',
        // Blood Spatter Analysis, said as other cards say it.
        '/\bThen sacrifice (?:it|CARDNAME) if (?:it|CARDNAME) has (\w+ or more \S+) counters on it\./' => 'Then if there are $1 counters on CARDNAME, sacrifice CARDNAME.',
        // Spoils of the Vault.
        '/, then put that card into your hand\. Exile all other cards revealed this way, and you lose 1 life for each of the exiled cards\./' => '. Put that card into your hand and the rest into exile. You lose 1 life for each card exiled this way.',
        // Dáin Ironfoot.
        '/^((?:When|Whenever) [^\n]*?\bcreate an? [^\n]*?\bEquipment[^\n]*? token[^\n]*)\. When you do, attach it to (target creature you control)\.$/m' => '$1. When you do, attach an Equipment of those just now to $2.',
        // Imperial Mask: with two players nobody has teammates.
        "/^When CARDNAME enters, if it's not a token, each of your teammates creates a token that's a copy of CARDNAME\.\n?/m" => '',
        // Kuldotha Flamefiend: divided once the artifact is gone.
        '/\b(you may sacrifice an? [^.]+\. )If you do, (CARDNAME deals \d+ damage divided as you choose among )/' => '$1When you do, $2',
        // Tomik, Distinguished Advokist.
        "/^Lands on the battlefield and land cards in graveyards (can't be the targets of spells or abilities your opponents control\.)$/m" => "Lands $1\nLand cards in graveyards $1",
        // Rise and Shine.
        '/\bPut (\w+ \+1\/\+1 counters) on each artifact that became a creature this way\./' => 'Put $1 on that artifact.',
        // Hew the Entwood: an artifact land goes with the lands.
        '/\bChoose any number of artifact and\/or land cards revealed this way\. Put all nonland cards chosen this way onto the battlefield, then put all land cards chosen this way onto the battlefield tapped, then put the rest /' => 'You may put any number of nonland artifact cards from among them onto the battlefield. Then you may put any number of land cards from among them onto the battlefield tapped. Put the rest ',
        // Glimpse of Tomorrow.
        '/\b(Shuffle all permanents you own into your library), then reveal that many cards from the top of your library\./' => '$1, then reveal the top X cards of your library, where X is the number of cards shuffled into your library this way.',
        // Mass Polymorph; Synthetic Destiny.
        '/\b(Exile all creatures you control, then reveal cards from the top of your library until you reveal) that many creature cards\./' => '$1 X creature cards, where X is the number of creatures exiled this way.',
        '/\b(Exile all creatures you control\. At the beginning of the next end step, reveal cards from the top of your library until you reveal) that many( creature cards, [^.]+)\./' => '$1 X$2, where X is the number of creatures exiled this way.',
        '/\bPut all non-Aura permanent cards revealed this way onto the battlefield, then do the same for Aura cards, then put the rest /' => 'Put all non-Aura permanent cards from among them onto the battlefield. Put all Aura cards from among them onto the battlefield. Put the rest ',
        // Explore the Vastlands.
        '/\b(Each player looks at the top five cards of their library) and (?:may )?reveals? (a land card and\/or an instant or sorcery card from among them)\. Each player puts the cards they revealed this way into their hand and the rest on the bottom /' => '$1, may reveal $2 and put them into their hand, then puts the rest on the bottom ',
        // Warp World.
        '/\bEach player shuffles all permanents they own into their library, then reveals that many cards from the top of their library\. Each player puts all artifact, creature, and land cards revealed this way onto the battlefield, then does the same for enchantment cards, then puts all cards revealed this way that weren\'t put onto the battlefield on the bottom of their library\./' => 'Each player shuffles all permanents they own into their library, then reveals the top X cards of their library, where X is the number of cards shuffled into their library this way, puts all artifact, creature, and land cards revealed this way onto the battlefield, puts all enchantment cards revealed this way onto the battlefield, then puts the rest on the bottom of their library in any order.',
        // Over the Top.
        '/\bEach player reveals a number of cards from the top of their library equal to (the number of [^,.]+), puts all permanent cards they revealed this way onto the battlefield, and puts the rest into their graveyard\./' => 'Each player reveals the top X cards of their library, where X is $1, puts all permanent cards revealed this way onto the battlefield, then puts the rest into their graveyard.',
        // Shape Anew.
        "/\bThe controller of target artifact sacrifices it, then reveals cards from the top of their library until they reveal an artifact card\. That player puts that card onto the battlefield, then shuffles all other cards revealed this way into their library\./" => "Target artifact's controller sacrifices it. Its controller reveals cards from the top of their library until they reveal an artifact card, puts that card onto the battlefield, then shuffles.",
        // Reweave.
        '/\bIf the player does, they reveal cards from the top of their library until they reveal a permanent card that shares a card type with the sacrificed permanent, put that card onto the battlefield, then shuffle\./' => 'Its controller reveals cards from the top of their library until they reveal a permanent card that shares a card type with that permanent, puts that card onto the battlefield, then shuffles.',
        '/\bChoose (target card exiled with CARDNAME)\. You may cast that card (this turn)/' => 'You may cast $1 $2',
        '/\bChoose (a [^.]+? card) exiled with CARDNAME (with mana value X)\. CARDNAME becomes a copy of that card\./' => 'CARDNAME becomes a copy of $1 $2 exiled with CARDNAME.',
        '/^(Whenever an enchantment you control enters, create a 2\/2 white Cat creature token\. If that enchantment is an Aura, you may attach )it to the token\.$/m' => '$1that enchantment to a creature of those just now.',
        '/^(Reveal the top X cards of your library\. Put all land cards from among them onto the battlefield tapped [^\n]+\n(?:Spell mastery — )?[^\n]+), untap those lands\.$/m' => '$1, untap each land put onto the battlefield this way.',
        '/\bWhenever (an? [^.,"]*?creature you control) attacks or enters attacking, /' => 'Whenever $1 attacks or an attacking creature you control enters, ',
        '/^(Whenever )a land\'s ability causes you to add one or more (mana of the chosen color, add an additional one mana of that color\.)$/m' => '$1you tap a land for $2',
        '/\bReveal a card from your hand or the top card of your library\. If you reveal a creature card this way, put it onto the battlefield\./' => 'You may put a creature card from your hand onto the battlefield. If you don\'t, reveal the top card of your library. If it\'s a creature card, put it onto the battlefield.',
        '/(?<=\bDistribute three \+1\/\+1 counters among )one, two, or three (?=creatures you control\b)/' => 'any number of ',
        '/^(At the beginning of your upkeep, exile )CARDNAME, (all creatures and planeswalkers with mana value less than or equal to the number of void counters on )it, and (all creature and planeswalker cards) in graveyards (with mana value less than or equal to the number of void counters on )it\.$/m' => '$1$2CARDNAME, exile $3 $4CARDNAME from all graveyards, then exile CARDNAME.',
        '/\b(any number of target opponents each discard a card\. )For each of those opponents who (didn\'t discard an? [^,.]+?), /' => '$1If that player $2 this way, ',
        '/(?<=\bIf it\'s a creature, it )also (?=has base power and toughness )/' => '',
        '/\b(from your hand onto the battlefield face down\. )They\'re (\d+\/\d+ artifact creatures)\./' => '$1They become $2.',
        '/^If a card would be put into enchanted player\'s graveyard from anywhere, instead that card is revealed and put on the bottom of that player\'s library\.$/m' => 'If a card would be put into enchanted player\'s graveyard from anywhere, put it on the bottom of its owner\'s library instead.',
        '/\b(that player gains control of CARDNAME\. If they do, )you draw that many cards, create that many tapped Treasure tokens, then lose that much life\./' => 'that player gains control of CARDNAME. If an opponent controls CARDNAME, you draw X cards, create X tapped Treasure tokens, then lose X life, where X is the amount of damage dealt.',
        '/\byou may reveal your hand\. If you do, you win the game if (you own [^.]+)\./' => 'you may reveal your hand. If you do, if $1, you win the game.',
        '/\bThen you may exile (a creature or planeswalker card) from each graveyard\./' => 'Then you may exile $1 from your graveyard. You may exile $1 from an opponent\'s graveyard.',
        // Last Light of Durin's Day.
        '/(\. )If it has ([\w ]+ counters) on it, sacrifice it\. If you do, /' => '$1If CARDNAME has $2 on it, sacrifice CARDNAME. If you sacrificed a permanent this way, ',
        // Thief of Existence: it is still a spell then.
        '/(\bWhen you cast CARDNAME, [^"]+\. If you do, )CARDNAME (?=gains )/' => '$1that spell ',
        // Jacob Frye.
        '/(\bexile up to one target [^.]+ from your graveyard\. (?:If you do, |Then )copy )it(?=\. You may cast the copy\.)/' => '$1that card',
        // Conspiracy Theorist, Frantic Scapegoat.
        '/^(Whenever you discard one or more nonland cards, you may exile )one of them (from your graveyard\. If you do, you may cast )it (?=this turn\.)/m' => '$1a nonland card of that crowd $2that card ',
        '/^(Whenever one or more other creatures you control enter, [^.\n]*you may suspect )one of the other creatures\./m' => '$1a creature of that crowd.',
        // Meticulous Excavation.
        '/(\binstead exile it, then return )that card (?=to its owner\'s hand\.)/' => '$1the exiled card ',
        // Memory Jar, Magus of the Jar.
        '/(\bAt the beginning of the next end step, each player discards their hand) and returns to their hand each card they exiled this way\./' => '$1, then put all cards exiled with CARDNAME into their owners\' hands.',
        // Breath of Fury.
        '/^(When enchanted creature deals combat damage to a player, )sacrifice it and (attach CARDNAME to a creature you control\. )If you do, /m' => '$1sacrifice that creature. If you sacrificed a creature this way, $2If CARDNAME is attached to a creature, ',
        // Coveted Falcon: with two players, the target is that opponent.
        '/(, )target opponent (gains control of any number of target permanents you control\. )Draw a card for each one they gained control of this way\./' => '$1choose target opponent. An opponent $2For each permanent they gained control of this way, draw a card.',
        // Press the Enemy.
        '/(\bReturn target [^.]+ to its owner\'s hand\. You may cast an instant or sorcery spell with )equal or lesser mana value (from your hand without paying its mana cost)\./' => '$1mana value X or less $2, where X is that object\'s mana value.',
        // Hazoret's Undying Fury.
        '/\bShuffle your library, then exile the top (\w+) cards\./' => 'Shuffle your library. Exile the top $1 cards of your library.',
        // Curse of Echoes: with two players, whoever is not enchanted.
        '/^(Whenever enchanted player casts [^,]+, )each other player (may copy that spell and may choose new targets for )the copy they control\.$/m' => '$1each player other than enchanted player $2that copy.',
        // Infernal Tutor.
        '/\bReveal a card from your hand\. (Search your library for a card with the same name as )that card\b/' => 'Reveal a card from your hand. $1the revealed card',
        // Recursive Recruitment.
        '/\bput a \+1\/\+1 counter on each of them for (?:each|every) (\w+ cards in your graveyard)\./' => 'put X +1/+1 counters on each of them, where X is the number of $1.',
        // Incriminate: nobody but that player controls either of them.
        '/\bThat player sacrifices one of them of their choice\./' => 'Each player sacrifices a creature of that pair just now.',
        // Rona, Tolarian Obliterator.
        "/\\b(exiles a card from their hand at random\\. )(?=If it's a land card, you may )/" => '$1Take the exiled cards. ',
        // Oblivion Sower.
        '/\b(target opponent exiles the top \w+ cards of their library), then you (may put any number of land cards )that player owns from exile (onto the battlefield under your control)\./' => '$1. Take the cards they own from exile. You $2from among them $3.',
        // Crystalline Giant; see CounterText.
        '/\bchoose a kind of counter at random that CARDNAME doesn\'t have on it from among ([^.]+)\. Put a counter of that kind on CARDNAME\./' => 'put a missing counter at random from among $1 on CARDNAME.',
        // Cherished Hatchling: the two are said the other way round.
        '/\byou may cast (\w+ spells) this turn as though they had flash, and (whenever you cast an? \w+ spell this turn, )it (gains .+)$/m' => '$2that spell $3 You may cast $1 this turn as though they had flash.',
        // Arena: what is chosen is tapped, and fights.
        '/\bTap (target creature you control and target creature of an opponent\'s choice they control)\. Those creatures fight each other\./' => 'Choose $1. Tap those creatures. Then those creatures fight each other.',
        // Vhati il-Dal.
        '/^(\{T\}: )Until end of turn, (target creature has base )(power \d+) or (base )(toughness \d+)\.$/m' => "$1Choose one —\n• Until end of turn, $2$3.\n• Until end of turn, $2$5.",
        // `during their turn`: of two players, whose turn it is not.
        '/^(Whenever an opponent casts a spell) during their turn, /m' => '$1, if it\'s not your turn, ',
        '/^(Whenever an opponent casts a spell, if it\'s not your turn, )they can\'t attack you /m' => '$1creatures can\'t attack you ',
        // Uvilda, Dean of Perfection.
        '/\bexile the top card of each opponent\'s library\. Until end of turn, you may cast spells from among those exiled cards, and you may spend mana as though it were mana of any color to cast those spells\./' => 'each opponent exiles the top card of their library. Until end of turn, you may cast that card, and you may spend mana as though it were mana of any color to cast it.',
        // Viewpoint Synchronization.
        '/\b(Search your library for up to three [^.]+? cards) and reveal them\. Put two of them onto the battlefield tapped and the other into your hand, then shuffle\./' => '$1, reveal them, put two onto the battlefield tapped and the other into your hand, then shuffle.',
        // Void: more than that no card costs.
        '/^Choose a number\. (Destroy all artifacts and creatures with mana value equal to )that number\. (Then target player reveals their hand and discards all nonland cards with mana value equal to )the number\./m' => 'Choose a number between 0 and 20. $1the chosen number. $2the chosen number.',
        // Thought Hemorrhage.
        '/(?<=\. )(CARDNAME deals )3 (damage to that player )for each card with the chosen name revealed this way\./' => '$1$2equal to three times the number of cards with the chosen name revealed this way.',
        // From any graveyard is from a graveyard.
        '/\b([Pp]ut an? [\w ]*?card from )any graveyard (onto the battlefield under your control\b)/' => '$1a graveyard $2',
        // The Eagles Are Coming!
        '/\bChoose (target creature you own)\. If (CARDNAME|this spell) was kicked, instead choose (any number of target creatures you own)\. Return each chosen creature to your hand\./' => 'Return $1 to your hand. If $2 was kicked, instead return $3 to your hand.',
        // Too Evil to Stay Dead.
        '/\bChoose (target creature card in your graveyard)( with mana value \d+ or less)\. If (CARDNAME|this spell) was cast using teamwork, instead choose target creature card in your graveyard\. Return the chosen card to the battlefield\./' => 'Return target creature card$2 from your graveyard to the battlefield. If $3 was cast using teamwork, instead return target creature card from your graveyard to the battlefield.',
        // The Fall of Kroog.
        '/\bChoose target opponent\. (Destroy target land) that player controls\. (CARDNAME deals \d+ damage to) that player (and \d+ damage to each creature) they control\./' => '$1 an opponent controls. $2 target opponent $3 your opponents control.',
        // The Last Ronin's Technique.
        '/(?<=^|\n)Create (\w+ [^.\n]+? creature tokens)\. If (CARDNAME|this spell)\'s sneak cost was paid, they enter tapped and attacking\./' => 'If $2\'s sneak cost was paid, create $1 that are tapped and attacking. Otherwise, create $1.',
        // The Last Agni Kai.
        '/\bIf the creature the opponent controls is dealt excess damage this way, add that much (\{\w\})\./' => 'Add an amount of $1 equal to the excess damage dealt this way.',
        // The Misty Mountains Cold.
        '/\bCreate (a Treasure token)\. Then (if you control \w+ or more Treasures, )sacrifice CARDNAME\. If you do, (create )/' => 'Create $1. Then $2sacrifice CARDNAME and $3',
        // The Neutrinos: more than one, under one name.
        '/(?<!other than )\bCARDNAME get (?=[+-]\d)/' => 'CARDNAME gets ',
        '/\bWhenever CARDNAME attack, /' => 'Whenever CARDNAME attacks, ',
        // Teferi, Temporal Pilgrim.
        '/\bTarget opponent chooses a permanent they control and returns it to its owner\'s hand\. Then they shuffle each nonland permanent they control into its owner\'s library\./' => 'Target opponent returns a permanent they control to its owner\'s hand. Shuffle all nonland permanents that player controls into their owners\' libraries.',
        // Teferi, Who Slows the Sunset.
        '/(?<=^|\n)You draw a card during each opponent\'s draw step\./' => 'At the beginning of each opponent\'s draw step, you draw a card.',
        // Stargaze.
        '/\bLook at twice X cards from the top of your library\./' => 'Look at the top twice X cards of your library.',
        // Soul Ransom: only an opponent of its controller activates it.
        '/^(Discard two cards: CARDNAME\'s controller sacrifices it), then draws two cards\. (?=Only your opponents may activate this ability\.$)/m' => '$1. Each opponent draws two cards. ',
        // Savage Summoning.
        '/\b(The next creature spell you cast this turn can be cast as though it had flash\.) That spell can\'t be countered\. That (creature enters with an additional \+1\/\+1 counter on it)\./' => '$1 The next creature spell you cast this turn can\'t be countered. When you next cast a creature spell this turn, that $2.',
        // Saw.
        '/^(Whenever equipped creature attacks, you may sacrifice a permanent other than )that creature or CARDNAME(?=\.)/m' => '$1equipped creature or CARDNAME',
        // Pure Intentions: each of those cards, one by one.
        '/^(Whenever a spell or ability an opponent controls causes you to discard )cards( this turn, return )those cards from your graveyard to your hand\.$/m' => '$1a card$2that card to your hand.',
        // From Father to Son.
        '/^Search your library for an? ([\w ]+ card), reveal it, and put it into your hand\. If CARDNAME was cast from a graveyard, put that card onto the battlefield instead\. Then shuffle\.$/m' => 'If CARDNAME was cast from a graveyard, search your library for a $1, put it onto the battlefield, then shuffle. Otherwise, search your library for a $1, reveal it, put it into your hand, then shuffle.',
        // Flame-Kin War Scout.
        '/(?<=, sacrifice CARDNAME\. )If a permanent was sacrificed this way, /' => 'If you do, ',
        // Eventide's Shadow.
        '/\bYou draw cards and lose life equal to ([^,.\n]+)\.$/m' => 'You draw cards equal to $1 and you lose life equal to $1.',
        // Surge of Salvation.
        '/^You and permanents you control gain (hexproof until end of turn\.)/m' => 'You gain $1 Permanents you control gain $1',
        // Summon: Choco/Mog: the name of what a chapter does.
        '/^([IVX, ]+ — )[A-Z][\w\' ]*! — /mu' => '$1',
        // The Kami War.
        '/(\bReturn that card to your hand\. [^.\n]+, where X is )the mana value of that card\./' => '$1that card\'s mana value.',
        // Viv Vision.
        '/^(?:[A-Z][\w ]+ — )?(Whenever CARDNAME attacks, draw a card if )(?:its|his|her)(?= power is )/mu' => '$1its',
        // The Notary Hobbits; Tom, Bert, and William: cards that speak of themselves as several.
        '/^When CARDNAME enter, if they\'re not a token, create (two tokens that are copies of) them,/m' => 'When CARDNAME enters, if it\'s not a token, create $1 it,',
        '/^When CARDNAME die, if they were a creature, return them to the battlefield\. They\'re (an artifact\.)/m' => 'When CARDNAME dies, if it was a creature, return it to the battlefield. It\'s $1',
        // Tolsimir, Midnight's Light.
        '/^(Whenever a Wolf you control attacks, [^\n]+ blocks that )Wolf\b/m' => '$1creature',
        // Unlucky Cabbage Merchant: at the bottom of what is then shuffled.
        '/(\bsearch your library for a basic land card) and (put it onto the battlefield tapped)\. If you search your library this way, put CARDNAME on the bottom of its owner\'s library, then shuffle\./' => '$1, $2, then shuffle. If you do, shuffle CARDNAME into its owner\'s library.',
        // Well of Lost Dreams.
        '/\b(you may pay \{X\}), where X is less than or equal to (the amount of life you gained)\. (If you do, draw X cards\.)/' => '$1. $3 X can\'t be greater than $2.',
        // Tide of War.
        '/\beach (block(?:ing|ed)) creature is sacrificed by its controller\./' => 'each player sacrifices all $1 creatures they control.',
        // Vraska, Swarm's Eminence.
        '/^(Whenever a creature you control with deathtouch deals damage to )a player or planeswalker, ([^\n]+)$/m' => "$1a player, $2\n$1a planeswalker, $2",
        // Nissa's Revelation.
        '/\b(If it\'s a creature card, )you (draw cards equal to its power) and (you gain life equal to its toughness\.)/' => '$1$2. $1$3',
        // Sapling of Colfenor.
        '/\b(If it\'s a creature card, )(you gain life equal to )that card\'s (toughness), (lose life equal to its power), then (put it into your hand\.)/' => '$1$2its $3. $1you $4. $1$5',
        // Pharika's Spawn.
        '/^(CARDNAME escapes with [^.]+ on it\.) When it enters this way, /m' => "$1\nWhen CARDNAME enters, if CARDNAME escaped, ",
        // Sheoldred's Restoration.
        '/(\bIf CARDNAME was kicked, you gain )(life equal to that card\'s mana value)\. Otherwise, you lose that much life\./' => '$1$2. If CARDNAME wasn\'t kicked, you lose $2.',
        // Saffi Eriksdotter.
        '/(\bWhen target creature is put into your graveyard )(this turn, return that card to the battlefield\.)/' => '$1from the battlefield $2',
        // Shirei, Shizo's Caretaker.
        '/ (you may return that card to the battlefield) (at the beginning of the next end step)( if CARDNAME is still on the battlefield\.)/' => ' $2, $1$3',
        // Phytotitan.
        '/( to the battlefield tapped under its owner\'s control at the beginning of )their (next upkeep\.)/' => '$1its owner\'s $2',
        // Silence the Believers.
        '/^Exile (any number of target creatures) and all Auras attached to them\.$/m' => 'Choose $1. Exile those creatures and all Auras attached to them.',
        // All Will Be One.
        '/^Whenever you put one or more counters on a permanent or player, ([^\n]+)$/m' => "Whenever you put one or more counters on a permanent, $1\nWhenever you put one or more counters on a player, $1",
        // Seasoned Cryomancer.
        '/\b(When you discard one or more )(nonland cards)( this way, tap up to )that many (target creatures and put a stun counter on each of them)\./' => '$1$2$3X $4, where X is the number of $2 discarded this way.',
        // Self-Destruct.
        '/^Target creature you control deals X damage to any other target and X damage to itself, where X is its power\.$/m' => 'Choose target creature you control. It deals damage equal to its power to itself. It deals damage equal to its power to any other target.',
        // Shield of Kaldra.
        '/^Equipment named ([^,.]+), CARDNAME, and ([^,.]+) have (\w+)\.$/m' => "All Equipment named $1 have $3.\n$3\nAll Equipment named $2 have $3.",
        // Light of Judgment.
        '/\bDestroy (up to one Equipment attached to that creature)\./' => 'Choose $1. Destroy it.',
        // Goliath Hatchery.
        '/\bchoose a creature you control, then draw cards equal to its total toxic value\./' => 'choose a creature you control. Draw cards equal to its total toxic value.',
        // Cosmos Charger.
        '/^(Foretelling cards from your hand costs \{\d+\} less) and can be done on any player\'s turn\.$/m' => "$1.\nYou may foretell cards from your hand on any player's turn.",
        // Lizard, Connors's Curse, whose name is a creature type.
        '/\bbecomes a green CARDNAME creature with base\b/' => 'becomes a green Lizard creature with base',
        // Kaya, Orzhov Usurper.
        '/\bCARDNAME deals damage to target player equal to ([^.]+?) and you gain that much life\./' => 'CARDNAME deals X damage to target player and you gain X life, where X is $1.',
        // Feast of the Victorious Dead.
        '/(\bif one or more creatures died this turn, you gain )that much life and distribute that many (\S+ counters [^.]+)\./' => '$1X life and distribute X $2, where X is the number of creatures that died this turn.',
        // Lightning Runner.
        '/, then you may pay eight \{E\}\. If you pay, untap all creatures you control, and /' => '. Then you may pay {E}{E}{E}{E}{E}{E}{E}{E}. If you do, untap all creatures you control and ',
        // Knowledge Exploitation.
        '/^(Search target opponent\'s library for an? [^.]+? card)\. (You may cast that card without paying its mana cost)\. Then that player shuffles\.$/m' => '$1 and exile it. Then that player shuffles. $2.',
        // Koya, Death from Above.
        '/(\bAt the beginning of the next end step, )you may pay ((?:\{\w+\})+)\. If you don\'t, (return that card to the battlefield under its owner\'s control)\./' => '$1$3 unless you pay $2.',
        // Hymn of the Faller.
        '/\bdraw another card\./' => 'draw a card.',
        // Foul-Tongue Shriek.
        '/(\bloses 1 life for each [^.]+\. You gain )that much life\./' => '$1life equal to the life lost this way.',
        // Flames of the Raze-Boar: that player is the one opponent there is.
        '/(\btarget creature an opponent controls\. Then CARDNAME deals \d+ damage to each other creature )that player controls\b/' => '$1your opponents control',
        // Froghemoth.
        '/(\bdeals combat damage to a player, exile up to that many target cards from )their graveyard\b/' => '$1that player\'s graveyard',
        // Gix's Command.
        '/\bPut (\w+ \S+ counters?) on up to one creature\. (?=It )/' => 'Choose up to one creature. Put $1 on it. ',
        // Gomazoa: on top and then shuffled is shuffled in.
        '/(: )Put (CARDNAME and each creature )(?:blocked by it|it\'s blocking) on top of their owners\' libraries, then those players shuffle\./' => '$1Shuffle $2blocked by it into their owners\' libraries.',
        // Heretic's Punishment: it is aimed as it is activated either way.
        '/\bChoose any target, then (mill \w+ cards)\. (CARDNAME deals damage to )that permanent or player (equal to the greatest mana value among )the milled cards\./' => '$1. $2any target $3cards milled this way.',
        // Illuna.
        '/(\buntil you exile a nonland permanent card\. )Put that card onto the battlefield or into your hand\./' => '$1You may put that card onto the battlefield. If you don\'t, put it into your hand.',
        // Imaginary Threats.
        '/^(Creatures target opponent controls attack this turn if able\. )During that player\'s next untap step, creatures they control don\'t untap\./m' => '$1Creatures that player controls don\'t untap during that player\'s next untap step.',
        // Heartwood Storyteller, for two players.
        '/^Whenever a player casts (an? [^,]*?spell), each of that player\'s opponents may draw a card\.$/m' => "Whenever you cast $1, each opponent may draw a card.\nWhenever an opponent casts $1, you may draw a card.",
        // Great Train Heist, for two players.
        '/\bChoose target opponent\. (Whenever a creature you control deals combat damage to )that player this turn, /' => '$1an opponent this turn, ',
        // Invoke the Ancients.
        '/(\bcreate \w+ [^.]+ tokens\. )For each of them, put (your choice of [^.]+ counter) on it\./i' => '$1Put $2 on each of them.',
        // Dalkovan Encampment.
        '/(\bWhenever you attack this turn, create [^.]+ tokens that are tapped and attacking\. Sacrifice )them (at the beginning of the next end step\.)/' => '$1those tokens $2',
        // Empty-Shrine Kannushi.
        '/^CARDNAME has protection from each color among permanents you control\.$/m' => "As long as you control a white permanent, CARDNAME has protection from white.\nAs long as you control a blue permanent, CARDNAME has protection from blue.\nAs long as you control a black permanent, CARDNAME has protection from black.\nAs long as you control a red permanent, CARDNAME has protection from red.\nAs long as you control a green permanent, CARDNAME has protection from green.",
        // Caustic Bronco.
        '/(\. )(You lose life equal to that card\'s mana value) if CARDNAME isn\'t saddled\. Otherwise, each opponent loses that much life\./' => '$1If CARDNAME isn\'t saddled, you lose life equal to that card\'s mana value. If CARDNAME is saddled, each opponent loses life equal to that card\'s mana value.',
        // Aeve.
        '/^CARDNAME isn\'t legendary if it\'s a token\.$/m' => 'As long as CARDNAME is a token, it isn\'t legendary.',
        // Aetherstorm Roc.
        '/^(Whenever CARDNAME attacks, you may pay [^.]+\. If you do, put a [+]1\/[+]1 counter on )it (and tap )/m' => '$1CARDNAME $2',
        // Asmodeus.
        '/(: Return all cards exiled with CARDNAME to their owner(?:\'s hand|s\' hands)) and you lose that much life\.$/m' => '$1. You lose life equal to the number of cards returned this way.',
        // Blademane Baku.
        '/(Remove X ki counters from CARDNAME: )For each counter removed, (CARDNAME gets [+])2(\/[+]0 until end of turn\.)/' => '$1$2X$3 $2X$3',
        // Forge Anew.
        '/^You may pay \{0\} rather than pay the equip cost of the first equip ability you activate during each of your turns\.$/m' => 'During your turn, you may pay {0} rather than pay the equip cost of the first equip ability you activate each turn.',
        // With nothing else it could be, `it` is CARDNAME all the way.
        '/^(When(?:ever)? CARDNAME (?:attacks|deals combat damage to a player|becomes tapped|enters), (?:if it has [^.,\n"]+, )?put an? \S+ counter on )it(\. Then if )it (?=has )/m' => '$1CARDNAME$2CARDNAME ',
        '/\ball permanents except for (\w+?)s and (\w+?)s\b/' => 'all non$1, non$2 permanents',
        '/\bTarget player shuffles\.$/m' => 'Target player shuffles their library.',
        '/\b(Destroy all creatures [^.\n"]+\. CARDNAME deals damage to that player equal to )their total power\./' => '$1the total power of creatures destroyed this way.',
        '/^Each creature you control has ([a-z ]+) if it\'s white, ([a-z ]+) if it\'s blue, ([a-z ]+) if it\'s black, ([a-z ]+) if it\'s red, and ([a-z ]+) if it\'s green\.$/m'
            => "White creatures you control have $1.\nBlue creatures you control have $2.\nBlack creatures you control have $3.\nRed creatures you control have $4.\nGreen creatures you control have $5.",
        '/\b(put )a number of (\S+ counters) equal to ([^.,\n"]+?\'s power|its power) (on [^.,\n"]+)(?=\.)/' => '$1X $2 $4, where X is $3',
        // The damage is dealt to the one other player there is.
        '/^(Whenever CARDNAME deals combat damage to a player, )(you may pay (?:\{\w+\})+) if that player has (\w+ or less life)\. When you do, that player loses the game\./m' => '$1if an opponent has $3, $2. When you do, each opponent loses the game.',
        '/^(Whenever CARDNAME deals (?:combat )?damage to a player, tap target \w+) that player controls(?=\. That \w+ doesn\'t untap )/m' => '$1 an opponent controls',
        '/\btarget creature an opponent controls (gets [^.\n"]+? until end of turn) if that opponent controls no other creatures\./' => 'choose target creature an opponent controls. If an opponent controls exactly one creature, that creature $1.',
        '/\b(mill \w+ cards\. Then you may [^\n"]*?\bfrom among )those cards\b/i' => '$1the milled cards',
        '/\b(any number of|one or more) (\w+s), (\w+s), and\/or (\w+s)\b/i' => '$1 $2, $3, and $4',
        // Each is put there as if it came alone.
        '/^Whenever one or more (\w+) cards are put into your graveyard from your library, put them (onto the battlefield(?: tapped)?)\.$/m' => 'Whenever a $1 card is put into your graveyard from your library, put it $2.',
        '/\bEach of your opponents (?=[a-z]+s )/' => 'Each opponent ',
        '/(?<= )instead only (creatures your opponents control get )/' => 'instead $1',
        '/^If (target (?:player|opponent)) ((?:has|controls) [^.,\n"]+), (?=[^.\n"]*\bthat player\b)/m' => 'Choose $1. If that player $2, ',
        '/(\bexile an? [^.\n"]*card[^.\n"]* from your hand\. If you do, )it becomes plotted\./' => '$1each card exiled this way becomes plotted.',
        // What follows is about the card in exile: said with it.
        '/(?<= )(exile that (?:card|spell) instead of putting it into your graveyard as it resolves)\. If you do, it becomes plotted\./' => '$1 for plotting.',
        '/(?<= )(exile that (?:card|spell) instead of putting it into your graveyard as it resolves)\. If you do, return it to your hand at the beginning of the next end step\./' => '$1 for a while.',
        '/\bThe next time you (cast [^.,\n"]+ from your hand this turn), (put that card into your hand instead of into your graveyard as it resolves\.)/' => 'When you next $1, $2',
        // `Exile target card from a graveyard with a memory counter on it.`: what it is exiled with, not which one.
        '/\b(exile (?:up to one )?(?:other )?target [^."\n]*?\bcard from (?:a|your|an opponent\'s) graveyard) with (an? \w+ counter on it)(?=\.)/i' => '$1. Put $2',
        '/(?<=, )(exile it) with (an? \w+ counter on it)(?=\.)/' => '$1. Put $2',
        '/(?<=discards a card, )exile it from their graveyard with (an? \w+ counter on it)(?=\.)/' => 'exile it. Put $1',
        '/\b(exile the top \w+ cards of your library) and put (an? \w+ counter) on each of them\./i' => '$1. Put $2 on each card exiled this way.',
        '/\b(exile the top card of each player\'s library) with (an? \w+ counter) on it\./i' => '$1. Put $2 on each card exiled this way.',
        // Not other than CARDNAME: other than those that are chosen.
        '/(\bfor each player, you choose [^.]+\. Then each player sacrifices all) other (?![^.]*\bshare )([^.]+ they control)\b/i' => '$1 $2 not chosen this way',
        '/(?<=\. )The creature is an? (?=[A-Z]\w+ in addition to its other types\.)/' => 'It\'s a ',
        // What is done later says nothing about the energy: in either order it is the same.
        '/(?<=\.) (You get (?:\{E\})+\.) (At the beginning of the next end step, [^.\n]*\bthat token\b[^.\n]*\.)/' => ' $2 $1',
        '/(?<=\}: )(CARDNAME)(?:\'s base power and toughness become| has base power and toughness) (?=\d+\/\d+\.)/' => '$1 becomes with base power and toughness ',
        '/\b(hexproof from \w+) and from (?=\w)/' => '$1 and hexproof from ',
        '/(?<![^. ] )\bYou and (permanents you control) gain (hexproof from [^.\n]+?) until end of turn\./' => 'Until end of turn, you have $2. $1 gain $2 until end of turn.',
        '/^Players can\'t draw cards or gain life\.$/m' => "Players can't draw cards.\nPlayers can't gain life.",
        '/^Counters can\'t be put on (artifacts, creatures, enchantments,) or lands\.$/m' => 'Artifacts, creatures, enchantments, and lands can\'t have counters put on them.',
        '/^(Draw a card) if an opponent has cast (an? [^.\n]+? spell) this turn\./m' => 'If an opponent cast $2 this turn, $1.',
        '/\b(you control \w+ or more) differently named ([a-z]+)\b/' => '$1 $2 with different names',
        '/(?<=, where X is )CARDNAME\'s loyalty\b/' => 'the number of loyalty counters on CARDNAME',
        '/\bUntil end of turn, (creatures you control) get (\+\d+\/\+\d+) (for each [^.\n"]+?) and gain ([a-z ]+)\./' => '$1 gain $4 and get $2 until end of turn $3.',
        '/\byou (discard (?:a card|\w+ cards)), lose (\w+ life), and (sacrifice (?:an? \w+|\w+ \w+))\./' => '$1, then you lose $2, then $3.',
        '/(?<=\d),(?=\d{3} (?:or more|life)\b)/' => '',
        '/^(At the beginning of [^,\n]+, that player )(loses \w+ life), (searches their library [^\n]+, then shuffles\.)$/m' => '$1$2 and $3',
        // As much energy as a player likes is an X they pay; what follows says how much it was.
        '/\b([Pp]ay (?:any amount of|one or more) \{E\}\. (?:If you do, |If you paid one or more \{E\} this way, )?)([^.\n"]*?)\bthat (?:much|many)\b([^.\n"]*)(?=\.)/' => '$1$2X$3, where X is the amount of {E} paid this way',
        '/(?<!may )\bpay (?:any amount of|one or more) (?=\{E\}\.)/i' => 'You may pay X ',
        '/\b(you may pay) (?:any amount of|one or more) (?=\{E\}\.)/i' => '$1 X ',
        '/\byou may pay an amount of \{E\} equal to (target [^.,\n"\']+)\'s mana value\. When you do, (?=[^.\n"]*\bthat permanent\b)/' => 'choose $1. You may pay X {E}, where X is that permanent\'s mana value. If you do, ',
        '/\bpay an amount of \{E\} equal to ([^.,\n"]+)(?=\.)/' => 'pay X {E}, where X is $1',
        '/^(Whenever CARDNAME attacks) the player with the most life or tied for most life, /m' => '$1, if an opponent has at least as much life as you, ',
        '/\b(target creature) you control with the greatest power(?= (?!among)|\.)/i' => '$1 you control with power equal to the greatest power among creatures you control',
        '/^Target creature you control (gets [^.\n"]+? until end of turn) if (its power is [^.\n"]+)\./m' => 'Choose target creature you control. If $2, it $1.',
        '/^(Whenever one or more ([A-Z][a-z]+) you control attack, )(?:they|those creatures) (?=(?:gain|get) )/m' => '$1attacking $2 ',
        '/^CARDNAME has (\w+) unless it\'s attacking or blocking\.$/m' => 'As long as CARDNAME isn\'t attacking or blocking, it has $1.',
        '/^(Creatures with flying can\'t )attack you or (block creatures you control\.)$/m' => "$1attack you.\n$1$2",
        '/\blegendary creature or planeswalker\b/' => 'legendary creature or legendary planeswalker',
        // Two players: the one opponent does, or nobody.
        '/^Each opponent who (controls more [^.\n"]+? than you) (can\'t [^.\n"]+\.)/m' => 'As long as an opponent $1, your opponents $2',
        '/^(As long as an opponent controls more )creatures( than you, your opponents can\'t cast )creature( spells\.) The same is true for artifacts and enchantments\.$/m' => "$1creatures$2creature$3\n$1artifacts$2artifact$3\n$1enchantments$2enchantment$3",
        '/^(Each player may [^.\n"]+), then (?=each player who [^.\n"]+ this way )/m' => '$1. Then ',
        // One target, whether it is paid or not.
        '/^(You may [^.\n"]+\. If you do, )target creature (gets [^.\n"]+\. (?:Otherwise|If you don\'t), )(?:that creature|it) (?=gets )/m' => 'Choose target creature. $1that creature $2that creature ',
        '/(?<=paid this way|\{E\}\. )The creature (?=gets )/' => 'That creature ',
        '/\bpay life equal to ([^.,\n"]+)(?=\. If you do\b)/' => 'pay X life, where X is $1',
        // How long it lasts, said first.
        '/(?<=^|\. )Until end of turn, t(arget [^.,\n"]+? gets \+\d+\/\+\d+ for each [^.,\n"]+? and gains [^.,\n"]+)\.$/m' => 'T$1 until end of turn.',
        '/(?<=, )until end of turn, (target [^.,\n"]+? gets \+\d+\/\+\d+ for each [^.,\n"]+? and gains [^.,\n"]+)\.$/m' => '$1 until end of turn.',
        // The Aura of an unprepared creature.
        '/\b(tap enchanted creature)\. It becomes unprepared\b/' => '$1. Enchanted creature becomes unprepared',
        // Fatespinner.
        '/\bthat player chooses draw step, main phase, or combat phase\. The player skips each instance of the chosen step or phase this turn\./' => 'that player chooses from among Draw step; Main phase; Combat phase. If the chosen word is Draw step, that player skips each draw step this turn. If the chosen word is Main phase, that player skips each main phase this turn. If the chosen word is Combat phase, that player skips each combat phase this turn.',
        // Uba Mask: a card that would be drawn is the top one, and it is played only while the Mask is there.
        '/^If a player would draw a card, that player exiles that card face up instead\.\nEach player may play lands and cast spells from among cards they exiled with (?:CARDNAME|this artifact) this turn\.$/m' => 'If a player would draw a card, instead that player exiles the top card of their library. They may play it this turn if CARDNAME is still on the battlefield.',
        // Urabrask, Heretic Praetor.
        '/\bthe next time they would draw a card this turn, instead they exile the top card of their library\. They may play it this turn\./' => 'the next time that player would draw a card this turn, instead they exile the top card of their library, then they may play it this turn.',
        // Reverse the Sands: of two life totals, there is only one other way to give them out.
        "/^Redistribute any number of players' life totals\.$/m" => 'You may exchange life totals with each opponent.',
        // Yidaro, Wandering Monster: one or the other, which is known as it happens.
        '/^(When you cycle (?:CARDNAME|this card), )shuffle it into your library from your graveyard\. If ((you\'ve cycled [^.]+) (\w+) or more times this game), put it onto the battlefield from your graveyard instead\.$/m' => '$1if $2, put CARDNAME from your graveyard onto the battlefield.'."\n".'$1if $3 fewer than $4 times this game, shuffle CARDNAME into your library from your graveyard.',
        // Moonlight Bargain: every card is asked about, and all of them at once is the same.
        '/^Look at the top five cards of your library\. For each card, put that card into your graveyard unless you pay 2 life\. Then put the rest into your hand\.$/m' => 'Look at the top five cards of your library. You may put any number of them into your hand paying 2 life for each. Put the rest into your graveyard.',
        // Sword-Point Diplomacy.
        '/^Reveal the top three cards of your library\. For each of those cards, put that card into your hand unless any opponent pays 3 life\. Then exile the rest\.$/m' => 'Reveal the top three cards of your library. An opponent may exile any number of them paying 3 life for each. Put the rest into your hand.',
        // Covenant of Minds.
        '/^(Reveal the top three cards of your library\. Target opponent may )choose to put those cards into your hand\. If they don\'t, put those cards into your graveyard and draw five cards\.$/m' => '$1put any number of them into your hand as one. If you don\'t, put the rest into your graveyard. If you don\'t, draw five cards.',
        // Petals of Insight.
        '/\bYou may put those cards on the bottom of your library in any order\. If you do, (return CARDNAME to its owner\'s hand)\. Otherwise, (draw three cards)\./' => 'You may put any number of them on the bottom of your library as one. If you don\'t, $2. If you do, $1.',
        // Restore Balance, Balance.
        '/^Each player chooses a number of (\w+) they control equal to the number of \w+ controlled by the player who controls the fewest, then sacrifices the rest\. (?:Players|Each player) (?:(sacrifice) creatures and discard cards|discard cards( and sacrifice creatures)?|discards cards) the same way\.$/m' => 'Each player chooses equally few $1 they control, then sacrifices the rest.$2$3 Each player chooses equally few cards in their hand, then discards the rest.',
        '/(?<=then sacrifices the rest\.)(?:sacrifice| and sacrifice creatures)(?= Each player chooses equally few cards)/' => ' Each player chooses equally few creatures they control, then sacrifices the rest.',
        // Choice of Damnations.
        '/^Target opponent chooses a number\. You may have that player lose that much life\. If you don\'t, that player sacrifices all but that many permanents of their choice\.$/m' => 'Target opponent chooses a number between 0 and 20. You may have each opponent lose X life, where X is the chosen number. If you don\'t, each opponent chooses the chosen number of permanents they control, then sacrifices the rest.',
        // Vaevictis Asmadi, the Dire.
        '/\bfor each player, choose target permanent that player controls\. Those players sacrifice those permanents\./' => 'target permanent you control\'s controller sacrifices it. Target permanent an opponent controls\'s controller sacrifices it.',
        // Riku of Many Paths.
        '/\b(the number of times )you chose a mode for that spell\b/' => '$1a mode was chosen for that spell',
        // Evolving Door.
        '/\bCount the colors of the sacrificed creature, then search your library for a creature card that\'s exactly that many colors plus one\. Exile that card, then shuffle\./' => 'Search your library for a creature card with exactly one more color than the sacrificed creature, exile it, then shuffle.',
        // Strength of the Tajuru, Comet Storm: one more target for each time, besides the X that was paid.
        '/^Choose target creature, then choose another target creature for each time (?:this spell|CARDNAME) was kicked\. (Put X \+1\/\+1 counters on each of )them\.$/m' => '$1X target creatures, one of them for each time CARDNAME was kicked.',
        '/^Choose any target, then choose another target for each time (?:this spell|CARDNAME) was kicked\. (CARDNAME deals X damage to each of )them\.$/m' => '$1X targets, one of them for each time CARDNAME was kicked.',
        // Timesifter, Scrambleverse.
        '/\beach player exiles the top card of their library\. The player who exiled the card with the greatest mana value takes an extra turn after this one\. If two or more players\' cards are tied for greatest, the tied players repeat this process until the tie is broken\./' => 'you sift through time.',
        '/^For each nonland permanent, choose a player at random\. Then each player gains control of each permanent for which they were chosen\. Untap those permanents\.$/m' => 'You scramble the battlefield.',
        // Shared Fate.
        '/^If a player would draw a card, that player exiles the top card of one of their opponents\' libraries face down instead\.\nEach player may look at cards they exiled with (?:CARDNAME|this enchantment), and they may play lands and cast spells from among those cards\.$/m' => 'If a player would draw a card, instead that player does as follows: Exile the top card of an opponent\'s library face down. You may play it for as long as CARDNAME remains on the battlefield.',
        // Zur's Weirding.
        '/^If a player would draw a card, they reveal it instead\. Then any other player may pay 2 life\. If a player does, put that card into its owner\'s graveyard\. Otherwise, that player draws a card\.$/m' => 'If a player would draw a card, instead that player does as follows: Reveal the top card of your library. Any opponent may pay 2 life. If a player does, mill a card. Otherwise, draw a card.',
        // Genku, Future Shaper.
        '/^(Whenever .+?, choose one that hasn\'t been chosen this turn)\. Create a creature token with those characteristics\.$/m' => '$1 —',
        '/^• (\d+\/\d+ \w+ [A-Z]\w+)( with \w+)\.$/m' => '• Create a $1 creature token$2.',
        // Emrakul, the World Anew.
        '/^Madness—Pay six \{C\}\.$/m' => 'Madness {C}{C}{C}{C}{C}{C}',
        // H.M.S. Bounty, Unlikely Timeship.
        '/\b(If you control a Whale and )(haven\'t begun an extra turn this game)\b/' => '$1you $2',
        // Gaea's Liege: a land creature that attacks a player is what that player defends against.
        '/^As long as CARDNAME isn\'t attacking, its power and toughness are each equal to the number of Forests you control\. As long as CARDNAME is attacking, its power and toughness are each equal to the number of Forests defending player controls\.$/m' => 'CARDNAME\'s power and toughness are each equal to the number of Forests your opponents control while CARDNAME is attacking and the number of Forests you control while it isn\'t.',
        // Sarpadian Empires, Vol. VII.
        // Mana Clash.
        '/^You and target opponent each flip a coin\. (CARDNAME deals 1 damage to each player whose coin comes up tails\.) Repeat this process until both players\' coins come up heads on the same flip\.$/m' => 'Flip a coin. Target opponent flips a coin. $1 If a coin came up tails this way, repeat this process.',
        // Fiery Gambit.
        '/^Flip a coin until you lose a flip or choose to stop flipping\. If you lose a flip, CARDNAME has no effect\. If you win one or more flips, ([^.]+\.) If you win two or more flips, ([^.]+\.) If you win three or more flips, ([^.]+\.)$/m' => 'Flip a coin. If you win the flip, you may repeat this process. If you won one or more flips and lost none, $1 If you won two or more flips and lost none, $2 If you won three or more flips and lost none, $3',
        // Arlinn, the Pack's Hope.
        '/(\bUntil your next turn, you may cast creature spells as though they had flash), and (each creature you control enters with )/' => '$1. Until your next turn, $2',
        // Multiple Choice.
        '/^If X is 1, (scry 1, then draw a card\.)\nIf X is 2, you may choose a player\. They (return) (a creature) they control (to its owner\'s hand\.)\nIf X is 3, (create [^.]+\.)\nIf X is 4 or more, do all of the above\.$/m' => 'If X is 1 or 4 or more, $1 If X is 2 or 4 or more, choose from among Your opponent; You; No one. If the chosen word is You, $2 $3 of your choice you control $4 If the chosen word is Your opponent, each opponent $2s $3 they control $4 If X is 3 or 4 or more, $5',
        // Agadeem's Awakening.
        '/(\bReturn )from your graveyard to the battlefield (any number of target creature cards) that each have a different mana value X or less\./' => '$1$2 with mana value X or less with different mana values from your graveyard to the battlefield.',
        // Spry and Mighty: worked out once for both of them.
        '/\bYou (draw X cards) and the chosen creatures (get \+X\/\+X and gain trample until end of turn), where X is the difference between the chosen creatures\' powers\./' => 'Creatures chosen this way $2, where X is the difference between the powers of the creatures chosen this way. You $1, where X is the difference between the powers of the creatures chosen this way.',
        '/\b(spells|cards?) that ha(?:ve|s) a cycling ability\b/' => '$1 with cycling',
        // Psychotic Episode.
        '/(\breveals their hand and the top card of their library\. )You choose a card revealed this way\. That player puts the chosen card /' => '$1You choose a card from it. That player puts that card ',
        // Grim Reminder.
        '/\bSearch your library for a nonland card and reveal it\. Each opponent who cast a spell this turn with the same name as that card (loses \d+ life\.) Then shuffle\./' => 'Search your library for a nonland card, reveal it, set them aside, then shuffle. Each opponent who cast a spell with the same name as the found card this turn $1',
        // Booby Trap: two players, so that it can only be the one opponent.
        '/^(As CARDNAME enters, choose )an opponent and (a card name\b)/m' => '$1$2',
        '/^The chosen player reveals each card they draw\.\nWhen the chosen player draws (a card with the chosen name), /m' => "Your opponents reveal each card they draw.\nWhenever an opponent reveals $1 this way, ",
        // Kaya, Spirits' Justice: one other player.
        '/(?<=: )(Exile target creature you control)\. For each other player, exile (up to one target creature )that player controls\.$/m' => '$1 and $2an opponent controls.',
        // Hand of Vecna.
        '/(?<=^At the beginning of combat on your turn, )equipped creature or a (creature you control) named Vecna gets /m' => 'choose a $1 with it attached or named Vecna. It gets ',
        // Volcano Hellion: as much as twenty can be named, a whole life total.
        '/^CARDNAME has echo \{X\}, where X is your life total\./m' => 'Echo as much as your life total',
        '/\bit deals an amount of damage of your choice to you and target creature\. The damage can\'t be prevented\./' => 'choose a number between 0 and 20. CARDNAME deals X damage to you and X damage to target creature, where X is the chosen number. The damage can\'t be prevented.',
        // Thieves' Auction, with two players: they take turns.
        '/\bStarting with you, each player chooses one of the exiled cards and puts it onto the battlefield tapped under their control\. Repeat this process until all cards exiled this way have been chosen\./' => 'Take the exiled cards. Put one of them onto the battlefield tapped under your control. An opponent puts one of them onto the battlefield tapped under their control. Repeat this until no cards are left.',
        // Struggle for Sanity: what is exiled meanwhile goes where it ends up at once.
        '/(\bTarget opponent reveals their hand\. )That player exiles a card from it, then you exile a card from it\. Repeat this process until all cards in that hand have been exiled\. That player returns the cards they exiled this way to their hand and puts the rest into their graveyard\./' => '$1An opponent puts one of those cards aside for its owner. Put one of those cards into their graveyard. Repeat this until no cards are left.',
        // Signal the Clans: with fewer names than cards, all of them go back.
        '/\b(Search your library for )three creature cards and reveal them\. If you reveal three cards with different names, choose one of them at random and put that card into your hand\. (Shuffle the rest into your library\.)/' => '$1exactly three creature cards with different names, reveal them, set them aside, then shuffle. Take the found cards. Put one of them at random into your hand. $2',
        // Spellshift, Tibalt's Trickery.
        '/( until they reveal an instant or sorcery card\. )That player (may cast that card without paying its mana cost\. Then )the player shuffles\./' => '$1They $2they shuffle.',
        '/\bIts controller mills that many cards, then (exiles cards from the top of their library until they exile a nonland card )with a different name than that spell\. (They may cast that card without paying its mana cost\. Then they put the exiled cards )(on the bottom)/' => 'Its controller mills X cards, where X is the chosen number. Its controller $1that doesn\'t have the same name as the countered spell. $2that weren\'t cast this way $3',
        // Black Widow, Super Spy.
        '/(?<=\. If you don\'t, )you may cast the exiled nonland card until end of turn and (mana of any type can be spent to cast that spell\.)/' => 'you may cast nonland cards exiled this way this turn, and $1',
        // Allure of the Unknown, with two players.
        '/(\bAn opponent exiles a nonland card from among them, then you put the rest into your hand\. )That opponent may cast the exiled card /' => '$1Its owner\'s opponent may cast it ',
        // Brilliant Ultimatum.
        '/(\bseparates those cards into two piles\. You may play lands and cast spells from )one of those piles\. If you cast a spell this way, you cast it without paying its mana cost\./' => '$1among them without paying their mana costs.',
        // Hostile Negotiations.
        '/\bExile the top three cards of your library in a face-down pile, then exile the top three cards of your library in another face-down pile\. Look at the cards in each pile, then turn a pile of your choice face up\. An opponent chooses one of those piles\. /' => 'Exile the top six cards of your library face down. You separate those cards into two halves. ',
        // Jace, Architect of Thought, with two players.
        '/\bFor each player, search that player\'s library for a nonland card and exile it, then that player shuffles\./' => 'Search your library for a nonland card, exile it, then shuffle. Search an opponent\'s library for a nonland card, exile it, then that player shuffles.',
        // Say Its Name.
        '/^Exile CARDNAME and (two other cards named CARDNAME from your graveyard): /m' => 'Exile CARDNAME from your graveyard, Exile $1: ',
        // Uldaros Theorix.
        '/\bexile up to one target nonland card of each card type from your graveyard\./' => 'exile up to one target nonland artifact card from your graveyard, up to one target battle card from your graveyard, up to one target nonland creature card from your graveyard, up to one target nonland enchantment card from your graveyard, up to one target instant card from your graveyard, up to one target planeswalker card from your graveyard, and up to one target sorcery card from your graveyard.',
        // Grinning Totem: nothing can be played between the beginning of a turn and its upkeep.
        '/\bUntil the beginning of your next upkeep, you may play that card\. (At the beginning of your next upkeep, )if you haven\'t played it, put it (into its owner\'s graveyard\.)/' => '$1put that card $2 You may play cards exiled this way until your next turn.',
        // Leonardo da Vinci.
        '/\bIf the discarded card was an artifact card, exile it from your graveyard\. If you do, (create a token that\'s a copy of )(?:it|the exiled card)\b/' => 'Exile each artifact card discarded this way. If a card was exiled this way, $1the exiled card',
        // Thought Prison.
        '/\byou may have target player reveal their hand\. If you do, choose (a nonland card from it and exile that card\.)/' => 'target player reveals their hand. You may choose $1',
        // The Irencrag.
        '/(\byou may have CARDNAME become a legendary Equipment artifact named )(\w+), ([\w\' ]+)\. If you do, it gains ((?:(?! and loses ).)+) and loses (all other abilities\.)/' => '$1$2_$3 with $4 and lose $5',
        // Kotose, the Silent Spider: every other card is nonbasic.
        '/\btarget card other than a basic land card\b/' => 'target nonbasic card',
        // Sen Triplets, Xanathar, Guild Kingpin: there is only one opponent.
        '/\bchoose target opponent\. This turn, that player (can\'t cast spells or activate abilities) and plays with their hand revealed\. You may play lands and cast spells from that player\'s hand this turn\./' => 'choose target opponent. This turn, that player $1. Until end of turn, your opponents play with their hands revealed. Until end of turn, you may play lands and cast spells from your opponents\' hands.',
        '/\bchoose target opponent\. Until end of turn, that player can\'t cast spells, you may look at the top card of their library any time, you may play the top card of their library, and (you may spend mana as though it were mana of any color to cast )spells this way\./' => 'choose target opponent. This turn, that player can\'t cast spells. Until end of turn, you may look at the top card of your opponents\' libraries any time. Until end of turn, you may play lands and cast spells from the top of your opponents\' libraries, and $1those spells.',
        // Plargg and Nassari
        '/\bAn opponent chooses a nonland card exiled this way\. (You may cast up to two spells from among the other cards) exiled this way /' => 'Take the exiled cards. An opponent chooses a nonland card from among them. $1 ',
        // Ashiok, Nightmare Muse
        '/\b(from among face-up cards your opponents own) from exile\b/' => '$1 in exile',
        // Kaya the Inexorable
        '/\bfrom your hand, from your graveyard, or from among cards you own in exile\b/' => 'from your hand or graveyard or from among cards you own in exile',
        // Darigaaz Reincarnated
        '/^If Darigaaz would die, /m' => 'If CARDNAME would die, ',
        // Mindblaze: up to 20, as for every number a player chooses, and first, since the name is what is kept.
        '/^(Choose a nonland card name) and a number greater than 0\. Target player reveals their library\. If that library contains exactly the chosen number of cards with the chosen name, ([^.]+\.) Then that player shuffles\.$/m' => 'Choose a number between 1 and 20. $1. Target player reveals the top X cards of their library, where X is the number of cards in their library. Then that player shuffles. If the number of cards with the chosen name revealed this way is equal to the chosen number, $2',
        // Spellweaver Helix
        '/^Whenever a player casts a card(, if it has the same name as one of the cards exiled with CARDNAME, you may copy the other)(\. If you do, you may cast the copy )/m' => 'Whenever a player casts a spell$1 card exiled with CARDNAME$2',
        // Shrouded Lore
        '/(\bchooses a card)( in your graveyard\. You may pay \{B\}\. If you do, repeat this process) except that opponent can\'t choose a card already chosen for CARDNAME\./' => '$1 not chosen this way$2.',
        // Reversal of Fortune.
        '/\bYou may copy (an instant or sorcery card) in it\. If you do, y(ou may cast the copy without paying its mana cost\.)/' => 'Choose $1 in that hand and copy it. Y$2',
        // Rite of Ruin: the six orders there are.
        '/\bChoose an order for artifacts, creatures, and lands\. Each player sacrifices one permanent of their choice of the first type, sacrifices two of their choice of the second type, then sacrifices three of their choice of the third type\./' => 'Choose from among artifacts then creatures then lands; artifacts then lands then creatures; creatures then artifacts then lands; creatures then lands then artifacts; lands then artifacts then creatures; lands then creatures then artifacts. If the chosen word is artifacts then creatures then lands, each player sacrifices an artifact of their choice, sacrifices two creatures of their choice, then sacrifices three lands of their choice. If the chosen word is artifacts then lands then creatures, each player sacrifices an artifact of their choice, sacrifices two lands of their choice, then sacrifices three creatures of their choice. If the chosen word is creatures then artifacts then lands, each player sacrifices a creature of their choice, sacrifices two artifacts of their choice, then sacrifices three lands of their choice. If the chosen word is creatures then lands then artifacts, each player sacrifices a creature of their choice, sacrifices two lands of their choice, then sacrifices three artifacts of their choice. If the chosen word is lands then artifacts then creatures, each player sacrifices a land of their choice, sacrifices two artifacts of their choice, then sacrifices three creatures of their choice. If the chosen word is lands then creatures then artifacts, each player sacrifices a land of their choice, sacrifices two creatures of their choice, then sacrifices three artifacts of their choice.',
        // Vulcan Mind-Meld, with two players.
        '/\bTarget opponent looks at the top card of your library, then exiles it face down\. You look at the top two cards of their library, then exile them face down\. For each card exiled this way, the player who exiled it may play it for as long as it remains exiled\. Mana of any type can be spent to cast spells this way\./' => "Target opponent exiles the top card of the other player's library face down. They may look at and play that card for as long as it remains exiled, and mana of any type can be spent to cast it. Exile the top two cards of an opponent's library face down. You may look at and play those cards for as long as they remain exiled, and mana of any type can be spent to cast them.",
        // Tunnel Vision.
        '/\b(Target player reveals cards from the top of their library until )a card with that name is revealed\. If it is, that player puts the rest of the revealed cards into their graveyard and puts the card with the chosen name on top of their library\. Otherwise, the player shuffles\./' => '$1they reveal a card with the chosen name. That player puts a card with the chosen name from among them on top of their library. If you put a card on top of your library this way, that player puts the rest into their graveyard. If you don\'t, that player shuffles.',
        // Winnowing: the chosen ones share a type with themselves, but for one that has none.
        '/\bThen each player sacrifices all other creatures they control (that don\'t share a creature type with the chosen creature they control)\./' => 'Then each player sacrifices all creatures not chosen this way $1.',
        // Cataclysm, in the order of Cataclysmic Gearhulk.
        '/\beach player chooses (from among the (?:nonland )?permanents they control) (an [^\n.]+? and an? \w+), then sacrifices the rest\./i' => 'Each player chooses $2 $1, then sacrifices the rest.',
        '/^As (?:CARDNAME|this artifact) enters, choose white Citizen, blue Camarid, black Thrull, red Goblin, or green Saproling\.$/m' => 'As CARDNAME enters, choose from among White Citizen; Blue Camarid; Black Thrull; Red Goblin; Green Saproling.',
        '/(?<=: )Create a 1\/1 creature token of the chosen color and type\.$/m' => 'If the chosen word is White Citizen, create a 1/1 white Citizen creature token. If the chosen word is Blue Camarid, create a 1/1 blue Camarid creature token. If the chosen word is Black Thrull, create a 1/1 black Thrull creature token. If the chosen word is Red Goblin, create a 1/1 red Goblin creature token. If the chosen word is Green Saproling, create a 1/1 green Saproling creature token.',
        // Ashes of the Fallen.
        '/^Each creature card in your graveyard has the chosen creature type in addition to its other types\.$/m' => 'Of creature cards in your graveyard: they are the chosen type in addition to their other types.',
        // Gonti, Night Minister: with two players, only your creatures deal combat damage to your opponent.
        '/^Whenever a creature deals combat damage to one of your opponents, its controller looks at the top card of that opponent\'s library and exiles it face down\. They may play that card for as long as it remains exiled\. Mana of any type can be spent to cast a spell this way\.$/m' => 'Whenever a creature you control deals combat damage to an opponent, look at the top card of that player\'s library, then exile it face down. You may play that card for as long as it remains exiled, and mana of any type can be spent to cast that spell.',
        // Whoever controls it is that player.
        '/\bchoose target creature that player controls\. The player sacrifices that creature(?=\.)/' => "target creature an opponent controls's controller sacrifices it",
        '/\bThat creature also (?=gains |gets )/' => 'That creature ',
        '/\b(land cards) that each have a basic land type\b/' => '$1 with a basic land type',
        '/(?<= counters on CARDNAME\. Then you may have )it (?=become )/' => 'CARDNAME ',
        '/\b([Yy]ou may put an? [^.\n"]*?card[^.\n"]*?) onto the battlefield (from your (?:hand(?: or graveyard)?|graveyard))\b/' => '$1 $2 onto the battlefield',
        '/\'s base (power(?: and toughness)?) become (?=\d+ plus )/' => '\'s base $1 become equal to ',
        '/, you may have (CARDNAME)\'s base power and toughness become (\d+\/\d+) or (\d+\/\d+) until end of turn\.$/m' => ", choose up to one —\n• $1 has base power and toughness $2 until end of turn.\n• $1 has base power and toughness $3 until end of turn.",
        // Everyone discards before anyone draws.
        '/\b([Ee]ach player discards their hand), then (?=draws cards equal to the greatest number of cards a player discarded this way\.)/' => '$1. Each player ',
        // `It` and `that` for what was just said.
        '/^(When(?:ever)? CARDNAME [^,\n]+, remove an? \S+ counter from )it(\. If you do, )it (?=deals)/m' => '$1CARDNAME$2CARDNAME ',
        '/\btarget creature it\'s blocking\b/' => 'target creature blocked by CARDNAME',
        '/\bIt also (?=gets )/' => 'It ',
        '/\b(creatures you control) also (?=gain |get )/' => '$1 ',
        '/(\bif defending player controls [^.\n]* each creature [^.\n]*?) that player controls(?=\.)/' => '$1 your opponents control',
        '/\bto each of those creatures (?=equal to the number of attacking creatures\b)/' => 'to each attacking creature ',
        '/(\bcounter target [^.\n"]*spell[^.\n"]* unless its controller pays [^.\n"]+\. )That player (?=discards|loses|mills)/i' => '$1Its controller ',
        '/(\btarget player discards a card\. CARDNAME deals damage to that player equal to )that card\'s (?=mana value)/' => '$1the discarded card\'s ',
        '/^(Whenever CARDNAME deals combat damage to a player, if you control [^,.\n]+, you may have )that player (?=discard|lose|mill)/m' => '$1each opponent ',
        '/^(Equipped creature [^,.\n"]+ as long as )its (?=power|toughness)/m' => '$1equipped creature\'s ',
        '/^(Enchanted creature [^,.\n"]+ as long as )its (?=power|toughness)/m' => '$1enchanted creature\'s ',
        '/^(Whenever equipped creature [^\n]*\. If you do, )the creature (?=gets)/m' => '$1that creature ',
        '/\b(in addition to its other types and )it (?=has )/' => '$1',
        '/\b(Whenever )your commander (?=enters|attacks|deals)/' => '$1a commander you control ',
        '/\bwith the same mana value as the sacrificed creature\b/' => 'with mana value equal to the sacrificed creature\'s mana value',
        // The same, said another way round.
        '/\binstead only you draw a card(?=\.)/' => 'you draw a card instead',
        '/\b(activates an ability of an artifact, creature, or land) on the battlefield(?=, )/' => '$1',
        '/(\bblocked\b[^.\n"]*?) each combat (?=this turn\b)/' => '$1 ',
        '/\b(gets? [+-]\d+\/[+-]\d+) (for each [^.,\n"]+? and (?:gains?|has|have) [^.,\n"]+? until end of turn)(?=\.)/' => '$1 until end of turn $2',
        '/\b(gets [+-]\d+\/[+-]\d+) (for each (?:(?! and (?:gains?|has|have) )[^.,\n"])+?) until end of turn(?=\.)/' => '$1 until end of turn $2',
        '/\bIf you control fewer (\w+) than an opponent\b/' => 'If an opponent controls more $1 than you',
        '/\bif you control fewer (\w+) than an opponent\b/' => 'if an opponent controls more $1 than you',
        '/\bis all creature types\b/' => 'is every creature type',
        // Curse of Surveillance: there is one other player.
        '/^(At the beginning of enchanted player\'s [^,.]+, )any number of target players other than that player each draw (cards equal to the number of Curses attached to )that player\.$/m' => '$1up to one target player who isn\'t enchanted player draws $2enchanted player.',
        // Instrument of the Bards
        '/(\bsearch your library for [^."]+ put it into your hand)\. (If that card is [^."]+\.) Then shuffle\.$/im' => '$1, then shuffle. $2',
        // Godsend
        '/^(Whenever equipped creature blocks or becomes blocked by one or more creatures, you may (?:exile|destroy) one of )those creatures\.$/m' => '$1the creatures blocking or blocked by equipped creature.',
        // Alpha Brawl
        '/^(Target creature an opponent controls deals damage equal to its power to each other creature )that player controls, then each of those creatures (deals damage equal to its power to that creature\.)$/m' => "$1you don't control. Then each other creature you don't control $2",
        // Random Encounter
        '/\bPut each creature card milled this way onto the battlefield\./' => 'Return all creature cards milled this way to the battlefield.',
        // Greenbelt Rampager
        '/\bpay ((?:\{E\})+)\. If you can\'t, (?=return )/' => 'you must pay $1. If you don\'t, ',
        '/\b([Cc]reate \w+ [^.\n"]*creature tokens)\. They gain (haste)\. (?=Sacrifice them )/' => '$1 with $2. ',
        '/^(Whenever (?:a|another) permanent [^,\n"]+?) dies, /m' => '$1 is put into a graveyard from the battlefield, ',
        '/^(When CARDNAME is turned face up, )(target creature gets) ([+-]\d+\/[+-]\d+) or ([+-]\d+\/[+-]\d+) until end of turn\.$/m' => "$1choose one —\n• Target creature gets $3 until end of turn.\n• Target creature gets $4 until end of turn.",
        '/\b(target [^.\n"]*? you own on (?:the bottom|top) of )your library\b/' => '$1its owner\'s library',
        '/\b(creatures you control) each (with power greater than its base power) deals (?=combat damage)/' => '$1 $2 deal ',
        '/\b(up to one )(target [^.,\n"]+?) other than CARDNAME(?= to )/' => '$1other $2',
        // A list, one after another.
        '/\b([Uu]ntap up to \w+ target creatures) and (up to \w+ target lands)(?=\.)/' => '$1. Untap $2',
        '/^(CARDNAME deals \w+ damage to any target), (\w+ damage) to another target, and (\w+ damage) to a third target\.$/m' => '$1. CARDNAME deals $2 to any other target. CARDNAME deals $3 to any other target.',
        '/^(Put an? \S+ counter on target creature), (two \S+ counters) on another target creature, and (three \S+ counters) on a third target creature\.$/m' => '$1. Put $2 on another target creature. Put $3 on another target creature.',
        '/^(Return an? )(\w+)( card from your graveyard to your hand), then do the same for (\w+), (\w+), and (\w+)\.$/m' => '$1$2$3. $1$4$3. $1$5$3. $1$6$3.',
        '/^For each color, (return up to one target )(card) of that color (from your graveyard to your hand\.)/m' => 'R$1white $2 $3 R$1blue $2 $3 R$1black $2 $3 R$1red $2 $3 R$1green $2 $3',
        // The one opponent.
        '/\b(deals combat damage to a player, (?:if [^,\n]+, )?that player discards) cards equal to the damage(?=\.)/' => '$1 that many cards',
        '/\bto each of your opponents\b/' => 'to each opponent',
        '/\b(attack each combat if able) and attack a player other than you if able(?=\.)/' => '$1',
        '/\b(Whenever CARDNAME blocks a creature, CARDNAME deals damage to) that creature\'s controller (?=equal to )/' => '$1 each opponent ',
        '/\b(toxic deals combat damage to a player, that player gets) an additional (?=poison counter\.)/' => '$1 a ',
        '/\b(destroy target permanent an opponent controls\.) They (?=create )/' => '$1 Its controller ',
        '/(?<=Its controller )create (?=an? \w+ token\.$)/m' => 'creates ',
        '/\b(counter target spell an opponent controls unless) they pay\b/' => '$1 its controller pays',
        // What is enchanted, or an enchantment.
        '/\bit\'s an enchanted creature or (?:an )?enchantment creature(?=,)/' => 'it\'s a creature that\'s enchanted or an enchantment',
        '/\btarget enchanted creature or enchantment creature you control\b/' => 'target creature you control that\'s enchanted or an enchantment',
        '/\bblocked by enchanted creatures or enchantment creatures(?=\.)/' => 'blocked by creatures that are enchanted or enchantments',
        // Lists, and two in one.
        '/\b(gets -\w+\/-\w+), u(p to one other target creature gets -\w+\/-\w+), and u(p to one other target creature gets -\w+\/-\w+) until your next turn(?=\.)/' => '$1 until your next turn. U$2 until your next turn. U$3 until your next turn',
        '/\b(attacking \w+ creatures get \S+) and attacking (\w+ creatures get \S+) until end of turn(?=\.)/' => '$1 until end of turn. Attacking $2 until end of turn',
        '/\bCARDNAME and t(arget [^.,\n"]+?)( can\'t be blocked this turn[^.,\n"]*\.)/' => 'CARDNAME$2 T$1$2',
        '/\bPut (an? \S+ counter) on (an? creature you control)\. (?:It|That creature) (?=gains )/' => 'Choose $2. Put $1 on it. It ',
        '/\b(discards) all the cards in (?=their hand, then )/' => '$1 ',
        '/^During your turn, you and CARDNAME have hexproof\.$/m' => "During your turn, you have hexproof.\nDuring your turn, CARDNAME has hexproof.",
        '/\b(enters, tap) it (and up to one target creature[^.\n]*\.) They (?=don\'t untap )/' => '$1 CARDNAME $2 Those creatures ',
        '/^Your opponents can\'t block with creatures (with [^.\n]+)\.$/m' => 'Creatures your opponents control $1 can\'t block.',
        '/\bUntil your next turn, t(arget [^,.\n]+ gets \S+), u(p to one other target creature gets [^,.\s]+), and u(p to one other target creature gets [^,.\s]+)\./' => 'T$1 until your next turn. U$2 until your next turn. U$3 until your next turn.',
        '/\buntil your next turn, (target [^,.\n]+ gets \S+), u(p to one other target creature gets [^,.\s]+), and u(p to one other target creature gets [^,.\s]+)\./' => '$1 until your next turn. U$2 until your next turn. U$3 until your next turn.',
        '/\b([Ee]xile (?:up to )?\w+ target [^.\n"]*? you control), then return those cards to the battlefield under your control\./' => '$1. Return all cards exiled this way to the battlefield under your control.',
        '/\b([Pp])ut an? (\S+) counter on (CARDNAME) for each 1 life lost this way(?=\.)/' => '$1ut X $2 counters on $3, where X is the life lost this way',
        '/^Ferocious — (?=If you control a creature with power 4 or greater, creatures can\'t block )/m' => '',
        // Once each turn, however many there are.
        '/\bWhenever CARDNAME and\/or one or more other (\w+?)s you control enter(?=, [^.\n]+\. This ability triggers only once each turn\.)/' => 'Whenever CARDNAME or another $1 you control enters',
        '/\bare put into graveyards from anywhere\b/' => 'are put into a graveyard from anywhere',
        // What it did itself, said of the ones it was done to.
        '/\b(a nonland permanent they control with the greatest mana value among )(?=permanents they control\b)/' => '$1nonland ',
        '/\b(if CARDNAME has \w+ or more (\w+) counters on it, )remove all of them from it and create that many (\S+ [^."]+?) creature tokens( with \w+)?(?=\.)/' => '$1remove all $2 counters from CARDNAME. Create a $3 creature token$4 for each $2 counter removed this way',
        '/\bReturn CARDNAME and (target [^.,"]+?) from your graveyard to the battlefield( tapped)?\./' => 'Return CARDNAME from your graveyard to the battlefield$2. Return $1 from your graveyard to the battlefield$2.',
        '/^(\S+: )(CARDNAME gets [^.\n]+?)\. If it\'s an Aura, (enchanted creature gets [^.\n]+?) instead\.$/m' => '$1If CARDNAME is an Aura, $3. Otherwise, $2.',
        '/\b([Aa]) creature you control that\'s (enchanted|equipped)\b(?! or )/' => '$1n $2 creature you control',
        '/\banother creature you control or a land you control\b/' => 'another creature or land you control',
        '/\b(Create a token that\'s a copy of (?:it|target enchantment you control), except [^.\n]+\.) If the token is an Aura\b/' => '$1 If that enchantment is an Aura',
        '/\b(Whenever (?:equipped|enchanted) creature blocks or becomes blocked by a creature, destroy )both creatures\./' => '$1that creature. Destroy enchanted creature.',
        '/\b(put an? \S+ counter on )(?:it|that creature) and (an? \S+ counter on CARDNAME)(?=\.)/' => '$1that creature. Put $2',
        '/\b([Cc]ounter target activated ability from an artifact source) and destroy that artifact if it\'s on the battlefield\./' => '$1. Destroy that artifact.',
        '/\b(It\'s an? [A-Z]\w+ in addition to its other types) and has no abilities\./' => '$1. It loses all abilities.',
        '/\b([Yy]ou may discard (?:your hand|all the cards in your hand)\. If you do, )draw that many cards\b/' => '$1draw X cards, where X is the number of cards discarded this way',
        '/\b(If CARDNAME (?:is|has) [^,."]+, put [^,."]+ counters? on )it(?=, then )/' => '$1CARDNAME',
        '/\b(Whenever CARDNAME [^.\n"]+\. If )(?:its|his|her|their) power is (\d+ or \w+, instead )/' => '$1CARDNAME\'s power is $2',
        '/\btarget ((?:[a-z]+ )?creature you control) other than CARDNAME\b/' => 'another target $1',
        '/\b(target \w+) on the battlefield(?= to (?:its owner\'s hand|their owners\' hands)\b)/' => '$1',
        '/\b(Target opponent reveals their hand\. You draw a card for each [^.\n]+?) in it\./' => '$1 revealed this way.',
        '/\b(on each other creature you control\. You gain \d+ life for each )of those creatures\./' => '$1other creature you control.',
        '/\bThen put all cards revealed this way that weren\'t put onto the battlefield into your graveyard\./' => 'Then put the rest into your graveyard.',
        '/\bcount the number of ([^.\n"]+)\. ([^.\n"]+? with power less than or equal to )that number\b/' => '$2the number of $1',
        '/(As long as there are \w+ or more card types among cards in your graveyard, [^.\n]+? the number of )those card types\./' => '$1card types among cards in your graveyard.',
        '/\bdeals damage equal to the number of cards in target (player|opponent)\'s hand to that player\./' => 'deals damage to target $1 equal to the number of cards in that player\'s hand.',
        '/\b(Until end of turn, CARDNAME becomes an? )([A-Z][\w ]+? creature) with power and toughness each equal to (the number of [^.\n"]+? on )(?:it|him|her|them) and gains (\w+)\. (?:It|He|She)\'s still a planeswalker\./' => '$1X/X $2 with $4, where X is $3CARDNAME. It\'s still a planeswalker.',
        '/\b(All creatures and Vehicles lose indestructible until end of turn), then destroy /' => '$1. Destroy ',
        '/\b(Whenever you cast an? [^,.\n]+ creature spell, )it (gains bloodthirst \d+\.)/' => '$1that spell $2',
        '/\bunless its controller pays \{1\} for each card in your hand\./' => 'unless its controller pays {X}, where X is the number of cards in your hand.',
        '/\b(At the beginning of the draw step of enchanted \w+\'s controller, that player draws )an additional card\./' => '$1a card.',
        // Two bonuses, the one that is counted on its own.
        '/^(Equipped|Enchanted) creature has ([^".\n]+?),? and (?:it )?gets ([^".\n]+(?:, where X is | for each )[^".\n]+)\.$/m' => "$1 creature has $2.\n$1 creature gets $3.",
        '/^As long as enchanted permanent is a creature, it gets (\S+ for each [^".\n]+)\.$/m' => 'Enchanted creature gets $1.',
        // Said more briefly.
        '/\bfor every (?=(?:two|three|four|five|six|seven|eight|nine|ten) )/' => 'for each ',
        '/^Fathomless descent — (?=Enchanted permanent )/m' => '',
        '/^Other Merfolk (?=(?:get|have) )/m' => 'Other Merfolk creatures ',
        '/\bwith lesser mana value than the creature that died\b/' => 'with mana value less than that creature\'s mana value',
        '/\b(target cards from your graveyard on the bottom of your library) in any order(?=\.)/' => '$1',
        '/\bif you drew (\w+ or more cards this turn)\b/' => 'if you\'ve drawn $1',
        '/\b(Counter target spell if) it has the same mana value as (the discarded card)(?=\.)/' => '$1 its mana value is equal to $2\'s mana value',
        '/(?<=stun counters on it\. )If you control that creature,/' => 'If it\'s a creature you control,',
        '/\b(casts) an? (white or blue) (instant or sorcery spell)(?=,)/' => '$1 an $3 that\'s $2',
        // As though it were otherwise.
        '/^Tapped c(reatures you control can block as though they were untapped\.)$/m' => 'C$1',
        '/^As long as e(quipped creature) has defender, it (can attack as though it didn\'t have defender\.)$/m' => 'E$1 $2',
        '/\bYou can spend mana of any type (?=to cast [^.\n"]*spells\.)/' => 'You may spend mana as though it were mana of any color ',
        '/^(Creatures your opponents control can be the targets of spells and abilities)( as though they didn\'t have hexproof\.) Ward abilities of those creatures (don\'t trigger\.)$/m' => "$1$2\nWard abilities of creatures your opponents control $3",
        '/^(Your opponents) and (permanents|creatures)( your opponents control)(?: with hexproof)?( can be the targets [^.\n]+\.)$/m' => "$1$4\n$2$3$4",
        '/^(\{[^\n]+: )Until end of turn, your opponents and c(reatures your opponents control)(?: with hexproof)?( can be the targets [^.\n]+)\.$/m' => '$1Your opponents$3 this turn. C$2$3 this turn.',
        // The one player it attacks.
        '/\b(becomes blocked, it deals \w+ damage to) defending player(?=\.)/' => '$1 each opponent',
        '/\b(attacks, it deals damage) to defending player (equal to the number of \w+ they control)(?=\.)/' => '$1 to each opponent $2',
        '/\b(attacks, it gets [^.\n"]+ cards in) defending player\'s graveyard(?=\.)/' => "$1 your opponents' graveyards",
        '/\b(damage to each opponent equal to the number of [\w ]+?) that opponent controls(?=\.)/' => '$1 your opponents control',
        '/(?<=\. )Activate only as an instant\.$/m' => '',
        // All that was dealt damage.
        '/\b(deals \w+ damage to each )(creature [^.\n"]+)\. Tap those creatures(?=\.)/' => '$1$2. Tap each $2',
        '/\b(CARDNAME|equipped creature|enchanted creature)\'s base (power(?: and toughness)?) becomes? (?=[X\d])/' => '$1 has base $2 ',
        // Each to the hand of its own owner.
        '/\b([Rr]eturn (?:[^.\n"]+ )?'.self::SEVERAL.' (?:other )?target [^.\n"]*? to) their owner\'s hand\b/' => "$1 their owners' hands",
        '/\b([Rr]eturn '.self::SEVERAL.' (?:other )?target [^.\n"]*? you own to) your hand\b/' => "$1 their owners' hands",
        '/\b([Rr]eturn (?:up to one )?target [\w-]+(?: or [\w-]+)?) you own to your hand\b/' => "$1 you own to its owner's hand",
        // What was found, not what the ability is about.
        '/\b([Ss]earch [^.\n]* for an? [^.\n]*card[^.\n]* and exile it\. [^.\n]*\bequal to )(?:its|that card\'s) (power|toughness|mana value)\b/' => "$1the exiled card's $2",
        '/\b([Pp]roliferate), then proliferate again\b/' => '$1 twice',
        '/\b(deals \w+ damage to each opponent\. )Each player dealt damage this way gets\b/' => '$1If a player was dealt damage this way, each opponent gets',
        // The day is no permanent.
        '/^(At [^.\n]*, )it becomes (day|night)(?=\. )/m' => '$1the time becomes $2',
        '/\bthat (?:doesn\'t|don\'t) have (?=[a-z ]+, )/' => 'without ',
        '/^(Whenever a source an opponent controls deals damage to you[^,\n]*, that )source\'s controller\b/m' => '$1player',
        '/\bDestroy all other permanents except for artifacts, lands, and Phyrexians\./' => 'Destroy all other nonartifact, nonland, non-Phyrexian permanents.',
        '/\b(you (?:next )?cast [^,\n]+ from your hand(?: this turn)?), it gains rebound\./' => '$1, that spell gains rebound.',
        '/\b(explores), then it explores again\b/' => '$1. It explores',
        '/^Whenever you play a card, /m' => 'Whenever you play a land or cast a spell, ',
        '/^(CARDNAME (?:has|gets) [^.,"\n]+) during your turn\.$/m' => 'During your turn, $1.',
        '/^(CARDNAME has [^.,"\n]+ as long as) an? ((?:[\w-]+ )?card) is in your graveyard\.$/m' => '$1 there is a $2 in your graveyard.',
        '/\bdestroy that creature and CARDNAME\./' => 'destroy that creature. Destroy CARDNAME.',
        '/\b(all creatures become \w+) and (all lands become \w+)(?=\.$)/m' => '$1. Until end of turn, $2',
        '/\b([Tt]arget|[Ee]ach) (\d+)\/(\d+) creature( you control)?(?= gets?\b)/' => '$1 creature$4 with power $2 and toughness $3',
        // A choice of one of two, made as it resolves or as it is activated.
        '/^((?:[^:\n"]+: )?)(CARDNAME gets) ([+-]\d+\/[+-]\d+) or ([+-]\d+\/[+-]\d+) until end of turn\.$/m' => "$1Choose one —\n• $2 $3 until end of turn.\n• $2 $4 until end of turn.",
        '/^([^:\n"]+: )(Put an? (\S+ )counter on CARDNAME) or remove (?:one|an? \S+ counter) from it\.$/m' => "$1Choose one —\n• $2.\n• Remove a $3counter from CARDNAME.",
        '/^((?:[^:\n"]+: |When(?:ever)? [^,.\n"]+, )?)[Cc]reate (?:your choice of )?(an? \w+ token)(?:, (an? \w+ token))?,? or (an? \w+ token)\.$/m' => "$1Choose one —\n• Create $2.\n• Create $3.\n• Create $4.",
        '/\bIf that permanent (?=(?:is|was) an? )/' => 'If it ',
        '/(?<=their hand\. You choose a card from it\. )That player shuffles that card into their library\./' => 'That player puts that card on the bottom of their library. That player shuffles.',
        // What was sacrificed, removed or chosen just before.
        '/\b(sacrifices an? (?:[\w-]+ )?creature(?: of their choice| with the greatest power among creatures they control)?\. You (?:gain life|draw cards) equal to )(?:that creature\'s|its) (power|toughness)\b/' => '$1the greatest $2 among creatures sacrificed this way',
        '/^(Remove all [^.\n"]*?counters from [^.\n"]+\. )Draw that many cards\./m' => '$1Draw a card for each counter removed this way.',
        '/^(Draw a card for each )(creature you control[^.\n"]*)\. Those creatures (gain) /m' => '$1$2. Each $2 $3s ',
        '/^(Search target [^.\n"]+ and exile it\. )(You gain life equal to )its (mana value\. )(Then that player shuffles\.)/m' => "$1$4 $2the exiled card's $3",
        '/^Choose ((?:up to \w+|one or two|\w+) target [^.\n"]+)\. (Return|Exile|Destroy) them( [^.\n"]+)?\.$/m' => '$2 $1$3.',
        '/^(You (?:gain life|draw cards)|Draw cards) equal to (target [^.\n"]+?)\'s (power|toughness|mana value)\./m' => "Choose $2. $1 equal to that creature's $3.",
        '/^(You (?:gain life|draw cards)|Draw cards) equal to the (power|toughness|mana value) of (target [^.\n"]+)\./m' => "Choose $3. $1 equal to that creature's $2.",
        '/^(Each player may [^.\n"]+?)(?:\. E|, then e)ach player who does ([\w-]+?)s (?=\w+ cards)/m' => '$1. If they do, they $2 ',
        "/^(You have no maximum hand size) and (don't lose the game for having 0 or less life\\.)$/m" => "$1.\nYou $2",
        '/(?<= damage to )the (?:land|creature|permanent|artifact)(?=\'s controller\b)/' => 'that permanent',
        // Whose power it is, of a spell that has none.
        '/^((?!When)[^.\n"]*\btarget (?:[\w-]+ )+creature\b[^.\n"]*\. (?:It can\'t be regenerated\. )?You gain life equal to )its (?=(?:power|toughness|mana value)\.)/m' => '$1that creature\'s ',
        '/^((?!When)[^.\n"]*\btarget (?:[\w-]+ )*creature\b[^.\n"]*\. (?:You d|D)raw cards equal to )its (?=(?:power|toughness|mana value)\.)/m' => '$1that creature\'s ',
        '/^(Put [^.\n"]+ on target creature you control), then it (?=deals damage equal to its power to target )/m' => '$1. It ',
        // One comma ends what is asked.
        '/\b(If (?:it|that \w+)(?:\'s| is| was) an? [A-Z]\w+), (?=[A-Z]\w+, (?:[A-Z]\w+, )?or [A-Z]\w+, )/' => '$1 or ',
        '/\b(If (?:it|that \w+)(?:\'s| is| was) an? (?:[A-Z]\w+ or )?[A-Z]\w+), (?:or )?(?=[A-Z]\w+, (?:or [A-Z]\w+, )?(?!or ))/' => '$1 or ',
        '/\b(If (?:it|that \w+)(?:\'s| is| was) an? (?:[A-Z]\w+ or )+[A-Z]\w+), or (?=[A-Z]\w+, )/' => '$1 or ',
        // One of each to the hand of its own owner.
        '/^(Return|Put) ((?:up to one )?target [^.\n"]+?) and ((?:up to one )?target [^.\n"]+?) (to|on top of|on the bottom of) their owners\' (hand|librar)(?:s|ies)\.$/m' => "$1 $2 $4 its owner's $5@. $1 $3 $4 its owner's $5@.",
        // All but some.
        '/\b(all|each) ((?:other )?[\w-]+) except for (lands|tokens) and (lands|tokens)(?=[. ])/' => "$1 $2 that aren't $3 or $4",
        '/\beach creature except for (token)s you control(?=\.)/' => 'each creature your opponents control and each non$1 creature you control',
        '/\beach creature except for creatures you control with (\w+)(?=\.)/' => 'each creature your opponents control and each creature you control without $1',
        // What is one of two, among what you control.
        '/^((?:[A-Z][a-z]+ creatures|[A-Z][a-z]+s)) you control and ((?:other )?[A-Z][a-z]+s) you control (?=ha|ge)/m' => '$1 and $2 you control ',
        // It enchants a creature, whatever else it could.
        '/^Enchanted permanent (?=gets [+-])/m' => 'Enchanted creature ',
        // What it says of itself as it attacks.
        '/^(Whenever CARDNAME attacks, (?:(?:(?!\btarget )[^.\n"])+ if|switch) )its (?=power)/m' => "$1CARDNAME's ",
        '/^(At the beginning of your upkeep, [^.\n"]+ on equipped creature if )it\'s (?=\w+\.$)/m' => '$1equipped creature is ',
        '/\b(more cards) in your hand(?=\.$)/m' => '$1 in hand',
        '/\beach opponent who doesn\'t control ([^.,\n"]+?) (loses|discards) ([^.,\n"]+)\.$/m' => "each opponent $2 $3 if they don't control $1.",
        '/(?<=^|^• )((?:Draw|You draw) cards|Discard your hand, then draw cards)( equal to the number of cards in )target opponent\'s hand\.$/m' => "Choose target opponent. $1$2that player's hand.",
        '/(?<=\btapped )(artifact), (creature), and (land)(?= you control\b)/' => '$1, tapped $2, and tapped $3',
        '/^Sacrifice any number of lands, then add that much \{C\}\.$/m' => 'Sacrifice any number of lands. Add {C} for each land sacrificed this way.',
        '/(?<=^|\. )Exile all cards from all hands and graveyards\./m' => 'Each player exiles all cards from their hand. Exile all cards from all graveyards.',
        '/(?<=^|\. )Exile all cards from all hands\./m' => 'Each player exiles all cards from their hand.',
        '/\b(Other|other) (snow) and ([A-Z][a-z]+) creatures\b/' => '$1 creatures that are $2 or $3',
        // Who does it is you, in any case.
        '/(?<=, |and |then |Then )you (?=(?:'.self::YOURS.')\b)/' => '',
        '/^Shuffle your library, then (?=exile )/m' => 'Shuffle your library. ',
        // What is done to cards in exile.
        '/\bput into exile this way\b/' => 'exiled this way',
        '/\b([Rr]eturn all cards exiled with CARDNAME to their owners\' hands) and you lose that much life\./' => '$1. You lose life equal to the number of cards returned this way.',
        '/\bReturn CARDNAME and the exiled card to their owner\'s hand\./' => "Return CARDNAME to its owner's hand. Return the exiled card to its owner's hand.",
        '/^(When CARDNAME dies or is put into exile) while its power is (\d+ or greater), /m' => '$1, if its power was $2, ',
        '/\b(Each of them) is an? (?=\d+\/\d+ [A-Z][^.\n"]+ in addition to its other types\.)/' => '$1 becomes a ',
        '/^(Whenever CARDNAME deals combat damage to a player, [^.\n"]*? with mana value )X or less ([^.,\n"]+), where X is the amount of damage CARDNAME dealt to that player\./m' => '$1less than or equal to that damage $2.',
        // There is one opponent.
        '/\bfor each opponent, you may put up to one target creature card from that player\'s graveyard\b/' => "you may put up to one target creature card from an opponent's graveyard",
        '/\bfor each opponent, create (an? [^.,\n"]+ token) that\'s tapped and attacking that player(?: or a planeswalker they control)?\./' => "create $1 that's tapped and attacking.",
        '/\bfor each opponent, create a tapped token that\'s a copy of ([^.,\n"]+?) attacking that opponent\./' => "create a tapped and attacking token that's a copy of $1.",
        '/\bfor each opponent, (you create [^.,\n"]+?) unless that player sacrifices\b/' => '$1 unless an opponent sacrifices',
        '/\bfor each opponent, choose up to one target creature they control (with an? \w+ counter on it)\. That creature\'s owner puts it\b/' => 'the owner of up to one target creature an opponent controls $1 puts it',
        '/\bput target card from an opponent\'s graveyard on the bottom of their library\b/' => "put target card from an opponent's graveyard on the bottom of its owner's library",
        '/\ball cards that are (\w+) or (\w+) from all graveyards\b/' => 'all $1 or $2 cards from all graveyards',
        // A token whose quoted ability stands before what follows.
        '/ tokens? with "[^"\n]+\K,"(?= where X is )/' => '.",',
        // What one of two does.
        '/, create an? (Food|Treasure|Clue|Blood|Map) token or an? (Food|Treasure|Clue|Blood|Map) token\.$/m' => ", choose one —\n• Create a $1 token.\n• Create a $2 token.",
        '/: Move a (\+1\/\+1|[a-z]+) counter from (target [^.\n"]+?) onto CARDNAME\./' => ': Remove a $1 counter from $2. If you do, put a $1 counter on CARDNAME.',
        '/\. Then draw a card if (CARDNAME|it) (has [^.\n"]+)\. If (?:it|CARDNAME) doesn\'t, /' => '. Then if $1 $2, draw a card. Otherwise, ',
        '/(\bexile (?:another )?target [^.\n"]+\. )If (?:it was under your control|you controlled it), return it (?=to the battlefield tapped\.)/' => '$1If you controlled it, return the exiled card ',
        '/\bIf (it|that \w+) was under your control, /' => 'If you controlled $1, ',
        '/\byou may draw cards equal to its power\. If you do, discard that many cards\./' => 'you may draw X cards, where X is its power. If you do, discard X cards.',
        '/\bspell that\'s one or more colors\b/' => 'colored spell',
        '/, investigate once for each opponent who has more cards in hand than you\./' => ', if an opponent has more cards in hand than you, investigate.',
        // With no card in hand, neither does anything.
        '/^(When CARDNAME enters, put a \+1\/\+1 counter on it for each card in your hand\. )If you do, discard /m' => '$1Discard ',
        '/^Choose (target creature)\. (Mill \w+ cards, then put a \+1\/\+1 counter on )that creature /m' => '$2$1 ',
        '/\b([A-Z][a-z]+ creatures you control)( get \+X\/\+X until end of turn, where X is the number of colors among )those creatures\./' => '$1$2$1.',
        '/, where X is the mana value of that spell\. They gain (?=[a-z ]+ until end of turn\.)/' => ", where X is that spell's mana value. Those tokens gain ",
        '/(?<=\bnumber of )(\w+ creatures you control) other than CARDNAME\b/' => 'other $1',
        '/^(Each ([A-Z][a-z]+) you control) has ([a-z ]+), (attacks each combat if able), and gets \+X\/\+0, where X is the number of other \2s you control\.$/m' => "$1 has $3 and $4.\n$1 gets +1/+0 for each other $2 you control.",
        '/\bcreature it\'s blocking\b/' => 'creature blocked by it',
        '/\bgets \+X\/\+Y until end of turn, where X is (the exiled creature card\'s )power and Y is its toughness\./' => "gets +X/+0 until end of turn, where X is the exiled card's power. CARDNAME gets +0/+X until end of turn, where X is the exiled card's toughness.",
        '/\bthe power of the card you exiled\b/' => 'the power of the card exiled this way',
        '/\b(draw a card), then y(ou may discard any number of [^.\n"]*cards)\. When you discard one or more cards this way, /' => '$1. Y$2. When you do, ',
        '/\byou may gain life equal to the power of (target creature you control)\./' => 'choose $1. You may gain life equal to its power.',
        '/\b(Target player sacrifices a creature of their choice), then gains life equal to that creature\'s toughness\./' => '$1. That player gains life equal to the toughness of the creature sacrificed this way.',
        '/^(Whenever [^.\n"]+, )CARDNAME deals damage to that player unless (?:they|that player) controls? /m' => '$1CARDNAME deals damage to that player unless they control ',
        '/^(At the beginning of each player\'s upkeep, )(CARDNAME deals \d+ damage to that player) unless they control (\w+) or more ([^.,\n"]+)\./m' => "$1if that player controls $3@ or fewer $4, $2.",
        '/^(\{T\}: Add X) (\{[WUBRG]\}) or X (\{[WUBRG]\})(, where X is [^.\n"]+\.)$/m' => "$1 $2$4\n{T}: Add X $3$4",
        '/\bShuffle CARDNAME and (target \w+) into their owners\' libraries\b|\b[Pp]ut CARDNAME and (target \w+) on top of their owners\' libraries, then those players shuffle their libraries\b/' => "Shuffle CARDNAME and $1$2 into their owners' libraries",
        // The greatest there is, or the least.
        '/\b(an opponent controls with )the greatest power among creatures that player controls dies\b/' => '$1power equal to the greatest power among creatures your opponents control dies',
        '/\b([Aa]n?|[Tt]he|[Ee]ach|target) ((?:nonland )?(artifact|creature|permanent)) with the (greatest|highest|least|lowest) (power|toughness|mana value)(?! or | among )/' => '$1 $2 with $5 equal to the $4 $5 among $2s on the battlefield',
        '/\bthe ((?:nonland )?(?:artifact|creature|permanent)) with the greatest (power|mana value) or tied for the greatest \2\b/' => 'a $1 with $2 equal to the greatest $2 among $1s on the battlefield',
        '/\bthe creature card in your graveyard with the greatest power\. If two or more cards are tied for greatest power, you choose one of them\./' => 'a creature card with power equal to the greatest power among creature cards in your graveyard from your graveyard.',
        '/\bif it has the least power or is tied for least power among /' => 'if it has power equal to the least power among ',
        '/\bif enchanted permanent is a creature with the greatest power among /' => 'if enchanted permanent is a creature with power equal to the greatest power among ',
        // What was discarded.
        '/(\bdiscard an? [^.,\n"]+\. If you do, search your library for an? [^.,\n"]+?) with the same mana value as that card\b/' => "$1 with mana value equal to the discarded card's mana value",
        '/(\bThen you may discard an? [^.,\n"]+\. When you )discard a card this way, /' => '$1do, ',
        '/^(At the beginning of each opponent\'s upkeep, )(CARDNAME deals \d+ damage to that player) unless they have exactly three or exactly four cards in hand\.$/m' => "$1if that player has two or fewer cards in hand, $2.\n$1if that player has five or more cards in hand, $2.",
        '/\bUntil end of turn, that creature gets (\+\d+\/\+\d+), gains ([a-z ]+) if it\'s (\w+), and gains ([a-z ]+) if it\'s (\w+)\./' => "That creature gets $1 until end of turn. If it's $3, it gains $2 until end of turn. If it's $5, it gains $4 until end of turn.",
        '/\b(you control (?:is|are)) all colors(?=\.)/' => '$1 white, blue, black, red, and green',
        '/^(\{[^:\n]+\}: Return CARDNAME) to its owner\'s hand\. Activate only if CARDNAME is on the battlefield or in your graveyard\.$/m' => "$1 to its owner's hand.\n$1 from your graveyard to your hand.",
        '/\bcreate ([A-Z]\w+), a legendary (\d+\/\d+ [^.,"\n]+?creature token)\. \1 enters tapped and attacking\./' => 'create a tapped and attacking legendary $2 named $1.',
        '/(\btoken, where X is ([^.\n"]+)\. )It deals X damage to you\./' => '$1CARDNAME deals X damage to you, where X is $2.',
        // Each of the two players on their own.
        '/^At the beginning of each player\'s end step, that player draws a card\. If the player is your opponent and has (\w+ or more cards in hand), (CARDNAME deals \d+ damage to that player)\.$/m' => "At the beginning of your end step, draw a card.\nAt the beginning of each opponent's end step, that player draws a card. If an opponent has $1, $2.",
        '/\b([A-Z][a-z]+s you control) other than CARDNAME (get|gain)\b/' => 'other $1 $2',
        '/\b(destroy that (creature|permanent)\. )The \2 can\'t be regenerated\./' => "$1It can't be regenerated.",
        '/\bexile all cards from your library( face down)?(?=[.,])/' => 'exile the top X cards of your library$1, where X is the number of cards in your library',
        '/\bYou may change any targets of target\b/' => 'You may choose new targets for target',
        '/\bWhenever a (\w+) becomes blocked, that \1 gets\b/' => 'Whenever a $1 becomes blocked, it gets',
        '/\b([Pp]ut [^.,\n"]+? counters? on (?:that|target) creature) and (each other creature you control that shares a creature type with it)\./' => '$1. Put a +1/+1 counter on $2.',
        '/\bdestroy the (creature with power equal to the least power among creatures on the battlefield)\. (It can\'t be regenerated\. )If two or more creatures are tied for least power, you choose one of them\./' => 'choose a $1. Destroy it. $2',
        '/, up to X (target [^.,\n"]+?) get (\+X\/\+[X0] until end of turn)(, where X is [^.\n"]+)\./' => ', choose up to X $1$3. They get $2$3.',
        '/\breturn to your hand (a creature card with [^.\n"]+? from your graveyard)\./' => 'return $1 to your hand.',
        '/\b([Cc]hoose an? [\w ]+?) you don\'t control\./' => '$1 an opponent controls.',
        '/\bland token named (\w+) that is every basic land type\b/' => 'Plains Island Swamp Mountain Forest land token named $1',
        '/\b([Aa]s long as )you\'ve put one or more (\S+) counters on CARDNAME this turn\b/' => '$1you put a $2 counter on CARDNAME this turn',
        '/^(Each enchantment deals \d damage to its controller), then each Aura /m' => '$1. Then each Aura ',
        '/\bEach (creature|enchantment) deals (\d+) damage to its controller\./' => 'Each $1 you control deals $2 damage to you. Each $1 an opponent controls deals $2 damage to each opponent.',
        '/\bPut twice X (\w+) counters on it\./' => 'Put X $1 counters on it. Put X $1 counters on it.',
        // `Remove two +1/+1 counters from CARDNAME: It gets …`: the cost names it.
        '/^([^:\n"]*\bCARDNAME: )It (?=gets |gains )/m' => '$1CARDNAME ',
        // A number said in full: `a number of +1/+1 counters equal to its power on each creature you control`.
        '/\b([Pp]ut|[Dd]istribute) a number of (\S+) counters equal to ([^.,]+?) (on each|among) ([^.\n]+?)(?=\.(?: |$))/m' => '$1 X $2 counters $4 $5, where X is $3',
        '/\bif a creature named ([^,.\n]+?) is on the battlefield\b/' => 'if there is a creature named $1 on the battlefield',
        '/(?<=[.] )You add (?=\{[^.\n]+ and draw )/' => 'Add ',
        '/\bthat doesn\'t have an? (\S+) counter on it(?=\.$)/m' => 'without a $1 counter on it',
        '/^Whenever you draw your first or second card each turn, (.+)$/m' => "Whenever you draw your first card each turn, $1\nWhenever you draw your second card each turn, $1",
        // `At the beginning of each combat, choose first strike, vigilance, or lifelink. Creatures you control gain that ability until end of turn.`
        '/\bchoose ((?:[a-z ]+, )+or [a-z ]+|[a-z ]+ or [a-z ]+)\. Creatures you control gain that ability until end of turn\./' => 'creatures you control gain your choice of $1 until end of turn.',
        '/\b([Dd]raw a card if [^.\n]+\. )If you don\'t draw a card this way, /' => '$1Otherwise, ',
        '/\bput another (\S+ counter on (?:CARDNAME|it|that creature))(?=\.)/' => 'put a $1',
        // `CARDNAME also deals 2 damage`: as well as what it did before.
        '/\bCARDNAME also deals\b/' => 'CARDNAME deals',
        // `choose target artifact card in your graveyard. You may sacrifice an artifact. If you do, return the chosen card …`: its target is chosen first anyway.
        '/\bchoose target ([a-z ]*card) in your graveyard\. You may ([^.\n]+)\. If you do, return the chosen card to\b/' => 'you may $2. If you do, return target $1 from your graveyard to',
        '/^(At [^,\n]+), (.+)\. This ability triggers only if CARDNAME is on the battlefield or if CARDNAME is in your graveyard and ([^.\n]+)\.$/m' => "$1, $2.\n$1, if CARDNAME is in your graveyard and $3, $2.",
        '/\bfor each ([^.,\n]+? you control) other than CARDNAME\b/' => 'for each other $1',
        '/(: CARDNAME becomes an artifact creature\. Put an? \S+ counter on )it\b/' => '$1CARDNAME',
        '/\b(exiled with CARDNAME, sacrifice )it(\. If you do, return )those cards (?=to )/' => '$1CARDNAME$2all cards exiled with CARDNAME ',
        '/\ba (white|blue|black|red|green) creature card or an artifact creature card\b/' => 'a creature card that\'s $1 or an artifact',
        '/\bas long as (\w+) or more creatures are blocking it\b/' => 'as long as there are $1 or more creatures blocking it',
        '/^(When CARDNAME dies, [^\n]*?\bexile )CARDNAME from your graveyard(?=\.$)/m' => '$1it',
        '/\bThen destroy all other creatures if its power is exactly (\d+)\./' => 'If CARDNAME\'s power is $1, destroy all other creatures.',
        '/\bthe mana value of the discarded card\b/' => 'the discarded card\'s mana value',
        '/\bAdd an amount of (\{[WUBRG]\}) equal to (the sacrificed [^.\n]+)\./' => 'Add X $1, where X is $2.',
        '/\b([Pp])ut (a \S+ counter and an? \S+ counter) on (that creature) and (a \S+ counter and an? \S+ counter) on CARDNAME\./' => '$1ut $2 on $3. Put $4 on CARDNAME.',
        '/\b(there are \w+ or more (\w+) counters on (?:it|her|him), remove )those counters and (?:it|she|he) deals\b/' => '$1all $2 counters from it and CARDNAME deals',
        '/\b(has one or more (\S+) counters on it, you may remove )all of them\b/' => '$1all $2 counters from CARDNAME',
        '/\b([Ee]xile|[Dd]estroy) each other ((?:nonland |noncreature )?(?:permanent|creature|artifact|enchantment)) with (power|toughness|mana value) (less|greater) than or equal to\b/' => '$1 all other $2s with $3 $4 than or equal to',
        '/\b([Pp])ut (an? \S+ counter or an? \S+(?: strike)? counter) on (?=it\b|that |target )/' => '$1ut your choice of $2 on ',
        '/^C(reatures [^.\n]*?you control (?:of the chosen type )?)(get [+-]\d+\/[+-]\d+)\. (As long as [^.,\n]+, )they also (have [^.\n"]+)\.$/m' => "C$1$2.\n$3c$1$4.",
        '/(\bremove all \+1\/\+1 counters from CARDNAME), and it deals that much damage to\b/' => '$1 and CARDNAME deals damage equal to the number of counters removed this way to',
        '/(?<=, )you earthbend (?=\d|X)/' => 'earthbend ',
        '/\ba (non\w+) spell or an? ([A-Z][a-z]+) spell(?=[,.])/' => 'a $1 or $2 spell',
        '/\bWhenever a player or permanent becomes the target of ([^,\n]+)/' => 'Whenever a player becomes the target of $1 or a permanent becomes the target of $1',
        '/\bWhenever (a creature you control) or (a creature spell you control) becomes the target of ([^,\n]+)/' => 'Whenever $1 becomes the target of $3 or $2 becomes the target of $3',
        '/(?<=\. )Return that card to the battlefield instead if ([^.\n]+)\./' => 'If $1, return that card to the battlefield instead.',
        '/^(Whenever equipped creature becomes blocked by [^,\n]+, )it (?=gains )/m' => '$1equipped creature ',
        '/^([^:\n"]*, Exert CARDNAME: )It (?=deals )/m' => '$1CARDNAME ',
        '/^([^:\n"]*\bCARDNAME: )Return it to its owner\'s hand\.$/m' => '$1Return CARDNAME to its owner\'s hand.',
        '/\bTarget creature you control other than CARDNAME\b/' => 'Another target creature you control',
        '/: Choose ([a-z ]+ or [a-z ]+)\. Creatures you control gain that ability until end of turn\./' => ': Creatures you control gain your choice of $1 until end of turn.',
        '/\bonto the battlefield tapped and attacking that (?:opponent|player)\b/' => 'onto the battlefield tapped and attacking',
        '/\b([Tt]ap enchanted (permanent|creature)\. If )it\'s an? ([A-Z]\w+), unattach it\./' => '$1enchanted $2 is an $3, unattach it.',
        '/\byou don\'t control another (?=[A-Z][a-z]+\b)/' => 'you control no other ',
        '/(?<=, )sacrifice CARDNAME\. If you do, (?=[^.\n"]*\bthat creature\b)/' => 'sacrifice CARDNAME. If a permanent was sacrificed this way, ',
        '/\b(you may have CARDNAME deal damage to target player equal to the number of cards in )that player\'s hand\b/' => '$1their hand',
        '/\bthe player or planeswalker (?:that|this) creature is attacking\b/' => 'the player or planeswalker it\'s attacking',
        '/\b(You control enchanted )artifact creature(?=\.$)/m' => '$1creature',
        '/\bCARDNAME is also an? ((?:[A-Z]\w+, )*and [A-Z]\w+|[A-Z]\w+)(?=\.)/' => 'CARDNAME is a $1 in addition to its other types',
        '/\beach opponent also discards\b/' => 'each opponent discards',
        '/^CARDNAME and enchanted creature each get \+1\/\+1 for each (\w+) you control and \+1\/\+1 for each ([A-Z]\w+) you control\.$/m' => "CARDNAME gets +1/+1 for each $1 you control.\nCARDNAME gets +1/+1 for each $2 you control.\nEnchanted creature gets +X/+X, where X is the number of $1s you control plus the number of $2s you control.",
        '/^You can cast spells only during your turn and you can cast no more than (\w+) spells each turn\.$/m' => "You can cast spells only during your turn.\nYou can't cast more than $1 spells each turn.",
        '/\bcontrol no (\w+) other than CARDNAME\b/' => 'control no other $1',
        '/\bWhenever you lose life, sacrifice a permanent for each 1 life you lost\./' => 'Whenever you lose life, sacrifice that many permanents.',
        '/^You, planeswalkers you control, and other creatures you control have hexproof\.$/m' => "You have hexproof.\nPlaneswalkers you control have hexproof.\nOther creatures you control have hexproof.",
        '/(\bbecomes blocked by a creature, )the blocking creature (?=gets |gains )/' => '$1that creature ',
        '/^Players play with the top card of their libraries revealed\.$/m' => "Play with the top card of your library revealed.\nYour opponents play with the top card of their libraries revealed.",
        '/\b(Whenever an [A-Z]\w+ you control deals damage to a creature, )that [A-Z]\w+ deals that much damage to that creature\'s controller\./' => '$1it deals that much damage to that creature\'s controller.',
        '/\btarget enchanted creature or enchantment creature\b/' => 'target creature that\'s enchanted or an enchantment',
        '/\bCreatures you don\'t control get (\S+ for each \w+ counter on )them\./' => 'Each creature your opponents control gets $1it.',
        '/\bif you control (no other permanents) and have no cards in hand\b/' => 'if you have no cards in hand and you control $1',
        // `if there are fewer than six creature cards in your graveyard`
        '/\b((?:there are|you control) )fewer than (two|three|four|five|six|seven|eight)(?= )/' => '$1$2@ or fewer',
        // Nykthos: one ability for each color.
        '/^([^:\n"]+: )Choose a color\. Add an amount of mana of that color equal to your devotion to that color\.$/m' => "$1Add an amount of {W} equal to your devotion to white.\n$1Add an amount of {U} equal to your devotion to blue.\n$1Add an amount of {B} equal to your devotion to black.\n$1Add an amount of {R} equal to your devotion to red.\n$1Add an amount of {G} equal to your devotion to green.",
        '/\breturn to your hand all cards in your graveyard that you cycled or discarded this turn\./i' => 'Return all cards that you discarded this turn from your graveyard to your hand.',
        '/\bEach player returns to the battlefield all ([^.\n]+? cards) in their graveyard that were put there from the battlefield this turn\./' => 'Return all $1 in all graveyards that were put there from the battlefield this turn to the battlefield under their owners\' control.',
        '/\b(equal to the )total (number of cards in all players\' hands)\b/' => '$1$2',
        // Equipment is attached to it when it is equipped by it: `As long as an Equipment named Groom's Finery is attached to a creature you control, …`
        '/\b([Aa]s long as )an (Equipment named [^,\n]+?) is attached to a creature you control(?=[,.])/' => '$1you control a creature with an $2 attached to it',
        '/^(Spells and abilities your opponents control can\'t cause you to )(discard cards) or (sacrifice permanents)\.$/m' => "$1$2.\n$1$3.",
        '/(\bExile target creature card from a graveyard\. [^.\n]+?, where X is )the power of the card you exiled\./' => '$1that card\'s power.',
        '/(\bsacrifices an? [^.\n]+\. CARDNAME deals damage to that player equal to )that permanent\'s mana value\./' => '$1the mana value of the permanent sacrificed this way.',
        '/\bif CARDNAME is the only creature card in your graveyard, you may return CARDNAME to the battlefield\./' => 'if CARDNAME is in your graveyard and there is exactly one creature card in your graveyard, you may return it to the battlefield.',
        '/\bIf you win, creatures that player controls don\'t untap during the player\'s next untap step\./' => 'If you win, creatures your opponents control don\'t untap during their next untap steps.',
        '/\b([Aa]t the beginning of your next main phase, (?:you may )?add )an amount of (\{[WUBRGC]\}) equal to (that spell\'s mana value)\./' => '$1X $2, where X is $3.',
        '/\badd an amount of (\{[WUBRGC]\}) equal to (the amount of mana spent to cast that spell) at the beginning of your next main phase\./' => 'at the beginning of your next main phase, add X $1, where X is $2.',
        '/\bIf (?:that|the) spell is countered this way, (?=its controller )/' => 'If a spell was countered this way, ',
        '/\bIf you control an? (\w+) or returned an? (\w+) card to your hand this way, /' => 'If you control a $1 or if you returned a $2 card to your hand this way, ',
        '/\bWhenever a creature with (\w+) blocks or becomes blocked by CARDNAME, /' => 'Whenever CARDNAME blocks or becomes blocked by a creature with $1, ',
        '/\b(CARDNAME has base power and toughness \d+\/\d+) and they gain /' => '$1 and gains ',
        '/\bA creature destroyed this way can\'t be regenerated\./' => 'It can\'t be regenerated.',
        '/\bfateseal (\w+)\b/' => 'look at the top $1 cards of an opponent\'s library, then put any number of them on the bottom of that library and the rest on top in any order',
        '/\bgain all basic land types\b/' => 'are every basic land type in addition to their other types',
        '/^At the beginning of your end step, if you sacrificed one or more permanents this turn, CARDNAME deals that much damage to any target\.$/m' => 'At the beginning of your end step, if you sacrificed one or more permanents this turn, CARDNAME deals X damage to any target, where X is the number of permanents you sacrificed this turn.',
        '/^(Target creature you control) fights (target creature you don\'t control)\.\n(?:[A-Z]\w+ — )?(The creature you control [^.\n]+) before it fights if ([^.\n]+)\.$/m' => 'Choose $1 and $2. If $4, $3. Then those creatures fight each other.',
        '/^(Choose target creature you control and target creature (?:an opponent controls|you don\'t control)\.)\n(?:[A-Z]\w+ — )?([^\n]+)\n(?=The creature you control [^\n]+$)/m' => '$1 $2 ',
        '/\bEach equipped creature and Equipment you control (gains [^.\n]+)\./' => 'Each equipped creature you control $1. Each Equipment you control $1.',
        '/^At the beginning of your end step, if there are cards exiled with CARDNAME, put them into their owner\'s graveyard, then CARDNAME deals that much damage to each opponent\.$/m' => 'At the beginning of your end step, if there are cards exiled with CARDNAME, put the cards exiled with CARDNAME into their owners\' graveyards. CARDNAME deals damage to each opponent equal to the number of cards binned this way.',
        '/\bCARDNAME deals damage equal to the number of (\w+ counters on it) to target player and that much damage to up to one target creature\./i' => 'CARDNAME deals X damage to target player and X damage to up to one target creature, where X is the number of $1.',
        '/\bIt deals damage equal to the number of (\w+) counters on it to target player and that much damage to up to one target creature\./' => 'CARDNAME deals X damage to target player and X damage to up to one target creature, where X is the number of $1 counters on CARDNAME.',
        '/^(Enchanted creature gets [^\n]+(?:\.|\.")) It\'s (an? (?:[A-Z]\w+ )+in addition to its other types\.)$/m' => "$1\nEnchanted creature is $2",
        '/\byou may discard your hand and draw cards equal to the damage dealt to target opponent this turn\./' => 'choose target opponent. You may discard your hand. If you do, draw cards equal to the amount of damage dealt to your opponents this turn.',
        '/^Whenever a creature you control deals combat damage during your turn, put /m' => 'Whenever a creature you control deals combat damage, if it\'s your turn, put ',
        '/\b(return target Equipment card from your graveyard to the battlefield) attached to CARDNAME\./' => '$1, then attach it to CARDNAME.',
        '/\bIf that permanent\'s mana value (?=was )/' => 'If its mana value ',
        '/\bWhen that creature dies this turn, exile its controller\'s graveyard\./' => 'When that creature dies this turn, its controller exiles their graveyard.',
        '/\bWhen that creature dies this turn, you earthbend /' => 'When that creature dies this turn, earthbend ',
        '/\bThat player investigates for each nontoken creature exiled this way\./' => 'Its controller investigates X times, where X is the number of nontoken creatures exiled this way.',
        '/\bwith base power and toughness each equal to X plus 1\./' => 'with base power and toughness X/X, where X is 1 plus X.',
        '/^(Target opponent reveals their hand\. You may choose [^.]+ from it\. )If you do, that player discards that card\. If you don\'t, (?!that player )/m' => '$1That player discards that card. If no cards were discarded this way, ',
        '/^Whenever you cycle CARDNAME or cycle another card while CARDNAME is on the battlefield, ([^\n]+)$/m' => "When you cycle CARDNAME, $1\nWhenever you cycle another card, $1",
        '/\bput two \+1\/\+1 counters on that token for each spell you\'ve cast this turn other than the first\./' => 'put X +1/+1 counters on that token, where X is twice the number of other spells you\'ve cast this turn.',
        '/\bIf you return (a [^.,]+ card) to your hand this way, /' => 'If you returned $1 to your hand this way, ',
        '/(?<!upkeep of )\benchanted artifact\'s controller\b/i' => 'the controller of enchanted artifact',
        '/\bcontrols an enchantment or an enchanted permanent\b/' => 'controls an enchantment or enchanted permanent',
        '/\bIf CARDNAME was kicked, instead it deals (\d+ damage to that permanent or player) and the damage can\'t be prevented\./' => 'If CARDNAME was kicked, instead it deals $1. The damage can\'t be prevented if it was kicked.',
        '/\byou may put it onto the battlefield and return CARDNAME to its owner\'s hand\./' => 'you may put it onto the battlefield. If you do, return CARDNAME to its owner\'s hand.',
        '/\b(attacks, choose target creature an opponent controls\. Tap it), then you may (sacrifice an artifact or creature\. If you do, put a stun counter on )the chosen creature\./' => '$1. You may $2that creature.',
        '/\bdeals damage to target creature equal to 2 or the greatest power among (\w+)s you control, whichever is greater\./' => 'deals 2 damage to target creature. If you control a $1 with power 3 or greater, CARDNAME deals damage equal to the greatest power among $1s you control to that creature instead.',
        '/\bon target creature you control, then double the number of \+1\/\+1 counters on each creature that had a \+1\/\+1 counter put on it this way\./' => 'on target creature you control, then double the number of +1/+1 counters on that creature.',
        '/\n(?:Ferocious — )?(If you control [^,]+, )you may put two creature cards onto the battlefield instead of one\./' => ' $1put up to two creature cards from among them onto the battlefield instead.',
        '/\bUntil end of turn, those creatures gain ("[^"]+"|\w+)\.?(?=\s|$)/m' => 'Those creatures gain $1 until end of turn.',
        '/\bdeals that amount of damage to target creature that player controls\b/' => 'deals that much damage to target creature an opponent controls',
        '/\bTarget opponent sacrifices an? (\w+) of their choice (that [^.,]+)\. (If you control [^.,]+), that player sacrifices two of those \w+ of their choice instead\./' => 'Target opponent sacrifices a $1 of their choice $2. $3, that player sacrifices two $1s of their choice $2 instead.',
        '/, search that player\'s graveyard, hand, and library for any number of cards with the same name as the exiled card, exile those cards, then that player shuffles\./' => ', search that player\'s graveyard, hand, and library for any number of cards with the same name as that card and exile them. Then that player shuffles.',
        '/\bIf CARDNAME was kicked, search your library for two basic land cards instead of one\./' => 'If CARDNAME was kicked, instead search your library for two basic land cards, reveal them, put them into your hand, then shuffle.',
        '/\bPut one of (?:those cards|them) into your hand, one into your graveyard, and one on the bottom of your library\./' => 'Put one of them into your hand. Put one of them into your graveyard. Put the rest on the bottom of your library.',
        '/\bIf you do, put a \+1\/\+1 counter on each of those \w+s\./' => 'If you do, put a +1/+1 counter on each creature tapped this way.',
        '/\bChoose two target creature cards in your graveyard\. Sacrifice a creature\. If you do, return the chosen cards to the battlefield tapped\./' => 'Sacrifice a creature. If you do, return two target creature cards from your graveyard to the battlefield tapped.',
        '/\bIf a creature card is put into a graveyard this way, return it to the battlefield under your control\./' => 'Return a creature card put into a graveyard this way to the battlefield under your control.',
        '/\bIf that artifact had counters on it, put that many\b/' => 'If it had counters on it, put that many',
        '/\bEach of those creatures is an? (\w+) (\w+) in addition to its other colors and types\./' => 'Those creatures are $1 $2s in addition to their other colors and types.',
        '/^• That (?:Vehicle|Mount|artifact|land) (?=gains |gets )/m' => '• It ',
        '/\bChoose target permanent an opponent controls\. Search that player\'s library for a card with the same name and put\b/' => 'Choose target permanent an opponent controls. Search that player\'s library for a card with the same name as that permanent and put',
        '/\bwhere X is one plus the total number of ([^.]+)\./' => 'where X is the number of $1 plus one.',
        '/\bthe power of the card (?:you exiled|exiled this way)\b/' => 'the exiled card\'s power',
        '/\bIf the gift wasn\'t promised, (?=return that card )/' => 'If CARDNAME wasn\'t kicked, ',
        '/\bTarget ([^.,"]+)\'s owner puts it on (?=their choice of )/' => 'The owner of target $1 puts it on ',
        '/(\bIf that spell is countered this way, put )that card(?= on your choice of )/' => '$1it',
        '/\bCounter target spell if you control more creatures than that spell\'s controller\./' => 'If you control more creatures than an opponent, counter target spell.',
        '/\bwhen enchanted creature dies, that creature\'s controller /i' => 'When enchanted creature dies, its controller ',
        '/\n(?:Spell mastery — )?(If [^,\n]+, put up to two \w+ cards) from among the revealed cards into your hand instead of one\./' => ' $1 from among them into your hand instead.',
        '/\b[Ii]f there is an? (\w+) card and an? (\w+) card in your graveyard, instead put two of them into your hand and the rest on the bottom of your library in any order\./' => 'If there is a $1 card in your graveyard and there is a $2 card in your graveyard, put two of those cards into your hand instead.',
        '/, then each opponent who didn\'t discard an? (\w+) card this way loses (\w+) life\./' => '. If no $1 cards were discarded this way, each opponent loses $2 life.',
        '/\bThen the chosen player loses X life\b/' => 'Then that player loses X life',
        '/\bI(f CARDNAME was cast from [^,.]+), put each of those cards into your hand instead\./' => 'Put each of those cards into your hand instead i$1.',
        '/\bthat shares a permanent type with\b/' => 'that shares a card type with',
        '/\bdiscards a card with that name\. If they can\'t, you draw a card\./' => 'discards a card with that name. If no card was discarded this way, you draw a card.',
        '/\bThen put the rest of the cards revealed this way on\b/' => 'Then put the rest on',
        '/\bYou look at the top (?=\w+ cards? of your library\b)/' => 'Look at the top ',
        '/\bif you control (\w+) or more (\w+) you don\'t own, /' => 'if there are $1 or more $2 you control but don\'t own, ',
        '/\breturn enchanted creature and all Auras attached to that creature to their owners\' hands\./' => 'return all other Auras attached to enchanted creature to their owners\' hands. Return enchanted creature to its owner\'s hand. Return CARDNAME to its owner\'s hand.',
        '/\b([Cc]reate a )((?:white|blue|black|red|green|colorless) \w+ creature token with )(?="|zq)/' => '${1}0/0 $2',
        '/\bdeals? damage to any target equal to the number of times that spell was kicked\./' => 'deal X damage to any target, where X is the number of times that spell was kicked.',
        '/\bfor any number of cards that have mana value (\d+), /' => 'for any number of cards with mana value $1, ',
        // `Return up to one target artifact card, up to one target instant card, … from your graveyard to your hand.`: one after another.
        '/\bcard((?: with no abilities)?), (?:and )?(?=up to one target [^.]* from your graveyard to your hand\.)/' => 'card$1 from your graveyard to your hand. Return ',
        '/^For each color, return up to one target creature card of that color from your graveyard to your hand\.$/m' => 'Return up to one target white creature card from your graveyard to your hand. Return up to one target blue creature card from your graveyard to your hand. Return up to one target black creature card from your graveyard to your hand. Return up to one target red creature card from your graveyard to your hand. Return up to one target green creature card from your graveyard to your hand.',
        '/^At the beginning of your upkeep, put a \+1\/\+1 counter on CARDNAME for each card in your hand, then remove a \+1\/\+1 counter from CARDNAME for each card in target opponent\'s hand\.$/m' => 'At the beginning of your upkeep, choose target opponent. Put a +1/+1 counter on CARDNAME for each card in your hand. Then remove a +1/+1 counter from CARDNAME for each card in that player\'s hand.',
        '/^(Whenever CARDNAME deals combat damage to a player), you may put a creature card and\/or a land card from your hand onto the battlefield\.$/m' => '$1, you may put a creature card from your hand onto the battlefield. You may put a land card from your hand onto the battlefield.',
        '/^Then if you control four or more Treasures, sacrifice CARDNAME\. If you do, /m' => 'Then if you control four or more Treasures, sacrifice CARDNAME and ',
        '/^(Whenever a player )plays a land or casts a spell, (if it shares [^\n]+)$/m' => "$1plays a land, $2\n$1casts a spell, $2",
        '/^(Whenever a player (?:plays a land|casts a spell)), if it (shares an? [^,]+ with (?:the exiled card|a card exiled with CARDNAME)), /m' => '$1 that $2, ',
        '/\bcast a spell from the top of your library if it (shares an? [^.]+)\.$/m' => 'cast a spell that $1 from the top of your library.',
        '/\beach creature you control other than CARDNAME that shares\b/' => 'each other creature you control that shares',
        // All at once, so that nothing has come off before it is destroyed.
        '/\b([Dd])estroy all creatures and all permanents attached to creatures\./' => '$1estroy all creatures and attached permanents.',
        '/\b([Ee])xile all (creatures[^.]*?) from the battlefield and all (creature[^.]*? cards[^.]*?) from all graveyards\./' => '$1xile all $2. Exile all $3 from all graveyards.',
        '/^Return all creatures on the battlefield and all creature cards in graveyards to their owners\' hands\.$/m' => 'Return all creatures to their owners\' hands. Return all creature cards from all graveyards to their owners\' hands.',
        '/^Return each Aura card from your graveyard to the battlefield\. Only creatures can be enchanted this way\./m' => 'Return all Aura cards from your graveyard to the battlefield attached to a creature.',
        '/ for an Aura card\K that could enchant that creature(?=, put it onto the battlefield attached to that creature\b)/' => '',
        '/ with mana value less than or equal to that \K(Aura) and with a different name than each (Aura) you control(, put )that card /' => '$1\'s mana value that doesn\'t have the same name as an $2 you control$3it ',
        '/\bat the beginning of (your upkeep, you may search your library for a Curse card [^.\n]*attached to enchanted player, put it onto the battlefield attached to )that player\b/i' => 'At the beginning of $1enchanted player',
        '/\b(target (?:[\w-]+ )*creature with )the (greatest|least) (power|toughness|mana value)(?= among creatures on the battlefield\b)/' => '$1$3 equal to the $2 $3',
        '/\b([Dd]estroy target creature if )no other creature has greater power\./' => '$1its power is equal to the greatest power among creatures on the battlefield.',
        '/^Take an extra turn after this one\. Skip the untap step of that turn\./m' => 'Take an extra turn without an untap step after this one.',
        '/\b(Mill \w+ cards), then destroy the chosen permanent if /' => '$1. Destroy that permanent if ',
        '/\bthen puts each (?=[A-Z][a-z]+ card milled this way into their hand\b)([A-Z][a-z]+) card/' => 'then puts all $1 cards',
        '/(control\."?)"\.$/m' => '$1"',
        '/^(Choose two target creatures\. Tap those creatures), then unattach all Equipment from them\./m' => '$1. Unattach all Equipment from those creatures.',
        '/^(Choose up to one target creature), then airbend all other creatures\./m' => '$1. Airbend all other creatures.',
        '/^(Choose a creature or planeswalker), then destroy all other creatures and planeswalkers\./m' => '$1. Destroy all other creatures and planeswalkers.',
        '/\btarget (\w+ creature) card or (\w+ planeswalker) card from your graveyard\b/' => 'target $1 or $2 card from your graveyard',
        '/^(Return X target cards) (with different mana values) from your graveyard to/m' => '$1 from your graveyard $2 to',
        '/\bIf (a permanent you controlled) or (a token) was destroyed this way,/' => 'If $1 was destroyed this way or $2 was destroyed this way,',
        '/^CARDNAME gets \+X\/\+Y, where X is the exiled creature card\'s power and Y is its toughness\.$/m' => "CARDNAME gets +X/+0, where X is the exiled card's power.\nCARDNAME gets +0/+X, where X is the exiled card's toughness.",
        '/\b(CARDNAME deals \w+ damage to any target) and (\w+ damage to each of up to \w+ other targets)\./' => '$1. CARDNAME deals $2.',
        '/\b([Pp])ut (?:your choice of )?an? ([^\s,"]+), ([^\s,"]+), or ([^\s,"]+) counter on\b/' => '$1ut your choice of a $2 counter, a $3 counter, or a $4 counter on',
        '/^(When CARDNAME (?:leaves the battlefield|dies), put) its \+1\/\+1 counters on (target [^,.]+)\./m' => '$1 a number of +1/+1 counters on $2 equal to the number of +1/+1 counters on CARDNAME.',
        '/\ban? (spell|card) that\'s exactly (two|three) colors\b/' => 'a $2-color $1',
        '/\bspells with exactly (two|three) colors\b/' => '$1-color spells',
        '/^(When CARDNAME enters, (?:you may )?exile any number of [^.]+ until )it leaves the battlefield\.$/m' => '$1CARDNAME leaves the battlefield.',
        // A game has two players.
        '/^Each opponent who cast a spell this turn can\'t attack with creatures\./m' => 'As long as an opponent cast a spell this turn, creatures your opponents control can\'t attack.',
        '/^(\w+ creatures you control) and (\w+ spells you control) have (\w+)\./m' => "$1 have $3.\n$2 have $3.",
        '/\bChoose (target creature you control)\. (Put a \+1\/\+1 counter on) it (for each creature in your party)\./' => '$2 $1 $3.',
        '/(?<=\bdeals damage equal to its power to any other target\. )Then sacrifice it\./' => 'Sacrifice the creature you control.',
        '/^(\d+(?:—\d+)? \| [^\n]+ You may )roll again\.$/mu' => '$1repeat this process.',
        '/\b(choose target creature you control), then roll a d20\./' => '$1. Roll a d20.',
        '/\bExile all cards from target player\'s graveyard other than basic land cards\./' => 'Exile all nonbasic cards from target player\'s graveyard.',
        '/\bfor a card with the same name as that permanent\K\. Put those cards (onto the battlefield(?: tapped)?)(?: under your control)?, then (?:that player )?shuffles?\./' => ' and put it $1.',
        '/\bWhen you next cast an instant spell, cast a sorcery spell, or (?=activate a loyalty ability this turn, )/' => 'When you next cast an instant or sorcery spell or ',
        '/\breturn each of them to the battlefield under its owner\'s control\./' => 'return those cards to the battlefield under their owners\' control.',
        '/\bcards each with (?=mana value X or less from your graveyard to the battlefield\.)/' => 'cards with ',
        '/^(Choose up to two target creature cards in your graveyard\. )(An opponent chooses one of them\.) Return that card to your hand\. Return the other to the battlefield under your control\./m' => '$1Take the aimed cards. $2 Put that card into your hand. Put the rest onto the battlefield under your control.',
        '/^(Choose two target creatures controlled by the same opponent\. )That player chooses one of those creatures\. (CARDNAME deals 5 damage to )that creature, and the other (can\'t block this turn\.)$/m' => '$1Take the aimed cards. An opponent chooses one of them. $2it. The other $3',
        '/^(Choose up to four target cards in your graveyard\. )(If you control a [^,.]+, )return (those cards) to your hand\. (Otherwise, an opponent chooses two of them\.) Leave the chosen cards in your graveyard and put the rest into your hand\./m' => '$1Take the aimed cards. $2put $3 into your hand. $4 Put the rest into your hand.',
        '/(?<=^Reveal the top five cards of your library\. Put one of them into your hand\. )Then choose an opponent\. They put one on the bottom of your library\. Then you put one into your hand\. Then they put one on the bottom of your library\. Put the other into your hand\./m' => 'An opponent puts one of them on the bottom of your library. Put one of them into your hand. An opponent puts one of them on the bottom of your library. Put the rest into your hand.',
        '/^Target creature\'s controller reveals a card at random from their hand\. CARDNAME deals damage to that creature and that player equal to the revealed card\'s mana value\.$/m' => 'Choose target creature. Its controller reveals a card at random from their hand. CARDNAME deals damage to that creature equal to the revealed card\'s mana value. CARDNAME deals damage to that creature\'s controller equal to the revealed card\'s mana value.',
        '/\breveals cards from the top of their library until \K(an? [^.,]*?\bcard) is revealed\b/' => 'they reveal $1',
        '/\bthey reveal an artifact or creature card\K and exiles that card\. Those players put the exiled cards onto the battlefield, then shuffle\./' => ', puts that card onto the battlefield, then shuffles.',
        '/^(Exile up to one target artifact, up to one target creature, [^.]+), and\/or (up to one target land)\./m' => '$1, and $2.',
        '/(?<=^Search your library for a card, exile it, then shuffle\. )Any opponent may have you put that card into your hand\. If no player does, you draw /m' => 'Any opponent may have you put the exiled card into your hand. If no one does, draw ',
        // As it is not in the graveyard yet, it can't be one of the four.
        '/ou may exile CARDNAME and (\w+ cards named CARDNAME from your graveyard)\. If you do, search /' => 'ou may exile $1. If you do, exile CARDNAME and search ',
        '/\blibrary for \KX cards, where X is (the number of cards in your hand), and exile them\./' => 'a number of cards equal to $1 and exile them.',
        '/\bits controller searches their library for a basic land card\. Those players put those cards onto the battlefield tapped, then shuffle\./' => 'its controller searches their library for a basic land card, puts it onto the battlefield tapped, then shuffles.',
        '/\bSearch your library for a card\. If it\'s an artifact card, you may put it onto the battlefield\. Otherwise, put that card into your hand\. Then shuffle\./' => 'Search your library for a card, set them aside, then shuffle. Take the found cards. You may put an artifact card from among them onto the battlefield. Put the rest into your hand.',
        '/^(Search your library for a basic land card) and reveal it\. You may put that card (onto the battlefield tapped) if ([^.]+)\. Otherwise, put that card into your hand\. Then shuffle\./m' => '$1, reveal it, set them aside, then shuffle. Take the found cards. If $3, you may put a land card from among them $2. Put the rest into your hand.',
        '/^(Search your library for up to four basic land cards) and reveal them\. (Put one of them [^.]*?) if (the \S+ cost was paid)\. ([^.]+\.) Then shuffle\./m' => '$1, reveal them, set them aside, then shuffle. Take the found cards. If $3, put one of them onto the battlefield tapped under an opponent\'s control. $4',
        '/\bsearch your library for exactly two cards not named CARDNAME that have different names\. If you do, reveal those cards\. ([^.]+\. [^.]+?), then shuffle\./' => 'search your library for exactly two cards not named CARDNAME with different names, reveal them, set them aside, then shuffle. Take the found cards. $1.',
        '/^(Look at the top ten cards of your library, exile up to two creature cards from among them, then shuffle\. )Target opponent may choose one of the exiled cards and put it /m' => '$1Take the exiled cards. Target opponent may put one of them ',
        '/^You may reveal (exactly \w+ cards) you own (with different names) from outside the game\. (An opponent chooses one of them\.) You put that card into your hand\.$/m' => 'You may search outside the game for $1 $2, reveal them, set them aside, then shuffle. Take the found cards. $3 Put that card into your hand.',
        '/^(Search your library and\/or outside the game for exactly four legendary creature cards) you own (with different names), then reveal those cards\. ([^\n]+)$/m' => '$1 $2, reveal them, set them aside, then shuffle. Take the found cards. $3',
        '/\b([Pp])ut onto the battlefield under your control all creature cards (buried this turn in your opponents\' graveyards|in your opponents\' graveyards that were put there from the battlefield this turn)\./' => '$1ut all creature cards $2 onto the battlefield under your control.',
        '/\bChoose target artifact card in your graveyard\. Return it to the battlefield if it\'s an artifact creature card\. Otherwise, return it to the battlefield and it\'s a /' => 'Return target artifact card from your graveyard to the battlefield. If it isn\'t a creature, it\'s a ',
        '/\bUntil end of turn, (you may cast that card without paying its mana cost)\. Put each other card exiled this way on the bottom /' => '$1 this turn. Put the rest on the bottom ',
        '/\b(choose a nonlegendary creature that saddled it this turn) and create (a tapped and attacking token that\'s a copy of) it\./' => '$1. Create $2 that creature.',
        '/^Each legendary spell you cast that\'s one or more colors has /m' => 'Legendary spells you cast that are one or more colors have ',
        '/\b(you may cast that card without paying its mana cost) if the two spells have the same mana value\./' => '$1 if its mana value is equal to that spell\'s mana value.',
        '/\bYou may choose an artifact or creature card with mana value 1 you discarded this way, then do the same for artifact or creature cards with mana values 2 and 3\. Return those cards to the battlefield\./' => 'You may return an artifact or creature card with mana value 1 discarded this way to the battlefield. You may return an artifact or creature card with mana value 2 discarded this way to the battlefield. You may return an artifact or creature card with mana value 3 discarded this way to the battlefield.',
        '/^Reveal your hand: If you have (seven or more land cards in your hand), flip /m' => '{0}: Reveal your hand. If you have $1, flip ',
        '/\bWhen that creature dies this turn, exile a number of cards from the top of your library equal to its power, then choose a card exiled this way\. Until the end of your next turn, you may play that card\./' => 'When that creature dies this turn, exile the top X cards of your library, where X is its power. Choose one of them. You may play that card until the end of your next turn.',
        '/^Draw a card for each creature target player controls, then draw a card for each creature another target player controls\.$/m' => 'Choose two target players. Draw a card for each creature on the battlefield.',
        '/\bAt this turn\'s next end of combat, (tap each creature that was blocked by one of those creatures this turn) and it doesn\'t untap during its controller\'s next untap step\./' => 'At end of combat, $1. Those creatures don\'t untap during their controller\'s next untap step.',
        '/\bif you have at least (\w+) life more than your starting life total, each player CARDNAME attacked this turn loses the game\./' => 'if you have at least $1 life more than your starting life total and CARDNAME attacked an opponent this turn, each opponent loses the game.',
        '/^(As long as you control an? \w+, you may cast CARDNAME from your graveyard by paying \S+ rather than paying its mana cost\.) If you cast CARDNAME this way and it would be put /m' => '$1 If a spell cast this way would be put ',
        '/^Exile target nonland permanent and the top card of your library\. For each of those cards, its owner may play it until the end of their next turn\.$/m' => 'Exile target nonland permanent. Its owner may play it until the end of their next turn. Exile the top card of your library. You may play it until the end of your next turn.',
        '/^(Whenever [^,.]+ is dealt excess (?:noncombat )?damage, CARDNAME deals damage equal to )the excess to /m' => '$1that excess damage to ',
        '/\bcreature you control with power greater than that creature\'s base power, put /' => 'creature you control with power greater than its base power, put ',
        '/\bIf it had counters on it, put that many (\S+) counters or (\w+) counters on ([^.]+)\./' => 'If it had counters on it, put your choice of X $1 or $2 counters on $3, where X is the number of counters on it.',
        '/^(Choose target [^.]+? spell an opponent controls\. )That player may exile it\./m' => '$1Its controller may exile it.',
        // Both have it: the copy too.
        '/\byou may copy it\. If you do, those spells gain (\w+)\. (?=You may choose new targets for the copy\.)/' => 'you may pay {0}. If you do, that spell gains $1. Copy that spell. The copy gains $1. ',
        // Said as TopText has it.
        '/^Whenever [^.,]+ is dealt damage, its controller may exile \Kthat many cards from the top of /m' => 'the top that_many cards of ',
        '/\b(create a [^.]+? token[^.]*?\. When you do, return target Equipment card from your graveyard to the battlefield), then attach it to that token\./' => '$1 attached to a creature of those just now.',
        '/\b(Search your library for a [^.]*?permanent card), put it into your graveyard, then shuffle\. If you do, (CARDNAME becomes a copy of that card until end of turn\.)/' => '$1, set them aside, then shuffle. Take the found cards. Put it into your graveyard. If a permanent card was put into your graveyard this way, $2',
        '/\b(Search your library for a [^.]*?permanent card) and put it into your graveyard\. If you do, (CARDNAME becomes a copy of that card until end of turn\.) Then shuffle\./' => '$1, set them aside, then shuffle. Take the found cards. Put it into your graveyard. If a permanent card was put into your graveyard this way, $2',
        '/\bthat player reveals the top card of their library\. If it\'s a creature card, the player puts the card into their graveyard and (CARDNAME becomes a copy of that card\.)/' => 'that player reveals the top card of their library. If a creature card is revealed this way, put it into their graveyard. $1',
        '/^(At the beginning of your upkeep, reveal the top card of your library\. )Any opponent may have you put that card into your graveyard\. If a player does, (CARDNAME deals damage to )that player (equal to that card\'s mana value\.) Otherwise, put that card into your hand\.$/m' => '$1An opponent may put it into your graveyard. If a card was put into your graveyard this way, $2each opponent $3 Put the rest into your hand.',
        // The same two cards either way, and the one that is kept is chosen first.
        '/\bYou may cast one of those two cards without paying its mana cost\. Put one of them into your hand\. Then put the other cards exiled this way on the bottom /' => 'Put a nonland card with mana value 4 or less from among them into your hand. You may cast a spell with mana value 4 or less from among them without paying its mana cost. Put the rest on the bottom ',
        '/^((?:[A-Z][a-z]+ — )?As long as an opponent has three or more poison counters) and CARDNAME is in your graveyard, it has flashback (\S+?)\.$/mu' => '$1, you may cast CARDNAME from your graveyard by paying $2 rather than paying its mana cost. If a spell cast this way would be put into your graveyard, exile it instead.',
        '/\b([Yy]ou may cast a spell) (from your hand without paying its mana cost) if it has (the same name as a spell that was cast this turn)\./' => '$1 with $3 $2.',
        '/\b(?:shuffle CARDNAME into its owner\'s library|CARDNAME\'s owner shuffles (?:it|CARDNAME) into their library)\. If that player does, they reveal cards from the top of that library until a card named CARDNAME is revealed\. The player puts that card onto the battlefield and all other cards revealed this way into their graveyard\./i' => 'Shuffle CARDNAME into its owner\'s library. If a card was shuffled into your library this way, CARDNAME\'s owner reveals cards from the top of their library until they reveal a card named CARDNAME, puts that card onto the battlefield, then puts the rest into their graveyard.',
        '/\breveals cards from the top of their library until (an artifact card or X cards) are revealed, whichever comes first\. If an artifact card is revealed this way, put it onto the battlefield under your control and sacrifice CARDNAME\. Put the rest of the revealed cards into that player\'s graveyard\./' => 'reveals cards from the top of their library until they reveal $1. Put an artifact card from among them onto the battlefield under your control. Put the rest into that player\'s graveyard. If an artifact card was revealed this way, sacrifice CARDNAME.',
        '/^(Whenever )CARDNAME and\/or (one or more )other (nontoken creatures you control enter), if none of them were cast or no mana was spent to cast them, draw a card\./m' => '$1$2$3, draw a card if no mana was spent to cast that crowd.',
        '/^(At the beginning of each player\'s first main phase, that player may put a \+1\/\+1 counter on CARDNAME\. If they do, they add \{C\} for each counter on )it\./m' => '$1CARDNAME.',
        '/^(\{W\}: )You may unattach an Equipment from a creature you control\. If you do, tap that creature and it gains (\w+ until end of turn)\./m' => '$1Choose up to one equipped creature you control. Unattach an Equipment from it. Tap it. It gains $2.',
        '/\b(Target opponent) loses all counters\. That player can\'t get counters for as long as CARDNAME remains on the battlefield\./' => '$1 sheds every counter for now.',
        '/^(\{\d+\})(, \{T\}: [^.]+\.) For each mana in this ability\'s activation cost, you may tap an untapped creature you control rather than pay that mana\./m' => 'convoke $1$2',
        '/\bput a \+1\/\+1 counter on CARDNAME\. It gains haste until end of turn if it exploited that creature\./' => 'put a +1/+1 counter on CARDNAME. If CARDNAME exploited that creature, CARDNAME gains haste until end of turn.',
        '/\bIf target player has fewer than nine poison counters, they get a number of poison counters equal to the difference\./' => 'Target player rises to nine poison counters.',
        '/^Destroy target Equipment\. If that Equipment was attached to a creature, (CARDNAME deals \d+ damage to )that creature\./m' => 'Choose target Equipment. $1each creature wearing that Equipment. Destroy it.',
        '/^(At the beginning of your upkeep), if enchanted Equipment is attached to a creature, destroy that creature\./m' => '$1, destroy all creatures wearing enchanted Equipment.',
        '/^((?:Solved — )?Sacrifice CARDNAME: )(Creature) cards in your graveyard gain "You may cast CARDNAME from your graveyard" until end of turn\./m' => '$1You may cast creature spells from your graveyard this turn.',
        "/^(You may pay (?:\{\w\})+ rather than pay CARDNAME's mana cost\\.) (Spend only mana produced by Treasures to cast )it this way\\./m" => "$1\n$2CARDNAME this way.",
        '/^(\{T\}: Reveal any number of cards with \{X\} in their mana cost) in your hand\./m' => '$1 from your hand.',
        '/ for each of those cards that are still exiled\./' => ' for each card exiled this way.',
        '/\breturn to your hand (target creature or planeswalker card) in your graveyard that wasn\'t put there this combat\./' => 'return $1 unbinned this turn in your graveyard to your hand.',
        '/\b(exile target creature that player controls) and put a hit counter on that card\. That player loses the game if they owns? (three or more exiled cards with hit counters on them)\. CARDNAME\'s owner shuffles CARDNAME into their library\./' => '$1. Put a hit counter on it. If an opponent owns $2, each opponent loses the game. Shuffle CARDNAME into its owner\'s library.',
        '/\bWhen you put one or more Equipment onto the battlefield this way, you may attach one of them to (a Samurai you control)\./' => 'Choose up to one Equipment of those just now. Attach it to $1.',
        '/^(\{T\}, Exile CARDNAME: Each player exiles the top seven cards of their library\. )Until your next turn, players may play cards they exiled this way, and they can\'t play cards from their hand\./m' => '$1Each card\'s owner may play those cards until your next turn. Until your next turn, players can\'t play lands or cast spells from their hands.',
        '/\bFor each color pair, choose a card that\'s exactly those colors from among them\. Put the chosen cards into your hand and /' => 'Put a card of each color pair from among them into your hand and ',
        '/(?<=^At the beginning of your upkeep, )if (there are five colors among permanents you control), there are (six or more card types among [^,]+), and (?=your life total is )/m' => 'if $1 and there are $2 and ',
        '/\bexile (up to one target creature you own), then search your library for (a basic land card)\. Put both cards onto the battlefield under your control, then shuffle\./' => 'exile $1, then return it to the battlefield under your control. Search your library for $2, put it onto the battlefield, then shuffle.',
        '/(: Creatures your opponents control block this turn if able), and you choose how those creatures block\./' => '$1. Each opponent lets you choose how creatures block this turn.',
        '/^(Choose target artifact or creature\. You get (?:\{E\})+), then you may pay (X \{E\}, where X is that permanent\'s mana value\. If you do, gain control of )it\./m' => '$1. You may pay $2that permanent.',
        '/^Choose (any number of target creature and\/or planeswalker cards) in graveyards\. (CARDNAME deals damage to you equal to the total mana value of )those cards\. Put them (onto the battlefield under your control)\./m' => 'Put $1 from graveyards $3. $2cards put onto the battlefield this way.',
        '/^(Take an extra turn after this one\. )During that turn, damage can\'t be prevented\./m' => '$1At the beginning of that turn\'s upkeep, damage can\'t be prevented this turn.',
        '/\bfor each color, (put a \+1\/\+1 counter on a )(Dragon you control) of that color\. /' => '$1white $2. $1blue $2. $1black $2. $1red $2. $1green $2. ',
        '/^Exile (X target cards from )target player\'s graveyard\. For each card exiled this way, that player loses 1 life and you gain 1 life\./m' => 'Exile $1a single graveyard. Each player loses life equal to the number of cards they own exiled this way. You gain 1 life for each card exiled this way.',
        '/\bFor each (\w+ mana symbol)( in the mana costs of )the revealed cards, (target opponent mills) a card\. Then put the cards you revealed this way (on the bottom)/' => '$3 X cards, where X is the number of $1s$2cards revealed this way. Put the revealed cards $4',
        '/\b(Reveal any number of cards )in your hand\. You gain 2 life for each (\w+ mana symbol) in those cards\' mana costs\./' => '$1from your hand. You gain X life, where X is twice the number of $2s in the mana costs of cards revealed this way.',
        '/( and put it onto the battlefield with X additional \+1\/\+1 counters on it\. If X is 4 or greater, )it (gains haste until end of turn\.) If you search your library this way, shuffle\./' => '$1that creature $2',
        '/^(At the beginning of your upkeep, target opponent reveals the top three cards of their library), (may put a creature card from among them onto the battlefield, then )puts (the rest into )their graveyard\. You do the same with the top three cards of your library\. If two creatures are (put onto the battlefield this way), those creatures fight each other\./m' => '$1. That player $2puts $3their graveyard. Reveal the top three cards of your library. You $2put $3your graveyard. If two or more creatures were $4, the creatures $4 fight each other.',
        '/(\bexchange control of CARDNAME and target creature an opponent controls\. If you do, you get (?:\{E\})+), then (sacrifice that creature unless you pay )an amount of \{E\} equal to its mana value\./' => '$1. Then $2X {E}, where X is that creature\'s mana value.',
        '/(\bPut the rest into your graveyard\. )You may cast a spell from among the exiled cards without paying its mana cost if you exiled four or more cards this way\. Then /' => '$1If four or more cards were exiled this way, you may cast a spell from among cards exiled this way without paying its mana cost. Then ',
        // A Fortification is to a land what an Equipment is to a creature (rule 301.6).
        '/^Fortified land has /m' => 'Equipped creature has ',
        '/^Whenever fortified land /m' => 'Whenever equipped creature ',
        '/^Fortify ((?:\{\w+\})+)$/m' => '$1: Attach CARDNAME to target land you control. Activate only as a sorcery.',
        // Quicksilver Fountain: one ability for its controller's upkeep, and one for that of their opponent, who chooses then.
        '/^At the beginning of each player\'s upkeep, that player puts (a flood counter) on target (non-Island land) they control of their choice\. (That land is an Island for as long as it has a flood counter on it\.)$/m' => "At the beginning of your upkeep, put $1 on target $2 you control. $3\nAt the beginning of each opponent's upkeep, put $1 on target $2 an opponent controls of an opponent's choice. $3",
        '/^(At the beginning of each end step, )if all lands on the battlefield are Islands, remove all flood counters from them\.$/m' => '$1if there are no non-Island lands on the battlefield, remove all flood counters from all lands.',
        // Muldrotha: one permission for each permanent type, used once each turn.
        '/^During each of your turns, you may play a land and cast a permanent spell of each permanent type from your graveyard\.$/m' => "Once for lands during each of your turns, you may play a land from your graveyard.\nOnce for creatures during each of your turns, you may cast a creature spell from your graveyard.\nOnce for artifacts during each of your turns, you may cast an artifact spell from your graveyard.\nOnce for enchantments during each of your turns, you may cast an enchantment spell from your graveyard.\nOnce for planeswalkers during each of your turns, you may cast a planeswalker spell from your graveyard.\nOnce for battles during each of your turns, you may cast a battle spell from your graveyard.",
        '/^Choose up to two\. (Return )those cards( from your graveyard to your hand\.)\n• T(arget artifact card)\.\n• T(arget creature card)\.\n• T(arget enchantment card)\.\n• T(arget land card)\.$/m' => "Choose one or both —\n• $1t$3$2\n• $1t$4$2\n• $1t$5$2\n• $1t$6$2",
        '/( You draw cards equal to that creature\'s power\.)( At the beginning of your next upkeep, return that card to the battlefield under its owner\'s control)\. If you do, discard cards equal to that creature\'s toughness\./' => '$2 and discard X cards, where X is the total toughness of creatures put onto the battlefield this way.$1',
        // Vincent's Limit Break and Wild Shape: what is said of all modes is said in each.
        '/^Until end of turn, (target creature you control) (gains (?:"[^"]+"|zq\w+)) and has the chosen base power and toughness\.\n• ([^—\n]+) — (\{\d\}) — (\d\/\d)\.\n• ([^—\n]+) — (\{\d\}) — (\d\/\d)\.\n• ([^—\n]+) — (\{\d\}) — (\d\/\d)\.$/m' => "• $3 — $4 — Until end of turn, $1 has base power and toughness $5 and $2.\n• $6 — $7 — Until end of turn, $1 has base power and toughness $8 and $2.\n• $9 — $10 — Until end of turn, $1 has base power and toughness $11 and $2.",
        '/^Choose one\. (Until end of turn, target creature you control )has that base power and toughness, becomes that creature type, and gains that ability\.\n• (\d\/\d) (\w+) with (\w+)\.\n• (\d\/\d) (\w+) with (\w+)\.\n• (\d\/\d) (\w+) with (\w+)\.$/m' => "Choose one —\n• $1becomes a $3 with base power and toughness $2 and gains $4.\n• $1becomes a $6 with base power and toughness $5 and gains $7.\n• $1becomes a $9 with base power and toughness $8 and gains $10.",
        '/^(Once during each of your turns, you may play a land) from your graveyard (or cast a permanent spell with mana value 3 or less from your graveyard\.)/m' => '$1 $2',
        // Crabomination, Light Up the Night, Curse of Hospitality.
        '/\btarget opponent exiles the top card of their library, a card at random from their graveyard, and a card at random from their hand\./' => 'target opponent exiles the top card of their library. That player exiles a card at random from their graveyard. That player exiles a card from their hand at random.',
        '/^(Flashback—[^\n]*\bX [^\n.]+\.) If you cast CARDNAME this way, X can\'t be 0\.$/m' => '$1',
        '/(?<= damage to enchanted player, that player exiles the top card of their library\. )Until end of turn, that creature\'s controller may play that card and they may spend/' => 'Until end of turn, its owner\'s opponent may play that card and you may spend',
    ];

    /** A text said in the words that are read. */
    private static function reworded(string $text): string
    {
        $text = (string) preg_replace(array_keys(self::REWORDED), array_values(self::REWORDED), $text);
        // A choice of two has no third.
        $text = str_replace(['hand@.', 'librar@.'], ['hand.', 'library.'], $text);
        $text = (string) preg_replace_callback('/\b(two|three|four|five|six|seven|eight)@ or fewer\b/', fn (array $m) => ['two' => 'one', 'three' => 'two', 'four' => 'three', 'five' => 'four', 'six' => 'five', 'seven' => 'six', 'eight' => 'seven'][$m[1]].' or fewer', $text);
        $text = str_replace(["\n• Create .", ', Choose one —'], ['', ', choose one —'], $text);

        $text = str_replace('Rreturn ', 'Return ', $text);
        // `you may pay {1}{G} any number of times. When you pay this cost one or more times, put that many …`: an X, each for that much mana.
        $text = (string) preg_replace_callback('/\byou may pay ((?:\{[\dWUBRGC]+\})+) (?:any number of|(up to \w+)) times\. When you (?:pay this cost one or more times|do), (.+)$/m', fn (array $m) => "you may pay {X} as {$m[1]}".($m[2] === '' ? '' : " {$m[2]} times").'. When you do, '.str_replace('that many', 'X', $m[3]), $text);

        // `You mill two cards.` begins a sentence as `Mill two cards.`
        return (string) preg_replace_callback('/(?<=^|\. |: )You ('.self::YOURS.')\b/m', fn (array $m) => ucfirst($m[1]), $text);
    }
}
