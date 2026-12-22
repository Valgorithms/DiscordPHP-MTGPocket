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
 * What may be cast without paying its mana cost, or for something else, from
 * a hand, a graveyard or exile, and what follows from having done so.
 *
 * @covers \MTGPocket\Game\PlayText
 * @covers \MTGPocket\Game\Permissions
 */
final class PlayFreelyTest extends GameTestCase
{
    /** Two mana, five mana, and a sorcery and instants of little. */
    private const array KINDS = [
        'L' => ['Basic Land — Forest', '', []], 'C' => ['Creature — Elf', '', ['manaCost' => '{1}{G}', 'manaValue' => 2.0]], 'B' => ['Creature — Ox', '', ['manaCost' => '{5}', 'manaValue' => 5.0]],
        'S' => ['Sorcery', 'You gain 4 life.', ['manaCost' => '{3}{W}', 'manaValue' => 4.0]], 'R' => ['Instant', 'You gain 3 life.', ['manaCost' => '{R}', 'manaValue' => 1.0]],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->passUntil(Step::PrecombatMain);
        foreach ([0, 1] as $seat) {
            foreach ($this->game->players[$seat]->hand as $id) {
                $this->game->objects[$id]->zone = GameObject::LIBRARY;
                array_unshift($this->game->players[$seat]->library, $id);
            }
            $this->game->players[$seat]->hand = [];
        }
    }

    /**
     * Cards of these kinds; in a library the first one is on top.
     *
     * @return int[]
     */
    private function cards(string $kinds, string $zone, int $seat = 0): array
    {
        $made = array_map(fn (string $kind): int => $this->made($seat, self::KINDS[$kind][0], self::KINDS[$kind][1], self::KINDS[$kind][2], $zone), str_split($zone === GameObject::LIBRARY ? strrev($kinds) : $kinds));

        return $zone === GameObject::LIBRARY ? array_reverse($made) : $made;
    }

    /** Has a player cast a free spell, which resolves; what it offers to cast now still waits. */
    private function does(string $text, array $targets = [], int $seat = 0, string $type = 'Instant'): int
    {
        $spell = $this->made($seat, $type, $text, [], GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $spell, 0, $targets);
        $this->resolveOne();
        $this->restore();

        return $spell;
    }

    /** How a player may play a card now, or null. */
    private function how(int $id, int $seat = 0): ?string
    {
        $ways = array_values(array_filter($this->game->plays($seat), fn (array $play) => $play['id'] === $id));

        return $ways[0]['how'] ?? null;
    }

    private function play(int $id, int $seat = 0, array $targets = []): void
    {
        $how = $this->how($id, $seat);
        $this->assertNotNull($how, 'It can be cast.');
        $this->game->cast($seat, $id, 0, $targets, $how);
        $this->settle();
    }

    /** @return string[] */
    private function zones(int ...$ids): array
    {
        return array_map($this->zone(...), $ids);
    }

    public function testFromAHandOfLittleEnough(): void
    {
        [$elf, $ox, $gain] = $this->cards('CBS', GameObject::HAND);
        $this->does('You may cast a spell with mana value 4 or less from your hand without paying its mana cost.');
        $this->assertSame(['mf', null, 'mf'], array_map($this->how(...), [$elf, $ox, $gain]));
        $this->assertStringNotContainsString($this->game->objects[$elf]->name(), implode("\n", $this->game->log), 'Nobody else learns what is in the hand.');
        $this->play($gain);
        $this->assertSame([24, null], [$this->life(0), $this->how($elf)], 'One only.');
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::HAND, []], [...$this->zones($elf, $ox), $this->game->stack]);
    }

    public function testAnyNumberFromAHand(): void
    {
        [$elf, $ox] = $this->cards('CB', GameObject::HAND);
        $this->does('You may cast any number of spells from your hand without paying their mana costs.');
        $this->game->cast(0, $elf, 0, [], 'mf');
        $this->resolveOne();
        $this->play($ox);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], $this->zones($elf, $ox));
    }

    /** @dataProvider followed */
    public function testWhatFollows(string $hand, bool $cast, int $life): void
    {
        [$card] = $this->cards($hand, GameObject::HAND);
        $this->does("You may cast a creature spell from your hand without paying its mana cost. If you don't, you gain 5 life.");
        if ($cast) {
            $this->play($card);
        }
        $this->settle();
        $this->assertSame($life, $this->life(0));
    }

    public static function followed(): array
    {
        return ['it was cast' => ['C', true, 20], 'it was not' => ['C', false, 25], 'nothing to cast' => ['R', false, 25]];
    }

    public function testNothingMoreAfterThat(): void
    {
        [$elf] = $this->cards('C', GameObject::GRAVEYARD);
        [$rest] = $this->cards('R', GameObject::HAND);
        $this->lands(0, 'Mountain', 1);
        $this->lands(0, 'Forest', 2);
        $rock = $this->made(0, 'Artifact', "{T}: Choose target nonland permanent card in your graveyard. If you haven't cast a spell this turn, you may cast that card. If you do, you can't cast additional spells this turn. Activate only as a sorcery.");
        $this->assertNotNull($this->how($rest));
        $this->game->activate(0, $rock, 0, ["o:{$elf}"]);
        $this->resolveOne();
        $this->restore();
        $this->assertNotNull($this->how($elf));
        $this->play($elf);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, null], [$this->zone($elf), $this->how($rest)]);
    }

    public function testThatSharesACardType(): void
    {
        [$elf, $gain, $burst] = $this->cards('CSR', GameObject::HAND);
        $theirs = $this->made(1, 'Creature — Bear', '', ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->active = 1;
        $this->game->priority = 1;
        $this->game->cast(1, $theirs);
        $this->game->pass(1);
        $this->does('Counter target spell. You may cast a spell that shares a card type with it from your hand without paying its mana cost.', ['s:'.$this->game->stack[0]['id']]);
        $this->game->pass(1);
        $this->assertSame([GameObject::GRAVEYARD, 'mf', null, null], [$this->zone($theirs), ...array_map($this->how(...), [$elf, $gain, $burst])]);
    }

    public function testFromAnyGraveyard(): void
    {
        [$mine] = $this->cards('R', GameObject::GRAVEYARD);
        [$burst, $dear] = $this->cards('RS', GameObject::GRAVEYARD, 1);
        $this->made(0, 'Creature — Spirit');
        $this->does('You may cast an instant or sorcery spell with mana value less than or equal to the number of Spirits you control from a graveyard without paying its mana cost. If that spell would be put into a graveyard, exile it instead.');
        $this->assertSame(['mf', 'mf', null], array_map($this->how(...), [$mine, $burst, $dear]));
        $this->play($burst);
        $this->assertSame([23, GameObject::EXILE, null], [$this->life(0), $this->zone($burst), $this->how($mine)]);
    }

    public function testFromAnOpponentsGraveyard(): void
    {
        [$mine] = $this->cards('R', GameObject::GRAVEYARD);
        [$burst, $land] = $this->cards('RL', GameObject::LIBRARY, 1);
        $this->does("Each opponent mills two cards, then you may cast a spell from each opponent's graveyard without paying its mana cost. If a spell cast this way would be put into a graveyard, exile it instead.");
        $this->assertSame(['mf', null, null], array_map($this->how(...), [$burst, $mine, $land]));
        $this->play($burst);
        $this->assertSame([23, GameObject::EXILE], [$this->life(0), $this->zone($burst)]);
    }

    public function testFreeUnderACondition(): void
    {
        $text = 'If an opponent controls a Forest and you control a Swamp, you may cast this spell without paying its mana cost.';
        $free = $this->made(0, 'Creature — Dryad', $text, ['manaCost' => '{4}{B}'], GameObject::HAND);
        $this->assertNull($this->how($free));
        $this->lands(0, 'Swamp', 1);
        $this->assertNull($this->how($free));
        $this->lands(1, 'Forest', 1);
        $this->assertNotNull($this->how($free));
        $this->play($free);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($free));
    }

    public function testUntilEndOfTurnFromAGraveyard(): void
    {
        [$elf, $gain, $land] = $this->cards('CSL', GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 2);
        $this->does('Until end of turn, you may cast creature spells from your graveyard.');
        $this->assertNotNull($this->how($elf));
        $this->assertSame([null, null], [$this->how($gain), $this->how($land)]);
        $this->play($elf);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($elf));
        [$elf] = $this->cards('C', GameObject::GRAVEYARD);
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertNull($this->how($elf), 'Only that turn.');
    }

    public function testForADiscardedCard(): void
    {
        [$land, $ox] = $this->cards('LB', GameObject::LIBRARY);
        $text = 'Exile cards from the top of your library until you exile a nonland card. You may cast that card by discarding a card rather than paying its mana cost.';
        $this->does($text);
        $this->assertNull($this->how($ox), 'No card to discard.');
        $this->settle();
        [$ox] = $this->cards('B', GameObject::LIBRARY);
        [$cost] = $this->cards('L', GameObject::HAND);
        $this->does($text);
        $this->play($ox);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], $this->zones($ox, $cost));
    }

    public function testForEnergy(): void
    {
        $text = 'You get {E}{E}. Exile cards from the top of your library until you exile a nonland card. You may cast that card by paying an amount of {E} equal to its mana value rather than paying its mana cost.';
        [$dear] = $this->cards('B', GameObject::LIBRARY);
        $this->does($text);
        $this->assertNull($this->how($dear), 'Two are too few for five.');
        $this->settle();
        [$elf] = $this->cards('C', GameObject::LIBRARY);
        $this->does($text);
        $this->assertSame(4, $this->game->players[0]->energy);
        $this->play($elf);
        $this->assertSame([GameObject::BATTLEFIELD, 2], [$this->zone($elf), $this->game->players[0]->energy]);
    }

    public function testADiscardedCardExiled(): void
    {
        $this->made(0, 'Artifact Creature — Construct', 'Whenever you discard a card, you may exile that card from your graveyard. If you do, you may play that card this turn.');
        [$burst] = $this->cards('R', GameObject::HAND);
        $this->lands(0, 'Mountain', 1);
        $this->does('Discard a card.');
        if ($this->zone($burst) === GameObject::HAND) {
            $this->game->discard(0, [$burst]);
        }
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($burst));
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'accept');
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($burst));
        $this->play($burst);
        $this->assertSame([23, GameObject::GRAVEYARD], [$this->life(0), $this->zone($burst)]);
    }

    public function testImprinted(): void
    {
        [$burst, $dear] = $this->cards('RS', GameObject::HAND);
        $this->lands(0, 'Forest', 2);
        $scepter = $this->made(0, 'Artifact', "Imprint — When this artifact enters, you may exile an instant card with mana value 2 or less from your hand.\n{2}, {T}: You may copy the exiled card. If you do, you may cast the copy without paying its mana cost.", [], GameObject::HAND);
        $this->game->cast(0, $scepter);
        $this->settle();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->pendingChoice['id'], 'accept');
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::HAND], $this->zones($burst, $dear));
        $this->game->activate(0, $scepter, 0);
        $this->resolveOne();
        $this->restore();
        $copies = array_values(array_filter($this->game->plays(0), fn (array $play) => $play['how'] === 'mf'));
        $this->assertCount(1, $copies);
        $this->play($copies[0]['id']);
        $this->settle();
        $this->assertSame([23, GameObject::EXILE], [$this->life(0), $this->zone($burst)], 'The card itself stays there.');
    }

    public function testSpellsFromAmongAnOpponentsCards(): void
    {
        $bear = $this->made(1, 'Creature — Bear', '', ['power' => '2', 'toughness' => '2']);
        [$elf, $land, $below] = $this->cards('CLR', GameObject::LIBRARY, 1);
        $chest = $this->made(0, 'Enchantment — Aura', "Enchant creature an opponent controls\nWhen enchanted creature dies, exile cards equal to its power from the top of its owner's library. You may cast spells from among those cards for as long as they remain exiled, and mana of any type can be spent to cast them.", [], GameObject::HAND);
        $this->lands(0, 'Swamp', 2);
        $this->game->cast(0, $chest, 0, ["o:{$bear}"]);
        $this->settle();
        $this->does('Destroy target creature.', ["o:{$bear}"]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::LIBRARY], $this->zones($elf, $land, $below));
        $this->assertSame([null, null], [$this->how($land), $this->how($elf, 1)]);
        $this->play($elf);
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($elf), $this->game->objects[$elf]->controller]);
    }

    public function testUntappedToPay(): void
    {
        $id = $this->made(0, 'Creature — Merfolk', '{1}{U}, {Q}: Draw a card.');
        $this->game->objects[$id]->sick = false;
        $this->lands(0, 'Island', 2);
        $this->assertSame([], array_filter($this->game->activatableAbilities(0), fn (array $one) => $one['id'] === $id), 'It is not tapped.');
        $this->game->objects[$id]->tapped = true;
        $this->game->activate(0, $id, 0);
        $this->assertFalse($this->game->objects[$id]->tapped);
        $this->settle();
        $this->assertCount(1, $this->game->players[0]->hand);
    }

    public function testExiledFaceDown(): void
    {
        [$elf] = $this->cards('C', GameObject::LIBRARY, 1);
        $this->lands(0, 'Forest', 2);
        $this->does("Exile the top card of target opponent's library face down. You may play that card for as long as it remains exiled.", ['p:1']);
        $this->assertSame(GameObject::EXILE, $this->zone($elf));
        $this->assertStringNotContainsString($this->game->objects[$elf]->name(), implode("\n", $this->game->log));
        $this->assertNull($this->how($elf, 1));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->play($elf);
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($elf), $this->game->objects[$elf]->controller]);
    }

    public function testALandUntilTheCardIsCastFromExile(): void
    {
        $land = $this->lands(0, 'Forest', 1)[0];
        $rogue = $this->made(0, 'Creature — Raccoon', "Exile this card from your hand: Target land gains \"{T}: Add {B}, {R}, or {G}\" until this card is cast from exile. You may cast this card for as long as it remains exiled.", [], GameObject::HAND);
        $before = count($this->game->objects[$land]->untilEndOfTurn);
        $this->game->activate(0, $rogue, 0, ["o:{$land}"]);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($rogue));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertCount($before + 1, $this->game->objects[$land]->untilEndOfTurn);
        $this->play($rogue);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($rogue));
        $this->assertCount($before, $this->game->objects[$land]->untilEndOfTurn);
    }

    public function testTheFirstSpellOfTheGame(): void
    {
        $text = "If this spell is the first spell you've cast this game, you may cast it without paying its mana cost.\nYou gain 1 life.";
        [$first, $second] = [$this->made(0, 'Instant', $text, ['manaCost' => '{1}{G}'], GameObject::HAND), $this->made(0, 'Instant', $text, ['manaCost' => '{1}{G}'], GameObject::HAND)];
        $this->play($first);
        $this->assertSame([21, null], [$this->life(0), $this->how($second)]);
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->assertNull($this->how($second), 'Nor in another turn.');
    }

    public function testExiledAndReturned(): void
    {
        $id = $this->made(0, 'Artifact', '{T}: You gain 1 life. Exile this artifact, then return it to the battlefield.');
        $was = $this->game->objects[$id]->incarnation;
        $this->game->activate(0, $id, 0);
        $this->settle();
        $this->assertSame([21, GameObject::BATTLEFIELD, false], [$this->life(0), $this->zone($id), $this->game->objects[$id]->tapped]);
        $this->assertGreaterThan($was, $this->game->objects[$id]->incarnation);
    }
}
