# Scoped rotating-cloze introductions

Online lesson begin and offline introduction reservation accept an optional
`scope` object containing either `pileId` or `cohortId`. Omission selects the
global new-card queue. Identifiers are trimmed and normalized to lowercase;
unknown fields, null, malformed identifiers, and simultaneous selectors fail
validation. Piles also accept `uncategorized` and `learn-soon`.

An explicit selection follows the existing lesson queue contract: it can select
a positioned card even when its global lane weight is zero. Ownership,
membership, active source, introduction delay, and rotating-family policy still
apply. Cohorts must be owned lesson-followup cohorts. Foreign selectors return
404 without creating a reservation or exposure.

Scope authorizes the first reservation. Its durable identity remains the lease,
card, and reservation ID; a retry returns the original acknowledgment even if a
valid scope is omitted or changed. Reservations do not introduce cards or record
exposure. The first lesson grade introduces the card. An existing online lesson
resumes its frozen attempt without reauthorizing its original selection.

Clients should send the active lesson pile or cohort on their initial request,
and preserve stable reservation IDs across retries. This is a capability-based
queue contract, not a feature flag.
