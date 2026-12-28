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

namespace MTGPocket\Cards;

/**
 * Which printing shows the picture of a token. Card pools do not hold tokens,
 * so their pictures are listed by what a token is: its name, colors, power
 * and toughness, and text. A token with no such printing has no picture; one
 * that says something else would be wrong.
 *
 * `php bin/token-pictures.php` writes the list.
 */
final class TokenPictures
{
    public const string FILE = __DIR__.'/../../../resources/token-pictures.json';

    /** @var array<string, string>|null What a token is => its scryfallId. */
    private static ?array $ids = null;

    /**
     * The scryfallId of a printing of this token.
     *
     * @param array<string, mixed> $card Card data as {@see \MTGPocket\Game\Tokens} makes it.
     */
    public static function idFor(array $card): ?string
    {
        self::$ids ??= json_decode((string) file_get_contents(self::FILE), true, flags: JSON_THROW_ON_ERROR);
        [$name, $colors, $text] = [(string) ($card['name'] ?? ''), (array) ($card['colors'] ?? []), (string) ($card['text'] ?? '')];
        if (! isset($card['power'], $card['toughness'])) {
            return self::$ids[self::key($name, $colors, null, $text)] ?? null;
        }

        // A token whose size is counted is printed with stars.
        return self::$ids[self::key($name, $colors, "{$card['power']}/{$card['toughness']}", $text)] ?? self::$ids[self::key($name, $colors, '*/*', $text)] ?? null;
    }

    /**
     * What a token is, in one line: `goblin|R|1/1|haste`.
     *
     * @param string      $name
     * @param string[]    $colors
     * @param string|null $size   `1/1`; null for no creature.
     * @param string      $text   Rules text, in the words of the engine or of a printed card.
     */
    public static function key(string $name, array $colors, ?string $size, string $text): string
    {
        $name = strtolower(preg_replace('/ Token$/', '', $name));
        sort($colors);
        $text = strtolower(preg_replace('/\s*\([^)]*\)/', '', $text));
        $text = preg_replace('/\bthis (?:creature|token|artifact|aura|enchantment|equipment|land|vehicle)\b|\bcardname\b/', '~', $text);
        // Keywords count in any order, on one line or on several.
        $words = preg_match('/[.:{]/', $text) ? [preg_replace('/\s+/', ' ', trim($text))] : array_filter(array_map('trim', preg_split('/[,\n]/', $text)));
        sort($words);

        return implode('|', [$name, implode('', $colors), (string) $size, implode(', ', $words)]);
    }
}
