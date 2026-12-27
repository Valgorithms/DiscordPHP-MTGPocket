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
 * Reads the event of a triggered ability by who does what to whom, for the
 * lines no row of {@see TriggerText} fits: `Whenever another creature you
 * control with flying dies, …`, `Whenever you cast your first instant or
 * sorcery spell each turn, …`, `Whenever equipped creature blocks a creature, …`.
 *
 * Who is an {@see ObjectText} description or a player; what is a row of
 * {@see DEEDS} or {@see DOINGS}. The event is then the name {@see Happenings}
 * tells it by, `one:…` when it is about an object and `did:…` when it is only
 * about a player, and the trigger holds what else must be so:
 *
 *  - `by`      whose object, or which player: `you`, `opp` or `enchanted`;
 *  - `is`      which object: `self`, `attached` (what it is attached to), or `selfOr` with `kind`;
 *  - `kind`    a selector for the object, and `other` when it is not the source;
 *  - `to`      whom it was done to: `p:you`, `p:opp`, `p:any`, `self` or a selector;
 *  - `how`     what else is said of it, such as `combat` or `from:hand`;
 *  - `least`   an amount, `nth` the how manieth this turn, `after` more than so many;
 *  - `about`   `to` when `that creature` is the other one.
 *
 * @since 0.8.0
 */
trait HappeningText
{
    /** Whether events are read this way now: only for what is unread without. */
    private static bool $telling = false;

    /** What is done to a card that is no permanent, read like {@see DEEDS}; see Game::moveTo(). */
    private const array CARD_DEEDS = [
        ['is put into (?:a|your|an opponent\'s) graveyard from anywhere', 'one:binned'],
        ['is put into (?:a|your|an opponent\'s) graveyard', 'one:binned'],
        ['is put into (?:a|your|an opponent\'s) graveyard from anywhere other than the battlefield', 'one:binned', ['how' => ['away']]],
        ['is put into (?:a|your|an opponent\'s) graveyard from (?:a|your|their) library', 'one:binned', ['how' => ['from:library']]],
        ['is put into (?:a|your|an opponent\'s) graveyard from (?:a|your|their) hand', 'one:binned', ['how' => ['from:hand']]],
        ['is put into (?:a|your|an opponent\'s) graveyard from (?:your )?(?:hand or library|library or hand)', 'one:binned', ['how' => ['from:hand|from:library']]],
        ['is put into exile(?: from anywhere)?', 'one:exiled'],
        ['is put into exile from (?:your graveyard|graveyards)', 'one:exiled', ['how' => ['from:graveyard']]],
        ['is put into exile from your library', 'one:exiled', ['how' => ['from:library']]],
        ['is put into exile from your hand', 'one:exiled', ['how' => ['from:hand']]],
        ['is put into exile from your library (?:and\/)?or your graveyard', 'one:exiled', ['how' => ['from:library|from:graveyard']]],
        ['is put into exile from graveyards (?:and\/)?or the battlefield', 'one:exiled', ['how' => ['from:graveyard|from:battlefield']]],
    ];

    /** What an object does, or what is done to it: a pattern for the rest of the event, its name, and what else it asks for. */
    private const array DEEDS = [
        ['enters(?: the battlefield)?(?<under> under your control)?(?<tapped> tapped| untapped)?(?: from (?<from>your hand|your graveyard|a graveyard|exile|your library))?', 'one:entered'],
        // Prized Amalgam: onto the battlefield from there, or cast from there.
        ['enters(?: the battlefield)? transformed', 'one:entered', ['how' => ['transformed']]],
        ['enters or was cast from your graveyard', 'one:entered', ['how' => ['came:your graveyard']]],
        ['enters or was cast from a graveyard', 'one:entered', ['how' => ['came:a graveyard']]],
        ['enters or was cast from exile', 'one:entered', ['how' => ['came:exile']]],
        // `Whenever a creature you control enters, if you cast it from your hand, …`
        ['enters once it was cast', 'one:entered', ['how' => ['cast']]],
        ['enters once you cast it', 'one:entered', ['how' => ['cast by you']]],
        ['enters once you cast it from your hand', 'one:entered', ['how' => ['cast by you from hand']]],
        ["enters though you didn't cast it from your hand", 'one:entered', ['how' => ['not cast by you from hand']]],
        ['dies(?<under> under your control)?', 'one:died'],
        ['is put into a graveyard(?: from the battlefield)?', 'one:buried'],
        ['is put into (?:a graveyard|exile) from the battlefield or is put into (?:a graveyard|exile) from the battlefield', 'one:left', ['how' => ['to:graveyard|to:exile']]],
        ['is put into your graveyard from the battlefield', 'one:buried', ['how' => ['to:your graveyard']]],
        ['is put into an opponent\'s graveyard from the battlefield', 'one:buried', ['how' => ['to:their graveyard']]],
        ['leaves the battlefield', 'one:left'],
        ['leaves the battlefield without dying', 'one:left', ['how' => ['alive']]],
        ['is (?:exiled|put into exile) from the battlefield', 'one:left', ['how' => ['to:exile']]],
        ['dies or is put into exile', 'one:left', ['how' => ['to:graveyard|to:exile']]],
        ['is returned to your hand(?: from the battlefield)?', 'one:left', ['how' => ['to:your hand']]],
        ['is returned to (?:its owner\'s |a player\'s |their owners\' |their owner\'s )?hand(?: from the battlefield)?', 'one:left', ['how' => ['to:hand']]],
        ['attacks', 'one:attacked'],
        ['attacks (?<to>a player|an opponent|one of your opponents|you|a battle|a planeswalker)', 'one:attacked', ['about' => null]],
        ['attacks and isn\'t blocked', 'one:unblocked'],
        ['attacks (?<to>a player|an opponent|you) and isn\'t blocked', 'one:unblocked', ['about' => null]],
        ['becomes attached to (?<to>.+)', 'one:attached', ['about' => 'to']],
        ['attacks (?:a player )?alone', 'one:attacked', ['how' => ['alone']]],
        ['blocks', 'one:blocked'],
        ['blocks (?<to>.+)', 'one:pairs', ['how' => ['blocker'], 'about' => 'to']],
        ['blocks two or more creatures', 'one:blocked', ['least' => 2]],
        ['becomes blocked', 'one:stopped'],
        ['leaves your control', 'one:handed', ['by' => 'opp']],
        ['becomes blocked by (?<to>.+)', 'one:pairs', ['how' => ['attacker'], 'about' => 'to']],
        ['blocks or becomes blocked by (?<to>.+)', 'one:pairs', ['about' => 'to']],
        ['deals (?<how>combat |noncombat )?damage', 'one:hit'],
        ['deals (?<least>\w+) or more damage', 'one:hit'],
        ['deals (?<how>combat |noncombat )?damage to (?<to>an? .+) equal to that creature\'s toughness', 'one:hit', ['about' => 'to', 'how' => ['exact']]],
        ['deals (?<how>combat |noncombat )?damage to (?<to>.+)', 'one:hit', ['about' => 'to']],
        ['deals (?<least>\w+) or more damage to (?<to>.+)', 'one:hit', ['about' => 'to']],
        ['is dealt (?<least>\w+) or more damage', 'one:hurt'],
        ['is dealt (?<how>combat |noncombat |excess |excess noncombat )?damage', 'one:hurt'],
        ['becomes tapped', 'one:tapped'],
        ['becomes tapped without being declared as an attacker', 'one:tapped', ['how' => ['undeclared']]],
        ['becomes untapped', 'one:untapped'],
        ['is tapped for mana', 'one:produced'],
        ['becomes the target of (?<what>a spell or ability|a spell|an ability|an instant or sorcery spell|an Aura spell)(?<whose> you control| an opponent controls| of a land you control named [A-Z][^,.]+)?', 'one:targeted'],
        ['has an ability activated(?: that isn\'t a mana ability)?', 'one:activated'],
        ['is turned face up', 'one:shown'],
        ['loses one or more (?<how>\S+ )?counters', 'one:shed', ['how' => ['all']]],
        ['loses an? (?<how>\S+ )?counter', 'one:shed', ['how' => ['each']]],
        ['transforms', 'one:turned'],
        ['transforms into (?:CARDNAME|an? (?<kind>.+))', 'one:turned'],
        ['becomes renowned', 'one:renowned'],
        ['mutates', 'one:mutated'],
        ['phases out', 'one:faded'],
        ['phases in', 'one:shimmered'],
        ['becomes unattached from (?<to>.+)', 'one:unattached', ['about' => 'to']],
        // Crew and saddle: what is tapped does it as the cost is paid, and the other becomes so as the ability resolves.
        ['crews a Vehicle', 'one:crews', ['how' => ['crews'], 'about' => 'to']],
        ['saddles a Mount', 'one:crews', ['how' => ['saddles'], 'about' => 'to']],
        ['saddles a Mount or crews a Vehicle', 'one:crews', ['about' => 'to']],
        ['becomes (?<how>crewed|saddled)', 'one:manned'],
        ['enlists a creature', 'one:enlists', ['about' => 'to']],
        ['exploits (?<to>.+)', 'one:exploits', ['about' => 'to']],
        ['evolves', 'one:evolved'],
        ['trains', 'one:trained'],
        ['fights', 'one:fought'],
        ['becomes plotted', 'one:plotted'],
        ['is put into your hand from your graveyard', 'one:regained'],
    ];

    /** What a player does, with the verb as it goes with `you`. */
    private const array DOINGS = [
        ['cast (?<nth>your|their) (?<n>first|second|third|fourth) (?:(?<kind>.+) )?spell each turn', 'one:cast'],
        ['cast (?:a|an|another) (?:(?<kind>.+) )?spell other than your first spell each turn', 'one:cast', ['after' => 1]],
        ['cast (?:a|an|another) (?:(?<kind>.+?) )?spell(?<limit> (?:with|that has|that\'s both|that\'s exactly|that shares an?|(?:you|they) don\'t own) ?[^,]*?)?(?: from (?<from>your hand|their hand|your graveyard|a graveyard|your library|exile|anywhere other than (?:your|their) hand))?(?: that targets (?<to>[^,]+))?', 'one:cast'],
        ['cast a spell (?<linked>exiled with CARDNAME)', 'one:cast'],
        // What the rows above leave open, as a target on the stack is described; see StackText.
        ['cast an? (?<stack>(?:.+ )?spell(?: .+)?)', 'one:cast'],
        ['copy a (?:(?<kind>.+) )?spell', 'one:copied'],
        ['waterbend, earthbend, firebend, or airbend', 'did:bent'],
        ['choose to put one or more cards on the bottom of (?:your|their) library while scrying', 'did:sank'],
        ['copy an (?<kind>.+) spell', 'one:copied'],
        ['tap CARDNAME for mana', 'one:produced', ['is' => 'self']],
        ['tap (?<object>.+) for mana', 'one:produced'],
        ['exert (?<object>an? .+)', 'one:exerted'],
        ['draw a card', 'did:drew'],
        // Of the first card each turn; see Standing.
        ['reveal an? (?:(?<kind>.+) )?card this way', 'one:shown'],
        ['reveal an? (?<kind>.*\bcard .+) this way', 'one:shown'],
        ['draw a card except the first one (?:you|they) draw in each of (?:your|their) draw steps', 'did:drew', ['how' => ['further']]],
        ['draw (?:your|their) (?<n>first|second|third|fourth) card each turn', 'did:drew'],
        ['discard an? (?:(?<kind>.+) )?card', 'one:discarded'],
        ['discard an? (?<kind>.*\bcard .+)', 'one:discarded'],
        ['sacrifice CARDNAME while casting a spell with (?<how>emerge)', 'one:sacrificed', ['is' => 'self']],
        ['sacrifice (?<object>.+)', 'one:sacrificed'],
        ['gain life(?<n> for the first time each turn)?', 'did:gained'],
        ['get one or more \{E\}', 'did:energized'],
        ['put one or more counters on a player', 'did:countered'],
        ['lose life', 'did:lost'],
        ['lose exactly (?<exactly>\w+) life', 'did:lost'],
        ['proliferate', 'did:proliferated'],
        ['manifest dread', 'did:dreaded'],
        ['investigate', 'did:investigated'],
        ['discover', 'did:discovered'],
        ['face a dilemma', 'did:dilemma'],
        ['discard one or more cards', 'did:discarded'],
        ['discard CARDNAME', 'one:discarded', ['is' => 'self']],
        ['clash', 'did:clashed'],
        ['clash and (?<how>win)', 'did:clashed'],
        ['(?<how>win|lose) a coin flip', 'did:flipped'],
        ['roll (?:one or more dice|a die)', 'did:rolled'],
        ['roll a (?<how>natural 20)', 'did:rolled'],
        ['give a gift', 'did:gave'],
        ['pay life', 'did:paid'],
        ['choose a creature as your Ring-bearer', 'did:chose_bearer'],
        ['activate a ninjutsu ability', 'did:infiltrated'],
        ['(?<how>foretell|plot) a card', 'did:put_by'],
        ['activate CARDNAME\'s (?<how>outlast) ability', 'one:activated', ['is' => 'self']],
        ['collect evidence', 'did:evidence'],
        ['become the monarch', 'did:crowned'],
        ['take the initiative', 'did:led'],
        ['complete a dungeon', 'did:completed'],
        ['(?:are|is) tempted by the Ring', 'did:tempted'],
        ['(?<how>fully) unlock an? (?<kind>.+)', 'one:unlocked'],
        // Whose it is now; see Control::controlledBy().
        ['gain control of CARDNAME from another player', 'one:handed', ['is' => 'self']],
        ['gain control of an? (?<kind>.+?) from (?:you|another player|an opponent)', 'one:handed'],
        ['lose the game', 'did:lost'],
        ['shuffle (?:your|their) library', 'did:shuffled'],
        ['search (?:your|their) library', 'did:searched'],
        ['play a land (?<linked>exiled with CARDNAME)', 'one:played'],
        ['play a land(?: from (?<from>exile|your graveyard|a graveyard|your library|your hand))?', 'one:played'],
        ['play an? (?<kind>.+)', 'one:played'],
        ['activate a loyalty ability(?: of an? (?<kind>.+))?', 'one:activated', ['how' => ['loyalty']]],
        ['activate an? (?<how>exhaust|boast) ability', 'one:activated'],
        // `…, if you removed two or more loyalty counters to activate it, …`: said of the event itself.
        ['remove two or more loyalty counters to activate a loyalty ability', 'one:activated', ['how' => ['downward']]],
        ['activate an eternalize or embalm ability', 'one:activated', ['how' => ['eternalize|embalm']]],
        ['activate CARDNAME\'s (?<how>exhaust|boast) ability', 'one:activated', ['is' => 'self']],
        ['activate an ability(?: of an? (?<kind>.+?))?(?<how> that isn\'t a mana ability)', 'one:activated'],
        ['activate an ability of an? (?<kind>.+)', 'one:activated'],
        ['activate an? (?<stack>(?:.+ )?ability(?: .+)?)', 'one:activated'],
        // With two players they are those of the other one.
        ['attack one or more planeswalkers you control', 'did:besieged'],
        ['attack an? (?<kind>planeswalker) you control with one or more creatures', 'one:besieged'],
        ['attack with (?<crowd>.+)', 'did:attacked'],
        ['attack a player(?: or planeswalker)? with (?<crowd>.+)', 'did:attacked'],
        ['become the target of (?<what>a spell or ability|a spell|an ability)(?<whose> you control| an opponent controls)?', 'did:targeted'],
        // Once, however many of them are targeted at once.
        ['with all you control become the target of (?<what>a spell or ability)(?<whose> an opponent controls)', 'did:aimed'],
        ['(?:are|is) dealt (?<how>combat |noncombat )?damage', 'did:hurt'],
        ['(?:are|is) dealt (?<least>\w+) or more damage(?: by a single source)?', 'did:hurt'],
    ];

    /**
     * Reads a card again with its unread events told by {@see eventSaid()}.
     *
     * @param CardDefinition $card
     * @param array          $result What was read before.
     *
     * @return array
     */
    private static function toldAgain(CardDefinition $card, array $result): array
    {
        // Of an ability whose modes are not all read, only those modes are unread.
        $unread = implode("\n", preg_grep('/^• /', $result['unsupported']) === [] ? $result['unsupported'] : self::lines($card));
        if (self::$telling || ! preg_match('/\b(?:when(?:ever)? |at (?:the )?(?:beginning|end) of )/i', $unread)) {
            return $result;
        }
        self::$telling = true;
        try {
            $again = self::parse($card);
        } finally {
            self::$telling = false;
        }

        return count($again['unsupported']) < count($result['unsupported']) ? $again : $result;
    }

    /**
     * Reads a triggered ability by who does what to whom.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function happening(string $line, array &$result): bool
    {
        $line = (string) preg_replace([self::FLAVOR, "/, if it isn't a mana ability,/", '/, if that spell (targets only [^,]+),/', '/an ability of ((?:equipped|enchanted) \w+) is activated/'], ['', " that isn't a mana ability,", ' that $1,', '$1 has an ability activated'], $line);
        if (! self::$telling || ! preg_match('/^(?:When(?:ever)? |(?=At ))/', $line, $m)) {
            return false;
        }
        if (self::doneByItsCaster($line, $result)) {
            return true;
        }
        for ($at = strpos($line, ', '); $at !== false; $at = strpos($line, ', ', $at + 1)) {
            if (($said = self::eventSaid(substr($line, strlen($m[0]), $at - strlen($m[0])))) !== null && self::happeningDoes($line, $said, substr($line, $at + 2), $result)) {
                return true;
            }
            // `that land doesn't untap during its controller's next untap step`: what is done to a creature is done to any permanent.
            if ($said !== null && str_starts_with($said['event'], 'one:') && ! preg_match('/^one:(?:cast|activated)$/', $said['event'])
                && ($does = (string) preg_replace("/\\bthat (?:land|artifact|enchantment|planeswalker|permanent)\\b(?!'s)/", 'that creature', substr($line, $at + 2), count: $times)) !== '' && $times > 0 && ! str_contains($does, 'target')
                && self::happeningDoes($line, $said, $does, $result)) {
                return true;
            }
        }

        return false;
    }

    /**
     * `Whenever a player casts a spell from their hand, that player exiles
     * it, then …`: read as what you do with a spell you cast, and done by
     * whoever cast it.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function doneByItsCaster(string $line, array &$result): bool
    {
        if (! preg_match('/^Whenever (?<casts>a player casts [^,.]+), (?:that player exiles it|(?<you>exile it))(?:, then |\. (?:If the player does, |Then )?)(?<does>.+)$/', $line, $m)
            || ($m['you'] === '') === str_starts_with($m['does'], 'that player ') || ($said = self::eventSaid($m['casts'])) === null) {
            return false;
        }
        $does = self::saidToYou((string) preg_replace('/^(?:that player|they) /', '', $m['does']));
        $does = str_replace('. Then you put all cards exiled with CARDNAME ', '. Afterwards, put all cards exiled with CARDNAME ', $does ?? '');
        $yours = ['triggered' => []];
        if ($does === '' || ! self::happeningDoes($line, ['player' => 'you'] + $said, lcfirst($does), $yours) || count($yours['triggered']) !== 1) {
            return false;
        }
        $yours['triggered'][0]['effects'] = [['thatPlayer' => true, 'type' => 'done_by', 'does' => [['entering' => true, 'type' => 'exile'], ...$yours['triggered'][0]['effects']]]];
        $result['triggered'][] = $yours['triggered'][0];

        return true;
    }

    /**
     * What happens then, when it is read about this event.
     *
     * @param string $line
     * @param array  $said   What {@see eventSaid()} found.
     * @param string $does
     * @param array  $result
     *
     * @return bool
     */
    private static function happeningDoes(string $line, array $said, string $does, array &$result): bool
    {
        [$event, $extra] = [$said['event'], $said['extra']];
        // Which ones they were is not remembered.
        if (($extra['batch'] ?? false) && preg_match('/\b(?:'.self::THEM.')\b/', (string) preg_replace('/\b(?:look at|reveal) the top \w+ cards of your library\. [^"]*$/i', '', str_replace(['exile it face down', 'You may play that card for', 'You may cast that card for', 'as long as it remains exiled', 'to cast that spell', "CARDNAME to the battlefield transformed under its owner's control", 'if it entered or was cast from '], ['', '', '', '', '', 'CARDNAME', ''], $does))) || isset($extra['either']) && preg_match('/\bthat (?:creature|permanent)\b/', $does)) {
            return false;
        }
        unset($extra['either']);
        // A spell is not a permanent yet, and becomes a new object as it enters.
        if ($event === 'one:cast' && preg_match('/^(?:it|that spell) becomes\b/', $does)) {
            return false;
        }
        // `Whenever a player casts an instant or sorcery spell, that player copies it.`: who copies it is part of that; see StackText.
        if (in_array($event, ['one:cast', 'one:copied', 'one:activated'], true) && preg_match('/^(?:that player|each other player) copies (?:it|that spell|that ability)\b/', $does)) {
            return self::triggerBody($line, $event, $does, $extra, $result);
        }
        // `each other player`, `each other creature`: other than one this does not say.
        if (preg_match('/\beach other\b(?! card exiled with )/', $does) && (($extra['is'] ?? null) !== 'self' && ! str_contains($does, 'each other creature you control'))) {
            return false;
        }
        // Massacre Girl: `Whenever a creature dies this turn, each creature other than CARDNAME gets -1/-1 until end of turn.`
        $does = (string) preg_replace('/\beach creature other than CARDNAME (?=gets )/', 'each other creature ', $does);
        // `Whenever an opponent draws a card, they lose 1 life.`
        $does = (string) preg_replace(['/^((?:if [^,]+, )?)they (lose|discard|mill|sacrifice|draw|gain|return)\b/', "/\\bthat opponent\\b/"], ['$1that player $2s', 'that player'], $does);
        // An Aura put onto what the event is about, not onto this one, is not read yet.
        if (($extra['is'] ?? null) !== 'self' && preg_match('/(?<!that was) attached to it/', $does)) {
            return false;
        }
        // `… crews a Vehicle, that Vehicle gains haste …`: the one the event names last.
        if (($extra['about'] ?? null) === 'to' && in_array($event, ['one:crews', 'one:unattached'], true)) {
            $does = (string) preg_replace('/\bthat (?:Mount or Vehicle|Vehicle|Mount|permanent)\b/', 'that creature', $does);
        }
        // `At the beginning of each player's draw step, that player draws an additional card.`: one more than the step gives.
        $does = (string) preg_replace(['/\b(draws?) an additional card\b/', '/\b(draws?) (\w+) additional cards\b/'], ['$1 a card', '$1 $2 cards'], $does);
        // Each part of the damage says how much it is.
        if (preg_match('/\bthat (?:much|many)\b/', $does)) {
            unset($extra['once']);
        }
        $told = $said['player'];
        // `Whenever CARDNAME becomes the target of a spell, that spell's controller loses 5 life.`
        if (in_array($event, ['one:targeted', 'did:targeted', 'did:aimed'], true)) {
            $does = (string) preg_replace("/\\bthat (?:spell|ability|spell or ability)'s controller\\b/", 'that player', $does);
        }
        // `Whenever a creature dies, its controller loses 1 life.`
        if (str_starts_with($event, 'one:') && ($extra['is'] ?? null) !== 'self' && ! isset($extra['about']) && ! str_contains($does, 'that player')) {
            $about = (string) preg_replace("/\\b(?:its|(?:that|the) (?:creature|permanent|artifact|land|enchantment|spell|source)'s) controller(?= (?:exiles|gets|loses|discards|mills|sacrifices|draws|gains|may)|[.,])/", 'that player', $does);
            [$does, $told] = $about === $does ? [$does, $told] : [$about, $extra['by'] ?? 'any'];
            $whose = true;
            // `When enchanted creature dies, exile the top card of its owner's library.`
            if (preg_match("/\\bexile the top (?:\\w+ )?cards? of its owner's library/", $does) && ! str_contains($does, 'that player')) {
                [$does, $told] = [str_replace("its owner's library", "that player's library", $does), 'owner'];
            }
            // `When that creature dies, its owner loses the game.`
            if (preg_match('/^its owner (?:loses|gains|draws|discards|mills|sacrifices) [^."]+\.$/', $does)) {
                [$does, $told] = ['that player'.substr($does, strlen('its owner')), 'owner'];
            }
        }
        // `Whenever CARDNAME deals combat damage to a creature, that creature's controller loses that much life.`
        if (($extra['about'] ?? null) === 'to' && preg_match("/\\bthat creature's controller\\b/", $does)) {
            [$does, $told, $whom] = [str_replace("that creature's controller", 'that player', $does), 'any', true];
        }
        // Nobody but the target can be meant, when the event names no player.
        if (! preg_match('/\bthat player\b/', $does) || $told === null && preg_match('/^target (?:opponent|player) |\btarget (?:opponent|player)\b.*\bthat player\b/', $does)) {
            return self::triggerBody($line, $event, $does, $extra, $result);
        }
        // `you may sacrifice it. If you do, that player loses 3 life.`: asked, and then about the same player.
        if ($told !== null && $told !== 'you' && preg_match('/^you may (?<cost>[^."]+)\. (?:If|When) you do, (?<then>[^"]*\bthat player\b[^"]*)$/s', $does, $m) && ! str_contains($m['cost'], 'that player') && ! str_contains($m['then'], 'target')
            && ($cost = ($m['cost'] === 'sacrifice CARDNAME' || $m['cost'] === 'sacrifice it' && ($extra['is'] ?? null) === 'self') ? ['mana' => '', 'items' => [['do' => 'sacrifice', 'n' => 1, 'self' => true, 'text' => 'sacrifice CARDNAME']]] : self::costOf($m['cost'])) !== null
            && ($then = self::effects(ucfirst(self::aboutEvent($event, str_replace('that player', 'target player', $m['then']))))) !== null
            && ($then = self::aboutThatPlayer($then, in_array($told, ['owner', 'doer'], true) ? $told : (isset($whom) ? 'whom' : (isset($whose) ? 'whose' : true)))) !== null) {
            self::addTriggers($result, $line, [$event], [['type' => 'optional_cost', 'text' => ucfirst(rtrim($does, '.'))] + $cost + ['then' => $then]], $extra);

            return true;
        }
        // Two players: when only an opponent can be meant, any wording about one serves.
        if ($told === 'opp') {
            $does = (string) preg_replace('/^if that player /', 'if an opponent ', $does);
            $does = (string) preg_replace(
                ['/\btarget ([^.]*?) that player controls\b/', '/\bthat player controls\b/', '/\bthat player\'s\b/', '/\bthat player\b/'],
                ['target $1 an opponent controls', 'an opponent controls', 'an opponent\'s', 'each opponent'],
                $does
            );

            return self::triggerBody($line, $event, $does, $extra, $result);
        }
        // `…, if CARDNAME is untapped, that player draws a card.`
        if (preg_match('/^if ((?:(?!that player)[^,])+), ((?:doing )?that player .+)$/', $does, $m) && ($if = self::condition($m[1])) !== null) {
            [$extra['if'], $does] = [$if, $m[2]];
        }
        // `Whenever a creature dies, its controller loses life equal to its toughness.`: that creature's, not the player's.
        if (str_starts_with($event, 'one:') && ($extra['is'] ?? null) !== 'self' && ! isset($extra['about'])) {
            $does = (string) preg_replace("/(?<=equal to |where X is )(?:its|that (?:creature|permanent|spell)'s) (?=(?:power|toughness|mana value)\\b)/", "THAT's ", $does);
        }
        if ($told === null || $told === 'you' || str_contains($does, 'target') || ! preg_match('/^(?:doing )?that player (?:exiles|reveals) the top card of their library\. /', $does) && preg_match('/\b(?:it|its|that (?!player\b|many\b|much\b)\w+)\b/', preg_match('/\b(?:exile|look at) the top\b/', $does) ? (string) preg_replace('/\b(?:play|cast) (?:it|that card|that spell)\b|\bexile it face down\b|\bit remains exiled\b|\bwhere X is its (?:power|toughness|mana value)\b/', '', $does) : $does)
            || ($effects = self::effects(self::aboutEvent($event, str_replace('that player', 'target player', $does)))) === null || ($effects = self::aboutThatPlayer($effects, in_array($told, ['owner', 'doer'], true) ? $told : (isset($whom) ? 'whom' : (isset($whose) ? 'whose' : true)))) === null) {
            return false;
        }
        self::addTriggers($result, $line, [$event], $effects, $extra);

        return true;
    }

    /**
     * Effects read with `target player` for the one an event is about.
     *
     * @param array[]     $effects
     * @param string|true $which   `whose` for whose object it is, `owner` for who owns it, `doer` for who did it to it, or else whom the event names.
     *
     * @return array[]|null Null when one could mean someone else.
     */
    private static function aboutThatPlayer(array $effects, string|bool $which): ?array
    {
        $named = false;
        foreach ($effects as $i => $effect) {
            // `that player loses 2 life and draws two cards`: the same one.
            if ($named && ($effect['sameTarget'] ?? false) && ($effect['theirs'] ?? 'player') === 'player' && ! isset($effect['toController'])) {
                $effects[$i] = ['thatPlayer' => $which] + array_diff_key($effect, ['sameTarget' => true, 'theirs' => true]);

                continue;
            }
            if ($effect['type'] === 'optional_cost') {
                if (($then = self::aboutThatPlayer($effect['then'], $which)) === null || $effect['items'] !== [] || isset($effect['else'])) {
                    return null;
                }
                $effect = ['then' => $then, 'text' => str_replace('target player', 'that player', $effect['text'])] + array_diff_key($effect, ['target' => true]);
            } elseif (($effect['target'] ?? null) === 'player') {
                // Only who does it changes hands here, not what does.
                if (isset($effect['to'])) {
                    return null;
                }
                $effect = ['thatPlayer' => $which] + ($effect['type'] === 'unless' ? ['text' => str_replace('Target player', 'That player', $effect['text'])] : []) + array_diff_key($effect, ['target' => true]);
                $named = true;
            } elseif (isset($effect['target'])) {
                return null;
            }
            $effects[$i] = $effect;
        }

        return $effects;
    }

    /**
     * The event some words name, without `Whenever`.
     *
     * @param string $words
     *
     * @return array{event: string, extra: array, player: string|null}|null
     *     Its name, what else must be so, and which player `that player` is: `you`, `opp` or `any`.
     */
    private static function eventSaid(string $words): ?array
    {
        if (str_starts_with($words, 'At ')) {
            return self::momentSaid($words);
        }
        if (($counted = self::countersSaid($words)) !== null) {
            return $counted;
        }
        // Only an instant or sorcery deals damage while it is a spell.
        $words = (string) preg_replace('/^a spell (?=(?:you control|an opponent controls) deals )/', 'an instant or sorcery spell ', $words);
        // `Whenever you tap an untapped creature an opponent controls, …`: whose it is, and who tapped it.
        if (preg_match('/^you tap (?:an|(?<some>one or more)) untapped (?<kind>.+?)s? (?:an opponent controls|your opponents control)$/', $words, $m) && ($kind = self::kindOf($m['kind'])) !== null) {
            return ['event' => 'one:tapped', 'extra' => ['by' => 'opp', 'kind' => $kind, 'how' => ['yours']] + ($m['some'] === '' ? [] : ['batch' => true]), 'player' => 'opp'];
        }
        // `When a spell or ability an opponent controls causes you to discard CARDNAME, …`
        if (preg_match('/^a spell or ability(?<whose> you control| an opponent controls)? (?<does>causes you to discard (?:CARDNAME|a card)|causes a land to be put into your graveyard from the battlefield|counters a spell|causes a player to shuffle their library)$/', $words, $m)) {
            $whose = ['' => [], ' you control' => ['how' => ['yours']], ' an opponent controls' => ['how' => ['theirs']]][$m['whose']];

            return match ($m['does']) {
                'counters a spell' => ['event' => 'one:countered', 'extra' => $whose, 'player' => null],
                'causes a player to shuffle their library' => ['event' => 'did:shuffled', 'extra' => ['how' => ['caused', ...$whose['how'] ?? []]], 'player' => 'any'],
                'causes you to discard a card' => ['event' => 'one:discarded', 'extra' => ['by' => 'you'] + $whose, 'player' => null],
                // `… causes a land to be put into your graveyard from the battlefield`
                'causes a land to be put into your graveyard from the battlefield' => ['event' => 'one:buried', 'extra' => ['kind' => '{land}', 'how' => ['to:your graveyard', ...$whose['how'] ?? []]], 'player' => null],
                default => ['event' => 'one:discarded', 'extra' => ['is' => 'self'] + $whose, 'player' => null],
            };
        }
        // `Whenever a white instant or sorcery spell causes you to gain life, …`
        if (preg_match('/^an? (?<spell>[a-z ]+ spell) causes you to gain life$/', $words, $m) && ($spell = self::onStack($m['spell'])) !== null) {
            return ['event' => 'did:gained', 'extra' => ['by' => 'you', 'stack' => $spell], 'player' => 'you'];
        }
        // `Whenever an instant or sorcery spell you control that targets only a single creature deals damage to that creature, …`
        if (preg_match('/^an? (?<spell>[a-z ]+ spell you control that targets only a single (?<what>creature|permanent)) (?<does>deals damage to )that \k<what>$/', $words, $m) && ($spell = self::onStack($m['spell'])) !== null) {
            return ['event' => 'one:hit', 'extra' => ['by' => 'you', 'to' => "{{$m['what']}}", 'about' => 'to', 'stack' => $spell], 'player' => null];
        }
        // `Whenever you pay CARDNAME's cumulative upkeep, …`
        if (preg_match('/^CARDNAME\'s (cumulative upkeep|echo cost) is paid$/', $words, $m)) {
            return ['event' => $m[1] === 'echo cost' ? 'one:echoed' : 'one:upkept', 'extra' => ['is' => 'self'], 'player' => null];
        }
        // `Whenever the first noncreature spell of a turn is cast, …`: whoever cast those before it.
        if (preg_match('/^the (?<n>first|second|third|fourth|fifth) (?:(?<kind>[a-z ]+) )?spell of a turn is cast$/', $words, $m) && ($kind = ($m['kind'] ?? '') === '' ? '{any}' : self::spellKind($m['kind'], '')) !== null) {
            return ['event' => 'one:cast', 'extra' => ['nth' => 1 + array_search($m['n'], ['first', 'second', 'third', 'fourth', 'fifth'], true), 'inAll' => true, 'kind' => $kind], 'player' => null];
        }
        // `Whenever CARDNAME and at least one other Warrior attack, …`
        if (preg_match('/^(?:you attack with CARDNAME and (?<another>another) (?<kind>.+)|CARDNAME and at least (?<n>\w+) other (?<kinds>.+?) attack)$/', $words, $m)) {
            [$n, $kind] = $m['another'] !== '' ? [1, self::kindOf($m['kind'])] : [self::amount($m['n']), self::kindOf($m['kinds'], true)];

            return $kind === null || ! is_int($n) ? null : ['event' => 'did:attacked', 'extra' => ['crowd' => [$n, substr($kind, 0, -1).'&other}'], 'along' => true], 'player' => null];
        }
        if (preg_match("/^(?:(you)(?:'re dealt| )|(an opponent|another player|enchanted opponent|enchanted player|a player|one or more players) )(.+)$/", str_replace("you're dealt", 'you are dealt', $words), $m)) {
            $by = $m[1] !== '' ? 'you' : ['an opponent' => 'opp', 'another player' => 'opp', 'enchanted opponent' => 'enchanted', 'enchanted player' => 'enchanted'][$m[2]] ?? null;
            $does = $m[1] !== '' ? $m[3] : (string) preg_replace(['/^searches\b/', '/^copies\b/', '/^(cast|draw|tap|discard|sacrifice|gain|lose|play|activate|attack|become|proliferate|shuffle|clash|reveal)s\b/'], ['search', 'copy', '$1'], $m[3]);

            return self::doing($does, $by);
        }
        if (($who = self::whoActs($words)) === null) {
            return null;
        }
        [$extra, $does] = $who;
        // `Whenever two or more creatures you control attack a player, …`
        if (isset($extra['crowd'])) {
            return preg_match('/^attacks?(?: a player| you)?$/', $does) ? ['event' => 'did:attacked', 'extra' => (str_ends_with($does, ' you') ? ['by' => 'opp'] : []) + $extra, 'player' => $extra['by'] ?? null] : null;
        }
        $card = isset($extra['card']);
        unset($extra['card']);
        // `If a card would be put into enchanted player's graveyard from anywhere, …`
        if ($card && str_starts_with($does, "is put into enchanted player's graveyard from anywhere")) {
            $does = str_replace("enchanted player's", 'a', $does);
            $extra += ['by' => 'enchanted'];
        }
        if ($card && preg_match("/^is put into (your|an opponent's|a) graveyard/", $does, $m)) {
            // Whose graveyard says whose card it is, which is who the event is about.
            $extra += ['your' => ['by' => 'you'], 'a' => []][$m[1]] ?? ['by' => 'opp'];
        } elseif ($card && preg_match('/^is put into exile from your /', $does)) {
            $extra += ['by' => 'you'];
        }
        foreach ($card ? self::CARD_DEEDS : self::DEEDS as $row) {
            [$pattern, $event, $more] = $row + [2 => []];
            if (preg_match("/^{$pattern}$/", $does, $m) && ($found = self::deed($event, $m, $more, $extra)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Who an event is about, when that is an object: `CARDNAME`, `equipped
     * creature`, `another creature you control with flying`.
     *
     * @return array{0: array, 1: string}|null What the trigger holds about it, and what it does, as one does it.
     */
    private static function whoActs(string $words): ?array
    {
        if (preg_match('/^CARDNAME (?!or |and )(.+)$/', $words, $m)) {
            // `Donnie & April enter`: one card, though its name says two.
            return [['is' => 'self'], self::singly($m[1])];
        }
        if (preg_match('/^(?:equipped|enchanted) (?:creature|permanent|artifact|land|planeswalker) (.+)$/', $words, $m)) {
            return [['is' => 'attached'], $m[1]];
        }
        if (! preg_match('/^(?:(?<self>CARDNAME or (?:another|an?)) |(?<batch>one or more) (?<others>other )?|(?<n>two|three|four|five) or more |(?<another>another) |an? )(?<rest>.+)$/', $words, $m)) {
            return null;
        }
        $text = $m['rest'];
        // `a creature you control with flying dies`: said the other way around.
        $text = (string) preg_replace("/^([^,]+?) (you control|an opponent controls|your opponents control|you don't control) (with (?:an? |one or more )?[^,]+? (?:on (?:it|them)|its power|its toughness|less|greater|flying|toxic|defender|trample|deathtouch|haste|menace|reach|vigilance|lifelink))(?= )/", '$1 $3 $2', $text);
        // `another creature you control of the chosen type`
        $text = (string) preg_replace('/^(\w+) (you control|an opponent controls) of the chosen type(?= )/', '$1 of the chosen type $2', $text);
        // `a noncreature source you control`: what a card is, wherever the source is.
        if (preg_match('/^(\w+) source\b/', $text, $one) && ($of = ObjectText::read("{$one[1]} card")) !== null && $of['rest'] === '' && $of['noun'] === 'card') {
            $read = ['selector' => $of['selector'], 'rest' => substr($text, strlen($one[0]))] + $of;
            $read['noun'] = '';
        }
        // `another card`, `a source`: anything.
        $any = preg_match('/^(?:source|permanent)s?\b(?! card| with )/', $text, $one) ? $one[0] : null;
        $read ??= $any !== null ? ['selector' => 'any', 'rest' => substr($text, strlen($any)), 'noun' => '', 'plural' => str_ends_with($any, 's')] : ObjectText::read($text, true);
        // `Whenever a card is put into your graveyard from anywhere`: any at all.
        if (preg_match('/^cards? (?=(?:is|are) put into )/', $text, $one)) {
            $read = ['selector' => 'any', 'rest' => ' '.substr($text, strlen($one[0])), 'noun' => 'card'];
        }
        // `a source of the chosen color deals damage`
        if ($any !== null && ($limit = self::chosenLimit($read['rest'])) !== null) {
            $read = ['selector' => implode('&', $limit[0]), 'rest' => substr($read['rest'], $limit[1])] + $read;
        }
        // `Whenever one or more land cards are put into your graveyard from your library, …`
        if ($read !== null && $read['noun'] === 'card') {
            return $m['n'] !== '' || $m['self'] !== '' ? null : [['kind' => '{'.$read['selector'].'}', 'card' => true] + ($m['another'] !== '' || $m['others'] !== '' ? ['other' => true] : []) + ($m['batch'] !== '' ? ['batch' => true] : []),
                self::singly(trim($read['rest']))];
        }
        if ($read === null || ! preg_match("/^(?<by> you control| an opponent controls| your opponents control| you don't control| that player controls| enchanted player controls)?(?<named> named CARDNAME)? (?<does>.+)$/", $read['rest'], $rest)) {
            return null;
        }
        $selector = $read['selector'];
        if (($rest['named'] ?? '') !== '') {
            $selector .= '&namesake';
        }
        $extra = match ($rest['by']) {
            '' => [],
            ' you control' => ['by' => 'you'],
            ' enchanted player controls' => ['by' => 'enchanted'],
            default => ['by' => 'opp'],
        };
        $does = $read['plural'] || $m['batch'] !== '' ? self::singly($rest['does']) : $rest['does'];
        if ($m['n'] !== '') {
            return [$extra + ['crowd' => [self::amount($m['n']), '{'.$selector.'}']], $does];
        }

        return [$extra + ($m['self'] !== '' ? ['is' => 'selfOr'] : []) + ['kind' => '{'.$selector.'}']
            + ($m['another'] !== '' || $m['others'] !== '' ? ['other' => true] : []) + ($m['batch'] !== '' ? ['batch' => true] : []), $does];
    }

    /** What several do, as one does it: `enter` as `enters`. */
    private static function singly(string $does): string
    {
        return (string) preg_replace(['/^(enter|leave|attack|block|deal|transform|mutate|evolve)\b/', '/^die\b/', '/^are\b/', '/^become\b/'], ['$1s', 'dies', 'is', 'becomes'], $does);
    }

    /** What a row of {@see DEEDS} says, with the words it left open. */
    private static function deed(string $event, array $m, array $more, array $extra): ?array
    {
        $how = $more['how'] ?? [];
        // Whom `that player` is: the one it was done to, the one who did it, or whose it is.
        $player = isset($extra['is']) && $extra['is'] !== 'selfOr' ? null : (($extra['by'] ?? '') === 'enchanted' ? 'any' : $extra['by'] ?? 'any');
        if (($m['under'] ?? '') !== '') {
            if (isset($extra['by'])) {
                return null;
            }
            $extra['by'] = 'you';
        }
        if (trim($m['tapped'] ?? '') !== '') {
            $how[] = trim($m['tapped']);
        }
        if (($m['from'] ?? '') !== '') {
            $how[] = 'from:'.$m['from'];
        }
        if (trim($m['how'] ?? '') !== '') {
            array_push($how, ...explode(' ', trim($m['how'])));
        }
        if (($m['least'] ?? '') !== '') {
            if (! is_int($more['least'] = self::amount($m['least']))) {
                return null;
            }
        }
        if (($m['what'] ?? '') !== '') {
            $how = [...$how, ...self::targetedBy($m['what'], $m['whose'] ?? '')];
            $player = in_array('theirs', $how, true) ? 'opp' : 'doer';
        }
        if (in_array('to:hand', $how, true)) {
            $player = 'owner';
        }
        if (($m['kind'] ?? '') !== '') {
            if (($kind = self::kindOf($m['kind'])) === null || isset($extra['is'])) {
                return null;
            }
            $extra['kind'] = '{'.trim(substr($extra['kind'] ?? '{any}', 1, -1).'&'.substr($kind, 1), '&');
        }
        if (($m['to'] ?? '') !== '') {
            if (($to = self::toWhom($m['to'])) === null) {
                return null;
            }
            $more = ['to' => $to['to']] + $more;
            if (str_starts_with($to['to'], 'p:')) {
                // `that player` is the one it was done to.
                [$player, $more['about']] = [$to['to'] === 'p:enchanted' ? 'any' : substr($to['to'], 2), null];
            } elseif ($to['many'] || ! isset($extra['is']) && array_filter(['creature', 'planeswalker'], fn (string $noun) => preg_match("/[{&|]{$noun}\b/", $to['to']) && ! preg_match("/[{&|](?:{$noun}\b|any\b)/", $extra['kind'] ?? '{any}')) === []) {
                // Which ones is not remembered, or `that creature` could be either.
                [$more['about'], $extra['batch']] = [null, $to['many'] ?: null];
                $extra['either'] = true;
            }
        }

        return ['event' => $event, 'extra' => array_filter(['how' => $how] + $more + $extra
            // Dealing damage to several at once is dealing damage once.
            + ($event === 'one:hit' && ! isset($more['to']) || $event === 'one:hurt' && ! isset($more['least']) ? ['once' => true] : []), fn (mixed $value) => $value !== null && $value !== []), 'player' => $player];
    }

    /** What a player does, by the rows of {@see DOINGS}. */
    private static function doing(string $does, ?string $by): ?array
    {
        $extra = $by === null ? [] : ['by' => $by];
        foreach (self::DOINGS as $row) {
            [$pattern, $event, $more] = $row + [2 => []];
            if (! preg_match("/^{$pattern}$/", $does, $m)) {
                continue;
            }
            $how = $more['how'] ?? [];
            if (($m['n'] ?? '') !== '') {
                $more['nth'] = ['second' => 2, 'third' => 3, 'fourth' => 4][$m['n']] ?? 1;
            }
            if (trim(($m['kind'] ?? '').($m['limit'] ?? '')) !== '') {
                $words = $m['kind'] ?? '';
                $kind = match (true) {
                    str_ends_with($event, 'cast') => self::spellKind($words, $m['limit'] ?? ''),
                    // `a noncreature nonland card`
                    in_array($event, ['one:discarded', 'one:shown'], true) && ($read = ObjectText::read(str_contains($words, 'card ') ? $words : "{$words} card", str_contains($words, 'card '))) !== null && $read['rest'] === '' && $read['noun'] === 'card' => "{{$read['selector']}}",
                    default => self::kindOf($words),
                };
                if ($kind === null) {
                    continue;
                }
                $more['kind'] = $kind;
            }
            if (($m['stack'] ?? '') !== '' && ($more['stack'] = self::onStack($m['stack'])) === null) {
                continue;
            }
            if (($m['object'] ?? '') !== '') {
                if (($object = self::toWhom($m['object'])) === null || ! str_starts_with($object['to'], '{')) {
                    continue;
                }
                $more += ['kind' => $object['to']] + ($object['other'] ? ['other' => true] : []) + ($object['many'] ? ['batch' => true] : []);
            }
            if (($m['least'] ?? '') !== '' && ! is_int($more['least'] = self::amount($m['least']))) {
                continue;
            }
            if (($m['exactly'] ?? '') !== '' && ! is_int($more['exactly'] = self::amount($m['exactly']))) {
                continue;
            }
            if (($m['linked'] ?? '') !== '') {
                $how[] = 'linked';
            }
            if (($m['from'] ?? '') !== '') {
                $how[] = str_starts_with($m['from'], 'anywhere') ? 'away' : ($m['from'] === 'their hand' ? 'from:hand' : "from:{$m['from']}");
            }
            if (trim($m['how'] ?? '') !== '') {
                // Mana abilities do not use the stack, so none is ever told of.
                array_push($how, ...(str_starts_with(trim($m['how']), 'that') ? [] : [trim($m['how'])]));
            }
            if (($m['what'] ?? '') !== '') {
                $how = [...$how, ...self::targetedBy($m['what'], $m['whose'] ?? '')];
            }
            if (($m['to'] ?? '') !== '') {
                if (($to = self::toWhom($m['to'])) === null) {
                    continue;
                }
                $more['to'] = $to['to'];
            }
            if (($m['crowd'] ?? '') !== '') {
                $exact = str_starts_with($m['crowd'], 'exactly ');
                if (! preg_match('/^(\w+) or more (.+)$/', (string) preg_replace('/^(?:exactly|at least) (\w+) /', '$1 or more ', $m['crowd']), $crowd) || ! is_int($n = self::amount($crowd[1])) || ($kind = self::kindOf($crowd[2], true)) === null) {
                    continue;
                }
                $more['crowd'] = [$n, $kind, ...($exact ? [true] : [])];
            }

            // However many deal it to them at once.
            $extra += $event === 'did:hurt' && ! isset($more['least']) ? ['once' => true] : [];

            return ['event' => $event, 'extra' => array_filter(['how' => $how] + $more + $extra, fn (mixed $value) => $value !== []), 'player' => in_array($event, ['did:targeted', 'did:aimed'], true) ? null : ($by === 'enchanted' ? 'any' : $by ?? 'any')];
        }

        return null;
    }

    /** `a spell`, `an instant or sorcery spell an opponent controls`, as {@see Happenings} says what targets something. */
    private static function targetedBy(string $what, string $whose): array
    {
        return [...match ($what) {
            'a spell' => ['spell'],
            'an ability' => ['ability'],
            'an instant or sorcery spell' => ['instant|sorcery'],
            'an Aura spell' => ['aura'],
            default => [],
        }, ...match (true) {
            // `an ability of a land you control named Labyrinth of Skophos`
            str_contains($whose, ' named ') => ['yours', 'of '.explode(' named ', $whose)[1]],
            default => [],
        }, ...match ($whose) {
            ' you control' => ['yours'],
            ' an opponent controls' => ['theirs'],
            default => [],
        }];
    }

    /**
     * Whom something is done to: a player, CARDNAME, or a description.
     *
     * @return array{to: string, many: bool, other: bool}|null
     */
    private static function toWhom(string $words): ?array
    {
        $player = ['you' => 'p:you', 'an opponent' => 'p:opp', 'an opponent or battle' => 'p:opp', 'one of your opponents' => 'p:opp', 'a player' => 'p:any', 'a player or battle' => 'p:any', 'another player' => 'p:opp', 'enchanted player' => 'p:enchanted', 'CARDNAME' => 'self'][$words] ?? null;
        if ($player !== null) {
            return ['to' => $player, 'many' => false, 'other' => false];
        }
        if (! preg_match('/^(?:an?|(another)|(one or more)(?: (other))?) (.+)$/', $words, $m)
            || ! preg_match("/^(.+?)( you control| an opponent controls| you don't control)?$/", $m[4], $whose) || ($kind = self::kindOf($whose[1])) === null) {
            return null;
        }

        return ['to' => ($whose[2] ?? '') === '' ? $kind : substr($kind, 0, -1).($whose[2] === ' you control' ? '&you}' : '&opp}'), 'many' => $m[2] !== '', 'other' => $m[1] !== '' || $m[3] !== ''];
    }

    /** A description from start to end, as a selector in braces. */
    private static function kindOf(string $words, bool $plural = false): ?string
    {
        if (in_array($words, ['permanent', 'permanents', 'source'], true)) {
            return '{any}';
        }
        $read = ObjectText::read($words, true);

        return $read === null || $read['rest'] !== '' || $read['noun'] !== '' ? null : "{{$read['selector']}}";
    }

    /** Which spells: `instant or sorcery`, `creature` and ` with power 4 or greater`. */
    private static function spellKind(string $words, string $limit): ?string
    {
        // `spells you don't own`: said of the card.
        [$limit, $own] = str_ends_with($limit, " you don't own") ? [substr($limit, 0, -strlen(" you don't own")), true] : [$limit, false];
        [$limit, $lent] = str_ends_with($limit, " they don't own") ? [substr($limit, 0, -strlen(" they don't own")), true] : [$limit, false];
        $selector = self::spellsNamed($words, (string) preg_replace('/^ that has (?=flash|convoke)/', ' with ', $limit));

        return $selector === null || preg_match(self::MOVING, $selector) ? null : '{'.($own || $lent ? ($selector === 'any' ? '' : "{$selector}&").($own ? 'not:owned' : 'borrowed') : $selector).'}';
    }
}
