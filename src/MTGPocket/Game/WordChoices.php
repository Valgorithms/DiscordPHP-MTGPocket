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

namespace MTGPocket\Game;

use MTGPocket\Game\Effects\EffectContext;

/**
 * Choices of a word rather than of an object, such as a color, while
 * something resolves. The effect that asks is done again with the answer
 * as `said`.
 *
 * @since 0.8.0
 */
trait WordChoices
{
    /** What a player can be asked for, and what each answer is called. */
    public const array WORDS = [
        'mana' => ['W' => 'White', 'U' => 'Blue', 'B' => 'Black', 'R' => 'Red', 'G' => 'Green', 'C' => 'Colorless'],
        // Any card's name, typed or one of those offered; see askForName().
        'name' => [],
    ];

    /** The most names offered; any other can be typed. */
    private const int NAMES = 100;

    /** The longest name that can be typed. */
    private const int NAME_LENGTH = 150;

    /**
     * Has a player choose a word; {@see chooseWord()} takes the answer.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param string     $why     A key of {@see WORDS}.
     * @param string[]   $options
     * @param array|null $then    The effect that needs it; null when the source is entering.
     *
     * @return void
     */
    private function askForWord(int $seat, GameObject $source, string $why, array $options, ?array $then): void
    {
        $this->pendingChoice = ['type' => 'word', 'id' => $this->nextChoiceId++, 'seat' => $seat, 'object' => $source->id, 'label' => $source->name(), 'why' => $why, 'options' => array_values($options), 'then' => $then];
    }

    /**
     * Has a player choose a card name (rule 201.4). They are offered those
     * they know of, those of the opponent's cards first, and may type any other.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param string     $filter What the card must be, such as `not:land`; `seen …` when they look at an opponent's hand first.
     * @param array|null $then   The effect that needs it; null when the source is entering.
     *
     * @return void
     */
    private function askForName(int $seat, GameObject $source, string $filter, ?array $then): void
    {
        $seen = str_starts_with($filter, 'seen ');
        $filter = $seen ? substr($filter, 5) : $filter;
        $theirs = $mine = [];
        foreach ($this->objects as $object) {
            $public = in_array($object->zone, [GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::STACK, GameObject::COMMAND], true) && ! $object->faceDown || $object->zone === GameObject::EXILE && $object->exiledBy === null;
            $card = $object->printed();
            if ($object->zone === GameObject::GONE || $card->isToken() || $object->owner !== $seat && ! $public && ! ($seen && $object->zone === GameObject::HAND) || ! $this->matchesFilter($card, $filter)) {
                continue;
            }
            $object->owner === $seat ? $mine[] = $card->name : $theirs[] = $card->name;
        }
        $names = [];
        foreach ([$theirs, $mine] as $known) {
            // Those there are most of first.
            $count = array_count_values($known);
            arsort($count);
            array_push($names, ...array_map('strval', array_keys($count)));
        }
        $this->askForWord($seat, $source, 'name', array_slice(array_values(array_unique($names)), 0, self::NAMES), $then);
        $this->pendingChoice['filter'] = $filter;
        if ($seen) {
            $hand = array_map(fn (int $id) => $this->objects[$id]->printed()->name, $this->players[$this->opponent($seat)]->hand);
            $this->log("{$this->players[$seat]->name} looks at {$this->players[$this->opponent($seat)]->name}'s hand.");
            $this->pendingChoice['seen'] = $hand;
        }
    }

    /**
     * The name a player chose, as it is written on the card when this game has one.
     *
     * @throws GameException
     */
    private function nameSaid(string $said, string $filter): string
    {
        $said = trim((string) preg_replace('/\s+/u', ' ', $said));
        if ($said === '' || mb_strlen($said) > self::NAME_LENGTH) {
            throw new GameException('Choose the name of a card.');
        }
        $number = Selector::nameNumber($said);
        foreach ($this->objects as $object) {
            $card = $object->printed();
            if (! $card->isToken() && in_array($number, array_map(Selector::nameNumber(...), Selector::namesOf($card->name)), true)) {
                if (! $this->matchesFilter($card, $filter)) {
                    throw new GameException("{$card->name} is not a card whose name you can choose for this.");
                }

                return strcasecmp($card->name, $said) === 0 ? $card->name : $said;
            }
        }

        return $said;
    }

    /** An ability that waits for something, with the name chosen now: its source may be gone by then. */
    private function withNameChosen(array $ability, GameObject $source): array
    {
        $chosen = Selector::counted('called_is', 'names chosen');

        return $source->chosen === null || ! str_contains($text = (string) json_encode($ability, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $chosen) ? $ability
            : json_decode(str_replace($chosen, $this->countedOut($chosen, $source, $source->controller), $text), true);
    }

    /** `choose_name`: the name is kept on what asked for it, and what follows asks there. */
    private function effectChooseName(EffectContext $fx): void
    {
        if (isset($fx->effect['said'])) {
            $fx->source->chosen = $fx->effect['said'];

            return;
        }
        $seat = isset($fx->effect['target']) ? (int) substr((string) $fx->target, 2) : $fx->controller;
        if ($fx->target !== null || ! isset($fx->effect['target'])) {
            $this->askForName($seat, $fx->source, $fx->effect['filter'], $fx->effect);
        }
    }

    /**
     * Answers a pending choice of a word. Stale and illegal answers change nothing.
     *
     * @param int    $seat
     * @param int    $choiceId Identity from choiceAwaiting().
     * @param string $word     One of choiceAwaiting()['options'], or any name for `name`.
     *
     * @throws GameException
     *
     * @return void
     */
    public function chooseWord(int $seat, int $choiceId, string $word): void
    {
        $choice = $this->pendingChoice;
        if ($this->stage !== self::PLAYING || $choice === null || $choice['type'] !== 'word' || $choice['seat'] !== $seat || $choice['id'] !== $choiceId) {
            throw new GameException('That choice is no longer available to you.');
        }
        if ($choice['why'] === 'name') {
            $word = $this->nameSaid($word, $choice['filter']);
            $this->log("{$this->players[$seat]->name} chooses the name {$word} for {$choice['label']}.");
        } elseif (! in_array($word, $choice['options'], true)) {
            throw new GameException('Choose one of what is offered.');
        }
        $resume = $choice['resume'] ?? null;
        $this->followed = $resume['followed'] ?? [];
        $this->pendingChoice = null;
        if ($choice['then'] === null) {
            $this->pendingEntries[0]['entryState']['chosen'] = $word;
            $this->advanceEntries();
        } else {
            array_unshift($resume['steps'], [['said' => $word] + $choice['then'], null]);
        }
        if ($resume !== null) {
            $this->runSteps($resume['item'], $resume['steps'], $resume['self']);
        }
        $this->settle();
    }

    /**
     * Checks a saved choice of a word.
     *
     * @param array $choice
     *
     * @throws GameException
     *
     * @return void
     */
    private function assertSavedWord(array $choice): void
    {
        $options = $choice['options'] ?? null;
        $entering = ($choice['then'] ?? null) === null;
        $names = ($choice['why'] ?? '') === 'name';
        if ($this->stage !== self::PLAYING || ! is_int($choice['id'] ?? null) || $choice['id'] < 1 || $this->nextChoiceId <= $choice['id']
            || ! is_int($choice['seat'] ?? null) || ! isset($this->players[$choice['seat']]) || ! is_int($choice['object'] ?? null) || ! isset($this->objects[$choice['object']])
            || ! is_string($choice['label'] ?? null) || ! isset(self::WORDS[$choice['why'] ?? ''])
            || ! is_array($options) || ! array_is_list($options) || $options === [] && ! $names || array_filter($options, fn (mixed $word) => ! is_string($word) || ! $names && ! isset(self::WORDS[$choice['why']][$word])) !== []
            || $names && ! is_string($choice['filter'] ?? null)
            || ($entering ? ! $names || ($this->pendingEntries[0]['object'] ?? null) !== $choice['object'] : ! is_string($choice['then']['type'] ?? null) || ! is_array($choice['resume'] ?? null))) {
            throw new GameException('Invalid saved choice of a word.');
        }
        if (isset($choice['resume'])) {
            $this->assertSavedResume($choice['resume'], 'Invalid saved choice of a word.');
        }
    }

    /**
     * Checks what is left to do once a choice is made.
     *
     * @param array  $resume
     * @param string $message
     *
     * @throws GameException
     *
     * @return void
     */
    private function assertSavedResume(array $resume, string $message): void
    {
        if (! is_array($resume['item'] ?? null) || ! is_int($resume['item']['object'] ?? null) || ! isset($this->objects[$resume['item']['object']])
            || ! is_int($resume['item']['controller'] ?? null) || ! isset($this->players[$resume['item']['controller']]) || ! is_array($resume['steps'] ?? null) || ! array_is_list($resume['steps'])
            || ! array_key_exists('self', $resume) || ($resume['self'] !== null && (! is_array($resume['self']) || ! isset($this->objects[$resume['self'][0] ?? -1]) || ! is_int($resume['self'][1] ?? null)))
            || ! is_array($resume['followed'] ?? null)) {
            throw new GameException($message);
        }
        self::assertSavedSteps($resume['steps'], $message);
        self::assertSavedFollowed($resume['followed'], $message);
    }
}
