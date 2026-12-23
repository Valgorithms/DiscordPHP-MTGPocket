<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Auras, Equipment and Curses that enter already attached, everything on the stack countered at once, extra turns
 * without an untap step, `all other` than what was just made or chosen, and tokens that enter blocking.
 *
 * @covers \MTGPocket\Game\Copies
 * @covers \MTGPocket\Game\Searches
 * @covers \MTGPocket\Game\OnStack
 * @covers \MTGPocket\Game\Turns
 * @covers \MTGPocket\Game\CompoundText
 * @covers \MTGPocket\Game\TokenText
 * @covers \MTGPocket\Game\ThisWayText
 */
final class AlreadyAttachedTest extends CopyTestCase
{
    private const string AURA = "Enchant creature\nEnchanted creature gets +1/+1.";

    private const string CURSE = "Enchant player\nEnchanted player can't gain life.";

    private function aura(int $seat, string $text = self::AURA, string $name = 'Aura', string $zone = GameObject::BATTLEFIELD, string $type = 'Enchantment — Aura'): int
    {
        return $this->made($seat, $type, $text, ['name' => $name, 'manaCost' => '{1}'], $zone);
    }

    private function host(int $id): ?int
    {
        return $this->game->objects[$id]->attachedTo;
    }

    private function onStack(int $seat, string $text, string $type = 'Instant', array $more = []): int
    {
        $id = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->cast($seat, $id);

        return $id;
    }

    /** `Put target Aura card from a graveyard onto the battlefield under your control attached to a creature you control.` */
    public function testATargetComesBackOnACreatureOfItsPlayer(): void
    {
        [$one, $two, $theirs] = [$this->bear(0), $this->bear(0, 'Wolf'), $this->bear(1, 'Elf')];
        $aura = $this->aura(1, zone: GameObject::GRAVEYARD);
        $this->does('Put target Aura card from a graveyard onto the battlefield under your control attached to a creature you control.', [$aura]);
        $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $theirs));
        $this->answer($two);

        $this->assertSame([$two, 0], [$this->host($aura), $this->game->objects[$aura]->controller]);
        $this->assertSame([2, 3], [$this->game->power($this->game->objects[$one]), $this->game->power($this->game->objects[$two])]);
    }

    /** With no creature for it, the Aura stays where it is. */
    public function testWithoutACreatureTheAuraStays(): void
    {
        $this->bear(1);
        $aura = $this->aura(0, zone: GameObject::GRAVEYARD);
        $this->does('Put target Aura card from a graveyard onto the battlefield under your control attached to a creature you control.', [$aura]);

        $this->assertSame(GameObject::GRAVEYARD, $this->zone($aura));
    }

    /** One Last Job: an Equipment too enters attached to the creature its player chooses. */
    public function testAnEquipmentComesBackAttached(): void
    {
        [$one, $two] = [$this->bear(0), $this->bear(0, 'Wolf')];
        $gear = $this->aura(0, "Equipped creature gets +2/+0.\nEquip {3}", 'Sword', GameObject::GRAVEYARD, 'Artifact — Equipment');
        $this->does('Return target Aura or Equipment card from your graveyard to the battlefield attached to a creature you control.', [$gear]);
        $this->answer($one);

        $this->assertSame($one, $this->host($gear));
        $this->assertSame([4, 2], [$this->game->power($this->game->objects[$one]), $this->game->power($this->game->objects[$two])]);
    }

    /** Retether: every Aura that can enchant a creature, and no other. */
    public function testAllAurasReturnToCreatures(): void
    {
        $bear = $this->bear(1);
        [$aura, $curse] = [$this->aura(0, zone: GameObject::GRAVEYARD), $this->aura(0, self::CURSE, 'Curse', GameObject::GRAVEYARD, 'Enchantment — Aura Curse')];
        $this->does('Return each Aura card from your graveyard to the battlefield. Only creatures can be enchanted this way.');
        if ($this->game->decision(0) === 'pick') {
            $this->answer($bear);
        }

        $this->assertSame([$bear, GameObject::GRAVEYARD], [$this->host($aura), $this->zone($curse)]);
    }

    /** Light-Paws: with a lesser mana value and another name than each Aura there, on Light-Paws itself. */
    public function testAnAuraIsFoundForItself(): void
    {
        $paws = $this->bear(0, 'Light-Paws', 'Whenever an Aura you control enters, if you cast it, you may search your library for an Aura card with mana value less than or equal to that Aura and with a different name than each Aura you control, put that card onto the battlefield attached to Light-Paws, then shuffle.');
        $bear = $this->bear(0);
        [$found, $same, $large] = [$this->aura(0, name: 'Lesser', zone: GameObject::LIBRARY), $this->aura(0, name: 'Cast', zone: GameObject::LIBRARY),
            $this->made(0, 'Enchantment — Aura', self::AURA, ['name' => 'Large', 'manaCost' => '{5}'], GameObject::LIBRARY)];
        $this->lands(0, 'Forest', 1);
        $cast = $this->aura(0, name: 'Cast', zone: GameObject::HAND);
        $this->game->cast(0, $cast, 0, ["o:{$bear}"]);
        $this->settle();
        if ($this->game->decision(0) === 'optional_cost') {
            $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        }
        $this->assertSame([$found], $this->game->choiceAwaiting()['eligible']);
        $this->game->take(0, [$found]);
        $this->settle();

        $this->assertSame([$paws, $bear], [$this->host($found), $this->host($cast)]);
        $this->assertSame([GameObject::LIBRARY, GameObject::LIBRARY], [$this->zone($same), $this->zone($large)]);
    }

    /** Bitterheart Witch: a Curse is found for a player, and what it says is so of that player. */
    public function testACurseIsFoundForAPlayer(): void
    {
        $curse = $this->aura(0, self::CURSE, 'Curse', GameObject::LIBRARY, 'Enchantment — Aura Curse');
        $id = $this->made(0, 'Sorcery', 'Search your library for a Curse card, put it onto the battlefield attached to target player, then shuffle.', [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ['p:1']);
        $this->settle();
        $this->game->take(0, [$curse]);
        $this->settle();
        $this->assertSame([GameObject::BATTLEFIELD, 1], [$this->zone($curse), $this->game->objects[$curse]->enchantedPlayer]);
        $life = [$this->life(0), $this->life(1)];
        $this->does('Each player gains 3 life.');
        $this->assertSame([$life[0] + 3, $life[1]], [$this->life(0), $this->life(1)]);

        $orb = $this->made(1, 'Artifact', 'When CARDNAME enters, destroy all Curses attached to you.', [], GameObject::HAND);
        $this->passUntil(Step::PrecombatMain, 2);
        $this->game->cast(1, $orb);
        $this->settle();
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($curse));
    }

    /** Swift Silence: every other spell is countered but the one that can't be, and a card is drawn for each. */
    public function testAllOtherSpellsAreCountered(): void
    {
        [$one, $two] = [$this->onStack(0, 'You gain 5 life.'), $this->onStack(0, "This spell can't be countered.\nYou gain 1 life.")];
        [$life, $cards] = [$this->life(0), count($this->game->players[0]->hand)];
        $silence = $this->onStack(0, 'Counter all other spells. Draw a card for each spell countered this way.');
        $this->resolveOne();
        $this->restore();

        $this->assertSame([GameObject::GRAVEYARD, GameObject::STACK, GameObject::GRAVEYARD], [$this->zone($one), $this->zone($two), $this->zone($silence)]);
        $this->assertCount($cards + 1, $this->game->players[0]->hand);
        $this->settle();
        $this->assertSame($life + 1, $this->life(0));
    }

    /** Summary Dismissal: exiled, also what can't be countered, and abilities are countered. */
    public function testSpellsAreExiledAndAbilitiesCountered(): void
    {
        $sage = $this->bear(0, 'Sage', '{0}: You gain 7 life.');
        $spell = $this->onStack(0, "This spell can't be countered.\nYou gain 1 life.");
        $this->game->activate(0, $sage, 0, []);
        $life = $this->life(0);
        $this->does('Exile all other spells and counter all abilities.', type: 'Instant');

        $this->assertSame([GameObject::EXILE, $life, []], [$this->zone($spell), $this->life(0), $this->game->stack]);
    }

    /** Glen Elendra's Answer: only what opponents control, and a token for each spell and ability. */
    public function testOnlyWhatOpponentsControlIsCountered(): void
    {
        $mine = $this->onStack(0, 'You gain 5 life.');
        $life = $this->life(0);
        $this->does('Counter all spells your opponents control and all abilities your opponents control. Create a 1/1 blue and black Faerie creature token with flying for each spell and ability countered this way.', type: 'Instant');
        $this->assertSame([$life + 5, []], [$this->life(0), $this->tokens(0)]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($mine));

        $sage = $this->bear(1, 'Sage', '{0}: You gain 7 life.');
        $theirs = $this->made(1, 'Instant', 'You gain 5 life.', [], GameObject::HAND);
        $this->game->pass(0);
        $this->assertSame(1, $this->game->priority);
        $this->game->cast(1, $theirs);
        $this->game->activate(1, $sage, 0, []);
        $life = $this->life(1);
        $this->game->pass(1);
        $this->does('Counter all spells your opponents control and all abilities your opponents control. Create a 1/1 blue and black Faerie creature token with flying for each spell and ability countered this way.', type: 'Instant');
        $this->assertSame([$life, []], [$this->life(1), $this->game->stack]);
        $this->assertCount(2, $this->tokens(0));
    }

    /** Savor the Moment: the extra turn has no untap step, and the turn after it is as ever. */
    public function testTheExtraTurnHasNoUntapStep(): void
    {
        $land = $this->lands(0, 'Forest', 1)[0];
        $this->game->objects[$land]->tapped = true;
        $this->does('Take an extra turn after this one. Skip the untap step of that turn.');
        $this->passUntil(Step::PrecombatMain, 2);
        $this->restore();
        $this->assertSame([0, true], [$this->game->active, $this->game->objects[$land]->tapped]);
        $this->passUntil(Step::PrecombatMain, 3);
        $this->assertSame([1, true], [$this->game->active, $this->game->objects[$land]->tapped]);
        $this->passUntil(Step::PrecombatMain, 4);
        $this->assertSame([0, false], [$this->game->active, $this->game->objects[$land]->tapped]);
    }

    /** Runed Halo: a player protected from a name can't be targeted or dealt damage by it. */
    public function testAPlayerIsProtectedFromAName(): void
    {
        $this->does("As CARDNAME enters, choose a card name.\nYou have protection from the chosen card name.", type: 'Enchantment');
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'Pinger');
        [$pinger, $other] = [$this->bear(0, 'Pinger', '{0}: CARDNAME deals 1 damage to target player.'), $this->bear(0, 'Shooter', '{0}: CARDNAME deals 1 damage to target player.')];
        $life = $this->life(0);
        $this->rejects(fn () => $this->game->activate(0, $pinger, 0, ['p:0']));
        $this->game->activate(0, $other, 0, ['p:0']);
        $this->settle();
        $this->assertSame($life - 1, $this->life(0));
    }

    /** Martial Coup: the soldiers it makes are not among all other creatures. */
    public function testWhatWasJustMadeIsSpared(): void
    {
        [$mine, $theirs] = [$this->bear(0), $this->bear(1)];
        $this->lands(0, 'Plains', 5);
        $this->does('Create X 1/1 white Soldier creature tokens. If X is 5 or more, destroy all other creatures.', x: 5, more: ['manaCost' => '{X}']);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::GRAVEYARD], [$this->zone($mine), $this->zone($theirs)]);
        $this->assertCount(5, $this->tokens(0));
    }

    /** Avatar's Wrath: all other than the target; all, without one. */
    public function testAllButTheTargetAreAirbent(): void
    {
        [$mine, $theirs] = [$this->bear(0), $this->bear(1)];
        $this->does('Choose up to one target creature, then airbend all other creatures.', [$mine]);
        $this->assertSame([GameObject::BATTLEFIELD, GameObject::EXILE], [$this->zone($mine), $this->zone($theirs)]);
        $none = $this->made(0, 'Sorcery', 'Choose up to one target creature, then airbend all other creatures.', [], GameObject::HAND);
        $this->game->cast(0, $none, 0, ['-']);
        $this->settle();
        $this->assertSame(GameObject::EXILE, $this->zone($mine));
    }

    /** Deadly Vanity: the player chooses as it resolves, and all others are destroyed. */
    public function testAllButTheChosenAreDestroyed(): void
    {
        [$mine, $theirs, $walker] = [$this->bear(0), $this->bear(1), $this->made(1, 'Planeswalker — Jace', '[+1]: Draw a card.', ['loyalty' => '3'])];
        $this->does('Choose a creature or planeswalker, then destroy all other creatures and planeswalkers.');
        $this->game->chooseSacrifice(0, $this->game->choiceAwaiting()['id'], [$theirs]);
        $this->settle();

        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, GameObject::GRAVEYARD], [$this->zone($mine), $this->zone($theirs), $this->zone($walker)]);
    }

    /** Brimaz: a token enters blocking the same creature. */
    public function testATokenEntersBlocking(): void
    {
        $attacker = $this->bear(0);
        $king = $this->bear(1, 'Brimaz', "Vigilance\nWhenever Brimaz blocks a creature, create a 1/1 white Cat Soldier creature token with vigilance that's blocking that creature.");
        $this->game->objects[$attacker]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$attacker]);
        $this->passUntil(Step::DeclareBlockers);
        $this->game->declareBlockers(1, [$king => $attacker]);
        $this->settle();
        $token = $this->tokens(1)[0]->id;
        $this->assertSame([$king => $attacker, $token => $attacker], $this->game->blockers);
        $this->passUntil(Step::EndCombat);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($attacker));
    }

    /** Drakuseth: up to two others, never the first target again. */
    public function testTheOtherTargetsAreOthers(): void
    {
        $dragon = $this->bear(0, 'Dragon', 'Whenever CARDNAME attacks, CARDNAME deals 4 damage to any target and 3 damage to each of up to two other targets.');
        [$one, $two] = [$this->made(1, 'Creature — Elf', '', ['toughness' => '9']), $this->made(1, 'Creature — Elf', '', ['toughness' => '9'])];
        $this->game->objects[$dragon]->sick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$dragon]);
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$one}", "o:{$one}"]));
        $this->game->chooseTriggerTargets(0, ["o:{$one}", "o:{$two}", 'p:1']);
        $life = $this->life(1);
        $this->settle();

        $this->assertSame([4, 3, $life - 3], [$this->game->objects[$one]->damage, $this->game->objects[$two]->damage, $this->life(1)]);
    }

    /** Oona: a token for each card of the chosen color. */
    public function testCardsOfTheChosenColorAreCounted(): void
    {
        foreach (['G', 'U', 'G'] as $color) {
            $this->made(1, 'Creature — Elf', '', ['colors' => [$color], 'manaCost' => "{{$color}}"], GameObject::LIBRARY);
        }
        $id = $this->made(0, 'Sorcery', 'Choose a color. Target opponent exiles the top three cards of their library. For each card of the chosen color exiled this way, create a 1/1 blue and black Faerie Rogue creature token with flying.', [], GameObject::HAND);
        $this->game->cast(0, $id, 0, ['p:1']);
        $this->settle();
        $this->game->chooseWord(0, $this->game->choiceAwaiting()['id'], 'G');
        $this->settle();

        $this->assertCount(2, $this->tokens(0));
    }

    /** Fulgent Distraction: both are tapped, and all of their Equipment comes off, but no Aura does. */
    public function testEquipmentComesOffBoth(): void
    {
        [$one, $two] = [$this->bear(1), $this->bear(1, 'Wolf')];
        [$gear, $sword, $aura] = [$this->aura(1, 'Equip {1}', 'Shield', type: 'Artifact — Equipment'), $this->aura(1, 'Equip {1}', 'Sword', type: 'Artifact — Equipment'), $this->aura(1)];
        foreach ([$gear => $one, $sword => $two, $aura => $two] as $what => $host) {
            $this->game->objects[$what]->attachedTo = $host;
        }
        $this->does('Choose two target creatures. Tap those creatures, then unattach all Equipment from them.', [$one, $two]);

        $this->assertSame([null, null, $two], [$this->host($gear), $this->host($sword), $this->host($aura)]);
        $this->assertSame([true, true], [$this->game->objects[$one]->tapped, $this->game->objects[$two]->tapped]);
    }

    /** Topple: only what has the greatest power, or as much. */
    public function testOnlyTheGreatestIsATarget(): void
    {
        [$small, $large, $as] = [$this->bear(0), $this->bear(1, 'Giant', more: ['power' => '5']), $this->bear(1, 'Ogre', more: ['power' => '5'])];
        $text = 'Exile target creature with the greatest power among creatures on the battlefield.';
        $spell = $this->made(0, 'Sorcery', $text, [], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ["o:{$small}"]));
        $this->does($text, [$as]);
        $this->does($text, [$large]);
        $this->does($text, [$small]);
        $this->assertSame(GameObject::EXILE, $this->zone($small));
    }

    /** Burn Together: the creature that dealt the damage is sacrificed, not the one that was hit. */
    public function testWhatDealtTheDamageIsSacrificed(): void
    {
        [$mine, $theirs] = [$this->bear(0), $this->made(1, 'Creature — Wall', '', ['toughness' => '9'])];
        $this->does('Target creature you control deals damage equal to its power to any other target. Then sacrifice it.', [$mine, $theirs]);

        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD, 2], [$this->zone($mine), $this->zone($theirs), $this->game->objects[$theirs]->damage]);
    }

    /** Angelic Arbiter: an opponent who has cast a spell can't attack that turn. */
    public function testWhoCastASpellCannotAttack(): void
    {
        $this->bear(1, 'Arbiter', "Each opponent who cast a spell this turn can't attack with creatures.");
        $bear = $this->bear(0);
        $this->game->objects[$bear]->sick = false;
        $this->assertSame([$bear], $this->game->attackCandidates());
        $this->does('You gain 1 life.');
        $this->assertSame([], $this->game->attackCandidates());
    }
}
