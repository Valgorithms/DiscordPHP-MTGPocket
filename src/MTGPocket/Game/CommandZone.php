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
 * What is in the command zone and is no card: emblems (rule 114) and the
 * monarch (rule 724). Each is an object made of the text it has, so that its
 * abilities trigger, give and forbid as those of a permanent do.
 *
 * {@see rulers()} are all that can say something about the game as it goes on;
 * ask those, not only {@see Game::permanents()}, wherever a static ability of
 * an emblem counts.
 *
 * @since 0.8.0
 */
trait CommandZone
{
    /** The type of what stands for the monarch. */
    private const string MONARCH = 'Monarch';

    /** What the monarch has (rule 724.2). */
    private const string MONARCH_TEXT = "At the beginning of your end step, draw a card.\nWhenever a creature deals combat damage to you, its controller becomes the monarch.";

    /**
     * What is in the command zone and is no card.
     *
     * @param int|null $seat Whose; null for everyone's.
     *
     * @return GameObject[]
     */
    public function emblems(?int $seat = null): array
    {
        $emblems = [];
        foreach ($this->command as $id) {
            if ($this->objects[$id]->printed()->isToken() && ($seat === null || $this->objects[$id]->controller === $seat)) {
                $emblems[] = $this->objects[$id];
            }
        }

        return $emblems;
    }

    /**
     * What can say something about the game: permanents and emblems.
     *
     * @param int|null $seat Whose; null for everyone's.
     *
     * @return GameObject[]
     */
    private function rulers(?int $seat = null): array
    {
        return $this->command === [] ? $this->permanents($seat) : [...$this->permanents($seat), ...array_filter($this->emblems($seat), $this->isInForce(...))];
    }

    /** Whether what was said `for as long as you control CARDNAME` is still so. */
    private function isInForce(GameObject $emblem): bool
    {
        [$id, $incarnation] = $emblem->card['with'] ?? [null, null];
        $with = $this->objects[$id ?? 0] ?? null;

        return $id === null || $with !== null && $with->zone === GameObject::BATTLEFIELD && $with->incarnation === $incarnation && ($with->controller === $emblem->controller || $emblem->card['lasts'] === 'stays');
    }

    /** How much life damage takes from a player: `Damage that would reduce your life total to less than 1 reduces it to 1 instead.` */
    private function lifeLostTo(int $seat, int $damage): int
    {
        $left = $this->players[$seat]->life;

        if ($this->lifeIsFixed($seat)) {
            return 0;
        }
        foreach ($this->rulers($seat) as $ruler) {
            // With less than that, there is nothing for it to stop at.
            if (($least = $this->keywordAmount($ruler, 'life stays at')) > 0 && $left >= $least) {
                $damage = min($damage, $left - $least);
            }
        }

        return $damage;
    }

    /** `Your life total can't change.`: they can't gain, lose, pay or exchange life (rule 119.7). */
    private function lifeIsFixed(int $seat): bool
    {
        return array_filter($this->rulers($seat), fn (GameObject $ruler) => $this->hasKeyword($ruler, "life can't change")) !== [];
    }

    /** The seat of the monarch, or null while there is none. */
    public function monarch(): ?int
    {
        foreach ($this->emblems() as $emblem) {
            if ($emblem->printed()->is(self::MONARCH)) {
                return $emblem->controller;
            }
        }

        return null;
    }

    /** Puts something that is no card in the command zone, for a player. */
    private function putInCommand(int $seat, string $name, string $type, string $text, array $more = []): GameObject
    {
        $object = new GameObject($this->nextId++, $seat, ['name' => $name, 'type' => $type, 'text' => $text, 'manaCost' => null, 'token' => true] + $more, GameObject::COMMAND);
        $this->objects[$object->id] = $object;
        $this->command[] = $object->id;

        return $object;
    }

    /** `emblem`: for as long as the game lasts, or what a spell or ability says for a while with `lasts`. */
    private function effectEmblem(EffectContext $fx): void
    {
        $from = $fx->source->definition();
        if (isset($fx->effect['lasts'])) {
            // `That player can't gain life this turn.`: whoever that is.
            foreach (isset($fx->effect['you']) ? [$fx->controller] : $this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
                if (($fx->effect['others'] ?? false) && $seat === $fx->controller) {
                    continue;
                }
                $this->putInCommand($seat, $from->name, 'Emblem', $fx->effect['text'], ['lasts' => $fx->effect['lasts'], 'since' => $this->turn] + (isset($fx->effect['once']) ? ['once' => true] : []) + ($fx->effect['lasts'] === 'controlled' ? ['with' => [$fx->source->id, $fx->sourceIncarnation ?? $fx->source->incarnation]] : []));
            }

            return;
        }
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            $this->putInCommand($seat, "{$from->name} emblem", 'Emblem'.($from->is('Planeswalker') && $from->subtypes !== [] ? " — {$from->subtypes[0]}" : ''), $fx->effect['text']);
            $this->log("{$this->players[$seat]->name} gets an emblem: {$fx->effect['text']}");
        }
    }

    /**
     * Takes away what was said for a while.
     *
     * @param string|null $ends `turn` as a turn ends, `next turn` as one begins.
     */
    private function endRules(?string $ends): void
    {
        foreach ($this->emblems() as $emblem) {
            $over = match ($emblem->card['lasts'] ?? null) {
                'turn' => $ends === 'turn',
                'next turn' => $ends === 'next turn' && $this->active === $emblem->controller,
                'end of next turn' => $ends === 'turn' && $this->active === $emblem->controller && $this->turn > $emblem->card['since'],
                'controlled', 'stays' => ! $this->isInForce($emblem),
                default => false,
            };
            if ($over) {
                $this->moveTo($emblem, GameObject::GONE);
            }
        }
    }

    /** `monarch`: whoever was it no longer is. */
    private function effectMonarch(EffectContext $fx): void
    {
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            if ($this->monarch() === $seat) {
                continue;
            }
            foreach ($this->emblems() as $emblem) {
                if ($emblem->printed()->is(self::MONARCH)) {
                    $this->moveTo($emblem, GameObject::GONE);
                }
            }
            $this->putInCommand($seat, 'The Monarch', self::MONARCH, self::MONARCH_TEXT);
            $this->log("{$this->players[$seat]->name} becomes the monarch.");
            $this->tell('did:crowned', $seat);
        }
    }
}
