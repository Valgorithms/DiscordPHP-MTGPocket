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
 * What permanents become, and how long effects on them last (rules 613 and 611.2).
 *
 * {@see BecomeText} writes a change as a keyword, so whatever can give
 * keywords can give one. {@see giveAbilities()} looks for them, with the
 * abilities given in quotes, whenever state-based actions are checked, and
 * {@see GameObject::definition()} has them from then on: its types, colors
 * and abilities are what they say for everything that asks.
 *
 * @since 0.8.0
 */
trait Changes
{
    /** What a permanent that has lost its ward is known by. */
    private const string NO_WARD = 'no ward';

    /**
     * Writes on every permanent what it is now because of others or of an
     * effect, and the abilities it is given (`Creatures you control have "…"`).
     *
     * @return void
     */
    private function giveAbilities(): void
    {
        $this->endowCards();
        $permanents = array_map(fn (int $id) => $this->objects[$id], $this->battlefield);
        // Nearly always nothing does; Riftstone Portal does from a graveyard.
        $any = array_filter(array_merge(...array_column($this->players, 'graveyard')), fn (int $id) => $this->objects[$id]->printed()->helpsFromThere() && $this->objects[$id]->printed()->givesAbilities()) !== []
            || array_filter($this->emblems(), fn (GameObject $emblem) => $emblem->printed()->givesAbilities()) !== [];
        foreach ($any ? [] : $permanents as $object) {
            if ($object->given() !== [] || $object->changes() !== [] || $object->definition()->givesAbilities()
                || preg_grep('/^(?:'.TextParser::GIVEN.'|'.TextParser::BECOMES.')/', array_merge(...array_column($object->untilEndOfTurn, 'keywords'))) !== []) {
                $any = true;
                break;
            }
        }
        if (! $any) {
            return;
        }
        // What an effect made of it, before what permanents say of what it is then: `Each noncreature artifact is …`.
        $lasting = array_map(fn (GameObject $object) => $this->changesOf($object, array_merge(...array_column($object->untilEndOfTurn, 'keywords'))), $permanents);
        $always = array_fill(0, count($permanents), []);
        foreach ($permanents as $index => $object) {
            $object->give($object->given(), $lasting[$index]);
        }
        for ($round = 0; $round < 4; $round++) {
            $found = $this->asItIs(fn (): array => array_map(fn (GameObject $object) => $this->keywords($object), $permanents));
            $changed = false;
            foreach ($permanents as $index => $object) {
                foreach ($this->changesOf($object, $found[$index]) as $change) {
                    if (! in_array($change, $lasting[$index], true) && ! in_array($change, $always[$index], true)) {
                        $always[$index][] = $change;
                        $changed = true;
                    }
                }
                $object->give([...TextParser::givenAbilities($found[$index]), ...$this->exiledAbilities($object, $found[$index]), ...$this->lentAbilities($object, $found[$index])], [...$always[$index], ...$lasting[$index]]);
            }
            if (! $changed) {
                return;
            }
        }
    }

    /**
     * The changes among an object's keywords, with what they count of it worked out.
     *
     * @param GameObject $object
     * @param string[]   $keywords
     *
     * @return array[]
     */
    private function changesOf(GameObject $object, array $keywords): array
    {
        return array_map(
            fn (array $change) => array_map(fn (mixed $value) => match (true) {
                $value === '#own mv' => $object->battlefieldManaValue(),
                is_string($value) && str_starts_with($value, '#own counters ') => $object->counter(substr($value, 14)),
                default => $value,
            }, $change),
            TextParser::changesAmong($keywords)
        );
    }

    /**
     * Keywords with the counts in their changes worked out, but for those of what changes.
     *
     * @param string[]   $keywords
     * @param GameObject $source
     * @param int        $controller
     * @param int        $x
     * @param int|null   $incarnation
     *
     * @return string[]
     */
    private function settledChanges(array $keywords, GameObject $source, int $controller, int $x = 0, ?int $incarnation = null): array
    {
        $shares = preg_grep('/^'.TextParser::SHARES.'/', $keywords);
        $keywords = array_diff($keywords, $shares);
        foreach ($shares as $keyword) {
            array_push($keywords, ...$this->shared(substr($keyword, strlen(TextParser::SHARES)), $source, $controller, $incarnation));
        }

        return array_map(function (string $keyword) use ($source, $controller, $x, $incarnation): string {
            // `Foods you control have all activated abilities of all creature cards exiled with CARDNAME.`: with that one.
            if (str_starts_with($keyword, TextParser::EXILED_ABILITIES) && $source->zone === GameObject::BATTLEFIELD) {
                return "{$keyword} by:{$source->id}";
            }
            // `Equipped creature has "{T}, Unattach CARDNAME: …"`: this one.
            $keyword = TextParser::givenBy($keyword, $source->id);
            if (str_contains($keyword, '_is_chosen')) {
                return $this->countedOut($keyword, $source, $controller);
            }
            if (! str_starts_with($keyword, TextParser::BECOMES) || ! str_contains($keyword, '"#')) {
                return $keyword;
            }
            $change = TextParser::changesAmong([$keyword])[0];
            foreach (['power', 'toughness'] as $stat) {
                if (is_string($change[$stat] ?? null) && ! str_starts_with($change[$stat], '#own ')) {
                    $change[$stat] = max(0, $change[$stat] === '#x' ? $x : $this->quantity(substr($change[$stat], 1), $source, $controller, $incarnation));
                }
            }
            foreach (['subtypes', 'colors'] as $what) {
                if (($change[$what] ?? null) === ['#chosen']) {
                    $change[$what] = array_values(array_filter([$source->chosen]));
                }
            }

            return TextParser::BECOMES.json_encode($change, JSON_THROW_ON_ERROR);
        }, $keywords);
    }

    /**
     * Each landwalk or protection that one of others has.
     *
     * @param string     $what        `landwalk` or `protection`, and whose; see {@see ExileText::SHARES}.
     * @param GameObject $source
     * @param int        $controller
     * @param int|null   $incarnation
     *
     * @return string[]
     */
    private function shared(string $what, GameObject $source, int $controller, ?int $incarnation): array
    {
        [$what, $whose] = explode(' of ', $what);
        $has = match ($whose) {
            'grave' => array_filter(array_map(fn (int $id) => $this->objects[$id], array_merge(...array_column($this->players, 'graveyard'))), fn (GameObject $o) => $o->printed()->isCreature()),
            'exiled' => $this->exiledCards('with {any}', $source, $controller, $incarnation),
            'yours' => array_filter($this->permanents($controller), $this->isCreature(...)),
        };
        $keywords = array_merge(...array_map(fn (GameObject $o) => $o->zone === GameObject::BATTLEFIELD ? $this->keywords($o) : $o->printed()->keywords, array_values($has)));

        return array_values(array_unique(preg_grep($what === 'landwalk' ? '/^(?:plains|island|swamp|mountain|forest)walk$/' : '/^protection from /', $keywords)));
    }

    /**
     * An effect on a permanent as {@see GameObject::$untilEndOfTurn} keeps it:
     * how long it lasts, and what it makes of it, worked out.
     *
     * @param array         $effect
     * @param GameObject    $object
     * @param EffectContext $context
     *
     * @return array|null Null when it would be over before it began (rule 611.2b).
     */
    private function lastingEffect(array $effect, GameObject $object, EffectContext $context): ?array
    {
        $effect['keywords'] = $this->settledChanges($effect['keywords'], $context->source, $context->controller, $context->x, $context->sourceIncarnation);
        $effect['keywords'] = str_replace('attacks THISONE ', "attacks o{$context->source->id} ", $effect['keywords']);
        foreach ($effect['keywords'] as $index => $keyword) {
            if (str_starts_with($keyword, TextParser::LASTS)) {
                unset($effect['keywords'][$index]);
                $effect['lasts'] = [
                    'until' => substr($keyword, strlen(TextParser::LASTS)), 'seat' => $context->controller,
                    'by' => $context->source->id, 'incarnation' => $context->sourceIncarnation ?? $context->source->incarnation,
                ];
            }
        }
        $effect['keywords'] = array_values($effect['keywords']);
        foreach ($this->changesOf($object, $effect['keywords']) as $change) {
            if (isset($change['power']) || isset($change['toughness'])) {
                $effect['base'] = [$change['power'] ?? null, $change['toughness'] ?? null];
            }
            if ($change['loses'] ?? false) {
                $effect['before'] = $this->battlefield;
            }
        }

        if (! $this->stillLasts($object, $effect)) {
            return null;
        }
        // CR 613.7a: Continuous effects from resolving spells/abilities receive a timestamp when created.
        $effect['ts'] ??= $this->timestampClock()->next();

        return $effect;
    }

    /** Whether an effect on a permanent is not over; what ends with a turn or with combat is taken off then. */
    private function stillLasts(GameObject $object, array $effect): bool
    {
        $lasts = $effect['lasts'] ?? null;
        if ($lasts === null || in_array($lasts['until'], ['always', 'next turn', 'combat', 'their combat'], true)) {
            return true;
        }
        if ($lasts['until'] === 'cast from exile') {
            $by = $this->objects[$lasts['by']] ?? null;

            return $by === null || $by->zone !== GameObject::STACK || ! str_starts_with((string) $by->castAs, GameObject::EXILE);
        }
        if ($lasts['until'] === 'itself tapped') {
            return $object->tapped;
        }
        if (str_starts_with($lasts['until'], 'counter ')) {
            return $object->counter(substr($lasts['until'], 8)) > 0;
        }

        return $this->controlLasts($object, $lasts);
    }

    /**
     * Takes effects off permanents that are over.
     *
     * @param string|null $ends `turn`, `combat` or `next turn` when that is what ends or begins now.
     *
     * @return void
     */
    private function endEffects(?string $ends = null): void
    {
        $this->endRules($ends);
        if ($ends === 'turn') {
            $this->endEndowing();
        }
        foreach ($this->phasedToo() as $id) {
            $object = $this->objects[$id];
            $copies = $object->copiesUntil();
            if ($object->untilEndOfTurn === [] && ! is_array($copies)) {
                continue;
            }
            $lasts = fn (array $effect): bool => match ($ends) {
                'turn' => isset($effect['lasts']) && $effect['lasts']['until'] !== 'combat',
                'combat' => ($effect['lasts']['until'] ?? '') !== 'combat' && (($effect['lasts']['until'] ?? '') !== 'their combat' || $object->controller !== $this->active),
                'next turn' => ($effect['lasts']['until'] ?? '') !== 'next turn' || $effect['lasts']['seat'] !== $this->active,
                default => $this->stillLasts($object, $effect),
            };
            $object->untilEndOfTurn = array_values(array_filter($object->untilEndOfTurn, $lasts));
            // `CARDNAME becomes a copy of target creature until your next turn.`
            if (is_array($copies) && ! $lasts(['lasts' => $copies])) {
                $object->endCopy();
            }
        }
    }

    /**
     * The keywords of a permanent that has lost its abilities: what it was
     * given since, and what is said of it that is no ability, such as that it
     * can't attack (rule 613.1f).
     *
     * @param GameObject $object
     *
     * @return string[]
     */
    private function keywordsLeft(GameObject $object): array
    {
        [$from, $before] = [-1, []];
        foreach ($object->untilEndOfTurn as $index => $effect) {
            if (isset($effect['before'])) {
                [$from, $before] = [$index, $effect['before']];
            }
        }
        $spares = array_unique(array_filter(array_column($object->changes(), 'loses'))) === ['but mana'];
        $stays = fn (string $keyword): bool => self::isNoAbility($keyword) || $spares && preg_match('/^'.TextParser::GIVEN.'[^:]+: (?!.*\btarget\b).*\bAdd /', $keyword) === 1;
        $kept = [$this->bonusSources, $this->bonuses];
        $given = function (array $sources) use ($object): array {
            [$this->bonusSources, $this->bonuses] = [$sources, []];

            return array_merge([], ...array_column($this->findBonuses($object), 'keywords'));
        };
        $loses = fn (array $keywords): bool => array_filter(TextParser::changesAmong($keywords), fn (array $change) => $change['loses'] ?? false) !== [];
        try {
            $sources = $this->bonusSources();
            if ($from === -1) {
                // The newest permanent that says so; what came before it gave is lost.
                foreach ($this->battlefield as $index => $id) {
                    if ($this->objects[$id]->attachedTo === $object->id && $loses($this->attachedKeywords($object, $this->objects[$id])) || in_array($id, $sources, true) && $loses($given([$id]))) {
                        $before = array_slice($this->battlefield, 0, $index);
                    }
                }
            }
            $keywords = $object->definition()->keywords;
            $also = $given($sources);
            foreach ($this->attachments($object) as $attached) {
                $more = $this->attachedKeywords($object, $attached);
                array_push($keywords, ...in_array($attached->id, $before, true) ? array_filter($more, $stays) : $more);
            }
            foreach ($object->untilEndOfTurn as $index => $effect) {
                array_push($keywords, ...$index < $from ? array_filter($effect['keywords'], $stays) : $effect['keywords']);
            }
            array_push($keywords, ...array_filter($also, $stays), ...$given(array_values(array_diff($sources, $before))));
            if ($object->goadedBy !== null) {
                $keywords[] = 'attacks each combat if able';
            }

            return array_values(array_unique(self::withoutLost($keywords)));
        } finally {
            [$this->bonusSources, $this->bonuses] = $kept;
        }
    }

    /** Whether a keyword only says what its permanent is or may do, so it cannot be lost. */
    private static function isNoAbility(string $keyword): bool
    {
        return str_starts_with($keyword, TextParser::BECOMES) || str_starts_with($keyword, TextParser::NEVER_HAS) || $keyword === 'saddled' || in_array($keyword, CardDefinition::RESTRICTIONS, true) || preg_match(TextParser::COMBAT_RULE, $keyword) === 1;
    }

    /**
     * Keywords, in the order they came to be, without those that were lost by then and those it can't have.
     *
     * @param string[] $keywords
     *
     * @return string[]
     */
    private static function withoutLost(array $keywords): array
    {
        $left = $never = [];
        $without = fn (array $all, string $lost): array => preg_grep('/^(?:'.$lost.')(?: from .+| \{\d+\})?$/', $all, PREG_GREP_INVERT) ?: [];
        foreach ($keywords as $keyword) {
            if (str_starts_with($keyword, TextParser::LOSES)) {
                $left = $without($left, $lost = substr($keyword, strlen(TextParser::LOSES)));
                // The ward of its own card is no keyword; see wardSleeps().
                array_push($left, ...(preg_match('/\bward\b/', $lost) ? [self::NO_WARD] : []));
            } elseif (str_starts_with($keyword, TextParser::NEVER_HAS)) {
                $never[] = substr($keyword, strlen(TextParser::NEVER_HAS));
            } else {
                $left[] = $keyword;
            }
        }

        return $never === [] ? $left : $without($left, implode('|', $never));
    }

    /** @return string[] What an Aura or Equipment gives the permanent it is attached to. */
    private function attachedKeywords(GameObject $object, GameObject $attached): array
    {
        $keywords = [];
        foreach ($this->settledChanges($this->bonusOf($attached)['keywords'], $attached, $attached->controller) as $keyword) {
            // `Enchanted creature can't attack you.`: two players, so its controller's opponent is the one it attacks.
            if ($keyword !== "can't attack you" || $attached->controller !== $object->controller) {
                $keywords[] = $keyword === "can't attack you" ? "can't attack" : $keyword;
            }
        }

        return $keywords;
    }
}
