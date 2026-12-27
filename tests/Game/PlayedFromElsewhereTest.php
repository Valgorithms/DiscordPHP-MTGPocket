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

namespace MTGPocket\Tests\Game;

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Matches\MatchRecord;

/** Cards played from an opponent's hand or library, or from exile, and what works while its card is in exile. */
final class PlayedFromElsewhereTest extends CopyTestCase
{
    use PlaysItOut;

    /** Goes to the upkeep of a turn, where the trigger of a permanent waits on the stack or for its target. */
    private function upkeep(int $turn): void
    {
        $this->passUntil(Step::Upkeep, $turn);
        if (($this->game->choiceAwaiting()['type'] ?? null) === 'targets') {
            $this->aims('p:1');
        }
    }

    /** Sen Triplets: only on your turn, what is in their hand can be played, and they can do nothing. */
    public function testTheirHandIsYoursToPlay(): void
    {
        $this->bear(0, 'Triplets', "At the beginning of your upkeep, choose target opponent. This turn, that player can't cast spells or activate abilities and plays with their hand revealed. You may play lands and cast spells from that player's hand this turn.");
        $this->lands(0, 'Island', 3);
        $this->lands(1, 'Swamp', 3);
        $spell = $this->made(1, 'Sorcery', 'You gain 3 life.', ['manaCost' => '{1}{U}'], GameObject::HAND);
        $dear = $this->made(1, 'Sorcery', 'You gain 3 life.', ['manaCost' => '{1}{B}'], GameObject::HAND);
        $land = $this->made(1, 'Land', '', [], GameObject::HAND);
        $instant = $this->made(1, 'Instant', 'You gain 3 life.', ['manaCost' => '{0}'], GameObject::HAND);
        $rod = $this->made(1, 'Artifact', '{0}: You gain 1 life.');
        $this->assertNull($this->how($spell));
        $this->upkeep(3);
        $this->settle();
        $this->passUntil(Step::PrecombatMain, 3);
        $this->restore();
        $this->assertNull($this->how($instant, 1));
        $this->rejects(fn () => $this->game->activate(1, $rod, 0));
        $this->assertNull($this->how($dear));
        $this->game->playLand(0, $land, $this->how($land));
        $this->game->cast(0, $spell, 0, [], $this->how($spell));
        $this->settle();
        $this->assertSame([23, 0, GameObject::GRAVEYARD], [$this->life(0), $this->game->objects[$land]->controller, $this->zone($spell)]);
        $this->assertContains($spell, $this->game->players[1]->graveyard);
        $this->passUntil(Step::PrecombatMain, 4);
        $this->assertNull($this->how($instant));
        $this->assertNotNull($this->how($instant, 1));
    }

    /** Xanathar, Guild Kingpin: one card after the other from the top of their library, for mana of any color. */
    public function testTheTopOfTheirLibraryIsYoursToPlay(): void
    {
        $this->bear(0, 'Beholder', "At the beginning of your upkeep, choose target opponent. Until end of turn, that player can't cast spells, you may look at the top card of their library any time, you may play the top card of their library, and you may spend mana as though it were mana of any color to cast spells this way.");
        $this->lands(0, 'Island', 3);
        $this->passUntil(Step::End, 2);
        [$below, $land, $top] = $this->onTop(1, ['Below', 'Creature — Bear', '', ['manaCost' => '{G}', 'power' => '2', 'toughness' => '2']], ['Field', 'Land', ''], ['Upmost', 'Sorcery', 'You gain 3 life.', ['manaCost' => '{R}{R}']]);
        $this->upkeep(3);
        $this->settle();
        $this->passUntil(Step::PrecombatMain, 3);
        $this->restore();
        $players = [['id' => $this->game->players[0]->id, 'name' => 'Alice'], ['id' => $this->game->players[1]->id, 'name' => 'Bob']];
        $panel = fn (int $seat): string => (string) json_encode(MatchMessageBuilder::actions(new MatchRecord('m1', MatchRecord::PLAYING, $players, $this->game), $players[$seat]['id']));
        $this->assertStringContainsString("Top of Bob's library: ", $panel(0));
        $this->assertStringContainsString('Upmost', $panel(0));
        $this->assertStringNotContainsString('Upmost', $panel(1));
        $this->assertSame([null, null], [$this->how($land), $this->how($below)]);
        $this->game->cast(0, $top, 0, [], $this->how($top));
        $this->settle();
        $this->game->playLand(0, $land, $this->how($land));
        $this->game->cast(0, $below, 0, [], $this->how($below));
        $this->settle();
        $this->assertSame([23, 0, 0], [$this->life(0), $this->game->objects[$land]->controller, $this->game->objects[$below]->controller]);
        $this->assertContains($top, $this->game->players[1]->graveyard);
        [$next] = $this->onTop(1, ['Later', 'Instant', 'You gain 3 life.', ['manaCost' => '{0}']]);
        $this->assertNotNull($this->how($next));
        $this->passUntil(Step::PrecombatMain, 4);
        $this->assertNull($this->how($next));
    }

    /** Plargg and Nassari: what the opponent chose can't be cast, and at most two of the others. */
    public function testAnOpponentKeepsOneOfTheExiledCardsFromYou(): void
    {
        $this->bear(0, 'Pair', 'At the beginning of your upkeep, each player exiles cards from the top of their library until they exile a nonland card. An opponent chooses a nonland card exiled this way. You may cast up to two spells from among the other cards exiled this way without paying their mana costs.');
        $this->passUntil(Step::End, 2);
        [$mine] = $this->onTop(0, ['Mine', 'Sorcery', 'You gain 3 life.', ['manaCost' => '{9}']]);
        [$theirs, $land] = $this->onTop(1, ['Theirs', 'Sorcery', 'You gain 5 life.', ['manaCost' => '{9}']], ['Field', 'Land', '']);
        $this->upkeep(3);
        $this->resolveOne();
        $this->restore();
        $this->assertSame(array_fill(0, 3, GameObject::EXILE), array_map($this->zone(...), [$mine, $theirs, $land]));
        $this->rejects(fn () => $this->game->take(1, [$land]));
        $this->game->take(1, [$mine]);
        $this->assertSame([null, null], [$this->how($mine), $this->how($land)]);
        $this->game->cast(0, $theirs, 0, [], $this->how($theirs));
        $this->settle();
        $this->assertSame([25, GameObject::EXILE, GameObject::EXILE], [$this->life(0), $this->zone($mine), $this->zone($land)]);
    }

    /** Kaya the Inexorable: one legendary spell each upkeep, from any of three places. */
    public function testALegendarySpellFromThreePlaces(): void
    {
        $legend = fn (string $name, string $zone, int $seat = 0): int => $this->bear($seat, $name, '', ['manaCost' => '{9}'], 'Legendary Creature — Bear', $zone);
        foreach ([GameObject::HAND, GameObject::GRAVEYARD, GameObject::EXILE] as $place) {
            $this->setUp();
            $this->does(substr('[−7]: You get an emblem with "At the beginning of your upkeep, you may cast a legendary spell from your hand, from your graveyard, or from among cards you own in exile without paying its mana cost."', strlen('[−7]: ')));
            $all = [$legend('Held', GameObject::HAND), $legend('Buried', GameObject::GRAVEYARD), $legend('Gone', GameObject::EXILE)];
            $not = [$legend('Foreign', GameObject::EXILE, 1), $this->bear(0, 'Plain', '', [], 'Creature — Bear', GameObject::HAND)];
            $this->upkeep(3);
            $this->resolveOne();
            $this->restore();
            $this->assertSame([null, null], array_map($this->how(...), $not));
            $one = array_values(array_filter($all, fn (int $id) => $this->zone($id) === $place))[0];
            $this->assertNotContains(null, array_map($this->how(...), $all));
            $this->game->cast(0, $one, 0, [], $this->how($one));
            foreach (array_diff($all, [$one]) as $other) {
                $this->assertNull($this->how($other));
            }
            $this->settle();
            $this->assertSame(GameObject::BATTLEFIELD, $this->zone($one));
        }
    }

    /** Ashiok, Nightmare Muse: face-up cards of an opponent, whatever exiled them. */
    public function testThreeSpellsOfAnOpponentFromExile(): void
    {
        $made = fn (int $seat): int => $this->made($seat, 'Sorcery', 'You gain 1 life.', ['manaCost' => '{9}'], GameObject::EXILE);
        $theirs = [$made(1), $made(1), $made(1), $made(1)];
        $mine = $made(0);
        $hidden = $made(1);
        $this->game->objects[$hidden]->exiledBy = 'face down';
        $spell = $this->made(0, 'Sorcery', 'You may cast up to three spells from among face-up cards your opponents own from exile without paying their mana costs.', [], GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->resolveOne();
        $this->restore();
        $this->assertSame([null, null], [$this->how($mine), $this->how($hidden)]);
        foreach (array_slice($theirs, 0, 3) as $id) {
            $this->game->cast(0, $id, 0, [], $this->how($id));
            $this->resolveOne();
        }
        $this->assertNull($this->how($theirs[3]));
        $this->settle();
        $this->assertSame(23, $this->life(0));
    }

    /** Darigaaz Reincarnated: three of your upkeeps later it is back, and again after it dies again. */
    public function testItComesBackWhenTheLastEggIsGone(): void
    {
        $dragon = $this->bear(0, 'Darigaaz', "Flying, trample, haste\nIf Darigaaz would die, instead exile it with three egg counters on it.\nAt the beginning of your upkeep, if this card is exiled with an egg counter on it, remove an egg counter from it. Then if this card has no egg counters on it, return it to the battlefield.");
        $this->dies($dragon);
        $this->assertSame([GameObject::EXILE, 3], [$this->zone($dragon), $this->counters($dragon, 'egg')]);
        foreach ([3 => 2, 5 => 1] as $turn => $eggs) {
            $this->passUntil(Step::PrecombatMain, $turn);
            $this->restore();
            $this->assertSame([GameObject::EXILE, $eggs], [$this->zone($dragon), $this->counters($dragon, 'egg')]);
        }
        $this->passUntil(Step::PrecombatMain, 7);
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($dragon), $this->counters($dragon, 'egg')]);
        // Exiled by something else it has no eggs, and stays there.
        $this->does('Exile target creature.', [$dragon]);
        $this->passUntil(Step::PrecombatMain, 11);
        $this->assertSame(GameObject::EXILE, $this->zone($dragon));
    }

    /** Senu, Keen-Eyed Protector: it joins an attack of a legendary creature that nothing blocks. */
    public function testItJoinsAnUnblockedAttackFromExile(): void
    {
        foreach (['Legendary Creature — Human' => true, 'Creature — Human' => false] as $type => $joins) {
            $this->setUp();
            $bird = $this->bear(0, 'Senu', "{T}, Exile CARDNAME: You gain 2 life and scry 2.\nWhen a legendary creature you control attacks and isn't blocked, if this card is exiled, put it onto the battlefield attacking.");
            $attacker = $this->bear(0, 'Assassin', '', [], $type);
            $this->uses($bird);
            if (($this->game->choiceAwaiting()['type'] ?? null) !== null) {
                $this->game->arrange(0, []);
                $this->settle();
            }
            $this->assertSame([22, GameObject::EXILE], [$this->life(0), $this->zone($bird)]);
            $this->restore();
            $this->attacks($attacker);
            $this->passUntil(Step::PostcombatMain, 1);
            $this->assertSame([$joins ? GameObject::BATTLEFIELD : GameObject::EXILE, $joins ? 16 : 18], [$this->zone($bird), $this->life(1)]);
        }
    }
}
