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
 * Extra turns, additional phases and steps, and those that a player skips
 * (rules 500.7 to 500.11). The words are read by {@see TurnText}.
 *
 * @since 0.8.0
 */
trait Turns
{
    /** Where each additional phase or step begins, and where it ends. */
    private const array PHASES = [
        'combat' => [Step::BeginCombat, Step::EndCombat],
        // One in which only land creatures can attack.
        'land combat' => [Step::BeginCombat, Step::EndCombat],
        // Every main phase but the first is a postcombat main phase (rule 505.1a).
        'main' => [Step::PostcombatMain, Step::PostcombatMain],
        'beginning' => [Step::Untap, Step::Draw],
        'upkeep' => [Step::Upkeep, Step::Upkeep],
        'end step' => [Step::End, Step::End],
    ];

    /**
     * The additional phases of this turn: those that come after this one, the
     * next first; those that come after the second main phase; which one this
     * is, if any; and the step that comes after all of them.
     *
     * @var array{next: string[], late: string[], now: ?string, then: ?string}
     */
    private array $phases = ['next' => [], 'late' => [], 'now' => null, 'then' => null];

    /** How many combat phases, main phases and upkeep steps this turn has had, with this one. */
    private int $combats = 0;

    private int $mains = 0;

    private int $upkeeps = 0;

    /** What is added to a player's seat when their extra turn has no untap step. */
    private const int WITHOUT_UNTAP = 100;

    /** Whether this turn is an extra one, and whose turn the last one that was not is. */
    private bool $extraTurn = false;

    private ?int $lastTurn = null;

    /** `extra_turn` */
    private function effectExtraTurn(EffectContext $fx): void
    {
        $turns = max(0, (int) ($fx->effect['turns'] ?? 1));
        // A game saved before this could be about others says only `extra_turn`.
        $effect = $fx->effect + ($fx->target === null && ! isset($fx->effect['each']) ? ['you' => true] : []);
        foreach ($this->whoLoses($effect, $fx->target, $fx->controller) as $seat) {
            // The most recently created is taken first (rule 500.7).
            array_unshift($this->extraTurns, ...array_fill(0, $turns, $seat + (isset($fx->effect['skips']) ? self::WITHOUT_UNTAP : 0)));
            $this->log("{$this->players[$seat]->name} will take ".($turns === 1 ? 'an extra turn' : "{$turns} extra turns").' after this one.');
        }
    }

    /** `sift`: each player exiles their top card, and whoever has the greatest mana value takes an extra turn; those that tie go on. */
    private function effectSift(EffectContext $fx): void
    {
        for ($seats = $this->turnOrderSeats(); $seats !== [];) {
            $found = [];
            foreach ($seats as $seat) {
                $top = $this->players[$seat]->library[array_key_last($this->players[$seat]->library) ?? -1] ?? null;
                if ($top === null) {
                    continue;
                }
                $found[$seat] = $this->objects[$top]->printed()->cost->manaValue();
                $this->moveTo($this->objects[$top], GameObject::EXILE);
                $this->log("{$this->players[$seat]->name} exiles {$this->objects[$top]->name()} from the top of their library.");
            }
            $seats = $found === [] ? [] : array_keys($found, max($found), true);
            if (count($seats) === 1) {
                array_unshift($this->extraTurns, $seats[0]);
                $this->log("{$this->players[$seats[0]]->name} will take an extra turn after this one.");

                return;
            }
        }
    }

    /** `skip`: the next turn, step or phase of a kind that a player would begin. */
    private function effectSkip(EffectContext $fx): void
    {
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            $what = $fx->effect['what'];
            if ((int) ($fx->effect['turns'] ?? 1) < 1) {
                continue;
            }
            $this->players[$seat]->skips[$what] = ($this->players[$seat]->skips[$what] ?? 0) + max(0, (int) ($fx->effect['turns'] ?? 1));
            $this->log("{$this->players[$seat]->name} will skip their next {$what}.");
        }
    }

    /** `phases`: the ones most recently added come first (rule 500.8). */
    private function effectPhases(EffectContext $fx): void
    {
        $late = ($fx->effect['late'] ?? false) && ($this->mains < 2 || $this->mains === 2 && $this->step->isMain());
        $many = max(0, (int) ($fx->effect['many'] ?? 1));
        if ($many === 0) {
            return;
        }
        $this->phases[$late ? 'late' : 'next'] = [...array_merge(...array_fill(0, $many, $fx->effect['phases'])), ...$this->phases[$late ? 'late' : 'next']];
        $this->log('There will be an additional '.implode(' and an additional ', array_map(fn (string $phase) => match ($phase) {
            'upkeep' => 'upkeep step',
            'end step' => $phase,
            default => "{$phase} phase",
        }, $fx->effect['phases'])).'.');
    }

    /** Whether the active player skips what they would begin now; they do so once for each time it was said. */
    private function skips(string $what, int $seat): bool
    {
        $player = $this->players[$seat];
        // `Players skip their upkeep steps.`
        if (array_filter($this->standing('skips'), fn (array $rule) => $rule[1] === "any {$what}" || $rule[1] === ($rule[0]->controller === $seat ? 'you' : 'opp')." {$what}") !== []) {
            $this->log("{$player->name} skips their {$what}.");

            return true;
        }
        if (($player->skips[$what] ?? 0) < 1) {
            return false;
        }
        $player->skips[$what]--;
        $player->skips = array_filter($player->skips);
        $this->log("{$player->name} skips their {$what}.");

        return true;
    }

    /** The step after this one, in this turn. */
    private function stepAfter(): Step
    {
        $now = $this->phases['now'];
        if ($now === null && $this->step === Step::PostcombatMain && $this->mains >= 2) {
            $this->phases = ['next' => [...$this->phases['next'], ...$this->phases['late']], 'late' => []] + $this->phases;
        }
        $over = match (true) {
            $now !== null => $this->step === self::PHASES[$now][1],
            $this->step === Step::End => ($this->phases['next'][0] ?? null) === 'end step',
            // An additional upkeep step comes after this step; anything else, after this phase.
            $this->step === Step::Upkeep => ($this->phases['next'][0] ?? null) === 'upkeep',
            default => in_array($this->step, [Step::Draw, Step::PrecombatMain, Step::EndCombat, Step::PostcombatMain], true),
        };
        if (! $over) {
            return $this->step->next();
        }
        $then = $now === null ? $this->step->next() : Step::from($this->phases['then']);
        $next = array_shift($this->phases['next']);
        [$this->phases['now'], $this->phases['then']] = $next === null ? [null, null] : [$next, $then->value];

        return $next === null ? $then : self::PHASES[$next][0];
    }

    /** Whether anything has a rule that is about everyone. */
    private function rulesOut(string $keyword): bool
    {
        return array_filter($this->rulers(), fn (GameObject $ruler) => $this->hasKeyword($ruler, $keyword)) !== [];
    }

    /** Whose turn is next: one after another, whatever extra turns came between and with those that are skipped left out. */
    private function beginTurn(): void
    {
        $last = $this->lastTurn ?? $this->active;
        do {
            $this->extraTurn = $this->extraTurns !== [];
            $next = $this->extraTurn ? array_shift($this->extraTurns) : ($last = $this->opponent($last));
            $this->active = $next % self::WITHOUT_UNTAP;
            if ($next >= self::WITHOUT_UNTAP) {
                $this->players[$this->active]->skips['untap step'] = ($this->players[$this->active]->skips['untap step'] ?? 0) + 1;
            }
        } while ($this->extraTurn && $this->rulesOut('skips extra turns') || $this->skips('turn', $this->active));
        $this->lastTurn = $last;
        $this->players[$this->active]->turns++;
        if ($this->extraTurn) {
            $this->players[$this->active]->ever['extra turn'] = ($this->players[$this->active]->ever['extra turn'] ?? 0) + 1;
        }
        $this->phases = ['next' => [], 'late' => [], 'now' => null, 'then' => null];
        [$this->combats, $this->mains, $this->upkeeps] = [0, 0, 0];
        $this->steersNow('turn');
        foreach ($this->players as $seat => $player) {
            if ($player->hand === []) {
                $this->happened[] = ['began empty', $seat, 0, ''];
            }
        }
    }

    /** What a saved game keeps of this. */
    private function savedTurns(): array
    {
        return [$this->phases, $this->combats, $this->mains, $this->extraTurn, $this->lastTurn, $this->upkeeps];
    }

    /** Takes back what {@see savedTurns()} kept; older games have nothing of it. */
    private function restoreTurns(?array $saved): void
    {
        [$phases, $this->combats, $this->mains, $this->extraTurn, $this->lastTurn, $this->upkeeps] = $saved ?? [[], 1, $this->step === Step::PostcombatMain ? 2 : 1, false, null, 1];
        $known = fn (mixed $list): array => array_values(array_filter((array) $list, fn (mixed $phase) => is_string($phase) && isset(self::PHASES[$phase])));
        $now = $known([$phases['now'] ?? null])[0] ?? null;
        $then = $now === null ? null : (Step::tryFrom((string) ($phases['then'] ?? ''))?->value ?? Step::End->value);
        $this->phases = ['next' => $known($phases['next'] ?? []), 'late' => $known($phases['late'] ?? []), 'now' => $now, 'then' => $then];
    }
}
