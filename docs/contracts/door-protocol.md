# Contract: door protocol

The door is an MCP endpoint inside REX. The brain uses it to list and call the tools of one REX server, as one user. It is a
small subset of MCP (Model Context Protocol): JSON-RPC 2.0 over HTTPS POST, no streaming, no server-sent events.

## Endpoints

| Door | URL | Tool set |
| --- | --- | --- |
| Backoffice | `https://<rex-backoffice-host>/mcp` | Backoffice tools (`ctx` = `backoffice`) |
| App | `https://<rex-app-api-host>/apiv2/mcp` | Field app tools (`ctx` = `app`) |

Both accept only `POST` with `Content-Type: application/json`.

## Authentication (every request)

| Header | Value | Purpose |
| --- | --- | --- |
| `Authorization` | `Bearer <user token>` | Which user (see `user-token.md`) |
| `X-AskRex-Server` | Server id | Must equal the door's own server id |
| `X-AskRex-Timestamp` | Unix seconds | Replay window: refused when more than 60 seconds off |
| `X-AskRex-Signature` | hex HMAC-SHA256 of `timestamp + "\n" + body` with the server secret | Only the registered brain can call the door |

Some PHP-FPM setups drop the `Authorization` header; the brain therefore also sends the same token as `X-AskRex-Token`,
and the door accepts either.

So a call needs both the brain's server secret (proves "this is our brain") and a valid user token signed by REX itself
(proves "this user, now"). Neither alone is enough.

The server secret is shared between this REX server (`ai.service.secret`) and the brain's server registry. The user token
key (`ai.service.token_key`) is never shared.

## Methods

### `initialize`

Request:

```json
{ "jsonrpc": "2.0", "id": 1, "method": "initialize",
  "params": { "protocolVersion": "2025-06-18", "clientInfo": { "name": "ask-rex", "version": "1.0" } } }
```

Response:

```json
{ "jsonrpc": "2.0", "id": 1, "result": {
    "protocolVersion": "2025-06-18",
    "serverInfo": { "name": "rex-door", "version": "<REX release>" },
    "capabilities": { "tools": {} },
    "rex": { "serverId": "client-acme-prod", "ctx": "backoffice",
             "facts": { "backoffice_name": "Acme", "timezone": "Europe/Amsterdam",
                        "user": { "id": 1042, "name": "Pat", "language": "en" },
                        "sees_all_projects": false, "project_count": 12,
                        "qa_mode": false, "code_review": true, "api_tools": false, "api_writes": false,
                        "views": [ { "name": "v_visits", "columns": [ "visit_id", "..." ], "description": "..." } ],
                        "diagnose_ticket": "" },
             "capabilities": { "code_review": true, "browser_tests": false } } } }
```

`rex.facts` (backoffice door, phase 5) are the server's and the user's details the brain needs for the system prompt;
the brain writes the prompt itself (`src/Prompt/BackofficePrompt.php`), so its wording is the same on every server.
`views` are the views `run_sql` accepts on this server. `diagnose_ticket` is set in Diagnose mode. Older backoffice
doors and the app door send their prompt as `rex.systemBlocks` instead; the brain uses it when there are no facts.

`rex.capabilities` (phase 5, backoffice door) says which brain-side tools this user may get:

- `code_review`: the code tools run in the brain on its mirror of the repositories (`search_code`, `read_code`,
  `find_implementation`, `find_code_changes`, `get_code_diff`, `run_code_checks`). The door no longer offers them;
  `column_usage` stays in the door (it needs the server's views).
- `browser_tests`: Tester mode may use the brain's test browser (never in Diagnose mode, never on production servers).
  When the user switched "Test in browser" on, the brain adds its browser-testing instructions. It also sends
  `"_meta": { "askrex/browser": true }` in the `initialize` params, for older doors that still send `systemBlocks`.

### `askrex/browserLogin` and `askrex/browserLogout` (phase 5)

Only when `browser_tests` is true. `askrex/browserLogin` (no params) makes a "remember me" login of the server's
browser-test user (`ai.browser_tests.user_id`), no password, and removes this user's previous one:

```json
{ "result": { "cookie": { "name": "_rexidx", "value": "<64 hex>" }, "base_url": "http://test.example" } }
```

The brain opens pages only of origins in its `browser.allowed_origins`. `askrex/browserLogout` with
`{ "cookie": "<value>" }` ends that login (only the one made for this user); result `{ "ok": true|false }`.

### `tools/list`

Returns the tools this user may use on this server right now (rights, server switches such as test-data tools only on
allowlisted test servers; write tools only propose, see below).

```json
{ "jsonrpc": "2.0", "id": 2, "method": "tools/list" }
```

```json
{ "jsonrpc": "2.0", "id": 2, "result": { "tools": [
    { "name": "get_visits",
      "description": "Visits (calls carried out) with project, location, user, date, QC status...",
      "inputSchema": { "type": "object", "properties": { "...": {} } },
      "annotations": { "readOnlyHint": true, "kind": "read" } } ] } }
```

`annotations.kind` is `read`, `write` (proposes a change that needs Confirm in REX, see below) or `record` (writes at
once, but only Ask REX's own records in REX: test plans, test rounds and results, feedback on AI QC verdicts; never
business data). Tools for test servers only (test data) are offered only where REX's QA mode is on. The full list per
REX release is in `tool-catalog.json`, generated from REX's own tool and action registries.

### `tools/call`

```json
{ "jsonrpc": "2.0", "id": 3, "method": "tools/call",
  "params": { "name": "run_sql", "arguments": { "sql": "SELECT ...", "title": "Visits per week" } } }
```

Success:

```json
{ "jsonrpc": "2.0", "id": 3, "result": {
    "content": [ { "type": "text", "text": "<the tool's result as JSON text>" } ],
    "structuredContent": { "title": "...", "columns": ["..."], "rows": [["..."]], "truncated": false },
    "isError": false } }
```

A tool that refuses (wrong input, out of scope) answers with `isError: true` and the reason in `content[0].text`, so the
model can correct itself; that is not a JSON-RPC error.

### Write tools (phase 4): propose, never change

A `write` tool only proposes. The brain sends the id of its conversation in `params._meta`:

```json
{ "jsonrpc": "2.0", "id": 4, "method": "tools/call",
  "params": { "name": "propose_action", "arguments": { "action": "save_gallery_tag", "params": { "...": {} } },
              "_meta": { "askrex/conversationId": 812 } } }
```

Without it the door refuses with `-32602`. The door checks the proposal with the user's rights (the action's preview),
stores it in REX's `ai_actions` (status `pending`, with that conversation id) and returns only the card, never the payload:

```json
"structuredContent": { "action": { "id": 431, "title": "...", "summary": ["..."], "warnings": [] } }
```

The brain shows the card; it cannot run it. Confirm and Cancel go to REX in the user's own session
(`/assistant/action/{id}/confirm|cancel`), which checks the rights and the preview again and runs the action with
today's code. REX then posts the outcome to the brain, signed like every REX → brain request:

```
POST /v1/action/result   { "conversation_id": 812, "action_id": 431, "action": "do:save_gallery_tag",
                           "text": "...", "links": [...], "tables": [...] }
→ 200 { "message": { "id": ..., "role": "assistant", "text": "...", "links": [...], "tables": [...] } }
```

The brain adds it to the conversation (so the model knows the created ids) only when the conversation belongs to the
user and shows the card of that action; otherwise `404`, and REX stores the result in its own conversation (an action
proposed before the switch to the brain). A proposal does not expire, as in REX today.

## Diagnose mode (backoffice door)

A developer looks into a ticket on a REX server. REX puts `mode` = `diagnose` and the ticket key `tkt` in the user
token it signs (only for users with `backoffice-ai-diagnose`, and only with a ticket key), so the door, not the brain,
enforces the mode:

- `tools/list` offers only read tools: the data, setup, knowledge, Jira and code read tools, plus
  `diagnose_code_version`, `diagnose_error_log`, `diagnose_audit_log` and `diagnose_unmask`. No write, record, test
  data, browser or API tools; calling one returns `-32002`.
- Every result is masked: emails, phone numbers, addresses, names of people and free text (answers, comments) become
  `[email]`, `[phone]`, `[address]`, `[name]`, `[text, N chars]`. Ids, dates, statuses and settings stay. Audit log
  values (JSON) are masked by their own keys.
- `diagnose_unmask` returns one value of a `v_*` view unmasked, with a reason of at least a sentence.
- Every tool call is a row in `ai_diagnose_log` on the REX server: user, ticket, conversation, tool, input, outcome,
  number of masked values, and the reason of an unmask.
- The brain routes Diagnose as task type `diagnose` and gives it the step budget of Developer mode.

## Errors (JSON-RPC `error`)

| Code | Meaning |
| --- | --- |
| `-32700` | Body is not valid JSON |
| `-32600` | Not a valid JSON-RPC request |
| `-32601` | Unknown method |
| `-32602` | Unknown tool or invalid arguments |
| `-32001` | Not authorised (signature, server id, user token or rights); no detail given |
| `-32002` | Tool not allowed for this user or on this server |
| `-32003` | Rate limit reached |
| `-32004` | Door switched off on this server |
| `-32603` | Internal error (logged on the REX side with a reference id, returned in `error.data.ref`) |

## Limits

- Request body: at most 256 KB. Response: at most 2 MB; larger results are cut and marked `truncated`.
- Tables: at most 500 rows (as `ReadonlyDb::MAX_ROWS`); SQL runs with a 15-second timeout on the read-only connection.
- Per user: at most 60 tool calls per minute; per server: at most 600 per minute.
- One tool call must answer within 30 seconds, or the door returns `-32603` and stops the query.

## Logging (door side)

Every call is logged on the REX server: time, server id, user id, `ctx`, method, tool name, duration, result size, error
code, and the brain request id from the optional header `X-AskRex-Request`. Arguments are logged without values longer than
200 characters; no results are logged.

## Versioning

The door reports its REX release in `serverInfo.version`. Tools are added in a backwards-compatible way; a removed or
changed tool gets a new name. The brain reads `tools/list` per question, so it always uses what the server offers.
