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
 * Two piles: one player separates the cards or permanents an effect is
 * about, any number of them in the first pile, and another chooses a pile;
 * see {@see PilesText}.
 *
 * @since 0.8.0
 */
trait Piles
{
    /**
     * Has the piles made, then one of them chosen, then goes on with the acts that follow.
     *
     * @param array         $state See {@see TopCards::effectTopCards()}.
     * @param array         $next  The state once this act is done.
     * @param EffectContext $fx
     */
    private function intoPiles(array $state, array $next, EffectContext $fx): void
    {
        $act = $state['acts'][0];
        $opponent = array_values($fx->opponents)[0] ?? $fx->controller;
        $maker = match ($act['piles']) {
            'you' => $fx->controller,
            'target' => $this->targetOwner($fx->target) ?? $opponent,
            default => $opponent,
        };
        if ($state['cards'] === []) {
            array_unshift($this->nextSteps, [$next, $fx->target]);

            return;
        }
        if (! isset($act['split'])) {
            if (! isset($act['picked']) && ($act['halves'] ?? false)) {
                // Hostile Negotiations: any card of the pile that is turned face up says which one that is.
                $this->askAboutTop($state, $state['cards'], 1, false, 'face up', $fx->target);

                return;
            }
            if (! isset($act['picked'])) {
                $this->askAboutTop($state, $state['cards'], count($state['cards']), true, ($act['down'] ?? false) ? 'face up' : 'pile', $fx->target);
                $this->pendingChoice['seat'] = $maker;

                return;
            }
            if ($act['halves'] ?? false) {
                $halves = array_chunk($state['cards'], intdiv(count($state['cards']) + 1, 2));
                $act['picked'] = array_values(array_filter($halves, fn (array $half) => array_intersect($half, $act['picked']) !== []))[0];
            }
            $state['acts'][0]['split'] = [$act['picked'], array_values(array_diff($state['cards'], $act['picked']))];
            $chooser = ($act['for'] ?? null) === 'owner' ? $state['of'] : ($maker === $fx->controller ? $opponent : $fx->controller);
            $this->log("{$this->players[$maker]->name} separates them into two piles: {$this->pileSaid($state, 'one')}; and {$this->pileSaid($state, 'two')}.");
            $this->askForWord($chooser, $fx->source, 'pile', ['one', 'two'], array_diff_key($state, ['said' => true]));
            $this->pendingChoice['aim'] = $fx->target;

            return;
        }
        $next['took'] = array_values(array_intersect($act['split'][$state['said'] === 'one' ? 0 : 1], $state['cards']));
        array_unshift($this->nextSteps, [array_diff_key($next, ['said' => true]), $fx->target]);
    }

    /**
     * What is in a pile, as everybody may know it: of one that is face down, only how many.
     *
     * @param array  $state `then` of the choice of a pile; see {@see choiceAwaiting()}.
     * @param string $pile  `one` or `two`.
     *
     * @return string
     */
    public function pileSaid(array $state, string $pile): string
    {
        $act = $state['acts'][0];
        $ids = $act['split'][$pile === 'one' ? 0 : 1];
        $down = ($act['down'] ?? false) && $pile === 'two';
        $many = count($ids) === 1 ? '1 card' : count($ids).' cards';

        return match (true) {
            $ids === [] => 'nothing'.($down ? ' face down' : ''),
            $down => "{$many} face down",
            default => implode(', ', array_map(fn (int $id) => $state['how'] === 'field' ? $this->objects[$id]->name() : $this->objects[$id]->printed()->name, $ids)),
        };
    }

    /** `pile_down`: what was just exiled enters face down, in an order nobody knows. */
    private function effectPileDown(EffectContext $fx): void
    {
        $cards = array_values(array_filter($this->exiledCards('now {any}', $fx->source, $fx->controller, $fx->sourceIncarnation), fn (GameObject $card) => $card->zone === GameObject::EXILE && ! $card->definition()->isToken()));
        $this->log("{$this->players[$fx->controller]->name} shuffles ".(count($cards) === 1 ? '1 card' : count($cards).' cards').' and puts them onto the battlefield face down.');
        foreach ($this->random()->shuffleArray($cards) as $card) {
            $this->putOntoBattlefield($card, $fx->controller, tapped: $fx->effect['tapped'] ?? false, entryState: $this->arrival(['down' => $fx->effect['down']], $fx));
        }
    }

    /** Whether a saved choice of a pile has two piles of what there is. */
    private function isSavedPile(mixed $state): bool
    {
        $split = is_array($state) ? $state['acts'][0]['split'] ?? null : null;

        return is_array($split) && array_is_list($split) && count($split) === 2 && is_array($split[0]) && is_array($split[1]) && is_array($state['cards'] ?? null)
            && array_diff([...$split[0], ...$split[1]], $state['cards']) === [] && array_diff($state['cards'], array_keys($this->objects)) === []
            && in_array($state['how'] ?? null, self::TOP_HOWS, true) && isset($this->players[$state['by'] ?? -1], $this->players[$state['of'] ?? -1]);
    }
}
