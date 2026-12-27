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

namespace MTGPocket\Decks;

/** What the words on cards mean, for players who are new to the game. */
final class Glossary
{
    public const array WORDS = [
        'double strike' => 'A creature with double strike deals its combat damage twice: once before creatures without first strike or double strike, and once with them.',
        'first strike' => 'A creature with first strike deals its combat damage before creatures without it. What it destroys that way does not hit back.',
        'flying' => 'A creature with flying can only be blocked by creatures with flying or reach.',
        'reach' => 'A creature with reach can block creatures with flying.',
        'deathtouch' => 'Any damage that a creature with deathtouch deals to another creature destroys it, however large it is.',
        'trample' => 'When a creature with trample is blocked, the damage that is more than it takes to destroy the blockers goes through to the player.',
        'lifelink' => 'Whenever something with lifelink deals damage, its controller gains that much life.',
        'haste' => 'A creature with haste can attack on the turn it comes into play. Others have to wait a turn.',
        'vigilance' => 'A creature with vigilance does not tap when it attacks, so it can still block on the next turn of your opponent.',
        'menace' => 'A creature with menace can only be blocked by two or more creatures.',
        'hexproof' => 'Something with hexproof can not be the target of spells and abilities of your opponents.',
        'indestructible' => 'Something indestructible is not destroyed by damage or by effects that say "destroy". It can still be exiled or sacrificed.',
        'ward' => 'When an opponent targets something with ward, they have to pay the cost behind the word, or their spell or ability is countered.',
        'defender' => 'A creature with defender can block, but not attack.',
        'flash' => 'A card with flash can be played at any time you could play an instant, also in the turn of your opponent.',
        'prowess' => 'A creature with prowess gets +1/+1 until the end of the turn whenever you play a card that is not a creature or a land.',
        'scry' => 'To scry, look at that many cards on top of your library. Put any of them on the bottom, and the rest back on top in any order.',
        'surveil' => 'To surveil, look at that many cards on top of your library. Put any of them into your graveyard, and the rest back on top in any order.',
        'mill' => 'To mill, put that many cards from the top of a library into the graveyard.',
        'flashback' => 'A card with flashback can be played once more from your graveyard for its flashback cost. Then it is exiled.',
        'kicker' => 'You may pay the kicker cost as well when you play the card, and then it does more.',
        'token' => 'A token is a creature or another permanent that a card makes. It is no card, and is gone for good when it leaves play.',
        'graveyard' => 'The graveyard is your discard pile. Creatures that die and spells that are done go there.',
        'exile' => 'What is exiled is put aside, out of the game. It usually does not come back.',
        'sacrifice' => 'To sacrifice something, put it from play into its owner\'s graveyard. Only its controller can do that, and nothing can save it.',
        'library' => 'Your library is the pile of cards you draw from.',
        'mana value' => 'The mana value of a card is all the mana in its cost added up: {2}{G}{G} is 4.',
        'mana' => 'Mana is what you pay for cards with. Each land makes one a turn when you tap it, in its color.',
        'legendary' => 'You can only have one of the same legendary card in play. When a second one arrives, you keep one of them.',
        'equip' => 'Pay the equip cost in your own turn to put the equipment on a creature of yours. It stays in play when that creature dies.',
        'counter' => 'To counter a spell is to stop it: it does nothing and goes to the graveyard. A +1/+1 counter is something else, a mark that makes a creature larger for as long as it is there.',
        'instant' => 'An instant can be played at any time, also in the turn of your opponent or during a fight.',
        'sorcery' => 'A sorcery can only be played in your own turn, before or after combat.',
        'summoning sick' => 'A creature that came into play this turn can not attack or tap for its abilities yet. Haste gets around that.',
    ];

    /** The word that someone wants explained, or null when they ask for something else. */
    public static function asked(string $words): ?string
    {
        foreach (array_keys(self::WORDS) as $word) {
            $said = preg_quote($word, '/').'(?:s|ed|ness)?';
            if (preg_match("/^(?:(?:so |ok |and )?what(?:'s| is| are| does| do)|explain|how does|how do|tell me what|define)(?: (?:a|an|the|it|mean|means|exactly|is|word)){0,3} [\"']?{$said}[\"']?(?: (?:do|does|mean|means|work|works|exactly|is))*\\s*[?.!]*$/i", $words)
                || preg_match("/^[\"']?{$said}[\"']? ?\\?+$/i", $words)
                || preg_match("/\\b(?:meaning of|what does|explain what) (?:a |an |the )?[\"']?{$said}[\"']?(?: means?)?\\b/i", $words)) {
                return $word;
            }
        }

        return null;
    }
}
