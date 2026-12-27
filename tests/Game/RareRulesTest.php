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

/** Cards with a rule that hardly any other card has, each played out. */
final class RareRulesTest extends CopyTestCase
{
    use PlaysItOut;

    private function inHand(int $seat = 0): int
    {
        return count($this->game->players[$seat]->hand);
    }

    private function emptyHand(int $seat = 0): void
    {
        foreach ($this->game->players[$seat]->hand as $id) {
            $this->game->objects[$id]->zone = GameObject::GONE;
        }
        $this->game->players[$seat]->hand = [];
    }

    /** @return string[] */
    private function zonesOf(int ...$ids): array
    {
        return array_map(fn (int $id): string => $this->zone($id), $ids);
    }

    /** Uba Mask: a card that would be drawn is exiled for whoever would draw it, who may play it this turn while the Mask is there. */
    public function testDrawsAreExiledAndCanBePlayed(): void
    {
        [$mine] = $this->onTop(0, ['Mine', 'Creature — Bear', '', ['manaCost' => '{0}']]);
        [$theirs] = $this->onTop(1, ['Theirs', 'Creature — Bear', '', ['manaCost' => '{0}']]);
        $mask = $this->made(0, 'Artifact', "If a player would draw a card, that player exiles that card face up instead.\nEach player may play lands and cast spells from among cards they exiled with CARDNAME this turn.", ['name' => 'Mask']);
        $hand = $this->inHand();
        $this->does('Draw a card.');
        $this->assertSame([GameObject::EXILE, $hand], [$this->zone($mine), $this->inHand()]);
        $this->assertNotNull($this->how($mine));
        $this->game->objects[$mask]->zone = GameObject::EXILE;
        $this->assertNull($this->how($mine));
        $this->game->objects[$mask]->zone = GameObject::BATTLEFIELD;
        $this->game->cast(0, $mine, 0, [], $this->how($mine));
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($mine));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame(GameObject::EXILE, $this->zone($theirs));
        $this->assertNotNull($this->how($theirs, 1));
        $this->assertNull($this->how($theirs));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertNull($this->how($theirs, 1));
    }

    /** Urabrask, Heretic Praetor: only the next card they would draw. */
    public function testTheNextDrawOfTheirTurnIsExiled(): void
    {
        [$second, $first] = $this->onTop(1, ['Second'], ['First', 'Creature — Bear', '', ['manaCost' => '{0}']]);
        $this->made(0, 'Creature — Praetor', "Haste\nAt the beginning of each opponent's upkeep, the next time they would draw a card this turn, instead they exile the top card of their library. They may play it this turn.");
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([GameObject::EXILE, GameObject::LIBRARY], $this->zonesOf($first, $second));
        $this->assertNotNull($this->how($first, 1));
        $this->assertNull($this->how($first));
        $this->game->cast(1, $this->made(1, 'Sorcery', 'Draw a card.', [], GameObject::HAND));
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($second));
    }

    /** Shared Fate: everyone draws from the library of the other, face down. */
    public function testEachDrawsFromTheOtherLibrary(): void
    {
        [$theirs] = $this->onTop(1, ['Theirs', 'Creature — Bear', '', ['manaCost' => '{0}']]);
        [$mine] = $this->onTop(0, ['Mine']);
        $fate = $this->made(0, 'Enchantment', "If a player would draw a card, that player exiles the top card of one of their opponents' libraries face down instead.\nEach player may look at cards they exiled with CARDNAME, and they may play lands and cast spells from among those cards.");
        $this->does('Draw a card.');
        $this->assertSame([GameObject::EXILE, GameObject::LIBRARY, 'face down'], [...$this->zonesOf($theirs, $mine), $this->game->objects[$theirs]->exiledBy]);
        $this->assertNotNull($this->how($theirs));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame(GameObject::EXILE, $this->zone($mine));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->game->cast(0, $theirs, 0, [], $this->how($theirs));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($theirs), $this->game->objects[$theirs]->controller]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($fate));
    }

    /** Zur's Weirding: whoever does not draw may pay for the card to be buried. */
    public function testACardIsBuriedForLife(): void
    {
        foreach ([['accept', GameObject::GRAVEYARD, 18], ['decline', GameObject::HAND, 20]] as [$says, $zone, $life]) {
            $this->setUp();
            [$card] = $this->onTop(0, ['Card']);
            $this->made(0, 'Enchantment', "If a player would draw a card, they reveal it instead. Then any other player may pay 2 life. If a player does, put that card into its owner's graveyard. Otherwise, that player draws a card.");
            $this->does('Draw a card.');
            $this->says($says, 1);
            $this->assertSame([$zone, $life], [$this->zone($card), $this->life(1)]);
        }
    }

    /** Fatespinner: they choose what they do without, each time it comes in their turn. */
    public function testTheySkipWhatTheyChoose(): void
    {
        foreach (['Draw step', 'Main phase', 'Combat phase'] as $word) {
            $this->setUp();
            $this->made(0, 'Creature — Wizard', "At the beginning of each opponent's upkeep, that player chooses draw step, main phase, or combat phase. The player skips each instance of the chosen step or phase this turn.");
            $this->passUntil(Step::Upkeep, 2);
            $this->settle();
            $this->word($word, 1);
            $hand = $this->inHand(1);
            $seen = [];
            for ($i = 0; $i < 60 && $this->game->turn === 2; $i++) {
                $seen[$this->game->step->name] = true;
                if ($this->game->decision(1) === 'attackers' || $this->game->step === Step::DeclareAttackers && $this->game->priority === null) {
                    $this->game->declareAttackers(1, []);

                    continue;
                }
                $this->game->pass($this->game->priority ?? $this->game->active);
            }
            $this->assertSame([$word !== 'Draw step', $word !== 'Main phase', $word !== 'Main phase', $word !== 'Combat phase'], [
                $this->inHand(1) > $hand, isset($seen['PrecombatMain']), isset($seen['PostcombatMain']), isset($seen['BeginCombat']),
            ], $word);
        }
    }

    /** Haktos the Unscarred: a number that chance chooses is the only mana value that can touch him. */
    public function testOnlyOneManaValueTouchesHim(): void
    {
        $haktos = $this->does("CARDNAME attacks each combat if able.\nAs CARDNAME enters, choose 2, 3, or 4 at random.\nCARDNAME has protection from each mana value other than the chosen number.", type: 'Creature — Warrior');
        $chosen = (int) $this->game->objects[$haktos]->chosen;
        $this->assertContains($chosen, [2, 3, 4]);
        $this->lands(0, 'Swamp', 9);
        foreach ([1, 2, 3, 4, 5] as $value) {
            $spell = $this->made(0, 'Instant', 'Target creature gets +1/+0 until end of turn.', ['manaCost' => '{'.$value.'}'], GameObject::HAND);
            if ($value !== $chosen) {
                $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$haktos}"]));

                continue;
            }
            $this->game->cast(0, $spell, 0, ["o:{$haktos}"]);
            $this->settle();
        }
        $this->assertSame(3, $this->game->power($this->game->objects[$haktos]));
    }

    /** Reverse the Sands: the two life totals are given out again. */
    public function testLifeTotalsAreGivenOutAgain(): void
    {
        foreach ([['accept', 20, 7], ['decline', 7, 20]] as [$says, $mine, $theirs]) {
            $this->setUp();
            $this->game->players[0]->life = 7;
            $this->does("Redistribute any number of players' life totals.");
            $this->says($says);
            $this->assertSame([$mine, $theirs], [$this->life(0), $this->life(1)]);
        }
    }

    /** Approach of the Second Sun: the second one cast wins, from a hand and in any later turn. */
    public function testTheSecondApproachWins(): void
    {
        $text = "If this spell was cast from your hand and you've cast another spell named CARDNAME this game, you win the game. Otherwise, put CARDNAME into its owner's library seventh from the top and you gain 7 life.";
        $more = ['name' => 'Approach', 'manaCost' => '{0}'];
        $this->onTop(0, ...array_fill(0, 8, ['Card']));
        $first = $this->does($text, more: $more);
        $library = array_reverse($this->game->players[0]->library);
        $this->assertSame([6, 27, null], [array_search($first, $library, true), $this->life(0), $this->game->winner]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->restore();
        $this->does($text, more: $more);
        $this->assertSame(0, $this->game->winner);
    }

    /** Yidaro, Wandering Monster: the fourth time that it is cycled it stays. */
    public function testTheFourthCyclePutsItOntoTheBattlefield(): void
    {
        $this->lands(0, 'Mountain', 4);
        $yidaro = $this->made(0, 'Creature — Turtle', "Trample, haste\nCycling {1}\nWhen you cycle this card, shuffle it into your library from your graveyard. If you've cycled a card named CARDNAME four or more times this game, put it onto the battlefield from your graveyard instead. (Do this before you draw.)", ['name' => 'Yidaro'], GameObject::HAND);
        for ($i = 1; $i <= 4; $i++) {
            $this->assertSame(GameObject::HAND, $this->zone($yidaro));
            $this->game->cycle(0, $yidaro);
            $this->settle();
            if ($i < 4) {
                $this->assertContains($this->zone($yidaro), [GameObject::LIBRARY, GameObject::HAND]);
                $this->game->players[0]->library = array_values(array_diff($this->game->players[0]->library, [$yidaro]));
                $this->game->players[0]->hand = [...array_values(array_diff($this->game->players[0]->hand, [$yidaro])), $yidaro];
                $this->game->objects[$yidaro]->zone = GameObject::HAND;
            }
        }
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($yidaro));
    }

    /** Moonlight Bargain: as many of them as life is paid for. */
    public function testCardsArePaidForOneByOne(): void
    {
        $cards = $this->onTop(0, ['A'], ['B'], ['C'], ['D'], ['E']);
        $this->game->players[0]->life = 5;
        $this->does('Look at the top five cards of your library. For each card, put that card into your graveyard unless you pay 2 life. Then put the rest into your hand.');
        $this->assertSame(2, $this->game->choiceAwaiting()['take']);
        $this->takes([$cards[1], $cards[3]]);
        $this->assertSame([1, GameObject::GRAVEYARD, GameObject::HAND, GameObject::GRAVEYARD, GameObject::HAND, GameObject::GRAVEYARD], [$this->life(0), ...$this->zonesOf(...$cards)]);
    }

    /** Sword-Point Diplomacy: what an opponent pays for is exiled. */
    public function testAnOpponentPaysToKeepCardsAway(): void
    {
        $cards = $this->onTop(0, ['A'], ['B'], ['C']);
        $this->does('Reveal the top three cards of your library. For each of those cards, put that card into your hand unless any opponent pays 3 life. Then exile the rest.');
        $this->takes([$cards[0]], 1);
        $this->assertSame([17, 20, GameObject::EXILE, GameObject::HAND, GameObject::HAND], [$this->life(1), $this->life(0), ...$this->zonesOf(...$cards)]);
    }

    /** Covenant of Minds: all three cards, or five others. */
    public function testTheyGiveYouThreeOrFive(): void
    {
        foreach ([true, false] as $gives) {
            $this->setUp();
            $this->emptyHand();
            $cards = $this->onTop(0, ...array_fill(0, 6, ['Under']), ...[['A'], ['B'], ['C']]);
            $three = array_slice($cards, 6);
            $spell = $this->made(0, 'Sorcery', "Reveal the top three cards of your library. Target opponent may choose to put those cards into your hand. If they don't, put those cards into your graveyard and draw five cards.", [], GameObject::HAND);
            $this->game->cast(0, $spell, 0, ['p:1']);
            $this->settle();
            $this->rejects(fn () => $this->game->take(1, [$three[0]]));
            $this->takes($gives ? $three : [], 1);
            $this->assertSame([$gives ? 3 : 5, $gives ? GameObject::HAND : GameObject::GRAVEYARD], [$this->inHand(), $this->zone($three[0])]);
        }
    }

    /** Petals of Insight: under the library and back to the hand, or three cards. */
    public function testPetalsComeBackOrDraw(): void
    {
        foreach ([true, false] as $under) {
            $this->setUp();
            $cards = $this->onTop(0, ['A'], ['B'], ['C']);
            $hand = $this->inHand();
            $petals = $this->does("Look at the top three cards of your library. You may put those cards on the bottom of your library in any order. If you do, return CARDNAME to its owner's hand. Otherwise, draw three cards.");
            $this->takes($under ? $cards : []);
            $this->assertSame([$under ? 1 : 3, $under ? GameObject::HAND : GameObject::GRAVEYARD], [$this->inHand() - $hand, $this->zone($petals)]);
            $under ? $this->assertEqualsCanonicalizing($cards, array_slice($this->game->players[0]->library, 0, 3)) : $this->assertSame(GameObject::HAND, $this->zone($cards[0]));
        }
    }

    /** Restore Balance: everyone keeps as many as whoever has the fewest, and no opponent of it chooses for you. */
    public function testEveryoneKeepsAsManyAsTheFewest(): void
    {
        [$a, $b, $c] = $this->lands(0, 'Plains', 3);
        [$d] = $this->lands(1, 'Swamp', 1);
        $mine = $this->bear(0, 'Mine');
        [$one, $two] = [$this->bear(1, 'One'), $this->bear(1, 'Two')];
        $this->emptyHand();
        $this->emptyHand(1);
        $kept = $this->bear(0, 'Kept', zone: GameObject::HAND);
        $this->does("Each player chooses a number of lands they control equal to the number of lands controlled by the player who controls the fewest, then sacrifices the rest. Players sacrifice creatures and discard cards the same way.");
        $this->picks([$b]);
        $this->picks([$two], 1);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], $this->zonesOf($a, $b, $c, $d));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], $this->zonesOf($mine, $one, $two, $kept));
    }

    /** Cataclysm: one of each type is kept, and what is of no such type goes. */
    public function testOneOfEachTypeIsKept(): void
    {
        [$a, $b] = $this->lands(0, 'Plains', 2);
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        [$rock, $theirs] = [$this->made(0, 'Artifact', ''), $this->bear(1, 'Theirs')];
        $walker = $this->made(1, 'Planeswalker — Jace', '', ['loyalty' => '3']);
        $this->does('Each player chooses from among the permanents they control an artifact, a creature, an enchantment, and a land, then sacrifices the rest.');
        $this->picks([$b, $two, $rock]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zonesOf($a, $b, $one, $two, $rock));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], $this->zonesOf($theirs, $walker));
    }

    /** Balancing Act: permanents of any kind, then cards. */
    public function testPermanentsAndCardsAreEvenedOut(): void
    {
        [$a, $b, $c] = $this->lands(0, 'Plains', 3);
        $theirs = $this->bear(1, 'Theirs');
        $this->emptyHand();
        $this->emptyHand(1);
        $cards = [$this->bear(1, 'One', zone: GameObject::HAND), $this->bear(1, 'Two', zone: GameObject::HAND), $this->bear(0, 'Mine', zone: GameObject::HAND)];
        $this->does('Each player chooses a number of permanents they control equal to the number of permanents controlled by the player who controls the fewest, then sacrifices the rest. Each player discards cards the same way.');
        $this->picks([$c]);
        $this->picks([$cards[1]], 1);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zonesOf($a, $b, $c, $theirs));
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::HAND], $this->zonesOf(...$cards));
    }

    /** Ring of Ma'rûf: the next card is one of the side deck. */
    public function testTheNextDrawComesFromOutsideTheGame(): void
    {
        $ring = $this->made(0, 'Artifact', "{5}, {T}, Exile this artifact: The next time you would draw a card this turn, instead put a card you own from outside the game into your hand.");
        $this->lands(0, 'Forest', 5);
        $wish = $this->bear(0, 'Wish', zone: GameObject::LIBRARY);
        $this->game->players[0]->library = array_values(array_diff($this->game->players[0]->library, [$wish]));
        $this->game->objects[$wish]->zone = GameObject::OUTSIDE;
        $this->game->players[0]->outside = [$wish];
        $this->uses($ring);
        $hand = $this->inHand();
        $this->does('Draw two cards.');
        $this->takes([$wish]);
        $this->assertSame([GameObject::HAND, $hand + 2, GameObject::EXILE], [$this->zone($wish), $this->inHand(), $this->zone($ring)]);
    }

    /** Batroc the Leaper: a counter and a target for each kick. */
    public function testHeLeapsAtOneForEachKick(): void
    {
        $this->lands(0, 'Mountain', 4);
        $batroc = $this->made(0, 'Legendary Creature — Human', "Multikicker {2}\nBatroc enters with a +1/+1 counter on him for each time he was kicked.\nWhen Batroc enters, he deals damage equal to his power to each of up to X targets, where X is the number of times he was kicked.", ['name' => 'Batroc the Leaper', 'manaCost' => '{0}'], GameObject::HAND);
        $bear = $this->bear(1, 'Bear', more: ['toughness' => '9']);
        $this->game->cast(0, $batroc, 0, [], 'kick2');
        $this->resolveOne();
        $this->aims($bear, 'p:1');
        $power = $this->game->power($this->game->objects[$batroc]);
        $this->assertSame([2, $power, 20 - $power], [$this->counters($batroc), $this->game->objects[$bear]->damage, $this->life(1)]);
    }

    /** Choice of Damnations: so much life, or all but so many permanents. */
    public function testTheyNameTheirDamnation(): void
    {
        foreach (['accept', 'decline'] as $says) {
            $this->setUp();
            $lands = $this->lands(1, 'Swamp', 4);
            $this->game->cast(0, $this->made(0, 'Sorcery', "Target opponent chooses a number. You may have that player lose that much life. If you don't, that player sacrifices all but that many permanents of their choice.", [], GameObject::HAND), 0, ['p:1']);
            $this->settle();
            $this->word('3', 1);
            $this->says($says);
            if ($says === 'decline') {
                $this->picks(array_slice($lands, 0, 3), 1);
            }
            $this->assertSame($says === 'accept' ? [17, 4] : [20, 3], [$this->life(1), count($this->game->permanents(1))]);
        }
    }

    /** Vaevictis Asmadi, the Dire: whoever sacrificed one turns up a card for it. */
    public function testWhoeverSacrificedTurnsUpACard(): void
    {
        $dragon = $this->bear(0, 'Dragon', 'Whenever CARDNAME attacks, for each player, choose target permanent that player controls. Those players sacrifice those permanents. Each player who sacrificed a permanent this way reveals the top card of their library, then puts it onto the battlefield if it\'s a permanent card.');
        [$mine, $theirs] = [$this->bear(0, 'Mine'), $this->bear(1, 'Theirs')];
        [$new] = $this->onTop(0, ['New']);
        [$spell] = $this->onTop(1, ['Spell', 'Instant']);
        $this->attacks($dragon);
        $this->aims($mine, $theirs);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::LIBRARY], $this->zonesOf($mine, $theirs, $new, $spell));
    }

    /** Riku of Many Paths: up to as many modes as the spell has. */
    public function testAsManyModesAsTheSpell(): void
    {
        $riku = $this->bear(0, 'Riku', "Whenever you cast a modal spell, choose up to X, where X is the number of times you chose a mode for that spell —\n• Exile the top card of your library. Until the end of your next turn, you may play it.\n• Put a +1/+1 counter on CARDNAME. It gains trample until end of turn.\n• Create a 1/1 blue Bird creature token with flying.");
        $this->game->cast(0, $this->made(0, 'Sorcery', 'You gain 1 life.', [], GameObject::HAND));
        $this->assertNull($this->game->choiceAwaiting());
        $this->settle();
        foreach (['m0' => 1, 'm0+1' => 2] as $modes => $most) {
            $spell = $this->made(0, 'Instant', "Choose one or both —\n• You gain 1 life.\n• You gain 2 life.", [], GameObject::HAND);
            $this->game->cast(0, $spell, 0, [], $modes);
            $options = $this->game->choiceAwaiting()['options'];
            $this->assertSame($most, max(array_map(count(...), $options)));
            $this->game->chooseMode(0, (int) array_search($most === 1 ? [1] : [1, 2], $options, true));
            $this->settle();
        }
        $this->assertSame([2, 1], [$this->counters($riku), count($this->tokens(0))]);
    }

    /** Evolving Door: a creature with one color more. */
    public function testTheDoorFindsOneColorMore(): void
    {
        $door = $this->made(0, 'Artifact', "{1}, {T}, Sacrifice a creature: Count the colors of the sacrificed creature, then search your library for a creature card that's exactly that many colors plus one. Exile that card, then shuffle. You may cast the exiled card. Activate only as a sorcery.");
        $bear = $this->bear(0, 'Green');
        [$one, $two, $three] = $this->onTop(0, ['One'], ['Two', 'Creature — Bear', '', ['colors' => ['G', 'W'], 'manaCost' => '{0}']], ['Three', 'Creature — Bear', '', ['colors' => ['G', 'W', 'U']]]);
        $this->lands(0, 'Forest', 1);
        $this->uses($door);
        $this->assertSame([$two], $this->game->choiceAwaiting()['eligible']);
        $this->game->take(0, [$two]);
        $this->game->cast(0, $two, 0, [], $this->how($two));
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::LIBRARY, GameObject::LIBRARY], $this->zonesOf($bear, $two, $one, $three));
    }

    /** Strength of the Tajuru, Comet Storm: one more target for each kick, and X for each of them. */
    public function testOneMoreTargetForEachKick(): void
    {
        foreach (["Multikicker {1}\nChoose target creature, then choose another target creature for each time this spell was kicked. Put X +1/+1 counters on each of them.", "Multikicker {1}\nChoose any target, then choose another target for each time this spell was kicked. CARDNAME deals X damage to each of them."] as $i => $text) {
            $this->setUp();
            $this->lands(0, 'Forest', 5);
            $bears = [$this->bear(0, 'A', more: ['toughness' => '9']), $this->bear(1, 'B', more: ['toughness' => '9']), $this->bear(1, 'C')];
            $spell = $this->made(0, 'Instant', $text, ['manaCost' => '{X}'], GameObject::HAND);
            $aim = ["o:{$bears[0]}", "o:{$bears[1]}"];
            $this->rejects(fn () => $this->game->cast(0, $spell, 3, $aim));
            $this->rejects(fn () => $this->game->cast(0, $spell, 3, [...$aim, "o:{$bears[2]}"], 'kick'));
            $this->game->cast(0, $spell, 3, $aim, 'kick');
            $this->settle();
            $of = fn (int $id): int => $i === 0 ? $this->counters($id) : $this->game->objects[$id]->damage;
            $this->assertSame([3, 3, 0], array_map($of, $bears));
        }
    }

    /** Timesifter: the greatest mana value takes the next turn, and a tie goes on. */
    public function testTheGreatestCardTakesATurn(): void
    {
        $this->made(0, 'Artifact', "At the beginning of each upkeep, each player exiles the top card of their library. The player who exiled the card with the greatest mana value takes an extra turn after this one. If two or more players' cards are tied for greatest, the tied players repeat this process until the tie is broken.");
        $mine = $this->onTop(0, ['Left'], ['Five', 'Sorcery', '', ['manaCost' => '{5}']], ['Tie', 'Sorcery', '', ['manaCost' => '{3}']]);
        $theirs = $this->onTop(1, ['Left'], ['One', 'Sorcery', '', ['manaCost' => '{1}']], ['Tie', 'Sorcery', '', ['manaCost' => '{3}']]);
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->assertSame([GameObject::LIBRARY, GameObject::EXILE, GameObject::EXILE], $this->zonesOf(...$mine));
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], $this->zonesOf($theirs[1], $theirs[2]));
        $this->assertSame([0], $this->game->extraTurns);
    }

    /** Scrambleverse: everything but lands may change hands, and untaps. */
    public function testChanceGivesOutEverything(): void
    {
        $ids = array_map(fn (int $i): int => $this->bear($i % 2, "Bear {$i}"), range(0, 11));
        [$land] = $this->lands(0, 'Forest', 1);
        foreach ([...$ids, $land] as $id) {
            $this->game->objects[$id]->tapped = true;
        }
        $this->does('For each nonland permanent, choose a player at random. Then each player gains control of each permanent for which they were chosen. Untap those permanents.');
        $given = array_map(fn (int $id): int => $this->game->objects[$id]->controller, $ids);
        $this->assertNotSame(array_map(fn (int $i): int => $i % 2, range(0, 11)), $given);
        $this->assertSame([false, true, 0], [array_reduce($ids, fn (bool $any, int $id): bool => $any || $this->game->objects[$id]->tapped, false), $this->game->objects[$land]->tapped, $this->game->objects[$land]->controller]);
    }

    /** Genku, Future Shaper: each kind of token once in a turn. */
    public function testEachTokenOnceATurn(): void
    {
        $this->bear(0, 'Genku', "Whenever another nontoken permanent you control leaves the battlefield, choose one that hasn't been chosen this turn. Create a creature token with those characteristics.\n• 2/2 white Fox with vigilance.\n• 1/2 blue Moonfolk with flying.\n• 1/1 black Rat with lifelink.");
        foreach ([[0, 1, 2], [0, 1]] as $i => $left) {
            $this->dies($this->bear(0, "Bear {$i}"));
            $this->assertCount(count($left), $this->game->choiceAwaiting()['options']);
            $this->game->chooseMode(0, 0);
            $this->settle();
        }
        $names = array_map(fn (GameObject $one): string => $one->name(), $this->tokens(0));
        $this->assertCount(2, array_unique($names));
    }

    /** Emrakul, the World Anew: no spell can target her, nor anything that was cast this turn touch her. */
    public function testNothingCastThisTurnTouchesHer(): void
    {
        $emrakul = $this->bear(0, 'Emrakul', "Flying, protection from spells and from permanents that were cast this turn\nMadness—Pay six {C}.", ['colors' => []]);
        $spell = $this->made(0, 'Instant', 'Target creature gets +1/+1 until end of turn.', [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$emrakul}"]));
        $text = '{T}: Target creature gets +1/+1 until end of turn.';
        $old = $this->made(0, 'Artifact', $text);
        $this->uses($old, targets: [$emrakul]);
        $new = $this->does($text, type: 'Artifact');
        $this->rejects(fn () => $this->game->activate(0, $new, 0, ["o:{$emrakul}"]));
        $this->assertSame(3, $this->game->power($this->game->objects[$emrakul]));
        $this->assertSame('{C}{C}{C}{C}{C}{C}', $this->game->objects[$emrakul]->definition()->altCosts['madness']);
    }

    /** H.M.S. Bounty, Unlikely Timeship: one extra turn in the whole game. */
    public function testOnlyOneExtraTurnInTheGame(): void
    {
        $ship = $this->bear(0, 'Ship', 'Whenever CARDNAME deals combat damage to a player, draw a card. If you control a Whale and haven\'t begun an extra turn this game, take an extra turn after this one.');
        $this->attacks($ship);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([], $this->game->extraTurns);
        $this->bear(0, 'Whale', type: 'Creature — Whale');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->attacks($ship);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([0], $this->game->extraTurns);
        $this->passUntil(Step::PrecombatMain, 4);
        $this->assertSame(0, $this->game->active);
        $this->attacks($ship);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([[], 14], [$this->game->extraTurns, $this->life(1)]);
    }

    /** Gaea's Liege: your Forests, or theirs while it attacks. */
    public function testItIsAsBigAsTheForestsItLooksAt(): void
    {
        $liege = $this->bear(0, 'Liege', "As long as CARDNAME isn't attacking, its power and toughness are each equal to the number of Forests you control. As long as CARDNAME is attacking, its power and toughness are each equal to the number of Forests defending player controls.", ['power' => '*', 'toughness' => '*']);
        $this->lands(0, 'Forest', 2);
        $this->lands(1, 'Forest', 5);
        $this->assertSame(2, $this->game->power($this->game->objects[$liege]));
        $this->attacks($liege);
        $this->assertSame([5, 5], [$this->game->power($this->game->objects[$liege]), $this->game->toughness($this->game->objects[$liege])]);
    }

    /** Sarpadian Empires, Vol. VII: a color and a type that go together. */
    public function testAnEmpireIsChosen(): void
    {
        $this->lands(0, 'Swamp', 3);
        $book = $this->does("As this artifact enters, choose white Citizen, blue Camarid, black Thrull, red Goblin, or green Saproling.\n{3}, {T}: Create a 1/1 creature token of the chosen color and type.", type: 'Artifact');
        $this->word('Black Thrull');
        $this->uses($book);
        [$token] = $this->tokens(0);
        $this->assertSame([['B'], ['Thrull']], [$token->definition()->colors, $token->definition()->subtypes]);
        $this->assertCount(1, $this->tokens(0));
    }

    /** Ashes of the Fallen: creature cards in the graveyard have the chosen type. */
    public function testTheFallenAreOfTheChosenType(): void
    {
        $bear = $this->bear(0, 'Bear', zone: GameObject::GRAVEYARD);
        $other = $this->bear(1, 'Other', zone: GameObject::GRAVEYARD);
        $this->does("As CARDNAME enters, choose a creature type.\nEach creature card in your graveyard has the chosen creature type in addition to its other types.", type: 'Artifact');
        $this->word('Zombie');
        $back = $this->made(0, 'Sorcery', 'Return target Zombie card from a graveyard to its owner\'s hand.', [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $back, 0, ["o:{$other}"]));
        $this->game->cast(0, $back, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($bear));
    }

    /** Gonti, Night Minister: their card, played for any mana, and a Treasure for whoever plays what isn't theirs. */
    public function testPlayingTheirCardsMakesTreasures(): void
    {
        $gonti = $this->bear(0, 'Gonti', "Whenever a player casts a spell they don't own, that player creates a Treasure token.\nWhenever a creature deals combat damage to one of your opponents, its controller looks at the top card of that opponent's library and exiles it face down. They may play that card for as long as it remains exiled. Mana of any type can be spent to cast a spell this way.");
        [$card] = $this->onTop(1, ['Card', 'Creature — Bear', '', ['manaCost' => '{G}']]);
        $this->lands(0, 'Swamp', 1);
        $this->attacks($gonti);
        $this->passUntil(Step::PostcombatMain);
        if (($this->game->choiceAwaiting()['type'] ?? null) === 'look') {
            $this->takes([]);
        }
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([GameObject::EXILE, 'face down'], [$this->zone($card), $this->game->objects[$card]->exiledBy]);
        $this->does('You gain 1 life.');
        $this->assertCount(0, $this->tokens(0));
        $this->game->cast(0, $card, 0, [], $this->how($card));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($card), count($this->tokens(0))]);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->cast(1, $this->made(1, 'Sorcery', 'You gain 1 life.', [], GameObject::HAND));
        $this->settle();
        $this->assertCount(0, $this->tokens(1));
    }

    /** Ashling's Prerogative: the others enter tapped. */
    public function testTheOthersEnterTapped(): void
    {
        $this->does("As CARDNAME enters, choose odd or even. (Zero is even.)\nEach creature with mana value of the chosen quality has haste.\nEach creature without mana value of the chosen quality enters tapped.", type: 'Enchantment');
        $this->word('Odd');
        $this->lands(0, 'Forest', 5);
        foreach (['{3}' => false, '{2}' => true] as $cost => $tapped) {
            $id = $this->does('', more: ['manaCost' => $cost], type: 'Creature — Bear');
            $this->assertSame([$tapped, ! $tapped], [$this->game->objects[$id]->tapped, $this->game->hasKeyword($this->game->objects[$id], 'haste')]);
        }
    }

    /** Roar of Jukai: spliced for life that an opponent gains. */
    public function testAnOpponentGainsLifeForTheSplice(): void
    {
        $this->lands(0, 'Forest', 1);
        $roar = $this->made(0, 'Instant — Arcane', "If you control a Forest, each blocked creature gets +2/+2 until end of turn.\nSplice onto Arcane—An opponent gains 5 life.", ['manaCost' => '{2}{G}'], GameObject::HAND);
        $arcane = $this->made(0, 'Instant — Arcane', 'You gain 1 life.', ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->cast(0, $arcane, 0, [], "splice{$roar}");
        $this->settle();
        $this->assertSame([21, 25, GameObject::HAND], [$this->life(0), $this->life(1), $this->zone($roar)]);
    }
}
