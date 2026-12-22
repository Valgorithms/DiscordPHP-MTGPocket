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
use MTGPocket\Game\Step;
use MTGPocket\Game\Tokens;

/**
 * Creating tokens, and keyword actions that create one.
 *
 * Used by {@see \MTGPocket\Game\Game}; each method applies the effect types named above it.
 *
 * @since 0.8.0
 */
trait TokenEffects
{
    /** `mobilize` */
    private function effectMobilize(EffectContext $fx): void
    {
        for ($i = 0; $i < $fx->amount; $i++) {
            $token = $this->createToken(Tokens::creature(['Warrior'], ['R'], '1', '1'), $fx->controller);
            $token->tapped = true;
            $token->alt = 'temporary';
            if ($this->step === Step::DeclareAttackers || $this->step === Step::DeclareBlockers) {
                $this->attackers[$token->id] = true;
            }
        }
        $this->log("{$this->players[$fx->controller]->name} creates {$fx->amount} attacking Warrior token".($fx->amount === 1 ? '' : 's').'.');
    }

    /** `for_mirrodin` */
    private function effectForMirrodin(EffectContext $fx): void
    {
        // For Mirrodin! (rule 702.163): a 2/2 red Rebel token to carry it.
        if ($fx->self !== null && $fx->self->zone === GameObject::BATTLEFIELD) {
            $rebel = $this->createToken(Tokens::creature(['Rebel'], ['R'], '2', '2'), $fx->controller);
            $fx->self->attachedTo = $rebel->id;
            $this->log("{$fx->self->name()} is attached to a Rebel token.");
        }
    }

    /** `living_weapon` */
    private function effectLivingWeapon(EffectContext $fx): void
    {
        if ($fx->self !== null && $fx->self->zone === GameObject::BATTLEFIELD) {
            $germ = $this->createToken(Tokens::creature(['Phyrexian', 'Germ'], ['B'], '0', '0'), $fx->controller);
            $fx->self->attachedTo = $germ->id;
            $this->log("{$fx->self->name()} is attached to a Germ token.");
        }
    }

    /** `fabricate` */
    private function effectFabricate(EffectContext $fx): void
    {
        if ($fx->self === null) {
            $this->fabricateServos($fx->source, $fx->controller, $fx->amount);

            return;
        }
        $this->pendingChoice = [
            'type' => 'fabricate', 'id' => $this->nextChoiceId++, 'seat' => $fx->controller,
            'object' => $fx->source->id, 'incarnation' => $fx->sourceIncarnation ?? $fx->source->incarnation,
            'count' => $fx->amount, 'label' => $fx->source->name(), 'options' => ['counters', 'servos'],
        ];
    }

    /** `token` */
    private function effectToken(EffectContext $fx): void
    {
        if (isset($fx->effect['each'])) {
            // `Each player creates …`: in turn order.
            foreach (array_filter($this->turnOrderSeats(), fn (int $seat) => $fx->effect['each'] === 'player' || in_array($seat, $fx->opponents, true)) as $seat) {
                $this->createTokens($seat, $fx);
            }

            return;
        }
        $for = match (true) {
            // `Target opponent creates …`, `That player creates …`.
            $fx->target !== null && str_starts_with($fx->target, 'p:') => (int) substr($fx->target, 2),
            // `Whenever a creature dies, its controller creates …`
            isset($fx->effect['toController'], $fx->effect['thatObject']) => ($this->objects[$fx->effect['thatObject']] ?? null)?->controller ?? $fx->controller,
            // Beast Within: the destroyed permanent's last controller.
            isset($fx->effect['toController']) && $fx->target !== null && str_starts_with($fx->target, 'o:') => ($this->objects[(int) explode(':', $fx->target)[1]] ?? null)?->controller ?? $fx->controller,
            default => $fx->controller,
        };
        $this->createTokens($for, $fx);
    }

    /** Creates an effect's tokens for a player. */
    private function createTokens(int $for, EffectContext $fx): void
    {
        $card = (array) $fx->effect['token'];
        foreach (['power', 'toughness'] as $stat) {
            // `Create an X/X … token`: the X of the spell; one that is counted is a number by now.
            if (($card[$stat] ?? null) === 'X') {
                $card[$stat] = (string) $fx->x;
            }
        }
        // A Role enters attached, or not at all (rule 303.4g).
        if (($fx->effect['attach'] ?? false) && ($fx->affected === null || $fx->affected->zone !== GameObject::BATTLEFIELD || ! $this->isCreature($fx->affected))) {
            return;
        }
        $this->creatingTokens = true;
        $created = [];
        for ($i = 0; $i < $fx->amount; $i++) {
            $token = $this->createToken($card, $for, ($fx->effect['attach'] ?? false) ? ['attachedTo' => $fx->affected?->id] : []);
            $created[] = $token;
            if (isset($fx->effect['counters'])) {
                $counters = is_array($fx->effect['counters']) ? $this->settled(['type' => 'counter'] + $fx->effect['counters'], $fx->source, $fx->controller, $fx->target, $fx->sourceIncarnation)['amount'] : $fx->effect['counters'];
                $token->addCounters('+1/+1', $counters === 'X' ? $fx->x : (int) $counters);
            }
            if ($fx->effect['haste'] ?? false) {
                $token->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => ['haste']];
            }
            foreach ($this->endStepState($fx->effect, $fx->source, $fx->controller, $fx->sourceIncarnation) as $key => $value) {
                $token->$key = $value;
            }
            match ($fx->effect['endCombat'] ?? null) {
                'sacrifice' => $this->sacrificeAtEndOfCombat[$token->id] = $token->incarnation,
                'exile' => $this->exileAtEndOfCombat[$token->id] = $token->incarnation,
                default => null,
            };
            if ($fx->effect['tapped'] ?? false) {
                $token->tapped = true;
            }
            // `… creature token that's tapped and attacking.`: attacking only once attackers are declared.
            if ($fx->effect['attacking'] ?? false) {
                $token->tapped = true;
                if ($this->step === Step::DeclareAttackers || $this->step === Step::DeclareBlockers) {
                    $this->attackers[$token->id] = true;
                }
            }
            // Dwarven Shortsword: `create a 2/2 red Dwarf creature token, then attach CARDNAME to it.`
            if (($fx->effect['attachSelf'] ?? false) && $fx->self !== null && $fx->self->zone === GameObject::BATTLEFIELD) {
                $fx->self->attachedTo = $token->id;
            }
        }
        $this->creatingTokens = false;
        foreach ($fx->amount > 0 ? $this->permanents($for) : [] as $permanent) {
            $this->eventAmount = $fx->amount;
            $this->trigger($permanent, 'you_create_tokens', $for);
            if (array_filter($created, fn (GameObject $token) => $token->id !== $permanent->id && $token->zone === GameObject::BATTLEFIELD && $this->isCreature($token)) !== []) {
                $this->trigger($permanent, 'creatures_enter_other', $for);
            }
        }
        $this->log("{$this->players[$for]->name} creates {$fx->amount} {$fx->effect['token']['name']}".($fx->amount === 1 ? '' : 's').'.');
    }

    /** `embalm` */
    private function effectEmbalm(EffectContext $fx): void
    {
        // A token copy that's a Zombie with no mana cost: 4/4 and black when eternalized, white when embalmed.
        $printed = $fx->source->printed();
        $copy = $this->createToken(array_merge($printed->card, [
            'name' => $printed->name,
            'manaCost' => null,
            'colors' => $fx->effect['way'] === 'eternalize' ? ['B'] : ['W'],
            'type' => $printed->card['type'].(in_array('Zombie', $printed->subtypes, true) ? '' : ' Zombie'),
            'subtypes' => array_values(array_unique([...$printed->subtypes, 'Zombie'])),
        ], $fx->effect['way'] === 'eternalize' ? ['power' => '4', 'toughness' => '4'] : []), $fx->controller);
        $this->log("{$this->players[$fx->controller]->name} creates a token copy of {$copy->name()} ({$fx->effect['way']}).");
    }

    /** `offspring` */
    private function effectOffspring(EffectContext $fx): void
    {
        // A 1/1 token copy of the creature (rule 702.175).
        $copy = $this->createToken(['power' => '1', 'toughness' => '1', 'name' => $fx->source->printed()->name] + $fx->source->printed()->card, $fx->controller);
        $this->log("{$this->players[$fx->controller]->name} creates a 1/1 token copy of {$copy->name()}.");
    }

    /** `incubate` */
    private function effectIncubate(EffectContext $fx): void
    {
        $incubator = $this->createToken(['name' => 'Incubator Token', 'type' => 'Token Artifact — Incubator', 'types' => ['Artifact'], 'subtypes' => ['Incubator'], 'colors' => [], 'text' => '{2}: Transform Incubator Token.', 'manaCost' => null, 'layout' => 'transform',
            'back' => Tokens::creature(['Phyrexian'], [], '0', '0', true)], $fx->controller);
        $incubator->addCounters('+1/+1', $fx->amount);
        $this->log("{$this->players[$fx->controller]->name} incubates {$fx->amount}.");
    }

    /** `copy_token` */
    private function effectCopyToken(EffectContext $fx): void
    {
        // An unmerged transforming copy keeps both faces and enters on the same face.
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD) {
            $copyCard = $fx->affected->printed()->card;
            if ($fx->affected->faceDown && in_array($fx->affected->printed()->morph['kind'] ?? null, ['morph', 'megamorph', 'disguise'], true)) {
                // Copy face-down characteristics, not our synthetic turn-up action.
                // Disguise's ward is copiable (702.168b, 708.2).
                $copyCard = array_replace($fx->affected->printed()->faceDownCard(), [
                    'name' => '',
                    'text' => $fx->affected->printed()->morph['kind'] === 'disguise' ? 'Ward {2}' : '',
                ]);
            }
            $copy = $this->createToken(
                $copyCard,
                $fx->controller,
                ['haste' => $fx->effect['haste'] ?? false] + $this->endStepState($fx->effect, $fx->source, $fx->controller, $fx->sourceIncarnation),
                transformed: ! $fx->affected->faceDown && $fx->affected->mutations === [] && $fx->affected->transformed && ($fx->affected->card['layout'] ?? null) === 'transform'
            );
            $this->log("{$this->players[$fx->controller]->name} creates a token copy of {$copy->name()}.");
        }
    }

    /** `amass` */
    private function effectAmass(EffectContext $fx): void
    {
        // An Army you control, or a new 0/0 black Army token of that subtype.
        $army = null;
        foreach ($this->permanents($fx->controller) as $object) {
            if ($this->isCreature($object) && in_array('Army', $object->definition()->subtypes, true)) {
                $army = $object;
                break;
            }
        }
        $kind = $fx->effect['subtype'] ?? 'Zombie';
        $army ??= $this->createToken(['name' => "{$kind} Army Token", 'type' => "Token Creature — {$kind} Army", 'types' => ['Creature'], 'subtypes' => [$kind, 'Army'], 'colors' => ['B'], 'power' => '0', 'toughness' => '0', 'text' => '', 'manaCost' => null], $fx->controller);
        $army->addCounters('+1/+1', $fx->amount);
        $this->log("{$this->players[$fx->controller]->name} amasses {$kind} {$fx->amount}.");
    }

    /** `job_select` */
    private function effectJobSelect(EffectContext $fx): void
    {
        // Job select: a 1/1 Hero token, and this Equipment attached to it.
        $hero = $this->createToken(Tokens::creature(['Hero'], [], '1', '1'), $fx->controller);
        if ($fx->self !== null) {
            $fx->self->attachedTo = $hero->id;
            $this->log("{$this->players[$fx->controller]->name} creates a Hero token, and {$fx->self->name()} is attached to it.");
        }
    }
}
