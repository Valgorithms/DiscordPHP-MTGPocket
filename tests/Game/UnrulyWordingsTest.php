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
 * More wordings that one card or two have: what each player may do, copies
 * that last a turn, upkeep that costs something else, and the like.
 *
 * @covers \MTGPocket\Game\WordingText
 * @covers \MTGPocket\Game\EachWhoText
 * @covers \MTGPocket\Game\ThisWayText
 * @covers \MTGPocket\Game\TriggerText
 */
final class UnrulyWordingsTest extends CopyTestCase
{
    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    private function says(string $option, int $seat = 0): void
    {
        $this->assertSame('optional_cost', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    private function attacks(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    private function damageIsDealt(array $blocks = []): void
    {
        if ($blocks !== []) {
            while ($this->game->decision(1) !== 'block') {
                $this->game->pass($this->game->priority);
            }
            $this->game->declareBlockers(1, $blocks);
            $this->settle();
        }
        $this->passUntil(Step::PostcombatMain);
        $this->settle();
    }

    /** A free spell of the first player, aimed at a player. */
    private function aims(int $seat, string $text, string $type = 'Sorcery'): void
    {
        $this->game->cast(0, $this->made(0, $type, $text, [], GameObject::HAND), 0, ["p:{$seat}"]);
        $this->settle();
    }

    /** The other player casts a free instant. */
    private function theyDo(string $text, array $targets = [], array $more = []): int
    {
        $id = $this->made(1, 'Instant', $text, $more, GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $id, 0, $targets);

        return $id;
    }


    /** Aurelia's Fury: what it hurt is tapped, whom it hurt casts no more than creatures. */
    public function testWhatItHurtIsTappedAndForbidden(): void
    {
        $bear = $this->bear(1, more: ['toughness' => '5']);
        $free = $this->bear(1, 'Free');
        $creature = $this->made(1, 'Creature — Bear', "Flash", ['power' => '1', 'toughness' => '1'], GameObject::HAND);
        $instant = $this->made(1, 'Instant', 'You gain 1 life.', [], GameObject::HAND);
        $fury = $this->made(0, 'Instant', "CARDNAME deals 3 damage divided as you choose among any number of targets. Tap each creature dealt damage this way. Players dealt damage this way can't cast noncreature spells this turn.", [], GameObject::HAND);
        $this->game->cast(0, $fury, 0, ["o:{$bear}", 'p:1', '-']);
        $this->divides();
        $this->settle();
        $this->assertSame([true, false], [$this->game->objects[$bear]->tapped, $this->game->objects[$free]->tapped]);
        $this->game->pass(0);
        $this->rejects(fn () => $this->game->cast(1, $instant));
        $this->game->cast(1, $creature);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($creature));
    }

    private function divides(): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('word', $choice['type']);
        $this->game->chooseWord(0, $choice['id'], '1');
    }

    /** Dovescape: the spell is countered, and its player gets the Birds. */
    public function testBirdsForACounteredSpell(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a player casts a noncreature spell, counter that spell. That player creates X 1/1 white and blue Bird creature tokens with flying, where X is the spell\'s mana value.');
        $this->lands(0, 'Forest', 3);
        $spell = $this->made(0, 'Sorcery', 'You gain 5 life.', ['manaCost' => '{3}', 'manaValue' => 3], GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame([20, 3, GameObject::GRAVEYARD], [$this->life(0), count($this->tokens(0)), $this->zone($spell)]);
    }

    /** Atemsis: a hand of six different mana values. */
    public function testSixDifferentManaValuesInHand(): void
    {
        $sphinx = $this->bear(0, 'Atemsis', 'Whenever CARDNAME deals damage to an opponent, you may reveal your hand. If cards with at least six different mana values are revealed this way, that player loses the game.');
        foreach ([1, 2, 3, 4, 5, 5] as $value) {
            $this->made(0, 'Creature — Bear', '', ['manaCost' => "{{$value}}", 'manaValue' => $value, 'power' => '1', 'toughness' => '1'], GameObject::HAND);
        }
        $this->made(0, 'Creature — Bear', '', ['manaCost' => '{6}', 'manaValue' => 6, 'power' => '1', 'toughness' => '1'], GameObject::HAND);
        $this->attacks($sphinx);
        while ($this->game->choiceAwaiting() === null) {
            $this->game->pass($this->game->priority);
        }
        $this->says('accept');
        $this->assertSame(0, $this->game->winner);
    }

    /** One of six is not another. */
    public function testFiveDifferentManaValuesAreNotEnough(): void
    {
        foreach ([1, 2, 3, 4, 5, 5] as $value) {
            $this->made(0, 'Creature — Bear', '', ['manaCost' => "{{$value}}", 'manaValue' => $value, 'power' => '1', 'toughness' => '1'], GameObject::HAND);
        }
        $this->does('You may reveal your hand. If cards with at least six different mana values are revealed this way, you win the game.');
        $this->says('accept');
        $this->assertNull($this->game->winner);
    }

    /** Krenko's Buzzcrusher: a land of each player, and each of them may search. */
    public function testALandOfEachPlayerIsReplaced(): void
    {
        $lands = [$this->made(0, 'Land', '{T}: Add {C}.'), $this->made(1, 'Land', '{T}: Add {C}.')];
        $found = [];
        foreach ([0, 1] as $seat) {
            $found[] = $this->made($seat, 'Basic Land — Forest', '', ['supertypes' => ['Basic']], GameObject::LIBRARY);
        }
        $new = $this->made(0, 'Artifact Creature — Insect', 'When CARDNAME enters, for each player, destroy up to one nonbasic land that player controls. For each land destroyed this way, its controller may search their library for a basic land card, put it onto the battlefield tapped, then shuffle.', ['power' => '4', 'toughness' => '4'], GameObject::HAND);
        $this->game->cast(0, $new);
        $this->settle();
        foreach ($lands as $land) {
            $choice = $this->game->choiceAwaiting();
            $this->game->chooseSacrifice(0, $choice['id'], [$land]);
            $this->settle();
        }
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), $lands));
        $basics = fn (int $seat): array => array_map(fn (GameObject $o) => $o->tapped, array_values(array_filter($this->game->permanents($seat), fn (GameObject $o) => in_array('Basic', $o->definition()->supertypes, true))));
        $this->assertSame([[true], [true]], [$basics(0), $basics(1)]);
    }

    /** Red Sun's Twilight and the like: the copies have haste and are exiled, what was copied stays. */
    public function testCopiesThatLastATurn(): void
    {
        $bears = [$this->bear(1, 'One'), $this->bear(1, 'Two')];
        $this->does("Choose up to two target creatures you don't control. For each of those creatures, create a token that's a copy of that creature. Those tokens gain haste. Exile them at the beginning of the next end step.", $bears);
        $this->assertCount(2, $this->tokens(0));
        $this->assertCount(2, $this->game->attackCandidates());
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([], $this->tokens(0));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), $bears));
    }

    /** Red Sun's Twilight: copies of the artifacts it destroyed, when X is 5 or more. */
    public function testCopiesOfWhatWasDestroyed(): void
    {
        foreach ([4 => 0, 5 => 1] as $x => $copies) {
            $relic = $this->made(1, 'Artifact', '');
            $lands = $this->lands(0, 'Forest', $x);
            $spell = $this->made(0, 'Sorcery', "Destroy up to X target artifacts. If X is 5 or more, for each artifact destroyed this way, create a token that's a copy of it. Those tokens gain haste. Exile them at the beginning of the next end step.", ['manaCost' => '{X}'], GameObject::HAND);
            $this->game->cast(0, $spell, $x, ["o:{$relic}", ...array_fill(0, $x - 1, '-')]);
            $this->settle();
            $this->assertSame([GameObject::GRAVEYARD, $copies], [$this->zone($relic), count($this->tokens(0))]);
        }
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([], $this->tokens(0));
    }

    /** Conduit of Storms: the mana comes in the second main phase, or never. */
    public function testManaInTheNextMainPhase(): void
    {
        $conduit = $this->bear(0, 'Conduit', 'Whenever CARDNAME attacks, add {R} at the beginning of your next main phase this turn.');
        $this->attacks($conduit);
        $this->damageIsDealt();
        $this->settle();
        $this->assertSame(1, $this->game->players[0]->manaPool->total());
    }

    /** Aura Graft: the Aura changes hands, and goes where it can go. */
    public function testAnAuraGoesElsewhere(): void
    {
        $bears = [$this->bear(0, 'One'), $this->bear(1, 'Two')];
        $land = $this->lands(0, 'Forest', 1)[0];
        $aura = $this->made(1, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +2/+2.", [], GameObject::HAND);
        $this->game->pass(0);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->cast(1, $aura, 0, ["o:{$bears[1]}"]);
        $this->settle();
        $graft = $this->made(0, 'Instant', "Gain control of target Aura that's attached to a permanent. Attach it to another permanent it can enchant.", [], GameObject::HAND);
        $this->game->pass(1);
        $this->game->cast(0, $graft, 0, ["o:{$aura}"]);
        $this->settle();
        $this->game->choiceAwaiting() === null ?: $this->answer($bears[0]);
        $this->assertSame([0, $bears[0]], [$this->game->objects[$aura]->controller, $this->game->objects[$aura]->attachedTo]);
        $this->assertSame([4, 2], array_map(fn (int $id) => $this->game->power($this->game->objects[$id]), $bears));
        unset($land);
    }

    /** Bound: as many cards as the sacrificed creature had colors. */
    public function testAsManyAsItsColors(): void
    {
        $this->bear(0, 'Two', more: ['colors' => ['R', 'G']]);
        $cards = array_map(fn (int $n) => $this->bear(0, "Card {$n}", zone: GameObject::GRAVEYARD), range(1, 3));
        $this->does('Sacrifice a creature. Return up to X cards from your graveyard to your hand, where X is the number of colors that creature was. Exile this card.');
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([2, $cards], [$choice['take'], array_values(array_intersect($cards, $choice['eligible']))]);
        $this->game->take(0, [$cards[0], $cards[2]]);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD, GameObject::HAND], array_map($this->zone(...), $cards));
    }

    /** Gandalf: whoever owns him shuffles and draws. */
    public function testItsOwnerShufflesItAndDraws(): void
    {
        $gandalf = $this->bear(1, 'Gandalf', '{0}: CARDNAME\'s owner shuffles him into their library and draws three cards.');
        foreach (range(1, 5) as $n) {
            $this->bear(1, "Card {$n}", zone: GameObject::LIBRARY);
        }
        $library = count($this->game->players[1]->library);
        $this->does('Gain control of target creature.', [$gandalf]);
        $this->game->activate(0, $gandalf, 0);
        $this->settle();
        $this->assertSame([0, 3, $library - 2], [count($this->game->players[0]->hand), count($this->game->players[1]->hand), count($this->game->players[1]->library)]);
        $this->assertNotSame(GameObject::BATTLEFIELD, $this->zone($gandalf));
    }

    /** Haphazard Bombardment: one of what has a counter, by lot. */
    public function testOneOfThoseWithACounterAtRandom(): void
    {
        $bears = array_map(fn (int $n) => $this->bear(1, "Bear {$n}"), range(1, 3));
        $spared = $this->bear(1, 'Spared');
        foreach ($bears as $bear) {
            $this->game->objects[$bear]->addCounters('aim', 1);
        }
        $this->made(0, 'Enchantment', "At the beginning of your end step, if two or more permanents you don't control have an aim counter on them, destroy one of those permanents at random.");
        $this->passUntil(Step::End);
        $this->settle();
        $left = array_filter($bears, fn (int $id) => $this->zone($id) === GameObject::BATTLEFIELD);
        $this->assertSame([2, GameObject::BATTLEFIELD], [count($left), $this->zone($spared)]);
    }

    /** Iridescent Hornbeetle: counters you put on your own creatures. */
    public function testAsManyAsYouPutThisTurn(): void
    {
        $this->made(0, 'Enchantment', "At the beginning of your end step, create a 1/1 green Insect creature token for each +1/+1 counter you've put on creatures under your control this turn.");
        [$mine, $theirs] = [$this->bear(0, 'Mine'), $this->bear(1, 'Theirs')];
        $this->does('Put two +1/+1 counters on target creature.', [$mine]);
        $this->does('Put a +1/+1 counter on target creature.', [$mine]);
        $this->does('Put four +1/+1 counters on target creature.', [$theirs]);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertCount(3, $this->tokens(0));
    }

    /** Fatal Grudge: a permanent of a type the sacrificed one had. */
    public function testWhatSharesATypeWithTheSacrificedOne(): void
    {
        $relic = $this->made(0, 'Artifact', '');
        [$bear, $theirs] = [$this->bear(1), $this->made(1, 'Artifact', '')];
        $this->does("As an additional cost to cast CARDNAME, sacrifice a nonland permanent.\nEach opponent chooses a permanent they control that shares a card type with the sacrificed permanent and sacrifices it.");
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), [$relic, $bear, $theirs]));
    }

    /** Lumbering Laundry: a look at what is face down, for a turn. */
    public function testALookAtFaceDownCreaturesForATurn(): void
    {
        $this->bear(1, 'Secret', zone: GameObject::LIBRARY);
        $this->theyDo('Manifest the top card of your library.');
        $this->settle();
        $hidden = array_values(array_filter($this->game->permanents(1), fn (GameObject $o) => $o->faceDown))[0]->id;
        $this->assertFalse($this->game->maySeeUnder(0, $this->game->objects[$hidden]));
        $this->does("Until end of turn, you may look at face-down creatures you don't control any time.", type: 'Instant');
        $this->assertTrue($this->game->maySeeUnder(0, $this->game->objects[$hidden]));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertFalse($this->game->maySeeUnder(0, $this->game->objects[$hidden]));
    }

    /** Vindictive Triumph: only what was cheap comes back, and not for long. */
    public function testOnlyWhatWasCheapComesBack(): void
    {
        foreach ([3 => GameObject::BATTLEFIELD, 4 => GameObject::EXILE] as $value => $zone) {
            $bear = $this->bear(1, "Bear {$value}", more: ['manaCost' => "{{$value}}", 'manaValue' => $value]);
            $this->does("Exile target creature or planeswalker. If that permanent's mana value was 3 or less, return it to the battlefield tapped under your control. Exile it at the beginning of the next end step.", [$bear]);
            $this->assertSame($zone, $this->zone($bear));
            $back = $zone !== GameObject::BATTLEFIELD ? $back : [$this->game->objects[$bear]->controller, $this->game->objects[$bear]->tapped, $bear];
        }
        $this->assertSame([0, true], array_slice($back, 0, 2));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($back[2]));
    }

    /** Searing Blaze: three to each instead of one, once a land has come. */
    public function testThreeToEachInsteadOfOne(): void
    {
        $text = "CARDNAME deals 1 damage to target player or planeswalker and 1 damage to target creature that player or that planeswalker's controller controls.\nLandfall — If you had a land enter the battlefield under your control this turn, CARDNAME deals 3 damage to that player or planeswalker and 3 damage to that creature instead.";
        [$tough, $weak] = [$this->bear(1, 'Tough', more: ['toughness' => '3']), $this->bear(1, 'Weak', more: ['toughness' => '1'])];
        $this->game->cast(0, $this->made(0, 'Instant', $text, [], GameObject::HAND), 0, ['p:1', "o:{$weak}"]);
        $this->settle();
        $this->assertSame([19, GameObject::GRAVEYARD], [$this->life(1), $this->zone($weak)]);
        $this->game->playLand(0, $this->made(0, 'Land', '{T}: Add {C}.', [], GameObject::HAND));
        $this->game->cast(0, $this->made(0, 'Instant', $text, [], GameObject::HAND), 0, ['p:1', "o:{$tough}"]);
        $this->settle();
        $this->assertSame([16, GameObject::GRAVEYARD], [$this->life(1), $this->zone($tough)]);
    }

    /** Expel the Unworthy: any creature when it was kicked. */
    public function testAnyCreatureWhenKicked(): void
    {
        $big = $this->bear(1, 'Big', more: ['manaCost' => '{5}', 'manaValue' => 5]);
        $text = "Kicker {0}\nChoose target creature with mana value 3 or less. If CARDNAME was kicked, instead choose target creature. Exile the chosen creature, then its controller gains life equal to its mana value.";
        $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$big}"]));
        $this->game->cast(0, $spell, 0, ["o:{$big}"], 'kick');
        $this->settle();
        $this->assertSame([GameObject::EXILE, 25], [$this->zone($big), $this->life(1)]);
    }

    /** Emergent Sequence: a creature with a counter for each land of this turn, itself included. */
    public function testACounterForEachLandOfThisTurn(): void
    {
        $land = $this->made(0, 'Basic Land — Forest', '', ['supertypes' => ['Basic']], GameObject::LIBRARY);
        $this->game->playLand(0, $this->made(0, 'Land', '{T}: Add {C}.', [], GameObject::HAND));
        $this->does("Search your library for a basic land card, put it onto the battlefield tapped, then shuffle. That land becomes a 0/0 green and blue Fractal creature that's still a land. Put a +1/+1 counter on it for each land you had enter the battlefield under your control this turn.");
        $this->game->take(0, [$land]);
        $this->settle();
        $this->assertSame([2, 2, 2, true], [$this->counters($land), $this->game->power($this->game->objects[$land]), $this->game->toughness($this->game->objects[$land]), $this->game->objects[$land]->tapped]);
        $this->assertSame(['Land', 'Creature'], array_values(array_intersect(['Land', 'Creature'], $this->game->objects[$land]->definition()->types)));
    }

    /** Ignorant Bliss: the hand is gone for the turn, and one card more comes back. */
    public function testTheHandComesBackAtTheEndStep(): void
    {
        $hand = array_map(fn (int $n) => $this->bear(0, "Held {$n}", zone: GameObject::HAND), range(1, 3));
        $this->bear(0, 'Next', zone: GameObject::LIBRARY);
        $this->does('Exile all cards from your hand face down. At the beginning of the next end step, return those cards to your hand, then draw a card.', type: 'Instant');
        $this->assertSame([], $this->game->players[0]->hand);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertCount(4, $this->game->players[0]->hand);
        $this->assertSame([], array_diff($hand, $this->game->players[0]->hand));
    }

    /** Fold into Aether: whose spell it was puts the creature there. */
    public function testWhoseSpellWasCounteredPutsACreatureThere(): void
    {
        $bear = $this->bear(1, 'Held', zone: GameObject::HAND);
        $spell = $this->made(1, 'Instant', 'You gain 3 life.', [], GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $spell);
        $this->game->pass(1);
        $this->game->cast(0, $this->made(0, 'Instant', 'Counter target spell. If that spell is countered this way, its controller may put a creature card from their hand onto the battlefield.', [], GameObject::HAND), 0, ['s:'.$this->game->stack[0]['id']]);
        $this->settle();
        $this->game->chooseSacrifice(1, $this->game->choiceAwaiting()['id'], [$bear]);
        $this->settle();
        $this->assertSame([20, GameObject::BATTLEFIELD, 1], [$this->life(1), $this->zone($bear), $this->game->objects[$bear]->controller]);
    }

    /** Hallowed Respite: a counter on your own, another's comes back tapped. */
    public function testWhoseItIsAsItReturns(): void
    {
        [$mine, $theirs] = [$this->bear(0, 'Mine'), $this->bear(1, 'Theirs')];
        foreach ([$mine, $theirs] as $bear) {
            $this->does("Exile target nonlegendary creature, then return it to the battlefield under its owner's control. If it entered under your control, put a +1/+1 counter on it. Otherwise, tap it.", [$bear]);
        }
        $this->assertSame([1, 0], [$this->counters($mine), $this->counters($theirs)]);
        $this->assertSame([false, true], [$this->game->objects[$mine]->tapped, $this->game->objects[$theirs]->tapped]);
    }

    /** Widespread Brutality: the Army deals it, to every creature that is none. */
    public function testTheArmyYouAmassedDealsIt(): void
    {
        [$small, $big] = [$this->bear(1, 'Small'), $this->bear(1, 'Big', more: ['toughness' => '3'])];
        $this->does('Amass Zombies 2, then the Army you amassed deals damage equal to its power to each non-Army creature.');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($small), $this->zone($big)]);
        $this->assertSame([1, 2], [count($this->tokens(0)), $this->game->objects[$big]->damage]);
    }

    /** Trepanation Blade: as much as was revealed, and all of it is buried. */
    public function testAsMuchAsWasRevealed(): void
    {
        $bear = $this->bear(0);
        $blade = $this->made(0, 'Artifact — Equipment', "Whenever equipped creature attacks, defending player reveals cards from the top of their library until they reveal a land card. The creature gets +1/+0 until end of turn for each card revealed this way. That player puts the revealed cards into their graveyard.\nEquip {0}");
        $this->made(1, 'Land', '{T}: Add {C}.', [], GameObject::LIBRARY);
        foreach ([1, 2] as $n) {
            $this->bear(1, "Card {$n}", zone: GameObject::LIBRARY);
        }
        $this->game->activate(0, $blade, 0, ["o:{$bear}"]);
        $this->settle();
        $this->attacks($bear);
        $this->assertSame([5, 3], [$this->game->power($this->game->objects[$bear]), count($this->game->players[1]->graveyard)]);
    }

    /** Treacherous Urge: theirs for a turn, then it is sacrificed. */
    public function testACreatureOfTheirHandForATurn(): void
    {
        $bear = $this->bear(1, 'Held', zone: GameObject::HAND);
        $this->aims(1, 'Target opponent reveals their hand. You may put a creature card from it onto the battlefield under your control. That creature gains haste. Sacrifice it at the beginning of the next end step.', 'Instant');
        $this->game->take(0, [$bear]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0, true], [$this->zone($bear), $this->game->objects[$bear]->controller, $this->game->hasKeyword($this->game->objects[$bear], 'haste')]);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 1], [$this->zone($bear), $this->game->objects[$bear]->owner]);
    }

    /** Key to the Side-Door: only a card that has a legend there of its name. */
    public function testOnlyACardNamedAsALegendYouControl(): void
    {
        $key = $this->made(0, 'Artifact', '{0}, Discard a legendary card with the same name as a legendary permanent you control: Draw two cards.');
        $legend = ['name' => 'Hero', 'supertypes' => ['Legendary']];
        $this->made(0, 'Legendary Creature — Human', '', $legend + ['power' => '2', 'toughness' => '2']);
        $this->made(0, 'Legendary Creature — Human', '', ['name' => 'Other', 'power' => '2', 'toughness' => '2'] + $legend, GameObject::HAND);
        $this->rejects(fn () => $this->game->activate(0, $key, 0));
        $card = $this->made(0, 'Legendary Creature — Human', '', $legend + ['power' => '2', 'toughness' => '2'], GameObject::HAND);
        $this->game->activate(0, $key, 0);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 3], [$this->zone($card), count($this->game->players[0]->hand)]);
    }

    /** Thelon: a card of any graveyard pays, and each Fungus counts on itself. */
    public function testAFungusOfAnyGraveyard(): void
    {
        $thelon = $this->made(0, 'Creature — Elf', "Each Fungus creature gets +1/+1 for each spore counter on it.\n{0}, Exile a Fungus card from a graveyard: Put a spore counter on each Fungus on the battlefield.", ['power' => '2', 'toughness' => '2']);
        $fungus = array_map(fn (int $seat) => $this->bear($seat, "Fungus {$seat}", type: 'Creature — Fungus'), [0, 1]);
        $this->rejects(fn () => $this->game->activate(0, $thelon, 0));
        $dead = $this->bear(1, 'Dead', type: 'Creature — Fungus', zone: GameObject::GRAVEYARD);
        $this->game->activate(0, $thelon, 0);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($dead));
        $this->assertSame([3, 3], array_map(fn (int $id) => $this->game->power($this->game->objects[$id]), $fungus));
    }

    /** Drake Familiar: anyone's enchantment will do. */
    public function testAnyonesEnchantmentReturns(): void
    {
        $text = "When CARDNAME enters, sacrifice it unless you return an enchantment to its owner's hand.";
        $theirs = $this->made(1, 'Enchantment', '');
        $drake = $this->does($text, more: ['power' => '2', 'toughness' => '2'], type: 'Creature — Drake');
        $this->says('accept');
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD], [$this->zone($theirs), $this->zone($drake)]);
        $second = $this->does($text, more: ['power' => '2', 'toughness' => '2'], type: 'Creature — Drake');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($second));
    }

    /** Volatile Arsonist: a creature, a player, or both. */
    public function testDamageToEachOfThose(): void
    {
        $arsonist = $this->bear(0, 'Arsonist', "Whenever CARDNAME attacks, it deals 1 damage to each of up to one target creature, up to one target player, and/or up to one target planeswalker.");
        $weak = $this->bear(1, 'Weak', more: ['toughness' => '1']);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$arsonist]);
        $this->game->chooseTriggerTargets(0, ["o:{$weak}", 'p:1', '-']);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, 19], [$this->zone($weak), $this->life(1)]);
    }

    /** Furnace-Blessed Conqueror: a copy with as many counters, for one attack. */
    public function testACopyWithAsManyCounters(): void
    {
        $bear = $this->bear(0, 'Conqueror', 'Whenever CARDNAME attacks, create a tapped and attacking token that\'s a copy of it. Put a +1/+1 counter on that token for each +1/+1 counter on CARDNAME. Sacrifice that token at the beginning of the next end step.');
        $this->does('Put two +1/+1 counters on target creature.', [$bear]);
        $this->attacks($bear);
        [$token] = array_values($this->tokens(0));
        $this->assertSame([2, true, 4], [$token->counter('+1/+1'), $token->tapped, $this->game->power($token)]);
        $this->damageIsDealt();
        $this->assertSame(12, $this->life(1));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([[], GameObject::BATTLEFIELD], [array_values($this->tokens(0)), $this->zone($bear)]);
    }

    /** Chocobo Kick: twice as much when it was kicked. */
    public function testTwiceThatMuchWhenKicked(): void
    {
        $text = "Kicker—Return a land you control to its owner's hand.\nTarget creature you control deals damage equal to its power to target creature an opponent controls. If CARDNAME was kicked, the creature you control deals twice that much damage instead.";
        $mine = $this->bear(0);
        [$land] = $this->lands(0, 'Forest', 1);
        foreach ([['hand', 2], ['kick', 4]] as [$how, $damage]) {
            $wall = $this->bear(1, "Wall {$damage}", more: ['toughness' => '9']);
            $this->game->cast(0, $this->made(0, 'Sorcery', $text, [], GameObject::HAND), 0, ["o:{$mine}", "o:{$wall}"], ...($how === 'kick' ? ['kick'] : []));
            $this->settle();
            $this->assertSame($damage, $this->game->objects[$wall]->damage);
        }
        $this->assertSame(GameObject::HAND, $this->zone($land));
    }

    /** Chain of Smog: whoever discards may send it on. */
    public function testWhoeverItWasMayCopyIt(): void
    {
        foreach ([0, 0, 0, 1, 1, 1] as $n => $seat) {
            $this->bear($seat, "Card {$n}", zone: GameObject::HAND);
        }
        $this->aims(1, 'Target player discards two cards. That player may copy this spell and may choose a new target for that copy.');
        $this->game->discard(1, array_slice($this->game->players[1]->hand, 0, 2));
        $this->settle();
        $this->game->chooseOptional(1, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->game->chooseTriggerTargets(1, ['p:0']);
        $this->settle();
        $this->game->discard(0, array_slice($this->game->players[0]->hand, 0, 2));
        $this->settle();
        $this->says('decline');
        $this->assertSame([1, 1], [count($this->game->players[0]->hand), count($this->game->players[1]->hand)]);
    }

    /** Cut Short: a tapped creature, or a planeswalker that did something. */
    public function testATappedCreatureOrAPlaneswalkerThatWasActivated(): void
    {
        $text = 'Destroy target planeswalker that was activated this turn or tapped creature.';
        $walker = $this->made(0, 'Planeswalker — Test', '[+1]: You gain 1 life.', ['loyalty' => '3']);
        $bear = $this->bear(1);
        $spell = $this->made(0, 'Instant', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$walker}"]));
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$bear}"]));
        $this->game->activate(0, $walker, 0);
        $this->settle();
        $this->does('Tap target creature.', [$bear]);
        $this->does($text, [$walker]);
        $this->does($text, [$bear]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($walker), $this->zone($bear)]);
    }

    /** Enslaved Horror: each other player, and only they. */
    public function testEachOtherPlayerMayReturnOne(): void
    {
        [$mine, $theirs] = [$this->bear(0, 'Mine', zone: GameObject::GRAVEYARD), $this->bear(1, 'Theirs', zone: GameObject::GRAVEYARD)];
        $this->does('When CARDNAME enters, each other player may return a creature card from their graveyard to the battlefield.', more: ['power' => '4', 'toughness' => '4'], type: 'Creature — Horror');
        $this->game->take(1, [$theirs]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, 1], [$this->zone($mine), $this->zone($theirs), $this->game->objects[$theirs]->controller]);
        $this->assertNull($this->game->choiceAwaiting());
    }

    /** Sheltering Ancient: a counter for each age counter, or it is gone. */
    public function testUpkeepPaidWithCountersForAnother(): void
    {
        $text = 'Cumulative upkeep—Put a +1/+1 counter on a creature an opponent controls.';
        $ancient = $this->bear(1, 'Ancient', $text);
        $bear = $this->bear(0);
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->says('accept', 1);
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($ancient), $this->counters($bear)]);
        $this->passUntil(Step::Upkeep, 4);
        $this->settle();
        $this->says('accept', 1);
        $this->assertSame([GameObject::BATTLEFIELD, 3], [$this->zone($ancient), $this->counters($bear)]);
    }

    /** Nobody to put a counter on: it can't be paid. */
    public function testUpkeepThatCannotBePaid(): void
    {
        $ancient = $this->bear(1, 'Ancient', 'Cumulative upkeep—Put a +1/+1 counter on a creature an opponent controls.');
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($ancient));
    }

    /** Druid of Purification: everyone chooses, then it is all destroyed. */
    public function testWhatEachPlayerChoseIsDestroyed(): void
    {
        [$mine, $relic, $charm] = [$this->made(0, 'Artifact', ''), $this->made(1, 'Artifact', ''), $this->made(1, 'Enchantment', '')];
        $this->does("When CARDNAME enters, starting with you, each player may choose an artifact or enchantment you don't control. Destroy each permanent chosen this way.", more: ['power' => '3', 'toughness' => '3'], type: 'Creature — Druid');
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([0, [$relic, $charm]], [$choice['seat'], $choice['cards']]);
        $this->game->chooseSacrifice(0, $choice['id'], [$relic]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, [$relic, $charm]], [$this->zone($relic), $this->game->choiceAwaiting()['cards']]);
        $this->game->chooseSacrifice(1, $this->game->choiceAwaiting()['id'], []);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$mine, $relic, $charm]));
    }

    /** Borderland Explorer: only who discarded may search. */
    public function testOnlyWhoDiscardedMaySearch(): void
    {
        $held = $this->bear(1, 'Held', zone: GameObject::HAND);
        $this->made(1, 'Basic Land — Forest', '', ['supertypes' => ['Basic']], GameObject::LIBRARY);
        $this->does('When CARDNAME enters, each player may discard a card. Each player who discarded a card this way may search their library for a basic land card, reveal it, put it into their hand, then shuffle.', more: ['power' => '1', 'toughness' => '1'], type: 'Creature — Elf');
        $this->says('accept', 1);
        $this->assertSame([GameObject::GRAVEYARD, 1, 0], [$this->zone($held), count($this->game->players[1]->hand), count($this->game->players[0]->hand)]);
        $this->assertNull($this->game->choiceAwaiting());
    }

    /** Academy Loremaster: one card more, and dearer spells for the one who took it. */
    public function testAnAdditionalCardMakesSpellsDearer(): void
    {
        $this->made(0, 'Enchantment', "At the beginning of each player's draw step, that player may draw an additional card. If they do, spells they cast this turn cost {2} more to cast.");
        $spell = $this->made(1, 'Instant', 'You gain 1 life.', ['manaCost' => '{G}', 'manaValue' => 1], GameObject::HAND);
        $this->lands(1, 'Forest', 2);
        $this->passUntil(Step::Draw, 2);
        $hand = count($this->game->players[1]->hand);
        $this->settle();
        $this->says('accept', 1);
        $this->assertCount($hand + 1, $this->game->players[1]->hand);
        $this->rejects(fn () => $this->game->cast(1, $spell));
        $this->lands(1, 'Forest', 1);
        $this->game->cast(1, $spell);
        $this->settle();
        $this->assertSame(21, $this->life(1));
    }

    /** Zirilan: a Dragon for a turn. */
    public function testADragonForATurn(): void
    {
        $dragon = $this->bear(0, 'Dragon', type: 'Creature — Dragon', zone: GameObject::LIBRARY);
        $this->does('Search your library for a Dragon permanent card, put that card onto the battlefield, then shuffle. That Dragon gains haste until end of turn. Exile it at the beginning of the next end step.');
        $this->game->take(0, [$dragon]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($dragon), $this->game->hasKeyword($this->game->objects[$dragon], 'haste')]);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($dragon));
    }

    /** Kai Winn: a spell of that name, or an ability of something of that name. */
    public function testWhatHasTheChosenName(): void
    {
        $this->bear(1, 'Bolt', '{0}: You gain 1 life.');
        $this->does("As CARDNAME enters, choose a nonland card name.\nWhenever an opponent casts a spell with the chosen name or activates an ability of a source with the chosen name, that player loses 3 life.", more: ['power' => '2', 'toughness' => '2'], type: 'Creature — Cleric');
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'Bolt');
        $this->settle();
        $spell = $this->made(1, 'Instant', 'You gain 1 life.', ['name' => 'Bolt'], GameObject::HAND);
        $other = $this->made(1, 'Instant', 'You gain 1 life.', ['name' => 'Else'], GameObject::HAND);
        foreach ([[$spell, 18], [$other, 19]] as [$id, $life]) {
            $this->game->pass(0);
            $this->game->cast(1, $id);
            $this->settle();
            $this->assertSame($life, $this->life(1));
        }
        $this->game->pass(0);
        $this->game->activate(1, $this->game->permanents(1)[0]->id, 0);
        $this->settle();
        $this->assertSame(17, $this->life(1));
    }

    /** Airtight Alibi: untapped, safe for a turn, and no longer suspected. */
    public function testItIsNoLongerSuspected(): void
    {
        $bear = $this->bear(0);
        $this->does('Tap target creature. Suspect it.', [$bear]);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'menace'));
        $aura = $this->does("Enchant creature\nWhen CARDNAME enters, untap enchanted creature. It gains hexproof until end of turn. If it's suspected, it's no longer suspected.\nEnchanted creature gets +2/+2 and can't become suspected.", [$bear], type: 'Enchantment — Aura');
        $this->settle();
        $object = $this->game->objects[$bear];
        $this->assertSame([false, true, false, 4], [$object->tapped, $this->game->hasKeyword($object, 'hexproof'), $this->game->hasKeyword($object, 'menace'), $this->game->power($object)]);
        $this->does('Suspect target creature.', [$bear]);
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$bear], 'menace'));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($aura));
    }

    /** Edgar's Awakening: a sorcery that does something as it is discarded. */
    public function testASorceryThatIsDiscarded(): void
    {
        $bear = $this->bear(0, zone: GameObject::GRAVEYARD);
        $this->made(0, 'Sorcery', "Return target creature card from your graveyard to the battlefield.\nWhen you discard CARDNAME, you may pay {0}. When you do, return target creature card from your graveyard to your hand.", [], GameObject::HAND);
        $this->does('Discard a card.');
        $this->says('accept');
        $this->assertSame(GameObject::HAND, $this->zone($bear));
    }

    /** Slime Against Humanity: Oozes and cards of its name, in exile and the graveyard. */
    public function testAsManyAsThereAreOozes(): void
    {
        $this->bear(0, 'One', type: 'Creature — Ooze', zone: GameObject::GRAVEYARD);
        $this->bear(0, 'Two', type: 'Creature — Ooze', zone: GameObject::EXILE);
        $this->bear(1, 'Theirs', type: 'Creature — Ooze', zone: GameObject::GRAVEYARD);
        $this->made(0, 'Sorcery', '', ['name' => 'Slime'], GameObject::EXILE);
        $this->does("Create a 0/0 green Ooze creature token with trample. Put X +1/+1 counters on it, where X is two plus the total number of cards you own in exile and in your graveyard that are Oozes or are named CARDNAME.\nA deck can have any number of cards named CARDNAME.", more: ['name' => 'Slime']);
        [$token] = array_values($this->tokens(0));
        $this->assertSame(5, $token->counter('+1/+1'));
    }

    /** Dream Harvest: until it is worth five, and free for a turn. */
    public function testExiledUntilItIsWorthEnough(): void
    {
        foreach ([1, 3, 2, 4] as $value) {
            $ids[] = $this->made(1, 'Instant', 'You gain 1 life.', ['manaCost' => "{{$value}}", 'manaValue' => $value], GameObject::LIBRARY);
        }
        $this->does('Each opponent exiles cards from the top of their library until they have exiled cards with total mana value 5 or greater this way. Until end of turn, you may cast cards exiled this way without paying their mana costs.');
        $this->assertSame([GameObject::LIBRARY, GameObject::LIBRARY, GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), $ids));
        $ways = array_values(array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $ids[3]));
        $this->game->cast(0, $ids[3], 0, [], $ways[0]['how']);
        $this->settle();
        $this->assertSame(21, $this->life(0));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->rejects(fn () => $this->game->cast(0, $ids[2], 0, [], $ways[0]['how']));
    }

    /** Peace in Our Time: a card for no attack, and a counter each time. */
    public function testACardForNoAttack(): void
    {
        $peace = $this->made(0, 'Enchantment', "At the beginning of combat on each player's turn, that player may draw a card. If they do, they can't attack this turn and you put a peace counter on CARDNAME.\nAt the beginning of your upkeep, if CARDNAME has twelve or more peace counters on it, you win the game.");
        $bear = $this->bear(0);
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        $this->says('accept');
        $this->assertSame([1, 1], [$this->counters($peace, 'peace'), count($this->game->players[0]->hand)]);
        $this->assertSame([], array_values(array_intersect([$bear], array_map(fn (GameObject $o) => $o->id, $this->game->attackCandidates(0)))));
        $this->game->objects[$peace]->addCounters('peace', 11);
        $this->passUntil(Step::BeginCombat, 2);
        $this->settle();
        $this->says('decline', 1);
        $this->assertSame(12, $this->counters($peace, 'peace'));
        while ($this->game->winner === null) {
            $this->game->stack === [] ? $this->game->pass($this->game->priority) : $this->settle();
        }
        $this->assertSame([0, 3], [$this->game->winner, $this->game->turn]);
    }

    /** Psychic Rebuttal: what was countered is copied, with spell mastery. */
    public function testWhatWasCounteredIsCopied(): void
    {
        foreach ([1, 2] as $n) {
            $this->made(0, 'Instant', '', ['name' => "Old {$n}"], GameObject::GRAVEYARD);
        }
        $this->game->pass(0);
        $this->game->cast(1, $this->made(1, 'Instant', 'Target player loses 3 life.', [], GameObject::HAND), 0, ['p:0']);
        $this->game->pass(1);
        $this->game->cast(0, $this->made(0, 'Instant', "Counter target instant or sorcery spell that targets you.\nSpell mastery — If there are two or more instant and/or sorcery cards in your graveyard, you may copy the spell countered this way. You may choose new targets for the copy.", [], GameObject::HAND), 0, ['s:'.$this->game->stack[0]['id']]);
        $this->settle();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->game->chooseTriggerTargets(0, ['p:1']);
        $this->settle();
        $this->assertSame([20, 17], [$this->life(0), $this->life(1)]);
    }

    /** Hibernation's End: a creature worth as much as it has counters. */
    public function testWheneverItsUpkeepIsPaid(): void
    {
        $this->bear(1, 'Two', more: ['manaCost' => '{2}', 'manaValue' => 2], zone: GameObject::LIBRARY);
        $one = $this->bear(1, 'One', more: ['manaCost' => '{1}', 'manaValue' => 1], zone: GameObject::LIBRARY);
        $this->bear(1, 'Next', more: ['manaCost' => '{2}', 'manaValue' => 2], zone: GameObject::LIBRARY);
        $end = $this->made(1, 'Enchantment', "Cumulative upkeep {1}\nWhenever you pay CARDNAME's cumulative upkeep, you may search your library for a creature card with mana value equal to the number of age counters on CARDNAME, put it onto the battlefield, then shuffle.");
        $this->lands(1, 'Forest', 1);
        $this->passUntil(Step::Upkeep, 2);
        $this->settle();
        $this->says('accept', 1);
        $this->assertSame([$one], $this->game->choiceAwaiting()['eligible']);
        $this->game->take(1, [$one]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($one), $this->zone($end)]);
    }

    /** Ugin's Mastery: a face-down creature is turned face up for nothing. */
    public function testAFaceDownCreatureIsTurnedFaceUp(): void
    {
        $secret = $this->bear(0, 'Secret', more: ['power' => '4', 'manaCost' => '{4}', 'manaValue' => 4], zone: GameObject::LIBRARY);
        $big = $this->bear(0, 'Big', more: ['power' => '6']);
        $this->made(0, 'Enchantment', "Whenever you cast a colorless creature spell, manifest the top card of your library.\nWhenever you attack with creatures with total power 6 or greater, you may turn a face-down creature you control face up.");
        $this->does('', more: ['power' => '1', 'toughness' => '1', 'colors' => []], type: 'Creature — Golem');
        $this->assertTrue($this->game->objects[$secret]->faceDown);
        $this->attacks($big);
        $this->says('accept');
        $this->assertSame([false, 4], [$this->game->objects[$secret]->faceDown, $this->game->power($this->game->objects[$secret])]);
    }

    /** Doors of Durin: a creature from the top joins the attack. */
    public function testACreatureFromTheTopAttacks(): void
    {
        $bear = $this->bear(0, 'Dwarf', type: 'Creature — Dwarf');
        $this->bear(0, 'Under', zone: GameObject::LIBRARY);
        $top = $this->bear(0, 'Top', zone: GameObject::LIBRARY);
        $this->made(0, 'Artifact', 'Whenever you attack, scry 2, then you may reveal the top card of your library. If a creature card is revealed this way, put it onto the battlefield tapped and attacking. Until your next turn, it gains trample if you control a Dwarf and hexproof if you control an Elf.');
        $this->attacks($bear);
        $this->game->arrange(0, []);
        $this->settle();
        $this->says('accept');
        $object = $this->game->objects[$top];
        $this->assertSame([GameObject::BATTLEFIELD, true, true, false], [$object->zone, $object->tapped, $this->game->hasKeyword($object, 'trample'), $this->game->hasKeyword($object, 'hexproof')]);
        $this->damageIsDealt();
        $this->assertSame(16, $this->life(1));
    }

    /** Etched Slith: a counter of anything else, once it has one more. */
    public function testACounterOfAnotherIsRemoved(): void
    {
        $slith = $this->bear(0, 'Slith', 'Whenever CARDNAME deals combat damage to a player, put a +1/+1 counter on it. When you do, you may remove a counter from another target permanent or opponent.');
        $this->game->players[1]->poison = 2;
        $this->attacks($slith);
        while ($this->game->stack === []) {
            $this->game->pass($this->game->priority);
        }
        $this->settle();
        $this->assertSame(['0', '1'], $this->game->choiceAwaiting()['options']);
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], '1');
        $this->settle();
        $this->assertSame([1, 1], [$this->counters($slith), $this->game->players[1]->poison]);
    }

    /** Dominion Infiltration: as many as X, for a turn. */
    public function testACopyOfEachOfXCreatures(): void
    {
        $bears = [$this->bear(1, 'One'), $this->bear(1, 'Two'), $this->bear(1, 'Three')];
        $this->lands(0, 'Forest', 2);
        $this->does('Choose X target creatures your opponents control. For each of them, create a token that\'s a copy of that creature, except it has changeling. Those tokens gain haste. Exile those tokens at the beginning of the next end step.', [$bears[0], $bears[2]], 2, ['manaCost' => '{X}']);
        $tokens = array_values($this->tokens(0));
        $this->assertSame(['One', 'Three'], array_map(fn (GameObject $o) => $o->name(), $tokens));
        $this->assertSame([true, true], array_map(fn (GameObject $o) => $this->game->hasKeyword($o, 'haste') && $this->game->hasKeyword($o, 'changeling'), $tokens));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([], array_values($this->tokens(0)));
    }

    /** Deathmist Raptor: back, face up or face down. */
    public function testItReturnsFaceUpOrFaceDown(): void
    {
        $raptor = $this->made(0, 'Creature — Dinosaur', 'Whenever a permanent you control is turned face up, you may return CARDNAME from your graveyard to the battlefield face up or face down.', ['power' => '3', 'toughness' => '3'], GameObject::GRAVEYARD);
        $secret = $this->bear(0, 'Secret', more: ['manaCost' => '{0}'], zone: GameObject::LIBRARY);
        $this->does('Manifest the top card of your library.');
        $this->game->activate(0, $secret, 0);
        $this->settle();
        $this->says('decline');
        $this->says('accept');
        $this->assertSame([GameObject::BATTLEFIELD, true, 2], [$this->zone($raptor), $this->game->objects[$raptor]->faceDown, $this->game->power($this->game->objects[$raptor])]);
    }
}
