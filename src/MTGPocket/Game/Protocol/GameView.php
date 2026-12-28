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

namespace MTGPocket\Game\Protocol;

use MTGPocket\Builders\MatchMessageBuilder;
use MTGPocket\Cards\TokenPictures;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\GamePlayer;
use MTGPocket\Game\OptionalChoices;

/**
 * Fog-of-war-safe view-model projection of {@see Game} for a single seat
 * (or `null` for a spectator).
 *
 * All derived board characteristics (power, toughness, keywords, anthems) are
 * computed inside {@see Game::asItIs()} so the snapshot is consistent and fast,
 * and every card reference uses `cardKey` / `scryfallId` rather than embedding
 * full raw MTGJSON blobs.
 *
 * @since 0.9.0
 */
final class GameView
{
    public const int PROTOCOL_VERSION = 1;

    /**
     * Projects the authoritative game state for `$seat` (`null` = spectator).
     *
     * @param Game                 $game
     * @param int|null             $seat
     * @param string               $matchId
     * @param array<string, mixed> $meta
     *
     * @return array<string, mixed>
     */
    public static function forSeat(Game $game, ?int $seat, string $matchId = '', array $meta = []): array
    {
        return $game->asItIs(static function () use ($game, $seat, $matchId, $meta): array {
            $players = [];
            foreach ($game->players as $playerSeat => $player) {
                $players[] = self::playerView($game, $player, $seat, $playerSeat);
            }

            $battlefield = [];
            foreach ($game->battlefield as $id) {
                if (isset($game->objects[$id])) {
                    $battlefield[] = self::permanentView($game, $game->objects[$id], $seat);
                }
            }

            $exile = [];
            foreach ($game->exile as $id) {
                if (isset($game->objects[$id])) {
                    $exile[] = self::cardView($game, $game->objects[$id], $seat, true);
                }
            }

            $command = [];
            foreach ($game->command as $id) {
                if (isset($game->objects[$id])) {
                    $command[] = self::cardView($game, $game->objects[$id], $seat, false);
                }
            }

            $stack = [];
            foreach ($game->stack as $item) {
                $stack[] = self::stackItemView($game, $item, $seat);
            }

            $view = [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'rulesMode' => $game->rulesMode(),
                'matchId' => $matchId !== '' ? $matchId : $game->id,
                'seq' => $game->eventSeq,
                'stage' => $game->stage,
                'winner' => $game->winner,
                'turn' => $game->turn,
                'activeSeat' => $game->active,
                'step' => $game->step->value,
                'prioritySeat' => $game->priority,
                'viewerSeat' => $seat,
                'waitingOn' => $game->waitingOn(),
                'apnapOrder' => $game->seatOrder()->apnapOrder($game->active),
                'opponents' => $seat !== null && isset($game->players[$seat]) ? $game->seatOrder()->opponentsOf($seat) : [],
                'decision' => $seat !== null && isset($game->players[$seat]) ? $game->decision($seat) : null,
                'players' => $players,
                'battlefield' => $battlefield,
                'exile' => $exile,
                'command' => $command,
                'stack' => $stack,
                'combat' => self::combatView($game),
                'pendingChoice' => self::pendingChoiceView($game, $seat),
                'legalActions' => self::legalActionsView($game, $seat),
                'recentLog' => array_values($game->log),
            ];

            if ($meta !== []) {
                $view['meta'] = $meta;
            }
            if ($game->stage === Game::OVER) {
                $view['seed'] = $game->seed;
            }

            return $view;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function playerView(Game $game, GamePlayer $player, ?int $viewerSeat, int $playerSeat): array
    {
        $exileCount = 0;
        foreach ($game->exile as $id) {
            if (($game->objects[$id]->owner ?? -1) === $playerSeat) {
                $exileCount++;
            }
        }

        $pool = $player->manaPool;
        $manaPool = [
            'W' => $pool->get('W'),
            'U' => $pool->get('U'),
            'B' => $pool->get('B'),
            'R' => $pool->get('R'),
            'G' => $pool->get('G'),
            'C' => $pool->get('C'),
            'restricted' => array_values(array_map(
                static fn (array $m): array => [
                    'type' => (string) $m['type'],
                    'amount' => (int) $m['amount'],
                    'only' => $m['only'],
                    'stays' => (bool) $m['stays'],
                ],
                $pool->limited(),
            )),
        ];

        $graveyard = [];
        foreach ($player->graveyard as $id) {
            if (isset($game->objects[$id])) {
                $graveyard[] = self::cardView($game, $game->objects[$id], $viewerSeat, false);
            }
        }

        $view = [
            'seat' => $player->seat,
            'id' => $player->id,
            'name' => $player->name,
            'life' => $player->life,
            'poison' => $player->poison,
            'energy' => $player->energy,
            'speed' => $player->speed,
            'ring' => $player->ring,
            'blessed' => $player->blessed,
            'storied' => $player->storied,
            'lost' => $player->lost,
            'lossReason' => $player->lossReason,
            'landsPlayed' => $player->landsPlayed,
            'autoPass' => (bool) ($game->autoPass[$playerSeat] ?? true),
            'commanderDamage' => $player->commanderDamage,
            'manaPool' => $manaPool,
            'counts' => [
                'library' => count($player->library),
                'hand' => count($player->hand),
                'graveyard' => count($player->graveyard),
                'exile' => $exileCount,
                'outside' => count($player->outside),
            ],
            'graveyard' => $graveyard,
        ];

        $canSeeHand = $viewerSeat === $playerSeat || self::isHandRevealed($game, $playerSeat);
        if ($canSeeHand) {
            $hand = [];
            foreach ($player->hand as $id) {
                if (isset($game->objects[$id])) {
                    $hand[] = self::cardView($game, $game->objects[$id], $viewerSeat, false);
                }
            }
            $view['hand'] = $hand;
        }

        if ($viewerSeat === $playerSeat) {
            $outside = [];
            foreach ($player->outside as $id) {
                if (isset($game->objects[$id])) {
                    $outside[] = self::cardView($game, $game->objects[$id], $viewerSeat, false);
                }
            }
            $view['outside'] = $outside;
            // Only for themselves: it tells whether they would respond.
            $view['passing'] = $game->isPassing($playerSeat);
        }

        return $view;
    }

    /**
     * Whether a player's hand is publicly revealed by a standing rule.
     */
    private static function isHandRevealed(Game $game, int $seat): bool
    {
        $shows = static function (int $owner, string $keyword) use ($game): bool {
            foreach ($game->permanents($owner) as $permanent) {
                if ($game->hasKeyword($permanent, $keyword)) {
                    return true;
                }
            }

            return false;
        };

        if ($shows($seat, 'hand revealed')) {
            return true;
        }
        foreach (array_keys($game->players) as $by) {
            if ($shows($by, 'all hands revealed') || ($by !== $seat && $shows($by, 'opponents hands revealed'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `$viewerSeat` is allowed to see the front identity of a face-down object.
     */
    private static function canSeeFaceDown(GameObject $object, ?int $viewerSeat): bool
    {
        if (! $object->faceDown) {
            return true;
        }
        if ($viewerSeat === null) {
            return false;
        }

        return $viewerSeat === $object->controller
            || $viewerSeat === $object->owner && $object->zone === GameObject::EXILE && in_array($viewerSeat, $object->seenBy, true)
            || in_array($viewerSeat, $object->seenBy, true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function permanentView(Game $game, GameObject $object, ?int $viewerSeat): array
    {
        $canSee = self::canSeeFaceDown($object, $viewerSeat);
        $def = $object->definition();
        $isCreature = $game->isCreature($object);

        return [
            'id' => $object->id,
            'incarnation' => $object->incarnation,
            'owner' => $object->owner,
            'controller' => $object->controller,
            'cardKey' => $canSee ? $object->printed()->key : null,
            'scryfallId' => $canSee ? self::scryfallIdOf($object) : null,
            'name' => $canSee ? $object->name() : 'Face-down permanent',
            'faceDown' => $object->faceDown,
            'veil' => $object->faceDown ? $object->veil : null,
            'transformed' => $object->transformed,
            'face' => $canSee ? $object->face : null,
            'doors' => $object->doors,
            'token' => $object->printed()->isToken(),
            'tapped' => $object->tapped,
            'frozen' => $object->frozen,
            'sick' => $object->sick,
            'damage' => $object->damage,
            'shields' => $object->shields,
            'suspected' => $object->suspected,
            'goadedBy' => $object->goadedBy,
            'prepared' => $object->prepared,
            'attachedTo' => $object->attachedTo,
            'chosen' => $object->chosen,
            'manaCost' => $canSee ? ((string) $def->cost ?: null) : null,
            'typeLine' => $def->typeLine,
            'text' => $canSee ? $def->text : '',
            'types' => $def->types,
            'subtypes' => $def->subtypes,
            'colors' => $def->colors,
            'power' => $isCreature ? $game->power($object) : null,
            'toughness' => $isCreature ? $game->toughness($object) : null,
            // What the card itself says, to show what makes it stronger or weaker.
            'printedPower' => $canSee ? $object->printed()->power : null,
            'printedToughness' => $canSee ? $object->printed()->toughness : null,
            'loyalty' => $def->isPlaneswalker() ? $object->counter('loyalty') : null,
            'defense' => $def->isBattle() ? $object->counter('defense') : null,
            'keywords' => $game->keywords($object),
            'counters' => $object->counters,
            'isCommander' => $game->isCommander($object),
        ];
    }

    /**
     * One card as `$viewerSeat` may see it.
     *
     * @return array<string, mixed>
     */
    public static function card(Game $game, GameObject $object, ?int $viewerSeat): array
    {
        return self::cardView($game, $object, $viewerSeat, true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function cardView(Game $game, GameObject $object, ?int $viewerSeat, bool $checkFaceDown): array
    {
        $canSee = ! $checkFaceDown || self::canSeeFaceDown($object, $viewerSeat);
        if (! $canSee) {
            return [
                'id' => $object->id,
                'incarnation' => $object->incarnation,
                'owner' => $object->owner,
                'controller' => $object->controller,
                'faceDown' => true,
                'cardKey' => null,
                'scryfallId' => null,
                'name' => 'Face-down card',
                'manaCost' => null,
                'typeLine' => '',
                'types' => [],
                'colors' => [],
                'isCommander' => false,
            ];
        }

        $printed = $object->printed();

        return [
            'id' => $object->id,
            'incarnation' => $object->incarnation,
            'owner' => $object->owner,
            'controller' => $object->controller,
            'faceDown' => $object->faceDown,
            'cardKey' => $printed->key,
            'scryfallId' => self::scryfallIdOf($object),
            'name' => $printed->name,
            'manaCost' => $object->card['manaCost'] ?? null,
            'typeLine' => $printed->typeLine,
            'text' => $printed->text,
            'types' => $printed->types,
            'colors' => $printed->colors,
            'power' => $printed->power,
            'toughness' => $printed->toughness,
            'isCommander' => $game->isCommander($object),
        ];
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    private static function stackItemView(Game $game, array $item, ?int $viewerSeat): array
    {
        $object = $game->objects[$item['object']] ?? null;
        $isAbility = Game::isAbility($item);
        $faceDown = (bool) ($item['faceDown'] ?? false);
        $canSee = ! $faceDown || ($object !== null && self::canSeeFaceDown($object, $viewerSeat));

        return [
            'stackId' => (int) $item['id'],
            'objectId' => (int) $item['object'],
            'incarnation' => (int) $item['incarnation'],
            'controller' => (int) $item['controller'],
            'kind' => $isAbility ? 'ability' : 'spell',
            'label' => $isAbility
                ? (string) ($item['label'] ?? ($object?->name() ?? 'Ability'))
                : ($canSee ? ($object?->name() ?? 'Spell') : 'Face-down spell'),
            'cardKey' => $canSee && $object !== null ? $object->printed()->key : null,
            'scryfallId' => $canSee && $object !== null ? self::scryfallIdOf($object) : null,
            'x' => (int) ($item['x'] ?? 0),
            'targets' => array_values((array) ($item['targets'] ?? [])),
            'modes' => array_values((array) ($item['modes'] ?? [])),
            'kicked' => (bool) ($item['kicked'] ?? false),
            'copy' => (bool) ($item['copy'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function combatView(Game $game): array
    {
        $attackers = [];
        foreach ($game->attackers as $id => $target) {
            $object = $game->objects[$id] ?? null;
            $attackers[] = [
                'id' => (int) $id,
                'target' => is_string($target) ? $target : 'p:'.$game->defender(),
                'blocked' => isset($game->blocked[$id]),
                'minBlockers' => $object !== null ? $game->minBlockers($object) : 1,
            ];
        }

        $blockers = [];
        foreach ($game->blockers as $blockerId => $attackerId) {
            $blockers[] = [
                'blockerId' => (int) $blockerId,
                'attackerIds' => [(int) $attackerId, ...array_map('intval', $game->extraBlocks[$blockerId] ?? [])],
            ];
        }

        return [
            'attackers' => $attackers,
            'blockers' => $blockers,
        ];
    }

    /**
     * Redacts pendingChoice so opponents/spectators only learn that a seat is
     * choosing, never hidden card lists or secret options, and never internal
     * `resume` continuations.
     *
     * @return array<string, mixed>|null
     */
    private static function pendingChoiceView(Game $game, ?int $viewerSeat): ?array
    {
        $choice = $game->choiceAwaiting();
        if ($choice === null) {
            return null;
        }

        $ownerSeat = (int) $choice['seat'];
        $type = (string) $choice['type'];
        if ($viewerSeat !== $ownerSeat) {
            return [
                'type' => $type,
                'seat' => $ownerSeat,
            ];
        }

        $safe = array_diff_key($choice, ['resume' => true, 'then' => true, 'else' => true, 'items' => true, 'beyond' => true]);
        if (OptionalChoices::has($type)) {
            $targetName = '';
            if (isset($choice['target']) && str_starts_with((string) $choice['target'], 'p:')) {
                $targetSeat = (int) substr((string) $choice['target'], 2);
                $targetName = $game->players[$targetSeat]->name ?? '';
            }
            $safe['status'] = OptionalChoices::text($choice, 'status', $targetName);
            $safe['prompt'] = OptionalChoices::text($choice, 'prompt', $targetName);
            $safe['acceptLabel'] = OptionalChoices::text($choice, 'accept', $targetName);
            $safe['declineLabel'] = OptionalChoices::text($choice, 'decline', $targetName);
        }

        return $safe;
    }

    /**
     * @return array<string, mixed>
     */
    private static function legalActionsView(Game $game, ?int $viewerSeat): array
    {
        if ($viewerSeat === null || ! isset($game->players[$viewerSeat])) {
            return [
                'canPass' => false,
                'plays' => [],
                'abilities' => [],
                'attackCandidates' => [],
                'blockCandidates' => [],
                'choiceOptions' => null,
            ];
        }

        $decision = $game->decision($viewerSeat);
        if ($decision === null) {
            return [
                'canPass' => false,
                'plays' => [],
                'abilities' => [],
                'attackCandidates' => [],
                'blockCandidates' => [],
                'choiceOptions' => null,
            ];
        }

        $plays = [];
        $abilities = [];
        if ($decision === 'priority') {
            foreach ($game->plays($viewerSeat) as $play) {
                $id = (int) $play['id'];
                $how = (string) $play['how'];
                $object = $game->objects[$id] ?? null;
                $card = $object?->printed();
                $isLand = $card !== null && $card->isLand() && ($how === '' || str_starts_with($how, 'land'));
                $isSpecial = in_array($how, Game::SPECIAL_PLAYS, true);
                $plays[] = [
                    'id' => $id,
                    'how' => $how,
                    'kind' => $isLand ? 'land' : ($isSpecial ? 'special' : 'cast'),
                    'label' => $object !== null ? (string) MatchMessageBuilder::playOption($game, $id, $how)->label : '',
                    'castCost' => $card !== null && ! $isLand && ! $isSpecial ? Game::castCost($card, $how) : null,
                    'targetKinds' => $card !== null && ! $isLand && ! $isSpecial
                        ? Game::castTargetKinds($card, $how, $game)
                        : [],
                ];
            }
            foreach ($game->activatableAbilities($viewerSeat) as [$objectId, $index]) {
                $object = $game->objects[$objectId] ?? null;
                $ability = $object?->definition()->activated[$index] ?? null;
                $abilities[] = [
                    'objectId' => (int) $objectId,
                    'index' => (int) $index,
                    'label' => $ability !== null ? str_replace('CARDNAME', $object->name(), (string) ($ability['text'] ?? '')) : '',
                    'isMana' => $ability !== null && Game::isManaAbility($ability),
                    'targetKinds' => $game->abilityKinds($viewerSeat, $objectId, $index),
                ];
            }
        }

        $attackCandidates = $decision === 'attack' ? array_values($game->attackCandidates()) : [];
        $blockCandidates = [];
        if ($decision === 'block') {
            foreach ($game->blockCandidates() as $blockerId) {
                $blocker = $game->objects[$blockerId] ?? null;
                if ($blocker === null) {
                    continue;
                }
                $canBlock = [];
                foreach (array_keys($game->attackers) as $attackerId) {
                    $attacker = $game->objects[$attackerId] ?? null;
                    if ($attacker !== null && $game->canBlock($blocker, $attacker)) {
                        $canBlock[] = (int) $attackerId;
                    }
                }
                $blockCandidates[(string) $blockerId] = $canBlock;
            }
        }

        $choiceOptions = null;
        if ($decision === 'trigger') {
            $trigger = $game->triggerAwaitingTargets();
            if ($trigger !== null) {
                $choiceOptions = [
                    'type' => 'trigger',
                    'label' => $trigger['label'] ?? '',
                    'text' => $trigger['text'] ?? '',
                    'kinds' => $trigger['kinds'] ?? [],
                ];
            }
        } elseif ($game->choiceAwaiting() !== null && (int) $game->choiceAwaiting()['seat'] === $viewerSeat) {
            $choiceOptions = self::pendingChoiceView($game, $viewerSeat);
        }

        return [
            'canPass' => $decision === 'priority',
            // Older servers don't say this, so a screen offers it only here.
            'canPassUntil' => $decision === 'priority',
            'plays' => $plays,
            'abilities' => $abilities,
            'attackCandidates' => $attackCandidates,
            'blockCandidates' => $blockCandidates,
            'choiceOptions' => $choiceOptions,
        ];
    }

    private static function scryfallIdOf(GameObject $object): ?string
    {
        $id = $object->card['scryfallId'] ?? $object->card['identifiers']['scryfallId'] ?? null;
        if (is_string($id) && $id !== '') {
            return $id;
        }

        return $object->printed()->isToken() ? TokenPictures::idFor($object->card) : null;
    }
}
