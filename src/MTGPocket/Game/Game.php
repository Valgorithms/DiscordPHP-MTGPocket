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

use MTGPocket\Game\Effects\CounterEffects;
use MTGPocket\Game\Effects\DamageEffects;
use MTGPocket\Game\Effects\EffectContext;
use MTGPocket\Game\Effects\EffectTable;
use MTGPocket\Game\Effects\LibraryEffects;
use MTGPocket\Game\Effects\PaymentEffects;
use MTGPocket\Game\Effects\PermanentEffects;
use MTGPocket\Game\Effects\PlayerEffects;
use MTGPocket\Game\Effects\SpellEffects;
use MTGPocket\Game\Effects\TokenEffects;
use MTGPocket\Game\Effects\ZoneEffects;
use MTGPocket\Game\Layers\GameLayerBridge;
use MTGPocket\Game\Mana\ManaCost;
use MTGPocket\Game\Protocol\EmitsEvents;
use MTGPocket\Game\Protocol\GameEvent;
use MTGPocket\Game\Seats\SeatOrder;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * A two-player game of Magic under the Comprehensive Rules: the opening
 * hands and London mulligan, the turn structure, priority and the stack,
 * playing lands, casting spells with automatic mana payment, combat,
 * triggered and activated abilities (loyalty and Equip included), tokens
 * and state-based actions; and in Commander games, the command zone,
 * commander tax and commander damage (rule 903).
 *
 * Every action checks that the rules allow it and throws a
 * {@see GameException} (changing nothing) when they do not. After each
 * action the game runs on by itself until a player has a choice to make:
 * state-based actions are checked whenever a player would get priority,
 * and a player who has nothing they could do passes priority
 * automatically, except in their own first main phase.
 *
 * The whole game is plain data ({@see toArray()}), so it can be saved
 * between actions, and shuffles come from a seed, so it can be replayed.
 *
 * @since 0.3.0
 */
final class Game
{
    use EmitsEvents;
    use CrKernelParity;
    use WardObservation;
    use WardExecution;
    use Entering;
    use TriggerOrdering;
    use DamageResolution;
    use Prevention;
    use PaidActionContinuation;
    use RecoverResolution;
    use MadnessResolution;
    use ObjectSelection;
    use Costs;
    use Giving;
    use Passing;
    use Quantities;
    use Changes;
    use ManaSources;
    use Copies;
    use WordChoices;
    use Dividing;
    use ChosenX;
    use Permissions;
    use Preparing;
    use Exiled;
    use Suspending;
    use Faces;
    use FaceDown;
    use CastLimits;
    use CommandZone;
    use Dungeons;
    use Elsewhere;
    use Agreeing;
    use Attaching;
    use Chance;
    use Turns;
    use Steering;
    use OwnChoices;
    use Endowing;
    use Unless;
    use DoneBy;
    use Repeating;
    use OnStack;
    use OtherAbilities;
    use Outside;
    use Searches;
    use Piles;
    use TopCards;
    use Control;
    use Combat;
    use Battles;
    use Phasing;
    use Transforming;
    use Happenings;
    use Later;
    use Counters;
    use CounterEffects;
    use DamageEffects;
    use LibraryEffects;
    use PaymentEffects;
    use PermanentEffects;
    use PlayerEffects;
    use Replacing;
    use Standing;
    use Untapping;
    use SpellEffects;
    use TokenEffects;
    use ZoneEffects;

    public const string MULLIGAN = 'mulligan';
    public const string PLAYING = 'playing';
    public const string OVER = 'over';

    public const int OPENING_HAND = 7;

    /** How small a deck may be, when the game mode does not say. */
    public const int DECK_MIN = 60;

    /** Combat damage from one commander that loses the game (rule 903.10a). */
    public const int COMMANDER_DAMAGE = 21;
    public const int MAX_LOG = 50;

    /** @var GamePlayer[] By seat. */
    public array $players = [];

    /** @var array<int, GameObject> By id. */
    public array $objects = [];

    /** @var int[] Permanents, in the order they entered. */
    public array $battlefield = [];

    /**
     * Spells and abilities; the last is the top. An ability also has `kind`
     * (`ability`), its `effects`, its target `kinds` and a `label`; its
     * `object` is its source.
     *
     * @var array<int, array{id: int, object: int, incarnation: int, controller: int, x: int, targets: string[], kind?: string, effects?: array[], kinds?: string[], label?: string}>
     */
    public array $stack = [];

    /**
     * Abilities that have triggered and wait to be put on the stack the next
     * time a player would receive priority (rule 603.3).
     *
     * @var array<int, array{source: int, incarnation: int, controller: int, effects: array[], kinds: string[], label: string, text: string}>
     */
    public array $pendingTriggers = [];

    /**
     * A rules decision, including an as-enters life payment. Resolution
     * waits for the responsible player; `resume` stores the remaining steps.
     *
     * @var array{type: string, seat: int, cards?: int[], id?: int, options?: string[], counterKind?: string, resume?: array}|null
     */
    public ?array $pendingChoice = null;

    /**
     * Persisted rules-state format; unversioned records are version 1.
     * Version 21 adds the exact half-life Recover cost; older mana Recover remains compatible.
     * Version 20 adds default-off fixed Ward and bounded controller-selected trigger groups; 19 pins already-paid targets.
     * Version 18 adds explicit Recover choices. Version 17 adds bounded resumable damage; older versions migrate it empty.
     */
    public const int STATE_VERSION = 22;

    /** As many of `X target creatures` as can be chosen. */
    private const int MOST_TARGETS = 20;

    /** Counters that give what they are called (rule 122.1b). */
    private const array KEYWORD_COUNTERS = ['flying', 'first strike', 'double strike', 'deathtouch', 'decayed', 'exalted', 'haste', 'hexproof', 'indestructible', 'lifelink', 'menace', 'reach', 'shadow', 'trample', 'vigilance'];

    /** The most tokens an effect leaves one player with. Not a rule of Magic: it keeps one match from holding up all others. */
    public const int MOST_TOKENS = 100;

    /** The most counters put on a permanent at once, for the same reason. */
    public const int MOST_COUNTERS = 100000;

    /** The made-up keyword of what has its power and toughness switched. */
    public const string SWITCHED = 'power and toughness switched';

    /** @var array<int, array> Entries waiting for an as-enters life choice. */
    private array $pendingEntries = [];

    /** Monotonic identity prevents an old panel from answering a later choice. */
    private int $nextChoiceId = 1;

    /** @var int[] */
    public array $exile = [];

    /** @var int[] The command zone. */
    public array $command = [];

    /** @var array<int, int> Each commander, by object id, with how many times it has been cast from the command zone. */
    public array $commanders = [];

    public string $stage = self::MULLIGAN;
    public int $turn = 1;
    public int $startingPlayer = 0;
    public int $active = 0;
    public Step $step = Step::Untap;
    public ?int $priority = null;

    /** Players who have passed in succession with nothing happening since. */
    public int $passes = 0;

    /** Conditions about the source of an ability, which may have left or changed since: asked only as it triggers. So is the untap step, which nothing resolves in. */
    private const string ABOUT_SOURCE = '/\b(?:self|counters|tapped|untapped|attacking|has_counter|enchanted|equipped|renowned|monstrous|entered_self|cast_it|cast_as|was_kicked|worn|cast_hand|spent|spent_none|unprepared|self_attacked|your_untap)\b(?![^{]*\})/';

    /** What both players do with the card they revealed as they clashed. */
    private const array AFTER_CLASH = ['type' => 'done_by', 'each' => 'player', 'does' => [
        ['type' => 'top', 'how' => 'look', 'count' => 1, 'acts' => [['to' => 'bottom', 'slots' => [['filter' => 'any', 'count' => 1]], 'may' => true]]],
    ]];

    /** Events of a card itself, wherever it is by then. */
    private const array OF_THE_CARD = ['cycled', 'madness', 'to_graveyard_anywhere', 'to_graveyard_from_library', 'haunted_dies'];

    /** Ways in {@see plays()} that are not casting a spell. */
    public const array SPECIAL_PLAYS = ['companion', 'cycle', 'unearth', 'plot', 'suspend', 'ninjutsu', 'regrow', 'foretell', 'eternalize', 'embalm', 'scavenge', 'transmute', 'bloodrush'];

    /** Other ways to cast a spell than for its mana cost, as in {@see CardDefinition::$altCosts}; see {@see castOptions()}. */
    private const array ALT_WAYS = ['dash', 'evoke', 'warp', 'overload', 'prototype', 'blitz', 'awaken', 'freerunning', 'prowl', 'surge', 'spectacle', 'cleave', 'mastery', 'miracle', 'sneak', 'emerge', 'webslinging', 'mutate', 'impending', 'conditional', 'offering'];

    /** @var array<int, string|true> Attacking creatures, and what each attacks: true for the player; see {@see Battles}. */
    public array $attackers = [];

    /** @var array<int, int> Blocking creature => the attacker it blocks, in declaration order. */
    public array $blockers = [];

    /** @var array<int, int[]> Blocking creature => the other attackers it blocks (`can block an additional creature each combat`). */
    public array $extraBlocks = [];

    /** @var array<int, true> Attackers that were blocked, even if their blockers have left. */
    public array $blocked = [];

    /** The turn in which all combat damage is prevented (`Prevent all combat damage that would be dealt this turn.`). */
    public int $fogTurn = 0;

    /** The turn in which damage can't be prevented (`Damage can't be prevented this turn.`). */
    public int $unpreventableTurn = 0;

    /** @var array<int, int> Combat damage each source dealt to players in this damage step, for `that many`; not saved, read as triggers are put on the stack. */
    private array $combatDealt = [];

    /** How many creatures attacked in the last attack declared (Windbrisk Heights). */
    public int $attackedWith = 0;

    /** @var array<string, string> A card returned to the battlefield, by its old target, for `It gains haste …` after it. */
    private array $followed = [];

    /** @var array[] What the effect just applied leads to, before the rest of its ability; see runSteps(). */
    private array $nextSteps = [];

    /** @var array<string, int> Damage to prevent this turn, by target (`p:SEAT` or `o:ID`) (rule 615). */
    public array $prevent = [];

    /** @var array<int, array{seat: int, cost: string, turn: int, name: string, lose: bool}> The Pacts: pay at its caster's next upkeep or lose the game. */
    public array $pacts = [];

    /** @var list<array{createdTurn: int, source: int, incarnation: int, controller: int, label: string}> One-card draws waiting for the next turn's upkeep. */
    public array $delayedDraws = [];

    /** @var int[] Permanents with "Whenever CARDNAME becomes tapped" seen tapped at the last check. */
    public array $seenTapped = [];

    /** @var array<string, int> Who gains life equal to the damage a shield in {@see $prevent} prevents, by target. */
    public array $preventGain = [];

    /** Creatures that died in turn `$diedTurn`, for `if N or more creatures died this turn`. */
    public int $died = 0;

    public int $diedTurn = 0;

    /**
     * What happened this turn, for `if you sacrificed a permanent this turn`:
     * what, who, the object, and what its card does not say (see {@see happens()}).
     *
     * @var list<array{string, int, int, string}>
     */
    public array $happened = [];

    /** @var list<array{string, int, int, string}> The same for the turn before: `if you lost life last turn`. */
    public array $happenedBefore = [];

    /** Each player's starting life, for `if your life total is greater than your starting life total`. */
    public int $startingLife = GamePlayer::STARTING_LIFE;

    /** The last turn a nonland permanent left the battlefield, and the last turn a spell was cast for its warp cost, for Void. */
    public int $nonlandLeftTurn = 0;

    public int $warpedTurn = 0;

    /** The power the creature dying right now last had on the battlefield, for `if it had power 3 or greater`; only read while its dies triggers are queued. */
    private int $diedPower = 0;

    /** Whether the creature dying right now last had a +1/+1 counter on the battlefield; read like {@see $diedPower}. */
    private bool $diedWithCounter = false;

    /** @var array{0: string, 1: int}|null The kind of the counters just put on a permanent, and whose doing it was; see Counters::countersWerePut(). */
    private ?array $countersPut = null;

    /** Spells cast in turn `$spellsTurn`, by anyone, for storm (rule 702.40). */
    public int $spellsCast = 0;

    public int $spellsTurn = 0;

    /** Spells cast in the turn before `$spellsTurn`, when that was the turn before it. */
    public int $spellsBefore = 0;

    /** `day`, `night`, or null while it is neither (rule 726). */
    public ?string $dayNight = null;

    /** @var array<int, int> Seat => the last turn an Assassin or commander they controlled dealt combat damage to a player, for freerunning (rule 702.173). */
    public array $freerun = [];

    /** @var int[] Seats taking extra turns after this one, the next first (rule 500.7). */
    public array $extraTurns = [];

    /** @var array<int, true> Creatures that dealt first-strike damage this combat. */
    public array $struckFirst = [];

    /** @var array<int, string> What blocked creatures strike in this step, `attacked` or `blockers`, by their ids; see dealsCombatDamage(). */
    public array $strikes = [];

    /** @var array<int, int> Creatures to destroy at end of combat, by id, with the incarnation that was marked. */
    public array $destroyAtEndOfCombat = [];

    /** @var array<int, int> Decayed creatures that attacked, to sacrifice at end of combat, by id, with the incarnation that was marked. */
    public array $sacrificeAtEndOfCombat = [];

    /** @var array<int, int> Tokens to exile at end of combat, by id, with the incarnation that was marked. */
    public array $exileAtEndOfCombat = [];

    /** @var array<string, true> Turn-based choices already made this step: `attack`, `block`. */
    public array $declared = [];

    /** @var array<int, bool> Seat => whether priority is passed for them when they have nothing to do. */
    public array $autoPass = [];

    public ?int $winner = null;

    /** @var string[] What happened, newest last; only the latest {@see MAX_LOG} lines. */
    public array $log = [];

    /**
     * The whole game, kept for review once it is over: every line of the
     * log with the turn and step it happened in, and at the end of each
     * turn the position (life, card counts and the battlefield). Moves a
     * player made, and their outcomes, also have `m`, a short notation that
     * {@see GameRecord} lays out turn by turn like a chess score sheet.
     * Nothing hidden is recorded: no card drawn or put on the bottom is named.
     *
     * @var list<array{t: int, s: string, p?: int, m?: string, x?: string, pos?: list<array{life: int, hand: int, library: int, graveyard: int, board: string[]}>}>
     */
    public array $record = [];

    private int $nextId = 1;
    private int $nextStackId = 1;
    private int $shuffles = 0;

    /** Set by `End the turn.`; acted on once the spell finishes resolving, see {@see endTheTurn()}. */
    private bool $endingTurn = false;


    /** The spell whose casting is triggering abilities, for `copy that spell`; see {@see castTriggers()}. */
    private ?int $castSpell = null;

    /** What the event being announced is about, for `that many`: life gained or lost, cards discarded, … */
    private int $eventAmount = 0;

    /** @var int[] What an event is about that happens once for all of them; see crowded(). */
    private array $crowd = [];

    /** What was just sacrificed as an additional cost, as it was then. */
    private ?string $sacrificedOne = null;

    /** Inside a `create N tokens` effect: `Whenever you create one or more tokens, …` waits for the whole batch. */
    private bool $creatingTokens = false;

    /** @var int[]|null The permanents with a static bonus, while one look at the whole battlefield asks for them again and again. */
    private ?array $bonusSources = null;

    /** @var array<string, array[]>|null What anthems() answered, by what is being asked and the permanent, while nothing changes. */
    private ?array $bonuses = null;

    /** @var array<int, true> Recursion guard for Layer 6 `withKeyword` anthem checks. */
    private array $checkingWithKeyword = [];

    /** Re-entrancy guard while consulting {@see GameLayerBridge::evaluate()}. */
    private bool $evaluatingLayers = false;

    /** Synchronous death notification scope; never crosses a saved decision. */
    private ?DeathObserverBatch $deathObserverBatch = null;

    /** The cards the last mill put into a graveyard, for `You may put a land card from among them into your hand.` */
    private array $lastMilled = [];

    /** The cards the last player to draw drew, for `You may cast one of them without paying its mana cost.` */
    private array $lastDrawn = [];

    /**
     * @param string $id
     * @param string $seed Shuffles and the coin flip come from it.
     */
    public function __construct(public readonly string $id, public readonly string $seed)
    {
    }

    /**
     * Sets up a game: decks shuffled, a coin flip for who plays first, and
     * opening hands drawn for the mulligan.
     *
     * @param string $id
     * @param array<int, array{id: string, name: string, cards: array[], commander?: array|null, side?: array[], deckMin?: int}> $players Two players, each with their deck as a list of card data, their side deck, how small a deck may be, and in Commander their commander's.
     * @param string $seed
     * @param int    $life  Each player's starting life.
     *
     * @return self
     */
    public static function start(string $id, array $players, string $seed, int $life = GamePlayer::STARTING_LIFE): self
    {
        if (count($players) !== 2) {
            throw new GameException('A game needs two players.');
        }

        return self::startMultiplayer($id, $players, $seed, $life);
    }

    /**
     * Starts a 2-to-N player game (e.g. 4-player Commander pod) with N-seat
     * clockwise turn order and APNAP priority rotation.
     *
     * @param string                                                                                                      $id
     * @param array<int, array{id: string, name: string, cards: array[], commander?: array|null, side?: array[], deckMin?: int}> $players
     * @param string                                                                                                      $seed
     * @param int                                                                                                         $life
     *
     * @return self
     */
    public static function startMultiplayer(string $id, array $players, string $seed, int $life = GamePlayer::STARTING_LIFE): self
    {
        if (count($players) < 2) {
            throw new GameException('A game needs at least two players.');
        }

        $game = new self($id, $seed);
        $game->startingLife = $life;
        foreach (array_values($players) as $seat => $player) {
            $game->players[$seat] = new GamePlayer($seat, (string) $player['id'], (string) $player['name']);
            $game->players[$seat]->life = $life;
            $game->autoPass[$seat] = true;
            foreach ($player['cards'] as $card) {
                $object = new GameObject($game->nextId++, $seat, $card, GameObject::LIBRARY);
                $game->objects[$object->id] = $object;
                $game->players[$seat]->library[] = $object->id;
            }
            if (! empty($player['commander'])) {
                $object = new GameObject($game->nextId++, $seat, (array) $player['commander'], GameObject::COMMAND);
                $game->objects[$object->id] = $object;
                $game->command[] = $object->id;
                $game->commanders[$object->id] = 0;
            }
            foreach ($player['side'] ?? [] as $card) {
                $object = new GameObject($game->nextId++, $seat, $card, GameObject::OUTSIDE);
                $game->objects[$object->id] = $object;
                $game->players[$seat]->outside[] = $object->id;
            }
            $game->findCompanions($seat, (int) ($player['deckMin'] ?? self::DECK_MIN));
            $game->shuffle($seat);
        }

        $game->startingPlayer = $game->random()->getInt(0, count($game->players) - 1);
        $game->active = $game->startingPlayer;
        $game->log("{$game->players[$game->startingPlayer]->name} won the coin flip and plays first.", $game->startingPlayer);
        foreach ($game->players as $seat => $player) {
            $game->draw($seat, self::OPENING_HAND);
        }

        return $game;
    }

    /**
     * Puts a new card straight into a zone, for setting up puzzles and
     * tests. A permanent enters untapped and without summoning sickness,
     * and its "enters" abilities do not trigger.
     *
     * @param int    $owner
     * @param array  $card  Card data.
     * @param string $zone  A {@see GameObject} zone other than the stack.
     *
     * @return GameObject
     */
    public function addCard(int $owner, array $card, string $zone): GameObject
    {
        $object = new GameObject($this->nextId++, $owner, $card, GameObject::EXILE);
        $this->objects[$object->id] = $object;
        $this->exile[] = $object->id;
        if ($zone === GameObject::BATTLEFIELD) {
            $this->putOntoBattlefield($object, $owner, false);
            $object->sick = false;
            $object->tapped = false;
        } else {
            $this->moveTo($object, $zone);
        }

        return $object;
    }

    // ----------------------------------------------------------------------
    // What the game is waiting for
    // ----------------------------------------------------------------------

    /**
     * The choice a player has to make now, if any: `mulligan`, `bottom`,
     * `trigger` (targets for a triggered ability), `scry` or `surveil`,
     * `attack`, `block`, `discard` or `priority`.
     *
     * @param int $seat
     *
     * @return string|null
     */
    public function decision(int $seat): ?string
    {
        $player = $this->players[$seat];
        if ($this->stage === self::OVER) {
            return null;
        }
        if ($this->stage === self::MULLIGAN) {
            return ! $player->kept ? 'mulligan' : ($player->toBottom > 0 ? 'bottom' : null);
        }
        if ($this->pendingChoice !== null) {
            return $seat === $this->pendingChoice['seat'] ? $this->pendingChoice['type'] : null;
        }
        if (($trigger = $this->triggerAwaitingTargets()) !== null) {
            return $seat === $this->choosesTargets($trigger) ? 'trigger' : null;
        }
        if ($this->step === Step::DeclareAttackers && ! isset($this->declared['attack'])) {
            return $seat === $this->active ? 'attack' : null;
        }
        if ($this->step === Step::DeclareBlockers && ! isset($this->declared['block'])) {
            return $seat === $this->defender() ? 'block' : null;
        }
        if ($this->step === Step::Cleanup) {
            if ($this->priority !== null) {
                return $this->priority === $seat ? 'priority' : null;
            }

            return $seat === $this->active && $this->discardCount() > 0 ? 'discard' : null;
        }

        return $this->priority === $seat ? 'priority' : null;
    }

    /**
     * The seats that have a choice to make.
     *
     * @return int[]
     */
    public function waitingOn(): array
    {
        return array_values(array_filter(array_keys($this->players), fn (int $seat) => $this->decision($seat) !== null));
    }

    /**
     * Current N-player seat & APNAP topology for this game.
     */
    public function seatOrder(): SeatOrder
    {
        return SeatOrder::fromGame($this);
    }

    public function defender(): int
    {
        return $this->opponent($this->active);
    }

    public function opponent(int $seat): int
    {
        if (count($this->players) <= 2) {
            return $seat === 0 ? 1 : 0;
        }

        return $this->seatOrder()->nextActiveSeat($seat) ?? (($seat + 1) % count($this->players));
    }

    /**
     * The seat of a Discord user in this game.
     *
     * @param string $playerId
     *
     * @return int|null
     */
    public function seatOf(string $playerId): ?int
    {
        foreach ($this->players as $seat => $player) {
            if ($player->id === $playerId) {
                return $seat;
            }
        }

        return null;
    }

    public function object(int $id): GameObject
    {
        return $this->objects[$id] ?? throw new GameException('There is no such card in this game.');
    }

    // ----------------------------------------------------------------------
    // Opening hands
    // ----------------------------------------------------------------------

    /**
     * Keeps the opening hand. After N mulligans, N cards then go on the
     * bottom of the library (London mulligan, rule 103.5).
     *
     * @param int $seat
     *
     * @return void
     */
    public function keep(int $seat): void
    {
        $this->expect($seat, 'mulligan');
        $player = $this->players[$seat];
        $player->kept = true;
        $player->toBottom = min($player->mulligans, count($player->hand));
        $this->log("{$player->name} keeps ".($player->mulligans === 0 ? 'their opening hand.' : "after {$player->mulligans} mulligan".($player->mulligans === 1 ? '' : 's').'.'), $seat, 'keep');
        $this->beginIfReady();
    }

    /**
     * Shuffles the hand back and draws a new one.
     *
     * @param int $seat
     *
     * @return void
     */
    public function mulligan(int $seat): void
    {
        $this->expect($seat, 'mulligan');
        $player = $this->players[$seat];
        if ($player->mulligans >= self::OPENING_HAND) {
            throw new GameException('You have no cards left to mulligan.');
        }
        foreach ($player->hand as $id) {
            $this->objects[$id]->moveTo(GameObject::LIBRARY);
            $player->library[] = $id;
        }
        $player->hand = [];
        $player->mulligans++;
        $this->shuffle($seat);
        $this->draw($seat, self::OPENING_HAND);
        $this->log("{$player->name} takes a mulligan.", $seat, 'mull');
    }

    /**
     * Puts cards from the kept hand on the bottom of the library, in the
     * order given (the last ends up at the very bottom).
     *
     * @param int   $seat
     * @param int[] $ids
     *
     * @return void
     */
    public function bottom(int $seat, array $ids): void
    {
        $this->expect($seat, 'bottom');
        $player = $this->players[$seat];
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) !== $player->toBottom) {
            throw new GameException("Choose exactly {$player->toBottom} card".($player->toBottom === 1 ? '' : 's').' to put on the bottom.');
        }
        foreach ($ids as $id) {
            if (! in_array($id, $player->hand, true)) {
                throw new GameException('You can only put cards from your hand on the bottom.');
            }
        }
        foreach ($ids as $id) {
            $this->removeFromZone($this->objects[$id]);
            $this->objects[$id]->moveTo(GameObject::LIBRARY);
            array_unshift($player->library, $id);
        }
        $player->toBottom = 0;
        $this->log("{$player->name} puts ".count($ids).' card'.(count($ids) === 1 ? '' : 's').' on the bottom of their library.', $seat, 'bottom '.count($ids));
        $this->beginIfReady();
    }

    private function beginIfReady(): void
    {
        foreach ($this->players as $player) {
            if (! $player->kept || $player->toBottom > 0) {
                return;
            }
        }

        $this->stage = self::PLAYING;
        // Leylines (`If this card is in your opening hand, you may begin the game with it on the battlefield.`).
        foreach ($this->players as $seat => $player) {
            foreach ($player->hand as $id) {
                if (in_array('leyline', $this->objects[$id]->definition()->keywords, true)) {
                    $this->putOntoBattlefield($this->objects[$id], $seat, false);
                    $this->log("{$player->name} begins the game with {$this->objects[$id]->name()} on the battlefield.");
                }
            }
        }
        $this->players[$this->active]->turns = 1;
        $this->log("Turn 1: {$this->players[$this->active]->name}.", $this->active);
        $this->enterStep(Step::Untap);
        $this->settle();
    }

    // ----------------------------------------------------------------------
    // Priority and the stack
    // ----------------------------------------------------------------------

    /**
     * Passes priority. When every player passes in succession, the top of
     * the stack resolves or, with an empty stack, the step ends (rule 117.4).
     *
     * @param int $seat
     *
     * @return void
     */
    public function pass(int $seat): void
    {
        $this->expect($seat, 'priority');
        if (($card = $this->hasToCast($seat)) !== null) {
            throw new GameException("You have to cast {$this->objects[$card]->name()} now.");
        }
        $this->passPriority();
        $this->settle();
    }

    /**
     * `End the turn.` (rule 724): spells and abilities on the stack are
     * exiled, combat ends, and the turn goes straight to its cleanup step.
     *
     * @return void
     */
    private function endTheTurn(): void
    {
        $this->endingTurn = false;
        foreach (array_reverse($this->stack) as $item) {
            if (! self::isAbility($item) && ($this->objects[$item['object']] ?? null)?->zone === GameObject::STACK) {
                $this->moveTo($this->objects[$item['object']], GameObject::EXILE);
            }
        }
        [$this->stack, $this->pendingTriggers, $this->retargets, $this->attackers, $this->blockers] = [[], [], [], [], []];
        $this->triggerOrdering = null;
        $this->log('The turn ends.');
        $this->enterStep(Step::Cleanup);
    }

    private function passPriority(): void
    {
        $this->passes++;
        $activeCount = count($this->seatOrder()->activeSeats());
        if ($this->passes < max(1, $activeCount)) {
            $this->priority = $this->seatOrder()->nextActiveSeat((int) $this->priority) ?? $this->opponent((int) $this->priority);

            return;
        }

        $this->passes = 0;
        if ($this->stack !== []) {
            $this->resolveTop();
            if ($this->endingTurn) {
                $this->endTheTurn();

                return;
            }
            $this->priority = $this->active;
        } else {
            $this->advance();
        }
    }

    /**
     * Turns automatic passing on or off for a player ("full control" when off).
     *
     * @param int  $seat
     * @param bool $on
     *
     * @return void
     */
    public function setAutoPass(int $seat, bool $on): void
    {
        $this->autoPass[$seat] = $on;
    }

    /**
     * Checks state-based actions, puts triggered abilities on the stack and
     * passes for players who have nothing to do, until someone has a real
     * choice or the game is over.
     *
     * @return void
     */
    private function settle(): void
    {
        if ($this->step === Step::Untap && $this->turn > 0 && $this->stage === self::PLAYING && $this->pendingChoice === null) {
            // What untaps was chosen; see untapsAll().
            $this->enterStep(Step::Upkeep);
        }
        for ($guard = 0; $guard < 1000 && $this->stage === self::PLAYING && $this->pendingChoice === null; $guard++) {
            $this->checkStateBasedActions();
            if ($this->stage !== self::PLAYING || $this->priority === null || $this->pendingChoice !== null) {
                return;
            }
            $this->checkStateTriggers();
            if ($this->flushTriggers() || $this->askToDivide() || ! ($this->shouldAutoPass($this->priority) || $this->goesOnPassing($this->priority))) {
                return;
            }
            $this->passPriority();
        }
    }

    private function shouldAutoPass(int $seat): bool
    {
        if (! ($this->autoPass[$seat] ?? true)) {
            return false;
        }
        // Like MTG Arena, always stop in your own first main phase.
        if ($seat === $this->active && $this->step === Step::PrecombatMain && $this->stack === []) {
            return false;
        }
        if ($this->playableCards($seat) !== []) {
            return false;
        }

        // Abilities you could activate stop play only when there is something
        // to respond to or it is your own main phase; otherwise a creature
        // with a {T} ability would stop every step of every turn.
        return ! (($this->stack !== [] || ($seat === $this->active && $this->step->isMain())) && $this->activatableAbilities($seat) !== []);
    }

    // ----------------------------------------------------------------------
    // Turn structure
    // ----------------------------------------------------------------------

    private function advance(): void
    {
        $this->emptyPools();

        if ($this->step === Step::Cleanup) {
            if ($this->cleanupTriggered) {
                $this->cleanupTriggered = false;
                $this->priority = null;
                if ($this->discardCount() > 0) {
                    return;
                }
                $this->cleanup();

                return;
            }
            $this->nextTurn();

            return;
        }
        if ($this->step === Step::EndCombat) {
            // The Ring, third level: `Whenever your Ring-bearer becomes blocked by a creature, that creature's controller sacrifices it at end of combat.`
            foreach ($this->blockers as $blocker => $attacker) {
                if ($this->ringLevel($this->objects[$attacker]) >= 3 && $this->objects[$blocker]->zone === GameObject::BATTLEFIELD) {
                    $this->log("The Ring: {$this->objects[$blocker]->name()} is sacrificed.");
                    $this->sacrifice($this->objects[$blocker]);
                }
            }
            // `… destroy that creature at end of combat.`
            foreach ($this->destroyAtEndOfCombat as $id => $incarnation) {
                if (($object = $this->objects[$id] ?? null) !== null && $object->incarnation === $incarnation) {
                    $this->destroy($object);
                }
            }
            $this->destroyAtEndOfCombat = [];
            // Decayed (rule 702.147a): `When this creature attacks, sacrifice it at end of combat.`
            foreach ($this->sacrificeAtEndOfCombat as $id => $incarnation) {
                if (($object = $this->objects[$id] ?? null) !== null && $object->incarnation === $incarnation && $object->zone === GameObject::BATTLEFIELD) {
                    $this->log(in_array('decayed', $object->definition()->keywords, true) ? "{$object->name()} decays." : "{$object->name()} is sacrificed at end of combat.");
                    $this->sacrifice($object);
                }
            }
            $this->sacrificeAtEndOfCombat = [];
            // `Exile that token at end of combat.`
            foreach ($this->exileAtEndOfCombat as $id => $incarnation) {
                if (($object = $this->objects[$id] ?? null) !== null && $object->incarnation === $incarnation && $object->zone === GameObject::BATTLEFIELD) {
                    $this->log("{$object->name()} is exiled at end of combat.");
                    $this->moveTo($object, GameObject::EXILE);
                }
            }
            $this->exileAtEndOfCombat = [];
            $this->endEffects('combat');
            $this->endBarriers('combat');
            $this->attackers = $this->blockers = $this->extraBlocks = $this->blocked = $this->struckFirst = [];
        }
        $this->enterStep($this->stepAfter());
    }

    private function nextTurn(): void
    {
        $this->recordPosition();
        $this->turn++;
        [$this->happenedBefore, $this->happened] = [$this->happened, []];
        $this->stopWaiting('turn');
        $this->beginTurn();
        $this->stopWaiting('next turn');
        foreach ($this->players as $player) {
            $player->landsPlayed = 0;
        }
        $this->endEffects('next turn');
        $this->endBarriers('next turn');
        $this->endBans('next turn');
        $this->step = Step::Untap;
        $this->log("Turn {$this->turn}: {$this->players[$this->active]->name}.", $this->active);
        $this->emit(GameEvent::TURN_CHANGED, ['turn' => $this->turn, 'activeSeat' => $this->active]);
        $this->enterStep(Step::Untap);
    }

    /**
     * Starts a step and does its turn-based actions (rules 502 to 514).
     *
     * @param Step $step
     *
     * @return void
     */
    private function enterStep(Step $step): void
    {
        if ($this->step === Step::Untap && $step === Step::Upkeep) {
            $this->tellTapped();
        }
        $this->step = $step;
        $this->passes = 0;
        $this->priority = null;
        $this->declared = [];
        $this->emit(GameEvent::STEP_CHANGED, ['turn' => $this->turn, 'activeSeat' => $this->active, 'step' => $step->value]);

        switch ($step) {
            case Step::Untap:
                if ($this->skips('untap step', $this->active)) {
                    $this->enterStep(Step::Upkeep);

                    return;
                }
                $this->phases();
                $this->updateControl();
                foreach ($this->players as $player) {
                    $player->lifeMark = $player->life;
                }
                // Goad lasts until the goading player's next turn.
                foreach ($this->phasedToo() as $id) {
                    if ($this->objects[$id]->goadedBy === $this->active) {
                        $this->objects[$id]->goadedBy = null;
                    }
                }
                $this->untapsAll();
                if ($this->pendingChoice === null) {
                    $this->enterStep(Step::Upkeep);
                }

                return;

            case Step::Upkeep:
            case Step::End:
                if ($step === Step::Upkeep && $this->skips('upkeep step', $this->active)) {
                    $this->enterStep($this->stepAfter());

                    return;
                }
                $this->upkeeps += (int) ($step === Step::Upkeep);
                $this->updateControl();
                // What is revealed from an opening hand, which the hands still are.
                foreach ($step === Step::Upkeep && $this->upkeeps === 1 && $this->turn === 1 ? $this->turnOrderSeats() : [] as $seat) {
                    foreach ($this->players[$seat]->hand as $id) {
                        $before = count($this->pendingTriggers);
                        $this->trigger($this->objects[$id], 'opening', $seat);
                        for ($i = $before; $i < count($this->pendingTriggers); $i++) {
                            // Which card it is stays unknown until it is revealed.
                            $this->pendingTriggers[$i] = ['label' => 'A card in an opening hand', 'text' => 'That card may be revealed.'] + $this->pendingTriggers[$i];
                        }
                    }
                }
                // Suspend: a time counter off each of the active player's suspended cards; with the last, it can be cast free this upkeep.
                foreach ($step === Step::Upkeep ? $this->exile : [] as $id) {
                    $object = $this->objects[$id];
                    if ($object->exiledBy === 'suspend' && $object->owner === $this->active) {
                        $this->takeOff($object, 'time', 1);
                        $this->countsDown($object);
                        if ($object->counter('time') === 0) {
                            $object->exiledBy = 'suspended';
                            $object->exiledOn = $this->turn;
                            $this->log("The last time counter is removed from {$object->name()}; it can be cast without paying its mana cost.");
                        }
                    }
                }
                if ($step === Step::End) {
                    foreach ($this->permanents() as $object) {
                        if ($object->unearthed) {
                            $this->moveTo($object, GameObject::EXILE);
                            $this->log("{$object->name()} is exiled (unearth).");
                        }
                        // Dash returns it to its owner's hand, warp exiles it to be cast later, and Mobilize's tokens are sacrificed.
                        $alt = $object->alt;
                        match ($alt) {
                            'dash' => $this->moveTo($object, GameObject::HAND),
                            'blitz' => $this->sacrifice($object),
                            'warp' => $this->moveTo($object, GameObject::EXILE),
                            'temporary' => $this->sacrifice($object),
                            'end_exile' => $this->queueEndStepExile($object),
                            default => null,
                        };
                        // Impending: a time counter off at the beginning of its controller's end step.
                        if ($alt === 'impending' && $object->controller === $this->active && $object->counter('time') > 0) {
                            $this->takeOff($object, 'time', 1);
                            $this->log("A time counter is removed from {$object->name()}".($object->counter('time') === 0 ? '; it is a creature again.' : '.'));
                        }
                        if ($alt === 'warp' && $object->zone === GameObject::EXILE) {
                            $object->exiledBy = 'warp';
                            $object->exiledOn = $this->turn;
                            $this->log("{$object->name()} is exiled (warp); it can be cast from exile on a later turn.");
                        }
                    }
                }
                if ($step === Step::Upkeep) {
                    $this->dayNightCheck();
                    $this->payPacts();
                    $this->triggerDelayedDraws();
                }
                $this->nowIs($step === Step::Upkeep ? 'upkeep' : 'end step');
                foreach ($this->watchers($this->active) as $object) {
                    $this->trigger($object, $step === Step::Upkeep ? 'upkeep' : 'end_step', $object->controller);
                }
                // `At the beginning of each opponent's upkeep, …`
                foreach ($step === Step::Upkeep ? $this->watchers() : [] as $object) {
                    if ($object->controller !== $this->active) {
                        $this->trigger($object, 'opponent_upkeep', $object->controller, null, $this->active);
                    }
                }
                // "At the beginning of each upkeep, …": every turn's.
                foreach ($step === Step::Upkeep ? $this->watchers() : [] as $object) {
                    $this->trigger($object, 'each_upkeep', $object->controller, null, $this->active);
                }
                // "At the beginning of the end step, …": every turn's.
                foreach ($step === Step::End ? $this->watchers() : [] as $object) {
                    $this->trigger($object, 'each_end_step', $object->controller, null, $this->active);
                }
                // `At the beginning of each opponent's end step, …`
                foreach ($step === Step::End ? $this->watchers() : [] as $object) {
                    if ($object->controller !== $this->active) {
                        $this->trigger($object, 'opponent_end_step', $object->controller, null, $this->active);
                    }
                }
                $this->begins($step === Step::Upkeep ? 'upkeep' : 'end step');
                $this->hostStep($step === Step::Upkeep ? 'attached_upkeep' : 'attached_end');
                // Curses: "At the beginning of enchanted player's upkeep, …"
                foreach ($step === Step::Upkeep ? $this->permanents() : [] as $object) {
                    if ($object->enchantedPlayer === $this->active) {
                        $this->trigger($object, 'enchanted_upkeep', $object->controller);
                        if ($this->upkeeps === 1) {
                            $this->trigger($object, 'enchanted_first_upkeep', $object->controller);
                        }
                    }
                }
                break;

            case Step::Draw:
                if ($this->skips('draw step', $this->active)) {
                    $this->enterStep($this->stepAfter());

                    return;
                }
                // The player who plays first skips their first draw (rule 103.8a).
                // Necrodominance: `Skip your draw step.`
                if (! ($this->turn === 1 && $this->active === $this->startingPlayer) && array_filter($this->permanents($this->active), fn (GameObject $o) => $this->hasKeyword($o, 'skip your draw step')) === []) {
                    $this->draw($this->active, 1);
                }
                // "At the beginning of your draw step, …": after the draw (rule 504.1).
                foreach ($this->watchers($this->active) as $object) {
                    $this->trigger($object, 'draw_step', $object->controller);
                }
                foreach ($this->watchers() as $object) {
                    $this->trigger($object, 'each_draw_step', $object->controller, null, $this->active);
                }
                $this->begins('draw step');
                $this->hostStep('attached_draw');
                break;

            case Step::PrecombatMain:
                if ($this->skips('main phase', $this->active)) {
                    $this->enterStep($this->stepAfter());

                    return;
                }
                $this->mains++;
                // After your draw step, each of your Sagas gets a lore counter (rule 714.3b).
                foreach ($this->permanents($this->active) as $object) {
                    if ($this->keywordAmount($object, 'saga') > 0) {
                        $this->addLore($object);
                    }
                }
                // "At the beginning of your first main phase, …"
                foreach ($this->watchers($this->active) as $object) {
                    $this->trigger($object, 'first_main', $object->controller);
                }
                $this->begins('main phase', 'first main phase');
                // Paradigm: a free copy of each paradigm card its owner has resolved, from exile.
                foreach ($this->exile as $id) {
                    $object = $this->objects[$id];
                    if ($object->exiledBy === 'paradigm' && $object->owner === $this->active && ($effects = $object->printed()->spellEffects()) !== []) {
                        $this->pendingTriggers[] = ['source' => $id, 'incarnation' => $object->incarnation, 'controller' => $this->active, 'effects' => $effects,
                            'kinds' => self::targetKindsOf($effects), 'label' => "A copy of {$object->name()}", 'text' => "A copy of {$object->name()} (paradigm)"];
                    }
                }
                break;

            case Step::BeginCombat:
                if ($this->skips('combat phase', $this->active)) {
                    $this->step = Step::EndCombat;
                    $this->enterStep($this->stepAfter());

                    return;
                }
                $this->steersNow('combat');
                $this->combats++;
                $this->happened[] = ['combat', $this->active, $this->combats, ''];
                $this->nowIs('combat');
                // "At the beginning of combat on your turn, …"
                foreach ($this->watchers($this->active) as $object) {
                    $this->trigger($object, 'begin_combat', $object->controller);
                }
                // "At the beginning of combat on each opponent's turn, …"
                foreach ($this->watchers($this->opponent($this->active)) as $object) {
                    $this->trigger($object, 'opponent_combat', $object->controller, null, $this->active);
                }
                // "At the beginning of each combat, …": every turn's.
                foreach ($this->watchers() as $object) {
                    $this->trigger($object, 'each_combat', $object->controller);
                }
                $this->begins('combat');
                break;

            case Step::PostcombatMain:
                if ($this->skips('main phase', $this->active)) {
                    $this->enterStep($this->stepAfter());

                    return;
                }
                $this->mains++;
                // "At the beginning of your second main phase, …", "At the beginning of each of your postcombat main phases, …"
                foreach ($this->watchers($this->active) as $object) {
                    if ($this->mains === 2) {
                        $this->trigger($object, 'second_main', $object->controller);
                    }
                    $this->trigger($object, 'postcombat_main', $object->controller);
                }
                $this->begins('main phase', 'postcombat main phase', ...($this->mains === 2 ? ['second main phase'] : []));
                foreach ($this->permanents() as $object) {
                    if ($object->enchantedPlayer === $this->active) {
                        $this->trigger($object, 'enchanted_postcombat', $object->controller);
                    }
                }
                break;

            case Step::DeclareAttackers:
                if ($this->attackCandidates() === []) {
                    $this->declared['attack'] = true;
                    if ($this->attackersDeclared()) {
                        break;
                    }
                    $this->enterStep(Step::EndCombat);

                    return;
                }

                return; // Waits for the attack.

            case Step::DeclareBlockers:
                if ($this->blockCandidates() === []) {
                    $this->declared['block'] = true;
                    $this->tellUnblocked();
                    break;
                }

                return; // Waits for blocks.

            case Step::FirstStrikeDamage:
                if (! $this->anyFirstStrike()) {
                    $this->enterStep(Step::CombatDamage);

                    return;
                }
                if (! $this->dealsCombatDamage(true)) {
                    return; // Waits for what a blocked creature strikes.
                }
                break;

            case Step::CombatDamage:
                if (! $this->dealsCombatDamage(false)) {
                    return;
                }
                break;

            case Step::EndCombat:
                $this->nowIs('end of combat');
                $this->begins('end of combat');
                break;

            case Step::Cleanup:
                if ($this->discardCount() > 0) {
                    return; // Waits for the discard.
                }
                $this->cleanup();

                return;

            default:
                break;
        }

        $this->priority = $this->active;
        $this->sealDamageChoice();
    }

    /**
     * Rule 514.2: damage wears off and "until end of turn" effects end.
     * Then the next turn begins.
     *
     * @return void
     */
    private function cleanup(): void
    {
        $this->damageEffects = [];
        $this->prevent = [];
        $this->preventGain = [];
        $this->cleanupPhasedOut();
        foreach ($this->phasedToo() as $id) {
            $object = $this->objects[$id];
            $object->damage = $this->isAmong('damage stays', $object) ? $object->damage : 0;
            $object->deathtouched = false;
            $object->damagedBy = [];
            if ($object->copiesUntil() === true) {
                $object->endCopy();
            }
            $object->shields = 0;
        }
        $this->endEffects('turn');
        $this->endBarriers('turn');
        $this->endBans('turn');
        $this->endControlThisTurn();

        // CR 514.3a: Check SBAs and triggers in cleanup; if anything happens,
        // active player gets priority and another cleanup step follows.
        $this->checkStateBasedActions();
        if ($this->stage !== self::PLAYING) {
            return;
        }
        $this->checkStateTriggers();
        if ($this->pendingChoice !== null || $this->pendingTriggers !== [] || $this->stack !== []) {
            $this->cleanupTriggered = true;
            $this->passes = 0;
            $this->priority = $this->active;

            return;
        }

        $this->advance();
    }

    /**
     * How many cards the player discarding now must discard: for a spell or
     * ability, or down to the maximum hand size in the cleanup step.
     *
     * @return int
     */
    public function discardCount(): int
    {
        if (($this->pendingChoice['type'] ?? null) === 'discard') {
            return $this->pendingChoice['count'];
        }

        $most = $this->maximumHandSize($this->active);

        return $most === null ? 0 : max(0, count($this->players[$this->active]->hand) - $most);
    }

    /**
     * Discards the chosen cards: for a resolving spell or ability, which then
     * goes on resolving, or down to the maximum hand size in the cleanup
     * step (rule 514.1).
     *
     * @param int   $seat
     * @param int[] $ids
     *
     * @return void
     */
    public function discard(int $seat, array $ids): void
    {
        $this->expect($seat, 'discard');
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $count = $this->discardCount();
        if ($ids === [] && ($this->pendingChoice['may'] ?? false) || ($this->pendingChoice['upTo'] ?? false) && count($ids) < $count) {
            $count = count($ids);
        }
        if (count($ids) !== $count) {
            throw new GameException("Choose exactly {$count} card".($count === 1 ? '' : 's').' to discard.');
        }
        $from = $this->pendingChoice['from'] ?? $seat;
        $allowed = $this->pendingChoice['cards'] ?? $this->players[$from]->hand;
        foreach ($ids as $id) {
            if (! in_array($id, $allowed, true)) {
                throw new GameException($from === $seat ? 'You can only discard cards from your hand.' : 'Choose one of the cards you may choose.');
            }
        }
        if ($this->pendingChoice['exile'] ?? false) {
            $this->exileFromHand($from, $ids);
        } else {
            if (isset($this->pendingChoice['connive'])) {
                [$id, $incarnation] = $this->pendingChoice['connive'];
                $this->connived($this->objects[$id]->incarnation === $incarnation ? $this->objects[$id] : null, $ids);
            }
            $this->discardCards($from, $ids);
            // `If you do, draw a card.`
            if ($ids !== [] && ($this->pendingChoice['draw'] ?? 0) > 0) {
                $this->applying = true;
                $this->draw($seat, $this->pendingChoice['draw']);
                $this->applying = false;
            }
        }
        $choice = $this->pendingChoice;
        if ($choice === null) {
            $this->cleanup();
        } elseif ($choice['next'] !== []) {
            // The next opponent chooses what they discard.
            $this->pendingChoice['seat'] = array_shift($this->pendingChoice['next']);
        } else {
            $this->pendingChoice = null;
            // `you may discard a card. When you do, …`: what discarding pays for comes first.
            $steps = $ids !== [] ? [...$choice['then'] ?? [], ...$choice['resume']['steps']] : $choice['resume']['steps'];
            $this->runSteps($choice['resume']['item'], $steps, $choice['resume']['self']);
        }
        $this->settle();
    }

    /**
     * Puts cards from a player's hand into their graveyard.
     *
     * @param int   $seat
     * @param int[] $ids
     *
     * @return void
     */
    private function exileFromHand(int $seat, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        foreach ($ids as $id) {
            $this->moveTo($this->objects[$id], GameObject::EXILE);
        }
        $this->log("{$this->players[$seat]->name}'s ".implode(', ', array_map(fn ($id) => $this->objects[$id]->name(), $ids)).' is exiled.');
    }

    /**
     * Connive's last step: a +1/+1 counter on the creature if a nonland card is being discarded.
     *
     * @param GameObject|null $creature
     * @param int[]           $ids      The cards about to be discarded.
     *
     * @return void
     */
    private function connived(?GameObject $creature, array $ids): void
    {
        $n = count(array_filter($ids, fn (int $id) => ! $this->objects[$id]->definition()->isLand()));
        if ($creature !== null && $creature->zone === GameObject::BATTLEFIELD && $n > 0) {
            $this->putCounters($creature, '+1/+1', $n);
            $this->log("{$creature->name()} gets ".($n === 1 ? 'a +1/+1 counter' : "{$n} +1/+1 counters").'.');
        }
    }

    private function discardCards(int $seat, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $discarded = implode(', ', array_map(fn ($id) => $this->objects[$id]->name(), $ids));
        $this->log("{$this->players[$seat]->name} discards {$discarded}.", $seat, "discard {$discarded}");
        // `Whenever you discard a card, …`
        foreach ($ids as $id) {
            foreach ($this->watchers($seat) as $permanent) {
                $this->trigger($permanent, 'you_discard', $seat);
            }
            $this->discardedBy($seat, $id);
        }
        // `Whenever you discard one or more cards, …`: once for them all.
        $this->eventAmount = count($ids);
        foreach ($this->watchers($seat) as $permanent) {
            $this->trigger($permanent, 'you_discard_batch', $seat);
        }
        $this->tell('did:discarded', $seat, null, ['amount' => count($ids)]);
        foreach ($ids as $id) {
            $object = $this->objects[$id];
            $incarnation = $object->incarnation;
            if (isset($object->printed()->altCosts['madness'])) {
                // Madness: exiled instead, castable while its trigger waits.
                $this->moveTo($object, GameObject::EXILE);
                $object->exiledBy = 'madness';
                $object->exiledOn = $this->turn;
                $this->trigger($object, 'madness', $object->owner);
                $this->log("{$object->name()} is exiled (madness).");
            } else {
                $enters = $this->doer !== $seat && $this->applying ? (string) current(preg_grep('/^enters when discarded \d+$/', $object->printed()->keywords)) : '';
                if ($enters !== '') {
                    // `If a spell or ability an opponent controls causes you to discard CARDNAME, put it onto the battlefield instead …`
                    $this->log("{$object->name()} is put onto the battlefield instead of into the graveyard.");
                    $this->putOntoBattlefield($object, $seat, entryState: ['counters' => array_filter(['+1/+1' => (int) substr($enters, 22)])]);
                } else {
                    $this->moveTo($object, GameObject::GRAVEYARD);
                    // For mayhem: discarded this turn.
                    [$object->exiledBy, $object->exiledOn] = ['discarded', $this->turn];
                }
            }
            $this->ownTrigger($object, 'one:discarded', $seat, $incarnation, ['whose' => $this->doer]);
        }
    }

    // ----------------------------------------------------------------------
    // Playing lands and casting spells
    // ----------------------------------------------------------------------

    /**
     * The cards a player could play right now: from their hand and command
     * zone, and from their graveyard with flashback.
     *
     * @param int $seat
     *
     * @return int[]
     */
    public function playableCards(int $seat): array
    {
        return array_values(array_unique(array_column($this->plays($seat), 'id')));
    }

    /**
     * Every way a player could play a card right now, as the card and how:
     * `''` (play the land or cast the spell), `m0+2` (choosing those modes),
     * `kick` (paying its kicker), `fb` (with flashback, from the graveyard),
     * `rb` (free from exile, with rebound), `morph` (face down), `cycle` or
     * `unearth`; combined with commas, e.g. `fb,m1`.
     *
     * @param int $seat
     *
     * @return array<int, array{id: int, how: string}>
     */
    public function plays(int $seat): array
    {
        if ($this->stage !== self::PLAYING || $this->priority !== $seat || $this->pendingChoice !== null) {
            return [];
        }

        $this->endowCards();

        return $this->asItIs(fn (): array => $this->findPlays($seat));
    }

    /**
     * Looks for the ways {@see plays()} answers with.
     *
     * @param int $seat
     *
     * @return array<int, array{id: int, how: string}>
     */
    private function findPlays(int $seat): array
    {
        $plays = [];
        foreach ([...$this->players[$seat]->hand, ...$this->commandCards($seat)] as $id) {
            $card = $this->objects[$id]->printed();
            $ways = [...$this->landWays($seat, $id), ...array_filter(self::castWays($card, false), fn (string $how) => $this->canCast($seat, $id, $how))];
            foreach ($ways as $how) {
                $plays[] = ['id' => $id, 'how' => $how];
                // Splice onto Arcane: each card that could be spliced onto it, then all of them.
                $splicers = $how === 'morph' ? [] : $this->splicers($seat, $id);
                foreach (count($splicers) > 1 ? [...array_map(fn (int $splicer) => [$splicer], $splicers), $splicers] : ($splicers === [] ? [] : [$splicers]) as $set) {
                    if ($this->canCast($seat, $id, $spliced = implode(',', array_filter([$how, 'splice'.implode('+', $set)])))) {
                        $plays[] = ['id' => $id, 'how' => $spliced];
                    }
                }
            }
            if ($card->cycling !== null && $this->canCycle($seat, $id)) {
                $plays[] = ['id' => $id, 'how' => 'cycle'];
            }
            if (isset($card->altCosts['bloodrush']) && $this->whyNotBloodrush($seat, $id) === null) {
                $plays[] = ['id' => $id, 'how' => 'bloodrush'];
            }
            if (isset($card->altCosts['transmute']) && $this->whyNotTransmute($seat, $id) === null) {
                $plays[] = ['id' => $id, 'how' => 'transmute'];
            }
            if (isset($card->altCosts['plot']) && $this->whyNotPlot($seat, $id) === null) {
                $plays[] = ['id' => $id, 'how' => 'plot'];
            }
            if (isset($card->altCosts['foretell']) && $this->whyNotForetell($seat, $id) === null) {
                $plays[] = ['id' => $id, 'how' => 'foretell'];
            }
            if (isset($card->altCosts['suspend']) && $this->whyNotSuspend($seat, $id) === null) {
                $plays[] = ['id' => $id, 'how' => 'suspend'];
            }
            if (isset($card->altCosts['ninjutsu']) && $this->whyNotNinjutsu($seat, $id) === null) {
                $plays[] = ['id' => $id, 'how' => 'ninjutsu'];
            }
        }
        $top = end($this->players[$seat]->library);
        if ($top !== false && $this->playableFromTop($seat, $top)) {
            $card = $this->objects[$top]->printed();
            $ways = [...$this->landWays($seat, $top), ...array_filter(self::castWays($card, false), fn (string $how) => $this->canCast($seat, $top, $how))];
            foreach ($ways as $how) {
                $plays[] = ['id' => $top, 'how' => $how];
            }
        }
        foreach ($this->players[$seat]->graveyard as $id) {
            $card = $this->objects[$id]->printed();
            foreach ($this->landWays($seat, $id) as $how) {
                $plays[] = ['id' => $id, 'how' => $how];
            }
            if ($card->flashback !== null || isset($card->faces['aftermath'])) {
                foreach (self::castWays($card, true) as $how) {
                    if ($this->canCast($seat, $id, $how)) {
                        $plays[] = ['id' => $id, 'how' => $how];
                    }
                }
            }
            $disturb = isset($card->altCosts['disturb']) && $card->back !== null && ! $card->back->isAura();
            foreach (['mh' => isset($card->altCosts['mayhem']), 'hz' => isset($card->altCosts['harmonize']), 'es' => isset($card->altCosts['escape']), 'js' => in_array('jump-start', $card->keywords, true), 'rt' => in_array('retrace', $card->keywords, true), 'db' => $disturb] as $code => $has) {
                foreach ($has ? self::castWays($card, false) : [] as $how) {
                    if (! preg_match('/kick|dash|evoke|warp|morph|bestow|bargain|evidence|team|blitz|buyback|awaken|freerunning|prowl|surge|spectacle|cleave|mastery|webslinging|mutate/', $how) && $this->canCast($seat, $id, $how = implode(',', array_filter([$code, $how])))) {
                        $plays[] = ['id' => $id, 'how' => $how];
                    }
                }
            }
            if ($card->unearth !== null && $this->whyNotUnearth($seat, $id) === null) {
                $plays[] = ['id' => $id, 'how' => 'unearth'];
            }
            if (isset($card->altCosts['regrow']) && $this->whyNotRegrow($seat, $id) === null) {
                $plays[] = ['id' => $id, 'how' => 'regrow'];
            }
            foreach (['eternalize', 'embalm', 'scavenge'] as $way) {
                if (isset($card->altCosts[$way]) && $this->whyNotEmbalm($seat, $id, $way) === null) {
                    $plays[] = ['id' => $id, 'how' => $way];
                }
            }
        }
        if ($this->players[$seat]->companion !== null && $this->whyNotCompanion($seat, $this->players[$seat]->companion) === null) {
            $plays[] = ['id' => $this->players[$seat]->companion, 'how' => 'companion'];
        }
        foreach ($this->exile as $id) {
            $exiled = $this->objects[$id];
            if ($exiled->printed()->isLand()) {
                // See Permissions.
            } elseif (in_array($exiled->exiledBy, ['plot', 'warp', 'madness', 'suspended', 'foretell', 'cascade', 'airbend'], true) && $exiled->owner === $seat) {
                foreach (self::castWays($exiled->printed(), false) as $how) {
                    if (preg_match('/kick|dash|evoke|warp|morph|bestow|blitz|buyback|awaken|freerunning|prowl|surge|spectacle|cleave|mastery|webslinging|mutate/', $how)) {
                        continue;
                    }
                    $how = implode(',', array_filter([['plot' => 'pl', 'warp' => 'wx', 'madness' => 'md', 'suspended' => 'sp', 'foretell' => 'ft', 'cascade' => 'cc', 'airbend' => 'ab'][$exiled->exiledBy] ?? null, $how]));
                    if ($this->canCast($seat, $id, $how)) {
                        $plays[] = ['id' => $id, 'how' => $how];
                    }
                }
            }
            if ($this->objects[$id]->rebound && $this->objects[$id]->owner === $seat) {
                foreach (self::castWays($this->objects[$id]->printed(), false) as $how) {
                    $how = implode(',', array_filter(['rb', $how]));
                    if (! str_contains($how, 'kick') && $this->canCast($seat, $id, $how)) {
                        $plays[] = ['id' => $id, 'how' => $how];
                    }
                }
            }
        }
        // `You may play that card this turn.`: from exile or a graveyard, its own or another player's.
        foreach ($this->permittedCards($seat) as $id => $code) {
            $card = $this->objects[$id]->printed();
            foreach ($this->landWays($seat, $id) as $how) {
                if (! in_array(['id' => $id, 'how' => $how], $plays, true)) {
                    $plays[] = ['id' => $id, 'how' => $how];
                }
            }
            $only = $this->permission($seat, $id)['alt'] ?? null;
            foreach (self::castWays($card, false) as $how) {
                if (($only !== null ? self::isCastFor($only, self::castOptions($how)) : ! preg_match('/morph|bestow|'.implode('|', self::ALT_WAYS).'/', $how))
                    && $this->canCast($seat, $id, $how = implode(',', array_filter([$code, $how])))) {
                    $plays[] = ['id' => $id, 'how' => $how];
                }
            }
        }

        return $plays;
    }

    /**
     * The ways a card could be cast, legal now or not.
     *
     * @param CardDefinition $card
     * @param bool           $flashback From the graveyard.
     *
     * @return string[]
     */
    private static function castWays(CardDefinition $card, bool $flashback): array
    {
        if ($card->isLand() || $card->isRoom()) {
            $ways = [];
        } else {
            $ways = self::castFaceWays($card, $flashback);
        }
        // The back of a modal double-faced card, either door of a Room, an Adventure, or a half with aftermath.
        foreach ($card->faces as $face => $other) {
            if ($face === 'aftermath' && ! $flashback) {
                continue;
            }
            foreach ($other->isLand() ? [] : self::castFaceWays($other, $flashback) as $how) {
                $ways[] = implode(',', array_filter([self::FACES[$face], $how]));
            }
        }

        return $ways;
    }

    /**
     * The ways one face of a card could be cast; see {@see castWays()}.
     *
     * @return string[]
     */
    private static function castFaceWays(CardDefinition $card, bool $flashback): array
    {
        $ways = [];
        foreach ($card->modeChoices() as $modes) {
            $base = array_values(array_filter([$flashback ? 'fb' : '', $modes === [] ? '' : 'm'.implode('+', $modes)]));
            $ways[] = implode(',', $base);
            if ($card->kicker !== null) {
                $ways[] = implode(',', [...$base, 'kick']);
                // Multikicker: more than once too.
                foreach (in_array('multikicker', $card->keywords, true) ? range(2, 9) : [] as $times) {
                    $ways[] = implode(',', [...$base, "kick{$times}"]);
                }
            }
            if (in_array('bargain', $card->keywords, true)) {
                $ways[] = implode(',', [...$base, 'bargain']);
            }
            if (isset($card->altCosts['gift'])) {
                $ways[] = implode(',', [...$base, 'gift']);
            }
            if (isset($card->altCosts['teamwork']) && $card->modes === []) {
                $ways[] = implode(',', [...$base, 'team']);
            }
            if (isset($card->altCosts['evidence'])) {
                $ways[] = implode(',', [...$base, 'evidence']);
            }
            if (self::casualty($card) > 0) {
                $ways[] = implode(',', [...$base, 'casualty']);
            }
            if (in_array('conspire', $card->keywords, true)) {
                $ways[] = implode(',', [...$base, 'conspire']);
            }
            if (isset($card->altCosts['buyback'])) {
                $ways[] = implode(',', [...$base, 'buyback']);
            }
        }
        if ($card->entwine !== null && $card->modes !== []) {
            $ways[] = implode(',', array_filter([$flashback ? 'fb' : '', 'm'.implode('+', array_keys($card->modes)), 'entwine']));
        }
        if (! $flashback && $card->morph !== null) {
            $ways[] = 'morph';
        }
        if (! $flashback && $card->bestow !== null) {
            $ways[] = 'bestow';
        }
        foreach (self::ALT_WAYS as $alt) {
            if (! $flashback && isset($card->altCosts[$alt])) {
                $ways[] = $alt;
            }
        }

        return $ways;
    }

    /**
     * How to cast a spell, from the `how` of one of {@see plays()}.
     *
     * @param string|array $how A `how`, or options already read.
     *
     * @throws GameException When it is not a way to cast a spell.
     *
     * @return array{modes: int[], kicked: bool, flashback: bool, faceDown: bool, rebound: bool, bestowed: bool, alt: string, exiled: string, entwined: bool, grave: string, bargained: bool, casualty: bool, buyback: bool, conspire: bool, kicks: int, gifted: bool, evidence: bool, team: bool, splice: int[], face: string}
     */
    public static function castOptions(string|array $how): array
    {
        $options = ['modes' => [], 'kicked' => false, 'flashback' => false, 'faceDown' => false, 'rebound' => false, 'bestowed' => false, 'alt' => '', 'exiled' => '', 'entwined' => false, 'grave' => '', 'bargained' => false, 'casualty' => false, 'buyback' => false, 'conspire' => false, 'kicks' => 0, 'gifted' => false, 'evidence' => false, 'team' => false, 'splice' => [], 'face' => '', 'reveal' => ''];
        if (is_array($how)) {
            if (array_key_exists('reveal', $how) && is_bool($how['reveal'])) {
                $how['reveal'] = $how['reveal'] ? 'yes' : 'no';
            }

            return array_intersect_key($how, $options) + $options;
        }
        foreach (array_filter(explode(',', $how)) as $part) {
            if ($part === 'reveal') {
                $options['reveal'] = 'yes';
            } elseif ($part === 'no_reveal') {
                $options['reveal'] = 'no';
            } elseif ($part === 'kick') {
                $options['kicked'] = true;
                $options['kicks'] = 1;
            } elseif (preg_match('/^kick([2-9])$/', $part, $kicks)) {
                $options['kicked'] = true;
                $options['kicks'] = (int) $kicks[1];
            } elseif (($face = array_search($part, self::FACES, true)) !== false) {
                $options['face'] = $face;
            } elseif ($part === 'fb') {
                $options['flashback'] = true;
            } elseif ($part === 'rb') {
                $options['rebound'] = true;
            } elseif ($part === 'bestow') {
                $options['bestowed'] = true;
            } elseif ($part === 'entwine') {
                $options['entwined'] = true;
            } elseif ($part === 'conspire') {
                $options['conspire'] = true;
            } elseif ($part === 'buyback') {
                $options['buyback'] = true;
            } elseif ($part === 'casualty') {
                // Casualty (rule 702.153): sacrifice a creature with enough power, and the spell is copied.
                $options['casualty'] = true;
            } elseif ($part === 'gift') {
                // Gift (rule 702.174): promised to an opponent; "if the gift was promised" reads as kicked.
                $options['kicked'] = $options['gifted'] = true;
            } elseif ($part === 'team') {
                // Teamwork on a spell without modes: "if it was cast using teamwork" reads as kicked.
                $options['kicked'] = $options['team'] = true;
            } elseif ($part === 'evidence') {
                // Collect evidence (rule 701.59): exile cards with enough total mana value from your graveyard; reads as kicked.
                $options['kicked'] = $options['evidence'] = true;
            } elseif ($part === 'bargain') {
                // Bargain (rule 702.166): like kicker, paid by sacrificing an artifact, enchantment or token.
                $options['kicked'] = $options['bargained'] = true;
            } elseif (in_array($part, ['es', 'js', 'rt', 'db', 'hz', 'mh'], true)) {
                // From the graveyard: escape, jump-start, retrace, disturb (transformed, rule 702.146) or harmonize.
                $options['grave'] = ['es' => 'escape', 'js' => 'jumpstart', 'rt' => 'retrace', 'db' => 'disturb', 'hz' => 'harmonize', 'mh' => 'mayhem'][$part];
            } elseif ($part === 'morph') {
                $options['faceDown'] = true;
            } elseif (in_array($part, self::ALT_WAYS, true)) {
                $options['alt'] = $part;
            } elseif (preg_match('/^mc((?:\{[^{},]+\})+)$/', $part, $other)) {
                $options['exiled'] = "for {$other[1]}";
            } elseif (in_array($part, ['pl', 'wx', 'md', 'sp', 'ft', 'cc', 'ab', 'mp', 'ma', 'ms', 'ml', 'mf'], true)) {
                // Cast from exile after plotting it, after warp exiled it, discarded with madness, its last time counter removed, foretold, cascaded into, airbent, or because of a rule; see Permissions.
                $options['exiled'] = ['pl' => 'plot', 'wx' => 'warp', 'md' => 'madness', 'sp' => 'suspended', 'ft' => 'foretell', 'cc' => 'cascade', 'ab' => 'airbend'][$part] ?? self::PERMITTED[$part];
            } elseif (preg_match('/^splice\d+(?:\+\d+)*$/', $part)) {
                // Splice onto Arcane (rule 702.47): the cards in hand spliced onto it.
                $options['splice'] = array_map('intval', explode('+', substr($part, 6)));
            } elseif (preg_match('/^m\d+(?:\+\d+)*$/', $part)) {
                $options['modes'] = array_map('intval', explode('+', substr($part, 1)));
            } else {
                throw new GameException('That is not a way to cast a spell.');
            }
        }

        return $options;
    }

    /**
     * A player's commanders in the command zone.
     *
     * @param int $seat
     *
     * @return int[]
     */
    public function commandCards(int $seat): array
    {
        return array_values(array_filter($this->command, fn (int $id) => $this->objects[$id]->owner === $seat && ! $this->objects[$id]->printed()->isToken()));
    }

    /**
     * Whether an object is a commander.
     *
     * @param GameObject $object
     *
     * @return bool
     */
    public function isCommander(GameObject $object): bool
    {
        return isset($this->commanders[$object->id]);
    }

    /**
     * The extra {2} a commander costs for each time it was cast from the
     * command zone before (rule 903.8).
     *
     * @param int $id
     *
     * @return int Generic mana.
     */
    public function commanderTax(int $id): int
    {
        return 2 * ($this->commanders[$id] ?? 0);
    }

    private function sorcerySpeed(int $seat): bool
    {
        return $this->priority === $seat && $this->active === $seat && $this->step->isMain() && $this->stack === [];
    }

    /**
     * Whether a player may play a land from their hand now (rule 305.2).
     *
     * @param int $seat
     * @param int $id
     *
     * @return bool
     */
    /**
     * `You may play lands from the top of your library.` and `You may play
     * lands and cast spells from the top of your library.`: the top card,
     * while a permanent of the player's says so.
     *
     * @param int $seat
     * @param int $id
     *
     * @return bool
     */
    private function playableFromTop(int $seat, int $id): bool
    {
        $object = $this->objects[$id] ?? null;
        if ($object === null || $object->zone !== GameObject::LIBRARY || end($this->players[$seat]->library) !== $id) {
            return false;
        }
        $land = $object->printed()->isLand();

        $creature = ! $land && $object->printed()->isCreature();

        return $this->asItIs(fn (): array => array_filter($this->rulers($seat), fn (GameObject $o) => $this->hasKeyword($o, 'play from top') || ($land && $this->hasKeyword($o, 'lands from top')) || ($creature && $this->hasKeyword($o, 'creatures from top')))) !== [];
    }

    public function canPlayLand(int $seat, int $id, string $how = ''): bool
    {
        $face = $how === '' ? '' : self::castOptions($how)['face'];

        return $this->withFace($id, $face, fn () => $this->whyNotPlayLand($seat, $id, $face)) === null;
    }

    private function whyNotPlayLand(int $seat, int $id, string $face = ''): ?string
    {
        $object = $this->objects[$id] ?? null;
        // `You may play lands from your graveyard.`
        $fromGraveyard = $object !== null && in_array($id, $this->players[$seat]->graveyard, true)
            && array_filter($this->rulers($seat), fn (GameObject $o) => $this->hasKeyword($o, 'lands from graveyard')) !== [];
        if ($object === null || (! in_array($id, $this->players[$seat]->hand, true) && ($allowed = $this->permission($seat, $id)) === null && ! $fromGraveyard && ! $this->playableFromTop($seat, $id))) {
            return 'That card is not in your hand.';
        }
        if (($reason = $this->whyNotFace($object, $face)) !== null) {
            return $reason;
        }
        if (! $object->definition()->isLand()) {
            return 'That is not a land.';
        }
        // While an ability that says so waits, too (rule 608.2g), but only in your own turn (rule 305.3).
        if (! (($allowed['lasts'] ?? null) === 'now' ? $this->active === $seat && $this->priority === $seat : $this->sorcerySpeed($seat))) {
            return 'You can play a land only in your own main phase, when the stack is empty.';
        }
        if (($holder = $this->forbiddenBy('land', $seat, $object)) !== null) {
            return "{$holder} stops you playing {$object->name()}.";
        }
        if ($this->players[$seat]->landsPlayed >= $this->landsEachTurn($seat)) {
            return 'You have already played a land this turn.';
        }

        return null;
    }

    /**
     * Plays a land (rule 305.1). It does not use the stack.
     *
     * @param int $seat
     * @param int $id
     * @param string $how `bk` for its back face; see {@see plays()}.
     *
     * @return void
     */
    public function playLand(int $seat, int $id, string $how = ''): void
    {
        $this->expect($seat, 'priority');
        $face = $how === '' ? '' : self::castOptions($how)['face'];
        if (($reason = $this->withFace($id, $face, fn () => $this->whyNotPlayLand($seat, $id, $face))) !== null) {
            throw new GameException($reason);
        }
        $object = $this->objects[$id];
        // Until it enters, which may wait for a choice.
        $object->face = $face === '' ? null : $face;
        $from = $object->zone;
        $linked = self::linkedAs($object);
        $rule = $this->usePermission($seat, $id);
        $this->putOntoBattlefield($object, $seat, tapped: $rule['tapped'] ?? false, entryState: isset($rule['gains']) ? ['gains' => $rule['gains']] : []);
        $this->players[$seat]->landsPlayed++;
        $this->happens('played', $seat, $this->objects[$id]);
        if ($from !== GameObject::HAND) {
            $this->happens("played_{$from}", $seat, $this->objects[$id]);
        }
        // `Whenever you play a land, …`: played, not put onto the battlefield.
        $this->tell('one:played', $seat, $this->objects[$id], ['how' => ["from:{$from}", ...$linked]]);
        foreach ($this->watchers($seat) as $permanent) {
            $this->trigger($permanent, 'you_play_land', $seat);
        }
        $this->passes = 0;
        $this->log("{$this->players[$seat]->name} plays {$object->name()}.", $seat, '+'.$object->name());
        $this->settle();
    }

    /**
     * Whether a player could cast a card now, with X = 0: the timing is
     * right, it has legal targets and they can pay for it.
     *
     * @param int          $seat
     * @param int          $id
     * @param string|array $how  See {@see plays()}.
     *
     * @return bool
     */
    public function canCast(int $seat, int $id, string|array $how = ''): bool
    {
        $options = self::castOptions($how);

        return $this->withFace($id, $options['face'], fn (): bool => $this->whyNotCast($seat, $id, $options) === null && $this->hasCastTargets($seat, $id, $options)
            && $this->castXs($seat, $id, $options, self::itemsLeaveX(self::itemsToCast($card = $this->objects[$id]->printed(), $options), true) || self::cheaperByX($card) || self::aimsByX($card, $options) ? self::MOST_X : self::leastXToCast($card, $options['flashback'])) !== []);
    }

    /** Whether each target of a spell has something to choose; for `mana value X`, with an X its caster can pay. */
    private function hasCastTargets(int $seat, int $id, array $options): bool
    {
        $kinds = $this->castKinds($this->objects[$id]->printed(), $options);
        if (str_contains(implode(' ', $kinds), '_#')) {
            $kinds = self::kindsForX($kinds, $this->maxX($seat, $id, 20, $options), true);
        }
        foreach ($kinds as $kind) {
            if ($this->targetOptions($seat, $kind, null, str_contains($kind, '_#') ? $id : null) === []) {
                return false;
            }
        }

        $effects = self::effectsCast($this->objects[$id]->printed(), $options, null, $this, $seat, $this->objects[$id]);

        return self::agreeingClauses($effects) === [] || $this->goTogether($effects, array_map(fn (string $kind) => $this->targetOptions($seat, $kind, null, $id), array_values($kinds)));
    }

    private function whyNotCast(int $seat, int $id, array $options, ?array $madnessChoice = null): ?string
    {
        $object = $this->objects[$id] ?? null;
        $player = $this->players[$seat];
        if ($options['exiled'] === 'madness' && ($madnessChoice === null || ($madnessChoice['seat'] ?? null) !== $seat
            || ($madnessChoice['object'] ?? null) !== $id || ($madnessChoice['incarnation'] ?? null) !== $object?->incarnation)) {
            return 'Madness can be cast only while its original trigger resolves.';
        }
        if ($object !== null && ($reason = $this->whyNotFace($object, $options['face'])) !== null) {
            return $reason;
        }
        if ($options['face'] === 'aftermath' && ! $options['flashback']) {
            return "{$object?->name()} can be cast only from your graveyard.";
        }
        // A legendary instant or sorcery (rule 205.4e).
        if ($object !== null && $object->printed()->isLegendary() && ! $object->printed()->isPermanentCard()
            && array_filter($this->permanents($seat), fn (GameObject $o) => ($this->isCreature($o) || $o->definition()->is('Planeswalker')) && $o->definition()->isLegendary()) === []) {
            return "{$object->name()} can be cast only while you control a legendary creature or planeswalker.";
        }
        // `Your opponents can't cast spells during your turn.`
        foreach ($this->active !== $seat ? $this->permanents($this->active) : [] as $permanent) {
            if ($this->hasKeyword($permanent, 'opponents cast nothing on your turn')) {
                return "{$permanent->name()} stops you casting spells during {$this->players[$this->active]->name}'s turn.";
            }
        }
        if ($options['flashback'] || $options['grave'] !== '') {
            if ($object === null || ! in_array($id, $player->graveyard, true)) {
                return 'That card is not in your graveyard.';
            }
            if (($reason = $this->whyNotFromGraveyard($seat, $id, $options['grave'])) !== null) {
                return $reason;
            }
        } elseif ($options['rebound']) {
            if ($object === null || ! $object->rebound || $object->zone !== GameObject::EXILE || $object->owner !== $seat) {
                return 'That card was not exiled with rebound.';
            }
            if ($this->step !== Step::Upkeep || $this->active !== $seat) {
                return 'A card exiled with rebound is cast in your upkeep.';
            }
        } elseif (self::isPermitted($options['exiled'])) {
            if (($allowed = $this->permission($seat, $id, $options['exiled'])) === null) {
                return 'You may not cast that card now.';
            }
            if (isset($allowed['alt']) && ! self::isCastFor($allowed['alt'], $options)) {
                return "{$object->name()} can be cast from there only for its {$allowed['alt']} cost.";
            }
        } elseif ($options['exiled'] !== '') {
            if ($object === null || $object->exiledBy !== $options['exiled'] || $object->zone !== GameObject::EXILE || $object->owner !== $seat) {
                return "That card was not exiled with {$options['exiled']}.";
            }
            if ($options['exiled'] === 'suspended' && ($this->step !== Step::Upkeep || $this->active !== $seat || $object->exiledOn !== $this->turn)) {
                return 'A suspended card is cast in the upkeep its last time counter is removed.';
            }
            if (! in_array($options['exiled'], ['madness', 'suspended', 'cascade', 'airbend'], true) && $object->exiledOn >= $this->turn) {
                return 'It can be cast from exile on a later turn.';
            }
        } elseif ($object === null || ! (in_array($id, $player->hand, true) || in_array($id, $this->commandCards($seat), true) || $this->playableFromTop($seat, $id))) {
            return 'That card is not in your hand.';
        }
        $card = $object->printed();
        if ($options['alt'] !== '' && (! isset($card->altCosts[$options['alt']]) || $options['flashback'] || $options['rebound'] || $options['exiled'] !== '' && ($allowed['alt'] ?? null) !== $options['alt'])) {
            return "{$card->name} cannot be cast for a {$options['alt']} cost that way.";
        }
        if ($card->isLand()) {
            return 'Lands are played, not cast.';
        }
        if (($holder = $this->forbiddenBy('cast', $seat, $object)) !== null) {
            return "{$holder} stops you casting {$card->name}.";
        }
        // Miracle: while its reveal trigger would be resolving, at any speed.
        if ($options['alt'] === 'miracle' && ($object->zone !== GameObject::HAND || $object->miracle !== $this->turn.':'.$this->step->name)) {
            return "{$card->name} can be cast for its miracle cost only right after it is drawn as your first card this turn.";
        }
        if ($options['alt'] === 'webslinging' && $this->webslinger($seat, $id) === null) {
            return "Web-slinging {$card->name} needs a tapped creature you control to return to your hand.";
        }
        if ($options['alt'] === 'emerge' && $this->emergeFodder($seat, $id) === null) {
            return "{$card->name} needs ".(in_array('emerge from artifact', $card->keywords, true) ? 'an artifact' : 'a creature').' to sacrifice to emerge.';
        }
        if ($options['alt'] === 'offering' && $this->offered($seat, $object) === null) {
            return "{$card->name} has nothing to be offered.";
        }
        // Sneak: during the declare blockers step, returning an unblocked attacker, at any speed.
        if ($options['alt'] === 'sneak' && ($this->step !== Step::DeclareBlockers || $this->active !== $seat || $this->unblockedAttackers($seat) === [])) {
            return "{$card->name} can be cast for its sneak cost only during the declare blockers step, returning an unblocked attacker.";
        }
        if ($options['flashback'] && $card->flashback === null) {
            return "{$card->name} has no flashback.";
        }
        if ($options['kicks'] > 1 && ! in_array('multikicker', $card->keywords, true)) {
            return "{$card->name} can be kicked only once.";
        }
        if ($options['evidence'] && (! isset($card->altCosts['evidence']) || $this->evidence($seat, $id, (int) $card->altCosts['evidence']) === null)) {
            return "{$card->name} cannot collect evidence now.";
        }
        if (self::isKicked($options) && $card->kicker === null) {
            return "{$card->name} has no kicker.";
        }
        if ($options['gifted'] && ! isset($card->altCosts['gift'])) {
            return "{$card->name} has no gift.";
        }
        if ($options['bargained'] && (! in_array('bargain', $card->keywords, true) || $this->bargainFodder($seat) === null)) {
            return "{$card->name} cannot be bargained now.";
        }
        if ($options['casualty'] && (self::casualty($card) === 0 || $this->casualtyFodder($seat, self::casualty($card)) === null)) {
            return "{$card->name} needs a creature with power ".self::casualty($card).' or greater to sacrifice.';
        }
        if ($options['conspire'] && (! in_array('conspire', $card->keywords, true) || $this->conspirators($seat, $card, $id) === null)) {
            return "{$card->name} needs two untapped creatures that share a color with it to conspire.";
        }
        // Spectacle (rule 702.137): an opponent lost life this turn.
        if ($options['alt'] === 'spectacle' && array_filter($this->players, fn (GamePlayer $other, int $otherSeat) => $otherSeat !== $seat && $other->lostLifeOnTurn === $this->turn, ARRAY_FILTER_USE_BOTH) === []) {
            return 'Spectacle needs an opponent to have lost life this turn.';
        }
        // `If you control a Swamp, you may pay 4 life rather than pay CARDNAME's mana cost.`
        if ($options['alt'] === 'conditional') {
            foreach ($card->keywords as $keyword) {
                if (preg_match('/^conditional control (\w+)$/', $keyword, $m) && array_filter($this->permanents($seat), fn (GameObject $o) => in_array($m[1], $o->definition()->subtypes, true)) === []) {
                    return "{$card->name} needs you to control a {$m[1]}.";
                }
                if (preg_match('/^conditional when (.+)$/', $keyword, $m) && ! $this->conditionMet($m[1], $object, $seat)) {
                    return "{$card->name} can't be cast this way now.";
                }
                if ($keyword === 'conditional not your turn' && $this->active === $seat) {
                    return "{$card->name} can be cast this way only when it isn't your turn.";
                }
            }
            if (preg_grep('/^conditional (exile|sacrifice) /', $card->keywords) !== [] && $this->pitchFodder($seat, $id, $card) === null) {
                return "{$card->name} needs a card of its color to exile or sacrifice.";
            }
        }
        // Surge (rule 702.117): you've cast another spell this turn.
        if ($options['alt'] === 'surge' && ($player->castTurn !== $this->turn || $player->cast === 0)) {
            return 'Surge needs you to have cast another spell this turn.';
        }
        if ($options['alt'] === 'freerunning' && ($this->freerun[$seat] ?? 0) !== $this->turn) {
            return 'Freerunning needs an Assassin or your commander to have dealt combat damage to a player this turn.';
        }
        // Prowl (rule 702.76): a creature of one of its creature types hit a player this turn.
        if ($options['alt'] === 'prowl' && ! $this->timesHappened('hit_player', 'you', '{'.implode('|', array_map(fn (string $type) => "sub:{$type}", array_diff($card->subtypes, ObjectText::NONCREATURE_SUBTYPES))).'|changeling}', null, $seat)) {
            return "Prowl needs one of your creatures that shares a type with {$card->name} to have dealt combat damage to a player this turn.";
        }
        if ($options['faceDown'] && $card->morph === null) {
            return "{$card->name} cannot be cast face down.";
        }
        if ($options['bestowed'] && $card->bestow === null) {
            return "{$card->name} has no bestow.";
        }
        if ($options['entwined'] && ($card->entwine === null || array_values(array_unique(array_map('intval', $options['modes']))) !== array_keys($card->modes))) {
            return "{$card->name} has no entwine.";
        }
        if ($options['team'] && ! isset($card->altCosts['teamwork'])) {
            return "{$card->name} has no teamwork.";
        }
        if (($options['entwined'] || $options['team']) && isset($card->altCosts['teamwork']) && $this->teamworkFodder($seat, (int) $card->altCosts['teamwork']) === null) {
            return "Teamwork needs untapped creatures with total power {$card->altCosts['teamwork']} or more.";
        }
        if ($options['splice'] !== [] && ($why = $this->whyNotSplice($seat, $id, $card, $options)) !== null) {
            return $why;
        }
        // Fuse (rule 702.102): both halves only from its owner's hand.
        if ($card->split && count(array_unique($options['modes'])) > 1 && $object?->zone !== GameObject::HAND) {
            return "{$card->name}'s halves can be fused only from your hand.";
        }
        // `You may choose the same mode more than once.`: repeats count, in any order.
        $chosen = array_map('intval', $options['modes']);
        if ($card->choose['repeat'] ?? false) {
            sort($chosen);
        } else {
            $chosen = array_values(array_unique($chosen));
        }
        if (! $options['faceDown'] && ! $options['entwined'] && ! in_array($chosen, $card->modeChoices(), true)) {
            return $card->choose === null ? "{$card->name} has no modes." : "Choose {$card->choose['min']}".($card->choose['max'] > $card->choose['min'] ? " to {$card->choose['max']}" : '')." of {$card->name}'s modes.";
        }
        // `Choose one. If CARDNAME was kicked, choose any number instead.`
        if (isset($card->choose['more']) && ! $options['faceDown']) {
            $more = $card->choose['more'];
            $met = $more['if'] === 'kicked' ? self::isKicked($options) : $object !== null && $this->conditionMet($more['if'], $object, $seat);
            $many = count($chosen);
            if (! ($met && $many >= $more['min'] && $many <= $more['max'] || (! $met || $more['may']) && $many >= $card->choose['min'] && $many <= $card->choose['max'])) {
                return "{$card->name}: choose ".($met ? ($more['min'] < $more['max'] ? "{$more['min']} to {$more['max']}" : $more['min']) : $card->choose['min']).' of its modes.';
            }
        }
        // A card with no mana cost at all cannot be cast for mana (rule 202.1b).
        if (! $options['faceDown'] && ! $options['flashback'] && ! $options['rebound'] && $options['alt'] === '' && ! in_array($options['exiled'], ['plot', 'madness', 'suspended', 'cascade', 'free'], true) && $card->cost->isEmpty() && array_key_exists('manaCost', $card->card)) {
            return "{$card->name} has no mana cost, so it cannot be cast.";
        }
        if ($madnessChoice === null && $this->priority !== $seat) {
            return 'You do not have priority.';
        }
        if (($split = $this->splitSecond()) !== null) {
            return "{$split} has split second: nothing can be cast while it is on the stack.";
        }
        if (! $options['faceDown'] && $this->orPayKeyword($card) === null && ($fits = $this->sacrificedToCast($seat, $card)) !== null && array_filter($this->permanents($seat), $fits) === []) {
            return "{$card->name} needs ".match ($card->additionalCost) {
                'sacrifice_creature' => 'a creature to sacrifice.',
                'sacrifice_artifact' => 'an artifact to sacrifice.',
                'sacrifice_artifact_or_creature' => 'an artifact or creature to sacrifice.',
                'sacrifice_land' => 'a land to sacrifice.',
                default => 'a permanent to sacrifice: '.ObjectText::say("{{$card->additionalCost}}").'.',
            };
        }
        if ($this->costPlan($seat, $object, $this->castItems($seat, $object, $options, null)) === null) {
            return "{$card->name} needs more to be cast that way than you have.";
        }
        if (! $options['faceDown'] && $this->orPayKeyword($card) === null && $card->additionalCost === 'discard' && count($player->hand) < 2) {
            return "{$card->name} needs another card in your hand to discard.";
        }
        if (! $options['faceDown'] && $this->orPayKeyword($card) === null && in_array($card->additionalCost, ['exile_creature_card', 'exile_card'], true) && $this->graveyardFodder($seat, $card, $id) === []) {
            return "{$card->name} needs ".($card->additionalCost === 'exile_card' ? 'another card' : 'a creature card').' in your graveyard to exile.';
        }
        // Face down it is a 2/2 creature spell with no abilities, flash included.
        // A plotted card is cast as a sorcery (rule 702.170d).
        // Madness casts it whenever its trigger waits (rule 702.35c).
        // Cascade casts it while its trigger waits (rule 702.85a).
        if (! $options['rebound'] && ! in_array($options['alt'], ['miracle', 'sneak', 'offering'], true) && ! in_array($options['exiled'], ['madness', 'suspended', 'cascade'], true) && ($allowed['lasts'] ?? null) !== 'now' && ! ($allowed['flash'] ?? false) && ($options['faceDown'] || ! ($card->hasInstantSpeed() || $this->flashFor($seat, $object) !== null) || $options['exiled'] === 'plot') && ! $this->sorcerySpeed($seat)) {
            return "{$card->name} can be cast only in your own main phase, when the stack is empty.";
        }

        return null;
    }

    /**
     * The targets a spell needs, cast a given way.
     *
     * @param CardDefinition $card
     * @param array          $options
     *
     * @return string[]
     */
    private function castKinds(CardDefinition $card, array $options): array
    {
        return self::castTargetKinds($card, $options, $this);
    }

    /**
     * Why cards cannot be spliced onto a spell, or null when they can: each
     * a different card with splice onto Arcane in its caster's hand, onto an
     * Arcane spell cast face up.
     *
     * @param int            $seat
     * @param int            $id
     * @param CardDefinition $card
     * @param array          $options
     *
     * @return ?string
     */
    private function whyNotSplice(int $seat, int $id, CardDefinition $card, array $options): ?string
    {
        if (count(array_unique($options['splice'])) !== count($options['splice'])) {
            return 'Each card can be spliced onto a spell only once.';
        }
        foreach ($options['splice'] as $splicer) {
            $object = $this->objects[$splicer] ?? null;
            if ($splicer === $id || $object === null || ! in_array($splicer, $this->players[$seat]->hand, true) || $options['faceDown'] || ! self::canSplice($object->printed(), $card)) {
                return "Only other cards in your hand that splice onto what {$card->name} is can be spliced onto it.";
            }
        }

        return null;
    }

    /**
     * The cards in a player's hand that could be spliced onto a spell.
     *
     * @param int $seat
     * @param int $id   The spell.
     *
     * @return int[]
     */
    private function splicers(int $seat, int $id): array
    {
        return array_values(array_filter($this->players[$seat]->hand, fn (int $card) => $card !== $id && self::canSplice($this->objects[$card]->printed(), $this->objects[$id]->printed())));
    }

    /** Whether a card has splice, onto what a spell is: an Arcane spell, or any instant or sorcery. */
    private static function canSplice(CardDefinition $splicer, CardDefinition $spell): bool
    {
        return isset($splicer->altCosts['splice']) && $splicer->spellEffects() !== []
            && (in_array('Arcane', $spell->subtypes, true) || in_array('splice onto instant or sorcery', $splicer->keywords, true) && ($spell->is('Instant') || $spell->is('Sorcery')));
    }

    /**
     * The card a spell's `you may reveal a Dragon card from your hand` cost
     * reveals (or the Dragon its caster controls, for `or controlled a
     * Dragon`), or null.
     *
     * @param int            $seat
     * @param int            $id
     * @param CardDefinition $card
     *
     * @return ?GameObject
     */
    private function revealed(int $seat, int $id, CardDefinition $card): ?GameObject
    {
        foreach ($card->keywords as $keyword) {
            if (preg_match('/^reveal ([A-Z][a-z]+)$/', $keyword, $m)) {
                foreach ($this->players[$seat]->hand as $other) {
                    if ($other !== $id && in_array($m[1], $this->objects[$other]->printed()->subtypes, true)) {
                        return $this->objects[$other];
                    }
                }
                foreach (in_array('reveal or control', $card->keywords, true) ? $this->permanents($seat) : [] as $permanent) {
                    if (in_array($m[1], $permanent->definition()->subtypes, true)) {
                        return $permanent;
                    }
                }
            }
        }

        return null;
    }

    /**
     * What splicing cards onto a spell adds to its cost.
     *
     * @param int[] $ids
     *
     * @return string
     */
    private function spliceCost(array $ids): string
    {
        return implode('', array_map(fn (int $id) => (string) ($this->objects[$id]->printed()->altCosts['splice'] ?? ''), $ids));
    }

    /**
     * The effects spliced cards add to a spell, after its own (rule 702.47b).
     *
     * @param int[] $ids
     *
     * @return array[]
     */
    public function splicedEffects(array $ids): array
    {
        return array_merge([], ...array_map(fn (int $id) => isset($this->objects[$id]) ? $this->objects[$id]->printed()->spellEffects() : [], $ids));
    }

    /**
     * The targets a spell needs, cast a given way: none face down, the
     * creature it enchants when bestowed.
     *
     * @param CardDefinition $card
     * @param string|array   $how
     * @param ?Game          $game For the targets of the cards spliced onto it.
     * @param int|null       $x    The X it is cast with, once chosen.
     *
     * @return string[]
     */
    public static function castTargetKinds(CardDefinition $card, string|array $how, ?Game $game = null, ?int $x = null, ?int $seat = null, ?GameObject $source = null): array
    {
        $card = self::faceOf($card, $how);
        $options = self::castOptions($how);
        $kinds = match (true) {
            $options['faceDown'], $options['alt'] === 'overload' => [],
            $options['bestowed'] => [$card->bestow['enchant']],
            $options['alt'] === 'mutate' => ['mutate_host'],
            default => [...($card->aura !== null ? [$card->aura['cast'] ?? $card->aura['enchant']] : self::targetKindsOf(self::effectsCast($card, $options, $x, $game, $seat, $source))), ...($game === null ? [] : self::targetKindsOf($game->splicedEffects($options['splice'])))],
        };

        return $x === null ? $kinds : self::kindsForX($kinds, $x);
    }

    /**
     * The targets picked so far for a spell; see {@see withoutMore()}.
     *
     * @param CardDefinition $card
     * @param string|array   $how
     * @param int            $x
     * @param string[]       $targets
     *
     * @return string[]
     */
    public static function castWithoutMore(CardDefinition $card, string|array $how, int $x, array $targets): array
    {
        $card = self::faceOf($card, $how);
        $options = self::castOptions($how);

        return $options['faceDown'] || $options['bestowed'] || $card->aura !== null || in_array($options['alt'], ['overload', 'mutate'], true)
            ? $targets
            : self::withoutMore(self::effectsCast($card, $options, $x), $targets);
    }

    /**
     * How many targets a spell has with one more for each time it was kicked; see {@see forX()}.
     *
     * @param array $options `kicked` and `kicks`, as cast or on the stack.
     *
     * @return \Closure(array): int
     */
    private static function forEachKick(array $options, ?Game $game = null, ?int $seat = null, ?GameObject $source = null, ?CardDefinition $card = null): \Closure
    {
        return static function (array $effect) use ($options, $game, $seat, $source, $card): int {
            $spec = (string) ($effect['targets'] ?? '');
            if ($spec === '1 + kicked') {
                return 1 + (($options['kicked'] ?? false) ? max(1, (int) ($options['kicks'] ?? 0)) : 0);
            }
            if (isset($options['targetCount'])) {
                return (int) $options['targetCount'];
            }
            if ($spec !== '' && $game !== null) {
                $obj = $source ?? ($card !== null ? new GameObject(0, $seat ?? $game->active, $card->card) : null);
                if ($obj !== null) {
                    return max(0, $game->quantity($spec, $obj, $seat ?? $game->active));
                }
            }

            return 0;
        };
    }

    /** @return array[] What a spell does, cast this way, with one effect for each target. */
    private static function effectsCast(CardDefinition $card, array $options, ?int $x, ?Game $game = null, ?int $seat = null, ?GameObject $source = null): array
    {
        return self::forX(
            $card->spellEffects($options['modes'], $options['kicked'] || in_array($options['alt'], ['surge', 'spectacle', 'cleave', 'mastery'], true)),
            $x ?? 0,
            self::forEachKick($options, $game, $seat, $source, $card),
        );
    }

    /**
     * The mana cost of casting a card a given way: its own, its flashback
     * cost or {3} face down, plus its kicker.
     *
     * @param CardDefinition $card
     * @param string|array   $how  See {@see plays()}.
     *
     * @return string
     */
    public static function castCost(CardDefinition $card, string|array $how): string
    {
        $card = self::faceOf($card, $how);
        $options = self::castOptions($how);
        // Additional costs: kicker, entwine and each Spree mode's.
        $more = (self::isKicked($options) ? str_repeat((string) $card->kicker, max(1, $options['kicks'])) : '').($options['entwined'] ? (string) $card->entwine : '').($options['buyback'] ? (string) ($card->altCosts['buyback'] ?? '') : '').($options['faceDown'] ? '' : $card->altCosts['waterbend'] ?? '')
            .implode('', array_map(fn ($mode) => $card->modes[(int) $mode]['cost'] ?? '', $options['modes']))
            .str_repeat((string) ($card->altCosts['escalate'] ?? ''), max(0, count($options['modes']) - 1));
        if ($options['rebound'] || in_array($options['exiled'], ['plot', 'suspended', 'cascade', 'free'], true)) {
            // Without paying its mana cost (rule 118.9), but still its additional costs: X is 0.
            return $more;
        }
        if ($options['alt'] !== '') {
            // An offering pays for a part of the mana cost; see spellPayment().
            return ($options['alt'] === 'offering' ? $card->cost : $card->altCosts[$options['alt']]).$more;
        }
        if (in_array($options['exiled'], ['madness', 'foretell'], true)) {
            return $card->altCosts[$options['exiled']].$more;
        }
        // Airbend (TLA): {2} rather than its mana cost.
        if ($options['exiled'] === 'airbend') {
            return '{2}'.$more;
        }
        if (in_array($options['grave'], ['escape', 'disturb', 'harmonize', 'mayhem'], true)) {
            return $card->altCosts[$options['grave']].$more;
        }
        if ($options['bestowed']) {
            return $card->bestow['cost'];
        }
        // `… by paying {3}{R} rather than paying its mana cost`
        if (str_starts_with($options['exiled'], 'for ')) {
            return substr($options['exiled'], 4).$more;
        }
        // A split card's halves each bring their own cost, as Spree's modes do (rule 709.3).
        $cost = $options['faceDown'] ? '{3}' : ($options['flashback'] ? (string) $card->flashback : ($card->split ? '' : (string) $card->cost));

        return match ($options['exiled']) {
            'any mana' => self::anyMana($cost.$more),
            'any snow mana' => self::anyManaOf('S', $cost.$more),
            'any colorless mana' => self::anyManaOf('C', $cost.$more),
            default => $cost.$more,
        };
    }

    /**
     * The largest X a player could pay for a card, up to `$limit`.
     *
     * @param int          $seat
     * @param int          $id
     * @param int          $limit
     * @param string|array $how
     *
     * @return int
     */
    public function maxX(int $seat, int $id, int $limit = 20, string|array $how = ''): int
    {
        return max([0, ...$this->castXs($seat, $id, $how, $limit)]);
    }

    /**
     * How a player would pay for a card, or null when they cannot.
     *
     * @param int    $seat
     * @param int    $id
     * @param int    $x
     * @param array  $options  See {@see castOptions()}.
     * @param string $wardMana What ward makes them pay on top.
     * @param int    $wardLife
     * @param ?array  $targets  The pinned targets, or null before they are chosen.
     *
     * @return array{life: int, pool: array<string, int>, tap: int[], float: array<string, int>, made: array<int, string>}|null
     */
    private function paymentFor(int $seat, int $id, int $x, array $options = [], string $wardMana = '', int $wardLife = 0, ?array $targets = null): ?array
    {
        // `Spend this mana only to cast a creature spell.`: see maySpend().
        return $this->spendingOn(['do' => 'cast', 'object' => $this->objects[$id], 'options' => self::castOptions($options), 'mana' => self::castCost($this->objects[$id]->printed(), self::castOptions($options))], function () use ($seat, $id, $x, $options, $wardMana, $wardLife, $targets): ?array {
            $payment = $this->spellPayment($seat, $id, $x, $options, $wardMana, $wardLife, $targets, $this->costReserved($seat, $this->objects[$id], $this->castItems($seat, $this->objects[$id], self::castOptions($options), $x)));
            $card = $this->objects[$id]->printed();
            if ($payment === null || (self::castOptions($options)['faceDown']) || ($fits = $this->sacrificedToCast($seat, $card)) === null) {
                return $payment;
            }
            $fodder = array_map(fn (GameObject $o) => $o->id, array_filter($this->permanents($seat), $fits));
            if ($fodder === []) {
                return $this->orPayKeyword($card) !== null ? $payment : null;
            }
            $consumed = array_filter($payment['tap'], fn (int $source) => ($payment['ways'][$source] ?? $this->objects[$source]->definition()->manaAbility)['sacrifice'] ?? false);
            if (array_diff($fodder, $consumed) !== []) {
                return $payment;
            }
            // Mana cannot sacrifice the last land (or Treasure) needed for the additional cost.
            // Try reserving each of them; other legal mana sources may still pay.
            foreach ($fodder as $kept) {
                if (($payment = $this->spellPayment($seat, $id, $x, $options, $wardMana, $wardLife, $targets, [$kept])) !== null) {
                    return $payment;
                }
            }

            return null;
        });
    }

    private function spellPayment(int $seat, int $id, int $x, array $options, string $wardMana, int $wardLife, ?array $targets, array $without = []): ?array
    {
        $options = self::castOptions($options);
        $tax = $this->objects[$id]->zone === GameObject::COMMAND ? $this->commanderTax($id) : 0;
        // `A spell cast this way costs {2} more to cast.`
        $tax += self::isPermitted($options['exiled']) ? $this->dearerThisWay($seat, $id, $options['exiled']) : 0;
        // `You may cast CARDNAME as though it had flash if you pay {2} more to cast it.`: when it has to be.
        if (! $options['faceDown'] && $options['exiled'] === '' && ! $options['rebound'] && ! $this->objects[$id]->printed()->hasInstantSpeed() && ! $this->sorcerySpeed($seat)) {
            $tax += $this->flashFor($seat, $this->objects[$id]) ?? 0;
        }

        $card = $this->objects[$id]->printed();
        if ($options['grave'] === 'harmonize' && ($helper = $this->harmonizer($seat, $id)) !== null) {
            $tax -= $this->power($helper);
        }
        if ($options['alt'] === 'emerge' && ($fodder = $this->emergeFodder($seat, $id)) !== null) {
            $tax -= $fodder->battlefieldManaValue();
        }
        foreach ($options['alt'] === 'conditional' ? $card->keywords : [] as $keyword) {
            if (preg_match('/^conditional life (\d+)$/', $keyword, $m)) {
                $wardLife += (int) $m[1];
            }
        }
        // Affinity for artifacts (rule 702.41): {1} less for each artifact you control.
        if (! $options['faceDown'] && in_array('affinity for artifacts', $card->keywords, true)) {
            $tax -= count(array_filter($this->permanents($seat), fn (GameObject $o) => $o->definition()->is('Artifact')));
        }
        // `This spell costs {1} less to cast for each creature in your party.` (or artifact you control …)
        foreach ($options['faceDown'] ? [] : $card->keywords as $keyword) {
            if (str_starts_with($keyword, 'affinity for sub:')) {
                $tax -= count(array_filter($this->permanents($seat), fn (GameObject $o) => in_array(substr($keyword, 17), $o->definition()->subtypes, true)));
            }
            if (preg_match('/^affinity for (\{.+\})$/', $keyword, $m)) {
                $tax -= $this->countYours($seat, $m[1]);
            }
            if (preg_match('/^costs (\d+) less for each (.*[ {:].*)$/', $keyword, $m)) {
                $tax -= (int) $m[1] * $this->quantity($m[2], $this->objects[$id], $seat);
            }
            if (preg_match('/^costs (\d+) less for each (\w+)$/', $keyword, $m)) {
                // `for each creature sacrificed this way`: as many as are chosen for the cost.
                $tax -= (int) $m[1] * match ($m[2]) {
                    'x' => $x,
                    'kick' => $options['kicks'],
                    default => $this->costCount($seat, $id, $m[2]),
                };
            }
            if (preg_match('/^costs (\d+) less if you control (.+)$/', $keyword, $m)
                && array_filter($this->permanents($seat), fn (GameObject $o) => match ($m[2]) {
                    'legendary creature' => $this->isCreature($o) && $o->definition()->isLegendary(),
                    'artifact', 'enchantment' => $o->definition()->is(ucfirst($m[2])),
                    default => ($described = Selector::described($m[2])) !== null ? $this->selects($o, $described, $seat) : in_array($m[2], $o->definition()->subtypes, true) || in_array('changeling', $o->definition()->keywords, true) && $this->isCreature($o),
                }) !== []) {
                $tax -= (int) $m[1];
            }
            if (preg_match('/^costs (\d+) less when (.+)$/', $keyword, $m) && $this->conditionMet($m[2], $this->objects[$id], $seat)) {
                $tax -= (int) $m[1];
            }
            // `This spell costs {2} less to cast if it targets a tapped creature.`; before targets are chosen, if one could.
            if (preg_match('/^costs (\d+) less if it targets a tapped creature$/', $keyword, $m)) {
                $candidates = $targets === null ? $this->permanents() : array_filter(array_map(fn ($target) => $this->targetObject((string) $target), $targets));
                if (array_filter($candidates, fn (GameObject $o) => $o->tapped && $this->isCreature($o)) !== []) {
                    $tax -= (int) $m[1];
                }
            }
        }
        // `Instant and sorcery spells you cast cost {1} less to cast.`, and Thalia's `Noncreature spells cost {1} more to cast.`
        $more = $less = '';
        // Face down it is a creature spell without a color or a name.
        $spell = $options['faceDown'] ? CardDefinition::of($card->faceDownCard()) : $card;
        foreach ([$this->objects[$id], ...$this->rulers()] as $permanent) {
            // Its own, `CARDNAME costs {2} less to cast if …`, from wherever it is cast.
            $own = $permanent->id === $id;
            foreach ($own ? ($options['faceDown'] ? [] : $card->costReductions) : $permanent->definition()->costReductions as $reduction) {
                if (! $own && ! $this->gained($permanent, $reduction) || match ($reduction['who'] ?? 'yours') {
                    'self' => ! $own,
                    'yours' => $own || $permanent->controller !== $seat,
                    'opponents' => $own || $permanent->controller === $seat,
                    'worn' => $own || $permanent->enchantedPlayer !== $seat,
                    default => $own,
                } || isset($reduction['from']) && ! in_array($this->objects[$id]->zone, $reduction['from'], true) || isset($reduction['way']) && ! ($options[$reduction['way']] ?? $options['alt'] === $reduction['way']) || isset($reduction['nth']) && $this->castThisTurn($seat, $reduction['kind'], ($reduction['way'] ?? null) === 'kicked' ? 'cast_kicked' : 'cast') !== $reduction['nth'] - 1) {
                    continue;
                }
                $is = fn (string $kind): bool => match ($kind) {
                    'instant_sorcery' => $spell->is('Instant') || $spell->is('Sorcery'),
                    'creature' => $spell->isCreature(),
                    'noncreature' => ! $spell->isCreature(),
                    'artifact' => $spell->is('Artifact'),
                    'enchantment' => $spell->is('Enchantment'),
                    'any' => true,
                    default => Selector::described($kind) !== null ? ($options['faceDown'] ? Selector::fits(Selector::described($kind), fn (string $term) => $term === 'facedown' || Selector::cardTerm($spell, $term)) : $this->objectFits($this->objects[$id], $kind, null, $permanent))
                        : (str_starts_with($kind, 'color_') ? in_array(substr($kind, 6), $spell->colors, true)
                        : in_array(substr($kind, 8), $spell->subtypes, true)),
                };
                if ($is($reduction['kind']) || isset($reduction['orKind']) && $is($reduction['orKind'])) {
                    [$generic, $added, $taken] = $this->costChange($reduction, $seat, $permanent, $id, $targets);
                    $tax += $generic;
                    [$more, $less] = [$more.$added, $less.$taken];
                }
            }
        }
        $mana = self::castCost($card, $options);
        if ($options['alt'] === 'offering' && ($offered = $this->offered($seat, $this->objects[$id])) !== null) {
            $mana = self::withOffering($mana, $offered, $tax);
        }
        $cost = self::lessColored($mana, $less, $tax).$more.$this->spliceCost($options['splice']).$wardMana.($options['faceDown'] ? '' : $this->orPay($seat, $id, $card));
        // Strive (an ability word): more for each target beyond the first.
        if (isset($card->altCosts['strive']) && $targets !== null) {
            $cost .= str_repeat($card->altCosts['strive'], max(0, count(array_filter($targets, fn ($target) => $target !== '-')) - 1));
        }
        $least = $this->leastSpellCost();
        $convoke = ! $options['faceDown'] && in_array('convoke', $card->keywords, true);
        $improvise = ! $options['faceDown'] && in_array('improvise', $card->keywords, true);
        // Waterbend (TLA): that much generic mana can be paid by tapping artifacts and creatures; as few as it takes.
        if (! $options['faceDown'] && ($water = $card->altCosts['waterbend'] ?? (self::isKicked($options) && in_array('waterbend', $card->keywords, true) ? $card->kicker : null)) !== null) {
            $most = $water === '{X}' ? $x : (int) trim($water, '{}');
            $helpers = array_filter($this->permanents($seat), fn (GameObject $o) => ! $o->tapped && ! in_array($o->id, $without, true) && ($this->isCreature($o) || $o->definition()->is('Artifact')));
            usort($helpers, fn (GameObject $a, GameObject $b) => [$a->definition()->manaAbility !== null, $this->isCreature($a) ? $this->power($a) : -1] <=> [$b->definition()->manaAbility !== null, $this->isCreature($b) ? $this->power($b) : -1]);
            for ($n = 0; $n <= min($most, count($helpers)); $n++) {
                $tapped = array_map(fn (GameObject $o) => $o->id, array_slice($helpers, 0, $n));
                $payment = $this->payFor($seat, $cost, $wardLife, [...$without, ...$tapped], $x, $tax - $n, $convoke, $improvise, max(0, $least - $n));
                if ($payment !== null) {
                    return ['tap' => [...$payment['tap'], ...$tapped], 'ways' => $payment['ways'] + array_fill_keys($tapped, ['convoke' => true])] + $payment;
                }
            }

            return null;
        }
        // Delve (rule 702.66): cards exiled from your graveyard pay for generic mana, as many as can help.
        if (! $options['faceDown'] && in_array('delve', $card->keywords, true)) {
            $generic = max(0, (ManaCost::parse($cost)->payments($x)[0]['mana']['generic'] ?? 0) + $tax, $least);
            $cards = count(array_diff($this->players[$seat]->graveyard, [$id]));
            for ($delve = min($generic, $cards); $delve > 0; $delve--) {
                $payment = $this->payFor($seat, $cost, $wardLife, $without, $x, $tax - $delve, $convoke, $improvise, max(0, $least - $delve));
                if ($payment !== null) {
                    return $payment + ['delve' => $delve];
                }
            }
        }

        return $this->payFor($seat, $cost, $wardLife, $without, $x, $tax, $convoke, $improvise, $least);
    }

    /**
     * Pays a cost found by {@see payFor()}: sources are tapped, mana leaves
     * the pool, unused mana floats and life is paid. A painful mana ability,
     * such as a painland's colors, deals 1 damage to its controller.
     *
     * @param int   $seat
     * @param array $payment
     *
     * @return bool Whether mana damage suspended the action.
     */
    private function pay(int $seat, array $payment, ?array $after = null): bool
    {
        $pain = [];
        // What each source was used as: one of the ways its card makes mana, or the only one.
        $used = fn (int $source): array => $payment['ways'][$source] ?? $this->objects[$source]->definition()->manaAbility ?? [];
        $hurts = fn (int $source, string $type): int => (int) in_array($type, ($payment['ways'][$source] ?? $this->manaOf($this->objects[$source]) ?? [])['pain'] ?? [], true)
            + array_sum(array_map(fn (array $then) => $then[0] === 'damage' ? $then[1] : 0, $used($source)['then'] ?? []));
        // What is only tried out goes on to what else is paid.
        foreach ($this->asksWhatToGive ? [] : $payment['made'] ?? [] as $source => $type) {
            $object = $this->objects[$source];
            if (($damage = $hurts($source, $type)) > 0) {
                $pain[] = [$object, "p:{$seat}", $damage, false, $seat, $object->incarnation];
            }
        }
        $painBatch = $this->prepareDamageBatch($pain);
        if ($after === null && DamageBatch::fromArray($painBatch['batch'])->progress()['options'] !== []) {
            throw new GameException('Replacement ordering during painful mana payment is not supported; use other mana sources. No costs were paid.');
        }
        $player = $this->players[$seat];
        foreach ($payment['tap'] as $source) {
            $ability = $used($source);
            if (! ($ability['noTap'] ?? false)) {
                $this->objects[$source]->tapped = true;
            } elseif ($ability['once'] ?? false) {
                $this->objects[$source]->used[-1] = $this->turn;
            }
        }
        // `Whenever a player taps a land for mana, …`
        foreach ($payment['mana'] ?? [] as $source) {
            $this->tell('one:produced', $seat, $this->objects[$source]);
            $this->happens('activated for mana', $seat, $this->objects[$source]);
        }
        // A Treasure is sacrificed for its mana.
        foreach ($payment['tap'] as $source) {
            $ability = $used($source);
            if ($ability['sacrifice'] ?? false) {
                $this->sacrifice($this->objects[$source]);
            }
            // `{T}, Remove a charge counter from this artifact: Add …`.
            if (($kind = $ability['counter'] ?? null) !== null) {
                $this->takeOff($this->objects[$source], $kind, 1);
                if (($ability['last'] ?? false) && $this->objects[$source]->counter($kind) === 0) {
                    $this->sacrifice($this->objects[$source]);
                }
            }
            $this->usesEnergy($seat, $ability['energy'] ?? 0);
            if ($ability['stays'] ?? false) {
                $this->objects[$source]->frozen = true;
            }
            foreach ($ability['then'] ?? [] as [$what, $amount]) {
                if ($what !== 'damage') {
                    $this->gainLife($what === 'yours' ? $seat : $this->opponent($seat), $amount);
                }
            }
            [$kind, $base] = [$ability['withCounter'][0] ?? null, $this->objects[$source]->definition()->manaAbility['colors'] ?? []];
            if ($kind !== null && ! in_array($payment['made'][$source] ?? $base[0], $base, true)) {
                $this->takeOff($this->objects[$source], $kind, 1);
            }
            // `{T}, Tap an untapped creature you control: Add …`: the weakest creature without a mana ability.
            if (($ability['tapCreature'] ?? false) || (isset($ability['withCreature']) && ($payment['made'][$source] ?? 'C') !== 'C')) {
                $helpers = array_filter($this->permanents($seat), fn (GameObject $o) => $this->isCreature($o) && ! $o->tapped && $o->definition()->manaAbility === null);
                usort($helpers, fn (GameObject $a, GameObject $b) => $this->power($a) <=> $this->power($b));
                if ($helpers !== []) {
                    $helpers[0]->tapped = true;
                }
            }
        }
        foreach ($payment['pool'] as $type => $amount) {
            $player->manaPool->remove($type, $amount);
        }
        $player->manaPool->removeLimited($payment['limited'] ?? []);
        foreach ($payment['left'] ?? [] as $source => $types) {
            foreach ($types as $type => $amount) {
                $player->manaPool->addLimited((string) $type, $amount, $source, $used($source)['only'] ?? null, $used($source)['riders'] ?? []);
            }
        }
        foreach ($payment['float'] as $type => $amount) {
            $player->manaPool->add($type, $amount);
        }
        // Expend: `Whenever you expend 4, …` as the fourth total mana this turn is spent.
        if (($count = (int) ($payment['count'] ?? 0)) > 0) {
            $before = $player->expendedTurn === $this->turn ? $player->expended : 0;
            [$player->expended, $player->expendedTurn] = [$before + $count, $this->turn];
            foreach ($this->watchers($seat) as $permanent) {
                for ($n = $before + 1; $n <= $before + $count; $n++) {
                    $this->trigger($permanent, "expend_{$n}", $seat);
                }
            }
        }
        if ($payment['life'] > 0 && ! $this->payLifeByExile($seat, $payment['life'])) {
            $player->life -= $payment['life'];
            $this->lostLife($seat, $payment['life']);
            $this->checkZeroLifeReplacement($seat);
            $this->tell('did:paid', $seat, null, ['amount' => $payment['life']]);
        }
        foreach ($payment['made'] ?? [] as $source => $type) {
            $object = $this->objects[$source];
            if (($damage = $hurts($source, $type)) > 0) {
                // Painful-mana damage is committed once, from its mana-ability source incarnation.
                $this->note("{$object->name()} deals {$damage} damage to {$player->name} for {{$type}}.", $seat);
            }
        }
        $this->pendingDamage = $this->prepareDamageBatch($pain);
        if (DamageBatch::fromArray($this->pendingDamage['batch'])->progress()['options'] !== []) {
            if (($after['kind'] ?? null) !== 'resolution') {
                $this->pendingDamage['completion'] = 'payment';
                $this->pendingDamage['after'] = $after;
            }
        }

        $pending = $this->continueDamageBatch();
        if ($pending && ($this->pendingDamage['completion'] ?? null) === 'payment') {
            $this->sealDamageChoice();
        }

        return $pending;
    }

    /**
     * What ward makes a player pay to target permanents an opponent controls.
     *
     * @param string[] $targets
     * @param int      $seat
     * @param bool     $spell   Whether a spell targets them: only spells pay a targeting tax.
     *
     * @return array{0: string, 1: int} Mana, and life.
     */
    private function wardCost(array $targets, int $seat, bool $spell = true): array
    {
        if ($this->wardExecutionEnabled) {
            [$mana, $life] = ['', 0];
            foreach ($spell ? array_unique($targets) : [] as $target) {
                $object = $this->targetObject($target);
                if ($object !== null && $object->zone === GameObject::BATTLEFIELD && $object->controller !== $seat) {
                    foreach ($object->definition()->targetingTaxes as $tax) {
                        $mana .= $tax['mana'] ?? '';
                        $life += $tax['life'] ?? 0;
                    }
                }
            }

            return [$mana, $life, 0];
        }
        $mana = '';
        $life = $discard = 0;
        foreach ($targets as $target) {
            $object = $this->targetObject($target);
            if ($object === null || $object->zone !== GameObject::BATTLEFIELD || $object->controller === $seat || $this->wardSleeps($object) || ($ward = $object->definition()->ward ?? $this->grantedWard($object)) === null || (($ward['tax'] ?? false) && ! $spell)) {
                continue;
            }
            $mana .= $ward['mana'] ?? '';
            $life += $ward['life'] ?? 0;
            $discard += $ward['discard'] ?? 0;
        }

        return [$mana, $life, $discard];
    }

    /**
     * Ward a permanent has from another one: `Creatures you control have ward {1}.`
     *
     * @param GameObject $object
     *
     * @return array{mana: string}|null
     */
    private function grantedWard(GameObject $object): ?array
    {
        foreach ($this->keywords($object) as $keyword) {
            if (preg_match('/^ward (\{\d+\})$/', $keyword, $match)) {
                return ['mana' => $match[1]];
            }
        }

        return null;
    }

    /**
     * Casts a spell (rule 601.2): it moves to the stack with its modes, X
     * and targets, and its cost is paid from floating mana and by tapping
     * mana sources, with ward's for opponents' permanents it targets on
     * top. The caster keeps priority.
     *
     * @param int          $seat
     * @param int          $id      A card in their hand, or their graveyard with flashback.
     * @param int          $x       The value of X, for costs with {X}.
     * @param string[]     $targets One per target the spell needs: `p:{seat}`, `o:{objectId}` or `s:{stackId}`.
     * @param string|array $how     How it is cast; see {@see plays()}.
     *
     * @return array|null The original committed entry, even if copies are appended later; null while paid mana damage suspends commitment.
     */
    public function cast(int $seat, int $id, int $x = 0, array $targets = [], string|array $how = ''): ?array
    {
        $this->expect($seat, 'priority');
        $this->endowCards();

        return $this->castInternal($seat, $id, $x, $targets, $how, null);
    }

    private function castMadness(int $seat, int $id, int $x, array $targets, array $choice): ?array
    {
        return $this->castInternal($seat, $id, $x, $targets, 'md', $choice);
    }

    private function castInternal(int $seat, int $id, int $x, array $targets, string|array $how, ?array $madnessChoice): ?array
    {
        $options = self::castOptions($how);
        $object = $this->objects[$id] ?? null;
        if ($object !== null && $object->face === null && isset($object->printed()->faces[$options['face']])) {
            // What it is cast as, from now on; unless it can't be.
            $object->face = $options['face'];
            try {
                return $this->castInternal($seat, $id, $x, $targets, $how, $madnessChoice);
            } catch (GameException $refused) {
                $object->face = $object->zone === GameObject::STACK ? $object->face : null;

                throw $refused;
            }
        }
        if (($reason = $this->whyNotCast($seat, $id, $options, $madnessChoice)) !== null) {
            throw new GameException($reason);
        }
        $object = $this->objects[$id];
        $card = $object->printed();
        // `As an additional cost to cast CARDNAME, you may reveal a Dragon card from your hand.` (CR 601.2b / 603.5):
        // optional in RULES_STRICT (or when explicitly declined with `reveal => false` / `no_reveal`), auto-revealed in RULES_CLASSIC.
        $wantsReveal = $options['reveal'] === 'yes'
            || ($options['reveal'] === '' && (! $this->isStrictCr() || $options['kicked']));
        $revealed = ! $wantsReveal || $options['faceDown'] || $card->targetKinds($options['modes'], true) !== $card->targetKinds($options['modes'], false) ? null : $this->revealed($seat, $id, $card);
        if ($revealed !== null || in_array($options['alt'], ['surge', 'spectacle', 'cleave', 'mastery'], true)) {
            $options['kicked'] = true;
        }
        $xCount = max(ManaCost::parse(self::castCost($card, $options))->xCount, self::castLeavesX($card, $options) ? 1 : 0);
        if ($x < 0 || ($x > 0 && $xCount === 0)) {
            throw new GameException("{$card->name} has no X to choose.");
        }
        if ($xCount > 0 && ($x < self::leastXToCast($card, $options['flashback']) || $x > $this->mostXToCast($seat, $this->objects[$id]))) {
            throw new GameException("X can't be {$x} for {$card->name}.");
        }

        $kinds = self::castTargetKinds($card, $options, $this, $x, $seat, $object);
        $targets = array_values($targets);
        $effects = $options['faceDown'] || $options['bestowed'] || $options['alt'] === 'mutate' || $card->aura !== null ? []
            : self::forX([...$card->spellEffects($options['modes'], $options['kicked']), ...$this->splicedEffects($options['splice'])], $x, self::forEachKick($options, $this, $seat, $object, $card));
        $this->checkTargets($kinds, $targets, $seat, $card->name, $object, $effects);
        $targets = array_map(fn (string $target) => $this->pinTarget($target), $targets);
        $observation = $this->prepareWardObservation($targets, $seat);
        $execution = $this->prepareWardExecution($targets, $seat);

        $this->chooseHowToCast($seat, $object, $x, $options, $targets);
        [$wardMana, $wardLife, $wardDiscard] = $this->wardCost($targets, $seat);
        if ($wardDiscard > count($this->players[$seat]->hand) - (in_array($id, $this->players[$seat]->hand, true) ? 1 : 0)) {
            throw new GameException('You need a card in your hand to discard for ward.');
        }
        if ($xCount > 0 && ($items = $this->castItems($seat, $object, $options, $x)) !== [] && $this->costPlan($seat, $object, $items) === null) {
            throw new GameException('You cannot '.self::sayItems($items).'.');
        }
        $payment = $this->paymentFor($seat, $id, $x, $options, $wardMana, $wardLife, $targets);
        if ($payment === null) {
            $cost = ManaCost::parse(self::castCost($card, $options).$this->spliceCost($options['splice']));
            throw new GameException("You cannot pay {$cost}".($xCount > 0 ? " with X = {$x}" : '').($wardMana !== '' || $wardLife > 0 ? ' and ward' : '').'.');
        }
        $after = ['kind' => $madnessChoice === null ? 'cast' : 'madness_cast', 'seat' => $seat, 'object' => $id, 'incarnation' => $object->incarnation,
            'x' => $x, 'targets' => $targets, 'options' => $options, 'payment' => $payment,
            'revealed' => $revealed?->id, 'wardDiscard' => $wardDiscard, 'wardLife' => $wardLife, 'xCount' => $xCount]
            + ($execution === null ? [] : ['wardExecution' => $execution]);
        if ($madnessChoice !== null) {
            $after['madnessChoice'] = $madnessChoice;
            $this->validatePaidAction($after);
            $this->pendingChoice = null;
        }
        if ($this->pay($seat, $payment, $after)) {
            $this->pendingPaidWardObservation = $observation;

            return null;
        }

        if ($madnessChoice !== null) {
            $committed = $this->finishMadnessCast($after, $observation);
            $this->settle();

            return $committed;
        }

        return $this->finishPaidCast($after, $observation);
    }

    /**
     * `sacrifice a creature or pay {3}{B}`: asks which of them, when both can be paid.
     *
     * @param int        $seat
     * @param GameObject $spell
     * @param int        $x
     * @param array      $options
     * @param string[]   $targets
     *
     * @return void
     */
    private function chooseHowToCast(int $seat, GameObject $spell, int $x, array $options, array $targets): void
    {
        $card = $spell->printed();
        if (! $this->asksWhatToGive || $options['faceDown'] || ($mana = $this->orPayKeyword($card)) === null || $this->paysManaInstead()
            || preg_grep('/^reveal or pay /', $card->keywords) !== [] || $this->orPay($seat, $spell->id, $card) !== '') {
            return;
        }
        [$wardMana, $wardLife] = $this->wardCost($targets, $seat);
        $asked = $this->gives;
        $this->gives['picks'][] = self::MANA_INSTEAD;
        $can = $this->paymentFor($seat, $spell->id, $x, $options, $wardMana, $wardLife, $targets) !== null;
        $this->gives = $asked;
        if ($can) {
            $this->gather(fn () => $this->chosenWay($seat, 'cast', ['cost' => $this->sayAdditionalCost($card), 'mana' => "pay {$mana}"]));
        }
    }

    /** `sacrifice a creature`, of a card that says `sacrifice a creature or pay {3}{B}`. */
    private function sayAdditionalCost(CardDefinition $card): string
    {
        return preg_match('/^As an additional cost to cast .+?, (.+) or pay (?:\{[^}]+\})+\.?$/m', (string) ($card->card['text'] ?? ''), $said) === 1 ? $said[1] : 'pay the other cost';
    }

    /** Completes a cast after mana damage; the mana payment is never replayed. */
    private function finishPaidCast(array $after, ?array $observation = null): array
    {
        ['seat' => $seat, 'object' => $id, 'x' => $x, 'targets' => $targets, 'options' => $options,
            'payment' => $payment, 'wardDiscard' => $wardDiscard, 'wardLife' => $wardLife, 'xCount' => $xCount] = $after;
        $object = $this->objects[$id];
        $card = $object->printed();
        $revealed = $after['revealed'] === null ? null : $this->objects[$after['revealed']];
        // Sunburst (rule 702.44): how many colors of mana were spent.
        $colorsSpent = count(array_intersect(['W', 'U', 'B', 'R', 'G'], [...array_values($payment['made'] ?? []), ...array_keys(array_filter($payment['pool'] ?? []))]));
        $this->startPaying($object);
        if ($revealed !== null) {
            // `damage equal to the power of that card or creature`
            $this->happens('revealed', $seat, $revealed);
        }
        if (($payment['delve'] ?? 0) > 0) {
            $delved = array_slice($this->chosen($seat, array_diff($this->players[$seat]->graveyard, [$id]), $payment['delve'], 'exile'), 0, $payment['delve']);
            foreach ($delved as $delvedId) {
                $this->moveTo($this->objects[$delvedId], GameObject::EXILE);
            }
            $this->log("{$this->players[$seat]->name} exiles {$payment['delve']} card".($payment['delve'] === 1 ? '' : 's').' from their graveyard (delve).');
        }

        $this->payGraveyardCost($seat, $id, $options);
        if ($options['evidence'] && ($evidence = $this->evidence($seat, $id, (int) $card->altCosts['evidence'])) !== null) {
            foreach ($evidence as $exiled) {
                $this->moveTo($this->objects[$exiled], GameObject::EXILE);
            }
            $this->log("{$this->players[$seat]->name} collects evidence, exiling ".count($evidence).' card'.(count($evidence) === 1 ? '' : 's').' from their graveyard.');
            $this->tell('did:evidence', $seat);
        }
        if ($options['bargained'] && ($fodder = $this->bargainFodder($seat)) !== null) {
            $this->log("{$this->players[$seat]->name} sacrifices {$fodder->name()} to bargain.");
            $this->sacrifice($fodder);
        }
        if (($options['entwined'] || $options['team']) && isset($card->altCosts['teamwork']) && ($team = $this->teamworkFodder($seat, (int) $card->altCosts['teamwork'])) !== null) {
            foreach ($team as $member) {
                $member->tapped = true;
            }
            $this->log("{$this->players[$seat]->name} taps ".implode(' and ', array_map(fn (GameObject $o) => $o->name(), $team)).' (teamwork).');
        }
        $conspirators = $options['conspire'] ? $this->conspirators($seat, $card, $id) : null;
        foreach ($conspirators ?? [] as $conspirator) {
            $conspirator->tapped = true;
        }
        if ($conspirators !== null) {
            $this->log("{$this->players[$seat]->name} taps ".implode(' and ', array_map(fn (GameObject $o) => $o->name(), $conspirators)).' (conspire).');
        }
        if ($options['alt'] === 'webslinging' && ($slinger = $this->webslinger($seat, $id)) !== null) {
            $this->log("{$this->players[$seat]->name} returns {$slinger->name()} to their hand (web-slinging).");
            // `… where X is the mana value of the returned creature`
            $this->happened[] = ["slung by {$id}", $seat, $slinger->battlefieldManaValue(), ''];
            $this->moveTo($slinger, GameObject::HAND);
        }
        if ($options['alt'] === 'conditional' && ($fodder = $this->pitchFodder($seat, $id, $card)) !== null) {
            $exiled = $fodder->zone === GameObject::HAND;
            $this->log("{$this->players[$seat]->name} ".($exiled ? 'exiles' : 'sacrifices')." {$fodder->name()} to cast {$card->name}.");
            $exiled ? $this->moveTo($fodder, GameObject::EXILE) : $this->sacrifice($fodder);
        }
        if ($options['alt'] === 'emerge' && ($fodder = $this->emergeFodder($seat, $id)) !== null) {
            $this->log("{$this->players[$seat]->name} sacrifices {$fodder->name()} to emerge.");
            $this->sacrifice($fodder, ['emerge']);
        }
        if ($options['alt'] === 'offering' && ($fodder = $this->offered($seat, $this->objects[$id])) !== null) {
            $this->log("{$this->players[$seat]->name} offers {$fodder->name()}.");
            $this->sacrifice($fodder);
        }
        $casualty = $options['casualty'] ? $this->casualtyFodder($seat, self::casualty($card)) : null;
        if ($casualty !== null) {
            $this->log("{$this->players[$seat]->name} sacrifices {$casualty->name()} (casualty).");
            $this->sacrifice($casualty);
        }
        if ($options['alt'] === 'sneak') {
            $unblocked = $this->unblockedAttackers($seat);
            usort($unblocked, fn (GameObject $a, GameObject $b) => $this->power($a) <=> $this->power($b));
            $unblocked = $this->chosen($seat, $unblocked, 1, 'return');
            $this->log("{$this->players[$seat]->name} returns {$unblocked[0]->name()} to hand (sneak).");
            $this->moveTo($unblocked[0], GameObject::HAND);
        }
        // Ward—Discard a card: the cheapest other cards in hand.
        $this->discardCheapest($seat, $wardDiscard, $id);

        $player = $this->players[$seat];
        // Cast triggers need the actual origin, not the zone after moving or the payment method.
        $castFrom = $object->zone;
        $fromCommand = $castFrom === GameObject::COMMAND;
        $fromHand = $object->zone === GameObject::HAND;
        if ($fromCommand) {
            $tax = $this->commanderTax($id);
            $this->commanders[$id]++;
        }
        $orPaid = ! $options['faceDown'] && $this->orPay($seat, $id, $card) !== '';
        $items = $this->castItems($seat, $object, $options, $x);
        $rule = self::isPermitted($options['exiled']) ? $this->usePermission($seat, $id, $options['exiled']) : null;
        $this->removeFromZone($object);
        $this->castLinked = self::linkedAs($object);
        $before = $object->incarnation;
        $endowed = $object->endowed();
        $object->moveTo(GameObject::STACK);
        $object->endow($endowed);
        $this->keepLinked($object, $before);
        $this->exiler = [$object->id, $object->incarnation];
        $object->controller = $seat;
        $object->faceDown = $options['faceDown'];
        $object->transformed = $options['grave'] === 'disturb';
        $object->face = ($options['face'] ?? '') === '' ? null : $options['face'];
        $object->spent = (string) ($payment['spent'] ?? '');
        // `each creature that convoked it`; see CombatText::facing().
        foreach ($payment['convoked'] ?? [] as $helper) {
            $this->happens("convoked {$object->id}", $seat, $this->objects[$helper]);
        }
        $object->kicks = $options['kicked'] ? max(1, (int) $options['kicks']) : 0;
        $object->castX = $x;
        // How it was cast is asked as a spell resolves, too.
        $object->castAs = $castAs = implode(' ', array_filter([$castFrom, $options['alt'], $options['exiled'], $options['grave'], $options['flashback'] ? 'flashback' : '', $options['kicks'] > 1 ? "kicked{$options['kicks']}" : '', ($options['team'] ?? false) ? 'team' : '', $rule['tapped'] ?? false ? 'tapped' : '',
            $this->active === $seat && in_array($this->step, [Step::PrecombatMain, Step::PostcombatMain], true) ? 'main' : '', ($rule['lasts'] ?? null) === self::WHILE_PREPARED ? 'prepared' : '', ...$this->hadAsCast($seat, $object)]));
        if ($items !== []) {
            $this->sacrificedOne = $this->payItems($seat, $object, $items, $card->name);
        }
        if (! $options['faceDown'] && $card->additionalCost !== null && $card->additionalCost !== 'items' && ! $orPaid) {
            $this->payAdditionalCost($seat, $card);
        }
        $sacrificed = $this->sacrificedOne;
        $this->sacrificedOne = null;
        $this->gathered();
        $this->stack[] = $committed = [
            'id' => $this->nextStackId++,
            'object' => $object->id,
            'incarnation' => $object->incarnation,
            'controller' => $seat,
            'x' => $x,
            'targets' => $targets,
        ] + (array_filter($card->spellEffects($options['modes'], $options['kicked']), fn (array $e) => isset($e['targets']) && $e['targets'] !== '1 + kicked') !== [] ? ['targetCount' => count($targets)] : []) + array_filter(['modes' => $options['modes'], 'kicked' => $options['kicked'], 'flashback' => $options['flashback'] || in_array($options['grave'], ['escape', 'jumpstart', 'harmonize'], true) || ($rule['after'] ?? null) === 'exile' || ($rule['after'] ?? null) === 'exile spells' && ! $card->isPermanentCard(), 'escaped' => $options['grave'] === 'escape', 'disturbed' => $options['grave'] === 'disturb', 'faceDown' => $options['faceDown'], 'fromHand' => $fromHand, 'bestowed' => $options['bestowed'], 'alt' => $options['exiled'] === 'suspended' || ($rule['hasty'] ?? false) ? 'suspend' : $options['alt'], 'buyback' => $options['buyback'], 'kicks' => $options['kicks'] > 1 ? $options['kicks'] : 0,
            'sunburst' => in_array('sunburst', $card->keywords, true) && ! $options['faceDown'] ? $colorsSpent : 0,
            'spent' => $object->spent,
            'castAs' => $castAs,
            'sacrificed' => $sacrificed,
            'exiled' => $this->donePaying($object),
            'paid' => $this->paidDeeds(),
            // Compleated (rule 702.150): life paid for Phyrexian mana.
            'compleated' => in_array('compleated', $card->keywords, true) ? $payment['life'] - $wardLife : 0,
            // Splice onto Arcane: the spliced cards' effects, copied as it is cast (rule 702.47b).
            'spliced' => $this->splicedEffects($options['splice']),
            // `If that mana is spent on a creature spell, it gains haste.`; `…, and that spell can't be countered.`
            'riders' => array_values(array_unique([...($payment['riders'] ?? []), ...array_map(fn (array $kind) => "with {$kind[0]} {$kind[1]}", $rule['enters'] ?? []), ...array_map(fn (string $keyword) => "has {$keyword}", $rule['gains'] ?? []), ...(isset($rule['becomes']) ? ['has '.TextParser::BECOMES.json_encode(['adds' => true, 'subtypes' => [$rule['becomes']]], JSON_THROW_ON_ERROR)] : []), ...(($rule['after'] ?? null) === 'bottom' ? ['then bottom'] : [])]))]);
        $this->commitWardObservation($observation, $committed);
        $this->commitWardExecution($after['wardExecution'] ?? null, $committed);
        $this->emit(GameEvent::STACK_PUSHED, [
            'stackId' => $committed['id'],
            'objectId' => $object->id,
            'controller' => $seat,
            'kind' => 'spell',
            'label' => $options['faceDown'] ? 'Face-down spell' : $object->name(),
            'targets' => $targets,
            'x' => $x,
        ]);
        $this->copiedByMana($committed);
        if ($options['alt'] === 'warp') {
            $this->warpedTurn = $this->turn;
        }
        $this->endowedNext($seat, $object);
        $this->passes = 0;

        $named = array_map(fn (string $target) => $this->describeTarget($target), $targets);
        $ways = array_filter([
            $fromCommand ? 'from the command zone'.($tax > 0 ? " (tax {{$tax}})" : '') : '',
            $options['flashback'] ? 'with flashback' : '',
            $options['grave'] !== '' ? "from the graveyard ({$options['grave']})" : '',
            $options['bargained'] ? 'bargained' : '',
            $options['evidence'] ? 'collecting evidence' : '',
            $options['team'] ? 'using teamwork' : '',
            $options['gifted'] ? 'with the gift promised' : '',
            $options['rebound'] ? 'from exile with rebound' : '',
            $options['bestowed'] ? 'bestowed' : '',
            $options['alt'] !== '' ? "for its {$options['alt']} cost" : '',
            $rule !== null ? 'from '.($castFrom === GameObject::LIBRARY ? 'the top of their library' : ($castFrom === GameObject::GRAVEYARD ? ($object->owner === $seat ? 'their graveyard' : "{$this->players[$object->owner]->name}'s graveyard") : 'exile')).(($rule['free'] ?? false) ? ' without paying its mana cost' : '')
                : ($options['exiled'] !== '' ? "from exile ({$options['exiled']})" : ''),
            $options['kicked'] && $revealed !== null ? "revealing {$revealed->name()}" : ($options['kicked'] && ! in_array($options['alt'], ['surge', 'spectacle', 'cleave', 'mastery'], true) ? 'kicked' : ''),
            $options['buyback'] ? 'with buyback' : '',
            $options['faceDown'] ? 'face down' : '',
            $options['splice'] === [] ? '' : 'splicing '.implode(' and ', array_map(fn (int $splicer) => $this->objects[$splicer]->name(), $options['splice'])).' onto it',
            $options['modes'] === [] ? '' : 'choosing '.implode(' and ', array_map(fn (int $mode) => '"'.rtrim(str_replace('CARDNAME', $card->name, $card->modes[$mode]['text']), '.').'"', $options['modes'])),
            $xCount > 0 ? "(X = {$x})" : '',
        ]);
        $this->log(
            "{$player->name} casts {$object->name()}".($ways === [] ? '' : ' '.implode(' ', $ways)).($named === [] ? '' : ' targeting '.implode(', ', $named)).'.',
            $seat,
            $object->name().($options['kicked'] ? ' kicked' : '').($options['flashback'] ? ' fb' : '').($options['modes'] === [] ? '' : ' m'.implode('+', array_map(fn (int $mode) => $mode + 1, $options['modes']))).($xCount > 0 ? " X={$x}" : '').self::targetNotation($named),
        );
        if ($casualty !== null) {
            $this->copySpell(end($this->stack), $seat, 'casualty');
        }
        if ($conspirators !== null) {
            $this->copySpell(end($this->stack), $seat, 'conspire');
        }
        if ($options['modes'] !== []) {
            $this->facesDilemma($seat, $object);
        }
        $this->whileCaused($committed, function () use ($seat, $object, $castFrom, $committed, $options): void {
            $this->castTriggers($seat, $object, $castFrom);
            $this->targetedTriggers($this->theirsToChoose($committed), $seat, true, $object);
            $card = $object->definition();
            if (! $options['faceDown'] && (isset($card->altCosts['waterbend']) || self::isKicked($options) && in_array('waterbend', $card->keywords, true))) {
                $this->bends('water', $seat);
            }
        });
        if ($after['kind'] !== 'madness_cast') {
            $this->settle();
        }

        return $committed;
    }

    /**
     * `When this creature becomes the target of a spell or ability, …`, and
     * the versions for an opponent's spell or ability.
     *
     * @param string[] $targets
     * @param int      $seat    Who controls the spell or ability.
     * @param bool            $spell   A spell, not an ability: `When CARDNAME becomes the target of a spell, …`.
     * @param GameObject|null $card    That spell: `Whenever CARDNAME becomes the target of an Aura spell, …`.
     * @param bool            $crimes  Whether this can be a crime; copying something is not.
     *
     * @return void
     */
    private function targetedTriggers(array $targets, int $seat, bool $spell = false, ?GameObject $card = null, bool $crimes = true): void
    {
        // Committing a crime (rule 700.13): targeting an opponent, or their spell, permanent or card in a graveyard.
        $crime = false;
        foreach ($crimes ? array_unique($targets) : [] as $target) {
            $object = str_starts_with($target, 'o:') ? $this->targetObject($target) : null;
            $crime = $crime || str_starts_with($target, 'p:') && (int) substr($target, 2) !== $seat
                || $object !== null && ($object->zone === GameObject::GRAVEYARD ? $object->owner : $object->controller) !== $seat;
            foreach (str_starts_with($target, 's:') ? $this->stack : [] as $item) {
                $crime = $crime || "s:{$item['id']}" === $target && $item['controller'] !== $seat;
            }
        }
        if ($crime) {
            $this->players[$seat]->crimeTurn = $this->turn;
        }
        foreach ($crime ? $this->watchers($seat) : [] as $permanent) {
            $this->trigger($permanent, 'you_commit_crime', $seat);
        }
        // `Whenever you and/or at least one permanent you control become the target …`: once for each player.
        $aimed = array_map(fn (string $target): ?int => str_starts_with($target, 'p:') ? (int) substr($target, 2)
            : (str_starts_with($target, 'o:') && ($object = $this->targetObject($target))?->zone === GameObject::BATTLEFIELD ? $object->controller : null), array_values($targets));
        foreach (array_unique(array_filter($aimed, is_int(...))) as $one) {
            $this->tell('did:aimed', $one, null, ['whose' => $seat, 'how' => [$spell ? 'spell' : 'ability']]);
        }
        foreach (array_unique($targets) as $target) {
            $object = str_starts_with($target, 'o:') ? $this->targetObject($target) : null;
            $by = [...($spell ? ['spell'] : ['ability']), ...array_filter(['instant', 'sorcery'], fn (string $type) => $card?->definition()->is(ucfirst($type)) ?? false),
                ...($card !== null && in_array('Aura', $card->definition()->subtypes, true) ? ['aura'] : []),
                ...($spell || ! isset($this->objects[$this->causing['object'] ?? -1]) ? [] : ['of '.$this->objects[$this->causing['object']]->name()])];
            if (str_starts_with($target, 'p:')) {
                $this->tell('did:targeted', (int) substr($target, 2), null, ['whose' => $seat, 'how' => $by]);
            }
            if ($object !== null && $object->zone === GameObject::BATTLEFIELD) {
                $this->tell('one:targeted', $object->controller, $object, ['whose' => $seat, 'how' => $by]);
                $this->trigger($object, 'targeted', $object->controller);
                if ($spell) {
                    $this->trigger($object, 'targeted_by_spell', $object->controller);
                }
                if ($card !== null && in_array('Aura', $card->definition()->subtypes, true)) {
                    $this->trigger($object, 'targeted_by_aura_spell', $object->controller);
                }
                foreach ($this->watchers($object->controller) as $permanent) {
                    $this->trigger($permanent, 'yours_targeted', $object->controller, null, $object->id);
                }
                // `Whenever CARDNAME (a creature you control) becomes the target of a spell or ability you control, …`
                if ($object->controller === $seat) {
                    $this->trigger($object, 'targeted_by_you', $seat);
                    foreach ($this->watchers($seat) as $permanent) {
                        $this->trigger($permanent, 'yours_targeted_by_you', $seat, null, $object->id);
                    }
                }
                // `Whenever CARDNAME (a creature you control) becomes the target of a spell or ability an opponent controls, …`
                if ($object->controller !== $seat) {
                    $this->trigger($object, 'targeted_by_opponent', $object->controller);
                    foreach ($this->watchers($object->controller) as $permanent) {
                        $this->trigger($permanent, 'yours_targeted_by_opponent', $object->controller, null, $object->id);
                    }
                }
            }
        }
    }

    /**
     * Why a card can't be cast from a graveyard with escape, jump-start or retrace.
     *
     * @param int    $seat
     * @param int    $id
     * @param string $grave
     *
     * @return string|null
     */
    private function whyNotFromGraveyard(int $seat, int $id, string $grave): ?string
    {
        $card = $this->objects[$id]->printed();
        $hand = $this->players[$seat]->hand;

        return match ($grave) {
            'escape' => ! isset($card->altCosts['escape']) ? "{$card->name} has no escape."
                : (count($this->players[$seat]->graveyard) - 1 < self::escapeExile($card) ? 'Not enough other cards in your graveyard to escape.' : null),
            'jumpstart' => ! in_array('jump-start', $card->keywords, true) ? "{$card->name} has no jump-start." : ($hand === [] ? 'Jump-start needs a card to discard.' : null),
            'disturb' => ! isset($card->altCosts['disturb']) || $card->back === null || $card->back->isAura() ? "{$card->name} can't be cast with disturb." : null,
            'harmonize' => ! isset($card->altCosts['harmonize']) ? "{$card->name} has no harmonize." : null,
            'mayhem' => ! isset($card->altCosts['mayhem']) ? "{$card->name} has no mayhem."
                : ($this->objects[$id]->exiledBy !== 'discarded' || $this->objects[$id]->exiledOn !== $this->turn ? 'Mayhem needs you to have discarded it this turn.' : null),
            'retrace' => ! in_array('retrace', $card->keywords, true) ? "{$card->name} has no retrace."
                : (array_filter($hand, fn (int $card) => $this->objects[$card]->printed()->isLand()) === [] ? 'Retrace needs a land card to discard.' : null),
            default => null,
        };
    }

    private static function escapeExile(CardDefinition $card): int
    {
        foreach ($card->keywords as $keyword) {
            if (preg_match('/^escape (\d+)$/', $keyword, $m)) {
                return (int) $m[1];
            }
        }

        return 0;
    }

    /**
     * Escape exiles the oldest other cards in the graveyard; jump-start discards
     * the cheapest card, retrace a land card.
     *
     * @param int   $seat
     * @param int   $id
     * @param array $options
     *
     * @return void
     */
    private function payGraveyardCost(int $seat, int $id, array $options): void
    {
        $player = $this->players[$seat];
        if ($options['grave'] === 'escape') {
            $exiled = array_slice($this->chosen($seat, array_diff($player->graveyard, [$id]), $many = self::escapeExile($this->objects[$id]->printed()), 'exile'), 0, $many);
            foreach ($exiled as $other) {
                $this->moveTo($this->objects[$other], GameObject::EXILE);
            }
            if ($exiled !== []) {
                $this->log("{$player->name} exiles ".count($exiled).' other cards from their graveyard (escape).');
            }
        } elseif ($options['grave'] === 'jumpstart') {
            $hand = $player->hand;
            usort($hand, fn (int $a, int $b) => $this->objects[$a]->definition()->cost->manaValue() <=> $this->objects[$b]->definition()->cost->manaValue());
            $this->discardCards($seat, [$this->chosen($seat, $hand, 1, 'discard')[0]]);
        } elseif ($options['grave'] === 'retrace') {
            $lands = array_values(array_filter($player->hand, fn (int $card) => $this->objects[$card]->printed()->isLand()));
            $this->discardCards($seat, [$this->chosen($seat, $lands, 1, 'discard')[0]]);
        } elseif ($options['grave'] === 'harmonize' && ($helper = $this->harmonizer($seat, $id)) !== null
            && (ManaCost::parse($this->objects[$id]->printed()->altCosts['harmonize'])->payments(0)[0]['mana']['generic'] ?? 0) > 0) {
            $helper->tapped = true;
            $this->log("{$player->name} taps {$helper->name()} to harmonize.");
        }
    }

    /**
     * Harmonize's creature: the untapped one with the most power and no mana ability, tapped for its power off the generic cost.
     *
     * @param int $seat
     * @param int $id   The spell, which isn't on the battlefield.
     *
     * @return GameObject|null
     */
    private function harmonizer(int $seat, int $id): ?GameObject
    {
        $creatures = array_filter($this->permanents($seat), fn (GameObject $o) => $o->id !== $id && $this->isCreature($o) && ! $o->tapped && $o->definition()->manaAbility === null && $this->power($o) > 0);
        usort($creatures, fn (GameObject $a, GameObject $b) => $this->power($b) <=> $this->power($a));

        return $this->chosen($seat, $creatures, 1, 'tap')[0] ?? null;
    }

    /**
     * A pitch spell's cost: the cheapest card of its color in hand to exile,
     * or the weakest nontoken creature of its color to sacrifice.
     *
     * @param int            $seat
     * @param int            $id   The spell.
     * @param CardDefinition $card
     *
     * @return GameObject|null
     */
    private function pitchFodder(int $seat, int $id, CardDefinition $card): ?GameObject
    {
        foreach ($card->keywords as $keyword) {
            if (preg_match('/^conditional exile ([WUBRG])$/', $keyword, $m)) {
                $cards = array_values(array_filter(array_map(fn (int $other) => $this->objects[$other], $this->players[$seat]->hand), fn (GameObject $o) => $o->id !== $id && in_array($m[1], $o->definition()->colors, true)));
                usort($cards, fn (GameObject $a, GameObject $b) => $a->definition()->cost->manaValue() <=> $b->definition()->cost->manaValue());

                return $this->chosen($seat, $cards, 1, 'exile')[0] ?? null;
            }
            if (preg_match('/^conditional sacrifice ([WUBRG])$/', $keyword, $m)) {
                return $this->weakest($seat, fn (GameObject $o) => $this->isCreature($o) && ! $o->definition()->isToken() && in_array($m[1], $o->definition()->colors, true));
            }
        }

        return null;
    }

    /**
     * Emerge's sacrifice: the creature, or artifact, with the highest mana value, the weakest of those.
     *
     * @param int $seat
     * @param int $id   The spell.
     *
     * @return GameObject|null
     */
    private function emergeFodder(int $seat, int $id): ?GameObject
    {
        $from = in_array('emerge from artifact', $this->objects[$id]->printed()->keywords, true) ? 'artifact' : 'creature';
        $creatures = array_values(array_filter($this->permanents($seat), fn (GameObject $o) => $o->id !== $id && $this->objectFits($o, "{{$from}}") && ! $this->isUnpaid('sacrifice', $o)));
        usort($creatures, fn (GameObject $a, GameObject $b) => [$b->battlefieldManaValue(), $this->power($a)] <=> [$a->battlefieldManaValue(), $this->power($b)]);

        return $this->chosen($seat, $creatures)[0] ?? null;
    }

    /**
     * What is sacrificed for an offering (rule 702.48): what leaves the least to pay, the weakest of those.
     *
     * @param int        $seat
     * @param GameObject $spell
     *
     * @return GameObject|null
     */
    private function offered(int $seat, GameObject $spell): ?GameObject
    {
        $left = [];
        $fits = array_filter($this->permanents($seat), fn (GameObject $o) => $o->id !== $spell->id && $this->objectFits($o, $spell->printed()->altCosts['offering'], null, $spell));
        foreach ($fits as $object) {
            $tax = 0;
            $payments = ManaCost::parse(self::withOffering((string) $spell->printed()->cost, $object, $tax))->payments()[0]['mana'];
            $generic = $payments['generic'] ?? 0;
            $left[$object->id] = array_sum($payments) - $generic + max(0, $generic + $tax);
        }
        usort($fits, fn (GameObject $a, GameObject $b) => [$left[$a->id], $this->power($a)] <=> [$left[$b->id], $this->power($b)]);

        return $this->chosen($seat, $fits)[0] ?? null;
    }

    /**
     * What is left of a mana cost once the mana cost of what is offered is
     * taken off it: each color pays for itself, and for generic mana when
     * there is none of it left (rule 118.7c).
     *
     * @param string     $mana
     * @param GameObject $offered
     * @param int        $tax     What else is added to or taken off the generic mana.
     *
     * @return string
     */
    private static function withOffering(string $mana, GameObject $offered, int &$tax): string
    {
        preg_match_all('/\{([^}]+)\}/', (string) $offered->definition()->cost, $symbols);
        foreach ($symbols[1] as $symbol) {
            if (ctype_digit($symbol)) {
                $tax -= (int) $symbol;
            } elseif ($symbol !== 'X') {
                $mana = self::lessColored($mana, '{'.(preg_match('/[WUBRG]/', $symbol, $color) ? $color[0] : 'C').'}', $tax);
            }
        }

        return $mana;
    }

    /**
     * What bargain sacrifices: a token first, else the weakest artifact or enchantment.
     *
     * @param int $seat
     *
     * @return GameObject|null
     */
    private function casualtyFodder(int $seat, int $power): ?GameObject
    {
        return $this->weakest($seat, fn (GameObject $o) => $this->isCreature($o) && $this->power($o) >= $power && ! $this->isUnpaid('sacrifice', $o));
    }

    /**
     * Conspire: two untapped creatures the player controls that share a
     * color with the spell, the weakest first.
     *
     * @param int            $seat
     * @param CardDefinition $card
     * @param int            $id   The spell's own card, never one of them.
     *
     * @return GameObject[]|null
     */
    private function conspirators(int $seat, CardDefinition $card, int $id): ?array
    {
        $creatures = array_values(array_filter($this->permanents($seat), fn (GameObject $o) => $o->id !== $id && ! $o->tapped && $this->isCreature($o)
            && array_intersect($o->definition()->colors, $card->colors) !== []));
        usort($creatures, fn (GameObject $a, GameObject $b) => $this->power($a) <=> $this->power($b));

        return count($creatures) >= 2 ? array_slice($this->chosen($seat, $creatures, 2, 'tap'), 0, 2) : null;
    }

    /** The N of `casualty N`, or 0. */
    private static function casualty(CardDefinition $card): int
    {
        foreach ($card->keywords as $keyword) {
            if (preg_match('/^casualty (\d+)$/', $keyword, $m)) {
                return (int) $m[1];
            }
        }

        return 0;
    }

    /**
     * Discards a player's cheapest cards, such as for `Ward—Discard a card`.
     *
     * @param int $seat
     * @param int $count
     * @param int $except A card that is not discarded: the spell being cast.
     * @param string|null $most A statistic: the ones with the most of it instead, for `the discarded card's mana value`.
     *
     * @return void
     */
    private function discardCheapest(int $seat, int $count, int $except = 0, ?string $most = null): void
    {
        if ($count <= 0) {
            return;
        }
        $hand = array_values(array_diff($this->players[$seat]->hand, [$except]));
        $worth = fn (int $id): int => $most === null ? $this->statistic('mv', "o:{$id}") : -$this->statistic($most, "o:{$id}");
        usort($hand, fn (int $a, int $b) => $worth($a) <=> $worth($b));
        $this->discardCards($seat, array_slice($this->chosen($seat, $hand, $count, 'discard'), 0, $count));
    }

    /**
     * Puts a copy of a spell on the stack, whose controller may choose new
     * targets for it (storm, casualty); see {@see copyOnStack()}.
     *
     * @param array|false $item       The spell's stack item.
     * @param int         $controller
     * @param string      $why
     *
     * @return array|null
     */
    private function copySpell(array|false $item, int $controller, string $why): ?array
    {
        return $item === false || self::isAbility($item) ? null : $this->copyOnStack($item, $controller, $why, ['new' => true]);
    }

    /**
     * The graveyard cards collecting evidence N exiles (rule 701.59): the highest mana values first, until they total N.
     *
     * @param int $seat
     * @param int $id   The spell being cast.
     * @param int $n
     *
     * @return int[]|null Null when the graveyard's total is short.
     */
    private function evidence(int $seat, int $id, int $n): ?array
    {
        $cards = array_values(array_diff($this->players[$seat]->graveyard, [$id]));
        usort($cards, fn (int $a, int $b) => $this->objects[$b]->printed()->cost->manaValue() <=> $this->objects[$a]->printed()->cost->manaValue());
        [$picked, $total] = [[], 0];
        foreach ($cards as $card) {
            if ($total >= $n) {
                break;
            }
            $picked[] = $card;
            $total += $this->objects[$card]->printed()->cost->manaValue();
        }

        $total = $total >= $n ? $picked : null;

        return $this->chosenTogether($seat, $cards, $total, fn (array $of) => array_sum(array_map(fn (int $card) => $this->objects[$card]->printed()->cost->manaValue(), $of)) >= $n, 'exile', "total mana value {$n} or more");
    }

    private function bargainFodder(int $seat): ?GameObject
    {
        return $this->weakest($seat, fn (GameObject $o) => ($o->definition()->isToken() || $o->definition()->is('Artifact') || $o->definition()->is('Enchantment')) && ! $this->isUnpaid('sacrifice', $o));
    }

    /**
     * Pays a spell's additional cost: the game sacrifices the weakest
     * creature (tokens first), or discards the card with the lowest mana
     * value.
     *
     * @param int            $seat
     * @param CardDefinition $card
     *
     * @return void
     */
    /**
     * Teamwork: the fewest untapped creatures with at least that much total
     * power, the strongest first and those that make mana last, or null.
     *
     * @param int $seat
     * @param int $power
     *
     * @return GameObject[]|null
     */
    private function teamworkFodder(int $seat, int $power): ?array
    {
        $creatures = array_values(array_filter($this->permanents($seat), fn (GameObject $o) => $this->isCreature($o) && ! $o->tapped && $this->stationPower($o) > 0));
        usort($creatures, fn (GameObject $a, GameObject $b) => [$a->definition()->manaAbility !== null, $this->power($b)] <=> [$b->definition()->manaAbility !== null, $this->power($a)]);
        $team = [];
        $total = 0;
        foreach ($creatures as $creature) {
            if ($total >= $power) {
                break;
            }
            $team[] = $creature;
            $total += $this->power($creature);
        }

        return $this->chosenTogether($seat, $creatures, $total >= $power ? $team : null, fn (array $of) => array_sum(array_map($this->power(...), $of)) >= $power, 'tap', "total power {$power} or more");
    }

    /**
     * `… sacrifice a creature or pay {3}.` / `reveal an Elf card from your hand or pay {3}.`: the mana, or null.
     *
     * @param CardDefinition $card
     *
     * @return ?string
     */
    private function orPayKeyword(CardDefinition $card): ?string
    {
        foreach ($card->keywords as $keyword) {
            if (str_starts_with($keyword, 'or pay ')) {
                return substr($keyword, 7);
            }
        }

        return null;
    }

    /** How many of `$what` count toward a `costs {N} less for each` reduction for this spell. */
    private function costCount(int $seat, int $id, string $what, ?GameObject $asker = null): int
    {
        return match ($what) {
            'party' => $this->partySize($seat),
            'creature' => $this->countYours($seat, 'creature'),
            'artifact' => $this->countYours($seat, 'artifact'),
            'land' => $this->countYours($seat, 'land'),
            'card' => count(array_diff($this->players[$seat]->hand, [$id])),
            'opponent' => count($this->players) - 1,
            'graveyard_spell', 'graveyard_creature', 'graveyard_card' => count(array_filter($this->players[$seat]->graveyard, fn (int $card) => match ($what) {
                'graveyard_spell' => $this->objects[$card]->definition()->is('Instant') || $this->objects[$card]->definition()->is('Sorcery'),
                'graveyard_creature' => $this->objects[$card]->definition()->is('Creature'),
                default => true,
            })),
            // `for each card with the same name as that spell in your graveyard`
            default => $this->quantity(Selector::count($what, fn (string $count) => preg_match('/^event (\w+)$/', $count, $m) ? (string) $this->statistic($m[1], "o:{$id}") : null), $asker ?? $this->objects[$id], $seat),
        };
    }

    /**
     * The mana an `… or pay {M}` additional cost adds: none while the other
     * choice can be made (it always is when it can).
     *
     * @param int            $seat
     * @param int            $id
     * @param CardDefinition $card
     *
     * @return string
     */
    private function orPay(int $seat, int $id, CardDefinition $card): string
    {
        if (($mana = $this->orPayKeyword($card)) === null) {
            return '';
        }
        if ($this->paysManaInstead()) {
            return $mana;
        }
        foreach ($card->keywords as $keyword) {
            if (str_starts_with($keyword, 'reveal or pay ')) {
                $type = substr($keyword, 14);
                foreach ($this->players[$seat]->hand as $other) {
                    if ($other !== $id && in_array($type, $this->objects[$other]->printed()->subtypes, true)) {
                        return '';
                    }
                }
                // Behold: a Dragon you control does as well.
                foreach (in_array('reveal or control', $card->keywords, true) ? $this->permanents($seat) : [] as $permanent) {
                    if (in_array($type, $permanent->definition()->subtypes, true)) {
                        return '';
                    }
                }

                return $mana;
            }
        }
        $can = match ($card->additionalCost) {
            'discard' => count(array_diff($this->players[$seat]->hand, [$id])) > 0,
            'exile_creature_card', 'exile_card' => $this->graveyardFodder($seat, $card, $id) !== [],
            'items' => $this->unasked(fn () => $this->costPlan($seat, $this->objects[$id], $card->costItems['additional'])) !== null,
            default => array_filter($this->permanents($seat), $this->sacrificedToCast($seat, $card)) !== [],
        };

        return $can ? '' : $mana;
    }

    /**
     * What can be sacrificed for a card's additional cost, such as `sacrifice a Goblin` or `sacrifice a nonland permanent`.
     *
     * @param int            $seat
     * @param CardDefinition $card
     *
     * @return (\Closure(GameObject): bool)|null Null when its cost, if any, is another.
     */
    private function sacrificedToCast(int $seat, CardDefinition $card): ?\Closure
    {
        $fits = match (true) {
            $card->additionalCost === null, (bool) preg_match('/^(?:exile_|discard|items)/', $card->additionalCost) => null,
            $card->additionalCost === 'sacrifice_creature' => fn (GameObject $o) => $this->isCreature($o),
            $card->additionalCost === 'sacrifice_land' => fn (GameObject $o) => $o->definition()->isLand(),
            $card->additionalCost === 'sacrifice_artifact' => fn (GameObject $o) => $o->definition()->is('Artifact'),
            $card->additionalCost === 'sacrifice_artifact_or_creature' => fn (GameObject $o) => $this->isCreature($o) || $o->definition()->is('Artifact'),
            default => fn (GameObject $o) => $this->selects($o, Selector::group($card->additionalCost), $seat),
        };

        return $fits === null ? null : fn (GameObject $o) => $fits($o) && ! $this->isUnpaid('sacrifice', $o);
    }

    private function payAdditionalCost(int $seat, CardDefinition $card): void
    {
        if (($fits = $this->sacrificedToCast($seat, $card)) !== null) {
            $fodder = $this->weakest($seat, $fits, TextParser::sacrificeCounts($card->spellEffects([], true)) ?? TextParser::sacrificeCounts($card->spellEffects()));
            $this->log("{$this->players[$seat]->name} sacrifices {$fodder->name()} to cast {$card->name}.");
            $this->sacrificedOne = $this->pinTarget("o:{$fodder->id}");
            $this->sacrifice($fodder);
        } elseif ($card->additionalCost === 'exile_creature_card' || $card->additionalCost === 'exile_card') {
            $exiled = $this->objects[$this->graveyardFodder($seat, $card)[0]];
            $this->log("{$this->players[$seat]->name} exiles {$exiled->name()} from their graveyard to cast {$card->name}.");
            $this->moveTo($exiled, GameObject::EXILE);
        } else {
            $hand = $this->players[$seat]->hand;
            usort($hand, fn (int $a, int $b) => $this->objects[$a]->definition()->cost->manaValue() <=> $this->objects[$b]->definition()->cost->manaValue());
            $this->discardCards($seat, [$this->chosen($seat, $hand, 1, 'discard')[0]]);
        }
    }

    /**
     * Cards in a player's graveyard that could pay `exile a (creature) card
     * from your graveyard`, lowest mana value first.
     *
     * @param int            $seat
     * @param CardDefinition $card
     * @param int|null       $id   The spell itself, which can't pay for itself.
     *
     * @return int[]
     */
    private function graveyardFodder(int $seat, CardDefinition $card, ?int $id = null): array
    {
        $cards = array_values(array_filter($this->players[$seat]->graveyard, fn (int $other) => $other !== $id
            && ($card->additionalCost !== 'exile_creature_card' || $this->objects[$other]->printed()->isCreature())));
        usort($cards, fn (int $a, int $b) => $this->objects[$a]->printed()->cost->manaValue() <=> $this->objects[$b]->printed()->cost->manaValue());

        return $this->chosen($seat, $cards, 1, 'exile');
    }

    /**
     * The name of a spell with split second on the stack (rule 702.61), if any.
     *
     * @return string|null
     */
    private function splitSecond(): ?string
    {
        foreach ($this->stack as $item) {
            if (! self::isAbility($item) && array_intersect(['split second', ...($item['kicked'] ?? false) ? ['split second if kicked'] : []], $this->objects[$item['object']]->definition()->keywords) !== []) {
                return $this->objects[$item['object']]->name();
            }
        }

        return null;
    }

    /**
     * A player's weakest permanent of some kind: tokens first, then the
     * lowest power and toughness. When what is paid for counts something of
     * it, the one with the most of that instead.
     *
     * @param int         $seat
     * @param callable    $filter
     * @param string|null $wanted A statistic; see {@see TextParser::sacrificeCounts()}.
     *
     * @return GameObject|null
     */
    private function weakest(int $seat, callable $filter, ?string $wanted = null, string $deed = 'sacrifice'): ?GameObject
    {
        return $this->chosen($seat, $this->weakestFirst($seat, $filter, $wanted), 1, $deed)[0] ?? null;
    }

    /** @return GameObject[] See {@see weakest()}. */
    private function weakestFirst(int $seat, callable $filter, ?string $wanted = null): array
    {
        $permanents = array_values(array_filter($this->permanents($seat), $filter));
        if ($wanted !== null) {
            usort($permanents, fn (GameObject $a, GameObject $b) => $this->statistic($wanted, "o:{$b->id}") <=> $this->statistic($wanted, "o:{$a->id}"));

            return $permanents;
        }
        $score = fn (GameObject $o) => [! $o->definition()->isToken(), $this->isCreature($o) ? $this->power($o) + $this->toughness($o) : 0];
        usort($permanents, fn (GameObject $a, GameObject $b) => $score($a) <=> $score($b));

        return $permanents;
    }

    /**
     * Abilities that trigger on a player casting a spell, such as prowess.
     *
     * @param int        $seat
     * @param GameObject $spell
     * @param string     $from The zone the spell was cast from, before moving to the stack.
     *
     * @return void
     */
    private function castTriggers(int $seat, GameObject $spell, string $from): void
    {
        $card = $spell->definition();
        if ($this->spellsTurn !== $this->turn) {
            $this->spellsBefore = $this->spellsTurn === $this->turn - 1 ? $this->spellsCast : 0;
            [$this->spellsTurn, $this->spellsCast] = [$this->turn, 0];
        }
        // Storm (rule 702.40): a copy for each spell cast before it this turn, with the same targets.
        $before = $this->spellsCast++;
        $item = end($this->stack);
        for ($i = 0; $i < $before && in_array('storm', $card->keywords, true) && $item !== false && $item['object'] === $spell->id; $i++) {
            $this->copySpell($item, $seat, 'storm');
        }
        // Replicate (rule 702.56): a copy for each time its replicate cost was paid.
        for ($i = 0; $i < max(1, (int) ($item['kicks'] ?? 0)) && in_array('replicate', $card->keywords, true) && $item !== false && $item['object'] === $spell->id && ($item['kicked'] ?? false); $i++) {
            $this->copySpell($item, $seat, 'replicate');
        }
        // `As an additional cost to cast CARDNAME, you may sacrifice one or more creatures. When you do, copy CARDNAME for each creature sacrificed this way.`
        for ($i = 0; $i < (int) ($item['x'] ?? 0) && in_array('copied for each x', $card->keywords, true) && $item !== false && $item['object'] === $spell->id; $i++) {
            $this->copySpell($item, $seat, 'copy');
        }
        // Increment: `Whenever you cast a spell, if the amount of mana you spent is greater than this creature's power or toughness, put a +1/+1 counter on this creature.`
        // The mana spent is read as the spell's mana value with its X.
        $spent = $card->cost->manaValue($item !== false && $item['object'] === $spell->id ? (int) ($item['x'] ?? 0) : 0);
        foreach ($this->permanents($seat) as $permanent) {
            if ($permanent->id !== $spell->id && $this->hasKeyword($permanent, 'increment') && $this->isCreature($permanent)
                && ($spent > $this->power($permanent) || $spent > $this->toughness($permanent))) {
                $this->putCounters($permanent, '+1/+1', 1);
                $this->log("Increment: {$permanent->name()} gets a +1/+1 counter.");
            }
        }
        // `CARDNAME has cascade as long as …`: only then.
        $cascades = array_filter(preg_grep('/^cascade if /', $card->keywords), fn (string $word) => $this->conditionMet(substr($word, 11), $spell, $seat));
        if (in_array('cascade', $card->keywords, true) || $cascades !== []) {
            $this->cascade($seat, $spell);
        }
        $caster = $this->players[$seat];
        [$caster->cast, $caster->castTurn] = [$caster->castTurn === $this->turn ? $caster->cast + 1 : 1, $this->turn];
        if (! $card->isCreature()) {
            $caster->noncreatureCastTurn = $this->turn;
        }
        $this->happens('cast', $seat, $spell);
        $this->didEver('cast', $seat, $spell);
        if ($from === GameObject::HAND) {
            $this->happens('cast_hand', $seat, $spell);
        } elseif ($from === GameObject::EXILE) {
            $this->happens('cast_exile', $seat, $spell);
        }
        // `The first kicked spell you cast each turn`
        if ($item !== false && $item['object'] === $spell->id && ($item['kicked'] ?? false) && $card->kicker !== null && ! in_array(TextParser::OPTIONAL_COST, $card->keywords, true)) {
            $this->happens('cast_kicked', $seat, $spell);
        }
        $kicked = $card->kicker !== null && ! in_array(TextParser::OPTIONAL_COST, $card->keywords, true) && $item !== false && $item['object'] === $spell->id && ($item['kicked'] ?? false);
        $events = [...($from === GameObject::GRAVEYARD ? ['cast_from_graveyard'] : []), ...($from === GameObject::EXILE ? ['cast_from_exile'] : []), ...($from !== GameObject::HAND ? ['cast_not_from_hand'] : []), ...($kicked ? ['cast_kicked'] : []), ...(in_array('prepared', explode(' ', $spell->castAs), true) ? ['cast_prepared'] : []), ...($caster->cast === 1 ? ['first_spell', ...($this->active !== $seat ? ['first_spell_opponent_turn'] : [])] : []), ...($caster->cast === 2 ? ['second_spell'] : []), ...($caster->cast === 3 ? ['third_spell'] : []), 'cast_spell', ($this->active !== $seat ? 'cast_spell_opponent_turn' : 'cast_spell_your_turn'), ...($card->isCreature() ? ['cast_creature'] : ['cast_noncreature']), ...($card->is('Artifact') ? ['cast_artifact'] : []), ...($card->is('Enchantment') ? ['cast_enchantment'] : []), ...($card->isPermanentCard() ? [] : ['cast_instant_sorcery']),
            ...(array_intersect(['Spirit', 'Arcane'], $card->subtypes) !== [] ? ['cast_spirit_arcane'] : []),
            ...array_map(fn (string $color) => "cast_color_{$color}", $card->colors), ...(count($card->colors) > 1 ? ['cast_multicolored'] : [])];
        $this->castSpell = $spell->id;
        $this->trigger($spell, 'cast_self', $seat);
        foreach ($this->watchers($seat) as $permanent) {
            foreach ($events as $event) {
                $this->trigger($permanent, $event, $seat, null, $spell->id);
            }
            $this->trigger($permanent, 'you_cast_kind', $seat, null, $spell->id);
        }
        $this->castSpell = null;
        // Chalice of the Void: a spell with mana value equal to its charge counters is countered.
        foreach ($item !== false && $item['object'] === $spell->id ? $this->permanents() : [] as $permanent) {
            if ($this->hasKeyword($permanent, 'chalice') && $permanent->counter('charge') === $card->cost->manaValue((int) ($item['x'] ?? 0))) {
                $this->pushAbility(['source' => $permanent->id, 'incarnation' => $permanent->incarnation, 'controller' => $permanent->controller, 'effects' => [['type' => 'counter', 'target' => 'spell']],
                    'kinds' => ['spell'], 'label' => "{$permanent->name()}'s ability"], ["s:{$item['id']}"], 'triggers');
            }
        }
        // `Whenever an opponent casts a spell, …`
        foreach ($this->watchers() as $permanent) {
            if ($permanent->controller !== $seat) {
                $this->trigger($permanent, 'opponent_cast', $permanent->controller, null, $spell->id);
                $this->trigger($permanent, 'opponent_cast_kind', $permanent->controller, null, $spell->id);
                // `Whenever an opponent casts their first spell each turn, …`
                if ($caster->cast <= 2) {
                    $this->trigger($permanent, $caster->cast === 1 ? 'opponent_first_spell' : 'opponent_second_spell', $permanent->controller, null, $spell->id);
                }
            }
        }
        // `Whenever a player casts a red spell, …`
        foreach ($this->watchers() as $permanent) {
            $this->trigger($permanent, 'any_cast', $permanent->controller, null, $spell->id);
            $this->trigger($permanent, 'any_cast_kind', $permanent->controller, null, $spell->id);
            foreach ($card->colors as $color) {
                $this->trigger($permanent, "any_cast_color_{$color}", $permanent->controller, null, $spell->id);
            }
        }
        $this->tell('one:cast', $seat, $spell, [
            'how' => ['from:'.$from, ...($from !== GameObject::HAND ? ['away', ...$this->castLinked] : [])],
            'to' => array_values(array_filter(array_map(fn (string $target) => str_starts_with($target, 'p:') ? (int) substr($target, 2) : (str_starts_with($target, 'o:') ? $this->targetObject($target) : null), $item !== false && $item['object'] === $spell->id ? array_map(strval(...), $item['targets']) : []), fn (GameObject|int|null $to) => is_int($to) || $to?->zone === GameObject::BATTLEFIELD)),
        ]);
        // Heroic: `Whenever you cast a spell that targets CARDNAME, …`, once however often it is targeted.
        $targeted = [];
        foreach ($item !== false && $item['object'] === $spell->id ? $item['targets'] : [] as $target) {
            $object = $this->targetObject((string) $target);
            if ($object !== null && $object->zone === GameObject::BATTLEFIELD && $object->controller === $seat && ! isset($targeted[$object->id])) {
                $targeted[$object->id] = true;
                $this->trigger($object, 'heroic', $seat);
            }
        }
        // `Whenever you cast a spell that targets a creature you control, …`
        if (array_filter(array_keys($targeted), fn (int $id) => $this->isCreature($this->objects[$id])) !== []) {
            foreach ($this->watchers($seat) as $permanent) {
                $this->trigger($permanent, 'heroic_any', $seat, null, $spell->id);
            }
        }
        // `Whenever you cast a spell that targets a creature an opponent controls, …`
        foreach ($item !== false && $item['object'] === $spell->id ? $item['targets'] : [] as $target) {
            if (($object = $this->targetObject((string) $target)) !== null && $object->zone === GameObject::BATTLEFIELD && $object->controller !== $seat && $this->isCreature($object)) {
                foreach ($this->watchers($seat) as $permanent) {
                    $this->trigger($permanent, 'cast_targets_opponent_creature', $seat, null, $spell->id);
                }
                break;
            }
        }
    }

    /**
     * Whether a player could cycle a card from their hand now.
     *
     * @param int $seat
     * @param int $id
     *
     * @return bool
     */
    public function canCycle(int $seat, int $id): bool
    {
        return $this->whyNotCycle($seat, $id) === null && $this->wayPayment($seat, $this->objects[$id], 'cycling', (string) $this->objects[$id]->printed()->cycling) !== null;
    }

    private function whyNotCycle(int $seat, int $id): ?string
    {
        $object = $this->objects[$id] ?? null;
        if ($object === null || ! in_array($id, $this->players[$seat]->hand, true)) {
            return 'That card is not in your hand.';
        }
        if ($object->printed()->cycling === null) {
            return "{$object->name()} has no cycling.";
        }

        return $this->priority === $seat ? null : 'You do not have priority.';
    }

    /**
     * Cycles a card (rule 702.29): pay its cycling cost and discard it, and
     * an ability that draws a card goes on the stack.
     *
     * @param int      $seat
     * @param int      $id
     * @param int|null $x    For a cost with {X}; null for the most that can be paid.
     *
     * @return void
     */
    public function cycle(int $seat, int $id, ?int $x = null): void
    {
        $this->expect($seat, 'priority');
        if (($reason = $this->whyNotCycle($seat, $id)) !== null) {
            throw new GameException($reason);
        }
        $object = $this->objects[$id];
        $card = $object->printed();
        [$mana, $x] = $this->specialWithX($seat, $id, 'cycle', $x);
        $payment = $this->wayPayment($seat, $object, 'cycling', $mana) ?? throw new GameException("You cannot pay {$card->costText('cycling')}.");
        $after = ['kind' => 'cycle', 'seat' => $seat, 'object' => $id, 'incarnation' => $object->incarnation] + ($x > 0 ? ['x' => $x] : []);
        if (! $this->pay($seat, $payment, $after)) {
            $this->finishPaidUtility($after);
        }
    }

    /**
     * Unearths a creature card (rule 702.84): pays the cost and puts the
     * ability on the stack. It returns with haste and is exiled at the end
     * step, or whenever it would leave the battlefield.
     *
     * @param int $seat
     * @param int $id
     *
     * @return void
     */
    public function unearth(int $seat, int $id): void
    {
        $this->expect($seat, 'priority');
        if (($reason = $this->whyNotUnearth($seat, $id)) !== null) {
            throw new GameException($reason);
        }
        $object = $this->objects[$id];
        $card = $object->printed();
        $after = ['kind' => 'unearth', 'seat' => $seat, 'object' => $id, 'incarnation' => $object->incarnation];
        if (! $this->pay($seat, $this->payFor($seat, (string) $card->unearth), $after)) {
            $this->finishPaidUtility($after);
        }
    }

    /**
     * Plots a card (rule 702.170): a special action that exiles it from your
     * hand, paying its plot cost as a sorcery; it can be cast free on a later turn.
     *
     * @param int $seat
     * @param int $id
     *
     * @return void
     */
    public function plot(int $seat, int $id): void
    {
        $this->expect($seat, 'priority');
        if (($reason = $this->whyNotPlot($seat, $id)) !== null) {
            throw new GameException($reason);
        }
        $object = $this->objects[$id];
        $after = ['kind' => 'plot', 'seat' => $seat, 'object' => $id, 'incarnation' => $object->incarnation];
        if (! $this->pay($seat, $this->payForSpecial($seat, 'plot', $object->printed()->altCosts['plot']), $after)) {
            $this->finishPaidUtility($after);
        }
    }

    /**
     * Cascade (rule 702.85): exiles cards from the top of the library until a
     * nonland card with lesser mana value, which may be cast free while the
     * trigger waits; the rest go on the bottom in a random order.
     *
     * @param int        $seat
     * @param GameObject $spell
     *
     * @return void
     */
    private function cascade(int $seat, GameObject $spell): void
    {
        $player = $this->players[$seat];
        $value = $spell->definition()->cost->manaValue();
        $missed = [];
        $hit = null;
        while ($hit === null && ($id = array_pop($player->library)) !== null) {
            $card = $this->objects[$id]->printed();
            if (! $card->isLand() && $card->cost->manaValue() < $value) {
                $hit = $this->objects[$id];
            } else {
                $missed[] = $id;
            }
        }
        $missed = $this->random()->shuffleArray($missed);
        foreach ($missed as $id) {
            array_unshift($player->library, $id);
        }
        if ($hit === null) {
            $this->log("{$player->name} cascades and finds nothing.");

            return;
        }
        $hit->moveTo(GameObject::EXILE);
        $this->exile[] = $hit->id;
        $hit->exiledBy = 'cascade';
        $hit->exiledOn = $this->turn;
        $this->log("{$player->name} cascades into {$hit->name()}.");
        $this->trigger($spell, 'cascade', $seat, null, $hit->id);
    }

    /**
     * Foretells a card (rule 702.143): a special action on its owner's turn that
     * pays {2} and exiles it face down; it can be cast for its foretell cost on a later turn.
     *
     * @param int $seat
     * @param int $id
     *
     * @return void
     */
    public function foretell(int $seat, int $id): void
    {
        $this->endowCards();
        $this->expect($seat, 'priority');
        if (($reason = $this->whyNotForetell($seat, $id)) !== null) {
            throw new GameException($reason);
        }
        $object = $this->objects[$id];
        $after = ['kind' => 'foretell', 'seat' => $seat, 'object' => $id, 'incarnation' => $object->incarnation];
        if (! $this->pay($seat, $this->payForSpecial($seat, 'foretell', '{2}'), $after)) {
            $this->finishPaidUtility($after);
        }
    }

    private function whyNotForetell(int $seat, int $id): ?string
    {
        $object = $this->objects[$id] ?? null;
        if ($object === null || $object->zone !== GameObject::HAND || $object->owner !== $seat) {
            return 'That card is not in your hand.';
        }
        if (! isset($object->printed()->altCosts['foretell'])) {
            return "{$object->name()} has no foretell.";
        }
        if ($this->active !== $seat && ! $this->isRuled('foretells always', $seat) || $this->priority !== $seat) {
            return 'Foretell only on your own turn, while you have priority.';
        }
        if ($this->payForSpecial($seat, 'foretell', '{2}') === null) {
            return 'You cannot pay {2}.';
        }

        return null;
    }

    /**
     * Transmutes a card (rule 702.53): pay its transmute cost and discard it
     * as a sorcery; an ability that finds a card with the same mana value goes
     * on the stack.
     *
     * @param int $seat
     * @param int $id
     *
     * @return void
     */
    public function transmute(int $seat, int $id): void
    {
        $this->expect($seat, 'priority');
        if (($reason = $this->whyNotTransmute($seat, $id)) !== null) {
            throw new GameException($reason);
        }
        $object = $this->objects[$id];
        $card = $object->printed();
        $after = ['kind' => 'transmute', 'seat' => $seat, 'object' => $id, 'incarnation' => $object->incarnation];
        if (! $this->pay($seat, $this->payFor($seat, $card->altCosts['transmute']), $after)) {
            $this->finishPaidUtility($after);
        }
    }

    /**
     * Bloodrush: pay its cost and discard it from your hand; the pump goes on
     * the stack for your biggest attacking creature.
     *
     * @param int $seat
     * @param int $id
     *
     * @return void
     */
    public function bloodrush(int $seat, int $id): void
    {
        $this->expect($seat, 'priority');
        if (($reason = $this->whyNotBloodrush($seat, $id)) !== null) {
            throw new GameException($reason);
        }
        $object = $this->objects[$id];
        $card = $object->printed();
        $attacker = $this->bloodrushTarget($seat);
        $after = ['kind' => 'bloodrush', 'seat' => $seat, 'object' => $id, 'incarnation' => $object->incarnation, 'attacker' => $this->pinTarget("o:{$attacker->id}")];
        if (! $this->pay($seat, $this->payFor($seat, $card->altCosts['bloodrush']), $after)) {
            $this->finishPaidUtility($after);
        }
    }

    private function bloodrushTarget(int $seat): ?GameObject
    {
        $attackers = array_values(array_filter(
            array_map(fn (int $id) => $this->objects[$id] ?? null, array_keys($this->attackers)),
            fn (?GameObject $o) => $o !== null && $o->controller === $seat && ! $this->hasKeyword($o, 'hexproof') && ! $this->hasKeyword($o, 'shroud')
        ));
        usort($attackers, fn (GameObject $a, GameObject $b) => $this->power($b) <=> $this->power($a));

        return $attackers[0] ?? null;
    }

    private function whyNotBloodrush(int $seat, int $id): ?string
    {
        $object = $this->objects[$id] ?? null;
        if ($object === null || $object->zone !== GameObject::HAND || $object->owner !== $seat) {
            return 'That card is not in your hand.';
        }
        if (! isset($object->printed()->altCosts['bloodrush'])) {
            return "{$object->name()} has no bloodrush.";
        }
        if ($this->priority !== $seat) {
            return 'You do not have priority.';
        }
        if ($this->bloodrushTarget($seat) === null) {
            return 'Bloodrush needs an attacking creature of yours.';
        }
        if ($this->payFor($seat, $object->printed()->altCosts['bloodrush']) === null) {
            return "You cannot pay {$object->printed()->altCosts['bloodrush']}.";
        }

        return null;
    }

    private function whyNotTransmute(int $seat, int $id): ?string
    {
        $object = $this->objects[$id] ?? null;
        if ($object === null || $object->zone !== GameObject::HAND || $object->owner !== $seat) {
            return 'That card is not in your hand.';
        }
        if (! isset($object->printed()->altCosts['transmute'])) {
            return "{$object->name()} has no transmute.";
        }
        if (! $this->sorcerySpeed($seat)) {
            return 'Transmute only as a sorcery.';
        }
        if ($this->payFor($seat, $object->printed()->altCosts['transmute']) === null) {
            return "You cannot pay {$object->printed()->altCosts['transmute']}.";
        }

        return null;
    }

    private function whyNotPlot(int $seat, int $id): ?string
    {
        $object = $this->objects[$id] ?? null;
        if ($object === null || $object->zone !== GameObject::HAND || $object->owner !== $seat) {
            return 'That card is not in your hand.';
        }
        if (! isset($object->printed()->altCosts['plot'])) {
            return "{$object->name()} has no plot.";
        }
        if (! $this->sorcerySpeed($seat)) {
            return 'Plot only as a sorcery.';
        }
        if ($this->payForSpecial($seat, 'plot', $object->printed()->altCosts['plot']) === null) {
            return "You cannot pay {$object->printed()->altCosts['plot']}.";
        }

        return null;
    }

    private function whyNotUnearth(int $seat, int $id): ?string
    {
        $object = $this->objects[$id] ?? null;
        if ($object === null || $object->zone !== GameObject::GRAVEYARD || $object->owner !== $seat) {
            return 'That card is not in your graveyard.';
        }
        if ($object->printed()->unearth === null) {
            return "{$object->name()} has no unearth.";
        }
        if (! $this->sorcerySpeed($seat)) {
            return 'Unearth only as a sorcery.';
        }
        if ($this->payFor($seat, (string) $object->printed()->unearth) === null) {
            return "You cannot pay {$object->printed()->unearth}.";
        }

        return null;
    }

    /**
     * Ninjutsu (rule 702.49): pays the cost and returns an unblocked attacker
     * to its owner's hand, the weakest unless one is named; the ability puts
     * this card onto the battlefield tapped and attacking.
     *
     * @param int      $seat
     * @param int      $id
     * @param int|null $returned The unblocked attacker to return.
     *
     * @return void
     */
    public function ninjutsu(int $seat, int $id, ?int $returned = null): void
    {
        $this->expect($seat, 'priority');
        if (($reason = $this->whyNotNinjutsu($seat, $id)) !== null) {
            throw new GameException($reason);
        }
        $unblocked = $this->unblockedAttackers($seat);
        if ($returned !== null && ! in_array($returned, array_map(fn (GameObject $o) => $o->id, $unblocked), true)) {
            throw new GameException('Return an unblocked attacker you control.');
        }
        usort($unblocked, fn (GameObject $a, GameObject $b) => [! $a->definition()->isToken(), $this->power($a) + $this->toughness($a), $a->id] <=> [! $b->definition()->isToken(), $this->power($b) + $this->toughness($b), $b->id]);
        $back = $returned === null ? $this->gather(fn () => $this->chosen($seat, $unblocked, 1, 'return'))[0] : $this->objects[$returned];
        $object = $this->objects[$id];
        $card = $object->printed();
        $after = ['kind' => 'ninjutsu', 'seat' => $seat, 'object' => $id, 'incarnation' => $object->incarnation, 'returned' => $this->pinTarget("o:{$back->id}")];
        if (! $this->pay($seat, $this->payForSpecial($seat, 'ninjutsu', $card->altCosts['ninjutsu']), $after)) {
            $this->finishPaidUtility($after);
        }
    }

    /**
     * @param int $seat
     *
     * @return GameObject[] A player's attackers that no creature blocked.
     */
    private function unblockedAttackers(int $seat): array
    {
        return array_values(array_filter(
            array_map(fn (int $id) => $this->objects[$id], array_keys($this->attackers)),
            fn (GameObject $o) => $o->controller === $seat && $o->zone === GameObject::BATTLEFIELD && ! isset($this->blocked[$o->id]) && ! in_array($o->id, $this->blockers, true)
        ));
    }

    private function whyNotNinjutsu(int $seat, int $id): ?string
    {
        $object = $this->objects[$id] ?? null;
        if ($object === null || $object->zone !== GameObject::HAND || $object->owner !== $seat) {
            return 'That card is not in your hand.';
        }
        if (! isset($object->printed()->altCosts['ninjutsu'])) {
            return "{$object->name()} has no ninjutsu.";
        }
        if ($this->priority !== $seat || $this->step !== Step::DeclareBlockers) {
            return 'Ninjutsu once blockers are declared.';
        }
        if ($this->splitSecond() !== null) {
            return 'Nothing can be activated while a spell with split second is on the stack.';
        }
        if ($this->unblockedAttackers($seat) === []) {
            return 'You have no unblocked attacker to return.';
        }
        if ($this->payForSpecial($seat, 'ninjutsu', $object->printed()->altCosts['ninjutsu']) === null) {
            return "You cannot pay {$object->printed()->altCosts['ninjutsu']}.";
        }

        return null;
    }

    /**
     * Suspends a card (rule 702.62): a special action that exiles it from
     * your hand with N time counters, any time you could cast it.
     *
     * @param int $seat
     * @param int $id
     *
     * @return void
     */
    public function suspend(int $seat, int $id, ?int $x = null): void
    {
        $this->expect($seat, 'priority');
        if (($reason = $this->whyNotSuspend($seat, $id)) !== null) {
            throw new GameException($reason);
        }
        $object = $this->objects[$id];
        [$mana, $x] = $this->specialWithX($seat, $id, 'suspend', $x);
        $after = ['kind' => 'suspend', 'seat' => $seat, 'object' => $id, 'incarnation' => $object->incarnation] + ($x > 0 ? ['x' => $x] : []);
        if (! $this->pay($seat, $this->payFor($seat, $mana), $after)) {
            $this->finishPaidUtility($after);
        }
    }

    private static function suspendTime(CardDefinition $card): int
    {
        foreach ($card->keywords as $keyword) {
            if (preg_match('/^suspend (\d+)$/', $keyword, $m)) {
                return (int) $m[1];
            }
        }

        return 0;
    }

    private function whyNotSuspend(int $seat, int $id): ?string
    {
        $object = $this->objects[$id] ?? null;
        if ($object === null || $object->zone !== GameObject::HAND || $object->owner !== $seat) {
            return 'That card is not in your hand.';
        }
        $card = $object->printed();
        if (! isset($card->altCosts['suspend'])) {
            return "{$object->name()} has no suspend.";
        }
        if ($this->priority !== $seat || $this->splitSecond() !== null) {
            return 'You cannot suspend a card now.';
        }
        if (! $card->hasInstantSpeed() && ! $this->sorcerySpeed($seat)) {
            return 'Suspend it when you could cast it.';
        }
        if ($this->payFor($seat, $card->altCosts['suspend']) === null || self::castLeavesX($card, 'suspend') && $this->castXs($seat, $id, 'suspend') === []) {
            return "You cannot pay {$card->altCosts['suspend']}.";
        }

        return null;
    }

    /**
     * `{2}{B}: Return this card from your graveyard to your hand.`
     *
     * @param int $seat
     * @param int $id
     *
     * @return void
     */
    public function regrow(int $seat, int $id): void
    {
        $this->expect($seat, 'priority');
        if (($reason = $this->whyNotRegrow($seat, $id)) !== null) {
            throw new GameException($reason);
        }
        $object = $this->objects[$id];
        $card = $object->printed();
        $after = ['kind' => 'regrow', 'seat' => $seat, 'object' => $id, 'incarnation' => $object->incarnation];
        if (! $this->pay($seat, $this->wayPayment($seat, $object, 'regrow', $card->altCosts['regrow']), $after)) {
            $this->finishPaidUtility($after);
        }
    }

    /**
     * Embalm (rule 702.128) or eternalize (rule 702.129): exiles the card from
     * your graveyard, as a sorcery, for a token copy that's a Zombie (4/4 and
     * black when eternalized, white when embalmed) with no mana cost. Scavenge
     * (rule 702.97) exiles it the same way for +1/+1 counters equal to its power.
     *
     * @param int    $seat
     * @param int    $id
     * @param string $way  `embalm`, `eternalize` or `scavenge`.
     *
     * @return void
     */
    public function embalm(int $seat, int $id, string $way): void
    {
        $this->expect($seat, 'priority');
        if (($reason = $this->whyNotEmbalm($seat, $id, $way)) !== null) {
            throw new GameException($reason);
        }
        $object = $this->objects[$id];
        $card = $object->printed();
        $after = ['kind' => 'embalm', 'seat' => $seat, 'object' => $id, 'incarnation' => $object->incarnation, 'way' => $way];
        if (! $this->pay($seat, $this->wayPayment($seat, $object, $way, $card->altCosts[$way]), $after)) {
            $this->finishPaidUtility($after);
        }
    }

    private function whyNotEmbalm(int $seat, int $id, string $way): ?string
    {
        $object = $this->objects[$id] ?? null;
        if ($object === null || $object->zone !== GameObject::GRAVEYARD || $object->owner !== $seat) {
            return 'That card is not in your graveyard.';
        }
        if (! isset($object->printed()->altCosts[$way])) {
            return "{$object->name()} has no {$way}.";
        }
        if (! $this->sorcerySpeed($seat)) {
            return ucfirst($way).' only as a sorcery.';
        }
        if ($way === 'scavenge' && array_filter($this->permanents($seat), fn (GameObject $o) => $this->isCreature($o)) === []) {
            return 'Scavenge needs a creature you control to put the counters on.';
        }
        if ($this->wayPayment($seat, $object, $way, $object->printed()->altCosts[$way]) === null) {
            return "You cannot pay {$object->printed()->costText($way)}.";
        }

        return null;
    }

    private function whyNotRegrow(int $seat, int $id): ?string
    {
        $object = $this->objects[$id] ?? null;
        if ($object === null || $object->zone !== GameObject::GRAVEYARD || $object->owner !== $seat) {
            return 'That card is not in your graveyard.';
        }
        if (! isset($object->printed()->altCosts['regrow'])) {
            return "{$object->name()} cannot return from your graveyard.";
        }
        if ($this->priority !== $seat) {
            return 'You do not have priority.';
        }
        if ($this->splitSecond() !== null) {
            return 'Nothing can be activated while a spell with split second is on the stack.';
        }
        if (isset($object->printed()->altCosts['regrowOnly']) && ! $this->conditionMet($object->printed()->altCosts['regrowOnly'], $object, $seat)) {
            return "You can't activate that now.";
        }
        if ($this->wayPayment($seat, $object, 'regrow', $object->printed()->altCosts['regrow']) === null) {
            return "You cannot pay {$object->printed()->costText('regrow')}.";
        }

        return null;
    }

    /**
     * Resolves the top of the stack (rule 608).
     *
     * @return void
     */
    private function resolveTop(): void
    {
        $this->handleNothing(true);
        $item = array_pop($this->stack);
        $object = $this->objects[$item['object']];
        $ability = self::isAbility($item);
        $this->emit(GameEvent::STACK_RESOLVED, [
            'stackId' => (int) $item['id'],
            'objectId' => (int) $item['object'],
            'controller' => (int) $item['controller'],
            'kind' => $ability ? 'ability' : 'spell',
            'label' => $ability ? (string) ($item['label'] ?? $object->name()) : $object->name(),
        ]);
        if (! $ability && ($object->zone !== GameObject::STACK || $object->incarnation !== $item['incarnation'])) {
            return;
        }
        $card = $object->definition();
        $effects = $this->effectsOnStack($item);
        $kinds = $this->kindsOnStack($item);
        $name = $ability ? $item['label'] : $object->name();

        // A spell or ability whose targets are all illegal does not resolve (rule 608.2b).
        $legal = [];
        $chosen = [];
        foreach ($item['targets'] as $slot => $target) {
            $legal[$slot] = $target !== '-' && $this->isLegalTarget($kinds[$slot], $target, $item['controller'], $item['id'], $object) && ! $this->protectedFrom($this->targetObject($target), $object);
            if ($target !== '-') {
                $chosen[] = $legal[$slot];
            }
        }
        if ($chosen !== [] && ! in_array(true, $chosen, true) && ! $ability && ($item['alt'] ?? '') === 'mutate') {
            // A mutating creature spell with an illegal target resolves as a creature spell (rule 702.140b).
            [$item['alt'], $item['targets'], $legal, $chosen] = ['', [], [], []];
        }
        if (! $ability && ($item['alt'] ?? '') === 'mutate' && ($host = $this->targetObject((string) ($item['targets'][0] ?? ''))) !== null) {
            $this->mutate($object, $host);

            return;
        }
        if ($chosen !== [] && ! in_array(true, $chosen, true) && ! $ability && ($item['bestowed'] ?? false)) {
            // A bestowed Aura with nothing to enchant resolves as a creature (rule 702.103e).
            $item['bestowed'] = false;
            $item['targets'] = [];
            $legal = $chosen = [];
        }
        if ($chosen !== [] && ! in_array(true, $chosen, true)) {
            $this->log("{$name} has no legal targets left and does nothing.");
            if (! $ability) {
                $this->spellLeavesStack($object, $item);
            }

            return;
        }

        // An intervening "if" is asked again as the ability resolves (rule 603.4).
        if ($ability && isset($item['if']) && ! $this->conditionMet($item['if'], $object, $item['controller'])) {
            $this->log("{$name} does nothing: its condition no longer holds.");

            return;
        }

        // Gift: the opponent gets it before the spell's other effects.
        if (! $ability && ($item['kicked'] ?? false) && isset($card->altCosts['gift'])) {
            $this->giveGift($this->opponent($item['controller']), (string) $card->altCosts['gift'], $object);
            $this->tell('did:gave', $item['controller']);
        }

        if (! $ability && $card->isPermanentCard()) {
            // Multikicker, a counter set for each time it was kicked; escape; sunburst: all together with what it enters with.
            $with = ['+1/+1' => ($item['kicks'] ?? 0) > 1 ? $card->kickerCounters * ((int) $item['kicks'] - 1) : 0];
            foreach (($item['escaped'] ?? false) ? $card->keywords : [] as $keyword) {
                $with['+1/+1'] += preg_match('/^escapes with (\d+)$/', $keyword, $m) ? (int) $m[1] : 0;
            }
            // Attached as it enters: its own abilities may ask about what it enchants.
            $worn = ($card->aura !== null || ($item['bestowed'] ?? false)) && ! str_starts_with($item['targets'][0] ?? 'p:', 'p:') ? $this->targetObject($item['targets'][0]) : null;
            $sunburst = $card->isCreature() && ! ($item['bestowed'] ?? false) ? '+1/+1' : 'charge';
            $with[$sunburst] = ($with[$sunburst] ?? 0) + (int) ($item['sunburst'] ?? 0);
            $with['+1/+1'] += (int) in_array('counter', $item['riders'] ?? [], true);
            foreach ($item['riders'] ?? [] as $rider) {
                // `If you cast a spell this way, that creature enters with a finality counter on it.`
                if (preg_match('/^with (\d+) (\S+)$/', $rider, $m)) {
                    $with[$m[2]] = ($with[$m[2]] ?? 0) + (int) $m[1];
                }
            }
            // What it was given as a spell (see Endowing::endowSpell()) it has as it enters: that may be about its entering.
            $this->putOntoBattlefield($object, $item['controller'], true, $item['faceDown'] ?? false, $item['kicked'] ?? false, (int) ($item['x'] ?? 0), (bool) ($item['disturbed'] ?? false), entryState: (($item['copy'] ?? false) ? [] : ['cast' => ($item['fromHand'] ?? false) ? 'hand' : 'elsewhere', 'castAs' => $item['castAs'] ?? '']) + array_filter(['counters' => array_filter($with), 'attachedTo' => $worn?->id, 'gains' => array_values((array) preg_filter('/^has /', '', $item['riders'] ?? [])), 'gainsNow' => array_values((array) preg_filter('/^now /', '', $item['riders'] ?? [])), 'riot' => (int) in_array('riot', $item['riders'] ?? [], true)]) + ['spell' => $item]);
            return;
        }

        // "CARDNAME" effects of an ability only apply while the source is still the same permanent.
        $self = $ability && $object->zone === GameObject::BATTLEFIELD && $object->incarnation === $item['incarnation'] ? [$object->id, $object->incarnation] : null;
        $steps = [];
        $slot = 0;
        $previous = $dealer = null;
        $aimed = [];
        $first = ($legal[0] ?? false) ? $item['targets'][0] : null;
        $dealing = false;
        $overloaded = null;
        if (($item['sacrificed'] ?? '') !== '') {
            $effects = $this->telling($effects, 'sacrificed', $item['sacrificed']);
        }
        foreach ($effects as $effect) {
            $target = null;
            // `Sacrifice that creature unless you pay {2}.`: what is not paid for is the target before.
            if ($effect['type'] === 'optional_cost' && ! isset($effect['target']) && in_array(true, array_column($effect['else'] ?? [], 'sameTarget'), true)) {
                $effect['sameTarget'] = true;
            }
            // `You gain life equal to that creature's toughness.`: the target before, as it is now or as this leaves it.
            $one = ($effect['first'] ?? false) ? $first : $previous;
            if ($one !== null && (isset($effect['xIs']) || isset($effect['times']) || isset($effect['ifCondition']))) {
                [$effect] = $this->telling([$effect], 'prior', $this->objectOf($one));
            }
            // Overload (rule 702.96): "target" becomes "each".
            if (! $ability && ($item['alt'] ?? '') === 'overload' && isset($effect['target'])) {
                foreach (preg_match('/^(?:spell|onstack)\{/', $effect['target']) === 1 ? $this->stack : [] as $each) {
                    if ($each['id'] !== $item['id'] && $this->fitsOnStack($each, $effect['target'], $item['controller'], $this->objects[$item['object']])) {
                        $steps[] = [$effect, "s:{$each['id']}"];
                    }
                }
                $overloaded = [];
                foreach ($this->permanents() as $each) {
                    if ($this->matchesKind($each, $effect['target'], $item['controller'])) {
                        $steps[] = [$effect, $overloaded[] = "o:{$each->id}"];
                    }
                }

                continue;
            }
            // `Target artifact becomes a creature. Put four counters on it.`: on each of them.
            if ($overloaded !== null && ($effect['sameTarget'] ?? false)) {
                array_push($steps, ...array_map(fn (string $each) => [$effect, $each], $overloaded));

                continue;
            }
            if (isset($effect['target'])) {
                $target = $item['targets'][$slot];
                // A fight needs both its creatures; it keeps the first one's target, legal or not.
                if ($effect['type'] === 'fight' && ! in_array($effect['with'] ?? 'previous', ['host', 'that', 'picked'], true) || $effect['type'] === 'move_counters' && $effect['from'] === 'chosen' || ($effect['with'] ?? $effect['to'] ?? null) === 'previous') {
                    // `… deals damage equal to its power to each of two target creatures`: the same one deals it to both.
                    $again = ($effect['with'] ?? null) === 'previous';
                    $dealer = $dealing && $again ? $dealer : $previous;
                    [$effect['with'], $dealing] = [$dealer, $again];
                    if ($effect['type'] === 'optional_cost') {
                        $effect['then'][0]['with'] = $dealer;
                    }
                } else {
                    $dealing = false;
                }
                $previous = $legal[$slot] ? $target : null;
                if (($effect['with'] ?? null) === 'chosen') {
                    // `They each deal damage equal to their power to target creature.`; see FightText.
                    $effect['with'] = $aimed;
                } elseif ($previous !== null && $previous !== '-') {
                    $aimed[] = $previous;
                }
                $effect = $this->askingItsTarget($effect, $previous);
                // Effects whose target has become illegal are skipped.
                if (! $legal[$slot++]) {
                    continue;
                }
                // The first target, a player, does it: `Target player creates a token that's a copy of target creature …`
                if ($effect['byFirst'] ?? false) {
                    if ($first === null) {
                        continue;
                    }
                    $effect['byFirst'] = (int) substr($first, 2);
                }
            } elseif ($effect['sameTarget'] ?? false) {
                // "Target player draws two cards and loses 2 life": the same player.
                if ($one === null || ($effect['with'] ?? null) === 'first' && $first === null) {
                    continue;
                }
                if (($effect['with'] ?? null) === 'first') {
                    $effect['with'] = $first;
                } elseif (($effect['with'] ?? null) === 'previous') {
                    $effect['with'] = $previous;
                }
                // What is about a group is not done to that player themselves.
                $target = ($effect['theirs'] ?? null) === 'group' ? null : $one;
                $effect = $this->toWhom($this->knowingTheSpell($effect, $one, array_column($effects, 'type')), $one);
            } elseif (in_array($effect['with'] ?? null, ['previous', 'chosen'], true)) {
                // `Target creature you control deals damage equal to its power to each other creature.`
                $effect['with'] = $effect['with'] === 'chosen' ? $aimed : $previous;
            }
            $steps[] = [$effect, $target];
        }
        [$item, $steps] = $this->withProcess($item, $steps);
        $this->runSteps($item, $steps, $self);
    }

    /**
     * The steps of effects that share one target, chosen before they were known to happen.
     *
     * @param array[]     $effects
     * @param string|null $aim
     *
     * @return array<int, array{0: array, 1: string|null}>
     */
    private function stepsFor(array $effects, ?string $aim): array
    {
        $steps = [];
        $previous = null;
        foreach ($effects as $effect) {
            if ($previous !== null && (isset($effect['xIs']) || isset($effect['times']) || isset($effect['ifCondition']))) {
                [$effect] = $this->telling([$effect], 'prior', $this->objectOf($previous));
            }
            // `You may tap two target permanents.`: the first of them, if it is still legal.
            if (in_array($effect['type'], ['tap', 'untap'], true) && array_key_exists('with', $effect)) {
                $steps = $effect['with'] === null ? $steps : [...$steps, [array_diff_key($effect, ['with' => true]), $effect['with']]];

                continue;
            }
            if (isset($effect['target'])) {
                $previous = $aim;
                $effect = $this->askingItsTarget($effect, $aim);
            } elseif (($effect['with'] ?? null) === 'previous') {
                // `If you do, that creature deals damage equal to its power to CARDNAME.`
                $effect['with'] = $previous;
            }
            $steps[] = [$aim === null ? $effect : $this->toWhom($effect, $aim), isset($effect['target']) || ($effect['sameTarget'] ?? false) && ($effect['theirs'] ?? null) !== 'group' ? $aim : null];
        }

        return $steps;
    }

    /**
     * Which of the conditions about what its controller controlled as a spell
     * was cast hold: `If you controlled a Mount as you cast CARDNAME`.
     *
     * @return string[]
     */
    private function hadAsCast(int $seat, GameObject $spell): array
    {
        preg_match_all('/(cast_had|as_cast) \{([^}]*)\}/', (string) json_encode($spell->printed()->effects, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $found, PREG_SET_ORDER);

        return array_values(array_unique(array_map(function (array $had) use ($seat, $spell): string {
            $n = count($this->selected(Selector::parse("{$had[2]}&you"), $seat, $spell));

            return match (true) {
                $n === 0 => '',
                // `for each modified creature you controlled as you cast CARDNAME`
                $had[1] === 'as_cast' => 'count:'.crc32($had[0])."={$n}",
                default => 'had:'.crc32($had[0]),
            };
        }, $found)));
    }

    /** An effect whose own target its condition is about, as `aimed {selector}`; see InsteadText. */
    private function askingItsTarget(array $effect, ?string $target): array
    {
        return $target === null || ! preg_match('/\baimed[ ,]/', $effect['ifCondition'] ?? '') ? $effect : $this->telling([$effect], 'aimed', $this->objectOf($target))[0];
    }

    /**
     * An effect with the player it is about, when that is whose target an
     * earlier one had: `Its controller discards a card`. See {@see CompoundText}.
     *
     * @param array  $effect
     * @param string $target That target, before anything is done to it.
     *
     * @return array
     */
    private function toWhom(array $effect, string $target): array
    {
        if (! isset($effect['theirs'])) {
            return $effect;
        }
        $object = $this->objects[(int) (explode(':', $this->objectOf($target))[1] ?? -1)] ?? null;
        $seat = match (true) {
            str_starts_with($target, 'p:') => (int) substr($target, 2),
            $effect['theirs'] === 'owner' => $object?->owner,
            // Who controls a spell or an ability can be someone else than who controls its source.
            str_starts_with($target, 's:') => array_column($this->stack, 'controller', 'id')[(int) substr($target, 2)] ?? $object?->controller,
            default => $object?->controller,
        };
        // `Tap all creatures target player controls.`; see GroupText.
        if ($effect['theirs'] === 'group') {
            array_walk_recursive($effect, fn (mixed &$value) => $value = is_string($value) ? (string) preg_replace('/(?<=seat_is_|owner_is_)AIMED\b/', (string) ($seat ?? 'nobody'), $value) : $value);

            return array_diff_key($effect, ['sameTarget' => true, 'theirs' => true]);
        }

        return ['thatPlayer' => true, 'player' => $seat] + $effect;
    }

    /**
     * Does a resolving spell's or ability's effects in order. One that needs
     * a player's choice (scry, surveil) waits for it with the rest, which
     * {@see arrange()} then does.
     *
     * @param array                   $item  The stack item.
     * @param array<int, array>       $steps Each an effect and its target.
     * @param array{0: int, 1: int}|null $self The permanent "CARDNAME" refers to, as id and incarnation.
     *
     * @return void
     */
    private function runSteps(array $item, array $steps, ?array $self): void
    {
        // What came of something done just before, such as a card that is replaced as it is drawn.
        [$steps, $this->nextSteps] = [[...$this->nextSteps, ...$steps], []];
        if ($this->pendingChoice !== null) {
            $this->pendingChoice['resume'] = ['item' => $item, 'steps' => $steps, 'self' => $self, 'followed' => $this->followed];
            $this->sealDamageChoice();

            return;
        }
        $source = $this->objects[$item['object']];
        $this->spentOnThis = (string) ($item['spent'] ?? '');
        $this->doer = $item['controller'];
        $this->resolving = $item;
        [$this->exiler, $this->exiledBefore, $this->happenedToPay] = [[$source->id, $item['incarnation']], $item['exiled'] ?? [], $item['paid'] ?? []];
        $permanent = $self === null ? null : $this->objects[$self[0]];
        if ($permanent !== null && ($permanent->zone !== GameObject::BATTLEFIELD || $permanent->incarnation !== $self[1])) {
            $permanent = null;
        }
        // `Counter target spell. You may cast a spell that shares a card type with it …`: what it is while it is still there.
        foreach ($steps as $i => [$effect, $target]) {
            if (str_starts_with((string) $target, 's:') && is_string($effect['filter'] ?? null) && str_contains($effect['filter'], '_#target,')) {
                $steps[$i][0]['filter'] = $this->countedOut($effect['filter'], $source, $item['controller'], null, (int) $item['incarnation'], $this->objectOf($target));
            }
        }
        $exiled = null;
        while ($steps !== []) {
            [$effect, $target] = array_shift($steps);
            // `Each player loses half their life.`
            if (isset($effect['ownIs'])) {
                array_unshift($steps, ...$this->ownShares(self::knowingX($effect, (int) $item['x']), $source, $item['controller'], $target, (int) $item['incarnation']));

                continue;
            }
            $settle = fn (array $effect, ?string $target): array => $this->settled(self::knowingX($effect, (int) $item['x']), $source, $item['controller'], $target, (int) $item['incarnation']);
            $effect = $settle($effect, $target);
            if ($effect['type'] === 'divided') {
                $group = [[$effect, $target]];
                while (($steps[0][0]['type'] ?? null) === 'divided') {
                    [$part, $hit] = array_shift($steps);
                    $group[] = [$settle($part, $hit), $hit];
                }
                $shares = $this->sharesOf($group, $item);
                if (isset($effect['gives'])) {
                    array_unshift($steps, ...array_map(fn (array $share) => [['amount' => $share[1]] + $effect['gives'], $share[0]], $shares));

                    continue;
                }
                $damage = [];
                foreach ($shares as [$hit, $share]) {
                    $this->handleNext('divided', $this->targetObject($hit));
                    $damage[] = [$source, $hit, $share, false, $item['controller'], $item['incarnation']];
                }
                if ($this->startDamageBatch($damage)) {
                    $this->pendingChoice['resume'] = ['item' => $item, 'steps' => $steps, 'self' => $self, 'followed' => $this->followed];
                    $this->sealDamageChoice();

                    return;
                }

                continue;
            }
            if ($effect['type'] === 'clash') {
                $item['won'] = $this->clash($item['controller'], $source);
                // Then each puts that card on their choice of the top or bottom.
                array_unshift($steps, [self::AFTER_CLASH, null]);

                continue;
            }
            if (isset($effect['ifWon']) && $effect['ifWon'] !== ($item['won'] ?? false)) {
                continue;
            }
            // `you may <cost>. If you do, …`, `… unless you <cost>`: once it is paid, or when it cannot be, what follows from that.
            if ($effect['type'] === 'paid_cost') {
                $was = $source->incarnation;
                $sacrificed = $this->payItems($effect['seat'], $source, $effect['items'], $source->name());
                $then = $sacrificed === null ? $effect['then'] : $this->telling($effect['then'], 'sacrificed', $sacrificed);
                // `you may exile it. If you do, return CARDNAME to the battlefield`: the card is found where the payment put it (rule 400.7j).
                $then = array_map(fn (array $step) => ($step['graveyardSelf'] ?? null) === $was ? ['graveyardSelf' => $source->incarnation] + $step : $step, $then);
                array_unshift($steps, ...$this->stepsFor($then, $target));

                continue;
            }
            // A trigger that was on the stack as an older version saved the game.
            $effect = TextParser::olderPayment($effect);
            // `unless you pay its mana cost`; what has none can't pay it.
            if (($effect['mana'] ?? null) === TextParser::OWN_COST) {
                if (($cost = (string) ($source->printed()->card['manaCost'] ?? '')) === '') {
                    array_unshift($steps, ...$this->stepsFor($effect['else'] ?? [], $target));

                    continue;
                }
                $effect['mana'] = $cost;
            }
            // `you may pay {X}. If you do, …`: X was chosen, or `no`; see ChosenX.
            if ($effect['type'] === 'optional_cost' && isset($effect['said'])) {
                if ($effect['said'] === 'no') {
                    array_unshift($steps, ...$this->stepsFor($effect['else'] ?? [], $target));

                    continue;
                }
                $item['x'] = (int) $effect['said'];
                $effect = self::costWithX($effect, $item['x']);
                $payment = $this->payFor($item['controller'], $effect['mana'], 0, $this->costReserved($item['controller'], $source, $effect['items']));
                array_unshift($steps, [['type' => 'paid_cost', 'seat' => $item['controller'], 'items' => $effect['items'], 'then' => $effect['then']], $target]);
                if ($payment !== null && $this->pay($item['controller'], $payment, ['kind' => 'resolution'])) {
                    $this->pendingChoice['resume'] = ['item' => $item, 'steps' => $steps, 'self' => $self, 'followed' => $this->followed];
                    $this->sealDamageChoice();

                    return;
                }

                continue;
            }
            // `Choose target permanent card in your graveyard. You may sacrifice a permanent that shares a card type with the chosen card.`
            foreach ($effect['type'] === 'optional_cost' ? $effect['items'] ?? [] : [] as $n => $one) {
                if (str_contains($one['what'] ?? '', '_#target')) {
                    $effect['items'][$n]['what'] = $this->countedOut($one['what'], $source, $item['controller'], null, null, $target);
                }
            }
            if ($effect['type'] === 'optional_cost' && (isset($effect['onlyIf']) && ! $this->conditionMet($effect['onlyIf'], $source, $item['controller']) || (self::leavesX($effect) ? $this->optionalXs($item['controller'], $source, $effect, $target) === [] : ! $this->canPayWithItself($source, $effect, $self) || ! $this->canPayChoice($effect['payer'] ?? $item['controller'], $source, $effect)))) {
                array_unshift($steps, ...$this->stepsFor($effect['else'] ?? [], $target));

                continue;
            }
            // `Pay {E}{E}. If you can't, …`: whoever can has no choice.
            if ($effect['type'] === 'optional_cost' && ($effect['must'] ?? false)) {
                array_unshift($steps, [['type' => 'paid_cost', 'seat' => $item['controller'], 'items' => $effect['items'], 'then' => $effect['then']], $target]);

                continue;
            }
            // `… if it has ten or more point counters on it, remove them all and draw a card`: asked once for all of it.
            $asked = isset($effect['ifCondition']) ? self::knowingX($effect['ifCondition'], (int) $item['x']) : null;
            // `Exile CARDNAME: … If it had seven or more verse counters on it, …`: as it left.
            if ($asked !== null && $source->incarnation !== $item['incarnation'] && self::isAbility($item)) {
                $asked = str_replace('counters self ', "counters o:{$source->id}:{$item['incarnation']} ", $asked);
            }
            // There was no target to ask it of.
            if ($asked !== null && preg_match('/\b(?:prior|aimed) (?:\{|mv|spent|seat)/', $asked) === 1) {
                continue;
            }
            // `Otherwise, …`: the answer was given, whatever changed since.
            if ($asked !== null && isset($item['asked']) && ($asked === "ELSE {$item['asked'][0]}" || $item['asked'][0] === "ELSE {$asked}")) {
                if ($item['asked'][1]) {
                    continue;
                }
            } elseif ($asked !== null) {
                // `Then if …, repeat this process once.`: as it is now.
                if ($asked !== ($item['asked'][0] ?? null) || ($item['asked'][2] ?? false) || isset($effect['again'])) {
                    $item['asked'] = [$asked, $this->conditionMet($asked, $source, $item['controller'], self::isAbility($item) ? (int) $item['incarnation'] : null)];
                }
                if (! $item['asked'][1]) {
                    continue;
                }
            } elseif (isset($item['asked'])) {
                // Something else was done: the same condition is asked again.
                $item['asked'][2] = true;
            }
            if ($effect['type'] === 'repeat') {
                array_unshift($steps, ...$this->repeatedSteps($item, $effect));

                continue;
            }
            if ($effect['type'] === 'round') {
                $item = $this->nextRound($item, $effect['over'] ?? false);

                continue;
            }
            // `Each player exiles the top card of their library.`: as if it were said to them; see DoneBy.
            if ($effect['type'] === 'done_by') {
                array_unshift($steps, ...$this->doneBySteps($item, $effect, $target, $source));

                continue;
            }
            // Something else is followed for a while, and then this again; see Replacing::doInstead().
            if ($effect['type'] === 'stand_in') {
                [$item, $self] = isset($effect['item']) ? [$effect['item'] + ['outer' => [$item, $self]], $effect['self']] : $item['outer'];
                $this->runSteps($item, $steps, $self);

                return;
            }
            if ($effect['type'] === 'acting') {
                $item = $this->acting($item, $effect);

                continue;
            }
            // `… unless that player discards a card`: each of them is asked in turn; see Unless.
            if ($effect['type'] === 'unless') {
                array_unshift($steps, ...$this->unlessSteps($item, $effect, $target, $source));

                continue;
            }
            // Excess damage (rule 120.4a): beyond lethal damage, which is 1 from a deathtouch source.
            if (isset($effect['excess']) && is_int($effect['amount']) && ($hurt = $this->targetObject((string) $target)) !== null && $this->isCreature($hurt)) {
                $dealer = array_key_exists('with', $effect) ? $this->targetObject((string) $effect['with']) : $source;
                if ($dealer !== $source) {
                    // `Target creature you control deals damage equal to its power …`: as much as its power is now.
                    if ($dealer?->zone !== GameObject::BATTLEFIELD || ! $this->isCreature($dealer)) {
                        continue;
                    }
                    $effect = ['amount' => $effect['amount'] * max(0, $this->power($dealer)), 'dealer' => $dealer->id] + array_diff_key($effect, ['with' => true]);
                }
                $lethal = max(0, $this->diesOf($hurt) - $hurt->damage);
                $excess = max(0, $effect['amount'] - ($this->hasKeyword($dealer, 'deathtouch') ? min(1, $lethal) : $lethal));
                $item['excess'] = $excess > 0;
                if ($effect['excess'] === 'controller' && $excess > 0 && (! isset($effect['excessWith']) || $this->hasKeyword($dealer, $effect['excessWith']))) {
                    // `Excess damage is dealt to that creature's controller instead.`
                    $effect['amount'] -= $excess;
                    array_unshift($steps, [['type' => 'damage', 'amount' => $excess] + (isset($effect['dealer']) ? ['dealer' => $effect['dealer']] : []), "p:{$hurt->controller}"]);
                }
            }
            if (($effect['ifExcess'] ?? false) && ! ($item['excess'] ?? false)) {
                continue;
            }
            // `If you control a Goblin, it deals 3 damage instead.`
            if (isset($effect['insteadIf']) && $this->conditionMet(self::knowingX($effect['insteadIf'], (int) $item['x']), $source, $item['controller'])) {
                // Another effect altogether, or this one with something else about it.
                $effect = isset($effect['instead']['type']) ? $effect['instead'] : (isset($effect['insteadAmount']) ? ['amount' => $effect['insteadAmount']] : []) + ($effect['instead'] ?? []) + $effect;
            }
            // `If it's a Human, it also gains indestructible …`: the same target, as it is now.
            if (isset($effect['ifTargetSubtype']) && ! (($it = $this->targetObject((string) $target)) !== null
                && (in_array($effect['ifTargetSubtype'], $it->definition()->subtypes, true) || in_array('changeling', $it->definition()->keywords, true)))) {
                continue;
            }
            // `If it isn't a creature, it becomes …`: what the step before was about.
            if (isset($effect['ifIt'])) {
                $it = $this->targetObject((string) $target) ?? $this->objects[$this->handledLast()[0] ?? -1] ?? null;
                if ($it?->zone !== GameObject::BATTLEFIELD || ! $this->selects($it, Selector::parse($effect['ifIt']), $item['controller'], $source)) {
                    continue;
                }
            }
            // `If it was a creature card, …`: the card the step before exiled.
            if (isset($effect['ifItWas'])) {
                // By id: exiling it made it a new object.
                $it = $exiled === null || ! str_starts_with($exiled, 'o:') ? null : ($this->objects[(int) explode(':', $exiled)[1]] ?? null);
                $kind = ucfirst(preg_replace('/^non/', '', $effect['ifItWas']));
                if ($it === null || $it->zone !== GameObject::EXILE || $it->printed()->is($kind) === str_starts_with($effect['ifItWas'], 'non')) {
                    continue;
                }
            }
            if ($effect['type'] === 'exile') {
                $exiled = $target;
            }
            // `Return CARDNAME to its owner's hand.` on a spell: it goes there as it finishes resolving.
            if ($effect['type'] === 'bounce' && ($effect['self'] ?? false) && ! self::isAbility($item)) {
                $item['toHand'] = true;

                continue;
            }
            // `Put CARDNAME into its owner's library seventh from the top.`, likewise.
            if (in_array($effect['type'], ['top_self', 'bottom_self'], true) && ($effect['self'] ?? false) && ! isset($effect['either']) && ! self::isAbility($item)) {
                $item['under'] = $effect['type'] === 'top_self' ? (int) ($effect['under'] ?? 0) : PHP_INT_MAX;

                continue;
            }
            // `If you do, exile CARDNAME …` on a spell: `exile_spell`, inside something else.
            if ($effect['type'] === 'exile' && ($effect['self'] ?? false) && ! self::isAbility($item)) {
                $effect = ['type' => 'exile_spell'] + $effect;
            }
            $by = $item['controller'];
            // `The exiled card's owner creates …`
            if ($effect['byItsOwner'] ?? false) {
                $card = $this->exiledCards('one {any}', $source, $by, (int) $item['incarnation'])[0] ?? null;
                if ($card === null) {
                    continue;
                }
                $by = $card->owner;
            }
            $by = $effect['byFirst'] ?? $by;
            $this->applying = true;
            $waits = $this->applyEffect($effect, $source, $permanent, $by, $item['x'], $target, (int) $item['incarnation']);
            $this->applying = false;
            [$steps, $this->nextSteps] = [[...$this->nextSteps, ...$steps], []];
            if ($waits) {
                $this->pendingChoice['resume'] = ['item' => $item, 'steps' => $steps, 'self' => $self, 'followed' => $this->followed];
                if (($this->pendingChoice['type'] ?? null) === 'optional_madness') {
                    $this->pendingChoice['triggerId'] = $item['id'];
                    $this->validateMadnessChoice($this->pendingChoice);
                }
                $this->sealDamageChoice();

                return;
            }
        }

        if ($item['quiet'] ?? false) {
            return;
        }
        $this->log((self::isAbility($item) ? $item['label'] : $source->name()).' resolves.');
        if (self::isAbility($item) && ($item['finalChapter'] ?? false)) {
            foreach ($this->watchers($item['controller']) as $permanent) {
                $this->trigger($permanent, 'final_chapter', $item['controller']);
            }
        }
        $this->handleNothing(false);
        if (! self::isAbility($item) && ($item['alt'] ?? '') === 'awaken') {
            $this->awaken($item['controller'], (int) substr((string) current(preg_grep('/^awaken \d+$/', $source->definition()->keywords) ?: ['awaken 0']), 7));
        }
        if (! self::isAbility($item) && $source->zone === GameObject::STACK) {
            $this->spellLeavesStack($source, $item, true);
        }
        // What happens from here on is not caused by it.
        $this->resolving = null;
    }

    /**
     * Gift (rule 702.174): what the promised opponent gets.
     *
     * @param int        $seat   The opponent.
     * @param string     $gift   `card`, `food`, `treasure`, `clue` or `tapped fish`.
     * @param GameObject $source
     *
     * @return void
     */
    private function giveGift(int $seat, string $gift, GameObject $source): void
    {
        $this->log("{$this->players[$seat]->name} gets {$source->name()}'s gift.");
        if ($gift === 'card') {
            $this->applying = true;
            $this->draw($seat, 1);
            $this->applying = false;

            return;
        }
        $token = $gift === 'tapped fish'
            ? Tokens::creature(['Fish'], ['U'], '1', '1')
            : TextParser::artifactToken(ucfirst($gift));
        $this->createToken($token, $seat)->tapped = $gift === 'tapped fish';
    }

    /**
     * Clash (rule 701.23): the player and their opponent each reveal their
     * library's top card; the player wins with a higher mana value. Both
     * cards stay on top.
     *
     * @param int        $seat
     * @param GameObject $source
     *
     * @return bool Whether the player won.
     */
    private function clash(int $seat, GameObject $source): bool
    {
        $values = [];
        $shown = [];
        foreach ([$seat, $this->opponent($seat)] as $player) {
            $top = end($this->players[$player]->library);
            $values[$player] = $top === false ? -1 : $this->objects[$top]->definition()->cost->manaValue();
            $shown[] = $this->players[$player]->name.' reveals '.($top === false ? 'nothing' : $this->objects[$top]->name());
        }
        $won = $values[$seat] > $values[$this->opponent($seat)];
        $this->log("{$source->name()}: clash. ".implode(', ', $shown).". {$this->players[$seat]->name} ".($won ? 'wins' : 'does not win').'.');
        // Asked by `If you win, …` and `If you won, …`.
        $this->happens($won ? 'won_clash' : 'lost_clash', $seat, $source);
        $this->happens($values[$this->opponent($seat)] > $values[$seat] ? 'won_clash' : 'lost_clash', $this->opponent($seat), $source);
        // Both players clash.
        $this->tell('did:clashed', $seat, null, ['how' => $won ? ['win'] : []]);
        $this->tell('did:clashed', $this->opponent($seat), null, ['how' => $values[$this->opponent($seat)] > $values[$seat] ? ['win'] : []]);

        return $won;
    }

    /**
     * Awaken: N +1/+1 counters on a land the player controls, which becomes
     * a 0/0 Elemental creature with haste. The game picks the land: one
     * already awakened, else a tapped one, else any.
     *
     * @param int $seat
     * @param int $n
     *
     * @return GameObject|null The land awakened.
     */
    private function awaken(int $seat, int $n): ?GameObject
    {
        $lands = array_values(array_filter($this->permanents($seat), fn (GameObject $o) => $o->definition()->isLand()));
        usort($lands, fn (GameObject $a, GameObject $b) => [$b->awakened, $b->tapped] <=> [$a->awakened, $a->tapped]);
        if ($lands === [] || $n <= 0) {
            return null;
        }
        $land = $lands[0];
        $this->putCounters($land, '+1/+1', $n);
        $land->awakened = true;
        $this->log("Awaken {$n}: {$land->name()} becomes a 0/0 Elemental creature with haste and gets {$n} +1/+1 counters.");

        return $land;
    }

    /**
     * Puts a spell that has resolved or been countered into its owner's
     * graveyard, or exile when it was cast with flashback (rule 702.34a), or
     * resolved after being cast from its owner's hand with rebound (rule 702.88a).
     *
     * @param GameObject $object
     * @param array      $item
     * @param bool       $resolved
     *
     * @return void
     */
    private function spellLeavesStack(GameObject $object, array $item, bool $resolved = false): void
    {
        if ($resolved && ($item['fromHand'] ?? false) && in_array('rebound', $object->printed()->keywords, true)) {
            $this->moveTo($object, GameObject::EXILE);
            $object->rebound = true;
            $this->log("{$object->name()} is exiled with rebound.");

            return;
        }
        if ($resolved && $object->face === 'adventure' && ! ($item['flashback'] ?? false)) {
            $this->leavesOnAdventure($object, $item['controller']);

            return;
        }
        // Haunt (rule 702.55): a haunt spell is exiled haunting a creature as it resolves.
        if ($resolved && in_array('haunt', $object->printed()->keywords, true) && $this->haunt($object, $item['controller'], true)) {
            return;
        }
        // Paradigm: exiled, to be copied at the beginning of each of its owner's first main phases.
        if ($resolved && in_array('paradigm', $object->printed()->keywords, true)) {
            $this->moveTo($object, GameObject::EXILE);
            $object->exiledBy = 'paradigm';
            $this->log("{$object->name()} is exiled (paradigm).");

            return;
        }
        // Cipher (rule 702.99): exiled encoded on the controller's strongest creature.
        if ($resolved && ! ($item['flashback'] ?? false) && in_array('cipher', $object->printed()->keywords, true)
            && ($creatures = array_filter($this->permanents($item['controller']), fn (GameObject $o) => $this->isCreature($o))) !== []) {
            usort($creatures, fn (GameObject $a, GameObject $b) => $this->power($b) <=> $this->power($a));
            $this->moveTo($object, GameObject::EXILE);
            $object->exiledBy = 'cipher';
            $creatures[0]->encoded[] = $object->id;
            $this->log("{$object->name()} is encoded on {$creatures[0]->name()}.");

            return;
        }
        if ($resolved && ($item['toHand'] ?? false)) {
            $this->moveTo($object, GameObject::HAND);
            $this->log("{$object->name()} returns to {$this->players[$object->owner]->name}'s hand.");

            return;
        }
        if ($resolved && isset($item['under'])) {
            $this->moveTo($object, GameObject::LIBRARY);
            $this->underTheTop($object, $item['under']);
            $this->log("{$object->name()} is put into {$this->players[$object->owner]->name}'s library.");

            return;
        }
        if ($resolved && ($item['buyback'] ?? false) && ! ($item['flashback'] ?? false)) {
            $this->moveTo($object, GameObject::HAND);
            $this->log("{$object->name()} returns to {$this->players[$object->owner]->name}'s hand (buyback).");

            return;
        }
        if ($resolved && ! ($item['flashback'] ?? false) && $this->goesAsSaid($object, $item)) {
            return;
        }
        // `Shuffle CARDNAME into its owner's library.` as the spell's last instruction.
        if ($resolved && ! ($item['flashback'] ?? false) && in_array('shuffle_self', array_column($object->definition()->effects, 'type'), true)) {
            $this->moveTo($object, GameObject::LIBRARY);
            $this->shuffle($object->owner);
            $this->log("{$object->name()} is shuffled into {$this->players[$object->owner]->name}'s library.");

            return;
        }
        // `If that spell would be put into a graveyard, put it on the bottom of its owner's library instead.`
        if (! ($item['flashback'] ?? false) && in_array('then bottom', $item['riders'] ?? [], true)) {
            $this->backToLibrary($object->id, false);
            $this->log("{$object->name()} goes on the bottom of {$this->players[$object->owner]->name}'s library.");

            return;
        }
        $this->moveTo($object, ($item['flashback'] ?? false) ? GameObject::EXILE : GameObject::GRAVEYARD);
    }

    /**
     * The current engine-owned decision and its legal options.
     *
     * @return array|null
     */
    public function choiceAwaiting(): ?array
    {
        return $this->pendingChoice;
    }

    /**
     * Finishes a scry or surveil (rules 701.22 and 701.25): the chosen cards
     * go to the bottom of the library (scry) or into the graveyard
     * (surveil), and the rest stay on top in the same order. Then the spell
     * or ability goes on resolving.
     *
     * @param int   $seat
     * @param int[] $away
     *
     * @return void
     */
    public function arrange(int $seat, array $away): void
    {
        $choice = $this->pendingChoice;
        if ($choice === null || $choice['seat'] !== $seat || ! in_array($choice['type'], ['scry', 'surveil'], true) || $this->stage !== self::PLAYING) {
            throw new GameException('You have nothing to scry or surveil.');
        }
        $away = array_values(array_unique(array_map('intval', $away)));
        foreach ($away as $id) {
            if (! in_array($id, $choice['cards'], true)) {
                throw new GameException('Choose only among the cards you are looking at.');
            }
        }
        $player = $this->players[$seat];
        foreach ($away as $id) {
            $object = $this->objects[$id];
            if ($choice['type'] === 'scry') {
                $this->removeFromZone($object);
                $object->moveTo(GameObject::LIBRARY);
                array_unshift($player->library, $id);
            } else {
                $this->moveTo($object, GameObject::GRAVEYARD);
            }
        }
        $count = count($choice['cards']);
        $kept = $count - count($away);
        $this->pendingChoice = null;
        $this->log(
            isset($choice['explores']) ? "{$choice['explores']} leaves the card it revealed ".($kept === 1 ? 'on top.' : 'in the graveyard.') : "{$player->name} ".($choice['type'] === 'scry' ? 'scries' : 'surveils')." {$count}: {$kept} on top, ".count($away).($choice['type'] === 'scry' ? ' on the bottom' : ' into the graveyard').'.',
            $seat,
            "{$choice['type']} {$kept}/{$count}",
        );
        if (! isset($choice['explores'])) {
            // `Then for each card you put on top of your library, …`
            $this->happened[] = ['topped', $seat, $kept, ''];
            // `Whenever you choose to put one or more cards on the bottom of your library while scrying, …`
            if ($choice['type'] === 'scry' && $away !== []) {
                $this->tell('did:sank', $seat, null, ['amount' => count($away)]);
            }
        }
        $resume = $choice['resume'];
        $this->runSteps($resume['item'], $resume['steps'], $resume['self']);
        $this->settle();
    }

    /**
     * Answers which cards of a library are taken: those found by a search
     * (see {@see Searches}) or among its top cards (see {@see TopCards}). A split land search first selects up to two
     * lands, then chooses which of two enters tapped; the other goes to hand.
     * Then the spell or ability goes on resolving.
     *
     * @param int   $seat
     * @param int[] $ids
     *
     * @return void
     */
    public function take(int $seat, array $ids): void
    {
        $choice = $this->pendingChoice;
        if ($choice === null || $choice['type'] !== 'look' || $choice['seat'] !== $seat || $this->stage !== self::PLAYING) {
            throw new GameException('You are not looking at any cards.');
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $least = $choice['may'] ? 0 : $choice['take'];
        if (count($ids) < $least || count($ids) > $choice['take']) {
            throw new GameException($least === $choice['take'] ? "Choose {$choice['take']} of the cards." : "Choose up to {$choice['take']} of the cards.");
        }
        foreach ($ids as $id) {
            if (! in_array($id, $choice['eligible'], true)) {
                throw new GameException('You can\'t take that card.');
            }
        }
        if (isset($choice['search'])) {
            $this->takeFound($choice, $ids);

            return;
        }
        if (isset($choice['top'])) {
            $this->takeTop($choice, $ids);

            return;
        }
        if (($choice['to'] ?? null) === 'split') {
            if ($ids !== []) {
                $this->log($this->players[$seat]->name.' reveals '.implode(' and ', array_map(fn (int $id) => $this->objects[$id]->name(), $ids)).'.');
            }
            if (count($ids) === 2) {
                $this->pendingChoice = array_replace($choice, ['cards' => $ids, 'eligible' => $ids, 'take' => 1, 'may' => false, 'rest' => 'split', 'to' => 'tapped']);

                return;
            }
        }
        $player = $this->players[$seat];
        $to = $choice['to'] ?? 'hand';
        $this->pendingChoice = null;
        foreach ($ids as $id) {
            if ($to === 'top') {
                // The Harbingers: stays in the library, put on top after the shuffle.
                continue;
            }
            if ($to === 'hand') {
                $this->moveTo($this->objects[$id], GameObject::HAND);
            } else {
                // `You may put a land card from among them onto the battlefield tapped.`
                $this->putOntoBattlefield($this->objects[$id], $seat, tapped: in_array($to, ['tapped', 'split'], true));
            }
        }
        $rest = array_values(array_diff($choice['cards'], $ids));
        if ($choice['rest'] === 'split') {
            foreach ($rest as $id) {
                $this->moveTo($this->objects[$id], GameObject::HAND);
            }
            $this->shuffle($seat);
            $this->runSteps($choice['resume']['item'], $choice['resume']['steps'], $choice['resume']['self']);
            $this->settle();

            return;
        }
        // A tutor: the rest stay in the library, which is then shuffled.
        $found = $ids === [] ? null : $this->objects[$ids[0]]->name();
        $this->log("{$player->name} searches their library".($found === null ? ' and takes nothing.' : (($choice['reveal'] ?? true) ? ' for '.$found.'.' : '.')), $seat);
        if ($found !== null && ! ($choice['reveal'] ?? true)) {
            $this->note("{$player->name} finds {$found}.", $seat);
        }
        $this->searched($seat, $seat);
        if ($to === 'top' && $ids !== []) {
            $player->library = [...array_values(array_diff($player->library, $ids)), ...$ids];
        }
        $this->runSteps($choice['resume']['item'], $choice['resume']['steps'], $choice['resume']['self']);
        $this->settle();
    }

    /**
     * An effect on all of something as one on as many of them as it says,
     * picked at random; `-1` for all but one.
     *
     * @return array|null Null when there are none.
     */
    private function atRandom(array $effect, GameObject $source, int $controller, int $x): ?array
    {
        $group = Selector::group($effect['all']);
        $all = array_map(fn (GameObject $object) => $object->id, array_values($this->selected($group, $controller, $source)));
        $picked = array_slice($this->random()->shuffleArray($all), 0, $effect['random'] === 'X' ? $x : $effect['random']);

        return $picked === [] ? null
            : ['all' => (Selector::mentions($group, 'graveyard') ? 'graveyard&' : '').implode('|', array_map(fn (int $id) => "id:{$id}", $picked))] + array_diff_key($effect, ['random' => true]);
    }

    /** Apply an effect's tap or untap to one permanent, including stun replacement. */
    private function setTappedByEffect(GameObject $object, bool $tapped): void
    {
        if (! $tapped && $object->tapped && $this->hasKeyword($object, "can't become untapped")) {
            return;
        }
        if (! $tapped && $object->tapped && $object->counter('stun') > 0) {
            $this->takeOff($object, 'stun', 1);
            $this->emit(GameEvent::COUNTERS_CHANGED, ['id' => $object->id, 'kind' => 'stun', 'delta' => -1, 'total' => $object->counter('stun')]);
        } else {
            $wasTapped = $object->tapped;
            if ($tapped && ! $object->tapped) {
                $this->happens('tapped', $object->controller, $object);
                $this->tappers[$object->id] = $this->doer;
            }
            $object->tapped = $tapped;
            if ($wasTapped !== $tapped) {
                $this->emit(GameEvent::TAPPED_CHANGED, ['id' => $object->id, 'tapped' => $tapped]);
            }
        }
    }

    /**
     * Does one effect of a resolving spell or ability.
     *
     * @param array           $effect     See {@see TextParser::effect()}.
     * @param GameObject      $source
     * @param GameObject|null $self
     * @param int             $controller
     * @param int             $x
     * @param string|null     $target
     * @param int|null        $sourceIncarnation Resolving source identity, retained through nested effects.
     *
     * @return bool Whether it waits for a player's choice.
     */
    private function applyEffect(array $effect, GameObject $source, ?GameObject $self, int $controller, int $x, ?string $target, ?int $sourceIncarnation = null): bool
    {
        // `At the beginning of each opponent's upkeep, that player loses 1 life.`: the player the trigger names; see trigger().
        if (isset($effect['player'])) {
            $target = "p:{$effect['player']}";
        }
        if ($effect['toEnchanted'] ?? false) {
            $target = $self?->enchantedPlayer === null ? null : "p:{$self->enchantedPlayer}";
            if ($target === null) {
                return false;
            }
        }
        if (($effect['sameTarget'] ?? false) && $target !== null && isset($this->followed[$target])) {
            $target = $this->followed[$target];
        }
        // `Put target creature card … onto the battlefield …. That creature deals damage equal to its power to …`
        if (is_string($effect['with'] ?? null) && isset($this->followed[$effect['with']])) {
            $effect['with'] = $this->followed[$effect['with']];
        }
        $effect = $this->settled(self::knowingX($effect, $x), $source, $controller, $target, $sourceIncarnation);
        // `Destroy each creature with mana value X or less.`: what a selector counts, as it is now.
        foreach ($effect as $key => $value) {
            if (is_string($value) && (str_contains($value, '_#') || str_contains($value, '_is_chosen'))) {
                $effect[$key] = $this->countedOut($value, $source, $controller, $x, $sourceIncarnation, $target);
                $effect += str_contains($value, '_#either') ? ['either' => true] : [];
            }
        }
        // `Return two cards at random from your graveyard to your hand.`
        if (isset($effect['random'], $effect['all'])) {
            if (($effect = $this->atRandom($effect, $source, $controller, $x)) === null) {
                return false;
            }
        }
        // `Attach an Equipment you control to that creature.`: which one that is, before the Equipment is chosen; see AttachText.
        foreach (in_array($effect['type'], ['attach', 'attach_to', 'fight', 'damage', 'must_block_source', 'exchange'], true) ? ['with', 'onto'] : [] as $key) {
            // `Enchanted creature fights …`; see FightText.
            if (($effect[$key] ?? null) === 'host') {
                $effect[$key] = ($host = $this->objects[$source->attachedTo ?? -1] ?? null) === null ? null : "o:{$host->id}:{$host->incarnation}";
                $target = ($effect['toController'] ?? false) ? $effect[$key] : $target;
            } elseif (($effect[$key] ?? null) === 'that') {
                $effect[$key] = isset($effect['thatObject']) ? "o:{$effect['thatObject']}:".($effect['thatIncarnation'] ?? $this->objects[$effect['thatObject']]->incarnation) : $target;
                $effect = array_diff_key($effect, ['thatObject' => true, 'thatIncarnation' => true, 'sameTarget' => true]);
            }
        }
        // `Put a +1/+1 counter on a creature you control.`: not targeted, chosen as it resolves.
        if (isset($effect['among'])) {
            $cards = array_values(array_map(fn (GameObject $o) => $o->id, $this->selected(Selector::group($effect['among']), $controller, $source)));
            // `Attach target Aura attached to a creature to another creature.`
            if (isset($effect['apart'])) {
                $aimed = $this->targetObject((string) $target);
                $host = $effect['apart'] === 'theirs' ? $aimed : $this->objects[$aimed?->attachedTo ?? -1] ?? null;
                $gear = $effect['apart'] !== 'theirs' ? array_filter([$aimed]) : ($host === null ? [] : $this->gearOn($host, $effect['gear']));
                $cards = array_values(array_filter($cards, fn (int $id) => $host !== null && $id !== $host->id && array_filter($gear, fn (GameObject $one) => $this->canBeAttached($one, $this->objects[$id])) !== []
                    && ($effect['apart'] === 'any' || $this->objects[$id]->controller === $host->controller)));
            }
            // `Tap any number of untapped creatures you control.`: one after another, until its player stops.
            if (isset($effect['several'])) {
                $cards = array_values(array_diff($cards, $effect['had'] ?? []));
                if ($cards === [] || $effect['several'] === 0) {
                    return false;
                }
                $this->askForOne($controller, $source, 'several', $cards, ! ($effect['must'] ?? false), $effect);

                return true;
            }
            $then = array_diff_key($effect, ['among' => true, 'random' => true]);
            if (isset($effect['random'])) {
                $cards = array_slice($this->random()->shuffleArray($cards), 0, 1);
            }
            if (count($cards) > 1) {
                $this->askForOne($controller, $source, 'one', $cards, false, $then);

                return true;
            }

            return $cards !== [] && $this->applyEffect($then, $source, $self, $controller, $x, "o:{$cards[0]}:{$this->objects[$cards[0]]->incarnation}", $sourceIncarnation);
        }
        // `… gains your choice of flying or haste`: chosen as it resolves.
        if (($oneOf = self::oneOfIn($effect)) !== null) {
            $this->askForOneOf($controller, $source, $oneOf, $effect, $target);

            return true;
        }
        $sameSource = $source->zone === GameObject::BATTLEFIELD && ($sourceIncarnation === null || $source->incarnation === $sourceIncarnation);
        $sourceStatistics = $source->lastKnownStatistics[$sourceIncarnation ?? $source->incarnation] ?? null;
        $amount = match ($effect['amount'] ?? 0) {
            'X' => $x,
            // `Look at the top X cards of your library, where X is the number of lands you control.`
            'lands' => count(array_filter($this->permanents($controller), fn (GameObject $o) => $o->definition()->isLand())),
            // `… equal to the number of Mountains you control.`
            'yours:lands', 'yours:creatures', 'yours:artifacts', 'yours:enchantments' => $this->countYours($controller, rtrim(substr($effect['amount'], 6), 's')),
            'yours:Forests', 'yours:Islands', 'yours:Mountains', 'yours:Plains', 'yours:Swamps' => count(array_filter($this->permanents($controller), fn (GameObject $o) => in_array($effect['amount'] === 'yours:Plains' ? 'Plains' : rtrim(substr($effect['amount'], 6), 's'), $o->definition()->subtypes, true))),
            // Swords to Plowshares: `… gains life equal to its power.`, as it last was (rule 608.2h).
            'target_power', 'target_toughness' => max(0, $this->statistic(substr($effect['amount'], 7), $target)),
            'self_power' => max(0, $sameSource ? $this->power($source) : ($sourceStatistics['power'] ?? (int) $source->definition()->power)),
            'self_toughness' => max(0, $sameSource ? $this->toughness($source) : ($sourceStatistics['toughness'] ?? (int) $source->definition()->toughness)),
            default => (int) ($effect['amount'] ?? 0),
        };
        // `Draw a card for each creature you control.`: counted as it resolves.
        if (isset($effect['per'])) {
            // `Target opponent loses life equal to the number of cards in their hand.`: the targeted player's hand.
            $amount *= $effect['per'] === 'their_hand' ? (str_starts_with((string) $target, 'p:') ? count($this->players[(int) substr((string) $target, 2)]->hand) : 0)
                // `it gets +1/+1 for each other creature you control`: other than what gets it.
                : $this->perCount($controller, (string) $effect['per'], $this->objects[$effect['thatObject'] ?? -1] ?? $source);
        }
        $opponents = array_filter(array_keys($this->players), fn (int $seat) => $seat !== $controller);
        $affected = match (true) {
            // `Whenever a creature an opponent controls dies, exile it.`: the card it became, or what it was for a copy.
            isset($effect['thatGone']) => ($that = $this->objects[$effect['thatObject']] ?? null)?->incarnation === $effect['thatGone'] && (in_array($that->zone, [GameObject::GRAVEYARD, GameObject::EXILE], true) || in_array($effect['type'], ['later', ...self::COPIES], true) || $effect['type'] === 'exile' && $that->zone === GameObject::STACK) ? $that : null,
            isset($effect['thatCard']) => ($that = $this->objects[$effect['thatObject']] ?? null)?->incarnation === $effect['thatCard'] && $that->zone !== GameObject::GONE ? $that : null,
            isset($effect['thatObject']) => ($that = $this->objects[$effect['thatObject']] ?? null) !== null && ($that->zone === GameObject::BATTLEFIELD || ($effect['type'] === 'exile' && $that->zone === GameObject::STACK))
                && (! isset($effect['thatIncarnation']) || $that->incarnation === $effect['thatIncarnation']) ? $that : null,
            isset($effect['graveyardSelf']) => in_array($source->zone, [GameObject::GRAVEYARD, GameObject::EXILE, GameObject::HAND], true) && $source->incarnation === $effect['graveyardSelf'] ? $source : null,
            isset($effect['followed']) => $self ?? ($source->zone === GameObject::GRAVEYARD && $source->incarnation === ($sourceIncarnation ?? $source->incarnation) + 1 ? $source : null),
            (bool) ($effect['self'] ?? false) => $self,
            (bool) ($effect['enchanted'] ?? false) => $this->wornBy($source, $self, $sourceIncarnation),
            default => $target === null ? null : $this->targetObject($target),
        };

        // What is done to `either of them` leaves both of them to choose from.
        $this->handleNext($effect['type'], OptionalChoices::has($effect['type']) || isset($effect['either']) ? null : $affected);

        // Every "you may …" decision: its controller answers through chooseOptional().
        if ($effect['type'] === 'optional_cost' && self::leavesX($effect)) {
            $this->askForWord($controller, $source, 'x', ['no', ...array_map('strval', $this->optionalXs($controller, $source, $effect, $target))], $effect);
            $this->pendingChoice['aim'] = $target;

            return true;
        }
        if (OptionalChoices::has($effect['type'])) {
            $this->pendingChoice = [
                'type' => $effect['type'], 'id' => $this->nextChoiceId++, 'seat' => $effect['payer'] ?? $controller,
                'object' => $source->id, 'incarnation' => $sourceIncarnation ?? $source->incarnation,
            ] + (OptionalChoices::KINDS[$effect['type']]['targeted'] ? ['target' => $target] : []) + [
                'label' => $source->name(), 'options' => ['accept', 'decline'],
            ] + ($effect['type'] === 'optional_cost' ? ['aim' => $target] + array_intersect_key($effect, ['text' => 1, 'mana' => 1, 'items' => 1, 'then' => 1, 'else' => 1, 'payer' => 1, 'waterbend' => 1]) : [])
                + ($effect['type'] === 'optional_source_counter' ? ['counterKind' => $effect['kind'] ?? '+1/+1'] : []);

            return true;
        }

        if (($method = EffectTable::METHODS[$effect['type']] ?? null) !== null) {
            $this->{$method}(new EffectContext($effect, $source, $self, $controller, $x, $target, $sourceIncarnation, $amount, $opponents, $affected));
        }

        return $this->pendingChoice !== null;
    }

    /**
     * Puts the top cards of a player's library into their graveyard (rule 701.13).
     *
     * @param int $seat
     * @param int $count
     *
     * @return void
     */
    private function mill(int $seat, int $count): void
    {
        // `If an opponent would mill one or more cards, they mill twice that many cards instead.`
        $others = $count > 0 ? array_filter($this->permanents(), fn (GameObject $o) => $o->controller !== $seat) : [];
        foreach ($others as $permanent) {
            $count += $this->keywordAmount($permanent, 'opponents mill plus');
        }
        foreach ($others as $permanent) {
            $count = min(count($this->players[$seat]->library), $count * max(1, $this->keywordAmount($permanent, 'opponents mill times')));
        }
        [$milled, $this->lastMilled] = [[], []];
        for ($i = 0; $i < $count && $this->players[$seat]->library !== []; $i++) {
            $object = $this->objects[end($this->players[$seat]->library)];
            $this->moveTo($object, GameObject::GRAVEYARD);
            $milled[] = $object->name();
            $this->lastMilled[] = $object->id;
            $this->happens('milled', $seat, $object);
        }
        $this->log("{$this->players[$seat]->name} mills ".($milled === [] ? 'nothing' : implode(', ', $milled)).'.');
        foreach ($milled === [] ? [] : $this->watchers($seat) as $permanent) {
            $this->trigger($permanent, 'you_mill', $seat);
        }
    }

    /**
     * Empower Jace: loyalty counters on a Jace token the player controls,
     * creating one first if they have none.
     *
     * @param int $seat
     * @param int $amount
     *
     * @return void
     */
    private function empowerJace(int $seat, int $amount): void
    {
        $jace = null;
        foreach ($this->permanents($seat) as $object) {
            if (($object->card['token'] ?? false) && $object->definition()->isPlaneswalker() && in_array('Jace', $object->definition()->subtypes, true)) {
                $jace = $object;
                break;
            }
        }
        if ($jace === null) {
            $jace = $this->createToken([
                'name' => 'Jace Token', 'type' => 'Token Planeswalker — Jace', 'types' => ['Planeswalker'], 'subtypes' => ['Jace'], 'colors' => ['U'],
                'loyalty' => '0', 'text' => "−1: Surveil 1.\n−3: Draw a card.", 'manaCost' => null,
            ], $seat);
        }
        $this->putCounters($jace, 'loyalty', $amount);
        $this->log("{$this->players[$seat]->name} empowers Jace {$amount}.");
    }

    /**
     * Searches a player's library for a land and shuffles (rule 701.19).
     * The game picks a basic land of the color the hand needs most that
     * their lands make least.
     *
     * @param int    $seat
     * @param string $find `basic land` or a basic land type.
     * @param string $to   `hand`, `battlefield` or `tapped`.
     *
     * @return void
     */
    private function searchForLand(int $seat, string $find, string $to, int $count = 1): void
    {
        // `up to N`: each land is picked like a single search; Cultivate puts the first onto the battlefield tapped and the second into hand.
        if ($count > 1) {
            for ($i = 0; $i < $count; $i++) {
                $this->searchForLand($seat, $find, $to === 'split' ? ($i === 0 ? 'tapped' : 'hand') : $to);
            }

            return;
        }
        $player = $this->players[$seat];
        $found = array_values(array_filter($this->searchable($seat, $seat), function (int $id) use ($find) {
            $card = $this->objects[$id]->definition();

            return ! in_array($id, array_column($this->pendingEntries, 'object'), true) && $card->isLand() && ($find === 'basic land' ? in_array('Basic', $card->supertypes, true) : in_array($find, $card->subtypes, true));
        }));
        if ($found === []) {
            $this->log("{$player->name} searches their library and finds nothing.");
            $this->searched($seat, $seat);

            return;
        }
        $need = [];
        foreach ($player->hand as $id) {
            foreach (str_split(preg_replace('/[^WUBRG]/', '', (string) ($this->objects[$id]->definition()->card['manaCost'] ?? ''))) as $color) {
                $need[$color] = ($need[$color] ?? 0) + 1;
            }
        }
        foreach ($this->permanents($seat) as $object) {
            foreach ($object->definition()->manaAbility['colors'] ?? [] as $color) {
                $need[$color] = ($need[$color] ?? 0) - 1;
            }
        }
        usort($found, fn (int $a, int $b) => max(array_map(fn ($c) => $need[$c] ?? 0, $this->objects[$b]->definition()->manaAbility['colors'] ?? ['C']))
            <=> max(array_map(fn ($c) => $need[$c] ?? 0, $this->objects[$a]->definition()->manaAbility['colors'] ?? ['C'])));
        $land = $this->objects[$found[0]];
        // `… then shuffle and put that card on top.`
        if ($to === 'top') {
            $player->library = array_values(array_diff($player->library, [$land->id]));
            $this->searched($seat, $seat);
            $player->library[] = $land->id;
            $this->log("{$player->name} searches their library for {$land->name()} and puts it on top.");

            return;
        }
        if ($to === 'hand') {
            $this->moveTo($land, GameObject::HAND);
        } else {
            $this->putOntoBattlefield($land, $seat, tapped: $to === 'tapped');
        }
        $this->log("{$player->name} searches their library for {$land->name()} and puts it ".($to === 'hand' ? 'into their hand' : 'onto the battlefield'.($to === 'tapped' ? ' tapped' : '')).'.');
        $this->searched($seat, $seat);
    }

    /**
     * Creates a creature token (rule 111): it is owned by the player who
     * created it and enters the battlefield like any permanent.
     *
     * @param array $token      Card data from {@see TextParser}.
     * @param int   $controller
     * @param array $entryState State applied by the existing permanent-entry path.
     * @param bool  $transformed Whether a transforming copy enters back face up.
     *
     * @return GameObject
     */
    private function createToken(array $token, int $controller, array $entryState = [], bool $transformed = false): GameObject
    {
        $controller = $this->tokenControllerInstead($controller);
        if (! $this->creatingTokens && ($made = $this->tokensInstead($controller, $token, 1)) !== [[$token, 1, true]]) {
            // One made by itself: twice that many, or something else, is created all the same.
            $this->creatingTokens = true;
            $first = null;
            foreach ($made as [$card, $many, $own]) {
                for ($i = 0; $i < $many; $i++) {
                    $one = $own ? $this->createToken($card, $controller, $entryState, $transformed && $card === $token) : $this->createToken($card, $controller);
                    $first ??= $one;
                }
            }
            $this->creatingTokens = false;
            foreach ($this->watchers($controller) as $permanent) {
                $this->trigger($permanent, 'you_create_tokens', $controller);
            }

            return $first;
        }
        $object = new GameObject($this->nextId++, $controller, ['token' => true] + $token, GameObject::GONE);
        $this->objects[$object->id] = $object;
        $this->putOntoBattlefield($object, $controller, transformed: $transformed, entryState: $entryState);
        $this->happens('created', $controller, $object);
        // `Whenever you create a (creature) token, …`; `… one or more tokens, …` once per batch.
        foreach ($this->watchers($controller) as $permanent) {
            $this->trigger($permanent, 'you_create_token', $controller, null, $object->id);
            if (! $this->creatingTokens) {
                $this->trigger($permanent, 'you_create_tokens', $controller);
            }
        }

        return $object;
    }

    // ----------------------------------------------------------------------
    // Triggered and activated abilities
    // ----------------------------------------------------------------------

    /**
     * Whether a stack item is an ability rather than a spell.
     *
     * @param array $item
     *
     * @return bool
     */
    public static function isAbility(array $item): bool
    {
        return ($item['kind'] ?? 'spell') === 'ability';
    }

    /** Whether this stack entry itself, rather than an ability's source, is uncounterable. */
    private function stackItemUncounterable(array $item): bool
    {
        return ($item['uncounterable'] ?? false) || in_array('uncounterable', $item['riders'] ?? [], true) || (! self::isAbility($item)
            && $this->hasKeyword($this->objects[$item['object']], "can't be countered")) || $this->isCertain($item);
    }

    /**
     * Removes exactly one stack entry. Only a card spell moves its underlying
     * object; an ability or ability-shaped spell copy never moves its source.
     *
     * @param int      $stackId
     * @param string   $to
     * @param int|null $by      Whose spell or ability counters it.
     *
     * @return array|null The removed entry, or null if absent, stale or uncounterable.
     */
    private function counterStackItem(int $stackId, string $to = GameObject::GRAVEYARD, ?int $by = null): ?array
    {
        foreach ($this->stack as $index => $item) {
            if ($item['id'] !== $stackId) {
                continue;
            }
            $object = $this->objects[$item['object']];
            if ((! self::isAbility($item) && ($object->zone !== GameObject::STACK || $object->incarnation !== $item['incarnation']))
                || $this->stackItemUncounterable($item)) {
                return null;
            }
            array_splice($this->stack, $index, 1);
            $name = self::isAbility($item) ? $item['label'] : $object->name();
            $this->log("{$name} is countered.", null, "{$name} countered");
            if (! self::isAbility($item)) {
                if ($by !== null && $by !== $item['controller']) {
                    $this->happens('thwarted', $item['controller'], $object);
                }
                $this->happens('foiled', $item['controller'], $object);
                $this->tell('one:countered', $item['controller'], $object, ['whose' => $by]);
                if ($to !== GameObject::GRAVEYARD) {
                    // One cast from a graveyard for its flashback cost is exiled instead of going anywhere else.
                    $this->moveTo($object, ($item['flashback'] ?? false) ? GameObject::EXILE : $to);
                } else {
                    $this->spellLeavesStack($object, $item);
                    $this->touch($object);
                }
            }

            return $item;
        }

        return null;
    }

    /**
     * The kinds of target effects need, in order.
     *
     * @param array[] $effects
     *
     * @return string[]
     */
    private static function targetKindsOf(array $effects): array
    {
        return array_values(array_map(fn (array $effect) => $effect['target'], array_filter($effects, fn (array $effect) => isset($effect['target']))));
    }

    /**
     * Effects with one of each for every target of `X target creatures`; see {@see XText}.
     *
     * @param array[]                 $effects
     * @param int                     $x       The X that was paid.
     * @param (\Closure(array): int)|null $count   How many targets an effect with `targets` has.
     *
     * @return array[]
     */
    public static function forX(array $effects, int $x, ?\Closure $count = null): array
    {
        $all = [];
        $divided = 0;
        foreach ($effects as $effect) {
            // `with total mana value X or less`
            if (isset($effect['agree'])) {
                $effect['agree'] = preg_replace('/(?<= )X$/', (string) $x, $effect['agree']);
            }
            // `X damage divided … among any number of targets`: no more of them than there is to divide.
            if ($effect['type'] === 'divided' && ($most = self::plainly($effect, $x)) !== null) {
                if ($divided++ < $most) {
                    $all[] = (isset($effect['distinctTargets']) && is_int($effect['distinctTargets']) ? ['distinctTargets' => min($most, $effect['distinctTargets'])] : []) + $effect;
                }

                continue;
            }
            if (($effect['distinctTargets'] ?? null) !== 'X') {
                $all[] = $effect;

                continue;
            }
            $n = min(self::MOST_TARGETS, max(0, isset($effect['targets']) ? ($count === null ? 0 : $count($effect)) : (isset($effect['twice']) ? 2 * $x : $x)));
            $one = array_diff_key($effect, ['distinctTargets' => true, 'twice' => true, 'targets' => true, 'more' => true]);
            for ($i = 0; $i < $n; $i++) {
                array_push($all, $i === 0 ? ['distinctTargets' => $n] + $one : $one, ...$effect['more'] ?? []);
            }
        }

        return $all;
    }

    /**
     * First slot of each target clause, indexed by target slot. Repeated
     * targets within a clause must differ; separate clauses may reuse them.
     *
     * @param array[] $effects
     *
     * @return int[]
     */
    public static function targetGroups(array $effects): array
    {
        $groups = [];
        $start = $end = 0;
        foreach ($effects as $effect) {
            if (! isset($effect['target'])) {
                continue;
            }
            $slot = count($groups);
            if ($slot >= $end) {
                $start = $slot;
                $end = $slot + max(1, (int) ($effect['distinctTargets'] ?? 1));
            }
            $groups[] = $start;
        }

        return $groups;
    }

    /**
     * The targets picked so far, with `-` for every other place of `up to three target creatures` once one was left empty.
     *
     * @param array[]  $effects What the targets are for.
     * @param string[] $targets
     *
     * @return string[]
     */
    public static function withoutMore(array $effects, array $targets): array
    {
        $kinds = self::targetKindsOf($effects);
        $groups = self::targetGroups($effects);
        for ($slot = count($targets); $slot > 0 && $targets[$slot - 1] === '-' && $slot < count($kinds) && $groups[$slot] === $groups[$slot - 1] && $kinds[$slot] === $kinds[$slot - 1] && $kinds[$slot][0] === '?'; $slot++) {
            $targets[] = '-';
        }

        return $targets;
    }

    /**
     * A triggered ability's intervening "if" clause (rule 603.4).
     *
     * @param string     $condition  See TextParser::triggered().
     * @param GameObject $source
     * @param int        $controller
     * @param int|null   $incarnation The source's, when it is an ability that resolves.
     *
     * @return bool
     */
    private function conditionMet(string $condition, GameObject $source, int $controller, ?int $incarnation = null): bool
    {
        // What `Otherwise` waits for; see OtherwiseText.
        if (str_starts_with($condition, 'ELSE ')) {
            return ! $this->conditionMet(substr($condition, 5), $source, $controller, $incarnation);
        }
        // Joined conditions, of one join only; see ConditionText.
        foreach ([' OR ' => true, ' AND ' => false] as $join => $enough) {
            if (str_contains($condition, $join)) {
                foreach (explode($join, $condition) as $part) {
                    if ($this->conditionMet($part, $source, $controller, $incarnation) === $enough) {
                        return $enough;
                    }
                }

                return ! $enough;
            }
        }
        // `if it has an odd number of counters on it`, `you control a prime number of lands`
        if (preg_match('/^parity (odd|even|prime) (.+)$/', $condition, $m)) {
            $n = $this->quantity($m[2], $source, $controller, $incarnation);

            return $m[1] === 'prime' ? $n > 1 && array_filter($n > 3 ? range(2, (int) sqrt($n)) : [], fn (int $by) => $n % $by === 0) === [] : $n % 2 === ($m[1] === 'odd' ? 1 : 0);
        }
        // `you've cycled a card named … four or more times this game`; see GamePlayer::$ever.
        if (preg_match('/^ever (\d+) (.+)$/', $condition, $m)) {
            return ($this->players[$controller]->ever[str_replace(' self', " {$source->printed()->name}", $m[2])] ?? 0) >= (int) $m[1];
        }
        // `if the chosen word is Khans`; see ChoiceText.
        if (str_starts_with($condition, 'chosen ')) {
            return $source->chosen === substr($condition, 7);
        }
        // `if CARDNAME is still on the battlefield`, whatever else is done to another one; see LaterText.
        if ($condition === 'still there') {
            return $source->zone === GameObject::BATTLEFIELD;
        }
        // `as long as its controller has no cards in hand`: of what this is attached to, as its controller would say it.
        if (str_starts_with($condition, 'holder ')) {
            $host = $this->objects[$source->attachedTo ?? -1] ?? null;

            return $host?->zone === GameObject::BATTLEFIELD && $this->conditionMet(substr($condition, 7), $host, $host->controller);
        }
        // `if it has no task counters on it`: of the Aura that gives the ability; see QuotedText::byGiver().
        if (preg_match('/^giver (\d+) (.+)$/', $condition, $m)) {
            return isset($this->objects[(int) $m[1]]) && $this->conditionMet($m[2], $this->objects[(int) $m[1]], $controller);
        }
        // `if that player has more life than you`: asked of that player, as they would say it.
        if (preg_match('/^seat (\d) (apart )?(.+)$/', $condition, $m)) {
            return ($m[2] === '' || (int) $m[1] !== $controller) && $this->conditionMet($m[3], $source, (int) $m[1]);
        }
        // `if you haven't completed Tomb of Annihilation`; see Dungeons.
        if (str_starts_with($condition, 'completed ')) {
            return in_array(substr($condition, 10), $this->players[$controller]->dungeons, true);
        }
        // What was so of the turn before: `before happened you lost_life - 1 {any}`.
        if (str_starts_with($condition, 'before ')) {
            $now = [$this->happened, $this->happenedBefore];
            [$this->happened, $this->happenedBefore] = [$this->happenedBefore, []];
            try {
                return $this->conditionMet(substr($condition, 7), $source, $controller, $incarnation);
            } finally {
                [$this->happened, $this->happenedBefore] = $now;
            }
        }
        if (str_starts_with($condition, 'NOT ')) {
            return ! $this->conditionMet(substr($condition, 4), $source, $controller, $incarnation);
        }
        [$kind, $n] = explode(' ', $condition.' 0');
        // `if you control two or more other tapped creatures`: `controls_others {creature&tapped}_2`.
        if (preg_match('/^(opp_|no_|all_)?controls(_others?)? (\{.+\})(?:_(\d+))?$/', $condition, $m)) {
            $n = count(array_filter($this->permanents(), fn (GameObject $o) => ($m[1] === 'all_' || ($o->controller !== $controller) === ($m[1] === 'opp_')) && ($m[2] === '' || $o->id !== $source->id)
                && $this->selects($o, Selector::described($m[3]) ?? 'any', $controller, $source)));

            return $m[1] === 'no_' ? $n === 0 : $n >= (int) ($m[4] ?? 1);
        }
        // `pair hues did milled {not:land}`: whether two of them go together.
        if (preg_match('/^pair (\w+) (?:did (\S+)|exile now) (\{.+\})$/', $condition, $m)) {
            return $this->hasPair($m[1], $m[2] !== '' ? $this->done($m[2], $m[3], $controller) : $this->exiledCards("now {$m[3]}", $source, $controller));
        }
        // `happened you sacrificed other 1 {artifact}`, `gy 2 {instant|sorcery}`, `self {creature}`.
        if (preg_match('/^happened (you|opp|any) ([\w:+\/-]+) (other|-) (\d+) (\{.+\})$/', $condition, $m)) {
            return $this->timesHappened($m[2], $m[1], str_contains($m[5], '_#') ? $this->countedOut($m[5], $source, $controller) : $m[5], $m[3] === 'other' ? $source->id : null, $controller) >= (int) $m[4];
        }
        if (preg_match('/^counts (\d+) (.+)$/', $condition, $m)) {
            return $this->quantity($m[2], $source, $controller, $incarnation) >= (int) $m[1];
        }
        if (preg_match('/^gy (\d+) (\{.+\})$/', $condition, $m)) {
            return $this->perCount($controller, "gy:{$m[2]}", $source) >= (int) $m[1];
        }
        // `that:12 {creature&pow_ge_4}`: what an event was about, once more as its ability resolves; as it was, when it has left.
        if (preg_match('/^that:(\d+) (\{.+\})$/', $condition, $m)) {
            return $this->objects[(int) $m[1]]->zone !== GameObject::BATTLEFIELD || $this->objectFits($this->objects[(int) $m[1]], $m[2], null, $source);
        }
        // `o:12:3 {creature&pow_ge_3}`: one it was told about, as it is or as it was when it left.
        if (preg_match('/^(o:\d+(?::\d+)?) (\{.+\})$/', $condition, $m)) {
            return $this->wasOrIs($m[1], $m[2], $source);
        }
        // `poisoned 3 o:5:2 {any}`: the controller of that one.
        if (preg_match('/^poisoned (\d+) (o:\d+(?::\d+)?) /', $condition, $m)) {
            return ($this->players[$this->statistic('seat', $m[2])]?->poison ?? 0) >= (int) $m[1];
        }
        // What this Aura or Equipment is attached to.
        if (preg_match('/^worn (\{.+\})$/', $condition, $m)) {
            $worn = $this->objects[$source->attachedTo ?? -1] ?? null;

            return $worn?->zone === GameObject::BATTLEFIELD && $this->selects($worn, Selector::described($m[1]) ?? '', $controller, $source);
        }
        // `fact you scried`: something that happened to a player, or that they did, and no object is about.
        if (preg_match('/^fact (you|opp) (\w+)$/', $condition, $m)) {
            return array_filter($this->happened, fn (array $fact) => $fact[0] === $m[2] && ($fact[1] === $controller) === ($m[1] === 'you')) !== [];
        }
        // Faramir: `if you chose a creature other than CARDNAME as your Ring-bearer`.
        if ($condition === 'ring_bearer_other') {
            $bearer = $this->players[$controller]->ringBearer;

            return $bearer !== null && $this->targetObject($bearer)?->id !== $source->id;
        }
        if ($condition === 'cursed') {
            return $source->enchantedPlayer === $controller;
        }
        if (preg_match('/^lost_life (you|opp) (\d+)$/', $condition, $m)) {
            return array_sum(array_map(fn (array $fact) => $fact[0] === 'lost_life' && ($fact[1] === $controller) === ($m[1] === 'you') ? $fact[2] : 0, $this->happened)) >= (int) $m[2];
        }
        if (preg_match('/^self (\{.+\})$/', $condition, $m)) {
            // Whom it dealt damage to is remembered when it was sacrificed as a cost.
            return ($source->zone === GameObject::BATTLEFIELD || str_starts_with($m[1], '{did:hitter:you')) && $this->selects($source, Selector::described($m[1]) ?? '', $controller, $source);
        }
        $you = $this->players[$controller];
        $opponents = array_filter($this->players, fn (GamePlayer $player) => $player->seat !== $controller && ! $player->lost);
        $anyone = fn (array $players, \Closure $fits) => array_filter($players, $fits) !== [];

        return match ($kind) {
            'unprepared' => ! $source->prepared,
            'nontoken' => ! $source->definition()->isToken(),
            'lands' => count(array_filter($this->permanents($controller), fn (GameObject $object) => $object->definition()->is('Land'))) >= (int) $n,
            'died' => $this->diedTurn === $this->turn && $this->died >= (int) $n,
            'gained' => $this->players[$controller]->gainedTurn === $this->turn && $this->players[$controller]->gained >= (int) $n,
            'creatures' => count(array_filter($this->permanents($controller), fn (GameObject $object) => $this->isCreature($object))) >= (int) $n,
            'no_creatures' => array_filter($this->permanents($controller), fn (GameObject $object) => $this->isCreature($object)) === [],
            'no_other' => array_filter($this->permanents($controller), fn (GameObject $object) => $object->id !== $source->id && $object->definition()->is((string) $n)) === [],
            'celebration' => $this->players[$controller]->nonlandEnteredTurn === $this->turn && $this->players[$controller]->nonlandEntered >= 2,
            'cast_this_game' => $this->players[$controller]->castTurn > 0,
            'spells_cast' => $this->players[$controller]->castTurn === $this->turn && $this->players[$controller]->cast >= (int) $n,
            'life_le' => $this->players[$controller]->life <= (int) $n,
            'life_lead' => array_filter($this->players, fn (GamePlayer $player) => $player->seat !== $controller && ! $player->lost && $player->life >= $this->players[$controller]->life) === [],
            'legendary_creature' => array_filter($this->permanents($controller), fn (GameObject $object) => $this->isCreature($object) && in_array('Legendary', $object->definition()->supertypes, true)) !== [],
            'no_other_creatures' => array_filter($this->permanents($controller), fn (GameObject $object) => $object->id !== $source->id && $this->isCreature($object)) === [],
            'power_ge' => array_filter($this->permanents($controller), fn (GameObject $object) => $this->isCreature($object) && $this->power($object) >= (int) $n) !== [],
            // Coven: three or more creatures with different powers.
            'coven' => count(array_unique(array_map(fn (GameObject $object) => $this->power($object), array_filter($this->permanents($controller), fn (GameObject $object) => $this->isCreature($object))))) >= 3,
            'artifacts', 'enchantments' => count(array_filter($this->permanents($controller), fn (GameObject $object) => $object->definition()->is(ucfirst(rtrim($kind, 's'))))) >= (int) $n,
            'graveyard' => count($this->players[$controller]->graveyard) >= (int) $n,
            'gy_permanent' => count(array_filter($this->players[$controller]->graveyard, fn (int $id) => $this->objects[$id]->printed()->isPermanentCard())) >= (int) $n,
            'gy_creature', 'gy_land', 'gy_artifact', 'gy_enchantment' => count(array_filter($this->players[$controller]->graveyard, fn (int $id) => $this->objects[$id]->printed()->is(ucfirst(substr($kind, 3))))) >= (int) $n,
            'life' => $this->players[$controller]->life >= (int) $n,
            'your_turn' => $this->active === $controller,
            'in_end_step' => $this->step === Step::End,
            'opponent_turn' => $this->active !== $controller,
            'your_upkeep' => $this->active === $controller && $this->step === Step::Upkeep,
            'your_untap' => $this->active === $controller && $this->step === Step::Untap,
            'upkeep' => $this->step === Step::Upkeep,
            // `step attackers blockers`: any of them.
            'step' => in_array($this->step->value, explode(' ', $condition), true),
            'combat' => $this->step->isCombat(),
            // Of the turn, not of each player; see Turns.
            'first_combat' => $this->combats === 1 && $this->step->isCombat(),
            'first_end' => $this->step === Step::End && $this->phases['now'] === null,
            'extra_turn' => $this->extraTurn,
            'before_blockers' => in_array($this->step, [Step::Untap, Step::Upkeep, Step::Draw, Step::PrecombatMain, Step::BeginCombat, Step::DeclareAttackers], true),
            'attacked' => $this->players[$controller]->attackedTurn === $this->turn,
            'crime' => $this->players[$controller]->crimeTurn === $this->turn,
            'self_attacked' => $source->attackedTurn === $this->turn,
            // Day and night (rule 726): neither until it becomes day.
            'night' => $this->dayNight === 'night',
            // `When CARDNAME enters, if you cast it (from your hand), …`: as it entered.
            'cast_it' => $source->cast !== '',
            'cast_hand' => $source->cast === 'hand',
            'cast_nth' => $this->isNthCast($source, $controller, (int) $n),
            'was_kicked' => $source->kicked || $source->kicks > 0,
            // `cast_as madness`: how, or from where; see GameObject::$castAs.
            'cast_as' => in_array((string) $n, explode(' ', $source->castAs), true),
            'cast_had' => in_array('had:'.crc32($condition), explode(' ', $source->castAs), true),
            'day' => $this->dayNight === 'day',
            'opponent_lost' => array_filter($this->players, fn (GamePlayer $other, int $seat) => $seat !== $controller && $other->lostLifeOnTurn === $this->turn, ARRAY_FILTER_USE_BOTH) !== [],
            'always' => true,
            'main_phase' => $this->active === $controller && in_array($this->step, [Step::PrecombatMain, Step::PostcombatMain], true),
            'attacking' => isset($this->attackers[$source->id]),
            'controls' => array_filter($this->permanents($controller), fn (GameObject $o) => (in_array($n, $o->definition()->subtypes, true) || $o->definition()->is($n))) !== [],
            'opp_controls' => array_filter($this->permanents(), fn (GameObject $o) => $o->controller !== $controller && (in_array($n, $o->definition()->subtypes, true) || $o->definition()->is($n))) !== [],
            'opp_flier' => array_filter($this->permanents(), fn (GameObject $o) => $o->controller !== $controller && $this->isCreature($o) && $this->hasKeyword($o, 'flying')) !== [],
            // `if you control two or more other Elves`.
            'controls_others' => count(array_filter($this->permanents($controller), fn (GameObject $o) => $o->id !== $source->id && (in_array(explode('_', $n)[0], $o->definition()->subtypes, true) || $o->definition()->is(explode('_', $n)[0])))) >= (int) (explode('_', $n)[1] ?? 1),
            'controls_other' => array_filter($this->permanents($controller), fn (GameObject $o) => $o->id !== $source->id && (in_array($n, $o->definition()->subtypes, true) || $o->definition()->is($n))) !== [],
            'not_your_turn' => $this->active !== $controller,
            'cast_noncreature' => $this->players[$controller]->noncreatureCastTurn === $this->turn,
            'void' => $this->nonlandLeftTurn === $this->turn || $this->warpedTurn === $this->turn,
            'hand_le' => count($this->players[$controller]->hand) <= (int) $n,
            'hand_ge' => count($this->players[$controller]->hand) >= (int) $n,
            'opp_life_le' => array_filter($this->players, fn (GamePlayer $player) => $player->seat !== $controller && ! $player->lost && $player->life <= (int) $n) !== [],
            'opp_graveyard' => array_filter($this->players, fn (GamePlayer $player) => $player->seat !== $controller && ! $player->lost && count($player->graveyard) >= (int) $n) !== [],
            'has_counter' => $source->counter('+1/+1') > 0,
            'enchanted', 'equipped' => array_filter($this->attachments($source), fn (GameObject $o) => in_array($kind === 'enchanted' ? 'Aura' : 'Equipment', $o->definition()->subtypes, true)) !== [],
            'attacking_alone' => array_keys($this->attackers) === [$source->id],
            'alone' => array_filter($this->permanents($controller), fn (GameObject $o) => $o->id !== $source->id && $this->isCreature($o)) === [],
            'delirium' => count(array_filter(['Artifact', 'Battle', 'Creature', 'Enchantment', 'Instant', 'Kindred', 'Land', 'Planeswalker', 'Sorcery'], fn (string $type) => array_filter($this->players[$controller]->graveyard, fn (int $id) => $this->objects[$id]->definition()->is($type)) !== [])) >= (int) $n,
            'permanent_types' => count(array_filter(['Artifact', 'Battle', 'Creature', 'Enchantment', 'Land', 'Planeswalker'], fn (string $type) => array_filter($this->players[$controller]->graveyard, fn (int $id) => $this->objects[$id]->printed()->is($type)) !== [])) >= (int) $n,
            'always' => true,
            'untapped' => ! $source->tapped,
            'tapped' => $source->tapped,
            'library_le' => count($this->players[$controller]->library) <= (int) $n,
            'opp_library_le' => count($this->players[$this->opponent($controller)]->library) <= (int) $n,
            'no_hands' => array_filter($this->players, fn (GamePlayer $player) => $player->hand !== []) === [],
            'full_party' => $this->partySize($controller) >= 4,
            'attack_power' => array_sum(array_map(fn (int $id) => isset($this->objects[$id]) ? $this->power($this->objects[$id]) : 0, array_keys($this->attackers))) >= (int) $n,
            'total_power' => array_sum(array_map(fn (GameObject $o) => $this->power($o), array_filter($this->permanents($controller), fn (GameObject $o) => $this->isCreature($o)))) >= (int) $n,
            'total_toughness' => array_sum(array_map(fn (GameObject $o) => $this->toughness($o), array_filter($this->permanents($controller), fn (GameObject $o) => $this->isCreature($o)))) >= (int) $n,
            'attackers' => $this->players[$controller]->attackedTurn === $this->turn && $this->attackedWith >= (int) $n,
            'hand_behind' => array_filter($this->players, fn (GamePlayer $player) => $player->seat !== $controller && ! $player->lost && count($player->hand) > count($this->players[$controller]->hand)) !== [],
            'lands_behind' => array_filter($this->players, fn (GamePlayer $player) => $player->seat !== $controller && ! $player->lost && $this->countYours($player->seat, 'land') > $this->countYours($controller, 'land')) !== [],
            'creatures_behind' => array_filter($this->players, fn (GamePlayer $player) => $player->seat !== $controller && ! $player->lost && $this->countYours($player->seat, 'creature') > $this->countYours($controller, 'creature')) !== [],
            'life_behind' => array_filter($this->players, fn (GamePlayer $player) => $player->seat !== $controller && ! $player->lost && $player->life > $this->players[$controller]->life) !== [],
            'sorcery' => $this->sorcerySpeed($controller),
            'blessed' => $you->blessed,
            'monarch' => ($n === 'none') === (($monarch = $this->monarch()) === null) && ($n === 'none' || ($n === 'you') === ($monarch === $controller)),
            'initiative' => ($first = $this->initiative()) !== null && ($n === 'you') === ($first === $controller),
            'speed' => $you->speed >= (int) $n,
            // How many turns of the game were theirs, with this one.
            'turns_begun' => $you->turns >= (int) $n,
            // The last clash of theirs this turn.
            'won_clash' => ($clashes = array_filter($this->happened, fn (array $fact) => $fact[1] === $controller && in_array($fact[0], ['won_clash', 'lost_clash'], true))) !== [] && end($clashes)[0] === 'won_clash',
            'storied' => $you->storied,
            // `as long as it hasn't dealt (combat) damage yet`
            'dealt' => $source->dealt !== '' && ($n === 'any' || $source->dealt === $n),
            'has_ring_bearer' => $you->ringBearer !== null && $this->targetObject($you->ringBearer)?->controller === $controller,
            'ring_bearer' => $you->ringBearer !== null && $this->targetObject($you->ringBearer)?->id === $source->id,
            // `as long as the top card of your library is a creature card`
            'top' => $you->library !== [] && $this->objectFits($this->objects[$you->library[array_key_last($you->library)]], substr($condition, 4), null, $source),
            'drawn' => $you->drawnTurn === $this->turn && $you->drawn >= (int) $n,
            'lost_life' => $you->lostLifeOnTurn === $this->turn,
            // `if your life total is less than or equal to half your starting life total`, or less than that.
            'low_life' => array_filter(
                $this->players,
                fn (GamePlayer $player) => ! $player->lost && 2 * $player->life + (int) explode(' ', $condition)[2] <= $this->startingLife
                    && match ($n) {
                        'you' => $player->seat === $controller,
                        'opp' => $player->seat !== $controller,
                        default => true,
                    }
            ) !== [],
            'life_over' => $you->life >= $this->startingLife + (int) $n,
            'any_hand_le' => $anyone([$you, ...$opponents], fn (GamePlayer $player) => count($player->hand) <= (int) $n),
            'hand_lead' => ! $anyone($opponents, fn (GamePlayer $player) => count($player->hand) >= count($you->hand)),
            'opp_hand_ge' => $anyone($opponents, fn (GamePlayer $player) => count($player->hand) >= (int) $n),
            'opp_hand_le' => $anyone($opponents, fn (GamePlayer $player) => count($player->hand) <= (int) $n),
            'names' => preg_match('/^names (\d+) \{(.+)\}$/', $condition, $m) === 1 && count(array_unique(array_map(fn (GameObject $o) => $o->definition()->name, $this->selected(Selector::parse("{$m[2]}&you"), $controller, $source)))) >= (int) $m[1],
            'opp_poison' => $anyone($opponents, fn (GamePlayer $player) => $player->poison >= (int) $n),
            'began_empty' => array_filter($this->happened, fn (array $fact) => $fact[0] === 'began empty' && $fact[1] === $controller) !== [],
            'you_damaged' => $this->players[$controller]->damagedOnTurn === $this->turn,
            'opp_damaged' => $anyone($opponents, fn (GamePlayer $player) => $player->damagedOnTurn === $this->turn),
            'greatest' => $this->hasGreatest((string) $n, $controller),
            'entered_self' => array_filter($this->happened, fn (array $fact) => $fact[0] === 'entered' && $fact[2] === $source->id) !== [],
            'renowned' => $source->renowned,
            'monstrous' => $source->monstrous,
            // `counters oil 2`
            'counters' => ($n === 'any' ? array_sum($source->counters) : $source->counter((string) $n)) >= (int) explode(' ', $condition)[2],
            // `spent RRR` (adamant): so much mana of the color was spent to cast it.
            'spent' => GameObject::manaSpent($source->spent, "spent_per_{$n}") > 0,
            'spent_none' => $source->spent === '',
            default => false,
        };
    }

    /**
     * Writes down that something happened this turn, for {@see timesHappened()}.
     *
     * @param string     $what   `entered`, `left`, `buried` (put into a graveyard from the battlefield), `sacrificed`, `discarded`,
     *                           `milled`, `revealed`, `returned` (to a hand from the battlefield), `back` (from a graveyard too), `amassed`, `descended`, `uncountered` (lost counters), `left_graveyard`, `attacked`, `cast`, `cast_hand`, `countered` or `countered:KIND`.
     * @param int        $seat   Whose doing or whose permanent it was.
     * @param GameObject $object As it was then: before it moves, when it leaves.
     *
     * @return void
     */
    private function happens(string $what, int $seat, GameObject $object): void
    {
        $this->happened[] = [$what, $seat, $object->id, ($this->isCreature($object) ? 'c' : '').($object->faceDown ? 'd' : '').($object->transformed ? 't' : '').($object->suspected ? 's' : '')
            // Counters, Equipment and Auras are gone by the time anyone asks.
            .($what === 'sacrificed' && $this->selects($object, 'modified', $object->controller, $object) ? 'm' : '')];
    }

    /**
     * Writes down for the whole game what a player did with a card that asks
     * about it (`… four or more times this game`).
     *
     * @param string     $what   `cast` or `cycled`.
     * @param int        $seat
     * @param GameObject $object
     *
     * @return void
     */
    private function didEver(string $what, int $seat, GameObject $object): void
    {
        if (str_contains($object->printed()->text, ' this game')) {
            $key = "{$what} {$object->printed()->name}";
            $this->players[$seat]->ever[$key] = ($this->players[$seat]->ever[$key] ?? 0) + 1;
        }
    }

    /**
     * How often something happened this turn to an object of a kind.
     *
     * @param string   $what       See {@see happens()}.
     * @param string   $who        `you`, `opp` or `any`.
     * @param string   $kind       A selector in braces, about what its card says.
     * @param int|null $except     An object that does not count.
     * @param int      $controller Who `you` is.
     * @param int|null $before     Only what happened before it last happened to this one.
     *
     * @return int
     */
    private function timesHappened(string $what, string $who, string $kind, ?int $except, int $controller, ?int $before = null): int
    {
        // `put into your graveyard`: a card of yours, whoever controlled it.
        [$kind, $owned] = str_ends_with($kind, '&owned}') ? [substr($kind, 0, -7).'}', true] : [$kind, false];
        $last = $before === null ? [] : array_filter($this->happened, fn (array $fact) => $fact[0] === $what && $fact[2] === $before);

        $found = array_filter($last === [] ? $this->happened : array_slice($this->happened, 0, array_key_last($last)), function (array $fact) use ($what, $who, $kind, $owned, $except, $controller): bool {
            [$did, $seat, $id] = $fact;

            return $did === $what && $id !== $except && (str_starts_with($who, 'seat_is_') ? $who === "seat_is_{$seat}" : $who === 'any' || ($seat === $controller) === ($who === 'you')) && (! $owned || $this->objects[$id]->owner === $controller) && $this->isAFact($fact, $kind);
        });

        // `Three or more creatures attacked this turn`: one that attacks or deals damage again is no other one.
        return count(in_array($what, ['attacked', 'hitter'], true) ? array_unique(array_column($found, 2)) : $found);
    }

    /** What a player is asked about counters, as part of the question: ` The +1/+1 counters of **Bear**.` */
    public function countersAsked(array $then): string
    {
        $ask = $then['asks'][0] ?? null;

        $whose = is_array($ask) ? (is_string($ask[0]) ? $this->players[(int) substr($ask[0], 2)]->name : $this->objects[$ask[0]]->name()) : '';

        return is_array($ask) ? " The {$ask[1]} counters of **{$whose}**." : (is_string($ask) ? " It has a {$ask} counter." : '');
    }

    /** How many modes of a triggered ability are chosen, as it triggers: `Choose one. If you have no cards in hand, choose one or more instead.` */
    private function modesNow(array $choose, GameObject $source, int $controller, int $x = 0): array
    {
        $more = $choose['more'] ?? null;
        unset($choose['more']);
        // `choose up to X, where X is the number of Lesson cards in your graveyard`
        if (! is_int($choose['max'])) {
            $choose['max'] = $choose['max'] === 'X' ? $x : $this->quantity($choose['max'], $source, $controller, one: $this->castSpell === null ? null : "o:{$this->castSpell}");
        }

        return $more === null || ! $this->conditionMet($more['if'], $source, $controller) ? $choose
            : ['min' => $more['may'] ? min($choose['min'], $more['min']) : $more['min'], 'max' => $more['max']] + $choose;
    }

    /** `if it was the second spell you cast this turn` */
    private function isNthCast(GameObject $object, int $controller, int $nth): bool
    {
        $cast = array_column(array_filter($this->happened, fn (array $fact) => $fact[0] === 'cast' && $fact[1] === $controller), 2);

        return $object->cast !== '' && ($cast[$nth - 1] ?? null) === $object->id;
    }

    /**
     * Whether something happened to an object this turn, or it did something, and it is still the same object:
     * `creature that was dealt damage this turn`, `card in your graveyard that was put there this turn`.
     *
     * @param GameObject $object
     * @param string     $what       See {@see happens()}; `entered:you` when it was under their control.
     * @param int        $controller Who `you` is.
     */
    private function didThisTurn(GameObject $object, string $what, int $controller): bool
    {
        [$what, $whose] = explode(':', $what) + [1 => 'any'];
        // `target creature that entered since your last turn ended`: this turn or, in a turn of your own, in the one before.
        if ($what === 'entered_lately') {
            $did = fn (array $facts, string $deed): bool => array_filter($facts, fn (array $fact) => $fact[0] === $deed && $fact[2] === $object->id) !== [];

            return $this->didThisTurn($object, 'entered', $controller) || $controller === $this->active && $did($this->happenedBefore, 'entered') && ! $did($this->happened, 'left');
        }
        if ($what === 'hitter' && $whose === 'you') {
            [$what, $whose] = ["hitter of {$controller}", 'any'];
        }
        if ($what === 'hitter' && $whose === 'you_combat') {
            return array_filter($this->happened, fn (array $fact) => $fact[0] === "hitter of {$controller}" && $fact[2] === $object->id && str_contains((string) $fact[3], 'c')) !== [];
        }
        if ($what === 'hitter' && $whose === 'opp') {
            return array_filter(array_keys($this->players), fn (int $seat) => $seat !== $controller && $this->didThisTurn($object, "hitter of {$seat}", $controller)) !== [];
        }
        $what = strtr($what, ['countered_' => 'countered:', 'faced_' => 'faced ']);
        $gone = in_array($what, ['buried', 'binned', 'discarded'], true) ? 'left_graveyard' : 'left';
        // Asked of what it was, once it has left: `If it was dealt damage this turn, …`
        $left = $gone === 'left' && $object->zone !== GameObject::BATTLEFIELD ? 0 : 1;
        foreach (array_reverse($this->happened) as [$did, $seat, $id]) {
            if ($did === $what && $id === $object->id) {
                return in_array($whose, ['any', 'combat'], true) || $seat === $controller;
            }
            // `if CARDNAME attacked or blocked this combat`: not in one before it.
            if ($did === 'combat' && $whose === 'combat') {
                return false;
            }
            if ($did === $gone && $id === $object->id && ++$left > 1) {
                return false;
            }
        }

        return false;
    }

    /**
     * Whether what something happened to was of a kind.
     *
     * @param array  $fact See {@see happens()}.
     * @param string $kind A selector in braces.
     *
     * @return bool
     */
    private function isAFact(array $fact, string $kind): bool
    {
        [, , $id, $was] = $fact;
        $card = $this->objects[$id]->printed();
        $card = match (true) {
            str_contains($was, 'd') => CardDefinition::of($card->faceDownCard()),
            str_contains($was, 't') => $card->back ?? $card,
            default => $card,
        };

        return Selector::fits(Selector::described($kind) ?? '', fn (string $term) => match (true) {
            $term === 'facedown' => str_contains($was, 'd'),
            $term === 'suspected' => str_contains($was, 's'),
            $term === 'modified' => str_contains($was, 'm'),
            $term === 'creature' && ! in_array($fact[0], ['milled', 'binned', 'discarded', 'revealed', 'back'], true) => str_contains($was, 'c'),
            default => Selector::cardTerm($card, $term),
        });
    }

    /** Whether a player controls a creature with the greatest power or toughness, or tied for it. */
    private function hasGreatest(string $what, int $controller): bool
    {
        $yours = $most = null;
        foreach ($this->permanents() as $object) {
            if ($this->isCreature($object)) {
                $value = $what === 'power' ? $this->power($object) : $this->toughness($object);
                $most = max($most ?? $value, $value);
                $yours = $object->controller === $controller ? max($yours ?? $value, $value) : $yours;
            }
        }

        return $yours !== null && $yours === $most;
    }

    /**
     * A trigger's effects with what it is about: `that creature's power`,
     * `that spell's mana value`, `that many`. See TextParser's AmountText.
     *
     * @param array[]    $effects
     * @param string     $event
     * @param GameObject $source
     * @param int|null   $incarnation The source's, when it has left.
     * @param int        $context     See {@see trigger()}.
     *
     * @return array[]
     */
    private function tellingEvent(array $effects, string $event, GameObject $source, ?int $incarnation, int $context): array
    {
        $said = (string) json_encode($effects);
        if (str_contains($said, 'that_many')) {
            $many = match ($event) {
                'dealt_damage', 'deals_damage' => $context,
                'combat_damage' => $this->combatDealt[$source->id] ?? 0,
                'attached_combat_damage', 'creature_combat_damage', 'creature_combat_damage_other' => $this->combatDealt[$context] ?? 0,
                default => $this->eventAmount,
            };
            array_walk_recursive($effects, function (&$value, $key) use ($many): void {
                if (is_string($value)) {
                    $value = in_array($key, ['xIs', 'times', 'ifCondition', 'mostX'], true) ? str_replace('that_many', (string) $many, $value)
                        : Selector::count($value, fn (string $count) => str_replace('that_many', (string) $many, $count));
                }
            });
        }
        if (str_contains($said, 'that_excess')) {
            // `Whenever a creature an opponent controls is dealt excess damage, …, where X is that excess damage.`
            array_walk_recursive($effects, function (&$value): void {
                $value = is_string($value) ? str_replace('that_excess', (string) ($this->told['excess'] ?? 0), $value) : $value;
            });
        }
        if (isset($this->told['spent']) && str_contains($said, 'paid spent')) {
            // `Whenever CARDNAME's cumulative upkeep is paid, … for each {B} or {R} spent this way.`
            array_walk_recursive($effects, function (&$value): void {
                $value = is_string($value) ? (string) preg_replace_callback('/\bpaid (spent\w*)/', fn (array $m) => (string) GameObject::manaSpent($this->told['spent'], $m[1]), $value) : $value;
            });
        }
        if (str_contains($said, 'that_wore')) {
            // `Whenever an enchanted creature dies, draw a card for each Aura you controlled that was attached to it.`
            $wore = $this->wore($this->objects[$context], 'Aura+yours', $source);
            array_walk_recursive($effects, function (&$value) use ($wore): void {
                $value = is_string($value) ? str_replace('that_wore', (string) $wore, $value) : $value;
            });
        }
        if (preg_match('/\bthat[ ,](?:power|toughness|mv|colors|pips_\w|kicked|spent\w*|named|id|seat|foes|types|kins|hues|lands)\b|\bcounters that\b|\bthat \{/', $said)) {
            // `Whenever a creature you control dies, …`: this one is a creature of its own.
            $id = match (true) {
                $event === 'dies' => $source->id,
                $this->castSpell !== null => $this->castSpell,
                default => $context,
            };
            if (($object = $this->objects[$id] ?? null) !== null) {
                $departed = in_array($object->zone, [GameObject::BATTLEFIELD, GameObject::STACK], true) ? null : array_key_last($object->lastKnownStatistics);
                // `using mana produced by CARDNAME`: by this one, not by what the event is about.
                $effects = str_contains((string) json_encode($effects), 'spent_from_this') ? array_map(fn (array $effect) => array_map(fn ($value) => is_string($value) ? str_replace('spent_from_this', "spent_from_#{$source->id}.", $value) : $value, $effect), $effects) : $effects;
                $effects = $this->telling($effects, 'that', "o:{$id}:".(($event === 'dies' ? $incarnation : null) ?? $departed ?? $object->incarnation));
            }
        }

        return $effects;
    }

    /** `At the beginning of the upkeep of enchanted creature's controller, …`: of what is attached to the active player's permanents. */
    private function hostStep(string $event): void
    {
        foreach ($this->permanents() as $object) {
            $host = $object->attachedTo === null ? null : $this->objects[$object->attachedTo] ?? null;
            if ($host?->controller === $this->active && $host->zone === GameObject::BATTLEFIELD) {
                $this->trigger($object, $event, $object->controller, null, $host->id);
            }
        }
    }

    /**
     * Queues a permanent's abilities that trigger on an event (rule 603.2).
     *
     * @param GameObject                    $source
     * @param string                        $event                  See {@see CardDefinition::triggersOn()}.
     * @param int                           $controller             Who controlled the source when the event happened.
     * @param int|null                      $incarnation            The source's, if it has since changed zones.
     * @param int                           $context                For modular, the +1/+1 counters it died with; for graft, the creature that entered.
     * @param DepartureCharacteristics|null $contextCharacteristics The departing permanent's battlefield definition and current creature status.
     * @param CardDefinition|null           $sourceDefinition       The departing source's battlefield face for its own departure abilities.
     *
     * @return void
     */
    private function trigger(GameObject $source, string $event, int $controller, ?int $incarnation = null, int $context = 0, ?DepartureCharacteristics $contextCharacteristics = null, ?CardDefinition $sourceDefinition = null, ?array $abilities = null): void
    {
        $definition = $sourceDefinition ?? $source->definition();
        // X is what it was for the spell the event is about, or for the source as it enters (rule 107.3m).
        $x = str_contains($event, 'cast') && ($cast = $this->castSpell ?? ($event === 'one:cast' ? $context : null)) !== null ? $this->objects[$cast]->castX : match ($event) {
            // Or for cycling it.
            'enters', 'cycled', 'turned_face_up' => $source->castX,
            // `When CARDNAME becomes monstrous, …`: X is how monstrous.
            'monstrous' => $context,
            default => 0,
        };
        $told = str_starts_with($event, 'one:') || str_starts_with($event, 'did:');
        $subject = $context;
        // A card that was in a graveyard already, and not one that has just been put there.
        $ownEvent = in_array($event, self::OF_THE_CARD, true);
        $there = in_array($incarnation, [null, $source->incarnation], true) && ! $ownEvent
            ? match (true) {
                $this->isSuspended($source) => GameObject::EXILE,
                $source->zone === GameObject::EXILE && self::isFaceUp($source) => 'exiled',
                $source->zone === GameObject::GRAVEYARD => GameObject::GRAVEYARD,
                default => null,
            } : null;
        foreach ($abilities ?? $definition->triggersOn($event) as $ability) {
            if ($this->notAPlayer !== null && ! in_array($this->notAPlayer, $ability['orTo'] ?? [], true)) {
                continue;
            }
            // `When you cycle CARDNAME, put it onto the battlefield from your graveyard.` is about the card wherever it is.
            if ($abilities === null && ! ($ownEvent && isset($ability['from'])) && ! in_array($ability['from'] ?? null, match ($there) {
                GameObject::EXILE => [GameObject::EXILE, 'exiled'],
                'exiled' => ['exiled'],
                default => [$there, 'either'],
            }, true)) {
                continue;
            }
            if ($told) {
                if (! $this->waitsForThis($ability, $source, $controller, $subject, $contextCharacteristics)) {
                    continue;
                }
                // `Whenever CARDNAME blocks a creature with flying, … that creature …`: the other one.
                $context = ($ability['about'] ?? null) === 'to' && ($this->told['to'] ?? null) instanceof GameObject ? $this->told['to']->id : $subject;
            }
            // Modular: the +1/+1 counters it had as it died. Graft: the creature that entered. Mentor: lesser power than it has now.
            $about = function (array $effect) use (&$about, $event, $source, $context, $contextCharacteristics, $controller, $told, $there, $definition, $subject): array {
                if (($effect['dealtBy'] ?? null) === 'event') {
                    // `…, it deals 1 damage to target player.`: the one the event is about, not this one.
                    $dealer = $told ? $subject : (preg_match('/^(?:attached|enchanted|equipped)_/', $event) ? (int) $source->attachedTo : ($event === 'dies' ? $source->id : $context));
                    $effect = ['dealer' => $dealer] + array_diff_key($effect, ['dealtBy' => true]);
                }

                return match (true) {
                    // `you may sacrifice a creature. If you do, …`: what follows is about the event too.
                    $effect['type'] === 'optional_cost' => ['then' => array_map(fn (array $then) => $about((isset($effect['thatPlayer']) ? ['thatPlayer' => $effect['thatPlayer']] : []) + $then), $effect['then'])] + (isset($effect['else']) ? ['else' => array_map($about, $effect['else'])] : [])
                        + (isset($effect['target']) ? ['target' => $about(['type' => '', 'target' => $effect['target']])['target']] : [])
                        // `When CARDNAME dies, you may exile it. If you do, …`
                        + (in_array(GameObject::GRAVEYARD, array_column($effect['items'], 'self'), true) && $source->zone === GameObject::GRAVEYARD ? ['graveyardSelf' => $source->incarnation] : []) + $effect,
                    // `reveal the top card of your library. If …, counter that spell.`: so is what is done about the cards.
                    $effect['type'] === 'top' && ! isset($effect['said']) => $about(['said' => true, 'acts' => array_map(fn (array $act) => (isset($act['do']) ? ['do' => array_map($about, $act['do'])] : []) + $act, $effect['acts'])] + $effect),
                    // `each other player may copy that spell`: so is what another player does.
                    $effect['type'] === 'done_by' && ! isset($effect['said']) => $about(['said' => true, 'does' => array_map($about, $effect['does'])] + $effect),
                    // `that player loses 5 life unless they discard a card`: what happens is about the event, too.
                    $effect['type'] === 'unless' && ! isset($effect['said']) => $about(['said' => true, 'else' => array_map($about, $effect['else'])]
                        + (isset($effect['paid']) ? ['paid' => array_map($about, $effect['paid'])] : [])
                        + ['ways' => array_map(fn (array $way) => (isset($way['done']) ? ['done' => array_map($about, $way['done'])] : []) + $way, $effect['ways'])] + $effect),
                    // `Whenever another creature you control enters, put a +1/+1 counter on it.`: the creature that entered.
                    ($effect['entering'] ?? false) => ['thatObject' => in_array($event, ['dies', 'cast_self'], true) ? $source->id : $context] + $effect
                        + (($told || $event === 'you_sacrifice') && in_array($effect['type'], ['exile', 'bounce', 'bottom_self', 'return_self', 'later', ...self::COPIES], true) && $this->objects[$context]->zone !== GameObject::BATTLEFIELD ? ['thatGone' => $this->objects[$context]->incarnation + ($this->objects[$context]->zone === GameObject::HAND ? 1 : 0)] : []),
                    // `… you may pay {3}. If you do, put a +1/+1 counter on that creature.`, `… If you do, copy that spell.`
                    $effect['type'] === 'reflexive' && ! isset($effect['said']) => $about(['said' => true, 'effects' => array_map($about, $effect['effects'])] + $effect),
                    in_array($effect['type'], ['pay', 'reflexive'], true) && isset($effect['then']) => ['then' => array_map($about, $effect['then'])]
                        + ($effect['type'] === 'pay' && $effect['cost'] === 'exile self' && ($there || in_array($event, ['dies', 'to_graveyard'], true)) && $source->zone === GameObject::GRAVEYARD && ($effect['self'] ?? false) ? ['graveyardSelf' => $source->incarnation] : []) + $effect,
                    // `Whenever a player casts a (noncreature) spell, … that player.`: the spell's controller.
                    (bool) ($effect['thatPlayer'] ?? false) => ['player' => $told ? $this->toldPlayer($effect['thatPlayer'], $context) : (in_array($event, ['any_cast', 'any_cast_kind', 'attached_upkeep', 'attached_end', 'attached_draw'], true) ? ($this->objects[$context] ?? null)?->controller ?? $controller : $context)] + $effect,
                    ($effect['amount'] ?? null) === 'counters' => ['amount' => $context] + $effect,
                    ($effect['amount'] ?? null) === 'that_much' => ['amount' => $context] + $effect,
                    // Freeze battlefield mana value before movement resets the active face.
                    ($effect['amount'] ?? null) === 'departing_mana_value' => ['amount' => $contextCharacteristics?->manaValue ?? $contextCharacteristics?->definition->cost->manaValue() ?? 0] + $effect,
                    ($effect['amount'] ?? null) === 'combat_dealt' => ['amount' => $this->combatDealt[$event === 'combat_damage' ? $source->id : $context] ?? 0] + $effect,
                    // `… put its counters on target creature you control.`: this one's, or those of the creature that died.
                    $effect['type'] === 'move_counters' && $effect['from'] === 'that' => ['from' => $event === 'dies' ? $source->id : $context] + $effect,
                    $effect['type'] === 'graft' => ['to' => $context] + $effect,
                    ($effect['each'] ?? null) === 'that' => ['that' => $context] + $effect,
                    // `… to the player or planeswalker it's attacking`: what that was then, also when the attacker is gone since.
                    ($effect['each'] ?? null) === 'attacked' => ['attacked' => $this->attackedInAll($event === 'creature_attacks' ? $context : (isset($this->attackers[$source->id]) ? $source->id : (int) $source->attachedTo))] + $effect,
                    $effect['type'] === 'cascade' => ['hit' => $context] + $effect,
                    // `copy that spell`, `counter that ability`: as it is then, or as it was when it had left.
                    (bool) ($effect['thatStack'] ?? false) && $this->causing !== null => ['stack' => $this->causing['id']] + ($effect['type'] === 'copy_spell' ? ['was' => $this->causing] : [])
                        + (isset($effect['times']) ? ['times' => str_replace('before:that', "before:{$this->causing['object']}", $effect['times'])] : []) + array_diff_key($effect, ['thatStack' => true]),
                    in_array($event, ['to_graveyard_anywhere', 'to_graveyard_from_library'], true) => ['event' => $event]
                        + (($effect['self'] ?? false) && in_array($effect['type'], ['bounce', 'return_self', 'bottom_self', 'top_self', 'exile', 'suspend', 'later'], true) ? ['graveyardSelf' => $source->incarnation] : []) + $effect,
                    ($effect['target'] ?? null) === 'attacking_lesser' => ['target' => 'attacking_power_lt_'.$this->power($source)] + $effect,
                    in_array($effect['target'] ?? null, ['creature_other', '?creature_other'], true) => ['target' => str_replace('creature_other', "creature_not_{$source->id}", $effect['target'])] + $effect,
                    // `another target creature card from your graveyard`: not the source, even once it is there.
                    in_array($effect['target'] ?? null, ['creature_card_yours_other', '?creature_card_yours_other'], true) => ['target' => str_replace('creature_card_yours_other', "creature_card_yours_not_{$source->id}", $effect['target'])] + $effect,
                    in_array($effect['target'] ?? null, ['creature_you_control_other', '?creature_you_control_other'], true) => ['target' => str_replace('creature_you_control_other', "creature_yours_not_{$source->id}", $effect['target'])] + $effect,
                    // `another target permanent you control`, `another target nonland permanent`: not the source.
                    (bool) preg_match('/^\??(nonland_)?permanent_you_control_other$/', $effect['target'] ?? '') => ['target' => str_replace('_you_control_other', "_yours_not_{$source->id}", $effect['target'])] + $effect,
                    (bool) preg_match('/^\??(?:.+&)?other(?:&|$)/', $effect['target'] ?? '') => ['target' => preg_replace('/^(\??(?:.+&)?)other(?=&|$)/', "\$1not:id:{$source->id}", $effect['target'])] + $effect,
                    (bool) preg_match('/^\??(nonland_)?permanent_other$/', $effect['target'] ?? '') => ['target' => str_replace('_other', "_not_{$source->id}", $effect['target'])] + $effect,
                    // Darigaaz Reincarnated: from the card itself, in exile.
                    $there === 'exiled' && ($effect['self'] ?? false) && $effect['type'] === 'remove_counters' => ['graveyardSelf' => $source->incarnation] + $effect,
                    // `When CARDNAME dies, return it to its owner's hand.`: the card it became in the graveyard (rule 400.7).
                    ($there || in_array($event, ['dies', 'to_graveyard', 'cycled', 'one:discarded'], true) && $context === ($event === 'one:discarded' ? $source->id : $context) && $source->zone === GameObject::GRAVEYARD) && ($effect['self'] ?? false)
                        && in_array($effect['type'], ['bounce', 'return_self', 'bottom_self', 'top_self', 'exile', 'suspend', 'later'], true) => ['graveyardSelf' => $source->incarnation]
                            + (($effect['attachTo'] ?? null) === 'that' ? ['attachTo' => $context] : []) + $effect,
                    // Gemstone Caverns: from the opening hand it is in.
                    $event === 'opening' && ($effect['self'] ?? false) && $effect['type'] === 'return_self' => ['graveyardSelf' => $source->incarnation] + $effect,
                    // The God-Eternals, exiled: `you may put it into its owner's library third from the top`.
                    $event === 'one:left' && ($effect['self'] ?? false) && $effect['type'] === 'top_self' && $context === $source->id => ['graveyardSelf' => $source->incarnation] + $effect,
                    // `When enchanted creature dies, return CARDNAME to its owner's hand.`: the Aura is put there next (rule 400.7).
                    in_array($event, ['attached_dies', 'enchanted_dies', 'one:died', 'one:buried'], true) && ($effect['self'] ?? false) && in_array($effect['type'], ['bounce', 'return_self'], true) && $definition->isAura() => ['followed' => true] + $effect,
                    default => $effect,
                };
            };
            $knowing = function (array $effects) use ($about, $event, $source, $incarnation, $context): array {
                $effects = $this->tellingEvent(array_map($about, $effects), $event, $source, $incarnation, $context);

                // `When CARDNAME dies, return target creature card with mana value less than or equal to CARDNAME's power …`: as it was.
                return $incarnation !== null && $incarnation !== $source->incarnation ? $this->telling($effects, 'self', "o:{$source->id}:{$incarnation}") : $effects;
            };
            $ability['effects'] = $knowing($there === GameObject::EXILE ? self::doneInExile($ability['effects'], $source->incarnation) : $ability['effects']);
            foreach (array_keys($ability['modes'] ?? []) as $mode) {
                $ability['modes'][$mode]['effects'] = $knowing($ability['modes'][$mode]['effects']);
            }
            if (isset($ability['subtype']) && (($ability['other'] ?? false) && $context === $source->id
                || (Selector::described($ability['subtype']) !== null
                    ? ! isset($this->objects[$context]) || ! $this->objectFits($this->objects[$context], $ability['subtype'], $contextCharacteristics, $source)
                    : ! in_array($ability['subtype'], ($contextCharacteristics?->definition ?? ($this->objects[$context] ?? null)?->definition())?->subtypes ?? [], true)))) {
                continue;
            }
            // `Whenever you sacrifice another creature, …`: the permanent sacrificed (see Game::sacrifice()).
            if (isset($ability['objectKind']) && (($ability['other'] ?? false) && $context === $source->id || ! $this->objectFits($this->objects[$context], $ability['objectKind'], $contextCharacteristics, $source))) {
                continue;
            }
            // `Whenever a creature you control with toughness 4 or greater dies, …`: this one, as it was.
            if (isset($ability['ownKind']) && ! $this->objectFits($source, $ability['ownKind'], $contextCharacteristics, $source)) {
                continue;
            }
            // `Whenever a nontoken creature you control dies, …`: the creature that died, or this one (whose context is its +1/+1 counters).
            if (($ability['nontoken'] ?? false) && (($event === 'dies' ? $source : ($this->objects[$context] ?? null))?->definition()->isToken() ?? true)) {
                continue;
            }
            // `Whenever a creature token you control dies, …`: the creature that died.
            if (($ability['tokenOnly'] ?? false) && ! ($this->objects[$context] ?? null)?->definition()->isToken()) {
                continue;
            }
            if (isset($ability['counterKind']) && ! $this->waitsForCounters($ability, $source, $context)) {
                continue;
            }
            // `When CARDNAME dies, if it had a +1/+1 counter on it, …`: this one, or the creature that died.
            if (isset($ability['had'])) {
                $had = $this->countersOf($event === 'dies' ? $source : $this->objects[$context]);
                $had = $ability['had'][0] === 'any' ? array_sum($had) : $had[$ability['had'][0]] ?? 0;
                if ($ability['had'][1] === 0 ? $had > 0 : $had < $ability['had'][1]) {
                    continue;
                }
            }
            // `Whenever another creature you control dies, if it had power 3 or greater, …`
            if (isset($ability['diedMinPower']) && $this->diedPower < $ability['diedMinPower']) {
                continue;
            }
            if (($ability['diedWithCounter'] ?? false) && ! $this->diedWithCounter) {
                continue;
            }
            // `Whenever a creature you control with power 4 or greater enters, …`: the creature that entered, or this one.
            if (isset($ability['minPower']) && $this->power($this->objects[$context] ?? $source) < $ability['minPower']) {
                continue;
            }
            // `Whenever you cast an instant or sorcery spell that targets a creature, …`, `…, if at least four mana was spent to cast it, …`
            if (isset($ability['spellTargets']) && ! $this->spellTargets($context, $ability['spellTargets'], $source)
                || isset($ability['minSpent']) && GameObject::manaSpent(($this->objects[$this->castSpell ?? -1] ?? null)?->spent ?? '') < $ability['minSpent']) {
                continue;
            }
            // "When this creature enters, if it was kicked, …"; as it is cast, too.
            if (($ability['kicked'] ?? false) && ! $source->kicked && $source->kicks === 0) {
                continue;
            }
            // "Whenever this creature attacks while saddled, …"
            if (($ability['saddled'] ?? false) && ! $this->hasKeyword($source, 'saddled')) {
                continue;
            }
            // `…, if its power is 3 or greater, …`: what the event is about, or this one.
            if (isset($ability['itIs'])) {
                $it = $told ? $this->objects[$subject] : $source;
                if (! $this->objectFits($it, $ability['itIs'], $contextCharacteristics, $source)) {
                    continue;
                }
                $again = "that:{$it->id} {$ability['itIs']}";
            }
            // `if you control five or more Mountains other than that one`
            if (str_contains($ability['if'] ?? '', 'not:id:subject')) {
                $ability['if'] = str_replace('not:id:subject', "not:id:{$subject}", $ability['if']);
            }
            if (isset($ability['if']) && ! $this->conditionMet($ability['if'], $source, $controller)) {
                continue;
            }
            if (! $this->gained($source, $ability)) {
                continue;
            }
            // Echo triggers only until it has been paid once (rule 702.30a).
            if ($source->echoPaid && ($ability['effects'][0]['type'] ?? '') === 'echo') {
                continue;
            }
            // `Whenever one or more other creatures you control die, …`: once for those dying together, while it waits to go on the stack; also when it triggers only once each turn.
            $same = ($ability['batch'] ?? false) ? array_filter($this->pendingTriggers, fn (array $pending) => $pending['source'] === $source->id && $pending['text'] === str_replace('CARDNAME', $definition->name, $ability['text'])) : [];
            foreach (array_keys($same) as $at) {
                $this->pendingTriggers[$at]['effects'] = $this->crowded($this->pendingTriggers[$at]['effects'], $context);
            }
            if ($same !== []) {
                continue;
            }
            // Valiant: `… for the first time each turn, …`; recorded with the activated-ability uses, under a negative key.
            if ($ability['oncePerTurn'] ?? false) {
                $key = -2 - (crc32($ability['text']) % 1000000000);
                // `This ability triggers only once.`: ever, for as long as it is the same object.
                $times = ($source->used[$key] ?? 0) === $this->turn ? $source->activations[$key] ?? 1 : 0;
                if ($times >= ($ability['perTurn'] ?? 1) || ($ability['onlyOnce'] ?? false) && isset($source->used[$key])) {
                    continue;
                }
                $source->used[$key] = $this->turn;
                if (isset($ability['perTurn'])) {
                    $source->activations[$key] = $times + 1;
                }
            }
            $ability['effects'] = $this->crowded($ability['effects'], $context);
            if ($this->neverTriggers($source, $event, $controller, $subject, $contextCharacteristics)) {
                continue;
            }
            // `up to X target creatures`: as many as X is now, and no more than there are.
            $effects = self::forX($ability['effects'], $x, fn (array $effect) => min(
                $this->quantity(self::knowingX($effect['targets'], $x), $source, $controller, $incarnation),
                str_starts_with($effect['target'], '?') ? count($this->targetOptions($controller, substr($effect['target'], 1), null, $source->id)) : self::MOST_TARGETS
            ));
            $pending = [
                'source' => $source->id,
                'incarnation' => $incarnation ?? $source->incarnation,
                'controller' => $controller,
                'effects' => $effects,
                'kinds' => self::kindsBeforeX($effects, $x),
                'label' => "{$definition->name}'s ability",
                'text' => str_replace('CARDNAME', $definition->name, $ability['text']),
            ] + ($x > 0 ? ['x' => $x] : []) + (isset($ability['modes']) ? ['modes' => $ability['modes'], 'choose' => $this->modesNow($ability['choose'], $source, $controller, $x)] : [])
                + (($lastChapter = $this->keywordAmount($source, 'saga')) > 0 && $event === "chapter_{$lastChapter}" ? ['finalChapter' => true] : [])
                + (isset($ability['if']) && ! preg_match(self::ABOUT_SOURCE, $ability['if']) ? ['if' => $ability['if']] : (isset($ability['itIs']) ? ['if' => $again] : []));
            // `… triggers an additional time.`
            array_push($this->pendingTriggers, ...array_fill(0, 1 + $this->timesMore($source, $event, $controller, $subject, $contextCharacteristics), $pending));
        }
    }

    /**
     * Writes into effects about `one of those creatures` one more of them:
     * what the event is about, or what the spell that is cast targets, and
     * the combat damage it dealt.
     *
     * @param array[] $effects
     * @param int     $id
     *
     * @return array[]
     */
    private function crowded(array $effects, int $id): array
    {
        array_walk_recursive($effects, function (mixed &$value) use ($id): void {
            if (is_string($value) && str_contains($value, '#harm')) {
                $value = str_replace('#harm', ($this->combatDealt[$id] ?? 0).'+#harm', $value);
            } elseif (is_string($value) && preg_match('/one_is_|\bcrowd /', $value) && str_contains($value, '#crowd')) {
                $cast = array_filter($this->stack, fn (array $item) => ! self::isAbility($item) && $item['object'] === $id);
                $ids = $cast === [] ? ($this->crowd ?: [$id]) : array_map(fn (string $target) => (int) substr($target, 2), array_filter(array_merge(...array_column($cast, 'targets')), fn ($target) => str_starts_with((string) $target, 'o:')));
                $value = str_replace('#crowd', implode('+', [...$ids, '#crowd']), $value);
            }
        });

        return $effects;
    }

    /**
     * Tells permanents that something happened, each under its own controller.
     *
     * @param string       $event
     * @param GameObject[] $permanents
     * @param int          $context    See {@see trigger()}.
     *
     * @return void
     */
    private function announce(string $event, array $permanents, int $context = 0): void
    {
        foreach ($permanents as $permanent) {
            $this->trigger($permanent, $event, $permanent->controller, null, $context);
        }
    }

    /**
     * Whether a spell being cast targets something of a kind.
     *
     * @param int        $spell
     * @param string     $kind   See {@see objectFits()}.
     * @param GameObject $source Whose ability asks.
     *
     * @return bool
     */
    private function spellTargets(int $spell, string $kind, GameObject $source): bool
    {
        foreach ($this->stack as $item) {
            foreach (! self::isAbility($item) && $item['object'] === $spell ? $item['targets'] : [] as $target) {
                $object = str_starts_with((string) $target, 'o:') ? $this->targetObject((string) $target) : null;
                if ($object?->zone === GameObject::BATTLEFIELD && $this->objectFits($object, $kind, null, $source)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Abilities that trigger whenever something is so, such as `When you
     * control no Islands, …` (rule 603.8): not again while one waits or is on the stack.
     *
     * @return void
     */
    private function checkStateTriggers(): void
    {
        foreach ($this->permanents() as $permanent) {
            foreach ($permanent->definition()->triggersOn('state') === [] ? [] : [...$this->pendingTriggers, ...$this->stack] as $waiting) {
                // One on the stack names its source `object`, as a spell does itself.
                if (($waiting['source'] ?? (self::isAbility($waiting) ? $waiting['object'] : null)) === $permanent->id && $waiting['incarnation'] === $permanent->incarnation) {
                    continue 2;
                }
            }
            $this->trigger($permanent, 'state', $permanent->controller);
        }
    }

    /**
     * Puts waiting triggered abilities on the stack, the active player's
     * first so the other player's resolve first (rule 603.3b). Targets are
     * chosen for the controller when there is only one choice; an ability
     * with no legal targets is removed (rule 603.3d).
     *
     * @return bool Whether a player must now choose targets for one.
     */
    private function flushTriggers(): bool
    {
        $orderedTriggers = $this->wardExecutionEnabled || $this->isStrictCr();
        if (! $orderedTriggers) {
            usort($this->pendingTriggers, fn (array $a, array $b) => ($a['controller'] !== $this->active) <=> ($b['controller'] !== $this->active));
        }
        if ($this->pendingChoice === null && $this->retargetAwaiting() !== null) {
            return true;
        }
        while ($this->pendingTriggers !== [] && $this->pendingChoice === null) {
            if ($orderedTriggers && $this->prepareTriggerOrdering()) {
                return true;
            }
            if ($this->pendingTriggers === [] || $this->stage !== self::PLAYING) {
                return false;
            }
            $trigger = $this->pendingTriggers[0];
            // A modal one first gets its modes (rule 603.3c): only those with targets to choose.
            if (isset($trigger['modes'])) {
                $options = $this->modesToChoose($trigger);
                if ($options === []) {
                    $this->shiftPendingTrigger();
                    $this->log("{$trigger['label']} has no mode it can choose and is removed.");

                    continue;
                }
                if (count($options) > 1) {
                    $this->pendingChoice = ['type' => 'mode', 'seat' => $trigger['controller'], 'label' => $trigger['label'], 'options' => $options, 'texts' => array_map(
                        fn (array $modes) => $modes === [] ? 'None of them' : implode(' and ', array_map(fn (int $mode) => rtrim(str_replace('CARDNAME', $this->objects[$trigger['source']]->name(), $trigger['modes'][$mode]['text']), '.'), $modes)),
                        $options,
                    )];

                    return true;
                }
                $this->setTriggerModes($options[0]);

                continue;
            }
            // Not targeted: the object the event named.
            if (isset($trigger['targets'])) {
                $this->shiftPendingTrigger();
                $this->pushAbility(array_diff_key($trigger, ['targets' => true]), $trigger['targets'], 'triggers');

                continue;
            }
            // It needs a legal target for each (rule 603.3d), before its controller is asked for the first.
            $options = array_map(fn (string $kind) => $this->targetOptions($trigger['controller'], $kind, null, $trigger['source']), array_values($trigger['kinds']));
            if (! self::canChooseEach($options, self::targetGroups($trigger['effects'])) || ! $this->goTogether($trigger['effects'], $options)) {
                $this->shiftPendingTrigger();
                $this->log("{$trigger['label']} has no legal targets and is removed.");

                continue;
            }
            $options = $this->optionsAtRandom($options, $trigger['effects']);
            if (array_filter($options, fn (array $some) => count($some) > 1) !== []) {
                return true;
            }
            $targets = array_merge(...$options);
            if ($this->wardExecutionEnabled) {
                try {
                    $this->prepareWardExecution($this->freezeChosenTargets($targets), $trigger['controller']);
                } catch (GameException $e) {
                    $this->holdWardExecution($e->getMessage());

                    return true;
                }
            }
            $this->shiftPendingTrigger();
            $this->pushTriggered($trigger, $targets);
        }

        return $this->pendingChoice !== null;
    }

    /**
     * One of the legal targets for each that is chosen at random.
     *
     * @param array[] $options
     * @param array[] $effects
     *
     * @return array[]
     */
    private function optionsAtRandom(array $options, array $effects): array
    {
        foreach (array_values(array_filter($effects, fn (array $effect) => isset($effect['target']))) as $i => $effect) {
            if (($effect['atRandom'] ?? false) && ($options[$i] ?? []) !== []) {
                $options[$i] = [$this->random()->shuffleArray(array_values($options[$i]))[0]];
            }
        }

        return $options;
    }

    /**
     * Whether every target of an ability can be chosen: those of one clause (`two target creatures`) are different ones.
     *
     * @param array<int, string[]> $options What each may be; `-` where choosing none is allowed.
     * @param int[]                $groups  Which clause each belongs to, from {@see targetGroups()}.
     *
     * @return bool
     */
    private static function canChooseEach(array $options, array $groups): bool
    {
        $needed = [];
        foreach ($options as $slot => $some) {
            if ($some === []) {
                return false;
            }
            if (! in_array('-', $some, true)) {
                $clause = $groups[$slot] ?? $slot;
                $needed[$clause] = [($needed[$clause][0] ?? 0) + 1, array_unique([...$needed[$clause][1] ?? [], ...$some])];
            }
        }

        return array_filter($needed, fn (array $clause) => count($clause[1]) < $clause[0]) === [];
    }

    /**
     * The effects of a modal triggered ability's chosen modes, in order.
     *
     * @param array $trigger
     * @param int[] $modes
     *
     * @return array[]
     */
    private function modeEffects(array $trigger, array $modes): array
    {
        $effects = [];
        foreach ($modes as $mode) {
            array_push($effects, ...$trigger['modes'][$mode]['effects']);
        }
        // `Each mode must target a different player.`
        $aimed = array_keys(array_filter($effects, fn (array $effect) => isset($effect['target'])));
        if (($trigger['choose']['apart'] ?? false) && count($aimed) > 1) {
            $effects[$aimed[0]] = ['distinctTargets' => count($aimed)] + $effects[$aimed[0]];
        }

        // `choose one that hasn't been chosen and you lose 2 life —`
        return [...$effects, ...$trigger['effects']];
    }

    /**
     * The modes that can be chosen for a modal triggered ability: only those with targets to choose (rule 603.3c).
     *
     * @param array $trigger
     *
     * @return int[][]
     */
    private function modesToChoose(array $trigger): array
    {
        $choose = $trigger['choose'];
        $source = $this->objects[$trigger['source']];
        // `choose one that hasn't been chosen this turn`; what has left has forgotten.
        $chosen = ! isset($choose['unchosen']) || $source->incarnation !== $trigger['incarnation'] ? []
            : array_filter($source->chosenModes, fn (int $turn) => $choose['unchosen'] === 'ever' || $turn === $this->turn);
        $options = array_values(array_filter(CardDefinition::choices(count($trigger['modes']), $choose), function (array $modes) use ($trigger, $chosen): bool {
            foreach ($modes as $mode) {
                if (isset($chosen[$trigger['modes'][$mode]['text']])) {
                    return false;
                }
            }
            $effects = $this->modeEffects($trigger, $modes);

            return self::canChooseEach(array_map(fn (string $kind) => $this->targetOptions($trigger['controller'], $kind, null, $trigger['source']), array_values(self::targetKindsOf($effects))), self::targetGroups($effects));
        }));

        if ($choose['none'] ?? false) {
            array_unshift($options, []);
        }

        return ($choose['random'] ?? false) && $options !== [] ? [$this->random()->shuffleArray($options)[0]] : $options;
    }

    /**
     * Fixes the modes of the modal triggered ability next in line.
     *
     * @param int[] $modes
     *
     * @return void
     */
    private function setTriggerModes(array $modes): void
    {
        $trigger = $this->pendingTriggers[0];
        $source = $this->objects[$trigger['source']];
        if ($modes === []) {
            // With no mode chosen there is no ability (rule 603.3c).
            $this->shiftPendingTrigger();

            return;
        }
        foreach (isset($trigger['choose']['unchosen']) && $source->incarnation === $trigger['incarnation'] ? $modes : [] as $mode) {
            $source->chosenModes[$trigger['modes'][$mode]['text']] = $this->turn;
        }
        $trigger['effects'] = $this->modeEffects($trigger, $modes);
        $trigger['kinds'] = self::kindsForX(self::targetKindsOf($trigger['effects']), (int) ($trigger['x'] ?? 0));
        $trigger['text'] = implode(' and ', array_map(fn (int $mode) => rtrim(str_replace('CARDNAME', $this->objects[$trigger['source']]->name(), $trigger['modes'][$mode]['text']), '.'), $modes)).'.';
        unset($trigger['modes'], $trigger['choose']);
        $this->pendingTriggers[0] = $trigger;
        $this->facesDilemma($trigger['controller'], $source);
    }

    /**
     * Chooses the modes of a modal triggered ability, as one of the options
     * {@see choiceAwaiting()} lists.
     *
     * @param int $seat
     * @param int $option
     *
     * @return void
     */
    public function chooseMode(int $seat, int $option): void
    {
        $choice = $this->pendingChoice;
        if ($choice === null || $choice['type'] !== 'mode' || $choice['seat'] !== $seat || $this->stage !== self::PLAYING) {
            throw new GameException('You have no modes to choose.');
        }
        if (! isset($choice['options'][$option])) {
            throw new GameException('Choose one of the modes offered.');
        }
        $this->pendingChoice = null;
        $this->setTriggerModes($choice['options'][$option]);
        $this->log("{$this->players[$seat]->name} chooses \"{$choice['texts'][$option]}\" for {$choice['label']}.", $seat);
        $this->settle();
    }

    /**
     * Choose targets for the triggered ability waiting on them.
     *
     * @param int      $seat
     * @param string[] $targets One per target, as for {@see cast()}.
     *
     * @return array|null
     */
    public function chooseTriggerTargets(int $seat, array $targets): ?array
    {
        $this->expect($seat, 'trigger');
        if (($asked = $this->retargetAwaiting()) !== null) {
            $committed = $this->retarget($asked, array_values($targets));
            $this->settle();

            return $committed;
        }
        $trigger = $this->pendingTriggers[0];
        $this->checkTargets($trigger['kinds'], array_values($targets), $trigger['controller'], $trigger['label'], $this->objects[$trigger['source']] ?? null, $trigger['effects']);
        $this->prepareWardExecution($this->freezeChosenTargets(array_values($targets)), $trigger['controller']);
        $this->shiftPendingTrigger();
        $committed = $this->pushTriggered($trigger, array_values($targets));
        $this->settle();

        return $committed;
    }

    /**
     * Who chooses the targets of a waiting triggered ability: its controller, but for `target creature of an opponent's choice`.
     *
     * @param array $trigger As {@see triggerAwaitingTargets()} has it.
     *
     * @return int
     */
    public function choosesTargets(array $trigger): int
    {
        return in_array('opponent', array_column($trigger['effects'] ?? [], 'chooser'), true) ? $this->opponent($trigger['controller']) : $trigger['controller'];
    }

    /**
     * Puts a triggered ability on the stack. When it targets an opponent's
     * permanent with ward, its controller pays the ward cost if they can,
     * and otherwise it is countered.
     *
     * @param array    $trigger
     * @param string[] $targets
     *
     * @return array|null
     */
    private function pushTriggered(array $trigger, array $targets): ?array
    {
        $frozenTargets = $this->freezeChosenTargets($targets);
        $observation = $this->prepareWardObservation($frozenTargets, $trigger['controller']);
        $execution = $this->prepareWardExecution($frozenTargets, $trigger['controller']);
        [$wardMana, $wardLife, $wardDiscard] = $this->wardCost($frozenTargets, $trigger['controller'], false);
        if ($wardMana !== '' || $wardLife > 0 || $wardDiscard > 0) {
            $payment = $this->payFor($trigger['controller'], $wardMana, $wardLife);
            if ($payment === null || $wardDiscard > count($this->players[$trigger['controller']]->hand)) {
                $this->log("{$trigger['label']} is countered by ward.", $trigger['controller']);

                return null;
            }
            $after = ['kind' => 'ward_trigger', 'seat' => $trigger['controller'], 'object' => $trigger['source'],
                'incarnation' => $trigger['incarnation'], 'trigger' => $trigger, 'targets' => $frozenTargets, 'wardDiscard' => $wardDiscard];
            if ($this->pay($trigger['controller'], $payment, $after)) {
                $this->pendingPaidWardObservation = $observation;

                return null;
            }
            $this->discardCheapest($trigger['controller'], $wardDiscard);
        }
        $committed = $this->pushAbility($trigger, $targets, 'triggers', observation: $observation, frozenTargets: $frozenTargets, execution: $execution);
        $this->whileCaused($committed, fn () => $this->targetedTriggers($frozenTargets, $trigger['controller']));

        return $committed;
    }

    /**
     * The triggered ability waiting for its controller to choose targets.
     *
     * @return array{source: int, incarnation: int, controller: int, effects: array[], kinds: string[], label: string, text: string}|null
     */
    public function triggerAwaitingTargets(): ?array
    {
        return $this->priority === null ? null : $this->retargetAwaiting() ?? $this->pendingTriggers[0] ?? null;
    }

    /**
     * Puts an ability on the stack with its targets.
     *
     * @param array{source: int, incarnation: int, controller: int, effects: array[], kinds: string[], label: string, text?: string} $ability
     * @param string[] $targets Already checked.
     * @param string   $verb    For the log: `triggers` or `is activated`.
     * @param string[]|null $frozenTargets Gameplay-owned chosen identities captured before costs, or original copy targets.
     *
     * @return array The committed ability entry; this method does not suspend.
     */
    private function pushAbility(array $ability, array $targets, string $verb, ?string $move = null, ?array $observation = null, ?array $frozenTargets = null, ?array $execution = null): array
    {
        $targets = $frozenTargets ?? array_map(fn (string $target) => $this->pinTarget($target), $targets);
        $this->stack[] = $committed = [
            'id' => $this->nextStackId++,
            'object' => $ability['source'],
            'incarnation' => $ability['incarnation'],
            'controller' => $ability['controller'],
            'x' => $ability['x'] ?? 0,
            'targets' => $targets,
            'kind' => 'ability',
            'effects' => $ability['effects'],
            'kinds' => $ability['kinds'],
            'label' => $ability['label'],
        ] + (($ability['finalChapter'] ?? false) ? ['finalChapter' => true] : []) + (($ability['spent'] ?? '') === '' ? [] : ['spent' => $ability['spent']]) + (array_key_exists('uncounterable', $ability) ? ['uncounterable' => $ability['uncounterable']] : []) + (isset($ability['if']) ? ['if' => $ability['if']] : []) + (($ability['exiled'] ?? []) !== [] ? ['exiled' => $ability['exiled']] : []) + (($ability['paid'] ?? []) !== [] ? ['paid' => $ability['paid']] : []) + (isset($ability['how']) ? ['how' => $ability['how']] : []);
        $this->passes = 0;
        $named = array_map(fn (string $target) => $this->describeTarget($target), $targets);
        $line = "{$ability['label']} {$verb}".($named === [] ? '' : ' targeting '.implode(', ', $named));
        // The record also says what a triggered ability does, since one card can have several.
        $this->log("{$line}.", $ability['controller'], $move === null ? null : $move.self::targetNotation($named), ($ability['text'] ?? '') === '' ? null : "{$line}: {$ability['text']}");
        $this->commitWardObservation($observation, $committed);
        $this->commitWardExecution($execution, $committed);
        $this->emit(GameEvent::STACK_PUSHED, [
            'stackId' => $committed['id'],
            'objectId' => (int) $ability['source'],
            'controller' => (int) $ability['controller'],
            'kind' => 'ability',
            'label' => (string) $ability['label'],
            'targets' => $targets,
            'x' => (int) ($ability['x'] ?? 0),
        ]);
        if ($verb === 'triggers') {
            $this->emit(GameEvent::TRIGGER_FLASHED, [
                'sourceId' => (int) $ability['source'],
                'controller' => (int) $ability['controller'],
                'label' => (string) $ability['label'],
            ]);
        }

        return $committed;
    }

    /**
     * Throws unless targets fit the kinds a spell or ability needs.
     *
     * @param string[] $kinds
     * @param string[] $targets
     * @param int      $seat
     * @param string   $name
     *
     * @return void
     */
    private function checkTargets(array $kinds, array $targets, int $seat, string $name, ?GameObject $source = null, array $effects = []): void
    {
        if (count($targets) !== count($kinds)) {
            throw new GameException("{$name} needs ".count($kinds).' target'.(count($kinds) === 1 ? '' : 's').'.');
        }
        $groups = self::targetGroups($effects);
        $chosen = [];
        foreach ($kinds as $slot => $kind) {
            if (! $this->isLegalTarget($kind, (string) $targets[$slot], $seat, null, $source) || $this->protectedFrom($this->targetObject((string) $targets[$slot]), $source)) {
                throw new GameException("That is not a legal target for {$name}.");
            }
            if ($targets[$slot] !== '-') {
                $parts = explode(':', (string) $targets[$slot]);
                $identity = $parts[0].':'.(int) $parts[1];
                $group = $groups[$slot] ?? $slot;
                if (isset($chosen[$group][$identity])) {
                    throw new GameException("Choose distinct targets within each target clause of {$name}.");
                }
                $chosen[$group][$identity] = true;
            }
        }
        if (($wrong = $this->whyNotTogether($effects, $targets)) !== null) {
            throw new GameException("Choose {$wrong} for {$name}.");
        }
    }

    /**
     * The activated abilities a player could activate right now, as
     * `[objectId, abilityIndex]` pairs.
     *
     * @param int $seat
     *
     * @return array<int, array{0: int, 1: int}>
     */
    public function activatableAbilities(int $seat): array
    {
        if ($this->stage !== self::PLAYING || $this->priority !== $seat) {
            return [];
        }

        return $this->asItIs(fn (): array => $this->findActivatableAbilities($seat));
    }

    /**
     * Looks for the abilities {@see activatableAbilities()} answers with.
     *
     * @param int $seat
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function findActivatableAbilities(int $seat): array
    {
        $abilities = [];
        foreach ($this->permanents() as $object) {
            foreach (array_keys($object->definition()->activated) as $index) {
                if (self::mayActivate($seat, $object, $index) && $this->canActivate($seat, $object->id, $index)) {
                    $abilities[] = [$object->id, $index];
                }
            }
        }
        // Channel, reinforce and the like: abilities activated by discarding the card from your hand.
        foreach ($this->players[$seat]->hand as $id) {
            foreach ($this->objects[$id]->definition()->activated as $index => $ability) {
                if (($ability['hand'] ?? false) && $this->canActivate($seat, $id, $index)) {
                    $abilities[] = [$id, $index];
                }
            }
        }
        // Renew and the like: abilities activated by exiling the card from your graveyard.
        foreach ($this->players[$seat]->graveyard as $id) {
            foreach ($this->objects[$id]->definition()->activated as $index => $ability) {
                if (($ability['graveyard'] ?? false) && $this->canActivate($seat, $id, $index)) {
                    $abilities[] = [$id, $index];
                }
            }
        }
        // An emblem's.
        foreach ($this->emblems($seat) as $emblem) {
            foreach (array_keys($emblem->definition()->activated) as $index) {
                if ($this->canActivate($seat, $emblem->id, $index)) {
                    $abilities[] = [$emblem->id, $index];
                }
            }
        }
        // `Activate only if CARDNAME is suspended.`, `Put CARDNAME from exile onto the battlefield.`
        foreach ($this->exile as $id) {
            foreach ($this->objects[$id]->faceDown ? [] : $this->objects[$id]->definition()->activated as $index => $ability) {
                if (($ability['suspended'] ?? $ability['exiled'] ?? false) && $this->canActivate($seat, $id, $index)) {
                    $abilities[] = [$id, $index];
                }
            }
        }

        return $abilities;
    }

    /**
     * Whether a player could activate an ability now: the timing and its
     * limits allow it, it has legal targets and they can pay its cost.
     *
     * @param int $seat
     * @param int $id
     * @param int $index Among the card's {@see CardDefinition::$activated}.
     *
     * @return bool
     */
    public function canActivate(int $seat, int $id, int $index): bool
    {
        if ($this->whyNotActivate($seat, $id, $index) !== null) {
            return false;
        }
        $object = $this->objects[$id];
        $ability = $object->definition()->activated[$index];
        if (self::leavesX($ability['cost'])) {
            // An X that can be paid, and with a target for it, was found.
            return true;
        }
        $targets = array_map(fn (string $kind) => $this->targetOptions($seat, $kind, null, $id), $this->abilityKinds($seat, $id, $index));
        if (in_array([], $targets, true) || ! $this->goTogether($ability['effects'], $targets)) {
            return false;
        }

        return $this->abilityPayment($seat, $object, $ability) !== null;
    }

    /**
     * The targets an ability needs. For `mana value X`, with no X chosen,
     * whatever an X its controller can pay would allow.
     *
     * @param int      $seat
     * @param int      $id
     * @param int      $index Among the card's {@see CardDefinition::$activated}.
     * @param int|null $x     The X its controller chose.
     *
     * @return string[]
     */
    public function abilityKinds(int $seat, int $id, int $index, ?int $x = null): array
    {
        $ability = $this->objects[$id]->definition()->activated[$index];
        // `any target chosen at random`: nobody is asked for one.
        if (array_column($ability['effects'], 'atRandom') !== []) {
            return [];
        }
        if (! self::leavesX($ability['cost'])) {
            return self::targetKindsOf($ability['effects']);
        }
        $most = $x ?? max([0, ...$this->abilityXs($seat, $id, $index)]);

        return self::kindsForX(self::targetKindsOf(self::forX($ability['effects'], $most)), $most, $x === null);
    }

    /**
     * The targets picked so far for an ability, as {@see withoutMore()}.
     *
     * @param int      $id
     * @param int      $index
     * @param int|null $x
     * @param string[] $targets
     *
     * @return string[]
     */
    public function activateWithoutMore(int $id, int $index, ?int $x, array $targets): array
    {
        return self::withoutMore(self::abilityWithX($this->objects[$id]->definition()->activated[$index] ?? ['cost' => [], 'effects' => []], (int) $x)['effects'], $targets);
    }

    /**
     * Whether an ability is turning a face-down permanent face up, a special
     * action that does not use the stack (rule 702.37e).
     *
     * @param array $ability
     *
     * @return bool
     */
    private static function isSpecialAction(array $ability): bool
    {
        return in_array($ability['effects'][0]['type'] ?? null, ['face_up', 'open_door'], true);
    }

    /**
     * Whether an ability is a mana ability (rule 605.1a): it could add mana,
     * has no target and is no loyalty ability. It does not use the stack.
     *
     * @param array $ability
     *
     * @return bool
     */
    public static function isManaAbility(array $ability): bool
    {
        return array_intersect(['mana', 'add_mana'], array_column($ability['effects'], 'type')) !== []
            && self::targetKindsOf($ability['effects']) === [] && ! isset($ability['cost']['loyalty']);
    }

    /** Whether an ability of this permanent is this player's to activate: its controller's, unless it says `Any player may activate this ability.` */
    private static function mayActivate(int $seat, GameObject $object, int $index): bool
    {
        return match ($object->definition()->activated[$index]['who'] ?? 'you') {
            'any' => true,
            'opp' => $object->controller !== $seat,
            default => $object->controller === $seat,
        };
    }

    /** @param int|null $x The X chosen for its cost, or null before it is: then any that can be paid will do. */
    private function whyNotActivate(int $seat, int $id, int $index, ?int $x = null): ?string
    {
        $object = $this->objects[$id] ?? null;
        $fromHand = (bool) ($object?->definition()->activated[$index]['hand'] ?? false);
        if ($fromHand && ($object->zone !== GameObject::HAND || $object->owner !== $seat)) {
            return 'That card is not in your hand.';
        }
        $fromGraveyard = (bool) ($object?->definition()->activated[$index]['graveyard'] ?? false);
        if ($fromGraveyard && ($object->zone !== GameObject::GRAVEYARD || $object->owner !== $seat)) {
            return 'That card is not in your graveyard.';
        }
        $fromExile = (bool) ($object?->definition()->activated[$index]['suspended'] ?? false);
        if ($fromExile && (! $this->isSuspended($object) || $object->owner !== $seat)) {
            return 'That card is not suspended.';
        }
        if (($object?->definition()->activated[$index]['exiled'] ?? false) && ($object->zone !== GameObject::EXILE || $object->owner !== $seat || $object->faceDown)) {
            return 'That card is not in exile.';
        }
        $fromExile = $fromExile || $object?->zone === GameObject::EXILE && ($object->definition()->activated[$index]['exiled'] ?? false) || $object?->zone === GameObject::COMMAND && in_array($object, $this->emblems($seat), true);
        if (! $fromHand && ! $fromGraveyard && ! $fromExile && ($object === null || $object->zone !== GameObject::BATTLEFIELD || ! self::mayActivate($seat, $object, $index))) {
            return 'You do not control that permanent.';
        }
        $card = $object->definition();
        $ability = $card->activated[$index] ?? null;
        if ($ability === null) {
            return "{$card->name} has no such ability.";
        }
        if (in_array('double_damage_turn', array_column($ability['effects'], 'type'), true)
            && count($this->damageEffects) + count(array_filter($this->stack, fn (array $item) => in_array('double_damage_turn', array_column($item['effects'] ?? [], 'type'), true))) >= 32) {
            return 'The supported limit of 32 damage-doubling effects has been reached.';
        }
        if (($split = $this->splitSecond()) !== null && ! self::isManaAbility($ability)) {
            return "{$split} has split second: no abilities can be activated while it is on the stack.";
        }
        if ($this->priority !== $seat || $this->pendingChoice !== null) {
            return 'You do not have priority.';
        }
        if (! self::isSpecialAction($ability) && $this->hasKeyword($object, "abilities can't be activated")) {
            return "{$card->name}'s activated abilities can't be activated.";
        }
        if (! self::isSpecialAction($ability) && ! self::isManaAbility($ability) && $this->hasKeyword($object, "nonmana abilities can't be activated")) {
            return "{$card->name}'s activated abilities can't be activated unless they're mana abilities.";
        }
        if (($ability['effects'][0]['type'] ?? null) === 'face_up' && ($holder = $this->forbiddenBy('unmask', $seat, $object)) !== null) {
            return "{$holder} stops you turning permanents face up.";
        }
        if (! self::isSpecialAction($ability) && ($holder = $this->forbiddenBy('activate', $seat, $object, $ability)) !== null) {
            return "{$holder} stops you activating abilities of {$card->name}.";
        }
        if ($ability['sorcery'] && ! $this->sorcerySpeed($seat) && ! (self::isEquip($ability) && $this->isRuled('equips at once', $seat)) && ! (isset($ability['cost']['loyalty']) && $this->loyaltyRules($object, 'any') > 0)) {
            return "That ability of {$card->name} can be activated only in your own main phase, when the stack is empty.";
        }
        // `Activate only if you control an artifact.`, `Activate only during your turn.`
        if (isset($ability['if']) && ! $this->conditionMet($ability['if'], $object, $seat)) {
            return "That ability of {$card->name} can't be activated now: ".lcfirst((string) preg_replace('/^.*Activate only /', 'it can be activated only ', $ability['text']));
        }
        if (isset($ability['fromLevel']) && $this->classLevel($object) !== $ability['fromLevel']) {
            return $this->classLevel($object) > $ability['fromLevel'] ? "{$card->name} is already past that level." : "{$card->name} must reach level {$ability['fromLevel']} first.";
        }
        if (! $this->gained($object, $ability)) {
            return match (true) {
                isset($ability['charge']) => "{$card->name} needs {$ability['charge']} charge counters for that ability.",
                isset($ability['maxSpeed']) => "{$card->name} needs you at max speed for that ability.",
                isset($ability['band']) => "{$card->name} doesn't have that ability at its level.",
                default => "{$card->name} gains that ability at level {$ability['classLevel']}.",
            };
        }
        if (($ability['cost']['station'] ?? false) && $this->stationCrew($object) === null) {
            return "{$card->name} needs another untapped creature you control to station it.";
        }
        // How often loyalty abilities may be activated is asked below. Modes with one limit share a key of their own, under a negative one.
        $counted = $ability['together'] ?? $index;
        if ($ability['once'] && ! isset($ability['cost']['loyalty']) && ($object->used[$counted] ?? 0) === $this->turn
            && ! (($ability['boast'] ?? false) && ($object->activations[$index] ?? 0) < 2 && $this->isRuled('boasts twice', $seat))) {
            return "You have already activated that ability of {$card->name} this turn.";
        }
        if (isset($ability['perTurn']) && ($object->used[$index] ?? 0) === $this->turn && ($object->activations[$index] ?? 0) >= $ability['perTurn']) {
            return "You have already activated that ability of {$card->name} ".($ability['perTurn'] === 2 ? 'twice' : 'three times').' this turn.';
        }
        if (($ability['ever'] ?? false) && isset($object->used[$counted]) && ! $this->exhaustsAgain($seat, $ability)
            // Wonder Man: once more for each that says so.
            && ! (($ability['power-up'] ?? false) && ($object->activations[$index] ?? 1) <= count(array_filter($this->standing('powers up again'), fn (array $rule) => $rule[0]->controller === $seat)))) {
            return "You have already activated that ability of {$card->name}.";
        }
        $cost = $ability['cost'];
        if (self::leavesX($cost)) {
            if ($x === null && $this->abilityXs($seat, $id, $index, 1) === []) {
                return "There is no X you can choose for {$card->name}'s ability.";
            }
            if ($x !== null && ($only = $this->onlyX($seat, $id, $index)) !== null && $x !== $only) {
                return "X is {$only} for {$card->name}'s ability.";
            }
            // `Craft with four or more …`, `X can't be 0.`
            $least = max([(int) str_contains($ability['text'], "X can't be 0"), ...array_column($cost['items'] ?? [], 'least')]);
            if ($x !== null && $x < $least) {
                return "X can't be less than {$least} for {$card->name}'s ability.";
            }
            $cost = $x === null ? ['items' => []] + (($cost['loyalty'] ?? null) === '-X' ? ['loyalty' => 0] : []) + $cost : self::costWithX($cost, $x);
        }
        $cost = $this->loyaltyCost($seat, $cost);
        if (isset($cost['loyalty'])) {
            // One loyalty ability per planeswalker per turn (rule 606.3), unless something says otherwise.
            $times = 0;
            foreach ($object->used as $used => $turn) {
                $times += $turn === $this->turn && isset($card->activated[$used]['cost']['loyalty']) ? $object->activations[$used] ?? 1 : 0;
            }
            if ($times > 0 && $times >= ($this->loyaltyRules($object, 'twice') > 0 ? 2 : 1) + $this->loyaltyRules($object, 'again')) {
                return "You have already activated a loyalty ability of {$card->name} this turn.";
            }
            if ($cost['loyalty'] < 0 && $object->counter('loyalty') < -$cost['loyalty']) {
                return "{$card->name} does not have enough loyalty.";
            }
        }
        if ($cost['tap'] ?? false) {
            if ($object->tapped) {
                return "{$card->name} is tapped.";
            }
            if ($this->isCreature($object) && $object->sick && ! $this->actsAtOnce($object)) {
                return "{$card->name} has not been under your control since your turn began.";
            }
        }
        if ($cost['untap'] ?? false) {
            if (! $object->tapped) {
                return "{$card->name} is untapped.";
            }
            if ($this->isCreature($object) && $object->sick && ! $this->actsAtOnce($object)) {
                return "{$card->name} has not been under your control since your turn began.";
            }
        }
        if (isset($cost['crew']) && $this->crew($seat, $object, $cost['crew']) === null) {
            return (str_starts_with(strtolower($card->activated[$index]['text']), 'saddle') ? 'Saddling' : 'Crewing')." {$card->name} needs untapped creatures with total power {$cost['crew']} or more.";
        }
        if (($cost['life'] ?? 0) > $this->players[$seat]->life) {
            return 'You do not have enough life.';
        }
        if (($cost['life'] ?? 0) > 0 && $this->isUnpaid('life') || ($cost['sacrifice'] ?? false) && $this->isUnpaid('sacrifice', $object)) {
            return "The cost of {$object->name()} can't be paid.";
        }
        if (($cost['energy'] ?? 0) > $this->players[$seat]->energy) {
            return 'You do not have enough energy.';
        }
        if (isset($cost['remove']) && $object->counter($cost['remove'][0]) < $cost['remove'][1]) {
            return "{$object->name()} needs {$cost['remove'][1]} {$cost['remove'][0]} counters.";
        }
        if (($cost['discard'] ?? 0) > count($this->players[$seat]->hand)) {
            return 'You have no card to discard.';
        }
        if (isset($cost['items']) && $this->costPlan($seat, $object, $cost['items'], self::givesUpItself($cost)) === null) {
            return 'You cannot '.self::sayItems($cost['items']).'.';
        }
        if (isset($cost['fodder']) && $this->fodderMany($seat, $object, $cost['fodder'], $cost['fodderCount'] ?? 1) === null) {
            return 'You have no '.ObjectText::say(explode(' ', $cost['fodder'], 2)[1] ?? 'creature').' to sacrifice.';
        }
        if (isset($cost['bounce']) && $this->bounceFodder($seat, $object, $cost['bounce']) === null) {
            return 'You have no '.($cost['bounce'][1] ? 'untapped ' : '').explode(' ', $cost['bounce'][0], 2)[1].' to return.';
        }
        if (isset($cost['removeAny']) && $this->counterHost($seat, $object, $cost['removeAny']) === null) {
            return 'You control no '.strtok($cost['removeAny'][2], ' ')." with {$cost['removeAny'][1]} {$cost['removeAny'][0]} counters.";
        }
        if (($cost['mill'] ?? 0) > count($this->players[$seat]->library)) {
            return 'Your library is too small to mill.';
        }
        if (isset($cost['exileGrave']) && $this->graveFodder($seat, $cost['exileGrave'], $cost['exileGraveKind'] ?? 'card') === null) {
            return "You need {$cost['exileGrave']} cards in your graveyard.";
        }
        if (($cost['forage'] ?? false) && $this->graveFodder($seat, 3) === null && $this->fodderMany($seat, $object, 'any Food', 1) === null) {
            return 'To forage, you need three cards in your graveyard or a Food.';
        }

        return null;
    }

    /**
     * Merges a mutating creature spell into its target (rule 721): on top
     * when it is the bigger creature, else under it. The merged permanent
     * has every card's abilities (see GameObject::definition()).
     *
     * @param GameObject $spell
     * @param GameObject $host
     *
     * @return void
     */
    private function mutate(GameObject $spell, GameObject $host): void
    {
        $over = (int) $spell->printed()->power + (int) $spell->printed()->toughness > $this->power($host) + $this->toughness($host);
        $this->removeFromZone($spell);
        $spell->moveTo(GameObject::GONE);
        $host->addMutation($spell->id, $spell->card, $over);
        $this->log("{$spell->printed()->name} mutates ".($over ? 'onto' : 'under')." {$host->name()}.");
        $this->trigger($host, 'mutates', $host->controller);
        $this->tell('one:mutated', $host->controller, $host);
    }

    /**
     * Exiles a haunt card haunting a creature (rule 702.55): an opponent's weakest, else its controller's own.
     *
     * @param GameObject $card
     * @param int        $controller
     * @param bool       $spell      Whether it is a resolving spell, still on the stack.
     *
     * @return bool Whether it found a creature to haunt.
     */
    private function haunt(GameObject $card, int $controller, bool $spell = false): bool
    {
        $creature = null;
        foreach ([...array_filter(array_keys($this->players), fn (int $seat) => $seat !== $controller), $controller] as $seat) {
            $creature ??= $this->weakest($seat, fn (GameObject $o) => $o->id !== $card->id && $this->isCreature($o));
        }
        if ($creature === null) {
            return false;
        }
        $this->moveTo($card, GameObject::EXILE);
        $card->exiledBy = "haunt:{$creature->id}:{$creature->incarnation}";
        $this->log("{$card->name()} haunts {$creature->name()}.");

        return true;
    }

    /**
     * The tapped creature web-slinging returns to its owner's hand: the weakest.
     *
     * @param int $seat
     * @param int $id   The spell being cast.
     *
     * @return GameObject|null
     */
    private function webslinger(int $seat, int $id): ?GameObject
    {
        return $this->weakest($seat, fn (GameObject $o) => $o->id !== $id && $o->tapped && $this->isCreature($o), deed: 'return');
    }

    /**
     * `Whenever you discard a creature card, …` (the card is the context)
     * and `Whenever an opponent discards a card, …` (that player is).
     *
     * @param int $seat Who discarded it.
     * @param int $id   The card.
     *
     * @return void
     */
    private function discardedBy(int $seat, int $id): void
    {
        $this->happens('discarded', $seat, $this->objects[$id]);
        $this->tell('one:discarded', $seat, $this->objects[$id], ['whose' => $this->doer]);
        foreach ($this->watchers() as $permanent) {
            if ($permanent->controller === $seat) {
                $this->trigger($permanent, 'you_discard_kind', $seat, null, $id);
            } else {
                $this->trigger($permanent, 'opponent_discards', $permanent->controller, null, $seat);
            }
        }
    }

    /**
     * Sacrifices a permanent (rule 701.21), then triggers `Whenever you
     * sacrifice a permanent, …` on its controller's permanents, itself
     * included, and `Whenever a player (an opponent) sacrifices …` on everyone's.
     *
     * @param GameObject $object
     * @param string[]   $how    What for, as `emerge`.
     *
     * @return void
     */
    private function sacrifice(GameObject $object, array $how = []): void
    {
        if (! $this->canBeSacrificed($object)) {
            $this->log("{$object->name()} can't be sacrificed.");

            return;
        }
        $seat = $object->controller;
        $characteristics = $this->deathObserverBatch?->characteristicsOf($object);
        $watchers = $characteristics !== null ? $this->deathObserverBatch->observers : array_map(fn (GameObject $watcher) => clone $watcher, $this->watchers());
        $characteristics ??= new DepartureCharacteristics($object->definition(), $this->isCreature($object), manaValue: $object->battlefieldManaValue());
        $this->happens('sacrificed', $seat, $object);
        $this->moveTo($object, GameObject::GRAVEYARD);
        foreach ($watchers as $watcher) {
            $actual = $this->objects[$watcher->id];
            $watcher->used = array_replace($watcher->used, $actual->used);
            if ($watcher->id === $object->id) {
                $this->trigger($watcher, 'sacrificed', $seat, $watcher->incarnation, sourceDefinition: $watcher->definition());
            }
            $this->trigger($watcher, $watcher->controller === $seat ? 'you_sacrifice' : 'opponent_sacrifices', $watcher->controller, $watcher->incarnation, $object->id, $characteristics, $watcher->definition());
            $this->trigger($watcher, 'player_sacrifices', $watcher->controller, $watcher->incarnation, $object->id, $characteristics, $watcher->definition());
            $this->whileTold(['seat' => $seat] + ($how === [] ? [] : ['how' => $how]), fn () => $this->trigger($watcher, 'one:sacrificed', $watcher->controller, $watcher->incarnation, $object->id, $characteristics, $watcher->definition()));
            if ($actual->zone === GameObject::BATTLEFIELD && $actual->incarnation === $watcher->incarnation) {
                $actual->used = array_replace($actual->used, $watcher->used);
            }
        }
    }

    /**
     * What `Sacrifice a creature` sacrifices: the weakest other creature, or the source itself when that is all there is.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param string     $which  `any`, or `other` for `Sacrifice another creature`; with ` artifact` for an artifact.
     * @param int[]       $except
     * @param string|null $wanted See {@see weakest()}.
     *
     * @return GameObject[] What it could, in that order.
     */
    private function fodder(int $seat, GameObject $source, string $which, array $except = [], ?string $wanted = null): array
    {
        // `any creature`, `other artifact`, `any Food`, …: see Game::objectFits().
        $kind = explode(' ', $which, 2)[1] ?? 'creature';
        $fits = $kind === 'creature' ? fn (GameObject $o) => $this->isCreature($o) : fn (GameObject $o) => $this->objectFits($o, $kind, null, $source);

        return [
            ...$this->weakestFirst($seat, fn (GameObject $o) => $o->id !== $source->id && ! in_array($o->id, $except, true) && $fits($o), $wanted),
            ...(str_starts_with($which, 'any') && ! in_array($source->id, $except, true) && $source->zone === GameObject::BATTLEFIELD && $source->controller === $seat && $fits($source) ? [$source] : []),
        ];
    }

    /**
     * Several permanents for one cost: `Sacrifice two creatures`, `Tap two
     * untapped creatures you control`; the weakest first.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param string     $which  As for {@see fodder()}.
     * @param int        $count
     * @param bool       $untapped Only untapped ones, never the source itself.
     * @param string|null $wanted  See {@see weakest()}.
     *
     * @return GameObject[]|null Null when there are not enough.
     */
    private function fodderMany(int $seat, GameObject $source, string $which, int $count, bool $untapped = false, ?string $wanted = null): ?array
    {
        $except = array_filter($this->permanents($seat), fn (GameObject $o) => $untapped ? $o->tapped || $o->id === $source->id : $this->isUnpaid('sacrifice', $o));
        $found = $this->fodder($seat, $source, $which, array_map(fn (GameObject $o) => $o->id, $except), $wanted);

        return count($found) < $count ? null : array_slice($this->chosen($seat, $found, $count, $untapped ? 'return' : 'sacrifice'), 0, $count);
    }

    /**
     * What `Return a land you control to its owner's hand` returns: a tapped
     * one first (it has already given its mana), else the weakest.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param array      $bounce [`any land`/`other creature`, untapped only].
     *
     * @return GameObject|null
     */
    private function bounceFodder(int $seat, GameObject $source, array $bounce): ?GameObject
    {
        [$which, $untapped] = $bounce;
        if ($untapped) {
            return $this->fodderMany($seat, $source, $which, 1, true)[0] ?? null;
        }

        $found = $this->fodder($seat, $source, $which);
        usort($found, fn (GameObject $a, GameObject $b) => [! $a->tapped || $a->id === $source->id] <=> [! $b->tapped || $b->id === $source->id]);

        return $this->chosen($seat, $found, 1, 'return')[0] ?? null;
    }

    /**
     * What `Remove a +1/+1 counter from a creature you control` takes from:
     * the permanent with the most of them, itself included unless `another`.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param array      $remove [counter kind, how many, `creature`/`artifact`/`permanent`, another].
     *
     * @return GameObject|null
     */
    private function counterHost(int $seat, GameObject $source, array $remove): ?GameObject
    {
        [$kind, $count, $type, $another] = $remove;
        // `a permanent you control or suspended card you own`
        $more = $type !== 'permanent or suspended' ? [] : array_filter(array_map(fn (int $id) => $this->objects[$id], $this->exile), fn (GameObject $o) => $o->owner === $seat && $this->isSuspended($o));
        $hosts = array_filter([...$this->permanents($seat), ...$more], fn (GameObject $o) => $o->counter($kind) >= $count && (str_starts_with($type, 'permanent') || ($type === 'creature' ? $this->isCreature($o) : $this->objectFits($o, $type))) && ! ($another && $o->id === $source->id));
        usort($hosts, fn (GameObject $a, GameObject $b) => $b->counter($kind) <=> $a->counter($kind));

        return $this->chosen($seat, $hosts, 1, 'remove')[0] ?? null;
    }

    /** @return array<string, string> How a player can forage now, and what is said of it. */
    private function waysToForage(int $seat, GameObject $source): array
    {
        return array_filter([
            'graveyard' => $this->unasked(fn () => $this->graveFodder($seat, 3)) === null ? '' : 'exile three cards from your graveyard',
            'food' => $this->unasked(fn () => $this->fodderMany($seat, $source, 'any Food', 1)) === null ? '' : 'sacrifice a Food',
        ]);
    }

    /**
     * `Whenever you forage, …` (Bloomburrow): once a player has foraged.
     *
     * @param int $seat
     */
    private function foraged(int $seat): void
    {
        foreach ($this->watchers($seat) as $permanent) {
            $this->trigger($permanent, 'you_forage', $seat);
        }
    }

    /**
     * Cards exiled from a graveyard to pay a cost (`Exile two cards from your
     * graveyard:`, forage): lands first, then the lowest mana value.
     *
     * @param int    $seat
     * @param int    $count
     * @param string $kind  `card`, or a kind {@see objectFits()} knows: `Exile a creature card from your graveyard:`.
     *
     * @return GameObject[]|null Null when there are not enough.
     */
    private function graveFodder(int $seat, int $count, string $kind = 'card'): ?array
    {
        $cards = array_values(array_filter(array_map(fn (int $id) => $this->objects[$id], $this->players[$seat]->graveyard), fn (GameObject $c) => $kind === 'card' || $this->objectFits($c, $kind)));
        if (count($cards) < $count) {
            return null;
        }
        usort($cards, fn (GameObject $a, GameObject $b) => [! $a->definition()->isLand(), $a->definition()->cost->manaValue()] <=> [! $b->definition()->isLand(), $b->definition()->cost->manaValue()]);

        return array_slice($this->chosen($seat, $cards, $count, 'exile'), 0, $count);
    }

    /**
     * The creatures tapped to crew a Vehicle (rule 702.122): untapped
     * creatures other than it with enough total power, those that could not
     * attack this turn anyway first, then the weakest.
     *
     * @param int        $seat
     * @param GameObject $vehicle
     * @param int        $power
     *
     * @return int[]|null Null when there are not enough.
     */
    private function crew(int $seat, GameObject $vehicle, int $power): ?array
    {
        // A Pilot token `crews Vehicles as though its power were 2 greater`.
        $does = in_array('Mount', $vehicle->definition()->subtypes, true) ? 'saddles' : 'crews';
        $counts = fn (GameObject $o): int => ($this->hasKeyword($o, "{$does} with its toughness") ? $this->toughness($o) : $this->power($o)) + ($this->hasKeyword($o, "{$does} with 2 more power") ? 2 : 0);
        $crew = array_values(array_filter($this->permanents($seat), fn (GameObject $o) => $o->id !== $vehicle->id && $this->isCreature($o) && ! $o->tapped && $counts($o) > 0 && ! $this->hasKeyword($o, "can't crew")));
        usort($crew, fn (GameObject $a, GameObject $b) => [! ($a->sick && ! $this->hasKeyword($a, 'haste')), $counts($a)] <=> [! ($b->sick && ! $this->hasKeyword($b, 'haste')), $counts($b)]);
        $chosen = [];
        $total = 0;
        foreach ($crew as $creature) {
            if ($total >= $power) {
                break;
            }
            $chosen[] = $creature->id;
            $total += $counts($creature);
        }
        // Whoever the last of them made needless stays untapped, those that can attack first.
        $spare = array_map(fn (int $id) => $this->objects[$id], $chosen);
        usort($spare, fn (GameObject $a, GameObject $b) => [$a->sick, $counts($b)] <=> [$b->sick, $counts($a)]);
        foreach ($spare as $creature) {
            if ($total - $counts($creature) >= $power) {
                $total -= $counts($creature);
                $chosen = array_values(array_diff($chosen, [$creature->id]));
            }
        }

        $enough = fn (array $of) => array_sum(array_map(fn (GameObject $o) => $counts($o), $of)) >= $power;
        $crew = $this->chosenTogether($seat, $crew, $total >= $power ? array_map(fn (int $id) => $this->objects[$id], $chosen) : null, $enough, 'tap', "total power {$power} or more");

        return $crew === null ? null : array_map(fn (GameObject $o) => $o->id, $crew);
    }

    /**
     * How a player would pay an ability's costs, or null when they cannot.
     *
     * @param int        $seat
     * @param GameObject $object
     * @param array      $ability
     * @param string     $wardMana
     * @param int        $wardLife
     * @param ?array     $targets  Those chosen, or null before they are.
     *
     * @return array{life: int, pool: array<string, int>, tap: int[], float: array<string, int>, made: array<int, string>}|null
     */
    private function abilityPayment(int $seat, GameObject $object, array $ability, string $wardMana = '', int $wardLife = 0, ?array $targets = null): ?array
    {
        return $this->spendingOn(
            ['do' => 'activate', 'object' => $object, 'ability' => $ability, 'mana' => (isset($ability['cost']['x']) ? '{X}' : '').($ability['cost']['mana'] ?? '')],
            fn (): ?array => $this->abilityPlan($seat, $object, $ability, $wardMana, $wardLife, $targets)
        );
    }

    /** Works out {@see abilityPayment()}. */
    private function abilityPlan(int $seat, GameObject $object, array $ability, string $wardMana, int $wardLife, ?array $targets): ?array
    {
        // Reserve the source for its tap or untap cost rather than using it to produce mana.
        $exclude = (($ability['cost']['tap'] ?? false) || ($ability['cost']['untap'] ?? false)) ? [$object->id] : [];
        if (isset($ability['cost']['items'])) {
            $exclude = [...$exclude, ...$this->costReserved($seat, $object, $ability['cost']['items'], self::givesUpItself($ability['cost']))];
        }
        $mana = $ability['cost']['mana'] ?? '';
        [$tax, $mana, $floor] = $this->abilityTax($seat, $object, $ability, $mana, $targets);
        // Waterbend (TLA): its generic cost can be paid by tapping untapped artifacts and creatures, {1} each; not ward's.
        if (($ability['cost']['waterbend'] ?? false) && $wardMana === '') {
            return $this->payFor($seat, $mana, ($ability['cost']['life'] ?? 0) + $wardLife, $exclude, 0, self::flooredTax($mana, $tax, $floor), true, true);
        }

        return $this->payFor($seat, $mana.$wardMana, ($ability['cost']['life'] ?? 0) + $wardLife, $exclude, 0, self::flooredTax($mana, $tax, $floor), ($ability['cost']['convoke'] ?? false) && $wardMana === '');
    }

    /**
     * Activates an ability (rule 602): it goes on the stack and its costs
     * are paid, mana automatically, with ward's for opponents' permanents it
     * targets on top. The player keeps priority. Turning a face-down
     * permanent face up happens at once instead. A suspended paid tail has no
     * committed receipt until its damage choice completes.
     *
     * @param int      $seat
     * @param int      $id      A permanent they control.
     * @param int      $index   Among its card's {@see CardDefinition::$activated}.
     * @param string[] $targets One per target, as for {@see cast()}.
     * @param int|null $x       The X its controller chose, for a cost that leaves one; null for the most that can be paid and fits the targets.
     *
     * @return array|null
     */
    public function activate(int $seat, int $id, int $index, array $targets = [], ?int $x = null): ?array
    {
        $this->expect($seat, 'priority');
        $targets = array_values($targets);
        $leaves = isset($this->objects[$id]->definition()->activated[$index]) && $this->abilityLeavesX($id, $index);
        if ($x !== null && ($x < 0 || ! $leaves)) {
            throw new GameException('That ability has no X to choose.');
        }
        if (($reason = $this->whyNotActivate($seat, $id, $index, $x)) !== null) {
            throw new GameException($reason);
        }
        $object = $this->objects[$id];
        if ($leaves && $x === null) {
            $x = $this->xForTargets($seat, $id, $index, $targets);
        }
        $x = (int) $x;
        $ability = self::abilityWithX($object->definition()->activated[$index], $x);
        $kinds = self::kindsForX(self::targetKindsOf($ability['effects']), $x);
        $label = "{$object->name()}'s ability";
        if (array_column($ability['effects'], 'atRandom') !== []) {
            if ($targets !== []) {
                throw new GameException("The targets of {$label} are chosen at random.");
            }
            $targets = array_merge(...$this->optionsAtRandom(array_map(fn (string $kind) => $this->targetOptions($seat, $kind, null, $id), $kinds), $ability['effects']));
        }
        $this->checkTargets($kinds, $targets, $seat, $label, $object, $ability['effects']);
        $frozenTargets = $this->freezeChosenTargets($targets);
        $observation = $this->prepareWardObservation($frozenTargets, $seat);
        $execution = $this->prepareWardExecution($frozenTargets, $seat);
        [$wardMana, $wardLife, $wardDiscard] = $this->wardCost($frozenTargets, $seat, false);
        if ($wardDiscard + ($ability['cost']['discard'] ?? 0) > count($this->players[$seat]->hand)) {
            throw new GameException('You need a card in your hand to discard for ward.');
        }
        $payment = $this->abilityPayment($seat, $object, $ability, $wardMana, $wardLife, $frozenTargets);
        if ($payment === null) {
            throw new GameException('You cannot pay '.(($ability['cost']['mana'] ?? '').$wardMana ?: 'that cost').'.');
        }

        $player = $this->players[$seat];
        $cost = $ability['cost'];
        $crew = isset($cost['crew']) ? (array) $this->gather(fn () => $this->crew($seat, $object, $cost['crew'])) : [];
        $after = ['kind' => 'activate', 'seat' => $seat, 'object' => $id, 'incarnation' => $object->incarnation,
            'index' => $index, 'targets' => $frozenTargets, 'x' => $x, 'wardDiscard' => $wardDiscard, 'crew' => $crew]
            + ($execution === null ? [] : ['wardExecution' => $execution]);
        $this->spentOnThis = $payment['spent'];
        if ($this->pay($seat, $payment, $after)) {
            $this->pendingPaidWardObservation = $observation;

            return null;
        }

        return $this->finishPaidActivation($after, $observation);
    }

    /** Completes the remaining activation costs and queueing once, after mana damage. */
    private function finishPaidActivation(array $after, ?array $observation = null): ?array
    {
        ['seat' => $seat, 'object' => $id, 'index' => $index, 'targets' => $targets,
            'x' => $x, 'wardDiscard' => $wardDiscard, 'crew' => $crew] = $after;
        $object = $this->objects[$id];
        $snapshot = $this->damageSourceSnapshot($object, $seat, $after['incarnation']);
        $ability = self::abilityWithX(GameObject::fromArray($snapshot['object'])->definition()->activated[$index], $x);
        $cost = $this->loyaltyCost($seat, $ability['cost']);
        $player = $this->players[$seat];
        $kinds = self::kindsForX(self::targetKindsOf($ability['effects']), $x);
        $label = "{$object->name()}'s ability";
        $this->startPaying($object);
        if ($cost['tap'] ?? false) {
            $object->tapped = true;
        }
        if ($cost['untap'] ?? false) {
            $this->setTappedByEffect($object, false);
        }
        foreach ($crew as $creature) {
            $this->objects[$creature]->tapped = true;
        }
        if (isset($cost['crew'])) {
            $this->crewedBy($crew, $object, $ability['effects'][0]['type'] === 'saddled' ? 'saddles' : 'crews');
        }
        foreach (isset($cost['fodder']) ? (array) $this->fodderMany($seat, $object, $cost['fodder'], $cost['fodderCount'] ?? 1, false, TextParser::sacrificeCounts($ability['effects'])) : [] as $fodder) {
            $this->log("{$player->name} sacrifices {$fodder->name()}.");
            $sacrificed = $this->pinTarget("o:{$fodder->id}");
            $this->sacrifice($fodder);
        }
        if (isset($cost['items'])) {
            $sacrificed = $this->payItems($seat, $object, $cost['items'], $label, self::givesUpItself($cost)) ?? $sacrificed ?? null;
        }
        if (isset($cost['bounce']) && ($bounced = $this->bounceFodder($seat, $object, $cost['bounce'])) !== null) {
            $this->log("{$player->name} returns {$bounced->name()} to its owner's hand.");
            $this->moveTo($bounced, GameObject::HAND);
        }
        if (isset($cost['removeAny']) && ($host = $this->counterHost($seat, $object, $cost['removeAny'])) !== null) {
            // The last time counter of a suspended card: see timeRunsOut().
            $this->takeCounters($host, $cost['removeAny'][0], $cost['removeAny'][1], $seat);
            $this->log("{$player->name} removes {$cost['removeAny'][1]} {$cost['removeAny'][0]} counter".($cost['removeAny'][1] === 1 ? '' : 's')." from {$host->name()}.");
        }
        if (($cost['mill'] ?? 0) > 0) {
            $this->mill($seat, $cost['mill']);
        }
        // Forage: exile three cards from your graveyard or sacrifice a Food; the graveyard when it can.
        $forage = ($cost['forage'] ?? false) ? $this->chosenWay($seat, 'forage', $this->waysToForage($seat, $object)) : null;
        $exiled = isset($cost['exileGrave']) ? $this->graveFodder($seat, $cost['exileGrave'], $cost['exileGraveKind'] ?? 'card') : ($forage === 'graveyard' ? $this->graveFodder($seat, 3) : null);
        if ($forage === 'food' && ($food = $this->fodderMany($seat, $object, 'any Food', 1)[0] ?? null) !== null) {
            $this->log("{$player->name} forages, sacrificing {$food->name()}.");
            $this->sacrifice($food);
        }
        foreach ($exiled ?? [] as $card) {
            $this->moveTo($card, GameObject::EXILE);
        }
        if ($exiled !== null) {
            $this->log("{$player->name} exiles ".implode(', ', array_map(fn (GameObject $c) => $c->name(), $exiled)).' from their graveyard.');
        }
        if ($cost['forage'] ?? false) {
            $this->foraged($seat);
        }
        $effects = isset($sacrificed) ? $this->telling($ability['effects'], 'sacrificed', $sacrificed) : $ability['effects'];
        $effects = ($ability['suspended'] ?? false) ? self::doneInExile($effects, $object->incarnation) : $effects;
        if (($ability['graveyard'] ?? $ability['exiled'] ?? $ability['entersFrom'] ?? false) && ! ($cost['exileSelf'] ?? false)) {
            $effects = array_map(fn (array $effect) => ($effect['self'] ?? false) ? ['graveyardSelf' => $object->incarnation] + $effect : $effect, $effects);
        }
        if ($cost['exileBattlefield'] ?? false) {
            // `Exile CARDNAME: Return CARDNAME to the battlefield transformed.`: what it is once that is paid.
            $effects = array_map(fn (array $effect) => $effect['type'] === 'return_self' && ($effect['self'] ?? false) ? ['graveyardSelf' => $object->incarnation + 1] + $effect : $effect, $effects);
        }
        $paidExile = $this->donePaying($object);
        if ($cost['station'] ?? false) {
            $station = $this->stationCrew($object);
            $station->tapped = true;
            $effects[0]['amount'] = $this->stationPower($station);
            $crew = [$station->id];
        }
        if (self::isEquip($ability)) {
            $this->happens('equip', $seat, $object);
        }
        if (isset($cost['loyalty'])) {
            $this->happens('loyal', $seat, $object);
            if ($cost['loyalty'] > 0) {
                $this->putCounters($object, 'loyalty', $cost['loyalty'], $seat, true);
            } else {
                $cost['loyalty'] < 0 ? $this->takeOff($object, 'loyalty', -$cost['loyalty']) : $object->addCounters('loyalty', $cost['loyalty']);
            }
        }
        $this->usesEnergy($seat, $cost['energy'] ?? 0);
        if ($cost['discardSelf'] ?? false) {
            $this->discardCards($seat, [$object->id]);
        }
        if ($cost['exileSelf'] ?? false) {
            $this->moveTo($object, GameObject::EXILE);
        }
        // `Discard a card` as a cost, with ward's: the cheapest cards.
        $this->discardCheapest($seat, $wardDiscard + ($cost['discard'] ?? 0), 0, TextParser::handCounts($ability['effects'], 'discarded'));
        if (isset($cost['remove'])) {
            $this->takeOff($object, $cost['remove'][0], $cost['remove'][1]);
            $this->tookOff($cost['remove'][0], $cost['remove'][1], $seat);
            if ($cost['remove'][0] === 'time') {
                $this->timeRunsOut($object);
            }
        }
        $this->gathered();

        $mana = self::isManaAbility($ability);
        if ($mana && ($cost['tap'] ?? false)) {
            $effects = $this->tappedByHand($effects, $object);
            $this->tell('one:produced', $seat, $object);
        }

        if (self::isSpecialAction($ability)) {
            if ($ability['effects'][0]['type'] === 'open_door') {
                $this->passes = 0;
                $this->turnLock($object, $ability['effects'][0]['door'], $seat);
            } else {
                // The first of its costs is the one it is turned up for by morph; see CardDefinition::faceDownCard().
                $object->castX = $x;
                $this->turnFaceUp($object, ($object->printed()->morph['kind'] ?? null) === 'megamorph' && $index === 0);
            }
            $this->settle();

            return null;
        }
        // One that can be activated only so often in all counts every time.
        $object->activations[$index] = ($object->used[$index] ?? 0) === $this->turn || ($ability['ever'] ?? false) ? ($object->activations[$index] ?? 0) + 1 : 1;
        $object->used[$index] = $this->turn;
        if (isset($ability['together'])) {
            $object->used[$ability['together']] = $this->turn;
        }
        if ($ability['mode'] ?? false) {
            $this->facesDilemma($seat, $object);
        }
        // `If this ability has been activated four or more times this turn, …`; see TextParser::countingItself().
        if (preg_match('/\btimes (activated \d+)/', (string) json_encode($ability['effects']), $counts)) {
            $this->happens("{$counts[1]} {$object->incarnation}", $seat, $object);
        }
        // Capture source identity before paying self-zone-change costs (CR 602.2h: all costs are paid before activation completes).
        $sourceIncarnation = $object->incarnation;
        $sourceName = $object->name();
        if ($cost['sacrifice'] ?? false) {
            $this->sacrifice($object);
            $this->log("{$player->name} sacrifices {$sourceName}.", $seat, "sac {$sourceName}");
        }
        if (($cost['exileBattlefield'] ?? false) && $object->zone === GameObject::BATTLEFIELD) {
            $this->log("{$player->name} exiles {$sourceName}.");
            $this->moveTo($object, GameObject::EXILE);
        }
        if (($cost['bounceSelf'] ?? false) && $object->zone === GameObject::BATTLEFIELD) {
            $this->log("{$player->name} returns {$sourceName} to its owner's hand.");
            $this->moveTo($object, GameObject::HAND);
        }
        $how = [...(isset($cost['loyalty']) ? ['loyalty'] : []), ...((int) ($cost['loyalty'] ?? 0) <= -2 ? ['downward'] : []), ...($ability['exhaust'] ?? false ? ['exhaust'] : []), ...($ability['boast'] ?? false ? ['boast'] : []), ...(str_starts_with($ability['text'], 'Outlast') ? ['outlast'] : [])];
        $abilityEntry = [
            'source' => $object->id,
            'incarnation' => $sourceIncarnation,
            'controller' => $seat,
            'effects' => $effects,
            'kinds' => $kinds,
            'label' => $label,
            'x' => $x,
            'exiled' => $paidExile,
            'paid' => $this->paidDeeds(),
            'spent' => $this->spentOnThis,
            'how' => ['activated', ...$how],
        ];
        if ($mana) {
            // CR 605.3b: Activated mana abilities do not use the stack; they resolve immediately and never emit stack events.
            $committed = [
                'id' => $this->nextStackId++,
                'object' => $object->id,
                'incarnation' => $sourceIncarnation,
                'controller' => $seat,
                'x' => $x,
                'targets' => $targets,
                'kind' => 'ability',
                'effects' => $effects,
                'kinds' => $kinds,
                'label' => $label,
                'how' => ['activated', ...$how],
            ] + ($this->spentOnThis === '' ? [] : ['spent' => $this->spentOnThis]) + ($paidExile !== [] ? ['exiled' => $paidExile] : []) + ($abilityEntry['paid'] !== [] ? ['paid' => $abilityEntry['paid']] : []);
            $this->passes = 0;
            $this->log("{$label} is activated.", $seat, $sourceName.'*'.($crew === [] ? '' : ' (crew '.implode(', ', array_map(fn (int $c) => $this->objects[$c]->name(), $crew)).')'));
            if ($ability['cost']['waterbend'] ?? false) {
                $this->bends('water', $seat);
            }
            $this->whileCaused($committed, function () use ($seat, $object): void {
                $this->happens('activated for mana', $seat, $object);
            });
            $this->commitWardObservation($observation, $committed);
            $this->commitWardExecution($after['wardExecution'] ?? null, $committed);
            $this->resolveManaAbility($committed);
            $this->settle();

            return $committed;
        }
        $committed = $this->pushAbility($abilityEntry, $targets, 'is activated', $sourceName.'*'.($crew === [] ? '' : ' (crew '.implode(', ', array_map(fn (int $c) => $this->objects[$c]->name(), $crew)).')'), frozenTargets: $targets);
        if ($ability['cost']['waterbend'] ?? false) {
            $this->bends('water', $seat);
        }
        $this->whileCaused($committed, function () use ($committed, $seat, $object, $how): void {
            $this->targetedTriggers($this->theirsToChoose($committed), $seat);
            $this->tell('one:activated', $seat, $object, ['how' => $how]);
            $this->happens('activated', $seat, $object);
            if (in_array('exhaust', $how, true)) {
                $this->happens('exhausted', $seat, $object);
            }
            // `Whenever you activate an ability that isn't a mana ability (an exhaust ability), …`
            foreach ($this->watchers($seat) as $permanent) {
                $this->trigger($permanent, 'you_activate', $seat);
                if (in_array('exhaust', $how, true)) {
                    $this->trigger($permanent, 'you_activate_exhaust', $seat);
                }
            }
        });
        $this->commitWardObservation($observation, $committed);
        $this->commitWardExecution($after['wardExecution'] ?? null, $committed);
        $this->settle();

        return $committed;
    }

    /**
     * Resolves an activated mana ability immediately without using the stack (CR 605.3b).
     *
     * @param array<string, mixed> $item
     */
    private function resolveManaAbility(array $item): void
    {
        $this->handleNothing(true);
        $object = $this->objects[$item['object']];
        $effects = $this->effectsOnStack($item);
        $self = $object->zone === GameObject::BATTLEFIELD && $object->incarnation === $item['incarnation']
            ? [$object->id, $item['incarnation']]
            : null;
        $steps = array_map(static fn (array $effect): array => [$effect, null], $effects);
        $this->runSteps($item, $steps, $self);
    }

    // ----------------------------------------------------------------------
    // Targets
    // ----------------------------------------------------------------------

    /**
     * Whether something is a legal target of a kind for a spell a player
     * controls (rule 115). Hexproof and shroud are checked here.
     *
     * @param string   $kind       A kind from {@see TextParser::TARGETS} or an Aura's enchant restriction.
     * @param string   $target     `p:{seat}`, `o:{id}` (optionally `:{incarnation}`) or `s:{stackId}`.
     * @param int      $controller
     * @param int|null $self       The stack id of the spell itself, which cannot target itself.
     * @param GameObject|null $source The permanent whose ability it is, which `another target …` leaves out.
     *
     * @return bool
     */
    public function isLegalTarget(string $kind, string $target, int $controller, ?int $self = null, ?GameObject $source = null): bool
    {
        // `with power less than or equal to the number of creatures you control`
        $kind = $this->countedOut($kind, $source, $controller);
        // `up to one target …`: `?kind`, and `-` when none is chosen.
        if (str_starts_with($kind, '?')) {
            if ($target === '-') {
                return true;
            }
            $kind = substr($kind, 1);
        }
        // `target spell or permanent`; see StackText.
        if (preg_match('/^either\{(.+) \/\/ (.+)\}$/', $kind, $m)) {
            $kind = str_starts_with($target, 's:') ? "spell{{$m[1]}}" : $m[2];
        }
        // `target opponent who has more life than you do`: the condition is about that player; see AgreeText.
        if (preg_match('/^(player|opponent)\{(.+)\}$/', $kind, $m)) {
            return str_starts_with($target, 'p:') && $this->isLegalTarget($m[1], $target, $controller, $self, $source)
                && ($source === null || $this->conditionMet($m[2], $source, (int) substr($target, 2)));
        }
        // `target permanent or suspended card`; see SuspendText.
        if (preg_match('/^oneof\{(.+) \/\/ (.+)\}$/', $kind, $m)) {
            return $this->isLegalTarget($m[1], $target, $controller, $self, $source) || $this->isLegalTarget($m[2], $target, $controller, $self, $source);
        }
        $parts = explode(':', $target);
        switch ($parts[0]) {
            case 'p':
                $seat = (int) ($parts[1] ?? -1);
                if (! isset($this->players[$seat]) || $this->players[$seat]->lost) {
                    return false;
                }
                // `You have hexproof.`
                if ($this->isGuarded($seat, $controller, $source)) {
                    return false;
                }

                return match ($kind) {
                    'any', 'any_other', 'player', 'player_or_planeswalker', 'player_or_battle', 'permanent_or_player' => true,
                    'opponent', 'opponent_or_battle', 'opponent_or_theirs' => $seat !== $controller,
                    default => false,
                };

            case 'o':
                $object = $this->targetObject($target);
                // Cards in a graveyard or in exile are targeted only as cards (`target creature card from your graveyard`).
                $zone = self::zoneOf(Selector::kind($kind));
                if ($object === null || $object->zone !== $zone) {
                    return false;
                }
                if ($zone === GameObject::EXILE) {
                    return $this->matchesKind($object, $kind, $controller, $source);
                }
                if ($zone === GameObject::GRAVEYARD) {
                    // Tomik, Distinguished Advokist: not those of its controller's opponents.
                    if ($object->printed()->isLand() && array_filter($this->standing('lands buried safely'), fn (array $rule) => $rule[0]->controller !== $controller) !== []) {
                        return false;
                    }
                    // `Cards in graveyards can't be the targets of spells or abilities.`
                    return array_filter($this->rulers(), fn (GameObject $o) => $this->hasKeyword($o, "cards in graveyards can't be targets")) === [] && $this->matchesKind($object, $kind, $controller, $source);
                }
                if ($this->hasKeyword($object, 'shroud') || ($object->controller !== $controller && ($this->hasKeyword($object, 'hexproof') || $source !== null && $this->hexproofFrom($object, $source)) && ! $this->passesHexproof($controller, $object)) || $source !== null && $this->isUntargetable($object, $controller, $source)) {
                    return false;
                }

                return $this->matchesKind($object, $kind, $controller, $source);

            case 's':
                $stackId = (int) ($parts[1] ?? 0);
                if ($stackId === $self) {
                    return false;
                }
                foreach ($this->stack as $item) {
                    if ($item['id'] === $stackId && preg_match('/^(?:spell|onstack)\{/', $kind)) {
                        return $this->fitsOnStack($item, $kind, $controller, $source);
                    }
                    if ($item['id'] === $stackId && ! self::isAbility($item)) {
                        $card = $this->objects[$item['object']]->definition();

                        return match ($kind) {
                            'spell' => true,
                            'creature_spell' => $card->isCreature(),
                            'noncreature_spell' => ! $card->isCreature(),
                            'instant_sorcery_spell' => ! $card->isPermanentCard(),
                            'instant_sorcery_spell_yours' => ! $card->isPermanentCard() && $item['controller'] === $controller,
                            'spell_targets_your_creature', 'spell_targets_you', 'spell_targets_you_or_creature' => array_filter($item['targets'], fn ($target) => ($kind !== 'spell_targets_your_creature' && $target === "p:{$controller}")
                                || ($kind !== 'spell_targets_you' && ($object = $this->targetObject((string) $target)) !== null && $object->zone === GameObject::BATTLEFIELD && $object->controller === $controller && $this->isCreature($object))) !== [],
                            // `target spell with mana value 2 or less`.
                            default => (bool) preg_match('/^spell_mv_le_(\d+)$/', $kind, $m) && $card->cost->manaValue((int) ($item['x'] ?? 0)) <= (int) $m[1],
                        };
                    }
                }

                return false;
        }

        return false;
    }

    /**
     * Everything a player's spell could target for one kind of target.
     *
     * @param int      $seat
     * @param string   $kind
     * @param int|null $self
     * @param int|null $source The object it comes from; what has protection from it is left out.
     *
     * @return string[]
     */
    public function targetOptions(int $seat, string $kind, ?int $self = null, ?int $source = null): array
    {
        $from = $source === null ? null : ($this->objects[$source] ?? null);
        $kind = $this->countedOut($kind, $from, $seat);
        $options = [];
        foreach (array_keys($this->players) as $player) {
            $options[] = "p:{$player}";
        }
        foreach ($this->battlefield as $id) {
            $options[] = "o:{$id}";
        }
        $zones = array_map(fn (string $one) => self::zoneOf(Selector::kind($one)), preg_match('/^\??oneof\{(.+) \/\/ (.+)\}$/', $kind, $m) ? [$m[1], $m[2]] : [ltrim($kind, '?')]);
        foreach (in_array(GameObject::GRAVEYARD, $zones, true) ? $this->players : [] as $player) {
            foreach ($player->graveyard as $id) {
                $options[] = "o:{$id}";
            }
        }
        foreach (in_array(GameObject::EXILE, $zones, true) ? $this->exile : [] as $id) {
            $options[] = "o:{$id}";
        }
        foreach ($this->stack as $item) {
            $options[] = "s:{$item['id']}";
        }
        if (str_starts_with($kind, '?')) {
            $options[] = '-';
        }

        $options = array_values(array_filter($options, fn (string $target) => $this->isLegalTarget($kind, $target, $seat, $self, $from)
            && ($from === null || ! $this->protectedFrom($this->targetObject($target), $from))));

        // Who casts it only says that there is one.
        return str_contains($kind, Selector::THEIRS_TO_CHOOSE) ? array_slice($options, 0, 1) : $options;
    }

    /**
     * Freeze chosen targets once, preserving supplied incarnations and every slot.
     * Event-context references still use pinTarget() at their existing call sites.
     *
     * @param string[] $targets Already validated chosen targets.
     *
     * @return string[]
     */
    private function freezeChosenTargets(array $targets): array
    {
        return array_map(fn (string $target) => str_starts_with($target, 'o:') && count(explode(':', $target)) === 2
            ? $this->pinTarget($target) : $target, $targets);
    }

    /**
     * Pins an object target to the object it is now (rule 400.7).
     *
     * @param string $target
     *
     * @return string
     */
    private function pinTarget(string $target): string
    {
        $parts = explode(':', $target);
        if ($parts[0] !== 'o') {
            return $target;
        }

        return "o:{$parts[1]}:".$this->objects[(int) $parts[1]]->incarnation;
    }

    /**
     * The object a target names, if it is still that object.
     *
     * @param string $target
     *
     * @return GameObject|null
     */
    /**
     * Adds lore counters to a Saga and triggers their chapters (rule 714.2b).
     *
     * @param GameObject $saga
     * @param int        $n
     * @param int|null   $by   Whose doing it is; its controller's when null.
     *
     * @return void
     */
    private function addLore(GameObject $saga, int $n = 1, ?int $by = null): void
    {
        $before = $saga->counter('lore');
        $this->putCounters($saga, 'lore', $n, $by);
        for ($chapter = $before + 1; $chapter <= $saga->counter('lore'); $chapter++) {
            $this->trigger($saga, "chapter_{$chapter}", $saga->controller);
        }
    }

    /**
     * Whether one of a permanent's abilities is waiting to go on the stack or to resolve.
     *
     * @param GameObject $object
     *
     * @return bool
     */
    private function waitsOn(GameObject $object): bool
    {
        foreach ($this->pendingTriggers as $trigger) {
            if ($trigger['source'] === $object->id) {
                return true;
            }
        }
        foreach ($this->stack as $item) {
            if (self::isAbility($item) && $item['object'] === $object->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Spells cast during the turn before this one, by anyone.
     *
     * @return int
     */
    private function spellsLastTurn(): int
    {
        return match ($this->spellsTurn) {
            $this->turn => $this->spellsBefore,
            $this->turn - 1 => $this->spellsCast,
            default => 0,
        };
    }

    /**
     * Day and night (rule 726): as a turn begins, day becomes night if no
     * spells were cast last turn, and night becomes day if two or more
     * were; daybound permanents turn to their nightbound faces and back.
     *
     * @return void
     */
    private function dayNightCheck(): void
    {
        $spells = $this->spellsLastTurn();
        $next = match (true) {
            $this->dayNight === 'day' && $spells === 0 => 'night',
            $this->dayNight === 'night' && $spells >= 2 => 'day',
            default => $this->dayNight,
        };
        if ($next !== null) {
            $this->becomesDay($next);
        }
    }

    /**
     * Makes it day or night: daybound and nightbound permanents turn with it.
     *
     * @param string $next `day` or `night`.
     *
     * @return void
     */
    private function becomesDay(string $next): void
    {
        if ($next === $this->dayNight) {
            return;
        }
        $was = $this->dayNight;
        $this->dayNight = $next;
        $this->log("It becomes {$next}.");
        $steps = [];
        foreach ($this->permanents() as $object) {
            if (! $object->faceDown && $object->printed()->back !== null && in_array('daybound', $object->printed()->keywords, true) && $object->transformed !== ($next === 'night')
                && ! $this->hasKeyword($object, "can't transform")) {
                $object->transformed = $next === 'night';
                array_push($steps, ...$this->nowTurned($object));
            }
        }
        // `Whenever day becomes night or night becomes day`: not when it was neither.
        if ($was !== null) {
            $this->announce('day_night', $this->watchers());
        }
        $this->followSteps($steps);
    }

    /**
     * The player a target names, or the owner of the card it names, even
     * after that card has changed zones.
     *
     * @param string|null $target
     *
     * @return int|null
     */
    private function targetOwner(?string $target): ?int
    {
        $parts = explode(':', (string) $target);

        return match ($parts[0]) {
            'p' => (int) ($parts[1] ?? 0),
            'o' => ($this->objects[(int) ($parts[1] ?? 0)] ?? null)?->owner,
            default => null,
        };
    }

    private function targetObject(string $target): ?GameObject
    {
        $parts = explode(':', $target);
        if ($parts[0] !== 'o' || ! isset($this->objects[(int) ($parts[1] ?? 0)])) {
            return null;
        }
        $object = $this->objects[(int) $parts[1]];
        if (isset($parts[2]) && (int) $parts[2] !== $object->incarnation) {
            return null;
        }

        return $object;
    }

    /**
     * A target's name, for the log and menus.
     *
     * @param string $target
     *
     * @return string
     */
    public function describeTarget(string $target): string
    {
        $parts = explode(':', $target);

        return match ($parts[0]) {
            'p' => $this->players[(int) $parts[1]]->name ?? 'a player',
            'o' => isset($this->objects[(int) $parts[1]]) ? $this->objects[(int) $parts[1]]->name() : 'a permanent',
            's' => $this->describeStackItem((int) $parts[1]),
            '-' => 'no target',
            default => $target,
        };
    }

    private function describeStackItem(int $stackId): string
    {
        foreach ($this->stack as $item) {
            if ($item['id'] === $stackId) {
                return self::isAbility($item) ? $item['label'] : $this->objects[$item['object']]->name();
            }
        }

        return 'a spell';
    }

    // ----------------------------------------------------------------------
    // Combat
    // ----------------------------------------------------------------------

    /**
     * The active player's creatures that could attack (rule 508.1a).
     *
     * @return int[]
     */
    public function attackCandidates(): array
    {
        return array_values(array_map(fn (GameObject $o) => $o->id, array_filter(
            $this->permanents($this->active),
            fn (GameObject $o) => $this->isCreature($o) && ! $o->tapped && (! $o->sick || $this->hasKeyword($o, 'haste')) && (! $this->hasKeyword($o, 'defender') || $this->hasKeyword($o, 'attacks with defender')) && ! $this->hasKeyword($o, "can't attack")
                // Two players: it attacks the one who doesn't control it.
                && ($o->owner === $this->active || ! $this->hasKeyword($o, "can't attack its owner"))
                && $this->attackAllowedByLands($o)
                && ($this->phases['now'] !== 'land combat' || $o->definition()->isLand())
        )));
    }

    /**
     * How many creatures it takes to block it: 2 for menace, N for `can't be
     * blocked except by N or more creatures`.
     *
     * @param GameObject $attacker
     *
     * @return int
     */
    public function minBlockers(GameObject $attacker): int
    {
        $min = $this->hasKeyword($attacker, 'menace') ? 2 : 1;
        foreach ($this->keywords($attacker) as $keyword) {
            if (preg_match("/^can't be blocked except by (\d+) or more creatures$/", $keyword, $m)) {
                $min = max($min, (int) $m[1]);
            }
            if ($keyword === "can't be blocked unless all creatures defending player controls block it") {
                $min = max($min, count(array_filter($this->permanents($this->opponent($attacker->controller)), $this->isCreature(...))));
            }
        }

        return $min;
    }

    /**
     * `This creature can't attack (block) unless you control another creature (a Dragon).`
     *
     * @param GameObject $creature
     * @param string     $what     `attack` or `block`.
     *
     * @return bool
     */
    private function controlsNeeded(GameObject $creature, string $what): bool
    {
        foreach ($this->keywords($creature) as $keyword) {
            if (preg_match("/^can't {$what} unless you control (another )?(\\{.+\\})$/", $keyword, $m)
                && ! $this->conditionMet('controls'.($m[1] === '' ? '' : '_other')." {$m[2]}", $creature, $creature->controller)) {
                return false;
            }
            if (preg_match("/^can't {$what} unless you control (another )?(\\w+)$/", $keyword, $m)
                && array_filter($this->permanents($creature->controller), fn (GameObject $o) => ($m[1] === '' || $o->id !== $creature->id)
                    && (in_array($m[2], ['Artifact', 'Creature', 'Enchantment'], true) ? $o->definition()->is($m[2]) : in_array($m[2], $o->definition()->subtypes, true))) === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * `This creature can't attack unless defending player controls an Island.`
     *
     * @param GameObject $creature
     *
     * @return bool
     */
    private function attackAllowedByLands(GameObject $creature): bool
    {
        if (! $this->controlsNeeded($creature, 'attack')) {
            return false;
        }
        foreach ($this->keywords($creature) as $keyword) {
            if (preg_match("/^can't attack unless defending player controls an? (\w+)$/", $keyword, $m)
                && array_filter($this->permanents($this->defender()), fn (GameObject $o) => in_array($m[1], $o->definition()->subtypes, true)) === []) {
                return false;
            }
        }

        return true;
    }

    /** Whether one of some creatures has greater power than this one. */
    private function hasStronger(int $id, array $ids): bool
    {
        return array_filter($ids, fn (int $other) => $this->power($this->objects[$other]) > $this->power($this->objects[$id])) !== [];
    }

    /**
     * Declares attackers; they attack the defending player, or the planeswalker
     * or battle named for them. Attacking taps a creature unless it has vigilance.
     *
     * @param int   $seat
     * @param int[] $ids  May be empty: no attack.
     * @param array<int, int> $at Attacker id => one of {@see attackTargets()}.
     *
     * @return void
     */
    public function declareAttackers(int $seat, array $ids, array $at = []): void
    {
        $this->expect($seat, 'attack');
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $candidates = $this->attackCandidates();
        foreach ($ids as $id) {
            if (! in_array($id, $candidates, true)) {
                throw new GameException(($this->objects[$id] ?? null)?->name().' cannot attack.');
            }
        }
        if (count($ids) > ($most = $this->mostInCombat('attackers'))) {
            throw new GameException("No more than {$most} ".($most === 1 ? 'creature' : 'creatures').' can attack.');
        }
        $attacks = $this->attacksAt($ids, $at);
        // Tomik, Orzhov Lawmage: `No more than one creature can attack CARDNAME each combat.`
        foreach (array_filter(array_unique(array_filter($attacks, is_string(...))), fn (string $one) => $this->hasKeyword($this->objects[(int) explode(':', $one)[1]], 'attacked by one')) as $one) {
            if (count(array_keys($attacks, $one, true)) > 1) {
                throw new GameException('No more than one creature can attack '.$this->objects[(int) explode(':', $one)[1]]->name().'.');
            }
        }
        // Creatures that attack each combat if able always join (rule 508.1d), unless that costs something.
        foreach ($candidates as $id) {
            if (($whom = $this->hasToAttack($this->objects[$id], $at[$id] ?? true)) === null) {
                continue;
            }
            if (in_array($id, $ids, true) || count($ids) < $most && $this->combatPrice([$id], 'attack') === '') {
                $ids = array_values(array_unique([...$ids, $id]));
                $attacks[$id] = $whom === true ? true : $this->pinTarget("o:{$whom}");
            }
        }
        // `If a creature an opponent controls attacks, all creatures that opponent controls attack if able.`
        if ($ids !== [] && $this->isRuled('attack all', $seat)) {
            $ids = array_values(array_unique([...$ids, ...array_filter($candidates, fn (int $id) => $this->combatPrice([$id], 'attack') === '')]));
            $ids = array_slice($ids, 0, $most);
        }
        if ($ids === [] && $this->oneMustAttack() !== []) {
            throw new GameException('You have to attack with at least one creature.');
        }

        // `CARDNAME can't attack or block alone.`: a lone attacker with it stays back.
        if (count($ids) === 1 && ($this->hasKeyword($this->objects[$ids[0]], "can't attack or block alone") || $this->hasKeyword($this->objects[$ids[0]], "can't attack alone"))) {
            $this->note("{$this->objects[$ids[0]]->name()} can't attack alone.", $seat);
            $ids = [];
        }
        $ids = array_values(array_filter($ids, function (int $id) use ($ids, $seat): bool {
            $stays = match (true) {
                $this->hasKeyword($this->objects[$id], 'can only attack alone') && count($ids) > 1 => 'can only attack alone',
                $this->hasKeyword($this->objects[$id], "can't attack unless a creature with greater power also attacks") && ! $this->hasStronger($id, $ids) => "can't attack without a creature with greater power",
                default => null,
            };
            if ($stays !== null) {
                $this->note("{$this->objects[$id]->name()} {$stays}.", $seat);
            }

            return $stays === null;
        }));
        $this->payCombat($seat, $ids, 'attack');
        $this->declared['attack'] = true;
        if ($ids !== []) {
            $this->players[$seat]->attackedTurn = $this->turn;
            $this->attackedWith = count($ids);
        }
        // All of them attack before any ability asks how many do.
        foreach ($ids as $id) {
            $this->objects[$id]->attackedTurn = $this->turn;
            $this->attackers[$id] = $attacks[$id] ?? true;
            $this->happens('attacked', $seat, $this->objects[$id]);
            $attacked = $this->attackedBy($id) ?: null;
            $this->happens('attacked_'.($attacked === null ? 'player' : self::attackedAs($attacked)), $seat, $this->objects[$id]);
        }
        foreach ($ids as $id) {
            if ($this->hasKeyword($this->objects[$id], 'decayed')) {
                $this->sacrificeAtEndOfCombat[$id] = $this->objects[$id]->incarnation;
            }
            if (! $this->hasKeyword($this->objects[$id], 'vigilance')) {
                $this->objects[$id]->tapped = true;
                $this->sentOut[] = $id;
            }
            $this->trigger($this->objects[$id], 'attacks', $seat);
            $this->attachedTrigger($id, 'attached_attacks');
            $attacked = $this->attackedBy($id) ?: null;
            $this->tell('one:attacked', $seat, $this->objects[$id], ['to' => $attacked ?? $this->opponent($seat), 'how' => count($ids) === 1 ? ['alone'] : []]);
            // `Whenever a creature attacks you, …` (two players: each attacker attacks its controller's opponent).
            $this->insteadOfAPlayer($attacked, function () use ($seat, $id): void {
                foreach ($this->watchers() as $permanent) {
                    if ($permanent->controller !== $seat) {
                        $this->trigger($permanent, 'opponent_creature_attacks', $permanent->controller, null, $id);
                    }
                }
            });
            $this->announce('any_creature_attacks', $this->watchers(), $id);
            // `Whenever a creature you control attacks, it gets …`
            foreach ($this->watchers($seat) as $permanent) {
                $this->trigger($permanent, 'creature_attacks', $seat, null, $id);
                if ($permanent->id !== $id) {
                    $this->trigger($permanent, 'creature_attacks_other', $seat, null, $id);
                }
            }
            // The Ring, second level: `Whenever your Ring-bearer attacks, draw a card, then discard a card.`
            if ($this->ringLevel($this->objects[$id]) >= 2) {
                $this->ringTrigger($this->objects[$id], 'Draw a card, then discard a card.');
            }
        }

        if ($ids !== []) {
            $this->tell('did:attacked', $seat, null, ['ids' => $ids]);
        }
        // `Whenever an opponent attacks one or more planeswalkers you control, …`
        if (array_filter($ids, fn (int $id) => ($at = $this->attackedBy($id)) instanceof GameObject && $at->definition()->isPlaneswalker()) !== []) {
            $this->tell('did:besieged', $seat);
            // `Whenever an opponent attacks a planeswalker you control with one or more creatures, …`: once for each of them.
            foreach (array_unique(array_filter(array_map(fn (int $id) => ($at = $this->attackedBy($id)) instanceof GameObject && $at->definition()->isPlaneswalker() ? $at->id : null, $ids))) as $attacked) {
                $this->tell('one:besieged', $seat, $this->objects[$attacked]);
            }
        }
        // `Whenever you attack, …`
        // `Whenever one or more creatures you control with power 4 or greater attack, …`: once, with the strongest attacker; see trigger()'s minPower.
        $strongest = null;
        foreach ($ids as $id) {
            if ($strongest === null || $this->power($this->objects[$id]) > $this->power($this->objects[$strongest])) {
                $strongest = $id;
            }
        }
        $this->emit(GameEvent::COMBAT_ATTACKERS, [
            'seat' => $seat,
            'attackers' => array_map(
                fn (int $id): array => [
                    'id' => $id,
                    'target' => is_string($this->attackers[$id] ?? true) ? $this->attackers[$id] : 'p:'.$this->defender(),
                ],
                $ids,
            ),
        ]);
        foreach ($ids === [] ? [] : $this->watchers($seat) as $permanent) {
            // `… create that many tokens`
            $this->eventAmount = count($ids);
            $this->trigger($permanent, 'you_attack', $seat);
            $this->trigger($permanent, 'you_attack_strongest', $seat, null, $strongest);
            // `Whenever one or more Rabbits you control attack, …`: once, with the first such attacker.
            foreach (array_unique(array_column($permanent->definition()->triggersOn('you_attack_kind'), 'objectKind')) as $kind) {
                $fit = array_values(array_filter($ids, fn (int $id) => $this->objectFits($this->objects[$id], $kind, null, $permanent)));
                if ($fit !== []) {
                    $this->eventAmount = count($fit);
                    $this->trigger($permanent, 'you_attack_kind', $seat, null, $fit[0]);
                }
            }
        }
        // `Whenever an opponent attacks, …`: once for each attack, by each of its opponents' permanents.
        foreach ($ids === [] ? [] : $this->players as $player) {
            foreach ($player->seat === $seat ? [] : $this->watchers($player->seat) as $permanent) {
                $this->trigger($permanent, 'opponent_attack', $player->seat);
            }
        }
        // Battle cry (rule 702.91): each other attacking creature gets +1/+0.
        foreach ($ids as $id) {
            if ($this->hasKeyword($this->objects[$id], 'battle cry') && count($ids) > 1) {
                foreach ($ids as $other) {
                    if ($other !== $id) {
                        $this->objects[$other]->untilEndOfTurn[] = ['power' => 1, 'toughness' => 0, 'keywords' => []];
                    }
                }
                $this->log("Battle cry: each other attacking creature gets +1/+0 until end of turn.");
            }
        }

        // Enlist (rule 702.154): taps your weakest nonattacking creature that could attack, for its power.
        foreach ($ids as $id) {
            if (! $this->hasKeyword($this->objects[$id], 'enlist')) {
                continue;
            }
            $helper = $this->weakest($seat, fn (GameObject $o) => $this->isCreature($o) && ! $o->tapped && ! isset($this->attackers[$o->id])
                && (! $o->sick || $this->hasKeyword($o, 'haste')) && $this->power($o) > 0);
            if ($helper !== null) {
                $helper->tapped = true;
                $this->objects[$id]->untilEndOfTurn[] = ['power' => $this->power($helper), 'toughness' => 0, 'keywords' => []];
                $this->log("{$this->objects[$id]->name()} enlists {$helper->name()} and gets +{$this->power($helper)}/+0 until end of turn.");
                $this->tell('one:enlists', $seat, $this->objects[$id], ['to' => $helper]);
            }
        }

        // Exalted (rule 702.83): each instance gives a creature attacking alone +1/+1.
        if (count($ids) === 1) {
            // `Whenever CARDNAME attacks alone, …`, `Whenever a creature you control attacks alone, …`
            $this->trigger($this->objects[$ids[0]], 'attacks_alone', $seat);
            $this->attachedTrigger($ids[0], 'attached_attacks_alone');
            foreach ($this->watchers($seat) as $permanent) {
                $this->trigger($permanent, 'creature_attacks_alone', $seat, null, $ids[0]);
            }
            $exalted = count(array_filter($this->permanents($seat), fn (GameObject $o) => $this->hasKeyword($o, 'exalted')));
            if ($exalted > 0) {
                $this->objects[$ids[0]]->untilEndOfTurn[] = ['power' => $exalted, 'toughness' => $exalted, 'keywords' => []];
                $this->log("Exalted: {$this->objects[$ids[0]]->name()} gets +{$exalted}/+{$exalted} until end of turn.");
            }
        }

        $waited = $this->attackersDeclared();
        if ($ids === []) {
            $this->log("{$this->players[$seat]->name} does not attack.", $seat);
            // No attackers: the blockers and damage steps are skipped (rule 508.8), unless something may yet be put there attacking.
            if ($waited) {
                $this->priority = $this->active;
            } else {
                $this->enterStep(Step::EndCombat);
            }
        } else {
            $attacking = implode(', ', array_map(fn ($id) => $this->objects[$id]->name().(($attacked = $this->attackedBy($id) ?: null) === null ? '' : " (at {$attacked->name()})"), $ids));
            $this->log("{$this->players[$seat]->name} attacks with {$attacking}.", $seat, "atk {$attacking}");
            $this->priority = $this->active;
        }
        $this->settle();
    }

    /**
     * The defending player's creatures that could block at least one attacker.
     *
     * @return int[]
     */
    public function blockCandidates(): array
    {
        return $this->asItIs(function (): array {
            $candidates = [];
            foreach ($this->permanents($this->defender()) as $object) {
                foreach (array_keys($this->attackers) as $attacker) {
                    if ($this->canBlock($object, $this->objects[$attacker])) {
                        $candidates[] = $object->id;
                        break;
                    }
                }
            }

            return $candidates;
        });
    }

    /**
     * Whether a creature could block an attacker, on its own terms
     * (menace is checked for the whole block).
     *
     * @param GameObject $blocker
     * @param GameObject $attacker
     *
     * @return bool
     */
    /**
     * Protection from a color (rule 702.16): no damage, blocking or targeting by sources of that color.
     *
     * @param GameObject|null $object
     * @param GameObject|null $source
     *
     * @return bool
     */
    /** Whether something has hexproof from a source (rule 702.11d): `hexproof from {color:B}`. */
    private function hexproofFrom(GameObject $object, GameObject $source): bool
    {
        foreach (preg_grep('/^hexproof from \{/', $this->keywords($object)) as $keyword) {
            if (Selector::fits(Selector::described(substr($keyword, 14)) ?? '', fn (string $term) => Selector::cardTerm($source->definition(), $term))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a source can't have something as a target: `untargetable spell opp {color:B|color:R}`; see CombatText::untargetable().
     *
     * @param GameObject $object
     * @param int        $controller Who controls the spell or ability.
     * @param GameObject $source     The spell, or the source of the ability.
     */
    private function isUntargetable(GameObject $object, int $controller, GameObject $source): bool
    {
        // A card that is no permanent is a spell, unless it is one whose ability works from the graveyard.
        $is = $source->zone === GameObject::BATTLEFIELD || $source->zone === GameObject::COMMAND || $source->zone === GameObject::GRAVEYARD && $source->printed()->isPermanentCard() ? 'ability' : 'spell';
        foreach (preg_grep("/^untargetable {$is} /", $this->keywords($object)) as $keyword) {
            [, , $whose, $what] = explode(' ', $keyword, 4);
            if (($whose === 'any' || $whose === "seat:{$controller}" || $whose === 'opp' && $controller !== $object->controller) && ($what === '{any}' || Selector::fits(Selector::described($what) ?? '', fn (string $term) => Selector::cardTerm($source->definition(), $term)))) {
                return true;
            }
        }

        return false;
    }

    /** Whether a player can't be the target of another's, or of anybody's: `You have hexproof.`, `You have protection from everything.` */
    private function isGuarded(int $seat, int $controller, ?GameObject $source): bool
    {
        foreach ($this->rulers($seat) as $ruler) {
            foreach (preg_grep('/^you (?:have |protected )/', $this->keywords($ruler)) as $keyword) {
                if (match (true) {
                    $keyword === 'you have hexproof' => $seat !== $controller && ! $this->passesHexproof($controller),
                    $keyword === 'you have shroud' => true,
                    preg_match('/^you protected (spell |opp )?(\{.+\})$/', $keyword, $m) === 1 => $source !== null && ($m[1] !== 'spell ' || $this->isSpell($source)) && ($m[1] !== 'opp ' || $seat !== $controller && ! $this->passesHexproof($controller)) && $this->objectFits($source, $m[2], null, $ruler),
                    default => false,
                }) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Remembers that a permanent has dealt damage since it entered: `as long as it hasn't dealt damage yet`. */
    private function hasDealt(GameObject $source, bool $combat, int $amount): void
    {
        // How much, and of which colors it was: `if red sources you controlled dealt 4 or more noncombat damage this turn`.
        $this->happened[] = ["dealt by {$source->id}", $source->controller, $amount, ($combat ? 'c' : '-').implode('', $source->definition()->colors)];
        $now = $this->objects[$source->id] ?? null;
        if ($now?->zone === GameObject::BATTLEFIELD && $now->incarnation === $source->incarnation && $now->dealt !== 'combat') {
            $now->dealt = $combat ? 'combat' : 'other';
        }
    }

    /** Protection, and what else makes an Aura or Equipment fall off (rule 702.16): all but one that says it stays. */
    private function shedBy(GameObject $host, GameObject $attached): bool
    {
        if ($this->mayNotWear($host, $attached)) {
            return true;
        }
        if (! $this->protectedFrom($host, $attached) || $this->hasKeyword($attached, 'stays attached')) {
            return false;
        }
        // `This effect doesn't remove Auras.`
        return ! $attached->definition()->isAura()
            || array_filter($this->attachments($host), fn (GameObject $o) => $this->hasKeyword($o, 'keeps auras attached')) === [];
    }

    private function protectedFrom(?GameObject $object, ?GameObject $source): bool
    {
        if ($object === null || $source === null || $object->zone !== GameObject::BATTLEFIELD) {
            return false;
        }
        $colors = ['white' => 'W', 'blue' => 'U', 'black' => 'B', 'red' => 'R', 'green' => 'G'];
        foreach ($this->keywords($object) as $keyword) {
            if (preg_match('/^protection from (white|blue|black|red|green)$/', $keyword, $m) && in_array($colors[$m[1]], $source->definition()->colors, true)) {
                return true;
            }
            $types = ['artifacts' => 'Artifact', 'creatures' => 'Creature', 'enchantments' => 'Enchantment', 'instants' => 'Instant', 'sorceries' => 'Sorcery', 'planeswalkers' => 'Planeswalker'];
            if ($keyword === 'protection from colorless' && $source->definition()->colors === []) {
                return true;
            }
            if (preg_match('/^protection from (\w+)$/', $keyword, $m) && isset($types[$m[1]]) && $source->definition()->is($types[$m[1]])) {
                return true;
            }
            if (preg_match('/^protection from (spell )?(\{.+\})$/', $keyword, $m) && ($m[1] === '' || $this->isSpell($source)) && $this->objectFits($source, $m[2], null, $object)) {
                return true;
            }
        }

        return false;
    }

    public function canBlock(GameObject $blocker, GameObject $attacker): bool
    {
        if (! $this->isCreature($blocker) || $blocker->tapped && ! $this->hasKeyword($blocker, 'blocks tapped') || $blocker->zone !== GameObject::BATTLEFIELD || $blocker->controller !== $this->defender() || $this->hasKeyword($blocker, "can't block") || $this->hasKeyword($blocker, 'decayed') || ! $this->controlsNeeded($blocker, 'block')
            || ($this->hasKeyword($blocker, 'unleash') && $blocker->counter('+1/+1') > 0)) {
            return false;
        }
        if (! isset($this->attackers[$attacker->id]) || $attacker->zone !== GameObject::BATTLEFIELD) {
            return false;
        }
        // `Target creature can't block CARDNAME this turn.`
        if ($this->hasKeyword($blocker, "can't block o{$attacker->id}")) {
            return false;
        }
        if ($this->hasKeyword($attacker, 'flying') && ((! $this->hasKeyword($blocker, 'flying') && ! $this->hasKeyword($blocker, 'reach') && ! $this->reaches($blocker, $attacker)) || $this->hasKeyword($blocker, "can't block flying"))) {
            return false;
        }
        if ($this->protectedFrom($attacker, $blocker)) {
            return false;
        }
        $artifact = $blocker->definition()->is('Artifact');
        $colors = $blocker->definition()->colors;

        foreach (['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'] as $land) {
            // Landwalk (rule 702.14): unblockable while the defender controls that land type.
            if ($this->hasKeyword($attacker, strtolower($land).'walk') && ! $this->hasKeyword($blocker, 'blocks landwalk')) {
                foreach ($this->permanents($blocker->controller) as $permanent) {
                    if (in_array($land, $permanent->definition()->subtypes, true)) {
                        return false;
                    }
                }
            }
        }

        // `CARDNAME can't be blocked as long as defending player controls an artifact.`
        $kinds = ['artifact' => 'Artifact', 'enchantment' => 'Enchantment', 'white permanent' => 'W', 'blue permanent' => 'U', 'black permanent' => 'B', 'red permanent' => 'R', 'green permanent' => 'G'];
        foreach (array_filter($kinds, fn (string $kind) => $this->hasKeyword($attacker, "unblockable if defender controls {$kind}"), ARRAY_FILTER_USE_KEY) as $is) {
            foreach ($this->permanents($blocker->controller) as $permanent) {
                $card = $permanent->definition();
                if (strlen($is) === 1 ? in_array($is, $card->colors, true) : $card->is($is)) {
                    return false;
                }
            }
        }

        return ! match (true) {
            $this->hasKeyword($attacker, "can't be blocked") => true,
            // Shadow (rule 702.28): blocks and is blocked only by creatures with shadow.
            $this->hasKeyword($attacker, 'shadow') !== $this->hasKeyword($blocker, 'shadow') && ! ($this->hasKeyword($attacker, 'shadow') && $this->hasKeyword($blocker, 'blocks shadow')) => true,
            // Horsemanship (rule 702.31): blocked only by creatures with it.
            $this->hasKeyword($attacker, 'horsemanship') && ! $this->hasKeyword($blocker, 'horsemanship') => true,
            // Fear (702.36): only artifact and black creatures; intimidate (702.13): only artifact creatures and those sharing a color.
            $this->hasKeyword($attacker, 'fear') && ! $artifact && ! in_array('B', $colors, true) => true,
            $this->hasKeyword($attacker, 'intimidate') && ! $artifact && array_intersect($colors, $attacker->definition()->colors) === [] => true,
            // Skulk (702.118): not by creatures with greater power.
            $this->hasKeyword($attacker, 'skulk') && $this->power($blocker) > $this->power($attacker) => true,
            $this->hasKeyword($blocker, 'can block only creatures with flying') && ! $this->hasKeyword($attacker, 'flying') => true,
            $artifact && $this->hasKeyword($attacker, "can't be blocked by artifact creatures") => true,
            array_filter($colors, fn (string $color) => $this->hasKeyword($attacker, "can't be blocked by ".(['W' => 'white', 'U' => 'blue', 'B' => 'black', 'R' => 'red', 'G' => 'green'][$color] ?? 'colorless').' creatures')) !== [] => true,
            $this->evadesByPower($attacker, $this->power($blocker)) => true,
            $this->blocksOnlyByPower($blocker, $this->power($attacker)) => true,
            $this->blockRestricted($attacker, $blocker) => true,
            array_filter($blocker->definition()->subtypes, fn (string $type) => $this->hasKeyword($attacker, "can't be blocked by sub:{$type}")) !== [] => true,
            $this->hasKeyword($attacker, "can't be blocked by lesser power") && $this->power($blocker) < $this->power($attacker) => true,
            // Your Ring-bearer can't be blocked by creatures with greater power.
            $this->ringLevel($attacker) >= 1 && $this->power($blocker) > $this->power($attacker) => true,
            default => false,
        };
    }

    /** `CARDNAME can block Dragons as though it had reach.` */
    private function reaches(GameObject $blocker, GameObject $attacker): bool
    {
        foreach (preg_grep('/^reaches \{/', $this->keywords($blocker)) as $keyword) {
            if ($this->isOfType($attacker, substr($keyword, 8), $blocker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an attacker can't be blocked by creatures with this power
     * (`can't be blocked by creatures with power 2 or greater`).
     *
     * @param GameObject $attacker
     * @param int        $power
     *
     * @return bool
     */
    private function evadesByPower(GameObject $attacker, int $power): bool
    {
        foreach ($this->keywords($attacker) as $keyword) {
            if (preg_match("/^can't be blocked by power (\\d+) or (greater|less)$/", $keyword, $m)
                && ($m[2] === 'greater' ? $power >= (int) $m[1] : $power <= (int) $m[1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an attacker's keyword or creature-type restriction stops this blocker
     * (`can't be blocked except by creatures with flying`, `… except by Walls`,
     * `can't be blocked by creatures with defender`), or the blocker's own.
     *
     * @param GameObject $attacker
     * @param GameObject $blocker
     *
     * @return bool
     */
    private function blockRestricted(GameObject $attacker, GameObject $blocker): bool
    {
        foreach ($this->keywords($blocker) as $keyword) {
            // `can't block creatures with power 2 or greater`, `can block only creatures with flying`
            if (preg_match("/^(can't block|can block only) (\{.+\})$/", $keyword, $m) && $this->isOfType($attacker, $m[2], $blocker) === ($m[1] === "can't block")) {
                return true;
            }
            // `can't block or be blocked by non-Spirit creatures`
            if (preg_match('/^can block only sub:(.+)$/', $keyword, $m) && ! in_array($m[1], $attacker->definition()->subtypes, true) && ! $this->hasKeyword($attacker, 'changeling')) {
                return true;
            }
        }
        foreach ($this->keywords($attacker) as $keyword) {
            if (preg_match("/^(blockable only by|can't be blocked by) (\{.+\})$/", $keyword, $m)) {
                if ($this->isOfType($blocker, $m[2], $attacker) !== ($m[1] === 'blockable only by')) {
                    return true;
                }

                continue;
            }
            if (! preg_match("/^(blockable only by|can't be blocked by) (kw|sub):(.+)$/", $keyword, $m)) {
                continue;
            }
            $has = array_filter(explode('|', $m[3]), fn (string $what) => $m[2] === 'kw' ? $this->hasKeyword($blocker, $what) : in_array($what, $blocker->definition()->subtypes, true) || $this->hasKeyword($blocker, 'changeling')) !== [];
            if ($has !== ($m[1] === 'blockable only by')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a blocker can't block creatures with this power
     * (`can't block creatures with power 2 or less`).
     *
     * @param GameObject $blocker
     * @param int        $power
     *
     * @return bool
     */
    private function blocksOnlyByPower(GameObject $blocker, int $power): bool
    {
        foreach ($this->keywords($blocker) as $keyword) {
            if (preg_match("/^can't block power (\\d+) or (greater|less)$/", $keyword, $m)
                && ($m[2] === 'greater' ? $power >= (int) $m[1] : $power <= (int) $m[1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Declares blockers: each blocker blocks one attacker (rule 509.1), or
     * as many as {@see mostBlocks()} says.
     *
     * @param int                   $seat
     * @param array<int, int|int[]> $blocks Blocker id => attacker id, or attacker ids. May be empty.
     *
     * @return void
     */
    public function declareBlockers(int $seat, array $blocks): void
    {
        $this->expect($seat, 'block');
        $extra = [];
        foreach ($blocks as $blocker => $attackers) {
            if (is_array($attackers)) {
                $attackers = array_values(array_unique(array_map('intval', $attackers)));
                if ($attackers === []) {
                    unset($blocks[$blocker]);

                    continue;
                }
                $blocks[$blocker] = $attackers[0];
                if (count($attackers) > 1) {
                    $extra[(int) $blocker] = array_slice($attackers, 1);
                }
            }
        }
        if (count($blocks) > ($most = $this->mostInCombat('blockers'))) {
            throw new GameException("No more than {$most} ".($most === 1 ? 'creature' : 'creatures').' can block.');
        }
        // An attacker that must be blocked if able, or by a creature of some kind, gets a free creature that can block it (rule 509.1c).
        foreach (array_keys($this->attackers) as $attacker) {
            $by = $this->mustBeBlockedBy($this->objects[$attacker]);
            $fits = fn (int $blocker) => $by === '' || $this->selects($this->objects[$blocker], Selector::group($by), $this->objects[$attacker]->controller, $this->objects[$attacker]);
            if ($by === null || array_filter(array_keys($blocks, $attacker), $fits) !== [] || $this->minBlockers($this->objects[$attacker]) > 1) {
                continue;
            }
            foreach ($this->blockCandidates() as $candidate) {
                if (! isset($blocks[$candidate]) && $fits($candidate) && $this->canBlock($this->objects[$candidate], $this->objects[$attacker])) {
                    $blocks[$candidate] = $attacker;
                    break;
                }
            }
        }
        // Vortex Elemental: a creature told to block it does if able (rule 509.1c).
        foreach ($this->blockCandidates() as $candidate) {
            foreach (array_keys($this->attackers) as $attacker) {
                if ($this->hasKeyword($this->objects[$candidate], "blocks o{$attacker} if able") && $this->canBlock($this->objects[$candidate], $this->objects[$attacker])) {
                    $blocks[$candidate] = $attacker;
                    unset($extra[$candidate]);
                    break;
                }
            }
        }
        // Lure: every creature able to block it does (rule 509.1c), unless it already blocks another such attacker.
        foreach (array_keys($this->attackers) as $attacker) {
            if (! $this->hasKeyword($this->objects[$attacker], 'all creatures able to block it do so')) {
                continue;
            }
            foreach ($this->blockCandidates() as $candidate) {
                $current = isset($blocks[$candidate]) ? $this->objects[(int) $blocks[$candidate]] ?? null : null;
                if (($current === null || ! $this->hasKeyword($current, 'all creatures able to block it do so')) && $this->canBlock($this->objects[$candidate], $this->objects[$attacker])) {
                    $blocks[$candidate] = $attacker;
                    unset($extra[$candidate]);
                }
            }
        }
        // `CARDNAME blocks each combat if able.`: any attacker it can block alone, unless that costs something.
        foreach ($this->blockCandidates() as $candidate) {
            if (isset($blocks[$candidate]) || ! $this->hasKeyword($this->objects[$candidate], 'blocks each combat if able') || $this->combatPrice([$candidate], 'block') !== '') {
                continue;
            }
            foreach (array_keys($this->attackers) as $attacker) {
                $object = $this->objects[$attacker];
                $blockers = count(array_keys(array_map('intval', $blocks), $attacker, true)) + count(array_filter($extra, fn (array $others) => in_array($attacker, $others, true)));
                if ($this->canBlock($this->objects[$candidate], $object) && $blockers + 1 >= $this->minBlockers($object) && ($blockers === 0 || ! $this->hasKeyword($object, "can't be blocked by more than one creature"))) {
                    $blocks[$candidate] = $attacker;
                    break;
                }
            }
        }
        // Of those that have to block, no more than may.
        $blocks = array_slice($blocks, 0, $most, true);
        $extra = array_intersect_key($extra, $blocks);
        // `CARDNAME can't attack or block alone.`: a lone blocker with it stays back.
        if (count($blocks) === 1 && ($alone = $this->objects[(int) array_key_first($blocks)] ?? null) !== null && ($this->hasKeyword($alone, "can't attack or block alone") || $this->hasKeyword($alone, "can't block alone"))) {
            $this->note("{$alone->name()} can't block alone.", $seat);
            [$blocks, $extra] = [[], []];
        }
        foreach (array_keys($blocks) as $blocker) {
            if (isset($this->objects[$blocker]) && $this->hasKeyword($this->objects[$blocker], "can't block unless a creature with greater power also blocks") && ! $this->hasStronger($blocker, array_keys($blocks))) {
                throw new GameException("{$this->objects[$blocker]->name()} can't block without a creature with greater power.");
            }
        }
        $count = [];
        foreach ($blocks as $blocker => $attacker) {
            $blockerObject = $this->objects[(int) $blocker] ?? null;
            $attackerObject = $this->objects[(int) $attacker] ?? null;
            if ($blockerObject === null || $attackerObject === null || ! $this->canBlock($blockerObject, $attackerObject)) {
                throw new GameException(($blockerObject?->name() ?? 'That creature').' cannot block '.($attackerObject?->name() ?? 'that').'.');
            }
            $count[(int) $attacker] = ($count[(int) $attacker] ?? 0) + 1;
        }
        foreach ($extra as $blocker => $others) {
            $blockerObject = $this->objects[$blocker];
            if (count($others) >= ($most = $this->mostBlocks($blockerObject))) {
                throw new GameException("{$blockerObject->name()} can block only ".($most === 1 ? 'one attacker' : "{$most} attackers").'.');
            }
            foreach ($others as $attacker) {
                $attackerObject = $this->objects[$attacker] ?? null;
                if ($attackerObject === null || $attacker === (int) $blocks[$blocker] || ! $this->canBlock($blockerObject, $attackerObject)) {
                    throw new GameException("{$blockerObject->name()} cannot block ".($attackerObject?->name() ?? 'that').'.');
                }
                $count[$attacker] = ($count[$attacker] ?? 0) + 1;
            }
        }
        foreach ($count as $attacker => $n) {
            if ($n < ($min = $this->minBlockers($this->objects[$attacker])) && ($min > 2 || ! $this->hasKeyword($this->objects[$attacker], 'menace'))) {
                throw new GameException($this->objects[$attacker]->name()." can be blocked only by {$min} or more creatures.");
            }
            if ($n < 2 && $this->hasKeyword($this->objects[$attacker], 'menace')) {
                throw new GameException($this->objects[$attacker]->name().' has menace and can be blocked only by two or more creatures.');
            }
            if ($n > 1 && $this->hasKeyword($this->objects[$attacker], "can't be blocked by more than one creature")) {
                throw new GameException($this->objects[$attacker]->name().' cannot be blocked by more than one creature.');
            }
        }

        $this->payCombat($seat, array_map('intval', array_keys($blocks)), 'block');
        $this->declared['block'] = true;
        $lines = $moves = [];
        foreach ($blocks as $blocker => $attacker) {
            $this->blockers[(int) $blocker] = (int) $attacker;
            $this->blocked[(int) $attacker] = true;
            $lines[] = $this->objects[(int) $blocker]->name().' blocks '.$this->objects[(int) $attacker]->name();
            $moves[] = $this->objects[(int) $blocker]->name().':'.$this->objects[(int) $attacker]->name();
        }
        $this->extraBlocks = $extra;
        foreach ($extra as $blocker => $others) {
            foreach ($others as $attacker) {
                $this->blocked[$attacker] = true;
                $lines[] = $this->objects[$blocker]->name().' also blocks '.$this->objects[$attacker]->name();
                $moves[] = $this->objects[$blocker]->name().':'.$this->objects[$attacker]->name();
            }
        }
        $this->log($lines === [] ? "{$this->players[$seat]->name} does not block." : implode('; ', $lines).'.', $seat, $moves === [] ? null : 'blk '.implode(', ', $moves));
        $this->emit(GameEvent::COMBAT_BLOCKERS, [
            'seat' => $seat,
            'blocks' => array_map(
                fn (int $blockerId, int $attackerId): array => [
                    'blockerId' => $blockerId,
                    'attackerIds' => [$attackerId, ...array_map('intval', $this->extraBlocks[$blockerId] ?? [])],
                ],
                array_keys($this->blockers),
                array_values($this->blockers),
            ),
        ]);
        foreach (array_keys($blocks) as $id) {
            $this->happens('blocked', $seat, $this->objects[(int) $id]);
        }
        foreach (array_unique([...array_values($blocks), ...array_merge(...array_values($extra))]) as $id) {
            $this->happens('was_blocked', $this->objects[(int) $id]->controller, $this->objects[(int) $id]);
        }
        // `that blocked or was blocked by a legendary creature this turn`: what the other one was.
        foreach ($blocks as $blocker => $attacker) {
            foreach ([$attacker, ...($extra[$blocker] ?? [])] as $other) {
                $this->faced($this->objects[(int) $blocker], $this->objects[(int) $other]);
                $this->faced($this->objects[(int) $other], $this->objects[(int) $blocker]);
            }
        }
        // Flanking (rule 702.25): a blocker without flanking gets -1/-1 for each instance.
        foreach ($this->blockers as $blocker => $attacker) {
            if ($this->hasKeyword($this->objects[$attacker], 'flanking') && ! $this->hasKeyword($this->objects[$blocker], 'flanking')) {
                // Cavalry Master gives it once more to those that have it.
                $times = 1 + count(array_filter($this->standing('flanks more'), fn (array $rule) => $this->selects($this->objects[$attacker], Selector::group($rule[1]), $rule[0]->controller, $rule[0])));
                $this->objects[$blocker]->untilEndOfTurn[] = ['power' => -$times, 'toughness' => -$times, 'keywords' => []];
                $this->log("Flanking: {$this->objects[$blocker]->name()} gets -{$times}/-{$times} until end of turn.");
            }
        }
        // `Whenever CARDNAME blocks, …`
        foreach (array_unique(array_keys($this->blockers)) as $id) {
            $this->trigger($this->objects[$id], 'blocks', $this->objects[$id]->controller);
            $this->attachedTrigger($id, 'attached_blocks');
            $this->tell('one:blocked', $this->objects[$id]->controller, $this->objects[$id], ['amount' => 1 + count($extra[$id] ?? [])]);
            // `Whenever a creature you control blocks, …`: "it" is that creature.
            foreach ($this->watchers($this->objects[$id]->controller) as $permanent) {
                $this->trigger($permanent, 'creature_blocks', $permanent->controller, null, $id);
            }
        }
        // `Whenever this creature becomes blocked`, afflict.
        foreach (array_keys($this->blocked) as $id) {
            $this->becameBlocked($id);
        }
        $this->tellUnblocked();
        // `Whenever CARDNAME blocks or becomes blocked by a creature, …`: once for each creature, knowing which.
        $pairs = [];
        foreach ($this->blockers as $blocker => $attacker) {
            $pairs[] = [$blocker, $attacker];
        }
        foreach ($extra as $blocker => $others) {
            foreach ($others as $attacker) {
                $pairs[] = [(int) $blocker, (int) $attacker];
            }
        }
        foreach ($pairs as [$blocker, $attacker]) {
            $this->happens("blocker of {$attacker}", $this->objects[$blocker]->controller, $this->objects[$blocker]);
            $this->happens("blocked by {$blocker}", $this->objects[$attacker]->controller, $this->objects[$attacker]);
        }
        foreach ($pairs as [$blocker, $attacker]) {
            foreach (['blocks_creature' => [$blocker, $attacker], 'blocked_by_creature' => [$attacker, $blocker]] as $event => [$one, $other]) {
                $this->trigger($this->objects[$one], $event, $this->objects[$one]->controller, null, $other);
                $this->trigger($this->objects[$one], 'block_pair', $this->objects[$one]->controller, null, $other);
                $this->tell('one:pairs', $this->objects[$one]->controller, $this->objects[$one], ['to' => $this->objects[$other], 'how' => [$event === 'blocks_creature' ? 'blocker' : 'attacker']]);
            }
            if ($this->hasKeyword($this->objects[$attacker], 'flying')) {
                $this->trigger($this->objects[$blocker], 'blocks_flyer', $this->objects[$blocker]->controller, null, $attacker);
            }
        }
        // Bushido (rule 702.45): +N/+N when it blocks or becomes blocked.
        foreach (array_unique([...array_keys($this->blockers), ...array_keys($this->blocked)]) as $id) {
            if (($n = $this->keywordAmount($this->objects[$id], 'bushido')) > 0) {
                $this->objects[$id]->untilEndOfTurn[] = ['power' => $n, 'toughness' => $n, 'keywords' => []];
                $this->log("Bushido: {$this->objects[$id]->name()} gets +{$n}/+{$n} until end of turn.");
            }
        }
        $this->priority = $this->active;
        $this->settle();
    }

    /**
     * The Ring tempts a player (rule 701.54): its level goes up and they
     * choose a creature they control as their Ring-bearer; the strongest one.
     *
     * @param int $seat
     *
     * @return void
     */
    private function temptWithRing(int $seat): void
    {
        $player = $this->players[$seat];
        $player->ring++;
        $creatures = array_values(array_filter($this->permanents($seat), fn (GameObject $o) => $this->isCreature($o)));
        usort($creatures, fn (GameObject $a, GameObject $b) => $this->power($b) <=> $this->power($a));
        $current = $player->ringBearer === null ? null : $this->targetObject($player->ringBearer);
        $bearer = $current !== null && $current->zone === GameObject::BATTLEFIELD && $current->controller === $seat && $creatures !== [] && $this->power($current) >= $this->power($creatures[0]) ? $current : ($creatures[0] ?? null);
        $player->ringBearer = $bearer === null ? null : "o:{$bearer->id}:{$bearer->incarnation}";
        $this->log("The Ring tempts {$player->name}".($bearer === null ? '.' : "; {$bearer->name()} is their Ring-bearer."));
        $this->tell('did:tempted', $seat);
        if ($bearer !== null) {
            $this->tell('did:chose_bearer', $seat);
        }
    }

    /**
     * How many times the Ring has tempted the controller of their Ring-bearer, or 0 for any other creature.
     *
     * @param GameObject $object
     *
     * @return int
     */
    public function ringLevel(GameObject $object): int
    {
        $player = $this->players[$object->controller] ?? null;

        return $player !== null && $object->zone === GameObject::BATTLEFIELD && $player->ringBearer === "o:{$object->id}:{$object->incarnation}" ? min(4, $player->ring) : 0;
    }

    private function ringTrigger(GameObject $bearer, string $text): void
    {
        $effects = CardDefinition::of(['name' => 'The Ring', 'type' => 'Sorcery', 'text' => $text])->spellEffects();
        $this->pendingTriggers[] = [
            'source' => $bearer->id, 'incarnation' => $bearer->incarnation, 'controller' => $bearer->controller,
            'effects' => $effects, 'kinds' => self::targetKindsOf($effects), 'label' => 'The Ring', 'text' => $text,
        ];
    }

    private function anyFirstStrike(): bool
    {
        foreach ([...array_keys($this->attackers), ...array_keys($this->blockers)] as $id) {
            $object = $this->objects[$id];
            if ($object->zone === GameObject::BATTLEFIELD && ($this->hasKeyword($object, 'first strike') || $this->hasKeyword($object, 'double strike'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Assigns and deals combat damage (rule 510). Each attacker assigns
     * lethal damage to its blockers in the order they were declared, the
     * rest to the last one, or with trample to the player.
     *
     * @param bool $first The first-strike damage step.
     *
     * @return void
     */
    private function combatDamage(bool $first): void
    {
        $deals = fn (GameObject $object): bool => $this->strikesNow($object, $first);
        $assignments = [];
        $interactiveQueue = [];
        foreach (array_keys($this->attackers) as $id) {
            $attacker = $this->objects[$id];
            if (! $deals($attacker) || ($power = $this->combatPower($attacker)) <= 0) {
                continue;
            }
            // What it attacked may be gone: then it deals no damage but to its blockers.
            $attacked = $this->attackedBy($id);
            $defender = match ($attacked) {
                null => 'p:'.$this->defender(),
                false => null,
                default => "o:{$attacked->id}",
            };
            $tramplePw = $this->hasKeyword($attacker, 'trample over planeswalkers');
            $assignDefender = static function (int $remaining) use (&$assignments, $attacker, $attacked, $defender, $tramplePw): void {
                if ($remaining <= 0 || $defender === null) {
                    return;
                }
                if ($tramplePw && $attacked instanceof GameObject && $attacked->definition()->isPlaneswalker()) {
                    $toPw = min($remaining, max(0, $attacked->counter('loyalty')));
                    if ($toPw > 0) {
                        $assignments[] = [$attacker, $defender, $toPw];
                    }
                    if ($remaining - $toPw > 0) {
                        $assignments[] = [$attacker, 'p:'.$attacked->controller, $remaining - $toPw];
                    }

                    return;
                }
                $assignments[] = [$attacker, $defender, $remaining];
            };
            if (! isset($this->blocked[$id]) || ($this->strikes[$id] ?? '') === 'attacked') {
                $assignDefender($power);

                continue;
            }

            $blockers = array_values(array_filter(
                [...array_keys($this->blockers, $id, true), ...array_keys(array_filter($this->extraBlocks, fn (array $others) => in_array($id, $others, true)))],
                fn (int $blocker) => $this->objects[$blocker]->zone === GameObject::BATTLEFIELD
            ));
            $trample = $this->hasKeyword($attacker, 'trample') || $tramplePw;
            if ($blockers === []) {
                if ($trample && $defender !== null) {
                    $assignDefender($power);
                }

                continue;
            }
            $deathtouch = $this->hasKeyword($attacker, 'deathtouch');
            if ($this->isStrictCr() && count($blockers) >= 2) {
                $targets = array_map(fn (int $b) => "o:{$b}", $blockers);
                $lethalMap = [];
                foreach ($blockers as $blocker) {
                    $bObj = $this->objects[$blocker];
                    $remainingLethal = max(0, $this->diesOf($bObj) - $bObj->damage);
                    $lethalMap["o:{$blocker}"] = $bObj->deathtouched || $remainingLethal === 0 ? 0 : ($deathtouch ? 1 : $remainingLethal);
                }
                if ($trample && $defender !== null) {
                    $targets[] = $defender;
                }
                $interactiveQueue[] = [
                    'seat'     => $attacker->controller,
                    'source'   => $attacker->id,
                    'total'    => $power,
                    'targets'  => $targets,
                    'trample'  => $trample,
                    'defender' => $trample ? $defender : null,
                    'lethal'   => $lethalMap,
                ];

                continue;
            }
            foreach ($blockers as $index => $blocker) {
                $object = $this->objects[$blocker];
                $lethal = $deathtouch ? 1 : max(0, $this->diesOf($object) - $object->damage);
                $last = $index === count($blockers) - 1;
                $amount = $last && (! $trample || $defender === null) ? $power : min($power, $lethal);
                if ($amount > 0) {
                    $assignments[] = [$attacker, "o:{$blocker}", $amount];
                }
                $power -= $amount;
            }
            $assignDefender($power);
        }
        foreach ($this->blockers as $blocker => $attacker) {
            $object = $this->objects[$blocker];
            if (! $deals($object) || ($power = $this->combatPower($object)) <= 0) {
                continue;
            }
            // Blocking more than one: lethal damage to each in order, the rest to the last (or free division in strict CR 510.1d).
            $blocked = array_values(array_filter([$attacker, ...$this->extraBlocks[$blocker] ?? []], fn (int $id) => $this->objects[$id]->zone === GameObject::BATTLEFIELD));
            $deathtouch = $this->hasKeyword($object, 'deathtouch');
            if ($this->isStrictCr() && count($blocked) >= 2) {
                $targets = array_map(fn (int $a) => "o:{$a}", $blocked);
                $lethalMap = [];
                foreach ($blocked as $aId) {
                    $aObj = $this->objects[$aId];
                    $remainingLethal = max(0, $this->diesOf($aObj) - $aObj->damage);
                    $lethalMap["o:{$aId}"] = $aObj->deathtouched || $remainingLethal === 0 ? 0 : ($deathtouch ? 1 : $remainingLethal);
                }
                $interactiveQueue[] = [
                    'seat'     => $object->controller,
                    'source'   => $object->id,
                    'total'    => $power,
                    'targets'  => $targets,
                    'trample'  => false,
                    'defender' => null,
                    'lethal'   => $lethalMap,
                ];

                continue;
            }
            foreach ($blocked as $index => $id) {
                $target = $this->objects[$id];
                $amount = $index === count($blocked) - 1 ? $power : min($power, $deathtouch ? 1 : max(0, $this->diesOf($target) - $target->damage));
                if ($amount > 0) {
                    $assignments[] = [$object, "o:{$id}", $amount];
                }
                $power -= $amount;
            }
        }

        if ($interactiveQueue !== []) {
            $struckFirstIds = [];
            if ($first) {
                foreach ([...array_keys($this->attackers), ...array_keys($this->blockers)] as $id) {
                    if ($deals($this->objects[$id])) {
                        $struckFirstIds[] = $id;
                    }
                }
            }
            $this->pendingCombatDamage = [
                'first'       => $first,
                'struckFirst' => $struckFirstIds,
                'assignments' => array_map(fn (array $a) => [$a[0]->id, $a[1], $a[2]], $assignments),
                'queue'       => $interactiveQueue,
            ];
            $this->advanceCombatDamageQueue();

            return;
        }

        if ($first) {
            foreach ([...array_keys($this->attackers), ...array_keys($this->blockers)] as $id) {
                if ($deals($this->objects[$id])) {
                    $this->struckFirst[$id] = true;
                }
            }
        }

        // `Prevent all damage target creature would deal this turn.`: it deals none, so nothing triggers on it.
        $this->startDamageBatch(array_map(fn (array $assignment) => [...$assignment, true], $assignments), 'combat');
    }

    /** `Whenever CARDNAME (equipped creature, a creature you control) deals combat damage to a player, …` */
    private function tellCombatDamage(GameObject $source): void
    {
        $this->trigger($source, 'combat_damage', $source->controller);
        $this->attachedTrigger($source->id, 'attached_combat_damage');
        foreach ($this->watchers($source->controller) as $permanent) {
            $this->trigger($permanent, 'creature_combat_damage', $source->controller, null, $source->id);
            if ($permanent->id !== $source->id) {
                $this->trigger($permanent, 'creature_combat_damage_other', $source->controller, null, $source->id);
            }
        }
    }

    /** Completes one combat batch after every ordering decision, using actual final damage. */
    private function finishCombatDamage(array $assignments): void
    {
        // All combat damage is dealt at once (rule 510.2).
        $lines = $hitPlayer = $hitOther = $toPlayers = [];
        $this->combatDealt = [];
        foreach ($assignments as [$source, $target, $amount]) {
            $hurt = $target[0] === 'o' ? $this->objects[(int) substr($target, 2)] : null;
            $lines[] = "{$source->name()} deals {$amount} to ".$this->describeTarget($target);
            // `Whenever CARDNAME deals combat damage to a creature, tap that creature …`: that creature, not targeted.
            foreach ($hurt !== null && $this->isCreature($hurt) ? $source->definition()->triggersOn('combat_damage_creature') : [] as $ability) {
                $this->pendingTriggers[] = [
                    'source' => $source->id, 'incarnation' => $source->incarnation, 'controller' => $source->controller,
                    // `… you gain that much life.`: the damage it dealt to that creature.
                    'effects' => array_map(fn (array $effect) => ($effect['amount'] ?? null) === 'that_much' ? ['amount' => $amount] + $effect : $effect, $ability['effects']),
                    'kinds' => $kinds = self::targetKindsOf($ability['effects']), 'targets' => $kinds === [] ? [] : ["o:{$hurt->id}:{$hurt->incarnation}"],
                    'label' => "{$source->name()}'s ability", 'text' => str_replace('CARDNAME', $source->name(), $ability['text']),
                ];
            }
            // `Whenever CARDNAME deals combat damage to a player or planeswalker, …`, once for each kind of thing it was dealt to.
            if ($hurt !== null && ($hurt->definition()->isPlaneswalker() || $hurt->definition()->isBattle())) {
                $hitOther[self::attackedAs($hurt)." {$source->id}"] = [$source, $hurt];
                $this->combatDealt[$source->id] = ($this->combatDealt[$source->id] ?? 0) + $amount;
            }
            if ($target[0] === 'p') {
                // Toxic (rule 702.164): poison counters too.
                if (($toxic = $this->keywordAmount($source, 'toxic')) > 0) {
                    $this->players[(int) substr($target, 2)]->poison += $this->playerCountersBecome($toxic, 'poison', $source->controller, (int) substr($target, 2));
                }
                $hitPlayer[$source->id] = $source;
                $this->happens('hit_player', $source->controller, $source);
                $this->combatDealt[$source->id] = ($this->combatDealt[$source->id] ?? 0) + $amount;
                // `Whenever a creature deals combat damage to you, …`
                foreach ($this->watchers((int) substr($target, 2)) as $permanent) {
                    $this->trigger($permanent, 'creature_combat_damages_you', $permanent->controller, null, $source->id);
                }
                $toPlayers[(int) substr($target, 2)] = ($toPlayers[(int) substr($target, 2)] ?? 0) + $amount;
                if ($this->isCommander($source) || in_array('Assassin', $source->definition()->subtypes, true)) {
                    $this->freerun[$source->controller] = $this->turn;
                }
                if ($this->isCommander($source)) {
                    $hit = $this->players[(int) substr($target, 2)];
                    $hit->commanderDamage[$source->id] = ($hit->commanderDamage[$source->id] ?? 0) + $amount;
                }
            }
        }
        // `Whenever one or more creatures you control deal combat damage to a player, …`: once.
        foreach (array_unique(array_map(fn (GameObject $source) => $source->controller, $hitPlayer)) as $seat) {
            $this->crowd = array_values(array_unique(array_map(fn (GameObject $source) => $source->id, array_filter($hitPlayer, fn (GameObject $source) => $source->controller === $seat))));
            foreach ($this->watchers($seat) as $permanent) {
                $this->trigger($permanent, 'you_combat_damage_batch', $seat);
            }
            $this->crowd = [];
        }
        $told = array_unique(array_map(fn (GameObject $source) => $source->controller, $hitPlayer));
        foreach ($hitOther as [$source, $hurt]) {
            $this->insteadOfAPlayer($hurt, function () use ($source, $told): void {
                foreach (in_array($source->controller, $told, true) ? [] : $this->watchers($source->controller) as $permanent) {
                    $this->trigger($permanent, 'you_combat_damage_batch', $source->controller);
                }
                $this->tellCombatDamage($source);
            });
            $told[] = $source->controller;
        }
        foreach ($hitPlayer as $source) {
            $this->tellCombatDamage($source);
            // The Ring, fourth level.
            if ($this->ringLevel($source) >= 4) {
                $this->ringTrigger($source, 'Each opponent loses 3 life.');
            }
            // Cipher: a copy of each card encoded on it, cast without paying its mana cost.
            foreach ($source->encoded as $encoded) {
                $card = $this->objects[$encoded];
                if ($card->zone !== GameObject::EXILE) {
                    continue;
                }
                $effects = $card->printed()->spellEffects();
                $this->pendingTriggers[] = [
                    'source' => $source->id, 'incarnation' => $source->incarnation, 'controller' => $source->controller,
                    'effects' => $effects, 'kinds' => self::targetKindsOf($effects),
                    'label' => "{$card->name()} (cipher copy)", 'text' => trim((string) preg_replace('/\s*\([^)]*\)/', '', $card->printed()->text)),
                ];
            }
        }
        if ($lines !== []) {
            $hits = array_map(fn (int $seat, int $amount) => "{$this->players[$seat]->name} -{$amount}", array_keys($toPlayers), $toPlayers);
            $this->log(implode('; ', $lines).'.', null, $hits === [] ? null : implode(', ', $hits));
        }
    }

    // ----------------------------------------------------------------------
    // Damage, zones and state-based actions
    // ----------------------------------------------------------------------

    /** A player loses life for any reason but damage or a cost. */
    private function losesLife(int $seat, int $amount): void
    {
        if ($this->lifeIsFixed($seat)) {
            return;
        }
        $this->losesLifeAfterReplacements($seat, $amount, []);
    }

    /** Applies remaining life-loss replacements (asking the affected player in CR 616.1 strict mode if non-commuting). */
    private function losesLifeAfterReplacements(int $seat, int $amount, array $beyond): void
    {
        if ($amount > 0 && ($rules = $this->nonCommutingLifeReplacements('lose', $seat, $beyond)) !== []) {
            $labels = [];
            foreach ($rules as $rKey => [$rHolder, $rRule]) {
                $labels[$rKey] = $rHolder->name().': '.str_replace('CARDNAME', $rHolder->name(), (string) ($rRule['text'] ?? 'replace life loss'));
            }
            $this->pendingChoice = [
                'type' => 'replacement_order',
                'id' => $this->nextChoiceId++,
                'seat' => $seat,
                'event' => 'lose',
                'options' => array_keys($rules),
                'labels' => $labels,
                'amount' => $amount,
                'beyond' => $beyond,
            ];

            return;
        }
        $amount = $this->lifeInstead('lose', $seat, $amount, $beyond);
        if ($amount < 0) {
            $this->log("{$this->players[$seat]->name} gains ".-$amount.' life instead of losing it.');
            $this->gainLife($seat, -$amount);

            return;
        }
        $this->players[$seat]->life -= $amount;
        if ($amount !== 0) {
            $this->emit(GameEvent::LIFE_CHANGED, ['seat' => $seat, 'delta' => -$amount, 'life' => $this->players[$seat]->life]);
        }
        $this->lostLife($seat, $amount);
        $this->checkZeroLifeReplacement($seat);
    }

    /**
     * Records that a player lost life this turn, then triggers `Whenever an
     * opponent loses life, …` on the other players' permanents and `Whenever
     * you lose life, …` on that player's own.
     *
     * @param int $seat
     *
     * @return void
     */
    private function lostLife(int $seat, int $amount): void
    {
        // Losing no life is not losing life (rule 119.9 has the same for gaining it).
        if ($amount <= 0) {
            return;
        }
        $this->eventAmount = $amount;
        $this->players[$seat]->lostLifeOnTurn = $this->turn;
        $this->happened[] = ['lost_life', $seat, $amount, ''];
        $this->tell('did:lost', $seat, null, ['amount' => $amount]);
        foreach ($this->watchers() as $permanent) {
            if ($permanent->controller !== $seat) {
                $this->trigger($permanent, 'opponent_loses_life', $permanent->controller, null, $seat);
                if ($this->active === $permanent->controller) {
                    // `Whenever an opponent loses life during your turn, …`
                    $this->trigger($permanent, 'opponent_loses_life_your_turn', $permanent->controller, null, $seat);
                }
            } else {
                // `Whenever you lose life (during your turn), …`
                $this->trigger($permanent, 'you_lose_life', $seat);
                if ($this->active === $seat) {
                    $this->trigger($permanent, 'you_lose_life_your_turn', $seat);
                }
            }
        }
    }

    /**
     * Deals damage from a source (rule 120.3): life loss for players,
     * marked damage for creatures, loyalty loss for planeswalkers.
     *
     * @param GameObject $source
     * @param string     $target `p:{seat}` or `o:{id}`.
     * @param int        $amount
     * @param bool       $combat Whether this is combat damage, rather than a spell or ability.
     *
     * @return void
     */
    private function applyDamage(GameObject $source, string $target, int $amount, bool $combat = false, bool $prevention = true, ?array $damageKeywords = null, array $usedBecomes = []): int
    {
        if ($amount <= 0) {
            return 0;
        }
        $damageKeywords ??= $this->keywords($source);
        // Prevention shields (rule 615.7): `Prevent the next N damage that would be dealt to …`.
        // Shields are keyed without a target's incarnation (`o:ID`, not `o:ID:N`).
        $shielded = implode(':', array_slice(explode(':', $target), 0, 2));
        $rules = $this->damageRules();
        if ($rules !== [] && $this->isStrictCr() && $this->pendingChoice === null) {
            $becomes = $this->applicableDamageBecomes($source, $target, $combat, $rules, $usedBecomes);
            if (self::hasNonCommutingDamageBecomes($becomes)) {
                $affectedSeat = $target[0] === 'p' ? (int) substr($target, 2) : ($this->targetObject($target)?->controller ?? $source->controller);
                $labels = [];
                foreach ($becomes as $rKey => $entry) {
                    $holder = $this->objects[$entry['source']];
                    $how = (string) key($entry['rule']['becomes']);
                    $val = $entry['rule']['becomes'][$how];
                    $labels[$rKey] = "{$holder->name()} ({$how} {$val})";
                }
                $this->pendingChoice = [
                    'type' => 'replacement_order',
                    'id' => $this->nextChoiceId++,
                    'seat' => $affectedSeat,
                    'event' => 'damage_becomes',
                    'options' => array_keys($becomes),
                    'labels' => $labels,
                    'sourceId' => $source->id,
                    'target' => $target,
                    'amount' => $amount,
                    'combat' => $combat,
                    'prevention' => $prevention,
                    'damageKeywords' => $damageKeywords,
                    'beyond' => $usedBecomes,
                ];

                return 0;
            }
        }
        if ($rules !== [] && ($amount = $this->damageBecomes($source, $target, $amount, $combat, $rules, $usedBecomes)) <= 0) {
            return 0;
        }
        $canPrevent = $this->canPrevent($source, $target, $combat, $rules);
        $preventable = $prevention && $canPrevent;
        if ($preventable && ($source->preventDealing === $this->turn || ($combat && $this->fogTurn === $this->turn))) {
            $this->log("{$amount} damage from {$source->name()} is prevented.");

            return 0;
        }
        if ($preventable && ($shield = $this->prevent[$shielded] ?? 0) > 0) {
            $prevented = min($shield, $amount);
            $this->prevent[$shielded] = $shield - $prevented;
            $amount -= $prevented;
            $this->log("{$prevented} damage from {$source->name()} is prevented.");
            if (isset($this->preventGain[$shielded])) {
                $this->gainLife($this->preventGain[$shielded], $prevented);
            }
            if ($amount <= 0) {
                return 0;
            }
        }
        if ($rules !== [] && ($amount = $this->afterPrevention($source, $target, $amount, $combat, $rules, $canPrevent)) <= 0) {
            return 0;
        }
        $parts = explode(':', $target);
        if ($parts[0] === 'p') {
            $this->players[(int) $parts[1]]->damagedOnTurn = $this->turn;
            // Infect (rule 702.90b): poison counters instead of life loss.
            if (in_array('infect', $damageKeywords, true) || $this->isRuled('infected', (int) $parts[1])) {
                $this->players[(int) $parts[1]]->poison += $this->playerCountersBecome($amount, 'poison', $source->controller, (int) $parts[1]);
            } else {
                $this->players[(int) $parts[1]]->life -= $lost = $this->lifeLostTo((int) $parts[1], $this->lifeInstead('lose', (int) $parts[1], $amount));
                if ($lost !== 0) {
                    $this->emit(GameEvent::LIFE_CHANGED, ['seat' => (int) $parts[1], 'delta' => -$lost, 'life' => $this->players[(int) $parts[1]]->life]);
                }
                $this->lostLife((int) $parts[1], $lost);
                $this->checkZeroLifeReplacement((int) $parts[1]);
            }
            $this->emit(GameEvent::DAMAGE_DEALT, [
                'sourceId' => $source->id,
                'target' => $target,
                'amount' => $amount,
                'combat' => $combat,
            ]);
            $this->happens('hitter', $source->controller, $source);
            $this->hasDealt($source, $combat, $amount);
            // `target creature that dealt damage to you this turn`
            $this->happens("hitter of {$parts[1]}", $source->controller, $source);
            array_push($this->happened, ["hits by {$source->id}", (int) $parts[1], $amount, ''], ['dealt', (int) $parts[1], $amount, ''], ['hurt_player', (int) $parts[1], $amount, ''], [$combat ? 'combat_hurt' : 'burned', (int) $parts[1], $amount, '']);
            // `Whenever an opponent is dealt noncombat damage, …`, `Whenever you're dealt damage, …`
            $this->eventAmount = $amount;
            $yours = $this->permanents((int) $parts[1]);
            $others = array_filter($this->permanents(), fn (GameObject $o) => $o->controller !== (int) $parts[1]);
            $how = [$combat ? 'combat' : 'noncombat', ...(in_array($source->id, $this->hitters, true) ? ['again'] : [])];
            $this->hitters[] = $source->id;
            $this->tell('did:hurt', (int) $parts[1], null, ['amount' => $amount, 'how' => $this->hurtAgain($how, "p:{$parts[1]}")]);
            $this->tell('one:hit', $source->controller, $source, ['to' => (int) $parts[1], 'amount' => $amount, 'how' => $how]);
            $this->announce('you_dealt_damage', $yours);
            $this->announce('opponent_dealt_damage', $others, (int) $parts[1]);
            if (! $combat) {
                $this->announce('opponent_dealt_noncombat_damage', $others, (int) $parts[1]);
                $this->announce('your_source_noncombat_damages_opponent', array_filter($others, fn (GameObject $o) => $o->controller === $source->controller), (int) $parts[1]);
            }
            // `Whenever CARDNAME deals damage to a player (an opponent), …`: that player is the context.
            if ($this->damageSourceCanTrigger($source)) {
                $this->trigger($source, 'damages_player', $source->controller, null, (int) $parts[1]);
            }
            if ((int) $parts[1] !== $source->controller) {
                if ($this->damageSourceCanTrigger($source)) {
                    $this->trigger($source, 'damages_opponent', $source->controller, null, (int) $parts[1]);
                }
                foreach ($this->watchers($source->controller) as $observer) {
                    $this->trigger($observer, 'your_source_damages_opponent', $source->controller);
                }
                // `Whenever a source an opponent controls deals damage to you, …`
                $this->eventAmount = $amount;
                foreach ($this->watchers((int) $parts[1]) as $permanent) {
                    $this->trigger($permanent, 'opponent_source_damages_you', (int) $parts[1]);
                }
            }
        } else {
            $object = $this->targetObject($target);
            if ($object === null || $object->zone !== GameObject::BATTLEFIELD) {
                return 0;
            }
            if ($preventable && $this->protectedFrom($object, $source)) {
                $this->log("Protection prevents the damage {$source->name()} would deal to {$object->name()}.");

                return 0;
            }
            // A shield counter (rule 122.1c): prevent the damage and remove the counter instead.
            if ($preventable && $object->counter('shield') > 0) {
                $this->takeOff($object, 'shield', 1);
                $this->log("A shield counter on {$object->name()} prevents the damage and is removed.");

                return 0;
            }
            if ($this->isCreature($object) && ! in_array($source->id, $object->damagedBy, true)) {
                $object->damagedBy[] = $source->id;
            }
            $planeswalker = $object->definition()->isPlaneswalker();
            $excess = $this->excessOf($object, $amount, in_array('deathtouch', $damageKeywords, true));
            $how = [$combat ? 'combat' : 'noncombat', ...(in_array($source->id, $this->hitters, true) ? ['again'] : []), ...($excess > 0 ? ['excess'] : []), ...($this->isCreature($object) && $amount === $this->toughness($object) ? ['exact'] : [])];
            $this->happens('hurt', $object->controller, $object);
            if ($combat) {
                $this->happens('mauler', $source->controller, $source);
            } else {
                $this->happens('scorched', $object->controller, $object);
            }
            $this->happens('hitter', $source->controller, $source);
            $this->hasDealt($source, $combat, $amount);
            array_push($this->happened, ['dealt', $object->controller, $amount, ''], ['excess', $object->controller, $excess, ''], ["harm {$object->id}", $object->controller, $amount, '']);
            if ($excess > 0) {
                $this->happens('overkilled', $object->controller, $object);
            }
            if ($planeswalker) {
                $this->takeOff($object, 'loyalty', $amount);
            }
            if ($battle = $object->definition()->isBattle()) {
                $this->takeOff($object, 'defense', min($amount, $object->counter('defense')));
            }
            // A permanent that is both a creature and a planeswalker has both results.
            if (! $planeswalker && ! $battle || $this->isCreature($object)) {
                if (in_array('infect', $damageKeywords, true) || in_array('wither', $damageKeywords, true) || $this->standing('withers') !== []) {
                    // Infect and wither (rules 702.90 and 702.80): -1/-1 counters instead of damage.
                    $this->putCounters($object, '-1/-1', $amount, $source->controller);
                    if (in_array('deathtouch', $damageKeywords, true)) {
                        $object->deathtouched = true;
                    }
                } else {
                    if ($amount > 0 && $this->hasKeyword($object, 'heals on damage')) {
                        $object->damage = 0;
                    }
                    $object->damage += $amount;
                    if (in_array('deathtouch', $damageKeywords, true)) {
                        $object->deathtouched = true;
                    }
                }
            }
            // Observe actual combat damage after all prevention, before state-based deaths.
            $this->emit(GameEvent::DAMAGE_DEALT, [
                'sourceId' => $source->id,
                'target' => $target,
                'amount' => $amount,
                'combat' => $combat,
            ]);
            if ($combat && $this->isCreature($source) && $this->isCreature($object)) {
                foreach ($this->watchers($source->controller) as $permanent) {
                    $this->trigger($permanent, 'your_creature_combat_damages_creature', $source->controller);
                }
            }
            // Boros Reckoner: `Whenever CARDNAME is dealt damage, it deals that much damage to any target.`: the amount is the context.
            $this->trigger($object, 'dealt_damage', $object->controller, null, $amount);
            $this->tell('one:hurt', $object->controller, $object, ['to' => $source, 'amount' => $amount, 'how' => $this->hurtAgain($how, "o:{$object->id}"), 'excess' => $excess]);
            $this->tell('one:hit', $source->controller, $source, ['to' => $object, 'amount' => $amount, 'how' => $how]);
            $this->hitters[] = $source->id;
            foreach ($this->watchers() as $permanent) {
                $this->trigger($permanent, $permanent->controller === $object->controller ? 'yours_dealt_damage' : 'opponents_dealt_damage', $permanent->controller, null, $object->id);
            }
            // `Whenever CARDNAME deals damage to a creature, destroy that creature.`: that creature, not targeted.
            foreach ($this->isCreature($object) && $source->zone === GameObject::BATTLEFIELD ? $source->definition()->triggersOn('damages_creature') : [] as $ability) {
                $this->pendingTriggers[] = [
                    'source' => $source->id, 'incarnation' => $source->incarnation, 'controller' => $source->controller,
                    'effects' => $ability['effects'], 'kinds' => $kinds = self::targetKindsOf($ability['effects']), 'targets' => $kinds === [] ? [] : ["o:{$object->id}:{$object->incarnation}"],
                    'label' => "{$source->name()}'s ability", 'text' => str_replace('CARDNAME', $source->name(), $ability['text']),
                ];
            }
        }
        // `Whenever CARDNAME deals damage, you gain that much life.`: the damage dealt is the context.
        if ($this->damageSourceCanTrigger($source)) {
            $this->trigger($source, 'deals_damage', $source->controller, null, $amount);
        }
        if (in_array('lifelink', $damageKeywords, true)) {
            $this->gainLife($source->controller, $amount);
        }

        return $amount;
    }

    /** How much damage is lethal to a creature: its toughness, or its power when a rule says so. */
    private function diesOf(GameObject $object): int
    {
        return $this->isAmong('lethal by power', $object) ? max(1, $this->power($object)) : $this->toughness($object);
    }

    /** How much more damage than lethal it is, or than its loyalty (rule 120.4a). */
    private function excessOf(GameObject $object, int $amount, bool $deathtouch): int
    {
        $needed = [];
        if ($this->isCreature($object)) {
            $lethal = max(0, $this->diesOf($object) - $object->damage);
            $needed[] = $deathtouch ? min(1, $lethal) : $lethal;
        }
        if ($object->definition()->isPlaneswalker()) {
            $needed[] = $object->counter('loyalty');
        }
        if ($object->definition()->isBattle()) {
            $needed[] = $object->counter('defense');
        }

        return $needed === [] ? 0 : max(0, $amount - max($needed));
    }

    /** `Players can't gain life.` and `Your opponents can't gain life.` */
    private function cantGainLife(int $seat): bool
    {
        if ($this->lifeIsFixed($seat)) {
            return true;
        }
        foreach ($this->rulers() as $permanent) {
            if ($this->hasKeyword($permanent, "players can't gain life") || $permanent->enchantedPlayer === $seat && $this->hasKeyword($permanent, "enchanted player can't gain life") || ($permanent->controller !== $seat && $this->hasKeyword($permanent, "opponents can't gain life")) || ($permanent->controller === $seat && $this->hasKeyword($permanent, "you can't gain life"))) {
                return true;
            }
        }

        return false;
    }

    /**
     * A player gains life, triggering `Whenever you gain life, …`.
     *
     * @param int $seat
     * @param int $amount
     *
     * @return void
     */
    private function gainLife(int $seat, int $amount): void
    {
        if ($amount <= 0) {
            return;
        }
        if ($this->cantGainLife($seat)) {
            return;
        }
        $this->gainLifeAfterReplacements($seat, $amount, []);
    }

    /** Applies remaining life-gain replacements (asking the affected player in CR 616.1 strict mode if non-commuting). */
    private function gainLifeAfterReplacements(int $seat, int $amount, array $beyond): void
    {
        if ($amount > 0 && ($rules = $this->nonCommutingLifeReplacements('gain', $seat, $beyond)) !== []) {
            $labels = [];
            foreach ($rules as $rKey => [$rHolder, $rRule]) {
                $labels[$rKey] = $rHolder->name().': '.str_replace('CARDNAME', $rHolder->name(), (string) ($rRule['text'] ?? 'replace life gain'));
            }
            $this->pendingChoice = [
                'type' => 'replacement_order',
                'id' => $this->nextChoiceId++,
                'seat' => $seat,
                'event' => 'gain',
                'options' => array_keys($rules),
                'labels' => $labels,
                'amount' => $amount,
                'beyond' => $beyond,
            ];

            return;
        }
        // `If you would gain life, you gain that much life plus 1 instead.`
        foreach ($this->permanents($seat) as $permanent) {
            $key = "kw-plus:{$permanent->id}:{$permanent->incarnation}";
            if (! in_array($key, $beyond, true)) {
                $amount += $this->keywordAmount($permanent, 'gain life plus');
            }
        }
        // `… you gain twice that much life instead.`
        foreach ($this->permanents($seat) as $permanent) {
            $key = "kw-times:{$permanent->id}:{$permanent->incarnation}";
            if (! in_array($key, $beyond, true)) {
                $amount = min(self::MOST_DAMAGE, $amount * max(1, $this->keywordAmount($permanent, 'gain life times')));
            }
        }
        $amount = $this->lifeInstead('gain', $seat, $amount, $beyond);
        if ($amount < 0) {
            // `If an opponent would gain life, that player loses that much life instead.`
            $this->log("{$this->players[$seat]->name} loses ".-$amount.' life instead of gaining it.');
            $this->losesLife($seat, -$amount);

            return;
        }
        $player = $this->players[$seat];
        $player->life += $amount;
        $this->emit(GameEvent::LIFE_CHANGED, ['seat' => $seat, 'delta' => $amount, 'life' => $player->life]);
        $first = $player->gainedTurn !== $this->turn;
        [$player->gained, $player->gainedTurn] = [($first ? 0 : $player->gained) + $amount, $this->turn];
        $this->eventAmount = $amount;
        $this->happened[] = ['gained_life', $seat, $amount, ''];
        $this->tell('did:gained', $seat, null, ['amount' => $amount, 'nth' => $first ? 1 : 2]);
        foreach ($this->watchers($seat) as $permanent) {
            $this->trigger($permanent, 'gain_life', $seat);
            if ($first) {
                $this->trigger($permanent, 'first_gain_life', $seat);
            }
        }
        // `Whenever an opponent gains life, …`
        foreach ($this->watchers() as $permanent) {
            if ($permanent->controller !== $seat) {
                $this->trigger($permanent, 'opponent_gains_life', $permanent->controller);
            }
        }
    }

    /**
     * Retain pre-event observers, process a selected group, then notify actual deaths.
     * Replacement/prevention behavior stays in destroy()/moveTo().
     *
     * @param GameObject[] $doomed
     * @param callable(GameObject): void $move
     */
    private function withDeathObservers(array $doomed, callable $move): void
    {
        if ($doomed === []) {
            return;
        }
        $characteristics = [];
        foreach ($doomed as $object) {
            $characteristics[$object->id] = new DepartureCharacteristics($object->definition(), $this->isCreature($object), $this->power($object), $this->toughness($object), $object->battlefieldManaValue());
        }
        $batch = new DeathObserverBatch($this->watchers(), $doomed, $characteristics, $this->recoverObservers());
        $previous = $this->deathObserverBatch;
        $this->deathObserverBatch = $batch;
        try {
            foreach ($doomed as $object) {
                $move($object);
            }
        } finally {
            $this->deathObserverBatch = $previous;
        }
        foreach ($batch->deaths as $death) {
            $this->notifyCreatureDeath($death, $batch->observers);
        }
    }

    /**
     * Dispatch one death against the chosen observer registry. Each event keeps
     * its own power/counter facts even after later deaths overwrite the globals.
     *
     * @param GameObject[] $observers
     */
    private function notifyCreatureDeath(CreatureDeath $death, array $observers): void
    {
        [$power, $counter] = [$this->diedPower, $this->diedWithCounter];
        [$this->diedPower, $this->diedWithCounter] = [$death->power, $death->hadPlusCounter];
        try {
            foreach ($observers as $observer) {
                if ($observer->id === $death->id) {
                    continue; // Its own dies ability was queued separately.
                }
                $actual = $this->objects[$observer->id];
                // Share once-per-turn marks with own dies triggers and surviving sources.
                $observer->used = array_replace($observer->used, $actual->used);
                $this->trigger($observer, $observer->controller === $death->controller ? 'creature_dies_other' : 'creature_dies_any', $observer->controller, $observer->incarnation, $death->id, $death->characteristics, $observer->definition());
                if ($actual->zone === GameObject::BATTLEFIELD && $actual->incarnation === $observer->incarnation) {
                    $actual->used = array_replace($actual->used, $observer->used);
                }
            }
        } finally {
            [$this->diedPower, $this->diedWithCounter] = [$power, $counter];
        }
    }

    private function destroy(?GameObject $object, bool $regenerates = true): void
    {
        if ($object === null || $object->zone !== GameObject::BATTLEFIELD || $this->hasKeyword($object, 'indestructible')) {
            return;
        }
        // A shield counter (rule 122.1c): remove it instead.
        if ($object->counter('shield') > 0) {
            $this->takeOff($object, 'shield', 1);
            $this->log("A shield counter on {$object->name()} is removed instead of it being destroyed.");

            return;
        }
        if (($regenerates && $this->regenerate($object)) || $this->umbraArmor($object)) {
            return;
        }
        if (($this->resolving['controller'] ?? $object->controller) !== $object->controller) {
            // `… was destroyed this turn by a spell or ability an opponent controlled`
            $this->happens('ravaged', $object->controller, $object);
        }
        $this->moveTo($object, GameObject::GRAVEYARD);
    }

    /**
     * Umbra armor (rule 702.89): an Aura with it is destroyed instead, and
     * the creature's damage is removed. And what else a permanent says is
     * done instead of another one being destroyed.
     *
     * @param GameObject $object
     *
     * @return bool Whether something took its place.
     */
    private function umbraArmor(GameObject $object): bool
    {
        foreach ($this->permanents() as $aura) {
            if ($aura->attachedTo === $object->id && ($this->hasKeyword($aura, 'umbra armor') || $this->hasKeyword($aura, 'totem armor'))) {
                $object->damage = 0;
                $object->deathtouched = false;
                $this->log("{$aura->name()} is destroyed instead of {$object->name()}.");
                $this->moveTo($aura, GameObject::GRAVEYARD);

                return true;
            }
            if ($aura->attachedTo === $object->id && $this->hasKeyword($aura, 'dies for its host') && $this->canBeSacrificed($aura)) {
                $object->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => ['indestructible']];
                $this->log("{$aura->name()} is sacrificed instead of {$object->name()} being destroyed.");
                $this->sacrifice($aura);

                return true;
            }
            if ($aura->id !== $object->id && $aura->controller === $object->controller && $object->counter('+1/+1') > 0 && $this->isCreature($object) && $this->hasKeyword($aura, 'counters for its life')) {
                $this->takeOff($object, '+1/+1', $object->counter('+1/+1'));
                $object->damage = 0;
                $object->deathtouched = false;
                $this->log("{$object->name()} loses its +1/+1 counters instead of being destroyed.");

                return true;
            }
        }

        return false;
    }

    /**
     * Uses a regeneration shield instead of a permanent being destroyed
     * (rule 701.15): it is tapped, its damage is removed and it is removed
     * from combat.
     *
     * @param GameObject $object
     *
     * @return bool Whether it had a shield.
     */
    private function regenerate(GameObject $object): bool
    {
        $always = $this->hasKeyword($object, 'always regenerates');
        if (! $always && $object->shields <= 0 || $this->hasKeyword($object, "can't be regenerated")) {
            return false;
        }
        $object->shields -= $always ? 0 : 1;
        $object->tapped = true;
        $object->damage = 0;
        $object->deathtouched = false;
        unset($this->attackers[$object->id], $this->blockers[$object->id], $this->extraBlocks[$object->id]);
        $this->log("{$object->name()} regenerates.");

        return true;
    }

    /**
     * Draws cards; drawing from an empty library loses the game the next
     * time state-based actions are checked (rule 704.5b).
     *
     * @param int $seat
     * @param int $count
     *
     * @return void
     */
    /**
     * Dredge (rule 702.52): instead of drawing, mill N and return the card
     * from the graveyard to hand. Taken whenever the library has at least
     * N cards more than the player's hand size, the biggest dredge first.
     *
     * @param int $seat
     *
     * @return bool Whether the draw was replaced.
     */
    private function dredge(int $seat): bool
    {
        $player = $this->players[$seat];
        $best = null;
        foreach ($player->graveyard as $id) {
            if (($n = (int) substr((string) current(preg_grep('/^dredge \d+$/', $this->objects[$id]->definition()->keywords) ?: ['dredge 0']), 7)) > 0 && count($player->library) >= $n + GamePlayer::HAND_SIZE && ($best === null || $n > $best[1])) {
                $best = [$id, $n];
            }
        }
        if ($best === null) {
            return false;
        }
        [$id, $n] = $best;
        $this->log("{$player->name} dredges {$this->objects[$id]->name()}.");
        $this->mill($seat, $n);
        $this->moveTo($this->objects[$id], GameObject::HAND);

        return true;
    }

    /**
     * Every seat in turn order, starting with the active player (rule 101.4).
     *
     * @return list<int>
     */
    private function turnOrderSeats(): array
    {
        if ($this->players === []) {
            return [];
        }

        return $this->seatOrder()->apnapOrder($this->active);
    }

    /** @param string[] $beyond The rules that made this happen; see {@see Replacing}. */
    private function draw(int $seat, int $count, array $beyond = []): void
    {
        $this->lastDrawn = [];
        $empty = $this->players[$seat]->drewFromEmpty;
        $drawn = $this->drawEach($seat, $count, $beyond);
        if ($this->stage === self::PLAYING && $drawn > 0 && $this->players[$seat]->drewFromEmpty === $empty) {
            $this->note("{$this->players[$seat]->name} draws ".($drawn === 1 ? 'a card' : "{$drawn} cards").'.', $seat);
        }
    }

    /** Draws one card, or dredges; false when there is none left. */
    private function drawOne(int $seat): bool
    {
        $player = $this->players[$seat];
        if ($this->stage === self::PLAYING && $this->dredge($seat)) {
            return true;
        }
        if ($this->stage === self::PLAYING && $this->drawsNoMore($seat)) {
            return false;
        }
        $id = array_pop($player->library);
        if ($id === null) {
            $player->drewFromEmpty = true;

            return false;
        }
        $this->objects[$id]->moveTo(GameObject::HAND);
        $this->lastDrawn[] = $player->hand[] = $id;
        if ($this->stage === self::PLAYING) {
            $this->emitMove($this->objects[$id], GameObject::LIBRARY, GameObject::HAND);
            if ($player->drawnTurn !== $this->turn) {
                [$player->drawn, $player->drawnTurn] = [0, $this->turn];
            }
            $this->happens('drew', $seat, $this->objects[$id]);
            // "Whenever you draw a card, …"
            foreach ($this->watchers($seat) as $permanent) {
                $this->trigger($permanent, 'you_draw', $seat);
            }
            // `Whenever an opponent draws a card, …`; `Whenever a player draws a card, …`
            foreach ($this->watchers() as $permanent) {
                $this->trigger($permanent, 'any_draw', $permanent->controller, null, $seat);
                if ($permanent->controller !== $seat) {
                    $this->trigger($permanent, 'opponent_draw', $permanent->controller, null, $seat);
                }
            }
            $first = $this->step === Step::Draw && $seat === $this->active && array_filter($this->happened, fn (array $fact) => $fact[0] === 'step_drew' && $fact[1] === $seat) === [];
            if ($this->step === Step::Draw && $seat === $this->active) {
                // `… except the first one you draw in each of your draw steps`
                $this->happened[] = ['step_drew', $seat, 1, ''];
            }
            $this->tell('did:drew', $seat, null, ['nth' => $player->drawn + 1, 'how' => $first ? [] : ['further']]);
            // `Reveal the first card you draw on each of your turns.`, `The chosen player reveals each card they draw.`
            $every = $this->isRuled('shows each', $seat);
            if ($every || $player->drawn === 0 && ($this->isRuled('shows first', $seat) || $seat === $this->active && $this->isRuled('shows own', $seat))) {
                $this->log("{$player->name} reveals {$this->objects[$id]->name()}, ".($every ? 'which they drew.' : 'the first card they drew this turn.'), $seat);
                $this->tell('one:shown', $seat, $this->objects[$id]);
            }
            // Miracle (rule 702.94): revealed as the first card drawn this turn.
            if ($player->drawn === 0 && isset($this->objects[$id]->printed()->altCosts['miracle'])) {
                $this->objects[$id]->miracle = $this->turn.':'.$this->step->name;
                $this->log("{$player->name} reveals {$this->objects[$id]->name()} (miracle {$this->objects[$id]->printed()->altCosts['miracle']}).");
            }
            if ($first) {
                foreach ($this->watchers($seat) as $permanent) {
                    $this->trigger($permanent, 'first_draw_step', $seat);
                }
            }
            // "Whenever you draw your second card each turn, …"
            if (++$player->drawn === 2) {
                foreach ($this->watchers($seat) as $permanent) {
                    $this->trigger($permanent, 'second_draw', $seat);
                }
            }
        }

        return true;
    }

    /**
     * @param GameObject $object
     * @param int        $controller
     * @param bool       $triggers   Whether its "enters" abilities trigger.
     * @param bool       $faceDown
     * @param bool       $kicked
     * @param array{alt?: string, endExileContext?: array{source: int, incarnation: int, controller: int}, cast?: string, unearthed?: bool, haste?: bool, counters?: array<string, int>, attacking?: bool, attachedTo?: int, tapped?: bool, copy?: array} $entryState State applied after entering, including after a saved decision.
     *
     * @return void
     */
    private function putOntoBattlefield(GameObject $object, int $controller, bool $triggers = true, bool $faceDown = false, bool $kicked = false, int $x = 0, bool $transformed = false, bool $tapped = false, ?bool $payLife = null, array $entryState = []): void
    {
        // `Creature cards in graveyards and libraries can't enter the battlefield.`: it stays where it is.
        if ($this->stage === self::PLAYING && in_array($object->zone, [GameObject::GRAVEYARD, GameObject::LIBRARY], true) && ($holder = $this->forbiddenBy('enter', $controller, $object)) !== null) {
            $this->log("{$holder} keeps {$object->printed()->name} from entering the battlefield.");

            return;
        }
        // Captive Audience: `CARDNAME enters under the control of an opponent of your choice.`
        $given = $this->stage === self::PLAYING && ! $faceDown && ! isset($entryState['replaced']) && in_array('enters theirs', $object->printed()->keywords, true);
        $controller = $given ? $this->opponent($controller) : $controller;
        // `If a nontoken creature would enter and it wasn't cast, exile it instead.`
        if ($this->stage === self::PLAYING && ! isset($entryState['replaced']) && $this->isStrictCr()) {
            $matching = $this->matchingEntersInstead($object, $controller, isset($entryState['cast']));
            $outcomes = array_unique(array_map(fn (array $pair): string => $pair[1]['how'].':'.$pair[0]->controller, $matching));
            if (count($matching) > 1 && count($outcomes) > 1) {
                $labels = [];
                foreach ($matching as $rKey => [$rHolder, $rRule]) {
                    $labels[$rKey] = $rHolder->name().': '.str_replace('CARDNAME', $rHolder->name(), (string) ($rRule['text'] ?? $rRule['how']));
                }
                $this->pendingChoice = [
                    'type' => 'replacement_order',
                    'id' => $this->nextChoiceId++,
                    'seat' => $controller,
                    'event' => 'enter',
                    'options' => array_keys($matching),
                    'labels' => $labels,
                    'object' => $object->id,
                    'controller' => $controller,
                    'triggers' => $triggers,
                    'faceDown' => $faceDown,
                    'kicked' => $kicked,
                    'x' => $x,
                    'transformed' => $transformed,
                    'tapped' => $tapped,
                    'payLife' => $payLife,
                    'entryState' => $entryState,
                ];

                return;
            }
        }
        $instead = $this->stage === self::PLAYING && ! isset($entryState['replaced']) ? $this->entersInstead($object, $controller, isset($entryState['cast'])) : null;
        if ($instead !== null) {
            if ($instead[0] === 'exiled') {
                $object->zone === GameObject::EXILE ? null : $this->moveTo($object, GameObject::EXILE);

                return;
            }
            $controller = $instead[0] === 'yours' ? $instead[1] : $controller;
            $tapped = $tapped || $instead[0] === 'attacking';
            $entryState = ['replaced' => true] + ($instead[0] === 'attacking' ? ['tapped' => true, 'attacking' => in_array($this->step, [Step::DeclareAttackers, Step::DeclareBlockers], true)] : []) + $entryState;
        }
        $entryState += $given ? ['replaced' => true] : [];
        // A land's optional payment is chosen before it changes zones. Other
        // entries in this batch wait too; no entry triggers fire prematurely.
        $card = $object->printed();
        $faceDown = $faceDown || isset($entryState['down']);
        if ($payLife === null && $this->stage === self::PLAYING &&
            (in_array($this->pendingChoice['type'] ?? null, ['entry_life', 'pick'], true) || $this->pendingEntries !== [] || (! $faceDown && ($this->asItEnters($card, $controller, $entryState) !== [] || (isset($entryState['puton']) || in_array('enters attached', $card->keywords, true)) && $card->isEquipment() || $card->entersAs !== null || ! isset($entryState['copy']) && $this->mustEnterAs($card, $controller) !== null || self::asksWord($card, $entryState) || $triggers && ! $transformed && self::entersUnattached($object, $card, $entryState) || $card->isLand() && isset($card->entersTappedUnless['life']))))) {
            $this->pendingEntries[] = [
                'object' => $object->id, 'incarnation' => $object->incarnation, 'zone' => $object->zone,
                'controller' => $controller, 'triggers' => $triggers, 'faceDown' => $faceDown,
                'kicked' => $kicked, 'x' => $x, 'transformed' => $transformed, 'tapped' => $tapped, 'entryState' => $entryState,
            ];
            // Those that wait already come first.
            if ($this->pendingChoice === null && count($this->pendingEntries) === 1) {
                $this->advanceEntries();
            }

            return;
        }
        $copy = $entryState['copy'] ?? [];
        if ($copy !== []) {
            $card = CardDefinition::of($copy);
        }
        $veil = $entryState['down'] ?? null;
        if ($faceDown) {
            // Nothing of what the card says happens as it enters.
            $card = CardDefinition::of($card->faceDownCard($veil));
        }
        // `… a +1/+1 counter on it for each creature you control`: counted before it enters, so it never counts itself.
        $side = ! $faceDown && $copy === [] && ($transformed || $object->face === 'back' && ($object->card['layout'] ?? null) === 'transform') ? $card->back ?? $card : $card;
        $counted = array_map(fn (int|string $n): int => match (true) {
            $n === 'X' => $x,
            is_string($n) && str_starts_with($n, 'per:') => $faceDown ? 0 : max(0, $this->quantity(substr($n, 4), $object, $controller)),
            default => (int) $n,
        }, ['' => $side->entersWithCounters] + $side->entersWithOther);
        // The mana spent to cast it, for what its abilities ask as it enters.
        [$spent, $kicks] = $object->zone === GameObject::STACK ? [$object->spent, $object->kicks] : ['', 0];
        [$from, $face] = [$object->zone, $object->face];
        $this->removeFromZone($object);
        $before = $object->incarnation;
        $object->moveTo(GameObject::BATTLEFIELD);
        $this->recordTimestamp($object->id);
        $this->entersAsFace($object, $face);
        if ($from === GameObject::STACK) {
            $this->keepLinked($object, $before);
        }
        if ($copy !== []) {
            $object->becomeCopy($copy, $entryState['copyEnds'] ?? false);
        }
        [$object->spent, $object->kicks, $object->castX] = [$spent, $kicks, $x];
        $object->chosen = $entryState['chosen'] ?? null;
        $object->picked = $entryState['picked'] ?? null;
        // Celebration: nonland permanents that entered under each player's control this turn.
        if ($faceDown || ! $card->isLand()) {
            $entrant = $this->players[$controller];
            [$entrant->nonlandEntered, $entrant->nonlandEnteredTurn] = [$entrant->nonlandEnteredTurn === $this->turn ? $entrant->nonlandEntered + 1 : 1, $this->turn];
        }
        if ($faceDown) {
            $object->hide($veil);
        }
        $object->kicked = $kicked;
        // A Siege that was cast transformed enters so, and can't turn back into a battle but as any other card does.
        [$transformed, $object->face] = $object->face === 'back' && ($object->card['layout'] ?? null) === 'transform' ? [true, null] : [$transformed, $object->face];
        $object->transformed = $transformed && $object->printed()->back !== null;
        if (isset($entryState['melded'])) {
            // Its other half is no longer a card of its own (rule 701.42a).
            $half = $this->objects[$entryState['melded']];
            $this->removeFromZone($half);
            $half->moveTo(GameObject::GONE);
            $object->meldWith($half);
        }
        // Daybound (rule 702.145): it becomes day if it is neither, and it enters transformed at night.
        if (! $faceDown && $object->printed()->back !== null && in_array('daybound', $object->printed()->keywords, true)) {
            $this->dayNight ??= 'day';
            $object->transformed = $this->dayNight === 'night';
        }
        $card = $object->definition();
        $object->controller = $controller;
        $object->sick = true;
        $this->emitMove($object, $from, GameObject::BATTLEFIELD);
        $this->happens('entered', $controller, $object);
        foreach ([GameObject::GRAVEYARD, GameObject::EXILE, GameObject::LIBRARY] as $zone) {
            // Of whose graveyard, for a card that was cast from one: its owner's.
            if ($from === $zone || $from === GameObject::STACK && in_array($zone, explode(' ', $entryState['castAs'] ?? ''), true)) {
                $this->happens("entered_{$zone}", $object->owner, $object);
            }
        }
        $this->touch($object);
        $object->prepared = ! $faceDown && in_array('enters prepared', $card->keywords, true) && $card->prepare !== null;
        $untapped = $card->entersTappedUnless === null || $this->entersUntapped($object, $controller, $payLife ?? false);
        $object->tapped = ($tapped || ($entryState['tapped'] ?? false) || in_array('tapped', explode(' ', $entryState['castAs'] ?? ''), true) || $card->entersTapped || ! $untapped || $this->isAmong('enter tapped', $object, true))
            && ! $this->isAmong('enter untapped', $object, true);
        // Entering tapped is not becoming tapped, nor is coming back untapped becoming untapped; see checkStateBasedActions().
        $this->seenTapped = array_values(array_diff($this->seenTapped, [$object->id]));
        if ($object->tapped) {
            $this->seenTapped[] = $object->id;
        }
        if ($card->isPlaneswalker() && $card->loyalty !== null) {
            $object->addCounters('loyalty', $card->loyalty);
        }
        if ($card->isBattle() && $card->defense !== null) {
            $object->addCounters('defense', $card->defense);
        }
        $counters = $counted[''] + ($kicked ? $card->kickerCounters : 0);
        if ($counters > 0) {
            $object->addCounters('+1/+1', $counters);
        }
        if ($card->entersWithMinusCounters > 0) {
            $object->addCounters('-1/-1', $card->entersWithMinusCounters);
        }
        // `Each other creature you control enters with an additional +1/+1 counter on it.`, `Creatures you control enter …`: itself too.
        $there = array_filter(array_map(fn (int $id) => $this->objects[$id], array_merge(...array_column($this->players, 'graveyard'))), fn (GameObject $card) => str_contains(implode("\n", $card->printed()->keywords), 'there entering {'));
        foreach ([...array_filter($this->rulers(), fn (GameObject $o) => $o->id !== $object->id), $object, ...$there] as $permanent) {
            foreach ($permanent->zone === GameObject::GRAVEYARD ? array_map(fn (string $word) => str_starts_with($word, 'there ') ? substr($word, 6) : '', $permanent->printed()->keywords) : $this->keywords($permanent) as $word) {
                // `… as a Mutant in addition to its other types`: from then on, whatever becomes of the one that says so.
                if (preg_match('/^entering \{(.+?)\} is (\w+)$/', $word, $m) && $this->selects($object, Selector::group($m[1]), $permanent->controller, $permanent)) {
                    $object->untilEndOfTurn[] = [
                        'power' => 0, 'toughness' => 0, 'keywords' => [TextParser::BECOMES.json_encode(['adds' => true, 'subtypes' => [$m[2]]], JSON_THROW_ON_ERROR)],
                        'lasts' => ['until' => 'always', 'seat' => $permanent->controller, 'by' => $permanent->id, 'incarnation' => $permanent->incarnation],
                    ];
                }
                if (preg_match('/^entering \{(.+?)\} gets (\d+) (\S+(?: \S+)?)(?: for each (.+?))?(?: if (.+))?$/', $word, $m) && $this->selects($object, Selector::group($m[1]), $permanent->controller, $permanent)
                    && (! isset($m[5]) || $this->conditionMet($m[5], $permanent, $permanent->controller))) {
                    $object->addCounters($m[3], (int) $m[2] * (($m[4] ?? '') === '' ? 1 : max(0, str_starts_with($m[4], 'new ') ? GameObject::manaSpent($object->spent, substr($m[4], 4)) : $this->quantity($m[4], $permanent, $permanent->controller))));
                }
            }
        }
        $this->soulbond($object);
        // Bloodthirst (rule 702.54): if an opponent was dealt damage this turn.
        foreach ($card->entersWithOther as $kind => $n) {
            $object->addCounters($kind, $counted[$kind]);
        }
        $object->devoured = $entryState['devoured'] ?? [];
        if (($n = $this->keywordAmount($object, 'vanishing')) > 0) {
            $object->addCounters('time', $n);
        }
        if (($n = $this->keywordAmount($object, 'bloodthirst')) > 0) {
            foreach ($this->players as $seat => $player) {
                if ($seat !== $controller && $player->damagedOnTurn === $this->turn) {
                    $object->addCounters('+1/+1', $n);
                    break;
                }
            }
        }
        $object->alt = $entryState['alt'] ?? null;
        $object->endExileContext = $entryState['endExileContext'] ?? null;
        $object->cast = $entryState['cast'] ?? '';
        $object->castAs = $entryState['castAs'] ?? '';
        // `… enters with a +1/+1 counter on it if …`, however it enters.
        foreach ($faceDown ? [] : $card->keywords as $keyword) {
            if (preg_match('/^raid counters (\d+)$/', $keyword, $m) && $this->players[$controller]->attackedTurn === $this->turn) {
                $object->addCounters('+1/+1', (int) $m[1]);
            }
            if (preg_match('/^enters counters (minus )?(\d+)( .+?)? if (.+)$/', $keyword, $m) && $this->conditionMet($m[4], $object, $controller)) {
                $object->addCounters(trim($m[3]) ?: ($m[1] === '' ? '+1/+1' : '-1/-1'), (int) $m[2]);
            }
        }
        $object->unearthed = $entryState['unearthed'] ?? false;
        if ($object->unearthed || ($entryState['haste'] ?? false)) {
            $object->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => ['haste']];
        }
        if (($entryState['gainsNow'] ?? []) !== []) {
            $object->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => $entryState['gainsNow']];
        }
        foreach ($entryState['gains'] ?? [] as $keyword) {
            $object->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => [$keyword], 'lasts' => ['until' => 'always', 'seat' => $controller, 'by' => $object->id, 'incarnation' => $object->incarnation]];
        }
        foreach ($entryState['counters'] ?? [] as $kind => $count) {
            $object->addCounters($kind, $count);
        }
        $object->enchantedPlayer = $entryState['enchantedPlayer'] ?? null;
        if (isset($entryState['attachedTo'])) {
            $object->attachedTo = $entryState['attachedTo'];
            $this->nowAttached($object);
        }
        if ($entryState['attacking'] ?? false) {
            $this->attackers[$object->id] = true;
        }
        // Put there blocking (rule 509.4): no blocker was declared, but what it blocks is blocked from now on.
        if (isset($entryState['blocking'], $this->attackers[$entryState['blocking']])) {
            $this->blockers[$object->id] = $entryState['blocking'];
            $this->blocked[$entryState['blocking']] = true;
        }
        // What else is put on it with them, all at once (rule 614.1c).
        foreach ($object->counters as $kind => $count) {
            $object->counters[$kind] = $this->countersBecome($object, (string) $kind, $count, $controller, false);
        }
        $object->counters = array_filter($object->counters);
        $this->battlefield[] = $object->id;
        $this->giveAbilities();
        if ($triggers) {
            foreach ($object->counters as $kind => $count) {
                $this->countersWerePut($object, (string) $kind, $count, $controller);
            }
            $this->entering = $object->id;
            $this->trigger($object, 'enters', $controller);
            foreach ($object->doors as $door) {
                $this->doorOpened($object, $door);
            }
            $this->tell('one:entered', $controller, $object, ['how' => ["from:{$from}", $object->tapped ? 'tapped' : 'untapped', ...($object->transformed ? ['transformed'] : []),
                ...($from === GameObject::GRAVEYARD || $from === GameObject::STACK && str_starts_with($object->castAs, GameObject::GRAVEYARD) ? ['came:'.GameObject::GRAVEYARD] : []),
                ...($from === GameObject::EXILE || $from === GameObject::STACK && in_array(GameObject::EXILE, explode(' ', $object->castAs), true) ? ['came:'.GameObject::EXILE] : []),
                ...($object->cast !== '' ? ['cast', "cast by {$controller}", ...($object->cast === 'hand' ? ["cast by {$controller} from hand"] : [])] : [])]]);
            if ($x >= 5) {
                $this->trigger($object, 'ravenous', $controller);
            }
            // `Whenever an artifact you control enters, …`, `… an opponent controls enters, …`, `Whenever a land enters, …`: itself included.
            foreach ($this->watchers() as $permanent) {
                $this->trigger($permanent, 'permanent_enters_any', $permanent->controller, null, $object->id);
                $this->trigger($permanent, $permanent->controller === $controller ? 'permanent_enters_yours' : 'permanent_enters_opponent', $permanent->controller, null, $object->id);
            }
            // A Saga gets its first lore counter as it enters (rule 714.3a).
            if ($this->keywordAmount($object, 'saga') > 0) {
                $this->addLore($object);
            }
            // Tribal enters triggers: `Whenever another Elf you control enters, …`.
            foreach ($this->watchers($controller) as $permanent) {
                $this->trigger($permanent, 'subtype_enters', $controller, null, $object->id);
            }
            // Evolve (rule 702.100): a bigger creature entering under your control. Graft: any other creature of yours.
            if ($this->isCreature($object)) {
                foreach ($this->watchers($controller) as $permanent) {
                    if ($permanent->id !== $object->id) {
                        $this->trigger($permanent, 'creature_enters_other', $controller, null, $object->id);
                        // `Whenever one or more other creatures you control enter, …`: tokens created together trigger it once; see Game::applyEffect().
                        if (! $this->creatingTokens) {
                            $this->trigger($permanent, 'creatures_enter_other', $controller);
                        }
                        if (in_array('Ally', $object->definition()->subtypes, true)) {
                            $this->trigger($permanent, 'ally_enters_other', $controller);
                        }
                    }
                }
                // `Whenever another creature enters, …`: any player's; `… an opponent controls enters, …`: only another player's.
                foreach ($this->watchers() as $permanent) {
                    if ($permanent->id !== $object->id) {
                        $this->trigger($permanent, 'any_creature_enters', $permanent->controller, null, $object->id);
                        if ($permanent->controller !== $controller) {
                            $this->trigger($permanent, 'opponent_creature_enters', $permanent->controller, null, $object->id);
                        }
                    }
                }
                foreach ($this->watchers($controller) as $permanent) {
                    if ($permanent->id !== $object->id && $this->hasKeyword($permanent, 'graft') && $permanent->counter('+1/+1') > 0) {
                        $this->trigger($permanent, 'graft', $controller, null, $object->id);
                    }
                }
                foreach ($this->watchers($controller) as $permanent) {
                    if ($permanent->id !== $object->id && $this->hasKeyword($permanent, 'evolve') && $this->isCreature($permanent)
                        && ($this->power($object) > $this->power($permanent) || $this->toughness($object) > $this->toughness($permanent))) {
                        $this->trigger($permanent, 'evolve', $controller);
                    }
                }
            }
            if ($card->isLand()) {
                foreach ($this->watchers($controller) as $permanent) {
                    $this->trigger($permanent, 'landfall', $controller);
                }
                // `Whenever a land enters under an opponent's control, …`
                foreach ($this->watchers() as $permanent) {
                    if ($permanent->controller !== $controller) {
                        $this->trigger($permanent, 'opponent_landfall', $permanent->controller, null, $controller);
                    }
                }
            }
        }
        if (isset($entryState['spell'])) {
            $this->spellEntered($object, $entryState['spell']);
        }
    }

    /**
     * What else is so of a permanent because of how it was cast, once it is there.
     *
     * @param GameObject $object
     * @param array      $item   The spell it was.
     *
     * @return void
     */
    private function spellEntered(GameObject $object, array $item): void
    {
        $card = $object->printed();
        $object->alt = ($item['alt'] ?? '') === '' ? null : $item['alt'];
        // Impending (rule 702.176): with N time counters, not a creature until the last is removed.
        if ($object->alt === 'impending') {
            foreach ($card->keywords as $keyword) {
                if (preg_match('/^impending (\d+)$/', $keyword, $m)) {
                    $this->putCounters($object, 'time', (int) $m[1]);
                }
            }
        }
        // Sneak: a creature enters tapped and attacking.
        if ($object->alt === 'sneak' && $this->isCreature($object) && in_array($this->step, [Step::DeclareBlockers, Step::FirstStrikeDamage, Step::CombatDamage], true)) {
            $object->tapped = true;
            $this->attackers[$object->id] = true;
            $this->log("{$object->name()} enters tapped and attacking.");
        }
        foreach ($this->isCreature($object) ? array_intersect($item['riders'] ?? [], ['haste', 'haste until end of turn']) : [] as $rider) {
            $object->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => ['haste']] + ($rider === 'haste' ? ['lasts' => ['until' => 'always', 'seat' => $item['controller'], 'by' => $object->id, 'incarnation' => $object->incarnation]] : []);
        }
        $object->spent = (string) ($item['spent'] ?? '');
        // Compleated: two fewer loyalty counters for each Phyrexian symbol paid with 2 life.
        if (($item['compleated'] ?? 0) > 0) {
            $object->addCounters('loyalty', -min($object->counter('loyalty'), (int) $item['compleated']));
        }
        // Evoke (rule 702.74): sacrificed as it enters; its own enters abilities resolve first.
        if ($object->alt === 'evoke') {
            array_unshift($this->pendingTriggers, [
                'source' => $object->id, 'incarnation' => $object->incarnation, 'controller' => $item['controller'],
                'effects' => [['type' => 'sacrifice', 'self' => true]], 'kinds' => [], 'label' => "{$object->name()}'s evoke", 'text' => 'Evoke: sacrifice it.',
            ]);
        }
        if ($card->aura !== null && str_starts_with($item['targets'][0] ?? '', 'p:')) {
            $object->enchantedPlayer = (int) substr($item['targets'][0], 2);
        } elseif ($card->aura !== null || ($item['bestowed'] ?? false)) {
            $object->bestowed = (bool) ($item['bestowed'] ?? false);
        }
        $this->log("{$object->name()} enters the battlefield".match (true) {
            $object->attachedTo !== null => ' attached to '.$this->objects[$object->attachedTo]->name(),
            $object->enchantedPlayer !== null => ' attached to '.$this->players[$object->enchantedPlayer]->name,
            default => '',
        }.'.');
    }

    /**
     * Answers an optional land-entry payment using the current choice id.
     * Invalid, stale, repeated and other-player answers change nothing.
     *
     * @param int    $seat
     * @param int    $choiceId
     * @param string $option `pay` or `decline`, from choiceAwaiting()['options'].
     *
     * @return void
     */
    public function chooseEntryLife(int $seat, int $choiceId, string $option): void
    {
        $choice = $this->pendingChoice;
        if ($this->stage !== self::PLAYING || $choice === null || $choice['type'] !== 'entry_life' ||
            $choice['seat'] !== $seat || $choice['id'] !== $choiceId || ! in_array($option, $choice['options'], true)) {
            throw new GameException('That entry choice is no longer available to you.');
        }
        $entry = $this->pendingEntries[0];
        $object = $this->objects[$entry['object']];
        if ($object->zone !== $entry['zone'] || $object->incarnation !== $entry['incarnation'] ||
            ($option === 'pay' && $this->players[$seat]->life < $choice['life'])) {
            throw new GameException('That entry choice is no longer legal.');
        }
        $this->followed = $choice['resume']['followed'] ?? [];
        $this->pendingChoice = null;
        array_shift($this->pendingEntries);
        $this->finishEntry($entry, $option === 'pay');
        $this->advanceEntries();
        if (isset($choice['resume'])) {
            $resume = $choice['resume'];
            $this->runSteps($resume['item'], $resume['steps'], $resume['self']);
        }
        $this->settle();
    }

    /**
     * Answers Fabricate at resolution. The trigger controller chooses even if
     * another player now controls the original permanent. Stale/illegal answers
     * change nothing; a returned incarnation cannot receive these counters.
     *
     * @param int    $seat
     * @param int    $choiceId
     * @param string $option `counters` or `servos`, from choiceAwaiting()['options'].
     *
     * @return void
     */
    public function chooseFabricate(int $seat, int $choiceId, string $option): void
    {
        $choice = $this->pendingChoice;
        if ($this->stage !== self::PLAYING || $choice === null || $choice['type'] !== 'fabricate' ||
            $choice['seat'] !== $seat || $choice['id'] !== $choiceId || ! in_array($option, $choice['options'], true)) {
            throw new GameException('That Fabricate choice is no longer available to you.');
        }
        $object = $this->objects[$choice['object']];
        if ($option === 'counters' && ($object->zone !== GameObject::BATTLEFIELD || $object->incarnation !== $choice['incarnation'])) {
            throw new GameException('That Fabricate choice is no longer legal.');
        }
        $this->followed = $choice['resume']['followed'];
        $this->pendingChoice = null;
        if ($option === 'counters') {
            $this->putCounters($object, '+1/+1', $choice['count']);
        } else {
            $this->fabricateServos($object, $seat, $choice['count']);
        }
        $resume = $choice['resume'];
        $this->runSteps($resume['item'], $resume['steps'], $resume['self']);
        $this->settle();
    }

    /**
     * Whether the pending optional decision of this kind can be accepted by its
     * controller: always for a free one, otherwise when the ordinary mana
     * planner can pay its cost. Nothing is spent or tapped.
     *
     * @param int    $seat
     * @param string $kind An {@see OptionalChoices} kind.
     *
     * @return bool
     */
    public function canPayOptional(int $seat, string $kind): bool
    {
        $cost = OptionalChoices::KINDS[$kind]['cost'] ?? null;

        return $this->stage === self::PLAYING && OptionalChoices::has($kind) && ($this->pendingChoice['type'] ?? null) === $kind
            && $this->pendingChoice['seat'] === $seat && ($cost === null || $this->payFor($seat, $cost) !== null)
            && ($kind !== 'optional_cost' || $this->canPayChoice($seat, $this->objects[$this->pendingChoice['object']], $this->pendingChoice));
    }

    /** Whether a player can pay what an `optional_cost` asks for. */
    private function canPayChoice(int $seat, GameObject $source, array $choice): bool
    {
        return $this->costPlan($seat, $source, $choice['items']) !== null
            && $this->payFor($seat, $choice['mana'], 0, $this->costReserved($seat, $source, $choice['items']), 0, 0, $choice['waterbend'] ?? false, $choice['waterbend'] ?? false) !== null;
    }

    /**
     * Answers a pending "you may …" decision of any {@see OptionalChoices} kind
     * at resolution. The original trigger controller answers, naming the kind
     * the answer was meant for, so a control for one kind never answers another.
     * Accepting pays the kind's cost, then applies its effects with the original
     * source, incarnation and target; kinds bound to their source do nothing once
     * that battlefield incarnation is gone. Either way the rest of the ability
     * then resolves.
     *
     * @param int    $seat
     * @param string $kind     An {@see OptionalChoices} kind.
     * @param int    $choiceId Identity from choiceAwaiting().
     * @param string $option   `accept` or `decline`.
     *
     * @throws GameException When the choice is stale, repeated, of another kind, not this player's, or unpayable; nothing changes.
     *
     * @return void
     */
    public function chooseOptional(int $seat, string $kind, int $choiceId, string $option): void
    {
        $choice = $this->pendingChoice;
        $spec = OptionalChoices::KINDS[$kind] ?? null;
        if ($this->stage !== self::PLAYING || $spec === null || ($choice['type'] ?? null) !== $kind ||
            $choice['seat'] !== $seat || $choice['id'] !== $choiceId || ! in_array($option, $choice['options'], true)) {
            throw new GameException($spec['unavailable'] ?? 'That optional choice is no longer available to you.');
        }
        $accept = $option === 'accept';
        $mana = $kind === 'optional_cost' ? ($choice['mana'] !== '' ? $choice['mana'] : null) : $spec['cost'];
        $payment = $accept && $mana !== null ? $this->payFor($seat, $mana, 0, $kind === 'optional_cost' ? $this->costReserved($seat, $this->objects[$choice['object']], $choice['items']) : [], 0, 0, $choice['waterbend'] ?? false, $choice['waterbend'] ?? false) : null;
        if ($accept && ($mana !== null && $payment === null || $kind === 'optional_cost' && ! $this->canPayOptional($seat, $kind))) {
            throw new GameException($spec['unpayable']);
        }
        $resume = $choice['resume'];
        $this->followed = $resume['followed'];
        $this->pendingChoice = null;
        $steps = $resume['steps'];
        if ($kind === 'optional_cost') {
            if ($accept) {
                if ($mana !== null) {
                    $this->log("{$this->players[$seat]->name} ".(($choice['waterbend'] ?? false) ? 'waterbends' : 'pays')." {$mana} for {$choice['label']}.");
                }
                if ($choice['waterbend'] ?? false) {
                    $this->bends('water', $seat);
                }
                if ($payment !== null && self::isAbility($resume['item'])) {
                    $resume['item']['spent'] = $payment['spent'];
                }
                // Mana first; its damage, if any, waits until the rest is paid.
                $source = $this->objects[$choice['object']];
                $steps = [[['type' => 'paid_cost', 'seat' => $seat, 'items' => $choice['items'], 'then' => $choice['then']], $choice['aim']], ...$steps];
                if ($payment !== null && $this->pay($seat, $payment, ['kind' => 'resolution'])) {
                    $this->pendingChoice['resume'] = ['steps' => $steps] + $resume;
                    $this->sealDamageChoice();

                    return;
                }
            } else {
                $steps = [...$this->stepsFor($choice['else'] ?? [], $choice['aim']), ...$steps];
            }
            $this->runSteps($resume['item'], $steps, $resume['self']);
            $this->settle();

            return;
        }
        if ($accept) {
            $ownSteps = array_map(fn (array $step) => [$step, null], $spec['steps'] ?? []);
            if ($payment !== null && $this->pay($seat, $payment, ['kind' => 'resolution'])) {
                // Painful mana opened a damage-ordering decision: the paid effects follow it.
                $resume['steps'] = [...array_map(fn (array $effect) => [$effect, null], OptionalChoices::effects($choice)), ...$ownSteps, ...$steps];
                $this->pendingChoice['resume'] = $resume;
                $this->sealDamageChoice();

                return;
            }
            $source = $this->objects[$choice['object']];
            if (! $spec['sourceOnly'] || ($source->zone === GameObject::BATTLEFIELD && $source->incarnation === $choice['incarnation'])) {
                foreach (OptionalChoices::effects($choice) as $effect) {
                    $this->applyEffect($effect, $source, $spec['sourceOnly'] ? $source : null, $seat, 0, $choice['target'] ?? null, $choice['incarnation']);
                }
            }
            // Effects that ask their own question resolve first in the rest of the ability.
            $steps = [...$ownSteps, ...$steps];
        }
        $this->runSteps($resume['item'], $steps, $resume['self']);
        $this->settle();
    }

    /** Reuse ordinary token batching and its entry/creation observers. */
    private function fabricateServos(GameObject $source, int $controller, int $count): void
    {
        $this->applyEffect(['type' => 'token', 'amount' => $count, 'token' => Tokens::creature(['Servo'], [], '1', '1', true)], $source, null, $controller, 0, null);
    }

    /** Starts the next entry decision, or completes entries without choices. */
    private function advanceEntries(): void
    {
        while ($this->pendingEntries !== []) {
            $entry = $this->pendingEntries[0];
            $object = $this->objects[$entry['object']];
            $card = $object->printed();
            // Clone: what it enters as a copy of, and what an Aura it becomes enchants; the rest is asked of what it is then.
            if (! $entry['faceDown'] && ! isset($entry['entryState']['copy']) && ($of = $this->mustEnterAs($card, $entry['controller'])) !== null) {
                $this->pendingEntries[0]['entryState']['copy'] = $this->copiableCard($of);
                $this->log("{$object->name()} enters as a copy of {$of->name()}.");

                continue;
            }
            if (! $entry['faceDown'] && $card->entersAs !== null) {
                if (! isset($entry['entryState']['copy'])) {
                    if (($cards = $this->mayEnterAs($card->entersAs, $entry['controller'], $object)) !== []) {
                        $this->askForOne($entry['controller'], $object, 'copy', $cards, true);

                        return;
                    }
                    $this->entersAs($object, 'copy', null);

                    continue;
                }
                if ($entry['entryState']['copy'] !== []) {
                    $card = CardDefinition::of($entry['entryState']['copy']);
                    if ($card->isAura() && ! isset($entry['entryState']['attachedTo']) && ($cards = $this->mayEnchant($card, $entry['controller'])) !== []) {
                        $this->askForOne($entry['controller'], $object, 'enchant', $cards, false);

                        return;
                    }
                }
            }
            // An Aura that was not cast: its controller chooses what it enchants, or it stays where it is (rule 303.4f).
            if (! $entry['faceDown'] && ! $entry['transformed'] && self::entersUnattached($object, $card, $entry['entryState'])) {
                if (($cards = $this->mayBePutOn($card, $entry)) !== []) {
                    $this->askForOne($entry['controller'], $object, 'enchant', $cards, false);

                    return;
                }
                array_shift($this->pendingEntries);
                $this->log("{$object->name()} has nothing to enchant.");

                continue;
            }
            // Grifter's Blade says it of itself.
            if (in_array('enters attached', $card->keywords, true) && ! isset($entry['entryState']['puton'])) {
                $this->pendingEntries[0]['entryState']['puton'] = $entry['entryState']['puton'] = ['creature&you', $entry['controller'], $object->id];
            }
            // `Return target Equipment card … attached to a creature you control.`: it enters all the same when there is none.
            if (! $entry['faceDown'] && isset($entry['entryState']['puton']) && ! isset($entry['entryState']['attachedTo']) && $card->isEquipment() && ($cards = $this->mayBePutOn($card, $entry)) !== []) {
                $this->askForOne($entry['controller'], $object, 'enchant', $cards, false);

                return;
            }
            if (! $entry['faceDown'] && self::asksWord($card, $entry['entryState'])) {
                $this->askToChoose($entry['controller'], $object, (string) $card->chooses, null);

                return;
            }
            $life = $entry['faceDown'] ? null : ($card->entersTappedUnless['life'] ?? null);
            if ($life !== null && $card->isLand()) {
                $this->pendingChoice = [
                    'type' => 'entry_life', 'id' => $this->nextChoiceId++, 'seat' => $entry['controller'],
                    'object' => $object->id, 'label' => $card->name, 'life' => $life,
                    'options' => $this->players[$entry['controller']]->life >= $life ? ['pay', 'decline'] : ['decline'],
                    'min' => 1, 'max' => 1, 'tapped' => $entry['tapped'] || $card->entersTapped,
                ];

                return;
            }
            if (! $entry['faceDown'] && ($does = $this->asItEnters($card, $entry['controller'], $entry['entryState'])) !== []) {
                $this->beforeEntering($object, $does);

                return;
            }
            array_shift($this->pendingEntries);
            $this->finishEntry($entry, false);
        }
    }

    /** Whether a name, a color or another word is chosen for a card as it enters, and has not been yet. */
    private static function asksWord(CardDefinition $card, array $entryState): bool
    {
        return $card->chooses !== null && ! isset($entryState['chosen']);
    }

    /** Whether it is an Aura card that something other than being cast puts onto the battlefield, attached to nothing yet. */
    private static function entersUnattached(GameObject $object, CardDefinition $card, array $entryState): bool
    {
        return $card->isAura() && $object->zone !== GameObject::STACK && ! $card->isToken() && $card->entersAs === null
            && ! isset($entryState['attachedTo']) && ! in_array($card->aura['enchant'] ?? 'player', ['player', 'opponent'], true);
    }

    /** Applies one saved entry exactly once, after its replacement decision. */
    private function finishEntry(array $entry, bool $payLife): void
    {
        $before = "o:{$entry['object']}:{$entry['incarnation']}";
        $this->putOntoBattlefield(
            $this->objects[$entry['object']],
            $entry['controller'],
            $entry['triggers'],
            $entry['faceDown'],
            $entry['kicked'],
            $entry['x'],
            $entry['transformed'],
            $entry['tapped'],
            $payLife,
            $entry['entryState'] ?? []
        );
        $entered = $this->objects[$entry['object']];
        if (isset($entry['entryState']['since'])) {
            $this->happenedFirst = $entry['entryState']['since'];
            $this->keepLinked($entered, $entry['incarnation']);
        }
        foreach ($this->followed as $target => $replacement) {
            if ($replacement === $before) {
                $object = $this->objects[$entry['object']];
                $this->followed[$target] = "o:{$object->id}:{$object->incarnation}";
            }
        }
    }

    /**
     * Whether a land that enters tapped unless something is true enters
     * untapped. Optional life payment is supplied by the validated entry
     * decision, never selected by the rules engine.
     *
     * @param GameObject $object
     * @param int        $controller
     *
     * @return bool
     */
    private function entersUntapped(GameObject $object, int $controller, bool $payLife = false): bool
    {
        $unless = $object->definition()->entersTappedUnless;
        if (isset($unless['if'])) {
            return $this->conditionMet($unless['if'], $object, $controller);
        }
        if (isset($unless['reveal'])) {
            return array_filter($this->players[$controller]->hand, fn (int $id) => $id !== $object->id && $this->isOfType($this->objects[$id], $unless['reveal'], $object)) !== []
                || array_filter(isset($unless['any']) ? $this->permanents($controller) : [], fn (GameObject $other) => $other->id !== $object->id && $this->isOfType($other, $unless['reveal'], $object)) !== [];
        }
        if (isset($unless['player_life'])) {
            return min(array_map(fn (GamePlayer $player) => $player->life, $this->players)) <= $unless['player_life'];
        }
        if (isset($unless['life'])) {
            if (! $payLife) {
                return false;
            }
            $this->players[$controller]->life -= $unless['life'];
            $this->lostLife($controller, (int) $unless['life']);
            $this->tell('did:paid', $controller, null, ['amount' => (int) $unless['life']]);
            $this->log("{$this->players[$controller]->name} pays {$unless['life']} life as {$object->name()} enters.");

            return true;
        }
        $others = array_filter($this->permanents($controller), fn (GameObject $o) => $o->id !== $object->id);
        $lands = count(array_filter($others, fn (GameObject $o) => $o->definition()->isLand()));
        if (isset($unless['basics_min'])) {
            return count(array_filter($others, fn (GameObject $o) => $o->definition()->isLand() && in_array('Basic', $o->definition()->supertypes, true))) >= $unless['basics_min'];
        }
        if (isset($unless['lands_min']) || isset($unless['lands_max'])) {
            return $lands >= ($unless['lands_min'] ?? 0) && $lands <= ($unless['lands_max'] ?? PHP_INT_MAX);
        }
        foreach ($others as $other) {
            $card = $other->definition();
            foreach ($unless['any'] ?? [] as $noun) {
                $type = ucwords($noun);
                if (match ($noun) {
                    'basic land' => $card->isLand() && in_array('Basic', $card->supertypes, true),
                    'legendary creature' => $this->isCreature($other) && $card->isLegendary(),
                    default => $card->is($type) || in_array($type, $card->subtypes, true) || ($type === 'Creature' && $this->isCreature($other)),
                }) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Moves an object to its owner's hand, library top, graveyard, or exile.
     * A token that leaves the battlefield ceases to exist (rules 111.7 and
     * 111.8), though it still "dies" on its way to the graveyard.
     *
     * @param GameObject|null $object
     * @param string          $zone
     *
     * @return void
     */
    private function moveTo(?GameObject $object, string $zone): void
    {
        if ($object === null) {
            return;
        }
        // CR 903.9b: Optional replacement when a commander would be put into its owner's hand or library.
        if ($this->stage === self::PLAYING && $this->isStrictCr() && isset($this->commanders[$object->id])
            && in_array($zone, [GameObject::HAND, GameObject::LIBRARY], true) && empty($this->commanderBypass[$object->id])) {
            $this->pendingChoice = [
                'type'        => 'commander_return',
                'id'          => $this->nextChoiceId++,
                'seat'        => $object->owner,
                'object'      => $object->id,
                'label'       => $object->name(),
                'cr'          => '903.9b',
                'destination' => $zone,
                'options'     => ['command', 'stay'],
            ];

            return;
        }
        $this->bonusSources = $this->bonuses = null;
        $controller = $object->controller;
        $incarnation = $object->incarnation;
        $from = $object->zone;
        // Keep this selected group's registry before record() consumes its death entry.
        $selectedCharacteristics = $this->deathObserverBatch?->characteristicsOf($object);
        $departureObservers = $selectedCharacteristics !== null ? $this->deathObserverBatch->observers : null;
        if ($object->zone === GameObject::BATTLEFIELD && $zone !== GameObject::BATTLEFIELD && $zone !== GameObject::EXILE && ($object->unearthed || $this->hasKeyword($object, 'exiled as it leaves'))) {
            $zone = GameObject::EXILE;
        }
        if ($object->exileIfDies === $this->turn && $object->zone === GameObject::BATTLEFIELD && $zone === GameObject::GRAVEYARD && ($this->isCreature($object) || $object->definition()->is('Planeswalker'))) {
            $zone = GameObject::EXILE;
        }
        // Finality counters (rule 122.1h).
        if ($object->zone === GameObject::BATTLEFIELD && $zone === GameObject::GRAVEYARD && $object->counter('finality') > 0) {
            $zone = GameObject::EXILE;
        }
        // `If that creature would die this turn, exile it instead.`, said of one that nothing else is done to.
        if ($object->zone === GameObject::BATTLEFIELD && $zone === GameObject::GRAVEYARD && $this->hasKeyword($object, 'exiled if it dies')) {
            $zone = GameObject::EXILE;
        }
        // A disturbed back face: `If CARDNAME would be put into a graveyard from anywhere, exile it instead.`
        if ($zone === GameObject::GRAVEYARD && in_array('exile instead of graveyard', $object->definition()->keywords, true)) {
            $zone = GameObject::EXILE;
        }
        // Darksteel Colossus: `…, reveal CARDNAME and shuffle it into its owner's library instead.`
        $shuffled = $zone === GameObject::GRAVEYARD && in_array('shuffle instead of graveyard', $object->definition()->keywords, true);
        if ($shuffled) {
            $this->log("{$object->name()} is shuffled into {$this->players[$object->owner]->name}'s library instead.");
            $zone = GameObject::LIBRARY;
        }
        // `If a card would be put into an opponent's graveyard from anywhere, exile it instead.`
        $elsewhere = $zone === GameObject::GRAVEYARD && $from !== $zone ? $this->goesElsewhere($object, $departureObservers) : null;
        if ($elsewhere !== null) {
            $zone = self::zoneInstead($elsewhere);
        }
        $leaves = $object->zone === GameObject::BATTLEFIELD && $zone !== GameObject::BATTLEFIELD;
        if ($leaves && ! $object->definition()->is('Land')) {
            $this->nonlandLeftTurn = $this->turn;
        }
        $toGraveyard = $object->zone === GameObject::BATTLEFIELD && $zone === GameObject::GRAVEYARD;
        if ($object->zone === GameObject::GRAVEYARD && in_array($zone, [GameObject::HAND, GameObject::BATTLEFIELD], true)) {
            $this->happens('back', $object->owner, $object);
        }
        if ($zone === GameObject::GRAVEYARD && $object->zone !== $zone && ! $object->definition()->isToken()) {
            $this->happens('binned', $object->owner, $object);
            if ($object->zone === GameObject::LIBRARY) {
                $this->happens('sunk', $object->owner, $object);
            }
        }
        if ($zone === GameObject::EXILE && $object->zone !== $zone && ! $object->definition()->isToken()) {
            $this->happens('banished', $object->owner, $object);
        }
        // Capture before movement clears animation, counters, attachments and transform/morph state.
        $departingCharacteristics = $leaves ? new DepartureCharacteristics($object->definition(), $this->isCreature($object), manaValue: $object->battlefieldManaValue()) : null;
        $departingDefinition = $departingCharacteristics?->definition;
        if ($leaves) {
            if ($object->faceDown && ! $object->definition()->isToken()) {
                // Everyone sees what it was (rule 708.9).
                $this->log("The face-down creature that left was {$object->printed()->name}.");
            }
            // `Destroy target creature. You gain control of all Equipment that were attached to it.`; see Combat::foes().
            foreach ($object->zone === GameObject::BATTLEFIELD ? $this->foes($object->id, 'attached', 'now') : [] as $gear) {
                $this->happens("worn by {$object->id}", $this->objects[$gear]->controller, $this->objects[$gear]);
            }
            $this->happens('left', $controller, $object);
            $this->nowIs("gone {$object->id}:{$object->incarnation}");
            if ($toGraveyard) {
                $this->happens('buried', $controller, $object);
                foreach (array_keys(array_filter($object->counters)) as $kind) {
                    $this->happens("buried_with:{$kind}", $controller, $object);
                }
                $this->happens('wrecked', $object->owner, $object);
            } elseif ($zone === GameObject::EXILE) {
                $this->happens('expelled', $controller, $object);
            } elseif ($zone === GameObject::HAND) {
                $this->happens('returned', $object->owner, $object);
                $this->happens('back', $object->owner, $object);
            }
            $damageSource = clone $object;
            $damageSource->lastKnownDamage = $damageSource->lastKnownStatistics = [];
            $object->lastKnownDamage[$incarnation] = ['object' => $damageSource->toArray(),
                'keywords' => array_values(array_intersect(['infect', 'wither', 'deathtouch', 'lifelink'], $this->keywords($object))),
                'was' => array_values(array_filter(self::STATES, fn (string $state) => $this->selects($object, $state, $controller)))];
            // Retain the departing incarnation even if this card returns before its ability resolves.
            $object->lastKnownStatistics[$incarnation] = [
                'power' => $selectedCharacteristics?->power ?? $this->power($object),
                'toughness' => $selectedCharacteristics?->toughness ?? $this->toughness($object),
            ];
        }
        $dies = $toGraveyard && $departingCharacteristics->isCreature;
        $recoverObservers = ! $dies ? [] : ($selectedCharacteristics !== null ? $this->deathObserverBatch->recoverObservers : $this->recoverObservers());
        $plusCounters = $object->counter('+1/+1');
        $diedPower = $dies ? $this->power($object) : 0;
        $damagedBy = $object->damagedBy;
        $blitzed = $dies && $object->alt === 'blitz';
        // Persist and undying (rules 702.79 and 702.93) look at its counters as it died.
        $returns = ! $dies ? null : match (true) {
            $this->hasKeyword($object, 'persist') && $object->counter('-1/-1') === 0 => '-1/-1',
            $this->hasKeyword($object, 'undying') && $object->counter('+1/+1') === 0 => '+1/+1',
            default => null,
        };
        $earthbent = $object->earthbent && $object->zone === GameObject::BATTLEFIELD && in_array($zone, [GameObject::GRAVEYARD, GameObject::EXILE], true);
        // Capture physical component identity before routing and clearing the merged state.
        $merged = $object->zone === GameObject::BATTLEFIELD && $zone !== GameObject::BATTLEFIELD ? array_column($object->mutations, 'id') : [];
        $cardIdentities = [];
        foreach ([$object->id, ...$merged] as $id) {
            $cardIdentities[$id] = ! $this->objects[$id]->printed()->isToken();
        }
        $intended = $zone;
        if (! $cardIdentities[$object->id]) {
            $zone = GameObject::GONE;
            if ($intended === GameObject::EXILE && $this->lastDid !== null) {
                // It was exiled all the same, for whatever counts what was exiled this way.
                $this->exiledNow[] = $object->id;
            }
        }

        $held = $object->zone === GameObject::BATTLEFIELD && $zone !== GameObject::BATTLEFIELD ? $object->holding : [];
        // The Auras on it as it dies, before they come off.
        $enchanters = $dies ? array_filter($this->permanents(), fn (GameObject $aura) => $aura->attachedTo === $object->id) : [];
        $wearers = $leaves ? array_values(array_filter($this->battlefield, fn (int $id) => $this->objects[$id]->attachedTo === $object->id)) : [];
        $host = $leaves && $object->definition()->isEquipment() ? $this->objects[$object->attachedTo ?? -1] ?? null : null;
        $this->removeFromZone($object);
        $object->moveTo($zone);
        $this->emitMove($object, $from, $intended);
        if ($zone === GameObject::EXILE) {
            $this->touch($object);
        }
        if ($host !== null) {
            $this->nowUnattached($object, $host, $controller, $incarnation, $departingDefinition);
        }
        if ($from === GameObject::GRAVEYARD && $zone === GameObject::HAND) {
            $this->ownTrigger($object, 'one:regained', $object->owner, null);
        }
        $owner = $this->players[$object->owner];
        match ($zone) {
            GameObject::HAND => $owner->hand[] = $object->id,
            GameObject::GRAVEYARD => $owner->graveyard[] = $object->id,
            GameObject::LIBRARY => $owner->library[] = $object->id,
            GameObject::EXILE => $this->exile[] = $object->id,
            GameObject::COMMAND => $this->command[] = $object->id,
            GameObject::OUTSIDE => $owner->outside[] = $object->id,
            GameObject::GONE => null,
        };
        if ($shuffled && $zone === GameObject::LIBRARY) {
            $this->shuffle($object->owner);
        }
        if ($elsewhere !== null) {
            $this->arriveElsewhere($object, $elsewhere);
        }
        foreach ($merged as $id) {
            $card = $this->objects[$id];
            $to = $cardIdentities[$id] ? $intended : GameObject::GONE;
            $card->moveTo($to);
            match ($to) {
                GameObject::HAND => $this->players[$card->owner]->hand[] = $id,
                GameObject::GRAVEYARD => $this->players[$card->owner]->graveyard[] = $id,
                GameObject::LIBRARY => $this->players[$card->owner]->library[] = $id,
                GameObject::EXILE => $this->exile[] = $id,
                GameObject::COMMAND => $this->command[] = $id,
                default => null,
            };
        }
        foreach ($cardIdentities as $id => $isCard) {
            $card = $this->objects[$id];
            if ($isCard && $card->zone === GameObject::GRAVEYARD && $from !== GameObject::GRAVEYARD) {
                if ($card->printed()->isPermanentCard()) {
                    $this->happens('descended', $card->owner, $card);
                }
                // From-anywhere abilities use post-event sources, not departure lookback.
                foreach ($this->watchers($card->owner) as $observer) {
                    if ($this->deathObserverBatch?->characteristicsOf($observer) === null) {
                        $this->trigger($observer, 'card_to_graveyard_yours', $observer->controller, null, $card->id);
                    }
                }
                foreach ($this->watchers() as $observer) {
                    if ($observer->controller !== $card->owner && $this->deathObserverBatch?->characteristicsOf($observer) === null) {
                        $this->trigger($observer, 'card_to_graveyard_opponent', $observer->controller, null, $card->id);
                    }
                }
                $this->whileTold(['seat' => $card->owner, 'how' => ["from:{$from}", ...($from === GameObject::BATTLEFIELD ? [] : ['away'])]], function () use ($card): void {
                    foreach ($this->watchers() as $observer) {
                        if ($this->deathObserverBatch?->characteristicsOf($observer) === null) {
                            $this->trigger($observer, 'one:binned', $observer->controller, null, $card->id);
                        }
                    }
                    $this->tellWaiting('one:binned', $card->id);
                });
            }
        }
        if ($intended === GameObject::EXILE) {
            $this->happens('exiled', $object->owner, $object);
            $this->tell('one:exiled', $object->owner, $object, ['how' => ["from:{$from}"]]);
        }
        if ($dies) {
            [$this->died, $this->diedTurn] = [$this->diedTurn === $this->turn ? $this->died + 1 : 1, $this->turn];
            $this->diedPower = $diedPower;
            $this->diedWithCounter = $plusCounters > 0;
            $this->trigger($object, 'dies', $controller, $incarnation, $plusCounters, $departingCharacteristics, $departingDefinition);
            // `Whenever another creature (you control) dies, …`
            // $dies captured creature status before the move; animation is gone in the graveyard.
            $death = new CreatureDeath($object->id, $incarnation, $controller, $departingCharacteristics, $diedPower, $plusCounters > 0);
            if (! ($this->deathObserverBatch?->record($death) ?? false)) {
                $this->notifyCreatureDeath($death, $this->watchers(null, $object->id));
            }
            // Recover observes the old graveyard, then resolves through the stack.
            $this->queueRecover($object->owner, $recoverObservers);
            // Sengir Vampire: `Whenever a creature dealt damage by CARDNAME this turn dies, …`
            foreach ($damagedBy as $sourceId) {
                if (($this->objects[$sourceId] ?? null)?->zone === GameObject::BATTLEFIELD) {
                    $this->trigger($this->objects[$sourceId], 'damaged_dies', $this->objects[$sourceId]->controller, null, $object->id);
                }
            }
            // Haunt (rule 702.55): `When the creature it haunts dies, …`
            foreach ($this->exile as $haunter) {
                if ($this->objects[$haunter]->exiledBy === "haunt:{$object->id}:{$incarnation}") {
                    $this->trigger($this->objects[$haunter], 'haunted_dies', $this->objects[$haunter]->owner);
                }
            }
            // `When enchanted land dies, return that card to its owner's hand.` (the Zendikons)
            foreach ($enchanters as $aura) {
                $this->trigger($aura, 'enchanted_dies', $aura->controller, null, $object->id);
                // `Whenever equipped creature dies, …`: the Equipment or Aura stays behind to see it.
                $this->trigger($aura, 'attached_dies', $aura->controller, null, $object->id);
            }
        }
        // Blitz (rule 702.152): `When this creature dies, draw a card.`
        if ($blitzed) {
            if ($this->isStrictCr()) {
                $this->pendingTriggers[] = [
                    'source'      => $object->id,
                    'incarnation' => $incarnation,
                    'controller'  => $controller,
                    'effects'     => [['type' => 'draw', 'amount' => 1]],
                    'kinds'       => [],
                    'label'       => "{$object->name()} (blitz)",
                    'text'        => 'When this creature dies, draw a card.',
                ];
            } else {
                $this->log("Blitz: {$this->players[$controller]->name} draws a card.");
                $this->draw($controller, 1);
            }
        }
        if ($toGraveyard) {
            $told = ['seat' => $controller, 'wearers' => $wearers, 'how' => ['to:graveyard'], 'whose' => $this->doer];
            $this->trigger($object, 'to_graveyard', $controller, $incarnation, sourceDefinition: $departingDefinition);
            // Preserve existing family order; all-player observers use their own controller.
            $observers = $departureObservers ?? [$object, ...$this->watchers(null, $object->id)];
            // `Whenever a land is put into a graveyard from the battlefield, …`: anyone's, after the existing families.
            $events = $departingDefinition?->is('Artifact') ? ['artifact_to_graveyard', 'permanent_to_graveyard_yours', 'artifact_to_graveyard_any', 'permanent_to_graveyard_any'] : ['permanent_to_graveyard_yours', 'permanent_to_graveyard_any'];
            array_push($events, 'one:buried', ...($dies ? ['one:died'] : []));
            foreach ($events as $event) {
                foreach ($observers as $permanent) {
                    $observerController = $departureObservers === null && $permanent === $object ? $controller : $permanent->controller;
                    if (! in_array($event, ['artifact_to_graveyard_any', 'permanent_to_graveyard_any', 'one:buried', 'one:died'], true) && $observerController !== $controller) {
                        continue;
                    }
                    $definition = $departureObservers !== null ? $permanent->definition() : ($permanent === $object ? $departingDefinition : null);
                    $sourceIncarnation = $departureObservers !== null ? $permanent->incarnation : ($permanent === $object ? $incarnation : null);
                    $context = $selectedCharacteristics ?? $departingCharacteristics;
                    $actual = $this->objects[$permanent->id];
                    if ($departureObservers !== null) {
                        $permanent->used = array_replace($permanent->used, $actual->used);
                    }
                    $this->whileTold($told, fn () => $this->trigger($permanent, $event, $observerController, $sourceIncarnation, $object->id, $context, $definition));
                    if ($departureObservers !== null && $actual->zone === GameObject::BATTLEFIELD && $actual->incarnation === $permanent->incarnation) {
                        $actual->used = array_replace($actual->used, $permanent->used);
                    }
                }
                $this->whileTold($told, fn () => $this->tellWaiting($event, $object->id, $context ?? null));
            }
        }
        // `When CARDNAME leaves the battlefield, …`
        if ($leaves) {
            $this->trigger($object, 'leaves', $controller, $incarnation, sourceDefinition: $departingDefinition);
            if ($this->crafting && $zone === GameObject::EXILE) {
                $this->trigger($object, 'crafted', $controller, $incarnation, sourceDefinition: $departingDefinition);
            }
            // `Whenever a creature you control leaves the battlefield, …`: itself included.
            foreach ([$object, ...$this->watchers($controller, $object->id)] as $permanent) {
                $this->trigger($permanent, 'permanent_leaves_yours', $controller, null, $object->id, $departingCharacteristics, $permanent === $object ? $departingDefinition : null);
            }
            $this->whileTold(['seat' => $controller, 'wearers' => $wearers, 'how' => ["to:{$zone}", ...($dies ? [] : ['alive'])]], function () use ($object, $controller, $incarnation, $departingCharacteristics, $departingDefinition): void {
                foreach ([$object, ...$this->watchers(null, $object->id)] as $permanent) {
                    $itself = $permanent === $object;
                    $this->trigger($permanent, 'one:left', $itself ? $controller : $permanent->controller, $itself ? $incarnation : null, $object->id, $departingCharacteristics, $itself ? $departingDefinition : null);
                }
                $this->tellWaiting('one:left', $object->id, $departingCharacteristics);
            });
        }
        // `When CARDNAME is put into a graveyard from anywhere, shuffle it into its owner's library.`: the card in the graveyard.
        if ($zone === GameObject::GRAVEYARD) {
            $this->trigger($object, 'to_graveyard_anywhere', $object->owner);
            if ($from === GameObject::LIBRARY) {
                $this->trigger($object, 'to_graveyard_from_library', $object->owner);
            }
        }
        // What was phased out, or exiled, "until this leaves the battlefield" returns.
        if ($leaves) {
            $this->phaseInWithout($object, $incarnation);
        }
        foreach ($held as $id) {
            if (isset($this->objects[$id]) && $this->objects[$id]->zone === GameObject::EXILE && $this->objects[$id]->exiledBy === 'held:hand') {
                $this->moveTo($this->objects[$id], GameObject::HAND);
                $this->log("{$this->objects[$id]->name()} returns to its owner's hand.");
            } elseif (isset($this->objects[$id]) && $this->objects[$id]->zone === GameObject::EXILE) {
                $this->putOntoBattlefield($this->objects[$id], $this->objects[$id]->owner);
                $this->log("{$this->objects[$id]->name()} returns to the battlefield.");
            }
        }
        if ($returns !== null && $object->zone === GameObject::GRAVEYARD) {
            if ($this->isStrictCr()) {
                $keywordName = $returns === '-1/-1' ? 'persist' : 'undying';
                $this->pendingTriggers[] = [
                    'source'      => $object->id,
                    'incarnation' => $object->incarnation,
                    'controller'  => $controller,
                    'effects'     => [['type' => 'return_self', 'self' => true, 'graveyardSelf' => $object->incarnation, 'counters' => [$returns => 1]]],
                    'kinds'       => [],
                    'label'       => "{$object->name()} ({$keywordName})",
                    'text'        => "Return {$object->name()} to the battlefield under its owner's control with a {$returns} counter on it.",
                ];
            } else {
                $this->putOntoBattlefield($object, $object->owner, entryState: ['counters' => [$returns => 1]]);
                $this->log("{$object->name()} returns to the battlefield with a {$returns} counter.");
            }
        }
        if ($earthbent && in_array($object->zone, [GameObject::GRAVEYARD, GameObject::EXILE], true)) {
            $this->putOntoBattlefield($object, $object->owner, tapped: true);
            $this->log("{$object->name()} returns to the battlefield tapped (earthbend).");
        }
        if (isset($elsewhere['after'])) {
            $this->followElsewhere($object, $elsewhere, $departingCharacteristics);
        }
    }

    private function removeFromZone(GameObject $object): void
    {
        $remove = fn (array $ids) => array_values(array_filter($ids, fn (int $id) => $id !== $object->id));
        $owner = $this->players[$object->owner];
        switch ($object->zone) {
            case GameObject::BATTLEFIELD:
                $this->battlefield = $remove($this->battlefield);
                unset($this->attackers[$object->id], $this->blockers[$object->id], $this->extraBlocks[$object->id]);
                // What was attached to it is no longer attached (state-based actions deal with it).
                foreach ($this->battlefield as $id) {
                    if ($this->objects[$id]->attachedTo === $object->id) {
                        $this->objects[$id]->attachedTo = null;
                    }
                }
                break;
            case GameObject::HAND:
                $owner->hand = $remove($owner->hand);
                break;
            case GameObject::LIBRARY:
                $owner->library = $remove($owner->library);
                break;
            case GameObject::GRAVEYARD:
                $this->happens('left_graveyard', $object->owner, $object);
                $this->announce('left_graveyard_yours', $this->watchers($object->owner), $object->id);
                $this->announce('left_graveyard_theirs', $this->watchers($this->opponent($object->owner)), $object->id);
                $owner->graveyard = $remove($owner->graveyard);
                break;
            case GameObject::EXILE:
                $this->exile = $remove($this->exile);
                break;
            case GameObject::COMMAND:
                $this->command = $remove($this->command);
                break;
            case GameObject::OUTSIDE:
                $owner->outside = $remove($owner->outside);
                break;
            case GameObject::STACK:
                $this->stack = array_values(array_filter($this->stack, fn (array $item) => self::isAbility($item) || $item['object'] !== $object->id));
                break;
        }
    }

    /**
     * Hideaway (rule 702.75): looks at the top N cards, exiles the best nonland one face down (else a land), and puts the rest on the bottom in a random order.
     *
     * @param GameObject $source
     * @param int        $seat
     * @param int        $n
     *
     * @return void
     */
    private function hideaway(GameObject $source, int $seat, int $n): void
    {
        $player = $this->players[$seat];
        $top = array_reverse(array_slice($player->library, -$n));
        if ($top === []) {
            return;
        }
        usort($top, fn (int $a, int $b) => [$this->objects[$b]->printed()->isLand() ? 0 : 1, $this->objects[$b]->printed()->cost->manaValue()] <=> [$this->objects[$a]->printed()->isLand() ? 0 : 1, $this->objects[$a]->printed()->cost->manaValue()]);
        $player->library = array_values(array_diff($player->library, $top));
        $hidden = $this->objects[array_shift($top)];
        $hidden->moveTo(GameObject::EXILE);
        $this->exile[] = $hidden->id;
        $hidden->exiledBy = 'hideaway';
        $source->hidden = $hidden->id;
        $top = $this->random()->shuffleArray($top);
        foreach ($top as $id) {
            array_unshift($player->library, $id);
        }
        $this->log("{$player->name} exiles a card face down with {$source->name()} (hideaway).");
    }

    /** State for an effect's delayed end-step instruction, captured as that effect resolves. */
    private function endStepState(array $effect, GameObject $source, int $controller, ?int $sourceIncarnation): array
    {
        if (! isset($effect['endStep'])) {
            return [];
        }

        return ['alt' => $effect['endStep'] === 'exile' ? 'end_exile' : 'temporary']
            + ($effect['endStep'] === 'exile' ? ['endExileContext' => ['source' => $source->id, 'incarnation' => $sourceIncarnation ?? $source->incarnation, 'controller' => $controller]] : []);
    }

    private function queueEndStepExile(GameObject $object): void
    {
        $context = $object->endExileContext ?? ['source' => $object->id, 'incarnation' => $object->incarnation, 'controller' => $object->controller];
        $this->pendingTriggers[] = [
            'source' => $context['source'], 'incarnation' => $context['incarnation'], 'controller' => $context['controller'],
            'effects' => [['type' => 'exile', 'thatObject' => $object->id, 'thatIncarnation' => $object->incarnation]], 'kinds' => [],
            'label' => "{$object->name()}'s delayed exile", 'text' => 'Exile it.',
        ];
        // Consume the schedule when it triggers, even if that ability is countered.
        $object->alt = null;
        $object->endExileContext = null;
    }

    /**
     * Transfers one-shot draws to the ordinary trigger queue at the next
     * turn's upkeep, whoever is active. Removing each schedule now prevents
     * a countered trigger or a resumed game from scheduling it again.
     *
     * @return void
     */
    private function triggerDelayedDraws(): void
    {
        foreach ($this->delayedDraws as $index => $draw) {
            if ($draw['createdTurn'] >= $this->turn) {
                continue;
            }
            unset($this->delayedDraws[$index]);
            $this->pendingTriggers[] = [
                'source' => $draw['source'],
                'incarnation' => $draw['incarnation'],
                'controller' => $draw['controller'],
                'effects' => [['type' => 'draw', 'amount' => 1]],
                'kinds' => [],
                'label' => $draw['label'],
                'text' => 'Draw a card.',
            ];
        }
        $this->delayedDraws = array_values($this->delayedDraws);
    }

    /**
     * The Pacts: at the active player's upkeep after the turn each was cast, its cost is paid when it can be, or they lose the game.
     *
     * @return void
     */
    private function payPacts(): void
    {
        foreach ($this->pacts as $index => $pact) {
            if ($pact['seat'] !== $this->active || $pact['turn'] >= $this->turn) {
                continue;
            }
            unset($this->pacts[$index]);
            $player = $this->players[$pact['seat']];
            if (($payment = $this->payFor($pact['seat'], $pact['cost'])) !== null) {
                if ($this->isStrictCr()) {
                    $this->pacts = array_values($this->pacts);
                    $this->pendingChoice = [
                        'type' => 'pact_payment',
                        'id' => $this->nextChoiceId++,
                        'seat' => $pact['seat'],
                        'cost' => $pact['cost'],
                        'name' => $pact['name'],
                        'lose' => (bool) ($pact['lose'] ?? true),
                        'options' => ['pay', 'decline'],
                    ];

                    return;
                }
                $this->pay($pact['seat'], $payment);
                $this->log("{$player->name} pays {$pact['cost']} for {$pact['name']}.");
            } elseif ($pact['lose'] && ! $this->cantLose($pact['seat'])) {
                $this->lose($player, "could not pay {$pact['cost']} for {$pact['name']}");
            }
        }
        $this->pacts = array_values($this->pacts);
    }

    /**
     * Tells of what became tapped or untapped since the last time: before the
     * untap step is over, and with every check of state-based actions.
     *
     * @return void
     */
    private function tellTapped(): void
    {
        // `Whenever CARDNAME (a creature you control) becomes tapped, …`: compared with the last check, wherever it was tapped.
        $tapped = [];
        foreach ($this->permanents() as $object) {
            if ($object->tapped) {
                $tapped[] = $object->id;
                if (! in_array($object->id, $this->seenTapped, true)) {
                    $this->trigger($object, 'becomes_tapped', $object->controller);
                    $this->tell('one:tapped', $object->controller, $object, ['whose' => $this->tappers[$object->id] ?? null, 'how' => in_array($object->id, $this->sentOut, true) ? [] : ['undeclared']]);
                    $this->attachedTrigger($object->id, 'attached_becomes_tapped');
                    foreach ($this->isCreature($object) ? $this->watchers($object->controller) : [] as $permanent) {
                        $this->trigger($permanent, 'creature_becomes_tapped', $permanent->controller, null, $object->id);
                    }
                    // `Whenever a creature an opponent controls becomes tapped, …`
                    foreach ($this->isCreature($object) ? $this->watchers() : [] as $permanent) {
                        if ($permanent->controller !== $object->controller) {
                            $this->trigger($permanent, 'opponent_creature_becomes_tapped', $permanent->controller, null, $object->id);
                        }
                    }
                }
            } elseif (in_array($object->id, $this->seenTapped, true)) {
                $this->trigger($object, 'becomes_untapped', $object->controller);
                $this->tell('one:untapped', $object->controller, $object);
                $this->nowIs("untapped {$object->id}:{$object->incarnation}");
                $this->announce('permanent_becomes_untapped', $this->watchers($object->controller), $object->id);
            }
        }
        [$this->seenTapped, $this->tappers, $this->sentOut] = [$tapped, [], []];
    }

    /**
     * Rule 704: checks state-based actions until none apply, then ends the
     * game if a player has lost.
     *
     * @return void
     */
    private function checkStateBasedActions(): void
    {
        $this->updateSpeed();
        $this->endEffects();
        $this->giveAbilities();
        $this->keepPrepareSpells();
        $this->tellTapped();
        // Storied: three or more artifacts, legendary permanents and Sagas, and one with storied.
        foreach ($this->players as $seat => $player) {
            if (! $player->storied && array_filter($this->permanents($seat), fn (GameObject $o) => in_array('storied', $o->definition()->keywords, true)) !== []
                && count(array_filter($this->permanents($seat), fn (GameObject $o) => $this->selects($o, 'historic', $seat))) >= 3) {
                $player->storied = true;
                $this->log("{$player->name} has an enduring story.");
            }
        }
        // Ascend (rule 702.131): ten or more permanents and one with ascend.
        foreach ($this->players as $seat => $player) {
            $permanents = $this->permanents($seat);
            if (! $player->blessed && count($permanents) >= 10 && array_filter($permanents, fn (GameObject $o) => in_array('ascend', $o->definition()->keywords, true)) !== []) {
                $player->blessed = true;
                $this->log("{$player->name} gets the city's blessing.");
            }
        }
        $this->updateControl();
        for ($guard = 0; $guard < 100; $guard++) {
            $changed = false;

            foreach ($this->players as $player) {
                if ($player->lost) {
                    continue;
                }
                $reason = match (true) {
                    $player->life <= 0 && ! $this->livesOn($player->seat) => 'has no life left',
                    max([0, ...$player->commanderDamage]) >= self::COMMANDER_DAMAGE => 'has taken '.self::COMMANDER_DAMAGE.' combat damage from one commander',
                    $player->drewFromEmpty => 'tried to draw from an empty library',
                    $player->poison >= 10 => 'has ten poison counters',
                    default => null,
                };
                if ($reason !== null && $this->cantLose($player->seat)) {
                    // A draw from an empty library counts only until the next check (rule 704.5b).
                    $player->drewFromEmpty = false;
                } elseif ($reason !== null && $this->insteadOfDefeat($player->seat)) {
                    $changed = true;
                } elseif ($reason !== null) {
                    $this->lose($player, $reason);
                    $changed = true;
                }
            }

            $toGraveyard = [];
            $legends = [];
            $roles = [];
            $worlds = [];
            $this->finishDungeons();
            // Nothing leaves the battlefield or changes its text during this look, except in moveTo().
            $this->bonusSources = $this->bonusSources();
            foreach ($this->battlefield as $id) {
                $object = $this->objects[$id];
                $card = $object->definition();

                // +1/+1 and -1/-1 counters cancel out (rule 704.5q / 704.5r).
                $both = min($object->counter('+1/+1'), $object->counter('-1/-1'));
                if ($both > 0) {
                    $this->takeOff($object, '+1/+1', $both);
                    $this->takeOff($object, '-1/-1', $both);
                    $changed = true;
                }
                $this->bonuses = [];

                if ($this->isCreature($object)) {
                    $toughness = $this->toughness($object);
                    if ($toughness <= 0) {
                        $toGraveyard[$id] = "{$object->name()} has 0 toughness";
                    } elseif (($object->damage >= $this->diesOf($object) || $object->deathtouched) && ! $this->hasKeyword($object, 'indestructible')) {
                        if ($this->regenerate($object) || $this->umbraArmor($object)) {
                            $this->bonuses = null;
                            $changed = true;
                        } else {
                            $toGraveyard[$id] = "{$object->name()} dies";
                        }
                    }
                }
                if ($card->isPlaneswalker() && $object->counter('loyalty') <= 0 && ! $this->isAmong('loyal on', $object)) {
                    $toGraveyard[$id] = "{$object->name()} has no loyalty left";
                }
                if ($card->isBattle() && ($lost = $this->battleLost($object)) !== null) {
                    $toGraveyard[$id] = $lost;
                }
                // A Saga is sacrificed once its last chapter has resolved (rule 714.4).
                if (($last = $this->keywordAmount($object, 'saga')) > 0 && $object->counter('lore') >= $last && ! $this->waitsOn($object)) {
                    $toGraveyard[$id] = "{$object->name()} is sacrificed after its last chapter";
                }
                // An Aura on a player stays while that player is in the game, and the game ends when either one leaves.
                if ($card->isAura() && $object->enchantedPlayer === null) {
                    $host = $object->attachedTo === null ? null : ($this->objects[$object->attachedTo] ?? null);
                    if ($host === null || $host->zone !== GameObject::BATTLEFIELD || ! $this->matchesKind($host, $card->aura['enchant'] ?? 'permanent', $object->controller, $object) || $this->shedBy($host, $object)) {
                        $toGraveyard[$id] = "{$object->name()} is not attached to anything";
                    }
                }
                // Equipment attached to something that is not a creature becomes unattached (rule 704.5n).
                // So does one that has become a creature, or that is no longer an Equipment (rules 301.5c and 704.5p).
                // A Fortification is attached to a land in the same way (rule 301.6).
                if (($card->isEquipment() || $object->printed()->isEquipment() || $object->printed()->isFortification()) && $object->attachedTo !== null) {
                    $host = $this->objects[$object->attachedTo] ?? null;
                    $worn = $host !== null && ($card->isEquipment() && $this->isCreature($host) || $card->isFortification() && $host->definition()->isLand());
                    if ($host === null || ! $worn || $this->isCreature($object) || $host->zone !== GameObject::BATTLEFIELD || $this->shedBy($host, $object)) {
                        $object->attachedTo = null;
                        $this->nowUnattached($object, $host);
                        $changed = true;
                    }
                }
                if ($card->isLegendary() && ! $this->isAmong('no legend rule', $object)) {
                    $legends[$object->controller.':'.$card->name][] = $id;
                }
                if (in_array('World', $card->supertypes, true)) {
                    $worlds[] = $id;
                }
                if (in_array('Role', $card->subtypes, true) && $object->attachedTo !== null) {
                    $roles[$object->controller.':'.$object->attachedTo][] = $id;
                }
            }
            $this->bonusSources = $this->bonuses = null;
            // The Role rule (704.5y): of one player's Roles on a permanent, the newest one by timestamp stays.
            foreach ($roles as $ids) {
                if (count($ids) <= 1) {
                    continue;
                }
                $keep = $ids[0];
                $keepTs = $this->objectTimestamp($keep);
                foreach ($ids as $id) {
                    $ts = $this->objectTimestamp($id);
                    if ($ts > $keepTs || ($ts === $keepTs && $id > $keep)) {
                        $keep = $id;
                        $keepTs = $ts;
                    }
                }
                foreach ($ids as $id) {
                    if ($id !== $keep) {
                        $toGraveyard[$id] = "{$this->objects[$id]->name()} makes way for a newer Role";
                    }
                }
            }
            // The world rule (704.5k): if two or more World permanents are on the battlefield,
            // keep only the one with the latest timestamp; if tied for latest, all go to graveyards.
            if (count($worlds) > 1) {
                $maxTs = max(array_map(fn (int $id) => $this->objectTimestamp($id), $worlds));
                $newest = array_values(array_filter($worlds, fn (int $id) => $this->objectTimestamp($id) === $maxTs));
                $drop = count($newest) === 1 ? array_diff($worlds, $newest) : $worlds;
                foreach ($drop as $id) {
                    $toGraveyard[$id] = "{$this->objects[$id]->name()} goes to the graveyard under the world rule";
                }
            }
            // The legend rule (704.5j): interactive controller choice in strict CR mode; newest stays in classic mode.
            foreach ($legends as $key => $ids) {
                if (count($ids) > 1 && $this->isStrictCr()) {
                    $controllerSeat = $this->objects[$ids[0]]->controller;
                    $this->pendingChoice = [
                        'type'  => 'legend_rule',
                        'id'    => $this->nextChoiceId++,
                        'seat'  => $controllerSeat,
                        'name'  => $this->objects[$ids[0]]->name(),
                        'ids'   => array_values($ids),
                    ];

                    return;
                }
                foreach (array_slice($ids, 0, -1) as $id) {
                    $toGraveyard[$id] = "{$this->objects[$id]->name()} goes to the graveyard under the legend rule";
                }
            }

            if ($toGraveyard !== []) {
                $this->withDeathObservers(array_map(fn (int $id) => $this->objects[$id], array_keys($toGraveyard)), function (GameObject $object) use ($toGraveyard): void {
                    $this->log("{$toGraveyard[$object->id]}.", null, '†'.$object->name());
                    $this->moveTo($object, GameObject::GRAVEYARD);
                });
                $changed = true;
            }

            // A commander put into a graveyard or exile may return to the command zone (rule 903.9a).
            foreach ($this->commanders as $id => $casts) {
                $object = $this->objects[$id];
                if (in_array($object->zone, [GameObject::GRAVEYARD, GameObject::EXILE], true)) {
                    if ($this->isStrictCr()) {
                        if (($this->commanderDeclined[$id] ?? -1) !== $object->incarnation) {
                            $this->pendingChoice = [
                                'type'        => 'commander_return',
                                'id'          => $this->nextChoiceId++,
                                'seat'        => $object->owner,
                                'object'      => $id,
                                'label'       => $object->name(),
                                'cr'          => '903.9a',
                                'destination' => $object->zone,
                                'options'     => ['command', 'stay'],
                            ];

                            return;
                        }
                        continue;
                    }
                    $this->moveTo($object, GameObject::COMMAND);
                    $this->log("{$object->name()} returns to the command zone.");
                    $changed = true;
                }
            }

            if (! $changed) {
                break;
            }
        }

        $alive = array_filter($this->players, fn (GamePlayer $player) => ! $player->lost);
        if (count($alive) <= 1 && $this->stage !== self::OVER) {
            // CR 708.9: At the end of the game, reveal all face-down permanents.
            foreach ($this->battlefield as $id) {
                $permanent = $this->objects[$id];
                if ($permanent->faceDown && ! $permanent->printed()->isToken()) {
                    $this->log("At game end, face-down permanent is revealed as {$permanent->printed()->name}.");
                }
            }
            $this->stage = self::OVER;
            $this->priority = null;
            $this->winner = $alive === [] ? null : array_key_first($alive);
            $this->log($this->winner === null ? 'The game is a draw.' : "{$this->players[$this->winner]->name} wins the game!");
            $this->emit(GameEvent::GAME_OVER, ['winner' => $this->winner]);
            $this->recordPosition();
        }
    }

    /** Whether something keeps a player from losing the game for any reason but conceding (rule 104.3). */
    private function cantLose(int $seat): bool
    {
        foreach ($this->rulers() as $permanent) {
            if (in_array($permanent->controller === $seat ? "you can't lose the game" : "your opponents can't lose the game", $this->keywords($permanent), true)) {
                return true;
            }
        }

        return false;
    }

    private function lose(GamePlayer $player, string $reason): void
    {
        $player->lost = true;
        $player->lossReason = $reason;
        $this->log("{$player->name} {$reason} and loses the game.", $player->seat, $reason === 'concedes' ? 'resign' : null);
        $this->tell('did:lost', $player->seat);
    }

    /**
     * Concedes (rule 104.3a). Allowed at any time, even before the game starts.
     *
     * @param int $seat
     *
     * @return void
     */
    public function concede(int $seat): void
    {
        if ($this->stage === self::OVER) {
            throw new GameException('The game is already over.');
        }
        $this->lose($this->players[$seat], 'concedes');
        $this->checkStateBasedActions();
    }

    /**
     * Ends the game as a draw from outside it, as when a tournament round
     * runs out of time (rule 104.4b). A game already over is left as it is.
     *
     * @param string $reason For the log.
     *
     * @return void
     */
    public function endInDraw(string $reason): void
    {
        if ($this->stage === self::OVER) {
            return;
        }
        $this->stage = self::OVER;
        $this->priority = null;
        $this->winner = null;
        $this->log("{$reason} The game is a draw.");
        $this->emit(GameEvent::GAME_OVER, ['winner' => null, 'reason' => $reason]);
        $this->recordPosition();
    }

    // ----------------------------------------------------------------------
    // Characteristics
    // ----------------------------------------------------------------------

    /**
     * A player's permanents, or everyone's.
     *
     * @param int|null $controller
     *
     * @return GameObject[]
     */
    public function permanents(?int $controller = null): array
    {
        $objects = array_map(fn (int $id) => $this->objects[$id], $this->battlefield);

        return $controller === null ? $objects : array_values(array_filter($objects, fn (GameObject $object) => $object->controller === $controller));
    }

    /**
     * What sees an event as it happens: permanents, and the cards in graveyards
     * with an ability that works from there; see {@see InGraveyardText}.
     *
     * @param int|null $controller
     * @param int|null $except     A card that has only just been put there.
     *
     * @return GameObject[]
     */
    private function watchers(?int $controller = null, ?int $except = null): array
    {
        $watchers = $this->rulers($controller);
        foreach ($controller === null ? $this->players : [$this->players[$controller]] as $player) {
            foreach ($player->graveyard as $id) {
                if ($id !== $except && $this->objects[$id]->printed()->watchesThere()) {
                    $watchers[] = $this->objects[$id];
                }
            }
        }

        foreach ($this->exile as $id) {
            if (in_array($controller, [null, $this->objects[$id]->owner], true) && self::isFaceUp($this->objects[$id]) && $this->objects[$id]->printed()->watchesThere()) {
                $watchers[] = $this->objects[$id];
            }
        }

        return $watchers;
    }

    /**
     * Whether it is a creature: by its card, or a Vehicle crewed this turn.
     *
     * @param GameObject $object
     *
     * @return bool
     */
    /**
     * A player's devotion to colors (rule 700.5): the mana symbols of those
     * colors among the mana costs of permanents they control.
     *
     * @param int      $seat
     * @param string[] $colors
     *
     * @return int
     */
    public function devotion(int $seat, array $colors): int
    {
        $count = 0;
        foreach ($this->permanents($seat) as $permanent) {
            // Altar of the Pantheon. Its card is asked, since what a permanent has can depend on a devotion.
            $count += (int) in_array('devoted', $permanent->definition()->keywords, true);
            if ($permanent->faceDown) {
                continue;
            }
            $count += self::symbolsOf($permanent, $colors);
        }

        return $count;
    }

    /**
     * How many mana symbols of some colors there are in the mana cost of an object.
     *
     * @param GameObject $object
     * @param string[]   $colors
     *
     * @return int
     */
    private static function symbolsOf(GameObject $object, array $colors): int
    {
        preg_match_all('/\{([^}]+)\}/', (string) ($object->definition()->card['manaCost'] ?? ''), $symbols);

        return count(array_filter($symbols[1], fn (string $symbol) => array_intersect(str_split($symbol), $colors) !== []));
    }

    /** Whether it is an Equipment that may be attached though it is a creature. */
    private function reconfigures(GameObject $object): bool
    {
        return $object->definition()->isEquipment() && preg_match('/^Reconfigure /m', $object->definition()->text) === 1;
    }

    public function isCreature(GameObject $object): bool
    {
        if ($object->zone === GameObject::BATTLEFIELD && ! $this->evaluatingLayers && GameLayerBridge::hasLayerDependencyCard($this)) {
            $this->evaluatingLayers = true;
            try {
                $layers = $this->evaluateLayers();
                if (isset($layers[$object->id])) {
                    return $layers[$object->id]->isCreature();
                }
            } finally {
                $this->evaluatingLayers = false;
            }
        }
        // Impending: not a creature while it has a time counter (rule 702.176a).
        if ($object->alt === 'impending' && $object->zone === GameObject::BATTLEFIELD && $object->counter('time') > 0) {
            return false;
        }
        // A bestowed Aura is not a creature while it is attached (rule 702.103b).
        if ($object->bestowed && $object->attachedTo !== null) {
            return false;
        }
        // An attached Equipment creature, by reconfigure, is not a creature (rule 702.151b).
        if ($object->attachedTo !== null && $this->reconfigures($object)) {
            return false;
        }
        // A Spacecraft with a power and toughness is an artifact creature at its last station threshold.
        $bands = $object->definition()->stationBands;
        if ($bands !== [] && $object->definition()->power !== null && $object->zone === GameObject::BATTLEFIELD && $object->counter('charge') >= max(array_column($bands, 'min'))) {
            return true;
        }
        // A Theros god: not a creature below its devotion (rule 700.5).
        foreach ($object->definition()->keywords as $keyword) {
            if ($object->zone === GameObject::BATTLEFIELD && preg_match('/^devotion ([WUBRG]+) (\d+)$/', $keyword, $m) && $this->devotion($object->controller, str_split($m[1])) < (int) $m[2]) {
                return false;
            }
        }
        if ($object->definition()->isCreature() || $object->awakened) {
            return true;
        }
        foreach ($object->untilEndOfTurn as $effect) {
            if ($effect['creature'] ?? false) {
                return true;
            }
        }

        return false;
    }

    /**
     * A level up creature's band for its level counters, if it has one.
     *
     * @param GameObject $object
     *
     * @return array{min: int, max: int|null, power: int|null, toughness: int|null, keywords: string[]}|null
     */
    private function levelBand(GameObject $object): ?array
    {
        $card = $object->definition();

        return $card->levels === [] ? null : $card->levelBand($object->counter('level'));
    }

    /** Remove a permanent from combat while preserving surviving block relations. */
    private function removeFromCombat(GameObject $object): void
    {
        $id = $object->id;
        if (! isset($this->attackers[$id]) && ! isset($this->blockers[$id])) {
            return;
        }
        unset($this->attackers[$id], $this->blockers[$id], $this->extraBlocks[$id], $this->blocked[$id], $this->struckFirst[$id]);
        foreach ($this->blockers as $blocker => $attacker) {
            $remaining = array_values(array_filter([$attacker, ...($this->extraBlocks[$blocker] ?? [])], fn (int $target) => $target !== $id));
            if ($remaining === []) {
                unset($this->blockers[$blocker], $this->extraBlocks[$blocker]);
                continue;
            }
            $this->blockers[$blocker] = array_shift($remaining);
            if ($remaining === []) {
                unset($this->extraBlocks[$blocker]);
            } else {
                $this->extraBlocks[$blocker] = $remaining;
            }
        }
    }

    /**
     * Speed (rule 702.179): it becomes 1 when a permanent with "Start your
     * engines!" is yours, then goes up by one, to at most 4, the first time
     * in each of your turns that an opponent loses life.
     *
     * @return void
     */
    private function updateSpeed(): void
    {
        foreach ($this->players as $seat => $player) {
            if ($player->speed === 0 && array_filter($this->permanents($seat), fn (GameObject $o) => in_array('start your engines', $o->definition()->keywords, true)) !== []) {
                $player->speed = 1;
                $this->log("{$player->name}'s speed is 1.");
            }
        }
        $player = $this->players[$this->active] ?? null;
        if ($player === null || $player->speed === 0 || $player->speed >= 4 || $player->speedTurn === $this->turn) {
            return;
        }
        foreach ($this->players as $seat => $opponent) {
            if ($seat !== $this->active && $opponent->life < $opponent->lifeMark) {
                $player->speed++;
                $player->speedTurn = $this->turn;
                $this->log("{$player->name}'s speed is {$player->speed}".($player->speed === 4 ? ' (max speed)' : '').'.');

                return;
            }
        }
    }

    /**
     * What a permanent's `Max speed — CARDNAME gets …/has …` gives it now.
     *
     * @param  GameObject  $object
     * @return array{power: int, toughness: int, keywords: string[]}|null
     */
    private function maxSpeedBonus(GameObject $object): ?array
    {
        $bonus = $object->definition()->maxSpeed;

        return $bonus !== null && $object->zone === GameObject::BATTLEFIELD && $this->players[$object->controller]->speed >= 4 ? $bonus : null;
    }

    /**
     * Whether a permanent has an ability yet: a Class at its level, a Case that is solved, a
     * Spacecraft with enough charge counters.
     *
     * @param GameObject $object
     * @param array      $ability
     *
     * @return bool
     */
    private function gained(GameObject $object, array $ability): bool
    {
        return ($ability['classLevel'] ?? 1) <= $this->classLevel($object) && ($ability['charge'] ?? 0) <= $object->counter('charge')
            && (! ($ability['unsolved'] ?? false) || $this->classLevel($object) === 1)
            && (! isset($ability['band']) || $object->counter('level') >= $ability['band'][0] && $object->counter('level') <= ($ability['band'][1] ?? PHP_INT_MAX))
            && (! ($ability['maxSpeed'] ?? false) || $this->players[$object->controller]->speed >= 4);
    }

    /**
     * The creature tapped to station a Spacecraft: the other untapped
     * creature with the most power that could not attack this turn, or else
     * the one with the most power.
     *
     * @param GameObject $spacecraft
     *
     * @return GameObject|null
     */
    private function stationCrew(GameObject $spacecraft): ?GameObject
    {
        $crew = array_values(array_filter($this->permanents($spacecraft->controller), fn (GameObject $o) => $o->id !== $spacecraft->id && $this->isCreature($o) && ! $o->tapped && $this->stationPower($o) > 0));
        usort($crew, fn (GameObject $a, GameObject $b) => [$b->sick && ! $this->hasKeyword($b, 'haste'), $this->stationPower($b)] <=> [$a->sick && ! $this->hasKeyword($a, 'haste'), $this->stationPower($a)]);

        return $this->chosen($spacecraft->controller, $crew, 1, 'tap')[0] ?? null;
    }

    /** What a creature counts for as it stations something: its power, unless something says its toughness. */
    private function stationPower(GameObject $crew): int
    {
        return $this->isAmong('stations by toughness', $crew) ? $this->toughness($crew) : $this->power($crew);
    }

    /** Whether an exhaust ability may be activated once more, as Elvish Refueler has it. */
    private function exhaustsAgain(int $seat, array $ability): bool
    {
        return ($ability['exhaust'] ?? false) && $this->active === $seat && $this->timesHappened('exhausted', 'you', '{any}', null, $seat) === 0 && $this->isRuled('exhausts again', $seat);
    }

    /**
     * A Class's level (rule 716.3): 1 until it gains another. A Case is at the second once it is solved (rule 719).
     *
     * @param GameObject $object
     *
     * @return int
     */
    private function classLevel(GameObject $object): int
    {
        return max(1, $object->counter('class'));
    }

    /**
     * What an Aura, Equipment or bestowed Aura gives the permanent it is attached to.
     *
     * @param GameObject $attached
     *
     * @return array{power: int, toughness: int, keywords: string[]}|null
     */
    private function bonusOf(GameObject $attached): ?array
    {
        return $attached->bestowed ? $attached->definition()->bestow : $attached->definition()->attachmentBonus();
    }

    /**
     * `Equipped creature gets +1/+1 for each creature you control.`: counted for the Equipment's or Aura's controller.
     *
     * @param GameObject $attached
     *
     * @return array{0: int, 1: int}
     */
    private function attachedPer(GameObject $attached): array
    {
        $bonus = $this->bonusOf($attached);
        if (! isset($bonus['per'])) {
            return [0, 0];
        }
        $n = $this->quantity($bonus['per'], $attached, $attached->controller);

        return [$bonus['perPower'] * $n, $bonus['perToughness'] * $n];
    }

    /**
     * `Whenever equipped (enchanted) creature attacks, …`: each Equipment and Aura on it sees the event, with the creature as context.
     *
     * @param int    $creature
     * @param string $event
     *
     * @return void
     */
    private function attachedTrigger(int $creature, string $event): void
    {
        foreach ($this->permanents() as $attached) {
            if ($attached->attachedTo === $creature) {
                $this->trigger($attached, $event, $attached->controller, null, $creature);
            }
        }
    }

    /**
     * The Auras and Equipment attached to a permanent.
     *
     * @param GameObject $object
     *
     * @return GameObject[]
     */
    public function attachments(GameObject $object): array
    {
        $attachments = [];
        foreach ($this->battlefield as $id) {
            if ($this->objects[$id]->attachedTo === $object->id && $this->bonusOf($this->objects[$id]) !== null) {
                $attachments[] = $this->objects[$id];
            }
        }

        return $attachments;
    }

    /**
     * `Its power and toughness are each equal to the number of lands you control.`
     *
     * @param GameObject $object
     * @param string     $stat   `power` or `toughness`.
     *
     * @return int|null
     */
    /**
     * Prototype (rule 702.160): the smaller power and toughness when cast for its prototype cost.
     *
     * @param GameObject $object
     *
     * @return array{0: int, 1: int}|array{}
     */
    private function prototype(GameObject $object): array
    {
        if ($object->alt !== 'prototype') {
            return [];
        }
        foreach ($object->definition()->keywords as $keyword) {
            if (preg_match('/^prototype (\d+)\/(\d+)$/', $keyword, $m)) {
                return [(int) $m[1], (int) $m[2]];
            }
        }

        return [];
    }

    /**
     * `CARDNAME gets +1/+1 for each artifact you control.`
     *
     * @param GameObject $object
     *
     * @return array{0: int, 1: int}
     */
    private function scaling(GameObject $object): array
    {
        $bonus = [0, 0];
        if ($object->zone !== GameObject::BATTLEFIELD) {
            return $bonus;
        }
        foreach ($object->definition()->keywords as $keyword) {
            if (preg_match('/^gets ([+-]\d+)\/([+-]\d+) for each (.+)$/', $keyword, $m)) {
                $n = match (true) {
                    str_starts_with($m[3], 'attached:') => count(array_filter($this->attachments($object), fn (GameObject $o) => array_intersect(explode('|', substr($m[3], 9)), $o->definition()->subtypes) !== [])),
                    // `… for each card in your hand.` / `… for each creature card in your graveyard.`
                    $m[3] === 'hand' || str_starts_with($m[3], 'gy:') => $this->perCount($object->controller, $m[3], $object),
                    // Counts that came before {@see Quantities}.
                    (bool) preg_match('/^(?:other )?(?:countered )?(?:creature|artifact|land|enchantment|sub:.+)$/', $m[3]) => $this->countYours($object->controller, $m[3], $object),
                    default => $this->quantity($m[3], $object, $object->controller),
                };
                $bonus = [$bonus[0] + (int) $m[1] * $n, $bonus[1] + (int) $m[2] * $n];
            }
        }

        return $bonus;
    }

    /**
     * How many of a kind of permanent a player controls, for `for each artifact you control` and the like.
     *
     * @param int             $seat
     * @param string          $kind   artifact, creature, other creature, land or enchantment.
     * @param GameObject|null $source Left out of `other creature`.
     *
     * @return int
     */
    /**
     * The count behind a `for each …` multiplier (see TextParser::sentenceEffects()).
     */
    private function perCount(int $seat, string $per, ?GameObject $source): int
    {
        return match (true) {
            $per === 'hand' => count($this->players[$seat]->hand),
            $per === 'opponents' => count($this->players) - 1,
            $per === 'attacking' => count($this->attackers),
            // `for each creature that died this turn`.
            $per === 'died' => $this->diedTurn === $this->turn ? $this->died : 0,
            $per === 'gy:card' => count($this->players[$seat]->graveyard),
            // `for each Aura attached to it`: the Auras (or Equipment) on the creature this is attached to.
            str_starts_with($per, 'attached:') => ($host = $this->objects[$source?->attachedTo ?? -1] ?? null) === null ? 0
                : count(array_filter($this->attachments($host), fn (GameObject $o) => array_intersect(explode('|', substr($per, 9)), $o->definition()->subtypes) !== [])),
            str_starts_with($per, 'gy:{') => count(array_filter($this->players[$seat]->graveyard, fn (int $id) => Selector::fits(Selector::described(substr($per, 3)) ?? '', fn (string $term) => Selector::cardTerm($this->objects[$id]->definition(), $term)))),
            str_starts_with($per, 'gy:') => count(array_filter($this->players[$seat]->graveyard, fn (int $id) => $this->objects[$id]->definition()->is(ucfirst(substr($per, 3))))),
            default => $this->countYours($seat, substr($per, 6), $source),
        };
    }

    /**
     * How many of a player's permanents are of a kind.
     *
     * @param int             $seat
     * @param string          $kind   See {@see Selector::group()}.
     * @param GameObject|null $source What `other` leaves out.
     *
     * @return int
     */
    private function countYours(int $seat, string $kind, ?GameObject $source = null): int
    {
        $selector = Selector::group($kind);

        return count(array_filter($this->permanents($seat), fn (GameObject $o) => $this->selects($o, $selector, $seat, $source)));
    }

    /**
     * The size of a player's party (rule 700.8): up to one each of Cleric, Rogue, Warrior and Wizard among their creatures.
     *
     * @param int $seat
     *
     * @return int
     */
    public function partySize(int $seat): int
    {
        $roles = ['Cleric', 'Rogue', 'Warrior', 'Wizard'];
        $creatures = array_map(fn (GameObject $o) => array_values(array_intersect($roles, $this->hasKeyword($o, 'changeling') ? $roles : $o->definition()->subtypes)), array_values(array_filter($this->permanents($seat), fn (GameObject $o) => $this->isCreature($o))));
        $best = 0;
        // Try every assignment of creatures to roles; parties are at most four.
        $assign = function (int $i, array $used) use (&$assign, &$best, $creatures): void {
            $best = max($best, count($used));
            if ($best === 4 || $i >= count($creatures)) {
                return;
            }
            $assign($i + 1, $used);
            foreach ($creatures[$i] as $role) {
                if (! isset($used[$role])) {
                    $assign($i + 1, $used + [$role => true]);
                }
            }
        };
        $assign(0, []);

        return $best;
    }

    private function counted(GameObject $object, string $stat): ?int
    {
        $counts = $object->definition()->countsAs;
        if ($counts === null || ! $counts[$stat] || $object->zone !== GameObject::BATTLEFIELD) {
            return null;
        }
        $counts['of'] = $stat === 'toughness' ? $counts['toughnessOf'] ?? $counts['of'] : $counts['of'];
        if (preg_match('/:\{| |^(?:domain|party|life|gained|speed)$/', $counts['of']) && $counts['of'] !== 'creature cards in graveyard') {
            return $this->quantity($counts['of'], $object, $object->controller) + ($stat === 'toughness' ? $counts['more'] ?? 0 : 0);
        }
        $player = $this->players[$object->controller];
        switch ($counts['of']) {
            case 'hand':
                return count($player->hand);
            case 'graveyard':
                return count($player->graveyard);
            case 'creature cards in graveyard':
                return count(array_filter($player->graveyard, fn (int $id) => $this->objects[$id]->definition()->is('Creature')));
        }

        return count(array_filter($this->permanents($object->controller), fn (GameObject $o) => match ($counts['of']) {
            'lands' => $o->definition()->isLand(),
            'creatures' => $this->isCreature($o),
            'artifacts' => $o->definition()->is('Artifact'),
            'enchantments' => $o->definition()->is('Enchantment'),
            default => in_array(ucfirst(rtrim($counts['of'], 's')), $o->definition()->subtypes, true) || ($counts['of'] === 'plains' && in_array('Plains', $o->definition()->subtypes, true)),
        }));
    }

    /**
     * The base power and toughness its newest Aura that sets them gives it (rule 613.4b).
     *
     * @param GameObject $object
     *
     * @return array{0: int, 1: int}|null
     */
    private function baseFromAuras(GameObject $object): ?array
    {
        $base = null;
        foreach ($this->attachments($object) as $attached) {
            $base = $this->bonusOf($attached)['base'] ?? $base;
        }

        return $base;
    }

    public function power(GameObject $object): int
    {
        if ($object->zone === GameObject::BATTLEFIELD && ! $this->evaluatingLayers && GameLayerBridge::hasLayerDependencyCard($this)) {
            $this->evaluatingLayers = true;
            try {
                $layers = $this->evaluateLayers();
                if (isset($layers[$object->id]) && $layers[$object->id]->power !== null) {
                    return $layers[$object->id]->power;
                }
            } finally {
                $this->evaluatingLayers = false;
            }
        }

        return $this->isSwitched($object) ? $this->ownToughness($object) : $this->ownPower($object);
    }

    public function toughness(GameObject $object): int
    {
        if ($object->zone === GameObject::BATTLEFIELD && ! $this->evaluatingLayers && GameLayerBridge::hasLayerDependencyCard($this)) {
            $this->evaluatingLayers = true;
            try {
                $layers = $this->evaluateLayers();
                if (isset($layers[$object->id]) && $layers[$object->id]->toughness !== null) {
                    return $layers[$object->id]->toughness;
                }
            } finally {
                $this->evaluatingLayers = false;
            }
        }

        return $this->isSwitched($object) ? $this->ownPower($object) : $this->ownToughness($object);
    }

    /**
     * Current card types of `$object`, consulting {@see GameLayerBridge} when
     * CR 613 Layer 4 dependency cards are active on the battlefield.
     *
     * @return string[]
     */
    public function types(GameObject $object): array
    {
        if ($object->zone === GameObject::BATTLEFIELD && ! $this->evaluatingLayers && GameLayerBridge::hasLayerDependencyCard($this)) {
            $this->evaluatingLayers = true;
            try {
                $layers = $this->evaluateLayers();
                if (isset($layers[$object->id])) {
                    return $layers[$object->id]->types;
                }
            } finally {
                $this->evaluatingLayers = false;
            }
        }
        $types = $object->definition()->types;
        if ($this->isCreature($object) && ! in_array('Creature', $types, true)) {
            $types[] = 'Creature';
        }

        return $types;
    }

    /**
     * Current subtypes of `$object`, consulting {@see GameLayerBridge} when
     * CR 613 Layer 4 dependency cards (e.g. Blood Moon, Urborg, Dryad) are active.
     *
     * @return string[]
     */
    public function subtypes(GameObject $object): array
    {
        if ($object->zone === GameObject::BATTLEFIELD && ! $this->evaluatingLayers && GameLayerBridge::hasLayerDependencyCard($this)) {
            $this->evaluatingLayers = true;
            try {
                $layers = $this->evaluateLayers();
                if (isset($layers[$object->id])) {
                    return $layers[$object->id]->subtypes;
                }
            } finally {
                $this->evaluatingLayers = false;
            }
        }

        return $object->definition()->subtypes;
    }

    /** Whether its power and toughness are switched, after everything else is counted (rule 613.4d): twice is not at all. */
    private function isSwitched(GameObject $object): bool
    {
        $times = 0;
        foreach ($object->untilEndOfTurn as $effect) {
            $times += (int) in_array(self::SWITCHED, $effect['keywords'], true);
        }

        return $times % 2 === 1;
    }

    /** What the counters on an object add to its power (1) or toughness (2). */
    private static function fromCounters(GameObject $object, int $which): int
    {
        $sum = 0;
        foreach ($object->counters as $kind => $n) {
            $sum += preg_match('/^([+-]\d)\/([+-]\d)$/', (string) $kind, $m) ? (int) $m[$which] * $n : 0;
        }

        return $sum;
    }

    /** Its power, whether or not that is switched with its toughness. */
    private function ownPower(GameObject $object): int
    {
        $power = $this->basePower($object);
        $power += self::fromCounters($object, 1);
        $power += $this->maxSpeedBonus($object)['power'] ?? 0;
        $power += $this->scaling($object)[0];
        foreach ($this->attachments($object) as $attached) {
            $power += $this->bonusOf($attached)['power'] + $this->attachedPer($attached)[0];
        }
        foreach ($object->untilEndOfTurn as $effect) {
            $power += $effect['power'];
        }
        foreach ($this->anthems($object) as $anthem) {
            $power += $anthem['power'];
        }

        return $power;
    }

    /**
     * Resolves Layer 7b base power (`$slot = 0`) or toughness (`$slot = 1`)
     * strictly in CR 613.7 timestamp order across attached Auras and temporary
     * `untilEndOfTurn` base-P/T setting effects.
     */
    private function latestBasePt(GameObject $object, int $slot, int $default): int
    {
        $best = $default;
        $bestTs = -1;
        foreach ($this->attachments($object) as $attached) {
            $val = $this->bonusOf($attached)['base'][$slot] ?? null;
            if ($val !== null) {
                $ts = $this->objectTimestamp($attached->id);
                if ($ts >= $bestTs) {
                    $best = (int) $val;
                    $bestTs = $ts;
                }
            }
        }
        $objTs = $this->objectTimestamp($object->id);
        foreach ($object->untilEndOfTurn as $uIdx => $effect) {
            $val = $effect['base'][$slot] ?? null;
            if ($val !== null) {
                $ts = (int) ($effect['ts'] ?? ($objTs + 100000 + $uIdx));
                if ($ts >= $bestTs) {
                    $best = (int) $val;
                    $bestTs = $ts;
                }
            }
        }

        return $best;
    }

    /** Its power before counters and bonuses: as printed, or as an effect has set it. */
    private function basePower(GameObject $object): int
    {
        $power = $object->base()[0] ?? $this->levelBand($object)['power'] ?? $this->counted($object, 'power') ?? $this->prototype($object)[0] ?? $object->definition()->power ?? 0;

        return $this->latestBasePt($object, 0, $power);
    }

    /** Its toughness, whether or not that is switched with its power. */
    private function ownToughness(GameObject $object): int
    {
        $toughness = $this->baseToughness($object);
        $toughness += self::fromCounters($object, 2);
        $toughness += $this->maxSpeedBonus($object)['toughness'] ?? 0;
        $toughness += $this->scaling($object)[1];
        foreach ($this->attachments($object) as $attached) {
            $toughness += $this->bonusOf($attached)['toughness'] + $this->attachedPer($attached)[1];
        }
        foreach ($object->untilEndOfTurn as $effect) {
            $toughness += $effect['toughness'];
        }
        foreach ($this->anthems($object) as $anthem) {
            $toughness += $anthem['toughness'];
        }

        return $toughness;
    }

    /** Its toughness before counters and bonuses. */
    private function baseToughness(GameObject $object): int
    {
        $toughness = $object->base()[1] ?? $this->levelBand($object)['toughness'] ?? $this->counted($object, 'toughness') ?? $this->prototype($object)[1] ?? $object->definition()->toughness ?? 0;

        return $this->latestBasePt($object, 1, $toughness);
    }

    /**
     * Its keywords: printed, from its level, from Auras and Equipment, and
     * until end of turn; with the {@see CardDefinition::RESTRICTIONS} on it.
     *
     * @param GameObject $object
     *
     * @return string[]
     */
    public function keywords(GameObject $object): array
    {
        if ($object->losesAbilities()) {
            return $this->keywordsLeft($object);
        }
        $keywords = $object->definition()->keywords;
        if ($object->zone === GameObject::BATTLEFIELD) {
            array_push($keywords, ...($this->levelBand($object)['keywords'] ?? []));
            array_push($keywords, ...($this->maxSpeedBonus($object)['keywords'] ?? []));
            if ($this->active === $object->controller) {
                array_push($keywords, ...$object->definition()->yourTurnKeywords);
            }
            if ($object->awakened || $object->alt === 'dash' || $object->alt === 'blitz' || ($object->alt === 'suspend' && $this->isCreature($object))) {
                $keywords[] = 'haste';
            }
            foreach ($object->definition()->stationBands as $band) {
                if ($object->counter('charge') >= $band['min']) {
                    array_push($keywords, ...$band['keywords']);
                }
            }
            // Keyword counters (rule 122.1b).
            foreach (array_keys(array_filter($object->counters)) as $counter) {
                if (in_array($counter, self::KEYWORD_COUNTERS, true)) {
                    $keywords[] = $counter;
                }
            }
            $own = count($keywords);
            foreach ($this->attachments($object) as $attached) {
                array_push($keywords, ...$this->attachedKeywords($object, $attached));
            }
            foreach ($object->untilEndOfTurn as $effect) {
                array_push($keywords, ...$effect['keywords']);
            }
            if ($object->goadedBy !== null) {
                $keywords[] = 'attacks each combat if able';
            }
            if ($object->suspected) {
                array_push($keywords, 'menace', "can't block");
            }
            $all = array_merge(...array_column($this->anthems($object), 'keywords'));
            // What is always so comes before what was attached or done to it since.
            $keywords = preg_grep('/^(?:'.TextParser::LOSES.'|'.TextParser::NEVER_HAS.')/', [...$keywords, ...$all]) === [] ? [...$keywords, ...$all]
                : self::withoutLost([...array_slice($keywords, 0, $own), ...$all, ...array_slice($keywords, $own)]);
        } elseif ($object->zone === GameObject::COMMAND) {
            // An emblem that says `Your opponents can't cast noncreature spells.`
            array_push($keywords, ...array_merge(...array_column($this->anthems($object), 'keywords')));
        }

        return array_values(array_unique($keywords));
    }

    /**
     * Soulbond (rule 702.95): as a creature enters, a soulbond creature and
     * another unpaired creature its controller controls pair up; its
     * controller always chooses to.
     *
     * @param GameObject $entered
     *
     * @return void
     */
    private function soulbond(GameObject $entered): void
    {
        if (! $this->isCreature($entered)) {
            return;
        }
        $unpaired = array_values(array_filter($this->permanents($entered->controller), fn (GameObject $o) => $o->id !== $entered->id && $this->isCreature($o) && $this->partner($o) === null));
        $candidates = in_array('soulbond', $entered->definition()->keywords, true)
            ? $unpaired
            : array_values(array_filter($unpaired, fn (GameObject $o) => in_array('soulbond', $o->definition()->keywords, true)));
        if ($this->isStrictCr() && $candidates !== []) {
            $this->pendingChoice = [
                'type'   => 'soulbond_pair',
                'id'     => $this->nextChoiceId++,
                'seat'   => $entered->controller,
                'object' => $entered->id,
                'label'  => $entered->name(),
                'cards'  => array_map(fn (GameObject $o) => $o->id, $candidates),
                'may'    => true,
            ];

            return;
        }
        $bonded = $candidates[0] ?? null;
        if ($bonded !== null) {
            $entered->pairedWith = $bonded->id;
            $bonded->pairedWith = $entered->id;
            $this->log("{$entered->name()} is paired with {$bonded->name()}.");
        }
    }

    /**
     * Soulbond: the creature it is paired with, while both stay creatures on the battlefield under the same control.
     *
     * @param GameObject $object
     *
     * @return GameObject|null
     */
    public function partner(GameObject $object): ?GameObject
    {
        $partner = $object->pairedWith === null ? null : ($this->objects[$object->pairedWith] ?? null);
        if ($partner === null || $partner->pairedWith !== $object->id || $partner->zone !== GameObject::BATTLEFIELD || $object->zone !== GameObject::BATTLEFIELD
            || $partner->controller !== $object->controller || ! $this->isCreature($partner) || ! $this->isCreature($object)) {
            return null;
        }

        return $partner;
    }

    /** @return int[] The permanents that give a static bonus, and the cards that do so from a graveyard. */
    private function bonusSources(): array
    {
        return [
            ...array_values(array_filter($this->battlefield, fn (int $id) => $this->objects[$id]->definition()->anthem !== [])),
            // Wonder and the like: from a graveyard.
            ...array_filter(array_merge(...array_column($this->players, 'graveyard')), fn (int $id) => $this->objects[$id]->printed()->helpsFromThere()),
            ...array_column(array_filter($this->emblems(), fn (GameObject $emblem) => $emblem->printed()->anthem !== []), 'id'),
        ];
    }

    /**
     * Asks many questions about the battlefield as it is, faster than one by one.
     * The questions may not change the game.
     *
     * @template T
     *
     * @param callable(): T $questions
     *
     * @return T
     */
    public function asItIs(callable $questions): mixed
    {
        $before = [$this->bonusSources, $this->bonuses];
        $this->bonusSources ??= $this->bonusSources();
        $this->bonuses ??= [];
        try {
            return $questions();
        } finally {
            [$this->bonusSources, $this->bonuses] = $before;
        }
    }

    /**
     * The static bonuses its controller's permanents give it, as a creature
     * on the battlefield (`Creatures you control get +1/+1`).
     *
     * @param GameObject $object
     *
     * @return array[]
     */
    private function anthems(GameObject $object, bool $withWardOrigins = false): array
    {
        if ($object->zone !== GameObject::BATTLEFIELD && $object->zone !== GameObject::COMMAND) {
            return [];
        }
        if ($withWardOrigins || isset($this->checkingWithKeyword[$object->id])) {
            return $this->findBonuses($object, $withWardOrigins);
        }
        // One that asks for a keyword or power has the others looked for again, the same for each that asks.
        $before = $this->bonuses;
        $this->bonuses ??= [];
        try {
            return $this->bonuses[($this->asking ?? 0).' '.$object->id] ??= $this->findBonuses($object);
        } finally {
            if ($before === null) {
                $this->bonuses = null;
            }
        }
    }

    /** Looks for the bonuses {@see anthems()} answers with. */
    private function findBonuses(GameObject $object, bool $withWardOrigins = false): array
    {
        $anthems = [];
        foreach ($this->bonusSources ?? $this->bonusSources() as $id) {
            $source = $this->objects[$id];
            $sourceAnthems = $source->definition()->anthem;
            if (array_column($sourceAnthems, 'there') !== []) {
                $sourceAnthems = array_filter($sourceAnthems, fn (array $anthem) => ($anthem['there'] ?? false) === ($source->zone === GameObject::GRAVEYARD));
            }
            // Nearly every permanent; keywords are asked for many times a move.
            if ($sourceAnthems === [] || ($sourceAnthems = $this->givenTo($sourceAnthems, $object, $source)) === []) {
                continue;
            }
            // `Other Kor creatures you control get +2/+2 for each Equipment attached to CARDNAME.`
            foreach ($sourceAnthems as $index => $anthem) {
                if (isset($anthem['per'])) {
                    $n = $this->quantity($anthem['per'], $source, $source->controller);
                    $sourceAnthems[$index] = ['power' => $anthem['power'] * $n, 'toughness' => $anthem['toughness'] * $n] + $anthem;
                }
                if ($source->definition()->givesAbilities()) {
                    $sourceAnthems[$index] = ['keywords' => $this->settledChanges($anthem['keywords'], $source, $source->controller)] + $sourceAnthems[$index];
                }
            }
            if ($withWardOrigins) {
                foreach ($sourceAnthems as $index => $anthem) {
                    $sourceAnthems[$index]['wardObservationOrigin'] = "{$source->id}:{$source->incarnation}:{$index}";
                }
            }
            // `As long as it's your turn, creatures your opponents control get -1/-1.`
            $holds = fn (array $anthem) => ! isset($anthem['if']) || $this->conditionMet($anthem['if'], $source, $source->controller);
            // "Creatures enchanted player controls get -1/-1."
            if ($source->enchantedPlayer === $object->controller) {
                array_push($anthems, ...array_filter($sourceAnthems, fn (array $anthem) => ($anthem['enchantedPlayer'] ?? false) && $this->fitsBonus($object, $anthem, $source) && $holds($anthem)));
            }
            // "Creatures your opponents control get -1/-1."
            if ($source->controller !== $object->controller && ! $source->faceDown) {
                array_push($anthems, ...array_filter($sourceAnthems, fn (array $anthem) => ($anthem['opponents'] ?? false) && $this->gained($source, $anthem) && $this->fitsBonus($object, $anthem, $source) && $holds($anthem)));
            }
            // The Slivers: `All Sliver creatures get +1/+1.`, whoever controls them.
            if ($source->controller !== $object->controller && ! $source->faceDown) {
                $all = array_filter($sourceAnthems, fn (array $anthem) => ($anthem['everyone'] ?? false) && $this->gained($source, $anthem) && $holds($anthem)
                    && (Selector::described($anthem['subtype']) !== null ? $this->isOfType($object, $anthem['subtype'], $source)
                        : in_array($anthem['subtype'], $object->definition()->subtypes, true) || in_array('changeling', $object->definition()->keywords, true)));
                foreach ($all as $anthem) {
                    // `Lands can't be the targets of spells or abilities your opponents control.`: the opponents of whoever has that one.
                    $anthem['keywords'] = preg_replace('/^(untargetable \w+) opp /', '$1 seat:'.$this->opponent($source->controller).' ', $anthem['keywords']);
                    $anthems[] = $anthem;
                }
            }
            // `Equipped creature has flying as long as …`: what it is attached to, whoever controls that.
            if ($source->attachedTo === $object->id && ! $source->faceDown) {
                foreach (array_filter($sourceAnthems, fn (array $anthem) => ($anthem['attached'] ?? false) && $holds($anthem)) as $anthem) {
                    if (isset($anthem['each'])) {
                        // Counted for that creature: `… for each other creature you control that shares a creature type with it`, `… for each card in its controller's hand`.
                        $n = $this->quantity($anthem['each'], $object, ($anthem['theirs'] ?? false) ? $object->controller : $source->controller);
                        $anthem = ['power' => $anthem['power'] * $n, 'toughness' => $anthem['toughness'] * $n] + array_diff_key($anthem, ['each' => true]);
                    }
                    $anthems[] = $anthem;
                }
            }
            if ($source->controller !== $object->controller || $source->faceDown) {
                continue;
            }
            foreach ($sourceAnthems as $anthem) {
                if (($anthem['attached'] ?? false) || ($anthem['enchantedPlayer'] ?? false) || ($anthem['opponents'] ?? false) || ! $this->gained($source, $anthem) || (($anthem['withCounter'] ?? false) && ($anthem['withCounter'] === 'any' ? array_filter($object->counters) === [] : $object->counter('+1/+1') === 0))) {
                    continue;
                }
                // `CARDNAME gets +2/+2 as long as you control three or more artifacts.`
                if (($anthem['self'] ?? false) && ($source->id !== $object->id || ! $this->conditionMet($anthem['if'], $source, $source->controller))) {
                    continue;
                }
                // `Creatures you control get +1/+0 as long as it's your turn.`
                if (! ($anthem['self'] ?? false) && isset($anthem['if']) && ! $this->conditionMet($anthem['if'], $source, $source->controller)) {
                    continue;
                }
                if ((isset($anthem['color']) && ! in_array($anthem['color'], $object->definition()->colors, true)) || (($anthem['attacking'] ?? false) && ! isset($this->attackers[$object->id])) || (($anthem['artifact'] ?? false) && ! $object->definition()->is('Artifact'))
                    || (isset($anthem['token']) && $anthem['token'] !== $object->definition()->isToken())) {
                    continue;
                }
                // `Equipped creatures you control get +1/+1.`: an Equipment (Aura, for `enchanted`) attached to it.
                foreach (['equipped' => 'Equipment', 'enchanted' => 'Aura'] as $key => $subtype) {
                    if (($anthem[$key] ?? false) && array_filter($this->attachments($object), fn (GameObject $o) => in_array($subtype, $o->definition()->subtypes, true)) === []) {
                        continue 2;
                    }
                }
                // `Other creatures you control with flying get +1/+1.` (CR 613.1f + 613.4c: Layer 6 keywords apply before Layer 7c).
                if (isset($anthem['withKeyword'])) {
                    if (isset($this->checkingWithKeyword[$object->id])) {
                        $hasWithKeyword = in_array($anthem['withKeyword'], $object->definition()->keywords, true);
                    } else {
                        $this->checkingWithKeyword[$object->id] = true;
                        try {
                            $hasWithKeyword = $this->hasKeyword($object, $anthem['withKeyword']);
                        } finally {
                            unset($this->checkingWithKeyword[$object->id]);
                        }
                    }
                    if (! $hasWithKeyword) {
                        continue;
                    }
                }
                // `Artifacts you control have hexproof.`, `Attacking Pirates you control get +1/+0.`
                if (Selector::described($anthem['subtype'] ?? null) !== null) {
                    if ($this->isOfType($object, $anthem['subtype'], $source) && ! ($anthem['other'] && $source->id === $object->id)) {
                        $anthems[] = $anthem;
                    }

                    continue;
                }
                // A lord: only creatures of its type.
                if (isset($anthem['subtype']) && ! in_array($anthem['subtype'], $object->definition()->subtypes, true) && ! in_array('changeling', $object->definition()->keywords, true)) {
                    continue;
                }
                // Soulbond: only it and the creature it is paired with.
                if (($anthem['paired'] ?? false) && ($object->id !== $source->id && $object->id !== $this->partner($source)?->id || $this->partner($source) === null)) {
                    continue;
                }
                if (! ($anthem['other'] && $source->id === $object->id)) {
                    $anthems[] = $anthem;
                }
            }
        }
        // `Each creature gets +1/+1 for each other creature that shares a creature type with it.`
        foreach ($anthems as $index => $anthem) {
            if (isset($anthem['each'])) {
                $n = min($anthem['most'] ?? PHP_INT_MAX, $this->quantity($anthem['each'], $object, $object->controller));
                $anthems[$index] = ['power' => $anthem['power'] * $n, 'toughness' => $anthem['toughness'] * $n] + $anthem;
            }
        }
        if ($anthems !== [] && ! $this->isCreature($object)) {
            return array_values(array_filter($anthems, fn (array $anthem) => ($anthem['self'] ?? false) || ($anthem['attached'] ?? false) || Selector::described($anthem['subtype'] ?? null) !== null
                // `Mountains you control have …`: whatever has the type.
                || in_array($anthem['subtype'] ?? null, $object->definition()->subtypes, true)));
        }

        return $anthems;
    }

    /** Whether what a bonus for others is about describes a creature: `Creatures with flying your opponents control get -1/-1.` */
    private function fitsBonus(GameObject $object, array $anthem, GameObject $source): bool
    {
        return ! isset($anthem['subtype']) || $this->isOfType($object, $anthem['subtype'], $source);
    }

    /**
     * The N of keywords such as `toxic 2` and `bushido 1`, added up.
     *
     * @param GameObject $object
     * @param string     $keyword
     *
     * @return int
     */
    private function keywordAmount(GameObject $object, string $keyword): int
    {
        $total = 0;
        foreach ($this->keywords($object) as $word) {
            if (preg_match('/^'.preg_quote($keyword, '/').' (\d+)$/', $word, $m)) {
                $total += (int) $m[1];
            }
        }

        return $total;
    }

    public function hasKeyword(GameObject $object, string $keyword): bool
    {
        if ($object->zone === GameObject::BATTLEFIELD && ! $this->evaluatingLayers && GameLayerBridge::hasLayerDependencyCard($this)) {
            $this->evaluatingLayers = true;
            try {
                $layers = $this->evaluateLayers();
                if (isset($layers[$object->id])) {
                    $chars = $layers[$object->id];
                    if ($chars->hasKeyword($keyword)) {
                        return true;
                    }
                    if ($keyword === 'toxic' && preg_grep('/^toxic \d+$/', $chars->keywords) !== []) {
                        return true;
                    }

                    return false;
                }
            } finally {
                $this->evaluatingLayers = false;
            }
        }

        return in_array($keyword, $keywords = $this->keywords($object), true) || $keyword === 'toxic' && preg_grep('/^toxic \d+$/', $keywords) !== [];
    }

    // ----------------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------------

    /**
     * Throws unless a player has a given choice to make now.
     *
     * @param int    $seat
     * @param string $decision
     *
     * @return void
     */
    private function expect(int $seat, string $decision): void
    {
        if (! isset($this->players[$seat])) {
            throw new GameException('You are not playing in this game.');
        }
        if ($this->stage === self::OVER) {
            throw new GameException('The game is over.');
        }
        $actual = $this->decision($seat);
        if ($actual !== $decision) {
            throw new GameException(match ($decision) {
                'priority' => 'You do not have priority right now.',
                'mulligan' => 'You have already kept your hand.',
                'trigger' => 'No ability of yours is waiting for targets.',
                'scry', 'surveil' => 'You have nothing to scry or surveil.',
                'bottom' => 'You have no cards to put on the bottom.',
                'attack' => 'You cannot declare attackers now.',
                'block' => 'You cannot declare blockers now.',
                'discard' => 'You have nothing to discard now.',
                default => 'You cannot do that now.',
            });
        }
    }

    private function shuffle(int $seat): void
    {
        $this->players[$seat]->library = $this->random()->shuffleArray($this->players[$seat]->library);
        if ($this->stage === self::PLAYING) {
            $this->tell('did:shuffled', $seat, null, ['whose' => $this->doer, 'how' => $this->doer === null ? [] : ['caused']]);
        }
    }

    /**
     * A random source for the next shuffle, from the game's seed.
     *
     * @return Randomizer
     */
    private function random(): Randomizer
    {
        return new Randomizer(new Xoshiro256StarStar(hash('sha256', $this->seed.':'.$this->shuffles++, true)));
    }

    /**
     * Adds a line to the log and the record.
     *
     * @param string      $line
     * @param int|null    $seat The player who made the move or whose turn begins; null for what follows from the rules.
     * @param string|null $move The move in the record's notation, when it belongs on the score sheet.
     * @param string|null $full The line for the record, when it says more than the board has room for.
     *
     * @return void
     */
    private function log(string $line, ?int $seat = null, ?string $move = null, ?string $full = null): void
    {
        $this->log[] = $line;
        if (count($this->log) > self::MAX_LOG) {
            $this->log = array_slice($this->log, -self::MAX_LOG);
        }
        $this->note($full ?? $line, $seat, $move);
    }

    /**
     * Adds a line to the record only, for what the board does not need to show.
     *
     * @param string      $line
     * @param int|null    $seat
     * @param string|null $move
     *
     * @return void
     */
    private function note(string $line, ?int $seat = null, ?string $move = null): void
    {
        $this->record[] = ['t' => $this->stage === self::MULLIGAN ? 0 : $this->turn, 's' => $this->stage === self::MULLIGAN ? 'mulligan' : $this->step->value]
            + ($seat === null ? [] : ['p' => $seat])
            + ($move === null ? [] : ['m' => $move])
            + ['x' => $line];
    }

    /**
     * Records the position at the end of a turn or of the game: each
     * player's life, how many cards are in their hidden zones, and their
     * permanents (creatures with their power and toughness).
     *
     * @return void
     */
    private function recordPosition(): void
    {
        $position = [];
        foreach ($this->players as $seat => $player) {
            $board = [];
            foreach ($this->permanents($seat) as $object) {
                $board[] = $object->name()
                    .($this->isCreature($object) ? ' '.$this->power($object).'/'.$this->toughness($object) : '')
                    .($object->definition()->isPlaneswalker() ? ' ['.$object->counter('loyalty').']' : '')
                    .($object->definition()->isBattle() ? ' ['.$object->counter('defense').']' : '')
                    .($object->attachedTo !== null && isset($this->objects[$object->attachedTo]) ? ' (on '.$this->objects[$object->attachedTo]->name().')' : '')
                    .($object->tapped ? ' (tapped)' : '');
            }
            $position[$seat] = ['life' => $player->life, 'hand' => count($player->hand), 'library' => count($player->library), 'graveyard' => count($player->graveyard), 'board' => $board];
        }
        $this->record[] = ['t' => $this->turn, 's' => $this->step->value, 'pos' => $position];
    }

    /**
     * Targets in move notation: ` > Bob, Grizzly Bears`.
     *
     * @param string[] $named
     *
     * @return string
     */
    private static function targetNotation(array $named): string
    {
        return $named === [] ? '' : ' > '.implode(', ', $named);
    }

    // ----------------------------------------------------------------------
    // Saving
    // ----------------------------------------------------------------------

    public function toArray(): array
    {
        return [
            'schemaVersion' => self::STATE_VERSION,
            'crKernel' => $this->crKernelState(),
            'wardExecution' => $this->wardExecutionState(),
            'damageEffects' => $this->damageEffects,
            'nextDamageEffectId' => $this->nextDamageEffectId,
            'pendingDamage' => $this->pendingDamage,
            'id' => $this->id,
            'seed' => $this->seed,
            'stage' => $this->stage,
            'turn' => $this->turn,
            'startingPlayer' => $this->startingPlayer,
            'active' => $this->active,
            'step' => $this->step->value,
            'priority' => $this->priority,
            'passes' => $this->passes,
            'players' => array_map(fn (GamePlayer $player) => $player->toArray(), $this->players),
            'objects' => array_values(array_map(fn (GameObject $object) => $object->toArray(), $this->objects)),
            'battlefield' => $this->battlefield,
            'phasedOut' => $this->phasedOut,
            'stack' => $this->stack,
            'pendingTriggers' => $this->pendingTriggers,
            'retargets' => $this->retargets,
            'pendingChoice' => $this->pendingChoice,
            'pendingEntries' => $this->pendingEntries,
            'nextChoiceId' => $this->nextChoiceId,
            'exile' => $this->exile,
            'command' => $this->command,
            'commanders' => array_map(fn ($id, $casts) => [$id, $casts], array_keys($this->commanders), $this->commanders),
            'attackers' => array_keys($this->attackers),
            'attacksAt' => array_filter($this->attackers, is_string(...)),
            'blockers' => array_map(fn ($blocker, $attacker) => [$blocker, $attacker, ...$this->extraBlocks[$blocker] ?? []], array_keys($this->blockers), $this->blockers),
            'blocked' => array_keys($this->blocked),
            'struckFirst' => array_keys($this->struckFirst),
            ...$this->strikes === [] ? [] : ['strikes' => $this->strikes],
            'destroyAtEndOfCombat' => array_map(fn ($id, $incarnation) => [$id, $incarnation], array_keys($this->destroyAtEndOfCombat), $this->destroyAtEndOfCombat),
            'sacrificeAtEndOfCombat' => array_map(fn ($id, $incarnation) => [$id, $incarnation], array_keys($this->sacrificeAtEndOfCombat), $this->sacrificeAtEndOfCombat),
            'exileAtEndOfCombat' => array_map(fn ($id, $incarnation) => [$id, $incarnation], array_keys($this->exileAtEndOfCombat), $this->exileAtEndOfCombat),
            'declared' => array_keys($this->declared),
            'autoPass' => $this->autoPass,
            ...$this->passing === [] ? [] : ['passing' => $this->passing],
            'winner' => $this->winner,
            'log' => $this->log,
            'record' => $this->record,
            'nextId' => $this->nextId,
            'nextStackId' => $this->nextStackId,
            'shuffles' => $this->shuffles,
            'fogTurn' => $this->fogTurn,
            'unpreventableTurn' => $this->unpreventableTurn,
            'attackedWith' => $this->attackedWith,
            'spellsCast' => $this->spellsCast,
            'nonlandLeftTurn' => $this->nonlandLeftTurn,
            'warpedTurn' => $this->warpedTurn,
            'died' => $this->died,
            'diedTurn' => $this->diedTurn,
            'happened' => $this->happened,
            'happenedBefore' => $this->happenedBefore,
            'later' => $this->later,
            'barriers' => $this->barriers,
            'bans' => $this->bans,
            'handled' => [$this->touched, $this->handled, $this->handledBefore, $this->exiledNow, $this->lastDid, $this->exiler, [$this->happenedFirst, ...$this->happenedToPay]],
            'group' => $this->group,
            'spentOnThis' => $this->spentOnThis,
            'startingLife' => $this->startingLife,
            'spellsTurn' => $this->spellsTurn,
            'spellsBefore' => $this->spellsBefore,
            'dayNight' => $this->dayNight,
            'extraTurns' => $this->extraTurns,
            'turns' => $this->savedTurns(),
            'steering' => $this->savedSteering(),
            'freerun' => $this->freerun,
            'prevent' => $this->prevent,
            'pacts' => $this->pacts,
            'delayedDraws' => $this->delayedDraws,
            'seenTapped' => $this->seenTapped,
            'preventGain' => $this->preventGain,
            ...$this->savedGives(),
        ];
    }

    public static function fromArray(array $data): self
    {
        $version = $data['schemaVersion'] ?? 1;
        if (! is_int($version) || $version < 1 || $version > self::STATE_VERSION) {
            throw new GameException('Unsupported saved game schema version.');
        }
        if ($version < 22 && (($data['pendingChoice']['type'] ?? null) === 'optional_madness'
            || ($data['pendingDamage']['after']['kind'] ?? null) === 'madness_cast')) {
            throw new GameException('Madness continuations require saved game schema 22.');
        }
        foreach (['stack', 'pendingTriggers', 'later', 'pendingChoice'] as $key) {
            $data[$key] = is_array($data[$key] ?? null) ? self::newerPlays($data[$key]) : $data[$key] ?? null;
        }
        $game = new self((string) $data['id'], (string) $data['seed']);
        $game->stage = (string) $data['stage'];
        $game->turn = (int) $data['turn'];
        $game->startingPlayer = (int) $data['startingPlayer'];
        $game->active = (int) $data['active'];
        $game->step = Step::from((string) $data['step']);
        $game->priority = isset($data['priority']) ? (int) $data['priority'] : null;
        $game->passes = (int) ($data['passes'] ?? 0);
        foreach ($data['players'] as $player) {
            $player = GamePlayer::fromArray((array) $player);
            $game->players[$player->seat] = $player;
        }
        ksort($game->players);
        foreach ($data['objects'] as $object) {
            if ($version >= 6 && (! is_array($object) || ! array_key_exists('lastKnownStatistics', $object))) {
                throw new GameException('Missing saved source statistics.');
            }
            $object = GameObject::fromArray((array) $object);
            $game->objects[$object->id] = $object;
        }
        foreach ($game->objects as $object) {
            if (($context = $object->endExileContext) !== null && ($object->alt !== 'end_exile'
                || ! isset($game->objects[$context['source']]) || $context['incarnation'] > $game->objects[$context['source']]->incarnation)) {
                throw new GameException('Invalid saved end-step exile source.');
            }
        }
        $game->battlefield = array_map('intval', (array) $data['battlefield']);
        $game->phasedOut = array_map('intval', (array) ($data['phasedOut'] ?? []));
        // Do not coerce an unknown Madness source incarnation into a new identity.
        foreach (['stack' => 'object', 'pendingTriggers' => 'source'] as $list => $idKey) {
            foreach ((array) ($data[$list] ?? []) as $item) {
                $effects = is_array($item) && is_array($item['effects'] ?? null) ? $item['effects'] : [];
                if (array_filter($effects, fn ($effect) => is_array($effect) && ($effect['type'] ?? null) === 'madness') === []) {
                    continue;
                }
                $sourceId = $item[$idKey] ?? null;
                $incarnation = $item['incarnation'] ?? null;
                if (! is_int($sourceId) || ! isset($game->objects[$sourceId]) || ! is_int($incarnation)
                    || $incarnation < 0 || $incarnation > $game->objects[$sourceId]->incarnation) {
                    throw new GameException('Madness trigger has unknown saved source identity.');
                }
            }
        }
        foreach ((array) $data['stack'] as $item) {
            if (array_key_exists('uncounterable', $item) && (! self::isAbility($item) && ! ($item['copy'] ?? false) || ! is_bool($item['uncounterable']))) {
                throw new GameException('Invalid saved stack-entry counter characteristic.');
            }
        }
        $game->stack = array_values(array_map(fn ($item) => [
            'id' => (int) $item['id'],
            'object' => (int) $item['object'],
            'incarnation' => (int) $item['incarnation'],
            'controller' => (int) $item['controller'],
            'x' => (int) ($item['x'] ?? 0),
            'targets' => array_values(array_map('strval', (array) ($item['targets'] ?? []))),
        ] + (self::isAbility((array) $item) ? [
            'kind' => 'ability',
            'effects' => array_values((array) $item['effects']),
            'kinds' => array_values(array_map('strval', (array) $item['kinds'])),
            'label' => (string) $item['label'],
        ] + (isset($item['spent']) ? ['spent' => (string) $item['spent']] : []) + (array_key_exists('uncounterable', $item) ? ['uncounterable' => $item['uncounterable']] : []) + (isset($item['if']) ? ['if' => (string) $item['if']] : []) + (isset($item['exiled']) ? ['exiled' => array_values(array_map('intval', (array) $item['exiled']))] : []) + (isset($item['paid']) ? ['paid' => array_values(array_map('intval', (array) $item['paid']))] : []) + (isset($item['shares']) ? ['shares' => array_values(array_map('intval', (array) $item['shares']))] : []) + (isset($item['how']) ? ['how' => array_values(array_map('strval', (array) $item['how']))] : []) : array_filter([
            'modes' => array_values(array_map('intval', (array) ($item['modes'] ?? []))),
            'kicked' => (bool) ($item['kicked'] ?? false),
            'kicks' => (int) ($item['kicks'] ?? 0),
            'flashback' => (bool) ($item['flashback'] ?? false),
            'faceDown' => (bool) ($item['faceDown'] ?? false),
            'fromHand' => (bool) ($item['fromHand'] ?? false),
            'bestowed' => (bool) ($item['bestowed'] ?? false),
            'alt' => (string) ($item['alt'] ?? ''),
            'sunburst' => (int) ($item['sunburst'] ?? 0),
            'spent' => (string) ($item['spent'] ?? ''),
            'castAs' => (string) ($item['castAs'] ?? ''),
            'spliced' => array_values((array) ($item['spliced'] ?? [])),
            'riders' => array_values(array_map('strval', (array) ($item['riders'] ?? []))),
            'compleated' => (int) ($item['compleated'] ?? 0),
            'sacrificed' => (string) ($item['sacrificed'] ?? ''),
            'exiled' => array_values(array_map('intval', (array) ($item['exiled'] ?? []))),
            'paid' => array_values(array_map('intval', (array) ($item['paid'] ?? []))),
            'shares' => isset($item['shares']) ? array_values(array_map('intval', (array) $item['shares'])) : null,
            'escaped' => (bool) ($item['escaped'] ?? false),
            'disturbed' => (bool) ($item['disturbed'] ?? false),
            'buyback' => (bool) ($item['buyback'] ?? false),
            'copy' => (bool) ($item['copy'] ?? false),
            'uncounterable' => (bool) ($item['uncounterable'] ?? false),
        ])), (array) $data['stack']));
        $game->retargets = array_values(array_map(fn (array $ask) => ['item' => (int) $ask['item'], 'seat' => (int) $ask['seat'], 'must' => (bool) $ask['must'], 'copy' => (bool) $ask['copy']] + (isset($ask['theirs']) ? ['theirs' => array_values(array_map('intval', (array) $ask['theirs']))] : []), (array) ($data['retargets'] ?? [])));
        $game->pendingTriggers = array_values(array_map(fn ($trigger) => [
            'source' => (int) $trigger['source'],
            'incarnation' => (int) $trigger['incarnation'],
            'controller' => (int) $trigger['controller'],
            'effects' => array_values((array) $trigger['effects']),
            'kinds' => array_values(array_map('strval', (array) $trigger['kinds'])),
            'label' => (string) $trigger['label'],
            'text' => (string) ($trigger['text'] ?? ''),
        ] + (isset($trigger['x']) ? ['x' => (int) $trigger['x']] : [])
            + (isset($trigger['modes']) ? ['modes' => array_values((array) $trigger['modes']), 'choose' => (array) $trigger['choose']] : [])
            + (isset($trigger['if']) ? ['if' => (string) $trigger['if']] : [])
            + (isset($trigger['exiled']) ? ['exiled' => array_values(array_map('intval', (array) $trigger['exiled']))] : [])
            + (array_key_exists('orderId', $trigger) ? ['orderId' => $trigger['orderId']] : [])
            + (($data['wardExecution']['enabled'] ?? false) && array_key_exists('targets', $trigger) ? ['targets' => $trigger['targets']] : []), (array) ($data['pendingTriggers'] ?? [])));
        $game->pendingChoice = isset($data['pendingChoice']) ? self::newerLook((array) $data['pendingChoice']) : null;
        $game->pendingEntries = array_values((array) ($data['pendingEntries'] ?? []));
        $game->nextChoiceId = (int) ($data['nextChoiceId'] ?? 1);
        self::validateSavedChoice($game, $data, $version);
        $game->exile = array_map('intval', (array) $data['exile']);
        array_walk($game->objects, $game->assertSavedPermissions(...));
        $game->command = array_map('intval', (array) ($data['command'] ?? []));
        foreach ((array) ($data['commanders'] ?? []) as [$id, $casts]) {
            $game->commanders[(int) $id] = (int) $casts;
        }
        $game->attackers = array_fill_keys(array_map('intval', (array) ($data['attackers'] ?? [])), true);
        foreach (array_intersect_key((array) ($data['attacksAt'] ?? []), $game->attackers) as $attacker => $at) {
            $game->attackers[(int) $attacker] = (string) $at;
        }
        foreach ((array) ($data['blockers'] ?? []) as $row) {
            [$blocker, $attacker] = $row;
            $game->blockers[(int) $blocker] = (int) $attacker;
            if (count($row) > 2) {
                $game->extraBlocks[(int) $blocker] = array_map('intval', array_slice($row, 2));
            }
        }
        $game->blocked = array_fill_keys(array_map('intval', (array) ($data['blocked'] ?? [])), true);
        $game->struckFirst = array_fill_keys(array_map('intval', (array) ($data['struckFirst'] ?? [])), true);
        $game->strikes = array_filter((array) ($data['strikes'] ?? []), fn (mixed $what) => in_array($what, ['attacked', 'blockers'], true));
        foreach ((array) ($data['destroyAtEndOfCombat'] ?? []) as [$id, $incarnation]) {
            $game->destroyAtEndOfCombat[(int) $id] = (int) $incarnation;
        }
        foreach ((array) ($data['sacrificeAtEndOfCombat'] ?? []) as [$id, $incarnation]) {
            $game->sacrificeAtEndOfCombat[(int) $id] = (int) $incarnation;
        }
        foreach ((array) ($data['exileAtEndOfCombat'] ?? []) as [$id, $incarnation]) {
            $game->exileAtEndOfCombat[(int) $id] = (int) $incarnation;
        }
        $game->declared = array_fill_keys(array_map('strval', (array) ($data['declared'] ?? [])), true);
        foreach ((array) ($data['autoPass'] ?? []) as $seat => $on) {
            $game->autoPass[(int) $seat] = (bool) $on;
        }
        $game->passing = self::restoredPassing((array) ($data['passing'] ?? []));
        $game->winner = isset($data['winner']) ? (int) $data['winner'] : null;
        $game->log = array_values(array_map('strval', (array) ($data['log'] ?? [])));
        // Games from before the record have none.
        $game->record = array_values(array_map(fn ($entry) => (array) $entry, (array) ($data['record'] ?? [])));
        $game->nextId = (int) $data['nextId'];
        $game->nextStackId = (int) $data['nextStackId'];
        $game->shuffles = (int) $data['shuffles'];
        $game->fogTurn = (int) ($data['fogTurn'] ?? 0);
        $game->unpreventableTurn = (int) ($data['unpreventableTurn'] ?? 0);
        $game->attackedWith = (int) ($data['attackedWith'] ?? 0);
        $game->spellsCast = (int) ($data['spellsCast'] ?? 0);
        $game->nonlandLeftTurn = (int) ($data['nonlandLeftTurn'] ?? 0);
        $game->warpedTurn = (int) ($data['warpedTurn'] ?? 0);
        $game->died = (int) ($data['died'] ?? 0);
        $game->diedTurn = (int) ($data['diedTurn'] ?? 0);
        $game->happened = array_values((array) ($data['happened'] ?? []));
        $game->happenedBefore = array_values((array) ($data['happenedBefore'] ?? []));
        $game->later = $game->savedLater($data['later'] ?? []);
        $game->barriers = $game->savedBarriers($data['barriers'] ?? []);
        $game->bans = $game->savedBans($data['bans'] ?? []);
        [$game->touched, $game->handled, $game->handledBefore, $game->exiledNow, $game->lastDid, $game->exiler, [$game->happenedFirst], $game->happenedToPay] = $game->savedHandled($data['handled'] ?? [[], [], [], [], null]);
        $game->group = array_map(intval(...), $data['group'] ?? []);
        $game->spentOnThis = (string) ($data['spentOnThis'] ?? '');
        // A game saved before this was kept: only Commander starts elsewhere.
        $game->startingLife = (int) ($data['startingLife'] ?? (($data['commanders'] ?? []) !== [] ? 40 : GamePlayer::STARTING_LIFE));
        $game->spellsTurn = (int) ($data['spellsTurn'] ?? 0);
        $game->spellsBefore = (int) ($data['spellsBefore'] ?? 0);
        $game->dayNight = isset($data['dayNight']) ? (string) $data['dayNight'] : null;
        $game->extraTurns = array_map('intval', (array) ($data['extraTurns'] ?? []));
        $game->restoreTurns($data['turns'] ?? null);
        $game->restoreSteering($data['steering'] ?? null);
        // Older games did not count them: every other turn, as without extra ones.
        foreach ($game->players as $seat => $player) {
            $player->turns = (int) ($data['players'][$seat]['turns'] ?? intdiv($game->turn + ($seat === $game->startingPlayer ? 1 : 0), 2));
        }
        $game->freerun = array_map('intval', (array) ($data['freerun'] ?? []));
        $game->prevent = array_map('intval', (array) ($data['prevent'] ?? []));
        $game->pacts = array_values((array) ($data['pacts'] ?? []));
        // Version 3 makes pending delayed draws mandatory so missing state cannot silently lose them.
        $delayedDraws = $data['delayedDraws'] ?? ($version < 3 ? [] : null);
        if (! is_array($delayedDraws) || ! array_is_list($delayedDraws) || ($version < 3 && $delayedDraws !== [])) {
            throw new GameException('Invalid saved delayed draws.');
        }
        foreach ($delayedDraws as $draw) {
            if (! is_array($draw) || ! is_int($draw['createdTurn'] ?? null) || $draw['createdTurn'] < 1 || $draw['createdTurn'] > $game->turn
                || ! is_int($draw['source'] ?? null) || ! isset($game->objects[$draw['source']])
                || ! is_int($draw['incarnation'] ?? null) || $draw['incarnation'] < 0 || $draw['incarnation'] > $game->objects[$draw['source']]->incarnation
                || ! is_int($draw['controller'] ?? null) || ! isset($game->players[$draw['controller']])
                || ! is_string($draw['label'] ?? null) || $draw['label'] === '') {
                throw new GameException('Invalid saved delayed draw.');
            }
            $game->delayedDraws[] = [
                'createdTurn' => $draw['createdTurn'],
                'source' => $draw['source'],
                'incarnation' => $draw['incarnation'],
                'controller' => $draw['controller'],
                'label' => $draw['label'],
            ];
        }
        $game->seenTapped = array_map('intval', (array) ($data['seenTapped'] ?? []));
        $game->preventGain = array_map('intval', (array) ($data['preventGain'] ?? []));
        $game->restoreGives($data['gives'] ?? null);

        $effects = $data['damageEffects'] ?? ($version < 17 ? [] : null);
        $nextEffect = $data['nextDamageEffectId'] ?? ($version < 17 ? 1 : null);
        $pendingDamage = $data['pendingDamage'] ?? null;
        if (! is_array($effects) || ! is_int($nextEffect) || ($pendingDamage !== null && ! is_array($pendingDamage))
            || ($version >= 17 && ! array_key_exists('pendingDamage', $data))
            || ($version < 17 && ($effects !== [] || $nextEffect !== 1 || $pendingDamage !== null))) {
            throw new GameException('Invalid saved damage state.');
        }
        $game->damageEffects = $effects;
        $game->nextDamageEffectId = $nextEffect;
        $game->pendingDamage = $pendingDamage;
        if ($pendingDamage !== null && (! is_int($data['nextChoiceId'] ?? null) || $data['nextChoiceId'] < 1
            || $data['nextChoiceId'] > PHP_INT_MAX - DamageBatch::MAX_EVENTS * DamageBatch::MAX_OPERATIONS)) {
            throw new GameException('Invalid saved damage choice identity.');
        }
        if ($version < 18 && ($game->pendingChoice['resume']['item']['effects'] ?? null) === [['type' => 'optional_recover']]) {
            throw new GameException('Recover continuations require saved game schema 18.');
        }
        $game->validateRecoverSchema($version);
        $game->restoreCrKernelState(is_array($data['crKernel'] ?? null) ? $data['crKernel'] : null);
        $game->restoreWardExecutionState($data['wardExecution'] ?? null, $version);
        if (($game->pendingChoice['type'] ?? null) === 'optional_madness') {
            $game->validateMadnessChoice($game->pendingChoice);
            $choice = $game->pendingChoice;
            $source = $game->objects[$choice['object']];
            if ($source->zone !== GameObject::EXILE || $source->exiledBy !== 'madness' || $source->incarnation !== $choice['incarnation']) {
                throw new GameException('Unavailable saved Madness card incarnation.');
            }
        }
        $game->validateDamageState();

        return $game;
    }

    /**
     * Rejects a saved pending choice that the current rules could not have
     * produced, before anything resumes from it. Each kind checks its own
     * fields, the schema version that introduced it, and its continuation.
     * Legacy fields are upgraded in place where a later version added one.
     *
     * @param self  $game    The game being loaded; players, objects, entries and the choice counter are set.
     * @param array $data    The saved record.
     * @param int   $version Its schema version.
     *
     * @throws GameException When the saved choice is invalid.
     *
     * @return void
     */
    private static function validateSavedChoice(self $game, array $data, int $version): void
    {
        if (($game->pendingChoice['type'] ?? null) === 'look' && array_key_exists('reveal', $game->pendingChoice) && ! is_bool($game->pendingChoice['reveal'])) {
            throw new GameException('Invalid saved search reveal policy.');
        }
        if (($game->pendingChoice['type'] ?? null) === 'look' && isset($game->pendingChoice['search'])) {
            $game->assertSavedSearch($game->pendingChoice);

            return;
        }
        if (($game->pendingChoice['type'] ?? null) === 'look' && isset($game->pendingChoice['top'])) {
            $game->assertSavedTop($game->pendingChoice);

            return;
        }
        if (($game->pendingChoice['to'] ?? null) === 'split' || ($game->pendingChoice['rest'] ?? null) === 'split') {
            $choice = $game->pendingChoice;
            $finding = ($choice['to'] ?? null) === 'split';
            $resume = $choice['resume'] ?? null;
            $cards = $choice['cards'] ?? null;
            if ($version < 15 || $game->stage !== self::PLAYING || ($choice['type'] ?? null) !== 'look' ||
                ! is_int($choice['seat'] ?? null) || ! isset($game->players[$choice['seat']]) ||
                ! is_array($cards) || ! array_is_list($cards) || $cards === [] || count(array_unique($cards, SORT_REGULAR)) !== count($cards) ||
                ($choice['eligible'] ?? null) !== $cards ||
                ($choice['take'] ?? null) !== ($finding ? min(2, count($cards)) : 1) || ($choice['may'] ?? null) !== $finding ||
                ($choice['rest'] ?? null) !== ($finding ? 'library' : 'split') || ($choice['to'] ?? null) !== ($finding ? 'split' : 'tapped') ||
                (! $finding && count($cards) !== 2) ||
                ! is_array($resume) || ! is_array($resume['item'] ?? null) || ! is_array($resume['steps'] ?? null) || ! array_is_list($resume['steps']) ||
                ! array_key_exists('self', $resume) || ! is_array($resume['followed'] ?? null) ||
                ! is_int($resume['item']['object'] ?? null) || ! isset($game->objects[$resume['item']['object']]) ||
                ! is_int($resume['item']['incarnation'] ?? null) || $resume['item']['incarnation'] < 0 ||
                ($resume['item']['controller'] ?? null) !== $choice['seat'] || ! is_int($resume['item']['x'] ?? null) ||
                ($resume['self'] !== null && (! is_array($resume['self']) || ! array_is_list($resume['self']) || count($resume['self']) !== 2 ||
                    ! is_int($resume['self'][0]) || ! isset($game->objects[$resume['self'][0]]) || ! is_int($resume['self'][1])))) {
                throw new GameException('Invalid saved split land search.');
            }
            foreach ($cards as $id) {
                $object = is_int($id) ? ($game->objects[$id] ?? null) : null;
                if ($object === null || $object->owner !== $choice['seat'] || $object->zone !== GameObject::LIBRARY ||
                    ! in_array($id, $game->players[$choice['seat']]->library, true) || ! $game->matchesFilter($object->printed(), 'basic_land')) {
                    throw new GameException('Invalid saved split land search card.');
                }
            }
            self::assertSavedSteps($resume['steps'], 'Invalid saved split land search continuation.');
        }
        if (($game->pendingChoice['type'] ?? null) === 'sacrifice') {
            $game->assertSavedOwnChoice($game->pendingChoice, $version);
        }
        if (($game->pendingChoice['type'] ?? null) === 'fabricate') {
            $choice = $game->pendingChoice;
            $resume = $choice['resume'] ?? null;
            $source = is_int($choice['object'] ?? null) ? ($game->objects[$choice['object']] ?? null) : null;
            if ($version < 7 || $game->stage !== self::PLAYING || $source === null ||
                ! is_int($choice['id'] ?? null) || $choice['id'] < 1 || ! is_int($data['nextChoiceId'] ?? null) || $game->nextChoiceId <= $choice['id'] ||
                ! is_int($choice['seat'] ?? null) || ! isset($game->players[$choice['seat']]) || ! is_int($choice['count'] ?? null) || $choice['count'] < 0 ||
                ! is_int($choice['incarnation'] ?? null) || $source->incarnation !== $choice['incarnation'] || $source->zone !== GameObject::BATTLEFIELD ||
                ($choice['options'] ?? null) !== ['counters', 'servos'] || ($choice['label'] ?? null) !== $source->name() ||
                ! is_array($resume) || ! is_array($resume['item'] ?? null) || ! is_array($resume['steps'] ?? null) || ! array_is_list($resume['steps']) ||
                ($resume['item']['object'] ?? null) !== $source->id || ($resume['item']['incarnation'] ?? null) !== $choice['incarnation'] ||
                ($resume['item']['controller'] ?? null) !== $choice['seat'] || ! is_int($resume['item']['x'] ?? null) || ! self::isAbility($resume['item']) ||
                ($resume['self'] ?? null) !== [$source->id, $choice['incarnation']] || ! is_array($resume['followed'] ?? null)) {
                throw new GameException('Invalid saved Fabricate choice.');
            }
            self::assertSavedSteps($resume['steps'], 'Invalid saved Fabricate continuation.');
            self::assertSavedFollowed($resume['followed'], 'Invalid saved Fabricate continuation.');
        }
        $type = $game->pendingChoice['type'] ?? '';
        $kind = $type === 'optional_recover' ? ['since' => 18, 'name' => 'recover', 'targeted' => false] : (OptionalChoices::KINDS[$type] ?? null);
        if ($kind !== null) {
            $choice = $game->pendingChoice;
            if ($type === 'optional_recover') {
                $game->validateRecoverChoice($choice);
            }
            if ($choice['type'] === 'optional_source_counter') {
                if (($version < 16 && array_key_exists('counterKind', $choice)) ||
                    ($version >= 16 && ! in_array($choice['counterKind'] ?? null, ['+1/+1', 'quest'], true))) {
                    throw new GameException('Invalid saved optional source-counter kind.');
                }
                // Older source-counter choices always meant +1/+1. Upgrade before resaving.
                $game->pendingChoice['counterKind'] = $choice['counterKind'] ?? '+1/+1';
            }
            $untargeted = ! $kind['targeted'];
            $resume = $choice['resume'] ?? null;
            $source = is_int($choice['object'] ?? null) ? ($game->objects[$choice['object']] ?? null) : null;
            if ($version < $kind['since'] || $game->stage !== self::PLAYING || $source === null ||
                ! is_int($choice['id'] ?? null) || $choice['id'] < 1 || ! is_int($data['nextChoiceId'] ?? null) || $game->nextChoiceId <= $choice['id'] ||
                ! is_int($choice['seat'] ?? null) || ! isset($game->players[$choice['seat']]) ||
                ! is_int($choice['incarnation'] ?? null) || $choice['incarnation'] < 0 ||
                ($untargeted ? array_key_exists('target', $choice) : (! is_string($choice['target'] ?? null) || ! in_array($choice['target'], array_map(fn (int $seat) => "p:{$seat}", array_diff(array_keys($game->players), [$choice['seat']])), true))) ||
                ($choice['options'] ?? null) !== ['accept', 'decline'] || ($choice['label'] ?? null) !== $source->name() ||
                ! is_array($resume) || ! is_array($resume['item'] ?? null) || ! is_array($resume['steps'] ?? null) || ! array_is_list($resume['steps']) ||
                ($resume['item']['object'] ?? null) !== $source->id || ($resume['item']['incarnation'] ?? null) !== $choice['incarnation'] ||
                (isset($choice['payer']) ? $type !== 'optional_cost' || $choice['payer'] !== $choice['seat'] || ! isset($game->players[$resume['item']['controller'] ?? -1]) : ($resume['item']['controller'] ?? null) !== $choice['seat']) || ! is_int($resume['item']['x'] ?? null) || $type !== 'optional_cost' && (! self::isAbility($resume['item']) ||
                    ($resume['item']['targets'] ?? null) !== ($untargeted ? [] : [$choice['target']])) ||
                ! array_key_exists('self', $resume) || ($resume['self'] !== null && $resume['self'] !== [$source->id, $choice['incarnation']]) || ! is_array($resume['followed'] ?? null)) {
                throw new GameException('Invalid saved optional '.$kind['name'].' choice.');
            }
            if ($type === 'optional_cost') {
                self::assertSavedCost($choice);
            }
            self::assertSavedSteps($resume['steps'], 'Invalid saved optional '.$kind['name'].' continuation.');
            self::assertSavedFollowed($resume['followed'], 'Invalid saved optional '.$kind['name'].' continuation.');
        }
        if (($game->pendingChoice['type'] ?? null) === 'pick') {
            $game->assertSavedPick($game->pendingChoice);
        }
        if (($game->pendingChoice['type'] ?? null) === 'word') {
            $game->assertSavedWord($game->pendingChoice);
        }
        if (($game->pendingChoice['type'] ?? null) === 'entry_life') {
            $choice = $game->pendingChoice;
            $entry = $game->pendingEntries[0] ?? null;
            if ($version < 2 || $entry === null || ! isset($game->objects[$entry['object'] ?? -1]) ||
                ($choice['object'] ?? null) !== $entry['object'] || ($choice['seat'] ?? null) !== ($entry['controller'] ?? null) ||
                ! is_int($choice['id'] ?? null) || $choice['id'] < 1 || $game->nextChoiceId <= $choice['id']) {
                throw new GameException('Invalid saved entry choice.');
            }
        }
    }

    /**
     * The remaining steps of a saved continuation: a list of `[effect, target]` pairs.
     *
     * @param array  $steps
     * @param string $message Error when malformed.
     *
     * @throws GameException
     *
     * @return void
     */
    private static function assertSavedSteps(array $steps, string $message): void
    {
        foreach ($steps as $step) {
            if (! is_array($step) || ! array_is_list($step) || count($step) !== 2 || ! is_array($step[0]) ||
                ! is_string($step[0]['type'] ?? null) || ($step[1] !== null && ! is_string($step[1]))) {
                throw new GameException($message);
            }
        }
    }

    /**
     * What an `optional_cost` asks for and does.
     *
     * @param array $choice
     *
     * @throws GameException
     *
     * @return void
     */
    private static function assertSavedCost(array $choice): void
    {
        $valid = is_string($choice['text'] ?? null) && is_string($choice['mana'] ?? null) && preg_match('/^(?:\{[^{}]+\})*$/', $choice['mana']) === 1
            && (($choice['aim'] ?? null) === null || is_string($choice['aim'])) && self::areCostItems($choice['items'] ?? null);
        foreach ([$choice['then'] ?? null, $choice['else'] ?? []] as $effects) {
            $valid = $valid && is_array($effects) && array_is_list($effects) && array_filter($effects, fn (mixed $effect) => ! is_array($effect) || ! is_string($effect['type'] ?? null)) === [];
        }
        if (! $valid) {
            throw new GameException('Invalid saved optional cost.');
        }
    }

    /**
     * The followed-target map of a saved continuation: target string to target string.
     *
     * @param array  $followed
     * @param string $message  Error when malformed.
     *
     * @throws GameException
     *
     * @return void
     */
    private static function assertSavedFollowed(array $followed, string $message): void
    {
        foreach ($followed as $from => $to) {
            if (! is_string($from) || ! is_string($to)) {
                throw new GameException($message);
            }
        }
    }
}
