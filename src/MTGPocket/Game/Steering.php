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

use MTGPocket\Game\Effects\EffectContext;

/**
 * Who makes the decisions of a player whom another one controls for a turn or
 * a combat phase (rule 723): `You control target player during that player's
 * next turn.` The game goes on as ever, and whatever that player has to decide
 * is still asked of their seat; only the person who answers is another one.
 * They can still concede on their own, and nobody can do so for them.
 *
 * @since 0.8.0
 */
trait Steering
{
    /** @var array<int, array{by: int, during: string, extra: bool}> By the seat that is controlled the next time it has such a turn or phase. */
    private array $steers = [];

    /** @var array{seat: int, by: int, during: string}|null Who is controlled now. */
    private ?array $steered = null;

    /** @var array<string, array{by: int, during: string}> Who chooses which creatures attack (`attack`) or block, and how (`block`), whoever does so. */
    private array $directs = [];

    /** `direct` */
    private function effectDirect(EffectContext $fx): void
    {
        $what = $fx->effect['what'];
        $this->directs[$what] = ['by' => $fx->controller, 'during' => $fx->effect['during'] ?? 'turn'];
        $this->log("{$this->players[$fx->controller]->name} chooses ".($what === 'attack' ? 'which creatures attack' : 'which creatures block and how').' this '.$this->directs[$what]['during'].'.');
    }

    /** `steer` */
    private function effectSteer(EffectContext $fx): void
    {
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            // The last one to say so is the one who does.
            $this->steers[$seat] = ['by' => $fx->controller, 'during' => $fx->effect['during'] ?? 'turn', 'extra' => $fx->effect['extra'] ?? false];
            $this->log("{$this->players[$fx->controller]->name} controls {$this->players[$seat]->name} during their next ".($this->steers[$seat]['during'] === 'turn' ? 'turn' : 'combat phase').'.');
        }
    }

    /** A turn or a combat phase of the active player begins: whoever waited to control them does so now, and nobody else any more. */
    private function steersNow(string $during): void
    {
        $this->directs = $during === 'turn' ? [] : array_filter($this->directs, fn (array $direct) => $direct['during'] === 'turn');
        $steer = $this->steers[$this->active] ?? null;
        $steer = ($steer['during'] ?? null) === $during ? $steer : null;
        if ($steer !== null) {
            unset($this->steers[$this->active]);
        }
        // Of two players, whoever controls the other's turn has its combat too.
        if ($during === 'combat' && ($this->steered['during'] ?? null) === 'turn') {
            return;
        }
        $this->steered = null;
        if ($steer === null) {
            return;
        }
        if ($steer['extra']) {
            array_unshift($this->extraTurns, $this->active);
        }
        if ($steer['by'] !== $this->active) {
            $this->steered = ['seat' => $this->active, 'by' => $steer['by'], 'during' => $during];
            $this->log("{$this->players[$steer['by']]->name} makes the decisions of {$this->players[$this->active]->name} this ".($during === 'turn' ? 'turn' : 'combat').'.');
        }
    }

    /** The seat of whoever makes the decisions of a seat: their own, but for one who is controlled. */
    public function decidesFor(int $seat): int
    {
        // `You choose which creatures block this combat and how those creatures block.`
        if ($this->directs !== [] && ($direct = $this->directs[$this->decision($seat) ?? ''] ?? null) !== null) {
            return $direct['by'];
        }

        return ($this->steered['seat'] ?? null) !== $seat || $this->steered['during'] === 'combat' && ! $this->step->isCombat() ? $seat : $this->steered['by'];
    }

    /**
     * The seat a person plays now: the one they control while it has
     * something to decide, otherwise their own.
     *
     * @param string $playerId
     *
     * @return int|null Null for someone who is not in this game.
     */
    public function seatPlayedBy(string $playerId): ?int
    {
        $own = $this->seatOf($playerId);
        foreach ($own === null ? [] : $this->waitingOn() as $seat) {
            if ($this->decidesFor($seat) === $own) {
                return $seat;
            }
        }

        return $own;
    }

    /** What a saved game keeps of this. */
    private function savedSteering(): array
    {
        return [$this->steers, $this->steered, $this->directs];
    }

    /** Takes back what {@see savedSteering()} kept; older games have nothing of it. */
    private function restoreSteering(?array $saved): void
    {
        [$steers, $steered, $directs] = ($saved ?? [[], null]) + [2 => []];
        $known = fn (mixed $steer): bool => is_array($steer) && isset($this->players[$steer['by'] ?? -1]) && in_array($steer['during'] ?? null, ['turn', 'combat'], true);
        $this->steers = array_filter((array) $steers, fn (mixed $steer, int|string $seat) => isset($this->players[$seat]) && $known($steer) && is_bool($steer['extra'] ?? null), ARRAY_FILTER_USE_BOTH);
        $this->directs = array_filter((array) $directs, fn (mixed $direct, int|string $what) => in_array($what, ['attack', 'block'], true) && $known($direct), ARRAY_FILTER_USE_BOTH);
        $this->steered = $known($steered) && isset($this->players[$steered['seat'] ?? -1]) ? $steered : null;
    }
}
