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

    /** `sac_unless` */
    private function effectSacUnless(EffectContext $fx): void
    {
        // Paid when its controller can, else sacrificed.
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD) {
            if (($payment = $this->payFor($fx->controller, $fx->effect['cost'])) !== null) {
                $this->pay($fx->controller, $payment, ['kind' => 'resolution']);
                $this->log("{$this->players[$fx->controller]->name} pays {$fx->effect['cost']} for {$fx->affected->name()}.");
            } else {
                $this->log("{$this->players[$fx->controller]->name} sacrifices {$fx->affected->name()}.");
                $this->sacrifice($fx->affected);
            }
        }
    }

    /** `cumulative_upkeep` */
    private function effectCumulativeUpkeep(EffectContext $fx): void
    {
        // Cumulative upkeep: an age counter, then its cost once for each, paid when its controller can, or sacrificed (rule 702.24a).
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD) {
            $this->putCounters($fx->affected, 'age', 1, $fx->controller);
            $cost = str_repeat($fx->affected->definition()->altCosts['cumulative'], $fx->affected->counter('age'));
            // `Cumulative upkeep—Sacrifice a creature.`: as many as it has counters.
            $items = array_map(fn (array $item) => ['n' => $item['n'] * $fx->affected->counter('age')] + $item, $fx->affected->definition()->costItems['cumulative'] ?? []);
            if ($this->costPlan($fx->controller, $fx->affected, $items) !== null
                && ($payment = $this->payFor($fx->controller, $cost, 0, $this->costReserved($fx->controller, $fx->affected, $items))) !== null) {
                $this->pay($fx->controller, $payment, ['kind' => 'resolution']);
                $this->log("{$this->players[$fx->controller]->name} pays {$fx->affected->name()}'s cumulative upkeep".($cost === '' ? '' : " of {$cost}").'.');
                if ($items !== []) {
                    $this->payItems($fx->controller, $fx->affected, $items, $fx->affected->name());
                }
            } else {
                $this->log("{$this->players[$fx->controller]->name} sacrifices {$fx->affected->name()} (cumulative upkeep).");
                $this->sacrifice($fx->affected);
            }
        }
    }

    /** `echo` */
    private function effectEcho(EffectContext $fx): void
    {
        // Echo: paid when its controller can, otherwise sacrificed (rule 702.30a).
        if ($fx->affected !== null && ! $fx->affected->echoPaid && $fx->affected->zone === GameObject::BATTLEFIELD) {
            $fx->affected->echoPaid = true;
            if (($payment = $this->wayPayment($fx->controller, $fx->affected, 'echo', $fx->affected->definition()->altCosts['echo'])) !== null) {
                $this->pay($fx->controller, $payment, ['kind' => 'resolution']);
                $this->payWay($fx->controller, $fx->affected, 'echo');
                $this->log("{$this->players[$fx->controller]->name} pays echo for {$fx->affected->name()}.");
            } else {
                $this->log("{$this->players[$fx->controller]->name} sacrifices {$fx->affected->name()} (echo).");
                $this->sacrifice($fx->affected);
            }
        }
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

    /** `pay_transform` */
    private function effectPayTransform(EffectContext $fx): void
    {
        // `At the beginning of your first main phase, you may pay {N}. If you do, transform CARDNAME.`: paid when it can be.
        if ($fx->self !== null && $fx->self->zone === GameObject::BATTLEFIELD && ! $fx->self->transformed && ($payment = $this->payFor($fx->controller, $fx->effect['cost'])) !== null) {
            if ($this->pay($fx->controller, $payment, ['kind' => 'resolution'])) {
                $this->pendingChoice['nestedSteps'] = [[['type' => 'paid_transform', 'self' => true, 'cost' => $fx->effect['cost']], null]];

                return;
            }
        } else {
            return;
        }
        $this->effectPaidTransform($fx);
    }

    /** `paid_transform` */
    private function effectPaidTransform(EffectContext $fx): void
    {
        if ($fx->self !== null && $fx->self->zone === GameObject::BATTLEFIELD) {
            $this->log("{$this->players[$fx->controller]->name} pays {$fx->effect['cost']}.");
            $this->turnOver($fx->self);
        }
    }
}
