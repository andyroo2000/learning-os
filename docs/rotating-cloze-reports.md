# Durable context reports

`POST /api/study/cloze-pilot/{target}/attempts/{attempt}/reports/{activity}`
accepts `{ "reportedAt": "ISO-8601 timestamp with offset" }`. The client persists
a stable activity ID and actual report time before dismissing the example, then
uploads all parent attempt phases before this receipt.

The owner-locked action records the issue against the frozen attempt and skips
grading. The current context is disabled only when its published revision still
matches that attempt. A late report of an older, repaired revision is recorded
with `suppressed: false`; the repair remains available.

Reports record actual exposure time and reconcile any sibling review that it
primed. The acknowledgment includes activityId, attemptId, contextId, status
(`reported`), suppressed, and invalidatedReviewIds. Clients must consume canonical
changes and refresh family policy before discarding their pending receipt.

Exact retries return the immutable original acknowledgment without extending
separation or disabling a subsequently repaired context. Reusing the activity ID
with a different attempt or time conflicts. Foreign targets/attempts remain
hidden. Graded or buried attempts cannot be newly reported.

Offline report time must lie inside the original prepared window and after the
prompt was shown. Upload may arrive after expiry. A previously acknowledged
receipt remains retryable after lease cleanup; a new report without its lease
requires recovery. Reports and their attempt history are removed with the owning
target/account. No schedule, independent recall evidence or rotation is earned.
