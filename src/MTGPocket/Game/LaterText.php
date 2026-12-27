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
 * Reads what a spell or ability does later (rule 603.7): at the next end
 * step, upkeep or combat, or whenever something happens this turn.
 *
 * It is the effect `later`, whose own `effects` {@see Later} keeps until
 * then. What `it`, `that card` or `those tokens` means is known only as it
 * is done, so the effect says `those` for whatever the steps before it
 * exiled, returned, created or chose, or `self` for CARDNAME.
 *
 * @since 0.8.0
 */
trait LaterText
{
    /** When, by the words for it. */
    private const array TIMES = [
        'at the beginning of the next end step' => 'end step',
        'at the beginning of your next end step' => 'your end step',
        'at the beginning of the next upkeep' => 'upkeep',
        "at the beginning of the next turn's upkeep" => 'upkeep',
        'at the beginning of the end step on your next turn' => "next turn's end step",
        // Last Chance: `Take an extra turn after this one. …`, which is its player's next one.
        "at the beginning of that turn's end step" => "next turn's end step",
        "at the beginning of that turn's upkeep" => "next turn's upkeep",
        // Whoever owns what waits to come back.
        "at the beginning of that player's next end step" => 'their end step',
        'at the beginning of your next upkeep' => 'your upkeep',
        "at the beginning of its owner's next upkeep" => "owner's upkeep",
        'at the beginning of the next combat' => 'combat',
        'at the beginning of the next combat this turn' => 'combat',
        'at the beginning of the next combat phase this turn' => 'combat',
        'at the beginning of your next main phase' => 'your main phase',
        'at the beginning of your next main phase this turn' => 'your main phase',
        'at the beginning of your next first main phase' => 'your first main phase',
        'at the beginning of the declare attackers step on your next turn' => "next turn's declare attackers",
        'at end of combat' => 'end of combat',
        "at this turn's next end of combat" => 'end of combat',
        'when CARDNAME leaves the battlefield' => 'gone',
        'when CARDNAME leaves the battlefield or becomes untapped' => 'gone or untapped',
        'when CARDNAME leaves the battlefield this turn' => 'gone this turn',
    ];

    /** What the steps before may have exiled, returned, created or chosen. */
    private const string THOSE = '(?:it|them|(?:that|those|the exiled|the returned) (?:card|creature|permanent|token|artifact|land|enchantment|planeswalker|Aura|Vehicle|Equipment)s?|the tokens?)';

    /** Effects that leave objects behind without naming a target. */
    private const array MAKERS = ['token', 'copy_token', 'reanimate', 'from_hand', 'return_self', 'control', 'exile', 'exile_all', 'flicker', 'populate', 'amass', 'search', 'tutor', 'find', 'attach'];

    /**
     * A text one sentence of which happens later.
     *
     * @param string $text
     *
     * @return array[]|null
     */
    private static function laterEffects(string $text): ?array
    {
        // Tamiyo, Field Researcher: `Choose up to two target creatures. Until your next turn, whenever either of those creatures …`, one ability about both.
        if (preg_match('/^(Choose up to) two (target creature)s(\. [^."]*\bwhenever )either of those creatures ([^."]+\.?)$/i', $text, $m)) {
            $one = self::laterEffects("{$m[1]} one {$m[2]}{$m[3]}that creature {$m[4]}");

            return array_column($one ?? [], 'type') !== ['chosen', 'later'] ? null : [['distinctTargets' => 2] + $one[0], ...$one];
        }
        if (! preg_match('/\b(?:at (?:the beginning|end) of |this turn\'s next|this turn, |when CARDNAME leaves |until (?:end of turn|your next turn|the end of your next turn), when|when that (?:token|creature) (?:dies|leaves the battlefield), |when you lose control of )/i', $text)) {
            return null;
        }
        $sentences = self::sentences($text);
        foreach (array_keys($sentences) as $i) {
            if (($found = self::laterAmong($sentences, $i)) === null) {
                continue;
            }
            $before = implode('. ', array_slice($sentences, 0, $i));
            $after = implode('. ', array_slice($sentences, $found[1]));
            $done = $before === '' ? [] : self::effects($before.'.');
            $then = $after === '' ? [] : self::effects($after.'.');
            // `Sacrifice it at end of combat. Put a counter on it.`: what comes after may not be about "it".
            if ($done === null || $then === null || preg_match('/\b(?:it|its|that|those|them)\b/i', $after) || ($done = self::withLater($done, $found[0], $sentences[$i])) === null) {
                return null;
            }

            return [...$done, ...$then];
        }

        return null;
    }

    /**
     * The sentence of a text that happens later, with those after it that
     * are part of it, and where what follows them begins.
     *
     * @param string[] $sentences
     * @param int      $at
     *
     * @return array{0: array[], 1: int}|null
     */
    private static function laterAmong(array $sentences, int $at): ?array
    {
        $sentence = (string) preg_replace('/^If you do, /', '', rtrim($sentences[$at], '.'));
        // `Copy the next instant or sorcery spell you cast this turn when you cast it.`
        $sentence = (string) preg_replace('/^copy the next ([^.]*?(?:spell|ability)(?: with [^.]+?)?) you (cast|activate) this turn when you \2 it$/i', 'When you next $2 a $1 this turn, copy that spell', $sentence);
        $sentence = (string) preg_replace('/^(When you next \w+ )a (?=[aeiou])/', '$1an ', $sentence);
        // `Raid — If you attacked this turn, when you next cast an instant or sorcery spell this turn, copy that spell …`: only then does it wait.
        if (preg_match('/^If ([^,]+), (when you next .+)$/s', $sentence, $m) && ($if = self::condition($m[1])) !== null) {
            $then = self::laterAmong(array_replace($sentences, [$at => ucfirst($m[2])]), $at);

            return $then === null || array_filter($then[0], fn (array $effect) => isset($effect['ifCondition'])) !== [] ? null : [array_map(fn (array $effect) => $effect + ['ifCondition' => $if], $then[0]), $then[1]];
        }
        // `If you attacked this turn, when you next cast an instant or sorcery spell this turn, copy that spell an additional time.`: once more, whatever else does.
        $sentence = (string) preg_replace('/^(when you next cast .+?, copy that spell) an additional time$/i', '$1', $sentence);
        // `When you next cast an instant or sorcery spell this turn, copy that spell. You may choose new targets for the copy.`: all of that is what the ability does.
        $after = implode('. ', array_slice($sentences, $at + 1));
        if ($after !== '' && preg_match('/^(?:Until end of turn, )?when/i', $sentence) && preg_match('/\b(?:it|its|that|those|them|the cop(?:y|ies))\b/i', $after)
            && ($later = self::waitingAbility("{$sentence}. ".rtrim($after, '.'))) !== null) {
            return [$later, count($sentences)];
        }

        $ifs = null;
        // `At the beginning of the next combat, gain control of that creature until end of turn. Untap it. It gains haste until end of turn.`: all of it then.
        $next = $at + 1;
        if (preg_match('/, gain control of /', $sentence)) {
            for (; isset($sentences[$next]) && preg_match('/^(?:Untap (?:it|that creature)|(?:It|That creature) (?:gains|gets) .+)$/', rtrim($sentences[$next], '.')); $next++) {
                $sentence .= '. '.rtrim($sentences[$next], '.');
            }
        }

        // `Each of them enters with an additional +1/+1 counter on it if it's a creature and an additional loyalty counter on it if it's a planeswalker.`
        if (preg_match('/ return .+ to the battlefield/', $sentence) && preg_match('/^Each of them enters (with an? .+ if it\'s an? \w+)$/', rtrim($sentences[$next] ?? '', '.'), $m)) {
            $sentence .= " {$m[1]}";
            $next++;
        }
        $sentence = (string) preg_replace_callback('/(?<= return )(.+ to the battlefield[^,.]*?) with (an? (?:additional )?\S+ counter on it if it\'s an? \w+(?: and an? (?:additional )?\S+ counter on it if it\'s an? \w+)*)$/', function (array $m) use (&$ifs): string {
            preg_match_all('/an? (?:additional )?(\S+) counter on it if it\'s an? (\w+)/', $m[2], $all, PREG_SET_ORDER);
            $ifs = array_map(fn (array $one) => ['filter' => self::cardKind($one[2]), 'counters' => [$one[1] => 1]], $all);

            return $m[1];
        }, $sentence);

        $later = self::laterSentence($sentence);
        if ($ifs !== null) {
            if ($later === null || array_column(end($later)['effects'] ?? [], 'type') !== ['return_self'] || in_array(null, array_column($ifs, 'filter'), true)) {
                return null;
            }
            $later[array_key_last($later)]['effects'][0]['countersIf'] = $ifs;
        }
        // Grave Betrayal: `… return it to the battlefield … at the beginning of the next end step. That creature is a black Zombie in addition to its other colors and types.`
        if ($later !== null && (end($later)['effects'][0]['type'] ?? null) === 'return_self' && preg_match('/^(?:That creature|It|CARDNAME) (is an? .+ in addition to its other .+|gains haste)$/', rtrim($sentences[$next] ?? '', '.'), $is)
            && count($then = self::alone("Return target creature card from your graveyard to the battlefield. That creature {$is[1]}.", 'sorcery')->effects) === 2 && ($then[1]['sameTarget'] ?? false)) {
            $later[array_key_last($later)]['effects'][] = ['those' => true] + array_diff_key($then[1], ['sameTarget' => true]);
            $next++;
        }

        // Phelia: `… return that card to the battlefield under its owner's control. If it entered under your control, put a +1/+1 counter on CARDNAME.`
        if ($later !== null && (end($later)['effects'][0]['type'] ?? null) === 'return_self' && preg_match('/^If it entered under your control, (.+)$/', rtrim($sentences[$next] ?? '', '.'), $if)
            && ($then = self::sentenceEffects(ucfirst($if[1]))) !== null && array_column($then, 'target') === [] && array_column($then, 'ifCondition') === []) {
            $later[array_key_last($later)]['effects'] = [...end($later)['effects'], ...array_map(fn (array $effect) => ['ifCondition' => 'counts 1 did entered:you {any}'] + (($effect['self'] ?? false) ? ['itself' => true] : []) + array_diff_key($effect, ['self' => true]), $then)];
            $next++;
        }

        // War Barge: `… destroy that creature. It can't be regenerated.`
        if ($later !== null && count($later) === 1 && ($later[0]['effects'][0]['type'] ?? null) === 'destroy' && count($later[0]['effects']) === 1 && rtrim($sentences[$next] ?? '', '.') === "It can't be regenerated") {
            $later[0]['effects'][0]['noRegen'] = true;
            $next++;
        }

        return $later === null ? null : [$later, $next];
    }

    /**
     * What is done now with what happens later, when that has something to be about: "it" needs to be one of these.
     *
     * @param array[] $done
     * @param array[] $later
     * @param string  $sentence What happens later, as it is said.
     *
     * @return array[]|null
     */
    private static function withLater(array $done, array $later, string $sentence): ?array
    {
        // `Creatures you control get +2/+0 until end of turn. Sacrifice them at the beginning of the next end step.`: all of the group.
        if (($later[0]['those'] ?? false) && isset($later[0]['effects']) && count($later) === 1 && self::doneToThose($done) === 'group') {
            return str_starts_with($sentence, 'If you do, ') || preg_match('/\b(?:them|those \w+)\b/i', $sentence) !== 1 ? null : [...$done, ['those' => 'group'] + $later[0]];
        }
        if ((end($later)['those'] ?? false) && count($later) === 1 && ! self::leavesSomething($done)) {
            return null;
        }
        if (! str_starts_with($sentence, 'If you do, ')) {
            return [...$done, ...$later];
        }
        // `You may have CARDNAME get +4/+0 until end of turn. If you do, sacrifice it at the beginning of the next end step.`
        $last = array_key_last($done);
        if (($done[$last]['type'] ?? null) === 'optional_cost') {
            $done[$last]['then'] = [...$done[$last]['then'], ...$later];

            return $done;
        }

        // `If it's a Spacecraft, put ten counters on it. If you do, …`: under the same condition.
        if (isset($done[$last]['ifCondition'])) {
            $later = array_map(fn (array $effect) => $effect + ['ifCondition' => $done[$last]['ifCondition']], $later);
        }
        // `Exile up to one target creature. If you do, …`: with nothing exiled, nothing comes back.
        return ($later[0]['those'] ?? false) ? [...$done, ...$later] : null;
    }

    /** Whether the last of some effects is about objects, that "it" can mean. */
    private static function leavesSomething(array $effects): bool
    {
        $last = end($effects);

        return $last !== false && (($last['self'] ?? false) || $last['type'] !== 'later' && ($last['those'] ?? false) || ($last['did'] ?? null) === 'those' || ($last['entering'] ?? false) || ($last['enchanted'] ?? false) || ($last['sameTarget'] ?? false)
            || isset($last['target']) && ! preg_match('/^\??(?:player|opponent)/', $last['target'])
            // `Attach it to CARDNAME.`: still about the target before it.
            || ($last['sameTarget'] ?? false) && ! isset($last['with']) && self::isObjectTarget((string) (array_column($effects, 'target')[0] ?? 'player')) || in_array($last['type'], self::MAKERS, true)
            || $last['type'] === 'top' && in_array('battlefield', array_column($last['acts'], 'to'), true)
            || $last['type'] === 'optional_cost' && self::leavesSomething($last['then']));
    }

    /**
     * One sentence, as the effect `later`.
     *
     * @return array[]|null
     */
    private static function laterSentence(string $sentence): ?array
    {
        $sentence = rtrim($sentence, '.');
        // `At the beginning of your next main phase, add X {C}, where X is that spell's mana value.`: known now, for that spell is gone then; so is what was exiled this way.
        if (preg_match("/^(.+?) X (.+), where X is (that (?:spell|creature|card|permanent)'s .+|the amount of mana spent to cast that spell|the number of \\w+ exiled this way)$/", $sentence, $m)) {
            [$count, $later, $found] = [self::quantity($m[3]), self::laterSentence("{$m[1]} ".self::STAND_IN." {$m[2]}"), 0];

            return $count === null || $later === null || count($later) !== 1 || ($later = self::putBackX($later[0], $found)) === null || $found === 0 ? null : [$later + ['xIs' => $count]];
        }
        foreach (self::TIMES as $words => $when) {
            $does = match (true) {
                stripos($sentence, "{$words}, ") === 0 => ucfirst(substr($sentence, strlen($words) + 2)),
                str_ends_with($sentence, " {$words}") => substr($sentence, 0, -strlen($words) - 1),
                default => null,
            };
            // `Destroy target blocking creature at end of combat.`: the target is chosen now.
            if ($does !== null && str_contains($does, 'target') && ($aimed = self::laterToTarget(ucfirst($does))) !== null) {
                return [$aimed[0], ['type' => 'later', 'when' => $when, 'text' => ucfirst($does).'.', 'effects' => [$aimed[1]], 'those' => true]];
            }
            // Feral Encounter: `At the beginning of the next combat phase this turn, target creature you control deals damage …`: chosen then.
            if ($does !== null && str_contains($does, 'target') && stripos($sentence, $words) === 0 && ($aimed = self::sentenceEffects(ucfirst($does))) !== null && array_filter($aimed, fn (array $effect) => ! isset($effect['target'])) === []) {
                return [['type' => 'later', 'when' => $when, 'text' => ucfirst($does).'.', 'effects' => $aimed]];
            }
            if ($does !== null && ($found = self::laterBody(ucfirst($does))) !== null) {
                return [['type' => 'later', 'when' => $when, 'text' => ucfirst($does).'.'] + $found];
            }
        }

        return self::waitingAbility($sentence);
    }

    /**
     * What is done then to a target.
     *
     * @return array{0: array, 1: array}|null The target, as an effect that only chooses it, and what is done to it as if to CARDNAME.
     */
    private static function laterToTarget(string $does): ?array
    {
        $effects = self::effects("{$does}.");
        if ($effects === null || count($effects) !== 1 || ! isset($effects[0]['target']) || ! self::isObjectTarget($effects[0]['target'])
            || ! in_array($effects[0]['type'], ['destroy', 'exile', 'bounce', 'sacrifice', 'tap', 'untap'], true)) {
            return null;
        }

        return [['type' => 'chosen', 'target' => $effects[0]['target']], ['self' => true] + array_diff_key($effects[0], ['target' => true])];
    }

    /**
     * What is done then.
     *
     * @return array{effects: array[], self?: true, those?: true}|null
     */
    private static function laterBody(string $does): ?array
    {
        // `return that card to the battlefield if CARDNAME is still on the battlefield`: asked then, of the one with the ability.
        if (preg_match('/^(?:If (?:CARDNAME|THATONE) (?:is (?:still )?on the battlefield|(?<ring>isn\'t your Ring-bearer)), (?<then>.+)|(?<does>.+) if (?:CARDNAME|this one) is still on the battlefield)$/', $does, $m)) {
            $found = self::laterBody(ucfirst(($m['does'] ?? '').$m['then']));
            if ($found === null || array_column($found['effects'], 'ifCondition') !== []) {
                return null;
            }
            $found['effects'] = array_map(fn (array $effect) => $effect + ['ifCondition' => ($m['ring'] ?? '') === '' ? 'still there' : 'NOT ring_bearer'], $found['effects']);

            return $found;
        }
        $about = preg_match_all('/\b'.self::THOSE.'\b/i', $does, $found) > 0;
        // Esoteric Duplicator: `… create a token that's a copy of that artifact`, the one the event is about.
        if (str_contains($does, 'THATONE') && ! str_contains($does, 'CARDNAME') && ! $about) {
            $found = self::laterBody(str_replace('THATONE', 'CARDNAME', $does));

            return ($found['self'] ?? false) ? ['effects' => $found['effects'], 'entering' => true] : null;
        }
        // Rescue from the Underworld
        if (preg_match('/^(Return that card) and the sacrificed card (to the battlefield under your control)$/', $does, $m) && ($found = self::laterBody("{$m[1]} {$m[2]}")) !== null) {
            $found['effects'][] = ['type' => 'return_self', 'yours' => true, 'sacrificed' => 'one_is_#sacrificed,id'];

            return $found;
        }
        // Gift of Immortality: to what the sentence before has just returned.
        if ($does === 'Return CARDNAME to the battlefield attached to that creature') {
            return ['effects' => [['type' => 'return_self', 'self' => true, 'attachTo' => 'those']], 'self' => true];
        }
        // Said of two things at once, only a player would know which is which.
        if ($about && str_contains($does, 'CARDNAME') || str_contains($does, 'THATONE')) {
            return null;
        }
        $does = (string) preg_replace('/\b'.self::THOSE.'\b/', 'CARDNAME', $does);
        // `You may draw a card at the beginning of the next upkeep.`: asked then.
        $effects = preg_match('/^you may /i', $does) ? self::askedLater($does) : self::effects("{$does}.") ?? match ($does) {
            'Destroy CARDNAME' => [['type' => 'destroy', 'self' => true]],
            // Grinning Totem: what is still exiled then.
            "Put CARDNAME into its owner's graveyard" => [['type' => 'from_exile', 'of' => 'now {any}', 'to' => 'graveyard', 'self' => true]],
            default => null,
        };
        // Which one a target, a player or a payment is about is known only now, and "its" power only then.
        // `… sacrifice that token unless you pay an amount of {E} equal to its mana value`: that one does not change.
        $known = $about && ($effects[0]['type'] ?? null) === 'optional_cost' && ($effects[0]['xIs'] ?? null) === 'self mv' ? [array_diff_key($effects[0], ['xIs' => true])] : $effects;
        if ($effects === null || preg_match('/"(?:target|thatPlayer|entering|enchanted|sameTarget|toController)"|"type":"(?:later|reflexive)"|\bself (?:power|toughness|mv)|that_much|sacrificed/', (string) json_encode($known))) {
            return null;
        }
        $self = array_filter($effects, fn (array $effect) => $effect['self'] ?? $effect['then'][0]['self'] ?? $effect['else'][0]['self'] ?? false) !== [];

        return $about && ! $self ? null : ['effects' => $effects] + ($about ? ['those' => true] : ($self ? ['self' => true] : []));
    }

    /**
     * One thing a player may do then.
     *
     * @return array[]|null
     */
    private static function askedLater(string $does): ?array
    {
        $then = self::effects(ucfirst(substr($does, strlen('you may '))).'.');

        return $then === null || count($then) !== 1 || in_array($then[0]['type'], ['optional_cost', 'pay'], true) ? null
            : [['type' => 'optional_cost', 'text' => str_replace('CARDNAME', 'it', $does), 'mana' => '', 'items' => [], 'then' => $then]];
    }

    /** `Return CARDNAME to the battlefield tapped under its owner's control with a +1/+1 counter on it`, `Return CARDNAME to its owner's hand`. */
    private static function returned(string $does): ?array
    {
        if (preg_match("/^return CARDNAME to (?:its owner's hand|their owners?'s? hands?|your hand)$/i", $does)) {
            return ['type' => 'bounce', 'self' => true];
        }
        // `… transformed under your control attached to target opponent`: said the other way around.
        $does = (string) preg_replace("/^(return CARDNAME to the battlefield[^.]*?)( under (?:its owner's|your) control)( attached to (?:that creature|target [^.]+))$/i", '$1$3$2', $does);
        $does = (string) preg_replace("/^(return CARDNAME to the battlefield)( under (?:its owner's|your) control)( tapped(?: and attacking)?)$/i", '$1$3$2', $does);
        if (! preg_match("/^return CARDNAME to the battlefield(?<tapped> tapped)?(?<attacking>(?: and)? attacking)?(?<turned>(?: and)? transformed)?(?<down> face down)?(?: attached to (?<host>that creature|target [^.]+?|an? [^.]+?))?(?: under (?<whose>its owner's|their owners?'s?|your) control)?(?: with (?<counters>.+ counters?) on (?:it|CARDNAME))?$/i", $does, $m)) {
            return null;
        }
        $counters = ($m['counters'] ?? '') === '' ? [] : self::counterList($m['counters']);
        // `… attached to target creature you control`: whatever could be destroyed there; `that creature` is what a trigger is about.
        $host = match ($m['host'] ?? '') {
            '' => [],
            // The back of a card can be a Curse.
            'target opponent', 'target player' => ['attachTo' => 'target', 'target' => substr($m['host'], 7)],
            'that creature' => ['attachTo' => 'that'],
            default => isset(($aimed = self::sentenceEffects("Destroy {$m['host']}") ?? [])[0]['target']) && count($aimed) === 1 ? ['attachTo' => 'target', 'target' => $aimed[0]['target']]
                // `… attached to a creature you control`: chosen as it returns.
                : (preg_match('/^an? (.+)$/', $m['host'], $any) && ($which = self::whichPermanents($any[1])) !== null ? ['attachTo' => 'target', 'among' => $which] : null),
        };
        if ($counters === null || $host === null || array_filter($counters, fn (array $kind) => ! is_int($kind[0])) !== []) {
            return null;
        }

        return ['type' => 'return_self', 'self' => true] + $host + (($m['tapped'] ?? '') !== '' ? ['tapped' => true] : []) + (($m['attacking'] ?? '') !== '' ? ['attacking' => true] : []) + (($m['turned'] ?? '') !== '' ? ['transformed' => true] : []) + (($m['down'] ?? '') !== '' ? ['down' => 'face down'] : [])
            + (($m['whose'] ?? '') === 'your' ? ['yours' => true] : []) + ($counters === [] ? [] : ['counters' => array_column($counters, 0, 1)]);
    }

    /** `Choose target creature.`: what comes after says what for. */
    private static function chooses(string $s): ?array
    {
        if (preg_match('/^choose (.+)$/i', $s, $m) && ($kind = self::spellOrPermanent($m[1])) !== null) {
            return ['type' => 'chosen', 'target' => $kind];
        }
        // Whom it is about, whatever comes of it.
        if (preg_match('/^choose target (player|opponent)$/i', $s, $m)) {
            return ['type' => 'chosen', 'target' => strtolower($m[1])];
        }
        // Any effect with that target says which one it is.
        $found = preg_match('/^choose ((?:up to one )?(?:another |other )?target [^.,]+)$/i', $s, $m) ? self::effects("Untap {$m[1]}.") : null;

        return $found === null || count($found) !== 1 || array_keys($found[0]) !== ['type', 'target'] ? null : ['type' => 'chosen', 'target' => $found[0]['target']];
    }

    /**
     * `Whenever a creature dies this turn, …`, `When that creature dies this
     * turn, …`, `When you next cast an instant or sorcery spell this turn, …`,
     * `Until end of turn, whenever …`: an ability that waits until then.
     */
    private static function waitingAbility(string $sentence): ?array
    {
        // `Until your next turn, whenever a creature attacks you, …`
        $lasts = null;
        if (preg_match('/^Until (?:your next turn|the end of your next turn), (?=whenever )/i', $sentence, $m)) {
            [$lasts, $sentence] = [stripos($m[0], 'the end of') === false ? 'next turn' : 'end of next turn', 'Until end of turn, '.substr($sentence, strlen($m[0]))];
        }
        if (! preg_match('/^(?<until>Until end of turn, )?(?<when>when(?:ever)?) (?<rest>.+)$/is', $sentence, $m)) {
            return null;
        }
        // `When you next cast an instant or sorcery spell or activate a loyalty ability this turn, …`: whichever comes first.
        if (preg_match('/^you next (?<one>cast [^,.]+? spell),? or (?<other>activate [^,.]+?) this turn, (?<does>.+)$/s', $m['rest'], $two) && $m['when'] === 'When' && $m['until'] === '') {
            $pair = array_map(fn (string $event) => self::waitingAbility("When you next {$event} this turn, {$two['does']}"), [$two['one'], $two['other']]);

            return count($pair[0] ?? []) !== 1 || count($pair[1] ?? []) !== 1 ? null : [['pair' => 1] + $pair[0][0], ['pair' => 2] + $pair[1][0]];
        }
        for ($at = strpos($m['rest'], ', '); $at !== false; $at = strpos($m['rest'], ', ', $at + 1)) {
            [$event, $does] = [substr($m['rest'], 0, $at), substr($m['rest'], $at + 2)];
            // Ogre Geargrabber: `When you lose control of that Equipment, …`
            $event = (string) preg_replace('/^you lose control of (?:it|that (?:Equipment|creature|permanent|artifact|Zz[a-z]))$/', 'that creature leaves your control', $event);
            // `Create a 5/5 token. When that token dies, …`: whenever that will be.
            if ($m['until'] === '' && ! str_ends_with($event, ' this turn')) {
                if (! preg_match('/^that (?:token|creature) (?:dies|leaves the battlefield|leaves your control)$/', $event)) {
                    continue;
                }
                $lasts = 'always';
            }
            $event = (string) preg_replace('/ this turn$/', '', $event);
            $once = strcasecmp($m['when'], 'when') === 0;
            // `When you next cast a Lesson spell this turn, copy it and you may choose new targets for the copy.`
            $does = (string) preg_replace('/^copy (?:it|that spell) and you may choose new targets for the copy$/', 'copy that spell. You may choose new targets for the copy', $does);
            $event = (string) preg_replace(['/^you next /', '/^you cast your next /'], ['you ', 'you cast an '], $event, count: $next);
            if (! $once && $next > 0) {
                return null;
            }
            // `When you next attack this turn, …`: with the first of them.
            $event = $once && $event === 'you attack' ? 'a creature you control attacks' : $event;
            $event = $event === 'you attack' ? 'one or more creatures you control attack' : $event;
            // `When target creature dies this turn, …`: chosen now.
            $aimed = [];
            if (preg_match('/^(target .+?) (dies|is put into (?:a|your) graveyard|deals|attacks|blocks|becomes) ?(.*)$/', $event, $it)) {
                if (($aimed = self::effects('Choose '.(string) preg_replace('/^target (.+) other than CARDNAME$/', 'another target $1', $it[1]).'.')) === null) {
                    continue;
                }
                $event = "that creature {$it[2]}".($it[3] === '' ? '' : " {$it[3]}");
            }
            // Jaya, Fiery Negotiator: `Choose target creature. Whenever you attack this turn, CARDNAME deals damage to that creature.`: what is done to a target, about the one before.
            if ($aimed === [] && preg_match('/^you attack\b/', $m['rest']) && preg_match('/\bthat creature\b/', $does) && ! str_contains($does, 'target ')) {
                $found = self::waitingAbility(str_replace(['that creature', 'you attack this turn'], ['target creature', 'you attack with one or more creatures this turn'], $sentence));
                $aims = array_column($found[0]['ability']['effects'] ?? [], 'target');
                if ($found === null || count($found) !== 1 || $aims !== ['creature'] || isset($found[0]['those'])) {
                    return null;
                }
                $found[0]['ability']['effects'] = array_map(fn (array $effect) => isset($effect['target']) ? ['ofThose' => true] + array_diff_key($effect, ['target' => true]) : $effect, $found[0]['ability']['effects']);
                $found[0]['text'] = $found[0]['ability']['text'] = ucfirst($sentence).'.';

                return [['those' => true] + $found[0]];
            }
            // Said of the creature it is about as of the one an Aura is on, which is then the one the effect was done to.
            $about = false;
            if (preg_match('/^(?:it|that (?:creature|permanent|token)|an? creature dealt damage this way) (.+)$/', $event, $it)) {
                [$about, $event] = [true, "enchanted creature {$it[1]}"];
            }
            // `Whenever a creature dealt damage by that creature dies this turn, …`: whatever became of the one that hurt it.
            $hurt = str_replace('dealt damage by that creature', 'dealt damage by enchanted creature this turn', $event, $byIt);
            $event = $byIt === 0 ? $event : $hurt;
            // Until the turn is over, only its player's creatures attack.
            $event = $lasts === null ? (string) preg_replace('/^(one or more (?:nontoken )?creatures) attack$/', '$1 you control attack', $event) : $event;
            // `… create that many 1/1 white Soldier creature tokens that are tapped and attacking`: as many as attack.
            $does = preg_match('/^one or more (.*creatures you control) attack$/', $event, $of) ? (string) preg_replace('/^(create) that many ([^.]+)$/', "$1 X $2, where X is the number of attacking {$of[1]}", $does) : $does;
            [$event, $does] = explode(', ', substr(self::whatAttacks("Whenever {$event}, {$does}"), 9), 2);
            $orTo = self::alsoTo("Whenever {$event}, ");
            $event = (string) preg_replace(['/^(.+ attacks you) or a planeswalker you control$/', '/^(.+ deals combat damage to a player) or planeswalker$/'], '$1', $event);
            $result = ['triggered' => [], 'keywords' => [], 'kicker' => null, 'altCosts' => [], 'unsupported' => []];
            $telling = self::$telling;
            self::$telling = true;
            try {
                // `…, it deals that much damage to each player.`: dealt by the creature it is about.
                $read = $about && self::dealtByAnother("Whenever {$event}, {$does}.", $result) && ($result['triggered'][0]['is'] ?? null) === 'attached';
                $result = $read ? $result : ['triggered' => []] + $result;
                $read = $read || self::happening("Whenever {$event}, {$does}.", $result);
            } finally {
                self::$telling = $telling;
            }
            if (! $read || count($result['triggered']) !== 1) {
                continue;
            }
            $ability = array_diff_key($result['triggered'][0], ['text' => true]);
            $ability['text'] = ucfirst($m['when'])." {$m['rest']}.";
            $ability += $orTo === [] ? [] : ['orTo' => $orTo];
            if ($about) {
                if (($ability['is'] ?? null) !== 'attached') {
                    return null;
                }
                $ability['is'] = 'those';
            }
            if ($byIt > 0) {
                if ($about || ! str_contains((string) ($ability['kind'] ?? ''), 'victim:host')) {
                    return null;
                }
                [$about, $ability['kind']] = [true, str_replace('victim:host', 'victim:=those', $ability['kind'])];
            }

            return [...$aimed, ['type' => 'later', 'when' => 'waiting', 'text' => $ability['text'], 'ability' => $ability] + ($lasts === null ? [] : ['lasts' => $lasts]) + ($once ? ['once' => true] : []) + ($about ? ['those' => true] : [])];
        }

        return null;
    }
}
