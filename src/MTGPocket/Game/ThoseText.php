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
 * Reads a sentence about what the one before it was done to, when that is
 * more than one target: `Those creatures gain trample until end of turn`,
 * `Put a +1/+1 counter on each of them`, `That token gets +7/+0 …`.
 *
 * It is read as said of the one target of a spell, and done for each of them
 * as the effect `each_done`: `those` is what the last step made, moved or was
 * aimed at ({@see Game::handledLast()}), `group` all of what it was done to
 * at once ({@see Game::doneToGroup()}).
 *
 * @since 0.8.0
 */
trait ThoseText
{
    /** What the engine writes down each object of, when it does it to a group. */
    private const array GROUPED = ['pump', 'counters', 'tap', 'untap', 'control', 'exchange'];

    /** What puts something onto the battlefield without aiming at a permanent. */
    private const array MADE = ['token', 'copy_token', 'reanimate', 'from_hand', 'from_exile', 'populate'];

    /** Several things, as a sentence says them. */
    private const string EACH_OF_THEM = '(?:each of )?(?:them|those (?:other )?(?:creatures|tokens|permanents|artifacts|lands|[A-Z][a-z]+s))';

    /**
     * @param string  $sentence
     * @param array[] $effects  What came before.
     *
     * @return array[]|null What follows it.
     */
    private static function aboutThose(string $sentence, array $effects): ?array
    {
        // `If there are two or more instant and/or sorcery cards in your graveyard, untap each land put onto the battlefield this way.`
        if (preg_match('/^(?:Spell mastery — )?If (?<if>[^,]+), (?<does>.+ this way)$/', $sentence, $m) && ! preg_match('/\b(?:it|they|them|that|those|this way)\b/', $m['if'])) {
            $if = self::condition($m['if']);
            $done = $if === null ? null : self::aboutThose(ucfirst($m['does']), $effects);

            return $done === null ? null : array_map(fn (array $effect) => $effect + ['ifCondition' => $if], $done);
        }
        // `Untap all Forests put onto the battlefield this way.`
        if (preg_match('/^(?<does>Tap|Untap|Put .+ counters? on) (?:all|each) (?:of the )?(?<what>\w+(?: \w+)?) (?:put|returned) onto the battlefield this way$/', str_replace('returned to the', 'returned onto the', $sentence), $m)) {
            $found = ObjectText::read($m['what']);

            return $found === null || $found['rest'] !== '' || $found['noun'] !== '' || $effects === [] || ($does = self::doneToOne("{$m['does']} that creature")) === null ? null
                : [['type' => 'each_done', 'did' => "those {$found['selector']}", 'effects' => $does]];
        }
        // `Destroy any of them that are Walls.`
        if (preg_match('/^(?<does>Destroy|Exile|Tap|Untap) (?:any|each) of (?:them|those \w+) that(?:\'s an?| are) (?<what>[^,]+)$/', $sentence, $m) && ($did = self::doneToThose($effects)) !== null) {
            return ($what = self::whatFits($m['what'])) === null ? null : [['type' => 'each_done', 'did' => "{$did} {$what}", 'effects' => self::doneToOne("{$m['does']} that creature")]];
        }
        // `Put X +1/+1 counters on each of them, where X is …`, `… and you gain X life`: the rest of it on its own.
        if (preg_match('/^(?<does>.+?)(?<also> and (?:you )?gain X life)?, where X is (?<much>[^,]+)$/', $sentence, $m)) {
            $done = self::aboutThose((string) preg_replace('/\bX\b/', (string) self::STAND_IN, $m['does'], -1, $wanted), $effects);
            [$count, $found] = [self::quantity($m['much']), 0];
            foreach ($done[0]['effects'] ?? [] as $at => $effect) {
                $done[0]['effects'][$at] = self::putBackX($effect, $found) + ['xIs' => $count];
            }
            $also = $m['also'] === '' ? [] : self::sentenceEffects("You gain X life, where X is {$m['much']}");

            return $done === null || $count === null || $also === null || $found === 0 || $found !== $wanted ? null : [...$done, ...$also];
        }
        $did = self::doneToThose($effects);
        if ($did === null || ! preg_match('/\b(?:[Tt]hose|[Tt]hey|them|[Ii]t|[Tt]hat (?:creature|token|permanent))\b/', $sentence) || str_contains($sentence, 'CARDNAME')) {
            return null;
        }
        // `For each of those permanents, its controller creates a 3/3 white Angel creature token with flying.`
        if (preg_match('/^For each of (?:them|those \w+), (?<does>its controller [^.]+)$/', $sentence, $m)) {
            $found = self::doneToOne(ucfirst($m['does']), 'Destroy target permanent');

            return $found === null ? null : [['type' => 'each_done', 'did' => "{$did} wherever", 'effects' => $found]];
        }
        // `At end of combat, tap each creature that was blocked by one of those creatures this turn.`: the same for each of those.
        if (preg_match('/^(?:At [^,]+, )?(?:tap|untap|destroy|exile) each [^.]+? by one of those creatures\b/i', $sentence)) {
            $found = self::alone('Untap target creature. '.str_replace('one of those creatures', 'that creature', $sentence).'.', 'sorcery');

            return $found->unsupported !== [] ? null : [['type' => 'each_done', 'did' => "{$did} wherever", 'effects' => array_slice($found->effects, 1)]];
        }
        // `For each of those tokens, you may attach an Equipment you control to it.`
        if (preg_match('/^For each of (?:them|those tokens), (?<does>you may (?!pay|have)[^.]+ it)$/', $sentence, $m) && ($did === 'those')) {
            $found = self::effects('Create a 1/1 red Goblin creature token. '.ucfirst($m['does']).'.');
            $offer = count($found ?? []) === 2 && $found[1]['type'] === 'optional_cost' && $found[1]['items'] === [] && ! isset($found[1]['else']) ? $found[1] : null;
            $does = $offer['then'] ?? [];

            return count($does) !== 1 || ($does[0]['did'] ?? null) !== 'those' ? null : [['type' => 'each_done', 'did' => 'those', 'effects' => [['sameTarget' => true, 'then' => $does[0]['effects']] + $offer]]];
        }
        // `Exile those creatures and all Auras attached to them.`
        if (preg_match('/^Exile (?:them|those \w+) and all (Auras|Equipment) attached to them$/', $sentence, $m)) {
            $found = self::alone("Exile target creature and all {$m[1]} attached to it.", 'sorcery')->effects;

            return count($found) < 2 ? null : [['type' => 'each_done', 'did' => $did, 'effects' => array_slice($found, 1)]];
        }
        // `For each of them, create a token that's a copy of that creature.`
        $sentence = ucfirst((string) preg_replace(['/^Then /', '/^For each of (?:them|those \w+), (?=create .*? (?:(?:a copy|copies) of|attached to) (?:it|that \w+)\b)/i'], '', $sentence, -1, $each));
        if (($copied = str_contains($sentence, ' cop') ? self::copiedToken((string) preg_replace('/ (?:a copy|copies) of \K'.self::COPY_OF_IT.'(?=,|$)/', 'CARDNAME', $sentence)) : null) !== null && $each > 0) {
            return [['type' => 'each_done', 'did' => $did, 'effects' => [['sameTarget' => true] + array_diff_key($copied, ['self' => true])]]];
        }
        // `… and they gain vigilance until end of turn`: said of them, too.
        $said = [];
        foreach (preg_split('/ and (?=(?:they|those creatures) )/', $sentence) as $part) {
            $part = self::saidOfOne(ucfirst($part), in_array(end($effects)['type'], [...self::MADE, 'pump'], true) && $did === 'those');
            if ($part === null) {
                return null;
            }
            $said[] = $part;
        }
        $found = self::doneToOne(implode('. ', $said));

        return $found === null || array_filter($found, fn (array $effect) => isset($effect['ifCondition'])) !== [] ? null : [['type' => 'each_done', 'did' => $did, 'effects' => $found]];
    }

    /** `those` or `group`, when the last of these effects is about more than one target. */
    private static function doneToThose(array $effects): ?string
    {
        $last = $effects[array_key_last($effects) ?? -1] ?? null;
        if ($last === null) {
            return null;
        }
        if ($last['type'] === 'each_done') {
            return in_array($last['did'], ['those', 'group'], true) ? $last['did'] : null;
        }
        // `That land becomes a 0/0 … creature. Put a +1/+1 counter on it …`: still what was found before it.
        if ($last['type'] === 'pump' && ($last['those'] ?? false)) {
            return 'those';
        }
        if (in_array($last['type'], self::MADE, true)) {
            return ($last['to'] ?? 'battlefield') === 'battlefield' ? 'those' : null;
        }
        if (in_array($last['type'], self::GROUPED, true) && (isset($last['all']) || isset($last['each']) || isset($last['every']))) {
            return 'group';
        }
        // `Up to two target creatures …`: the same done to each.
        $before = $effects[array_key_last($effects) - 1] ?? null;

        return isset($last['target']) && self::isObjectTarget($last['target']) && ! str_contains($last['target'], 'card') && (isset($last['distinctTargets']) || $before !== null && isset($before['target']) && $before['type'] === $last['type'])
            ? 'those' : null;
    }

    /**
     * `Choose a creature you control. That creature gains flying …`: one that
     * is chosen as this resolves, and what is done to it.
     *
     * Read as said of a target, which it is not: the effect `each_done` has
     * `did` `it` and what it is chosen `among`.
     *
     * @param string   $sentence
     * @param string[] $after    The sentences after it.
     *
     * @return array[]|null All of what the sentences read as.
     */
    private static function doneToChosenOne(string $sentence, array $after): ?array
    {
        // `Choose three target nonenchantment permanents. Destroy one of them at random.`
        if (count($after) === 1 && preg_match('/^(\w+) one of (?:them|those \w+) at random$/', $after[0], $m) && preg_match('/^[Cc]hoose (.*\btargets?\b.+)$/', $sentence, $of)) {
            [$aim, $does] = [self::aimedAt($of[1]), self::doneToOne("{$m[1]} that creature")];

            return $aim === null || $does === null ? null : [...array_map(fn (array $effect) => ['type' => 'chosen'] + $effect, $aim), ['type' => 'each_done', 'did' => 'those', 'byLot' => true, 'effects' => $does]];
        }
        if ($after === [] || ! preg_match('/^(?:Then )?[Cc]hoose (?:an?|(?<other>another)) (?<what>(?!card\b)[^.,]+? among [^.,]+|(?!card\b)[^.,]+?)(?<whose> you control| an opponent controls|)(?: on the battlefield)?$/', $sentence, $m)) {
            return null;
        }
        // `… with power equal to the least power among creatures on the battlefield`
        $theirs = str_ends_with($m['what'], ' your opponents control');
        $measured = $m['whose'] === '' && str_contains($m['what'], ' among ') ? ObjectText::read((string) preg_replace('/ on the battlefield$/', '', $m['what']).($theirs ? '' : ' on the battlefield'), true) : null;
        $m['whose'] = $theirs ? ' an opponent controls' : $m['whose'];
        $kind = $measured !== null ? ($measured['rest'] === '' && $measured['noun'] === '' ? $measured['selector'] : null) : self::whatFits($m['what']);
        $found = $kind === null ? null : self::effects('Choose target '.(string) preg_replace('/ with [^,]+ among .+$/', '', $m['what'])."{$m['whose']}. ".implode('. ', $after).'.');
        if (($found[0]['type'] ?? null) !== 'chosen' || count($found) < 2) {
            return null;
        }
        // `Destroy all other creatures and planeswalkers.`: than the one that is chosen.
        $does = array_map(fn (array $effect) => str_contains((string) ($effect['all'] ?? ''), 'one_is_#stays') ? ['sameTarget' => true] + $effect : $effect, array_slice($found, 1));

        return array_column($does, 'target') !== [] || array_column($does, 'sameTarget') === [] ? null : [['type' => 'each_done', 'did' => 'it', 'among' => ($m['other'] === '' ? '' : 'other&').$kind.self::whose($m['whose']), 'effects' => $does]];
    }

    /**
     * `For each attacking creature, its owner puts it on their choice of the
     * top or bottom of their library.`: to each of them, one after the other.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function doneToEvery(string $sentence): ?array
    {
        if (! preg_match('/^(?:Then )?for each (?<what>[^.,"]+?)(?<whose> you control| an opponent controls|), (?<does>.*\b(?:it|its|that \w+)\b.*)$/i', rtrim($sentence, '.'), $m) || preg_match('/ (?:this way|chosen|exiled with|that)\b/', $m['what'])
            || ($kind = self::whatFits($m['what'])) === null) {
            return null;
        }
        $found = self::effects("Choose target {$m['what']}{$m['whose']}. ".ucfirst($m['does']).'.');
        $does = array_slice($found ?? [], 1);
        if (($found[0]['type'] ?? null) !== 'chosen' || $does === [] || array_filter($does, fn (array $effect) => ! ($effect['sameTarget'] ?? false)) !== [] || array_column($does, 'target') !== []) {
            return null;
        }

        return [['type' => 'each_done', 'did' => "all {$kind}".self::whose($m['whose']), 'effects' => $does]];
    }

    /**
     * What is done to the one target before it, by its owner or if its
     * controller wants to: `Its owner puts it on …`, `You may put that card
     * on top of your library`.
     *
     * @param string   $sentence
     * @param string[] $before
     * @param array[]  $effects  What those read as.
     *
     * @return array[]|null
     */
    private static function doneToThat(string $sentence, array $before, array $effects): ?array
    {
        $aimed = array_column($effects, 'target');
        if (count($aimed) !== 1) {
            return null;
        }
        if (preg_match('/^Its owner puts it (.+)$/', $sentence, $m) && self::isObjectTarget($aimed[0]) && ! str_contains($aimed[0], 'card')) {
            $found = self::effect("The owner of target creature puts it {$m[1]}");

            return ($found['type'] ?? null) !== 'tuck' ? null : [['sameTarget' => true] + array_diff_key($found, ['target' => true])];
        }
        $asked = $sentence;
        // `You may have it gain reach until end of turn`: it gains it, or not.
        $sentence = (string) preg_replace_callback('/^You may have (?:it|(that \w+)) (gain|get|become|fight|lose|deal|explore|connive)\b/', fn (array $m) => 'You may '.(($m[1] ?? '') === '' ? 'that creature' : $m[1])." {$m[2]}s", $sentence);
        if (! preg_match('/^You may (?<does>(?!have |pay |cast |play |search |choose |look ).*\b(?:it|that (?:card|creature|permanent|artifact|land))\b.*)$/', $sentence, $m)) {
            return null;
        }
        $all = self::effects(implode('. ', [...$before, ucfirst($m['does'])]).'.');
        $then = array_slice($all ?? [], 0, count($effects)) == $effects ? array_slice($all ?? [], count($effects)) : [];
        // `Tap target creature. You may put a stun counter on it.`: read as one with what came before, had it been no choice.
        if ($then === [] && self::isObjectTarget($aimed[0]) && ! str_contains($aimed[0], 'card')) {
            $all = self::effects('Choose target creature. '.ucfirst($m['does']).'.');
            $then = ($all[0]['type'] ?? null) === 'chosen' ? array_slice($all, 1) : [];
        }

        return $then === [] || array_filter($then, fn (array $effect) => ! ($effect['sameTarget'] ?? false) || isset($effect['target']) || isset($effect['ifCondition']) || $effect['type'] === 'optional_cost') !== [] ? null
            : [['type' => 'optional_cost', 'text' => $asked, 'mana' => '', 'items' => [], 'then' => $then, 'sameTarget' => true]];
    }

    /**
     * `Those creatures gain trample` => `That creature gains trample`.
     *
     * @param string $sentence
     * @param bool   $made     Whether it can be one thing that was made, too: `Put a counter on it`.
     *
     * @return string|null
     */
    private static function saidOfOne(string $sentence, bool $made): ?string
    {
        $one = $made ? '|it|that (?:creature|token|permanent)' : '';
        if (preg_match('/^(Double the number of \S+ counters on) (?:'.self::EACH_OF_THEM.')$/', $sentence, $m)) {
            return "{$m[1]} that creature";
        }
        if (preg_match('/^(?<does>(?:Put|Remove) .+ counters? (?:on|from)|Tap|Untap|Destroy|Exile|Goad|Suspect|Regenerate) (?:'.self::EACH_OF_THEM.$one.')$/', $sentence, $m)) {
            return "{$m['does']} that creature";
        }
        if (preg_match('/^(Unattach all \w+ from) (?:'.self::EACH_OF_THEM.')$/', $sentence, $m)) {
            return "{$m[1]} that creature";
        }
        if (preg_match('/^(Create an? [^"]+ token attached to) (?:it|that \w+)$/', $sentence, $m)) {
            return "{$m[1]} that creature";
        }
        if (preg_match('/^Return (?:'.self::EACH_OF_THEM.")(?: to their owner(?:'s|s') hands?)$/", $sentence)) {
            return 'Return that creature to its owner\'s hand';
        }
        if ($made && preg_match('/^(?:It|That (?:creature|token|permanent)) (?<does>(?:gains|gets|becomes) .+)$/', $sentence, $m)) {
            return "That creature {$m['does']}";
        }
        if (! preg_match('/^(?:They|'.ucfirst(self::EACH_OF_THEM).'|Those (?:other )?(?:creatures|tokens|permanents|artifacts|lands|[A-Z][a-z]+s)|Each of (?:them|those \w+)) (?:each |also )*(?<does>.+)$/', $sentence, $m)) {
            return null;
        }
        $does = (string) preg_replace_callback(
            "/^(?:gain|get|have|become|lose|don't|phase|attack|block)\\b(?=.)|(?<= and )(?:gain|get|have|become|lose|don't)\\b(?= )/",
            fn (array $verb): string => ['have' => 'has', "don't" => "doesn't"][$verb[0]] ?? "{$verb[0]}s",
            $m['does']
        );

        return 'That creature '.str_replace(["their controllers' next untap steps", "their controller's", "their owner's", 'their '], ["its controller's next untap step", "its controller's", "its owner's", 'its '], $does);
    }
}
