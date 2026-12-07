# Preserve manual changes during cloze undo

Undoing a converted review removes that grade's scheduling contribution and recomputes learning-path evidence. It retains later manual changes: suspension, custom due dates, and a forget/reset. A manually suspended first lesson cannot restore its old new-card queue position. Ordinary card undo retains its existing behavior.

The merge compares current card state with the recorded post-review state. Due-only scheduler edits retain their changed fields while restoring the pre-review memory values; a manual repetition reset retains the complete reset state. Owner/card/event locks and the latest-review restriction are unchanged. Review tombstones and canonical card sync entries still publish atomically. Exposures and frozen attempts remain intact.

Validation includes actual HTTP undo after each manual action on SQLite and PostgreSQL, plus the full backend suite and CodeScene checks.
