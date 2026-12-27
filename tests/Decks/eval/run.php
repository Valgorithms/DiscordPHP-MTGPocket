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
 * How well deck help understands players, with the AI and with the words alone.
 *
 *   php tests/Decks/eval/run.php                                   the words alone, no AI needed
 *   php tests/Decks/eval/run.php --ollama http://host:11434 --model NAME [--questions] [--from 0 --to 99]
 *   php tests/Decks/eval/run.php --wishes more-wishes.json ...     other wishes, which the reading was not written for
 *   php tests/Decks/eval/run.php --ollama ... --model NAME --picks what decks the AI makes when it picks the cards itself
 *
 * It uses the cards of the set that comes with the game and plays with nobody's
 * real cards or words. `--questions` also prints the AI's answers to the questions,
 * what was left of them after checking, and which sentences were dropped.
 */

use MTGPocket\Arena\FirstSet;
use MTGPocket\Decks\DeckAdvisor;
use MTGPocket\Decks\DeckWish;

require __DIR__.'/../../../vendor/autoload.php';
ini_set('memory_limit', '-1');

$options = getopt('', ['ollama:', 'model:', 'questions', 'from:', 'to:', 'wishes:', 'picks']);
$pool = json_decode((string) file_get_contents(FirstSet::FILE), true)['cards'];
$random = new Random\Randomizer(new Random\Engine\Mt19937(7));
$owned = [];
for ($i = 0; $i < 260; $i++) {
    $card = $pool[array_keys($pool)[$random->getInt(0, count($pool) - 1)]];
    $owned[$card['uuid']] ??= ['count' => 0, 'card' => $card];
    $owned[$card['uuid']]['count']++;
}
foreach ($pool as $card) {
    if (in_array($card['name'], ['Krenko, Mob Boss', 'Shivan Dragon', 'Llanowar Elves', 'Serra Angel'], true)) {
        $owned[$card['uuid']] ??= ['count' => 1, 'card' => $card];
    }
}
$advisor = new DeckAdvisor($owned);
$open = $advisor->build(new DeckWish('', colors: ['G', 'W'], with: ['Llanowar Elves']))['main'];

$ask = static function (array $messages, ?array $schema, int $tokens) use ($options): string {
    $body = ['model' => $options['model'] ?? 'qwen3:8b', 'stream' => false, 'think' => false, 'messages' => $messages, 'keep_alive' => '30m', 'options' => ['temperature' => 0, 'num_ctx' => 8192, 'num_predict' => $tokens]];
    $body += $schema === null ? [] : ['format' => $schema];
    $answer = file_get_contents(rtrim($options['ollama'], '/').'/api/chat', false, stream_context_create(['http' => [
        'method' => 'POST', 'header' => 'Content-Type: application/json', 'content' => json_encode($body), 'timeout' => 900,
    ]]));

    return (string) (json_decode((string) $answer, true)['message']['content'] ?? '');
};
/** @return list<string> What is wrong with the reading. */
$wrong = static function (array $case, DeckWish $wish): array {
    $wrong = in_array($wish->task, (array) $case['task'], true) ? [] : ["task {$wish->task}"];
    if ($wish->task === DeckWish::QUESTION) {
        return $wrong; // The rest is not used for a question.
    }
    $same = static fn (array $a, array $b): bool => array_diff($a, $b) === [] && array_diff($b, $a) === [];
    foreach (['colors', 'barred', 'with', 'without'] as $key) {
        if (isset($case[$key]) && ! $same($case[$key], $wish->{$key})) {
            $wrong[] = "{$key} ".json_encode($wish->{$key});
        }
    }
    if (isset($case['style']) && ! in_array($wish->style, $case['style'], true)) {
        $wrong[] = 'style '.($wish->style ?? 'none');
    }
    // `any`: one of them will do.
    if (isset($case['themes']) && (isset($case['any']) ? array_intersect($case['themes'], $wish->themes) === [] : ! $same($case['themes'], $wish->themes))) {
        $wrong[] = 'themes '.json_encode($wish->themes);
    }

    return $wrong;
};

$cases = array_slice(json_decode((string) file_get_contents(__DIR__.'/'.basename($options['wishes'] ?? 'wishes.json')), true), (int) ($options['from'] ?? 0), ((int) ($options['to'] ?? 999)) - (int) ($options['from'] ?? 0));
if (isset($options['picks'], $options['ollama'])) {
    $lines = $counts = [];
    foreach ($owned as ['count' => $count, 'card' => $card]) {
        $counts[$card['name']] = min(4, $count);
        $lines[] = "{$count}x {$card['name']} | ".($card['manaCost'] ?? '').' | '.($card['type'] ?? '');
    }
    $legal = $asked = 0;
    foreach (array_filter($cases, static fn (array $case): bool => $case['task'] === 'build' && ! ($case['open'] ?? false)) as $case) {
        $asked++;
        $text = $ask([
            ['role' => 'system', 'content' => "You build Magic: The Gathering decks. A deck has at least 40 cards, about 17 of them lands. Use only cards the player owns, never more copies than they own and at most 4 of each. Basic lands (Plains, Island, Swamp, Mountain, Forest) are free.\nThe player owns:\n".implode("\n", $lines)],
            ['role' => 'user', 'content' => $case['say']],
        ], ['type' => 'object', 'properties' => ['cards' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'count' => ['type' => 'integer']], 'required' => ['name', 'count']]]], 'required' => ['cards']], 1500);
        $size = $lands = 0;
        $faults = $picked = [];
        foreach (json_decode($text, true)['cards'] ?? [] as ['name' => $name, 'count' => $count]) {
            $size += $count;
            $picked[$name] = ($picked[$name] ?? 0) + $count;
            $lands += in_array($name, ['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'], true) ? $count : 0;
        }
        foreach ($picked as $name => $count) {
            if (in_array($name, ['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'], true)) {
                continue;
            }
            isset($counts[$name]) ? ($count > $counts[$name] && $faults[] = "{$count}x {$name}, may have {$counts[$name]}") : $faults[] = "{$name} is not owned";
        }
        $size < 40 && $faults[] = "only {$size} cards";
        $legal += $faults === [] ? 1 : 0;
        printf("%-60s %d cards, %d basic lands: %s\n", $case['say'], $size, $lands, implode('; ', array_slice($faults, 0, 4)) ?: 'can be played');
    }
    echo "{$asked} decks picked by the AI, {$legal} can be played\n";
    exit;
}

$right = ['words' => 0, 'ai' => 0];
foreach ($cases as $case) {
    $begun = $case['open'] ?? false;
    $read = static fn (?array $answer): DeckWish => DeckWish::read($case['say'], $advisor->names(), $advisor->types(), $begun, $answer);
    $alone = $wrong($case, $read(null));
    $right['words'] += $alone === [] ? 1 : 0;
    $line = sprintf('%-66s words: %-34s', $case['say'], implode(', ', $alone) ?: 'ok');
    $wish = $read(null);
    if (isset($options['ollama'])) {
        $form = DeckWish::form($case['say'], $advisor->types(), $begun);
        $filled = json_decode($text = $ask($form['messages'], $form['schema'], 160), true);
        $wish = $read(is_array($filled) ? $filled : null);
        $with = $wrong($case, $wish);
        $right['ai'] += $with === [] ? 1 : 0;
        $line .= ' AI: '.(implode(', ', $with) ?: 'ok').(is_array($filled) ? '' : ' UNREADABLE '.$text);
    }
    echo $line, "\n";
    if (isset($options['questions'], $options['ollama']) && $wish->task === DeckWish::QUESTION) {
        $answer = $ask($advisor->question($begun ? $open : [], $wish), null, 260);
        $kept = $advisor->checked($answer);
        echo "    Q: {$case['say']}\n    A: ", str_replace("\n", "\n       ", $kept), "\n", $kept === trim($answer) ? '' : "    BEFORE CHECKING: {$answer}\n";
    }
}
printf("%d wishes, right with the words alone: %d%s\n", count($cases), $right['words'], isset($options['ollama']) ? ", with the AI: {$right['ai']}" : '');
