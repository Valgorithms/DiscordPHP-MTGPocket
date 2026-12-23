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
use MTGPocket\Tutorial\PracticeBot;

/**
 * Costs that nobody can pay with life or creatures, counters taken off by
 * choice, lands that lose all but their mana abilities, and other small
 * wordings of single cards.
 *
 * @covers \MTGPocket\Game\CounterText
 * @covers \MTGPocket\Game\StandingText
 * @covers \MTGPocket\Game\StackText
 * @covers \MTGPocket\Game\WordingText
 */
final class BriefWordingsTest extends CopyTestCase
{
    private function main(): void
    {
        $this->passUntil(Step::PrecombatMain);
    }

    private function says(string $option, int $seat = 0): void
    {
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    /** Answers how many counters come off, one question after another. */
    private function takes(int ...$numbers): void
    {
        foreach ($numbers as $n) {
            $this->assertSame('word', $this->game->decision(0));
            $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], (string) $n);
            $this->settle();
        }
    }

    private function aims(int|string ...$targets): void
    {
        $this->assertNotNull($this->game->triggerAwaitingTargets());
        $this->game->chooseTriggerTargets(0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    private function enters(string $text, string $type = 'Creature — Fixture', array $more = []): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $this->game->cast(0, $id);
        $this->settle();

        return $id;
    }

    private function gives(int $id, string $kind, int $n): void
    {
        $this->game->objects[$id]->addCounters($kind, $n);
    }

    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    private function zones(int ...$ids): array
    {
        return array_map($this->zone(...), $ids);
    }

    public function testNobodyPaysLifeOrSacrificesCreatures(): void
    {
        $this->main();
        [$angel, $fodder] = [$this->bear(0, 'Angel', "Players can't pay life or sacrifice creatures to cast spells or activate abilities."), $this->bear(0, 'Fodder')];
        $altar = $this->made(0, 'Artifact', 'Sacrifice a creature: You gain 1 life.');
        $well = $this->made(0, 'Artifact', 'Pay 2 life: Draw a card.');
        $itself = $this->bear(0, 'Itself', 'Sacrifice CARDNAME: You gain 1 life.');
        $relic = $this->made(0, 'Artifact', 'Sacrifice an artifact: You gain 1 life.');
        $spell = $this->made(0, 'Sorcery', "As an additional cost to cast CARDNAME, sacrifice a creature.\nDraw a card.", [], GameObject::HAND);
        foreach ([$altar, $well, $itself] as $source) {
            $this->rejects(fn () => $this->game->activate(0, $source, 0));
        }
        $this->rejects(fn () => $this->game->cast(0, $spell));
        // An artifact is no creature.
        $this->game->activate(0, $relic, 0);
        $this->settle();
        // An effect that says so is no cost.
        $this->does('Sacrifice a creature.');
        $this->answer($angel);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($angel));
        $life = $this->life(0);
        $this->game->activate(0, $well, 0);
        $this->settle();
        $this->game->activate(0, $itself, 0);
        $this->settle();
        $this->assertSame([$life - 1, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->life(0), $this->zone($itself), $this->zone($fodder)]);
    }

    public function testLifeStillPaysForMana(): void
    {
        $this->main();
        $this->made(1, 'Artifact', "Players can't pay life to cast spells or to activate abilities that aren't mana abilities.");
        $well = $this->made(0, 'Artifact', 'Pay 2 life: Draw a card.');
        $land = $this->made(0, 'Land', '{T}, Pay 1 life: Add {C}.');
        $this->rejects(fn () => $this->game->activate(0, $well, 0));
        $life = $this->life(0);
        $artifact = $this->made(0, 'Artifact', '', ['manaCost' => '{1}'], GameObject::HAND);
        $this->game->cast(0, $artifact);
        $this->settle();
        $this->assertSame([$life - 1, true, GameObject::BATTLEFIELD], [$this->life(0), $this->game->objects[$land]->tapped, $this->zone($artifact)]);
    }

    public function testAsManyCountersAsTheyLike(): void
    {
        $this->main();
        $bear = $this->bear(0);
        $this->gives($bear, 'stun', 1);
        $this->gives($bear, '+1/+1', 3);
        $this->gives($bear, 'flying', 1);
        $rhys = $this->made(0, 'Artifact', '{0}: Remove any number of counters from target creature you control.');
        $this->game->activate(0, $rhys, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame(['0', '1'], $this->game->choiceAwaiting()['options']);
        $this->rejects(fn () => $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], '2'));
        $this->rejects(fn () => $this->game->chooseWord(1, $this->game->choiceAwaiting()['id'], '1'));
        $this->takes(1, 2, 0);
        $this->assertSame([0, 1, 1], [$this->counters($bear, 'stun'), $this->counters($bear), $this->counters($bear, 'flying')]);
    }

    public function testNoMoreThanItSays(): void
    {
        $this->main();
        $bear = $this->bear(1);
        $this->gives($bear, '+1/+1', 2);
        $this->gives($bear, 'flying', 1);
        $this->gives($bear, 'trample', 1);
        $this->does('Remove up to three counters from target permanent.', [$bear]);
        // The third kind isn't asked for: there is nothing left to take.
        $this->takes(2, 1);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([0, 0, 1], [$this->counters($bear), $this->counters($bear, 'flying'), $this->counters($bear, 'trample')]);
    }

    public function testCountersComeOffAnOpponent(): void
    {
        $this->main();
        $this->game->players[1]->poison = 2;
        $this->game->players[1]->energy = 4;
        $spell = $this->made(0, 'Sorcery', 'Remove up to five counters from target artifact, creature, planeswalker, or opponent.', [], GameObject::HAND);
        $land = $this->made(1, 'Land', '');
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$land}"]));
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ['p:0']));
        $this->game->cast(0, $spell, 0, ['p:1']);
        $this->settle();
        $this->takes(0, 4);
        $this->assertSame([2, 0], [$this->game->players[1]->poison, $this->game->players[1]->energy]);
    }

    public function testCardsForEveryCounterTakenOff(): void
    {
        $this->main();
        [$mine, $theirs] = [$this->bear(0), $this->bear(1)];
        $this->gives($mine, '+1/+1', 2);
        $this->gives($theirs, 'shield', 1);
        [$life, $hand] = [$this->life(0), count($this->game->players[0]->hand)];
        $this->does('Remove any number of counters from among permanents on the battlefield. You draw cards and lose life equal to the number of counters removed this way.');
        $this->takes(1, 1);
        $this->assertSame([$life - 2, $hand + 2, 1], [$this->life(0), count($this->game->players[0]->hand), $this->counters($mine)]);
    }

    public function testTheBotTakesOffWhatHurtsIt(): void
    {
        $this->main();
        [$mine, $theirs] = [$this->bear(0), $this->bear(1)];
        foreach ([$mine, $theirs] as $id) {
            $this->gives($id, 'stun', 1);
            $this->gives($id, '+1/+1', 1);
            $this->does('Remove any number of counters from target creature.', [$id]);
            while ($this->game->choiceAwaiting() !== null) {
                $this->takes((int) PracticeBot::word($this->game, 0, $this->game->choiceAwaiting()));
            }
        }
        $this->assertSame([0, 1, 1, 0], [$this->counters($mine, 'stun'), $this->counters($mine), $this->counters($theirs, 'stun'), $this->counters($theirs)]);
    }

    public function testDevotionToEveryColorIsOneMore(): void
    {
        $this->main();
        $altar = $this->made(0, 'Artifact', 'Your devotion to each color and each combination of colors is increased by one.');
        $this->bear(0);
        $this->assertSame([1, 2, 2, 0], [$this->game->devotion(0, ['U']), $this->game->devotion(0, ['G']), $this->game->devotion(0, ['U', 'G']), $this->game->devotion(1, ['U'])]);
        $this->does('Destroy target artifact.', [$altar]);
        $this->assertSame([0, 1], [$this->game->devotion(0, ['U']), $this->game->devotion(0, ['G'])]);
    }

    public function testTheDearlyDepartedHelp(): void
    {
        $this->main();
        $text = 'As long as CARDNAME is in your graveyard, each Human creature you control enters with an additional +1/+1 counter on it.';
        $departed = $this->bear(0, 'Departed', $text);
        $human = fn (string $name, string $type = 'Creature — Human') => $this->enters('', $type, ['name' => $name]);
        $early = $human('Early');
        $this->does('Destroy target creature.', [$departed]);
        $this->bear(1, 'Theirs', $text, zone: GameObject::GRAVEYARD);
        [$late, $elf] = [$human('Late'), $human('Elf', 'Creature — Elf')];
        $this->assertSame([0, 1, 0], [$this->counters($early), $this->counters($late), $this->counters($elf)]);
    }

    public function testArtifactsGoBackToTheirOwner(): void
    {
        $this->main();
        [$mine, $theirs, $lent, $bear] = [$this->made(0, 'Artifact', ''), $this->made(1, 'Artifact', ''), $this->made(1, 'Artifact', ''), $this->bear(1)];
        $this->does('Gain control of target artifact.', [$lent]);
        $spell = $this->made(0, 'Instant', 'Return all artifacts target player owns to their hand.', [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ['p:1']);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND, GameObject::HAND, GameObject::BATTLEFIELD], $this->zones($mine, $theirs, $lent, $bear));
        $this->assertContains($lent, $this->game->players[1]->hand);
    }

    public function testExilingAnotherCardDoesMore(): void
    {
        $this->main();
        $text = "When CARDNAME enters or dies, exile another card from a graveyard. When you do, choose one —\n• Remove X counters from target permanent, where X is the mana value of the exiled card.\n• Target creature an opponent controls gets -X/-X until end of turn, where X is the mana value of the exiled card.";
        $wall = $this->bear(1, 'Wall', '', ['toughness' => '5', 'power' => '5']);
        // No other card: nothing follows.
        $desecrator = $this->enters($text);
        $this->assertNull($this->game->choiceAwaiting());
        [$mine, $theirs] = [$this->bear(0, 'Mine', zone: GameObject::GRAVEYARD), $this->bear(1, 'Theirs', '', ['manaCost' => '{3}'], zone: GameObject::GRAVEYARD)];
        $this->does('Destroy target creature.', [$desecrator]);
        $this->assertSame([$mine, $theirs], array_values(array_intersect($this->game->choiceAwaiting()['eligible'], [$mine, $theirs, $desecrator])));
        $this->game->take(0, [$theirs]);
        $this->settle();
        $this->game->chooseMode(0, 1);
        $this->settle();
        $this->assertSame([GameObject::EXILE, 2], [$this->zone($theirs), $this->game->power($this->game->objects[$wall])]);
    }

    public function testLosingAllButManaAbilities(): void
    {
        $this->main();
        $land = $this->made(0, 'Land', "{T}: Add {C}.\n{0}: You gain 1 life.\nWhenever CARDNAME becomes tapped, you gain 1 life.");
        $forest = $this->made(0, 'Basic Land — Forest', '');
        $gives = $this->made(0, 'Artifact', 'Lands you control have "{T}: Add {U}."');
        $sun = $this->made(1, 'Enchantment', 'All lands lose all abilities except mana abilities.');
        $this->assertSame([[], []], [$this->game->objects[$land]->definition()->activated, $this->game->objects[$land]->definition()->triggered]);
        $this->rejects(fn () => $this->game->activate(0, $land, 0));
        $creature = $this->made(0, 'Creature — Elf', '', ['manaCost' => '{G}{U}'], GameObject::HAND);
        $life = $this->life(0);
        $this->game->cast(0, $creature);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, true, true, $life], [$this->zone($creature), $this->game->objects[$land]->tapped, $this->game->objects[$forest]->tapped, $this->life(0)]);
        $this->does('Destroy target enchantment.', [$sun]);
        $this->game->activate(0, $land, 0);
        $this->settle();
        $this->assertSame([$life + 1, GameObject::BATTLEFIELD], [$this->life(0), $this->zone($gives)]);
    }

    public function testTheLastChance(): void
    {
        $this->main();
        $turn = $this->game->turn;
        $this->does("Take an extra turn after this one. At the beginning of that turn's end step, you lose the game.");
        $this->passUntil(Step::PostcombatMain, $turn + 1);
        $this->assertSame([0, false], [$this->game->active, $this->game->players[0]->lost]);
        for ($i = 0; $i < 10 && ! $this->game->players[0]->lost; $i++) {
            $this->game->pass($this->game->priority);
        }
        $this->assertTrue($this->game->players[0]->lost);
    }

    public function testExactlyTwoOfTheSameName(): void
    {
        $this->main();
        $text = "If there are exactly two permanents named Brothers on the battlefield, the \"legend rule\" doesn't apply to them.\nEach other creature named Brothers gets +2/+2 and has haste.";
        $brother = fn () => $this->enters($text, 'Legendary Creature — Human', ['name' => 'Brothers']);
        [$one, $two] = [$brother(), $brother()];
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, 4], [...$this->zones($one, $two), $this->game->power($this->game->objects[$one])]);
        $three = $brother();
        $this->assertCount(1, array_keys($this->zones($one, $two, $three), GameObject::BATTLEFIELD, true));
        // Any other legend is still only one.
        $other = fn () => $this->enters('', 'Legendary Creature — Human', ['name' => 'Other']);
        $this->assertCount(1, array_keys($this->zones($other(), $other()), GameObject::BATTLEFIELD, true));
    }

    public function testTheirSpellHitsWhatTheAuraIsOn(): void
    {
        $this->main();
        [$captive, $friend] = [$this->bear(1, 'Captive'), $this->bear(1, 'Friend')];
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nWhenever an opponent casts a spell, if it has a single target, change the target to enchanted creature if able.", [], GameObject::HAND);
        $this->game->cast(0, $aura, 0, ["o:{$captive}"]);
        $this->settle();
        $this->passUntil(Step::PrecombatMain, 4);
        $grow = $this->made(1, 'Instant', 'Target creature gets +3/+3 until end of turn.', [], GameObject::HAND);
        $this->game->cast(1, $grow, 0, ["o:{$friend}"]);
        $this->settle();
        $this->assertSame([5, 2], [$this->game->power($this->game->objects[$captive]), $this->game->power($this->game->objects[$friend])]);
        // A player's spell with another kind of target stays where it is.
        $life = $this->life(1);
        $gain = $this->made(1, 'Instant', 'Target player gains 3 life.', [], GameObject::HAND);
        $this->game->cast(1, $gain, 0, ['p:1']);
        $this->settle();
        $this->assertSame($life + 3, $this->life(1));
    }

    public function testASpellIsAimedAtTheMeddler(): void
    {
        $this->main();
        [$bear, $meddler] = [$this->bear(0), $this->bear(0, 'Meddler', '{0}: Change a target of target spell or ability to CARDNAME.', ['toughness' => '4'])];
        $bolt = $this->made(0, 'Instant', 'CARDNAME deals 3 damage to target creature.', [], GameObject::HAND);
        $this->game->cast(0, $bolt, 0, ["o:{$bear}"]);
        $spell = $this->game->stack[array_key_last($this->game->stack)]['id'];
        $this->game->activate(0, $meddler, 0, ["s:{$spell}"]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0, 3], [$this->zone($bear), $this->game->objects[$bear]->damage, $this->game->objects[$meddler]->damage]);
    }

    public function testADrawnCardThatIsNoLandIsDiscarded(): void
    {
        $this->main();
        $seer = $this->made(0, 'Artifact', "{0}: Draw a card and reveal it. If it isn't a land card, discard it.");
        foreach (['Land' => GameObject::HAND, 'Artifact' => GameObject::GRAVEYARD] as $type => $zone) {
            $top = $this->made(0, $type, '', [], GameObject::LIBRARY);
            $this->game->activate(0, $seer, 0);
            $this->settle();
            $this->assertSame($zone, $this->zone($top));
        }
    }

    public function testDoubledSeveralTimes(): void
    {
        $this->main();
        $bear = $this->bear(0);
        $this->lands(0, 'Forest', 3);
        $this->does("Until end of turn, double target creature's power X times.", [$bear], 3, ['manaCost' => '{X}']);
        $this->assertSame([16, 2], [$this->game->power($this->game->objects[$bear]), $this->game->toughness($this->game->objects[$bear])]);
    }

    public function testAnEquipmentIsCarriedAway(): void
    {
        $this->main();
        $bear = $this->bear(1);
        $gear = $this->made(1, 'Artifact — Equipment', "Equipped creature gets +1/+1.\nEquip {0}");
        $this->game->objects[$gear]->attachedTo = $bear;
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant Equipment\nWhen CARDNAME enters, unattach enchanted Equipment.\nYou control enchanted Equipment.", [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $aura, 0, ["o:{$bear}"]));
        $this->game->cast(0, $aura, 0, ["o:{$gear}"]);
        $this->settle();
        $this->assertSame([null, 0, 2], [$this->game->objects[$gear]->attachedTo, $this->game->objects[$gear]->controller, $this->game->power($this->game->objects[$bear])]);
    }

    public function testSomethingElseOfTheSameTypeGoesBack(): void
    {
        $this->main();
        $this->made(0, 'Artifact', "Whenever a nonartifact permanent you control enters, you may return another permanent you control that shares a permanent type with it to its owner's hand.");
        [$bear, $land] = [$this->bear(0), $this->made(0, 'Land', '')];
        $elf = $this->enters('', 'Creature — Elf', ['name' => 'Elf']);
        $this->says('accept');
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($bear);
        }
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones($bear, $land, $elf));
    }

    public function testDamageAsItsLoyalty(): void
    {
        $this->main();
        $walker = $this->made(0, 'Planeswalker — Jace', '[+1]: Draw a card.', ['loyalty' => '4']);
        [$bear, $wall] = [$this->bear(0), $this->bear(1, 'Wall', '', ['toughness' => '9'])];
        $loyalty = $this->counters($walker, 'loyalty') ?: 4;
        $this->game->objects[$walker]->addCounters('loyalty', $loyalty - $this->counters($walker, 'loyalty'));
        $text = 'Target planeswalker you control deals damage equal to its loyalty to target creature or planeswalker an opponent controls.';
        $spell = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$bear}", "o:{$wall}"]));
        $this->game->cast(0, $spell, 0, ["o:{$walker}", "o:{$wall}"]);
        $this->settle();
        $this->assertSame($loyalty, $this->game->objects[$wall]->damage);
    }

    public function testTheTopCardSharesItsColor(): void
    {
        $this->main();
        $text = "Play with the top card of your library revealed.\nAs long as the top card of your library is a creature card, creatures you control that share a color with that card get +1/+1.\n{G}{W}: Put the top card of your library on the bottom of your library.";
        $crown = $this->made(0, 'Artifact', $text);
        $this->made(0, 'Basic Land — Forest', '');
        $this->made(0, 'Basic Land — Plains', '');
        [$green, $blue] = [$this->bear(0), $this->bear(0, 'Blue', '', ['colors' => ['U']])];
        $power = fn () => [$this->game->power($this->game->objects[$green]), $this->game->power($this->game->objects[$blue])];
        $this->made(0, 'Artifact', '', ['colors' => ['U']], GameObject::LIBRARY);
        $under = array_key_last($this->game->objects);
        $top = $this->bear(0, 'Top', zone: GameObject::LIBRARY);
        $this->assertSame([3, 2], $power());
        $this->game->activate(0, $crown, 0);
        $this->settle();
        $library = $this->game->players[0]->library;
        $this->assertSame([[2, 2], $top, $under], [$power(), $library[0], $library[array_key_last($library)]]);
    }

    public function testASmallerCreatureCannotBlock(): void
    {
        $this->main();
        [$champion, $bear] = [$this->bear(0, 'Champion', "Creatures with power less than CARDNAME's power can't block creatures you control.", ['power' => '3']), $this->bear(0)];
        [$small, $even] = [$this->bear(1, 'Small'), $this->bear(1, 'Even', '', ['power' => '3'])];
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$champion, $bear]);
        $can = fn (int $blocker, int $attacker) => $this->game->canBlock($this->game->objects[$blocker], $this->game->objects[$attacker]);
        $this->assertSame([false, true, false, true], [$can($small, $bear), $can($even, $bear), $can($small, $champion), $can($even, $champion)]);
    }

    public function testADamagedOpponentBringsItBack(): void
    {
        $this->main();
        $phoenix = $this->bear(0, 'Phoenix', "Whenever an opponent is dealt damage by a red instant or sorcery spell you control or by a red planeswalker you control, return CARDNAME from your graveyard to your hand.", zone: GameObject::GRAVEYARD);
        $bolt = function (string $color, string $target): void {
            $id = $this->made(0, 'Instant', 'CARDNAME deals 1 damage to any target.', ['colors' => [$color]], GameObject::HAND);
            $this->game->cast(0, $id, 0, [$target]);
            $this->settle();
        };
        $bolt('B', 'p:1');
        $bolt('R', 'p:0');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($phoenix));
        $bolt('R', 'p:1');
        $this->assertSame(GameObject::HAND, $this->zone($phoenix));
    }

    public function testACardOfTheSameNameGoesToTheGraveyard(): void
    {
        $this->main();
        $candles = $this->made(0, 'Artifact', '{0}: Reveal the top card of your library. If it has the same name as a card in your graveyard, put it into your graveyard. Otherwise, draw a card.');
        $this->bear(0, 'Known', zone: GameObject::GRAVEYARD);
        foreach (['Known' => GameObject::GRAVEYARD, 'New' => GameObject::HAND] as $name => $zone) {
            $top = $this->bear(0, $name, zone: GameObject::LIBRARY);
            $this->game->activate(0, $candles, 0);
            $this->settle();
            $this->assertSame($zone, $this->zone($top));
        }
    }

    public function testAllLandTypesAndColors(): void
    {
        $this->main();
        $text = 'You win the game if you control a land of each basic land type and a creature of each color.';
        foreach (['Plains', 'Island', 'Swamp', 'Mountain'] as $type) {
            $this->made(0, "Basic Land — {$type}", '');
        }
        $this->bear(0, 'All', '', ['colors' => ['W', 'U', 'B', 'R', 'G']]);
        $this->does($text);
        $this->assertFalse($this->game->players[1]->lost);
        $this->made(0, 'Basic Land — Forest', '');
        $this->does($text);
        $this->assertTrue($this->game->players[1]->lost);
    }

    public function testALandTakenOverByATyrant(): void
    {
        $this->main();
        $land = $this->made(1, 'Land', "{T}: Add {C}.\n{0}: You gain 1 life.");
        $basic = $this->made(1, 'Basic Land — Island', '');
        $this->enters('When CARDNAME enters, target nonbasic land you don\'t control loses all abilities except mana abilities and gains "At the beginning of your upkeep, this permanent deals 2 damage to you unless you sacrifice it."');
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$basic}"]));
            $this->aims($land);
        }
        $this->assertSame([], $this->game->objects[$land]->definition()->activated);
        $life = $this->life(1);
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->says('decline', 1);
        $this->assertSame([$life - 2, GameObject::BATTLEFIELD], [$this->life(1), $this->zone($land)]);
    }

    public function testACardPutIntoTheGraveyardComesBack(): void
    {
        $this->main();
        $source = $this->made(0, 'Artifact', '{0}: Surveil 1. If you put a noncreature, nonland card into your graveyard this way, put that card into your hand.');
        foreach (['Artifact' => GameObject::HAND, 'Land' => GameObject::GRAVEYARD] as $type => $zone) {
            $top = $this->made(0, $type, '', [], GameObject::LIBRARY);
            $this->game->activate(0, $source, 0);
            $this->settle();
            $this->game->arrange(0, [$top]);
            $this->settle();
            if ($this->game->choiceAwaiting() !== null) {
                $this->game->take(0, [$top]);
                $this->settle();
            }
            $this->assertSame($zone, $this->zone($top), $type);
        }
    }

    public function testTheMilledCardsHurt(): void
    {
        $this->main();
        $text = "When CARDNAME enters, target opponent may have you draw three cards. If the player doesn't, you mill three cards, then CARDNAME deals damage to that player equal to the total mana value of those cards.";
        foreach (['Two' => '{2}', 'Three' => '{3}', 'None' => ''] as $name => $cost) {
            $this->made(0, 'Artifact', '', ['name' => $name, 'manaCost' => $cost], GameObject::LIBRARY);
        }
        $life = $this->life(1);
        $this->enters($text);
        $this->says('decline', 1);
        $this->assertSame([$life - 5, 3], [$this->life(1), count($this->game->players[0]->graveyard)]);
    }

    public function testTheOldTextsStayUnread(): void
    {
        foreach ([
            'Return all artifacts target player owns to the battlefield.', "Players can't pay mana to cast spells.",
            'Remove any number of counters from target player.', "Target planeswalker you control deals damage equal to its toughness to target creature.",
        ] as $text) {
            $this->assertNotSame([], self::reads($text)->unsupported, $text);
        }
    }
}
