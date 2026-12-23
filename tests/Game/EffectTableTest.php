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

use MTGPocket\Game\Effects\EffectContext;
use MTGPocket\Game\Effects\EffectTable;
use MTGPocket\Game\Game;
use MTGPocket\Game\OptionalChoices;
use PHPUnit\Framework\TestCase;

/** @covers \MTGPocket\Game\Effects\EffectTable */
final class EffectTableTest extends TestCase
{
    /**
     * Never reach Game::applyEffect(): `clash`, `done_by` and `unless` are resolved in runSteps(), and `face_up` and `open_door` mark a
     * special action.
     */
    private const array ELSEWHERE = ['clash', 'done_by', 'face_up', 'open_door', 'repeat', 'round', 'unless'];

    public function testEveryTypeNamesAnEffectMethodOfTheEngine(): void
    {
        foreach (EffectTable::METHODS as $type => $name) {
            $this->assertTrue(method_exists(Game::class, $name), "{$type} names the missing method {$name}().");
            $parameters = (new \ReflectionMethod(Game::class, $name))->getParameters();
            $this->assertCount(1, $parameters, $name);
            $this->assertSame(EffectContext::class, (string) $parameters[0]->getType(), $name);
        }
    }

    public function testEveryEffectMethodIsReachable(): void
    {
        $methods = array_filter(array_map(fn (\ReflectionMethod $method) => $method->name, array_filter(
            (new \ReflectionClass(Game::class))->getMethods(),
            fn (\ReflectionMethod $method) => (string) ($method->getParameters()[0] ?? null)?->getType() === EffectContext::class,
        )));
        $this->assertSame([], array_values(array_diff($methods, EffectTable::METHODS)));
    }

    /** An effect the parser reads but the engine does not know would resolve and do nothing. */
    public function testTheEngineAppliesEveryEffectTypeTheParserWrites(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../src/MTGPocket/Game/TextParser.php')
            .file_get_contents(__DIR__.'/../../src/MTGPocket/Game/TriggerText.php')
            .file_get_contents(__DIR__.'/../../src/MTGPocket/Game/CopyText.php');
        $this->assertGreaterThan(50, preg_match_all("/'type' => '([a-z_]+)'/", $source, $found));
        $known = [...array_keys(EffectTable::METHODS), ...array_keys(OptionalChoices::KINDS), ...self::ELSEWHERE];
        $this->assertSame([], array_values(array_diff(array_unique($found[1]), $known)));
    }
}
