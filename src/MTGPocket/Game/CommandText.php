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
 * Reads what puts an emblem (rule 114) in the command zone:
 * `You get an emblem with "Creatures you control get +1/+1."`. Who becomes
 * the monarch (rule 724) is read by {@see OutcomeText}.
 *
 * What an emblem says is read as the text of a card, and kept as that text in
 * the effect `emblem`; {@see CommandZone} makes an object of it there. Who gets
 * it is read as who loses life is.
 *
 * What a spell or ability says of players for a while, `Your opponents can't
 * gain life this turn.`, is the same with `lasts`.
 *
 * @since 0.8.0
 */
trait CommandText
{
    /** What can be said by an emblem or for a while, as a made-up keyword that {@see CommandZone::rulers()} are asked for. */
    private const string RULES = '/^(?:no maximum hand size|players have no maximum hand size|look at top any time|look at face-down any time|look at their top any time|opponents hands revealed|play from top|lands from top|lands from graveyard|creatures from top|additional land|you have hexproof|you have shroud|life stays at \d+|life can\'t change|you can\'t lose the game|your opponents can\'t lose the game|you can\'t gain life|players can\'t gain life|players can\'t search libraries|permanents can\'t phase in|opponents can\'t gain life)$'
        .'|^(?:you protected |'.self::MAY_PLAY.'|'.self::FORBIDS.'|'.self::ENDOWS.'|'.self::UNCOUNTERED.'|'.self::FLASH.'|'.self::UNSPENT.'|'.self::LOYALTY.'|'.self::STANDS.'|counters \{|tokens times |entering \{|tapping )/';

    /**
     * A sentence that gives a player an emblem.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function commandEffects(string $sentence): ?array
    {
        // `That player can't gain life for the rest of the game.`: nothing takes an emblem away either.
        $for = [];
        if (preg_match('/^(?<who>(?:target|that) (?:player|opponent)) can\'t gain life (?<for>for the rest of the game|this turn)$/i', $sentence, $m)) {
            $m['text'] = "You can't gain life.";
            $for = $m['for'] === 'this turn' ? ['lasts' => 'turn'] : [];
        } elseif (preg_match('/^until end of turn, if (?<who>target player) would draw a card, instead that player skips that draw and you draw a card$/i', $sentence, $m)) {
            // Plagiarize: with two players you are that player's opponent, or that player, for whom nothing changes.
            [$m['text'], $for] = ['If you would draw a card, instead you skip that draw and each opponent draws a card.', ['lasts' => 'turn', 'others' => true]];
        } elseif (preg_match('/^the next time (?<who>(?:target|that) player|you) would draw a card this turn, instead (?<does>.+)$/i', $sentence, $m)) {
            // `The next time you would draw a card this turn, …`: what it says is so until it happens.
            $does = strtolower($m['who']) === 'you' ? $m['does'] : self::saidToYou((string) preg_replace('/^(?:they|that player) /', '', $m['does']).'.');
            if ($does === null) {
                return null;
            }
            [$m['text'], $for] = ['If you would draw a card, instead '.lcfirst(rtrim($does, '.')).'.', ['lasts' => 'turn', 'once' => true]];
        } elseif (preg_match('/^(?:(?<who>(?:target|that) player) skips|(?<you>skip)) each (?<what>draw step|main phase|combat phase) this turn$/i', $sentence, $m)) {
            [$m['text'], $m['who'], $for] = ["Skip your {$m['what']}s.", isset($m['you']) && $m['you'] !== '' ? 'you' : $m['who'], ['lasts' => 'turn']];
        } elseif (! preg_match('/^(?<who>.+) gets? an emblem with (?<first>'.self::QUOTED.')(?: and (?<second>'.self::QUOTED.'))?$/i', $sentence, $m)) {
            return null;
        }
        $text = $m['text'] ?? "={$m['first']}".(isset($m['second']) ? "\n={$m['second']}" : '');
        $who = self::plainSentence($m['who'].(strtolower($m['who']) === 'you' ? ' lose' : ' loses').' 1 life');

        return $who === null || count($who) !== 1 || $who[0]['type'] !== 'lose_life' ? null : [['type' => 'emblem', 'text' => $text] + $for + array_diff_key($who[0], ['type' => true, 'amount' => true])];
    }

    /**
     * What a player may or can't do for a while: `Until end of turn, players
     * can't gain life.`, `You may cast spells this turn as though they had
     * flash.` That is an emblem that goes away.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function rulesForNow(string $sentence): ?array
    {
        $sentence = (string) preg_replace('/^you gain ((?:hexproof|shroud|protection from [^.]+) until )/i', 'You have $1', $sentence);
        if (preg_match('/^(You have [^.]+) (until end of turn|until your next turn)$|^(.+) (for the rest of the game|for as long as you control CARDNAME)$/', $sentence, $m)) {
            [$when, $rule] = [end($m), ucfirst($m[3] ?? $m[1])];
        } elseif (preg_match('/^(until end of turn|until your next turn|until the end of your next turn|this turn), (.+)$/i', $sentence, $m)) {
            [$when, $rule] = [strtolower($m[1]), ucfirst($m[2])];
        } elseif (preg_match('/^(.+?) this turn(| as though they had flash| and your opponents can\'t win the game this turn| rather than only once| as though none of its loyalty abilities have been activated this turn)$/', $sentence, $m)) {
            [$when, $rule] = ['this turn', ucfirst($m[1]).str_replace(' this turn', '', $m[2])];
        } elseif (preg_match('/^(At the beginning of each combat) this turn(, .+)$/i', $sentence, $m)) {
            // `At the beginning of each combat this turn, untap all creatures that attacked this turn.`
            [$when, $rule] = ['this turn', ucfirst($m[1]).$m[2]];
        } elseif (preg_match('/^(If .+? '.self::WOULD_GO.') this turn(, .+)$/', $sentence, $m)) {
            [$when, $rule] = ['this turn', $m[1].$m[2]];
        } elseif (preg_match('/^(If a creature would enter the battlefield under an opponent\'s control) this turn(, .+)$/', $sentence, $m)) {
            [$when, $rule] = ['this turn', $m[1].$m[2]];
        } elseif (strcasecmp($sentence, "Each token that would be created under an opponent's control this turn is created under your control instead") === 0) {
            [$when, $rule] = ['this turn', 'If an opponent would create one or more tokens, those tokens are created under your control instead'];
        } elseif (preg_match('/^(You may cast spells from your hand) this turn( without paying their mana costs)$/i', $sentence, $m)) {
            [$when, $rule] = ['this turn', ucfirst($m[1].$m[2])];
        } elseif (preg_match('/^(.*\bspells\b.* costs? \{.+ to cast) until your next turn$/i', $sentence, $m)) {
            [$when, $rule] = ['until your next turn', ucfirst($m[1])];
        } elseif (preg_match('/^(.*\b(?:spells|abilities) (?:you|your opponents) (?:cast|activate)) this turn ((?:that .+ )?costs? \{.+)$/i', $sentence, $m)) {
            // `Artifact spells you cast this turn cost {1} less to cast.`
            [$when, $rule] = ['this turn', ucfirst("{$m[1]} {$m[2]}")];
        } else {
            return null;
        }
        // `If you control a creature with power 4 or greater, creatures can't block this turn.`: asked once, as anything else is.
        if (preg_match('/\btarget\b|CARDNAME|\bX\b|(?<!^The )"(?!legend rule"|(?<=legend rule") doesn)| — |^(?:All |Each )?[Oo]ther |\bother than that\b|THE OTHER TARGET|^If (?!.*\bwould\b)/', $rule) || ($says = self::rulesIn("{$rule}.")) === null || array_diff(array_column($says->triggered, 'event'), ['prevent', 'elsewhere', 'replaced', ...(str_starts_with($rule, 'At the beginning of each combat, ') ? ['each_combat'] : [])]) !== []) {
            return null;
        }
        // What changes permanents changes those there are now (rule 611.2c); who can't attack or block is about any.
        foreach ($says->anthem as $anthem) {
            if (! ($anthem['self'] ?? false) && (($anthem['power'] ?? 0) !== 0 || ($anthem['toughness'] ?? 0) !== 0 || preg_grep('/^(?:can\'t (?:attack|block)|attack costs )/', $anthem['keywords'], PREG_GREP_INVERT) !== [])) {
                return null;
            }
        }

        return [['type' => 'emblem', 'text' => "{$rule}.", 'lasts' => ['this turn' => 'turn', 'until end of turn' => 'turn', 'until your next turn' => 'next turn', 'until the end of your next turn' => 'end of next turn', 'for the rest of the game' => 'game', 'for as long as you control CARDNAME' => 'controlled'][$when], 'you' => true]];
    }

    /** Whether an emblem does all that a text says. */
    private static function isEmblem(string $text): bool
    {
        return self::rulesIn($text) !== null;
    }

    /**
     * What a text says, when that is only what triggers, what permanents get,
     * what costs less, and what players may or can't do.
     *
     * @param string $text
     *
     * @return CardDefinition|null
     */
    private static function rulesIn(string $text): ?CardDefinition
    {
        $says = self::alone($text, 'Emblem');
        [$found, $blank] = [get_object_vars($says), get_object_vars(self::alone('', 'Emblem'))];
        foreach (array_diff(array_keys($found), ['card', 'text', 'keywords', 'triggered', 'activated', 'anthem', 'costReductions']) as $else) {
            if ($found[$else] != $blank[$else]) {
                return null;
            }
        }
        // `Tap an untapped artifact you control: …`: an emblem can't be tapped, or be anything a cost is paid with.
        foreach ($says->activated as $ability) {
            if (array_diff(array_keys($ability['cost']), ['mana', 'life', 'items', 'text']) !== [] || array_filter($ability['cost']['items'] ?? [], fn (array $item) => isset($item['self'])) !== []) {
                return null;
            }
        }
        $own = array_column(array_filter($says->anthem, fn (array $anthem) => $anthem['self'] ?? false), 'keywords');

        return preg_grep(self::RULES, array_merge($says->keywords, ...$own), PREG_GREP_INVERT) === [] ? $says : null;
    }
}
