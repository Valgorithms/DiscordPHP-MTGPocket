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
 * Reads what objects have in common with another: a color or a card, creature
 * or land type.
 *
 * `that shares a color with it` is the term `alike_hues_is_#…` in any
 * description. Its count says whose colors they are, in the words
 * {@see NameText::whose()} has for names: `that hues`, `target hues`,
 * `hues board you {creature}`. See {@see Selector::likeness()} for the answer.
 *
 * @since 0.8.0
 */
final class AlikeText
{
    /** What can be shared, and its word in a term. */
    public const array SHARED = ['card type' => 'types', 'permanent type' => 'types', 'creature type' => 'kins', 'color' => 'hues', 'land type' => 'lands'];

    /** The words for it, as a pattern. */
    public const string WHAT = '(?:card|permanent|creature|land) type|color';

    /**
     * What a text that follows the name of some objects says they share.
     *
     * @param string $text Such as ` that doesn't share a creature type with a creature you control`.
     *
     * @return array{0: string[], 1: int, 2: bool}|null As for {@see ObjectText::limit()}.
     */
    public static function limit(string $text): ?array
    {
        // `each other creature with the same controller`, about the target before it; see NameText::withoutTwins().
        if (preg_match('/^ with the same controller as THE OTHER TARGET\b/', $text, $m)) {
            return [[Selector::counted('seat_is', 'target seat'), 'not:'.Selector::counted('id_is', 'target id')], strlen($m[0]), false];
        }
        if (! preg_match("/^ that (?<not>(?:doesn't|don't) )?shares? (?:(?<no>no )|an? |at least one )(?<what>".self::WHAT.')s?(?<worth> or mana value)? with (?<whose>.+)/', $text, $m)) {
            return null;
        }
        // `THAT`: what the trigger is about; see AmountText.
        $said = (string) preg_replace("/^(?:THE OTHER )?THAT(?!')/", 'that card', $m['whose']);
        if (($whose = NameText::whose($said)) === null) {
            return null;
        }
        $length = $whose[1];
        // `with a creature you control or a creature card in your graveyard`
        if (preg_match('/^ or (?=an? )/', substr($said, $length), $or) && ($also = NameText::whose(substr($said, $length + strlen($or[0])))) !== null) {
            $whose[0] = [implode('|', [...$whose[0], ...$also[0]])];
            $length += strlen($or[0]) + $also[1];
        }
        $what = self::SHARED[$m['what']];
        $terms = str_replace(['called_is', ',named', 'names,'], ["alike_{$what}_is", ",{$what}", "{$what},"], $whose[0]);
        if (($m['not'] ?? '') !== '' xor ($m['no'] ?? '') !== '') {
            $terms[0] = "not:{$terms[0]}";
        }

        // Thought Prison: `that shares a color or mana value with the exiled card`
        if (($m['worth'] ?? '') !== '') {
            if (count($terms) !== 1 || str_starts_with($terms[0], 'not:') || ! str_contains($whose[0][0], '_#names,exile,')) {
                return null;
            }
            // With nothing exiled, there is no mana value either.
            $exiled = explode('_#names,', $whose[0][0])[1];
            $terms[0] .= "|mv_is_#total,mv,{$exiled},when,counts,1,{$exiled},else,999";
        }
        if (str_starts_with($m['whose'], 'THE OTHER THAT')) {
            $terms[] = 'not:'.Selector::counted('id_is', 'event id');
        }

        return [$terms, strlen($m[0]) - strlen($said) + $length, false];
    }
}
