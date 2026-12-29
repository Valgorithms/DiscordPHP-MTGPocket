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

namespace MTGPocket\Tests\Game\IR;

use MTGPocket\Game\IR\CardIr;
use MTGPocket\Game\IR\CardIrCompiler;
use MTGPocket\Game\IR\CardIrStore;
use MTGPocket\Game\IR\IrSchema;
use PHPUnit\Framework\TestCase;

final class CardIrCompilerTest extends TestCase
{
    public function testCompilesStandardCardsAndRoundTripsThroughSchema(): void
    {
        $compiler = new CardIrCompiler([]);
        $bolt = [
            'uuid' => 'uuid-bolt',
            'name' => 'Lightning Bolt',
            'type' => 'Instant',
            'manaCost' => '{R}',
            'text' => 'Lightning Bolt deals 3 damage to any target.',
        ];

        $ir = $compiler->compile($bolt);

        $this->assertSame('uuid-bolt', $ir->cardKey);
        $this->assertSame('Lightning Bolt', $ir->name);
        $this->assertSame(IrSchema::SCHEMA_VERSION, $ir->schemaVersion);
        $this->assertTrue($ir->isFullyCompiled());
        $this->assertNull($ir->overrideSource);
        $this->assertNotEmpty($ir->spellEffects);
        $this->assertSame('damage', $ir->spellEffects[0]['type']);

        $roundTripped = CardIr::fromArray($ir->toArray());
        $this->assertSame($ir->toArray(), $roundTripped->toArray());
    }

    public function testAllCuratedOverridesCompileAndPassSchemaValidation(): void
    {
        $compiler = new CardIrCompiler();
        $overrides = require dirname(__DIR__, 3).'/config/card-ir-overrides.php';
        $this->assertGreaterThanOrEqual(35, count($overrides), 'Expected at least 35 curated Modern staple overrides.');

        $expected = array_keys($overrides);
        foreach ([
            'Blood Moon',
            'Urborg, Tomb of Yawgmoth',
            'Magus of the Moon',
            'Dress Down',
            'Humility',
            'Opalescence',
            'Dryad of the Ilysian Grove',
            "Painter's Servant",
            'Murktide Regent',
            'Yawgmoth, Thran Physician',
            'Asmoranomardicadaistinaculdacar',
            'Birthing Ritual',
            'Finale of Promise',
            'Leonin Arbiter',
            'Karn Liberated',
            'Strict Proctor',
            'Kitesail Larcenist',
            'Serum Powder',
            'Omnath, Locus of All',
            'Unbound Flourishing',
            'Enduring Angel // Angelic Enforcer',
            'The Aetherspark',
            'Tyvar the Bellicose',
            'Niko, Light of Hope',
            'Mystic Reflection',
            "Lich's Mastery",
            'Garth One-Eye',
            'Tom Bombadil',
            'Lightning Storm',
            'Duplicant',
            'Vesuvan Shapeshifter',
            'Perplexing Chimera',
            'Hofri Ghostforge',
            'Havengul Lich',
            'Bruna, Light of Alabaster',
            'Storm Herald',
        ] as $staple) {
            $this->assertContains($staple, $expected, "Missing curated override for {$staple}.");
        }

        $cards = array_map(
            static fn (string $name): array => [
                'uuid' => 'uuid-'.strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name)),
                'name' => $name,
                'type' => 'Enchantment',
                'manaCost' => '{2}{R}',
                'text' => '',
            ],
            $expected,
        );

        $batch = $compiler->compileBatch($cards);

        $this->assertSame(count($expected), $batch['total']);
        $this->assertSame(count($expected), $batch['fullyCompiled']);
        $this->assertSame(count($expected), $batch['overridden']);
        $this->assertSame([], $batch['errors']);

        foreach ($batch['compiled'] as $ir) {
            $this->assertNotNull($ir->overrideSource);
            $this->assertSame([], IrSchema::validate($ir->toArray()));
        }
    }

    public function testSchemaRejectsUnknownEffectTypeAndInvalidLayer(): void
    {
        $bad = [
            'cardKey' => 'k1',
            'name' => 'Broken Card',
            'oracleHash' => str_repeat('a', 64),
            'schemaVersion' => IrSchema::SCHEMA_VERSION,
            'faces' => [],
            'keywords' => [],
            'manaAbilities' => [],
            'staticEffects' => [['kind' => 'type_change', 'layer' => 99]],
            'triggeredAbilities' => [],
            'activatedAbilities' => [],
            'spellEffects' => [['type' => 'definitely_not_a_real_effect']],
            'replacementEffects' => [],
            'unsupported' => [],
            'overrideSource' => null,
        ];

        $errors = IrSchema::validate($bad);
        $this->assertNotEmpty($errors);
        $this->assertStringContainsString('definitely_not_a_real_effect', implode(' ', $errors));
        $this->assertStringContainsString('layer', implode(' ', $errors));

        $this->expectException(\InvalidArgumentException::class);
        CardIr::fromArray($bad);
    }

    public function testSqliteAndJsonStoresCacheHitsAndInvalidateOnOracleHashChange(): void
    {
        $tmpDir = sys_get_temp_dir().'/mtgpocket-ir-test-'.bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        $sqlitePath = $tmpDir.'/ir.sqlite';
        $jsonPath = $tmpDir.'/ir.json';

        $card = [
            'uuid' => 'uuid-shock',
            'name' => 'Shock',
            'type' => 'Instant',
            'manaCost' => '{R}',
            'text' => 'Shock deals 2 damage to any target.',
        ];

        try {
            // SQLite store
            $sqlite = CardIrStore::sqlite($sqlitePath, new CardIrCompiler([]));
            $first = $sqlite->getOrCompile($card);
            $second = $sqlite->getOrCompile($card);
            $this->assertSame($first->toArray(), $second->toArray());
            $this->assertSame(['hits' => 1, 'misses' => 1, 'stored' => 1], $sqlite->stats());

            // Changing oracle text invalidates cache and triggers a recompile miss.
            $updated = ['text' => 'Shock deals 3 damage to any target.'] + $card;
            $third = $sqlite->getOrCompile($updated);
            $this->assertNotSame($first->oracleHash, $third->oracleHash);
            $this->assertSame(['hits' => 1, 'misses' => 2, 'stored' => 1], $sqlite->stats());

            // JSON bundle store round-trip across reload.
            $jsonStore = CardIrStore::json($jsonPath, new CardIrCompiler([]));
            $jsonStore->getOrCompile($card);
            $jsonStore->flush();
            $this->assertFileExists($jsonPath);

            $reloaded = CardIrStore::json($jsonPath, new CardIrCompiler([]));
            $hit = $reloaded->getOrCompile($card);
            $this->assertSame($first->oracleHash, $hit->oracleHash);
            $this->assertSame(['hits' => 1, 'misses' => 0, 'stored' => 1], $reloaded->stats());
        } finally {
            foreach (glob($tmpDir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($tmpDir);
        }
    }
}
