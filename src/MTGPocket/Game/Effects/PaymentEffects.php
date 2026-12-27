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

namespace MTGPocket\Game\Effects;

use MTGPocket\Game\GameObject;

/**
 * Costs paid while an ability resolves, and what follows from paying or not.
 *
 * Used by {@see \MTGPocket\Game\Game}; each method applies the effect types named above it.
 *
 * @since 0.8.0
 */
trait PaymentEffects
{
    /** `ward_fixed` */
    private function effectWardFixed(EffectContext $fx): void
    {
        $this->beginWardPayment($fx->effect);
    }

    /** `ward_paid` */
    private function effectWardPaid(EffectContext $fx): void
    {
        // The nested mana damage has completed; the already-paid cost is not repeated.
    }

    /** `optional_recover` */
    private function effectOptionalRecover(EffectContext $fx): void
    {
        $this->pendingChoice = [
            'type' => 'optional_recover', 'id' => $this->nextChoiceId++, 'seat' => $fx->controller,
            'object' => $fx->source->id, 'incarnation' => $fx->sourceIncarnation ?? $fx->source->incarnation,
            'cost' => $fx->source->printed()->altCosts['recover'],
            'label' => $fx->source->name(), 'options' => ['accept', 'decline'],
        ];
    }

    /** `recover_return` */
    private function effectRecoverReturn(EffectContext $fx): void
    {
        $this->finishRecover($fx->source, $fx->sourceIncarnation ?? $fx->source->incarnation, true);
    }

    /** `cumulative_upkeep`: an age counter, then its cost once for each, or it is sacrificed (rule 702.24a). */
    private function effectCumulativeUpkeep(EffectContext $fx): void
    {
        if ($fx->affected === null || $fx->affected->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        $this->putCounters($fx->affected, 'age', 1, $fx->controller);
        $age = $fx->affected->counter('age');
        // `Cumulative upkeep—Sacrifice a creature.`: as many as it has counters.
        $items = $fx->affected->definition()->costItems['cumulative'] ?? [];
        // `Put two cards from a single graveyard …`: each time from one, not always the same.
        $items = array_filter($items, fn (array $item) => isset($item['alike'])) !== [] ? array_merge(...array_fill(0, $age, $items)) : array_map(fn (array $item) => ['n' => $item['n'] * $age] + $item, $items);
        $this->askToPay("CARDNAME is sacrificed unless you pay its cumulative upkeep of :cost ({$age} times)", str_repeat($fx->affected->definition()->altCosts['cumulative'], $age), $items, [['type' => 'upkeep_paid', 'self' => true, 'event' => 'one:upkept']], [['type' => 'sacrifice', 'self' => true]], null, $fx->controller);
    }

    /** `upkeep_paid`: `When CARDNAME's echo cost is paid, …`, `Whenever you pay CARDNAME's cumulative upkeep, …` */
    private function effectUpkeepPaid(EffectContext $fx): void
    {
        if ($fx->affected?->zone === GameObject::BATTLEFIELD) {
            $this->ownTrigger($fx->affected, $fx->effect['event'], $fx->controller, null, ['spent' => $this->spentOnThis]);
        }
    }

    /** `echo`: paid once, or it is sacrificed (rule 702.30a). */
    private function effectEcho(EffectContext $fx): void
    {
        if ($fx->affected === null || $fx->affected->echoPaid || $fx->affected->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        $fx->affected->echoPaid = true;
        $cost = $fx->affected->definition()->altCosts['echo'];
        $cost = $cost === '#life' ? '{'.max(0, $this->players[$fx->controller]->life).'}' : $cost;
        if (! $this->isRuled('way free echo', $fx->controller)) {
            $this->askToPay('CARDNAME is sacrificed unless you pay its echo of :cost', $cost, $fx->affected->printed()->costItems['echo'] ?? [], [['type' => 'upkeep_paid', 'self' => true, 'event' => 'one:echoed']], [['type' => 'sacrifice', 'self' => true]], null, $fx->controller);
        }
    }

    /**
     * Asks a player to pay for something the effect that is being applied
     * leads to, next: an `optional_cost` like one a card says in words.
     *
     * @param string      $text  What to ask; `:cost` stands for the cost.
     * @param string      $mana
     * @param array[]     $items
     * @param array[]     $then  What happens if it is paid.
     * @param array[]     $else  What happens if it isn't, or can't be.
     * @param string|null $aim
     * @param int         $seat  Who is asked.
     *
     * @return void
     */
    private function askToPay(string $text, string $mana, array $items, array $then, array $else, ?string $aim, int $seat): void
    {
        $cost = implode(' and ', array_filter([$mana, $items === [] ? '' : self::sayItems($items)]));
        $this->nextSteps[] = [['type' => 'optional_cost', 'payer' => $seat, 'text' => str_replace(':cost', $cost, $text), 'mana' => $mana, 'items' => $items, 'then' => $then, 'else' => $else], $aim];
    }

    /** `sacrifice_unless_spent` */
    private function effectSacrificeUnlessSpent(EffectContext $fx): void
    {
        // Court Hussar: `When CARDNAME enters, sacrifice it unless {W} was spent to cast it.`
        if ($fx->self !== null && $fx->self->zone === GameObject::BATTLEFIELD && ! str_contains($fx->self->spent, $fx->effect['color'])) {
            $this->log("No {{$fx->effect['color']}} was spent to cast {$fx->self->name()}, so {$this->players[$fx->self->controller]->name} sacrifices it.");
            $this->sacrifice($fx->self);
        }
    }

    /** `pact` */
    private function effectPact(EffectContext $fx): void
    {
        $this->pacts[] = ['seat' => $fx->controller, 'cost' => $fx->effect['cost'], 'turn' => $this->turn, 'name' => $fx->source->name(), 'lose' => (bool) ($fx->effect['lose'] ?? false)];
    }

    /**
     * `you may discard a card. When you do, …`: its controller chooses, as with
     * `If you do, draw a card.`; see discard(). Everything else that a trigger
     * may ask for is an `optional_cost`.
     *
     * @param EffectContext $fx
     *
     * @return void
     */
    private function effectPay(EffectContext $fx): void
    {
        if ($this->players[$fx->controller]->hand !== []) {
            $this->pendingChoice = ['type' => 'discard', 'seat' => $fx->controller, 'count' => 1, 'next' => [], 'may' => true, 'then' => array_map(fn (array $then) => [$then, $fx->target], $fx->effect['then'])];
        }
    }

    /**
     * What follows once it is paid, as steps of their own: each may have a condition, or ask its player something.
     *
     * @param array[]     $then
     * @param string|null $target
     *
     * @return void
     */
    private function afterPaying(array $then, ?string $target): void
    {
        array_unshift($this->nextSteps, ...array_map(fn (array $effect) => [$effect, $target], $then));
    }

}
