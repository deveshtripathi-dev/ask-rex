# Contract: user token

The user token says "this REX user, on this REX server, for the next few minutes". REX creates it for every question; the
brain only forwards it to the door; the door checks it and acts with exactly that user's rights.

## Who does what

| Party | Role |
| --- | --- |
| REX (backoffice or app proxy) | Signs a new token for the logged-in user with each request to the brain |
| Brain | Stores nothing of it; sends it unchanged with every door call of that request |
| Door (same REX server) | Verifies signature, audience, server and expiry; builds the user's scope from `sub` |

The signing key exists only on the REX server (`ai.service.token_key`). The brain cannot create or change a token, so it can
never act as a user on its own, and a token from one server is useless on another.

## Format

A JSON Web Token, algorithm **HS256** (HMAC-SHA256), compact form `header.payload.signature`, base64url without padding.

Header:

```json
{ "alg": "HS256", "typ": "JWT" }
```

Payload (claims):

| Claim | Type | Meaning |
| --- | --- | --- |
| `iss` | string | Server id of the REX server that signed it, e.g. `client-acme-prod` |
| `sub` | string | REX user id (`users.id`), as a string |
| `aud` | string | Always `ask-rex-door` |
| `iat` | int | Issued at, Unix seconds |
| `exp` | int | Expiry, Unix seconds; `iat + 900` (15 minutes) |
| `jti` | string | Random id (16 bytes, hex), for the logs |
| `ctx` | string | `backoffice` or `app`: which door and which tool set |
| `typ` | string | Always `user` (there are no Confirm tokens, see below) |
| `mode` | string | Optional. `diagnose`: the door works in Diagnose mode (see `door-protocol.md`, Diagnose mode) |
| `tkt` | string | With `mode` = `diagnose`: the Jira ticket key (e.g. `RD-391`), logged with every tool call |

Example payload:

```json
{
  "iss": "client-acme-prod",
  "sub": "102024",
  "aud": "ask-rex-door",
  "iat": 1795800000,
  "exp": 1795800900,
  "jti": "9f2c4a71d3b84e0aa1c5f0e2b7d6c394",
  "ctx": "backoffice",
  "typ": "user"
}
```

No rights, names or e-mail addresses go in the token: the door reads the user's current rights from REX on every call, so a
right that is taken away works at once.

## Lifetime

- 15 minutes covers one question with all its tool calls. The brain stops offering tools after 150 seconds, but a slow
  model can take minutes per answer (8 minutes seen with Gemini on 2026-12-05); 5 minutes was too short. A token alone
  cannot call a door: every request also needs the brain's HMAC signature with the server secret.
- A long conversation gets a new token with each new question.
- Clock skew allowed by the door: 30 seconds.

## Checks by the door (in this order)

1. Exactly three parts, valid base64url, `alg` is `HS256` (any other value, including `none`, is refused).
2. Signature matches, compared in constant time (`hash_equals`).
3. `aud` is `ask-rex-door`, `iss` is this server's own server id, `ctx` matches the door (backoffice or app).
4. `iat` is not in the future (beyond skew) and `exp` has not passed.
5. `sub` is an active REX user; the user's rights include the Ask REX right of that door
   (`backoffice-ai-assistant` or `rex-app-ai-assistant`) and not only `readonly` where the tool needs more.

6. With `mode` = `diagnose`: the user has `backoffice-ai-diagnose` and `tkt` is a Jira ticket key.

Any failure returns JSON-RPC error `-32001` (see `door-protocol.md`) without details on which check failed.

## No Confirm tokens (phase 4)

An earlier draft had a `confirm` token for running a proposed change through the door. It is not used: the door only
stores proposals, and Confirm runs in REX in the user's own logged-in session (`door-protocol.md`, write tools). So no
token, and nothing the brain can send, ever changes REX business data (record tools write only Ask REX's own test and
QC records, see `door-protocol.md`).

## Key handling

- `ai.service.token_key`: at least 32 random bytes, per REX server, in `config.inc.php` only.
- Rotation: REX may hold `token_key` and `token_key_previous`; the door accepts both for one day after a rotation.
