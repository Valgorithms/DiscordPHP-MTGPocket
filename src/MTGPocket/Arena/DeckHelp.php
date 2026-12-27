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

namespace MTGPocket\Arena;

use MTGPocket\Decks\DeckAdvisor;
use MTGPocket\Decks\DeckWish;

/**
 * Helps players with their decks in their own words: builds one from the cards
 * they own, makes the one they look at better, or answers a question about it.
 *
 * The AI ({@see HelpSpool}) only reads what the words are after. Which cards go
 * into a deck and what a question is answered with is worked out by
 * {@see DeckAdvisor}, so a deck from here can always be played. When the AI is away the words are read without it.
 *
 * An answer can take a while, so a screen asks once and then looks again with
 * the `id` it was given.
 */
final class DeckHelp
{
    /** Seconds until a screen should look again. */
    public const int LOOK_AGAIN = 2;

    /** Longest filled-in form, in tokens. */
    private const int FORM_TOKENS = 160;

    /** @var array<string, array{id: string, words: string, main: array<string, int>, spool: ?string}> What each player waits for. */
    private array $jobs = [];

    public function __construct(private readonly ?HelpSpool $spool)
    {
    }

    /**
     * A new wish or question.
     *
     * @param array<string, array{count: int, card: array}> $owned The player's cards.
     * @param array<string, int>                            $main  The deck they are looking at; empty for none.
     *
     * @throws \InvalidArgumentException When there is nothing to go by.
     *
     * @return array<string, mixed> {@see answer()}
     */
    public function ask(string $player, array $owned, array $main, string $words): array
    {
        $words = DeckWish::clean($words);
        if ($words === '') {
            throw new \InvalidArgumentException('Say what kind of deck you want.');
        }
        $this->forget($player);
        $job = ['id' => bin2hex(random_bytes(8)), 'words' => $words, 'main' => $main, 'spool' => null];
        if ($this->spool?->ready() === true) {
            $advisor = new DeckAdvisor($owned);
            $job['spool'] = $this->spool->ask($player, $words, DeckWish::form($words, $advisor->types(), $main !== []) + ['num_predict' => self::FORM_TOKENS]);
        }
        $this->jobs[$player] = $job;

        return $this->look($player, $owned, $job['id']);
    }

    /**
     * What became of the last wish.
     *
     * @param array<string, array{count: int, card: array}> $owned
     *
     * @return array<string, mixed> `id` and `waiting` (seconds until the next look), or `id`, `task`, `lines`,
     *                              and for a deck also `main`, `name` and `changes`.
     */
    public function look(string $player, array $owned, string $id): array
    {
        $job = $this->jobs[$player] ?? null;
        if ($job === null || $job['id'] !== $id) {
            throw new \InvalidArgumentException('That was a while ago. Ask again.');
        }
        $form = $job['spool'] === null ? ['status' => 'unavailable'] : $this->spool->answer($job['spool']);
        if ($form['status'] === 'waiting') {
            return ['id' => $id, 'waiting' => self::LOOK_AGAIN];
        }
        unset($this->jobs[$player]);
        $advisor = new DeckAdvisor($owned);
        $filled = isset($form['answer']) ? json_decode($form['answer'], true) : null;
        $wish = DeckWish::read($job['words'], $advisor->names(), $advisor->types(), $job['main'] !== [], is_array($filled) ? $filled : null);
        if ($wish->task === DeckWish::QUESTION) {
            return ['id' => $id, 'task' => $wish->task, 'lines' => $advisor->answer($job['main'], $wish), 'changes' => []];
        }
        $made = $wish->task === DeckWish::IMPROVE ? $advisor->improve($job['main'], $wish) : $advisor->build($wish);

        return ['id' => $id, 'task' => $wish->task, 'lines' => $made['lines'], 'changes' => $made['changes']]
            + ($made['ok'] ? ['main' => $made['main'], 'name' => $made['name']] : []);
    }

    /** Takes back what a player waits for. */
    private function forget(string $player): void
    {
        if (isset($this->jobs[$player]['spool'])) {
            $this->spool->drop($this->jobs[$player]['spool']);
        }
        unset($this->jobs[$player]);
    }
}
