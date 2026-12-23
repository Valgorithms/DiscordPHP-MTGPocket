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

use MTGPocket\Game\GameObject;
use MTGPocket\Game\Step;

/**
 * Equipment and Auras that are attached and unattached by an effect or for a cost.
 *
 * @covers \MTGPocket\Game\AttachText
 * @covers \MTGPocket\Game\Attaching
 * @covers \MTGPocket\Game\QuotedText
 */
final class AttachTest extends GameTestCase
{
    private const string BLADE = "Equipped creature gets +3/+2.\nEquip {4}";

    protected function setUp(): void
    {
        parent::setUp();
        $this->newGame();
        $this->lands(0, 'Forest', 8);
    }

    private function gear(string $text = self::BLADE, int $seat = 0, array $more = [], string $zone = GameObject::BATTLEFIELD): int
    {
        return $this->made($seat, 'Artifact — Equipment', $text, $more, $zone);
    }

    private function creature(int $seat = 0, string $type = 'Creature — Elf', string $text = '', array $more = []): int
    {
        return $this->made($seat, $type, $text, $more);
    }

    private function cast(string $text, array $targets = [], string $type = 'Sorcery', array $more = [], int $seat = 0): int
    {
        $card = $this->made($seat, $type, $text, $more, GameObject::HAND);
        $this->game->priority = $seat;
        $this->game->cast($seat, $card, 0, $targets);
        $this->settle();

        return $card;
    }

    private function activate(int $id, array $targets = [], int $index = 0): void
    {
        $this->game->priority = 0;
        $this->game->activate(0, $id, $index, $targets);
        $this->settle();
    }

    private function host(int $gear): ?int
    {
        return $this->game->objects[$gear]->attachedTo;
    }

    private function wear(int $gear, int $host): void
    {
        $this->game->objects[$gear]->attachedTo = $host;
        (fn () => $this->giveAbilities())->call($this->game);
    }

    private function answer(string $option = 'accept'): void
    {
        $asked = $this->game->choiceAwaiting();
        $this->assertSame('optional_cost', $asked['type'] ?? null);
        $this->game->chooseOptional($asked['seat'], 'optional_cost', $asked['id'], $option);
        $this->settle();
    }

    private function pick(int $card): void
    {
        $asked = $this->game->choiceAwaiting();
        $this->assertSame('pick', $asked['type'] ?? null);
        $this->game->choosePick($asked['seat'], $asked['id'], $card);
        $this->settle();
    }

    /** `{T}: Attach target Equipment you control to target creature you control.` */
    public function testATargetGoesToATarget(): void
    {
        $walker = $this->creature(text: '{T}: Attach target Equipment you control to target creature you control.');
        [$elf, $gear] = [$this->creature(), $this->gear()];
        $this->game->objects[$walker]->summoningSick = false;
        $this->activate($walker, ["o:{$gear}", "o:{$elf}"]);

        $this->assertSame($elf, $this->host($gear));
        $this->assertSame(5, $this->game->power($this->game->objects[$elf]));
    }

    /** `Attach target Aura you control to target creature.`: not to one it can't enchant (rule 701.3b). */
    public function testAnAuraStaysWhereItIsWhenItCannotEnchantThat(): void
    {
        [$mine, $theirs] = [$this->creature(), $this->creature(1)];
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature you control\nEnchanted creature gets +1/+1.");
        $this->wear($aura, $mine);
        $this->cast('Attach target Aura you control to target creature.', ["o:{$aura}", "o:{$theirs}"]);

        $this->assertSame($mine, $this->host($aura));

        $other = $this->creature();
        $this->cast('Attach target Aura you control to target creature.', ["o:{$aura}", "o:{$other}"]);

        $this->assertSame($other, $this->host($aura));
    }

    /** `Whenever a legendary creature you control enters, you may attach CARDNAME to it.`: its player is asked. */
    public function testItIsAttachedToWhatEntersWhenItsPlayerWants(): void
    {
        $gear = $this->gear("Whenever a legendary creature you control enters, you may attach CARDNAME to it.\n".self::BLADE);
        $first = $this->cast('', type: 'Legendary Creature — Elf');
        $this->answer('decline');

        $this->assertNull($this->host($gear));

        $second = $this->cast('', type: 'Legendary Creature — Elf');
        $this->answer();

        $this->assertSame($second, $this->host($gear));
        $this->assertNotSame($first, $second);
    }

    /** `Whenever a creature an opponent controls enters, attach this Aura to that creature.` */
    public function testAnAuraMovesToWhatEnters(): void
    {
        $theirs = $this->creature(1);
        $aura = $this->made(0, 'Enchantment — Aura', "Enchant creature\nYou control enchanted creature.\nWhenever a creature an opponent controls enters, attach this Aura to that creature.");
        $this->wear($aura, $theirs);
        $this->passUntil(Step::PrecombatMain, 2);
        $new = $this->cast('', type: 'Creature — Bear', seat: 1);

        $this->assertSame($new, $this->host($aura));
        $this->assertSame(0, $this->game->objects[$new]->controller);
        $this->assertSame(1, $this->game->objects[$theirs]->controller);
    }

    /** `Whenever an Equipment you control enters, you may attach it to target creature you control.` */
    public function testWhatEntersIsAttachedToATarget(): void
    {
        $this->made(0, 'Enchantment', 'Whenever an Equipment you control enters, you may attach it to target creature you control.');
        [$elf] = [$this->creature(), $this->creature()];
        $gear = $this->cast(self::BLADE, type: 'Artifact — Equipment');
        $this->game->chooseTriggerTargets(0, ["o:{$elf}"]);
        $this->settle();
        $this->answer();

        $this->assertSame($elf, $this->host($gear));
    }

    /** `Whenever CARDNAME or another Cat you control enters, attach up to one target Equipment you control to that creature.` */
    public function testATargetIsAttachedToWhatEnters(): void
    {
        [$gear] = [$this->gear(), $this->gear()];
        $this->creature(text: 'Whenever CARDNAME or another Cat you control enters, attach up to one target Equipment you control to that creature.', type: 'Creature — Cat');
        $cat = $this->cast('', type: 'Creature — Cat');
        $this->game->chooseTriggerTargets(0, ["o:{$gear}"]);
        $this->settle();

        $this->assertSame($cat, $this->host($gear));
    }

    /** `Create a … token. You may attach an Equipment you control to it.`: which one is chosen then. */
    public function testOneIsChosenForATokenThatWasMade(): void
    {
        [$gear, $other] = [$this->gear(), $this->gear()];
        $this->cast('Create a 1/1 white Kor Warrior creature token. You may attach an Equipment you control to it.');
        $this->answer();
        $this->pick($other);

        $this->assertNull($this->host($gear));
        $this->assertTrue($this->game->objects[$this->host($other)]->definition()->isToken());
    }

    /** `If it's a Warrior, you may attach an Equipment you control to it.` */
    public function testOnlyWhenTheTargetIsAWarrior(): void
    {
        $text = "Target creature gets +2/+2 until end of turn. If it's a Warrior, you may attach an Equipment you control to it.";
        [$gear, $elf, $warrior] = [$this->gear(), $this->creature(), $this->creature(type: 'Creature — Elf Warrior')];
        $this->cast($text, ["o:{$elf}"], 'Instant');
        $this->assertNull($this->game->choiceAwaiting());
        $this->cast($text, ["o:{$warrior}"], 'Instant');
        $this->answer();

        $this->assertSame($warrior, $this->host($gear));
    }

    /** `If you do, unattach it at the beginning of the next end step.` */
    public function testItComesOffAtTheEndOfTheTurn(): void
    {
        [$gear, $theirs] = [$this->gear(), $this->creature(1)];
        $this->cast('Gain control of target creature until end of turn. Untap that creature. It gains haste until end of turn. You may attach an Equipment you control to that creature. If you do, unattach it at the beginning of the next end step.', ["o:{$theirs}"]);
        $this->answer();
        $this->assertSame($theirs, $this->host($gear));
        $this->passUntil(Step::End);
        $this->settle();

        $this->assertNull($this->host($gear));
    }

    /** `You may return target Equipment card … to the battlefield. If you do, you may attach it to CARDNAME.` */
    public function testWhatComesBackIsAttached(): void
    {
        $gear = $this->gear(zone: GameObject::GRAVEYARD);
        $survivor = $this->cast('When CARDNAME enters, you may return target Equipment card from your graveyard to the battlefield. If you do, you may attach it to CARDNAME.', type: 'Creature — Human');
        $this->answer();
        $this->assertSame([GameObject::BATTLEFIELD, null], [$this->zone($gear), $this->host($gear)]);
        $this->answer();

        $this->assertSame($survivor, $this->host($gear));
    }

    /** `Whenever a nontoken creature is put into your graveyard …, return that card to the battlefield and attach CARDNAME to it.` */
    public function testWhatDiesComesBackWithIt(): void
    {
        $gear = $this->gear("Whenever a nontoken creature is put into your graveyard from the battlefield, you may pay {4}. If you do, return that card to the battlefield and attach CARDNAME to it.\nEquip {4}");
        $elf = $this->creature();
        $this->cast('Destroy target creature.', ["o:{$elf}"]);
        $this->answer();
        $this->assertSame(GameObject::BATTLEFIELD, $this->zone($elf));
        $this->assertSame($elf, $this->host($gear));
    }

    /** `Unattach all Equipment from target creature.` */
    public function testAllEquipmentComesOff(): void
    {
        [$elf, $one, $two] = [$this->creature(1), $this->gear(seat: 1), $this->gear(seat: 1)];
        $aura = $this->made(1, 'Enchantment — Aura', "Enchant creature\nEnchanted creature gets +1/+1.");
        array_map(fn (int $gear) => $this->wear($gear, $elf), [$one, $two, $aura]);
        $this->cast('Unattach all Equipment from target creature.', ["o:{$elf}"], 'Instant');

        $this->assertSame([null, null, $elf], [$this->host($one), $this->host($two), $this->host($aura)]);
    }

    /** `Equipped creature has "{T}, Unattach CARDNAME: Tap target creature."`: that Equipment, and no other. */
    public function testUnattachingIsACost(): void
    {
        $text = "Equipped creature has \"{T}, Unattach Bolas: Tap target creature.\"\nEquip {1}";
        [$elf, $theirs, $other] = [$this->creature(), $this->creature(1), $this->gear()];
        $bola = $this->gear($text, more: ['name' => 'Bolas']);
        $this->wear($other, $elf);
        $this->wear($bola, $elf);
        $this->game->objects[$elf]->summoningSick = false;
        $this->assertSame('{T}, Unattach this Equipment: Tap target creature.', $this->game->objects[$elf]->definition()->activated[0]['text']);
        $this->activate($elf, ["o:{$theirs}"]);

        $this->assertTrue($this->game->objects[$theirs]->tapped);
        $this->assertTrue($this->game->objects[$elf]->tapped);
        $this->assertSame([null, $elf], [$this->host($bola), $this->host($other)]);
        $this->assertSame([], $this->game->objects[$elf]->definition()->activated);
    }

    /** `Equipped creature has "{T}, Sacrifice CARDNAME: CARDNAME deals 2 damage to any target."` */
    public function testTheEquipmentDealsTheDamage(): void
    {
        $elf = $this->creature();
        $torch = $this->gear("Equipped creature has \"{T}, Sacrifice Torch: Torch deals 2 damage to any target.\"\nEquip {1}", more: ['name' => 'Torch']);
        $safe = $this->creature(1, text: 'Protection from artifacts');
        $this->wear($torch, $elf);
        $this->game->objects[$elf]->summoningSick = false;
        $this->activate($elf, ['p:1']);

        $this->assertSame(18, $this->life(1));
        $this->assertSame([GameObject::GRAVEYARD, GameObject::BATTLEFIELD], [$this->zone($torch), $this->zone($safe)]);
    }

    /** `… Unattach CARDNAME: It deals 1 damage to any target. Return CARDNAME to its owner's hand.` */
    public function testTheEquipmentReturnsToItsOwner(): void
    {
        $elf = $this->creature();
        $boomerang = $this->gear("Equipped creature has \"{T}, Unattach Rang: It deals 1 damage to any target. Return Rang to its owner's hand.\"\nEquip {2}", more: ['name' => 'Rang']);
        $this->wear($boomerang, $elf);
        $this->game->objects[$elf]->summoningSick = false;
        $this->activate($elf, ['p:1']);

        $this->assertSame([19, GameObject::HAND, GameObject::BATTLEFIELD], [$this->life(1), $this->zone($boomerang), $this->zone($elf)]);
    }

    /** `Whenever this creature attacks, you may sacrifice CARDNAME. When you do, this creature deals 1 damage to any target.` */
    public function testTheEquipmentIsSacrificedForAnAttack(): void
    {
        $elf = $this->creature();
        $dagger = $this->gear("Equipped creature gets +1/+0 and has \"Whenever this creature attacks, you may sacrifice Dagger. When you do, this creature deals 1 damage to any target.\"\nEquip {1}", more: ['name' => 'Dagger']);
        $this->wear($dagger, $elf);
        $this->game->objects[$elf]->summoningSick = false;
        $this->passUntil(Step::DeclareAttackers);
        $this->game->declareAttackers(0, [$elf]);
        $this->settle();
        for ($i = 0; $i < 3 && ($this->game->triggerAwaitingTargets() !== null || $this->game->choiceAwaiting() !== null); $i++) {
            $this->game->triggerAwaitingTargets() !== null ? $this->game->chooseTriggerTargets(0, ['p:1']) : $this->answer();
            $this->settle();
        }

        $this->assertSame([GameObject::GRAVEYARD, 19], [$this->zone($dagger), $this->life(1)]);
    }

    /** `You may attach target Equipment you control to target creature you control.`: both are chosen before its player is asked. */
    public function testBothTargetsAreChosenAndThenItsPlayerIsAsked(): void
    {
        [$gear, $elf] = [$this->gear(), $this->creature()];
        $this->gear();
        foreach (['decline' => null, 'accept' => $elf] as $option => $host) {
            $this->cast('When CARDNAME enters, you may attach target Equipment you control to target creature you control.', type: 'Creature — Kor');
            $this->game->chooseTriggerTargets(0, ["o:{$gear}", "o:{$elf}"]);
            $this->settle();
            $this->answer($option);

            $this->assertSame($host, $this->host($gear));
        }
    }

    /** `Attach any number of Equipment you control to target creature.`: one after another. */
    public function testAnyNumberIsAttached(): void
    {
        [$one, $two, $three, $elf] = [$this->gear(), $this->gear(), $this->gear(), $this->creature()];
        $this->cast('Attach any number of Equipment you control to target creature you control.', ["o:{$elf}"]);
        $this->pick($one);
        $this->pick($three);
        $asked = $this->game->choiceAwaiting();
        $this->assertSame([$two], $asked['cards']);
        $this->game->choosePick(0, $asked['id'], null);

        $this->assertSame([$elf, null, $elf], [$this->host($one), $this->host($two), $this->host($three)]);
    }

    /** `Unattach CARDNAME` as a cost of its own ability: only while it is attached. */
    public function testItsOwnAbilityUnattachesIt(): void
    {
        [$gear, $elf] = [$this->gear("{1}, Unattach CARDNAME: Draw a card.\nEquip {1}"), $this->creature()];
        $this->game->priority = 0;
        $this->assertSame([], array_values(array_filter($this->game->activatableAbilities(0), fn (array $ability) => str_contains(json_encode($ability), 'Unattach'))));
        $this->wear($gear, $elf);
        $hand = count($this->game->players[0]->hand);
        $this->activate($gear);

        $this->assertSame([null, $hand + 1], [$this->host($gear), count($this->game->players[0]->hand)]);
    }
}
