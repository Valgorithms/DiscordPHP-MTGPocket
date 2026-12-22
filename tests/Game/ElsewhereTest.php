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
 * What goes elsewhere instead of dying, or of going to a graveyard.
 *
 * @covers \MTGPocket\Game\ElsewhereText
 * @covers \MTGPocket\Game\Elsewhere
 */
final class ElsewhereTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->passUntil(Step::PrecombatMain);
    }

    private function creature(int $seat, string $text = '', int $power = 2, int $toughness = 2, string $type = 'Creature — Bear', array $more = []): int
    {
        $id = $this->made($seat, $type, $text, $more + ['power' => (string) $power, 'toughness' => (string) $toughness]);
        $this->game->objects[$id]->sick = false;

        return $id;
    }

    /** Has a player cast a free spell and lets it resolve. */
    private function does(string $text, array $targets = [], int $seat = 0, string $type = 'Instant'): int
    {
        $spell = $this->made($seat, $type, $text, [], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $spell, 0, $targets);
        $this->settle();

        return $spell;
    }

    private function destroy(int ...$ids): void
    {
        foreach ($ids as $id) {
            $this->does('Destroy target permanent.', ["o:{$id}"]);
        }
    }

    /** @return string[] */
    private function zones(int ...$ids): array
    {
        return array_map($this->zone(...), $ids);
    }

    /** @return string[] */
    private function names(int $seat): array
    {
        return array_values(array_map(fn (int $id) => $this->game->objects[$id]->name(), array_filter($this->game->battlefield, fn (int $id) => $this->game->objects[$id]->controller === $seat)));
    }

    /**
     * @dataProvider rules
     *
     * @param string[] $goes Where they end up: mine, an opponent's, and an opponent's token's trace on the battlefield is none.
     */
    public function testWhoDies(string $rule, array $goes): void
    {
        [$mine, $theirs] = [$this->creature(0), $this->creature(1)];
        $rock = $this->made(1, 'Artifact');
        $this->made(0, 'Enchantment', $rule);
        $this->restore();
        $this->destroy($mine, $theirs, $rock);
        $this->assertSame($goes, $this->zones($mine, $theirs, $rock));
    }

    public static function rules(): array
    {
        [$exile, $grave] = [GameObject::EXILE, GameObject::GRAVEYARD];

        return [
            'an opponent controls' => ['If a creature an opponent controls would die, exile it instead.', [$grave, $exile, $grave]],
            'you control' => ['If a Bear you control would die, exile it instead.', [$exile, $grave, $grave]],
            'anyone' => ['If a nontoken creature would die, exile that card instead.', [$exile, $exile, $grave]],
            'any permanent' => ['If a permanent would be put into a graveyard, exile it instead.', [$exile, $exile, $exile]],
            'an opponent\'s graveyard' => ["If a card would be put into an opponent's graveyard from anywhere, exile it instead.", [$grave, $exile, $exile]],
            'your graveyard' => ['If a card or token would be put into your graveyard from anywhere, exile it instead.', [$exile, $grave, $grave]],
            'of a color' => ['If a black or red permanent, spell, or card not on the battlefield would be put into a graveyard, exile it instead.', [$grave, $grave, $grave]],
            'to a hand' => ['If a creature you control would die, return it to its owner\'s hand instead.', [GameObject::HAND, $grave, $grave]],
        ];
    }

    public function testItself(): void
    {
        $top = $this->creature(0, 'If CARDNAME would die, put it on top of its owner\'s library instead.');
        $bottom = $this->creature(0, 'If CARDNAME would die, put it on the bottom of its owner\'s library instead.');
        $exiled = $this->creature(0, 'If CARDNAME would die, exile it instead.');
        $other = $this->creature(0);
        $this->destroy($top, $bottom, $exiled, $other);
        $library = $this->game->players[0]->library;
        $this->assertSame([$top, $bottom], [end($library), $library[0]]);
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD], $this->zones($exiled, $other));
    }

    public function testItDoesNotDie(): void
    {
        $this->made(1, 'Enchantment', 'Whenever a creature dies, you gain 3 life.');
        $bear = $this->creature(1);
        $this->destroy($bear);
        $this->assertSame(23, $this->life(1));
        $bear = $this->creature(1);
        $this->made(0, 'Enchantment', 'If a creature an opponent controls would die, exile it instead.');
        $this->destroy($bear);
        $this->assertSame([23, GameObject::EXILE], [$this->life(1), $this->zone($bear)]);
    }

    public function testAllAtOnce(): void
    {
        $bear = $this->creature(1);
        $keeper = $this->creature(0, 'If a creature an opponent controls would die, exile it instead.');
        $this->does('Destroy all creatures.');
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD], $this->zones($bear, $keeper), 'It leaves with them.');
        $bear = $this->creature(1);
        $keeper = $this->creature(0, 'If a creature an opponent controls would die, exile it instead.');
        $this->does('All creatures get -3/-3 until end of turn.');
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD], $this->zones($bear, $keeper));
    }

    public function testCardsFromAnywhere(): void
    {
        $void = $this->made(0, 'Enchantment', "If a card would be put into an opponent's graveyard from anywhere, instead exile it with a void counter on it.");
        $before = $this->game->exile;
        $this->does('Target player mills two cards.', ['p:1']);
        $exiled = array_values(array_diff($this->game->exile, $before));
        $this->assertSame([[], 2], [$this->game->players[1]->graveyard, count($exiled)]);
        $card = $exiled[0];
        $this->assertSame([1, $void], [$this->game->objects[$card]->counter('void'), $this->game->objects[$card]->exiledWith['id']]);
        $spell = $this->does('You gain 1 life.', [], 1);
        $this->assertSame([21, GameObject::EXILE], [$this->life(1), $this->zone($spell)]);
        $mine = $this->does('You gain 1 life.');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($mine));
    }

    public function testOnlyInstantsAndSorceries(): void
    {
        $this->made(0, 'Creature — Soldier', 'If an instant or sorcery card would be put into a graveyard from anywhere, exile it instead.');
        [$spell, $bear] = [$this->does('You gain 1 life.', [], 1), $this->creature(1)];
        $this->assertSame(GameObject::EXILE, $this->zone($spell));
        $this->destroy($bear);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($bear));
    }

    public function testTwoRulesInOne(): void
    {
        $this->made(0, 'Creature — Human', "If a nontoken creature an opponent owns would die or a creature card not on the battlefield would be put into an opponent's graveyard, exile that card instead.");
        $bear = $this->creature(1);
        $card = $this->made(1, 'Creature — Ox', '', [], GameObject::LIBRARY);
        $rock = $this->made(1, 'Artifact', '', [], GameObject::LIBRARY);
        $this->destroy($bear);
        $this->does('Target player mills two cards.', ['p:1']);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::GRAVEYARD], $this->zones($bear, $card, $rock));
    }

    public function testWhatFollows(): void
    {
        $slime = $this->creature(0, "If a creature an opponent controls would die, instead exile it and put a number of +1/+1 counters equal to that creature's power on CARDNAME.");
        $big = $this->creature(1, '', 4, 4);
        $mine = $this->creature(0);
        $this->destroy($mine, $big);
        $this->assertSame([4, GameObject::EXILE], [$this->game->objects[$slime]->counter('+1/+1'), $this->zone($big)]);

        $this->made(0, 'Enchantment', 'If a nontoken creature you control would die, instead exile that card and create a 2/2 black Zombie creature token.');
        $mine = $this->creature(0);
        $this->destroy($mine);
        $this->assertSame([GameObject::EXILE, 1], [$this->zone($mine), count(array_keys($this->names(0), 'Zombie Token', true))]);
        // The token is not a nontoken creature.
        $token = array_values(array_filter($this->game->battlefield, fn (int $id) => $this->game->objects[$id]->name() === 'Zombie Token'))[0];
        $this->destroy($token);
        $this->assertNotContains('Zombie Token', $this->names(0));
    }

    public function testWhenYouDo(): void
    {
        $this->creature(0, 'If a creature an opponent controls would die, exile it instead. When you do, create a 2/2 green Wolf creature token.');
        $bear = $this->creature(1);
        $kill = $this->made(0, 'Instant', 'Destroy target permanent.', [], GameObject::HAND);
        $this->game->cast(0, $kill, 0, ["o:{$bear}"]);
        $this->resolveOne();
        $this->assertSame([GameObject::EXILE, false, 1], [$this->zone($bear), in_array('Wolf Token', $this->names(0), true), count($this->game->stack)], 'An ability of its own.');
        $this->settle();
        $this->assertContains('Wolf Token', $this->names(0));
    }

    public function testDealtDamageByIt(): void
    {
        $archer = $this->creature(0, "{T}: CARDNAME deals 1 damage to target creature.\nIf a creature dealt damage by CARDNAME this turn would die, exile it instead.");
        [$hit, $not] = [$this->creature(1), $this->creature(1)];
        $this->game->activate(0, $archer, 0, ["o:{$hit}"]);
        $this->settle();
        $this->destroy($hit, $not);
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD], $this->zones($hit, $not));
    }

    public function testThisTurnOnly(): void
    {
        [$dies, $lives] = [$this->creature(1), $this->creature(1, '', 5, 5)];
        $this->does('All creatures get -2/-2 until end of turn. If a creature would die this turn, exile it instead.');
        $this->assertSame([GameObject::EXILE, GameObject::BATTLEFIELD], $this->zones($dies, $lives));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->game->priority = 0;
        $this->destroy($lives);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($lives));
    }

    public function testATurnInTheGraveyard(): void
    {
        $gain = $this->made(0, 'Instant', 'You gain 3 life.', [], GameObject::GRAVEYARD);
        $land = $this->made(0, 'Basic Land — Forest', '', [], GameObject::GRAVEYARD);
        $will = $this->does("Until end of turn, you may play lands and cast spells from your graveyard.\nIf a card would be put into your graveyard from anywhere this turn, exile that card instead.", [], 0, 'Sorcery');
        $this->assertSame(GameObject::EXILE, $this->zone($will));
        $ways = array_column($this->game->plays(0), 'how', 'id');
        $this->assertArrayHasKey($gain, $ways);
        $this->game->playLand(0, $land);
        $this->game->cast(0, $gain, 0, [], $ways[$gain]);
        $this->settle();
        $this->assertSame([23, GameObject::EXILE, GameObject::BATTLEFIELD], [$this->life(0), ...$this->zones($gain, $land)]);
    }

    public function testAfterAFight(): void
    {
        [$mine, $theirs, $other] = [$this->creature(0, '', 3, 3), $this->creature(1), $this->creature(1)];
        $this->does("Target creature you control fights target creature you don't control. If the creature you don't control would die this turn, exile it instead.", ["o:{$mine}", "o:{$theirs}"]);
        $this->destroy($mine, $other);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::EXILE, GameObject::GRAVEYARD], $this->zones($mine, $theirs, $other));
    }

    public function testAnyTargetThatIsACreature(): void
    {
        $text = "CARDNAME deals 3 damage to any target. If it's a creature, it can't be regenerated this turn, and if it would die this turn, exile it instead.";
        $troll = $this->creature(1, '{0}: Regenerate CARDNAME.');
        $this->game->priority = 1;
        $this->game->activate(1, $troll, 0);
        $this->settle();
        $walker = $this->made(1, 'Planeswalker — Test', "[+1]: You gain 1 life.", ['loyalty' => '3']);
        $this->does($text, ["o:{$troll}"]);
        $this->does($text, ["o:{$walker}"]);
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD], $this->zones($troll, $walker));
    }

    public function testReturnedWithTheAbility(): void
    {
        $bear = $this->made(0, 'Creature — Bear', '', [], GameObject::GRAVEYARD);
        $this->does('Return target creature card from your graveyard to the battlefield. It gains "If CARDNAME would die, exile it instead."', ["o:{$bear}"], 0, 'Sorcery');
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->destroy($bear);
        $this->assertSame(GameObject::EXILE, $this->zone($bear));
    }

    public function testOnceEachTurn(): void
    {
        $gains = [$this->made(0, 'Instant', 'You gain 3 life.', [], GameObject::GRAVEYARD), $this->made(0, 'Instant', 'You gain 3 life.', [], GameObject::GRAVEYARD)];
        $this->made(0, 'Creature — Wizard', 'Whenever one or more opponents lose life, you may cast target instant or sorcery card from your graveyard. If that spell would be put into your graveyard, exile it instead. Do this only once each turn.');
        foreach ([0, 1] as $i) {
            $this->does('Target player loses 1 life.', ['p:1']);
            if ($this->game->triggerAwaitingTargets() !== null) {
                $this->game->chooseTriggerTargets(0, ["o:{$gains[$i]}"]);
                $this->resolveOne();
                $ways = array_values(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $gains[$i]));
                $this->assertCount($i === 0 ? 1 : 0, $ways);
                if ($ways !== []) {
                    $this->game->cast(0, $gains[$i], 0, [], $ways[0]['how']);
                }
                $this->settle();
            }
        }
        $this->assertSame([23, GameObject::EXILE, GameObject::GRAVEYARD], [$this->life(0), ...$this->zones(...$gains)]);
    }

    public function testNotRead(): void
    {
        foreach (['If a creature would smile, exile it instead.', 'If a creature would die, exile it.', 'If a creature would die, exile it and you may draw a card instead.'] as $text) {
            $this->assertNotSame([], (new \MTGPocket\Game\CardDefinition(['name' => 'Odd', 'type' => 'Enchantment', 'text' => $text, 'manaCost' => '{0}']))->unsupported, $text);
        }
    }
}
