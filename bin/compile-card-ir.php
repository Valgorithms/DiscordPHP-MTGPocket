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
 * Offline / build-time Card IR compiler CLI.
 *
 * Usage:
 *   php bin/compile-card-ir.php --input=<pool.json|pools_dir> --output=<bundle.json|ir.sqlite> [--overrides=config/card-ir-overrides.php]
 */

use MTGPocket\Game\IR\CardIrCompiler;
use MTGPocket\Game\IR\CardIrStore;

require __DIR__.'/../vendor/autoload.php';

$opts = getopt('', ['input:', 'output:', 'overrides::']);
$input = is_string($opts['input'] ?? null) ? $opts['input'] : '';
$output = is_string($opts['output'] ?? null) ? $opts['output'] : '';
$overridesPath = is_string($opts['overrides'] ?? null) ? $opts['overrides'] : null;

if ($input === '' || $output === '') {
    fwrite(STDERR, "Usage: php bin/compile-card-ir.php --input=<pool.json|pools_dir> --output=<bundle.json|ir.sqlite> [--overrides=path]\n");
    exit(2);
}

$overrides = null;
if ($overridesPath !== null) {
    if (! is_file($overridesPath)) {
        fwrite(STDERR, "Overrides file not found: {$overridesPath}\n");
        exit(2);
    }
    $loaded = require $overridesPath;
    $overrides = is_array($loaded) ? $loaded : [];
}

$files = is_dir($input) ? glob(rtrim($input, '/\\').'/*.json') : [$input];
if (! is_array($files) || $files === []) {
    fwrite(STDERR, "No input JSON files found at {$input}\n");
    exit(1);
}

$cards = [];
foreach ($files as $file) {
    $data = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $list = is_array($data['cards'] ?? null) ? $data['cards'] : (is_array($data) ? $data : []);
    foreach ($list as $card) {
        if (is_array($card) && isset($card['name'])) {
            $cards[] = $card;
        }
    }
}

$compiler = new CardIrCompiler($overrides);
$store = str_ends_with(strtolower($output), '.sqlite') || str_ends_with(strtolower($output), '.db')
    ? CardIrStore::sqlite($output, $compiler)
    : CardIrStore::json($output, $compiler);

$result = $compiler->compileBatch($cards);
foreach ($result['compiled'] as $ir) {
    $store->put($ir);
}
$store->flush();

echo json_encode([
    'output' => $output,
    'total' => $result['total'],
    'compiled' => count($result['compiled']),
    'fullyCompiled' => $result['fullyCompiled'],
    'overridden' => $result['overridden'],
    'errorCount' => count($result['errors']),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;

exit($result['errors'] === [] ? 0 : 1);
