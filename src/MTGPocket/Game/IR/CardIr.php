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

/**
 * Immutable, schema-validated compiled Intermediate Representation (IR) for
 * a single Magic card.
 *
 * Produced at build time by {@see CardIrCompiler} and loaded at runtime via
 * {@see CardIrStore} so live matches avoid re-running thousands of regex parses.
 *
 * @since 0.9.0
 */
final readonly class CardIr
{
    /**
     * @param string                    $cardKey
     * @param string                    $name
     * @param string                    $oracleHash
     * @param int                       $schemaVersion
     * @param array<string, mixed>      $faces
     * @param string[]                  $keywords
     * @param array<int, array<string, mixed>> $manaAbilities
     * @param array<int, array<string, mixed>> $staticEffects
     * @param array<int, array<string, mixed>> $triggeredAbilities
     * @param array<int, array<string, mixed>> $activatedAbilities
     * @param array<int, array<string, mixed>> $spellEffects
     * @param array<int, array<string, mixed>> $replacementEffects
     * @param string[]                  $unsupported
     * @param string|null               $overrideSource
     */
    public function __construct(
        public string $cardKey,
        public string $name,
        public string $oracleHash,
        public int $schemaVersion,
        public array $faces,
        public array $keywords,
        public array $manaAbilities,
        public array $staticEffects,
        public array $triggeredAbilities,
        public array $activatedAbilities,
        public array $spellEffects,
        public array $replacementEffects,
        public array $unsupported,
        public ?string $overrideSource = null,
    ) {
    }

    /**
     * Whether every clause of the card compiled with zero unsupported lines.
     */
    public function isFullyCompiled(): bool
    {
        return $this->unsupported === [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'cardKey' => $this->cardKey,
            'name' => $this->name,
            'oracleHash' => $this->oracleHash,
            'schemaVersion' => $this->schemaVersion,
            'faces' => $this->faces,
            'keywords' => $this->keywords,
            'manaAbilities' => $this->manaAbilities,
            'staticEffects' => $this->staticEffects,
            'triggeredAbilities' => $this->triggeredAbilities,
            'activatedAbilities' => $this->activatedAbilities,
            'spellEffects' => $this->spellEffects,
            'replacementEffects' => $this->replacementEffects,
            'unsupported' => $this->unsupported,
            'overrideSource' => $this->overrideSource,
        ];
    }

    /**
     * Rehydrates and validates a {@see CardIr} from a plain array.
     *
     * @param array<string, mixed> $data
     *
     * @throws \InvalidArgumentException
     */
    public static function fromArray(array $data): self
    {
        IrSchema::assertValid($data);

        return new self(
            cardKey: (string) $data['cardKey'],
            name: (string) $data['name'],
            oracleHash: (string) $data['oracleHash'],
            schemaVersion: (int) $data['schemaVersion'],
            faces: (array) $data['faces'],
            keywords: array_values(array_map('strval', (array) $data['keywords'])),
            manaAbilities: array_values((array) $data['manaAbilities']),
            staticEffects: array_values((array) $data['staticEffects']),
            triggeredAbilities: array_values((array) $data['triggeredAbilities']),
            activatedAbilities: array_values((array) $data['activatedAbilities']),
            spellEffects: array_values((array) $data['spellEffects']),
            replacementEffects: array_values((array) $data['replacementEffects']),
            unsupported: array_values(array_map('strval', (array) $data['unsupported'])),
            overrideSource: isset($data['overrideSource']) ? (string) $data['overrideSource'] : null,
        );
    }
}
