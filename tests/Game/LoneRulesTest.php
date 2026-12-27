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

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/** More cards with a rule that hardly any other card has, each played out. */
final class LoneRulesTest extends CopyTestCase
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

    /** Casts a free spell of a seat at targets, which may be players. */
    private function casts(string $text, array $targets = [], int $x = 0, array $more = [], int $seat = 0): int
    {
        $id = $this->made($seat, 'Sorcery', $text, $more, GameObject::HAND);
        $this->game->cast($seat, $id, $x, $targets);
        $this->settle();

        return $id;
    }

    private function keepsOnTop(): void
    {
        $this->assertSame('scry', $this->game->decision(0));
        $this->game->arrange(0, []);
        $this->settle();
    }

    /** Sakashima the Impostor: what it copies has its name and its ability. */
    public function testAnImpostorKeepsItsNameAndReturns(): void
    {
        $bear = $this->bear(1, 'Bear', 'Flying');
        $this->lands(0, 'Island', 4);
        $clone = $this->clones($bear, 'You may have CARDNAME enter as a copy of any creature on the battlefield, except its name is CARDNAME, it\'s legendary in addition to its other types, and it has "{2}{U}{U}: Return CARDNAME to its owner\'s hand at the beginning of the next end step."', 0, 'Legendary Creature — Human Rogue', ['name' => 'Sakashima']);
        $this->assertSame('Sakashima 2/2 G Legendary Creature — Bear', $this->is($clone));
        $this->assertTrue($this->game->hasKeyword($clone, 'flying'));
        $this->uses($clone->id);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($clone->id));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($clone->id));
    }

    private const string GAMBIT = 'Flip a coin until you lose a flip or choose to stop flipping. If you lose a flip, CARDNAME has no effect. If you win one or more flips, CARDNAME deals 3 damage to target creature. If you win two or more flips, CARDNAME deals 6 damage to each opponent. If you win three or more flips, draw nine cards and untap all lands you control.';

    /** Fiery Gambit: stopping keeps what was won, and one lost flip loses all of it. */
    public function testFlippingUntilStoppingOrLosing(): void
    {
        foreach ([[['heads', 'heads', 'heads'], ['accept', 'accept', 'decline'], 14, 9, GameObject::GRAVEYARD], [['heads', 'heads'], ['accept', 'decline'], 14, 0, GameObject::GRAVEYARD],
            [['heads'], ['decline'], 20, 0, GameObject::GRAVEYARD], [['heads', 'heads', 'tails'], ['accept', 'accept'], 20, 0, GameObject::BATTLEFIELD], [['tails'], [], 20, 0, GameObject::BATTLEFIELD]] as [$coins, $answers, $life, $drawn, $zone]) {
            $this->setUp();
            $bear = $this->bear(1);
            $hand = $this->inHand();
            $this->comesUp($coins);
            $this->casts(self::GAMBIT, ["o:{$bear}"]);
            array_map($this->says(...), $answers);
            $this->assertSame([$life, $drawn, $zone], [$this->life(1), $this->inHand() - $hand, $this->zone($bear)], implode(' ', $coins));
        }
    }

    /** Mana Clash: until both coins come up heads at once. */
    public function testBothFlipUntilBothComeUpHeads(): void
    {
        $this->comesUp(['heads', 'tails', 'tails', 'tails', 'tails', 'heads', 'heads', 'heads', 'tails', 'tails']);
        $this->casts('You and target opponent each flip a coin. CARDNAME deals 1 damage to each player whose coin comes up tails. Repeat this process until both players\' coins come up heads on the same flip.', ['p:1']);
        $this->assertSame([18, 18], [$this->life(0), $this->life(1)]);
    }

    private const string CHOICE = "If X is 1, scry 1, then draw a card.\nIf X is 2, you may choose a player. They return a creature they control to its owner's hand.\nIf X is 3, create a 4/4 blue and red Elemental creature token.\nIf X is 4 or more, do all of the above.";

    /** Multiple Choice: what X says, and everything from four on. */
    public function testWhatIsDoneDependsOnX(): void
    {
        foreach ([[1, 1, 0, 0], [2, 0, 1, 0], [3, 0, 0, 1], [4, 1, 1, 1], [7, 1, 1, 1]] as [$x, $drawn, $returned, $made]) {
            $this->setUp();
            $this->lands(0, 'Island', 8);
            $small = $this->bear(1, 'Small');
            $big = $this->bear(1, 'Big', '', ['power' => '5']);
            $hand = $this->inHand();
            $this->casts(self::CHOICE, [], $x, ['manaCost' => '{X}{U}']);
            for ($i = 0; $i < 6 && ($choice = $this->game->choiceAwaiting()) !== null; $i++) {
                match ($choice['type']) {
                    'optional_cost' => $this->says('accept'),
                    'word' => $this->word('Your opponent'),
                    // They choose, not whoever cast it.
                    'sacrifice' => $this->picks([$big], 1),
                    default => $this->keepsOnTop(),
                };
            }
            $this->assertSame([$drawn, $returned, $made], [$this->inHand() - $hand, (int) ($this->zone($big) === GameObject::HAND), count($this->tokens(0))], "X is {$x}");
            $this->assertSame(GameObject::BATTLEFIELD, $this->zone($small));
        }
    }

    /** Arlinn, the Pack's Hope: both last until her controller's next turn. */
    public function testCreaturesComeWithFlashAndACounter(): void
    {
        $arlinn = $this->made(0, 'Planeswalker — Arlinn', '[+1]: Until your next turn, you may cast creature spells as though they had flash, and each creature you control enters with an additional +1/+1 counter on it.', ['loyalty' => '4']);
        [$first, $second, $third] = array_map(fn (): int => $this->bear(0, 'Late', '', ['manaCost' => '{0}'], zone: GameObject::HAND), range(0, 2));
        $this->game->cast(0, $first);
        $this->settle();
        $this->uses($arlinn);
        $theirs = $this->made(1, 'Creature — Bear', '', [], GameObject::HAND);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->cast(1, $theirs);
        $this->settle();
        $this->game->pass(1);
        $this->game->cast(0, $second);
        $this->settle();
        $this->passUntil(Step::PrecombatMain, 3);
        $this->game->cast(0, $third);
        $this->settle();
        $this->assertSame([0, 0, 1, 0], [$this->counters($first), $this->counters($theirs), $this->counters($second), $this->counters($third)]);
    }

    /** Agadeem's Awakening: no two with the same mana value, and none above X. */
    public function testReturningOneOfEachManaValue(): void
    {
        $this->lands(0, 'Swamp', 6);
        [$one, $two, $other, $four] = array_map(fn (string $cost): int => $this->bear(0, "Costs {$cost}", '', ['manaCost' => $cost], zone: GameObject::GRAVEYARD), ['{1}', '{2}', '{1}{B}', '{4}']);
        $spell = $this->made(0, 'Sorcery', 'Return from your graveyard to the battlefield any number of target creature cards that each have a different mana value X or less.', ['manaCost' => '{X}{B}{B}{B}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 3, ["o:{$two}", "o:{$other}", '-']));
        $this->rejects(fn () => $this->game->cast(0, $spell, 3, ["o:{$one}", "o:{$four}", '-']));
        $this->game->cast(0, $spell, 3, ["o:{$one}", "o:{$two}", '-']);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zonesOf($one, $two, $other, $four));
    }

    /** Spry and Mighty: the difference is the one there was before they grew. */
    public function testDrawingTheDifferenceInPower(): void
    {
        [$small, $big, $other] = [$this->bear(0), $this->bear(0, 'Big', '', ['power' => '5', 'toughness' => '5']), $this->bear(0, 'Other', '', ['power' => '9'])];
        $hand = $this->inHand();
        $this->casts('Choose exactly two creatures you control. You draw X cards and the chosen creatures get +X/+X and gain trample until end of turn, where X is the difference between the chosen creatures\' powers.');
        $this->rejects(fn () => $this->picks([$small]));
        $this->picks([$big, $small]);
        $power = fn (int $id): int => $this->game->power($this->game->objects[$id]);
        $this->assertSame([3, 5, 8, 9], [$this->inHand() - $hand, $power($small), $power($big), $power($other)]);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$small], 'trample'));
    }

    private const string DETOUR = 'The owner of target spell, nonland permanent, or card in a graveyard puts it on their choice of the top or bottom of their library.';

    /** Endless Detour: whatever it is, its owner says where in the library it goes. */
    public function testItsOwnerPutsItOnTopOrOnTheBottom(): void
    {
        foreach ([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::STACK] as $from) {
            foreach (['top', 'bottom'] as $end) {
                $this->setUp();
                $theirs = $this->bear(1, 'Theirs', '', ['manaCost' => '{0}'], zone: $from === GameObject::STACK ? GameObject::HAND : $from);
                $detour = $this->made(0, 'Instant', self::DETOUR, [], GameObject::HAND);
                $aim = "o:{$theirs}";
                if ($from === GameObject::STACK) {
                    $this->passUntil(Step::PrecombatMain, 2);
                    $this->game->cast(1, $theirs);
                    $this->game->pass(1);
                    $aim = 's:'.$this->game->stack[0]['id'];
                }
                $this->game->cast(0, $detour, 0, [$aim]);
                $this->settle();
                $this->word($end, 1);
                $library = $this->game->players[1]->library;
                $this->assertSame([$theirs, GameObject::LIBRARY], [$end === 'top' ? end($library) : $library[0], $this->zone($theirs)], "{$from} {$end}");
            }
        }
        $this->setUp();
        $land = $this->lands(1, 'Forest', 1)[0] ?? $this->game->permanents(1)[0]->id;
        $detour = $this->made(0, 'Instant', self::DETOUR, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $detour, 0, ["o:{$land}"]));
    }

    /** Abandoned Sarcophagus: cycled cards are buried and can be cast; any other way they are exiled. */
    public function testOnlyCycledCardsStayInTheGraveyard(): void
    {
        $this->made(0, 'Artifact', "You may cast spells that have a cycling ability from your graveyard.\nIf a card that has a cycling ability would be put into your graveyard from anywhere and it wasn't cycled, exile it instead.");
        [$cycled, $discarded, $cast] = array_map(fn (): int => $this->bear(0, 'Cycler', 'Cycling {0}', ['manaCost' => '{0}'], zone: GameObject::HAND), range(0, 2));
        $theirs = $this->bear(1, 'Cycler', 'Cycling {0}');
        $plain = $this->bear(0, 'Plain');
        $this->game->cycle(0, $cycled);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($cycled));
        $this->game->cast(0, $cast);
        $this->settle();
        $this->does('Destroy all creatures.');
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD, GameObject::GRAVEYARD], $this->zonesOf($cast, $theirs, $plain));
        $this->assertNull($this->how($plain));
        $this->game->cast(0, $cycled, 0, [], $this->how($cycled));
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($cycled));
        $this->dies($cycled);
        $this->does('Discard a card.');
        $this->game->discard(0, [$discarded]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], $this->zonesOf($cycled, $discarded));
    }

    /** Psychotic Episode: the top card of the library is one of those there are to choose from. */
    public function testTheTopCardIsSeenWithTheHand(): void
    {
        $text = 'Target player reveals their hand and the top card of their library. You choose a card revealed this way. That player puts the chosen card on the bottom of their library.';
        foreach ([true, false] as $top) {
            $this->setUp();
            $this->emptyHand(1);
            $held = $this->bear(1, 'Held', zone: GameObject::HAND);
            [$below, $first] = $this->onTop(1, ['Below'], ['First']);
            $this->casts($text, ['p:1']);
            $choice = $this->game->choiceAwaiting();
            $this->assertEqualsCanonicalizing([$held, $first], $choice['eligible']);
            $this->rejects(fn () => $this->game->take(0, [$below]));
            $this->takes([$top ? $first : $held]);
            $library = $this->game->players[1]->library;
            $this->assertSame([$top ? $first : $held, $top ? $below : $first, $top ? 1 : 0], [$library[0], end($library), $this->inHand(1)]);
        }
    }

    /** Booby Trap: it sees every card the opponent draws, and goes off once. */
    public function testATrapForTheNamedCard(): void
    {
        [$bomb, $dud] = $this->onTop(1, ['Bomb'], ['Dud']);
        $this->onTop(0, ['Bomb']);
        $trap = $this->does("As CARDNAME enters, choose an opponent and a card name other than a basic land card name.\nThe chosen player reveals each card they draw.\nWhen the chosen player draws a card with the chosen name, sacrifice CARDNAME. If you do, CARDNAME deals 10 damage to that player.", [], 0, ['name' => 'Trap'], 'Artifact');
        $this->word('Bomb');
        $this->does('Draw a card.');
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([GameObject::BATTLEFIELD, 20], [$this->zone($trap), $this->life(1)]);
        $this->passUntil(Step::PrecombatMain, 4);
        $this->assertSame([GameObject::GRAVEYARD, 10, GameObject::HAND], [$this->zone($trap), $this->life(1), $this->zone($bomb)]);
        $this->assertSame(GameObject::HAND, $this->zone($dud));
    }

    /** Grim Reminder: what it found is not taken, and only spells of this turn with its name count. */
    public function testFindingWhatTheyCast(): void
    {
        foreach (['Same' => 14, 'Other' => 20] as $name => $life) {
            $this->setUp();
            [$found] = $this->onTop(0, ['Same']);
            $spell = $this->bear(1, $name, '', ['manaCost' => '{0}'], zone: GameObject::HAND);
            $this->passUntil(Step::PrecombatMain, 2);
            $this->game->cast(1, $spell);
            $this->settle();
            $this->game->pass(1);
            $this->game->cast(0, $this->made(0, 'Instant', 'Search your library for a nonland card and reveal it. Each opponent who cast a spell this turn with the same name as that card loses 6 life. Then shuffle.', [], GameObject::HAND));
            $this->settle();
            $this->finds($found);
            $this->assertSame([$life, GameObject::LIBRARY], [$this->life(1), $this->zone($found)]);
        }
    }

    /** Thieves' Auction: everybody in turn takes one, whoever had it, until all are taken. */
    public function testTakingTurnsWithAllThatWasExiled(): void
    {
        [$mine, $other] = [$this->bear(0, 'Mine'), $this->bear(0, 'Other')];
        [$theirs, $best, $last] = [$this->bear(1, 'Theirs'), $this->bear(1, 'Best'), $this->made(1, 'Artifact')];
        $this->casts('Exile all nontoken permanents. Starting with you, each player chooses one of the exiled cards and puts it onto the battlefield tapped under their control. Repeat this process until all cards exiled this way have been chosen.');
        $this->rejects(fn () => $this->game->take(1, [$mine]));
        $this->takes([$best]);
        $this->rejects(fn () => $this->game->take(1, [$best]));
        $this->takes([$mine], 1);
        $this->takes([$theirs]);
        $this->takes([$last], 1);
        $this->assertNull($this->game->choiceAwaiting());
        $who = fn (int $id): array => [$this->zone($id), $this->game->objects[$id]->controller, $this->game->objects[$id]->tapped];
        foreach ([$best => 0, $mine => 1, $theirs => 0, $last => 1, $other => 0] as $id => $seat) {
            $this->assertSame([GameObject::BATTLEFIELD, $seat, true], $who($id));
        }
    }

    /** Struggle for Sanity: they keep every other card, and choose first. */
    public function testTakingTurnsWithTheirHand(): void
    {
        $this->emptyHand(1);
        [$kept, $lost, $saved] = array_map(fn (string $name): int => $this->bear(1, $name, zone: GameObject::HAND), ['Kept', 'Lost', 'Saved']);
        $this->casts('Target opponent reveals their hand. That player exiles a card from it, then you exile a card from it. Repeat this process until all cards in that hand have been exiled. That player returns the cards they exiled this way to their hand and puts the rest into their graveyard.', ['p:1']);
        $this->rejects(fn () => $this->game->take(0, [$kept]));
        $this->takes([$kept], 1);
        $this->rejects(fn () => $this->game->take(0, [$kept]));
        $this->takes([$lost]);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame([GameObject::HAND, GameObject::GRAVEYARD, GameObject::HAND], $this->zonesOf($kept, $lost, $saved));
    }

    /** Signal the Clans: three different ones or none, and chance takes one of them. */
    public function testChanceTakesOneOfThree(): void
    {
        $cards = $this->onTop(0, ['One'], ['Two'], ['Three'], ['Three']);
        $hand = $this->inHand();
        $text = 'Search your library for three creature cards and reveal them. If you reveal three cards with different names, choose one of them at random and put that card into your hand. Shuffle the rest into your library.';
        $this->casts($text);
        [$one, $two, , $three] = $cards;
        $this->assertNotContains($cards[2], $this->game->choiceAwaiting()['eligible']);
        $this->rejects(fn () => $this->game->take(0, [$one, $two]));
        $this->takes([$one, $two, $three]);
        $this->assertSame(1, $this->inHand() - $hand);
        $this->assertCount(1, array_filter([$one, $two, $three], fn (int $id) => $this->zone($id) === GameObject::HAND));
        $this->casts($text);
        $this->takes([]);
        $this->assertSame(1, $this->inHand() - $hand);
    }

    /** Has an opponent's spell answered, and passes to it. */
    private function answers(string $text, string $spell = 'Draw a card.'): int
    {
        $this->passUntil(Step::PrecombatMain, 2);
        $theirs = $this->made(1, 'Sorcery', $spell, ['name' => 'Answered'], GameObject::HAND);
        $this->game->cast(1, $theirs);
        $this->game->pass(1);
        $this->game->cast(0, $this->made(0, 'Instant', $text, [], GameObject::HAND), 0, ['s:'.$this->game->stack[0]['id']]);
        // What they may cast waits for them only until something else resolves.
        $this->resolveOne();
        $this->restore();

        return $theirs;
    }

    /** Spellshift: whoever cast the countered spell casts what they reveal, and shuffles. */
    public function testTheirControllerCastsAnotherInstead(): void
    {
        [$next, $land] = $this->onTop(1, ['Next', 'Sorcery', 'You gain 5 life.', ['manaCost' => '{7}']], ['Land', 'Land'], ['Drawn']);
        $theirs = $this->answers('Counter target instant or sorcery spell. Its controller reveals cards from the top of their library until they reveal an instant or sorcery card. That player may cast that card without paying its mana cost. Then the player shuffles.');
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($theirs));
        $this->assertNull($this->how($next));
        $this->game->cast(1, $next, 0, [], $this->how($next, 1));
        $this->settle();
        $this->assertSame([25, 20, GameObject::GRAVEYARD, GameObject::LIBRARY], [$this->life(1), $this->life(0), ...$this->zonesOf($next, $land)]);
    }

    /** Tibalt's Trickery: some cards milled by chance, then another card than the one countered. */
    public function testAnotherNameThanTheCountered(): void
    {
        $this->onTop(1, ['Next', 'Sorcery', 'You gain 5 life.', ['manaCost' => '{7}']], ...array_fill(0, 4, ['Answered', 'Sorcery', 'You gain 1 life.']));
        [$size, $exiled] = [count($this->game->players[1]->library), $this->game->exile];
        $theirs = $this->answers('Counter target spell. Choose 1, 2, or 3 at random. Its controller mills that many cards, then exiles cards from the top of their library until they exile a nonland card with a different name than that spell. They may cast that card without paying its mana cost. Then they put the exiled cards on the bottom of their library in a random order.');
        $next = array_values(array_filter($this->game->exile, fn (int $id) => $this->game->objects[$id]->name() === 'Next'))[0];
        // The spell itself, and those that were milled.
        $milled = count($this->game->players[1]->graveyard) - 1;
        $this->assertContains($milled, [1, 2, 3]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($theirs));
        $this->game->cast(1, $next, 0, [], $this->how($next, 1));
        $this->settle();
        $this->assertSame([25, $exiled, $size - $milled - 2], [$this->life(1), $this->game->exile, count($this->game->players[1]->library)]);
    }

    /** Rite of Ruin: in the order that was chosen, one of the first, two of the second and three of the third. */
    public function testSacrificingInTheChosenOrder(): void
    {
        $have = ['artifact' => [], 'creature' => [], 'land' => []];
        foreach (range(1, 4) as $_) {
            $have['artifact'][] = $this->made(1, 'Artifact');
            $have['creature'][] = $this->bear(1);
            $have['land'][] = $this->made(1, 'Land');
        }
        $this->casts('Choose an order for artifacts, creatures, and lands. Each player sacrifices one permanent of their choice of the first type, sacrifices two of their choice of the second type, then sacrifices three of their choice of the third type.');
        $this->word('lands then artifacts then creatures');
        foreach (['land' => 1, 'artifact' => 2, 'creature' => 3] as $kind => $many) {
            $this->picks(array_slice($have[$kind], 0, $many), 1);
        }
        $left = array_map(fn (array $ids): int => count(array_filter($ids, fn (int $id) => $this->zone($id) === GameObject::BATTLEFIELD)), $have);
        $this->assertSame(['artifact' => 2, 'creature' => 1, 'land' => 3], $left);
    }

    /** Vulcan Mind-Meld: each may play what they exiled from the library of the other. */
    public function testEachPlaysFromTheOtherLibrary(): void
    {
        [$mine] = $this->onTop(0, ['Mine', 'Creature — Bear', '', ['manaCost' => '{0}']]);
        [$third, $second, $first] = $this->onTop(1, ['Third'], ['Second', 'Creature — Bear', '', ['manaCost' => '{0}']], ['First', 'Land']);
        $this->casts('Target opponent looks at the top card of your library, then exiles it face down. You look at the top two cards of their library, then exile them face down. For each card exiled this way, the player who exiled it may play it for as long as it remains exiled. Mana of any type can be spent to cast spells this way.', ['p:1']);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::EXILE, GameObject::LIBRARY], $this->zonesOf($mine, $first, $second, $third));
        $this->assertSame('face down', $this->game->objects[$first]->exiledBy);
        $this->assertNull($this->how($mine));
        $this->game->cast(0, $second, 0, [], $this->how($second));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($second), $this->game->objects[$second]->controller]);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertNull($this->how($first, 1));
        $this->game->cast(1, $mine, 0, [], $this->how($mine, 1));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($mine), $this->game->objects[$mine]->controller]);
    }

    /** Tunnel Vision: everything above the named card is buried, or it is all shuffled. */
    public function testDiggingDownToTheNamedCard(): void
    {
        $text = 'Choose a card name. Target player reveals cards from the top of their library until a card with that name is revealed. If it is, that player puts the rest of the revealed cards into their graveyard and puts the card with the chosen name on top of their library. Otherwise, the player shuffles.';
        foreach (['Deep' => 2, 'Missing' => 0] as $name => $buried) {
            $this->setUp();
            [$deep] = $this->onTop(1, ['Deep'], ['Above'], ['Above']);
            $size = count($this->game->players[1]->library);
            $this->casts($text, ['p:1']);
            $this->word($name);
            $library = $this->game->players[1]->library;
            $this->assertSame([$buried, $size - $buried], [count($this->game->players[1]->graveyard), count($library)]);
            if ($buried > 0) {
                $this->assertSame($deep, end($library));
            }
        }
    }

    /** Winnowing: each is compared to the one that was chosen of the same player. */
    public function testOnlyTheChosenAndItsKinStay(): void
    {
        $make = fn (int $seat, string $type): int => $this->made($seat, "Creature — {$type}");
        [$elf, $druid, $goblin] = [$make(0, 'Elf'), $make(0, 'Elf Druid'), $make(0, 'Goblin')];
        [$theirGoblin, $theirElf, $shifter] = [$make(1, 'Goblin'), $make(1, 'Elf'), $this->made(1, 'Creature — Shapeshifter', 'Changeling')];
        $this->casts("Convoke\nFor each player, you choose a creature that player controls. Then each player sacrifices all other creatures they control that don't share a creature type with the chosen creature they control.");
        $this->picks([$elf]);
        $this->picks([$theirGoblin]);
        [$there, $gone] = [GameObject::BATTLEFIELD, GameObject::GRAVEYARD];
        $this->assertSame([$there, $there, $gone, $there, $gone, $there], $this->zonesOf($elf, $druid, $goblin, $theirGoblin, $theirElf, $shifter));
    }

    /** Hand of Vecna: as much life as there are cards in the hand, and either creature grows. */
    public function testAHandForCardsInHand(): void
    {
        [$bear, $vecna, $other] = [$this->bear(0), $this->bear(0, 'Vecna'), $this->bear(0, 'Other')];
        $this->emptyHand();
        $this->bear(0, 'Held', zone: GameObject::HAND);
        $this->bear(0, 'Held', zone: GameObject::HAND);
        $hand = $this->made(0, 'Legendary Artifact — Equipment', "At the beginning of combat on your turn, equipped creature or a creature you control named Vecna gets +X/+X until end of turn, where X is the number of cards in your hand.\nEquip—Pay 1 life for each card in your hand.\nEquip {2}");
        $this->uses($hand, 0, [$bear], 0, 2);
        $this->assertSame([18, $bear], [$this->life(0), $this->game->objects[$hand]->attachedTo]);
        $this->passUntil(Step::BeginCombat);
        $this->settle();
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$other]));
        $this->picks([$vecna]);
        $this->assertSame([2, 4, 2], array_map(fn (int $id): int => $this->game->power($this->game->objects[$id]), [$bear, $vecna, $other]));
    }

    /** Volcano Hellion: its controller names the damage, and its echo is their life total. */
    public function testAsMuchDamageAsItsControllerLikes(): void
    {
        $theirs = $this->bear(1, 'Theirs', '', ['toughness' => '8']);
        $this->lands(0, 'Mountain', 12);
        $hellion = $this->does("CARDNAME has echo {X}, where X is your life total.\nWhen CARDNAME enters, it deals an amount of damage of your choice to you and target creature. The damage can't be prevented.", [], 0, ['toughness' => '5'], 'Creature — Hellion');
        $this->aims($theirs);
        $this->word('9');
        $this->assertSame([11, GameObject::GRAVEYARD], [$this->life(0), $this->zone($theirs)]);
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->says('accept');
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($hellion));
        $this->assertCount(11, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->tapped));
    }

    /** Sigarda's Splendor: a card for each upkeep without less life than at the last. */
    public function testDrawingWithoutLosingLife(): void
    {
        $this->does("As CARDNAME enters, note your life total.\nAt the beginning of your upkeep, draw a card if your life total is greater than or equal to the last noted life total for CARDNAME. Then note your life total.", [], 0, [], 'Enchantment');
        foreach ([[3, 0, 1], [5, -4, 0], [7, 0, 1], [9, 2, 1]] as [$turn, $life, $drawn]) {
            $this->game->players[0]->life += $life;
            $this->passUntil(Step::Upkeep, $turn);
            $hand = $this->inHand();
            $this->settle();
            $this->assertSame($drawn, $this->inHand() - $hand, "turn {$turn}");
        }
    }

    /** Gemstone Caverns: only for whoever does not start, and for another card. */
    public function testALandToBeginWith(): void
    {
        $text = "If this card is in your opening hand and you're not the starting player, you may begin the game with CARDNAME on the battlefield with a luck counter on it. If you do, exile a card from your hand.\n{T}: Add {C}. If CARDNAME has a luck counter on it, instead add one mana of any color.";
        foreach ([[1, 'accept'], [1, 'decline'], [0, null]] as [$seat, $says]) {
            $deck = array_fill(0, 27, self::card('Forest'));
            for ($n = 0; $n === 0 || $this->game->startingPlayer !== 0; $n++) {
                $this->game = Game::start('caverns', [['id' => '1', 'name' => 'Alice', 'cards' => $deck], ['id' => '2', 'name' => 'Bob', 'cards' => $deck]], "caverns-{$n}");
            }
            $this->game->setAutoPass(0, false);
            $this->game->setAutoPass(1, false);
            $this->emptyHand($seat);
            $land = $this->made($seat, 'Legendary Land', $text, ['name' => 'Caverns', 'manaCost' => ''], GameObject::HAND);
            [$paid, $kept] = [$this->bear($seat, 'Paid', zone: GameObject::HAND), $this->bear($seat, 'Kept', zone: GameObject::HAND)];
            $this->game->keep(0);
            $this->game->keep(1);
            $this->settle();
            if ($says === null) {
                $this->assertNull($this->game->choiceAwaiting());
                $this->assertSame(GameObject::HAND, $this->zone($land));

                continue;
            }
            $this->says($says, $seat);
            if ($says === 'accept') {
                $this->game->discard($seat, [$paid]);
                $this->settle();
            }
            $yes = $says === 'accept';
            $this->assertSame([$yes ? GameObject::BATTLEFIELD : GameObject::HAND, $yes ? GameObject::EXILE : GameObject::HAND, GameObject::HAND], $this->zonesOf($land, $paid, $kept));
            $this->assertSame($yes ? 1 : 0, $this->counters($land, 'luck'));
        }
    }
}
