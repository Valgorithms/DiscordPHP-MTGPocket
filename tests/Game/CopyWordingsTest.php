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
 * Copies of what a card has exiled, chosen or been attached to, of several things at once, and how long they last.
 *
 * @covers \MTGPocket\Game\CopyText
 * @covers \MTGPocket\Game\Copies
 * @covers \MTGPocket\Game\Effects\TokenEffects
 */
final class CopyWordingsTest extends CopyTestCase
{
    /** Uses the first ability of something, and resolves it. */
    private function uses(int $id, array $targets = [], ?int $x = null, int $index = 0): void
    {
        $this->game->activate(0, $id, $index, array_map(fn (int $target) => "o:{$target}", $targets), $x);
        $this->settle();
    }

    private function aims(int ...$targets): void
    {
        $this->assertSame('trigger', $this->game->decision(0));
        $this->game->chooseTriggerTargets(0, array_map(fn (int $target) => "o:{$target}", $targets));
        $this->settle();
    }

    private function accepts(string $answer = 'accept'): void
    {
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], $answer);
        $this->settle();
    }

    public function testThreeCopiesOfALandThatAreCreatures(): void
    {
        $land = $this->made(1, 'Land', '{T}: Add {G}.', ['name' => 'Grove']);
        $this->does("Choose target land. Create three tokens that are copies of it, except they're 3/3 creatures in addition to their other types and they have vigilance and menace.", [$land]);
        $this->assertSame(array_fill(0, 3, 'Grove 3/3 Creature Land'), array_map($this->is(...), $this->tokens(0)));
        $this->assertTrue($this->game->hasKeyword($this->tokens(0)[0], 'menace'));
        $this->assertSame('Grove Land', $this->is($land));
    }

    public function testXCopiesForEachOfXTargets(): void
    {
        $bear = $this->bear(1);
        $ox = $this->bear(1, 'Ox');
        $this->lands(0, 'Forest', 2);
        $this->does('For each of X target permanents, create X tokens that are copies of that permanent.', [$bear, $ox], 2, ['manaCost' => '{X}']);
        $this->assertSame(['Bear', 'Bear', 'Ox', 'Ox'], array_map(fn (GameObject $o) => $o->name(), $this->tokens(0)));
    }

    public function testACopyOfEachCardExiledThisWay(): void
    {
        $bear = $this->bear(0, zone: GameObject::GRAVEYARD);
        $ox = $this->bear(0, 'Ox', zone: GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 2);
        $this->bear(0, 'Left behind', zone: GameObject::GRAVEYARD);
        $this->does("Exile X target creature cards from your graveyard. For each card exiled this way, create a token that's a copy of that card, except it's a 4/4 black Zombie.", [$bear, $ox], 2, ['manaCost' => '{X}']);
        $this->assertSame(['Bear 4/4 B Creature — Zombie', 'Ox 4/4 B Creature — Zombie'], array_map($this->is(...), $this->tokens(0)));
    }

    public function testACopyOfOneOfSeveralExiledCardsIsChosen(): void
    {
        $saga = $this->made(0, 'Artifact', "{T}: Exile target creature card from your graveyard.\n{0}: Create a token that's a copy of a card exiled with CARDNAME, except it isn't legendary and is a Mutant in addition to its other types.");
        $cards = [$this->bear(0, zone: GameObject::GRAVEYARD), $this->bear(0, 'Ox', zone: GameObject::GRAVEYARD)];
        $this->uses($saga, [$cards[0]]);
        $this->uses($saga, index: 1);
        $this->assertCount(1, $this->tokens(0), 'There is nothing to choose of one card.');
        $this->game->objects[$saga]->tapped = false;
        $this->uses($saga, [$cards[1]]);
        $this->uses($saga, index: 1);
        $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $saga));
        $this->answer($cards[1]);
        $this->assertSame(['Bear', 'Ox'], array_map(fn (GameObject $o) => $o->name(), $this->tokens(0)));
        $this->assertStringContainsString('Mutant', $this->tokens(0)[1]->definition()->typeLine);
    }

    public function testACardExiledToPayIsCopied(): void
    {
        $bear = $this->bear(0, zone: GameObject::GRAVEYARD);
        $this->made(0, 'Artifact', "At the beginning of combat on your turn, you may exile a creature card from your graveyard. If you do, create a token that's a copy of that card, except it's a 4/4 black Zombie. It gains haste until end of turn.");
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        $this->accepts();
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($bear);
        }
        $this->assertSame('exile', $this->zone($bear));
        $this->assertSame([4, true], [$this->game->power($this->tokens(0)[0]), $this->game->hasKeyword($this->tokens(0)[0], 'haste')]);
    }

    public function testACopyUntilYourNextTurn(): void
    {
        $shaper = $this->bear(0, 'Shaper', "{0}: Until your next turn, target creature you control becomes a copy of another target creature.");
        $mine = $this->bear(0, 'Mouse', more: ['power' => '1', 'toughness' => '1']);
        $giant = $this->bear(1, 'Giant', more: ['power' => '7', 'toughness' => '7']);
        $this->uses($shaper, [$mine, $giant]);
        $this->assertSame('Giant', $this->game->objects[$mine]->name());
        $this->passUntil(Step::PrecombatMain, 2);
        $this->restore();
        $this->assertSame(7, $this->game->power($this->game->objects[$mine]));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame('Mouse', $this->game->objects[$mine]->name());
    }

    public function testACopyForAsLongAsTheBladeIsWorn(): void
    {
        $blade = $this->made(0, 'Artifact — Equipment', "Whenever CARDNAME becomes attached to a creature, for as long as CARDNAME remains attached to it, you may have that creature become a copy of another target creature you control.\nEquip {0}");
        $mouse = $this->bear(0, 'Mouse');
        $giant = $this->bear(0, 'Giant', more: ['power' => '7', 'toughness' => '7']);
        $this->uses($blade, [$mouse]);
        $this->aims($giant);
        if ($this->game->choiceAwaiting() !== null) {
            $this->accepts();
        }
        $this->assertSame('Giant', $this->game->objects[$mouse]->name());
        $this->passUntil(Step::PrecombatMain, 3);
        $this->restore();
        $this->assertSame('Giant', $this->game->objects[$mouse]->name(), 'It does not end with the turn.');
        $this->uses($blade, [$giant]);
        $this->assertSame('Mouse', $this->game->objects[$mouse]->name());
    }

    public function testTheWearerIsACopyOfWhatTheEquipmentExiled(): void
    {
        $giant = $this->bear(1, 'Giant', more: ['power' => '7', 'toughness' => '7']);
        $mouse = $this->bear(0, 'Mouse');
        $aegis = $this->does("When CARDNAME enters, exile up to one target creature until CARDNAME leaves the battlefield.\nWhenever CARDNAME becomes attached to a creature, for as long as CARDNAME remains attached to it, that creature becomes a copy of a creature card exiled with CARDNAME.\nEquip {0}", type: 'Artifact — Equipment');
        $this->aims($giant);
        $this->uses($aegis, [$mouse]);
        $this->assertSame('Giant 7/7 G Creature — Bear', $this->is($mouse));
        $this->does('Destroy target artifact.', [$aegis]);
        $this->assertSame(['Mouse', 'battlefield'], [$this->game->objects[$mouse]->name(), $this->zone($giant)]);
    }

    public function testEveryOtherCreatureOfYoursIsACopyUntilEndOfTurn(): void
    {
        $lord = $this->bear(0, 'Lord', more: ['type' => 'Legendary Creature — Bear', 'power' => '5', 'toughness' => '5']);
        $mice = [$this->bear(0, 'Mouse'), $this->bear(0, 'Rat')];
        $theirs = $this->bear(1, 'Cat');
        $this->does("Choose target creature you control. Each other creature you control becomes a copy of it until end of turn, except those creatures aren't legendary.", [$lord]);
        $this->assertSame(['Lord 5/5 G Creature — Bear', 'Lord 5/5 G Creature — Bear', 'Cat 2/2 G Creature — Bear'], array_map($this->is(...), [...$mice, $theirs]));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame('Mouse', $this->game->objects[$mice[0]]->name());
    }

    public function testWhatItDamagesBecomesACopyOfIt(): void
    {
        $mass = $this->bear(0, 'Mass', "Whenever CARDNAME deals combat damage to a creature, that creature becomes a copy of CARDNAME.", ['power' => '1', 'toughness' => '3']);
        $wall = $this->bear(1, 'Wall', more: ['power' => '0', 'toughness' => '8']);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$mass]);
        while ($this->game->decision(1) !== 'block') {
            $this->game->pass($this->game->priority);
        }
        $this->game->declareBlockers(1, [$wall => $mass]);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame('Mass 1/3 G Creature — Bear', $this->is($wall));
    }

    public function testACopyOfACreatureThatIsChosen(): void
    {
        $echo = $this->bear(0, 'Echo', "At the beginning of combat on your turn, you may have CARDNAME become a copy of another creature you control until end of turn.");
        $giant = $this->bear(0, 'Giant');
        $theirs = $this->bear(1, 'Cat');
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        $this->accepts();
        if ($this->game->choiceAwaiting() !== null) {
            $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $theirs));
            $this->answer($giant);
        }
        $this->assertSame('Giant', $this->game->objects[$echo]->name());
    }

    public function testATargetBecomesACopyOfWhatIsChosen(): void
    {
        $lord = $this->bear(0, 'Lord', type: 'Legendary Creature — Bear');
        $cat = $this->bear(1, 'Cat');
        $ox = $this->bear(1, 'Ox');
        $this->does('Choose a nonlegendary creature on the battlefield. Target creature becomes a copy of that creature until end of turn.', [$lord]);
        $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $lord));
        $this->answer($ox);
        $this->assertSame(['Ox', 'Cat'], [$this->game->objects[$lord]->name(), $this->game->objects[$cat]->name()]);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame('Lord', $this->game->objects[$lord]->name());
    }

    public function testTheFirstTargetBecomesACopyOfTheSecond(): void
    {
        $text = 'Target creature you control gains hexproof until end of turn. Untap that creature. Until end of turn, it becomes a copy of up to one other target creature.';
        $mouse = $this->bear(0, 'Mouse');
        $ox = $this->bear(1, 'Ox');
        $this->game->objects[$mouse]->tapped = true;
        $this->does($text, [$mouse, $ox]);
        $this->assertSame(['Ox', false, true], [$this->game->objects[$mouse]->name(), $this->game->objects[$mouse]->tapped, $this->game->hasKeyword($this->game->objects[$mouse], 'hexproof')]);
        $rat = $this->bear(0, 'Rat');
        $this->game->cast(0, $this->made(0, 'Instant', $text, zone: GameObject::HAND), 0, ["o:{$rat}", '-']);
        $this->settle();
        $this->assertSame('Rat', $this->game->objects[$rat]->name());
    }

    public function testACopyOfACardWithManaValueX(): void
    {
        $lazav = $this->bear(0, 'Lazav', "{X}: CARDNAME becomes a copy of target creature card in your graveyard with mana value X, except its name is CARDNAME, it's legendary in addition to its other types, and it has this ability.");
        $giant = $this->bear(0, 'Giant', more: ['power' => '7', 'toughness' => '7'], zone: GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 3);
        $this->rejects(fn () => $this->game->activate(0, $lazav, 0, ["o:{$giant}"], 3));
        $this->uses($lazav, [$giant], 2);
        $this->assertSame('Lazav 7/7 G Legendary Creature — Bear', $this->is($lazav));
        $this->assertCount(1, $this->game->objects[$lazav]->definition()->activated);
    }

    public function testAClonesCountersOnlyWhereTheyFit(): void
    {
        $text = self::CLONE.', except it enters with a shield counter on it if you control that creature.';
        $mine = $this->bear(0);
        $theirs = $this->bear(1, 'Ox');
        $this->assertSame(1, $this->clones($mine, $text)->counters['shield'] ?? 0);
        $this->assertSame(0, $this->clones($theirs, $text)->counters['shield'] ?? 0);
    }

    public function testSparkDouble(): void
    {
        $text = "You may have CARDNAME enter as a copy of a creature or planeswalker you control, except it enters with an additional +1/+1 counter on it if it's a creature, it enters with an additional loyalty counter on it if it's a planeswalker, and it isn't legendary.";
        $lord = $this->bear(0, 'Lord', type: 'Legendary Creature — Bear');
        $walker = $this->made(0, 'Legendary Planeswalker — Zorp', '+1: You gain 1 life.', ['name' => 'Zorp', 'loyalty' => '3']);
        $first = $this->clones($lord, $text);
        $this->assertSame(['Lord 3/3 G Creature — Bear', 1], [$this->is($first), $first->counters['+1/+1'] ?? 0]);
        $second = $this->clones($walker, $text);
        $this->assertSame([4, 0], [$second->counters['loyalty'] ?? 0, $second->counters['+1/+1'] ?? 0]);
        $this->assertSame('battlefield', $this->zone($lord));
    }

    public function testAMirrorIsACreatureForOneTurn(): void
    {
        $giant = $this->bear(1, 'Giant');
        $mirror = $this->clones($giant, "{T}: Add {R}.\nAs CARDNAME enters, you may have it become a copy of any creature on the battlefield until end of turn, except it has haste.", type: 'Artifact', more: ['name' => 'Mirror']);
        $this->assertSame(['Giant', true], [$mirror->name(), $this->game->hasKeyword($mirror, 'haste')]);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->restore();
        $this->assertSame('Mirror Artifact', $this->is($mirror->id));
    }

    public function testTheCardThatWasCopiedIsExiled(): void
    {
        $ox = $this->bear(1, 'Ox', zone: GameObject::GRAVEYARD);
        $mind = $this->clones($ox, "You may have CARDNAME enter as a copy of any creature card in a graveyard, except his name is CARDNAME and he's a 4/4 Spider Human Hero in addition to his other types. When you do, exile that card.");
        $this->settle();
        $this->assertSame(['Clone 4/4', 'exile'], [substr($this->is($mind->id), 0, 9), $this->zone($ox)]);
    }

    public function testCreaturesOfYoursEnterAsACopy(): void
    {
        $wild = $this->bear(0, 'Wild', 'Creatures you control enter as a copy of CARDNAME.', ['power' => '6', 'toughness' => '6']);
        $mouse = $this->bear(0, 'Mouse', zone: GameObject::HAND, more: ['manaCost' => '{0}']);
        $this->game->cast(0, $mouse);
        $this->settle();
        $this->assertSame('Wild 6/6 G Creature — Bear', $this->is($mouse));
        $this->does('Create a 1/1 white Cat creature token.');
        $this->assertSame('Wild', $this->tokens(0)[0]->name());
        $this->does('Destroy target creature.', [$wild]);
        $this->assertSame('Wild', $this->game->objects[$mouse]->name(), 'It stays what it entered as.');
        $this->does('Return target creature to its owner\'s hand.', [$mouse]);
        $this->assertSame('Mouse', $this->game->objects[$mouse]->name());
    }

    public function testNontokenCreaturesEnterAsTheEnchantedOne(): void
    {
        $lord = $this->bear(0, 'Lord', more: ['power' => '5', 'toughness' => '5']);
        $mouse = $this->bear(0, 'Mouse');
        $this->does("Enchant creature\nWhen CARDNAME enters attached to a creature, each other nontoken creature you control becomes a copy of that creature.\nNontoken creatures you control enter as a copy of enchanted creature.", [$lord], type: 'Enchantment — Aura');
        $this->assertSame('Lord', $this->game->objects[$mouse]->name());
        $this->does('Create a 1/1 white Cat creature token.');
        $this->assertSame('Cat Token', $this->tokens(0)[0]->name());
        $rat = $this->does('', type: 'Creature — Rat', more: ['name' => 'Rat']);
        $this->assertSame('Lord', $this->game->objects[$rat]->name());
    }

    public function testEachPlayersRevealedCardIsCopiedOnce(): void
    {
        $text = "Each player reveals the top card of their library. For each creature card revealed this way, create a token that's a copy of that card, except it's 1/1, it's a Spirit in addition to its other types, and it has flying. If no creature cards were revealed this way, return CARDNAME to its owner's hand.";
        $this->bear(0, 'Mouse', zone: GameObject::LIBRARY);
        $this->bear(1, 'Ox', zone: GameObject::LIBRARY);
        $spell = $this->does($text);
        $names = array_map(fn (GameObject $o) => $o->name(), $this->tokens(0));
        sort($names);
        $this->assertSame([['Mouse', 'Ox'], 'graveyard'], [$names, $this->zone($spell)]);
        $this->made(0, 'Artifact', zone: GameObject::LIBRARY);
        $this->made(1, 'Artifact', zone: GameObject::LIBRARY);
        $spell = $this->does($text);
        $this->assertSame([2, 'hand'], [count($this->tokens(0)), $this->zone($spell)]);
    }

    public function testTokensThatEnteredThisTurnAreCopiedAndSacrificed(): void
    {
        $singer = $this->bear(0, 'Singer', "Whenever CARDNAME attacks, for each creature token you control that entered this turn, create a tapped and attacking token that's a copy of that token. At the beginning of the next end step, sacrifice those tokens.");
        $this->does('Create a 1/1 white Cat creature token.');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$singer]);
        $this->settle();
        $this->assertCount(2, $this->tokens(0));
        $this->assertTrue($this->tokens(0)[1]->tapped);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame(17, $this->life(1), 'The Singer deals 2, and the new Cat 1.');
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertCount(1, $this->tokens(0));
    }

    public function testImprintedCardsAreCopied(): void
    {
        $bear = $this->bear(0, zone: GameObject::HAND);
        $foundry = $this->does("Imprint — When CARDNAME enters, you may exile a creature card from your hand.\n{X}, {T}: Create a token that's a copy of the exiled card. X is the mana value of that card.", type: 'Artifact');
        $this->accepts();
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($bear);
        }
        $this->assertSame('exile', $this->zone($bear));
        $this->lands(0, 'Forest', 4);
        $this->rejects(fn () => $this->game->activate(0, $foundry, 0, [], 1));
        $this->uses($foundry, x: 2);
        $this->assertSame(['Bear'], array_map(fn (GameObject $o) => $o->name(), $this->tokens(0)));
    }
}
