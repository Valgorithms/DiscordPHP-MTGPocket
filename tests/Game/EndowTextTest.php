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

use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * What spells and cards that are no permanents are given: `Creature spells you
 * cast have convoke.`, `Each instant card in your graveyard has flashback.`
 *
 * @covers \MTGPocket\Game\EndowText
 * @covers \MTGPocket\Game\Endowing
 */
final class EndowTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private function permanent(string $text, int $seat = 0, string $type = 'Enchantment'): int
    {
        $id = $this->made($seat, $type, $text);
        $this->settle();

        return $id;
    }

    private function has(string $type, string $text = '', string $cost = '{1}', string $zone = GameObject::HAND, int $seat = 0, array $more = []): int
    {
        $id = $this->made($seat, $type, $text, ['manaCost' => $cost] + $more, $zone);
        $this->settle();

        return $id;
    }

    /** @return string[] The ways a player can play a card now. */
    private function ways(int $id, int $seat = 0): array
    {
        $this->game->priority = $seat;

        return array_values(array_column(array_filter($this->game->plays($seat), fn (array $play) => $play['id'] === $id), 'how'));
    }

    private function casts(int $id, string $how = '', array $targets = [], int $seat = 0): void
    {
        $this->game->priority = $seat;
        $this->game->cast($seat, $id, 0, $targets, $how);
    }

    /** @dataProvider unread */
    public function testWhatIsNotReadStaysUnread(string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Reader', 'type' => 'Enchantment', 'text' => $text, 'manaCost' => '{1}']))->unsupported, $text);
    }

    public static function unread(): array
    {
        return [
            'nothing a card could say' => ['Creature spells you cast have singing.'],
            'spells nobody knows' => ['Lucky little spells you cast have convoke.'],
            'a cost of something else' => ['Each instant card in your graveyard has flashback. The kicker cost is equal to its mana cost.'],
            'only the first, from one place' => ['The first spell you cast from exile each turn has cascade.'],
            'face down, which it is only once cast' => ['{T}: The next face-down creature spell you cast this turn costs {3} less to cast.'],
        ];
    }

    public function testASpellIsCastWithWhatItIsGiven(): void
    {
        $giver = $this->permanent('Artifact spells you cast have convoke.');
        $relic = $this->has('Artifact', '', '{1}');
        $spell = $this->has('Sorcery', 'You gain 1 life.', '{1}');
        $theirs = $this->has('Artifact', 'Flash', '{1}', GameObject::HAND, 1);
        $this->assertSame([[], []], [$this->ways($relic), $this->ways($spell)]);
        $bear = $this->made(0, 'Creature — Bear');
        $this->made(1, 'Creature — Bear');
        $this->assertSame([[''], [], []], [$this->ways($relic), $this->ways($spell), $this->ways($theirs, 1)]);
        $this->restore();
        $this->casts($relic);
        $this->settle();
        $this->assertTrue($this->game->objects[$bear]->tapped);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($relic));
        $this->assertSame([], $this->game->objects[$relic]->endowed(), 'A permanent is no spell.');
        // Without the one that gives it, nothing has it.
        $this->game->objects[$bear]->tapped = false;
        $next = $this->has('Artifact', '', '{1}');
        $this->assertSame([''], $this->ways($next));
        $this->casts($this->has('Instant', 'Destroy target enchantment.', '{0}'), '', ["o:{$giver}"]);
        $this->settle();
        $this->assertSame([], $this->ways($next));
    }

    public function testFlashbackForTheManaCostUntilTheTurnEnds(): void
    {
        $bolt = $this->has('Instant', 'This spell deals 3 damage to any target.', '{R}', GameObject::GRAVEYARD);
        $other = $this->has('Instant', 'This spell deals 3 damage to any target.', '{R}', GameObject::GRAVEYARD);
        $this->lands(0, 'Mountain', 1);
        $mage = $this->has('Creature — Wizard', "Flash\nWhen this creature enters, target instant or sorcery card in your graveyard gains flashback until end of turn. The flashback cost is equal to its mana cost.", '{0}', GameObject::HAND, 0, ['power' => '2', 'toughness' => '1']);
        $this->casts($mage);
        $this->settle();
        $this->game->chooseTriggerTargets(0, ["o:{$bolt}"]);
        $this->settle();
        $this->restore();
        $this->assertSame([['fb'], []], [$this->ways($bolt), $this->ways($other)]);
        $kept = $this->saved();
        $this->casts($bolt, 'fb', ['p:1']);
        $this->settle();
        $this->assertSame([17, GameObject::EXILE], [$this->life(1), $this->zone($bolt)]);
        $this->game = Game::fromArray($kept);
        $this->game->players[0]->hand = [];
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([], $this->ways($bolt));
        $this->assertSame([], $this->game->objects[$bolt]->endowed());
    }

    public function testACardWithoutAManaCostCannotBeCastForIt(): void
    {
        $this->permanent('Each instant and sorcery card in your graveyard has flashback. The flashback cost is equal to its mana cost.');
        $free = $this->has('Sorcery', 'Draw a card.', '{0}', GameObject::GRAVEYARD);
        $none = $this->made(0, 'Sorcery', 'Draw a card.', ['manaCost' => null], GameObject::GRAVEYARD);
        $this->settle();
        $this->assertSame([['fb'], []], [$this->ways($free), $this->ways($none)]);
    }

    public function testEscapeWithOtherCardsOfTheGraveyard(): void
    {
        $this->permanent("Each nonland card in your graveyard has escape. The escape cost is equal to the card's mana cost plus exile three other cards from your graveyard.");
        $bear = $this->has('Creature — Bear', '', '{G}', GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 1);
        $more = [$this->has('Land', '', '', GameObject::GRAVEYARD), $this->has('Land', '', '', GameObject::GRAVEYARD)];
        $this->assertSame([], $this->ways($bear));
        $more[] = $this->has('Land', '', '', GameObject::GRAVEYARD);
        $this->assertSame(['es'], $this->ways($bear));
        $this->casts($bear, 'es');
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::EXILE, GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), [$bear, ...$more]));
    }

    public function testOnlyInYourTurn(): void
    {
        $this->permanent('During your turn, nonland permanent cards in your graveyard have retrace.');
        $bear = $this->has('Creature — Bear', 'Flash', '{0}', GameObject::GRAVEYARD);
        $land = $this->hand(0, 'Forest');
        $this->assertSame(['rt'], $this->ways($bear));
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([], $this->ways($bear));
        $this->assertSame(GameObject::HAND, $this->zone($land));
    }

    public function testTheFirstSpellEachTurnHasCascade(): void
    {
        $this->permanent('The first spell you cast each turn has cascade.');
        $hit = $this->made(0, 'Sorcery', 'You gain 4 life.', ['manaCost' => '{1}'], GameObject::LIBRARY);
        $this->game->players[0]->library[] = $hit;
        $this->lands(0, 'Forest', 6);
        [$first, $second] = [$this->has('Artifact', '', '{3}'), $this->has('Artifact', '', '{3}')];
        $this->casts($first);
        $this->assertContains('cascade', $this->game->objects[$first]->definition()->keywords);
        $this->settle();
        $this->assertNotContains('cascade', $this->game->objects[$second]->printed()->keywords);
        $this->assertStringContainsString(' cascades into '.$this->game->objects[$hit]->name(), implode("\n", $this->game->log));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertContains('cascade', $this->game->objects[$second]->printed()->keywords, 'Another turn, another first.');
    }

    public function testTheNextSpellOnly(): void
    {
        $this->casts($this->has('Sorcery', 'The next creature spell you cast this turn costs {2} less to cast.', '{0}'));
        $this->settle();
        $this->restore();
        [$first, $second, $relic] = [$this->has('Creature — Bear', '', '{2}'), $this->has('Creature — Bear', '', '{2}'), $this->has('Artifact', '', '{2}')];
        $this->assertSame([[''], [''], []], array_map($this->ways(...), [$first, $second, $relic]));
        $this->casts($first);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($first));
        $this->assertSame([], $this->ways($second));
    }

    public function testTheNextSpellIsForgottenAsTheTurnEnds(): void
    {
        $this->casts($this->has('Sorcery', 'The next creature spell you cast this turn costs {2} less to cast.', '{0}'));
        $this->settle();
        $bear = $this->has('Creature — Bear', '', '{2}');
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame([], $this->ways($bear));
    }

    public function testTheNextSpellCannotBeCountered(): void
    {
        $this->casts($this->has('Sorcery', "The next spell you cast this turn can't be countered.", '{0}'));
        $this->settle();
        foreach ([GameObject::BATTLEFIELD, GameObject::GRAVEYARD] as $ends) {
            $bear = $this->has('Creature — Bear', '', '{0}');
            $this->casts($bear);
            $this->casts($this->made(1, 'Instant', 'Counter target spell.', ['manaCost' => '{0}'], GameObject::HAND), '', ['s:'.end($this->game->stack)['id']], 1);
            $this->settle();
            $this->assertSame($ends, $this->zone($bear));
        }
    }

    public function testASorceryAtInstantSpeed(): void
    {
        $quick = $this->has('Instant', 'The next sorcery spell you cast this turn can be cast as though it had flash.', '{0}');
        $sorcery = $this->has('Sorcery', 'You gain 2 life.', '{0}');
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([], $this->ways($sorcery));
        $this->casts($quick);
        $this->settle();
        $this->assertSame([''], $this->ways($sorcery));
    }

    public function testAnEmblemGivesStorm(): void
    {
        $this->casts($this->has('Sorcery', 'You get an emblem with "Instant and sorcery spells you cast have storm."', '{0}'));
        $this->settle();
        $spell = $this->has('Sorcery', 'You gain 2 life.', '{0}');
        $this->casts($spell);
        $this->settle();
        // The one that gave the emblem was cast before it.
        $this->assertSame(24, $this->life(0));
    }

    public function testDamageOfASpellWithLifelink(): void
    {
        $this->permanent('Instant and sorcery spells you control have lifelink.');
        $this->casts($this->has('Instant', 'This spell deals 3 damage to any target.', '{0}'), '', ['p:1']);
        $this->settle();
        $this->assertSame([23, 17], [$this->life(0), $this->life(1)]);
    }

    public function testCardsInAHandCanBeCycled(): void
    {
        $this->permanent('Each land card in your hand has cycling {R}.');
        $land = $this->hand(0, 'Forest');
        $bear = $this->has('Creature — Bear', '', '{9}');
        $this->lands(0, 'Mountain', 1);
        $this->settle();
        $this->assertContains('cycle', $this->ways($land));
        $this->assertSame([], $this->ways($bear));
    }

    public function testUnearthedFromTheGraveyard(): void
    {
        $this->permanent('Each creature card in your graveyard has unearth {2}{B}.');
        $bear = $this->has('Creature — Bear', '', '{G}', GameObject::GRAVEYARD);
        $this->lands(0, 'Swamp', 3);
        $this->assertSame(['unearth'], $this->ways($bear));
    }

    public function testMadnessInTheHand(): void
    {
        $this->permanent("Each Vampire creature card you own that isn't on the battlefield has madness. The madness cost is equal to its mana cost.");
        $vampire = $this->has('Creature — Vampire', '', '{B}');
        $this->lands(0, 'Swamp', 1);
        $this->casts($this->has('Sorcery', 'Discard a card.', '{0}'));
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($vampire));
    }

    public function testACopyDoesNotHaveWhatTheSpellWasGiven(): void
    {
        $this->permanent('Instant and sorcery spells you cast have rebound.');
        $spell = $this->has('Sorcery', 'You gain 2 life.', '{0}');
        $copies = $this->has('Instant', 'Copy target instant or sorcery spell you control.', '{0}');
        $this->casts($spell);
        $this->casts($copies, '', ['s:'.$this->game->stack[0]['id']]);
        $this->resolveOne();
        $copy = $this->game->objects[end($this->game->stack)['object']];
        $this->assertNotSame($spell, $copy->id);
        $this->assertNotContains('rebound', $copy->printed()->keywords);
        $this->settle();
        $this->assertSame([24, GameObject::EXILE], [$this->life(0), $this->zone($spell)]);
    }
}
