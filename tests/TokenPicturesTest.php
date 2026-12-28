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

namespace MTGPocket\Tests;

use MTGPocket\Arena\FirstSet;
use MTGPocket\Cards\TokenPictures;
use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\TextParser;
use MTGPocket\Game\Tokens;
use PHPUnit\Framework\TestCase;

final class TokenPicturesTest extends TestCase
{
    /** Every token a card of the first set makes, by what it is. */
    private static function tokensOfTheFirstSet(): array
    {
        $tokens = [];
        $look = static function (array $value) use (&$look, &$tokens): void {
            foreach ($value as $key => $inner) {
                if ($key === 'token' && is_array($inner) && isset($inner['name'])) {
                    $tokens[json_encode($inner)] = $inner;
                }
                is_array($inner) && $look($inner);
            }
        };
        foreach (json_decode(file_get_contents(FirstSet::FILE), true)['cards'] as $card) {
            $look(json_decode(json_encode(CardDefinition::of($card)), true));
        }

        return array_values($tokens);
    }

    public function testEveryTokenOfTheFirstSetHasAPicture(): void
    {
        $tokens = self::tokensOfTheFirstSet();
        self::assertGreaterThan(20, count($tokens));
        foreach ($tokens as $token) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', (string) TokenPictures::idFor($token), json_encode($token));
        }
    }

    public function testAPictureShowsWhatTheTokenIs(): void
    {
        $goblin = TokenPictures::idFor(Tokens::creature(['Goblin'], ['R'], '1', '1'));
        self::assertNotNull($goblin);
        self::assertNotSame($goblin, TokenPictures::idFor(Tokens::creature(['Goblin'], ['R'], '1', '1', null, 'Haste')));
        self::assertNotNull(TokenPictures::idFor(TextParser::artifactToken('Treasure')));
        // No Goblin like that was ever printed, and another one's picture would say something wrong.
        self::assertNull(TokenPictures::idFor(Tokens::creature(['Goblin'], ['U'], '9', '9', null, 'Flying')));
    }

    public function testATokenWhoseSizeIsCountedIsPrintedWithStars(): void
    {
        self::assertSame(TokenPictures::idFor(Tokens::creature(['Ooze'], ['G'], '*', '*')), TokenPictures::idFor(Tokens::creature(['Ooze'], ['G'], '7', '7')));
        self::assertNotNull(TokenPictures::idFor(Tokens::creature(['Ooze'], ['G'], '7', '7')));
    }

    public function testKeywordsCountInAnyOrder(): void
    {
        self::assertSame(TokenPictures::key('Angel', ['W'], '4/4', "Flying\nVigilance (Attacking doesn't cause this creature to tap.)"), TokenPictures::key('Angel Token', ['W'], '4/4', 'vigilance, flying'));
        self::assertSame('rat|B|1/1|~ can\'t block.', TokenPictures::key('Rat', ['B'], '1/1', 'This token can\'t block.'));
    }
}
