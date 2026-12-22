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

use MTGPocket\Game\Effects\EffectContext;

/**
 * Dungeons (rule 309), venturing into them (rule 701.49) and the initiative
 * (rule 725).
 *
 * A dungeon a player is in is an object in the command zone, as emblems are
 * ({@see CommandZone}), and the room they are in is what is `chosen` for it.
 * What a room does is read as the text of a card, and put on the stack as an
 * ability of the dungeon. The names of those a player has completed are
 * {@see GamePlayer::$dungeons}.
 *
 * @since 0.8.0
 */
trait Dungeons
{
    /** The type of what stands for a dungeon. */
    private const string DUNGEON = 'Dungeon';

    /** The type of what stands for the initiative. */
    private const string INITIATIVE = 'Initiative';

    /** What whoever has the initiative has (rule 725.2). */
    private const string INITIATIVE_TEXT = "At the beginning of your upkeep, venture into Undercity.\nWhenever a creature deals combat damage to you, its controller takes the initiative.\nWhenever you take the initiative, venture into Undercity.";

    /** The dungeon only those with the initiative go into. */
    private const string UNDERCITY = 'Undercity';

    /** The rooms of each dungeon, from the first to the last: what each does, and where it leads. */
    public const array DUNGEONS = [
        'Lost Mine of Phandelver' => [
            'Cave Entrance' => ['Scry 1.', ['Goblin Lair', 'Mine Tunnels']],
            'Goblin Lair' => ['Create a 1/1 red Goblin creature token.', ['Storeroom', 'Dark Pool']],
            'Mine Tunnels' => ['Create a Treasure token.', ['Dark Pool', 'Fungi Cavern']],
            'Storeroom' => ['Put a +1/+1 counter on target creature.', ['Temple of Dumathoin']],
            'Dark Pool' => ['Each opponent loses 1 life and you gain 1 life.', ['Temple of Dumathoin']],
            'Fungi Cavern' => ['Target creature gets -4/-0 until your next turn.', ['Temple of Dumathoin']],
            'Temple of Dumathoin' => ['Draw a card.', []],
        ],
        'Dungeon of the Mad Mage' => [
            'Yawning Portal' => ['You gain 1 life.', ['Dungeon Level']],
            'Dungeon Level' => ['Scry 1.', ['Goblin Bazaar', 'Twisted Caverns']],
            'Goblin Bazaar' => ['Create a Treasure token.', ['Lost Level']],
            'Twisted Caverns' => ["Target creature can't attack until your next turn.", ['Lost Level']],
            'Lost Level' => ['Scry 2.', ['Runestone Caverns', "Muiral's Graveyard"]],
            'Runestone Caverns' => ['Exile the top two cards of your library. You may play them.', ['Deep Mines']],
            "Muiral's Graveyard" => ['Create two 1/1 black Skeleton creature tokens.', ['Deep Mines']],
            'Deep Mines' => ['Scry 3.', ["Mad Wizard's Lair"]],
            "Mad Wizard's Lair" => ['Draw three cards and reveal them. You may cast one of them without paying its mana cost.', []],
        ],
        'Tomb of Annihilation' => [
            'Trapped Entry' => ['Each player loses 1 life.', ['Veils of Fear', 'Oubliette']],
            'Veils of Fear' => ['Each player loses 2 life unless they discard a card.', ['Sandfall Cell']],
            'Oubliette' => ['Discard a card, sacrifice a creature, sacrifice an artifact, and sacrifice a land.', ['Cradle of the Death God']],
            'Sandfall Cell' => ['Each player loses 2 life unless they sacrifice a creature, artifact, or land of their choice.', ['Cradle of the Death God']],
            'Cradle of the Death God' => ['Create The Atropal, a legendary 4/4 black God Horror creature token with deathtouch.', []],
        ],
        self::UNDERCITY => [
            'Secret Entrance' => ['Search your library for a basic land card, reveal it, put it into your hand, then shuffle.', ['Forge', 'Lost Well']],
            'Forge' => ['Put two +1/+1 counters on target creature.', ['Trap!', 'Arena']],
            'Lost Well' => ['Scry 2.', ['Arena', 'Stash']],
            'Trap!' => ['Target player loses 5 life.', ['Archives']],
            'Arena' => ['Goad target creature.', ['Archives', 'Catacombs']],
            'Stash' => ['Create a Treasure token.', ['Catacombs']],
            'Archives' => ['Draw a card.', ['Throne of the Dead Three']],
            'Catacombs' => ['Create a 4/1 black Skeleton creature token with menace.', ['Throne of the Dead Three']],
            'Throne of the Dead Three' => ['Reveal the top ten cards of your library. Put a creature card from among them onto the battlefield with three +1/+1 counters on it. It gains hexproof until your next turn. Then shuffle.', []],
        ],
    ];

    /** The dungeon a player is in, or null. */
    public function dungeon(int $seat): ?GameObject
    {
        foreach ($this->emblems($seat) as $emblem) {
            if ($emblem->printed()->is(self::DUNGEON)) {
                return $emblem;
            }
        }

        return null;
    }

    /** The seat of the player who has the initiative, or null while nobody does. */
    public function initiative(): ?int
    {
        foreach ($this->emblems() as $emblem) {
            if ($emblem->printed()->is(self::INITIATIVE)) {
                return $emblem->controller;
            }
        }

        return null;
    }

    /** What the room a player is in does and where it leads, for whoever looks at the game. */
    public static function roomText(GameObject $dungeon): string
    {
        [$text, $to] = self::DUNGEONS[$dungeon->name()][$dungeon->chosen] ?? ['', []];

        return "{$dungeon->chosen} ({$text}) ".($to === [] ? 'The last room.' : 'Leads to '.implode(' or ', $to).'.');
    }

    /** What a room does, as an ability that triggers. */
    public static function room(string $dungeon, string $room): CardDefinition
    {
        return CardDefinition::of(['name' => $dungeon, 'type' => self::DUNGEON, 'text' => 'When CARDNAME enters, '.lcfirst(self::DUNGEONS[$dungeon][$room][0]), 'manaCost' => null, 'token' => true]);
    }

    /** `venture`: into the next room, or into a new dungeon. */
    private function effectVenture(EffectContext $fx): void
    {
        $seat = $fx->controller;
        $player = $this->players[$seat];
        $said = $fx->effect['said'] ?? null;
        if ($player->venturedTurn === $this->turn && array_filter($this->rulers(), fn (GameObject $ruler) => $ruler->controller !== $seat && $this->hasKeyword($ruler, TextParser::VENTURE_ONCE)) !== []) {
            $this->log("{$player->name} can't venture into the dungeon again this turn.");

            return;
        }
        $dungeon = $this->dungeon($seat);
        if ($dungeon !== null && self::DUNGEONS[$dungeon->name()][$dungeon->chosen][1] === []) {
            // Its last ability may still wait on the stack (rule 701.49c).
            $this->completeDungeon($dungeon);
            $dungeon = null;
        }
        $options = match (true) {
            $dungeon !== null => self::DUNGEONS[$dungeon->name()][$dungeon->chosen][1],
            isset($fx->effect['into']) => [$fx->effect['into']],
            default => array_values(array_diff(array_keys(self::DUNGEONS), [self::UNDERCITY])),
        };
        if (count($options) > 1 && ! in_array($said, $options, true)) {
            $this->askForWord($seat, $fx->source, $dungeon === null ? 'dungeon' : 'room', $options, $fx->effect);

            return;
        }
        $to = count($options) === 1 ? $options[0] : $said;
        if ($dungeon === null) {
            $dungeon = $this->putInCommand($seat, $to, self::DUNGEON, '');
            $to = array_key_first(self::DUNGEONS[$to]);
        }
        $dungeon->chosen = $to;
        $player->venturedTurn = $this->turn;
        $this->log("{$player->name} ventures into {$dungeon->name()}: {$to}.");
        $room = self::room($dungeon->name(), $to);
        $this->trigger($dungeon, 'room', $seat, sourceDefinition: $room, abilities: $room->triggered);
    }

    /** `initiative`: whoever had it no longer has. */
    private function effectInitiative(EffectContext $fx): void
    {
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            if ($this->initiative() !== $seat) {
                foreach ($this->emblems() as $emblem) {
                    if ($emblem->printed()->is(self::INITIATIVE)) {
                        $this->moveTo($emblem, GameObject::GONE);
                    }
                }
                $this->putInCommand($seat, 'The Initiative', self::INITIATIVE, self::INITIATIVE_TEXT);
            }
            // Those who have it already take it, too, and venture.
            $this->log("{$this->players[$seat]->name} takes the initiative.");
            $this->tell('did:led', $seat);
        }
    }

    /** Dungeons whose last room has done what it does (rule 309.6). */
    private function finishDungeons(): void
    {
        foreach ($this->command === [] ? [] : $this->emblems() as $dungeon) {
            if ($dungeon->printed()->is(self::DUNGEON) && (self::DUNGEONS[$dungeon->name()][$dungeon->chosen][1] ?? null) === []
                && ! in_array($dungeon->id, [...array_column($this->stack, 'object'), ...array_column($this->pendingTriggers, 'source')], true)) {
                $this->completeDungeon($dungeon);
            }
        }
    }

    private function completeDungeon(GameObject $dungeon): void
    {
        $player = $this->players[$dungeon->controller];
        $player->dungeons[] = $dungeon->name();
        $this->moveTo($dungeon, GameObject::GONE);
        $this->log("{$player->name} completes {$dungeon->name()}.");
        $this->tell('did:completed', $dungeon->controller);
    }
}
