# RingCX Interaction Importer

Stores RingCX interaction data in MariaDB (database `ringcx_interactions`) from two sources:

1. **Integration API (polling):** `interaction-metadata` (v2) is fetched every 15 minutes by a systemd timer and written to `interactions`. A backfill script loads historical data.
2. **Webhook (push):** RingCX Web Services post call events and segments to `receive.php`. Segments go to `interactions_realtime`, everything else to `webhook_events`.

## Tables

| Table | Source | Content |
|---|---|---|
| `interactions` | API | Complete segments, keyed by `segment_id` |
| `interactions_realtime` | Webhook | Segments from webhook posts, keyed by `segment_id` |
| `webhook_events` | Webhook | Raw payloads that carry no segment (call starts, gateway events incl. dispositions) |

Both `interactions` tables have virtual columns `agent_disposition`, `system_disposition` and `agent_notes`, derived from the stored JSON (`sql/migration-dispositions.sql`).

Timestamps are stored in UTC.

## API importer

- The timer `ringcx-interactions.timer` runs `bin/import.php` every 15 minutes.
- Each run queries a 30-minute window that ends 35 minutes in the past. The overlap catches late-arriving segments. Rows are upserted with `ON DUPLICATE KEY UPDATE`.
- **Rate limit:** max. 9 requests per 15 min and 3 per 60 s per sub-account. The importer keeps a local sliding-window budget (`requests.json`) and sends nothing without budget. It does not retry on 429.
- The API rejects windows that end less than 5 minutes before now.

### Backfill

```
php bin/backfill.php 'YYYY-MM-DD HH:MM' 'YYYY-MM-DD HH:MM' [config.php]
```

Works in 3-hour windows (the API maximum), waits when the rate-limit budget is used up, and clips the last window to end 5 minutes in the past. Requests use `includeNonAgentSessions=true`. How far back data exists depends on the account's retention period.

## Webhook receiver

- Endpoint: `POST /receive.php?secret=…` (or header `X-Webhook-Secret`). Without a valid secret it returns 401.
- Accepts a single event, a list of events, or an object with a `segments` list (`uui` plus segments). The segment format is mapped to the same fields the API importer uses.
- Payloads without a segment go to `webhook_events`. Malformed bodies are logged to `/var/log/ringcx-webhook/webhook-invalid.log`, unknown formats to `webhook-unknown.log`.
- Served by Apache on `127.0.0.1:8110` (`deploy/rc-webhook.conf`), exposed through the Cloudflare tunnel.

Deploy with `sudo sh deploy/deploy-webhook.sh`. It copies `lib/`, `webhook/` and `config.php` to `/var/www/ringcx-interactions`.

## Setup

1. Schema: `mysql ringcx_interactions < sql/schema.sql`, then `sql/migration-dispositions.sql`. The webhook tables are created as `interactions_realtime` (same structure as `interactions`) and `webhook_events`.
2. Copy `config.example.php` to `config.php` and fill in the account IDs, the database password and `webhook_secret`. `config.php` is not versioned.
3. Test a run: `sudo php bin/import.php config.php`
4. Enable the timer: `sudo cp systemd/ringcx-interactions.* /etc/systemd/system/ && sudo systemctl daemon-reload && sudo systemctl enable --now ringcx-interactions.timer`

## Notes and risks

- **Shared OAuth client:** The login uses the same RingEX/RingCX client as the wallboards and SuiteCRM. A new JWT login can invalidate refresh tokens used there. The importer only logs in when its cached token has expired (`/var/lib/ringcx-interactions/token.json`). A dedicated JWT application for the importer is the cleaner option.
- The service runs as root because the RingCX credentials live in the wallboard config, which only `www-data` may read.
- The webhook secret appears in the request URL and therefore in access logs. Rotate it if the URL has been shared.
- The existing table `RingCX.interaction` (empty, only `callid`) is not used.
