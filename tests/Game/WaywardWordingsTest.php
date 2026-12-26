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
 * More wordings that one card or two have: whom creatures have to attack,
 * tokens created instead of others, what is seen of cards exiled face
 * down, and the like.
 *
 * @covers \MTGPocket\Game\WordingText
 * @covers \MTGPocket\Game\CombatText
 * @covers \MTGPocket\Game\ReplaceText
 * @covers \MTGPocket\Game\Replacing
 * @covers \MTGPocket\Game\FaceDown
 */
final class WaywardWordingsTest extends CopyTestCase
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

    private function uses(int $id, int $index = 0, array $targets = [], int $seat = 0): void
    {
        $this->game->activate($seat, $id, $index, array_map(fn (int|string $target) => is_int($target) ? "o:{$target}" : $target, $targets));
        $this->settle();
    }

    private function attacks(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, $ids);
        $this->settle();
    }

    /** @return string[] */
    private function sizes(int $seat): array
    {
        return array_map(fn (GameObject $o) => $this->game->power($o).'/'.$this->game->toughness($o), $this->tokens($seat));
    }

    /** Ritual of the Returned, Kalitas: as strong as the one, and as tough. */
    public function testATokenOfTwoSizes(): void
    {
        $card = $this->bear(0, 'Ogre', '', ['power' => '5', 'toughness' => '2'], 'Creature — Ogre', GameObject::GRAVEYARD);
        $this->does("Exile target creature card from your graveyard. Create a black Zombie creature token. Its power is equal to that card's power and its toughness is equal to that card's toughness.", [$card]);
        $this->assertSame([['5/2'], GameObject::EXILE], [$this->sizes(0), $this->zone($card)]);

        $wall = $this->bear(1, 'Wall', '', ['power' => '0', 'toughness' => '7']);
        $this->does("Destroy target creature. If that creature dies this way, create a black Vampire creature token. Its power is equal to that creature's power and its toughness is equal to that creature's toughness.", [$wall]);
        $this->assertSame(['5/2', '0/7'], $this->sizes(0));

        // What can't be destroyed makes none.
        $god = $this->bear(1, 'God', 'Indestructible', ['power' => '4', 'toughness' => '4']);
        $this->does("Destroy target creature. If that creature dies this way, create a black Vampire creature token. Its power is equal to that creature's power and its toughness is equal to that creature's toughness.", [$god]);
        $this->assertCount(2, $this->tokens(0));
    }

    /** Joint Assault: what it is paired with gets it too. */
    public function testWhatItIsPairedWith(): void
    {
        $text = "Target creature gets +2/+2 until end of turn. If it's paired with a creature, that creature also gets +2/+2 until end of turn.";
        $lone = $this->bear(0, 'Lone');
        $this->does($text, [$lone]);
        $this->assertSame([4, 4], [$this->game->power($this->game->objects[$lone]), $this->game->toughness($this->game->objects[$lone])]);

        $bonded = $this->bear(0, 'Bonded', 'Soulbond', ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $bonded);
        $this->settle();
        $this->assertSame($lone, $this->game->partner($this->game->objects[$bonded])?->id);
        $this->does($text, [$bonded]);
        $this->assertSame([6, 4], [$this->game->power($this->game->objects[$lone]), $this->game->power($this->game->objects[$bonded])]);
    }

    /** Flowering Lumberknot. */
    public function testOnlyWhilePairedWithSoulbond(): void
    {
        $knot = $this->bear(0, 'Knot', "CARDNAME can't attack or block unless it's paired with a creature with soulbond.");
        $this->assertNotContains($knot, $this->game->attackCandidates());
        $bonded = $this->bear(0, 'Bonded', 'Soulbond', ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $bonded);
        $this->settle();
        $this->assertContains($knot, $this->game->attackCandidates());
        $this->does('Destroy target creature.', [$bonded]);
        $this->assertNotContains($knot, $this->game->attackCandidates());
    }

    /** Hunting Wilds: only what was found, and only when it was kicked. */
    public function testForestsThatBecomeCreatures(): void
    {
        $text = "Kicker {3}{G}\nSearch your library for up to two Forest cards, put them onto the battlefield tapped, then shuffle.\nIf CARDNAME was kicked, untap all Forests put onto the battlefield this way. They become 3/3 green creatures with haste that are still lands.";
        $this->lands(0, 'Forest', 4);
        $old = array_map(fn (GameObject $o) => $o->id, $this->game->permanents(0));
        $found = [$this->made(0, 'Basic Land — Forest', '', ['supertypes' => ['Basic']], GameObject::LIBRARY), $this->made(0, 'Land — Forest', '', [], GameObject::LIBRARY)];
        $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, [], 'kick');
        $this->settle();
        $this->game->take(0, $found);
        $this->settle();
        foreach ($found as $id) {
            $land = $this->game->objects[$id];
            $this->assertSame([GameObject::BATTLEFIELD, false, 3, true], [$land->zone, $land->tapped, $this->game->power($land), $land->definition()->isLand()]);
        }
        foreach ($old as $id) {
            $this->assertFalse($this->game->objects[$id]->definition()->isCreature());
        }
    }

    /** Eriette of the Charmed Apple: only an Aura of yours, and only against you. */
    public function testEnchantedByAnAuraOfYours(): void
    {
        $this->made(1, 'Enchantment', "Each creature that's enchanted by an Aura you control can't attack you or planeswalkers you control.");
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $this->game->pass(0);
        foreach ([[1, $one], [0, $two]] as [$seat, $bear]) {
            $aura = $this->made($seat, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +1/+1.", [], GameObject::BATTLEFIELD);
            $this->game->objects[$aura]->attachedTo = $bear;
        }
        $this->assertSame([$two], $this->game->attackCandidates());
    }

    /** Alluring Siren, Gideon: the player, or that planeswalker, and nothing else. */
    public function testWhomItHasToAttack(): void
    {
        $gideon = $this->made(1, 'Legendary Planeswalker — Gideon', "[+2]: Up to one target creature an opponent controls attacks CARDNAME during its controller's next turn if able.", ['loyalty' => '4']);
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->activate(1, $gideon, 0, ["o:{$one}"]);
        $this->settle();
        $siren = $this->bear(1, 'Siren', '{T}: Target creature an opponent controls attacks you this turn if able.');
        $this->restore();
        $this->passUntil(Step::Upkeep, 3);
        if ($this->game->priority === 0) {
            $this->game->pass(0);
        }
        $this->game->activate(1, $siren, 0, ["o:{$two}"]);
        $this->settle();
        $this->passUntil(Step::DeclareAttackers);
        // Told to attack the other way around.
        $this->game->declareAttackers(0, [$two], [$two => $gideon]);
        $this->assertSame($gideon, $this->game->attackedBy($one)?->id);
        $this->assertNull($this->game->attackedBy($two));
    }

    /** Public Enemy: whoever controls the enchanted creature. */
    public function testEverythingAttacksItsController(): void
    {
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(1, 'Two')];
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nAll creatures attack enchanted creature's controller each combat if able.");
        $this->game->objects[$aura]->attachedTo = $two;
        $this->attacks();
        $this->assertArrayHasKey($one, $this->game->attackers);
    }

    public function testNothingAttacksItsOwnController(): void
    {
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(1, 'Two')];
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nAll creatures attack enchanted creature's controller each combat if able.");
        $this->game->objects[$aura]->attachedTo = $one;
        $this->attacks();
        $this->assertSame([], $this->game->attackers);
    }

    /** Bane Alley Broker, Jester's Scepter: seen by one player only, while it is there. */
    public function testWhoSeesACardExiledFaceDown(): void
    {
        $top = $this->bear(1, 'Hidden', zone: GameObject::LIBRARY);
        $this->game->cast(0, $this->made(0, 'Sorcery', "Exile the top card of target player's library face down. You may look at that card for as long as it remains exiled.", [], GameObject::HAND), 0, ['p:1']);
        $this->settle();
        $names = fn (int $seat): array => array_map(fn (GameObject $o) => $o->id, $this->game->seenInExile($seat));
        $this->assertSame([[$top], []], [$names(0), $names(1)]);
        $this->restore();
        $this->assertSame([[$top], []], [$names(0), $names(1)]);

        $other = $this->bear(1, 'Unseen', zone: GameObject::LIBRARY);
        $broker = $this->bear(0, 'Broker', "{T}: Exile the top card of target player's library face down.\nYou may look at cards exiled with CARDNAME.");
        $this->uses($broker, 0, ['p:1']);
        $this->assertSame([[$top, $other], []], [$names(0), $names(1)]);
        $this->does('Destroy target creature.', [$broker]);
        $this->assertSame([$top], $names(0));
    }

    /** Clone Shell: it is seen by all, and enters only as a creature. */
    public function testTheExiledCardIsTurnedFaceUp(): void
    {
        foreach (['Creature — Bear' => GameObject::BATTLEFIELD, 'Sorcery' => GameObject::EXILE] as $type => $zone) {
            $card = $this->made(1, $type, '', ['power' => '1', 'toughness' => '1'], GameObject::LIBRARY);
            $shell = $this->bear(0, 'Shell', "{T}: Exile the top card of target player's library face down.\nWhen CARDNAME dies, turn the exiled card face up. If it's a creature card, put it onto the battlefield under your control.");
            $this->uses($shell, 0, ['p:1']);
            $this->does('Destroy target creature.', [$shell]);
            $this->assertSame([$zone, null], [$this->zone($card), $this->game->objects[$card]->exiledBy]);
        }
        $this->assertCount(1, array_filter($this->game->permanents(0), fn (GameObject $o) => $o->owner === 1));
    }

    /** Pyxis of Pandemonium: each card goes to its owner. */
    public function testEachPlayerGetsTheirOwn(): void
    {
        $cards = [$this->bear(0, 'Mine', zone: GameObject::LIBRARY), $this->bear(1, 'Theirs', zone: GameObject::LIBRARY)];
        $pyxis = $this->made(0, 'Artifact', "{T}: Each player exiles the top card of their library face down.\nSacrifice CARDNAME: Each player turns face up all cards they own exiled with CARDNAME, then puts all permanent cards among them onto the battlefield.");
        $this->uses($pyxis);
        $this->assertSame([GameObject::EXILE, GameObject::EXILE], array_map($this->zone(...), $cards));
        $this->uses($pyxis, 1);
        $this->assertSame([0, 1], array_map(fn (int $id) => $this->game->objects[$id]->controller, $cards));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], array_map($this->zone(...), $cards));
    }

    /** Grimoire Thief: only spells with those names. */
    public function testSpellsWithThoseNamesAreCountered(): void
    {
        $this->bear(1, 'Twin', zone: GameObject::LIBRARY);
        $thief = $this->bear(1, 'Thief', "{T}: Exile the top card of target player's library face down.\nSacrifice CARDNAME: Turn all cards exiled with CARDNAME face up. Counter all spells with those names.");
        $this->game->pass(0);
        $this->game->activate(1, $thief, 0, ['p:1']);
        $this->resolveOne();
        $twin = $this->bear(0, 'Twin', more: ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $twin);
        $this->game->pass(0);
        $this->game->activate(1, $thief, 1);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($twin));
    }

    /** Glimpse the Impossible: only those that are still there. */
    public function testCardsThatRemainExiled(): void
    {
        $cards = array_map(fn (int $n) => $this->made(0, 'Land', '', ['name' => "Land {$n}"], GameObject::LIBRARY), [1, 2, 3]);
        $this->does('Exile the top three cards of your library. You may play those cards this turn. At the beginning of the next end step, if any of those cards remain exiled, put them into your graveyard, then create a 0/1 colorless Eldrazi Spawn creature token for each card put into your graveyard this way. Those tokens have "Sacrifice CARDNAME: Add {C}."');
        $this->game->playLand(0, $cards[1]);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], array_map($this->zone(...), $cards));
        $this->assertCount(2, $this->tokens(0));
    }

    /** Crackling Emergence: the land survives what would destroy it, for the turn. */
    public function testTheAuraInsteadOfTheLand(): void
    {
        $land = $this->made(0, 'Land — Forest', '');
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant land you control\nIf enchanted land would be destroyed, instead sacrifice CARDNAME and that land gains indestructible until end of turn.");
        $this->game->objects[$aura]->attachedTo = $land;
        $this->does('Destroy target land.', [$land]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($land), $this->zone($aura)]);
        $this->does('Destroy target land.', [$land]);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($land));
        $this->passUntil(Step::PrecombatMain, 2);
        $this->theyCast('Destroy target land.', $land);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($land));
    }

    private function theyCast(string $text, int $target): void
    {
        $this->game->cast(1, $this->made(1, 'Sorcery', $text, [], GameObject::HAND), 0, ["o:{$target}"]);
        $this->settle();
    }

    /** Dr. McCoy: the counters go, and the creature stays; not McCoy, and not one without a counter. */
    public function testCountersForItsLife(): void
    {
        $doctor = $this->bear(0, 'Doctor', 'If another creature you control with a +1/+1 counter on it would be destroyed, instead remove all +1/+1 counters from it and all damage already dealt to it is healed.', ['toughness' => '9']);
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $this->does('Put two +1/+1 counters on target creature.', [$one]);
        $this->does('CARDNAME deals 4 damage to each creature.');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, 0, 0], [$this->zone($one), $this->zone($two), $this->counters($one), $this->game->objects[$one]->damage]);
        $this->does('Put a +1/+1 counter on target creature.', [$doctor]);
        $this->does('Destroy target creature.', [$doctor]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($doctor));
    }

    /** Dragonfire Blade: for each color of what it is put on. */
    public function testEquipForEachColor(): void
    {
        $blade = $this->made(0, 'Artifact — Equipment', 'Equip {4}. This ability costs {1} less to activate for each color of the creature it targets.');
        $plain = $this->bear(0, 'Plain', more: ['colors' => []]);
        $gold = $this->bear(0, 'Gold', more: ['colors' => ['G', 'W']]);
        $this->lands(0, 'Forest', 2);
        $this->rejects(fn () => $this->game->activate(0, $blade, 0, ["o:{$plain}"]));
        $this->uses($blade, 0, ["o:{$gold}"]);
        $this->assertSame($gold, $this->game->objects[$blade]->attachedTo);
    }

    /** Embalmer's Tools: only what is in the graveyard. */
    public function testAbilitiesInTheGraveyardCostLess(): void
    {
        $this->made(0, 'Artifact', 'Activated abilities of creature cards in your graveyard cost {1} less to activate.');
        $dead = $this->bear(0, 'Dead', '{2}, Exile CARDNAME from your graveyard: You gain 3 life.', zone: GameObject::GRAVEYARD);
        $alive = $this->bear(0, 'Alive', '{2}: You gain 1 life.');
        $this->lands(0, 'Forest', 1);
        $this->rejects(fn () => $this->game->activate(0, $alive, 0));
        $this->uses($dead);
        $this->assertSame([23, GameObject::EXILE], [$this->life(0), $this->zone($dead)]);
    }

    /** Enhanced Surveillance: two more cards, only of its player. */
    public function testTwoMoreCardsSurveiled(): void
    {
        foreach (range(1, 4) as $n) {
            $this->bear(0, "Top {$n}", zone: GameObject::LIBRARY);
        }
        $this->made(0, 'Enchantment', 'You may look at an additional two cards each time you surveil.');
        $this->does('Surveil 1.');
        $this->assertCount(3, $this->game->choiceAwaiting()['cards']);
        $this->game->arrange(0, []);
        $this->settle();
        $this->does('Scry 1.');
        $this->assertCount(1, $this->game->choiceAwaiting()['cards']);
    }

    private const string JINNIE = 'If you would create one or more tokens, you may instead create that many 2/2 green Cat creature tokens with haste or that many 3/1 green Dog creature tokens with vigilance.';

    /** Jinnie Fay: as many of the kind that is chosen, or those there would be. */
    public function testOtherTokensInstead(): void
    {
        $this->bear(0, 'Jinnie', self::JINNIE);
        $text = 'Create two 1/1 white Soldier creature tokens.';
        $this->does($text);
        $this->restore();
        $this->assertSame(['those', 'Cat Token', 'Dog Token'], $this->game->choiceAwaiting()['options']);
        $this->rejects(fn () => $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'Bird Token'));
        $this->word('Dog Token');
        $this->assertSame(['3/1', '3/1'], $this->sizes(0));
        $this->does($text);
        $this->word('those');
        $this->assertSame(['3/1', '3/1', '1/1', '1/1'], $this->sizes(0));
        // Copies too, once for all of them.
        $bear = $this->bear(1, 'Bear');
        $this->does("Create two tokens that are copies of target creature.", [$bear]);
        $this->word('Cat Token');
        $this->assertCount(6, $this->tokens(0));
        $this->assertSame('Cat Token', $this->tokens(0)[5]->name());
    }

    /** Each player: only the one with the rule is asked. */
    public function testOtherTokensForOnePlayerOfTwo(): void
    {
        $this->bear(1, 'Jinnie', self::JINNIE);
        $this->does('Each player creates a 1/1 white Soldier creature token.');
        $this->assertSame(1, $this->game->choiceAwaiting()['seat']);
        $this->word('Cat Token', 1);
        $this->assertSame([['1/1'], ['2/2']], [$this->sizes(0), $this->sizes(1)]);
    }

    /** Moonlit Meditation: only the first time each turn. */
    public function testCopiesInsteadOfTheFirstTokens(): void
    {
        $dragon = $this->bear(0, 'Dragon', '', ['power' => '5', 'toughness' => '5']);
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant artifact or creature you control\nThe first time you would create one or more tokens each turn, you may instead create that many tokens that are copies of enchanted permanent.");
        $this->game->objects[$aura]->attachedTo = $dragon;
        $this->does('Create two 1/1 white Soldier creature tokens.');
        $this->word('Copy of Dragon');
        $this->does('Create a 1/1 white Soldier creature token.');
        $this->assertSame(['5/5', '5/5', '1/1'], $this->sizes(0));
    }

    /** Mirrormind Crown: attached to nothing, it does nothing. */
    public function testNoCopiesOfNothing(): void
    {
        $this->made(0, 'Artifact — Equipment', "As long as CARDNAME is attached to a creature, the first time you would create one or more tokens each turn, you may instead create that many tokens that are copies of equipped creature.\nEquip {2}");
        $this->does('Create a 1/1 white Soldier creature token.');
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(['1/1'], $this->sizes(0));
    }

    /** Nightsnare: no card taken is two they choose. */
    public function testACardTakenOrTwoDiscarded(): void
    {
        $text = "Target opponent reveals their hand. You may choose a nonland card from it. If you do, that player discards that card. If you don't, that player discards two cards.";
        $cards = array_map(fn (int $n) => $this->made(1, 'Instant', 'Draw a card.', ['name' => "Card {$n}"], GameObject::HAND), [1, 2, 3, 4]);
        $snare = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->game->cast(0, $snare, 0, ['p:1']);
        $this->settle();
        $this->game->take(0, [$cards[2]]);
        $this->settle();
        $this->assertSame([[$cards[0], $cards[1], $cards[3]], null], [$this->game->players[1]->hand, $this->game->choiceAwaiting()]);

        $snare = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->game->cast(0, $snare, 0, ['p:1']);
        $this->settle();
        $this->game->take(0, []);
        $this->settle();
        $this->assertSame('discard', $this->game->decision(1));
        $this->game->discard(1, [$cards[0], $cards[3]]);
        $this->settle();
        $this->assertSame([$cards[1]], $this->game->players[1]->hand);
    }

    /** Magus of the Scroll. */
    public function testACardShownAtRandom(): void
    {
        $magus = $this->bear(0, 'Magus', '{0}: Choose a card name, then reveal a card at random from your hand. If that card has the chosen name, CARDNAME deals 2 damage to any target.');
        $this->made(0, 'Instant', 'Draw a card.', ['name' => 'Opt'], GameObject::HAND);
        $life = $this->life(1);
        foreach (['Opt' => 2, 'Magus' => 0] as $name => $less) {
            $this->uses($magus, 0, ['p:1']);
            $this->word($name);
            $this->assertSame($life - 2, $this->life(1), $name);
        }
    }

    /** Homing Sliver: a card of the other player's has it too. */
    public function testCyclingForEveryone(): void
    {
        $this->bear(1, 'Homing', "Each Bear card in each player's hand has bearcycling {0}.");
        $card = $this->bear(0, 'Handy', zone: GameObject::HAND);
        $other = $this->bear(0, 'Ape', '', [], 'Creature — Ape', GameObject::HAND);
        $found = $this->bear(0, 'Found', zone: GameObject::LIBRARY);
        $this->assertContains($card, array_column($this->game->plays(0), 'id'));
        $this->game->cycle(0, $card);
        $this->settle();
        $this->game->take(0, [$found]);
        $this->settle();
        $this->assertSame([GameObject::GRAVEYARD, GameObject::HAND], [$this->zone($card), $this->zone($found)]);
        $this->rejects(fn () => $this->game->cycle(0, $other));
    }

    /** Assembled Alphas. */
    public function testTheCreatureAndItsController(): void
    {
        $alphas = $this->bear(0, 'Alphas', "Whenever CARDNAME blocks or becomes blocked by a creature, CARDNAME deals 3 damage to that creature and 3 damage to that creature's controller.", ['power' => '5', 'toughness' => '5']);
        $wall = $this->bear(1, 'Wall', '', ['power' => '0', 'toughness' => '9']);
        $life = $this->life(1);
        $this->attacks($alphas);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$wall => $alphas]);
        $this->settle();
        $this->assertSame([3, $life - 3], [$this->game->objects[$wall]->damage, $this->life(1)]);
    }

    /** Cyclops Gladiator: both strike, or neither. */
    public function testItStrikesBack(): void
    {
        $text = 'Whenever CARDNAME attacks, you may have it deal damage equal to its power to target creature defending player controls. If you do, that creature deals damage equal to its power to CARDNAME.';
        foreach (['accept' => [4, 3], 'decline' => [0, 0]] as $says => $harm) {
            $this->newGame();
            $cyclops = $this->bear(0, 'Cyclops', $text, ['power' => '4', 'toughness' => '4']);
            $ogre = $this->bear(1, 'Ogre', '', ['power' => '3', 'toughness' => '9']);
            $this->passUntil(Step::DeclareAttackers);
            $this->game->declareAttackers(0, [$cyclops]);
            $this->settle();
            $this->says($says);
            $this->assertSame($harm, [$this->game->objects[$ogre]->damage, $this->game->objects[$cyclops]->damage]);
        }
    }

    /** Charitable Levy. */
    public function testCollectedAndSacrificed(): void
    {
        $levy = $this->made(0, 'Enchantment', 'Whenever a player casts a noncreature spell, put a collection counter on CARDNAME. Then if there are three or more collection counters on it, sacrifice it. If you do, draw a card, then you may search your library for a Plains card, put it onto the battlefield tapped, then shuffle.');
        $plains = $this->made(0, 'Basic Land — Plains', '', ['supertypes' => ['Basic']], GameObject::LIBRARY);
        $this->bear(0, 'Top', zone: GameObject::LIBRARY);
        $this->does('You gain 1 life.');
        $this->does('You gain 1 life.');
        $this->assertSame([GameObject::BATTLEFIELD, 2], [$this->zone($levy), $this->counters($levy, 'collection')]);
        $hand = count($this->game->players[0]->hand);
        $this->does('You gain 1 life.');
        $this->assertSame([GameObject::GRAVEYARD, $hand + 1], [$this->zone($levy), count($this->game->players[0]->hand)]);
        $this->game->take(0, [$plains]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, true], [$this->zone($plains), $this->game->objects[$plains]->tapped]);
    }

    /** Sorin of House Markov: a white permanent besides the two. */
    public function testAnotherWhitePermanent(): void
    {
        $text = 'Gain control of target creature. It becomes a Vampire in addition to its other types. Put a lifelink counter on it if you control a white permanent other than that creature or CARDNAME.';
        foreach ([false, true] as $more) {
            $this->newGame();
            $source = $this->made(0, 'Enchantment', "{0}: {$text}", ['colors' => ['W'], 'manaCost' => '{W}']);
            if ($more) {
                $this->bear(0, 'White', '', ['colors' => ['W'], 'manaCost' => '{W}']);
            }
            $theirs = $this->bear(1, 'Theirs', '', ['colors' => ['W'], 'manaCost' => '{W}']);
            $this->uses($source, 0, ["o:{$theirs}"]);
            $this->assertSame([0, $more ? 1 : 0], [$this->game->objects[$theirs]->controller, $this->counters($theirs, 'lifelink')]);
        }
    }

    /** Springheart Nantuko: an Insect whenever no copy is made, also when it is on nothing. */
    public function testACopyOrAnInsect(): void
    {
        $text = "Bestow {0}\nWhenever a land you control enters, you may pay {1}{G} if CARDNAME is attached to a creature you control. If you do, create a token that's a copy of that creature. If you didn't create a token this way, create a 1/1 green Insect creature token.";
        $host = $this->bear(0, 'Host');
        $this->lands(0, 'Forest', 2);
        $spring = $this->made(0, 'Enchantment Creature — Insect', $text, ['name' => 'Spring', 'power' => '1', 'toughness' => '1']);
        $land = fn () => $this->game->playLand(0, $this->made(0, 'Land', '', [], GameObject::HAND));
        $land();
        $this->settle();
        $this->assertSame(['1/1'], $this->sizes(0));

        $this->game->players[0]->landsPlayed = 0;
        $this->game->objects[$spring]->attachedTo = $host;
        $land();
        $this->settle();
        $this->says('decline');
        $this->assertSame(['1/1', '1/1'], $this->sizes(0));

        $this->game->players[0]->landsPlayed = 0;
        $land();
        $this->settle();
        $this->says('accept');
        $this->assertSame(['1/1', '1/1', '2/2'], $this->sizes(0));
    }

    /** Sothera, the Supervoid. */
    public function testWhenAPlayerHasNoCreatures(): void
    {
        $void = $this->made(0, 'Enchantment', "{0}: Exile target creature.\nAt the beginning of your end step, if a player controls no creatures, sacrifice CARDNAME, then put a creature card exiled with it onto the battlefield under your control with two additional +1/+1 counters on it.");
        $mine = $this->bear(0, 'Mine');
        $theirs = $this->bear(1, 'Theirs');
        $this->uses($void, 0, ["o:{$theirs}"]);
        $this->bear(1, 'Another');
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($void));
        $this->newGame();
        $void = $this->made(0, 'Enchantment', "{0}: Exile target creature.\nAt the beginning of your end step, if a player controls no creatures, sacrifice CARDNAME, then put a creature card exiled with it onto the battlefield under your control with two additional +1/+1 counters on it.");
        $this->bear(0, 'Mine');
        $theirs = $this->bear(1, 'Theirs');
        $this->uses($void, 0, ["o:{$theirs}"]);
        $this->passUntil(Step::End);
        $this->settle();
        if ($this->game->choiceAwaiting() !== null) {
            $this->game->take(0, [$theirs]);
            $this->settle();
        }
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, 0, 2], [$this->zone($void), $this->zone($theirs), $this->game->objects[$theirs]->controller, $this->counters($theirs)]);
    }

    /** Sisay, Weatherlight Captain: how much it may cost is counted as it is searched for. */
    public function testFoundByItsPower(): void
    {
        $sisay = $this->bear(0, 'Sisay', '{0}: Search your library for a legendary permanent card with mana value less than CARDNAME\'s power, put that card onto the battlefield, then shuffle.', ['power' => '3']);
        $two = $this->bear(0, 'Two', '', ['manaCost' => '{1}{G}', 'supertypes' => ['Legendary']], 'Legendary Creature — Bear', GameObject::LIBRARY);
        $three = $this->bear(0, 'Three', '', ['manaCost' => '{2}{G}', 'supertypes' => ['Legendary']], 'Legendary Creature — Bear', GameObject::LIBRARY);
        $this->uses($sisay);
        $this->rejects(fn () => $this->game->take(0, [$three]));
        $this->game->take(0, [$two]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::LIBRARY], [$this->zone($two), $this->zone($three)]);
    }

    /** Tam, Mindful First-Year. */
    public function testHexproofFromItsOwnColors(): void
    {
        $this->bear(1, 'Tam', 'Each other creature you control has hexproof from each of its colors.', ['colors' => [], 'manaCost' => '{2}']);
        $green = $this->bear(1, 'Green');
        $spell = fn (string $color) => $this->made(0, 'Sorcery', 'Destroy target creature.', ['colors' => [$color], 'manaCost' => '{0}'], GameObject::HAND);
        [$same, $other] = [$spell('G'), $spell('R')];
        $this->rejects(fn () => $this->game->cast(0, $same, 0, ["o:{$green}"]));
        $this->game->cast(0, $other, 0, ["o:{$green}"]);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($green));
    }

    /** Éowyn, Fearless Knight. */
    public function testProtectionFromItsColors(): void
    {
        $hero = $this->bear(0, 'Hero', '', ['supertypes' => ['Legendary']], 'Legendary Creature — Human');
        $plain = $this->bear(0, 'Plain');
        $ogre = $this->bear(1, 'Ogre', '', ['colors' => ['B', 'R'], 'power' => '4']);
        $this->does("When CARDNAME enters, exile target creature an opponent controls with greater power. Legendary creatures you control gain protection from each of that creature's colors until end of turn.", [], 0, ['power' => '3', 'toughness' => '3', 'name' => 'Eowyn'], 'Creature — Human');
        $this->assertSame(GameObject::EXILE, $this->zone($ogre));
        $words = $this->game->keywords($this->game->objects[$hero]);
        $this->assertSame([true, true, false], [in_array('protection from black', $words, true), in_array('protection from red', $words, true), in_array('protection from green', $words, true)]);
        $this->assertNotContains('protection from red', $this->game->keywords($this->game->objects[$plain]));
    }

    /** War's Toll, and Trove of Temptation. */
    public function testAllAttackOrOneDoes(): void
    {
        $this->made(1, 'Enchantment', 'If a creature an opponent controls attacks, all creatures that opponent controls attack if able.');
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $tapped = $this->bear(0, 'Tapped');
        $this->game->objects[$tapped]->tapped = true;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$two]);
        $this->assertEqualsCanonicalizing([$one, $two], array_keys($this->game->attackers));

        $this->newGame();
        $this->made(1, 'Enchantment', 'If a creature an opponent controls attacks, all creatures that opponent controls attack if able.');
        $this->bear(0, 'One');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, []);
        $this->assertSame([], $this->game->attackers);

        $this->newGame();
        $this->made(1, 'Enchantment', 'Each opponent must attack you or a planeswalker you control with at least one creature each combat if able.');
        [$one, $two] = [$this->bear(0, 'One'), $this->bear(0, 'Two')];
        $this->passUntil(Step::DeclareAttackers);
        $this->assertSame([$one, $two], $this->game->oneMustAttack());
        $this->rejects(fn () => $this->game->declareAttackers(0, []));
        $this->game->declareAttackers(0, [$two]);
        $this->assertSame([$two], array_keys($this->game->attackers));
    }

    /** Sanctum Lurker. */
    public function testPlaneswalkersWithoutLoyalty(): void
    {
        $lurker = $this->bear(0, 'Lurker', "Planeswalkers you control aren't put into their owners' graveyards for having 0 loyalty.");
        $mine = $this->made(0, 'Planeswalker — Jace', '[−1]: You gain 1 life.', ['loyalty' => '1']);
        $theirs = $this->made(1, 'Planeswalker — Jace', '[−1]: You gain 1 life.', ['loyalty' => '1']);
        foreach ([$mine, $theirs] as $id) {
            $this->game->objects[$id]->counters['loyalty'] = 0;
        }
        $this->does('You gain 1 life.');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($mine), $this->zone($theirs)]);
        $this->does('Destroy target creature.', [$lurker]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($mine));
    }

    /** Skophos Maze-Warden: only the ability of a land by that name, and only of yours. */
    public function testItFightsWhoIsLost(): void
    {
        $warden = $this->bear(0, 'Warden', 'Whenever another creature becomes the target of an ability of a land you control named Labyrinth of Skophos, you may have CARDNAME fight that creature.', ['power' => '3', 'toughness' => '4']);
        $maze = $this->made(0, 'Land', '{0}: Target creature gets +1/+0 until end of turn.', ['name' => 'Labyrinth of Skophos']);
        $other = $this->made(0, 'Land', '{0}: Target creature gets +1/+0 until end of turn.', ['name' => 'Elsewhere']);
        $foe = $this->bear(1, 'Foe', '', ['power' => '2', 'toughness' => '9']);
        $this->uses($other, 0, ["o:{$foe}"]);
        $this->assertSame([0, null], [$this->game->objects[$foe]->damage, $this->game->choiceAwaiting()]);
        $this->uses($maze, 0, ["o:{$foe}"]);
        $this->says('accept');
        $this->assertSame([3, 3], [$this->game->objects[$foe]->damage, $this->game->objects[$warden]->damage]);
        $this->uses($maze, 0, ["o:{$warden}"]);
        $this->assertNull($this->game->choiceAwaiting());
    }

    /** Taii Wakeen, Perfect Shot. */
    public function testExactlyItsToughness(): void
    {
        $this->bear(0, 'Taii', "Whenever a source you control deals noncombat damage to a creature equal to that creature's toughness, draw a card.");
        $hand = count($this->game->players[0]->hand);
        foreach ([3 => 0, 2 => 1, 1 => 1] as $toughness => $drawn) {
            $foe = $this->bear(1, "Foe {$toughness}", '', ['toughness' => (string) $toughness]);
            $this->does('CARDNAME deals 2 damage to target creature.', [$foe]);
            $this->assertCount($hand + $drawn, $this->game->players[0]->hand, "{$toughness}");
        }
    }

    /** Twists and Turns. */
    public function testItScriesBeforeItExplores(): void
    {
        $this->made(0, 'Enchantment', 'If a creature you control would explore, instead you scry 1, then that creature explores.');
        $scout = $this->bear(0, 'Scout');
        $land = $this->made(0, 'Land', '', ['name' => 'Below'], GameObject::LIBRARY);
        $top = $this->bear(0, 'Top', zone: GameObject::LIBRARY);
        $this->does('Target creature you control explores.', [$scout]);
        $this->assertSame(['scry', [$top]], [$this->game->choiceAwaiting()['type'], $this->game->choiceAwaiting()['cards']]);
        $this->game->arrange(0, [$top]);
        $this->settle();
        $this->assertSame([GameObject::HAND, 0, null], [$this->zone($land), $this->counters($scout), $this->game->choiceAwaiting()]);
    }

    /** Tezzeret, Betrayer of Flesh. */
    public function testTheFirstAbilityOfAnArtifact(): void
    {
        $this->made(0, 'Enchantment', 'The first activated ability of an artifact you activate each turn costs {2} less to activate.');
        $creature = $this->bear(0, 'Ape', '{2}: You gain 1 life.');
        $artifact = $this->made(0, 'Artifact', '{2}: You gain 1 life.');
        $this->rejects(fn () => $this->game->activate(0, $creature, 0));
        $life = $this->life(0);
        $this->uses($artifact);
        $this->assertSame($life + 1, $this->life(0));
        $this->rejects(fn () => $this->game->activate(0, $artifact, 0));

        // Mana is one of them.
        $this->newGame();
        $this->made(0, 'Enchantment', 'The first activated ability of an artifact you activate each turn costs {2} less to activate.');
        $artifact = $this->made(0, 'Artifact', '{2}: You gain 1 life.');
        $this->made(0, 'Artifact', '{T}: Add {C}.');
        $this->does('You gain 1 life.', [], 0, ['manaCost' => '{1}']);
        $this->rejects(fn () => $this->game->activate(0, $artifact, 0));
    }

    /** Tekuthal, Inquiry Dominus: its own counters don't pay. */
    public function testCountersOfOthers(): void
    {
        $tekuthal = $this->bear(0, 'Tekuthal', '{0}, Remove three counters from among other artifacts, creatures, and planeswalkers you control: Put an indestructible counter on CARDNAME.');
        $this->game->objects[$tekuthal]->counters['+1/+1'] = 3;
        $this->rejects(fn () => $this->game->activate(0, $tekuthal, 0));
        $other = $this->bear(0, 'Other');
        $this->game->objects[$other]->counters['+1/+1'] = 4;
        $this->uses($tekuthal);
        $this->assertSame([3, 1, 1], [$this->counters($tekuthal), $this->counters($tekuthal, 'indestructible'), $this->counters($other)]);
    }

    /** The Temporal Anchor: as many as went to the bottom, and none when none did. */
    public function testWhatIsScriedAwayIsExiled(): void
    {
        $this->made(0, 'Artifact', "Whenever you choose to put one or more cards on the bottom of your library while scrying, exile that many cards from the bottom of your library.\nDuring your turn, you may play cards exiled with CARDNAME.");
        $below = $this->bear(0, 'Below', zone: GameObject::LIBRARY);
        $land = $this->made(0, 'Basic Land — Forest', '', ['supertypes' => ['Basic']], GameObject::LIBRARY);
        $top = $this->bear(0, 'Top', zone: GameObject::LIBRARY);
        $this->does('Scry 2.');
        $this->game->arrange(0, [$land]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::LIBRARY, GameObject::LIBRARY], [$this->zone($land), $this->zone($top), $this->zone($below)]);
        $this->restore();
        $this->game->playLand(0, $land);
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($land));

        $exiled = count($this->game->exile);
        $this->does('Scry 1.');
        $this->game->arrange(0, []);
        $this->settle();
        $this->assertCount($exiled, $this->game->exile);
    }

    /** Grenzo, Cellar Door: the bottom card, not the one on top. */
    public function testTheBottomOfALibrary(): void
    {
        $this->lands(0, 'Swamp', 7);
        $grenzo = $this->bear(0, 'Grenzo', "{2}: Put the bottom card of your library into your graveyard. If it's a creature card with power less than or equal to CARDNAME's power, put it onto the battlefield.");
        $door = $this->made(0, 'Artifact', "{3}, {T}: Target player puts the bottom card of their library into their graveyard. If it's a creature card, you create a 2/2 black Zombie creature token.");
        $small = $this->bear(0, 'Small', '', ['power' => '2'], zone: GameObject::LIBRARY);
        $large = $this->bear(0, 'Large', '', ['power' => '3'], zone: GameObject::LIBRARY);
        $top = $this->bear(0, 'Upper', zone: GameObject::LIBRARY);
        $this->game->players[0]->library = [$small, $large, $top];
        $this->uses($grenzo);
        $this->uses($grenzo);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::LIBRARY], [$this->zone($small), $this->zone($large), $this->zone($top)]);

        $theirs = $this->bear(1, 'Theirs', zone: GameObject::LIBRARY);
        array_unshift($this->game->players[1]->library, array_pop($this->game->players[1]->library));
        $this->uses($door, 0, ['p:1']);
        $this->assertSame([GameObject::GRAVEYARD, 1, 0], [$this->zone($theirs), count($this->tokens(0)), count($this->tokens(1))]);
    }

    /** Starving Revenant: only what stays on top. */
    public function testForEachCardLeftOnTop(): void
    {
        foreach ([0 => 2, 1 => 1, 2 => 0] as $away => $kept) {
            $this->newGame();
            $cards = array_map(fn (int $n) => $this->bear(0, "Card {$n}", zone: GameObject::LIBRARY), [1, 2, 3, 4, 5]);
            [$life, $hand] = [$this->life(0), count($this->game->players[0]->hand)];
            $this->bear(0, 'Revenant', 'When CARDNAME enters, surveil 2. Then for each card you put on top of your library, you draw a card and you lose 3 life.', ['manaCost' => '{0}'], zone: GameObject::HAND);
            $this->game->cast(0, end($this->game->players[0]->hand));
            $this->settle();
            $this->game->arrange(0, array_slice(array_reverse($cards), 0, $away));
            $this->settle();
            $this->assertSame([$life - 3 * $kept, $hand + $kept], [$this->life(0), count($this->game->players[0]->hand)]);
        }
    }

    /** Touch of Moonglove: whatever it hurt, also when both die at once. */
    public function testWhatItHurtCostsLife(): void
    {
        $biter = $this->bear(0, 'Biter', '', ['power' => '1', 'toughness' => '1']);
        $wall = $this->bear(1, 'Wall', '', ['power' => '4', 'toughness' => '9']);
        $other = $this->bear(1, 'Other');
        $life = $this->life(1);
        $this->attacks($biter);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$wall => $biter]);
        $this->does('Target creature you control gets +1/+0 and gains deathtouch until end of turn. Whenever a creature dealt damage by that creature dies this turn, its controller loses 2 life.', [$biter], type: 'Instant');
        $this->does('Destroy target creature.', [$other], type: 'Instant');
        $this->assertSame($life, $this->life(1));
        $this->passUntil(Step::PostcombatMain);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD, $life - 2], [$this->zone($biter), $this->zone($wall), $this->life(1)]);
    }

    /** Toph, Hardheaded Teacher. */
    public function testEarthbendAndMoreForALesson(): void
    {
        $this->bear(0, 'Toph', 'Whenever you cast a spell, earthbend 1. If that spell is a Lesson, put an additional +1/+1 counter on that land.');
        $this->lands(0, 'Forest', 1);
        $land = $this->made(0, 'Land', '{T}: Add {C}.');
        foreach (['Sorcery' => 1, 'Sorcery — Lesson' => 3] as $type => $counters) {
            $spell = $this->made(0, $type, 'You gain 1 life.', ['manaCost' => '{0}'], GameObject::HAND);
            $this->game->cast(0, $spell);
            $this->game->chooseTriggerTargets(0, ["o:{$land}"]);
            $this->settle();
            $this->assertSame($counters, $this->counters($land));
        }
        $this->assertSame([3, 3], [$this->game->power($this->game->objects[$land]), $this->game->toughness($this->game->objects[$land])]);
    }

    /** The Legend of Kyoshi. */
    public function testEarthbendAndANewType(): void
    {
        $land = $this->made(0, 'Basic Land — Forest', '', ['supertypes' => ['Basic']]);
        $this->bear(0, 'Held', zone: GameObject::HAND);
        $this->bear(0, 'Held too', zone: GameObject::HAND);
        $held = count($this->game->players[0]->hand);
        $this->does('Earthbend X, where X is the number of cards in your hand. That land becomes an Island in addition to its other types.', [$land]);
        $this->assertSame($held, $this->counters($land));
        $this->assertEqualsCanonicalizing(['Forest', 'Island'], $this->game->objects[$land]->definition()->subtypes);
    }

    /** Teferi's Time Twist: a counter only on a creature. */
    public function testBackLaterWithACounterIfACreature(): void
    {
        $bear = $this->bear(0, 'Gone');
        $rock = $this->made(0, 'Artifact', '');
        foreach ([$bear, $rock] as $id) {
            $this->does('Exile target permanent you control. Return that card to the battlefield under its owner\'s control at the beginning of the next end step. If it enters as a creature, it enters with an additional +1/+1 counter on it.', [$id], type: 'Instant');
            $this->assertSame(GameObject::EXILE, $this->zone($id));
        }
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 1, GameObject::BATTLEFIELD, 0], [$this->zone($bear), $this->counters($bear), $this->zone($rock), $this->counters($rock)]);
    }

    /** Write into Being: the other one stays on top, or goes under them all. */
    public function testManifestOneOfTwo(): void
    {
        foreach (['top', 'bottom'] as $end) {
            $this->newGame();
            $below = $this->bear(0, 'Below', zone: GameObject::LIBRARY);
            [$one, $two] = [$this->bear(0, 'One', zone: GameObject::LIBRARY), $this->bear(0, 'Two', zone: GameObject::LIBRARY)];
            $this->does('Look at the top two cards of your library. Manifest one of those cards, then put the other on the top or bottom of your library.');
            $this->game->take(0, [$one]);
            $this->settle();
            $this->assertSame([GameObject::BATTLEFIELD, true, 2], [$this->zone($one), $this->game->objects[$one]->faceDown, $this->game->power($this->game->objects[$one])]);
            $this->game->take(0, $end === 'top' ? [] : [$two]);
            $this->settle();
            $this->assertSame($end === 'top' ? $two : $below, array_slice($this->game->players[0]->library, -1)[0]);
        }
    }

    /** Boiling Rock Rioter: only cards of its player's own. */
    public function testCastingYourOwnExiledCards(): void
    {
        $rioter = $this->bear(0, 'Rioter', "Tap an untapped Ally you control: Exile target card from a graveyard.\nWhenever CARDNAME attacks, you may cast an Ally spell from among cards you own exiled with CARDNAME.", type: 'Creature — Human Ally');
        array_map(fn (int $n) => $this->bear(0, "Helper {$n}", type: 'Creature — Ally'), [1, 2, 3]);
        $mine = $this->bear(0, 'Mine', '', ['manaCost' => '{0}'], 'Creature — Ally', GameObject::GRAVEYARD);
        $theirs = $this->bear(1, 'Theirs', '', ['manaCost' => '{0}'], 'Creature — Ally', GameObject::GRAVEYARD);
        $bear = $this->bear(0, 'No ally', '', ['manaCost' => '{0}'], zone: GameObject::GRAVEYARD);
        foreach ([$mine, $theirs, $bear] as $card) {
            $this->uses($rioter, 0, [$card]);
        }
        // What was tapped to pay for it can't attack: the next turn, then.
        $this->passUntil(Step::PrecombatMain, 3);
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$rioter]);
        $this->resolveOne();
        $castable = array_column($this->game->plays(0), 'id');
        $this->assertSame([true, false, false], array_map(fn (int $id) => in_array($id, $castable, true), [$mine, $theirs, $bear]));
        $this->rejects(fn () => $this->game->cast(0, $theirs));
        $how = array_column($this->game->plays(0), 'how', 'id')[$mine];
        $this->game->cast(0, $mine, 0, [], $how);
        $this->settle();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($mine));
    }

    /** Sauron, the Necromancer: the token stays only with a Ring-bearer. */
    public function testExiledUnlessItBearsTheRing(): void
    {
        foreach ([false, true] as $bears) {
            $this->newGame();
            $sauron = $this->bear(0, 'Sauron', 'Whenever CARDNAME attacks, exile target creature card from your graveyard. Create a tapped and attacking token that\'s a copy of that card, except it\'s a 3/3 black Wraith with menace. At the beginning of the next end step, exile that token unless CARDNAME is your Ring-bearer.');
            $this->bear(0, 'Dead', 'Flying', zone: GameObject::GRAVEYARD);
            if ($bears) {
                $this->does('The Ring tempts you.');
            }
            $this->attacks($sauron);
            $this->assertSame(['3/3'], $this->sizes(0));
            $this->passUntil(Step::End);
            $this->settle();
            $this->assertCount($bears ? 1 : 0, $this->tokens(0));
        }
    }

    /** Rambling Possum: only those that saddled it. */
    public function testThoseThatSaddledItGoHome(): void
    {
        $possum = $this->bear(0, 'Possum', "Whenever CARDNAME attacks while saddled, it gets +1/+2 until end of turn. Then you may return any number of creatures that saddled it this turn to their owner's hand.\nSaddle 1", type: 'Creature — Possum Mount');
        $rider = $this->bear(0, 'Rider');
        $other = $this->bear(0, 'Other');
        $this->uses($possum);
        $this->assertSame([true, false], [$this->game->objects[$rider]->tapped, $this->game->objects[$other]->tapped]);
        $this->attacks($possum);
        $this->assertSame([3, 4], [$this->game->power($this->game->objects[$possum]), $this->game->toughness($this->game->objects[$possum])]);
        $choice = $this->game->choiceAwaiting();
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $choice['id'], [$other]));
        $this->game->chooseSacrifice(0, $choice['id'], [$rider]);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD], [$this->zone($rider), $this->zone($other)]);
    }

    /** Soul Separator. */
    public function testASoulAndABody(): void
    {
        $this->lands(0, 'Swamp', 5);
        $separator = $this->made(0, 'Artifact', "{5}, {T}, Sacrifice CARDNAME: Exile target creature card from your graveyard. Create a token that's a copy of that card, except it's 1/1, it's a Spirit in addition to its other types, and it has flying. Create a black Zombie creature token with power equal to that card's power and toughness equal to that card's toughness.");
        $dead = $this->bear(0, 'Giant', 'Vigilance', ['power' => '6', 'toughness' => '5'], zone: GameObject::GRAVEYARD);
        $this->uses($separator, 0, [$dead]);
        $this->assertSame([GameObject::EXILE, ['1/1', '6/5']], [$this->zone($dead), $this->sizes(0)]);
        [$soul, $body] = array_values($this->tokens(0));
        $this->assertSame([true, true, false], [$this->game->hasKeyword($soul, 'flying'), $this->game->hasKeyword($soul, 'vigilance'), $this->game->hasKeyword($body, 'flying')]);
        $this->assertContains('Spirit', $soul->definition()->subtypes);
        $this->assertContains('Bear', $soul->definition()->subtypes);
    }

    /** Sorin, Lord of Innistrad: whatever died comes back, whoever had it. */
    public function testWhatDiedComesBackAsYours(): void
    {
        $sorin = $this->made(0, 'Legendary Planeswalker — Sorin', '[−6]: Destroy up to three target creatures and/or other planeswalkers. Return each card put into a graveyard this way to the battlefield under your control.', ['loyalty' => '7']);
        $theirs = $this->bear(1, 'Theirs');
        $god = $this->bear(1, 'God', 'Indestructible');
        $walker = $this->made(1, 'Legendary Planeswalker — Ajani', '[+1]: You gain 1 life.', ['loyalty' => '3', 'name' => 'Ajani']);
        $this->rejects(fn () => $this->game->activate(0, $sorin, 0, [$sorin]));
        $this->uses($sorin, 0, [$theirs, $god, $walker]);
        $this->assertSame([0, 1, 0], array_map(fn (int $id) => $this->game->objects[$id]->controller, [$theirs, $god, $walker]));
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::BATTLEFIELD], [$this->zone($theirs), $this->zone($walker)]);
    }

    /** Unable to Scream: it can't be turned face up any more. */
    public function testStuckFaceDown(): void
    {
        $this->lands(0, 'Forest', 4);
        $hidden = $this->bear(0, 'Hidden', 'Morph {0}', ['power' => '5'], zone: GameObject::HAND);
        $this->game->cast(0, $hidden, 0, [], 'morph');
        $this->settle();
        $this->does("Enchant creature\nEnchanted creature loses all abilities and is a Toy artifact creature with base power and toughness 0/2 in addition to its other types.\nAs long as enchanted creature is face down, it can't be turned face up.", [$hidden], type: 'Enchantment — Aura');
        $this->assertSame([0, 2], [$this->game->power($this->game->objects[$hidden]), $this->game->toughness($this->game->objects[$hidden])]);
        $this->assertSame([], array_filter($this->game->plays(0), fn (array $play) => $play['id'] === $hidden));
        $this->rejects(fn () => $this->game->activate(0, $hidden, 0));
    }

    /** Swallowed by Leviathan: what is surveilled away counts already. */
    public function testCounterAfterSurveil(): void
    {
        $this->bear(0, 'Low', zone: GameObject::LIBRARY);
        $this->bear(0, 'High', zone: GameObject::LIBRARY);
        $spell = $this->bear(0, 'Spell', '', ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->game->players[0]->graveyard = [];
        $swallow = $this->made(0, 'Instant', 'Choose target spell. Surveil 2, then counter the chosen spell unless its controller pays {1} for each card in your graveyard.', [], GameObject::HAND);
        $this->game->cast(0, $swallow, 0, ["s:{$this->game->stack[0]['id']}"]);
        $this->resolveOne();
        $this->game->arrange(0, array_slice($this->game->players[0]->library, -2));
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($spell));
    }

    /** The Biblioplex. */
    public function testWithNoneOrSevenInHand(): void
    {
        $this->lands(0, 'Forest', 4);
        $library = $this->made(0, 'Land', "{2}, {T}: Look at the top card of your library. If it's an instant or sorcery card, you may reveal it and put it into your hand. If you don't put the card into your hand, you may put it into your graveyard. Activate only if you have exactly zero or seven cards in hand.");
        $spell = $this->made(0, 'Sorcery', 'Draw a card.', [], GameObject::LIBRARY);
        $this->game->players[0]->hand = [];
        $held = $this->bear(0, 'Held', zone: GameObject::HAND);
        $this->rejects(fn () => $this->game->activate(0, $library, 0));
        $this->game->players[0]->hand = [];
        $this->game->activate(0, $library, 0);
        $this->settle();
        $this->game->take(0, [$spell]);
        $this->settle();
        $this->assertSame([$spell], $this->game->players[0]->hand);
    }

    /** Wheel of Potential: seven or more, and only its caster's own cards. */
    public function testAWheelForEnergy(): void
    {
        $text = 'You get {E}{E}{E}, then you may pay any amount of {E}.'."\n".'Each player may exile their hand and draw a number of cards equal to the amount of {E} paid this way. If seven or more {E} was paid this way, you may play cards you own exiled this way until the end of your next turn.';
        foreach ([2 => false, 7 => true] as $paid => $plays) {
            $this->newGame();
            $this->does('You get {E}{E}{E}{E}{E}.');
            [$this->game->players[0]->hand, $this->game->players[1]->hand] = [[], []];
            $mine = $this->bear(0, 'Mine', '', ['manaCost' => '{0}'], zone: GameObject::HAND);
            $theirs = $this->bear(1, 'Theirs', '', ['manaCost' => '{0}'], zone: GameObject::HAND);
            foreach ([0, 1] as $seat) {
                foreach (range(1, 8) as $n) {
                    $this->bear($seat, "Card {$seat} {$n}", zone: GameObject::LIBRARY);
                }
            }
            $this->does($text);
            $this->word((string) $paid);
            $this->says('accept');
            $this->says('accept', 1);
            $this->assertSame([GameObject::EXILE, GameObject::EXILE, $paid, $paid], [$this->zone($mine), $this->zone($theirs), count($this->game->players[0]->hand), count($this->game->players[1]->hand)]);
            $castable = array_column($this->game->plays(0), 'id');
            $this->assertSame([$plays, false], [in_array($mine, $castable, true), in_array($theirs, $castable, true)]);
        }
    }

    /** Stillness in Motion. */
    public function testWhenTheLibraryIsEmpty(): void
    {
        $still = $this->made(0, 'Enchantment', 'At the beginning of your upkeep, mill three cards. Then if your library has no cards in it, exile CARDNAME and put five cards from your graveyard on top of your library in any order.');
        $dead = array_map(fn (int $n) => $this->bear(0, "Dead {$n}", zone: GameObject::GRAVEYARD), [1, 2, 3]);
        $this->passUntil(Step::End);
        foreach ($this->game->players[0]->library as $id) {
            $this->game->objects[$id]->zone = GameObject::GONE;
        }
        $this->game->players[0]->library = [];
        $last = array_map(fn (int $n) => $this->bear(0, "Last {$n}", zone: GameObject::LIBRARY), [1, 2, 3]);
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($still));
        $five = [$dead[0], $last[0], $last[1], $last[2], $dead[1]];
        $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], $five);
        $this->settle();
        $this->assertSame([$dead[2]], $this->game->players[0]->graveyard);
        // One after the other, the last of them on top.
        $this->assertSame($five, $this->game->players[0]->library);
    }

    /** Tajuru Paragon. */
    public function testOneThatSharesACreatureType(): void
    {
        $this->lands(0, 'Forest', 3);
        $paragon = $this->bear(0, 'Paragon', "CARDNAME is also a Cleric, Rogue, Warrior, and Wizard.\nKicker {3}\nWhen CARDNAME enters, if it was kicked, reveal the top six cards of your library. You may put a card that shares a creature type with it from among them into your hand. Put the rest on the bottom of your library in a random order.", ['manaCost' => '{0}'], 'Creature — Elf', GameObject::HAND);
        $rogue = $this->bear(0, 'Rogue', '', [], 'Creature — Human Rogue', GameObject::LIBRARY);
        $human = $this->bear(0, 'Human', '', [], 'Creature — Human', GameObject::LIBRARY);
        $this->game->cast(0, $paragon, 0, [], 'kick');
        $this->settle();
        $this->rejects(fn () => $this->game->take(0, [$human]));
        $this->game->take(0, [$rogue]);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::LIBRARY], [$this->zone($rogue), $this->zone($human)]);
    }

    /** Dementia Sliver: discarded only if it was named. */
    public function testANameForARandomCard(): void
    {
        foreach (['Held' => GameObject::GRAVEYARD, 'Bear' => GameObject::HAND] as $name => $zone) {
            $this->newGame();
            $sliver = $this->bear(0, 'Mad one', 'All Slivers have "{T}: Choose a card name. Target opponent reveals a card at random from their hand. If that card has the chosen name, that player discards it. Activate only during your turn."', type: 'Creature — Sliver');
            $this->game->players[1]->hand = [];
            $held = $this->bear(1, 'Held', zone: GameObject::HAND);
            $this->uses($sliver, 0, ['p:1']);
            $this->word($name);
            $this->assertSame($zone, $this->zone($held));
        }
    }

    /** Avatar Aang: a card for each, and all four on one turn turn him over. */
    public function testAllFourElements(): void
    {
        $aang = $this->bear(0, 'Aang', "Firebending 2\nWhenever you waterbend, earthbend, firebend, or airbend, draw a card. Then if you've done all four this turn, transform CARDNAME.", ['back' => ['name' => 'Master', 'type' => 'Legendary Creature — Avatar', 'text' => 'Flying', 'power' => '6', 'toughness' => '6']]);
        $this->lands(0, 'Forest', 4);
        $land = $this->made(0, 'Land', '{T}: Add {C}.');
        $gone = $this->bear(0, 'Gone');
        $hand = fn () => count($this->game->players[0]->hand);
        $held = $hand();
        $this->does('Earthbend 1.', [$land]);
        $this->assertSame($held + 1, $hand());
        $this->does('Airbend target creature.', [$gone]);
        $this->assertSame($held + 2, $hand());
        $this->does('You lose 1 life unless you waterbend {2}.');
        $this->says('accept');
        $this->assertSame([$held + 3, 'Aang'], [$hand(), $this->game->objects[$aang]->name()]);
        $this->attacks($aang);
        $this->assertSame([$held + 4, 'Master'], [$hand(), $this->game->objects[$aang]->name()]);
    }

    /** Waterbending Lesson: creatures and artifacts help to pay. */
    public function testWaterbendToKeepACard(): void
    {
        $text = 'Draw three cards. Then discard a card unless you waterbend {2}.';
        $rock = $this->made(0, 'Artifact', '');
        $bear = $this->bear(0, 'Bear');
        $held = count($this->game->players[0]->hand);
        $this->does($text);
        $this->says('accept');
        $this->assertSame([$held + 3, true, true], [count($this->game->players[0]->hand), $this->game->objects[$rock]->tapped, $this->game->objects[$bear]->tapped]);
        // With nothing left to tap, there is nothing to pay with.
        $this->does($text);
        $this->assertNotSame('optional_cost', $this->game->choiceAwaiting()['type'] ?? null);
        $this->game->discard(0, [$this->game->players[0]->hand[0]]);
        $this->assertCount($held + 5, $this->game->players[0]->hand);
    }

    /** The Unagi of Kyoshi Island. */
    public function testWardThatIsWaterbent(): void
    {
        foreach ([3 => GameObject::BATTLEFIELD, 4 => GameObject::GRAVEYARD] as $helpers => $zone) {
            $this->newGame();
            $serpent = $this->bear(1, 'Serpent', 'Ward—Waterbend {4}.');
            foreach (range(1, $helpers) as $n) {
                $this->bear(0, "Helper {$n}");
            }
            $this->does('Destroy target creature.', [$serpent]);
            if ($helpers === 4) {
                $this->says('accept');
            }
            $this->assertSame($zone, $this->zone($serpent));
        }
    }

    /** World Queller: one of the chosen type each, of their own choice. */
    public function testEachSacrificesOneOfAType(): void
    {
        $queller = $this->bear(0, 'Queller', 'At the beginning of your upkeep, you may choose a card type. If you do, each player sacrifices a permanent of their choice of that type.');
        $rock = $this->made(0, 'Artifact', '');
        [$one, $two] = [$this->made(1, 'Artifact', ''), $this->made(1, 'Artifact', '')];
        $bear = $this->bear(1, 'Bear');
        $this->passUntil(Step::Upkeep, 3);
        $this->settle();
        $this->says('accept');
        $this->word('Artifact');
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['sacrifice', 1], [$choice['type'], $choice['seat']]);
        $this->rejects(fn () => $this->game->chooseSacrifice(1, $choice['id'], [$bear]));
        $this->game->chooseSacrifice(1, $choice['id'], [$two]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map($this->zone(...), [$queller, $rock, $one, $two, $bear]));
    }

    /** Foraging Wickermaw. */
    public function testItTakesTheColorOfItsMana(): void
    {
        $this->lands(0, 'Forest', 2);
        $maw = $this->made(0, 'Artifact Creature — Scarecrow', "{1}: Add one mana of any color. CARDNAME becomes that color until end of turn. Activate only once each turn.", ['power' => '1', 'toughness' => '3']);
        $spell = $this->made(0, 'Instant', 'You gain 1 life.', ['manaCost' => '{U}'], GameObject::HAND);
        $this->assertSame([], $this->game->objects[$maw]->definition()->colors);
        $this->uses($maw);
        $this->word('U');
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame([['U'], 21], [$this->game->objects[$maw]->definition()->colors, $this->life(0)]);
        // Once each turn.
        $this->rejects(fn () => $this->game->activate(0, $maw, 0));
    }

    /** Nine-Lives Familiar: one fewer each time, and none if it wasn't cast. */
    public function testOneLifeFewer(): void
    {
        $text = "CARDNAME enters with eight revival counters on it if you cast it.\nWhen CARDNAME dies, if it had a revival counter on it, return it to the battlefield with one fewer revival counter on it at the beginning of the next end step.";
        $cat = $this->bear(0, 'Cat', $text, ['manaCost' => '{0}'], zone: GameObject::HAND);
        $stray = $this->bear(0, 'Stray', $text);
        $this->game->cast(0, $cat);
        $this->settle();
        $this->assertSame([8, 0], [$this->counters($cat, 'revival'), $this->counters($stray, 'revival')]);
        foreach ([$cat, $stray] as $id) {
            $this->does('Destroy target creature.', [$id]);
        }
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($cat));
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 7, GameObject::GRAVEYARD], [$this->zone($cat), $this->counters($cat, 'revival'), $this->zone($stray)]);
    }

    /** Wicked Slumber: both on one, or one on each. */
    public function testACounterOnEitherOfThem(): void
    {
        [$one, $two, $other] = [$this->bear(1, 'One'), $this->bear(1, 'Two'), $this->bear(1, 'Other')];
        $this->does('Tap up to two target creatures. Put a stun counter on either of them. Then put a stun counter on either of them.', [$one, $two]);
        $this->rejects(fn () => $this->answer($other));
        $this->answer($two);
        $this->answer($two);
        $this->assertSame([0, 2, true, true], [$this->counters($one, 'stun'), $this->counters($two, 'stun'), $this->game->objects[$one]->tapped, $this->game->objects[$two]->tapped]);
    }

    /** Zoyowa's Justice: its owner discovers, whoever controlled it. */
    public function testItsOwnerDiscovers(): void
    {
        $this->game->players[1]->library = [];
        $rock = $this->made(1, 'Artifact', '', ['manaCost' => '{3}']);
        $this->does('The owner of target artifact or creature with mana value 1 or greater shuffles it into their library. Then that player discovers X, where X is its mana value.', [$rock]);
        // There was nothing else to find.
        $this->assertSame([$rock], array_values(array_intersect($this->game->players[1]->hand, [$rock])));
    }

    /** Split the Party: its caster chooses which half, rounded up. */
    public function testHalfOfThemGoHome(): void
    {
        $party = array_map(fn (int $n) => $this->bear(1, "Guest {$n}"), [1, 2, 3]);
        $mine = $this->bear(0, 'Host');
        $spell = $this->made(0, 'Sorcery', "Choose target player. Return half the creatures they control to their owner's hand, rounded up.", [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ['p:1']);
        $this->settle();
        $choice = $this->game->choiceAwaiting();
        $this->assertSame([0, $party], [$choice['seat'], $choice['cards']]);
        $this->rejects(fn () => $this->game->chooseSacrifice(0, $choice['id'], [$party[0]]));
        $this->game->chooseSacrifice(0, $choice['id'], [$party[0], $party[2]]);
        $this->settle();
        $this->assertSame([GameObject::HAND, GameObject::BATTLEFIELD, GameObject::HAND, GameObject::BATTLEFIELD], array_map($this->zone(...), [...$party, $mine]));
    }

    /** Thirsting Axe: fed by a creature it fought, not by a player. */
    public function testTheAxeThirsts(): void
    {
        foreach ([true, false] as $fed) {
            $this->newGame();
            $bearer = $this->bear(0, 'Bearer', '', ['toughness' => '9']);
            $axe = $this->made(0, 'Artifact — Equipment', "Equipped creature gets +4/+0.\nAt the beginning of your end step, if equipped creature didn't deal combat damage to a creature this turn, sacrifice it.\nEquip {0}");
            $wall = $this->bear(1, 'Wall', '', ['power' => '0', 'toughness' => '9']);
            $this->uses($axe, 0, [$bearer]);
            $this->attacks($bearer);
            $this->passUntil(Step::DeclareBlockers);
            $this->game->declareBlockers(1, $fed ? [$wall => $bearer] : []);
            $this->passUntil(Step::End);
            $this->settle();
            $this->assertSame([$fed ? GameObject::BATTLEFIELD : GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($bearer), $this->zone($axe)]);
        }
    }

    /** Verity Circle: tapped by anything but an attack. */
    public function testTappedButNotToAttack(): void
    {
        $this->made(1, 'Enchantment', "Whenever a creature an opponent controls becomes tapped, if it isn't being declared as an attacker, you may draw a card.");
        [$fighter, $sleeper] = [$this->bear(0, 'Fighter'), $this->bear(0, 'Sleeper')];
        $hand = count($this->game->players[1]->hand);
        $this->does('Tap target creature.', [$sleeper]);
        $this->says('accept', 1);
        $this->assertCount($hand + 1, $this->game->players[1]->hand);
        $this->attacks($fighter);
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertTrue($this->game->objects[$fighter]->tapped);
    }

    /** Leyline of Combustion: once for each spell, however much of yours it is about. */
    public function testOnceForAllThatIsTargeted(): void
    {
        $this->made(1, 'Enchantment', 'Whenever you and/or at least one permanent you control becomes the target of a spell or ability an opponent controls, CARDNAME deals 2 damage to that player.');
        [$one, $two, $mine] = [$this->bear(1, 'One'), $this->bear(1, 'Two'), $this->bear(0, 'Mine')];
        $this->does('Tap target creature.', [$mine]);
        $this->assertSame(20, $this->life(0));
        $this->does('Tap two target creatures.', [$one, $two]);
        $this->assertSame(18, $this->life(0));
        $spell = $this->made(0, 'Sorcery', 'CARDNAME deals 1 damage to any target and 1 damage to any other target.', [], GameObject::HAND);
        $this->game->cast(0, $spell, 0, ['p:1', "o:{$one}"]);
        $this->settle();
        $this->assertSame(16, $this->life(0));
    }

    /** Cosmic Rebirth, Expel from Orazca: who may do something instead may also not. */
    public function testYouMayDoItInstead(): void
    {
        $text = "Choose target permanent card in your graveyard. If it has mana value 3 or less, you may put it onto the battlefield. If you don't put it onto the battlefield, put it into your hand.\nYou gain 3 life.";
        foreach (['accept' => GameObject::BATTLEFIELD, 'decline' => GameObject::HAND] as $says => $zone) {
            $card = $this->bear(0, "Small {$says}", zone: GameObject::GRAVEYARD);
            $this->does($text, [$card]);
            $this->says($says);
            $this->assertSame($zone, $this->zone($card));
        }
        $large = $this->bear(0, 'Large', '', ['manaCost' => '{4}'], zone: GameObject::GRAVEYARD);
        $this->does($text, [$large]);
        $this->assertSame([GameObject::HAND, 29], [$this->zone($large), $this->life(0)]);

        $bear = $this->bear(1, 'Bear');
        $this->does("Return target creature to its owner's hand. If you have 20 or more life, you may put it on top of its owner's library instead.", [$bear]);
        $this->says('decline');
        $this->assertSame(GameObject::HAND, $this->zone($bear));
    }

    /** Whirlpool Whelm: whoever wins the clash may do more. */
    public function testMoreForWhoeverWinsTheClash(): void
    {
        $text = "Clash with an opponent, then return target creature to its owner's hand. If you win, you may put that creature on top of its owner's library instead.";
        foreach (['{5}' => GameObject::LIBRARY, '{1}' => GameObject::HAND] as $cost => $zone) {
            $this->newGame();
            $this->bear(0, 'Mine', '', ['manaCost' => $cost], zone: GameObject::LIBRARY);
            $this->bear(1, 'Theirs', '', ['manaCost' => '{3}'], zone: GameObject::LIBRARY);
            $bear = $this->bear(1, 'Bear');
            $this->does($text, [$bear]);
            foreach ([0, 1] as $seat) {
                $this->game->take($seat, []);
            }
            $this->settle();
            if ($zone === GameObject::LIBRARY) {
                $this->says('accept');
            }
            $this->assertSame($zone, $this->zone($bear));
        }
    }

    /** The Creation of Avacyn: as much life as the exiled card costs. */
    public function testWhatWasExiledFaceDownIsTurnedUp(): void
    {
        $angel = $this->bear(0, 'Angel', '', ['manaCost' => '{4}{W}'], zone: GameObject::LIBRARY);
        $saga = $this->made(0, 'Enchantment — Saga', "I — Search your library for a card, exile it face down, then shuffle.\nII — Turn the exiled card face up. If it's a creature card, you lose life equal to its mana value.\nIII — You may put the exiled card onto the battlefield if it's a creature card. If you don't put it onto the battlefield, put it into its owner's hand.", ['manaCost' => '{0}'], GameObject::HAND);
        $this->game->cast(0, $saga);
        $this->settle();
        $this->game->take(0, [$angel]);
        $this->settle();
        $this->assertSame([GameObject::EXILE, 'face down'], [$this->zone($angel), $this->game->objects[$angel]->exiledBy]);
        $life = $this->life(0);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->settle();
        $this->assertSame([false, $life - 5], [$this->game->objects[$angel]->exiledBy === 'face down', $this->life(0)]);
        $this->passUntil(Step::PrecombatMain, 5);
        $this->settle();
        $this->says('accept');
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($angel), $this->zone($saga)]);
    }

    /** Mnemonic Betrayal: what is left goes back at the end. */
    public function testBorrowedForATurn(): void
    {
        [$cheap, $dear] = [$this->bear(1, 'Cheap', '', ['manaCost' => '{B}'], zone: GameObject::GRAVEYARD), $this->bear(1, 'Dear', '', ['manaCost' => '{7}'], zone: GameObject::GRAVEYARD)];
        $own = $this->bear(0, 'Own', zone: GameObject::GRAVEYARD);
        $this->lands(0, 'Forest', 1);
        $spell = $this->does("Exile all opponents' graveyards. You may cast spells from among those cards this turn, and mana of any type can be spent to cast them. At the beginning of the next end step, if any of those cards remain exiled, return them to their owners' graveyards.\nExile CARDNAME.");
        $this->assertSame([GameObject::EXILE, GameObject::EXILE, GameObject::EXILE, GameObject::GRAVEYARD], array_map($this->zone(...), [$spell, $cheap, $dear, $own]));
        $this->game->cast(0, $cheap, 0, [], array_column($this->game->plays(0), 'how', 'id')[$cheap]);
        $this->settle();
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame([GameObject::EXILE, GameObject::BATTLEFIELD, 0, GameObject::GRAVEYARD], [$this->zone($spell), $this->zone($cheap), $this->game->objects[$cheap]->controller, $this->zone($dear)]);
    }

    /** Partner with: only the one that is named, and only if that player likes. */
    public function testItFetchesItsPartner(): void
    {
        $partner = $this->bear(0, 'Pir', zone: GameObject::LIBRARY);
        $other = $this->bear(0, 'Other', zone: GameObject::LIBRARY);
        $toothy = $this->bear(0, 'Toothy', 'Partner with Pir', ['manaCost' => '{0}'], zone: GameObject::HAND);
        $this->game->cast(0, $toothy);
        $this->settle();
        if ($this->game->triggerAwaitingTargets() !== null) {
            $this->game->chooseTriggerTargets(0, ['p:0']);
            $this->settle();
        }
        $this->rejects(fn () => $this->game->take(0, [$other]));
        $this->game->take(0, [$partner]);
        $this->settle();
        $this->assertSame(GameObject::HAND, $this->zone($partner));
    }
}
