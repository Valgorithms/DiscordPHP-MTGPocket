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

use MTGPocket\Cards\ColorIdentity;
use MTGPocket\Game\Mana\ManaCost;
use MTGPocket\Game\Mana\ManaPayer;

/**
 * What a player can make mana with, and how a cost is paid from it (rules 605 and 601.2g).
 *
 * A permanent has the mana ability its card says, and the other `ways` of
 * {@see ManaText}. {@see manaSources()} says what each makes now, and
 * {@see payFor()} tries them until the cost is paid, the plainest first: a
 * permanent is used in one way, and mana that can only be spent on some
 * things only for those.
 *
 * @since 0.8.0
 */
trait ManaSources
{
    /** How many ways to use the same permanents a payment tries. */
    private const int MOST_WAYS = 240;

    /**
     * What a payment is for, while it is worked out: `do` is `cast`,
     * `activate` or `foretell`, with the `object`, the `options` it is cast
     * with, the `ability`, and the `mana` it costs. Null for any other cost.
     */
    private ?array $spending = null;

    /**
     * Works out a payment for something, so that mana for it alone can be spent.
     *
     * @param array{do: string, object?: GameObject, options?: array, ability?: array, mana?: string} $on
     * @param callable(): (array|null)                                                               $payment
     *
     * @return array|null
     */
    private function spendingOn(array $on, callable $payment): ?array
    {
        $before = $this->spending;
        $this->spending = $on;
        try {
            return $payment();
        } finally {
            $this->spending = $before;
        }
    }

    /**
     * Whether mana can be spent on what is being paid for.
     *
     * @param string[]|null   $only   See {@see ManaText::manaLimit()}; null for anything.
     * @param GameObject|null $source What makes the mana.
     *
     * @return bool
     */
    private function maySpend(?array $only, ?GameObject $source): bool
    {
        if ($only === null) {
            return true;
        }
        $on = $this->spending;
        $does = ($on['ability']['effects'][0]['type'] ?? null) === 'open_door' ? 'unlock' : ($on['do'] ?? 'other');
        $object = $on['object'] ?? null;
        $faceDown = $does === 'cast' && ($on['options']['faceDown'] ?? false);
        foreach ($only as $limit) {
            [$what, $kind] = preg_match('/^([^{]*?) ?(\{.+\})$/', $limit, $m) ? [$m[1], $m[2]] : [$limit, null];
            [$verb, $how] = explode(' ', $what, 2) + [1 => ''];
            $fits = match (true) {
                // Jegantha: how much of it is for generic mana, ManaPayer sees to.
                $what === 'symbols' => true,
                $what === 'x' => str_contains($on['mana'] ?? '', '{X}'),
                $what === 'c' => str_contains($on['mana'] ?? '', '{C}'),
                $what === 'face up' => $does === 'activate' && self::isSpecialAction($on['ability']),
                $what === 'level' => ($on['ability']['effects'][0]['type'] ?? null) === 'class_level',
                $verb === 'other' => $how === '' ? $does === 'other' : $does === $how,
                $verb !== $does => false,
                $verb === 'activate' => ! self::isSpecialAction($on['ability']) && ($how === '' || ($on['ability']['effects'][0]['type'] ?? '') === 'attach'),
                default => match ($how) {
                    '' => true,
                    'elsewhere' => $object->zone !== GameObject::HAND,
                    'graveyard' => $object->zone === GameObject::GRAVEYARD,
                    'exile' => $object->zone === GameObject::EXILE,
                    'kicked' => $on['options']['kicked'] ?? false,
                    'facedown' => $faceDown,
                    'disturb' => ($on['options']['grave'] ?? null) === 'disturb',
                    'x' => str_contains((string) $object->printed()->cost, '{X}'),
                    default => false,
                },
            };
            // A face-down spell is a creature spell without a color or a type.
            if ($fits && ($kind === null || ($faceDown ? in_array($kind, ['{creature}', '{colorless}'], true) : $this->objectFits($object, $kind, null, $source)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * How a player would pay a cost from their mana pool and mana sources,
     * or null when they cannot.
     *
     * @param int    $seat
     * @param string $mana    A mana cost such as `{2}{R}`; may be empty.
     * @param int    $life    Life paid on top, e.g. for `Pay 2 life`.
     * @param int[]  $without Sources that cannot be tapped for it.
     * @param int    $x
     * @param int    $tax     Generic mana added, for commander tax, or taken off for affinity.
     * @param bool   $convoke   Untapped creatures can be tapped for {1} or one mana of their color (rule 702.51).
     * @param bool   $improvise Untapped artifacts can be tapped for {1} (rule 702.126).
     * @param int    $least     How much mana it costs at least; see {@see Costs::leastSpellCost()}.
     *
     * @return array{life: int, pool: array<string, int>, tap: int[], float: array<string, int>, made: array<int, string>, ways: array<int, array>, limited: array<int, int>, riders: string[], mana: int[], convoked: int[]}|null
     *         `ways` are those of {@see ManaText} its sources are used in, `limited` how much is taken from which limited
     *         mana in the pool, `riders` what the mana does to the spell, and `mana` what is tapped for mana.
     */
    private function payFor(int $seat, string $mana, int $life = 0, array $without = [], int $x = 0, int $tax = 0, bool $convoke = false, bool $improvise = false, int $least = 0): ?array
    {
        if ($mana !== '' && $this->spendsAnyMana($seat, ($this->spending['do'] ?? '') === 'cast' ? $this->spending['object']->printed() : null, ($this->spending['do'] ?? '') === 'activate' ? $this->spending['object'] : null)) {
            // What takes mana off takes off generic mana only, so that comes first.
            $generic = (int) (preg_match('/\{(\d+)\}/', $mana, $m) ? $m[1] : 0);
            $off = min($generic, max(0, -$tax));
            [$mana, $tax] = [(string) preg_replace(['/\{\d+\}/', '/\{(?!\d+\}|[XCS]\})[^}]+\}/'], ['{'.($generic - $off).'}', '{1}'], $mana), $tax < 0 && ! str_contains($mana, '{X}') ? 0 : $tax + $off];
        }
        $unpaid = $this->isUnpaid('life');
        if ($life > 0 && ($unpaid || $this->lifeIsFixed($seat))) {
            return null;
        }
        // `Spend only black mana on X.`, `Spend only mana produced by creatures to cast CARDNAME.`; see ManaText::ownMana().
        $own = ($this->spending['do'] ?? '') === 'cast' ? $this->spending['object']->printed()->keywords : [];
        foreach (preg_grep('/^x paid /', $own) as $keyword) {
            $mana = str_replace('{X}', str_repeat(substr($keyword, 7), $x), $mana);
        }
        $only = array_values(preg_grep(($this->spending['options']['alt'] ?? null) === 'conditional' ? '/^(?:instead )?paid by /' : '/^paid by /', $own));
        $mana = $this->lifeForMana($seat, $mana);
        $player = $this->players[$seat];
        $sources = [];
        foreach (array_diff_key($this->manaSources($seat), array_flip($without)) as $id => $source) {
            if ($only !== [] && ! $this->objectFits($this->objects[$id], strstr($only[0], '{'), null, $this->objects[$id])) {
                continue;
            }
            $ways = [array_diff_key($source, ['alts' => true]), ...$source['alts'] ?? []];
            $ways = self::mergedWays(array_values(array_filter($ways, fn (array $way) => $this->maySpend($way['only'] ?? null, $this->objects[$id]))));
            if ($ways !== []) {
                $sources[$id] = self::isSnow($this->objects[$id]) ? array_map(fn (array $way) => ['snow' => true] + (isset($way['filterAs']) ? ['filterAs' => ['snow' => true] + $way['filterAs']] : []) + $way, $ways) : $ways;
            }
        }
        if ($convoke) {
            foreach ($this->permanents($seat) as $object) {
                if ($this->isCreature($object) && ! $object->tapped && ! isset($sources[$object->id]) && ! in_array($object->id, $without, true)) {
                    $sources[$object->id] = [['count' => 1, 'colors' => [...$object->definition()->colors, 'C'], 'convoke' => true]];
                }
            }
        }
        if ($improvise) {
            foreach ($this->permanents($seat) as $object) {
                if ($object->definition()->is('Artifact') && ! $object->tapped && ! isset($sources[$object->id]) && ! in_array($object->id, $without, true)) {
                    $sources[$object->id] = [['count' => 1, 'colors' => ['C'], 'convoke' => true]];
                }
            }
        }
        $limits = fn (array $mana): bool => $this->maySpend($mana['only'], $this->objects[$mana['source']] ?? null);
        $snow = fn (array $mana): bool => isset($this->objects[$mana['source']]) && self::isSnow($this->objects[$mana['source']]);
        // What made the mana that is in the pool already is not remembered.
        $pool = $only === [] ? $player->manaPool->usable($limits, $snow) : new Mana\ManaPool();
        // The most mana there could be, so that what cannot be paid is known at once.
        $most = $pool->total() + array_sum(array_map(fn (array $ways) => max(array_map(fn (array $way) => max($way['count'], count($way['fixed'] ?? []), $way['filterAs']['count'] ?? ($way['filter'] ?? false ? 1 : 0)), $ways)), $sources));
        foreach (ManaCost::parse($mana)->payments($x) as $payment) {
            if ($tax !== 0) {
                $payment['mana']['generic'] = max(0, ($payment['mana']['generic'] ?? 0) + $tax);
            }
            if (($short = $least - array_sum($payment['mana'])) > 0) {
                $payment['mana']['generic'] = ($payment['mana']['generic'] ?? 0) + $short;
            }
            if (array_sum($payment['mana']) > $most) {
                continue;
            }
            foreach (self::waysToUse($sources) as $used) {
                $plan = $this->planWith($payment, $pool, $used);
                if ($plan === null) {
                    continue;
                }
                $chosen = array_intersect_key($used, array_flip($plan['tap']));
                $total = $payment['life'] + $life + array_sum(array_column($chosen, 'life'));
                if ($total > 0 && $total > $player->life || $unpaid && $payment['life'] > 0 || array_sum(array_column($chosen, 'energy')) > $player->energy) {
                    continue;
                }
                [$plan['pool'], $plan['limited']] = $player->manaPool->split($plan['pool'], $limits, $plan['snow'], $snow, $plan['symbols']);
                $riders = [];
                foreach ([...array_map(fn (int $id) => [$chosen[$id]['riders'] ?? [], $id], array_keys($chosen)), ...array_map(fn (int $index) => [$player->manaPool->limited()[$index]['riders'], $player->manaPool->limited()[$index]['source']], array_keys($plan['limited']))] as [$all, $id]) {
                    foreach ($all as $rider) {
                        if ($this->maySpend($rider['only'], $this->objects[$id] ?? null)) {
                            $riders[] = $rider['does'] === 'copied' ? "copied {$id}" : $rider['does'];
                        }
                    }
                }
                // Convoking with a creature is not tapping it for mana.
                $mana = array_keys(array_filter($chosen, fn (array $way) => ! ($way['convoke'] ?? false) && ! ($way['noTap'] ?? false)));
                $ways = array_filter($chosen, fn (array $way, int $id) => isset($this->objects[$id]->definition()->manaAbility['ways']) && ! ($way['convoke'] ?? false), ARRAY_FILTER_USE_BOTH);

                $from = implode('', array_map(fn (int $id) => ($chosen[$id]['convoke'] ?? false) ? '' : self::makesManaAs($this->objects[$id]), $plan['from']));
                unset($plan['from']);
                $plan['spent'] .= $from === '' ? '' : ":{$from}";

                return $plan + ['life' => $total, 'ways' => $ways, 'riders' => $riders, 'mana' => $mana, 'convoked' => array_keys(array_filter($chosen, fn (array $way) => $way['convoke'] ?? false))];
            }
        }

        return null;
    }

    /** Whether what a permanent makes is snow mana, for {S}. */
    private static function isSnow(GameObject $object): bool
    {
        return in_array('Snow', $object->definition()->supertypes, true);
    }

    /** What a permanent's mana is from, for `mana from a Treasure was spent to cast it`; see GameObject::MANA_FROM. */
    private static function makesManaAs(GameObject $object): string
    {
        $is = $object->definition();

        return implode('', array_keys(array_filter([
            GameObject::MANA_FROM['treasure'] => in_array('Treasure', $is->subtypes, true),
            GameObject::MANA_FROM['cave'] => in_array('Cave', $is->subtypes, true),
            GameObject::MANA_FROM['creature'] => $is->isCreature(),
            GameObject::MANA_FROM['snow'] => self::isSnow($object),
            // `Whenever you cast a permanent spell using mana produced by CARDNAME, …`
            "#{$object->id}." => str_contains($is->text, ' using mana produced by '),
        ])));
    }

    /** A cost with the mana that a permanent lets 2 life be paid for as Phyrexian mana: `For each {B} in a cost, you may pay 2 life rather than pay that mana.` */
    private function lifeForMana(int $seat, string $mana): string
    {
        foreach (preg_match('/\{[WUBRG]\}/', $mana) ? $this->permanents($seat) : [] as $permanent) {
            foreach (preg_grep('/^life pays /', $permanent->definition()->keywords) as $rule) {
                if (! $this->hasKeyword($permanent, $rule)) {
                    continue;
                }
                preg_match('/^life pays (one )?\{(\w)\}(?: of (.+))?$/', $rule, $m);
                if (isset($m[3]) && (($this->spending['do'] ?? '') !== 'cast' || ($this->spending['options']['faceDown'] ?? false) || ! $this->spending['object']->printed()->isPermanentCard() || ! $this->objectFits($this->spending['object'], $m[3], null, $permanent))) {
                    continue;
                }
                $mana = (string) preg_replace("/\\{{$m[2]}\\}/", "{{$m[2]}/P}", $mana, $m[1] === '' ? -1 : 1);
            }
        }

        return $mana;
    }

    /** One mana of any of several colors is one way, whichever ability makes it; those that cost nothing come first. */
    private static function mergedWays(array $ways): array
    {
        $plain = array_filter($ways, fn (array $way) => $way['count'] === 1 && array_diff(array_keys($way), ['count', 'colors', 'pain', 'only', 'if', 'unless']) === []);
        if (count($plain) > 1) {
            // A color that one of them makes without pain is never painful, and those come first.
            $painless = array_values(array_unique(array_merge(...array_values(array_map(fn (array $way) => array_diff($way['colors'], $way['pain'] ?? []), $plain)))));
            $pain = array_values(array_diff(array_unique(array_merge(...array_column($plain, 'colors'))), $painless));
            $ways = [['count' => 1, 'colors' => [...$painless, ...$pain]] + ($pain === [] ? [] : ['pain' => $pain]), ...array_diff_key($ways, $plain)];
        }
        $ways = array_values($ways);
        usort($ways, fn (array $a, array $b) => [self::wayCosts($a), isset($b['riders'])] <=> [self::wayCosts($b), isset($a['riders'])]);

        return $ways;
    }

    /** How much a way of making mana costs besides {T}, to use the others first. */
    private static function wayCosts(array $way): int
    {
        return 4 * (int) ($way['sacrifice'] ?? false) + 2 * (int) (isset($way['counter']) || isset($way['energy']) || isset($way['life'])) + (int) (isset($way['stays']) || isset($way['then']));
    }

    /**
     * Ways to use every source, each in one of its ways, the first of each before any other.
     *
     * @param array<int, array[]> $sources
     *
     * @return \Generator<int, array<int, array>>
     */
    private static function waysToUse(array $sources): \Generator
    {
        $first = array_map(fn (array $ways) => $ways[0], $sources);
        yield $first;
        $many = array_filter($sources, fn (array $ways) => count($ways) > 1);
        if ($many === []) {
            return;
        }
        // Each that makes the most it can.
        yield array_map(fn (array $ways) => $ways[array_search(max($counts = array_map(fn (array $way) => max($way['count'], $way['filterAs']['count'] ?? 0), $ways)), $counts, true)], $many) + $first;
        $tried = 0;
        $at = array_fill_keys(array_keys($many), 0);
        while ($tried++ < self::MOST_WAYS) {
            foreach ($at as $id => $index) {
                if ($index + 1 < count($many[$id])) {
                    $at[$id]++;
                    break;
                }
                $at[$id] = 0;
            }
            if (array_filter($at) === []) {
                return;
            }
            $used = [];
            foreach ($at as $id => $index) {
                $used[$id] = $many[$id][$index];
            }
            yield $used + $first;
        }
    }

    /**
     * Pays with each source used in one way.
     *
     * @param array                 $payment One of {@see ManaCost::payments()}.
     * @param Mana\ManaPool         $pool
     * @param array<int, array>     $sources
     *
     * @return array|null
     */
    private function planWith(array $payment, Mana\ManaPool $pool, array $sources): ?array
    {
        $plan = ManaPayer::plan($payment, $pool, $sources);
        // `{1}, {T}: Add one mana of any color.`: each one used that way costs {1} more.
        // A Signet's `{1}, {T}: Add {W}{U}.` works the same way, its {1} paid by other mana.
        $filters = array_keys(array_filter($sources, fn (array $source) => $source['filter'] ?? false));
        $others = array_sum(array_map(fn (array $source) => ($source['filter'] ?? false) ? 0 : $source['count'], $sources)) + $pool->total();
        // One of them, each in turn, then more and more together.
        $groups = $plan !== null ? [] : [...array_map(fn (int $id) => [$id], $filters), ...array_map(fn (int $k) => array_slice($filters, 0, $k), count($filters) > 1 ? range(2, count($filters)) : [])];
        // A filter land's `{W/U}` is paid with either color: each way is tried.
        foreach ($groups as $group) {
            if (count($group) > $others) {
                break;
            }
            $filtered = $sources;
            $ways = [$payment['mana']];
            foreach ($group as $id) {
                $filtered[$id] = $sources[$id]['filterAs'] ?? ['count' => 1, 'colors' => ['W', 'U', 'B', 'R', 'G']];
                $next = [];
                foreach ($ways as $way) {
                    foreach ($sources[$id]['filterPays'] ?? ['generic'] as $type) {
                        $next[] = [$type => ($way[$type] ?? 0) + ($sources[$id]['filterCost'] ?? 1)] + $way;
                    }
                }
                $ways = $next;
            }
            foreach ($ways as $way) {
                if (($plan = ManaPayer::plan(['mana' => $way] + $payment, $pool, $filtered)) !== null) {
                    return $plan;
                }
            }
        }

        return $plan;
    }

    /**
     * A permanent's mana ability as it is now, with the mana it makes only
     * under a condition: `{T}: Add {W}. Activate only if you control a Plains.`
     *
     * @param GameObject $object
     *
     * @return array|null
     */
    private function manaOf(GameObject $object): ?array
    {
        $ability = $object->definition()->manaAbility;
        if (! isset($ability['onlyIf'])) {
            return $ability;
        }
        $colors = [$ability, ...array_filter($ability['onlyIf'], fn (array $only) => $this->conditionMet($only['if'], $object, $object->controller))];
        $all = array_values(array_unique(array_merge(...array_column($colors, 'colors'))));
        // A color that one of them makes without pain is never painful, and those come first.
        $painless = array_merge(...array_map(fn (array $one) => array_diff($one['colors'], $one['pain'] ?? []), $colors));
        $pain = array_values(array_diff($all, $painless));

        return $all === [] ? null : ['count' => 1, 'colors' => [...array_diff($all, $pain), ...$pain]] + ($pain === [] ? [] : ['pain' => $pain]) + array_intersect_key($ability, ['ways' => true]);
    }

    /**
     * A player's untapped permanents with a mana ability they can use.
     *
     * @param int $seat
     *
     * @return array<int, array{count: int, colors: string[], pain?: string[], alts?: array[]}> `alts` are the other ways it can be used.
     */
    public function manaSources(int $seat): array
    {
        $sources = [];
        // Chromatic Lantern: `Lands you control have "{T}: Add one mana of any color."`
        $lantern = array_filter($this->permanents($seat), fn (GameObject $o) => $this->hasKeyword($o, 'lands tap for any color')) !== [];
        // `{T}, Tap an untapped creature you control: Add …`: one creature without a mana ability for each.
        $helpers = null;
        $tapping = $this->whatTappingDoes($seat);
        foreach ($this->permanents($seat) as $object) {
            $ability = $this->manaOf($object);
            if ($lantern && $object->definition()->isLand() && ($ability === null || (($ability['count'] ?? 0) === 1 && ! isset($ability['fixed']) && ! ($ability['filter'] ?? false) && ! ($ability['noTap'] ?? false) && ! ($ability['sacrifice'] ?? false)))) {
                $ability = ['count' => 1, 'colors' => array_values(array_unique([...($ability['colors'] ?? []), 'W', 'U', 'B', 'R', 'G']))] + ($ability ?? []);
            }
            // A filter that doesn't tap: `{2}: Add one mana of any color.`, or once each turn.
            $noTap = $ability['noTap'] ?? false;
            if ($noTap && ($ability['once'] ?? false) && ($object->used[-1] ?? 0) === $this->turn) {
                continue;
            }
            if ($ability === null || ($object->tapped && ! $noTap) || $this->hasKeyword($object, "abilities can't be activated") || $this->forbiddenBy('activate', $seat, $object) !== null) {
                continue;
            }
            // A creature's {T} abilities need it to have been under your control since your turn began (rule 302.6).
            if ($this->isCreature($object) && $object->sick && ! $noTap && ! $this->actsAtOnce($object)) {
                continue;
            }
            $ways = $ability['ways'] ?? [];
            unset($ability['ways']);
            $found = [];
            foreach ($ability === ['count' => 0, 'colors' => ['C']] ? $ways : [$ability, ...$ways] as $way) {
                array_push($found, ...$this->readyWays($way, $object, $seat, $tapping, $helpers));
            }
            if ($found !== []) {
                $sources[$object->id] = $found[0] + (count($found) > 1 ? ['alts' => array_slice($found, 1)] : []);
            }
        }
        // Lands and creatures before Treasures, which are used up.
        uasort($sources, fn (array $a, array $b) => self::wayCosts($a) <=> self::wayCosts($b));

        return $sources;
    }

    /**
     * What one mana ability of a permanent makes now, worked out.
     *
     * @param array      $ability
     * @param GameObject $object
     * @param int        $seat
     * @param array[]    $tapping What tapping permanents for mana adds, and who says it.
     * @param int|null   $helpers Creatures left to tap for abilities that need one.
     *
     * @return array[] None when it can't be used, several when its mana can be of different colors in several ways.
     */
    private function readyWays(array $ability, GameObject $object, int $seat, array $tapping, ?int &$helpers): array
    {
        // Thran Portal: `Mana abilities of CARDNAME cost an additional 1 life to activate.`
        foreach (preg_grep('/^mana abilities take \d+ life$/', $this->keywords($object)) as $keyword) {
            $ability['life'] = ($ability['life'] ?? 0) + (int) substr($keyword, 20);
        }
        if (isset($ability['counter']) && $object->counter($ability['counter']) <= 0
            || isset($ability['if']) && ! $this->conditionMet($ability['if'], $object, $seat) || isset($ability['unless']) && $this->conditionMet($ability['unless'], $object, $seat)
            || ($ability['energy'] ?? 0) > $this->players[$seat]->energy || ($ability['life'] ?? 0) >= $this->players[$seat]->life
            || isset($ability['life']) && $this->isUnpaid('life', null, true) || ($ability['sacrifice'] ?? false) && $this->isUnpaid('sacrifice', $object, true)) {
            return [];
        }
        if (isset($ability['filterAs'])) {
            return array_map(fn (array $made) => ['filterAs' => $made] + $ability, $this->readyWays($ability['filterAs'], $object, $seat, ($ability['noTap'] ?? false) ? [] : $tapping, $helpers));
        }
        if (($ability['chosen'] ?? false) && $object->chosen !== null) {
            $ability['colors'] = [$object->chosen];
        }
        if (isset($ability['among'])) {
            $ability['colors'] = $this->colorsAmong($ability['among'], $object, $seat);
            if ($ability['colors'] === []) {
                return [];
            }
            if ($ability['each'] ?? false) {
                [$ability['count'], $ability['fixed']] = [count($ability['colors']), array_map(fn (string $color) => [$color], $ability['colors'])];
            }
        }
        $count = match (true) {
            isset($ability['countPer']) => count(array_filter($this->permanents($seat), fn (GameObject $o) => $this->isOfType($o, $ability['countPer'], $object))),
            isset($ability['counts']) => $this->quantity($ability['counts'], $object, $seat),
            $ability['powerCount'] ?? false => $this->power($object),
            default => null,
        };
        if ($count !== null) {
            if ($count <= 0) {
                return [];
            }
            $ability['count'] = $count;
        }
        // `{T}, Remove a charge counter from this land: Add one mana of any color.` beside `{T}: Add {R}.`
        if (isset($ability['withCounter']) && $object->counter($ability['withCounter'][0]) > 0) {
            $ability['colors'] = array_values(array_unique([...$ability['colors'], ...$ability['withCounter'][1]]));
        }
        if (($ability['tapCreature'] ?? false) || isset($ability['withCreature'])) {
            $helpers ??= count(array_filter($this->permanents($seat), fn (GameObject $o) => $this->isCreature($o) && ! $o->tapped && $o->definition()->manaAbility === null));
            if ($helpers > 0) {
                $helpers--;
                $ability = isset($ability['withCreature']) ? $ability['withCreature'] + ['tapCreature' => true] : $ability;
            } elseif ($ability['tapCreature'] ?? false) {
                return [];
            }
            unset($ability['withCreature']);
        }
        $ways = [$ability];
        // `Add two mana of different colors.`: each two of them.
        if ($ability['different'] ?? false) {
            unset($ability['different']);
            $ways = [];
            foreach ($ability['colors'] as $index => $one) {
                foreach (array_slice($ability['colors'], $index + 1) as $other) {
                    $ways[] = ['fixed' => [[$one], [$other]], 'colors' => [$one, $other]] + $ability;
                }
            }
        }
        if (($ability['noTap'] ?? false) || $ability['count'] === 0) {
            return $ways;
        }
        $taps = $this->tappedFor($object, $tapping);

        return $taps === self::ONLY_TAPPED ? $ways : array_merge(...array_map(fn (array $way) => self::asTapped($way, $taps), $ways));
    }

    /** Nothing, for {@see tappedFor()}. */
    private const array ONLY_TAPPED = ['makes' => null, 'one' => false, 'many' => false, 'times' => 1, 'adds' => []];

    /**
     * What is said of permanents a player taps for mana, and who says it; see {@see ManaText::tappingMakes()}.
     *
     * @param int $seat
     *
     * @return array<int, array{0: string, 1: GameObject}>
     */
    private function whatTappingDoes(int $seat): array
    {
        $tapping = [];
        foreach ($this->rulers() as $ruler) {
            foreach (preg_grep('/^tapping /', $this->keywords($ruler)) ?: [] as $keyword) {
                if ($ruler->controller === $seat || str_starts_with($keyword, 'tapping each ')) {
                    $tapping[] = [$keyword, $ruler];
                }
            }
        }

        return $tapping;
    }

    /**
     * The effects of a mana ability that is activated by itself, for its {T}: what tapping its permanent does goes with them.
     *
     * @param array[]    $effects
     * @param GameObject $object
     *
     * @return array[]
     */
    private function tappedByHand(array $effects, GameObject $object): array
    {
        $taps = $this->tappedFor($object, $this->whatTappingDoes($object->controller));

        return $taps === self::ONLY_TAPPED ? $effects : array_map(fn (array $effect) => in_array($effect['type'], ['mana', 'add_mana'], true) ? ['tapped' => $taps + ['made' => []]] + $effect : $effect, $effects);
    }

    /**
     * What becomes of the mana of a permanent that is tapped for it, by what others say:
     * `Whenever enchanted land is tapped for mana, its controller adds an additional {G}.`,
     * `If you tap a permanent for mana, it produces twice as much of that mana instead.`
     *
     * @param GameObject $object
     * @param array[]    $tapping See {@see readyWays()}.
     *
     * @return array{makes: string[]|null, one: bool, many: bool, times: int, adds: array<int, array{if: string|null, adds: string[]|string}>}
     *     `makes` are the colors it makes instead, `one` of them alone, or only if it makes `many`; `adds` is what is added, each with the colors it can be,
     *     or `same` for one of a type it makes, `if` it makes some of that color.
     */
    private function tappedFor(GameObject $object, array $tapping): array
    {
        $taps = self::ONLY_TAPPED;
        $colors = fn (string $word, GameObject $from): array => match ($word) {
            'any' => ColorIdentity::ORDER,
            'chosen' => [$from->chosen ?? 'C'],
            default => [$word],
        };
        foreach ($tapping as [$keyword, $from]) {
            if (! preg_match('/^tapping (?:each )?(?<what>\{[^{}]+\}) (?:if \{(?<if>.+)\} )?(?:for (?<for>C|chosen) )?(?<does>adds|times|makes) (?<made>.+)$/', $keyword, $m)
                || ! $this->objectFits($object, $m['what'], null, $from) || $m['if'] !== '' && ! $this->conditionMet($m['if'], $from, $from->controller)) {
                continue;
            }
            if ($m['does'] === 'times') {
                $taps['times'] *= (int) $m['made'];
            } elseif ($m['does'] === 'makes') {
                [$made, $one, $many] = explode(' ', $m['made']) + [1 => null, 2 => null];
                [$taps['makes'], $taps['one'], $taps['many']] = [$colors($made, $from), $taps['one'] || $one !== null, $many !== null];
            } else {
                foreach (explode(' ', $m['made']) as $word) {
                    $taps['adds'][] = ['if' => $m['for'] === '' ? null : $colors($m['for'], $from)[0], 'adds' => $word === 'same' ? 'same' : $colors($word, $from)];
                }
            }
        }
        foreach ($object->definition()->isLand() ? $this->battlefield : [] as $id) {
            if ($this->objects[$id]->attachedTo === $object->id) {
                foreach (preg_grep('/^enchanted land adds /', $this->keywords($this->objects[$id])) ?: [] as $keyword) {
                    foreach (explode(' ', substr($keyword, strlen('enchanted land adds '))) as $word) {
                        $taps['adds'][] = ['if' => null, 'adds' => $word === 'same' ? 'same' : $colors($word, $this->objects[$id])];
                    }
                }
            }
        }

        return $taps;
    }

    /**
     * The ways to use a mana ability with what tapping its permanent does.
     *
     * @param array $ability
     * @param array $taps    See {@see tappedFor()}.
     *
     * @return array[]
     */
    private static function asTapped(array $ability, array $taps): array
    {
        $count = max($ability['count'], count($ability['fixed'] ?? []));
        // `for two or more mana`: with what else makes it more, but not what is added to it.
        if ($taps['makes'] !== null && (! $taps['many'] || $count * $taps['times'] > 1)) {
            $count = $taps['one'] ? 1 : $count;
            $ability = ['count' => $count, 'colors' => $taps['makes']] + ($count > 1 && count($taps['makes']) > 1 ? ['same' => true] : []) + array_diff_key($ability, ['fixed' => 1, 'same' => 1, 'pain' => 1]);
        }
        $made = $ability['fixed'] ?? array_fill(0, $ability['count'], $ability['colors']);
        $asks = $taps['times'] > 1 || array_filter($taps['adds'], fn (array $more) => $more['if'] !== null || $more['adds'] === 'same') !== [];
        $all = match (true) {
            // One of any color is a way for each of them when the rest depends on it.
            $ability['same'] ?? false => array_map(fn (string $color) => array_fill(0, count($made), [$color]), $ability['colors']),
            $asks => self::eachColor($made),
            default => [$made],
        };
        $ways = [];
        foreach ($all as $fixed) {
            $types = array_values(array_unique(array_merge(...$fixed)));
            // Each as often as it is made: that is what is tapped for, before anything else adds to it.
            $fixed = array_merge(...array_fill(0, $taps['times'], $fixed));
            $own = count($fixed);
            foreach ($taps['adds'] as ['if' => $if, 'adds' => $more]) {
                if ($if === null || in_array($if, $types, true)) {
                    $fixed[] = $more === 'same' ? $types : $more;
                }
            }
            $ways[] = ['own' => $own, 'fixed' => $fixed, 'count' => count($fixed), 'colors' => array_values(array_unique(array_merge(...$fixed)))] + array_diff_key($ability, ['same' => true]);
        }

        return $ways;
    }

    /**
     * Mana that can be of several colors, as each it can be; which comes first does not matter.
     *
     * @param string[][] $mana The colors each of it can be.
     *
     * @return string[][][]
     */
    private static function eachColor(array $mana): array
    {
        $all = ['' => []];
        foreach ($mana as $colors) {
            $next = [];
            foreach ($all as $made) {
                foreach ($colors as $color) {
                    $with = [...$made, [$color]];
                    $key = array_merge(...$with);
                    sort($key);
                    $next[implode('', $key)] = $with;
                }
            }
            $all = $next;
        }

        return array_values($all);
    }

    /**
     * The colors, or types, some mana can be of: `among` of {@see ManaText}.
     *
     * @param string     $among  `commander`, `self`, `yours` or `theirs` for what lands could produce, `basic …` for
     *                           basic ones, or `{selectors}`, with `grave` before them for cards in the graveyard.
     * @param GameObject $source
     * @param int        $seat
     *
     * @return string[]
     */
    private function colorsAmong(string $among, GameObject $source, int $seat): array
    {
        if ($among === 'self') {
            return $source->definition()->colors;
        }
        if ($among === 'exiled') {
            return array_values(array_intersect(ColorIdentity::ORDER, array_merge([], ...array_map(fn (GameObject $o) => $o->printed()->colors, $this->exiledCards('with {any}', $source, $seat)))));
        }
        if ($among === 'commander') {
            $found = array_map(fn (int $id) => $this->objects[$id]->owner === $seat ? ColorIdentity::of($this->objects[$id]->card) : [], array_keys($this->commanders));

            return array_values(array_intersect(ColorIdentity::ORDER, array_merge([], ...$found)));
        }
        if (preg_match('/^(types )?(basic )?(yours|theirs)(?: (\{.+\}))?$/', $among, $m)) {
            $colors = [];
            foreach ($this->permanents($m[3] === 'yours' ? $seat : $this->opponent($seat)) as $land) {
                if (isset($m[4]) ? $this->objectFits($land, $m[4], null, $source) : $land->definition()->isLand() && ($m[2] === '' || in_array('Basic', $land->definition()->supertypes, true))) {
                    array_push($colors, ...$this->typesFrom($land));
                }
            }

            return array_values(array_intersect([...ColorIdentity::ORDER, ...$m[1] === '' ? [] : ['C']], $colors));
        }
        $grave = str_starts_with($among, 'grave ');
        preg_match_all('/\{[^{}]+\}/', $among, $kinds);
        $objects = $grave ? array_map(fn (int $id) => $this->objects[$id], $this->players[$seat]->graveyard) : $this->permanents($seat);
        $colors = array_map(fn (GameObject $o) => array_filter($kinds[0], fn (string $kind) => $this->objectFits($o, $kind, null, $source)) === [] ? [] : $o->definition()->colors, $objects);

        return array_values(array_intersect(ColorIdentity::ORDER, array_merge([], ...array_values($colors))));
    }

    /**
     * The types of mana a permanent could produce, but for what it asks of others itself.
     *
     * @param GameObject $land
     *
     * @return string[]
     */
    private function typesFrom(GameObject $land): array
    {
        $types = [];
        $mana = $this->manaOf($land) ?? [];
        foreach ([$mana, ...$mana['ways'] ?? []] as $way) {
            if (! isset($way['among']) && ($way['count'] ?? 0) > 0) {
                array_push($types, ...($way['chosen'] ?? false) && $land->chosen !== null ? [$land->chosen] : $way['colors']);
            } elseif (isset($way['filterAs']) && ! isset($way['filterAs']['among'])) {
                array_push($types, ...$way['filterAs']['colors']);
            }
        }

        return $types;
    }

    /** Mana goes away as each step and phase ends (rule 500.4), but for what a card says stays or becomes something else. */
    private function emptyPools(): void
    {
        foreach ($this->players as $seat => $player) {
            [$stays, $becomes] = [[], null];
            foreach ($player->manaPool->total() === 0 ? [] : $this->rulers() as $ruler) {
                foreach (preg_grep('/^'.TextParser::UNSPENT.'/', $this->keywords($ruler)) ?: [] as $keyword) {
                    [$who, $how, $type] = explode(' ', substr($keyword, strlen(TextParser::UNSPENT)));
                    if ($who === 'you' && $ruler->controller !== $seat) {
                        continue;
                    }
                    if ($how === 'becomes') {
                        $becomes = $type;
                    } else {
                        array_push($stays, ...$type === 'any' ? Mana\ManaCost::TYPES : [$type]);
                    }
                }
            }
            $player->manaPool->empty($this->step === Step::Cleanup, $stays, $becomes);
        }
    }
}
