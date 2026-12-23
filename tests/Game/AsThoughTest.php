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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What is done as though something were otherwise, bonuses worked out for each
 * creature on its own, and abilities that name the card giving them.
 *
 * @covers \MTGPocket\Game\StandingText
 * @covers \MTGPocket\Game\Standing
 * @covers \MTGPocket\Game\AmountText
 * @covers \MTGPocket\Game\BecomeText
 * @covers \MTGPocket\Game\QuotedText
 * @covers \MTGPocket\Game\WordingText
 */
final class AsThoughTest extends CopyTestCase
{
    private function size(int $id): string
    {
        $object = $this->game->objects[$id];

        return $this->game->power($object).'/'.$this->game->toughness($object);
    }

    /** A spell with these words can't be aimed at that. */
    private function cannot(string $text, array $targets): void
    {
        $spell = $this->bear(0, 'Refused', $text, ['manaCost' => '{0}'], 'Sorcery', GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, array_map(fn (int $id) => "o:{$id}", $targets)));
    }

    public function testCreaturesActAtOnce(): void
    {
        $tapper = $this->bear(0, 'Tapper', '{T}: You gain 1 life.');
        $theirs = $this->bear(1, 'Their Tapper', '{T}: You gain 1 life.');
        $this->game->objects[$tapper]->sick = $this->game->objects[$theirs]->sick = true;
        $this->rejects(fn () => $this->game->activate(0, $tapper, 0));
        $elixir = $this->made(0, 'Artifact', 'You may activate abilities of creatures you control as though those creatures had haste.');
        $life = $this->life(0);
        $this->restore();
        $this->game->activate(0, $tapper, 0);
        $this->settle();
        $this->assertSame($life + 1, $this->life(0));
        // It gives no haste, and is about its controller's creatures only.
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$tapper], 'haste'));
        $this->game->objects[$elixir]->controller = 1;
        $this->game->objects[$tapper]->tapped = false;
        $this->rejects(fn () => $this->game->activate(0, $tapper, 0));
    }

    public function testPastHexproofForOnePlayer(): void
    {
        $safe = $this->bear(1, 'Safe', 'Hexproof');
        $mine = $this->bear(0, 'Mine', 'Hexproof');
        $this->cannot('Destroy target creature.', [$safe]);
        $this->made(0, 'Enchantment', 'Your opponents and permanents your opponents control with hexproof can be the targets of spells and abilities you control as though they didn\'t have hexproof.');
        $bolt = $this->bear(1, 'Bolt', 'Destroy target creature.', ['manaCost' => '{0}'], 'Instant', GameObject::HAND);
        $this->does('Destroy target creature.', [$safe]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($safe));
        $this->game->pass(0);
        $this->rejects(fn () => $this->game->cast(1, $bolt, 0, ["o:{$mine}"]));
    }

    public function testPastHexproofForTheTurn(): void
    {
        $safe = $this->bear(1, 'Safe', 'Hexproof');
        $tower = $this->made(0, 'Land', '{1}, {T}: Until end of turn, your opponents and creatures your opponents control with hexproof can be the targets of spells and abilities you control as though they didn\'t have hexproof.');
        $this->lands(0, 'Forest', 1);
        $this->game->activate(0, $tower, 0);
        $this->settle();
        $this->does('Tap target creature.', [$safe]);
        $this->assertTrue($this->game->objects[$safe]->tapped);
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->cannot('Tap target creature.', [$safe]);
    }

    public function testWardSleeps(): void
    {
        [$warded, $other] = [$this->bear(1, 'Warded', 'Ward {2}'), $this->bear(1, 'Other', 'Ward {2}')];
        $this->cannot('Destroy target creature.', [$warded]);
        $this->made(0, 'Enchantment', 'Creatures your opponents control can be the targets of spells and abilities as though they didn\'t have hexproof. Ward abilities of those creatures don\'t trigger.');
        $this->does('Destroy target creature.', [$warded]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($warded), $this->zone($other)]);
    }

    public function testAllDamageWithers(): void
    {
        $big = $this->bear(1, 'Big', '', ['power' => '5', 'toughness' => '5']);
        $this->made(0, 'Enchantment', 'All damage is dealt as though its source had wither.');
        $life = $this->life(1);
        $this->does('CARDNAME deals 2 damage to target creature.', [$big]);
        $this->assertSame(['3/3', 2, 0], [$this->size($big), $this->game->objects[$big]->counters['-1/-1'] ?? 0, $this->game->objects[$big]->damage]);
        $this->does('CARDNAME deals 2 damage to each opponent.');
        $this->assertSame([$life - 2, 0], [$this->life(1), $this->game->players[1]->poison], 'Players just lose life.');
    }

    public function testDamageInfectsAPlayerWithNoLifeLeft(): void
    {
        $this->made(1, 'Enchantment', "You don't lose the game for having 0 or less life.\nAs long as you have 0 or less life, all damage is dealt to you as though its source had infect.");
        $this->game->players[1]->life = 1;
        $this->does('CARDNAME deals 3 damage to each opponent.');
        $this->assertSame([-2, 0, false], [$this->life(1), $this->game->players[1]->poison, $this->game->players[1]->lost]);
        $this->does('CARDNAME deals 3 damage to each opponent.');
        $this->assertSame([-2, 3], [$this->life(1), $this->game->players[1]->poison]);
        $mine = $this->life(0);
        $this->does('CARDNAME deals 3 damage to you.');
        $this->assertSame([$mine - 3, 0], [$this->life(0), $this->game->players[0]->poison]);
    }

    public function testBlocksAsThough(): void
    {
        $tired = $this->bear(1, 'Tired');
        $hunter = $this->bear(1, 'Hunter', 'This creature can block Dragons as though it had reach.');
        $drake = $this->bear(0, 'Drake', 'Flying', [], 'Creature — Drake');
        $dragon = $this->bear(0, 'Wyrm', 'Flying', [], 'Creature — Dragon');
        $walker = $this->bear(0, 'Walker', 'Forestwalk');
        $this->lands(1, 'Forest', 1);
        $this->game->objects[$tired]->tapped = true;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$drake, $dragon, $walker]);
        $this->passUntil(Step::DeclareBlockers);
        $this->rejects(fn () => $this->game->declareBlockers(1, [$hunter => $drake]));
        $this->rejects(fn () => $this->game->declareBlockers(1, [$tired => $walker]));
        $this->made(1, 'Enchantment', "Tapped creatures you control can block as though they were untapped.");
        $this->rejects(fn () => $this->game->declareBlockers(1, [$tired => $walker]));
        $this->made(1, 'Enchantment', "Creatures you control can block creatures with landwalk abilities as though they didn't have those abilities.");
        $this->game->declareBlockers(1, [$hunter => $dragon, $tired => $walker]);
        $this->assertCount(2, $this->game->blockers);
    }

    public function testOneCannotHaveTwoLegends(): void
    {
        [$one, $two] = [$this->bear(1, 'Twin'), $this->bear(1, 'Twin')];
        $clutches = "Enchant permanent\nYou control enchanted permanent.\nEnchanted permanent is legendary.";
        $aura = fn (string $name) => $this->bear(0, $name, $clutches, ['manaCost' => '{0}'], 'Enchantment — Aura', GameObject::HAND);
        $this->game->cast(0, $aura('First Clutch'), 0, ["o:{$one}"]);
        $this->settle();
        $this->assertSame(0, $this->game->objects[$one]->controller);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($one), $this->zone($two)]);
        $this->game->cast(0, $aura('Second Clutch'), 0, ["o:{$two}"]);
        $this->settle();
        $this->assertEqualsCanonicalizing([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($one), $this->zone($two)], 'The legend rule keeps one.');
    }

    public function testTheTokenBringsBackWhoMadeIt(): void
    {
        $angel = $this->bear(0, 'Pact Angel', 'When this creature dies, create a 1/1 white and black Cleric creature token. It has "{1}, {T}, Sacrifice this token: Return a card named Pact Angel from your graveyard to the battlefield."');
        $this->does('Destroy target creature.', [$angel]);
        $this->bear(0, 'Someone Else', '', [], 'Creature — Bear', GameObject::GRAVEYARD);
        $this->lands(0, 'Swamp', 1);
        $token = array_values($this->tokens(0))[0];
        $token->sick = false;
        $this->restore();
        $this->game->activate(0, $token->id, 0);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($angel));
        $this->assertCount(0, $this->tokens(0));
    }

    public function testEachCreatureCountsForItself(): void
    {
        $warrior = $this->bear(0, 'A', '', [], 'Creature — Goblin Warrior');
        $second = $this->bear(1, 'B', '', [], 'Creature — Goblin Warrior');
        $shaman = $this->bear(0, 'C', '', [], 'Creature — Goblin Shaman');
        $elf = $this->bear(0, 'D', '', [], 'Creature — Elf');
        $coat = $this->made(0, 'Artifact', 'Each creature gets +1/+1 for each other creature on the battlefield that shares at least one creature type with it.');
        $this->assertSame(['4/4', '4/4', '4/4', '2/2'], array_map(fn (int $id) => $this->size($id), [$warrior, $second, $shaman, $elf]));
        $this->does('Destroy target artifact.', [$coat]);
        $this->assertSame('2/2', $this->size($warrior));
        $this->made(0, 'Enchantment', 'Each non-Human creature you control gets +1/+1 for each of its creature types, to a maximum of 2.');
        $human = $this->bear(0, 'E', '', [], 'Creature — Human Warrior');
        $many = $this->bear(0, 'F', '', [], 'Creature — Elf Goblin Warrior');
        $this->assertSame(['4/4', '2/2', '3/3', '2/2', '4/4'], array_map(fn (int $id) => $this->size($id), [$warrior, $second, $elf, $human, $many]));
    }

    public function testTheSameName(): void
    {
        $this->made(0, 'Artifact', 'Each nontoken creature you control gets +1/+1 for each other creature you control with the same name as that creature.');
        [$one, $two, $other] = [$this->bear(0, 'Twin'), $this->bear(0, 'Twin'), $this->bear(0, 'Lone')];
        $this->bear(1, 'Twin');
        $this->assertSame(['3/3', '3/3', '2/2'], [$this->size($one), $this->size($two), $this->size($other)]);
    }

    public function testEachTimeItAttacked(): void
    {
        $this->made(0, 'Enchantment', 'Each creature you control gets +1/+0 for each time it has attacked this turn.');
        [$one, $home] = [$this->bear(0), $this->bear(0, 'Home')];
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$one]);
        $this->assertSame(['3/2', '2/2'], [$this->size($one), $this->size($home)]);
        $turn = $this->game->turn;
        $this->passUntil(Step::PrecombatMain, $turn + 1);
        $this->assertSame('2/2', $this->size($one));
    }

    public function testOnceForGood(): void
    {
        $leader = $this->bear(0, 'Leader', 'Survival — At the beginning of your second main phase, if this creature is tapped, put a flying counter on it. This ability triggers only once.');
        $this->passUntil(Step::PostcombatMain);
        $this->settle();
        $this->assertSame([], $this->game->objects[$leader]->counters);
        foreach ([1, 1] as $counters) {
            $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
            $this->game->objects[$leader]->tapped = true;
            $this->restore();
            $this->passUntil(Step::PostcombatMain);
            $this->settle();
            $this->assertSame($counters, $this->game->objects[$leader]->counters['flying'] ?? 0);
        }
    }

    public function testBreathOnThree(): void
    {
        [$a, $b, $c] = [$this->bear(1, 'A', '', ['power' => '5']), $this->bear(1, 'B', '', ['power' => '5']), $this->bear(1, 'C', '', ['power' => '5'])];
        $this->does('Until your next turn, target creature an opponent controls gets -3/-0, up to one other target creature gets -2/-0, and up to one other target creature gets -1/-0.', [$a, $b, $c]);
        $this->assertSame(['2/2', '3/2', '4/2'], [$this->size($a), $this->size($b), $this->size($c)]);
        $turn = $this->game->turn;
        $this->passUntil(Step::PrecombatMain, $turn + 1);
        $this->assertSame('2/2', $this->size($a));
        $this->passUntil(Step::PrecombatMain, $turn + 2);
        $this->assertSame('5/2', $this->size($a));
    }

    public function testTwoBlinkTogether(): void
    {
        [$mine, $rock, $theirs] = [$this->bear(0), $this->made(0, 'Artifact'), $this->bear(1)];
        $this->game->objects[$mine]->addCounters('+1/+1', 1);
        $flicker = 'Exile two target artifacts, creatures, and/or lands you control, then return those cards to the battlefield under your control.';
        $this->cannot($flicker, [$mine, $theirs]);
        $this->does($flicker, [$mine, $rock]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, []], [$this->zone($mine), $this->zone($rock), $this->game->objects[$mine]->counters]);
    }
}
