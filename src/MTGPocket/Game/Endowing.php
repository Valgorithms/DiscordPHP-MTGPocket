<?php

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

declare(strict_types=1);

namespace MTGPocket\Game;

use MTGPocket\Game\Effects\EffectContext;

/**
 * Gives cards that are no permanents what others say they have: {@see EndowText}
 * reads it, and {@see GameObject::endow()} makes it part of what the card says.
 *
 * Looked at whenever state-based actions are checked. A spell keeps what its
 * card had as it was cast.
 *
 * @since 0.8.0
 */
trait Endowing
{
    /** @var int[]|null The cards that have been given something; null until looked for. */
    private ?array $endowed = null;

    /** Writes on every card what it is given now. */
    private function endowCards(): void
    {
        $before = $this->endowedCards();
        $rules = $this->endowRules();
        if ($rules === [] && $before === []) {
            return;
        }
        $now = [];
        // What cards are can be asked of a whole library, by who searches it.
        $deep = array_filter($rules, fn (array $rule) => str_starts_with($rule[0]['lines'][0] ?? '', TextParser::BECOMES)) !== [];
        foreach ($this->players as $seat => $player) {
            $first = null;
            foreach ([...$player->hand, ...$player->graveyard, ...$this->commandCards($seat), ...($deep ? $player->library : array_slice($player->library, -1)), ...array_filter($this->exile, fn (int $id) => $this->objects[$id]->owner === $seat)] as $id) {
                $object = $this->objects[$id];
                $lines = array_column($object->endowedNow, 'line');
                foreach ($rules as [$rule, $source]) {
                    if ($source->controller !== $seat && ! ($rule['all'] ?? false) || isset($rule['in']) && ! in_array($object->zone, $rule['in'], true)) {
                        continue;
                    }
                    // `Each nonland card in your hand without foretell`: the card itself, not with what it is given here.
                    if (isset($rule['lacks']) && Selector::cardTerm($object->copiable(), "says:{$rule['lacks']}")) {
                        continue;
                    }
                    if (! $this->objectFits($object, $rule['what'], null, $source) && $rule['what'] !== '{any}' || ($rule['first'] ?? false) && $this->castThisTurn($seat, $rule['what']) > 0) {
                        continue;
                    }
                    array_push($lines, ...$this->settledChanges($rule['lines'], $source, $seat));
                }
                if ($lines !== []) {
                    $now[$id] = $lines;
                }
            }
        }
        foreach ($before as $id) {
            // A spell has what it was cast with, a foretold card what it was foretold with.
            if (! isset($now[$id]) && $this->objects[$id]->zone !== GameObject::STACK && ! ($this->objects[$id]->zone === GameObject::EXILE && $this->objects[$id]->exiledBy === 'foretell')) {
                $this->objects[$id]->endow([]);
            }
        }
        foreach ($now as $id => $lines) {
            $this->objects[$id]->endow(str_replace(TextParser::ITS_VALUE, '{'.$this->objects[$id]->copiable()->cost->manaValue().'}', $lines));
        }
        $this->endowed = array_keys($now);
    }

    /** @return int[] */
    private function endowedCards(): array
    {
        return $this->endowed ??= array_keys(array_filter($this->objects, fn (GameObject $object) => $object->endowed() !== [] || $object->endowedNow !== []));
    }

    /** @return array<int, array{0: array, 1: GameObject}> The rules, and what says each of them. */
    private function endowRules(): array
    {
        $rules = [];
        foreach ($this->rulers() as $ruler) {
            foreach ($ruler->definition()->endows() ? $this->keywords($ruler) : [] as $keyword) {
                if (str_starts_with($keyword, TextParser::ENDOWS)) {
                    $rules[] = [json_decode(substr($keyword, strlen(TextParser::ENDOWS)), true), $ruler];
                }
            }
        }
        foreach ($this->emblems() as $emblem) {
            if (isset($emblem->card['endows'])) {
                $rules[] = [$emblem->card['endows'], $emblem];
            }
        }

        return $rules;
    }

    /** `The next spell you cast this turn …`: this is the one. */
    private function endowedNext(int $seat, GameObject $spell): void
    {
        foreach ($this->emblems($seat) as $emblem) {
            $rule = $emblem->card['endows'] ?? null;
            if ($rule !== null && ($rule['what'] === '{any}' || $this->objectFits($spell, $rule['what'], null, $emblem))) {
                $this->moveTo($emblem, GameObject::GONE);
            }
        }
    }

    /** `endow_next`: `The next spell you cast this turn has improvise.` */
    private function effectEndowNext(EffectContext $fx): void
    {
        $this->putInCommand($fx->controller, $fx->source->definition()->name, 'Emblem', '', ['lasts' => 'turn', 'since' => $this->turn, 'endows' => $fx->effect['rule']]);
    }

    /** `endow`: `Target instant or sorcery card in your graveyard gains flashback until end of turn.` */
    private function effectEndow(EffectContext $fx): void
    {
        if ($fx->effect['entering'] ?? false) {
            $spell = $this->objects[$fx->effect['thatObject'] ?? -1] ?? null;
            if ($spell?->zone === GameObject::STACK && $spell->incarnation === ($fx->effect['thatIncarnation'] ?? $spell->incarnation)) {
                $this->endowSpell($spell, $fx->effect);
            }

            return;
        }
        $cards = isset($fx->effect['cards'])
            ? array_filter(array_map(fn (int $id) => $this->objects[$id], $this->players[$fx->controller]->graveyard), fn (GameObject $card) => $this->objectFits($card, $fx->effect['cards'], null, $fx->source))
            : array_filter([$this->targetObject((string) $fx->target)]);
        foreach ($cards as $card) {
            foreach ($fx->effect['lines'] as $line) {
                $card->endowedNow[] = ['line' => $line, 'turn' => $this->turn];
            }
            $this->endowed = array_values(array_unique([...$this->endowedCards(), $card->id]));
            $this->log("{$card->name()} gains ".lcfirst(str_replace(' #COST', '', $fx->effect['lines'][0])).' until end of turn.');
        }
    }

    /**
     * `Whenever you cast an instant spell, that spell gains rebound.`: it has
     * it for as long as it is that spell, and so does the permanent it becomes.
     *
     * @param GameObject $spell
     * @param array      $effect
     *
     * @return void
     */
    private function endowSpell(GameObject $spell, array $effect): void
    {
        $spell->endow([...$spell->endowed(), ...$effect['lines']]);
        $this->endowed = array_values(array_unique([...$this->endowedCards(), $spell->id]));
        foreach ($this->stack as $index => $item) {
            if (self::isAbility($item) || $item['object'] !== $spell->id) {
                continue;
            }
            if (in_array('Sunburst', $effect['lines'], true)) {
                $this->stack[$index]['sunburst'] = ($item['sunburst'] ?? 0) + GameObject::manaSpent($spell->spent, 'spent_colors');
            }
            if ($spell->printed()->isPermanentCard()) {
                $this->stack[$index]['riders'] = [...($item['riders'] ?? []), ...array_map(fn (string $keyword) => (($effect['now'] ?? false) ? 'now ' : 'has ').$keyword, $effect['keywords'] ?? [])];
            }
        }
        $said = preg_grep('/^'.TextParser::BECOMES.'/', $effect['lines'], PREG_GREP_INVERT);
        if ($said !== []) {
            $this->log("{$spell->name()} gains ".lcfirst(rtrim(str_replace(' #COST', '', implode(', ', $said)), '.')).'.');
        }
    }

    /** What cards were given until end of turn ends. */
    private function endEndowing(): void
    {
        foreach ($this->endowedCards() as $id) {
            $this->objects[$id]->endowedNow = [];
        }
    }
}
