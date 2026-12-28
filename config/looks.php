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
 * Card backs and pictures for basic lands that players of the standalone game
 * unlock and choose, see {@see \MTGPocket\Arena\Looks}. They change how cards
 * look and nothing else. `config/arena.php` reads this file.
 *
 * `unlock` is one of these, or empty for what everyone has:
 *
 *   'chapter' => name          every solo battle of that chapter won
 *   'pack', 'solo', 'table'    packs opened, solo battles won, games played to
 *                              the end with another player
 *   'wins'                     games won, solo battles and with other players
 *   'kinds'                    different cards owned; with 'color' (W, U, B, R
 *                              or G) only those of that color
 *   'points'                   what it costs
 *
 * Whoever has unlocked something keeps it, also when it becomes harder to get.
 * An id is saved with the players who have it: give a new thing a new id, and
 * never take an id away.
 */

return [
    // Backs that real Magic cards were printed with, by their Scryfall id, as in
    // https://backs.scryfall.io/normal/0/a/0aeebaf5-8c7d-4636-9e82-8c27447861f7.jpg.
    // `card_back_id` of a printing in Scryfall's data names its back. Leave out
    // backs with stripes or checks: a table shows many of them at once.
    'backs' => [
        'classic' => ['name' => 'Classic', 'unlock' => [], 'picture' => '0aeebaf5-8c7d-4636-9e82-8c27447861f7'],
        // The first Pro Tour, 1996.
        'newyork' => ['name' => 'New York 1996', 'unlock' => ['chapter' => 'First Steps'], 'picture' => '774519d7-8b63-46cd-98fc-7944b50d762c'],
        // Schemes, 2010.
        'archenemy' => ['name' => 'Archenemy', 'unlock' => ['chapter' => 'The Five Rivals'], 'picture' => '1b2396d4-9048-439d-96bd-354288518841'],
        // Challenge deck, 2014.
        'god' => ['name' => 'Defeat a God', 'unlock' => ['chapter' => 'Masters of the Arena'], 'picture' => '7d55a5bf-a837-4a75-9cc0-438bf320111f'],
        // Planes, 2009.
        'planechase' => ['name' => 'Planechase', 'unlock' => ['kinds' => 30, 'color' => 'W'], 'picture' => '7840c131-f96b-4700-9347-2215c43156e6'],
        // 2022, with a Black Lotus.
        'anniversary' => ['name' => '30th Anniversary', 'unlock' => ['kinds' => 30, 'color' => 'U'], 'picture' => '049a6229-ace9-4363-816a-60cb8773e95d'],
        // Prize cards, 2018.
        'vintage' => ['name' => 'Vintage Championship', 'unlock' => ['kinds' => 30, 'color' => 'B'], 'picture' => '27d979ed-12f7-460d-a4fb-a8ae11ca7050'],
        // Challenge deck, 2014.
        'horde' => ['name' => 'Battle the Horde', 'unlock' => ['kinds' => 30, 'color' => 'R'], 'picture' => '87d06f2c-46ff-4cad-9ee2-1a51b26f50cd'],
        // Challenge deck, 2013.
        'hydra' => ['name' => 'Face the Hydra', 'unlock' => ['kinds' => 30, 'color' => 'G'], 'picture' => 'f833d8b0-cc49-43db-a532-063453499528'],
        // 1993, with a gold border.
        'collectors' => ['name' => 'Collectors\' Edition', 'unlock' => ['kinds' => 150], 'picture' => '98784b63-d263-4abc-aabb-a092e6ecc788'],
        // World Championship decks, 1997.
        'seattle' => ['name' => 'Seattle 1997', 'unlock' => ['table' => 10], 'picture' => 'ae9f9ff4-cc75-4c6b-a029-cb9cc92a8502'],
        // World Championship decks, 2003.
        'berlin' => ['name' => 'Berlin 2003', 'unlock' => ['points' => 400], 'picture' => '0645a083-9e19-43db-9e76-4a424d53895d'],
        // Awards of the publisher, 2017.
        'realm' => ['name' => 'Heroes of the Realm', 'unlock' => ['points' => 800], 'picture' => '2d53e50e-77d5-4353-9dde-0b1832d850f6'],
    ],

    // Five Scryfall printings each. The first are those of BasicLands::PICTURES.
    'lands' => [
        'foundations' => ['name' => 'Foundations', 'unlock' => [], 'pictures' => []],
        // Unhinged, painted by John Avon.
        'country' => ['name' => 'Quiet Country', 'unlock' => ['chapter' => 'First Steps'], 'pictures' => [
            'Plains' => '1d7dba1c-a702-43c0-8fca-e47bbad4a00f',
            'Island' => '0c4eaecf-dd4c-45ab-9b50-2abe987d35d4',
            'Swamp' => '8365ab45-6d78-47ad-a6ed-282069b0fabc',
            'Mountain' => '42232ea6-e31d-46a6-9f94-b2ad2416d79b',
            'Forest' => '19e71532-3f79-4fec-974f-b0e85c7fe701',
        ]],
        // Unstable, painted by John Avon.
        'golden' => ['name' => 'Golden Evening', 'unlock' => ['chapter' => 'The Five Rivals'], 'pictures' => [
            'Plains' => '7a2c8b8e-2e28-4f10-b04f-9b313c60c0bb',
            'Island' => '105b2118-b22c-4ef5-bac7-836db4b8b9ee',
            'Swamp' => 'f108b0fb-420a-422d-ae85-9a99c0f73169',
            'Mountain' => '44c1a862-00fc-4e79-a83a-289fef81503a',
            'Forest' => 'f8772631-d4a1-440d-ac89-ac6659bdc073',
        ]],
        // Theros Beyond Death, painted by Sam Burley.
        'stars' => ['name' => 'Written in the Stars', 'unlock' => ['chapter' => 'Masters of the Arena'], 'pictures' => [
            'Plains' => 'a9891b7b-fc52-470c-9f74-292ae665f378',
            'Island' => 'acf7b664-3e75-4018-81f6-2a14ab59f258',
            'Swamp' => '02cb5cfd-018e-4c5e-bef1-166262aa5f1d',
            'Mountain' => '53fb7b99-9e47-46a6-9c8a-88e28b5197f1',
            'Forest' => '32af9f41-89e2-4e7a-9fec-fffe79cae077',
        ]],
        // Bloomburrow, painted by five artists.
        'spring' => ['name' => 'Spring in the Valley', 'unlock' => ['pack' => 5], 'pictures' => [
            'Plains' => '3663ff0c-d02f-49ac-bb88-6f0dbd684337',
            'Island' => '106a5332-0104-4ec9-9e1f-806381ae4cad',
            'Swamp' => 'faa54bef-c90e-4e9b-b94b-942ea829e0d2',
            'Mountain' => 'c1bba8fb-d763-4efa-8db1-e5e81994b5f9',
            'Forest' => 'f791876a-f3fb-45b8-90a9-af846d8b8f74',
        ]],
        // Bloomburrow.
        'summer' => ['name' => 'Summer in the Valley', 'unlock' => ['pack' => 15], 'pictures' => [
            'Plains' => 'ab53b300-38b2-436c-834c-b0162dd3b757',
            'Island' => 'f7b92adb-a384-4e03-8ba7-1e41b9fb2516',
            'Swamp' => 'dcdbc78a-7854-4a66-911f-a40b33e25f39',
            'Mountain' => '02244055-cbeb-4074-9482-42ec20721312',
            'Forest' => '3a7a2a54-47e1-4694-b4f6-b7d659bb2b1f',
        ]],
        // Bloomburrow.
        'autumn' => ['name' => 'Autumn in the Valley', 'unlock' => ['pack' => 30], 'pictures' => [
            'Plains' => '4f04188d-9a76-495d-b3a7-ee44810cf671',
            'Island' => '408eb23f-13fa-4f98-b316-18e3057f9136',
            'Swamp' => '0223cf7f-4c6e-487f-babb-a740a15e1f0c',
            'Mountain' => '0b384d24-8771-4860-8fc1-1b74217f1c4c',
            'Forest' => '0000419b-0bba-4488-8f7a-6194544ce91e',
        ]],
        // Bloomburrow.
        'winter' => ['name' => 'Winter in the Valley', 'unlock' => ['pack' => 50], 'pictures' => [
            'Plains' => '11a94c04-b6d3-4118-b252-5146eedae4e8',
            'Island' => '2a9db98e-9f1d-4139-95c5-49f9d17a2107',
            'Swamp' => '4650ebaf-8e9f-431c-998d-e0f426b24d41',
            'Mountain' => '8a38bea4-2d1b-442b-aad5-ab1a0ae67aac',
            'Forest' => '208014f4-eed8-4856-a9d9-dbac10c4aa6a',
        ]],
        // Judge Gift Cards 2023, painted by Jorge Jacinto.
        'owls' => ['name' => 'Where the Owls Fly', 'unlock' => ['solo' => 10], 'pictures' => [
            'Plains' => 'f087c400-0ba2-4635-a928-dfbb01f550f8',
            'Island' => '0d0d544b-82b2-4b51-8410-4c5cb126d3f3',
            'Swamp' => '540ff80a-71a3-4a06-ac0f-0408f4acec13',
            'Mountain' => '6d5d112e-7018-48a1-95b8-fba6fc6b4e3b',
            'Forest' => 'c044cd23-60bc-4b05-a8e1-cc0d69c9fa33',
        ]],
        // Secrets of Strixhaven, painted by Joshua Raphael.
        'mages' => ['name' => 'Mages at Work', 'unlock' => ['table' => 5], 'pictures' => [
            'Plains' => 'a845de50-4af0-4f4a-9c2a-db587973571c',
            'Island' => '937250fe-bcad-4ff8-9406-286a69db7e0a',
            'Swamp' => '1797d5c7-d3fa-4184-85ae-46db14ddf523',
            'Mountain' => '6af1f1db-eb91-4297-83f6-9318b87fd220',
            'Forest' => '46196e8f-9339-4f00-b9cf-cab8f9abc80e',
        ]],
        // Edge of Eternities, painted by Adam Paquette.
        'starships' => ['name' => 'Starships', 'unlock' => ['wins' => 40], 'pictures' => [
            'Plains' => '089ae01b-e042-4255-b0ee-17d8f416a8d9',
            'Island' => '76313c69-8ec7-49e3-a34e-ade26097284c',
            'Swamp' => '3e724e54-a622-4c77-8183-5a397a7c14a9',
            'Mountain' => '3204f401-1bcb-4d97-b15d-113a5d3c3e9f',
            'Forest' => '8335b9f1-e726-423b-8ba7-6151448ab3fd',
        ]],
        // Unfinity, painted by Adam Paquette.
        'worlds' => ['name' => 'Strange Worlds', 'unlock' => ['points' => 600], 'pictures' => [
            'Plains' => 'c453d1ea-9a42-4ccb-9391-eec122025647',
            'Island' => '1d018af9-dd14-46fa-8fd5-226defc9698f',
            'Swamp' => '46a6375e-9477-4871-8a15-02439f3f6f34',
            'Mountain' => '3d6da8eb-31b0-48c1-9ad9-552827967f91',
            'Forest' => '5dda1113-352c-471a-a7e0-a9a3cb3f19c5',
        ]],
        // Zendikar, painted by John Avon.
        'floating' => ['name' => 'Floating Stones', 'unlock' => ['points' => 900], 'pictures' => [
            'Plains' => 'bc4f4b6d-ff35-4b1f-974b-f39569e6b3c7',
            'Island' => 'efd86f2a-bd28-4731-838d-78e67be8b49e',
            'Swamp' => '7cd6becc-f06a-4fd3-8305-70604b92a187',
            'Mountain' => '232ee129-0db1-4a03-9eda-4692a8495b53',
            'Forest' => 'f0ca4b9f-4ee6-4ad8-a95f-326ada9de3cd',
        ]],
        // Reality Fracture, painted by five artists.
        'castles' => ['name' => 'Castles in the Clouds', 'unlock' => ['points' => 1200], 'pictures' => [
            'Plains' => '796b72af-5078-427d-b566-9bccad17090f',
            'Island' => 'bc4cd881-9c34-4cf9-8afe-050e803f34a6',
            'Swamp' => 'e8418418-10bb-48e1-83ed-0081390384b4',
            'Mountain' => 'ec2ceca8-2d90-4d8f-ac47-cd8134e8d859',
            'Forest' => '790dcf48-ab51-4b10-9933-6b7e3baf0f52',
        ]],
    ],
];
