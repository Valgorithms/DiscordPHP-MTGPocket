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
 * One card in a game, in whatever zone it is in, with the state it has as
 * a permanent: tapped, summoning sick, damage, counters and what it is
 * attached to.
 *
 * Each time it changes zones it becomes a new object (rule 400.7): its
 * permanent state is cleared and {@see $incarnation} goes up, so targets
 * chosen for the old object no longer find it.
 *
 * @since 0.3.0
 */
final class GameObject
{
    public const string LIBRARY = 'library';
    public const string HAND = 'hand';
    public const string BATTLEFIELD = 'battlefield';
    public const string GRAVEYARD = 'graveyard';
    public const string STACK = 'stack';
    public const string EXILE = 'exile';

    /** Not a zone (rule 702.26d), but nothing finds what is phased out on the battlefield; see {@see Phasing}. */
    public const string PHASED = 'phased';

    /** Outside the game: in the side deck of its owner; see {@see Outside}. */
    public const string OUTSIDE = 'outside';

    /** Where commanders start and return to (rule 903.6). */
    public const string COMMAND = 'command';

    /** Where a token goes when it leaves the battlefield: it has ceased to exist (rule 111.7). */
    public const string GONE = 'gone';

    public bool $tapped = false;

    /** Came under its controller's control since their most recent turn began (rule 302.6). */
    public bool $sick = false;

    public int $damage = 0;

    /** Dealt damage by a source with deathtouch since damage was last removed (rule 704.5h). */
    public bool $deathtouched = false;

    /** @var int[] Objects that dealt it damage this turn, for `Whenever a creature dealt damage by CARDNAME this turn dies`. */
    public array $damagedBy = [];

    /** @var array<string, int> Counter kind => how many, e.g. `+1/+1`, `-1/-1`, `loyalty`. */
    public array $counters = [];

    /** @var array<int, array{power: int, toughness: int}> Battlefield departure statistics keyed by the source incarnation; not permanent state. */
    public array $lastKnownStatistics = [];

    /** @var array<int, array{object: array, keywords: string[], was?: string[]}> Departed damage-source incarnations. */
    public array $lastKnownDamage = [];

    public ?int $attachedTo = null;

    /** @var array<int, array{power: int, toughness: int, keywords: string[], creature?: bool}> Effects that last until end of turn; `creature` makes a crewed Vehicle one. */
    public array $untilEndOfTurn = [];

    /** Face down: a 2/2 with no name or abilities (rule 708). */
    public bool $faceDown = false;

    /**
     * How it came to be face down (see {@see FaceDown::VEILS}); null when it was cast for {3}.
     */
    public ?string $veil = null;

    /** @var int[] Seats that looked at it while it is face down. */
    public array $seenBy = [];

    /** A double-faced card showing its back face (rule 712). */
    public bool $transformed = false;

    /** Which of {@see CardDefinition::$faces} it is being played or was cast as; null for the card as it is. */
    public ?string $face = null;

    /** @var string[] The unlocked doors of a Room on the battlefield: `left`, `right`. */
    public array $doors = [];

    /** Cast with its kicker cost paid. */
    public bool $kicked = false;

    /** How often it was kicked as it was cast. */
    public int $kicks = 0;

    /** What X was as it was cast. */
    public int $castX = 0;

    /** Regeneration shields until end of turn (rule 701.15). */
    public int $shields = 0;

    /** Who controls it once every effect in `$controls` has ended; null while there are none. */
    public ?int $borrowedFrom = null;

    /** @var array<int, array{seat: int, until: string, by: int, incarnation: int}> What gives a player control of it, the oldest first; see {@see Control}. */
    public array $controls = [];

    /** Returned with unearth: exiled at the end step or when it would leave the battlefield (rule 702.84a). */
    public bool $unearthed = false;

    /** A land awakened (rule 702.113): a 0/0 Elemental creature with haste that is still a land. */
    public bool $awakened = false;

    /** An earthbent land, which returns to the battlefield tapped when it dies or is exiled. */
    public bool $earthbent = false;

    /** Echo was paid, or it has been under its controller's control since an upkeep (rule 702.30). */
    public bool $echoPaid = false;

    /** Renown (rule 702.112): it has dealt combat damage to a player since it entered. */
    public bool $renowned = false;

    /** @var int[] Objects it exiled `until this leaves the battlefield`. */
    public array $holding = [];

    /** Hideaway: the card it exiled face down. */
    public ?int $hidden = null;

    /** The turn in which it is exiled instead if it would die (`If that creature would die this turn, exile it instead.`). */
    public int $exileIfDies = 0;

    /** The turn in which all damage it would deal is prevented (`Prevent all damage target creature would deal this turn.`). */
    public int $preventDealing = 0;

    /** How it was cast, when that matters later: `dash`, `evoke` or `warp`; `temporary` for a Mobilize token. */
    public ?string $alt = null;

    /** @var array{source: int, incarnation: int, controller: int}|null Original effect context; absent in legacy saves. */
    public ?array $endExileContext = null;

    /** Cipher: the exiled spell cards encoded on this creature. */
    public array $encoded = [];

    /** The turn it was exiled by warp or plotted, to be cast from exile on a later turn. */
    public int $exiledOn = 0;

    /** The next number of the stack when it last transformed; see {@see Transforming::turnOver()}. */
    public int $turnedAt = 0;

    /** @var int[] What it devoured as it entered. */
    public array $devoured = [];

    /** The last turn it attacked, for `if CARDNAME attacked this turn`. */
    public int $attackedTurn = 0;

    /** The first turn an impulse-exiled card may be played (`During your next turn, you may play that card`). */
    public int $playableFrom = 0;

    /** @var array[] Who may play it from where it is, how and for how long; see {@see Permissions}. */
    public array $mayPlay = [];

    /** @var array{id: int, incarnation: int, turn: int}|null What it was exiled with (rule 607), and when. */
    public ?array $exiledWith = null;

    /** The turn its controller last played a card because it says so, for `once each turn`. */
    public int $playedWith = 0;

    /** `warp` or `plot`: why it waits in exile. */
    public ?string $exiledBy = null;

    /** Prepared: its controller may cast a copy of its prepare spell. */
    public bool $prepared = false;

    /** The colors of mana spent to cast it, as letters (`WU`): `sacrifice it unless {W} was spent to cast it`; after a colon what made it, see {@see manaSpent()}. */
    public string $spent = '';

    /** Where it was cast from as it entered, `hand` or `elsewhere`; empty when it entered without being cast: `When CARDNAME enters, if you cast it, …`. */
    public string $cast = '';

    /** Whether it has dealt damage since it entered: `combat` once it has in combat, `other` when only otherwise. */
    public string $dealt = '';

    /** How it was cast: the zone it came from, the cost paid (`madness`) and `kicked2` when kicked twice, with spaces between. */
    public string $castAs = '';

    /** Miracle: `{turn}:{step}` when it was revealed as the first card drawn that turn. */
    public string $miracle = '';

    /** Soulbond (rule 702.95): the creature it is paired with; see Game::partner(). */
    public ?int $pairedWith = null;

    /** @var array{seat: int, host: int|null, worn: int|null, until?: string|null, by?: int[], who?: int, turn?: int}|null How it phased out, while it is; see {@see Phasing}. */
    public ?array $phased = null;

    /** Monstrosity (rule 701.37) has made it monstrous. */
    public bool $monstrous = false;

    /** Doesn't untap during its controller's next untap step. */
    public bool $frozen = false;

    /** The seat that goaded it, until that player's next turn (rule 701.15). */
    public ?int $goadedBy = null;

    /** Whether a battle has lost its last defense counter; see {@see Battles}. */
    public bool $defeated = false;

    /** Whether it is suspected (rule 701.60), until it leaves or something says it no longer is. */
    public bool $suspected = false;

    /** The player an Aura with enchant player is attached to. */
    public ?int $enchantedPlayer = null;

    /** The creature type, color or card name chosen as it entered, or by its last ability that has its player choose one. */
    public ?string $chosen = null;

    /** The object chosen as it entered (`the chosen creature`), as `id:incarnation`. */
    public ?string $picked = null;

    /** Cast for its bestow cost: an Aura while attached (rule 702.103). */
    public bool $bestowed = false;

    /** Exiled by rebound: its owner may cast it in their next upkeep (rule 702.88a). */
    public bool $rebound = false;

    public int $incarnation = 0;

    /** @var array<int, int> Activated ability index => the turn it was last activated, for once-a-turn limits. */
    public array $used = [];

    /** @var array<int, int> Activated ability index => how often it was activated in the turn {@see $used} records, for `Activate no more than twice each turn.` */
    public array $activations = [];

    /** @var array<string, int> Mode => the turn it was last chosen, for `choose one that hasn't been chosen`. */
    public array $chosenModes = [];

    /**
     * The cards merged with it by mutate (rule 721), each on top or under
     * it: `['id' => int, 'card' => array, 'over' => bool]`.
     *
     * @var array<int, array{id: int, card: array, over: bool}>
     */
    public array $mutations = [];

    /** Whether the first card merged with it is its other half, with which it melded (rule 701.42). */
    public bool $melded = false;

    /** @var array{card: array, end: bool, was: array|null}|null What it is a copy of: its card data, whether until end of turn, and what it was a copy of before that. */
    private ?array $copying = null;

    private ?CardDefinition $mutatedDefinition = null;

    /** @var string[] Abilities other cards give it now, written there by Game::giveAbilities(). */
    private array $given = [];

    /** @var array[] What it is now instead of what it says, written there with them; see {@see CardDefinition::changed()}. */
    private array $changes = [];

    /** @var array{0: CardDefinition, 1: CardDefinition}|null Its own definition, and that with what it is given. */
    private ?array $givenDefinition = null;

    /** @var string[] Lines of text others give it while it is no permanent, written there by Game::endowCards(). */
    private array $endowed = [];

    /** @var array{0: CardDefinition, 1: CardDefinition}|null The card, and that with what it is given. */
    private ?array $endowedDefinition = null;

    /** @var array<int, array{line: string, turn: int}> Those a spell or ability gave it until end of turn. */
    public array $endowedNow = [];

    private ?CardDefinition $definition = null;
    private ?CardDefinition $faceDownDefinition = null;

    /**
     * @param int    $id
     * @param int    $owner      The owner's seat.
     * @param array  $card       Pool card data.
     * @param string $zone
     * @param int    $controller
     */
    public function __construct(
        public readonly int $id,
        public readonly int $owner,
        public readonly array $card,
        public string $zone = self::LIBRARY,
        public int $controller = -1,
    ) {
        if ($this->controller < 0) {
            $this->controller = $this->owner;
        }
    }

    /**
     * Its characteristics: the card's, or a face-down 2/2's.
     *
     * @return CardDefinition
     */
    public function definition(): CardDefinition
    {
        $own = $this->ownDefinition();
        if ($this->given === [] && $this->changes === []) {
            return $own;
        }
        if (($this->givenDefinition[0] ?? null) !== $own) {
            $changed = $this->changes === [] ? $own : $own->changed($this->changes);
            $this->givenDefinition = [$own, $this->given === [] ? $changed : $changed->with($this->given)];
        }

        return $this->givenDefinition[1];
    }

    /** @return string[] The abilities other cards give it. */
    public function given(): array
    {
        return $this->given;
    }

    /**
     * Gives it these abilities, and no others.
     *
     * @param string[] $abilities
     * @param array[]  $changes   What it becomes, the newest last.
     *
     * @return void
     */
    public function give(array $abilities, array $changes = []): void
    {
        if ($abilities !== $this->given || $changes !== $this->changes) {
            [$this->given, $this->changes, $this->givenDefinition] = [$abilities, $changes, null];
        }
    }

    /** @return array[] What it is made of now that it does not say. */
    public function changes(): array
    {
        return $this->changes;
    }

    /** Whether something took the abilities its card says it has. */
    public function losesAbilities(): bool
    {
        return $this->changes !== [] && array_filter(array_column($this->changes, 'loses')) !== [];
    }

    /** @return array{0: int|null, 1: int|null} The base power and toughness something else gives it. */
    public function base(): array
    {
        return $this->changes === [] ? [null, null]
            : array_map(fn (string $stat) => ($all = array_column($this->changes, $stat)) === [] ? null : (int) end($all), ['power', 'toughness']);
    }

    /**
     * Turns it face down.
     *
     * @param string|null $veil How it came to be; see {@see Game::VEILS}.
     *
     * @return void
     */
    public function hide(?string $veil): void
    {
        $this->faceDownDefinition = null;
        [$this->faceDown, $this->veil, $this->seenBy] = [true, $veil, []];
    }

    /** Turns it face up. */
    public function show(): void
    {
        $this->faceDownDefinition = null;
        [$this->faceDown, $this->veil, $this->seenBy] = [false, null, []];
    }

    /** What it is by itself, on the face it shows. */
    private function ownDefinition(): CardDefinition
    {
        if ($this->faceDown) {
            return $this->faceDownDefinition ??= CardDefinition::of($this->printed()->faceDownCard($this->veil));
        }
        if ($this->melded && count($this->mutations) === 1 && $this->copying === null) {
            return $this->printed()->melded;
        }
        if ($this->mutations !== []) {
            return $this->mutatedDefinition ??= CardDefinition::of($this->mergedCard());
        }
        if ($this->transformed && $this->printed()->back !== null) {
            return $this->printed()->back;
        }
        if ($this->zone === self::BATTLEFIELD && $this->printed()->isRoom()) {
            return $this->printed()->withDoors($this->doors);
        }

        return $this->printed();
    }

    /**
     * Mana value before a battlefield departure; X is zero off the stack.
     * An unmerged transforming card uses its front cost on either face, while
     * face-down, modal and copied single-face definitions retain their own cost.
     * A melded permanent has that of both its halves (rule 202.3c).
     * This does not model general copy/continuous-effect layers.
     *
     * @return int
     */
    public function battlefieldManaValue(): int
    {
        if (! $this->faceDown && $this->mutations === [] && $this->transformed
            && in_array($this->printed()->card['layout'] ?? null, ['transform', 'flip'], true) && $this->printed()->back !== null) {
            return $this->printed()->cost->manaValue();
        }
        if ($this->melded && ! $this->faceDown && $this->copying === null) {
            return $this->printed()->cost->manaValue() + CardDefinition::of($this->mutations[0]['card'])->cost->manaValue();
        }

        return $this->definition()->cost->manaValue();
    }

    /**
     * Merges a mutating card with it (rule 721.2).
     *
     * @param int   $id   The mutating card's object.
     * @param array $card
     * @param bool  $over Whether it goes on top.
     *
     * @return void
     */
    public function addMutation(int $id, array $card, bool $over): void
    {
        $this->mutations[] = ['id' => $id, 'card' => $card, 'over' => $over];
        $this->mutatedDefinition = null;
    }

    /** Melds with its other half: one permanent of two cards. */
    public function meldWith(GameObject $other): void
    {
        $this->addMutation($other->id, $other->card, false);
        $this->melded = true;
    }

    /**
     * The merged permanent: the top card's characteristics with every card's abilities (rule 721.2).
     *
     * @return array
     */
    private function mergedCard(): array
    {
        $top = $this->copying['card'] ?? ($this->melded ? $this->printed()->melded->card : $this->card);
        $mutations = $this->melded ? array_slice($this->mutations, 1) : $this->mutations;
        $cards = [$top, ...array_column($mutations, 'card')];
        foreach ($mutations as $mutation) {
            if ($mutation['over']) {
                $top = $mutation['card'];
            }
        }
        $texts = array_map(fn (array $card) => str_replace((string) ($card['name'] ?? ''), (string) ($top['name'] ?? ''), (string) ($card['text'] ?? '')), $cards);

        return ['text' => implode("\n", array_filter($texts, fn (string $text) => $text !== ''))] + $top;
    }

    /**
     * The card itself, even face down.
     *
     * @return CardDefinition
     */
    public function printed(): CardDefinition
    {
        $card = $this->copiable();
        if ($this->zone !== self::BATTLEFIELD && $this->zone !== self::PHASED) {
            $card = $card->elsewhere();
        }
        if ($this->endowed === []) {
            return $card;
        }
        if (in_array(TextParser::SILENT, $this->endowed, true)) {
            return CardDefinition::of(['text' => ''] + $card->card);
        }
        if (($this->endowedDefinition[0] ?? null) !== $card) {
            // `The flashback cost is equal to its mana cost.`: a card without one can't be cast that way.
            $cost = (string) ($card->card['manaCost'] ?? '');
            $lines = $cost === '' ? preg_grep('/#COST/', $this->endowed, PREG_GREP_INVERT)
                // `its mana cost reduced by {2}`: only its generic mana is.
                : preg_replace_callback('/#COST(?:-(\d))?/', fn (array $m) => isset($m[1]) ? Mana\ManaCost::parse($cost)->reduced((int) $m[1]) : $cost, $this->endowed);
            // What it becomes: `creature cards you own that aren't on the battlefield are Elves in addition to their other types`.
            $changes = TextParser::changesAmong($lines);
            $lines = preg_grep('/^'.TextParser::BECOMES.'/', $lines, PREG_GREP_INVERT);
            $changed = $changes === [] ? $card : $card->changed($changes);
            $this->endowedDefinition = [$card, $lines === [] ? $changed : $changed->with(array_values($lines))];
        }

        return $this->endowedDefinition[1];
    }

    /** The card itself without what others give it, which no copy of it has (rule 707.2). */
    public function copiable(): CardDefinition
    {
        $card = $this->definition ??= CardDefinition::of($this->copying['card'] ?? $this->card);

        return $this->face === null ? $card : ($card->faces[$this->face] ?? $card);
    }

    /** @return string[] What others say it has while it is no permanent; see {@see Endowing}. */
    public function endowed(): array
    {
        return $this->endowed;
    }

    /**
     * Gives it these lines of text, and no others.
     *
     * @param string[] $lines
     *
     * @return void
     */
    public function endow(array $lines): void
    {
        if ($lines !== $this->endowed) {
            [$this->endowed, $this->endowedDefinition, $this->faceDownDefinition] = [$lines, null, null];
        }
    }

    /** Whether it is a copy of something else. */
    public function isCopying(): bool
    {
        return $this->copying !== null;
    }

    /**
     * Makes it a copy (rule 707): what it is changes, nothing about it does.
     *
     * @param array      $card What it is now, its differences included.
     * @param bool|array $end  Whether only until end of turn, or how long else; see {@see Changes::stillLasts()}.
     *
     * @return void
     */
    public function becomeCopy(array $card, bool|array $end = false): void
    {
        $was = $this->copying === null || $this->copying['end'] === false ? $this->copying['card'] ?? null : $this->copying['was'];
        // Being a token is not copied.
        $card = ['token' => (bool) ($this->card['token'] ?? false)] + $card;
        $this->copying = ['card' => $card, 'end' => $end, 'was' => $end !== false ? $was : null];
        $this->definition = $this->faceDownDefinition = $this->mutatedDefinition = null;
    }

    /** How long it is a copy: true until end of turn, false for as long as it is there. */
    public function copiesUntil(): bool|array
    {
        return $this->copying['end'] ?? false;
    }

    /** Ends what it is a copy of for a while. */
    public function endCopy(): void
    {
        if ($this->copying !== null && $this->copying['end'] !== false) {
            $this->copying = $this->copying['was'] === null ? null : ['card' => $this->copying['was'], 'end' => false, 'was' => null];
            $this->definition = $this->faceDownDefinition = $this->mutatedDefinition = null;
        }
    }

    public function name(): string
    {
        return $this->definition()->name;
    }

    /** What makes mana that something asks about, by the letter it has in {@see $spent}: `WUR:tt` is three mana, two of them from Treasures. `#12.` is mana from the object with that number, if it asks. */
    public const array MANA_FROM = ['treasure' => 't', 'cave' => 'v', 'creature' => 'c', 'snow' => 's'];

    /**
     * How much mana was spent, of what kind.
     *
     * @param string $spent As in {@see $spent}.
     * @param string $what  `spent`, `spent_colors`, `spent_same`, `spent_per_GG` or `spent_from_treasure`; see {@see SpentText}.
     *
     * @return int
     */
    public static function manaSpent(string $spent, string $what = 'spent'): int
    {
        [$mana, $from] = explode(':', $spent, 2) + [1 => ''];
        $colors = array_map(fn (string $color) => substr_count($mana, $color), ['W', 'U', 'B', 'R', 'G']);

        return match (true) {
            $what === 'spent' => strlen($mana),
            $what === 'spent_colors' => count(array_filter($colors)),
            $what === 'spent_same' => max($colors),
            str_starts_with($what, 'spent_per_') => min(array_map(
                fn (int $color, int $n) => intdiv(substr_count($mana, chr($color)), $n),
                array_keys($each = count_chars(substr($what, 10), 1)),
                $each
            )),
            str_starts_with($what, 'spent_from_#') => substr_count($from, substr($what, 11)),
            str_starts_with($what, 'spent_from_') => substr_count($from, self::MANA_FROM[substr($what, 11)]),
            default => 0,
        };
    }

    /**
     * Moves it to a new zone as a new object.
     *
     * @param string $zone
     *
     * @return void
     */
    public function moveTo(string $zone): void
    {
        $this->zone = $zone;
        $this->controller = $this->owner;
        $this->tapped = false;
        $this->sick = false;
        $this->damage = 0;
        $this->deathtouched = false;
        $this->damagedBy = [];
        $this->counters = [];
        $this->attachedTo = null;
        $this->untilEndOfTurn = [];
        $this->used = [];
        $this->chosenModes = [];
        $this->activations = [];
        $this->show();
        $this->transformed = false;
        $this->face = null;
        $this->doors = [];
        $this->kicked = false;
        $this->kicks = 0;
        $this->castX = 0;
        $this->shields = 0;
        $this->borrowedFrom = null;
        $this->controls = [];
        $this->unearthed = false;
        $this->awakened = false;
        $this->earthbent = false;
        $this->echoPaid = false;
        $this->frozen = false;
        $this->goadedBy = null;
        $this->suspected = $this->defeated = false;
        $this->renowned = false;
        $this->monstrous = false;
        $this->prepared = false;
        $this->spent = $this->dealt = '';
        $this->castAs = '';
        $this->miracle = '';
        $this->pairedWith = null;
        $this->phased = null;
        $this->holding = [];
        $this->hidden = null;
        $this->encoded = [];
        $this->exileIfDies = 0;
        $this->preventDealing = 0;
        $this->alt = null;
        $this->endExileContext = null;
        $this->exiledOn = 0;
        $this->turnedAt = 0;
        $this->devoured = [];
        $this->attackedTurn = 0;
        $this->playableFrom = 0;
        $this->mayPlay = [];
        $this->exiledWith = null;
        $this->playedWith = 0;
        $this->exiledBy = null;
        $this->rebound = false;
        [$this->mutations, $this->melded] = [[], false];
        $this->mutatedDefinition = null;
        if ($this->copying !== null) {
            $this->copying = $this->definition = $this->faceDownDefinition = null;
        }
        $this->bestowed = false;
        $this->chosen = null;
        $this->picked = null;
        $this->enchantedPlayer = null;
        $this->give([]);
        $this->endow([]);
        $this->endowedNow = [];
        $this->incarnation++;
    }

    public function counter(string $kind): int
    {
        return $this->counters[$kind] ?? 0;
    }

    public function addCounters(string $kind, int $amount): void
    {
        $this->counters[$kind] = max(0, $this->counter($kind) + $amount);
        if ($this->counters[$kind] === 0) {
            unset($this->counters[$kind]);
        }
    }

    /**
     * @return array
     */
    public function toArray(): array
    {
        $data = [
            'id' => $this->id,
            'owner' => $this->owner,
            'controller' => $this->controller,
            'zone' => $this->zone,
            'card' => $this->card,
            'lastKnownStatistics' => $this->lastKnownStatistics,
            'lastKnownDamage' => $this->lastKnownDamage,
        ];
        // Only state that differs from a fresh object, to keep saved games small.
        $state = [
            'tapped' => $this->tapped,
            'sick' => $this->sick,
            'damage' => $this->damage,
            'deathtouched' => $this->deathtouched,
            'damagedBy' => $this->damagedBy,
            'counters' => $this->counters,
            'attachedTo' => $this->attachedTo,
            'untilEndOfTurn' => $this->untilEndOfTurn,
            'incarnation' => $this->incarnation,
            'used' => $this->used,
            'activations' => $this->activations,
            'chosenModes' => $this->chosenModes,
            'faceDown' => $this->faceDown,
            'veil' => $this->veil,
            'seenBy' => $this->seenBy,
            'transformed' => $this->transformed,
            'face' => $this->face,
            'doors' => $this->doors,
            'kicked' => $this->kicked,
            'kicks' => $this->kicks,
            'castX' => $this->castX,
            'shields' => $this->shields,
            'unearthed' => $this->unearthed,
            'awakened' => $this->awakened,
            'earthbent' => $this->earthbent,
            'echoPaid' => $this->echoPaid,
            'frozen' => $this->frozen,
            'renowned' => $this->renowned,
            'monstrous' => $this->monstrous,
            'prepared' => $this->prepared,
            'spent' => $this->spent,
            'dealt' => $this->dealt,
            'cast' => $this->cast,
            'castAs' => $this->castAs,
            'endowed' => $this->endowed,
            'endowedNow' => $this->endowedNow,
            'miracle' => $this->miracle,
            'pairedWith' => $this->pairedWith,
            'phased' => $this->phased,
            'hidden' => $this->hidden,
            'holding' => $this->holding,
            'encoded' => $this->encoded,
            'exileIfDies' => $this->exileIfDies,
            'preventDealing' => $this->preventDealing,
            'alt' => $this->alt,
            'exiledOn' => $this->exiledOn,
            'attackedTurn' => $this->attackedTurn,
            'mayPlay' => $this->mayPlay,
            'exiledWith' => $this->exiledWith,
            'playedWith' => $this->playedWith,
            'playableFrom' => $this->playableFrom,
            'exiledBy' => $this->exiledBy,
            'rebound' => $this->rebound,
            'mutations' => $this->mutations,
            'melded' => $this->melded,
            'copying' => $this->copying,
            'bestowed' => $this->bestowed,
            'chosen' => $this->chosen,
            'picked' => $this->picked,
            'given' => $this->given,
            'changes' => $this->changes,
        ];
        // Seat 0 is a real value here.
        if ($this->borrowedFrom !== null) {
            $data['borrowedFrom'] = $this->borrowedFrom;
            $data['controls'] = $this->controls;
        }
        if ($this->endExileContext !== null) {
            $data['endExileContext'] = $this->endExileContext;
        }
        if ($this->turnedAt !== 0) {
            $data['turnedAt'] = $this->turnedAt;
        }
        if ($this->devoured !== []) {
            $data['devoured'] = $this->devoured;
        }
        if ($this->enchantedPlayer !== null) {
            $data['enchantedPlayer'] = $this->enchantedPlayer;
        }
        if ($this->goadedBy !== null) {
            $data['goadedBy'] = $this->goadedBy;
        }
        if ($this->defeated) {
            $data['defeated'] = true;
        }
        if ($this->suspected) {
            $data['suspected'] = true;
        }

        return $data + array_filter($state, fn ($value) => ! in_array($value, [false, null, [], 0], true));
    }

    /**
     * @param array $data
     *
     * @return self
     */
    public static function fromArray(array $data): self
    {
        $object = new self((int) $data['id'], (int) $data['owner'], (array) $data['card'], (string) $data['zone'], (int) ($data['controller'] ?? $data['owner']));
        $object->tapped = (bool) ($data['tapped'] ?? false);
        $object->sick = (bool) ($data['sick'] ?? false);
        $object->damage = (int) ($data['damage'] ?? 0);
        $object->deathtouched = (bool) ($data['deathtouched'] ?? false);
        $object->damagedBy = array_map('intval', (array) ($data['damagedBy'] ?? []));
        $object->counters = array_map('intval', (array) ($data['counters'] ?? []));
        $statistics = array_key_exists('lastKnownStatistics', $data) ? $data['lastKnownStatistics'] : [];
        if (! is_array($statistics)) {
            throw new GameException('Invalid saved source statistics.');
        }
        foreach ($statistics as $incarnation => $values) {
            if (! is_int($incarnation) || $incarnation < 0 || $incarnation >= (int) ($data['incarnation'] ?? 0)
                || ! is_array($values) || count($values) !== 2 || ! is_int($values['power'] ?? null) || ! is_int($values['toughness'] ?? null)) {
                throw new GameException('Invalid saved source statistics.');
            }
        }
        $object->lastKnownStatistics = $statistics;
        $damage = $data['lastKnownDamage'] ?? [];
        if (! is_array($damage)) {
            throw new GameException('Invalid saved damage-source history.');
        }
        foreach ($damage as $incarnation => $snapshot) {
            if (! is_int($incarnation) || $incarnation < 0 || $incarnation >= (int) ($data['incarnation'] ?? 0)
                || ! is_array($snapshot) || array_keys(array_diff_key($snapshot, ['was' => true])) !== ['object', 'keywords']
                || ! is_array($was = $snapshot['was'] ?? []) || ! array_is_list($was) || array_diff($was, Game::STATES) !== [] || array_unique($was) !== $was
                || ! is_array($snapshot['object']) || strlen(json_encode($snapshot, JSON_THROW_ON_ERROR)) > 65536
                || ($snapshot['object']['id'] ?? null) !== $object->id || ($snapshot['object']['owner'] ?? null) !== $object->owner
                || ($snapshot['object']['incarnation'] ?? 0) !== $incarnation
                || ($snapshot['object']['lastKnownDamage'] ?? null) !== [] || ($snapshot['object']['lastKnownStatistics'] ?? null) !== []
                || ! in_array($snapshot['object']['controller'] ?? null, [0, 1], true)
                || ! is_array($snapshot['keywords']) || ! array_is_list($snapshot['keywords'])
                || count($snapshot['keywords']) > 4 || array_filter($snapshot['keywords'], fn ($keyword) => ! is_string($keyword)) !== []
                || count(array_unique($snapshot['keywords'])) !== count($snapshot['keywords'])
                || array_diff($snapshot['keywords'], ['infect', 'wither', 'deathtouch', 'lifelink']) !== []) {
                throw new GameException('Invalid saved damage-source snapshot.');
            }
            self::fromArray($snapshot['object']);
        }
        $object->lastKnownDamage = $damage;
        $object->attachedTo = isset($data['attachedTo']) ? (int) $data['attachedTo'] : null;
        $object->untilEndOfTurn = array_values((array) ($data['untilEndOfTurn'] ?? []));
        $object->incarnation = (int) ($data['incarnation'] ?? 0);
        $given = $data['given'] ?? [];
        if (! is_array($given) || ! array_is_list($given) || array_filter($given, fn (mixed $ability) => ! is_string($ability) || strlen($ability) > 1000) !== []) {
            throw new GameException('Invalid saved abilities.');
        }
        $object->given = $given;
        $changes = $data['changes'] ?? [];
        if (! is_array($changes) || ! array_is_list($changes) || array_filter($changes, fn (mixed $change) => ! is_array($change)) !== []) {
            throw new GameException('Invalid saved changes.');
        }
        $object->changes = $changes;
        $object->faceDown = (bool) ($data['faceDown'] ?? false);
        $object->seenBy = array_map(intval(...), $data['seenBy'] ?? []);
        if (! in_array($object->veil = $data['veil'] ?? null, [null, ...Game::VEILS], true)) {
            throw new GameException('Invalid saved face-down permanent.');
        }
        $object->transformed = (bool) ($data['transformed'] ?? false);
        $face = $data['face'] ?? null;
        $doors = $data['doors'] ?? [];
        if (! in_array($face, [null, ...array_keys(Game::FACES)], true) || ! in_array($doors, [[], ['left'], ['right'], ['left', 'right']], true)) {
            throw new GameException('Invalid saved face.');
        }
        [$object->face, $object->doors] = [$face, $doors];
        $object->kicked = (bool) ($data['kicked'] ?? false);
        $object->kicks = (int) ($data['kicks'] ?? 0);
        $object->castX = (int) ($data['castX'] ?? 0);
        $object->shields = (int) ($data['shields'] ?? 0);
        $object->unearthed = (bool) ($data['unearthed'] ?? false);
        $object->awakened = (bool) ($data['awakened'] ?? false);
        $object->earthbent = (bool) ($data['earthbent'] ?? false);
        $object->echoPaid = (bool) ($data['echoPaid'] ?? false);
        $object->frozen = (bool) ($data['frozen'] ?? false);
        $object->goadedBy = isset($data['goadedBy']) ? (int) $data['goadedBy'] : null;
        $object->suspected = (bool) ($data['suspected'] ?? false);
        $object->defeated = (bool) ($data['defeated'] ?? false);
        $object->renowned = (bool) ($data['renowned'] ?? false);
        $object->monstrous = (bool) ($data['monstrous'] ?? false);
        $object->prepared = (bool) ($data['prepared'] ?? false);
        $object->spent = (string) ($data['spent'] ?? '');
        $object->dealt = (string) ($data['dealt'] ?? '');
        $object->cast = (string) ($data['cast'] ?? '');
        $object->castAs = (string) ($data['castAs'] ?? '');
        $object->endowed = array_map(strval(...), array_values((array) ($data['endowed'] ?? [])));
        $object->endowedNow = array_values((array) ($data['endowedNow'] ?? []));
        $object->miracle = (string) ($data['miracle'] ?? '');
        $object->pairedWith = isset($data['pairedWith']) ? (int) $data['pairedWith'] : null;
        $object->phased = isset($data['phased']) ? (array) $data['phased'] : null;
        $object->hidden = isset($data['hidden']) ? (int) $data['hidden'] : null;
        $object->holding = array_map('intval', (array) ($data['holding'] ?? []));
        $object->encoded = array_map('intval', (array) ($data['encoded'] ?? []));
        $object->exileIfDies = (int) ($data['exileIfDies'] ?? 0);
        $object->preventDealing = (int) ($data['preventDealing'] ?? 0);
        $object->alt = isset($data['alt']) ? (string) $data['alt'] : null;
        $context = $data['endExileContext'] ?? null;
        if ($context !== null && (! is_array($context) || count($context) !== 3 ||
            ! is_int($context['source'] ?? null) || $context['source'] < 1 ||
            ! is_int($context['incarnation'] ?? null) || $context['incarnation'] < 0 ||
            ! in_array($context['controller'] ?? null, [0, 1], true))) {
            throw new GameException('Invalid saved end-step exile context.');
        }
        $object->endExileContext = $context;
        $object->exiledOn = (int) ($data['exiledOn'] ?? 0);
        $object->turnedAt = (int) ($data['turnedAt'] ?? 0);
        $object->devoured = array_map(intval(...), array_values((array) ($data['devoured'] ?? [])));
        $object->attackedTurn = (int) ($data['attackedTurn'] ?? 0);
        $object->playableFrom = (int) ($data['playableFrom'] ?? 0);
        $object->exiledBy = isset($data['exiledBy']) ? (string) $data['exiledBy'] : null;
        $object->mayPlay = array_values((array) ($data['mayPlay'] ?? []));
        $object->exiledWith = isset($data['exiledWith']['id'], $data['exiledWith']['incarnation'], $data['exiledWith']['turn']) ? array_map('intval', $data['exiledWith']) : null;
        $object->playedWith = (int) ($data['playedWith'] ?? 0);
        if ($object->exiledBy === 'impulse') {
            // Saved before Permissions: its owner may play it for some turns.
            $object->mayPlay[] = ['by' => $object->owner, 'lasts' => 'turn', 'source' => $object->id, 'incarnation' => $object->incarnation, 'from' => $object->playableFrom, 'until' => $object->exiledOn];
            [$object->exiledBy, $object->exiledOn, $object->playableFrom] = [null, 0, 0];
        }
        $object->rebound = (bool) ($data['rebound'] ?? false);
        $object->mutations = array_values((array) ($data['mutations'] ?? []));
        $object->melded = ($data['melded'] ?? false) && $object->mutations !== [];
        $copying = $data['copying'] ?? null;
        if ($copying !== null && (! is_array($copying) || array_keys($copying) !== ['card', 'end', 'was'] || ! is_array($copying['card']) || ! is_string($copying['card']['type'] ?? null)
            || ! is_bool($copying['end']) && (! is_array($copying['end']) || ! is_string($copying['end']['until'] ?? null) || ! is_int($copying['end']['seat'] ?? null) || ! is_int($copying['end']['by'] ?? null) || ! is_int($copying['end']['incarnation'] ?? null)) || $copying['was'] !== null && ($copying['end'] === false || ! is_array($copying['was']) || ! is_string($copying['was']['type'] ?? null)))) {
            throw new GameException('Invalid saved copy.');
        }
        $object->copying = $copying;
        $object->bestowed = (bool) ($data['bestowed'] ?? false);
        $object->chosen = isset($data['chosen']) ? (string) $data['chosen'] : null;
        $object->picked = is_string($data['picked'] ?? null) && preg_match('/^\d+:\d+$/', $data['picked']) ? $data['picked'] : null;
        $object->enchantedPlayer = isset($data['enchantedPlayer']) ? (int) $data['enchantedPlayer'] : null;
        self::loadControls($object, $data);
        foreach ((array) ($data['used'] ?? []) as $index => $turn) {
            $object->used[(int) $index] = (int) $turn;
        }
        foreach ((array) ($data['activations'] ?? []) as $index => $count) {
            $object->activations[(int) $index] = (int) $count;
        }
        foreach ((array) ($data['chosenModes'] ?? []) as $mode => $turn) {
            $object->chosenModes[(string) $mode] = (int) $turn;
        }

        return $object;
    }

    /**
     * Reads what gives a player control of it from a saved game. Games saved
     * before there could be several held one until end of turn, or an Aura's.
     *
     * @param self  $object
     * @param array $data
     *
     * @throws GameException
     *
     * @return void
     */
    private static function loadControls(self $object, array $data): void
    {
        $object->borrowedFrom = isset($data['borrowedFrom']) ? (int) $data['borrowedFrom'] : null;
        $controls = $data['controls'] ?? ($object->borrowedFrom === null ? [] : [['seat' => $object->controller, 'until' => 'turn', 'by' => 0, 'incarnation' => 0]]);
        // An Aura is found again as it is; see Control::updateControl().
        if (isset($data['stolenBy'])) {
            $object->borrowedFrom ??= $object->owner;
        }
        foreach (is_array($controls) ? $controls : [null] as $effect) {
            if (! is_array($effect) || ! is_int($effect['seat'] ?? null) || ! is_int($effect['by'] ?? null) || ! is_int($effect['incarnation'] ?? null)
                || ! in_array($effect['until'] ?? null, ['turn', 'next turn', 'always', 'aura', 'controls', 'controls tapped', 'stays', 'tapped'], true) && ! preg_match('/^while \{[^{}]+\}$/', (string) ($effect['until'] ?? ''))
                || ($effect['until'] === 'next turn') !== is_int($effect['since'] ?? null)) {
                throw new GameException('Invalid saved control of a permanent.');
            }
        }
        $object->controls = array_values($controls);
        if ($controls !== []) {
            $object->borrowedFrom ??= $object->owner;
        }
    }
}
