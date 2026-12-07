# Publish a copied context and retire its source

Context copy continues to preserve the source schedule by default. When publishing the completed draft, clients may send `retireSource: true`, `retireSameSenseConfirmed: true`, and `expectedPolicyVersion`. The existing `expectedVersion` guards the context. The server verifies the owned source ID and content revision retained by the copy action; callers cannot inject provenance through ordinary draft saves.

Publication and source enrollment happen inside the same owner transaction. The source receives the `duplicate_production` role, its per-card keep override is removed, and the policy version advances. Its FSRS, manual status, history, book activation, and cohort membership are preserved. Incomplete publication, stale source/policy, foreign ownership, and invalid role choices roll back everything. Retry with the old context version conflicts; clients reload the canonical context/settings to reconcile a lost response.

Only duplicate cloze cards can be retired. The production anchor and recognition exercises are protected. A source in another target or an unconverted legacy learning path must use the complete conversion workflow first. Turning feature suppression off or keeping practice for the source restores eligibility subject to its manual/source state.
