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

namespace MTGPocket\Server;

use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameObject;

/**
 * Default v1 protocol adapter matching the frozen Civ13 / BYOND / Browser
 * contract (`GameView` + `GameCommand` + `GameEvent`).
 *
 * Automatically delegates to `MTGPocket\Game\Protocol\GameView` and
 * `MTGPocket\Game\Protocol\GameCommandDispatcher` when those classes exist
 * in the merged repository; otherwise projects directly from `Game`.
 */
final class DefaultProtocolAdapter implements ProtocolAdapterInterface
{
    public const int PROTOCOL_VERSION = 1;

    public function viewForSeat(Game $game, ?int $seat, int $seq): array
    {
        if (class_exists('MTGPocket\\Game\\Protocol\\GameView') && method_exists('MTGPocket\\Game\\Protocol\\GameView', 'forSeat')) {
            /** @var array<string, mixed> $view */
            $view = \MTGPocket\Game\Protocol\GameView::forSeat($game, $seat, $game->id);
            $view['seq'] ??= $seq;

            return $view;
        }

        return $game->asItIs(function () use ($game, $seat, $seq): array {
            $players = [];
            foreach ($game->players as $s => $player) {
                $isViewer = $seat !== null && $seat === $s;
                $entry = [
                    'seat' => $s,
                    'id' => $player->id,
                    'name' => $player->name,
                    'life' => $player->life,
                    'poison' => $player->poison,
                    'energy' => $player->energy,
                    'lost' => $player->lost,
                    'lossReason' => $player->lossReason,
                    'landsPlayed' => $player->landsPlayed,
                    'autoPass' => (bool) ($game->autoPass[$s] ?? true),
                    'commanderDamage' => $player->commanderDamage,
                    'manaPool' => $player->manaPool->amounts(),
                    'counts' => [
                        'library' => count($player->library),
                        'hand' => count($player->hand),
                        'graveyard' => count($player->graveyard),
                        'exile' => count(array_filter($game->objects, static fn (GameObject $o): bool => $o->zone === GameObject::EXILE && $o->owner === $s)),
                        'outside' => count($player->outside),
                    ],
                    'graveyard' => array_values(array_map(fn (int $id) => $this->cardView($game, $game->objects[$id], true), $player->graveyard)),
                ];
                if ($isViewer) {
                    $entry['hand'] = array_values(array_map(fn (int $id) => $this->cardView($game, $game->objects[$id], true), $player->hand));
                    $entry['outside'] = array_values(array_map(fn (int $id) => $this->cardView($game, $game->objects[$id], true), $player->outside));
                }
                $players[] = $entry;
            }

            $battlefield = [];
            foreach ($game->objects as $obj) {
                if ($obj->zone !== GameObject::BATTLEFIELD) {
                    continue;
                }
                $visible = ! $obj->faceDown || ($seat !== null && in_array($seat, $obj->seenBy, true));
                $battlefield[] = $this->permanentView($game, $obj, $visible);
            }

            $exile = [];
            foreach ($game->objects as $obj) {
                if ($obj->zone !== GameObject::EXILE) {
                    continue;
                }
                $visible = ! $obj->faceDown || ($seat !== null && in_array($seat, $obj->seenBy, true));
                $exile[] = $this->cardView($game, $obj, $visible);
            }

            $stack = [];
            foreach ($game->stack as $idx => $item) {
                $obj = isset($item['object']) && isset($game->objects[$item['object']]) ? $game->objects[$item['object']] : null;
                $stack[] = [
                    'stackId' => $idx,
                    'objectId' => $item['object'] ?? null,
                    'incarnation' => $obj?->incarnation,
                    'controller' => $item['controller'],
                    'kind' => Game::isAbility($item) ? 'ability' : 'spell',
                    'label' => Game::isAbility($item) ? (string) ($item['label'] ?? 'Ability') : ($obj?->name() ?? 'Spell'),
                    'x' => (int) ($item['x'] ?? 0),
                    'targets' => array_values((array) ($item['targets'] ?? [])),
                    'copy' => (bool) ($item['copy'] ?? false),
                ];
            }

            $attackers = [];
            foreach ($game->attackers as $atkId => $target) {
                $attackers[] = [
                    'id' => (int) $atkId,
                    'target' => is_int($target) ? "o:{$target}" : "p:{$game->opponent($game->active)}",
                    'blocked' => (bool) ($game->blocked[$atkId] ?? false),
                ];
            }
            $blockers = [];
            foreach ($game->blockers as $blkId => $atkIds) {
                $blockers[] = [
                    'blockerId' => (int) $blkId,
                    'attackerIds' => is_array($atkIds) ? array_values(array_map('intval', $atkIds)) : [(int) $atkIds],
                ];
            }

            $pending = $game->choiceAwaiting();
            $redactedChoice = null;
            if ($pending !== null) {
                $choiceSeat = $pending['seat'] ?? null;
                $redactedChoice = ($seat !== null && $choiceSeat === $seat)
                    ? $pending
                    : ['type' => $pending['type'] ?? 'choice', 'seat' => $choiceSeat];
            }

            $decision = $seat !== null ? $game->decision($seat) : null;
            $legalActions = [
                'canPass' => $seat !== null && $decision === 'priority',
                'plays' => ($seat !== null && $decision === 'priority') ? array_values($game->plays($seat)) : [],
                'abilities' => ($seat !== null && $decision === 'priority') ? array_values($game->activatableAbilities($seat)) : [],
                'attackCandidates' => ($seat !== null && $decision === 'attack') ? array_values($game->attackCandidates()) : [],
                'blockCandidates' => ($seat !== null && $decision === 'block') ? array_values($game->blockCandidates()) : [],
            ];

            return [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'matchId' => $game->id,
                'seq' => $seq,
                'stage' => $game->stage,
                'winner' => $game->winner,
                'turn' => $game->turn,
                'activeSeat' => $game->active,
                'step' => $game->step->value,
                'prioritySeat' => $game->priority,
                'viewerSeat' => $seat,
                'waitingOn' => array_values($game->waitingOn()),
                'decision' => $decision,
                'players' => $players,
                'battlefield' => $battlefield,
                'exile' => $exile,
                'stack' => $stack,
                'combat' => [
                    'attackers' => $attackers,
                    'blockers' => $blockers,
                ],
                'pendingChoice' => $redactedChoice,
                'legalActions' => $legalActions,
                'recentLog' => array_values(array_slice($game->log, -12)),
            ];
        });
    }

    public function dispatch(Game $game, int $seat, array $command, int &$seq): array
    {
        if (class_exists('MTGPocket\\Game\\Protocol\\GameCommandDispatcher') && method_exists('MTGPocket\\Game\\Protocol\\GameCommandDispatcher', 'dispatch')) {
            if (in_array($command['type'] ?? null, ['begin_cast', 'cast_mana_ability', 'commit_cast', 'cancel_cast'], true)) {
                // Taking such a spell back makes another Game, and this one is played by everyone at the table.
                throw new GameException('Cast the spell in one go.');
            }
            /** @var array<string, mixed> $result */
            $result = \MTGPocket\Game\Protocol\GameCommandDispatcher::dispatch($game, $seat, $command, $game->id);
            if (! ($result['ok'] ?? false)) {
                // `error` is the code, `message` what the player reads.
                $message = (string) ($result['message'] ?? 'That move is not possible.');

                throw ($result['error'] ?? '') === 'CONFLICT' ? new StaleCommand($message) : new GameException($message);
            }
            $seq = is_int($result['seq'] ?? null) ? $result['seq'] : ($seq + 1);

            return array_values((array) ($result['rawEvents'] ?? $result['events'] ?? []));
        }

        $type = (string) ($command['type'] ?? $command['command'] ?? '');
        if ($type === '') {
            throw new GameException('Command requires a non-empty type.');
        }

        $beforeLogCount = count($game->log);

        $objectId = (int) ($command['cardId'] ?? $command['objectId'] ?? 0);
        $cardIds = array_map('intval', (array) ($command['cardIds'] ?? $command['cards'] ?? []));

        match ($type) {
            'keep' => $game->keep($seat),
            'mulligan' => $game->mulligan($seat),
            'bottom' => $game->bottom($seat, $cardIds),
            'play_land' => $game->playLand($seat, $objectId, (string) ($command['how'] ?? '')),
            'cast' => $game->cast(
                $seat,
                $objectId,
                (int) ($command['x'] ?? 0),
                array_map('strval', (array) ($command['targets'] ?? [])),
                (string) ($command['how'] ?? ''),
            ),
            'activate' => $game->activate(
                $seat,
                $objectId,
                (int) ($command['index'] ?? $command['abilityIndex'] ?? 0),
                array_map('strval', (array) ($command['targets'] ?? [])),
                isset($command['x']) ? (int) $command['x'] : null,
            ),
            'declare_attackers' => $game->declareAttackers(
                $seat,
                array_map('intval', (array) ($command['attackerIds'] ?? $command['attackers'] ?? [])),
                (array) ($command['targets'] ?? []),
            ),
            'declare_blockers' => $game->declareBlockers(
                $seat,
                (array) ($command['blocks'] ?? []),
            ),
            'discard' => $game->discard($seat, $cardIds),
            'pass' => $game->pass($seat),
            'set_auto_pass' => $game->setAutoPass($seat, (bool) ($command['autoPass'] ?? $command['enabled'] ?? true)),
            'concede' => $game->concede($seat),
            'choose' => $this->dispatchChoice($game, $seat, $command),
            default => throw new GameException("Unsupported command type: {$type}"),
        };

        $seq++;
        $newLogs = array_slice($game->log, $beforeLogCount);

        return [[
            'seq' => $seq,
            'turn' => $game->turn,
            'step' => $game->step->value,
            'type' => 'command_applied',
            'visibility' => 'public',
            'seat' => $seat,
            'command' => $type,
            'logs' => array_values($newLogs),
        ]];
    }

    /**
     * @param array<string, mixed> $command
     */
    private function dispatchChoice(Game $game, int $seat, array $command): void
    {
        $kind = (string) ($command['kind'] ?? $game->decision($seat) ?? '');
        $choiceId = (int) ($command['choiceId'] ?? 0);
        match ($kind) {
            'mode' => $game->chooseMode($seat, (int) ($command['index'] ?? 0)),
            'word' => $game->chooseWord($seat, $choiceId, (string) ($command['value'] ?? '')),
            'pick' => $game->choosePick($seat, $choiceId, isset($command['cardId']) ? (int) $command['cardId'] : (isset($command['objectId']) ? (int) $command['objectId'] : null)),
            'sacrifice' => $game->chooseSacrifice($seat, $choiceId, array_map('intval', (array) ($command['cardIds'] ?? $command['cards'] ?? []))),
            'trigger' => $game->chooseTriggerTargets($seat, array_map('strval', (array) ($command['targets'] ?? []))),
            'trigger_order' => $game->chooseNextTrigger($seat, $choiceId, (int) ($command['option'] ?? 0)),
            'damage_order' => $game->chooseDamageOrder($seat, $choiceId, (string) ($command['option'] ?? '')),
            'ward_payment' => $game->chooseWardPayment($seat, $choiceId, (string) ($command['option'] ?? '')),
            'entry_life' => $game->chooseEntryLife($seat, $choiceId, (string) ($command['option'] ?? '')),
            'fabricate' => $game->chooseFabricate($seat, $choiceId, (string) ($command['option'] ?? '')),
            'optional_recover' => $game->chooseRecover($seat, $choiceId, (string) ($command['option'] ?? '')),
            'optional_madness' => $game->chooseMadness($seat, $choiceId, (string) ($command['option'] ?? ''), array_map('strval', (array) ($command['targets'] ?? [])), (int) ($command['x'] ?? 0)),
            default => $game->chooseOptional($seat, $kind, $choiceId, (string) ($command['option'] ?? '')),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function cardView(Game $game, GameObject $obj, bool $visible): array
    {
        if (! $visible) {
            return [
                'id' => $obj->id,
                'incarnation' => $obj->incarnation,
                'owner' => $obj->owner,
                'controller' => $obj->controller,
                'faceDown' => true,
            ];
        }
        $def = $obj->definition();

        return [
            'id' => $obj->id,
            'incarnation' => $obj->incarnation,
            'owner' => $obj->owner,
            'controller' => $obj->controller,
            'name' => $obj->name(),
            'scryfallId' => $obj->card['scryfallId'] ?? null,
            'manaCost' => $obj->card['manaCost'] ?? null,
            'types' => $def->types,
            'subtypes' => $def->subtypes,
            'colors' => $def->colors,
            'faceDown' => $obj->faceDown,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function permanentView(Game $game, GameObject $obj, bool $visible): array
    {
        $base = $this->cardView($game, $obj, $visible);
        $base['tapped'] = $obj->tapped;
        $base['sick'] = $obj->sick;
        $base['damage'] = $obj->damage;
        $base['attachedTo'] = $obj->attachedTo;
        $base['counters'] = $obj->counters;
        $base['isCommander'] = $game->isCommander($obj);
        if ($game->isCreature($obj)) {
            $base['power'] = $game->power($obj);
            $base['toughness'] = $game->toughness($obj);
        }

        return $base;
    }
}
