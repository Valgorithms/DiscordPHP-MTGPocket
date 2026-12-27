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

namespace MTGPocket\Builders;

use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Option;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\StringSelect;
use Discord\Builders\Components\TextDisplay;
use Discord\Parts\Channel\Message\AllowedMentions;
use MTG\Builders\CardMessageBuilder;
use MTG\Helpers\Text;
use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Decks\DeckBuilder;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\ObjectText;
use MTGPocket\Game\GameRecord;
use MTGPocket\Game\OptionalChoices;
use MTGPocket\Game\TextParser;
use MTGPocket\Matches\Ladder;
use MTGPocket\Matches\MatchRecord;
use MTGPocket\Modes\GameMode;
use MTGPocket\Modes\GameModes;
use MTGPocket\Panels\Modal;
use MTGPocket\Tutorial\Tutorial;

/**
 * The messages of a match:
 *
 * - the challenge, with **Accept** and **Decline**
 * - matchmaking: waiting in a queue, the game modes and each mode's ladder
 * - the board everyone sees: life, cards in each zone, the battlefield,
 *   the stack and what just happened
 * - each player's own action panel, {@see actions()} (only they see it): their hand and the
 *   choice in front of them, from keeping a hand to choosing blockers,
 *   with the abilities they can activate and targets for their triggers
 * - a game's full record for review, {@see log()}, as a text file
 *
 * Custom ids: `pocket:m:<matchId>:<action>[:<arg>]`.
 *
 * @since 0.3.0
 */
class MatchMessageBuilder extends PocketMessageBuilder
{
    /**
     * Attackers shown in the block panel, one picker each.
     */
    public const int MAX_BLOCK_PICKERS = 8;

    /** How many planeswalkers and battles get a menu of their own as attackers are declared. */
    public const int MAX_ATTACK_PICKERS = 6;

    /** How a choice of one object is asked, by what it is for; see {@see Game::choosePick()}. */
    private const array PICKS = [
        'populate' => ['status' => 'choose which token to populate for', 'select' => 'Copy this token…', 'prompt' => 'choose a creature token you control. You create a token that is a copy of it.'],
        'copy' => ['status' => 'choose what to copy with', 'select' => 'Enter as a copy of…', 'prompt' => 'it may enter as a copy of one of these. If you choose none, it enters as itself.'],
        'one' => ['status' => 'choose one permanent for', 'select' => 'Choose…', 'prompt' => 'choose one of these. It is not a target.'],
        'several' => ['status' => 'choose permanents for', 'select' => 'Choose another…', 'prompt' => 'choose any of these, one after another, and stop when you have enough. They are not targets.'],
        'source' => ['status' => 'choose a source of damage for', 'select' => 'Prevent damage from…', 'prompt' => 'choose the source whose damage is prevented. It is not a target.'],
        'hand' => ['status' => 'choose which card to put onto the battlefield with', 'select' => 'Put onto the battlefield…', 'prompt' => 'choose a card to put onto the battlefield.'],
        'exile' => ['status' => 'choose an exiled card for', 'select' => 'Choose…', 'prompt' => 'choose one of these exiled cards. It is not a target.'],
        'enchant' => ['status' => 'choose what to enchant with', 'select' => 'Enchant…', 'prompt' => 'it enters as an Aura. Choose what it enchants.'],
    ];

    /** Discord's limit on the text of a menu option. */
    private const int OPTION_LENGTH = 100;

    /** What a player does to something of their own, by the `do` of {@see \MTGPocket\Game\OwnChoices}. */
    private const array OWN_DEEDS = [
        'sacrifice' => 'sacrifice', 'keep' => 'keep', 'exile' => 'exile', 'hand' => 'return to hand', 'battlefield' => 'put onto the battlefield',
        'tap' => 'tap', 'untap' => 'untap', 'top' => 'put on top of your library', 'bottom' => 'put on the bottom of your library',
        'library' => 'shuffle into your library', 'discard' => 'discard', 'destroy' => 'destroy', 'devour' => 'devour', 'reveal' => 'reveal', 'blight' => 'put -1/-1 counters on',
        'choose' => 'pick',
    ];

    /** What is said when a word is to be chosen; the reasons are those of {@see Game::WORDS}. */
    private const array WORDS = [
        'mana' => ['status' => 'choose what mana to add with', 'select' => 'Add mana of this color…', 'prompt' => 'choose what mana it adds. The mana stays in your pool until the step ends, unless the card says otherwise.'],
        'name' => ['status' => 'choose a card name for', 'select' => 'Choose a card name…', 'prompt' => 'choose a card name. Pick one of these, or type any other.'],
        'color' => ['status' => 'choose a color for', 'select' => 'Choose a color…', 'prompt' => 'choose a color.'],
        'colors' => ['status' => 'choose one or more colors for', 'select' => 'Choose a color…', 'prompt' => 'choose a color, then another one, or no other.'],
        'type' => ['status' => 'choose a creature type for', 'select' => 'Choose a creature type…', 'prompt' => 'choose a creature type.'],
        'land type' => ['status' => 'choose a basic land type for', 'select' => 'Choose a basic land type…', 'prompt' => 'choose a basic land type.'],
        'card type' => ['status' => 'choose a card type for', 'select' => 'Choose a card type…', 'prompt' => 'choose a card type.'],
        'replaced' => ['status' => 'choose which word to replace with', 'select' => 'Replace this word…', 'prompt' => 'choose the word that is replaced.'],
        'replacement' => ['status' => 'choose the new word for', 'select' => 'With this word…', 'prompt' => 'choose the word that stands there instead.'],
        'word' => ['status' => 'choose for', 'select' => 'Choose one…', 'prompt' => 'choose one of these. What it does depends on it.'],
        'number' => ['status' => 'choose a number for', 'select' => 'Choose a number…', 'prompt' => 'choose a number.'],
        'ability' => ['status' => 'choose what it gets from', 'select' => 'Choose one…', 'prompt' => 'choose which of these it gets.'],
        'share' => ['status' => 'divide what is dealt or put by', 'select' => 'How much…', 'prompt' => 'divide it among its targets.'],
        'moved' => ['status' => 'choose how many counters to move or remove with', 'select' => 'How many…', 'prompt' => 'choose how many counters to move or remove.'],
        'tally' => ['status' => 'choose what happens to the counters with', 'select' => 'Put or remove…', 'prompt' => 'choose whether to put another counter of that kind on it or to remove one.'],
        'counter' => ['status' => 'choose a kind of counter for', 'select' => 'Which counter…', 'prompt' => 'choose which kind of counter to put on it.'],
        'x' => ['status' => 'choose how much to pay for', 'select' => 'Pay…', 'prompt' => 'choose X, or do not pay.'],
        'dungeon' => ['status' => 'choose a dungeon for', 'select' => 'Venture into…', 'prompt' => 'choose which dungeon to go into.'],
        'room' => ['status' => 'choose a room for', 'select' => 'Go on to…', 'prompt' => 'choose which room to go into next.'],
        'pile' => ['status' => 'choose one of two piles for', 'select' => 'Choose a pile…', 'prompt' => 'choose one of these piles.'],
        'end' => ['status' => 'choose the top or bottom of their library for', 'select' => 'Top or bottom…', 'prompt' => 'choose whether it goes on the top or the bottom of your library.'],
        'tokens' => ['status' => 'choose which tokens to create with', 'select' => 'Create…', 'prompt' => 'choose which tokens are created: those that would be, or as many of another kind.'],
        'player' => ['status' => 'choose a player for', 'select' => 'Choose a player…', 'prompt' => 'choose the player it is attached to.'],
        'riot' => ['status' => 'choose what it enters with for', 'select' => 'It enters with…', 'prompt' => 'choose whether it enters with a +1/+1 counter or haste.'],
        'unleash' => ['status' => 'choose what it enters with for', 'select' => 'It enters with…', 'prompt' => 'choose whether it enters with a +1/+1 counter. With one, it can\'t block.'],
        'coin' => ['status' => 'choose which coin counts for', 'select' => 'Heads or tails…', 'prompt' => 'choose which of the coins you flipped counts. You win a flip with heads.'],
        'guess' => ['status' => 'guess for', 'select' => 'It is so, or not…', 'prompt' => 'guess whether what the card asks is so.'],
        'strike' => ['status' => 'choose what is struck by', 'select' => 'Deal its damage to…', 'prompt' => 'choose whether it deals its combat damage to what it attacks, as though it weren\'t blocked, or to what blocks it.'],
        'door' => ['status' => 'choose a door for', 'select' => 'Choose a door…', 'prompt' => 'choose which door to lock or unlock.'],
    ];

    /**
     * The form a card name or a creature type is typed in, when it is not one of those offered.
     *
     * @param string $matchId
     * @param int    $choice  The choice it answers.
     * @param string $why     `name` or `type`.
     *
     * @return Modal
     */
    public static function nameForm(string $matchId, int $choice, string $why = 'name'): Modal
    {
        if ($why === 'type') {
            return (new Modal('Choose a creature type', self::id($matchId, 'named', (string) $choice)))
                ->text('name', 'Creature type', null, true, false, 'Such as Elf or Dragon', 50);
        }

        return (new Modal('Choose a card name', self::id($matchId, 'named', (string) $choice)))
            ->text('name', 'Card name', null, true, false, 'As it is written on the card', 150);
    }

    /**
     * A custom id for a match action.
     *
     * @param string $matchId
     * @param string $action
     * @param string ...$args
     *
     * @return string
     */
    public static function id(string $matchId, string $action, string ...$args): string
    {
        return implode(':', [self::PREFIX, 'm', $matchId, $action, ...$args]);
    }

    /**
     * An open challenge.
     *
     * @param MatchRecord $match
     *
     * @return static
     */
    public static function challenge(MatchRecord $match): static
    {
        $challenger = $match->challenger();
        $opponent = $match->opponent();

        return static::panel()
            ->setAllowedMentions(AllowedMentions::none()->addUser($opponent['id']))
            ->addComponent(Container::new()
                ->setAccentColor(CardMessageBuilder::ACCENTS['R'])
                ->addComponent(TextDisplay::new(sprintf(
                    "### ⚔️ A challenge!\n<@%s>, **%s** challenges you to a %s game of Magic with **%s**.\n-# You play your active deck (`/decks use` to change it); it has to meet the %s rules. Matches use full Magic rules; spells the engine cannot read yet still resolve without those parts.",
                    $opponent['id'],
                    $challenger['name'],
                    self::modeLabel($match),
                    $challenger['deckName'],
                    self::modeLabel($match),
                ))))
            ->addComponent(ActionRow::new()
                ->addComponent(Button::new(Button::STYLE_SUCCESS, self::id($match->id, 'accept'))->setLabel('Accept'))
                ->addComponent(Button::new(Button::STYLE_DANGER, self::id($match->id, 'decline'))->setLabel('Decline')));
    }

    /**
     * The name of a match's mode.
     *
     * @param MatchRecord $match
     *
     * @return string
     */
    private static function modeLabel(MatchRecord $match): string
    {
        return DeckBuilder::FORMATS[$match->mode] ?? ucfirst($match->mode);
    }

    /**
     * Waiting in a queue for an opponent.
     *
     * @param GameMode $mode
     * @param string   $deckName
     * @param int      $rating
     * @param int      $minutes  How long the spot lasts.
     *
     * @return static
     */
    public static function queued(GameMode $mode, string $deckName, int $rating, int $minutes): static
    {
        return static::notice(sprintf(
            "### 🔎 Looking for a %s opponent\nYou are in the queue with **%s** (rating %d). The next %s player close to your rating plays you, and you are pinged where they queue. The longer you wait, the wider the range of ratings.\n-# Your spot lasts %d minutes. `/match leave` takes you out.",
            $mode->label,
            $deckName,
            $rating,
            $mode->label,
            $minutes,
        ));
    }

    /**
     * The game modes, their deck rules and who is waiting in each.
     *
     * @param GameModes          $modes
     * @param array<string, int> $waiting Mode => players in its queue.
     *
     * @return static
     */
    public static function modes(GameModes $modes, array $waiting): static
    {
        $lines = [];
        foreach ($modes->all() as $id => $mode) {
            $status = $mode->playable ? Text::plural($waiting[$id] ?? 0, 'player').' waiting' : 'games coming soon';
            $lines[] = "**{$mode->label}** · {$status}\n-# {$mode->summary()}";
        }

        return static::panel()->addComponent(Container::new()
            ->setAccentColor(CardMessageBuilder::ACCENTS['colorless'])
            ->addComponent(TextDisplay::new("### 🎲 Game modes\n-# A deck is built for one mode (`/decks format`). `/match queue` finds you an opponent; `/match challenge` plays someone you pick."))
            ->addComponent(Separator::new())
            ->addComponent(TextDisplay::new(implode("\n", $lines))));
    }

    /**
     * A mode's ratings ladder.
     *
     * @param GameMode $mode
     * @param array[]  $standings Best first; see {@see Ladder::standings()}.
     * @param string   $playerId  Who asked, to show their place.
     * @param int      $top       How many to list.
     *
     * @return static
     */
    public static function ladder(GameMode $mode, array $standings, string $playerId, int $top = 10): static
    {
        $line = fn (int $rank, array $entry) => sprintf('%d. **%s** · %d · %d–%d%s', $rank, $entry['name'] !== '' ? $entry['name'] : 'Unknown', $entry['rating'], $entry['wins'], $entry['losses'], $entry['draws'] > 0 ? "–{$entry['draws']}" : '');
        $lines = [];
        $mine = null;
        foreach (array_values($standings) as $index => $entry) {
            if ($index < $top) {
                $lines[] = $line($index + 1, $entry);
            }
            if ($entry['id'] === $playerId) {
                $mine = [$index + 1, $entry];
            }
        }
        $text = $lines === [] ? 'No ranked games yet. Be the first: `/match queue`.' : implode("\n", $lines);
        $text .= "\n\n".($mine === null
            ? '-# You have no ranked games in '.$mode->label.' yet; everyone starts at '.Ladder::START.'.'
            : ($mine[0] > $top ? $line(...$mine)."\n" : '').'-# You are #'.$mine[0].' of '.count($standings).'.');

        return static::panel()->addComponent(Container::new()
            ->setAccentColor(CardMessageBuilder::ACCENTS['multicolor'])
            ->addComponent(TextDisplay::new("### 🏆 {$mode->label} ladder\n-# Rating · wins–losses(–draws). Ranked games are the ones `/match queue` pairs."))
            ->addComponent(Separator::new())
            ->addComponent(TextDisplay::new(Text::clip($text, 3500))));
    }

    /**
     * A match that ended before it started.
     *
     * @param MatchRecord $match
     *
     * @return static
     */
    public static function closed(MatchRecord $match): static
    {
        $text = $match->status === MatchRecord::CANCELLED
            ? "**{$match->challenger()['name']}** called off the challenge."
            : "**{$match->opponent()['name']}** declined the challenge.";

        return static::notice($text);
    }

    /**
     * The board everyone sees.
     *
     * @param MatchRecord $match
     * @param bool        $ping  Mention the players the game is waiting on.
     *
     * @return static
     */
    public static function board(MatchRecord $match, bool $ping = false): static
    {
        $game = $match->game;
        $message = static::panel();
        if ($game === null) {
            return $message->addComponent(Container::new()->addComponent(TextDisplay::new('This game has not started.')));
        }

        $names = array_map(fn ($player) => $player->name, $game->players);
        $heading = "### ⚔️ {$names[0]} vs {$names[1]}\n-# ".match ($game->stage) {
            Game::MULLIGAN => 'Opening hands',
            Game::OVER => "Game over after turn {$game->turn}",
            default => "Turn {$game->turn} · {$names[$game->active]}'s turn · {$game->step->label()}",
        }.' · '.self::modeLabel($match).($match->kind() === 'friendly' ? '' : ' ('.$match->kind().')');

        $container = Container::new()
            ->setAccentColor(CardMessageBuilder::ACCENTS[$game->stage === Game::OVER ? 'multicolor' : 'colorless'])
            ->addComponent(TextDisplay::new($heading))
            ->addComponent(Separator::new());

        // Each player's side, the opponent of the active player first.
        foreach ([$game->opponent($game->active), $game->active] as $seat) {
            $container->addComponent(TextDisplay::new(Text::clip(self::side($game, $seat), 1800)));
        }

        if ($game->stack !== []) {
            $lines = [];
            foreach (array_reverse($game->stack) as $index => $item) {
                $name = Game::isAbility($item) ? $item['label'] : $game->objects[$item['object']]->name().(($item['copy'] ?? false) ? ' (copy)' : '');
                $targets = array_map(fn (string $target) => $game->describeTarget($target), $item['targets']);
                $lines[] = ($index + 1).'. **'.$name.'**'.($item['x'] > 0 ? " (X = {$item['x']})" : '').($targets === [] ? '' : ' → '.implode(', ', $targets))." · {$names[$item['controller']]}";
            }
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new("**Stack** (top first)\n".implode("\n", $lines)));
        }

        $container->addComponent(Separator::new())
            ->addComponent(TextDisplay::new(Text::clip(implode("\n", array_map(fn ($line) => "-# {$line}", array_slice($game->log, -6))), 1200)));

        $waiting = self::waiting($match);
        $container->addComponent(Separator::new())->addComponent(TextDisplay::new($waiting['text']));
        if ($ping && $waiting['ids'] !== []) {
            $mentions = AllowedMentions::none();
            foreach ($waiting['ids'] as $id) {
                $mentions->addUser($id);
            }
            $message->setAllowedMentions($mentions);
        }
        $message->addComponent($container);

        if ($game->stage === Game::OVER) {
            return $message->addComponent(ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, self::id($match->id, 'log'))->setLabel('📜 Game record')));
        }

        $row = ActionRow::new()->addComponent(Button::new(Button::STYLE_PRIMARY, self::id($match->id, 'hand'))->setLabel('🃏 Your hand & actions'));
        if ($game->stage === Game::PLAYING) {
            $row->addComponent(Button::new(Button::STYLE_SECONDARY, self::id($match->id, 'bpass'))->setLabel('Pass priority')->setDisabled($game->priority === null));
        }
        $row->addComponent(Button::new(Button::STYLE_SECONDARY, self::id($match->id, 'refresh'))->setLabel('Refresh'));

        return $message->addComponent($row);
    }

    /**
     * A game's full record, turn by turn, as an attached text file.
     *
     * @param MatchRecord $match A match whose game has started.
     *
     * @return static
     */
    public static function log(MatchRecord $match): static
    {
        $game = $match->game;
        $names = array_map(fn ($player) => $player->name, $game->players);
        $state = $game->stage === Game::OVER
            ? GameRecord::result($game)." after {$game->turn} turn".($game->turn === 1 ? '' : 's').($game->winner === null ? ', a draw' : ", won by **{$names[$game->winner]}**")
            : ($game->stage === Game::MULLIGAN ? 'opening hands' : "in progress, turn {$game->turn}");

        return static::new()
            ->setAllowedMentions(AllowedMentions::none())
            ->setContent("📜 **{$names[0]} vs {$names[1]}** · ".self::modeLabel($match).($match->kind() === 'friendly' ? '' : ' ('.$match->kind().')')." · {$state}\n-# Match `{$match->id}`. The record has a score sheet with every move by turn, then the full log with each player's position at the end of every turn.")
            ->addFileFromContent("match-{$match->id}.txt", (string) $match->transcript());
    }

    /**
     * A finished game as a short line, for picking it from a list.
     *
     * @param MatchRecord $match
     * @param string      $playerId Whose point of view: won or lost.
     *
     * @return string
     */
    public static function historyLine(MatchRecord $match, string $playerId): string
    {
        $game = $match->game;
        $seat = $game->seatOf($playerId);
        $opponent = $seat === null ? "{$game->players[0]->name} vs {$game->players[1]->name}" : 'vs '.$game->players[$game->opponent($seat)]->name;
        $result = match (true) {
            $game->stage !== Game::OVER => 'in progress',
            $game->winner === null => 'draw',
            $game->winner === $seat => 'won',
            $seat === null => "{$game->players[$game->winner]->name} won",
            default => 'lost',
        };

        return "{$opponent} · {$result} · {$game->turn} turn".($game->turn === 1 ? '' : 's').' · '.self::modeLabel($match).($match->createdAt > 0 ? ' · '.gmdate('M j', $match->createdAt) : '');
    }

    /**
     * Who the game waits on, as a line for the board.
     *
     * @param MatchRecord $match
     *
     * @return array{text: string, ids: string[]}
     */
    public static function waiting(MatchRecord $match): array
    {
        $game = $match->game;
        if ($game->stage === Game::OVER) {
            $text = $game->winner === null ? '🤝 The game is a draw.' : "🏆 **{$game->players[$game->winner]->name}** wins!";
            foreach ($match->rewards as $reward) {
                $name = $game->players[$game->seatOf((string) $reward['id']) ?? 0]->name;
                if (($reward['points'] ?? 0) > 0) {
                    $text .= "\n-# {$name} earned ".PocketMessageBuilder::points((int) $reward['points']).'.';
                }
                foreach ($reward['quests'] ?? [] as $quest) {
                    $text .= "\n-# {$name} completed the quest **{$quest['label']}**: +".PocketMessageBuilder::points((int) $quest['points']).'.';
                }
            }

            return ['text' => $text, 'ids' => []];
        }

        $lines = [];
        $ids = [];
        foreach ($game->waitingOn() as $seat) {
            $player = $game->players[$seat];
            $what = match ($game->decision($seat)) {
                'mulligan' => 'keep or mulligan',
                'bottom' => 'put cards on the bottom',
                'trigger' => 'choose targets for '.$game->triggerAwaitingTargets()['label'],
                'scry', 'surveil' => $game->decision($seat),
                'look' => match ($game->choiceAwaiting()['top']['how'] ?? null) {
                    'grave' => 'choose from their graveyard',
                    'hand' => 'choose from a hand',
                    default => 'choose from the top of their library',
                },
                'ward_payment' => 'choose whether to pay '.$game->choiceAwaiting()['label'],
                'trigger_order' => 'choose the order for their simultaneous triggered abilities',
                'ward_unsupported' => 'wait for review of an unsupported Ward interaction',
                'damage_order' => 'choose the next replacement or prevention for damage to '.$game->describeTarget($game->choiceAwaiting()['target']),
                'entry_life' => 'choose whether to pay life for '.$game->choiceAwaiting()['label'],
                'fabricate' => 'choose counters or Servos for '.$game->choiceAwaiting()['label'],
                'optional_recover' => 'choose whether to pay recover '.$game->choiceAwaiting()['cost'].' for '.$game->choiceAwaiting()['label'],
                'optional_madness' => 'choose whether to cast '.$game->objects[$game->choiceAwaiting()['object']]->name().' with Madness',
                'pick' => self::PICKS[$game->choiceAwaiting()['why']]['status'].' '.$game->choiceAwaiting()['label'],
                'word' => self::WORDS[$game->choiceAwaiting()['why']]['status'].' '.$game->choiceAwaiting()['label'],
                'sacrifice' => 'choose what to '.self::OWN_DEEDS[$game->choiceAwaiting()['does']['keep'] ?? false ? 'keep' : $game->choiceAwaiting()['does']['do'] ?? 'sacrifice'],
                'mode' => 'choose modes for '.$game->choiceAwaiting()['label'],
                'attack' => 'declare attackers',
                'block' => 'declare blockers',
                'discard' => $game->choiceAwaiting() === null ? 'discard down to seven' : 'discard',
                default => OptionalChoices::has($game->decision($seat)) ? OptionalChoices::text($game->choiceAwaiting(), 'status')
                    : ($game->stack === [] ? 'act or pass' : 'respond or pass'),
            };
            // Whoever controls that player this turn; see Steering.
            $by = $game->players[$game->decidesFor($seat)];
            $lines[] = "<@{$by->id}> to {$what}".($by === $player ? '' : " for {$player->name}");
            $ids[] = $by->id;
        }

        return ['text' => '⏳ Waiting on '.implode(' and ', $lines).'.', 'ids' => $ids];
    }

    /**
     * One player's side of the board.
     *
     * @param Game $game
     * @param int  $seat
     *
     * @return string
     */
    private static function side(Game $game, int $seat): string
    {
        $player = $game->players[$seat];
        $line = sprintf(
            '**%s** · ❤️ %d · ✋ %d · 📚 %d · 🪦 %d',
            $player->name,
            $player->life,
            count($player->hand),
            count($player->library),
            count($player->graveyard),
        );
        if ($player->speed > 0) {
            $line .= " · 🏁 speed {$player->speed}";
        }
        if ($player->energy > 0) {
            $line .= " · ⚡ {$player->energy}";
        }
        if ($player->ring > 0) {
            $line .= " · 💍 {$player->ring}";
        }
        if ($player->poison > 0) {
            $line .= " · ☠️ {$player->poison}";
        }
        if ($player->manaPool->total() > 0) {
            $line .= " · floating {$player->manaPool}";
        }
        if ($player->lost) {
            $line .= ' · ❌ '.$player->lossReason;
        }
        foreach ($game->commandCards($seat) as $id) {
            $tax = $game->commanderTax($id);
            $line .= "\n👑 Command zone: {$game->objects[$id]->name()}".($tax > 0 ? " (tax {{$tax}})" : '');
        }
        if ($player->dungeons !== []) {
            $line .= "\n🗺️ Completed: ".implode(', ', $player->dungeons);
        }
        // Emblems, the monarch, the dungeon they are in, and what a spell says for a while.
        foreach ($game->emblems($seat) as $emblem) {
            $line .= "\n📜 {$emblem->name()}: ".Text::clip(isset(Game::DUNGEONS[$emblem->name()]) ? Game::roomText($emblem) : str_replace("\n", ' ', (string) $emblem->card['text']), 160).match ($emblem->card['lasts'] ?? null) {
                null => '',
                'turn' => ' (this turn)',
                'next turn' => ' (until their next turn)',
                default => ' (until the end of their next turn)',
            };
        }
        if (($phased = $game->phasedOut($seat)) !== []) {
            $line .= "\n🌫️ Phased out: ".Text::clip(implode(', ', array_map(fn (GameObject $object) => $object->name(), $phased)), 160);
        }
        foreach ($player->commanderDamage as $id => $damage) {
            $line .= "\n⚔️ {$damage}/".Game::COMMANDER_DAMAGE." commander damage from {$game->objects[$id]->name()}";
        }
        // `Your opponents play with their hands revealed.`
        $shows = fn (int $by, string $keyword) => array_filter([...$game->permanents($by), ...$game->emblems($by)], fn (GameObject $o) => in_array($keyword, $o->definition()->keywords, true)) !== [];
        $shown = $shows($seat, 'hand revealed') || array_filter(array_keys($game->players), fn (int $by) => $shows($by, 'all hands revealed') || $by !== $seat && $shows($by, 'opponents hands revealed')) !== [];
        if ($shown && $player->hand !== []) {
            $line .= "\n✋ Hand (revealed): ".Text::clip(implode(', ', array_map(fn (int $id) => $game->objects[$id]->name(), $player->hand)), 300);
        }
        // `Play with the top card of your library revealed.`
        $top = end($player->library);
        if ($top !== false && ($shows($seat, 'top revealed') || array_filter(array_keys($game->players), fn (int $by) => $by !== $seat && $shows($by, 'opponents top revealed')) !== [])) {
            $line .= "\n🔝 Top of library (revealed): {$game->objects[$top]->name()}";
        }

        $lands = [];
        $others = [];
        foreach ($game->permanents($seat) as $object) {
            if ($object->definition()->isLand() && ! $game->isCreature($object)) {
                $name = $object->name();
                $lands[$name] ??= [0, 0];
                $lands[$name][0]++;
                $lands[$name][1] += $object->tapped ? 1 : 0;
            } elseif ($object->attachedTo !== null && $object->definition()->attachmentBonus() !== null) {
                continue; // Shown with what it is attached to.
            } else {
                $others[] = '• '.self::permanent($game, $object);
            }
        }

        $parts = [$line];
        if ($lands !== []) {
            $parts[] = 'Lands: '.implode(', ', array_map(
                fn (string $name, array $count) => $name.($count[0] > 1 ? " ×{$count[0]}" : '').($count[1] > 0 ? " ({$count[1]} tapped)" : ''),
                array_keys($lands),
                $lands,
            ));
        }
        array_push($parts, ...$others);

        return implode("\n", $parts);
    }

    /**
     * A permanent on the board, with its state.
     *
     * @param Game       $game
     * @param GameObject $object
     *
     * @return string
     */
    public static function permanent(Game $game, GameObject $object): string
    {
        $card = $object->definition();
        $text = ($game->isCommander($object) ? '👑 ' : '')."**{$object->name()}**";
        if ($game->isCreature($object)) {
            $text .= " {$game->power($object)}/{$game->toughness($object)}";
        }
        if ($card->isPlaneswalker()) {
            $text .= ' ◇'.$object->counter('loyalty');
        }
        if ($card->isBattle()) {
            $text .= ' 🛡️'.$object->counter('defense');
        }

        $notes = [];
        if ($object->chosen !== null) {
            $notes[] = 'chose '.(isset(Game::WORDS['color'][$object->chosen]) ? strtolower(Game::WORDS['color'][$object->chosen]) : $object->chosen);
        }
        if ($object->enchantedPlayer !== null) {
            $notes[] = 'enchanting '.$game->players[$object->enchantedPlayer]->name;
        }
        $keywords = self::keywordsOf($game, $object);
        if ($keywords !== []) {
            $notes[] = ObjectText::say(implode(', ', $keywords));
        }
        foreach ($object->counters as $kind => $count) {
            if ($kind !== 'loyalty' && ! ($kind === 'defense' && $card->isBattle())) {
                $notes[] = "{$kind} ×{$count}";
            }
        }
        if ($object->tapped) {
            $notes[] = 'tapped';
        }
        if ($object->prepared) {
            $notes[] = 'prepared: '.$object->definition()->prepare?->name;
        }
        if ($object->sick && $game->isCreature($object) && ! $game->hasKeyword($object, 'haste')) {
            $notes[] = 'summoning sick';
        }
        if ($object->damage > 0) {
            $notes[] = "{$object->damage} damage";
        }
        if (isset($game->attackers[$object->id])) {
            $notes[] = '⚔️ attacking'.(($attacked = $game->attackedBy($object->id) ?: null) === null ? '' : " {$attacked->name()}");
        }
        if (isset($game->blockers[$object->id])) {
            $notes[] = '🛡️ blocking '.implode(' and ', array_map(fn (int $id) => $game->objects[$id]->name(), [$game->blockers[$object->id], ...$game->extraBlocks[$object->id] ?? []]));
        }
        foreach ($game->attachments($object) as $attached) {
            $notes[] = ($attached->definition()->isAura() ? 'enchanted by ' : 'equipped with ').$attached->name();
        }

        return $text.($notes === [] ? '' : ' · '.implode(' · ', $notes));
    }

    /**
     * A player's own action panel.
     *
     * @param MatchRecord $match
     * @param string      $playerId
     * @param string|null $note     What just happened, or why an action failed.
     *
     * @return static
     */
    public static function actions(MatchRecord $match, string $playerId, ?string $note = null): static
    {
        $message = static::panel();
        $game = $match->game;
        $seat = $game?->seatPlayedBy($playerId);
        if ($game === null || $seat === null) {
            return $message->addComponent(Container::new()->addComponent(TextDisplay::new('You are not playing in this game.')));
        }

        $player = $game->players[$seat];
        $by = $game->players[$game->decidesFor($seat)];
        $steers = $player->id !== $playerId;
        // Whoever is controlled this turn sees their cards, and decides nothing.
        $decision = $by->id === $playerId ? $game->decision($seat) : null;
        $choice = $match->choice($playerId);
        if ($decision === 'sacrifice' && ($choice['sacrifice']['id'] ?? null) !== $game->choiceAwaiting()['id']) {
            $choice['sacrifice'] = ['id' => $game->choiceAwaiting()['id'], 'page' => 0, 'selected' => []];
        }
        $playable = $decision === 'priority' ? $game->playableCards($seat) : [];

        $container = Container::new()->setAccentColor(CardMessageBuilder::ACCENTS['colorless']);
        if ($note !== null) {
            $container->addComponent(TextDisplay::new($note))->addComponent(Separator::new());
        }
        $sources = count($game->manaSources($seat));
        $container->addComponent(TextDisplay::new(sprintf(
            "### 🃏 %s hand (%d)\n-# ❤️ %d · %s%s",
            $steers ? "{$player->name}'s" : 'Your',
            count($player->hand),
            $player->life,
            Text::plural($sources, 'untapped mana source'),
            $player->manaPool->total() > 0 ? " · floating {$player->manaPool}" : '',
        )));
        $hand = [];
        foreach ($player->hand as $id) {
            $card = $game->objects[$id]->definition();
            $hand[] = (in_array($id, $playable, true) ? '✅ ' : '▫️ ').self::cardLabel($game->objects[$id]);
            foreach ($card->unsupported as $text) {
                $hand[] = '-# ⚠️ Not applied yet: '.Text::clip($text, 120);
            }
        }
        foreach ($game->commandCards($seat) as $id) {
            $tax = $game->commanderTax($id);
            $hand[] = (in_array($id, $playable, true) ? '✅ ' : '▫️ ').'👑 '.self::cardLabel($game->objects[$id]).' · command zone'.($tax > 0 ? " · tax {{$tax}}" : '');
        }
        foreach ($game->permanents($seat) as $object) {
            if ($object->faceDown) {
                $costs = array_map(fn (array $ability) => strstr($ability['text'], ':', true), array_filter($object->definition()->activated, fn (array $ability) => ($ability['effects'][0]['type'] ?? null) === 'face_up'));
                $hand[] = '-# 🂠 Your face-down '.$object->printed()->name.($costs === [] ? '.' : ' turns face up for '.implode(' or ', $costs).'.');
            }
        }
        foreach ($game->permanents() as $object) {
            if ($object->faceDown && $object->controller !== $seat && $game->maySeeUnder($seat, $object)) {
                $hand[] = '-# 🂠 '.$game->players[$object->controller]->name."'s face-down creature is {$object->printed()->name}.";
            }
        }
        if (($seen = $game->seenInExile($seat)) !== []) {
            $hand[] = '-# 🂠 Exiled face down, that you may look at: '.implode(', ', array_map(fn (GameObject $card) => $card->printed()->name, $seen)).'.';
        }
        // `You may look at the top card of your library any time.`
        $top = end($player->library);
        if ($top !== false && array_filter($game->permanents($seat), fn (GameObject $o) => in_array('look at top any time', $o->definition()->keywords, true)) !== []) {
            $hand[] = '-# 🔝 Top of your library: '.self::cardLabel($game->objects[$top]);
        }
        // Xanathar, Guild Kingpin: `you may look at the top card of their library any time`
        $looks = array_filter([...$game->permanents($seat), ...$game->emblems($seat)], fn (GameObject $o) => in_array('look at their top any time', $o->definition()->keywords, true)) !== [];
        foreach ($looks ? array_diff_key($game->players, [$seat => true]) : [] as $other) {
            if ($other->library !== []) {
                $hand[] = "-# 🔝 Top of {$other->name}'s library: ".self::cardLabel($game->objects[end($other->library)]);
            }
        }
        foreach ($player->graveyard as $id) {
            if (in_array($id, $playable, true)) {
                $hand[] = '✅ 🪦 '.self::cardLabel($game->objects[$id]).' · graveyard · flashback '.$game->objects[$id]->printed()->costText('flashback');
            }
        }
        $container->addComponent(TextDisplay::new($hand === [] ? '*Your hand is empty.*' : Text::clip(implode("\n", $hand), 2500)));
        $prompt = match (true) {
            $by->id !== $playerId => "🎭 **{$by->name}** makes your decisions now.",
            $steers => "🎭 You make **{$player->name}**'s decisions now.\n".self::prompt($game, $seat, $decision, $choice),
            default => self::prompt($game, $seat, $decision, $choice),
        };
        if ($match->isTutorial() && ($tip = Tutorial::tip($game, $seat, $decision, $choice)) !== null) {
            $prompt .= "\n-# 💡 {$tip}";
        }
        $container->addComponent(Separator::new())->addComponent(TextDisplay::new($prompt));
        $message->addComponent($container);

        $id = fn (string $action, string ...$args) => self::id($match->id, $action, ...$args);
        $cardOption = fn (int $objectId) => Option::new(Text::clip($game->objects[$objectId]->name(), 100), (string) $objectId)
            ->setDescription(Text::clip(self::cardDescription($game->objects[$objectId]), 100));

        // Every "you may …" decision is the same two buttons; see OptionalChoices.
        if (OptionalChoices::has($decision)) {
            $optional = $game->choiceAwaiting();
            $action = OptionalChoices::KINDS[$decision]['action'];
            $accept = Button::new(Button::STYLE_SECONDARY, $id($action, (string) $optional['id'], 'accept'))->setLabel(OptionalChoices::text($optional, 'accept'));
            if (OptionalChoices::KINDS[$decision]['cost'] !== null) {
                $accept->setDisabled(! $game->canPayOptional($seat, $decision));
            }
            $message->addComponent(ActionRow::new()
                ->addComponent($accept)
                ->addComponent(Button::new(Button::STYLE_SECONDARY, $id($action, (string) $optional['id'], 'decline'))->setLabel(OptionalChoices::text($optional, 'decline'))));
        }

        switch ($decision) {
            case 'mulligan':
                $message->addComponent(ActionRow::new()
                    ->addComponent(Button::new(Button::STYLE_SUCCESS, $id('keep'))->setLabel('Keep'))
                    ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('mull'))->setLabel('Mulligan')->setDisabled($player->mulligans >= Game::OPENING_HAND)));
                if (($companions = $game->companions($seat)) !== []) {
                    $message->addComponent(self::cardSelect($id('companion'), 'Reveal a companion for {3} later', $companions, $cardOption, 1, 1));
                }
                break;

            case 'bottom':
                $message->addComponent(self::cardSelect($id('bottom'), "Put {$player->toBottom} on the bottom", $player->hand, $cardOption, $player->toBottom, $player->toBottom));
                break;

            case 'discard':
                $count = $game->discardCount();
                $upTo = $game->choiceAwaiting()['upTo'] ?? false;
                $count = $upTo ? min($count, count($player->hand)) : $count;
                $message->addComponent(self::cardSelect($id('disc'), (($exiles = $game->choiceAwaiting()['exile'] ?? false) ? 'Exile' : 'Discard').($upTo ? ' up to' : '')." {$count}", $game->choiceAwaiting()['cards'] ?? $player->hand, $cardOption, $upTo ? 1 : $count, $count));
                if ($game->choiceAwaiting()['may'] ?? false) {
                    $message->addComponent(ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, $id('nodisc'))->setLabel($exiles ? "Don't exile" : "Don't discard")));
                }
                break;

            case 'attack':
                $candidates = $game->attackCandidates();
                $chosen = array_values(array_intersect(array_map('intval', $choice['attack'] ?? []), $candidates));
                $select = self::cardSelect($id('atk'), 'Choose attackers', $candidates, fn (int $object) => self::permanentOption($game, $object)->setDefault(in_array($object, $chosen, true)), 0, count($candidates));
                $message->addComponent($select);
                // The others attack the player.
                foreach ($chosen === [] ? [] : array_slice($game->attackTargets(), 0, self::MAX_ATTACK_PICKERS) as $target) {
                    $at = array_map('intval', (array) ($choice['at'][$target] ?? []));
                    $message->addComponent(self::cardSelect(
                        $id('atkat', (string) $target),
                        Text::clip("Attack {$game->objects[$target]->name()} instead with…", 100),
                        $chosen,
                        fn (int $object) => self::permanentOption($game, $object)->setDefault(in_array($object, $at, true)),
                        0,
                        count($chosen),
                    ));
                }
                $message->addComponent(ActionRow::new()
                    ->addComponent(Button::new(Button::STYLE_DANGER, $id('atkgo'))->setLabel($chosen === [] ? 'Attack' : 'Attack with '.count($chosen).(($cost = $game->combatPrice($chosen, 'attack')) === '' ? '' : Text::clip(($game->combatCost($chosen, 'attack') === '' ? ' (' : ' (pay ')."{$cost})", 40)))->setDisabled($chosen === []))
                    ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('noatk'))->setLabel('No attack')));
                break;

            case 'block':
                $blocks = (array) ($choice['blocks'] ?? []);
                foreach (array_slice(array_keys($game->attackers), 0, self::MAX_BLOCK_PICKERS) as $attackerId) {
                    $attacker = $game->objects[$attackerId];
                    $able = array_values(array_filter($game->blockCandidates(), fn (int $blocker) => $game->canBlock($game->objects[$blocker], $attacker)));
                    if ($able === []) {
                        continue;
                    }
                    $chosen = array_map('intval', (array) ($blocks[$attackerId] ?? []));
                    $message->addComponent(self::cardSelect(
                        $id('blk', (string) $attackerId),
                        Text::clip("Block {$attacker->name()} {$game->power($attacker)}/{$game->toughness($attacker)} with…", 100),
                        $able,
                        fn (int $object) => self::permanentOption($game, $object)->setDefault(in_array($object, $chosen, true)),
                        0,
                        count($able),
                    ));
                }
                $message->addComponent(ActionRow::new()
                    ->addComponent(Button::new(Button::STYLE_PRIMARY, $id('blkgo'))->setLabel('Confirm blocks'.(($cost = $game->combatPrice(array_values(array_intersect($game->blockCandidates(), array_map('intval', array_merge(...array_map(fn (mixed $ids) => (array) $ids, array_values($blocks)))))), 'block')) === '' ? '' : Text::clip(" (pay {$cost})", 40))))
                    ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('noblk'))->setLabel('No blocks')));
                break;

            case 'scry':
            case 'surveil':
                $cards = $game->choiceAwaiting()['cards'];
                $where = $decision === 'scry' ? 'on the bottom' : 'into your graveyard';
                $message->addComponent(self::cardSelect($id('away'), "Put {$where}…", $cards, $cardOption, 1, count($cards)));
                $message->addComponent(ActionRow::new()->addComponent(Button::new(Button::STYLE_PRIMARY, $id('keepall'))->setLabel(count($cards) === 1 ? 'Keep it on top' : 'Keep them all on top')));
                break;

            case 'look':
                $look = $game->choiceAwaiting();
                if ($look['eligible'] !== [] && $look['take'] > 0) {
                    $placeholder = match ($look['to'] ?? 'hand') {
                        'split' => 'Find up to two basic lands…',
                        'hand' => 'Put into your hand…',
                        'stay' => ($look['top']['how'] ?? null) === 'hand' ? 'Choose…' : 'Reveal…',
                        default => 'Put '.(Game::FOUND_GOES[$look['to']] ?? 'onto the battlefield').'…',
                    };
                    // One of more cards than a menu holds: a few menus, by name.
                    foreach ($look['take'] === 1 ? array_slice(array_chunk($look['eligible'], 25), 0, 4) : [$look['eligible']] as $part => $cards) {
                        $message->addComponent(self::cardSelect($part === 0 ? $id('take') : $id('take', (string) $part), $placeholder, $cards, $cardOption, $look['may'] ? 1 : $look['take'], $look['take']));
                    }
                }
                if ($look['may'] || $look['take'] === 0) {
                    $message->addComponent(ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, $id('takenone'))->setLabel($look['take'] === 0 ? 'Continue' : 'Take none')));
                }
                break;

            case 'sacrifice':
                $sacrifice = $game->choiceAwaiting();
                $picks = $choice['sacrifice'];
                $page = $picks['page'];
                $pages = (int) ceil(count($sacrifice['cards']) / 25);
                $visible = array_slice($sacrifice['cards'], $page * 25, 25);
                $message->addComponent(self::cardSelect(
                    $id('sacpick', (string) $sacrifice['id'], (string) $page),
                    'Choose '.($sacrifice['min'] === $sacrifice['count'] ? '' : "{$sacrifice['min']} to ")."{$sacrifice['count']} in total (page ".($page + 1)."/{$pages})",
                    $visible,
                    fn (int $object) => $cardOption($object)->setDefault(in_array($object, $picks['selected'], true)),
                    0,
                    min($sacrifice['count'], count($visible))
                ));
                $row = ActionRow::new();
                if ($page > 0) {
                    $row->addComponent(Button::new(Button::STYLE_SECONDARY, $id('sacpage', (string) $sacrifice['id'], (string) ($page - 1)))->setLabel('Previous page'));
                }
                if ($page + 1 < $pages) {
                    $row->addComponent(Button::new(Button::STYLE_SECONDARY, $id('sacpage', (string) $sacrifice['id'], (string) ($page + 1)))->setLabel('Next page'));
                }
                $row->addComponent(Button::new(Button::STYLE_SECONDARY, $id('sacreset', (string) $sacrifice['id']))->setLabel('Clear selections'));
                $row->addComponent(Button::new(Button::STYLE_DANGER, $id('sacgo', (string) $sacrifice['id']))->setLabel(($sacrifice['does']['do'] ?? 'sacrifice') === 'sacrifice' && ! isset($sacrifice['does']['keep']) ? 'Confirm sacrifices' : 'Confirm')->setDisabled(count($picks['selected']) < $sacrifice['min'] || count($picks['selected']) > $sacrifice['count']));
                $message->addComponent($row);
                break;

            case 'pick':
                $pick = $game->choiceAwaiting();
                $savedPage = $choice['pick'] ?? [];
                $lastPage = intdiv(count($pick['cards']) - 1, 25);
                $page = ($savedPage['id'] ?? null) === $pick['id'] ? max(0, min($lastPage, (int) ($savedPage['page'] ?? 0))) : 0;
                $message->addComponent(self::cardSelect($id('pick', (string) $pick['id']), self::PICKS[$pick['why']]['select'], array_slice($pick['cards'], $page * 25, 25), $cardOption, 1, 1));
                $row = ActionRow::new();
                if ($lastPage > 0) {
                    $row->addComponent(Button::new(Button::STYLE_SECONDARY, $id('pickpage', (string) $pick['id'], (string) ($page - 1)))->setLabel('Previous page')->setDisabled($page === 0))
                        ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('pickpage', (string) $pick['id'], (string) ($page + 1)))->setLabel('Next page')->setDisabled($page === $lastPage));
                }
                if ($pick['may']) {
                    $row->addComponent(Button::new(Button::STYLE_SECONDARY, $id('picknone', (string) $pick['id']))->setLabel($pick['why'] === 'several' && isset($pick['then']['had']) ? 'No more' : 'Choose none'));
                }
                if ($lastPage > 0 || $pick['may']) {
                    $message->addComponent($row);
                }
                break;

            case 'word':
                $word = $game->choiceAwaiting();
                $select = StringSelect::new($id('word', (string) $word['id']))->setPlaceholder(self::WORDS[$word['why']]['select']);
                foreach (array_slice(array_filter($word['options'], fn (string $option) => mb_strlen($option) <= self::OPTION_LENGTH), 0, 25) as $option) {
                    $select->addOption(Option::new(self::wordLabel($game, $word, $option), $option));
                }
                if ($select->getOptions() !== []) {
                    $message->addComponent(ActionRow::new()->addComponent($select));
                }
                if ($word['why'] === 'name' || ($word['any'] ?? false)) {
                    $message->addComponent(ActionRow::new()
                        ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('nameform', (string) $word['id'], $word['why']))->setLabel($word['why'] === 'name' ? 'Type another name' : 'Type another creature type')));
                }
                break;

            case 'optional_madness':
                $optional = $game->choiceAwaiting();
                if (isset($choice['cast'])) {
                    self::castControls($message, $match, $seat, $choice['cast']);
                } else {
                    $message->addComponent(ActionRow::new()
                        ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('madness', (string) $optional['id'], 'accept'))->setLabel('Cast with Madness')->setDisabled(! $game->canCastMadness($seat)))
                        ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('madness', (string) $optional['id'], 'decline'))->setLabel('Decline: put in graveyard')));
                }
                break;

            case 'optional_recover':
                $optional = $game->choiceAwaiting();
                $message->addComponent(ActionRow::new()
                    ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('recover', (string) $optional['id'], 'accept'))->setLabel('Pay recover '.$optional['cost'])->setDisabled(! $game->canPayRecover($seat)))
                    ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('recover', (string) $optional['id'], 'decline'))->setLabel('Decline: exile original card')));
                break;

            case 'fabricate':
                $fabricate = $game->choiceAwaiting();
                $row = ActionRow::new();
                foreach ($fabricate['options'] as $option) {
                    $row->addComponent(Button::new(Button::STYLE_SECONDARY, $id('fabricate', (string) $fabricate['id'], $option))
                        ->setLabel($option === 'counters' ? "Put {$fabricate['count']} +1/+1 counters" : "Create {$fabricate['count']} Servos"));
                }
                $message->addComponent($row);
                break;

            case 'ward_payment':
                $ward = $game->choiceAwaiting();
                $message->addComponent(ActionRow::new()
                    ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('wardpay', (string) $ward['id'], 'accept'))
                        ->setLabel(Text::clip('Pay '.$ward['label'], 80))->setDisabled(! $game->canPayWard($seat)))
                    ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('wardpay', (string) $ward['id'], 'decline'))->setLabel('Decline payment')));
                break;

            case 'trigger_order':
                $order = $game->choiceAwaiting();
                $savedPage = $choice['triggerOrder'] ?? [];
                $lastPage = intdiv(count($order['options']) - 1, 25);
                $page = ($savedPage['id'] ?? null) === $order['id'] ? max(0, min($lastPage, (int) ($savedPage['page'] ?? 0))) : 0;
                $select = StringSelect::new($id('trigorder', (string) $order['id']))->setPlaceholder('Next ability to put on the stack');
                foreach ($game->triggerOrderOptions($page) as $value => $label) {
                    $select->addOption(Option::new(Text::clip($label, 100), (string) $value));
                }
                $message->addComponent(ActionRow::new()->addComponent($select));
                if ($lastPage > 0) {
                    $message->addComponent(ActionRow::new()
                        ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('trigpage', (string) $order['id'], (string) ($page - 1)))->setLabel('Previous triggers')->setDisabled($page === 0))
                        ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('trigpage', (string) $order['id'], (string) ($page + 1)))->setLabel('Next triggers')->setDisabled($page === $lastPage)));
                }
                break;

            case 'ward_unsupported':
                // Held engine state offers no retry/cancel/refund that could alter an already paid action.
                break;

            case 'damage_order':
                $damage = $game->choiceAwaiting();
                $select = StringSelect::new($id('damageorder', (string) $damage['id']))->setPlaceholder('Apply a replacement or prevention');
                foreach ($game->damageOrderOptions() as $value => $label) {
                    $select->addOption(Option::new($label, $value));
                }
                $message->addComponent(ActionRow::new()->addComponent($select));
                break;

            case 'entry_life':
                $entry = $game->choiceAwaiting();
                $row = ActionRow::new();
                foreach ($entry['options'] as $option) {
                    $row->addComponent(Button::new(Button::STYLE_SECONDARY, $id('entrylife', (string) $entry['id'], $option))
                        ->setLabel($option === 'pay' ? "Pay {$entry['life']} life" : "Don't pay"));
                }
                $message->addComponent($row);
                break;

            case 'mode':
                $select = StringSelect::new($id('mode'))->setPlaceholder('Choose a mode');
                foreach (array_slice($game->choiceAwaiting()['texts'], 0, 25, true) as $option => $text) {
                    $select->addOption(Option::new(Text::clip($text, 100), (string) $option));
                }
                $message->addComponent(ActionRow::new()->addComponent($select));
                break;

            case 'trigger':
                $trigger = $game->triggerAwaitingTargets();
                $slot = count((array) ($choice['trigger'] ?? []));
                $message->addComponent(self::targetSelect($id('trig'), $game, $seat, $game->agreeing($trigger['effects'], $game->awaitedTargets(), array_values((array) ($choice['trigger'] ?? []))), 'Choose a target for '.$trigger['label'], $slot, count($trigger['kinds'])));
                if ($slot > 0) {
                    $message->addComponent(ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, $id('cancel'))->setLabel('Start over')));
                } elseif (isset($trigger['keep'])) {
                    $message->addComponent(ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, $id('keeptargets'))->setLabel(count($trigger['keep']) > 1 ? 'Keep the targets' : 'Keep the target')));
                }
                break;

            case 'priority':
                $cast = $choice['cast'] ?? null;
                if ($cast !== null && in_array((int) $cast['id'], [...$player->hand, ...$game->commandCards($seat), ...$player->graveyard, ...$game->exile, ...array_column($game->plays($seat), 'id')], true)) {
                    self::castControls($message, $match, $seat, $cast);
                    break;
                }
                $activate = $choice['activate'] ?? null;
                if ($activate !== null && $game->canActivate($seat, (int) $activate['id'], (int) $activate['index'])) {
                    $object = $game->objects[(int) $activate['id']];
                    $asksX = $game->abilityLeavesX($object->id, (int) $activate['index']) && ! isset($activate['x']);
                    $kinds = $asksX ? [] : $game->abilityKinds($seat, $object->id, (int) $activate['index'], $activate['x'] ?? null);
                    $slot = count((array) ($activate['targets'] ?? []));
                    if ($asksX) {
                        $message->addComponent(self::xSelect($id('abilityx'), "{$object->name()}'s ability", $game->abilityXs($seat, $object->id, (int) $activate['index'])));
                    } elseif (isset($kinds[$slot])) {
                        $message->addComponent(self::targetSelect($id('atgt'), $game, $seat, $game->nextAbilityTargets($seat, $object->id, (int) $activate['index'], $activate['x'] ?? null, array_values((array) ($activate['targets'] ?? []))), "Choose a target for {$object->name()}'s ability", $slot, count($kinds)));
                    }
                    $message->addComponent(ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, $id('cancel'))->setLabel('Cancel')));
                    break;
                }
                $plays = array_slice($game->plays($seat), 0, 25);
                if ($plays !== []) {
                    $select = StringSelect::new($id('play'))->setPlaceholder('Play a land or cast a spell');
                    foreach ($plays as $play) {
                        $select->addOption(self::playOption($game, $play['id'], $play['how']));
                    }
                    $message->addComponent(ActionRow::new()->addComponent($select));
                }
                $abilities = array_slice($game->activatableAbilities($seat), 0, 25);
                if ($abilities !== []) {
                    $select = StringSelect::new($id('ability'))->setPlaceholder('Use an ability');
                    foreach ($abilities as [$objectId, $index]) {
                        $object = $game->objects[$objectId];
                        $ability = $object->definition()->activated[$index];
                        // The door of a Room is known by its name.
                        $door = $object->printed()->faces[$ability['effects'][0]['door'] ?? '']->name ?? null;
                        $says = $door === null ? $ability['text'] : "Unlock {$door} for ".strstr($ability['text'], ':', true).'.';
                        $select->addOption(Option::new(Text::clip($object->name(), 100), "{$objectId}.{$index}")
                            ->setDescription(Text::clip(str_replace('CARDNAME', $object->name(), $says), 100)));
                    }
                    $message->addComponent(ActionRow::new()->addComponent($select));
                }
                $message->addComponent(ActionRow::new()
                    ->addComponent(Button::new(Button::STYLE_PRIMARY, $id('pass'))->setLabel($game->stack === [] ? 'Pass priority' : 'Let it resolve'))
                    ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('auto'))->setLabel(($game->autoPass[$game->seatOf($playerId)] ?? true) ? 'Auto-pass: on' : 'Auto-pass: off'))
                    ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('panel'))->setLabel('Refresh')));
                break;

            default:
                $message->addComponent(ActionRow::new()
                    ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('panel'))->setLabel('Refresh'))
                    ->addComponent(Button::new(Button::STYLE_SECONDARY, $id('auto'))->setLabel(($game->autoPass[$game->seatOf($playerId)] ?? true) ? 'Auto-pass: on' : 'Auto-pass: off')));
        }

        return $message;
    }

    /**
     * The X and target pickers for a spell being cast.
     *
     * @param MatchMessageBuilder $message
     * @param MatchRecord         $match
     * @param int                 $seat
     * @param array               $cast    `id`, `x` (null until chosen) and `targets` chosen so far.
     */
    private static function castControls(self $message, MatchRecord $match, int $seat, array $cast): void
    {
        $game = $match->game;
        $object = $game->objects[(int) $cast['id']];
        $how = (string) ($cast['how'] ?? '');
        $card = Game::faceOf($object->printed(), $how);
        $options = in_array($how, Game::SPECIAL_PLAYS, true) ? null : Game::castOptions($how);

        if (Game::castLeavesX($card, $how) && ! isset($cast['x'])) {
            $message->addComponent(self::xSelect(self::id($match->id, 'x'), $card->name, $game->castXs($seat, $object->id, $how)));
        } elseif ($options !== null) {
            $kinds = Game::castTargetKinds($card, $options, $game, (int) $cast['x']);
            $slot = count((array) ($cast['targets'] ?? []));
            if (isset($kinds[$slot])) {
                $message->addComponent(self::targetSelect(self::id($match->id, 'tgt'), $game, $seat, $game->nextCastTargets($seat, $object->id, $how, (int) $cast['x'], array_values((array) ($cast['targets'] ?? []))), 'Choose a target for '.$card->name, $slot, count($kinds)));
            }
        }

        $message->addComponent(ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, self::id($match->id, 'cancel'))->setLabel('Cancel')));
    }

    /**
     * A menu of each X that can be chosen.
     *
     * @param string $customId
     * @param string $for
     * @param int[]  $xs
     *
     * @return ActionRow
     */
    private static function xSelect(string $customId, string $for, array $xs): ActionRow
    {
        $select = StringSelect::new($customId)->setPlaceholder(Text::clip("Choose X for {$for}", 150));
        foreach (array_slice($xs === [] ? [0] : $xs, 0, 25) as $x) {
            $select->addOption(Option::new("X = {$x}", (string) $x));
        }

        return ActionRow::new()->addComponent($select);
    }

    /**
     * A menu of targets for one target slot of a spell or ability.
     *
     * @param string   $customId
     * @param Game     $game
     * @param int      $seat
     * @param string[] $options
     * @param string   $placeholder
     * @param int      $slot
     * @param int      $count       How many targets it needs in all.
     *
     * @return ActionRow
     */
    private static function targetSelect(string $customId, Game $game, int $seat, array $options, string $placeholder, int $slot, int $count): ActionRow
    {
        $select = StringSelect::new($customId)->setPlaceholder(Text::clip($placeholder.($count > 1 ? ' ('.($slot + 1)." of {$count})" : ''), 150));
        foreach (array_slice($options, 0, 25) as $target) {
            $select->addOption(Option::new(Text::clip(self::targetLabel($game, $target, $seat), 100), $target));
        }

        return ActionRow::new()->addComponent($select);
    }

    /**
     * One option of a word choice, as the player reads it.
     *
     * @param Game   $game
     * @param array  $word   The choice waiting; see {@see Game::choiceAwaiting()}.
     * @param string $option
     *
     * @return string
     */
    public static function wordLabel(Game $game, array $word, string $option): string
    {
        return match ($word['why']) {
            'x' => $option === 'no' ? 'Do not pay' : "X = {$option}",
            'tokens' => $option === 'those' ? 'Those that would be created' : $option,
            'pile' => (Game::WORDS['pile'][$option] ?? $option).mb_strimwidth(': '.$game->pileSaid($word['then'], $option), 0, 80, '…'),
            default => Game::WORDS[$word['why']][$option] ?? $option,
        };
    }

    /**
     * What the player is being asked to do.
     *
     * @param Game        $game
     * @param int         $seat
     * @param string|null $decision
     * @param array       $choice
     *
     * @return string
     */
    public static function prompt(Game $game, int $seat, ?string $decision, array $choice): string
    {
        $player = $game->players[$seat];
        if (OptionalChoices::has($decision)) {
            $optional = $game->choiceAwaiting();

            return OptionalChoices::text($optional, 'prompt', isset($optional['target']) ? $game->players[(int) substr($optional['target'], 2)]->name : '');
        }

        return match ($decision) {
            'pick' => '**'.$game->choiceAwaiting()['label'].'**: '.self::PICKS[$game->choiceAwaiting()['why']]['prompt'],
            'word' => '**'.$game->choiceAwaiting()['label'].'**: '.self::WORDS[$game->choiceAwaiting()['why']]['prompt']
                .(in_array($game->choiceAwaiting()['why'], ['moved', 'tally'], true) ? $game->countersAsked($game->choiceAwaiting()['then']) : '')
                .($game->choiceAwaiting()['why'] === 'share' ? " {$game->choiceAwaiting()['left']} left to divide. How much does **{$game->describeTarget($game->choiceAwaiting()['aim'])}** get? Each target gets at least 1, and the last one gets the rest." : '')
                .($game->choiceAwaiting()['why'] === 'pile' ? "\n1. {$game->pileSaid($game->choiceAwaiting()['then'], 'one')}\n2. {$game->pileSaid($game->choiceAwaiting()['then'], 'two')}" : '')
                .($game->choiceAwaiting()['why'] === 'x' ? ' '.str_replace('CARDNAME', $game->choiceAwaiting()['label'], $game->choiceAwaiting()['then']['text'] ?? '').'.' : '')
                .(isset($game->choiceAwaiting()['seen']) ? "\nTheir hand: ".(implode(', ', $game->choiceAwaiting()['seen']) ?: 'no cards').'.' : ''),
            'sacrifice' => self::sacrificePrompt($game, $choice),
            'ward_payment' => '**'.$game->choiceAwaiting()['label'].'**: you may pay this cost. Declining counters only the referenced spell or ability if it is still counterable. This ability does not target.',
            'trigger_order' => 'Choose the next ability to put on the stack from your simultaneous group. Earlier selections resolve later; other controllers keep their active-player order.',
            'ward_unsupported' => 'This opt-in game is held for review: '.$game->choiceAwaiting()['reason'].' No automatic payment, cancellation or refund is available.',
            'damage_order' => 'Choose what applies next to the damage to **'.$game->describeTarget($game->choiceAwaiting()['target']).'**. Damage waits until all replacement and prevention choices are complete.',
            'entry_life' => 'As **'.$game->choiceAwaiting()['label'].'** enters, you may pay '.$game->choiceAwaiting()['life'].' life. If you do not, it enters tapped.'.($game->choiceAwaiting()['tapped'] ? ' It enters tapped regardless of payment because of another effect.' : ''),
            'fabricate' => '**'.$game->choiceAwaiting()['label'].'**: put '.$game->choiceAwaiting()['count'].' +1/+1 counters on it, or create that many 1/1 colorless Servo artifact creature tokens.',
            'optional_recover' => '**'.$game->choiceAwaiting()['label'].'**: you may pay '.$game->choiceAwaiting()['cost'].' to return the original graveyard card to your hand. Otherwise, exile it. This does not target.',
            'optional_madness' => '**'.$game->objects[$game->choiceAwaiting()['object']]->name().'**: cast this card for its Madness cost, or put it into its owner’s graveyard.',
            'mulligan' => $player->mulligans === 0
                ? 'Keep this hand, or shuffle it away and draw a new seven?'
                : "Mulligan {$player->mulligans}: if you keep, you put {$player->mulligans} card".($player->mulligans === 1 ? '' : 's').' on the bottom.',
            'bottom' => "Choose {$player->toBottom} card".($player->toBottom === 1 ? '' : 's').' to put on the bottom of your library.',
            'attack' => 'Choose your attackers, then **Attack**. They attack '.$game->players[$game->defender()]->name.($game->attackTargets() === [] ? '.' : ', or the planeswalkers and battles you choose them for.'),
            'block' => 'For each attacker, choose the creatures that block it, then **Confirm blocks**. Each creature blocks one attacker.',
            'discard' => match (true) {
                $game->choiceAwaiting() === null => 'You have more than seven cards. Choose what to discard.',
                ($game->choiceAwaiting()['from'] ?? $seat) !== $seat => 'Choose a card for '.$game->players[$game->choiceAwaiting()['from']]->name.' to '.(($game->choiceAwaiting()['exile'] ?? false) ? 'have exiled' : 'discard').'.',
                $game->choiceAwaiting()['upTo'] ?? false => 'Choose up to '.min($game->discardCount(), count($player->hand)).' cards to discard, or none.',
                $game->choiceAwaiting()['may'] ?? false => 'You may discard a card'.(($game->choiceAwaiting()['draw'] ?? 0) > 0 ? ' to draw '.$game->choiceAwaiting()['draw'] : '').'.',
                default => 'Choose '.$game->discardCount().' card'.($game->discardCount() === 1 ? '' : 's').' to '.(($game->choiceAwaiting()['exile'] ?? false) ? 'exile' : 'discard').'.',
            },
            'trigger' => isset($game->triggerAwaitingTargets()['options'])
                ? (isset($game->triggerAwaitingTargets()['keep']) ? 'You may choose new targets for **' : 'Change the target of **').$game->triggerAwaitingTargets()['label'].'**.'
                : 'Choose targets for **'.$game->triggerAwaitingTargets()['label'].'**, which just triggered: '.$game->triggerAwaitingTargets()['text'],
            'scry', 'surveil' => (isset($game->choiceAwaiting()['explores']) ? "{$game->choiceAwaiting()['explores']} explores " : ucfirst($decision).' ').count($game->choiceAwaiting()['cards']).": from the top of your library, these are\n"
                .implode("\n", array_map(fn (int $id) => '- '.self::cardLabel($game->objects[$id]), $game->choiceAwaiting()['cards']))
                ."\nChoose any to put ".($decision === 'scry' ? 'on the bottom' : 'into your graveyard').', or keep them all on top.',
            'look' => match (true) {
                isset($game->choiceAwaiting()['top']) => self::topPrompt($game),
                isset($game->choiceAwaiting()['search']) => self::searchPrompt($game),
                ($game->choiceAwaiting()['to'] ?? null) === 'split' => 'Search your library: find up to two basic lands and reveal them. Choose which enters tapped; the other goes into your hand. Then shuffle once.',
                $game->choiceAwaiting()['rest'] === 'split' => 'Choose one of the two revealed lands to put onto the battlefield tapped. The other goes into your hand. Then shuffle your library.',
                default => 'Search your library: choose '.($game->choiceAwaiting()['take'] > 1 ? 'up to '.$game->choiceAwaiting()['take'].' cards' : 'a card').' to put '.Game::FOUND_GOES[$game->choiceAwaiting()['to'] ?? 'hand'].'. Then your library is shuffled.',
            },
            'mode' => 'Choose the mode for **'.$game->choiceAwaiting()['label'].'**, which just triggered.',
            'priority' => match (true) {
                isset($choice['cast']) => 'Finish casting your spell, or cancel.',
                isset($choice['activate']) => 'Finish using the ability, or cancel.',
                $game->stack === [] => "You have priority ({$game->step->label()}).",
                default => 'Something is on the stack: respond, or let it resolve.',
            },
            default => $game->stage === Game::OVER ? 'The game is over.' : 'Nothing to do right now; the game is waiting on your opponent.',
        };
    }

    /** Which of the top cards of a library are asked for, and what happens to the others. */
    private static function topPrompt(Game $game): string
    {
        $choice = $game->choiceAwaiting();
        $top = $choice['top'];
        $act = $top['acts'][0] ?? [];
        $whose = $top['by'] === $top['of'] ? 'your library' : $game->players[$top['of']]->name."'s library";
        $hand = $game->players[$top['of']]->name."'s hand".(isset($top['also']) ? " and {$top['also']}" : '');
        $lines = [match ($top['how']) {
            'grave' => 'From your graveyard, ',
            'hand' => $choice['seat'] === $top['of'] ? 'From your hand, ' : "From {$hand}, ",
            default => "From the top of {$whose}, ",
        }.(count($choice['cards']) === 1 ? 'this is' : 'these are')];
        array_push($lines, ...array_map(fn (int $id) => '- '.self::cardLabel($game->objects[$id]), array_slice($choice['cards'], 0, 30)), ...(count($choice['cards']) > 30 ? ['- and '.(count($choice['cards']) - 30).' more'] : []));
        if ($choice['take'] === 0) {
            return implode("\n", [...$lines, 'There is nothing to choose.']);
        }
        if ($choice['to'] === 'top' && $choice['take'] === count($choice['cards']) && ($act['all'] ?? null) === 'left') {
            return implode("\n", [...$lines, 'Choose them in the order you want to draw them. Those you leave out stay below, as they are.']);
        }
        if (isset($act['halves'])) {
            $first = intdiv(count($choice['cards']) + 1, 2);
            $lines = ['The first pile:', ...array_slice($lines, 1, $first), 'The second pile:', ...array_slice($lines, $first + 1)];

            return implode("\n", [...$lines, 'Choose a card of the pile to turn face up. The other pile stays face down, and another player chooses one of the piles.']);
        }
        if (isset($act['piles'])) {
            $lines[0] = 'Separate these into two piles:';

            return implode("\n", [...$lines, 'Choose any of them to put '.Game::FOUND_GOES[$choice['to']].'. The others are the '.($choice['to'] === 'pile' ? 'second' : 'face-down').' pile, and another player chooses one of the two.']);
        }
        $rest = array_values(array_filter($top['acts'], fn (array $act) => $act['rest'] ?? false))[0]['to'] ?? null;
        if ($top['how'] === 'hand') {
            $goes = $act['narrows'] ?? false ? 'to reveal' : (['stay' => 'for what follows', 'exile' => 'to exile', 'discard' => 'to be discarded'][$choice['to']] ?? 'to put '.str_replace('your', 'their', Game::FOUND_GOES[$choice['to']]));
            $may = count($choice['eligible']) < count($choice['cards']) ? ' Not every card can be chosen.' : '';
            $lines[] = ($choice['may'] ? 'You may choose '.($choice['take'] === 1 ? 'one' : "up to {$choice['take']}") : "Choose {$choice['take']}")." {$goes}.{$may}";

            return implode("\n", $lines);
        }
        $goes = $choice['to'] === 'stay' ? 'reveal' : 'put '.($top['by'] === $top['of'] ? Game::FOUND_GOES[$choice['to']] : str_replace('your library', 'that library', Game::FOUND_GOES[$choice['to']]));
        $others = match ($rest) {
            null => '',
            'graveyard' => ' The rest go into the graveyard.',
            'hand' => ' The rest go into your hand.',
            'exile' => ' The rest go into exile.',
            'top' => ' The rest go back on top.',
            'shuffle' => ' Then the library is shuffled.',
            default => ' The rest go on the bottom in a random order.',
        };
        $many = ($act['whole'] ?? false) && $choice['take'] > 1 ? "all {$choice['take']} or none" : ($choice['take'] === 1 ? 'one' : "up to {$choice['take']}");
        $pays = isset($act['life']) ? " You pay {$act['life']} life for each." : '';
        $lines[] = ($choice['may'] ? "You may choose {$many}" : "Choose {$choice['take']}")." to {$goes}.{$pays}{$others}";

        return implode("\n", $lines);
    }

    /** What a search asks for, or what is still to be said about the cards found. */
    private static function searchPrompt(Game $game): string
    {
        $choice = $game->choiceAwaiting();
        $search = $choice['search'];
        $goes = Game::FOUND_GOES[$choice['to']];
        if (isset($search['first'])) {
            $names = implode(' and ', array_map(fn (int $id) => '**'.$game->objects[$id]->name().'**', $search['first']));

            return "You found {$names}. ".($search['to'] === 'either' ? 'Put it into your hand, or take none to put it into your graveyard.' : "Choose which to put {$goes}; the other goes into your hand.");
        }
        $what = $choice['take'] === 1 ? ($choice['may'] ? 'up to one card' : 'a card') : ($choice['may'] ? 'up to ' : '')."{$choice['take']} cards";
        $asks = [
            ...(isset($search['exactly']) ? ["Choose {$search['exactly']}, or none at all."] : []),
            ...(($search['different'] ?? false) ? ['No two may have the same name.'] : []),
            ...(isset($search['total']) ? ["Their total mana value can be at most {$search['total']}."] : []),
            ...(count($search['slots']) > 1 ? ['One of each kind it names.'] : []),
        ];
        $whose = $search['by'] === $search['of'] ? 'your library' : $game->players[$search['of']]->name."'s library";

        return implode(' ', ['Search '.implode(' and ', [$whose, ...array_map(fn (string $zone) => "your {$zone}", $search['from'] ?? [])]).": choose {$what} to put {$goes}.", ...$asks, 'Then the library is shuffled.']);
    }

    /** Describes the pending choice and earlier public battlefield selections. */
    private static function sacrificePrompt(Game $game, array $choice): string
    {
        $pending = $game->choiceAwaiting();
        $names = fn (array $ids) => implode(', ', array_map(fn (int $id) => $game->objects[$id]->name(), $ids));
        $group = $pending['groups'][$pending['group']];
        $does = $pending['does'] ?? ['do' => 'sacrifice'];
        $how = $pending['min'] === $pending['count'] ? "exactly {$pending['count']}" : "from {$pending['min']} to {$pending['count']}";
        $rest = match ($does['do']) {
            'destroy' => 'Everything else it names is destroyed.',
            'library' => 'You shuffle the rest into your library.',
            default => "You {$does['do']} the rest.",
        };
        $lines = [($does['do'] === 'choose' ? "Choose {$how}. What the card does next is done to these, or to all but these." : "Choose {$how} to ".self::OWN_DEEDS[($does['keep'] ?? false) ? 'keep' : $does['do']].'.').(($does['keep'] ?? false) ? " {$rest}" : '')
            .(isset($group['kinds']) ? ' One of each kind it names.' : '').(isset($group['total']) ? " Their total power can be at most {$group['total']}." : '')
            .(isset($group['few']) ? ' What you leave out stays tapped.' : ' All selections wait until every player has chosen.'),
            'Selected: '.(($choice['sacrifice']['selected'] ?? []) === [] ? 'none' : $names($choice['sacrifice']['selected']))];
        foreach ($pending['groups'] as $group) {
            if ($group['selected'] !== null && $group['selected'] !== []) {
                // Nobody else gets to see a card of a hand before it moves.
                $lines[] = 'Already chosen by '.$game->players[$group['seat']]->name.': '.match ($does['zone'] ?? null) {
                    GameObject::HAND => count($group['selected']).' from their hand',
                    'own' => count($group['selected']).' from their hand or the battlefield',
                    default => $names($group['selected']),
                };
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param string                $customId
     * @param string                $placeholder
     * @param int[]                 $objects
     * @param callable(int): Option $option
     * @param int                   $min
     * @param int                   $max
     *
     * @return ActionRow
     */
    private static function cardSelect(string $customId, string $placeholder, array $objects, callable $option, int $min, int $max): ActionRow
    {
        $objects = array_slice(array_values($objects), 0, 25);
        $select = StringSelect::new($customId)
            ->setPlaceholder(Text::clip($placeholder, 150))
            ->setMinValues(min($min, count($objects)))
            ->setMaxValues(max(1, min($max, count($objects))));
        foreach ($objects as $object) {
            $select->addOption($option($object));
        }

        return ActionRow::new()->addComponent($select);
    }

    /**
     * One way to play a card, for the play menu: see {@see Game::plays()}.
     *
     * @param Game   $game
     * @param int    $id
     * @param string $how
     *
     * @return Option
     */
    public static function playOption(Game $game, int $id, string $how): Option
    {
        $object = $game->objects[$id];
        // The back of a card, or one door of a Room, is offered as what it is.
        $card = Game::faceOf($object->printed(), $how);
        $options = in_array($how, Game::SPECIAL_PLAYS, true) ? null : Game::castOptions($how);
        $way = $options === null ? match ($how) {
            'cycle' => "cycle {$card->costText('cycling')}",
            'unearth' => "unearth {$card->unearth}",
            'regrow' => (isset($card->altCosts['regrowTo']) ? 'return to the battlefield' : 'return to hand')." for {$card->costText('regrow')}",
            'foretell' => 'foretell for {2}',
            'companion' => 'put your companion into your hand for {3}',
            'bloodrush' => "bloodrush {$card->altCosts['bloodrush']}",
            default => "{$how} {$card->costText($how)}",
        } : implode(', ', array_filter([
            $options['exiled'] === 'plot' ? 'plotted, free' : '',
            $options['exiled'] === 'suspended' ? 'suspended, free' : '',
            $options['exiled'] === 'cascade' ? 'cascade, free' : '',
            $options['exiled'] === 'warp' ? 'from exile' : '',
            in_array($options['exiled'], ['permitted', 'any mana', 'any snow mana', 'any colorless mana', 'free'], true) || str_starts_with($options['exiled'], 'for {')
                ? ([GameObject::GRAVEYARD => 'from a graveyard', GameObject::LIBRARY => 'from the top', GameObject::HAND => 'from a hand'][$object->zone] ?? 'from exile').(['permitted' => '', 'any mana' => ' with any mana', 'any snow mana' => ' with snow mana as any color', 'any colorless mana' => ' with colorless mana as any color', 'free' => ', free'][$options['exiled']] ?? " {$options['exiled']}") : '',
            $options['exiled'] === 'madness' ? "madness {$card->altCosts['madness']}" : '',
            $options['exiled'] === 'foretell' ? "foretold, {$card->altCosts['foretell']}" : '',
            $options['exiled'] === 'airbend' ? 'airbent, {2}' : '',
            $options['entwined'] ? (isset($card->altCosts['teamwork']) ? "teamwork {$card->altCosts['teamwork']}, both modes" : "entwined +{$card->costText('entwine')}") : '',
            $options['alt'] === '' ? '' : "{$options['alt']} {$card->costText($options['alt'])}",
            $options['faceDown'] ? 'face down for {3}' : '',
            $options['flashback'] ? "flashback {$card->costText('flashback')}" : '',
            $options['rebound'] ? 'rebound, free' : '',
            $options['bestowed'] ? "bestow {$card->bestow['cost']}" : '',
            $options['grave'] === 'escape' ? "escape {$card->altCosts['escape']}" : '',
            $options['grave'] === 'disturb' ? "disturb {$card->altCosts['disturb']} as {$card->back?->name}" : '',
            in_array($options['grave'], ['jumpstart', 'retrace', 'harmonize', 'mayhem'], true) ? ($options['grave'] === 'jumpstart' ? 'jump-start' : $options['grave']).' from the graveyard' : '',
            $options['bargained'] ? 'bargained' : '',
            $options['gifted'] ? 'gift promised to an opponent' : '',
            $options['evidence'] ? "collecting evidence {$card->altCosts['evidence']}" : '',
            $options['team'] ? "teamwork {$card->altCosts['teamwork']}" : '',
            $options['casualty'] ? 'casualty, copied' : '',
            $options['conspire'] ? 'conspire, copied' : '',
            $options['buyback'] ? "buyback +{$card->costText('buyback')}" : '',
            $options['kicked'] && ! $options['bargained'] && ! $options['gifted'] && ! $options['evidence'] && ! $options['team'] ? (in_array(TextParser::OPTIONAL_COST, $card->keywords, true) ? ($options['kicks'] > 1 ? "{$options['kicks']}× " : '').$card->costText('kicker') : (in_array('offspring', $card->keywords, true) ? "offspring +{$card->kicker}" : (in_array('replicate', $card->keywords, true) ? 'replicated '.max(1, $options['kicks']).'× +'.str_repeat((string) $card->kicker, max(1, $options['kicks'])) : ($options['kicks'] > 1 ? "kicked {$options['kicks']}× +".str_repeat((string) $card->kicker, $options['kicks']) : "kicked +{$card->costText('kicker')}")))) : '',
            $options['modes'] === [] ? '' : 'mode '.implode(' + ', array_map(fn (int $mode) => $mode + 1, $options['modes'])),
            $options['splice'] === [] ? '' : 'splicing '.implode(' and ', array_map(fn (int $splicer) => $game->objects[$splicer]->name().' +'.($game->objects[$splicer]->printed()->altCosts['splice'] ?? ''), $options['splice'])),
        ]));
        $description = $options !== null && $options['modes'] !== []
            ? implode(' + ', array_map(fn (int $mode) => str_replace('CARDNAME', $card->name, $card->modes[$mode]['text']), $options['modes']))
            : self::cardDescription($object, $card === $object->printed() ? null : $card);

        return Option::new(Text::clip($card->name.($way === '' ? '' : " — {$way}"), 100), "{$id}:{$how}")->setDescription(Text::clip($description, 100));
    }

    private static function permanentOption(Game $game, int $id): Option
    {
        $object = $game->objects[$id];
        $card = $object->definition();
        $stats = $game->isCreature($object) ? "{$game->power($object)}/{$game->toughness($object)}" : $card->typeLine;
        $keywords = self::keywordsOf($game, $object);

        return Option::new(Text::clip($object->name(), 100), (string) $id)
            ->setDescription(Text::clip($stats.($keywords === [] ? '' : ' · '.ObjectText::say(implode(', ', $keywords))), 100));
    }

    /** @return string[] A permanent's keywords, the abilities it was given in quotes, and what it became. */
    private static function keywordsOf(Game $game, GameObject $object): array
    {
        $keywords = array_filter($game->keywords($object), fn (string $keyword) => ! str_starts_with($keyword, TextParser::BECOMES));
        $keywords = array_map(fn (string $keyword) => match (true) {
            str_starts_with($keyword, TextParser::GIVEN) => '"'.TextParser::sayingGiver(substr($keyword, strlen(TextParser::GIVEN))).'"',
            str_starts_with($keyword, TextParser::MAY_PLAY.'{') => str_replace('CARDNAME', $object->name(), (string) (json_decode(substr($keyword, strlen(TextParser::MAY_PLAY)), true)['text'] ?? '')),
            default => $keyword,
        }, $keywords);

        return [
            ...$object->changes() === [] ? [] : ["now {$object->definition()->typeLine}"],
            ...$object->losesAbilities() ? ['lost its abilities'] : [],
            ...array_values($keywords),
        ];
    }

    /**
     * A card in hand: name, cost and type line.
     *
     * @param GameObject $object
     *
     * @return string
     */
    public static function cardLabel(GameObject $object): string
    {
        return "**{$object->name()}** ".self::cardDescription($object);
    }

    private static function cardDescription(GameObject $object, ?CardDefinition $card = null): string
    {
        $card ??= $object->definition();
        $stats = $card->power !== null ? " {$card->power}/{$card->toughness}" : '';

        return trim(((string) $card->cost).' · '.$card->typeLine.$stats, ' ·');
    }

    /** One target, as a player of `$seat` reads it. */
    public static function targetLabel(Game $game, string $target, int $seat): string
    {
        $parts = explode(':', $target);

        return match ($parts[0]) {
            'p' => (int) $parts[1] === $seat ? "You ({$game->players[$seat]->name})" : $game->players[(int) $parts[1]]->name,
            'o' => str_replace('**', '', self::permanent($game, $game->objects[(int) $parts[1]])).($game->objects[(int) $parts[1]]->controller === $seat ? ' (yours)' : ''),
            '-' => 'No target',
            default => 'Spell: '.$game->describeTarget($target),
        };
    }
}
