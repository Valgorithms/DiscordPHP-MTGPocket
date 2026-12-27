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
 * Cards someone may play from exile or a graveyard, because of a rule that
 * {@see PlayText} read (rule 611.2b).
 *
 * Each card carries its rules in {@see GameObject::$mayPlay} until it moves,
 * and {@see Permissions::permission()} says which of them holds now. A card
 * that may be cast while the spell or ability resolves waits as cascade does:
 * the ability `offered` stays on the stack until its controller has cast it
 * or passed.
 *
 * @since 0.14.0
 */
trait Permissions
{
    /** The ways to cast a card that {@see Game::plays()} offers for a rule, as `castOptions()['exiled']`. */
    private const array PERMITTED = ['mp' => 'permitted', 'ma' => 'any mana', 'ms' => 'any snow mana', 'ml' => 'any colorless mana', 'mf' => 'free'];

    /** `may_play`: a rule for what was exiled, or for the card in a graveyard that is the target. */
    private function effectMayPlay(EffectContext $fx): void
    {
        if ($fx->effect['exiled'] ?? false) {
            // `When you do, copy it.`: exiled by the ability before.
            $cards = array_values(array_unique($this->exiledNow === [] && ($fx->effect['copy'] ?? false) ? $this->exiledBefore : $this->exiledNow));
        } elseif ($fx->effect['itself'] ?? false) {
            // Where the ability left it: exiled to pay for it, or in the graveyard.
            $cards = in_array($fx->source->zone, [GameObject::EXILE, GameObject::GRAVEYARD], true) ? [$fx->source->id] : [];
        } elseif (isset($fx->effect['of'])) {
            $cards = array_map(fn (GameObject $card) => $card->id, $this->exiledCards($fx->effect['of'], $fx->source, $fx->controller, $fx->sourceIncarnation));
            // Kaya the Inexorable: `from your hand, from your graveyard, or from among cards you own in exile`
            $cards = [...isset($fx->effect['hand']) ? $this->players[$fx->controller]->hand : [], ...isset($fx->effect['grave']) ? $this->players[$fx->controller]->graveyard : [], ...$cards];
        } elseif ($fx->effect['chosen'] ?? false) {
            $cards = array_map(fn (GameObject $card) => $card->id, array_slice($this->done('chosen', '{any}', $fx->controller), -1));
        } elseif ($fx->effect['discarded'] ?? false) {
            $cards = array_map(fn (GameObject $card) => $card->id, array_slice($this->done('discarded', '{any}', $fx->controller), -1));
        } elseif ($fx->effect['milled'] ?? false) {
            $cards = $this->lastMilled;
        } elseif ($fx->effect['drawn'] ?? false) {
            $cards = $this->lastDrawn;
        } elseif ($fx->effect['shown'] ?? false) {
            // On the stack of a game that was saved before HandText read these.
            $cards = $this->players[$this->opponent($fx->controller)]->hand;
        } elseif ($fx->effect['linked'] ?? false) {
            $cards = array_values(array_filter($this->exile, fn (int $id) => $this->isLinked($this->objects[$id], $fx->source, $fx->sourceIncarnation)));
            $cards = ($fx->effect['before'] ?? false) ? array_values(array_diff($cards, $this->exiledNow)) : $cards;
        } elseif ($fx->effect['outside'] ?? false) {
            $cards = $this->players[$fx->controller]->outside;
        } elseif (isset($fx->effect['graves'])) {
            $cards = array_merge(...array_map(fn (GamePlayer $player) => $player->graveyard, $this->players));
        } elseif (isset($fx->effect['grave']) || isset($fx->effect['hand']) || isset($fx->effect['theirs'])) {
            $player = $this->players[isset($fx->effect['theirs']) ? $this->opponent($fx->controller) : $fx->controller];
            $cards = [...isset($fx->effect['hand']) ? $player->hand : [], ...isset($fx->effect['hand']) && ! isset($fx->effect['grave']) ? [] : $player->graveyard];
        } else {
            // Quintorius, Loremaster: a card in exile can be the target as well.
            $cards = in_array($fx->affected?->zone, [GameObject::GRAVEYARD, GameObject::EXILE], true) ? [$fx->affected->id] : [];
        }
        // `copy the other`: when both have that name, it is either of them.
        if (isset($fx->effect['besides'])) {
            $rest = array_values(array_filter($cards, fn (int $id) => ! $this->selects($this->objects[$id], Selector::group($fx->effect['besides']), $fx->controller, $fx->source)));
            $cards = $rest === [] && count($cards) > 1 ? $cards : $rest;
        }
        // `cards you own exiled this way`
        $cards = ($fx->effect['owned'] ?? false) ? array_values(array_filter($cards, fn (int $id) => $this->objects[$id]->owner === $fx->controller)) : $cards;
        // `Choose an exiled card an opponent owns with a void counter on it.`
        if (($fx->effect['choose'] ?? false) && isset($fx->effect['filter'])) {
            $cards = array_values(array_filter($cards, fn (int $id) => $this->fitsSearch($this->objects[$id], $this->countedSlot(['filter' => $fx->effect['filter']], $fx, $fx->x))));
        }
        if (($fx->effect['choose'] ?? false) && count($cards) > 1) {
            if ($fx->affected === null) {
                $this->askForOne($fx->controller, $fx->source, 'exile', $cards, false, $fx->effect);

                return;
            }
            $cards = array_intersect($cards, [$fx->affected->id]);
        }
        $this->permit($cards, $fx->effect, $fx);
    }

    /**
     * Lets someone play cards.
     *
     * @param int[]         $ids
     * @param array         $rule See {@see PlayText}.
     * @param EffectContext $fx
     * @param int|null      $x    What X is in the rule, when it is not that of the spell.
     *
     * @return void
     */
    private function permit(array $ids, array $rule, EffectContext $fx, ?int $x = null): void
    {
        if (isset($rule['also'])) {
            // `You may cast Equipment spells this way without paying their mana costs.`: that way comes first.
            $this->permit($ids, $rule['also'] + ['lasts' => $rule['lasts']], $fx, $x);
        }
        $times = $rule['copies'] ?? 1;
        $times = is_string($times) ? max(0, min(self::MOST_X, $this->quantity($times, $fx->source, $fx->controller, $fx->sourceIncarnation, $fx->target))) : $times;
        $ids = ($rule['copy'] ?? false) ? $this->copiedCards(array_merge([], ...array_fill(0, $times, $ids)), $fx->controller) : $ids;
        $slot = $this->countedSlot(['filter' => $rule['filter'] ?? 'any'], $fx, $x ?? $fx->x);
        $cards = array_values(array_filter(array_map(fn (int $id) => $this->objects[$id], $ids), fn (GameObject $card) => (in_array($card->zone, [GameObject::EXILE, GameObject::GRAVEYARD, GameObject::OUTSIDE], true) || $rule['lasts'] === 'now')
            && $card->printed()->cost->manaValue() <= ($rule['total'] ?? PHP_INT_MAX) && $this->fitsSearch($card, $slot) && ! (($rule['cast'] ?? false) && $card->printed()->isLand())));
        $lasts = $rule['lasts'];
        $source = $fx->source->id;
        if ($lasts === 'another') {
            // `… until you exile another card with CARDNAME.`: now it has.
            foreach ($this->exile as $id) {
                $this->objects[$id]->mayPlay = array_values(array_filter($this->objects[$id]->mayPlay, fn (array $one) => $one['lasts'] !== 'another' || $one['source'] !== $source));
            }
        }
        $group = isset($rule['most']) && $rule['most'] < count($cards) || isset($rule['total']) && $cards !== []
            ? ['group' => $this->nextChoiceId++, 'most' => $rule['most'] ?? count($cards)] + array_intersect_key($rule, ['total' => true]) : [];
        $whose = fn (GameObject $card): int => match ($rule['owner'] ?? false) {
            false => $fx->controller,
            'opp' => $this->opponent($card->owner),
            default => $card->owner,
        };
        foreach ($cards as $card) {
            $by = $whose($card);
            $card->mayPlay[] = ['by' => $by, 'lasts' => $lasts, 'source' => $source, 'incarnation' => $fx->sourceIncarnation ?? $fx->source->incarnation] + $this->playUntil($lasts, in_array($lasts, ['end step', 'before your turn'], true) ? $fx->controller : $by)
                + array_intersect_key($rule, ['cast' => true, 'free' => true, 'any' => true, 'more' => true, 'after' => true, 'if' => true, 'lifeValue' => true, 'energyValue' => true, 'items' => true, 'turned' => true, 'as' => true, 'mana' => true, 'follows' => true, 'tapped' => true, 'hasty' => true]) + $group;
            $dearer = $by === $fx->controller ? 0 : $rule['moreForOthers'] ?? 0;
            if ($dearer > 0) {
                $last = array_key_last($card->mayPlay);
                $card->mayPlay[$last]['more'] = $dearer + ($card->mayPlay[$last]['more'] ?? 0);
            }
        }
        if ($lasts === 'now') {
            $this->offer($cards, $rule, $fx, $ids);

            return;
        }
        if ($cards !== []) {
            $names = implode(', ', array_map(self::openName(...), $cards));
            $this->log("{$this->players[$whose($cards[0])]->name} may ".(($rule['cast'] ?? false) ? 'cast ' : 'play ').($group === [] ? '' : "{$rule['most']} of ").$names.(($rule['free'] ?? false) ? ' for free' : '').([
                'turn' => ' this turn', 'next turn' => ' until the end of their next turn', 'end step' => ' until their next end step', 'before your turn' => ' until their next turn', 'your turn' => ' during their next turn',
                'controls' => " while they control {$fx->source->name()}", 'stays' => " while {$fx->source->name()} stays", 'another' => " until {$fx->source->name()} exiles another card",
            ][$lasts] ?? '').'.');
        }
    }

    /** What everyone may call a card: not by its name when it is face down, or perhaps only looked at. */
    private static function openName(GameObject $card): string
    {
        return $card->exiledBy === 'face down' ? 'a face-down card' : (in_array($card->zone, [GameObject::LIBRARY, GameObject::HAND, GameObject::OUTSIDE], true) ? 'a card' : $card->name());
    }

    /** The turns in which a rule holds, as far as they are known now. */
    private function playUntil(string $lasts, int $by): array
    {
        $next = $this->turn + 1;
        for ($seat = $this->active; ($seat = $this->opponent($seat)) !== $by && $next < $this->turn + 8;) {
            $next++;
        }

        return match ($lasts) {
            'turn' => ['until' => $this->turn],
            'next turn' => ['until' => $next],
            'before your turn' => ['until' => $next - 1],
            'your turn' => ['from' => $next, 'until' => $next],
            'end step' => ['until' => $this->active === $by && ! in_array($this->step, [Step::End, Step::Cleanup], true) ? $this->turn : $next],
            default => [],
        };
    }

    /**
     * Cards that can be cast only now: the ability waits on the stack while its controller casts them.
     *
     * @param GameObject[]  $cards
     * @param array         $rule
     * @param EffectContext $fx
     * @param int[]         $all   Also those that can't be cast.
     *
     * @return void
     */
    private function offer(array $cards, array $rule, EffectContext $fx, array $all): void
    {
        $else = $rule['else'] ?? null;
        // What can't be cast doesn't wait.
        foreach ($else === null ? [] : array_diff($all, array_map(fn (GameObject $card) => $card->id, $cards)) as $id) {
            $this->notPlayed($this->objects[$id], $else);
        }
        if ($cards === []) {
            $this->afterPaying($rule['undone'] ?? [], $fx->target);

            return;
        }
        // Nor how many cards in a hand could be cast.
        $names = isset($rule['hand']) ? 'a card from their hand' : implode(', ', array_map(self::openName(...), $cards));
        // Allure of the Unknown: it waits for whoever may cast, as long as nothing else of yours depends on it.
        $by = ($rule['owner'] ?? false) === 'opp' && ! isset($rule['done']) && ! isset($rule['undone']) ? $this->opponent($cards[0]->owner) : $fx->controller;
        $this->log("{$this->players[$by]->name} may cast {$names}".(($rule['free'] ?? false) ? ' without paying its mana cost.' : '.'));
        $this->pendingTriggers[] = [
            'source' => $fx->source->id, 'incarnation' => $fx->source->incarnation, 'controller' => $by,
            'effects' => [['type' => 'offered', 'cards' => array_map(fn (GameObject $card) => [$card->id, $card->incarnation], $cards)] + ($else === null ? [] : ['else' => $else]) + array_intersect_key($rule, ['done' => true, 'undone' => true, 'must' => true])], 'kinds' => [],
            'label' => "{$fx->source->name()}'s offer", 'text' => "Cast {$names} now, or pass.",
        ];
    }

    /** The card a player has to cast before they may pass: `The player casts it without paying its mana cost if able.` */
    public function hasToCast(int $seat): ?int
    {
        $item = $this->stack[array_key_last($this->stack) ?? -1] ?? null;
        if (! ($item['effects'][0]['must'] ?? false) || $item['effects'][0]['type'] !== 'offered' || $item['controller'] !== $seat) {
            return null;
        }
        $plays = array_column($this->plays($seat), 'id');

        return array_values(array_intersect(array_column($item['effects'][0]['cards'], 0), $plays))[0] ?? null;
    }

    /** `offered`: whoever could cast the cards has not. */
    private function effectOffered(EffectContext $fx): void
    {
        foreach ($fx->effect['cards'] as [$id, $incarnation]) {
            $card = $this->objects[$id];
            if ($card->incarnation !== $incarnation || $card->zone === GameObject::STACK) {
                continue;
            }
            $card->mayPlay = array_values(array_filter($card->mayPlay, fn (array $one) => $one['lasts'] !== 'now'));
            if (isset($fx->effect['else'])) {
                $this->notPlayed($card, $fx->effect['else']);
            }
        }
        // `If you don't, scry 1.`
        $this->afterPaying($fx->effect[($fx->effect['used'] ?? false) ? 'done' : 'undone'] ?? [], $fx->target);
    }

    /** Where a card goes that was not played: `If you don't, put it into your hand.` */
    private function notPlayed(GameObject $card, string $else): void
    {
        if (! in_array($else, ['bottom', 'shuffle', 'gone'], true)) {
            $this->log(ucfirst(self::openName($card)).' goes '.['hand' => "to {$this->players[$card->owner]->name}'s hand", 'graveyard' => 'to the graveyard', 'exile' => 'into exile', 'top' => 'on top of the library'][$else].'.');
        }
        match ($else) {
            'hand' => $this->moveTo($card, GameObject::HAND),
            // A copy of a card is nothing anywhere else.
            'graveyard', 'gone' => $this->moveTo($card, GameObject::GRAVEYARD),
            'exile' => $this->moveTo($card, GameObject::EXILE),
            default => $this->backToLibrary($card->id, $else === 'top'),
        };
        if ($else === 'shuffle') {
            $this->shuffle($card->owner);
        }
    }

    /**
     * The rule that lets a player play a card now, or null.
     *
     * @param int         $seat
     * @param int         $id
     * @param string|null $how  One of {@see self::PERMITTED}, or null for any.
     *
     * @return array|null
     */
    private function permission(int $seat, int $id, ?string $how = null): ?array
    {
        $card = $this->objects[$id] ?? null;
        if ($card === null) {
            return null;
        }
        $land = $card->printed()->isLand();
        // `Once each turn, you may pay {0} rather than pay the mana cost for a spell you cast from exile.`: one that may be cast from there anyway.
        foreach (! $land && $card->zone === GameObject::EXILE && in_array($how, [null, 'free'], true) ? $this->standingRules($seat) : [] as [$rule, $holder]) {
            if ($rule['from'] === 'allowed' && $holder->playedWith !== $this->turn && $this->fitsSearch($card, $rule + ['filter' => 'any']) && ($other = $this->allowed($seat, $card, null)) !== null) {
                return ['holder' => $holder->id, 'once' => true, 'free' => true] + $other;
            }
        }

        return $this->allowed($seat, $card, $how);
    }

    /** How much more a spell costs because of the rule that lets it be cast: so much, or that `moreEach` of a count. */
    private function dearerThisWay(int $seat, int $id, string $how): int
    {
        $rule = $this->permission($seat, $id, $how);

        return ($rule['more'] ?? 0) * (isset($rule['moreEach']) ? $this->quantity($rule['moreEach'], $this->objects[$id], $seat) : 1);
    }

    /** The rule that lets a player play a card now, whatever else it could cost; see {@see permission()}. */
    private function allowed(int $seat, GameObject $card, ?string $how): ?array
    {
        $land = $card->printed()->isLand();
        foreach ($card->mayPlay as $rule) {
            // Whoever controls the prepared creature now may cast its spell.
            $by = $rule['lasts'] === self::WHILE_PREPARED ? $this->objects[$rule['source']]->controller : $rule['by'];
            if ($by === $seat && ($how === null || self::permitted($rule) === $how) && ! (($rule['cast'] ?? false) && $land)
                && $this->turn >= ($rule['from'] ?? 0) && $this->turn <= ($rule['until'] ?? PHP_INT_MAX) && $this->permissionHolds($card, $rule)) {
                return $rule;
            }
        }
        // What the card says of itself, and what permanents say.
        $own = $card->owner === $seat && in_array($card->zone, [GameObject::EXILE, GameObject::GRAVEYARD], true) ? self::playRules($card->printed()->keywords) : [];
        foreach ([...array_map(fn (array $rule) => [$rule, $card], array_filter($own, fn (array $rule) => $rule['self'] ?? false)), ...$this->standingRules($seat)] as [$rule, $holder]) {
            if (($how === null || self::permitted($rule) === $how) && ! (($rule['cast'] ?? false) && $land) && $this->standsFor($rule, $holder, $card, $seat)) {
                return ['holder' => $holder->id, 'by' => $seat, 'lasts' => 'standing'] + $rule;
            }
        }

        return null;
    }

    /**
     * The rules among some keywords; see {@see PlayText::standingPlay()}.
     *
     * @param string[] $keywords
     *
     * @return array[]
     */
    private static function playRules(array $keywords): array
    {
        return array_values(array_map(fn (string $keyword) => (array) json_decode(substr($keyword, strlen(TextParser::MAY_PLAY)), true), array_filter($keywords, fn (string $keyword) => str_starts_with($keyword, TextParser::MAY_PLAY.'{'))));
    }

    /**
     * What a player's permanents let them play.
     *
     * @param int $seat
     *
     * @return array<int, array{0: array, 1: GameObject}>
     */
    private function standingRules(int $seat): array
    {
        return $this->asItIs(function () use ($seat): array {
            $rules = [];
            foreach ($this->rulers() as $permanent) {
                foreach (self::playRules($this->keywords($permanent)) as $rule) {
                    if (! ($rule['self'] ?? false) && ($permanent->controller === $seat || ($rule['each'] ?? false))) {
                        $rules[] = [$rule, $permanent];
                    }
                }
            }

            return $rules;
        });
    }

    /** Whether a rule that is for one card each turn, or for one of a sort, has let someone play it. */
    private function wasUsed(array $rule, GameObject $holder, int $seat): bool
    {
        return match (true) {
            ! ($rule['once'] ?? false) => false,
            is_string($rule['once']) => in_array([self::usedFor($rule['once'], $holder), $seat, $holder->id, ''], $this->happened, true),
            default => $holder->playedWith === $this->turn,
        };
    }

    /** The fact that a permanent let its controller play a card of a sort this turn: that permanent, not what it is once it has come back. */
    private static function usedFor(string $sort, GameObject $holder): string
    {
        return "used {$holder->incarnation} {$sort}";
    }

    /** Whether such a rule is about a card, where it is now. */
    private function standsFor(array $rule, GameObject $holder, GameObject $card, int $seat): bool
    {
        $there = array_filter(explode(' ', $rule['from']), fn (string $from) => match ($from) {
            'hand' => $card->zone === GameObject::HAND && $card->owner === $seat,
            'top' => $card->zone === GameObject::LIBRARY && end($this->players[$seat]->library) === $card->id,
            // `cast spells from that player's hand`, `play the top card of their library`
            'theirs' => $card->zone === GameObject::HAND && $card->owner !== $seat,
            'their_top' => $card->zone === GameObject::LIBRARY && $card->owner !== $seat && end($this->players[$card->owner]->library) === $card->id,
            'graveyard' => $card->zone === GameObject::GRAVEYARD && $card->owner === $seat,
            'graveyards' => $card->zone === GameObject::GRAVEYARD,
            'exile' => $card->zone === GameObject::EXILE,
            // `cards you own in exile with croak counters on them`; exiled by an ability of this player's.
            'kept' => $card->zone === GameObject::EXILE && $card->counter($rule['counter']) > 0 && (! isset($rule['owned']) || ($card->owner === $seat) === $rule['owned'])
                && (! ($rule['mine'] ?? false) || ($card->exiledWith['by'] ?? null) === $seat),
            'outside' => $card->zone === GameObject::OUTSIDE && $card->owner === $seat,
            'linked' => $this->isLinked($card, $holder) && (! ($rule['owned'] ?? false) || $card->owner === $seat) && (! ($rule['new'] ?? false) || $card->exiledWith['turn'] === $this->turn),
            default => false,
        }) !== [];
        if (! $there || ($rule['yours'] ?? false) && $this->active !== $seat || $this->wasUsed($rule, $holder, $seat) || isset($rule['if']) && ! $this->conditionMet($rule['if'], $holder, $seat)) {
            return false;
        }
        if ($card->printed()->isLand() && ($rule['filter'] ?? null) !== 'land') {
            return ! isset($rule['lands']) || $this->fitsSearch($card, ['filter' => $rule['lands']]);
        }

        return $this->fitsSearch($card, ['filter' => $this->countedOut($rule['filter'] ?? 'any', $holder, $seat)] + $rule);
    }

    /** Whether a card in exile was exiled with a permanent, as it is there now (rule 607). */
    private function isLinked(GameObject $card, GameObject $with, ?int $incarnation = null): bool
    {
        return $card->zone === GameObject::EXILE && $card->exiledWith !== null && $card->exiledWith['id'] === $with->id && $card->exiledWith['incarnation'] === ($incarnation ?? $with->incarnation);
    }

    private function permissionHolds(GameObject $card, array $rule): bool
    {
        $source = $this->objects[$rule['source']] ?? null;
        if (isset($rule['if']) && ! $this->conditionMet($rule['if'], $source ?? $card, $rule['by'])) {
            return false;
        }
        $there = $source !== null && $source->zone === GameObject::BATTLEFIELD && $source->incarnation === $rule['incarnation'];

        return match ($rule['lasts']) {
            'now' => array_filter($this->stack, fn (array $item) => ($item['effects'][0]['type'] ?? null) === 'offered' && in_array([$card->id, $card->incarnation], $item['effects'][0]['cards'], true)) !== [],
            'end step' => $this->turn < $rule['until'] || ! in_array($this->step, [Step::End, Step::Cleanup], true),
            'controls' => $there && $source->controller === $rule['by'],
            'stays' => $there,
            self::WHILE_PREPARED => $there && $source->prepared,
            default => true,
        };
    }

    /** Whether a spell is cast for the cost of such a keyword, `blitz` or `bestow`; `$options` as {@see castOptions()} has them. */
    private static function isCastFor(string $keyword, array $options): bool
    {
        return $keyword === 'bestow' ? $options['bestowed'] : $options['alt'] === $keyword;
    }

    /** How a card is cast with a rule: see {@see self::PERMITTED}. */
    private static function permitted(array $rule): string
    {
        return match (true) {
            $rule['free'] ?? false => 'free',
            isset($rule['mana']) => "for {$rule['mana']}",
            is_string($rule['any'] ?? null) => "any {$rule['any']} mana",
            $rule['any'] ?? false => 'any mana',
            default => 'permitted',
        };
    }

    /** Whether a way to cast a card, as `castOptions()['exiled']`, is because of a rule. */
    private static function isPermitted(string $how): bool
    {
        return in_array($how, self::PERMITTED, true) || str_starts_with($how, 'for {');
    }

    /** The part of a `how` for such a way. */
    private static function permittedCode(string $how): string
    {
        return str_starts_with($how, 'for ') ? 'mc'.substr($how, 4) : (string) array_search($how, self::PERMITTED, true);
    }

    /**
     * What casting a card with a rule asks for besides mana.
     *
     * @param int        $seat
     * @param GameObject $card
     * @param string     $how
     *
     * @return array[]
     */
    private function permittedItems(int $seat, GameObject $card, string $how): array
    {
        $rule = $this->permission($seat, $card->id, $how) ?? [];
        // `Pay life equal to its mana value rather than pay its mana cost.`
        $life = ($rule['lifeValue'] ?? false) ? $card->printed()->cost->manaValue() : 0;

        $energy = ($rule['energyValue'] ?? false) ? $card->printed()->cost->manaValue() : 0;

        return [...($rule['items'] ?? []), ...($energy > 0 ? [['do' => 'energy', 'text' => "pay {$energy} {E}", 'n' => $energy]] : []), ...($life > 0 ? [['do' => 'life', 'text' => "pay {$life} life", 'n' => $life]] : [])];
    }

    /**
     * The cards a player may play with a rule, and how.
     *
     * @param int $seat
     *
     * @return array<int, string> The part of a `how` for each card.
     */
    private function permittedCards(int $seat): array
    {
        $found = [];
        $standing = ($rules = $this->standingRules($seat)) !== [];
        $hand = preg_grep('/^hand/', array_column(array_column($rules, 0), 'from')) !== [] ? $this->players[$seat]->hand : [];
        $from = array_column(array_column($rules, 0), 'from');
        $other = $this->players[$this->opponent($seat)];
        $theirs = [...in_array('theirs', $from, true) ? $other->hand : [], ...in_array('their_top', $from, true) ? array_slice($other->library, -1) : []];
        // What may be cast while something resolves can be in a library or a hand, too.
        $offered = array_merge(...array_map(fn (array $item) => ($item['effects'][0]['type'] ?? null) === 'offered' ? array_column($item['effects'][0]['cards'], 0) : [], $this->stack));
        foreach ([$offered, $hand, $theirs, $this->exile, ...array_map(fn (GamePlayer $player) => $player->graveyard, $this->players), $this->players[$seat]->outside, $standing ? array_slice($this->players[$seat]->library, -1) : []] as $ids) {
            foreach ($ids as $id) {
                $card = $this->objects[$id];
                if (($standing || $card->mayPlay !== [] || self::playRules($card->printed()->keywords) !== []) && ($rule = $this->permission($seat, $id)) !== null) {
                    $found[$id] = self::permittedCode(self::permitted($rule));
                }
            }
        }

        return $found;
    }

    /**
     * A player plays a card with a rule: of `one of those cards`, the others can't be played any more.
     *
     * @param int         $seat
     * @param int         $id
     * @param string|null $how
     *
     * @return array|null The rule.
     */
    private function usePermission(int $seat, int $id, ?string $how = null): ?array
    {
        $rule = $this->permission($seat, $id, $how);
        if (is_string($rule['once'] ?? false)) {
            $this->happened[] = [self::usedFor($rule['once'], $this->objects[$rule['holder']]), $seat, $rule['holder'], ''];
        } elseif ($rule['once'] ?? false) {
            $this->objects[$rule['holder']]->playedWith = $this->turn;
        }
        if (($rule['lasts'] ?? null) === self::WHILE_PREPARED) {
            $this->objects[$rule['source']]->prepared = false;
        }
        if (isset($rule['follows'])) {
            // `When you play a card this way, …`
            $this->pendingTriggers[] = [
                'source' => $rule['source'], 'incarnation' => $rule['incarnation'], 'controller' => $seat, 'effects' => $rule['follows']['effects'], 'kinds' => [],
                'label' => "{$this->objects[$rule['source']]->name()}'s ability", 'text' => $rule['follows']['text'],
            ];
        }
        foreach (($rule['lasts'] ?? null) === 'now' ? $this->stack : [] as $index => $item) {
            if (($item['effects'][0]['type'] ?? null) === 'offered' && in_array($id, array_column($item['effects'][0]['cards'], 0), true)) {
                $this->stack[$index]['effects'][0]['used'] = true;
            }
        }
        if (! isset($rule['group'])) {
            return $rule;
        }
        foreach ($this->objects as $other) {
            foreach ($other->id === $id ? [] : $other->mayPlay as $index => $one) {
                if (($one['group'] ?? null) === $rule['group']) {
                    $other->mayPlay[$index]['most']--;
                    // `with total mana value 6 or less`
                    if (isset($one['total'])) {
                        $other->mayPlay[$index]['total'] -= $this->objects[$id]->printed()->cost->manaValue();
                    }
                    if ($other->mayPlay[$index]['most'] === 0 || $other->printed()->cost->manaValue() > ($other->mayPlay[$index]['total'] ?? PHP_INT_MAX)) {
                        array_splice($other->mayPlay, $index, 1);
                    }
                }
            }
        }

        return $rule;
    }

    /** A cost when mana of any type can be spent on it: every symbol but numbers and X is one mana of any. */
    private static function anyMana(string $cost): string
    {
        return (string) preg_replace('/\{(?!\d+\}|X\})[^}]+\}/', '{1}', $cost);
    }

    /** A cost when only mana of one kind can be spent as though it were of any color: each colored symbol is paid as it says or with `{S}` (from snow sources) or `{C}`. */
    private static function anyManaOf(string $kind, string $cost): string
    {
        return (string) preg_replace('/\{(?!\d+\}|[XCS]\})([^}]+)\}/', "{\$1/{$kind}}", $cost);
    }

    /**
     * Checks the rules of a saved card.
     *
     * @param GameObject $object
     *
     * @throws GameException
     */
    private function assertSavedPermissions(GameObject $object): void
    {
        foreach ($object->mayPlay as $rule) {
            if (! is_array($rule) || ! isset($this->players[$rule['by'] ?? -1]) || ! is_string($rule['lasts'] ?? null) || ! is_int($rule['source'] ?? null) || ! is_int($rule['incarnation'] ?? null)
                || ! is_int($rule['until'] ?? 0) || ! is_int($rule['from'] ?? 0) || ! is_int($rule['more'] ?? 0) || isset($rule['follows']) && ! (is_array($rule['follows']['effects'] ?? null) && is_string($rule['follows']['text'] ?? null)) || isset($rule['group']) && ! is_int($rule['most'] ?? null) || ! is_int($rule['total'] ?? 0)) {
                throw new GameException('Invalid saved permission to play a card.');
            }
        }
    }

    /**
     * Effects saved before {@see PlayText} read them: `impulse` is `top` with `play` now.
     *
     * @param array $saved
     *
     * @return array
     */
    private static function newerPlays(array $saved): array
    {
        if (($saved['type'] ?? null) === 'impulse' && isset($saved['amount'], $saved['until'])) {
            $lasts = ['this' => 'turn', 'next' => 'next turn', 'during_next' => 'your turn', 'end_step' => 'end step'][$saved['until']] ?? 'turn';

            return ['type' => 'top', 'how' => 'exile', 'count' => $saved['amount'], 'acts' => [['play' => ['lasts' => $lasts], 'all' => 'left']]] + array_diff_key($saved, ['amount' => true, 'until' => true]);
        }

        return array_map(fn (mixed $part) => is_array($part) ? self::newerPlays($part) : $part, $saved);
    }
}
