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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Creatures that block another or are blocked by it, what leaves combat, and
 * what is done to two things by one verb.
 *
 * @covers \MTGPocket\Game\CombatText
 * @covers \MTGPocket\Game\FightText
 * @covers \MTGPocket\Game\Combat
 * @covers \MTGPocket\Game\CompoundText
 */
final class BlockingRelationsTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->lands(0, 'Forest', 6);
    }

    private function creature(int $seat, int $power, int $toughness, string $text = '', string $type = 'Creature — Elf'): int
    {
        return $this->made($seat, $type, $text, ['power' => (string) $power, 'toughness' => (string) $toughness]);
    }

    /** @param array<int, int> $blocks */
    private function combat(array $attackers, array $blocks): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $attackers);
        $this->settle();
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, $blocks);
        $this->restore();
    }

    private function cast(string $text, array $targets = []): void
    {
        $card = $this->made(0, 'Instant', $text, zone: GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $card, 0, array_map(fn (int $id) => "o:{$id}", $targets));
        $this->settle();
    }

    private function use(int $id, int ...$targets): void
    {
        $this->game->priority = 0;
        $this->game->activate(0, $id, 0, array_map(fn (int $target) => "o:{$target}", $targets));
        $this->settle();
    }

    private function options(int $id): array
    {
        return $this->game->targetOptions(0, $this->game->objects[$id]->definition()->activated[0]['effects'][0]['target'], null, $id);
    }

    private function size(int $id): array
    {
        return [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
    }

    /** `{0}: CARDNAME deals 1 damage to target creature blocking it.` */
    public function testATargetThatBlocksIt(): void
    {
        $archer = $this->creature(0, 1, 5, '{0}: CARDNAME deals 1 damage to target creature blocking it.');
        [$other, $blocker, $another] = [$this->creature(0, 1, 5), $this->creature(1, 0, 3), $this->creature(1, 0, 3)];
        $this->assertSame([], $this->options($archer));
        $this->combat([$archer, $other], [$blocker => $archer, $another => $other]);

        $this->assertSame(["o:{$blocker}"], $this->options($archer));
        $this->use($archer, $blocker);
        $this->assertSame(1, $this->game->objects[$blocker]->damage);
    }

    /** `Whenever CARDNAME becomes blocked, each creature blocking it gets -1/-1`, and `+1/+1 for each creature blocking it`. */
    public function testEachCreatureThatBlocksIt(): void
    {
        $scoundrel = $this->creature(0, 1, 1, "Whenever CARDNAME becomes blocked, each creature blocking it gets -1/-1 until end of turn.\nWhenever CARDNAME becomes blocked, it gets +1/+1 until end of turn for each creature blocking it.");
        $blockers = [$this->creature(1, 3, 3), $this->creature(1, 3, 3)];
        $idle = $this->creature(1, 3, 3);
        $this->combat([$scoundrel], array_fill_keys($blockers, $scoundrel));
        $this->settle();

        $this->assertSame([[2, 2], [2, 2], [3, 3]], array_map($this->size(...), [...$blockers, $idle]));
        $this->assertSame([3, 3], $this->size($scoundrel));
    }

    /** `Whenever another Goblin you control becomes blocked, sacrifice it. If you do, it deals 4 damage to each creature blocking it.`: also once it has left. */
    public function testWhatBlockedOneThatHasLeft(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a Goblin you control becomes blocked, sacrifice it. If you do, it deals 4 damage to each creature blocking it.');
        $goblin = $this->creature(0, 1, 1, '', 'Creature — Goblin');
        [$blocker, $idle] = [$this->creature(1, 1, 6), $this->creature(1, 1, 6)];
        $this->combat([$goblin], [$blocker => $goblin]);
        $this->settle();

        $this->assertSame(GameObject::GRAVEYARD, $this->zone($goblin));
        $this->assertSame([4, 0], [$this->game->objects[$blocker]->damage, $this->game->objects[$idle]->damage]);
    }

    /** `Creatures blocking or blocked by CARDNAME have lifelink.`, for as long as they do. */
    public function testWhatFacesItHasAnAbility(): void
    {
        $beast = $this->creature(0, 6, 6, 'Creatures blocking or blocked by CARDNAME have lifelink.');
        $blocker = $this->creature(1, 2, 2);
        $has = fn (): bool => $this->game->hasKeyword($this->game->objects[$blocker], 'lifelink');
        $this->assertFalse($has());
        $this->combat([$beast], [$blocker => $beast]);
        $this->assertTrue($has());
        $this->passUntil(Step::End);

        $this->assertSame(22, $this->life(1));
    }

    /** `Destroy target blocking creature. Creatures that were blocked by that creature this combat gain trample until end of turn.` */
    public function testWhatWasBlockedByATarget(): void
    {
        [$rider, $other] = [$this->creature(0, 4, 4), $this->creature(0, 2, 2)];
        [$blocker, $second] = [$this->creature(1, 1, 3), $this->creature(1, 1, 3)];
        $this->combat([$rider, $other], [$blocker => $rider, $second => $other]);
        $this->cast('Destroy target blocking creature. Creatures that were blocked by that creature this combat gain trample until end of turn.', [$blocker]);

        $this->assertSame([true, false], array_map(fn (int $id) => $this->game->hasKeyword($this->game->objects[$id], 'trample'), [$rider, $other]));
    }

    /** `Another target creature blocks it this turn if able.`: the one before, not the card. */
    public function testATargetBlocksAnother(): void
    {
        [$mine, $theirs] = [$this->creature(0, 3, 3), $this->creature(1, 1, 1)];
        $this->cast('Target creature you control gets +2/+2 until end of turn. Another target creature blocks it this turn if able.', [$mine, $theirs]);
        $this->combat([$mine], []);

        $this->assertSame([$theirs => $mine], $this->game->blockers);
    }

    /** `Untap target attacking creature and remove it from combat.`: it neither deals nor is dealt combat damage. */
    public function testWhatIsRemovedFromCombat(): void
    {
        $mine = $this->creature(0, 3, 3);
        $theirs = $this->creature(1, 5, 5);
        $this->combat([$mine], [$theirs => $mine]);
        $this->cast('Untap target attacking creature and remove it from combat.', [$mine]);
        $this->assertSame([[], []], [$this->game->attackers, $this->game->blockers]);
        $this->passUntil(Step::End);

        $this->assertSame([GameObject::BATTLEFIELD, false, 20], [$this->zone($mine), $this->game->objects[$mine]->tapped, $this->life(1)]);
    }

    /** `you may untap CARDNAME and remove it from combat`: one choice, about both. */
    public function testBothAreOneChoice(): void
    {
        $cavalier = $this->creature(0, 2, 2, 'Whenever CARDNAME becomes blocked, you may untap CARDNAME and remove it from combat.');
        $theirs = $this->creature(1, 5, 5);
        $this->combat([$cavalier], [$theirs => $cavalier]);
        $this->resolveOne();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'decline');
        $this->assertSame([$theirs => $cavalier], $this->game->blockers);
        $this->passUntil(Step::End);

        $this->assertSame(GameObject::GRAVEYARD, $this->zone($cavalier));
    }

    /** `{0}: Exile CARDNAME and target permanent.` */
    public function testTheSameIsDoneToBoth(): void
    {
        $mage = $this->creature(0, 1, 1, '{0}: Exile CARDNAME and target permanent.');
        $theirs = $this->creature(1, 1, 1);
        $this->use($mage, $theirs);

        $this->assertSame([GameObject::EXILE, GameObject::EXILE], [$this->zone($mage), $this->zone($theirs)]);
    }
}
