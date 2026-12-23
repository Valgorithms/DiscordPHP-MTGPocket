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
    private const string YOURS = 'mill|incubate|investigate|surveil|proliferate|discover';

    /** Ways to say something, by what is read already. */
    private const array REWORDED = [
        // Each to the hand of its own owner.
        '/\b([Rr]eturn (?:[^.\n"]+ )?'.self::SEVERAL.' (?:other )?target [^.\n"]*? to) their owner\'s hand\b/' => "$1 their owners' hands",
        '/\b([Rr]eturn '.self::SEVERAL.' (?:other )?target [^.\n"]*? you own to) your hand\b/' => "$1 their owners' hands",
        '/\b([Rr]eturn (?:up to one )?target [\w-]+(?: or [\w-]+)?) you own to your hand\b/' => "$1 you own to its owner's hand",
        '/\b([Pp]roliferate), then proliferate again\b/' => '$1 twice',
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
        '/\b(sacrifices an? (?:[\w-]+ )?creature(?: of their choice)?\. You (?:gain life|draw cards) equal to )that creature\'s (power|toughness)\b/' => '$1the greatest $2 among creatures sacrificed this way',
        '/^(Remove all [^.\n"]*?counters from [^.\n"]+\. )Draw that many cards\./m' => '$1Draw a card for each counter removed this way.',
        '/^(Draw a card for each )(creature you control[^.\n"]*)\. Those creatures (gain) /m' => '$1$2. Each $2 $3s ',
        '/^(Search target [^.\n"]+ and exile it\. )(You gain life equal to )its (mana value\. )(Then that player shuffles\.)/m' => "$1$4 $2the exiled card's $3",
        '/^Choose ((?:up to \w+|one or two|\w+) target [^.\n"]+)\. (Return|Exile|Destroy) them( [^.\n"]+)?\.$/m' => '$2 $1$3.',
        '/^(You (?:gain life|draw cards)|Draw cards) equal to (target [^.\n"]+?)\'s (power|toughness|mana value)\./m' => "Choose $2. $1 equal to that creature's $3.",
        '/^(You (?:gain life|draw cards)|Draw cards) equal to the (power|toughness|mana value) of (target [^.\n"]+)\./m' => "Choose $3. $1 equal to that creature's $2.",
        '/^(Each player may [^.\n"]+?)(?:\. E|, then e)ach player who does ([\w-]+?)s (?=\w+ cards)/m' => '$1. If they do, they $2 ',
        "/^(You have no maximum hand size) and (don't lose the game for having 0 or less life\\.)$/m" => "$1.\nYou $2",
        '/(?<= damage to )the (?:land|creature|permanent|artifact)(?=\'s controller\b)/' => 'that permanent',
        // One comma ends what is asked.
        '/\b(If (?:it|that \w+)(?:\'s| is| was) an? [A-Z]\w+), (?=[A-Z]\w+, (?:[A-Z]\w+, )?or [A-Z]\w+, )/' => '$1 or ',
        '/\b(If (?:it|that \w+)(?:\'s| is| was) an? (?:[A-Z]\w+ or )?[A-Z]\w+), (?:or )?(?=[A-Z]\w+, (?:or [A-Z]\w+, )?(?!or ))/' => '$1 or ',
        '/\b(If (?:it|that \w+)(?:\'s| is| was) an? (?:[A-Z]\w+ or )+[A-Z]\w+), or (?=[A-Z]\w+, )/' => '$1 or ',
        // Who does it is you, in any case.
        '/(?<=, )you (?=(?:'.self::YOURS.')\b)/' => '',
        '/^Shuffle your library, then (?=exile )/m' => 'Shuffle your library. ',
    ];

    /** A text said in the words that are read. */
    private static function reworded(string $text): string
    {
        $text = (string) preg_replace(array_keys(self::REWORDED), array_values(self::REWORDED), $text);
        // A choice of two has no third.
        $text = str_replace(["\n• Create .", ', Choose one —'], ['', ', choose one —'], $text);

        // `You mill two cards.` begins a sentence as `Mill two cards.`
        return (string) preg_replace_callback('/(?<=^|\. |: )You ('.self::YOURS.')\b/m', fn (array $m) => ucfirst($m[1]), $text);
    }
}
