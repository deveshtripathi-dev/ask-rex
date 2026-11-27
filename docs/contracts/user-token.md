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
| `exp` | int | Expiry, Unix seconds; `iat + 300` (5 minutes) |
| `jti` | string | Random id (16 bytes, hex); used for one-use Confirm tokens in phase 4 |
| `ctx` | string | `backoffice` or `app`: which door and which tool set |
| `typ` | string | `user` for question tokens; `confirm` for Confirm tokens (phase 4) |

Example payload:

```json
{
  "iss": "client-acme-prod",
  "sub": "102024",
  "aud": "ask-rex-door",
  "iat": 1795800000,
  "exp": 1795800300,
  "jti": "9f2c4a71d3b84e0aa1c5f0e2b7d6c394",
  "ctx": "backoffice",
  "typ": "user"
}
```

No rights, names or e-mail addresses go in the token: the door reads the user's current rights from REX on every call, so a
right that is taken away works at once.

## Lifetime

- 5 minutes covers one question with all its tool calls (the brain stops a question after 150 seconds).
- A long conversation gets a new token with each new question.
- Clock skew allowed by the door: 30 seconds.

## Checks by the door (in this order)

1. Exactly three parts, valid base64url, `alg` is `HS256` (any other value, including `none`, is refused).
2. Signature matches, compared in constant time (`hash_equals`).
3. `aud` is `ask-rex-door`, `iss` is this server's own server id, `ctx` matches the door (backoffice or app).
4. `iat` is not in the future (beyond skew) and `exp` has not passed.
5. `sub` is an active REX user; the user's rights include the Ask REX right of that door
   (`backoffice-ai-assistant` or `rex-app-ai-assistant`) and not only `readonly` where the tool needs more.
6. For `typ` = `confirm` (phase 4): `jti` was not used before (stored until `exp`).

Any failure returns JSON-RPC error `-32001` (see `door-protocol.md`) without details on which check failed.

## Confirm tokens (phase 4, for reference)

A change shown on a card is confirmed with a separate token: `typ` = `confirm`, a 2-minute lifetime, one use only (`jti`),
and an extra claim `act` with the id of the stored proposal in REX. Only REX creates it, when the user clicks Confirm.

## Key handling

- `ai.service.token_key`: at least 32 random bytes, per REX server, in `config.inc.php` only.
- Rotation: REX may hold `token_key` and `token_key_previous`; the door accepts both for one day after a rotation.
