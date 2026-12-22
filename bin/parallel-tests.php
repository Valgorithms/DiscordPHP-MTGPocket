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
 * The whole PHPUnit suite, one process per test file and several at a time.
 *
 *   php bin/parallel-tests.php        four at a time
 *   php bin/parallel-tests.php 8      eight at a time
 *
 * Prints only what failed, then the total. Exits with 1 when anything did.
 */

$root = dirname(__DIR__);
$jobs = max(1, (int) ($argv[1] ?? 4));
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/tests', FilesystemIterator::SKIP_DOTS)) as $file) {
    if (str_ends_with($file->getFilename(), 'Test.php')) {
        $files[$file->getPathname()] = $file->getSize();
    }
}
// The large ones first, so none is left running alone at the end.
asort($files);
$waiting = array_keys($files);
$running = [];
[$tests, $failed] = [0, 0];
while ($waiting !== [] || $running !== []) {
    while ($waiting !== [] && count($running) < $jobs) {
        $file = array_pop($waiting);
        $output = tempnam(sys_get_temp_dir(), 'tests');
        $process = proc_open([PHP_BINARY, $root.'/vendor/bin/phpunit', '--configuration', $root.'/phpunit.xml', '--no-coverage', $file], [STDIN, ['file', $output, 'w'], ['file', $output, 'a']], $pipes, $root);
        $running[$file] = [$process, $output];
    }
    foreach ($running as $file => [$process, $output]) {
        $status = proc_get_status($process);
        if ($status['running']) {
            continue;
        }
        proc_close($process);
        unset($running[$file]);
        $text = (string) file_get_contents($output);
        unlink($output);
        $tests += preg_match('/^(?:OK \(|Tests: )(\d+)/m', $text, $count) ? (int) $count[1] : 0;
        if ($status['exitcode'] !== 0) {
            $failed++;
            echo $file, "\n", $text, "\n";
        }
    }
    usleep(10000);
}
printf("%d tests in %d files; %s.\n", $tests, count($files), $failed === 0 ? 'all passed' : "{$failed} files failed");
exit($failed === 0 ? 0 : 1);
