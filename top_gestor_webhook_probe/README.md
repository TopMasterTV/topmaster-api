# Top Gestor webhook probe

Temporary read-only receiver for validating `customer.renewed`. It does not load
the operational backend or access PostgreSQL.

## Isolation

- The dedicated Dockerfile copies only this probe's `src/` and `public/`.
- The image does not install PDO or PostgreSQL extensions.
- Do not configure `DATABASE_URL`.
- Only customer `143528` and event `customer.renewed` are accepted.
- Expiration dates are never written. Duplicate claims are ephemeral `/tmp` files.
- Bodies, tokens, credentials, secrets and complete signatures are never logged.

## Environment

Required:

- `TOPGESTOR_WEBHOOK_SECRET` (at least 32 bytes)
- `TOPGESTOR_API_TOKEN` (read-only token)
- `TOPGESTOR_ALLOWED_CUSTOMER_ID` (exactly `143528`)
- `TOPGESTOR_EXPECTED_GP_PRODUCT_ID`

Optional:

- `TOPGESTOR_EXPECTED_GP_PRODUCT_NAME` (default `Sistema GP`)
- `TOPGESTOR_BASELINE_EXPIRATION` (`Y-m-d`, comparison only)
- `TOPGESTOR_DELIVERY_DIR` (default under `/tmp`)
- `TOPGESTOR_DIAGNOSTIC_MODE` (default disabled; use exactly `1` only for the controlled diagnostic)
- `TOPGESTOR_RENEWAL_CAPTURE_MODE` (default disabled; use exactly `1` for one controlled `customer.renewed` capture)
- `TOPGESTOR_CAPTURE_CORRELATION_KEY` (at least 32 bytes; required only in renewal capture mode and distinct from the webhook secret)

## Endpoints

- `GET /health`
- `POST /webhooks/top-gestor`

After publication, register:

```text
https://<isolated-render-service>.onrender.com/webhooks/top-gestor
```

## Render plan

1. Create a new Web Service. Do not reuse production or the automatic-update Cron Job.
2. Select Docker, repository-root build context, and Dockerfile
   `top_gestor_webhook_probe/Dockerfile`.
3. Disable Auto-Deploy and configure health check `/health`.
4. Use one instance and add only the environment above. Confirm `DATABASE_URL` is absent.
5. Deploy only after publication authorization.
6. Configure the Top Gestor webhook only after separate authorization.
7. Remove the webhook and temporary service after the controlled test.

The Docker build runs PHP lint for the receiver and the complete synthetic test
suite. A syntax error or failed test stops the image build. Test files are
removed before the service starts.

## Signature assumption

The probe strictly accepts:

```text
X-Hub-Signature-256: sha256=<64 lowercase hexadecimal characters>
```

It calculates HMAC-SHA-256 over the exact raw body and uses `hash_equals`.
Before deployment, compare this with the contract displayed by the Top Gestor
panel. Stop if the panel documents a different canonical format.

## Header diagnostic mode

Diagnostic mode is disabled by default. To enable it temporarily, set:

```text
TOPGESTOR_DIAGNOSTIC_MODE=1
```

Remove the variable or set any value other than exactly `1` to disable it. In
this mode the receiver is observation-only: it never validates a request as
authenticated, parses the JSON, claims a delivery, calls the REST API, or
accesses a database. It logs only whether the two authentication headers are
present, the structural HMAC format, a fixed content-type category, body byte count,
and a validation result code. Header values and body content are never logged.

For a non-empty body within the size limit it returns HTTP 200 with
`accepted=false`, `authenticated=false`, and `processed=false`. The 200 avoids
an uncontrolled retry storm during the one-event diagnostic; it does not mark
the event as authenticated or processed by the probe. Empty or oversized bodies
return 413. After the observation, disable diagnostic mode before any normal
validation test.

## Sanitized renewal capture mode

Renewal capture is disabled by default. Enable it temporarily with:

```text
TOPGESTOR_RENEWAL_CAPTURE_MODE=1
TOPGESTOR_CAPTURE_CORRELATION_KEY=<independent random secret with at least 32 bytes>
```

The correlation key must be independent from `TOPGESTOR_WEBHOOK_SECRET`. The
mode preserves normal HMAC validation and only inspects `customer.renewed`
after `delivery_id` is present and customer `143528` is confirmed. Other
events, including `webhook.test`, keep the existing `202 EVENT_IGNORED`
behavior and never call the REST API.

The capture records bounded, sanitized schema paths and value types; presence
and format categories for known identifiers and temporal fields; keyed,
domain-separated correlation HMACs only for delivery or renewal identifiers;
the format of REST `updated_at`; and whether the current expiration is
`equal`, `before`, or `after` the configured baseline. It never logs payload
values, raw identifiers, credentials, tokens, secrets, signatures, complete
bodies, or personal data. It never accesses a database or changes expiration.

A successful capture returns HTTP 200 with `accepted=false`,
`authenticated=true`, `processed=false`, and code
`RENEWAL_CAPTURE_CONFIRMED`. A REST failure returns HTTP 502 with
`RENEWAL_CAPTURE_REST_FAILED`, releases the ephemeral delivery claim, and does
not convert the failure into success. Remove the mode variable immediately
after the controlled capture.

## Synthetic test

```text
php top_gestor_webhook_probe/tests/run.php
```

The test uses a fake API client and makes no external request.

## Mateus additional-sync completion gate

The temporary REST diagnostic is fixed in code to external customer `143502`,
local client `470`, and system `756`. It accepts only
`POST /diagnostics/top-gestor/additional-accesses/mateus`. Authentication uses
an HMAC-SHA256 over `method + newline + path + newline + unix timestamp`, with
the existing `TOPGESTOR_WEBHOOK_SECRET`. The request supplies the timestamp in
`X-Topmaster-Diagnostic-Timestamp` and `sha256=<hex>` in
`X-Topmaster-Diagnostic-Signature`; timestamps outside five minutes are
rejected. The endpoint performs one read-only REST request and atomically
refuses every later request in the same deployment. It returns only the six
sanitized access indicators. The Top Gestor REST token is never accepted as
inbound authentication.

Temporary webhook configuration:

```text
TOPGESTOR_ADDITIONAL_ACCESS_DIAGNOSTIC_ENABLED=1
```

Keep the additional enqueue flag disabled while running the diagnostic. After
one successful response, remove the diagnostic activation variable and deploy the same
revision again; the endpoint then fails closed without touching the normal
webhook route.

The controlled queue rollout requires the same scope in both services:

```text
TOPGESTOR_ADDITIONAL_SYNC_SCOPE=143502:470
```

Configure the scope on the webhook before setting
`TOPGESTOR_ADDITIONAL_SYNC_ENQUEUE_ENABLED=1`, and configure it on the
additional-sync Cron Job before its next execution. The webhook only matches
systems owned by local client `470`; the worker only claims jobs carrying both
external customer `143502` and local client `470`. Existing out-of-scope queue
rows remain untouched.

Rollback is configuration-only: remove or set the enqueue flag to a value
other than exactly `1`. The principal webhook remains operational and the
worker scope continues to prevent out-of-scope claims. Do not remove the scope
while the controlled rollout is active; a missing or malformed scope makes
worker startup fail with `ADDITIONAL_SYNC_CONFIGURATION_INVALID`.
