# Offline learning-policy continuation

Fresh immutable leases now include `policyProjection: {version: 1, productionActive, activatedAt}`. Each prepared card includes `availableWithoutPolicyAt`, calculated with the same manual suspension, source, context, burial, introduction-delay and exposure checks as normal availability, before the learning-policy restriction is applied. A null value remains ineligible; a client must not infer that a learning-policy unlock can bypass it.

Target evidence includes `recognitionRun` and `audioRun` continuation snapshots: distinct-day count, first/last review dates, last study day, contexts, sticky first-success evidence, and whether a qualifying first review of a day followed a seven-day family-exposure gap. Lapses clear the current run and gap while preserving first-success evidence. Existing production-run shape and policy behavior are unchanged.

These additive fields let an updated client project unlocks and replacement offline using the frozen policy. Old leases retain their original payload; clients without the continuation fields must retain their conservative frozen availability. The export uses preloaded family state and adds no per-card database queries. Preparing a lease remains exposure-free. All canonical uploads still revalidate the current policy and reconcile conflicts.
