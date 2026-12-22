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

    /** `pay` */
    private function effectPay(EffectContext $fx): void
    {
        // `you may pay any amount of {E}. …`: all of it, and X is what was paid.
        if ($fx->effect['cost'] === 'any {E}') {
            if (($paid = $this->players[$fx->controller]->energy) > 0) {
                $this->players[$fx->controller]->energy = 0;
                $this->log("{$this->players[$fx->controller]->name} pays {$paid} energy for {$fx->source->name()}.");
                foreach ($fx->effect['then'] as $then) {
                    $this->applyEffect($then, $fx->source, $fx->self, $fx->controller, $paid, $fx->target, $fx->sourceIncarnation);
                }
            }

            return;
        }
        // `you may exert CARDNAME. When you do, …` (rule 701.43): always, while it is still on the battlefield; it skips its controller's next untap step.
        if ($fx->effect['cost'] === 'exert') {
            if ($fx->self !== null && $fx->self->zone === GameObject::BATTLEFIELD) {
                $fx->self->frozen = true;
                $this->log("{$this->players[$fx->controller]->name} exerts {$fx->self->name()}.");
                foreach ($fx->effect['then'] as $then) {
                    $this->applyEffect($then, $fx->source, $fx->self, $fx->controller, $fx->x, $fx->target, $fx->sourceIncarnation);
                }
            }

            return;
        }
        // `you may behold a Dragon. If you do, …`: a Dragon card in your hand or a Dragon you control, whenever there is one.
        if (preg_match('/^behold (\w+)$/', $fx->effect['cost'], $m)) {
            $beheld = array_filter(
                [...array_map(fn (int $id) => $this->objects[$id], $this->players[$fx->controller]->hand), ...$this->permanents($fx->controller)],
                fn (GameObject $o) => $o->id !== $fx->source->id && in_array($m[1], $o->definition()->subtypes, true)
            );
            if ($beheld !== []) {
                $this->log("{$this->players[$fx->controller]->name} beholds ".reset($beheld)->name()." for {$fx->source->name()}.");
                foreach ($fx->effect['then'] as $then) {
                    $this->applyEffect($then, $fx->source, $fx->self, $fx->controller, $fx->x, $fx->target, $fx->sourceIncarnation);
                }
            }

            return;
        }
        // `you may discard a card. When you do, …`: its controller chooses, as with `If you do, draw a card.`; see discard().
        if ($fx->effect['cost'] === 'discard') {
            if ($this->players[$fx->controller]->hand !== []) {
                $this->pendingChoice = ['type' => 'discard', 'seat' => $fx->controller, 'count' => 1, 'next' => [], 'may' => true, 'then' => array_map(fn (array $then) => [$then, $fx->target], $fx->effect['then'])];

                return;
            }

            return;
        }
        // `you may sacrifice a Food (it, CARDNAME). If you do, …`, `you may mill two cards. …`: whenever it can.
        // `you may pay 2 life. …`: while 10 or more life would be left.
        if (preg_match('/^(?:sacrifice (?:self|((?:other )?(?:sub:\w+|\{.+\})))|mill (\d+)|life (\d+))$/', $fx->effect['cost'], $m)) {
            $paid = match (true) {
                ($m[1] ?? '') !== '' => $this->fodder($fx->controller, $fx->source, (str_starts_with($m[1], 'other ') ? 'other ' : 'any ').preg_replace('/^(?:other )?(?:sub:)?/', '', $m[1])),
                ($m[2] ?? '') !== '' => true,
                ($m[3] ?? '') !== '' => $this->players[$fx->controller]->life - (int) $m[3] >= 10,
                default => $fx->self !== null && $fx->self->zone === GameObject::BATTLEFIELD && $fx->self->controller === $fx->controller ? $fx->self : null,
            };
            if ($paid === null || $paid === false) {
                return;
            }
            if ($paid instanceof GameObject) {
                $this->log("{$this->players[$fx->controller]->name} sacrifices {$paid->name()} for {$fx->source->name()}.");
                $fx->effect['then'] = $this->telling($fx->effect['then'], 'sacrificed', $this->pinTarget("o:{$paid->id}"));
                $this->sacrifice($paid);
            } elseif (($m[2] ?? '') !== '') {
                $this->mill($fx->controller, (int) $m[2]);
            } else {
                $this->players[$fx->controller]->life -= (int) $m[3];
                $this->lostLife($fx->controller, (int) $m[3]);
                $this->log("{$this->players[$fx->controller]->name} pays {$m[3]} life for {$fx->source->name()}.");
            }
            foreach ($fx->effect['then'] as $then) {
                $this->applyEffect($then, $fx->source, $fx->self, $fx->controller, $fx->x, $fx->target, $fx->sourceIncarnation);
            }

            return;
        }
        // `When CARDNAME dies, you may exile it. If you do, …`: while it is still that card in the graveyard.
        if ($fx->effect['cost'] === 'exile self') {
            if ($fx->affected !== null && $fx->affected->zone === GameObject::GRAVEYARD) {
                $this->log("{$this->players[$fx->controller]->name} exiles {$fx->affected->name()} from their graveyard.");
                $this->moveTo($fx->affected, GameObject::EXILE);
                foreach ($fx->effect['then'] as $then) {
                    $this->applyEffect($then, $fx->source, $fx->self, $fx->controller, $fx->x, $fx->target, $fx->sourceIncarnation);
                }
            }

            return;
        }
        // `you may exile a card from your graveyard. If you do, …`: lands first, then the lowest mana value; see graveFodder().
        // `you may return a land you control to its owner's hand. …`: only a land already tapped for mana.
        if (preg_match('/^(?:exile grave (\d+)|bounce land)$/', $fx->effect['cost'], $m)) {
            if (($m[1] ?? '') !== '') {
                if (($exiled = $this->graveFodder($fx->controller, (int) $m[1])) === null) {
                    return;
                }
                foreach ($exiled as $card) {
                    $this->moveTo($card, GameObject::EXILE);
                }
                $this->log("{$this->players[$fx->controller]->name} exiles ".implode(', ', array_map(fn (GameObject $c) => $c->name(), $exiled))." from their graveyard for {$fx->source->name()}.");
            } else {
                $lands = array_values(array_filter($this->permanents($fx->controller), fn (GameObject $o) => $o->tapped && $o->definition()->isLand()));
                if ($lands === []) {
                    return;
                }
                $this->log("{$this->players[$fx->controller]->name} returns {$lands[0]->name()} to their hand for {$fx->source->name()}.");
                $this->moveTo($lands[0], GameObject::HAND);
            }
            foreach ($fx->effect['then'] as $then) {
                $this->applyEffect($then, $fx->source, $fx->self, $fx->controller, $fx->x, $fx->target, $fx->sourceIncarnation);
            }

            return;
        }
        // `you may forage. If you do, …`: three cards from your graveyard, else a Food, whenever it can.
        if ($fx->effect['cost'] === 'forage') {
            $exiled = $this->graveFodder($fx->controller, 3);
            $food = $exiled === null ? $this->fodder($fx->controller, $fx->source, 'any Food') : null;
            if ($exiled !== null || $food !== null) {
                foreach ($exiled ?? [] as $card) {
                    $this->moveTo($card, GameObject::EXILE);
                }
                if ($food !== null) {
                    $this->sacrifice($food);
                }
                $this->log("{$this->players[$fx->controller]->name} forages for {$fx->source->name()}.");
                $this->foraged($fx->controller);
                foreach ($fx->effect['then'] as $then) {
                    $this->applyEffect($then, $fx->source, $fx->self, $fx->controller, $fx->x, $fx->target, $fx->sourceIncarnation);
                }
            }

            return;
        }
        // `you may tap an untapped creature you control. If you do, …`: the weakest one, whenever there is one.
        if (preg_match('/^tap (creature|artifact)( other)?$/', $fx->effect['cost'], $m)) {
            $tapped = $this->weakest($fx->controller, fn (GameObject $o) => ! $o->tapped && (($m[2] ?? '') === '' || $o->id !== $fx->source->id)
                && ($m[1] === 'creature' ? $this->isCreature($o) : $o->definition()->is('Artifact')));
            if ($tapped !== null) {
                $tapped->tapped = true;
                $this->log("{$this->players[$fx->controller]->name} taps {$tapped->name()} for {$fx->source->name()}.");
                foreach ($fx->effect['then'] as $then) {
                    $this->applyEffect($then, $fx->source, $fx->self, $fx->controller, $fx->x, $fx->target, $fx->sourceIncarnation);
                }
            }

            return;
        }
        // `you may collect evidence 4. If you do, …`: when the graveyard has enough, highest mana values first; see evidence().
        if (preg_match('/^evidence (\d+)$/', $fx->effect['cost'], $m)) {
            if (($evidence = $this->evidence($fx->controller, $fx->source->id, (int) $m[1])) !== null) {
                foreach ($evidence as $exiled) {
                    $this->moveTo($this->objects[$exiled], GameObject::EXILE);
                }
                $this->log("{$this->players[$fx->controller]->name} collects evidence {$m[1]} for {$fx->source->name()}.");
                foreach ($fx->effect['then'] as $then) {
                    $this->applyEffect($then, $fx->source, $fx->self, $fx->controller, $fx->x, $fx->target, $fx->sourceIncarnation);
                }
            }

            return;
        }
        // `you may sacrifice another creature. If you do, …`: only something cheap to lose, a token or a small creature.
        if (preg_match('/^sacrifice (\w+)( other)?$/', $fx->effect['cost'], $m)) {
            $fodder = $this->weakest($fx->controller, fn (GameObject $o) => (($m[2] ?? '') === '' || $o->id !== $fx->source->id)
                && ($m[1] === 'permanent' || ($m[1] === 'creature' ? $this->isCreature($o) : $o->definition()->is(ucfirst($m[1])))));
            if ($fodder !== null && ($fodder->definition()->isToken() || ($this->isCreature($fodder) && $this->power($fodder) + $this->toughness($fodder) <= 2))) {
                $this->log("{$this->players[$fx->controller]->name} sacrifices {$fodder->name()} for {$fx->source->name()}.");
                $fx->effect['then'] = $this->telling($fx->effect['then'], 'sacrificed', $this->pinTarget("o:{$fodder->id}"));
                $this->sacrifice($fodder);
                foreach ($fx->effect['then'] as $then) {
                    $this->applyEffect($then, $fx->source, $fx->self, $fx->controller, $fx->x, $fx->target, $fx->sourceIncarnation);
                }
            }

            return;
        }
        // `you may pay {2}{G}. If you do, …`: paid when it can be; `{E}{E}` from its controller's energy.
        $energy = str_contains($fx->effect['cost'], '{E}') ? substr_count($fx->effect['cost'], '{E}') : 0;
        if ($energy > 0 ? $this->players[$fx->controller]->energy >= $energy : ($payment = $this->payFor($fx->controller, $fx->effect['cost'])) !== null) {
            if ($energy > 0) {
                $this->players[$fx->controller]->energy -= $energy;
            } else {
                if ($this->pay($fx->controller, $payment, ['kind' => 'resolution'])) {
                    $this->pendingChoice['nestedSteps'] = array_map(fn (array $next) => [$next, $fx->target], $fx->effect['then']);

                    return;
                }
            }
            $this->log("{$this->players[$fx->controller]->name} pays {$fx->effect['cost']} for {$fx->source->name()}.");
            $remaining = $fx->effect['then'];
            while ($remaining !== []) {
                $then = array_shift($remaining);
                if ($this->applyEffect($then, $fx->source, $fx->self, $fx->controller, $fx->x, $fx->target, $fx->sourceIncarnation)) {
                    $this->pendingChoice['nestedSteps'] = array_merge(
                        $this->pendingChoice['nestedSteps'] ?? [],
                        array_map(fn (array $next) => [$next, $fx->target], $remaining)
                    );

                    return;
                }
            }
        }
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
            $before = $fx->self->name();
            $fx->self->transformed = true;
            $this->log("{$this->players[$fx->controller]->name} pays {$fx->effect['cost']}, and {$before} transforms into {$fx->self->name()}.");
            $this->tell('one:turned', $fx->self->controller, $fx->self);
        }
    }
}
