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
 * Reads a line whose objects are described at length, such as `Destroy target
 * tapped artifact or creature with mana value 3 or less.`, as the same line
 * about a creature type.
 *
 * Every wording can already name a type (`target Elf`, `a Goblin you control`),
 * so each description {@see ObjectText} understands is swapped for a made-up
 * type, the line is read again, and the description's selector is put where
 * the made-up type ended up. If it ends up anywhere this does not know, the
 * line stays unread.
 *
 * @since 0.8.0
 */
trait DescribedText
{
    /** The most descriptions swapped in one line. */
    private const int MOST = 6;

    /** Terms about an object as it is now, which a card elsewhere (or one that has left) does not have. */
    private const string LIVE = '/(?:^|[&|:])(?:tapped|attacking|blocking|unblocked|blocked|goaded|suspected|facedown|enchanted|equipped|modified|paired|bulky|square|counter:|victim:|crewer:|crewed_by:|did:(?!buried|binned)|kw:|pow_|tou_|grown|bpow_|btou_)/';

    /** Those that a card never has, whatever is printed on it. */
    private const string MOVING = '/(?:^|[&|:])(?:tapped|attacking|blocking|unblocked|blocked|goaded|suspected|facedown|enchanted|equipped|modified|paired|counter:|victim:|crewer:|crewed_by:|did:(?!buried|binned))/';

    /** Terms that ask for a power or a keyword, which a bonus giving those must not wait for. */
    private const string FED_BACK = '/(?:^|[&|:])(?:kw:|pow_|tou_|bulky|square|grown)/';

    /** @var array<string, string>|null Lines to read with their descriptions swapped. */
    private static ?array $swapped = null;

    /**
     * Reads a card again with the descriptions in its unread lines swapped for types.
     *
     * @param CardDefinition $card
     * @param array          $result What was read the first time.
     * @param bool           $doing  Whether to have players do what is said to them; see {@see DoneByText}.
     * @param array|null     $kept   What was swapped the last time, and then this time, to go on from there.
     *
     * @return array What was read then, when that is more.
     */
    private static function describedAgain(CardDefinition $card, array $result, bool $doing = false, ?array &$kept = null): array
    {
        $lines = array_filter(self::lines($card), fn (string $line) => self::isUnread($line, $result['unsupported']));
        [$swaps, $described, $names] = $kept ?? [[], [], 0];
        $words = fn (string $text) => (string) preg_replace('/^(?:'.self::ABILITY_WORDS.') — /u', '', $text);
        // The modes of one ability are read together or not at all.
        if ($doing && count($all = array_filter(array_map(fn (string $line) => [$line, self::waysOfDoing($line, [])[0][0] ?? $line], $lines), fn (array $way) => $way[0] !== $way[1])) > 1) {
            foreach ($all as [$line, $swapped]) {
                $swaps += [$line => $swapped, $words($line) => $words($swapped)];
            }
            self::$swapped = $swaps;
            try {
                $again = self::described(self::withoutDoing(self::parse($card)), $described, $card);
            } finally {
                self::$swapped = null;
            }
            if ($again !== null && count($again['unsupported']) < count($result['unsupported'])) {
                [$result, $lines] = [$again, array_filter($lines, fn (string $line) => self::isUnread($line, $again['unsupported']))];
            } else {
                $swaps = $kept[0] ?? [];
            }
        }
        foreach ($lines as $line) {
            $ways = self::standIns($line, $names, $card);
            foreach ($doing ? self::waysOfDoing($line, $ways) : $ways as [$swapped, $standIns]) {
                self::$swapped = [$line => $swapped, $words($line) => $words($swapped)] + $swaps;
                try {
                    $again = self::parse($card);
                } finally {
                    self::$swapped = null;
                }
                if (count($again['unsupported']) < count($result['unsupported']) && ($again = self::described(self::withoutDoing($again), $standIns + $described, $card)) !== null) {
                    $result = $again;
                    $swaps = [$line => $swapped, $words($line) => $words($swapped)] + $swaps;
                    $described += $standIns;
                    $names += count($standIns);
                    $kept = [$swaps, $described, $names];
                    if ($result['unsupported'] === []) {
                        return $result;
                    }

                    break;
                }
            }
        }

        return $result;
    }

    /** Whether some of a line is among what was not read, which may say `the chosen color` for `the color of your choice`; see choosingFirst(). */
    private static function isUnread(string $line, array $unsupported): bool
    {
        $chosen = (string) preg_replace(['/\bthe '.self::CHOSEN.'(?: or colors)? of your choice\b/', '/\bthe chosen (?:creature|basic land|card) type\b/', '/\bthat color\b/'], ['the chosen $1', 'the chosen type', 'the chosen color'], $line);

        // `Flip a coin for show`, as ChanceText says it.
        $unsupported = str_replace(' for show', '', $unsupported);

        return array_filter($unsupported, fn (string $unread) => str_contains($line, trim($unread, '•. ')) || str_contains($unread, $line) || $chosen !== $line && str_contains($chosen, trim($unread, '•. '))) !== [];
    }

    /**
     * The ways to swap the descriptions in a line for made-up types.
     *
     * @param string $line
     * @param int    $names How many names are taken.
     * @param CardDefinition|null $card
     *
     * @return array[] Each the line, and what every made-up type stands for.
     */
    private static function standIns(string $line, int $names, ?CardDefinition $card = null): array
    {
        $line = self::withoutX($line);
        // `Create a 1/1 white Soldier creature token` and `becomes a 3/3 blue Dragon creature`, or how a copy differs, say what something is, not which.
        $skipped = [];
        if (preg_match_all('/\b[Cc]reates? [^.]*?\btokens?\b(?: named [\w\' ]+)?(?: with [^.]*)?|\b[\dX]+\/[\dX]+ [^.]*?(?:creatures?|tokens?)\b|, except [^.]*|\bonly as a sorcery\b/', $line, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$text, $at]) {
                $skipped[] = [$at, $at + strlen($text)];
            }
        }
        $found = [];
        $end = 0;
        preg_match_all('/(?<![\w\'’\/{-])[A-Za-z][A-Za-z\'-]*/', $line, $words, PREG_OFFSET_CAPTURE);
        foreach ($words[0] as [, $at]) {
            if ($at < $end || array_filter($skipped, fn (array $span) => $at >= $span[0] && $at < $span[1]) !== [] || ($read = ObjectText::read(substr($line, $at), true)) === null) {
                continue;
            }
            $end = $at + $read['length'];
            $found[] = ['at' => $at, 'text' => substr($line, $at)] + $read;
        }
        // The longer ones first; then every one but a bare `creature`; then one at a time.
        $long = array_values(array_filter($found, fn (array $one) => ! $one['plain']));
        $most = array_values(array_filter($found, fn (array $one) => ! $one['plain'] || ! in_array($one['selector'], ['creature', 'permanent'], true)));
        $ways = [];
        foreach ([$long, $most, $found, ...array_map(fn (array $one) => [$one], $found)] as $set) {
            if ($set === [] || count($set) > self::MOST || $names + count($set) > 26) {
                continue;
            }
            foreach ([false, true] as $folds) {
                $way = self::swap($line, $set, $folds, $names, $card);
                $ways[$way[0]] ??= $way;
            }
        }

        return array_values($ways);
    }

    /**
     * @param string  $line
     * @param array[] $found The descriptions to swap, in order.
     * @param bool    $folds Whether `you control` becomes part of the description.
     * @param int     $names
     * @param CardDefinition|null $card
     *
     * @return array{0: string, 1: array[]}
     */
    private static function swap(string $line, array $found, bool $folds, int $names, ?CardDefinition $card): array
    {
        $described = [];
        foreach (array_reverse($found, true) as $i => $one) {
            $selector = $one['selector'];
            $name = 'Zz'.chr(ord('a') + $names + $i);
            $swapped = $name.($one['noun'] !== '' ? " {$one['noun']}" : '').($one['plural'] ? 's' : '');
            $rest = $one['rest'];
            if (preg_match('/^ (you control|an opponent controls|you don\'t control|your opponents control|defending player controls)\b/', $rest, $m)) {
                if ($one['noun'] !== '' || $m[1] === 'you control' && ! $folds) {
                    $swapped .= $m[0];
                } else {
                    $selector .= $m[1] === 'you control' ? '&you' : '&opp';
                }
                $rest = substr($rest, strlen($m[0]));
            }
            $words = substr($one['text'], 0, strlen($one['text']) - strlen($rest));
            $before = (string) preg_replace('/\b([Aa])n $/', '$1 ', substr($line, 0, $one['at']));
            // `CARDNAME or another enchantment you control enters`: when it is one itself, as `an enchantment you control`.
            if (str_ends_with($before, 'CARDNAME or another ') && $card !== null && ! preg_match(self::LIVE, $selector) && ! str_contains($selector, 'mv_') && self::isDescribed($card, $selector)) {
                [$swapped, $words, $one['at']] = ["a {$swapped}", "CARDNAME or another {$words}", $one['at'] - 20];
                $before = substr($before, 0, -20);
            }
            $line = $before.$swapped.substr($line, $one['at'] + strlen($words));
            $described[$name] = ['selector' => $selector, 'creatures' => $one['creatures'], 'swapped' => $swapped, 'words' => $words];
        }

        // `Return each creature … to its owner's hand`: as other cards say it.
        return [(string) preg_replace('/\b([Rr]eturn) each (other )?(Zz[a-z])( you control| you don\'t control)? to its owner\'s hand\b/', '$1 all $2$3s$4 to their owners\' hands', $line), $described];
    }

    /**
     * Puts the descriptions where their made-up types ended up.
     *
     * @param array          $read      What was read, or a part of it.
     * @param array[]        $described By made-up type.
     * @param CardDefinition $card
     * @param string         $part      The part of the card it is, such as `anthem`.
     *
     * @return array|null Null when one ended up where its description would not be understood.
     */
    private static function described(array $read, array $described, CardDefinition $card, string $part = ''): ?array
    {
        foreach ($read as $key => $value) {
            if (is_string($key) && preg_match('/Zz[a-z]/', $key)) {
                return null;
            }
            if (is_array($value)) {
                $value = self::described($value, $described, $card, $part !== '' ? $part : (string) $key);
            } elseif (is_string($value) && preg_match('/Zz[a-z]/', $value, $m)) {
                $value = match (true) {
                    ! isset($described[$m[0]]) => null,
                    $key === 'text' || $part === 'unsupported' => self::inWords($value, $described),
                    default => self::describedValue($key, $value, $m[0], $described[$m[0]], $read, $part),
                };
            } else {
                continue;
            }
            if ($value === null || is_string($value) && preg_match('/Zz[a-z]/', $value)) {
                return null;
            }
            $read[$key] = $value;
        }
        if ($part === '') {
            // `Whenever a nontoken creature you control dies`: its own death too, when it is one; see TriggerText::readSubtypeDies().
            foreach ($read['triggered'] as $i => $ability) {
                if ($ability['event'] !== 'creature_dies_other' || ! str_starts_with($ability['subtype'] ?? '', '{')) {
                    continue;
                }
                // `Whenever another creature or artifact you control dies`: not only creatures.
                if (! ObjectText::isCreature(substr($ability['subtype'], 1, -1))) {
                    $read['triggered'][$i] = ['event' => 'permanent_to_graveyard_yours', 'objectKind' => $ability['subtype']] + array_diff_key($ability, ['subtype' => 0]);

                    continue;
                }
                if ($ability['other'] ?? false) {
                    continue;
                }
                // Its own mana value, power and counters are known only as it dies.
                if (preg_match('/mv_|pow_|tou_|counter/', $ability['subtype'])) {
                    if (self::$creature) {
                        $read['triggered'][] = ['event' => 'dies', 'ownKind' => $ability['subtype']] + array_diff_key($ability, ['subtype' => 0, 'other' => 0]);
                    }

                    continue;
                }
                if (self::isDescribed($card, substr($ability['subtype'], 1, -1))) {
                    $read['triggered'][] = ['event' => 'dies'] + array_diff_key($ability, ['subtype' => 0, 'other' => 0]);
                }
            }

            return self::countedFor($read, $card);
        }

        return $read;
    }

    /**
     * `with mana value X or less, where X is …` as `with mana value less than or equal to …`,
     * so that a description says all there is to know about what it describes.
     *
     * @param string $line
     *
     * @return string
     */
    private static function withoutX(string $line): string
    {
        // `return to your hand target card in your graveyard with …`, `Creatures with … can't block CARDNAME`: said the other way around.
        $line = (string) preg_replace(
            // `Remove one or more charge counters from CARDNAME: … with mana value less than or equal to the number of charge counters removed this way`: the X of the cost; see CostText::chosenNumber().
            '/^([^:"]*\b(?:Remove|Exile|Sacrifice|Discard|Tap) (?:one or more|any number of) [^:"]+: .*?\b(?:power|toughness|mana value) )less than or equal to the number of [^.]+ (?:removed|exiled|sacrificed|discarded|tapped) this way(?=\.|$)/',
            '$1X or less',
            $line
        );
        // `Destroy all Auras attached to target land.`, `Exile target creature and all Equipment attached to it.`: that one is chosen first.
        $line = (string) preg_replace_callback('/\b(D|d)estroy all ((?:Auras|Equipment)(?: and Equipment)?) attached to target (creature|land|permanent)\b([^.]*)(?=\.|$)/', fn (array $m) => ($m[1] === 'D' ? 'Choose' : 'choose')." target {$m[3]}{$m[4]}. Destroy all {$m[2]} attached to that {$m[3]}", $line);
        $line = (string) preg_replace_callback('/\b(R|r)eturn (another |)target ([^.]*?\b(creature|permanent)(?: you control)?) and (?:all|each) ((?:Aura|Equipment)s?)( you control)? attached to it to their owner(?:\'s hand|s\' hands)(?=\.|$)/', fn (array $m) => ($m[1] === 'R' ? 'Choose' : 'choose')." {$m[2]}target {$m[3]}. Return all ".rtrim($m[5], 's').($m[5] === 'Equipment' ? '' : 's')."".($m[6] ?? '')." attached to that {$m[4]} to their owners' hands. Return that {$m[4]} to its owner's hand", $line);
        $line = (string) preg_replace_callback('/\b(E|e)xile target ([^.]*?\bcreature) and all ((?:Auras|Equipment)(?: and Equipment)?) attached to it(?=\.|$)/', fn (array $m) => ($m[1] === 'E' ? 'Choose' : 'choose')." target {$m[2]}. Exile all {$m[3]} attached to that creature. Exile that creature", $line);
        $line = (string) preg_replace([
            '/\b([Rr]eturn|[Pp]ut) (to the battlefield|onto the battlefield|to your hand) target ([^.]+? cards?) in your graveyard( with [^.]+)?(?=\.|$)/',
            '/\b([Rr]eturn) to their owners\' hands (all [^.]+)(?=\.|$)/',
            '/\btarget ((?:non\w+ )?(?:creature|artifact|enchantment|land|permanent)) other than CARDNAME\b/',
            '/\bTarget (creature|artifact|enchantment|land|permanent) other than CARDNAME\b/',
            '/^Creatures (with [^.]+?) can\'t block (?:CARDNAME|it)\.$/',
            '/^Each creature (with [^.]+?) can\'t /',
        ], ['$1 target $3$4 from your graveyard $2', '$1 $2 to their owners\' hands', 'another target $1', 'Another target $1', 'CARDNAME can\'t be blocked by creatures $1.', 'Creatures $1 can\'t '], $line);

        $line = NameText::withoutTwins($line);

        return (string) preg_replace_callback('/([^.]*?)\b(power|toughness|mana value) X( or less| or greater)?(?![\w\'-])([^.]*?), where X is ([^.]+)/', function (array $m): string {
            if (($found = self::amountUpTo($m[5], self::quantity(...))) === null) {
                return $m[0];
            }
            $is = substr($m[5], 0, strlen($m[5]) - strlen($found[1]));
            $how = ['' => 'equal to', ' or less' => 'less than or equal to', ' or greater' => 'greater than or equal to'][$m[3]];
            $left = "{$m[1]}{$m[2]} {$how} {$is}{$m[4]}";

            // `Reveal the top X cards … with mana value X or less …, where X is …`: the other X still asks for it.
            return preg_match('/(?<![A-Za-z])X(?![A-Za-z])/', $m[1].$m[4]) ? "{$left}, where X is {$m[5]}" : $left.$found[1];
        }, $line);
    }

    /**
     * Says whose power the counts in descriptions ask for, by what holds
     * them: `with lesser mana value` than what a trigger is about, or than
     * the card itself.
     *
     * @param array          $read
     * @param CardDefinition $card
     *
     * @return array|null Null when one asks for something its ability does not know.
     */
    private static function countedFor(array $read, CardDefinition $card): ?array
    {
        $clear = true;
        $names = preg_match('/\bchoose [^.]*card name\b/i', $card->text) === 1;
        $within = null;
        // `When that creature dies this turn, search your library for a creature card with lesser mana value`: than what it waits for.
        $waiting = function (array $part, bool $x) use (&$waiting, &$within): array {
            foreach ($part as $key => $value) {
                if (is_array($value)) {
                    $event = $key === 'ability' && ($part['type'] ?? null) === 'later' ? $value['event'] ?? null : null;
                    $part[$key] = $event === null ? $waiting($value, $x)
                        : $within($value, preg_match(self::ABOUT_ONE, $event) || preg_match(self::ABOUT_SPELL, $event) ? 'that' : null, $x, in_array($event, self::ABOUT_AMOUNT, true), true);
                }
            }

            return $part;
        };
        $within = function (array $part, ?string $about, bool $x, bool $many, bool $itself) use (&$clear, $names, $waiting): array {
            $part = $waiting($part, $x);
            // `return target creature to its owner's hand and all others with the same name as that creature`: what was targeted before.
            $targets = $about === null && str_contains((string) json_encode($part), '"target":');
            // `Look at the top X cards of your library, where X is …`: what X is there, too.
            $x = $x || preg_match('/"type":"top","how":"\w+","(?:count":|until":\{[^{}]*"count":)\{"xIs"/', (string) json_encode($part)) === 1;
            $gives = preg_match('/"fodder"|"do":"sacrifice"|"cost":"sacrifice |"additionalCost":"/', (string) json_encode($part)) === 1;
            array_walk_recursive($part, function (&$value, string|int $key) use (&$clear, $about, $x, $many, $itself, $gives, $names, $targets): void {
                $else = is_string($value) && str_starts_with($value, 'ELSE ');
                $value = ! is_string($value) ? $value : Selector::count($value, function (string $count) use ($else, &$clear, $key, $about, $x, $many, $itself, $gives, $names, $targets): string {
                    $count = $count === 'that named' ? ($names ? 'names chosen' : 'event named') : $count;
                    if ($targets && preg_match('/^event (?:named|types|kins|hues|lands|foes .+)$/', $count)) {
                        // What is targeted is chosen before anything is known of another target.
                        $clear = $clear && $key !== 'target';

                        return 'target '.substr($count, 6);
                    }
                    // `Gain control of target creature until end of turn. If you control a Villain with greater mana value than that creature, …`
                    if ($targets && $key === 'ifCondition' && preg_match('/\bevent (?:power|toughness|mv)$/', $count)) {
                        return str_replace('event ', $else ? 'aimed ' : 'prior ', $count);
                    }
                    // `creatures blocking it`: what the trigger is about, the target before, or else the card itself.
                    if (str_starts_with($count, 'it foes ')) {
                        // `CARDNAME deals damage equal to the greatest mana value among Equipment attached to it to any target`: its own.
                        return ($about !== null ? 'that ' : ($targets && $key !== 'target' && ! ($key === 'xIs' && str_starts_with($count, 'it foes attached')) ? 'target ' : 'self ')).substr($count, 3);
                    }
                    $count = str_replace('lesser ', $about !== null ? 'event ' : ($gives ? 'sacrificed ' : 'self '), $count);
                    $clear = $clear && ($about !== null || ! str_contains($count, 'event ')) && ($x || ! preg_match('/\bx\b/', $count)) && ($many || ! str_contains($count, 'that_many'))
                        && ($itself || ! preg_match('/\b(?:self|host)\b/', $count)) && ($gives || ! preg_match('/(?<!did )\bsacrificed /', $count));

                    return str_replace('event ', 'that ', $count);
                });
            });

            return $part;
        };
        foreach ($read['triggered'] as $i => $ability) {
            $event = $ability['event'];
            $about = preg_match(self::ABOUT_ONE, $event) || preg_match(self::ABOUT_SPELL, $event) ? 'that' : null;
            // X is known from the cast, or paid as it resolves.
            $x = $event === 'enters' || $event === 'cycled' || str_contains($event, 'cast') || preg_match('/\{X\}|"n":"X"/', (string) json_encode($ability)) === 1;
            $read['triggered'][$i] = $within($ability, $about, $x, in_array($event, self::ABOUT_AMOUNT, true), true);
        }
        foreach ($read['activated'] as $i => $ability) {
            // A cost with an X that nothing asks for was not read right.
            if (($x = Game::leavesX($ability['cost'])) && ! self::saysX($ability['effects'])) {
                return null;
            }
            $read['activated'][$i] = $within($ability, null, $x, false, true);
        }
        $rest = array_diff_key($read, ['triggered' => true, 'activated' => true]);
        $read = $within($rest, null, str_contains((string) ($card->card['manaCost'] ?? ''), '{X}') || str_contains((string) json_encode($rest['costItems']), '"X"') || preg_match('/_#(?:\d+,\+,)?x\b/', (string) json_encode($rest['costItems'])), false, $card->isPermanentCard()) + $read;

        return $clear ? self::aimed($read) : null;
    }

    /** Tells each effect that asks for the name of a target chosen before it that it is about the same one. */
    private static function aimed(array $read): array
    {
        foreach ($read as $key => $part) {
            if (is_array($part)) {
                $asks = isset($part['type']) && array_filter([...$part, $part['until']['filter'] ?? null], fn (mixed $value) => is_string($value) && str_contains($value, '_#target,')) !== [];
                $read[$key] = self::aimed($part) + ($asks && ! isset($part['target']) ? ['sameTarget' => true] : []);
            }
        }

        return $read;
    }

    /** Whether a card fits a description of it as printed. */
    private static function isDescribed(CardDefinition $card, string $selector): bool
    {
        return Selector::fits(Selector::parse($selector), fn (string $term) => match ($term) {
            'you' => true,
            // Its keywords are being read.
            'changeling' => str_contains($card->text, 'Changeling'),
            default => Selector::cardTerm($card, $term),
        });
    }

    /**
     * A line as the card says it, its made-up types replaced by the words they stood for.
     *
     * @param string  $line
     * @param array[] $described
     *
     * @return string
     */
    private static function inWords(string $line, array $described): string
    {
        foreach ($described as $one) {
            $article = preg_match('/^[aeiou]/i', $one['words']) ? '$1n ' : '$1 ';
            $line = str_replace($one['swapped'], $one['words'], (string) preg_replace('/\b([Aa]) (?='.preg_quote($one['swapped'], '/').')/', $article, $line));
        }

        return $line;
    }

    /**
     * One value with its made-up type replaced: `controls Zza` becomes `controls {artifact&tapped}`.
     *
     * @param int|string $key
     * @param string     $value
     * @param string     $name  The made-up type.
     * @param array      $one   What it stands for.
     * @param array      $in    What the value is part of.
     * @param string     $part
     *
     * @return string|null
     */
    private static function describedValue(int|string $key, string $value, string $name, array $one, array $in, string $part): ?string
    {
        $selector = $one['selector'];
        $live = preg_match(self::LIVE, $selector) === 1;
        $type = "{{$selector}}";
        // `Creatures you control with flying get +1/+1.`: printed keywords, so such bonuses don't feed each other; see Game::anthems().
        if ($part === 'anthem' && $key === 'subtype') {
            $selector = str_replace('kw:', 'card:kw:', $selector);
            $type = "{{$selector}}";
        }
        // A bonus that asks for a power or keyword would have to wait for itself.
        if (in_array($part, ['anthem', 'aura', 'equipment'], true) || $part === 'keywords' && str_starts_with($value, 'gets ')
            ? preg_match(self::FED_BACK, str_replace('card:kw:', '', $selector)) : false) {
            return null;
        }
        if ($key === 'target') {
            $optional = str_starts_with($value, '?') ? '?' : '';
            $card = $live || preg_match('/&(?:you|opp)$/', $selector) ? null : 'graveyard&owned&'.Selector::ofCard($selector);

            // Anywhere in a selector: `graveyard&card:sub:Zza|card:changeling`.
            if (preg_match("/^[^{}]*(?:^|&)(?:card:)?sub:{$name}(?:\\|(?:card:)?changeling)?(?:&[^{}]*)?$/", $value)) {
                return self::inSelector($value, $name, $selector, $live);
            }

            return match (substr($value, strlen($optional))) {
                "subtype_creature_{$name}" => $optional.$selector,
                "subtype_you_control_{$name}" => "{$optional}{$selector}&you",
                "spell{sub:{$name}}" => $live ? null : "{$optional}spell{$type}",
                "subtype_card_yours_{$name}" => $card === null ? null : $optional.$card,
                default => null,
            };
        }
        if ($key === 'filter' || $key === 'or') {
            // `return a green creature you control to its owner's hand` picks a permanent; the other filters are for cards.
            return ($in['type'] ?? '') === 'return_own' ? self::inSelector($value, $name, $selector, $live) : (preg_match(self::MOVING, $selector) || str_contains($selector, 'did:') ? null : self::inSelector($value, $name, $selector, $live));
        }
        // `For each Zza you control, create a token that's a copy of it.`; see CopyText.
        if (in_array($key, ['of', 'who'], true) && in_array($in['type'] ?? '', ['copy_token', 'become_copy'], true)) {
            return preg_match("/^\\{([^{}]*(?<![a-z:])){$name}((?:&[^{}]*)?)\\}$/", $value, $m) ? "{{$m[1]}{$selector}{$m[2]}}" : null;
        }
        // `Each other Zza gets +1/+1 until end of turn.`
        if ($key === 'all' && preg_match("/^((?:other )?\\{)(sub:{$name}\\|changeling(?:&(?:you|opp))?)(\\})$/", $value, $m)) {
            return $m[1].self::inSelector($m[2], $name, $selector, $live).$m[3];
        }
        if (in_array($key, ['all', 'among'], true) || $key === 'kind' && ($in['type'] ?? '') === 'edict' || $part === 'additionalCost') {
            return self::inSelector($value, $name, $selector, $live);
        }
        if (in_array($key, ['subtype', 'objectKind', 'spellTargets'], true)) {
            // What left the battlefield is no longer tapped, and is its owner's. Its power and counters are as they were.
            $gone = preg_match('/dies|graveyard|leaves|sacrifice/', $in['event'] ?? '') === 1;
            $live = $gone && ! str_contains($in['event'], 'to_graveyard') && ! str_starts_with($in['event'], 'card_') ? preg_match('/(?:^|[&|:])(?:tapped|attacking|blocking|unblocked|blocked|goaded|suspected|enchanted|equipped|modified|kw:)/', $selector) === 1 : $live;

            return $value !== $name || $gone && ($live || str_ends_with($selector, '&opp')) ? null : $type;
        }
        $card = "(?:sub:|subtype_)?{$name}";
        $standIn = "sub:{$name}\\|changeling";
        $kept = match (true) {
            in_array($key, ['if', 'ifCondition'], true) => "/^((?:ELSE )?(?:opp_|no_)?controls(?:_others?)? )(?:{$name}|\\{{$standIn}\\})((?:_\\d+)?)$/",
            $key === 'fodder' => "/^((?:any|other) ){$name}()$/",
            $key === 'cost' => "/^(sacrifice ){$card}()$/",
            // Cards in a graveyard, or permanents.
            $key === 'per' && str_starts_with($value, 'gy:') || str_contains($value, ' for each gy:') => $live ? null : "/^((?:gets \\+\\d+\\/\\+\\d+ for each )?gy:)\\{{$standIn}\\}()$/",
            $key === 'per' => "/^(yours:(?:other )?){$card}()$/",
            $part === 'countsAs' => $live && str_starts_with($value, 'gy:') || preg_match(self::FED_BACK, $selector) ? null : "/^((?:gy|yours):)\\{{$standIn}\\}()$/",
            $part === 'costReductions' && $key === 'kind', $part === 'tappedUnless' && $key === 'reveal' => $live ? null : "/^(){$card}()$/",
            $part === 'mana' && $key === 'countPer', $part === 'activated' && $key === 1 => "/^(){$name}s?()$/",
            $part === 'keywords' && str_starts_with($value, 'costs ') && str_contains($value, ':{') => $live && str_contains($value, 'gy:') ? null : "/^(costs \\d+ less for each (?:yours|gy):)\\{{$standIn}\\}()$/",
            $part === 'keywords' => "/^(affinity for |(?:can't be blocked|blockable only) by |costs \\d+ less if you control |can't (?:attack|block) unless you control (?:another )?|gets \\+\\d+\\/\\+\\d+ for each (?:other )?|enters counters (?:minus )?\\d+(?: [a-z ]+)? if controls(?:_other)? ".($live ? '' : '|protection from ')."){$card}()$/",
            default => null,
        };

        return $kept !== null && preg_match($kept, $value) ? (string) preg_replace_callback($kept, fn (array $m) => $m[1].$type.$m[2], $value) : null;
    }

    /**
     * A selector with its made-up type replaced by the selector it stands for.
     *
     * @param string $value    Such as `other&sub:Zza|changeling`.
     * @param string $name
     * @param string $selector
     * @param bool   $live     Whether that asks for something only a permanent has.
     *
     * @return string|null
     */
    private static function inSelector(string $value, string $name, string $selector, bool $live): ?string
    {
        if (! preg_match("/^(\\??(?:[^{}]*&)?)(card:)?sub:{$name}(?:\\|(?:card:)?changeling)?((?:&[^{}]*)?)$/", $value, $m)) {
            return null;
        }

        // The power and keywords of a card in a graveyard are those printed on it.
        $live = $live && ! (str_contains($m[1], 'graveyard&') && ! preg_match(self::MOVING, $selector));

        return $m[2] === '' ? $m[1].$selector.$m[3] : ($live || preg_match('/&(?:you|opp)$/', $selector) ? null : $m[1].Selector::ofCard($selector).$m[3]);
    }

    /**
     * A bonus for creatures described at length, whoever controls them:
     * `Creatures without flying have haste.`, `Each creature you control with
     * power 4 or greater has trample.`, `Creatures your opponents control with
     * counters on them get -1/-1.`
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function describedBonus(string $line, array &$result): bool
    {
        if (($found = self::describedGroup(rtrim($line, '.'))) === null || ($bonus = self::bonus($found['does'])) === null || ! $found['creatures'] && ($bonus['power'] !== 0 || $bonus['toughness'] !== 0) || preg_match('/\bx\b/', $found['selector'])
            || str_starts_with($found['whose'], 'target ')) {
            return false;
        }
        $asks = match (true) {
            (bool) preg_match('/(?:^|[&|:])(?:pow_|tou_|bulky|square|grown)/', $found['selector']) => ['asks' => 2],
            (bool) preg_match('/(?:^|[&|:])(?:kw:|vanilla)/', $found['selector']) => ['asks' => 1],
            default => [],
        };
        $who = match ($found['whose']) {
            'you control' => [],
            '' => ['everyone' => true],
            'enchanted player controls' => ['enchantedPlayer' => true],
            default => ['opponents' => true],
        };
        if (isset($who['enchantedPlayer']) && ! in_array($result['aura']['enchant'] ?? null, ['player', 'opponent'], true)) {
            return false;
        }
        $result['anthem'][] = $bonus + ['other' => $found['other'], 'subtype' => "{{$found['selector']}}"] + $who + $asks;

        return true;
    }

    /**
     * The same until end of turn: `Creatures with power 3 or less gain haste until end of turn`.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function describedPump(string $sentence): ?array
    {
        if (! str_ends_with($sentence, ' until end of turn') || ($found = self::describedGroup(substr($sentence, 0, -18))) === null || ($bonus = self::bonus($found['does'])) === null || ! $found['creatures'] && ($bonus['power'] !== 0 || $bonus['toughness'] !== 0)
            || preg_match('/\bx\b/', $found['selector']) || $found['whose'] === 'enchanted player controls') {
            return null;
        }
        // `Creatures target player controls gain …`
        $aimed = preg_match('/^target (player|opponent) /', $found['whose'], $m) === 1 ? ['target' => $m[1]] : [];
        $whose = ['' => '', 'you control' => '&you'][$found['whose']] ?? ($aimed === [] ? '&opp' : '');

        return ['type' => 'pump'] + $bonus + ['all' => ($found['other'] ? 'other ' : '')."{{$found['selector']}{$whose}}"] + $aimed;
    }

    /**
     * Which creatures a sentence starts with, and what it says of them.
     *
     * @param string $text
     *
     * @return array{selector: string, whose: string, other: bool, does: string, creatures: bool}|null
     */
    private static function describedGroup(string $text): ?array
    {
        if (! preg_match('/^(?:(each|all) )?(other )?(.+)$/i', $text, $m)
            || ($found = ObjectText::read($m[3], true)) === null || $found['noun'] !== '' || $found['plural'] === (strtolower($m[1]) === 'each')
            // What only an event or a choice says is not known here.
            || preg_match('/lesser |#.*\b(?:that|event|that_many|its|(?<!did,)sacrificed)\b/', $found['selector'])
            || ! preg_match('/^(?: (you control|(?:your opponents|an opponent|defending player|enchanted player|target player|target opponent) controls?))?(?: that(?:\'s| is| are) (enchanted|equipped|modified|tapped|attacking|blocking))? ((?:gets?|ha(?:s|ve)|gains?) .+)$/', $found['rest'], $after)) {
            return null;
        }

        return ['selector' => $found['selector'].($after[2] !== '' ? "&{$after[2]}" : ''), 'whose' => $after[1], 'other' => $m[2] !== '', 'does' => $after[3], 'creatures' => $found['creatures']];
    }

    /**
     * What a creature gets and has: `gets +1/+2, has reach, and has trample`.
     *
     * @param string $text
     *
     * @return array{power: int, toughness: int, keywords: string[]}|null
     */
    private static function bonus(string $text): ?array
    {
        $text = (string) preg_replace('/(?:, and|,| and) (?:has|have|gains?) /', ', ', $text);
        if (! preg_match('/^(?:gets? (?:an additional )?([+-]\d+)\/([+-]\d+)(?:(?:,? and|,) (.+))?|(?:has|have|gains?) (.+))$/', $text, $m)
            || ($keywords = self::keywordList(($m[4] ?? '') !== '' ? $m[4] : ($m[3] ?? ''))) === null) {
            return null;
        }

        return ['power' => (int) $m[1], 'toughness' => (int) $m[2], 'keywords' => $keywords];
    }
}
