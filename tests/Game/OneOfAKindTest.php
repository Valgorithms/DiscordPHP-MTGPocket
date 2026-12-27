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

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/** Cards whose wording no other card has, each played out. */
final class OneOfAKindTest extends CopyTestCase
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

    /** Brilliance Unleashed: an artifact that is no creature becomes a Robot, one that is stays what it is. */
    public function testAnArtifactReturnsAsARobot(): void
    {
        $text = "Choose one or both —\n• CARDNAME deals 5 damage to target creature.\n• Choose target artifact card in your graveyard. Return it to the battlefield if it's an artifact creature card. Otherwise, return it to the battlefield and it's a 3/3 Robot artifact creature with flying.";
        foreach ([['Artifact', '3/3', true], ['Artifact Creature — Golem', '2/2', false]] as [$type, $size, $flies]) {
            $this->setUp();
            $dead = $this->bear(0, 'Dead', '', [], $type, GameObject::GRAVEYARD);
            $id = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
            $this->game->cast(0, $id, 0, ["o:{$dead}"], 'm1');
            $this->settle();
            $this->assertSame(GameObject::BATTLEFIELD, $this->zone($dead));
            $this->assertSame([$size, $flies], [$this->game->power($o = $this->game->objects[$dead]).'/'.$this->game->toughness($o), $this->game->hasKeyword($o, 'flying')]);
        }
    }

    /** Codie, Vociferous Codex: no permanent spells, and the next spell brings a lesser one. */
    public function testTheNextSpellBringsALesserOne(): void
    {
        $codie = $this->made(0, 'Artifact Creature — Construct', "You can't cast permanent spells.\n{4}, {T}: Add {W}{U}{B}{R}{G}. When you next cast a spell this turn, exile cards from the top of your library until you exile an instant or sorcery card with lesser mana value. Until end of turn, you may cast that card without paying its mana cost. Put each other card exiled this way on the bottom of your library in a random order.");
        $this->lands(0, 'Forest', 4);
        [$deep, $lesser, $big, $land] = $this->onTop(0, ['Deep', 'Instant', 'Draw a card.'], ['Lesser', 'Instant', 'You gain 3 life.', ['manaCost' => '{1}']], ['Big', 'Sorcery', 'You gain 9 life.', ['manaCost' => '{4}']], ['Plot', 'Land']);
        $bear = $this->bear(0, 'New', zone: GameObject::HAND);
        $this->uses($codie);
        $this->rejects(fn () => $this->game->cast(0, $bear));
        $spell = $this->made(0, 'Sorcery', 'You gain 1 life.', ['manaCost' => '{3}'], GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::LIBRARY, GameObject::LIBRARY, GameObject::LIBRARY], array_map($this->zone(...), [$lesser, $big, $land, $deep]));
        $life = $this->life(0);
        $this->game->cast(0, $lesser, 0, [], (string) $this->how($lesser));
        $this->settle();
        $this->assertSame($life + 3, $this->life(0));
    }

    /** Powerbalance: the card is cast when it has the mana value of the opponent's spell. */
    public function testACardOfTheSameManaValueIsCast(): void
    {
        foreach (['{2}' => 24, '{3}' => 20] as $cost => $life) {
            $this->setUp();
            $this->made(0, 'Enchantment', 'Whenever an opponent casts a spell, you may reveal the top card of your library. If you do, you may cast that card without paying its mana cost if the two spells have the same mana value.');
            [$top] = $this->onTop(0, ['Top', 'Instant', 'You gain 4 life.', ['manaCost' => $cost]]);
            $spell = $this->made(1, 'Instant', 'Each opponent gains 0 life.', ['manaCost' => '{2}'], GameObject::HAND);
            $this->lands(1, 'Island', 2);
            $this->game->priority = 1;
            $this->game->cast(1, $spell);
            $this->resolveOne();
            $this->accepts();
            if (($play = $this->how($top)) !== null) {
                $this->game->cast(0, $top, 0, [], $play);
                $this->settle();
            }
            $this->assertSame([$life, $life === 24 ? GameObject::GRAVEYARD : GameObject::LIBRARY], [$this->life(0), $this->zone($top)]);
        }
    }

    /** Queen Kayla bin-Kroog: one of each mana value of what was discarded. */
    public function testOneOfEachManaValueReturns(): void
    {
        $this->emptyHand();
        $queen = $this->made(0, 'Creature — Human', '{4}, {T}: Discard all the cards in your hand, then draw that many cards. You may choose an artifact or creature card with mana value 1 you discarded this way, then do the same for artifact or creature cards with mana values 2 and 3. Return those cards to the battlefield. Activate only as a sorcery.');
        $this->lands(0, 'Mountain', 4);
        $old = $this->bear(0, 'Old', '', ['manaCost' => '{1}'], zone: GameObject::GRAVEYARD);
        $held = array_map(fn (array $card) => $this->bear(0, $card[0], '', ['manaCost' => $card[1]], $card[2], GameObject::HAND), [['One', '{1}', 'Artifact'], ['Two', '{2}', 'Creature — Elf'], ['Other two', '{G}{G}', 'Creature — Elf'], ['Three', '{3}', 'Enchantment'], ['Four', '{4}', 'Creature — Elf']]);
        $hand = count($this->game->players[0]->hand);
        $this->uses($queen);
        for ($i = 0; $i < 6 && $this->game->choiceAwaiting() !== null; $i++) {
            $this->restore();
            $asked = $this->game->choiceAwaiting();
            if ($asked['type'] === 'optional_cost') {
                $this->says('accept');
                continue;
            }
            $this->assertNotContains($old, $asked['eligible'] ?? $asked['options'] ?? []);
            $asked['type'] === 'sacrifice' ? $this->picks([array_values(array_intersect($held, $asked['eligible'] ?? $asked['options']))[0]]) : $this->takes([array_values(array_intersect($held, $asked['eligible']))[0]]);
        }
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), [...$held, $old]));
        $this->assertCount($hand, $this->game->players[0]->hand);
    }

    /** Sasaya, Orochi Ascendant: only seven lands in hand flip it. */
    public function testSevenLandsInHandFlipIt(): void
    {
        foreach ([6 => false, 7 => true] as $lands => $flips) {
            $this->setUp();
            $this->emptyHand();
            $id = $this->made(0, 'Legendary Creature — Snake Monk', 'Reveal your hand: If you have seven or more land cards in your hand, flip CARDNAME.', ['name' => 'Sasaya', 'layout' => 'flip', 'back' => ['name' => 'Essence', 'type' => 'Legendary Enchantment', 'text' => '']]);
            for ($i = 0; $i < $lands; $i++) {
                $this->bear(0, "Plot {$i}", type: 'Land', zone: GameObject::HAND);
            }
            $this->uses($id);
            $this->assertSame($flips ? 'Essence' : 'Sasaya', $this->game->objects[$id]->definition()->name);
        }
    }

    /** Calamity, Galloping Inferno: twice, a copy of a creature that saddled it and is not legendary. */
    public function testWhatSaddledItIsCopiedTwice(): void
    {
        $mount = $this->bear(0, 'Calamity', "Haste\nWhenever CARDNAME attacks while saddled, choose a nonlegendary creature that saddled it this turn and create a tapped and attacking token that's a copy of it. Sacrifice that token at the beginning of the next end step. Repeat this process once.\nSaddle 6", [], 'Creature — Horse Mount');
        [$one, $two, $idle] = [$this->bear(0, 'One'), $this->bear(0, 'Two'), $this->bear(0, 'Idle')];
        $legend = $this->bear(0, 'Legend', '', [], 'Legendary Creature — Bear');
        $this->game->objects[$idle]->tapped = true;
        $this->uses($mount);
        $this->attacks($mount);
        $this->rejects(fn () => $this->answer($legend));
        $this->rejects(fn () => $this->answer($idle));
        $this->answer($one);
        $this->answer($two);
        $this->assertEqualsCanonicalizing(['One', 'Two'], array_map(fn (GameObject $o) => $o->definition()->name, $this->tokens(0)));
        $this->assertSame([[true, true], true], [array_column($this->tokens(0), 'tapped'), isset($this->game->attackers[$this->tokens(0)[0]->id])]);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([[], GameObject::BATTLEFIELD], [$this->tokens(0), $this->zone($one)]);
    }

    /** End-Blaze Epiphany: as many cards as its power was, one of them to play until the next turn ends. */
    public function testItsPowerIsExiledAsItDies(): void
    {
        $text = 'CARDNAME deals X damage to target creature. When that creature dies this turn, exile a number of cards from the top of your library equal to its power, then choose a card exiled this way. Until the end of your next turn, you may play that card.';
        $prey = $this->bear(1, 'Prey', '', ['power' => '3', 'toughness' => '2']);
        [$rest, $a, $b, $c] = $this->onTop(0, ['Rest'], ['A', 'Land'], ['B', 'Land'], ['C', 'Land']);
        $this->lands(0, 'Mountain', 2);
        $this->does($text, [$prey], 2, ['manaCost' => '{X}']);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::EXILE, GameObject::EXILE, GameObject::EXILE, GameObject::LIBRARY], array_map($this->zone(...), [$prey, $a, $b, $c, $rest]));
        $this->game->choiceAwaiting()['type'] === 'pick' ? $this->answer($b) : $this->takes([$b]);
        $this->assertSame([null, null], [$this->how($a), $this->how($c)]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->restore();
        $this->game->playLand(0, $b);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($b));
    }

    /** Angel of Destiny: only an opponent it attacked loses, and only with 15 more life. */
    public function testWhomItAttackedLosesTheGame(): void
    {
        $text = "Whenever a creature you control deals combat damage to a player, you and that player each gain that much life.\nAt the beginning of your end step, if you have at least 15 life more than your starting life total, each player CARDNAME attacked this turn loses the game.";
        foreach ([[40, true, true], [30, true, false], [40, false, false]] as [$life, $attacks, $lost]) {
            $this->setUp();
            [$angel, $other] = [$this->bear(0, 'Angel', $text), $this->bear(0, 'Other')];
            $this->game->players[0]->life = $life;
            $this->attacks($attacks ? $angel : $other);
            $this->passUntil(Step::PostcombatMain);
            $this->assertSame([$life + 2, 20], [$this->life(0), $this->life(1)]);
            $this->game->pass($this->game->priority);
            for ($i = 0; $i < 8 && ! $this->game->players[1]->lost && $this->game->turn === 1; $i++) {
                $this->game->pass($this->game->priority);
            }
            $this->assertSame($lost, $this->game->players[1]->lost);
        }
    }

    /** Ratonhnhaké꞉ton: the Equipment comes back on the new Assassin. */
    public function testTheEquipmentReturnsOnTheNewToken(): void
    {
        $id = $this->bear(0, 'Connor', "As long as CARDNAME hasn't dealt damage yet, it has hexproof and can't be blocked.\nWhenever CARDNAME deals combat damage to a player, create a 1/1 black Assassin creature token with menace. When you do, return target Equipment card from your graveyard to the battlefield, then attach it to that token.");
        $blade = $this->bear(0, 'Blade', "Equipped creature gets +2/+0.\nEquip {1}", [], 'Artifact — Equipment', GameObject::GRAVEYARD);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$id], 'hexproof'));
        $this->attacks($id);
        $this->passUntil(Step::CombatDamage);
        $this->settle();
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->aims($blade);
        }
        $token = $this->tokens(0)[0];
        $this->answer($token->id);
        $token = $this->tokens(0)[0];
        $this->assertSame([GameObject::BATTLEFIELD, $token->id, 3], [$this->zone($blade), $this->game->objects[$blade]->attachedTo, $this->game->power($token)]);
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$id], 'hexproof'));
    }

    /** Reckless Crew: each of the Dwarves may take an Equipment. */
    public function testEachDwarfMayTakeAnEquipment(): void
    {
        $blades = [$this->bear(0, 'One', "Equipped creature gets +1/+0.\nEquip {1}", [], 'Artifact — Equipment'), $this->bear(0, 'Two', "Equipped creature gets +2/+0.\nEquip {1}", [], 'Artifact — Equipment')];
        $theirs = $this->bear(1, 'Theirs', "Equipped creature gets +5/+0.\nEquip {1}", [], 'Artifact — Equipment');
        $this->bear(0, 'Car', 'Crew 1', [], 'Artifact — Vehicle');
        $this->does('Create X 2/1 red Dwarf Berserker creature tokens, where X is the number of Vehicles you control plus the number of Equipment you control. For each of those tokens, you may attach an Equipment you control to it.');
        $this->assertCount(3, $this->tokens(0));
        $this->says('accept');
        $this->rejects(fn () => $this->answer($theirs));
        $this->answer($blades[1]);
        $this->says('decline');
        $this->says('accept');
        $this->answer($blades[0]);
        $on = array_map(fn (int $id) => $this->game->objects[$id]->attachedTo, $blades);
        $this->assertSame([$this->tokens(0)[2]->id, $this->tokens(0)[0]->id], $on);
    }

    /** Invoke Justice: the counters go to creatures of the player who was chosen. */
    public function testCountersForAChosenPlayer(): void
    {
        $text = 'Return target permanent card from your graveyard to the battlefield, then distribute four +1/+1 counters among any number of creatures and/or Vehicles target player controls.';
        [$dead, $mine, $theirs, $car] = [$this->bear(0, 'Dead', zone: GameObject::GRAVEYARD), $this->bear(0, 'Mine'), $this->bear(1, 'Theirs'), $this->bear(1, 'Car', 'Crew 1', [], 'Artifact — Vehicle')];
        $id = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ["o:{$dead}", 'p:1']);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($dead));
        $this->rejects(fn () => $this->answer($mine));
        foreach ([$theirs, $car, $car, $theirs] as $one) {
            $this->answer($one);
        }
        $this->assertSame([2, 2, 0, 0], array_map($this->counters(...), [$theirs, $car, $mine, $dead]));
    }

    /** Biomantic Mastery: the creatures of both players. */
    public function testACardForEachCreatureOfTwoPlayers(): void
    {
        array_map(fn (int $seat) => $this->bear($seat), [0, 1, 1]);
        $hand = count($this->game->players[0]->hand);
        $id = $this->made(0, 'Sorcery', 'Draw a card for each creature target player controls, then draw a card for each creature another target player controls.', [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $id, 0, ['p:0', 'p:0']));
        $this->game->cast(0, $id, 0, ['p:0', 'p:1']);
        $this->settle();
        $this->assertCount($hand + 3, $this->game->players[0]->hand);
    }

    /** Dark Salvation: the Zombies of the player who got them, whoever has the creature. */
    public function testAsManyZombiesAsThatPlayerHas(): void
    {
        $text = 'Target player creates X 2/2 black Zombie creature tokens, then up to one target creature gets -1/-1 until end of turn for each Zombie that player controls.';
        $this->bear(1, 'Zombie', '', [], 'Creature — Zombie');
        $prey = $this->bear(1, 'Prey', '', ['power' => '5', 'toughness' => '5']);
        $this->lands(0, 'Swamp', 4);
        foreach ([[0, "o:{$prey}", '3/3'], [1, "o:{$prey}", '0/0'], [0, '-', '']] as $n => [$who, $aim, $size]) {
            $id = $this->made(0, 'Sorcery', $text, ['manaCost' => $n === 2 ? '{X}' : '{X}'], GameObject::HAND);
            $this->game->cast(0, $id, $n === 2 ? 0 : 2, ["p:{$who}", $aim]);
            $this->settle();
            if ($n === 0) {
                $this->assertCount(2, $this->tokens(0));
                $this->assertSame('3/3', $this->game->power($o = $this->game->objects[$prey]).'/'.$this->game->toughness($o));
            } elseif ($n === 1) {
                $this->assertCount(2, $this->tokens(1));
                $this->assertSame(GameObject::GRAVEYARD, $this->zone($prey));
            }
        }
    }

    /** Triton Tactics: what they blocked, or were blocked by, is tapped and stays so for a turn. */
    public function testWhatTheyBlockedStaysTapped(): void
    {
        [$mine, $theirs, $free] = [$this->bear(0, 'Mine', '', ['toughness' => '9']), $this->bear(1, 'Theirs', '', ['toughness' => '9']), $this->bear(1, 'Free', '', ['toughness' => '9'])];
        $this->attacks($mine);
        $this->does('Up to two target creatures each get +0/+3 until end of turn. Untap those creatures. At this turn\'s next end of combat, tap each creature that was blocked by one of those creatures this turn and it doesn\'t untap during its controller\'s next untap step.', [$theirs, $free], type: 'Instant');
        $this->assertSame([false, 12], [$this->game->objects[$theirs]->tapped, $this->game->toughness($this->game->objects[$theirs])]);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$theirs => $mine]);
        $this->game->objects[$mine]->tapped = false;
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([true, false], [$this->game->objects[$mine]->tapped, $this->game->objects[$free]->tapped]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertTrue($this->game->objects[$mine]->tapped);
        $this->passUntil(Step::PrecombatMain, 5);
        $this->assertFalse($this->game->objects[$mine]->tapped);
    }

    /** Echocasting Symposium: whoever is chosen gets the copy. */
    public function testTheChosenPlayerGetsTheCopy(): void
    {
        [$mine, $theirs] = [$this->bear(0, 'Mine'), $this->bear(1, 'Theirs')];
        $text = "Target player creates a token that's a copy of target creature you control.";
        foreach ([1, 0] as $seat) {
            $id = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
            $this->rejects(fn () => $this->game->cast(0, $id, 0, ["p:{$seat}", "o:{$theirs}"]));
            $this->game->cast(0, $id, 0, ["p:{$seat}", "o:{$mine}"]);
            $this->settle();
            $this->assertSame(['Mine'], array_map(fn (GameObject $o) => $o->definition()->name, $this->tokens($seat)));
        }
        $this->assertCount(1, $this->tokens(1));
    }

    /** Casts a spell for its mana, aimed at these and nothing else. */
    private function casts(string $text, array $targets, int $x = 0, array $more = [], string $type = 'Instant'): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $kinds = Game::castTargetKinds($this->game->objects[$id]->definition(), Game::castOptions(''), $this->game, $x);
        $this->game->cast(0, $id, $x, array_pad(array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets), count($kinds), '-'));
        $this->restore();

        return $id;
    }

    /** @return int[] */
    private function damage(int ...$ids): array
    {
        return array_map(fn (int $id) => $this->game->objects[$id]->damage, $ids);
    }

    private function wall(int $seat = 1, string $name = 'Wall', string $size = '19'): int
    {
        return $this->bear($seat, $name, '', ['power' => '0', 'toughness' => $size], 'Creature — Wall');
    }

    /** Shatterskull Smashing: twice as much from X = 6 on, and it is still divided. */
    public function testTwiceAsMuchIsDivided(): void
    {
        $text = 'CARDNAME deals X damage divided as you choose among up to two target creatures and/or planeswalkers. If X is 6 or more, CARDNAME deals twice X damage divided as you choose among them instead.';
        foreach ([[5, 2, [2, 3]], [6, 5, [5, 7]]] as [$x, $share, $dealt]) {
            $this->setUp();
            $this->lands(0, 'Mountain', 6);
            $walls = [$this->wall(1, 'One'), $this->wall(1, 'Two')];
            $this->casts($text, $walls, $x, ['manaCost' => '{X}']);
            $this->assertSame(array_sum($dealt) - 1, count($this->game->choiceAwaiting()['options']));
            $this->word((string) $share);
            $this->assertSame($dealt, $this->damage(...$walls));
        }
    }

    /** Avacyn's Judgment: 2 damage, or X when it was cast for its madness cost. */
    public function testAsMuchAsWasPaidForItsMadness(): void
    {
        $text = "Madness {X}{R}\nCARDNAME deals 2 damage divided as you choose among any number of targets. If CARDNAME's madness cost was paid, it deals X damage divided as you choose among those permanents and/or players instead.";
        $walls = [$this->wall(1, 'One'), $this->wall(1, 'Two'), $this->wall(1, 'Three')];
        $this->casts($text, array_slice($walls, 0, 2));
        $this->settle();
        $this->assertSame([1, 1, 0], $this->damage(...$walls));

        $this->lands(0, 'Mountain', 5);
        $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->does('Discard all the cards in your hand.');
        $this->assertSame([GameObject::EXILE, 'optional_madness'], [$this->zone($spell), $this->game->choiceAwaiting()['type']]);
        $this->game->chooseMadness(0, $this->game->choiceAwaiting()['id'], 'accept', array_pad(array_map(fn (int $id) => "o:{$id}", $walls), 4, '-'), 4);
        $this->restore();
        $this->word('2');
        $this->assertSame([3, 2, 1], $this->damage(...$walls));
    }

    /** Sundering Stroke: all of it to each when seven red mana was spent. */
    public function testAllOfItToEachForSevenRedMana(): void
    {
        $text = 'CARDNAME deals 7 damage divided as you choose among one, two, or three targets. If at least seven red mana was spent to cast CARDNAME, instead CARDNAME deals 7 damage to each of those permanents and/or players.';
        foreach ([[7, [7, 7]], [6, [4, 3]]] as [$red, $dealt]) {
            $this->setUp();
            $this->lands(0, 'Mountain', $red);
            $this->lands(0, 'Forest', 7 - $red);
            $walls = [$this->wall(1, 'One'), $this->wall(1, 'Two')];
            $this->casts($text, $walls, 0, ['manaCost' => '{6}{R}'], 'Sorcery');
            if ($red < 7) {
                $this->word('4');
            }
            $this->settle();
            $this->assertSame($dealt, $this->damage(...$walls));
        }
    }

    /** Brazen Bluff: its caster gives it up, or a spell is cast for nothing. */
    public function testASpellIsGivenUpOrAnotherIsFree(): void
    {
        foreach (['accept', 'decline'] as $says) {
            $this->setUp();
            $free = $this->bear(0, 'Free', 'You gain 5 life.', ['manaCost' => '{9}'], 'Sorcery', GameObject::HAND);
            $this->lands(1, 'Island', 2);
            $theirs = $this->made(1, 'Instant', 'You gain 3 life.', ['manaCost' => '{2}'], GameObject::HAND);
            $this->game->priority = 1;
            $this->game->cast(1, $theirs);
            $this->game->priority = 0;
            $this->casts("Choose target noncreature spell an opponent controls. That player may exile it. If they don't, you may cast a noncreature spell from your hand without paying its mana cost.", ['s:'.$this->game->stack[0]['id']]);
            $this->resolveOne();
            $this->accepts(1, $says);
            $how = $this->how($free);
            $this->assertSame($says === 'decline', $how !== null);
            if ($how !== null) {
                $this->game->cast(0, $free, 0, [], $how);
            }
            $this->settle();
            $this->assertSame($says === 'accept' ? [GameObject::EXILE, 20, 20] : [GameObject::GRAVEYARD, 25, 23], [$this->zone($theirs), $this->life(0), $this->life(1)]);
        }
    }

    /** Check for Traps: whoever has a trap or not loses 1 life. */
    public function testATrapOrNone(): void
    {
        $text = 'Target opponent reveals their hand. You choose a nonland card from it. Exile that card. If an instant card or a card with flash is exiled this way, they lose 1 life. Otherwise, you lose 1 life.';
        foreach ([['Instant', '', [20, 19]], ['Creature — Cat', 'Flash', [20, 19]], ['Creature — Cat', '', [19, 20]], ['Land', '', [19, 20]]] as [$type, $says, $life]) {
            $this->setUp();
            $this->emptyHand(1);
            $card = $this->bear(1, 'Card', $says, [], $type, GameObject::HAND);
            $id = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
            $this->game->cast(0, $id, 0, ['p:1']);
            $this->settle();
            if ($this->game->choiceAwaiting() !== null) {
                $this->takes($type === 'Land' ? [] : [$card]);
            }
            $this->assertSame([$type === 'Land' ? GameObject::HAND : GameObject::EXILE, $life], [$this->zone($card), [$this->life(0), $this->life(1)]]);
        }
    }

    /** Ram Through: with trample, what is more than lethal goes on to the controller. */
    public function testATramplerDealsTheExcessToTheController(): void
    {
        foreach ([['Trample', 17], ['', 20], ["Trample\nDeathtouch", 16]] as [$says, $life]) {
            $this->setUp();
            $mine = $this->bear(0, 'Mine', $says, ['power' => '5']);
            $prey = $this->bear(1, 'Prey');
            $this->does("Target creature you control deals damage equal to its power to target creature you don't control. If the creature you control has trample, excess damage is dealt to that creature's controller instead.", [$mine, $prey], type: 'Instant');
            $this->assertSame([GameObject::GRAVEYARD, $life], [$this->zone($prey), $this->life(1)]);
        }
    }

    /** Trench Behemoth; Sizzling Soloist: it has to attack once, in its controller's next combat. */
    public function testItAttacksInItsControllersNextCombat(): void
    {
        $this->bear(0, 'Behemoth', "Return a land you control to its owner's hand: Untap CARDNAME. It gains hexproof until end of turn.\nLandfall — Whenever a land you control enters, target creature an opponent controls attacks during its controller's next combat phase if able.");
        $theirs = $this->bear(1, 'Theirs');
        $this->game->playLand(0, $this->bear(0, 'Plot', '', [], 'Land', GameObject::HAND));
        $this->settle();
        $other = $this->bear(1, 'Other');
        $must = fn (): array => array_map(fn (int $id) => $this->game->hasKeyword($this->game->objects[$id], 'attacks each combat if able'), [$theirs, $other]);
        $this->passUntil(Step::DeclareAttackers, 2);
        $this->assertSame([true, false], $must());
        $this->game->declareAttackers(1, []);
        $this->restore();
        $this->assertTrue(isset($this->game->attackers[$theirs]));
        $this->passUntil(Step::PostcombatMain, 2);
        $this->assertSame([false, false], $must());

        $this->setUp();
        $this->bear(0, 'Soloist', "Alliance — Whenever another creature you control enters, target creature an opponent controls can't block this turn. If this is the second time this ability has resolved this turn, that creature attacks during its controller's next combat phase if able.");
        $theirs = $this->bear(1, 'Theirs');
        foreach ([false, true, false] as $n => $attacks) {
            $this->does('', more: ['power' => '1', 'toughness' => '1'], type: 'Creature — Elf');
            $creature = $this->game->objects[$theirs];
            $this->assertSame([true, $n > 0], [$this->game->hasKeyword($creature, "can't block"), $this->game->hasKeyword($creature, 'attacks each combat if able')]);
        }
    }

    /** Suspend Aggression: each owner may play their own card until their next turn ends. */
    public function testEachOwnerMayPlayTheirCard(): void
    {
        [$theirs, $land] = [$this->bear(1, 'Theirs', '', ['manaCost' => '{0}']), $this->bear(1, 'Plot', '', [], 'Land')];
        [$top] = $this->onTop(0, ['Top', 'Instant', 'You gain 2 life.', ['manaCost' => '{0}']]);
        $text = 'Exile target nonland permanent and the top card of your library. For each of those cards, its owner may play it until the end of their next turn.';
        $spell = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$land}"]));
        $this->game->cast(0, $spell, 0, ["o:{$theirs}"]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, null], [$this->zone($theirs), $this->zone($top), $this->how($theirs)]);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertNotNull($this->how($theirs, 1));
        $this->assertNull($this->how($top, 1));
        $this->game->cast(1, $theirs, 0, [], (string) $this->how($theirs, 1));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($theirs), $this->game->objects[$theirs]->controller]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertNotNull($this->how($top));
        $this->passUntil(Step::PrecombatMain, 5);
        $this->assertNull($this->how($top));
    }

    /** Expedited Inheritance: whoever controls the creature may exile as many cards as it was dealt damage. */
    public function testAsManyCardsAsItWasDealtDamage(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature is dealt damage, its controller may exile that many cards from the top of their library. They may play those cards until the end of their next turn.');
        $wall = $this->wall();
        [$under, $a, $b, $c] = $this->onTop(1, ['Under', 'Land'], ['A', 'Land'], ['B', 'Land'], ['C', 'Land']);
        $this->does('CARDNAME deals 3 damage to target creature.', [$wall]);
        $this->rejects(fn () => $this->says('accept'));
        $this->says('accept', 1);
        $this->assertSame([GameObject::LIBRARY, GameObject::EXILE, GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), [$under, $a, $b, $c]));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->playLand(1, $b);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($b));
    }

    /** Terror of the Peaks: life to aim a spell at it, and none for an ability. */
    public function testASpellAimedAtItCostsLife(): void
    {
        $terror = $this->bear(1, 'Terror', "Flying\nSpells your opponents cast that target CARDNAME cost an additional 3 life to cast.");
        $other = $this->bear(1, 'Other');
        $text = 'Tap target creature.';
        $this->does($text, [$other]);
        $this->assertSame(20, $this->life(0));
        $this->does($text, [$terror]);
        $this->assertSame([17, true], [$this->life(0), $this->game->objects[$terror]->tapped]);
        $this->uses($this->made(0, 'Artifact', '{0}: Untap target creature.'), 0, [$terror]);
        $this->assertSame([17, false], [$this->life(0), $this->game->objects[$terror]->tapped]);
        $this->game->players[0]->life = 2;
        $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$terror}"]));
    }

    /** Toralf, God of Fury: the excess goes to any other target. */
    public function testTheExcessGoesElsewhere(): void
    {
        $this->bear(0, 'Toralf', "Trample\nWhenever a creature or planeswalker an opponent controls is dealt excess noncombat damage, CARDNAME deals damage equal to the excess to any target other than that permanent.");
        [$prey, $wall] = [$this->bear(1, 'Prey', 'Indestructible'), $this->wall()];
        $this->does('CARDNAME deals 6 damage to target creature.', [$prey]);
        $this->rejects(fn () => $this->aims($prey));
        $this->aims($wall);
        $this->assertSame([4], $this->damage($wall));
        $this->does('CARDNAME deals 6 damage to target creature.', [$wall]);
        $this->assertNull($this->game->triggerAwaitingTargets());
        $this->does('CARDNAME deals 1 damage to target creature.', [$prey]);
        $this->aims('p:1');
        $this->assertSame(19, $this->life(1));
    }

    /** Goldwardens' Gambit: five Rebels, and Equipment for some of them. */
    public function testFiveRebelsAndTheirEquipment(): void
    {
        $blade = $this->bear(0, 'Blade', "Equipped creature gets +1/+0.\nEquip {1}", [], 'Artifact — Equipment');
        $this->does('Create five 2/2 red Rebel creature tokens. They gain haste until end of turn. For each of those tokens, you may attach an Equipment you control to it.');
        foreach (['decline', 'accept', 'decline', 'decline', 'decline'] as $says) {
            $this->says($says);
            if ($says === 'accept' && $this->game->choiceAwaiting()['type'] === 'pick') {
                $this->answer($blade);
            }
        }
        $this->assertCount(5, $this->tokens(0));
        $this->assertSame([$this->tokens(0)[1]->id, true], [$this->game->objects[$blade]->attachedTo, $this->game->hasKeyword($this->tokens(0)[4], 'haste')]);
    }

    /** Sovereign Okinec Ahau: each gets as much again as it has grown. */
    public function testEachGrowsByAsMuchAgain(): void
    {
        $lord = $this->bear(0, 'Okinec', "Whenever CARDNAME attacks, for each creature you control with power greater than that creature's base power, put a number of +1/+1 counters on that creature equal to the difference.");
        [$two, $three, $plain, $theirs] = [$this->bear(0, 'Two'), $this->bear(0, 'Three'), $this->bear(0, 'Plain'), $this->bear(1, 'Theirs')];
        foreach ([$two => 2, $three => 3, $theirs => 1] as $id => $n) {
            $this->game->objects[$id]->addCounters('+1/+1', $n);
        }
        $this->attacks($lord);
        $this->assertSame([4, 6, 0, 1, 0], array_map($this->counters(...), [$two, $three, $plain, $theirs, $lord]));
    }

    /** Spinerock Tyrant: the spell and its copy both have wither. */
    public function testASpellAndItsCopyWither(): void
    {
        $this->bear(0, 'Tyrant', 'Whenever you cast an instant or sorcery spell with a single target, you may copy it. If you do, those spells gain wither. You may choose new targets for the copy.');
        [$one, $two] = [$this->wall(1, 'One'), $this->wall(1, 'Two')];
        $text = 'CARDNAME deals 3 damage to target creature.';
        $this->casts($text, [$one]);
        $this->resolveOne();
        $this->accepts();
        $this->assertContains("o:{$two}", $this->game->awaitedTargets()[0]);
        $this->game->chooseTriggerTargets(0, ["o:{$two}"]);
        $this->settle();
        $this->assertSame([[3, 3], [0, 0]], [[$this->counters($one, '-1/-1'), $this->counters($two, '-1/-1')], $this->damage($one, $two)]);
        $this->does($text, [$one]);
        $this->says('decline');
        $this->assertSame([3, 3], [$this->counters($one, '-1/-1'), ...$this->damage($one)]);
    }

    /** Bringer of the Last Gift: who was dead already returns, and nobody else. */
    public function testWhoWasDeadBeforeReturns(): void
    {
        $text = "When CARDNAME enters, if you cast it, each player sacrifices all other creatures they control. Then each player returns all creature cards from their graveyard that weren't put there this way to the battlefield.";
        [$mine, $theirs, $deadMine, $deadTheirs, $rock] = [$this->bear(0, 'Mine'), $this->bear(1, 'Theirs'), $this->bear(0, 'Dead one', zone: GameObject::GRAVEYARD), $this->bear(1, 'Dead two', zone: GameObject::GRAVEYARD), $this->made(1, 'Artifact', '', [], GameObject::GRAVEYARD)];
        $bringer = $this->does($text, more: ['power' => '6', 'toughness' => '6'], type: 'Creature — Vampire Demon');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), [$bringer, $mine, $theirs, $deadMine, $deadTheirs, $rock]));
    }

    /** Dismantle: as many counters as it had, of either kind. */
    public function testItsCountersGoToAnotherArtifact(): void
    {
        $text = 'Destroy target artifact. If it had counters on it, put that many +1/+1 counters or charge counters on an artifact you control.';
        foreach (['charge', '+1/+1'] as $kind) {
            $this->setUp();
            [$relic, $mine, $theirs] = [$this->made(1, 'Artifact'), $this->made(0, 'Artifact'), $this->made(1, 'Artifact')];
            $this->game->objects[$relic]->addCounters('time', 2);
            $this->game->objects[$relic]->addCounters('charge', 1);
            $this->does($text, [$relic]);
            for ($i = 0; $i < 2 && $this->game->choiceAwaiting() !== null; $i++) {
                $this->game->choiceAwaiting()['type'] === 'word' ? $this->word($kind) : $this->answer($mine);
            }
            $this->assertSame([GameObject::GRAVEYARD, 3], [$this->zone($relic), $this->counters($mine, $kind)]);
            $this->does($text, [$theirs]);
            $this->assertNull($this->game->choiceAwaiting());
        }
    }

    /** Glimpse the Cosmos: with a Giant it is cast once more, and then it is gone. */
    public function testItIsCastAgainWithAGiant(): void
    {
        $spell = $this->bear(0, 'Glimpse', 'As long as you control a Giant, you may cast CARDNAME from your graveyard by paying {U} rather than paying its mana cost. If you cast CARDNAME this way and it would be put into your graveyard, exile it instead.'."\nYou gain 2 life.", ['manaCost' => '{1}{U}'], 'Sorcery', GameObject::GRAVEYARD);
        $this->lands(0, 'Island', 1);
        $this->assertNull($this->how($spell));
        $this->bear(0, 'Giant', '', [], 'Creature — Giant');
        $this->game->cast(0, $spell, 0, [], (string) $this->how($spell));
        $this->settle();
        $this->assertSame([GameObject::EXILE, 22], [$this->zone($spell), $this->life(0)]);
    }

    /** Amazing Spider-Man: legendary spells of one or more colors are cast for webs. */
    public function testLegendarySpellsHaveWebSlinging(): void
    {
        $this->bear(0, 'Spider', "Each legendary spell you cast that's one or more colors has web-slinging {G}.");
        $this->lands(0, 'Forest', 1);
        $back = $this->bear(0, 'Back');
        $this->game->objects[$back]->tapped = true;
        [$legend, $plain, $grey] = [$this->bear(0, 'Legend', '', ['manaCost' => '{8}{G}'], 'Legendary Creature — Bear', GameObject::HAND), $this->bear(0, 'Plain', '', ['manaCost' => '{8}{G}'], zone: GameObject::HAND), $this->bear(0, 'Grey', '', ['manaCost' => '{9}', 'colors' => []], 'Legendary Artifact', GameObject::HAND)];
        $this->game->plays(0);
        $this->rejects(fn () => $this->game->cast(0, $plain, 0, [], 'webslinging'));
        $this->rejects(fn () => $this->game->cast(0, $grey, 0, [], 'webslinging'));
        $this->game->cast(0, $legend, 0, [], 'webslinging');
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($back);
        }
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND], [$this->zone($legend), $this->zone($back)]);
    }

    /** The Omenkeel: only the lands among the exiled cards. */
    public function testOnlyLandsAmongTheExiledCards(): void
    {
        $id = $this->bear(0, 'Keel', 'Whenever CARDNAME deals combat damage to a player, that player exiles that many cards from the top of their library. You may play lands from among those cards for as long as they remain exiled.');
        [$land, $elf] = $this->onTop(1, ['Plot', 'Land'], ['Elf', 'Creature — Elf', '', ['manaCost' => '{0}']]);
        $this->attacks($id);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, null], [$this->zone($land), $this->zone($elf), $this->how($elf)]);
        $this->game->playLand(0, $land);
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($land), $this->game->objects[$land]->controller]);
    }
}
