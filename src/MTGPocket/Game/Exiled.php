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
 * Finds the cards in exile that {@see ExileText} reads of, and moves or copies them.
 *
 * What a permanent, spell or ability exiled is written on the card, in
 * {@see GameObject::$exiledWith}, as it goes into exile.
 *
 * @since 0.14.0
 */
trait Exiled
{
    /** @var int[]|null What has been exiled to pay for what is being cast or activated, or null when nothing is. */
    private ?array $paidExile = null;

    /** How much had happened this turn before it. */
    private int $paidFrom = 0;

    /** @var int[] What was exiled to pay for what resolves, or by the ability that it follows from. */
    private array $exiledBefore = [];

    /** What an Aura is on, or was as it was sacrificed for its own ability (rule 608.2h). */
    private function wornBy(GameObject $source, ?GameObject $self, ?int $incarnation): ?GameObject
    {
        $on = $this->objects[$self !== null ? $self->attachedTo ?? -1 : $source->lastKnownDamage[$incarnation ?? -1]['object']['attachedTo'] ?? -1] ?? null;

        return $on?->zone === GameObject::BATTLEFIELD ? $on : null;
    }

    /** From now on, what is exiled is exiled to pay for this. */
    private function startPaying(GameObject $for): void
    {
        [$this->paidExile, $this->exiler] = [[], [$for->id, $for->incarnation]];
        $this->paidFrom = count($this->happened);
        $this->gathering = true;
    }

    /**
     * What an effect is about, when this same resolution has exiled it.
     *
     * @param array       $effect
     * @param string|null $target Its target.
     *
     * @return GameObject|null
     */
    private function cardJustExiled(array $effect, ?string $target): ?GameObject
    {
        $id = (int) ($effect['thatObject'] ?? (preg_match('/^o:(\d+)/', (string) $target, $m) ? $m[1] : -1));
        $card = in_array($id, $this->exiledNow, true) ? $this->objects[$id] : null;

        return $card?->zone === GameObject::EXILE ? $card : null;
    }

    /**
     * Which of what happened this turn paid for it: `the discarded card's
     * mana value`, `the revealed card's power`. See {@see Quantities::done()}.
     *
     * @return int[] Where it begins and ends, or none.
     */
    private function paidDeeds(): array
    {
        $paid = array_filter(array_slice($this->happened, $this->paidFrom), fn (array $fact) => in_array($fact[0], ['discarded', 'sacrificed', 'revealed', 'milled', 'back', 'tapped', 'uncounted'], true));

        return $paid === [] ? [] : [$this->paidFrom, count($this->happened)];
    }

    /** @return int[] What was exiled to pay for it, without the card itself. */
    private function donePaying(GameObject $for): array
    {
        $paid = array_values(array_diff($this->paidExile ?? [], [$for->id]));
        [$this->paidExile, $this->exiler] = [null, null];

        return $paid;
    }

    /** A spell becomes another object than the card that was cast, and a permanent another than the spell: what was exiled with it stays so (rule 400.7). */
    private function keepLinked(GameObject $object, int $before): void
    {
        foreach ($this->exile as $id) {
            if (($this->objects[$id]->exiledWith['id'] ?? null) === $object->id && $this->objects[$id]->exiledWith['incarnation'] === $before) {
                $this->objects[$id]->exiledWith['incarnation'] = $object->incarnation;
            }
        }
    }

    /** @var string[] What the spell that is being cast was exiled with, before it was. */
    private array $castLinked = [];

    /**
     * What a card in exile was exiled with, as an event about playing it says: see {@see Happenings::waitsForThis()}.
     *
     * @return string[]
     */
    private static function linkedAs(GameObject $card): array
    {
        return $card->zone !== GameObject::EXILE || $card->exiledWith === null ? [] : ["linked:{$card->exiledWith['id']}:{$card->exiledWith['incarnation']}"];
    }

    /** Which cards those are, with the X that was paid filled in: `a creature card with mana value X exiled with CARDNAME`. */
    private static function paidX(string $of, int $x): string
    {
        return (string) preg_replace('/(?<=_#)x(?=[&|}])/', (string) $x, $of);
    }

    /**
     * @param string     $of          `WHO {selector}`; see {@see ExileText}.
     * @param GameObject $source
     * @param int        $controller
     * @param int|null   $incarnation The source's.
     *
     * @return GameObject[]
     */
    private function exiledCards(string $of, GameObject $source, int $controller, ?int $incarnation = null): array
    {
        [$who, $kind] = explode(' ', $of, 2);
        $now = fn (): array => array_values(array_unique($this->exiledNow === [] ? $this->exiledBefore : $this->exiledNow));
        $with = fn (): array => array_filter($this->exile, fn (int $id) => $this->isLinked($this->objects[$id], $source, $incarnation));
        $ids = match ($who) {
            'now' => $now(),
            'with' => $with(),
            'them' => $now() ?: $with(),
            'one' => array_slice($now() ?: $with(), -1),
            'rest' => array_diff($with(), $now()),
            'all' => $this->exile,
            default => array_filter($this->exile, fn (int $id) => ctype_digit($who) ? $this->objects[$id]->owner === (int) $who : ($this->objects[$id]->owner === $controller) === ($who === 'you')),
        };
        $selector = Selector::described(str_contains($kind, '_#') ? $this->countedOut($kind, $source, $controller) : $kind) ?? 'none';

        return array_values(array_filter(array_map(fn (int $id) => $this->objects[$id], $ids), fn (GameObject $o) => Selector::fits($selector, fn (string $term) => match (true) {
            str_starts_with($term, 'counter:') => Selector::hasCounters($o->counters, substr($term, 8)),
            str_starts_with($term, 'one_is_') => $o->id === (int) substr($term, 7),
            $term === 'faceup' => self::isFaceUp($o),
            $term === 'owned' => $o->owner === $controller,
            $term === 'foretold' => $o->exiledBy === 'foretell',
            default => Selector::cardTerm($o->definition(), $term),
        })));
    }

    /**
     * `from_exile`: `Return all cards exiled with CARDNAME to the battlefield`,
     * `You may put a card exiled with CARDNAME into your hand`.
     */
    private function effectFromExile(EffectContext $fx): void
    {
        $aimed = $fx->effect['of'] === 'aimed';
        $cards = array_values(array_filter($aimed ? array_filter([$fx->affected]) : $this->exiledCards(self::paidX($fx->effect['of'], $fx->x), $fx->source, $fx->controller, $fx->sourceIncarnation), fn (GameObject $card) => ($card->zone === GameObject::EXILE || $aimed && $card->zone === GameObject::GRAVEYARD)
            // Only a permanent card can enter the battlefield (rule 110.4).
            && ($fx->effect['to'] !== 'battlefield' || $card->printed()->isPermanentCard())));
        $pick = $fx->effect['pick'] ?? null;
        if ($pick !== null && $cards !== []) {
            if ($fx->affected !== null) {
                $cards = in_array($fx->affected, $cards, true) ? [$fx->affected] : [];
            } elseif ($pick === 'random') {
                $cards = array_slice($this->random()->shuffleArray($cards), 0, 1);
            } elseif ($pick === 'may' || count($cards) > 1) {
                $this->askForOne($fx->controller, $fx->source, 'exile', array_map(fn (GameObject $card) => $card->id, $cards), $pick === 'may', $fx->effect);

                return;
            }
        }
        $this->followed = [];
        foreach ($cards as $card) {
            $before = "o:{$card->id}:{$card->incarnation}";
            $name = self::openName($card);
            $owner = $this->players[$card->owner]->name;
            switch ($fx->effect['to']) {
                case 'battlefield':
                    $this->putOntoBattlefield($card, ($fx->effect['owner'] ?? false) ? $card->owner : $fx->controller, tapped: $fx->effect['tapped'] ?? false, entryState: $this->arrival($fx->effect, $fx));
                    $this->log("{$card->name()} enters from exile.");
                    break;
                case 'hand':
                    $this->moveTo($card, GameObject::HAND);
                    $this->log(ucfirst($name)." goes from exile to {$owner}'s hand.");
                    break;
                case 'graveyard':
                    $this->moveTo($card, GameObject::GRAVEYARD);
                    $this->log("{$card->name()} goes from exile to {$owner}'s graveyard.");
                    break;
                case 'up':
                    $card->exiledBy = $card->exiledBy === 'face down' ? null : $card->exiledBy;
                    $this->log("{$card->name()} is turned face up in exile.");
                    break;
                case 'shuffled':
                    $this->shuffleIn([$card]);
                    $this->log("{$owner} shuffles {$name} into their library.");
                    break;
                default:
                    $this->backToLibrary($card->id, false);
            }
            $this->followed[$before] = "o:{$card->id}:{$card->incarnation}";
        }
    }

    /**
     * The activated abilities a permanent has from the cards it exiled; see {@see ExileText::aboutExiled()}.
     *
     * @param GameObject $object
     * @param string[]   $keywords
     *
     * @return string[]
     */
    private function exiledAbilities(GameObject $object, array $keywords): array
    {
        $lines = [];
        foreach ($keywords as $keyword) {
            if (str_starts_with($keyword, TextParser::EXILED_ABILITIES)) {
                [$of, $by] = explode(' by:', substr($keyword, strlen(TextParser::EXILED_ABILITIES))) + [1 => $object->id];
                [$of, $once] = str_ends_with($of, TextParser::ONLY_ONCE) ? [substr($of, 0, -strlen(TextParser::ONLY_ONCE)), true] : [$of, false];
                foreach ($this->exiledCards($of, $this->objects[(int) $by], $this->objects[(int) $by]->controller) as $card) {
                    $has = TextParser::activatedLines($card->printed());
                    array_push($lines, ...($once ? array_map(TextParser::onceEachTurn(...), $has) : $has));
                }
            }
        }

        return array_values(array_unique($lines));
    }

    /**
     * Copies of cards, in exile, to be cast from there (rule 707.12). One that is not is gone at once.
     *
     * @param int[] $ids
     * @param int   $owner Whose they are.
     *
     * @return int[]
     */
    private function copiedCards(array $ids, int $owner): array
    {
        $copies = [];
        foreach (array_filter($ids, fn (int $id) => in_array($this->objects[$id]->zone, [GameObject::EXILE, GameObject::HAND], true)) as $id) {
            $copy = new GameObject($this->nextId++, $owner, ['token' => true] + $this->copiableCard($this->objects[$id], true), GameObject::EXILE);
            $this->objects[$copy->id] = $copy;
            $copies[] = $this->exile[] = $copy->id;
        }

        return $copies;
    }
}
