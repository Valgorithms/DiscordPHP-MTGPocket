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

use MTGPocket\Cards\CardPool;
use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Mana\ManaCost;

/**
 * What a deck builder has to know about a card: what it costs, what it is
 * for, how good it is by itself and how to say so in a few plain words.
 *
 * All of it is worked out from the card's own data, so nothing said about a
 * card to a player is made up.
 */
final class CardTraits
{
    /** Subjects a deck can be about besides a creature type: id => [what it is called, what its cards say or have]. */
    public const array SUBJECTS = [
        'flying' => ['flying', '/\bflying\b/i'],
        'tokens' => ['many small creatures', '/(?<!would )\bcreates? (?!twice that many|.*(?:Treasure|Food|Clue|Map|Blood) token).*\btokens?\b/i'],
        'counters' => ['+1/+1 counters', '/\+1\/\+1 counter/i'],
        'lifegain' => ['gaining life', '/\blifelink\b|\bgains? (?:\d+|X|that much|twice that much) life\b|whenever you gain life/i'],
        'graveyard' => ['the graveyard', '/\bgraveyard\b|\bflashback\b|\bmill\b/i'],
        'removal' => ['getting rid of creatures', null],
        'burn' => ['direct damage', '/\bdeals? (?:\d+|X) damage to (?:any target|target (?:player|opponent|creature or planeswalker|creature or player)|each opponent)/i'],
        'card draw' => ['drawing cards', '/\bdraws? (?:a|two|three|four|X|that many|\d+) cards?\b/i'],
        'sacrifice' => ['sacrificing', '/\bsacrifices? (?:a|an|another|two|this)\b/i'],
        'spells' => ['instants and sorceries', '/\binstant (?:or|and|and\/or) sorcery\b|\bnoncreature spell\b|\bprowess\b/i'],
        'artifacts' => ['artifacts', '/\bartifacts?\b/i'],
        'enchantments' => ['enchantments', '/\benchantments?\b|\beerie\b|\bconstellation\b/i'],
        'equipment' => ['equipment', '/\bequip(?:ped|ment)?\b/i'],
        'big creatures' => ['big creatures', null],
        'small creatures' => ['small, cheap creatures', null],
        'discard' => ['making the opponent discard', '/\b(?:opponent|player)s? discards?\b/i'],
        'deathtouch' => ['deathtouch', '/\bdeathtouch\b/i'],
        'haste' => ['haste', '/\bhaste\b/i'],
        'trample' => ['trample', '/\btrample\b/i'],
    ];

    /** What a keyword is worth on a creature. */
    private const array KEYWORDS = [
        'flying' => 1.1, 'double strike' => 1.2, 'deathtouch' => 0.8, 'hexproof' => 0.6, 'lifelink' => 0.6, 'first strike' => 0.5,
        'menace' => 0.5, 'indestructible' => 1.0, 'ward' => 0.4, 'trample' => 0.3, 'haste' => 0.4, 'vigilance' => 0.25, 'reach' => 0.25,
        'flash' => 0.25, 'prowess' => 0.4, 'defender' => -1.4,
    ];

    /** The keywords a description names, most telling first. */
    private const array SAID = ['flying', 'double strike', 'deathtouch', 'lifelink', 'first strike', 'menace', 'trample', 'haste', 'vigilance', 'reach', 'indestructible', 'hexproof', 'defender'];

    public readonly string $name;
    public readonly string $text;

    /** @var list<string> */
    public readonly array $types;

    /** @var list<string> */
    public readonly array $subtypes;

    /** @var list<string> Lowercase. */
    public readonly array $keywords;

    public readonly float $manaValue;
    public readonly ?int $power;
    public readonly ?int $toughness;
    public readonly ManaCost $cost;

    /** How it gets rid of a creature, in plain words; null when it doesn't. */
    public readonly ?string $removes;

    /** How good it is in most decks: about 3 is a plain, fair card. */
    public readonly float $worth;

    /** @var array<string, CardTraits> */
    private static array $kept = [];

    public static function of(array $card): self
    {
        $key = (string) ($card['uuid'] ?? $card['name']);
        if (count(self::$kept) > 3000) {
            self::$kept = [];
        }

        return self::$kept[$key] ??= new self($card);
    }

    public function __construct(public readonly array $card)
    {
        [, $types, $subtypes] = array_values(CardDefinition::splitTypeLine((string) ($card['type'] ?? '')));
        $this->name = (string) $card['name'];
        // Words in brackets only explain a keyword, and would count as something the card does.
        $this->text = trim((string) preg_replace('/\s*\([^()]*\)/', '', (string) ($card['text'] ?? '')));
        $this->types = array_values($types);
        $this->subtypes = array_values($subtypes);
        $this->cost = ManaCost::parse($card['manaCost'] ?? null);
        $this->manaValue = (float) ($card['manaValue'] ?? $this->cost->manaValue());
        $this->power = is_numeric($card['power'] ?? null) ? (int) $card['power'] : null;
        $this->toughness = is_numeric($card['toughness'] ?? null) ? (int) $card['toughness'] : null;
        $this->keywords = array_map(mb_strtolower(...), (array) ($card['keywords'] ?? self::keywordsIn($this->text)));
        $this->removes = $this->removal();
        $this->worth = $this->worked();
    }

    public function is(string $type): bool
    {
        return in_array($type, $this->types, true);
    }

    public function isLand(): bool
    {
        return $this->is('Land');
    }

    public function isCreature(): bool
    {
        return $this->is('Creature') && ! $this->isLand();
    }

    public function isLegendary(): bool
    {
        return str_contains((string) ($this->card['type'] ?? ''), 'Legendary');
    }

    /**
     * Whether a deck that makes only these colors can cast it.
     *
     * @param list<string> $colors
     */
    public function castableWith(array $colors): bool
    {
        foreach ($this->pips() as $pip) {
            if (array_intersect($pip, $colors) === []) {
                return false;
            }
        }

        // A card without a cost of its own can't be cast from the hand.
        return $this->isLand() || ! empty($this->card['manaCost']);
    }

    /**
     * Its colored mana symbols, each with the colors that can pay for it.
     *
     * @return list<list<string>>
     */
    public function pips(): array
    {
        preg_match_all('/\{([^{}]+)\}/', (string) ($this->card['manaCost'] ?? ''), $symbols);
        $pips = [];
        foreach ($symbols[1] as $symbol) {
            $parts = explode('/', $symbol);
            $colors = array_values(array_intersect($parts, ['W', 'U', 'B', 'R', 'G']));
            // {2/W} can be paid without the color, and {W/P} with life.
            if ($colors !== [] && ! in_array('P', $parts, true) && array_filter($parts, is_numeric(...)) === []) {
                $pips[] = $colors;
            }
        }

        return $pips;
    }

    /**
     * The colors of mana a land makes.
     *
     * @return list<string>
     */
    public function makes(): array
    {
        if (! $this->isLand()) {
            return [];
        }
        $made = [];
        foreach (['Plains' => 'W', 'Island' => 'U', 'Swamp' => 'B', 'Mountain' => 'R', 'Forest' => 'G'] as $type => $color) {
            if (in_array($type, $this->subtypes, true)) {
                $made[] = $color;
            }
        }
        if (preg_match_all('/\{T\}: Add ([^.\n]+)/', $this->text, $adds)) {
            foreach ($adds[1] as $add) {
                preg_match_all('/\{([WUBRG])\}/', $add, $colors);
                array_push($made, ...$colors[1]);
            }
        }

        return array_values(array_unique($made));
    }

    /** Whether it belongs in a deck about this: a creature type, or one of {@see SUBJECTS}. */
    public function fits(string $subject): bool
    {
        return match ($subject) {
            'removal' => $this->removes !== null,
            'big creatures' => $this->isCreature() && $this->power >= 4 && $this->manaValue >= 4,
            'small creatures' => $this->isCreature() && $this->manaValue <= 2 && ! in_array('defender', $this->keywords, true),
            'flying' => $this->isCreature() && in_array('flying', $this->keywords, true),
            'artifacts' => $this->is('Artifact') || preg_match(self::SUBJECTS['artifacts'][1], $this->text) === 1,
            'enchantments' => $this->is('Enchantment') || preg_match(self::SUBJECTS['enchantments'][1], $this->text) === 1,
            'equipment' => in_array('Equipment', $this->subtypes, true) || preg_match(self::SUBJECTS['equipment'][1], $this->text) === 1,
            'spells' => $this->is('Instant') || $this->is('Sorcery') || preg_match(self::SUBJECTS['spells'][1], $this->text) === 1,
            default => isset(self::SUBJECTS[$subject])
                ? preg_match(self::SUBJECTS[$subject][1], $this->text) === 1
                : in_array($subject, $this->subtypes, true) || preg_match('/\b'.preg_quote($subject, '/').'s?\b/', $this->text) === 1 && ! str_contains($this->name, $subject),
        };
    }

    /** What it is and does in a few words: `a 4/4 with flying and vigilance`, `deals 2 damage to any target`. */
    public function saying(): string
    {
        if ($this->isCreature()) {
            $size = $this->power === null || $this->toughness === null ? 'a creature' : ($this->power === 8 || $this->power === 11 || $this->power === 18 ? 'an ' : 'a ')."{$this->power}/{$this->toughness}";
            $has = array_slice(array_values(array_intersect(self::SAID, $this->keywords)), 0, 3);
            $does = $this->removes ?? match (true) {
                $this->fits('tokens') => 'brings more creatures',
                $this->fits('card draw') => 'draws cards',
                default => null,
            };

            return $size.($has === [] ? '' : ' with '.self::list($has)).($does === null ? '' : " that {$does}");
        }

        return $this->removes ?? match (true) {
            $this->is('Planeswalker') => 'a planeswalker, useful every turn',
            $this->fits('tokens') => 'makes creatures',
            $this->fits('card draw') => 'draws cards',
            in_array('Equipment', $this->subtypes, true) => 'makes the creature that carries it better',
            preg_match('/\bcounter target\b/i', $this->text) === 1 => 'stops a spell',
            preg_match('/creatures? .*gets? \+\d/i', $this->text) === 1 => 'makes your creatures stronger',
            preg_match('/creatures? .*gets? -\d/i', $this->text) === 1 => 'weakens creatures',
            preg_match('/return target .*to (?:its|their) owner/i', $this->text) === 1 => "sends something back to its owner's hand",
            $this->fits('lifegain') => 'gains life',
            default => 'costs '.(int) $this->manaValue,
        };
    }

    /**
     * Words in a row: `a`, `a and b`, `a, b and c`.
     *
     * @param list<string> $words
     */
    public static function list(array $words): string
    {
        $last = array_pop($words);

        return $words === [] ? (string) $last : implode(', ', $words)." and {$last}";
    }

    /** @return list<string> */
    private static function keywordsIn(string $text): array
    {
        $found = [];
        foreach (explode("\n", $text) as $line) {
            foreach (preg_split('/[,;] ?/', mb_strtolower($line)) as $word) {
                if (isset(self::KEYWORDS[$word = rtrim($word, '.')])) {
                    $found[] = $word;
                }
            }
        }

        return $found;
    }

    private function removal(): ?string
    {
        $text = $this->text;
        $target = 'target (?:[a-z-]+ )?(?:creature|permanent|nonland permanent)';

        return match (true) {
            preg_match("/(?<!don't )\bdestroy (?:up to one )?{$target}(?! card)/i", $text) === 1 => 'destroys a creature',
            preg_match("/\bdestroy all (?:other )?creatures/i", $text) === 1 => 'destroys all creatures',
            // Exiling something of one's own to bring it back is no removal.
            preg_match("/\bexile (?:up to one )?(?:other )?{$target}(?! (?:card|you (?:control|own)))/i", $text) === 1 && ! preg_match('/exile .*then return/i', $text) => 'exiles a creature',
            preg_match('/\bdeals? (\d+|X) damage to (any target|target (?:[a-z]+ )?(?:creature|attacking|blocking)[a-z ]*|up to one target creature)/i', $text, $m) === 1 && ($m[1] === 'X' || (int) $m[1] >= 2) => "deals {$m[1]} damage to ".(str_starts_with($m[2], 'any') ? 'any target' : 'a creature'),
            preg_match('/target creature[^.\n]* gets? -(\d+|X)\/-(?:[2-9]|\d\d|X)/i', $text) === 1 => 'shrinks a creature enough to kill it',
            preg_match('/\bfights? (?:up to one )?(?:another )?target creature/i', $text) === 1 => 'has your creature fight another',
            preg_match('/deals damage equal to its power to (?:up to one )?(?:another )?target creature/i', $text) === 1 => 'has your creature hit another',
            in_array('Aura', $this->subtypes, true) && preg_match("/enchanted creature can't attack|doesn't untap|loses all abilities/i", $text) === 1 => 'stops a creature',
            preg_match('/\beach opponent sacrifices a|target (?:player|opponent) sacrifices a creature/i', $text) === 1 => 'makes the opponent sacrifice a creature',
            default => null,
        };
    }

    private function worked(): float
    {
        if ($this->isLand()) {
            return 0.0;
        }
        $text = $this->text;
        $worth = array_search((string) ($this->card['rarity'] ?? 'common'), CardPool::RARITIES, true) * 0.25;
        if ($this->isCreature()) {
            // A plain creature has about twice its cost in power and toughness together, and one more. Power wins more games.
            $size = ($this->power ?? 2) * 1.5 + ($this->toughness ?? 2) * 0.5;
            $worth += 3.0 + max(-2.0, min(1.8, ($size - (2 * $this->manaValue + 1)) * 0.4));
            foreach (array_unique($this->keywords) as $keyword) {
                $worth += (self::KEYWORDS[$keyword] ?? 0.0) * ($keyword === 'flying' || $keyword === 'lifelink' ? min(1.4, 0.6 + 0.2 * ($this->power ?? 1)) : 1);
            }
            $worth += $this->removes === null ? 0.0 : 1.4;
        } else {
            $worth += match (true) {
                $this->is('Planeswalker') => 4.8,
                $this->removes !== null => 4.3 - max(0.0, $this->manaValue - 3) * 0.25,
                in_array('Equipment', $this->subtypes, true) => 2.5,
                in_array('Aura', $this->subtypes, true) => 1.9,
                preg_match('/\bcounter target spell\b/i', $text) === 1 => 1.9,
                default => 2.1,
            };
        }
        $worth += $this->fits('card draw') ? 0.7 : 0.0;
        $worth += $this->fits('tokens') ? 0.8 : 0.0;
        $worth += preg_match('/(?:other )?creatures you control (?:get|have) \+\d/i', $text) === 1 ? 1.0 : 0.0;

        // What the game can't play all of is a disappointment, however good it reads.
        return $worth - (CardDefinition::of($this->card)->unsupported === [] ? 0.0 : 1.5);
    }
}
