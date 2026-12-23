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
use MTGPocket\Tutorial\PracticeBot;

/**
 * Damage dealt to something else instead, and what happens instead of
 * damage, with the text of real cards.
 *
 * @covers \MTGPocket\Game\PreventText
 * @covers \MTGPocket\Game\Prevention
 */
final class RedirectTextTest extends GameTestCase
{
    use DealsDamage;

    private const string PARIAH = "Enchant creature\nAll damage that would be dealt to you is dealt to enchanted creature instead.";

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function wall(int $seat = 0, string $text = '', string $type = 'Creature — Wall', array $more = []): int
    {
        return $this->made($seat, $type, $text, $more + ['toughness' => '9']);
    }

    /** Has a player activate the ability of something, and lets it resolve. */
    private function uses(int $id, array $targets = [], ?int $x = null): void
    {
        $object = $this->game->objects[$id];
        $object->sick = false;
        $this->game->priority = $object->controller;
        $this->game->activate($object->controller, $id, 0, $targets, $x);
        $this->settle();
    }

    private function pick(int $id, int $seat = 0): void
    {
        $this->restore();
        $this->game->choosePick($seat, $this->game->choiceAwaiting($seat)['id'], $id);
        $this->settle();
    }

    public function testAllOfItToWhatItIsOn(): void
    {
        $creature = $this->wall();
        $aura = $this->made(0, 'Enchantment — Aura', self::PARIAH);
        $this->game->objects[$aura]->attachedTo = $creature;
        $this->burn(1, 3, 'p:0');
        $this->assertSame([20, 3], [$this->life(0), $this->hurt($creature)]);
        // Only what would be dealt to that player.
        $this->burn(0, 3, 'p:1');
        $this->assertSame([17, 3], [$this->life(1), $this->hurt($creature)]);
        // What it is on is gone: the player is dealt it.
        $this->burn(1, 6, 'p:0');
        $this->assertSame([20, GameObject::GRAVEYARD], [$this->life(0), $this->zone($creature)]);
        $this->burn(1, 3, 'p:0');
        $this->assertSame(17, $this->life(0));
    }

    public function testAnEquipmentOnNothingMovesNone(): void
    {
        $shield = $this->made(0, 'Artifact — Equipment', "All damage that would be dealt to you is dealt to equipped creature instead.\nEquip {3}");
        $creature = $this->wall();
        $this->burn(1, 3, 'p:0');
        $this->assertSame([17, 0], [$this->life(0), $this->hurt($creature)]);
        $this->game->objects[$shield]->attachedTo = $creature;
        $this->burn(1, 3, 'p:0');
        $this->assertSame([17, 3], [$this->life(0), $this->hurt($creature)]);
    }

    public function testDamageThatCanNotBePreventedIsStillDealtElsewhere(): void
    {
        $guard = $this->wall(0, 'All damage that would be dealt to you is dealt to CARDNAME instead.');
        $this->does(1, "CARDNAME deals 4 damage to any target. The damage can't be prevented.", ['p:0']);
        $this->assertSame([20, 4], [$this->life(0), $this->hurt($guard)]);
    }

    public function testTwoGuardsEachTakeItOnce(): void
    {
        $text = 'All damage that would be dealt to you and other permanents you control is dealt to CARDNAME instead.';
        [$one, $two, $friend] = [$this->wall(0, $text), $this->wall(0, $text), $this->wall()];
        $this->burn(1, 3, "o:{$friend}");
        $this->assertSame([0, 3], [$this->hurt($friend), $this->hurt($one) + $this->hurt($two)]);
        $this->burn(1, 2, 'p:0');
        $this->assertSame([20, 5], [$this->life(0), $this->hurt($one) + $this->hurt($two)]);
    }

    public function testUnblockedCreaturesInCombat(): void
    {
        $guard = $this->wall(1, 'As long as CARDNAME is untapped, all combat damage that would be dealt to you by unblocked creatures is dealt to CARDNAME instead.');
        [$free, $held, $blocker] = [$this->wall(), $this->wall(), $this->wall(1)];
        $this->fight([$free, $held], [$blocker => $held]);
        $this->assertSame([20, 2, 2], [$this->life(1), $this->hurt($guard), $this->hurt($blocker)]);
        $this->game->objects[$guard]->tapped = true;
        $this->burn(0, 1, 'p:1');
        $this->assertSame(19, $this->life(1));
    }

    public function testNothingTriggersForThePlayerWhoWasSpared(): void
    {
        $this->wall(1, 'All damage that would be dealt to you is dealt to CARDNAME instead.');
        $thief = $this->made(0, 'Creature — Rogue', 'Whenever CARDNAME deals combat damage to a player, draw a card.');
        $hand = count($this->game->players[0]->hand);
        $this->fight([$thief]);
        $this->assertSame([20, $hand], [$this->life(1), count($this->game->players[0]->hand)]);
    }

    public function testTheNextDamageOnly(): void
    {
        $knight = $this->wall(0, '{0}: The next 1 damage that would be dealt to CARDNAME this turn is dealt to target creature you control instead.');
        $friend = $this->wall();
        $this->uses($knight, ["o:{$friend}"]);
        $this->uses($knight, ["o:{$friend}"]);
        $this->burn(1, 4, "o:{$knight}");
        $this->assertSame([2, 2], [$this->hurt($knight), $this->hurt($friend)]);
        $this->burn(1, 1, "o:{$knight}");
        $this->assertSame([3, 2], [$this->hurt($knight), $this->hurt($friend)]);
        // Not after this turn.
        $this->uses($knight, ["o:{$friend}"]);
        $this->passUntil(Step::Upkeep, 2);
        $this->burn(1, 1, "o:{$knight}");
        $this->assertSame(0, $this->hurt($friend));
    }

    public function testFromOneTargetToAnother(): void
    {
        $angel = $this->wall(0, '{T}: The next 3 damage that would be dealt to target creature you control this turn is dealt to another target creature instead.');
        [$mine, $theirs] = [$this->wall(), $this->wall(1)];
        $this->uses($angel, ["o:{$mine}", "o:{$theirs}"]);
        $this->burn(1, 5, "o:{$mine}");
        $this->assertSame([2, 3], [$this->hurt($mine), $this->hurt($theirs)]);
    }

    public function testNotToACreatureThatLeft(): void
    {
        $angel = $this->wall(0, '{T}: The next 3 damage that would be dealt to target creature you control this turn is dealt to another target creature instead.');
        [$mine, $theirs] = [$this->wall(), $this->made(1, 'Creature — Bear')];
        $this->uses($angel, ["o:{$mine}", "o:{$theirs}"]);
        $this->burn(0, 5, "o:{$theirs}");
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($theirs));
        $this->burn(1, 5, "o:{$mine}");
        $this->assertSame(5, $this->hurt($mine));
    }

    public function testASourceOfYourChoice(): void
    {
        $guard = $this->wall(0, '{T}: The next time a source of your choice would deal damage to you this turn, that damage is dealt to CARDNAME instead.');
        [$one, $two] = [$this->made(1, 'Artifact', '{0}: CARDNAME deals 2 damage to any target.'), $this->made(1, 'Artifact', '{0}: CARDNAME deals 2 damage to any target.')];
        $this->uses($guard);
        $this->pick($one);
        $this->uses($two, ['p:0']);
        $this->assertSame([18, 0], [$this->life(0), $this->hurt($guard)]);
        $this->uses($one, ['p:0']);
        $this->assertSame([18, 2], [$this->life(0), $this->hurt($guard)]);
        $this->uses($one, ['p:0']);
        $this->assertSame([16, 2], [$this->life(0), $this->hurt($guard)]);
    }

    public function testASourceOfYourChoiceToAnyTarget(): void
    {
        $friend = $this->wall();
        $source = $this->made(1, 'Artifact', '{0}: CARDNAME deals 3 damage to any target.');
        $this->does(0, 'The next 2 damage that a source of your choice would deal to you and/or permanents you control this turn is dealt to any target instead.', ['p:1']);
        $this->pick($source);
        $this->uses($source, ["o:{$friend}"]);
        $this->assertSame([18, 1], [$this->life(1), $this->hurt($friend)]);
        $this->uses($source, ['p:0']);
        $this->assertSame([18, 17], [$this->life(1), $this->life(0)]);
    }

    public function testBothTargetsAndASource(): void
    {
        [$mine, $theirs] = [$this->wall(), $this->wall(1)];
        $source = $this->made(1, 'Artifact', '{0}: CARDNAME deals 3 damage to any target.');
        $this->does(0, 'All damage that would be dealt this turn to target creature you control by a source of your choice is dealt to another target creature instead.', ["o:{$mine}", "o:{$theirs}"]);
        $this->pick($source);
        $this->uses($source, ["o:{$mine}"]);
        $this->uses($source, ["o:{$mine}"]);
        $this->burn(1, 1, "o:{$mine}");
        $this->assertSame([1, 6], [$this->hurt($mine), $this->hurt($theirs)]);
    }

    public function testTheCreatureChosenAsItResolves(): void
    {
        [$one, $two] = [$this->wall(), $this->wall()];
        $this->does(0, 'Choose a creature you control. Until your next turn, all damage that would be dealt to creatures you control is dealt to that creature instead.', type: 'Sorcery');
        $this->pick($two);
        $this->burn(1, 3, "o:{$one}");
        $this->burn(1, 1, "o:{$two}");
        $this->assertSame([0, 4], [$this->hurt($one), $this->hurt($two)]);
        $this->passUntil(Step::Upkeep, 2);
        $this->burn(1, 3, "o:{$one}");
        $this->assertSame([0, 3], [$this->hurt($one), $this->hurt($two)]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->burn(1, 3, "o:{$one}");
        $this->assertSame(3, $this->hurt($one));
    }

    public function testDoubledDamageIsDealtElsewhereWhole(): void
    {
        $guard = $this->wall(0, 'All damage that would be dealt to you is dealt to CARDNAME instead.');
        $quest = $this->made(1, 'Enchantment', '{0}: If any source you control would deal damage to a permanent or player this turn, it deals double that damage to that permanent or player instead.');
        $this->uses($quest);
        $this->burn(1, 2, 'p:0');
        $this->assertSame([20, 4], [$this->life(0), $this->hurt($guard)]);
    }

    /** @dataProvider instead */
    public function testSomethingElseInsteadOfDamage(string $text, int $hurt, array $counters): void
    {
        $it = $this->wall(0, $text);
        $this->does(1, "CARDNAME deals 3 damage to any target. The damage can't be prevented.", ["o:{$it}"]);
        $this->assertSame([$hurt, $counters], [$this->hurt($it), array_filter($this->game->objects[$it]->counters)]);
    }

    public static function instead(): array
    {
        return [
            'counters' => ['If damage would be dealt to CARDNAME, put that many +1/+1 counters on it instead.', 0, ['+1/+1' => 3]],
            'it can be prevented no more' => ['If damage would be dealt to CARDNAME, prevent that damage. Put a +1/+1 counter on CARDNAME for each 1 damage prevented this way.', 3, []],
            'combat only' => ['If combat damage would be dealt to CARDNAME, put that many +1/+1 counters on it instead.', 3, []],
        ];
    }

    public function testMilledAndCountersInsteadOfCombatDamage(): void
    {
        $lord = $this->made(0, 'Creature — Vampire', 'If CARDNAME would deal combat damage to a player, instead put that many +1/+1 counters on CARDNAME and that player mills that many cards.', ['power' => '3']);
        $library = count($this->game->players[1]->library);
        $this->fight([$lord]);
        $this->assertSame([20, 3, $library - 3], [$this->life(1), $this->game->objects[$lord]->counter('+1/+1'), count($this->game->players[1]->library)]);
        $this->assertCount(3, $this->game->players[1]->graveyard);
    }

    public function testCountersOnTheirCreatureInstead(): void
    {
        $this->made(0, 'Creature — Monk', 'If a source you control would deal noncombat damage to a creature an opponent controls, put that many -1/-1 counters on that creature instead.');
        [$mine, $theirs] = [$this->wall(), $this->wall(1)];
        $this->burn(0, 2, "o:{$theirs}");
        $this->burn(0, 2, "o:{$mine}");
        $this->assertSame([0, 2, 2, 0], [$this->hurt($theirs), $this->game->objects[$theirs]->counter('-1/-1'), $this->hurt($mine), $this->game->objects[$mine]->counter('-1/-1')]);
    }

    /** @dataProvider players */
    public function testAsManyPermanentsAsThePlayerChooses(bool $combat): void
    {
        $lord = $this->made(0, 'Creature — Wizard', 'If damage would be dealt to CARDNAME, sacrifice that many permanents instead.');
        $mine = [$this->made(0, 'Artifact'), $this->made(0, 'Artifact'), $this->made(0, 'Artifact')];
        if ($combat) {
            $this->game->objects[$lord]->sick = false;
            $blocker = $this->made(1, 'Creature — Bear');
            $this->passUntil(Step::DeclareAttackers);
            $this->game->declareAttackers(0, [$lord]);
            $this->passUntil(Step::DeclareBlockers);
            $this->game->declareBlockers(1, [$blocker => $lord]);
            while ($this->game->choiceAwaiting(0) === null) {
                $this->game->pass($this->game->priority);
            }
        } else {
            $this->burn(1, 2, "o:{$lord}");
        }
        $this->restore();
        $this->assertSame(0, $this->hurt($lord));
        while ($this->game->choiceAwaiting(0) !== null) {
            PracticeBot::act($this->game, 0);
        }
        $this->settle();
        $this->assertCount(2, array_filter([...$mine, $lord], fn (int $id) => $this->zone($id) === GameObject::GRAVEYARD));
    }

    public static function players(): array
    {
        return ['a spell' => [false], 'combat' => [true]];
    }

    public function testDestroyedTheNextTimeItWouldBeDealtDamage(): void
    {
        $cultist = $this->made(0, 'Creature — Goblin', '{0}, Sacrifice CARDNAME: The next time damage would be dealt to target creature this turn, destroy that creature instead.');
        $wall = $this->wall(1);
        $this->uses($cultist, ["o:{$wall}"]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($wall));
        $this->burn(0, 1, "o:{$wall}");
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($wall));
    }

    public function testAsMuchDamageToATargetForWhatWasPrevented(): void
    {
        $friend = $this->wall();
        $this->does(0, 'Prevent the next X damage that would be dealt to target creature this turn, where X is the number of creatures you control. If damage is prevented this way, CARDNAME deals that much damage to any target.', ["o:{$friend}", 'p:1']);
        $this->restore();
        $this->burn(1, 3, "o:{$friend}");
        $this->assertSame([2, 19], [$this->hurt($friend), $this->life(1)]);
        $archon = $this->made(0, 'Creature — Archon', '{X}: Prevent the next X damage that would be dealt to you this turn. If damage is prevented this way, CARDNAME deals that much damage to target player or planeswalker.');
        $this->lands(0, 'Plains', 4);
        $this->uses($archon, ['p:1'], 2);
        $this->burn(1, 3, 'p:0');
        $this->assertSame([19, 17], [$this->life(0), $this->life(1)]);
    }

    public function testDividedAmongTargets(): void
    {
        [$one, $two] = [$this->wall(), $this->wall()];
        $this->does(0, 'Prevent the next 5 damage that would be dealt this turn to any number of targets, divided as you choose.', ["o:{$one}", "o:{$two}", '-', '-', '-']);
        while ($this->game->choiceAwaiting(0) !== null) {
            PracticeBot::act($this->game, 0);
        }
        $this->settle();
        $this->burn(1, 5, "o:{$one}");
        $this->burn(1, 5, "o:{$two}");
        $this->assertSame(5, $this->hurt($one) + $this->hurt($two));
    }

    public function testSourcesOfTheColorOfYourChoice(): void
    {
        $wall = $this->wall();
        $this->does(0, 'Prevent all damage that would be dealt to target creature this turn by sources of the color of your choice.', ["o:{$wall}"]);
        $this->game->chooseWord(0, $this->game->choiceAwaiting(0)['id'], 'R');
        $this->settle();
        $this->burn(1, 3, "o:{$wall}");
        $this->assertSame(0, $this->hurt($wall));
        $this->does(1, 'CARDNAME deals 2 damage to any target.', ["o:{$wall}"], ['colors' => ['G']]);
        $this->assertSame(2, $this->hurt($wall));
    }

    public function testAllCreaturesButThose(): void
    {
        $this->does(0, 'Prevent all combat damage that would be dealt this turn by creatures other than Werewolves and Wolves.');
        $this->fight([$this->made(0, 'Creature — Wolf'), $this->made(0, 'Creature — Bear')]);
        $this->assertSame(18, $this->life(1));
    }

    public function testEnchantedPlayerIsDealtDouble(): void
    {
        $curse = $this->made(0, 'Enchantment — Aura Curse', "Enchant player\nIf a source would deal damage to enchanted player, it deals double that damage to that player instead.");
        $this->game->objects[$curse]->enchantedPlayer = 1;
        $this->burn(0, 2, 'p:1');
        $this->burn(1, 2, 'p:0');
        $this->assertSame([18, 16], [$this->life(0), $this->life(1)]);
    }

    public function testCertainWithEnoughX(): void
    {
        $this->made(1, 'Enchantment', 'Prevent all damage that would be dealt to you.');
        $this->lands(0, 'Mountain', 12);
        foreach ([4 => 20, 5 => 15] as $x => $life) {
            $spell = $this->made(0, 'Sorcery', "CARDNAME deals X damage to any target.\nIf X is 5 or more, CARDNAME can't be countered and the damage can't be prevented.", ['manaCost' => '{X}'], GameObject::HAND);
            $this->game->priority = 0;
            $this->game->cast(0, $spell, $x, ['p:1']);
            $this->settle();
            $this->assertSame($life, $this->life(1));
        }
    }

    public function testAnAbilityOnlyAtItsLevels(): void
    {
        $mage = $this->made(0, 'Creature — Human Wizard', "Level up {0}\nLEVEL 1-2\n2/3\n{0}: CARDNAME deals 1 damage to any target.\nLEVEL 3+\n2/4\n{0}: CARDNAME deals 3 damage to any target.");
        $card = $this->game->objects[$mage]->definition();
        $this->assertSame([], $card->unsupported);
        $this->assertCount(3, $card->activated);
        $hit = function (int $index) use ($mage): bool {
            $this->game->priority = 0;
            try {
                $this->game->activate(0, $mage, $index, ['p:1']);
            } catch (GameException) {
                return false;
            }
            $this->settle();

            return true;
        };
        $can = [];
        foreach ([0, 1, 2, 3] as $level) {
            $this->game->objects[$mage]->counters['level'] = $level;
            $can[] = [$hit(1), $hit(2)];
        }
        $this->assertSame([[false, false], [true, false], [true, false], [false, true]], $can);
        $this->assertSame(15, $this->life(1));
    }

    public function testDamageElsewhereIsSavedWithTheGame(): void
    {
        [$mine, $theirs] = [$this->wall(), $this->wall(1)];
        $this->does(0, 'All damage that would be dealt to target creature this turn is dealt to you instead.', ["o:{$mine}"]);
        $this->restore();
        $this->burn(1, 3, "o:{$mine}");
        $this->assertSame([17, 0], [$this->life(0), $this->hurt($mine)]);
        $saved = $this->saved();
        $saved['barriers'][0]['rule']['onto'] = 'o:99999:0';
        $this->expectException(GameException::class);
        Game::fromArray($saved);
    }

    /** @dataProvider unread */
    public function testWhatItDoesNotKnowStaysUnread(string $type, string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Zorp', 'type' => $type, 'text' => $text, 'manaCost' => '{1}']))->unsupported);
    }

    public static function unread(): array
    {
        return [
            'to nobody known' => ['Enchantment', 'All damage that would be dealt to you is dealt to the last creature you exiled instead.'],
            'no time, though aimed' => ['Instant', 'All damage that would be dealt to you is dealt to target creature instead.'],
            'something it cannot do' => ['Creature', 'If damage would be dealt to CARDNAME, shuffle that many pigeons instead.'],
        ];
    }
}
