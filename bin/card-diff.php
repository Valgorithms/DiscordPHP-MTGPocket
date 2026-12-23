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

/*
 * What a change to the rules-text parser does to every real card.
 *
 *   php bin/card-diff.php AtomicCards.json.gz before.json    first run: saves how each card reads now
 *   php bin/card-diff.php AtomicCards.json.gz before.json    later runs: compares with that
 *   php bin/card-diff.php AtomicCards.json.gz before.json 9999    the same, naming more than 25 cards of each kind
 *
 * AtomicCards.json.gz is from https://mtgjson.com/api/v5/; this script downloads
 * nothing. Exits with 1 when any card reads less than before. Reading a card is
 * not proof that it plays correctly.
 */

use MTGPocket\Cards\AtomicCards;
use MTGPocket\Game\CardDefinition;

require __DIR__.'/../vendor/autoload.php';
ini_set('memory_limit', '-1');

const JOBS = 4;

/** Everything the parser found, on every face; a property a card does not use says nothing, so a new one changes no card. */
function found(CardDefinition $definition): array
{
    $found = array_filter(get_object_vars($definition), fn (mixed $value) => $value !== null && $value !== []);
    unset($found['card']);

    return array_map(fn (mixed $value) => $value instanceof CardDefinition ? found($value) : $value, $found);
}

// One of the workers: `--part 2 cards.jsonl out.json`.
if (($argv[1] ?? '') === '--part') {
    $read = [];
    foreach (new SplFileObject($argv[3]) as $n => $line) {
        if ($n % JOBS !== (int) $argv[2] || trim($line) === '') {
            continue;
        }
        [$modern, $card] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        try {
            $definition = new CardDefinition($card);
            $found = found($definition);
            $read[$card['name']] = [$modern, md5(serialize($found)), count($definition->unsupported)];
        } catch (Throwable $error) {
            $read[$card['name']] = [$modern, $error::class.': '.$error->getMessage(), 999];
        }
    }
    file_put_contents($argv[4], json_encode($read, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    exit(0);
}

if ($argc < 3 || $argc > 4 || ! is_file($argv[1])) {
    fwrite(STDERR, "Usage: php bin/card-diff.php AtomicCards.json.gz SNAPSHOT [NAMES]\n");
    exit(2);
}
[, $source, $snapshot] = $argv;

// Decoding the build takes longer than reading the cards, so the cards are kept beside it, until what is taken of them changes.
$cards = $source.'.cards.jsonl';
if (! is_file($cards) || filemtime($cards) < max(filemtime($source), filemtime(__DIR__.'/../src/MTGPocket/Cards/AtomicCards.php'))) {
    $build = json_decode(file_get_contents((str_ends_with($source, '.gz') ? 'compress.zlib://' : '').$source), true, flags: JSON_THROW_ON_ERROR)['data'];
    $out = fopen($cards.'.new', 'w');
    foreach ($build as $name => $faces) {
        if (($faces[0]['legalities'] ?? []) !== []) {
            // What a card melds into is listed under its own name.
            if (($faces[0]['layout'] ?? '') === 'meld' && str_contains((string) $name, ' // ')) {
                $faces[1] ??= $build[explode(' // ', (string) $name)[1]][0] ?? null;
            }
            fwrite($out, json_encode([isset($faces[0]['legalities']['modern']), AtomicCards::card((string) $name, $faces)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
        }
    }
    fclose($out);
    rename($cards.'.new', $cards);
    unset($build);
}

$workers = [];
for ($part = 0; $part < JOBS; $part++) {
    $file = tempnam(sys_get_temp_dir(), 'card-diff');
    $workers[$file] = proc_open([PHP_BINARY, __FILE__, '--part', (string) $part, $cards, $file], [STDIN, STDOUT, STDERR], $pipes);
}
$now = [];
$failed = false;
foreach ($workers as $file => $worker) {
    $failed = proc_close($worker) !== 0 || $failed;
    $now += json_decode((string) file_get_contents($file), true) ?? [];
    unlink($file);
}
if ($failed) {
    fwrite(STDERR, "A worker failed.\n");
    exit(2);
}

$share = function (string $of, array $read): void {
    $whole = count(array_filter($read, fn (array $card) => $card[2] === 0));
    printf("%s: %s of %s cards read whole (%.1f%%)\n", $of, number_format($whole), number_format(count($read)), 100 * $whole / max(1, count($read)));
};
$share('Modern', array_filter($now, fn (array $card) => $card[0]));
$share('All', $now);
if (! is_file($snapshot)) {
    file_put_contents($snapshot, json_encode($now, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    echo "Saved to {$snapshot}.\n";
    exit(0);
}

$before = json_decode(file_get_contents($snapshot), true, flags: JSON_THROW_ON_ERROR);
$both = array_intersect_key($now, $before);
$most = (int) ($argv[3] ?? 25);
$list = function (string $what, array $names) use ($most): void {
    printf("%s: %d%s\n", $what, count($names), $names === [] ? '' : '  '.implode(' | ', array_slice($names, 0, $most)));
};
$list('Newly read whole', array_keys(array_filter($both, fn (array $card, string $name) => $card[2] === 0 && $before[$name][2] > 0, ARRAY_FILTER_USE_BOTH)));
$list('Read whole before, but differently', array_keys(array_filter($both, fn (array $card, string $name) => $before[$name][2] === 0 && $card[2] === 0 && $card[1] !== $before[$name][1], ARRAY_FILTER_USE_BOTH)));
$list('Read less than before', $worse = array_keys(array_filter($both, fn (array $card, string $name) => $card[2] > $before[$name][2], ARRAY_FILTER_USE_BOTH)));
exit($worse === [] ? 0 : 1);
