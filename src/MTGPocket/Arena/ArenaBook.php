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

use MTGPocket\Cards\BasicLands;
use MTGPocket\Cards\CardPool;
use MTGPocket\Quests\QuestBook;

/** What `config/arena.php` says: starter decks, solo battles, goals, missions, pay, card backs and land pictures. */
final class ArenaBook
{
    public const string DEFAULT_FILE = __DIR__.'/../../../config/arena.php';

    /** @var array<string, string> Name => uuid of the first set's cards. */
    private array $uuids = [];

    /**
     * @param array<string, mixed> $config
     * @param CardPool             $cards  The set its decks are made of.
     */
    public function __construct(private readonly array $config, private readonly CardPool $cards)
    {
        foreach ($cards->cards() as $card) {
            $this->uuids[$card['name']] ??= $card['uuid'];
        }
    }

    public static function fromFile(CardPool $cards, string $file = self::DEFAULT_FILE): self
    {
        return new self((array) require $file, $cards);
    }

    public function welcomePacks(): int
    {
        return (int) ($this->config['welcome_packs'] ?? 0);
    }

    /** What `pay` says of one of its keys. */
    public function pay(string $what): int
    {
        return (int) ($this->config['pay'][$what] ?? 0);
    }

    public function missions(): QuestBook
    {
        return QuestBook::fromArray((array) ($this->config['missions'] ?? []));
    }

    /** @return list<array{id: string, label: string, event: string, goal: int, points: int, packs: int}> */
    public function goals(): array
    {
        return array_values((array) ($this->config['goals'] ?? []));
    }

    /** @return array<string, array{name: string, text: string, colors: list<string>, cover: string, cards: array<string, int>}> By id. */
    public function starters(): array
    {
        return (array) ($this->config['starters'] ?? []);
    }

    /**
     * The solo battles in chapters, each stage with its chapter's prize and, unless it has its own, card back and land pictures.
     *
     * @return list<array{name: string, text: string, stages: list<array{id: string, name: string, life: int, cover: string, colors: list<string>, deck: string|array<string, int>, prize: array{points: int, packs: int}, back: string|null, lands: string|null}>}>
     */
    public function chapters(): array
    {
        return array_map(static fn (array $chapter): array => [
            'stages' => array_map(static fn (array $stage): array => $stage + ['prize' => $chapter['prize'], 'back' => $chapter['back'] ?? null, 'lands' => $chapter['lands'] ?? null], $chapter['stages']),
        ] + $chapter, array_values((array) ($this->config['chapters'] ?? [])));
    }

    /**
     * Card backs, and then pictures for basic lands. The first of each kind is what everyone starts with.
     *
     * @return array<string, array{kind: string, id: string, name: string, unlock: array<string, int|string>, picture: string|null, pictures: array<string, string>}> By `back:{id}` or `lands:{id}`; `picture` is the Scryfall id of a back, `pictures` is land name => scryfallId.
     */
    public function looks(): array
    {
        $looks = [];
        foreach ([Looks::BACK => 'backs', Looks::LANDS => 'lands'] as $kind => $list) {
            foreach ((array) ($this->config['looks'][$list] ?? []) as $id => $look) {
                $looks["{$kind}:{$id}"] = ['kind' => $kind, 'id' => (string) $id] + $look + ['picture' => null, 'pictures' => []];
            }
        }

        return $looks;
    }

    /**
     * A solo battle, with the ids of those that have to be won before it.
     *
     * @return array{0: array<string, mixed>, 1: list<string>}|null
     */
    public function stage(string $id): ?array
    {
        $before = [];
        foreach ($this->chapters() as $chapter) {
            foreach ($chapter['stages'] as $stage) {
                if ($stage['id'] === $id) {
                    return [$stage, $before];
                }
                $before[] = $stage['id'];
            }
        }

        return null;
    }

    /**
     * A deck of the book by card key, as a player's deck keeps it.
     *
     * @param string|array<string, int> $deck Name => copies, or the id of a starter.
     *
     * @throws \OutOfBoundsException When the set has no such card.
     *
     * @return array<string, int>
     */
    public function deck(string|array $deck): array
    {
        $keys = [];
        foreach (is_string($deck) ? $this->starters()[$deck]['cards'] : $deck as $name => $count) {
            $keys[BasicLands::key($name) ?? $this->uuids[$name] ?? throw new \OutOfBoundsException("The first set has no card called {$name}.")] = $count;
        }

        return $keys;
    }

    /** @return array<string, mixed>|null */
    public function card(string $name): ?array
    {
        return $this->cards->card($this->uuids[$name] ?? '');
    }
}
