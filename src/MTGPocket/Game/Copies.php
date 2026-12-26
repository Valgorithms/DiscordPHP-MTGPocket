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

/**
 * What a copy of an object is, and what enters or becomes one (rule 707);
 * see {@see CopyText} for how its differences are read.
 *
 * Used by {@see Game}.
 *
 * @since 0.8.0
 */
trait Copies
{
    /**
     * The card data a copy of an object has: its copiable values, never its
     * counters, attachments or what lasts until end of turn (rule 707.2).
     * Only a token has both faces of a transforming one.
     *
     * @param GameObject $object
     * @param bool       $token  Whether a token is to be the copy.
     *
     * @return array<string, mixed>
     */
    private function copiableCard(GameObject $object, bool $token = false): array
    {
        $printed = $object->copiable();
        if ($object->faceDown) {
            // Copy face-down characteristics, not our synthetic turn-up action.
            // The ward of disguise and cloak is copiable (702.168b, 708.2).
            $down = $printed->faceDownCard($object->veil);

            return array_replace($down, ['name' => '', 'text' => str_ends_with($down['text'], 'Ward {2}') ? 'Ward {2}' : '']);
        }

        // Of a melded permanent, what the two are together (rule 712.4d).
        if ($object->melded && ! $object->isCopying()) {
            return $printed->melded->card;
        }
        if ($token) {
            return $printed->card;
        }

        return array_diff_key(($object->transformed ? $printed->back : null)?->card ?? $printed->card, ['back' => true, 'token' => true]);
    }

    /**
     * What an effect copies, as it is or as it last was (rule 608.2h).
     *
     * @param array                 $effect
     * @param Effects\EffectContext $fx
     *
     * @return GameObject|null
     */
    private function copied(array $effect, Effects\EffectContext $fx): ?GameObject
    {
        return match (true) {
            // `that creature becomes a copy of CARDNAME`: another than what the effect is about.
            ($effect['from'] ?? '') === 'self' => $fx->source,
            ($effect['from'] ?? '') === 'with' => $this->targetObject((string) $effect['with']),
            in_array($effect['from'] ?? '', ['target', 'among'], true) => $this->targetObject((string) $fx->target),
            isset($effect['thatObject']) && ! isset($effect['from']) => $this->objects[$effect['thatObject']] ?? null,
            (bool) ($effect['self'] ?? false) => $fx->source,
            isset($effect['exiled']) => $this->exiledCards(self::paidX($effect['exiled'], $fx->x), $fx->source, $fx->controller, $fx->sourceIncarnation)[0] ?? null,
            // The card an earlier instruction moved is a new object by now.
            ($effect['sameTarget'] ?? false) && $fx->target !== null && str_starts_with($fx->target, 'o:') => $this->objects[(int) explode(':', $fx->target)[1]] ?? null,
            default => $fx->affected,
        };
    }

    /**
     * The one an effect copies, once its player has chosen among the cards
     * it may be: `a copy of a creature card exiled with CARDNAME`.
     *
     * @param array                 $effect
     * @param Effects\EffectContext $fx
     *
     * @return GameObject[] None while that waits for its player.
     */
    private function oneCopied(array $effect, Effects\EffectContext $fx): array
    {
        $of = $effect['exiled'] ?? null;
        if ($of !== null && ! str_starts_with($of, 'one ')) {
            $cards = array_values($this->exiledCards(self::paidX($of, $fx->x), $fx->source, $fx->controller, $fx->sourceIncarnation));
            if (count($cards) > 1) {
                $this->askForOne($fx->controller, $fx->source, 'one', array_map(fn (GameObject $o) => $o->id, $cards), false, ['picked' => true] + array_diff_key($effect, ['exiled' => true]));
            }

            return count($cards) === 1 ? $cards : [];
        }

        return array_values(array_filter([isset($effect['picked']) ? $this->objects[(int) (explode(':', (string) $fx->target)[1] ?? -1)] ?? null : $this->copied($effect, $fx)]));
    }

    /**
     * What a permanent may enter as a copy of, as it is now.
     *
     * @param array      $as         See {@see CopyText::entersAsCopy()}.
     * @param int        $controller Who puts it onto the battlefield.
     * @param GameObject $object     The permanent itself, which is not one of them.
     *
     * @return int[]
     */
    private function mayEnterAs(array $as, int $controller, GameObject $object): array
    {
        if (isset($as['if']) && ! $this->conditionMet($as['if'], $object, $controller)) {
            return [];
        }
        $as['of'] = $this->countedOut($as['of'], $object, $controller);
        $cards = $as['graveyard'] ? array_merge(...array_map(fn (GamePlayer $player) => $player->graveyard, array_values($this->players))) : $this->battlefield;

        return array_values(array_filter($cards, fn (int $id) => $id !== $object->id && ($as['graveyard']
            ? $this->objectFits($this->objects[$id], $as['of'], null, $object) : $this->selects($this->objects[$id], Selector::described($as['of']), $controller, $object))));
    }

    /**
     * What a permanent enters as a copy of because something else says so:
     * `Creatures you control enter as a copy of CARDNAME.`
     *
     * @param CardDefinition $card       What would enter.
     * @param int            $controller
     *
     * @return GameObject|null
     */
    private function mustEnterAs(CardDefinition $card, int $controller): ?GameObject
    {
        foreach ($this->permanents($controller) as $object) {
            foreach ($object->definition()->keywords as $keyword) {
                if (! str_starts_with($keyword, TextParser::ENTER_AS)) {
                    continue;
                }
                [$whom, $kind] = explode(' ', substr($keyword, strlen(TextParser::ENTER_AS)), 2);
                $of = $whom === 'self' ? $object : $this->objects[$object->attachedTo ?? -1] ?? null;
                // As it would be on the battlefield (rule 614.12).
                if ($of !== null && Selector::fits(Selector::described($kind), fn (string $term) => Selector::cardTerm($card, $term))) {
                    return $of;
                }
            }
        }

        return null;
    }

    /**
     * What an Aura that enters as a copy can enchant (rule 303.4f).
     *
     * @param CardDefinition $card
     * @param int            $controller
     *
     * @return int[]
     */
    private function mayEnchant(CardDefinition $card, int $controller): array
    {
        return array_values(array_filter($this->battlefield, fn (int $id) => $this->matchesKind($this->objects[$id], $card->aura['enchant'] ?? 'permanent', $controller)));
    }

    /** Which permanents an Aura or Equipment can be attached to as it enters: only some of them, when what puts it there says so. */
    private function mayBePutOn(CardDefinition $card, array $entry): array
    {
        $hosts = $card->isAura() ? $this->mayEnchant($card, $entry['controller']) : array_values(array_filter($this->battlefield, fn (int $id) => $this->isCreature($this->objects[$id])));
        if (! isset($entry['entryState']['puton'])) {
            return $hosts;
        }
        [$which, $controller, $source] = $entry['entryState']['puton'];

        return array_values(array_filter($hosts, fn (int $id) => $this->selects($this->objects[$id], Selector::group($which), $controller, $this->objects[$source])));
    }

    /**
     * Has a player choose one of several objects; {@see choosePick()} takes the answer.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param string     $why   `populate`, `copy`, `enchant`, `hand`, `source`, `several` or `one`, for the prompt.
     * @param int[]      $cards
     * @param bool       $may   Whether choosing none is an answer.
     * @param array|null $then  The effect to apply to the one chosen; null when the source is entering.
     *
     * @return void
     */
    private function askForOne(int $seat, GameObject $source, string $why, array $cards, bool $may, ?array $then = null): void
    {
        $this->pendingChoice = ['type' => 'pick', 'id' => $this->nextChoiceId++, 'seat' => $seat, 'object' => $source->id, 'label' => $source->name(), 'why' => $why, 'cards' => $cards, 'may' => $may, 'then' => $then];
    }

    /**
     * Answers a pending choice of one object: which token to populate, or what
     * a permanent enters as a copy of. Stale and illegal answers change nothing.
     *
     * @param int      $seat
     * @param int      $choiceId Identity from choiceAwaiting().
     * @param int|null $card     One of choiceAwaiting()['cards'], or null for none.
     *
     * @throws GameException
     *
     * @return void
     */
    public function choosePick(int $seat, int $choiceId, ?int $card): void
    {
        $choice = $this->pendingChoice;
        if ($this->stage !== self::PLAYING || $choice === null || $choice['type'] !== 'pick' || $choice['seat'] !== $seat || $choice['id'] !== $choiceId) {
            throw new GameException('That choice is no longer available to you.');
        }
        if ($card === null ? ! $choice['may'] : ! in_array($card, $choice['cards'], true)) {
            throw new GameException($card === null ? 'Choose one of them.' : 'Choose one of what is offered.');
        }
        $this->followed = $choice['resume']['followed'] ?? [];
        $this->pendingChoice = null;
        $resume = $choice['resume'] ?? null;
        if ($choice['then'] === null) {
            $this->entersAs($this->objects[$choice['object']], $choice['why'], $card);
            $this->advanceEntries();
        } elseif ($choice['why'] === 'several' && $card !== null && $resume !== null) {
            $then = $choice['then'];
            array_unshift(
                $resume['steps'],
                [array_diff_key($then, ['among' => true, 'several' => true, 'had' => true, 'must' => true, 'again' => true]), "o:{$card}:{$this->objects[$card]->incarnation}"],
                [['several' => is_int($then['several']) ? $then['several'] - 1 : $then['several'], 'had' => ($then['again'] ?? false) ? [] : [...$then['had'] ?? [], $card]] + $then, null]
            );
        } elseif ($card !== null && $resume !== null) {
            array_unshift($resume['steps'], [$choice['then'], "o:{$card}:{$this->objects[$card]->incarnation}"]);
        } elseif ($choice['why'] === 'hand' && $resume !== null) {
            // No more of them: those chosen before enter now.
            array_unshift($resume['steps'], [['done' => true] + $choice['then'], null]);
        }
        if ($resume !== null) {
            $this->runSteps($resume['item'], $resume['steps'], $resume['self']);
        }
        $this->settle();
    }

    /** Writes what was chosen for the permanent that waits to enter. */
    private function entersAs(GameObject $object, string $why, ?int $card): void
    {
        $entry = &$this->pendingEntries[0];
        if ($why === 'enchant') {
            $entry['entryState']['attachedTo'] = $card;

            return;
        }
        $as = $object->printed()->entersAs;
        $entry['entryState']['copy'] = $card === null ? [] : self::exceptedCard($this->copiableCard($this->objects[$card]), $as['except'], $object);
        if ($card !== null) {
            $entry['tapped'] = $entry['tapped'] || $as['tapped'];
            if (($counters = $as['except']['counters'] ?? 0) !== 0) {
                $entry['entryState']['counters']['+1/+1'] = ($entry['entryState']['counters']['+1/+1'] ?? 0) + ($counters === 'X' ? $entry['x'] : $counters);
            }
            $is = CardDefinition::of($entry['entryState']['copy']);
            foreach ($as['except']['with'] ?? [] as [$n, $kind, $if]) {
                if ($if === 'yours' ? $this->objects[$card]->controller === $entry['controller'] : in_array($if, $is->types, true)) {
                    $entry['entryState']['counters'][$kind] = ($entry['entryState']['counters'][$kind] ?? 0) + $n;
                }
            }
            if ($as['ends'] ?? false) {
                $entry['entryState']['copyEnds'] = true;
            }
            if ($as['exiles'] ?? false) {
                // `When you do, exile that card.`
                $this->pendingTriggers[] = ['source' => $object->id, 'incarnation' => $object->incarnation, 'controller' => $entry['controller'],
                    'effects' => [['type' => 'exile', 'thatObject' => $card, 'thatCard' => $this->objects[$card]->incarnation]], 'kinds' => [],
                    'label' => "{$object->name()}'s ability", 'text' => "When you do, exile {$this->objects[$card]->name()}."];
            }
            $this->log("{$this->players[$entry['controller']]->name} has {$object->name()} enter as a copy of {$this->objects[$card]->name()}.");
        }
    }

    /**
     * Checks a saved choice of one object.
     *
     * @param array $choice
     *
     * @throws GameException
     *
     * @return void
     */
    private function assertSavedPick(array $choice): void
    {
        $resume = $choice['resume'] ?? null;
        $entering = ($choice['then'] ?? null) === null;
        $cards = $choice['cards'] ?? null;
        if ($this->stage !== self::PLAYING || ! is_int($choice['id'] ?? null) || $choice['id'] < 1 || $this->nextChoiceId <= $choice['id']
            || ! is_int($choice['seat'] ?? null) || ! isset($this->players[$choice['seat']]) || ! is_int($choice['object'] ?? null) || ! isset($this->objects[$choice['object']])
            || ! is_string($choice['label'] ?? null) || ! in_array($choice['why'] ?? null, $entering ? ['copy', 'enchant'] : ['populate', 'one', 'several', 'hand', 'source', 'exile'], true) || ! is_bool($choice['may'] ?? null)
            || ! is_array($cards) || ! array_is_list($cards) || $cards === [] || array_filter($cards, fn (mixed $id) => ! is_int($id) || ! isset($this->objects[$id])) !== []
            || ($entering ? ($this->pendingEntries[0]['object'] ?? null) !== $choice['object'] : ! is_array($choice['then']) || ! is_string($choice['then']['type'] ?? null) || $resume === null)
            || $resume !== null && ! is_array($resume)) {
            throw new GameException('Invalid saved choice of one object.');
        }
        if ($resume !== null) {
            $this->assertSavedResume($resume, 'Invalid saved choice of one object.');
        }
    }

    /**
     * Card data with a copy's differences written on it.
     *
     * @param array      $card
     * @param array      $except See {@see CopyText::copyExceptions()}.
     * @param GameObject $source Whose name `its name is CARDNAME` means.
     *
     * @return array<string, mixed>
     */
    private static function exceptedCard(array $card, array $except, GameObject $source): array
    {
        if ($except === []) {
            return $card;
        }
        $is = CardDefinition::of($card);
        $types = array_values(array_unique([...$except['types'] ?? [], ...$except['onlyTypes'] ?? $is->types]));
        $supertypes = array_values(array_filter($is->supertypes, fn (string $type) => $type !== 'Legendary' || ($except['legendary'] ?? true)));
        if (($except['legendary'] ?? false) && ! in_array('Legendary', $supertypes, true)) {
            array_unshift($supertypes, 'Legendary');
        }
        if (($except['snow'] ?? false) && ! in_array('Snow', $supertypes, true)) {
            $supertypes[] = 'Snow';
        }
        if (isset($except['creatureText']) && in_array('Creature', $types, true)) {
            $except['text'] = trim(($except['text'] ?? '')."\n".$except['creatureText']);
        }
        $subtypes = array_values(array_unique([...$except['onlySubtypes'] ?? $is->subtypes, ...$except['subtypes'] ?? []]));
        // `its power and toughness are equal to CARDNAME's power and toughness`
        foreach (['power', 'toughness'] as $stat) {
            $except[$stat] = ($except[$stat] ?? null) === 'CARDNAME' ? (string) ($source->card[$stat] ?? '0') : $except[$stat] ?? null;
        }
        $power = array_filter(array_intersect_key($except, ['power' => 1, 'toughness' => 1]), fn (?string $stat) => $stat !== null);
        // What defines its power, toughness or color is not copied when that is given (rule 707.9d).
        $lines = array_filter(explode("\n", $is->text), fn (string $line) => $line !== '' && ! ($power !== [] && preg_match("/\\b(?:power|toughness)\\b.* (?:is|are each) equal to /", $line)));

        return array_merge($card, [
            'name' => ($except['name'] ?? '') === 'CARDNAME' ? (string) ($source->card['name'] ?? '') : $except['name'] ?? $is->name,
            'type' => trim(implode(' ', [...$supertypes, ...$types]).($subtypes === [] ? '' : ' — '.implode(' ', $subtypes))),
            'supertypes' => $supertypes, 'types' => $types, 'subtypes' => $subtypes,
            'colors' => array_values(array_unique([...$except['colors'] ?? $is->colors, ...$except['addColors'] ?? []])),
            'text' => implode("\n", [...$lines, ...isset($except['text']) ? [$except['text']] : []]),
        ], $power, isset($except['loyalty']) ? ['loyalty' => $except['loyalty']] : []);
    }
}
