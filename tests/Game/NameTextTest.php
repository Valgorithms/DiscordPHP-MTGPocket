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
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Tutorial\PracticeBot;

/**
 * Cards that ask for a name: the same as another card's, one that is said,
 * or one a player chooses.
 *
 * @covers \MTGPocket\Game\NameText
 * @covers \MTGPocket\Game\WordChoices
 */
final class NameTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /** Casts a free card, and resolves everything. */
    private function casts(string $type, string $text = '', array $targets = [], int $seat = 0, array $more = []): int
    {
        $id = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->resolves();

        return $id;
    }

    private function uses(int $id, int $index = 0, array $targets = []): void
    {
        $seat = $this->game->objects[$id]->controller;
        $this->game->priority = $seat;
        $this->game->activate($seat, $id, $index, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->resolves();
    }

    private function resolves(): void
    {
        for ($i = 0; $i < 12 && $this->game->stack !== [] && $this->game->choiceAwaiting() === null; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->restore();
    }

    /** Chooses a card name for what asks for one, and resolves everything. */
    private function names(string $name): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['word', 'name'], [$choice['type'] ?? null, $choice['why'] ?? null]);
        $this->restore();
        $this->game->chooseWord($choice['seat'], $choice['id'], $name);
        $this->resolves();
    }

    /** A creature with a name. */
    private function called(string $name, int $seat = 0, string $zone = GameObject::BATTLEFIELD, string $type = 'Creature'): int
    {
        return $this->made($seat, $type, '', ['name' => $name], $zone);
    }

    /** @return string[] The zones of cards. */
    private function zones(int ...$ids): array
    {
        return array_map($this->zone(...), array_values($ids));
    }

    /** @dataProvider wordings */
    public function testWordingsAreReadWhole(string $type, string $text, string $has): void
    {
        $card = new CardDefinition(['name' => 'Reader', 'type' => $type, 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']);
        $this->assertSame([], $card->unsupported, $text);
        $this->assertStringContainsString($has, str_replace('\\', '', (string) json_encode([$card->chooses, $card->keywords, $card->anthem, $card->effects, $card->triggered, $card->activated, $card->costReductions, $card->abilityCosts], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $text);
    }

    public static function wordings(): array
    {
        return [
            ['Artifact', 'As this artifact enters, choose a card name.', '"name any"'],
            ['Creature', 'As this creature enters, choose a noncreature, nonland card name.', '"name not:creature&not:land"'],
            ['Artifact', "As this artifact enters, look at an opponent's hand, then choose any card name.", '"name seen any"'],
            ['Sorcery', "Choose a card name other than a basic land card name. Search target player's graveyard, hand, and library for all cards with that name and exile them. Then that player shuffles.", '"filter":"not:basic_land"'],
            ['Sorcery', "Choose a card name. Search target opponent's graveyard, hand, and library for up to four cards with that name and exile them. That player shuffles, then draws a card for each card exiled from their hand this way.", '"count":4'],
            ['Artifact', 'Spells with the chosen name cost {3} more to cast.', '"amount":-3'],
            ['Artifact', "Activated abilities of sources with the chosen name cost {2} more to activate unless they're mana abilities.", 'called_is_#names,chosen'],
            ['Creature', "{2}, Discard another card named Reader: Draw a card.", '"do":"discard"'],
            ['Creature', '{T}, Sacrifice a green creature, a white creature, and a blue creature: Search your library for a card named Godsire, put it onto the battlefield, then shuffle.', 'named:Godsire'],
            ['Enchantment', 'Whenever a player casts a creature spell, each player returns all cards with the same name as that spell from their graveyard to the battlefield.', '"owner":true'],
            ['Instant', 'Destroy target nonland permanent and all other permanents with the same name as that permanent.', 'not:id_is_#target,id'],
        ];
    }

    /** `Whenever … chooses the hand`: what is not a name or a kind of card is left unread. */
    public function testOtherChoicesAreLeftUnread(): void
    {
        foreach (['As this creature enters, choose a funny card name.', 'Choose a card name and a number.'] as $text) {
            $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Creature', 'text' => $text, 'manaCost' => '{1}', 'power' => '1', 'toughness' => '1']))->unsupported, $text);
        }
    }

    public function testEveryOtherOneWithTheName(): void
    {
        $twins = [$this->called('Twin', 1), $this->called('Twin', 1), $this->called('Twin', 0)];
        $other = $this->called('Loner', 1);
        $this->casts('Instant', 'Destroy target creature and all other creatures with the same name as that creature.', [$twins[0]]);
        $this->assertSame(array_fill(0, 3, GameObject::GRAVEYARD), $this->zones(...$twins));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($other));
    }

    public function testTheTargetIsNotAffectedTwice(): void
    {
        $twins = [$this->made(1, 'Creature', '', ['name' => 'Twin', 'toughness' => '5']), $this->made(1, 'Creature', '', ['name' => 'Twin', 'toughness' => '5'])];
        $this->casts('Instant', 'This spell deals 3 damage to target creature and each other creature with the same name as that creature.', [$twins[0]]);
        $this->assertSame([3, 3], array_map(fn (int $id) => $this->game->objects[$id]->damage, $twins));
    }

    /** Only what the target's controller has goes, and it all comes back when the exiler leaves. */
    public function testExiledUntilItLeaves(): void
    {
        $theirs = [$this->called('Twin', 1), $this->called('Twin', 1)];
        $mine = $this->called('Twin', 0);
        $exiler = $this->casts('Enchantment', 'When this enchantment enters, exile target nonland permanent an opponent controls and all other nonland permanents that player controls with the same name as that permanent until this enchantment leaves the battlefield.');
        $this->game->chooseTriggerTargets(0, ["o:{$theirs[0]}"]);
        $this->resolves();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::BATTLEFIELD], $this->zones(...$theirs, ...[$mine]));
        $this->casts('Instant', 'Destroy target enchantment.', [$exiler]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones(...$theirs));
    }

    public function testCardsInAGraveyardWithTheName(): void
    {
        $cards = [$this->called('Twin', 0, GameObject::GRAVEYARD), $this->called('Twin', 0, GameObject::GRAVEYARD)];
        [$theirs, $other] = [$this->called('Twin', 1, GameObject::GRAVEYARD), $this->called('Loner', 0, GameObject::GRAVEYARD)];
        $this->casts('Sorcery', 'Return target creature card and all other cards with the same name as that card from your graveyard to your hand.', [$cards[0]]);
        $this->assertSame([GameObject::HAND, GameObject::HAND, GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zones(...$cards, ...[$theirs, $other]));
    }

    /** Each player's own cards come back under their own control. */
    public function testEachPlayerReturnsCardsWithTheName(): void
    {
        $this->made(0, 'Enchantment', 'Whenever a player casts a creature spell, each player returns all cards with the same name as that spell from their graveyard to the battlefield.');
        $twins = [$this->called('Twin', 0, GameObject::GRAVEYARD), $this->called('Twin', 1, GameObject::GRAVEYARD)];
        $this->casts('Creature', '', [], 0, ['name' => 'Twin']);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones(...$twins));
        $this->assertSame(1, $this->game->objects[$twins[1]]->controller);
    }

    public function testANameIsChosenAsItEnters(): void
    {
        $this->called('Forest Bear', 1);
        $needle = $this->casts('Artifact', "As this artifact enters, choose a card name.\nSpells with the chosen name can't be cast.", [], 0);
        $this->assertNotSame(GameObject::BATTLEFIELD, $this->zone($needle), 'It enters once the name is chosen.');
        $this->assertContains('Forest Bear', $this->game->choiceAwaiting()['options']);
        $this->names('Sudden Bolt');
        $this->assertSame([GameObject::BATTLEFIELD, 'Sudden Bolt'], [$this->zone($needle), $this->game->objects[$needle]->chosen]);
        $bolt = $this->made(0, 'Instant', 'You gain 1 life.', ['name' => 'Sudden Bolt'], GameObject::HAND);
        $this->assertFalse($this->game->canCast(0, $bolt));
        $this->assertTrue($this->game->canCast(0, $this->made(0, 'Instant', 'You gain 1 life.', [], GameObject::HAND)));
    }

    /** Either half of a split card has its name. */
    public function testANameThatIsHalfOfACard(): void
    {
        $this->casts('Artifact', "As this artifact enters, choose a card name.\nSpells with the chosen name can't be cast.");
        $this->names('Ice');
        $this->assertFalse($this->game->canCast(0, $this->made(0, 'Instant', 'You gain 1 life.', ['name' => 'Fire // Ice'], GameObject::HAND)));
    }

    /** A card that is in this game must be of the kind asked for; any other name is taken as it is. */
    public function testANameOfTheWrongKindIsRefused(): void
    {
        $this->called('Quiet Grove', 1, GameObject::BATTLEFIELD, 'Land');
        $this->casts('Creature', "As this creature enters, choose a nonland card name.\nSpells with the chosen name can't be cast.");
        $choice = $this->game->choiceAwaiting();
        $this->assertNotContains('Quiet Grove', $choice['options']);
        foreach (['quiet  grove', '  ', str_repeat('a', 200)] as $wrong) {
            try {
                $this->game->chooseWord(0, $choice['id'], $wrong);
                $this->fail("{$wrong} is no answer.");
            } catch (GameException) {
                $this->assertNotNull($this->game->choiceAwaiting());
            }
        }
        $this->names('Never Seen Before');
        $this->assertNull($this->game->choiceAwaiting());
    }

    /** What a player may not know is not offered: the opponent's hand and library, unless the card says to look. */
    public function testOnlyKnownNamesAreOffered(): void
    {
        $this->called('Hidden Card', 1, GameObject::HAND);
        $this->called('Buried Card', 1, GameObject::LIBRARY);
        $this->casts('Artifact', 'As this artifact enters, choose a card name.');
        $this->assertSame([], array_intersect(['Hidden Card', 'Buried Card'], $this->game->choiceAwaiting()['options']));
        $this->names('Hidden Card');
        $this->casts('Artifact', "As this artifact enters, look at an opponent's hand, then choose any card name.");
        $choice = $this->game->choiceAwaiting();
        $this->assertContains('Hidden Card', $choice['options']);
        $this->assertNotContains('Buried Card', $choice['options']);
        $this->assertContains('Hidden Card', $choice['seen']);
        $this->names(PracticeBot::word($this->game, 0, $choice));
    }

    public function testActivatedAbilitiesOfSourcesWithTheName(): void
    {
        $machine = $this->made(1, 'Artifact', "{0}: You gain 1 life.\n{T}: Add {C}.", ['name' => 'Machine']);
        $this->game->priority = 1;
        $this->assertTrue($this->game->canActivate(1, $machine, 0));
        $this->casts('Artifact', "As this artifact enters, choose a card name.\nActivated abilities of sources with the chosen name can't be activated unless they're mana abilities.");
        $this->names('Machine');
        $this->game->priority = 1;
        $this->assertFalse($this->game->canActivate(1, $machine, 0));
        $this->assertTrue($this->game->canCast(1, $this->made(1, 'Instant', 'You gain 1 life.', ['manaCost' => '{1}'], GameObject::HAND)), 'Its mana ability still works.');
    }

    public function testSpellsWithTheNameCostMore(): void
    {
        $this->casts('Artifact', "As this artifact enters, choose a card name.\nSpells your opponents cast with the chosen name cost {2} more to cast.");
        $this->names('Sudden Bolt');
        $bolts = array_map(fn (int $seat) => $this->made($seat, 'Instant', 'You gain 1 life.', ['name' => 'Sudden Bolt'], GameObject::HAND), [0, 1]);
        $this->game->priority = 1;
        $this->assertFalse($this->game->canCast(1, $bolts[1]));
        $this->lands(1, 'Swamp', 2);
        $this->assertTrue($this->game->canCast(1, $bolts[1]));
        $this->game->priority = 0;
        $this->assertTrue($this->game->canCast(0, $bolts[0]));
    }

    /** The cards drawn are those that were exiled from the hand. */
    public function testSearchingEverywhereForAName(): void
    {
        $gone = array_map(fn (string $zone) => $this->called('Twin', 1, $zone), [GameObject::HAND, GameObject::HAND, GameObject::GRAVEYARD, GameObject::LIBRARY]);
        $stays = [$this->called('Twin', 1), $this->called('Twin', 0, GameObject::HAND), $this->called('Loner', 1, GameObject::HAND)];
        $hand = count($this->game->players[1]->hand);
        $this->casts('Sorcery', "Choose a nonland card name. Search target opponent's graveyard, hand, and library for any number of cards with that name and exile them. That player shuffles, then draws a card for each card exiled from their hand this way.", ['p:1']);
        $this->names('twin');
        $this->assertSame(array_fill(0, 4, GameObject::EXILE), $this->zones(...$gone));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::HAND, GameObject::HAND], $this->zones(...$stays));
        $this->assertCount($hand, $this->game->players[1]->hand);
    }

    public function testNoMoreThanSoManyWithTheName(): void
    {
        $twins = array_map(fn () => $this->called('Twin', 1, GameObject::LIBRARY), range(1, 5));
        $this->casts('Sorcery', "Choose a card name. Search target opponent's graveyard, hand, and library for up to four cards with that name and exile them. Then that player shuffles.", ['p:1']);
        $this->names('Twin');
        $this->assertCount(4, array_keys($this->zones(...$twins), GameObject::EXILE, true));
    }

    public function testDiscardingEveryCardWithTheName(): void
    {
        $cards = [$this->called('Twin', 1, GameObject::HAND), $this->called('Twin', 1, GameObject::HAND), $this->called('Loner', 1, GameObject::HAND)];
        $this->casts('Sorcery', 'Choose a nonland card name. Target player reveals their hand and discards all cards with that name.', ['p:1']);
        $this->names('Twin');
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::HAND], $this->zones(...$cards));
    }

    /** The countered spell's own name, and not one that was chosen. */
    public function testCardsNamedAsTheCounteredSpell(): void
    {
        $spell = $this->made(1, 'Sorcery', 'You gain 1 life.', ['name' => 'Sudden Bolt'], GameObject::HAND);
        $copies = array_map(fn (string $zone) => $this->made(1, 'Sorcery', 'You gain 1 life.', ['name' => 'Sudden Bolt'], $zone), [GameObject::HAND, GameObject::LIBRARY]);
        $this->passUntil(\MTGPocket\Game\Step::PrecombatMain, 2);
        $this->game->cast(1, $spell);
        $this->game->pass(1);
        $this->casts('Instant', "Counter target spell. Search its controller's graveyard, hand, and library for any number of cards with the same name as that spell and exile them. Then that player shuffles.", ['s:'.$this->game->stack[0]['id']]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::EXILE, GameObject::EXILE], $this->zones($spell, ...$copies));
    }

    /** The ability that waits keeps the name after what chose it has gone. */
    public function testAnAbilityThatWaitsKeepsTheName(): void
    {
        $this->called('Twin');
        $this->casts('Sorcery', 'Choose a card name. Whenever a creature with the chosen name dies this turn, you gain 3 life.');
        $this->names('Twin');
        [$twin, $other] = [$this->called('Twin', 1), $this->called('Loner', 1)];
        $before = $this->life(0);
        $this->casts('Instant', 'Destroy target creature.', [$other]);
        $this->assertSame($before, $this->life(0));
        $this->casts('Instant', 'Destroy target creature.', [$twin]);
        $this->assertSame($before + 3, $this->life(0));
    }

    public function testDiscardingAnotherCardWithItsName(): void
    {
        $lord = $this->made(0, 'Legendary Creature', 'Grandeur — Discard another card named Lord: You gain 4 life.', ['name' => 'Lord']);
        $this->called('Loner', 0, GameObject::HAND);
        $this->game->priority = 0;
        $this->assertFalse($this->game->canActivate(0, $lord, 0));
        $other = $this->called('Lord', 0, GameObject::HAND);
        $this->assertTrue($this->game->canActivate(0, $lord, 0));
        $before = $this->life(0);
        $this->uses($lord);
        $this->assertSame([GameObject::GRAVEYARD, $before + 4], [$this->zone($other), $this->life(0)]);
    }

    public function testThreeDifferentSacrifices(): void
    {
        $herald = $this->made(0, 'Artifact', '{T}, Sacrifice a green creature, a white creature, and a blue creature: You gain 4 life.');
        $green = $this->made(0, 'Creature', '', ['colors' => ['G']]);
        $white = $this->made(0, 'Creature', '', ['colors' => ['W']]);
        $this->game->priority = 0;
        $this->assertFalse($this->game->canActivate(0, $herald, 0));
        $blue = $this->made(0, 'Creature', '', ['colors' => ['U']]);
        $this->uses($herald);
        $this->assertSame(array_fill(0, 3, GameObject::GRAVEYARD), $this->zones($green, $white, $blue));
    }

    public function testThePanelOffersNamesAndAForm(): void
    {
        $form = json_encode(MatchMessageBuilder::nameForm('m1', 7));
        $this->assertStringContainsString('named:7', $form);
        $this->assertStringContainsString('Card name', $form);
    }
}
