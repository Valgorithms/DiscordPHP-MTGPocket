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
use MTGPocket\Tutorial\PracticeBot;

/**
 * What a spell or ability did `… this way`, and what follows from it.
 *
 * @covers \MTGPocket\Game\ThisWayText
 * @covers \MTGPocket\Game\Quantities
 */
final class ThisWayTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a spell for free, at these, and resolves what there is. */
    private function casts(string $text, array $targets = [], string $type = 'Sorcery', int $seat = 0, array $more = []): int
    {
        $id = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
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

    /** Chooses one of what is offered, or none. */
    private function picks(?int $card): void
    {
        $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $card);
        $this->settle();
    }

    private function creature(int $seat, int $power = 2, int $toughness = 2, string $text = '', string $type = 'Creature', array $more = []): int
    {
        return $this->made($seat, $type, $text, ['power' => (string) $power, 'toughness' => (string) $toughness] + $more);
    }

    /** Puts a card on top of a library. */
    private function onTop(string $type, int $seat = 0, array $more = []): int
    {
        $id = $this->made($seat, $type, '', $more, GameObject::LIBRARY);
        $library = &$this->game->players[$seat]->library;
        $library = [...array_values(array_diff($library, [$id])), $id];

        return $id;
    }

    private function inHand(int $seat = 0): int
    {
        return count($this->game->players[$seat]->hand);
    }

    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counters[$kind] ?? 0;
    }

    /** How many tokens of a type a player controls. */
    private function tokens(string $type, int $seat = 0): int
    {
        return count(array_filter($this->game->objects, fn (GameObject $one) => $one->definition()->isToken() && $one->zone === GameObject::BATTLEFIELD && $one->controller === $seat && in_array($type, $one->definition()->subtypes, true)));
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadStaysUnread(string $type, string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'nothing was dealt damage' => ['Sorcery', "Draw a card. Creatures dealt damage this way can't be regenerated this turn."],
            'not countered' => ['Sorcery', "Draw a card. If that spell is countered this way, exile it instead of putting it into its owner's graveyard."],
            'the card, not the creature' => ['Instant', "Choose target attacking or blocking creature. Scry 3, then reveal the top card of your library. This spell deals damage equal to that card's mana value to that creature."],
            'whom it is about' => ['Creature', 'At the beginning of your upkeep, this creature deals 1 damage to it.'],
            'what is destroyed' => ['Creature', 'At the beginning of your upkeep, destroy that creature.'],
        ];
    }

    public function testLifeLostIsGained(): void
    {
        $this->casts('Each opponent loses 3 life. You gain life equal to the life lost this way.');
        $this->assertSame([23, 17], [$this->life(0), $this->life(1)]);
        $this->made(0, 'Enchantment', '', ['manaCost' => '{B}{B}']);
        $this->made(0, 'Creature', 'When this creature enters, each opponent loses X life, where X is your devotion to black. You gain life equal to the life lost this way.', ['manaCost' => '{B}{B}'], GameObject::HAND);
        $gary = array_key_last($this->game->objects);
        $this->lands(0, 'Swamp', 2);
        $this->game->cast(0, $gary);
        $this->settle();
        $this->assertSame([27, 13], [$this->life(0), $this->life(1)], 'Its own two and the two of the enchantment.');
    }

    public function testDamageDealtIsWhatWasDealt(): void
    {
        $this->casts('CARDNAME deals 2 damage to each opponent. You gain life equal to the damage dealt this way.');
        $this->assertSame([22, 18], [$this->life(0), $this->life(1)]);
        $safe = $this->creature(1, 2, 2, 'Prevent all damage that would be dealt to this creature.');
        $this->casts('CARDNAME deals 2 damage to target creature. You gain life equal to the damage dealt this way.', [$safe]);
        $this->assertSame(22, $this->life(0), 'Nothing was dealt.');
    }

    public function testExcessDamage(): void
    {
        $text = 'CARDNAME deals 5 damage to target creature or planeswalker. Create a number of tapped Treasure tokens equal to the amount of excess damage dealt to that permanent this way.';
        $this->casts($text, [$this->creature(1, 2, 2)]);
        $this->assertSame(3, $this->tokens('Treasure'));
        $this->casts($text, [$this->creature(1, 2, 5)]);
        $this->assertSame(3, $this->tokens('Treasure'), 'No more than lethal.');
        $this->casts($text, [$this->made(1, 'Planeswalker', '[+1]: Draw a card.', ['loyalty' => '4'])]);
        $this->assertSame(4, $this->tokens('Treasure'), 'One more than its loyalty.');
    }

    public function testExcessDamageOfDeathtouch(): void
    {
        $biter = $this->creature(0, 3, 3, 'Deathtouch');
        $this->casts('Target creature you control deals damage equal to its power to target creature you don\'t control. Create a number of 1/1 green Elf Warrior creature tokens equal to the amount of excess damage dealt this way.', [$biter, $this->creature(1, 4, 4)]);
        $this->assertSame(2, $this->tokens('Elf'), 'One damage was lethal.');
    }

    public function testWhenItDealsExcessDamage(): void
    {
        $text = 'CARDNAME deals 4 damage to target creature. When it deals excess damage this way, destroy target artifact an opponent controls with mana value less than or equal to that amount of excess damage.';
        $cheap = $this->made(1, 'Artifact', '', ['manaCost' => '{1}']);
        $dear = $this->made(1, 'Artifact', '', ['manaCost' => '{3}']);
        $this->casts($text, [$this->creature(1, 2, 4)]);
        $this->assertSame([], $this->game->pendingTriggers ?? [], 'No excess, no trigger.');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($cheap));
        $this->casts($text, [$this->creature(1, 2, 3)]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($cheap), $this->zone($dear)]);
    }

    public function testATriggerKnowsTheExcessDamage(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature an opponent controls is dealt excess noncombat damage, you gain X life, where X is that excess damage.');
        $this->casts('CARDNAME deals 5 damage to target creature.', [$this->creature(1, 2, 2)]);
        $this->assertSame(23, $this->life(0));
        $this->casts('CARDNAME deals 2 damage to target creature.', [$this->creature(1, 2, 2)]);
        $this->assertSame(23, $this->life(0));
    }

    public function testWhetherAPlayerWasHit(): void
    {
        $text = 'CARDNAME deals 2 damage to any target. If a player is dealt damage this way, they discard a card.';
        $this->made(1, 'Land', '', [], GameObject::HAND);
        $cards = $this->inHand(1);
        $this->casts($text, [$this->creature(1, 2, 2)]);
        $this->assertSame($cards, $this->inHand(1));
        $this->casts($text, ['p:1']);
        $this->assertSame([$cards - 1, 18], [$this->inHand(1), $this->life(1)]);
    }

    public function testWhatIsHitCantBlock(): void
    {
        [$weak, $strong] = [$this->creature(1, 2, 2), $this->creature(1, 2, 5)];
        $this->casts("CARDNAME deals 2 damage to each creature. Creatures dealt damage this way can't block this turn.");
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($weak));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$strong], "can't block"));
        $later = $this->creature(1, 2, 5);
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$later], "can't block"));
        $this->casts("CARDNAME deals 1 damage to any target. A creature dealt damage this way can't block this turn.", [$later]);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$later], "can't block"));
        $this->casts("CARDNAME deals 1 damage to any target. A creature dealt damage this way can't block this turn.", ['p:1']);
        $this->assertSame(19, $this->life(1));
    }

    public function testWhatIsHitIsDestroyed(): void
    {
        $arrow = 'CARDNAME deals 1 damage to any target. If a Dragon is dealt damage this way, destroy it.';
        [$dragon, $elf] = [$this->creature(1, 5, 5, '', 'Creature — Dragon'), $this->creature(1, 5, 5, '', 'Creature — Elf')];
        $this->casts($arrow, [$dragon]);
        $this->casts($arrow, [$elf]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($dragon), $this->zone($elf)]);
    }

    public function testNeitherRegeneratesNorDies(): void
    {
        $troll = $this->creature(1, 2, 2, '{0}: Regenerate this creature.');
        $this->game->objects[$troll]->shields = 1;
        $this->casts("CARDNAME deals 3 damage to each creature and each player. Creatures dealt damage this way can't be regenerated this turn.");
        $this->assertSame([GameObject::GRAVEYARD, 17, 17], [$this->zone($troll), $this->life(0), $this->life(1)]);
        $bear = $this->creature(1, 2, 2);
        $this->casts('CARDNAME deals 1 damage to each creature. If a creature dealt damage this way would die this turn, exile it instead.');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
        $this->casts('Destroy target creature.', [$bear]);
        $this->assertSame(GameObject::EXILE, $this->zone($bear), 'For the rest of the turn.');
    }

    public function testEachControllerOfWhatWasDestroyed(): void
    {
        $this->creature(0);
        $this->creature(1);
        $this->creature(1);
        $safe = $this->creature(1, 2, 2, 'Indestructible');
        $this->casts('Destroy all creatures. For each creature destroyed this way, its controller creates a 3/3 green Centaur creature token.');
        $this->assertSame([1, 2, GameObject::BATTLEFIELD], [$this->tokens('Centaur'), $this->tokens('Centaur', 1), $this->zone($safe)]);
        $token = array_values(array_filter($this->game->objects, fn (GameObject $one) => $one->definition()->isToken() && $one->controller === 1))[0]->id;
        $this->casts('Exile target creature. For each creature exiled this way, its controller creates a 2/2 green Boar creature token.', [$token]);
        $this->assertSame([0, 1], [$this->tokens('Boar'), $this->tokens('Boar', 1)], 'A token counts too.');
    }

    public function testYoursThatWereDestroyed(): void
    {
        $this->creature(0);
        $this->creature(0);
        $this->creature(1);
        $this->casts('Destroy all creatures. You gain life equal to the number of creatures you controlled that were destroyed this way.');
        $this->assertSame(22, $this->life(0));
    }

    public function testIfThatCreatureDies(): void
    {
        $priest = $this->creature(0, 1, 1, '{0}: Destroy target creature. If that creature dies this way, draw a card.');
        $cards = $this->inHand();
        $this->uses($priest, [$this->creature(1, 1, 1, 'Indestructible')]);
        $this->assertSame($cards, $this->inHand());
        $this->uses($priest, [$this->creature(1)]);
        $this->assertSame($cards + 1, $this->inHand());
    }

    /** @dataProvider wheres */
    public function testWhereACounteredSpellGoes(string $said, string $zone): void
    {
        $spell = $this->made(1, 'Sorcery', 'You gain 1 life.', [], GameObject::HAND);
        $this->game->active = 1;
        $this->game->priority = 1;
        $this->game->cast(1, $spell);
        $this->casts("Counter target spell. If that spell is countered this way, {$said} instead of into that player's graveyard.", ["s:{$this->game->stack[0]['id']}"], 'Instant');
        $this->assertSame([$zone, 20], [$this->zone($spell), $this->life(1)]);
        if ($zone === GameObject::LIBRARY) {
            $library = $this->game->players[1]->library;
            $this->assertSame($spell, end($library), 'On top.');
        }
    }

    public static function wheres(): array
    {
        return [
            'hand' => ["put it into its owner's hand", GameObject::HAND],
            'library' => ["put it on top of its owner's library", GameObject::LIBRARY],
        ];
    }

    public function testAFlashedBackSpellIsExiledAndACopyIsGone(): void
    {
        $remand = "Counter target spell. If that spell is countered this way, put it into its owner's hand instead of into that player's graveyard.";
        $spell = $this->made(0, 'Sorcery', "You gain 1 life.\nFlashback {0}", [], GameObject::GRAVEYARD);
        $this->game->priority = 0;
        $this->game->cast(0, $spell, 0, [], 'fb');
        $this->casts($remand, ["s:{$this->game->stack[0]['id']}"], 'Instant');
        $this->assertSame(GameObject::EXILE, $this->zone($spell));
        $cards = $this->inHand();
        $gain = $this->made(0, 'Instant', 'You gain 1 life.', [], GameObject::HAND);
        $copies = $this->made(0, 'Instant', 'Copy target spell.', [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $gain);
        $this->game->cast(0, $copies, 0, ["s:{$this->game->stack[0]['id']}"]);
        $this->resolveOne();
        $this->assertCount(2, $this->game->stack);
        $copy = $this->game->stack[1];
        $this->casts($remand, ["s:{$copy['id']}"], 'Instant');
        $this->assertSame([$cards, 21], [$this->inHand(), $this->life(0)], 'The copy is nowhere; the spell resolved.');
    }

    public function testOnlyAPermanentSpellIsExiled(): void
    {
        $text = "Counter target spell. If a permanent spell is countered this way, exile it instead of putting it into its owner's graveyard.";
        foreach (['Artifact' => GameObject::EXILE, 'Instant' => GameObject::GRAVEYARD] as $type => $zone) {
            $spell = $this->made(0, $type, $type === 'Instant' ? 'You gain 1 life.' : '', [], GameObject::HAND);
            $this->game->priority = 0;
            $this->game->cast(0, $spell);
            $this->casts($text, ["s:{$this->game->stack[0]['id']}"], 'Instant');
            $this->assertSame($zone, $this->zone($spell), $type);
        }
    }

    public function testWhenYouDiscardANonlandCard(): void
    {
        $text = "Draw a card, then discard a card. When you discard a nonland card this way, CARDNAME deals damage equal to that card's mana value to target creature.";
        $target = $this->creature(1, 2, 9);
        $this->game->players[0]->hand = [];
        $this->onTop('Land');
        $this->casts($text);
        $this->assertSame(0, $this->game->objects[$target]->damage, 'A land.');
        $this->onTop('Artifact', 0, ['manaCost' => '{4}']);
        $this->casts($text);
        $this->assertSame(4, $this->game->objects[$target]->damage);
    }

    public function testIfYouTakeNoneOfTheMilledCards(): void
    {
        $text = "When this creature enters, mill two cards. You may put a noncreature, nonland card from among the cards milled this way into your hand. If you don't, put a +1/+1 counter on this creature.";
        foreach ([['Land', 'Creature', 1], ['Land', 'Artifact', 0]] as [$one, $two, $counters]) {
            $this->onTop($one);
            $other = $this->onTop($two);
            $id = $this->casts($text, [], 'Creature', 0, ['power' => '1', 'toughness' => '1']);
            if ($counters === 0) {
                $this->game->take(0, [$other]);
                $this->settle();
            }
            $this->assertSame([$counters, $counters === 1 ? GameObject::GRAVEYARD : GameObject::HAND], [$this->counters($id), $this->zone($other)]);
        }
    }

    public function testCardsPutIntoAGraveyard(): void
    {
        $this->onTop('Land', 1);
        $this->onTop('Creature', 1);
        $this->onTop('Creature', 1);
        $cards = $this->inHand();
        $this->casts('Target player mills three cards. You draw a card for each creature card put into their graveyard this way.', ['p:1']);
        $this->assertSame($cards + 2, $this->inHand());
        $this->casts('Destroy target artifact. You gain 1 life for each card put into a graveyard this way.', [$this->made(1, 'Artifact')]);
        $this->assertSame(21, $this->life(0));
    }

    public function testCountersRemoved(): void
    {
        $bottle = $this->made(0, 'Artifact', '{0}: Remove all charge counters from this artifact. You gain 2 life for each charge counter removed this way.');
        $this->game->objects[$bottle]->addCounters('charge', 3);
        $this->game->objects[$bottle]->addCounters('oil', 1);
        $this->uses($bottle);
        $this->assertSame([26, 0, 1], [$this->life(0), $this->counters($bottle, 'charge'), $this->counters($bottle, 'oil')]);
        $this->uses($bottle);
        $this->assertSame(26, $this->life(0));
        // As a cost, too, and none that were removed before.
        $jar = $this->made(0, 'Artifact', 'Remove two oil counters from this artifact: You gain 1 life for each oil counter removed this way.');
        $this->game->objects[$jar]->addCounters('oil', 5);
        $this->uses($jar);
        $this->uses($jar);
        $this->assertSame([30, 1], [$this->life(0), $this->counters($jar, 'oil')]);
    }

    public function testTapsAnyNumberUntilItStops(): void
    {
        $mine = [$this->creature(0), $this->creature(0), $this->creature(0)];
        $this->creature(1);
        $this->casts('Tap any number of untapped creatures you control. You gain 4 life for each creature tapped this way.');
        $this->assertSame($mine, $this->game->choiceAwaiting()['cards']);
        $this->picks($mine[1]);
        $this->restore();
        $this->assertSame([$mine[0], $mine[2]], $this->game->choiceAwaiting()['cards']);
        $this->picks($mine[0]);
        $this->picks(null);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([28, false], [$this->life(0), $this->game->objects[$mine[2]]->tapped]);
    }

    public function testSacrificesAnyNumberAndCountsThem(): void
    {
        $lands = $this->lands(0, 'Forest', 3);
        $cards = $this->inHand();
        $this->casts('Sacrifice any number of lands, then draw that many cards.');
        $this->picks($lands[0]);
        $this->picks($lands[2]);
        $this->picks(null);
        $this->assertSame([$cards + 2, GameObject::BATTLEFIELD], [$this->inHand(), $this->zone($lands[1])]);
        $this->casts('Sacrifice any number of lands, then draw that many cards.');
        $this->picks(null);
        $this->assertSame($cards + 2, $this->inHand());
    }

    public function testUpToTwoAndNoneTwice(): void
    {
        $mine = [$this->creature(0), $this->creature(0), $this->creature(0)];
        $this->casts("Untap up to two creatures you control.");
        $this->picks($mine[0]);
        $this->assertSame([$mine[1], $mine[2]], $this->game->choiceAwaiting()['cards'], 'Not the same one again.');
        $this->picks($mine[1]);
        $this->assertNull($this->game->choiceAwaiting());
    }

    public function testThePracticeBotTapsAllAndGivesUpNothing(): void
    {
        $mine = [$this->creature(0), $this->creature(0)];
        $this->casts('Tap any number of untapped creatures you control. You gain 4 life for each creature tapped this way.');
        PracticeBot::act($this->game, 0);
        PracticeBot::act($this->game, 0);
        $this->settle();
        $this->assertSame(28, $this->life(0));
        $this->casts('Sacrifice any number of creatures. You gain 4 life for each creature sacrificed this way.');
        PracticeBot::act($this->game, 0);
        $this->settle();
        $this->assertSame([28, GameObject::BATTLEFIELD], [$this->life(0), $this->zone($mine[0])]);
    }

    public function testTheOneAnEventIsAboutIsHitOrDestroyed(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a creature an opponent controls enters, CARDNAME deals 2 damage to it.');
        [$mine, $theirs] = [
            $this->casts('', [], 'Creature', 0, ['power' => '2', 'toughness' => '2']),
            $this->made(1, 'Creature', '', ['power' => '2', 'toughness' => '2'], GameObject::HAND),
        ];
        $this->game->active = 1;
        $this->game->priority = 1;
        $this->game->cast(1, $theirs);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($mine), $this->zone($theirs)]);
        $this->made(0, 'Enchantment', 'Whenever a creature is dealt damage, destroy it.');
        $giant = $this->creature(1, 5, 5);
        $this->casts('CARDNAME deals 1 damage to target creature.', [$giant], 'Instant');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($giant));
    }

    public function testItDealsDamageToItself(): void
    {
        $elemental = $this->creature(0, 2, 4, '{0}: This creature deals 2 damage to any target and 3 damage to itself.');
        $this->uses($elemental, ['p:1']);
        $this->assertSame([18, 3], [$this->life(1), $this->game->objects[$elemental]->damage]);
        $crank = $this->creature(1, 3, 5);
        $this->casts('Target creature deals damage equal to its power to itself.', [$crank]);
        $this->assertSame(3, $this->game->objects[$crank]->damage);
    }

    public function testThePowerOfTheCreatureTapped(): void
    {
        $wagon = $this->creature(0, 0, 3, 'Tap an untapped creature you control: This creature gets +X/+0 until end of turn, where X is the power of the creature tapped this way.');
        $this->creature(0, 1, 1);
        $strong = $this->creature(0, 4, 4);
        $this->uses($wagon);
        $this->assertSame([4, true], [$this->game->power($this->game->objects[$wagon]), $this->game->objects[$strong]->tapped]);
    }
}
