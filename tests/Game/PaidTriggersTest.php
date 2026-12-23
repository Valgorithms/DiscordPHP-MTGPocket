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

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/**
 * `Whenever …, you may pay {1}. If you do, …`: whoever has the trigger is
 * asked as it resolves, whatever it costs; nobody pays for them.
 *
 * @covers \MTGPocket\Game\TriggerText
 * @covers \MTGPocket\Game\Costs
 */
final class PaidTriggersTest extends CopyTestCase
{
    private function says(string $option): void
    {
        $this->restore();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    private function isAsked(): bool
    {
        return ($this->game->choiceAwaiting()['type'] ?? null) === 'optional_cost';
    }

    /** One that pays as another creature enters, and that creature. */
    private function enters(string $text): int
    {
        $asks = $this->made(0, 'Creature — Human', "When CARDNAME enters, {$text}", ['power' => '2', 'toughness' => '2'], GameObject::HAND);
        $this->game->cast(0, $asks);
        $this->settle();

        return $asks;
    }

    public function testManaIsOnlySpentByWhoeverSaysSo(): void
    {
        $lands = $this->lands(0, 'Forest', 2);
        $this->enters('you may pay {2}. If you do, you gain 4 life.');
        $this->assertTrue($this->isAsked());
        $this->says('decline');
        $this->assertSame([20, false], [$this->life(0), $this->game->objects[$lands[0]]->tapped]);
        $this->enters('you may pay {2}. If you do, you gain 4 life.');
        $this->says('accept');
        $this->assertSame([24, true], [$this->life(0), $this->game->objects[$lands[0]]->tapped]);
        $this->enters('you may pay {2}. If you do, you gain 4 life.');
        $this->assertFalse($this->isAsked(), 'There is nothing left to pay with.');
        $this->assertSame(24, $this->life(0));
    }

    public function testLifeIsPaidDownToTheLast(): void
    {
        $this->game->players[0]->life = 3;
        $this->enters('you may pay 3 life. If you do, create a 1/1 white Soldier creature token.');
        $this->assertTrue($this->isAsked(), 'It is up to the player, also when it is all they have.');
        $this->says('decline');
        $this->assertSame([3, 0], [$this->life(0), count($this->tokens(0))]);
        $this->game->players[0]->life = 2;
        $this->enters('you may pay 3 life. If you do, create a 1/1 white Soldier creature token.');
        $this->assertFalse($this->isAsked());
    }

    /** `you may pay any amount of life. If you do, draw that many cards.` */
    public function testAnyAmountOfLife(): void
    {
        $this->enters('you may pay any amount of life. If you do, draw that many cards.');
        $hand = count($this->game->players[0]->hand);
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], '3');
        $this->settle();
        $this->assertSame([17, $hand + 3], [$this->life(0), count($this->game->players[0]->hand)]);
    }

    /** `you may sacrifice it. If you do, …`: this very permanent, as long as it is there. */
    public function testItSacrificesItself(): void
    {
        $text = 'Whenever CARDNAME attacks, you may sacrifice it. If you do, you gain 5 life.';
        [$stays, $goes, $dies] = [$this->bear(0, 'Stays', $text), $this->bear(0, 'Goes', $text), $this->bear(0, 'Dies', $text)];
        foreach ([[3, $stays, 'decline'], [5, $goes, 'accept']] as [$turn, $attacker, $says]) {
            $this->passUntil(Step::DeclareAttackers, $turn);
            $this->game->declareAttackers(0, [$attacker]);
            $this->settle();
            $this->says($says);
        }
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, 25], [$this->zone($stays), $this->zone($goes), $this->life(0)]);
        $this->passUntil(Step::DeclareAttackers, 7);
        $this->game->declareAttackers(0, [$dies]);
        $this->does('Destroy target creature.', [$dies], type: 'Instant');
        $this->settle();
        $this->assertFalse($this->isAsked(), 'What is gone cannot be sacrificed.');
        $this->assertSame(25, $this->life(0));
    }

    /** `When CARDNAME dies, you may exile it. If you do, …` */
    public function testItIsExiledFromTheGraveyard(): void
    {
        $text = 'When CARDNAME dies, you may exile it. If you do, you gain 5 life.';
        [$one, $other, $moved] = [$this->bear(0, 'One', $text), $this->bear(0, 'Other', $text), $this->bear(0, 'Moved', $text)];
        $this->does('Destroy target creature.', [$one]);
        $this->settle();
        $this->says('decline');
        $this->assertSame([GameObject::GRAVEYARD, 20], [$this->zone($one), $this->life(0)]);
        $this->does('Destroy target creature.', [$other]);
        $this->settle();
        $this->says('accept');
        $this->assertSame([GameObject::EXILE, 25], [$this->zone($other), $this->life(0)]);
        $kill = $this->made(0, 'Instant', 'Destroy target creature.', [], GameObject::HAND);
        $back = $this->made(0, 'Instant', 'Return target creature card from your graveyard to your hand.', [], GameObject::HAND);
        $this->game->cast(0, $kill, 0, ["o:{$moved}"]);
        $this->resolveOne();
        $this->game->cast(0, $back, 0, ["o:{$moved}"]);
        $this->settle();
        $this->assertFalse($this->isAsked(), 'It has left the graveyard since.');
        $this->assertSame([GameObject::HAND, 25], [$this->zone($moved), $this->life(0)]);
    }

    /** The target is chosen with the trigger, whether it is paid for or not. */
    public function testATargetOfWhatIsPaidFor(): void
    {
        $theirs = $this->bear(1, 'Theirs');
        $food = $this->made(0, 'Artifact — Food');
        $text = 'you may sacrifice a Food. If you do, destroy target creature an opponent controls.';
        $this->enters($text);
        $this->says('decline');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($theirs), $this->zone($food)]);
        $this->enters($text);
        $this->says('accept');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($theirs), $this->zone($food)]);
    }

    /** What an older version saved on the stack paid by itself; now its player is asked. */
    public function testATriggerSavedByAnOlderVersion(): void
    {
        $elf = $this->bear(0, 'Fodder');
        $asks = $this->made(0, 'Creature — Human', 'When CARDNAME enters, you may sacrifice another creature. If you do, you gain 4 life.', ['power' => '2', 'toughness' => '2'], GameObject::HAND);
        $this->game->cast(0, $asks);
        $this->resolveOne();
        $saved = $this->saved();
        $this->assertSame('optional_cost', $saved['stack'][0]['effects'][0]['type']);
        $saved['stack'][0]['effects'] = [['type' => 'pay', 'cost' => 'sacrifice creature other', 'then' => [['type' => 'gain_life', 'amount' => 4]]]];
        $this->game = Game::fromArray($saved);
        $this->settle();
        $this->assertTrue($this->isAsked());
        $this->says('accept');
        $this->assertSame([GameObject::GRAVEYARD, 24], [$this->zone($elf), $this->life(0)]);
    }

    /** Echo, cumulative upkeep and `sacrifice it unless you pay {1}`: saying no is allowed, with the mana at hand. */
    public function testWhatIsKeptOnlyIfItIsPaidFor(): void
    {
        foreach (['Echo {1}', 'Cumulative upkeep {1}', 'At the beginning of your upkeep, sacrifice CARDNAME unless you pay {1}.'] as $at => $text) {
            $this->setUp();
            $this->lands(0, 'Forest', 2);
            [$kept, $gone] = [$this->bear(0, 'Kept', $text), $this->bear(0, 'Gone', $text)];
            $this->passUntil(Step::Upkeep, 3);
            for ($i = 0; $i < 6 && $this->game->step === Step::Upkeep; $i++) {
                $this->settle();
                if (! $this->isAsked()) {
                    break;
                }
                $this->says($this->game->choiceAwaiting()['object'] === $kept ? 'accept' : 'decline');
            }
            $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($kept), $this->zone($gone)], $text);
            $this->assertCount(1, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isLand() && $o->tapped), $text);
        }
    }

    public function testExtortIsPaidForOrNot(): void
    {
        $this->bear(0, 'Priest', 'Extort');
        $this->lands(0, 'Swamp', 1);
        foreach (['decline' => [20, 20], 'accept' => [21, 19], 'too poor' => [21, 19]] as $says => $life) {
            $this->game->cast(0, $this->made(0, 'Artifact', '', [], GameObject::HAND));
            $this->settle();
            $this->assertSame($says !== 'too poor', $this->isAsked());
            if ($this->isAsked()) {
                $this->says($says);
            }
            $this->assertSame($life, [$this->life(0), $this->life(1)], $says);
        }
    }

    /** `At the beginning of your first main phase, you may pay {R}. If you do, transform it.` */
    public function testItsPlayerDecidesWhetherItTransforms(): void
    {
        $wolf = $this->bear(0, 'Front', 'At the beginning of your first main phase, you may pay {R}. If you do, transform CARDNAME.', [
            'layout' => 'transform', 'back' => ['name' => 'Back', 'type' => 'Creature — Wolf', 'text' => '', 'power' => '4', 'toughness' => '4'],
        ]);
        $this->lands(0, 'Mountain', 1);
        foreach ([3 => 'decline', 5 => 'accept'] as $turn => $says) {
            $this->passUntil(Step::PrecombatMain, $turn);
            $this->settle();
            $this->says($says);
            $this->assertSame($says === 'accept', $this->game->objects[$wolf]->transformed);
        }
    }

    /** `Counter target spell unless its controller pays {X}.`, `… {3}. If they don't …`: who is asked is not who counters. */
    public function testACounterspellAsksForItsOwnX(): void
    {
        $this->lands(1, 'Island', 3);
        $spell = $this->made(1, 'Instant', 'You gain 3 life.', [], GameObject::HAND);
        $leak = $this->made(0, 'Instant', 'Counter target spell unless its controller pays {X}.', ['manaCost' => '{X}'], GameObject::HAND);
        $this->lands(0, 'Island', 2);
        $this->game->pass(0);
        $this->game->cast(1, $spell);
        $this->game->pass(1);
        $this->game->cast(0, $leak, 2, ["s:{$this->game->stack[0]['id']}"]);
        $this->settle();
        $this->assertSame([1, '{2}'], [$this->game->choiceAwaiting()['seat'], $this->game->choiceAwaiting()['mana']]);
        $this->game->chooseOptional(1, 'optional_cost', $this->game->choiceAwaiting()['id'], 'decline');
        $this->settle();
        $this->assertSame([20, GameObject::GRAVEYARD], [$this->life(1), $this->zone($spell)]);
    }

    /** The practice bot gives up a token or a small creature, but nothing dear. */
    public function testWhatThePracticeBotSacrifices(): void
    {
        $text = 'you may sacrifice another creature. If you do, you gain 4 life.';
        $large = $this->bear(0, 'Large');
        $this->enters($text);
        $this->assertSame([$large], array_map(fn (GameObject $o) => $o->id, $this->game->wouldSacrifice(0)));
        $this->assertTrue(PracticeBot::act($this->game, 0));
        $this->assertSame([GameObject::BATTLEFIELD, 20], [$this->zone($large), $this->life(0)]);
        $small = $this->bear(0, 'Small', '', ['power' => '1', 'toughness' => '1']);
        $this->enters($text);
        PracticeBot::act($this->game, 0);
        $this->assertSame([GameObject::GRAVEYARD, 24], [$this->zone($small), $this->life(0)]);
    }
}
