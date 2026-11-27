# Contract: server registry

The brain keeps one row per REX server. It is how the brain knows where a server's doors are, how to sign calls to them,
which models that client allows, and whether the server is switched on.

## Table `servers` (central database)

| Column | Type | Meaning |
| --- | --- | --- |
| `id` | varchar(64), primary key | Server id, e.g. `client-acme-prod`; equals `ai.service.server_id` in that REX config |
| `name` | varchar(190) | Readable name, e.g. "Acme production" |
| `environment` | enum('production','test','development') | Test-data tools are only offered on `test` and `development` |
| `backoffice_door_url` | varchar(255) | e.g. `https://acme.rexsolution.com/mcp` |
| `app_door_url` | varchar(255), null | e.g. `https://acme-api.rexsolution.com/apiv2/mcp` |
| `secret_encrypted` | varchar(255) | The server secret, encrypted with the brain's master key; not a hash, because the brain needs the secret itself to sign door calls and to check calls from REX |
| `allowed_providers` | json | e.g. `["own","gemini","claude"]`; a client that forbids cloud AI has `["own"]` |
| `monthly_budget_usd` | decimal(10,2), null | Budget for that client; null = no limit |
| `status` | enum('active','paused','retired') | Only `active` servers are served |
| `created_at`, `updated_at` | datetime | |

## Calls from REX to the brain

Every request from a REX proxy to the brain carries:

| Header | Value |
| --- | --- |
| `X-AskRex-Server` | The server id |
| `X-AskRex-Timestamp` | Unix seconds (60-second window) |
| `X-AskRex-Signature` | hex HMAC-SHA256 of `timestamp + "\n" + body` with the server secret |
| `Authorization` | `Bearer <user token>` for the user asking (forwarded to the doors, not checked by the brain beyond its shape) |

The brain refuses unknown, paused or retired servers and bad signatures (HTTP 401).

## Per-client data in the brain

Every per-client table of the brain (`ai_conversations`, `ai_messages`, `ai_attachments`, `ai_actions`, test plans, QC
history) has a `server_id` column, and every query filters on it. The knowledge base (`ai_knowledge`,
`ai_knowledge_modules`, `ai_module_summaries` and their vectors) is shared by all clients.

## Adding a server

1. Choose the server id and generate a server secret (32 random bytes).
2. Insert the row in `servers` (status `paused`).
3. On the REX server set `ai.service.url`, `ai.service.server_id`, `ai.service.secret` and a new `ai.service.token_key`.
4. Create the SELECT-only database user (`docs/setup/readonly-db-user.sql`) and set `db_readonly.required` on.
5. Run the golden questions against that server; set the status to `active`.

Rolling back a server: clear `ai.service.url` in its REX config; REX then uses its in-process Ask REX again.
