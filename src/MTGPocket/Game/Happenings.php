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
 * Tells permanents what happened, for the triggered abilities read by
 * {@see HappeningText}: who did what to whom, once, whatever each of them
 * asks about it.
 *
 * @since 0.8.0
 */
trait Happenings
{
    /**
     * What is being told, besides the object: `seat` (whose it is, or who did it), `to` (whom it was done to: an object, or a
     * player's seat), `how` (what else can be said of it), `amount`, `nth` (how manieth this turn), `before` (how many counters there were), `whose` (who caused it), `ids` (all of them, for an attack)
     * and `wearers` (what was attached to an object that left).
     *
     * @var array{seat: int, to?: GameObject|int, how?: string[], amount?: int, nth?: int, before?: int, whose?: int|null, ids?: int[], wearers?: int[]}|null
     */
    private ?array $told = null;

    /** Effects that copy what an event was about, wherever that is by then. */
    private const array COPIES = ['copy_token', 'become_copy'];

    /** What a permanent can be that its card does not say. */
    public const array STATES = ['tapped', 'attacking', 'blocking', 'unblocked', 'blocked', 'enchanted', 'equipped', 'modified', 'renowned', 'goaded', 'suspected', 'facedown', 'transformed'];

    /** Whose spell or ability is resolving, if any. */
    private ?int $doer = null;

    /** @var array<int, int|null> Who tapped what is tapped since the last check, when a spell or ability did. */
    private array $tappers = [];

    /** @var int[] What was tapped as it was declared as an attacker, since the last check. */
    private array $sentOut = [];

    /** @var array<int|string> What has dealt damage already in the damage being dealt at once, and `p:SEAT` or `o:ID` for what has been dealt some. */
    private array $hitters = [];

    /**
     * Tells every permanent that something happened.
     *
     * @param string          $event  `one:…` about an object, `did:…` about a player; see {@see HappeningText::DEEDS}.
     * @param int             $seat   Whose object it is, or who did it.
     * @param GameObject|null $object
     * @param array           $more   What else is told; see {@see $told}.
     *
     * @return void
     */
    private function tell(string $event, int $seat, ?GameObject $object = null, array $more = []): void
    {
        $this->whileTold(['seat' => $seat] + $more, function () use ($event, $object): void {
            foreach ($this->watchers() as $permanent) {
                $this->trigger($permanent, $event, $permanent->controller, null, $object?->id ?? 0);
            }
            $this->tellWaiting($event, $object?->id ?? 0);
        });
    }

    /** `Whenever CARDNAME attacks and isn't blocked, …`: once blockers are declared. */
    private function tellUnblocked(): void
    {
        foreach ($this->unblockedAttackers($this->active) as $attacker) {
            $this->tell('one:unblocked', $this->active, $attacker, ['to' => $this->opponent($this->active)]);
        }
    }

    /** Tells that something has just become attached to a permanent. */
    private function nowAttached(GameObject $object): void
    {
        if (($host = $this->objects[$object->attachedTo ?? -1] ?? null) !== null) {
            $this->tell('one:attached', $object->controller, $object, ['to' => $host]);
        }
    }

    /** `At the beginning of each player's draw step, …`: a step or phase of the active player's, by all it is called. */
    private function begins(string ...$moments): void
    {
        $this->tell('did:begun', $this->active, null, ['how' => $moments]);
        // `At the beginning of your next main phase, …`: the other steps say so themselves.
        array_map($this->nowIs(...), preg_grep('/main phase$/', $moments));
    }

    /**
     * How damage is dealt to someone, with `again` when others have dealt them some at the same time: that is once for them.
     *
     * @param string[] $how
     * @param string   $whom
     *
     * @return string[]
     */
    private function hurtAgain(array $how, string $whom): array
    {
        $again = in_array($whom, $this->hitters, true);
        $this->hitters[] = $whom;

        return [...array_diff($how, ['again']), ...($again ? ['again'] : [])];
    }

    /** Tells that something is no longer attached to a permanent, also as it leaves the battlefield itself. */
    private function nowUnattached(GameObject $object, ?GameObject $host, ?int $controller = null, ?int $incarnation = null, ?CardDefinition $was = null): void
    {
        if ($host === null) {
            return;
        }
        $controller ??= $object->controller;
        if ($incarnation === null) {
            $this->tell('one:unattached', $controller, $object, ['to' => $host]);

            return;
        }
        $this->whileTold(['seat' => $controller, 'to' => $host], fn () => $this->trigger($object, 'one:unattached', $controller, $incarnation, $object->id, null, $was));
    }

    /** Tells who crews a Vehicle or saddles a Mount, as its cost is paid (rule 702.122). */
    private function crewedBy(array $crew, GameObject $vehicle, string $how): void
    {
        foreach ($crew as $id) {
            $this->happens("crew of {$vehicle->id}/{$vehicle->incarnation}", $this->objects[$id]->controller, $this->objects[$id]);
            $this->tell('one:crews', $this->objects[$id]->controller, $this->objects[$id], ['to' => $vehicle, 'how' => [$how]]);
        }
    }

    /** Tells that a Vehicle has become crewed or a Mount saddled, and how often this turn. */
    private function nowManned(GameObject $object, string $how): void
    {
        $this->happens($how, $object->controller, $object);
        $times = count(array_filter($this->happened, fn (array $fact) => $fact[0] === $how && $fact[2] === $object->id));
        $this->tell('one:manned', $object->controller, $object, ['how' => [$how], 'nth' => $times]);
    }

    /** A player faces a dilemma as they choose modes for a spell or ability. */
    private function facesDilemma(int $seat, GameObject $source): void
    {
        $this->happens('dilemma', $seat, $source);
        $this->tell('did:dilemma', $seat);
    }

    /** `Whenever a time counter is removed from CARDNAME while it's exiled, …` */
    private function countsDown(GameObject $object): void
    {
        $this->ownTrigger($object, 'one:uncounted', $object->owner, null, ['how' => ['counter:time', 'exiled', ...($object->counter('time') === 0 ? ['last'] : [])]]);
    }

    /**
     * What a card that is on no battlefield says of itself, wherever it has
     * gone: `When you discard CARDNAME, …`, `When CARDNAME becomes plotted, …`.
     *
     * @param GameObject $object
     * @param string     $event
     * @param int        $seat        Whose ability it is.
     * @param int|null   $incarnation Which one it was, when it has moved since.
     * @param array      $more        What else is told; see {@see $told}.
     */
    private function ownTrigger(GameObject $object, string $event, int $seat, ?int $incarnation, array $more = []): void
    {
        $own = array_values(array_filter($object->printed()->triggersOn($event), fn (array $ability) => ($ability['is'] ?? null) === 'self'));
        if ($own !== []) {
            $this->whileTold(['seat' => $seat] + $more, fn () => $this->trigger($object, $event, $seat, $incarnation, $object->id, null, $object->printed(), $own));
        }
    }

    /**
     * Does something while abilities can ask what is being told.
     *
     * @param array    $told
     * @param callable $does
     *
     * @return void
     */
    private function whileTold(array $told, callable $does): void
    {
        $before = [$this->told, $this->eventAmount];
        $this->told = $told;
        $this->eventAmount = $told['amount'] ?? $this->eventAmount;
        try {
            $does();
        } finally {
            [$this->told, $this->eventAmount] = $before;
        }
    }

    /**
     * Whether an ability waits for what is being told.
     *
     * @param array                         $ability
     * @param GameObject                    $source
     * @param int                           $controller Who controls the source.
     * @param int                           $context    The object it is about.
     * @param DepartureCharacteristics|null $was        What that was, when it has left.
     *
     * @return bool
     */
    private function waitsForThis(array $ability, GameObject $source, int $controller, int $context, ?DepartureCharacteristics $was): bool
    {
        $told = $this->told ?? ['seat' => $controller];
        $whose = fn (string $who, int $seat) => match ($who) {
            'you' => $seat === $controller,
            'opp' => $seat !== $controller,
            'enchanted' => $seat === $source->enchantedPlayer,
            default => true,
        };
        if (! $whose($ability['by'] ?? 'any', $told['seat'])) {
            return false;
        }
        $fits = fn () => ! isset($ability['kind']) || isset($this->objects[$context]) && $this->objectFits($this->objects[$context], $ability['kind'], $was, $source);
        if (! match ($ability['is'] ?? null) {
            'self' => $context === $source->id,
            // `When that creature dies this turn, …`; see LaterText.
            'those' => in_array($context, $ability['those'] ?? [], true),
            'attached' => $source->attachedTo === $context || in_array($source->id, $told['wearers'] ?? [], true),
            'selfOr' => $context === $source->id || $fits(),
            default => ! (($ability['other'] ?? false) && $context === $source->id) && $fits(),
        }) {
            return false;
        }
        foreach ($ability['how'] ?? [] as $how) {
            if (! match (true) {
                $how === 'yours', $how === 'theirs' => isset($told['whose']) && ($told['whose'] === $controller) === ($how === 'yours'),
                // `Whenever you cast a spell exiled with CARDNAME`
                $how === 'linked' => in_array("linked:{$source->id}:{$source->incarnation}", $told['how'] ?? [], true),
                // `from your graveyard`: the graveyard of whoever asks.
                str_contains($how, ':your ') => in_array(str_replace(':your ', ':', $how), $told['how'] ?? [], true) && ($this->objects[$context]->owner ?? null) === $controller,
                str_contains($how, ':their ') => in_array(str_replace(':their ', ':', $how), $told['how'] ?? [], true) && ($this->objects[$context]->owner ?? $controller) !== $controller,
                str_contains($how, ':a ') => in_array(str_replace(':a ', ':', $how), $told['how'] ?? [], true),
                // `if you didn't cast it from your hand`
                str_contains($how, 'cast by you') => in_array(str_replace(['not ', 'by you'], ['', "by {$controller}"], $how), $told['how'] ?? [], true) !== str_starts_with($how, 'not '),
                default => array_intersect(explode('|', $how), $told['how'] ?? []) !== [],
            }) {
                return false;
            }
        }
        // `a spell that targets only CARDNAME`: which of them, as it is on the stack, also while it resolves.
        if (isset($ability['stack']) && (($causing = $this->causing ?? $this->resolving) === null || ! $this->fitsOnStack($causing, $ability['stack'], $controller, $source))) {
            return false;
        }
        if (($ability['once'] ?? false) && in_array('again', $told['how'] ?? [], true)) {
            return false;
        }
        // `When the fourth plan counter is put on CARDNAME, …`: as they reach that many.
        if (isset($ability['reaches']) && (($told['before'] ?? 0) >= $ability['reaches'] || ($told['before'] ?? 0) + ($told['amount'] ?? 0) < $ability['reaches'])) {
            return false;
        }
        if (isset($ability['least']) && ($told['amount'] ?? 0) < $ability['least']) {
            return false;
        }
        if (isset($ability['exactly']) && ($told['amount'] ?? 0) !== $ability['exactly']) {
            return false;
        }
        // `your first instant or sorcery spell each turn`: the first of those, whatever came before.
        if (isset($ability['nth']) || isset($ability['after'])) {
            $nth = $told['nth'] ?? $this->timesHappened('cast', ($ability['inAll'] ?? false) ? 'any' : 'you', $ability['kind'] ?? '{any}', null, $told['seat']);
            if ($nth !== ($ability['nth'] ?? $nth) || $nth <= ($ability['after'] ?? 0)) {
                return false;
            }
        }
        if (($ability['along'] ?? false) && ! in_array($source->id, $told['ids'] ?? [], true)) {
            return false;
        }
        if (isset($ability['crowd'])) {
            [$least, $kind] = $ability['crowd'];
            $many = count(array_filter($told['ids'] ?? [], fn (int $id) => $this->objectFits($this->objects[$id], $kind, null, $source)));
            if ($many < $least || isset($ability['crowd'][2]) && $many !== $least) {
                return false;
            }
        }

        // `deals damage to an opponent or battle`
        if (($to = $told['to'] ?? null) instanceof GameObject && isset($ability['orTo'])) {
            return in_array(self::attackedAs($to), $ability['orTo'], true) && ($to->definition()->isBattle() || $to->definition()->isPlaneswalker());
        }

        return ! isset($ability['to']) || $this->doneTo($ability['to'], $told['to'] ?? null, $whose, $source, $controller);
    }

    /** Whether whom it was done to is whom an ability asks for. */
    private function doneTo(string $asked, GameObject|int|array|null $to, \Closure $whose, GameObject $source, int $controller): bool
    {
        return match (true) {
            // A spell has several targets.
            is_array($to) => array_filter($to, fn (GameObject|int $one) => $this->doneTo($asked, $one, $whose, $source, $controller)) !== [],
            $to === null => false,
            str_starts_with($asked, 'p:') => is_int($to) && $whose(substr($asked, 2), $to),
            is_int($to) => false,
            $asked === 'self' => $to->id === $source->id,
            default => $this->objectFits($to, $asked, null, $source),
        };
    }

    /**
     * The player `that player` is, in what is being told.
     *
     * @param string|true $which   `whose` for whose object it is, `owner` for who owns it, `doer` for who did it, `whom` for who controls what it was done to, or else whom it was done to or who did it.
     * @param int         $context The object it is about.
     *
     * @return int
     */
    private function toldPlayer(string|bool $which, int $context): int
    {
        return match (true) {
            $which === 'whom' && ($this->told['to'] ?? null) instanceof GameObject => $this->told['to']->controller,
            $which === 'owner' => $this->objects[$context]->owner,
            $which === 'doer' => $this->told['whose'] ?? $this->told['seat'],
            $which === true && is_int($this->told['to'] ?? null) => $this->told['to'],
            default => $this->told['seat'],
        };
    }

    /**
     * A player bends an element: pays for waterbending, earthbends, has an
     * ability of firebending resolve, or airbends, once however many are exiled.
     *
     * @param string $element `water`, `earth`, `fire` or `air`.
     * @param int    $seat
     *
     * @return void
     */
    private function bends(string $element, int $seat): void
    {
        $again = $element === 'air' && $this->muchDone('bent_air', 'any', $seat) > 0;
        $this->happened[] = ["bent_{$element}", $seat, 1, ''];
        if (! $again) {
            $this->tell('did:bent', $seat, null, ['how' => [$element]]);
        }
    }
}
