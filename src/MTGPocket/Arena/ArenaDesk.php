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
use MTGPocket\Economy\Receipt;
use MTGPocket\Models\CardCounts;
use MTGPocket\Models\Deck;
use MTGPocket\Models\Inventory;
use MTGPocket\Models\Player;
use MTGPocket\Packs\DailyPackUnavailableException;
use MTGPocket\Packs\OpenedPack;
use MTGPocket\Packs\Pack;
use MTGPocket\Packs\PackGenerator;
use MTGPocket\Pocket;

/**
 * Everything a player of the standalone game does between games: packs, the
 * collection, decks, the shop, missions, card backs and the way to solo battles.
 * A screen says what in one request and gets back how things stand, see {@see handle()}.
 *
 * Points, cards and decks are the bot's own ({@see Pocket}), so whoever plays
 * both has them in both.
 */
final class ArenaDesk
{
    /** Most cards on one page of the collection. */
    public const int PAGE = 40;

    /** Most cards of one deck: a page of lands more than anyone needs, and no more than a request should hold. */
    private const int MOST_CARDS = 250;

    private readonly ArenaRecords $records;
    private readonly PackGenerator $generator;
    private readonly Looks $looks;

    /** @param \Closure(): int $clock */
    public function __construct(
        private readonly Pocket $pocket,
        private readonly ArenaBook $book,
        private readonly \Closure $clock,
        ?PackGenerator $generator = null,
        private readonly ?DeckHelp $help = null,
    ) {
        $this->records = new ArenaRecords($pocket->store);
        $this->generator = $generator ?? new PackGenerator();
        $this->looks = new Looks($pocket, $book, $this->records);
    }

    /**
     * The desk over a data directory, with the set that comes with the game when it holds none of it.
     *
     * @param string|null $helpSpool Where Ask for Help answers, see {@see HelpSpool}; null to do without the AI.
     */
    public static function open(string $dataDirectory, ?\Closure $clock = null, ?PackGenerator $generator = null, ?\Closure $random = null, ?string $helpSpool = null): self
    {
        $clock ??= time(...);
        $missions = ArenaBook::fromFile(new CardPool(FirstSet::CODE))->missions();
        $pocket = new Pocket($dataDirectory, $generator, $clock, $random, questBook: $missions);

        return new self($pocket, ArenaBook::fromFile(FirstSet::ensure($pocket->pools)), $clock, $generator, new DeckHelp($helpSpool === null ? null : new HelpSpool($helpSpool, $clock)));
    }

    /** Reads every card pool now, which takes a moment, and not when the first player looks. */
    public function warm(): void
    {
        $this->pocket->pools->card('');
    }

    // ------------------------------------------------------------------
    // Requests
    // ------------------------------------------------------------------

    /**
     * Does what a screen asks for.
     *
     * @param string               $id      The player's record, a Discord id, or `b.` and a ckey.
     * @param string               $name    Their name.
     * @param array<string, mixed> $request `do`, and what that needs. `show` also gets a page of cards as it is after that.
     *
     * @throws \InvalidArgumentException When it cannot be done; the message is for the player.
     *
     * @return array<string, mixed> `home`, and `cards`, `deck`, `help`, `pack`, `looks`, `bought` or `sold` when that was asked for; `unlocked` when there are new card backs or lands.
     */
    public function handle(string $id, string $name, array $request): array
    {
        $this->welcome($id, $name);
        $text = static fn (string $key): string => is_string($request[$key] ?? null) ? trim($request[$key]) : '';
        $count = max(1, min(99, (int) ($request['count'] ?? 1)));

        try {
            $answer = match ($text('do')) {
                '', 'home' => [],
                'starter' => $this->takeStarter($id, $text('starter')),
                'open_pack' => ['pack' => $this->openPack($id, $name, $text('with'), $text('set'), $text('color'))],
                'cards' => ['cards' => $this->cards($id, $request)],
                'deck' => ['deck' => $this->deckView($this->pocket->deckBuilder->find($id, $text('deck')))],
                'save_deck' => ['deck' => $this->deckView($this->saveDeck($id, $name, $text('deck'), $text('name'), (array) ($request['cards'] ?? [])))],
                'auto_deck' => ['deck' => $this->autoDeck($id, $text('name'), (array) ($request['colors'] ?? []))],
                'deck_help' => ['help' => $this->deckHelp($id, $text('id'), $text('words'), (array) ($request['cards'] ?? []))],
                'use_deck' => $this->nothing($this->pocket->deckBuilder->activate($id, $name, $text('deck'))),
                'delete_deck' => $this->nothing($this->pocket->deckBuilder->delete($id, $text('deck'))),
                'buy' => ['bought' => self::receipt($this->pocket->shop->buyCard($id, $name, $text('card'), $count))],
                'sell' => ['sold' => self::receipt($this->pocket->shop->sell($id, $name, $text('card'), $count))],
                'sell_extras' => ['sold' => self::receipt($this->pocket->shop->sellExtras($id, $name))],
                'looks' => [],
                'use_back' => $this->nothing($this->looks->useBack($id, $text('back'))),
                'use_lands' => $this->nothing($this->looks->useLands($id, $text('lands'), $text('land'))),
                'buy_look' => $this->nothing($this->looks->buy($id, $text('look'))),
                default => throw new \InvalidArgumentException('The card game does not know how to do that.'),
            };
        } catch (\InvalidArgumentException|\OutOfBoundsException $e) {
            throw new \InvalidArgumentException(self::plain($e->getMessage()), 0, $e);
        } catch (DailyPackUnavailableException $e) {
            throw new \InvalidArgumentException('You have opened the free pack of today already.', 0, $e);
        }

        if (($unlocked = $this->looks->unlock($id)) !== []) {
            $answer['unlocked'] = $unlocked;
        }
        if (in_array($text('do'), ['looks', 'use_back', 'use_lands', 'buy_look'], true)) {
            $answer['looks'] = $this->looksView($id);
        }
        if (is_array($request['show'] ?? null)) {
            $answer += ['cards' => $this->cards($id, $request['show'])];
        }

        return $answer + ['home' => $this->home($id)];
    }

    /** What the bot tells its players, without its bold type and the commands it names. */
    private static function plain(string $message): string
    {
        $message = str_replace('**', '', $message);

        return trim(preg_replace('/\s*[^.!?\n]*`\/[^`]*`[^.!?\n]*[.!?]?/u', '', $message)) ?: 'That cannot be done.';
    }

    /** @return array{} */
    private function nothing(mixed $done): array
    {
        return [];
    }

    /** Makes the records of someone who is here for the first time. */
    private function welcome(string $id, string $name): void
    {
        if ($this->pocket->players->find($id)?->name !== $name) {
            $this->pocket->players->findOrCreate($id, $name);
        }
        if ($this->records->find($id) === null) {
            $this->records->modify($id, fn (ArenaRecord $record) => $record->packs = $this->book->welcomePacks());
        }
    }

    // ------------------------------------------------------------------
    // How things stand
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function home(string $id): array
    {
        $player = $this->pocket->players->find($id) ?? new Player($id);
        $record = $this->records->find($id) ?? new ArenaRecord($id);
        $inventory = $this->pocket->inventories->get($id);
        $active = $this->activeDeck($id);
        $board = $this->pocket->quests->board($id);
        $missions = static fn (array $quests): array => array_map(static fn (array $one): array => [
            'label' => $one['quest']->label, 'progress' => $one['progress'], 'goal' => $one['quest']->goal, 'points' => $one['quest']->points,
        ], $quests);
        $now = ($this->clock)();
        $next = $this->pocket->dailyPacks->nextPackAt($player);

        return [
            'name' => $player->name,
            'points' => $player->points,
            'wins' => $record->wins,
            'losses' => $record->losses,
            'draws' => $record->draws,
            'cards' => $inventory->cards->total(),
            'kinds' => $inventory->cards->count(),
            'extras' => $this->pocket->shop->extras($id)['points'],
            'deckHelp' => $this->help !== null,
            'packs' => $record->packs,
            'freePackIn' => $next === null ? 0 : $next - $now,
            'sets' => $this->sets(),
            'starter' => $record->starter,
            'starters' => $record->starter === null ? $this->starters() : [],
            'decks' => $this->decks($id, $active?->id),
            'missions' => ['daily' => $missions($board['daily']), 'weekly' => $missions($board['weekly']), 'dailyEndsIn' => $board['dailyEnds'] - $now, 'weeklyEndsIn' => $board['weeklyEnds'] - $now],
            'goals' => $this->goals($record),
            'chapters' => $this->chapters($record),
            'back' => $this->looks->worn($id)['back'],
            'newLooks' => $this->looks->fresh($id),
        ];
    }

    /** @return array<string, mixed> What {@see Looks::view()} says, with the lands of each look as cards. */
    private function looksView(string $id): array
    {
        $view = $this->looks->view($id);
        foreach ($view['looks'] as &$look) {
            $look['cards'] = [];
            foreach (array_intersect_key(BasicLands::NAMES, $look['pictures']) as $name => $color) {
                $look['cards'][] = $this->cardView(Looks::dress((array) BasicLands::card((string) BasicLands::key($name)), $look['pictures']));
            }
            unset($look['pictures']);
        }

        return $view;
    }

    /** @return list<array<string, mixed>> Newest first. */
    private function sets(): array
    {
        $sets = [];
        foreach ($this->pocket->shop->packPrices() as $code => $set) {
            $sets[] = ['code' => (string) $code, 'name' => $set['name'], 'price' => $set['price'], 'colors' => $set['colors']];
        }

        return $sets;
    }

    /** @return list<array<string, mixed>> */
    private function starters(): array
    {
        $starters = [];
        foreach ($this->book->starters() as $id => $starter) {
            $starters[] = ['id' => $id, 'name' => $starter['name'], 'text' => $starter['text'], 'colors' => $starter['colors'], 'card' => $this->cardView((array) $this->book->card($starter['cover']))];
        }

        return $starters;
    }

    /** @return list<array<string, mixed>> */
    private function goals(ArenaRecord $record): array
    {
        return array_map(static fn (array $goal): array => [
            'label' => $goal['label'],
            'progress' => in_array($goal['id'], $record->goals, true) ? $goal['goal'] : min($goal['goal'], $record->counts[$goal['event']] ?? 0),
            'goal' => $goal['goal'],
            'points' => $goal['points'],
            'packs' => $goal['packs'],
        ], $this->book->goals());
    }

    /** @return list<array<string, mixed>> */
    private function chapters(ArenaRecord $record): array
    {
        $open = true;

        return array_map(function (array $chapter) use ($record, &$open): array {
            $stages = [];
            foreach ($chapter['stages'] as $stage) {
                $cleared = isset($record->cleared[$stage['id']]);
                $stages[] = [
                    'id' => $stage['id'],
                    'name' => $stage['name'],
                    'life' => $stage['life'],
                    'colors' => $stage['colors'],
                    'points' => $stage['prize']['points'],
                    'packs' => $stage['prize']['packs'],
                    'card' => $this->cardView((array) $this->book->card($stage['cover'])),
                    'cleared' => $cleared,
                    'open' => $open || $cleared,
                ];
                $open = $open && $cleared;
            }

            return ['name' => $chapter['name'], 'text' => $chapter['text'], 'stages' => $stages, 'unlocks' => $this->looks->ofChapter($chapter['name'])];
        }, $this->book->chapters());
    }

    /** @return list<array<string, mixed>> */
    private function decks(string $id, ?string $active): array
    {
        return array_values(array_map(function (Deck $deck) use ($active): array {
            return [
                'id' => $deck->id,
                'name' => $deck->name,
                'size' => $deck->size(),
                'colors' => $this->colorsOf($deck),
                'active' => $deck->id === $active,
                'problem' => $this->problem($deck),
                'card' => $this->cover($deck),
            ];
        }, $this->pocket->deckBuilder->list($id)));
    }

    /** @return list<string> */
    private function colorsOf(Deck $deck): array
    {
        $colors = [];
        foreach ($deck->main as $key => $count) {
            $colors = [...$colors, ...$this->pocket->deckBuilder->cardData((string) $key)['colors']];
        }

        return array_values(array_intersect(['W', 'U', 'B', 'R', 'G'], $colors));
    }

    /** The rarest card of a deck, which stands for it in a list. */
    private function cover(Deck $deck): ?array
    {
        $best = null;
        foreach ($deck->main as $key => $count) {
            $card = $this->pocket->pools->card((string) $key);
            $worth = $card === null ? null : [array_search($card['rarity'], CardPool::RARITIES, true), $card['manaValue'], $card['name']];
            if ($worth !== null && ($best === null || $worth > $best[0])) {
                $best = [$worth, $card];
            }
        }

        return $best === null ? null : $this->cardView($best[1]);
    }

    /**
     * A card as the screens show it, like the cards of a game.
     *
     * @param array<string, mixed> $card
     *
     * @return array<string, mixed>
     */
    private function cardView(array $card): array
    {
        return [
            'key' => $card['uuid'],
            'name' => $card['name'],
            'scryfallId' => $card['scryfallId'] ?? null,
            'manaCost' => $card['manaCost'] ?? null,
            'manaValue' => $card['manaValue'] ?? 0,
            'typeLine' => $card['type'],
            'text' => $card['text'] ?? '',
            'types' => $card['types'] ?? [],
            'power' => is_numeric($card['power'] ?? null) ? (int) $card['power'] : null,
            'toughness' => is_numeric($card['toughness'] ?? null) ? (int) $card['toughness'] : null,
            'rarity' => $card['rarity'],
            'colors' => $card['colors'],
        ];
    }

    // ------------------------------------------------------------------
    // Packs, the collection and the shop
    // ------------------------------------------------------------------

    /** @return array{} */
    private function takeStarter(string $id, string $starter): array
    {
        $deck = $this->book->starters()[$starter] ?? throw new \InvalidArgumentException('Pick one of the starter decks.');
        $keys = $this->book->deck($starter);
        $this->records->modify($id, function (ArenaRecord $record) use ($id, $starter, $keys): void {
            if ($record->starter !== null) {
                throw new \InvalidArgumentException('You have your starter deck already.');
            }
            $this->pocket->inventories->addCards($id, array_filter($keys, static fn (string $key): bool => ! BasicLands::isBasic($key), ARRAY_FILTER_USE_KEY));
            $record->starter = $starter;
        });
        $saved = $this->writeDeck($id, '', $this->freeName($id, $deck['name']), $keys);
        $this->pocket->deckBuilder->activate($id, '', $saved->id);

        return [];
    }

    /**
     * Opens the free pack of the day, a pack the player won, or one they pay for.
     *
     * @param string $with `free`, `won` or `points`.
     *
     * @return array<string, mixed>
     */
    private function openPack(string $id, string $name, string $with, string $set, string $color): array
    {
        $opened = match ($with) {
            'free' => $this->pocket->dailyPacks->open($id, $name, $set, $color),
            'points' => $this->pocket->shop->buyPack($id, $name, $set, $color),
            'won' => $this->openWonPack($id, $set, $color),
            default => throw new \InvalidArgumentException('Which pack?'),
        };
        $goals = $this->count($id, 'pack');

        return [
            'set' => $opened->pack->setName,
            'color' => $opened->pack->color,
            'cards' => array_map(fn (array $card): array => $this->cardView($card) + ['isNew' => $opened->isNew($card['uuid'])], $opened->pack->cards),
            'done' => [...$opened->quests, ...$goals],
        ];
    }

    private function openWonPack(string $id, string $set, string $color): OpenedPack
    {
        [$pool, $color] = $this->pocket->dailyPacks->pick($set, $color);
        $pack = $this->generator->generate($pool, $color);
        $new = [];
        $this->records->modify($id, function (ArenaRecord $record) use ($id, $pack, &$new): void {
            if ($record->packs < 1) {
                throw new \InvalidArgumentException('You have no packs left to open. Solo battles and goals give more.');
            }
            $new = $this->addPack($id, $pack);
            $record->packs--;
        });

        return new OpenedPack($pack, $new, null, quests: $this->pocket->quests->record($id, 'pack'));
    }

    /** @return array<string, bool> The cards that are new to the player. */
    private function addPack(string $id, Pack $pack): array
    {
        $new = [];
        $this->pocket->inventories->modify($id, function (Inventory $inventory) use ($pack, &$new): void {
            foreach ($pack->counts() as $uuid => $count) {
                if ($inventory->cards->get((string) $uuid) === 0) {
                    $new[$uuid] = true;
                }
                $inventory->cards->add((string) $uuid, $count);
            }
        });

        return $new;
    }

    /**
     * One page of the player's cards, or with `all` of all cards there are.
     *
     * @param array<string, mixed> $request `page`, `set`, `color`, `rarity`, `name`, `all`, and `size` for smaller pages.
     *
     * @return array<string, mixed>
     */
    private function cards(string $id, array $request): array
    {
        $filters = array_filter(array_intersect_key($request, ['set' => 1, 'color' => 1, 'rarity' => 1, 'name' => 1]), is_string(...));
        $owned = $this->pocket->inventories->get($id);
        $looked = $owned;
        $all = (bool) ($request['all'] ?? false);
        if ($all) {
            $set = $this->pocket->pools->find(preg_match('/^[A-Za-z0-9]{2,8}$/', $filters['set'] ?? '') === 1 ? $filters['set'] : FirstSet::CODE);
            $looked = new Inventory($id, new CardCounts(array_map(static fn (array $card): int => 1, $set?->cards() ?? [])));
        }
        $entries = $this->pocket->collection->entries($looked, $filters);
        $used = $this->pocket->deckBuilder->copiesInUse($id);
        $size = max(1, min(self::PAGE, (int) ($request['size'] ?? self::PAGE)));
        $pages = max(1, (int) ceil(count($entries) / $size));
        $page = max(0, min($pages - 1, (int) ($request['page'] ?? 0)));

        return [
            'page' => $page,
            'pages' => $pages,
            'found' => count($entries),
            'have' => count(array_filter($entries, static fn (array $entry): bool => $owned->cards->get($entry['card']['uuid']) > 0)),
            'filters' => $filters + ['all' => $all],
            'cards' => array_map(fn (array $entry): array => $this->cardView($entry['card']) + [
                'count' => $owned->cards->get($entry['card']['uuid']),
                'used' => $used[$entry['card']['uuid']]['count'] ?? 0,
                'buy' => $this->pocket->shop->buyPrice($entry['card']),
                'sell' => $this->pocket->shop->sellPrice($entry['card']),
            ], array_slice($entries, $page * $size, $size)),
        ];
    }

    /** @return array{points: int, cards: int, names: list<string>} */
    private static function receipt(Receipt $receipt): array
    {
        return [
            'points' => $receipt->total,
            'cards' => $receipt->cards(),
            'names' => array_slice(array_map(static fn (array $line): string => $line['card']['name'], $receipt->lines), 0, 5),
        ];
    }

    // ------------------------------------------------------------------
    // Decks
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function deckView(Deck $deck): array
    {
        $owned = $this->pocket->inventories->get($deck->playerId)->cards;
        $pictures = $this->looks->worn($deck->playerId)['pictures'];
        $cards = [];
        foreach ($deck->main as $key => $count) {
            $key = (string) $key;
            $cards[] = $this->cardView(Looks::dress($this->pocket->deckBuilder->cardData($key), $pictures)) + ['copies' => $count, 'count' => BasicLands::isBasic($key) ? null : $owned->get($key)];
        }
        usort($cards, static fn (array $a, array $b): int => [in_array('Land', $a['types'], true) || $a['count'] === null, $a['manaValue'], $a['name']] <=> [in_array('Land', $b['types'], true) || $b['count'] === null, $b['manaValue'], $b['name']]);

        return ['id' => $deck->id, 'name' => $deck->name, 'cards' => $cards, 'problem' => $this->problem($deck)];
    }

    /** What keeps a deck from being played, in one sentence; null when nothing does. */
    private function problem(Deck $deck): ?string
    {
        $problems = $this->pocket->matches->problems($deck, $this->pocket->modes->get('casual'));

        return $problems === [] ? null : self::plain($problems[0]);
    }

    /**
     * Copies of each card, as a screen sends a deck.
     *
     * @param array<string, mixed> $cards
     *
     * @return array<string, int>
     */
    private static function keys(array $cards): array
    {
        $keys = [];
        foreach ($cards as $key => $count) {
            if (! is_int($count) || $count < 0) {
                throw new \InvalidArgumentException('How many of each card?');
            }
            if ($count > 0) {
                $keys[(string) $key] = $count;
            }
        }
        if (array_sum($keys) > self::MOST_CARDS) {
            throw new \InvalidArgumentException('A deck can have '.self::MOST_CARDS.' cards at most.');
        }

        return $keys;
    }

    /** @param array<string, mixed> $cards */
    private function saveDeck(string $id, string $name, string $deck, string $deckName, array $cards): Deck
    {
        $keys = self::keys($cards);
        $saved = $this->writeDeck($id, $deck, $deckName, $keys);
        if ($this->activeDeck($id) === null && $this->problem($saved) === null) {
            $this->pocket->deckBuilder->activate($id, $name, $saved->id);
        }
        $this->count($id, 'deck');

        return $saved;
    }

    /**
     * Writes a new deck, or all of an old one, out of cards the player owns.
     *
     * @param array<string, int> $keys
     */
    private function writeDeck(string $id, string $deck, string $name, array $keys): Deck
    {
        $owned = $this->pocket->inventories->get($id)->cards;
        foreach ($keys as $key => $count) {
            if (! BasicLands::isBasic((string) $key) && $owned->get((string) $key) < $count) {
                throw new \InvalidArgumentException("You own {$owned->get((string) $key)} {$this->pocket->deckBuilder->cardData((string) $key)['name']}, and the deck has {$count}.");
            }
        }
        $deck = $deck === '' ? $this->pocket->deckBuilder->create($id, '', $name, 'casual') : $this->pocket->deckBuilder->rename($id, $deck, $name);

        return $this->pocket->decks->modify($id, $deck->id, static function (Deck $deck) use ($keys): void {
            foreach ($deck->main->toArray() as $key => $count) {
                $deck->main->remove((string) $key, $count);
            }
            foreach ($keys as $key => $count) {
                $deck->main->add((string) $key, $count);
            }
        });
    }

    /**
     * A deck made of the player's best cards, for them to look at and save.
     *
     * @param array<int, mixed> $colors
     *
     * @return array<string, mixed>
     */
    private function autoDeck(string $id, string $name, array $colors): array
    {
        $keys = AutoDeck::build(
            $this->pocket->collection->entries($this->pocket->inventories->get($id)),
            array_values(array_intersect(['W', 'U', 'B', 'R', 'G'], $colors)),
        );

        return ['id' => ''] + $this->deckView(new Deck('new', $id, $name !== '' ? $name : $this->freeName($id, 'New deck'), 'casual', new CardCounts($keys)));
    }

    /**
     * Help with a deck in the player's own words, or with `$asked` what became of the last wish.
     *
     * @param array<string, mixed> $cards The deck they are looking at.
     *
     * @return array<string, mixed>
     */
    private function deckHelp(string $id, string $asked, string $words, array $cards): array
    {
        $helper = $this->help ?? throw new \InvalidArgumentException('Nobody can help with decks here.');
        $owned = [];
        foreach ($this->pocket->inventories->get($id)->cards->toArray() as $key => $count) {
            $card = $this->pocket->pools->card((string) $key);
            if ($card !== null) {
                $owned[(string) $key] = ['count' => $count, 'card' => $card];
            }
        }
        $answer = $asked !== '' ? $helper->look($id, $owned, $asked) : $helper->ask($id, $owned, self::keys($cards), $words);
        if (isset($answer['main'])) {
            $answer['deck'] = ['id' => ''] + $this->deckView(new Deck('new', $id, $answer['name'] === '' ? '' : $this->freeName($id, $answer['name']), 'casual', new CardCounts($answer['main'])));
        }

        return array_diff_key($answer, ['main' => 1, 'name' => 1]);
    }

    private function freeName(string $id, string $name): string
    {
        $taken = array_map(static fn (Deck $deck): string => mb_strtolower($deck->name), $this->pocket->deckBuilder->list($id));
        for ($free = $name, $n = 2; in_array(mb_strtolower($free), $taken, true); $n++) {
            $free = "{$name} {$n}";
        }

        return $free;
    }

    private function activeDeck(string $id): ?Deck
    {
        $deck = $this->pocket->deckBuilder->activeDeckId($id);

        return $deck === null ? null : $this->pocket->decks->find($id, $deck);
    }

    // ------------------------------------------------------------------
    // Games
    // ------------------------------------------------------------------

    /**
     * The deck a player brings to a game, as a seat has it; empty for someone
     * without a deck, who plays the ready-made one.
     *
     * @throws \InvalidArgumentException When the deck they use cannot be played as it is.
     *
     * @return array{}|array{cards: list<array<string, mixed>>, deckName: string, own: true}
     */
    public function seat(string $id): array
    {
        $deck = $this->activeDeck($id);
        if ($deck === null) {
            return [];
        }
        if (($problem = $this->problem($deck)) !== null) {
            throw new \InvalidArgumentException("Your deck {$deck->name} is not ready. {$problem}");
        }

        return ['cards' => $this->copies($deck->main->toArray()), 'deckName' => $deck->name, 'own' => true];
    }

    /**
     * What a player's cards look like in a game, whichever deck it is.
     *
     * @return array{back: string|null, pictures: array<string, string>} See {@see Looks::worn()}.
     */
    public function looks(string $id): array
    {
        return $this->looks->worn($id);
    }

    /**
     * The opponent of a solo battle, as a seat has it.
     *
     * @return array{name: string, cards: list<array<string, mixed>>, deckName: string, life: int, back: string|null}
     */
    public function opponent(string $id, string $stage): array
    {
        [$found, $before] = $this->book->stage($stage) ?? throw new \OutOfBoundsException('There is no such battle.');
        $cleared = $this->records->find($id)?->cleared ?? [];
        if (! isset($cleared[$stage]) && array_diff($before, array_keys($cleared)) !== []) {
            throw new \InvalidArgumentException('Win the battles before this one first.');
        }

        $pictures = $this->looks->pictures($found['lands']);
        $cards = array_map(static fn (array $card): array => Looks::dress($card, $pictures), $this->copies($this->book->deck($found['deck'])));

        return ['name' => $found['name'], 'cards' => $cards, 'deckName' => $found['name'], 'life' => $found['life'], 'back' => $this->looks->picture($found['back'])];
    }

    /**
     * @param array<string, int> $keys
     *
     * @return list<array<string, mixed>> The data of each copy.
     */
    private function copies(array $keys): array
    {
        $cards = [];
        foreach ($keys as $key => $count) {
            array_push($cards, ...array_fill(0, $count, $this->pocket->deckBuilder->cardData((string) $key)));
        }

        return $cards;
    }

    /**
     * Writes down a finished game and pays for it.
     *
     * @param string      $id
     * @param bool|null   $won   Null for a draw.
     * @param int         $turn  The turn it ended on.
     * @param string|null $stage The solo battle it was, or null for a game with another player.
     *
     * @return array{points: int, packs: int, first: bool, done: list<array{label: string, points: int, packs?: int}>, unlocked: list<array{kind: string, id: string, name: string}>}
     */
    public function finished(string $id, ?bool $won, int $turn, ?string $stage): array
    {
        $prize = $stage === null ? null : ($this->book->stage($stage)[0]['prize'] ?? null);
        $first = false;
        $this->records->modify($id, function (ArenaRecord $record) use ($won, $stage, $prize, &$first): void {
            $first = $won === true && $prize !== null && ! isset($record->cleared[$stage]);
            match ($won) {
                true => $record->wins++,
                false => $record->losses++,
                null => $record->draws++,
            };
            if ($first) {
                $record->cleared[$stage] = ($this->clock)();
                $record->packs += $prize['packs'];
            }
        });

        $long = $turn >= $this->book->pay('min_turns');
        $points = $first ? $prize['points'] : 0;
        $pay = match (true) {
            $first || ! $long => 0,
            $stage !== null => $won === true ? $this->book->pay('solo_again') : 0,
            default => $this->book->pay($won === true ? 'win' : 'play'),
        };
        $this->pocket->players->findOrCreate($id);
        $this->pocket->players->modify($id, function (Player $player) use (&$points, $pay): void {
            $player->onDay(gmdate('Y-m-d', ($this->clock)()));
            if ($pay > 0 && $player->rewardedGames < $this->book->pay('paid_per_day')) {
                $player->rewardedGames++;
                $points += $pay;
            }
            $player->points += $points;
        });

        $done = $long || $first ? $this->pocket->quests->record($id, 'game') : [];
        if ($won === true && ($long || $first)) {
            array_push($done, ...$this->pocket->quests->record($id, 'beat'));
        }
        if ($stage === null && $long) {
            array_push($done, ...$this->count($id, 'table'));
        } elseif ($stage !== null && $won === true) {
            array_push($done, ...$this->count($id, 'solo'));
        }

        return ['points' => $points, 'packs' => $first ? $prize['packs'] : 0, 'first' => $first, 'done' => $done, 'unlocked' => $this->looks->unlock($id)];
    }

    /**
     * Counts something towards the goals, and pays for those it reaches.
     *
     * @return list<array{label: string, points: int, packs: int}>
     */
    private function count(string $id, string $event): array
    {
        $done = [];
        $this->records->modify($id, function (ArenaRecord $record) use ($event, &$done): void {
            $record->counts[$event] = ($record->counts[$event] ?? 0) + 1;
            foreach ($this->book->goals() as $goal) {
                if ($goal['event'] === $event && $record->counts[$event] >= $goal['goal'] && ! in_array($goal['id'], $record->goals, true)) {
                    $record->goals[] = $goal['id'];
                    $record->packs += $goal['packs'];
                    $done[] = ['label' => $goal['label'], 'points' => $goal['points'], 'packs' => $goal['packs']];
                }
            }
        });
        if (($points = array_sum(array_column($done, 'points'))) > 0) {
            $this->pocket->players->modify($id, static fn (Player $player) => $player->points += $points);
        }

        return $done;
    }

    /**
     * Puts what someone has under one id with what they have under another:
     * they played with their BYOND key before they linked it to Discord.
     * Cards, points, packs, decks, won battles, card backs and lands go along, once.
     */
    public function merge(string $from, string $into): void
    {
        $record = $this->records->find($from);
        if ($record === null || $record->movedTo !== null) {
            return;
        }
        $moved = null;
        $this->records->modify($from, static function (ArenaRecord $record) use ($into, &$moved): void {
            if ($record->movedTo === null) {
                $moved = clone $record;
                $record->movedTo = $into;
            }
        });
        if ($moved === null) {
            return;
        }

        $this->records->modify($into, static function (ArenaRecord $record) use ($moved): void {
            $record->starter ??= $moved->starter;
            $record->packs += $moved->packs;
            $record->cleared += $moved->cleared;
            $record->goals = array_values(array_unique([...$record->goals, ...$moved->goals]));
            foreach ($moved->counts as $event => $count) {
                $record->counts[$event] = ($record->counts[$event] ?? 0) + $count;
            }
            $record->wins += $moved->wins;
            $record->losses += $moved->losses;
            $record->draws += $moved->draws;
            $record->looks = array_values(array_unique([...$record->looks, ...$moved->looks]));
            $record->fresh = array_values(array_unique([...$record->fresh, ...$moved->fresh]));
            $record->back ??= $moved->back;
            $record->lands += $moved->lands;
        });
        $old = $this->pocket->players->find($from);
        $this->pocket->players->findOrCreate($into, $old?->name ?? '');
        $this->pocket->inventories->addCards($into, $this->pocket->inventories->get($from)->cards->toArray());
        $active = null;
        foreach ($this->pocket->decks->forPlayer($from) as $deck) {
            $new = $this->pocket->decks->create($into, $this->freeName($into, $deck->name), $deck->format);
            $this->pocket->decks->modify($into, $new->id, static function (Deck $copy) use ($deck): void {
                $copy->main->merge($deck->main);
                $copy->side->merge($deck->side);
                $copy->commander = $deck->commander;
            });
            $active = $deck->id === $old?->activeDeckId ? $new->id : $active;
        }
        $this->pocket->players->modify($into, static function (Player $player) use ($old, $active): void {
            $player->points += $old?->points ?? 0;
            $player->activeDeckId ??= $active;
            $player->lastDailyPackAt = max($player->lastDailyPackAt, $old?->lastDailyPackAt);
        });
    }
}
