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

use MTGPocket\Game\Effects\EffectTable;
use MTGPocket\Game\OptionalChoices;

/**
 * Structural schema validator for build-time compiled {@see CardIr} records.
 *
 * Rejects unknown effect types against {@see EffectTable::METHODS} and
 * {@see OptionalChoices::KINDS} so parser drift is caught at compile time
 * rather than at runtime during a live match.
 *
 * @since 0.9.0
 */
final class IrSchema
{
    public const int SCHEMA_VERSION = 1;

    /** Core control-flow / continuation effect discriminators handled by Game::runSteps(). */
    private const array CONTROL_FLOW_TYPES = [
        'divided',
        'clash',
        'paid_cost',
        'optional_recover',
        'optional_madness',
        'done_by',
        'repeat',
        'unless',
        'choose_word',
        'top',
        'find',
        'found',
    ];

    /** Valid CR 613 layer identifiers for static continuous effects. */
    private const array VALID_LAYERS = [1, 2, 3, 4, 5, 6, 7];
    private const array VALID_SUBLAYERS = ['7a', '7b', '7c', '7d'];

    /** @var array<string, true>|null */
    private static ?array $allowedTypes = null;

    /**
     * Returns the set of all valid effect type discriminators.
     *
     * @return array<string, true>
     */
    public static function allowedEffectTypes(): array
    {
        if (self::$allowedTypes === null) {
            $keys = [
                ...array_keys(EffectTable::METHODS),
                ...array_keys(OptionalChoices::KINDS),
                ...self::CONTROL_FLOW_TYPES,
            ];
            self::$allowedTypes = array_fill_keys($keys, true);
        }

        return self::$allowedTypes;
    }

    /**
     * Validates a raw IR array and returns a list of error messages (empty when valid).
     *
     * @param array<string, mixed> $ir
     *
     * @return string[]
     */
    public static function validate(array $ir): array
    {
        $errors = [];

        if (($ir['schemaVersion'] ?? null) !== self::SCHEMA_VERSION) {
            $errors[] = 'Unsupported or missing schemaVersion (expected '.self::SCHEMA_VERSION.').';
        }
        foreach (['cardKey', 'name', 'oracleHash'] as $field) {
            if (! is_string($ir[$field] ?? null) || $ir[$field] === '') {
                $errors[] = "Field '{$field}' must be a non-empty string.";
            }
        }
        if (array_key_exists('overrideSource', $ir) && $ir['overrideSource'] !== null && ! is_string($ir['overrideSource'])) {
            $errors[] = "Field 'overrideSource' must be a string or null.";
        }

        $listFields = [
            'faces',
            'keywords',
            'manaAbilities',
            'staticEffects',
            'triggeredAbilities',
            'activatedAbilities',
            'spellEffects',
            'replacementEffects',
            'unsupported',
        ];
        foreach ($listFields as $field) {
            if (! isset($ir[$field]) || ! is_array($ir[$field])) {
                $errors[] = "Field '{$field}' must be an array.";
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        $allowed = self::allowedEffectTypes();

        foreach ($ir['spellEffects'] as $i => $effect) {
            self::validateEffect($effect, "spellEffects[{$i}]", $allowed, $errors);
        }
        foreach ($ir['triggeredAbilities'] as $i => $ability) {
            if (! is_array($ability)) {
                $errors[] = "triggeredAbilities[{$i}] must be an array.";
                continue;
            }
            foreach ((array) ($ability['effects'] ?? []) as $j => $effect) {
                self::validateEffect($effect, "triggeredAbilities[{$i}].effects[{$j}]", $allowed, $errors);
            }
        }
        foreach ($ir['activatedAbilities'] as $i => $ability) {
            if (! is_array($ability)) {
                $errors[] = "activatedAbilities[{$i}] must be an array.";
                continue;
            }
            foreach ((array) ($ability['effects'] ?? []) as $j => $effect) {
                self::validateEffect($effect, "activatedAbilities[{$i}].effects[{$j}]", $allowed, $errors);
            }
        }
        foreach ($ir['replacementEffects'] as $i => $rule) {
            if (! is_array($rule)) {
                $errors[] = "replacementEffects[{$i}] must be an array.";
                continue;
            }
            foreach ((array) ($rule['effects'] ?? []) as $j => $effect) {
                self::validateEffect($effect, "replacementEffects[{$i}].effects[{$j}]", $allowed, $errors);
            }
        }
        foreach ($ir['staticEffects'] as $i => $static) {
            if (! is_array($static)) {
                $errors[] = "staticEffects[{$i}] must be an array.";
                continue;
            }
            if (isset($static['layer']) && ! in_array($static['layer'], self::VALID_LAYERS, true)) {
                $errors[] = "staticEffects[{$i}].layer must be an integer 1..7.";
            }
            if (isset($static['sublayer']) && ! in_array($static['sublayer'], self::VALID_SUBLAYERS, true)) {
                $errors[] = "staticEffects[{$i}].sublayer must be one of 7a..7d.";
            }
        }

        return $errors;
    }

    /**
     * Throws when `$ir` fails schema validation.
     *
     * @param array<string, mixed> $ir
     *
     * @throws \InvalidArgumentException
     */
    public static function assertValid(array $ir): void
    {
        $errors = self::validate($ir);
        if ($errors !== []) {
            throw new \InvalidArgumentException('Invalid CardIr: '.implode('; ', $errors));
        }
    }

    /**
     * @param mixed               $effect
     * @param string              $path
     * @param array<string, true> $allowed
     * @param string[]            $errors
     */
    private static function validateEffect(mixed $effect, string $path, array $allowed, array &$errors): void
    {
        if (! is_array($effect)) {
            $errors[] = "{$path} must be an effect array.";

            return;
        }
        $type = $effect['type'] ?? null;
        if (! is_string($type) || $type === '') {
            $errors[] = "{$path}.type must be a non-empty string.";

            return;
        }
        if (! isset($allowed[$type])) {
            $errors[] = "{$path}.type '{$type}' is not a known EffectTable/OptionalChoices discriminator.";
        }

        foreach (['effects', 'then', 'else', 'does'] as $nestedKey) {
            if (isset($effect[$nestedKey]) && is_array($effect[$nestedKey]) && array_is_list($effect[$nestedKey])) {
                foreach ($effect[$nestedKey] as $idx => $child) {
                    if (is_array($child) && array_key_exists('type', $child)) {
                        self::validateEffect($child, "{$path}.{$nestedKey}[{$idx}]", $allowed, $errors);
                    }
                }
            }
        }
    }
}
