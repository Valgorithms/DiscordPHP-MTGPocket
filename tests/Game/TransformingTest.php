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
 * What transforms, when it does, what happens as it does, and cards that are
 * exiled or die and come back as their other face.
 *
 * @covers \MTGPocket\Game\TransformText
 * @covers \MTGPocket\Game\Transforming
 */
final class TransformingTest extends CopyTestCase
{
    private const string TAPS = '{T}: Add {C}.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->game->setAutoPass(0, false);
        $this->game->setAutoPass(1, false);
    }

    /** A double-faced card, named `Name // Other`. */
    private function twoFaced(int $seat, string $names, string $text, string $backText = '', string $type = 'Creature — Human', string $backType = 'Creature — Horror', string $zone = GameObject::BATTLEFIELD, array $more = []): int
    {
        [$name, $other] = explode(' // ', $names);
        $back = ['name' => $other, 'type' => $backType, 'text' => $backText, 'manaCost' => ''] + (str_contains($backType, 'Creature') ? ['power' => '4', 'toughness' => '4'] : []);

        return $this->made($seat, $type, $text, $more + ['name' => $name, 'layout' => 'transform', 'back' => $back], $zone);
    }

    private function name(int $id): string
    {
        return $this->game->objects[$id]->name();
    }

    private function kills(int $id): void
    {
        $this->does('Destroy target creature.', [$id]);
    }

    private function untilMyUpkeep(): void
    {
        $this->passUntil(Step::Upkeep, $this->game->turn + 2);
    }

    private function uses(int $id, int $index = 0, array $targets = [], int $seat = 0): void
    {
        $this->game->activate($seat, $id, $index, $targets);
        $this->settle();
    }

    /** Has a creature attack the other player, unblocked, until the end of combat. */
    private function strikes(int ...$ids): void
    {
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers($this->game->active, $ids);
        $this->settle();
        $this->passUntil(Step::CombatDamage);
        $this->settle();
    }

    public function testWhatIsTurnedOver(): void
    {
        $mine = $this->twoFaced(0, 'Clerk // Beast', '');
        $second = $this->twoFaced(0, 'Baker // Wolf', '');
        $theirs = $this->twoFaced(1, 'Smith // Bat', '');
        $bear = $this->bear(0);
        $this->does('Transform target creature.', [$theirs]);
        $this->assertSame('Bat', $this->name($theirs));
        $this->assertSame('Bat 4/4 Creature — Horror', $this->is($theirs));
        // Something with one face stays as it is.
        $this->does('Transform target creature.', [$bear]);
        $this->assertSame('Bear', $this->name($bear));
        $this->does('Transform all Humans.');
        $this->assertSame(['Beast', 'Wolf', 'Bat'], array_map($this->name(...), [$mine, $second, $theirs]));
        // They are Horrors now.
        $this->does('Transform all Humans.');
        $this->assertSame(['Beast', 'Wolf', 'Bat'], array_map($this->name(...), [$mine, $second, $theirs]));
        $this->does('Transform any number of Horrors you control.');
        $this->answer($second);
        $this->answer(null);
        $this->assertSame(['Beast', 'Baker', 'Bat'], array_map($this->name(...), [$mine, $second, $theirs]));
    }

    public function testAnAbilityOfItsOwnTurnsItOnlyOnce(): void
    {
        $id = $this->twoFaced(0, 'Clerk // Beast', '{0}: Transform this creature.', '{0}: Transform this creature.');
        $this->game->activate(0, $id, 0);
        $this->game->activate(0, $id, 0);
        $this->settle();
        $this->assertSame('Beast', $this->name($id));
        $this->uses($id);
        $this->assertSame('Clerk', $this->name($id));
        // Another object's effect in response counts for the ability below it, but not for that one itself.
        $this->game->activate(0, $id, 0);
        $this->does('Transform target creature.', [$id], 0, [], 'Instant');
        $this->assertSame('Beast', $this->name($id));
    }

    public function testWhatCantTransform(): void
    {
        $id = $this->twoFaced(0, 'Clerk // Beast', '{0}: Transform this creature.');
        $wolf = $this->twoFaced(0, 'Howler // Wolf', '', '', 'Creature — Werewolf');
        $human = $this->twoFaced(0, 'Hunter // Moon', '', '', 'Creature — Human Werewolf');
        $this->bear(0, 'Immer', "Non-Human Werewolves you control can't transform.");
        $aura = $this->does("Enchant creature\nEnchanted creature can't attack, block, or transform.", [$id], 0, ['name' => 'Bound'], 'Enchantment — Aura');
        $this->uses($id);
        $this->does('Transform target creature.', [$wolf]);
        $this->does('Transform target creature.', [$human]);
        $this->assertSame(['Clerk', 'Howler', 'Moon'], array_map($this->name(...), [$id, $wolf, $human]));
        $this->does('Destroy target enchantment.', [$aura]);
        $this->uses($id);
        $this->assertSame('Beast', $this->name($id));
    }

    public function testComesBackAsItsOtherFace(): void
    {
        $id = $this->twoFaced(0, 'Ojer // Temple', 'When this creature dies, return it to the battlefield tapped and transformed under its owner\'s control with three time counters on it.', "{T}: Add {U}. Remove a time counter from this land.\n{0}: Transform this land. Activate only if it has no time counters on it and only as a sorcery.", 'Creature — God', 'Land');
        $this->kills($id);
        $temple = $this->game->objects[$id];
        $this->assertSame(['battlefield', 'Temple', true, 3], [$temple->zone, $temple->name(), $temple->tapped, $temple->counter('time')]);
        $this->rejects(fn () => $this->game->activate(0, $id, 1));
        $this->game->objects[$id]->addCounters('time', -3);
        $this->uses($id, 1);
        $this->assertSame('Ojer', $this->name($id));
    }

    public function testComesBackOnlyThisTurn(): void
    {
        $text = '{0}: This creature fights another target creature you control. When this creature dies this turn, return it to the battlefield transformed under your control.';
        $id = $this->twoFaced(0, 'Guardian // Garrison', $text, self::TAPS, 'Artifact Creature — Golem', 'Land');
        $second = $this->twoFaced(0, 'Guardian Two // Garrison Two', $text, self::TAPS, 'Artifact Creature — Golem', 'Land');
        $big = $this->bear(0, 'Big', '', ['power' => '1', 'toughness' => '9']);
        $this->uses($second, 0, ["o:{$big}"]);
        $this->uses($id, 0, ["o:{$second}"]);
        $this->assertSame(['battlefield', 'Garrison', 'battlefield', 'Garrison Two'], [$this->zone($id), $this->name($id), $this->zone($second), $this->name($second)]);
        $third = $this->twoFaced(0, 'Guardian Three // Garrison Three', $text, self::TAPS, 'Artifact Creature — Golem', 'Land');
        $this->uses($third, 0, ["o:{$big}"]);
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->kills($third);
        $this->assertSame('graveyard', $this->zone($third));
    }

    public function testAnotherPlayersCreatureComesBackToItsOwner(): void
    {
        $id = $this->twoFaced(1, 'Ojer // Temple', "When this creature dies, return it to the battlefield tapped and transformed under its owner's control.", self::TAPS, 'Creature — God', 'Land');
        $this->does('Gain control of target creature.', [$id]);
        $this->assertSame(0, $this->game->objects[$id]->controller);
        $this->kills($id);
        $this->assertSame(['Temple', 1], [$this->name($id), $this->game->objects[$id]->controller]);
    }

    public function testComesBackAsACurse(): void
    {
        $id = $this->twoFaced(0, 'Witch // Hex', 'When this creature dies, return it to the battlefield transformed under your control attached to target opponent.', "Enchant player\nCreatures enchanted player controls enter tapped.\nAt the beginning of enchanted player's upkeep, that player loses 1 life and you gain 1 life.", 'Creature — Human Shaman', 'Enchantment — Aura Curse');
        $this->kills($id);
        $this->assertSame(['battlefield', 'Hex', 1], [$this->zone($id), $this->name($id), $this->game->objects[$id]->enchantedPlayer]);
        $this->passUntil(Step::Upkeep, $this->game->turn + 1);
        $this->settle();
        $this->assertSame([21, 19], [$this->life(0), $this->life(1)]);
        $mine = $this->bear(0, 'Mine', '', ['manaCost' => '{0}'], 'Creature — Bear', GameObject::HAND);
        $theirs = $this->bear(1, 'Theirs', '', ['manaCost' => '{0}'], 'Creature — Bear', GameObject::HAND);
        $this->passUntil(Step::PrecombatMain);
        $this->game->cast(1, $theirs);
        $this->settle();
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 1);
        $this->game->cast(0, $mine);
        $this->settle();
        $this->assertSame([false, true], [$this->game->objects[$mine]->tapped, $this->game->objects[$theirs]->tapped || $this->game->objects[$theirs]->enteredTurn === 0]);
    }

    public function testComesBackAsAnAura(): void
    {
        $id = $this->twoFaced(0, 'Strangler // Grasp', 'When this creature dies, return it to the battlefield transformed under your control attached to target creature or planeswalker an opponent controls.', "Enchant creature or planeswalker an opponent controls\nAt the beginning of your upkeep, enchanted permanent's controller sacrifices a nonland permanent of their choice, then that player loses 1 life.", 'Creature — Human Rogue', 'Enchantment — Aura');
        $theirs = $this->bear(1, 'Theirs');
        $other = $this->bear(1, 'Other');
        $land = $this->made(1, 'Land', self::TAPS);
        $mine = $this->bear(0, 'Mine');
        $this->kills($id);
        $this->assertNotNull($this->game->triggerAwaitingTargets());
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$mine}"]));
        $this->game->chooseTriggerTargets(0, ["o:{$theirs}"]);
        $this->settle();
        $this->assertSame(['Grasp', $theirs], [$this->name($id), $this->game->objects[$id]->attachedTo]);
        $this->untilMyUpkeep();
        $this->settle();
        $asked = $this->game->choiceAwaiting();
        $this->rejects(fn () => $this->game->chooseSacrifice(1, $asked['id'], [$land]));
        $this->game->chooseSacrifice(1, $asked['id'], [$other]);
        $this->settle();
        $this->assertSame(['graveyard', 'battlefield', 19], [$this->zone($other), $this->zone($theirs), $this->life(1)]);
    }

    public function testAnAuraComesBackAfterTheCreature(): void
    {
        $id = $this->twoFaced(0, 'Journey // Cave', "Enchant creature you control\nWhen enchanted creature dies, return it to the battlefield under your control, then return this card to the battlefield transformed under your control.", self::TAPS, 'Enchantment — Aura', 'Land', GameObject::HAND);
        $bear = $this->bear(1);
        $this->does('Gain control of target creature.', [$bear]);
        $this->game->cast(0, $id, 0, ["o:{$bear}"]);
        $this->settle();
        $this->kills($bear);
        $this->assertSame(['battlefield', 0], [$this->zone($bear), $this->game->objects[$bear]->controller]);
        $this->assertSame(['battlefield', 'Cave'], [$this->zone($id), $this->name($id)]);
    }

    public function testExiledAndReturned(): void
    {
        $text = "Whenever another nontoken creature you control dies, exile this creature, then return it to the battlefield transformed under its owner's control. If you do, create a 2/2 black Zombie creature token.";
        $id = $this->twoFaced(0, 'Healer // Defiant', $text, '[+2]: Each player discards a card.', 'Creature — Human', 'Planeswalker — Liliana', GameObject::BATTLEFIELD, ['back' => ['name' => 'Defiant', 'type' => 'Planeswalker — Liliana', 'text' => '[+2]: Each player discards a card.', 'loyalty' => '3', 'manaCost' => '']]);
        $second = $this->twoFaced(0, 'Healer Two // Defiant Two', $text);
        $theirs = $this->bear(1);
        $this->kills($theirs);
        $this->assertSame('Healer', $this->name($id));
        // It has left before its ability resolves: no Zombie for that one.
        $this->kills($second);
        $this->assertSame(['Defiant', 3], [$this->name($id), $this->game->objects[$id]->counter('loyalty')]);
        $this->assertCount(1, $this->tokens(0));
        $third = $this->twoFaced(0, 'Healer Three // Defiant Three', $text);
        $this->kills($this->bear(0, 'Fodder'));
        $this->assertSame('Defiant Three', $this->name($third));
        $this->assertCount(2, $this->tokens(0));
    }

    public function testExiledAndReturnedUnderACondition(): void
    {
        $id = $this->twoFaced(0, 'Spark // Flame', "{0}: Spark deals 1 damage to target player or planeswalker. If Spark has dealt 3 or more damage this turn, exile her, then return her to the battlefield transformed under her owner's control.");
        $this->uses($id, 0, ['p:1']);
        $this->uses($id, 0, ['p:1']);
        $this->assertSame('Spark', $this->name($id));
        $this->uses($id, 0, ['p:1']);
        $this->assertSame(['Flame', 17], [$this->name($id), $this->life(1)]);
    }

    public function testASpellBecomesAPermanent(): void
    {
        $id = $this->twoFaced(0, "Origins // Summon", "You gain 2 life. If this spell was cast from a graveyard, exile it, then put it onto the battlefield transformed under its owner's control with a finality counter on it.\nFlashback {0}", '', 'Sorcery', 'Creature — Elemental', GameObject::HAND);
        $this->game->cast(0, $id);
        $this->settle();
        $this->assertSame(['graveyard', 22], [$this->zone($id), $this->life(0)]);
        $this->game->cast(0, $id, 0, [], 'fb');
        $this->settle();
        $this->assertSame(['battlefield', 'Summon', 1, 24], [$this->zone($id), $this->name($id), $this->game->objects[$id]->counter('finality'), $this->life(0)]);
        $this->kills($id);
        $this->assertSame('exile', $this->zone($id));
    }

    public function testAsItTransforms(): void
    {
        $curse = "Enchant player\nAs this permanent transforms into Curse, attach it to a player.\nAt the beginning of enchanted player's upkeep, they lose 1 life and you gain 1 life.\n{0}: Transform this permanent.";
        $id = $this->twoFaced(0, 'Leeches // Lurker', '{0}: Transform this creature.', '', 'Creature — Leech');
        $card = $this->twoFaced(0, 'Curse // Lurker', $curse, '{0}: Transform this creature.', 'Enchantment — Aura Curse', 'Creature — Leech Horror', GameObject::HAND);
        $this->assertNotSame($id, $card);
        $this->game->cast(0, $card, 0, ['p:1']);
        $this->settle();
        $this->assertSame(1, $this->game->objects[$card]->enchantedPlayer);
        $this->uses($card);
        $this->assertSame(['battlefield', 'Lurker', null], [$this->zone($card), $this->name($card), $this->game->objects[$card]->enchantedPlayer]);
        $this->uses($card);
        $asked = $this->game->choiceAwaiting();
        $this->assertSame(['opponent', 'you'], $asked['options'] ?? $asked['words'] ?? null);
        $this->rejects(fn () => $this->game->chooseWord(1, $asked['id'], 'you'));
        $this->restore();
        $this->game->chooseWord(0, $asked['id'], 'you');
        $this->settle();
        $this->assertSame(['battlefield', 'Curse', 0], [$this->zone($card), $this->name($card), $this->game->objects[$card]->enchantedPlayer]);
    }

    public function testAnEmblemAsItTransforms(): void
    {
        $id = $this->twoFaced(0, 'Soldier // Angel', "Whenever another creature dies, target opponent loses 1 life and you gain 1 life. If this is the fourth time this ability has resolved this turn, transform Soldier.", 'As this creature transforms into Angel, you get an emblem with "Whenever a creature dies, target opponent loses 1 life and you gain 1 life."');
        for ($i = 0; $i < 3; $i++) {
            $this->kills($this->bear(1, "Fodder {$i}"));
        }
        $this->assertSame(['Soldier', 17], [$this->name($id), $this->life(1)]);
        $this->kills($this->bear(1, 'Last'));
        $this->assertSame(['Angel', 16, 24], [$this->name($id), $this->life(1), $this->life(0)]);
        $this->kills($this->bear(1, 'More'));
        $this->assertSame([15, 25], [$this->life(1), $this->life(0)]);
    }

    public function testWhenItTransformsInto(): void
    {
        $id = $this->twoFaced(0, 'Hunter // Ravager', 'Whenever this creature enters or transforms into Hunter, create a 2/2 green Wolf creature token and you gain 2 life.', "Whenever this creature transforms into Ravager, it deals 2 damage to target opponent or planeswalker and 2 damage to up to one target creature that player or that planeswalker's controller controls.");
        $theirs = $this->bear(1, 'Theirs');
        $mine = $this->bear(0, 'Mine');
        $this->does('Transform target creature.', [$id]);
        $this->assertNotNull($this->game->triggerAwaitingTargets());
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ['p:1', "o:{$mine}"]));
        $this->game->chooseTriggerTargets(0, ['p:1', "o:{$theirs}"]);
        $this->settle();
        $this->assertSame([18, 'graveyard'], [$this->life(1), $this->zone($theirs)]);
        $this->does('Transform target creature.', [$id]);
        $this->assertSame(22, $this->life(0));
        $this->assertCount(1, $this->tokens(0));
    }

    public function testWatchingWhatTransforms(): void
    {
        $this->bear(0, 'Shaman', 'Whenever a permanent you control transforms into a non-Human creature, create a 2/2 green Wolf creature token.');
        $this->bear(0, 'Corruption', 'Whenever a permanent you control transforms or a permanent you control enters transformed, you gain 1 life.');
        $id = $this->twoFaced(0, 'Clerk // Beast', "When this creature dies, return it to the battlefield transformed under its owner's control.");
        $this->does('Transform target creature.', [$id]);
        $this->assertSame(21, $this->life(0));
        $this->assertCount(1, $this->tokens(0));
        // Turning back into a Human is no non-Human creature.
        $this->does('Transform target creature.', [$id]);
        $this->assertSame(22, $this->life(0));
        $this->assertCount(1, $this->tokens(0));
        $this->kills($id);
        $this->assertSame(['Beast', 23], [$this->name($id), $this->life(0)]);
        $this->assertCount(1, $this->tokens(0));
    }

    public function testConditionsToTransform(): void
    {
        $door = $this->twoFaced(0, 'Door // Core', '{0}: Transform this artifact. Activate only if there are four or more permanent types among cards in your graveyard.', self::TAPS, 'Artifact', 'Land');
        foreach (['Artifact', 'Creature — Bear', 'Instant', 'Enchantment', 'Sorcery'] as $type) {
            $this->made(0, $type, '', [], GameObject::GRAVEYARD);
        }
        $this->rejects(fn () => $this->game->activate(0, $door, 0));
        $this->made(0, 'Land', '', [], GameObject::GRAVEYARD);
        $this->uses($door);
        $this->assertSame('Core', $this->name($door));

        $fragment = $this->twoFaced(0, 'Fragment // Aurora', "At the beginning of your upkeep, if each player has 10 or less life, transform this artifact.\n{T}: Add one mana of any color. Each player loses 1 life.", '', 'Artifact');
        $this->game->players[0]->life = 5;
        $this->untilMyUpkeep();
        $this->settle();
        $this->assertSame('Fragment', $this->name($fragment));
        $this->game->players[1]->life = 10;
        $this->untilMyUpkeep();
        $this->settle();
        $this->assertSame('Aurora', $this->name($fragment));
    }

    public function testNoncombatDamageOfRedSources(): void
    {
        $id = $this->twoFaced(0, 'Temple // God', '{0}: Transform this land. Activate only if red sources you controlled dealt 4 or more noncombat damage this turn and only as a sorcery.', 'Trample', 'Land');
        $bolt = 'Zorp deals 3 damage to any target.';
        $burn = function (array $colors) use ($bolt): void {
            $spell = $this->made(0, 'Sorcery', $bolt, ['name' => 'Zorp', 'colors' => $colors], GameObject::HAND);
            $this->game->cast(0, $spell, 0, ['p:1']);
            $this->settle();
        };
        $burn(['R']);
        $burn(['G']);
        $this->rejects(fn () => $this->game->activate(0, $id, 0));
        $burn(['R']);
        $this->uses($id);
        $this->assertSame('God', $this->name($id));
    }

    public function testCombatDamageDealtToAPlayer(): void
    {
        $id = $this->twoFaced(0, 'Sidequest // Weapon', 'At the end of combat on your turn, if a player was dealt 6 or more combat damage this turn, transform this enchantment, then attach it to a creature you control.', "Equipped creature gets +2/+0 and has double strike.\nEquip {3}", 'Enchantment', 'Artifact — Equipment');
        $big = $this->bear(0, 'Big', '', ['power' => '5', 'toughness' => '5']);
        $small = $this->bear(0, 'Small', '', ['power' => '1', 'toughness' => '1']);
        $this->strikes($big);
        $this->passUntil(Step::EndCombat);
        $this->settle();
        $this->assertSame('Sidequest', $this->name($id));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->strikes($big, $small);
        $this->passUntil(Step::EndCombat);
        $this->settle();
        $this->answer($small);
        $this->assertSame(['Weapon', $small, 3], [$this->name($id), $this->game->objects[$id]->attachedTo, $this->game->power($this->game->objects[$small])]);
    }

    public function testBecomesAnAuraOfWhatThatPlayerControls(): void
    {
        $text = 'When this creature deals combat damage to a player, you may transform it. If you do, attach it to target creature that player controls.';
        $id = $this->twoFaced(0, 'Seizer // Haunting', $text, "Enchant creature\nYou control enchanted creature.", 'Creature — Spirit', 'Enchantment — Aura');
        $theirs = $this->bear(1, 'Theirs');
        $this->bear(1, 'Other');
        $mine = $this->bear(0, 'Mine');
        $this->strikes($id);
        $this->rejects(fn () => $this->game->chooseTriggerTargets(0, ["o:{$mine}"]));
        $this->game->chooseTriggerTargets(0, ["o:{$theirs}"]);
        $this->settle();
        $asked = $this->game->choiceAwaiting();
        $this->game->chooseOptional(0, $asked['type'] ?? $asked['kind'], $asked['id'], 'accept');
        $this->settle();
        $this->assertSame(['Haunting', $theirs, 0], [$this->name($id), $this->game->objects[$id]->attachedTo, $this->game->objects[$theirs]->controller]);
    }

    public function testDidntAttackThisTurn(): void
    {
        $id = $this->twoFaced(0, 'Scholar // Brute', "{T}: Draw a card, then discard a card. If a creature card is discarded this way, untap this creature, then transform it.", "At the beginning of your end step, if this creature didn't attack this turn, tap this creature, then transform it.");
        $this->made(0, 'Sorcery', '', ['name' => 'Page'], GameObject::HAND);
        $bear = $this->bear(0, 'Paper', '', [], 'Creature — Bear', GameObject::HAND);
        $this->uses($id);
        $this->assertSame('discard', $this->game->decision(0));
        $this->game->discard(0, [$bear]);
        $this->settle();
        $this->assertSame(['Brute', false], [$this->name($id), $this->game->objects[$id]->tapped]);
        $this->strikes($id);
        $this->passUntil(Step::End);
        $this->settle();
        $this->assertSame('Brute', $this->name($id));
        $this->passUntil(Step::End, $this->game->turn + 2);
        $this->settle();
        $this->assertSame(['Scholar', true], [$this->name($id), $this->game->objects[$id]->tapped]);
    }

    public function testAttackingWithExactlyTwo(): void
    {
        $id = $this->twoFaced(0, 'Suitor // Dancer', 'When you attack with exactly two creatures, transform this creature.');
        $others = [$this->bear(0, 'One'), $this->bear(0, 'Two'), $this->bear(0, 'Three')];
        $this->strikes(...$others);
        $this->assertSame('Suitor', $this->name($id));
        $this->passUntil(Step::PrecombatMain, $this->game->turn + 2);
        $this->strikes($others[0], $others[1]);
        $this->assertSame('Dancer', $this->name($id));
    }

    public function testDamageThatIsAtLeast(): void
    {
        $god = $this->bear(0, 'Axonil', "If a red source you control would deal an amount of noncombat damage less than Axonil's power to an opponent, that source deals damage equal to Axonil's power instead.", ['power' => '4', 'toughness' => '4']);
        $deals = function (int $amount, array $colors, int $target) {
            $spell = $this->made(0, 'Sorcery', "Zorp deals {$amount} damage to target player.", ['name' => 'Zorp', 'colors' => $colors], GameObject::HAND);
            $this->game->cast(0, $spell, 0, ["p:{$target}"]);
            $this->settle();

            return $this->life($target);
        };
        $this->assertSame(16, $deals(1, ['R'], 1));
        $this->assertSame(11, $deals(5, ['R'], 1));
        $this->assertSame(10, $deals(1, ['G'], 1));
        $this->assertSame(19, $deals(1, ['R'], 0));
        $this->game->objects[$god]->addCounters('+1/+1', 1);
        $this->assertSame(5, $deals(1, ['R'], 1));
    }

    public function testASpellIsGivenRebound(): void
    {
        $this->bear(0, 'Pakpatiq', 'Whenever you cast an instant spell from your hand, it gains rebound.');
        $sorcery = $this->does('You gain 1 life.');
        $this->assertSame('graveyard', $this->zone($sorcery));
        $instant = $this->does('You gain 2 life.', [], 0, [], 'Instant');
        $this->assertSame(['exile', 23], [$this->zone($instant), $this->life(0)]);
        $this->untilMyUpkeep();
        $this->game->cast(0, $instant, 0, [], 'rb');
        $this->settle();
        $this->assertSame(['graveyard', 25], [$this->zone($instant), $this->life(0)]);
    }

    public function testASpellKeepsWhatItWasGiven(): void
    {
        $this->bear(0, 'Judith', 'Whenever you cast an instant or sorcery spell, that spell gains deathtouch and lifelink.');
        $this->bear(0, 'Waystone', 'Whenever you cast your first creature spell each turn, that spell gains mobilize 1.');
        $big = $this->bear(1, 'Big', '', ['toughness' => '9']);
        $this->does('Zorp deals 1 damage to target creature.', [$big], 0, ['name' => 'Zorp']);
        $this->assertSame(['graveyard', 21], [$this->zone($big), $this->life(0)]);
        $first = $this->does('Haste', [], 0, ['name' => 'First'], 'Creature — Bear');
        $second = $this->does('Haste', [], 0, ['name' => 'Second'], 'Creature — Bear');
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$first, $second]);
        $this->settle();
        $this->assertCount(1, $this->tokens(0));
    }

    public function testASpellIsGivenSunburst(): void
    {
        $array = $this->made(0, 'Artifact', '{0}: When you next cast an artifact spell this turn, that spell gains sunburst.');
        $this->uses($array);
        [$forest, $island] = [$this->lands(0, 'Forest', 1), $this->lands(0, 'Island', 1)];
        $spell = $this->made(0, 'Artifact Creature — Golem', '', ['manaCost' => '{2}'], GameObject::HAND);
        $this->game->cast(0, $spell);
        $this->settle();
        $this->assertSame(['battlefield', 2, 0], [$this->zone($spell), $this->game->objects[$spell]->counter('+1/+1'), $this->game->objects[$spell]->counter('charge')]);
        $this->assertTrue($this->game->objects[$forest[0]]->tapped && $this->game->objects[$island[0]]->tapped);
    }

    public function testIncubatesManyTimes(): void
    {
        $this->does('Incubate 2 twice.');
        $this->assertSame([2, 2], array_map(fn (GameObject $token) => $token->counter('+1/+1'), $this->tokens(0)));
        $first = $this->tokens(0)[0]->id;
        $this->does('Transform target Incubator token you control. Double the number of +1/+1 counters on it.', [$first]);
        $this->assertSame([4, 2], array_map(fn (GameObject $token) => $token->counter('+1/+1'), $this->tokens(0)));
        $this->does('Transform all Incubator tokens you control.');
        $this->assertSame([4, 2], array_map(fn (GameObject $token) => $this->game->power($token), $this->tokens(0)));
        $spell = $this->made(0, 'Creature — Cat', 'When this creature enters, incubate 3 X times.', ['manaCost' => '{X}'], GameObject::HAND);
        $this->lands(0, 'Forest', 3);
        $this->game->cast(0, $spell, 3);
        $this->settle();
        $this->assertCount(5, $this->tokens(0));
    }

    public function testDestroysAllOthersExceptFor(): void
    {
        $kept = [$this->made(0, 'Artifact'), $this->made(1, 'Land', self::TAPS), $this->bear(1, 'Praetor', '', [], 'Creature — Phyrexian')];
        $gone = [$this->bear(0), $this->made(1, 'Enchantment')];
        $self = $this->made(0, 'Enchantment', '{0}: Destroy all other permanents except for artifacts, lands, and Phyrexians.');
        $this->uses($self);
        $this->assertSame(array_fill(0, 4, 'battlefield'), array_map($this->zone(...), [...$kept, $self]));
        $this->assertSame(['graveyard', 'graveyard'], array_map($this->zone(...), $gone));
    }

    public function testCheaperAtTheEnchantedPlayer(): void
    {
        $curse = $this->made(0, 'Enchantment — Aura Curse', "Enchant player\nSpells you cast that target enchanted player cost {1} less to cast.", [], GameObject::HAND);
        $this->game->cast(0, $curse, 0, ['p:1']);
        $this->settle();
        $spell = $this->made(0, 'Sorcery', 'Target player loses 1 life.', ['manaCost' => '{1}'], GameObject::HAND);
        $this->rejects(fn () => $this->game->cast(0, $spell, 0, ['p:0']));
        $this->game->cast(0, $spell, 0, ['p:1']);
        $this->settle();
        $this->assertSame(19, $this->life(1));
    }

    public function testThisAndAnotherTargetGet(): void
    {
        $id = $this->bear(0, 'Invoker', "{0}: This creature and up to one other target creature each get +3/+3 until end of turn.");
        $other = $this->bear(0, 'Other');
        $this->rejects(fn () => $this->game->activate(0, $id, 0, ["o:{$id}"]));
        $this->uses($id, 0, ["o:{$other}"]);
        $this->uses($id, 0, ['-']);
        $this->assertSame([8, 5], [$this->game->power($this->game->objects[$id]), $this->game->power($this->game->objects[$other])]);
    }

    public function testWhenAPlayerLosesTheGame(): void
    {
        $this->bear(0, 'Withengar', 'Whenever a player loses the game, put thirteen +1/+1 counters on Withengar.');
        $this->game->concede(1);
        $this->restore();
        $this->assertSame(0, $this->game->winner);
    }

    public function testNightFallsAndWerewolvesTurn(): void
    {
        $this->bear(0, 'Overlord', 'At the beginning of your upkeep, if you control three or more Wolves and/or Werewolves, it becomes night. Then transform any number of Human Werewolves you control.');
        $this->bear(0, 'One', '', [], 'Creature — Wolf');
        $this->bear(0, 'Two', '', [], 'Creature — Wolf');
        $day = $this->twoFaced(0, 'Daily // Nightly', 'Daybound', 'Nightbound', 'Creature — Human Werewolf', 'Creature — Werewolf');
        $old = $this->twoFaced(0, 'Hunter // Moon', '', '', 'Creature — Human Werewolf', 'Creature — Werewolf');
        // Two spells each turn, so that nothing else makes it night.
        $this->does('You gain 1 life.');
        $this->does('You gain 1 life.');
        $this->assertSame('Daily', $this->name($day));
        $this->untilMyUpkeep();
        $this->settle();
        $this->answer($old);
        if ($this->game->choiceAwaiting() !== null) {
            $this->answer(null);
        }
        $this->assertSame(['Nightly', 'Moon'], [$this->name($day), $this->name($old)]);
    }
}
