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

namespace MTGPocket\Server;

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\OptionalChoices;
use MTGPocket\Game\Protocol\GameView;

/**
 * What a player is asked right now, in one shape for every decision of the
 * engine, so that a screen can show any of them without knowing the rules.
 *
 * It asks the same questions as the Discord panel
 * ({@see MatchMessageBuilder::actions()}), and {@see PlayerMoves} reads the
 * answers. Fields:
 *  - `id`       Names this very question. An answer that carries another id is out of date.
 *  - `decision` The engine's decision, or null when nothing is asked.
 *  - `kind`     `wait`, `mulligan`, `priority`, `attack`, `block`, `damage`, or `choose` for all others.
 *  - `text`     What is asked, in words.
 *  - `options`  What can be picked: `value`, `label`, and maybe `detail`, `card`, `objectId`, `disabled`.
 *  - `min`, `max` How many of them are picked; 0 and 0 when only buttons answer.
 *  - `ordered`  Whether the order of the picks counts.
 *  - `buttons`  Answers of one click: `value`, `label`, `disabled`. Sent as the only value.
 *  - `freeText` A label when any other text can be typed, too.
 *  - `cancel`   Whether what was begun can be called off.
 */
final class PromptView
{
    /** The value of a button that picks nothing. */
    public const string NONE = '#none';

    /** The values of the two buttons before a game. */
    public const string KEEP = '#keep';
    public const string MULLIGAN = '#mulligan';

    /** Leaves the targets of a spell or ability as they are. */
    public const string KEEP_TARGETS = '#targets';

    private const array NOTHING = ['decision' => null, 'kind' => 'wait', 'text' => '', 'options' => [], 'min' => 0, 'max' => 0, 'ordered' => false, 'buttons' => [], 'freeText' => null, 'cancel' => false];

    /**
     * @param Game       $game
     * @param int        $seat  The seat that decides.
     * @param array|null $begun What {@see PlayerMoves} keeps of a spell, ability or trigger that still needs something.
     *
     * @return array<string, mixed>
     */
    public static function forSeat(Game $game, int $seat, ?array $begun = null): array
    {
        $decision = $game->stage === Game::OVER ? null : $game->decision($seat);
        $prompt = self::ask($game, $seat, $decision, $begun) + ['decision' => $decision] + self::NOTHING;
        $prompt['text'] = $prompt['text'] !== '' ? $prompt['text'] : self::plain(MatchMessageBuilder::prompt($game, $seat, $decision, [$begun['do'] ?? 'none' => $begun]));

        return ['id' => self::id($game, $seat, $decision, $begun)] + $prompt;
    }

    /** What names a question: the choice it is about, and how much of it is answered. */
    public static function id(Game $game, int $seat, ?string $decision, ?array $begun): string
    {
        return implode('.', [$decision ?? 'none', $seat, $game->choiceAwaiting()['id'] ?? 0, $begun === null ? 0 : substr(md5(json_encode($begun, JSON_THROW_ON_ERROR)), 0, 10)]);
    }

    /** @return array<string, mixed> */
    private static function ask(Game $game, int $seat, ?string $decision, ?array $begun): array
    {
        if ($begun !== null && ($asked = self::askMore($game, $seat, $begun)) !== null) {
            return $asked;
        }
        $choice = $game->choiceAwaiting() ?? [];
        $player = $game->players[$seat];
        $cards = fn (array $ids): array => self::objects($game, $seat, $ids);

        if (OptionalChoices::has($decision)) {
            return self::buttons([
                ['accept', OptionalChoices::text($choice, 'accept'), OptionalChoices::KINDS[$decision]['cost'] !== null && ! $game->canPayOptional($seat, $decision)],
                ['decline', OptionalChoices::text($choice, 'decline')],
            ]);
        }

        return match ($decision) {
            null => [],
            'mulligan' => ['kind' => 'mulligan'] + self::buttons([
                [self::KEEP, 'Keep this hand'],
                [self::MULLIGAN, 'Draw a new hand', $player->mulligans >= Game::OPENING_HAND],
                ...array_map(fn (int $id) => ["companion:{$id}", "Reveal companion: {$game->objects[$id]->name()}"], array_values($game->companions($seat))),
            ]),
            'bottom' => self::pick($cards($player->hand), $player->toBottom, $player->toBottom, ordered: true),
            'discard' => self::askDiscard($game, $seat, $choice),
            'attack' => self::askAttack($game, $seat),
            'block' => self::askBlock($game, $seat),
            'priority' => ['kind' => 'priority'],
            'scry', 'surveil' => self::pick($cards($choice['cards']), 1, count($choice['cards']), [[self::NONE, count($choice['cards']) === 1 ? 'Keep it on top' : 'Keep them all on top']], true),
            'look' => $choice['eligible'] === [] || $choice['take'] <= 0
                ? self::buttons([[self::NONE, 'Continue']])
                : self::pick($cards($choice['eligible']), $choice['may'] ? 1 : min($choice['take'], count($choice['eligible'])), $choice['take'], $choice['may'] ? [[self::NONE, 'Take none']] : [], true),
            'sacrifice' => self::pick($cards($choice['cards']), $choice['min'], $choice['count'], $choice['min'] === 0 ? [[self::NONE, 'Choose none']] : []),
            'pick' => self::pick($cards($choice['cards']), 1, 1, $choice['may'] ? [[self::NONE, $choice['why'] === 'several' && isset($choice['then']['had']) ? 'No more' : 'Choose none']] : []),
            'word' => ['freeText' => $choice['why'] === 'name' ? 'Type another card name' : (($choice['any'] ?? false) ? 'Type another creature type' : null)]
                + self::pick(array_map(fn (string $option) => ['value' => $option, 'label' => MatchMessageBuilder::wordLabel($game, $choice, $option)], array_map(strval(...), array_values($choice['options']))), 1, 1),
            'optional_madness' => self::buttons([['accept', 'Cast with madness', ! $game->canCastMadness($seat)], ['decline', 'Put it into the graveyard']]),
            'optional_recover' => self::buttons([['accept', "Pay {$choice['cost']}", ! $game->canPayRecover($seat)], ['decline', 'Exile the card']]),
            'fabricate' => self::buttons(array_map(fn (string $option) => [$option, $option === 'counters' ? "Put {$choice['count']} +1/+1 counters" : "Create {$choice['count']} Servos"], $choice['options'])),
            'ward_payment' => self::buttons([['accept', "Pay {$choice['label']}", ! $game->canPayWard($seat)], ['decline', 'Do not pay']]),
            'trigger_order' => self::askTriggerOrder($game, $choice),
            'damage_order' => self::pick(self::labelled($game->damageOrderOptions()), 1, 1),
            'entry_life' => self::buttons(array_map(fn (string $option) => [$option, $option === 'pay' ? "Pay {$choice['life']} life" : 'Do not pay'], $choice['options'])),
            'mode' => self::pick(self::labelled($choice['texts']), 1, 1),
            'trigger' => self::askTrigger($game, $seat, $begun),
            'combat_damage' => self::askDamage($game, $seat, $choice),
            'legend_rule' => ['text' => 'You control more than one legendary permanent with this name. Choose the one you keep.'] + self::pick($cards($choice['ids']), 1, 1),
            'commander_return' => ['text' => "Put {$game->objects[(int) $choice['object']]->name()} into the command zone?"] + self::buttons([['command', 'Command zone'], ['stay', 'Leave it']]),
            'replacement_order' => ['text' => 'More than one effect would replace this. Choose which one applies first.']
                + self::pick(array_map(fn (string $key) => ['value' => $key, 'label' => $choice['labels'][$key] ?? $key], array_map(strval(...), $choice['options'])), 1, 1),
            'soulbond_pair' => ['text' => 'You may pair it with another creature you control.'] + self::pick($cards($choice['cards']), 1, 1, [[self::NONE, 'Do not pair']]),
            default => [],
        };
    }

    /** The X or the next target of a spell or ability that was begun; null once it is no longer there to go on with. */
    private static function askMore(Game $game, int $seat, array $begun): ?array
    {
        if (! in_array($begun['do'], ['cast', 'activate'], true)) {
            return $begun['do'] === 'pay' ? self::askToGive($game, $seat, $begun) : null;
        }
        $id = (int) $begun['id'];
        $object = $game->objects[$id] ?? null;
        if ($object === null) {
            return null;
        }
        $targets = array_values((array) $begun['targets']);
        if ($begun['do'] === 'cast') {
            $how = (string) $begun['how'];
            $name = Game::faceOf($object->printed(), $how)->name;
            $xs = ! isset($begun['x']) ? $game->castXs($seat, $id, $how) : null;
            $kinds = $xs === null ? Game::castTargetKinds($object->printed(), $how, $game, (int) $begun['x']) : [];
            $options = $xs === null ? $game->nextCastTargets($seat, $id, $how, (int) $begun['x'], $targets) : [];
        } else {
            $index = (int) $begun['index'];
            $name = "{$object->name()}'s ability";
            $xs = ! isset($begun['x']) && $game->abilityLeavesX($id, $index) ? $game->abilityXs($seat, $id, $index) : null;
            $kinds = $xs === null ? $game->abilityKinds($seat, $id, $index, $begun['x'] ?? null) : [];
            $options = $xs === null ? $game->nextAbilityTargets($seat, $id, $index, $begun['x'] ?? null, $targets) : [];
        }
        if ($xs !== null) {
            return ['kind' => 'choose', 'cancel' => true, 'text' => "Choose X for {$name}."]
                + self::pick(array_map(fn (int $x) => ['value' => (string) $x, 'label' => "X = {$x}"], array_values($xs === [] ? [0] : $xs)), 1, 1);
        }

        return ['kind' => 'choose', 'cancel' => true, 'text' => $options === [] ? "There is no target left for {$name}." : self::targetText($name, count($targets), count($kinds))]
            + self::pick(self::targets($game, $seat, $options), 1, 1);
    }

    /** What is given up to pay for what was begun; see {@see \MTGPocket\Game\Giving}. */
    private static function askToGive(Game $game, int $seat, array $begun): array
    {
        ['deed' => $deed, 'from' => $from, 'min' => $min, 'max' => $max, 'need' => $need, 'ways' => $ways] = $begun['ask'];
        $object = $game->objects[(int) ($begun['move']['cardId'] ?? $begun['move']['objectId'] ?? $game->choiceAwaiting()['object'] ?? 0)] ?? null;
        $for = $object === null ? '' : ' for '.Game::faceOf($object->printed(), is_string($begun['move']['how'] ?? null) ? $begun['move']['how'] : '')->name;
        if ($ways !== []) {
            return ['cancel' => true, 'text' => "Choose how to pay{$for}."] + self::buttons(array_map(fn (string $way, string $said) => [$way, $said], array_keys($ways), array_values($ways)));
        }
        $what = $min === $max && $max > 1 ? $max : 'what';
        $said = [
            'return' => "Choose {$what} to return to hand", 'tap' => "Choose {$what} to tap", 'untap' => "Choose {$what} to untap",
            'put_back' => "Choose {$what} to put on top of your library", 'bury' => "Choose {$what} to put away",
            'behold' => "Choose {$what} to behold", 'take' => "Choose {$what} to take control of",
            'put' => 'Choose where to put the counters', 'remove' => 'Choose where to take counters from',
        ][$deed] ?? "Choose {$what} to {$deed}";

        return ['kind' => 'choose', 'cancel' => true, 'text' => (isset($begun['short']) ? 'That is not enough. ' : '').$said.$for.($need === '' ? '' : ": {$need}").'.']
            + self::pick(self::objects($game, $seat, $from), $min, $max, ordered: $deed === 'put_back');
    }

    private static function askTrigger(Game $game, int $seat, ?array $begun): array
    {
        $trigger = $game->triggerAwaitingTargets();
        $chosen = ($begun['do'] ?? null) === 'trigger' ? array_values((array) $begun['targets']) : [];
        $count = count($trigger['kinds']);
        $text = self::plain(MatchMessageBuilder::prompt($game, $seat, 'trigger', []));

        return ['text' => $count > 1 ? "{$text} (target ".(count($chosen) + 1)." of {$count})" : $text, 'cancel' => $chosen !== []]
            + self::pick(
                self::targets($game, $seat, $game->agreeing($trigger['effects'], $game->awaitedTargets(), $chosen)),
                1,
                1,
                $chosen === [] && isset($trigger['keep']) ? [[self::KEEP_TARGETS, count($trigger['keep']) > 1 ? 'Keep the targets' : 'Keep the target']] : [],
            );
    }

    private static function askTriggerOrder(Game $game, array $choice): array
    {
        $options = [];
        for ($page = 0; $page * 25 < count($choice['options']); $page++) {
            $options += $game->triggerOrderOptions($page);
        }

        return self::pick(self::labelled($options), 1, 1);
    }

    private static function askDiscard(Game $game, int $seat, array $choice): array
    {
        $cards = $choice['cards'] ?? $game->players[$seat]->hand;
        $count = min($game->discardCount(), count($cards));
        $upTo = (bool) ($choice['upTo'] ?? false);
        $none = $upTo || ($choice['may'] ?? false);

        return self::pick(self::objects($game, $seat, $cards), $upTo ? 1 : $count, $count, $none ? [[self::NONE, ($choice['exile'] ?? false) ? 'Exile none' : 'Discard none']] : []);
    }

    private static function askAttack(Game $game, int $seat): array
    {
        $candidates = array_values($game->attackCandidates());
        $options = self::objects($game, $seat, $candidates);
        foreach ($candidates as $at => $id) {
            if (($price = $game->combatPrice([$id], 'attack')) !== '') {
                $options[$at]['detail'] = trim(($options[$at]['detail'] ?? '')." costs {$price}");
            }
        }
        $defender = $game->defender();

        return [
            'kind' => 'attack',
            'text' => count($game->attackTargets()) > 0 ? 'Choose who attacks, and what each of them attacks.' : 'Choose who attacks.',
            'attackTargets' => [
                ['value' => "p:{$defender}", 'label' => $game->players[$defender]->name],
                ...array_map(fn (int $id) => ['value' => "o:{$id}", 'label' => $game->objects[$id]->name()], array_values($game->attackTargets())),
            ],
        ] + self::pick($options, 0, min(count($options), $game->mostInCombat('attackers')));
    }

    private static function askBlock(Game $game, int $seat): array
    {
        $options = [];
        foreach ($game->blockCandidates() as $id) {
            $blocker = $game->objects[$id];
            $attackers = array_values(array_filter(array_keys($game->attackers), fn (int $attacker) => $game->canBlock($blocker, $game->objects[$attacker])));
            if ($attackers === []) {
                continue;
            }
            $price = $game->combatPrice([$id], 'block');
            $options[] = [
                'canBlock' => array_map(intval(...), $attackers),
                'most' => min(count($attackers), $game->mostBlocks($blocker)),
            ] + ($price === '' ? [] : ['detail' => "costs {$price}"]) + self::objects($game, $seat, [$id])[0];
        }

        return ['kind' => 'block', 'text' => $options === [] ? 'None of your creatures can block.' : 'Choose who blocks which attacker.']
            + self::pick($options, 0, count($options));
    }

    private static function askDamage(Game $game, int $seat, array $choice): array
    {
        $options = [];
        foreach ($choice['targets'] as $target) {
            $lethal = $choice['lethal'][$target] ?? null;
            $options[] = ['value' => $target, 'label' => MatchMessageBuilder::targetLabel($game, $target, $seat)]
                + ($lethal === null ? [] : ['lethal' => (int) $lethal, 'detail' => "{$lethal} is enough to destroy it"]);
        }

        return [
            'kind' => 'damage',
            'text' => "Divide the {$choice['total']} combat damage of {$choice['label']}.".(($choice['trample'] ?? false) ? ' Give each blocker enough to destroy it before you hit the player.' : ''),
            'total' => (int) $choice['total'],
            'defender' => $choice['defender'] ?? null,
            'options' => $options,
        ];
    }

    private static function targetText(string $name, int $chosen, int $count): string
    {
        return "Choose a target for {$name}".($count > 1 ? ' ('.($chosen + 1)." of {$count})" : '').'.';
    }

    /** @param string[] $targets */
    private static function targets(Game $game, int $seat, array $targets): array
    {
        return array_map(function (string $target) use ($game, $seat): array {
            $parts = explode(':', $target);

            return ['value' => $target, 'label' => MatchMessageBuilder::targetLabel($game, $target, $seat)]
                + match ($parts[0]) {
                    'o' => ['objectId' => (int) $parts[1]],
                    'p' => ['seat' => (int) $parts[1]],
                    's' => ['stackId' => (int) $parts[1]],
                    default => [],
                };
        }, array_values($targets));
    }

    /** @param int[] $ids */
    private static function objects(Game $game, int $seat, array $ids): array
    {
        return array_map(function (int $id) use ($game, $seat): array {
            $object = $game->objects[$id];
            $creature = $object->zone === GameObject::BATTLEFIELD && $game->isCreature($object);

            return ['value' => (string) $id, 'label' => $object->name(), 'objectId' => $id, 'card' => GameView::card($game, $object, $seat)]
                + ($creature ? ['detail' => "{$game->power($object)}/{$game->toughness($object)}"] : []);
        }, array_values(array_map(intval(...), $ids)));
    }

    /** @param array<int|string, string> $labels */
    private static function labelled(array $labels): array
    {
        return array_map(fn (int|string $value, string $label) => ['value' => (string) $value, 'label' => self::plain($label)], array_keys($labels), array_values($labels));
    }

    private static function pick(array $options, int $min, int $max, array $buttons = [], bool $ordered = false): array
    {
        return ['kind' => 'choose', 'options' => $options, 'min' => min($min, count($options)), 'max' => min($max, count($options)), 'ordered' => $ordered] + self::buttons($buttons);
    }

    /** @param array[] $buttons Each `[value, label, disabled?]`. */
    private static function buttons(array $buttons): array
    {
        return ['kind' => 'choose', 'buttons' => array_map(fn (array $button) => ['value' => $button[0], 'label' => self::plain($button[1]), 'disabled' => $button[2] ?? false], array_values($buttons))];
    }

    /** Words written for Discord, without its marks. */
    private static function plain(string $text): string
    {
        return trim(str_replace(['**', '-# '], '', $text));
    }
}
