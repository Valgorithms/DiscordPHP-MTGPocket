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
use MTGPocket\Tutorial\PracticeBot;

/**
 * Descriptions whose number is counted: `with mana value X or less`,
 * `with power less than or equal to …`, `with lesser mana value`.
 *
 * @covers \MTGPocket\Game\DescribedText
 * @covers \MTGPocket\Game\ObjectText
 * @covers \MTGPocket\Game\Quantities
 * @covers \MTGPocket\Game\Selector
 */
final class CountedDescriptionTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** A 2/2 creature with a mana value. */
    private function worth(int $manaValue, int $seat = 1, string $zone = GameObject::BATTLEFIELD, array $more = []): int
    {
        return $this->made($seat, 'Creature — Bear', '', $more + ['manaCost' => "{{$manaValue}}"], $zone);
    }

    private function spell(string $text, string $cost = '{0}', string $type = 'Instant'): int
    {
        return $this->made(0, $type, $text, ['manaCost' => $cost], GameObject::HAND);
    }

    public function testTheXASpellIsCastWithLimitsItsTargets(): void
    {
        [$one, $three, $nine] = [$this->worth(1), $this->worth(3), $this->worth(9)];
        $spell = $this->spell('Destroy target creature with mana value X.', '{X}');
        $this->assertFalse($this->game->canCast(0, $spell), 'Nothing costs 0.');
        $this->lands(0, 'Swamp', 3);
        $this->assertTrue($this->game->canCast(0, $spell));
        $card = $this->game->objects[$spell]->printed();
        $options = fn (int $x) => $this->game->targetOptions(0, Game::castTargetKinds($card, '', $this->game, $x)[0], null, $spell);
        $this->assertSame([["o:{$one}"], [], ["o:{$three}"]], [$options(1), $options(2), $options(3)]);
        try {
            $this->game->cast(0, $spell, 2, ["o:{$three}"]);
            $this->fail('X is 2.');
        } catch (GameException) {
            $this->assertSame(GameObject::HAND, $this->zone($spell));
        }
        $this->game->cast(0, $spell, 3, ["o:{$three}"]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$one, $three, $nine]));
    }

    public function testAnAbilityGetsTheXItsTargetNeeds(): void
    {
        $this->lands(0, 'Swamp', 5);
        [$two, $five] = [$this->worth(2), $this->worth(5)];
        $source = $this->made(0, 'Artifact', '{X}{1}: Destroy target creature with mana value X. Put X charge counters on CARDNAME.');
        $this->assertSame(["o:{$two}"], $this->game->targetOptions(0, $this->game->abilityKinds(0, $source, 0)[0], null, $source));
        try {
            $this->game->activate(0, $source, 0, ["o:{$five}"]);
            $this->fail('It would cost six.');
        } catch (GameException) {
            $this->assertSame([], $this->game->stack);
        }
        $this->game->activate(0, $source, 0, ["o:{$two}"]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 2, 2], [$this->zone($two), $this->game->objects[$source]->counter('charge'),
            count(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isLand() && ! $o->tapped))]);
        $this->assertFalse($this->game->canActivate(0, $source, 0), 'Nothing that costs 1 or less.');
        // Nothing at all is enough for a token.
        $token = $this->worth(0);
        $this->assertTrue($this->game->canActivate(0, $source, 0));
        $this->game->activate(0, $source, 0, ["o:{$token}"]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 2], [$this->zone($token), $this->game->objects[$source]->counter('charge')]);
    }

    public function testXOrLessTakesThemAll(): void
    {
        $this->lands(0, 'Swamp', 2);
        $all = [$this->worth(0), $this->worth(2, 0), $this->worth(3)];
        $this->game->cast(0, $this->spell('Destroy each creature with mana value X or less.', '{X}', 'Sorcery'), 2);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), $all));
    }

    public function testACountIsTakenAgainAsItResolves(): void
    {
        $mine = $this->worth(1, 0);
        $this->worth(1, 0);
        $target = $this->worth(1);
        $text = 'Exile target creature with power less than or equal to the number of creatures you control.';
        $small = $this->worth(1, 1, more: ['power' => '3']);
        $spell = $this->spell($text);
        $this->assertNotContains("o:{$small}", $this->game->targetOptions(0, Game::castTargetKinds($this->game->objects[$spell]->printed(), '')[0], null, $spell));
        $this->game->cast(0, $spell, 0, ["o:{$target}"]);
        $this->game->cast(0, $this->spell('Destroy target creature.'), 0, ["o:{$mine}"]);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($target), 'One creature is left, and its power is 2.');
        $this->worth(1, 0);
        $this->game->cast(0, $this->spell($text), 0, ["o:{$target}"]);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($target));
    }

    public function testASearchKnowsWhatWasSacrificed(): void
    {
        $two = $this->worth(2, 0);
        $found = array_map(fn (int $n) => $this->worth($n, 0, GameObject::LIBRARY), [2, 3, 4]);
        $pod = $this->made(0, 'Artifact', "{T}, Sacrifice a creature: Search your library for a creature card with mana value equal to 1 plus the sacrificed creature's mana value, put that card onto the battlefield, then shuffle. Activate only as a sorcery.");
        $this->game->activate(0, $pod, 0);
        $this->settle();
        $this->assertSame([$found[1]], $this->game->choiceAwaiting()['eligible']);
        $this->game->take(0, [$found[1]]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::LIBRARY, GameObject::BATTLEFIELD, GameObject::LIBRARY], array_map($this->zone(...), [$two, ...$found]));
    }

    /**
     * @dataProvider lesser
     *
     * @param int[] $graveyard Mana values in Alice's graveyard, also their power.
     * @param int   $expected  The one that can be chosen.
     */
    public function testLesserThanWhatDied(string $text, bool $itself, array $graveyard, int $expected): void
    {
        $source = $this->made(0, 'Creature — Cleric', $text, ['manaCost' => '{2}']);
        $other = $this->worth(3, 0, more: ['power' => '1', 'type' => 'Creature — Cleric']);
        $cards = [];
        foreach ($graveyard as $n) {
            $cards[$n] = $this->worth($n, 0, GameObject::GRAVEYARD, ['power' => (string) $n, 'type' => 'Creature — Cleric']);
        }
        $this->game->cast(0, $this->spell('Put two +1/+1 counters on target creature.'), 0, ["o:{$source}"]);
        $this->settle();
        $this->game->cast(0, $this->spell('Destroy target creature.'), 0, ['o:'.($itself ? $source : $other)]);
        $this->settle();
        $this->assertSame([], $this->game->pendingTriggers, 'Only one could be chosen.');
        $this->assertSame([$expected], array_keys(array_filter($cards, fn (int $id) => $this->zone($id) === GameObject::BATTLEFIELD)));
    }

    public static function lesser(): array
    {
        $orah = 'Whenever CARDNAME or another Cleric you control dies, return target Cleric card with lesser mana value from your graveyard to the battlefield.';

        return [
            'another' => [$orah, false, [2, 3], 2],
            'itself' => [$orah, true, [1, 2], 1],
            'its power as it was, 4' => ["When CARDNAME dies, return another target creature card with mana value less than or equal to CARDNAME's power from your graveyard to the battlefield.", true, [4, 5], 4],
            'equal or lesser power' => ['When CARDNAME dies, return another target creature card with equal or lesser power from your graveyard to the battlefield.', true, [4, 5], 4],
            'the other way around' => ['When CARDNAME dies, return to the battlefield target creature card in your graveyard with lesser mana value.', true, [1, 2], 1],
        ];
    }

    public function testTheXAPermanentWasCastWith(): void
    {
        $this->lands(0, 'Plains', 2);
        [$two, $three] = [$this->worth(2, 0, GameObject::GRAVEYARD), $this->worth(3, 0, GameObject::GRAVEYARD)];
        $this->game->cast(0, $this->spell('When CARDNAME enters, return target creature card with mana value X or less from your graveyard to the battlefield.', '{X}', 'Artifact'), 2);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($two), $this->zone($three)]);
    }

    public function testThePracticeBotPicksAnX(): void
    {
        $this->lands(0, 'Swamp', 4);
        $small = $this->worth(1);
        $big = $this->worth(3);
        $this->spell('Destroy target creature with mana value X.', '{X}', 'Sorcery');
        PracticeBot::act($this->game, 0);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($small), $this->zone($big)], 'The most X that has a target.');
    }

    public function testWhereXIsSaidLater(): void
    {
        $this->game->cast(0, $this->spell('You gain 2 life.'));
        $this->settle();
        [$two, $three] = [$this->worth(2), $this->worth(3)];
        $this->game->cast(0, $this->spell('When CARDNAME enters, destroy target creature with mana value X or less, where X is the amount of life you gained this turn.', type: 'Artifact'));
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($two), $this->zone($three)]);
    }

    public function testCountersOnWhatWasSacrificedForIt(): void
    {
        $bomb = $this->made(0, 'Artifact', '{T}, Sacrifice CARDNAME: Destroy each nonland permanent with mana value equal to the number of charge counters on CARDNAME.');
        $this->game->objects[$bomb]->addCounters('charge', 2);
        $all = [$this->worth(1), $this->worth(2), $this->worth(3), $this->battlefield(1, 'Forest')];
        $this->game->activate(0, $bomb, 0);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), $all));
    }

    public function testATriggerComparesWithItself(): void
    {
        $this->made(0, 'Creature — Frog', "Whenever you cast a noncreature spell with mana value less than CARDNAME's power, you gain 1 life.");
        $this->lands(0, 'Forest', 3);
        foreach ([['{1}', 21], ['{2}', 21]] as [$cost, $life]) {
            $this->game->cast(0, $this->spell('Draw a card.', $cost));
            $this->settle();
            $this->assertSame($life, $this->life(0), $cost);
        }
    }

    public function testAnySpellWithAManaValue(): void
    {
        $this->lands(0, 'Island', 3);
        $draw = $this->spell('You gain 5 life.', '{1}');
        $this->game->cast(0, $draw);
        $counter = $this->spell('Counter target spell with mana value X.', '{X}');
        $kinds = fn (int $x) => $this->game->targetOptions(0, Game::castTargetKinds($this->game->objects[$counter]->printed(), '', $this->game, $x)[0]);
        $this->assertSame([], $kinds(2));
        $this->game->cast(0, $counter, 1, $kinds(1));
        $this->settle();
        $this->assertSame(20, $this->life(0));
    }

    public function testThatDamage(): void
    {
        $attacker = $this->made(0, 'Creature — Rogue', 'Whenever CARDNAME deals combat damage to a player, return target creature card with mana value less than or equal to that damage from your graveyard to the battlefield.', ['keywords' => []]);
        $this->game->objects[$attacker]->sick = false;
        [$two, $three] = [$this->worth(2, 0, GameObject::GRAVEYARD), $this->worth(3, 0, GameObject::GRAVEYARD)];
        while ($this->game->decision(0) !== 'attack') {
            $this->game->pass($this->game->priority);
        }
        $this->game->declareAttackers(0, [$attacker]);
        for ($i = 0; $i < 12 && $this->life(1) === 20; $i++) {
            $this->game->decision(1) === 'block' ? $this->game->declareBlockers(1, []) : $this->game->pass($this->game->priority);
        }
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($two), $this->zone($three)]);
    }

    /** @dataProvider unread */
    public function testWhatItCannotKnowStaysUnread(string $type, string $text, string $cost = '{1}'): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Unknown Count', 'type' => $type, 'text' => $text, 'manaCost' => $cost, 'power' => '1', 'toughness' => '1']))->unsupported);
    }

    public static function unread(): array
    {
        return [
            'no X in its cost' => ['Sorcery', 'Destroy target creature with mana value X.'],
            'lesser than what' => ['Sorcery', 'Destroy target creature with lesser mana value.'],
            'an X that nothing asks for' => ['Artifact', '{X}{1}: Destroy target artifact or creature.'],
            'nothing was sacrificed' => ['Artifact', "{1}: Search your library for a creature card with mana value equal to the sacrificed creature's mana value, reveal it, put it into your hand, then shuffle."],
            'no such event' => ['Creature — Bear', "At the beginning of your upkeep, destroy target creature with power less than that creature's power."],
            'an X not known by then' => ['Creature — Bear', 'Whenever CARDNAME attacks, destroy target creature with mana value X or less.', '{X}'],
            'an amount it does not know' => ['Sorcery', 'Destroy target creature with power less than or equal to the number of stars in the sky.'],
        ];
    }
}
