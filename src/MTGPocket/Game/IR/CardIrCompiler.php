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

namespace MTGPocket\Game\IR;

use MTGPocket\Game\CardDefinition;

/**
 * Offline / build-time card compiler wrapping {@see CardDefinition} +
 * {@see \MTGPocket\Game\TextParser} as its frontend, merging curated
 * hand-authored overrides (`config/card-ir-overrides.php`), and validating
 * every produced {@see CardIr} against {@see IrSchema}.
 *
 * @since 0.9.0
 */
final class CardIrCompiler
{
    /** @var array<string, array<string, mixed>> */
    private readonly array $overrides;

    /**
     * @param array<string, array<string, mixed>>|null $overrides Hand-authored overrides keyed by card name; `null` loads default file if present.
     */
    public function __construct(?array $overrides = null)
    {
        if ($overrides !== null) {
            $this->overrides = $overrides;

            return;
        }

        $defaultPath = dirname(__DIR__, 4).'/config/card-ir-overrides.php';
        $loaded = is_file($defaultPath) ? require $defaultPath : [];
        $this->overrides = is_array($loaded) ? $loaded : [];
    }

    /**
     * Computes a deterministic SHA-256 fingerprint of a card's rules-relevant data.
     *
     * @param array<string, mixed> $cardData
     */
    public static function oracleHash(array $cardData): string
    {
        $relevant = [
            'name' => (string) ($cardData['name'] ?? ''),
            'type' => (string) ($cardData['type'] ?? ''),
            'manaCost' => $cardData['manaCost'] ?? null,
            'text' => (string) ($cardData['text'] ?? ''),
            'power' => $cardData['power'] ?? null,
            'toughness' => $cardData['toughness'] ?? null,
            'loyalty' => $cardData['loyalty'] ?? null,
            'defense' => $cardData['defense'] ?? null,
            'back' => $cardData['back'] ?? null,
            'faces' => $cardData['faces'] ?? null,
        ];

        return hash('sha256', json_encode($relevant, JSON_THROW_ON_ERROR));
    }

    /**
     * Compiles a single MTGJSON/pool card record into a validated {@see CardIr}.
     *
     * @param array<string, mixed> $cardData
     *
     * @throws \InvalidArgumentException When the compiled IR fails {@see IrSchema}.
     */
    public function compile(array $cardData): CardIr
    {
        $def = CardDefinition::of($cardData);
        $oracleHash = self::oracleHash($cardData);

        $triggered = [];
        $replacements = [];
        foreach ($def->triggered as $entry) {
            if (($entry['event'] ?? null) === 'replaced') {
                $replacements[] = $entry;
            } else {
                $triggered[] = $entry;
            }
        }

        $staticEffects = [];
        foreach ($def->anthem as $anthem) {
            $staticEffects[] = ['kind' => 'anthem'] + $anthem;
        }
        if ($def->aura !== null) {
            $staticEffects[] = ['kind' => 'aura'] + $def->aura;
        }
        if ($def->equipment !== null) {
            $staticEffects[] = ['kind' => 'equipment'] + $def->equipment;
        }
        if ($def->countsAs !== null) {
            $staticEffects[] = ['kind' => 'counts_as', 'layer' => 7, 'sublayer' => '7a'] + $def->countsAs;
        }
        foreach ($def->costReductions as $red) {
            $staticEffects[] = ['kind' => 'cost_reduction'] + $red;
        }

        $manaAbilities = $def->manaAbility !== null ? [$def->manaAbility] : [];

        $faces = [];
        if ($def->back !== null) {
            $faces['back'] = [
                'name' => $def->back->name,
                'typeLine' => $def->back->typeLine,
                'keywords' => $def->back->keywords,
            ];
        }
        foreach ($def->faces as $faceKey => $faceDef) {
            $faces[(string) $faceKey] = [
                'name' => $faceDef->name,
                'typeLine' => $faceDef->typeLine,
                'keywords' => $faceDef->keywords,
            ];
        }

        $raw = [
            'cardKey' => $def->key !== '' ? $def->key : self::fallbackKey($cardData),
            'name' => $def->name,
            'oracleHash' => $oracleHash,
            'schemaVersion' => IrSchema::SCHEMA_VERSION,
            'faces' => $faces,
            'keywords' => $def->keywords,
            'manaAbilities' => $manaAbilities,
            'staticEffects' => $staticEffects,
            'triggeredAbilities' => $triggered,
            'activatedAbilities' => $def->activated,
            'spellEffects' => $def->effects,
            'replacementEffects' => $replacements,
            'unsupported' => $def->unsupported,
            'overrideSource' => null,
        ];

        if (isset($this->overrides[$def->name]) && is_array($this->overrides[$def->name])) {
            $override = $this->overrides[$def->name];
            foreach ($override as $field => $value) {
                if (array_key_exists($field, $raw)) {
                    $raw[$field] = $value;
                }
            }
            $raw['overrideSource'] ??= 'override:'.$def->name;
        }

        return CardIr::fromArray($raw);
    }

    /**
     * Compiles an iterable batch of card records and returns compiled DTOs plus summary stats.
     *
     * @param iterable<int|string, array<string, mixed>> $cards
     *
     * @return array{compiled: array<string, CardIr>, total: int, fullyCompiled: int, overridden: int, errors: array<string, string[]>}
     */
    public function compileBatch(iterable $cards): array
    {
        $compiled = [];
        $total = 0;
        $fullyCompiled = 0;
        $overridden = 0;
        $errors = [];

        foreach ($cards as $cardData) {
            $total++;
            $name = (string) ($cardData['name'] ?? '#'.$total);
            try {
                $ir = $this->compile($cardData);
                $compiled[$ir->cardKey] = $ir;
                if ($ir->isFullyCompiled()) {
                    $fullyCompiled++;
                }
                if ($ir->overrideSource !== null) {
                    $overridden++;
                }
            } catch (\Throwable $e) {
                $errors[$name][] = $e->getMessage();
            }
        }

        return [
            'compiled' => $compiled,
            'total' => $total,
            'fullyCompiled' => $fullyCompiled,
            'overridden' => $overridden,
            'errors' => $errors,
        ];
    }

    /**
     * @param array<string, mixed> $cardData
     */
    private static function fallbackKey(array $cardData): string
    {
        $name = strtolower((string) ($cardData['name'] ?? 'unknown'));

        return 'card:'.preg_replace('/[^a-z0-9]+/', '-', $name);
    }
}
