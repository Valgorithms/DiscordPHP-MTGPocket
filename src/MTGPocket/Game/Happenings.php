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
     * player's seat), `how` (what else can be said of it), `amount`, `nth` (how manieth this turn), `ids` (all of them, for an attack)
     * and `wearers` (what was attached to an object that left).
     *
     * @var array{seat: int, to?: GameObject|int, how?: string[], amount?: int, nth?: int, ids?: int[], wearers?: int[]}|null
     */
    private ?array $told = null;

    /** Effects that copy what an event was about, wherever that is by then. */
    private const array COPIES = ['copy_token', 'become_copy'];

    /** What a permanent can be that its card does not say. */
    public const array STATES = ['tapped', 'attacking', 'blocking', 'enchanted', 'equipped', 'modified', 'goaded', 'suspected', 'facedown', 'transformed'];

    /** @var int[] What has dealt damage already in the damage being dealt at once. */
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
        // `a spell that targets only CARDNAME`: which of them, as it is on the stack.
        if (isset($ability['stack']) && ($this->causing === null || ! $this->fitsOnStack($this->causing, $ability['stack'], $controller, $source))) {
            return false;
        }
        if (($ability['once'] ?? false) && in_array('again', $told['how'] ?? [], true)) {
            return false;
        }
        if (isset($ability['least']) && ($told['amount'] ?? 0) < $ability['least']) {
            return false;
        }
        // `your first instant or sorcery spell each turn`: the first of those, whatever came before.
        if (isset($ability['nth']) || isset($ability['after'])) {
            $nth = $told['nth'] ?? $this->timesHappened('cast', 'you', $ability['kind'] ?? '{any}', null, $told['seat']);
            if ($nth !== ($ability['nth'] ?? $nth) || $nth <= ($ability['after'] ?? 0)) {
                return false;
            }
        }
        if (isset($ability['crowd'])) {
            [$least, $kind] = $ability['crowd'];
            if (count(array_filter($told['ids'] ?? [], fn (int $id) => $this->objectFits($this->objects[$id], $kind, null, $source))) < $least) {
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
     * @param string|true $which   `whose` for whose object it is, `owner` for who owns it, or else whom it was done to or who did it.
     * @param int         $context The object it is about.
     *
     * @return int
     */
    private function toldPlayer(string|bool $which, int $context): int
    {
        return match (true) {
            $which === 'owner' => $this->objects[$context]->owner,
            $which === true && is_int($this->told['to'] ?? null) => $this->told['to'],
            default => $this->told['seat'],
        };
    }
}
