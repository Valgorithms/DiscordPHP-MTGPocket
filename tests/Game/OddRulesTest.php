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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Tutorial\PracticeBot;

/** More rules that one or two cards have for themselves, played out. */
final class OddRulesTest extends CopyTestCase
{
    use PlaysItOut;

    /** Vexing Arcanix; Conundrum Sphinx: whoever names a card reveals their own. */
    public function testTheTopCardIsNamed(): void
    {
        $this->lands(0, 'Island', 8);
        $arcanix = $this->made(0, 'Artifact', '{3}, {T}: Target player chooses a card name, then reveals the top card of their library. If that card has the chosen name, that player puts it into their hand. Otherwise, they put it into their graveyard and CARDNAME deals 2 damage to them.');
        [$under, $top] = $this->onTop(1, ['Under'], ['Top']);
        $this->uses($arcanix, 0, ['p:1']);
        $this->rejects(fn () => $this->word('Top'));
        $this->restore();
        $this->word('Top', 1);
        $this->assertSame([GameObject::HAND, 20], [$this->zone($top), $this->life(1)]);
        $this->game->objects[$arcanix]->tapped = false;
        $this->uses($arcanix, 0, ['p:1']);
        $this->word('Top', 1);
        $this->assertSame([GameObject::GRAVEYARD, 18, 20], [$this->zone($under), $this->life(1), $this->life(0)]);

        $sphinx = $this->bear(0, 'Sphinx', 'Whenever CARDNAME attacks, each player chooses a card name. Then each player reveals the top card of their library. If the card a player revealed has the name they chose, that player puts it into their hand. If it doesn\'t, that player puts it on the bottom of their library.');
        [$mine] = $this->onTop(0, ['Mine']);
        [$theirs] = $this->onTop(1, ['Theirs']);
        $this->attacks($sphinx);
        $this->word('Theirs');
        $this->restore();
        $this->word('Theirs', 1);
        $this->assertSame([GameObject::LIBRARY, GameObject::HAND], [$this->zone($mine), $this->zone($theirs)]);
        $this->assertSame($mine, $this->game->players[0]->library[0]);
    }

    /** Liar's Pendulum: the opponent guesses, and only a hand that is shown proves them wrong. */
    public function testAnOpponentGuessesWhatIsInAHand(): void
    {
        $this->lands(0, 'Island', 8);
        $pendulum = $this->made(0, 'Artifact', '{2}, {T}: Choose a card name. Target opponent guesses whether a card with that name is in your hand. You may reveal your hand. If you do and your opponent guessed wrong, draw a card.');
        $this->bear(0, 'Held', zone: GameObject::HAND);
        foreach ([['Held', 'no', 'accept', 1], ['Held', 'no', 'decline', 0], ['Held', 'yes', 'accept', 0], ['Other', 'yes', 'accept', 1], ['Other', 'no', 'accept', 0]] as [$name, $guess, $shows, $drawn]) {
            $this->game->objects[$pendulum]->tapped = false;
            foreach ($this->game->permanents(0) as $land) {
                $land->tapped = false;
            }
            $hand = count($this->game->players[0]->hand);
            $this->uses($pendulum, 0, ['p:1']);
            $this->word($name);
            $this->rejects(fn () => $this->word('yes'));
            $this->restore();
            $this->word($guess, 1);
            $this->says($shows);
            $this->assertCount($hand + $drawn, $this->game->players[0]->hand, "{$name} {$guess} {$shows}");
        }
    }

    /** Master of Predicaments: which card it is stays hidden until it is cast. */
    public function testAnOpponentGuessesHowBigACardIs(): void
    {
        $master = $this->bear(0, 'Master', "Whenever CARDNAME deals combat damage to a player, choose a card in your hand. That player guesses whether the card's mana value is greater than 4. If the player guessed wrong, you may cast the card without paying its mana cost.");
        [$big, $small, $other] = array_map(fn (string $name) => $this->bear(0, $name, '', ['manaCost' => $name === 'Small' ? '{4}' : '{5}'], zone: GameObject::HAND), ['Big', 'Small', 'Other']);
        $this->attacks($master);
        $this->passUntil(Step::CombatDamage);
        $this->settle();
        $this->picks([$big]);
        $this->restore();
        $this->assertStringNotContainsString('Big', implode(' ', $this->game->log));
        $this->game->chooseWord(1, $this->game->choiceAwaiting()['id'], 'no');
        $this->assertNull($this->how($other));
        $this->game->cast(0, $big, 0, [], $this->how($big));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND], [$this->zone($big), $this->zone($other)]);
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->attacks($master);
        $this->passUntil(Step::CombatDamage);
        $this->settle();
        $this->picks([$small]);
        $this->game->chooseWord(1, $this->game->choiceAwaiting()['id'], 'no');
        $this->assertNull($this->how($small));
    }

    /** Gollum, Scheming Guide: a guess about the kind of the top card. */
    public function testAnOpponentGuessesTheKindOfTheTopCard(): void
    {
        foreach ([['Land', 'yes', false], ['Land', 'no', true], ['Nonland', 'yes', true], ['Nonland', 'no', false]] as [$kind, $guess, $wrong]) {
            $this->setUp();
            $gollum = $this->bear(0, 'Gollum', "Whenever CARDNAME attacks, look at the top two cards of your library, put them back in any order, then choose land or nonland. An opponent guesses whether the top card of your library is the chosen kind. Reveal that card. If they guessed right, remove CARDNAME from combat. Otherwise, you draw a card and CARDNAME can't be blocked this turn.");
            [$bear, $land] = $this->onTop(0, ['Under'], ['Plot', 'Land']);
            $this->attacks($gollum);
            $this->takes([$land]);
            $this->word($kind);
            $this->restore();
            $this->word($guess, 1);
            $this->assertSame($wrong ? [GameObject::HAND, true] : [GameObject::LIBRARY, false], [$this->zone($land), isset($this->game->attackers[$gollum])], "{$kind} {$guess}");
        }
    }

    /** Omen Machine: what is on top is played at once, by whoever's turn it is, and may not be declined. */
    public function testTheTopCardHasToBeCast(): void
    {
        $this->made(0, 'Artifact', "Players can't draw cards.\nAt the beginning of each player's draw step, that player exiles the top card of their library. If it's a land card, the player puts it onto the battlefield. Otherwise, the player casts it without paying its mana cost if able.");
        $victim = $this->bear(0, 'Victim');
        [$aura, $land, $bolt] = $this->onTop(1, ['Curse', 'Enchantment — Aura', "Enchant Dragon\nEnchanted creature gets -1/-1."], ['Plot', 'Land'], ['Bolt', 'Sorcery', 'CARDNAME deals 2 damage to target creature.', ['manaCost' => '{7}']]);
        $this->passUntil(Step::Draw, 2);
        while ($this->game->hasToCast(1) === null) {
            $this->game->pass((int) $this->game->priority);
        }
        $this->restore();
        $this->assertSame([$bolt, null], [$this->game->hasToCast(1), $this->game->hasToCast(0)]);
        $this->rejects(fn () => $this->game->pass(1));
        $this->game->cast(1, $bolt, 0, ["o:{$victim}"], $this->how($bolt, 1));
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($bolt), $this->zone($victim)]);
        $this->passUntil(Step::Draw, 4);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($land), $this->game->objects[$land]->controller]);
        // Nothing it could enchant: it stays in exile.
        $this->passUntil(Step::Draw, 6);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($aura));
    }

    /** Wild Evocation, with the practice bot: a card of its hand, whether it likes it or not. */
    public function testABotCastsWhatItMust(): void
    {
        $this->made(0, 'Enchantment', "At the beginning of each player's upkeep, that player reveals a card at random from their hand. If it's a land card, the player puts it onto the battlefield. Otherwise, the player casts it without paying its mana cost if able.");
        foreach ($this->game->players[1]->hand as $id) {
            $this->game->objects[$id]->zone = GameObject::GONE;
        }
        $this->game->players[1]->hand = [];
        $own = $this->bear(1, 'Own');
        $murder = $this->bear(1, 'Murder', 'Destroy target creature you control.', ['manaCost' => '{4}'], 'Sorcery', GameObject::HAND);
        $this->passUntil(Step::Upkeep, 2);
        while ($this->game->hasToCast(1) === null) {
            $this->game->pass((int) $this->game->priority);
        }
        $this->assertTrue(PracticeBot::act($this->game, 1));
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($murder), $this->zone($own)]);
    }

    /** Spelltwine: a copy of each, both of them cast. */
    public function testCopiesHaveToBeCast(): void
    {
        [$mine, $theirs] = [$this->bear(0, 'Mine', 'You gain 3 life.', [], 'Instant', GameObject::GRAVEYARD), $this->bear(1, 'Theirs', 'You gain 5 life.', [], 'Sorcery', GameObject::GRAVEYARD)];
        $spell = $this->made(0, 'Sorcery', "Exile target instant or sorcery card from your graveyard and target instant or sorcery card from an opponent's graveyard. Copy those cards. Cast the copies if able without paying their mana costs. Exile CARDNAME.", [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ["o:{$mine}", "o:{$theirs}"]);
        $this->resolveOne();
        for ($n = 0; $n < 2; $n++) {
            $this->restore();
            $copy = $this->game->hasToCast(0);
            $this->rejects(fn () => $this->game->pass(0));
            $this->game->cast(0, $copy, 0, [], $this->how($copy));
            $this->resolveOne();
        }
        $this->assertSame([28, null], [$this->life(0), $this->game->hasToCast(0)]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), [$mine, $theirs, $spell]));
    }

    /** Possibility Storm: another card of the same type takes the place of the one that was cast. */
    public function testAnotherCardTakesThePlaceOfASpell(): void
    {
        $this->made(0, 'Enchantment', "Whenever a player casts a spell from their hand, that player exiles it, then exiles cards from the top of their library until they exile a card that shares a card type with it. That player may cast that card without paying its mana cost. Then they put all cards exiled with CARDNAME on the bottom of their library in a random order.");
        foreach ([1, 0] as $turn => $seat) {
            $this->passUntil(Step::PrecombatMain, 1 + ($seat === 1 ? 1 : 2));
            [$under, $creature, $land] = $this->onTop($seat, ['Under'], ['Found', 'Creature — Bear', '', ['manaCost' => '{9}']], ['Plot', 'Land']);
            $cast = $this->bear($seat, 'Cast', '', ['manaCost' => '{0}'], zone: GameObject::HAND);
            $this->game->cast($seat, $cast);
            $this->resolveOne();
            $this->restore();
            $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::EXILE, GameObject::LIBRARY], array_map($this->zone(...), [$cast, $land, $creature, $under]));
            $this->assertNull($this->how($creature, 1 - $seat));
            if ($seat === 1) {
                $this->game->cast($seat, $creature, 0, [], $this->how($creature, $seat));
            }
            $this->settle();
            $this->assertSame([GameObject::LIBRARY, GameObject::LIBRARY, $seat === 1 ? GameObject::BATTLEFIELD : GameObject::LIBRARY], array_map($this->zone(...), [$cast, $land, $creature]));
            $this->assertContains($cast, array_slice($this->game->players[$seat]->library, 0, 3));
        }
    }

    /** Knowledge Pool: a spell goes in, another comes out. */
    public function testASpellIsSwappedForAnotherInThePool(): void
    {
        [$first] = $this->onTop(1, ['First', 'Creature — Bear', '', ['manaCost' => '{8}']], ['Second'], ['Third']);
        $this->made(0, 'Artifact', "When CARDNAME enters, each player exiles the top three cards of their library.\nWhenever a player casts a spell from their hand, that player exiles it. If the player does, they may cast a spell from among other cards exiled with CARDNAME without paying its mana cost.", ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->cast(0, $pool = array_key_last($this->game->objects));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::EXILE], [$this->zone($pool), $this->zone($first)]);
        $cast = $this->bear(0, 'Cast', '', ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $cast);
        $this->resolveOne();
        $this->restore();
        $this->assertSame([GameObject::EXILE, null], [$this->zone($cast), $this->how($cast)]);
        $this->game->cast(0, $first, 0, [], $this->how($first));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0, GameObject::EXILE], [$this->zone($first), $this->game->objects[$first]->controller, $this->zone($cast)]);
    }

    /** Eye of the Storm: every instant and sorcery so far is copied; the copies are no cards, and set off nothing. */
    public function testTheStormCopiesWhatItHasExiled(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a player casts an instant or sorcery card, exile it. Then that player copies each instant or sorcery card exiled with CARDNAME. For each copy, the player may cast the copy without paying its mana cost.');
        $life = [];
        foreach ([0 => 3, 1 => 5] as $seat => $gains) {
            $this->passUntil(Step::PrecombatMain, 1 + $seat);
            $spell = $this->bear($seat, "Gain {$gains}", "You gain {$gains} life.", ['manaCost' => '{0}'], 'Sorcery', GameObject::HAND);
            $this->game->cast($seat, $spell);
            $this->resolveOne();
            $this->restore();
            $this->assertSame(GameObject::EXILE, $this->zone($spell));
            for ($n = 0; $n <= $seat; $n++) {
                $copy = array_values(array_filter($this->game->plays($seat), fn (array $play) => $this->game->objects[$play['id']]->zone === GameObject::EXILE))[0];
                $this->game->cast($seat, $copy['id'], 0, [], $copy['how']);
                $this->resolveOne();
            }
            $this->settle();
            $life[] = $this->life($seat);
        }
        $this->assertSame([23, 28], $life);
    }

    /** Chandra, Pyromaster; Capricious Hellraiser: one of the exiled cards is chosen, and copied so many times. */
    public function testAChosenExiledCardIsCopied(): void
    {
        [$bear, $small, $big] = $this->onTop(0, ['Bear'], ['Small', 'Instant', 'You gain 2 life.'], ['Big', 'Sorcery', 'You gain 5 life.']);
        $this->game->cast(0, $this->made(0, 'Sorcery', 'Exile the top three cards of your library. Choose an instant or sorcery card exiled this way and copy it three times. You may cast the copies without paying their mana costs.', [], GameObject::HAND));
        $this->resolveOne();
        $this->restore();
        $this->rejects(fn () => $this->answer($bear));
        $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $big);
        for ($n = 0; $n < 2; $n++) {
            $play = array_values(array_filter($this->game->plays(0), fn (array $play) => $this->game->objects[$play['id']]->zone === GameObject::EXILE))[0];
            $this->game->cast(0, $play['id'], 0, [], $play['how']);
            $this->resolveOne();
        }
        $this->settle();
        $this->assertSame([30, GameObject::EXILE, GameObject::EXILE, GameObject::EXILE], [$this->life(0), ...array_map($this->zone(...), [$bear, $small, $big])]);
        $this->assertSame([], array_filter($this->game->exile, fn (int $id) => $this->game->objects[$id]->definition()->isToken()));

        $this->bear(0, 'Plot', '', [], 'Land', GameObject::GRAVEYARD);
        $relic = $this->bear(0, 'Relic', '', [], 'Artifact', GameObject::GRAVEYARD);
        $grave = $this->game->players[0]->graveyard;
        foreach (array_diff($grave, [$relic]) as $id) {
            $this->assertNotSame('Relic', $this->game->objects[$id]->name());
        }
        $this->game->cast(0, $this->made(0, 'Creature — Dragon', 'When CARDNAME enters, exile three cards at random from your graveyard. Choose a noncreature, nonland card from among them and copy it. You may cast the copy without paying its mana cost.', ['manaCost' => '{0}'], GameObject::HAND));
        $this->resolveOne();
        $this->resolveOne();
        $this->restore();
        while ($this->game->choiceAwaiting() !== null) {
            $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $relic);
        }
        $play = array_values(array_filter($this->game->plays(0), fn (array $play) => $this->game->objects[$play['id']]->zone === GameObject::EXILE))[0];
        $this->game->cast(0, $play['id'], 0, [], $play['how']);
        $this->settle();
        $this->assertCount(1, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->name() === 'Relic' && $o->definition()->isToken()));
    }

    /** Braids; Creeping Dread: what an opponent gives up shares a card type with what was given up before. */
    public function testWhatIsGivenUpSharesACardType(): void
    {
        $this->made(0, 'Legendary Creature — Nightmare', "At the beginning of your end step, you may sacrifice an artifact, creature, enchantment, land, or planeswalker. If you do, each opponent may sacrifice a permanent of their choice that shares a card type with it. For each opponent who doesn't, that player loses 2 life and you draw a card.");
        $rock = $this->made(0, 'Artifact');
        [$bear, $golem] = [$this->bear(1, 'Theirs'), $this->bear(1, 'Golem', '', [], 'Artifact Creature — Golem')];
        $hand = count($this->game->players[0]->hand);
        $this->passUntil(Step::End);
        $this->settle();
        $this->says('accept');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($rock));
        $this->restore();
        $this->says('accept', 1);
        if ($this->game->choiceAwaiting() !== null) {
            $this->rejects(fn () => $this->picks([$bear], 1));
            $this->picks([$golem], 1);
        }
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, 20], [$this->zone($bear), $this->zone($golem), $this->life(1)]);
        $this->assertCount($hand, $this->game->players[0]->hand);
        // An opponent with nothing of that type has no choice.
        $this->passUntil(Step::PrecombatMain, 3);
        $land = $this->lands(0, 'Swamp', 1)[0];
        $hand = count($this->game->players[0]->hand);
        $this->passUntil(Step::End, 3);
        $this->settle();
        $this->game->objects[$this->bear(0, 'Spare')]->tapped = true;
        $this->says('accept');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($land));
        $this->assertSame(18, $this->life(1));
        $this->assertCount($hand + 1, $this->game->players[0]->hand);
    }

    public function testDiscardedCardsShareACardType(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of your upkeep, each player discards a card. Each opponent who discarded a card that shares a card type with the card you discarded loses 3 life.');
        foreach ([3 => ['Creature — Bear', 17], 5 => ['Sorcery', 17]] as $turn => [$theirs, $life]) {
            $this->passUntil(Step::End, $turn - 1);
            $mine = $this->bear(0, "Mine {$turn}", zone: GameObject::HAND);
            $other = $this->bear(1, "Theirs {$turn}", '', [], $theirs, GameObject::HAND);
            $this->passUntil(Step::Upkeep, $turn);
            $this->settle();
            foreach ([$mine, $other] as $seat => $card) {
                if ($this->game->decision($seat) === 'discard') {
                    $this->game->discard($seat, [$card]);
                    $this->settle();
                }
            }
            $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($mine), $this->zone($other)]);
            $this->assertSame($life, $this->life(1), $theirs);
        }
    }

    /** Spirit-Sister's Call: what is given up shares a type with the target, which can't leave again. */
    public function testATargetTakesThePlaceOfItsLike(): void
    {
        $this->made(0, 'Enchantment', 'At the beginning of your end step, choose target permanent card in your graveyard. You may sacrifice a permanent that shares a card type with the chosen card. If you do, return the chosen card from your graveyard to the battlefield and it gains "If this permanent would leave the battlefield, exile it instead of putting it anywhere else."');
        [$bear, $rock] = [$this->bear(0, 'Bear'), $this->made(0, 'Artifact')];
        $dead = $this->bear(0, 'Dead', zone: GameObject::GRAVEYARD);
        $this->passUntil(Step::End);
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->aims($dead);
        }
        $this->settle();
        $this->restore();
        $this->says('accept');
        if ($this->game->choiceAwaiting() !== null) {
            $this->rejects(fn () => $this->picks([$rock]));
            $this->picks([$bear]);
        }
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$bear, $rock, $dead]));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->dies($dead);
        $this->assertSame(GameObject::EXILE, $this->zone($dead));
    }

    /** Confusion in the Ranks: whoever has what entered chooses what it is exchanged for. */
    public function testWhatEntersIsExchangedForItsLike(): void
    {
        $this->made(0, 'Enchantment', 'Whenever an artifact, creature, or enchantment enters, its controller chooses target permanent another player controls that shares a card type with it. Exchange control of those permanents.');
        [$mine, $other, $rock] = [$this->bear(0, 'Mine'), $this->bear(0, 'Other'), $this->made(0, 'Artifact')];
        $this->passUntil(Step::PrecombatMain, 2);
        $entered = $this->bear(1, 'Entered', '', ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(1, $entered);
        $this->resolveOne();
        $asked = $this->game->triggerAwaitingTargets();
        $this->assertSame([1, [["o:{$mine}", "o:{$other}"]]], [$this->game->choosesTargets($asked), $this->game->awaitedTargets()]);
        $this->restore();
        $this->game->chooseTriggerTargets(1, ["o:{$other}"]);
        $this->settle();
        $this->assertSame([0, 1, 0], array_map(fn (int $id) => $this->game->objects[$id]->controller, [$entered, $other, $mine]));
        $this->passUntil(Step::PrecombatMain, 3);
        $back = $this->bear(0, 'Back', '', ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $back);
        $this->resolveOne();
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->aims($other);
        }
        $this->settle();
        $this->assertSame([1, 0], array_map(fn (int $id) => $this->game->objects[$id]->controller, [$back, $other]));
    }
}
