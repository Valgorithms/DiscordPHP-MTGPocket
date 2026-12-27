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
 * Finds, copies and aims anew the spells and abilities on the stack that
 * {@see StackText} reads.
 *
 * A copy of a spell is a spell of its own (rule 707.10): a token on the
 * stack with everything that was chosen for the first one. It is not cast,
 * and a permanent it becomes is a token. A copy of an ability has the same
 * source.
 *
 * @since 0.15.0
 */
trait OnStack
{
    /** The spell or ability on the stack that abilities are told about now, for `that spell`. */
    private ?array $causing = null;

    /**
     * Spells and abilities whose targets a player may, or must, change:
     * the entry on the stack and who chooses. They are asked for before
     * waiting triggered abilities.
     *
     * @var array<int, array{item: int, seat: int, must: bool, copy: bool}>
     */
    private array $retargets = [];

    /**
     * Does something while abilities can ask which spell or ability it is about.
     *
     * @param array|null $item
     * @param callable   $does
     *
     * @return void
     */
    private function whileCaused(?array $item, callable $does): void
    {
        [$before, $this->causing] = [$this->causing, $item];
        try {
            $does();
        } finally {
            $this->causing = $before;
        }
    }

    /** The entry on the stack with an id. */
    private function stackItem(int $id): ?array
    {
        foreach ($this->stack as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }

        return null;
    }

    /**
     * The kinds of the targets a spell or ability on the stack has, one per target.
     *
     * @param array $item
     *
     * @return string[]
     */
    private function kindsOnStack(array $item): array
    {
        $card = $this->objects[$item['object']]->definition();
        $kinds = self::isAbility($item) ? $item['kinds'] : match (true) {
            (bool) ($item['bestowed'] ?? false) => [$card->bestow['enchant']],
            ($item['alt'] ?? '') === 'mutate' => ['mutate_host'],
            $card->aura !== null => [$card->aura['enchant']],
            default => self::targetKindsOf($this->effectsOnStack($item)),
        };

        return self::kindsForX($kinds, (int) ($item['x'] ?? 0));
    }

    /**
     * What a spell or ability on the stack does as it resolves.
     *
     * @param array $item
     *
     * @return array[]
     */
    private function effectsOnStack(array $item): array
    {
        if (self::isAbility($item)) {
            return $item['effects'];
        }
        $card = $this->objects[$item['object']]->definition();

        return $card->isPermanentCard() ? [] : self::forX([...$card->spellEffects($item['modes'] ?? [], $item['kicked'] ?? false), ...$item['spliced'] ?? []], (int) ($item['x'] ?? 0), self::forEachKick($item, $this, (int) ($item['controller'] ?? $this->active), $this->objects[$item['object']] ?? null, $card));
    }

    /** Whether something says of a spell or ability that it can't be countered: `Creature spells you control can't be countered.` */
    private function isCertain(array $item): bool
    {
        $spell = self::isAbility($item) ? null : $this->objects[$item['object']];
        foreach ($spell === null ? [] : preg_grep('/^'.TextParser::UNCOUNTERED.'own if /', $spell->definition()->keywords) as $word) {
            if ($this->conditionMet(substr($word, strlen(TextParser::UNCOUNTERED) + 7), $spell, $item['controller'])) {
                return true;
            }
        }
        foreach ($this->rulers() as $ruler) {
            foreach (preg_grep('/^'.TextParser::UNCOUNTERED.'(?!own )/', $this->keywords($ruler)) as $word) {
                $which = substr($word, strlen(TextParser::UNCOUNTERED));
                // `… by blue or black spells`: asked of what would counter it.
                [$which, $by] = explode(' by ', $which, 2) + [1 => null];
                if ($by !== null && ($this->resolving === null || self::isAbility($this->resolving) || ! $this->fitsOnStack($this->resolving, "spell{$by}", $ruler->controller, $ruler))) {
                    continue;
                }
                $all = str_starts_with($which, 'all ');
                if ($which === 'abilities' || ($all || $ruler->controller === $item['controller']) && $this->fitsOnStack($item, 'spell'.($all ? substr($which, 4) : $which), $ruler->controller, $ruler)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether a spell or ability on the stack is one that a target kind asks for.
     *
     * @param array           $item
     * @param string          $kind       `spell{…}` or `onstack{…}`; see {@see StackText}.
     * @param int             $controller Who asks.
     * @param GameObject|null $source     What asks, which `CARDNAME` is.
     *
     * @return bool
     */
    private function fitsOnStack(array $item, string $kind, int $controller, ?GameObject $source): bool
    {
        [$sort, $selector] = explode('{', substr($kind, 0, -1), 2);
        $ability = self::isAbility($item);
        if ($sort === 'spell' && $ability) {
            return false;
        }
        $card = $this->objects[$item['object']]->definition();
        $how = $ability ? $item['how'] ?? [] : [];

        return Selector::fits(Selector::parse($selector), function (string $term) use ($item, $ability, $card, $how, $controller, $source): bool {
            $term = $this->countedOut($term, $source, $controller, null, asked: $this->objects[$item['object']]);
            [$name, $value] = explode(':', $term, 2) + [1 => ''];

            return match (true) {
                $name === 'you', $name === 'opp' => ($item['controller'] === $controller) === ($name === 'you'),
                $name === 'spell' => ! $ability,
                $name === 'activated' => in_array('activated', $how, true),
                $name === 'triggered' => $ability && ! in_array('activated', $how, true),
                in_array($name, ['loyalty', 'exhaust'], true) => in_array($name, $how, true),
                $name === 'from' => Selector::cardTerm($card, $value),
                $name === 'copied' => (bool) ($item['copy'] ?? false),
                $name === 'cast' => ! ($item['copy'] ?? false) && in_array($value, explode(' ', $this->objects[$item['object']]->castAs), true),
                $name === 'nth' => ! $ability && ! ($item['copy'] ?? false) && (array_column(array_values(array_filter($this->happened, fn (array $fact) => $fact[0] === 'cast')), 2)[(int) $value - 1] ?? null) === $item['object'],
                $name === 'single' => count($this->targetsOf($item)) === 1,
                $name === 'aims' => array_filter($this->targetsOf($item), fn (string $target) => $this->isAim($target, $value, $controller, $source)) !== [],
                $name === 'only' => count($all = array_unique($this->targetsOf($item))) === 1 && $this->isAim(reset($all), $value, $controller, $source),
                $ability => false,
                $name === 'within' => $card->cost->manaValue((int) ($item['x'] ?? 0)) <= count($this->players[$item['controller']]->graveyard),
                (Selector::number($term)[0] ?? null) === 'mv' => Selector::compare($term, $card->cost->manaValue((int) ($item['x'] ?? 0))),
                default => Selector::cardTerm($card, $term),
            };
        });
    }

    /**
     * Takes a spell from the stack without countering it, so that also one
     * that can't be countered goes, and never resolves.
     *
     * @param string $target `s:12`; anything else is nothing on the stack.
     * @param string $to     A zone.
     *
     * @return GameObject|null What moved; null when it is gone.
     */
    private function fromTheStack(string $target, string $to): ?GameObject
    {
        $item = str_starts_with($target, 's:') ? $this->stackItem((int) substr($target, 2)) : null;
        if ($item === null || self::isAbility($item)) {
            return null;
        }
        $object = $this->objects[$item['object']];
        if ($object->zone !== GameObject::STACK || $object->incarnation !== $item['incarnation']) {
            return null;
        }
        $this->stack = array_values(array_filter($this->stack, fn (array $one) => $one['id'] !== $item['id']));
        // `Its controller loses 2 life.` after it: that player.
        $this->followed[$target] = "p:{$item['controller']}";
        // One cast for its flashback cost is exiled instead of going anywhere else (rule 702.34a).
        $to = ($item['flashback'] ?? false) ? GameObject::EXILE : $to;
        $this->log("{$object->name()} is ".($to === GameObject::HAND ? "returned to {$this->players[$object->owner]->name}'s hand" : ($to === GameObject::EXILE ? 'exiled' : 'taken')).' from the stack.');
        $this->moveTo($object, $to);
        $this->touch($object);

        return $object;
    }

    /** `counter_all`: everything of some kinds on the stack but what does it, the last first; or it is exiled, which also takes what can't be countered. */
    private function effectCounterAll(EffectContext $fx): void
    {
        // `spells with the same name as a card exiled with CARDNAME`: also once that is gone.
        $of = array_map(fn (string $kind) => $this->countedOut($kind, $fx->source, $fx->controller, null, $fx->sourceIncarnation), $fx->effect['of']);
        foreach (array_reverse($this->stack) as $item) {
            if ($item['object'] === $fx->source->id && ! self::isAbility($item) || array_filter($of, fn (string $kind) => $this->fitsOnStack($item, $kind, $fx->controller, $fx->source)) === []) {
                continue;
            }
            if ($fx->effect['exiled'] ?? false) {
                $this->fromTheStack("s:{$item['id']}", GameObject::EXILE);
            } elseif ($this->counterStackItem($item['id'], GameObject::GRAVEYARD, $fx->controller) !== null) {
                $this->happened[] = ['countered_all', $item['controller'], 1, ''];
            }
        }
    }

    /** Another player gains control of a spell: what it does is theirs, and a permanent it becomes too (rule 608.3). */
    private function handSpellTo(int $id, int $seat): void
    {
        foreach ($this->stack as $at => $item) {
            if ($item['id'] !== $id || self::isAbility($item) || $item['controller'] === $seat) {
                continue;
            }
            $this->stack[$at]['controller'] = $seat;
            $object = $this->objects[$item['object']];
            $object->controller = $seat;
            $this->happens('taken', $seat, $object);
            $this->log("{$this->players[$seat]->name} gains control of {$object->name()}.");
        }
    }

    /** @return string[] What a spell or ability targets. */
    private function targetsOf(array $item): array
    {
        return array_values(array_filter($item['targets'], fn (string $target) => $target !== '-'));
    }

    /** Whether a target is what is asked for: see `aims:` in {@see StackText}. */
    private function isAim(string $target, string $aims, int $controller, ?GameObject $source): bool
    {
        $seat = str_starts_with($target, 'p:') ? (int) substr($target, 2) : null;
        $object = str_starts_with($target, 'o:') ? $this->targetObject($target) : null;
        foreach (explode('/', $aims) as $aim) {
            if (match (true) {
                str_starts_with($aim, 'player.') => $seat !== null && ($aim === 'player.any' || ($seat === $controller) === ($aim === 'player.you')),
                $object === null || $object->zone !== GameObject::BATTLEFIELD => false,
                $aim === 'self' => $object->id === $source?->id,
                default => $this->selects($object, Selector::parse(str_replace('+', '&', $aim)), $controller, $source),
            }) {
                return true;
            }
        }

        return false;
    }

    /**
     * Puts a copy of a spell or ability on the stack, with the same modes, X
     * and targets (rule 707.10).
     *
     * @param array           $item       The entry that is copied, as it is or last was.
     * @param int             $controller
     * @param string          $why        For the log.
     * @param array           $how        `new`: its controller may choose new targets; `targets`: it has these; `except`: see {@see CopyText::copyExceptions()}.
     * @param GameObject|null $source     What copies it.
     *
     * @return array|null The new entry.
     */
    private function copyOnStack(array $item, int $controller, string $why, array $how = [], ?GameObject $source = null): ?array
    {
        if (! self::isAbility($item) && in_array("can't be copied", $this->objects[$item['object']]->printed()->keywords, true)) {
            return null;
        }
        $targets = $how['targets'] ?? $item['targets'];
        $observation = $this->prepareWardObservation($targets, $controller);
        $execution = $this->prepareWardExecution($targets, $controller);
        $copy = array_replace($item, ['id' => $this->nextStackId++, 'controller' => $controller, 'targets' => $targets]);
        $spell = $this->objects[$item['object']];
        if (! self::isAbility($item)) {
            $printed = $this->copiableCard($spell, true);
            $new = GameObject::fromArray(['id' => $this->nextId++, 'owner' => $controller, 'controller' => $controller, 'zone' => GameObject::STACK,
                'card' => ['token' => true] + (($how['except'] ?? []) === [] ? $printed : self::exceptedCard($printed, $how['except'], $source ?? $spell))]
                + array_diff_key($spell->toArray(), array_flip(['spent', 'cast', 'castAs', 'endowed', 'mayPlay', 'exiledWith', 'playedWith', 'exiledBy', 'exiledOn', 'lastKnownDamage', 'lastKnownStatistics'])));
            // How it was cast and what was paid for it is not copied, only what was chosen.
            [$copy['object'], $copy['incarnation']] = [$new->id, $new->incarnation];
            $copy = array_diff_key($copy, array_flip(['fromHand', 'castAs', 'spent', 'sunburst', 'riders', 'compleated', 'flashback', 'buyback', 'escaped', 'copy', 'uncounterable']))
                + ['copy' => true] + ($this->hasKeyword($spell, "can't be countered") ? ['uncounterable' => true] : []);
            $this->objects[$new->id] = $new;
        }
        $this->stack[] = $copy;
        $this->passes = 0;
        $named = array_map(fn (string $target) => $this->describeTarget($target), $targets);
        $this->log('A copy of '.(self::isAbility($item) ? $item['label'] : $spell->name())." is put on the stack ({$why})".($named === [] ? '' : ' targeting '.implode(', ', $named)).'.', $controller);
        $this->commitWardObservation($observation, $copy);
        $this->commitWardExecution($execution, $copy);
        if (! self::isAbility($item)) {
            // `Whenever you cast or copy an instant or sorcery spell, …`
            $this->announce('you_copy_kind', $this->watchers($controller), $copy['object']);
            $this->tell('one:copied', $controller, $this->objects[$copy['object']]);
        }
        if ($targets === []) {
            return $copy;
        }
        if (! ($how['new'] ?? false) || ! $this->askToAim($copy, $controller, false)) {
            $this->aimed($copy);
        }

        return $copy;
    }

    /**
     * `When that mana is spent to cast an instant or sorcery spell, copy that
     * spell and you may choose new targets for the copy.`: one for each such mana.
     *
     * @param array $item The spell, as it was just cast.
     *
     * @return void
     */
    private function copiedByMana(array $item): void
    {
        foreach (preg_grep('/^copied \d+$/', $item['riders'] ?? []) as $rider) {
            $source = $this->objects[(int) substr($rider, 7)];
            $this->pendingTriggers[] = [
                'source' => $source->id, 'incarnation' => $source->incarnation, 'controller' => $item['controller'],
                'effects' => [['type' => 'copy_spell', 'stack' => $item['id'], 'was' => $item, 'new' => true]], 'kinds' => [],
                'label' => "{$source->name()}'s ability", 'text' => 'When that mana is spent to cast this spell, copy that spell and you may choose new targets for the copy.',
            ];
        }
    }

    /** What happens once the targets of a copy, or the new ones of a spell or ability, are known. */
    private function aimed(array $item, array $before = []): void
    {
        $new = array_values(array_diff($this->targetsOf($item), $before));
        $card = self::isAbility($item) ? null : $this->objects[$item['object']];
        $this->whileCaused($item, fn () => $this->targetedTriggers($new, $item['controller'], $card !== null, $card, false));
        // Ward (rule 702.21): paid when it can be, or else it is countered.
        if ($this->wardExecutionEnabled) {
            return;
        }
        [$mana, $life, $discard] = $this->wardCost($new, $item['controller'], false);
        if ($mana === '' && $life <= 0 && $discard <= 0) {
            return;
        }
        $payment = $this->payFor($item['controller'], $mana, $life);
        if ($payment === null || $discard > count($this->players[$item['controller']]->hand)) {
            $this->log("{$this->describeStackItem($item['id'])} is countered by ward.", $item['controller']);
            $this->counterStackItem($item['id'], by: $this->opponent($item['controller']));

            return;
        }
        $this->pay($item['controller'], $payment, ['kind' => 'resolution']);
        $this->discardCheapest($item['controller'], $discard);
    }

    /**
     * Has a player choose new targets for a spell or ability, when there are any.
     *
     * @param array $item
     * @param int   $seat Who chooses.
     * @param bool  $must Whether they have to change the target.
     *
     * @return bool Whether there is anything to choose.
     */
    private function askToAim(array $item, int $seat, bool $must): bool
    {
        $ask = ['item' => $item['id'], 'seat' => $seat, 'must' => $must, 'copy' => (bool) ($item['copy'] ?? false)];
        $options = $this->newTargets($ask);
        if (array_filter($options, fn (array $some, int $slot) => array_diff($some, [self::unpinned($item['targets'][$slot])]) !== [], ARRAY_FILTER_USE_BOTH) === []) {
            return false;
        }
        $this->retargets[] = $ask;

        return true;
    }

    /**
     * Has an opponent choose the targets that are theirs to choose, such as
     * `target creature of an opponent's choice they control`.
     *
     * @param array $item As it was put on the stack, with the first there is in their place.
     *
     * @return string[] The targets that stand already.
     */
    private function theirsToChoose(array $item): array
    {
        $slots = array_keys(array_filter(array_values($this->kindsOnStack($item)), fn (string $kind) => str_contains($kind, Selector::THEIRS_TO_CHOOSE)));
        $ask = ['item' => $item['id'], 'seat' => $this->opponent($item['controller']), 'must' => false, 'copy' => false, 'theirs' => $slots];
        if ($slots === [] || max(array_map(count(...), array_intersect_key($this->newTargets($ask), array_flip($slots)))) < 2) {
            return $item['targets'];
        }
        $this->retargets[] = $ask;

        return array_values(array_diff_key($item['targets'], array_flip($slots)));
    }

    /** A target without which object it was, as players choose them. */
    private static function unpinned(string $target): string
    {
        return implode(':', array_slice(explode(':', $target), 0, 2));
    }

    /**
     * What each target of a spell or ability may be changed to, itself included unless it must change.
     *
     * @param array{item: int, seat: int, must: bool, copy: bool, theirs?: int[]} $ask
     *
     * @return array<int, string[]>
     */
    private function newTargets(array $ask): array
    {
        $item = $this->stackItem($ask['item']);
        $options = [];
        foreach ($item === null ? [] : $this->kindsOnStack($item) as $slot => $kind) {
            $now = self::unpinned($item['targets'][$slot] ?? '-');
            if (isset($ask['theirs']) && ! in_array(count($options), $ask['theirs'], true)) {
                $options[] = [$now];

                continue;
            }
            $kind = str_replace('&'.Selector::THEIRS_TO_CHOOSE, '', ltrim($kind, '?'));
            $legal = array_values(array_diff($this->targetOptions($item['controller'], $kind, $item['id'], $item['object']), [$now]));
            // How many targets there are does not change (rule 115.7d).
            $options[] = $now === '-' ? ['-'] : ($ask['must'] && $legal !== [] ? $legal : [$now, ...$legal]);
        }

        return $options;
    }

    /** The next spell or ability to get new targets, as {@see triggerAwaitingTargets()} says what waits for them. */
    private function retargetAwaiting(): ?array
    {
        while ($this->retargets !== []) {
            $ask = $this->retargets[0];
            if (($item = $this->stackItem($ask['item'])) !== null) {
                return [
                    'source' => $item['object'], 'incarnation' => $item['incarnation'], 'controller' => $ask['seat'], 'effects' => $this->effectsOnStack($item), 'kinds' => $this->kindsOnStack($item),
                    'label' => ($ask['copy'] && ! self::isAbility($item) ? 'the copy of ' : '').$this->describeStackItem($item['id']), 'text' => '',
                    'options' => $this->newTargets($ask), 'theirs' => isset($ask['theirs']), 'keep' => $ask['must'] || isset($ask['theirs']) ? null : array_map(self::unpinned(...), $item['targets']),
                ];
            }
            array_shift($this->retargets);
        }

        return null;
    }

    /**
     * What the player who is asked for targets may choose for each of them.
     *
     * @return array<int, string[]>
     */
    public function awaitedTargets(): array
    {
        $trigger = $this->triggerAwaitingTargets();

        return $trigger === null ? [] : $trigger['options'] ?? array_map(fn (string $kind) => $this->targetOptions($trigger['controller'], $kind, null, $trigger['source']), array_values($trigger['kinds']));
    }

    /** A player who may choose new targets for a spell or ability leaves them as they are. */
    public function keepTargets(int $seat): ?array
    {
        $this->expect($seat, 'trigger');
        if (! isset($this->retargetAwaiting()['keep'])) {
            throw new GameException('You have to choose a target.');
        }

        return $this->chooseTriggerTargets($seat, $this->retargetAwaiting()['keep']);
    }

    /**
     * Gives a spell or ability the new targets its player chose.
     *
     * @param array    $asked   See {@see retargetAwaiting()}.
     * @param string[] $targets
     *
     * @return array|null
     */
    private function retarget(array $asked, array $targets): ?array
    {
        if (count($targets) !== count($asked['options'])) {
            throw new GameException("Choose a target for each target of {$asked['label']}.");
        }
        $clauses = self::targetGroups($asked['effects']);
        $chosen = [];
        foreach ($targets as $slot => $target) {
            if (! in_array($target, $asked['options'][$slot], true)) {
                throw new GameException("That is not a legal target for {$asked['label']}.");
            }
            $clause = $clauses[$slot] ?? $slot;
            if ($target !== '-' && in_array($target, $chosen[$clause] ?? [], true)) {
                throw new GameException("Choose distinct targets within each target clause of {$asked['label']}.");
            }
            $chosen[$clause][] = $target;
        }
        if ($targets !== $asked['keep'] && ($wrong = $this->whyNotTogether($asked['effects'], $targets)) !== null) {
            throw new GameException("Choose {$wrong} for {$asked['label']}.");
        }
        $ask = array_shift($this->retargets);

        return $this->aimAnew($ask['item'], $targets, $ask['copy'], $ask['theirs'] ?? []);
    }

    /**
     * Writes new targets on a spell or ability on the stack; one that stays the same stays the object it was.
     *
     * @param int      $id
     * @param string[] $targets
     * @param bool     $copy    Whether it has had no targets yet, for what triggers on that.
     * @param int[]    $first   Which of them are chosen only now.
     *
     * @return array|null
     */
    private function aimAnew(int $id, array $targets, bool $copy = false, array $first = []): ?array
    {
        foreach ($this->stack as $index => $item) {
            if ($item['id'] !== $id) {
                continue;
            }
            $before = $item['targets'];
            foreach ($targets as $slot => $target) {
                $this->stack[$index]['targets'][$slot] = $target === self::unpinned($before[$slot]) ? $before[$slot] : $this->pinTarget($target);
            }
            $now = $this->stack[$index];
            if ($now['targets'] !== $before || $first !== []) {
                $this->log("{$this->describeStackItem($id)} now targets ".implode(', ', array_map(fn (string $target) => $this->describeTarget($target), $now['targets'])).'.', $now['controller']);
            }
            $this->aimed($now, $copy ? [] : array_diff_key($before, array_flip($first)));

            return $now;
        }

        return null;
    }

    /**
     * `epic` (rule 702.50): for the rest of the game its controller can't cast
     * spells, and copies this one at the beginning of each of their upkeeps.
     */
    private function effectEpic(EffectContext $fx): void
    {
        $spell = $this->resolving;
        // A copy does not have it.
        if ($spell === null || ($spell['copy'] ?? false)) {
            return;
        }
        $this->putInCommand($fx->controller, $fx->source->name(), 'Emblem', "You can't cast spells.", ['lasts' => 'game', 'since' => $this->turn]);
        $this->later[] = [
            'source' => $fx->source->id, 'incarnation' => $fx->source->incarnation, 'controller' => $fx->controller, 'when' => 'your upkeep', 'turn' => $this->turn, 'again' => true,
            'text' => "At the beginning of each of your upkeeps, copy {$fx->source->name()} except for its epic ability.",
            'effects' => [['type' => 'copy_spell', 'stack' => $spell['id'], 'was' => $spell, 'new' => true]],
        ];
    }

    /** `copy_spell` */
    private function effectCopySpell(EffectContext $fx): void
    {
        $effect = $fx->effect;
        if (isset($effect['own'])) {
            // The spell that resolves, or the one its own ability is about.
            $own = array_values(array_filter($this->stack, fn (array $on) => ! self::isAbility($on) && $on['object'] === $fx->source->id));
            $effect['was'] = $this->resolving !== null && ! self::isAbility($this->resolving) ? $this->resolving : $own[0] ?? null;
            $effect['stack'] = 0;
        }
        $item = isset($effect['stack']) ? $this->stackItem($effect['stack']) ?? $effect['was'] ?? null : $this->stackItem((int) substr((string) $fx->target, 2));
        // `… the spell countered this way`: not one that couldn't be countered.
        $item = isset($effect['countered']) ? ($this->stackItem($effect['countered']['id']) === null ? $effect['countered'] : null) : $item;
        if ($item === null) {
            return;
        }
        $by = match ($effect['by'] ?? null) {
            'caster' => $item['controller'],
            'others' => $this->opponent($item['controller']),
            default => $fx->controller,
        };
        $how = array_intersect_key($effect, ['new' => true, 'except' => true]);
        $why = $fx->source->name();
        if (isset($effect['aim']) || isset($effect['each'])) {
            $now = array_unique($this->targetsOf($item));
            foreach (match ($effect['aim'] ?? null) {
                'self' => [$fx->source],
                'made' => array_values(array_intersect_key($this->objects, array_flip(array_slice($this->handledLast(), 0, 1)))),
                default => $this->permanents(),
            } as $object) {
                if (isset($effect['each']) && ("o:{$object->id}" === self::unpinned((string) reset($now)) || ! $this->selects($object, Selector::parse($effect['each']), $by, $fx->source))) {
                    continue;
                }
                $targets = array_fill(0, count($item['targets']), "o:{$object->id}");
                foreach ($this->kindsOnStack($item) as $slot => $kind) {
                    if ($item['targets'][$slot] === '-') {
                        $targets[$slot] = '-';
                    } elseif (! $this->isLegalTarget(ltrim($kind, '?'), $targets[$slot], $by, null, $this->objects[$item['object']]) || $this->protectedFrom($object, $this->objects[$item['object']])) {
                        continue 2;
                    }
                }
                $this->copyOnStack($item, $by, $why, ['targets' => array_map($this->pinTarget(...), $targets)] + $how, $fx->source);
            }

            return;
        }
        for ($i = 0, $n = isset($effect['amount']) ? $fx->amount : 1; $i < $n; $i++) {
            $this->copyOnStack($item, $by, $why, $how, $fx->source);
        }
    }

    /**
     * `Counter target spell. You may copy it.`: what is copied as it was, since it won't be there any more.
     *
     * @param array    $effect
     * @param string   $target
     * @param string[] $types  Of all effects of the one that resolves.
     */
    private function knowingTheSpell(array $effect, string $target, array $types): array
    {
        $spell = in_array('counter', $types, true) && str_starts_with($target, 's:') ? $this->stackItem((int) substr($target, 2)) : null;
        if ($spell === null) {
            return $effect;
        }
        if ($effect['type'] === 'copy_spell') {
            return $effect + ['countered' => $spell];
        }

        return isset($effect['then']) ? ['then' => array_map(fn (array $one) => $this->knowingTheSpell($one, $target, $types), $effect['then'])] + $effect : $effect;
    }

    /** `uncounterable`: `Target spell can't be countered.` */
    private function effectUncounterable(EffectContext $fx): void
    {
        $id = $fx->effect['stack'] ?? (int) substr((string) $fx->target, 2);
        foreach ($this->stack as $at => $item) {
            if ($item['id'] === $id) {
                $this->stack[$at]['riders'] = array_values(array_unique([...$item['riders'] ?? [], 'uncounterable']));
            }
        }
    }

    /** `goes_to`: `… exile that card instead of putting it into your graveyard as it resolves.` */
    private function effectGoesTo(EffectContext $fx): void
    {
        $rule = json_encode(array_intersect_key($fx->effect, ['to' => true, 'counters' => true, 'plot' => true, 'back' => true]) + ['by' => $fx->controller, 'source' => $fx->source->id], JSON_THROW_ON_ERROR);
        foreach ($this->stack as $at => $item) {
            if ($item['id'] === ($fx->effect['stack'] ?? null)) {
                $this->stack[$at]['riders'][] = "goes {$rule}";
            }
        }
    }

    /**
     * What an ability has a spell do as it resolves, instead of going to a graveyard.
     *
     * @param GameObject $object
     * @param array      $item   Of the stack.
     *
     * @return bool Whether it went elsewhere.
     */
    private function goesAsSaid(GameObject $object, array $item): bool
    {
        // The first of several rules, as each is only instead of going to a graveyard.
        $rider = array_values((array) preg_filter('/^goes /', '', $item['riders'] ?? []))[0] ?? null;
        if ($rider === null) {
            return false;
        }
        $rule = json_decode($rider, true, 8, JSON_THROW_ON_ERROR);
        $this->moveTo($object, $rule['to'] === 'hand' ? GameObject::HAND : GameObject::EXILE);
        $this->log($rule['to'] === 'hand' ? "{$object->name()} returns to {$this->players[$object->owner]->name}'s hand." : "{$object->name()} is exiled as it resolves.");
        if ($object->zone !== GameObject::EXILE) {
            return true;
        }
        foreach ($rule['counters'] ?? [] as $kind => $n) {
            $this->putCounters($object, (string) $kind, (int) $n);
        }
        if ($rule['plot'] ?? false) {
            $this->plotted($object);
        }
        if ($rule['back'] ?? false) {
            $this->later[] = ['source' => $rule['source'], 'incarnation' => $this->objects[$rule['source']]->incarnation, 'controller' => $rule['by'], 'when' => 'end step', 'text' => "Return {$object->name()} to its owner's hand.", 'turn' => $this->turn,
                'effects' => [['type' => 'bounce', 'thatObject' => $object->id, 'thatCard' => $object->incarnation]]];
        }

        return true;
    }

    /** `It becomes plotted.`: a card in exile that its owner may cast on a later turn (rule 702.170). */
    private function plotted(GameObject $card): void
    {
        [$card->exiledBy, $card->exiledOn] = ['plot', $this->turn];
        $this->ownTrigger($card, 'one:plotted', $card->owner, null);
    }

    /** `plotted`: `Exile target card. It becomes plotted.` */
    private function effectPlotted(EffectContext $fx): void
    {
        // A spell is no longer on the stack: it is what was exiled last.
        $id = str_starts_with((string) $fx->target, 'o:') ? (int) explode(':', (string) $fx->target)[1] : (end($this->exiledNow) ?: -1);
        $card = $this->objects[$id] ?? null;
        if ($card?->zone === GameObject::EXILE) {
            $this->log("{$card->name()} becomes plotted.");
            $this->plotted($card);
        }
    }

    /** `retarget` */
    private function effectRetarget(EffectContext $fx): void
    {
        $item = $this->stackItem($fx->effect['stack'] ?? (int) substr((string) $fx->target, 2));
        if ($item === null || $this->targetsOf($item) === []) {
            return;
        }
        if (! isset($fx->effect['to'])) {
            $this->askToAim($item, $fx->controller, $fx->effect['must'] ?? false);

            return;
        }
        // `Change a target of target spell to CARDNAME.`: the first that can be.
        if ($fx->source->zone !== GameObject::BATTLEFIELD || $fx->source->incarnation !== ($fx->sourceIncarnation ?? $fx->source->incarnation)) {
            return;
        }
        $targets = array_map(self::unpinned(...), $item['targets']);
        // Captured by the Consulate: what the Aura is on instead.
        $onto = 'o:'.($fx->effect['to'] === 'host' ? $fx->source->attachedTo : $fx->source->id);
        foreach ($this->newTargets(['item' => $item['id'], 'seat' => $fx->controller, 'must' => true, 'copy' => false]) as $slot => $options) {
            if (in_array($onto, $options, true) && ! in_array($onto, $targets, true)) {
                $this->aimAnew($item['id'], array_replace($targets, [$slot => $onto]));

                return;
            }
        }
    }
}
