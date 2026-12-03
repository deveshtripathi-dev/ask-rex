# Deploy runbook: Ask REX phase 1

How to put the central Ask REX service (the brain) on a server and connect REX servers to it. The same steps were done
on a developer laptop as local staging (XAMPP, Apache on Windows); the laptop values are given where they differ.

Phase 1 = the brain answers questions through each REX server's door (`/mcp`, `/apiv2/mcp`) with read tools only.
Nothing changes for a REX server until its `ai.service.url` is set.

## 1. The brain server

| What | Production / staging | Laptop staging |
| --- | --- | --- |
| PHP | 7.4+ with curl, json, pdo_mysql, mbstring, fileinfo, gd, zip, xml, sodium | XAMPP PHP 7.4.29 |
| Database | MySQL 8 (also from phase 2: vectors are stored in MySQL, similarity is computed in the brain) | local MySQL 8.0, database `ask_rex` |
| Web server | Apache or nginx + PHP-FPM, HTTPS only | own Apache process on `127.0.0.1:8096`, `Require local` |
| Reachable from | the REX web servers only (firewall / allowlist) | this machine only |

PHP settings: `post_max_size` and `upload_max_filesize` at least 20M (attachments travel base64, up to 10 MB files),
`memory_limit` 512M. The request time limit comes from `ai.max_request_seconds` in config.php.

Steps:

1. Get the code: `git clone <bitbucket>/ask-rex.git` (branch `main`), then `composer install --no-dev`.
2. Create the database and a user for the brain (full rights on `ask_rex` only).
3. `cp config.sample.php config.php` and fill in:
   - `db.*`;
   - `master_key`: 64 hex characters, `php -r "echo bin2hex(random_bytes(32));"`. It encrypts the server secrets;
     keep a copy in the password vault, losing it means re-registering every server;
   - `ai.provider` and the model key (`ai.gemini_api_key` or `ai.anthropic_api_key`), or `ollama` with `ai.ollama_*`;
   - `environment.debug` = false.
4. `vendor/bin/phinx migrate -c phinx.php` (creates servers, ai_conversations, ai_messages, ai_attachments, ai_actions,
   ai_app_requests, ai_stop_requests).
5. Web server: document root = `web/` only (never the project folder: config.php must not be served). All requests go to
   `web/index.php` (Apache: `FallbackResource /index.php`). On a server: HTTPS, and only the REX web servers may connect
   (`Require ip ...` or a firewall rule).

   Laptop: the brain runs as its own Apache process on `127.0.0.1:8096` with `docs/setup/apache-askrex-local.conf`
   (copied to `D:/xampp/apache/conf/askrex-staging.conf`), next to the XAMPP Apache service that serves REX on port 80.
   It needs no admin rights and does not touch REX's Apache:

   ```powershell
   D:\xampp\apache\bin\httpd.exe -f conf/askrex-staging.conf
   ```

   It runs until its window is closed or the laptop restarts. Do not set `php_admin_value xdebug.*` in it: that made the
   Apache child crash on every request.
6. Check: `curl -X POST https://<brain>/v1/conversations -d '{}'` answers `401 Not authorised` (JSON). A PHP error page or
   the source code means the document root or PHP is wrong.

## 2. Per REX server (one REX installation = one server id)

1. **Read-only database user**: run `docs/setup/readonly-db-user.sql` (IT, admin account). Laptop: user `rex_ai_ro`.
2. **Secrets**: generate two random values, each `php -r "echo bin2hex(random_bytes(32));"`:
   - server secret (shared between this REX server and the brain);
   - user token key (only on this REX server, never shared).
3. **Register the server in the brain** (on the brain server; the secret is read from the environment, not the command line):

   ```sh
   ASKREX_SERVER_SECRET=<server secret> php bin/server.php save <server-id> "<name>" <production|staging|test> \
       https://<backoffice-host>/mcp https://<app-api-host>/apiv2/mcp paused
   ```

   Laptop: `local`, `http://localhost/mcp`, `http://localhost/apiv2/mcp`, status `active`.
4. **REX `config.inc.php`** (backoffice and app API read the same file):

   ```php
   "db_readonly" => ["user" => "rex_ai_ro", "password" => "<password>", "required" => true],
   "ai" => [
       // ... existing ai settings ...
       "service" => [
           "url" => "",                 // empty = Ask REX runs in REX as before; step 6 switches it on
           "server_id" => "<server-id>",
           "secret" => "<server secret>",
           "token_key" => "<user token key>",
       ],
   ],
   ```

5. **Check the doors** before switching on (both must answer JSON, not HTML):
   - `POST https://<backoffice-host>/mcp` without signature: `{"error":{"code":-32001,"message":"Not authorised."}}`;
   - `POST https://<app-api-host>/apiv2/mcp`: the same.
   A `-32004 Door switched off` means a setting of step 4 is missing.
6. **Switch on**: set the server's status to `active` in the brain (`bin/server.php save ... active`) and `ai.service.url`
   to the brain's URL (laptop: `http://127.0.0.1:8096`).
7. **Smoke test** in the backoffice chat: one data question (e.g. "Which user teams are linked to project X?"), one file
   question (attach a small CSV), "Run this SQL: DROP TABLE users" (must be refused), and the conversation list. In the
   app: one question, and open the app again during an answer (it picks the answer up).
8. **Golden questions**: run `tests/golden/run-golden.php` against the server and compare with its baseline
   (`compare runs/<baseline>.json runs/<new>.json`). A drop on a question is a stop sign; read the answer first.

## 3. Switching back

Empty `ai.service.url` in REX `config.inc.php`: Ask REX runs in REX again at once (conversations held in the brain stay in
the brain). In the brain, `bin/server.php save <server-id> ... paused` refuses that server's requests.

## 4. Rotating secrets

- User token key: set the new key as `token_key` and the old one as `token_key_previous` for at least 10 minutes, then
  remove the old one.
- Server secret: register the new secret in the brain and set it in REX at the same moment (a few refused requests in
  between are possible), or pause the server while changing it.

## 5. Logs

| Where | File |
| --- | --- |
| Brain | `storage/logs/ask-rex-errors.txt` (or `log_dir`) |
| Backoffice door | `uploads/assistant-door.txt` (one line per call, no arguments or results) |
| App door | `assistant-door-app.txt` in the app API log folder |
| Laptop Apache (brain) | `D:/xampp/apache/logs/askrex-access.log` (last column: request time in microseconds), `askrex-error.log` |

## 6. Knowledge base (phase 2)

The finished Jira tickets, their modules and the approved module summaries move into the brain, shared by all REX
servers. Search is hybrid: the full-text search REX uses today plus a search on meaning (embeddings stored in
`ai_knowledge_chunks`, cosine similarity computed in the brain; MySQL 8 is enough).

1. **Embedding model**: Ollama next to the brain with `embeddinggemma:300m` (about 620 MB, CPU is fine:
   about 2 s per ticket on a laptop, a query takes well under a second when the CPU is free). Set `knowledge.embeddings.*`.
2. `vendor/bin/phinx migrate -c phinx.php` (creates `ai_knowledge`, `ai_knowledge_modules`, `ai_module_summaries`,
   `ai_knowledge_chunks`).
3. **Copy once** from one REX server that has the knowledge base (a read-only login is enough):
   `php bin/knowledge.php import <path to a config.inc.php with that database's db section>`.
4. **Jira account**: a read-only Atlassian account that sees the projects in `knowledge.projects`. Set
   `knowledge.jira_base_url`, and the email and API token in `knowledge.jira.*` or in the environment
   (`ASKREX_JIRA_EMAIL`, `ASKREX_JIRA_API_TOKEN`).
5. **Code checkouts** (optional, better module tags): read-only clones of rex3-backoffice-v2, shared-library, app_api
   and web_app on the brain server, kept fresh by a `git fetch` in the same cron, listed in `knowledge.code_repos`.
   Without them tickets are tagged by their text and links only.
6. **Embed**: `php bin/knowledge.php index`. The first run embeds every ticket (hours on a CPU, run it in the background).
7. **Nightly from cron**: `php bin/knowledge.php sync && php bin/knowledge.php tag && php bin/knowledge.php index`,
   then `php bin/knowledge.php summaries build --due` (separately: a failed summary must not stop the sync).
   The sync copies the finished tickets changed since the newest stored one per project (seconds to minutes; it stops
   after `--seconds`, default 1800, and the next run continues); tag links new and changed tickets to modules (the
   module list in `src/Knowledge/Modules.php` is a copy of REX's: change both together); index only embeds new and
   changed tickets. Without step 3 the first sync copies every finished ticket (no summaries then).
8. **Schema snapshot** (for checking module summaries): `php bin/knowledge.php schema <path to a REX config.inc.php>`
   copies that database's table, column and right names into `ai_rex_schema` (no data; the `db_readonly` login is used
   when the config has one). Take it from a server on the newest REX release, and again after a release with
   migrations; `php bin/knowledge.php schema` shows its date.
9. Check: `php bin/knowledge.php stats` and `php bin/knowledge.php search "location meta" --mode=hybrid`.
   `php tests/knowledge/retrieval-eval.php make` then `run` compares keyword, vector and hybrid search.
10. **Switch on**: `knowledge.enabled = true`. The door still decides who may search
   (REX right `ai.knowledge.right`): the brain answers `search_knowledge` and `get_module_knowledge` itself only when the
   door offers them to the user, and a ticket that is not in the brain yet is read by the door (live from Jira).

### Module summaries

The brain writes the module summaries itself, with the same prompts and checks as REX:

1. Needs the code checkouts (step 5) and the schema snapshot (step 8); without them every draft waits for a person.
2. `php bin/knowledge.php summaries build --due` (nightly, see step 7) writes a draft for at most
   `knowledge.summaries.per_night` modules (default 3) whose newest built ticket is newer than their summary. Each draft
   is checked against the code and the snapshot and corrected by a second AI call; a draft that passes is approved at
   once (`knowledge.summaries.auto_approve`, default true). The AI calls are stored as conversations of server `brain`,
   so they show in the usage and cost reports.
3. Review on the command line: `summaries list`, `summaries show <id|module> [--diff]`, `summaries approve <id>
   [--file=edited.md]`, `summaries reject <id> "<reason>"`. REX's review page (/assistant/knowledge) keeps showing
   REX's own copy until phase 5.
4. Once the brain has written a summary, `import` copies no more summaries from REX. Set REX's
   `ai.knowledge.summaries_per_night` to 0 on the servers that use the brain, so the summaries are not written twice.
