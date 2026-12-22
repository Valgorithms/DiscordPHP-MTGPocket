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

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Game\CardDefinition;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Abilities one card gives another, in quotes, read and played.
 *
 * @covers \MTGPocket\Game\QuotedText
 */
final class QuotedTextTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
    }

    private static function reads(string $text, string $type = 'Creature — Bear', string $name = 'Zorp, the Giver'): CardDefinition
    {
        return new CardDefinition(['name' => $name, 'type' => $type, 'text' => $text, 'manaCost' => '{2}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []));
    }

    /** A card made for a test, whose whole text must be read. */
    private function made(int $seat, string $type, string $text = '', array $more = [], string $zone = GameObject::BATTLEFIELD): int
    {
        static $made = 0;
        $card = $more + ['name' => 'Quoting Fixture '.++$made, 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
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

    /** Casts a card from Alice's hand, for {0}, and resolves it. */
    private function play(string $type, string $text, array $targets = [], array $more = []): int
    {
        $id = $this->inHand($type, $text, $more);
        $this->game->cast(0, $id, 0, $targets);
        $this->settle();

        return $id;
    }

    private function handSize(int $seat = 0): int
    {
        return count($this->game->players[$seat]->hand);
    }

    public function testWhereQuotedAbilitiesAreRead(): void
    {
        $given = 'ability: Whenever this creature attacks, draw a card.';
        $quote = '"Whenever this creature attacks, draw a card."';
        $this->assertSame([$given], self::reads("Enchant creature\nEnchanted creature gets +1/+1 and has {$quote}", 'Enchantment — Aura')->aura['keywords']);
        $this->assertSame(['trample', $given], self::reads("Equipped creature has trample and {$quote}\nEquip {1}", 'Artifact — Equipment')->equipment['keywords']);
        $this->assertSame([$given], self::reads("Creatures you control have {$quote}")->anthem[0]['keywords']);
        $this->assertSame(['haste', $given], self::reads("Until end of turn, target creature gains haste and {$quote}", 'Instant')->effects[0]['keywords']);
        $this->assertSame([$given], self::reads('Target creature gains "Whenever this creature attacks, draw a card" until end of turn.', 'Instant')->effects[0]['keywords'], 'The period may be the sentence\'s.');
        // A token has it as its text; the ability is shown as it is printed.
        $token = self::reads('When Zorp dies, create two 0/1 colorless Eldrazi Spawn creature tokens with flying. They have "Sacrifice this token: Add {C}."');
        $this->assertSame([], $token->unsupported);
        $this->assertSame("Flying\nSacrifice this token: Add {C}.", $token->triggered[0]['effects'][0]['token']['text']);
        $this->assertStringContainsString('with flying and "Sacrifice this token: Add {C}."', $token->triggered[0]['text']);
    }

    /** @dataProvider unread */
    public function testWhatIsNotWhollyReadStaysUnread(string $text): void
    {
        $unread = self::reads($text, 'Artifact — Equipment')->unsupported;
        $this->assertCount(1, $unread);
        $this->assertStringContainsString('"', $unread[0], 'Shown as printed.');
        $this->assertDoesNotMatchRegularExpression('/zq[a-p]{12}/', $unread[0]);
    }

    public static function unread(): array
    {
        return array_map(fn (string $text) => [$text], [
            'Equipped creature has "Whenever this creature attacks, do a dance."',
            'Equipped creature has flying and "Whenever this creature attacks, draw a card" while it is dancing.',
            // The giver, not the creature.
            'Equipped creature has "{T}, Sacrifice Zorp: Draw a card."',
            'Equipped creature has "{T}, Sacrifice this Equipment: Draw a card."',
        ]);
    }

    public function testItsOwnNameInWhatItGivesItselfIsItself(): void
    {
        $card = self::reads('Zorp gains "When Zorp dies, draw a card" until end of turn.', 'Creature');
        $this->assertNotSame([], $card->unsupported, 'Not an ability of a creature on its own.');
        $card = self::reads('{1}: Zorp gains "When Zorp dies, draw a card" until end of turn.');
        $this->assertSame(['ability: When this creature dies, draw a card.'], $card->activated[0]['effects'][0]['keywords']);
    }

    public function testAnAuraGivesATriggerUntilItLeaves(): void
    {
        $bear = $this->made(0, 'Creature');
        $aura = $this->play('Enchantment — Aura', "Enchant creature\nEnchanted creature gets +1/+1 and has \"Whenever this creature attacks, draw a card.\"", ["o:{$bear}"]);
        $this->passUntil(Step::DeclareAttackers, 3);
        $hand = $this->handSize();
        $this->game->declareAttackers(0, [$bear]);
        $this->settle();
        $this->assertSame($hand + 1, $this->handSize());

        $this->passUntil(Step::PrecombatMain, 5);
        $this->play('Instant', 'Destroy target enchantment.', ["o:{$aura}"]);
        $this->assertSame([], $this->game->objects[$bear]->given());
        $this->passUntil(Step::DeclareAttackers, 5);
        $hand = $this->handSize();
        $this->game->declareAttackers(0, [$bear]);
        $this->settle();
        $this->assertSame($hand, $this->handSize(), 'The Aura is gone.');
    }

    public function testTheCreaturesControllerUsesWhatItIsGiven(): void
    {
        $bear = $this->made(0, 'Creature', '{0}: You gain 1 life.');
        $bow = $this->made(0, 'Artifact — Equipment', "Equipped creature has \"{T}: This creature deals 1 damage to any target.\"\nEquip {0}");
        $this->assertCount(1, $this->game->objects[$bear]->definition()->activated);
        $this->game->activate(0, $bow, 0, ["o:{$bear}"]);
        $this->settle();
        $this->game->activate(0, $bear, 1, ['p:1']);
        $this->assertTrue($this->game->objects[$bear]->tapped);
        $this->settle();
        $this->assertSame(19, $this->life(1));
        $this->assertFalse($this->game->canActivate(0, $bear, 1));
        $this->assertTrue($this->game->canActivate(0, $bear, 0), 'Its own ability is still the first.');
        $this->assertStringContainsString('This creature deals 1 damage to any target.', MatchMessageBuilder::permanent($this->game, $this->game->objects[$bear]));
    }

    public function testEveryonesSliversHaveIt(): void
    {
        $this->made(0, 'Creature — Sliver', 'All Slivers have "Sacrifice this permanent: You gain 3 life."');
        $theirs = $this->made(1, 'Creature — Sliver');
        $bear = $this->made(1, 'Creature — Bear');
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame([], $this->game->objects[$bear]->given());
        while ($this->game->priority !== 1) {
            $this->game->pass((int) $this->game->priority);
        }
        $this->game->activate(1, $theirs, 0);
        $this->settle();
        $this->assertSame([20, 23, GameObject::GRAVEYARD], [$this->life(0), $this->life(1), $this->zone($theirs)]);
    }

    public function testGivenManaPays(): void
    {
        $bear = $this->made(0, 'Creature');
        [$forest] = $this->lands(0, 'Forest', 1);
        $spell = $this->inHand('Sorcery', 'You gain 1 life.', ['manaCost' => '{U}{G}']);
        $this->assertFalse($this->game->canCast(0, $spell));
        $this->play('Enchantment', 'Creatures you control have "{T}: Add one mana of any color."');
        $this->game->cast(0, $spell);
        $this->assertTrue($this->game->objects[$bear]->tapped && $this->game->objects[$forest]->tapped);
        $this->settle();
        $this->assertSame(21, $this->life(0));
        // A basic land keeps its own mana ability.
        $this->newGame();
        [$forest] = $this->lands(0, 'Forest', 1);
        $this->play('Enchantment — Aura', "Enchant land\nEnchanted land has \"{T}: Add one mana of any color.\"", ["o:{$forest}"]);
        $this->assertContains('G', $this->game->objects[$forest]->definition()->manaAbility['colors']);
        $this->assertTrue($this->game->canCast(0, $this->inHand('Sorcery', 'You gain 1 life.', ['manaCost' => '{U}'])));
    }

    public function testUntilEndOfTurn(): void
    {
        $bear = $this->made(0, 'Creature');
        $other = $this->made(0, 'Creature');
        $trick = 'Until end of turn, target creature gets +1/+0 and gains "When this creature dies, draw a card."';
        $this->play('Instant', $trick, ["o:{$bear}"]);
        $this->play('Instant', $trick, ["o:{$other}"]);
        $this->assertSame(3, $this->game->power($this->game->objects[$bear]));
        $hand = $this->handSize();
        $this->play('Instant', 'Destroy target creature.', ["o:{$bear}"]);
        $this->assertSame($hand + 1, $this->handSize());

        $this->passUntil(Step::PrecombatMain, 3);
        $hand = $this->handSize();
        $this->play('Instant', 'Destroy target creature.', ["o:{$other}"]);
        $this->assertSame($hand, $this->handSize(), 'That turn is over.');
    }

    public function testWhatEntersHasItAtOnceAndTokensHaveTheirOwn(): void
    {
        $this->made(0, 'Enchantment', 'Creatures you control have "When this creature enters, you gain 2 life."');
        $this->play('Creature', '');
        $this->assertSame(22, $this->life(0));

        $this->newGame();
        $this->play('Sorcery', 'Create two 1/1 green Saproling creature tokens. They have "{0}, Sacrifice this token: You gain 1 life."');
        $tokens = array_values(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isToken()));
        $this->assertCount(2, $tokens);
        $this->game->activate(0, $tokens[0]->id, 0);
        $this->settle();
        $this->assertSame([21, 1], [$this->life(0), count(array_filter($this->game->permanents(0), fn (GameObject $o) => $o->definition()->isToken()))]);
    }

    public function testATamperedAbilityIsRefused(): void
    {
        $bear = $this->made(0, 'Creature');
        $this->play('Enchantment', 'Creatures you control have "Whenever this creature attacks, draw a card."');
        $saved = $this->saved();
        foreach ($saved['objects'] as $key => $object) {
            if ($object['id'] === $bear) {
                $this->assertSame(['Whenever this creature attacks, draw a card.'], $object['given']);
                $saved['objects'][$key]['given'] = [['win']];
            }
        }
        $this->expectException(GameException::class);
        Game::fromArray($saved);
    }
}
