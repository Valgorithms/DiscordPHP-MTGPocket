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
    ];

    /**
     * Has a player choose a word; {@see chooseWord()} takes the answer.
     *
     * @param int        $seat
     * @param GameObject $source
     * @param string     $why     A key of {@see WORDS}.
     * @param string[]   $options
     * @param array      $then    The effect that needs it.
     *
     * @return void
     */
    private function askForWord(int $seat, GameObject $source, string $why, array $options, array $then): void
    {
        $this->pendingChoice = ['type' => 'word', 'id' => $this->nextChoiceId++, 'seat' => $seat, 'object' => $source->id, 'label' => $source->name(), 'why' => $why, 'options' => array_values($options), 'then' => $then];
    }

    /**
     * Answers a pending choice of a word. Stale and illegal answers change nothing.
     *
     * @param int    $seat
     * @param int    $choiceId Identity from choiceAwaiting().
     * @param string $word     One of choiceAwaiting()['options'].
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
        if (! in_array($word, $choice['options'], true)) {
            throw new GameException('Choose one of what is offered.');
        }
        $resume = $choice['resume'];
        $this->followed = $resume['followed'];
        $this->pendingChoice = null;
        array_unshift($resume['steps'], [['said' => $word] + $choice['then'], null]);
        $this->runSteps($resume['item'], $resume['steps'], $resume['self']);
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
        if ($this->stage !== self::PLAYING || ! is_int($choice['id'] ?? null) || $choice['id'] < 1 || $this->nextChoiceId <= $choice['id']
            || ! is_int($choice['seat'] ?? null) || ! isset($this->players[$choice['seat']]) || ! is_int($choice['object'] ?? null) || ! isset($this->objects[$choice['object']])
            || ! is_string($choice['label'] ?? null) || ! isset(self::WORDS[$choice['why'] ?? ''])
            || ! is_array($options) || ! array_is_list($options) || $options === [] || array_filter($options, fn (mixed $word) => ! is_string($word) || ! isset(self::WORDS[$choice['why']][$word])) !== []
            || ! is_array($choice['then'] ?? null) || ! is_string($choice['then']['type'] ?? null) || ! is_array($choice['resume'] ?? null)) {
            throw new GameException('Invalid saved choice of a word.');
        }
        $this->assertSavedResume($choice['resume'], 'Invalid saved choice of a word.');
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
