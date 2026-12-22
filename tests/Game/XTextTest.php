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
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Tutorial\PracticeBot;

/**
 * What X is worth: what was paid for it, what a card says it is, and as many
 * targets.
 *
 * @covers \MTGPocket\Game\XText
 * @covers \MTGPocket\Game\AmountText
 * @covers \MTGPocket\Game\Quantities
 */
final class XTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a card for X mana, and resolves everything until someone must choose. */
    private function castsForX(int $x, string $type, string $text, array $targets = [], array $more = []): int
    {
        if ($x > 0) {
            $this->lands(0, 'Forest', $x);
        }
        $id = $this->made(0, $type, $text, $more + ['manaCost' => '{X}'], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $id, $x, $this->aims($targets));
        $this->settle();

        return $id;
    }

    private function casts(string $type, string $text, array $targets = [], array $more = []): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $id, 0, $this->aims($targets));
        $this->settle();

        return $id;
    }

    private function uses(int $id, int $index = 0, array $targets = []): void
    {
        $this->game->priority = 0;
        $this->game->activate(0, $id, $index, $this->aims($targets));
        $this->settle();
    }

    /** @return string[] */
    private function aims(array $targets): array
    {
        return array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets);
    }

    /** @return int[] */
    private function stats(int $id): array
    {
        return [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
    }

    /** @return GameObject[] */
    private function named(string $name): array
    {
        return array_values(array_filter($this->game->objects, fn (GameObject $o) => $o->zone === GameObject::BATTLEFIELD && str_contains($o->name(), $name)));
    }

    /** @dataProvider wordings */
    public function testWordingsAreReadWhole(string $type, string $text, string $has): void
    {
        $card = new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{X}', 'power' => '1', 'toughness' => '1']);
        $this->assertSame([], $card->unsupported, $text);
        $this->assertStringContainsString($has, str_replace('\\', '', (string) json_encode([$card->keywords, $card->anthem, $card->effects, $card->triggered, $card->activated], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $text);
    }

    public static function wordings(): array
    {
        return [
            ['Sorcery', 'You gain X plus 3 life.', '"xIs":"x + 3"'],
            ['Sorcery', 'You gain half X life, rounded up.', '"xIs":"half_up x"'],
            ['Sorcery', 'You gain half X life, rounded down.', '"xIs":"half_down x"'],
            ['Sorcery', 'CARDNAME deals twice X damage to target creature.', '"xIs":"2 * x"'],
            ['Sorcery', 'Draw a card. If X is 3 or less, you gain 2 life.', '"ifCondition":"NOT counts 4 x"'],
            ['Sorcery', 'Destroy X target artifacts and/or enchantments.', '"distinctTargets":"X"'],
            ['Creature', 'When this creature enters, up to X target creatures gain flying until end of turn, where X is your devotion to black.', '"targets":"devotion B"'],
            ['Creature', 'Firebending X, where X is this creature\'s power.', '"times":"self power"'],
            ['Creature', 'This creature has soulshift X, where X is the number of Spirits you control.', '"event":"dies"'],
            ['Creature', "Whenever this creature deals combat damage to a player, surveil X, where X is the amount of damage it dealt to that player.", '"xIs":"that_many"'],
            ['Creature', 'This creature gets +X/+0, where X is the greatest power among creature cards in your graveyard.', 'gets +1/+0 for each most power grave you {creature}'],
        ];
    }

    public function testWhatIsNotUnderstoodIsLeftUnread(): void
    {
        foreach ([
            // Half of it, and nothing says how to round.
            'You gain half X life.',
            'You gain X life, where X is the number of nice things.',
            'Destroy X target artifacts, where X is that much.',
            // The power of what it dealt with is counted at another time.
            'Target creature gets +X/+X until end of turn, where X is its power. You gain X life.',
        ] as $text) {
            $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Sorcery', 'text' => $text, 'manaCost' => '{1}']))->unsupported, $text);
        }
        // Nobody chooses X for an ability yet.
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Artifact', 'text' => '{X}: Tap X target creatures.', 'manaCost' => '{1}']))->unsupported);
    }

    public function testTheNumberPaidIsCountedWith(): void
    {
        $this->castsForX(3, 'Sorcery', 'You gain twice X life.');
        $this->assertSame(26, $this->life(0));
        $this->castsForX(3, 'Sorcery', 'You gain X plus 2 life.');
        $this->assertSame(31, $this->life(0));
        $this->castsForX(3, 'Sorcery', 'You gain half X life, rounded up.');
        $this->assertSame(33, $this->life(0));
        $this->castsForX(3, 'Sorcery', 'You gain half X life, rounded down.');
        $this->assertSame(34, $this->life(0));
        $this->castsForX(1, 'Sorcery', 'You gain twice X life and draw X plus 1 cards.');
        $this->assertSame([36, 2], [$this->life(0), count($this->game->players[0]->hand)]);
        // Never less than nothing.
        $this->castsForX(0, 'Sorcery', 'Create X minus one 1/1 white Soldier creature tokens.');
        $this->assertSame([], $this->named('Soldier'));
        $this->castsForX(3, 'Sorcery', 'Create X minus one 1/1 white Soldier creature tokens.');
        $this->assertCount(2, $this->named('Soldier'));
    }

    public function testMoreHappensWhenXIsLarge(): void
    {
        $text = 'Create X 1/1 white Soldier creature tokens. If X is 3 or more, destroy all other creatures.';
        $bear = $this->made(1, 'Creature');
        $this->castsForX(2, 'Sorcery', $text);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->castsForX(3, 'Sorcery', $text);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
        $this->assertCount(3, $this->named('Soldier'));
    }

    /** `If X is 2 or more` after `where X is …` is about that X: nothing was paid. */
    public function testXIsTheSameInTheNextSentence(): void
    {
        $text = 'You gain X life, where X is the number of artifacts you control. If X is 2 or more, draw a card.';
        $this->made(0, 'Artifact');
        $this->casts('Sorcery', $text);
        $this->assertSame([21, 0], [$this->life(0), count($this->game->players[0]->hand)]);
        $this->made(0, 'Artifact');
        $this->casts('Sorcery', $text);
        $this->assertSame([23, 1], [$this->life(0), count($this->game->players[0]->hand)]);
    }

    public function testXTargetsAreAsManyAsWerePaidFor(): void
    {
        $theirs = [$this->made(1, 'Artifact'), $this->made(1, 'Artifact'), $this->made(1, 'Artifact')];
        $this->lands(0, 'Forest', 2);
        $spell = $this->made(0, 'Sorcery', 'Destroy X target artifacts. You lose X life.', ['manaCost' => '{X}'], GameObject::HAND);
        foreach ([[], [$theirs[0]], [$theirs[0], $theirs[0]], $theirs] as $wrong) {
            try {
                $this->game->cast(0, $spell, 2, $this->aims($wrong));
                $this->fail('Two different targets: '.json_encode($wrong));
            } catch (GameException) {
                $this->assertSame(GameObject::HAND, $this->zone($spell));
            }
        }
        $this->game->cast(0, $spell, 2, $this->aims([$theirs[0], $theirs[2]]));
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), $theirs));
        $this->assertSame(18, $this->life(0));
    }

    public function testNoTargetsForNothing(): void
    {
        $theirs = $this->made(1, 'Creature');
        $this->castsForX(0, 'Sorcery', 'Tap X target creatures. Scry 1.');
        $this->assertFalse($this->game->objects[$theirs]->tapped);
        $this->assertSame('scry', $this->game->choiceAwaiting()['type'] ?? null);
    }

    public function testFewerWithUpToXAndOneThatIsGone(): void
    {
        $mine = [$this->made(0, 'Creature'), $this->made(0, 'Creature')];
        $this->lands(0, 'Forest', 3);
        $spell = $this->made(0, 'Instant', 'Put a +1/+1 counter on each of up to X target creatures you control.', ['manaCost' => '{X}'], GameObject::HAND);
        $this->game->cast(0, $spell, 3, [...$this->aims($mine), '-']);
        $this->game->addCard(0, ['name' => 'Gone', 'type' => 'Sorcery', 'text' => '', 'manaCost' => '{0}'], GameObject::HAND);
        (new \ReflectionMethod(Game::class, 'moveTo'))->invoke($this->game, $this->game->objects[$mine[0]], GameObject::HAND);
        $this->settle();
        $this->assertSame([3, 3], $this->stats($mine[1]));
        $this->assertSame(0, $this->game->objects[$mine[0]]->counter('+1/+1'));
    }

    public function testDamageIsDividedAmongThem(): void
    {
        $theirs = [$this->made(1, 'Creature', '', ['toughness' => '9']), $this->made(1, 'Creature', '', ['toughness' => '9'])];
        $this->castsForX(4, 'Sorcery', 'CARDNAME deals X plus 1 damage divided as you choose among any number of targets.', [...$theirs, '-', '-', '-']);
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], '3');
        $this->settle();
        $this->assertSame([3, 2], array_map(fn (int $id) => $this->game->objects[$id]->damage, $theirs));
    }

    public function testCardsFromOneGraveyard(): void
    {
        $mine = $this->made(0, 'Creature', '', [], GameObject::GRAVEYARD);
        $theirs = [$this->made(1, 'Creature', '', [], GameObject::GRAVEYARD), $this->made(1, 'Artifact', '', [], GameObject::GRAVEYARD)];
        $this->lands(0, 'Forest', 2);
        $spell = $this->made(0, 'Sorcery', 'Exile X target cards from a single graveyard.', ['manaCost' => '{X}'], GameObject::HAND);
        try {
            $this->game->cast(0, $spell, 2, $this->aims([$mine, $theirs[0]]));
            $this->fail('Two graveyards.');
        } catch (GameException $e) {
            $this->assertStringContainsString('single graveyard', $e->getMessage());
        }
        $this->game->cast(0, $spell, 2, $this->aims($theirs));
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::GRAVEYARD], array_map($this->zone(...), [...$theirs, $mine]));
    }

    /** What happens to each of them happens to each of them. */
    public function testEveryTargetGetsAllOfIt(): void
    {
        $theirs = [$this->made(1, 'Creature'), $this->made(1, 'Creature')];
        $this->castsForX(2, 'Sorcery', 'Exile X target creatures. Return the exiled cards to the battlefield under their owners\' control at the beginning of the next end step.', $theirs);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), $theirs));
        $this->passUntil(\MTGPocket\Game\Step::End);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), $theirs));
    }

    public function testATriggerCountsItsTargets(): void
    {
        $theirs = [$this->made(1, 'Creature'), $this->made(1, 'Creature'), $this->made(1, 'Creature')];
        $this->made(0, 'Artifact');
        $this->made(0, 'Artifact');
        $this->casts('Creature', 'When this creature enters, tap up to X target creatures, where X is the number of artifacts you control.');
        $this->assertCount(2, $this->game->triggerAwaitingTargets()['kinds']);
        $this->game->chooseTriggerTargets(0, $this->aims([$theirs[0], $theirs[2]]));
        $this->settle();
        $this->assertSame([true, false, true], array_map(fn (int $id) => $this->game->objects[$id]->tapped, $theirs));
    }

    public function testAMonsterKnowsHowMonstrousItIs(): void
    {
        $this->lands(0, 'Forest', 4);
        $hydra = $this->made(0, 'Creature', "{X}{X}: Monstrosity X.\nWhen this creature becomes monstrous, create X X/X green Hydra creature tokens.");
        $this->uses($hydra);
        $this->assertSame([4, 4], $this->stats($hydra));
        $this->assertCount(2, $tokens = $this->named('Hydra Token'));
        $this->assertSame([2, 2], $this->stats($tokens[0]->id));
    }

    public function testAnEntersAbilityKnowsWhatWasPaid(): void
    {
        $goose = $this->castsForX(3, 'Creature', "This creature enters with X +1/+1 counters on it.\nWhen this creature enters, create half X Food tokens, rounded up.");
        $this->assertSame([5, 5], $this->stats($goose));
        $this->assertCount(2, $this->named('Food'));
    }

    public function testWhatWasDoneIsCounted(): void
    {
        $this->made(1, 'Creature');
        $this->made(0, 'Artifact Creature');
        $this->made(0, 'Artifact');
        $this->casts('Sorcery', 'Destroy all creatures. Create X 1/1 colorless Borg artifact creature tokens, where X is the number of nonartifact creatures destroyed this way.');
        $this->assertCount(1, $this->named('Borg'));
        // Only what this one destroys.
        $this->casts('Sorcery', 'Destroy all creatures. Draw a card for each permanent destroyed this way.');
        $this->assertCount(1, $this->game->players[0]->hand);
        // Four Forests.
        $this->casts('Sorcery', 'Mill four cards. You gain 1 life for each land card milled this way.');
        $this->assertSame(24, $this->life(0));
        $this->casts('Sorcery', 'Mill four cards. You gain 1 life for each creature card milled this way.');
        $this->assertSame(24, $this->life(0));
        $this->casts('Sorcery', 'Destroy all creatures. You gain 5 life for each nontoken creature destroyed this way.');
        $this->assertSame(24, $this->life(0));
    }

    /** The discard is a choice, and the game is saved while it waits. */
    public function testACardThatWasDiscardedIsRemembered(): void
    {
        $dragon = $this->made(0, 'Creature', '', ['manaCost' => '{5}'], GameObject::HAND);
        $bear = $this->made(0, 'Creature', '', ['manaCost' => '{2}'], GameObject::HAND);
        $this->casts('Sorcery', 'Discard a card. You gain X life, where X is the discarded card\'s mana value.');
        $this->assertSame('discard', $this->game->choiceAwaiting()['type'] ?? $this->game->decision(0));
        $this->game->discard(0, [$dragon]);
        $this->settle();
        $this->assertSame([25, GameObject::HAND], [$this->life(0), $this->zone($bear)]);
    }

    /** The one worth the most pays when that is what counts. */
    public function testWhatPaidForItIsRemembered(): void
    {
        $dragon = $this->made(0, 'Creature — Dragon', '', ['manaCost' => '{5}', 'power' => '6', 'toughness' => '6'], GameObject::HAND);
        $this->made(0, 'Creature', '', ['manaCost' => '{2}'], GameObject::HAND);
        $theirs = $this->made(1, 'Creature', '', ['power' => '4', 'toughness' => '7']);
        $this->casts('Instant', "As an additional cost to cast this spell, reveal a creature card from your hand.\nTarget creature gets -X/-X until end of turn, where X is the revealed card's mana value.", [$theirs]);
        $this->assertSame([-1, 2], $this->stats($theirs));
        $this->assertSame(GameObject::HAND, $this->zone($dragon));
        $volrath = $this->made(0, 'Creature', "Discard a creature card: This creature gets +X/+X until end of turn, where X is the discarded card's power.");
        $this->uses($volrath);
        $this->assertSame([8, 8], $this->stats($volrath));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($dragon));
        $this->uses($volrath);
        $this->assertSame([10, 10], $this->stats($volrath));
    }

    public function testACardThatCameBackIsRemembered(): void
    {
        $dead = $this->made(0, 'Creature', '', ['power' => '1', 'toughness' => '4'], GameObject::GRAVEYARD);
        $theirs = $this->made(1, 'Creature', '', ['power' => '5', 'toughness' => '5']);
        $this->casts('Sorcery', 'Return target creature card from your graveyard to your hand. Target creature gets -X/-X until end of turn, where X is the toughness of the card returned this way.', [$dead, $theirs]);
        $this->assertSame(GameObject::HAND, $this->zone($dead));
        $this->assertSame([1, 1], $this->stats($theirs));
    }

    /** `When you do, …` resolves later, and still knows. */
    public function testWhatFollowsLaterStillKnows(): void
    {
        $small = $this->made(1, 'Creature', '', ['power' => '2', 'toughness' => '2']);
        $this->made(1, 'Creature', '', ['power' => '1', 'toughness' => '1']);
        $large = $this->made(1, 'Creature', '', ['power' => '3', 'toughness' => '3']);
        $this->casts('Creature', 'When this creature enters, amass Orcs 2. When you do, until end of turn, gain control of target creature an opponent controls with power less than or equal to the amassed Army\'s power.');
        $kind = $this->game->triggerAwaitingTargets()['kinds'][0];
        $this->assertContains("o:{$small}", $this->game->targetOptions(0, $kind));
        $this->assertNotContains("o:{$large}", $this->game->targetOptions(0, $kind));
        $this->game->chooseTriggerTargets(0, ["o:{$small}"]);
        $this->settle();
        $this->assertSame([0, 1], [$this->game->objects[$small]->controller, $this->game->objects[$large]->controller]);
    }

    public function testCreaturesThatAreAlike(): void
    {
        $this->made(0, 'Creature — Elf Warrior');
        $this->made(0, 'Creature — Goblin Warrior');
        $this->made(0, 'Creature — Goblin');
        $this->made(0, 'Creature — Shapeshifter', 'Changeling');
        $this->made(1, 'Creature — Goblin');
        $this->casts('Sorcery', 'You gain X life, where X is the greatest number of creatures you control that have a creature type in common.');
        $this->assertSame(23, $this->life(0));
    }

    public function testMoreThatIsCounted(): void
    {
        $elf = $this->made(0, 'Creature — Elf Scout', '', ['power' => '1', 'toughness' => '5']);
        $this->made(0, 'Creature — Elf Warrior');
        $this->game->objects[$elf]->addCounters('+1/+1', 2);
        $this->casts('Sorcery', 'You gain X life, where X is the number of creature types among creatures you control.');
        $this->assertSame(23, $this->life(0));
        $this->casts('Sorcery', 'You gain X life, where X is the greatest power and/or toughness among creatures you control.');
        $this->assertSame(30, $this->life(0));
        $this->casts('Sorcery', 'You gain X life, where X is the number of +1/+1 counters among creatures you control.');
        $this->assertSame(32, $this->life(0));
        $this->casts('Sorcery', 'Draw two cards. You gain X life, where X is the number of cards you\'ve drawn this turn minus one.');
        $this->assertSame(33, $this->life(0));
        $this->casts('Sorcery', 'You lose 4 life.');
        $this->casts('Sorcery', 'You gain life equal to the life you\'ve lost this turn.');
        $this->assertSame(33, $this->life(0));
        $theirs = $this->made(1, 'Creature', '', ['power' => '9', 'toughness' => '9']);
        $this->made(1, 'Sorcery', '', [], GameObject::HAND);
        $this->casts('Sorcery', 'Target creature gets -X/-X until end of turn, where X is 7 minus the number of cards in that creature\'s controller\'s hand.', [$theirs]);
        $this->assertSame([3, 3], $this->stats($theirs));
    }

    /** The mana that was spent, not what it costs. */
    public function testManaThatWasSpent(): void
    {
        $wurm = $this->made(0, 'Creature', 'Whenever you cast an instant or sorcery spell, this creature gets +X/+0 until end of turn, where X is the amount of mana spent to cast that spell.');
        $this->castsForX(3, 'Sorcery', 'You gain X life.');
        $this->assertSame([5, 2], $this->stats($wurm));
        $this->casts('Sorcery', 'You gain 1 life.');
        $this->assertSame([5, 2], $this->stats($wurm));
    }

    public function testBushidoThatCounts(): void
    {
        $lord = $this->made(1, 'Creature', 'This creature has bushido X, where X is the number of attacking creatures.');
        $attackers = [$this->made(0, 'Creature'), $this->made(0, 'Creature')];
        foreach ($attackers as $id) {
            $this->game->objects[$id]->controlledSince = 0;
        }
        $this->passUntil(\MTGPocket\Game\Step::DeclareAttackers);
        $this->game->declareAttackers(0, $attackers);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->game->declareBlockers(1, [$lord => $attackers[0]]);
        $this->settle();
        $this->assertSame([4, 4], $this->stats($lord));
    }

    public function testThePracticeBotAimsAtXTargets(): void
    {
        $theirs = [$this->made(1, 'Creature'), $this->made(1, 'Creature')];
        $this->lands(0, 'Forest', 2);
        $this->made(0, 'Sorcery', 'Destroy X target creatures.', ['manaCost' => '{X}'], GameObject::HAND);
        $bot = new PracticeBot();
        for ($i = 0; $i < 6 && $this->game->stack === []; $i++) {
            $bot->act($this->game, 0);
        }
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), $theirs));
    }

    public function testAnOldSaveStillLoads(): void
    {
        $saved = $this->saved();
        array_pop($saved['handled']);
        $this->assertSame(20, Game::fromArray($saved)->players[0]->life);
        $saved['handled'][] = [0, 1];
        $this->expectException(GameException::class);
        Game::fromArray($saved);
    }
}
