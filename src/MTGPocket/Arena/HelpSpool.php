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

/**
 * Asks Civ13's Ask for Help service, which runs the AI, through a folder that
 * both can see (Civ13's docs/player-help.md, "Asking from the card game").
 *
 * A request is two small files, and the answer is a third. Nothing here waits:
 * whoever asked looks for the answer again later. Without a folder, or without a
 * service that answers there, {@see ready()} says so and the game does without.
 */
final class HelpSpool
{
    private const int SLOTS = 8;

    /** Seconds after which a service that wrote no sign of life is gone. */
    private const int FRESH = 15;

    /** What the service reads and writes at most. */
    private const int REQUEST_BYTES = 16_384;
    private const int RESPONSE_BYTES = 65_536;

    private const int LONGEST_WAIT = 600;

    /** @var array<int, array{id: string, until: int}> What is asked for in each slot. */
    private array $asked = [];

    private readonly string $salt;

    /** @param \Closure(): int $clock */
    public function __construct(private readonly string $folder, private readonly \Closure $clock)
    {
        $this->salt = bin2hex(random_bytes(16)); // The service never learns who asks.
    }

    public function ready(): bool
    {
        return $this->health() !== null;
    }

    /**
     * Asks for something.
     *
     * @param string               $player Who asks; the service limits each player by itself.
     * @param string               $words  What they typed, 500 bytes at most.
     * @param array<string, mixed> $ask    `messages`, and `schema` and `num_predict` when wanted.
     *
     * @return string|null What to look for with {@see answer()}; null when it cannot be asked now.
     */
    public function ask(string $player, string $words, array $ask): ?string
    {
        $health = $this->health();
        $now = ($this->clock)();
        foreach ($this->asked as $slot => $one) {
            if ($now > $one['until']) {
                $this->clear($slot); // Whoever asked went away.
            }
        }
        $slot = array_find(range(1, self::SLOTS), fn (int $slot): bool => ! isset($this->asked[$slot]));
        if ($health === null || $slot === null) {
            return null;
        }
        $id = $now.'-'.random_int(1, 999_999_999).'-'.$slot;
        $request = json_encode([
            'id' => $id,
            'account' => md5($this->salt.':'.$player),
            'question' => $words,
            'card_help' => $ask,
        ], JSON_INVALID_UTF8_SUBSTITUTE);
        if ($request === false || strlen($request) > self::REQUEST_BYTES) {
            return null;
        }
        $this->clear($slot);
        // The service looks for the second file, so the first is whole by then.
        if (! $this->write("{$slot}.request.json", $request) || ! $this->write("{$slot}.ready", $id)) {
            $this->clear($slot);

            return null;
        }
        $this->asked[$slot] = ['id' => $id, 'until' => $now + $health];

        return $id;
    }

    /**
     * What became of a request.
     *
     * @return array{status: string, answer?: string, retry_seconds?: int} `status` is `waiting`, `ok`, or why there is no answer.
     */
    public function answer(string $id): array
    {
        $slot = array_find_key($this->asked, static fn (array $one): bool => $one['id'] === $id);
        if ($slot === null) {
            return ['status' => 'unavailable'];
        }
        $response = $this->read("{$slot}.response.json", self::RESPONSE_BYTES);
        if (($response['id'] ?? null) !== $id) {
            if (($this->clock)() <= $this->asked[$slot]['until'] && $this->ready()) {
                return ['status' => 'waiting'];
            }
            $this->clear($slot);

            return ['status' => 'unavailable'];
        }
        $this->clear($slot);
        $answer = $response['answer'] ?? null;
        if (($response['status'] ?? null) === 'ok' && is_string($answer)) {
            return ['status' => 'ok', 'answer' => $answer];
        }
        $retry = $response['retry_seconds'] ?? null;

        return ['status' => is_string($response['status'] ?? null) && $response['status'] !== 'ok' ? $response['status'] : 'unavailable'] + (is_int($retry) ? ['retry_seconds' => $retry] : []);
    }

    /** Takes a request back. */
    public function drop(string $id): void
    {
        $slot = array_find_key($this->asked, static fn (array $one): bool => $one['id'] === $id);
        if ($slot !== null) {
            $this->clear($slot);
        }
    }

    /** How many seconds an answer may take, or null when nobody answers here. */
    private function health(): ?int
    {
        $file = $this->folder.'/health.json';
        clearstatcache(true, $file);
        $written = @filemtime($file);
        if ($written === false || ($this->clock)() - $written > self::FRESH) {
            return null;
        }
        $health = $this->read('health.json', 4096);
        if (($health['enabled'] ?? null) !== true || ($health['card_help'] ?? null) !== 1) {
            return null;
        }
        $wait = $health['request_timeout_seconds'] ?? null;

        return is_int($wait) && $wait > 0 ? min(self::LONGEST_WAIT, $wait) : 120;
    }

    /** @return array<string, mixed> Empty when there is nothing to read yet. */
    private function read(string $name, int $most): array
    {
        $text = @file_get_contents($this->folder.'/'.$name, false, null, 0, $most + 1);
        $data = is_string($text) && strlen($text) <= $most ? json_decode($text, true) : null;

        return is_array($data) ? $data : [];
    }

    private function write(string $name, string $text): bool
    {
        $file = $this->folder.'/'.$name;

        return @file_put_contents($file.'.new', $text) === strlen($text) && @rename($file.'.new', $file);
    }

    private function clear(int $slot): void
    {
        // The second file first, so that the service never finds half a request.
        foreach (["{$slot}.ready", "{$slot}.request.json", "{$slot}.response.json"] as $name) {
            @unlink($this->folder.'/'.$name);
        }
        unset($this->asked[$slot]);
    }
}
