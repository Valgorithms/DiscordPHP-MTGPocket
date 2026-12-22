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

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Additional costs: those that may be paid, those with any number of objects,
 * and kickers and other costs that ask for something else than mana.
 *
 * @covers \MTGPocket\Game\Costs
 * @covers \MTGPocket\Game\CostText
 */
final class ExtraCostTest extends GameTestCase
{
    private const string MAY = 'As an additional cost to cast this spell, you may ';
    private const string MUST = 'As an additional cost to cast this spell, ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        foreach ([0, 1] as $seat) {
            for ($i = 0; $i < 10; $i++) {
                $this->made($seat, 'Land', '{T}: Add one mana of any color.');
            }
        }
        $this->passUntil(Step::PrecombatMain);
        // Only what a test puts there can be shown, discarded or exiled.
        foreach ([0, 1] as $seat) {
            foreach ($this->game->players[$seat]->hand as $id) {
                $this->game->objects[$id]->zone = GameObject::LIBRARY;
                array_unshift($this->game->players[$seat]->library, $id);
            }
            $this->game->players[$seat]->hand = [];
        }
    }

    private function inHand(string $text = '', string $cost = '{1}', string $type = 'Sorcery', array $more = []): int
    {
        return $this->made(0, $type, $text, $more + ['manaCost' => $cost], GameObject::HAND);
    }

    private function creature(int $seat, string $text = '', int $power = 2, int $toughness = 2, string $type = 'Bear', array $more = []): int
    {
        $id = $this->made($seat, "Creature — {$type}", $text, $more + ['power' => (string) $power, 'toughness' => (string) $toughness]);
        $this->game->objects[$id]->sick = false;

        return $id;
    }

    /** @return string[] The ways a card can be cast now. */
    private function ways(int $id): array
    {
        return array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $id), 'how');
    }

    private function casts(int $id, int $x = 0, array $targets = [], string $how = ''): void
    {
        $this->game->cast(0, $id, $x, $targets, $how);
        $this->resolveOne();
    }

    private function untapped(): int
    {
        return count(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isLand() && ! $o->tapped));
    }

    private function counters(int $id, string $kind = '-1/-1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    public function testACostThatMayBePaid(): void
    {
        $artifact = $this->made(0, 'Artifact');
        $text = self::MAY."sacrifice an artifact.\nThis spell deals 2 damage to any target. If this spell's additional cost was paid, this spell deals 4 damage instead.";
        [$plain, $paid, $none] = [$this->inHand($text), $this->inHand($text), $this->inHand($text)];
        $this->assertSame(['', 'kick'], $this->ways($plain));
        $this->casts($plain, 0, ['p:1']);
        $this->assertSame(18, $this->life(1));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($artifact));
        $this->casts($paid, 0, ['p:1'], 'kick');
        $this->assertSame(14, $this->life(1));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($artifact));
        $this->assertSame([''], $this->ways($none), 'Nothing is left to pay with.');
    }

    public function testACostThatMayBePaidIsNoKicker(): void
    {
        $this->made(0, 'Artifact');
        $this->made(0, 'Enchantment', 'Whenever you cast a kicked spell, you gain 5 life.');
        $this->casts($this->inHand(self::MAY."sacrifice an artifact.\nYou gain 1 life."), how: 'kick');
        $this->assertSame(21, $this->life(0));
    }

    public function testKickersThatAskForMoreThanMana(): void
    {
        $land = $this->made(0, 'Land — Swamp');
        $kicked = $this->inHand("Kicker—{2}, Sacrifice a Swamp.\nYou gain 1 life. If this spell was kicked, you gain 3 life.");
        $this->made(0, 'Enchantment', 'Whenever you cast a kicked spell, you gain 5 life.');
        $before = $this->untapped();
        $this->game->cast(0, $kicked, 0, [], 'kick');
        $this->resolveOne();
        $this->resolveOne();
        $this->assertSame(29, $this->life(0));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($land));
        $this->assertLessThanOrEqual($before - 3, $this->untapped());
    }

    public function testReplicateWithSomethingToDo(): void
    {
        $horrors = [$this->creature(0, type: 'Horror'), $this->creature(0, type: 'Horror')];
        $spell = $this->inHand("Replicate—Tap an untapped Horror you control.\nYou gain 1 life.");
        $this->assertSame(['', 'kick', 'kick2'], $this->ways($spell));
        $this->game->cast(0, $spell, 0, [], 'kick2');
        $this->assertCount(3, $this->game->stack);
        $this->assertTrue($this->game->objects[$horrors[0]]->tapped && $this->game->objects[$horrors[1]]->tapped);
    }

    public function testAnyNumberOfCreaturesIsAnX(): void
    {
        $crowd = [$this->creature(0), $this->creature(0), $this->creature(0)];
        $spell = $this->inHand(self::MUST."tap any number of untapped creatures you control.\nThis spell deals damage to any target equal to three times the number of creatures tapped this way.");
        $this->assertTrue(Game::castLeavesX($this->game->objects[$spell]->printed(), ''));
        $this->assertSame([0, 1, 2, 3], $this->game->castXs(0, $spell));
        $this->casts($spell, 2, ['p:1']);
        $this->assertSame(14, $this->life(1));
        $this->assertCount(2, array_filter($crowd, fn (int $id) => $this->game->objects[$id]->tapped));
    }

    public function testEachOneSacrificedMakesItCheaper(): void
    {
        $spell = $this->inHand(self::MAY.'sacrifice any number of artifacts and/or creatures. This spell costs {2} less to cast for each permanent sacrificed this way.', '{12}{B}', 'Creature — Zombie', ['power' => '7', 'toughness' => '6']);
        $this->creature(0);
        $this->assertSame([], $this->ways($spell), 'One is not enough.');
        $this->made(0, 'Artifact');
        $this->creature(0);
        $this->assertSame([''], $this->ways($spell));
        $this->assertSame([2, 3], $this->game->castXs(0, $spell), 'Two at least, with ten lands.');
        try {
            $this->game->cast(0, $spell, 1);
            $this->fail('Eleven mana.');
        } catch (GameException) {
            $this->assertSame(GameObject::HAND, $this->zone($spell));
        }
        $this->casts($spell, 3);
        $this->assertSame(3, $this->untapped());
        $this->assertSame([$spell], array_values(array_map(fn (GameObject $o) => $o->id, array_filter($this->game->permanents(0), fn (GameObject $o) => ! $o->definition()->isLand()))));
    }

    public function testWhatElseWasSacrificedMakesItCheaperToo(): void
    {
        $this->creature(0);
        $this->creature(0);
        $spell = $this->inHand(self::MAY.'sacrifice any number of artifacts and/or creatures. This spell costs {2} less to cast for each permanent sacrificed this way and {2} less to cast for each other artifact or creature you\'ve sacrificed this turn.', '{6}', 'Creature — Giant', ['power' => '7', 'toughness' => '5']);
        $outlet = $this->made(0, 'Artifact', 'Sacrifice a creature: You gain 1 life.');
        $this->game->activate(0, $outlet, 0);
        $this->resolveOne();
        $this->casts($spell, 1);
        $this->assertSame(8, $this->untapped());
    }

    public function testCardsExiledFromHandBesidesAnX(): void
    {
        $white = [$this->inHand('', '{W}', 'Creature — Cat', ['colors' => ['W']]), $this->inHand('', '{4}{W}', 'Creature — Cat', ['colors' => ['W']])];
        $red = $this->inHand('', '{R}', 'Creature — Cat', ['colors' => ['R']]);
        $big = $this->creature(1, more: ['manaCost' => '{8}']);
        $march = $this->inHand(self::MAY."exile any number of white cards from your hand. This spell costs {2} less to cast for each card exiled this way.\nExile target creature with mana value X or less.", '{X}{W}', 'Instant', ['colors' => ['W']]);
        $this->assertSame(['', 'kick', 'kick2'], $this->ways($march));
        $this->assertSame([8, 9], $this->game->castXs(0, $march));
        $this->assertSame(range(8, 13), $this->game->castXs(0, $march, 'kick2'));
        $this->casts($march, 8, ["o:{$big}"], 'kick');
        $this->assertSame(GameObject::EXILE, $this->zone($big));
        $this->assertSame(3, $this->untapped(), 'Eight and a white, less two.');
        $this->assertSame([GameObject::EXILE, GameObject::HAND, GameObject::HAND], array_map($this->zone(...), [...$white, $red]));
    }

    public function testACopyForEachOneSacrificed(): void
    {
        $this->creature(0);
        $this->creature(0);
        $spell = $this->inHand(self::MAY."sacrifice one or more creatures. When you do, copy this spell for each creature sacrificed this way.\nYou gain 1 life.", type: 'Instant');
        $this->game->cast(0, $spell, 2);
        $this->assertCount(3, $this->game->stack);
        $this->resolveOne();
        $this->resolveOne();
        $this->resolveOne();
        $this->assertSame(23, $this->life(0));
    }

    public function testAllOfThemAndTheirPower(): void
    {
        $this->creature(0, power: 3);
        $this->creature(0, power: 4);
        $theirs = $this->creature(1, power: 5);
        $this->casts($this->inHand(self::MUST."sacrifice all creatures you control.\nThis spell deals damage to any target equal to the total power of the sacrificed creatures."), 0, ['p:1']);
        $this->assertSame(13, $this->life(1));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($theirs));
    }

    public function testATokenAsBigAsAllOfThem(): void
    {
        $this->creature(0, power: 3);
        $this->creature(0, power: 1);
        $this->casts($this->inHand(self::MUST."sacrifice any number of creatures.\nCreate an X/X black Zombie creature token with menace, where X is the total power of the sacrificed creatures."), 2);
        $tokens = array_values(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isToken()));
        $this->assertCount(1, $tokens);
        $this->assertSame([4, 4], [$this->game->power($tokens[0]), $this->game->toughness($tokens[0])]);
    }

    public function testMoreForEachSpirit(): void
    {
        [$mine] = [$this->creature(0), $this->creature(0, type: 'Spirit'), $this->creature(0, type: 'Spirit')];
        $this->casts($this->inHand(self::MAY."sacrifice any number of Spirits.\nTarget creature gets +3/+0 until end of turn. For each Spirit sacrificed this way, that creature gets an additional +3/+0 until end of turn."), 2, ["o:{$mine}"]);
        $this->assertSame(11, $this->game->power($this->game->objects[$mine]));
        $this->casts($this->inHand(self::MAY."sacrifice any number of Spirits.\nTarget player loses 2 life plus 2 life for each Spirit sacrificed this way."), 0, ['p:1']);
        $this->assertSame(18, $this->life(1));
    }

    public function testBlight(): void
    {
        [$small, $big] = [$this->creature(0, toughness: 1), $this->creature(0, toughness: 4)];
        $this->casts($this->inHand(self::MAY."blight 2.\nYou gain 1 life. If this spell's additional cost was paid, you gain 2 life."), how: 'kick');
        $this->assertSame(23, $this->life(0));
        $this->assertSame([0, 2], [$this->counters($small), $this->counters($big)], 'Both on one creature that survives it.');
    }

    public function testBlightXIsNoMoreThanTheGreatestToughness(): void
    {
        $spell = $this->inHand(self::MUST."blight X. X can't be greater than the greatest toughness among creatures you control.\nThis spell deals X damage to each opponent and each creature they control.");
        $this->assertSame([0], $this->game->castXs(0, $spell));
        $mine = $this->creature(0, toughness: 3);
        $theirs = $this->creature(1, toughness: 3);
        $this->assertSame([0, 1, 2, 3], $this->game->castXs(0, $spell));
        $this->casts($spell, 3);
        $this->assertSame(17, $this->life(1));
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($mine), $this->zone($theirs)]);
    }

    public function testAnotherPlayerBlights(): void
    {
        $theirs = [$this->creature(1, toughness: 3), $this->creature(1, toughness: 3)];
        $mine = $this->creature(0, toughness: 3);
        $this->game->cast(0, $this->inHand('Each opponent blights 2.'));
        $this->resolveOne();
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(1, $choice['seat'], 'They choose which one.');
        $this->restore();
        $this->game->chooseSacrifice(1, $choice['id'], [$theirs[1]]);
        $this->assertSame([0, 2, 0], array_map($this->counters(...), [...$theirs, $mine]));
    }

    public function testBeholdAndExile(): void
    {
        $text = "As an additional cost to cast this spell, behold an Elf and exile it.\nWhen this creature leaves the battlefield, return the exiled card to its owner's hand.";
        $champion = $this->inHand($text, type: 'Creature — Elf', more: ['power' => '3', 'toughness' => '3']);
        $this->assertSame([], $this->ways($champion), 'It cannot be beheld itself.');
        $elf = $this->creature(0, type: 'Elf');
        $this->casts($champion);
        $this->assertSame(GameObject::EXILE, $this->zone($elf));
        $this->restore();
        $this->casts($this->inHand('Destroy target creature.'), 0, ["o:{$champion}"]);
        $this->resolveOne();
        $this->assertSame(GameObject::HAND, $this->zone($elf));
    }

    public function testThePowerOfWhatWasShown(): void
    {
        $card = $this->inHand('', '{5}', 'Creature — Dragon', ['power' => '5', 'toughness' => '5']);
        $victim = $this->creature(1, toughness: 9);
        $this->casts($this->inHand(self::MUST."choose a creature you control or reveal a creature card from your hand.\nThis spell deals damage equal to the power of the creature you chose or the card you revealed to target creature."), 0, ["o:{$victim}"]);
        $this->assertSame(5, $this->game->objects[$victim]->damage);
        $this->assertSame(GameObject::HAND, $this->zone($card));
        $fire = self::MAY."reveal a Dragon card from your hand or choose a Dragon you control.\nThis spell deals 3 damage to target creature. If you revealed a Dragon card or chose a Dragon as you cast this spell, this spell deals damage equal to the power of that card or creature instead.";
        $other = $this->creature(1, toughness: 9);
        $this->casts($this->inHand($fire), 0, ["o:{$other}"]);
        $this->assertSame(5, $this->game->objects[$other]->damage);
        $this->restore();
    }

    public function testForage(): void
    {
        $spell = $this->inHand(self::MUST."forage or pay {3}.\nYou gain 1 life.");
        $this->made(0, 'Enchantment', 'Whenever you forage, you gain 5 life.');
        $food = $this->made(0, 'Artifact — Food');
        $this->game->cast(0, $spell);
        $this->resolveOne();
        $this->resolveOne();
        $this->assertSame(26, $this->life(0));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($food));
        $before = $this->untapped();
        $again = $this->inHand(self::MUST."forage or pay {3}.\nYou gain 1 life.");
        $this->game->players[0]->graveyard = [];
        $this->casts($again);
        $this->assertSame($before - 4, $this->untapped(), 'With nothing to forage it costs {3} more.');
    }

    public function testCollectingEvidence(): void
    {
        $this->made(0, 'Creature — Golem', '', ['manaCost' => '{6}', 'power' => '6', 'toughness' => '6'], GameObject::GRAVEYARD);
        $this->made(0, 'Enchantment', 'Whenever you collect evidence, you gain 5 life.');
        $spell = $this->inHand(self::MAY."collect evidence 6. This spell costs {2} less to cast if evidence was collected.\nYou gain 1 life.", '{3}');
        $this->game->cast(0, $spell, 0, [], 'evidence');
        $this->assertSame(9, $this->untapped());
        $this->resolveOne();
        $this->resolveOne();
        $this->assertSame(26, $this->life(0));
    }

    public function testEvidenceForItsOwnSake(): void
    {
        $golem = $this->made(0, 'Creature — Golem', '', ['manaCost' => '{6}', 'power' => '6', 'toughness' => '6'], GameObject::GRAVEYARD);
        $this->made(0, 'Enchantment', 'Whenever you collect evidence, you gain 5 life.');
        $this->casts($this->inHand('When this creature enters, you may collect evidence 4.', type: 'Creature — Elf', more: ['power' => '1', 'toughness' => '1']));
        $this->resolveOne();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->resolveOne();
        $this->assertSame(25, $this->life(0));
        $this->assertSame(GameObject::EXILE, $this->zone($golem));
    }

    public function testWaterbending(): void
    {
        foreach (array_slice(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isLand()), 0, 8) as $land) {
            $land->tapped = true;
        }
        $spell = $this->inHand(self::MUST."waterbend {5}.\nYou gain 1 life.", '{1}');
        $helpers = [$this->creature(0), $this->creature(0), $this->made(0, 'Artifact')];
        $this->assertSame([], $this->ways($spell), 'Two lands and three helpers are five of six.');
        $helpers[] = $this->creature(0, power: 9);
        $this->assertSame([''], $this->ways($spell));
        $this->casts($spell);
        $this->assertSame(21, $this->life(0));
        $this->assertSame(0, $this->untapped());
        $this->assertSame([], array_filter($helpers, fn (int $id) => ! $this->game->objects[$id]->tapped));
    }

    public function testHelpersPayOnlyForWaterbending(): void
    {
        foreach (array_slice(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isLand()), 0, 9) as $land) {
            $land->tapped = true;
        }
        $this->creature(0);
        $this->creature(0);
        $this->creature(0);
        $this->assertSame([], $this->ways($this->inHand(self::MAY."waterbend {1}.\nYou gain 1 life.", '{2}')));
        $spell = $this->inHand(self::MAY."waterbend {2}.\nYou gain 1 life. If this spell's additional cost was paid, you gain 2 life.", '{1}');
        $this->assertSame(['', 'kick'], $this->ways($spell));
        $this->casts($spell, how: 'kick');
        $this->assertSame(23, $this->life(0));
    }

    public function testWaterbendX(): void
    {
        $theirs = [$this->creature(1), $this->creature(1), $this->creature(1)];
        $helpers = [$this->creature(0), $this->creature(0)];
        $spell = $this->inHand(self::MUST."waterbend {X}.\nTap up to X target creatures.", '{1}');
        $this->assertSame(11, max($this->game->castXs(0, $spell)));
        $this->casts($spell, 3, array_map(fn (int $id) => "o:{$id}", $theirs));
        $this->assertSame([], array_filter($theirs, fn (int $id) => ! $this->game->objects[$id]->tapped));
        $this->assertSame(6, $this->untapped(), 'Lands first.');
        $this->assertFalse($this->game->objects[$helpers[0]]->tapped);
    }

    public function testOneOfThreeWaysToPay(): void
    {
        $spell = $this->inHand(self::MUST."sacrifice a creature, discard a card, or pay 4 life.\nYou gain 1 life.");
        $creature = $this->creature(0);
        $this->casts($spell);
        $this->assertSame([21, GameObject::GRAVEYARD], [$this->life(0), $this->zone($creature)]);
        $this->casts($this->inHand(self::MUST."sacrifice a creature, discard a card, or pay 4 life.\nYou gain 1 life."));
        $this->assertSame(18, $this->life(0));
    }

    public function testOneModeOrBoth(): void
    {
        [$mine, $theirs] = [$this->creature(0, toughness: 4), $this->creature(1)];
        $spell = $this->inHand(self::MAY."blight 1.\nChoose one. If this spell's additional cost was paid, choose both instead.\n• Destroy target creature.\n• You gain 3 life.");
        $this->assertSame(['m0', 'm1', 'm0+1,entwine'], $this->ways($spell));
        $this->casts($spell, 0, ["o:{$theirs}"], 'm0+1,entwine');
        $this->assertSame([23, GameObject::GRAVEYARD, 1], [$this->life(0), $this->zone($theirs), $this->counters($mine)]);
    }

    public function testLifeForColoredMana(): void
    {
        $this->made(0, 'Creature — Horror', 'For each {B} in a cost, you may pay 2 life rather than pay that mana.', ['power' => '2', 'toughness' => '2']);
        $this->casts($this->inHand('You gain 1 life.', '{8}{B}{B}{B}{B}'));
        $this->assertSame(17, $this->life(0), 'Ten lands, and two black mana paid with life.');
    }

    public function testLifeForOneManaOfSomeSpells(): void
    {
        $this->made(0, 'Creature — Horror', "As an additional cost to cast green permanent spells, you may pay 2 life. Those spells cost {G} less to cast if you paid life this way. This effect reduces only the amount of green mana you pay.", ['power' => '2', 'toughness' => '2']);
        $green = fn (string $cost, string $type) => $this->inHand($type === 'Sorcery' ? 'You gain 1 life.' : '', $cost, $type, ['colors' => ['G'], 'power' => '1', 'toughness' => '1']);
        $this->assertSame([], $this->ways($green('{10}{G}', 'Sorcery')), 'No permanent spell.');
        $this->assertSame([], $this->ways($green('{9}{G}{G}{G}', 'Creature — Elf')), 'Only one of them.');
        $this->casts($green('{9}{G}{G}', 'Creature — Elf'));
        $this->assertSame(18, $this->life(0));
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadYet(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Left Over', 'type' => 'Sorcery', 'manaCost' => '{1}', 'text' => $text]))->unsupported);
    }

    public static function unread(): array
    {
        return [
            [self::MUST.'collect evidence X, where X is the total mana value of the permanents this spell targets.'],
            [self::MAY.'pay {1}{G} any number of times.'],
            [self::MUST.'choose a creature type.'],
            [self::MUST.'choose a creature you control or a warped creature card you own in exile.'],
            // A number that was not chosen.
            [self::MAY.'sacrifice a creature. This spell costs {2} less to cast for each creature sacrificed this way.'],
        ];
    }
}
