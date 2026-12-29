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

namespace MTGPocket\Game;

use MTGPocket\Game\Layers\GameLayerBridge;
use MTGPocket\Game\Layers\ObjectCharacteristics;
use MTGPocket\Game\Layers\TimestampClock;

/**
 * Comprehensive Rules (CR) kernel parity features for Modern & Arena-grade play:
 * - CR 510.1c/d: Post-Foundations free combat damage division
 * - CR 514.3a: Cleanup step SBA/trigger/priority repeat loop
 * - CR 603.3b / 702.21a: Always-on APNAP trigger ordering & triggered Ward
 * - CR 603.5: Optional "may" Soulbond pairing
 * - CR 613: Global {@see TimestampClock} & {@see GameLayerBridge} evaluation
 * - CR 616.1: Affected-player replacement-effect ordering
 * - CR 704.5j: Interactive Legend Rule choice
 * - CR 903.9a/b: Optional Commander return choices (SBA & replacement)
 *
 * Defaults to {@see self::RULES_CLASSIC} for backward compatibility with legacy
 * fixtures; enable {@see self::RULES_STRICT} for full interactive CR parity.
 *
 * @since 0.9.0
 */
trait CrKernelParity
{
    public const string RULES_CLASSIC = 'classic';
    public const string RULES_STRICT = 'strict';

    /** Rules enforcement profile (`classic` or `strict`). */
    private string $rulesMode = self::RULES_CLASSIC;

    /** Monotonic CR 613.7 timestamp clock for battlefield entries and continuous effects. */
    private ?TimestampClock $timestampClock = null;

    /** @var array<int, int> Object ID => CR 613.7 entry/attachment timestamp. */
    private array $objectTimestamps = [];

    /** @var array<int, int> Commander ID => incarnation for which the owner declined CR 903.9a return. */
    private array $commanderDeclined = [];

    /** @var array<int, bool> Commander ID => true while completing a declined CR 903.9b move to hand/library. */
    private array $commanderBypass = [];

    /** @var array<string, mixed>|null Pending multi-blocker/multi-attacker combat damage division state. */
    private ?array $pendingCombatDamage = null;

    /** Whether a cleanup step triggered SBAs or abilities and must grant priority + repeat (CR 514.3a). */
    private bool $cleanupTriggered = false;

    public function rulesMode(): string
    {
        return $this->rulesMode;
    }

    public function isStrictCr(): bool
    {
        return $this->rulesMode === self::RULES_STRICT;
    }

    /**
     * Switches between `classic` (legacy auto-choices) and `strict` (full interactive CR parity).
     *
     * @param string $mode `Game::RULES_CLASSIC` or `Game::RULES_STRICT`.
     *
     * @throws GameException
     */
    public function setRulesMode(string $mode): void
    {
        if (! in_array($mode, [self::RULES_CLASSIC, self::RULES_STRICT], true)) {
            throw new GameException("Unknown rules mode '{$mode}'.");
        }
        $this->rulesMode = $mode;
        if ($mode === self::RULES_STRICT && ! $this->wardExecutionEnabled
            && $this->stack === [] && $this->pendingTriggers === [] && $this->pendingChoice === null && $this->pendingDamage === null) {
            $this->setWardExecution(true);
        }
    }

    public function timestampClock(): TimestampClock
    {
        return $this->timestampClock ??= new TimestampClock();
    }

    public function recordTimestamp(int $objectId): int
    {
        return $this->objectTimestamps[$objectId] = $this->timestampClock()->next();
    }

    public function objectTimestamp(int $objectId): int
    {
        return $this->objectTimestamps[$objectId] ??= $this->timestampClock()->next();
    }

    /**
     * Evaluates all current battlefield permanents through the CR 613 {@see Layers\LayerEngine}.
     *
     * @return array<int, ObjectCharacteristics>
     */
    public function evaluateLayers(): array
    {
        return GameLayerBridge::evaluate($this);
    }

    /**
     * CR 510.1c/d (Post-Foundations): Controller assigns combat damage freely
     * among blocking creatures (or blocked attackers) without sequential lethal
     * ordering. Trample still requires lethal damage to every blocker before
     * assigning excess to the defending player/planeswalker/battle (CR 702.19b).
     *
     * @param int                $seat
     * @param int                $choiceId
     * @param array<string, int> $distribution Target (`o:<id>` or `p:<seat>`) => damage amount.
     *
     * @throws GameException
     */
    public function assignCombatDamage(int $seat, int $choiceId, array $distribution): void
    {
        $choice = $this->pendingChoice;
        if ($this->stage !== self::PLAYING || ($choice['type'] ?? null) !== 'combat_damage'
            || $choice['seat'] !== $seat || $choice['id'] !== $choiceId || $this->pendingCombatDamage === null) {
            throw new GameException('That combat damage assignment choice is no longer available.');
        }

        $total = (int) $choice['total'];
        $allowedTargets = (array) $choice['targets'];
        $trample = (bool) ($choice['trample'] ?? false);
        $defender = $choice['defender'] ?? null;
        $lethalMap = (array) ($choice['lethal'] ?? []);

        $normalized = [];
        $sum = 0;
        foreach ($distribution as $target => $amount) {
            $targetKey = (string) $target;
            if (! in_array($targetKey, $allowedTargets, true)) {
                throw new GameException("Invalid combat damage target '{$targetKey}'.");
            }
            if (! is_int($amount) || $amount < 0) {
                throw new GameException('Combat damage amounts must be non-negative integers.');
            }
            $normalized[$targetKey] = $amount;
            $sum += $amount;
        }
        if ($sum !== $total) {
            throw new GameException("You must assign exactly {$total} combat damage (got {$sum}).");
        }

        // CR 702.19b: Trample requires lethal damage to all blockers before excess to defender.
        if ($trample && is_string($defender) && ($normalized[$defender] ?? 0) > 0) {
            foreach ($lethalMap as $blockerTarget => $needed) {
                if (($normalized[$blockerTarget] ?? 0) < (int) $needed) {
                    throw new GameException('With trample, you must assign at least lethal damage to each blocker before assigning excess damage.');
                }
            }
        }

        $sourceId = (int) $choice['source'];
        foreach ($normalized as $targetKey => $amount) {
            if ($amount > 0) {
                $this->pendingCombatDamage['assignments'][] = [$sourceId, $targetKey, $amount];
            }
        }

        $this->pendingChoice = null;
        $this->advanceCombatDamageQueue();
        $this->settle();
    }

    /**
     * Advances the queued interactive combat damage decisions, or commits the
     * completed damage batch once every multi-blocked/multi-blocking creature
     * has assigned its damage.
     *
     * @return bool True if waiting for another player decision.
     */
    private function advanceCombatDamageQueue(): bool
    {
        if ($this->pendingCombatDamage === null) {
            return false;
        }

        while ($this->pendingCombatDamage['queue'] !== []) {
            $next = array_shift($this->pendingCombatDamage['queue']);
            $this->pendingChoice = [
                'type' => 'combat_damage',
                'id' => $this->nextChoiceId++,
                'seat' => $next['seat'],
                'source' => $next['source'],
                'label' => $this->objects[$next['source']]->name(),
                'total' => $next['total'],
                'targets' => $next['targets'],
                'trample' => $next['trample'],
                'defender' => $next['defender'],
                'lethal' => $next['lethal'],
            ];

            return true;
        }

        $batch = $this->pendingCombatDamage;
        $this->pendingCombatDamage = null;

        if ($batch['first']) {
            foreach ($batch['struckFirst'] as $id) {
                $this->struckFirst[$id] = true;
            }
        }

        $assignments = array_map(
            fn (array $entry): array => [$this->objects[$entry[0]], $entry[1], $entry[2], true],
            $batch['assignments']
        );
        $this->startDamageBatch($assignments, 'combat');
        if ($this->pendingChoice === null) {
            $this->priority = $this->active;
            $this->sealDamageChoice();
        }

        return false;
    }

    /**
     * CR 704.5j: Controller chooses which legendary permanent of a shared name
     * to keep; all others are put into their owners' graveyards simultaneously.
     *
     * @param int $seat
     * @param int $choiceId
     * @param int $keepId
     *
     * @throws GameException
     */
    public function chooseLegend(int $seat, int $choiceId, int $keepId): void
    {
        $choice = $this->pendingChoice;
        if ($this->stage !== self::PLAYING || ($choice['type'] ?? null) !== 'legend_rule'
            || $choice['seat'] !== $seat || $choice['id'] !== $choiceId
            || ! in_array($keepId, $choice['ids'], true)) {
            throw new GameException('That legend rule choice is no longer available.');
        }

        $toGraveyard = array_values(array_diff($choice['ids'], [$keepId]));
        $this->pendingChoice = null;
        $this->withDeathObservers(
            array_map(fn (int $id) => $this->objects[$id], $toGraveyard),
            function (GameObject $object): void {
                $this->log("{$object->name()} goes to the graveyard under the legend rule.", null, '†'.$object->name());
                $this->moveTo($object, GameObject::GRAVEYARD);
            }
        );
        $this->settle();
    }

    /**
     * CR 903.9a / 903.9b: Owner chooses whether to return their commander to
     * the command zone (`command`) or leave it in / let it go to the destination
     * zone (`stay`).
     *
     * @param int    $seat
     * @param int    $choiceId
     * @param string $option   `command` or `stay`.
     *
     * @throws GameException
     */
    public function chooseCommanderReturn(int $seat, int $choiceId, string $option): void
    {
        $choice = $this->pendingChoice;
        if ($this->stage !== self::PLAYING || ($choice['type'] ?? null) !== 'commander_return'
            || $choice['seat'] !== $seat || $choice['id'] !== $choiceId
            || ! in_array($option, ['command', 'stay'], true)) {
            throw new GameException('That commander return choice is no longer available.');
        }

        $id = (int) $choice['object'];
        $object = $this->objects[$id];
        $cr = (string) $choice['cr'];
        $this->pendingChoice = null;

        if ($option === 'command') {
            $this->moveTo($object, GameObject::COMMAND);
            $this->log("{$object->name()} returns to the command zone.");
        } elseif ($cr === '903.9a') {
            $this->commanderDeclined[$id] = $object->incarnation;
            $this->log("{$this->players[$seat]->name} leaves {$object->name()} in {$object->zone}.");
        } elseif ($cr === '903.9b') {
            $this->commanderBypass[$id] = true;
            try {
                $this->moveTo($object, (string) $choice['destination']);
            } finally {
                unset($this->commanderBypass[$id]);
            }
        }

        $this->settle();
    }

    /**
     * CR 616.1: Affected player chooses which replacement effect to apply first
     * when multiple non-commuting replacement effects apply to the same event.
     *
     * @param int    $seat
     * @param int    $choiceId
     * @param string $ruleKey
     *
     * @throws GameException
     */
    public function chooseReplacementOrder(int $seat, int $choiceId, string $ruleKey): void
    {
        $choice = $this->pendingChoice;
        if ($this->stage !== self::PLAYING || ($choice['type'] ?? null) !== 'replacement_order'
            || $choice['seat'] !== $seat || $choice['id'] !== $choiceId
            || ! in_array($ruleKey, $choice['options'], true)) {
            throw new GameException('That replacement order choice is no longer available.');
        }

        $this->pendingChoice = null;
        $event = $choice['event'] ?? null;
        if ($event === 'draw') {
            $this->applyChosenDrawReplacement(
                $seat,
                $ruleKey,
                (int) $choice['remaining'],
                (array) $choice['beyond'],
            );
        } elseif ($event === 'gain' || $event === 'lose') {
            $this->applyChosenLifeReplacement(
                $event,
                $seat,
                $ruleKey,
                (int) $choice['amount'],
                (array) $choice['beyond'],
            );
        } elseif ($event === 'create') {
            $this->applyChosenTokenReplacement($choice, $ruleKey);
        } elseif ($event === 'enter') {
            $this->applyChosenEnterReplacement($choice, $ruleKey);
        } elseif ($event === 'damage_becomes') {
            $this->applyChosenDamageBecomesReplacement($choice, $ruleKey);
        }
        if ($this->pendingChoice !== null && isset($choice['resume'])) {
            $this->pendingChoice['resume'] = $choice['resume'];

            return;
        }
        if (isset($choice['resume'])) {
            $resume = $choice['resume'];
            $this->followed = $resume['followed'];
            $this->runSteps($resume['item'], $resume['steps'], $resume['self']);
        }
        $this->settle();
    }

    /**
     * CR 603.5: Controller chooses whether to pay an upkeep Pact cost (`pay`)
     * or decline (`decline`, losing the game unless an effect prevents it).
     *
     * @param int    $seat
     * @param int    $choiceId
     * @param string $option   `pay` or `decline`.
     *
     * @throws GameException
     */
    public function choosePactPayment(int $seat, int $choiceId, string $option): void
    {
        $choice = $this->pendingChoice;
        if ($this->stage !== self::PLAYING || ($choice['type'] ?? null) !== 'pact_payment'
            || $choice['seat'] !== $seat || $choice['id'] !== $choiceId
            || ! in_array($option, ['pay', 'decline'], true)) {
            throw new GameException('That pact payment choice is no longer available.');
        }

        $player = $this->players[$seat];
        $cost = (string) $choice['cost'];
        $name = (string) $choice['name'];
        $lose = (bool) ($choice['lose'] ?? true);
        $this->pendingChoice = null;

        if ($option === 'pay') {
            $payment = $this->payFor($seat, $cost);
            if ($payment === null) {
                throw new GameException("You cannot pay {$cost} for {$name}.");
            }
            $this->pay($seat, $payment);
            $this->log("{$player->name} pays {$cost} for {$name}.");
        } else {
            $this->log("{$player->name} declines to pay {$cost} for {$name}.");
            if ($lose && ! $this->cantLose($seat)) {
                $this->lose($player, "did not pay {$cost} for {$name}");
            }
        }
        $this->payPacts();
        $this->settle();
    }

    /**
     * CR 702.95a / CR 603.5: Controller chooses a creature to pair with via
     * Soulbond, or passes `null` to decline pairing.
     *
     * @param int      $seat
     * @param int      $choiceId
     * @param int|null $partnerId
     *
     * @throws GameException
     */
    public function chooseSoulbond(int $seat, int $choiceId, ?int $partnerId): void
    {
        $choice = $this->pendingChoice;
        if ($this->stage !== self::PLAYING || ($choice['type'] ?? null) !== 'soulbond_pair'
            || $choice['seat'] !== $seat || $choice['id'] !== $choiceId) {
            throw new GameException('That soulbond choice is no longer available.');
        }
        if ($partnerId !== null && ! in_array($partnerId, $choice['cards'], true)) {
            throw new GameException('Choose an unpaired creature or decline soulbond.');
        }

        $entered = $this->objects[(int) $choice['object']] ?? null;
        $this->pendingChoice = null;
        if ($partnerId !== null && $entered !== null && $entered->zone === GameObject::BATTLEFIELD) {
            $partner = $this->objects[$partnerId];
            if ($partner->zone === GameObject::BATTLEFIELD && $this->partner($partner) === null) {
                $entered->pairedWith = $partner->id;
                $partner->pairedWith = $entered->id;
                $this->log("{$entered->name()} is paired with {$partner->name()}.");
            }
        } elseif ($entered !== null) {
            $this->log("{$this->players[$seat]->name} declines to pair {$entered->name()}.");
        }
        $this->settle();
    }

    /** @return array<string, mixed> */
    private function crKernelState(): array
    {
        return [
            'rulesMode' => $this->rulesMode,
            'timestampClock' => $this->timestampClock()->toArray(),
            'objectTimestamps' => $this->objectTimestamps,
            'commanderDeclined' => $this->commanderDeclined,
            'cleanupTriggered' => $this->cleanupTriggered,
            'pendingCombatDamage' => $this->pendingCombatDamage,
        ];
    }

    /** @param array<string, mixed>|null $state */
    private function restoreCrKernelState(?array $state): void
    {
        if ($state === null) {
            return;
        }
        $mode = $state['rulesMode'] ?? self::RULES_CLASSIC;
        $this->rulesMode = in_array($mode, [self::RULES_CLASSIC, self::RULES_STRICT], true) ? $mode : self::RULES_CLASSIC;
        $this->timestampClock = isset($state['timestampClock']) && is_array($state['timestampClock'])
            ? TimestampClock::fromArray($state['timestampClock'])
            : new TimestampClock();
        $this->objectTimestamps = [];
        foreach ((array) ($state['objectTimestamps'] ?? []) as $id => $ts) {
            $this->objectTimestamps[(int) $id] = (int) $ts;
        }
        $this->commanderDeclined = [];
        foreach ((array) ($state['commanderDeclined'] ?? []) as $id => $inc) {
            $this->commanderDeclined[(int) $id] = (int) $inc;
        }
        $this->cleanupTriggered = (bool) ($state['cleanupTriggered'] ?? false);
        $this->pendingCombatDamage = is_array($state['pendingCombatDamage'] ?? null) ? $state['pendingCombatDamage'] : null;
    }
}
