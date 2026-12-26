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

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Selector;
use MTGPocket\Game\TextParser;

/**
 * @covers \MTGPocket\Game\Selector
 * @covers \MTGPocket\Game\ObjectSelection
 */
final class SelectorTest extends GameTestCase
{
    /** @dataProvider cardFilters */
    public function testFiltersReadTheCard(string $filter, bool $elf, bool $relic): void
    {
        $fits = fn (array $card) => Selector::fits(Selector::cards($filter), fn (string $term) => Selector::cardTerm(new CardDefinition($card + ['name' => 'Card', 'uuid' => 'u', 'text' => '', 'rarity' => 'common']), $term));
        $this->assertSame($elf, $fits(['type' => 'Creature — Elf', 'types' => ['Creature'], 'subtypes' => ['Elf'], 'colors' => ['G'], 'manaCost' => '{2}{G}', 'power' => '3', 'toughness' => '2']));
        $this->assertSame($relic, $fits(['type' => 'Legendary Artifact', 'types' => ['Artifact'], 'supertypes' => ['Legendary'], 'subtypes' => [], 'colors' => [], 'manaCost' => '{5}']));
    }

    public static function cardFilters(): array
    {
        return [
            'one type' => ['creature', true, false],
            'negated' => ['nonland', true, true],
            'or' => ['creature|artifact', true, true],
            'or binds tighter than and' => ['creature|artifact&mv_ge_4', false, true],
            'not covers the whole or' => ['not:creature|land', false, true],
            'subtype' => ['sub:Elf', true, false],
            'printed power' => ['pow_le_3', true, false],
            'negated color' => ['not:green', false, true],
            'negated supertype' => ['not:legendary', true, false],
            'unknown words select nothing' => ['wingdings', false, false],
        ];
    }

    public function testAnyComposedSelectorIsAKindOfTarget(): void
    {
        $this->newGame(true);
        $mine = $this->battlefield(0, 'Grizzly Bears');
        $theirs = $this->battlefield(1, 'Grizzly Bears');
        $this->assertFalse($this->game->isLegalTarget('creature&opp&tapped', "o:{$theirs}", 0));
        $this->game->objects[$theirs]->tapped = $this->game->objects[$mine]->tapped = true;
        $this->assertTrue($this->game->isLegalTarget('creature&opp&tapped', "o:{$theirs}", 0));
        $this->assertFalse($this->game->isLegalTarget('creature&opp&tapped', "o:{$mine}", 0), 'Not an opponent\'s.');
        $this->assertTrue($this->game->isLegalTarget('creature&pow_le_2&not:sub:Elf', "o:{$mine}", 0));
        $this->assertFalse($this->game->isLegalTarget('creature&pow_ge_3', "o:{$mine}", 0));
    }

    public function testASelectorThatNamesTheGraveyardOnlyTargetsCardsThere(): void
    {
        $this->newGame(true);
        $onField = $this->battlefield(0, 'Grizzly Bears');
        $buried = $this->battlefield(0, 'Grizzly Bears');
        $this->game->objects[$buried]->moveTo(GameObject::GRAVEYARD);
        foreach (['creature_card_yours', 'graveyard&card:creature&owned&card:mv_le_2'] as $kind) {
            $this->assertTrue($this->game->isLegalTarget($kind, "o:{$buried}", 0), $kind);
            $this->assertFalse($this->game->isLegalTarget($kind, "o:{$onField}", 0), $kind);
            $this->assertFalse($this->game->isLegalTarget($kind, "o:{$buried}", 1), $kind);
        }
    }

    /** A misspelled term would quietly make every such target illegal. */
    public function testEveryNamedKindUsesTermsThatExist(): void
    {
        $terms = [];
        $collect = function (array|string $selector) use (&$collect, &$terms): void {
            if (is_string($selector)) {
                $terms[] = $selector;

                return;
            }
            array_map($collect, $selector[0] === 'not' ? [$selector[1]] : $selector[1]);
        };
        // Players and spells are not objects a selector describes; Game::trigger() rewrites the last kind to leave out its source.
        $elsewhere = array_filter(TextParser::TARGETS, fn (string $kind) => $kind === 'creature_card_yours_other' || $kind === 'player' || $kind === 'opponent' || str_starts_with($kind, 'spell_') || str_ends_with($kind, 'spell') || str_ends_with($kind, 'spell_yours'));
        foreach ([...array_keys(Selector::KINDS), ...array_diff(TextParser::TARGETS, $elsewhere)] as $kind) {
            // `oneof{creature&did:hurt // player{…}}`: either of two kinds, of which one may be a player.
            foreach (preg_match('/^oneof\{(.+) \/\/ (.+)\}$/', $kind, $m) ? preg_grep('/^(?:player|opponent)(?:\{|$)/', array_slice($m, 1), PREG_GREP_INVERT) : [$kind] as $one) {
                $collect(Selector::kind($one));
            }
        }
        $words = 'any creature artifact enchantment land planeswalker battle instant sorcery permanent basic basic_land snow legendary token colorless you opp owned tapped attacking blocking enchanted modified flier graveyard changeling other';
        $unknown = array_filter(array_unique($terms), fn (string $term) => ! in_array(preg_replace('/^card:/', '', $term), explode(' ', $words), true)
            // An object the event is about is filled in as the ability triggers.
            && $term !== 'id_is_#that,id' && ! preg_match('/^(card:)?(sub|color|kw|id|did):\w+$/', $term) && Selector::number(preg_replace('/^card:/', '', $term)) === null);
        $this->assertSame([], array_values($unknown));
    }
}
