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
use MTGPocket\Tutorial\PracticeBot;

/**
 * Copies as cards describe them: tokens, what enters as a copy, what becomes one, and populate.
 *
 * @covers \MTGPocket\Game\CopyText
 * @covers \MTGPocket\Game\Copies
 * @covers \MTGPocket\Game\Effects\TokenEffects
 */
final class CopyTextTest extends GameTestCase
{
    private const string CLONE = 'You may have Clone enter as a copy of any creature on the battlefield';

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
        $card = $more + ['name' => 'Copy Fixture '.++$made, 'type' => $type, 'text' => $text, 'manaCost' => '{0}'] + (str_contains($type, 'Creature') ? ['power' => '2', 'toughness' => '2'] : []);
        $this->assertSame([], (new CardDefinition($card))->unsupported, $text);

        return $this->game->addCard($seat, $card, $zone)->id;
    }

    private function bear(int $seat, string $name = 'Bear', string $text = '', array $more = [], string $type = 'Creature — Bear', string $zone = GameObject::BATTLEFIELD): int
    {
        return $this->made($seat, $type, $text, $more + ['name' => $name, 'colors' => ['G'], 'manaCost' => '{1}{G}'], $zone);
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

    /** Casts a free spell with a text, and resolves it. */
    private function does(string $text, array $targets = [], int $x = 0, array $more = [], string $type = 'Sorcery'): int
    {
        $id = $this->made(0, $type, $text, $more, GameObject::HAND);
        $this->game->cast(0, $id, $x, array_map(fn (int $target) => "o:{$target}", $targets));
        $this->settle();

        return $id;
    }

    /** Casts a free Clone with an exception, and has it copy something. */
    private function clones(?int $what, string $text = self::CLONE.'.', int $x = 0, string $type = 'Creature — Shapeshifter', array $more = []): GameObject
    {
        $id = $this->does($text, [], $x, $more + ['name' => 'Clone', 'power' => '0', 'toughness' => '0'], $type);
        $this->answer($what);

        return $this->game->objects[$id];
    }

    private function answer(?int $what, int $seat = 0): void
    {
        $this->assertSame('pick', $this->game->decision($seat));
        $this->game->choosePick($seat, $this->game->choiceAwaiting()['id'], $what);
        $this->settle();
    }

    /** @return GameObject[] A player's tokens, the oldest first. */
    private function tokens(int $seat): array
    {
        return array_values(array_filter($this->game->permanents($seat), fn (GameObject $o) => $o->definition()->isToken()));
    }

    /** What something is, briefly: `Bear 2/2 G Creature — Bear`. */
    private function is(GameObject|int $object): string
    {
        $object = is_int($object) ? $this->game->objects[$object] : $object;
        $card = $object->definition();

        return implode(' ', array_filter([$card->name, $this->game->isCreature($object) ? "{$this->game->power($object)}/{$this->game->toughness($object)}" : '', implode($card->colors), $card->typeLine]));
    }

    private function rejects(callable $call): void
    {
        $before = $this->game->toArray();
        try {
            $call();
            $this->fail('An illegal answer was taken.');
        } catch (GameException) {
            $this->assertSame($before, $this->game->toArray());
        }
    }

    /** @dataProvider exceptions */
    public function testHowACopyDiffers(string $except, string $expected, array $keywords = []): void
    {
        $bear = $this->bear(1, 'Ayula', 'Vigilance', [], 'Legendary Creature — Bear');
        $this->does("Create a token that's a copy of target creature, except {$except}.", [$bear]);
        [$token] = $this->tokens(0);
        $this->assertSame($expected, $this->is($token));
        foreach (['vigilance', ...$keywords] as $keyword) {
            $this->assertTrue($this->game->hasKeyword($token, $keyword), $keyword);
        }
        $this->assertSame('Ayula 2/2 G Legendary Creature — Bear', $this->is($bear), 'The original is as it was.');
    }

    public static function exceptions(): array
    {
        return [
            ["it isn't legendary", 'Ayula 2/2 G Creature — Bear'],
            ["it's not legendary and it has flying", 'Ayula 2/2 G Creature — Bear', ['flying']],
            ["it's a 1/1 green Frog", 'Ayula 1/1 G Legendary Creature — Frog'],
            ["it's a 5/5 black Demon", 'Ayula 5/5 B Legendary Creature — Demon'],
            ["it's a 4/4 Hero in addition to its other types", 'Ayula 4/4 G Legendary Creature — Bear Hero'],
            ["it's a 1/1 red Balloon creature in addition to its other colors and types and it has flying and haste", 'Ayula 1/1 GR Legendary Creature — Bear Balloon', ['flying', 'haste']],
            ["it's an artifact in addition to its other types", 'Ayula 2/2 G Legendary Artifact Creature — Bear'],
            ["its name is Mishra's Warform and it's a 4/4 Construct artifact creature in addition to its other types", "Mishra's Warform 4/4 G Legendary Artifact Creature — Bear Construct"],
            ['it enters with two additional +1/+1 counters on it', 'Ayula 4/4 G Legendary Creature — Bear'],
        ];
    }

    /** @dataProvider unread */
    public function testWhatIsNotUnderstoodStaysUnread(string $text, string $type = 'Sorcery'): void
    {
        $this->assertNotSame([], self::reads($text, $type)->unsupported);
    }

    public static function unread(): array
    {
        return [
            ["Create a token that's a copy of target creature, except it's bigger."],
            ["Create a token that's a copy of target creature, except it's a Frog and it glows."],
            ["Create a token that's a copy of target player."],
            ["Create a token that's a copy of that creature."],
            ['Until end of turn, it becomes a copy of target creature.'],
            ['You may have Zorp enter as a copy of any creature that owes you money.', 'Creature'],
            ['You may have Zorp enter as a copy of any creature on the battlefield, except it has this ability.', 'Creature'],
            ['Whenever a creature an opponent controls dies, exile it.', 'Creature'],
        ];
    }

    public function testATokenCopiesWhatIsPrintedAndNothingElse(): void
    {
        $bear = $this->bear(0);
        $this->game->objects[$bear]->addCounters('+1/+1', 3);
        $this->does("Create two tapped tokens that are copies of target creature you control. They gain haste.\nDraw a card.", [$bear]);
        $this->assertCount(2, $this->tokens(0));
        foreach ($this->tokens(0) as $token) {
            $this->assertSame('Bear 2/2 G Creature — Bear', $this->is($token));
            $this->assertTrue($token->tapped);
            $this->assertTrue($this->game->hasKeyword($token, 'haste'));
        }
    }

    public function testCopiesOfWhatATriggerIsAbout(): void
    {
        $this->made(0, 'Enchantment', "Whenever a nontoken creature you control enters, create a token that's a copy of that creature, except it isn't legendary.");
        $this->does('', [], 0, ['name' => 'Ayula', 'type' => 'Legendary Creature — Bear', 'power' => '3', 'toughness' => '3'], 'Legendary Creature — Bear');
        $this->assertSame(['Ayula 3/3 Creature — Bear'], array_map(fn (GameObject $o) => $this->is($o), $this->tokens(0)), 'The token does not copy itself again.');
    }

    public function testACopyOfWhatDied(): void
    {
        $this->made(0, 'Enchantment', "Whenever another creature dies, create a token that's a copy of that creature.");
        $bear = $this->bear(1);
        $this->does('Destroy target creature.', [$bear]);
        $this->assertSame(['Bear 2/2 G Creature — Bear'], array_map(fn (GameObject $o) => $this->is($o), $this->tokens(0)));
    }

    public function testACreatureCopiesItselfOnceAsItDies(): void
    {
        $id = $this->made(0, 'Creature — Sphinx', "When Sphinx dies, if it isn't a token, create a token that's a copy of it.", ['name' => 'Sphinx']);
        $this->does('Destroy target creature.', [$id]);
        [$token] = $this->tokens(0);
        $this->assertSame('Sphinx 2/2 Creature — Sphinx', $this->is($token));
        $this->does('Destroy target creature.', [$token->id]);
        $this->assertSame([], $this->tokens(0));
    }

    public function testACopyOfTheCardJustExiled(): void
    {
        $bear = $this->bear(1, zone: GameObject::GRAVEYARD);
        $this->does("Exile target creature card from a graveyard. Create a token that's a copy of that card, except it's a 5/5 black Demon.", [$bear]);
        $this->assertSame(GameObject::EXILE, $this->zone($bear));
        $this->assertSame('Bear 5/5 B Creature — Demon', $this->is($this->tokens(0)[0]));
    }

    public function testOneCopyForEach(): void
    {
        $this->does('Create a 1/1 white Soldier creature token and a 3/3 green Beast creature token.');
        $this->bear(0);
        $this->does("For each creature token you control, create a token that's a copy of that creature.");
        $names = array_map(fn (GameObject $o) => $o->name(), $this->tokens(0));
        sort($names);
        $this->assertSame(['Beast Token', 'Beast Token', 'Soldier Token', 'Soldier Token'], $names);
    }

    public function testATokenCopyOfAnAuraEntersAttached(): void
    {
        $bear = $this->bear(0);
        $aura = $this->does("Enchant creature\nEnchanted creature gets +1/+1.", [$bear], 0, ['name' => 'Strength'], 'Enchantment — Aura');
        $this->does("Create a token that's a copy of target enchantment.", [$aura]);
        $this->assertSame($bear, $this->tokens(0)[0]->attachedTo);
        $this->assertSame('Bear 4/4 G Creature — Bear', $this->is($bear));
    }

    public function testAnEquipmentCopiesTheCreatureThatWearsIt(): void
    {
        $bear = $this->bear(0, 'Ayula', '', [], 'Legendary Creature — Bear');
        $helm = $this->made(0, 'Artifact — Equipment', "{0}: Create a token that's a copy of equipped creature, except the token isn't legendary. That token gains haste.\nEquip {0}");
        $this->game->objects[$helm]->attachedTo = $bear;
        $this->game->activate(0, $helm, 0);
        $this->settle();
        $this->assertSame('Ayula 2/2 G Creature — Bear', $this->is($this->tokens(0)[0]));
        $this->assertTrue($this->game->hasKeyword($this->tokens(0)[0], 'haste'));
    }

    public function testPopulateAsksWhichToken(): void
    {
        $this->does('Populate.');
        $this->assertNull($this->game->choiceAwaiting(), 'With no token there is nothing to populate.');
        $this->does('Create a 1/1 white Soldier creature token, then populate.');
        $this->assertCount(2, $this->tokens(0), 'The only token needs no choice.');
        $this->does('Create a 3/3 green Beast creature token.');
        $this->does('Populate. You gain 2 life.');
        [$soldier, , $beast] = $this->tokens(0);
        $choice = $this->game->choiceAwaiting();
        $this->assertSame(['populate', false, 3], [$choice['why'], $choice['may'], count($choice['cards'])]);
        $this->rejects(fn () => $this->game->choosePick(1, $choice['id'], $beast->id));
        $this->rejects(fn () => $this->game->choosePick(0, $choice['id'] + 1, $beast->id));
        $this->rejects(fn () => $this->game->choosePick(0, $choice['id'], null));
        $this->rejects(fn () => $this->game->choosePick(0, $choice['id'], 99999));
        $life = $this->life(0);
        $this->answer($beast->id);
        $this->assertSame(['Soldier Token', 'Soldier Token', 'Beast Token', 'Beast Token'], array_map(fn (GameObject $o) => $o->name(), $this->tokens(0)));
        $this->assertSame($life + 2, $this->life(0), 'The rest of the spell resolves after the answer.');
    }

    public function testClone(): void
    {
        $bear = $this->bear(1, 'Bear', 'When Bear enters, you gain 3 life.');
        $life = $this->life(0);
        $clone = $this->clones($bear);
        $this->assertSame('Bear 2/2 G Creature — Bear', $this->is($clone));
        $this->assertSame([0, 0], [$clone->controller, $clone->owner]);
        $this->assertSame($life + 3, $this->life(0), 'What it enters as triggers.');
        $this->does('Destroy target creature.', [$clone->id]);
        $this->assertSame('Clone', $this->game->objects[$clone->id]->name(), 'In the graveyard it is itself again.');
    }

    public function testACloneMayCopyNothing(): void
    {
        $this->bear(1);
        $clone = $this->clones(null, type: 'Creature — Shapeshifter', more: ['power' => '1', 'toughness' => '1']);
        $this->assertSame('Clone 1/1 Creature — Shapeshifter', $this->is($clone));
    }

    public function testACloneAloneIsNotAsked(): void
    {
        $id = $this->does(self::CLONE.'.', [], 0, ['name' => 'Clone', 'power' => '0', 'toughness' => '0'], 'Creature — Shapeshifter');
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($id));
    }

    public function testACopyOfACopyKeepsItsDifferences(): void
    {
        $this->lands(0, 'Forest', 2);
        $bear = $this->bear(1);
        $first = $this->clones($bear, self::CLONE.", except it's 7/7.");
        $second = $this->clones($first->id, self::CLONE.', except it enters with X additional +1/+1 counters on it.', 2, more: ['manaCost' => '{X}']);
        $this->assertSame('Bear 9/9 G Creature — Bear', $this->is($second));
    }

    public function testACloneWithAnAbilityOfItsOwn(): void
    {
        $bear = $this->bear(1);
        $image = $this->clones($bear, self::CLONE.', except it\'s an Illusion in addition to its other types and it has "When this creature becomes the target of a spell or ability, sacrifice it."');
        $this->assertSame('Bear 2/2 G Creature — Bear Illusion', $this->is($image));
        $this->does('Target creature gets +1/+1 until end of turn.', [$image->id]);
        $this->assertSame(GameObject::GRAVEYARD, $this->zone($image->id));
    }

    public function testACloneOfACardInAGraveyard(): void
    {
        $bear = $this->bear(1, zone: GameObject::GRAVEYARD);
        $land = $this->made(1, 'Land', '{T}: Add {G}.', zone: GameObject::GRAVEYARD);
        $id = $this->does('You may have Double enter as a copy of any creature card in a graveyard.', [], 0, ['name' => 'Double', 'power' => '0', 'toughness' => '0'], 'Creature — Shapeshifter');
        $cards = $this->game->choiceAwaiting()['cards'];
        $this->assertContains($bear, $cards);
        $this->assertNotContains($land, $cards);
        $this->answer($bear);
        $this->assertSame('Bear 2/2 G Creature — Bear', $this->is($id));
    }

    public function testOnlyWhatFitsIsOffered(): void
    {
        [$mine, $theirs] = [$this->bear(0), $this->bear(1)];
        $rock = $this->made(0, 'Artifact');
        $this->does('You may have Thief enter as a copy of an artifact or creature you control.', [], 0, ['name' => 'Thief'], 'Creature — Shapeshifter');
        $this->assertEqualsCanonicalizing([$mine, $rock], $this->game->choiceAwaiting()['cards']);
        $this->rejects(fn () => $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $theirs));
    }

    public function testACloneOnlyUnderItsCondition(): void
    {
        $this->bear(1);
        $id = $this->does('Raid — If you attacked this turn, you may have Raider enter as a copy of any creature on the battlefield.', [], 0, ['name' => 'Raider'], 'Creature — Pirate');
        $this->assertNull($this->game->choiceAwaiting());
        $this->assertSame('Raider 2/2 Creature — Pirate', $this->is($id));
    }

    public function testALandEntersTappedAsACopy(): void
    {
        $land = $this->made(1, 'Land — Gate', '{T}: Add {R}.', ['name' => 'Red Gate']);
        $id = $this->made(0, 'Land', 'You may have Vesuva enter tapped as a copy of any land on the battlefield.', ['name' => 'Vesuva'], GameObject::HAND);
        $this->game->playLand(0, $id);
        $this->restore();
        $this->answer($land);
        $this->assertSame('Red Gate Land — Gate', $this->is($id));
        $this->assertTrue($this->game->objects[$id]->tapped);
    }

    public function testACopiedLandStillAsksForItsLife(): void
    {
        $shock = $this->made(1, 'Land — Forest', "({T}: Add {G}.)\nAs Shock enters, you may pay 2 life. If you don't, it enters tapped.", ['name' => 'Shock']);
        $this->game->chooseEntryLife(1, $this->game->choiceAwaiting()['id'], 'decline');
        $id = $this->made(0, 'Land', 'You may have Vesuva enter as a copy of any land on the battlefield.', ['name' => 'Vesuva'], GameObject::HAND);
        $this->game->playLand(0, $id);
        $this->game->choosePick(0, $this->game->choiceAwaiting()['id'], $shock);
        $this->restore();
        $this->assertSame('entry_life', $this->game->decision(0));
        $this->game->chooseEntryLife(0, $this->game->choiceAwaiting()['id'], 'pay');
        $this->assertSame(18, $this->life(0));
        $this->assertFalse($this->game->objects[$id]->tapped);
        $this->assertSame('Shock', $this->game->objects[$id]->name());
    }

    public function testACopiedAuraAsksWhatItEnchants(): void
    {
        [$mine, $theirs] = [$this->bear(0), $this->bear(1)];
        $aura = $this->does("Enchant creature\nEnchanted creature gets +2/+2.", [$theirs], 0, ['name' => 'Strength'], 'Enchantment — Aura');
        $id = $this->does('You may have Copy Enchantment enter as a copy of any enchantment on the battlefield.', [], 0, ['name' => 'Copy Enchantment'], 'Enchantment');
        $this->answer($aura);
        $this->assertSame('enchant', $this->game->choiceAwaiting()['why']);
        $this->answer($mine);
        $this->assertSame($mine, $this->game->objects[$id]->attachedTo);
        $this->assertSame('Bear 4/4 G Creature — Bear', $this->is($mine));
    }

    public function testAReturnedCloneIsAskedWithinTheAbility(): void
    {
        $bear = $this->bear(1);
        $clone = $this->made(0, 'Creature — Shapeshifter', self::CLONE.'.', ['name' => 'Clone'], GameObject::GRAVEYARD);
        $life = $this->life(0);
        $this->does('Return target creature card from your graveyard to the battlefield. You gain 1 life.', [$clone]);
        $this->answer($bear);
        $this->assertSame('Bear 2/2 G Creature — Bear', $this->is($clone));
        $this->assertSame($life + 1, $this->life(0));
    }

    public function testBecomingACopyUntilEndOfTurn(): void
    {
        $mirror = $this->made(0, 'Artifact', '{0}: Mirror becomes a copy of target creature until end of turn.', ['name' => 'Mirror']);
        $bear = $this->bear(1);
        $this->game->activate(0, $mirror, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame('Bear 2/2 G Creature — Bear', $this->is($mirror));
        $this->assertSame([], $this->game->objects[$mirror]->definition()->activated);
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame('Mirror Artifact', $this->is($mirror));
    }

    public function testBecomingACopyThatKeepsTheAbility(): void
    {
        $stage = $this->made(0, 'Land', "{T}: Add {C}.\n{0}: Stage becomes a copy of target land, except it has this ability.", ['name' => 'Stage']);
        [$gate, $other] = [$this->made(1, 'Land — Gate', '{T}: Add {R}.', ['name' => 'Red Gate']), $this->made(1, 'Land — Desert', '{T}: Add {W}.', ['name' => 'Dune'])];
        foreach ([[$gate, 'Red Gate Land — Gate'], [$other, 'Dune Land — Desert']] as [$land, $expected]) {
            $this->game->activate(0, $stage, 0, ["o:{$land}"]);
            $this->settle();
            $this->assertSame($expected, $this->is($stage));
        }
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame('Dune Land — Desert', $this->is($stage), 'It stays one.');
    }

    public function testAChangeUntilEndOfTurnOverOneThatLasts(): void
    {
        $id = $this->made(0, 'Artifact', "{0}: Relic becomes a copy of target creature until end of turn, except it has this ability.\n{0}: Relic becomes a copy of target artifact, except it has \"{0}: This artifact becomes a copy of target creature until end of turn.\"", ['name' => 'Relic']);
        [$rock, $bear] = [$this->made(1, 'Artifact', '', ['name' => 'Rock']), $this->bear(1)];
        $this->game->activate(0, $id, 1, ["o:{$rock}"]);
        $this->settle();
        $this->game->activate(0, $id, 0, ["o:{$bear}"]);
        $this->settle();
        $this->assertSame('Bear 2/2 G Creature — Bear', $this->is($id));
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame('Rock Artifact', $this->is($id));
    }

    public function testBecomingACopyOfWhatEntered(): void
    {
        $id = $this->made(0, 'Creature — Shapeshifter', 'Whenever another creature you control enters, you may have Doppel become a copy of that creature until end of turn, except its name is Doppel and it has flying.', ['name' => 'Doppel']);
        $this->does('', [], 0, ['name' => 'Giant', 'power' => '6', 'toughness' => '6'], 'Creature — Giant');
        $this->assertSame('optional_cost', $this->game->decision(0));
        $this->game->chooseOptional(0, 'optional_cost', $this->game->choiceAwaiting()['id'], 'accept');
        $this->settle();
        $this->assertSame('Doppel 6/6 Creature — Giant', $this->is($id));
        $this->assertTrue($this->game->hasKeyword($this->game->objects[$id], 'flying'));
    }

    public function testEveryOtherCreatureBecomesACopy(): void
    {
        [$mine, $theirs, $giant] = [$this->bear(0), $this->bear(1), $this->made(1, 'Creature — Giant', 'Trample', ['name' => 'Giant', 'power' => '6', 'toughness' => '6'])];
        $this->game->objects[$theirs]->addCounters('+1/+1', 1);
        $this->does('Each other creature becomes a copy of target nonlegendary creature until end of turn.', [$giant]);
        $this->assertSame(['Giant 6/6 Creature — Giant', 'Giant 7/7 Creature — Giant'], [$this->is($mine), $this->is($theirs)]);
        $this->assertFalse($this->game->objects[$giant]->isCopying());
        $this->passUntil(Step::Upkeep, 2);
        $this->assertSame('Bear 3/3 G Creature — Bear', $this->is($theirs));
    }

    public function testATokenThatBecomesACopyIsStillAToken(): void
    {
        $this->does('Create a 1/1 white Soldier creature token.');
        $giant = $this->made(1, 'Creature — Giant', '', ['name' => 'Giant']);
        $this->does('Each other creature becomes a copy of target creature.', [$giant]);
        [$token] = $this->tokens(0);
        $this->assertSame('Giant', $token->name());
        $this->assertFalse($this->game->objects[$giant]->definition()->isToken());
        $second = $this->clones($token->id);
        $this->assertFalse($second->definition()->isToken(), 'Being a token is not copied.');
    }

    public function testCopiesOfCopiesStopAtTheMostTokensAPlayerMayHave(): void
    {
        for ($n = 0; $n < 98; $n++) {
            $this->made(0, 'Creature — Tribble', '', ['name' => 'Tribble', 'power' => '1', 'toughness' => '1', 'token' => true]);
        }
        $bear = $this->bear(0);
        $tokens = fn (): int => count(array_filter($this->game->permanents(0), fn (GameObject $permanent) => $permanent->definition()->isToken()));
        $this->does('Create three tokens that are copies of target creature.', [$bear]);
        $this->assertSame(Game::MOST_TOKENS, $tokens());
        $this->does("Create a token that's a copy of target creature.", [$bear]);
        $this->assertSame(Game::MOST_TOKENS, $tokens());
        $this->assertStringContainsString("can't have more than", json_encode($this->game->log, JSON_UNESCAPED_SLASHES));
    }

    public function testASavedChoiceIsChecked(): void
    {
        $this->bear(1);
        $this->does(self::CLONE.'.', [], 0, ['name' => 'Clone'], 'Creature — Shapeshifter');
        $good = $this->saved();
        foreach ([['id' => 0], ['seat' => 5], ['cards' => []], ['cards' => [99999]], ['why' => 'populate'], ['may' => 'yes'], ['object' => 99999], ['then' => ['type' => 'draw']]] as $bad) {
            try {
                Game::fromArray(['pendingChoice' => $bad + $good['pendingChoice']] + $good);
                $this->fail('Loaded '.json_encode($bad));
            } catch (GameException $e) {
                $this->assertStringContainsString('Invalid saved', $e->getMessage());
            }
        }
    }

    public function testThePracticeBotCopiesTheBest(): void
    {
        $this->bear(0);
        $giant = $this->made(1, 'Creature — Giant', '', ['name' => 'Giant', 'power' => '6', 'toughness' => '6']);
        $id = $this->does(self::CLONE.'.', [], 0, ['name' => 'Clone'], 'Creature — Shapeshifter');
        $this->assertTrue(PracticeBot::act($this->game, 0));
        $this->assertSame($this->is($giant), $this->is($id));
    }
}
