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

namespace MTGPocket\Tests\Server;

use MTGPocket\Cards\BasicLands;
use MTGPocket\Game\GameException;
use MTGPocket\Game\Mana\ManaCost;
use MTGPocket\Server\MatchRoomManager;
use MTGPocket\Server\SessionMint;
use MTGPocket\Storage\SqliteStore;
use MTGPocket\Tests\StorageTestCase;

/** Whole games, played with nothing but what a screen is shown. */
final class ArenaPlayTest extends StorageTestCase
{
    /** Name => cost, type, text, power/toughness. One card for each kind of question. */
    private const array CARDS = [
        'Llanowar Elves' => ['{G}', 'Creature — Elf Druid', '{T}: Add {G}.', '1/1'],
        'Rampant Growth' => ['{1}{G}', 'Sorcery', 'Search your library for a basic land card, put that card onto the battlefield tapped, then shuffle.', null],
        'Cultivate' => ['{2}{G}', 'Sorcery', 'Search your library for up to two basic land cards, reveal those cards, put one onto the battlefield tapped and the other into your hand, then shuffle.', null],
        'Blaze' => ['{X}{R}', 'Sorcery', 'Blaze deals X damage to any target.', null],
        'Burst Lightning' => ['{R}', 'Instant', "Kicker {4} (You may pay an additional {4} as you cast this spell.)\nBurst Lightning deals 2 damage to any target. If this spell was kicked, it deals 4 damage instead.", null],
        'Abrade' => ['{1}{R}', 'Instant', "Choose one —\n• Abrade deals 3 damage to target creature.\n• Destroy target artifact.", null],
        'Prodigal Pyromancer' => ['{2}{R}', 'Creature — Human Wizard', '{T}: Prodigal Pyromancer deals 1 damage to any target.', '1/1'],
        'Flametongue Kavu' => ['{3}{R}', 'Creature — Kavu', 'When Flametongue Kavu enters, it deals 4 damage to target creature.', '4/2'],
        'Mogg Fanatic' => ['{R}', 'Creature — Goblin', 'Sacrifice Mogg Fanatic: It deals 1 damage to any target.', '1/1'],
        'Bonesplitter' => ['{1}', 'Artifact — Equipment', "Equipped creature gets +2/+0.\nEquip {1}", null],
        'Garruk Wildspeaker' => ['{2}{G}{G}', 'Legendary Planeswalker — Garruk', "+1: Untap two target lands.\n−1: Create a 3/3 green Beast creature token.\n−4: Creatures you control get +3/+3 and gain trample until end of turn.", null, 3],
        'Colossal Dreadmaw' => ['{4}{G}{G}', 'Creature — Dinosaur', 'Trample', '6/6'],
        'Wolfir Silverheart' => ['{3}{G}{G}', 'Creature — Wolf Warrior', "Soulbond (You may pair this creature with another unpaired creature when either enters. They remain paired for as long as you control both of them.)\nAs long as Wolfir Silverheart is paired with another creature, each of those creatures gets +4/+4.", '4/4'],
        'Opt' => ['{U}', 'Instant', "Scry 1.\nDraw a card.", null],
        'Consider' => ['{U}', 'Instant', "Surveil 1.\nDraw a card.", null],
        'Merfolk Looter' => ['{1}{U}', 'Creature — Merfolk Rogue', '{T}: Draw a card, then discard a card.', '1/1'],
        'Mulldrifter' => ['{4}{U}', 'Creature — Elemental', "Flying\nWhen Mulldrifter enters, draw two cards.\nEvoke {2}{U}", '2/2'],
        'Fact or Fiction' => ['{3}{U}', 'Instant', 'Reveal the top five cards of your library. An opponent separates those cards into two piles. Put one pile into your hand and the other into your graveyard.', null],
        'Clone' => ['{3}{U}', 'Creature — Shapeshifter', 'You may have Clone enter as a copy of any creature on the battlefield.', '0/0'],
        'Counterspell' => ['{U}{U}', 'Instant', 'Counter target spell.', null],
        'Diabolic Edict' => ['{1}{B}', 'Instant', 'Target player sacrifices a creature of their choice.', null],
        'Mind Rot' => ['{2}{B}', 'Sorcery', 'Target player discards two cards.', null],
        'Gravedigger' => ['{3}{B}', 'Creature — Zombie', 'When Gravedigger enters, you may return target creature card from your graveyard to your hand.', '2/2'],
        'Tetsuko Umezawa, Fugitive' => ['{1}{U}', 'Legendary Creature — Human Rogue', "Creatures you control with power or toughness 1 or less can't be blocked.", '1/3'],
        'Village Rites' => ['{B}', 'Instant', "As an additional cost to cast this spell, sacrifice a creature.\nDraw two cards.", null],
        'Eaten Alive' => ['{B}', 'Sorcery', "As an additional cost to cast this spell, sacrifice a creature or pay {3}{B}.\nExile target creature or planeswalker.", null],
        'Thrill of Possibility' => ['{1}{R}', 'Instant', "As an additional cost to cast this spell, discard a card.\nDraw two cards.", null],
        'Smuggler\'s Copter' => ['{2}', 'Artifact — Vehicle', "Flying\nWhenever Smuggler's Copter attacks or blocks, you may draw a card. If you do, discard a card.\nCrew 1", '3/3'],
        'Warded Horror' => ['{2}{B}', 'Creature — Horror', 'Ward—Discard a card.', '3/3'],
        'Vampire Nighthawk' => ['{1}{B}{B}', 'Creature — Vampire Shaman', "Flying\nDeathtouch\nLifelink", '2/3'],
    ];

    private const array RED_GREEN = ['Llanowar Elves', 'Rampant Growth', 'Cultivate', 'Blaze', 'Burst Lightning', 'Abrade', 'Prodigal Pyromancer', 'Flametongue Kavu', 'Mogg Fanatic', 'Bonesplitter', 'Garruk Wildspeaker', 'Colossal Dreadmaw', 'Wolfir Silverheart', 'Thrill of Possibility', 'Smuggler\'s Copter'];
    private const array BLUE_BLACK = ['Opt', 'Consider', 'Merfolk Looter', 'Mulldrifter', 'Fact or Fiction', 'Clone', 'Counterspell', 'Diabolic Edict', 'Mind Rot', 'Gravedigger', 'Tetsuko Umezawa, Fugitive', 'Vampire Nighthawk', 'Bonesplitter', 'Village Rites', 'Eaten Alive', 'Warded Horror'];

    private SqliteStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new SqliteStore($this->directory.DIRECTORY_SEPARATOR.'play.sqlite');
    }

    /** A server that was just started: it knows only what the store has. */
    private function rooms(string $seed = ''): MatchRoomManager
    {
        $count = 0;

        return new MatchRoomManager($this->store, new SessionMint($this->store), null, null, static function () use (&$count, $seed): string {
            return md5($seed.$count++);
        });
    }

    /** @return iterable<string, array{int, bool}> */
    public static function games(): iterable
    {
        foreach (range(1, (int) (getenv('ARENA_GAMES') ?: 4)) as $seed) {
            yield "game {$seed}, casual rules" => [$seed, false];
            yield "game {$seed}, strict rules" => [$seed, true];
        }
    }

    /** @dataProvider games */
    public function testPracticeGameCanBePlayedToItsEnd(int $seed, bool $strict): void
    {
        $rooms = $this->rooms("practice {$seed}");
        $created = $rooms->createMatch(['practice' => true, 'rulesStrict' => $strict, 'seats' => [['id' => 'alice', 'name' => 'Alice']]]);

        $view = $this->play($rooms, $created['matchId'], ['alice' => new ScreenPlayer($seed)]);

        self::assertContains($view['winner'], [0, 1], implode("\n", $view['recentLog']));
    }

    /** @dataProvider games */
    public function testTwoPlayersCanAnswerEveryQuestion(int $seed, bool $strict): void
    {
        $rooms = $this->rooms("two {$seed}");
        $created = $rooms->createMatch(['rulesStrict' => $strict, 'seats' => [
            ['id' => 'alice', 'name' => 'Alice', 'cards' => self::deck(self::RED_GREEN, ['Forest', 'Mountain'])],
            ['id' => 'd:123456789012345678', 'name' => 'Bob', 'cards' => self::deck(self::BLUE_BLACK, ['Island', 'Swamp'])],
        ]]);

        $view = $this->play($rooms, $created['matchId'], ['alice' => new ScreenPlayer($seed), 'd:123456789012345678' => new ScreenPlayer($seed + 1000)], restart: true);

        self::assertContains($view['winner'], [0, 1], implode("\n", $view['recentLog']));
    }

    /**
     * @param array<string, ScreenPlayer> $players
     *
     * @return array<string, mixed> The last view.
     */
    private function play(MatchRoomManager $rooms, string $matchId, array $players, bool $restart = false): array
    {
        $refused = 0;
        for ($moves = 0; $moves < 3000; $moves++) {
            if ($restart && $moves % 37 === 36) {
                $rooms = $this->rooms();
            }
            $moved = false;
            foreach ($players as $id => $player) {
                $view = $rooms->view($matchId, $id);
                if ($view['stage'] === 'over') {
                    return $view;
                }
                foreach ($view['players'] as $other) {
                    self::assertSame($other['seat'] === $view['viewerSeat'], array_key_exists('hand', $other), 'Only your own hand is shown.');
                }
                foreach ($view['recentEvents'] as $event) {
                    $hidden = $event['type'] === 'move' && array_diff([$event['from'], $event['to']], ['library', 'hand', 'outside']) === [];
                    self::assertSame(! $hidden || $event['seat'] === $view['viewerSeat'], ! $hidden || array_key_exists('id', $event), "Which card another player drew is their secret.");
                }
                $command = $player->move($view);
                if ($command === null) {
                    continue;
                }
                $moved = true;
                try {
                    // As it comes from a screen: through JSON.
                    $answer = $rooms->handleCommand($matchId, $id, json_decode(json_encode($command, JSON_THROW_ON_ERROR), true));
                    self::assertGreaterThanOrEqual($view['seq'], $answer['view']['seq']);
                    $refused = 0;
                } catch (GameException $e) {
                    if (getenv('ARENA_GAMES')) {
                        fwrite(STDERR, "\n{$view['prompt']['decision']}: {$e->getMessage()} ".json_encode($command));
                    }
                    self::assertLessThan(25, ++$refused, "{$view['prompt']['id']}: {$e->getMessage()}\n".json_encode([$command, $view['prompt']]));
                }

                break;
            }
            self::assertTrue($moved, 'Somebody has to be asked something: '.json_encode([$view['waitingOn'], $view['decision'], $view['prompt']]));
        }
        self::fail('The game never ended: '.implode("\n", $view['recentLog']));
    }

    /**
     * @param string[] $names
     * @param string[] $lands
     *
     * @return array[]
     */
    private static function deck(array $names, array $lands): array
    {
        $deck = [];
        foreach ($lands as $land) {
            array_push($deck, ...array_fill(0, 8, BasicLands::card(BasicLands::key($land))));
        }
        foreach ($names as $name) {
            [$cost, $type, $text, $stats] = self::CARDS[$name];
            [$power, $toughness] = $stats === null ? [null, null] : explode('/', $stats);
            preg_match_all('/[WUBRG]/', $cost, $colors);
            array_push($deck, ...array_fill(0, 2, array_filter([
                'uuid' => 'test:'.strtolower($name), 'name' => $name, 'rarity' => 'common', 'manaCost' => $cost, 'type' => $type, 'text' => $text,
                'power' => $power, 'toughness' => $toughness, 'loyalty' => isset(self::CARDS[$name][4]) ? (string) self::CARDS[$name][4] : null,
                'colors' => array_values(array_unique($colors[0])), 'manaValue' => (float) ManaCost::parse($cost)->manaValue(),
            ], fn (mixed $value) => $value !== null)));
        }

        return $deck;
    }
}
