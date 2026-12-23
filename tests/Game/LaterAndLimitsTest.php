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
 * What comes back later and on what condition, how large an X may be, and other wordings of single cards.
 *
 * @covers \MTGPocket\Game\AmountText
 * @covers \MTGPocket\Game\ChosenX
 * @covers \MTGPocket\Game\CombatText
 * @covers \MTGPocket\Game\CommandText
 * @covers \MTGPocket\Game\LaterText
 * @covers \MTGPocket\Game\StandingText
 * @covers \MTGPocket\Game\TurnText
 * @covers \MTGPocket\Game\WordingText
 */
final class LaterAndLimitsTest extends CopyTestCase
{
    private function object(int $id): GameObject
    {
        return $this->game->objects[$id];
    }

    private function has(int $id, string $keyword): bool
    {
        return (new \ReflectionMethod($this->game, 'hasKeyword'))->invoke($this->game, $this->object($id), $keyword);
    }

    private function sword(int $on, string $text): int
    {
        $id = $this->made(0, 'Artifact — Equipment', $text);
        $this->object($id)->attachedTo = $on;

        return $id;
    }

    private function attacksWith(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    private function decides(string $option): void
    {
        $this->assertSame('optional_cost', $this->game->decision(0));
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    private function paysX(string $x): void
    {
        $this->assertSame('word', $this->game->decision(0));
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], $x);
        $this->settle();
    }

    private function drawnBy(int $seat, callable $does): int
    {
        $before = count($this->game->players[$seat]->hand);
        $does();

        return count($this->game->players[$seat]->hand) - $before;
    }

    /** Silver-Fur Master: only ninjutsu abilities, and only those you activate. */
    public function testNinjutsuCostsLess(): void
    {
        $ninja = $this->made(0, 'Creature — Ninja', 'Ninjutsu {1}{U}', [], GameObject::HAND);
        $bear = $this->bear(0);
        $this->lands(0, 'Island', 1);
        $this->attacksWith($bear);
        $this->passUntil(Step::DeclareBlockers);
        $this->rejects(fn () => $this->game->ninjutsu(0, $ninja, $bear));
        $this->made(0, 'Creature — Human', 'Ninjutsu abilities you activate cost {1} less to activate.');
        $this->restore();
        $this->game->ninjutsu(0, $ninja, $bear);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND], [$this->zone($ninja), $this->zone($bear)]);
    }

    /** Slayer's Cleaver: someone else blocking it is not enough while an Eldrazi could. */
    public function testMustBeBlockedByAnEldrazi(): void
    {
        $bear = $this->bear(0);
        $this->sword($bear, 'Equipped creature gets +3/+1 and must be blocked by an Eldrazi if able.');
        [$other, $eldrazi] = [$this->bear(1, 'Other'), $this->bear(1, 'Spawn', type: 'Creature — Eldrazi')];
        $this->attacksWith($bear);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$other => $bear]);
        $this->assertSame([$other => $bear, $eldrazi => $bear], $this->game->blockers);
    }

    public function testNeedsNoOtherBlockerWithoutAnEldrazi(): void
    {
        $bear = $this->bear(0);
        $this->sword($bear, 'Equipped creature gets +3/+1 and must be blocked by an Eldrazi if able.');
        $this->bear(1);
        $this->object($this->bear(1, 'Spawn', type: 'Creature — Eldrazi'))->tapped = true;
        $this->attacksWith($bear);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, []);
        $this->assertSame([], $this->game->blockers);
    }

    /** Shanna, Purifying Blade. */
    public function testXIsNoMoreThanTheLifeGained(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of your end step, you may pay {X}. If you do, draw X cards. X can\'t be greater than the amount of life you gained this turn.');
        $this->lands(0, 'Forest', 5);
        $this->does('You gain 2 life.');
        $this->passUntil(Step::End);
        $this->settle();
        $this->rejects(fn () => $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], '3'));
        $this->assertSame(2, $this->drawnBy(0, fn () => $this->paysX('2')));
    }

    /** Well of Lost Dreams: of this gain alone. */
    public function testXIsNoMoreThanWhatWasJustGained(): void
    {
        $this->made(0, 'Artifact', 'Whenever you gain life, you may pay {X}, where X is less than or equal to the amount of life you gained. If you do, draw X cards.');
        $this->lands(0, 'Forest', 6);
        foreach (['3' => '4', '1' => '2'] as $gained => $more) {
            $this->does("You gain {$gained} life.");
            $this->rejects(fn () => $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], $more));
            $this->assertSame((int) $gained, $this->drawnBy(0, fn () => $this->paysX((string) $gained)));
        }
    }

    /** Obeka, Splitter of Seconds. */
    public function testAsManyUpkeepsAsDamage(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of your upkeep, you gain 1 life.');
        $obeka = $this->bear(0, 'Obeka', 'Whenever this creature deals combat damage to a player, you get that many additional upkeep steps after this phase.');
        $this->attacksWith($obeka);
        $this->passUntil(Step::PostcombatMain);
        $this->settle();
        $this->assertSame([22, 18, 0], [$this->life(0), $this->life(1), $this->game->active]);
    }

    /** Screaming Nemesis: for good, and only whom it hit. */
    public function testThatPlayerNeverGainsLifeAgain(): void
    {
        $nemesis = $this->bear(0, 'Nemesis', "Whenever this creature is dealt damage, it deals that much damage to any other target. If a player is dealt damage this way, they can't gain life for the rest of the game.", ['toughness' => '9']);
        $target = $this->bear(1);
        foreach ([["o:{$target}", 21], ['p:1', 19]] as [$whom, $life]) {
            $this->does('CARDNAME deals 2 damage to target creature.', [$nemesis]);
            $this->game->chooseTriggerTargets(0, [$whom]);
            $this->settle();
            $this->does('Each player gains 1 life.');
            $this->assertSame($life, $this->life(1));
        }
        $this->assertSame(22, $this->life(0));
        $this->does('Destroy target creature.', [$nemesis]);
        $this->does('Each player gains 1 life.');
        $this->assertSame([23, 19], [$this->life(0), $this->life(1)], 'It does not need the creature any more.');
    }

    /** All Will Be One. */
    public function testCountersOnPlayersCountToo(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you put one or more counters on a permanent or player, this enchantment deals that much damage to target opponent, creature an opponent controls, or planeswalker an opponent controls.');
        [$mine, $theirs] = [$this->bear(0, 'Mine'), $this->bear(1)];
        $this->does('Target creature gets +0/+0 until end of turn. Put three +1/+1 counters on it.', [$mine]);
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$mine}"]));
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ['p:0']));
        $this->game->chooseTriggerTargets(0, ["o:{$theirs}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($theirs));
        $this->does('Each opponent gets two poison counters.');
        $this->assertSame([2, 18], [$this->game->players[1]->poison, $this->life(1)]);
        $this->does('You get {E}{E}{E}.');
        $this->assertSame(15, $this->life(1));
    }

    /** Obzedat, Ghost Council. */
    public function testComesBackWithHasteAtYourNextUpkeep(): void
    {
        $id = $this->bear(0, 'Obzedat', 'At the beginning of your end step, you may exile this creature. If you do, return it to the battlefield under its owner\'s control at the beginning of your next upkeep. It gains haste.');
        $this->passUntil(Step::End);
        $this->settle();
        $this->decides('accept');
        $this->assertSame(GameObject::EXILE, $this->zone($id));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame(GameObject::EXILE, $this->zone($id), 'Not in the upkeep of the other player.');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($id), $this->has($id, 'haste')]);
    }

    /** Phytotitan: of its owner, whoever controlled it. */
    public function testComesBackAtItsOwnersNextUpkeep(): void
    {
        $id = $this->bear(1, 'Titan', "When this creature dies, return it to the battlefield tapped under its owner's control at the beginning of their next upkeep.");
        $this->does('Gain control of target creature.', [$id]);
        $this->does('Destroy target creature.', [$id]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($id));
        $this->passUntil(Step::Draw, 2);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 1, true], [$this->zone($id), $this->object($id)->controller, $this->object($id)->tapped]);
    }

    /** Saffi Eriksdotter: only if it comes to your graveyard. */
    public function testOnlyWhatComesToYourGraveyardReturns(): void
    {
        [$mine, $theirs] = [$this->bear(0, 'Mine'), $this->bear(1)];
        foreach ([[$mine, GameObject::BATTLEFIELD], [$theirs, GameObject::GRAVEYARD]] as [$id, $zone]) {
            $saffi = $this->bear(0, 'Saffi', 'Sacrifice this creature: When target creature is put into your graveyard this turn, return that card to the battlefield.');
            $this->game->activate(0, $saffi, 0, ["o:{$id}"]);
            $this->settle();
            $this->does('Destroy target creature.', [$id]);
            $this->assertSame([$zone, GameObject::GRAVEYARD], [$this->zone($id), $this->zone($saffi)]);
        }
    }

    /** Shirei, Shizo's Caretaker: asked at the end step, and only while Shirei is still there. */
    public function testReturnsOnlyWhileItIsStillThere(): void
    {
        foreach ([true, false] as $there) {
            $this->newGame();
            $shirei = $this->bear(0, 'Shirei', 'Whenever a creature with power 1 or less is put into your graveyard from the battlefield, you may return that card to the battlefield at the beginning of the next end step if this creature is still on the battlefield.');
            [$small, $big] = [$this->bear(0, 'Small', '', ['power' => '1']), $this->bear(0, 'Big')];
            $this->does('Destroy target creature.', [$small]);
            $this->does('Destroy target creature.', [$big]);
            if (! $there) {
                $this->does('Destroy target creature.', [$shirei]);
            }
            $this->passUntil(Step::End);
            $this->settle();
            if ($there) {
                $this->decides('accept');
            }
            $this->assertNull($this->game->choiceAwaiting());
            $this->assertSame([$there ? GameObject::BATTLEFIELD : GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($small), $this->zone($big)]);
        }
    }

    /** Rushed Rebirth; Vivien, Monsters' Advocate: less than the creature it waited for, not than the spell. */
    public function testLesserManaValueThanWhatItWaitedFor(): void
    {
        $bear = $this->bear(1, 'Bear', '', ['manaCost' => '{3}{G}']);
        [$three, $four] = [$this->bear(0, 'Three', '', ['manaCost' => '{2}{G}'], zone: GameObject::LIBRARY), $this->bear(0, 'Four', '', ['manaCost' => '{3}{G}'], zone: GameObject::LIBRARY)];
        $this->does('Choose target creature. When that creature dies this turn, search your library for a creature card with lesser mana value, put it onto the battlefield tapped, then shuffle.', [$bear]);
        $this->does('Destroy target creature.', [$bear]);
        $this->rejects(fn () => $this->game->take(0, [$four]));
        $this->game->take(0, [$three]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::LIBRARY], [$this->zone($three), $this->zone($four)]);
    }

    /** Silence the Believers. */
    public function testExilesTheAurasAttachedToThem(): void
    {
        [$bear, $other, $spared] = [$this->bear(1), $this->bear(1, 'Other'), $this->bear(1, 'Spared')];
        $auras = array_map(function (int $on): int {
            $id = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +1/+1.");
            $this->object($id)->attachedTo = $on;

            return $id;
        }, [$bear, $other, $spared]);
        $sword = $this->sword($bear, 'Equipped creature gets +1/+0.');
        $spell = $this->made(0, 'Instant', 'Exile any number of target creatures and all Auras attached to them.', [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ["o:{$bear}", "o:{$other}", '-']);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD], array_map($this->zone(...), [$bear, $other, $spared]));
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [...$auras, $sword]));
    }

    /** Krothuss, Lord of the Deep. */
    public function testTwoTokensForAKraken(): void
    {
        $id = $this->bear(0, 'Krothuss', "Whenever this creature attacks, create a tapped and attacking token that's a copy of another target attacking creature. If that creature is a Kraken, Leviathan, Octopus, or Serpent, create two of those tokens instead.");
        [$bear, $kraken] = [$this->bear(0), $this->bear(0, 'Kraken', type: 'Creature — Kraken')];
        $this->attacksWith($id, $bear, $kraken);
        $this->game->chooseTriggerTargets(0, ["o:{$kraken}"]);
        $this->settle();
        $this->assertSame([['Kraken', true], ['Kraken', true]], array_map(fn (GameObject $token) => [$token->definition()->name, $token->tapped && isset($this->game->attackers[$token->id])], $this->tokens(0)));
    }

    /** Shuri, Wakandan Inventor. */
    public function testBecomesACopyOnlyAsASorcery(): void
    {
        $id = $this->bear(0, 'Shuri', "{T}: Target artifact you control becomes a copy of a second target artifact you control until end of turn, except it isn't legendary. Activate only as a sorcery.");
        [$one, $two] = [$this->made(0, 'Artifact', '', ['name' => 'One']), $this->made(0, 'Legendary Artifact', '', ['name' => 'Two'])];
        $theirs = $this->made(1, 'Artifact', '', ['name' => 'Theirs']);
        $this->rejects(fn () => $this->game->activate(0, $id, 0, ["o:{$one}", "o:{$theirs}"]));
        $this->game->activate(0, $id, 0, ["o:{$one}", "o:{$two}"]);
        $this->settle();
        $this->assertSame(['Two', 'Artifact', 'Two'], [$this->object($one)->definition()->name, $this->object($one)->definition()->typeLine, $this->object($two)->definition()->name]);
        $this->object($id)->tapped = false;
        $this->passUntil(Step::BeginCombat);
        $this->rejects(fn () => $this->game->activate(0, $id, 0, ["o:{$one}", "o:{$two}"]));
    }

    /** Shorecrasher Elemental. */
    public function testComesBackFaceDown(): void
    {
        $id = $this->bear(0, 'Shorecrasher', "{0}: Exile this creature, then return it to the battlefield face down under its owner's control.\nMegamorph {U}", ['power' => '3', 'toughness' => '3']);
        $this->game->activate(0, $id, 0);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, true, 2], [$this->zone($id), $this->object($id)->faceDown, $this->game->power($this->object($id))]);
    }

    /** Sarek, Federation Ambassador. */
    public function testACardForEveryFiveCreatureTypes(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of combat on your turn, draw a card for every five creature types among non-Borg creatures you control.');
        foreach (['Bear Human Elf Goblin', 'Cat Dog Bird Fish Snake', 'Borg Rat Bat', 'Human Elf'] as $types) {
            $this->bear(0, $types, type: "Creature — {$types}");
        }
        $this->assertSame(1, $this->drawnBy(0, function (): void {
            $this->passUntil(Step::BeginCombat);
            $this->settle();
        }));
    }

    /** Self-Destruct. */
    public function testHitsItselfAsHard(): void
    {
        $bear = $this->bear(0, 'Bear', '', ['power' => '4', 'toughness' => '9']);
        $text = 'Target creature you control deals X damage to any other target and X damage to itself, where X is its power.';
        $spell = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$bear}", "o:{$bear}"]));
        $this->game->cast(0, $spell, 0, ["o:{$bear}", 'p:1']);
        $this->settle();
        $this->assertSame([4, 16], [$this->object($bear)->damage, $this->life(1)]);
    }

    /** Pharika's Spawn: only when it escaped. */
    public function testOnlyAsItEscapes(): void
    {
        $text = "Escape—{B}, Exile two other cards from your graveyard.\nThis creature escapes with two +1/+1 counters on it. When it enters this way, each opponent sacrifices a non-Gorgon creature of their choice.";
        [$bear, $gorgon] = [$this->bear(1), $this->bear(1, 'Gorgon', type: 'Creature — Gorgon')];
        $this->does($text, type: 'Creature — Gorgon');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->bear(0, 'Fodder', zone: GameObject::GRAVEYARD);
        $this->bear(0, 'More', zone: GameObject::GRAVEYARD);
        $this->lands(0, 'Swamp', 1);
        $spawn = $this->bear(0, 'Spawn', $text, zone: GameObject::GRAVEYARD);
        $this->game->cast(0, $spawn, 0, [], 'es');
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, ['+1/+1' => 2]], [$this->zone($spawn), $this->object($spawn)->counters]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($bear), $this->zone($gorgon)]);
    }

    /** Talion, the Kindly Lord: any of the three. */
    public function testAnyOfThreeNumbers(): void
    {
        $id = $this->does("As this creature enters, choose a number between 1 and 10.\nWhenever you cast a spell with mana value, power, or toughness equal to the chosen number, you gain 1 life.", type: 'Creature — Faerie');
        $this->paysX('3');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($id));
        foreach ([['{0}', '3', '1', 21], ['{0}', '1', '3', 22], ['{0}', '1', '1', 22]] as [$cost, $power, $toughness, $life]) {
            $this->does('', [], more: ['manaCost' => $cost, 'power' => $power, 'toughness' => $toughness], type: 'Creature — Bear');
            $this->assertSame($life, $this->life(0));
        }
    }

    /** Tide of War. */
    public function testBlockersOrTheBlockedAreSacrificed(): void
    {
        $this->made(0, 'Enchantment', 'Whenever one or more creatures block, flip a coin. If you win the flip, each blocking creature is sacrificed by its controller. If you lose the flip, each blocked creature is sacrificed by its controller.');
        $bears = [$this->bear(0), $this->bear(0, 'Free')];
        $blocker = $this->bear(1, 'Blocker');
        $this->attacksWith(...$bears);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$blocker => $bears[0]]);
        $this->settle();
        $gone = array_values(array_filter([$blocker, ...$bears], fn (int $id) => $this->zone($id) === GameObject::GRAVEYARD));
        $this->assertCount(1, $gone);
        $this->assertNotSame($bears[1], $gone[0]);
    }

    /** The Notary Hobbits; Tom, Bert, and William. */
    public function testCardsThatAreSeveral(): void
    {
        $this->does("When Hobbits enter, if they're not a token, create two tokens that are copies of them, except the tokens aren't legendary.", more: ['name' => 'Hobbits'], type: 'Legendary Creature — Halfling');
        $this->assertSame(['Creature — Halfling', 'Creature — Halfling'], array_map(fn (GameObject $token) => $token->definition()->typeLine, $this->tokens(0)));
        $trolls = $this->bear(0, 'Trolls', "When Trolls die, if they were a creature, return them to the battlefield. They're an artifact. (They're no longer a creature.)");
        for ($times = 0; $times < 2; $times++) {
            $this->does('Destroy target permanent.', [$trolls]);
            $this->assertSame($times === 0 ? GameObject::BATTLEFIELD : GameObject::GRAVEYARD, $this->zone($trolls));
        }
    }

    /** Unlucky Cabbage Merchant: nobody knows where in the library it is. */
    public function testIsShuffledInAfterTheSearch(): void
    {
        $merchant = $this->bear(0, 'Merchant', "Sacrifice a Food: You gain 1 life.\nWhenever you sacrifice a Food, you may search your library for a basic land card and put it onto the battlefield tapped. If you search your library this way, put this creature on the bottom of its owner's library, then shuffle.");
        $forest = $this->made(0, 'Basic Snow Land — Forest', '', ['name' => 'Snow Forest'], GameObject::LIBRARY);
        foreach ([[[], GameObject::BATTLEFIELD], [[$forest], GameObject::LIBRARY]] as [$found, $zone]) {
            $this->made(0, 'Artifact — Food', '', ['name' => 'Food '.count($found)]);
            $this->game->activate(0, $merchant, 0);
            $this->settle();
            $this->game->take(0, $found);
            $this->settle();
            $this->assertSame($zone, $this->zone($merchant));
        }
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($forest), $this->object($forest)->tapped]);
    }

    /** Surge of Salvation. */
    public function testYouAndWhatYouControlHaveHexproof(): void
    {
        [$mine, $theirs] = [$this->bear(0), $this->bear(1)];
        $this->does('You and permanents you control gain hexproof until end of turn.');
        $this->assertSame([true, false], [$this->has($mine, 'hexproof'), $this->has($theirs, 'hexproof')]);
        $this->assertTrue((new \ReflectionMethod($this->game, 'isGuarded'))->invoke($this->game, 0, 1, null));
    }
}
