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
use MTGPocket\Matches\MatchRecord;
use MTGPocket\Tutorial\PracticeBot;

/**
 * Library searches: who searches what, for which cards, and where those go.
 *
 * @covers \MTGPocket\Game\SearchText
 * @covers \MTGPocket\Game\Searches
 */
final class SearchTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        foreach ($this->game->players as $player) {
            foreach ($player->library as $id) {
                $this->game->objects[$id]->moveTo(GameObject::GONE);
            }
            $player->library = [];
        }
    }

    /** Has a player cast a spell that costs nothing, up to the first choice it asks for. */
    private function does(int $seat, string $text, array $targets = [], array $more = [], string $type = 'Instant', int $x = 0): int
    {
        $spell = $this->made($seat, $type, $text, $more + ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $spell, $x, $targets);
        $this->settle();

        return $spell;
    }

    /** Puts a card with this name and type into a player's library. */
    private function stocked(string $name, string $type, array $more = [], int $seat = 0, string $zone = GameObject::LIBRARY): int
    {
        return $this->made($seat, $type, $more['text'] ?? '', $more + ['name' => $name], $zone);
    }

    /** @return string[] What the player who searches may find, by name. */
    private function offered(): array
    {
        $this->assertSame('look', $this->game->choiceAwaiting()['type'] ?? null);

        return array_map(fn (int $id) => $this->game->objects[$id]->name(), $this->game->choiceAwaiting()['eligible']);
    }

    private function take(int ...$ids): void
    {
        $this->restore();
        $this->game->take($this->game->choiceAwaiting()['seat'], $ids);
        $this->settle();
    }

    /** @dataProvider descriptions */
    public function testWhatMayBeFound(string $what, array $found): void
    {
        $this->stocked('Forest', 'Basic Land — Forest');
        $this->stocked('Grove', 'Land — Forest Plains');
        $this->stocked('Arch', 'Land — Gate');
        $this->stocked('Bear', 'Creature — Bear', ['manaCost' => '{1}{G}', 'colors' => ['G']]);
        $this->stocked('Wyrm', 'Legendary Creature — Dragon', ['manaCost' => '{4}{R}', 'colors' => ['R'], 'text' => 'Flying']);
        $this->stocked('Relic', 'Artifact', ['manaCost' => '{4}', 'text' => '{T}: Add {C}.']);
        $this->stocked('Blade', 'Artifact — Equipment', ['manaCost' => '{1}', 'text' => "Equipped creature gets +1/+1.\nEquip {1}"]);
        $this->stocked('Ruse', 'Instant', ['manaCost' => '{U}', 'colors' => ['U'], 'text' => 'Draw a card.']);
        $this->stocked('Echo', 'Sorcery', ['manaCost' => '{B}', 'colors' => ['B'], 'text' => "Draw a card.\nFlashback {2}{B}"]);
        $this->stocked('Ambush', 'Creature — Cat', ['manaCost' => '{2}{G}', 'colors' => ['G'], 'text' => 'Flash']);
        $this->does(0, "Search your library for {$what}, reveal it, put it into your hand, then shuffle.");
        $this->assertSame($found, $this->offered());
    }

    public static function descriptions(): array
    {
        return [
            'or a Gate' => ['a basic land card or a Gate card', ['Arch', 'Forest']],
            'basic land type' => ['a land card with a basic land type', ['Forest', 'Grove']],
            'named' => ['a card named Bear', ['Bear']],
            'either name' => ['a card named Bear or Blade', ['Bear', 'Blade']],
            'a name or a type' => ['a card named Bear or an Equipment card', ['Bear', 'Blade']],
            'legendary' => ['a legendary card', ['Wyrm']],
            'nonlegendary' => ['a nonlegendary creature card', ['Ambush', 'Bear']],
            'a type' => ['a Dragon card', ['Wyrm']],
            'not named' => ['a creature card not named Bear', ['Ambush', 'Wyrm']],
            'color and type' => ['a blue instant card', ['Ruse']],
            'flash' => ['an instant card or a card with flash', ['Ambush', 'Ruse']],
            'flashback' => ['a card with flashback or disturb', ['Echo']],
            'flying' => ['a creature card with flying', ['Wyrm']],
            'one of some keywords' => ['a creature card with deathtouch, flying, reach, or trample', ['Wyrm']],
            'no abilities' => ['a creature card with no abilities', ['Bear']],
            'exact mana value' => ['an artifact card with mana value 1', ['Blade']],
            'two mana values' => ['an artifact card with mana value 4 or 5', ['Relic']],
            'a mana ability' => ['an artifact card with a mana ability or a basic land card', ['Forest', 'Relic']],
            'two descriptions' => ['a basic Forest card or a creature card with mana value 2 or less', ['Bear', 'Forest']],
        ];
    }

    /** @dataProvider places */
    public function testWhereItGoes(string $goes, string $zone, bool $tapped = false): void
    {
        $bear = $this->stocked('Bear', 'Creature — Bear');
        $this->does(0, "Search your library for a creature card, {$goes}.");
        $this->take($bear);
        $this->assertSame([$zone, $tapped], [$this->zone($bear), $this->game->objects[$bear]->tapped]);
        $this->assertNull($this->game->choiceAwaiting());
    }

    public static function places(): array
    {
        return [
            'hand' => ['reveal that card, put it into your hand, then shuffle', GameObject::HAND],
            'graveyard' => ['put that card into your graveyard, then shuffle', GameObject::GRAVEYARD],
            'exile' => ['exile it, then shuffle', GameObject::EXILE],
            'battlefield' => ['put it onto the battlefield tapped, then shuffle', GameObject::BATTLEFIELD, true],
            'told in more sentences' => ['reveal it. Put that card into your hand. Then shuffle', GameObject::HAND],
            'library' => ['reveal it, then shuffle and put that card on top', GameObject::LIBRARY],
        ];
    }

    public function testSeveralGoOnTopInTheOrderChosen(): void
    {
        $ids = array_map(fn (string $name) => $this->stocked($name, 'Creature — Bear'), ['Ada', 'Bix', 'Cyd', 'Dov']);
        $this->does(0, 'Search your library for up to three creature cards, reveal them, then shuffle and put those cards on top in any order.');
        $this->take($ids[2], $ids[0], $ids[3]);
        $this->assertSame([$ids[1], $ids[3], $ids[0], $ids[2]], $this->game->players[0]->library);
    }

    public function testACounterAndHasteAsItEnters(): void
    {
        $bear = $this->stocked('Bear', 'Creature — Bear');
        $this->does(0, 'Search your library for a creature card, put it onto the battlefield with an additional +1/+1 counter on it, then shuffle. It gains haste.');
        $this->take($bear);
        $this->assertSame(1, $this->game->objects[$bear]->counter('+1/+1'));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'haste'));
    }

    public function testAsManyAsACountSays(): void
    {
        $lands = array_map(fn () => $this->stocked('Forest', 'Basic Land — Forest'), range(1, 4));
        $this->made(0, 'Creature — Bear');
        $this->made(0, 'Creature — Bear');
        $this->does(0, 'Search your library for up to X basic land cards, where X is the number of creatures you control. Put those cards onto the battlefield tapped, then shuffle.');
        $this->assertCount(2, $this->offered());
        $this->assertSame(2, $this->game->choiceAwaiting()['take']);
        $this->take(...$this->game->choiceAwaiting()['eligible']);
        $this->assertCount(2, array_filter($lands, fn (int $id) => $this->zone($id) === GameObject::BATTLEFIELD));
    }

    public function testAnyNumberOfItsOwnName(): void
    {
        $hawks = array_map(fn () => $this->stocked('Hawk', 'Creature — Bird'), range(1, 3));
        $this->stocked('Bear', 'Creature — Bear');
        $this->does(0, 'Search your library for any number of cards named CARDNAME, reveal them, put them into your hand, then shuffle.', [], ['name' => 'Hawk']);
        $this->assertSame(['Hawk', 'Hawk', 'Hawk'], $this->offered());
        $this->take($hawks[0], $hawks[2]);
        $this->assertSame([GameObject::HAND, GameObject::LIBRARY, GameObject::HAND], array_map($this->zone(...), $hawks));
    }

    public function testNoTwoWithTheSameName(): void
    {
        $bears = [$this->stocked('Bear', 'Creature — Bear'), $this->stocked('Bear', 'Creature — Bear')];
        $ox = $this->stocked('Ox', 'Creature — Ox');
        $this->does(0, 'Search your library for up to two creature cards with different names, reveal them, put them into your hand, then shuffle.');
        $this->assertSame(['Bear', 'Ox'], $this->offered());
        $this->take(...$this->game->choiceAwaiting()['eligible']);
        $this->assertSame(GameObject::HAND, $this->zone($ox));
        $this->assertCount(1, array_filter($bears, fn (int $id) => $this->zone($id) === GameObject::HAND));
    }

    public function testOneOfEachKind(): void
    {
        $dual = $this->stocked('Grove', 'Land — Forest Plains');
        $forest = $this->stocked('Forest', 'Basic Land — Forest');
        $other = $this->stocked('Wood', 'Land — Forest');
        $this->does(0, 'Search your library for a Forest card and a Plains card, put them onto the battlefield tapped, then shuffle.');
        $this->assertFalse($this->game->mayTake([$forest, $other]));
        $this->assertTrue($this->game->mayTake([$dual, $forest]));
        try {
            $this->take($forest, $other);
            $this->fail('Two Forests are not a Forest and a Plains.');
        } catch (GameException) {
            $this->assertSame(GameObject::LIBRARY, $this->zone($forest));
        }
        $this->take($forest, $dual);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::LIBRARY], [$this->zone($forest), $this->zone($dual), $this->zone($other)]);
    }

    public function testATotalManaValue(): void
    {
        $big = $this->stocked('Big', 'Creature — Ox', ['manaCost' => '{4}']);
        $mid = $this->stocked('Mid', 'Creature — Ox', ['manaCost' => '{3}']);
        $low = $this->stocked('Low', 'Creature — Ox', ['manaCost' => '{2}']);
        $this->does(0, 'Search your library for any number of creature cards with total mana value 6 or less, put them onto the battlefield, then shuffle.');
        $this->assertFalse($this->game->mayTake([$big, $mid]));
        $this->take($big, $low);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::LIBRARY, GameObject::BATTLEFIELD], [$this->zone($big), $this->zone($mid), $this->zone($low)]);
    }

    public function testThreeCardsAreAllThree(): void
    {
        $ids = array_map(fn (string $name) => $this->stocked($name, 'Artifact'), ['Ada', 'Bix', 'Cyd', 'Dov']);
        $this->does(0, 'Search your library for three cards, put them into your hand, then shuffle.');
        $this->expectException(GameException::class);
        $this->take($ids[0], $ids[1]);
    }

    public function testMoreZonesThanTheLibrary(): void
    {
        $buried = $this->stocked('Scion', 'Creature — Avatar', zone: GameObject::GRAVEYARD);
        $held = $this->stocked('Scion', 'Creature — Avatar', zone: GameObject::HAND);
        $deep = $this->stocked('Scion', 'Creature — Avatar');
        $text = 'for a card named Scion and put it onto the battlefield. If you search your library this way, shuffle.';
        $this->does(0, "Search your graveyard and/or library {$text}");
        $this->assertEqualsCanonicalizing([$buried, $deep], $this->game->choiceAwaiting()['eligible']);
        $this->take($buried);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($buried));
        $this->does(0, "Search your graveyard, hand, and/or library {$text}");
        $this->assertEqualsCanonicalizing([$held, $deep], $this->game->choiceAwaiting()['eligible']);
        $this->take($held);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($held));
    }

    public function testAnAuraOrEquipmentIsAttached(): void
    {
        $giant = $this->made(0, 'Creature — Giant', '{T}: Search your library for an Aura card and put it onto the battlefield attached to CARDNAME. If you search your library this way, shuffle.');
        $this->game->objects[$giant]->sick = false;
        $aura = $this->stocked('Might', 'Enchantment — Aura', ['text' => "Enchant creature\nEnchanted creature gets +2/+2."]);
        $this->stocked('Growth', 'Enchantment — Aura', ['text' => "Enchant land\nEnchanted land has \"{T}: Add {G}.\""]);
        $this->game->activate(0, $giant, 0);
        $this->settle();
        $this->assertSame(['Might'], $this->offered());
        $this->take($aura);
        $this->assertSame($giant, $this->game->objects[$aura]->attachedTo);

        $blade = $this->stocked('Blade', 'Artifact — Equipment', ['text' => "Equipped creature gets +1/+1.\nEquip {1}"]);
        $ox = $this->made(0, 'Creature — Ox');
        $this->does(0, 'Search your library for an Equipment card, put it onto the battlefield, attach it to a creature you control, then shuffle.');
        $this->take($blade);
        $this->assertSame('pick', $this->game->choiceAwaiting()['type']);
        $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $ox);
        $this->assertSame($ox, $this->game->objects[$blade]->attachedTo);
    }

    public function testOneEntersAndTheOtherGoesToHand(): void
    {
        [$a, $b] = [$this->stocked('Arch', 'Land — Gate'), $this->stocked('Forest', 'Basic Land — Forest')];
        $text = 'Search your library for up to two basic land cards and/or Gate cards, reveal those cards, put one onto the battlefield tapped and the other into your hand, then shuffle.';
        $this->does(0, $text);
        $this->take($a, $b);
        $this->assertSame([$a, $b], $this->game->choiceAwaiting()['eligible']);
        $this->assertSame(GameObject::LIBRARY, $this->zone($a));
        $this->take($b);
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD, true], [$this->zone($a), $this->zone($b), $this->game->objects[$b]->tapped]);
        // Only one was there to find.
        $c = $this->stocked('Forest', 'Basic Land — Forest');
        $this->does(0, $text);
        $this->take($c);
        $this->assertSame([GameObject::BATTLEFIELD, null], [$this->zone($c), $this->game->choiceAwaiting()]);
    }

    public function testHandOrGraveyard(): void
    {
        [$a, $b] = [$this->stocked('Ada', 'Creature — Ox'), $this->stocked('Bix', 'Creature — Ox')];
        foreach ([[$a, [$a], GameObject::HAND], [$b, [], GameObject::GRAVEYARD]] as [$id, $kept, $zone]) {
            $this->does(0, 'Search your library for a creature card, reveal it, put it into your hand or graveyard, then shuffle.');
            $this->take($id);
            $this->take(...$kept);
            $this->assertSame($zone, $this->zone($id));
        }
    }

    public function testWhereItGoesCanDependOnTheCard(): void
    {
        [$land, $bear] = [$this->stocked('Grove', 'Land'), $this->stocked('Bear', 'Creature — Bear')];
        $text = "Search your library for a creature or land card and reveal it. Put it onto the battlefield tapped if it's a land card. Otherwise, put it into your hand. Then shuffle.";
        $this->does(0, $text);
        $this->take($land);
        $this->does(0, $text);
        $this->take($bear);
        $this->assertSame([GameObject::BATTLEFIELD, true, GameObject::HAND], [$this->zone($land), $this->game->objects[$land]->tapped, $this->zone($bear)]);
    }

    public function testEachPlayerSearchesTheirOwnLibrary(): void
    {
        $lands = array_map(fn (int $seat) => $this->stocked('Forest', 'Basic Land — Forest', seat: $seat), [0, 1]);
        $this->does(0, 'Each player searches their library for a basic land card, puts it onto the battlefield, then shuffles.');
        foreach ([0, 1] as $seat) {
            $this->assertSame([$seat, [$lands[$seat]]], [$this->game->choiceAwaiting()['seat'], $this->game->choiceAwaiting()['eligible']]);
            $this->take($lands[$seat]);
        }
        $this->assertSame([0, 1], array_map(fn (int $id) => $this->game->objects[$id]->controller, $lands));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), $lands));
    }

    public function testAnotherPlayerSearches(): void
    {
        [$mine, $theirs] = [$this->stocked('Forest', 'Basic Land — Forest'), $this->stocked('Forest', 'Basic Land — Forest', seat: 1)];
        $this->does(0, 'Target player searches their library for a basic land card, puts it onto the battlefield tapped, then shuffles.', ['p:1']);
        $this->assertSame([1, [$theirs]], [$this->game->choiceAwaiting()['seat'], $this->game->choiceAwaiting()['eligible']]);
        $this->take($theirs);
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($theirs), $this->game->objects[$theirs]->controller]);
        // The controller of what was destroyed, then you.
        $next = $this->stocked('Forest', 'Basic Land — Forest', seat: 1);
        $tower = $this->made(1, 'Land', '{T}: Add {C}.');
        $this->does(0, "Destroy target nonbasic land an opponent controls. That land's controller may search their library for a basic land card, put it onto the battlefield, then shuffle. You may search your library for a basic land card, put it onto the battlefield, then shuffle.", ["o:{$tower}"]);
        $this->assertSame([GameObject::GRAVEYARD, 1], [$this->zone($tower), $this->game->choiceAwaiting()['seat']]);
        $this->take($next);
        $this->assertSame(0, $this->game->choiceAwaiting()['seat']);
        $this->take($mine);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($next), $this->zone($mine)]);
    }

    public function testYouSearchAnotherPlayersLibrary(): void
    {
        $theirs = array_map(fn (string $name) => $this->stocked($name, 'Creature — Ox', seat: 1), ['Ada', 'Bix', 'Cyd']);
        $this->does(0, 'Search target opponent\'s library for up to two cards and exile them. Then that player shuffles.', ['p:1']);
        $this->assertSame([0, ['Ada', 'Bix', 'Cyd']], [$this->game->choiceAwaiting()['seat'], $this->offered()]);
        $this->take($theirs[0], $theirs[2]);
        $this->assertSame([GameObject::EXILE, GameObject::LIBRARY, GameObject::EXILE], array_map($this->zone(...), $theirs));
        // Under your control, and yours to give back when it leaves.
        $this->does(0, "Search target opponent's library for a creature card and put it onto the battlefield under your control. Then that player shuffles.", ['p:1']);
        if ($this->game->choiceAwaiting() !== null) {
            $this->take($theirs[1]);
        }
        $this->assertSame([GameObject::BATTLEFIELD, 0, 1], [$this->zone($theirs[1]), $this->game->objects[$theirs[1]]->controller, $this->game->objects[$theirs[1]]->owner]);
    }

    public function testTheSameNameAsAnotherCard(): void
    {
        $bear = $this->stocked('Bear', 'Creature — Bear', zone: GameObject::GRAVEYARD);
        $twin = $this->stocked('Bear', 'Creature — Bear');
        $this->stocked('Ox', 'Creature — Ox');
        $this->does(0, 'Exile target creature card from your graveyard. Search your library for any number of cards with the same name as that card, reveal them, put them into your hand, then shuffle.', ["o:{$bear}"]);
        $this->assertSame([$twin], $this->game->choiceAwaiting()['eligible']);
        $this->take($twin);
        $this->assertSame([GameObject::EXILE, GameObject::HAND], [$this->zone($bear), $this->zone($twin)]);
    }

    public function testACounteredSpellIsHuntedDown(): void
    {
        $copies = [$this->stocked('Ruse', 'Instant', ['text' => 'You gain 3 life.'], 1), $this->stocked('Ruse', 'Instant', ['text' => 'You gain 3 life.'], 1, GameObject::HAND)];
        $keep = $this->stocked('Ox', 'Creature — Ox', seat: 1);
        $spell = $this->stocked('Ruse', 'Instant', ['text' => 'You gain 3 life.'], 1, GameObject::HAND);
        $this->game->priority = 1;
        $this->game->cast(1, $spell);
        $counter = $this->made(0, 'Instant', "Counter target spell. Search its controller's graveyard, hand, and library for all cards with the same name as that spell and exile them. Then that player shuffles.", [], GameObject::HAND);
        $this->game->priority = 0;
        $this->game->cast(0, $counter, 0, ['s:'.$this->game->stack[0]['id']]);
        $this->settle();
        $this->assertSame(20, $this->life(1));
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::LIBRARY], [...array_map($this->zone(...), $copies), $this->zone($keep)]);
    }

    public function testWhatFollowsWhenNothingIsFound(): void
    {
        $food = $this->stocked('Pie', 'Artifact — Food', ['text' => '{2}, {T}, Sacrifice CARDNAME: You gain 3 life.']);
        $text = "You may search your library for a Food card, reveal it, put it into your hand, then shuffle. If you don't put a card into your hand this way, create a Food token.";
        $foods = fn () => count(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->name === 'Food'));
        $this->does(0, $text);
        $this->take($food);
        $this->assertSame([GameObject::HAND, 0], [$this->zone($food), $foods()]);
        $this->does(0, $text);
        $this->assertSame([null, 1], [$this->game->choiceAwaiting(), $foods()]);
        $this->stocked('Pie', 'Artifact — Food', ['text' => '{2}, {T}, Sacrifice CARDNAME: You gain 3 life.']);
        $this->does(0, $text);
        $this->take();
        $this->assertSame(2, $foods());
    }

    /** @dataProvider landCounts */
    public function testTheLandFoundUntaps(int $lands, bool $tapped): void
    {
        $this->lands(0, 'Forest', $lands);
        $found = $this->stocked('Forest', 'Basic Land — Forest');
        $this->does(0, 'Search your library for a basic land card, put it onto the battlefield tapped, then shuffle. Then if you control four or more lands, untap that land.');
        $this->take($found);
        $this->assertSame([GameObject::BATTLEFIELD, $tapped], [$this->zone($found), $this->game->objects[$found]->tapped]);
    }

    public static function landCounts(): array
    {
        return ['three with it' => [2, true], 'four with it' => [3, false]];
    }

    public function testAnotherSearchInstead(): void
    {
        $forest = $this->stocked('Forest', 'Basic Land — Forest');
        $bear = $this->stocked('Bear', 'Creature — Bear');
        $text = "Search your library for a basic land card, put it into your graveyard, then shuffle.\nDelirium — If there are four or more card types among cards in your graveyard, instead search your library for a creature card, reveal it, put it into your hand, then shuffle.";
        $this->does(0, $text);
        $this->assertSame(['Forest'], $this->offered());
        $this->take($forest);
        foreach (['Artifact', 'Enchantment', 'Creature — Ox'] as $type) {
            $this->made(0, $type, '', [], GameObject::GRAVEYARD);
        }
        $this->does(0, $text);
        $this->assertSame(['Bear'], $this->offered());
        $this->take($bear);
        $this->assertSame(GameObject::HAND, $this->zone($bear));
    }

    public function testATriggerSearchesWhileItIsAboutSomethingElse(): void
    {
        $forest = $this->stocked('Forest', 'Basic Land — Forest');
        $this->made(0, 'Enchantment', 'Whenever another Shrine you control enters, search your library for a basic land card, put it onto the battlefield tapped, then shuffle.');
        $shrine = $this->does(0, '', [], [], 'Enchantment — Shrine');
        $this->settle();
        $this->take($forest);
        $this->assertSame([GameObject::BATTLEFIELD, true, false], [$this->zone($forest), $this->game->objects[$forest]->tapped, $this->game->objects[$shrine]->tapped]);
    }

    public function testWhatHappensWhenAPlayerSearches(): void
    {
        $this->made(1, 'Enchantment', 'Whenever an opponent searches their library, you gain 1 life and draw a card.');
        $this->stocked('Ox', 'Creature — Ox', seat: 1);
        $this->stocked('Ox', 'Creature — Ox', seat: 1);
        $forest = $this->stocked('Forest', 'Basic Land — Forest');
        $this->does(0, 'Search your library for a basic land card, reveal it, put it into your hand, then shuffle.');
        if ($this->game->choiceAwaiting() !== null) {
            $this->take($forest);
        }
        $this->settle();
        $this->assertSame([21, 1], [$this->life(1), count($this->game->players[1]->hand)]);
        // Searching another player's library is not that.
        $this->does(0, "Search target opponent's library for a creature card and exile it. Then that player shuffles.", ['p:1']);
        $this->take($this->game->choiceAwaiting()['eligible'][0]);
        $this->assertSame(21, $this->life(1));
    }

    public function testLibrariesThatCantBeSearched(): void
    {
        $forest = $this->stocked('Forest', 'Basic Land — Forest');
        $text = 'Search your library for a basic land card or a Gate card, put it onto the battlefield, then shuffle.';
        $orb = $this->made(1, 'Artifact', "Players can't search libraries.");
        $this->does(0, $text);
        $this->assertSame([null, GameObject::LIBRARY], [$this->game->choiceAwaiting(), $this->zone($forest)]);
        $this->game->objects[$orb]->moveTo(GameObject::GONE);
        $this->game->battlefield = array_values(array_diff($this->game->battlefield, [$orb]));
        $this->does(0, $text);
        $this->take($forest);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($forest));
    }

    public function testOnlyTheTopFourCards(): void
    {
        $deep = $this->stocked('Deep', 'Creature — Ox');
        foreach (range(1, 3) as $i) {
            $this->stocked("Filler {$i}", 'Artifact');
        }
        $high = $this->stocked('High', 'Creature — Ox');
        $this->made(1, 'Creature — Bird', 'If an opponent would search a library, that player searches the top four cards of that library instead.');
        $this->does(0, 'Search your library for up to two creature cards, reveal them, put them into your hand, then shuffle.');
        $this->assertSame([$high], $this->game->choiceAwaiting()['eligible']);
        $this->take($high);
        $this->assertSame([GameObject::LIBRARY, GameObject::HAND], [$this->zone($deep), $this->zone($high)]);
    }

    public function testThePracticeBotFindsWhatGoesTogether(): void
    {
        foreach (['Big' => 5, 'Mid' => 4, 'Low' => 1] as $name => $cost) {
            $ids[$name] = $this->stocked($name, 'Creature — Ox', ['manaCost' => "{{$cost}}", 'manaValue' => (float) $cost]);
        }
        $this->does(0, 'Search your library for any number of creature cards with total mana value 6 or less, put them onto the battlefield, then shuffle.');
        $this->assertTrue(PracticeBot::act($this->game, 0));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::LIBRARY, GameObject::BATTLEFIELD], array_values(array_map($this->zone(...), $ids)));
    }

    public function testThePanelSaysWhatIsAsked(): void
    {
        foreach (range(1, 30) as $i) {
            $this->stocked(sprintf('Card %02d', $i), 'Artifact');
        }
        $this->does(0, 'Search your library for a card, put it into your graveyard, then shuffle.');
        $players = array_map(fn ($player) => ['id' => $player->id, 'name' => $player->name, 'deckId' => null, 'deckName' => 'Deck'], $this->game->players);
        $panel = json_encode(MatchMessageBuilder::actions(new MatchRecord('m1', MatchRecord::PLAYING, $players, $this->game), $this->game->players[0]->id));
        $this->assertStringContainsString('Search your library: choose a card to put into the graveyard.', $panel);
        $this->assertStringContainsString('Card 01', $panel);
        $this->assertStringContainsString('Card 30', $panel);
    }

    public function testLifeForWhatWasFound(): void
    {
        $costly = $this->stocked('Colossus', 'Artifact', ['manaCost' => '{7}'], 1);
        $this->stocked('Trinket', 'Artifact', ['manaCost' => '{1}'], 1);
        $text = "Search target opponent's library for a card and exile it. You gain life equal to its mana value. Then that player shuffles.";
        $this->does(0, $text, ['p:1']);
        $this->take($costly);
        $this->assertSame(['exile', 27], [$this->zone($costly), $this->life(0)]);
        $this->does(0, 'When this artifact enters, '.lcfirst($text), [], [], 'Artifact');
        $this->take($this->game->choiceAwaiting()['eligible'][0]);
        $this->assertSame([28, []], [$this->life(0), $this->game->players[1]->library]);
    }

    public function testASavedSearchIsChecked(): void
    {
        $this->stocked('Bear', 'Creature — Bear');
        $other = $this->stocked('Relic', 'Artifact');
        $this->does(0, 'Search your library for up to two creature cards, reveal them, put them into your hand, then shuffle.');
        $saved = $this->saved();
        $this->assertSame($saved, Game::fromArray($saved)->toArray());
        $saved['pendingChoice']['cards'] = $saved['pendingChoice']['eligible'] = [$other];
        $this->expectException(GameException::class);
        Game::fromArray($saved);
    }

    /** @dataProvider unread */
    public function testWordingsThatAreNotRead(string $text): void
    {
        $text = 'When CARDNAME enters, '.lcfirst($text);
        $this->assertNotSame([], (new CardDefinition(['name' => 'Fixture', 'type' => 'Artifact', 'text' => $text, 'manaCost' => '{0}']))->unsupported);
    }

    public static function unread(): array
    {
        return [
            'nobody named' => ['That player may search their library for a basic land card, put it onto the battlefield, then shuffle.'],
            'no place named' => ['Search your library for a creature card, reveal it, then shuffle.'],
            'unknown words' => ['Search your library for a creature card that is lucky, put it into your hand, then shuffle.'],
        ];
    }
}
