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

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * More wordings that one card or two have: counters that are removed,
 * what waits until something leaves, costs that are at least so much, cards
 * without their abilities in a graveyard, and the like.
 *
 * @covers \MTGPocket\Game\WordingText
 * @covers \MTGPocket\Game\StandingText
 * @covers \MTGPocket\Game\Standing
 * @covers \MTGPocket\Game\Counters
 * @covers \MTGPocket\Game\LaterText
 * @covers \MTGPocket\Game\Later
 */
final class TrickyWordingsTest extends CopyTestCase
{
    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    private function says(string $option, int $seat = 0): void
    {
        $this->assertSame('optional_cost', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    private function word(string $word, int $seat = 0): void
    {
        $this->assertSame('word', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseWord($seat, $this->game->choiceAwaiting()['id'], $word);
        $this->settle();
    }

    private function uses(int $id, int $index = 0, array $targets = [], int $seat = 0): void
    {
        $this->game->activate($seat, $id, $index, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    private function attacks(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    /** @return string[] */
    private function sizes(int $seat): array
    {
        return array_map(fn (GameObject $o) => $this->game->power($o).'/'.$this->game->toughness($o), $this->tokens($seat));
    }

    /** Chandra, Fire Artisan; Protean Hydra: whatever takes them off. */
    public function testWhenCountersAreRemoved(): void
    {
        $chandra = $this->made(0, 'Planeswalker — Chandra', "Whenever one or more loyalty counters are removed from CARDNAME, she deals that much damage to target opponent or planeswalker.\n[+1]: You gain 1 life.\n[−3]: You gain 5 life.", ['loyalty' => '6']);
        $this->game->objects[$chandra]->addCounters('loyalty', 6 - $this->counters($chandra, 'loyalty'));
        $this->uses($chandra);
        $this->assertSame([21, 20, 7], [$this->life(0), $this->life(1), $this->counters($chandra, 'loyalty')]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->game->activate(0, $chandra, 1);
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->settle();
        $this->assertSame([26, 17, 4], [$this->life(0), $this->life(1), $this->counters($chandra, 'loyalty')]);

        $hydra = $this->bear(0, 'Hydra', "If damage would be dealt to CARDNAME, prevent that damage and remove that many +1/+1 counters from it.\nWhenever a +1/+1 counter is removed from CARDNAME, put two +1/+1 counters on it at the beginning of the next end step.", ['power' => '0', 'toughness' => '1']);
        $this->game->objects[$hydra]->addCounters('+1/+1', 5);
        $this->does('CARDNAME deals 2 damage to target creature.', [$hydra]);
        $this->assertSame([3, 0], [$this->counters($hydra), $this->game->objects[$hydra]->damage]);
        $this->passUntil(Step::End, 3);
        $this->settle();
        $this->assertSame(7, $this->counters($hydra));
    }

    /** Mysterio, Master of Illusion: only the tokens it made, and only once it leaves. */
    public function testExiledWhenItLeaves(): void
    {
        $this->bear(0, 'Goon', '', [], 'Creature — Villain');
        $this->does('Create a 1/1 white Soldier creature token.');
        $mysterio = $this->bear(0, 'Mysterio', 'When CARDNAME enters, create a 3/3 blue Illusion Villain creature token for each nontoken Villain you control. Exile those tokens when CARDNAME leaves the battlefield.', ['manaCost' => '{0}'], 'Creature — Villain', GameObject::HAND);
        $this->game->cast(0, $mysterio);
        $this->settle();
        $this->assertSame(['1/1', '3/3', '3/3'], $this->sizes(0));
        $this->restore();
        $this->does('Destroy target creature.', [$this->tokens(0)[1]->id]);
        $this->assertSame(['1/1', '3/3'], $this->sizes(0));
        $this->does("Return target creature to its owner's hand.", [$mysterio]);
        $this->assertSame(['1/1'], $this->sizes(0));
    }

    /** War Barge: this turn only. */
    public function testDestroyedWhenItLeavesThisTurn(): void
    {
        $text = "{0}: Target creature gains islandwalk until end of turn. When CARDNAME leaves the battlefield this turn, destroy that creature. It can't be regenerated.";
        [$barge, $other] = [$this->made(0, 'Artifact', $text), $this->made(0, 'Artifact', $text)];
        [$sailor, $lucky] = [$this->bear(1, 'Sailor', '{0}: Regenerate CARDNAME.'), $this->bear(1, 'Lucky')];
        $this->uses($barge, 0, [$sailor]);
        $this->uses($other, 0, [$lucky]);
        $this->does('Regenerate target creature.', [$sailor]);
        $this->settle();
        $this->does('Destroy target artifact.', [$barge]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($sailor), $this->zone($lucky)]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->does('Destroy target artifact.', [$other]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($lucky));
    }

    /** Yixlid Jailer: for as long as it is there. */
    public function testCardsInGraveyardsHaveNoAbilities(): void
    {
        $spell = $this->made(0, 'Sorcery', "Draw a card.\nFlashback {0}", [], GameObject::GRAVEYARD);
        $theirs = $this->bear(1, 'Ghoul', "{0}: Return CARDNAME from your graveyard to the battlefield.", [], 'Creature — Zombie', GameObject::GRAVEYARD);
        $this->assertContains($spell, array_column($this->game->plays(0), 'id'));
        $jailer = $this->bear(0, 'Jailer', 'Cards in graveyards lose all abilities.');
        $this->assertNotContains($spell, array_column($this->game->plays(0), 'id'));
        $this->assertArrayNotHasKey('regrow', $this->game->objects[$theirs]->printed()->altCosts);
        $this->does('Destroy target creature.', [$jailer]);
        $this->assertContains($spell, array_column($this->game->plays(0), 'id'));
        $this->assertArrayHasKey('regrow', $this->game->objects[$theirs]->printed()->altCosts);
    }

    /** Zabaz, the Glimmerwasp: one more, but not with any other counters. */
    public function testModularWithOneMore(): void
    {
        $this->bear(0, 'Zabaz', 'If a modular triggered ability would put one or more +1/+1 counters on a creature you control, that many plus one +1/+1 counters are put on it instead.', [], 'Artifact Creature — Insect');
        $worker = $this->bear(0, 'Worker', 'Modular 2', ['power' => '0', 'toughness' => '0', 'manaCost' => '{0}'], 'Artifact Creature — Construct', GameObject::HAND);
        $golem = $this->bear(0, 'Golem', '', [], 'Artifact Creature — Golem');
        $this->game->cast(0, $worker);
        $this->settle();
        $this->assertSame(2, $this->counters($worker));
        $this->does('Destroy target creature.', [$worker]);
        $this->game->chooseTriggerTargets(0, ["o:{$golem}"]);
        $this->settle();
        $this->assertSame(3, $this->counters($golem));
        $this->does('Put a +1/+1 counter on target creature.', [$golem]);
        $this->assertSame(4, $this->counters($golem));
    }

    /** Elvish Refueler: only in your own turn, and only the first of the turn. */
    public function testExhaustedOnceMore(): void
    {
        $elf = $this->bear(0, 'Elf', "Exhaust — {0}: Put a +1/+1 counter on CARDNAME.");
        $this->uses($elf);
        $this->rejects(fn () => $this->game->activate(0, $elf, 0));
        $refueler = $this->bear(0, 'Refueler', "During your turn, as long as you haven't activated an exhaust ability this turn, you may activate exhaust abilities as though they haven't been activated.");
        $this->rejects(fn () => $this->game->activate(0, $elf, 0));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->uses($elf);
        $this->assertSame(2, $this->counters($elf));
        $this->rejects(fn () => $this->game->activate(0, $elf, 0));
        $this->does('Destroy target creature.', [$refueler]);
        $this->passUntil(Step::PrecombatMain, 5);
        $this->rejects(fn () => $this->game->activate(0, $elf, 0));
    }

    /** Wonder Man, Hollywood Hero: twice in all, also in another turn. */
    public function testPoweredUpTwice(): void
    {
        $hero = $this->bear(0, 'Hero', "Power-up — {0}: Put two +1/+1 counters on CARDNAME.");
        $wonder = $this->bear(0, 'Wonder', 'Each power-up ability of permanents you control can be activated an additional time.');
        $this->uses($hero);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->uses($hero);
        $this->assertSame(4, $this->counters($hero));
        $this->restore();
        $this->rejects(fn () => $this->game->activate(0, $hero, 0));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($wonder));
    }

    /** Tapestry Warden. */
    public function testStationedByToughness(): void
    {
        $ship = $this->made(0, 'Artifact — Spacecraft', "Station (Tap another creature you control: Put charge counters equal to its power on this Spacecraft. Station only as a sorcery.)\n8+ | Flying");
        $wall = $this->bear(0, 'Wall', '', ['power' => '1', 'toughness' => '5']);
        $this->uses($ship);
        $this->assertSame([1, true], [$this->counters($ship, 'charge'), $this->game->objects[$wall]->tapped]);
        $this->game->objects[$wall]->tapped = false;
        $this->made(0, 'Enchantment', 'Each creature you control with toughness greater than its power stations permanents using its toughness rather than its power.');
        $this->uses($ship);
        $this->assertSame(6, $this->counters($ship, 'charge'));
    }

    /** Cavalry Master: only those that have it. */
    public function testFlankingTwice(): void
    {
        $knight = $this->bear(0, 'Knight', 'Flanking');
        $plain = $this->bear(0, 'Plain');
        $this->bear(0, 'Master', "Flanking\nOther creatures you control with flanking have flanking.");
        [$one, $two] = [$this->bear(1, 'One', '', ['power' => '1', 'toughness' => '5']), $this->bear(1, 'Two', '', ['power' => '1', 'toughness' => '5'])];
        $this->attacks($knight, $plain);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$one => $knight, $two => $plain]);
        $this->assertSame([3, 5], [$this->game->toughness($this->game->objects[$one]), $this->game->toughness($this->game->objects[$two])]);
    }

    /** Captive Audience: whoever casts it. */
    public function testItEntersUnderTheOpponentsControl(): void
    {
        $gift = $this->made(0, 'Enchantment', "CARDNAME enters under the control of an opponent of your choice.\nAt the beginning of your upkeep, you lose 2 life.", ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->cast(0, $gift);
        $this->settle();
        $this->assertSame([1, 0], [$this->game->objects[$gift]->controller, $this->game->objects[$gift]->owner]);
        $this->restore();
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)]);
    }

    /** Spikeshell Harrier: only someone who is ahead, and never below 1. */
    public function testSpeedIsReduced(): void
    {
        $text = "Return target creature or Vehicle an opponent controls to its owner's hand. If that opponent's speed is greater than each other player's speed, reduce that opponent's speed by 1. This effect can't reduce their speed below 1.";
        $this->game->players[1]->speed = 3;
        $this->game->players[0]->speed = 2;
        $this->does($text, [$this->bear(1, 'One')]);
        $this->assertSame([2, 2], [$this->game->players[0]->speed, $this->game->players[1]->speed]);
        $this->does($text, [$this->bear(1, 'Two')]);
        $this->assertSame([2, 2], [$this->game->players[0]->speed, $this->game->players[1]->speed]);
        $this->game->players[0]->speed = 0;
        $this->game->players[1]->speed = 1;
        $this->does($text, [$this->bear(1, 'Three')]);
        $this->assertSame([0, 1], [$this->game->players[0]->speed, $this->game->players[1]->speed]);
    }

    /** Tomik, Distinguished Advokist: against opponents only. */
    public function testLandsAreNoTargetsForOpponents(): void
    {
        $land = $this->made(0, 'Land', "{T}: Add {C}.");
        [$mine, $theirs] = [$this->made(0, 'Land', '', [], GameObject::GRAVEYARD), $this->made(1, 'Land', '', [], GameObject::GRAVEYARD)];
        $this->made(1, 'Creature', "Lands on the battlefield and land cards in graveyards can't be the targets of spells or abilities your opponents control.\nYour opponents can't play land cards from graveyards.");
        $destroy = $this->made(0, 'Instant', 'Destroy target land.', ['manaCost' => '{0}'], GameObject::HAND);
        $exile = $this->made(0, 'Instant', 'Exile target card from a graveyard.', ['manaCost' => '{0}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $destroy, 0, ["o:{$land}"]));
        $this->rejects(fn () => $this->game->cast(0, $exile, 0, ["o:{$mine}"]));
        $creature = $this->bear(1, 'Dead', '', [], 'Creature', GameObject::GRAVEYARD);
        $this->does('Exile target card from a graveyard.', [$creature]);
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($creature), $this->zone($theirs), $this->zone($land)]);
    }

    /** Warp World: each reveals as many as were theirs, tokens too. */
    public function testEveryPermanentIsReplaced(): void
    {
        $this->game->players[0]->library = $this->game->players[1]->library = [];
        foreach ([0, 1] as $seat) {
            foreach (range(1, 4) as $n) {
                $this->bear($seat, "Under{$n}", zone: GameObject::LIBRARY);
            }
        }
        [$mine, $theirs] = [array_values($this->game->players[0]->library), array_values($this->game->players[1]->library)];
        $borrowed = $this->bear(1, 'Borrowed');
        $this->game->objects[$borrowed]->controller = 0;
        $this->bear(0, 'One');
        $this->does('Create a 1/1 white Soldier creature token.');
        $this->does('Each player shuffles all permanents they own into their library, then reveals that many cards from the top of their library. Each player puts all artifact, creature, and land cards revealed this way onto the battlefield, then does the same for enchantment cards, then puts all cards revealed this way that weren\'t put onto the battlefield on the bottom of their library.');
        $this->assertCount(2, $this->game->permanents(0));
        $this->assertCount(1, $this->game->permanents(1));
        $this->assertCount(3, $this->game->players[0]->library);
        $this->assertCount(4, $this->game->players[1]->library);
        $this->assertCount(4, $mine);
        $this->assertCount(4, $theirs);
        $this->assertSame([], $this->tokens(0));
    }

    /** Over the Top: only what can be on the battlefield. */
    public function testAsManyAsNonlandPermanents(): void
    {
        $this->bear(0, 'One');
        $this->made(0, 'Artifact', '');
        $this->made(0, 'Land', '');
        $deep = $this->bear(0, 'Deep', zone: GameObject::LIBRARY);
        [$spell, $land] = [$this->made(0, 'Instant', 'Draw a card.', [], GameObject::LIBRARY), $this->made(0, 'Land', '', [], GameObject::LIBRARY)];
        $theirs = $this->bear(1, 'Theirs', zone: GameObject::LIBRARY);
        $this->does('Each player reveals a number of cards from the top of their library equal to the number of nonland permanents they control, puts all permanent cards they revealed this way onto the battlefield, and puts the rest into their graveyard.');
        $this->assertSame([GameObject::LIBRARY, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::LIBRARY], array_map($this->zone(...), [$deep, $spell, $land, $theirs]));
    }

    /** Hew the Entwood: any of them, lands tapped. */
    public function testLandsForArtifactsAndLands(): void
    {
        $lands = [$this->made(0, 'Land', ''), $this->made(0, 'Land', ''), $this->made(0, 'Land', '')];
        [$bear, $relic, $land] = [$this->bear(0, 'Hidden', zone: GameObject::LIBRARY), $this->made(0, 'Artifact', '', [], GameObject::LIBRARY), $this->made(0, 'Land', '', [], GameObject::LIBRARY)];
        $this->does('Sacrifice any number of lands. Reveal the top X cards of your library, where X is the number of lands sacrificed this way. Choose any number of artifact and/or land cards revealed this way. Put all nonland cards chosen this way onto the battlefield, then put all land cards chosen this way onto the battlefield tapped, then put the rest on the bottom of your library in a random order.');
        array_map(fn (int $land) => $this->answer($land), $lands);
        $this->rejects(fn () => $this->game->take(0, [$bear]));
        $this->game->take(0, [$relic]);
        $this->settle();
        $this->game->take(0, [$land]);
        $this->settle();
        $this->assertSame([GameObject::LIBRARY, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$bear, $relic, $land]));
        $this->assertSame([false, true, 3], [$this->game->objects[$relic]->tapped, $this->game->objects[$land]->tapped, count(array_filter(array_map($this->zone(...), $lands), fn (string $zone) => $zone === GameObject::GRAVEYARD))]);
    }

    /** Tears of Rage: those that attacked for its player, and only those. */
    public function testAttackersAreSacrificedLater(): void
    {
        [$one, $two, $home] = [$this->bear(0, 'One'), $this->bear(0, 'Two'), $this->bear(0, 'Home')];
        $spell = $this->made(0, 'Instant', "Cast this spell only during the declare attackers step.\nAttacking creatures you control get +X/+0 until end of turn, where X is the number of attacking creatures. Sacrifice those creatures at the beginning of the next end step.", ['manaCost' => '{0}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell));
        $this->attacks($one, $two);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame([4, 4, 2], array_map(fn (int $id) => $this->game->power($this->game->objects[$id]), [$one, $two, $home]));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, 12], [$this->zone($one), $this->zone($two), $this->zone($home), $this->life(1)]);
    }

    /** An opponent's spell in the attack of another: their attackers get nothing. */
    public function testOnlyOwnAttackersGetMore(): void
    {
        $attacker = $this->bear(0, 'One');
        $spell = $this->made(1, 'Instant', 'Attacking creatures you control get +1/+0 until end of turn.', ['manaCost' => '{0}'], GameObject::HAND);
        $this->attacks($attacker);
        $this->game->pass(0);
        $this->game->cast(1, $spell);
        $this->settle();
        $this->assertSame(2, $this->game->power($this->game->objects[$attacker]));
    }

    /** Talent of the Telepath: two with spell mastery, one without. */
    public function testSpellsFromAnOpponentsLibrary(): void
    {
        $text = "Target opponent reveals the top seven cards of their library. You may cast an instant or sorcery spell from among them without paying its mana cost. Then that player puts the rest into their graveyard.\nSpell mastery — If there are two or more instant and/or sorcery cards in your graveyard, you may cast up to two instant and/or sorcery spells from among the revealed cards instead of one.";
        foreach ([1, 2] as $most) {
            $spells = array_map(fn (int $n) => $this->made(1, 'Sorcery', "You gain {$n} life.", ['manaCost' => '{9}'], GameObject::LIBRARY), [1, 2, 3]);
            $bear = $this->bear(1, "Hidden{$most}", zone: GameObject::LIBRARY);
            $id = $this->made(0, 'Sorcery', $text, ['manaCost' => '{0}'], GameObject::HAND);
            $before = $this->life(0);
            $this->game->cast(0, $id, 0, ['p:1']);
            $this->resolveOne();
            $this->assertNotContains($bear, array_column($this->game->plays(0), 'id'));
            foreach (array_slice($spells, 0, $most) as $spell) {
                $how = array_column($this->game->plays(0), 'how', 'id')[$spell];
                $this->game->cast(0, $spell, 0, [], $how);
            }
            $this->assertNotContains($spells[2], array_column($this->game->plays(0), 'id'));
            $this->settle();
            $this->assertSame([$before + [1 => 1, 2 => 3][$most], GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->life(0), $this->zone($spells[2]), $this->zone($bear)]);
            $this->made(0, 'Instant', '', [], GameObject::GRAVEYARD);
        }
    }

    /** Glimpse of Tomorrow: Auras last, so that they have something to be put on. */
    public function testOnlyTheOwnPermanentsAreReplaced(): void
    {
        $this->game->players[0]->library = [];
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +1/+1.", [], GameObject::LIBRARY);
        $bear = $this->bear(0, 'Under', zone: GameObject::LIBRARY);
        $theirs = $this->bear(1, 'Theirs');
        $this->does('Create two 1/1 white Soldier creature tokens.');
        $this->does('Shuffle all permanents you own into your library, then reveal that many cards from the top of your library. Put all non-Aura permanent cards revealed this way onto the battlefield, then do the same for Aura cards, then put the rest on the bottom of your library in a random order.');
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($bear);
        }
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$aura, $bear, $theirs]));
        $this->assertSame($bear, $this->game->objects[$aura]->attachedTo);
        $this->assertSame([], $this->tokens(0));
    }

    /** Trinisphere: at least three, for everyone, unless it is tapped. */
    public function testSpellsCostAtLeastThree(): void
    {
        $sphere = $this->made(1, 'Artifact', 'As long as CARDNAME is untapped, each spell that would cost less than three mana to cast costs three mana to cast.');
        $lands = $this->lands(0, 'Forest', 4);
        $spell = $this->made(0, 'Sorcery', 'You gain 1 life.', ['manaCost' => '{G}'], GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame(1, count(array_filter($lands, fn (int $land) => ! $this->game->objects[$land]->tapped)));
        $free = $this->made(0, 'Sorcery', 'You gain 1 life.', ['manaCost' => '{0}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $free));
        $this->assertNotContains($free, array_column($this->game->plays(0), 'id'));
        $this->game->objects[$sphere]->tapped = true;
        $this->game->cast(0, $free);
        $this->settle();
        $this->assertSame(22, $this->life(0));
    }

    /** Trinisphere: what costs more stays as it is. */
    public function testDearSpellsCostNoMore(): void
    {
        $this->made(0, 'Artifact', 'As long as CARDNAME is untapped, each spell that would cost less than three mana to cast costs three mana to cast.');
        $lands = $this->lands(0, 'Forest', 5);
        $spell = $this->made(0, 'Sorcery', 'You gain 1 life.', ['manaCost' => '{3}{G}'], GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame(1, count(array_filter($lands, fn (int $land) => ! $this->game->objects[$land]->tapped)));
    }

    /** Carth the Lion: one more is put on, or one less taken off. */
    public function testLoyaltyAbilitiesCostOneMore(): void
    {
        $walker = $this->made(0, 'Legendary Planeswalker — Jace', "[+1]: You gain 1 life.\n[−3]: You gain 5 life.", ['loyalty' => '2', 'supertypes' => ['Legendary']]);
        $this->game->objects[$walker]->addCounters('loyalty', 2 - $this->game->objects[$walker]->counter('loyalty'));
        $this->rejects(fn () => $this->game->activate(0, $walker, 1));
        $carth = $this->bear(0, 'Carth', "Planeswalkers' loyalty abilities you activate cost an additional [+1] to activate.");
        $this->uses($walker, 1);
        $this->assertSame([25, GameObject::GRAVEYARD], [$this->life(0), $this->zone($walker)]);
        $other = $this->made(0, 'Legendary Planeswalker — Liliana', '[+1]: You gain 1 life.', ['loyalty' => '2', 'supertypes' => ['Legendary']]);
        $before = $this->game->objects[$other]->counter('loyalty');
        $this->uses($other);
        $this->assertSame($before + 2, $this->game->objects[$other]->counter('loyalty'));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($carth));
    }

    /** Odric, Blood-Cursed: each ability once. */
    public function testAsManyAsAbilitiesFound(): void
    {
        $text = 'Create X Blood tokens, where X is the number of abilities from among flying, first strike, double strike, deathtouch, haste, hexproof, indestructible, lifelink, menace, reach, trample, and vigilance found among creatures you control.';
        $this->bear(0, 'One', "Flying\nHaste");
        $this->bear(0, 'Two', "Flying\nReach\nDefender");
        $this->bear(1, 'Three', 'Trample');
        $this->does($text);
        $this->assertCount(3, $this->tokens(0));
    }

    /** Premature Burial: what came since the last own turn. */
    public function testEnteredSinceTheLastTurnEnded(): void
    {
        $text = 'Destroy target nonblack creature that entered since your last turn ended.';
        $old = $this->bear(1, 'Old');
        $this->passUntil(Step::PrecombatMain, 2);
        $clone = $this->made(1, 'Creature — Bear', '', ['name' => 'Newcomer', 'manaCost' => '{0}', 'power' => '2', 'toughness' => '2'], GameObject::HAND);
        $this->game->cast(1, $clone);
        $this->settle();
        $this->passUntil(Step::PrecombatMain, 3);
        $spell = $this->made(0, 'Sorcery', $text, ['manaCost' => '{0}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$old}"]));
        $this->game->cast(0, $spell, 0, ["o:{$clone}"]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($old), $this->zone($clone)]);
    }

    /** Bronze Bombshell: only a player who doesn't own it. */
    public function testSacrificedByAnotherPlayer(): void
    {
        $bomb = $this->bear(0, 'Bombshell', "When a player other than CARDNAME's owner controls it, that player sacrifices it. If the player does, CARDNAME deals 7 damage to the player.");
        $this->does('You gain 1 life.');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bomb));
        $gift = $this->made(0, 'Sorcery', 'Target opponent gains control of target creature you control.', ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->cast(0, $gift, 0, ['p:1', "o:{$bomb}"]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 21, 13], [$this->zone($bomb), $this->life(0), $this->life(1)]);
    }

    /** Magma Pummeler: as many as were taken off, not as much as was dealt. */
    public function testDamageForCountersTakenOff(): void
    {
        $text = "If damage would be dealt to CARDNAME while it has a +1/+1 counter on it, prevent that damage and remove that many +1/+1 counters from it. When one or more counters are removed from CARDNAME this way, it deals that much damage to any target.";
        $pummeler = $this->bear(0, 'Pummeler', $text);
        $this->game->objects[$pummeler]->addCounters('+1/+1', 3);
        $this->does('CARDNAME deals 2 damage to target creature.', [$pummeler]);
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->settle();
        $this->assertSame([1, 18], [$this->counters($pummeler), $this->life(1)]);
        $this->does('CARDNAME deals 2 damage to target creature.', [$pummeler]);
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->settle();
        $this->assertSame([0, 17, 0], [$this->counters($pummeler), $this->life(1), $this->game->objects[$pummeler]->damage]);
        $this->does('CARDNAME deals 1 damage to target creature.', [$pummeler]);
        $this->assertSame([17, 1], [$this->life(1), $this->game->objects[$pummeler]->damage]);
    }

    /** Mass Polymorph; Synthetic Destiny: as many as were exiled, tokens too. */
    public function testAsManyCreaturesAsWereExiled(): void
    {
        foreach ([
            'Exile all creatures you control, then reveal cards from the top of your library until you reveal that many creature cards. Put all creature cards revealed this way onto the battlefield, then shuffle the rest of the revealed cards into your library.' => false,
            'Exile all creatures you control. At the beginning of the next end step, reveal cards from the top of your library until you reveal that many creature cards, put all creature cards revealed this way onto the battlefield, then shuffle the rest of the revealed cards into your library.' => true,
        ] as $text => $later) {
            $deep = $this->bear(0, 'Deep'.(int) $later, zone: GameObject::LIBRARY);
            $second = $this->bear(0, 'Second'.(int) $later, zone: GameObject::LIBRARY);
            $this->made(0, 'Land', '', [], GameObject::LIBRARY);
            $first = $this->bear(0, 'First'.(int) $later, zone: GameObject::LIBRARY);
            $this->does('Create a 1/1 white Soldier creature token.');
            $gone = [$later ? $this->game->permanents(0)[0]->id : $this->bear(0, 'Gone')];
            $before = count(array_filter($this->game->permanents(0), $this->game->isCreature(...)));
            $this->does($text);
            if ($later) {
                $this->assertSame([], array_filter($this->game->permanents(0), $this->game->isCreature(...)));
                $this->does('Draw a card.');
                $this->assertSame(GameObject::HAND, $this->zone($first));
                $this->passUntil(Step::End);
                $this->settle();
                $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, 3, 3], [$this->zone($second), $this->zone($deep), $before, count(array_filter($this->game->permanents(0), $this->game->isCreature(...)))]);

                continue;
            }
            $this->assertSame([2, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::LIBRARY, GameObject::EXILE], [$before, $this->zone($first), $this->zone($second), $this->zone($deep), $this->zone($gone[0])]);
        }
    }

    /** Super-Adaptoid: only what it hasn't, and stays. */
    public function testAdaptsToAnother(): void
    {
        $robot = $this->bear(0, 'Adaptoid', "Haste\nWhenever CARDNAME attacks, choose another target creature. If that creature has haste and CARDNAME doesn't, put a haste counter on CARDNAME. Do the same for flying, first strike, double strike, deathtouch, indestructible, lifelink, menace, reach, trample, and vigilance.");
        $model = $this->bear(1, 'Model', "Haste\nFlying\nTrample\nDefender");
        $this->attacks($robot);
        $this->assertSame([0, 1, 1, 0], array_map(fn (string $kind) => $this->counters($robot, $kind), ['haste', 'flying', 'trample', 'reach']));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$robot], 'flying'));
    }

    /** Goblin Charbelcher. */
    public function testTwiceAsMuchForAMountain(): void
    {
        $gun = $this->made(0, 'Artifact', '{0}: Reveal cards from the top of your library until you reveal a land card. CARDNAME deals damage equal to the number of nonland cards revealed this way to any target. If the revealed land card was a Mountain, CARDNAME deals double that damage instead. Put the revealed cards on the bottom of your library in any order.');
        foreach (['Forest' => 18, 'Mountain' => 14] as $land => $life) {
            $this->made(0, "Basic Land — {$land}", '', ['name' => $land, 'supertypes' => ['Basic']], GameObject::LIBRARY);
            $cards = [$this->bear(0, "Up{$land}", zone: GameObject::LIBRARY), $this->bear(0, "Over{$land}", zone: GameObject::LIBRARY)];
            $this->uses($gun, 0, ['p:1']);
            for ($i = 0; $i < 3 && $this->game->choiceAwaiting() !== null; $i++) {
                $this->game->arrange(0, $this->game->choiceAwaiting()['cards'] ?? []);
                $this->settle();
            }
            $this->assertSame([$life, GameObject::LIBRARY], [$this->life(1), $this->zone($cards[0])]);
            $this->assertNotContains($cards[1], array_slice($this->game->players[0]->library, -3));
        }
    }

    /** Stomping Slabs: only with another of its name. */
    public function testDamageIfItsNameWasRevealed(): void
    {
        $text = 'Reveal the top seven cards of your library, then put those cards on the bottom of your library in any order. If a card named CARDNAME was revealed this way, CARDNAME deals 7 damage to any target.';
        foreach (['Other' => 20, 'Slabs' => 13] as $name => $life) {
            $this->made(0, 'Sorcery', '', ['name' => $name], GameObject::LIBRARY);
            $spell = $this->made(0, 'Sorcery', $text, ['name' => 'Slabs', 'manaCost' => '{0}'], GameObject::HAND);
            $this->game->cast(0, $spell, 0, ['p:1']);
            $this->settle();
            for ($i = 0; $i < 3 && $this->game->choiceAwaiting() !== null; $i++) {
                $this->game->arrange(0, $this->game->choiceAwaiting()['cards'] ?? []);
                $this->settle();
            }
            $this->assertSame($life, $this->life(1));
        }
    }

    /** Surtland Flinger. */
    public function testTwiceTheDamageForAGiant(): void
    {
        $text = "Haste\nWhenever CARDNAME attacks, you may sacrifice another creature. When you do, CARDNAME deals damage equal to the sacrificed creature's power to any target. If the sacrificed creature was a Giant, CARDNAME deals twice that much damage instead.";
        $flinger = $this->bear(0, 'Flinger', $text, ['power' => '0']);
        $giant = $this->bear(0, 'Giant', '', ['power' => '3', 'toughness' => '3'], 'Creature — Giant');
        $this->attacks($flinger);
        $this->says('accept');
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($giant);
        }
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->settle();
        $this->assertSame([14, GameObject::GRAVEYARD], [$this->life(1), $this->zone($giant)]);
    }

    /** Caravan Vigil. */
    public function testOntoTheBattlefieldInstead(): void
    {
        $text = "Search your library for a basic land card, reveal it, put it into your hand, then shuffle.\nMorbid — You may put that card onto the battlefield instead of putting it into your hand if a creature died this turn.";
        $this->game->players[0]->library = [];
        $forest = $this->made(0, 'Basic Land — Forest', '', ['name' => 'Forest', 'supertypes' => ['Basic']], GameObject::LIBRARY);
        $this->does($text);
        $this->assertSame(GameObject::HAND, $this->zone($forest));
        $this->does('Destroy target creature.', [$this->bear(1, 'Dead')]);
        $this->game->players[0]->library = [];
        $forest = $this->made(0, 'Basic Land — Forest', '', ['name' => 'Forest', 'supertypes' => ['Basic']], GameObject::LIBRARY);
        $this->does($text);
        $this->game->take(0, [$forest]);
        // And this one goes onto the battlefield.
        $this->game->take(0, [$forest]);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($forest));
    }

    /** Hit the Mother Lode: nothing when the card costs as much. */
    public function testTreasuresForTheDifference(): void
    {
        foreach ([[4, 6], [10, 6]] as [$cost, $treasures]) {
            $card = $this->bear(0, "Found{$cost}", '', ['manaCost' => "{{$cost}}"], zone: GameObject::LIBRARY);
            $this->does('Discover 10. If the discovered card\'s mana value is less than 10, create a number of tapped Treasure tokens equal to the difference.');
            $this->assertSame(GameObject::HAND, $this->zone($card));
            $this->assertCount($treasures, $this->tokens(0));
        }
        $this->assertTrue($this->tokens(0)[0]->tapped);
    }

    /** Urza's Rage: ten instead of three, whatever prevents it. */
    public function testKickedDamageCantBePrevented(): void
    {
        $text = "Kicker {G}\nThis spell can't be countered.\nCARDNAME deals 3 damage to any target. If this spell was kicked, instead it deals 10 damage to that permanent or player and the damage can't be prevented.";
        $shield = $this->made(1, 'Enchantment', 'Prevent all damage that would be dealt to you.');
        $this->lands(0, 'Forest', 1);
        foreach (['' => 20, 'kick' => 10] as $how => $life) {
            $spell = $this->made(0, 'Instant', $text, ['manaCost' => '{0}'], GameObject::HAND);
            $this->game->cast(0, $spell, 0, ['p:1'], $how);
            $this->settle();
            $this->assertSame($life, $this->life(1));
        }
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($shield));
    }

    /** Leader, Super-Genius: a card first, then it connives. */
    public function testDrawsBeforeItConnives(): void
    {
        $leader = $this->bear(0, 'Leader', 'If a creature you control would connive, instead you draw a card, then that creature connives.');
        $cards = count($this->game->players[0]->hand);
        $this->does('Target creature you control connives.', [$leader]);
        $this->game->discard(0, [$this->game->players[0]->hand[0]]);
        $this->settle();
        $this->assertCount($cards + 1, $this->game->players[0]->hand);
        $this->does('Destroy target creature.', [$leader]);
        $other = $this->bear(0, 'Other');
        $this->does('Target creature you control connives.', [$other]);
        $this->game->discard(0, [$this->game->players[0]->hand[0]]);
        $this->settle();
        $this->assertCount($cards + 1, $this->game->players[0]->hand);
    }

    /** Churning Reservoir: taken off, or gone with one on it. */
    public function testOnlyAfterOilWasLost(): void
    {
        $text = '{0}: Create a 1/1 red Phyrexian Goblin creature token. Activate only if an oil counter was removed from a permanent you controlled this turn or a permanent with an oil counter on it was put into a graveyard this turn.';
        $pool = $this->made(0, 'Artifact', $text);
        $oily = $this->bear(0, 'Oily', '{0}, Remove an oil counter from CARDNAME: You gain 1 life.');
        $this->does('Destroy target creature.', [$this->bear(1, 'Dry')]);
        $this->rejects(fn () => $this->game->activate(0, $pool, 0));
        $this->game->objects[$oily]->addCounters('oil', 1);
        $this->uses($oily);
        $this->uses($pool);
        $this->assertCount(1, $this->tokens(0));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->rejects(fn () => $this->game->activate(0, $pool, 0));
        $theirs = $this->bear(1, 'Greasy');
        $this->game->objects[$theirs]->addCounters('oil', 1);
        $this->does('Destroy target creature.', [$theirs]);
        $this->uses($pool);
        $this->assertCount(2, $this->tokens(0));
    }

    /** Ingenious Mastery: which cost was paid. */
    public function testWhichCostWasPaid(): void
    {
        $text = "You may pay {2}{U} rather than pay this spell's mana cost.\nIf the {2}{U} cost was paid, you draw three cards, then an opponent creates two Treasure tokens and they scry 2. If that cost wasn't paid, you draw X cards.";
        $this->lands(0, 'Island', 5);
        $spell = $this->made(0, 'Sorcery', $text, ['manaCost' => '{X}{2}{U}'], GameObject::HAND);
        $cards = count($this->game->players[0]->hand);
        $this->game->cast(0, $spell, 2);
        $this->settle();
        $this->assertCount($cards + 1, $this->game->players[0]->hand);
        $this->assertSame([], $this->tokens(1));
        $this->passUntil(Step::PrecombatMain, 3);
        $spell = $this->made(0, 'Sorcery', $text, ['manaCost' => '{X}{2}{U}'], GameObject::HAND);
        $cards = count($this->game->players[0]->hand);
        $this->game->cast(0, $spell, 0, [], array_values(array_filter(array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $spell), 'how'), fn (string $how) => $how !== ''))[0]);
        $this->settle();
        $this->assertCount($cards + 2, $this->game->players[0]->hand);
        $this->assertCount(2, $this->tokens(1));
        $this->assertSame(1, $this->game->choiceAwaiting()['seat'] ?? null);
    }

    /** Paranormal Analyst: the other of the two cards. */
    public function testTheCardThatWasNotManifested(): void
    {
        $this->bear(0, 'Analyst', 'Whenever you manifest dread, put a card you put into your graveyard this way into your hand.');
        [$one, $two] = [$this->bear(0, 'One', zone: GameObject::LIBRARY), $this->bear(0, 'Two', zone: GameObject::LIBRARY)];
        $this->does('Manifest dread.');
        $this->game->take(0, [$one]);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->game->take(0, [$two]);
            $this->settle();
        }
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND], [$this->zone($one), $this->zone($two)]);
    }

    /** Spoils of the Vault: a life for each card in its way. */
    public function testLifeForTheCardsInItsWay(): void
    {
        $wanted = $this->bear(0, 'Wanted', zone: GameObject::LIBRARY);
        $others = [$this->bear(0, 'Other', zone: GameObject::LIBRARY), $this->bear(0, 'Another', zone: GameObject::LIBRARY)];
        $this->does('Choose a card name. Reveal cards from the top of your library until you reveal a card with that name, then put that card into your hand. Exile all other cards revealed this way, and you lose 1 life for each of the exiled cards.');
        $this->word('Wanted');
        $this->assertSame([GameObject::HAND, GameObject::EXILE, GameObject::EXILE, 18], [$this->zone($wanted), $this->zone($others[0]), $this->zone($others[1]), $this->life(0)]);
    }

    /** Coiling Rebirth: a copy only of what isn't legendary, and only with the gift. */
    public function testCopyWithTheGift(): void
    {
        $text = "Gift a card\nReturn target creature card from your graveyard to the battlefield. Then if the gift was promised and that creature isn't legendary, create a token that's a copy of that creature, except it's 1/1.";
        foreach ([['', [], 0], ['gift', [], 1], ['gift', ['Legendary'], 1]] as $n => [$how, $supertypes, $tokens]) {
            $dead = $this->bear(0, "Dead{$n}", '', ['supertypes' => $supertypes, 'power' => '4'], ($supertypes === [] ? '' : 'Legendary ').'Creature — Bear', GameObject::GRAVEYARD);
            $spell = $this->made(0, 'Sorcery', $text, ['manaCost' => '{0}'], GameObject::HAND);
            $this->game->cast(0, $spell, 0, ["o:{$dead}"], $how === '' ? '' : array_values(array_filter(array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $spell), 'how'), fn (string $way) => $way !== ''))[0]);
            $this->settle();
            $this->assertSame(GameObject::BATTLEFIELD, $this->zone($dead));
            $this->assertCount($tokens, $this->tokens(0));
        }
        $this->assertSame(['1/1'], $this->sizes(0));
    }

    /** Blood Spatter Analysis: with the fifth stain it goes, and a creature comes back. */
    public function testStainsUntilThereAreFive(): void
    {
        $analysis = $this->made(0, 'Enchantment', 'Whenever one or more creatures die, mill a card and put a bloodstain counter on CARDNAME. Then sacrifice it if it has five or more bloodstain counters on it. When you do, return target creature card from your graveyard to your hand.');
        $dead = $this->bear(0, 'Dead', zone: GameObject::GRAVEYARD);
        $this->does('Destroy target creature.', [$this->bear(1, 'One')]);
        $this->assertSame([1, GameObject::GRAVEYARD], [$this->counters($analysis, 'bloodstain'), $this->zone($dead)]);
        $this->game->objects[$analysis]->addCounters('bloodstain', 3);
        $this->does('Destroy target creature.', [$this->bear(1, 'Two')]);
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, ["o:{$dead}"]);
            $this->settle();
        }
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], [$this->zone($analysis), $this->zone($dead)]);
    }

    /** Firion, Wild Rose Warrior: its copy is cheaper to put on, and gone after a turn. */
    public function testCopyOfAnEquipment(): void
    {
        $this->bear(0, 'Firion', "Whenever a nontoken Equipment you control enters, create a token that's a copy of it, except it has \"This Equipment's equip abilities cost {2} less to activate.\" Sacrifice that token at the beginning of the next upkeep.");
        $sword = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +2/+0.\nEquip {2}", ['name' => 'Sword', 'manaCost' => '{0}'], GameObject::HAND);
        $bear = $this->bear(0, 'Bearer');
        $this->game->cast(0, $sword);
        $this->settle();
        $this->assertCount(1, $this->tokens(0));
        $token = $this->tokens(0)[0]->id;
        $this->rejects(fn () => $this->game->activate(0, $sword, 0, ["o:{$bear}"]));
        $this->uses($token, 0, [$bear]);
        $this->assertSame(4, $this->game->power($this->game->objects[$bear]));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([[], GameObject::BATTLEFIELD], [$this->tokens(0), $this->zone($sword)]);
    }

    /** Dáin Ironfoot. */
    public function testAnAxeForSomeone(): void
    {
        $bear = $this->bear(0, 'Bearer');
        $this->does("When CARDNAME enters, create a colorless Equipment artifact token named Axe with \"Equipped creature gets +1/+0\" and equip {2}. When you do, attach it to target creature you control.\nWhenever CARDNAME attacks, each equipped attacking creature gains double strike until end of turn.", [], 0, ['power' => '3', 'toughness' => '3', 'name' => 'Dain'], 'Creature — Dwarf');
        $this->game->chooseTriggerTargets(0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame(['Axe', $bear, 3], [$this->tokens(0)[0]->name(), $this->tokens(0)[0]->attachedTo, $this->game->power($this->game->objects[$bear])]);
    }

    /** Rise and Shine: counters only on what became a creature. */
    public function testArtifactsBecomeCreatures(): void
    {
        $text = "Target noncreature artifact you control becomes a 0/0 artifact creature. Put four +1/+1 counters on each artifact that became a creature this way.\nOverload {0}";
        [$one, $two, $theirs] = [$this->made(0, 'Artifact', '', ['name' => 'One']), $this->made(0, 'Artifact', '', ['name' => 'Two']), $this->made(1, 'Artifact', '', ['name' => 'Three'])];
        $already = $this->made(0, 'Artifact Creature — Construct', '', ['power' => '1', 'toughness' => '1']);
        $this->does($text, [$one]);
        $this->assertSame([4, 0, 0, 0], array_map($this->counters(...), [$one, $two, $theirs, $already]));
        $this->assertSame('4/4', $this->game->power($this->game->objects[$one]).'/'.$this->game->toughness($this->game->objects[$one]));
        $spell = $this->made(0, 'Sorcery', $text, ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->cast(0, $spell, 0, [], 'overload');
        $this->settle();
        $this->assertSame([4, 4, 0, 0], array_map($this->counters(...), [$one, $two, $theirs, $already]));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertTrue($this->game->isCreature($this->game->objects[$two]));
    }

    /** Kuldotha Flamefiend. */
    public function testDividedAfterTheSacrifice(): void
    {
        $relic = $this->made(0, 'Artifact', '');
        [$one, $two] = [$this->bear(1, 'One'), $this->bear(1, 'Two')];
        $this->does('When CARDNAME enters, you may sacrifice an artifact. If you do, CARDNAME deals 4 damage divided as you choose among any number of targets.', [], 0, ['power' => '4', 'toughness' => '4'], 'Creature — Elemental');
        $this->says('accept');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($relic));
        $this->game->chooseTriggerTargets(0, ["o:{$one}", "o:{$two}", '-', '-']);
        $this->settle();
        $this->word('2');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($one), $this->zone($two)]);
    }

    /** Sunforger: found and cast at once, if it fits. */
    public function testCastFromTheLibrary(): void
    {
        $hammer = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +4/+0.\n{0}, Unattach CARDNAME: Search your library for a red or white instant card with mana value 4 or less and cast that card without paying its mana cost. Then shuffle.\nEquip {0}");
        $bear = $this->bear(0, 'Bearer');
        $this->uses($hammer, 1, [$bear]);
        $bolt = $this->made(0, 'Instant', 'CARDNAME deals 3 damage to any target.', ['manaCost' => '{3}{R}', 'colors' => ['R']], GameObject::LIBRARY);
        $dear = $this->made(0, 'Instant', 'You gain 9 life.', ['manaCost' => '{4}{R}', 'colors' => ['R']], GameObject::LIBRARY);
        $this->game->activate(0, $hammer, 0);
        $this->assertNull($this->game->objects[$hammer]->attachedTo);
        $this->resolveOne();
        $this->rejects(fn () => $this->game->take(0, [$dear]));
        $this->game->take(0, [$bolt]);
        $how = array_column($this->game->plays(0), 'how', 'id')[$bolt];
        $this->game->cast(0, $bolt, 0, ['p:1'], $how);
        $this->settle();
        $this->assertSame([17, GameObject::GRAVEYARD, GameObject::LIBRARY], [$this->life(1), $this->zone($bolt), $this->zone($dear)]);
    }

    /** Shape Anew; Reweave: what comes shares a type with what went. */
    public function testReplacedFromTheLibrary(): void
    {
        [$relic, $theirs] = [$this->made(1, 'Artifact', '', ['name' => 'Relic']), $this->bear(1, 'Theirs')];
        [$deep, $new, $bear] = [$this->made(1, 'Artifact', '', ['name' => 'Deep'], GameObject::LIBRARY), $this->made(1, 'Artifact', '', ['name' => 'New'], GameObject::LIBRARY), $this->bear(1, 'Hidden', zone: GameObject::LIBRARY)];
        $this->does('The controller of target artifact sacrifices it, then reveals cards from the top of their library until they reveal an artifact card. That player puts that card onto the battlefield, then shuffles all other cards revealed this way into their library.', [$relic]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, 1, GameObject::LIBRARY, GameObject::LIBRARY], [$this->zone($relic), $this->zone($new), $this->game->objects[$new]->controller, $this->zone($deep), $this->zone($bear)]);
        $this->game->players[1]->library = [];
        [$next, $other] = [$this->bear(1, 'Next', zone: GameObject::LIBRARY), $this->made(1, 'Artifact', '', [], GameObject::LIBRARY)];
        $this->does("Target permanent's controller sacrifices it. If the player does, they reveal cards from the top of their library until they reveal a permanent card that shares a card type with the sacrificed permanent, put that card onto the battlefield, then shuffle.", [$theirs]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::LIBRARY], [$this->zone($theirs), $this->zone($next), $this->zone($other)]);
    }

    /** Plunge into Darkness: as many cards as life was paid. */
    public function testLifeForCardsSeen(): void
    {
        $cards = [$this->bear(0, 'One', zone: GameObject::LIBRARY), $this->bear(0, 'Two', zone: GameObject::LIBRARY), $this->bear(0, 'Three', zone: GameObject::LIBRARY)];
        $this->does('Pay any amount of life, then look at that many cards from the top of your library. Put one of those cards into your hand and exile the rest.');
        $this->word('2');
        $this->game->take(0, [$cards[1]]);
        $this->settle();
        $this->assertSame([18, GameObject::LIBRARY, GameObject::HAND, GameObject::EXILE], [$this->life(0), ...array_map($this->zone(...), $cards)]);
    }

    /** Scout's Warning: one creature card, as if it had flash. */
    public function testTheNextCreatureHasFlash(): void
    {
        $warning = $this->made(0, 'Instant', "The next creature card you play this turn can be played as though it had flash.\nDraw a card.", ['manaCost' => '{0}'], GameObject::HAND);
        [$one, $two, $spell] = [$this->bear(0, 'One', '', ['manaCost' => '{0}'], zone: GameObject::HAND), $this->bear(0, 'Two', '', ['manaCost' => '{0}'], zone: GameObject::HAND), $this->made(0, 'Sorcery', 'You gain 1 life.', ['manaCost' => '{0}'], GameObject::HAND)];
        $this->passUntil(Step::End);
        $this->rejects(fn () => $this->game->cast(0, $one));
        $this->game->cast(0, $warning);
        $this->settle();
        $this->rejects(fn () => $this->game->cast(0, $spell));
        $this->game->cast(0, $one);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($one));
        $this->rejects(fn () => $this->game->cast(0, $two));
    }

    /** Captain America, Living Legend: only the first time each turn. */
    public function testUntappedTheFirstTime(): void
    {
        $this->bear(0, 'Captain', "Whenever a creature you control becomes tapped during your turn, if it's the first time that creature has become tapped this turn, untap it.");
        $bear = $this->bear(0, 'Tapper', '{T}: You gain 1 life.');
        $this->uses($bear);
        $this->assertFalse($this->game->objects[$bear]->tapped);
        $this->uses($bear);
        $this->assertTrue($this->game->objects[$bear]->tapped);
        $this->assertSame(22, $this->life(0));
    }

    /** Gimli, Mournful Avenger: the third time, and only then. */
    public function testFightsTheThirdTime(): void
    {
        $gimli = $this->bear(0, 'Gimli', "CARDNAME has indestructible as long as two or more creatures died under your control this turn.\nWhenever another creature you control dies, put a +1/+1 counter on CARDNAME. When this ability resolves for the third time this turn, CARDNAME fights up to one target creature you don't control.");
        $foe = $this->bear(1, 'Foe', '', ['power' => '9', 'toughness' => '5']);
        foreach ([1, 2, 3] as $n) {
            $this->assertSame($n === 3, $this->game->hasKeyword($this->game->objects[$gimli], 'indestructible'));
            $this->does('Destroy target creature.', [$this->bear(0, "Dead{$n}")]);
        }
        $this->game->chooseTriggerTargets(0, ["o:{$foe}"]);
        $this->settle();
        $this->assertSame([3, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->counters($gimli), $this->zone($gimli), $this->zone($foe)]);
    }

    /** Creepy Puppeteer: with exactly one other attacker. */
    public function testWithExactlyOneOther(): void
    {
        $text = "Haste\nWhenever CARDNAME attacks, if you attacked with exactly one other creature this combat, you may have that creature's base power and toughness become 4/3 until end of turn.";
        [$puppeteer, $bear, $third] = [$this->bear(0, 'Puppeteer', $text), $this->bear(0, 'Puppet'), $this->bear(0, 'Third')];
        $this->attacks($puppeteer, $bear);
        $this->says('accept');
        $this->assertSame([4, 2, 2], array_map(fn (int $id) => $this->game->power($this->game->objects[$id]), [$bear, $puppeteer, $third]));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->attacks($puppeteer, $bear, $third);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(2, $this->game->power($this->game->objects[$bear]));
    }

    /** Faith's Shield: everything at 5 life. */
    public function testFatefulHour(): void
    {
        $text = "Target permanent you control gains protection from the color of your choice until end of turn.\nFateful hour — If you have 5 or less life, instead you and each permanent you control gain protection from the color of your choice until end of turn.";
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $this->does($text, [$one]);
        $this->word('R');
        $this->assertSame([1, 0], array_map(fn (int $id) => count(preg_grep('/^protection from /', $this->game->keywords($this->game->objects[$id]))), [$one, $two]));
        $this->game->players[0]->life = 5;
        $this->does($text, [$one]);
        $this->word('B');
        $this->assertSame([2, 1], array_map(fn (int $id) => count(preg_grep('/^protection from /', $this->game->keywords($this->game->objects[$id]))), [$one, $two]));
        $bolt = $this->made(1, 'Instant', 'CARDNAME deals 3 damage to any target.', ['manaCost' => '{0}', 'colors' => ['B']], GameObject::HAND);
        $this->game->pass(0);
        $this->rejects(fn () => $this->game->cast(1, $bolt, 0, ['p:0']));
    }

    /** Krang & Shredder: one of the cards, once something is gone. */
    public function testOneOfTheirCards(): void
    {
        $text = "Whenever CARDNAME enters or attacks, each opponent exiles cards from the top of their library until they exile a nonland card.\nDisappear — At the beginning of your end step, if a permanent left the battlefield under your control this turn, you may cast a card exiled with CARDNAME without paying its mana cost.";
        $spell = $this->made(1, 'Sorcery', 'You gain 4 life.', ['manaCost' => '{7}'], GameObject::LIBRARY);
        $this->does($text, [], 0, ['power' => '5', 'toughness' => '4'], 'Creature — Ninja');
        $this->assertSame(GameObject::EXILE, $this->zone($spell));
        $this->does('Destroy target creature.', [$this->bear(0, 'Gone')]);
        $this->passUntil(Step::End);
        for ($i = 0; $i < 3 && ! in_array($spell, array_column($this->game->plays(0), 'id'), true); $i++) {
            $this->resolveOne();
        }
        $this->game->cast(0, $spell, 0, [], array_column($this->game->plays(0), 'how', 'id')[$spell]);
        $this->settle();
        $this->assertSame([24, 20], [$this->life(0), $this->life(1)]);
    }

    /** Jhoira, Weatherlight Corsair: under the player's control, at a price in life. */
    public function testTakenFromAnOpponentsLibrary(): void
    {
        [$deep, $relic, $bear] = [$this->bear(1, 'Deep', zone: GameObject::LIBRARY), $this->made(1, 'Artifact', '', ['manaCost' => '{3}'], GameObject::LIBRARY), $this->bear(1, 'Above', zone: GameObject::LIBRARY)];
        $jhoira = $this->made(0, 'Creature — Human', "When CARDNAME enters, target opponent reveals cards from the top of their library until they reveal a historic permanent card. You put that card onto the battlefield under your control and lose life equal to that permanent's mana value. That player puts the rest of the revealed cards on the bottom of their library in a random order.", ['power' => '4', 'toughness' => '4', 'manaCost' => '{0}'], GameObject::HAND);
        $this->game->cast(0, $jhoira);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0, 17, 20], [$this->zone($relic), $this->game->objects[$relic]->controller, $this->life(0), $this->life(1)]);
        $this->assertSame([$deep, $bear], [end($this->game->players[1]->library), $this->game->players[1]->library[0]]);
    }

    /** Grist, Voracious Larva: only from the graveyard. */
    public function testEnteredFromTheGraveyard(): void
    {
        $grist = $this->bear(0, 'Grist', "Whenever CARDNAME or another creature you control enters, if it entered from your graveyard or you cast it from your graveyard, you may pay {0}. If you do, you gain 3 life.");
        $this->does('Create a 1/1 white Soldier creature token.');
        $this->assertNull($this->game->choiceAwaiting());
        $dead = $this->bear(0, 'Dead', zone: GameObject::GRAVEYARD);
        $this->does('Return target creature card from your graveyard to the battlefield.', [$dead]);
        $this->says('accept');
        $this->assertSame([23, GameObject::BATTLEFIELD], [$this->life(0), $this->zone($grist)]);
    }

    /** Pendant of Prosperity: both of them draw. */
    public function testItsOwnerDrawsToo(): void
    {
        $pendant = $this->made(0, 'Artifact', "CARDNAME enters under the control of an opponent of your choice.\n{0}, {T}: Draw a card, then you may put a land card from your hand onto the battlefield. CARDNAME's owner draws a card, then that player may put a land card from their hand onto the battlefield.", ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->cast(0, $pendant);
        $this->settle();
        $this->passUntil(Step::PrecombatMain, 2);
        $land = $this->made(0, 'Land', '', [], GameObject::HAND);
        [$mine, $theirs] = [count($this->game->players[0]->hand), count($this->game->players[1]->hand)];
        $this->uses($pendant, 0, [], 1);
        $this->says('decline', 1);
        $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$land]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($land), $this->game->objects[$land]->controller]);
        $this->assertSame([$mine, $theirs + 1], [count($this->game->players[0]->hand), count($this->game->players[1]->hand)]);
    }

    /** Once and Future: both to the hand with three green mana. */
    public function testBothToTheHandInstead(): void
    {
        $text = "Return target card from your graveyard to your hand. Put up to one other target card from your graveyard on top of your library. Exile CARDNAME.\nAdamant — If at least three green mana was spent to cast this spell, instead return those cards to your hand and exile CARDNAME.";
        foreach (['Forest' => GameObject::HAND, 'Island' => GameObject::LIBRARY] as $land => $zone) {
            $this->lands(0, $land, 3);
            [$one, $two] = [$this->bear(0, "One{$land}", zone: GameObject::GRAVEYARD), $this->bear(0, "Two{$land}", zone: GameObject::GRAVEYARD)];
            $spell = $this->made(0, 'Instant', $text, ['manaCost' => '{3}'], GameObject::HAND);
            $this->game->cast(0, $spell, 0, ["o:{$one}", "o:{$two}"]);
            $this->settle();
            $this->assertSame([GameObject::HAND, $zone, GameObject::EXILE], [$this->zone($one), $this->zone($two), $this->zone($spell)]);
        }
        $this->lands(0, 'Forest', 3);
        $one = $this->bear(0, 'Alone', zone: GameObject::GRAVEYARD);
        $spell = $this->made(0, 'Instant', $text, ['manaCost' => '{3}'], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ["o:{$one}", '-']);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::EXILE], [$this->zone($one), $this->zone($spell)]);
    }

    /** Abundance: the next card of the kind that was chosen, instead of a draw. */
    public function testDrawsWhatWasChosen(): void
    {
        $this->made(0, 'Enchantment', 'If you would draw a card, you may instead choose land or nonland and reveal cards from the top of your library until you reveal a card of the chosen kind. Put that card into your hand and put all other cards revealed this way on the bottom of your library in any order.');
        [$bear, $land] = [$this->bear(0, 'Wanted', zone: GameObject::LIBRARY), $this->made(0, 'Land', '', [], GameObject::LIBRARY)];
        $this->does('Draw a card.');
        $this->says('accept');
        $this->word('Nonland');
        $this->assertSame([GameObject::HAND, GameObject::LIBRARY, $land], [$this->zone($bear), $this->zone($land), $this->game->players[0]->library[0]]);
        $this->does('Draw a card.');
        $top = end($this->game->players[0]->library);
        $this->says('decline');
        $this->assertSame(GameObject::HAND, $this->zone($top));
    }

    /** Breeches, the Blastmaker: with the second spell of a turn. */
    public function testACoinForTheSecondSpell(): void
    {
        $this->bear(0, 'Breeches', "Whenever you cast your second spell each turn, you may sacrifice an artifact. If you do, flip a coin. When you win the flip, copy that spell. You may choose new targets for the copy. When you lose the flip, CARDNAME deals damage equal to that spell's mana value to any target.");
        [$one, $two] = [$this->made(0, 'Artifact', ''), $this->made(0, 'Artifact', '')];
        $this->lands(0, 'Forest', 3);
        $this->does('You gain 1 life.');
        $spell = $this->made(0, 'Sorcery', 'You gain 5 life.', ['manaCost' => '{3}'], GameObject::HAND);
        $this->game->cast(0, $spell);
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, ['p:1']);
        }
        $this->settle();
        $this->says('accept');
        for ($i = 0; $i < 3 && $this->game->choiceAwaiting() !== null; $i++) {
            $this->answer($one);
        }
        // 26 and 17 when it was lost, 31 and 20 when it was won.
        $this->assertContains([$this->life(0), $this->life(1)], [[26, 17], [31, 20]]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($one), $this->zone($two)]);
    }

    /** Ambitious Augmenter: only what had counters, with all of them. */
    public function testCountersGoOnToAToken(): void
    {
        $text = "When CARDNAME dies, if it had one or more counters on it, create a 0/0 green and blue Fractal creature token, then put CARDNAME's counters on that token.";
        $this->does('Destroy target creature.', [$this->bear(0, 'Bare', $text)]);
        $this->assertSame([], $this->tokens(0));
        $turtle = $this->bear(0, 'Turtle', $text);
        $this->game->objects[$turtle]->addCounters('+1/+1', 3);
        $this->does('Destroy target creature.', [$turtle]);
        $this->assertSame(['3/3'], $this->sizes(0));
    }

    /** Farsight Ritual: eight cards with the bargain. */
    public function testMoreCardsWithABargain(): void
    {
        $text = "Bargain\nLook at the top four cards of your library. If this spell was bargained, look at the top eight cards of your library instead. Put two of them into your hand and the rest on the bottom of your library in a random order.";
        foreach (['' => 4, 'bargain' => 8] as $how => $seen) {
            $this->made(0, 'Artifact', '');
            $spell = $this->made(0, 'Instant', $text, ['manaCost' => '{0}'], GameObject::HAND);
            $ways = array_filter(array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $spell), 'how'));
            $this->game->cast(0, $spell, 0, [], $how === '' ? '' : array_values($ways)[0]);
            $this->settle();
            $this->assertCount($seen, $this->game->choiceAwaiting()['cards']);
            $this->game->take(0, array_slice($this->game->choiceAwaiting()['cards'], 0, 2));
            $this->settle();
        }
    }

    /** Ghostly Dancers; Alacrian Armory: one of two things. */
    public function testAnEnchantmentOrADoor(): void
    {
        $lost = $this->made(0, 'Enchantment', '', [], GameObject::GRAVEYARD);
        $this->does('When CARDNAME enters, return an enchantment card from your graveyard to your hand or unlock a locked door of a Room you control.', [], 0, ['power' => '2', 'toughness' => '5'], 'Creature — Spirit');
        if ($this->game->choiceAwaiting() !== null || $this->game->decision(0) !== 'priority') {
            $this->game->chooseMode(0, 0);
            $this->settle();
        }
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($lost);
        }
        $this->assertSame(GameObject::HAND, $this->zone($lost));
    }

    /** Mercurial Transformation: a Frog or an Octopus, without abilities. */
    public function testAFrogOrAnOctopus(): void
    {
        $text = 'Until end of turn, target nonland permanent loses all abilities and becomes your choice of a blue Frog creature with base power and toughness 1/1 or a blue Octopus creature with base power and toughness 4/4.';
        foreach ([1 => ['1/1', 'Frog'], 2 => ['4/4', 'Octopus']] as $mode => [$size, $type]) {
            $bear = $this->bear(1, "Bear{$mode}", 'Flying');
            $spell = $this->made(0, 'Sorcery', $text, ['manaCost' => '{0}'], GameObject::HAND);
            $ways = array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $spell), 'how');
            $this->game->cast(0, $spell, 0, ["o:{$bear}"], array_values($ways)[$mode - 1]);
            $this->settle();
            $object = $this->game->objects[$bear];
            $this->assertSame([$size, [$type], ['U'], false], ["{$this->game->power($object)}/{$this->game->toughness($object)}", $object->definition()->subtypes, $object->definition()->colors, $this->game->hasKeyword($object, 'flying')]);
        }
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame(['Bear'], $this->game->objects[$bear]->definition()->subtypes);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'flying'));
    }

    /** Planetarium of Wan Shi Tong: a card for nothing, once each turn. */
    public function testCastAfterScrying(): void
    {
        $this->made(0, 'Artifact', 'Whenever you scry or surveil, look at the top card of your library. You may cast that card without paying its mana cost. Do this only once each turn.');
        [$second, $first] = [$this->made(0, 'Sorcery', 'You gain 2 life.', ['manaCost' => '{8}'], GameObject::LIBRARY), $this->made(0, 'Sorcery', 'You gain 1 life.', ['manaCost' => '{8}'], GameObject::LIBRARY)];
        $scry = $this->made(0, 'Sorcery', 'Scry 1.', ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->cast(0, $scry);
        $this->resolveOne();
        $this->game->arrange(0, []);
        for ($i = 0; $i < 3 && ! in_array($first, array_column($this->game->plays(0), 'id'), true); $i++) {
            $this->resolveOne();
        }
        $this->game->cast(0, $first, 0, [], array_column($this->game->plays(0), 'how', 'id')[$first]);
        $this->settle();
        $this->assertSame(21, $this->life(0));
        $this->does('Scry 1.');
        $this->game->arrange(0, []);
        $this->settle();
        $this->assertNotContains($second, array_column($this->game->plays(0), 'id'));
        $this->assertSame([21, GameObject::LIBRARY], [$this->life(0), $this->zone($second)]);
    }

    /** Danitha, Sword of Hope: for either, once each turn. */
    public function testEquipmentOrASpellAtACreature(): void
    {
        $knight = $this->bear(0, 'Danitha', 'Whenever you cast an Equipment spell or a spell that targets a creature you control, draw a card. This ability triggers only once each turn.');
        $cards = count($this->game->players[0]->hand);
        $this->does('Destroy target creature.', [$this->bear(1, 'Foe')]);
        $this->assertCount($cards, $this->game->players[0]->hand);
        $this->does('Untap target creature.', [$knight]);
        $this->assertCount($cards + 1, $this->game->players[0]->hand);
        $this->does('Equipped creature gets +1/+0.', [], 0, [], 'Artifact — Equipment');
        $this->assertCount($cards + 1, $this->game->players[0]->hand);
        $this->passUntil(Step::PrecombatMain, 3);
        $cards = count($this->game->players[0]->hand);
        $this->does('Equipped creature gets +1/+0.', [], 0, [], 'Artifact — Equipment');
        $this->assertCount($cards + 1, $this->game->players[0]->hand);
    }

    /** Pale Wayfarer: whoever controls the creature chooses the color. */
    public function testTheControllerChoosesTheColor(): void
    {
        $theirs = $this->bear(1, 'Theirs');
        $this->does("Target creature gains protection from the color of its controller's choice until end of turn.", [$theirs]);
        $this->assertSame(1, $this->game->choiceAwaiting()['seat'] ?? null);
        $this->word('R', 1);
        $this->assertCount(1, preg_grep('/^protection from /', $this->game->keywords($this->game->objects[$theirs])));
    }
}
