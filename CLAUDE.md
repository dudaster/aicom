# AICOM Local — agent notes

## Layout

- `plugin/` — what ships to WordPress.org and staging, and nothing else. Code paths below are inside it.
- `tests/` — kept out of this repository; command line only, mounted at `/aicom-tests` in the container, outside the web folder:
  `docker compose exec -T wp php -d opcache.jit=0 -d memory_limit=1024M /aicom-tests/smoke.php`
- `docs/` — internal notes and wire contracts.
- `release.sh` — checks `plugin/` and copies it to the SVN trunk; it never commits.

## Cross-plugin channel

**`docs/MANAGEMENT-CHANNEL.md`** is the wire contract with AICOM Hub
(`~/projects/aicomhub/aicomhub`). Both sides are implemented (May 2026) —
read that doc before changing anything signed, the bytes are shared with the
Hub plugin and any mismatch breaks pairing/sync silently.

Local-side files involved:
- `includes/class-hub-signer.php` — HMAC canonical + sign/verify (mirror of `AICOMHUB_Signer`)
- `includes/class-hub-crypto.php` — sodium encryption of the management secret at rest
- `includes/class-hub-pairing.php` — pairing-token lifecycle, pairing store, nonce dedupe
- `includes/class-hub-channel.php` — REST routes `/pair` + `/management`, cron sync push
- `admin/pages/safety.php` — "AICOM Hub Pairing" card (token generation UI)
- DB v4.7: tables `wp_aicom_hub_pairings`, `wp_aicom_hub_nonces`
- DB v4.8: table `wp_aicom_idempotency_keys` (MCP tool-call idempotency, see `includes/class-idempotency.php`)

## Companion plugin

AICOM Hub is the central security broker — registers sites, holds HMAC
management secrets, opens temporary AI sessions, centralizes audit. It is
**not** a content editor — keep that boundary intact when adding new
management actions here.

## AICOMBase connector (v3.17.0)

**`docs/AICOMBASE-CONNECTOR.md`** documents the optional connector to AICOMBase
(`~/Projects/aicombase`, wire contract `docs/PROTOCOL.md`). Code: `includes/class-base-*.php`,
`admin/pages/base.php`. Tests: `tests/test-base-connector.php`.
