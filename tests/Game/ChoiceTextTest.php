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

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\ObjectText;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/**
 * A color, a type, a number, a word or an ability that a player chooses,
 * as something enters or resolves.
 *
 * @covers \MTGPocket\Game\ChoiceText
 * @covers \MTGPocket\Game\WordChoices
 */
final class ChoiceTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a free card, and resolves everything until someone must choose. */
    private function casts(string $type, string $text = '', array $targets = [], int $seat = 0, array $more = []): int
    {
        $id = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, array_map(fn (int $one) => "o:{$one}", $targets));
        $this->settle();

        return $id;
    }

    private function uses(int $id, int $index = 0, array $targets = []): void
    {
        $seat = $this->game->objects[$id]->controller;
        $this->game->priority = $seat;
        $this->game->activate($seat, $id, $index, array_map(fn (int $one) => "o:{$one}", $targets));
        $this->settle();
    }

    /** Answers the choice of a word, and resolves what follows. */
    private function choose(string $word, int $seat = 0): void
    {
        $this->game->chooseWord($seat, $this->game->choiceAwaiting()['id'], $word);
        $this->settle();
    }

    private function has(int $id, string $keyword): bool
    {
        return $this->game->hasKeyword($this->game->objects[$id], $keyword);
    }

    /** @return int[] */
    private function stats(int $id): array
    {
        return [$this->game->power($this->game->objects[$id]), $this->game->toughness($this->game->objects[$id])];
    }

    /** What a spell or ability of `$source` can be aimed at. */
    private function canAimAt(int $source, int $target): bool
    {
        return in_array("o:{$target}", array_column($this->game->targetOptions($this->game->objects[$source]->controller, 'creature', null, $source), 'target'), true)
            || in_array("o:{$target}", $this->game->targetOptions($this->game->objects[$source]->controller, 'creature', null, $source), true);
    }

    /** @dataProvider wordings */
    public function testWordingsAreReadWhole(string $type, string $text, string $has): void
    {
        $card = new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']);
        $this->assertSame([], $card->unsupported, $text);
        $this->assertStringContainsString($has, str_replace('\\', '', (string) json_encode([$card->chooses, $card->keywords, $card->anthem, $card->effects, $card->triggered, $card->activated, $card->costRules ?? null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $text);
    }

    public static function wordings(): array
    {
        return [
            ['Artifact', "As this artifact enters, choose a card type other than creature or land.\nSpells you cast of the chosen type cost {1} less to cast.", '"card type Artifact|Battle|Enchantment|Instant|Planeswalker|Sorcery"'],
            ['Artifact', "As this artifact enters, choose Elemental, Elf, or Giant.\nWhenever a permanent you control of the chosen type enters, you gain 1 life.", '"type Elemental|Elf|Giant"'],
            ['Enchantment', "As this enchantment enters, choose Island or Swamp.\nWhenever a land of the chosen type an opponent controls becomes tapped, you gain 1 life.", '"word Island|Swamp"'],
            ['Creature', "As this creature enters, choose odd or even.\nThis creature has protection from each mana value of the chosen quality.", 'protection from {parity_is_chosen}'],
            ['Creature', 'Hexproof from artifacts, creatures, and enchantments', 'hexproof from {artifact|creature|enchantment}'],
            ['Creature', 'Hexproof from each color', 'hexproof from {not:colorless}'],
            ['Creature', 'Hexproof from monocolored', 'hexproof from {monocolored}'],
            ['Sorcery', "Choose a number between 0 and 3. Destroy all creatures with power greater than or equal to the chosen number.", '"number 0|1|2|3"'],
            ['Sorcery', 'Choose creature or land. Reveal the top four cards of your library. Put all cards of the chosen type revealed this way into your hand and the rest into your graveyard.', '"card type Creature|Land"'],
            ['Sorcery', 'Choose a permanent type. Return all cards of the chosen type from your graveyard to your hand.', '"card type Artifact|Battle|Creature|Enchantment|Land|Planeswalker"'],
            ['Instant', 'Target creature gains protection from artifacts or from the color of your choice until end of turn.', 'choose one: protection from artifacts|protection from white'],
            ['Creature', 'At the beginning of combat on each opponent\'s turn, tap target creature that player controls.', 'opponent_combat'],
            ['Land', "{T}: Choose a color. Add one mana of that color for each different power among creatures you control.", '"how":"one"'],
        ];
    }

    public function testWhatIsNotUnderstoodIsLeftUnread(): void
    {
        foreach ([
            'Choose a color or colors. Destroy all creatures of the chosen color.',
            'Target creature gains your choice of flying or a nice hat until end of turn.',
            "Choose a flavor. Destroy all creatures of the chosen flavor.",
            'Creatures you control gain hexproof from everything nice until end of turn.',
        ] as $text) {
            $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Sorcery', 'text' => $text, 'manaCost' => '{1}']))->unsupported, $text);
        }
    }

    public function testATypeIsChosenBeforeAPermanentEnters(): void
    {
        $elf = $this->made(0, 'Creature — Elf');
        $this->made(0, 'Creature — Elf');
        $goblin = $this->made(0, 'Creature — Goblin');
        $theirs = $this->made(1, 'Creature — Dragon');
        $banner = $this->casts('Artifact', "As this artifact enters, choose a creature type.\nCreatures you control of the chosen type get +1/+1.");
        $this->assertNotSame(GameObject::BATTLEFIELD, $this->zone($banner));
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['word', 'type', 0, ['Elf', 'Goblin', 'Dragon']], [$choice['type'], $choice['why'], $choice['seat'], $choice['options']]);
        foreach ([[1, $choice['id'], 'Elf'], [0, $choice['id'] + 1, 'Elf'], [0, $choice['id'], 'Island'], [0, $choice['id'], 'Elf|Goblin'], [0, $choice['id'], ''], [0, $choice['id'], 'None']] as $wrong) {
            try {
                $this->game->chooseWord(...$wrong);
                $this->fail('Not an answer: '.json_encode($wrong));
            } catch (GameException) {
                $this->assertSame($choice, $this->game->choiceAwaiting());
            }
        }
        $this->choose('elf');
        $this->assertSame([GameObject::BATTLEFIELD, 'Elf'], [$this->zone($banner), $this->game->objects[$banner]->chosen]);
        $this->assertSame([[3, 3], [2, 2], [2, 2]], [$this->stats($elf), $this->stats($goblin), $this->stats($theirs)]);
        $shifter = $this->made(0, 'Creature — Shapeshifter', 'Changeling');
        $this->assertSame([3, 3], $this->stats($shifter), 'It has every creature type.');
    }

    /** One that nobody has seen can be named, such as for tokens still to come. */
    public function testATypeNobodyHas(): void
    {
        $this->casts('Artifact', "As this artifact enters, choose a creature type.\nCreatures of the chosen type get -1/-1.");
        $this->choose('assembly-worker');
        $this->assertSame([1, 1], $this->stats($this->made(1, 'Artifact Creature — Assembly-Worker')));
    }

    public function testAColorChosenByAnAura(): void
    {
        $bear = $this->made(0, 'Creature');
        $red = $this->made(1, 'Creature', '{0}: Target creature gets -1/-1 until end of turn.', ['manaCost' => '{R}', 'colors' => ['R']]);
        $blue = $this->made(1, 'Creature', '', ['manaCost' => '{U}', 'colors' => ['U']]);
        $this->casts('Enchantment — Aura', "Enchant creature\nAs this Aura enters, choose a color.\nEnchanted creature has protection from the chosen color. This effect doesn't remove this Aura.", [$bear], 0);
        $this->choose('R');
        $this->assertSame([false, true], [$this->canAimAt($red, $bear), $this->canAimAt($blue, $bear)]);
        $this->assertSame('protection from red', ObjectText::say('protection from {hued_is_R}'));
    }

    /** The color is for this once: the next time another can be chosen. */
    public function testAColorChosenAsAnAbilityResolves(): void
    {
        $mother = $this->made(0, 'Creature', '{0}: Target creature you control gains protection from the color of your choice until end of turn.');
        $red = $this->made(1, 'Creature', '', ['manaCost' => '{R}', 'colors' => ['R']]);
        $black = $this->made(1, 'Creature', '', ['manaCost' => '{B}', 'colors' => ['B']]);
        $this->made(1, 'Creature', '', ['manaCost' => '{B}', 'colors' => ['B']]);
        $this->uses($mother, 0, [$mother]);
        $this->assertSame('B', $this->game->choiceAwaiting()['options'][0], 'What the opponent has most of is offered first.');
        $this->choose('R');
        $this->assertSame([false, true], [$this->canAimAt($red, $mother), $this->canAimAt($black, $mother)]);
        $this->uses($mother, 0, [$mother]);
        $this->choose('B');
        $this->assertSame([false, false], [$this->canAimAt($red, $mother), $this->canAimAt($black, $mother)]);
        $this->assertNull($this->game->objects[$mother]->chosen);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertTrue($this->canAimAt($red, $mother));
    }

    public function testNoChoiceWhenTheTargetIsGone(): void
    {
        $mother = $this->made(0, 'Creature', '{0}: Target creature you control gains protection from the color of your choice until end of turn.');
        $bear = $this->made(0, 'Creature');
        $this->game->activate(0, $mother, 0, ["o:{$bear}"]);
        $bolt = $this->made(1, 'Instant', 'Destroy target creature.', [], GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $bolt, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([], $this->game->stack);
    }

    public function testHexproofFromAColorStopsOnlyOpponents(): void
    {
        $guard = $this->made(0, 'Creature', "{0}: Choose a color. This creature gains hexproof from that color until end of turn and can't be blocked by creatures of that color this turn.");
        $mine = $this->made(0, 'Creature', '', ['manaCost' => '{R}', 'colors' => ['R']]);
        $theirs = $this->made(1, 'Creature', '', ['manaCost' => '{R}', 'colors' => ['R']]);
        $other = $this->made(1, 'Creature', '', ['manaCost' => '{G}', 'colors' => ['G']]);
        $this->uses($guard);
        $this->choose('R');
        $this->assertSame([true, false, true], [$this->canAimAt($mine, $guard), $this->canAimAt($theirs, $guard), $this->canAimAt($other, $guard)]);
        $this->passUntil(Step::DeclareAttackers, 1);
        $this->game->declareAttackers(0, [$guard]);
        $this->settle();
        $this->passUntil(Step::DeclareBlockers);
        try {
            $this->game->declareBlockers(1, [$theirs => $guard]);
            $this->fail('A red creature blocked it.');
        } catch (GameException) {
        }
        $this->game->declareBlockers(1, [$other => $guard]);
        $this->assertSame([$other => $guard], $this->game->blockers);
    }

    public function testAKeywordOfYourChoice(): void
    {
        $golem = $this->made(0, 'Artifact Creature', '{0}: This creature gains your choice of flying, trample, or haste until end of turn.');
        $this->uses($golem);
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['ability', ['flying', 'trample', 'haste']], [$choice['why'], $choice['options']]);
        try {
            $this->game->chooseWord(0, $choice['id'], 'hexproof');
            $this->fail('Not one of them.');
        } catch (GameException) {
        }
        $this->choose('trample');
        $this->assertSame([false, true, false], array_map(fn (string $keyword) => $this->has($golem, $keyword), ['flying', 'trample', 'haste']));
    }

    /** One choice for both of them. */
    public function testBothGainTheSame(): void
    {
        $bear = $this->made(0, 'Creature');
        $brawler = $this->made(0, 'Creature', 'Whenever this creature attacks, this creature and up to one other target creature you control both gain your choice of first strike or lifelink until end of turn.');
        $this->passUntil(Step::DeclareAttackers, 1);
        $this->game->declareAttackers(0, [$brawler]);
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, ["o:{$bear}"]);
        }
        $this->settle();
        $this->choose('lifelink');
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([true, true, false], [$this->has($bear, 'lifelink'), $this->has($brawler, 'lifelink'), $this->has($bear, 'first strike')]);
    }

    public function testACounterOfYourChoice(): void
    {
        $bear = $this->made(0, 'Creature');
        $this->casts('Instant', 'Put your choice of a flying counter or a reach counter on target creature.', [$bear]);
        $this->choose('reach');
        $this->assertSame([0, 1], [$this->game->objects[$bear]->counter('flying'), $this->game->objects[$bear]->counter('reach')]);

        $giraffe = $this->casts('Creature', 'This creature enters with your choice of a reach counter or a vigilance counter on it.');
        $this->assertNotSame(GameObject::BATTLEFIELD, $this->zone($giraffe));
        $this->choose('vigilance');
        $this->assertSame([false, true], [$this->has($giraffe, 'reach'), $this->has($giraffe, 'vigilance')]);

        $dancer = $this->casts('Creature', 'This creature enters with your choice of two different counters on it from among menace, deathtouch, and lifelink.');
        $this->choose('menace and lifelink');
        $this->assertSame([true, false, true], array_map(fn (string $keyword) => $this->has($dancer, $keyword), ['menace', 'deathtouch', 'lifelink']));
    }

    public function testWhatItEntersAs(): void
    {
        $text = 'As this creature enters, it becomes your choice of a 3/3 creature, a 2/2 creature with flying, or a 1/6 creature with defender.';
        $plasma = $this->casts('Creature — Shapeshifter', $text, [], 0, ['power' => '0', 'toughness' => '0']);
        $this->choose('1/6 creature with defender');
        $this->assertSame([1, 6], $this->stats($plasma));
        $this->assertTrue($this->has($plasma, 'defender'));
        $this->assertContains('Shapeshifter', $this->game->objects[$plasma]->definition()->subtypes);
    }

    /** A Siege has the ability of the clan that was chosen, and not the other. */
    public function testASiege(): void
    {
        $text = "As this enchantment enters, choose Khans or Dragons.\n• Khans — At the beginning of your upkeep, you gain 3 life.\n• Dragons — Whenever a creature you control enters, each opponent loses 1 life.";
        $this->casts('Enchantment', $text);
        $this->assertSame(['Khans', 'Dragons'], $this->game->choiceAwaiting()['options']);
        $this->choose('Dragons');
        $this->casts('Creature');
        $this->assertSame([20, 19], [$this->life(0), $this->life(1)]);
        $this->casts('Enchantment', $text);
        $this->choose('Khans');
        $this->casts('Creature');
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)]);
        $this->passUntil(Step::Draw, 3);
        $this->assertSame([23, 18], [$this->life(0), $this->life(1)]);
    }

    public function testANumber(): void
    {
        [$small, $big] = [$this->made(0, 'Creature'), $this->made(1, 'Creature', '', ['power' => '4', 'toughness' => '4'])];
        $this->casts('Sorcery', 'Choose a number between 0 and 10. Destroy all creatures with power greater than or equal to the chosen number.');
        $this->choose('3');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($small), $this->zone($big)]);

        $this->casts('Creature', "As this creature enters, choose a number.\nNoncreature spells with mana value equal to the chosen number can't be cast.");
        $this->choose('0');
        $spell = $this->made(1, 'Instant', '', [], GameObject::HAND);
        $creature = $this->made(1, 'Creature', 'Flash', [], GameObject::HAND);
        $this->game->priority = 1;
        $this->assertSame([false, true], [$this->game->canCast(1, $spell), $this->game->canCast(1, $creature)]);
    }

    public function testOddOrEven(): void
    {
        [$two, $three] = [$this->made(1, 'Creature', '', ['manaCost' => '{2}']), $this->made(1, 'Creature', '', ['manaCost' => '{3}'])];
        $this->casts('Sorcery', 'Choose odd or even. Exile each creature with mana value of the chosen quality.');
        $this->choose('Odd');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::EXILE], [$this->zone($two), $this->zone($three)]);
    }

    /** The type is used in everything that follows, and only cards of that type are taken. */
    public function testCardsOfTheChosenType(): void
    {
        $graveyard = array_map(fn (string $type) => $this->made(0, $type, '', [], GameObject::GRAVEYARD), ['Creature — Elf', 'Creature — Goblin', 'Creature — Elf Goblin', 'Artifact']);
        $this->casts('Sorcery', 'Choose a creature type. Return all creature cards of the chosen type from your graveyard to the battlefield. Creatures you control of that type gain haste until end of turn.');
        $this->choose('Goblin');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), $graveyard));
        $this->assertTrue($this->has($graveyard[1], 'haste'));

        foreach (['Land', 'Instant', 'Creature'] as $type) {
            $top[] = $this->made(0, $type, '', [], GameObject::LIBRARY);
        }
        $this->casts('Sorcery', 'Choose land or nonland. Reveal cards from the top of your library until you reveal a card of the chosen kind. Put that card into your hand and the rest on the bottom of your library in a random order.');
        $this->choose('Land');
        $this->assertSame([GameObject::HAND, GameObject::LIBRARY, GameObject::LIBRARY], array_map($this->zone(...), $top));
    }

    public function testDestroyWhatIsNotOfTheType(): void
    {
        [$elf, $goblin, $mine] = [$this->made(1, 'Creature — Elf'), $this->made(1, 'Creature — Goblin'), $this->made(0, 'Creature — Human Elf')];
        $this->casts('Sorcery', "Choose a creature type. Destroy all creatures that aren't of the chosen type.");
        $this->choose('Elf');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$elf, $goblin, $mine]));
    }

    public function testBecomingAnotherTypeOrColor(): void
    {
        $illusion = $this->made(0, 'Creature — Illusion', "{0}: This creature becomes the creature type of your choice until end of turn.\n{0}: This creature becomes the color of your choice until end of turn.");
        $land = $this->made(1, 'Land — Forest');
        $this->uses($illusion);
        $this->choose('Dragon');
        $this->assertSame(['Dragon'], $this->game->objects[$illusion]->definition()->subtypes);
        $this->uses($illusion, 1);
        $this->choose('G');
        $this->assertSame([['Dragon'], ['G']], [$this->game->objects[$illusion]->definition()->subtypes, $this->game->objects[$illusion]->definition()->colors]);
        $this->casts('Instant', 'Target land becomes the basic land type of your choice until end of turn.', [$land]);
        $this->choose('Island');
        $this->assertSame(['U'], $this->game->manaSources(1)[$land]['colors']);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([['Illusion'], ['G']], [$this->game->objects[$illusion]->definition()->subtypes, $this->game->manaSources(1)[$land]['colors']]);
    }

    public function testManaOfTheChosenColor(): void
    {
        $forest = $this->made(0, 'Land — Forest');
        $this->casts('Enchantment — Aura', "Enchant Forest\nAs this Aura enters, choose a color.\nWhenever enchanted Forest is tapped for mana, its controller adds an additional one mana of the chosen color.", [$forest]);
        $this->choose('W');
        $spell = $this->made(0, 'Instant', 'You gain 5 life.', ['manaCost' => '{W}{G}'], GameObject::HAND);
        $wrong = $this->made(0, 'Instant', 'You gain 5 life.', ['manaCost' => '{U}{G}'], GameObject::HAND);
        $this->game->priority = 0;
        $this->assertSame([true, false], [$this->game->canCast(0, $spell), $this->game->canCast(0, $wrong)]);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame(25, $this->life(0));
    }

    public function testSpellsOfTheChosenColorAndType(): void
    {
        $this->casts('Artifact', "As this artifact enters, choose a color.\nWhenever a player casts a spell of the chosen color, you may gain 1 life.");
        $this->choose('R');
        $this->casts('Instant', '', [], 1, ['colors' => ['R']]);
        $this->assertSame('optional_cost', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->casts('Instant', '', [], 1, ['colors' => ['U']]);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(21, $this->life(0));

        $this->casts('Artifact', "As this artifact enters, choose artifact, creature, enchantment, instant, or sorcery.\nSpells you cast of the chosen type cost {1} less to cast.");
        $this->choose('Sorcery');
        $sorcery = $this->made(0, 'Sorcery', '', ['manaCost' => '{1}'], GameObject::HAND);
        $instant = $this->made(0, 'Instant', '', ['manaCost' => '{1}'], GameObject::HAND);
        $this->game->priority = 0;
        $this->assertSame([true, false], [$this->game->canCast(0, $sorcery), $this->game->canCast(0, $instant)]);
    }

    public function testTheChosenPlayerIsTheOpponent(): void
    {
        $this->made(1, 'Instant', '', [], GameObject::HAND);
        $this->casts('Artifact', "As this artifact enters, choose an opponent.\nAt the beginning of the chosen player's upkeep, this artifact deals X damage to that player, where X is 3 minus the number of cards in their hand.");
        $this->assertNull($this->game->choiceAwaiting(), 'There is one opponent.');
        $this->passUntil(Step::Draw, 2);
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)]);
        $this->passUntil(Step::Draw, 3);
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)]);
    }

    public function testDuringTheOpponentsCombat(): void
    {
        $bear = $this->made(1, 'Creature');
        $this->made(0, 'Enchantment', "At the beginning of combat on each opponent's turn, tap target creature that player controls.");
        $this->passUntil(Step::BeginCombat, 1);
        $this->assertSame([], $this->game->stack);
        $this->passUntil(Step::BeginCombat, 2);
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, ["o:{$bear}"]);
        }
        $this->settle();
        $this->assertTrue($this->game->objects[$bear]->tapped);
    }

    /** A delayed ability remembers what was chosen when it was made. */
    public function testWhatIsDoneLaterKnowsTheChoice(): void
    {
        [$elf, $goblin] = [$this->made(0, 'Creature — Elf'), $this->made(0, 'Creature — Goblin')];
        $this->casts('Sorcery', 'Choose a creature type. At the beginning of the next end step, destroy all creatures of the chosen type.');
        $this->choose('Elf');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($elf));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($elf), $this->zone($goblin)]);
    }

    /** Leaving and coming back is a new object, with a new choice. */
    public function testChoosingAgainAfterItComesBack(): void
    {
        $siege = $this->casts('Artifact', "As this artifact enters, choose a color.\nCreatures you control of the chosen color get +1/+1.");
        $this->choose('W');
        $this->casts('Instant', "Exile target artifact, then return it to the battlefield under its owner's control.", [$siege]);
        $this->assertSame('color', $this->game->choiceAwaiting()['why'] ?? null);
        $this->choose('U');
        $this->assertSame('U', $this->game->objects[$siege]->chosen);
    }

    public function testThePracticeBotAnswers(): void
    {
        $this->made(0, 'Creature — Elf');
        $this->casts('Artifact', "As this artifact enters, choose a creature type.\nCreatures you control of the chosen type get +1/+1.");
        (new PracticeBot())->act($this->game, 0);
        $this->assertNull($this->game->choiceAwaiting());
    }

    /** A saved choice that could not have been asked is refused. */
    public function testSavedChoicesAreChecked(): void
    {
        $this->casts('Creature', '{0}: This creature gains your choice of flying or haste until end of turn.');
        $this->uses(array_key_last($this->game->objects));
        foreach ([['why' => 'smell'], ['options' => []], ['options' => [1]], ['oneOf' => null], ['any' => 'yes'], ['why' => 'color']] as $wrong) {
            $saved = $this->saved();
            $saved['pendingChoice'] = array_replace($saved['pendingChoice'], $wrong);
            try {
                Game::fromArray($saved);
                $this->fail('Loaded: '.json_encode($wrong));
            } catch (GameException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
