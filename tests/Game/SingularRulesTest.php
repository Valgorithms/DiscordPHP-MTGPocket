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
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/** Cards whose rule no other card has, each played out. */
final class SingularRulesTest extends CopyTestCase
{
    use PlaysItOut;

    private function inHand(int $seat = 0): int
    {
        return count($this->game->players[$seat]->hand);
    }

    private function emptyHand(int $seat = 0): void
    {
        foreach ($this->game->players[$seat]->hand as $id) {
            $this->game->objects[$id]->zone = GameObject::GONE;
        }
        $this->game->players[$seat]->hand = [];
    }

    /** @return string[] */
    private function zonesOf(int ...$ids): array
    {
        return array_map(fn (int $id): string => $this->zone($id), $ids);
    }

    /** A spell of a seat that is cast at targets and resolves, and nothing after it yet. */
    private function resolves(string $text, array $targets = [], string $type = 'Sorcery', array $more = []): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $this->game->cast(0, $id, 0, $targets);
        $this->resolveOne();
        $this->restore();

        return $id;
    }

    /** Casts what may be cast now, without anything else resolving before. */
    private function castsNow(int $id, array $targets = [], int $seat = 0): void
    {
        $this->assertNotNull($this->how($id, $seat));
        $this->game->cast($seat, $id, 0, $targets, $this->how($id, $seat));
        $this->resolveOne();
    }

    /** Casts a free spell at targets, which may be players, and resolves everything. */
    private function casts(string $text, array $targets = []): int
    {
        $id = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->game->cast(0, $id, 0, $targets);
        $this->settle();

        return $id;
    }

    /** Black Widow: the counter, or their card for the turn, never both. */
    public function testACounterOrTheirCard(): void
    {
        foreach (['accept' => [1, false], 'decline' => [0, true]] as $answer => [$counters, $castable]) {
            $this->setUp();
            $widow = $this->made(0, 'Creature — Human Spy', "Menace\nWhenever CARDNAME deals combat damage to a player, that player exiles cards from the top of their library until they exile a nonland card. You may put a +1/+1 counter on CARDNAME. If you don't, you may cast the exiled nonland card until end of turn and mana of any type can be spent to cast that spell.");
            [$next, $land] = $this->onTop(1, ['Next', 'Creature — Bear', '', ['manaCost' => '{W}']], ['Land', 'Land']);
            $this->lands(0, 'Swamp', 1);
            $this->attacks($widow);
            $this->passUntil(Step::CombatDamage);
            $this->settle();
            $this->assertSame([GameObject::EXILE, GameObject::EXILE], $this->zonesOf($next, $land));
            $this->says($answer);
            $this->passUntil(Step::PostcombatMain);
            $this->assertSame([$counters, $castable], [$this->counters($widow), $this->how($next) !== null]);
            if ($castable) {
                // Any type of mana will do.
                $this->game->cast(0, $next, 0, [], $this->how($next));
                $this->settle();
                $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($next), $this->game->objects[$next]->controller]);
            }
        }
    }

    /** Allure of the Unknown: the opponent takes one and may cast it, and it is theirs then. */
    public function testAnOpponentCastsOneOfYourCards(): void
    {
        $cards = $this->onTop(0, ['One'], ['Two'], ['Land', 'Land'], ['Three'], ['Four'], ['Free', 'Creature — Bear', '', ['manaCost' => '{7}']]);
        $hand = $this->inHand();
        $this->resolves('Reveal the top six cards of your library. An opponent exiles a nonland card from among them, then you put the rest into your hand. That opponent may cast the exiled card without paying its mana cost.');
        $this->rejects(fn () => $this->game->take(0, [$cards[5]]));
        $this->rejects(fn () => $this->game->take(1, [$cards[2]]));
        $this->game->take(1, [$cards[5]]);
        $this->assertSame(5, $this->inHand() - $hand);
        $this->assertSame([GameObject::EXILE, null], [$this->zone($cards[5]), $this->how($cards[5])]);
        $this->assertStringContainsString('Bob may cast Free', implode("\n", $this->game->log));
        $this->game->pass(0);
        $this->castsNow($cards[5], [], 1);
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($cards[5]), $this->game->objects[$cards[5]]->controller]);
    }

    /** Brilliant Ultimatum: one pile of five, its lands and spells. */
    public function testPlayingOnePileOfFive(): void
    {
        [$land, $spell, $other, $more, $last] = $this->onTop(0, ['Land', 'Land'], ['Spell', 'Sorcery', 'You gain 5 life.', ['manaCost' => '{7}']], ['Other', 'Sorcery', 'You gain 1 life.'], ['More'], ['Last']);
        $this->resolves('Exile the top five cards of your library. An opponent separates those cards into two piles. You may play lands and cast spells from one of those piles. If you cast a spell this way, you cast it without paying its mana cost.');
        $this->rejects(fn () => $this->game->take(0, [$other]));
        $this->takes([$other, $more, $last], 1);
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'two');
        $this->assertNull($this->how($other));
        $this->game->playLand(0, $land, $this->how($land));
        $this->castsNow($spell);
        $this->assertSame([25, GameObject::BATTLEFIELD, GameObject::EXILE], [$this->life(0), ...$this->zonesOf($land, $other)]);
    }

    /** Hostile Negotiations: the opponent sees only the pile that was turned up. */
    public function testOnePileFaceUpAndOneFaceDown(): void
    {
        $cards = $this->onTop(0, ['Sixth'], ['Fifth'], ['Fourth'], ['Third'], ['Second'], ['First']);
        $hand = $this->inHand();
        $this->resolves('Exile the top three cards of your library in a face-down pile, then exile the top three cards of your library in another face-down pile. Look at the cards in each pile, then turn a pile of your choice face up. An opponent chooses one of those piles. Put that pile into your hand and the other into your graveyard. You lose 3 life.', [], 'Instant');
        $this->assertCount(6, array_filter($cards, fn (int $id) => $this->zone($id) === GameObject::EXILE));
        $this->assertStringNotContainsString('First', implode("\n", $this->game->log));
        $prompt = (new \ReflectionMethod(MatchMessageBuilder::class, 'topPrompt'))->invoke(null, $this->game);
        $this->assertMatchesRegularExpression('/The first pile:.*First.*Third.*The second pile:.*Fourth.*Sixth.*pile to turn face up/s', $prompt);
        $this->takes([$cards[5]]);
        $this->assertStringContainsString('First, Second, Third; and 3 cards face down', implode("\n", $this->game->log));
        $this->assertStringNotContainsString('Fourth', implode("\n", $this->game->log));
        $this->restore();
        $this->rejects(fn () => $this->word('one'));
        $this->word('two', 1);
        $this->assertSame([3, 17], [$this->inHand() - $hand, $this->life(0)]);
        $this->assertSame([...array_fill(0, 3, GameObject::HAND), ...array_fill(0, 3, GameObject::GRAVEYARD)], $this->zonesOf(...$cards));
    }

    /** Hostile Negotiations, played by the practice bot on both sides. */
    public function testTheBotChoosesOneOfTwoPiles(): void
    {
        $hand = $this->inHand();
        $this->resolves('Exile the top three cards of your library in a face-down pile, then exile the top three cards of your library in another face-down pile. Look at the cards in each pile, then turn a pile of your choice face up. An opponent chooses one of those piles. Put that pile into your hand and the other into your graveyard. You lose 3 life.', [], 'Instant');
        $this->assertTrue(PracticeBot::act($this->game, 0));
        $this->assertTrue(PracticeBot::act($this->game, 1));
        $this->assertSame([null, 3], [$this->game->choiceAwaiting(), $this->inHand() - $hand]);
    }

    /** Jace, Architect of Thought: only their attackers shrink; and a card of every library is cast for nothing. */
    public function testShrinkingAttackersAndCastingFromEveryLibrary(): void
    {
        $text = "[+1]: Until your next turn, whenever a creature an opponent controls attacks, it gets -1/-0 until end of turn.\n[−2]: Reveal the top three cards of your library. An opponent separates those cards into two piles. Put one pile into your hand and the other on the bottom of your library in any order.\n[−8]: For each player, search that player's library for a nonland card and exile it, then that player shuffles. You may cast those cards without paying their mana costs.";
        $jace = $this->made(0, 'Planeswalker — Jace', $text);
        $this->game->objects[$jace]->counters['loyalty'] = 9;
        $theirs = $this->bear(1);
        $this->uses($jace);
        $this->passUntil(Step::DeclareAttackers, 2);
        $this->game->declareAttackers(1, [$theirs]);
        $this->settle();
        $this->assertSame([1, 2], [$this->game->power($this->game->objects[$theirs]), $this->game->toughness($this->game->objects[$theirs])]);
        $this->passUntil(Step::PrecombatMain, 3);
        [$mine] = $this->onTop(0, ['Mine', 'Sorcery', 'You gain 5 life.', ['manaCost' => '{7}']]);
        [$other] = $this->onTop(1, ['Other', 'Sorcery', 'You gain 3 life.', ['manaCost' => '{7}']]);
        $this->game->activate(0, $jace, 2, []);
        $this->resolveOne();
        $this->game->take(0, [$mine]);
        $this->restore();
        $this->game->take(0, [$other]);
        $life = $this->life(0);
        $this->castsNow($mine);
        $this->castsNow($other);
        $this->assertSame([$life + 8, GameObject::GRAVEYARD], [$this->life(0), $this->zone($other)]);
        $this->assertContains($other, $this->game->players[1]->graveyard);
    }

    /** Say Its Name: three of them find what they call, wherever it is. */
    public function testThreeOfANameFindAnother(): void
    {
        $text = "Mill three cards. Then you may return a creature or land card from your graveyard to your hand.\nExile this card and two other cards named CARDNAME from your graveyard: Search your graveyard, hand, and/or library for a card named Altanak, the Thrice-Called and put it onto the battlefield. If you search your library this way, shuffle. Activate only as a sorcery.";
        $named = fn (): int => $this->made(0, 'Sorcery', $text, ['name' => 'Say Its Name'], GameObject::GRAVEYARD);
        [$first, $second] = [$named(), $named()];
        $found = $this->bear(0, 'Altanak, the Thrice-Called', '', [], zone: GameObject::HAND);
        $this->rejects(fn () => $this->game->activate(0, $first, 0, []));
        $third = $named();
        $this->uses($first);
        $this->finds($found);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD], $this->zonesOf($first, $second, $third, $found));
        [, $kept] = [$this->onTop(0, ['Below'], ['Second']), $this->onTop(0, ['Land', 'Land'], ['Spell', 'Sorcery', 'Draw a card.'])];
        $this->does('Mill three cards. Then you may return a creature or land card from your graveyard to your hand.');
        $this->rejects(fn () => $this->game->take(0, [$kept[1]]));
        $this->takes([$kept[0]]);
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD], $this->zonesOf(...$kept));
    }

    /** Uldaros Theorix: one card of each type at most, and copies worth six in all. */
    public function testCopiesOfAnyTypeWorthSixInAll(): void
    {
        [$bear, $spell, $big, $land] = [
            $this->bear(0, 'Bear', '', ['manaCost' => '{1}{G}'], zone: GameObject::GRAVEYARD),
            $this->made(0, 'Sorcery', 'You gain 5 life.', ['manaCost' => '{3}{W}'], GameObject::GRAVEYARD),
            $this->made(0, 'Artifact', '', ['manaCost' => '{5}'], GameObject::GRAVEYARD),
            $this->made(0, 'Land', '', [], GameObject::GRAVEYARD),
        ];
        $id = $this->bear(0, 'Uldaros', "Flying\nWhen CARDNAME enters, if you cast him, exile up to one target nonland card of each card type from your graveyard. Copy those cards. You may cast any number of spells with total mana value 6 or less from among the copies without paying their mana costs.", ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $id);
        $this->resolveOne();
        // One for each type: an artifact, a battle, a creature, an enchantment, an instant, a planeswalker and a sorcery.
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ['-', '-', "o:{$land}", '-', '-', '-', '-']));
        $this->game->chooseTriggerTargets(0, ["o:{$big}", '-', "o:{$bear}", '-', '-', '-', "o:{$spell}"]);
        $this->resolveOne();
        $this->restore();
        $copies = [];
        foreach ($this->game->plays(0) as $play) {
            $copies[$this->game->objects[$play['id']]->printed()->typeLine] = $play;
        }
        $this->assertEqualsCanonicalizing(['Sorcery', 'Artifact', 'Creature — Bear'], array_keys($copies));
        $this->assertGreaterThan($id, min(array_column($copies, 'id')));
        $this->castsNow($copies['Creature — Bear']['id']);
        // Four are left, and the artifact is worth five.
        $this->assertNull($this->how($copies['Artifact']['id']));
        $this->castsNow($copies['Sorcery']['id']);
        $this->settle();
        $this->assertSame([25, ['Bear']], [$this->life(0), array_map(fn (GameObject $o): string => $o->name(), $this->tokens(0))]);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::EXILE, GameObject::GRAVEYARD], $this->zonesOf($bear, $spell, $big, $land));
    }

    /** Reversal of Fortune: their card stays, and the copy is cast. */
    public function testCastingACopyOfACardInTheirHand(): void
    {
        foreach (['accept', 'decline'] as $answer) {
            $this->setUp();
            $this->emptyHand(1);
            [$first, $second, $bear] = [$this->made(1, 'Sorcery', 'You gain 5 life.', ['manaCost' => '{7}'], GameObject::HAND), $this->made(1, 'Instant', 'You gain 3 life.', ['manaCost' => '{7}'], GameObject::HAND), $this->bear(1, zone: GameObject::HAND)];
            $this->resolves('Target opponent reveals their hand. You may copy an instant or sorcery card in it. If you do, you may cast the copy without paying its mana cost.', ['p:1']);
            $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $bear));
            $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $first);
            $this->restore();
            $copies = array_values(array_filter($this->game->plays(0), fn (array $play) => $play['id'] > $bear));
            $this->assertCount(1, $copies);
            if ($answer === 'accept') {
                $this->game->cast(0, $copies[0]['id'], 0, [], $copies[0]['how']);
            }
            $this->settle();
            $this->assertSame([$answer === 'accept' ? 25 : 20, 20], [$this->life(0), $this->life(1)]);
            $this->assertSame([$first, $second, $bear], $this->game->players[1]->hand);
            $this->assertNotContains($copies[0]['id'], [...$this->game->exile, ...$this->game->players[0]->graveyard]);
        }
    }

    /** Invoke Calamity: two spells from both places, worth six in all, which are exiled afterwards. */
    public function testTwoSpellsWorthSixFromHandAndGraveyard(): void
    {
        $spell = fn (string $cost, string $zone, int $life): int => $this->made(0, 'Sorcery', "You gain {$life} life.", ['manaCost' => $cost], $zone);
        [$held, $buried, $big, $third] = [$spell('{4}', GameObject::HAND, 1), $spell('{2}', GameObject::GRAVEYARD, 10), $spell('{3}', GameObject::GRAVEYARD, 100), $spell('{0}', GameObject::GRAVEYARD, 1000)];
        $calamity = $this->resolves('You may cast up to two instant and/or sorcery spells with total mana value 6 or less from your graveyard and/or hand without paying their mana costs. If those spells would be put into your graveyard, exile them instead. Exile CARDNAME.', [], 'Instant');
        $this->assertSame(GameObject::EXILE, $this->zone($calamity));
        foreach ([$held, $buried, $big, $third] as $id) {
            $this->assertNotNull($this->how($id));
        }
        $this->castsNow($held);
        $this->assertNull($this->how($big));
        $this->restore();
        $this->castsNow($buried);
        $this->assertNull($this->how($third));
        $this->settle();
        $this->assertSame([31, GameObject::EXILE, GameObject::EXILE, GameObject::GRAVEYARD], [$this->life(0), ...$this->zonesOf($held, $buried, $big)]);
    }

    /** Infinite Diversity: a copy for each creature type, but none for Borg. */
    public function testACopyForEachCreatureType(): void
    {
        $this->bear(0, type: 'Creature — Human Spy');
        $this->bear(0, type: 'Creature — Human Bear');
        $this->bear(0, type: 'Creature — Borg Drone');
        $this->bear(1, type: 'Creature — Elf');
        $spell = $this->made(0, 'Sorcery', 'You gain 5 life.', ['manaCost' => '{7}'], GameObject::GRAVEYARD);
        $cast = $this->resolves('Federation — Exile target instant or sorcery card from your graveyard. Copy that card X times, where X is the number of creature types among non-Borg creatures you control. You may cast the copies without paying their mana costs. Exile CARDNAME.', ["o:{$spell}"]);
        for ($copies = 0; $copies < 9 && ($next = array_values(array_filter($this->game->plays(0), fn (array $play) => $play['id'] > $cast))[0] ?? null) !== null; $copies++) {
            $this->game->cast(0, $next['id'], 0, [], $next['how']);
            $this->resolveOne();
        }
        $this->settle();
        $this->assertSame([3, 35], [$copies, $this->life(0)]);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], $this->zonesOf($spell, $cast));
    }

    /** Grinning Totem: their card until your next upkeep, and then it is buried, unless it was played. */
    public function testTheirCardUntilTheNextUpkeep(): void
    {
        $text = "{2}, {T}, Sacrifice CARDNAME: Search target opponent's library for a card and exile it. Then that player shuffles. Until the beginning of your next upkeep, you may play that card. At the beginning of your next upkeep, if you haven't played it, put it into its owner's graveyard.";
        foreach ([true, false] as $played) {
            $this->setUp();
            [$found] = $this->onTop(1, ['Found', 'Artifact', '', ['manaCost' => '{0}']]);
            $this->lands(0, 'Swamp', 2);
            $totem = $this->made(0, 'Artifact', $text);
            $this->uses($totem, 0, ['p:1']);
            $this->finds($found);
            $this->assertSame([GameObject::GRAVEYARD, GameObject::EXILE], $this->zonesOf($totem, $found));
            if ($played) {
                $this->game->cast(0, $found, 0, [], $this->how($found));
                $this->settle();
            }
            $this->passUntil(Step::PrecombatMain, 2);
            $this->assertNull($this->how($found, 1));
            $this->passUntil(Step::PrecombatMain, 3);
            $this->assertSame([$played ? GameObject::BATTLEFIELD : GameObject::GRAVEYARD, null], [$this->zone($found), $this->how($found)]);
            $this->assertSame($played ? [] : [$found], array_values(array_intersect($this->game->players[1]->graveyard, [$found])));
        }
    }

    /** Leonardo da Vinci: only a discarded artifact comes back, as a Thopter. */
    public function testADiscardedArtifactFlies(): void
    {
        $text = "{3}{U}{U}: Until end of turn, Thopters you control have base power and toughness X/X, where X is the number of cards in your hand.\n{2}{U}, {T}: Draw a card, then discard a card. If the discarded card was an artifact card, exile it from your graveyard. If you do, create a token that's a copy of it, except it's a 0/2 Thopter artifact creature with flying in addition to its other types.";
        foreach (['Artifact' => 1, 'Sorcery' => 0] as $type => $made) {
            $this->setUp();
            $this->lands(0, 'Island', 8);
            $leo = $this->made(0, 'Creature — Human Artificer', $text);
            $card = $this->made(0, $type, '', ['name' => 'Gear'], GameObject::HAND);
            $this->game->activate(0, $leo, 1, []);
            $this->settle();
            $this->game->discard(0, [$card]);
            $this->settle();
            $this->assertCount($made, $this->tokens(0));
            $this->assertSame($made === 1 ? GameObject::EXILE : GameObject::GRAVEYARD, $this->zone($card));
            if ($made === 1) {
                $this->assertSame('Gear 0/2 Artifact Creature — Thopter', $this->is($this->tokens(0)[0]));
                $this->assertTrue($this->game->hasKeyword($this->tokens(0)[0], 'flying'));
                $this->uses($leo);
                $this->assertSame($this->inHand(), $this->game->power($this->tokens(0)[0]));
            }
        }
    }

    /** Thought Prison: whoever casts something of that color or that mana value is hurt. */
    public function testAThoughtThatHurts(): void
    {
        $text = "Imprint — When CARDNAME enters, you may have target player reveal their hand. If you do, choose a nonland card from it and exile that card.\nWhenever a player casts a spell that shares a color or mana value with the exiled card, CARDNAME deals 2 damage to that player.";
        $held = $this->made(1, 'Sorcery', 'You gain 1 life.', ['manaCost' => '{2}{R}', 'colors' => ['R']], GameObject::HAND);
        $land = $this->made(1, 'Land', '', [], GameObject::HAND);
        $prison = $this->made(0, 'Artifact', $text, [], GameObject::HAND);
        $this->game->cast(0, $prison);
        $this->resolveOne();
        $this->aims('p:1');
        $this->rejects(fn () => $this->game->take(0, [$land]));
        $this->takes([$held]);
        $this->assertSame(GameObject::EXILE, $this->zone($held));
        $this->lands(0, 'Mountain', 3);
        foreach ([['{R}', 18], ['{3}', 16], ['{1}', 16]] as [$cost, $life]) {
            $this->game->cast(0, $this->made(0, 'Artifact', '', ['manaCost' => $cost, 'colors' => $cost === '{R}' ? ['R'] : []], GameObject::HAND));
            $this->settle();
            $this->assertSame([$life, 20], [$this->life(0), $this->life(1)], $cost);
            array_map(fn (GameObject $o) => $o->tapped = false, $this->game->permanents(0));
        }
    }

    /** Thought Prison with nothing in it: nobody is hurt, not even for a spell worth nothing. */
    public function testAnEmptyPrisonHurtsNobody(): void
    {
        $this->does("Imprint — When CARDNAME enters, you may have target player reveal their hand. If you do, choose a nonland card from it and exile that card.\nWhenever a player casts a spell that shares a color or mana value with the exiled card, CARDNAME deals 2 damage to that player.", type: 'Artifact');
        $this->bear(1, zone: GameObject::HAND);
        $this->aims('p:1');
        $this->takes([]);
        $this->does('You gain 1 life.');
        $this->assertSame(21, $this->life(0));
    }

    /** Channel Harm: what they would have done to you and yours is done to a creature. */
    public function testPreventedDamageIsSentOn(): void
    {
        foreach (['accept' => GameObject::GRAVEYARD, 'decline' => GameObject::BATTLEFIELD] as $answer => $zone) {
            $this->setUp();
            $mine = $this->bear(0);
            $big = $this->bear(1, 'Big', '', ['toughness' => '3']);
            $this->passUntil(Step::PrecombatMain, 2);
            $theirs = $this->made(1, 'Instant', 'CARDNAME deals 3 damage to any target.', [], GameObject::HAND);
            $own = $this->made(0, 'Instant', 'CARDNAME deals 2 damage to any target.', [], GameObject::HAND);
            $harm = $this->made(0, 'Instant', "Prevent all damage that would be dealt to you and permanents you control this turn by sources you don't control. If damage is prevented this way, you may have CARDNAME deal that much damage to target creature.", [], GameObject::HAND);
            $this->game->pass(1);
            $this->game->cast(0, $harm, 0, ["o:{$big}"]);
            $this->settle();
            $this->game->cast($this->game->priority, $this->game->priority === 1 ? $theirs : $own, 0, ["o:{$mine}"]);
            $this->settle();
            $this->says($answer);
            $this->assertSame([GameObject::BATTLEFIELD, $zone], $this->zonesOf($mine, $big));
            // Your own source is another matter.
            if ($this->game->priority === 1) {
                $this->game->pass(1);
            }
            $this->game->cast(0, $own, 0, ['p:0']);
            $this->settle();
            $this->assertSame(18, $this->life(0));
        }
    }

    /** The Irencrag: it becomes an Equipment with a name of its own, for good. */
    public function testBecomingAnotherLegend(): void
    {
        foreach (['accept', 'decline'] as $answer) {
            $this->setUp();
            $crag = $this->made(0, 'Legendary Artifact', "{T}: Add {C}.\nWhenever a legendary creature you control enters, you may have CARDNAME become a legendary Equipment artifact named Everflame, Heroes' Legacy. If you do, it gains equip {3} and \"Equipped creature gets +3/+3\" and loses all other abilities.", ['name' => 'The Irencrag']);
            $hero = $this->bear(0, 'Hero', '', ['manaCost' => '{0}'], 'Legendary Creature — Bear', GameObject::HAND);
            $plain = $this->bear(0, 'Plain', '', ['manaCost' => '{0}'], zone: GameObject::HAND);
            $this->game->cast(0, $plain);
            $this->settle();
            $this->assertNull($this->game->choiceAwaiting());
            $this->game->cast(0, $hero);
            $this->settle();
            $this->says($answer);
            $this->lands(0, 'Swamp', 3);
            if ($answer === 'decline') {
                $this->assertSame('The Irencrag Legendary Artifact', $this->is($crag));
                continue;
            }
            $this->assertSame("Everflame, Heroes' Legacy Legendary Artifact — Equipment", $this->is($crag));
            $this->assertCount(1, $this->game->objects[$crag]->definition()->activated);
            $this->uses($crag, 0, [$hero]);
            $this->assertSame([5, 2], [$this->game->power($this->game->objects[$hero]), $this->game->power($this->game->objects[$plain])]);
            $this->passUntil(Step::PrecombatMain, 3);
            $this->assertSame(5, $this->game->power($this->game->objects[$hero]));
        }
    }

    /** Tamiyo, Field Researcher: a card for each of the two that connects, until her next turn. */
    public function testEitherOfTwoCreaturesDraws(): void
    {
        $text = "[+1]: Choose up to two target creatures. Until your next turn, whenever either of those creatures deals combat damage, you draw a card.\n[−2]: Tap up to two target nonland permanents. They don't untap during their controller's next untap step.\n[−7]: Draw three cards. You get an emblem with \"You may cast spells from your hand without paying their mana costs.\"";
        foreach ([2, 1] as $chosen) {
            $this->setUp();
            $tamiyo = $this->made(0, 'Planeswalker — Tamiyo', $text);
            $this->game->objects[$tamiyo]->counters['loyalty'] = 4;
            [$one, $two, $three] = [$this->bear(0), $this->bear(0), $this->bear(0)];
            $this->uses($tamiyo, 0, [$one, $chosen === 2 ? $two : '-']);
            $hand = $this->inHand();
            $this->attacks($one, $two, $three);
            $this->passUntil(Step::PostcombatMain);
            $this->settle();
            $this->assertSame([$chosen, 14], [$this->inHand() - $hand, $this->life(1)]);
            $this->passUntil(Step::PrecombatMain, 3);
            $this->uses($tamiyo, 1, [$one, '-']);
            $this->assertTrue($this->game->objects[$one]->tapped);
            $hand = $this->inHand();
            $this->attacks($two);
            $this->passUntil(Step::PostcombatMain);
            $this->assertSame($hand, $this->inHand());
            $this->passUntil(Step::PrecombatMain, 5);
            $this->assertTrue($this->game->objects[$one]->tapped);
        }
    }

    /** Kotose: all cards of that name are gone, and one of them may be played with any mana. */
    public function testPlayingOneOfTheNamesakes(): void
    {
        $same = ['name' => 'Same', 'manaCost' => '{W}'];
        [$buried, $held] = [$this->bear(1, 'Same', '', $same, zone: GameObject::GRAVEYARD), $this->bear(1, 'Same', '', $same, zone: GameObject::HAND)];
        [$deep, $other] = $this->onTop(1, ['Same', 'Creature — Bear', '', $same], ['Other']);
        $forest = $this->made(1, 'Basic Land — Forest', '', [], GameObject::GRAVEYARD);
        $kotose = $this->bear(0, 'Kotose', "When CARDNAME enters, exile target card other than a basic land card from an opponent's graveyard. Search that player's graveyard, hand, and library for any number of cards with the same name as that card and exile them. Then that player shuffles. For as long as you control CARDNAME, you may play one of the exiled cards, and you may spend mana as though it were mana of any color to cast it.", ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $kotose);
        $this->resolveOne();
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$forest}"]));
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::EXILE, GameObject::LIBRARY], $this->zonesOf($buried, $held, $deep, $other));
        $this->lands(0, 'Swamp', 2);
        $this->assertSame([true, true, true], array_map(fn (int $id): bool => $this->how($id) !== null, [$buried, $held, $deep]));
        $this->game->cast(0, $deep, 0, [], $this->how($deep));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, null, null], [$this->zone($deep), $this->how($buried), $this->how($held)]);
    }

    /** Suppression Ray: as many as the energy paid, of those it has tapped. */
    public function testStunningAsManyAsThePaidEnergy(): void
    {
        [$one, $two, $three, $tapped] = [$this->bear(1), $this->bear(1), $this->bear(1), $this->bear(1)];
        $mine = $this->bear(0);
        $this->game->objects[$tapped]->tapped = true;
        $this->game->players[0]->energy = 3;
        $this->casts('Tap all creatures target player controls. You may pay any amount of {E}. If you do, choose up to that many creatures tapped this way. Put a stun counter on each of them.', ['p:1']);
        $this->word('2');
        $this->rejects(fn () => $this->picks([$one, $tapped]));
        $this->rejects(fn () => $this->picks([$one, $mine]));
        $this->rejects(fn () => $this->picks([$one, $two, $three]));
        $this->picks([$one, $two]);
        $this->assertSame([1, 1, 0, 0], array_map(fn (int $id): int => $this->counters($id, 'stun'), [$one, $two, $three, $tapped]));
        $this->assertSame([1, true, false], [$this->game->players[0]->energy, $this->game->objects[$three]->tapped, $this->game->objects[$mine]->tapped]);
    }

    /** Shrouded Lore: they never name a card twice, and only the last one is yours. */
    public function testPayingForAnotherChoice(): void
    {
        [$one, $two, $three] = array_map(fn (string $name): int => $this->bear(0, $name, zone: GameObject::GRAVEYARD), ['One', 'Two', 'Three']);
        $this->lands(0, 'Swamp', 2);
        $this->casts("Target opponent chooses a card in your graveyard. You may pay {B}. If you do, repeat this process except that opponent can't choose a card already chosen for CARDNAME. Then put the last chosen card into your hand.", ['p:1']);
        $this->rejects(fn () => $this->picks([$one]));
        $this->picks([$one], 1);
        $this->says('accept');
        $this->rejects(fn () => $this->picks([$one], 1));
        $this->picks([$two], 1);
        $this->says('decline');
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND, GameObject::GRAVEYARD], $this->zonesOf($one, $two, $three));
    }

    /** Triple Triad: your own card, and theirs only when it is worth less. */
    public function testPlayingTheCardsThatAreWorthLess(): void
    {
        foreach (['{2}' => true, '{3}' => false, '{7}' => false] as $cost => $playable) {
            $this->setUp();
            $this->made(0, 'Enchantment', 'At the beginning of your upkeep, each player exiles the top card of their library. Until end of turn, you may play the card you own exiled this way and each other card exiled this way with lesser mana value than it without paying their mana costs.');
            $this->passUntil(Step::End, 2);
            [$mine] = $this->onTop(0, ['Mine', 'Creature — Bear', '', ['manaCost' => '{3}']], ['Drawn']);
            array_pop($this->game->players[0]->library);
            [$theirs] = $this->onTop(1, ['Theirs', 'Creature — Bear', '', ['manaCost' => $cost]]);
            $this->passUntil(Step::PrecombatMain, 3);
            $this->assertSame([GameObject::EXILE, GameObject::EXILE], $this->zonesOf($mine, $theirs));
            $this->assertSame($playable, $this->how($theirs) !== null, $cost);
            $this->game->cast(0, $mine, 0, [], $this->how($mine));
            $this->settle();
            if ($playable) {
                $this->game->cast(0, $theirs, 0, [], $this->how($theirs));
                $this->settle();
                $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($theirs), $this->game->objects[$theirs]->controller]);
            }
            $this->assertSame(GameObject::BATTLEFIELD, $this->zone($mine));
            $this->passUntil(Step::PrecombatMain, 4);
            $this->assertNull($this->how($theirs));
        }
    }

    /** Spellweaver Helix: whoever casts the one, its controller casts the other. */
    public function testCastingTheOtherOfTwo(): void
    {
        $spell = fn (string $name, int $life, string $zone = GameObject::GRAVEYARD, int $seat = 0): int => $this->made($seat, 'Sorcery', "You gain {$life} life.", ['name' => $name], $zone);
        $text = "Imprint — When CARDNAME enters, you may exile two target sorcery cards from a single graveyard.\nWhenever a player casts a card, if it has the same name as one of the cards exiled with CARDNAME, you may copy the other. If you do, you may cast the copy without paying its mana cost.";
        foreach ([['One', 1, 20 + 100, 20], ['Two', 0, 20 + 5 + 10, 20], ['Third', 0, 25, 20]] as [$name, $seat, $mine, $theirs]) {
            $this->setUp();
            [$one, $two, $other] = [$spell('One', 10), $spell('Two', 100), $spell('Other', 1000, GameObject::GRAVEYARD, 1)];
            $helix = $this->made(0, 'Artifact', $text, [], GameObject::HAND);
            $this->game->cast(0, $helix);
            $this->resolveOne();
            $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$one}", "o:{$other}"]));
            $this->aims($one, $two);
            $this->says('accept');
            $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::GRAVEYARD], $this->zonesOf($one, $two, $other));
            $cast = $spell($name, 5, GameObject::HAND, $seat);
            if ($seat === 1) {
                $this->passUntil(Step::PrecombatMain, 2);
            }
            $this->game->cast($seat, $cast);
            $this->resolveOne();
            if ($name !== 'Third' && $this->game->priority === 1) {
                $this->game->pass(1);
            }
            $copies = array_values(array_filter($this->game->plays(0), fn (array $play) => $play['id'] > $cast));
            $this->assertCount($name === 'Third' ? 0 : 1, $copies);
            if ($copies !== []) {
                $this->game->cast(0, $copies[0]['id'], 0, [], $copies[0]['how']);
            }
            $this->settle();
            $this->assertSame([$mine, $seat === 1 ? 25 : $theirs], [$this->life(0), $this->life(1)], $name);
            $this->assertSame([GameObject::EXILE, GameObject::EXILE], $this->zonesOf($one, $two));
        }
    }

    /** Mindblaze: exactly as many as were named, no more and no fewer. */
    public function testNamingHowManyThereAre(): void
    {
        foreach (['1' => 20, '2' => 12, '3' => 20] as $number => $life) {
            $this->setUp();
            $this->onTop(1, ['Twice'], ['Other'], ['Twice']);
            $this->bear(1, 'Twice', zone: GameObject::HAND);
            $size = count($this->game->players[1]->library);
            $this->casts('Choose a nonland card name and a number greater than 0. Target player reveals their library. If that library contains exactly the chosen number of cards with the chosen name, CARDNAME deals 8 damage to that player. Then that player shuffles.', ['p:1']);
            $this->word((string) $number);
            $this->word('Twice');
            $this->assertSame([$life, 20, $size], [$this->life(1), $this->life(0), count($this->game->players[1]->library)]);
        }
    }

    /** Journey to the Oracle: with eight lands it comes back for a card. */
    public function testTheJourneyBeginsAgain(): void
    {
        foreach ([8 => GameObject::HAND, 7 => GameObject::GRAVEYARD] as $lands => $zone) {
            $this->setUp();
            $this->emptyHand();
            $this->lands(0, 'Forest', $lands - 1);
            $land = $this->made(0, 'Land', '', [], GameObject::HAND);
            $paid = $this->bear(0, zone: GameObject::HAND);
            $spell = $this->casts("You may put any number of land cards from your hand onto the battlefield. Then if you control eight or more lands, you may discard a card. If you do, return CARDNAME to its owner's hand.");
            $this->rejects(fn () => $this->answer($paid));
            $this->answer($land);
            if ($lands === 8) {
                $this->says('accept');
            }
            $this->assertNull($this->game->choiceAwaiting());
            $this->assertSame([GameObject::BATTLEFIELD, $zone, $lands === 8 ? GameObject::GRAVEYARD : GameObject::HAND], $this->zonesOf($land, $spell, $paid));
        }
    }

    /** Mnemonic Deluge: three copies, each of which may be cast. */
    public function testThreeCopiesOfOneCard(): void
    {
        $spell = $this->made(1, 'Sorcery', 'You gain 5 life.', ['manaCost' => '{7}'], GameObject::GRAVEYARD);
        $cast = $this->resolves('Exile target instant or sorcery card from a graveyard. Copy that card three times. You may cast the copies without paying their mana costs. Exile CARDNAME.', ["o:{$spell}"]);
        $copies = array_values(array_filter($this->game->plays(0), fn (array $play) => $play['id'] > $cast));
        $this->assertCount(3, $copies);
        $this->castsNow($copies[1]['id']);
        $this->castsNow($copies[0]['id']);
        $this->settle();
        $this->assertSame([30, GameObject::EXILE, GameObject::EXILE], [$this->life(0), ...$this->zonesOf($spell, $cast)]);
        $this->assertNotContains($copies[2]['id'], $this->game->exile);
    }
}
