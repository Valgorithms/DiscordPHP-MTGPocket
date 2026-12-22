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
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Tokens as cards describe them, read and made.
 *
 * @covers \MTGPocket\Game\TokenText
 * @covers \MTGPocket\Game\Effects\TokenEffects
 */
final class TokenTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private static function reads(string $text, string $type = 'Sorcery', string $name = 'Zorp'): CardDefinition
    {
        return new CardDefinition(['name' => $name, 'type' => $type, 'text' => $text, 'manaCost' => '{2}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []));
    }

    /** A card made for a test, whose whole text must be read. */
    private function made(int $seat, string $type, string $text = '', array $more = [], string $zone = GameObject::BATTLEFIELD): int
    {
        static $made = 0;
        $card = $more + ['name' => 'Token Fixture '.++$made, 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
        $this->assertSame([], (new CardDefinition($card))->unsupported, $text);

        return $this->game->addCard($seat, $card, $zone)->id;
    }

    private function inHand(string $type, string $text = '', array $more = []): int
    {
        return $this->made(0, $type, $text, $more, GameObject::HAND);
    }

    /** Resolves the stack, saving and loading before every step, until it is done or a player must choose. */
    private function settle(): void
    {
        for ($i = 0; $i < 12 && $this->game->stack !== [] && $this->game->choiceAwaiting() === null; $i++) {
            $this->restore();
            $this->resolveOne();
        }
        $this->restore();
    }

    /** Empties Alice's hand and graveyard, so what a cost takes is known. */
    private function bare(): void
    {
        foreach ([...$this->game->players[0]->hand, ...$this->game->players[0]->graveyard] as $id) {
            $this->game->objects[$id]->moveTo(GameObject::EXILE);
        }
        $this->game->players[0]->hand = $this->game->players[0]->graveyard = [];
    }

    /** Casts a free sorcery with a text, and resolves it. */
    private function does(string $text, array $targets = [], int $x = 0, array $more = [], string $type = 'Sorcery'): int
    {
        $id = $this->inHand($type, $text, $more);
        $this->game->cast(0, $id, $x, $targets);
        $this->settle();

        return $id;
    }

    /** @return GameObject[] A player's tokens, the oldest first. */
    private function tokens(int $seat): array
    {
        return array_values(array_filter($this->game->permanents($seat), fn (GameObject $o) => $o->definition()->isToken()));
    }

    /** What a player's tokens are, briefly: `Soldier Token 1/1`. */
    private function names(int $seat): array
    {
        return array_map(fn (GameObject $o) => $o->name().($this->game->isCreature($o) ? " {$this->game->power($o)}/{$this->game->toughness($o)}" : ''), $this->tokens($seat));
    }

    /** @dataProvider descriptions */
    public function testDescriptions(string $text, array $expected, array $effect = []): void
    {
        $card = self::reads("Create {$text}.");
        $this->assertSame([], $card->unsupported, $text);
        $token = new CardDefinition($card->effects[0]['token']);
        $this->assertSame([], $token->unsupported, $text);
        $this->assertSame($expected, [$token->name, $token->typeLine, implode($token->colors), "{$token->power}/{$token->toughness}", $token->text], $text);
        $this->assertSame(['amount' => 1] + $effect, array_diff_key($card->effects[0], ['type' => 1, 'token' => 1]), $text);
    }

    public static function descriptions(): array
    {
        return [
            ['a 1/1 white Soldier creature token', ['Soldier Token', 'Token Creature — Soldier', 'W', '1/1', '']],
            ['a tapped 2/2 black Zombie creature token with decayed', ['Zombie Token', 'Token Creature — Zombie', 'B', '2/2', 'Decayed'], ['tapped' => true]],
            ['a 1/1 red and green Dragon creature token with flying and devour 2', ['Dragon Token', 'Token Creature — Dragon', 'RG', '1/1', "Flying\nDevour 2"]],
            ['Voja, a legendary 2/2 green and white Wolf creature token', ['Voja', 'Legendary Token Creature — Wolf', 'GW', '2/2', '']],
            ['Tuktuk, the Returned, a legendary 5/5 colorless Goblin Golem artifact creature token', ['Tuktuk, the Returned', 'Legendary Token Artifact Creature — Goblin Golem', '', '5/5', '']],
            ['a 2/1 colorless Construct artifact creature token with flying named Ballistic Boulder that\'s tapped and attacking', ['Ballistic Boulder', 'Token Artifact Creature — Construct', '', '2/1', 'Flying'], ['attacking' => true]],
            ['an 8/8 Beast creature token that\'s red, green, and white', ['Beast Token', 'Token Creature — Beast', 'RGW', '8/8', '']],
            ['a 2/2 Citizen creature token that\'s all colors', ['Citizen Token', 'Token Creature — Citizen', 'WUBRG', '2/2', '']],
            ['a 1/1 green Forest Dryad land creature token', ['Forest Dryad Token', 'Token Land Creature — Forest Dryad', 'G', '1/1', '']],
            ['a tapped Planet land token named New Planet with "{T}: Add one mana of any color."', ['New Planet', 'Token Land — Planet', '', '/', '{T}: Add one mana of any color.'], ['tapped' => true]],
            ['a colorless Equipment artifact token named Axe with "Equipped creature gets +1/+0" and equip {2}', ['Axe', 'Token Artifact — Equipment', '', '/', "Equipped creature gets +1/+0.\nEquip {2}"]],
            ['Redwing, a legendary 1/1 blue Bird creature token with flying and "Whenever Redwing attacks, surveil 1."', ['Redwing', 'Legendary Token Creature — Bird', 'U', '1/1', "Flying\nWhenever this creature attacks, surveil 1."]],
            ['a Gold token', ['Gold', 'Token Artifact — Gold', '', '/', 'Sacrifice this token: Add one mana of any color.']],
        ];
    }

    public function testEveryTokenKnownByNameIsReadWhole(): void
    {
        foreach (['Food', 'Clue', 'Treasure', 'Blood', 'Lander', 'Map', 'Junk', 'Gold', 'Mutagen'] as $name) {
            $this->assertSame([], (new CardDefinition(self::reads("Create a {$name} token.")->effects[0]['token']))->unsupported, $name);
        }
        foreach (['Cursed', 'Monster', 'Royal', 'Sorcerer', 'Virtuous', 'Wicked', 'Young Hero'] as $name) {
            $role = new CardDefinition(self::reads("Create a {$name} Role token attached to target creature.")->effects[0]['token']);
            $this->assertSame([[], true], [$role->unsupported, $role->isAura()], $name);
        }
    }

    public function testATokenNamedAfterItsMaker(): void
    {
        $card = self::reads("When Koma enters, create a 3/3 blue Serpent creature token named Koma's Coil.", 'Creature — Serpent', 'Koma, World-Eater');
        $this->assertSame("Koma's Coil", $card->triggered[0]['effects'][0]['token']['name']);
    }

    /** @dataProvider unread */
    public function testWhatIsNotWhollyReadLeavesTheLineUnread(string $text): void
    {
        $this->assertNotSame([], self::reads($text)->unsupported, $text);
    }

    public static function unread(): array
    {
        return array_map(fn (string $text) => [$text], [
            'Create a white Soldier creature token.',
            'Create a 1/1 white creature token.',
            'Create a 1/1 mauve Soldier creature token.',
            'Create a Gizmo token.',
            'Create a 1/1 white Soldier creature token with dancing.',
            'Create a 1/1 white Soldier creature token with "This creature dances."',
            'Create a Food token or a Treasure token.',
            'Create a Royal Role token.',
            'Create a Dancer Role token attached to target creature.',
            'Create a tapped Powerstone token.',
            'Target opponent creates a Royal Role token attached to target creature.',
            'Create a 1/1 white Soldier creature token, then dance with it.',
        ]);
    }

    public function testSeveralKindsAtOnce(): void
    {
        $this->does('Create a 1/1 green Snake creature token, a 2/2 green Wolf creature token, and two tapped Treasure tokens.');
        $this->assertSame(['Snake Token 1/1', 'Wolf Token 2/2', 'Treasure', 'Treasure'], $this->names(0));
        $this->assertSame([false, false, true, true], array_map(fn (GameObject $o) => $o->tapped, $this->tokens(0)));
    }

    public function testXByX(): void
    {
        $this->lands(0, 'Forest', 3);
        $this->does('Create an X/X green Ooze creature token.', [], 3, ['manaCost' => '{X}']);
        $this->assertSame(['Ooze Token 3/3'], $this->names(0));
        $this->does('Create an X/X green Wurm creature token, where X is the number of lands you control.');
        $this->assertSame(['Ooze Token 3/3', 'Wurm Token 3/3'], $this->names(0));
        $this->does('Create a white Avatar creature token. It has "This token\'s power and toughness are each equal to your life total."');
        $this->assertSame('Avatar Token 20/20', $this->names(0)[2]);
    }

    public function testWhoCreatesThem(): void
    {
        $this->does('Target opponent creates two 1/1 white Dog creature tokens.', ['p:1']);
        $this->does('Each player creates a Food token.');
        $this->does('You and target opponent each create a Clue token.', ['p:1']);
        $this->assertSame(['Food', 'Clue'], $this->names(0));
        $this->assertSame(['Dog Token 1/1', 'Dog Token 1/1', 'Food', 'Clue'], $this->names(1));
    }

    public function testTheControllerOfWhatWasDestroyedOrCountered(): void
    {
        $theirs = $this->made(1, 'Creature');
        $this->does("Destroy target creature. It can't be regenerated. That creature's controller creates a 3/3 green Ape creature token.", ["o:{$theirs}"]);
        $this->assertSame([[], ['Ape Token 3/3']], [$this->names(0), $this->names(1)]);

        $this->newGame();
        $spell = $this->made(1, 'Instant', 'You gain 1 life.', [], GameObject::HAND);
        $this->game->pass(0);
        $this->game->cast(1, $spell);
        $this->game->pass(1);
        $this->does('Counter target spell. Its controller creates two Treasure tokens.', ["s:{$this->game->stack[0]['id']}"], 0, [], 'Instant');
        $this->assertSame([[], ['Treasure', 'Treasure'], 20], [$this->names(0), $this->names(1), $this->life(1)]);
    }

    public function testTheControllerOfTheCreatureThatDied(): void
    {
        $this->made(0, 'Enchantment', "Whenever another creature dies, that creature's controller creates a 1/1 green Snake creature token.");
        $theirs = $this->made(1, 'Creature');
        $this->does('Destroy target creature.', ["o:{$theirs}"]);
        $this->assertSame([[], ['Snake Token 1/1']], [$this->names(0), $this->names(1)]);
    }

    public function testMoreOfThemInstead(): void
    {
        $text = 'Create two 1/1 white Human creature tokens. If you control three or more artifacts, create five of those tokens instead.';
        $this->does($text);
        $this->assertCount(2, $this->tokens(0));
        for ($i = 0; $i < 3; $i++) {
            $this->made(0, 'Artifact');
        }
        $this->does($text);
        $this->assertCount(7, $this->tokens(0));

        $card = self::reads("Kicker {4}\nCreate two 1/1 green Saproling creature tokens. If this spell was kicked, create four of those tokens instead.");
        $this->assertSame([[2, false], [4, true]], array_map(fn (array $effect) => [$effect['amount'], $effect['kicked'] ?? false], $card->effects));
    }

    public function testAngelsLeaveAtEndOfCombat(): void
    {
        $saint = $this->made(0, 'Creature', "Whenever this creature attacks, create a 4/4 white Angel creature token with flying that's tapped and attacking. Exile that token at end of combat.");
        $knight = $this->made(0, 'Creature', "Whenever this creature attacks, create a 2/2 red Robot creature token that's tapped and attacking. Sacrifice that token at end of combat.");
        $this->made(0, 'Enchantment', 'Whenever another creature you control dies, you gain 1 life.');
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$saint, $knight]);
        $this->settle();
        $this->assertEqualsCanonicalizing(['Angel Token 4/4', 'Robot Token 2/2'], $this->names(0));
        $this->restore();
        $this->passUntil(Step::PostcombatMain);
        $this->settle();
        $this->assertSame([[], 10, 21], [$this->names(0), $this->life(1), $this->life(0)], 'Both hit; only the sacrificed one died.');
    }

    public function testRoles(): void
    {
        $bear = $this->made(0, 'Creature');
        $this->does('Create a Monster Role token attached to target creature you control.', ["o:{$bear}"]);
        $this->assertSame([3, 3], [$this->game->power($this->game->objects[$bear]), $this->game->toughness($this->game->objects[$bear])]);
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$bear], 'trample'));
        // A newer one takes its place, and Wicked bites as it goes.
        $this->does('Create a Wicked Role token attached to target creature you control.', ["o:{$bear}"]);
        $this->assertSame(['Wicked Role'], $this->names(0));
        $this->assertFalse($this->game->hasKeyword($this->game->objects[$bear], 'trample'));
        $this->does('Target creature gets +2/+0 until end of turn. Create a Cursed Role token attached to it.', ["o:{$bear}"]);
        $this->settle();
        $this->assertSame(['Cursed Role'], $this->names(0));
        $this->assertSame([3, 1, 19], [$this->game->power($this->game->objects[$bear]), $this->game->toughness($this->game->objects[$bear]), $this->life(1)]);
        // Nothing to put it on: no token.
        $this->does('Create a Royal Role token attached to up to one target creature you control.', ['-']);
        $this->assertSame(['Cursed Role'], $this->names(0));
        // It leaves with its creature.
        $this->does('Destroy target creature.', ["o:{$bear}"]);
        $this->assertSame([], $this->names(0));
    }

    public function testRolesOfTwoPlayersStayTogether(): void
    {
        $bear = $this->made(1, 'Creature');
        $this->does('Create a Cursed Role token attached to target creature.', ["o:{$bear}"]);
        $role = $this->tokens(0)[0];
        $role->controller = 1;
        $this->does('Create a Royal Role token attached to target creature.', ["o:{$bear}"]);
        $this->assertSame([['Royal Role'], ['Cursed Role']], [$this->names(0), $this->names(1)]);
    }

    public function testAPilotCrewsForMore(): void
    {
        $car = $this->made(0, 'Artifact — Vehicle', 'Crew 3', ['power' => '4', 'toughness' => '4']);
        $this->made(0, 'Creature', '', ['power' => '1', 'toughness' => '1']);
        $this->assertFalse($this->game->canActivate(0, $car, 0));
        $this->does('Create a 1/1 colorless Pilot creature token with "This token crews Vehicles as though its power were 2 greater."');
        $this->assertTrue($this->game->canActivate(0, $car, 0));
        $this->game->activate(0, $car, 0);
        $this->settle();
        $this->assertTrue($this->game->isCreature($this->game->objects[$car]));
    }

    public function testASpiritBlocksOnlySpirits(): void
    {
        $text = "This creature can't block or be blocked by non-Spirit creatures.";
        $ghost = $this->made(0, 'Creature — Spirit', $text);
        $guard = $this->made(1, 'Creature — Spirit', $text);
        $bears = [$this->made(0, 'Creature — Bear'), $this->made(1, 'Creature — Bear')];
        $spirits = [$this->made(0, 'Creature — Spirit'), $this->made(1, 'Creature — Spirit')];
        $this->passUntil(Step::DeclareAttackers, 3);
        $this->game->declareAttackers(0, [$ghost, $bears[0], $spirits[0]]);
        $can = fn (int $blocker, int $attacker): bool => $this->game->canBlock($this->game->objects[$blocker], $this->game->objects[$attacker]);
        $this->assertSame([false, true], [$can($bears[1], $ghost), $can($spirits[1], $ghost)]);
        $this->assertSame([false, true], [$can($guard, $bears[0]), $can($guard, $spirits[0])]);
    }

    public function testTwoThingsInOneSentence(): void
    {
        $this->does('Create two 1/1 colorless Thopter artifact creature tokens with flying, then you gain 1 life for each creature you control.');
        $this->assertSame([2, 22], [count($this->tokens(0)), $this->life(0)]);
        // Only the sacrifice is spared by paying.
        $card = self::reads('At the beginning of your upkeep, put a +1/+1 counter on Zorp, then sacrifice Zorp unless you pay {1}.', 'Creature');
        $this->assertSame(['counters', 'sac_unless'], array_column($card->triggered[0]['effects'], 'type'));
    }
}
