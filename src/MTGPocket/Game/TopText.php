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
 * What {@see TextParser} reads about the top cards of a library: who looks at,
 * reveals or exiles how many of them, and what happens to each.
 *
 * All of it is one effect, `top`:
 *
 * - `how`: `look`, `reveal` or `exile`; `count`: how many, a number, `X` or
 *   `['xIs' => …]`; or `until`: the kind of card (`filter`) that is looked for
 *   and how many of them (`count`).
 * - `who`: `target`, `player` or `opponent` when others do it with their own
 *   library; `whose`: `target` or `player` when the controller does it with
 *   someone else's.
 * - `acts`: what is done then, in order. Each has `to`, where the cards go
 *   (see {@see Searches::FOUND_GOES}; `stay` leaves them), and which cards:
 *   `slots` as in {@see SearchText} for a choice, or `all` of the cards that are
 *   `left`, that were looked for (`hits`) or that the last choice took (`took`).
 *   `may` when choosing none is allowed, `rest` when it is about the others.
 *   Or it has `do`: other effects.
 * - An act can wait for something: `fits` (a card that was revealed is of this
 *   kind), `misfit` (none is), `kin` (it shares a creature type), or `when`:
 *   the last choice `took` a card or `none`.
 *
 * {@see TopCards} carries it out.
 *
 * @since 0.8.0
 */
trait TopText
{
    /** The cards, as the text calls them once they were named. */
    private const string TOP_CARD = '(?:it|them|that card|those cards|the card|the revealed cards?|that (?!many)\w+ card|those \w+ cards|the exiled cards?|the chosen cards?)';

    /** All of them, of which some are chosen. */
    private const string AMONG = '(?:from among (?:them|those cards|the (?:revealed|exiled) cards|(?:the )?cards (?:revealed|exiled) this way)|(?:revealed|exiled) this way)';

    /** The ones that were not chosen. */
    private const string TOP_REST = '(?:the (?:rest|others?|remaining cards|other cards?|rest of (?:the|those) (?:revealed |exiled )?cards|rest of the cards revealed this way)|all other cards revealed this way)';

    /** Where a card can go. */
    private const string TOP_PLACE = "(?:into (?:their|your) library third from the top|into (?:your|their|its owner's|that player's) (?:hand|graveyard)|into exile(?! until)|onto the battlefield(?: tapped(?: and attacking)?)?(?: face down(?: manifested| cloaked)?)?(?: under (?:your|an opponent's|their) control)?(?: with \w+ [^.,]+? counters? on it)?"
        ."|(?:back )?on (?:the )?top(?: of (?:your|their|that|that player's) library)?(?: in any order)?|into exile with an? \\w+ counter on it|into exile until CARDNAME leaves the battlefield|as discarded|aside for its owner|on the bottom(?: of (?:your|their|that|that player's) library)?(?: in (?:a random|any) order)?|back in any order|back)";

    /** How such an effect starts, wherever it is in a sentence. */
    private const string TOP_STARTS = "(?:(?:separate all |take the (?=found |exiled |aimed |cards they own )|(?:you|an opponent) separates? those cards into |look at (?:your graveyard|a graveyard|an opponent's graveyard|other cards in (?:your|a) graveyard|the milled cards|what was (?:buried|discarded)|own cards buried)\\b|(?:you may |(?:target opponent|target player|that player|each player|each opponent|defending player|its controller|its owner|that \\w+'s controller) )?(?:(?:look(?:s)? at|reveals?|exiles?) (?:the (?:top|bottom) |that many cards from the (?:top|bottom) )|(?:reveals?|exiles?) cards from the top of ))"
        .'|'.self::HAND_STARTS.')';

    /**
     * Several sentences about the same cards as the one they are.
     *
     * @param string[] $sentences
     *
     * @return string[]
     */
    private static function topTogether(array $sentences): array
    {
        $sentences = array_merge([], ...array_map(fn (string $sentence) => explode("\n", self::faceDownWords($sentence)), $sentences));
        foreach ($sentences as $i => $sentence) {
            // Only what follows makes one of what is taken from a graveyard and what is said about it; see topEffects().
            $said = self::graveyardWords($sentence, $sentences[$i - 1] ?? '');
            if ($said !== $sentence && isset($sentences[$i + 1]) && preg_match('/^(?:then |it |that |if you (?:do|don\'t|can\'t)\\b|they |sacrifice it|exile it)/i', $sentences[$i + 1]) || $said !== $sentence && str_contains($said, 'milled cards')) {
                $sentences[$i] = $said;
            }
        }
        for ($i = 0; $i < count($sentences) - 1; $i++) {
            if (! preg_match('/^(.*?)\b('.self::TOP_STARTS.'.*)$/i', $sentences[$i], $m) || str_contains($sentences[$i], '"')) {
                continue;
            }
            for ($most = count($sentences) - 1; $most > $i; $most--) {
                $whole = $m[2].'. '.implode('. ', array_slice($sentences, $i + 1, $most - $i));
                // `Doing its controller reveals cards …. They may cast that card …`: see DoneByText.
                if (self::topCards($whole) !== null || preg_match('/\bdoing $/i', $m[1]) && self::doneBy("doing {$whole}") !== null) {
                    array_splice($sentences, $i, $most - $i + 1, [$m[1].$whole]);

                    break;
                }
            }
        }

        return $sentences;
    }

    /**
     * `Mill three cards, then return a creature card from your graveyard to
     * the battlefield.`: nothing is a target, so the card is chosen as that
     * happens, among all there are, as cards from the top of a library are.
     *
     * @param string $sentence
     * @param string $before   The sentence before, which `them` can be about.
     *
     * @return string
     */
    private static function graveyardWords(string $sentence, string $before = ''): string
    {
        // `return a nonland card of an opponent's choice from your graveyard to your hand`
        $theirs = (string) preg_replace("/^(.*?\\b(?:then |, )|)return (an? (?:[\\w-]+ )*?card) of an opponent's choice from your graveyard to your hand\$/i", '$1look at your graveyard. An opponent chooses $2 from among them. Put that card into your hand', $sentence, 1, $chosen);
        if ($chosen > 0) {
            return $theirs;
        }
        $what = '(?<what>(?:an?|another|up to \w+|two|three|any number of|all) (?:(?!\btarget|\bfrom\b|\brandom\b)[^."])*?\bcards?\b(?:(?!\bfrom\b)[^."])*?)';
        $where = '(?:from (?<whose>your|a|an opponent\'s) graveyard|(?<milled>from among (?:them|the milled cards|(?:the )?cards milled this way|those cards)|milled this way)|(?<done>put into (?:a|your) graveyard|discarded) this way)';
        // `exile a card from a graveyard`
        if (preg_match("/^(?<start>.*?\\b(?:then |do, |, )|(?:.+, )?)(?<may>you may )?exile {$what} from (?<of>a|an opponent's) graveyard\$/is", $sentence, $m) && stripos($m['what'], 'all ') !== 0) {
            return ($m['start'] === 'Then ' ? '' : $m['start']).'look at '.(stripos($m['what'], 'another ') === 0 ? 'other cards in ' : '')."{$m['of']} graveyard. ".($m['may'] === '' ? 'Exile' : 'You may exile').' '.preg_replace('/^another /i', 'a ', $m['what']).' from among them';
        }
        if (! preg_match("/^(?<start>.*?\\b(?:then |do, |, )|(?:.+, )?)(?<may>you may )?(?:you )?(?:return|put) {$what} {$where} (?:to|onto|into|on) (?<to>.+)$/is", $sentence, $m)) {
            return $sentence;
        }
        $kept = ($m['milled'] ?? '').($m['done'] ?? '');
        if ($kept === '' && stripos($m['what'], 'all ') === 0) {
            // Read as one effect on all of them; see GraveyardText.
            return $sentence;
        }
        // Whatever is in the graveyard of someone else is theirs, but on the battlefield.
        if (in_array($m['whose'], ['a', 'an opponent\'s'], true) && ! preg_match('/^the battlefield\b.* under your control\b/', $m['to'])) {
            return $sentence;
        }
        if (($m['milled'] ?? '') !== '' && ! preg_match('/\bmills? /i', str_contains($m['milled'], 'mill') ? 'mill ' : $m['start'].$before)) {
            return $sentence;
        }
        $to = preg_match('/^(?:your hand|the battlefield)\b/', $m['to'], $goes) ? ($goes[0] === 'your hand' ? 'into ' : 'onto ').$m['to'] : (str_starts_with($m['to'], 'top') || str_starts_with($m['to'], 'the') ? "on {$m['to']}" : null);

        return $to === null ? $sentence : ($m['start'] === 'Then ' ? '' : $m['start']).'look at '.($kept === '' ? (stripos($m['what'], 'another ') === 0 ? 'other cards in ' : '')."{$m['whose']} graveyard" : (($m['milled'] ?? '') === '' ? ['put into your graveyard' => 'own cards buried', 'discarded' => 'what was discarded'][strtolower($m['done'])] ?? 'what was buried' : 'the milled cards')).'. '.($m['may'] === '' ? 'Put' : 'You may put')." ".preg_replace('/^another /', 'a ', $m['what'])." from among them {$to}";
    }

    /**
     * `Reveal the top card of your library. … It gains haste.`: about that card, but not read with the rest above.
     *
     * @param string  $sentence
     * @param array[] $effects  What the sentences before do.
     *
     * @return bool
     */
    private static function isAboutTop(string $sentence, array $effects): bool
    {
        return in_array('top', array_column($effects, 'type'), true) && preg_match('/^(?:then )?(?:it|its|that card|that creature|that permanent)\b/i', $sentence) === 1;
    }

    /**
     * Such an effect on its own, or after something else: `Scry 2, then reveal the top card of your library.`
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function topEffects(string $sentence): ?array
    {
        $sentence = self::graveyardWords(self::faceDownWords($sentence));
        if (($found = self::topCards($sentence)) !== null) {
            return $found;
        }
        if (! preg_match('/^(.+?)(?:,? then|,? and) ('.self::TOP_STARTS.'.+)$/i', $sentence, $m) || ($found = self::topCards($m[2])) === null) {
            return null;
        }
        $before = self::sentenceEffects($m[1]);

        // Whose library it is can be what came before.
        return $before === null || ($found[0]['sameTarget'] ?? false) && array_column($before, 'target') === [] || isset($found[0]['target']) && array_column($before, 'target') !== [] ? null : [...$before, ...$found];
    }

    /**
     * `Look at the top four cards of your library. You may reveal a creature card from among them and put it into your hand. Put the rest …`
     *
     * @param string $text
     *
     * @return array[]|null
     */
    private static function topCards(string $text): ?array
    {
        // Lesser than what? Nothing here says.
        if (str_contains($text, 'with lesser ')) {
            return null;
        }
        $who = "(?<may>you may )?(?:(?<who>target opponent|target player|that player|each player|each opponent|defending player|its controller|its owner|CARDNAME's owner|that \\w+'s controller) )?";
        $text = (string) preg_replace('/\bthat many cards from the (top|bottom) of /i', 'the $1 that_many cards of ', $text);
        if (preg_match("/^{$who}(?<how>look(?:s)? at|reveals?|exiles?) the (?<end>top|bottom) (?:card|(?<n>X plus one|twice X|\\w+) cards) of (?<whose>your|their|that player's|an opponent's|target opponent's|target player's|each player's|that|its (?:owner|controller)'s) library(?<down> face down(?: SEEN)?)?(?:, where X is (?<x>.+?)(?=\$|\\. |, then ))?(?<then>.*)\$/i", $text, $m)) {
            if ($m['down'] !== '' && stripos($m['how'], 'exile') !== 0) {
                return null;
            }
            // `You may look at that card for as long as it remains exiled. You may play …`: whoever may play it may look.
            $m['then'] = (string) preg_replace('/^\\. You may look at (?:and (?=play )|(?:it|them|that card|those cards) for as long as (?:it|they|those cards) remains? exiled\\. (?:You may (?=play )))/', '. You may ', $m['then'], 1);
            $count = $m['n'] === '' ? 1 : ($m['n'] === 'that_many' ? ['xIs' => 'that_many'] : self::amount($m['n']));
            if ($m['x'] !== '') {
                // Whose power "its" is, when nothing else was named: the card's own.
                $x = $count === 'X' && ($x = self::quantity($m['x'])) !== null ? self::pointed([['type' => 'top', 'xIs' => $x]]) : null;
                $count = $x === null ? null : ['xIs' => $x[0]['xIs']];
            }
            if (in_array($m['n'], ['X plus one', 'twice X'], true)) {
                $count = '#X';
            }
            if ($count === null || $count === 0) {
                return null;
            }
            $top = ($count === '#X' ? ['xIs' => $m['n'] === 'twice X' ? '2 * x' : 'x + 1'] : []) + ['type' => 'top', 'how' => strtolower(rtrim(explode(' ', $m['how'])[0], 's')), 'count' => $count] + ($m['down'] === '' ? [] : ['down' => str_ends_with($m['down'], 'SEEN') ? 'seen' : true]) + (strtolower($m['end']) === 'bottom' ? ['bottom' => true] : []);
        } elseif (preg_match("/^{$who}(?<how>exile)s? cards from the top of (?<whose>your|their|that player's) library until (?:you|they|that player) (?:exiles?|have exiled|has exiled) cards with total mana value (?<total>\\d+) or (?:greater|more)(?: this way)?(?<then>(?:[.,].*)?)\$/i", $text, $m)) {
            $top = ['type' => 'top', 'how' => 'exile', 'until' => ['filter' => 'any', 'count' => (int) $m['total'], 'total' => true]];
        } elseif (preg_match("/^{$who}(?<how>reveal|exile)s? cards from the top of (?<whose>your|their|that player's|that) library until (?:you|they|that player) (?:reveal|exile)s? (?<n>an?|that many|\\w+) (?<kind>(?:[^.]+? )?cards?(?: with [^.,]+?)?)(?: or (?<most>\\w+) cards)?(?:, where X is (?<x>.+?)(?=\$|\\. |, then ))?(?<then>(?:[.,] | and ).+|\\.?)\$/i", $text, $m)) {
            $count = in_array($m['n'], ['a', 'an'], true) ? 1 : ($m['n'] === 'that many' ? ['xIs' => 'that_many'] : self::amount($m['n']));
            if ($m['x'] !== '') {
                $x = $count === 'X' && ($x = self::quantity($m['x'])) !== null ? self::pointed([['type' => 'top', 'xIs' => $x]]) : null;
                $count = $x === null ? null : ['xIs' => $x[0]['xIs']];
            }
            // `until they reveal an artifact card or X cards`, whichever comes first.
            $most = $m['most'] === '' ? null : self::amount($m['most']);
            if ($count === null || $count === 0 || $m['most'] !== '' && $most === null || ($kind = self::searchedCard($m['kind'])) === null || isset($kind['same'])) {
                return null;
            }
            $top = ['type' => 'top', 'how' => strtolower($m['how']), 'until' => $kind + ['count' => $count] + ($m['most'] === '' ? [] : ['most' => $most])];
        } elseif (preg_match('/^look at (your graveyard|a graveyard|an opponent\'s graveyard|other cards in (?:your|a) graveyard|the milled cards|what was (?:buried|discarded)|own cards buried)(\..+)$/i', $text, $m)) {
            // See graveyardWords().
            $m = ['may' => '', 'who' => '', 'whose' => 'your', 'then' => $m[2], 'grave' => explode(' ', strtolower($m[1]))[0], 'of' => strtolower($m[1])];
            $top = ['type' => 'top', 'how' => 'grave', 'count' => 0] + ['your' => [], 'a' => ['any' => true], 'an' => ['any' => true, 'theirs' => true], 'the' => ['milled' => true], 'what' => ['done' => str_ends_with(strtolower($m['of'] ?? ''), 'discarded') ? 'discarded' : 'binned', 'any' => true], 'own' => ['done' => 'binned'], 'other' => ['other' => true] + (str_ends_with($m['of'], 'a graveyard') ? ['any' => true] : [])][$m['grave']];
        } elseif (($hand = self::handSeen($text)) !== null) {
            [$top, $m] = $hand;
        } elseif (($piles = self::separated($text)) !== null) {
            [$top, $m] = [$piles[0], ['may' => '', 'who' => '', 'whose' => 'your', 'then' => $piles[1]]];
        } else {
            return null;
        }
        [$who, $whose] = [strtolower($m['who']), strtolower($m['whose'])];
        $top += match (true) {
            $who === '' && $whose === 'your' => [],
            $who === '' && ($whose === "target opponent's" || $whose === "target player's") => ['whose' => 'target', 'target' => self::TARGETS[substr($whose, 0, -2)]],
            $who === '' && $whose === "each player's" => ['whose' => 'player'],
            $who === '' && $whose === "an opponent's", $whose === "each opponent's" => ['whose' => 'opponent'],
            $who === '' && $whose !== 'their' => ['whose' => 'target', 'sameTarget' => true],
            // `Whenever CARDNAME deals combat damage to a player, exile the top X cards of their library`
            $who === '' => ['whose' => 'target', 'sameTarget' => true],
            $whose !== 'their' => ['type' => null],
            $who === 'each player', $who === 'each opponent' => ['who' => substr($who, 5)],
            // With two players there is only one.
            $who === 'defending player' => ['who' => 'opponent'],
            $who === "cardname's owner" => ['who' => 'owner'],
            $who === 'target player', $who === 'target opponent' => ['who' => 'target', 'target' => self::TARGETS[$who]],
            default => ['who' => 'target', 'sameTarget' => true],
        };
        if ($whose !== 'their' && $who !== '') {
            return null;
        }
        $may = $m['may'] !== '';
        // Thieves' Auction: the same again, until there are no more.
        $m['then'] = (string) preg_replace('/\. Repeat this until no cards are left(?=\.?$)/i', '', $m['then'], 1, $rounds);
        $top += $rounds > 0 ? ['rounds' => true] : [];
        // Nothing of it happens unless they do.
        $then = $may ? (string) preg_replace('/^(\.| and [^.]+\.) If you do, /', '$1 ', $m['then'], 1) : $m['then'];
        if (($acts = self::topActs($then, $top)) === null) {
            return null;
        }
        $acts = [...$m['acts'] ?? [], ...$acts];
        // Nobody would do it for nothing, and an effect with a target of its own says so before.
        $aimed = array_merge(...array_map(fn (array $act) => isset($act['target']) ? [$act['target']] : array_column($act['do'] ?? [], 'target'), $acts), ...[[]]);
        if (count($aimed) > 1 || $aimed !== [] && (isset($top['target']) || isset($top['sameTarget']))) {
            return null;
        }
        // `Each player reveals the top card of their library. For each creature card revealed this way, …`: once, when all of them have.
        $after = [];
        while (in_array($top['who'] ?? $top['whose'] ?? null, ['player', 'opponent'], true) && ($does = end($acts)['do'] ?? []) !== []
            && count(array_filter($does, fn (array $effect) => ! isset($effect['target']) && preg_match('/\\bdid (?:revealed|milled|exiled) /', ($effect['did'] ?? '').' '.($effect['ifCondition'] ?? '')))) === count($does)) {
            array_pop($acts);
            $after = [...$does, ...$after];
        }
        $top += ($aimed === [] ? [] : ['target' => $aimed[0]]) + ['acts' => $acts];
        // To look costs nothing, so only what can't be declined later is asked for before.
        $asks = $may && ($top['how'] !== 'look' || array_filter($acts, fn (array $act) => ! ($act['may'] ?? false) && ($act['when'] ?? null) !== 'took') !== []);

        return $asks ? [['type' => 'optional_cost', 'text' => 'You may '.lcfirst(str_replace(['THATONE', 'THAT'], 'that creature', explode('. ', substr($text, 8))[0])), 'mana' => '', 'items' => [], 'then' => [$top, ...$after]] + array_intersect_key($top, ['target' => true])] : [$top, ...$after];
    }

    /**
     * What is done with the cards, one thing after the other.
     *
     * @param string $then Such as `. Put one of them into your hand and the rest into your graveyard`.
     * @param array  $top  How the cards were found.
     *
     * @return array[]|null
     */
    private static function topActs(string $then, array $top): ?array
    {
        [$card, $among, $rest, $place] = [self::TOP_CARD, self::AMONG, self::TOP_REST, self::TOP_PLACE];
        $one = ($top['count'] ?? null) === 1;
        $acts = $waits = [];
        $fits = $last = null;
        while (trim($then, '. ') !== '') {
            if (! preg_match('/^(?:[.,;] | )(?:and )?(?:then )?(.+)$/i', $then, $m)) {
                return null;
            }
            $then = $m[1];
            // `If that card has mana value 3 or less, it enters with three additional +1/+1 counters on it.`
            if ($last !== null && ($acts[$last]['to'] ?? null) === 'battlefield' && ($more = self::topMore($then)) !== null) {
                $acts[$last]['more'] = $more[0];
                $then = substr($then, strlen($more[1]));

                continue;
            }
            // `If it's a land card, …`, `If you don't put the card into your hand, …`: what the next act waits for.
            $held = ($top['until']['count'] ?? null) === 1 && ! isset($top['until']['total']) || array_filter($acts, self::holdsOne(...)) !== [];
            if ($waits === []) {
                $chosen = $last !== null && isset($acts[$last]['slots']);
                if ($held && ($about = self::aboutHeld($then, $m, $fits)) !== null) {
                    [$waits, $fits] = $about;
                } elseif ($fits !== null && preg_match('/^Otherwise, /', $then, $m)) {
                    $waits = match (array_keys($fits)) {
                        // `If an instant card is exiled this way, … Otherwise, …`: also when no card is.
                        ['fits', 'way'] => ['misfit' => $fits['fits'], 'orNone' => true],
                        ['fits'] => ['misfit' => $fits['fits']],
                        ['misfit'] => ['fits' => $fits['misfit']],
                        default => null,
                    };
                    $waits = isset($waits['orNone']) && ($acts[$last ?? -1]['when'] ?? null) === 'took' ? $waits + ['when' => 'held'] : $waits;
                } elseif ($one && preg_match("/^if (?:it|that card|the card) isn't (an? .+?card), /i", $then, $m)) {
                    $waits = $fits = ($kind = self::topKind($m[1])) === null || isset($kind['kin']) ? null : ['misfit' => $kind['fits']];
                } elseif (preg_match("/^if (?:(?:it's|it is|that card is|the card is|the (?:revealed|exiled) card is) (.+?)|(it|that card) shares a creature type with CARDNAME), (?=\\w)/i", $then, $m) && $one && self::endsKind($m[0], $then, $m)) {
                    $waits = $fits = $m[1] === '' ? ['kin' => true] : self::topKind($m[1]);
                } elseif (preg_match('/^if (?:you (?:revealed|exiled) )?(an? .+?card(?: with [^,.]+?)?|a card (?:with [^,.]+?|named CARDNAME))s? (?:(?:is|was) (?:revealed|exiled) )?this way, /i', $then, $m)) {
                    $fits = ($kind = self::topKind($m[1])) === null || isset($kind['kin']) ? null : $kind + ['way' => true];
                    $waits = $kind === null ? null : $kind + ($last !== null && ($top['how'] === 'hand' || $acts[$last]['to'] === 'stay') ? ['when' => 'took'] : []);
                } elseif ($chosen && preg_match('/^if (?:you|they|that player) (?:do(?:es)?n\'t|did(?:n\'t| not)|do not|can\'t)(?: (?:put|reveal|exile|play) .+?)?, |^if you put no cards into your hand this way, /i', $then, $m)) {
                    $waits = ['when' => 'none'];
                } elseif (($chosen || $top['how'] === 'hand') && in_array(true, array_column($acts, 'may'), true) && preg_match('/^if (?:you|they) do, /i', $then, $m)) {
                    $waits = ['when' => 'took'];
                } elseif ($chosen && preg_match("/^if you put (a card|an? .+?card|it|that card|the card) {$place}(?: this way)?, /i", $then, $m)) {
                    $waits = str_starts_with($m[1], 'a ') || str_starts_with($m[1], 'an ') ? ($m[1] === 'a card' ? [] : self::topKind($m[1])) : [];
                    $waits = $waits === null ? null : $waits + ['when' => 'took'];
                } else {
                    $m = [];
                }
                if ($waits === null) {
                    return null;
                }
                if ($m !== []) {
                    $then = ' '.substr($then, strlen($m[0]));

                    continue;
                }
            }
            // `…, then you put the creature card onto the battlefield under your control`, when another player revealed them.
            $mine = preg_match('/^you put the \w+ card (?=onto the battlefield under your control\b)/', $then, $m) === 1 && isset($top['who'], $top['until']);
            $then = $mine ? 'put that card '.substr($then, strlen($m[0])) : $then;
            // `You put that card onto the battlefield under your control`: just as well.
            $mine = $mine || isset($top['who']) && preg_match('/^(?:you )?put [^.,]+ onto the battlefield(?: tapped)? under your control\b/i', $then) === 1;
            // `You may reveal it and put a quest counter on CARDNAME.`
            $then = (string) preg_replace("/^(you may reveal {$card}) and (?!puts? {$card} )/i", '$1. If you do, ', $then);
            // `they lose 1 life`, of a card of their hand.
            $then = $top['how'] === 'hand' && isset($top['whose']) ? (string) preg_replace('/^they (draw|lose|gain|create) /', 'that player $1s ', $then) : $then;
            $then = $top['how'] === 'hand' && preg_match('/^that player (?:draw|lose|gain|create)s /i', $then) ? $then : (string) preg_replace('/^(?:that player|the player|they|you) (?!may |lose |gain |draw |discard |sacrifice |get )/i', '', $then);
            // Which cards "that card" is.
            $those = match (true) {
                $held && (($waits['when'] ?? null) === 'held' || ($waits['when'] ?? null) === 'none' && ! $one) => 'held',
                $last !== null && in_array($acts[$last]['to'], ['stay', 'exile'], true) => 'took',
                // `Put it into your graveyard. If it's a creature card, put it onto the battlefield.`
                $last !== null && $acts[$last] === ['to' => 'graveyard', 'all' => 'left'] => 'buried',
                isset($top['until']) => 'hits',
                default => 'left',
            };
            $actor = self::topActor($then);
            // `If CARDNAME was kicked, put two of those cards into your hand instead.`
            $under = $waits === [] && $fits === null ? self::topIf($then, end($acts)['if'] ?? null) : null;
            $actor = $actor === [] && $under !== null ? self::topActor($then) : $actor;
            if (($under[1] ?? false) && ($last === null || isset($acts[$last]['if']))) {
                return null;
            }
            if (($piles = self::pileActs($then, isset($acts[0]['piles']))) !== null) {
                if ($waits !== [] || ! isset($piles[0][0]['piles']) && $last === null) {
                    return null;
                }
                array_push($acts, ...$piles[0]);
                $last = array_key_last($acts) - (($piles[0][1]['rest'] ?? false) ? 1 : 0);
                $then = substr($then, strlen($piles[1]));

                continue;
            }
            $act = $after = null;
            // `CARDNAME deals 5 damage to that creature. The other can't block this turn.`: what was not chosen, where it is.
            if ($last !== null && $acts[$last]['to'] === 'stay' && $waits === [] && preg_match('/^the others? ([^.]+)(?=$|\.)/i', $then, $m)) {
                if (($does = self::doneToOne("That creature {$m[1]}")) === null) {
                    return null;
                }
                $acts[] = ['do' => $does, 'others' => true];
                $then = substr($then, strlen($m[0]));

                continue;
            }
            $then = (string) preg_replace("/^discards? ({$card})/i", 'put $1 as discarded', $then);
            // `Exile one of them face down with a hatching counter on it`
            $then = (string) preg_replace('/^((?:you may )?)exiles? ([^.,]+?)( face down)? (with an? \w+ counter on it)(?=$|[.,] | and )/i', '$1put $2 into exile $4$3', $then);
            $then = (string) preg_replace('/^((?:you may )?puts? [^.,]+? into exile with an? \w+ counter on it) face down(?=$|[.,] | and )/i', '$1', $then, 1, $hidden);
            // `Exile one of them face down`
            $then = (string) preg_replace('/^((?:you may )?exiles? [^.,]+?) face down(?=$|[.,] | and )/i', '$1', $then, 1, $down);
            $down += $hidden;
            // `You may play one of those cards this turn.`, once they are exiled; see PlayText.
            $play = self::mayPlay($then);
            if (($each = self::topForEach($then)) !== null) {
                [$act, $m] = [$each[0], [$each[1]]];
            } elseif ($play !== null) {
                if ($top['how'] !== 'exile' && ($last === null || $acts[$last]['to'] !== 'exile') && $play[0]['lasts'] !== 'now' || isset($play[0]['linked']) || array_intersect_key($play[0], self::PLAY_ZONES) !== []) {
                    return null;
                }
                [$rule, $length] = $play;
                $m = [substr($then, 0, $length)];
                $act = ['play' => array_diff_key($rule, ['rest' => true]), 'all' => str_contains($m[0], ' from among the other cards') ? 'others' : $those];
                // `Then put the exiled cards that weren't cast this way on the bottom of your library.`: those that never could be, too.
                // `If you don't cast it, put it into your hand.`: also when it was not of the kind that could be.
                $after = ($rule['rest'] ?? false) || $waits !== [] && isset($rule['else']) ? ['to' => $rule['else']] : null;
            } elseif (preg_match('/^put a card of each color pair from among them into your hand(?=$|[.,] | and )/i', $then, $m)) {
                // Niv-Mizzet Reborn: one that is exactly those two colors, for each two.
                $pairs = array_merge(...array_map(fn (int $i) => array_map(fn (string $other) => 'hues:2&color:'.'WUBRG'[$i].'&color:'.$other, array_slice(str_split('WUBRG'), $i + 1)), range(0, 3)));
                $act = ['to' => 'hand', 'slots' => array_map(fn (string $pair) => ['filter' => $pair, 'count' => 1], $pairs)];
            } elseif (preg_match("/^(you may |(?:that player|they) may )?(reveal|put|choose|exile)s? (?!all\\b|the \\w+ cards )(a random |)([^.]+?) {$among}( with (?:mana value|power|toughness) .+?)?(?: and puts? {$card} ({$place})| ({$place}))?(?=\$|[.,] | and )/i", $then, $m)
                && ! preg_match("/^{$card}$/i", $m[4])) {
                $m += [5 => '', 6 => '', 7 => ''];
                $what = self::searchedFor(($m[3] === '' ? '' : 'a ').$m[4].$m[5]);
                $to = self::topPlace($m[6].$m[7] !== '' ? $m[6].$m[7] : (strtolower($m[2]) === 'exile' ? 'into exile' : ''));
                if ($what === null || $to === null || $to['to'] === 'stay' && strtolower($m[2]) === 'put' || array_filter($what['slots'], fn (array $slot) => isset($slot['same'])) !== []) {
                    return null;
                }
                unset($what['least']);
                $act = $to + $what + ($m[1] !== '' || str_contains($m[4], 'up to ') || $what['slots'][0]['count'] === 'any' ? ['may' => true] : []) + (strtolower($m[2]) === 'reveal' ? ['reveal' => true] : [])
                    + ($m[3] === '' ? [] : ['random' => true]);
            } elseif (preg_match("/^puts? (?:all|the) (?!other |rest |revealed )([^.]+?cards?|cards that have an Adventure) {$among}( with (?:mana value|power|toughness) .+?)? ({$place})(?=\$|[.,] | and )/i", $then, $m)) {
                $kind = $m[1] === 'cards' && $m[2] === '' ? ['filter' => 'any'] : self::searchedCard($m[1].$m[2]);
                if ($kind === null || isset($kind['same']) || ($to = self::topPlace($m[3])) === null) {
                    return null;
                }
                $act = $to + ['slots' => [$kind + ['count' => 'any']], 'every' => true];
            } elseif (preg_match("/^(you may )?(put|exile|choose)s? (up to )?(any number|\\w+)(?: of (?:them|those cards|the revealed cards|(those \\w+ cards)))?(?<lot> at random)?(?: (?<place>{$place}))?(?: paying (?<life>\d+) life for each|(?<whole> as one))?(?=\$|[.,] | and )/i", $then, $m) && ! preg_match('/^(?:it|them|that|those|the|all|your|their|cards?)$/i', $m[4])
                && ($count = strtolower($m[4]) === 'any number' ? 'any' : self::amount($m[4])) !== null && $count !== 0) {
                $to = self::topPlace(($m['place'] ?? '') !== '' ? $m['place'] : (strtolower($m[2]) === 'exile' ? 'into exile' : ''));
                if ($to === null || $to['to'] === 'stay' && ! isset($to['kept']) && strtolower($m[2]) === 'put') {
                    return null;
                }
                $act = $to + ['slots' => [['filter' => 'any', 'count' => $count]]] + (($m['lot'] ?? '') === '' ? [] : ['random' => true]) + (($m[5] ?? '') !== '' && isset($top['until']) ? ['of' => 'hits'] : []) + ($m[1].$m[3] !== '' || $count === 'any' ? ['may' => true] : [])
                    // `For each of those cards, put that card into your graveyard unless you pay 2 life.`, `You may put those cards into your hand.`: all of them or none.
                    + (($m['life'] ?? '') === '' ? [] : ['life' => (int) $m['life']]) + (($m['whole'] ?? '') === '' ? [] : ['whole' => true]);
            } elseif (preg_match("/^(you may |(?:the|that) player may )?(?:(reveal) {$card} and )?(?:puts? {$card} ({$place})|exile {$card}|(reveal) {$card})(?: if (?:it's|it is) (an? [^.]+?cards?(?: with [^.,]+)?))?(?=\$|[.,] | and )/i", $then, $m)) {
                $m += [1 => '', 2 => '', 3 => '', 4 => '', 5 => ''];
                $to = self::topPlace($m[3] !== '' ? $m[3] : ($m[4] === '' ? 'into exile' : ''));
                $if = $m[5] === '' ? [] : self::topKind($m[5]);
                if ($to === null || $if === null || $if !== [] && $waits !== []) {
                    return null;
                }
                [$waits, $fits] = $if === [] ? [$waits, $fits] : [$if, $if];
                // `… until they reveal a land card, then puts those cards into their graveyard`: all of them, that one too.
                if ($those === 'hits' && preg_match('/ (?:them|those cards|the revealed cards)\b/i', $m[0]) && ! preg_match("/^,? and (?:puts? )?{$rest} /i", substr($then, strlen($m[0])))) {
                    $those = 'left';
                }
                // A choice about the one card there is.
                if ($m[1] !== '' && ! $one && ! $held) {
                    return null;
                }
                $act = $to + ($m[1] === '' ? ['all' => $those] : ['slots' => [['filter' => 'any', 'count' => 1]], 'may' => true] + ($held && ! $one ? ['of' => 'held'] : [])) + ($m[2].$m[4] !== '' ? ['reveal' => true] : []);
            } elseif (preg_match('/^put the rest of the exiled cards into your hand(?=$|[.,] )/i', $then, $m) && isset($acts[array_key_last($acts) ?? -1]['play'], $acts[array_key_last($acts)]['if'])) {
                // What could be cast and was not goes there afterwards, and all of them at once when none could be.
                $acts[array_key_last($acts)]['play']['else'] = 'hand';
                $act = ['do' => [['type' => 'from_exile', 'of' => 'now {any}', 'to' => 'hand', 'ifCondition' => 'NOT '.$acts[array_key_last($acts)]['if']]]];
            } elseif (preg_match("/^(you may )?puts? (?:{$rest}|(all cards revealed this way|the revealed cards)) ({$place})(?=\$|[.,] )/i", $then, $m)) {
                $act = ($m[1] !== '' ? null : self::topPlace($m[3]));
                $act = $act === null ? null : $act + ['all' => 'left', 'rest' => true];
            } elseif (preg_match("/^shuffles? {$card} into your library(?=\$|[.,] )/i", $then, $m)) {
                $act = ['to' => 'shuffle', 'all' => $those];
            } elseif (preg_match("/^shuffles? (?:{$rest}|the revealed cards) into (?:your|their|that) library(?=\$|[.,] )/i", $then, $m) || preg_match('/^shuffles?(?: your library)?(?=$|[.,] )/i', $then, $m)) {
                $act = ['to' => 'shuffle', 'all' => 'left', 'rest' => true];
            } elseif ($waits !== [] || $last !== null || $top['how'] !== 'look') {
                // Anything else is an effect of its own, about the card or not.
                [$act, $length, $about] = self::topDoes($then, $acts[$last ?? -1]['to'] ?? 'stay', $waits !== [], $top['how'] === 'hand', $under !== null) ?? [null, 0, false];
                if ($about && $last !== null) {
                    $waits += ['when' => 'took'];
                }
                $m = [substr($then, 0, $length)];
                if ($act !== null && ($entry = array_diff_key($act, ['do' => true])) !== []) {
                    // `It gains haste. Sacrifice it at the beginning of the next end step.`: how it enters.
                    $acts[$last] += $entry;
                    $act = ['do' => $act['do']];
                    if ($act['do'] === []) {
                        $then = substr($then, $length);
                        $waits = [];

                        continue;
                    }
                }
            }
            if ($act === null) {
                return null;
            }
            if ($down > 0) {
                if (($act['to'] ?? null) !== 'exile') {
                    return null;
                }
                $act['down'] = true;
            }
            if ($mine) {
                $act = ['under' => 'you'] + $act + (isset($act['slots']) ? [] : ['all' => 'hits']);
            }
            // `Put it onto the battlefield under their control`: of whoever puts it there.
            if (($act['theirs'] ?? false) && ($actor === []) !== str_contains($m[0], "under an opponent's control")) {
                return null;
            }
            if ($actor !== []) {
                if (! isset($act['slots'])) {
                    return null;
                }
                $act += $actor;
            }
            $then = substr($then, strlen($m[0]));
            // `… and the rest into your graveyard`
            if (! isset($act['do']) && ! isset($act['play']) && ! ($act['rest'] ?? false) && preg_match("/^,? and (?:puts? )?{$rest} ({$place})(?=\$|[.,] )/i", $then, $m)) {
                $after = self::topPlace($m[1]);
                if ($after === null || $waits !== []) {
                    return null;
                }
                $then = substr($then, strlen($m[0]));
            }
            // A second thing in the same sentence would wait for the same.
            if ($waits !== [] && ($waits['when'] ?? null) !== 'held' && preg_match('/^(?: and |, )/', $then)) {
                return null;
            }
            if ($under !== null) {
                $act['if'] = $under[0];
                if ($under[1]) {
                    // Before what it replaces, whose rest is then all that is left.
                    $acts[$last]['if'] = "ELSE {$under[0]}";
                    array_splice($acts, $last++, 0, [$act]);
                    if ($after !== null) {
                        return null;
                    }

                    continue;
                }
            }
            $acts[] = $act + $waits;
            // `If …, put the revealed cards onto the battlefield. Otherwise, put the revealed cards into your hand.`: the same cards.
            if (! isset($act['do']) && ! isset($act['play']) && ! isset($act['if']) && (! ($act['rest'] ?? false) || $act['to'] === 'battlefield' && preg_match('/^\. It gains /', $then))) {
                $last = array_key_last($acts);
            }
            if ($after !== null) {
                $acts[] = $after + ['all' => 'left', 'rest' => true];
            }
            $waits = [];
        }

        foreach ($acts as $i => $act) {
            // `You may cast one of them … Put the rest on the bottom`: what was not cast is of the rest.
            $rest = isset($act['play']) && $act['play']['lasts'] === 'now' ? array_values(array_filter(array_slice($acts, $i + 1), fn (array $later) => $later['rest'] ?? false))[0] ?? null : null;
            if ($rest !== null) {
                $acts[$i]['play'] += ['else' => $rest['to']];
            }
        }

        return $waits === [] ? $acts : null;
    }

    /** Makes `If it's an artifact, creature, or land card, ` end where the kind of card does. */
    private static function endsKind(string $found, string $then, array &$m): bool
    {
        if ($m[1] === '' || $m[1] === 'snow') {
            return true;
        }
        // The first comma after `card`, or after what follows it.
        if (! preg_match("/^(if (?:it's|it is|that card is|the card is|the (?:revealed|exiled) card is) )(an? .*?\\bcard(?: with [^,]+| that [^,]+| of the chosen type)?), (?=\\w)/i", $then, $all)) {
            return false;
        }
        $m = [$all[0], $all[2]];

        return true;
    }

    /**
     * `a creature card with mana value 3 or less`, `snow`: a kind of card to wait for.
     *
     * @param string $words
     *
     * @return array|null
     */
    private static function topKind(string $words): ?array
    {
        if ($words === 'snow') {
            return ['fits' => 'snow'];
        }
        $kin = [];
        if (preg_match('/^(.+ card) that shares a creature type with a creature you control$/', $words, $m)) {
            [$words, $kin] = [$m[1], ['kin' => 'yours']];
        }
        // `If it has the same name as a card in your graveyard, …`
        if (preg_match('/^a card( with the same name as .+| named CARDNAME)$/', $words, $m) && ($named = NameText::limit($m[1])) !== null && $named[1] === strlen($m[1])) {
            return ['fits' => implode('&', $named[0])];
        }
        // `an instant card or a card with flash`
        if (preg_match('/^(an? \w+ card) or (a card with \w+)$/', $words, $m)) {
            $both = [self::topKind($m[1]), self::topKind($m[2])];

            return in_array(null, $both, true) || str_contains($both[0]['fits'].$both[1]['fits'], '&') ? null : ['fits' => "{$both[0]['fits']}|{$both[1]['fits']}"];
        }
        // `a land card or a creature card with mana value less than or equal to the number of loyalty counters on CARDNAME`
        if (preg_match('/^an? (\w+) card or an? (\w+) card with mana value less than or equal to (.+)$/', $words, $m)) {
            [$one, $other, $count] = [self::topKind("a {$m[1]} card"), self::topKind("a {$m[2]} card"), self::quantity($m[3])];

            return $one === null || $other === null || $count === null || str_contains($count, 'its:') || preg_match('/[&|]/', $one['fits'].$other['fits']) ? null
                : ['fits' => "{$one['fits']}|{$other['fits']}&{$one['fits']}|mv_le_#{$count}"];
        }
        $filter = self::searchedKind((string) preg_replace('/^an? /', '', $words));

        return $filter === null || $filter === 'any' ? null : ['fits' => $filter] + $kin;
    }

    /**
     * Where the cards go, and how they enter.
     *
     * @param string $words One of {@see self::TOP_PLACE}, or nothing.
     *
     * @return array|null
     */
    private static function topPlace(string $words): ?array
    {
        $words = strtolower($words);
        if (preg_match('/^onto the battlefield(.*)$/', $words, $m)) {
            // Of an opponent, who may be the one that puts it there.
            $how = self::howItEnters((string) preg_replace("/ under (?:an opponent's|their) control/", '', $m[1], 1, $theirs));

            return $how === null || ($how['under'] ?? 'you') !== 'you' ? null : ['to' => 'battlefield'] + array_diff_key($how, ['under' => true]) + ($theirs === 0 ? [] : ['theirs' => true]);
        }

        return match (true) {
            $words === '' => ['to' => 'stay'],
            // Struggle for Sanity: none of the cards any more.
            $words === 'aside for its owner' => ['to' => 'stay', 'kept' => true],
            str_ends_with($words, 'hand') => ['to' => 'hand'],
            str_ends_with($words, 'graveyard') => ['to' => 'graveyard'],
            $words === 'as discarded' => ['to' => 'discard'],
            $words === 'into exile until cardname leaves the battlefield' => ['to' => 'exile', 'until' => true],
            $words === 'into exile' => ['to' => 'exile'],
            (bool) preg_match('/^into exile with an? (\w+) counter on it$/', $words, $m) => ['to' => 'exile', 'counters' => [$m[1] => 1]],
            str_contains($words, 'bottom') => ['to' => 'bottom'],
            str_ends_with($words, ' third from the top') => ['to' => 'top', 'under' => 2],
            default => ['to' => 'top'],
        };
    }

    /**
     * Another effect at the start of a text, and how much of the text it is.
     *
     * @param string $text
     * @param string $where Where the card it can be about went.
     * @param bool   $waits Whether it waits for something; if not, it must be about the card.
     * @param bool   $hand  Whether the cards are of the hand of `that player`.
     * @param bool   $under Whether what was said is under a condition already, so that another begins its own sentence.
     *
     * @return array{0: array, 1: int, 2: bool}|null The last says whether it is about the card.
     */
    private static function topDoes(string $text, string $where, bool $waits, bool $hand = false, bool $under = false): ?array
    {
        $ends = [strlen($text)];
        for ($at = 0; ($at = strpos($text, '. ', $at)) !== false; $at++) {
            $ends[] = $at;
        }
        $first = $where === 'battlefield' ? 'Return target creature card from your graveyard to the battlefield.' : 'Exile target card from a graveyard.';
        foreach ($ends as $end) {
            $said = ucfirst(rtrim(substr($text, 0, $end), '.'));
            // Playing the card is an act of its own, and so is shuffling, which waits for nothing.
            if (preg_match('/\. (?:'.self::playWhile().', )?you may (?:play|cast) |\. Then shuffle$/i', $said)) {
                continue;
            }
            // The next card, and what is said about that one.
            if (! $waits && preg_match('/^(?:Exile|Reveal) the top card of your library\. /', $said)) {
                continue;
            }
            // `If it's a creature card, draw a card. You lose 1 life.`, `…, repeat this process. CARDNAME deals 1 damage …`: that is done in any case.
            if ($waits && preg_match('/\b9401\d life\. /', $said) || $waits && preg_match('/\. (?![^.]*\b(?:it|its|that|those|them|they|their|this way|do|don\'t|done|instead|otherwise|token|tokens|when|another|additional|also)\b)[^.]+$/i', $said)) {
                continue;
            }
            // `CARDNAME deals damage …. If the revealed card was a Mountain, CARDNAME deals double that damage instead.`: both are one thing.
            if (preg_match('/^\. If [^.]+ instead(?=\.|$)/', substr($text, $end))) {
                continue;
            }
            // `If CARDNAME isn't saddled, you lose life …. If CARDNAME is saddled, each opponent …`: a condition of its own.
            if ($under && preg_match('/\. If (?!you do|you don\'t)/', $said)) {
                continue;
            }
            // `… that player discards that card, then draws a card`
            if ($hand && preg_match('/\bthat player\b/i', $said) && ($does = self::effects("Target player loses 1 life. {$said}.")) !== null && count($does) > 1 && ($does[0]['type'] ?? null) === 'lose_life' && ($does[1]['theirs'] ?? null) === 'player') {
                return [['do' => array_slice($does, 1)], $end, false];
            }
            $said = (string) preg_replace("/\\bthe (?:revealed |exiled )?card's\\b/", "that card's", $said);
            // `target creature you control deals damage equal to its power`: not the card's.
            if (! preg_match('/\b(?:it|its|that card|that creature|that permanent)\b/i', (string) preg_replace(["/CARDNAME to its owner's/", '/\btarget creature you control deals damage equal to its power\b/'], '', $said))) {
                // `CARDNAME deals damage equal to the number of nonland cards revealed this way to any target. Put the revealed cards …`: about all of them, before what is left goes.
                if (($waits || $end < strlen(rtrim($text, '.')) && preg_match('/\b(?:revealed|exiled) this way\b/', $said) && (! str_contains($said, '. ') || preg_match('/^[^.]+\. If [^.]+ instead$/', $said))) && ($does = self::effects("{$said}.")) !== null) {
                    return [['do' => $does], $end, false];
                }

                continue;
            }
            // Equipment is attached to what it brought.
            if ($where === 'battlefield' && preg_match('/^(?:Then )?attach CARDNAME to (?:it|that creature)$/i', $said)) {
                return [['do' => [['type' => 'attach', 'sameTarget' => true]]], $end, true];
            }
            $before = self::effects($first)[0];
            // `… damage equal to that card's mana value to that creature`: not to the card.
            if ($where !== 'battlefield' && preg_match('/\bthat (?:creature|permanent)\b/', $said)) {
                continue;
            }
            $does = self::effects("{$first} {$said}.");
            if ($does === null || ($does[0]['type'] ?? null) !== $before['type'] || ($does[0]['target'] ?? null) !== $before['target'] || isset($does[0]['ifCondition'])) {
                continue;
            }
            $entry = array_diff_key($does[0], $before);
            if ($entry === [] ? count($does) === 1 : $where !== 'battlefield' || $waits) {
                continue;
            }

            // `Create a … token, then put a counter on it for each …`: about the token.
            return [['do' => array_slice($does, 1)] + $entry, $end, ! preg_match('/^(?:Then )?create [^.]+? token\b[^.]*, then put [^.]+ on it\b/i', $said)];
        }

        return null;
    }
}
