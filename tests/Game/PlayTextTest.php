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
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Cards played from exile, a graveyard or the top of a library, for a while or always.
 *
 * @covers \MTGPocket\Game\PlayText
 * @covers \MTGPocket\Game\Permissions
 */
final class PlayTextTest extends GameTestCase
{
    private const array KINDS = [
        'L' => ['Basic Land — Forest', '', []], 'C' => ['Creature — Elf', '', ['manaCost' => '{1}{G}', 'manaValue' => 2.0]], 'B' => ['Creature — Ox', '', ['manaCost' => '{5}', 'manaValue' => 5.0]],
        'A' => ['Artifact', '', ['manaCost' => '{0}']], 'S' => ['Sorcery', 'You gain 4 life.', ['manaCost' => '{0}']], 'R' => ['Instant', 'You gain 3 life.', ['manaCost' => '{R}', 'manaValue' => 1.0]],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    /**
     * Makes these the top cards of a library, the first one on top.
     *
     * @return int[]
     */
    private function top(string $kinds, int $seat = 0): array
    {
        return array_reverse($this->cards(strrev($kinds), GameObject::LIBRARY, $seat));
    }

    /** @return int[] */
    private function cards(string $kinds, string $zone, int $seat = 0): array
    {
        return array_map(function (string $kind) use ($zone, $seat): int {
            [$type, $text, $more] = self::KINDS[$kind];

            return $this->made($seat, $type, $text, $more, $zone);
        }, str_split($kinds));
    }

    /** Has a player cast a free spell, which resolves; what it offers to cast now still waits. */
    private function does(string $text, array $targets = [], int $seat = 0, int $x = 0, array $more = []): int
    {
        $spell = $this->made($seat, 'Instant', $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $spell, $x, $targets);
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
        $this->game->cast($seat, $id, 0, $targets, (string) $this->how($id, $seat));
    }

    /** The next main phase of a player whose turn it is after that many turns. */
    private function later(int $turns): void
    {
        $this->passUntil(Step::PrecombatMain, $this->game->turn + $turns);
        $this->restore();
    }

    public function testThisTurnOnly(): void
    {
        [$land, $free, $below] = $this->top('LAA');
        $this->does('Exile the top two cards of your library. You may play those cards this turn.');
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::LIBRARY], array_map($this->zone(...), [$land, $free, $below]));
        $this->assertSame(['', 'mp', null], array_map($this->how(...), [$land, $free, $below]));
        $this->assertNull($this->how($free, 1));
        $this->game->playLand(0, $land);
        $this->restore();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($land));
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame('mp', $this->how($free));
        $this->later(2);
        $this->assertNull($this->how($free));
        $this->assertSame(GameObject::EXILE, $this->zone($free));
    }

    /**
     * @dataProvider whiles
     *
     * @param bool[] $can Now, in this turn's end step, in the opponent's turn, in your next turn's upkeep, in its main phase and its end step, and in the turn after your next.
     */
    public function testHowLong(string $text, array $can): void
    {
        [$card] = $this->top('R');
        $this->lands(0, 'Mountain', 1);
        $this->does($text);
        $turn = $this->game->turn;
        foreach ([[Step::PrecombatMain, 0], [Step::End, 0], [Step::PrecombatMain, 1], [Step::Upkeep, 2], [Step::PrecombatMain, 2], [Step::End, 2], [Step::PrecombatMain, 4]] as $i => [$step, $after]) {
            $this->passUntil($step, $turn + $after);
            $this->game->priority = 0;
            $this->assertSame($can[$i], $this->how($card) !== null, "{$step->label()} {$after} turns later");
            $this->game->priority = $this->game->active;
        }
    }

    public static function whiles(): array
    {
        [$x, $o] = [false, true];

        return [
            'this turn' => ['Exile the top card of your library. You may play it this turn.', [$o, $o, $x, $x, $x, $x, $x]],
            'next turn' => ['Exile the top card of your library. Until the end of your next turn, you may play that card.', [$o, $o, $o, $o, $o, $o, $x]],
            'end step' => ['Exile the top card of your library. You may play it until your next end step.', [$o, $x, $x, $x, $x, $x, $x]],
            'until your turn' => ['Exile the top card of your library. Until your next turn, you may play that card.', [$o, $o, $o, $x, $x, $x, $x]],
            'in your turn' => ['Exile the top card of your library. During your next turn, you may play that card.', [$x, $x, $x, $o, $o, $o, $x]],
            'always' => ['Exile the top card of your library. You may play that card for as long as it remains exiled.', [$o, $o, $o, $o, $o, $o, $o]],
        ];
    }

    public function testAsLongAsItsSourceIsThere(): void
    {
        [$first, $second] = $this->top('AA');
        $source = $this->made(0, 'Artifact', '{T}: Exile the top card of your library. You may play that card until you exile another card with CARDNAME.');
        $keeper = $this->made(0, 'Artifact', '{T}: Exile the top card of your library. You may play that card for as long as you control CARDNAME.');
        $this->game->activate(0, $source, 0);
        $this->settle();
        $this->assertSame('mp', $this->how($first));
        $this->game->objects[$source]->tapped = false;
        $this->game->activate(0, $source, 0);
        $this->settle();
        $this->assertSame([null, 'mp'], [$this->how($first), $this->how($second)]);
        [$third] = $this->top('A');
        $this->game->activate(0, $keeper, 0);
        $this->settle();
        $this->assertSame('mp', $this->how($third));
        $this->does('Destroy target artifact.', ["o:{$keeper}"]);
        $this->assertSame([null, 'mp'], [$this->how($third), $this->how($second)]);
    }

    public function testOnlyOneOfThem(): void
    {
        [$one, $two, $land] = $this->top('AAL');
        $this->does('Exile the top three cards of your library. Until end of turn, you may play one of those cards.');
        $this->assertSame(['mp', 'mp', ''], array_map($this->how(...), [$one, $two, $land]));
        $this->play($two);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, null, null], [$this->zone($two), $this->how($one), $this->how($land)]);
    }

    public function testOnlySpellsOfAKind(): void
    {
        [$land, $elf, $artifact, $sorcery] = $this->top('LCAS');
        $this->lands(0, 'Forest', 2);
        $this->does('Exile the top four cards of your library. Until end of turn, you may cast noncreature spells from among those cards.');
        $this->assertSame([null, null, 'mp', 'mp'], array_map($this->how(...), [$land, $elf, $artifact, $sorcery]));
    }

    public function testManaOfAnyTypeAndTheOpponentsCards(): void
    {
        [$bolt, $land] = $this->top('RL', 1);
        $this->lands(0, 'Forest', 1);
        $this->does('Target opponent exiles the top two cards of their library. You may play those cards this turn, and mana of any type can be spent to cast them.', ['p:1']);
        $this->assertSame(['ma', '', null], [$this->how($bolt), $this->how($land), $this->how($bolt, 1)]);
        $this->play($bolt);
        $this->settle();
        $this->assertSame([23, GameObject::GRAVEYARD, true], [$this->life(0), $this->zone($bolt), in_array($bolt, $this->game->players[1]->graveyard, true)]);
        $this->game->playLand(0, $land);
        $this->assertSame([0, 1], [$this->game->objects[$land]->controller, $this->game->objects[$land]->owner]);

        // Without those words, a red spell needs red mana.
        [$other] = $this->top('R', 1);
        $this->does('Target opponent exiles the top card of their library. You may play that card this turn.', ['p:1']);
        $this->game->objects[$this->lands(0, 'Forest', 1)[0]]->tapped = false;
        $this->assertNull($this->how($other));
    }

    public function testCastNowOrNever(): void
    {
        $text = 'Exile cards from the top of your library until you exile a nonland card. You may cast that card without paying its mana cost.';
        [$land, $ox] = $this->top('LB');
        $this->does($text);
        $this->assertSame(['mf', null], [$this->how($ox), $this->how($land)]);
        $this->play($ox);
        $this->restore();
        $this->assertCount(2, $this->game->stack, 'The offer waits below it.');
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::EXILE], [$this->zone($ox), $this->zone($land)]);

        [$ox] = $this->top('B');
        $this->does($text);
        $this->assertSame('mf', $this->how($ox));
        $this->settle();
        $this->assertSame([GameObject::EXILE, null, []], [$this->zone($ox), $this->how($ox), $this->game->stack]);
    }

    public function testWhatIsNotCastGoesElsewhere(): void
    {
        $under = $this->top('L')[0];
        [$cheap, $dear, $land] = $this->top('ABL');
        $text = 'Exile the top three cards of your library. You may cast a spell with mana value 3 or less from among them without paying its mana cost. Put the rest on the bottom of your library in a random order.';
        $this->does($text);
        $this->assertSame([GameObject::EXILE, GameObject::LIBRARY, GameObject::LIBRARY], [$this->zone($cheap), $this->zone($dear), $this->zone($land)]);
        $this->assertSame(['mf', null], [$this->how($cheap), $this->how($dear)]);
        $this->settle();
        $this->assertSame([$under, $cheap], [end($this->game->players[0]->library), $this->game->players[0]->library[0]]);

        // On top of a library, looked at only.
        [$cheap, $other] = $this->top('AA');
        $this->does('Look at the top two cards of your library. You may cast a spell from among them without paying its mana cost. Put the rest on the bottom of your library in a random order.');
        $this->play($cheap);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, $other, $under], [$this->zone($cheap), $this->game->players[0]->library[0], end($this->game->players[0]->library)]);
    }

    /** @dataProvider revealed */
    public function testTheTopCardCastFromThere(string $kind, bool $cast, string $zone): void
    {
        [$card, $next] = $this->top($kind.'L');
        $this->does("Reveal the top card of your library. If it's a creature card, you may cast it without paying its mana cost. If you don't cast it, put it into your hand.");
        $this->assertSame($cast, $this->how($card) === 'mf');
        if ($cast) {
            $this->play($card);
        }
        $this->settle();
        $this->assertSame([$zone, $next], [$this->zone($card), end($this->game->players[0]->library)]);
        $this->assertNotContains($card, $this->game->players[0]->library);
    }

    public static function revealed(): array
    {
        return ['cast' => ['B', true, GameObject::BATTLEFIELD], 'another kind' => ['A', false, GameObject::HAND]];
    }

    public function testACardInAGraveyardIsExiledAfterwards(): void
    {
        [$gain] = $this->cards('S', GameObject::GRAVEYARD);
        $this->does('You may cast target sorcery card from your graveyard without paying its mana cost. If that spell would be put into your graveyard, exile it instead.', ["o:{$gain}"]);
        $this->assertSame('mf', $this->how($gain));
        $this->play($gain);
        $this->settle();
        $this->assertSame([24, GameObject::EXILE], [$this->life(0), $this->zone($gain)]);

        // An opponent's, which goes back there.
        [$theirs] = $this->cards('S', GameObject::GRAVEYARD, 1);
        $this->does("You may cast target instant or sorcery card from an opponent's graveyard without paying its mana cost.", ["o:{$theirs}"]);
        $this->play($theirs);
        $this->settle();
        $this->assertSame([28, true], [$this->life(0), in_array($theirs, $this->game->players[1]->graveyard, true)]);
    }

    public function testMilledCards(): void
    {
        [$card, $below] = $this->top('AA');
        [$old] = $this->cards('A', GameObject::GRAVEYARD);
        $this->does('Mill a card. You may play that card this turn.');
        $this->assertSame([GameObject::GRAVEYARD, 'mp', null, null], [$this->zone($card), $this->how($card), $this->how($old), $this->how($below)]);
        $this->later(1);
        $this->game->priority = 0;
        $this->assertNull($this->how($card));
    }

    public function testACardTheOwnerMayStillPlayForMore(): void
    {
        [$bolt, $land] = $this->cards('RL', GameObject::HAND, 1);
        $text = "Look at target opponent's hand. You may exile a nonland card from it. For as long as that card remains exiled, its owner may play it. A spell cast this way costs {2} more to cast.";
        $this->does($text, ['p:1']);
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([0, [$bolt], true], [$choice['seat'], $choice['cards'], $choice['may']]);
        $this->assertStringNotContainsString($this->game->objects[$bolt]->name(), implode(' ', $this->game->log));
        $this->game->discard(0, [$bolt]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::HAND], [$this->zone($bolt), $this->zone($land)]);
        $this->lands(1, 'Mountain', 2);
        $this->game->priority = 1;
        $this->assertSame([null, null], [$this->how($bolt), $this->how($bolt, 1)]);
        $this->lands(1, 'Mountain', 1);
        $this->assertSame([null, 'mp'], [$this->how($bolt), $this->how($bolt, 1)]);
        $this->play($bolt, 1);
        $this->settle();
        $this->assertSame([23, 3], [$this->life(1), count(array_filter($this->game->battlefield, fn (int $id) => $this->game->objects[$id]->tapped))]);
        // Nothing has to be exiled.
        $this->cards('R', GameObject::HAND, 1);
        $this->does($text, ['p:1']);
        $this->game->discard(0, []);
        $this->settle();
        $this->assertCount(2, $this->game->players[1]->hand);
    }

    public function testAPlayerExilesFromTheirHand(): void
    {
        [$bolt, $land, $elf] = $this->cards('RLC', GameObject::HAND, 1);
        $this->does('Target opponent exiles two cards from their hand.', ['p:1']);
        $this->assertSame(1, $this->game->choiceAwaiting()['seat']);
        $this->game->discard(1, [$land, $elf]);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), [$bolt, $land, $elf]));
        // The last one leaves nothing to choose.
        $this->does('Each opponent exiles a card from their hand.');
        $this->assertSame([GameObject::EXILE, []], [$this->zone($bolt), $this->game->players[1]->graveyard]);
    }

    public function testFaceDownCardsAreNotNamed(): void
    {
        [$one, $two] = $this->top('AR', 1);
        $this->lands(0, 'Forest', 1);
        $this->does("Look at the top two cards of target opponent's library, exile one of them face down, then put the rest on the bottom of that library in a random order. You may cast that card for as long as it remains exiled, and mana of any type can be spent to cast that spell.", ['p:1']);
        $this->game->take(0, [$two]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, $one, 'ma'], [$this->zone($two), $this->game->players[1]->library[0], $this->how($two)]);
        $this->assertStringNotContainsString($this->game->objects[$two]->name(), implode(' ', $this->game->log));
    }

    public function testCardsExiledWithAPermanent(): void
    {
        [$mine, $other] = $this->cards('CC', GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 2);
        $digger = $this->made(0, 'Artifact', "{0}: Exile target card from a graveyard.\nDuring your turn, you may cast creature spells from among cards you own exiled with CARDNAME. If you cast a spell this way, that creature enters with a finality counter on it.");
        $this->game->activate(0, $digger, 0, ["o:{$mine}"]);
        $this->settle();
        $this->does('Exile target card from a graveyard.', ["o:{$other}"]);
        $this->assertSame(['mp', null], [$this->how($mine), $this->how($other)]);
        $this->play($mine);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($mine), $this->game->objects[$mine]->counter('finality')]);
    }

    public function testFromTheTopOfALibrary(): void
    {
        [$elf, $land, $artifact] = $this->top('CLA');
        $this->made(0, 'Enchantment', 'You may play lands and cast creature spells from the top of your library.');
        $this->assertNull($this->how($elf), 'There is no mana for it.');
        $this->lands(0, 'Forest', 2);
        $this->assertSame(['mp', null], [$this->how($elf), $this->how($elf, 1)]);
        $this->play($elf);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, ''], [$this->zone($elf), $this->how($land)]);
        $this->game->playLand(0, $land);
        $this->restore();
        $this->assertSame([GameObject::BATTLEFIELD, null], [$this->zone($land), $this->how($artifact)]);
        $this->assertSame($artifact, end($this->game->players[0]->library));
    }

    public function testOnceEachTurnFromAGraveyard(): void
    {
        [$one, $two, $land] = $this->cards('AAL', GameObject::GRAVEYARD);
        $this->made(0, 'Enchantment', 'Once during each of your turns, you may cast an artifact spell from your graveyard. If a spell cast this way would be put into your graveyard, exile it instead.');
        $this->assertSame(['mp', 'mp', null], array_map($this->how(...), [$one, $two, $land]));
        $this->play($one);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, null], [$this->zone($one), $this->how($two)]);
        $this->later(1);
        $this->game->priority = 0;
        $this->assertNull($this->how($two), "Not in an opponent's turn.");
        $this->game->priority = 1;
        $this->later(1);
        $this->assertSame('mp', $this->how($two));
    }

    /**
     * @dataProvider selves
     *
     * @param int[] $left Lands left untapped, life, cards in hand.
     */
    public function testItsOwnGraveyard(string $text, string $how, array $left, int $counters = 0): void
    {
        $card = $this->made(0, 'Creature — Zombie', $text, ['manaCost' => '{4}{B}', 'manaValue' => 5.0], GameObject::GRAVEYARD);
        $this->assertNull($this->how($card));
        $lands = $this->lands(0, 'Swamp', 5);
        $this->cards('LL', GameObject::HAND);
        $this->assertSame([$how, null], [$this->how($card), $this->how($card, 1)]);
        $this->play($card);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, $counters], [$this->zone($card), array_sum($this->game->objects[$card]->counters)]);
        $this->assertSame($left, [count(array_filter($lands, fn (int $id) => ! $this->game->objects[$id]->tapped)), $this->life(0), count($this->game->players[0]->hand)]);
    }

    public static function selves(): array
    {
        return [
            'for its cost' => ['You may cast CARDNAME from your graveyard.', 'mp', [0, 20, 2]],
            'and more' => ['You may cast CARDNAME from your graveyard by paying 3 life and discarding a card in addition to paying its other costs.', 'mp', [0, 17, 1]],
            'for another cost' => ['You may cast CARDNAME from your graveyard by paying {1}{B} rather than paying its mana cost. If you do, it enters with two +1/+1 counters on it.', 'mc{1}{B}', [3, 20, 2], 2],
            'from exile, too' => ['You may cast CARDNAME from your graveyard or from exile.', 'mp', [0, 20, 2]],
        ];
    }

    public function testOnlyWhileAConditionHolds(): void
    {
        $card = $this->made(0, 'Creature — Zombie', 'You may cast CARDNAME from your graveyard as long as you control a Zombie.', [], GameObject::GRAVEYARD);
        $this->assertNull($this->how($card));
        $this->made(0, 'Creature — Zombie');
        $this->assertSame('mp', $this->how($card));
        $this->game->objects[$card]->controller = 0;
        // It says nothing about where else it is.
        $hidden = $this->made(0, 'Creature — Zombie', 'You may cast CARDNAME from exile.', [], GameObject::GRAVEYARD);
        $this->assertNull($this->how($hidden));
    }

    public function testLifeInsteadOfMana(): void
    {
        [$ox, $land] = $this->top('BL');
        $this->made(0, 'Artifact', 'You may play lands and cast spells from the top of your library. If you cast a spell this way, pay life equal to its mana value rather than pay its mana cost.');
        $this->assertSame('mf', $this->how($ox));
        $this->play($ox);
        $this->settle();
        $this->assertSame([15, GameObject::BATTLEFIELD, ''], [$this->life(0), $this->zone($ox), $this->how($land)]);
        $this->game->players[0]->life = 4;
        [$ox] = $this->top('B');
        $this->assertNull($this->how($ox), 'Four life pays for no Ox.');
    }

    public function testAGameSavedBeforeThis(): void
    {
        [$card, $below] = $this->top('AA');
        $this->does('Exile the top card of your library. You may play it this turn.');
        $saved = $this->saved();
        foreach ($saved['objects'] as &$object) {
            unset($object['exiledWith'], $object['playedWith']);
            if ($object['id'] === $card) {
                unset($object['mayPlay']);
                $object = ['exiledBy' => 'impulse', 'exiledOn' => $this->game->turn, 'playableFrom' => 0] + $object;
            }
        }
        unset($object);
        array_splice($saved['handled'], 5);
        $this->game = Game::fromArray($saved);
        $this->assertSame('mp', $this->how($card));

        // The ability itself, still on the stack.
        $relic = $this->made(0, 'Artifact', '{0}: Exile the top card of your library. You may play that card this turn.');
        $this->game->activate(0, $relic, 0);
        $saved = $this->saved();
        $saved['stack'][0]['effects'] = [['type' => 'impulse', 'amount' => 1, 'until' => 'next']];
        $this->game = Game::fromArray($saved);
        $this->resolveOne();
        $this->assertSame([GameObject::EXILE, 'next turn'], [$this->zone($below), $this->game->objects[$below]->mayPlay[0]['lasts']]);
    }

    public function testBrokenSaves(): void
    {
        [$card] = $this->top('A');
        $this->does('Exile the top card of your library. You may play it this turn.');
        foreach ([['by' => 7], ['lasts' => null], ['source' => 'x'], ['until' => 'soon']] as $broken) {
            $saved = $this->saved();
            foreach ($saved['objects'] as $key => $object) {
                if ($object['id'] === $card) {
                    $saved['objects'][$key]['mayPlay'][0] = $broken + $object['mayPlay'][0];
                }
            }
            try {
                Game::fromArray($saved);
                $this->fail(json_encode($broken));
            } catch (GameException $e) {
                $this->assertSame('Invalid saved permission to play a card.', $e->getMessage());
            }
        }
    }

    /** @dataProvider unread */
    public function testWhatIsNotRead(string $type, string $text): void
    {
        $this->assertNotSame([], (new CardDefinition(['name' => 'Nobody', 'type' => $type, 'text' => $text, 'manaCost' => '{0}', 'power' => '1', 'toughness' => '1']))->unsupported);
    }

    public static function unread(): array
    {
        return [
            'nothing was exiled' => ['Instant', 'You may play that card this turn.'],
            'colorless mana only' => ['Instant', 'Exile target creature. You may cast that card for as long as it remains exiled, and you may spend colorless mana as though it were mana of any color to cast that spell.'],
            'later from a library' => ['Instant', 'Reveal the top card of your library. You may play that card this turn.'],
            'unknown price' => ['Creature — Elf', 'You may cast CARDNAME from your graveyard by singing in addition to paying its other costs.'],
            'unknown condition' => ['Creature — Elf', 'You may cast CARDNAME from your graveyard if the moon is full.'],
        ];
    }
}
