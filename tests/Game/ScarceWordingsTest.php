<?php

declare(strict_types=1);

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Wordings of one or two cards each, played out.
 *
 * @covers \MTGPocket\Game\TextParser
 * @covers \MTGPocket\Game\WordingText
 * @covers \MTGPocket\Game\DoneByText
 * @covers \MTGPocket\Game\LaterText
 * @covers \MTGPocket\Game\PlayText
 */
final class ScarceWordingsTest extends CopyTestCase
{
    private function counters(int $id, string $kind = '+1/+1'): int
    {
        return $this->game->objects[$id]->counter($kind);
    }

    private function says(string $option, int $seat = 0): void
    {
        $this->assertSame('optional_cost', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseOptional($seat, 'optional_cost', $this->game->choiceAwaiting()['id'], $option);
        $this->settle();
    }

    private function word(string $word, int $seat = 0): void
    {
        $this->assertSame('word', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseWord($seat, $this->game->choiceAwaiting()['id'], $word);
        $this->settle();
    }

    /** @param int[] $ids */
    private function takes(array $ids, int $seat = 0): void
    {
        $this->game->take($seat, $ids);
        $this->settle();
    }

    /** @param int[] $ids */
    private function picks(array $ids, int $seat = 0): void
    {
        $this->assertSame('sacrifice', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->chooseSacrifice($seat, $this->game->choiceAwaiting()['id'], $ids);
        $this->settle();
    }

    private function uses(int $id, int $index = 0, array $targets = [], int $seat = 0, ?int $x = null): void
    {
        $this->game->activate($seat, $id, $index, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets), $x);
        $this->settle();
    }

    private function attacks(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    /** Chooses the targets of what waits for them. */
    private function aims(int|string ...$targets): void
    {
        $this->assertNotNull($this->game->triggerAwaitingTargets());
        $this->game->chooseTriggerTargets(0, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    /** The first way there is to cast a card now, or none. */
    private function how(int $id, int $seat = 0): ?string
    {
        return array_values(array_filter($this->game->plays($seat), fn (array $play) => $play['id'] === $id))[0]['how'] ?? null;
    }

    /** Puts cards on top of a library, the last one on top. */
    private function onTop(int $seat, array ...$cards): array
    {
        return array_map(fn (array $card) => $this->bear($seat, $card[0], $card[2] ?? '', $card[3] ?? [], $card[1] ?? 'Creature — Bear', GameObject::LIBRARY), $cards);
    }

    /** Kozilek, the Broken Reality: each of up to two players, and a card for each. */
    public function testEachOfTwoPlayersManifests(): void
    {
        $mine = [$this->bear(0, 'One', zone: GameObject::HAND), $this->bear(0, 'Two', zone: GameObject::HAND), $this->bear(0, 'Three', zone: GameObject::HAND)];
        $theirs = $this->bear(1, 'Their', zone: GameObject::HAND);
        $id = $this->made(0, 'Creature — Eldrazi', 'When you cast this spell, up to two target players each manifest two cards from their hands. For each card manifested this way, you draw a card.', [], GameObject::HAND);
        $this->game->cast(0, $id);
        $this->aims('p:0', 'p:1');
        $this->answer($mine[0]);
        $this->answer($mine[1]);
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($theirs, 1);
        }
        $this->assertTrue($this->game->objects[$mine[0]]->faceDown);
        $this->assertTrue($this->game->objects[$theirs]->faceDown);
        $this->assertCount(1 + 3, $this->game->players[0]->hand);
    }

    /** Yavimaya Dryad: under whose control, its target says. */
    public function testFoundForAnotherPlayer(): void
    {
        $this->does("When CARDNAME enters, you may search your library for a Forest card, put it onto the battlefield tapped under target player's control, then shuffle.", [], 0, ['power' => '2', 'toughness' => '1'], 'Creature — Dryad');
        $this->aims('p:1');
        $forest = $this->game->choiceAwaiting()['eligible'][0];
        $this->takes([$forest]);
        $land = $this->game->objects[$forest];
        $this->assertSame([GameObject::BATTLEFIELD, 1, 0, true], [$land->zone, $land->controller, $land->owner, $land->tapped]);
    }

    /** The Tomb of Aclazotz: what is cast with it enters otherwise; what is cast another way does not. */
    public function testWhatIsCastThisWayEntersOtherwise(): void
    {
        $tomb = $this->made(0, 'Legendary Land — Cave', '{T}: You may cast a creature spell from your graveyard this turn. If you do, it enters with a finality counter on it and is a Vampire in addition to its other types.');
        $dead = $this->bear(0, 'Dead', '', ['manaCost' => '{0}'], zone: GameObject::GRAVEYARD);
        $hand = $this->bear(0, 'Held', '', ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->uses($tomb);
        foreach ([$dead, $hand] as $id) {
            $this->game->cast(0, $id, 0, [], $this->how($id));
            $this->settle();
        }
        $this->assertSame([1, 0], [$this->counters($dead, 'finality'), $this->counters($hand, 'finality')]);
        $this->assertSame([true, false], array_map(fn (int $id) => in_array('Vampire', $this->game->objects[$id]->definition()->subtypes, true), [$dead, $hand]));
    }

    /** Last Light of Durin's Day: in hand or library, and the library is shuffled when it was searched. */
    public function testSixQuestCounters(): void
    {
        $light = $this->made(0, 'Enchantment', "Whenever a Mountain you control enters, put a quest counter on CARDNAME. If it has six or more quest counters on it, sacrifice it. If you do, search your hand and/or library for a Dragon card and put it onto the battlefield. If you search your library this way, shuffle.");
        $this->game->objects[$light]->addCounters('quest', 4);
        $dragon = $this->bear(0, 'Dragon', '', [], 'Creature — Dragon', GameObject::HAND);
        foreach ([5, 6] as $n) {
            $this->does('Put target land card from your graveyard onto the battlefield.', [$this->made(0, 'Basic Land — Mountain', '', ['name' => 'Mountain'], GameObject::GRAVEYARD)]);
            if ($n === 5) {
                $this->assertSame([5, GameObject::BATTLEFIELD], [$this->counters($light, 'quest'), $this->zone($light)]);
            }
        }
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($light));
        $this->takes([$dragon]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($dragon));
    }

    /** Will Riker, First in the Field: only the lands, and only at the end of the turn. */
    public function testThoseLandsAreSacrificedLater(): void
    {
        $this->made(0, 'Legendary Creature — Human', 'At the beginning of combat on your turn, reveal cards from the top of your library until you reveal two land cards. Put those land cards onto the battlefield and the rest on the bottom of your library in a random order. Sacrifice those lands at the beginning of your next end step.');
        [$under, $land, $bear, $top] = $this->onTop(0, ['Under'], ['Mountain', 'Basic Land — Mountain'], ['Bear'], ['Island', 'Basic Land — Island']);
        $own = $this->lands(0, 'Forest', 1)[0];
        $this->passUntil(Step::DeclareAttackers);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::LIBRARY, GameObject::LIBRARY], array_map($this->zone(...), [$land, $top, $bear, $under]));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, GameObject::LIBRARY, GameObject::BATTLEFIELD], array_map($this->zone(...), [$land, $top, $bear, $own]));
    }

    /** Thief of Existence: with something exiled, it has what it says it gains, once; with nothing, not. */
    public function testWhatItGainsAsItIsCast(): void
    {
        foreach ([true, false] as $exiled) {
            $relic = $this->made(1, 'Artifact', '', ['manaCost' => '{2}']);
            $id = $this->made(0, 'Creature — Eldrazi', 'When you cast this spell, exile up to one target noncreature, nonland permanent an opponent controls with mana value 4 or less. If you do, CARDNAME gains "When this creature leaves the battlefield, target opponent draws a card."', [], GameObject::HAND);
            $this->game->cast(0, $id);
            $this->aims($exiled ? $relic : '-');
            $this->assertSame($exiled ? GameObject::EXILE : GameObject::BATTLEFIELD, $this->zone($relic));
            $this->assertSame(GameObject::BATTLEFIELD, $this->zone($id));
            $this->does('Destroy target creature.', [$id]);
            $this->assertCount(1, $this->game->players[1]->hand);
        }
    }

    /** Arcbond: as much as it was dealt, to all others and both players. */
    public function testItDealsThatMuchToAllOthers(): void
    {
        $one = $this->bear(0, 'One', '', ['power' => '0', 'toughness' => '9']);
        $other = $this->bear(1, 'Other', '', ['toughness' => '9']);
        $this->does('Choose target creature. Whenever that creature is dealt damage this turn, it deals that much damage to each other creature and each player.', [$one], 0, [], 'Instant');
        $this->does('CARDNAME deals 3 damage to target creature.', [$one]);
        $this->assertSame([3, 3, 17, 17], [$this->game->objects[$one]->damage, $this->game->objects[$other]->damage, $this->life(0), $this->life(1)]);
        $this->does('CARDNAME deals 1 damage to target creature.', [$other]);
        $this->assertSame([3, 4, 17], [$this->game->objects[$one]->damage, $this->game->objects[$other]->damage, $this->life(0)]);
    }

    /** Merieke Ri Berit: as it untaps or leaves, whichever is first, and without regeneration. */
    public function testDestroyedOnceItUntapsOrLeaves(): void
    {
        foreach (['Untap target creature.', 'Destroy target creature.', 'You gain 1 life.'] as $what) {
            $merieke = $this->bear(0, 'Merieke', "CARDNAME doesn't untap during your untap step.\n{T}: Gain control of target creature for as long as you control CARDNAME. When CARDNAME leaves the battlefield or becomes untapped, destroy that creature. It can't be regenerated.");
            $foe = $this->bear(1, 'Foe', '{0}: Regenerate CARDNAME.');
            $this->uses($merieke, 0, [$foe]);
            $this->assertSame(0, $this->game->objects[$foe]->controller);
            $this->uses($foe);
            $this->does($what, str_contains($what, 'target') ? [$merieke] : []);
            $this->assertSame($what[0] === 'Y' ? GameObject::BATTLEFIELD : GameObject::GRAVEYARD, $this->zone($foe));
        }
    }

    /** Jacob Frye: an Assassin or a card with freerunning, and a copy that may be cast. */
    public function testACopyOfTheExiledCardMayBeCast(): void
    {
        $jacob = $this->bear(0, 'Jacob', 'Whenever one or more Assassins you control deal combat damage to a player, exile up to one target Assassin card or card with freerunning from your graveyard. If you do, copy it. You may cast the copy.', [], 'Creature — Human Assassin');
        $free = $this->made(0, 'Sorcery', "Freerunning {0}\nYou gain 3 life.", [], GameObject::GRAVEYARD);
        $bear = $this->bear(0, 'Dead', zone: GameObject::GRAVEYARD);
        $this->attacks($jacob);
        $this->passUntil(Step::CombatDamage);
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$bear}"]));
        $this->game->chooseTriggerTargets(0, ["o:{$free}"]);
        // What it offers to cast now waits.
        $this->resolveOne();
        $this->restore();
        $this->assertSame(GameObject::EXILE, $this->zone($free));
        $copy = array_values(array_filter($this->game->plays(0), fn (array $play) => $play['id'] !== $free));
        $this->assertCount(1, $copy);
        $this->game->cast(0, $copy[0]['id'], 0, [], $copy[0]['how']);
        $this->settle();
        $this->assertSame([23, GameObject::EXILE], [$this->life(0), $this->zone($free)]);
    }

    /** Summoner's Grimoire: only an enchantment creature joins the attack. */
    public function testAnEnchantmentEntersAttacking(): void
    {
        foreach (['Enchantment Creature — Spirit' => true, 'Creature — Bear' => false] as $type => $charges) {
            $bear = $this->bear(0, 'Reader');
            $book = $this->made(0, 'Artifact — Equipment', "Equipped creature has \"Whenever this creature attacks, you may put a creature card from your hand onto the battlefield. If that card is an enchantment card, it enters tapped and attacking.\"\nEquip {0}");
            $this->uses($book, 0, [$bear]);
            $card = $this->bear(0, 'Summon', '', [], $type, GameObject::HAND);
            $this->attacks($bear);
            $this->answer($card);
            $this->assertSame([GameObject::BATTLEFIELD, $charges], [$this->zone($card), $this->game->objects[$card]->tapped]);
            $this->assertSame($charges, isset($this->game->attackers[$card]) || in_array($card, $this->game->attackers, true));
            $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        }
    }

    /** March of Reckless Joy: two of them, no more. */
    public function testUpToTwoOfThoseCards(): void
    {
        $cards = $this->onTop(0, ['One', 'Creature — Bear', '', ['manaCost' => '{0}']], ['Two', 'Creature — Bear', '', ['manaCost' => '{0}']], ['Three', 'Creature — Bear', '', ['manaCost' => '{0}']]);
        $this->lands(0, 'Mountain', 3);
        $march = $this->made(0, 'Instant', 'Exile the top X cards of your library. You may play up to two of those cards until the end of your next turn.', ['manaCost' => '{X}'], GameObject::HAND);
        $this->game->cast(0, $march, 3);
        $this->settle();
        foreach ([$cards[0], $cards[1]] as $id) {
            $this->assertNotNull($this->how($cards[2]));
            $this->game->cast(0, $id, 0, [], (string) $this->how($id));
            $this->settle();
        }
        $this->assertNull($this->how($cards[2]));
    }

    /** Palantír of Orthanc: a card if they let you, else what is milled costs them life. */
    public function testDrawOrMill(): void
    {
        $this->made(0, 'Legendary Artifact', "At the beginning of your end step, put an influence counter on CARDNAME and scry 2. Then target opponent may have you draw a card. If that player doesn't, you mill X cards, where X is the number of influence counters on CARDNAME, and that player loses life equal to the total mana value of those cards.");
        [$three] = $this->onTop(0, ['Three', 'Creature — Bear', '', ['manaCost' => '{3}']]);
        foreach (['decline' => [17, 0], 'accept' => [17, 1]] as $says => [$life, $drawn]) {
            $hand = count($this->game->players[0]->hand);
            $this->passUntil(Step::End);
            if ($this->game->triggerAwaitingTargets() !== null) {
                $this->aims('p:1');
            }
            $this->settle();
            $this->game->arrange(0, []);
            $this->settle();
            $this->says($says, 1);
            $this->assertSame([$life, $hand + $drawn], [$this->life(1), count($this->game->players[0]->hand)]);
            $this->assertSame(GameObject::GRAVEYARD, $this->zone($three));
            $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        }
    }

    /** Scarlet Spider, Ben Reilly: as many as the returned creature was worth, and none when it was simply cast. */
    public function testAsMuchAsWhatWasReturned(): void
    {
        foreach (['webslinging' => 5, '' => 0] as $how => $n) {
            $back = $this->bear(0, 'Back', '', ['manaCost' => '{4}{G}']);
            $this->game->objects[$back]->tapped = true;
            $ben = $this->bear(0, 'Ben', "Web-slinging {0}\nTrample\nSensational Save — If Ben was cast using web-slinging, he enters with X +1/+1 counters on him, where X is the mana value of the returned creature.", ['manaCost' => '{0}'], 'Legendary Creature — Spider', GameObject::HAND);
            $this->game->cast(0, $ben, 0, [], $how);
            if ($this->game->choiceAwaiting() !== null) {
                $this->answer($back);
            }
            $this->settle();
            $this->assertSame([$n, $how === '' ? GameObject::BATTLEFIELD : GameObject::HAND], [$this->counters($ben), $this->zone($back)]);
        }
    }

    /** Orcish Librarian: four of eight by lot, the others on top in an order of choice. */
    public function testFourOfThemAtRandom(): void
    {
        $orc = $this->bear(0, 'Orc', '{T}: Look at the top eight cards of your library. Exile four of them at random, then put the rest on top of your library in any order.');
        $cards = $this->onTop(0, ...array_map(fn (int $n) => ["Card{$n}"], range(1, 8)));
        $exiled = count($this->game->exile);
        $this->uses($orc);
        $this->assertCount($exiled + 4, $this->game->exile);
        $this->assertCount(4, array_filter($cards, fn (int $id) => $this->zone($id) === GameObject::LIBRARY));
        $this->assertSame([], array_diff(array_slice($this->game->players[0]->library, -4), $cards));
    }

    /** Aetherspouts: each owner says where their own goes. */
    public function testEachOwnerPutsItOnTopOrBottom(): void
    {
        $mine = $this->bear(0, 'Mine');
        $stolen = $this->bear(1, 'Stolen');
        $this->does('Gain control of target creature until end of turn. It gains haste until end of turn.', [$stolen]);
        $home = $this->bear(0, 'Home');
        $this->attacks($mine, $stolen);
        $this->does('For each attacking creature, its owner puts it on their choice of the top or bottom of their library.', [], 0, [], 'Instant');
        for ($i = 0; $i < 2; $i++) {
            $seat = $this->game->choiceAwaiting()['seat'];
            $this->word($seat === 0 ? 'top' : 'bottom', $seat);
        }
        $this->assertSame([$mine, $stolen], [array_slice($this->game->players[0]->library, -1)[0], $this->game->players[1]->library[0]]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($home));
    }

    /** Conspiracy Theorist: one of those discarded together, and only that one may be cast. */
    public function testOneOfThoseDiscarded(): void
    {
        $this->bear(0, 'Theorist', 'Whenever you discard one or more nonland cards, you may exile one of them from your graveyard. If you do, you may cast it this turn.');
        $old = $this->bear(0, 'Old', '', ['manaCost' => '{0}'], zone: GameObject::GRAVEYARD);
        $cards = [$this->bear(0, 'One', '', ['manaCost' => '{0}'], zone: GameObject::HAND), $this->bear(0, 'Two', '', ['manaCost' => '{0}'], zone: GameObject::HAND)];
        $this->does('Discard your hand.');
        if (($this->game->choiceAwaiting()['type'] ?? null) === 'optional_cost') {
            $this->says('accept');
        }
        $this->assertNotContains($old, $this->game->choiceAwaiting()['cards'] ?? []);
        $this->picks([$cards[1]]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::EXILE], array_map($this->zone(...), $cards));
        $this->assertNull($this->how($cards[0]));
        $this->game->cast(0, $cards[1], 0, [], (string) $this->how($cards[1]));
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($cards[1]));
    }

    /** Frantic Scapegoat: another takes its place, if one does. */
    public function testAnotherIsSuspectedInstead(): void
    {
        $goat = $this->does("When CARDNAME enters, suspect it.\nWhenever one or more other creatures you control enter, if CARDNAME is suspected, you may suspect one of the other creatures. If you do, CARDNAME is no longer suspected.", [], 0, ['power' => '1', 'toughness' => '1'], 'Creature — Goat');
        $this->assertTrue($this->game->objects[$goat]->suspected);
        $this->does('Create two 1/1 white Soldier creature tokens.');
        $first = $this->tokens(0);
        if (($this->game->choiceAwaiting()['type'] ?? null) === 'optional_cost') {
            $this->says('accept');
        }
        $this->answer($first[1]->id);
        $this->assertSame([false, false, true], [$this->game->objects[$goat]->suspected, $this->tokens(0)[0]->suspected, $this->tokens(0)[1]->suspected]);
        $this->does('Create a 1/1 white Soldier creature token.');
        $this->assertNull($this->game->choiceAwaiting());
    }

    /** Inferno of the Star Mounts: once it is exactly 20, by its own ability alone. */
    public function testOnceItsPowerIsTwenty(): void
    {
        $dragon = $this->bear(0, 'Inferno', "Flying, haste\n{0}: CARDNAME gets +1/+0 until end of turn. When its power becomes 20 this way, it deals 20 damage to any target.", ['power' => '18', 'toughness' => '6']);
        $this->does('Target creature gets +2/+0 until end of turn.', [$dragon]);
        $this->assertNull($this->game->triggerAwaitingTargets());
        $this->does('Target creature gets -1/-0 until end of turn.', [$dragon]);
        $this->uses($dragon);
        $this->aims('p:1');
        $this->assertSame(0, $this->life(1));
    }

    /** Feral Encounter: the creature is chosen as combat begins, and the card may be cast before. */
    public function testATargetAtTheNextCombat(): void
    {
        $this->bear(1, 'Foe');
        [, $card] = $this->onTop(0, ['Land', 'Land'], ['Wolf', 'Creature — Wolf', '', ['manaCost' => '{0}', 'power' => '4']]);
        $this->does('Look at the top five cards of your library. You may exile a creature card from among them. Put the rest on the bottom of your library in a random order. You may cast the exiled card this turn. At the beginning of the next combat phase this turn, target creature you control deals damage equal to its power to up to one target creature you don\'t control.');
        $this->takes([$card]);
        $this->game->cast(0, $card, 0, [], (string) $this->how($card));
        $this->settle();
        $foe = $this->game->permanents(1)[0]->id;
        for ($i = 0; $i < 6 && $this->game->triggerAwaitingTargets() === null; $i++) {
            $this->game->pass($this->game->priority);
        }
        $this->aims($card, $foe);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($card), $this->zone($foe)]);
    }

    /** Meticulous Excavation: with unearth it goes by way of exile, which it has to. */
    public function testReturnedByWayOfExile(): void
    {
        $dig = $this->made(0, 'Enchantment', '{0}: Return target permanent you control to its owner\'s hand. If it has unearth, instead exile it, then return that card to its owner\'s hand. Activate only during your turn.');
        $plain = $this->bear(0, 'Plain');
        $dead = $this->bear(0, 'Dead', 'Unearth {0}', zone: GameObject::GRAVEYARD);
        $this->game->unearth(0, $dead);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($dead));
        foreach ([$plain, $dead] as $id) {
            $this->uses($dig, 0, [$id]);
            $this->assertSame(GameObject::HAND, $this->zone($id));
        }
    }

    /** Esoteric Duplicator: a copy of whichever was sacrificed, also of itself. */
    public function testACopyOfWhatWasSacrificedLater(): void
    {
        $clue = $this->bear(0, 'Duplicator', "Whenever you sacrifice CARDNAME or another artifact, you may pay {2}. If you do, at the beginning of the next end step, create a token that's a copy of that artifact.\n{0}, Sacrifice CARDNAME: Draw a card.", [], 'Artifact — Clue');
        $relic = $this->bear(0, 'Relic', '{0}, Sacrifice CARDNAME: You gain 1 life.', [], 'Artifact');
        $this->lands(0, 'Forest', 4);
        foreach ([$relic, $clue] as $id) {
            $this->game->activate(0, $id, 0);
            $this->settle();
            $this->says('accept');
        }
        $this->assertSame([], $this->tokens(0));
        $this->passUntil(Step::End);
        $this->settle();
        $names = array_map(fn (GameObject $o) => $o->definition()->name, $this->tokens(0));
        sort($names);
        $this->assertSame(['Duplicator', 'Relic'], $names);
    }

    /** Breath of Fury: moved to another before it would be put into a graveyard, and a second combat; with nothing to move to, neither. */
    public function testTheAuraMovesOnToAnother(): void
    {
        foreach ([true, false] as $another) {
            $hits = $this->bear(0, 'Hits');
            $next = $another ? $this->bear(0, 'Next') : null;
            $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature you control\nWhen enchanted creature deals combat damage to a player, sacrifice it and attach CARDNAME to a creature you control. If you do, untap all creatures you control and after this phase, there is an additional combat phase.", [], GameObject::HAND);
            $this->game->cast(0, $aura, 0, ["o:{$hits}"]);
            $this->settle();
            $this->attacks($hits);
            $this->passUntil(Step::CombatDamage);
            $this->settle();
            if ($this->game->choiceAwaiting() !== null) {
                $this->answer($next);
            }
            $this->assertSame([GameObject::GRAVEYARD, $another ? GameObject::BATTLEFIELD : GameObject::GRAVEYARD], [$this->zone($hits), $this->zone($aura)]);
            $this->assertSame($next, $this->game->objects[$aura]->attachedTo);
            $this->passUntil($another ? Step::DeclareAttackers : Step::PostcombatMain, $this->game->turn);
            $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
            if ($next !== null) {
                $this->does('Destroy target creature.', [$next]);
            }
        }
    }

    /** Magus of the Jar: what they had comes back, what they drew goes. */
    public function testHandsForATurn(): void
    {
        $magus = $this->bear(0, 'Magus', '{T}, Sacrifice CARDNAME: Each player exiles all cards from their hand face down and draws seven cards. At the beginning of the next end step, each player discards their hand and returns to their hand each card they exiled this way.');
        $mine = $this->bear(0, 'Mine', zone: GameObject::HAND);
        $theirs = $this->bear(1, 'Theirs', zone: GameObject::HAND);
        $this->uses($magus);
        $this->assertSame([7, 7, GameObject::EXILE, true], [count($this->game->players[0]->hand), count($this->game->players[1]->hand), $this->zone($mine), $this->game->objects[$theirs]->exiledBy === 'face down']);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([[$mine], [$theirs]], [$this->game->players[0]->hand, $this->game->players[1]->hand]);
        $this->assertCount(7, $this->game->players[1]->graveyard);
    }

    /** Coveted Falcon: a card for each they gained. */
    public function testACardForEachTheyGained(): void
    {
        $falcon = $this->made(0, 'Artifact Creature — Bird', "Flying\nWhenever CARDNAME attacks, gain control of target permanent you own but don't control.\nDisguise {0}\nWhen CARDNAME is turned face up, target opponent gains control of any number of target permanents you control. Draw a card for each one they gained control of this way.", ['power' => '1', 'toughness' => '4'], GameObject::HAND);
        $gifts = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $this->lands(0, 'Forest', 3);
        $this->game->cast(0, $falcon, 0, [], 'morph');
        $this->settle();
        $this->game->activate(0, $falcon, 0);
        $this->settle();
        $this->aims('p:1', $gifts[0], $gifts[1], '-');
        $this->assertSame([1, 1], array_map(fn (int $id) => $this->game->objects[$id]->controller, $gifts));
        $this->assertCount(2, $this->game->players[0]->hand);
    }

    /** Press the Enemy: a spell or a permanent, and a spell worth no more than that. */
    public function testASpellWorthNoMore(): void
    {
        $foe = $this->bear(1, 'Foe', '', ['manaCost' => '{2}']);
        $dear = $this->made(0, 'Sorcery', 'You gain 5 life.', ['manaCost' => '{3}'], GameObject::HAND);
        $cheap = $this->made(0, 'Sorcery', 'You gain 2 life.', ['manaCost' => '{2}'], GameObject::HAND);
        $press = $this->made(0, 'Instant', 'Return target spell or nonland permanent an opponent controls to its owner\'s hand. You may cast an instant or sorcery spell with equal or lesser mana value from your hand without paying its mana cost.', [], GameObject::HAND);
        $this->game->cast(0, $press, 0, ["o:{$foe}"]);
        $this->resolveOne();
        $this->restore();
        $this->assertSame(GameObject::HAND, $this->zone($foe));
        $this->assertNull($this->how($dear));
        $this->game->cast(0, $cheap, 0, [], (string) $this->how($cheap));
        $this->settle();
        $this->assertSame(22, $this->life(0));
    }

    /** Teferi, Who Slows the Sunset: yours untap, theirs are tapped. */
    public function testYoursUntapAndTheirsAreTapped(): void
    {
        $teferi = $this->made(0, 'Planeswalker — Teferi', "[+1]: Choose up to one target artifact, up to one target creature, and up to one target land. Untap the chosen permanents you control. Tap the chosen permanents you don't control. You gain 2 life.", ['loyalty' => '4']);
        $this->game->objects[$teferi]->addCounters('loyalty', 4 - $this->counters($teferi, 'loyalty'));
        $relic = $this->made(0, 'Artifact');
        $foe = $this->bear(1, 'Foe');
        $this->game->objects[$relic]->tapped = true;
        $this->uses($teferi, 0, [$relic, $foe, '-']);
        $this->assertSame([false, true, 22, 5], [$this->game->objects[$relic]->tapped, $this->game->objects[$foe]->tapped, $this->life(0), $this->counters($teferi, 'loyalty')]);
    }

    /** Phelia, Exuberant Shepherd: a counter only when it came back under your control. */
    public function testACounterWhenItCameBackToYou(): void
    {
        foreach ([0 => 1, 1 => 1] as $seat => $n) {
            $phelia ??= $this->bear(0, 'Phelia', 'Whenever CARDNAME attacks, exile up to one other target nonland permanent. At the beginning of the next end step, return that card to the battlefield under its owner\'s control. If it entered under your control, put a +1/+1 counter on CARDNAME.');
            $other = $this->bear($seat, 'Other');
            $this->attacks($phelia);
            $this->aims($other);
            $this->assertSame(GameObject::EXILE, $this->zone($other));
            $this->passUntil(Step::End);
            $this->settle();
            $this->assertSame([GameObject::BATTLEFIELD, $seat, $n], [$this->zone($other), $this->game->objects[$other]->controller, $this->counters($phelia)]);
            $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        }
    }

    /** King Narfi's Betrayal: one from each graveyard, for two chapters, with any mana. */
    public function testOneFromEachGraveyard(): void
    {
        $mine = $this->bear(0, 'Mine', '', ['manaCost' => '{U}'], zone: GameObject::GRAVEYARD);
        $theirs = $this->bear(1, 'Theirs', '', ['manaCost' => '{B}'], zone: GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 2);
        $saga = $this->made(0, 'Enchantment — Saga', "I — Each player mills four cards. Then you may exile a creature or planeswalker card from each graveyard.\nII, III — Until end of turn, you may cast spells from among cards exiled with this Saga, and you may spend mana as though it were mana of any color to cast those spells.", [], GameObject::HAND);
        $this->game->cast(0, $saga);
        $this->settle();
        for ($i = 0; $i < 3 && $this->game->choiceAwaiting() !== null; $i++) {
            ($this->game->choiceAwaiting()['type'] === 'optional_cost') ? $this->says('accept') : $this->takes([[$mine, $theirs][$this->zone($mine) === GameObject::EXILE ? 1 : 0]]);
        }
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], [$this->zone($mine), $this->zone($theirs)]);
        $this->assertNull($this->how($theirs));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->settle();
        foreach ([$mine, $theirs] as $id) {
            $this->game->cast(0, $id, 0, [], (string) $this->how($id));
            $this->settle();
        }
        $this->assertSame([0, 0], [$this->game->objects[$mine]->controller, $this->game->objects[$theirs]->controller]);
    }

    /** Draugr Necromancer: mana from a snow land is as good as any, other mana is not. Abstruse Appropriation: the same without a color. */
    public function testOnlySuchManaIsAsGoodAsAny(): void
    {
        $this->made(0, 'Snow Creature — Zombie Cleric', "If a nontoken creature an opponent controls would die, exile that card with an ice counter on it instead.\nYou may cast spells from among cards in exile your opponents own with ice counters on them, and you may spend mana from snow sources as though it were mana of any color to cast those spells.");
        $relic = $this->bear(1, 'Relic', '', ['manaCost' => '{R}'], 'Artifact');
        $foe = $this->bear(1, 'Foe', '', ['manaCost' => '{R}']);
        $this->does('Destroy target creature.', [$foe]);
        $this->assertSame([GameObject::EXILE, 1], [$this->zone($foe), $this->counters($foe, 'ice')]);
        $this->lands(0, 'Forest', 1);
        $this->assertNull($this->how($foe));
        $this->made(0, 'Basic Snow Land — Forest', '', ['name' => 'Snow-Covered Forest']);
        $this->game->cast(0, $foe, 0, [], (string) $this->how($foe));
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 0], [$this->zone($foe), $this->game->objects[$foe]->controller]);

        $this->does('Exile target nonland permanent. You may cast that card for as long as it remains exiled, and you may spend colorless mana as though it were mana of any color to cast that spell.', [$relic]);
        $this->assertNull($this->how($relic));
        $this->made(0, 'Land', '{T}: Add {C}.');
        $this->game->cast(0, $relic, 0, [], (string) $this->how($relic));
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($relic));
    }

    /** Hauken's Insight: a land or a spell, one of them each turn, and free. */
    public function testALandOrASpellOnceEachTurn(): void
    {
        $this->made(0, 'Legendary Enchantment', "At the beginning of your upkeep, exile the top card of your library face down. You may look at that card for as long as it remains exiled.\nOnce during each of your turns, you may play a land or cast a spell from among the cards exiled with CARDNAME without paying its mana cost.");
        $dear = ['manaCost' => '{9}'];
        [$last, $land, $first] = $this->onTop(0, ['Last', 'Creature — Bear', '', $dear], ['Land', 'Land'], ['First', 'Creature — Bear', '', $dear]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->passUntil(Step::PrecombatMain, 7);
        $cards = array_values(array_filter([$last, $land, $first], fn (int $id) => $this->zone($id) === GameObject::EXILE));
        $this->assertGreaterThanOrEqual(2, count($cards));
        $spells = array_values(array_diff($cards, [$land]));
        $this->game->cast(0, $spells[0], 0, [], (string) $this->how($spells[0]));
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($spells[0]));
        foreach (array_diff($cards, [$spells[0]]) as $id) {
            $this->assertNull($this->how($id));
        }
    }

    /** Hazoret's Undying Fury: shuffled first, so nobody knows which four. */
    public function testShuffledAndExiled(): void
    {
        $this->game->players[0]->library = [];
        $cards = $this->onTop(0, ['One', 'Creature — Bear', '', ['manaCost' => '{5}']], ['Two', 'Creature — Bear', '', ['manaCost' => '{6}']], ['Three', 'Land'], ['Four', 'Creature — Bear', '', ['manaCost' => '{1}']]);
        $id = $this->made(0, 'Sorcery', 'Shuffle your library, then exile the top four cards. You may cast any number of spells with mana value 5 or less from among them without paying their mana costs. Lands you control don\'t untap during your next untap step.', [], GameObject::HAND);
        $this->game->cast(0, $id);
        $this->resolveOne();
        $this->restore();
        $this->assertSame([true, false, false, true], array_map(fn (int $card) => $this->how($card) !== null, $cards));
    }

    /** Infernal Tutor: another of the one that is revealed; with no hand, any card. */
    public function testAnotherOfTheRevealedCard(): void
    {
        $text = "Reveal a card from your hand. Search your library for a card with the same name as that card, reveal it, put it into your hand, then shuffle.\nHellbent — If you have no cards in hand, instead search your library for a card, put it into your hand, then shuffle.";
        $this->game->players[0]->library = [];
        [$same, $other] = $this->onTop(0, ['Same'], ['Other']);
        $held = [$this->bear(0, 'Same', zone: GameObject::HAND), $this->bear(0, 'Held', zone: GameObject::HAND)];
        $this->does($text);
        $this->picks([$held[0]]);
        $this->rejects(fn () => $this->game->take(0, [$other]));
        $this->takes([$same]);
        $this->assertSame(GameObject::HAND, $this->zone($same));
        $this->does('Discard your hand.');
        $this->does($text);
        $this->takes([$other]);
        $this->assertSame([$other], $this->game->players[0]->hand);
    }

    /** Hedron Alignment: one in each of the four places, or nothing happens. */
    public function testOneInEachPlace(): void
    {
        $text = 'At the beginning of your upkeep, you may reveal your hand. If you do, you win the game if you own a card named CARDNAME in exile, in your hand, in your graveyard, and on the battlefield.';
        foreach ([GameObject::BATTLEFIELD, GameObject::EXILE, GameObject::HAND] as $zone) {
            $this->made(0, 'Enchantment', $text, ['name' => 'Hedron'], $zone);
        }
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->says('accept');
        $this->assertNull($this->game->winner);
        $this->made(0, 'Enchantment', $text, ['name' => 'Hedron'], GameObject::GRAVEYARD);
        $this->passUntil(Step::Upkeep, 5);
        $this->settle();
        $this->says('accept');
        $this->assertSame(0, $this->game->winner);
    }

    /** Kheru Lich Lord: exiled at the end of the turn, or whenever it would leave before. */
    public function testExiledWheneverItWouldLeave(): void
    {
        $this->made(0, 'Creature — Zombie Wizard', 'At the beginning of your upkeep, you may pay {0}. If you do, return a creature card at random from your graveyard to the battlefield. It gains flying, trample, and haste. Exile that card at the beginning of your next end step. If it would leave the battlefield, exile it instead of putting it anywhere else.');
        foreach ([true, false] as $dies) {
            $dead = $this->bear(0, 'Dead', zone: GameObject::GRAVEYARD);
            $this->passUntil(Step::Upkeep, $this->game->turn + 2);
            $this->settle();
            $this->says('accept');
            $this->assertSame([GameObject::BATTLEFIELD, true, true], [$this->zone($dead), $this->game->hasKeyword($this->game->objects[$dead], 'flying'), $this->game->hasKeyword($this->game->objects[$dead], 'haste')]);
            if ($dies) {
                $this->passUntil(Step::PrecombatMain);
                $this->does('Destroy target creature.', [$dead]);
                $this->assertSame(GameObject::EXILE, $this->zone($dead));
            }
            $this->passUntil(Step::End);
            $this->settle();
            $this->assertSame(GameObject::EXILE, $this->zone($dead));
        }
    }

    /** Wheel of Sun and Moon: from anywhere, to the bottom, of that player alone. */
    public function testTheBottomInsteadOfTheGraveyard(): void
    {
        $wheel = $this->made(0, 'Enchantment — Aura', "Enchant player\nIf a card would be put into enchanted player's graveyard from anywhere, instead that card is revealed and put on the bottom of that player's library.", [], GameObject::HAND);
        $this->game->cast(0, $wheel, 0, ['p:1']);
        $this->settle();
        $foe = $this->bear(1, 'Foe');
        $mine = $this->bear(0, 'Mine');
        $this->does('Destroy all creatures.');
        $this->does('Each opponent mills two cards.');
        $this->assertSame([GameObject::LIBRARY, GameObject::GRAVEYARD, []], [$this->zone($foe), $this->zone($mine), $this->game->players[1]->graveyard]);
    }

    /** Animist's Awakening: only the lands it put there untap, and only with spell mastery. */
    public function testThoseLandsUntap(): void
    {
        $own = $this->lands(0, 'Forest', 1)[0];
        $this->game->objects[$own]->tapped = true;
        foreach ([false, true] as $mastery) {
            $this->onTop(0, ['Bear'], ['One', 'Land'], ['Two', 'Land']);
            $before = array_map(fn (GameObject $o) => $o->id, $this->game->permanents(0));
            $id = $this->made(0, 'Sorcery', "Reveal the top X cards of your library. Put all land cards from among them onto the battlefield tapped and the rest on the bottom of your library in a random order.\nSpell mastery — If there are two or more instant and/or sorcery cards in your graveyard, untap those lands.", ['manaCost' => '{X}'], GameObject::HAND);
            $extra = $this->lands(0, 'Forest', 3);
            $this->game->cast(0, $id, 3);
            $this->settle();
            $new = array_filter($this->game->permanents(0), fn (GameObject $o) => ! in_array($o->id, [...$before, ...$extra], true));
            $this->assertCount(2, $new);
            $this->assertSame([! $mastery], array_values(array_unique(array_map(fn (GameObject $o) => $o->tapped, $new))));
            $this->does('You gain 1 life.');
        }
        $this->assertTrue($this->game->objects[$own]->tapped);
    }

    /** Descent into Madness: as many as there are counters, from the battlefield or the hand. */
    public function testPermanentsOrCardsFromTheHand(): void
    {
        $descent = $this->made(0, 'Enchantment', 'At the beginning of your upkeep, put a despair counter on CARDNAME, then each player exiles X permanents they control and/or cards from their hand, where X is the number of despair counters on CARDNAME.');
        $this->game->objects[$descent]->addCounters('despair', 1);
        $this->passUntil(Step::Upkeep, 3);
        $bear = $this->bear(0, 'Bear');
        $card = $this->bear(0, 'Card', zone: GameObject::HAND);
        $foe = $this->bear(1, 'Foe');
        $hand = $this->game->players[1]->hand;
        $this->settle();
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$bear]));
        $this->picks([$bear, $card]);
        $this->assertSame(array_fill(0, 4, GameObject::EXILE), array_map($this->zone(...), [$bear, $card, $foe, $hand[0]]));
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($descent));
    }

    /** Hankyu: the counters are on the Equipment, whoever has the ability. */
    public function testCountersOnTheEquipment(): void
    {
        $bear = $this->bear(0, 'Archer');
        $hankyu = $this->made(0, 'Artifact — Equipment', "Equipped creature has \"{T}: Put an aim counter on Hankyu\" and \"{T}, Remove all aim counters from Hankyu: This creature deals damage to any target equal to the number of aim counters removed this way.\"\nEquip {0}", ['name' => 'Hankyu']);
        $this->uses($hankyu, 0, [$bear]);
        $this->uses($bear, 0);
        $this->assertSame([1, 0], [$this->counters($hankyu, 'aim'), $this->counters($bear, 'aim')]);
        $this->game->objects[$hankyu]->addCounters('aim', 2);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->uses($bear, 1, ['p:1']);
        $this->assertSame([17, 0], [$this->life(1), $this->counters($hankyu, 'aim')]);
    }

    /** Dire Blunderbuss: any artifact but itself. */
    public function testAnArtifactOtherThanTheEquipment(): void
    {
        $bear = $this->bear(0, 'Gunner');
        $gun = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +3/+0 and has \"Whenever this creature attacks, you may sacrifice an artifact other than Dire Blunderbuss. When you do, this creature deals damage equal to its power to target creature.\"\nEquip {0}", ['name' => 'Dire Blunderbuss']);
        $foe = $this->bear(1, 'Foe', '', ['toughness' => '5']);
        $this->uses($gun, 0, [$bear]);
        $relic = $this->made(0, 'Artifact');
        $this->attacks($bear);
        $this->says('accept');
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($relic);
        }
        $this->aims($foe);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::GRAVEYARD], array_map($this->zone(...), [$gun, $relic, $foe]));
    }

    /** Moritte of the Frost: legendary and snow, and more only as a creature. */
    public function testACopyThatIsSnow(): void
    {
        $text = "Changeling\nYou may have CARDNAME enter as a copy of a permanent you control, except it's legendary and snow in addition to its other types and, if it's a creature, it enters with two additional +1/+1 counters on it and has changeling.";
        foreach (['Creature — Bear' => [2, true], 'Artifact' => [0, false]] as $type => [$n, $changeling]) {
            $copy = $this->clones($this->bear(0, "Model {$type}", '', [], $type), $text, 0, 'Legendary Snow Creature — Shapeshifter', ['name' => 'Moritte']);
            $this->assertSame([$n, $changeling], [$copy->counter('+1/+1'), $this->game->hasKeyword($copy, 'changeling')]);
            $this->assertStringContainsString('Legendary', $copy->definition()->typeLine);
            $this->assertStringContainsString('Snow', $copy->definition()->typeLine);
        }
    }

    /** Ashiok, Nightmare Weaver: one that is worth exactly X. */
    public function testOneWorthAsMuchAsX(): void
    {
        $ashiok = $this->made(0, 'Planeswalker — Ashiok', "[+2]: Exile the top three cards of target opponent's library.\n[−X]: Put a creature card with mana value X exiled with CARDNAME onto the battlefield under your control. That creature is a Nightmare in addition to its other types.\n[−10]: Exile all cards from all opponents' hands and graveyards.", ['loyalty' => '3']);
        $this->game->objects[$ashiok]->addCounters('loyalty', 3 - $this->counters($ashiok, 'loyalty'));
        [$one, $two] = $this->onTop(1, ['One', 'Creature — Bear', '', ['manaCost' => '{G}']], ['Two', 'Creature — Bear', '', ['manaCost' => '{1}{G}']]);
        $this->uses($ashiok, 0, ['p:1']);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, 5], [$this->zone($one), $this->zone($two), $this->counters($ashiok, 'loyalty')]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->uses($ashiok, 1, [], 0, 2);
        $this->assertSame([GameObject::EXILE, GameObject::BATTLEFIELD, 3, 0], [$this->zone($one), $this->zone($two), $this->counters($ashiok, 'loyalty'), $this->game->objects[$two]->controller]);
        $this->assertContains('Nightmare', $this->game->objects[$two]->definition()->subtypes);
    }

    /** Quintorius, Loremaster: only what it exiled, free, and to the bottom of the library afterwards. */
    public function testATargetAmongWhatItExiled(): void
    {
        $quintorius = $this->bear(0, 'Quintorius', "At the beginning of your end step, exile target noncreature, nonland card from your graveyard. Create a 3/2 red and white Spirit creature token.\n{0}, {T}, Sacrifice a Spirit: Choose target card exiled with CARDNAME. You may cast that card this turn without paying its mana cost. If that spell would be put into a graveyard, put it on the bottom of its owner's library instead.");
        $card = $this->made(0, 'Sorcery', 'You gain 3 life.', ['manaCost' => '{5}'], GameObject::GRAVEYARD);
        $other = $this->made(0, 'Sorcery', 'You gain 5 life.', [], GameObject::EXILE);
        $this->passUntil(Step::End);
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->aims($card);
        }
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($card));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->rejects(fn () => $this->game->activate(0, $quintorius, 0, ["o:{$other}"]));
        $this->uses($quintorius, 0, [$card]);
        $this->game->cast(0, $card, 0, [], (string) $this->how($card));
        $this->settle();
        $this->assertSame([23, $card], [$this->life(0), $this->game->players[0]->library[0]]);
    }

    /** Azure Beastbinder: whatever it is loses its abilities, and only a creature is 2/2. */
    public function testItLosesItsAbilities(): void
    {
        $rat = $this->bear(0, 'Rat', "Vigilance\nWhenever CARDNAME attacks, up to one target artifact, creature, or planeswalker an opponent controls loses all abilities until your next turn. If it's a creature, it also has base power and toughness 2/2 until your next turn.");
        $foe = $this->bear(1, 'Foe', 'Flying', ['power' => '5', 'toughness' => '5']);
        $this->attacks($rat);
        $this->aims($foe);
        $is = fn (): array => [$this->game->hasKeyword($this->game->objects[$foe], 'flying'), $this->game->power($this->game->objects[$foe])];
        $this->assertSame([false, 2], $is());
        $this->passUntil(Step::PrecombatMain, 2);
        $this->assertSame([false, 2], $is());
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame([true, 5], $is());
    }

    /** Ajani's Chosen: the Aura moves to the token, if its player likes and it can. */
    public function testTheAuraMovesToTheToken(): void
    {
        $this->bear(0, 'Chosen', 'Whenever an enchantment you control enters, create a 2/2 white Cat creature token. If that enchantment is an Aura, you may attach it to the token.');
        $bear = $this->bear(0, 'Bear');
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +1/+1.", [], GameObject::HAND);
        $this->game->cast(0, $aura, 0, ["o:{$bear}"]);
        $this->settle();
        $this->says('accept');
        $this->assertSame($this->tokens(0)[0]->id, $this->game->objects[$aura]->attachedTo);
        $plain = $this->made(0, 'Enchantment', '', [], GameObject::HAND);
        $this->game->cast(0, $plain);
        $this->settle();
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertCount(2, $this->tokens(0));
    }

    /** Fade Away: once for each creature, whoever it belongs to. */
    public function testOnceForEachCreature(): void
    {
        $this->lands(1, 'Forest', 1);
        $foes = [$this->bear(1, 'One'), $this->bear(1, 'Two')];
        $mine = $this->bear(0, 'Mine');
        $this->does('For each creature, its controller sacrifices a permanent of their choice unless they pay {1}.');
        for ($i = 0, $paid = false; $i < 8 && ($choice = $this->game->choiceAwaiting()) !== null; $i++) {
            if ($choice['type'] === 'optional_cost') {
                $this->says($choice['seat'] === 1 && ! $paid ? 'accept' : 'decline', $choice['seat']);
                $paid = $paid || $choice['seat'] === 1;
            } else {
                $this->picks([in_array($foes[0], $choice['cards'], true) ? $foes[0] : $mine], $choice['seat']);
            }
        }
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), [$foes[0], $foes[1], $mine]));
    }

    /** Garruk, Veiled Butcher: a card for whoever did not discard two nonland cards. */
    public function testTwoNonlandCards(): void
    {
        foreach ([2 => 0, 1 => 1] as $nonland => $drawn) {
            $hand = count($this->game->players[0]->hand);
            for ($i = 0; $i < 2; $i++) {
                $this->bear(1, 'Card', '', [], $i < $nonland ? 'Creature — Bear' : 'Land', GameObject::HAND);
            }
            $this->does('Each opponent discards two cards. For each opponent who didn\'t discard two nonland cards this way, you draw a card.');
            $this->assertSame([], $this->game->players[1]->hand);
            $this->assertCount($hand + $drawn, $this->game->players[0]->hand);
        }
    }

    /** Mimeoplasm, Revered One: a copy of what it exiled, that can do it again. */
    public function testACopyOfWhatItExiled(): void
    {
        $dead = [$this->bear(0, 'One', 'Flying', zone: GameObject::GRAVEYARD), $this->bear(0, 'Two', zone: GameObject::GRAVEYARD), $this->bear(0, 'Three', zone: GameObject::GRAVEYARD)];
        $this->lands(0, 'Forest', 2);
        $id = $this->made(0, 'Legendary Creature — Ooze', "As CARDNAME enters, exile up to X creature cards from your graveyard. It enters with three +1/+1 counters on it for each creature card exiled this way.\n{0}: CARDNAME becomes a copy of target creature card exiled with it, except it's 0/0 and has this ability.", ['manaCost' => '{X}', 'power' => '0', 'toughness' => '0'], GameObject::HAND);
        $this->game->cast(0, $id, 2);
        $this->settle();
        $this->picks([$dead[0], $dead[1]]);
        $this->assertSame([6, GameObject::GRAVEYARD], [$this->counters($id), $this->zone($dead[2])]);
        $ooze = $this->game->objects[$id];
        $this->uses($id, 0, [$dead[0]]);
        $ooze = $this->game->objects[$id];
        $this->assertSame(['One', 6, true], [$ooze->name(), $this->game->power($ooze), $this->game->hasKeyword($ooze, 'flying')]);
        $this->uses($id, 0, [$dead[1]]);
        $ooze = $this->game->objects[$id];
        $this->assertSame(['Two', 6, false], [$ooze->name(), $this->game->power($ooze), $this->game->hasKeyword($ooze, 'flying')]);
    }

    /** Sphere of Annihilation: also what lies in graveyards, up to as much as there are counters. */
    public function testAllUpToAsMuch(): void
    {
        $sphere = $this->made(0, 'Artifact', "CARDNAME enters with X void counters on it.\nAt the beginning of your upkeep, exile CARDNAME, all creatures and planeswalkers with mana value less than or equal to the number of void counters on it, and all creature and planeswalker cards in graveyards with mana value less than or equal to the number of void counters on it.", ['manaCost' => '{X}'], GameObject::HAND);
        $this->lands(0, 'Forest', 2);
        $this->game->cast(0, $sphere, 2);
        $this->settle();
        $cards = [$this->bear(1, 'Two'), $this->bear(0, 'Three', '', ['manaCost' => '{3}']), $this->bear(1, 'Dead', zone: GameObject::GRAVEYARD), $this->bear(0, 'Dear', '', ['manaCost' => '{3}'], zone: GameObject::GRAVEYARD), $this->made(1, 'Artifact')];
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($sphere));
        $this->assertSame([GameObject::EXILE, GameObject::BATTLEFIELD, GameObject::EXILE, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), $cards));
    }

    /** Tezzeret, Cruel Machinist: face down, and 5/5 artifact creatures. */
    public function testFaceDownArtifactCreatures(): void
    {
        $cards = [$this->made(0, 'Sorcery', 'You gain 1 life.', [], GameObject::HAND), $this->bear(0, 'Bear', 'Flying', zone: GameObject::HAND), $this->bear(0, 'Kept', zone: GameObject::HAND)];
        $this->does("Put any number of cards from your hand onto the battlefield face down. They're 5/5 artifact creatures.");
        for ($i = 0; $i < 4 && ($choice = $this->game->choiceAwaiting()) !== null; $i++) {
            $choice['type'] === 'pick' ? $this->answer($cards[$i] === $cards[2] ? null : $cards[$i]) : $this->picks([$cards[0], $cards[1]]);
        }
        foreach ([$cards[0], $cards[1]] as $id) {
            $one = $this->game->objects[$id];
            $this->assertSame([GameObject::BATTLEFIELD, true, 5, false], [$one->zone, $one->faceDown, $this->game->power($one), $this->game->hasKeyword($one, 'flying')]);
            $this->assertContains('Artifact', $one->definition()->types);
        }
        $this->assertSame(GameObject::HAND, $this->zone($cards[2]));
    }

    /** Dino DNA: only what it exiled can be the target. */
    public function testADinosaurOfWhatItExiled(): void
    {
        $dna = $this->made(0, 'Artifact', "Imprint — {0}, {T}: Exile target creature card from a graveyard. Activate only as a sorcery.\n{0}: Create a token that's a copy of target creature card exiled with CARDNAME, except it's a 6/6 green Dinosaur creature with trample. Activate only as a sorcery.");
        $dead = $this->bear(1, 'Dead', 'Flying', zone: GameObject::GRAVEYARD);
        $other = $this->bear(1, 'Other', zone: GameObject::EXILE);
        $this->uses($dna, 0, [$dead]);
        $this->rejects(fn () => $this->game->activate(0, $dna, 1, ["o:{$other}"]));
        $this->uses($dna, 1, [$dead]);
        $token = $this->tokens(0)[0];
        $this->assertSame([6, true, true], [$this->game->power($token), $this->game->hasKeyword($token, 'trample'), $this->game->hasKeyword($token, 'flying')]);
        $this->assertSame(['G'], $token->definition()->colors);
        $this->assertContains('Dinosaur', $token->definition()->subtypes);
    }

    /** Arni Metalbrow: worth less than what attacks, and it is asked again for what enters attacking. */
    public function testWorthLessThanWhatAttacks(): void
    {
        $this->bear(0, 'Arni', 'Whenever a creature you control attacks or enters attacking, you may pay {0}. If you do, you may put a creature card with mana value less than that creature\'s mana value from your hand onto the battlefield tapped and attacking.');
        $big = $this->bear(0, 'Big', '', ['manaCost' => '{3}']);
        $cards = [$this->bear(0, 'Two', '', ['manaCost' => '{2}'], zone: GameObject::HAND), $this->bear(0, 'One', '', ['manaCost' => '{1}'], zone: GameObject::HAND), $this->bear(0, 'Three', '', ['manaCost' => '{3}'], zone: GameObject::HAND)];
        $this->attacks($big);
        foreach ([[$cards[0], $cards[2]], [$cards[1], $cards[2]]] as [$fits, $not]) {
            $this->says('accept');
            $id = $this->game->choiceAwaiting()['id'];
            $this->rejects(fn () => $this->game->choosePick(0, $id, $not));
            $this->answer($fits);
            $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($fits), $this->game->objects[$fits]->tapped]);
        }
    }

    /** Doubling Chant: one more of each. */
    public function testOneMoreOfEach(): void
    {
        $this->bear(0, 'One');
        $this->bear(0, 'Two');
        $this->game->players[0]->library = [];
        $cards = $this->onTop(0, ['One'], ['Two'], ['Three']);
        $this->does('For each creature you control, you may search your library for a creature card with the same name as that creature. Put those cards onto the battlefield, then shuffle.');
        for ($i = 0; $i < 3 && ($choice = $this->game->choiceAwaiting()) !== null; $i++) {
            $this->takes(count($choice['eligible']) > 1 && ($choice['take'] ?? 1) > 1 ? [$cards[0], $cards[1]] : [array_values($choice['eligible'])[0]]);
        }
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::LIBRARY], array_map($this->zone(...), $cards));
    }

    /** Inquisition; Machinist's Dismissal: what is in a hand. */
    public function testWhatIsInAHand(): void
    {
        $this->bear(1, 'White', '', ['colors' => ['W'], 'manaCost' => '{W}'], zone: GameObject::HAND);
        $this->bear(1, 'Green', zone: GameObject::HAND);
        $id = $this->made(0, 'Sorcery', 'Target player reveals their hand. CARDNAME deals damage to that player equal to the number of white cards in their hand.', [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ['p:1']);
        $this->settle();
        $this->assertSame(19, $this->life(1));

        $this->made(0, 'Artifact');
        $this->made(0, 'Artifact', '', [], GameObject::HAND);
        $spell = $this->made(0, 'Sorcery', "This spell costs {1} less to cast for each artifact you control and each artifact card in your hand.\nYou gain 2 life.", ['manaCost' => '{3}'], GameObject::HAND);
        $this->assertNull($this->how($spell));
        $this->lands(0, 'Forest', 1);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame(22, $this->life(0));
    }

    /** Kain, Traitorous Dragoon: all of it to whoever dealt the damage. */
    public function testThatPlayerGainsControlOfIt(): void
    {
        $kain = $this->bear(0, 'Kain', "Jump — During your turn, CARDNAME has flying.\nWhenever CARDNAME deals combat damage to a player, that player gains control of CARDNAME. If they do, you draw that many cards, create that many tapped Treasure tokens, then lose that much life.");
        $this->attacks($kain);
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([1, 18, 18], [$this->game->objects[$kain]->controller, $this->life(0), $this->life(1)]);
        $this->assertCount(2, $this->game->players[0]->hand);
        $this->assertSame([true, true], array_map(fn (GameObject $o) => $o->tapped, $this->tokens(0)));
    }

    /** Caged Sun: one more of the color, however many the land makes. */
    public function testOneMoreOfTheColor(): void
    {
        $sun = $this->made(0, 'Artifact', "As CARDNAME enters, choose a color.\nCreatures you control of the chosen color get +1/+1.\nWhenever a land's ability causes you to add one or more mana of the chosen color, add an additional one mana of that color.", [], GameObject::HAND);
        $bear = $this->bear(0, 'Bear');
        $this->game->cast(0, $sun);
        $this->settle();
        $this->word('G');
        $this->assertSame(3, $this->game->power($this->game->objects[$bear]));
        $this->lands(0, 'Forest', 1);
        $dear = $this->made(0, 'Sorcery', 'You gain 3 life.', ['manaCost' => '{G}{G}'], GameObject::HAND);
        $this->game->cast(0, $dear);
        $this->settle();
        $this->assertSame(23, $this->life(0));
        $this->lands(0, 'Mountain', 1);
        $this->assertNull($this->how($this->made(0, 'Sorcery', 'You gain 3 life.', ['manaCost' => '{R}{R}'], GameObject::HAND)));
    }

    /** Deadly Cover-Up: all of that name, and a card for each that was in the hand. */
    public function testAllOfThatName(): void
    {
        $this->game->players[1]->library = [];
        [$deck] = $this->onTop(1, ['Name'], ['Filler'], ['Filler'], ['Filler']);
        $dead = $this->bear(1, 'Name', zone: GameObject::GRAVEYARD);
        $held = $this->bear(1, 'Name', zone: GameObject::HAND);
        $fuel = $this->bear(0, 'Fuel', '', ['manaCost' => '{6}'], zone: GameObject::GRAVEYARD);
        $id = $this->made(0, 'Sorcery', "As an additional cost to cast this spell, you may collect evidence 6.\nDestroy all creatures. If evidence was collected, exile a card from an opponent's graveyard. Then search its owner's graveyard, hand, and library for any number of cards with that name and exile them. That player shuffles, then draws a card for each card exiled from their hand this way.", [], GameObject::HAND);
        $this->game->cast(0, $id, 0, [], 'evidence');
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($fuel));
        for ($i = 0; $i < 3 && ($choice = $this->game->choiceAwaiting()) !== null; $i++) {
            match ($choice['type']) {
                'pick' => $this->answer($dead),
                'sacrifice' => $this->picks([$dead]),
                default => $this->takes($choice['eligible'] ?? []),
            };
        }
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), [$dead, $held, $deck]));
        $this->assertCount(1, $this->game->players[1]->hand);
    }

    /** Hollow Marauder: a card for whoever did not discard one that is worth enough. */
    public function testACardWorthFourOrMore(): void
    {
        foreach (['{4}' => 0, '{3}' => 1] as $cost => $drawn) {
            $this->bear(1, 'Card', '', ['manaCost' => $cost], zone: GameObject::HAND);
            $hand = count($this->game->players[0]->hand);
            $this->does('When CARDNAME enters, any number of target opponents each discard a card. For each of those opponents who didn\'t discard a card with mana value 4 or greater, draw a card.', [], 0, ['power' => '2', 'toughness' => '2'], 'Creature — Specter');
            if ($this->game->triggerAwaitingTargets() !== null) {
                $this->aims('p:1');
            }
            $this->assertSame([[], $hand + $drawn], [$this->game->players[1]->hand, count($this->game->players[0]->hand)]);
        }
    }

    /** Dragon-Kami's Egg: what the Saga hid under hatching counters, once a Dragon dies. */
    public function testHatchedOnceADragonDies(): void
    {
        [$under, $dragon, $top] = $this->onTop(0, ['Under'], ['Hidden', 'Creature — Dragon', '', ['manaCost' => '{7}']], ['Top']);
        $this->does('You gain 2 life. Look at the top three cards of your library. Exile one of them face down with a hatching counter on it, then put the rest on the bottom of your library in any order.');
        $this->takes([$dragon]);
        if ($this->game->choiceAwaiting() !== null) {
            $this->game->arrange(0, []);
            $this->settle();
        }
        $card = $this->game->objects[$dragon];
        $this->assertSame([GameObject::EXILE, 'face down', 1], [$card->zone, $card->exiledBy, $card->counter('hatching')]);
        $egg = $this->made(0, 'Enchantment Creature — Egg', 'Whenever this creature or a Dragon you control dies, you may cast a creature spell from among cards you own in exile with hatching counters on them without paying its mana cost.');
        $this->game->cast(0, $this->made(0, 'Sorcery', 'Destroy target creature.', ['name' => 'Kill'], GameObject::HAND), 0, ["o:{$egg}"]);
        $this->resolveOne();
        $this->resolveOne();
        $this->restore();
        $this->assertSame('mf', $this->how($dragon));
        $this->game->cast(0, $dragon, 0, [], 'mf');
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, false], [$this->zone($dragon), $this->game->objects[$dragon]->faceDown]);
        $this->assertSame([GameObject::LIBRARY, GameObject::LIBRARY], [$this->zone($under), $this->zone($top)]);
    }

    /** The Incredible Hulk: another combat only when he is attacking. */
    public function testAnotherCombatWhenHeIsAttacking(): void
    {
        $hulk = $this->bear(0, 'Hulk', 'Enrage — Whenever Hulk is dealt damage, put a +1/+1 counter on him. If he\'s attacking, untap him and there is an additional combat phase after this phase.', ['toughness' => '9']);
        $this->does('CARDNAME deals 1 damage to target creature.', [$hulk]);
        $this->assertSame(1, $this->counters($hulk));
        $this->attacks($hulk);
        $this->does('CARDNAME deals 1 damage to target creature.', [$hulk], 0, [], 'Instant');
        $this->assertSame([2, false], [$this->counters($hulk), $this->game->objects[$hulk]->tapped]);
        $this->passUntil(Step::EndCombat);
        $this->passUntil(Step::DeclareAttackers, 1);
        $this->assertSame('attack', $this->game->decision(0));
    }

    /** Soul Partition: its owner may play it, and an opponent of who cast this pays two more. */
    public function testItsOwnerPaysTwoMore(): void
    {
        $text = 'Exile target nonland permanent. For as long as that card remains exiled, its owner may play it. A spell cast by an opponent this way costs {2} more to cast.';
        $mine = $this->bear(0, 'Mine', '', ['manaCost' => '{1}']);
        $theirs = $this->bear(1, 'Theirs', '', ['manaCost' => '{1}']);
        $this->does($text, [$mine], 0, [], 'Instant');
        $this->does($text, [$theirs], 0, [], 'Instant');
        $this->lands(0, 'Forest', 1);
        $this->assertNotNull($this->how($mine));
        $this->assertNull($this->how($theirs));
        $this->game->cast(0, $mine, 0, [], $this->how($mine));
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($mine));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->lands(1, 'Forest', 2);
        $this->assertNull($this->how($theirs, 1));
        $this->lands(1, 'Forest', 1);
        $this->game->cast(1, $theirs, 0, [], $this->how($theirs, 1));
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($theirs));
        $this->assertCount(3, array_filter($this->game->permanents(1), fn (GameObject $o) => $o->tapped));
    }

    /** Become Anonymous: three cards, cloaked and tapped. */
    public function testCloakedAndTapped(): void
    {
        $bear = $this->bear(0, 'Bear');
        [$under, $second, $top] = $this->onTop(0, ['Under'], ['Second'], ['Top']);
        $this->does('Exile target nontoken creature you own and the top two cards of your library in a face-down pile, shuffle that pile, then cloak those cards. They enter tapped.', [$bear], 0, [], 'Instant');
        foreach ([$bear, $second, $top] as $id) {
            $one = $this->game->objects[$id];
            $this->assertSame([GameObject::BATTLEFIELD, true, true, 2], [$one->zone, $one->faceDown, $one->tapped, $this->game->power($one)]);
        }
        $this->assertSame(GameObject::LIBRARY, $this->zone($under));
    }

    /** Cautery Sliver: every Sliver has both, and only a Sliver is a creature that can be saved. */
    public function testEverySliverHasBoth(): void
    {
        $this->bear(0, 'Cautery', "All Slivers have \"{0}, Sacrifice this permanent: This permanent deals 1 damage to any target.\"\nAll Slivers have \"{0}, Sacrifice this permanent: Prevent the next 1 damage that would be dealt to target player, planeswalker, or Sliver creature this turn.\"", [], 'Creature — Sliver');
        [$one, $two, $three] = [$this->bear(0, 'One', '', [], 'Creature — Sliver'), $this->bear(0, 'Two', '', [], 'Creature — Sliver'), $this->bear(0, 'Three', '', [], 'Creature — Sliver')];
        $bear = $this->bear(1, 'Bear');
        $this->uses($one, 0, ['p:1']);
        $this->assertSame(19, $this->life(1));
        $this->rejects(fn () => $this->game->activate(0, $two, 1, ["o:{$bear}"]));
        $this->uses($two, 1, [$three]);
        $this->does('CARDNAME deals 2 damage to target creature.', [$three]);
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($three), $this->game->objects[$three]->damage]);
    }

    /** Curse of Echoes: the other player may copy it, and aim the copy anew. */
    public function testTheOtherPlayerMayCopyIt(): void
    {
        $curse = $this->made(0, 'Enchantment — Aura Curse', "Enchant player\nWhenever enchanted player casts an instant or sorcery spell, each other player may copy that spell and may choose new targets for the copy they control.", [], GameObject::HAND);
        $this->game->cast(0, $curse, 0, ['p:1']);
        $this->settle();
        $this->game->cast(0, $this->made(0, 'Sorcery', 'CARDNAME deals 2 damage to target player.', [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
        $this->assertSame([20, 18], [$this->life(0), $this->life(1)]);
        $this->passUntil(Step::PrecombatMain, 2);
        $bolt = $this->made(1, 'Instant', 'CARDNAME deals 3 damage to target player.', [], GameObject::HAND);
        $this->game->cast(1, $bolt, 0, ['p:0']);
        $this->settle();
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->restore();
        $this->aims('p:1');
        $this->assertSame([17, 15], [$this->life(0), $this->life(1)]);
    }

    /** Incriminate: of one player, and that player says which. */
    public function testOneOfTheTwoIsSacrificed(): void
    {
        $text = 'Choose two target creatures controlled by the same player. That player sacrifices one of them of their choice.';
        [$one, $two, $third] = [$this->bear(1, 'One'), $this->bear(1, 'Two'), $this->bear(1, 'Third')];
        $mine = $this->bear(0, 'Mine');
        $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$one}", "o:{$mine}"]));
        $this->game->cast(0, $spell, 0, ["o:{$one}", "o:{$two}"]);
        $this->settle();
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([1, [$one, $two]], [$choice['seat'], array_values($choice['cards'])]);
        $this->picks([$two], 1);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$one, $two, $third]));
    }

    /** Rona, Disciple of Gix: spells, of both ways to exile, for their cost. */
    public function testSpellsExiledWithIt(): void
    {
        $rona = $this->made(0, 'Legendary Creature — Human Artificer', "When CARDNAME enters, you may exile target historic card from your graveyard.\nYou may cast spells from among cards exiled with CARDNAME.\n{T}: Exile the top card of your library.", ['power' => '3', 'toughness' => '3'], GameObject::HAND);
        $relic = $this->made(0, 'Artifact', '', [], GameObject::GRAVEYARD);
        $plain = $this->bear(0, 'Plain', zone: GameObject::GRAVEYARD);
        $other = $this->bear(0, 'Other', zone: GameObject::EXILE);
        $this->onTop(0, ['Forest', 'Basic Land — Forest'], ['Spell', 'Sorcery', 'You gain 3 life.', ['manaCost' => '{1}']]);
        $this->game->cast(0, $rona);
        $this->settle();
        $this->says('accept');
        $this->assertSame([GameObject::EXILE, GameObject::GRAVEYARD], [$this->zone($relic), $this->zone($plain)]);
        $this->game->objects[$rona]->sick = false;
        $spell = array_values(array_slice($this->game->players[0]->library, -1))[0];
        $this->uses($rona);
        $this->assertNull($this->how($spell));
        $this->lands(0, 'Forest', 1);
        $this->assertNull($this->how($other));
        $this->game->cast(0, $spell, 0, [], $this->how($spell));
        $this->settle();
        $this->assertSame(23, $this->life(0));
        $this->game->cast(0, $relic, 0, [], $this->how($relic));
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($relic));
        $this->game->objects[$rona]->tapped = false;
        $land = array_values(array_slice($this->game->players[0]->library, -1))[0];
        $this->uses($rona);
        $this->assertSame(GameObject::EXILE, $this->zone($land));
        $this->assertNull($this->how($land));
    }

    /** Officious Interrogation: more for the second player, and as many Clues as both have creatures. */
    public function testMoreForTheSecondPlayer(): void
    {
        $this->bear(0, 'One');
        $this->bear(1, 'Two');
        $this->bear(1, 'Three');
        $card = fn () => $this->made(0, 'Instant', "This spell costs {W}{U} more to cast for each target beyond the first.\nChoose any number of target players. Investigate X times, where X is the total number of creatures those players control.", ['manaCost' => '{W}{U}'], GameObject::HAND);
        $this->lands(0, 'Plains', 1);
        $this->lands(0, 'Island', 1);
        $first = $card();
        $this->rejects(fn () => $this->game->cast(0, $first, 0, ['p:0', 'p:1']));
        $this->game->cast(0, $first, 0, ['p:1', '-']);
        $this->settle();
        $this->assertCount(2, $this->tokens(0));
        $this->lands(0, 'Plains', 2);
        $this->lands(0, 'Island', 2);
        $this->game->cast(0, $card(), 0, ['p:0', 'p:1']);
        $this->settle();
        $this->assertCount(2 + 3, $this->tokens(0));
    }

    /** Crush Underfoot: a Giant of its caster's choice, which is no target. */
    public function testAGiantOfItsChoice(): void
    {
        $text = 'Choose a Giant creature you control. It deals damage equal to its power to target creature.';
        $foe = $this->bear(1, 'Foe', '', ['power' => '9', 'toughness' => '9']);
        $this->does($text, [$foe]);
        $this->assertSame(0, $this->game->objects[$foe]->damage);
        [$small, $large] = [$this->bear(0, 'Small', '', ['power' => '3'], 'Creature — Giant'), $this->bear(0, 'Large', 'Lifelink', ['power' => '5'], 'Creature — Giant')];
        $this->bear(0, 'Bear', '', ['power' => '8', 'toughness' => '8']);
        $this->does($text, [$foe]);
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([$small, $large], array_values($choice['cards'] ?? $choice['eligible']));
        $choice['type'] === 'pick' ? $this->answer($large) : $this->picks([$large]);
        $this->assertSame([5, 25], [$this->game->objects[$foe]->damage, $this->life(0)]);
    }

    /** Crystalline Giant: always a kind it does not have yet. */
    public function testAKindItDoesNotHaveYet(): void
    {
        $giant = $this->made(0, 'Artifact Creature — Giant', "At the beginning of combat on your turn, choose a kind of counter at random that this creature doesn't have on it from among flying, first strike, and +1/+1. Put a counter of that kind on this creature.", ['power' => '3', 'toughness' => '3']);
        $this->game->objects[$giant]->addCounters('flying', 1);
        foreach ([1, 3, 5, 7] as $n => $turn) {
            $this->passUntil(Step::BeginCombat, $turn);
            $this->settle();
            $counters = [$this->counters($giant, 'flying'), $this->counters($giant, 'first strike'), $this->counters($giant)];
            $this->assertSame([1, min(3, $n + 2)], [max($counters), array_sum($counters)]);
        }
    }

    /** Niv-Mizzet, Guildpact: pairs, not permanents. */
    public function testAsManyAsColorPairs(): void
    {
        $niv = $this->bear(0, 'Niv', 'Whenever CARDNAME deals combat damage to a player, it deals X damage to any target, target player draws X cards, and you gain X life, where X is the number of different color pairs among permanents you control that are exactly two colors.', ['colors' => ['W', 'U', 'B', 'R', 'G'], 'power' => '1']);
        foreach ([['W', 'U'], ['U', 'W'], ['B', 'G'], ['R'], ['W', 'B', 'R']] as $n => $colors) {
            $this->bear(0, "Of {$n}", '', ['colors' => $colors]);
        }
        $this->bear(1, 'Theirs', '', ['colors' => ['R', 'W']]);
        $this->attacks($niv);
        $this->passUntil(Step::CombatDamage);
        $this->aims('p:1', 'p:0');
        $this->assertSame([22, 17, 2], [$this->life(0), $this->life(1), count($this->game->players[0]->hand)]);
    }

    /** Cherished Hatchling: at any time, and the permanent has what the spell gained. */
    public function testWhatTheSpellGained(): void
    {
        $egg = $this->bear(0, 'Hatchling', "When this creature dies, you may cast Dinosaur spells this turn as though they had flash, and whenever you cast a Dinosaur spell this turn, it gains \"When this creature enters, you may have it fight another target creature.\"", [], 'Creature — Dinosaur');
        $foe = $this->bear(1, 'Foe', '', ['power' => '1', 'toughness' => '3']);
        $dino = $this->bear(0, 'Dino', '', ['manaCost' => '{0}', 'power' => '4', 'toughness' => '4'], 'Creature — Dinosaur', GameObject::HAND);
        $bear = $this->bear(0, 'Bear', '', ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->passUntil(Step::BeginCombat);
        $this->assertNull($this->how($dino));
        $this->does('Destroy target creature.', [$egg], 0, [], 'Instant');
        $this->assertNull($this->how($bear));
        $this->game->cast(0, $dino);
        $this->settle();
        $this->aims($foe);
        $this->assertSame([GameObject::GRAVEYARD, 1], [$this->zone($foe), $this->game->objects[$dino]->damage]);
        $this->passUntil(Step::PrecombatMain, 3);
        $late = $this->bear(0, 'Late', '', ['manaCost' => '{0}'], 'Creature — Dinosaur', GameObject::HAND);
        $this->bear(1, 'Next');
        $this->game->cast(0, $late);
        $this->settle();
        $this->assertNull($this->game->triggerAwaitingTargets());
    }

    /** Nicol Bolas, Dragon-God: of a hand or the battlefield, and who has no legend loses. */
    public function testOfAHandOrTheBattlefield(): void
    {
        $bolas = $this->made(0, 'Legendary Planeswalker — Bolas', "CARDNAME has all loyalty abilities of all other planeswalkers on the battlefield.\n[+1]: You draw a card. Each opponent exiles a card from their hand or a permanent they control.\n[−8]: Each opponent who doesn't control a legendary creature or planeswalker loses the game.", ['loyalty' => '9']);
        $held = $this->bear(1, 'Held', zone: GameObject::HAND);
        $bear = $this->bear(1, 'Bear');
        $mine = $this->bear(0, 'Mine');
        $legend = $this->bear(1, 'Legend', type: 'Legendary Creature — Bear');
        $this->uses($bolas);
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(1, $choice['seat']);
        $this->assertEqualsCanonicalizing([$held, $bear, $legend], $choice['cards']);
        $this->restore();
        $this->picks([$held], 1);
        $this->assertSame([GameObject::EXILE, GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$held, $bear, $mine]));
        $this->passUntil(Step::PrecombatMain, 3);
        $this->uses($bolas, 1);
        $this->assertNull($this->game->winner);
        $again = $this->made(0, 'Legendary Planeswalker — Bolas', "[−8]: Each opponent who doesn't control a legendary creature or planeswalker loses the game.", ['loyalty' => '9', 'name' => 'Again']);
        $this->does('Destroy target creature.', [$legend]);
        $this->uses($again);
        $this->assertSame(0, $this->game->winner);
    }

    /** Valki, God of Lies: a creature card of the hand, until he leaves, and a copy of it for its mana value. */
    public function testACopyOfTheCardOfAHand(): void
    {
        $held = $this->bear(1, 'Held', 'Flying', ['manaCost' => '{2}', 'power' => '4'], zone: GameObject::HAND);
        $land = $this->made(1, 'Basic Land — Forest', '', [], GameObject::HAND);
        $valki = $this->made(0, 'Legendary Creature — God', "When CARDNAME enters, each opponent reveals their hand. For each opponent, exile a creature card they revealed this way until CARDNAME leaves the battlefield.\n{X}: Choose a creature card exiled with CARDNAME with mana value X. CARDNAME becomes a copy of that card.", ['power' => '2', 'toughness' => '1'], GameObject::HAND);
        $this->game->cast(0, $valki);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->takes([$held]);
        }
        $this->assertSame([GameObject::EXILE, GameObject::HAND], [$this->zone($held), $this->zone($land)]);
        $this->lands(0, 'Forest', 3);
        $this->uses($valki, 0, [], 0, 1);
        $this->assertNotSame('Held', $this->game->objects[$valki]->name());
        $this->uses($valki, 0, [], 0, 2);
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer($held);
        }
        $this->assertSame(['Held', 4], [$this->game->objects[$valki]->name(), $this->game->power($this->game->objects[$valki])]);
        $this->does('Destroy target creature.', [$valki]);
        $this->assertSame(GameObject::HAND, $this->zone($held));
    }

    /** Oblivion Sower: also lands that were in exile before. */
    public function testLandsThatPlayerOwnsFromExile(): void
    {
        [$bear, $mountain, , $island] = $this->onTop(1, ['Bear'], ['Mountain', 'Basic Land — Mountain'], ['Two'], ['Island', 'Basic Land — Island']);
        $before = $this->made(1, 'Basic Land — Swamp', '', [], GameObject::EXILE);
        $mine = $this->made(0, 'Basic Land — Plains', '', [], GameObject::EXILE);
        $id = $this->made(0, 'Creature — Eldrazi', 'When you cast this spell, target opponent exiles the top four cards of their library, then you may put any number of land cards that player owns from exile onto the battlefield under your control.', ['power' => '5', 'toughness' => '8'], GameObject::HAND);
        $this->game->cast(0, $id);
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->aims('p:1');
        } else {
            $this->settle();
        }
        // What is in exile besides is the opening hand; see setUp().
        $this->assertSame([], array_diff([$mountain, $island, $before], $this->game->choiceAwaiting()['eligible']));
        $this->assertSame([$bear, $mine], array_values(array_diff([$bear, $mine], $this->game->choiceAwaiting()['eligible'])));
        $this->takes([$mountain, $before]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD, GameObject::EXILE, GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), [$mountain, $before, $island, $bear, $mine]));
        $this->assertSame([0, 1], [$this->game->objects[$before]->controller, $this->game->objects[$before]->owner]);
    }

    /** Recursive Recruitment: one for every three, and only from a graveyard. */
    public function testOneForEveryThreeCards(): void
    {
        for ($i = 0; $i < 7; $i++) {
            $this->bear(0, "Dead {$i}", zone: GameObject::GRAVEYARD);
        }
        $id = $this->made(0, 'Sorcery', "Create two 2/2 colorless Wizard Soldier creature tokens named Cadet. If this spell was cast from a graveyard, put a +1/+1 counter on each of them for every three cards in your graveyard.\nFlashback {0}", [], GameObject::HAND);
        $this->game->cast(0, $id);
        $this->settle();
        $this->assertSame([0, 0], array_map(fn (GameObject $o) => $o->counter('+1/+1'), $this->tokens(0)));
        $this->game->cast(0, $id, 0, [], $this->how($id));
        $this->settle();
        $this->assertSame([0, 0, 2, 2], array_map(fn (GameObject $o) => $o->counter('+1/+1'), $this->tokens(0)));
        $this->assertSame(['Cadet'], array_values(array_unique(array_map(fn (GameObject $o) => $o->name(), $this->tokens(0)))));
    }

    /** Eladamri, Korvecdal: of the hand, or else what is on top, with two others tapped. */
    public function testOfTheHandOrTheTop(): void
    {
        $elf = $this->bear(0, 'Elf', '{T}, Tap two untapped creatures you control: Reveal a card from your hand or the top card of your library. If you reveal a creature card this way, put it onto the battlefield. Activate only during your turn.');
        $this->bear(0, 'One');
        $this->rejects(fn () => $this->game->activate(0, $elf, 0));
        $two = $this->bear(0, 'Two');
        $held = $this->bear(0, 'Held', zone: GameObject::HAND);
        [$top] = $this->onTop(0, ['Top']);
        $this->uses($elf);
        $this->assertTrue($this->game->objects[$two]->tapped);
        $this->answer(null);
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD], [$this->zone($held), $this->zone($top)]);
        foreach ($this->game->permanents(0) as $one) {
            $one->tapped = false;
        }
        $this->uses($elf);
        $this->answer($held);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($held));
    }
}
