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
 * What players can't cast, play or activate (rule 101.2: "can't" wins): what
 * permanents say while they are there, and what spells and abilities said
 * for a time, in {@see $bans}. {@see CastText} reads the rules.
 *
 * @since 0.8.0
 */
trait CastLimits
{
    /** @var list<array{rule: array, source: int, controller: int, seat: int|null, lasts: string, turn: int, begun?: bool}> What was forbidden for a time; `seat` is who `target` was. */
    public array $bans = [];

    /** `forbid`: `Your opponents can't cast spells this turn.` */
    private function effectForbid(EffectContext $fx): void
    {
        $seat = null;
        if (isset($fx->effect['target']) || ($fx->effect['sameTarget'] ?? false)) {
            $seat = match (true) {
                $fx->target === null => null,
                str_starts_with($fx->target, 'p:') => (int) substr($fx->target, 2),
                default => $this->statistic('seat', $this->objectOf($fx->target)),
            };
            if ($seat === null) {
                return;
            }
        }
        foreach ($fx->effect['rules'] as $rule) {
            // `You can cast only one more spell this turn.`: than those cast already.
            if (isset($rule['further'])) {
                $rule = ['more' => $this->castThisTurn($fx->controller, $rule['what']) + $rule['further']] + array_diff_key($rule, ['further' => true]);
            }
            $rule['what'] = $this->countedOut($rule['what'], $fx->source, $fx->controller, $fx->x, $fx->sourceIncarnation, $fx->target);
            $this->bans[] = ['rule' => $rule, 'source' => $fx->source->id, 'controller' => $fx->controller, 'seat' => $seat, 'lasts' => $fx->effect['lasts'], 'turn' => $this->turn];
        }
    }

    /**
     * What stops a player doing something with an object.
     *
     * @param string     $deed    `cast`, `land`, `activate`, `enter` or `unmask`.
     * @param int        $seat
     * @param GameObject $object  The card, or the source of the ability.
     * @param array|null $ability Null for one that makes mana.
     *
     * @return string|null The name of what says so.
     */
    private function forbiddenBy(string $deed, int $seat, GameObject $object, ?array $ability = null): ?string
    {
        foreach ($this->rulers() as $permanent) {
            if (! $permanent->definition()->forbids()) {
                continue;
            }
            foreach (preg_grep('/^'.TextParser::FORBIDS.'/', $this->keywords($permanent)) as $keyword) {
                $rule = json_decode(substr($keyword, strlen(TextParser::FORBIDS)), true);
                if ($this->isForbidden($rule, $deed, $seat, $object, $ability, $permanent->controller, $permanent, $permanent->enchantedPlayer)) {
                    return $permanent->name();
                }
            }
        }
        foreach ($this->bans as $ban) {
            if (($ban['lasts'] !== 'their next turn' || ($ban['begun'] ?? false))
                && $this->isForbidden($ban['rule'], $deed, $seat, $object, $ability, $ban['controller'], $this->objects[$ban['source']], $ban['seat'])) {
                return $this->objects[$ban['source']]->name();
            }
        }
        // `You can't cast CARDNAME unless an opponent lost life this turn.`
        foreach ($deed === 'cast' && $object->printed()->forbids() ? preg_grep('/^'.TextParser::FORBIDS.'/', $object->printed()->keywords) : [] as $keyword) {
            $rule = json_decode(substr($keyword, strlen(TextParser::FORBIDS)), true);
            if ($rule['who'] === 'own' && (isset($rule['from']) ? in_array($object->zone, $rule['from'], true) : ! $this->conditionMet($rule['unless'], $object, $seat))) {
                return $object->printed()->name;
            }
        }

        return null;
    }

    /**
     * Whether a rule forbids it.
     *
     * @param array      $rule       See {@see CastText}.
     * @param string     $deed
     * @param int        $seat       Who would do it.
     * @param GameObject $object
     * @param array|null $ability
     * @param int        $controller Who `you` is.
     * @param GameObject $source     What says so.
     * @param int|null   $whom       The player it enchants, or was aimed at.
     *
     * @return bool
     */
    private function isForbidden(array $rule, string $deed, int $seat, GameObject $object, ?array $ability, int $controller, GameObject $source, ?int $whom): bool
    {
        return $rule['deed'] === $deed
            && match ($rule['who']) {
                'opp' => $seat !== $controller,
                'you' => $seat === $controller,
                'all' => true,
                'worn', 'target' => $seat === $whom,
                default => false,
            }
        && match ($rule['when'] ?? null) {
            'your turn' => $this->active === $controller,
            'other turns' => $this->active !== $seat,
            'instant speed' => ! $this->sorcerySpeed($seat),
            'combat' => in_array($this->step, [Step::BeginCombat, Step::DeclareAttackers, Step::DeclareBlockers, Step::FirstStrikeDamage, Step::CombatDamage, Step::EndCombat], true),
            default => true,
        }
        && (! isset($rule['from']) || in_array($object->zone, $rule['from'], true))
        && (! isset($rule['notFrom']) || ! in_array($object->zone, $rule['notFrom'], true))
        && (! ($rule['mana'] ?? false) || $ability !== null && ! self::isManaAbility($ability))
        && (! isset($rule['loyalty']) || $rule['loyalty'] === isset($ability['cost']['loyalty']))
        && ($rule['what'] === '{any}' || $this->objectFits($object, ($rule['theirs'] ?? false) ? $this->countedOut($rule['what'], $source, $seat) : $rule['what'], null, $source))
        && (! isset($rule['more']) || $this->castThisTurn($seat, $rule['what']) >= $rule['more'])
        && (! isset($rule['if']) || $this->conditionMet($rule['if'], $source, $seat));
    }

    /**
     * Whether a player may cast a card as though it had flash, and how much more that costs.
     *
     * @param int        $seat
     * @param GameObject $object
     *
     * @return int|null Null when they may not.
     */
    private function flashFor(int $seat, GameObject $object, bool $costly = true): ?int
    {
        foreach ($this->rulers() as $ruler) {
            if (! $ruler->definition()->letsCastAtOnce()) {
                continue;
            }
            foreach (preg_grep('/^flash (?:all )?\{/', $this->keywords($ruler)) as $word) {
                $all = str_starts_with($word, 'flash all ');
                if (($all || $ruler->controller === $seat) && (($what = substr($word, $all ? 10 : 6)) === '{any}' || $this->objectFits($object, $what, null, $ruler))) {
                    return 0;
                }
            }
        }
        $costs = [];
        foreach (preg_grep('/^flash own /', $object->printed()->keywords) as $word) {
            if (preg_match('/^flash own pays (\d+)$/', $word, $m)) {
                $costs[] = (int) $m[1];
            } elseif (preg_match('/^flash own costs (.+)$/', $word, $m)) {
                array_push($costs, ...($costly && $this->costPlan($seat, $object, json_decode($m[1], true)) !== null ? [0] : []));
            } elseif ($this->conditionMet(substr($word, 13), $object, $seat)) {
                $costs[] = 0;
            }
        }

        return $costs === [] ? null : min($costs);
    }

    /**
     * What a card asks for besides mana to be cast as though it had flash,
     * when it has to be and nothing else lets its player do so.
     *
     * @param int        $seat
     * @param GameObject $spell
     * @param array      $options See {@see castOptions()}.
     *
     * @return array[]
     */
    private function itemsForFlash(int $seat, GameObject $spell, array $options): array
    {
        $words = array_values(preg_grep('/^flash own costs /', $spell->printed()->keywords));

        return $words === [] || $options['faceDown'] || $options['exiled'] !== '' || $options['rebound'] || $this->sorcerySpeed($seat) || $this->flashFor($seat, $spell, false) !== null
            ? [] : json_decode(substr($words[0], 16), true);
    }

    /**
     * What was forbidden until now is allowed again.
     *
     * @param string $ends `turn` as a turn ends, `next turn` as one begins.
     */
    private function endBans(string $ends): void
    {
        foreach ($this->bans as $index => $ban) {
            $over = match ($ban['lasts']) {
                'turn' => $ends === 'turn',
                'next turn' => $ends === 'next turn' && $this->active === $ban['controller'],
                'end of next turn' => $ends === 'turn' && $this->active === $ban['controller'] && $this->turn > $ban['turn'],
                default => $ends === 'turn' && ($ban['begun'] ?? false),
            };
            if ($over) {
                unset($this->bans[$index]);
            } elseif ($ban['lasts'] === 'their next turn' && $ends === 'next turn' && $this->active === ($ban['seat'] ?? 1 - $ban['controller'])) {
                $this->bans[$index]['begun'] = true;
            }
        }
        $this->bans = array_values($this->bans);
    }

    /**
     * What a saved game says is forbidden.
     *
     * @throws GameException When it is about objects or players there are not.
     *
     * @return list<array>
     */
    private function savedBans(mixed $saved): array
    {
        $valid = is_array($saved) && array_is_list($saved);
        foreach ($valid ? $saved : [] as $ban) {
            $valid = $valid && is_array($ban) && is_array($ban['rule'] ?? null) && is_string($ban['rule']['who'] ?? null) && is_string($ban['rule']['deed'] ?? null) && is_string($ban['rule']['what'] ?? null)
                && is_int($ban['source'] ?? null) && isset($this->objects[$ban['source']]) && is_int($ban['controller'] ?? null) && isset($this->players[$ban['controller']])
                && (! isset($ban['seat']) || is_int($ban['seat']) && isset($this->players[$ban['seat']])) && in_array($ban['lasts'] ?? null, ['turn', 'next turn', 'end of next turn', 'their next turn'], true) && is_int($ban['turn'] ?? null);
        }
        if (! $valid) {
            throw new GameException('Invalid saved limits on casting.');
        }

        return $saved;
    }
}
