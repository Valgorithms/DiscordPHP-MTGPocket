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
 * Damage and counters that a player divides among targets.
 *
 * @covers \MTGPocket\Game\DivideText
 * @covers \MTGPocket\Game\Dividing
 */
final class DivideTextTest extends GameTestCase
{
    private const string FIVE = 'CARDNAME deals 5 damage divided as you choose among any number of targets.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Puts a spell on the stack, aimed at these and at nothing else. */
    private function casts(string $text, array $targets, int $x = 0, array $more = []): int
    {
        if ($x > 0) {
            $this->lands(0, 'Forest', $x);
            $more += ['manaCost' => '{X}'];
        }
        $id = $this->made(0, 'Instant', $text, $more, GameObject::HAND);
        $kinds = Game::castTargetKinds($this->game->objects[$id]->definition(), Game::castOptions(''), $this->game, $x);
        $this->game->priority = 0;
        $this->game->cast(0, $id, $x, array_pad($this->aims($targets), count($kinds), '-'));
        $this->restore();

        return $id;
    }

    /** @return string[] */
    private function aims(array $targets): array
    {
        return array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets);
    }

    private function wall(int $seat = 1, int $toughness = 9): int
    {
        return $this->made($seat, 'Creature', '', ['toughness' => (string) $toughness]);
    }

    private function gives(int $share): void
    {
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], (string) $share);
        $this->restore();
    }

    /** @return int[] */
    private function damage(int ...$ids): array
    {
        return array_map(fn (int $id) => $this->game->objects[$id]->damage, $ids);
    }

    /** @return int[] */
    private function counters(int ...$ids): array
    {
        return array_map(fn (int $id) => $this->game->objects[$id]->counter('+1/+1'), $ids);
    }

    /** @dataProvider wordings */
    public function testWordingsAreReadWhole(string $type, string $text, int $targets, int $needed): void
    {
        $card = new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{X}', 'power' => '1', 'toughness' => '1']);
        $this->assertSame([], $card->unsupported, $text);
        $aimed = array_column(array_filter($card->effects ?: $card->triggered[0]['effects'], fn (array $effect) => $effect['type'] === 'divided'), 'target');
        $this->assertSame([$targets, $needed], [count($aimed), count(array_filter($aimed, fn (string $kind) => $kind[0] !== '?'))], $text);
    }

    public static function wordings(): array
    {
        return [
            ['Sorcery', 'CARDNAME deals 2 damage divided as you choose among one or two targets.', 2, 1],
            ['Sorcery', 'CARDNAME deals 3 damage divided as you choose among one, two, or three target creatures with flying.', 3, 1],
            ['Sorcery', 'CARDNAME deals 3 damage divided as you choose among one, two, or three target white and/or blue creatures.', 3, 1],
            ['Sorcery', 'CARDNAME deals 4 damage divided as you choose among any number of target creatures and/or planeswalkers.', 4, 0],
            ['Sorcery', 'CARDNAME deals X damage divided as you choose among any number of target attacking creatures.', 6, 0],
            ['Sorcery', 'CARDNAME deals X damage divided evenly, rounded down, among any number of targets.', 6, 0],
            ['Sorcery', 'Distribute three stun counters among up to two target creatures.', 2, 0],
            ['Creature', 'When this creature enters, distribute three +1/+1 counters among one, two, or three target creatures you control.', 3, 1],
            ['Creature', 'When this creature dies, you may distribute five +1/+1 counters among any number of target creatures.', 5, 0],
        ];
    }

    public function testWhatIsNotUnderstoodIsLeftUnread(): void
    {
        foreach ([
            'CARDNAME deals 3 damage divided as an opponent chooses among any number of targets.',
            'CARDNAME deals 3 damage divided as you choose among several targets.',
            'CARDNAME deals 3 damage divided as you choose among any number of target friends.',
            'You may sacrifice a creature. If you do, CARDNAME deals 4 damage divided as you choose among any number of targets.',
        ] as $text) {
            $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Sorcery', 'text' => $text, 'manaCost' => '{1}']))->unsupported, $text);
        }
    }

    public function testDamageIsDividedAsThePlayerChooses(): void
    {
        [$first, $second] = [$this->wall(), $this->wall()];
        $this->casts(self::FIVE, [$first, $second, 'p:1']);
        $choice = $this->game->choiceAwaiting();
        // At least 1 is left for each of the others.
        $this->assertSame(['word', 'share', 0, ['1', '2', '3']], [$choice['type'], $choice['why'], $choice['seat'], $choice['options']]);
        $this->assertNull($this->game->decision(1));
        foreach ([[1, $choice['id'], '1'], [0, $choice['id'] + 1, '1'], [0, $choice['id'], '0'], [0, $choice['id'], '4'], [0, $choice['id'], 'x']] as $wrong) {
            try {
                $this->game->chooseWord(...$wrong);
                $this->fail('Not an answer: '.json_encode($wrong));
            } catch (GameException) {
                $this->assertSame($choice, $this->game->choiceAwaiting());
            }
        }
        $this->gives(3);
        $this->assertSame(['1'], array_slice($this->game->choiceAwaiting()['options'] ?? ['1'], 0, 1));
        // 2 are left for two targets: 1 each, and nothing to choose.
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([3, 1, 1], $this->game->stack[0]['shares']);
        $this->settle();
        $this->assertSame([[3, 1], 19], [$this->damage($first, $second), $this->life(1)]);
    }

    public function testNothingIsAskedForOneTarget(): void
    {
        $this->casts(self::FIVE, ['p:1']);
        $this->assertNull($this->game->choiceAwaiting());
        $this->settle();
        $this->assertSame(15, $this->life(1));
        $this->casts(self::FIVE, []);
        $this->settle();
        $this->assertSame(15, $this->life(1));
    }

    /** What an illegal target would have got is lost (rule 608.2b). */
    public function testTheShareOfATargetThatIsGoneIsLost(): void
    {
        [$first, $second] = [$this->wall(), $this->wall()];
        $this->casts(self::FIVE, [$first, $second]);
        $this->gives(4);
        (new \ReflectionMethod(Game::class, 'moveTo'))->invoke($this->game, $this->game->objects[$first], GameObject::HAND);
        $this->settle();
        $this->assertSame([1], $this->damage($second));
    }

    public function testXIsDividedAmongNoMoreThanX(): void
    {
        $walls = [$this->wall(), $this->wall(), $this->wall()];
        $text = 'CARDNAME deals X damage divided as you choose among any number of target creatures.';
        $card = new CardDefinition(['name' => 'Reader', 'type' => 'Sorcery', 'text' => $text, 'manaCost' => '{X}']);
        $this->assertSame([0, 2, 6], array_map(fn (int $x) => count(Game::castTargetKinds($card, Game::castOptions(''), $this->game, $x)), [0, 2, 9]));
        $this->casts($text, array_slice($walls, 0, 2), 4);
        $this->gives(1);
        $this->settle();
        $this->assertSame([1, 3, 0], $this->damage(...$walls));
    }

    public function testAsManyTargetsAsX(): void
    {
        $walls = [$this->wall(), $this->wall()];
        $this->casts('CARDNAME deals 8 damage divided as you choose among X target creatures and/or planeswalkers.', $walls, 2);
        $this->gives(5);
        $this->settle();
        $this->assertSame([5, 3], $this->damage(...$walls));
    }

    public function testEvenlyRoundedDown(): void
    {
        $walls = [$this->wall(), $this->wall()];
        $this->casts('CARDNAME deals X damage divided evenly, rounded down, among any number of targets.', [...$walls, 'p:1'], 5);
        $this->assertNull($this->game->choiceAwaiting());
        $this->settle();
        $this->assertSame([[1, 1], 19], [$this->damage(...$walls), $this->life(1)]);
    }

    /** The number is counted as it is cast (rule 601.2d), whatever it is later. */
    public function testWhatIsCountedIsCountedAsItIsCast(): void
    {
        $mine = [$this->wall(0), $this->wall(0)];
        $this->made(0, 'Creature', '', [], GameObject::GRAVEYARD);
        $dead = [$this->made(0, 'Creature', '', [], GameObject::GRAVEYARD), $this->made(0, 'Creature', '', [], GameObject::GRAVEYARD)];
        $this->casts('Distribute X +1/+1 counters among any number of target creatures you control, where X is the number of creature cards in your graveyard as you cast this spell.', $mine);
        $this->gives(1);
        foreach ($dead as $id) {
            (new \ReflectionMethod(Game::class, 'moveTo'))->invoke($this->game, $this->game->objects[$id], GameObject::EXILE);
        }
        $this->settle();
        $this->assertSame([1, 2], $this->counters(...$mine));
    }

    public function testATriggerDistributesCounters(): void
    {
        [$first, $second] = [$this->wall(0), $this->wall(0)];
        $id = $this->made(0, 'Creature', 'When this creature enters, distribute three +1/+1 counters among one, two, or three target creatures you control.', [], GameObject::HAND);
        $this->game->cast(0, $id);
        $this->resolveOne();
        $this->game->chooseTriggerTargets(0, ["o:{$first}", "o:{$second}", '-']);
        $this->restore();
        $this->gives(2);
        $this->settle();
        $this->assertSame([2, 1, 0], $this->counters($first, $second, $id));
    }

    public function testWhatFollowsIsAboutEachOfThem(): void
    {
        $mine = [$this->wall(0), $this->wall(0)];
        $this->casts('Distribute three +1/+1 counters among up to three target creatures. They gain vigilance until end of turn.', $mine);
        $this->gives(1);
        $this->settle();
        $this->assertSame([1, 2], $this->counters(...$mine));
        foreach ($mine as $id) {
            $this->assertTrue($this->game->hasKeyword($this->game->objects[$id], 'vigilance'));
        }
    }

    /** A copy is divided the same way (rule 707.10). */
    public function testACopyIsDividedAsTheOriginalIs(): void
    {
        $walls = [$this->wall(), $this->wall()];
        $spell = $this->casts(self::FIVE, $walls);
        $this->gives(4);
        $fork = $this->made(0, 'Instant', 'Copy target instant or sorcery spell.', [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $fork, 0, ["s:{$this->game->stack[0]['id']}"]);
        $this->settle();
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($spell));
        $this->assertSame([8, 2], $this->damage(...$walls));
    }

    public function testSavedChoices(): void
    {
        $walls = [$this->wall(), $this->wall()];
        $this->casts(self::FIVE, $walls);
        $saved = $this->saved();
        foreach ([['item' => 99], ['left' => 1], ['aim' => 'p:1'], ['options' => ['5']], ['item' => null]] as $broken) {
            try {
                Game::fromArray(['pendingChoice' => $broken + $saved['pendingChoice']] + $saved);
                $this->fail('Not a choice: '.json_encode($broken));
            } catch (GameException $e) {
                $this->assertStringContainsString('Invalid saved choice', $e->getMessage());
            }
        }
        $saved['pendingChoice'] = null;
        $saved['priority'] = 0;
        // Saved before there was a choice: it is asked for at the next chance, or what has no answer is divided evenly.
        $this->game = Game::fromArray($saved);
        $this->game->pass(0);
        $this->assertSame('share', $this->game->choiceAwaiting()['why']);
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], '4');
        $this->settle();
        $this->assertSame([4, 1], $this->damage(...$walls));
        $this->assertSame([['o:1', 3], ['o:2', 2]], (new \ReflectionMethod(Game::class, 'sharesOf'))->invoke($this->game, [[['total' => 5], 'o:1'], [['total' => 5], 'o:2'], [['total' => 5], '-']], []));
    }

    public function testThePracticeBotKillsWhatItCan(): void
    {
        [$weak, $strong] = [$this->wall(1, 2), $this->wall(1, 9)];
        $this->casts(self::FIVE, [$weak, $strong]);
        (new PracticeBot())->act($this->game, 0);
        $this->assertNull($this->game->choiceAwaiting());
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 3], [$this->zone($weak), $this->game->objects[$strong]->damage]);
    }
}
