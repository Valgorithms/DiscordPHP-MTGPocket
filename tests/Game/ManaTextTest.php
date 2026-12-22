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

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Mana\ManaPool;
use MTGPocket\Game\Step;

/**
 * What makes mana, what that mana can be spent on, and choosing its color.
 *
 * @covers \MTGPocket\Game\ManaText
 * @covers \MTGPocket\Game\ManaSources
 * @covers \MTGPocket\Game\WordChoices
 */
final class ManaTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function held(string $type, string $cost, string $text = '', array $more = [], string $zone = GameObject::HAND): int
    {
        return $this->made(0, $type, $text, $more + ['manaCost' => $cost], $zone);
    }

    private function can(int $card): bool
    {
        $this->game->priority = 0;

        return $this->game->canCast(0, $card);
    }

    private function cast(int $card, array $targets = []): void
    {
        $this->game->priority = 0;
        $this->game->cast(0, $card, 0, $targets);
        $this->settle();
    }

    private function tapped(int $id): bool
    {
        return $this->game->objects[$id]->tapped;
    }

    private function pool(int $seat = 0): string
    {
        return (string) $this->game->players[$seat]->manaPool;
    }

    private function says(string $word): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['word', 'mana'], [$choice['type'], $choice['why']]);
        $this->restore();
        $this->game->chooseWord($choice['seat'], $choice['id'], $word);
        $this->settle();
    }

    /** @dataProvider limits */
    public function testManaIsSpentOnlyOnWhatTheCardSays(string $limit, array $can, array $not): void
    {
        $this->made(0, 'Artifact', "{T}: Add {C}{C}. Spend this mana only {$limit}.");
        foreach ([[$can, true], [$not, false]] as [$cards, $fits]) {
            foreach ($cards as [$type, $cost, $text]) {
                $this->assertSame($fits, $this->can($this->held($type, $cost, $text)), "{$type} {$cost} {$text}");
            }
        }
    }

    public static function limits(): array
    {
        $bear = ['Creature — Bear', '{2}', ''];
        $dragon = ['Creature — Dragon', '{2}', 'Flying'];
        $rock = ['Artifact', '{2}', '{T}: Add {C}.'];
        $spell = ['Instant', '{2}', 'You gain 3 life.'];

        return [
            'a type' => ['to cast creature spells', [$bear, $dragon], [$rock, $spell]],
            'a subtype' => ['to cast Dragon spells or activate abilities of Dragons', [$dragon], [$bear, $rock, $spell]],
            'two types' => ['to cast instant or sorcery spells', [$spell], [$bear, $rock]],
            'not a type' => ['to cast a noncreature spell', [$rock, $spell], [$bear]],
            'an X' => ['on costs that contain {X}', [['Sorcery', '{X}{1}', 'You gain X life.']], [$spell]],
            'abilities only' => ['to activate abilities', [], [$bear, $rock, $spell]],
            'any spell' => ['to cast spells', [$bear, $rock, $spell], []],
            'one or the other' => ['to cast spells with mana value 5 or greater or spells with {X} in their mana costs', [['Sorcery', '{X}{1}', 'You gain X life.']], [$bear]],
        ];
    }

    public function testManaForTheAbilitiesOfSomeSources(): void
    {
        $this->made(0, 'Artifact', '{T}: Add {C}. Spend this mana only to cast an artifact spell or activate an ability of an artifact source.');
        $rock = $this->made(0, 'Artifact', '{1}: You gain 1 life.');
        $bear = $this->made(0, 'Creature — Bear', '{1}: You gain 1 life.');
        $this->assertSame([true, false], [$this->game->canActivate(0, $rock, 0), $this->game->canActivate(0, $bear, 0)]);
        $this->game->activate(0, $rock, 0);
        $this->settle();
        $this->assertSame(21, $this->life(0));
    }

    public function testALandWithTwoAbilitiesIsUsedInOneOfThem(): void
    {
        $land = $this->made(0, 'Land', "{T}: Add {C}.\n{T}: Add one mana of any color. Spend this mana only to cast a Dragon spell.");
        [$dragon, $bear, $rock] = [$this->held('Creature — Dragon', '{R}'), $this->held('Creature — Bear', '{G}'), $this->held('Artifact', '{1}')];
        $this->assertSame([true, false, true], [$this->can($dragon), $this->can($bear), $this->can($rock)]);
        $this->cast($dragon);
        $this->assertSame([GameObject::BATTLEFIELD, true, ''], [$this->zone($dragon), $this->tapped($land), $this->pool()]);
    }

    public function testMoreManaForSomeSpells(): void
    {
        $temples = [];
        for ($i = 0; $i < 3; $i++) {
            $temples[] = $this->made(0, 'Land', "{T}: Add {C}.\n{T}: Add {C}{C}. Spend this mana only to cast colorless Eldrazi spells.");
        }
        [$eldrazi, $bear] = [$this->held('Creature — Eldrazi', '{5}'), $this->held('Creature — Bear', '{5}')];
        $this->assertSame([true, false], [$this->can($eldrazi), $this->can($bear)]);
        $this->cast($eldrazi);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($eldrazi));
        // Six mana for five: what is left can be spent on such spells only.
        $this->assertSame([[true, true, true], '{C}*'], [array_map($this->tapped(...), $temples), $this->pool()]);
        $this->assertSame([false, true], [$this->can($this->held('Creature — Bear', '{1}')), $this->can($small = $this->held('Creature — Eldrazi', '{1}'))]);
        $this->cast($small);
        $this->assertSame([GameObject::BATTLEFIELD, ''], [$this->zone($small), $this->pool()]);
    }

    public function testManaOfTheColorsOfOtherCards(): void
    {
        $orchard = $this->made(0, 'Land', '{T}: Add one mana of any color that a land an opponent controls could produce.');
        $sources = fn () => array_intersect_key($this->game->manaSources(0)[$orchard] ?? ['colors' => []], ['colors' => 1])['colors'];
        $this->assertSame([], $sources());
        $this->battlefield(1, 'Island');
        $this->made(1, 'Land', "{T}: Add {C}.\n{T}: Add {B}. Activate only if you control a creature.");
        $this->assertSame(['U'], $sources());
        $this->made(1, 'Creature — Bear');
        $this->assertContains('U', $sources());
    }

    public function testManaOfAnyTypeALandMakes(): void
    {
        $pool = $this->made(0, 'Land', '{T}: Add one mana of any type that a land you control could produce.');
        $this->assertArrayNotHasKey($pool, $this->game->manaSources(0));
        $this->made(0, 'Land', '{T}: Add {C}.');
        $this->battlefield(0, 'Forest');
        $this->assertSame(['G', 'C'], $this->game->manaSources(0)[$pool]['colors']);
    }

    public function testOneManaOfEachColorAmongPermanents(): void
    {
        $elder = $this->made(0, 'Artifact Creature — Elf', '{T}: For each color among permanents you control, add one mana of that color.', ['colors' => ['G', 'W']]);
        $this->game->objects[$elder]->sick = false;
        $this->made(0, 'Creature — Goblin', '', ['colors' => ['R']]);
        $this->cast($spell = $this->held('Sorcery', '{W}{R}{G}', 'You gain 4 life.'));
        $this->assertSame([24, GameObject::GRAVEYARD], [$this->life(0), $this->zone($spell)]);
    }

    public function testTwoManaOfDifferentColors(): void
    {
        $this->made(0, 'Artifact', '{T}: Add two mana of different colors.');
        $this->assertSame([false, true, true], [$this->can($this->held('Sorcery', '{W}{W}', 'You gain 4 life.')), $this->can($this->held('Sorcery', '{W}{B}', 'You gain 4 life.')), $this->can($this->held('Sorcery', '{1}{G}', 'You gain 4 life.'))]);
    }

    public function testWhatManaCosts(): void
    {
        $hall = $this->made(0, 'Land', '{T}, Pay 3 life: Add {C}.');
        $mine = $this->made(0, 'Land', "This land enters with three mining counters on it.\n{T}, Remove a mining counter from this land: Add one mana of any color. If there are no mining counters on this land, sacrifice it.");
        $this->game->objects[$mine]->counters['mining'] = 1;
        $hub = $this->made(0, 'Land', "{T}: Add {C}.\n{T}, Pay {E}: Add one mana of any color.");
        $this->cast($this->held('Artifact', '{1}'));
        $this->assertSame([20, false, false, true], [$this->life(0), $this->tapped($hall), $this->tapped($mine), $this->tapped($hub)]);
        $this->assertFalse($this->can($this->held('Sorcery', '{G}{G}', 'You gain 4 life.')));
        $this->cast($this->held('Sorcery', '{1}{G}', 'You gain 4 life.'));
        $this->assertSame([21, GameObject::GRAVEYARD], [$this->life(0), $this->zone($mine)]);
        $this->game->objects[$hub]->tapped = false;
        $this->assertFalse($this->can($green = $this->held('Sorcery', '{G}', 'You gain 4 life.')));
        $this->game->players[0]->energy = 1;
        $this->cast($green);
        $this->assertSame([25, 0], [$this->life(0), $this->game->players[0]->energy]);
    }

    public function testALandThatStaysTappedForATurn(): void
    {
        $land = $this->made(0, 'Land', "{T}: Add {C}.\n{T}: Add {G} or {W}. This land doesn't untap during your next untap step.");
        $this->cast($this->held('Artifact', '{1}'));
        $this->passUntil(Step::Upkeep, $this->game->turn + 2);
        $this->assertFalse($this->tapped($land));
        $this->passUntil(Step::PrecombatMain);
        $this->cast($this->held('Sorcery', '{G}', 'You gain 4 life.'));
        $this->passUntil(Step::Upkeep, $this->game->turn + 2);
        $this->assertTrue($this->tapped($land));
        $this->passUntil(Step::Upkeep, $this->game->turn + 2);
        $this->assertFalse($this->tapped($land));
    }

    public function testMoreInsteadWhenTheOthersAreThere(): void
    {
        $tower = $this->made(0, "Land — Urza's Tower", "{T}: Add {C}. If you control an Urza's Mine and an Urza's Power-Plant, add {C}{C}{C} instead.");
        $this->made(0, "Land — Urza's Mine", '');
        $this->assertSame(1, $this->game->manaSources(0)[$tower]['count']);
        $this->made(0, "Land — Urza's Power-Plant", '');
        $this->assertSame(3, $this->game->manaSources(0)[$tower]['count']);
    }

    public function testAnotherColorAfterPlayingALand(): void
    {
        $river = $this->made(0, 'Land', '{T}: Add {U}. If you played a land this turn, add {B} instead.');
        $this->assertSame(['U'], $this->game->manaSources(0)[$river]['colors']);
        $this->game->playLand(0, $this->hand(0, 'Forest'));
        $this->restore();
        $this->assertSame(['B'], $this->game->manaSources(0)[$river]['colors']);
    }

    public function testWhatIsUsedUpIsUsedLast(): void
    {
        $vein = $this->made(0, 'Land', "{T}: Add {C}.\n{T}, Sacrifice this land: Add {C}{C}.");
        $this->cast($this->held('Artifact', '{1}'));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($vein));
        $this->game->objects[$vein]->tapped = false;
        $this->cast($this->held('Artifact', '{2}'));
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($vein));
    }

    public function testAnAbilityThatCostsManaIsPaidByOthers(): void
    {
        $this->lands(0, 'Island', 1);
        $wizard = $this->made(0, 'Artifact', '{U}, {T}: Add {C}{C}{C}.');
        $this->assertSame([true, false], [$this->can($rock = $this->held('Artifact', '{3}')), $this->can($this->held('Artifact', '{4}'))]);
        $this->cast($rock);
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($rock), $this->tapped($wizard)]);
    }

    public function testWhatTheManaDoesToTheSpell(): void
    {
        $this->made(0, 'Land', "{T}: Add {C}.\n{T}: Add one mana of any color. Spend this mana only to cast a creature spell, and that spell can't be countered.");
        $bear = $this->held('Creature — Bear', '{G}');
        $this->game->cast(0, $bear);
        $counter = $this->made(1, 'Instant', 'Counter target spell.', [], GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $counter, 0, ['s:'.$this->game->stack[0]['id']]);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($bear));
    }

    /** @dataProvider riders */
    public function testWhatItEntersWith(string $does, bool $haste, int $power): void
    {
        $this->made(0, 'Artifact', "{T}: Add {R}. If that mana is spent on a Dragon creature spell, {$does}.");
        $this->cast($dragon = $this->held('Creature — Dragon', '{R}'));
        $object = $this->game->objects[$dragon];
        $this->assertSame([$haste, $power], [$this->game->hasKeyword($object, 'haste'), $this->game->power($object)]);
        $this->made(0, 'Artifact', "{T}: Add {R}. If that mana is spent on a Dragon creature spell, {$does}.");
        $this->cast($goblin = $this->held('Creature — Goblin', '{R}'));
        $this->assertSame([false, 2], [$this->game->hasKeyword($this->game->objects[$goblin], 'haste'), $this->game->power($this->game->objects[$goblin])]);
    }

    public static function riders(): array
    {
        return [
            'haste' => ['it gains haste until end of turn', true, 2],
            'a counter' => ['that creature enters with an additional +1/+1 counter on it', false, 3],
        ];
    }

    public function testAColorIsChosenAsATriggerResolves(): void
    {
        $this->cast($this->held('Creature — Snake', '{0}', 'When this creature enters, add one mana of any color.'));
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([['W', 'U', 'B', 'R', 'G'], 'word', null], [$choice['options'], $this->game->decision(0), $this->game->decision(1)]);
        foreach ([[1, $choice['id'], 'W'], [0, $choice['id'] + 1, 'W'], [0, $choice['id'], 'C']] as [$seat, $id, $word]) {
            try {
                $this->game->chooseWord($seat, $id, $word);
                $this->fail('An illegal answer is taken.');
            } catch (GameException) {
                $this->assertSame('', $this->pool());
            }
        }
        $this->says('B');
        $this->assertSame('{B}', $this->pool());
    }

    public function testEachManaOfAnyCombinationIsChosen(): void
    {
        $this->cast($this->held('Creature — Dragon', '{0}', 'When this creature enters, add three mana in any combination of {R} and/or {G}.'));
        $this->says('R');
        $this->says('G');
        $this->says('R');
        $this->assertSame([null, '{R}{R}{G}'], [$this->game->choiceAwaiting(), $this->pool()]);
    }

    public function testManaThatIsNotLostAsStepsEnd(): void
    {
        $this->cast($this->held('Creature — Dragon', '{0}', "When this creature enters, add {R}{R}. Until end of turn, you don't lose this mana as steps and phases end."));
        $this->game->players[0]->manaPool->add('G');
        $this->passUntil(Step::BeginCombat);
        $this->assertSame('{R}{R}', $this->pool());
        $this->restore();
        $this->passUntil(Step::Upkeep, $this->game->turn + 1);
        $this->assertSame('', $this->pool());
    }

    public function testAManaAbilityDoesNotUseTheStack(): void
    {
        $prism = $this->made(0, 'Artifact', 'Remove a charge counter from this artifact: Add one mana of any color.');
        $watcher = $this->made(0, 'Enchantment', "Whenever you activate an ability that isn't a mana ability, you gain 5 life.");
        $this->game->objects[$prism]->counters['charge'] = 1;
        $spell = $this->made(1, 'Instant', 'You gain 2 life.', [], GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $spell);
        $this->game->pass(1);
        $this->game->activate(0, $prism, 0);
        $this->assertCount(1, $this->game->stack);
        $this->restore();
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'U');
        $this->assertSame([1, 0, '{U}', 0, []], [count($this->game->stack), $this->game->priority, $this->pool(), $this->game->objects[$prism]->counter('charge'), $this->game->pendingTriggers]);
        $this->assertSame([20, GameObject::BATTLEFIELD], [$this->life(0), $this->zone($watcher)]);
    }

    public function testACardExiledFromTheHandForMana(): void
    {
        $ape = $this->held('Creature — Ape Spirit', '{2}{R}', 'Exile this card from your hand: Add {R}.');
        $this->game->activate(0, $ape, 0);
        $this->settle();
        $this->assertSame([GameObject::EXILE, '{R}'], [$this->zone($ape), $this->pool()]);
    }

    /** @dataProvider tapping */
    public function testTappingAddsMore(string $text, string $land, array $can, array $not): void
    {
        $this->made(0, 'Enchantment', $text);
        $this->battlefield(0, $land);
        foreach ([[$can, true], [$not, false]] as [$costs, $fits]) {
            foreach ($costs as $cost) {
                $this->assertSame($fits, $this->can($this->held('Sorcery', $cost, 'You gain 4 life.')), $cost);
            }
        }
    }

    public static function tapping(): array
    {
        return [
            'one of a kind' => ['Whenever you tap a Swamp for mana, add an additional {B}.', 'Swamp', ['{1}{B}', '{B}{B}'], ['{2}{B}']],
            'another land' => ['Whenever you tap a Swamp for mana, add an additional {B}.', 'Forest', ['{G}'], ['{1}{G}']],
            'the same type' => ['Whenever you tap a land for mana, add one mana of any type that land produced.', 'Forest', ['{G}{G}'], ['{G}{U}', '{3}']],
            'another color' => ['Whenever you tap a land for mana, add {G}.', 'Island', ['{G}{U}'], ['{U}{U}']],
        ];
    }

    public function testManaMadeInOnePieceMayBeLimited(): void
    {
        $this->cast($this->held('Creature — Cleric', '{0}', 'When this creature enters, add {U}{R}. Spend this mana only to cast instant and sorcery spells.'));
        $this->assertSame('{U}*{R}*', $this->pool());
        $this->assertSame([true, false], [$this->can($this->held('Instant', '{U}{R}', 'You gain 4 life.')), $this->can($this->held('Creature — Bear', '{1}'))]);
    }

    public function testThePanelAsksForAColor(): void
    {
        $this->assertSame(array_keys(Game::WORDS), array_keys((new \ReflectionClassConstant(MatchMessageBuilder::class, 'WORDS'))->getValue()));
    }

    public function testAPoolIsSavedAndBrokenOnesAreRejected(): void
    {
        $pool = new ManaPool(['G' => 2]);
        $pool->addLimited('R', 1, 7, ['cast {creature}'], [], true);
        $this->assertSame([3, '{G}{G}{R}*'], [ManaPool::fromArray($pool->toArray())->total(), (string) ManaPool::fromArray($pool->toArray())]);
        $this->assertSame([2, 3], [$pool->usable(fn () => false)->total(), $pool->usable(fn () => true)->total()]);
        $this->assertSame([['G' => 1], [0 => 1]], $pool->split(['G' => 1, 'R' => 1], fn () => true));
        $this->expectException(\InvalidArgumentException::class);
        ManaPool::fromArray(['limited' => [['type' => 'R', 'amount' => 'many']]]);
    }

    /** @dataProvider unread */
    public function testWhatItDoesNotKnowStaysUnread(string $type, string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Unread', 'type' => $type, 'text' => $text, 'manaCost' => '{0}']))->unsupported);
    }

    public static function unread(): array
    {
        return [
            'a limit' => ['Artifact', '{T}: Add {C}. Spend this mana only on Tuesdays.'],
            'a color' => ['Artifact', '{T}: Add one mana of any color you have never seen.'],
            'a rider' => ['Artifact', '{T}: Add {C}. If that mana is spent on a creature spell, that creature learns to dance.'],
            'an amount' => ['Artifact', '{T}: Add X mana of any one color.'],
        ];
    }
}
