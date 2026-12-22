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

/**
 * What a cost asks for besides mana, wherever a card can hold one: `Sacrifice
 * two Foods:`, `As an additional cost …, discard two cards`, `Equip—Pay 3
 * life`, `you may exile a land card from your graveyard. If you do, …`,
 * `… unless you return a land you control to its owner's hand`; and what makes
 * spells and abilities cost more or less.
 *
 * Each thing to do is an item that {@see Costs} finds the objects for and pays.
 *
 * @since 0.8.0
 */
trait CostText
{
    /** Permanents a player gives up or uses, by the verb that says so. */
    private const array COST_VERBS = ['sacrifice' => '', 'exile' => ' you control', 'tap' => ' you control', 'untap' => ' you control', 'return' => ' you control'];

    /**
     * A whole cost: mana, and things to do.
     *
     * @param string $text Such as `pay 6 life and sacrifice three black creatures`.
     *
     * @param bool   $x    Whether it may leave an X to the player; see {@see ChosenX}.
     *
     * @return array{mana: string, items: array[]}|null
     */
    private static function costOf(string $text, bool $x = false): ?array
    {
        $text = trim($text);
        if (! $x && preg_match('/\bX\b/', $text)) {
            return null;
        }
        if (preg_match('/^(?:[Pp]ay )?((?:\{[0-9WUBRGCPX\/]+\})+)$/', $text, $m)) {
            return ['mana' => $m[1], 'items' => []];
        }
        if (($item = self::costItem($text)) !== null) {
            return ['mana' => '', 'items' => [$item]];
        }
        // `sacrifice an artifact or discard a card`
        if (preg_match('/^([^,]+?) or ([a-z]+ .+)$/', $text, $m) && ! preg_match('/\bX\b/', $text) && ($one = self::costOf($m[1])) !== null && ($other = self::costOf($m[2])) !== null && $one['mana'].$other['mana'] === '') {
            return ['mana' => '', 'items' => [['do' => 'either', 'ways' => [$one['items'], $other['items']], 'text' => lcfirst($text)]]];
        }
        preg_match_all('/,? and |, /', $text, $joins, PREG_OFFSET_CAPTURE);
        foreach ($joins[0] as [$join, $at]) {
            $rest = substr($text, $at + strlen($join));
            // `sacrifice a creature and a Swamp`: the same is done with both.
            if (preg_match('/^(sacrifice|exile|tap|return|discard) .+$/i', $text, $verb) && preg_match('/^(?:an?|another|two|three) /', $rest)) {
                $rest = "{$verb[1]} {$rest}";
            }
            if (($first = self::costOf(substr($text, 0, $at), $x)) !== null && ($then = self::costOf($rest, $x)) !== null) {
                return ['mana' => $first['mana'].$then['mana'], 'items' => [...$first['items'], ...$then['items']]];
            }
        }

        return null;
    }

    /**
     * One thing a cost has a player do.
     *
     * @param string $text Such as `tap three untapped Clerics you control`.
     *
     * @return array{do: string, text: string, n: int|string, what?: string}|null `n` can be `X`.
     */
    private static function costItem(string $text): ?array
    {
        // `Sacrifice a creature you control other than CARDNAME`
        $text = (string) preg_replace(['/^(\w+) an? (.+) other than CARDNAME$/', '/^(sacrifice .+?) you control(?= with )/'], ['$1 another $2', '$1'], lcfirst($text));
        $number = 'an?|another|'.implode('|', array_filter(array_keys(self::NUMBERS), fn (string $word) => ! in_array($word, ['a', 'an'], true))).'|\d+|X';
        $count = fn (string $word): int|string|null => in_array($word, ['a', 'an', 'another'], true) ? 1 : (is_int($n = self::amount($word)) || $word === 'X' ? $n : null);
        $item = null;
        if (preg_match("/^(sacrifice|exile|tap|untap|return) ({$number}) (other )?(untapped |tapped )?(.+?)( to (?:its|their) owner's hand)?$/", $text, $m) && (($m[6] ?? '') !== '') === ($m[1] === 'return')
            && match ($m[1]) {
                'tap' => $m[4] === 'untapped ',
                'untap' => $m[4] === 'tapped ',
                'return' => true,
                default => $m[4] === '',
            } && ($what = self::costKind($m[1] === 'sacrifice' ? (string) preg_replace('/ you control$/', '', $m[5]) : $m[5], self::COST_VERBS[$m[1]])) !== null) {
            $item = ['do' => $m[1], 'n' => $count($m[2]), 'what' => $what] + ($m[1] === 'return' && $m[4] !== '' ? ['tapped' => $m[4] === 'tapped '] : []);
        } elseif (preg_match("/^(discard|exile|put) ({$number}) (other )?(.+?)(?: (from your hand|from your hand on top of your library|from your graveyard|from your graveyard on the bottom of your library))?( at random)?$/", $text, $m)
            && ($do = [
                'discard' => 'discard', 'exile from your hand' => 'exile_hand', 'put from your hand on top of your library' => 'put_back',
                'exile from your graveyard' => 'exile_graveyard', 'put from your graveyard on the bottom of your library' => 'bury',
            ][trim($m[1].' '.($m[5] ?? ''))] ?? null) !== null && (! isset($m[6]) || $do === 'discard') && ($what = self::costKind($m[4], cards: true)) !== null) {
            $item = ['do' => $do, 'n' => $count($m[2])] + ($what === '' ? [] : ['what' => $what]) + (isset($m[6]) ? ['random' => true] : []);
        } elseif (preg_match("/^exile the top (?:(\w+) )?cards? of your library$/", $text, $m)) {
            $item = ['do' => 'exile_library', 'n' => isset($m[1]) ? $count($m[1]) : 1];
        } elseif (preg_match("/^mill ({$number}) cards?$/", $text, $m)) {
            $item = ['do' => 'mill', 'n' => $count($m[1])];
        } elseif (preg_match("/^remove ({$number}) (?:([+-]\d\/[+-]\d|[a-z]+) )?counters? from (CARDNAME|(?:an?|among|another) (.+))$/", $text, $m) && ($m[2] ?? '') !== 'loyalty'
            && ($m[3] === 'CARDNAME' || ($what = self::costKind($m[4], ' you control')) !== null)) {
            $item = ['do' => 'remove', 'n' => $count($m[1])] + ($m[2] !== '' ? ['kind' => $m[2]] : []) + ($m[3] === 'CARDNAME' ? [] : ['what' => $what] + (str_starts_with($m[3], 'another') ? ['other' => true] : []));
        } elseif (preg_match('/^put an? ([+-]1\/[+-]1|[a-z]+) counter on (CARDNAME|a creature you control)$/', $text, $m)) {
            $item = ['do' => 'put', 'n' => 1, 'kind' => $m[1]] + ($m[2] === 'CARDNAME' ? [] : ['what' => '{creature}']);
        } elseif (preg_match('/^blight (\d+)$/', $text, $m)) {
            // Blight N (Lorwyn Eclipsed): N -1/-1 counters on a creature you control.
            $item = ['do' => 'put', 'n' => (int) $m[1], 'kind' => '-1/-1', 'what' => '{creature}'];
        } elseif (preg_match('/^pay (\w+) life$/', $text, $m)) {
            $item = ['do' => 'life', 'n' => $count($m[1])];
        } elseif (preg_match('/^pay (?:((?:\{E\})+)|(\w+) \{E\})$/', $text, $m)) {
            $item = ['do' => 'energy', 'n' => isset($m[2]) ? $count($m[2]) : substr_count($m[1], '{E}')];
        } elseif (preg_match('/^collect evidence (\d+|X)$/', $text, $m)) {
            $item = ['do' => 'evidence', 'n' => $count($m[1])];
        } elseif (preg_match('/^reveal (an?|X) (.+) (?:from|in) your hand$/', $text, $m) && ($what = self::costKind($m[2], cards: true)) !== null) {
            $item = ['do' => 'reveal', 'n' => $count($m[1])] + ($what === '' ? [] : ['what' => $what]);
        } elseif ($text === 'tap CARDNAME') {
            $item = ['do' => 'tap', 'n' => 1, 'self' => true];
        } elseif ($text === 'discard your hand') {
            $item = ['do' => 'discard_hand', 'n' => 0];
        } elseif ($text === 'exert CARDNAME') {
            $item = ['do' => 'exert', 'n' => 1];
        } elseif (preg_match('/^put (a|two) cards? (?:an opponent owns|your opponents own) from exile into (?:that player\'s graveyard|their owners\' graveyards)$/', $text, $m)) {
            $item = ['do' => 'process', 'n' => $count($m[1])];
        }
        if ($item === null || $item['n'] === null) {
            return null;
        }
        if (preg_match('/^\w+ (?:another|\w+ other|an? .+ or another) /', $text)) {
            $item['other'] = true;
        }

        return $item + ['text' => $text];
    }

    /**
     * The things a cost takes, as a selector.
     *
     * @param string $words Such as `blue creatures you control`, `artifact card`.
     * @param string $end   What must follow the description.
     * @param bool   $cards Whether they are cards, not permanents.
     *
     * @return string|null `''` for any card.
     */
    private static function costKind(string $words, string $end = '', bool $cards = false): ?string
    {
        if ($cards && preg_match('/^cards?$/', $words)) {
            return '';
        }
        $read = ObjectText::read($words, preg_match('/ named | mana value (?:X|\d+)\b/', $words) === 1);
        if ($read !== null && $read['rest'] === $end && $read['noun'] === ($cards ? 'card' : '') && ! preg_match('/\bopp\b/', $read['selector'])) {
            return "{{$read['selector']}}";
        }
        // `creature or an enchantment`, `land card or Shrine card`
        if (preg_match('/^(.+?) or (?:an? |another )?(.+)$/', $words, $m)
            && ($one = self::costKind($m[1].$end, $end, $cards)) !== null && ($other = self::costKind($m[2], $end, $cards)) !== null && ! str_contains($one.$other, '&')) {
            return '{'.substr($one, 1, -1).'|'.substr($other, 1, -1).'}';
        }

        return preg_match('/^(.+) of the chosen type$/', $words, $m) && ($one = self::costKind($m[1], $end, $cards)) !== null && $one !== '' ? substr($one, 0, -1).'&kind_is_chosen}' : null;
    }

    /** Whether effects ask for the X that was paid, a made-up type that may stand for `with mana value X` included. */
    private static function saysX(array $effects): bool
    {
        $said = (string) json_encode($effects);

        return preg_match('/"-?X"|xPump|"unless":"\{X\}"|"(?:xIs|times|ifCondition)":"[^"]*(?<![\w#,])x\b|_#(?:[^"]*,)?x\b/', $said) || self::changesByX($said) || self::$swapped !== null && preg_match('/\bZz[a-z]\b/', $said);
    }

    /**
     * The one permanent a cost sacrifices, if it does, is what `the
     * sacrificed creature` means.
     *
     * @param array[] $items
     *
     * @return bool
     */
    private static function sacrificesOne(array $items): bool
    {
        $sacrificed = array_filter($items, fn (array $item) => $item['do'] === 'sacrifice');

        return count($sacrificed) === 1 && reset($sacrificed)['n'] === 1;
    }

    /**
     * What effects count of the creature a cost sacrificed, if they do:
     * `power`, `toughness` or `mv`. The one with the most of it is given up then.
     *
     * @param array[] $effects
     *
     * @return string|null
     */
    public static function sacrificeCounts(array $effects): ?string
    {
        return preg_match('/\bsacrificed[ ,](power|toughness|mv)\b/', (string) json_encode($effects), $m) ? $m[1] : null;
    }

    /** The same of a card from a hand, or a creature that was tapped: `the discarded card's mana value`. */
    public static function handCounts(array $effects, string $deed): ?string
    {
        return preg_match("/\\bmost[ ,](power|toughness|mv)[ ,]did[ ,]{$deed}\\b/", (string) json_encode($effects), $m) ? $m[1] : null;
    }

    /**
     * The items of a cost, knowing what is paid for.
     *
     * @param array[] $items
     * @param array[] $effects
     *
     * @return array[]
     */
    private static function itemsFor(array $items, array $effects): array
    {
        $most = array_filter([
            'sacrifice' => self::sacrificeCounts($effects), 'discard' => self::handCounts($effects, 'discarded'), 'reveal' => self::handCounts($effects, 'revealed'),
            'tap' => self::handCounts($effects, 'tapped'),
        ]);

        return array_map(fn (array $item) => isset($most[$item['do']]) ? $item + ['most' => $most[$item['do']]] : $item, $items);
    }

    /**
     * `(…) You may <cost>. If you do, …` and `… unless you <cost>`: its
     * controller chooses as it resolves; see OptionalChoices.
     *
     * @param string $text
     *
     * @return array[]|null
     */
    private static function costedEffects(string $text): ?array
    {
        if (preg_match('/^[Yy]ou may (choose an? (?:'.self::CHOSEN.'))\. If you do, (.+)$/s', $text, $m)) {
            // `you may choose a color. If you do, Allies you control gain protection from the chosen color`
            $then = self::effects(ucfirst("{$m[1]}. ").ucfirst($m[3]));

            return $then === null || array_column($then, 'target') !== [] ? null : [['type' => 'optional_cost', 'text' => rtrim(ucfirst($text), '.'), 'mana' => '', 'items' => [], 'then' => $then]];
        }
        if (preg_match('/^(?:(.+?\.) (?:Then )?)?[Yy]ou may ([^.]+)\. (?:If|When) you do, (.+)$/s', $text, $m)) {
            // Discarding a card asks which one; see TriggerText::triggerPayment().
            // `you may pay {X}`: how much is asked as it resolves; see ChosenX. What `When you do` leads to has its targets chosen then.
            if ($m[2] === 'discard a card' || ($cost = self::costOf($m[2], true)) === null || ! ($x = Game::leavesX($cost)) && $cost['items'] === [] && $m[1] === ''
                || $x && str_contains($text, '. When you do, ')) {
                return null;
            }
            $then = $m[3];
            // `… If you don't, …`, or `Otherwise, …`; see OtherwiseText.
            $else = null;
            if (preg_match("/^(.+)\\. If you don't, ([^.]+\\.?)$/s", $then, $both)) {
                [, $then, $else] = $both;
                $else = self::effects(ucfirst($else));
                if ($else === null || array_filter($else, fn (array $effect) => isset($effect['target']) || ($effect['sameTarget'] ?? false)) !== []) {
                    return null;
                }
                $then .= '.';
            }
            if (self::sacrificesOne($cost['items'])) {
                $then = (string) preg_replace("/\\bthat (?:creature|permanent|artifact|land)'s (power|toughness|mana value)\\b/", "the sacrificed creature's \$1", $then);
            }
            $before = $m[1] === '' ? [] : self::effects($m[1]);
            // `you may exile CARDNAME. If you do, return it … at the beginning of the next end step.`
            $itself = str_contains($m[2], 'CARDNAME') && ! str_contains($then, 'target') ? (string) preg_replace('/\bit\b/', 'CARDNAME', $then) : $then;
            if ($before === null || ($then = self::effects($then) ?? self::effects($itself)) === null || self::asksFor($then, 'sacrificed') && ! self::sacrificesOne($cost['items'])
                || array_filter($then, fn (array $effect) => $effect['sameTarget'] ?? false) !== [] && array_filter($then, fn (array $effect) => isset($effect['target'])) === []) {
                return null;
            }
            if ($x && ! self::saysX($then)) {
                return null;
            }
            // Its one target is chosen as the ability goes on the stack; two different ones are not read yet.
            $aimed = array_column($then, 'target');
            $cost['items'] = self::itemsFor($cost['items'], $then);

            return count($aimed) > 1 ? null : [...$before, ['type' => 'optional_cost', 'text' => rtrim("You may {$m[2]}. If you do, {$m[3]}", '.')] + $cost + ['then' => $then] + ($else === null ? [] : ['else' => $else]) + ($aimed === [] ? [] : ['target' => reset($aimed)])];
        }
        // `You may sacrifice an artifact. If you don't, …`
        if (preg_match("/^[Yy]ou may ([^.]+)\\. If you don't, (.+)$/s", $text, $m)) {
            if (($cost = self::costOf($m[1])) === null || ($else = self::effects(ucfirst($m[2]))) === null || array_filter($else, fn (array $effect) => isset($effect['target'])) !== []) {
                return null;
            }

            return [['type' => 'optional_cost', 'text' => ucfirst(rtrim($text, '.'))] + $cost + ['then' => [], 'else' => $else]];
        }
        // `Put a counter on CARDNAME, then sacrifice it unless you pay …`: only the sacrifice is spared; see joinedEffects().
        if (preg_match('/^(.+) unless you ([^.]+)\.?$/', $text, $m) && ! preg_match('/\. |, then /', $m[1])) {
            if (($cost = self::costOf($m[2])) === null || ($else = self::effects($m[1])) === null || array_filter($else, fn (array $effect) => isset($effect['target'])) !== []) {
                return null;
            }

            return [['type' => 'optional_cost', 'text' => ucfirst(rtrim($text, '.'))] + $cost + ['then' => [], 'else' => $else]];
        }

        return null;
    }

    /**
     * `As an additional cost to cast CARDNAME, …` for what {@see additionalCost()} has no words of its own.
     */
    private static function additionalItems(string $text, array &$result): bool
    {
        $keyword = null;
        if (preg_match('/^(.+) or pay ((?:\{[0-9WUBRGC\/]+\})+)$/', $text, $m)) {
            [$text, $keyword] = [$m[1], "or pay {$m[2]}"];
        } elseif (preg_match('/^pay ((?:\{[0-9WUBRGC\/]+\})+) or (.+)$/', $text, $m)) {
            [$text, $keyword] = [$m[2], "or pay {$m[1]}"];
        }
        if (($cost = self::costOf($text, true)) === null || $cost['mana'] !== '') {
            return false;
        }
        if ($keyword !== null) {
            $result['keywords'][] = $keyword;
        }
        $result['additionalCost'] = 'items';
        $result['costItems']['additional'] = $cost['items'];

        return true;
    }

    /**
     * Other ways to cast a card that ask for more than mana: `Flashback—{1}{U},
     * Pay 3 life.`, `Buyback—Sacrifice a land.`, `You may discard a Plains card
     * rather than pay CARDNAME's mana cost.`
     */
    private static function castingCost(string $line, array &$result, bool $spell): bool
    {
        if (preg_match('/^(Flashback|Buyback|Evoke|Entwine|Echo|Cumulative upkeep|Cycling|Morph|Megamorph|Disguise|Embalm|Eternalize)—(.+?)\.?$/iu', $line, $m) && ($cost = self::costOf($m[2], strtolower($m[1]) === 'flashback')) !== null) {
            $way = ['cumulative upkeep' => 'cumulative', 'megamorph' => 'morph', 'disguise' => 'morph'][strtolower($m[1])] ?? strtolower($m[1]);
            if ($cost['items'] === [] || ! self::keywords("{$m[1]} {0}", $result, $spell)) {
                return false;
            }
            if ($way === 'morph') {
                // The text of the ability that turns it face up; see CardDefinition::faceDownCard().
                $result['morph']['cost'] = $m[2];

                return true;
            }
            if (in_array($way, ['flashback', 'entwine', 'cycling'], true)) {
                $result[$way] = $cost['mana'];
            } else {
                $result['altCosts'][$way] = $cost['mana'];
            }
            $result['costItems'][$way] = $cost['items'];

            return true;
        }
        // `You may pay {B} rather than pay CARDNAME's mana cost if there are thirteen or more creatures on the battlefield.`
        $line = (string) preg_replace("/^You may (.+ rather than pay CARDNAME's mana cost) if (.+)\\.$/", 'If $2, you may $1.', $line);
        if (preg_match("/^(?:If (.+?), )?[Yy]ou may (.+) rather than pay CARDNAME's mana cost\\.$/", $line, $m) && ! isset($result['altCosts']['conditional']) && ($cost = self::costOf($m[2], true)) !== null
            && ($m[1] !== '' ? ($if = self::condition($m[1])) !== null : $cost['items'] !== [] || ! $spell)) {
            $result['altCosts']['conditional'] = $cost['mana'];
            if ($m[1] !== '') {
                $result['keywords'][] = "conditional when {$if}";
            }
            if ($cost['items'] !== []) {
                $result['costItems']['conditional'] = $cost['items'];
            }

            return true;
        }

        return false;
    }

    /**
     * What makes spells cost more or less: this one (`CARDNAME costs {2} less
     * to cast if it targets a red creature.`), or others (`Merfolk spells and
     * Wizard spells you cast cost {1} less to cast.`).
     */
    private static function costChange(string $line, array &$result, bool $spell): bool
    {
        // `CARDNAME costs {1} less to cast if you control an artifact and {1} less to cast if you control an enchantment.`
        if (preg_match('/^((?:CARDNAME|This spell) costs )(\{\w+\} (?:less|more) to cast .+?)(?: and |\. It also costs )(\{\w+\} (?:less|more) to cast .+)$/', $line, $m)) {
            $both = $result;
            if (! self::costChange("{$m[1]}{$m[2]}.", $both, $spell) || ! self::costChange("{$m[1]}{$m[3]}", $both, $spell)) {
                return false;
            }
            $result = $both;

            return true;
        }
        // `Each creature spell you cast costs {1} less to cast if it has mutate.`, as `with mutate`; `Dash costs you pay cost {2} less.`
        $line = (string) preg_replace(['/^Each (.+ spell) you cast costs (\S+ (?:less|more) to cast) if it has ([a-z ]+)\.$/', '/^(Dash|Evoke|Blitz|Warp) costs you pay cost (\S+ (?:less|more))\.$/'], ['Each $1 you cast with $3 costs $2.', 'Spells you cast for their $1 cost cost $2 to cast.'], $line);
        // `Each spell costs {3} more to cast except during its controller's turn.`
        $line = (string) preg_replace("/ except during its controller's turn\.$/", '.', $line, 1, $offTurn);
        // `This effect can't reduce the amount of mana CARDNAME costs by more than {5}.`
        $most = preg_match("/^(.+\.) This effect can't reduce the amount of mana CARDNAME costs by more than \{(\d+)\}\.$/", $line, $m) ? (int) $m[2] : null;
        $line = $most === null ? $line : $m[1];
        if (! preg_match("/^(?:(If|As long as|During) (.+?), )?(.+?) costs? ((?:\{[0-9WUBRGCX]+\})+) (less|more) to cast(?: (.+?)|(, where X is .+?))?(?:\\. (This effect reduces only the amount of colored mana you pay))?\\.$/", $line, $m)) {
            return false;
        }
        $m += [6 => '', 7 => '', 8 => ''];
        if (($change = self::changeBy($m[4], $m[5], $m[6] !== '' ? $m[6] : $m[7])) === null) {
            return false;
        }
        $change += ($m[8] !== '' ? ['only' => true] : []) + ($offTurn > 0 ? ['offTurn' => true] : []) + ($most !== null ? ['most' => $most] : []);
        if ($m[1] !== '') {
            $if = $m[1] === 'During' ? (['your turn' => 'your_turn', 'turns other than yours' => 'not_your_turn'][$m[2]] ?? null) : self::condition($m[2]);
            if ($if === null || isset($change['if'])) {
                return false;
            }
            $change['if'] = $if;
        }
        // `It also costs {1} less …`: a sentence of its own on a spell.
        if (preg_match('/^(?:This spell|CARDNAME|It also)$/', $m[3])) {
            $result['costReductions'][] = ['kind' => 'any', 'who' => 'self'] + $change;

            return true;
        }
        if ($spell) {
            return false;
        }
        // `The second spell you cast each turn`, `The first creature spell with flying you cast during each of your turns`
        if (preg_match('/^the (first|second) (.*spell(?: with .+?)?) you cast (?:each turn|during each of your turns)$/i', $m[3], $nth)) {
            if (str_ends_with($m[3], ' your turns')) {
                if (isset($change['if'])) {
                    return false;
                }
                $change['if'] = 'your_turn';
            }
            $change['nth'] = strtolower($nth[1]) === 'first' ? 1 : 2;
            $m[3] = "{$nth[2]} you cast";
        }
        // `Spells your opponents cast during your turn`
        if (str_ends_with($m[3], ' cast during your turn') && ! isset($change['if'])) {
            $change['if'] = 'your_turn';
            $m[3] = substr($m[3], 0, -17);
        }
        if (preg_match('/^(.+) for their (\w+) cost$/', $m[3], $way)) {
            $change['way'] = strtolower($way[2]);
            $m[3] = $way[1];
        }
        // `Creature spells with flying you cast`: who casts them first.
        $m[3] = (string) preg_replace('/^(.*\bspells?)( with .+?)( you cast| your opponents cast| enchanted player casts)/i', '$1$3$2', $m[3]);
        if (! preg_match("/^(.*?)( you cast| your opponents cast| enchanted player casts)?( with .+?)?(?: from (your graveyard|exile|your graveyard or from exile|anywhere other than your hand))?(?: that(?:'s| are) (.+?))?(?: that targets? (.+))?$/", (string) preg_replace('/^[Ee]ach /', '', $m[3]), $of)) {
            return false;
        }
        $of += [2 => '', 3 => '', 4 => '', 5 => '', 6 => ''];
        if ($of[4] !== '') {
            $change['from'] = ['your graveyard' => ['graveyard'], 'exile' => ['exile'], 'your graveyard or from exile' => ['graveyard', 'exile'], 'anywhere other than your hand' => ['graveyard', 'exile', 'library', 'command']][$of[4]];
        }
        if ($of[5] !== '') {
            // `Each spell you cast that's red or green`
            $of[1] = str_replace(' and/or ', ' or ', $of[5]).' '.lcfirst($of[1]);
        }
        if ($of[6] !== '') {
            if (($aimed = $of[6] === 'CARDNAME' ? 'self' : self::costTarget($of[6])) === null) {
                return false;
            }
            $change['spellTargets'] = $aimed;
        }
        $kinds = [];
        // `Angel spells and Human spells`
        foreach (preg_split('/(?<=spells) and /', $of[1]) as $words) {
            if (preg_match('/^spells?$/i', $words) && $of[3] === '') {
                $kinds[] = 'any';
            } else {
                // `Creature spells with flying`, `spells … with flash`
                $words = (string) preg_replace('/\bspells\b/i', 'spell', $words).$of[3];
                $words = (string) preg_replace('/^spell with/i', 'permanent with', $words);
                $named = str_contains($words, ' chosen ');
                $read = ObjectText::read($words, $named) ?? ObjectText::read(lcfirst($words), $named);
                if ($read === null || $read['rest'] !== '') {
                    return false;
                }
                $kinds[] = $read['selector'] === 'permanent' ? 'any' : '{'.preg_replace('/^permanent&/', '', $read['selector']).'}';
            }
        }
        $result['costReductions'][] = ['kind' => $kinds[0], 'who' => [' you cast' => 'yours', ' your opponents cast' => 'opponents', ' enchanted player casts' => 'worn', '' => 'all'][$of[2]]] + (isset($kinds[1]) ? ['orKind' => $kinds[1]] : []) + $change;

        return true;
    }

    /**
     * What makes other abilities cost more or less: `Activated abilities of
     * creatures you control cost {2} less to activate.`, `Equip abilities you
     * activate that target CARDNAME cost {1} less to activate.`
     */
    private static function abilitiesCost(string $line, array &$result): bool
    {
        // `Equip costs you pay cost {1} less.`, `Abilities you activate that aren't mana abilities cost {2} less to activate.`
        $line = (string) preg_replace([
            '/\bequip costs you pay cost (\S+ (?:less|more))\.$/i',
            "/^((?:During your turn, )?)Abilities (you|your opponents) activate that aren't mana abilities cost ([^.]+)\\./i",
            '/^((?:During your turn, )?)Abilities (you|your opponents) activate (that target .+? )?cost/i',
        ], ['equip abilities you activate cost $1 to activate.', "\$1Activated abilities of permanents \$2 control cost \$3 unless they're mana abilities.", '$1Activated abilities of permanents $2 control $3cost'], $line);
        $sorts = '(?<sort>equip|boast|exhaust|power-up|loyalty)';
        if (! preg_match("/^(During your turn, )?(?:(?:activated|{$sorts}) abilities(?: of (?<of>.+?))?|(?<own>CARDNAME)'s equip abilit(?:y|ies)|(?<yours>equip|boast|exhaust|power-up|loyalty) abilities you activate(?<others> of other Equipment)?)(?: that targets? (?<at>CARDNAME|an? .+?))? costs? (?<mana>(?:\{[0-9WUBRGCX]+\})+) (?<way>less|more) to activate(?: (?<when>(?:for each|if it targets) .+?)|(?<where>, where X is .+?))?(?<real> unless they're mana abilities)?\.(?<floor> This effect can't reduce the mana in that cost to less than one mana\.)?$/i", $line, $m)
            || ($change = self::changeBy($m['mana'], strtolower($m['way']), ($m['when'] ?? '') !== '' ? $m['when'] : ($m['where'] ?? ''))) === null) {
            return false;
        }
        if ($m[1] !== '') {
            $change['if'] = 'your_turn';
        }
        if ($m['own'] !== '') {
            $change += ['sort' => 'equip', 'own' => true];
        } elseif ($m['yours'] !== '') {
            $change += ['sort' => strtolower($m['yours']), 'who' => 'yours'] + ($m['others'] !== '' ? ['other' => true] : []);
        } else {
            // `Power-up abilities of other creatures you control`
            if (str_starts_with($m['of'], 'other ') && ! str_starts_with($m['of'], 'other permanents')) {
                [$m['of'], $change['other']] = [substr($m['of'], 6), true];
            }
            $read = $m['of'] === '' ? ['selector' => 'permanent', 'noun' => '', 'rest' => ''] : (preg_match('/^(other )?permanents( .+)$/', $m['of'], $all) && ! str_contains($m['of'], ' with ') ? ['selector' => $all[1] === '' ? 'permanent' : 'other', 'noun' => '', 'rest' => $all[2]]
                : ObjectText::read((string) preg_replace('/^sources (?=with the chosen name)/', 'permanents ', $m['of']), str_contains($m['of'], ' chosen name')));
            $who = [' you control' => '&you', ' your opponents control' => '&opp', '' => ''][$read['rest'] ?? 'none'] ?? null;
            if ($read === null || $who === null || $read['noun'] !== '') {
                return false;
            }
            $change += ['of' => "{{$read['selector']}{$who}}"] + ($m['sort'] === '' ? [] : ['sort' => strtolower($m['sort'])]);
        }
        $at = in_array($m['at'], ['', 'CARDNAME'], true) ? 'self' : self::costTarget($m['at']);
        if ($at === null || $m['at'] !== '' && isset($change['spellTargets'])) {
            return false;
        }
        $result['abilityCosts'][] = $change + ($m['at'] !== '' ? ['spellTargets' => $at] : []) + (($m['floor'] ?? '') !== '' ? ['floor' => true] : []);

        return true;
    }

    /**
     * `This ability costs {1} less to activate for each Shrine you control.`,
     * said of the ability before it.
     *
     * @param string $text
     *
     * @return array|null
     */
    private static function abilityChange(string $text): ?array
    {
        return preg_match('/^This ability costs ((?:\{[0-9WUBRGCX]+\})+) (less|more) to activate(?: (.+?)|(, where X is .+?))\.$/', $text, $m) ? self::changeBy($m[1], $m[2], $m[3] !== '' ? $m[3] : $m[4]) : null;
    }

    /**
     * How much a cost changes, and when.
     *
     * @param string $mana  Such as `{2}` or `{X}`.
     * @param string $which `less` or `more`.
     * @param string $when  What follows: `if it targets a Spider`, `for each …`, `, where X is …`.
     *
     * @return array|null
     */
    private static function changeBy(string $mana, string $which, string $when): ?array
    {
        $change = [];
        if ($when === "if it's bargained") {
            [$change, $when] = [['way' => 'bargained'], ''];
        }
        if ($mana === '{X}') {
            if (! str_starts_with($when, ', where X is ') || ($each = self::quantity(substr($when, 13))) === null) {
                return null;
            }

            return ['amount' => $which === 'less' ? 1 : -1, 'each' => $each];
        }
        if (str_contains($mana, 'X') || str_starts_with($when, ', where')) {
            return null;
        }
        preg_match_all('/\{(\w+)\}/', $mana, $symbols);
        $generic = array_sum(array_map('intval', array_filter($symbols[1], 'ctype_digit')));
        $colored = implode('', array_map(fn (string $color) => "{{$color}}", array_filter($symbols[1], fn (string $symbol) => ! ctype_digit($symbol))));
        $change['amount'] = $which === 'less' ? $generic : -$generic;
        if ($colored !== '') {
            $change['colored'] = $colored;
            $change['more'] = $which === 'more';
        }
        if ($when === '') {
            return $change;
        }
        // What it targets: how many, or what there is of the one it targets; see Costs::aimedCount().
        if (preg_match('/^for each (?:(?<beyond>target beyond the first)|(?<kind>[\w ]+) it targets|(?<colors>color) of the \w+ it targets|(?<counter>\S+) counter on the \w+ it targets)$/', $when, $m)) {
            $of = match (true) {
                $m['beyond'] !== '' => 'beyond',
                ($m['colors'] ?? '') !== '' => 'colors',
                ($m['counter'] ?? '') !== '' => "counters {$m['counter']}",
                default => ($read = ObjectText::read($m['kind'])) === null || $read['rest'] !== '' || $read['noun'] !== '' ? null : "{{$read['selector']}}",
            };

            return $of === null ? null : $change + ['each' => "aimed {$of}"];
        }
        if (preg_match('/^for each (.+)$/', $when, $m)) {
            return $m[1] === 'target' ? $change + ['each' => 'targets'] : (($each = self::numberOf($m[1])) === null ? null : $change + ['each' => $each]);
        }
        if (preg_match('/^if it targets (.+)$/', $when, $m)) {
            return ($aimed = self::costTarget($m[1])) === null ? null : $change + ['spellTargets' => $aimed];
        }
        $if = match (true) {
            $when === 'during your turn' => 'your_turn',
            $when === 'during your end step' => 'your_turn AND in_end_step',
            (bool) preg_match('/^(?:if|as long as) (.+)$/', $when, $m) => self::condition($m[1]),
            default => null,
        };

        return $if === null ? null : $change + ['if' => $if];
    }

    /** `a creature spell`, `an attacking or tapped creature`, `a permanent you control` … as what a spell targets. */
    private static function costTarget(string $words): ?string
    {
        if (! preg_match('/^an? (.+)$/', $words, $m) || ($read = ObjectText::read($m[1])) === null) {
            return null;
        }
        $who = [' you control' => 'you', " you don't control" => 'opp', ' an opponent controls' => 'opp', '' => ''][$read['rest']] ?? null;

        return $who === null || $read['noun'] !== '' && $who !== '' ? null : ($read['noun'] !== '' ? "{$read['noun']}:" : '')."{{$read['selector']}".($who === '' ? '' : "&{$who}").'}';
    }
}
