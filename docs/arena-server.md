# Arena server: what a screen sends and gets

`bin/mtgpocket-server.php` runs the games of Civ13's card tables, its browser page and its Discord page. It listens on the loopback address only; a gateway in front of it says who is asking. The engine owns every rule, so a screen only shows what it is told and sends back what was picked.

## Who is asking

Requests without `X-Sidecar-Token` may list tables and watch. With it, `X-Civ13-User` is the player's id (a ckey, or a Discord id, which becomes `d:<id>`) and `X-Civ13-Name` their name, percent-encoded. A game world may say `playerId` in the request instead. A seat is never taken from a request: whoever has no seat in a game sees no hand and can move nothing.

`X-Status-In-Body: 1` answers a refusal as HTTP 200 with `ok: false` and `status`, for clients that lose the body of an error (rust_g).

## Requests

| Request | What it does |
| --- | --- |
| `GET /api/v1/matches` | Tables: `matchId`, `stage`, `practice`, `players`, `yourSeat`, `joinable` |
| `POST /api/v1/matches/create` | `practice` true: against the practice bot. False: a table that waits (`stage` `waiting`) |
| `POST /api/v1/matches/{id}/join` | Takes the free seat, or returns to one's own |
| `GET /api/v1/matches/{id}/view` | The game as this player may see it |
| `POST /api/v1/matches/{id}/command` | One move |
| `WS /ws/v1/matches/{id}` | Sends `snapshot`, `update`, `error` and `closed`; takes the same moves, `sync` and `ping` |

## What is asked

`view.prompt` is the one question this player has to answer now, or `wait`:

- `id`: sent back with the answer, so that an answer to an old question is refused.
- `kind`: `wait`, `mulligan`, `priority`, `attack`, `block`, `damage` or `choose`.
- `text`: the question in words.
- `options`: `value`, `label`, and `objectId`, `seat` or `stackId` for what is on the table. `card` shows a card that is not in sight.
- `min`, `max`, `ordered`: how many to pick, and whether their order counts.
- `buttons`: answers that are no pick, such as `Decline`. `freeText`: an answer can be typed. `cancel`: a spell being cast can be taken back.

## Moves

| Move | When |
| --- | --- |
| `play {cardId, how}`, `use {objectId, index}`, `pass` | `priority`, from `view.legalActions` |
| `answer {promptId, values}` | `mulligan`, `choose`; `damage` with `values` as option => amount |
| `declare_attackers {attackerIds, targets}`, `declare_blockers {blocks}` | `attack`, `block` |
| `cancel`, `set_auto_pass {autoPass}`, `concede` | A cast begun, any time, any time. Conceding closes a waiting table |

`expectedSeq` (the `seq` of the view that was looked at) refuses a move made on an older state with 409; the screen then shows the newest one. A move the rules do not allow is a 400 whose `error` is written for the player.
