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

/*
 * What the standalone game (`bin/mtgpocket-server.php`) gives its players
 * between games: starter decks, solo battles, goals and what games pay.
 * Change them here; the server reads this file when it starts.
 *
 * Cards are named as in the first set, `resources/pools/FDN.json`, which the
 * server adds to the card pools when it is missing. Basic lands are free and
 * can be in any deck. `ArenaTest` checks that every deck here is whole.
 */

/** The five decks a new player picks one of. They come back as opponents. */
$starters = [
    'skies' => [
        'name' => 'Clear Skies', 'colors' => ['W', 'U'], 'cover' => 'Serra Angel',
        'text' => 'Small flying creatures that most others cannot block.',
        'cards' => [
            'Plains' => 9, 'Island' => 8,
            'Healer\'s Hawk' => 2, 'Helpful Hunter' => 1, 'Strix Lookout' => 2, 'Youthful Valkyrie' => 1, 'Dazzling Angel' => 2, 'Mocking Sprite' => 2,
            'Empyrean Eagle' => 2, 'Inspiring Paladin' => 1, 'Vanguard Seraph' => 2, 'Angel of Finality' => 1, 'Icewind Elemental' => 2, 'Serra Angel' => 1,
            'Skyship Buccaneer' => 1, 'Fleeting Flight' => 1, 'Joust Through' => 1, 'Banishing Light' => 1,
        ],
    ],
    'blood' => [
        'name' => 'Blood and Blessings', 'colors' => ['W', 'B'], 'cover' => 'Elenda, Saint of Dusk',
        'text' => 'Gains life, and turns every bit of it into stronger creatures.',
        'cards' => [
            'Plains' => 9, 'Swamp' => 8,
            'Healer\'s Hawk' => 2, 'Sanguine Syphoner' => 2, 'Ajani\'s Pridemate' => 2, 'Hungry Ghoul' => 1, 'Marauding Blight-Priest' => 2, 'Dazzling Angel' => 2,
            'Vampire Nighthawk' => 1, 'Fiendish Panda' => 1, 'Felidar Savior' => 2, 'Vanguard Seraph' => 2, 'Crypt Feaster' => 1, 'Vampire Soulcaller' => 1,
            'Elenda, Saint of Dusk' => 1, 'Stab' => 1, 'Hero\'s Downfall' => 1, 'Bake into a Pie' => 1,
        ],
    ],
    'raid' => [
        'name' => 'Goblin Raid', 'colors' => ['B', 'R'], 'cover' => 'Searslicer Goblin',
        'text' => 'Quick creatures that want to attack every turn.',
        'cards' => [
            'Mountain' => 10, 'Swamp' => 7,
            'Fanatical Firebrand' => 2, 'Infestation Sage' => 1, 'Courageous Goblin' => 2, 'Burglar Rat' => 1, 'Axgard Cavalry' => 1, 'Searslicer Goblin' => 1,
            'Goblin Boarders' => 2, 'Brazen Scourge' => 1, 'Perforating Artist' => 1, 'Gutless Plunderer' => 1, 'Battlesong Berserker' => 1, 'Crypt Feaster' => 1,
            'Strongbox Raider' => 1, 'Gorehorn Raider' => 2, 'Burst Lightning' => 2, 'Stab' => 1, 'Goblin Surprise' => 1, 'Fiery Annihilation' => 1,
        ],
    ],
    'wilds' => [
        'name' => 'Call of the Wilds', 'colors' => ['R', 'G'], 'cover' => 'Quakestrider Ceratops',
        'text' => 'Makes mana fast and plays the biggest creatures around.',
        'cards' => [
            'Forest' => 11, 'Mountain' => 6,
            'Llanowar Elves' => 2, 'Gnarlid Colony' => 2, 'Wary Thespian' => 1, 'Beast-Kin Ranger' => 2, 'Ambush Wolf' => 1, 'Eager Trufflesnout' => 1,
            'Treetop Snarespinner' => 1, 'Cackling Prowler' => 2, 'Spitfire Lagac' => 1, 'Ashroot Animist' => 1, 'Elfsworn Giant' => 1, 'Gorehorn Raider' => 1,
            'Apothecary Stomper' => 1, 'Affectionate Indrik' => 1, 'Quakestrider Ceratops' => 1, 'Giant Growth' => 1, 'Bite Down' => 1, 'Burst Lightning' => 1, 'Felling Blow' => 1,
        ],
    ],
    'storm' => [
        'name' => 'Spark and Storm', 'colors' => ['U', 'R'], 'cover' => 'Balmor, Battlemage Captain',
        'text' => 'Instants and sorceries that make its wizards hit harder.',
        'cards' => [
            'Island' => 8, 'Mountain' => 9,
            'Drake Hatcher' => 1, 'Firebrand Archer' => 2, 'Balmor, Battlemage Captain' => 1, 'Heartfire Immolator' => 2, 'Mischievous Mystic' => 1, 'Mocking Sprite' => 2,
            'Firespitter Whelp' => 2, 'Crackling Cyclops' => 1, 'Strix Lookout' => 1, 'Lightshell Duo' => 2, 'Icewind Elemental' => 1, 'Shivan Dragon' => 1,
            'Burst Lightning' => 2, 'Abrade' => 1, 'Fiery Annihilation' => 2, 'Incinerating Blast' => 1,
        ],
    ],
];

return [
    // Packs to open on the first day, besides the free one of each day.
    'welcome_packs' => 2,

    'starters' => $starters,

    // Solo battles, played in order. `life` is what the opponent starts with
    // (you have 20), `deck` one of the starters or cards of its own. The
    // prize is paid for the first win; later wins pay `solo_again` below.
    // `back` and `lands`, of a chapter or one battle, are the opponent's card
    // back and lands out of config/looks.php.
    'chapters' => [
        [
            'name' => 'First Steps',
            'text' => 'Simple decks and opponents with less life than you.',
            'prize' => ['points' => 100, 'packs' => 1],
            'lands' => 'country',
            'stages' => [
                ['id' => 'goblins', 'name' => 'The Goblin Gang', 'life' => 10, 'cover' => 'Courageous Goblin', 'colors' => ['R'], 'back' => 'horde', 'deck' => [
                    'Mountain' => 17, 'Fanatical Firebrand' => 4, 'Courageous Goblin' => 4, 'Axgard Cavalry' => 4, 'Firebrand Archer' => 3, 'Goblin Boarders' => 4, 'Gorehorn Raider' => 2, 'Goblin Surprise' => 2,
                ]],
                ['id' => 'shepherd', 'name' => 'The Shepherd', 'life' => 10, 'cover' => 'Savannah Lions', 'colors' => ['W'], 'back' => 'planechase', 'deck' => [
                    'Plains' => 18, 'Savannah Lions' => 2, 'Hare Apparent' => 2, 'Helpful Hunter' => 4, 'Cathar Commando' => 4, 'Prideful Parent' => 3, 'Inspiring Paladin' => 3, 'Armasaur Guide' => 4,
                ]],
                ['id' => 'graves', 'name' => 'The Restless Graves', 'life' => 15, 'cover' => 'Crypt Feaster', 'colors' => ['B'], 'back' => 'vintage', 'deck' => [
                    'Swamp' => 17, 'Infestation Sage' => 3, 'Diregraf Ghoul' => 3, 'Hungry Ghoul' => 4, 'Gutless Plunderer' => 3, 'Crypt Feaster' => 4, 'Soul-Shackled Zombie' => 3, 'Stab' => 2, 'Bake into a Pie' => 1,
                ]],
                ['id' => 'tower', 'name' => 'The Tower by the Sea', 'life' => 18, 'cover' => 'Icewind Elemental', 'colors' => ['U'], 'back' => 'anniversary', 'deck' => [
                    'Island' => 17, 'Aegis Turtle' => 2, 'Strix Lookout' => 4, 'Mocking Sprite' => 4, 'Lightshell Duo' => 4, 'Bigfin Bouncer' => 3, 'Icewind Elemental' => 4, 'Grappling Kraken' => 1, 'Uncharted Voyage' => 1,
                ]],
                ['id' => 'ranger', 'name' => 'The Forest Ranger', 'life' => 15, 'cover' => 'Beast-Kin Ranger', 'colors' => ['G'], 'back' => 'hydra', 'deck' => [
                    'Forest' => 17, 'Llanowar Elves' => 2, 'Gnarlid Colony' => 4, 'Wary Thespian' => 4, 'Beast-Kin Ranger' => 3, 'Eager Trufflesnout' => 2, 'Cackling Prowler' => 3, 'Treetop Snarespinner' => 2, 'Apothecary Stomper' => 1, 'Giant Growth' => 2,
                ]],
            ],
        ],
        [
            'name' => 'The Five Rivals',
            'text' => 'Each rival plays one of the five starter decks.',
            'prize' => ['points' => 150, 'packs' => 1],
            'back' => 'archenemy', 'lands' => 'golden',
            'stages' => [
                ['id' => 'rival-storm', 'name' => 'Rival of the Storm', 'life' => 20, 'cover' => 'Balmor, Battlemage Captain', 'colors' => ['U', 'R'], 'deck' => 'storm'],
                ['id' => 'rival-raid', 'name' => 'Rival of the Raid', 'life' => 20, 'cover' => 'Searslicer Goblin', 'colors' => ['B', 'R'], 'deck' => 'raid'],
                ['id' => 'rival-wilds', 'name' => 'Rival of the Wilds', 'life' => 20, 'cover' => 'Quakestrider Ceratops', 'colors' => ['R', 'G'], 'deck' => 'wilds'],
                ['id' => 'rival-skies', 'name' => 'Rival of the Skies', 'life' => 20, 'cover' => 'Serra Angel', 'colors' => ['W', 'U'], 'deck' => 'skies'],
                ['id' => 'rival-blood', 'name' => 'Rival of the Blood', 'life' => 20, 'cover' => 'Elenda, Saint of Dusk', 'colors' => ['W', 'B'], 'deck' => 'blood'],
            ],
        ],
        [
            'name' => 'Masters of the Arena',
            'text' => 'Strong decks, and opponents with more life than you.',
            'prize' => ['points' => 200, 'packs' => 2],
            'lands' => 'stars',
            'stages' => [
                ['id' => 'boss', 'name' => 'The Mob Boss', 'life' => 22, 'cover' => 'Krenko, Mob Boss', 'colors' => ['R'], 'back' => 'horde', 'deck' => [
                    'Mountain' => 17, 'Fanatical Firebrand' => 3, 'Searslicer Goblin' => 3, 'Courageous Goblin' => 2, 'Brazen Scourge' => 3, 'Battlesong Berserker' => 2, 'Krenko, Mob Boss' => 2, 'Dragon Trainer' => 2, 'Shivan Dragon' => 1, 'Burst Lightning' => 3, 'Fiery Annihilation' => 2,
                ]],
                ['id' => 'court', 'name' => 'The Elven Court', 'life' => 22, 'cover' => 'Dwynen, Gilt-Leaf Daen', 'colors' => ['G'], 'back' => 'hydra', 'deck' => [
                    'Forest' => 17, 'Llanowar Elves' => 4, 'Dwynen\'s Elite' => 4, 'Elvish Archdruid' => 2, 'Spinner of Souls' => 2, 'Cackling Prowler' => 2, 'Dwynen, Gilt-Leaf Daen' => 1, 'Elvish Regrower' => 3, 'Quilled Greatwurm' => 1, 'Bite Down' => 3, 'Overrun' => 1,
                ]],
                ['id' => 'choir', 'name' => 'The Angel Choir', 'life' => 22, 'cover' => 'Herald of Eternal Dawn', 'colors' => ['W'], 'back' => 'planechase', 'deck' => [
                    'Plains' => 17, 'Healer\'s Hawk' => 3, 'Helpful Hunter' => 4, 'Youthful Valkyrie' => 2, 'Dazzling Angel' => 3, 'Inspiring Paladin' => 3, 'Felidar Savior' => 2, 'Angel of Finality' => 2, 'Serra Angel' => 2, 'Herald of Eternal Dawn' => 1, 'Stroke of Midnight' => 1,
                ]],
                ['id' => 'vampires', 'name' => 'The Vampire Lords', 'life' => 24, 'cover' => 'Bloodthirsty Conqueror', 'colors' => ['B'], 'back' => 'vintage', 'deck' => [
                    'Swamp' => 17, 'Infestation Sage' => 2, 'Vampire Gourmand' => 3, 'Vengeful Bloodwitch' => 3, 'Marauding Blight-Priest' => 3, 'Vampire Nighthawk' => 3, 'Stromkirk Bloodthief' => 2, 'High-Society Hunter' => 1, 'Bloodthirsty Conqueror' => 1, 'Rune-Scarred Demon' => 1, 'Hero\'s Downfall' => 2, 'Bake into a Pie' => 2,
                ]],
                ['id' => 'dragons', 'name' => 'The Dragon\'s Lair', 'life' => 30, 'cover' => 'Drakuseth, Maw of Flames', 'colors' => ['R'], 'back' => 'god', 'deck' => [
                    'Mountain' => 17, 'Heartfire Immolator' => 2, 'Firespitter Whelp' => 4, 'Flamewake Phoenix' => 3, 'Brazen Scourge' => 2, 'Dragon Trainer' => 2, 'Shivan Dragon' => 3, 'Twinflame Tyrant' => 1, 'Drakuseth, Maw of Flames' => 1, 'Burst Lightning' => 4, 'Fiery Annihilation' => 1,
                ]],
            ],
        ],
    ],

    // Things to do once, which show a new player around. `event` is one of
    // `pack` (a pack opened), `solo` (a solo battle won), `deck` (a deck
    // saved) and `table` (a game with another player played to the end).
    'goals' => [
        ['id' => 'first-pack', 'label' => 'Open a pack', 'event' => 'pack', 'goal' => 1, 'points' => 50, 'packs' => 0],
        ['id' => 'first-win', 'label' => 'Win a solo battle', 'event' => 'solo', 'goal' => 1, 'points' => 50, 'packs' => 0],
        ['id' => 'first-deck', 'label' => 'Build or change a deck', 'event' => 'deck', 'goal' => 1, 'points' => 50, 'packs' => 1],
        ['id' => 'five-wins', 'label' => 'Win 5 solo battles', 'event' => 'solo', 'goal' => 5, 'points' => 100, 'packs' => 1],
        ['id' => 'first-table', 'label' => 'Play a game with another player', 'event' => 'table', 'goal' => 1, 'points' => 100, 'packs' => 1],
        ['id' => 'ten-packs', 'label' => 'Open 10 packs', 'event' => 'pack', 'goal' => 10, 'points' => 200, 'packs' => 1],
    ],

    // Points for solo battles and games with other players. A game that ends before turn
    // `min_turns` pays nothing, and neither do more than `paid_per_day` of
    // them; the first win of a solo battle always pays its prize.
    'pay' => ['solo_again' => 15, 'win' => 50, 'play' => 10, 'min_turns' => 3, 'paid_per_day' => 10],

    // Card backs and land pictures to unlock.
    'looks' => require __DIR__.'/looks.php',

    // Daily and weekly missions, as in config/quests.php. The bot's ask for
    // ranked games, which the standalone game does not have.
    'missions' => [
        'daily_count' => 3,
        'weekly_count' => 2,
        'daily' => [
            ['id' => 'arena-daily-pack', 'label' => 'Open a pack', 'event' => 'pack', 'goal' => 1, 'points' => 20],
            ['id' => 'arena-daily-play-2', 'label' => 'Play 2 games', 'event' => 'game', 'goal' => 2, 'points' => 30],
            ['id' => 'arena-daily-play-4', 'label' => 'Play 4 games', 'event' => 'game', 'goal' => 4, 'points' => 60],
            ['id' => 'arena-daily-win-1', 'label' => 'Win a game', 'event' => 'beat', 'goal' => 1, 'points' => 40],
            ['id' => 'arena-daily-win-3', 'label' => 'Win 3 games', 'event' => 'beat', 'goal' => 3, 'points' => 80],
        ],
        'weekly' => [
            ['id' => 'arena-weekly-play-12', 'label' => 'Play 12 games', 'event' => 'game', 'goal' => 12, 'points' => 200],
            ['id' => 'arena-weekly-win-8', 'label' => 'Win 8 games', 'event' => 'beat', 'goal' => 8, 'points' => 300],
            ['id' => 'arena-weekly-pack-7', 'label' => 'Open 7 packs', 'event' => 'pack', 'goal' => 7, 'points' => 150],
        ],
    ],
];
