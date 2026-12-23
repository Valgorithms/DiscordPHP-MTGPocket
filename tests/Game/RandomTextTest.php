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
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What is chosen at random, who is suspected, and what is said about a card
 * that paid for something.
 *
 * @covers \MTGPocket\Game\RandomText
 * @covers \MTGPocket\Game\SuspectText
 */
final class RandomTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a spell for free, at these, and resolves what there is. */
    private function casts(string $text, array $targets = [], string $type = 'Sorcery', int $seat = 0, array $more = [], ?int $x = null): int
    {
        $id = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, $x ?? 0, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->settle();

        return $id;
    }

    /** Uses an ability, and resolves what there is. */
    private function uses(int $id, array $targets = [], int $index = 0): void
    {
        $this->game->priority = 0;
        $this->game->activate(0, $id, $index, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->settle();
    }

    private function creature(int $seat, string $text = '', string $type = 'Creature', array $more = []): int
    {
        return $this->made($seat, $type, $text, $more);
    }

    /** Deals combat damage to the other player with this one. */
    private function hits(int $id): void
    {
        $this->game->objects[$id]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$id]);
        for ($i = 0; $i < 30 && $this->game->step !== Step::PostcombatMain && $this->game->choiceAwaiting() === null; $i++) {
            $this->game->decision(1) === 'block' ? $this->game->declareBlockers(1, []) : $this->game->pass($this->game->priority);
        }
        $this->restore();
    }

    /** @return int[] Those of these that are in a zone. */
    private function within(array $ids, string $zone): array
    {
        return array_values(array_filter($ids, fn (int $id) => $this->zone($id) === $zone));
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadStaysUnread(string $type, string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'a player would name the target' => ['Creature', '{T}: This creature deals 2 damage to any target chosen at random.'],
            'a spell at random' => ['Sorcery', 'This spell deals 2 damage to any target chosen at random.'],
            'nothing to destroy' => ['Sorcery', 'Destroy it.'],
            'nothing to tap' => ['Creature', '{1}: Tap that creature.'],
            'a card is not a creature to exile' => ['Sorcery', 'Return target creature card from your graveyard to your hand. Exile it.'],
            'a library in order' => ['Sorcery', 'Return a card at random from your graveyard to your hand, then reorder your library as you choose.'],
        ];
    }

    public function testCardsAtRandomFromAGraveyard(): void
    {
        $cards = array_map(fn () => $this->made(0, 'Creature', '', [], GameObject::GRAVEYARD), range(1, 5));
        $land = $this->made(0, 'Land', '', [], GameObject::GRAVEYARD);
        $theirs = $this->made(1, 'Creature', '', [], GameObject::GRAVEYARD);
        $this->casts('Return two creature cards at random from your graveyard to your hand.');
        $this->assertCount(2, $this->within($cards, GameObject::HAND));
        $this->casts('Exile a creature card from your graveyard at random.');
        $this->assertCount(1, $this->within($cards, GameObject::EXILE));
        $this->casts('Return a creature card at random from your graveyard to the battlefield.');
        $this->assertCount(1, $this->within($cards, GameObject::BATTLEFIELD));
        $this->casts('Return two creature cards at random from your graveyard to the battlefield.');
        $this->assertCount(2, $this->within($cards, GameObject::BATTLEFIELD), 'As many as there are.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($land), $this->zone($theirs)]);
    }

    public function testXCardsAtRandom(): void
    {
        $cards = array_map(fn () => $this->made(0, 'Creature', '', [], GameObject::GRAVEYARD), range(1, 4));
        $this->lands(0, 'Forest', 3);
        $this->casts('Return X cards at random from your graveyard to your hand. Exile this spell.', [], 'Sorcery', 0, ['manaCost' => '{X}'], 3);
        $this->assertCount(3, $this->within($cards, GameObject::HAND));
    }

    public function testTheSameSeedPicksTheSame(): void
    {
        $cards = array_map(fn () => $this->made(0, 'Creature', '', [], GameObject::GRAVEYARD), range(1, 6));
        $spell = $this->made(0, 'Sorcery', 'Return three cards at random from your graveyard to your hand.', [], GameObject::HAND);
        $this->game->cast(0, $spell);
        $saved = $this->saved();
        $this->settle();
        $first = $this->within($cards, GameObject::HAND);
        $this->game = \MTGPocket\Game\Game::fromArray($saved);
        $this->settle();
        $this->assertCount(3, $first);
        $this->assertSame($first, $this->within($cards, GameObject::HAND));
    }

    public function testTheRestAreDestroyed(): void
    {
        $all = [$this->creature(0), $this->creature(1), $this->creature(1), $this->creature(0)];
        $this->casts('Choose a creature at random, then destroy the rest.');
        $this->assertCount(1, $this->within($all, GameObject::BATTLEFIELD));
        $this->casts('Choose a creature at random, then destroy the rest.');
        $this->assertCount(1, $this->within($all, GameObject::BATTLEFIELD), 'There is no rest.');
    }

    public function testACreatureChosenAtRandomAsItResolves(): void
    {
        $theirs = [$this->creature(1), $this->creature(1, 'Hexproof'), $this->creature(1, 'Hexproof')];
        $mine = $this->creature(0);
        for ($n = 2; $n >= 0; $n--) {
            $this->casts('CARDNAME deals 7 damage to a creature an opponent controls chosen at random.');
            $this->assertNull($this->game->choiceAwaiting(), 'Nobody is asked.');
            $this->assertCount($n, $this->within($theirs, GameObject::BATTLEFIELD), 'It does not target.');
        }
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($mine));
    }

    public function testOneOfTheTargetsAtRandom(): void
    {
        $three = [$this->creature(0), $this->creature(1), $this->creature(1)];
        $safe = $this->creature(1);
        $this->casts('Choose three target nonenchantment permanents. Destroy one of them at random.', $three);
        $this->assertCount(2, $this->within($three, GameObject::BATTLEFIELD));
        // Only one of those that are still there.
        $left = $this->within($three, GameObject::BATTLEFIELD);
        $this->casts('Choose three target nonenchantment permanents. Destroy one of them at random.', [...$left, $safe]);
        $this->assertCount(2, $this->within([...$left, $safe], GameObject::BATTLEFIELD));
    }

    public function testACreatureThatAttackedAtRandom(): void
    {
        $land = $this->made(0, 'Land', '{T}: Choose a creature at random that attacked this turn. Destroy that creature.');
        [$attacker, $home] = [$this->creature(0), $this->creature(0)];
        $this->uses($land);
        $this->assertCount(2, $this->within([$attacker, $home], GameObject::BATTLEFIELD), 'None attacked.');
        $this->game->objects[$land]->tapped = false;
        $this->hits($attacker);
        $this->uses($land);
        $this->assertSame([$home], $this->within([$attacker, $home], GameObject::BATTLEFIELD));
    }

    public function testATokenWithThoseCharacteristics(): void
    {
        $this->made(0, 'Enchantment', "At the beginning of your upkeep, choose one at random. Create a red and white creature token with those characteristics.\n• 3/1 Human Warrior with trample and haste.\n• 2/1 Human Cleric with lifelink and haste.");
        $before = $this->game->battlefield;
        $this->passUntil(Step::PrecombatMain, 3);
        $this->restore();
        $made = array_values(array_diff($this->game->battlefield, $before));
        $this->assertCount(1, $made);
        $token = $this->game->objects[$made[0]]->definition();
        $this->assertContains($token->subtypes, [['Human', 'Warrior'], ['Human', 'Cleric']]);
        $this->assertContains('haste', $token->keywords);
        $this->assertEqualsCanonicalizing(['R', 'W'], $token->colors);
    }

    public function testACreatureThePlayerChooses(): void
    {
        [$one, $two, $theirs] = [$this->creature(0), $this->creature(0), $this->creature(1)];
        $this->casts('Choose a creature you control. That creature gets +2/+2 until end of turn. Draw a card.');
        $choice = $this->game->choiceAwaiting(0);
        $this->assertSame([$one, $two], $choice['cards']);
        $this->restore();
        $hand = count($this->game->players[0]->hand);
        $this->game->choosePick(0, $choice['id'], $two);
        $this->settle();
        $this->assertSame([2, 4, 2], array_map(fn (int $id) => $this->game->power($this->game->objects[$id]), [$one, $two, $theirs]));
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
    }

    public function testATargetAtRandomIsPickedForTheTrigger(): void
    {
        $theirs = [$this->creature(1), $this->creature(1)];
        $safe = $this->creature(1, 'Hexproof');
        $this->casts('When this creature enters, it fights target creature an opponent controls chosen at random.', [], 'Creature', 0, ['power' => '5', 'toughness' => '5']);
        $this->assertNull($this->game->triggerAwaitingTargets());
        $this->assertCount(1, $this->within($theirs, GameObject::BATTLEFIELD));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($safe));
    }

    public function testACardRevealedAtRandom(): void
    {
        $this->game->players[1]->hand = [];
        $card = $this->made(1, 'Creature', '', ['manaCost' => '{3}{G}'], GameObject::HAND);
        $this->casts("Target player reveals a card at random from their hand. CARDNAME deals damage to that player equal to that card's mana value.", ['p:1']);
        $this->assertSame([16, GameObject::HAND], [$this->life(1), $this->zone($card)]);
        $this->casts("Target opponent reveals a card at random from their hand. You gain life equal to that card's mana value.", ['p:1']);
        $this->assertSame(24, $this->life(0));
        $this->game->players[1]->hand = [];
        $this->casts("Target opponent reveals a card at random from their hand. You gain life equal to that card's mana value.", ['p:1']);
        $this->assertSame(24, $this->life(0), 'There was none.');
    }

    public function testWhoeverDiscardedDraws(): void
    {
        $ogre = $this->creature(0, 'Whenever this creature deals combat damage to a player, that player discards a card at random. If the player can\'t, you draw a card.');
        $this->game->players[1]->hand = [];
        $before = count($this->game->players[0]->hand);
        $this->hits($ogre);
        $this->assertCount($before + 1, $this->game->players[0]->hand);
    }

    public function testNoneIsDrawnForACardThatWasDiscarded(): void
    {
        $ogre = $this->creature(0, 'Whenever this creature deals combat damage to a player, that player discards a card at random. If the player can\'t, you draw a card.');
        $this->made(1, 'Creature', '', [], GameObject::HAND);
        [$mine, $theirs] = [count($this->game->players[0]->hand), count($this->game->players[1]->hand)];
        $this->hits($ogre);
        $this->assertSame([$mine, $theirs - 1], [count($this->game->players[0]->hand), count($this->game->players[1]->hand)]);
    }

    public function testThePlayerWhoWasDealtDamageExilesTheirCard(): void
    {
        $specter = $this->creature(0, "Whenever this creature deals combat damage to a player, that player exiles the top card of their library.\nYou may play lands and cast spells from among cards exiled with this creature.");
        [$mine, $theirs] = [count($this->game->players[0]->library), $this->game->players[1]->library];
        $this->hits($specter);
        $this->assertCount($mine, $this->game->players[0]->library);
        $this->assertSame(array_slice($theirs, 0, -1), $this->game->players[1]->library);
        $this->assertSame(GameObject::EXILE, $this->zone(end($theirs)));
    }

    public function testASuspectedCreatureHasMenaceAndCantBlock(): void
    {
        $one = $this->creature(1);
        $attacker = $this->creature(0);
        $this->casts('Suspect up to one target creature.', [$one]);
        $object = $this->game->objects[$one];
        $this->assertTrue($object->suspected);
        $this->assertTrue($this->game->hasKeyword($object, 'menace'));
        $free = $this->creature(1);
        $this->game->objects[$attacker]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        $this->restore();
        $blocks = fn (int $id): bool => $this->game->canBlock($this->game->objects[$id], $this->game->objects[$attacker]);
        $this->assertSame([false, true], [$blocks($one), $blocks($free)]);
        $this->casts('All suspected creatures are no longer suspected.', [], 'Instant');
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$one], 'menace'));
        $this->assertTrue($blocks($one));
    }

    public function testItIsNoLongerSuspectedOnceItLeaves(): void
    {
        $one = $this->creature(0);
        $this->casts('Suspect target creature.', [$one]);
        $this->casts('Exile target creature you control, then return that card to the battlefield under its owner\'s control.', [$one]);
        $this->assertSame([GameObject::BATTLEFIELD, false], [$this->zone($one), $this->game->objects[$one]->suspected]);
    }

    public function testSuspectingItselfOrTheTokenItMade(): void
    {
        $servitor = $this->casts('When this creature enters, suspect it.', [], 'Creature');
        $this->assertTrue($this->game->objects[$servitor]->suspected);
        $maker = $this->casts('When this creature enters, create a 2/1 black Skeleton creature token and suspect it.', [], 'Creature');
        $token = array_key_last($this->game->objects);
        $this->assertSame([false, true], [$this->game->objects[$maker]->suspected, $this->game->objects[$token]->suspected]);
        $this->assertTrue($this->game->objects[$token]->definition()->isToken());
    }

    public function testSuspectedOrNot(): void
    {
        $offender = $this->creature(0, '{0}: If this creature is suspected, put a +1/+1 counter on it. Otherwise, suspect it.');
        $this->uses($offender);
        $this->assertSame([true, 0], [$this->game->objects[$offender]->suspected, $this->game->objects[$offender]->counters['+1/+1'] ?? 0]);
        $this->uses($offender);
        $this->assertSame([true, 1], [$this->game->objects[$offender]->suspected, $this->game->objects[$offender]->counters['+1/+1'] ?? 0]);
        $text = "Choose up to one target creature. If it's suspected, exile it. Otherwise, suspect it.";
        $other = $this->creature(1);
        $this->casts($text, [$other]);
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($other), $this->game->objects[$other]->suspected]);
        $this->casts($text, [$other]);
        $this->assertSame(GameObject::EXILE, $this->zone($other));
    }

    public function testWhatTheSacrificedCreatureWas(): void
    {
        $coroner = $this->creature(0, '{0}, Sacrifice another creature: Draw a card. If the sacrificed creature was suspected, draw two cards instead.');
        $this->creature(0);
        $before = count($this->game->players[0]->hand);
        $this->uses($coroner);
        $this->assertCount($before + 1, $this->game->players[0]->hand);
        $this->casts('Suspect target creature.', [$this->creature(0)]);
        $before = count($this->game->players[0]->hand);
        $this->uses($coroner);
        $this->assertCount($before + 2, $this->game->players[0]->hand);
    }

    public function testOnlyWhatPaidForThisOneCounts(): void
    {
        $aristocrat = $this->creature(0, 'Sacrifice another creature: This creature gains indestructible until end of turn. If the sacrificed creature was a Human, put a +1/+1 counter on this creature.');
        $this->creature(0, '', 'Creature — Human');
        $this->uses($aristocrat);
        $this->assertSame(1, $this->game->objects[$aristocrat]->counters['+1/+1'] ?? 0);
        $this->creature(0, '', 'Creature — Elf');
        $this->uses($aristocrat);
        $this->assertSame(1, $this->game->objects[$aristocrat]->counters['+1/+1'] ?? 0, 'The Human was for the first.');
    }

    public function testWhatTheDiscardedCardWas(): void
    {
        $text = "As an additional cost to cast this spell, discard a card.\nDraw two cards. If the discarded card wasn't a land card, CARDNAME deals 2 damage to each opponent.";
        $this->game->players[0]->hand = [];
        $this->made(0, 'Land', '', [], GameObject::HAND);
        $this->casts($text);
        $this->assertSame(20, $this->life(1));
        $this->game->players[0]->hand = [];
        $this->made(0, 'Creature', '', [], GameObject::HAND);
        $this->casts($text);
        $this->assertSame(18, $this->life(1));
    }

    public function testExilingTheTargetUnderACondition(): void
    {
        $text = 'Tap target creature. If that creature is a Zombie, exile it.';
        [$elf, $zombie] = [$this->creature(1, '', 'Creature — Elf'), $this->creature(1, '', 'Creature — Zombie')];
        $this->casts($text, [$elf]);
        $this->casts($text, [$zombie]);
        $this->assertSame([GameObject::BATTLEFIELD, true, GameObject::EXILE], [$this->zone($elf), $this->game->objects[$elf]->tapped, $this->zone($zombie)]);
    }

    public function testCyclingASpell(): void
    {
        $spell = $this->made(0, 'Instant', "CARDNAME deals 3 damage to any target.\nCycling {0}\nWhen you cycle this card, it deals 6 damage to any target.", [], GameObject::HAND);
        $this->game->cycle(0, $spell);
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->settle();
        $this->assertSame([14, GameObject::GRAVEYARD], [$this->life(1), $this->zone($spell)]);
    }

    public function testExilingItselfAsItDies(): void
    {
        $dead = array_map(fn () => $this->made(0, 'Creature', '', [], GameObject::GRAVEYARD), range(1, 3));
        $monster = $this->creature(0, 'When this creature dies, exile it, then return two creature cards at random from your graveyard to the battlefield.');
        $this->casts('Destroy target creature.', [$monster]);
        $this->assertSame(GameObject::EXILE, $this->zone($monster));
        $this->assertCount(2, $this->within($dead, GameObject::BATTLEFIELD));
    }

    public function testRandomDiscardGrowsUnderACondition(): void
    {
        $text = 'Target opponent discards a card at random. If you control an artifact, that player discards two cards at random instead.';
        array_map(fn () => $this->made(1, 'Creature', '', [], GameObject::HAND), range(1, 4));
        $before = count($this->game->players[1]->hand);
        $this->casts($text, ['p:1']);
        $this->assertCount($before - 1, $this->game->players[1]->hand);
        $this->made(0, 'Artifact');
        $this->casts($text, ['p:1']);
        $this->assertCount($before - 3, $this->game->players[1]->hand);
    }
}
