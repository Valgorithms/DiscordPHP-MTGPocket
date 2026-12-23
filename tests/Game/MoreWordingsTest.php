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
 * Cleave, what follows `When you do` about a target, what is asked of the
 * player before, and other wordings of what the engine knows.
 *
 * @covers \MTGPocket\Game\TextParser
 * @covers \MTGPocket\Game\OtherwiseText
 * @covers \MTGPocket\Game\DoneByText
 * @covers \MTGPocket\Game\HappeningText
 */
final class MoreWordingsTest extends CopyTestCase
{
    /** Costs nothing, and stays in the hand. */
    private function inHand(string $text, string $type = 'Sorcery', array $more = [], int $seat = 0): int
    {
        return $this->made($seat, $type, $text, $more + ['manaCost' => '{0}'], GameObject::HAND);
    }

    private function has(int $id, string $keyword): bool
    {
        return (new \ReflectionMethod($this->game, 'hasKeyword'))->invoke($this->game, $this->game->objects[$id], $keyword);
    }

    private function attacksWith(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    /** Lunar Rejection. */
    public function testCleaveLeavesOutWhatIsInBrackets(): void
    {
        [$bear, $wolf] = [$this->bear(1), $this->bear(1, 'Wolf', '', [], 'Creature — Wolf')];
        $text = "Cleave {0}\nReturn target [Wolf or Werewolf] creature to its owner's hand.\nDraw a card.";
        $first = $this->inHand($text, 'Instant');
        $this->rejects(fn () => $this->game->cast(0, $first, 0, ["o:{$bear}"]));
        $hand = count($this->game->players[0]->hand);
        $this->game->cast(0, $first, 0, ["o:{$wolf}"]);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD, $hand], [$this->zone($wolf), $this->zone($bear), count($this->game->players[0]->hand)], 'One card for another.');
        $this->game->cast(0, $this->inHand($text, 'Instant'), 0, ["o:{$bear}"], 'cleave');
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($bear));
    }

    /** Lantern Flare. */
    public function testCleaveMakesItAnXThatIsPaid(): void
    {
        $this->bear(0);
        $big = $this->bear(1, 'Big', '', ['toughness' => '9']);
        $text = "Cleave {X}{R}\nCARDNAME deals X damage to target creature and you gain X life. [X is the number of creatures you control.]";
        $this->game->cast(0, $this->inHand($text), 0, ["o:{$big}"]);
        $this->settle();
        $this->assertSame([1, 21], [$this->game->objects[$big]->damage, $this->life(0)]);
        $this->lands(0, 'Mountain', 4);
        $this->game->cast(0, $this->inHand($text), 3, ["o:{$big}"], 'cleave');
        $this->settle();
        $this->assertSame([4, 24], [$this->game->objects[$big]->damage, $this->life(0)]);
    }

    /** Murdock's Crusade. */
    public function testTeamworkChoosesBoth(): void
    {
        $giant = $this->bear(1, 'Giant', '', ['toughness' => '5']);
        $aura = $this->made(1, 'Enchantment', '', ['manaCost' => '{4}', 'manaValue' => 4]);
        $this->bear(0, 'Mate', '', ['power' => '4']);
        $id = $this->inHand("Teamwork 4\nChoose one. If this spell was cast using teamwork, choose both instead.\n• Exile target creature with toughness 4 or greater.\n• Exile target enchantment with mana value 4 or greater.");
        $this->assertSame([], $this->game->objects[$id]->printed()->unsupported);
        $this->game->cast(0, $id, 0, ["o:{$giant}", "o:{$aura}"], 'm0+1,entwine');
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], [$this->zone($giant), $this->zone($aura)]);
    }

    /** Back for More: the creature that was returned fights, not the spell. */
    public function testItFightsOnceItIsBack(): void
    {
        $dead = $this->bear(0, 'Dead', '', ['power' => '4', 'toughness' => '4'], 'Creature — Bear', GameObject::GRAVEYARD);
        $theirs = $this->bear(1, 'Theirs', '', ['toughness' => '3']);
        $this->does('Return target creature card from your graveyard to the battlefield. When you do, it fights up to one target creature you don\'t control.', [$dead]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($dead));
        $this->restore();
        if ($this->game->pendingTriggers !== []) {
            $this->game->chooseTriggerTargets(0, ["o:{$theirs}"]);
        }
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 2], [$this->zone($theirs), $this->game->objects[$dead]->damage]);
    }

    /** Pulse of the Forge. */
    public function testAsksOfThatPlayer(): void
    {
        $text = 'CARDNAME deals 4 damage to target player. Then if that player has more life than you, return CARDNAME to its owner\'s hand.';
        $pulse = $this->inHand($text, 'Instant');
        $this->game->players[0]->life = 15;
        $this->game->cast(0, $pulse, 0, ['p:1']);
        $this->settle();
        $this->assertSame([16, GameObject::HAND], [$this->life(1), $this->zone($pulse)]);
        $this->game->cast(0, $pulse, 0, ['p:1']);
        $this->settle();
        $this->assertSame([12, GameObject::GRAVEYARD], [$this->life(1), $this->zone($pulse)]);
        $own = $this->inHand($text, 'Instant');
        $this->game->players[0]->life = 40;
        $this->game->cast(0, $own, 0, ['p:0']);
        $this->settle();
        $this->assertSame([36, GameObject::GRAVEYARD], [$this->life(0), $this->zone($own)], 'Nobody has more life than themselves.');
    }

    /** Hidetsugu's Second Rite. */
    public function testExactlySoMuchLife(): void
    {
        $text = 'If target player has exactly 10 life, CARDNAME deals 10 damage to that player.';
        foreach ([11 => 11, 9 => 9, 10 => 0] as $before => $after) {
            $this->game->players[1]->life = $before;
            $this->game->cast(0, $this->inHand($text, 'Instant'), 0, ['p:1']);
            $this->settle();
            $this->assertSame($after, $this->life(1));
        }
    }

    /** Ayara's Oathsworn. */
    public function testExactlyFourCounters(): void
    {
        $own = $this->bear(0, 'Oathsworn', 'Whenever CARDNAME attacks, if it has fewer than four +1/+1 counters on it, put a +1/+1 counter on it. Then if it has exactly four +1/+1 counters on it, draw a card.');
        $hand = fn (): int => count($this->game->players[0]->hand);
        foreach ([2 => [3, 0], 3 => [4, 1], 4 => [4, 0]] as $has => [$then, $draws]) {
            $this->game->objects[$own]->counters = ['+1/+1' => $has];
            $this->passUntil(Step::BeginCombat, $this->game->turn);
            $before = $hand();
            $this->attacksWith($own);
            $this->assertSame([$then, $draws], [$this->game->objects[$own]->counter('+1/+1'), $hand() - $before]);
            $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        }
    }

    /** Grasping Giant: the one that blocks, and only as long as this one stays. */
    public function testHoldsWhatBlocksIt(): void
    {
        $giant = $this->bear(0, 'Giant', 'Whenever CARDNAME becomes blocked by a creature, exile that creature until CARDNAME leaves the battlefield.');
        $wall = $this->bear(1, 'Wall');
        $this->attacksWith($giant);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$wall => $giant]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::BATTLEFIELD], [$this->zone($wall), $this->zone($giant)]);
        $this->passUntil(Step::PostcombatMain);
        $this->does('Destroy target creature.', [$giant]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($wall));
    }

    /** Nullstone Gargoyle: whoever casts it. */
    public function testTheFirstOfATurn(): void
    {
        $this->bear(0, 'Gargoyle', 'Whenever the first noncreature spell of a turn is cast, counter that spell.');
        $bear = $this->inHand('', 'Creature — Bear', ['power' => '2', 'toughness' => '2']);
        $spells = [$this->inHand('You gain 3 life.', 'Instant'), $this->inHand('You gain 3 life.', 'Instant', [], 1)];
        $this->game->cast(0, $bear);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->game->cast(0, $spells[0]);
        $this->settle();
        $this->game->pass(0);
        $this->game->cast(1, $spells[1]);
        $this->settle();
        $this->assertSame([20, 23], [$this->life(0), $this->life(1)]);
    }

    /** Kolodin, Triumph Caster, and Guidelight Matrix. */
    public function testBecomesSaddled(): void
    {
        $mount = $this->bear(0, 'Horse', "Whenever CARDNAME attacks while saddled, draw a card.\nSaddle 2", [], 'Creature — Horse Mount');
        $matrix = $this->made(0, 'Artifact', '{T}: Target Mount you control becomes saddled until end of turn. Activate only as a sorcery.');
        $this->assertFalse($this->has($mount, 'saddled'));
        $this->game->activate(0, $matrix, 0, ["o:{$mount}"]);
        $this->settle();
        $this->assertSame([true, false], [$this->has($mount, 'saddled'), $this->has($matrix, 'saddled')]);
        $this->bear(0, 'Kolodin', 'Whenever a Mount you control enters, it becomes saddled until end of turn.');
        $new = $this->inHand('Saddle 1', 'Creature — Mount', ['power' => '1', 'toughness' => '1']);
        $this->game->cast(0, $new);
        $this->settle();
        $this->assertTrue($this->has($new, 'saddled'));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertFalse($this->has($new, 'saddled'));
    }

    /** Guerrilla Tactics, of an instant. */
    public function testAnInstantThatIsDiscarded(): void
    {
        $text = 'When a spell or ability an opponent controls causes you to discard CARDNAME, it deals 4 damage to any target.';
        $mine = $this->inHand($text, 'Instant');
        $this->does('Discard your hand.');
        $this->assertSame([GameObject::GRAVEYARD, []], [$this->zone($mine), $this->game->pendingTriggers], 'My own spell.');
        $theirs = $this->inHand($text, 'Instant', [], 1);
        $this->does('Each opponent discards their hand.');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($theirs));
        $this->game->chooseTriggerTargets(1, ['p:0']);
        $this->settle();
        $this->assertSame(16, $this->life(0));
    }

    /** Fraying Sanity: as many as were put there from anywhere. */
    public function testTheEnchantedPlayerMills(): void
    {
        for ($i = 0; $i < 9; $i++) {
            $this->bear(1, "Card {$i}", '', [], 'Creature — Bear', GameObject::LIBRARY);
        }
        $curse = $this->inHand("Enchant player\nAt the beginning of each end step, enchanted player mills X cards, where X is the number of cards put into their graveyard from anywhere this turn.", 'Enchantment — Aura Curse');
        $this->game->cast(0, $curse, 0, ['p:1']);
        $this->settle();
        $bear = $this->bear(1);
        $this->does('Destroy target creature.', [$bear]);
        $this->does('Each opponent mills two cards.');
        $before = count($this->game->players[1]->graveyard);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(2 * $before, count($this->game->players[1]->graveyard));
        $this->assertGreaterThan(0, $before);
    }

    /** Hedge Shredder, Malevolent Witchkite, Scion of Draco and Angrath's last ability. */
    public function testOtherWordingsOfTheSame(): void
    {
        $this->bear(0, 'Shredder', 'Whenever one or more land cards are put into your graveyard from your library, put them onto the battlefield tapped.');
        $lands = [$this->made(0, 'Land', '', [], GameObject::LIBRARY), $this->made(0, 'Land', '', [], GameObject::LIBRARY)];
        $this->does('Mill two cards.');
        $this->assertSame([true, true], array_map(fn (int $id) => $this->zone($id) === GameObject::BATTLEFIELD && $this->game->objects[$id]->tapped, $lands));

        $this->bear(0, 'Scion', 'Each creature you control has vigilance if it\'s white, hexproof if it\'s blue, lifelink if it\'s black, first strike if it\'s red, and trample if it\'s green.');
        $black = $this->bear(0, 'Black', '', ['colors' => ['B']]);
        $this->assertSame([true, false], [$this->has($black, 'lifelink'), $this->has($black, 'trample')]);

        [$one, $two] = [$this->bear(1, 'One', '', ['power' => '3']), $this->bear(1, 'Two')];
        $this->game->cast(0, $this->inHand('Destroy all creatures target opponent controls. CARDNAME deals damage to that player equal to their total power.'), 0, ['p:1']);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, 15], [$this->zone($one), $this->zone($two), $this->life(1)]);

        $artifact = $this->made(0, 'Artifact');
        $this->does('When CARDNAME enters, sacrifice any number of artifacts, enchantments, and/or tokens, then draw that many cards.', [], 0, [], 'Creature — Dragon');
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([$artifact], $choice['cards'], 'Not a land.');
        $hand = count($this->game->players[0]->hand);
        $this->game->choosePick(0, $choice['id'], $artifact);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 1], [$this->zone($artifact), count($this->game->players[0]->hand) - $hand]);
    }

    /** Ravenous Slime's `a number of counters equal to …`. */
    public function testAsManyCountersAsItsPower(): void
    {
        $slime = $this->bear(0, 'Slime', "Whenever an artifact is put into a graveyard from the battlefield, put a number of +1/+1 counters equal to that artifact's power on CARDNAME.");
        [$golem, $stone] = [$this->bear(1, 'Golem', '', ['power' => '3'], 'Artifact Creature — Golem'), $this->made(1, 'Artifact')];
        $this->does('Destroy target artifact.', [$stone]);
        $this->assertSame(0, $this->game->objects[$slime]->counter('+1/+1'));
        $this->does('Destroy target artifact.', [$golem]);
        $this->assertSame(3, $this->game->objects[$slime]->counter('+1/+1'));
    }
}
