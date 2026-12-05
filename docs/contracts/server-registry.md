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
| `allowed_providers` | json | e.g. `["own","gemini","claude"]`; a client that forbids cloud AI has `["own"]` ("own" also covers a local Ollama model). Enforced by the model router; set with `php bin/server.php providers <id> own,gemini` |
| `monthly_budget_usd` | decimal(10,2), null | Budget for that client; null = no limit |
| `status` | enum('active','paused','retired') | Only `active` servers are served |
| `created_at`, `updated_at` | datetime | |

## Which model answers (model router)

For every question the brain takes the providers that `ai.router.rules` lists for the task type (`app` for the field app, else
the backoffice chat mode: `assistant`, `setup`, `qc`, `tester`, `api`, `developer`, `diagnose`; else `default`), in order, and keeps those that are configured in the brain
and allowed by the server's `allowed_providers`. The first one answers. If it is not available (not reachable, out of
quota or credit, overloaded) on the first model call of a new conversation, the next one answers and the conversation
switches to it. A stored conversation is always continued by the provider that wrote it; when that provider is no longer
allowed, the next question starts a new conversation. Without rules, the one provider of `ai.provider` answers (as before
the router). No allowed and configured provider: HTTP 503.

Cost per server, provider and model: `php bin/usage.php [YYYY-MM] [server_id]`.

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
