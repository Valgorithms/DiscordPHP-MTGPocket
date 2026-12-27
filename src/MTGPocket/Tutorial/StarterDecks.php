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

namespace MTGPocket\Tutorial;

use MTGPocket\Cards\BasicLands;
use MTGPocket\Game\Mana\ManaCost;

/**
 * The two fixed 40-card decks of a practice game: plain creatures, a few
 * simple spells and the keywords the tutorial explains (haste, reach,
 * flying, vigilance, deathtouch, trample). Their card data is kept here,
 * so practice games work before any set has been imported and need no
 * cards from anyone's collection.
 *
 * @since 0.7.0
 */
final class StarterDecks
{
    /** The new player's deck. */
    public const string PLAYER_DECK = 'Red-Green Starter';

    /** The bot's deck. */
    public const string BOT_DECK = 'White-Black Starter';

    /**
     * The cards both decks use, shaped like pool cards. `scryfallId` is the
     * printing whose picture is shown.
     *
     * @var array<string, array>
     */
    public const array CARDS = [
        // Red and green.
        'Raging Goblin' => ['scryfallId' => '3ee34158-867f-4685-8f2b-af9469b628c3', 'manaCost' => '{R}', 'type' => 'Creature — Goblin Berserker', 'power' => '1', 'toughness' => '1', 'text' => 'Haste', 'colors' => ['R']],
        'Grizzly Bears' => ['scryfallId' => '409f9b88-f03e-40b6-9883-68c14c37c0de', 'manaCost' => '{1}{G}', 'type' => 'Creature — Bear', 'power' => '2', 'toughness' => '2', 'text' => null, 'colors' => ['G']],
        'Gray Ogre' => ['scryfallId' => '41023495-d3cb-4cb0-b95c-f717480a76a5', 'manaCost' => '{2}{R}', 'type' => 'Creature — Ogre', 'power' => '2', 'toughness' => '2', 'text' => null, 'colors' => ['R']],
        'Centaur Courser' => ['scryfallId' => '3b625203-6c50-4b14-928c-6b0aec1375a2', 'manaCost' => '{2}{G}', 'type' => 'Creature — Centaur Warrior', 'power' => '3', 'toughness' => '3', 'text' => null, 'colors' => ['G']],
        'Hill Giant' => ['scryfallId' => '14c2be6a-9ca6-4d3a-8dd0-db4ea40799f8', 'manaCost' => '{3}{R}', 'type' => 'Creature — Giant', 'power' => '3', 'toughness' => '3', 'text' => null, 'colors' => ['R']],
        'Giant Spider' => ['scryfallId' => '8c6f99a5-40be-4fb1-bd9b-96a9adc5c2af', 'manaCost' => '{3}{G}', 'type' => 'Creature — Spider', 'power' => '2', 'toughness' => '4', 'text' => 'Reach', 'colors' => ['G']],
        'Craw Wurm' => ['scryfallId' => '3875f73d-6108-488b-bd34-4cf2c23ce6b3', 'manaCost' => '{4}{G}{G}', 'type' => 'Creature — Wurm', 'power' => '6', 'toughness' => '4', 'text' => null, 'colors' => ['G']],
        'Colossal Dreadmaw' => ['scryfallId' => '8059c52b-5d25-4052-b48a-e9e219a7a546', 'manaCost' => '{4}{G}{G}', 'type' => 'Creature — Dinosaur', 'power' => '6', 'toughness' => '6', 'text' => 'Trample', 'colors' => ['G']],
        'Shock' => ['scryfallId' => '00365412-41db-427c-9109-8f69c17c326d', 'manaCost' => '{R}', 'type' => 'Instant', 'text' => 'Shock deals 2 damage to any target.', 'colors' => ['R']],
        'Giant Growth' => ['scryfallId' => '06ec9e8b-4bd8-4caf-a559-6514b7ab4ca4', 'manaCost' => '{G}', 'type' => 'Instant', 'text' => 'Target creature gets +3/+3 until end of turn.', 'colors' => ['G']],
        // White and black.
        'Savannah Lions' => ['scryfallId' => '9c9ac1bc-cdf3-4fa6-8319-a7ea164e9e47', 'manaCost' => '{W}', 'type' => 'Creature — Cat', 'power' => '2', 'toughness' => '1', 'text' => null, 'colors' => ['W']],
        'Glory Seeker' => ['scryfallId' => '2bd51dd3-ce49-41cf-85ef-a5a1428bc71b', 'manaCost' => '{1}{W}', 'type' => 'Creature — Human Soldier', 'power' => '2', 'toughness' => '2', 'text' => null, 'colors' => ['W']],
        'Walking Corpse' => ['scryfallId' => 'ccba369f-f4d1-493d-bc5f-271b7e4d8090', 'manaCost' => '{1}{B}', 'type' => 'Creature — Zombie', 'power' => '2', 'toughness' => '2', 'text' => null, 'colors' => ['B']],
        'Typhoid Rats' => ['scryfallId' => '9f8723f6-96b1-4441-8a57-435fb82d6db4', 'manaCost' => '{B}', 'type' => 'Creature — Rat', 'power' => '1', 'toughness' => '1', 'text' => 'Deathtouch (Any amount of damage this deals to a creature is enough to destroy it.)', 'colors' => ['B']],
        'Pillarfield Ox' => ['scryfallId' => 'f79d3bba-18b0-4c56-a90b-8e28935a6a7a', 'manaCost' => '{3}{W}', 'type' => 'Creature — Ox', 'power' => '2', 'toughness' => '4', 'text' => null, 'colors' => ['W']],
        'Siege Mastodon' => ['scryfallId' => '71fd27a8-2de6-454f-8174-a60918bfe60e', 'manaCost' => '{4}{W}', 'type' => 'Creature — Elephant', 'power' => '3', 'toughness' => '5', 'text' => null, 'colors' => ['W']],
        'Serra Angel' => ['scryfallId' => '5fe2d063-a9b1-4693-9841-923210bf09d7', 'manaCost' => '{3}{W}{W}', 'type' => 'Creature — Angel', 'power' => '4', 'toughness' => '4', 'text' => 'Flying, vigilance', 'colors' => ['W']],
        'Bogstomper' => ['scryfallId' => '05145a8d-0bfb-4f07-87cf-65875310bdb4', 'manaCost' => '{4}{B}{B}', 'type' => 'Creature — Beast', 'power' => '6', 'toughness' => '5', 'text' => null, 'colors' => ['B']],
        'Murder' => ['scryfallId' => '0f2eb849-b3ab-4d26-86c5-235c8161cf2a', 'manaCost' => '{1}{B}{B}', 'type' => 'Instant', 'text' => 'Destroy target creature.', 'colors' => ['B']],
    ];

    /**
     * The new player's deck: name => copies.
     *
     * @var array<string, int>
     */
    public const array PLAYER = [
        'Forest' => 8, 'Mountain' => 8,
        'Raging Goblin' => 2, 'Grizzly Bears' => 4, 'Gray Ogre' => 2, 'Centaur Courser' => 3, 'Hill Giant' => 3,
        'Giant Spider' => 2, 'Craw Wurm' => 2, 'Colossal Dreadmaw' => 1, 'Shock' => 3, 'Giant Growth' => 2,
    ];

    /**
     * The bot's deck: name => copies.
     *
     * @var array<string, int>
     */
    public const array BOT = [
        'Plains' => 8, 'Swamp' => 8,
        'Savannah Lions' => 4, 'Glory Seeker' => 4, 'Walking Corpse' => 4, 'Typhoid Rats' => 2, 'Pillarfield Ox' => 3,
        'Siege Mastodon' => 2, 'Serra Angel' => 2, 'Bogstomper' => 2, 'Murder' => 1,
    ];

    /**
     * A deck as card data, one entry per copy.
     *
     * @param array<string, int> $list Name => copies.
     *
     * @return array[]
     */
    public static function cards(array $list): array
    {
        $cards = [];
        foreach ($list as $name => $count) {
            array_push($cards, ...array_fill(0, $count, self::card((string) $name)));
        }

        return $cards;
    }

    /**
     * One card's data.
     *
     * @param string $name
     *
     * @throws \OutOfBoundsException When neither deck has the card.
     *
     * @return array
     */
    public static function card(string $name): array
    {
        if (($key = BasicLands::key($name)) !== null) {
            return BasicLands::card($key);
        }
        if (! isset(self::CARDS[$name])) {
            throw new \OutOfBoundsException("The starter decks have no {$name}.");
        }
        $card = self::CARDS[$name];

        return [
            'uuid' => 'starter:'.strtolower((string) preg_replace('/\W+/', '-', $name)),
            'name' => $name,
            'rarity' => 'common',
            'manaValue' => (float) ManaCost::parse($card['manaCost'])->manaValue(),
        ] + $card;
    }
}
