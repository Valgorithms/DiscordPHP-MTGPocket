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
 * Meld (rules 701.42 and 712.4): two cards that become one permanent.
 *
 * @covers \MTGPocket\Game\Transforming
 * @covers \MTGPocket\Game\TransformText
 * @covers \MTGPocket\Game\GameObject
 */
final class MeldTest extends CopyTestCase
{
    private const array HOST = ['name' => 'Host, the Whole', 'type' => 'Creature — Eldrazi', 'manaCost' => null, 'power' => '5', 'toughness' => '6', 'text' => "Trample\nWhen Host enters, you gain 3 life."];

    private const string RATS = 'At the beginning of combat on your turn, if you both own and control Rats and a creature named Scavengers, the Other, exile them, then meld them into Host, the Whole.';

    private function object(int $id): GameObject
    {
        return $this->game->objects[$id];
    }

    /** @return int[] Both halves. */
    private function halves(string $text = self::RATS, string $type = 'Creature — Rat', string $other = 'Creature — Human'): array
    {
        return [
            $this->made(0, $type, $text, ['name' => 'Rats', 'layout' => 'meld', 'melded' => self::HOST, 'manaCost' => '{1}{B}', 'power' => '2', 'toughness' => '1']),
            $this->made(0, $other, '(Melds with Rats.)', ['name' => 'Scavengers, the Other', 'layout' => 'meld', 'melded' => self::HOST, 'manaCost' => '{4}{B}', 'power' => '3', 'toughness' => '3']),
        ];
    }

    /** Graf Rats. */
    public function testTwoCardsBecomeOnePermanent(): void
    {
        [$rats, $other] = $this->halves();
        $this->object($rats)->addCounters('+1/+1', 1);
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GONE], [$this->zone($rats), $this->zone($other)]);
        $host = $this->object($rats);
        $this->assertSame(['Host, the Whole', 5, 6, 23, 0, 7], [$host->name(), $this->game->power($host), $this->game->toughness($host), $this->life(0), $host->counter('+1/+1'), $host->battlefieldManaValue()]);
        $this->assertTrue($this->game->hasKeyword($host, 'trample'));
        $this->assertTrue($host->sick, 'It just came.');
        $this->assertCount(1, $this->game->permanents(0));

        // Both cards go where it goes (rule 712.4c).
        $this->does('Return target creature to its owner\'s hand.', [$rats], type: 'Instant');
        $this->restore();
        $this->assertSame([GameObject::HAND, GameObject::HAND, 'Rats', 'Scavengers, the Other'], [$this->zone($rats), $this->zone($other), $this->object($rats)->name(), $this->object($other)->name()]);
    }

    public function testDiesAsBothCards(): void
    {
        [$rats, $other] = $this->halves();
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        $this->does('Destroy target creature.', [$rats], type: 'Instant');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($rats), $this->zone($other)]);
        $this->does('Return target creature card from your graveyard to the battlefield.', [$rats], type: 'Instant');
        $this->assertSame('Rats', $this->object($rats)->name());
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($other));
    }

    /** Nothing happens without the other half, or with one that is not both owned and controlled. */
    public function testNeedsBothOfYourOwn(): void
    {
        $rats = $this->made(0, 'Creature — Rat', self::RATS, ['name' => 'Rats', 'layout' => 'meld', 'melded' => self::HOST]);
        $theirs = $this->made(1, 'Creature — Human', '', ['name' => 'Scavengers, the Other', 'layout' => 'meld', 'melded' => self::HOST]);
        $this->object($theirs)->controller = 0;
        $this->passUntil(Step::BeginCombat);
        $this->assertSame([], $this->game->stack);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($rats), $this->zone($theirs)]);
    }

    /** Something else of that name is exiled, but does not meld (rule 701.42c). */
    public function testWhatIsNoSuchCardStaysInExile(): void
    {
        $rats = $this->made(0, 'Creature — Rat', self::RATS, ['name' => 'Rats', 'layout' => 'meld', 'melded' => self::HOST]);
        $this->bear(0, 'Scavengers, the Other');
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($rats));
        $this->assertSame([], $this->game->permanents(0));
        $this->assertSame(20, $this->life(0));
    }

    /** Hanweir Battlements: looked at as the ability resolves. */
    public function testALandThatMelds(): void
    {
        [$land, $other] = $this->halves('{T}: If you both own and control this land and a creature named Scavengers, the Other, exile them, then meld them into Host, the Whole.', 'Land');
        $this->game->activate(0, $land, 0);
        $this->does('Return target creature to its owner\'s hand.', [$other], type: 'Instant');
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 'Rats'], [$this->zone($land), $this->object($land)->name()]);
    }

    /** Vanille, Cheerful l'Cie. */
    public function testMayBePaidFor(): void
    {
        [$rats] = $this->halves('At the beginning of combat on your turn, if you both own and control Rats and a creature named Scavengers, the Other, you may pay {1}. If you do, exile them, then meld them into Host, the Whole.');
        $this->lands(0, 'Swamp', 1);
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
            $this->settle();
        }
        $this->assertSame('Host, the Whole', $this->object($rats)->name());
    }

    /** Mishra, Claimed by Gix. */
    public function testEntersAttacking(): void
    {
        [$rats, $other] = $this->halves('Whenever you attack, you gain 1 life. If Rats and a creature named Scavengers, the Other are attacking, and you both own and control them, exile them, then meld them into Host, the Whole. It enters tapped and attacking.');
        foreach ([$rats, $other] as $id) {
            $this->object($id)->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$rats]);
        $this->settle();
        $this->assertSame([21, 'Rats'], [$this->life(0), $this->object($rats)->name()], 'Only one of them attacks.');
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$rats, $other]);
        $this->settle();
        $this->assertSame([25, 'Host, the Whole', true, [$rats]], [$this->life(0), $this->object($rats)->name(), $this->object($rats)->tapped, array_keys($this->game->attackers)]);
        $this->passUntil(Step::EndCombat);
        $this->assertSame(13, $this->life(1));
    }

    /** A copy of the whole is one of its characteristics alone. */
    public function testACopyOfTheWhole(): void
    {
        [$rats] = $this->halves();
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        $this->does('Create a token that\'s a copy of target creature you control.', [$rats], type: 'Instant');
        [$token] = $this->tokens(0);
        $this->assertSame(['Host, the Whole', 5, 26], [$token->name(), $this->game->power($token), $this->life(0)]);
    }
}
