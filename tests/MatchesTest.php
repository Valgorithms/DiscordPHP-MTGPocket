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

namespace MTGPocket\Tests;

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Cards\CardPool;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;
use MTGPocket\Matches\MatchRecord;
use MTGPocket\Matches\PanelActions;
use MTGPocket\Pocket;

/**
 * Challenges, the games they start, the action panel's flow, and the
 * match messages.
 *
 * @covers \MTGPocket\Matches\MatchService
 * @covers \MTGPocket\Matches\MatchRecord
 * @covers \MTGPocket\Matches\PanelActions
 * @covers \MTGPocket\Repository\MatchRepository
 * @covers \MTGPocket\Builders\MatchMessageBuilder
 */
final class MatchesTest extends PocketTestCase
{
    private const string ALICE = '111111111111111111';
    private const string BOB = '222222222222222222';

    private int $seed = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pocket = new Pocket($this->directory, null, fn () => $this->now, fn () => str_pad(dechex(++$this->seed), 32, 'a', STR_PAD_LEFT));

        $pool = new CardPool('TST', 'Test Set', '2020-01-01');
        $pool->add(['uuid' => 'bears', 'name' => 'Grizzly Bears', 'rarity' => 'common', 'colors' => ['G'], 'manaValue' => 2.0, 'type' => 'Creature — Bear', 'manaCost' => '{1}{G}', 'power' => '2', 'toughness' => '2']);
        $pool->add(['uuid' => 'shock', 'name' => 'Shock', 'rarity' => 'common', 'colors' => ['R'], 'manaValue' => 1.0, 'type' => 'Instant', 'manaCost' => '{R}', 'text' => 'Shock deals 2 damage to any target.']);
        $pool->add(['uuid' => 'oldcard', 'name' => 'Old Import', 'rarity' => 'common', 'colors' => ['R'], 'manaValue' => 1.0, 'type' => 'Instant']);
        $this->pocket->pools->save($pool);

        foreach ([[self::ALICE, 'Alice'], [self::BOB, 'Bob']] as [$id, $name]) {
            $this->pocket->inventories->addCards($id, ['bears' => 4, 'shock' => 4, 'oldcard' => 1]);
            $builder = $this->pocket->deckBuilder;
            $builder->create($id, $name, 'Gruul', 'casual');
            $builder->add($id, 'Gruul', 'bears', 4);
            $builder->add($id, 'Gruul', 'shock', 4);
            $builder->add($id, 'Gruul', 'Forest', 16);
            $builder->add($id, 'Gruul', 'Mountain', 16);
        }
    }

    private function startMatch(): MatchRecord
    {
        $match = $this->pocket->matches->challenge(self::ALICE, 'Alice', self::BOB, 'Bob');

        return $this->pocket->matches->accept($match->id, self::BOB, 'Bob');
    }

    /** A card name is picked from those offered, or typed in a form. */
    public function testChoosingACardNameInThePanel(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        $ids = [self::ALICE, self::BOB];
        $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $player = $ids[$active = $match->game->active];
        $match = $this->modifyGame($match, function (Game $game) use ($active, &$needle): void {
            $game->addCard(1 - $active, $this->pocket->deckBuilder->cardData('bears'), GameObject::BATTLEFIELD);
            $needle = $game->addCard($active, ['uuid' => 'needle', 'name' => 'Pithing Needle', 'type' => 'Artifact', 'manaCost' => '{0}', 'text' => "As this artifact enters, choose a card name.\nActivated abilities of sources with the chosen name can't be activated unless they're mana abilities."], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $needle]);
        while ($match->game->decision($active) !== 'word') {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $choice = (string) $match->game->choiceAwaiting()['id'];
        foreach (['Pithing Needle**: choose a card name', '"value":"Grizzly Bears"', 'Type another name', "nameform:{$choice}"] as $shown) {
            $this->assertStringContainsString($shown, $json);
        }
        $this->assertStringContainsString("named:{$choice}", (string) json_encode(MatchMessageBuilder::nameForm($match->id, (int) $choice)));
        [$match, $changed] = $panel->run($match->id, $player, 'named', [$choice], ['Prodigal Pyromancer']);
        $this->assertTrue($changed);
        $this->assertSame('Prodigal Pyromancer', $match->game->objects[$needle]->chosen);
    }

    /** `You control target player during that player's next turn.`: one player has the panel of the other's turn, who can only concede. */
    public function testATurnThatTheOtherPlayerDecides(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        $ids = [self::ALICE, self::BOB];
        $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $active = $match->game->active;
        [$master, $puppet] = [$ids[$active], $ids[1 - $active]];
        $names = [self::ALICE => 'Alice', self::BOB => 'Bob'];
        $match = $this->modifyGame($match, function (Game $game) use ($active, &$fears, &$land): void {
            $fears = $game->addCard($active, ['uuid' => 'fears', 'name' => 'Worst Fears', 'type' => 'Sorcery', 'manaCost' => '{0}', 'text' => "You control target player during that player's next turn. Exile Worst Fears."], GameObject::HAND)->id;
            $land = $game->addCard(1 - $active, ['uuid' => 'isle', 'name' => 'Lone Isle', 'type' => 'Land', 'text' => '{T}: Add {U}.'], GameObject::HAND)->id;
        });
        $panel->run($match->id, $master, 'play', [], [(string) $fears]);
        [$match] = $panel->run($match->id, $master, 'tgt', [], ['p:'.(1 - $active)]);
        for ($i = 0; $i < 60 && ! ($match->game->active !== $active && $match->game->decision(1 - $active) === 'priority' && $match->game->step === Step::PrecombatMain); $i++) {
            $match = $this->modifyGame($match, function (Game $game): void {
                match ($game->decision($seat = $game->waitingOn()[0])) {
                    'attack' => $game->declareAttackers($seat, []),
                    'discard' => $game->discard($seat, array_slice($game->players[$seat]->hand, 0, $game->discardCount())),
                    default => $game->pass($seat),
                };
            });
        }
        $this->assertSame(1 - $active, $match->game->active);
        $json = fn (string $player): string => (string) json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertSame([$master], MatchMessageBuilder::waiting($match)['ids']);
        $this->assertStringContainsString("You make **{$names[$puppet]}**'s decisions now.", $json($master));
        $this->assertStringContainsString("{$names[$puppet]}'s hand", $json($master));
        $this->assertStringContainsString('Lone Isle', $json($master));
        $this->assertStringContainsString("**{$names[$master]}** makes your decisions now.", $json($puppet));
        $this->assertStringNotContainsString('Pass priority', $json($puppet));
        $this->assertException(fn () => $panel->run($match->id, $puppet, 'play', [], [(string) $land]), "{$names[$master]} makes your decisions now.");
        [$match] = $panel->run($match->id, $master, 'play', [], [(string) $land]);
        $this->assertSame([GameObject::BATTLEFIELD, 1 - $active], [$match->game->objects[$land]->zone, $match->game->objects[$land]->controller]);
        $match = $this->pocket->matches->leave($puppet);
        $this->assertSame([Game::OVER, $active], [$match->game->stage, $match->game->winner]);
    }

    /** A creature type is picked from those offered, or typed; a color has a name. */
    public function testChoosingATypeAndAColorInThePanel(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        $ids = [self::ALICE, self::BOB];
        $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $player = $ids[$active = $match->game->active];
        foreach (['creature type' => ['type', 'elf', 'chose Elf'], 'color' => ['color', 'R', 'chose red']] as $what => [$why, $answer, $note]) {
            $match = $this->modifyGame($match, function (Game $game) use ($active, $what, &$stone): void {
                $stone = $game->addCard($active, ['uuid' => "stone-{$what}", 'name' => "Stone of {$what}", 'type' => 'Artifact', 'manaCost' => '{0}', 'text' => "As this artifact enters, choose a {$what}.\nCreatures you control of the chosen ".($what === 'color' ? 'color' : 'type').' get +1/+1.'], GameObject::HAND)->id;
            });
            [$match] = $panel->run($match->id, $player, 'play', [], [(string) $stone]);
            while ($match->game->decision($active) !== 'word') {
                [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
            }
            $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $choice = (string) $match->game->choiceAwaiting()['id'];
            $this->assertSame($why === 'type', str_contains($json, "nameform:{$choice}:type"));
            $this->assertSame($why === 'color', str_contains($json, '"label":"Red"'));
            $this->assertStringContainsString('creature type', (string) json_encode(MatchMessageBuilder::nameForm($match->id, (int) $choice, 'type')));
            [$match, $changed] = $panel->run($match->id, $player, $why === 'type' ? 'named' : 'word', [$choice], [$answer]);
            $this->assertTrue($changed);
            $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$stone]->zone);
            $this->assertStringContainsString($note, MatchMessageBuilder::permanent($match->game, $match->game->objects[$stone]));
        }
    }

    public function testChallengeRules(): void
    {
        $matches = $this->pocket->matches;
        $this->assertException(fn () => $matches->challenge(self::ALICE, 'Alice', self::ALICE, 'Alice'), 'cannot challenge yourself');
        $this->assertException(fn () => $matches->challenge('333', 'Carol', self::BOB, 'Bob'), 'no deck to play with');

        $this->pocket->deckBuilder->create(self::ALICE, 'Alice', 'Tiny', 'casual');
        $this->assertException(fn () => $matches->challenge(self::ALICE, 'Alice', self::BOB, 'Bob', 'Tiny'), 'Casual needs at least 40');

        $this->pocket->deckBuilder->add(self::ALICE, 'Tiny', 'oldcard', 1);
        $this->pocket->deckBuilder->add(self::ALICE, 'Tiny', 'Mountain', 39);
        $this->assertException(fn () => $matches->challenge(self::ALICE, 'Alice', self::BOB, 'Bob', 'Tiny'), 'rules data for **Old Import** has not been imported');

        $match = $matches->challenge(self::ALICE, 'Alice', self::BOB, 'Bob');
        $this->assertSame(MatchRecord::PENDING, $match->status);
        $this->assertSame('Gruul', $match->challenger()['deckName']);
        $this->assertSame($match->id, $matches->current(self::ALICE)?->id);
        $this->assertNull($matches->current(self::BOB), 'Bob is not in it until he accepts.');
        $this->assertException(fn () => $matches->challenge(self::ALICE, 'Alice', self::BOB, 'Bob'), 'already in a match');
        $this->assertException(fn () => $matches->accept($match->id, self::ALICE, 'Alice'), 'Only **Bob** can accept');

        $declined = $matches->decline($match->id, self::BOB);
        $this->assertSame(MatchRecord::DECLINED, $declined->status);
        $this->assertNull($matches->current(self::ALICE));
        $this->assertException(fn () => $matches->accept($match->id, self::BOB, 'Bob'), 'no longer open');
    }

    public function testAcceptStartsTheGameAndItIsSaved(): void
    {
        $match = $this->startMatch();
        $this->assertSame(MatchRecord::PLAYING, $match->status);
        $this->assertSame(Game::MULLIGAN, $match->game->stage);
        foreach ($match->game->players as $player) {
            $this->assertCount(7, $player->hand);
            $this->assertCount(33, $player->library);
        }
        $this->assertSame($match->id, $this->pocket->matches->current(self::BOB)?->id);

        $reloaded = (new Pocket($this->directory))->matches->find($match->id);
        $this->assertSame(json_encode($match->game->toArray()), json_encode($reloaded->game->toArray()));
    }

    /** A side deck comes along: its companion is revealed beside Keep, and taken from the list of plays. */
    public function testACompanionOfTheSideDeckThroughThePanel(): void
    {
        $pool = new CardPool('CMP', 'Companions', '2020-04-24');
        $pool->add(['uuid' => 'lurrus', 'name' => 'Lurrus', 'rarity' => 'rare', 'colors' => ['W'], 'manaValue' => 3.0, 'type' => 'Legendary Creature — Cat Nightmare', 'manaCost' => '{1}{W/B}{W/B}', 'power' => '3', 'toughness' => '2', 'text' => 'Companion — Each permanent card in your starting deck has mana value 2 or less. (If this card is your chosen companion, you may put it into your hand from outside the game for {3} as a sorcery.)']);
        $this->pocket->pools->save($pool);
        $this->pocket->inventories->addCards(self::ALICE, ['lurrus' => 1]);
        $this->pocket->deckBuilder->add(self::ALICE, 'Gruul', 'lurrus', 1, true);
        $match = $this->startMatch();
        [$lurrus] = $match->game->players[0]->outside;
        $this->assertSame([], $match->game->players[1]->outside);
        $this->assertStringContainsString('Reveal a companion', json_encode(MatchMessageBuilder::actions($match, self::ALICE)));
        $this->assertStringNotContainsString('Lurrus', json_encode(MatchMessageBuilder::board($match)));

        $panel = new PanelActions($this->pocket->matches);
        [$match, $changed] = $panel->run($match->id, self::ALICE, 'companion', [], [(string) $lurrus]);
        $this->assertTrue($changed);
        $this->assertStringNotContainsString('Reveal a companion', json_encode(MatchMessageBuilder::actions($match, self::ALICE)));
        $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        if ($match->game->active === 1) {
            $match = $this->modifyGame($match, function (Game $game): void {
                $game->active = $game->priority = 0;
            });
        }
        $match = $this->modifyGame($match, function (Game $game): void {
            foreach (range(1, 3) as $n) {
                $game->addCard(0, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD);
            }
        });
        $this->assertStringContainsString('put your companion into your hand for {3}', json_encode(MatchMessageBuilder::actions($match, self::ALICE)));
        [$match] = $panel->run($match->id, self::ALICE, 'play', [], ["{$lurrus}:companion"]);
        $this->assertContains($lurrus, $match->game->players[0]->hand);
    }

    public function testPlayingThroughThePanel(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        $ids = [self::ALICE, self::BOB];

        // Bob mulligans once, then both keep; Bob puts one card on the bottom.
        [$match, $changed] = $panel->run($match->id, self::BOB, 'mull');
        $this->assertTrue($changed);
        $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $this->assertSame('bottom', $match->game->decision(1));
        [$match] = $panel->run($match->id, self::BOB, 'bottom', [], [(string) $match->game->players[1]->hand[0]]);
        $this->assertSame(Game::PLAYING, $match->game->stage);

        // Whoever plays first stops in their first main phase and plays a land.
        $game = $match->game;
        $active = $game->active;
        $player = $ids[$active];
        $this->assertSame(Step::PrecombatMain, $game->step);
        $land = $this->landInHand($game, $active);
        if ($land !== null) {
            [$match] = $panel->run($match->id, $player, 'play', [], [(string) $land]);
            $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$land]->zone);
        }

        // A spell with a target is cast in steps: pick it, then its target.
        $match = $this->giveShock($match, $active);
        $shock = end($match->game->players[$active]->hand);
        [$match, $changed] = $panel->run($match->id, $player, 'play', [], [(string) $shock]);
        $this->assertFalse($changed, 'Nothing is cast until the target is picked.');
        $this->assertSame($shock, $match->choice($player)['cast']['id']);
        $panelJson = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Choose a target for Shock', $panelJson);

        $opponent = 'p:'.$match->game->opponent($active);
        [$match, $changed] = $panel->run($match->id, $player, 'tgt', [], [$opponent]);
        $this->assertTrue($changed);
        $this->assertSame([], $match->choice($player), 'The picks are cleared once it is cast.');
        $this->assertSame(GameObject::STACK, $match->game->objects[$shock]->zone);

        // Both pass: it resolves.
        while ($match->game->stack !== []) {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $this->assertSame(18, $match->game->players[$match->game->opponent($active)]->life);

        // A bad pick is explained and changes nothing.
        try {
            $panel->run($match->id, $ids[$match->game->opponent($active)], 'pass');
            $this->fail('Only the player with priority can pass.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('priority', $e->getMessage());
        }

        // Leaving concedes.
        $over = $this->pocket->matches->leave(self::BOB);
        $this->assertSame(MatchRecord::OVER, $over->status);
        $this->assertSame(0, $over->game->winner);
        $this->assertNull($this->pocket->matches->current(self::ALICE));
        $this->assertStringContainsString('🏆 **Alice** wins!', json_encode(MatchMessageBuilder::board($over), JSON_UNESCAPED_UNICODE));
    }

    public function testAttackingAndBlockingThroughThePanel(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        $ids = [self::ALICE, self::BOB];
        $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');

        // Each player gets a Grizzly Bears that can fight, then combat begins.
        $match = $this->modifyGame($match, function (Game $game) use (&$attacker, &$blocker): void {
            $attacker = $game->addCard($game->active, $this->pocket->deckBuilder->cardData('bears'), GameObject::BATTLEFIELD)->id;
            $blocker = $game->addCard($game->defender(), $this->pocket->deckBuilder->cardData('bears'), GameObject::BATTLEFIELD)->id;
            // Attacking costs {1}, and one land pays for it.
            $game->addCard($game->defender(), ['name' => 'Toll', 'type' => 'Enchantment', 'text' => 'Creatures can\'t attack you unless their controller pays {1} for each of those creatures.', 'manaCost' => '{0}'], GameObject::BATTLEFIELD);
            $game->addCard($game->active, ['name' => 'Toll Land', 'type' => 'Land', 'text' => '{T}: Add {C}.'], GameObject::BATTLEFIELD);
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
        });
        $active = $match->game->active;
        while ($match->game->decision($active) !== 'attack') {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }

        [$match, $changed] = $panel->run($match->id, $ids[$active], 'atk', [], [(string) $attacker]);
        $this->assertFalse($changed);
        $json = json_encode(MatchMessageBuilder::actions($match, $ids[$active]), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Attack with 1 (pay {1})', $json);
        [$match] = $panel->run($match->id, $ids[$active], 'atkgo');
        $this->assertArrayHasKey($attacker, $match->game->attackers);

        while ($match->game->decision($match->game->defender()) !== 'block') {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $defender = $ids[$match->game->defender()];
        [$match] = $panel->run($match->id, $defender, 'blk', [(string) $attacker], [(string) $blocker]);
        $json = json_encode(MatchMessageBuilder::actions($match, $defender), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Block Grizzly Bears 2/2 with', $json);
        [$match] = $panel->run($match->id, $defender, 'blkgo');
        $this->assertSame([$blocker => $attacker], $match->game->blockers);

        while ($match->game->step !== Step::PostcombatMain) {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$attacker]->zone);
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$blocker]->zone);
    }

    public function testAttackingAPlaneswalkerThroughThePanel(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        $ids = [self::ALICE, self::BOB];
        $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        [$first, $second, $jace] = [0, 0, 0];
        $match = $this->modifyGame($match, function (Game $game) use (&$first, &$second, &$jace): void {
            $first = $game->addCard($game->active, $this->pocket->deckBuilder->cardData('bears'), GameObject::BATTLEFIELD)->id;
            $second = $game->addCard($game->active, $this->pocket->deckBuilder->cardData('bears'), GameObject::BATTLEFIELD)->id;
            $jace = $game->addCard($game->defender(), ['name' => 'Jace of the Test', 'type' => 'Legendary Planeswalker — Jace', 'text' => '[+1]: Draw a card.', 'loyalty' => '5', 'manaCost' => '{0}'], GameObject::BATTLEFIELD)->id;
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
        });
        $active = $match->game->active;
        while ($match->game->decision($active) !== 'attack') {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        // Nobody attacks yet, so there is nobody to send there.
        $this->assertStringNotContainsString('Attack Jace', json_encode(MatchMessageBuilder::actions($match, $ids[$active])));
        [$match] = $panel->run($match->id, $ids[$active], 'atk', [], [(string) $first, (string) $second]);
        $this->assertStringContainsString('Attack Jace of the Test instead with', json_encode(MatchMessageBuilder::actions($match, $ids[$active]), JSON_UNESCAPED_UNICODE));
        [$match] = $panel->run($match->id, $ids[$active], 'atkat', [(string) $jace], [(string) $first]);
        [$match] = $panel->run($match->id, $ids[$active], 'atkgo');
        $this->assertSame([$jace, null], [$match->game->attackedBy($first)->id, $match->game->attackedBy($second)]);
        $life = $match->game->players[1 - $active]->life;
        while ($match->game->step !== Step::PostcombatMain) {
            $defender = $match->game->defender();
            [$match] = $match->game->decision($defender) === 'block' ? $panel->run($match->id, $ids[$defender], 'noblk') : $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $this->assertSame([3, $life - 2], [$match->game->objects[$jace]->counter('loyalty'), $match->game->players[1 - $active]->life]);
    }

    public function testNewTargetsForACopyThroughThePanel(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        $ids = [self::ALICE, self::BOB];
        $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $active = $match->game->active;
        $player = $ids[$active];
        $opponent = $match->game->opponent($active);
        foreach ([1, 2] as $keeps) {
            $match = $this->modifyGame($match, function (Game $game) use ($active, $opponent, $keeps): void {
                $bolt = $game->addCard($active, ['uuid' => "bolt{$keeps}", 'name' => 'Free Bolt', 'type' => 'Instant', 'manaCost' => '{0}', 'text' => 'Free Bolt deals 3 damage to any target.'], GameObject::HAND)->id;
                $copy = $game->addCard($active, ['uuid' => "copy{$keeps}", 'name' => 'Free Copy', 'type' => 'Instant', 'manaCost' => '{0}', 'text' => 'Copy target instant or sorcery spell. You may choose new targets for the copy.'], GameObject::HAND)->id;
                $game->cast($active, $bolt, 0, ["p:{$opponent}"]);
                $game->cast($active, $copy, 0, ["s:{$game->stack[0]['id']}"]);
            });
            while ($match->game->decision($active) !== 'trigger') {
                [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
            }
            $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString('You may choose new targets for **the copy of Free Bolt**', $json);
            $this->assertStringContainsString('Keep the target', $json);
            $this->assertStringContainsString('**Free Bolt (copy)**', json_encode(MatchMessageBuilder::board($match), JSON_UNESCAPED_UNICODE));
            $this->assertException(fn () => $panel->run($match->id, $ids[$opponent], 'keeptargets'), '');
            [$match, $changed] = $keeps === 1 ? $panel->run($match->id, $player, 'keeptargets') : $panel->run($match->id, $player, 'trig', [], ["p:{$active}"]);
            $this->assertTrue($changed);
            while ($match->game->stack !== []) {
                [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
            }
        }
        $this->assertSame([17, 11], [$match->game->players[$active]->life, $match->game->players[$opponent]->life]);
    }

    public function testAbilitiesThroughThePanel(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        $ids = [self::ALICE, self::BOB];
        $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $active = $match->game->active;
        $player = $ids[$active];
        $opponent = $match->game->opponent($active);

        $match = $this->modifyGame($match, function (Game $game) use ($active, $opponent, &$pyromancer, &$kavu, &$bears): void {
            $pyromancer = $game->addCard($active, ['uuid' => 'pyro', 'name' => 'Prodigal Pyromancer', 'type' => 'Creature — Human Wizard', 'manaCost' => '{2}{R}', 'power' => '1', 'toughness' => '1', 'text' => '{T}: This creature deals 1 damage to any target.'], GameObject::BATTLEFIELD)->id;
            $kavu = $game->addCard($active, ['uuid' => 'kavu', 'name' => 'Flametongue Kavu', 'type' => 'Creature — Kavu', 'manaCost' => '{3}{R}', 'power' => '4', 'toughness' => '2', 'text' => 'When this creature enters, it deals 4 damage to target creature.'], GameObject::HAND)->id;
            foreach (range(1, 4) as $n) {
                $game->addCard($active, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD);
            }
            $bears = $game->addCard($opponent, $this->pocket->deckBuilder->cardData('bears'), GameObject::BATTLEFIELD)->id;
        });

        // An ability with a target: pick it, then its target.
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Use an ability', $json);
        $this->assertStringContainsString('"value":"'.$pyromancer.'.0"', $json);
        $this->assertStringContainsString('Prodigal Pyromancer deals 1 damage to any target.', $json);
        [$match, $changed] = $panel->run($match->id, $player, 'ability', [], ["{$pyromancer}.0"]);
        $this->assertFalse($changed);
        $this->assertStringContainsString("Choose a target for Prodigal Pyromancer's ability", json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE));
        [$match, $changed] = $panel->run($match->id, $player, 'atgt', [], ["p:{$opponent}"]);
        $this->assertTrue($changed);
        $this->assertSame([], $match->choice($player));
        $this->assertStringContainsString("Prodigal Pyromancer's ability", json_encode(MatchMessageBuilder::board($match), JSON_UNESCAPED_UNICODE));
        while ($match->game->stack !== []) {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $this->assertSame(19, $match->game->players[$opponent]->life);

        // A triggered ability's target is picked in the panel of its controller.
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $kavu]);
        while ($match->game->decision($active) !== 'trigger') {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $this->assertStringContainsString('which just triggered', json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString("to choose targets for Flametongue Kavu's ability", json_encode(MatchMessageBuilder::board($match), JSON_UNESCAPED_UNICODE));
        $this->assertException(fn () => $panel->run($match->id, $ids[$opponent], 'trig', [], ["o:{$kavu}"]), 'No ability of yours');
        [$match, $changed] = $panel->run($match->id, $player, 'trig', [], ["o:{$bears}"]);
        $this->assertTrue($changed);
        while ($match->game->stack !== []) {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$bears]->zone);
    }

    /** @dataProvider jovenPanelCases */
    public function testJovenArtifactActivationThroughPersistedPanel(string $case): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        $ids = [self::ALICE, self::BOB];
        $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $active = $match->game->active;
        $player = $ids[$active];
        $opponent = 1 - $active;
        $bytes = str_replace("\r\n", "\n", file_get_contents(__DIR__.'/Fixtures/all-player-artifact-burial-candidates.json'));
        $this->assertSame('5b4683db36f12c404e3b314b1d5d5fa85246c43582d95bd624d5b8917133f20b', hash('sha256', $bytes));
        $entries = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR)['candidates'];
        $card = array_values(array_filter($entries, fn (array $entry) => $entry['card']['uuid'] === '6e88e450-3e9c-575e-96b2-6b0ac6a9434d'))[0]['card'];
        $match = $this->modifyGame($match, function (Game $game) use ($active, $opponent, $card, &$source, &$artifact, &$nonartifact): void {
            $source = $game->addCard($active, $card, GameObject::BATTLEFIELD)->id;
            $game->objects[$source]->sick = false; // UI fixture; paid casting is tested by the engine regression.
            $artifact = $game->addCard($opponent, ['uuid' => 'panel-artifact', 'name' => 'Bottle Gnomes', 'type' => 'Artifact Creature — Gnome', 'manaCost' => '{3}', 'power' => '1', 'toughness' => '3'], GameObject::BATTLEFIELD)->id;
            $game->objects[$artifact]->tapped = true;
            $nonartifact = $game->addCard($opponent, $this->pocket->deckBuilder->cardData('bears'), GameObject::BATTLEFIELD)->id;
            for ($i = 0; $i < 3; $i++) {
                $game->addCard($active, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD);
            }
        });
        $actions = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('"value":"'.$source.'.0"', $actions);
        [$match, $changed] = $panel->run($match->id, $player, 'ability', [], [$source.'.0']);
        $this->assertFalse($changed);
        $match = $this->pocket->matches->find($match->id);
        $targets = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('"value":"o:'.$artifact.'"', $targets);
        $this->assertStringNotContainsString('"value":"o:'.$nonartifact.'"', $targets);
        $this->assertStringNotContainsString('"value":"p:'.$opponent.'"', $targets);
        if (in_array($case, ['tapped source', 'no red', 'stale target'], true)) {
            $match = $this->modifyGame($match, function (Game $game) use ($case, $source, $artifact, $active): void {
                if ($case === 'tapped source') {
                    $game->objects[$source]->tapped = true;
                } elseif ($case === 'stale target') {
                    (new \ReflectionMethod(Game::class, 'moveTo'))->invoke($game, $game->objects[$artifact], GameObject::EXILE);
                } else {
                    foreach ($game->permanents($active) as $o) {
                        if ($o->name() === 'Mountain') {
                            $o->tapped = true;
                        }
                    }
                }
            });
        }
        $chosen = match ($case) {
            'player' => 'p:'.$opponent,
            'nonartifact' => 'o:'.$nonartifact,
            default => 'o:'.$artifact,
        };
        if ($case !== 'success') {
            $before = $match->game->toArray();
            $this->assertException(fn () => $panel->run($match->id, $player, 'atgt', [], [$chosen]), $case === 'success' ? 'Pick the ability' : match ($case) {
                'tapped source' => 'tapped', 'no red' => 'cannot pay', default => 'target'
            });
            $match = $this->pocket->matches->find($match->id);
            $this->assertSame($before, $match->game->toArray());
            $this->assertSame([], $match->choice($player));
            return;
        }
        [$match, $changed] = $panel->run($match->id, $player, 'atgt', [], [$chosen]);
        $this->assertTrue($changed);
        $this->assertSame([], $match->choice($player));
        $this->assertTrue($match->game->objects[$source]->tapped);
        $before = $match->game->toArray();
        $this->assertException(fn () => $panel->run($match->id, $player, 'atgt', [], [$chosen]), $case === 'success' ? 'Pick the ability' : match ($case) {
            'tapped source' => 'tapped', 'no red' => 'cannot pay', default => 'target'
        });
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray(), 'Repeated control cannot pay twice.');
        while ($match->game->stack !== []) {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $match = $this->pocket->matches->find($match->id);
        $this->assertSame($active, $match->game->objects[$artifact]->controller);
        $this->assertFalse($match->game->objects[$artifact]->tapped);
        $this->assertTrue($match->game->hasKeyword($match->game->objects[$artifact], 'haste'));
        $this->assertStringContainsString('Bottle Gnomes', json_encode(MatchMessageBuilder::board($match), JSON_UNESCAPED_UNICODE));
    }

    public static function jovenPanelCases(): array
    {
        return array_map(fn (string $case) => [$case], ['success', 'player', 'nonartifact', 'tapped source', 'no red', 'stale target']);
    }

    public function testRevealedTopCardShowsOnTheBoard(): void
    {
        $match = $this->startMatch();
        $match = $this->modifyGame($match, function (Game $game) use (&$oracle): void {
            $oracle = $game->addCard(0, ['uuid' => 'oracle', 'name' => 'Open Oracle', 'type' => 'Creature — Human Wizard', 'manaCost' => '{1}{G}', 'power' => '1', 'toughness' => '1', 'text' => 'Play with the top card of your library revealed.'], GameObject::BATTLEFIELD);
            $game->addCard(0, ['uuid' => 'giant', 'name' => 'Hill Giant', 'type' => 'Creature — Giant', 'manaCost' => '{3}{R}', 'power' => '3', 'toughness' => '3', 'text' => ''], GameObject::LIBRARY);
        });
        $this->assertSame([], $match->game->objects[$oracle->id]->definition()->unsupported);
        $this->assertStringContainsString('Top of library (revealed): Hill Giant', json_encode(MatchMessageBuilder::board($match), JSON_UNESCAPED_UNICODE));
    }

    public function testARevealedHandShowsOnTheBoard(): void
    {
        $match = $this->startMatch();
        $card = fn (string $name, string $text) => ['uuid' => strtolower($name), 'name' => $name, 'type' => 'Enchantment', 'manaCost' => '{U}', 'text' => $text];
        $board = fn ($match) => json_encode(MatchMessageBuilder::board($match), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Hand (revealed)', $board($match));
        $match = $this->modifyGame($match, function (Game $game) use ($card): void {
            $game->addCard(0, $card('Mindreader', 'Your opponents play with their hands revealed.'), GameObject::BATTLEFIELD);
            $game->addCard(0, $card('Secret', ''), GameObject::HAND);
            $game->addCard(1, $card('Known', ''), GameObject::HAND);
        });
        $this->assertSame(1, substr_count($board($match), 'Hand (revealed)'));
        $this->assertStringContainsString('Known', $board($match));
        $this->assertStringNotContainsString('Secret', $board($match));
    }

    public function testFinishedGamesKeepTheirRecordForReview(): void
    {
        $matches = $this->pocket->matches;
        $this->assertException(fn () => $matches->forReview(self::ALICE), 'not played a game yet');

        $match = $this->startMatch();
        $panel = new PanelActions($matches);
        $panel->run($match->id, self::ALICE, 'keep');
        $panel->run($match->id, self::BOB, 'keep');
        $this->assertSame($match->id, $matches->forReview(self::BOB)->id, 'A live game can be reviewed too.');
        $this->assertStringContainsString('[Result "*"]', $matches->forReview(self::BOB)->transcript());

        $over = $matches->leave(self::BOB);
        $this->assertSame(MatchRecord::OVER, $over->status);
        $this->assertSame([$match->id], array_map(fn (MatchRecord $m) => $m->id, $matches->history(self::ALICE)));
        $this->assertSame([$match->id], array_map(fn (MatchRecord $m) => $m->id, $matches->history(self::BOB)));

        $review = $matches->forReview(self::ALICE);
        $this->assertSame($match->id, $review->id, 'With no live game, the last finished one.');
        $this->assertSame($match->id, $matches->forReview('333', $match->id)->id, 'Anyone can look a game up by its id.');
        $this->assertException(fn () => $matches->forReview(self::ALICE, 'ffff'), 'no game with that id');

        $text = $review->transcript();
        $this->assertStringContainsString('[Match "'.$match->id.'"]', $text);
        $this->assertStringContainsString('[Mode "Casual (friendly)"]', $text);
        $this->assertStringContainsString('[Seat 1 deck "Gruul"]', $text);
        $this->assertStringContainsString('[Result "1-0"]', $text);
        $this->assertStringContainsString('[Termination "Bob concedes"]', $text);
        $this->assertStringContainsString('Bob: resign', $text);

        $message = MatchMessageBuilder::log($review);
        $this->assertSame([["match-{$match->id}.txt", $text]], $message->getFiles());
        $this->assertStringContainsString('1-0 after 1 turn, won by **Alice**', json_encode($message, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString("pocket:m:{$match->id}:log", json_encode(MatchMessageBuilder::board($review), JSON_UNESCAPED_UNICODE));
        $this->assertSame('vs Bob · won · 1 turn · Casual · '.gmdate('M j', $this->now), MatchMessageBuilder::historyLine($review, self::ALICE));
        $this->assertStringStartsWith('vs Alice · lost', MatchMessageBuilder::historyLine($review, self::BOB));

        // A declined challenge never had a game, so it is not in anyone's history.
        $declined = $matches->challenge(self::ALICE, 'Alice', self::BOB, 'Bob');
        $matches->decline($declined->id, self::BOB);
        $this->assertCount(1, $matches->history(self::ALICE));
    }

    public function testMessagesFitDiscord(): void
    {
        $match = $this->pocket->matches->challenge(self::ALICE, 'Alice', self::BOB, 'Bob');
        $challenge = json_encode(MatchMessageBuilder::challenge($match), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('<@'.self::BOB.'>, **Alice** challenges you', $challenge);
        $this->assertStringContainsString('"users":["'.self::BOB.'"]', $challenge, 'Only the opponent is mentioned.');
        $this->assertStringContainsString("pocket:m:{$match->id}:accept", $challenge);

        $match = $this->pocket->matches->accept($match->id, self::BOB, 'Bob');
        // Fill the board to check sizes.
        $match = $this->modifyGame($match, function (Game $game): void {
            foreach ([0, 1] as $seat) {
                foreach (range(1, 20) as $n) {
                    $game->addCard($seat, $this->pocket->deckBuilder->cardData($n % 2 ? 'bears' : 'basic:Forest'), GameObject::BATTLEFIELD);
                }
            }
        });

        $messages = [
            MatchMessageBuilder::board($match, true),
            MatchMessageBuilder::actions($match, self::ALICE),
            MatchMessageBuilder::actions($match, self::BOB, '⚠️ Something.'),
            MatchMessageBuilder::actions($match, '999'),
        ];
        foreach ($messages as $message) {
            $json = json_encode($message, JSON_UNESCAPED_UNICODE);
            preg_match_all('/"custom_id":"([^"]+)"/', $json, $customIds);
            foreach ($customIds[1] as $customId) {
                $this->assertLessThanOrEqual(100, strlen($customId));
            }
            preg_match_all('/"content":"((?:[^"\\\\]|\\\\.)*)"/', $json, $texts);
            $this->assertLessThanOrEqual(4000, array_sum(array_map(fn ($text) => mb_strlen(json_decode('"'.$text.'"')), $texts[1])), 'Components V2 text is limited to 4000 characters.');
        }

        $board = json_encode($messages[0], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Alice vs Bob', $board);
        $this->assertStringContainsString('Opening hands', $board);
        $this->assertStringContainsString('Forest ×10', $board);
        $this->assertStringContainsString('"users":["'.self::ALICE.'","'.self::BOB.'"]', $board, 'The board pings who it waits on.');
        $this->assertStringNotContainsString('Shock', $board, 'Hands stay hidden.');

        $panel = json_encode($messages[1], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Keep this hand', $panel);
        $this->assertStringContainsString("pocket:m:{$match->id}:keep", $panel);
        $this->assertStringContainsString('You are not playing in this game.', json_encode($messages[3], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Changes a saved game directly, for setting up a test.
     *
     * @param MatchRecord $match
     * @param callable    $change
     *
     * @return MatchRecord
     */
    public function testModesAndScryThroughThePanel(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        $ids = [self::ALICE, self::BOB];
        $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $active = $match->game->active;
        $player = $ids[$active];

        $charm = $opt = null;
        $match = $this->modifyGame($match, function (Game $game) use ($active, &$charm, &$opt): void {
            foreach (range(1, 2) as $i) {
                $game->addCard($active, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD);
                $game->addCard($active, $this->pocket->deckBuilder->cardData('basic:Island'), GameObject::BATTLEFIELD);
            }
            $charm = $game->addCard($active, ['uuid' => 'charm', 'name' => 'Fiery Charm', 'type' => 'Instant', 'manaCost' => '{R}', 'text' => "Choose one —\n• Fiery Charm deals 2 damage to target creature.\n• Fiery Charm deals 1 damage to each opponent."], GameObject::HAND)->id;
            $opt = $game->addCard($active, ['uuid' => 'opt', 'name' => 'Opt', 'type' => 'Instant', 'manaCost' => '{U}', 'text' => 'Scry 1. Draw a card.'], GameObject::HAND)->id;
        });

        $panelJson = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Fiery Charm — mode 2', $panelJson);
        $this->assertStringContainsString("\"{$charm}:m1\"", $panelJson);
        $this->assertStringNotContainsString("\"{$charm}:m0\"", $panelJson, 'Nothing for the first mode to target.');

        [$match, $changed] = $panel->run($match->id, $player, 'play', [], ["{$charm}:m1"]);
        $this->assertTrue($changed);
        while ($match->game->stack !== []) {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $this->assertSame(19, $match->game->players[$match->game->opponent($active)]->life);

        [$match] = $panel->run($match->id, $player, 'play', [], ["{$opt}:"]);
        while ($match->game->decision($active) !== 'scry') {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $panelJson = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Scry 1: from the top of your library', $panelJson);
        $top = $match->game->choiceAwaiting()['cards'][0];
        [$match] = $panel->run($match->id, $player, 'away', [], [(string) $top]);
        $this->assertSame($top, $match->game->players[$active]->library[0]);
        $this->assertSame('priority', $match->game->decision($active));
    }

    public function testLookAndModalTriggersThroughThePanel(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        $ids = [self::ALICE, self::BOB];
        $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $active = $match->game->active;
        $player = $ids[$active];

        $impulse = $sprite = null;
        $match = $this->modifyGame($match, function (Game $game) use ($active, &$impulse, &$sprite): void {
            foreach (range(1, 2) as $i) {
                $game->addCard($active, $this->pocket->deckBuilder->cardData('basic:Island'), GameObject::BATTLEFIELD);
                $game->addCard($active, $this->pocket->deckBuilder->cardData('basic:Forest'), GameObject::BATTLEFIELD);
            }
            $game->addCard($game->opponent($active), ['uuid' => 'thopter', 'name' => 'Ornithopter', 'type' => 'Artifact Creature — Thopter', 'manaCost' => '{0}', 'power' => '0', 'toughness' => '2', 'text' => 'Flying'], GameObject::BATTLEFIELD);
            $impulse = $game->addCard($active, ['uuid' => 'impulse', 'name' => 'Impulse', 'type' => 'Instant', 'manaCost' => '{1}{U}', 'text' => 'Look at the top four cards of your library. Put one of them into your hand and the rest on the bottom of your library in any order.'], GameObject::HAND)->id;
            $sprite = $game->addCard($active, ['uuid' => 'sprite', 'name' => 'Mode Sprite', 'type' => 'Creature — Faerie', 'manaCost' => '{1}{G}', 'power' => '2', 'toughness' => '2', 'text' => "When this creature enters, choose one —\n• Draw a card.\n• Destroy target artifact."], GameObject::HAND)->id;
        });

        [$match] = $panel->run($match->id, $player, 'play', [], ["{$impulse}:"]);
        while ($match->game->decision($active) !== 'look') {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $panelJson = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Choose 1 to put into your hand', $panelJson);
        $top = $match->game->choiceAwaiting()['cards'][0];
        [$match] = $panel->run($match->id, $player, 'take', [], [(string) $top]);
        $this->assertContains($top, $match->game->players[$active]->hand);

        while ($match->game->stack !== []) {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        [$match] = $panel->run($match->id, $player, 'play', [], ["{$sprite}:"]);
        while ($match->game->decision($active) !== 'mode') {
            [$match] = $panel->run($match->id, $ids[$match->game->priority], 'pass');
        }
        $this->assertStringContainsString('choose modes for Mode Sprite', MatchMessageBuilder::waiting($match)['text']);
        $panelJson = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Destroy target artifact', $panelJson);
        [$match] = $panel->run($match->id, $player, 'mode', [], ['1']);
        $this->assertSame([], $match->game->choiceAwaiting() ?? []);
    }

    /** @dataProvider optionalLifeOptions */
    public function testOptionalLifeLossPanelPersistsAndRejectsWrongOrRepeatedAnswers(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 5; $n++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Swamp'), GameObject::BATTLEFIELD);
            }
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/artifact-observer-disciple-of-the-vault.json'), true, flags: JSON_THROW_ON_ERROR);
            $game->addCard($seat, $fixture['card'], GameObject::BATTLEFIELD);
            $game->addCard(1 - $seat, ['name' => 'Artifact Route Unit Fixture', 'type' => 'Artifact Creature', 'power' => '2', 'toughness' => '2', 'text' => null], GameObject::BATTLEFIELD);
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/simultaneous-deaths.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['cards']['Damnation']['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('optional_life_loss', $choice['type']);
        $this->assertStringContainsString('choose whether the targeted opponent loses 1 life', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Opponent loses 1 life', $json);
        $this->assertStringContainsString('Decline', $json);
        $this->assertStringContainsString('maylife:'.$choice['id'].':accept', $json);
        $this->assertStringNotContainsString('maylife:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, (string) $choice['id'], $option], [$player, (string) ($choice['id'] + 1), $option], [$player, (string) $choice['id'], 'both']] as [$actor, $choiceId, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'maylife', [$choiceId, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $player, 'maylife', [(string) $choice['id'], $option]);
        $this->assertTrue($changed);
        $this->assertSame($option === 'accept' ? 19 : 20, $match->game->players[1 - $seat]->life);
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'maylife', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    public function testDiabolicTutorPanelRequiresAFindAndKeepsItsNameOffThePublicBoard(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = $selected = null;
        $mana = [];
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source, &$selected, &$mana): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 4; $n++) {
                $mana[] = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Swamp'), GameObject::BATTLEFIELD)->id;
            }
            $selected = $game->addCard($seat, [
                'uuid' => 'private-tutor-find', 'name' => 'Hidden Search Fixture', 'manaCost' => '{1}{G}',
                'type' => 'Creature — Bear', 'power' => '2', 'toughness' => '2', 'text' => null, 'colors' => ['G'],
            ], GameObject::LIBRARY)->id;
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/diabolic-tutor-unrestricted-search.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        foreach ($mana as $id) {
            $this->assertTrue($match->game->objects[$id]->tapped);
        }
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame('look', $match->game->choiceAwaiting()['type']);
        $this->assertFalse($match->game->choiceAwaiting()['may']);
        $this->assertFalse($match->game->choiceAwaiting()['reveal']);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertStringContainsString('Put into your hand', json_encode(MatchMessageBuilder::actions($match, $player), JSON_THROW_ON_ERROR));
        $before = $match->game->toArray();
        $this->assertException(fn () => $panel->run($match->id, $other, 'take', [], [(string) $selected]), 'not looking');
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'take', [], []), 'Choose 1');
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        [$match, $changed] = $panel->run($match->id, $player, 'take', [], [(string) $selected]);
        $this->assertTrue($changed);
        $this->assertSame(GameObject::HAND, $match->game->objects[$selected]->zone);
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$source]->zone);
        $this->assertSame($before['shuffles'] + 1, $match->game->toArray()['shuffles']);
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertStringNotContainsString('Hidden Search Fixture', json_encode(MatchMessageBuilder::board($match), JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('Hidden Search Fixture', json_encode(MatchMessageBuilder::actions($match, $player), JSON_THROW_ON_ERROR));
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'take', [], [(string) $selected]), 'not looking');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testFarseekSearchPanelPersistsSelectionOrFailureToFind(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = $land = null;
        $mana = [];
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source, &$land, &$mana): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 2; $n++) {
                $mana[] = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Forest'), GameObject::BATTLEFIELD)->id;
            }
            $land = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Island'), GameObject::LIBRARY)->id;
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/farseek-subtype-search.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        foreach ($mana as $id) {
            $this->assertTrue($match->game->objects[$id]->tapped);
        }
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame('look', $match->game->choiceAwaiting()['type']);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $before = $match->game->toArray();
        $this->assertException(fn () => $panel->run($match->id, $other, 'take', [], [(string) $land]), 'not looking');
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        [$match, $changed] = $panel->run($match->id, $player, 'take', [], $option === 'accept' ? [(string) $land] : []);
        $this->assertTrue($changed);
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$source]->zone);
        $this->assertSame($before['shuffles'] + 1, $match->game->toArray()['shuffles']);
        if ($option === 'accept') {
            $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$land]->zone);
            $this->assertTrue($match->game->objects[$land]->tapped);
        } else {
            $this->assertEqualsCanonicalizing($before['players'][$seat]['library'], $match->game->players[$seat]->library);
        }
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'take', [], [(string) $land]), 'not looking');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testEvolvingWildsSearchPanelPersistsSelectionOrFailureToFind(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = $land = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source, &$land): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            $land = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Island'), GameObject::LIBRARY)->id;
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/evolving-wilds-search.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$source]->zone);
        [$match] = $panel->run($match->id, $player, 'ability', [], [$source.'.0']);
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$source]->zone);
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame('look', $match->game->choiceAwaiting()['type']);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $before = $match->game->toArray();
        $this->assertException(fn () => $panel->run($match->id, $other, 'take', [], [(string) $land]), 'not looking');
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        [$match, $changed] = $panel->run($match->id, $player, 'take', [], $option === 'accept' ? [(string) $land] : []);
        $this->assertTrue($changed);
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$source]->zone);
        $this->assertSame($before['shuffles'] + 1, $match->game->toArray()['shuffles']);
        if ($option === 'accept') {
            $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$land]->zone);
            $this->assertTrue($match->game->objects[$land]->tapped);
        } else {
            $this->assertEqualsCanonicalizing($before['players'][$seat]['library'], $match->game->players[$seat]->library);
        }
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'take', [], [(string) $land]), 'not looking');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testBurnishedHartPanelPersistsPaidSacrificeAndLandSelection(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = null;
        $castMana = $activationMana = $lands = [];
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source, &$castMana, &$lands): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 3; $n++) {
                $castMana[] = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Forest'), GameObject::BATTLEFIELD)->id;
            }
            foreach (['Island', 'Forest'] as $name) {
                $lands[] = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:'.$name), GameObject::LIBRARY)->id;
            }
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/burnished-hart-land-search.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        foreach ($castMana as $id) {
            $this->assertTrue($match->game->objects[$id]->tapped);
        }
        for ($n = 0; $match->game->stack !== [] && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$source]->zone);
        $before = $match->game->toArray();
        $this->assertException(fn () => $panel->run($match->id, $player, 'ability', [], [$source.'.0']), 'cannot activate');
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$activationMana): void {
            for ($n = 0; $n < 3; $n++) {
                $activationMana[] = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Forest'), GameObject::BATTLEFIELD)->id;
            }
        });
        [$match] = $panel->run($match->id, $player, 'ability', [], [$source.'.0']);
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$source]->zone);
        foreach ($activationMana as $id) {
            $this->assertTrue($match->game->objects[$id]->tapped);
        }
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame('look', $match->game->choiceAwaiting()['type']);
        $this->assertSame(2, $match->game->choiceAwaiting()['take']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('choose up to 2 cards', $json);
        $this->assertStringContainsString('battlefield tapped', $json);
        $this->assertStringContainsString('Take none', $json);
        $this->assertStringContainsString('"max_values":2', $json);
        $this->assertStringNotContainsString('Take none', json_encode(MatchMessageBuilder::actions($match, $other), JSON_THROW_ON_ERROR));
        $before = $match->game->toArray();
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $other, 'take', [], [(string) $lands[0]]), 'not looking');
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        [$match, $changed] = $panel->run($match->id, $player, 'take', [], $option === 'accept' ? array_map('strval', $lands) : []);
        $this->assertTrue($changed);
        foreach ($lands as $id) {
            $this->assertSame($option === 'accept' ? GameObject::BATTLEFIELD : GameObject::LIBRARY, $match->game->objects[$id]->zone);
            if ($option === 'accept') {
                $this->assertTrue($match->game->objects[$id]->tapped);
            }
        }
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($before['shuffles'] + 1, $match->game->toArray()['shuffles']);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'take', [], [(string) $lands[0]]), 'not looking');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testHarrowPanelPersistsLandCostAndUntappedSelection(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = null;
        $castMana = $lands = [];
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source, &$castMana, &$lands): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 3; $n++) {
                $castMana[] = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Forest'), GameObject::BATTLEFIELD)->id;
            }
            foreach (['Island', 'Forest'] as $name) {
                $lands[] = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:'.$name), GameObject::LIBRARY)->id;
            }
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/harrow-land-cost-search.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        foreach ($castMana as $id) {
            $this->assertSame($match->game->objects[$id]->zone === GameObject::BATTLEFIELD, $match->game->objects[$id]->tapped);
        }
        $this->assertSame(GameObject::STACK, $match->game->objects[$source]->zone);
        $this->assertCount(1, array_filter($castMana, fn (int $id) => $match->game->objects[$id]->zone === GameObject::GRAVEYARD));
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame('look', $match->game->choiceAwaiting()['type']);
        $this->assertSame(2, $match->game->choiceAwaiting()['take']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('choose up to 2 cards', $json);
        $this->assertStringContainsString('battlefield', $json);
        $this->assertStringNotContainsString('battlefield tapped', $json);
        $this->assertStringContainsString('Take none', $json);
        $this->assertStringContainsString('"max_values":2', $json);
        $this->assertStringNotContainsString('Take none', json_encode(MatchMessageBuilder::actions($match, $other), JSON_THROW_ON_ERROR));
        $before = $match->game->toArray();
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $other, 'take', [], [(string) $lands[0]]), 'not looking');
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        [$match, $changed] = $panel->run($match->id, $player, 'take', [], $option === 'accept' ? array_map('strval', $lands) : []);
        $this->assertTrue($changed);
        foreach ($lands as $id) {
            $this->assertSame($option === 'accept' ? GameObject::BATTLEFIELD : GameObject::LIBRARY, $match->game->objects[$id]->zone);
            if ($option === 'accept') {
                $this->assertFalse($match->game->objects[$id]->tapped);
            }
        }
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($before['shuffles'] + 1, $match->game->toArray()['shuffles']);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'take', [], [(string) $lands[0]]), 'not looking');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testCultivatePanelPersistsBothSelectionsOrFailureToFind(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = $land = $second = null;
        $mana = [];
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source, &$land, &$second, &$mana): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 3; $n++) {
                $mana[] = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Forest'), GameObject::BATTLEFIELD)->id;
            }
            $land = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Island'), GameObject::LIBRARY)->id;
            $second = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Forest'), GameObject::LIBRARY)->id;
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/cultivate-split-search.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        foreach ($mana as $id) {
            $this->assertTrue($match->game->objects[$id]->tapped);
        }
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame('look', $match->game->choiceAwaiting()['type']);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertStringContainsString('find up to two basic lands', json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE));
        $before = $match->game->toArray();
        $this->assertException(fn () => $panel->run($match->id, $other, 'take', [], [(string) $land]), 'not looking');
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        [$match, $changed] = $panel->run($match->id, $player, 'take', [], $option === 'accept' ? [(string) $land, (string) $second] : []);
        $this->assertTrue($changed);
        if ($option === 'accept') {
            $this->assertSame('split', $match->game->choiceAwaiting()['rest']);
            $this->assertSame($before['shuffles'], $match->game->toArray()['shuffles']);
            $this->assertStringContainsString('two revealed lands', json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE));
            $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
            $this->assertException(fn () => $panel->run($match->id, $other, 'take', [], [(string) $land]), 'not looking');
            [$match] = $panel->run($match->id, $player, 'take', [], [(string) $land]);
            $this->assertSame(GameObject::HAND, $match->game->objects[$second]->zone);
        }
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$source]->zone);
        $this->assertSame($before['shuffles'] + 1, $match->game->toArray()['shuffles']);
        if ($option === 'accept') {
            $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$land]->zone);
            $this->assertTrue($match->game->objects[$land]->tapped);
        } else {
            $this->assertEqualsCanonicalizing($before['players'][$seat]['library'], $match->game->players[$seat]->library);
        }
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'take', [], [(string) $land]), 'not looking');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testRampantGrowthSearchPanelPersistsSelectionOrFailureToFind(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = $land = null;
        $mana = [];
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source, &$land, &$mana): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 2; $n++) {
                $mana[] = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Forest'), GameObject::BATTLEFIELD)->id;
            }
            $land = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Island'), GameObject::LIBRARY)->id;
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/rampant-growth-basic-search.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        foreach ($mana as $id) {
            $this->assertTrue($match->game->objects[$id]->tapped);
        }
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame('look', $match->game->choiceAwaiting()['type']);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $before = $match->game->toArray();
        $this->assertException(fn () => $panel->run($match->id, $other, 'take', [], [(string) $land]), 'not looking');
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        [$match, $changed] = $panel->run($match->id, $player, 'take', [], $option === 'accept' ? [(string) $land] : []);
        $this->assertTrue($changed);
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$source]->zone);
        $this->assertSame($before['shuffles'] + 1, $match->game->toArray()['shuffles']);
        if ($option === 'accept') {
            $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$land]->zone);
            $this->assertTrue($match->game->objects[$land]->tapped);
        } else {
            $this->assertEqualsCanonicalizing($before['players'][$seat]['library'], $match->game->players[$seat]->library);
        }
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'take', [], [(string) $land]), 'not looking');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testOptionalDeathSearchPanelPersistsBothDecisions(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = $land = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source, &$land): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 2; $n++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Forest'), GameObject::BATTLEFIELD);
            }
            $land = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Island'), GameObject::LIBRARY)->id;
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/viridian-emissary-optional-search.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        for ($n = 0; $match->game->stack !== [] && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$source]->zone);
        $this->assertNull($match->game->choiceAwaiting());
        $shock = $mountain = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$shock, &$mountain): void {
            $mountain = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD)->id;
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/viridian-death-search-shock.json'), true, flags: JSON_THROW_ON_ERROR);
            $shock = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $shock]);
        [$match] = $panel->run($match->id, $player, 'tgt', [], ['o:'.$source]);
        $this->assertTrue($match->game->objects[$mountain]->tapped);
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$source]->zone);
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('optional_basic_land_search', $choice['type']);
        $this->assertStringContainsString('choose whether to search for a basic land', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Search library', $json);
        $this->assertStringContainsString('Decline search', $json);
        $this->assertStringContainsString('decline without searching or shuffling', $json);
        $this->assertStringContainsString('maysearch:'.$choice['id'].':accept', $json);
        $this->assertStringNotContainsString('maysearch:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, (string) $choice['id'], $option], [$player, (string) ($choice['id'] + 1), $option], [$player, (string) $choice['id'], 'both']] as [$actor, $choiceId, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'maysearch', [$choiceId, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $player, 'maysearch', [(string) $choice['id'], $option]);
        $this->assertTrue($changed);
        if ($option === 'accept') {
            $this->assertSame('look', $match->game->choiceAwaiting()['type']);
            $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
            [$match] = $panel->run($match->id, $player, 'take', [], [(string) $land]);
            $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$land]->zone);
            $this->assertTrue($match->game->objects[$land]->tapped);
        } else {
            $this->assertSame($before['players'][$seat]['library'], $match->game->players[$seat]->library);
        }
        $this->assertSame($before['shuffles'] + ($option === 'accept' ? 1 : 0), $match->game->toArray()['shuffles']);
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'maysearch', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testOptionalEntrySearchPanelPersistsBothDecisions(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = $land = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source, &$land): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 4; $n++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Plains'), GameObject::BATTLEFIELD);
            }
            $land = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Island'), GameObject::LIBRARY)->id;
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/solemn-simulacrum-optional-draw.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('optional_basic_land_search', $choice['type']);
        $this->assertStringContainsString('choose whether to search for a basic land', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Search library', $json);
        $this->assertStringContainsString('Decline search', $json);
        $this->assertStringContainsString('decline without searching or shuffling', $json);
        $this->assertStringContainsString('maysearch:'.$choice['id'].':accept', $json);
        $this->assertStringNotContainsString('maysearch:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, (string) $choice['id'], $option], [$player, (string) ($choice['id'] + 1), $option], [$player, (string) $choice['id'], 'both']] as [$actor, $choiceId, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'maysearch', [$choiceId, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $player, 'maysearch', [(string) $choice['id'], $option]);
        $this->assertTrue($changed);
        if ($option === 'accept') {
            $this->assertSame('look', $match->game->choiceAwaiting()['type']);
            $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
            [$match] = $panel->run($match->id, $player, 'take', [], [(string) $land]);
            $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$land]->zone);
            $this->assertTrue($match->game->objects[$land]->tapped);
        } else {
            $this->assertSame($before['players'][$seat]['library'], $match->game->players[$seat]->library);
        }
        $this->assertSame($before['shuffles'] + ($option === 'accept' ? 1 : 0), $match->game->toArray()['shuffles']);
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'maysearch', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testOptionalDeathDrawPanelPersistsAndRejectsWrongOrRepeatedAnswers(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = $smelt = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source, &$smelt): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 4; $n++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Plains'), GameObject::BATTLEFIELD);
            }
            $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD);
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/solemn-simulacrum-optional-draw.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/artifact-burial-smelt.json'), true, flags: JSON_THROW_ON_ERROR);
            $smelt = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        for ($n = 0; $match->game->stack !== [] && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$source]->zone);
        [$match] = $panel->run($match->id, $player, 'maysearch', [(string) $match->game->choiceAwaiting()['id'], 'decline']);
        // Target selection uses the same persisted public panel actions as ordinary matches.
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $smelt]);
        [$match] = $panel->run($match->id, $player, 'tgt', [], ['o:'.$source]);
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('optional_death_draw', $choice['type']);
        $this->assertStringContainsString('choose whether to draw a card', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Draw a card', $json);
        $this->assertStringContainsString('This does not target a player', $json);
        $this->assertStringContainsString('Decline', $json);
        $this->assertStringContainsString('maydraw:'.$choice['id'].':accept', $json);
        $this->assertStringNotContainsString('maydraw:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, (string) $choice['id'], $option], [$player, (string) ($choice['id'] + 1), $option], [$player, (string) $choice['id'], 'both']] as [$actor, $choiceId, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'maydraw', [$choiceId, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $player, 'maydraw', [(string) $choice['id'], $option]);
        $this->assertTrue($changed);
        $this->assertCount(count($before['players'][$seat]['hand']) + ($option === 'accept' ? 1 : 0), $match->game->players[$seat]->hand);
        $this->assertSame($before['players'][1 - $seat]['hand'], $match->game->players[1 - $seat]->hand);
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'maydraw', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testOptionalLifeGainPanelPersistsAndRejectsWrongOrRepeatedAnswers(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 5; $n++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Swamp'), GameObject::BATTLEFIELD);
            }
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/all-player-artifact-burial-candidates.json'), true, flags: JSON_THROW_ON_ERROR);
            $entry = array_values(array_filter($fixture['candidates'], fn (array $entry) => $entry['card']['name'] === 'Fangren Marauder'))[0];
            $game->addCard($seat, $entry['card'], GameObject::BATTLEFIELD);
            $game->addCard(1 - $seat, ['name' => 'Artifact Route Unit Fixture', 'type' => 'Artifact Creature', 'power' => '2', 'toughness' => '2', 'text' => null], GameObject::BATTLEFIELD);
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/simultaneous-deaths.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['cards']['Damnation']['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('optional_life_gain', $choice['type']);
        $this->assertStringContainsString('choose whether to gain 5 life', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Gain 5 life', $json);
        $this->assertStringContainsString('This does not target a player.', $json);
        $this->assertStringContainsString('Decline', $json);
        $this->assertStringContainsString('maygain:'.$choice['id'].':accept', $json);
        $this->assertStringNotContainsString('maygain:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, (string) $choice['id'], $option], [$player, (string) ($choice['id'] + 1), $option], [$player, (string) $choice['id'], 'both']] as [$actor, $choiceId, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'maygain', [$choiceId, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $player, 'maygain', [(string) $choice['id'], $option]);
        $this->assertTrue($changed);
        $this->assertSame($option === 'accept' ? 25 : 20, $match->game->players[$seat]->life);
        $this->assertSame(20, $match->game->players[1 - $seat]->life);
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'maygain', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testKhalniQuestPanelPersistsNamedCounterAndSacrificeSearch(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = $land = $find = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source, &$land, &$find): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 2; $n++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Forest'), GameObject::BATTLEFIELD);
            }
            $land = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Forest'), GameObject::HAND)->id;
            $find = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Island'), GameObject::LIBRARY)->id;
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/khalni-expedition-quest-search.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        for ($n = 0; $match->game->stack !== [] && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $land]);
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('quest', $choice['counterKind']);
        $this->assertStringContainsString('choose whether to put a quest counter', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Put a quest counter', $json);
        $this->assertStringContainsString('this permanent', $json);
        $this->assertStringNotContainsString('Put a +1/+1 counter', $json);
        $this->assertStringNotContainsString('maycounter:', json_encode(MatchMessageBuilder::actions($match, $other), JSON_THROW_ON_ERROR));
        $before = $match->game->toArray();
        $this->assertException(fn () => $panel->run($match->id, $other, 'maycounter', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        [$match] = $panel->run($match->id, $player, 'maycounter', [(string) $choice['id'], $option]);
        $this->assertSame($option === 'accept' ? 1 : 0, $match->game->objects[$source]->counter('quest'));
        $this->assertSame(0, $match->game->objects[$source]->counter('+1/+1'));
        $this->assertException(fn () => $panel->run($match->id, $player, 'maycounter', [(string) $choice['id'], $option]), 'no longer available');
        $before = $match->game->toArray();
        $this->assertException(fn () => $panel->run($match->id, $player, 'ability', [], [$source.'.0']), 'cannot activate');
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        // Counter setup isolates persisted activation/search routing; game tests earn all three through land plays.
        $match = $this->modifyGame($match, function (Game $game) use ($source): void {
            $object = $game->objects[$source];
            $object->addCounters('quest', 3 - $object->counter('quest'));
        });
        [$match] = $panel->run($match->id, $player, 'ability', [], [$source.'.0']);
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$source]->zone);
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame('look', $match->game->choiceAwaiting()['type']);
        [$match] = $panel->run($match->id, $player, 'take', [], [(string) $find]);
        $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$find]->zone);
        $this->assertTrue($match->game->objects[$find]->tapped);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testOptionalSourceCounterPanelPersistsAndRejectsWrongOrRepeatedAnswers(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = $permanent = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source, &$permanent): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 4; $n++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD);
            }
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/all-player-artifact-burial-candidates.json'), true, flags: JSON_THROW_ON_ERROR);
            $entry = array_values(array_filter($fixture['candidates'], fn (array $entry) => $entry['card']['name'] === 'Moriok Rigger'))[0];
            $permanent = $game->addCard($seat, $entry['card'], GameObject::BATTLEFIELD)->id;
            $game->addCard(1 - $seat, ['name' => 'Artifact Route Unit Fixture', 'type' => 'Artifact Creature', 'power' => '2', 'toughness' => '2', 'text' => null], GameObject::BATTLEFIELD);
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/artifact-burial-shatterstorm.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('optional_source_counter', $choice['type']);
        $this->assertStringContainsString('choose whether to put a +1/+1 counter', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Put a +1/+1 counter', $json);
        $this->assertStringContainsString('this does not target.', $json);
        $this->assertStringContainsString('Decline', $json);
        $this->assertStringContainsString('maycounter:'.$choice['id'].':accept', $json);
        $this->assertStringNotContainsString('maycounter:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, (string) $choice['id'], $option], [$player, (string) ($choice['id'] + 1), $option], [$player, (string) $choice['id'], 'both']] as [$actor, $choiceId, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'maycounter', [$choiceId, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $player, 'maycounter', [(string) $choice['id'], $option]);
        $this->assertTrue($changed);
        $this->assertSame($option === 'accept' ? 1 : 0, $match->game->objects[$permanent]->counter('+1/+1'));
        $this->assertSame(20, $match->game->players[$seat]->life);
        $this->assertSame(20, $match->game->players[1 - $seat]->life);
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'maycounter', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testOptionalSourceUntapPanelPersistsAndRejectsWrongOrRepeatedAnswers(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $permanent = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$permanent): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/all-player-artifact-burial-candidates.json'), true, flags: JSON_THROW_ON_ERROR);
            $entry = array_values(array_filter($fixture['candidates'], fn (array $entry) => $entry['card']['name'] === 'Summoning Station'))[0];
            $permanent = $game->addCard($seat, $entry['card'], GameObject::BATTLEFIELD)->id;
            $game->objects[$permanent]->tapped = true;
            $artifact = $game->addCard(1 - $seat, ['name' => 'Untap Route Unit Fixture', 'type' => 'Artifact', 'text' => null], GameObject::BATTLEFIELD);
            (new \ReflectionMethod(Game::class, 'moveTo'))->invoke($game, $artifact, GameObject::GRAVEYARD);
            (new \ReflectionMethod(Game::class, 'settle'))->invoke($game);
        });
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('optional_source_untap', $choice['type']);
        $this->assertStringContainsString('choose whether to untap', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Untap', $json);
        $this->assertStringContainsString('this does not target.', $json);
        $this->assertStringContainsString('Decline', $json);
        $this->assertStringContainsString('mayuntap:'.$choice['id'].':accept', $json);
        $this->assertStringNotContainsString('mayuntap:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, (string) $choice['id'], $option], [$player, (string) ($choice['id'] + 1), $option], [$player, (string) $choice['id'], 'both']] as [$actor, $choiceId, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'mayuntap', [$choiceId, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $player, 'mayuntap', [(string) $choice['id'], $option]);
        $this->assertTrue($changed);
        $this->assertSame($option === 'decline', $match->game->objects[$permanent]->tapped);
        $this->assertSame(20, $match->game->players[$seat]->life);
        $this->assertSame(20, $match->game->players[1 - $seat]->life);
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'mayuntap', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider redGoblinOptions */
    public function testOptionalRedGoblinPanelPersistsPaymentAndRejectsInvalidAnswers(string $option, bool $payable): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $land = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, $payable, &$land): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/all-player-artifact-burial-candidates.json'), true, flags: JSON_THROW_ON_ERROR);
            $entry = array_values(array_filter($fixture['candidates'], fn (array $entry) => $entry['card']['name'] === 'Krenko, Baron of Tin Street'))[0];
            $game->addCard($seat, $entry['card'], GameObject::BATTLEFIELD);
            if ($payable) {
                $land = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD)->id;
            }
            $artifact = $game->addCard(1 - $seat, ['name' => 'Goblin Route Unit Fixture', 'type' => 'Artifact', 'text' => null], GameObject::BATTLEFIELD);
            (new \ReflectionMethod(Game::class, 'moveTo'))->invoke($game, $artifact, GameObject::GRAVEYARD);
            (new \ReflectionMethod(Game::class, 'settle'))->invoke($game);
        });
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('optional_red_goblin', $choice['type']);
        $this->assertStringContainsString('choose whether to pay {R}', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Pay {R}: create a Goblin', $json);
        $this->assertStringContainsString('haste until end of turn.', $json);
        $this->assertStringContainsString('Decline', $json);
        $this->assertSame(! $payable, $this->sacrificeComponent($match, $player, 'maygoblin:'.$choice['id'].':accept')['disabled']);
        $this->assertStringNotContainsString('maygoblin:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, (string) $choice['id'], $option], [$player, (string) ($choice['id'] + 1), $option], [$player, (string) $choice['id'], 'both']] as [$actor, $choiceId, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'maygoblin', [$choiceId, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        if (! $payable) {
            $this->assertException(fn () => $panel->run($match->id, $player, 'maygoblin', [(string) $choice['id'], 'accept']), 'cannot pay');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $player, 'maygoblin', [(string) $choice['id'], $option]);
        $this->assertTrue($changed);
        $tokens = array_filter($match->game->objects, fn (GameObject $object) => $object->zone === GameObject::BATTLEFIELD && $object->definition()->isToken());
        $this->assertCount($option === 'accept' ? 1 : 0, $tokens);
        if ($option === 'accept') {
            $token = array_values($tokens)[0];
            $this->assertSame($seat, $token->controller);
            $this->assertSame(['R'], $token->definition()->colors);
            $this->assertSame(['Goblin'], $token->definition()->subtypes);
            $this->assertTrue($match->game->hasKeyword($token, 'haste'));
        }
        if ($land !== null) {
            $this->assertSame($option === 'accept', $match->game->objects[$land]->tapped);
        }
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'maygoblin', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider recoverOptions */
    public function testRecoverPanelPersistsExactOptionalPayment(string $option, bool $payable): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $harvest = null;
        $mana = [];
        $match = $this->modifyGame($match, function (Game $game) use ($seat, $payable, &$harvest, &$mana): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/recover-damage-ordering.json'), true, flags: JSON_THROW_ON_ERROR);
            $card = array_values(array_filter($fixture['cards'], fn (array $card) => $card['name'] === 'Grim Harvest'))[0];
            $harvest = $game->addCard($seat, $card, GameObject::GRAVEYARD)->id;
            if ($payable) {
                for ($n = 0; $n < 3; $n++) {
                    $mana[] = $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Swamp'), GameObject::BATTLEFIELD)->id;
                }
            }
            // Existing engine primitive isolates the persisted action path.
            $creature = $game->addCard($seat, ['name' => 'Panel death boundary', 'type' => 'Creature', 'power' => '1', 'toughness' => '1'], GameObject::BATTLEFIELD);
            (new \ReflectionMethod(Game::class, 'moveTo'))->invoke($game, $creature, GameObject::GRAVEYARD);
            (new \ReflectionMethod(Game::class, 'settle'))->invoke($game);
        });
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('optional_recover', $choice['type']);
        $this->assertStringContainsString('pay recover {2}{B}', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player));
        $this->assertStringContainsString('Pay recover {2}{B}', $json);
        $this->assertStringContainsString('Decline: exile original card', $json);
        $this->assertSame(! $payable, $this->sacrificeComponent($match, $player, 'recover:'.$choice['id'].':accept')['disabled']);
        $this->assertStringNotContainsString('recover:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, (string) $choice['id'], $option], [$player, (string) ($choice['id'] + 1), $option], [$player, (string) $choice['id'], 'both']] as [$actor, $choiceId, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'recover', [$choiceId, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        if (! $payable) {
            $this->assertException(fn () => $panel->run($match->id, $player, 'recover', [(string) $choice['id'], 'accept']), 'cannot pay');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $player, 'recover', [(string) $choice['id'], $option]);
        $this->assertTrue($changed);
        $this->assertSame($option === 'accept' ? GameObject::HAND : GameObject::EXILE, $match->game->objects[$harvest]->zone);
        foreach ($mana as $id) {
            $this->assertSame($option === 'accept', $match->game->objects[$id]->tapped);
        }
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'recover', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testGarzaHalfLifeRecoverPanelPersistsExactOptionalPayment(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $assassin = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$assassin): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/garza-assassin-recover.json'), true, flags: JSON_THROW_ON_ERROR);
            $card = array_values(array_filter($fixture['cards'], fn (array $card) => $card['name'] === "Garza's Assassin"))[0];
            $assassin = $game->addCard($seat, $card, GameObject::GRAVEYARD)->id;
            $game->players[$seat]->life = 19;
            // Panel isolation only: the separate gameplay regression pays both creature casts and sacrifice.
            $creature = $game->addCard($seat, ['name' => 'Panel death boundary', 'type' => 'Creature', 'power' => '1', 'toughness' => '1'], GameObject::BATTLEFIELD);
            (new \ReflectionMethod(Game::class, 'moveTo'))->invoke($game, $creature, GameObject::GRAVEYARD);
            (new \ReflectionMethod(Game::class, 'settle'))->invoke($game);
        });
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('optional_recover', $choice['type']);
        $this->assertStringContainsString('pay recover half your life, rounded up', MatchMessageBuilder::waiting($match)['text']);
        $this->assertStringContainsString('Pay recover half your life, rounded up', json_encode(MatchMessageBuilder::actions($match, $player)));
        $this->assertFalse($this->sacrificeComponent($match, $player, 'recover:'.$choice['id'].':accept')['disabled']);
        $this->assertStringNotContainsString('recover:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, $choice['id'], $option], [$player, $choice['id'] + 1, $option], [$player, $choice['id'], 'both']] as [$actor, $id, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'recover', [(string) $id, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $player, 'recover', [(string) $choice['id'], $option]);
        $this->assertTrue($changed);
        $this->assertSame($option === 'accept' ? 9 : 19, $match->game->players[$seat]->life);
        $this->assertSame($option === 'accept' ? GameObject::HAND : GameObject::EXILE, $match->game->objects[$assassin]->zone);
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'recover', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider optionalLifeOptions */
    public function testMadnessPanelPersistsSelectionAndRejectsStaleActions(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $cardId = $target = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$cardId, &$target): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/madness-trigger-ordering.json'), true, flags: JSON_THROW_ON_ERROR);
            $card = array_values(array_filter($fixture['cards'], fn (array $card) => $card['name'] === 'Murderous Compulsion'))[0];
            $cardId = $game->addCard($seat, $card, GameObject::HAND)->id;
            for ($n = 0; $n < 2; $n++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Swamp'), GameObject::BATTLEFIELD);
            }
            $object = $game->addCard(1 - $seat, ['name' => 'Panel target boundary', 'type' => 'Creature', 'power' => '2', 'toughness' => '2'], GameObject::BATTLEFIELD);
            $object->tapped = true;
            $target = $object->id;
            // Isolate persisted interaction; the separate engine test pays the discard spell.
            (new \ReflectionMethod(Game::class, 'discardCards'))->invoke($game, $seat, [$cardId]);
            (new \ReflectionMethod(Game::class, 'settle'))->invoke($game);
        });
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('optional_madness', $choice['type']);
        $this->assertStringContainsString('with Madness', MatchMessageBuilder::waiting($match)['text']);
        $this->assertFalse($this->sacrificeComponent($match, $player, 'madness:'.$choice['id'].':accept')['disabled']);
        $before = $match->game->toArray();
        foreach ([[$other, $choice['id'], 'decline'], [$player, $choice['id'] + 1, 'accept']] as [$actor, $id, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'madness', [(string) $id, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $player, 'madness', [(string) $choice['id'], $option]);
        if ($option === 'accept') {
            $this->assertFalse($changed, 'Target selection is staged before the engine action.');
            $this->assertStringContainsString(':tgt', json_encode(MatchMessageBuilder::actions($match, $player)));
            [$match, $changed] = $panel->run($match->id, $player, 'tgt', [], ['o:'.$target]);
        }
        $this->assertTrue($changed);
        $this->assertSame($option === 'accept' ? GameObject::STACK : GameObject::GRAVEYARD, $match->game->objects[$cardId]->zone);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'madness', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    public static function recoverOptions(): array
    {
        return [['accept', true], ['decline', true], ['decline', false]];
    }

    public static function redGoblinOptions(): array
    {
        return [['accept', true], ['decline', true], ['decline', false]];
    }

    public static function optionalLifeOptions(): array
    {
        return [['accept'], ['decline']];
    }

    /** @dataProvider fabricateOptions */
    public function testFabricatePanelPersistsAndRejectsWrongOrRepeatedAnswers(string $option): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $source = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$source): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($n = 0; $n < 6; $n++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Swamp'), GameObject::BATTLEFIELD);
            }
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/artifact-observer-marionette-master.json'), true, flags: JSON_THROW_ON_ERROR);
            $source = $game->addCard($seat, $fixture['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $source]);
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('fabricate', $choice['type']);
        $this->assertStringContainsString('choose counters or Servos', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Put 3 +1/+1 counters', $json);
        $this->assertStringContainsString('Create 3 Servos', $json);
        $this->assertStringContainsString('fabricate:'.$choice['id'].':servos', $json);
        $this->assertStringNotContainsString('fabricate:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, (string) $choice['id'], $option], [$player, (string) ($choice['id'] + 1), $option], [$player, (string) $choice['id'], 'both']] as [$actor, $choiceId, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'fabricate', [$choiceId, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $player, 'fabricate', [(string) $choice['id'], $option]);
        $this->assertTrue($changed);
        $this->assertSame($option === 'counters' ? 3 : 0, $match->game->objects[$source]->counter('+1/+1'));
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'fabricate', [(string) $choice['id'], $option]), 'no longer available');
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
    }

    /** @dataProvider copyAnswers */
    public function testCopyPanelPagesPersistsAndRejectsWrongOrRepeatedAnswers(bool $copies): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $clone = null;
        $bears = [];
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$clone, &$bears): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Island'), GameObject::BATTLEFIELD);
            for ($n = 0; $n < 26; $n++) {
                $bears[] = $game->addCard(1 - $seat, ['uuid' => "panel-bear-{$n}", 'name' => "Panel Bear {$n}", 'type' => 'Creature — Bear', 'power' => '2', 'toughness' => '2'], GameObject::BATTLEFIELD)->id;
            }
            $clone = $game->addCard($seat, ['uuid' => 'panel-clone', 'name' => 'Panel Clone', 'type' => 'Creature — Shapeshifter', 'manaCost' => '{U}', 'power' => '0', 'toughness' => '0',
                'text' => 'You may have Panel Clone enter as a copy of any creature on the battlefield.'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $clone]);
        for ($n = 0; $match->game->choiceAwaiting() === null && $n < 8; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('pick', $choice['type']);
        $this->assertStringContainsString('Panel Clone', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player));
        $this->assertStringContainsString('Panel Bear 0', $json);
        $this->assertStringNotContainsString('Panel Bear 25', $json);
        $this->assertStringContainsString('Choose none', $json);
        $this->assertStringNotContainsString('pick', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, $choice['id'], $bears[25]], [$player, $choice['id'] + 1, $bears[25]], [$player, $choice['id'], $clone]] as [$actor, $choiceId, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'pick', [(string) $choiceId], [(string) $answer]), $answer === $clone ? 'Choose one of what is offered' : 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match] = $panel->run($match->id, $player, 'pickpage', [(string) $choice['id'], '1']);
        $this->assertStringContainsString('Panel Bear 25', json_encode(MatchMessageBuilder::actions($match, $player)));
        [$match, $changed] = $copies
            ? $panel->run($match->id, $player, 'pick', [(string) $choice['id']], [(string) $bears[25]])
            : $panel->run($match->id, $player, 'picknone', [(string) $choice['id']]);
        $this->assertTrue($changed);
        $this->assertNull($match->game->choiceAwaiting());
        $this->assertSame($copies ? GameObject::BATTLEFIELD : GameObject::GRAVEYARD, $match->game->objects[$clone]->zone);
        $this->assertSame($copies ? 'Panel Bear 25' : 'Panel Clone', $match->game->objects[$clone]->definition()->name);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'picknone', [(string) $choice['id']]), 'no longer available');
    }

    public static function copyAnswers(): array
    {
        return ['a creature' => [true], 'none' => [false]];
    }

    public static function fabricateOptions(): array
    {
        return [['counters'], ['servos']];
    }

    public function testDamageOrderingPanelPersistsAndRejectsInvalidAndRepeatedAnswers(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $quest = $bolt = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$quest, &$bolt): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            $cards = json_decode(file_get_contents(__DIR__.'/Fixtures/quest-pure-flame.json'), true, flags: JSON_THROW_ON_ERROR)['cards'];
            foreach ($cards as $card) {
                if ($card['name'] === 'Quest for Pure Flame') {
                    $quest = $game->addCard($seat, $card, GameObject::HAND)->id;
                } elseif ($card['name'] === 'Lightning Bolt') {
                    $bolt = $game->addCard($seat, $card, GameObject::HAND)->id;
                }
            }
            for ($n = 0; $n < 2; $n++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD);
            }
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $quest]);
        for ($n = 0; $n < 2; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $match = $this->modifyGame($match, function (Game $game) use ($quest): void {
            $game->objects[$quest]->addCounters('quest', 4); // Activation/UI isolation; earning is tested separately.
        });
        [$match] = $panel->run($match->id, $player, 'ability', [], [$quest.'.0']);
        for ($n = 0; $n < 2; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $match = $this->modifyGame($match, function (Game $game) use ($seat, $bolt): void {
            $game->prevent['p:'.(1 - $seat)] = 2;
            $game->cast($seat, $bolt, 0, ['p:'.(1 - $seat)]);
        });
        for ($n = 0; $n < 2; $n++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('damage_order', $choice['type']);
        $this->assertSame(1 - $seat, $choice['seat']);
        $json = json_encode(MatchMessageBuilder::actions($match, $other));
        $this->assertStringContainsString('damageorder:'.$choice['id'], $json);
        $this->assertStringContainsString('Double the damage', $json);
        $this->assertStringContainsString('Use the damage prevention shield', $json);
        $this->assertStringNotContainsString('damageorder:', json_encode(MatchMessageBuilder::actions($match, $player)));
        $before = $this->pocket->matches->find($match->id)->game->toArray();
        foreach ([[$player, $choice['id'], 'prevent'], [$other, $choice['id'] + 1, 'prevent'], [$other, $choice['id'], 'unknown']] as [$actor, $id, $option]) {
            $this->assertException(fn () => $panel->run($match->id, $actor, 'damageorder', [(string) $id], [$option]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        [$match, $changed] = $panel->run($match->id, $other, 'damageorder', [(string) $choice['id']], ['prevent']);
        $this->assertTrue($changed);
        $this->assertSame(18, $match->game->players[1 - $seat]->life);
        $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$bolt]->zone);
        $this->assertNull($match->game->choiceAwaiting());
        $after = $this->pocket->matches->find($match->id)->game->toArray();
        $this->assertException(fn () => $panel->run($match->id, $other, 'damageorder', [(string) $choice['id']], ['prevent']), 'no longer available');
        $this->assertSame($after, $this->pocket->matches->find($match->id)->game->toArray());
    }

    public function testEntryLifePanelPersistsItsChoiceAndRejectsWrongOrRepeatedAnswers(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[$match->game->opponent($seat)]->id;
        $id = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$id): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            $id = $game->addCard($seat, ['uuid' => 'pool-fixture', 'name' => 'Breeding Pool', 'type' => 'Land — Forest Island',
                'text' => "As this land enters, you may pay 2 life. If you don't, it enters tapped.\n{T}: Add {G} or {U}."], GameObject::HAND)->id;
        });
        [$match, $changed] = $panel->run($match->id, $player, 'play', [], [(string) $id]);
        $this->assertTrue($changed);
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('entry_life', $choice['type']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Pay 2 life', $json);
        $this->assertStringContainsString("Don't pay", $json);
        $this->assertStringContainsString('entrylife:'.$choice['id'].':pay', $json);
        $this->assertStringNotContainsString('entrylife:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        $this->assertException(fn () => $panel->run($match->id, $other, 'entrylife', [(string) $choice['id'], 'pay']), 'no longer available');
        $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        [$match, $changed] = $panel->run($match->id, $player, 'entrylife', [(string) $choice['id'], 'pay']);
        $this->assertTrue($changed);
        $this->assertSame(18, $match->game->players[$seat]->life);
        $this->assertFalse($match->game->objects[$id]->tapped);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'entrylife', [(string) $choice['id'], 'pay']), 'no longer available');
        $this->assertSame(18, $this->pocket->matches->find($match->id)->game->players[$seat]->life);
    }

    public function testThePanelSaysWhatIsDoneAndKeepsAHandSecret(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        [$player, $other] = [$match->game->players[$seat]->id, $match->game->players[1 - $seat]->id];
        $spells = $bears = [];
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$spells, &$bears): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            foreach (['Each player chooses up to one creature they control, then sacrifices the rest.', 'Each player puts a card from their hand on top of their library.'] as $i => $text) {
                $spells[] = $game->addCard($seat, ['name' => "Own choice {$i}", 'type' => 'Sorcery', 'manaCost' => '{0}', 'text' => $text], GameObject::HAND)->id;
            }
            for ($i = 0; $i < 2; $i++) {
                $bears[] = $game->addCard($seat, ['name' => "Panel Bear {$i}", 'type' => 'Creature — Bear', 'power' => '2', 'toughness' => '2'], GameObject::BATTLEFIELD)->id;
            }
        });
        $play = function (int $spell) use ($panel, $player, &$match): string {
            [$match] = $panel->run($match->id, $player, 'play', [], [(string) $spell]);
            for ($i = 0; $i < 2; $i++) {
                [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
            }

            return (string) $match->game->choiceAwaiting()['id'];
        };
        $id = $play($spells[0]);
        $shown = json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Choose from 0 to 1 to keep. You sacrifice the rest.', $shown);
        $this->assertFalse($this->sacrificeComponent($match, $player, 'sacgo:'.$id)['disabled'], 'None of them is an answer.');
        [$match] = $panel->run($match->id, $player, 'sacpick', [$id, '0'], [(string) $bears[1]]);
        [$match] = $panel->run($match->id, $player, 'sacgo', [$id]);
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], array_map(fn (int $bear) => $match->game->objects[$bear]->zone, $bears));

        $id = $play($spells[1]);
        $this->assertStringContainsString('Choose exactly 1 to put on top of your library.', json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE));
        $card = $match->game->players[$seat]->hand[0];
        $name = $match->game->objects[$card]->name();
        [$match] = $panel->run($match->id, $player, 'sacpick', [$id, '0'], [(string) $card]);
        [$match] = $panel->run($match->id, $player, 'sacgo', [$id]);
        $shown = json_encode(MatchMessageBuilder::actions($match, $other), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Already chosen by '.$match->game->players[$seat]->name.': 1 from their hand', $shown);
        $this->assertStringNotContainsString("Already chosen by {$match->game->players[$seat]->name}: {$name}", $shown);
    }

    public function testSacrificePanelKeepsPagedSelectionsAndRejectsStaleOrIllegalAnswers(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $otherSeat = 1 - $seat;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[$otherSeat]->id;
        $cards = [];
        $spell = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, $otherSeat, &$cards, &$spell): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            for ($i = 0; $i < 4; $i++) {
                $game->addCard($seat, ['name' => 'Swamp', 'type' => 'Basic Land — Swamp'], GameObject::BATTLEFIELD);
            }
            foreach ([$seat => 27, $otherSeat => 3] as $controller => $count) {
                for ($i = 0; $i < $count; $i++) {
                    $cards[$controller][] = $game->addCard($controller, ['name' => 'Panel Bear '.$i, 'type' => 'Creature — Bear', 'power' => '2', 'toughness' => '2'], GameObject::BATTLEFIELD)->id;
                }
            }
            $fixture = json_decode(file_get_contents(__DIR__.'/Fixtures/simultaneous-sacrifices.json'), true, flags: JSON_THROW_ON_ERROR);
            $spell = $game->addCard($seat, $fixture['cards']['Barter in Blood']['card'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $spell]);
        for ($i = 0; $i < 2; $i++) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $id = (string) $match->game->choiceAwaiting()['id'];
        $menu = $this->sacrificeComponent($match, $player, 'sacpick:'.$id.':0');
        $this->assertCount(25, $menu['options']);
        $this->assertSame([0, 2], [$menu['min_values'], $menu['max_values']]);
        $this->assertTrue($this->sacrificeComponent($match, $player, 'sacgo:'.$id)['disabled']);
        $this->assertStringNotContainsString('sacpick:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $gameBefore = $match->game->toArray();
        $reject = function (string $who, string $action, array $args, array $values, string $message) use ($panel, &$match): void {
            $before = json_encode($this->pocket->matches->find($match->id)->toArray());
            $this->assertException(fn () => $panel->run($match->id, $who, $action, $args, $values), $message);
            $this->assertSame($before, json_encode($this->pocket->matches->find($match->id)->toArray()));
        };
        $reject($other, 'sacpage', [$id, '0'], [], 'no longer available');
        $reject($player, 'sacpage', [(string) ((int) $id + 1), '0'], [], 'no longer available');
        $reject($player, 'sacpage', [$id, '99'], [], 'page is unavailable');
        $reject($player, 'sacpick', [$id, '0'], [(string) $cards[$seat][26]], 'only those on this page');
        $reject($player, 'sacgo', [$id], [], 'exactly 2 distinct');
        [$match, $changed] = $panel->run($match->id, $player, 'sacpage', [$id, '1']);
        $this->assertFalse($changed);
        $menu = $this->sacrificeComponent($match, $player, 'sacpick:'.$id.':1');
        $this->assertSame(array_map('strval', array_slice($cards[$seat], 25)), array_column($menu['options'], 'value'));
        [$match] = $panel->run($match->id, $player, 'sacpick', [$id, '1'], [(string) $cards[$seat][26]]);
        [$match] = $panel->run($match->id, $player, 'sacpick', [$id, '0'], [(string) $cards[$seat][0]]);
        $this->assertSame([$cards[$seat][26], $cards[$seat][0]], $match->choice($player)['sacrifice']['selected']);
        $reject($player, 'sacpick', [$id, '0'], [(string) $cards[$seat][0], (string) $cards[$seat][1]], 'at most 2 in total');
        $reject($player, 'sacpick', [$id, '0'], [(string) $cards[$seat][0], (string) $cards[$seat][0]], 'only those on this page');
        $menu = $this->sacrificeComponent($match, $player, 'sacpick:'.$id.':0');
        $this->assertTrue($menu['options'][0]['default']);
        $this->assertFalse($this->sacrificeComponent($match, $player, 'sacgo:'.$id)['disabled']);
        $this->assertSame($gameBefore, $match->game->toArray(), 'Staging does not move a creature or advance the game.');
        [$match] = $panel->run($match->id, $player, 'sacreset', [$id]);
        $this->assertSame([], $match->choice($player)['sacrifice']['selected']);
        $this->assertTrue($this->sacrificeComponent($match, $player, 'sacgo:'.$id)['disabled']);
        [$match] = $panel->run($match->id, $player, 'sacpick', [$id, '1'], [(string) $cards[$seat][26]]);
        [$match] = $panel->run($match->id, $player, 'sacpick', [$id, '0'], [(string) $cards[$seat][0]]);
        [$match, $changed] = $panel->run($match->id, $player, 'sacgo', [$id]);
        $this->assertTrue($changed);
        $this->assertSame([], $match->choice($player));
        $next = (string) $match->game->choiceAwaiting()['id'];
        $this->assertNotSame($id, $next);
        $nextPanel = json_encode(MatchMessageBuilder::actions($match, $other));
        $this->assertStringContainsString('Already chosen by '.$match->game->players[$seat]->name, $nextPanel);
        $this->assertStringContainsString('Panel Bear 26', $nextPanel, 'The next player sees the earlier public battlefield choices.');
        foreach (array_merge(...array_values($cards)) as $object) {
            $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$object]->zone);
        }
        $reject($player, 'sacgo', [$id], [], 'no longer available');
        $reject($other, 'sacpick', [$id, '0'], [(string) $cards[$otherSeat][0]], 'no longer available');
        [$match] = $panel->run($match->id, $other, 'sacpick', [$next, '0'], array_map('strval', array_slice($cards[$otherSeat], 0, 2)));
        [$match] = $panel->run($match->id, $other, 'sacgo', [$next]);
        foreach ([$cards[$seat][26], $cards[$seat][0], $cards[$otherSeat][0], $cards[$otherSeat][1]] as $object) {
            $this->assertSame(GameObject::GRAVEYARD, $match->game->objects[$object]->zone);
        }
        $this->assertSame(GameObject::BATTLEFIELD, $match->game->objects[$cards[$seat][1]]->zone);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $reject($other, 'sacgo', [$next], [], 'no longer available');
    }

    private function sacrificeComponent(MatchRecord $match, string $player, string $suffix): array
    {
        $find = function (array $node) use (&$find, $suffix): ?array {
            if (isset($node['custom_id']) && str_ends_with($node['custom_id'], ':'.$suffix)) {
                return $node;
            }
            foreach ($node as $child) {
                if (is_array($child) && ($found = $find($child)) !== null) {
                    return $found;
                }
            }

            return null;
        };
        $component = $find(json_decode(json_encode(MatchMessageBuilder::actions($match, $player)), true));
        $this->assertNotNull($component, 'Missing sacrifice control '.$suffix);

        return $component;
    }

    private function modifyGame(MatchRecord $match, callable $change): MatchRecord
    {
        $repository = new \MTGPocket\Repository\MatchRepository($this->pocket->store);

        return $repository->modify($match->id, fn (MatchRecord $match) => $change($match->game));
    }

    private function giveShock(MatchRecord $match, int $seat): MatchRecord
    {
        return $this->modifyGame($match, function (Game $game) use ($seat): void {
            $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD);
            $game->addCard($seat, $this->pocket->deckBuilder->cardData('shock'), GameObject::HAND);
        });
    }

    private function landInHand(Game $game, int $seat): ?int
    {
        foreach ($game->players[$seat]->hand as $id) {
            if ($game->objects[$id]->definition()->isLand()) {
                return $id;
            }
        }

        return null;
    }
    /** X is chosen first, then as many targets. */
    public function testASpellWithXTargetsIsCastInSteps(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $spell = 0;
        $theirs = [];
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$spell, &$theirs): void {
            for ($i = 0; $i < 2; $i++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD);
                $theirs[] = $game->addCard(1 - $seat, ['name' => "Clay Bear {$i}", 'type' => 'Creature — Bear', 'manaCost' => '{0}', 'power' => '2', 'toughness' => '2'], GameObject::BATTLEFIELD)->id;
            }
            $spell = $game->addCard($seat, ['name' => 'Many Hands', 'type' => 'Instant', 'text' => 'Tap X target creatures.', 'manaCost' => '{X}'], GameObject::HAND)->id;
        });
        [$match, $changed] = $panel->run($match->id, $player, 'play', [], [(string) $spell]);
        $this->assertFalse($changed);
        $this->assertStringContainsString(':x', json_encode(MatchMessageBuilder::actions($match, $player)));
        [$match, $changed] = $panel->run($match->id, $player, 'x', [], ['2']);
        $this->assertFalse($changed, 'Two targets are asked for.');
        foreach ($theirs as $n => $id) {
            $offered = json_encode(MatchMessageBuilder::actions($match, $player));
            $this->assertStringContainsString("o:{$id}", $offered);
            [$match, $changed] = $panel->run($match->id, $player, 'tgt', [], ["o:{$id}"]);
            $this->assertSame($n === 1, $changed);
        }
        while ($match->game->stack !== []) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame([true, true], array_map(fn (int $id) => $match->game->objects[$id]->tapped, $theirs));
    }

    /** X is asked for first, then as many targets; cycling asks for its X too, and so does a payment as something resolves. */
    public function testXIsPickedInThePanel(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $made = $theirs = [];
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$made, &$theirs): void {
            for ($i = 0; $i < 6; $i++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD);
            }
            for ($i = 0; $i < 2; $i++) {
                $theirs[] = $game->addCard(1 - $seat, ['name' => "Clay Bear {$i}", 'type' => 'Creature — Bear', 'manaCost' => '{0}', 'power' => '2', 'toughness' => '2'], GameObject::BATTLEFIELD)->id;
            }
            $made['tapper'] = $game->addCard($seat, ['name' => 'Many Fingers', 'type' => 'Artifact', 'text' => '{X}, {T}: Tap X target creatures.', 'manaCost' => '{0}'], GameObject::BATTLEFIELD)->id;
            $made['cycled'] = $game->addCard($seat, ['name' => 'Many Wheels', 'type' => 'Enchantment', 'text' => "Cycling {X}\nWhen you cycle this card, you gain X life.", 'manaCost' => '{9}'], GameObject::HAND)->id;
            $made['asks'] = $game->addCard($seat, ['name' => 'Many Coins', 'type' => 'Artifact', 'text' => 'When this artifact enters, you may pay {X}. If you do, you gain X life.', 'manaCost' => '{0}'], GameObject::HAND)->id;
        });
        $life = $match->game->players[$seat]->life;
        $resolve = function () use ($panel, &$match): void {
            while ($match->game->stack !== [] && $match->game->choiceAwaiting() === null) {
                [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
            }
        };
        $offered = function () use (&$match, $player): string {
            return (string) json_encode(MatchMessageBuilder::actions($match, $player));
        };

        [$match, $changed] = $panel->run($match->id, $player, 'ability', [], ["{$made['tapper']}.0"]);
        $this->assertFalse($changed);
        $this->assertStringContainsString('X = 2', $offered());
        $this->assertStringNotContainsString('X = 3', $offered(), 'There are only two to tap.');
        [$match, $changed] = $panel->run($match->id, $player, 'abilityx', [], ['2']);
        $this->assertFalse($changed, 'Two targets are asked for.');
        foreach ($theirs as $n => $id) {
            $this->assertStringContainsString("o:{$id}", $offered());
            [$match, $changed] = $panel->run($match->id, $player, 'atgt', [], ["o:{$id}"]);
            $this->assertSame($n === 1, $changed);
        }
        $resolve();
        $this->assertSame([true, true], array_map(fn (int $id) => $match->game->objects[$id]->tapped, $theirs));

        [$match, $changed] = $panel->run($match->id, $player, 'play', [], ["{$made['cycled']}:cycle"]);
        $this->assertFalse($changed);
        $this->assertStringContainsString('X = 4', $offered());
        [$match, $changed] = $panel->run($match->id, $player, 'x', [], ['1']);
        $this->assertTrue($changed);
        $resolve();
        $this->assertSame([$life + 1, GameObject::GRAVEYARD], [$match->game->players[$seat]->life, $match->game->objects[$made['cycled']]->zone]);

        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $made['asks']]);
        $resolve();
        $this->assertStringContainsString('Do not pay', $offered());
        [$match] = $panel->run($match->id, $player, 'word', [(string) $match->game->choiceAwaiting()['id']], ['3']);
        $resolve();
        $this->assertSame($life + 4, $match->game->players[$seat]->life);
    }

    /** As many as the player likes, up to a number, or none. */
    public function testDiscardingUpToANumberInThePanel(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $spell = 0;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$spell): void {
            $spell = $game->addCard($seat, ['name' => 'Second Thoughts', 'type' => 'Instant', 'text' => 'Discard up to two cards, then draw that many cards.', 'manaCost' => '{0}'], GameObject::HAND)->id;
        });
        [$match] = $panel->run($match->id, $player, 'play', [], [(string) $spell]);
        while ($match->game->stack !== [] && $match->game->choiceAwaiting() === null) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $hand = $match->game->players[$seat]->hand;
        $offered = json_encode(MatchMessageBuilder::actions($match, $player));
        $this->assertStringContainsString('Discard up to 2', $offered);
        $this->assertStringContainsString("Don't discard", $offered);
        [$match, $changed] = $panel->run($match->id, $player, 'disc', [], [(string) $hand[0]]);
        $this->assertTrue($changed);
        $this->assertSame([count($hand), GameObject::GRAVEYARD], [count($match->game->players[$seat]->hand), $match->game->objects[$hand[0]]->zone]);
    }

    /** `No more` once is enough, and then each one's share is asked for. */
    public function testDamageIsDividedInSteps(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $spell = 0;
        $theirs = [];
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$spell, &$theirs): void {
            for ($i = 0; $i < 2; $i++) {
                $theirs[] = $game->addCard(1 - $seat, ['name' => "Clay Giant {$i}", 'type' => 'Creature — Giant', 'manaCost' => '{0}', 'power' => '2', 'toughness' => '9'], GameObject::BATTLEFIELD)->id;
            }
            $spell = $game->addCard($seat, ['name' => 'Many Sparks', 'type' => 'Instant', 'text' => 'Many Sparks deals 5 damage divided as you choose among any number of target creatures.', 'manaCost' => '{0}'], GameObject::HAND)->id;
        });
        [$match, $changed] = $panel->run($match->id, $player, 'play', [], [(string) $spell]);
        $this->assertFalse($changed);
        foreach ([...array_map(fn (int $id) => "o:{$id}", $theirs), '-'] as $target) {
            $this->assertFalse($changed);
            [$match, $changed] = $panel->run($match->id, $player, 'tgt', [], [$target]);
        }
        $this->assertTrue($changed, 'The other three places are left empty.');
        $offered = json_encode(MatchMessageBuilder::board($match), JSON_UNESCAPED_UNICODE).json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('5 left to divide', $offered);
        $this->assertStringContainsString('Clay Giant 0', $offered);
        [$match] = $panel->run($match->id, $player, 'word', [(string) $match->game->choiceAwaiting()['id']], ['4']);
        while ($match->game->stack !== []) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $this->assertSame([4, 1], array_map(fn (int $id) => $match->game->objects[$id]->damage, $theirs));
    }

    /** Each face is offered by its own name and cost, and played as that. */
    public function testFaceDownCreaturesAreListedForWhoMaySeeThem(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $says = fn (MatchRecord $match, int $seat): string => json_encode(MatchMessageBuilder::actions($match, $match->game->players[$seat]->id), JSON_UNESCAPED_UNICODE);
        $scroll = 0;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$scroll): void {
            $game->addCard($seat, ['name' => 'Quiet Giant', 'type' => 'Creature — Giant', 'manaCost' => '{R}', 'power' => '4', 'toughness' => '4', 'text' => 'Morph {0}'], GameObject::HAND);
            $scroll = $game->addCard($seat, ['name' => 'Quiet Scroll', 'type' => 'Artifact', 'manaCost' => '{0}', 'text' => '{0}: Manifest a card from your hand.'], GameObject::BATTLEFIELD)->id;
        });
        [$match] = $panel->run($match->id, $match->game->players[$seat]->id, 'ability', [], ["{$scroll}.0"]);
        while ($match->game->stack !== []) {
            [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
        }
        $match = $this->modifyGame($match, function (Game $game) use ($seat): void {
            $giant = current(array_filter($game->objects, fn (GameObject $object) => $object->printed()->name === 'Quiet Giant'));
            $game->choosePick($seat, $game->choiceAwaiting()['id'], $giant->id);
        });

        $this->assertStringContainsString('Your face-down Quiet Giant turns face up for {0} or {R}.', $says($match, $seat));
        $this->assertStringNotContainsString('Quiet Giant', $says($match, 1 - $seat));
        $match = $this->modifyGame($match, function (Game $game) use ($seat): void {
            $game->addCard(1 - $seat, ['name' => 'Clear Lens', 'type' => 'Artifact', 'manaCost' => '{0}', 'text' => "You may look at face-down creatures you don't control any time."], GameObject::BATTLEFIELD);
        });
        $this->assertStringContainsString("face-down creature is Quiet Giant.", $says($match, 1 - $seat));
    }

    public function testTheOtherFaceOfACardIsPlayed(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $land = $bolt = $room = $bear = 0;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, &$land, &$bolt, &$room, &$bear): void {
            $bear = $game->addCard(1 - $seat, ['name' => 'Clay Giant', 'type' => 'Creature — Giant', 'manaCost' => '{0}', 'power' => '2', 'toughness' => '9'], GameObject::BATTLEFIELD)->id;
            $faces = fn (string $name, array $back) => ['name' => "{$name} // {$back['name']}", 'type' => 'Creature — Giant', 'manaCost' => '{9}', 'power' => '2', 'toughness' => '9', 'layout' => 'modal_dfc', 'back' => $back];
            $land = $game->addCard($seat, $faces('Hill Giant', ['name' => 'Quiet Hill', 'type' => 'Land', 'text' => '{T}: Add {R}.', 'manaCost' => null]), GameObject::HAND)->id;
            $bolt = $game->addCard($seat, $faces('Storm Giant', ['name' => 'Small Storm', 'type' => 'Sorcery', 'text' => 'Small Storm deals 3 damage to target creature.', 'manaCost' => '{0}']), GameObject::HAND)->id;
            $half = fn (string $name, string $cost) => ['name' => $name, 'type' => 'Enchantment — Room', 'manaCost' => $cost, 'text' => 'When you unlock this door, you gain 1 life.'];
            $room = $game->addCard($seat, ['name' => 'Quiet Parlor // Damp Cellar', 'layout' => 'split', 'split' => $half('Damp Cellar', '{R}')] + $half('Quiet Parlor', '{0}'), GameObject::HAND)->id;
        });
        $says = function () use (&$match, $player): string {
            return json_encode(MatchMessageBuilder::actions($match, $player), JSON_UNESCAPED_UNICODE);
        };
        $finish = function () use (&$match, $panel): void {
            while ($match->game->stack !== []) {
                [$match] = $panel->run($match->id, $match->game->players[$match->game->priority]->id, 'pass');
            }
        };
        $offered = $says();
        foreach (['"Quiet Hill"', '"Small Storm"', '"Quiet Parlor"'] as $name) {
            $this->assertStringContainsString($name, $offered);
        }
        $this->assertStringNotContainsString('"Damp Cellar"', $offered, 'There is no mana for it.');

        [$match, $changed] = $panel->run($match->id, $player, 'play', [], ["{$bolt}:bk"]);
        $this->assertFalse($changed);
        $this->assertStringContainsString('Choose a target for Small Storm', $says());
        [$match] = $panel->run($match->id, $player, 'tgt', [], ["o:{$bear}"]);
        $finish();
        $this->assertSame([3, GameObject::GRAVEYARD], [$match->game->objects[$bear]->damage, $match->game->objects[$bolt]->zone]);

        [$match] = $panel->run($match->id, $player, 'play', [], ["{$room}:dl"]);
        $finish();
        $this->assertStringNotContainsString('Unlock Damp Cellar', $says());
        [$match] = $panel->run($match->id, $player, 'play', [], ["{$land}:bk"]);
        $this->assertSame('Quiet Hill', $match->game->objects[$land]->name());
        $this->assertStringContainsString('Unlock Damp Cellar for {R}.', $says());
        $index = array_values(array_filter($match->game->activatableAbilities($seat), fn (array $one) => $one[0] === $room))[0][1];
        [$match] = $panel->run($match->id, $player, 'ability', [], ["{$room}.{$index}"]);
        $finish();
        $this->assertSame([['left', 'right'], 22], [$match->game->objects[$room]->doors, $match->game->players[$seat]->life]);
    }

    /** @dataProvider recoverOptions */
    public function testFixedWardPanelPersistsOptionalPaymentAndRejectsStaleAnswers(string $option, bool $payable): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[$seat]->id;
        $other = $match->game->players[1 - $seat]->id;
        $spell = null;
        $match = $this->modifyGame($match, function (Game $game) use ($seat, $payable, &$spell): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            $game->setWardExecution(true);
            $ward = $game->addCard(1 - $seat, ['name' => 'Panel Ward Unit Fixture', 'type' => 'Creature', 'power' => '2', 'toughness' => '5', 'text' => 'Ward {2}'], GameObject::BATTLEFIELD)->id;
            for ($n = 0; $n < ($payable ? 3 : 1); $n++) {
                $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD);
            }
            $spell = $game->addCard($seat, $this->pocket->deckBuilder->cardData('shock'), GameObject::HAND)->id;
            $game->cast($seat, $spell, 0, ['o:'.$ward]);
            $game->pass($game->priority);
            $game->pass($game->priority);
        });
        $match = $this->pocket->matches->find($match->id);
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('ward_payment', $choice['type']);
        $this->assertStringContainsString('pay Ward {2}', MatchMessageBuilder::waiting($match)['text']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player));
        $this->assertStringContainsString('wardpay:'.$choice['id'].':accept', $json);
        $this->assertSame(! $payable, $this->sacrificeComponent($match, $player, 'wardpay:'.$choice['id'].':accept')['disabled']);
        $this->assertStringNotContainsString('wardpay:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $before = $match->game->toArray();
        foreach ([[$other, $choice['id'], $option], [$player, $choice['id'] + 1, $option], [$player, $choice['id'], 'cancel']] as [$who, $id, $answer]) {
            $this->assertException(fn () => $panel->run($match->id, $who, 'wardpay', [(string) $id, $answer]), 'no longer available');
            $this->assertSame($before, $this->pocket->matches->find($match->id)->game->toArray());
        }
        if (! $payable) {
            $this->assertException(fn () => $panel->run($match->id, $player, 'wardpay', [(string) $choice['id'], 'accept']), 'cannot pay');
        }
        [$match, $changed] = $panel->run($match->id, $player, 'wardpay', [(string) $choice['id'], $option]);
        $this->assertTrue($changed);
        $this->assertSame($option === 'accept' ? GameObject::STACK : GameObject::GRAVEYARD, $match->game->objects[$spell]->zone);
        $this->assertSame($option === 'accept' ? 3 : 1, $match->game->players[$seat]->expended);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'wardpay', [(string) $choice['id'], $option]), 'no longer available');
    }

    public function testWholeTriggerGroupPanelPagesStableIdsAndPersistsPartialSelections(): void
    {
        $match = $this->startMatch();
        $panel = new PanelActions($this->pocket->matches);
        [$match] = $panel->run($match->id, self::ALICE, 'keep');
        [$match] = $panel->run($match->id, self::BOB, 'keep');
        $seat = $match->game->active;
        $player = $match->game->players[1 - $seat]->id;
        $other = $match->game->players[$seat]->id;
        $match = $this->modifyGame($match, function (Game $game) use ($seat): void {
            $game->setAutoPass(0, false);
            $game->setAutoPass(1, false);
            $game->setWardExecution(true);
            $ward = $game->addCard(1 - $seat, ['name' => 'Paged Ward Unit Fixture', 'type' => 'Creature', 'power' => '2', 'toughness' => '5',
                'text' => implode("\n", array_fill(0, 26, 'Ward {1}'))], GameObject::BATTLEFIELD)->id;
            $game->addCard(1 - $seat, ['name' => 'Ordinary Cast Watch Unit Fixture', 'type' => 'Enchantment', 'text' => 'Whenever a player casts a spell, you gain 1 life.'], GameObject::BATTLEFIELD);
            $game->addCard($seat, $this->pocket->deckBuilder->cardData('basic:Mountain'), GameObject::BATTLEFIELD);
            $spell = $game->addCard($seat, $this->pocket->deckBuilder->cardData('shock'), GameObject::HAND)->id;
            $game->cast($seat, $spell, 0, ['o:'.$ward]);
        });
        $choice = $match->game->choiceAwaiting();
        $this->assertSame('trigger_order', $choice['type']);
        $this->assertCount(27, $choice['options']);
        $this->assertCount(25, $match->game->triggerOrderOptions());
        $this->assertCount(2, $match->game->triggerOrderOptions(1));
        $this->assertStringContainsString('Earlier selections resolve later', json_encode(MatchMessageBuilder::actions($match, $player)));
        $this->assertStringNotContainsString('trigorder:', json_encode(MatchMessageBuilder::actions($match, $other)));
        $this->assertException(fn () => $panel->run($match->id, $other, 'trigpage', [(string) $choice['id'], '1']), 'no longer available');
        $this->assertException(fn () => $panel->run($match->id, $player, 'trigpage', [(string) $choice['id'], '2']), 'unavailable');
        [$match, $changed] = $panel->run($match->id, $player, 'trigpage', [(string) $choice['id'], '1']);
        $this->assertFalse($changed);
        $this->assertSame(1, $match->choice($player)['triggerOrder']['page']);
        $json = json_encode(MatchMessageBuilder::actions($match, $player));
        $this->assertStringContainsString((string) $choice['options'][26], $json);
        $selected = $choice['options'][26]; // Ordinary trigger shares the Ward group.
        [$match, $changed] = $panel->run($match->id, $player, 'trigorder', [(string) $choice['id']], [(string) $selected]);
        $this->assertTrue($changed);
        $this->assertSame([$selected], $match->game->choiceAwaiting()['selected']);
        $this->assertSame($match->game->toArray(), $this->pocket->matches->find($match->id)->game->toArray());
        $this->assertException(fn () => $panel->run($match->id, $player, 'trigorder', [(string) $choice['id']], [(string) $selected]), 'no longer available');
        $this->assertException(fn () => $panel->run($match->id, $player, 'trigpage', [(string) $choice['id'], '0']), 'no longer available');
    }

}
