<?php

declare(strict_types=1);

/*
 * This file is a part of the MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What else is said about cards that may be played: when, what follows, and which of them.
 *
 * @covers \MTGPocket\Game\PlayText
 * @covers \MTGPocket\Game\Permissions
 */
final class PlayOnTextTest extends CopyTestCase
{
    /** A free card in a zone. */
    private function free(string $type, string $zone, int $seat = 0, string $text = '', array $more = []): int
    {
        return $this->made($seat, $type, $text, $more + ['manaCost' => '{0}'], $zone);
    }

    private function how(int $id, int $seat = 0): ?string
    {
        $ways = array_values(array_filter($this->game->plays($seat), fn (array $play) => $play['id'] === $id));

        return $ways[0]['how'] ?? null;
    }

    private function play(int $id, int $seat = 0): void
    {
        $this->game->cast($seat, $id, 0, [], (string) $this->how($id, $seat));
        $this->settle();
    }

    public function testOnlyInATurnInWhichSomethingHappened(): void
    {
        $card = $this->free('Artifact', GameObject::LIBRARY);
        $rogue = $this->bear(0, 'Rogue', '', [], 'Creature — Human Rogue');
        $this->does('Exile the top card of your library. During any turn you attacked with a Rogue, you may cast that card.');
        $this->assertSame('exile', $this->zone($card));
        $this->assertNull($this->how($card));

        $this->game->objects[$rogue]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$rogue]);
        $this->passUntil(Step::PostcombatMain);
        $this->restore();
        $this->assertNotNull($this->how($card));

        // Not in the next one, unless it attacks again.
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertNull($this->how($card));
    }

    public function testEachCardPlayedThisWayIsFollowedBySomething(): void
    {
        [$artifact, $land] = [$this->free('Artifact', GameObject::LIBRARY), $this->made(0, 'Basic Land — Forest', '', [], GameObject::LIBRARY)];
        $this->does('Exile the top two cards of your library. You may play those cards this turn. When you play a card this way, CARDNAME deals 2 damage to each player.');
        $other = $this->free('Artifact', GameObject::HAND);
        $this->play($other);
        $this->assertSame([20, 20], [$this->life(0), $this->life(1)]);

        $this->play($artifact);
        $this->assertSame([18, 18], [$this->life(0), $this->life(1)]);
        $this->game->playLand(0, $land);
        $this->settle();
        $this->assertSame([16, 16], [$this->life(0), $this->life(1)]);
    }

    public function testSomeOfThemAreFree(): void
    {
        $sword = $this->made(0, 'Artifact — Equipment', '', ['manaCost' => '{7}'], GameObject::LIBRARY);
        $rock = $this->made(0, 'Artifact', '', ['manaCost' => '{7}'], GameObject::LIBRARY);
        $this->does('Exile the top two cards of your library. You may play those cards this turn. You may cast Equipment spells this way without paying their mana costs.');

        $this->assertSame('mf', $this->how($sword));
        $this->assertNull($this->how($rock));
        $this->play($sword);
        $this->assertSame('battlefield', $this->zone($sword));
    }

    public function testAnOpponentPlaysWhatTheyExiledForMoreAndTapped(): void
    {
        $land = $this->made(1, 'Basic Land — Forest', '', [], GameObject::HAND);
        foreach ($this->game->players[1]->hand as $id) {
            if ($id !== $land) {
                $this->game->objects[$id]->moveTo(GameObject::GONE);
            }
        }
        $this->game->players[1]->hand = [$land];
        $this->does('When CARDNAME enters, each opponent exiles a card from their hand and may play that card for as long as it remains exiled. Each spell cast this way costs {1} more to cast. Each land played this way enters tapped.', [], 0, ['power' => '2', 'toughness' => '1'], 'Creature — Angel');
        $this->assertSame('exile', $this->zone($land));

        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->restore();
        $this->game->playLand(1, $land);
        $this->assertSame('battlefield', $this->zone($land));
        $this->assertTrue($this->game->objects[$land]->tapped);
    }

    public function testASpellGoesOnTheBottomAndNotToTheGraveyard(): void
    {
        $spell = $this->free('Sorcery', GameObject::GRAVEYARD, 0, 'You gain 3 life.');
        $this->does('You may cast target instant or sorcery card from your graveyard this turn. If that spell would be put into a graveyard, put it on the bottom of its owner\'s library instead.', [$spell]);
        $this->play($spell);

        $this->assertSame(23, $this->life(0));
        $this->assertSame($spell, $this->game->players[0]->library[0]);
    }

    public function testTheOwnerGetsBackWhatWasExiled(): void
    {
        $queller = $this->bear(0, 'Queller', "When CARDNAME enters, exile target artifact an opponent controls.\nWhen CARDNAME leaves the battlefield, the exiled card's owner may cast that card without paying its mana cost.", [], 'Creature — Spirit', GameObject::HAND);
        $theirs = $this->made(1, 'Artifact', '', ['manaCost' => '{6}']);
        $this->does('Put a creature card from your hand onto the battlefield.');
        for ($i = 0; $i < 4 && $this->zone($theirs) !== 'exile'; $i++) {
            if ($this->game->choiceAwaiting() !== null) {
                $this->answer($queller);
            } elseif ($this->game->triggerAwaitingTargets() !== null) {
                $this->game->chooseTriggerTargets(0, ["o:{$theirs}"]);
                $this->settle();
            }
        }
        $this->assertSame('exile', $this->zone($theirs));
        $this->game->cast(0, $this->free('Instant', GameObject::HAND, 0, 'Destroy target creature.'), 0, ["o:{$queller}"]);
        $this->resolveOne();
        $this->resolveOne();
        $this->restore();

        $this->assertNull($this->how($theirs, 0));
        $this->game->pass(0);
        $this->play($theirs, 1);
        $this->assertSame(['battlefield', 1], [$this->zone($theirs), $this->game->objects[$theirs]->controller]);
    }

    public function testAnExiledCardWithACounterIsChosen(): void
    {
        $cards = [$this->free('Artifact', GameObject::EXILE, 1), $this->free('Artifact', GameObject::EXILE, 1), $this->free('Artifact', GameObject::EXILE, 1), $this->free('Artifact', GameObject::EXILE)];
        foreach ([0, 1, 3] as $i) {
            $this->game->objects[$cards[$i]]->counters = ['void' => 1];
        }
        $this->does('Choose an exiled card an opponent owns with a void counter on it. You may play it this turn without paying its mana cost.');
        $this->assertEqualsCanonicalizing([$cards[0], $cards[1]], $this->game->choiceAwaiting()['cards']);
        $this->answer($cards[1]);

        $this->assertSame([null, 'mf', null, null], array_map($this->how(...), $cards));
    }

    public function testLegendaryCardsThatAreInTheGraveyardNow(): void
    {
        $legend = $this->free('Legendary Artifact', GameObject::GRAVEYARD);
        $plain = $this->free('Artifact', GameObject::GRAVEYARD);
        $this->does('Until end of turn, each legendary card in your graveyard gains "You may play CARDNAME from your graveyard."');
        $late = $this->free('Legendary Artifact', GameObject::GRAVEYARD);

        $this->assertNotNull($this->how($legend));
        $this->assertNull($this->how($plain));
        $this->assertNull($this->how($late));
    }

    public function testPlayingACardThatWasExiledWithIt(): void
    {
        [$first, $second] = [$this->free('Artifact', GameObject::LIBRARY), $this->free('Artifact', GameObject::LIBRARY)];
        $visionary = $this->bear(0, 'Visionary', "{0}: Exile the top card of your library. You may play that card this turn.\nWhen you play a card exiled with CARDNAME, you gain 5 life.");
        $this->game->objects[$visionary]->sick = false;
        $this->does('Exile the top card of your library. You may play that card this turn.');
        $this->play($second);
        $this->assertSame(20, $this->life(0));

        $this->game->activate(0, $visionary, 0, []);
        $this->settle();
        $this->play($first);
        $this->assertSame(25, $this->life(0));
    }

    public function testExactlyOneLife(): void
    {
        $id = $this->bear(0, 'Kingpin', 'Whenever one or more opponents each lose exactly 1 life, put a +1/+1 counter on CARDNAME.');
        foreach ([2 => 0, 1 => 1] as $n => $counters) {
            $this->does("Each opponent loses {$n} life.");
            $this->assertSame($counters, $this->game->objects[$id]->counter('+1/+1'));
        }
        $this->does('You lose 1 life.');
        $this->assertSame(1, $this->game->objects[$id]->counter('+1/+1'));
    }

    public function testWhatIsNotRead(): void
    {
        foreach ([
            'Exile the top card of your library. During any turn you were happy, you may cast that card.',
            'Exile the top card of your library. You may play that card this turn. When you play a card this way, dance.',
            'Choose an exiled card an opponent owns with a void counter on it. You may dance.',
            'Until end of turn, each happy card in your graveyard gains "You may play CARDNAME from your graveyard."',
        ] as $text) {
            $this->assertNotSame([], self::reads($text)->unsupported, $text);
        }
    }
}
