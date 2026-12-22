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

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\TextParser;
use PHPUnit\Framework\TestCase;

/** @covers \MTGPocket\Game\TriggerText */
final class TriggerTextTest extends TestCase
{
    private const array OPTIONS = ['not', 'extra', 'number', 'subtype', 'on', 'whole', 'itself', 'player', 'reword'];

    public function testEveryRowCanBeRead(): void
    {
        foreach (self::table('TRIGGERS') as $row) {
            [$pattern, $event, $options] = $row + [2 => []];
            $this->assertNotFalse(@preg_match($pattern, ''), $pattern);
            $this->assertSame([], array_diff(array_keys($options), self::OPTIONS), $pattern);
            if (is_string($event) && str_starts_with($event, 'read')) {
                $this->assertTrue(method_exists(TextParser::class, $event), "{$pattern} names the missing method {$event}().");
            } elseif ($event === '') {
                $this->assertNotEmpty($options['whole'] ?? [], $pattern);
            }
        }
        foreach ([...array_column(self::table('FIXED'), 0), ...array_keys(self::table('REWORDINGS'))] as $pattern) {
            $this->assertNotFalse(@preg_match($pattern, ''), $pattern);
        }
    }

    /** A trigger waiting for an event nothing announces would be shown as read and never happen. */
    public function testTheEngineAnnouncesEveryEventARowWaitsFor(): void
    {
        $engine = '';
        foreach ([...glob(__DIR__.'/../../src/MTGPocket/Game/*.php'), ...glob(__DIR__.'/../../src/MTGPocket/Game/Effects/*.php')] as $file) {
            $engine .= in_array(basename($file), ['TextParser.php', 'TriggerText.php', 'EventText.php'], true) ? '' : file_get_contents($file);
        }
        $events = [...array_values(self::table('OWN_EVENTS')), ...array_values(self::table('CASTS')), ...array_values(self::table('CASTER_KIND'))];
        foreach (self::table('FIXED') as $row) {
            array_push($events, ...(array) $row[1]);
        }
        foreach (self::table('TRIGGERS') as $row) {
            $event = $row[1];
            array_push($events, ...($row[2]['whole'] ?? []), ...(is_array($event) ? array_values($event[1]) : (str_starts_with($event, 'read') ? [] : [$event])));
        }
        $missing = array_filter(array_unique($events), fn (string $event) => $event !== ''
            && ! str_contains($engine, "'{$event}'")
            // `expend_$1` and `cast_color_W`: the engine builds the name.
            && ! preg_match('/["\']'.preg_quote((string) preg_replace('/(?:\$1|(?<=_color_)[WUBRG])$/', '', $event), '/').'(?:\{\$|\'\s*\.)/', $engine));
        $this->assertSame([], array_values($missing));
    }

    private static function table(string $name): array
    {
        return (new \ReflectionClassConstant(TextParser::class, $name))->getValue();
    }
}
