# Ask REX browser runner

Headless Chromium for **Tester mode with "Test in browser"**: Ask REX carries out test steps itself in a real browser
and the tester watches the actions and screenshots live in the chat. The brain talks to this service (`src/Browser`);
the AI model never does. One runner serves every test server; the door of each server logs the browser in as its
browser-test user (`askrex/browserLogin`).

Only for test/staging servers and developer PCs, never for live servers.

## Install

```
cd tools/browser-runner
npm install
npx playwright install chromium
```

## Start

```
RUNNER_SECRET=<at least 16 characters> RUNNER_ALLOWED_ORIGINS=http://localhost RUNNER_PORT=8790 node server.js
```

On Windows (PowerShell):

```
$env:RUNNER_SECRET="..."; $env:RUNNER_ALLOWED_ORIGINS="http://localhost"; node server.js
```

`RUNNER_ALLOWED_ORIGINS` lists the test servers' backoffice addresses (comma separated). On a server keep it running as
a service (pm2 or systemd). Settings: `RUNNER_PORT` (8790), `RUNNER_MAX_ACTIONS` (300 per session),
`RUNNER_MAX_MINUTES` (30), `RUNNER_IDLE_MINUTES` (10).

## Brain config (`config.php`, `browser`)

```php
'browser' => [
    'enabled' => true,
    'runner_url' => 'http://127.0.0.1:8790',
    'runner_secret' => '...',              // the same as RUNNER_SECRET
    'allowed_origins' => ['http://localhost'],
],
```

REX's in-process Ask REX (the rollback, `ai.service.url` empty) can use the same runner through its own
`ai.browser_tests` settings until the in-process code is removed.

## Safety

- Listens on 127.0.0.1 only; every call needs the secret.
- Pages outside `RUNNER_ALLOWED_ORIGINS` are blocked.
- The login is a session cookie made by the door for the server's browser-test user; no password is used.
- Sessions end after the action, time and idle limits.
