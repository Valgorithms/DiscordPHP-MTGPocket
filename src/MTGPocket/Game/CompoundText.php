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
 * Reads a sentence that does several things: `Target player loses 3 life and
 * mills three cards`, `CARDNAME deals 2 damage to target creature and 2
 * damage to that creature's controller`, `Mill four cards, then you may …`.
 *
 * It is written as the sentences it stands for, `Target player loses 3 life.
 * That player mills three cards.`, which are then read like any others. So
 * nothing here knows an effect; it only knows who the second part is about.
 *
 * @since 0.8.0
 */
trait CompoundText
{
    /** `Discard any number of cards`: more than a hand holds. */
    private const int ANY_NUMBER = 99;

    /** What a player does, after `target player …, `. */
    private const string PLAYER_DOES = '(?:adds|chooses|creates|discards|draws|exiles|gains|gets|loses|mills|puts|returns|reveals|sacrifices|scries|searches|shuffles|skips|surveils|taps|untaps|can\'t)';

    /** What an object does, after `target creature …, `. */
    private const string OBJECT_DOES = '(?:attacks|becomes|blocks|can|can\'t|connives|deals|doesn\'t|explores|fights|gains|gets|has|is|loses|must|phases)';

    /** What says when or whether the whole sentence happens: only a reader that keeps it may look further. */
    private const string HOLDS_FOR_ALL = '/^(?:if|otherwise|when|whenever|at|as|for|unless|during|after|the next|choose|you may|each time|the first|while)\b|\binstead\b|\bwhere X is\b/i';

    /**
     * The sentence as several, in each way it can be taken apart.
     *
     * @param string $sentence Without its period.
     *
     * @return string[]
     */
    private static function takenApart(string $sentence): array
    {
        $sentence = (string) preg_replace('/^Then (?=\w)/', '', $sentence);
        $during = '';
        if (preg_match('/^((?:until end of turn|until your next turn|this turn), )(.+)$/i', $sentence, $m)) {
            [, $during, $sentence] = $m;
        }
        if (preg_match(self::HOLDS_FOR_ALL, $sentence)) {
            return [];
        }
        $ways = [];
        // `Return CARDNAME and target land card from your graveyard to the battlefield`: where to is said of both.
        if (preg_match("/^(?<does>return|put) (?<one>(?!.* (?:to|on|into) )\S.*?) and (?<other>(?:each|all|target|the|another) .+?) (?<where>(?:to|on|into) (?:(?:their|its) owners?'s? (?:hands?|library|libraries)|(?:top|the bottom) of (?:their|its) owners?'s? librar(?:y|ies)|the battlefield)\b.*)$/i", $sentence, $m)) {
            $from = $m['one'] === 'CARDNAME' && preg_match('/ from your graveyard$/', $m['other']) ? ' from your graveyard' : '';
            $its = (string) preg_replace(["/^((?:to|on|into)(?: (?:top|the bottom) of)?) their owners' /", '/\bhands\b/', '/\blibraries\b/', '/, then those players shuffle$/'], ["$1 its owner's ", 'hand', 'library', ''], $m['where']);
            $ways[] = "{$m['does']} {$m['one']}{$from} {$its}. {$m['does']} {$m['other']} {$m['where']}";
        }
        preg_match_all('/,? (?:and then|then|and) |, /', $sentence, $joints, PREG_OFFSET_CAPTURE);
        foreach ($joints[0] as [$joint, $at]) {
            $first = substr($sentence, 0, $at);
            $second = substr($sentence, $at + strlen($joint));
            $then = str_contains($joint, 'then');
            if (substr_count($first, '"') % 2 === 1
                // `You may A and B` is one choice, and `A if C and D` one condition.
                || preg_match('/\b(?:may|if|unless|whenever)\b/i', $first)
                // `A and B unless …` would not say how much waits.
                || ! $then && preg_match('/^[^"]* (?:if|unless|for each) /', $second)
                // A comma joins only in a list: `A, B, and C`.
                || $joint === ', ' && ! preg_match('/, (?:and |then |and then )/', $second)) {
                continue;
            }
            foreach (self::secondParts($first, $second) as $said) {
                $ways[] = $during.($during === '' ? ucfirst($first) : $first).'. '.$during.($during === '' ? ucfirst($said) : $said);
            }
        }

        return array_values(array_unique($ways));
    }

    /**
     * The second part of a sentence as one of its own, with whom it is about.
     *
     * @return string[]
     */
    private static function secondParts(string $first, string $second): array
    {
        $second = self::thatManyDone($second, $first) ?? $second;
        // `Untap CARDNAME and remove it from combat`
        if (preg_match('/^\w+ CARDNAME$/', $first)) {
            $second = (string) preg_replace('/^remove it (?=from combat$)/', 'remove CARDNAME ', $second);
        }
        // `Exile CARDNAME and target permanent`, `destroy it and all creatures it blocked`: the same is done to both.
        if (preg_match('/^(destroy|exile|tap|untap|sacrifice|goad) \S/i', $first, $m) && preg_match('/^(?:each|all|(?:up to one |another )?(?:other )?target|CARDNAME|it|that creature)\b/', $second)) {
            return [$second, "{$m[1]} {$second}"];
        }
        // `Draw cards equal to the sacrificed creature's power, then gain life equal to its toughness`.
        if (preg_match("/ (the sacrificed \\w+'s) (?:power|toughness|mana value)$/", $first, $m)) {
            $second = (string) preg_replace('/\bits (?=power|toughness|mana value)/', "{$m[1]} ", $second);
        }
        // `CARDNAME deals 2 damage to target creature and 2 damage to you`.
        if (preg_match('/^((?:.+ )?(?:CARDNAME|it|he|she) deals? )\w+ damage /i', $first, $m) && preg_match('/^\w+ damage /', $second)) {
            return [$m[1].$second];
        }
        // `CARDNAME deals 3 damage to each creature and each planeswalker`.
        if (preg_match('/^(CARDNAME deals? )(?:.* )?(\w+ damage to )(?!.* damage )/', $first, $m) && preg_match('/^(?:each|you|target|up to one) (?!.* (?:gets?|gains?|loses?|draws?|discards?) )/', $second)) {
            return [$m[1].$m[2].$second];
        }
        if (preg_match('/^(?<who>.+?) '.self::PLAYER_DOES.' /', $first, $m) && preg_match('/^'.self::PLAYER_DOES.' /', $second)) {
            if (preg_match('/^(?:that player|each (?:other )?(?:player|opponent)|each of .+|defending player|enchanted player|its controller|the \w+ player)$/i', $m['who'])) {
                return ["{$m['who']} {$second}"];
            }
            if (preg_match('/^target (?:player|opponent)$/i', $m['who'])) {
                return ["That player {$second}"];
            }
            if (preg_match("/^target .+'s (controller|owner)$/i", $m['who'], $whose)) {
                return ["Its {$whose[1]} {$second}"];
            }
        }
        if (preg_match('/^(?<who>.+?) '.self::OBJECT_DOES.'(?: |$)/', $first, $m) && preg_match('/^'.self::OBJECT_DOES.'(?: |$)/', $second)) {
            if (preg_match('/^(?:CARDNAME|it|that (?:creature|permanent|land|token)|(?:enchanted|equipped) \w+)$/i', $m['who'])) {
                return ["{$m['who']} {$second}"];
            }
            if (preg_match('/^(?:another |up to one (?:other )?)?target (?!player|opponent)[^,]+$/i', $m['who'])) {
                return ["That creature {$second}", "It {$second}"];
            }
        }
        // `You draw a card and lose 1 life`, or a clause with its own subject or none.
        return preg_match('/^you /i', $first) && ! preg_match('/^(?:you|it|they|that|each|target|CARDNAME) /i', $second) ? ["You {$second}", $second] : (preg_match('/^you (?!may|and|control)/', $second) ? [$second, substr($second, 4)] : [$second]);
    }

    /**
     * A sentence that does several things as the effects of each.
     *
     * @return array[]|null
     */
    private static function compoundEffects(string $sentence): ?array
    {
        // `Sacrifice all lands you control`: those `Destroy all …` would name, of one's own.
        if (preg_match('/^sacrifice ((?:all|each) [^,]+)$/i', $sentence, $m)) {
            $found = self::sentenceEffects("Destroy {$m[1]}") ?? [];

            return count($found) !== 1 || $found[0]['type'] !== 'destroy' || ! isset($found[0]['all']) ? null : [['type' => 'sacrifice'] + $found[0]];
        }
        // `Choose target creature you control and target creature you don't control`, `Choose two target creatures`: aimed at, for what follows.
        if (preg_match('/^choose (?<one>target [^,.]+?) and (?<other>(?:another )?target [^,.]+)$/i', $sentence, $m)) {
            $chosen = [...self::sentenceEffects("Choose {$m['one']}") ?? [], ...self::sentenceEffects('Choose '.str_replace('another ', '', $m['other'])) ?? []];

            return array_column($chosen, 'type') !== ['chosen', 'chosen'] ? null : (str_starts_with($m['other'], 'another ') ? self::allDifferent($chosen) : $chosen);
        }
        if (preg_match('/^choose (?<n>two|three|four) (?<what>(?:other )?target [^,.]+)$/i', $sentence, $m)) {
            $chosen = self::sentenceEffects("Choose up to {$m['n']} {$m['what']}");

            return $chosen === null ? null : array_map(fn (array $effect) => ['target' => ltrim($effect['target'], '?')] + $effect, $chosen);
        }
        // `Target creature you control deals damage equal to its power to another target creature`; see FightText.
        if (($fought = self::fights($sentence)) !== null) {
            return $fought;
        }
        foreach (self::takenApart($sentence) as $text) {
            if (($effects = self::effects("{$text}.")) !== null && ! self::losesTrack($text, $effects)) {
                return $effects;
            }
        }

        return null;
    }

    /**
     * What a sentence does to the player an earlier target is, or whose it
     * is: `That player discards a card`, `Its controller loses 2 life`. It is
     * read as if that player were a target, and each effect says who it is
     * with `theirs`: `player`, `controller` or `owner`. {@see Game::toWhom()}
     * puts the player there.
     *
     * @param string  $sentence
     * @param array[] $effects What came before.
     * @param string  $before  The sentence before.
     *
     * @return array[]|null
     */
    private static function aboutTheirPlayer(string $sentence, array $effects, string $before): ?array
    {
        // `Choose target artifact. Its owner shuffles it into their library.`: what was aimed at, not who.
        if (preg_match('/^(?:its|that \w+\'s) owner shuffles it into their library$/i', $sentence)) {
            return array_filter($effects, fn (array $effect) => isset($effect['target'])) === [] ? null : [['type' => 'shuffle_in', 'sameTarget' => true]];
        }
        // `Its controller mills cards equal to that creature's power.`, `…, where X is the spell's mana value`: of the target, not of the player.
        if (preg_match("/\\b(?:controller|owner)\\b/", $sentence)) {
            $about = "(?:its|that \\w+'s|the (?:creature|spell|permanent)'s) (power|toughness|mana value)\\b(?! card)";
            $sentence = (string) preg_replace_callback("/(?<=equal to |where X is )(?:twice |half )?{$about}(?: plus {$about})?/", fn (array $m) => preg_replace("/{$about}/", "PRIOR's $1", $m[0]), $sentence);
        }
        // `CARDNAME deals 3 damage to that creature's controller`: said last, not first.
        $sentence = (string) preg_replace("/^(CARDNAME deals damage) to (that player|(?:its|that \\w+'s) (?:controller|owner))( equal to (?!.*\\b(?:its?|that|their|those)\\b).+)$/", '$1$3 to $2', $sentence);
        if (preg_match("/^(?<does>CARDNAME deals (?:\\w+ damage|damage equal to (?!.*\\b(?:its?|that|their|those)\\b.* to )[^.]+?) to )(?<who>that player(?: or that planeswalker's controller)?|(?:its|that \\w+'s) (?:controller|owner))$/i", $sentence, $m)) {
            $told = self::aboutTheirPlayer("{$m['who']} loses 1 life", $effects, $before);
            $found = $told === null ? null : self::sentenceEffects("{$m['does']}target player");

            return $found === null || count($found) !== 1 ? null : [['sameTarget' => true, 'theirs' => $told[0]['theirs']] + array_diff_key($found[0], ['target' => true])];
        }
        if (! preg_match("/^(?:Then )?(?<doing>doing )?(?<who>that player or that planeswalker's controller|that player|they|(?:its|their|that \\w+'s) (?<whose>controller|owner)) (?<does>.+)$/i", $sentence, $m)) {
            return null;
        }
        $aimed = array_values(array_filter($effects, fn (array $effect) => isset($effect['target'])));
        $last = $aimed[array_key_last($aimed) ?? -1] ?? null;
        if ($last === null || count(array_filter($aimed, fn (array $effect) => isset($effect['distinctTargets']))) > 0) {
            return null;
        }
        $isPlayer = in_array(ltrim($last['target'], '?'), ['player', 'opponent', 'player_or_planeswalker', 'permanent_or_player', 'opponent_or_planeswalker', 'player_or_battle', 'opponent_or_battle', 'opponent_or_theirs'], true);
        $whose = match (true) {
            ($m['whose'] ?? '') !== '' => $isPlayer || in_array(ltrim($last['target'], '?'), ['any', 'any_other'], true) ? null : $m['whose'],
            $isPlayer => 'player',
            // `Exile target permanent an opponent controls. That player …`
            preg_match("/\\btarget [^.]*\\b(?:an opponent controls|you don't control)\\b/", $before) === 1 && strtolower($m['who']) === 'that player' && ! preg_match("/\\bowner's\\b/", $before) => 'controller',
            // `Put target creature card from an opponent's graveyard onto the battlefield under your control. Then that player …`
            preg_match("/\\btarget [^.]*\\bcard[^.]* from an opponent's graveyard\\b/", $before) === 1 && strtolower($m['who']) !== 'they' => 'owner',
            // `Return target permanent to its owner's hand. That player …`
            preg_match("/\\bits owner's\\b|\\bthe owner of target /i", $before) === 1 && strtolower($m['who']) !== 'they' => 'owner',
            default => null,
        };
        $does = strtolower($m['who']) === 'they' ? (string) preg_replace('/^(draw|discard|lose|gain|mill|sacrifice|create|shuffle|reveal|scry|get)(?= )/', '$1s', $m['does']) : $m['does'];
        $does = self::thatManyDone($does, $before) ?? $does;
        // What else it is about would be the player, too.
        if ($whose === null || preg_match('/\\b(?:it|its|that(?! (?:died|entered|attacked)\\b)|those|them)\\b/', $does) || ($found = self::sentenceEffects((($m['doing'] ?? '') === '' ? 'Target' : 'Doing target')." player {$does}")) === null) {
            return null;
        }
        foreach ($found as $i => $effect) {
            if (isset($effect['target']) || ($effect['sameTarget'] ?? false)) {
                // Only who does it changes here, not what does.
                if (($effect['target'] ?? 'player') !== 'player' || isset($effect['to']) && $effect['type'] !== 'find' || $effect['type'] === 'optional_cost') {
                    return null;
                }
                $found[$i] = ['sameTarget' => true, 'theirs' => $whose] + array_diff_key($effect, ['target' => true]);
            }
        }

        return $found;
    }

    /**
     * Damage that is dealt by each of several creatures: `Each creature you
     * control deals 1 damage to that creature`, `Each Dragon you control deals
     * power damage to target player`, as {@see lines()} says its own power. The damage effect it would
     * be for CARDNAME, with `dealers` for who deals it, and `byPower` when
     * each deals as much as its power.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function byEachOfThem(string $sentence): ?array
    {
        if (! preg_match('/^each (?<other>other )?(?<who>.+?) deals (?<n>\w+) damage to (?<whom>.+)$/i', $sentence, $m) || ($who = ObjectText::read($m['who'], true)) === null
            || ($whose = ['' => '', ' you control' => '&you', ' an opponent controls' => '&opp'][$who['rest']] ?? null) === null || $who['noun'] !== '') {
            return null;
        }
        // `each Aura attached to a creature deals 2 damage to the creature it's attached to`
        $host = $m['whom'] === "the creature it's attached to";
        $itself = $m['whom'] === 'itself' || $host;
        $found = self::sentenceEffects('CARDNAME deals '.($m['n'] === 'power' ? 'one' : $m['n']).' damage to '.($itself ? 'each opponent' : $m['whom']));
        if ($found === null || count($found) !== 1 || $found[0]['type'] !== 'damage' || ! is_int($found[0]['amount'] ?? null)) {
            return null;
        }

        return [['dealers' => '{'.$who['selector'].$whose.($m['other'] !== '' ? '&other' : '').'}'] + ($m['n'] === 'power' ? ['byPower' => true] : []) + ($itself ? ['each' => $host ? 'its host' : 'itself'] : []) + $found[0]];
    }

    /**
     * `Discard your hand, then draw that many cards`, with the count said in
     * full: `draw X cards, where X is the number of cards discarded this way`.
     *
     * @param string $sentence
     * @param string $before   What was done before.
     *
     * @return string|null
     */
    private static function thatManyDone(string $sentence, string $before): ?string
    {
        if (! preg_match('/^(?<does>.*\bthat many\b.*?)(?: (?<more>plus|minus) (?<n>one|two))?$/', $sentence, $m)
            // Of each player it would be another number.
            || ! preg_match('/^(?!each )(?:.* )?(?<deed>discard|mill|sacrifice|destroy|exile|return|tap|shuffle|put(?=[^.]* (?:top|bottom) of (?:your|their) library))s? /i', $before, $done)) {
            return null;
        }
        [$what, $deed] = ['discard' => ['cards', 'discarded'], 'mill' => ['cards', 'milled'], 'sacrifice' => ['permanents', 'sacrificed'], 'destroy' => ['permanents', 'destroyed'],
            'exile' => ['cards', 'exiled'], 'return' => ['permanents', 'returned'], 'tap' => ['permanents', 'tapped'], 'shuffle' => ['cards', 'shuffled into your library'], 'put' => ['cards', 'put into your library']][strtolower($done['deed'])];
        $count = "the number of {$what} {$deed} this way";

        return preg_replace('/\bthat many\b/', 'X', $m['does'], 1).', where X is '.match ($m['more'] ?? '') {
            '' => $count,
            'plus' => self::amount($m['n'])." plus {$count}",
            default => "{$count} minus {$m['n']}",
        };
    }

    /**
     * Makes `another target creature` someone else than the targets before
     * it: they are chosen as those of one clause are.
     *
     * @param array[] $effects
     *
     * @return array[]
     */
    private static function allDifferent(array $effects): array
    {
        $aimed = array_keys(array_filter($effects, fn (array $effect) => isset($effect['target'])));
        if (count($aimed) > 1 && is_int($effects[$aimed[0]]['distinctTargets'] ?? 1)) {
            foreach ($aimed as $at) {
                unset($effects[$at]['distinctTargets']);
            }
            $effects[$aimed[0]]['distinctTargets'] = count($aimed);
        }

        return $effects;
    }

    /**
     * `Another target creature gets -2/-0 …`, after a target before it: not that one.
     *
     * @param string  $sentence
     * @param array[] $before   What came before it.
     * @param array[] $effects  With what it says.
     *
     * @return array[]
     */
    private static function notTheSame(string $sentence, array $before, array $effects): array
    {
        return preg_match('/^(.*?)\b(?:another|(?:any )?other) targets?\b/i', $sentence, $m) === 1 && (str_contains($m[1], 'target') || array_column($before, 'target') !== []) ? self::allDifferent($effects) : $effects;
    }

    /**
     * `Create X … tokens. … destroy all other creatures.`, `Choose target
     * creature, then airbend all other creatures.`: than those of the
     * sentence before, and not only than the source.
     *
     * @param string  $sentence
     * @param array[] $before   What came before it.
     * @param array[] $found    What it says.
     *
     * @return array[]
     */
    private static function sparing(string $sentence, array $before, array $found): array
    {
        $last = $before[array_key_last($before) ?? -1] ?? null;
        if ($last === null || ! isset($last['target']) && ! in_array($last['type'], self::MADE, true) || preg_match('/\b(?:destroy|exile|airbend|tap|return) all other |\bCARDNAME deals \w+ damage to each other /i', $sentence) !== 1) {
            return $found;
        }
        $kept = Selector::counted('one_is', 'stays');

        return array_map(function (array $effect) use ($kept): array {
            foreach (['all' => '', 'did' => 'all '] as $key => $prefix) {
                $which = $effect[$key] ?? '';
                if ($which === 'all other creatures') {
                    $effect[$key] = "creature&other&not:{$kept}";
                } elseif (is_string($which) && preg_match("/^{$prefix}.*&other\\b/", $which)) {
                    $effect[$key] = "{$which}&not:{$kept}";
                }
            }

            return $effect;
        }, $found);
    }

    /**
     * A line of a spell as an ability would be read, when its sentences say
     * something only together.
     *
     * @param string   $line
     * @param string[] $sentences
     *
     * @return array[]|null
     */
    private static function wholeSpell(string $line, array $sentences): ?array
    {
        // In an ability `it` can be the card itself; in a spell it is what was just said.
        if (count($sentences) < 2 && ! preg_match('/\bchooses? .+(?:, then| and) /i', $line) || preg_match('/(?:^|\. |\band )(?:it|he|she) deals (?!damage equal to (?:twice )?its power to )/i', $line)) {
            return null;
        }
        $effects = self::effects($line);

        // A spell is no longer there to do anything later.
        return $effects === null || self::losesTrack($line, $effects) || array_filter($effects, fn (array $effect) => $effect['type'] === 'later' && ($effect['self'] ?? false)) !== [] ? null : $effects;
    }

    /**
     * Whether `it` in the second part was taken for the card itself, though
     * the first part is about something else, or for a target there is none of.
     *
     * @param string  $text    Several sentences.
     * @param array[] $effects What they were read as.
     *
     * @return bool
     */
    private static function losesTrack(string $text, array $effects): bool
    {
        foreach ($effects as $effect) {
            if (isset($effect['target'])) {
                break;
            }
            // About a target there is none of.
            if ($effect['sameTarget'] ?? false) {
                return true;
            }
        }

        return ! str_contains($text, 'CARDNAME') && array_filter($effects, fn (array $effect) => ($effect['self'] ?? false) || ($effect['selfFight'] ?? false) || in_array($effect['amount'] ?? null, ['self_power', 'self_toughness'], true)) !== [];
    }
}
