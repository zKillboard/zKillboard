# R2Z2 client instructions

These instructions are for agents writing applications that consume R2Z2, zKillboard's public live killmail feed and historical archives.

## Sources and endpoints

- Base URL: `https://r2z2.zkillboard.com`.
- Read the [API catalog](https://zkillboard.com/api/api.json) and [API documentation](https://zkillboard.com/api/docs/) before implementing requests. Use the documented endpoints; do not invent filters or scrape zKillboard pages.
- Use the live feed for ongoing ingestion and daily archives for bulk history or recovery after an outage.

| Path | Response |
| --- | --- |
| `/ephemeral/sequence.json` | Object containing a recent `sequence` number. |
| `/ephemeral/{sequence}.json` | One killmail envelope, including raw ESI data and zKillboard metadata. |
| `/history/totals.json` | Object mapping UTC dates (`YYYYMMDD`) to archived killmail counts. |
| `/history/{YYYYMMDD}.json` | Object mapping killmail IDs to hashes. |
| `/history/raw/{YYYYMMDD}.json` | Object mapping killmail IDs to raw ESI killmail objects. |

Static `.json` URLs do not have trailing slashes. Archive objects are maps, not arrays; their JSON keys are strings.

## HTTP behavior

- Send a non-empty, descriptive `User-Agent` identifying the application and a maintainer contact or project URL. Enable compression and let the HTTP client decompress responses.
- Stay below the documented limit of 15 requests per second per IP across all workers and endpoints. Space requests out; do not use parallel bursts to catch up.
- More than 50 HTTP 404 responses (the default configurable threshold) per IP in one fixed UTC minute triggers a one-hour block on all paths at `r2z2.zkillboard.com`, including archives. Cached 404s count. Coordinate retries across workers sharing an IP and back off further when repeated 404s accumulate. Other hostnames are unaffected.
- More than 10 requests per IP to `/ephemeral/sequence.json` in one fixed UTC minute also triggers that block, regardless of HTTP method or response status, including cached successes. Query strings do not change path matching. Use it as a starter; check it no more often than once every few minutes, if needed at all after startup.
- Set connection and response timeouts. Check the HTTP status and validate JSON before processing it. An error page is not a killmail.
- Rate limits and enforcement thresholds may be adjusted over time; do not treat the current thresholds as a request budget. Clients should never generate more than 11 HTTP 404 responses in any one minute across all workers sharing an IP. Coordinate retries and back off before reaching that ceiling, regardless of the current enforcement threshold.
- Enforcement checks run every 20 minutes with a two-minute analytics delay and may use sampled counts. A block can appear roughly 22 minutes after excessive traffic; stay comfortably below both thresholds.
- On HTTP 429 with JSON `error: "temporarily_blocked"`, stop all R2Z2 requests from that IP and wait one hour before retrying. The message is fixed, not a countdown, and the enforcer does not set `Retry-After`. Active bans are not extended, but later qualifying traffic can trigger another ban. For other HTTP 429 responses, honor `Retry-After` when present and back off. Retry temporary network failures and server errors with bounded exponential backoff and jitter. Preserve the pending sequence during retries.
- On `403 ACCESS DENIED` or other access blocks, stop requests and report the problem. Do not rotate IPs or identities to bypass limits.
- Respect HTTP cache headers and reuse downloaded data. Do not add random query parameters to bypass caches.

## Live ingestion

1. Load the durable checkpoint for the next sequence to fetch. Only if there is no checkpoint, fetch `/ephemeral/sequence.json` and use its `sequence` value as the starting point.
2. Fetch `/ephemeral/{sequence}.json` for that exact sequence.
3. On HTTP 200, validate and process the envelope. Save the killmail idempotently by `killmail_id`, then durably advance the checkpoint to `sequence + 1`. A locally filtered-out killmail still counts as successfully processed.
4. On HTTP 404, wait at least six seconds and retry the same sequence. At the live edge this normally means the next file is not available yet. Do not skip forward or repeatedly restart from the pointer.
5. On other failures, retain the checkpoint and follow the HTTP retry rules. Do not advance past invalid JSON or failed storage writes.

The pointer is a bootstrap hint, not an exact live head: it is cached and updated periodically, roughly every 51 killmails. Continue incrementing numbered files rather than polling the pointer for each killmail. Sequence IDs are global and are not killmail IDs or timestamps. Apply character, corporation, alliance, system, and other filters locally.

Make storage and checkpointing safe to replay after a crash. Commit them together when supported; otherwise save the killmail before advancing the checkpoint. Use one owner for each ordered checkpoint, or coordinate workers so an unfinished sequence cannot be skipped.

## Live payloads and updates

A numbered file contains:

- `killmail_id`: the killmail's identifier.
- `hash`: its killmail hash.
- `esi`: the raw ESI killmail object.
- `zkb`: zKillboard metadata such as valuation, labels, and flags.
- `uploaded_at`: Unix upload timestamp in seconds, not the killmail's event time.
- `sequence_id`: the sequence represented by this file.
- `sequence_updated` (optional): an earlier sequence whose file has been updated.

Use the embedded `esi` data instead of making an additional ESI request for every live killmail. Read event time from `esi.killmail_time`. Do not assume every optional metadata field exists or has a non-null value.

A killmail can be reprocessed. Upsert by `killmail_id`; do not count each sequence as a distinct killmail or discard all repeats without applying updates. If `sequence_updated` is present, schedule a refresh of that numbered file through the same rate limiter and update the stored killmail. Keep refresh work separate from the forward checkpoint, and persist it before advancing if update delivery matters. Avoid recursive refresh loops; an unavailable old file must not stall live ingestion indefinitely.

## Retention and archive recovery

- Live files remain available for at least 24 hours. Do not rely on indefinite retention.
- A 404 can also mean an old file has expired. Use the client's last successful ingestion time and outage duration to distinguish likely retention gaps from ordinary live-edge waits; one 404 alone is not enough.
- If a checkpoint is outside the retention window, record the gap, bootstrap a new live position, and backfill the affected UTC dates from daily archives. Do not silently reset and claim uninterrupted coverage.
- Use `/history/raw/{YYYYMMDD}.json` when full historical killmail data is needed. Use the compact ID/hash archive when only IDs and hashes are needed. Raw archives contain ESI data, not the live envelope or its `zkb` metadata.
- Use `/history/totals.json` to discover available dates and help identify missing or changed days. Equal counts do not prove that contents are unchanged.
- Cache daily downloads, process large files with bounded memory, and make imports restartable and idempotent. Avoid fetching one killmail at a time when a daily raw archive supplies the required data.
- Archives contain killmails known to zKillboard, not necessarily every killmail in EVE. Recent days may not yet be published, and older days can change. Retain unresolved backfill dates for later retry instead of treating unavailable files as empty days.
- Use UTC for archive dates and killmail timestamps. Deduplicate overlapping archive and live ingestion by `killmail_id`. Do not overwrite richer live metadata with an archive record that lacks it.

## Implementation and verification

Keep the client simple and use the project's existing HTTP, JSON, persistence, and logging facilities. Log sequence progress, retries, and unresolved gaps without logging credentials or secrets.

Use local fixtures and mocked HTTP responses to verify:

- Starting without a checkpoint fetches the pointer's numbered file first; restarting resumes the saved sequence.
- A successful save advances exactly once; filtered records also advance.
- A 404 waits at least six seconds and retries the same sequence.
- Repeated 404s trigger additional backoff, pointer checks occur no more often than once every few minutes, HTTP 429 with `temporarily_blocked` pauses all R2Z2 requests for one hour, and `403 ACCESS DENIED` stops requests.
- Rate limits, timeouts, invalid JSON, and failed writes do not lose the pending sequence.
- Replaying a sequence or importing overlapping archives does not duplicate killmails.
- Optional update markers refresh older records without moving the forward checkpoint backwards.
- Retention recovery records gaps and imports UTC daily maps correctly.

Do not load-test the public service or download bulk history merely to test a client.
