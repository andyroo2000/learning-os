# Offline introduction reservations

A prepared bundle does not introduce a card, record exposure, or consume a context. Before taking an eligible new card offline, reserve its introduction with:

`POST /api/study/cloze-pilot/{targetId}/offline/{leaseId}/introductions/{reservationId}`

Body: `{ "cardId": "<canonical card ULID>" }`. The response contains `reservation` with `id`, `cardId`, `leaseId`, `reservedAt`, and `expiresAt`.

The owner transaction serializes reservation creation. The server requires a current unexpired bundle, a new card in both bundle and canonical state, current family/source availability, a queue position, and an enabled study lane. This uses existing new-card guidance; it adds no daily hard cap. A lease/card pair has one reservation. Repeating its original identity returns the original result, including after grading or expiration. A different card under that identity conflicts. Foreign identities remain hidden.

Offline event payloads and their immutable receipt identities are unchanged. Only a reservation persisted no later than the prompt's `shownAt` authorizes an initial scheduled grade. Missing or late reservation evidence makes the attempt practice. All other content, policy, schedule, sibling-exposure, and lease-window checks still apply. The canonical review action performs the actual introduction and accounting once. Reconciliation continues to remove invalidated review effects.

## Production evidence in new bundles

`lease.snapshot.target.evidence.productionRun` contains `dayCount`, distinct `contextIds`, `firstReviewedAt`, `lastReviewedAt`, and `lastStudyDay`. Empty runs have zero days, no contexts, and null dates. This is the current run of first qualifying successes per study day, using the same context-version, practice, priming, and same-day-relearning exclusions as server policy. Again clears the run but does not revoke the separate first-success unlock.

New leases refresh this evidence before freezing it. Existing lease retries return their original immutable snapshot. Native projection can extend this summary with local events to calculate the existing context-diversity interval cap; it must still reconcile against canonical sync after every acknowledgment.
