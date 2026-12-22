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

use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What a card does when it was kicked or cast in some way, what it does to
 * all of what the sentence before was about, and to a target only if
 * something is true of it.
 *
 * @covers \MTGPocket\Game\ThoseText
 * @covers \MTGPocket\Game\OtherwiseText
 * @covers \MTGPocket\Game\InsteadText
 */
final class HowItWasCastTest extends GameTestCase
{
    private const string MAY = 'As an additional cost to cast this spell, you may ';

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

    private function has(int $id, string $keyword): bool
    {
        return $this->game->hasKeyword($this->game->objects[$id], $keyword);
    }

    /** @return int[] The tokens a player controls. */
    private function tokens(int $seat = 0): array
    {
        return array_values(array_map(fn (GameObject $o) => $o->id, array_filter($this->game->permanents($seat), fn (GameObject $o) => $o->printed()->isToken())));
    }

    public function testThoseCreaturesWhenKicked(): void
    {
        [$one, $two] = [$this->creature(0), $this->creature(0)];
        $text = "Kicker {1}\nCreatures you control get +1/+0 until end of turn. If this spell was kicked, those creatures also gain trample until end of turn.";
        $this->casts($this->inHand($text));
        $this->assertFalse($this->has($one, 'trample'));
        $this->casts($this->inHand($text), how: 'kick');
        $this->assertTrue($this->has($one, 'trample') && $this->has($two, 'trample'));
        $this->assertSame(4, $this->game->power($this->game->objects[$one]));
    }

    public function testEachOfSeveralTargets(): void
    {
        $theirs = [$this->creature(1), $this->creature(1), $this->creature(1)];
        $text = "Kicker {1}\nTap up to two target creatures. If this spell was kicked, put a stun counter on each of those creatures.";
        $this->casts($this->inHand($text), 0, ["o:{$theirs[0]}", '-'], 'kick');
        $this->assertSame([1, 0, 0], array_map(fn (int $id) => $this->counters($id, 'stun'), $theirs));
        $this->casts($this->inHand($text), 0, ["o:{$theirs[1]}", "o:{$theirs[2]}"], 'kick');
        $this->assertSame([1, 1, 1], array_map(fn (int $id) => $this->counters($id, 'stun'), $theirs));
        $this->assertTrue($this->game->objects[$theirs[2]]->tapped);
    }

    public function testAGroupIsTheOneThatWasThere(): void
    {
        // Stronger now, they do not fit the description any more, but are still those.
        [$weak, $strong] = [$this->creature(0), $this->creature(0, '', 3, 3)];
        $this->casts($this->inHand('Creatures you control with power 2 or less get +2/+0 until end of turn. Put a +1/+1 counter on each of them.'));
        $this->assertSame([1, 0], [$this->counters($weak, '+1/+1'), $this->counters($strong, '+1/+1')]);
    }

    public function testTokensThatWereJustMade(): void
    {
        $other = $this->creature(0);
        $this->casts($this->inHand('Create two 1/1 white Cat creature tokens. Put a +1/+1 counter on each of them.'));
        $this->assertCount(2, $this->tokens());
        foreach ($this->tokens() as $token) {
            $this->assertSame(1, $this->counters($token, '+1/+1'));
        }
        $this->assertSame(0, $this->counters($other, '+1/+1'));
    }

    public function testATokenThatGetsMoreWhenKicked(): void
    {
        $text = "Kicker {1}\nCreate a 7/1 red Elemental creature token with trample and haste. If this spell was kicked, that creature gets +7/+0 until end of turn.";
        $this->casts($this->inHand($text));
        $this->casts($this->inHand($text), how: 'kick');
        $this->assertSame([7, 14], array_map(fn (int $id) => $this->game->power($this->game->objects[$id]), $this->tokens()));
    }

    public function testAnAddendumAboutThem(): void
    {
        $mine = $this->creature(0);
        $text = "Creatures you control gain indestructible until end of turn.\nAddendum — If you cast this spell during your main phase, put a +1/+1 counter on each of those creatures and they gain vigilance until end of turn.";
        [$now, $later] = [$this->inHand($text, type: 'Instant'), $this->inHand($text, type: 'Instant')];
        $this->casts($now);
        $this->assertSame([1, true, true], [$this->counters($mine, '+1/+1'), $this->has($mine, 'vigilance'), $this->has($mine, 'indestructible')]);
        $this->passUntil(Step::BeginCombat);
        $this->casts($later);
        $this->assertSame(1, $this->counters($mine, '+1/+1'), 'Not in a main phase.');
    }

    public function testDamageToThatPlayer(): void
    {
        $text = "Kicker {1}\nTarget player discards two cards. If this spell was kicked, it deals 3 damage to that player.";
        $this->casts($this->inHand($text), 0, ['p:1']);
        $this->assertSame(20, $this->life(1));
        $this->casts($this->inHand($text), 0, ['p:1'], 'kick');
        $this->assertSame([20, 17], [$this->life(0), $this->life(1)]);
    }

    public function testSacrificedLaterWhenKicked(): void
    {
        $text = "Kicker {1}\nGain control of target creature until end of turn. Untap that creature. It gains haste until end of turn. If this spell was kicked, sacrifice that creature at the beginning of the next end step.";
        [$kept, $lost] = [$this->creature(1), $this->creature(1)];
        $this->casts($this->inHand($text), 0, ["o:{$kept}"]);
        $this->casts($this->inHand($text), 0, ["o:{$lost}"], 'kick');
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($kept), $this->zone($lost)]);
    }

    public function testThatCardSomewhereElseInstead(): void
    {
        $text = "Kicker {1}\nReturn target creature card from your graveyard to your hand. If this spell was kicked, instead put that card onto the battlefield tapped.";
        [$one, $two] = array_map(fn () => $this->made(0, 'Creature — Bear', '', ['power' => '2', 'toughness' => '2'], GameObject::GRAVEYARD), [1, 2]);
        $this->casts($this->inHand($text), 0, ["o:{$one}"]);
        $this->casts($this->inHand($text), 0, ["o:{$two}"], 'kick');
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD], [$this->zone($one), $this->zone($two)]);
        $this->assertTrue($this->game->objects[$two]->tapped);
    }

    public function testATargetOnlyIfSomethingIsTrueOfIt(): void
    {
        $text = 'Destroy target creature if it has mana value 2 or less.';
        [$cheap, $dear] = [$this->creature(1, more: ['manaCost' => '{2}']), $this->creature(1, more: ['manaCost' => '{4}'])];
        $this->casts($this->inHand($text), 0, ["o:{$cheap}"]);
        $this->casts($this->inHand($text), 0, ["o:{$dear}"]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($cheap), $this->zone($dear)]);
    }

    public function testMoreOfThemInstead(): void
    {
        $text = "Destroy target creature if it has mana value 2 or less.\nRevolt — Destroy that creature if it has mana value 4 or less instead if a permanent left the battlefield under your control this turn.";
        [$four, $five] = [$this->creature(1, more: ['manaCost' => '{4}']), $this->creature(1, more: ['manaCost' => '{5}'])];
        $this->casts($this->inHand($text), 0, ["o:{$four}"]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($four));
        $mine = $this->creature(0);
        $this->casts($this->inHand('Sacrifice a creature.'));
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($mine));
        $this->casts($this->inHand($text), 0, ["o:{$four}"]);
        $this->casts($this->inHand($text), 0, ["o:{$five}"]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($four), $this->zone($five)]);
    }

    public function testASpellIsCounteredOnlyIfItIsCheapEnough(): void
    {
        $text = "Kicker {2}\nCounter target spell if its mana value is 2 or less. If this spell was kicked, counter that spell if its mana value is 4 or less instead.";
        foreach ([['{2}', '', 20], ['{3}', '', 25], ['{3}', 'kick', 25]] as [$cost, $how, $life]) {
            $this->game->cast(0, $this->inHand('You gain 5 life.', $cost), 0, [], '');
            $spell = end($this->game->stack)['id'];
            $this->casts($this->inHand($text, '{0}', 'Instant'), 0, ["s:{$spell}"], $how);
            $this->settle();
            $this->assertSame($life, $this->life(0), "{$cost} {$how}");
        }
    }

    public function testAFightAfterACounterThatMayNotBePut(): void
    {
        $text = "Put a +1/+1 counter on target creature you control if it's legendary. Then it fights target creature you don't control.";
        [$plain, $hero] = [$this->creature(0, '', 3, 3), $this->made(0, 'Legendary Creature — Bear', '', ['power' => '3', 'toughness' => '3'])];
        [$one, $two] = [$this->creature(1, '', 1, 5), $this->creature(1, '', 1, 5)];
        $this->casts($this->inHand($text), 0, ["o:{$plain}", "o:{$one}"]);
        $this->casts($this->inHand($text), 0, ["o:{$hero}", "o:{$two}"]);
        $this->assertSame([0, 1], [$this->counters($plain, '+1/+1'), $this->counters($hero, '+1/+1')]);
        $this->assertSame([3, 4], [$this->game->objects[$one]->damage, $this->game->objects[$two]->damage]);
    }

    public function testCountedAsItResolves(): void
    {
        $text = 'Destroy target artifact or enchantment if its mana value is less than or equal to the number of cards in your hand.';
        $artifact = $this->made(1, 'Artifact', '', ['manaCost' => '{2}']);
        $this->casts($this->inHand($text), 0, ["o:{$artifact}"]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($artifact));
        [$this->inHand(), $this->inHand()];
        $this->casts($this->inHand($text), 0, ["o:{$artifact}"]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($artifact));
    }

    public function testItEntersWithMoreWhenKicked(): void
    {
        $text = "Kicker {1}\nIf this creature was kicked, it enters with two +1/+1 counters and a charge counter on it and with haste.";
        [$plain, $kicked] = [$this->inHand($text, '{1}', 'Creature — Wurm', ['power' => '1', 'toughness' => '1']), $this->inHand($text, '{1}', 'Creature — Wurm', ['power' => '1', 'toughness' => '1'])];
        $this->casts($plain);
        $this->casts($kicked, how: 'kick');
        $this->assertSame([0, 2, 1], [$this->counters($plain, '+1/+1'), $this->counters($kicked, '+1/+1'), $this->counters($kicked, 'charge')]);
        $this->assertSame([false, true], [$this->has($plain, 'haste'), $this->has($kicked, 'haste')]);
    }

    public function testControllingADragonIsAsGoodAsRevealingOne(): void
    {
        $text = self::MAY."reveal a Dragon card from your hand.\nWhen this creature enters, if you revealed a Dragon card or controlled a Dragon as you cast this spell, you gain 3 life.";
        $bird = fn () => $this->inHand($text, '{1}', 'Creature — Bird', ['power' => '1', 'toughness' => '1']);
        $this->casts($bird());
        $this->settle();
        $this->assertSame(20, $this->life(0));
        $this->creature(0, type: 'Dragon');
        $this->casts($bird());
        $this->settle();
        $this->assertSame(23, $this->life(0));
    }

    public function testACopyAsItIsCast(): void
    {
        $text = "When you cast this spell, copy it if you control an artifact. You may choose new targets for the copy.\nYou gain 3 life.";
        $this->casts($this->inHand($text));
        $this->settle();
        $this->assertSame(23, $this->life(0));
        $this->made(0, 'Artifact');
        $this->casts($this->inHand($text));
        $this->settle();
        $this->assertSame(29, $this->life(0));
    }

    public function testCopiedXTimes(): void
    {
        $this->casts($this->inHand("When you cast this spell, copy it X times.\nThis spell deals 1 damage to any target.", '{X}{1}'), 3, ['p:1']);
        $this->settle();
        $this->assertSame(16, $this->life(1));
    }

    public function testACreatureThatCopiesItself(): void
    {
        $text = "When you cast this spell, if you've cast another spell this turn, copy this spell.";
        $sage = fn () => $this->inHand($text, '{1}', 'Creature — Sage', ['power' => '1', 'toughness' => '1']);
        $this->casts($sage());
        $this->settle();
        $this->assertCount(0, $this->tokens());
        $this->casts($sage());
        $this->settle();
        $this->assertCount(1, $this->tokens());
    }

    public function testACopyThatMayBeMade(): void
    {
        $this->creature(0);
        $text = "When you cast this spell while you control a creature, you may copy this spell.\nYou gain 3 life.";
        foreach (['decline' => 23, 'accept' => 29] as $answer => $life) {
            $this->casts($this->inHand($text));
            $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], $answer);
            $this->settle();
            $this->assertSame($life, $this->life(0));
        }
    }

    public function testNotCastFromTheHand(): void
    {
        $phage = $this->inHand("When this creature enters, if you didn't cast it from your hand, you lose the game.", '{1}', 'Creature — Avatar', ['power' => '7', 'toughness' => '7']);
        $this->casts($phage);
        $this->settle();
        $this->assertNull($this->game->winner);
        $this->casts($this->inHand('Destroy target creature.'), 0, ["o:{$phage}"]);
        $this->casts($this->inHand('Return target creature card from your graveyard to the battlefield.'), 0, ["o:{$phage}"]);
        $this->settle();
        $this->assertSame(1, $this->game->winner);
    }

    public function testCreaturesByHowTheyCame(): void
    {
        $this->made(0, 'Enchantment', "Whenever a nontoken creature you control enters, if you didn't cast it from your hand, you gain 1 life.\nWhenever a creature you control enters, if you cast it, you gain 5 life.\nWhenever a creature you control enters, if that creature entered from a graveyard or you cast it from a graveyard, you gain 10 life.");
        $bear = $this->inHand('', '{1}', 'Creature — Bear', ['power' => '2', 'toughness' => '2']);
        $this->casts($bear);
        $this->settle();
        $this->assertSame(25, $this->life(0));
        $this->casts($this->inHand('Destroy target creature.'), 0, ["o:{$bear}"]);
        $this->casts($this->inHand('Return target creature card from your graveyard to the battlefield.'), 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame(36, $this->life(0));
        $this->casts($this->inHand('Create a 1/1 white Cat creature token.'));
        $this->settle();
        $this->assertSame(36, $this->life(0));
    }

    public function testFromYourGraveyard(): void
    {
        $vessel = $this->made(0, 'Creature — Human', 'When this creature enters, if it entered from your graveyard or you cast it from your graveyard, exile it. If you do, create a 5/5 black Demon creature token with flying.', ['power' => '1', 'toughness' => '1', 'manaCost' => '{1}'], GameObject::HAND);
        $this->casts($vessel);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($vessel));
        $this->casts($this->inHand('Destroy target creature.'), 0, ["o:{$vessel}"]);
        $this->casts($this->inHand('Return target creature card from your graveyard to the battlefield.'), 0, ["o:{$vessel}"]);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($vessel));
        $this->assertCount(1, $this->tokens());
    }

    public function testTheSecondSpell(): void
    {
        $text = 'When this creature enters, if it was the second spell you cast this turn, you gain 2 life.';
        foreach ([20, 22, 22] as $life) {
            $this->casts($this->inHand($text, '{1}', 'Creature — Cleric', ['power' => '1', 'toughness' => '1']));
            $this->settle();
            $this->assertSame($life, $this->life(0));
        }
    }

    public function testTheFirstKickedSpellCostsLess(): void
    {
        $this->creature(0, 'The first kicked spell you cast each turn costs {1} less to cast.');
        $text = "Kicker {2}\nYou gain 1 life.";
        foreach ([['', 9], ['kick', 7], ['kick', 4]] as [$how, $left]) {
            $this->casts($this->inHand($text), how: $how);
            $this->assertSame($left, $this->untapped());
        }
    }

    public function testChoosingMoreWhenKicked(): void
    {
        $text = "Kicker {2}\nChoose one. If this spell was kicked, choose any number instead.\n• You gain 3 life.\n• Target player loses 1 life.\n• Create a 1/1 white Cat creature token.";
        $card = $this->inHand($text);
        $this->assertSame(['m0', 'm1', 'm2'], array_values(array_filter($this->ways($card), fn (string $how) => ! str_contains($how, 'kick'))));
        $this->assertContains('m0+1+2,kick', $this->ways($card));
        $this->casts($card, 0, ['p:1'], 'm0+1+2,kick');
        $this->assertSame([23, 19, 1], [$this->life(0), $this->life(1), count($this->tokens())]);
        $this->expectException(GameException::class);
        $this->game->cast(0, $this->inHand($text), 0, [], 'm0+2');
    }

    public function testChoosingMoreWithAWizard(): void
    {
        $text = "Choose one. If you control a Wizard as you cast this spell, you may choose two instead.\n• You gain 3 life.\n• Create a 1/1 white Cat creature token.\n• Draw a card.";
        $card = $this->inHand($text);
        $this->assertSame(['m0', 'm1', 'm2'], $this->ways($card));
        $this->creature(0, type: 'Wizard');
        $this->assertSame(['m0', 'm1', 'm2', 'm0+1', 'm0+2', 'm1+2'], $this->ways($card));
        $this->casts($card, how: 'm0+1');
        $this->assertSame([23, 1], [$this->life(0), count($this->tokens())]);
    }

    public function testAnAbilityWithMoreModes(): void
    {
        $text = "When this creature enters, choose one. If you control an artifact, choose both instead.\n• You gain 3 life.\n• Create a 1/1 white Cat creature token.";
        $this->casts($this->inHand($text, '{1}', 'Creature — Titan', ['power' => '1', 'toughness' => '1']));
        $this->game->chooseMode(0, 0);
        $this->settle();
        $this->assertSame([23, 0], [$this->life(0), count($this->tokens())]);
        $this->made(0, 'Artifact');
        $this->casts($this->inHand($text, '{1}', 'Creature — Titan', ['power' => '1', 'toughness' => '1']));
        // Both is all there is to choose now.
        $this->settle();
        $this->assertSame([26, 1], [$this->life(0), count($this->tokens())]);
    }

    public function testEveryoneBlocksIt(): void
    {
        $lured = $this->creature(0, '', 1, 1);
        $other = $this->creature(0, '', 1, 1);
        [$one, $two] = [$this->creature(1), $this->creature(1)];
        $this->casts($this->inHand('All creatures able to block target creature this turn do so.'), 0, ["o:{$lured}"]);
        $this->assertTrue($this->has($lured, 'all creatures able to block it do so'));
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$lured, $other]);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$one => $lured, $two => $lured]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([GameObject::GRAVEYARD, 19], [$this->zone($lured), $this->life(1)]);
    }

    public function testCardsWithAKeywordAbility(): void
    {
        $text = 'Return target card with a cycling ability from your graveyard to your hand.';
        [$with, $without] = [$this->made(0, 'Sorcery', "Draw a card.\nCycling {2}", [], GameObject::GRAVEYARD), $this->made(0, 'Sorcery', 'Draw a card.', [], GameObject::GRAVEYARD)];
        $this->casts($this->inHand($text), 0, ["o:{$with}"]);
        $this->assertSame(GameObject::HAND, $this->zone($with));
        $this->expectException(GameException::class);
        $this->game->cast(0, $this->inHand($text), 0, ["o:{$without}"]);
    }

    public function testAllButSomeKinds(): void
    {
        $kept = [$this->creature(0, type: 'Merfolk'), $this->creature(1, type: 'Kraken'), $this->creature(1, 'Changeling')];
        $gone = [$this->creature(0), $this->creature(1)];
        $this->casts($this->inHand("Return all creatures to their owners' hands except for Merfolk, Krakens, and Serpents."));
        $this->assertSame(array_fill(0, 3, GameObject::BATTLEFIELD), array_map($this->zone(...), $kept));
        $this->assertSame(array_fill(0, 2, GameObject::HAND), array_map($this->zone(...), $gone));
    }
}
