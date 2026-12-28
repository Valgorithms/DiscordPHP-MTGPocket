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

namespace MTGPocket\Tests\Server;

/**
 * Plays as a person would with only what the screen shows: it reads
 * `prompt` and `legalActions` of a view and sends the commands of
 * {@see \MTGPocket\Server\PlayerMoves}. It knows no rules and no engine.
 */
final class ScreenPlayer
{
    /** @var array<string, int> How often each decision was answered. */
    public array $seen = [];

    public function __construct(private int $seed)
    {
    }

    /**
     * @param array<string, mixed> $view
     *
     * @return array<string, mixed>|null Null when there is nothing to do but wait.
     */
    public function move(array $view): ?array
    {
        $prompt = $view['prompt'] ?? null;
        if ($prompt === null || $prompt['kind'] === 'wait') {
            return null;
        }
        $this->seen[$prompt['decision']] = ($this->seen[$prompt['decision']] ?? 0) + 1;

        return ['expectedSeq' => $view['seq']] + match ($prompt['kind']) {
            'priority' => $this->act($view),
            'attack' => $this->attack($prompt),
            'block' => $this->block($prompt),
            'damage' => $this->damage($prompt),
            default => $this->answer($prompt),
        };
    }

    private function act(array $view): array
    {
        $plays = $view['legalActions']['plays'];
        $abilities = array_values(array_filter($view['legalActions']['abilities'], fn (array $ability) => ! $ability['isMana']));
        if ($plays !== [] && $this->roll(10) < 8) {
            $play = $plays[$this->roll(count($plays))];

            return ['type' => 'play', 'cardId' => $play['id'], 'how' => $play['how']];
        }
        if ($abilities !== [] && $this->roll(10) < 5) {
            $ability = $abilities[$this->roll(count($abilities))];

            return ['type' => 'use', 'objectId' => $ability['objectId'], 'index' => $ability['index']];
        }

        return ['type' => $this->roll(4) === 0 ? 'pass_until' : 'pass'];
    }

    private function attack(array $prompt): array
    {
        $attackers = $targets = [];
        foreach ($prompt['options'] as $option) {
            if (count($attackers) < $prompt['max'] && $this->roll(4) > 0) {
                $attackers[] = $option['objectId'];
                $targets[$option['objectId']] = $prompt['attackTargets'][$this->roll(count($prompt['attackTargets']))]['value'];
            }
        }

        return ['type' => 'declare_attackers', 'attackerIds' => $attackers, 'targets' => $targets];
    }

    private function block(array $prompt): array
    {
        $blocks = [];
        foreach ($prompt['options'] as $option) {
            if ($this->roll(3) > 0) {
                $blocks[$option['objectId']] = $option['canBlock'][$this->roll(count($option['canBlock']))];
            }
        }

        return ['type' => 'declare_blockers', 'blocks' => $blocks];
    }

    private function damage(array $prompt): array
    {
        $left = $prompt['total'];
        $values = [];
        foreach ($prompt['options'] as $at => $option) {
            $values[$option['value']] = $share = $at === count($prompt['options']) - 1 ? $left : min($left, $option['lethal'] ?? 0);
            $left -= $share;
        }

        return ['type' => 'answer', 'promptId' => $prompt['id'], 'values' => $values];
    }

    private function answer(array $prompt): array
    {
        $buttons = array_values(array_filter($prompt['buttons'], fn (array $button) => ! $button['disabled']));
        if ($prompt['options'] === [] || $buttons !== [] && $this->roll(3) === 0) {
            return $buttons === [] ? ['type' => 'cancel'] : ['type' => 'answer', 'promptId' => $prompt['id'], 'values' => [$buttons[$this->roll(count($buttons))]['value']]];
        }
        $options = $prompt['options'];
        $count = $prompt['min'] + $this->roll($prompt['max'] - $prompt['min'] + 1);
        $values = [];
        while (count($values) < $count) {
            $values[] = array_splice($options, $this->roll(count($options)), 1)[0]['value'];
        }

        return ['type' => 'answer', 'promptId' => $prompt['id'], 'values' => $values];
    }

    /** The same rolls for the same seed, so that a failure can be played again. */
    private function roll(int $below): int
    {
        $this->seed = ($this->seed * 1_103_515_245 + 12_345) % 2_147_483_648;

        return intdiv($this->seed, 65_536) % max(1, $below);
    }
}
