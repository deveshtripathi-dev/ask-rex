# Ask REX service

The central Ask REX service ("the brain") for REX. It runs the AI conversation for every REX server and reaches each
server's data only through that server's **door**, an MCP endpoint inside REX.

See the architecture document "Ask REX on MCP: Architecture and Plan" for the full design.

## The three parts

| Part | Where | What |
| --- | --- | --- |
| Brain | This repository, one central deployment | Agent loop, model clients and router, prompts, conversations, attachments, usage and budget, knowledge base (Jira sync, vector search), `ai_*` tables, MCP client |
| Door | Inside REX on every server (`rex3-backoffice-v2`, `app_api`) | Rights and scope, scoped views, read-only database access, read tools, and write tools that only propose (Confirm runs in REX) |
| Screens | Inside REX on every server | Backoffice chat and panel, the app's Ask REX screen; they reach the brain through a small REX proxy |

The brain never holds a REX database login. REX signs a short-lived user token; the brain only forwards it and the door
checks it. See `docs/contracts/`.

## Phases

0. **Preparation** (this stage): repository, contracts, tool catalog, golden questions, read-only database user.
1. Brain and read door, behind the `ai.service.url` switch in REX.
2. Knowledge on vectors (hybrid full-text and vector search; embeddings stored in MySQL 8, similarity computed in the
   brain, since MySQL 9 Community has no vector search).
3. Model router: cloud APIs (Gemini, Claude) and our own open-weight model (provider `own`, any OpenAI-compatible
   server such as vLLM), rules per task type, the client's allowed providers, fallback, cost per provider. Built; the
   GPU pilot and the rules per task type wait for decisions.
4. Actions through the door: the door stores the proposal in REX, Confirm runs in REX (backoffice and app). Also:
   exports (run or schedule an earlier export; REX makes the file, the user downloads it from REX), push
   notifications and news (the card shows the text and the recipients), test-data tools hidden on production
   servers, router rules per task type, and Diagnose mode (read only, personal data masked, logged per ticket).
   Security checks of a door: `tests/security/door-security.php` (development and test servers only).
5. Rollout to all servers and removal of the old in-process Ask REX code. Built first: the code tools on a central
   mirror of the repositories (`code`, `bin/code.php`) and the test browser in a central runner (`browser`), offered
   when the door's `initialize` says `code_review` / `browser_tests`.

## Layout

- `src/` - service code (namespace `AskRex\`), from phase 1.
- `migrations/` - Phinx migrations of the central database.
- `docs/contracts/` - user token, door protocol, server registry, tool catalog.
- `docs/setup/` - deploy runbook and setup scripts for REX servers (read-only database user).
- `bin/` - command-line tools: `server.php` (server registry), `knowledge.php` (knowledge import, embeddings, search),
  `usage.php` (cost per server and provider), `code.php` (code mirror: clone, fetch, status, try the code tools).
- `src/Prompt/` - the system prompt of backoffice questions, written from the door's facts (`rex.facts`).
- `tools/browser-runner/` - the central test browser (Node and Playwright) for "Test in browser"; see its README.
- `tests/golden/` - golden questions and their runner, the regression test for every phase.
- `tests/knowledge/` - retrieval test of the knowledge search (keyword vs vector vs hybrid).

## Requirements

PHP 7.4 or newer, Composer, MySQL 8 for the central database.
