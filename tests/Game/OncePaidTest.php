<?php

declare(strict_types=1);

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * `You may pay …. When you do, …`: a trigger of its own, whose targets are
 * chosen once it is paid (rule 603.12), and single wordings of one or two cards.
 *
 * @covers \MTGPocket\Game\TextParser
 * @covers \MTGPocket\Game\TriggerText
 * @covers \MTGPocket\Game\CostText
 * @covers \MTGPocket\Game\WordingText
 */
final class OncePaidTest extends CopyTestCase
{
    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    private function says(string $option, int $seat = 0): void
    {
        $this->assertSame('optional_cost', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    private function word(string $word, int $seat = 0): void
    {
        $this->assertSame('word', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseWord($seat, $this->game->choiceAwaiting()['id'], $word);
        $this->settle();
    }

    private function uses(int $id, int $index = 0, array $targets = [], int $seat = 0): void
    {
        $this->game->activate($seat, $id, $index, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    private function attacks(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    /** @return string[] */
    private function sizes(int $seat): array
    {
        return array_map(fn (GameObject $o) => $this->game->power($o).'/'.$this->game->toughness($o), $this->tokens($seat));
    }

    /** Chooses the targets of what waits for them. */
    private function aims(int|string ...$targets): void
    {
        $this->assertNotNull($this->game->triggerAwaitingTargets());
        $this->game->chooseTriggerTargets(0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    /** Dahar Master; Labyrinth Adversary: first the payment, then the target. */
    public function testTheTargetIsChosenOnceItIsPaid(): void
    {
        $relic = $this->made(0, 'Artifact', '');
        $foe = $this->bear(1, 'Foe');
        $this->does('When CARDNAME enters, you may sacrifice another nonland permanent. When you do, CARDNAME deals 2 damage to any target.', [], 0, ['power' => '3', 'toughness' => '3'], 'Creature — Orc');
        $this->assertNull($this->game->triggerAwaitingTargets());
        $this->says('accept');
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($relic);
        }
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($relic));
        $this->aims($foe);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($foe));
    }

    /** Surtland Flinger: how strong the sacrificed one was, and what it was. */
    public function testWhatWasSacrificedIsStillKnown(): void
    {
        $text = "Haste\nWhenever CARDNAME attacks, you may sacrifice another creature. When you do, CARDNAME deals damage equal to the sacrificed creature's power to any target. If the sacrificed creature was a Giant, CARDNAME deals twice that much damage instead.";
        $flinger = $this->bear(0, 'Flinger', $text, ['power' => '0', 'toughness' => '9']);
        foreach (['Bear' => 17, 'Giant' => 11] as $type => $life) {
            $dead = $this->bear(0, "Dead{$type}", '', ['power' => '3', 'toughness' => '3'], "Creature — {$type}");
            $this->attacks($flinger);
            $this->says('accept');
            if ($this->game->choiceAwaiting() !== null) {
                $this->answer($dead);
            }
            $this->assertSame(GameObject::GRAVEYARD, $this->zone($dead));
            $this->aims('p:1');
            $this->assertSame($life, $this->life(1));
            $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        }
    }

    /** Hurska Sweet-Tooth: how much it was about is known then as well. */
    public function testWhatItWasAboutIsStillKnown(): void
    {
        $bear = $this->bear(0, 'Hurska', 'Whenever you gain life, you may pay {G}. When you do, target creature gets +X/+X until end of turn, where X is the amount of life you gained.');
        $this->bear(0, 'Other');
        $this->lands(0, 'Forest', 1);
        $this->does('You gain 4 life.');
        $this->says('accept');
        $this->aims($bear);
        $this->assertSame(6, $this->game->power($this->game->objects[$bear]));
    }

    /** With nothing to aim at it can be paid all the same, and declined. */
    public function testPaidForNothing(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you gain life, you may pay {1}. When you do, destroy target creature an opponent controls.');
        $lands = $this->lands(0, 'Forest', 1);
        $this->does('You gain 1 life.');
        $this->says('accept');
        $this->assertTrue($this->game->objects[$lands[0]]->tapped);
        $this->assertNull($this->game->triggerAwaitingTargets());
        $this->passUntil(Step::PrecombatMain, 3);
        $foe = $this->bear(1, 'Foe');
        $this->does('You gain 1 life.');
        $this->says('decline');
        $this->assertNull($this->game->triggerAwaitingTargets());
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($foe));
    }

    /** Young Necromancer: a card that was exiled as the payment can't be the target. */
    public function testThePaymentIsNoTarget(): void
    {
        $cards = [$this->bear(0, 'One', zone: GameObject::GRAVEYARD), $this->bear(0, 'Two', zone: GameObject::GRAVEYARD), $this->bear(0, 'Three', zone: GameObject::GRAVEYARD)];
        $this->does('When CARDNAME enters, you may exile two cards from your graveyard. When you do, return target creature card from your graveyard to the battlefield.', [], 0, ['power' => '2', 'toughness' => '3'], 'Creature — Zombie');
        $this->says('accept');
        for ($i = 0; $i < 3 && $this->game->choiceAwaiting() !== null; $i++) {
            $this->answer($cards[$i]);
        }
        $left = array_values(array_filter($cards, fn (int $card) => $this->zone($card) !== GameObject::EXILE));
        $this->assertCount(1, $left);
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->aims($left[0]);
        }
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($left[0]));
    }
}
