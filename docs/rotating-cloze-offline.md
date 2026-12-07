# Prepared offline cloze sessions

`POST /api/study/cloze-pilot/{targetId}/offline/{leaseId}` freezes a five-day, owner-scoped bundle. Reusing the ULID returns the exact original bundle. Prefetching does not count as exposure. The snapshot includes canonical card scheduling state, content revisions, context bundles with their own audio and furigana, policy, rotation state, and grouped exposure deadlines. Query count is constant as family size grows.

`POST .../offline/{leaseId}/events` accepts one durable outbox event:

- `id`: receipt ULID, retained unchanged for transport retries.
- `attemptId`: one ULID shared by prompt, reveal, and grade updates.
- `cardId`, optional paired `contextId`/`contextRevision` from the bundle.
- `kind`: `review`, `practice`, `preview`, or `audio`.
- `shownAt`, optional `revealedAt`, and paired `reviewedAt`/`rating`.
- `timeZone`: the IANA study timezone frozen in the prepared target (matching online review), retained even if the device travels.

Times must have explicit offsets and fall in chronological order within the prepared window (at most 30 seconds ahead of server time). Later upload is allowed, provided each event was timestamped inside that five-day window. Acknowledged prompt identity and supplied non-null phases cannot change. A delayed earlier phase is accepted as a prefix and never clears already acknowledged phases. Each additional phase uses a fresh receipt ID. Retries reproduce the receipt, without extending exposure or adding sync entries. Passive previews/audio cannot carry a reveal or rating.

The server appends each previously unacknowledged exposure phase at its actual time. Late exposures can reclassify an existing canonical review as primed practice. The original canonical snapshots remain on the attempt for audit; the sync feed gets a review tombstone and updated later review/card states. Replay preserves manual state changes between reviews and afterward, including suspension, reset, and due changes. Undo continues to retain exposure history.

An eligible chronological offline grade uses the canonical review action, FSRS, and evidence cap. Production context choice must agree with the current rotation, including the same-day relearning context. Clients persist the frozen prompt locally before display and never redraw it on retry. Prepared attempts cannot be completed using the online attempt endpoint.

Conflicting grades are retained as practice with an explicit reason: primed, stale content, changed policy/rotation, concurrent review, manual schedule change, unavailable/not due, or missing new-card reservation. This slice intentionally does not introduce new cards offline; shared daily-budget reservations are a separate queue integration. It conservatively treats overlapping-device review histories as practice rather than guessing the order of manual mutations.

Clients must process the canonical sync feed after acknowledgement, including tombstones. A stored receipt is an acknowledgement of that upload, not a permanent guarantee that later-arriving exposure will leave its review valid. The response lists newly invalidated review IDs. Account changes must isolate prepared bundles and outboxes. Client persistence, audio hooks, and native integration are subsequent slices; there is no feature flag.

Lease and receipt retention is deliberately conservative during client rollout: neither is automatically deleted yet, preserving retry identity for long-offline clients. Add bounded cleanup only after the client maximum outbox retry age and recovery UI ship together; deleting a lease must never silently discard pending work.

The first client rollout sends one event per request under the existing 120-request/minute review limit (up to 40 complete three-phase reviews/minute). A large offline backlog may receive 429: retain the exact receipt and retry after backoff. Ordinary reconciliation loads attempts since the lease was issued and exposures from the earliest relevant prompt minus eight days, plus at most two indexed older seed rows for prior-family gaps. It skips policy reconstruction when no evidence changed and replays only invalidated cards plus the production schedule whose cap may change. Invalidation or a new qualifying grade can still require lifetime policy evidence; batch ingestion and retention are follow-ups when the durable client recovery contract is established.
