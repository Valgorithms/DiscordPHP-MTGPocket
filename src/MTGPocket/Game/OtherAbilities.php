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
 * What permanents do to the abilities of other objects: have them trigger an
 * additional time, and have them as their own. {@see AbilityText} reads that
 * as keywords; `abilities can't be activated` is asked by
 * {@see Game::canActivate()} and {@see ManaSources}.
 *
 * @since 0.8.0
 */
trait OtherAbilities
{
    /** The events that tell what a rule's `on` names. */
    private const array CAUSED_BY = [
        'entering' => ['enters', 'one:entered', 'permanent_enters_any', 'permanent_enters_yours', 'permanent_enters_opponent', 'subtype_enters', 'creature_enters_other', 'creatures_enter_other',
            'ally_enters_other', 'any_creature_enters', 'opponent_creature_enters', 'graft', 'evolve', 'landfall', 'opponent_landfall', 'ravenous'],
        'leaving' => ['leaves', 'one:left', 'permanent_leaves_yours', ...self::DYING, ...self::BURYING],
        'attacking' => ['attacks', 'attacks_alone', 'attached_attacks', 'attached_attacks_alone', 'one:attacked', 'did:attacked', 'opponent_attack', 'opponent_creature_attacks', 'any_creature_attacks',
            'creature_attacks', 'creature_attacks_other', 'creature_attacks_alone', 'you_attack', 'you_attack_kind', 'you_attack_strongest'],
        'gaining' => ['did:gained', 'gain_life', 'first_gain_life'],
        'drawing' => ['did:drew', 'you_draw', 'any_draw', 'opponent_draw', 'second_draw'],
        'revealing' => ['turned_face_up', 'one:shown', 'permanent_turned_face_up'],
        'hitting' => ['combat_damage', 'attached_combat_damage', 'creature_combat_damage', 'creature_combat_damage_other', 'creature_combat_damages_you', 'you_combat_damage_batch'],
        'targeted' => ['targeted', 'one:targeted', 'did:targeted', 'targeted_by_opponent', 'targeted_by_spell', 'targeted_by_you', 'targeted_by_aura_spell', 'heroic', 'heroic_any', 'yours_targeted', 'yours_targeted_by_opponent', 'yours_targeted_by_you'],
        'hurt' => ['dealt_damage', 'one:hurt', 'yours_dealt_damage'],
        'casting' => ['one:cast', 'any_cast', 'any_cast_kind', 'you_cast_kind', 'you_copy_kind', 'first_spell', 'second_spell', 'cast_targets_opponent_creature'],
    ];

    private const array DYING = ['dies', 'creature_dies_other', 'creature_dies_any', 'damaged_dies', 'haunted_dies', 'enchanted_dies', 'attached_dies', 'one:died'];

    /** What a creature that dies does as any permanent put into a graveyard does. */
    private const array BURYING = ['to_graveyard', 'one:buried', 'artifact_to_graveyard', 'artifact_to_graveyard_any', 'permanent_to_graveyard_yours', 'permanent_to_graveyard_any'];

    /** Events told of the source itself, whose context is not an object. */
    private const array OF_ITSELF = ['enters', 'ravenous', 'attacks', 'attacks_alone', 'dies', 'leaves', 'to_graveyard', 'turned_face_up', 'combat_damage', 'targeted', 'targeted_by_opponent', 'targeted_by_spell',
        'targeted_by_you', 'targeted_by_aura_spell', 'heroic', 'dealt_damage'];

    /** The permanent that is entering, for the events that do not say so. */
    private ?int $entering = null;

    /**
     * How many additional times an ability triggers.
     *
     * @param GameObject                    $source
     * @param string                        $event
     * @param int                           $controller
     * @param int                           $context         See {@see Game::trigger()}.
     * @param DepartureCharacteristics|null $characteristics What the event is about, as it left.
     *
     * @return int
     */
    private function timesMore(GameObject $source, string $event, int $controller, int $context, ?DepartureCharacteristics $characteristics): int
    {
        $times = 0;
        foreach ($this->permanents() as $permanent) {
            foreach (preg_grep('/^'.TextParser::TRIGGERS_AGAIN.'/', $this->keywords($permanent)) as $keyword) {
                $rule = json_decode(substr($keyword, strlen(TextParser::TRIGGERS_AGAIN)), true);
                $times += (int) ($this->triggersMore($rule, $permanent, $source, $event, $controller, $characteristics) && (! isset($rule['on']) || $this->isCausedBy($rule, $permanent, $source, $event, $context, $characteristics)));
            }
        }

        return $times;
    }

    /** `Creatures entering don't cause abilities to trigger.` */
    private function neverTriggers(GameObject $source, string $event, int $controller, int $context, ?DepartureCharacteristics $characteristics): bool
    {
        foreach ($this->permanents() as $permanent) {
            foreach (preg_grep('/^'.TextParser::NEVER_TRIGGERS.'/', $this->keywords($permanent)) as $keyword) {
                $rule = json_decode(substr($keyword, strlen(TextParser::NEVER_TRIGGERS)), true);
                if (($rule['opp'] ?? false) && $controller === $permanent->controller) {
                    continue;
                }
                foreach ($rule['on'] as $on) {
                    if ($this->isCausedBy(['on' => $on] + $rule, $permanent, $source, $event, $context, $characteristics)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** How many rules of a planeswalker's controller let its loyalty abilities be activated at `any` time, `twice` each turn or once `again`; see TextParser::LOYALTY. */
    private function loyaltyRules(GameObject $walker, string $how): int
    {
        $rules = 0;
        foreach ($this->rulers($walker->controller) as $ruler) {
            foreach (preg_grep('/^'.TextParser::LOYALTY."{$how} /", $this->keywords($ruler)) as $keyword) {
                $of = substr($keyword, strlen(TextParser::LOYALTY.$how) + 1);
                $rules += (int) ($of === 'own' ? $ruler === $walker : $this->selects($walker, Selector::parse(substr($of, 1, -1)), $ruler->controller, $ruler));
            }
        }

        return $rules;
    }

    /**
     * Whether a player may spend mana as though it were of any color on a spell or on the abilities of a permanent.
     *
     * @param int                 $seat
     * @param CardDefinition|null $spell
     * @param GameObject|null     $object
     *
     * @return bool
     */
    private function spendsAnyMana(int $seat, ?CardDefinition $spell, ?GameObject $object = null): bool
    {
        foreach ($this->permanents() as $permanent) {
            foreach (preg_grep('/^'.TextParser::ANY_MANA.($permanent->controller === $seat ? '' : 'everyone').'/', $permanent->definition()->keywords) as $keyword) {
                [$for, $what] = explode(' ', substr($keyword, strlen(TextParser::ANY_MANA)), 2) + [1 => ''];
                if (match ($for) {
                    'all', 'everyone' => true,
                    'own' => $object === $permanent,
                    'abilities' => $object !== null && $this->selects($object, Selector::parse(substr($what, 1, -1)), $seat, $permanent),
                    default => $spell !== null && $this->matchesFilter($spell, substr($what, 1, -1)),
                }) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether a rule for abilities that trigger an additional time is about those of a source. */
    private function triggersMore(array $rule, GameObject $permanent, GameObject $source, string $event, int $controller, ?DepartureCharacteristics $characteristics): bool
    {
        if ($rule['of'] ?? null) {
            if ($rule['of'] === 'self') {
                return $source->id === $permanent->id;
            }
            if ($rule['of'] === 'dungeon') {
                return $event === 'room' && $source->owner === $permanent->controller;
            }
            if ($rule['of'] === 'worn') {
                return $source->id === $permanent->id || $source->attachedTo === $permanent->id && in_array('Equipment', $source->definition()->subtypes, true);
            }
        }
        $onStack = $source->zone === GameObject::STACK;
        if ($controller !== $permanent->controller || ($onStack ? ! ($rule['spells'] ?? false) : $source->zone !== GameObject::BATTLEFIELD && ! in_array($event, self::CAUSED_BY['leaving'], true))
            || ($rule['borrowed'] ?? false) && $source->owner === $controller) {
            return false;
        }
        foreach ($rule['any'] ?? [$rule] as $one) {
            if ((! ($one['other'] ?? false) || $source->id !== $permanent->id)
                && $this->objectFits($source, $one['of'], $source->zone === GameObject::BATTLEFIELD || ! in_array($event, ['dies', 'to_graveyard', 'leaves'], true) ? null : $characteristics, $permanent)) {
                return true;
            }
        }

        return false;
    }

    /** Whether an event is what a rule says has the abilities trigger. */
    private function isCausedBy(array $rule, GameObject $permanent, GameObject $source, string $event, int $context, ?DepartureCharacteristics $characteristics): bool
    {
        $on = $rule['on'];
        $object = $this->objects[in_array($event, self::OF_ITSELF, true) ? $source->id : (in_array($event, self::CAUSED_BY['entering'], true) ? $this->entering ?? $context : $context)] ?? null;
        $entered = in_array($event, self::CAUSED_BY['entering'], true);

        return match ($on) {
            // `a player drawing a card`; `you gaining life`.
            'drawing', 'revealing' => in_array($event, self::CAUSED_BY[$on], true),
            'gaining' => in_array($event, self::CAUSED_BY[$on], true) && ($event !== 'did:gained' || ($this->told['seat'] ?? null) === $permanent->controller),
            // A creature that dies is put into a graveyard and leaves the battlefield too.
            'dying' => in_array($event, self::DYING, true)
                || in_array($event, self::CAUSED_BY['leaving'], true) && $object !== null && in_array($object->zone, [GameObject::GRAVEYARD, GameObject::GONE], true) && ($characteristics?->isCreature ?? $object->definition()->isCreature()),
            'moving' => ($entered || in_array($event, self::CAUSED_BY['leaving'], true)) && $object !== null && $this->objectFits($object, $rule['what'], $entered ? null : $characteristics, $permanent),
            'attacking' => in_array($event, self::CAUSED_BY[$on], true) && ($rule['what'] === '{creature}' || array_filter(array_keys($this->attackers), fn (int $id) => $this->objectFits($this->objects[$id], $rule['what'], null, $permanent)) !== []),
            'casting' => (in_array($event, self::CAUSED_BY[$on], true) || str_starts_with($event, 'cast_')) && ($spell = $this->objects[$this->castSpell ?? $context] ?? null) !== null
                && $spell->controller === $permanent->controller && $this->objectFits($spell, $rule['what'], null, $permanent),
            'hitting' => (in_array($event, self::CAUSED_BY[$on], true) || $event === 'one:hit' && is_int($this->told['to'] ?? null) && in_array('combat', $this->told['how'] ?? [], true))
                && ($object === null || $this->objectFits($object, $rule['what'], null, $permanent)),
            default => in_array($event, self::CAUSED_BY[$on], true) && $object !== null && $this->objectFits($object, $rule['what'], null, $permanent),
        };
    }

    /**
     * The activated abilities a permanent has from other objects; see {@see AbilityText::lentAbilities()}.
     *
     * @param GameObject $object
     * @param string[]   $keywords
     *
     * @return string[]
     */
    private function lentAbilities(GameObject $object, array $keywords): array
    {
        $lines = [];
        foreach (preg_grep('/^'.TextParser::LENT_ABILITIES.'/', $keywords) as $keyword) {
            $rule = json_decode(substr($keyword, strlen(TextParser::LENT_ABILITIES)), true);
            $cards = fn (array $ids): array => array_filter(array_map(fn (int $id) => $this->objects[$id], $ids), fn (GameObject $card) => $this->matchesFilter($card->printed(), substr($rule['of'], 1, -1)));
            $from = match ($rule['from']) {
                'top' => $cards(array_slice($this->players[$object->controller]->library, -1)),
                'yours' => $cards($this->players[$object->controller]->graveyard),
                'graves' => $cards(array_merge(...array_map(fn (GamePlayer $player) => $player->graveyard, array_values($this->players)))),
                default => array_filter($this->permanents(), fn (GameObject $one) => $one->id !== $object->id && $this->selects($one, Selector::parse(substr($rule['of'], 1, -1)), $object->controller, $object)
                    && (! ($rule['unnamed'] ?? false) || $one->name() !== $object->name())),
            };
            foreach ($from as $one) {
                array_push($lines, ...array_filter(TextParser::activatedLines($one->zone === GameObject::BATTLEFIELD ? $one->definition() : $one->printed()), fn (string $line) => match (true) {
                    ($rule['sort'] ?? '') === 'loyalty' => str_starts_with($line, '['),
                    ($rule['but'] ?? '') === 'loyalty' => ! str_starts_with($line, '['),
                    ($rule['but'] ?? '') === 'mana' => ! preg_match('/^[^"]*: Add /', $line),
                    default => true,
                }));
            }
        }

        // What it says itself it does not get a second time from one that has it from here.
        return array_values(array_diff(array_unique($lines), TextParser::activatedLines($object->printed())));
    }
}
