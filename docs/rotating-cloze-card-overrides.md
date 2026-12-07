# Per-card practice overrides

The versioned cloze policy accepts `keepCardIds`, a list of sibling card IDs to keep practising. It bypasses only feature-owned sibling suppression, including duplicate-production retirement. Underlying manual suspension/burial, source eligibility, due dates, and family separation continue to apply. Removing an ID restores normal policy evaluation without rewriting its FSRS state or history.

The production anchor cannot appear in this list. All entries must belong to the same owned target. IDs are trimmed/lowercased before validation in both HTTP and direct-action paths, sorted for stable retries, and checked for duplicates. Exact stale retries return the current policy; different stale choices conflict. Role assignments remain independent, so restoring a duplicate does not relabel it as reading or comprehension.

Validation: full SQLite suite passed (5,649 passed, 57 skipped), 17 focused policy/conversion tests passed, PostgreSQL policy tests passed, and Pint passed. CodeScene reviewed all six changed source/test files with no findings.
