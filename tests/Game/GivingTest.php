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
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Protocol\GameCommandDispatcher;
use MTGPocket\Game\Step;
use MTGPocket\Server\PlayerMoves;
use MTGPocket\Server\PromptView;

/** What a player gives up to pay for something is theirs to choose, as a screen asks for it. */
final class GivingTest extends GameTestCase
{
    private const array PAID = [
        'Village Rites' => ['manaCost' => '{B}', 'type' => 'Instant', 'text' => "As an additional cost to cast this spell, sacrifice a creature.\nDraw two cards.", 'colors' => ['B']],
        'Thrill of Possibility' => ['manaCost' => '{1}{R}', 'type' => 'Instant', 'text' => "As an additional cost to cast this spell, discard a card.\nDraw two cards.", 'colors' => ['R']],
        'Eaten Alive' => ['manaCost' => '{B}', 'type' => 'Sorcery', 'text' => "As an additional cost to cast this spell, sacrifice a creature or pay {3}{B}.\nExile target creature or planeswalker.", 'colors' => ['B']],
        'Bone Shards' => ['manaCost' => '{B}', 'type' => 'Sorcery', 'text' => "As an additional cost to cast this spell, sacrifice a creature or discard a card.\nDestroy target creature or planeswalker.", 'colors' => ['B']],
        'Viscera Seer' => ['manaCost' => '{B}', 'type' => 'Creature — Vampire Wizard', 'power' => '1', 'toughness' => '1', 'text' => 'Sacrifice a creature: Scry 1.', 'colors' => ['B']],
        'Sky Skiff' => ['manaCost' => '{2}', 'type' => 'Artifact — Vehicle', 'power' => '2', 'toughness' => '3', 'text' => "Flying\nCrew 3", 'colors' => []],
        'Keen Sense Lite' => ['manaCost' => '{2}', 'type' => 'Artifact', 'text' => '{1}, Discard two cards: Draw three cards.', 'colors' => []],
        'Ghoul Lite' => ['manaCost' => '{1}{B}', 'type' => 'Creature — Zombie', 'power' => '2', 'toughness' => '2', 'text' => 'Whenever this creature attacks, you may sacrifice another creature. If you do, draw a card.', 'colors' => ['B']],
        'Karoo Lite' => ['manaCost' => '{1}', 'type' => 'Artifact', 'text' => 'Return a land you control to its owner\'s hand: You gain 1 life.', 'colors' => []],
        'Ward Horror' => ['manaCost' => '{2}{B}', 'type' => 'Creature — Horror', 'power' => '3', 'toughness' => '3', 'text' => 'Ward—Discard a card.', 'colors' => ['B']],
        'Izoni Lite' => ['manaCost' => '{G}', 'type' => 'Sorcery', 'text' => "As an additional cost to cast this spell, you may collect evidence 4.\nDraw a card. If evidence was collected, draw two cards instead.", 'colors' => ['G']],
        'Saproling Lite' => ['manaCost' => '{G}', 'type' => 'Sorcery', 'text' => 'Create two 1/1 green Saproling creature tokens.', 'colors' => ['G']],
        'Elspeth Lite' => ['manaCost' => '{B}', 'type' => 'Sorcery', 'text' => "Draw a card.\nEscape—{B}, Exile two other cards from your graveyard.", 'colors' => ['B']],
        'Adarkar Lite' => ['manaCost' => null, 'type' => 'Land', 'text' => "{T}: Add {C}.\n{T}: Add {B} or {R}. This land deals 1 damage to you.", 'colors' => []],
    ];

    private ?array $begun = null;

    private function put(int $seat, string $name, string $zone = GameObject::BATTLEFIELD): int
    {
        return $this->game->addCard($seat, ['uuid' => 'test:'.strtolower($name), 'name' => $name, 'rarity' => 'common', 'manaValue' => 0.0] + (self::PAID[$name] ?? self::card($name)), $zone)->id;
    }

    /** Sends a click as a screen does; returns the question that follows, if any is about this move. */
    private function click(array $command, int $seat = 0): ?array
    {
        $move = PlayerMoves::read($this->game, $seat, $command, $this->begun);
        if ($move === null) {
            if ($this->begun === null) {
                return null;
            }
            $this->assertTrue(PlayerMoves::stillAsked($this->game, $seat, $this->begun));
            // It outlives a save, as it does on the server.
            $this->begun = json_decode(json_encode($this->begun, JSON_THROW_ON_ERROR), true);

            return PromptView::forSeat($this->game, $seat, $this->begun);
        }
        $done = GameCommandDispatcher::dispatch($this->game, $seat, $move);
        $this->assertTrue($done['ok'], $done['message'] ?? json_encode($done));

        return null;
    }

    private function answer(int|string ...$values): ?array
    {
        return $this->click(['type' => 'answer', 'promptId' => PromptView::id($this->game, 0, $this->game->decision(0), $this->begun), 'values' => array_map(strval(...), $values)]);
    }

    /** @return int[] */
    private static function offered(?array $prompt): array
    {
        return array_column($prompt['options'] ?? [], 'objectId');
    }

    public function testPlayerChoosesWhatIsSacrificedForASpell(): void
    {
        $this->newGame();
        [$elf, $giant] = [$this->put(0, 'Raging Goblin'), $this->put(0, 'Hill Giant')];
        $theirs = $this->put(1, 'Grizzly Bears');
        $this->lands(0, 'Swamp', 1);
        $rites = $this->put(0, 'Village Rites', GameObject::HAND);
        $before = $this->game->toArray();

        $prompt = $this->click(['type' => 'play', 'cardId' => $rites, 'how' => '']);

        $this->assertSame('Choose what to sacrifice for Village Rites.', $prompt['text']);
        $this->assertSame([$elf, $giant], self::offered($prompt));
        $this->assertSame([1, 1, true], [$prompt['min'], $prompt['max'], $prompt['cancel']]);
        $this->assertSame($before, $this->game->toArray(), 'Asking changes nothing.');
        $this->assertNull($this->answer($giant));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($elf), $this->zone($giant), $this->zone($theirs)]);
        $this->assertSame(GameObject::STACK, $this->zone($rites));
        $this->assertArrayNotHasKey('gives', $this->game->toArray());
    }

    public function testNothingIsAskedWhereThereIsNoChoice(): void
    {
        $this->newGame();
        $this->lands(0, 'Swamp', 2);
        $only = $this->put(0, 'Raging Goblin');
        $this->assertNull($this->click(['type' => 'play', 'cardId' => $this->put(0, 'Village Rites', GameObject::HAND), 'how' => '']));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($only));

        // Two tokens that are the same.
        $this->lands(0, 'Forest', 1);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->game->cast(0, $this->put(0, 'Saproling Lite', GameObject::HAND));
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertNull($this->click(['type' => 'play', 'cardId' => $this->put(0, 'Village Rites', GameObject::HAND), 'how' => '']));
    }

    public function testPlayerChoosesWhatIsDiscardedForASpellAndAnAbility(): void
    {
        $this->newGame();
        $this->lands(0, 'Mountain', 3);
        $cards = [$this->hand(0, 'Forest'), $this->hand(0, 'Shock'), $this->hand(0, 'Craw Wurm'), $this->hand(0, 'Hill Giant')];
        $prompt = $this->click(['type' => 'play', 'cardId' => $this->put(0, 'Thrill of Possibility', GameObject::HAND), 'how' => '']);
        $this->assertSame('Choose what to discard for Thrill of Possibility.', $prompt['text']);
        $this->assertEqualsCanonicalizing($cards, self::offered($prompt), 'Not the spell itself.');
        $this->assertNull($this->answer($cards[2]));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($cards[2]));

        $sense = $this->put(0, 'Keen Sense Lite');
        $prompt = $this->click(['type' => 'use', 'objectId' => $sense, 'index' => 0]);
        $this->assertSame(['Choose 2 to discard for Keen Sense Lite.', 2, 2], [$prompt['text'], $prompt['min'], $prompt['max']]);
        $this->assertNull($this->answer($cards[0], $cards[3]));
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::GRAVEYARD], [$this->zone($cards[0]), $this->zone($cards[1]), $this->zone($cards[3])]);
    }

    public function testManaMayBePaidInsteadOfASacrifice(): void
    {
        foreach (['mana', 'cost'] as $way) {
            $this->newGame();
            $this->begun = null;
            $this->lands(0, 'Swamp', 5);
            [$goblin, $giant] = [$this->put(0, 'Raging Goblin'), $this->put(0, 'Hill Giant')];
            $target = $this->put(1, 'Grizzly Bears');
            $this->assertStringContainsString('target', $this->click(['type' => 'play', 'cardId' => $this->put(0, 'Eaten Alive', GameObject::HAND), 'how' => ''])['text']);
            $prompt = $this->answer("o:{$target}");
            $this->assertSame([['way:cast:cost', 'Sacrifice a creature'], ['way:cast:mana', 'Pay {3}{B}']], array_map(fn (array $button) => [$button['value'], $button['label']], $prompt['buttons']));
            $prompt = $this->answer("way:cast:{$way}");
            if ($way === 'cost') {
                $this->assertSame([$goblin, $giant], self::offered($prompt));
                $this->assertNull($this->answer($giant));
            } else {
                $this->assertNull($prompt);
            }
            $this->assertSame($way === 'mana' ? GameObject::BATTLEFIELD : GameObject::GRAVEYARD, $this->zone($giant));
            $this->assertSame($way === 'mana' ? 5 : 1, count(array_filter($this->game->objects, fn (GameObject $o) => $o->controller === 0 && $o->zone === GameObject::BATTLEFIELD && $o->tapped)));
        }
    }

    public function testOneOfTwoOtherCostsIsChosen(): void
    {
        $this->newGame();
        $this->lands(0, 'Swamp', 1);
        [$goblin, $card, $other] = [$this->put(0, 'Raging Goblin'), $this->hand(0, 'Forest'), $this->hand(0, 'Shock')];
        $target = $this->put(1, 'Grizzly Bears');
        $this->click(['type' => 'play', 'cardId' => $this->put(0, 'Bone Shards', GameObject::HAND), 'how' => '']);
        $prompt = $this->answer("o:{$target}");
        $this->assertSame('Choose how to pay for Bone Shards.', $prompt['text']);
        $this->assertSame(['Sacrifice a creature', 'Discard a card'], array_column($prompt['buttons'], 'label'));
        $prompt = $this->answer($prompt['buttons'][1]['value']);
        $this->assertEqualsCanonicalizing([$card, $other], self::offered($prompt));
        $this->assertNull($this->answer($other));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND, GameObject::GRAVEYARD], [$this->zone($goblin), $this->zone($card), $this->zone($other)]);
    }

    public function testAnAbilityMaySacrificeItsOwnCreatureOrReturnAnyLand(): void
    {
        $this->newGame();
        [$seer, $giant] = [$this->put(0, 'Viscera Seer'), $this->put(0, 'Hill Giant')];
        $this->assertEqualsCanonicalizing([$seer, $giant], self::offered($this->click(['type' => 'use', 'objectId' => $seer, 'index' => 0])));
        $this->assertNull($this->answer($seer));
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($seer), $this->zone($giant)]);

        [$forest, $swamp] = [$this->put(0, 'Forest'), $this->put(0, 'Swamp')];
        $prompt = $this->click(['type' => 'use', 'objectId' => $this->put(0, 'Karoo Lite'), 'index' => 0]);
        $this->assertSame('Choose what to return to hand for Karoo Lite.', $prompt['text']);
        $this->answer($swamp);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND], [$this->zone($forest), $this->zone($swamp)]);
    }

    public function testCrewIsChosenAndHasToBeEnough(): void
    {
        $this->newGame();
        [$goblin, $bears, $giant, $wurm] = [$this->put(0, 'Raging Goblin'), $this->put(0, 'Grizzly Bears'), $this->put(0, 'Hill Giant'), $this->put(0, 'Craw Wurm')];
        $prompt = $this->click(['type' => 'use', 'objectId' => $this->put(0, 'Sky Skiff'), 'index' => 0]);
        $this->assertSame('Choose what to tap for Sky Skiff: total power 3 or more.', $prompt['text']);
        $this->assertSame([1, 4], [$prompt['min'], $prompt['max']]);
        $prompt = $this->answer($bears);
        $this->assertStringStartsWith('That is not enough. ', $prompt['text']);
        $this->assertNull($this->answer($goblin, $bears));
        $this->assertSame([true, true, false, false], array_map(fn (int $id) => $this->game->objects[$id]->tapped, [$goblin, $bears, $giant, $wurm]));
    }

    public function testCardsExiledFromAGraveyardAreChosen(): void
    {
        $this->newGame();
        $this->lands(0, 'Swamp', 1);
        $this->lands(0, 'Forest', 1);
        $dead = array_map(fn (string $name) => $this->put(0, $name, GameObject::GRAVEYARD), ['Forest', 'Shock', 'Craw Wurm']);
        $escape = $this->put(0, 'Elspeth Lite', GameObject::GRAVEYARD);
        $how = array_values(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $escape))[0]['how'];
        $prompt = $this->click(['type' => 'play', 'cardId' => $escape, 'how' => $how]);
        $this->assertSame('Choose 2 to exile for Elspeth Lite.', $prompt['text']);
        $this->assertNull($this->answer($dead[1], $dead[0]));
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::GRAVEYARD], array_map($this->zone(...), $dead));
    }

    public function testWhatIsPaidAsAnAbilityResolvesIsChosen(): void
    {
        $this->newGame();
        [$ghoul, $goblin, $giant] = [$this->put(0, 'Ghoul Lite'), $this->put(0, 'Raging Goblin'), $this->put(0, 'Hill Giant')];
        $this->game->objects[$ghoul]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$ghoul]);
        $this->game->pass(0);
        $this->game->pass(1);
        $this->assertSame('optional_cost', $this->game->decision(0));

        $prompt = $this->answer('accept');
        $this->assertSame([$goblin, $giant], self::offered($prompt));
        $this->click(['type' => 'cancel']);
        $this->assertNull($this->begun);
        $this->assertSame('optional_cost', $this->game->decision(0), 'It can still be declined.');
        $this->answer('accept');
        $this->assertNull($this->answer($giant));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($goblin), $this->zone($giant)]);
        $this->assertCount(1, $this->game->players[0]->hand);
    }

    public function testWardThatAsksForACardLetsItsTargetBeChosen(): void
    {
        foreach ([true, false] as $pays) {
            $this->newGame();
            $this->begun = null;
            $this->game->setWardExecution(true);
            $horror = $this->put(1, 'Ward Horror');
            $this->lands(0, 'Mountain', 1);
            [$forest, $wurm, $bolt] = [$this->hand(0, 'Forest'), $this->hand(0, 'Craw Wurm'), $this->hand(0, 'Lightning Bolt')];
            $this->click(['type' => 'play', 'cardId' => $bolt, 'how' => '']);
            $this->assertNull($this->answer("o:{$horror}"));
            $this->game->pass(0);
            $this->game->pass(1);
            if ($pays) {
                $this->assertEqualsCanonicalizing([$forest, $wurm], self::offered($this->answer('accept')));
                $this->answer($wurm);
                $this->game->pass(0);
                $this->game->pass(1);
            } else {
                $this->answer('decline');
            }
            $this->assertSame($pays ? GameObject::GRAVEYARD : GameObject::BATTLEFIELD, $this->zone($horror));
            $this->assertSame([GameObject::HAND, $pays ? GameObject::GRAVEYARD : GameObject::HAND, GameObject::GRAVEYARD], array_map($this->zone(...), [$forest, $wurm, $bolt]));
        }
    }

    public function testWhatCannotPayIsRefusedAndNothingHappens(): void
    {
        $this->newGame();
        [$goblin] = [$this->put(0, 'Raging Goblin'), $this->put(0, 'Hill Giant')];
        $theirs = $this->put(1, 'Grizzly Bears');
        $this->lands(0, 'Swamp', 1);
        $rites = $this->put(0, 'Village Rites', GameObject::HAND);
        $before = $this->game->toArray();
        foreach ([[$theirs], [$goblin, $theirs], [999], ['way:cast:mana'], [[1]], 'x'] as $gives) {
            $refused = GameCommandDispatcher::dispatch($this->game, 0, ['type' => 'cast', 'cardId' => $rites, 'gives' => $gives]);
            $this->assertFalse($refused['ok'], json_encode($gives));
            $this->assertSame($before, $this->game->toArray());
        }
        $this->click(['type' => 'play', 'cardId' => $rites, 'how' => '']);
        $this->expectException(GameException::class);
        $this->answer($theirs);
    }

    public function testWithoutAChoiceTheWeakestIsStillTaken(): void
    {
        $this->newGame();
        [$giant, $goblin] = [$this->put(0, 'Hill Giant'), $this->put(0, 'Raging Goblin')];
        $this->lands(0, 'Swamp', 1);
        $this->game->cast(0, $this->put(0, 'Village Rites', GameObject::HAND));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($giant), $this->zone($goblin)]);
        $this->assertSame($this->game->toArray(), Game::fromArray($this->game->toArray())->toArray());
    }

    public function testChoiceIsAskedAlsoWhenTheManaHurts(): void
    {
        $this->newGame();
        [$goblin, $giant] = [$this->put(0, 'Raging Goblin'), $this->put(0, 'Hill Giant')];
        $this->put(0, 'Adarkar Lite');
        $this->assertSame([$goblin, $giant], self::offered($this->click(['type' => 'play', 'cardId' => $this->put(0, 'Village Rites', GameObject::HAND), 'how' => ''])));
        $this->answer($giant);
        $this->assertSame([19, GameObject::GRAVEYARD], [$this->game->players[0]->life, $this->zone($giant)]);
    }
}
