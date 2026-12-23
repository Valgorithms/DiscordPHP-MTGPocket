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

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * `If …, … instead`: what a spell or ability does in place of the sentence
 * before, by a condition of the game, of its target or of how it was cast.
 *
 * @covers \MTGPocket\Game\InsteadText
 */
final class InsteadTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a card at these, as said, and resolves what there is. */
    private function casts(string $type, string $text, array $targets = [], string $how = '', array $more = [], int $seat = 0, string $from = GameObject::HAND): int
    {
        $id = $this->made($seat, $type, $text, $more, $from);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets), $how);
        $this->settle();

        return $id;
    }

    private function creature(int $seat = 1, string $text = '', string $type = 'Creature — Bear', array $more = []): int
    {
        return $this->made($seat, $type, $text, $more);
    }

    private function stats(int $id): string
    {
        return "{$this->game->power($this->game->objects[$id])}/{$this->game->toughness($this->game->objects[$id])}";
    }

    private function handOf(int $seat): int
    {
        return count($this->game->players[$seat]->hand);
    }

    private function tokens(int $seat, string $name): int
    {
        return count(array_filter($this->game->permanents(), fn (GameObject $one) => $one->controller === $seat && $one->name() === $name));
    }

    /** Puts what a trigger asks for where it belongs. */
    private function aims(int|string ...$targets): void
    {
        $this->game->chooseTriggerTargets(0, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->settle();
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadStaysUnread(string $type, string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'a condition nobody knows' => ['Sorcery', 'Draw a card. If you own a hat, draw two cards instead.'],
            'nothing before it' => ['Sorcery', 'If you control a Forest, draw two cards instead.'],
            // Two things were said before, and it is about the first.
            'not of the last sentence' => ['Sorcery', 'Draw two cards. You lose 2 life. If you control a Forest, draw three cards instead.'],
            // What it aims at would have to be known as it is cast.
            'another target, known only later' => ['Sorcery', 'Target creature gets +1/+1 until end of turn. If you control a Forest, destroy target artifact instead.'],
        ];
    }

    public function testDamageIsAnotherAmountUnderAConditionOfTheGame(): void
    {
        $text = 'Fixture deals 1 damage to target player. Fixture deals 4 damage instead if you control a Snail.';
        $this->casts('Sorcery', str_replace('Fixture', 'This spell', $text), ['p:1']);
        $this->assertSame(19, $this->life(1));
        $this->creature(0, '', 'Creature — Snail');
        $this->casts('Sorcery', str_replace('Fixture', 'This spell', $text), ['p:1']);
        $this->assertSame(15, $this->life(1));
    }

    public function testTheTargetItselfIsAsked(): void
    {
        $text = "Return target permanent to its owner's hand. If that permanent is red or green, put it on top of its owner's library instead.";
        $blue = $this->creature(1, '', 'Creature — Bear', ['colors' => ['U'], 'manaCost' => '{U}']);
        $red = $this->creature(1, '', 'Creature — Bear', ['colors' => ['R'], 'manaCost' => '{R}']);
        $this->casts('Instant', $text, [$blue]);
        $this->assertSame(GameObject::HAND, $this->zone($blue));
        $this->casts('Instant', $text, [$red]);
        $this->assertSame(GameObject::LIBRARY, $this->zone($red));
        $this->assertSame($red, end($this->game->players[1]->library));
    }

    public function testTheConditionIsAskedOnceBeforeAnythingIsDone(): void
    {
        // Destroying the only creature makes the condition true, too late.
        $only = $this->creature();
        $before = $this->handOf(0);
        $text = 'Destroy target creature. If an opponent controls no creatures, draw two cards instead.';
        $this->casts('Sorcery', $text, [$only]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($only));
        $this->assertSame($before, $this->handOf(0));
        $mine = $this->creature(0);
        $this->casts('Sorcery', $text, [$mine]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($mine));
        $this->assertSame($before + 2, $this->handOf(0));
    }

    public function testSeveralThingsAreDoneInsteadOfOne(): void
    {
        $text = 'Draw three cards. If you control an artifact, instead you gain 2 life and each opponent loses 5 life.';
        $this->casts('Sorcery', $text);
        $this->assertSame([3, 20, 20], [$this->handOf(0), $this->life(0), $this->life(1)]);
        $this->made(0, 'Artifact');
        $this->casts('Sorcery', $text);
        $this->assertSame([3, 22, 15], [$this->handOf(0), $this->life(0), $this->life(1)]);
    }

    public function testAKickedSpellHasOtherTargets(): void
    {
        $text = "Kicker {0}\nReturn target creature card from your graveyard to your hand. If this spell was kicked, instead return two target creature cards from your graveyard to your hand.";
        $cards = array_map(fn () => $this->made(0, 'Creature — Bear', '', [], GameObject::GRAVEYARD), range(1, 3));
        $this->casts('Sorcery', $text, [$cards[0]]);
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD], [$this->zone($cards[0]), $this->zone($cards[1])]);
        $this->casts('Sorcery', $text, [$cards[1], $cards[2]], 'kick');
        $this->assertSame([GameObject::HAND, GameObject::HAND], [$this->zone($cards[1]), $this->zone($cards[2])]);
        $more = array_map(fn () => $this->made(0, 'Creature — Bear', '', [], GameObject::GRAVEYARD), range(1, 2));
        $this->expectException(GameException::class);
        $this->casts('Sorcery', $text, $more);
    }

    public function testAKickedSpellDoesMoreToTheSameTarget(): void
    {
        $text = "Kicker {0}\nTarget creature gets +3/+3 until end of turn. If this spell was kicked, instead that creature gets +4/+4 and gains trample until end of turn.";
        $bear = $this->creature(0);
        $this->casts('Instant', $text, [$bear]);
        $this->assertSame('5/5', $this->stats($bear));
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$bear], 'trample'));
        $this->casts('Instant', $text, [$bear], 'kick');
        $this->assertSame('9/9', $this->stats($bear));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'trample'));
    }

    public function testACreatureThatWasKickedDoesItInstead(): void
    {
        $text = "Kicker {0}\nWhen this creature enters, draw a card. If it was kicked, draw two cards instead.";
        $this->casts('Creature — Bear', $text);
        $this->assertSame(1, $this->handOf(0));
        $this->casts('Creature — Bear', $text, [], 'kick');
        $this->assertSame(3, $this->handOf(0));
    }

    public function testACounterThatCannotBePaidFor(): void
    {
        $text = 'Counter target spell unless its controller pays {1}. If you control a creature with power 4 or greater, counter that spell instead.';
        foreach ([false, true] as $ferocious) {
            if ($ferocious) {
                $this->creature(0, '', 'Creature — Bear', ['power' => '4']);
            }
            // The opponent can pay.
            $this->lands(1, 'Forest', 1);
            $spell = $this->made(1, 'Instant', 'You gain 3 life.', [], GameObject::HAND);
            $counter = $this->made(0, 'Instant', $text, [], GameObject::HAND);
            $this->game->priority = 1;
            $this->game->cast(1, $spell);
            $this->game->priority = 0;
            $this->game->cast(0, $counter, 0, ["s:{$this->game->stack[0]['id']}"]);
            $this->settle();
            if (! $ferocious) {
                $this->game->chooseOptional(1, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
                $this->settle();
            }
            $this->assertSame(23, $this->life(1), $ferocious ? 'countered' : 'paid for');
        }
    }

    public function testMoreOfThoseTokens(): void
    {
        $text = 'Create two 1/1 white Soldier creature tokens. If you control a Snail, create five of those tokens instead.';
        $this->casts('Sorcery', $text);
        $this->assertSame(2, $this->tokens(0, 'Soldier Token'));
        $this->creature(0, '', 'Creature — Snail');
        $this->casts('Sorcery', $text);
        $this->assertSame(7, $this->tokens(0, 'Soldier Token'));
    }

    public function testCopiesOfATarget(): void
    {
        $bear = $this->creature(1);
        $name = $this->game->objects[$bear]->name();
        $text = "Kicker {0}\nCreate a token that's a copy of target creature. If this spell was kicked, create five of those tokens instead.";
        $this->casts('Sorcery', $text, [$bear]);
        $this->assertSame(1, $this->tokens(0, $name));
        $this->casts('Sorcery', $text, [$bear], 'kick');
        $this->assertSame(6, $this->tokens(0, $name));
    }

    public function testALandfallThatAsksForTheLandNotForItsTarget(): void
    {
        $this->made(0, 'Creature — Hellkite', 'Landfall — Whenever a land you control enters, this creature deals 1 damage to any target. If that land is a Mountain, this creature deals 2 damage instead.');
        foreach (['Forest' => 19, 'Mountain' => 17] as $land => $life) {
            $id = $this->hand(0, $land);
            $this->game->players[0]->landsPlayed = 0;
            $this->game->playLand(0, $id);
            $this->aims('p:1');
            $this->assertSame($life, $this->life(1), $land);
        }
    }

    public function testATriggerThatAsksForItsTarget(): void
    {
        $text = 'When this creature enters, put a +1/+1 counter on target creature you control. If that creature is another Hero, put two +1/+1 counters on it instead.';
        $hero = $this->creature(0, '', 'Creature — Hero');
        $bear = $this->creature(0);
        foreach ([[$hero, 2], [$bear, 1]] as [$target, $counters]) {
            $this->casts('Creature — Hero', $text);
            $this->aims($target);
            $this->assertSame($counters, $this->game->objects[$target]->counter('+1/+1'));
        }
        // Itself is a Hero, but not another.
        $itself = $this->casts('Creature — Hero', $text);
        $this->aims($itself);
        $this->assertSame(1, $this->game->objects[$itself]->counter('+1/+1'));
    }

    public function testWhatItWasCastFrom(): void
    {
        $text = "Target player discards a card. If this spell was cast from a graveyard, that player loses 5 life instead.\nFlashback {0}";
        $this->hand(1, 'Forest');
        $this->hand(1, 'Forest');
        $spell = $this->casts('Sorcery', $text, ['p:1']);
        if ($this->game->choiceAwaiting() !== null || $this->game->pendingChoice !== null) {
            $this->game->discard(1, [$this->game->players[1]->hand[0]]);
            $this->settle();
        }
        $this->assertSame([1, 20], [$this->handOf(1), $this->life(1)]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($spell));
        $this->game->priority = 0;
        $this->game->cast(0, $spell, 0, ['p:1'], 'fb');
        $this->settle();
        $this->assertSame([1, 15], [$this->handOf(1), $this->life(1)]);
        $this->assertSame(GameObject::EXILE, $this->zone($spell));
    }

    public function testWhetherItWasCastInAMainPhase(): void
    {
        $text = 'You gain 1 life. If you cast this spell during your main phase, you gain 4 life instead.';
        $this->casts('Instant', $text);
        $this->assertSame(24, $this->life(0));
        $this->passUntil(Step::BeginCombat);
        $this->casts('Instant', $text);
        $this->assertSame(25, $this->life(0));
    }

    public function testWhatYouControlledAsYouCastIt(): void
    {
        $text = 'This spell deals 1 damage to target player. This spell deals 4 damage to that player instead if you controlled a Mount as you cast this spell.';
        $this->casts('Instant', $text, ['p:1']);
        $this->assertSame(19, $this->life(1));
        $mount = $this->creature(0, '', 'Creature — Mount');
        $spell = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $spell, 0, ['p:1']);
        // The Mount is gone before it resolves.
        $kill = $this->made(0, 'Instant', 'Destroy target creature.', [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $kill, 0, ["o:{$mount}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($mount));
        $this->assertSame(15, $this->life(1));
    }

    public function testTeamworkTapsCreaturesForSomethingElse(): void
    {
        $text = "Teamwork 3\nExile target creature with power 1 or less. If this spell was cast using teamwork, instead exile target creature and you gain 3 life.";
        $big = $this->creature(1, '', 'Creature — Bear', ['power' => '5']);
        $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $ways = fn (): array => array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $spell), 'how');
        $this->assertSame([], $ways());
        $team = [$this->creature(0), $this->creature(0)];
        $this->assertSame(['team'], array_values($ways()));
        $this->game->priority = 0;
        $this->game->cast(0, $spell, 0, ["o:{$big}"], 'team');
        $this->assertTrue($this->game->objects[$team[0]]->tapped && $this->game->objects[$team[1]]->tapped);
        $this->settle();
        $this->assertSame([GameObject::EXILE, 23], [$this->zone($big), $this->life(0)]);
    }

    public function testManaSpentOnTheSpellThatWasCast(): void
    {
        $mage = $this->creature(0, 'Whenever you cast an instant or sorcery spell, put a +1/+1 counter on this creature. If five or more mana was spent to cast that spell, put two +1/+1 counters on this creature instead.');
        $this->casts('Sorcery', 'You gain 1 life.');
        $this->assertSame(1, $this->game->objects[$mage]->counter('+1/+1'));
        $this->lands(0, 'Forest', 5);
        $this->casts('Sorcery', 'You gain 1 life.', [], '', ['manaCost' => '{5}']);
        $this->assertSame(3, $this->game->objects[$mage]->counter('+1/+1'));
    }

    public function testASpellNoManaWasSpentOnIsCountered(): void
    {
        $this->creature(0, 'Whenever an opponent casts a spell, if no mana was spent to cast it, counter that spell.');
        $this->casts('Instant', 'You gain 3 life.', [], '', [], 1);
        $this->assertSame(20, $this->life(1));
        $this->lands(1, 'Forest', 1);
        $this->casts('Instant', 'You gain 3 life.', [], '', ['manaCost' => '{1}'], 1);
        $this->assertSame(23, $this->life(1));
    }

    public function testATargetSpellNoManaWasSpentOn(): void
    {
        $this->lands(1, 'Forest', 1);
        foreach (['{0}' => 20, '{1}' => 23] as $cost => $life) {
            $spell = $this->made(1, 'Instant', 'You gain 3 life.', ['manaCost' => $cost], GameObject::HAND);
            $nix = $this->made(0, 'Instant', 'Counter target spell if no mana was spent to cast it.', [], GameObject::HAND);
            $this->game->priority = 1;
            $this->game->cast(1, $spell);
            $this->game->priority = 0;
            $this->game->cast(0, $nix, 0, ["s:{$this->game->stack[0]['id']}"]);
            $this->settle();
            $this->assertSame($life, $this->life(1), $cost);
        }
    }

    public function testWhatWasSacrificedForIt(): void
    {
        $oven = $this->made(0, 'Artifact', "{T}, Sacrifice a creature: Create a Food token. If the sacrificed creature's toughness was 4 or greater, create two Food tokens instead.");
        foreach (['2' => 1, '4' => 3] as $toughness => $foods) {
            $this->creature(0, '', 'Creature — Bear', ['toughness' => (string) $toughness]);
            $this->game->objects[$oven]->tapped = false;
            $this->game->priority = 0;
            $this->game->activate(0, $oven, 0);
            $this->settle();
            $this->assertSame($foods, $this->tokens(0, 'Food'));
        }
    }

    public function testTheControllerOfTheTargetIsPoisoned(): void
    {
        $text = "Tap target creature. Exile that creature instead if its controller has three or more poison counters.";
        [$first, $second, $mine] = [$this->creature(), $this->creature(), $this->creature(0)];
        $this->casts('Instant', $text, [$first]);
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($first), $this->game->objects[$first]->tapped]);
        $this->game->players[1]->poison = 3;
        $this->casts('Instant', $text, [$mine]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($mine));
        $this->casts('Instant', $text, [$second]);
        $this->assertSame(GameObject::EXILE, $this->zone($second));
    }

    public function testEquipmentThatGivesAnotherBonus(): void
    {
        $axe = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +1/+1. If it's a Warrior, it gets +2/+1 instead.\nEquip {0}");
        foreach (['Creature — Bear' => '3/3', 'Creature — Warrior' => '4/3'] as $type => $stats) {
            $id = $this->creature(0, '', $type);
            $this->game->objects[$axe]->attachedTo = $id;
            $this->assertSame($stats, $this->stats($id), $type);
        }
    }

    public function testCreaturesLikeBeforeGetMore(): void
    {
        $text = 'Creatures you control get +1/+1 until end of turn. If an opponent controls an artifact, those creatures get +2/+2 until end of turn instead.';
        $bear = $this->creature(0);
        $this->casts('Sorcery', $text);
        $this->assertSame('3/3', $this->stats($bear));
        $this->made(1, 'Artifact');
        $this->casts('Sorcery', $text);
        $this->assertSame('5/5', $this->stats($bear));
    }

    public function testMillingTwiceThatMany(): void
    {
        $text = "Target player mills three cards. If this spell was cast from a graveyard, that player mills twice that many cards instead.\nFlashback {0}";
        $before = count($this->game->players[1]->library);
        $spell = $this->casts('Sorcery', $text, ['p:1']);
        $this->assertCount($before - 3, $this->game->players[1]->library);
        $this->game->priority = 0;
        $this->game->cast(0, $spell, 0, ['p:1'], 'fb');
        $this->settle();
        $this->assertCount($before - 9, $this->game->players[1]->library);
    }
}
