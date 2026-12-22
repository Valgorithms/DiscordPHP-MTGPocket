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
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What cards do with other cards they exiled: how many and what they are,
 * where they go from there, and copies of them that are cast.
 *
 * @covers \MTGPocket\Game\ExileText
 * @covers \MTGPocket\Game\Exiled
 */
final class ExileTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function creature(int $seat = 0, string $zone = GameObject::GRAVEYARD, string $text = '', array $more = []): int
    {
        return $this->made($seat, 'Creature — Elf', $text, $more + ['power' => '3', 'toughness' => '4', 'manaCost' => '{2}', 'manaValue' => 2.0], $zone);
    }

    private function gain(int $seat = 0, string $zone = GameObject::GRAVEYARD): int
    {
        return $this->made($seat, 'Sorcery', 'You gain 4 life.', ['manaCost' => '{5}', 'manaValue' => 5.0], $zone);
    }

    /** Has a player cast a free spell, which resolves. */
    private function does(string $text, array $targets = [], int $seat = 0): int
    {
        $spell = $this->made($seat, 'Instant', $text, [], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $spell, 0, array_map(fn (int|string $id) => is_int($id) ? "o:{$id}" : $id, $targets));
        $this->resolves();

        return $spell;
    }

    /** @param array<int|string> $targets */
    private function uses(int $id, int $index = 0, array $targets = [], int $seat = 0): void
    {
        $this->game->priority = $seat;
        $this->game->activate($seat, $id, $index, array_map(fn (int|string $one) => is_int($one) ? "o:{$one}" : $one, $targets));
        $this->resolves();
    }

    /** Resolves what is on the stack, until a player may cast a copy. */
    private function resolves(): void
    {
        for ($i = 0; $i < 6 && $this->game->stack !== [] && $this->offered() === [] && $this->game->choiceAwaiting() === null; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->restore();
    }

    private function picks(?int $card): void
    {
        $choice = $this->game->choiceAwaiting();
        $this->assertSame('pick', $choice['type'] ?? null);
        $this->game->choosePick($choice['seat'], $choice['id'], $card);
        $this->settle();
    }

    private function assertThrows(callable $does, string $says): void
    {
        try {
            $does();
            $this->fail($says);
        } catch (GameException $e) {
            $this->assertStringContainsString($says, $e->getMessage());
        }
    }

    /** @return string[] */
    private function tokens(int $seat = 0): array
    {
        return array_values(array_map(fn (GameObject $o) => $o->name(), array_filter($this->game->permanents($seat), fn (GameObject $o) => $o->definition()->isToken())));
    }

    /** What may be cast now, by how. */
    private function offered(int $seat = 0): array
    {
        return array_column(array_filter($this->game->plays($seat), fn (array $play) => in_array($play['how'], ['mp', 'ma', 'mf'], true)), 'how', 'id');
    }

    public function testCountsWhatItExiled(): void
    {
        [$elf, $other, $spell] = [$this->creature(1), $this->creature(1), $this->gain(1)];
        $this->does("Exile target player's graveyard. You gain 1 life for each creature card exiled this way.", ['p:1']);
        $this->assertSame(22, $this->life(0));
        $owned = count(array_filter($this->game->exile, fn (int $id) => $this->game->objects[$id]->owner === 1));
        $this->does('You gain life equal to the number of cards an opponent owns in exile.');
        $this->assertSame(22 + $owned, $this->life(0));
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), [$elf, $other, $spell]));
    }

    public function testATokenIsExiledToo(): void
    {
        $this->does('Create two 1/1 white Soldier creature tokens.');
        $this->creature(1, GameObject::BATTLEFIELD);
        $this->does('Exile all creatures. You gain 1 life for each creature exiled this way.');
        $this->assertSame(23, $this->life(0));
    }

    public function testOnlyIfItWasOfAKind(): void
    {
        $text = 'Exile up to one target card from a graveyard. If a creature card was exiled this way, you gain 2 life. If a noncreature card is exiled this way, you lose 1 life.';
        $this->does($text, [$this->creature(1)]);
        $this->assertSame(22, $this->life(0));
        $this->does($text, [$this->gain(1)]);
        $this->assertSame(21, $this->life(0));
        $this->does($text, ['-']);
        $this->assertSame(21, $this->life(0));
    }

    public function testTheCardExiledToPay(): void
    {
        [$elf, $giant] = [$this->creature(), $this->creature(0, GameObject::GRAVEYARD, '', ['power' => '6'])];
        $altar = $this->made(0, 'Artifact', "{0}, Exile a creature card from your graveyard: Target opponent loses life equal to the exiled card's power.");
        // Both wait at once, and each knows its own card.
        $this->game->activate(0, $altar, 0, ['p:1']);
        $this->game->activate(0, $altar, 0, ['p:1']);
        $this->restore();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], [$this->zone($elf), $this->zone($giant)]);
        $this->resolveOne();
        $first = $this->life(1);
        $this->restore();
        $this->resolveOne();
        $this->assertSame([11, true], [$this->life(1), in_array($first, [17, 14], true)]);
    }

    public function testTheCardExiledToCast(): void
    {
        $this->creature();
        $spell = $this->made(0, 'Sorcery', "As an additional cost to cast this spell, exile a creature card from your graveyard.\nTarget opponent loses life equal to the exiled card's toughness.", [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ['p:1']);
        $this->settle();
        $this->assertSame(16, $this->life(1));
    }

    public function testDelvedCardsStayWithThePermanent(): void
    {
        $this->gain();
        $this->creature(0, GameObject::GRAVEYARD, 'Flying');
        $regent = $this->made(0, 'Creature — Dragon', "Delve\nThis creature enters with a +1/+1 counter on it for each instant and sorcery card exiled with it.\nThis creature has flying as long as a card exiled with it has flying. The same is true for reach and trample.", ['manaCost' => '{2}', 'manaValue' => 2.0], GameObject::HAND);
        $this->game->cast(0, $regent);
        $this->settle();
        $object = $this->game->objects[$regent];
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$object->zone, $object->counter('+1/+1')]);
        $this->assertSame([true, false, false], [$this->game->hasKeyword($object, 'flying'), $this->game->hasKeyword($object, 'reach'), $this->game->hasKeyword($object, 'trample')]);
    }

    public function testReturnsWhatItExiled(): void
    {
        [$mine, $theirs] = [$this->creature(0, GameObject::BATTLEFIELD), $this->creature(1, GameObject::BATTLEFIELD)];
        $vault = $this->made(0, 'Artifact', "{0}: Exile target creature.\n{0}, Sacrifice this artifact: Return all cards exiled with this artifact to the battlefield under their owners' control.");
        $other = $this->creature(1, GameObject::BATTLEFIELD);
        $this->does('Exile target creature.', [$other]);
        $this->uses($vault, 0, [$mine]);
        $this->uses($vault, 0, [$theirs]);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], [$this->zone($mine), $this->zone($theirs)]);
        $this->uses($vault, 1);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::EXILE], array_map($this->zone(...), [$mine, $theirs, $other]));
        $this->assertSame([0, 1], [$this->game->objects[$mine]->controller, $this->game->objects[$theirs]->controller]);
    }

    public function testChoosesOneOfThem(): void
    {
        [$one, $two, $spell] = [$this->creature(1), $this->creature(1), $this->gain(1)];
        $engine = $this->made(0, 'Artifact', "{0}: Exile target player's graveyard.\n{0}: Put a creature card exiled with this artifact onto the battlefield under your control with a finality counter on it. It gains haste.\n{0}: You may put a card exiled with this artifact into its owner's hand.");
        $this->uses($engine, 1);
        $this->assertNull($this->game->choiceAwaiting());
        $this->uses($engine, 0, ['p:1']);
        $this->uses($engine, 1);
        $this->assertEqualsCanonicalizing([$one, $two], $this->game->choiceAwaiting()['cards']);
        $this->assertThrows(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $spell), 'one of what is offered');
        $this->picks($two);
        $object = $this->game->objects[$two];
        $this->assertSame([GameObject::BATTLEFIELD, 0, 1, true], [$object->zone, $object->controller, $object->counter('finality'), $this->game->hasKeyword($object, 'haste')]);
        $this->uses($engine, 2);
        $this->picks(null);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], [$this->zone($one), $this->zone($spell)]);
        $this->uses($engine, 2);
        $this->picks($spell);
        $this->assertSame([GameObject::EXILE, GameObject::HAND], [$this->zone($one), $this->zone($spell)]);
    }

    public function testTheOwnerOfTheExiledCard(): void
    {
        $victim = $this->creature(1, GameObject::BATTLEFIELD);
        $kor = $this->made(0, 'Creature — Kor', "{0}: Exile target creature.\nWhen this creature leaves the battlefield, the exiled card's owner creates an X/X blue Illusion creature token, where X is the mana value of the exiled card.");
        $this->uses($kor, 0, [$victim]);
        $this->does('Destroy target creature.', [$kor]);
        $this->assertSame([[], ['Illusion Token']], [$this->tokens(0), $this->tokens(1)]);
        $token = current(array_filter($this->game->permanents(1), fn (GameObject $o) => $o->definition()->isToken()));
        $this->assertSame([2, 2], [$this->game->power($token), $this->game->toughness($token)]);
    }

    public function testATokenCopyOfTheExiledCard(): void
    {
        $elf = $this->creature(0, GameObject::HAND);
        $nexus = $this->made(0, 'Artifact', "{0}: You may exile a creature card from your hand. If you do, create a token that's a copy of the exiled card, except it's a 5/5 Golem in addition to its other types.");
        $this->uses($nexus);
        $choice = $this->game->choiceAwaiting();
        $this->game->chooseOptional(0, 'optional_cost', $choice['id'], 'accept');
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($elf));
        $token = current(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isToken()));
        $this->assertSame([$this->game->objects[$elf]->name(), 5, ['Elf', 'Golem']], [$token->name(), $this->game->power($token), $token->definition()->subtypes]);
    }

    public function testCastsACopy(): void
    {
        $spell = $this->gain();
        $this->does('Exile target instant or sorcery card from your graveyard. Copy it. You may cast the copy without paying its mana cost.', [$spell]);
        $offered = $this->offered();
        $this->assertSame(['mf'], array_values($offered));
        $copy = array_key_first($offered);
        $this->assertNotSame($spell, $copy);
        $this->game->cast(0, $copy, 0, [], 'mf');
        $this->settle();
        $this->assertSame([24, GameObject::EXILE, GameObject::GONE], [$this->life(0), $this->zone($spell), $this->zone($copy)]);
        $this->assertSame([], $this->offered());
    }

    public function testACopyThatIsNotCastIsGone(): void
    {
        $spell = $this->gain();
        $this->does('Exile target instant or sorcery card from your graveyard and copy it. You may cast the copy without paying its mana cost.', [$spell]);
        $copy = array_key_first($this->offered());
        $this->resolveOne();
        $this->restore();
        $this->assertSame([20, GameObject::EXILE, GameObject::GONE], [$this->life(0), $this->zone($spell), $this->zone($copy)]);
        $this->assertNotContains($copy, $this->game->exile);
    }

    public function testACopyOfAPermanentCardBecomesAToken(): void
    {
        $elf = $this->creature();
        $this->does('Exile target nonland card with mana value 3 or less from your graveyard. Copy it, then you may cast the copy without paying its mana cost.', [$elf]);
        $this->game->cast(0, array_key_first($this->offered()), 0, [], 'mf');
        $this->settle();
        $this->assertSame([$this->game->objects[$elf]->name()], $this->tokens());
        $this->assertSame(GameObject::EXILE, $this->zone($elf));
    }

    public function testCopiesEveryCardItExiled(): void
    {
        $this->gain();
        $bombs = $this->made(0, 'Enchantment', '{0}: Exile an instant or sorcery card at random from your graveyard. Then copy each card exiled with this enchantment. You may cast any number of the copies without paying their mana costs.');
        $this->uses($bombs);
        $this->assertCount(1, $this->offered());
        $this->resolveOne();
        $this->gain();
        $this->uses($bombs);
        $offered = array_keys($this->offered());
        $this->assertCount(2, $offered);
        $this->game->cast(0, $offered[0], 0, [], 'mf');
        $this->resolveOne();
        $this->game->cast(0, $offered[1], 0, [], 'mf');
        $this->settle();
        $this->assertSame(28, $this->life(0));
    }

    public function testCopiesTheExiledCardLater(): void
    {
        $spell = $this->gain();
        $elf = $this->creature(0, GameObject::BATTLEFIELD);
        $this->does('Exile target instant or sorcery card from your graveyard. Whenever a creature you control deals combat damage to a player this turn, copy the exiled card. You may cast the copy without paying its mana cost.', [$spell]);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$elf]);
        for ($i = 0; $i < 10 && $this->offered() === []; $i++) {
            $this->game->choiceAwaiting() !== null ? $this->game->declareBlockers(1, []) : $this->resolveOne();
        }
        $this->assertSame(['mf'], array_values($this->offered()));
        $this->assertSame([17, GameObject::EXILE], [$this->life(1), $this->zone($spell)]);
    }

    public function testCardsFromOneGraveyard(): void
    {
        [$mine, $theirs, $other] = [$this->creature(0), $this->creature(1), $this->gain(1)];
        $dealer = $this->made(0, 'Artifact', '{0}: Exile up to three target cards from a single graveyard.');
        $this->assertThrows(fn () => $this->game->activate(0, $dealer, 0, ["o:{$mine}", "o:{$theirs}", '-']), 'a single graveyard');
        $this->uses($dealer, 0, [$theirs, '-', $other]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), [$mine, $theirs, $other]));
    }

    public function testNoSpellNamedLikeTheExiledCard(): void
    {
        $elf = $this->creature(1, GameObject::BATTLEFIELD, '', ['name' => 'Elf of Many', 'manaCost' => '{0}']);
        $again = $this->creature(1, GameObject::HAND, 'Flash', ['name' => 'Elf of Many', 'manaCost' => '{0}']);
        $mine = $this->creature(0, GameObject::HAND, '', ['name' => 'Elf of Many', 'manaCost' => '{0}']);
        $binding = $this->made(0, 'Enchantment', "{0}: Exile target creature.\nYour opponents can't cast spells with the same name as the exiled card.");
        $this->uses($binding, 0, [$elf]);
        $this->game->priority = 1;
        $this->assertThrows(fn () => $this->game->cast(1, $again), 'stops you casting Elf of Many');
        $this->game->priority = 0;
        $this->game->cast(0, $mine);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($mine));
        $this->does('Destroy target enchantment.', [$binding]);
        $this->game->priority = 1;
        $this->game->cast(1, $again);
        $this->assertSame(GameObject::STACK, $this->zone($again));
    }

    public function testHasTheAbilitiesOfWhatItExiled(): void
    {
        $rock = $this->made(1, 'Artifact', "{0}: This artifact deals 2 damage to any target.\n{T}: Add {G}.", ['name' => 'Rock'], GameObject::GRAVEYARD);
        $welder = $this->made(0, 'Artifact Creature — Wizard', "{0}: Exile target artifact card from a graveyard.\nThis creature has all activated abilities of all cards exiled with it.");
        $this->assertCount(1, $this->game->objects[$welder]->definition()->activated);
        $this->uses($welder, 0, [$rock]);
        $has = $this->game->objects[$welder]->definition();
        $this->assertSame([2, ['G']], [count($has->activated), $has->manaAbility['colors'] ?? null]);
        $this->uses($welder, 1, ['p:1']);
        $this->assertSame(18, $this->life(1));
    }

    public function testEveryCreatureTradesPlaces(): void
    {
        [$dead, $alive, $theirs] = [$this->creature(0), $this->creature(0, GameObject::BATTLEFIELD), $this->creature(1)];
        $this->does('Each player exiles all creature cards from their graveyard, then sacrifices all creatures they control, then puts all cards they exiled this way onto the battlefield.');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$dead, $alive, $theirs]));
        $this->assertSame(1, $this->game->objects[$theirs]->controller);
    }

    public function testAnAuraExilesWhatItWasOn(): void
    {
        $elf = $this->creature(1, GameObject::BATTLEFIELD);
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\n{0}, Sacrifice this Aura: Exile enchanted creature.", [], GameObject::HAND);
        $this->game->cast(0, $aura, 0, ["o:{$elf}"]);
        $this->settle();
        $this->uses($aura);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::EXILE], [$this->zone($aura), $this->zone($elf)]);
    }

    public function testManaForTheExiledCreature(): void
    {
        $elf = $this->creature(0, GameObject::BATTLEFIELD);
        $chain = $this->made(0, 'Enchantment', "Exile a creature you control: Add X mana of any one color, where X is 1 plus the exiled creature's mana value. Spend this mana only to cast creature spells.");
        $this->game->activate(0, $chain, 0);
        $this->settle();
        $word = $this->game->choiceAwaiting();
        $this->assertSame('word', $word['type'] ?? null);
        $this->game->chooseWord(0, $word['id'], 'G');
        $this->restore();
        $this->assertSame(GameObject::EXILE, $this->zone($elf));
        $grown = $this->creature(0, GameObject::HAND, '', ['manaCost' => '{2}{G}', 'manaValue' => 3.0]);
        $draw = $this->made(0, 'Sorcery', 'You gain 1 life.', ['manaCost' => '{G}', 'manaValue' => 1.0], GameObject::HAND);
        $this->assertThrows(fn () => $this->game->cast(0, $draw), 'You cannot pay {G}');
        $this->game->cast(0, $grown);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($grown));
    }

    public function testAsLongAsEnoughIsExiled(): void
    {
        $survivor = $this->made(0, 'Creature — Human', "{0}: Exile target card from a graveyard.\nAs long as there are two or more cards exiled with this creature, it gets +3/+3 and has hexproof.\nThis creature gets +1/+0 as long as an opponent owns a card in exile.");
        $seen = fn () => [$this->game->power($this->game->objects[$survivor]), $this->game->toughness($this->game->objects[$survivor]), $this->game->hasKeyword($this->game->objects[$survivor], 'hexproof')];
        $this->assertSame([3, 2, false], $seen());
        $this->uses($survivor, 0, [$this->gain(1)]);
        $this->assertSame([3, 2, false], $seen());
        $this->uses($survivor, 0, [$this->creature(0)]);
        $this->assertSame([6, 5, true], $seen());
    }

    public function testStatisticsOfWhatIsExiled(): void
    {
        $goyf = $this->made(0, 'Creature — Lhurgoyf', "{0}: Exile target card from a graveyard.\nThis creature's power is equal to the number of card types among cards exiled with it and its toughness is equal to that number plus 1.", ['power' => '*', 'toughness' => '1+*']);
        $seen = fn () => [$this->game->power($this->game->objects[$goyf]), $this->game->toughness($this->game->objects[$goyf])];
        $this->assertSame([0, 1], $seen());
        $this->uses($goyf, 0, [$this->gain()]);
        $this->uses($goyf, 0, [$this->creature()]);
        $this->uses($goyf, 0, [$this->creature()]);
        $this->assertSame([2, 3], $seen());
    }

    /** @dataProvider unread */
    public function testWhatIsNotRead(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Nobody', 'type' => 'Artifact', 'text' => $text, 'manaCost' => '{0}']))->unsupported);
    }

    public static function unread(): array
    {
        return [
            'an unknown kind' => ['{T}: Return all strange cards exiled with CARDNAME to the battlefield.'],
            'an unknown place' => ['{T}: Put the exiled card into the attic.'],
            'a copy nothing is said of' => ['{T}: Exile target instant card from a graveyard. Copy it.'],
            'a copy for later' => ['{T}: Exile target instant card from a graveyard. Copy it. You may cast the copy this turn.'],
        ];
    }
}
