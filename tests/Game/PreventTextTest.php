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

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What prevents damage, what follows from that, and damage that can't be prevented.
 *
 * @covers \MTGPocket\Game\PreventText
 * @covers \MTGPocket\Game\Prevention
 */
final class PreventTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Has a player cast a spell that costs nothing, and lets it resolve. */
    private function does(int $seat, string $text, array $targets = [], array $more = [], string $type = 'Instant'): int
    {
        $spell = $this->made($seat, $type, $text, $more + ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $spell, 0, $targets);
        $this->settle();

        return $spell;
    }

    /** Has a player's red spell deal damage to a target. */
    private function burn(int $seat, int $amount, string $target, array $more = []): void
    {
        $this->does($seat, "CARDNAME deals {$amount} damage to any target.", [$target], $more + ['colors' => ['R']]);
    }

    /** Attacks with creatures of the active player, blocked as given, through combat damage. */
    private function fight(array $attackers, array $blocks = []): void
    {
        foreach ($attackers as $id) {
            $this->game->objects[$id]->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $attackers);
        $this->settle();
        $this->passUntil(Step::DeclareBlockers);
        if ($blocks !== []) {
            $this->game->declareBlockers(1, $blocks);
        }
        $this->restore();
        $this->passUntil(Step::EndCombat);
    }

    private function hurt(int $id): int
    {
        return $this->game->objects[$id]->damage;
    }

    /** @dataProvider protectors */
    public function testWhatAPermanentPrevents(string $text, int $you, int $it, int $other, int $combat = 2): void
    {
        $guard = $this->made(0, 'Creature — Wall', $text, ['toughness' => '9']);
        $friend = $this->made(0, 'Creature — Bear', '', ['toughness' => '9']);
        $this->burn(1, 3, 'p:0');
        $this->burn(1, 3, "o:{$guard}");
        $this->burn(1, 3, "o:{$friend}");
        $this->assertSame([20 - $you, $it, $other], [$this->life(0), $this->hurt($guard), $this->hurt($friend)]);
        $before = $this->hurt($guard);
        $this->fight([$guard], [$blocker = $this->made(1, 'Creature — Ox', '', ['toughness' => '9']) => $guard]);
        $this->assertSame([$combat, 2], [$this->hurt($guard) - $before, $this->hurt($blocker)]);
    }

    public static function protectors(): array
    {
        return [
            'to itself' => ['Prevent all damage that would be dealt to CARDNAME.', 3, 0, 3, 0],
            'combat only' => ['Prevent all combat damage that would be dealt to CARDNAME.', 3, 3, 3, 0],
            'not combat' => ['Prevent all noncombat damage that would be dealt to creatures you control.', 3, 0, 0],
            'to others' => ['Prevent all noncombat damage that would be dealt to other creatures you control.', 3, 3, 0],
            'to you and them' => ['Prevent all noncombat damage that would be dealt to you and other permanents you control.', 0, 3, 0],
            'some of it' => ['If a source an opponent controls would deal damage to you, prevent 1 of that damage.', 2, 3, 3],
            'all but some' => ['If a source would deal damage to another Bear you control, prevent all but 1 of that damage.', 3, 3, 1],
            'counted' => ['If a source would deal damage to you, prevent X of that damage, where X is the number of creatures you control.', 1, 3, 3],
            'by creatures' => ['Prevent all damage that would be dealt to CARDNAME by creatures.', 3, 3, 3, 0],
            'by what blocks it' => ['Prevent all combat damage that would be dealt to CARDNAME by creatures blocking it.', 3, 3, 3, 0],
            'by spells' => ['If a spell would deal damage to a permanent or player, prevent 1 damage that spell would deal to that permanent or player.', 2, 2, 2],
            'in your turn' => ['During your turn, prevent all damage that would be dealt to you.', 0, 3, 3],
            'not in your turn' => ["As long as it's not your turn, prevent all damage that would be dealt to you.", 3, 3, 3],
            'by artifacts' => ['If an artifact would deal damage to you, prevent 1 of that damage.', 3, 3, 3],
        ];
    }

    public function testDamageItWouldDeal(): void
    {
        $bank = $this->made(0, 'Creature — Wall', 'Prevent all combat damage that would be dealt to and dealt by CARDNAME.');
        $calm = $this->made(0, 'Creature — Ox', 'Prevent all damage that CARDNAME would deal to red creatures.');
        $red = $this->made(1, 'Creature — Goblin', '', ['colors' => ['R'], 'toughness' => '5']);
        $green = $this->made(1, 'Creature — Goblin', '', ['colors' => ['G'], 'toughness' => '5']);
        $this->fight([$bank, $calm], [$green => $bank, $red => $calm]);
        $this->assertSame([0, 0, 0, GameObject::GRAVEYARD], [$this->hurt($bank), $this->hurt($green), $this->hurt($red), $this->zone($calm)]);
    }

    public function testAnAuraKeepsItsCreatureFromDealingDamage(): void
    {
        $ox = $this->made(0, 'Creature — Ox');
        $free = $this->made(0, 'Creature — Ox');
        $aura = $this->made(1, 'Enchantment — Aura', "Enchant creature\nPrevent all damage that would be dealt by enchanted creature.");
        $this->game->objects[$aura]->attachedTo = $ox;
        $this->fight([$ox, $free]);
        $this->assertSame(18, $this->life(1));
    }

    public function testCountersAreRemovedOnceForDamageDealtAtOnce(): void
    {
        $phantom = $this->made(0, 'Creature — Spirit', 'If damage would be dealt to CARDNAME, prevent that damage. Remove a +1/+1 counter from CARDNAME.', ['power' => '0', 'toughness' => '0']);
        $this->game->objects[$phantom]->counters['+1/+1'] = 3;
        [$one, $two] = [$this->made(1, 'Creature — Ox'), $this->made(1, 'Creature — Ox')];
        $this->fight([$phantom], [$one => $phantom, $two => $phantom]);
        $this->assertSame([2, 0], [$this->game->objects[$phantom]->counter('+1/+1'), $this->hurt($phantom)]);
    }

    public function testAsManyCountersAsDamageWhileItHasOne(): void
    {
        $champion = $this->made(0, 'Creature — Spirit', 'If damage would be dealt to CARDNAME while it has a +1/+1 counter on it, prevent that damage and remove that many +1/+1 counters from CARDNAME.', ['toughness' => '5']);
        $this->game->objects[$champion]->counters['+1/+1'] = 2;
        $this->burn(1, 3, "o:{$champion}");
        $this->assertSame([0, 0], [$this->game->objects[$champion]->counter('+1/+1'), $this->hurt($champion)]);
        $this->burn(1, 3, "o:{$champion}");
        $this->assertSame(3, $this->hurt($champion));
    }

    public function testCountersOnWhatWasProtected(): void
    {
        $vigor = $this->made(0, 'Creature — Elemental', 'If damage would be dealt to another creature you control, prevent that damage. Put a +1/+1 counter on that creature for each 1 damage prevented this way.');
        [$bear, $theirs] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear', '', ['toughness' => '9'])];
        $this->burn(1, 3, "o:{$bear}");
        $this->burn(0, 3, "o:{$theirs}");
        $this->burn(1, 3, "o:{$vigor}");
        $this->assertSame([3, 0, 3, GameObject::GRAVEYARD], [$this->game->objects[$bear]->counter('+1/+1'), $this->hurt($bear), $this->hurt($theirs), $this->zone($vigor)]);
    }

    /** @dataProvider follows */
    public function testWhatFollowsForItsController(string $text, array $change): void
    {
        $this->made(0, 'Creature — Angel', $text, ['toughness' => '9']);
        $before = [$this->life(0), count($this->game->players[0]->library), count($this->game->players[1]->hand)];
        $this->burn(1, 3, 'p:0');
        $after = [$this->life(0), count($this->game->players[0]->library), count($this->game->players[1]->hand)];
        $this->assertSame($change, array_map(fn (int $a, int $b) => $a - $b, $after, $before));
    }

    public static function follows(): array
    {
        return [
            'life' => ['If noncombat damage would be dealt to you, prevent that damage. You gain life equal to the damage prevented this way.', [3, 0, 0]],
            'twice as many' => ['If damage would be dealt to you, prevent that damage and mill twice that many cards.', [0, -6, 0]],
            'the source\'s controller' => ["If a source would deal damage to you, prevent that damage. The source's controller draws cards equal to the damage prevented this way.", [0, 0, 3]],
        ];
    }

    public function testTokensForDamagePrevented(): void
    {
        $this->made(0, 'Creature — Elemental', 'If a spell you control would deal damage to an opponent, prevent that damage. Create a 3/1 red Elemental Shaman creature token with haste for each 1 damage prevented this way.');
        $before = count($this->game->battlefield);
        $this->burn(0, 2, 'p:1');
        $this->assertSame([20, $before + 2], [$this->life(1), count($this->game->battlefield)]);
        $this->burn(1, 2, 'p:0');
        $this->assertSame([18, $before + 2], [$this->life(0), count($this->game->battlefield)]);
    }

    /** @dataProvider spells */
    public function testWhatASpellPreventsThisTurn(string $text, int $you, int $yours, int $theirs): void
    {
        [$mine, $other] = [$this->made(0, 'Creature — Bear', '', ['toughness' => '9']), $this->made(1, 'Creature — Bear', '', ['toughness' => '9'])];
        $this->does(0, $text, str_contains($text, 'target') ? ["o:{$mine}"] : []);
        $this->restore();
        $this->burn(1, 3, 'p:0');
        $this->burn(1, 3, "o:{$mine}");
        $this->burn(1, 3, "o:{$other}");
        $this->assertSame([20 - $you, $yours, $theirs], [$this->life(0), $this->hurt($mine), $this->hurt($other)]);
        $this->passUntil(Step::Upkeep, $this->game->turn + 1);
        $this->burn(1, 3, 'p:0');
        $this->assertSame(20 - $you - 3, $this->life(0));
    }

    public static function spells(): array
    {
        return [
            'to creatures' => ['Prevent all damage that would be dealt to creatures this turn.', 3, 0, 0],
            'to you and yours' => ['Prevent all damage that would be dealt to you and creatures you control this turn.', 0, 0, 3],
            'to a target' => ['Prevent all damage that would be dealt to target creature this turn by red sources.', 3, 0, 3],
            'by other colors' => ['Prevent all damage that would be dealt to target creature this turn by blue sources.', 3, 3, 3],
            'by colors' => ['Prevent all damage that black sources and red sources would deal this turn.', 0, 0, 0],
            'by what is not Human' => ['Prevent all damage that would be dealt this turn by non-Human sources.', 0, 0, 0],
            'by creatures' => ['Prevent all damage that would be dealt by creatures this turn.', 3, 3, 3],
            'combat' => ['Prevent all combat damage that would be dealt to you this turn.', 3, 3, 3],
            'some to each' => ['Prevent the next 1 damage that would be dealt to each creature and each player this turn.', 2, 2, 2],
        ];
    }

    public function testUntilYourNextTurn(): void
    {
        $this->does(0, 'Until your next turn, prevent all damage that would be dealt to you.', type: 'Sorcery');
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->restore();
        $this->burn(1, 3, 'p:0');
        $this->assertSame(20, $this->life(0));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->burn(1, 3, 'p:0');
        $this->assertSame(17, $this->life(0));
    }

    public function testCreaturesOtherThanTheTarget(): void
    {
        [$one, $two] = [$this->made(0, 'Creature — Bear', '', ['power' => '4']), $this->made(0, 'Creature — Bear')];
        $this->does(0, 'Prevent all combat damage that would be dealt by creatures other than target creature this turn.', ["o:{$one}"]);
        $this->fight([$one, $two]);
        $this->assertSame(16, $this->life(1));
    }

    public function testCountersForWhatATargetWasSpared(): void
    {
        $bear = $this->made(0, 'Creature — Bear');
        $this->does(0, 'Prevent the next 3 damage that would be dealt to target creature this turn. For each 1 damage prevented this way, put a +1/+1 counter on that creature.', ["o:{$bear}"]);
        $this->burn(1, 2, "o:{$bear}");
        $this->restore();
        $this->assertSame([2, 0], [$this->game->objects[$bear]->counter('+1/+1'), $this->hurt($bear)]);
        $this->burn(1, 2, "o:{$bear}");
        $this->assertSame([3, 1], [$this->game->objects[$bear]->counter('+1/+1'), $this->hurt($bear)]);
    }

    public function testTheNextTimeASourceOfYourChoice(): void
    {
        $this->battlefield(0, 'Plains');
        $circle = $this->made(0, 'Enchantment', '{1}: The next time a red source of your choice would deal damage to you this turn, prevent that damage.');
        [$goblin, $ogre] = [$this->made(1, 'Creature — Goblin', '{0}: CARDNAME deals 2 damage to any target.', ['colors' => ['R']]), $this->made(1, 'Creature — Ogre', '{0}: CARDNAME deals 2 damage to any target.', ['colors' => ['R']])];
        $this->made(1, 'Creature — Bear', '', ['colors' => ['G']]);
        $this->game->activate(0, $circle, 0);
        $this->settle();
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['pick', 'source', [$goblin, $ogre]], [$choice['type'], $choice['why'], $choice['cards']]);
        $this->restore();
        try {
            $this->game->choosePick(1, $choice['id'], $goblin);
            $this->fail('An opponent answers.');
        } catch (GameException) {
        }
        $this->game->choosePick(0, $choice['id'], $goblin);
        $this->settle();
        $this->restore();
        $hits = function (int $id): int {
            $before = $this->life(0);
            $this->game->priority = 1;
            $this->game->activate(1, $id, 0, ['p:0']);
            $this->settle();

            return $before - $this->life(0);
        };
        $this->assertSame([2, 0, 2], [$hits($ogre), $hits($goblin), $hits($goblin)]);
    }

    public function testASpellOnTheStackIsASource(): void
    {
        $this->made(1, 'Creature — Goblin', '', ['colors' => ['R']]);
        $bolt = $this->made(1, 'Instant', 'CARDNAME deals 3 damage to any target.', ['colors' => ['R'], 'manaCost' => '{0}'], GameObject::HAND);
        $palm = $this->made(0, 'Instant', "The next time a source of your choice would deal damage to you this turn, prevent that damage. If damage is prevented this way, CARDNAME deals that much damage to that source's controller.", ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->priority = 1;
        $this->game->cast(1, $bolt, 0, ['p:0']);
        $this->game->pass(1);
        $this->game->cast(0, $palm);
        $this->game->pass(0);
        $this->game->pass(1);
        $choice = $this->game->choiceAwaiting();
        $this->assertContains($bolt, $choice['cards']);
        $this->game->choosePick(0, $choice['id'], $bolt);
        $this->settle();
        $this->assertSame([20, 17], [$this->life(0), $this->life(1)]);
    }

    /** @dataProvider certain */
    public function testDamageThatCanNotBePrevented(string $text, bool $gets): void
    {
        $this->made(0, 'Enchantment', $text);
        $wall = $this->made(1, 'Creature — Wall', 'Prevent all damage that would be dealt to CARDNAME.', ['toughness' => '9']);
        $this->fight([$this->made(0, 'Creature — Ox')], [$wall => array_key_last($this->game->objects)]);
        $this->assertSame($gets ? 2 : 0, $this->hurt($wall));
    }

    public static function certain(): array
    {
        return [
            'any' => ["Damage can't be prevented.", true],
            'in combat' => ["Combat damage that would be dealt by creatures you control can't be prevented.", true],
            'by others' => ["Combat damage that would be dealt by artifact creatures you control can't be prevented.", false],
        ];
    }

    public function testASpellWhoseDamageCanNotBePrevented(): void
    {
        $wall = $this->made(1, 'Creature — Wall', 'Prevent all damage that would be dealt to CARDNAME.', ['toughness' => '9']);
        $this->game->objects[$wall]->counters['shield'] = 1;
        $this->does(0, "CARDNAME deals 5 damage to target creature. The damage can't be prevented.", ["o:{$wall}"]);
        $this->assertSame([5, 1], [$this->hurt($wall), $this->game->objects[$wall]->counter('shield')]);
        $this->burn(0, 3, "o:{$wall}");
        $this->assertSame(5, $this->hurt($wall));
    }

    public function testATargetSpellDealsNone(): void
    {
        $bolt = $this->made(1, 'Instant', 'CARDNAME deals 3 damage to any target.', ['manaCost' => '{0}'], GameObject::HAND);
        $hallow = $this->made(0, 'Instant', 'Prevent all damage target spell would deal this turn. You gain life equal to the damage prevented this way.', ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->priority = 1;
        $this->game->cast(1, $bolt, 0, ['p:0']);
        $this->game->pass(1);
        $this->game->cast(0, $hallow, 0, ['s:'.$this->game->stack[0]['id']]);
        $this->settle();
        $this->assertSame(23, $this->life(0));
    }

    public function testAnAuraThatWasSacrificedProtectsWhatItWasOn(): void
    {
        $bear = $this->made(0, 'Creature — Bear', '', ['toughness' => '9']);
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nSacrifice CARDNAME: Prevent the next 2 damage that would be dealt to enchanted creature this turn.");
        $this->game->objects[$aura]->attachedTo = $bear;
        $this->game->activate(0, $aura, 0);
        $this->settle();
        $this->burn(1, 3, "o:{$bear}");
        $this->assertSame([GameObject::GRAVEYARD, 1], [$this->zone($aura), $this->hurt($bear)]);
    }

    public function testACounterForEachCreatureThatWouldHurtIt(): void
    {
        $hydra = $this->made(0, 'Creature — Hydra', 'If a creature would deal combat damage to CARDNAME, prevent that damage and put a +1/+1 counter on CARDNAME.');
        [$one, $two] = [$this->made(1, 'Creature — Ox'), $this->made(1, 'Creature — Ox')];
        $this->fight([$hydra], [$one => $hydra, $two => $hydra]);
        $this->assertSame([2, 0], [$this->game->objects[$hydra]->counter('+1/+1'), $this->hurt($hydra)]);
    }

    public function testDoubledDamageIsPreventedToo(): void
    {
        $quest = $this->made(0, 'Enchantment', '{0}: If any source you control would deal damage to a permanent or player this turn, it deals double that damage to that permanent or player instead.');
        $this->game->activate(0, $quest, 0);
        $this->settle();
        $wall = $this->made(1, 'Creature — Wall', 'Prevent all damage that would be dealt to CARDNAME.', ['toughness' => '9']);
        $this->made(1, 'Enchantment', 'If a source would deal damage to you, prevent 1 of that damage.');
        $this->burn(0, 3, "o:{$wall}");
        $this->burn(0, 3, 'p:1');
        $this->assertSame([0, 15], [$this->hurt($wall), $this->life(1)]);
    }

    public function testNothingTriggersOnDamagePreventedInCombat(): void
    {
        $wall = $this->made(1, 'Enchantment', 'Prevent all combat damage that would be dealt to you.');
        $this->fight([$this->made(0, 'Creature — Ninja', 'Whenever CARDNAME deals combat damage to a player, you gain 5 life.')]);
        $this->assertSame([20, 20, GameObject::BATTLEFIELD], [$this->life(0), $this->life(1), $this->zone($wall)]);
    }

    public function testASaveWithABrokenRuleIsRejected(): void
    {
        $this->does(0, 'Prevent all damage that would be dealt to creatures this turn.');
        $saved = $this->game->toArray();
        $this->assertCount(1, $saved['barriers']);
        $saved['barriers'][0]['lasts'] = 'forever';
        $this->expectException(GameException::class);
        Game::fromArray($saved);
    }

    public function testThePanelSaysWhatASourceIs(): void
    {
        $this->assertArrayHasKey('source', (new \ReflectionClassConstant(MatchMessageBuilder::class, 'PICKS'))->getValue());
    }

    /** @dataProvider unread */
    public function testWhatItDoesNotKnowStaysUnread(string $type, string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Unread', 'type' => $type, 'text' => $text, 'manaCost' => '{0}']))->unsupported);
    }

    public static function unread(): array
    {
        return [
            'whom' => ['Enchantment', 'Prevent all damage that would be dealt to anyone who is brave.'],
            'by whom' => ['Enchantment', 'Prevent all damage that would be dealt to you by surprise.'],
            'no duration' => ['Instant', 'Prevent all damage that would be dealt to you.'],
            'a duration on a permanent' => ['Enchantment', 'Prevent all damage that would be dealt to you this turn.'],
            'what follows' => ['Enchantment', 'If damage would be dealt to you, prevent that damage and dance that many times.'],
            'a target for what follows' => ['Instant', 'Prevent all damage that would be dealt to you this turn. If damage is prevented this way, CARDNAME deals that much damage to any target.'],
        ];
    }
}
