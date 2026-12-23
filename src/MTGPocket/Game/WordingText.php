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
        // How long it lasts, said first.
        '/(?<=^|\. )Until end of turn, t(arget [^.,\n"]+? gets \+\d+\/\+\d+ for each [^.,\n"]+? and gains [^.,\n"]+)\.$/m' => 'T$1 until end of turn.',
        '/(?<=, )until end of turn, (target [^.,\n"]+? gets \+\d+\/\+\d+ for each [^.,\n"]+? and gains [^.,\n"]+)\.$/m' => '$1 until end of turn.',
        // The Aura of an unprepared creature.
        '/\b(tap enchanted creature)\. It becomes unprepared\b/' => '$1. Enchanted creature becomes unprepared',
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
        '/\bEach creature deals (\d+) damage to its controller\./' => 'Each creature you control deals $1 damage to you. Each creature an opponent controls deals $1 damage to each opponent.',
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
        '/\bwith base power and toughness each equal to X plus 1\./' => 'with base power and toughness X/X, where X is X plus 1.',
        '/^(Target opponent reveals their hand\. You may choose [^.]+ from it\. )If you do, that player discards that card\. If you don\'t, (?!that player )/m' => '$1That player discards that card. If no cards were discarded this way, ',
        '/^Whenever you cycle CARDNAME or cycle another card while CARDNAME is on the battlefield, ([^\n]+)$/m' => "When you cycle CARDNAME, $1\nWhenever you cycle another card, $1",
        '/\bcreate a tapped Mutavault token\./' => 'create a tapped colorless land token named Mutavault with "{T}: Add {C}" and "{1}: CARDNAME becomes a 2/2 creature with all creature types until end of turn. It\'s still a land."',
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

        // `You mill two cards.` begins a sentence as `Mill two cards.`
        return (string) preg_replace_callback('/(?<=^|\. |: )You ('.self::YOURS.')\b/m', fn (array $m) => ucfirst($m[1]), $text);
    }
}
