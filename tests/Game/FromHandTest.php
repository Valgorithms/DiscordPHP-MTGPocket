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
use MTGPocket\Tutorial\PracticeBot;

/**
 * Cards put onto the battlefield from a hand, and whole graveyards that return.
 *
 * @covers \MTGPocket\Game\GraveyardText
 * @covers \MTGPocket\Game\Effects\ZoneEffects
 */
final class FromHandTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function casts(string $text, array $more = []): int
    {
        $spell = $this->made(0, 'Sorcery', $text, $more, GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->settle();

        return $spell;
    }

    private function inHand(string $type, string $text = '', array $more = [], int $seat = 0): int
    {
        return $this->made($seat, $type, $text, $more, GameObject::HAND);
    }

    private function picks(?int $card, int $seat = 0): void
    {
        $this->game->choosePick($seat, $this->game->choiceAwaiting()['id'], $card);
        $this->restore();
    }

    /** @param int[] $ids */
    private function zones(array $ids): array
    {
        return array_map(fn (int $id) => $this->game->objects[$id]->zone, $ids);
    }

    public function testItsControllerChoosesWhichCardOrNone(): void
    {
        [$bear, $elf, $rock] = [$this->inHand('Creature — Bear'), $this->inHand('Creature — Elf'), $this->inHand('Artifact')];
        $this->inHand('Creature — Bear', seat: 1);
        $life = $this->game->players[0]->life;
        $this->casts('You may put a creature card from your hand onto the battlefield. You gain 3 life.');
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['pick', 'hand', 0, [$bear, $elf], true], [$choice['type'], $choice['why'], $choice['seat'], $choice['cards'], $choice['may']]);
        foreach ([[1, $bear], [0, $rock]] as [$seat, $card]) {
            try {
                $this->game->choosePick($seat, $choice['id'], $card);
                $this->fail('That is not a legal answer.');
            } catch (GameException) {
                $this->assertSame($choice, $this->game->choiceAwaiting());
            }
        }
        $this->picks($elf);
        $this->assertSame(['hand', 'battlefield', 'hand'], $this->zones([$bear, $elf, $rock]));
        $this->assertSame($life + 3, $this->game->players[0]->life);
        $this->casts('You may put a creature card from your hand onto the battlefield. You gain 3 life.');
        $this->picks(null);
        $this->assertSame('hand', $this->game->objects[$bear]->zone);
        $this->assertSame($life + 6, $this->game->players[0]->life);
    }

    public function testNothingIsAskedWithoutSuchACard(): void
    {
        $this->inHand('Artifact');
        $this->casts('You may put a creature card from your hand onto the battlefield. If you don\'t, you gain 2 life.');
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(22, $this->game->players[0]->life);
    }

    public function testWhatFollowsDependsOnWhetherOneWasPut(): void
    {
        $text = 'You may put a creature card from your hand onto the battlefield. If you do, you gain 5 life. If you don\'t, you lose 1 life.';
        [$one, $two] = [$this->inHand('Creature — Bear'), $this->inHand('Creature — Bear')];
        $this->casts($text);
        $this->picks($one);
        $this->assertSame(25, $this->game->players[0]->life);
        $this->casts($text);
        $this->picks(null);
        $this->assertSame([24, 'hand'], [$this->game->players[0]->life, $this->game->objects[$two]->zone]);
    }

    public function testSeveralAreChosenOneByOneAndEnterAtTheEnd(): void
    {
        $cards = [$this->inHand('Creature — Bear'), $this->inHand('Creature — Elf'), $this->inHand('Creature — Orc')];
        $this->casts('Put up to two creature cards from your hand onto the battlefield.');
        $this->picks($cards[0]);
        $this->assertSame(['hand', 'hand', 'hand'], $this->zones($cards));
        $this->assertSame([$cards[1], $cards[2]], $this->game->choiceAwaiting()['cards']);
        $this->picks($cards[2]);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(['battlefield', 'hand', 'battlefield'], $this->zones($cards));
    }

    public function testAnyNumberStopsWhenThePlayerDoes(): void
    {
        $cards = [$this->inHand('Creature — Bear'), $this->inHand('Creature — Elf'), $this->inHand('Creature — Orc')];
        $this->casts('Put any number of creature cards from your hand onto the battlefield.');
        $this->picks($cards[1]);
        $this->picks(null);
        $this->assertSame(['hand', 'battlefield', 'hand'], $this->zones($cards));
        $this->casts('Put any number of creature cards from your hand onto the battlefield.');
        $this->picks($cards[0]);
        $this->picks($cards[2]);
        $this->assertSame(['battlefield', 'battlefield', 'battlefield'], $this->zones($cards));
    }

    public function testItGainsHasteAndIsSacrificedAtTheEndStep(): void
    {
        $bear = $this->inHand('Creature — Bear');
        $this->casts('You may put a creature card from your hand onto the battlefield. That creature gains haste. Sacrifice it at the beginning of the next end step.');
        $this->picks($bear);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'haste'));
        for ($i = 0; $i < 30 && $this->game->step !== Step::End; $i++) {
            $this->game->decision(0) === 'attack' ? $this->game->declareAttackers(0, [$bear]) : $this->game->pass($this->game->priority);
        }
        $this->settle();
        $this->assertSame('graveyard', $this->game->objects[$bear]->zone);
    }

    public function testTappedAndAttacking(): void
    {
        $captain = $this->made(0, 'Creature — Soldier', 'Whenever CARDNAME attacks, you may put a creature card with lesser power from your hand onto the battlefield tapped and attacking.', ['power' => '3']);
        [$small, $big] = [$this->inHand('Creature — Bear'), $this->inHand('Creature — Bear', '', ['power' => '3'])];
        $this->game->objects[$captain]->sick = false;
        while ($this->game->step !== Step::DeclareAttackers) {
            $this->game->pass($this->game->priority);
        }
        $this->game->declareAttackers(0, [$captain]);
        $this->settle();
        $this->assertSame([$small], $this->game->choiceAwaiting()['cards'], $big.' is not weaker.');
        $this->picks($small);
        $this->assertTrue($this->game->objects[$small]->tapped);
        $this->assertSame([$captain, $small], array_keys($this->game->attackers));
    }

    public function testTheNumberInItIsCounted(): void
    {
        $vial = $this->made(0, 'Artifact', '{T}: You may put a creature card with mana value equal to the number of charge counters on CARDNAME from your hand onto the battlefield.');
        $this->game->objects[$vial]->addCounters('charge', 2);
        [, $two] = [$this->inHand('Creature — Bear', '', ['manaCost' => '{1}']), $this->inHand('Creature — Bear', '', ['manaCost' => '{2}'])];
        $this->game->activate(0, $vial, 0);
        $this->settle();
        $this->assertSame([$two], $this->game->choiceAwaiting()['cards']);
    }

    public function testAnAuraEntersOnWhatItsControllerChooses(): void
    {
        $aura = $this->inHand('Enchantment — Aura', "Enchant creature\nEnchanted creature gets +2/+2.");
        $this->casts('You may put an Aura card from your hand onto the battlefield.');
        $this->picks($aura);
        $this->assertSame('hand', $this->game->objects[$aura]->zone, 'Nothing to enchant: it stays (rule 303.4g).');
        [$mine, $theirs] = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        $this->casts('You may put an Aura card from your hand onto the battlefield.');
        $this->picks($aura);
        $this->assertSame(['enchant', [$mine, $theirs], false], [$this->game->choiceAwaiting()['why'], $this->game->choiceAwaiting()['cards'], $this->game->choiceAwaiting()['may']]);
        $this->picks($mine);
        $this->assertSame([4, 2], [$this->game->power($this->game->objects[$mine]), $this->game->power($this->game->objects[$theirs])]);
    }

    public function testAnAuraEntersAttachedToTheSource(): void
    {
        $aura = $this->inHand('Enchantment — Aura', "Enchant creature\nEnchanted creature gets +2/+2.");
        $scholar = $this->made(0, 'Creature — Wizard', 'When CARDNAME enters, you may put an Aura card from your hand onto the battlefield attached to CARDNAME.', [], GameObject::HAND);
        $this->game->cast(0, $scholar);
        $this->settle();
        $this->picks($aura);
        $this->assertSame($scholar, $this->game->objects[$aura]->attachedTo);
    }

    public function testALandSavedOnTheStackBeforeTheChoiceStillEnters(): void
    {
        $spell = $this->made(0, 'Sorcery', 'You may put a land card from your hand onto the battlefield tapped.', [], GameObject::HAND);
        $this->assertSame([['type' => 'from_hand', 'filter' => 'land', 'may' => true, 'tapped' => true]], $this->game->objects[$spell]->printed()->effects);
        $source = $this->made(0, 'Artifact', '{T}: You gain 1 life.');
        $land = $this->inHand('Land');
        $this->game->activate(0, $source, 0);
        $data = $this->saved();
        $data['stack'][0]['effects'] = [['type' => 'land_from_hand', 'tapped' => true]];
        $this->game = \MTGPocket\Game\Game::fromArray($data);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->picks($land);
        }
        $this->assertSame(['battlefield', true], [$this->game->objects[$land]->zone, $this->game->objects[$land]->tapped]);
    }

    public function testAllOfAKindReturnFromYourGraveyard(): void
    {
        $grave = fn (int $seat, string $type, array $more = []) => $this->made($seat, $type, '', $more, GameObject::GRAVEYARD);
        $cards = [$grave(0, 'Artifact'), $grave(0, 'Enchantment'), $grave(0, 'Creature — Bear'), $grave(1, 'Artifact')];
        $this->casts('Return all artifact and enchantment cards from your graveyard to the battlefield tapped.');
        $this->assertSame(['battlefield', 'battlefield', 'graveyard', 'graveyard'], $this->zones($cards));
        $this->assertTrue($this->game->objects[$cards[0]]->tapped);
        [$cheap, $dear] = [$grave(0, 'Creature — Elf', ['manaCost' => '{2}']), $grave(0, 'Creature — Elf', ['manaCost' => '{3}'])];
        $this->casts('Return all creature cards with mana value 2 or less from your graveyard to the battlefield.');
        $this->assertSame(['battlefield', 'graveyard'], $this->zones([$cheap, $dear]));
        $this->casts('Return all Elf cards from your graveyard to your hand.');
        $this->assertSame('hand', $this->game->objects[$dear]->zone);
    }

    public function testAllGraveyardsUnderTheirOwnersOrYourControl(): void
    {
        $theirs = $this->made(1, 'Artifact', '', [], GameObject::GRAVEYARD);
        $this->casts('Return all artifact cards from all graveyards to the battlefield under their owners\' control.');
        $this->assertSame(1, $this->game->objects[$theirs]->controller);
        $bear = $this->made(1, 'Creature — Bear', '', [], GameObject::GRAVEYARD);
        $this->casts('Put all creature cards from all graveyards onto the battlefield under your control.');
        $this->assertSame(0, $this->game->objects[$bear]->controller);
        $relic = $this->made(1, 'Enchantment', '', [], GameObject::GRAVEYARD);
        $this->casts('Exile all enchantment cards from all graveyards.');
        $this->assertSame('exile', $this->game->objects[$relic]->zone);
    }

    public function testThePracticeBotPutsItsBestCard(): void
    {
        [, $big] = [$this->inHand('Creature — Bear'), $this->inHand('Creature — Bear', '', ['power' => '6', 'toughness' => '6'])];
        $this->casts('You may put a creature card from your hand onto the battlefield.');
        PracticeBot::play($this->game, 0);
        $this->assertSame('battlefield', $this->game->objects[$big]->zone);
    }

    /** @dataProvider unread */
    public function testWhatItDoesNotKnowStaysUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Unread Arrival', 'type' => 'Sorcery', 'text' => $text]))->unsupported);
    }

    public static function unread(): array
    {
        return array_map(fn (string $text) => [$text], [
            'You may put a tapped creature card from your hand onto the battlefield.',
            'You may put a creature card from your hand onto the battlefield face down and blocking.',
            'Put a creature card from an opponent\'s hand onto the battlefield.',
            'Return all creature cards of the chosen flavor from your graveyard to the battlefield.',
            'Return all instant and sorcery cards from your graveyard to the battlefield blocking.',
        ]);
    }
}
