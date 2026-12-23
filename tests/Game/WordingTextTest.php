<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What cards say in other words than most, and the rules of a turn that a
 * permanent changes: the legend rule, counters that can't be put on
 * something, how many cards are drawn.
 *
 * @covers \MTGPocket\Game\WordingText
 * @covers \MTGPocket\Game\Standing
 */
final class WordingTextTest extends CopyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->game->setAutoPass(0, false);
        $this->game->setAutoPass(1, false);
    }

    /** @return int[] Power and toughness. */
    private function size(int $id): array
    {
        return [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
    }

    /** Puts a card on top of a library. */
    private function onTop(int $seat, string $type, string $name): int
    {
        return $this->made($seat, $type, '', ['name' => $name], GameObject::LIBRARY);
    }

    /** Uses the ability of a permanent of Alice's. */
    private function uses(int $id, int $ability = 0, array $targets = []): void
    {
        $this->game->activate(0, $id, $ability, $targets);
        $this->settle();
    }

    /** Has Bob cast a free spell while Alice holds priority back. */
    private function answers(string $text, array $targets = [], string $type = 'Instant'): int
    {
        $id = $this->made(1, $type, $text, [], GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $id, 0, array_map(fn (int $target) => "o:{$target}", $targets));

        return $id;
    }

    public function testOneOfTwo(): void
    {
        $shifter = $this->bear(0, 'Shifter', '{0}: CARDNAME gets +1/-1 or -1/+1 until end of turn.');
        $this->uses($shifter, 1);
        $this->assertSame([1, 3], $this->size($shifter));
        $this->uses($shifter, 0);
        $this->uses($shifter, 0);
        $this->assertSame([3, 1], $this->size($shifter));

        $this->bear(0, 'Baker', 'When CARDNAME enters, create a Food token or a Treasure token.', ['manaCost' => '{0}'], 'Creature — Dwarf', GameObject::HAND);
        $this->game->cast(0, end($this->game->players[0]->hand));
        $this->settle();
        $this->assertNotNull($this->game->choiceAwaiting());
        $this->game->chooseMode(0, 1);
        $this->settle();
        $this->assertSame(['Treasure'], array_map(fn (GameObject|int $token) => (is_int($token) ? $this->game->objects[$token] : $token)->name(), array_values($this->tokens(0))));
    }

    public function testExploringAsksForTheCard(): void
    {
        $scout = $this->bear(0, 'Scout');
        $watcher = $this->bear(0, 'Watcher', "Whenever a creature you control explores a land card, you gain 1 life.\nWhenever a creature you control explores a nonland card, you gain 5 life.");
        $elf = $this->onTop(0, 'Creature — Elf', 'Deep Elf');
        $ogre = $this->onTop(0, 'Creature — Ogre', 'Top Ogre');
        $this->does('Target creature you control explores, then it explores again.', [$scout]);
        $this->assertSame([3, 3], $this->size($scout));
        $this->restore();
        $this->game->arrange(0, [$ogre]);
        $this->assertSame([GameObject::GRAVEYARD, [4, 4]], [$this->zone($ogre), $this->size($scout)]);
        // The second time, the card stays on top.
        $this->game->arrange(0, []);
        $this->settle();
        $this->assertSame([GameObject::LIBRARY, $elf, 30], [$this->zone($elf), end($this->game->players[0]->library), $this->life(0)]);
        $this->assertSame([2, 2], $this->size($watcher));

        $land = $this->onTop(0, 'Land', 'Hidden Dale');
        $this->does('Target creature you control explores.', [$scout]);
        $this->assertSame([GameObject::HAND, [4, 4], 31], [$this->zone($land), $this->size($scout), $this->life(0)]);
    }

    public function testExploringSoManyTimes(): void
    {
        $this->lands(0, 'Forest', 2);
        foreach (['One', 'Two', 'Three'] as $name) {
            $this->onTop(0, 'Land', "Dale {$name}");
        }
        $scout = $this->bear(0, 'Spelunker', 'When CARDNAME enters, it explores X times.', ['manaCost' => '{X}'], 'Creature — Scout', GameObject::HAND);
        $hand = count($this->game->players[0]->hand);
        $this->game->cast(0, $scout, 2);
        $this->settle();
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
        $this->assertSame([2, 2], $this->size($scout));
    }

    public function testSomethingFollowsAPayment(): void
    {
        $this->lands(1, 'Island', 2);
        $bear = $this->made(1, 'Sorcery', 'You gain 3 life.', [], GameObject::HAND);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->cast(1, $bear);
        $counter = $this->made(0, 'Instant', 'Counter target spell unless its controller pays {2}. If they do, you gain 4 life.', [], GameObject::HAND);
        $this->game->pass(1);
        $this->game->cast(0, $counter, 0, ['s:'.$this->game->stack[0]['id']]);
        $this->settle();
        $this->assertSame('optional_cost', $this->game->decision(1));
        $this->restore();
        $this->game->chooseOptional(1, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame([24, 23], [$this->life(0), $this->life(1)]);
    }

    public function testWhatTheTargetWas(): void
    {
        $text = 'Destroy target land. If that land was nonbasic, CARDNAME deals 2 damage to the land\'s controller.';
        $this->does($text, $this->lands(1, 'Forest', 1));
        $this->assertSame(20, $this->life(1));
        $this->does($text, [$this->made(1, 'Land', '', ['name' => 'Odd Vale'])]);
        $this->assertSame(18, $this->life(1));

        $text = 'Return target creature you control to its owner\'s hand. If that creature is a Bird, Frog, Otter, or Rat, you gain 3 life.';
        $this->does($text, [$this->bear(0)]);
        $this->assertSame(20, $this->life(0));
        $this->does($text, [$this->bear(0, 'Otter', '', [], 'Creature — Otter')]);
        $this->assertSame(23, $this->life(0));

        $text = 'Destroy target blue permanent. If that permanent was a Jace planeswalker, you gain 3 life.';
        $this->does($text, [$this->bear(1, 'Merfolk', '', ['colors' => ['U']])]);
        $this->assertSame(23, $this->life(0));
        $this->does($text, [$this->made(1, 'Planeswalker — Jace', '', ['name' => 'Jace, Alone', 'colors' => ['U'], 'loyalty' => '3'])]);
        $this->assertSame(26, $this->life(0));
    }

    public function testOnlyOnYourTurn(): void
    {
        $text = "Tap target creature. If it's your turn, put a stun counter on it.";
        $one = $this->bear(1);
        $this->does($text, [$one]);
        $this->assertSame([true, 1], [$this->game->objects[$one]->tapped, $this->game->objects[$one]->counter('stun')]);
        $two = $this->bear(0);
        $this->answers($text, [$two]);
        $this->settle();
        $this->assertSame([true, 0], [$this->game->objects[$two]->tapped, $this->game->objects[$two]->counter('stun')]);
    }

    public function testAsMuchAsATarget(): void
    {
        $ogre = $this->bear(0, 'Ogre', '', ['power' => '4', 'toughness' => '6']);
        $this->does("You gain life equal to target creature's power.", [$ogre]);
        $this->assertSame(24, $this->life(0));
        $hand = count($this->game->players[0]->hand);
        $this->does('Draw cards equal to the power of target creature you control.', [$ogre]);
        $this->assertCount($hand + 4, $this->game->players[0]->hand);

        $this->bear(1, 'Wall', '', ['power' => '0', 'toughness' => '5']);
        $this->game->cast(0, $this->made(0, 'Sorcery', "Target opponent sacrifices a creature of their choice. You gain life equal to that creature's toughness.", [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
        $this->assertSame(29, $this->life(0));
    }

    public function testAsManyAsWereRemoved(): void
    {
        $bear = $this->bear(0);
        $this->does('Put three +1/+1 counters on target creature.', [$bear]);
        $hand = count($this->game->players[0]->hand);
        $this->does('Remove all +1/+1 counters from target creature you control. Draw that many cards.', [$bear]);
        $this->assertSame([[2, 2], $hand + 3], [$this->size($bear), count($this->game->players[0]->hand)]);
    }

    public function testAnyOfThem(): void
    {
        [$wall, $bear] = [$this->bear(1, 'Wall', '', [], 'Creature — Wall'), $this->bear(1)];
        $other = $this->bear(1, 'Far Wall', '', [], 'Creature — Wall');
        $this->does("Up to three target creatures can't block this turn. Destroy any of them that are Walls.", [$wall, $bear, $this->bear(1)]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$wall, $bear, $other]));
    }

    public function testBlockedCreature(): void
    {
        [$one, $two, $wall] = [$this->bear(0, 'One'), $this->bear(0, 'Two'), $this->bear(1, 'Wall')];
        $this->passUntil(Step::DeclareAttackers);
        foreach ([$one, $two] as $id) {
            $this->game->objects[$id]->sick = false;
        }
        $this->game->declareAttackers(0, [$one, $two]);
        $this->settle();
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$wall => $one]);
        $this->settle();
        $smite = $this->made(0, 'Instant', 'Destroy target blocked creature.', [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $smite, 0, ["o:{$two}"]));
        $this->game->cast(0, $smite, 0, ["o:{$one}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($one));
    }

    public function testASpellThatCantBeCounteredAnyMore(): void
    {
        $shusher = $this->bear(0, 'Shusher', "{0}: Target spell can't be countered.");
        foreach ([[true, 23], [false, 23]] as [$guarded, $life]) {
            $this->game->cast(0, $this->made(0, 'Sorcery', 'You gain 3 life.', [], GameObject::HAND));
            $spell = 's:'.$this->game->stack[0]['id'];
            if ($guarded) {
                $this->game->activate(0, $shusher, 0, [$spell]);
                $this->resolveOne();
                $this->restore();
            }
            $this->game->pass(0);
            $this->game->cast(1, $this->made(1, 'Instant', 'Counter target spell.', [], GameObject::HAND), 0, [$spell]);
            $this->settle();
            $this->assertSame($life, $this->life(0));
        }
    }

    public function testClashThatIsLost(): void
    {
        $text = 'Clash with an opponent. If you win, you gain 2 life. Otherwise, you gain 1 life.';
        $this->made(1, 'Sorcery', '', ['name' => 'Cheap', 'manaCost' => '{1}'], GameObject::LIBRARY);
        $this->made(0, 'Sorcery', '', ['name' => 'Dear', 'manaCost' => '{6}'], GameObject::LIBRARY);
        $this->does($text);
        foreach ([0, 1] as $seat) {
            $this->game->take($seat, []);
        }
        $this->settle();
        $this->assertSame(22, $this->life(0));
        $this->made(1, 'Sorcery', '', ['name' => 'Dearer', 'manaCost' => '{8}'], GameObject::LIBRARY);
        $this->does($text);
        foreach ([0, 1] as $seat) {
            $this->game->take($seat, []);
        }
        $this->settle();
        $this->assertSame(23, $this->life(0));
    }

    public function testTheLegendRule(): void
    {
        $king = fn (string $type) => $this->made(0, "Legendary Creature — {$type}", '', ['name' => "King {$type}", 'power' => '2', 'toughness' => '2']);
        $this->made(0, 'Artifact', 'The "legend rule" doesn\'t apply to Spiders you control.');
        $spiders = [$king('Spider'), $king('Spider')];
        $elves = [$king('Elf'), $king('Elf')];
        $this->does('You gain 1 life.');
        $this->assertSame([2, 1], array_map(fn (array $ids) => count(array_filter($ids, fn (int $id) => $this->zone($id) === GameObject::BATTLEFIELD)), [$spiders, $elves]));
        $gallery = $this->made(1, 'Artifact', 'The "legend rule" doesn\'t apply.');
        $king('Elf');
        $this->does('You gain 1 life.');
        $this->assertCount(2, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->name() === 'King Elf'));
        $this->does('Destroy target artifact.', [$gallery]);
        $this->assertCount(1, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->name() === 'King Elf'));
    }

    public function testCountersThatCantBePut(): void
    {
        $this->bear(0, 'Beetle', "Creatures your opponents control can't have +1/+1 counters put on them.");
        [$theirs, $mine, $kite] = [$this->bear(1), $this->bear(0), $this->bear(0, 'Kite', "CARDNAME can't have counters put on it.")];
        foreach ([$theirs, $mine, $kite] as $id) {
            $this->does('Put a +1/+1 counter on target creature. Put a charge counter on target creature.', [$id, $id]);
        }
        $counters = fn (int $id) => [$this->game->objects[$id]->counter('+1/+1'), $this->game->objects[$id]->counter('charge')];
        $this->assertSame([[0, 1], [1, 1], [0, 0]], [$counters($theirs), $counters($mine), $counters($kite)]);
    }

    public function testWhatCantBeWorn(): void
    {
        $brawler = $this->bear(0, 'Brawler', "CARDNAME can't be equipped.");
        $bear = $this->bear(0);
        $sword = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +2/+0.\nEquip {0}");
        $this->uses($sword, 0, ["o:{$bear}"]);
        $this->assertSame([4, 2], $this->size($bear));
        $this->uses($sword, 0, ["o:{$brawler}"]);
        $this->assertSame([[4, 2], [2, 2]], [$this->size($bear), $this->size($brawler)]);
        // An Aura is no Equipment.
        $this->does("Enchant creature\nEnchanted creature gets +1/+1.", [$brawler], 0, [], 'Enchantment — Aura');
        $this->assertSame([3, 3], $this->size($brawler));

        [$land] = $this->lands(0, 'Plains', 1);
        $first = $this->does("Enchant land\nEnchanted land has indestructible and can't be enchanted by other Auras.", [$land], 0, ['name' => 'Consecration'], 'Enchantment — Aura');
        $second = $this->does("Enchant land\nEnchanted land has hexproof.", [$land], 0, ['name' => 'Other Aura'], 'Enchantment — Aura');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($first), $this->zone($second)]);
    }

    public function testStaysTapped(): void
    {
        $bear = $this->bear(0);
        $this->does("Enchant creature\nEnchanted creature can't become untapped and can't have counters put on it.", [$bear], 0, [], 'Enchantment — Aura');
        $this->does('Tap target creature.', [$bear]);
        $this->does('Untap target creature.', [$bear]);
        $this->assertTrue($this->game->objects[$bear]->tapped);
        $this->passUntil(Step::Upkeep, 3);
        $this->assertTrue($this->game->objects[$bear]->tapped);
    }

    public function testOneCardEachTurn(): void
    {
        $this->bear(0, 'Narset', "Each opponent can't draw more than one card each turn.");
        $hands = fn () => array_map(fn (int $seat) => count($this->game->players[$seat]->hand), [0, 1]);
        [$mine, $theirs] = $hands();
        $this->does('Each player draws two cards.');
        $this->assertSame([$mine + 2, $theirs + 1], $hands());
        // A new turn, and the card of the draw step is the one.
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([$mine + 2, $theirs + 2], $hands());
    }

    public function testNoUpkeep(): void
    {
        $this->bear(1, 'Riser', 'At the beginning of your upkeep, you gain 3 life.');
        $hub = $this->made(0, 'Artifact', 'Players skip their upkeep steps.');
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame(20, $this->life(1));
        $this->restore();
        $this->game->objects[$hub]->zone = GameObject::GRAVEYARD;
        $this->game->battlefield = array_values(array_diff($this->game->battlefield, [$hub]));
        $this->passUntil(Step::PrecombatMain, 4);
        $this->assertSame(23, $this->life(1));
    }

    public function testLivesOnWithoutLife(): void
    {
        $emperor = $this->bear(0, 'Emperor', "You don't lose the game for having 0 or less life.");
        $this->does('Each player loses 19 life.');
        $this->does('You lose 5 life.');
        $this->assertSame([-4, false], [$this->life(0), $this->game->players[0]->lost]);
        $this->does('Destroy target creature.', [$emperor]);
        $this->assertTrue($this->game->players[0]->lost);
    }

    public function testMoreLandsAndHowTheyEnter(): void
    {
        $dale = fn () => $this->made(0, 'Land', 'CARDNAME enters tapped.', ['name' => 'Dale'], GameObject::HAND);
        $first = $dale();
        $this->game->playLand(0, $first);
        $this->assertTrue($this->game->objects[$first]->tapped);
        $more = $dale();
        $this->rejects(fn () => $this->game->playLand(0, $more));
        $this->made(0, 'Artifact', "You may play two additional lands on each of your turns.\nLands you control enter untapped.");
        foreach ([$more, $dale()] as $next) {
            $this->game->playLand(0, $next);
            $this->assertFalse($this->game->objects[$next]->tapped);
        }
        $this->expectException(GameException::class);
        $this->game->playLand(0, $dale());
    }

    public function testWhenSpellsCanBeCast(): void
    {
        $dosan = $this->bear(0, 'Dosan', 'Players can cast spells only during their own turns.');
        $spell = $this->made(1, 'Instant', 'You gain 3 life.', [], GameObject::HAND);
        $this->game->pass(0);
        $this->rejects(fn () => $this->game->cast(1, $spell));
        $this->game->pass(1);
        $this->does('Destroy target creature.', [$dosan], 0, [], 'Instant');
        $this->passUntil(Step::Upkeep, 2);
        $this->bear(0, 'Mage', 'Each opponent can cast spells only any time they could cast a sorcery.');
        $mine = $this->made(0, 'Instant', 'You gain 2 life.', [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(1, $spell));
        $this->game->pass(1);
        $this->game->cast(0, $mine);
        $this->settle();
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->cast(1, $spell);
        $this->settle();
        $this->assertSame([22, 23], [$this->life(0), $this->life(1)]);
    }
}
