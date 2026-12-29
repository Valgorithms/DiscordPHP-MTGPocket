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

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Selector;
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
    /** @var int[] IDs of tokens created by the most recent token-creation effect. */
    private array $lastCreatedTokens = [];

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
            $this->nowAttached($fx->self);
            $this->log("{$fx->self->name()} is attached to a Rebel token.");
        }
    }

    /** `living_weapon` */
    private function effectLivingWeapon(EffectContext $fx): void
    {
        if ($fx->self !== null && $fx->self->zone === GameObject::BATTLEFIELD) {
            $germ = $this->createToken(Tokens::creature(['Phyrexian', 'Germ'], ['B'], '0', '0'), $fx->controller);
            $fx->self->attachedTo = $germ->id;
            $this->nowAttached($fx->self);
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
        $fx->effect = self::withTokensChosen($fx->effect);
        if (isset($fx->effect['each'])) {
            // `Each player creates …`: in turn order.
            $seats = array_filter($this->turnOrderSeats(), fn (int $seat) => $fx->effect['each'] === 'player' || in_array($seat, $fx->opponents, true));
            if (array_filter($seats, fn (int $seat) => array_filter($this->replacements('create', $seat), fn (array $found) => isset($found[1]['may'])) !== []) !== []) {
                // One by one, as each of them may be asked something.
                array_unshift($this->nextSteps, ...array_map(fn (int $seat) => [array_diff_key($fx->effect, ['each' => true]), "p:{$seat}"], array_values($seats)));

                return;
            }
            foreach ($seats as $seat) {
                $this->createTokens($seat, $fx);
                $this->hasInvestigated($seat, $fx);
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
        if ($this->asksOtherTokens($for, $fx)) {
            return;
        }
        $this->createTokens($for, $fx);
        $this->hasInvestigated($for, $fx);
    }

    /** `Whenever you investigate, …`: once for each time (rule 701.16a). */
    private function hasInvestigated(int $seat, EffectContext $fx): void
    {
        for ($n = 0; $n < $fx->amount && ($fx->effect['investigates'] ?? false); $n++) {
            $this->tell('did:investigated', $seat);
        }
    }

    /**
     * Creates an effect's tokens for a player.
     *
     * @param int           $for
     * @param EffectContext $fx
     * @param array|null    $copy        What they are copies of, when they are.
     * @param bool          $transformed Whether they enter with their back face up.
     * @param GameObject|null $of        The object they are copies of.
     *
     * @return void
     */
    private function createTokens(int $for, EffectContext $fx, ?array $copy = null, bool $transformed = false, ?GameObject $of = null, ?string $firstRuleKey = null): void
    {
        $for = $this->tokenControllerInstead($for);
        $card = $copy ?? (array) $fx->effect['token'];
        $asked = $card;
        $requested = $copy !== null && ! isset($fx->effect['amount']) ? 1 : $fx->amount;
        $chosen = $fx->effect['tokensAs'] ?? [];
        if ($this->isStrictCr() && $firstRuleKey === null && $requested > 0) {
            $previewToken = $card;
            foreach ($chosen as [, $as]) {
                $previewToken = $as ?? $previewToken;
            }
            $createRules = $this->applicableCreateReplacements($for, $previewToken, array_column($chosen, 0));
            if (self::hasNonCommutingCreateReplacements($createRules)) {
                $labels = [];
                foreach ($createRules as $rKey => [$rHolder, $rRule]) {
                    $labels[$rKey] = $rHolder->name().': '.str_replace('CARDNAME', $rHolder->name(), (string) ($rRule['text'] ?? 'replace token creation'));
                }
                $this->pendingChoice = [
                    'type' => 'replacement_order',
                    'id' => $this->nextChoiceId++,
                    'seat' => $for,
                    'event' => 'create',
                    'options' => array_keys($createRules),
                    'labels' => $labels,
                    'for' => $for,
                    'effect' => $fx->effect,
                    'sourceId' => $fx->source->id,
                    'selfId' => $fx->self?->id,
                    'controller' => $fx->controller,
                    'x' => $fx->x,
                    'target' => $fx->target,
                    'affectedId' => $fx->affected?->id,
                    'amount' => $fx->amount,
                    'sourceIncarnation' => $fx->sourceIncarnation,
                    'copy' => $copy,
                    'transformed' => $transformed,
                    'ofId' => $of?->id,
                ];

                return;
            }
        }
        $made = $this->tokensInstead($for, $card, $requested, $chosen, $firstRuleKey);
        $count = array_sum(array_column($made, 1));
        // Copies that copy themselves double every turn, and all matches share one process.
        $room = max(0, self::MOST_TOKENS - count(array_filter($this->permanents($for), fn (GameObject $permanent) => $permanent->definition()->isToken())));
        if ($count > $room) {
            $count = $room;
            $this->log("{$this->players[$for]->name} can't have more than ".self::MOST_TOKENS.' tokens.');
        }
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
        // How each enters, which a copy of a land that asks for something on entry waits with.
        $attacking = $fx->effect['attacking'] ?? false;
        $entry = (($fx->effect['attach'] ?? false) ? ['attachedTo' => $fx->affected?->id] : [])
            // `… that's blocking that creature.`: one that attacks its controller, once blockers are declared.
            + (($fx->effect['blocking'] ?? false) && $fx->affected !== null && isset($this->attackers[$fx->affected->id]) && $fx->affected->controller !== $fx->controller ? ['blocking' => $fx->affected->id] : [])
            + ['haste' => $fx->effect['haste'] ?? false, 'tapped' => $attacking || ($fx->effect['tapped'] ?? false),
                // `… creature token that's tapped and attacking.`: attacking only once attackers are declared.
                'attacking' => $attacking && in_array($this->step, [Step::DeclareAttackers, Step::DeclareBlockers], true)]
            + $this->endStepState($fx->effect, $fx->source, $fx->controller, $fx->sourceIncarnation);
        if (($counters = $fx->effect['except']['counters'] ?? 0) !== 0) {
            $entry['counters'] = ['+1/+1' => $counters === 'X' ? $fx->x : $counters];
        }
        // A copy of an Aura enters attached too, or not at all: to what the other one enchants, or the first it can.
        if ($copy !== null && ($aura = CardDefinition::of($card))->isAura()) {
            $hosts = $this->mayEnchant($aura, $for);
            if ($hosts === []) {
                return;
            }
            $entry['attachedTo'] = in_array($of?->attachedTo, $hosts, true) ? $of->attachedTo : $hosts[0];
        }
        $this->creatingTokens = true;
        $created = [];
        $printed = $card;
        // Each of those that will be made, one after another, as far as there is room.
        $made = array_slice(array_merge(...array_map(fn (array $kind) => array_fill(0, min(self::MOST_TOKENS, $kind[1]), [$kind[0], $kind[2]]), $made)), 0, $count);
        foreach ($made as [$card, $own]) {
            $card = $card === $asked ? $printed : $card;
            $token = $own ? $this->createToken($card, $for, $entry, $transformed && $card === $printed) : $this->createToken($card, $for);
            $created[] = $token;
            if (! $own) {
                continue;
            }
            if (isset($fx->effect['counters'])) {
                $counters = is_array($fx->effect['counters']) ? $this->settled(self::knowingX(['type' => 'counter'] + $fx->effect['counters'], $fx->x), $fx->source, $fx->controller, $fx->target, $fx->sourceIncarnation)['amount'] : $fx->effect['counters'];
                $this->putCounters($token, $fx->effect['kind'] ?? '+1/+1', $counters === 'X' ? $fx->x : (int) $counters, $fx->controller);
            }
            match ($fx->effect['endCombat'] ?? null) {
                'sacrifice' => $this->sacrificeAtEndOfCombat[$token->id] = $token->incarnation,
                'exile' => $this->exileAtEndOfCombat[$token->id] = $token->incarnation,
                default => null,
            };
            // Dwarven Shortsword: `create a 2/2 red Dwarf creature token, then attach CARDNAME to it.`
            if (($fx->effect['attachSelf'] ?? false) && $fx->self !== null && $fx->self->zone === GameObject::BATTLEFIELD) {
                $fx->self->attachedTo = $token->id;
                $this->nowAttached($fx->self);
            }
        }
        $this->creatingTokens = false;
        $this->lastCreatedTokens = array_map(fn (GameObject $token) => $token->id, $created);
        foreach ($count > 0 ? $this->watchers($for) : [] as $permanent) {
            $this->eventAmount = $count;
            $this->trigger($permanent, 'you_create_tokens', $for);
            if (array_filter($created, fn (GameObject $token) => $token->id !== $permanent->id && $token->zone === GameObject::BATTLEFIELD && $this->isCreature($token)) !== []) {
                $this->trigger($permanent, 'creatures_enter_other', $for);
            }
        }
        $this->log("{$this->players[$for]->name} creates ".($copy !== null ? ($count === 1 ? 'a token copy' : "{$count} token copies").' of '.($created[0] ?? $fx->source)->name() : "{$count} {$card['name']}".($count === 1 ? '' : 's')).'.');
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
        $copy = $this->createToken(['power' => '1', 'toughness' => '1', 'name' => $fx->source->printed()->name] + $fx->source->copiable()->card, $fx->controller);
        $this->log("{$this->players[$fx->controller]->name} creates a 1/1 token copy of {$copy->name()}.");
    }

    /** `incubate` */
    private function effectIncubate(EffectContext $fx): void
    {
        for ($times = $fx->effect['often'] ?? 1; $times > 0; $times--) {
            $incubator = $this->createToken(['name' => 'Incubator Token', 'type' => 'Token Artifact — Incubator', 'types' => ['Artifact'], 'subtypes' => ['Incubator'], 'colors' => [], 'text' => '{2}: Transform Incubator Token.', 'manaCost' => null, 'layout' => 'transform',
                'back' => Tokens::creature(['Phyrexian'], [], '0', '0', true)], $fx->controller);
            $this->putCounters($incubator, '+1/+1', $fx->amount, $fx->controller);
            $this->log("{$this->players[$fx->controller]->name} incubates {$fx->amount}.");
        }
    }

    /** `copy_token` */
    private function effectCopyToken(EffectContext $fx): void
    {
        $fx->effect = self::withTokensChosen($fx->effect);
        // `For each token you control, create a token that's a copy of it.`
        $all = isset($fx->effect['of'])
            ? (str_starts_with($fx->effect['of'], 'exile ') ? $this->exiledCards(substr($fx->effect['of'], 6), $fx->source, $fx->controller, $fx->sourceIncarnation)
                : $this->selected(Selector::group($fx->effect['of']), $fx->controller, $fx->source)) : $this->oneCopied($fx->effect, $fx);
        if ($all !== [] && $this->asksOtherTokens($fx->controller, $fx)) {
            return;
        }
        foreach ($all as $of) {
            // An unmerged transforming copy keeps both faces and enters on the same face.
            $transformed = ! $of->faceDown && $of->mutations === [] && $of->transformed && ($of->printed()->card['layout'] ?? null) === 'transform';
            $this->createTokens($fx->controller, $fx, self::exceptedCard($this->copiableCard($of, true), $fx->effect['except'] ?? [], $fx->source), $transformed, $of);
        }
    }

    /** `populate` */
    private function effectPopulate(EffectContext $fx): void
    {
        $tokens = array_values(array_filter($this->permanents($fx->controller), fn (GameObject $o) => $o->definition()->isToken() && $this->isCreature($o)));
        $copy = ['type' => 'copy_token', 'sameTarget' => true];
        if (count($tokens) > 1) {
            $this->askForOne($fx->controller, $fx->source, 'populate', array_map(fn (GameObject $o) => $o->id, $tokens), false, $copy);
        } elseif ($tokens !== []) {
            $this->applyEffect($copy, $fx->source, $fx->self, $fx->controller, 0, "o:{$tokens[0]->id}:{$tokens[0]->incarnation}", $fx->sourceIncarnation);
        }
    }

    /** `become_copy` */
    private function effectBecomeCopy(EffectContext $fx): void
    {
        $of = $this->oneCopied($fx->effect, $fx)[0] ?? null;
        if ($of === null) {
            return;
        }
        $until = $fx->effect['until'] ?? null;
        $card = self::exceptedCard($this->copiableCard($of), $fx->effect['except'] ?? [], $fx->source);
        $who = match ($fx->effect['who'] ?? '') {
            '' => [isset($fx->effect['with']) ? $this->targetObject((string) $fx->effect['with']) : $fx->self],
            'that' => [$fx->affected],
            'host' => [$this->objects[$fx->source->attachedTo ?? -1] ?? null],
            default => array_filter($this->permanents(), fn (GameObject $o) => $o->id !== $of->id && (! isset($fx->effect['but']) || $o->id !== $fx->source->id)
                && $this->selects($o, Selector::described($fx->effect['who']), $fx->controller, $of)),
        };
        foreach (array_filter($who) as $object) {
            $lasts = $until === null || $until === 'end' ? $until === 'end' : [
                'until' => $until, 'seat' => $fx->controller, 'by' => $fx->source->id, 'incarnation' => $fx->sourceIncarnation ?? $fx->source->incarnation,
            ];
            // It never begins when what it waits for is over already (rule 611.2b).
            if (is_array($lasts) && ! $this->stillLasts($object, ['lasts' => $lasts])) {
                continue;
            }
            $this->log("{$object->name()} becomes a copy of {$of->name()}".match ($until) {
                null => '', 'end' => ' until end of turn', 'next turn' => " until {$this->players[$fx->controller]->name}'s next turn", default => ' for now',
            }.'.');
            $object->becomeCopy($card, $lasts);
        }
        $this->giveAbilities();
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
        $this->putCounters($army, '+1/+1', $fx->amount, $fx->controller);
        $this->happens('amassed', $fx->controller, $army);
        $this->log("{$this->players[$fx->controller]->name} amasses {$kind} {$fx->amount}.");
    }

    /** `job_select` */
    private function effectJobSelect(EffectContext $fx): void
    {
        // Job select: a 1/1 Hero token, and this Equipment attached to it.
        $hero = $this->createToken(Tokens::creature(['Hero'], [], '1', '1'), $fx->controller);
        if ($fx->self !== null) {
            $fx->self->attachedTo = $hero->id;
            $this->nowAttached($fx->self);
            $this->log("{$this->players[$fx->controller]->name} creates a Hero token, and {$fx->self->name()} is attached to it.");
        }
    }
}
