# One production schedule per word and meaning

Conversions reserve a learner-scoped identity from written word, word reading, and meaning. Unicode compatibility normalization, whitespace normalization and case folding prevent accidental duplicates; word/reading whitespace is ignored, and katakana readings match hiragana readings. Different readings and different meanings remain separate. This does not infer that differently worded English meanings are synonyms.

Both preview and apply check the identity under the existing owner lock. A second apply for the same word returns `word_already_converted` without enrolling any cards. The existing plan retry still returns its original target. A unique database index supplies a second guard against duplicate persistence. Target lists now include `reading`, allowing conversion clients to direct the learner to existing contexts.

The migration backfills existing targets that have a word reading. Early CLI-only pilot records without that field retain null identity until corrected; normal conversion requires a reading. Existing collisions fail the transactional migration instead of silently selecting or merging a schedule. Identity normalization is versioned in the helper and requires a new migration if changed.

Validation: 5,675 backend tests pass (57 skip), including 13 focused conversion/identity tests. Five identity tests also pass on PostgreSQL, covering competing previews, normalized duplicates, owner isolation, the unique constraint and migration backfill/rollback. Composer lint and CodeScene gates pass.
