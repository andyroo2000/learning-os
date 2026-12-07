# Offline learning-policy continuation

Fresh immutable leases now include `policyProjection: {version: 1, productionActive, activatedAt}`. Each prepared card includes `availableWithoutPolicyAt`, calculated with the same manual suspension, source, context, burial, introduction-delay and exposure checks as normal availability, before the learning-policy restriction is applied. A null value remains ineligible; a client must not infer that a learning-policy unlock can bypass it.

Target evidence includes `recognitionRun` and `audioRun` continuation snapshots: distinct-day count, first/last review dates, last study day, contexts, sticky first-success evidence, and whether a qualifying first review of a day followed a seven-day family-exposure gap. Lapses clear the current run and gap while preserving first-success evidence. Existing production-run shape and policy behavior are unchanged.

These additive fields let an updated client project unlocks and replacement offline using the frozen policy. Old leases retain their original payload; clients without the continuation fields must retain their conservative frozen availability. The export uses preloaded family state and adds no per-card database queries. Preparing a lease remains exposure-free. All canonical uploads still revalidate the current policy and reconcile conflicts.

`hasListeningGap` is a raw run fact, not retirement readiness. A client must also require at least three distinct audio days, a latest qualifying audio retrieval strictly after production activation, and current production readiness before earning audio retirement. Shared PHP/Swift fixtures cover these policy outcomes and run continuation across lapses, same-day repeats, lessons and practice.

Availability timestamps are lower bounds compared with the device's current instant, local due date and exposure windows, within the lease's issue/expiry window. A past timestamp does not override these checks. Canonical reconciliation validates device event times; clock skew cannot make a server-conflicting review independent.
