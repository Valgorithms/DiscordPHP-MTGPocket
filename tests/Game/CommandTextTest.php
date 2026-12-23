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

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Emblems, the monarch, and what a card says for a while of what players may
 * do: cast as though it had flash, not lose, not have spells countered.
 *
 * @covers \MTGPocket\Game\CommandText
 * @covers \MTGPocket\Game\CommandZone
 */
final class CommandTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a card for free, at these, and resolves what there is. */
    private function casts(string $type, string $text = '', array $targets = [], array $more = [], int $seat = 0): int
    {
        $id = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->settle();

        return $id;
    }

    /** Gives a player an emblem, as a planeswalker's last ability does. */
    private function emblem(string $says, int $seat = 0): GameObject
    {
        $walker = $this->made($seat, 'Legendary Planeswalker — Tester', "−2: You get an emblem with \"{$says}\"", ['loyalty' => '2']);
        $this->game->priority = $seat;
        $this->game->activate($seat, $walker, 0);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($walker));
        $emblems = $this->game->emblems($seat);
        $this->assertNotSame([], $emblems);

        return end($emblems);
    }

    private function creature(int $seat = 0, string $text = '', string $type = 'Creature', array $more = []): int
    {
        return $this->made($seat, $type, $text, $more);
    }

    /** What stats a permanent has now. */
    private function stats(int $id): string
    {
        return "{$this->game->power($this->game->objects[$id])}/{$this->game->toughness($this->game->objects[$id])}";
    }

    private function assertRefused(\Closure $does, string $why): void
    {
        try {
            $does();
        } catch (GameException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail($why);
    }

    /** Attacks with these, blocked by none, and deals the damage. */
    private function hitsWith(array $attackers, int $seat = 0): void
    {
        foreach ($attackers as $id) {
            $this->game->objects[$id]->sick = false;
        }
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers($seat, $attackers);
        for ($i = 0; $i < 20 && $this->game->step !== Step::EndCombat && $this->game->step !== Step::PostcombatMain; $i++) {
            if ($this->game->decision(1 - $seat) === 'block') {
                $this->game->declareBlockers(1 - $seat, []);

                continue;
            }
            $this->game->pass($this->game->priority);
        }
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadStaysUnread(string $type, string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'an ability to activate' => ['Sorcery', 'You get an emblem with "{T}, Sacrifice a creature: Draw a card."'],
            'a keyword of a creature' => ['Sorcery', 'You get an emblem with "Flying."'],
            'what the engine does not know' => ['Sorcery', 'You get an emblem with "Your opponents can\'t untap more permanents than you control during their untap steps."'],
            'half an emblem' => ['Sorcery', 'You get an emblem with "Creatures you control get +1/+1" and "Coins you flip land on their edge."'],
            'a rule no one asks for' => ['Instant', "Until end of turn, players can't look at their hands."],
            'what depends on a target' => ['Instant', 'You may cast this spell as though it had flash if it targets a commander.'],
            'a rule about a later condition' => ['Instant', 'If X is 5 or more, this spell can\'t be countered and the damage can\'t be prevented.'],
        ];
    }

    public function testAnEmblemGivesCreaturesABonusForTheRestOfTheGame(): void
    {
        $mine = $this->creature();
        $theirs = $this->creature(1);
        $emblem = $this->emblem('Creatures you control get +2/+2 and have flying.');
        $later = $this->creature();
        $this->assertSame(['4/4', '4/4', '2/2'], array_map($this->stats(...), [$mine, $later, $theirs]));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$later], 'flying'));
        $this->assertSame(GameObject::COMMAND, $emblem->zone);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->restore();
        $this->assertSame('4/4', $this->stats($mine));
    }

    public function testAnEmblemIsNoPermanentAndNoCard(): void
    {
        $emblem = $this->emblem('Creatures you control get +2/+2 and have flying.');
        $this->assertNotContains($emblem->id, $this->game->battlefield);
        $this->assertSame([], $this->game->commandCards(0));
        $this->assertNotContains($emblem->id, $this->game->playableCards(0));
        $this->assertRefused(fn () => $this->casts('Instant', 'Destroy target permanent.', [$emblem->id]), 'An emblem was destroyed.');
        $side = new \ReflectionMethod(MatchMessageBuilder::class, 'side');
        $this->assertStringContainsString("{$emblem->name()}: Creatures you control get +2/+2", $side->invoke(null, $this->game, 0));
    }

    public function testAnEmblemTriggers(): void
    {
        $this->emblem('At the beginning of your end step, create a 1/1 white Cat creature token with lifelink.');
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertCount(1, $this->game->permanents(0));
        $this->passUntil(Step::End, 2);
        $this->settle();
        $this->assertCount(1, $this->game->permanents(0), 'Only at the end of its owner\'s turn.');
    }

    public function testAnEmblemDealsDamageItself(): void
    {
        $this->emblem('Whenever you cast a spell, this emblem deals 5 damage to any target.');
        $id = $this->made(0, 'Sorcery', 'You gain 1 life.', [], GameObject::HAND);
        $this->game->cast(0, $id);
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->settle();
        $this->assertSame([21, 15], [$this->life(0), $this->life(1)]);
    }

    public function testAnOpponentGetsTheEmblemThatHurtsThem(): void
    {
        $this->casts('Sorcery', 'Each opponent gets an emblem with "At the beginning of your upkeep, this emblem deals 1 damage to you."');
        $this->assertCount(1, $this->game->emblems(1));
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->assertSame([20, 19], [$this->life(0), $this->life(1)]);
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertSame([20, 19], [$this->life(0), $this->life(1)]);
    }

    public function testAnEmblemGivesAnAbilityInQuotesInsideTheQuote(): void
    {
        $mountain = $this->battlefield(0, 'Mountain');
        $this->game->objects[$mountain]->sick = false;
        $this->emblem("Mountains you control have '{T}: This land deals 1 damage to any target.'");
        $this->game->priority = 0;
        $this->game->activate(0, $mountain, 0, ['p:1']);
        $this->settle();
        $this->assertSame(19, $this->life(1));
    }

    public function testTwoEmblemsInOneHoldBoth(): void
    {
        $artifact = $this->creature(0, '', 'Artifact Creature');
        $this->casts('Sorcery', 'You get an emblem with "Artifact creatures you control get +1/+1" and "Artifact spells you cast cost {1} less to cast."');
        $this->assertSame('3/3', $this->stats($artifact));
        $this->casts('Artifact', '', [], ['manaCost' => '{1}']);
        $this->addToAssertionCount(1);
    }

    public function testAnEmblemForbidsWhatItSays(): void
    {
        $this->casts('Sorcery', 'You get an emblem with "Your opponents can\'t cast noncreature spells."');
        $this->assertRefused(fn () => $this->casts('Instant', 'You gain 1 life.', [], [], 1), 'It was cast all the same.');
        $this->casts('Instant', 'You gain 1 life.');
        $this->assertSame(21, $this->life(0));
    }

    public function testAnEmblemLetsAPlayerKeepTheirHandAndPlayFromTheGraveyard(): void
    {
        $this->casts('Sorcery', 'You get an emblem with "You have no maximum hand size."');
        for ($i = 0; $i < 9; $i++) {
            $this->hand(0, 'Forest');
        }
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertGreaterThan(8, count($this->game->players[0]->hand));
        $land = $this->made(0, 'Land', '{T}: Add {G}.', [], GameObject::GRAVEYARD);
        $this->assertNotContains($land, $this->game->playableCards(0));
        $this->casts('Sorcery', 'You get an emblem with "You may play lands and cast permanent spells from your graveyard."');
        $this->assertContains($land, $this->game->playableCards(0));
    }

    public function testDamagePreventedByAnEmblem(): void
    {
        $this->casts('Sorcery', 'You get an emblem with "If a source would deal damage to you or a planeswalker you control, prevent all but 1 of that damage."');
        $this->casts('Instant', 'Fixture deals 4 damage to target player.', ['p:0'], ['name' => 'Fixture'], 1);
        $this->assertSame(19, $this->life(0));
        $this->casts('Instant', 'Fixture deals 4 damage to target player.', ['p:1'], ['name' => 'Fixture']);
        $this->assertSame(16, $this->life(1));
    }

    public function testTheMonarchDrawsAndLosesTheCrownInCombat(): void
    {
        $this->casts('Creature', 'When this creature enters, you become the monarch.');
        $this->assertSame(0, $this->game->monarch());
        $before = count($this->game->players[0]->hand);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertCount($before + 1, $this->game->players[0]->hand);
        $attacker = $this->creature(1);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->hitsWith([$attacker], 1);
        $this->settle();
        $this->assertSame(1, $this->game->monarch());
        $this->assertCount(1, $this->game->emblems(), 'There is one monarch.');
        $theirs = count($this->game->players[1]->hand);
        $this->passUntil(Step::End, 2);
        $this->settle();
        $this->assertCount($theirs + 1, $this->game->players[1]->hand);
    }

    public function testWhatWaitsForTheMonarch(): void
    {
        $this->made(0, 'Enchantment', 'Whenever you become the monarch, you gain 3 life.');
        $lord = $this->creature(0, "As long as you're the monarch, this creature gets +2/+0.");
        $this->made(0, 'Enchantment', "Whenever an opponent becomes the monarch, that player loses 2 life.\nWhen you cast a spell, if there is no monarch, you gain 1 life.");
        $this->assertSame('2/2', $this->stats($lord));
        $this->casts('Sorcery', 'You become the monarch.');
        $this->assertSame(24, $this->life(0));
        $this->assertSame('4/2', $this->stats($lord));
        // Already the monarch: nothing happens.
        $this->casts('Sorcery', 'You become the monarch.');
        $this->assertSame(24, $this->life(0));
        $this->casts('Sorcery', 'Target player becomes the monarch.', ['p:1']);
        $this->assertSame([24, 18], [$this->life(0), $this->life(1)]);
        $this->assertSame('2/2', $this->stats($lord));
        $this->assertSame(1, $this->game->monarch());
    }

    public function testNobodyGainsLifeThisTurn(): void
    {
        $this->casts('Instant', "Players can't gain life this turn.");
        $this->casts('Instant', 'You gain 3 life.');
        $this->assertSame(20, $this->life(0));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([], $this->game->emblems());
        $this->casts('Instant', 'You gain 3 life.');
        $this->assertSame(23, $this->life(0));
    }

    public function testCreaturesThatEnterLaterCantBlockEither(): void
    {
        $this->casts('Sorcery', "Creatures with power 2 or less can't block this turn.");
        $weak = $this->creature(1);
        $strong = $this->creature(1, '', 'Creature', ['power' => '3']);
        $attacker = $this->creature();
        $this->game->objects[$attacker]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        for ($i = 0; $i < 6 && $this->game->decision(1) !== 'block'; $i++) {
            $this->game->pass($this->game->priority);
        }
        $this->assertRefused(fn () => $this->game->declareBlockers(1, [$weak => $attacker]), 'It blocked.');
        $this->game->declareBlockers(1, [$strong => $attacker]);
        $this->assertTrue(true);
    }

    public function testUntilYourNextTurnEndsAsThatTurnBegins(): void
    {
        $this->casts('Sorcery', "Until your next turn, creatures can't attack you.");
        $attacker = $this->creature(1);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertCount(1, $this->game->emblems(0));
        $this->game->objects[$attacker]->sick = false;
        $this->assertNotContains($attacker, array_map(fn (GameObject $o) => $o->id, $this->game->attackCandidates()));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame([], $this->game->emblems());
    }

    public function testMoreLandsThisTurn(): void
    {
        $this->casts('Sorcery', 'You may play up to two additional lands this turn.');
        for ($i = 0; $i < 3; $i++) {
            $this->game->playLand(0, $this->hand(0, 'Forest'));
        }
        $this->assertRefused(fn () => $this->game->playLand(0, $this->hand(0, 'Forest')), 'A fourth land.');
    }

    public function testDamageLeavesOneLife(): void
    {
        $this->made(0, 'Enchantment', 'If you control a creature, damage that would reduce your life total to less than 1 reduces it to 1 instead.');
        $creature = $this->creature();
        $this->casts('Instant', 'Fixture deals 30 damage to target player.', ['p:0'], ['name' => 'Fixture'], 1);
        $this->assertSame(1, $this->life(0));
        $this->assertFalse($this->game->players[0]->lost);
        $this->casts('Instant', 'Destroy target creature.', [$creature]);
        $this->casts('Instant', 'Fixture deals 30 damage to target player.', ['p:0'], ['name' => 'Fixture'], 1);
        $this->assertTrue($this->game->players[0]->lost);
    }

    public function testAPlayerWhoCantLoseThisTurnLosesAfterIt(): void
    {
        $this->casts('Instant', "You can't lose the game this turn and your opponents can't win the game this turn. Until end of turn, damage that would reduce your life total to less than 1 reduces it to 1 instead.");
        $this->casts('Instant', 'Fixture deals 30 damage to target player.', ['p:0'], ['name' => 'Fixture'], 1);
        $this->assertSame(1, $this->life(0));
        $this->casts('Instant', 'Target player loses 5 life.', ['p:0'], [], 1);
        $this->assertSame(-4, $this->life(0));
        $this->assertFalse($this->game->players[0]->lost);
        for ($i = 0; $i < 20 && ! $this->game->players[0]->lost; $i++) {
            $this->passOnce();
        }
        $this->assertTrue($this->game->players[0]->lost, 'It is over with the turn.');
    }

    private function passOnce(): void
    {
        if ($this->game->decision($this->game->active) === 'attack') {
            $this->game->declareAttackers($this->game->active, []);
        } elseif ($this->game->priority !== null) {
            $this->game->pass($this->game->priority);
        }
    }

    /** @dataProvider flashes */
    public function testSpellsCastAsThoughTheyHadFlash(string $says, string $type, bool $may): void
    {
        $this->made(0, 'Enchantment', $says);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->priority = 0;
        $id = $this->made(0, $type, $type === 'Sorcery' ? 'You gain 1 life.' : '', [], GameObject::HAND);
        if ($may) {
            $this->game->cast(0, $id);
            $this->settle();
            $this->assertNotSame(GameObject::HAND, $this->zone($id));
        } else {
            $this->assertRefused(fn () => $this->game->cast(0, $id), $says);
        }
    }

    public static function flashes(): array
    {
        return [
            ['You may cast spells as though they had flash.', 'Artifact', true],
            ['You may cast sorcery spells as though they had flash.', 'Sorcery', true],
            ['You may cast sorcery spells as though they had flash.', 'Creature', false],
            ['You may cast sorcery spells and Dragon spells as though they had flash.', 'Creature — Dragon', true],
            ['You may cast sorcery spells and Dragon spells as though they had flash.', 'Creature — Elf', false],
            ['Any player may cast creature spells as though they had flash.', 'Creature', true],
            ['As long as an opponent has cast a spell this turn, you may cast spells as though they had flash.', 'Creature', false],
        ];
    }

    public function testFlashForAFeeIsPaidOnlyWhenItIsNeeded(): void
    {
        $text = 'You may cast this spell as though it had flash if you pay {2} more to cast it.';
        $this->lands(0, 'Forest', 2);
        $this->made(0, 'Creature', $text, [], GameObject::HAND);
        $now = $this->made(0, 'Creature', $text, [], GameObject::HAND);
        $later = $this->made(0, 'Creature', $text, [], GameObject::HAND);
        $this->game->cast(0, $now);
        $this->settle();
        $untapped = fn () => count(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isLand() && ! $o->tapped));
        $this->assertSame(2, $untapped());
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->priority = 0;
        $this->game->cast(0, $later);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($later));
        $this->assertSame(0, $untapped());
    }

    public function testFlashUnderACondition(): void
    {
        $text = 'You may cast this spell as though it had flash if you control a Faerie.';
        $this->passUntil(Step::PrecombatMain, 2);
        $id = $this->made(0, 'Creature', $text, [], GameObject::HAND);
        $this->game->priority = 0;
        $this->assertRefused(fn () => $this->game->cast(0, $id), 'There is no Faerie.');
        $this->creature(0, '', 'Creature — Faerie');
        $this->game->cast(0, $id);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($id));
    }

    /** @dataProvider certain */
    public function testSpellsThatCantBeCountered(string $says, string $type, bool $stays): void
    {
        $this->made(0, 'Enchantment', $says);
        $id = $this->made(0, $type, $type === 'Sorcery' ? 'You gain 1 life.' : '', [], GameObject::HAND);
        $this->game->cast(0, $id);
        $counter = $this->made(1, 'Instant', 'Counter target spell.', [], GameObject::HAND);
        $this->game->priority = 1;
        $this->game->cast(1, $counter, 0, ["s:{$this->game->stack[0]['id']}"]);
        $this->settle();
        $this->assertSame($stays, $type === 'Sorcery' ? $this->life(0) === 21 : $this->zone($id) === GameObject::BATTLEFIELD);
    }

    public static function certain(): array
    {
        return [
            ["Creature spells you control can't be countered.", 'Creature', true],
            ["Creature spells you control can't be countered.", 'Sorcery', false],
            ["Creature and enchantment spells you control can't be countered.", 'Enchantment', true],
            ["Spells can't be countered.", 'Sorcery', true],
            ["Spells and abilities can't be countered.", 'Sorcery', true],
            ["Creature spells you control with power 5 or greater can't be countered.", 'Creature', false],
        ];
    }

    public function testASpellThatIsCertainWithEnoughInTheGraveyard(): void
    {
        $text = "Spell mastery — If there are two or more instant and/or sorcery cards in your graveyard, this spell can't be countered.\nYou gain 1 life.";
        foreach ([20, 21] as $expected) {
            $id = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
            $this->game->priority = 0;
            $this->game->cast(0, $id);
            $counter = $this->made(1, 'Instant', 'Counter target spell.', [], GameObject::HAND);
            $this->game->priority = 1;
            $this->game->cast(1, $counter, 0, ["s:{$this->game->stack[0]['id']}"]);
            $this->settle();
            $this->assertSame($expected, $this->life(0));
            $this->made(0, 'Instant', 'Draw a card.', [], GameObject::GRAVEYARD);
        }
    }

    public function testSpellsFromTheHandForFree(): void
    {
        $this->made(0, 'Enchantment', 'You may cast spells from your hand without paying their mana costs.');
        $id = $this->made(0, 'Creature', '', ['manaCost' => '{7}{G}'], GameObject::HAND);
        $ways = array_column(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $id), 'how');
        $this->assertCount(1, $ways, 'It can be cast only for free.');
        $this->game->cast(0, $id, 0, [], $ways[0]);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($id));
    }
}
