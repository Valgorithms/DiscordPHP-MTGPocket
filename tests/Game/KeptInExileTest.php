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
 * Cards in exile with counters on them, spells that go elsewhere as they
 * resolve, and what becomes plotted.
 *
 * @covers \MTGPocket\Game\ExileText
 * @covers \MTGPocket\Game\OnStack
 * @covers \MTGPocket\Game\PlayText
 * @covers \MTGPocket\Game\Permissions
 * @covers \MTGPocket\Game\StackText
 */
final class KeptInExileTest extends CopyTestCase
{
    /** An instant or sorcery in someone's hand that costs nothing. */
    private function spell(string $text = 'Draw a card.', string $type = 'Sorcery', string $zone = GameObject::HAND, int $seat = 0, array $more = []): int
    {
        return $this->made($seat, $type, $text, $more + ['manaCost' => '{0}'], $zone);
    }

    private function countersOn(int $id, string $kind): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    /** Feather, the Redeemed. */
    public function testComesBackAtTheNextEndStep(): void
    {
        $bear = $this->bear(0);
        $this->bear(0, 'Feather', 'Whenever you cast an instant or sorcery spell that targets a creature you control, exile that card instead of putting it into your graveyard as it resolves. If you do, return it to your hand at the beginning of the next end step.');
        $other = $this->spell();
        $this->game->cast(0, $other);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($other), 'It targets nothing.');

        $giant = $this->spell('Target creature gets +3/+3 until end of turn.', 'Instant');
        $this->game->cast(0, $giant, 0, ["o:{$bear}"]);
        $this->resolveOne();
        $this->restore();
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($giant));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($giant));
    }

    /** Soulfire Grand Master. */
    public function testGoesBackToTheHandAsItResolves(): void
    {
        $this->does('The next time you cast an instant or sorcery spell from your hand this turn, put that card into your hand instead of into your graveyard as it resolves.');
        [$first, $second] = [$this->spell(), $this->spell()];
        foreach ([$first, $second] as $spell) {
            $this->game->cast(0, $spell);
            $this->settle();
        }
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD], [$this->zone($first), $this->zone($second)]);
    }

    /** Goliath Daydreamer. */
    public function testIsCastAgainFromExile(): void
    {
        $giant = $this->bear(0, 'Goliath', "Whenever you cast an instant or sorcery spell from your hand, exile that card with a dream counter on it instead of putting it into your graveyard as it resolves.\n"
            .'Whenever CARDNAME attacks, you may cast a spell from among cards you own in exile with dream counters on them without paying its mana cost.');
        $bolt = $this->spell('Each opponent loses 3 life.', 'Instant');
        $this->game->cast(0, $bolt);
        $this->settle();
        $this->assertSame([GameObject::EXILE, 1, 17], [$this->zone($bolt), $this->countersOn($bolt, 'dream'), $this->life(1)]);
        $this->restore();

        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$giant]);
        $this->resolveOne();
        $this->restore();
        $this->assertTrue($this->game->canCast(0, $bolt, 'mf'));
        $this->game->cast(0, $bolt, 0, [], 'mf');
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 0], [$this->zone($bolt), $this->countersOn($bolt, 'dream')], 'Not cast from a hand.');
    }

    /** Kellan Joins Up. */
    public function testACardFromYourHandBecomesPlotted(): void
    {
        $dragon = $this->bear(0, 'Dragon', '', ['manaCost' => '{2}{R}', 'power' => '5', 'toughness' => '5', 'manaValue' => 3], 'Creature — Dragon', GameObject::HAND);
        $this->does('When CARDNAME enters, you may exile a nonland card with mana value 3 or less from your hand. If you do, it becomes plotted.', [], 0, [], 'Enchantment');
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'accept');
        if ($this->game->pendingChoice !== null) {
            $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$dragon]);
        }
        $this->settle();
        $this->restore();
        $this->assertSame(GameObject::EXILE, $this->zone($dragon));
        $this->assertFalse($this->game->canCast(0, $dragon, 'pl'), 'Not on this turn.');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertTrue($this->game->canCast(0, $dragon, 'pl'));
        $this->game->cast(0, $dragon, 0, [], 'pl');
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($dragon));
    }

    /** Lilah, Undefeated Slickshot, and Aven Interrupter: of a card that has no plot of its own. */
    public function testASpellBecomesPlotted(): void
    {
        $this->bear(0, 'Lilah', 'Whenever you cast an instant or sorcery spell from your hand, exile that spell instead of putting it into your graveyard as it resolves. If you do, it becomes plotted.');
        $drain = $this->spell('Each opponent loses 3 life.');
        $this->game->cast(0, $drain);
        $this->settle();
        $this->assertSame([GameObject::EXILE, 17], [$this->zone($drain), $this->life(1)]);
        $this->assertFalse($this->game->canCast(0, $drain, 'pl'));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->restore();
        $this->game->cast(0, $drain, 0, [], 'pl');
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 14], [$this->zone($drain), $this->life(1)]);
    }

    public function testASpellOfAnOpponentBecomesPlotted(): void
    {
        $this->passUntil(Step::PrecombatMain, 2);
        $drain = $this->spell('Each opponent loses 3 life.', 'Sorcery', GameObject::HAND, 1);
        $this->game->cast(1, $drain);
        $this->game->pass(1);
        $bird = $this->bear(0, 'Interrupter', "Flash\nWhen CARDNAME enters, exile target spell. It becomes plotted.", ['manaCost' => '{0}'], 'Creature — Bird', GameObject::HAND);
        $this->game->cast(0, $bird);
        $this->resolveOne();
        if ($this->game->pendingTriggers !== []) {
            $this->game->chooseTriggerTargets(0, ['s:'.$this->game->stack[0]['id']]);
        }
        $this->settle();
        $this->assertSame([GameObject::EXILE, 20], [$this->zone($drain), $this->life(0)]);
        $this->assertFalse($this->game->canCast(1, $drain, 'pl'));
        $this->passUntil(Step::PrecombatMain, 4);
        $this->assertTrue($this->game->canCast(1, $drain, 'pl'), 'Its owner may, on a later turn.');
    }

    /** Grolnok, the Omnivore. */
    public function testPlaysWhatHasACroakCounter(): void
    {
        $this->bear(0, 'Grolnok', "Whenever a permanent card is put into your graveyard from your library, exile it with a croak counter on it.\n"
            .'You may play lands and cast spells from among cards you own in exile with croak counters on them.');
        $land = $this->made(0, 'Land', '', [], GameObject::LIBRARY);
        $bear = $this->bear(0, 'Frog', '', ['manaCost' => '{0}'], 'Creature — Frog', GameObject::LIBRARY);
        $stranger = $this->bear(0, 'Stranger', '', ['manaCost' => '{0}'], 'Creature — Frog', GameObject::EXILE);
        $this->does('Mill two cards.');
        $this->assertSame([1, 1], [$this->countersOn($land, 'croak'), $this->countersOn($bear, 'croak')]);
        $this->restore();
        $this->assertFalse($this->game->canCast(0, $stranger, 'mp'), 'It has no counter.');
        $this->game->cast(0, $bear, 0, [], 'mp');
        $this->settle();
        $this->game->playLand(0, $land);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, 0], [$this->zone($bear), $this->zone($land), $this->countersOn($bear, 'croak')]);
    }

    /** Evelyn, the Covetous: only what an ability of yours has exiled, once each turn, whoever owns it. */
    public function testPlaysWhatYourAbilityExiled(): void
    {
        $theirs = $this->bear(1, 'Theirs', '', ['manaCost' => '{0}'], 'Creature — Bear', GameObject::LIBRARY);
        $mine = $this->bear(0, 'Mine', '', ['manaCost' => '{0}'], 'Creature — Bear', GameObject::LIBRARY);
        $stranger = $this->bear(1, 'Stranger', '', ['manaCost' => '{0}'], 'Creature — Bear', GameObject::EXILE);
        $this->game->objects[$stranger]->addCounters('collection', 1);
        $this->does("When CARDNAME enters, exile the top card of each player's library with a collection counter on it.\n"
            .'Once each turn, you may play a card from exile with a collection counter on it if it was exiled by an ability you controlled, and you may spend mana as though it were mana of any color to cast it.', [], 0, [], 'Creature — Vampire');
        $this->assertSame([1, 1], [$this->countersOn($theirs, 'collection'), $this->countersOn($mine, 'collection')]);
        $this->restore();
        $this->assertFalse($this->game->canCast(0, $stranger, 'ma'), 'Nobody knows who exiled it.');
        $this->game->cast(0, $theirs, 0, [], 'ma');
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($theirs), $this->game->objects[$theirs]->controller]);
        $this->assertFalse($this->game->canCast(0, $mine, 'ma'), 'Once each turn.');
    }

    /** Altaïr Ibn-La'Ahad. */
    public function testMakesATokenOfEachCardWithACounter(): void
    {
        $bear = $this->bear(0, 'Assassin', '', [], 'Creature — Assassin', GameObject::GRAVEYARD);
        $land = $this->made(0, 'Land', '', [], GameObject::EXILE);
        $this->game->objects[$land]->addCounters('memory', 1);
        $this->does('Exile up to one target creature card from your graveyard with a memory counter on it. Then for each creature card you own in exile with a memory counter on it, create a token that\'s a copy of it.', [$bear]);
        $this->assertSame([GameObject::EXILE, 1], [$this->zone($bear), $this->countersOn($bear, 'memory')]);
        $this->assertSame(['Assassin'], array_map(fn (GameObject $token) => $token->name(), $this->tokens(0)));
    }

    /** Laquatus's Disdain, Wash Away. */
    public function testCountersWhatWasCastFromSomewhere(): void
    {
        $counter = self::reads("Counter target spell that wasn't cast from its owner's hand.", 'Instant');
        $this->assertSame([], $counter->unsupported);
        $drain = $this->spell("Each opponent loses 3 life.\nFlashback {0}", 'Instant');
        $this->game->cast(0, $drain);
        $negate = $this->spell("Counter target spell that wasn't cast from its owner's hand.", 'Instant');
        $target = fn (): string => 's:'.end($this->game->stack)['id'];
        $this->rejects(fn () => $this->game->cast(0, $negate, 0, [$target()]));
        $this->settle();
        $this->assertSame(17, $this->life(1));
        $this->game->cast(0, $drain, 0, [], 'fb');
        $this->game->cast(0, $negate, 0, [$target()]);
        $this->settle();
        $this->assertSame([17, GameObject::EXILE], [$this->life(1), $this->zone($drain)]);
    }
}
