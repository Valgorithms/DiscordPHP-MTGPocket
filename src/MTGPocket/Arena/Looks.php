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
use MTGPocket\Models\Player;
use MTGPocket\Pocket;

/**
 * How a player's cards look: the back of all of them, and the pictures of
 * their basic lands. Players unlock more of both and choose among them, see
 * `config/looks.php`. Everyone at a table sees what each player chose.
 */
final class Looks
{
    public const string BACK = 'back';
    public const string LANDS = 'lands';

    private const array COLORS = ['W' => 'white', 'U' => 'blue', 'B' => 'black', 'R' => 'red', 'G' => 'green'];

    public function __construct(
        private readonly Pocket $pocket,
        private readonly ArenaBook $book,
        private readonly ArenaRecords $records,
    ) {
    }

    /**
     * Unlocks what the player has reached by now.
     *
     * @return list<array{kind: string, id: string, name: string}> What is new.
     */
    public function unlock(string $id): array
    {
        $record = $this->records->find($id) ?? new ArenaRecord($id);
        $new = [];
        foreach ($this->book->looks() as $key => $look) {
            if (! self::has($record, $key, $look) && ! isset($look['unlock']['points'])) {
                [$progress, $goal] = $this->progress($record, $look['unlock']);
                if ($progress >= $goal) {
                    $new[$key] = ['kind' => $look['kind'], 'id' => $look['id'], 'name' => $look['name']];
                }
            }
        }
        if ($new !== []) {
            $this->records->modify($id, static function (ArenaRecord $record) use ($new): void {
                $record->looks = array_values(array_unique([...$record->looks, ...array_keys($new)]));
                $record->fresh = array_values(array_unique([...$record->fresh, ...array_keys($new)]));
            });
        }

        return array_values($new);
    }

    /**
     * All there is, what the player has of it and how to get the rest. Nothing is new to them any more after this.
     *
     * @return array{back: string, lands: array<string, string>, looks: list<array{kind: string, id: string, name: string, owned: bool, isNew: bool, how: string, progress: int, goal: int, price: int, picture: string|null, pictures: array<string, string>}>} `lands` is land name => id.
     */
    public function view(string $id): array
    {
        $record = $this->records->find($id) ?? new ArenaRecord($id);
        $looks = [];
        foreach ($this->book->looks() as $key => $look) {
            $owned = self::has($record, $key, $look);
            [$progress, $goal] = $owned ? [0, 0] : $this->progress($record, $look['unlock']);
            $looks[] = [
                'kind' => $look['kind'],
                'id' => $look['id'],
                'name' => $look['name'],
                'owned' => $owned,
                'isNew' => in_array($key, $record->fresh, true),
                'how' => $this->how($look['unlock']),
                'progress' => min($progress, $goal),
                'goal' => $goal,
                'price' => (int) ($look['unlock']['points'] ?? 0),
                'picture' => $look['picture'],
                'pictures' => $look['kind'] === self::LANDS ? $look['pictures'] + array_diff_key(BasicLands::PICTURES, ['Wastes' => '']) : [],
            ];
        }
        if ($record->fresh !== []) {
            $this->records->modify($id, static function (ArenaRecord $record): void {
                $record->fresh = [];
            });
        }

        return ['back' => $this->back($record), 'lands' => $this->lands($record), 'looks' => $looks];
    }

    /**
     * What a player unlocks by winning every battle of a chapter.
     *
     * @return list<array{kind: string, id: string, name: string}>
     */
    public function ofChapter(string $chapter): array
    {
        $looks = array_filter($this->book->looks(), static fn (array $look): bool => ($look['unlock']['chapter'] ?? null) === $chapter);

        return array_map(static fn (array $look): array => ['kind' => $look['kind'], 'id' => $look['id'], 'name' => $look['name']], array_values($looks));
    }

    /** How many things the player unlocked and has not looked at yet. */
    public function fresh(string $id): int
    {
        return count($this->records->find($id)?->fresh ?? []);
    }

    /**
     * What a player's cards look like in a game.
     *
     * @return array{back: string|null, pictures: array<string, string>} `back` is the Scryfall id of the back, `pictures` is land name => scryfallId, for {@see dress()}.
     */
    public function worn(string $id): array
    {
        $record = $this->records->find($id) ?? new ArenaRecord($id);
        $pictures = [];
        foreach ($this->lands($record) as $land => $look) {
            $pictures[$land] = $this->pictures($look)[$land] ?? BasicLands::PICTURES[$land];
        }

        return ['back' => $this->picture($this->back($record)), 'pictures' => $pictures];
    }

    /** The Scryfall id of a card back. */
    public function picture(?string $back): ?string
    {
        return $this->book->looks()[self::BACK.":{$back}"]['picture'] ?? null;
    }

    /**
     * The pictures of one set of lands.
     *
     * @return array<string, string> Land name => scryfallId; empty for the lands everyone has.
     */
    public function pictures(?string $look): array
    {
        return $this->book->looks()[self::LANDS.":{$look}"]['pictures'] ?? [];
    }

    /**
     * A card with the picture its player chose, when it is a basic land.
     *
     * @param array<string, mixed>  $card
     * @param array<string, string> $pictures Land name => scryfallId.
     *
     * @return array<string, mixed>
     */
    public static function dress(array $card, array $pictures): array
    {
        return BasicLands::isBasic((string) ($card['uuid'] ?? '')) && isset($pictures[$card['name'] ?? '']) ? ['scryfallId' => $pictures[$card['name']]] + $card : $card;
    }

    /** Buys what costs points. */
    public function buy(string $id, string $key): void
    {
        $look = $this->find($key);
        $price = (int) ($look['unlock']['points'] ?? 0);
        if ($price < 1) {
            throw new \InvalidArgumentException("{$look['name']} cannot be bought. {$this->how($look['unlock'])}");
        }
        $this->pocket->players->modify($id, function (Player $player) use ($id, $key, $look, $price): void {
            if ($player->points < $price) {
                throw new \InvalidArgumentException(sprintf('%s costs %s points and you have %s.', $look['name'], number_format($price), number_format($player->points)));
            }
            $this->records->modify($id, static function (ArenaRecord $record) use ($key, $look): void {
                if (self::has($record, $key, $look)) {
                    throw new \InvalidArgumentException("You have {$look['name']} already.");
                }
                $record->looks[] = $key;
            });
            $player->points -= $price;
        });
    }

    /** Puts a back on all of the player's cards. */
    public function useBack(string $id, string $back): void
    {
        $this->records->modify($id, function (ArenaRecord $record) use ($back): void {
            $this->check($record, self::BACK.":{$back}");
            $record->back = $back;
        });
    }

    /**
     * Gives the player's basic lands other pictures.
     *
     * @param string $land The land to change, or nothing for all of them.
     */
    public function useLands(string $id, string $pictures, string $land): void
    {
        $lands = $land === '' ? self::landNames() : array_intersect(self::landNames(), [$land]);
        if ($lands === []) {
            throw new \InvalidArgumentException('Which land?');
        }
        $this->records->modify($id, function (ArenaRecord $record) use ($pictures, $lands): void {
            $this->check($record, self::LANDS.":{$pictures}");
            foreach ($lands as $name) {
                $record->lands[$name] = $pictures;
            }
        });
    }

    /** @return list<string> The basic lands that have pictures to choose. */
    private static function landNames(): array
    {
        return array_keys(array_diff_key(BasicLands::NAMES, ['Wastes' => '']));
    }

    /** The back a player chose, or the one everyone has. */
    private function back(ArenaRecord $record): string
    {
        $looks = $this->book->looks();

        return isset($looks[self::BACK.":{$record->back}"]) ? (string) $record->back : $this->first(self::BACK);
    }

    /** @return array<string, string> Land name => the id of its pictures. */
    private function lands(ArenaRecord $record): array
    {
        $looks = $this->book->looks();
        $lands = [];
        foreach (self::landNames() as $name) {
            $chosen = $record->lands[$name] ?? '';
            $lands[$name] = isset($looks[self::LANDS.":{$chosen}"]) ? $chosen : $this->first(self::LANDS);
        }

        return $lands;
    }

    /** The id of what everyone starts with. */
    private function first(string $kind): string
    {
        foreach ($this->book->looks() as $look) {
            if ($look['kind'] === $kind) {
                return $look['id'];
            }
        }

        return '';
    }

    /** @return array<string, mixed> */
    private function find(string $key): array
    {
        return $this->book->looks()[$key] ?? throw new \InvalidArgumentException('There is no such card back or land.');
    }

    /** Refuses what the player has not unlocked. */
    private function check(ArenaRecord $record, string $key): void
    {
        $look = $this->find($key);
        if (! self::has($record, $key, $look)) {
            throw new \InvalidArgumentException("You have not unlocked {$look['name']} yet. {$this->how($look['unlock'])}");
        }
    }

    /** @param array<string, mixed> $look */
    private static function has(ArenaRecord $record, string $key, array $look): bool
    {
        return $look['unlock'] === [] || in_array($key, $record->looks, true);
    }

    /**
     * How far a player is on the way to something.
     *
     * @param array<string, int|string> $unlock
     *
     * @return array{0: int, 1: int} And how far it is; both 0 for what is bought.
     */
    private function progress(ArenaRecord $record, array $unlock): array
    {
        $by = (string) array_key_first($unlock);
        if ($by === 'chapter') {
            $battles = $this->battles((string) $unlock['chapter']);

            return [count(array_intersect($battles, array_keys($record->cleared))), count($battles)];
        }
        $goal = (int) ($unlock[$by] ?? 0);

        return match ($by) {
            'pack', 'solo', 'table' => [$record->counts[$by] ?? 0, $goal],
            'wins' => [$record->wins, $goal],
            'kinds' => [$this->kinds($record->id, (string) ($unlock['color'] ?? '')), $goal],
            default => [0, 0],
        };
    }

    /** @return list<string> The ids of a chapter's solo battles. */
    private function battles(string $chapter): array
    {
        foreach ($this->book->chapters() as $one) {
            if ($one['name'] === $chapter) {
                return array_column($one['stages'], 'id');
            }
        }

        throw new \OutOfBoundsException("There is no chapter called {$chapter}.");
    }

    /** How many different cards a player has, of one color or of all. */
    private function kinds(string $id, string $color): int
    {
        $cards = $this->pocket->inventories->get($id)->cards;
        if ($color === '') {
            return $cards->count();
        }
        $kinds = 0;
        foreach ($cards->toArray() as $key => $count) {
            $kinds += in_array($color, $this->pocket->pools->card((string) $key)['colors'] ?? [], true) ? 1 : 0;
        }

        return $kinds;
    }

    /**
     * How something is unlocked, in one sentence; empty for what everyone has.
     *
     * @param array<string, int|string> $unlock
     */
    private function how(array $unlock): string
    {
        $by = (string) array_key_first($unlock);
        $goal = is_int($unlock[$by] ?? null) ? number_format($unlock[$by]) : '';

        return match ($by) {
            'chapter' => "Win every solo battle of {$unlock['chapter']}.",
            'pack' => "Open {$goal} packs.",
            'solo' => "Win {$goal} solo battles.",
            'table' => "Play {$goal} games with other players.",
            'wins' => "Win {$goal} games.",
            'kinds' => "Collect {$goal} different ".(isset($unlock['color']) ? self::COLORS[$unlock['color']].' ' : '').'cards.',
            'points' => "Costs {$goal} points.",
            default => '',
        };
    }
}
