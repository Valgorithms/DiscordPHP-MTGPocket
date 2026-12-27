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

use MTGPocket\Cards\BasicLands;

/**
 * Builds a deck for a player out of the cards they own, or makes the one
 * they have better, and says in plain words what it did.
 *
 * The rules of the game and the counting are done here and never by the AI: a
 * deck from here only holds cards the player owns, as often as they own them,
 * and lands that pay for them.
 */
final class DeckAdvisor
{
    /** Copies of one card a deck may hold; also when the player owns several printings of it. */
    public const int COPIES = 4;

    /** How many cards of each cost a 40-card deck wants, from one mana to six and more. */
    private const array CURVES = [
        'fast' => [1 => 5, 7, 6, 4, 2, 0],
        'balanced' => [1 => 2, 6, 6, 5, 3, 1],
        'slow' => [1 => 1, 5, 5, 5, 4, 3],
    ];

    private const array LANDS = ['fast' => 16, 'balanced' => 17, 'slow' => 18];

    /** The share of the spells that should be creatures: decks with fewer lost most of their test games (tests/Decks/eval). */
    private const array CREATURES = ['fast' => 0.85, 'balanced' => 0.8, 'slow' => 0.65];

    /** The most cards an improvement swaps. */
    private const int SWAPS = 5;

    /** How much better a card has to be to be worth a swap. */
    private const float GAIN = 0.6;

    private const array COLOR_WORDS = ['W' => 'white', 'U' => 'blue', 'B' => 'black', 'R' => 'red', 'G' => 'green'];

    /** @var array<string, CardTraits> Nonland cards and special lands the player owns, by key. */
    private array $cards = [];

    /** @var array<string, int> */
    private array $owned = [];

    /**
     * @param array<string, array{count: int, card: array}> $owned What the player owns, by the key a deck holds it under.
     * @param int                                            $size  The fewest cards a deck needs.
     */
    public function __construct(array $owned, private readonly int $size = 40)
    {
        foreach ($owned as $key => $row) {
            $key = (string) $key;
            if ($row['count'] > 0 && ! BasicLands::isBasic($key)) {
                $this->cards[$key] = CardTraits::of($row['card']);
                $this->owned[$key] = $row['count'];
            }
        }
        ksort($this->cards); // The same cards always make the same deck.
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_values(array_unique(array_map(static fn (CardTraits $card): string => $card->name, $this->cards)));
    }

    /** @return list<string> Creature types the player owns, the most common first. */
    public function types(): array
    {
        $types = [];
        foreach ($this->cards as $key => $card) {
            foreach ($card->isCreature() ? $card->subtypes : [] as $type) {
                $types[$type] = ($types[$type] ?? 0) + min(self::COPIES, $this->owned[$key]);
            }
        }
        arsort($types);

        return array_map(strval(...), array_keys($types));
    }

    /**
     * A new deck.
     *
     * @return array{ok: bool, name: string, main: array<string, int>, lines: list<string>, changes: list<array{out: ?string, in: ?string, count: int, why: string}>}
     */
    public function build(DeckWish $wish): array
    {
        $style = $wish->style ?? 'balanced';
        $best = null;
        foreach ($this->colorChoices($wish) as $colors) {
            $lands = self::landCount($style, $this->size);
            $picked = $this->fill([], $this->size - $lands, $colors, $wish, $style);
            $short = $this->size - $lands - array_sum($picked);
            // A few lands more make up for a card or two; a deck of nothing but lands is no deck.
            $score = $this->total($picked, $wish, $style) - $short * 4 - [0, 0, 1.5, 16, 30, 40][count($colors)];
            if ($best === null || $score > $best[0]) {
                $best = [$score, $colors, $picked, $short];
            }
        }
        if ($best === null || $best[3] > 3) {
            $have = $best === null ? 0 : array_sum($best[2]);
            $wanted = $wish->colors === [] ? '' : ' '.self::colorWords($wish->colors);

            return ['ok' => false, 'name' => '', 'main' => [], 'changes' => [], 'lines' => [
                "You don't own enough{$wanted} cards for a deck yet: a deck of {$this->size} needs about ".($this->size - self::landCount($style, $this->size))." cards besides its lands, and {$have} of yours fit together.",
                $wish->colors === [] ? 'Open a few more packs, then ask again.' : 'Open more packs, or let me use another color as well.',
            ]];
        }
        [, $colors, $picked] = $best;
        $main = $this->withLands($picked, $colors, $this->size - array_sum($picked));

        return ['ok' => true, 'name' => $this->nameOf($colors, $wish, $style, $picked), 'main' => $main, 'changes' => [], 'lines' => $this->describe($picked, $main, $colors, $wish, $style)];
    }

    /**
     * The deck a player has, made better by a few swaps.
     *
     * @param array<string, int> $main The deck, basic lands included.
     *
     * @return array{ok: bool, name: string, main: array<string, int>, lines: list<string>, changes: list<array{out: ?string, in: ?string, count: int, why: string}>}
     */
    public function improve(array $main, DeckWish $wish): array
    {
        $before = $main;
        $size = max($this->size, array_sum($main));
        $deck = [];
        foreach ($main as $key => $count) {
            // Copies that were sold or traded away can't be played.
            if (isset($this->cards[$key]) && ! $this->cards[$key]->isLand() && ! in_array($this->cards[$key]->name, $wish->without, true)) {
                $deck[(string) $key] = min($count, $this->owned[$key]);
            }
        }
        $colors = $wish->colors !== [] ? $wish->colors : array_values(array_diff($this->colorsOf($deck), $wish->barred));
        $style = $wish->style ?? $this->styleOf($deck);
        foreach (array_keys($deck) as $key) {
            if (! $this->cards[$key]->castableWith($colors) && ! in_array($this->cards[$key]->name, $wish->with, true)) {
                unset($deck[$key]);
            }
        }
        $spells = $size - self::landCount($style, $size);
        while (array_sum($deck) > $spells) {
            $deck = self::less($deck, $this->weakest($deck, $wish, $style));
        }
        $deck = $this->fill($deck, $spells, $colors, $wish, $style);
        for ($swaps = 0; $swaps < self::SWAPS && $deck !== []; $swaps++) {
            $out = $this->weakest($deck, $wish, $style);
            $less = self::less($deck, $out);
            $in = $this->next($less, $colors, $wish, $style);
            if ($in === null || $in === $out || $this->score($in, $less, $wish, $style) - $this->score($out, $less, $wish, $style) < self::GAIN) {
                break;
            }
            $deck = self::more($less, $in);
        }
        $after = $this->withLands($deck, $colors, $size - array_sum($deck), $main);
        $changes = $this->changes($before, $after, $colors, $wish);
        $lines = [$changes === []
            ? "I found nothing in your cards that would make this deck clearly better. It is a {$this->kindOf($colors, $style)} deck with {$this->shape($deck, $after)}."
            : 'I would change '.self::cards(array_sum(array_map(static fn (array $change): int => $change['count'], $changes))).". After that it is a {$this->kindOf($colors, $style)} deck with {$this->shape($deck, $after)}."];
        array_push($lines, ...$this->answersTo($wish, $deck, $colors));

        return ['ok' => true, 'name' => '', 'main' => $after, 'changes' => $changes, 'lines' => $lines];
    }

    /**
     * The answer to a question, worked out from the cards. The AI is only asked what the question is about:
     * its own answers got rules wrong and praised cards for what they don't do.
     *
     * @param array<string, int> $main The deck they are looking at; empty for none.
     *
     * @return list<string>
     */
    public function answer(array $main, DeckWish $wish): array
    {
        $deck = array_filter($main, fn (int|string $key): bool => isset($this->cards[$key]) && ! $this->cards[$key]->isLand(), ARRAY_FILTER_USE_KEY);
        $style = $deck === [] ? 'balanced' : $this->styleOf($deck);
        $colors = $this->colorsOf($deck);
        if ($wish->about === 'word' && $wish->word !== null) {
            return [Glossary::WORDS[$wish->word], ...$this->with($wish->word, $deck)];
        }
        $named = [...$wish->with, ...$wish->without];
        if ($wish->about === 'one card' && ($named !== [] || $wish->missing !== [])) {
            return $named === [] ? ["I could not find a card called \"{$wish->missing[0]}\" among yours."] : $this->about($named[0], $deck, $colors, $style);
        }
        if ($wish->about === 'colors') {
            return $this->bestColors();
        }
        if ($wish->about === 'facing') {
            return $this->against($wish->themes[0] ?? null, $deck, $colors);
        }
        if ($wish->about === 'best card') {
            $best = $this->bestOf($deck === [] ? $this->cards : array_intersect_key($this->cards, $deck));

            return [($deck === [] ? 'Your best cards are ' : 'The best cards in this deck are ').$this->named($best).'.'];
        }
        if ($wish->about === 'other' || $wish->about === 'word' || $wish->about === 'one card' || $deck === []) {
            return [
                $wish->about === 'other' || $deck !== [] ? "I can't answer that one." : 'Open one of your decks and ask again, and I can look at it.',
                'I can build a deck, change one you have open, or say what its worst card is, whether its lands are right, why it loses, which of your cards stop flying creatures, or what a word such as trample means.',
            ];
        }
        $have = $this->tally($deck);
        $all = array_sum($main);
        $lands = $all - $have['all'];
        $cost = number_format($have['cost'] / max(1, $have['all']), 1);
        $lacks = $this->lacks($deck, $main);

        return match ($wish->about) {
            'worst card' => $this->worst($deck, $colors, $style),
            'lands' => $this->onLands($lands, $all, $cost),
            'running out' => $this->onCards($deck, $have, $colors, $lands, $all),
            'cost' => ["Its cards cost {$cost} mana on average, and ".($have['slots'][5] + $have['slots'][6]).' of them cost 5 or more. '.match ($style) {
                'fast' => 'That is a cheap, fast deck.',
                'slow' => 'That is a lot. Ask me to make it faster.',
                default => 'That is about usual.',
            }, self::cards($have['slots'][1] + $have['slots'][2], true).' in it '.($have['slots'][1] + $have['slots'][2] === 1 ? 'costs' : 'cost').' 1 or 2 mana, for your first turns.'],
            default => [
                'This is a '.$this->kindOf($colors, $style)." deck with {$this->shape($deck, $main)}.",
                ...($lacks === [] ? ['Nothing in its numbers stands out as wrong. New cards would help it most.'] : $lacks),
                ...($lacks === [] ? [] : ['Ask me to make it better, and I show you what to swap.']),
            ],
        };
    }

    /**
     * @param array<string, int> $deck
     *
     * @return list<string>
     */
    private function with(string $word, array $deck): array
    {
        $has = array_filter($this->cards, static fn (CardTraits $card): bool => in_array($word, $card->keywords, true));
        $in = array_intersect_key($has, $deck);

        return $has === [] ? [] : [($in === [] ? 'Cards of yours with it: ' : 'In this deck: ').$this->named($this->bestOf($in ?: $has), false).'.'];
    }

    /**
     * @param array<string, int> $deck
     * @param list<string>       $colors
     *
     * @return list<string>
     */
    private function about(string $name, array $deck, array $colors, string $style): array
    {
        $key = (string) array_find_key($this->cards, static fn (CardTraits $card): bool => $card->name === $name);
        $card = $this->cards[$key];
        $lines = ["**{$name}** ".($card->isLand() ? 'is a land.' : self::isWhat($card).', for '.(int) $card->manaValue.' mana.')];
        if ($card->isLand()) {
            return $lines;
        }
        if ($deck !== []) {
            $wish = new DeckWish('');
            $inside = array_filter(array_keys($deck), fn (int|string $one): bool => $this->cards[$one]->name === $name);
            $weakest = $this->weakest($deck, $wish, $style);
            $less = self::less($deck, $weakest);
            $lines[] = match (true) {
                $inside !== [] && $this->cards[$weakest]->name === $name => 'It does the least of all cards in this deck, so it is the first one to take out.',
                $inside !== [] => 'It is in this deck already, and it belongs there.',
                ! $card->castableWith($colors) => 'Leave it out of this deck: it needs '.self::colorWords($this->colorsOf([$key => 1])).' mana, and the deck is '.self::colorWords($colors).'.',
                $this->score($key, $less, $wish, $style) > $this->score($weakest, $less, $wish, $style) => "Yes, put it in this deck. Take out **{$this->cards[$weakest]->name}** for it.",
                default => 'You can play it in this deck, but the cards in it now do more for it.',
            };
        }
        $lines[] = match (true) {
            $card->removes !== null && ! $card->isCreature() => 'Keep it for a creature that you can not beat in another way.',
            in_array('flash', $card->keywords, true) || $card->is('Instant') => "You can also play it in your opponent's turn, when you see what they do.",
            $card->isCreature() => 'Play it as soon as you have '.(int) $card->manaValue.' lands.',
            default => null,
        };

        return array_values(array_filter($lines));
    }

    /**
     * @param array<string, int> $deck
     * @param list<string>       $colors
     *
     * @return list<string>
     */
    private function worst(array $deck, array $colors, string $style): array
    {
        $wish = new DeckWish('');
        $out = $this->weakest($deck, $wish, $style);
        $less = self::less($deck, $out);
        $in = $this->next($less, $colors, $wish, $style);
        $better = $in !== null && $in !== $out && $this->score($in, $less, $wish, $style) > $this->score($out, $less, $wish, $style);
        $card = $this->cards[$out];

        return [
            "**{$card->name}** does the least for this deck. It ".self::isWhat($card).', for '.(int) $card->manaValue.' mana.',
            $better ? "**{$this->cards[$in]->name}** would do more: it ".self::isWhat($this->cards[$in]).', for '.(int) $this->cards[$in]->manaValue.' mana.' : 'You own nothing better for its place yet.',
        ];
    }

    /** @return list<string> */
    private function onLands(int $lands, int $all, string $cost): array
    {
        $right = (int) round(17 * $all / 40);

        return ["This deck has {$lands} lands in {$all} cards. ".match (true) {
            $lands < $right - 1 => "That is too few: with about {$right} you can pay for your cards more often.",
            $lands > $right + 1 => "That is too many: with about {$right} you draw more cards that do something.",
            default => 'That is right for most decks.',
        }, "Its cards cost {$cost} mana on average. A deck of cheap cards can do with one land less, and one of expensive cards wants one more."];
    }

    /**
     * @param array<string, int>   $deck
     * @param array<string, mixed> $have
     * @param list<string>         $colors
     *
     * @return list<string>
     */
    private function onCards(array $deck, array $have, array $colors, int $lands, int $all): array
    {
        $draws = static fn (CardTraits $card): bool => $card->fits('card draw');
        $in = array_sum(array_intersect_key($deck, array_filter($this->cards, $draws)));
        $more = array_filter(array_diff_key($this->cards, $deck), static fn (CardTraits $card): bool => ! $card->isLand() && $draws($card) && $card->castableWith($colors));
        $lines = ['You draw one card a turn, so a hand runs out when you play more than that. '.($in === 0 ? 'No card in this deck draws' : ($in === 1 ? 'One card in this deck draws' : "{$in} cards in this deck draw")).' more.'];
        if ($have['slots'][1] + $have['slots'][2] > $have['all'] / 2) {
            $lines[] = 'More than half of its cards cost 1 or 2 mana, which empties your hand quickly. A few stronger cards help.';
        }
        if ($lands > (int) round(17 * $all / 40) + 1) {
            $lines[] = "It also has {$lands} lands, which leaves less to play.";
        }
        $lines[] = $more === [] ? 'You own no other card in its colors that draws cards.' : 'You also own '.$this->named($this->bestOf($more), false).'.';

        return $lines;
    }

    /**
     * What stops some kind of card of an opponent.
     *
     * @param array<string, int> $deck
     * @param list<string>       $colors
     *
     * @return list<string>
     */
    private function against(?string $what, array $deck, array $colors): array
    {
        $kill = static fn (CardTraits $card): bool => $card->removes !== null;
        [$say, $fits] = match ($what) {
            'flying' => ['Creatures with flying are blocked by creatures with flying or reach, or destroyed.', static fn (CardTraits $card): bool => $kill($card) || $card->isCreature() && array_intersect(['flying', 'reach'], $card->keywords) !== []],
            'big creatures', 'trample', 'counters' => ['Destroy big creatures, or block them with deathtouch.', static fn (CardTraits $card): bool => $kill($card) && ! preg_match('/^(?:deals|has your)/', (string) $card->removes) || in_array('deathtouch', $card->keywords, true)],
            'tokens', 'small creatures' => ['Many small creatures are stopped by many of your own, or by something that hits them all at once.', static fn (CardTraits $card): bool => $card->removes === 'destroys all creatures' || $card->fits('tokens') || $card->isCreature() && $card->toughness >= 4],
            'burn', 'lifegain' => ['Win before it matters: attack early, and gain life to stay ahead.', static fn (CardTraits $card): bool => $card->fits('lifegain') || $card->isCreature() && $card->manaValue <= 2 && $card->power >= 2],
            default => ['Get rid of their best creatures, and keep your own attacking.', $kill],
        };
        $all = array_filter($this->cards, static fn (CardTraits $card): bool => ! $card->isLand() && $fits($card));
        $in = array_intersect_key($all, $deck);
        $more = array_filter(array_diff_key($all, $deck), static fn (CardTraits $card): bool => $deck === [] || $card->castableWith($colors));
        $lines = [$say];
        if ($deck !== []) {
            $lines[] = $in === [] ? 'No card in this deck does that.' : 'In this deck: '.$this->named($this->bestOf($in)).'.';
        }
        if ($more !== []) {
            $lines[] = ($deck === [] ? 'You own ' : 'You also own ').$this->named($this->bestOf($more)).'.';
        } elseif ($deck === [] || $in === []) {
            $lines[] = 'You own no other card for it yet.';
        }

        return $lines;
    }

    /** @return list<string> */
    private function bestColors(): array
    {
        $sums = $tops = [];
        foreach (array_keys(self::COLOR_WORDS) as $color) {
            $own = array_filter($this->cards, static fn (CardTraits $card): bool => ! $card->isLand() && $card->pips() !== [] && $card->castableWith([$color]));
            $worth = [];
            foreach ($own as $key => $card) {
                array_push($worth, ...array_fill(0, min(self::COPIES, $this->owned[$key]), $card->worth));
            }
            rsort($worth);
            // A deck of two colors plays about twelve cards of each.
            $sums[$color] = array_sum(array_slice($worth, 0, 12));
            $tops[$color] = $this->bestOf($own);
        }
        arsort($sums);
        $best = array_keys(array_filter($sums));
        if ($best === []) {
            return ['You own no cards with a color yet. Open a pack first.'];
        }
        $lines = [ucfirst(self::COLOR_WORDS[$best[0]]).' is your strongest color, with '.$this->named($tops[$best[0]]).'.'];
        if (isset($best[1])) {
            $lines[] = ucfirst(self::COLOR_WORDS[$best[1]]).' comes next, with '.$this->named($tops[$best[1]]).'.';
        }

        return $lines;
    }

    /**
     * @param array<string, CardTraits> $cards
     *
     * @return list<CardTraits> The three best, each name once.
     */
    private function bestOf(array $cards): array
    {
        $names = [];
        foreach ($cards as $card) {
            $card->isLand() || $names[$card->name] = $card;
        }
        uasort($names, static fn (CardTraits $a, CardTraits $b): int => $b->worth <=> $a->worth ?: $a->name <=> $b->name);

        return array_slice(array_values($names), 0, 3);
    }

    /** @param list<CardTraits> $cards */
    private function named(array $cards, bool $told = true): string
    {
        return CardTraits::list(array_map(static fn (CardTraits $card): string => "**{$card->name}**".($told ? ' ('.self::told($card).')' : ''), $cards));
    }

    /** `is a 4/4 with flying`, `destroys a creature`. */
    private static function isWhat(CardTraits $card): string
    {
        return ($card->isCreature() || $card->is('Planeswalker') ? 'is ' : '').self::told($card);
    }

    /** What a card is or does, never `costs 3`, as its cost is said beside it. */
    private static function told(CardTraits $card): string
    {
        $said = $card->saying();

        return str_starts_with($said, 'costs ') ? 'helps in its own way' : $said;
    }

    /**
     * The colors worth trying, the player's own wish first.
     *
     * @return list<list<string>>
     */
    private function colorChoices(DeckWish $wish): array
    {
        $needed = $wish->colors;
        foreach ($this->cards as $card) {
            if (in_array($card->name, $wish->with, true)) {
                foreach ($card->pips() as $pip) {
                    if (array_intersect($pip, $needed) === []) {
                        $needed[] = $pip[0];
                    }
                }
            }
        }
        $needed = array_values(array_unique($needed));
        if ($wish->colors !== []) {
            return [$needed];
        }
        $open = array_values(array_diff(array_keys(self::COLOR_WORDS), $wish->barred, $needed));
        $choices = $needed === [] ? [] : [$needed];
        foreach ($open as $i => $one) {
            $choices[] = [...$needed, $one];
            foreach (count($needed) < 2 ? array_slice($open, $i + 1) : [] as $two) {
                $choices[] = [...$needed, $one, $two];
                foreach ($needed === [] ? array_slice($open, (int) array_search($two, $open, true) + 1) : [] as $three) {
                    $choices[] = [$one, $two, $three];
                }
            }
        }

        return $choices;
    }

    /**
     * Adds the best cards, one at a time, until there are enough.
     *
     * @param array<string, int> $deck
     * @param list<string>       $colors
     *
     * @return array<string, int>
     */
    private function fill(array $deck, int $spells, array $colors, DeckWish $wish, string $style): array
    {
        foreach ($this->cards as $key => $card) {
            if (in_array($card->name, $wish->with, true) && ! $card->isLand() && ! isset($deck[$key]) && $card->castableWith($colors)) {
                $deck[$key] = 1;
            }
        }
        while (array_sum($deck) < $spells && ($key = $this->next($deck, $colors, $wish, $style)) !== null) {
            $deck = self::more($deck, $key);
        }

        return $deck;
    }

    /**
     * The card that would help these the most.
     *
     * @param array<string, int> $deck
     * @param list<string>       $colors
     */
    private function next(array $deck, array $colors, DeckWish $wish, string $style): ?string
    {
        $have = $this->tally($deck);
        $best = null;
        $most = -INF;
        foreach ($this->cards as $key => $card) {
            if ($card->isLand() || ($deck[$key] ?? 0) >= $this->owned[$key] || ($have['names'][$card->name] ?? 0) >= self::COPIES
                || in_array($card->name, $wish->without, true) || ! $card->castableWith($colors)) {
                continue;
            }
            $score = $this->score($key, $deck, $wish, $style, $have);
            if ($score > $most) {
                [$best, $most] = [$key, $score];
            }
        }

        return $best === null ? null : (string) $best;
    }

    /** @param array<string, int> $deck */
    private function weakest(array $deck, DeckWish $wish, string $style): string
    {
        $scores = [];
        foreach (array_keys($deck) as $key) {
            $scores[$key] = $this->score((string) $key, self::less($deck, (string) $key), $wish, $style);
        }

        return (string) array_search(min($scores), $scores, true);
    }

    /**
     * What a card is worth beside these: its own worth, and whether they need one like it.
     *
     * @param array<string, int>        $deck
     * @param array<string, mixed>|null $have {@see tally()} of the deck, when it is known.
     */
    private function score(string $key, array $deck, DeckWish $wish, string $style, ?array $have = null): float
    {
        $card = $this->cards[$key];
        $have ??= $this->tally($deck);
        $score = $card->worth;
        if (in_array($card->name, $wish->with, true)) {
            $score += 30;
        }
        foreach ($wish->themes as $theme) {
            $score += $card->fits($theme) ? 2.2 : 0.0;
        }

        $scale = $this->size / 40;
        $slot = self::slot($card);
        $wanted = self::CURVES[$style][$slot] * $scale;
        $there = $have['slots'][$slot];
        $score += $there < $wanted ? 0.9 * (1 - $there / $wanted) : -0.45 * ($there - $wanted + 1);
        if ($style === 'fast') {
            $score -= max(0, $card->manaValue - 3) * 0.5;
            $score += $card->isCreature() && ($card->power ?? 0) >= 2 && $card->manaValue <= 2 ? 0.4 : 0.0;
        }

        $creatures = self::CREATURES[$style] * ($have['all'] + 1);
        if ($card->isCreature()) {
            $score += $have['creatures'] < $creatures ? 1.5 : 0.0;
        } elseif ($have['creatures'] < $creatures && $card->removes === null) {
            $score -= 0.8;
        }
        if ($card->removes !== null && $have['removal'] >= 7 * $scale) {
            $score -= 0.6;
        }
        $copies = $have['names'][$card->name] ?? 0;

        // A second legend is dead in the hand while the first one is in play.
        return $score - $copies * ($card->isLegendary() ? 1.6 : 0.15);
    }

    /** @param array<string, int> $deck */
    private function total(array $deck, DeckWish $wish, string $style): float
    {
        $total = 0.0;
        $built = [];
        foreach ($deck as $key => $count) {
            for ($i = 0; $i < $count; $i++) {
                $total += min(12.0, $this->score((string) $key, $built, $wish, $style));
                $built = self::more($built, (string) $key);
            }
        }

        return $total;
    }

    /**
     * @param array<string, int> $deck
     *
     * @return array{all: int, creatures: int, removal: int, slots: array<int, int>, names: array<string, int>, cost: float}
     */
    private function tally(array $deck): array
    {
        $have = ['all' => 0, 'creatures' => 0, 'removal' => 0, 'slots' => array_fill(1, 6, 0), 'names' => [], 'cost' => 0.0];
        foreach ($deck as $key => $count) {
            $card = $this->cards[$key];
            $have['all'] += $count;
            $have['creatures'] += $card->isCreature() ? $count : 0;
            $have['removal'] += $card->removes !== null ? $count : 0;
            $have['slots'][self::slot($card)] += $count;
            $have['names'][$card->name] = ($have['names'][$card->name] ?? 0) + $count;
            $have['cost'] += $card->manaValue * $count;
        }

        return $have;
    }

    private static function slot(CardTraits $card): int
    {
        return max(1, min(6, (int) $card->manaValue));
    }

    private static function landCount(string $style, int $size): int
    {
        return (int) round(self::LANDS[$style] * $size / 40);
    }

    /**
     * The spells with their lands: the player's own lands of two of these colors first, then basic lands,
     * shared out by what the spells cost.
     *
     * @param array<string, int> $spells
     * @param list<string>       $colors
     * @param array<string, int> $before The deck it was, whose special lands stay when they still help.
     *
     * @return array<string, int>
     */
    private function withLands(array $spells, array $colors, int $lands, array $before = []): array
    {
        $needs = array_fill_keys($colors, 0.0);
        foreach ($spells as $key => $count) {
            foreach ($this->cards[$key]->pips() as $pip) {
                $payable = array_values(array_intersect($pip, $colors));
                foreach ($payable as $color) {
                    $needs[$color] += $count / count($payable);
                }
            }
        }
        $needs = array_filter($needs) ?: array_slice($needs, 0, 1, true) ?: ['C' => 1.0];
        $main = $spells;
        $made = array_fill_keys(array_keys($needs), 0.0);
        $special = 0;
        foreach (count($needs) > 1 ? $this->cards : [] as $key => $card) {
            $makes = array_intersect($card->makes(), array_keys($needs));
            if (! $card->isLand() || count($makes) < 2) {
                continue;
            }
            $count = min($this->owned[$key], self::COPIES, max(0, (int) round($lands / 3) - $special));
            if ($count > 0) {
                $main[$key] = $count;
                $special += $count;
                foreach ($makes as $color) {
                    $made[$color] += $count;
                }
            }
        }
        $left = $lands - $special;
        $total = array_sum($needs);
        $least = count($needs) > 1 ? min(6, intdiv($lands, count($needs))) : 0;
        $basics = array_fill_keys(array_keys($needs), 0);
        for (; $left > 0; $left--) {
            // The color that is furthest behind its share gets the next land.
            $behind = [];
            foreach ($needs as $color => $need) {
                $behind[$color] = max($need / $total * $lands, $least) - $made[$color] - $basics[$color];
            }
            arsort($behind);
            $basics[(string) array_key_first($behind)]++;
        }
        $names = array_flip(BasicLands::NAMES);
        foreach (array_filter($basics) as $color => $count) {
            $main[BasicLands::PREFIX.$names[$color]] = $count;
        }

        return $main;
    }

    /**
     * What is different, as swaps.
     *
     * @param array<string, int> $before
     * @param array<string, int> $after
     * @param list<string>       $colors
     *
     * @return list<array{out: ?string, in: ?string, count: int, why: string}>
     */
    private function changes(array $before, array $after, array $colors, DeckWish $wish): array
    {
        $out = $in = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            $more = ($after[$key] ?? 0) - ($before[$key] ?? 0);
            for ($i = abs($more); $i > 0; $i--) {
                $more > 0 ? $in[] = (string) $key : $out[] = (string) $key;
            }
        }
        // Spells are swapped for spells and lands for lands where that is possible.
        $land = fn (string $key): int => BasicLands::isBasic($key) || isset($this->cards[$key]) && $this->cards[$key]->isLand() ? 1 : 0;
        usort($out, static fn (string $a, string $b): int => $land($a) <=> $land($b));
        usort($in, static fn (string $a, string $b): int => $land($a) <=> $land($b));
        $changes = [];
        while ($out !== [] || $in !== []) {
            $old = array_shift($out);
            $new = array_shift($in);
            $why = $this->why($old, $new, $colors, $wish);
            $pair = "{$old}>{$new}";
            $changes[$pair] ??= ['out' => $old === null ? null : $this->nameFor($old), 'in' => $new === null ? null : $this->nameFor($new), 'count' => 0, 'why' => $why];
            $changes[$pair]['count']++;
        }

        return array_values($changes);
    }

    /** @param list<string> $colors */
    private function why(?string $out, ?string $in, array $colors, DeckWish $wish): string
    {
        $old = $out === null || BasicLands::isBasic($out) ? null : $this->cards[$out] ?? null;
        if ($out !== null && $old === null && ! BasicLands::isBasic($out)) {
            return 'you no longer own the old card';
        }
        if ($old !== null && in_array($old->name, $wish->without, true)) {
            return 'you asked for it to go';
        }
        if ($old !== null && ! $old->isLand() && ! $old->castableWith($colors)) {
            return 'its color does not fit the rest of the deck';
        }
        $new = $in === null || BasicLands::isBasic($in) ? null : $this->cards[$in];
        if ($new === null || $new->isLand()) {
            return $in === null ? 'the deck has too many cards' : ($old === null || $old->isLand() ? 'the lands now match what your cards cost' : 'the deck needs another land');
        }
        if (in_array($new->name, $wish->with, true)) {
            return 'you asked for it';
        }

        return ($new->isCreature() ? 'it is ' : 'it ').$new->saying().($old !== null && $old->manaValue - $new->manaValue >= 2 ? ', and costs less' : '');
    }

    private function nameFor(string $key): string
    {
        return BasicLands::isBasic($key) ? substr($key, strlen(BasicLands::PREFIX)) : ($this->cards[$key]->name ?? 'a card you no longer own');
    }

    /**
     * @param array<string, int> $picked
     * @param array<string, int> $main
     * @param list<string>       $colors
     *
     * @return list<string>
     */
    private function describe(array $picked, array $main, array $colors, DeckWish $wish, string $style): array
    {
        $lines = ['This is a '.$this->kindOf($this->colorsOf($picked) ?: $colors, $style)." deck with {$this->shape($picked, $main)}."];
        $lines[] = match ($style) {
            'fast' => 'Play a creature on each of your first turns and attack before your opponent is ready.',
            'slow' => 'Block and get rid of creatures early on, then win with your biggest cards.',
            default => 'Play a creature on most turns, and keep your other spells for what stands in the way.',
        };
        $worth = [];
        foreach (array_keys($picked) as $key) {
            $card = $this->cards[$key];
            $worth[$key] = $card->worth + 1.5 * count(array_filter($wish->themes, $card->fits(...))) + (in_array($card->name, $wish->with, true) ? 3 : 0);
        }
        arsort($worth);
        $best = array_map(fn (int|string $key): string => "**{$this->cards[$key]->name}** ({$this->cards[$key]->saying()})", array_slice(array_keys($worth), 0, 3));
        $lines[] = 'Its best cards: '.CardTraits::list($best).'.';
        array_push($lines, ...$this->answersTo($wish, $picked, $colors));

        return $lines;
    }

    /**
     * What became of each thing the player asked for by name.
     *
     * @param array<string, int> $deck
     * @param list<string>       $colors
     *
     * @return list<string>
     */
    private function answersTo(DeckWish $wish, array $deck, array $colors): array
    {
        $lines = [];
        foreach ($wish->themes as $theme) {
            $in = array_sum(array_filter($deck, fn (int|string $key): bool => $this->cards[$key]->fits($theme), ARRAY_FILTER_USE_KEY));
            $called = CardTraits::SUBJECTS[$theme][0] ?? null;
            $lines[] = $called === null
                ? ($in === 0 ? "None of your {$theme} cards fit in this deck." : self::cards($in, true)." in it ".($in === 1 ? 'is a' : 'are')." {$theme} or ".($in === 1 ? 'helps' : 'help').' them.')
                : ($in === 0 ? "None of your cards for {$called} fit in this deck." : self::cards($in, true)." in it ".($in === 1 ? 'fits' : 'fit')." what you asked for: {$called}.");
        }
        $names = array_map(fn (int|string $key): string => $this->cards[$key]->name, array_keys($deck));
        foreach (array_diff($wish->with, $names) as $name) {
            $land = array_any($this->cards, static fn (CardTraits $card): bool => $card->name === $name && $card->isLand());
            $land || $lines[] = "**{$name}** is not in it, because its color does not fit.";
        }
        foreach ($wish->missing as $name) {
            $lines[] = "I could not find a card called \"{$name}\" among yours.";
        }

        return $lines;
    }

    /**
     * What a deck is short of, by the numbers.
     *
     * @param array<string, int> $deck
     * @param array<string, int> $main
     *
     * @return list<string>
     */
    private function lacks(array $deck, array $main): array
    {
        $have = $this->tally($deck);
        $all = array_sum($main);
        $lands = $all - $have['all'];
        $scale = $all / 40;
        $lines = [];
        if ($all < $this->size) {
            $lines[] = 'It needs '.self::cards($this->size - $all).' more before it can be played.';
        }
        if ($lands < 16 * $scale - 0.5) {
            $lines[] = "It has only {$lands} lands, so you will often be unable to pay for your cards. About ".(int) round(17 * $scale).' is right.';
        } elseif ($lands > 18 * $scale + 0.5) {
            $lines[] = "It has {$lands} lands, so you will often draw lands and nothing to play. About ".(int) round(17 * $scale).' is right.';
        }
        if ($have['creatures'] < 13 * $scale) {
            $lines[] = "It has only {$have['creatures']} creatures. About ".(int) round(17 * $scale).' is usual.';
        }
        if ($have['removal'] < 3 * $scale) {
            $lines[] = ($have['removal'] === 0 ? 'Nothing in it gets' : 'Only '.self::cards($have['removal']).' in it '.($have['removal'] === 1 ? 'gets' : 'get')).' rid of creatures.';
        }
        if ($have['slots'][1] + $have['slots'][2] < 5 * $scale) {
            $lines[] = 'It has only '.self::cards($have['slots'][1] + $have['slots'][2]).' that cost 1 or 2 mana, so its first turns are empty.';
        }
        if ($have['all'] > 0 && $have['slots'][5] + $have['slots'][6] > 7 * $scale) {
            $lines[] = ($have['slots'][5] + $have['slots'][6]).' of its cards cost 5 mana or more, which is a lot.';
        }
        $flyers = array_sum(array_filter($deck, fn (int|string $key): bool => $this->cards[$key]->isCreature() && array_intersect(['flying', 'reach'], $this->cards[$key]->keywords) !== [], ARRAY_FILTER_USE_KEY));
        if ($flyers < 2 * $scale) {
            $lines[] = ($flyers === 0 ? 'None' : 'Only one').' of its creatures can block one with flying.';
        }
        $draws = array_sum(array_filter($deck, fn (int|string $key): bool => $this->cards[$key]->fits('card draw'), ARRAY_FILTER_USE_KEY));
        if ($draws < 2 * $scale) {
            $lines[] = ($draws === 0 ? 'No card' : 'Only one card').' in it draws more cards.';
        }

        return $lines;
    }

    /**
     * `16 creatures, 7 other spells and 17 lands. …`
     *
     * @param array<string, int> $deck
     * @param array<string, int> $main
     */
    private function shape(array $deck, array $main): string
    {
        $have = $this->tally($deck);
        $others = $have['all'] - $have['creatures'];
        $lands = array_sum($main) - $have['all'];

        return CardTraits::list([
            $have['creatures'].($have['creatures'] === 1 ? ' creature' : ' creatures'),
            $others.($others === 1 ? ' other spell' : ' other spells'),
            $lands.($lands === 1 ? ' land' : ' lands'),
        ]).', '.array_sum($main).' cards in all. Its cards cost '.number_format($have['cost'] / max(1, $have['all']), 1).' mana on average';
    }

    /** @param list<string> $colors */
    private function kindOf(array $colors, string $style): string
    {
        return ($style === 'balanced' ? '' : "{$style} ").self::colorWords($colors);
    }

    /** @param list<string> $colors */
    private static function colorWords(array $colors): string
    {
        return $colors === [] ? 'colorless' : CardTraits::list(array_map(static fn (string $color): string => self::COLOR_WORDS[$color], $colors));
    }

    /**
     * @param list<string>       $colors
     * @param array<string, int> $picked
     */
    private function nameOf(array $colors, DeckWish $wish, string $style, array $picked): string
    {
        $about = null;
        foreach ($wish->themes as $theme) {
            $in = array_sum(array_filter($picked, fn (int|string $key): bool => $this->cards[$key]->fits($theme), ARRAY_FILTER_USE_KEY));
            $about ??= $in >= 3 ? $theme : null;
        }
        $colors = $this->colorsOf($picked) ?: $colors;

        return ucwords(implode('-', array_map(static fn (string $color): string => self::COLOR_WORDS[$color], $colors)) ?: 'colorless', ' -').' '.ucwords($about ?? ['fast' => 'attack', 'slow' => 'control', 'balanced' => 'deck'][$style]);
    }

    /**
     * The colors the spells need, in the usual order.
     *
     * @param array<string, int> $deck
     *
     * @return list<string>
     */
    private function colorsOf(array $deck): array
    {
        $needs = [];
        $either = [];
        foreach ($deck as $key => $count) {
            foreach ($this->cards[$key]->pips() as $pip) {
                count($pip) === 1 ? $needs[$pip[0]] = ($needs[$pip[0]] ?? 0) + $count : $either[] = $pip;
            }
        }
        foreach ($either as $pip) {
            if (array_intersect($pip, array_keys($needs)) === []) {
                $needs[$pip[0]] = 1;
            }
        }
        $total = max(1, array_sum($needs));
        arsort($needs);
        // A card or two of a third color is a mistake in the deck, not a color of it.
        $needs = array_filter($needs, static fn (int $need): bool => $need / $total >= 0.12) ?: $needs;

        return array_values(array_intersect(array_keys(self::COLOR_WORDS), array_keys($needs)));
    }

    /** @param array<string, int> $deck */
    private function styleOf(array $deck): string
    {
        $have = $this->tally($deck);
        $cost = $have['cost'] / max(1, $have['all']);

        return $cost < 2.4 ? 'fast' : ($cost > 3.6 ? 'slow' : 'balanced');
    }

    private static function cards(int $count, bool $begins = false): string
    {
        return ($count === 1 ? ($begins ? 'One' : 'one') : $count).($count === 1 ? ' card' : ' cards');
    }

    /**
     * @param array<string, int> $deck
     *
     * @return array<string, int>
     */
    private static function more(array $deck, string $key): array
    {
        $deck[$key] = ($deck[$key] ?? 0) + 1;

        return $deck;
    }

    /**
     * @param array<string, int> $deck
     *
     * @return array<string, int>
     */
    private static function less(array $deck, string $key): array
    {
        if (--$deck[$key] < 1) {
            unset($deck[$key]);
        }

        return $deck;
    }
}
