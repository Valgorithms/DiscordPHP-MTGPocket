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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/** Cards that need a rule of their own, each played out. */
final class OwnRulesTest extends CopyTestCase
{
    use PlaysItOut;

    private function emptyHand(int $seat = 0): void
    {
        foreach ($this->game->players[$seat]->hand as $id) {
            $this->game->objects[$id]->zone = GameObject::GONE;
        }
        $this->game->players[$seat]->hand = [];
    }

    /** Takes an offer and lets nothing else resolve yet, so that a card can be cast now. */
    private function accepts(int $seat = 0, string $says = 'accept'): void
    {
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $says);
        $this->restore();
    }

    private function name(int $id): string
    {
        return $this->game->objects[$id]->definition()->name;
    }

    /** Scion of the Ur-Dragon: it is the Dragon that was buried, for this turn. */
    public function testItBecomesTheDragonThatWasBuried(): void
    {
        $scion = $this->bear(0, 'Scion', "Flying\n{2}: Search your library for a Dragon permanent card and put it into your graveyard. If you do, CARDNAME becomes a copy of that card until end of turn. Then shuffle.", type: 'Legendary Creature — Dragon Avatar');
        $this->lands(0, 'Forest', 4);
        [$dragon, $elf] = $this->onTop(0, ['Wyrm', 'Creature — Dragon', 'Haste', ['power' => '7', 'toughness' => '6']], ['Elf', 'Creature — Elf']);
        $this->uses($scion);
        $this->rejects(fn () => $this->game->take(0, [$elf]));
        $this->takes([$dragon]);
        $this->assertSame([GameObject::GRAVEYARD, 'Wyrm', 7], [$this->zone($dragon), $this->name($scion), $this->game->power($this->game->objects[$scion])]);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame('Scion', $this->name($scion));
    }

    /** Shapeshifter's Marrow: only a creature card is buried and copied. */
    public function testTheEnchantmentBecomesTheirTopCreature(): void
    {
        foreach ([['Beast', 'Creature — Beast', GameObject::GRAVEYARD, 'Beast'], ['Spell', 'Instant', GameObject::HAND, 'Marrow']] as [$name, $type, $zone, $is]) {
            $this->setUp();
            $marrow = $this->bear(0, 'Marrow', "At the beginning of each opponent's upkeep, that player reveals the top card of their library. If it's a creature card, the player puts the card into their graveyard and CARDNAME becomes a copy of that card. (If it does, it loses this ability.)", type: 'Enchantment');
            [$top] = $this->onTop(1, [$name, $type]);
            $this->passUntil(Step::PrecombatMain, 2);
            $this->assertSame([$zone, $is, 0], [$this->zone($top), $this->name($marrow), $this->game->objects[$marrow]->controller]);
        }
    }

    /** Sin Prodder: an opponent may take the damage instead of letting you have the card. */
    public function testAnOpponentMayHaveTheCardBuried(): void
    {
        foreach ([[true, GameObject::GRAVEYARD, 16], [false, GameObject::HAND, 20]] as [$buries, $zone, $life]) {
            $this->setUp();
            $this->bear(0, 'Prodder', "Menace\nAt the beginning of your upkeep, reveal the top card of your library. Any opponent may have you put that card into your graveyard. If a player does, CARDNAME deals damage to that player equal to that card's mana value. Otherwise, put that card into your hand.");
            [$top] = $this->onTop(0, ['Top', 'Sorcery', '', ['manaCost' => '{4}']]);
            $this->passUntil(Step::Upkeep, 3);
            $this->settle();
            $this->rejects(fn () => $this->game->take(0, []));
            $this->takes($buries ? [$top] : [], 1);
            $this->assertSame([$zone, $life, 20], [$this->zone($top), $this->life(1), $this->life(0)]);
        }
    }

    /** Viral Spawning: it can be cast again while an opponent has three poison counters. */
    public function testItHasFlashbackWhileCorrupted(): void
    {
        $text = "Create a 3/3 green Phyrexian Beast creature token with toxic 1.\nCorrupted — As long as an opponent has three or more poison counters and CARDNAME is in your graveyard, it has flashback {2}{G}.";
        $spell = $this->bear(0, 'Spawning', $text, type: 'Sorcery', zone: GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 3);
        $this->game->players[1]->poison = 2;
        $this->assertNull($this->how($spell));
        $this->game->players[1]->poison = 3;
        $this->restore();
        $this->game->cast(0, $spell, 0, [], (string) $this->how($spell));
        $this->settle();
        $this->assertSame([GameObject::EXILE, 1], [$this->zone($spell), count($this->tokens(0))]);
        $this->assertCount(3, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->tapped));
    }

    /** Mirror-Mad Phantasm: its owner looks for the next one, and all before it is buried. */
    public function testThePhantasmComesBackAsAnother(): void
    {
        $text = "Flying\n{1}{U}: CARDNAME's owner shuffles it into their library. If that player does, they reveal cards from the top of that library until a card named CARDNAME is revealed. The player puts that card onto the battlefield and all other cards revealed this way into their graveyard.";
        $phantasm = $this->bear(0, 'Phantasm', $text);
        $this->lands(0, 'Island', 2);
        $library = count($this->game->players[0]->library);
        $this->uses($phantasm);
        $this->assertSame([GameObject::BATTLEFIELD, $library], [$this->zone($phantasm), count($this->game->players[0]->library) + count($this->game->players[0]->graveyard)]);
        $this->assertNotContains($phantasm, $this->game->players[0]->library);
    }

    /** Twinning Glass: a spell of the same name as one that was cast this turn. */
    public function testASpellOfTheSameNameIsFree(): void
    {
        $glass = $this->bear(0, 'Glass', '{1}, {T}: You may cast a spell from your hand without paying its mana cost if it has the same name as a spell that was cast this turn.', type: 'Artifact');
        $this->lands(0, 'Island', 1);
        $first = $this->bear(0, 'Twin', 'You gain 1 life.', ['manaCost' => '{0}'], 'Instant', GameObject::HAND);
        $twin = $this->bear(0, 'Twin', 'You gain 1 life.', ['manaCost' => '{5}'], 'Instant', GameObject::HAND);
        $other = $this->bear(0, 'Other', 'You gain 1 life.', ['manaCost' => '{5}'], 'Instant', GameObject::HAND);
        $this->game->cast(0, $first);
        $this->settle();
        $this->game->activate(0, $glass, 0);
        $this->resolveOne();
        if ($this->game->choiceAwaiting() !== null) {
            $this->accepts();
        }
        $this->assertNull($this->how($other));
        $this->game->cast(0, $twin, 0, [], (string) $this->how($twin));
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 22], [$this->zone($twin), $this->life(0)]);
    }

    /** Thought Dissector: an artifact, or X cards. */
    public function testUntilAnArtifactOrXCards(): void
    {
        foreach ([[3, GameObject::BATTLEFIELD, GameObject::GRAVEYARD, 2], [1, GameObject::LIBRARY, GameObject::BATTLEFIELD, 1]] as [$x, $found, $own, $buried]) {
            $this->setUp();
            $dissector = $this->bear(0, 'Dissector', '{X}, {T}: Target opponent reveals cards from the top of their library until an artifact card or X cards are revealed, whichever comes first. If an artifact card is revealed this way, put it onto the battlefield under your control and sacrifice CARDNAME. Put the rest of the revealed cards into that player\'s graveyard.', type: 'Artifact');
            $this->lands(0, 'Island', 3);
            [$deep, $relic] = $this->onTop(1, ['Deep', 'Artifact'], ['Relic', 'Artifact'], ['A', 'Instant'], ['B', 'Instant']);
            $this->uses($dissector, 0, ['p:1'], 0, $x);
            $this->assertSame([$found, $own, GameObject::LIBRARY], [$this->zone($relic), $this->zone($dissector), $this->zone($deep)]);
            $this->assertCount($buried, $this->game->players[1]->graveyard);
            $this->assertSame($x === 3 ? 0 : 1, $this->game->objects[$relic]->controller);
        }
    }

    /** Satoru, the Infiltrator: only when nothing was paid for any of them. */
    public function testDrawsWhenNothingWasPaidForThem(): void
    {
        $this->bear(0, 'Satoru', "Menace\nWhenever CARDNAME and/or one or more other nontoken creatures you control enter, if none of them were cast or no mana was spent to cast them, draw a card.");
        $drawn = function (callable $does): int {
            $before = count($this->game->players[0]->library);
            $does();
            $this->settle();

            return $before - count($this->game->players[0]->library);
        };
        $dead = $this->bear(0, 'Dead', zone: GameObject::GRAVEYARD);
        $this->assertSame(1, $drawn(fn () => $this->does('Return target creature card from your graveyard to the battlefield.', [$dead])));
        $free = $this->bear(0, 'Free', '', ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->assertSame(1, $drawn(fn () => $this->game->cast(0, $free)));
        $this->assertSame(0, $drawn(fn () => $this->does('Create a 1/1 white Human creature token.')));
        $this->lands(0, 'Forest', 2);
        $paid = $this->bear(0, 'Paid', zone: GameObject::HAND);
        $this->assertSame(0, $drawn(fn () => $this->game->cast(0, $paid)));
    }

    /** Goblin Test Pilot: chance aims, and never at what can't be targeted. */
    public function testChanceAims(): void
    {
        $hit = [];
        foreach (range(1, 12) as $seed) {
            $this->setUp();
            $pilot = $this->bear(0, 'Pilot', "Flying\n{T}: CARDNAME deals 2 damage to any target chosen at random.");
            $safe = $this->bear(1, 'Safe', 'Hexproof', ['toughness' => '1']);
            $this->game->objects[$pilot]->sick = false;
            $this->rejects(fn () => $this->game->activate(0, $pilot, 0, ['p:1']));
            $this->does(str_repeat('Shuffle your library. ', $seed));
            $this->uses($pilot);
            $hit[] = match (true) {
                $this->life(0) < 20 => 'you',
                $this->life(1) < 20 => 'them',
                default => $this->zone($pilot),
            };
            $this->assertSame(GameObject::BATTLEFIELD, $this->zone($safe));
        }
        $this->assertGreaterThan(1, count(array_unique($hit)));
    }

    /** Rift Elemental: the time counter of a permanent, or of a suspended card. */
    public function testATimeCounterFromASuspendedCard(): void
    {
        $rift = $this->bear(0, 'Rift', '{1}{R}, Remove a time counter from a permanent you control or suspended card you own: CARDNAME gets +2/+0 until end of turn.');
        $this->lands(0, 'Mountain', 6);
        $this->rejects(fn () => $this->game->activate(0, $rift, 0));
        $card = $this->bear(0, 'Later', "Suspend 2—{0}\nYou gain 5 life.", [], 'Sorcery', GameObject::HAND);
        $this->game->suspend(0, $card);
        $this->uses($rift);
        $this->assertSame([1, 4], [$this->game->objects[$card]->counter('time'), $this->game->power($this->game->objects[$rift])]);
        // The last one is gone: it can be cast right then.
        $this->game->activate(0, $rift, 0);
        $this->resolveOne();
        $this->restore();
        $this->game->cast(0, $card, 0, [], (string) $this->how($card));
        $this->settle();
        $this->assertSame([6, 25], [$this->game->power($this->game->objects[$rift]), $this->life(0)]);
        $this->rejects(fn () => $this->game->activate(0, $rift, 0));
    }

    /** Rhuk, Hexgold Nabber: all of it, as that creature attacks or dies. */
    public function testRhukTakesAllTheEquipment(): void
    {
        $rhuk = $this->bear(0, 'Rhuk', "Trample, haste\nWhenever an equipped creature you control other than CARDNAME attacks or dies, you may attach all Equipment attached to that creature to CARDNAME.");
        [$bare, $mate] = [$this->bear(0, 'Bare'), $this->bear(0, 'Mate')];
        $gear = array_map(fn (string $name) => $this->bear(0, $name, 'Equipped creature gets +1/+1.', type: 'Artifact — Equipment'), ['Sword', 'Shield']);
        foreach ($gear as $one) {
            $this->game->objects[$one]->attachedTo = $mate;
        }
        $this->dies($bare);
        $this->assertNull($this->game->choiceAwaiting());
        $this->dies($mate);
        $this->says('accept');
        $this->assertSame([$rhuk, $rhuk, 4], [...array_map(fn (int $id) => $this->game->objects[$id]->attachedTo, $gear), $this->game->power($this->game->objects[$rhuk])]);
    }

    /** Cheering Crowd: whose main phase it is may put the counter there, and gets the mana. */
    public function testWhoeverCheersGetsTheMana(): void
    {
        $crowd = $this->bear(0, 'Crowd', "At the beginning of each player's first main phase, that player may put a +1/+1 counter on CARDNAME. If they do, they add {C} for each counter on it.");
        $this->passUntil(Step::PrecombatMain, 2);
        $this->settle();
        $this->rejects(fn () => $this->says('accept'));
        $this->says('accept', 1);
        $this->assertSame([1, 0, 1], [$this->counters($crowd), $this->game->players[0]->manaPool->total(), $this->game->players[1]->manaPool->total()]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->settle();
        $this->says('accept');
        $this->assertSame([2, 2], [$this->counters($crowd), $this->game->players[0]->manaPool->total()]);
    }

    /** Akiri, Fearless Voyager: an Equipment comes off, and only then is the creature safe. */
    public function testAnEquipmentComesOffForIndestructible(): void
    {
        $akiri = $this->bear(0, 'Akiri', "Whenever you attack a player with one or more equipped creatures, draw a card.\n{W}: You may unattach an Equipment from a creature you control. If you do, tap that creature and it gains indestructible until end of turn.");
        $this->lands(0, 'Plains', 2);
        [$bare, $mate] = [$this->bear(0, 'Bare'), $this->bear(0, 'Mate')];
        [$sword, $loose] = array_map(fn (string $name) => $this->bear(0, $name, 'Equipped creature gets +1/+1.', type: 'Artifact — Equipment'), ['Sword', 'Loose']);
        $this->game->objects[$sword]->attachedTo = $mate;
        $this->uses($akiri);
        $this->rejects(fn () => $this->picks([$bare]));
        $this->picks([$mate]);
        $is = fn (int $id): array => [$this->game->objects[$id]->tapped, $this->game->hasKeyword($this->game->objects[$id], 'indestructible')];
        $this->assertSame([null, [true, true], [false, false]], [$this->game->objects[$sword]->attachedTo, $is($mate), $is($bare)]);
    }

    public function testAkiriDrawsForAnEquippedAttacker(): void
    {
        foreach ([true, false] as $wears) {
            $this->setUp();
            $this->bear(0, 'Akiri', 'Whenever you attack a player with one or more equipped creatures, draw a card.');
            $mate = $this->bear(0, 'Mate');
            $this->game->objects[$this->bear(0, 'Sword', 'Equipped creature gets +1/+1.', type: 'Artifact — Equipment')]->attachedTo = $wears ? $mate : null;
            $this->passUntil(Step::DeclareAttackers);
            $library = count($this->game->players[0]->library);
            $this->attacks($mate);
            $this->assertSame($wears ? 1 : 0, $library - count($this->game->players[0]->library));
        }
    }

    /** Suncleanser: no counters, and none to come while it is there. */
    public function testNoCountersWhileItIsThere(): void
    {
        $text = "When CARDNAME enters, choose one —\n• Remove all counters from target creature. It can't have counters put on it for as long as CARDNAME remains on the battlefield.\n• Target opponent loses all counters. That player can't get counters for as long as CARDNAME remains on the battlefield.";
        $big = $this->bear(1, 'Big');
        $this->game->objects[$big]->counters = ['+1/+1' => 3];
        $this->game->players[1]->poison = 4;
        $this->game->players[1]->energy = 2;
        $sun = $this->bear(0, 'Sun', $text, zone: GameObject::HAND, more: ['manaCost' => '{0}']);
        $this->game->cast(0, $sun);
        $this->settle();
        $this->game->chooseMode(0, 1);
        $this->settle();
        $this->assertSame([0, 0, 3], [$this->game->players[1]->poison, $this->game->players[1]->energy, $this->counters($big)]);
        $this->does('Each opponent gets two poison counters.');
        $this->assertSame(0, $this->game->players[1]->poison);
        $this->dies($sun);
        $this->does('Each opponent gets two poison counters.');
        $this->assertSame(2, $this->game->players[1]->poison);

        $sun = $this->bear(0, 'Sun', $text, zone: GameObject::HAND, more: ['manaCost' => '{0}']);
        $this->game->cast(0, $sun);
        $this->settle();
        $this->game->chooseMode(0, 0);
        $this->aims($big);
        $this->assertSame([0, 2], [$this->counters($big), $this->game->players[1]->poison]);
        $grows = 'Put a +1/+1 counter on target creature.';
        $this->does($grows, [$big]);
        $this->assertSame(0, $this->counters($big));
        $this->dies($sun);
        $this->does($grows, [$big]);
        $this->assertSame(1, $this->counters($big));
    }

    /** Tomik, Wielder of Law: two attackers at you or your planeswalkers. */
    public function testTwoAttackersCostThemLife(): void
    {
        foreach ([1 => 20, 2 => 17] as $many => $life) {
            $this->setUp();
            $this->bear(0, 'Tomik', "Affinity for planeswalkers\nFlying, vigilance\nWhenever an opponent attacks with creatures, if two or more of those creatures are attacking you and/or planeswalkers you control, that opponent loses 3 life and you draw a card.");
            $all = [$this->bear(1, 'A'), $this->bear(1, 'B')];
            $this->passUntil(Step::DeclareAttackers, 2);
            $this->game->declareAttackers(1, array_slice($all, 0, $many));
            $this->settle();
            $this->assertSame($life, $this->life(1));
        }
    }

    /** Heirloom Epic: creatures instead of mana. */
    public function testCreaturesPayForTheAbility(): void
    {
        $epic = $this->bear(0, 'Epic', "{4}, {T}: Draw a card. For each mana in this ability's activation cost, you may tap an untapped creature you control rather than pay that mana. Activate only as a sorcery.", type: 'Artifact');
        $this->lands(0, 'Forest', 1);
        $band = [$this->bear(0, 'A'), $this->bear(0, 'B')];
        $this->rejects(fn () => $this->game->activate(0, $epic, 0));
        $band[] = $this->bear(0, 'C');
        $library = count($this->game->players[0]->library);
        $this->uses($epic);
        $this->assertSame([1, true, true, true], [$library - count($this->game->players[0]->library), ...array_map(fn (int $id) => $this->game->objects[$id]->tapped, $band)]);
    }

    /** Honorable Passage: a red source pays for it. */
    public function testARedSourceIsDealtItsOwnDamage(): void
    {
        foreach ([['R', 16], ['B', 20]] as [$color, $life]) {
            $this->setUp();
            $source = $this->bear(1, 'Source', "{T}: CARDNAME deals 4 damage to target player.", ['colors' => [$color]]);
            $this->game->objects[$source]->sick = false;
            $id = $this->made(0, 'Instant', 'The next time a source of your choice would deal damage to any target this turn, prevent that damage. If damage from a red source is prevented this way, CARDNAME deals that much damage to the source\'s controller.', [], GameObject::HAND);
            $this->game->cast(0, $id, 0, ['p:0']);
            $this->settle();
            $this->answer($source);
            $this->game->priority = 1;
            $this->uses($source, 0, ['p:0'], 1);
            $this->assertSame([20, $life], [$this->life(0), $this->life(1)]);
        }
    }

    /** Storrev, Devkarin Lich: not one that was buried in this combat. */
    public function testNotACardBuriedThisCombat(): void
    {
        $storrev = $this->bear(0, 'Storrev', "Trample\nWhenever CARDNAME deals combat damage to a player or planeswalker, return to your hand target creature or planeswalker card in your graveyard that wasn't put there this combat.", ['power' => '4']);
        [$old, $mate] = [$this->bear(0, 'Old', zone: GameObject::GRAVEYARD), $this->bear(0, 'Mate')];
        $wall = $this->bear(1, 'Wall', '', ['toughness' => '5', 'power' => '5']);
        $early = $this->bear(0, 'Early');
        $this->dies($early);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$storrev, $mate]);
        $this->settle();
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$wall => $mate]);
        $this->passUntil(Step::CombatDamage);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($mate));
        $this->rejects(fn () => $this->aims($mate));
        $this->aims($early);
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD], [$this->zone($early), $this->zone($old)]);
    }

    /** Etrata, the Silencer: the third hit ends the game. */
    public function testTheThirdHitEndsTheGame(): void
    {
        foreach ([1 => null, 2 => 0] as $hits => $winner) {
            $this->setUp();
            $etrata = $this->bear(0, 'Etrata', "CARDNAME can't be blocked.\nWhenever CARDNAME deals combat damage to a player, exile target creature that player controls and put a hit counter on that card. That player loses the game if they own three or more exiled cards with hit counters on them. CARDNAME's owner shuffles CARDNAME into their library.");
            foreach (range(1, $hits) as $n) {
                $this->game->objects[$this->bear(1, "Hit {$n}", zone: GameObject::EXILE)]->counters = ['hit' => 1];
            }
            $this->game->objects[$this->bear(0, 'Mine', zone: GameObject::EXILE)]->counters = ['hit' => 1];
            $prey = $this->bear(1, 'Prey');
            $this->attacks($etrata);
            $this->passUntil(Step::CombatDamage);
            $this->settle();
            $this->assertSame([GameObject::EXILE, 1], [$this->zone($prey), $this->counters($prey, 'hit')]);
            $this->assertSame($winner, $this->game->winner);
            if ($winner === null) {
                $this->assertSame(GameObject::LIBRARY, $this->zone($etrata));
            }
        }
    }

    /** Gilgamesh, Master-at-Arms: any number of Equipment, and one of them on a Samurai. */
    public function testOneOfTheEquipmentIsPutOn(): void
    {
        [$bear, $sword, $axe] = $this->onTop(0, ['Bear'], ['Sword', 'Artifact — Equipment', 'Equipped creature gets +1/+1.'], ['Axe', 'Artifact — Equipment', 'Equipped creature gets +2/+2.']);
        $gilgamesh = $this->bear(0, 'Gilgamesh', "Whenever CARDNAME enters or attacks, look at the top six cards of your library. You may put any number of Equipment cards from among them onto the battlefield. Put the rest on the bottom of your library in a random order. When you put one or more Equipment onto the battlefield this way, you may attach one of them to a Samurai you control.", ['manaCost' => '{0}'], 'Legendary Creature — Human Samurai', GameObject::HAND);
        $this->bear(0, 'Other');
        $this->game->cast(0, $gilgamesh);
        $this->settle();
        $this->rejects(fn () => $this->game->take(0, [$bear]));
        $this->takes([$sword, $axe]);
        $this->picks([$axe]);
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($gilgamesh);
        }
        $this->assertSame([$gilgamesh, null, GameObject::BATTLEFIELD, GameObject::LIBRARY], [$this->game->objects[$axe]->attachedTo, $this->game->objects[$sword]->attachedTo, $this->zone($sword), $this->zone($bear)]);
    }

    /** Memory Vessel: seven cards each, and nothing from a hand until your next turn. */
    public function testTheHandIsForgottenForARound(): void
    {
        $vessel = $this->bear(0, 'Vessel', "{T}, Exile CARDNAME: Each player exiles the top seven cards of their library. Until your next turn, players may play cards they exiled this way, and they can't play cards from their hand. Activate only as a sorcery.", type: 'Artifact');
        [$mine] = $this->onTop(0, ['Mine', 'Instant', 'You gain 1 life.', ['manaCost' => '{0}']]);
        [$theirs] = $this->onTop(1, ['Theirs', 'Instant', 'You gain 1 life.', ['manaCost' => '{0}']]);
        $held = [$this->bear(0, 'Held', 'You gain 5 life.', ['manaCost' => '{0}'], 'Instant', GameObject::HAND), $this->bear(1, 'Held', 'You gain 5 life.', ['manaCost' => '{0}'], 'Instant', GameObject::HAND)];
        $exiled = count($this->game->exile);
        $this->uses($vessel);
        $this->assertCount($exiled + 15, $this->game->exile);
        $this->rejects(fn () => $this->game->cast(0, $held[0]));
        $this->assertNull($this->how($theirs));
        $this->game->cast(0, $mine, 0, [], (string) $this->how($mine));
        $this->settle();
        $this->passUntil(Step::PrecombatMain, 2);
        $this->rejects(fn () => $this->game->cast(1, $held[1]));
        $this->game->cast(1, $theirs, 0, [], (string) $this->how($theirs, 1));
        $this->settle();
        $this->assertSame([21, 21], [$this->life(0), $this->life(1)]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->game->cast(0, $held[0]);
        $this->settle();
        $this->assertSame(26, $this->life(0));
    }

    /** Niv-Mizzet Reborn: one card for each pair of colors, and exactly those. */
    public function testACardForEachColorPair(): void
    {
        $niv = $this->bear(0, 'Niv', "Flying\nWhen CARDNAME enters, reveal the top ten cards of your library. For each color pair, choose a card that's exactly those colors from among them. Put the chosen cards into your hand and the rest on the bottom of your library in a random order.", ['manaCost' => '{0}'], zone: GameObject::HAND);
        $card = fn (string $name, string ...$colors): array => [$name, 'Creature — Elf', '', ['colors' => $colors]];
        [$three, $one, $wu, $wu2, $br] = $this->onTop(0, $card('Three', 'W', 'U', 'B'), $card('One', 'W'), $card('Azorius', 'W', 'U'), $card('Senate', 'W', 'U'), $card('Rakdos', 'B', 'R'));
        $this->game->cast(0, $niv);
        $this->settle();
        $this->rejects(fn () => $this->game->take(0, [$wu, $wu2]));
        $this->rejects(fn () => $this->game->take(0, [$three]));
        $this->takes([$wu, $br]);
        $this->assertSame([GameObject::HAND, GameObject::HAND, GameObject::LIBRARY, GameObject::LIBRARY, GameObject::LIBRARY], array_map($this->zone(...), [$wu, $br, $wu2, $three, $one]));
    }

    /** Happily Ever After: five colors, six card types and no life lost. */
    public function testHappilyEverAfter(): void
    {
        foreach ([[20, true, 0], [19, true, null], [20, false, null]] as [$life, $land, $winner]) {
            $this->setUp();
            $this->bear(0, 'Ever', "At the beginning of your upkeep, if there are five colors among permanents you control, there are six or more card types among permanents you control and/or cards in your graveyard, and your life total is greater than or equal to your starting life total, you win the game.", type: 'Enchantment');
            $this->bear(0, 'Rainbow', '', ['colors' => ['W', 'U', 'B', 'R', 'G']], 'Artifact Creature — Golem');
            foreach (['Instant', 'Sorcery', ...$land ? ['Land'] : []] as $type) {
                $this->bear(0, $type, '', [], $type, GameObject::GRAVEYARD);
            }
            $this->game->players[0]->life = $life;
            $this->passUntil(Step::Upkeep, 3);
            $this->settle();
            $this->assertSame($winner, $this->game->winner);
        }
    }

    /** Aurelia's Vindicator: X as it is turned up says how many go, and they come back to hands. */
    public function testXIsPaidToTurnItUp(): void
    {
        $angel = $this->bear(0, 'Angel', "Flying, lifelink, ward {2}\nDisguise {X}{3}{W}\nWhen CARDNAME is turned face up, exile up to X other target creatures from the battlefield and/or creature cards from graveyards.\nWhen CARDNAME leaves the battlefield, return the exiled cards to their owners' hands.", zone: GameObject::HAND);
        $this->lands(0, 'Plains', 3);
        [$theirs, $dead, $spared] = [$this->bear(1, 'Theirs'), $this->bear(1, 'Dead', zone: GameObject::GRAVEYARD), $this->bear(1, 'Spared')];
        $this->game->cast(0, $angel, 0, [], 'morph');
        $this->settle();
        $this->lands(0, 'Plains', 6);
        $this->game->activate(0, $angel, 0, [], 2);
        $this->restore();
        $this->assertSame('Angel', $this->name($angel));
        $this->assertCount(9, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->tapped));
        $this->rejects(fn () => $this->aims($theirs, $dead, $spared));
        $this->aims($theirs, $dead);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD], array_map($this->zone(...), [$theirs, $dead, $spared]));
        $this->does('Destroy all creatures.');
        $this->assertSame([GameObject::HAND, GameObject::HAND, GameObject::GRAVEYARD], array_map($this->zone(...), [$theirs, $dead, $spared]));
    }

    /** Fugitive Codebreaker: less for each instant and sorcery card. */
    public function testItIsTurnedUpForLess(): void
    {
        $goblin = $this->bear(0, 'Goblin', "Prowess, haste\nDisguise {5}{R}. This cost is reduced by {1} for each instant and sorcery card in your graveyard.\nWhen CARDNAME is turned face up, discard your hand, then draw three cards.", zone: GameObject::HAND);
        $this->lands(0, 'Mountain', 3);
        $this->game->cast(0, $goblin, 0, [], 'morph');
        $this->settle();
        $this->lands(0, 'Mountain', 4);
        $this->bear(0, 'A', '', [], 'Instant', GameObject::GRAVEYARD);
        $this->bear(0, 'No', '', [], 'Artifact', GameObject::GRAVEYARD);
        $this->rejects(fn () => $this->game->activate(0, $goblin, 0));
        $this->bear(0, 'B', '', [], 'Sorcery', GameObject::GRAVEYARD);
        $held = $this->bear(0, 'Held', zone: GameObject::HAND);
        $this->uses($goblin);
        $this->assertSame(['Goblin', GameObject::GRAVEYARD, 3], [$this->name($goblin), $this->zone($held), count($this->game->players[0]->hand)]);
    }

    /** Weftwalking: the first spell of each player in their own turn. */
    public function testTheFirstSpellOfEachTurnIsFree(): void
    {
        $this->bear(1, 'Weft', 'The first spell each player casts during each of their turns may be cast without paying its mana cost.', type: 'Enchantment');
        $spell = fn (int $seat): int => $this->bear($seat, 'Spell', 'You gain 1 life.', ['manaCost' => '{5}'], 'Instant', GameObject::HAND);
        [$first, $second, $theirs] = [$spell(0), $spell(0), $spell(1)];
        $this->assertNull($this->how($theirs, 1));
        $this->game->cast(0, $first, 0, [], (string) $this->how($first));
        $this->settle();
        $this->assertSame([21, null], [$this->life(0), $this->how($second)]);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->priority = 0;
        $this->assertNull($this->how($second));
        $this->game->priority = 1;
        $this->game->cast(1, $theirs, 0, [], (string) $this->how($theirs, 1));
        $this->settle();
        $this->assertSame(21, $this->life(1));
    }

    /** Vraska, Betrayal's Sting: up to nine, and none for whoever has as many. */
    public function testPoisonUpToNine(): void
    {
        foreach ([[0, 9], [4, 9], [9, 9]] as [$has, $gets]) {
            $this->setUp();
            $vraska = $this->bear(0, 'Vraska', '[−9]: If target player has fewer than nine poison counters, they get a number of poison counters equal to the difference.', ['loyalty' => '9'], 'Legendary Planeswalker — Vraska');
            $this->game->objects[$vraska]->counters = ['loyalty' => 9];
            $this->game->players[1]->poison = $has;
            $this->uses($vraska, 0, ['p:1']);
            $this->assertSame([$gets, 0, null], [$this->game->players[1]->poison, $this->game->players[0]->poison, $this->game->winner]);
        }
    }

    /** Wild Pair: as much power and toughness together, however it is split. */
    public function testAPairOfTheSameSize(): void
    {
        $this->bear(0, 'Wild', 'Whenever a creature enters, if you cast it from your hand, you may search your library for a creature card with the same total power and toughness, put it onto the battlefield, then shuffle.', type: 'Enchantment');
        [$wide, $big] = $this->onTop(0, ['Wide', 'Creature — Wall', '', ['power' => '0', 'toughness' => '5']], ['Big', 'Creature — Elf', '', ['power' => '3', 'toughness' => '3']]);
        $spell = $this->bear(0, 'Lead', '', ['power' => '4', 'toughness' => '1', 'manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->rejects(fn () => $this->game->take(0, [$big]));
        $this->takes([$wide]);
        $this->assertSame([GameObject::BATTLEFIELD, null], [$this->zone($wide), $this->game->choiceAwaiting()]);
    }

    /** Silumgar Scavenger: haste for the creature it exploited, and for no other. */
    public function testHasteForWhatItExploited(): void
    {
        $bird = $this->bear(0, 'Bird', "Flying\nExploit\nWhenever another creature you control dies, put a +1/+1 counter on CARDNAME. It gains haste until end of turn if it exploited that creature.", ['manaCost' => '{0}'], zone: GameObject::HAND);
        [$food, $other] = [$this->bear(0, 'Food', more: ['power' => '0', 'toughness' => '1']), $this->bear(0, 'Other', more: ['power' => '5', 'toughness' => '5'])];
        $this->game->cast(0, $bird);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->says('accept');
        }
        $haste = fn (): array => [$this->counters($bird), $this->game->hasKeyword($this->game->objects[$bird], 'haste')];
        $this->assertSame([GameObject::GRAVEYARD, [1, true]], [$this->zone($food), $haste()]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->dies($other);
        $this->assertSame([2, false], $haste());
    }

    /** Case of the Uneaten Feast: creature spells from the graveyard for this turn. */
    public function testCreaturesAreCastFromTheGraveyard(): void
    {
        $case = $this->bear(0, 'Case', "Whenever a creature you control enters, you gain 1 life.\nTo solve — You've gained 5 or more life this turn.\nSolved — Sacrifice CARDNAME: Creature cards in your graveyard gain \"You may cast this card from your graveyard\" until end of turn.", type: 'Enchantment — Case');
        [$dead, $spell] = [$this->bear(0, 'Dead', more: ['manaCost' => '{0}'], zone: GameObject::GRAVEYARD), $this->bear(0, 'Spell', '', ['manaCost' => '{0}'], 'Instant', GameObject::GRAVEYARD)];
        $this->rejects(fn () => $this->game->activate(0, $case, 0));
        $this->does('You gain 5 life.');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertNull($this->how($dead));
        $this->uses($case);
        $this->assertNull($this->how($spell));
        $this->game->cast(0, $dead, 0, [], (string) $this->how($dead));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($dead), $this->zone($case)]);
    }

    /** Artificer's Hex; Unforge: whoever wears the Equipment. */
    public function testWhoeverWearsItIsHurt(): void
    {
        foreach ([true, false] as $worn) {
            $this->setUp();
            [$host, $other] = [$this->bear(1, 'Host'), $this->bear(1, 'Other')];
            $sword = $this->bear(1, 'Sword', 'Equipped creature gets +0/+1.', type: 'Artifact — Equipment');
            $this->game->objects[$sword]->attachedTo = $worn ? $host : null;
            $this->does('Destroy target Equipment. If that Equipment was attached to a creature, CARDNAME deals 2 damage to that creature.', [$sword], type: 'Instant');
            $this->assertSame([GameObject::GRAVEYARD, $worn ? GameObject::GRAVEYARD : GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$sword, $host, $other]));

            $this->setUp();
            [$host, $other] = [$this->bear(1, 'Host'), $this->bear(1, 'Other')];
            $sword = $this->bear(1, 'Sword', 'Equipped creature gets +0/+1.', type: 'Artifact — Equipment');
            $this->game->objects[$sword]->attachedTo = $worn ? $host : null;
            $this->on($sword, 'At the beginning of your upkeep, if enchanted Equipment is attached to a creature, destroy that creature.');
            $this->passUntil(Step::PrecombatMain, 3);
            $this->assertSame([GameObject::BATTLEFIELD, $worn ? GameObject::GRAVEYARD : GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$sword, $host, $other]));
        }
    }

    /** Rosheen, Roaring Prophet: two mana for each card with {X}, and only for {X}. */
    public function testCardsWithXMakeMana(): void
    {
        $rosheen = $this->bear(0, 'Rosheen', "When CARDNAME enters, mill six cards. You may put a card with {X} in its mana cost from among them into your hand.\n{T}: Reveal any number of cards with {X} in their mana cost in your hand. Add {C}{C} for each card revealed this way. Spend this mana only on costs that contain {X}.");
        $this->game->objects[$rosheen]->sick = false;
        $blaze = array_map(fn (string $name) => $this->bear(0, $name, 'CARDNAME deals X damage to any target.', ['manaCost' => '{X}{1}'], 'Sorcery', GameObject::HAND), ['A', 'B']);
        $plain = $this->bear(0, 'Plain', 'You gain 1 life.', ['manaCost' => '{2}'], 'Instant', GameObject::HAND);
        $this->uses($rosheen);
        $this->rejects(fn () => $this->picks([$plain]));
        $this->picks($blaze);
        $this->assertSame(4, array_sum(array_column($this->game->players[0]->manaPool->limited(), 'amount')));
        $this->rejects(fn () => $this->game->cast(0, $plain));
        $this->game->cast(0, $blaze[0], 3, ['p:1']);
        $this->settle();
        $this->assertSame(17, $this->life(1));
    }

    /** Security Rhox: only Treasures pay its other cost. */
    public function testOnlyTreasuresPayTheOtherCost(): void
    {
        $text = "You may pay {R}{G} rather than pay CARDNAME's mana cost. Spend only mana produced by Treasures to cast it this way.";
        $rhox = $this->bear(0, 'Rhox', $text, ['manaCost' => '{2}{R}{G}'], zone: GameObject::HAND);
        $this->lands(0, 'Mountain', 1);
        $this->lands(0, 'Forest', 1);
        $this->assertNull($this->how($rhox));
        $this->does('Create two Treasure tokens.');
        $ways = array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $rhox), 'how');
        $this->assertCount(2, $ways);
        $this->game->cast(0, $rhox, 0, [], (string) array_values(array_filter($ways, fn (string $how) => $how !== ''))[0]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($rhox), count($this->tokens(0))]);
        $this->assertSame([], array_filter($this->game->permanents(0), fn (GameObject $o) => $o->tapped));
    }

    /** Jegantha, the Wellspring: its mana pays for colors only. */
    public function testNoGenericManaIsPaid(): void
    {
        $jegantha = $this->bear(0, 'Jegantha', "{T}: Add {W}{U}{B}{R}{G}. This mana can't be spent to pay generic mana costs.");
        $this->game->objects[$jegantha]->sick = false;
        $spell = fn (string $cost): int => $this->bear(0, "Spell {$cost}", 'You gain 1 life.', ['manaCost' => $cost], 'Instant', GameObject::HAND);
        foreach (['{1}', '{W}{1}', '{X}{W}{W}'] as $cost) {
            $id = $spell($cost);
            $this->rejects(fn () => $this->game->cast(0, $id));
        }
        $this->lands(0, 'Plains', 2);
        // The lands pay what Jegantha can't, although they could pay for the colors too.
        $this->game->cast(0, $spell('{2}{W}{U}'));
        $this->settle();
        $this->assertSame([21, 3], [$this->life(0), array_sum(array_column($this->game->players[0]->manaPool->limited(), 'amount'))]);
        $id = $spell('{1}');
        $this->rejects(fn () => $this->game->cast(0, $id));
        $this->game->cast(0, $spell('{B}{R}'));
        $this->settle();
        $this->assertSame([22, 1], [$this->life(0), array_sum(array_column($this->game->players[0]->manaPool->limited(), 'amount'))]);
    }

    /** Thran Portal: a life for each mana. */
    public function testItsManaCostsLife(): void
    {
        $portal = $this->bear(0, 'Portal', "CARDNAME enters tapped unless you control two or fewer other lands.\nAs CARDNAME enters, choose a basic land type.\nCARDNAME is the chosen type in addition to its other types.\nMana abilities of CARDNAME cost an additional 1 life to activate.", ['manaCost' => ''], 'Land — Gate', GameObject::HAND);
        $this->game->playLand(0, $portal);
        $this->settle();
        $this->word('Island');
        $this->game->cast(0, $this->bear(0, 'Spell', 'Draw a card.', ['manaCost' => '{U}'], 'Instant', GameObject::HAND));
        $this->settle();
        $this->assertSame([19, true], [$this->life(0), $this->game->objects[$portal]->tapped]);
    }

    /** Dragonhawk, Fate's Tempest: damage for the cards that were not played. */
    public function testDamageForWhatIsStillExiled(): void
    {
        $hawk = $this->bear(0, 'Hawk', "Flying\nWhenever CARDNAME enters or attacks, exile the top X cards of your library, where X is the number of creatures you control with power 4 or greater. You may play those cards until your next end step. At the beginning of your next end step, CARDNAME deals 2 damage to each opponent for each of those cards that are still exiled.", ['power' => '5', 'toughness' => '5', 'manaCost' => '{0}'], zone: GameObject::HAND);
        $this->bear(0, 'Big', more: ['power' => '4']);
        $this->bear(0, 'Small');
        $this->bear(0, 'Long gone', zone: GameObject::EXILE);
        [$deep, $kept, $land] = $this->onTop(0, ['Deep'], ['Kept', 'Creature — Elf', '', ['manaCost' => '{9}']], ['Plot', 'Land']);
        $this->game->cast(0, $hawk);
        $this->settle();
        $this->assertSame([GameObject::LIBRARY, GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), [$deep, $kept, $land]));
        $this->game->playLand(0, $land);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame(18, $this->life(1));
    }

    /** Invasion of Alara: one of two cards is cast, one goes to the hand. */
    public function testOneIsCastAndOneIsKept(): void
    {
        [$deep, $second, $land, $big, $first] = $this->onTop(0, ['Deep'], ['Second', 'Instant', 'You gain 2 life.'], ['Plot', 'Land'], ['Big', 'Sorcery', '', ['manaCost' => '{5}']], ['First', 'Instant', 'You gain 4 life.']);
        $siege = $this->bear(0, 'Alara', "When CARDNAME enters, exile cards from the top of your library until you exile two nonland cards with mana value 4 or less. You may cast one of those two cards without paying its mana cost. Put one of them into your hand. Then put the other cards exiled this way on the bottom of your library in a random order.", ['manaCost' => '{0}', 'defense' => '7'], 'Battle — Siege', GameObject::HAND);
        $this->game->cast(0, $siege);
        $this->resolveOne();
        while ($this->game->choiceAwaiting() === null && $this->game->stack !== []) {
            $this->resolveOne();
        }
        $this->restore();
        $this->rejects(fn () => $this->game->take(0, [$big]));
        $this->game->take(0, [$first]);
        $this->restore();
        $this->assertSame([null, null], [$this->how($first), $this->how($land)]);
        $this->game->cast(0, $second, 0, [], (string) $this->how($second));
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD, GameObject::LIBRARY, GameObject::LIBRARY, GameObject::LIBRARY, 22], [...array_map($this->zone(...), [$first, $second, $land, $big, $deep]), $this->life(0)]);
    }

    /** Tomik, Orzhov Lawmage: one attacker for each planeswalker, and any number for a player. */
    public function testOneAttackerForEachPlaneswalker(): void
    {
        $this->bear(1, 'Tomik', "Flying\nPlaneswalkers you control have \"No more than one creature can attack this planeswalker each combat.\"\n{T}: Target creature with a +1/+1 counter on it gains flying until end of turn.");
        $walkers = array_map(fn (string $name) => $this->bear(1, $name, '[+1]: You gain 1 life.', ['loyalty' => '4'], 'Planeswalker — Jace'), ['Jace', 'Kaya']);
        foreach ($walkers as $id) {
            $this->game->objects[$id]->counters = ['loyalty' => 4];
        }
        $bears = [$this->bear(0, 'A'), $this->bear(0, 'B'), $this->bear(0, 'C'), $this->bear(0, 'D')];
        $this->passUntil(Step::DeclareAttackers);
        $this->rejects(fn () => $this->game->declareAttackers(0, $bears, [$bears[0] => $walkers[0], $bears[1] => $walkers[0]]));
        $this->game->declareAttackers(0, $bears, [$bears[0] => $walkers[0], $bears[1] => $walkers[1]]);
        $this->restore();
        $this->assertCount(4, $this->game->attackers);
    }

    /** Bane of the Living: an X in a morph cost is chosen as it is turned up. */
    public function testMorphWithAnX(): void
    {
        $bane = $this->bear(0, 'Bane', "Morph {X}{B}{B}\nWhen CARDNAME is turned face up, all creatures get -X/-X until end of turn.", ['power' => '4', 'toughness' => '3'], zone: GameObject::HAND);
        $this->lands(0, 'Swamp', 3);
        [$small, $big] = [$this->bear(1, 'Small'), $this->bear(1, 'Big', more: ['toughness' => '3'])];
        $this->game->cast(0, $bane, 0, [], 'morph');
        $this->settle();
        $this->lands(0, 'Swamp', 4);
        $this->rejects(fn () => $this->game->activate(0, $bane, 0, [], 3));
        $this->uses($bane, 0, [], 0, 2);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$bane, $small, $big]));
        $this->assertSame(1, $this->game->toughness($this->game->objects[$big]));
    }

    /** Chain of Vapor: whoever it happened to may send it on for a land, and so may the next. */
    public function testTheChainGoesOn(): void
    {
        $text = "Return target nonland permanent to its owner's hand. Then that permanent's controller may sacrifice a land of their choice. If the player does, they may copy CARDNAME and may choose a new target for that copy.";
        [$theirs, $mine] = [$this->bear(1, 'Theirs'), $this->bear(0, 'Mine')];
        $this->lands(1, 'Island', 1);
        $chain = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->game->cast(0, $chain, 0, ["o:{$theirs}"]);
        $this->settle();
        $this->assertSame([GameObject::HAND, 'optional_cost'], [$this->zone($theirs), $this->game->decision(1)]);
        $this->rejects(fn () => $this->accepts());
        $this->accepts(1);
        while ($this->game->decision(1) === 'optional_cost') {
            $this->accepts(1);
        }
        $this->assertCount(0, $this->game->permanents(1));
        $this->assertSame(1, $this->game->stack[array_key_last($this->game->stack)]['controller'] ?? null);
        $this->game->chooseTriggerTargets(1, ["o:{$mine}"]);
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($mine));
        // Without a land there is nothing to pay with.
        $this->assertNull($this->game->choiceAwaiting());
    }

    /** Shadowbane: a black source gives as much life. */
    public function testABlackSourceGivesLife(): void
    {
        foreach ([['B', 23], ['G', 20]] as [$color, $life]) {
            $this->setUp();
            $source = $this->bear(1, 'Source', '{T}: CARDNAME deals 3 damage to target creature.', ['colors' => [$color]]);
            $this->game->objects[$source]->sick = false;
            $mine = $this->bear(0, 'Mine');
            $this->does('The next time a source of your choice would deal damage to you and/or creatures you control this turn, prevent that damage. If damage from a black source is prevented this way, you gain that much life.', type: 'Instant');
            $this->answer($source);
            $this->game->priority = 1;
            $this->uses($source, 0, [$mine], 1);
            $this->assertSame([GameObject::BATTLEFIELD, $life], [$this->zone($mine), $this->life(0)]);
        }
    }
}
