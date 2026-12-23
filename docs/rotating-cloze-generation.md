# Context generation

Per-context generation is an authoring operation. It never runs during a review and never changes a published revision or schedule automatically.

POST `/api/study/cloze-pilot/{target}/contexts/{context}/generations` accepts a stable ULID `id`, `expectedVersion`, and `kind` (`speech` or `reading`). Retrying the same identity returns its existing state, including after completion. An identity cannot be reused for a different context, version or kind. Only one unfinished generation runs per context. GET the same path with `/{id}` to retrieve status and current authoring context. Statuses are queued, processing, ready, stale and failed. A failed or stale result needs a new explicit request identity; never silently advance an old request's version.

The database-backed `study-card-drafts` worker generates full-sentence audio or full bracket furigana plus English translation. It uses existing provider configuration, media persistence and per-user spending limits. Jobs have bounded retries, uniqueness and an overlap lock. Dispatch happens after the owner transaction; retrying a queued request can recover interrupted dispatch. The deployed worker's queue retry interval must exceed the 180-second job timeout (production uses 3660 seconds).

Generation freezes the sentence, intended pronunciation and normalized voice. Network calls run outside the owner transaction. Completion reacquires that transaction and compares the editor version. Editing, reporting, disabling or removing a context invalidates an outstanding result. Obsolete generated audio is discarded if unreferenced. A ready recording is attached to the production card to retain it through draft repair and publication. Reading output must preserve the original sentence exactly apart from whitespace and bracket readings.

The response updates only the draft; publication remains explicit. Clients must retain a generation identity across uncertain responses and poll/reload without overwriting newer unsaved form edits. Reopening the editor can retrieve a known job by ID. No feature flag is required.

Generation requests have a dedicated per-user 30/minute limiter, separate from review submissions. Provider spend remains limited by the shared media-generation budget. Overlap releases do not exhaust exception retries: jobs allow four actual exceptions within a fixed three-hour retry deadline. Invalid generated readings fail immediately; deleted inputs become stale (or disappear with their cascading owner records), rather than spending repeated provider calls.

Requests expire three hours after creation, allowing a replacement even if the original queue dispatch and client identity were lost. A worker checks expiry and the editor version under the owner lock before spending on the provider, and checks again at completion. Only the generated fields belonging to that generation kind are merged into the draft.

Shared spend-limit and provider 429 responses release the job for the retry delay without consuming its exception budget. Missing production cards are detected before generation. A transient database failure after successful TTS can require a new provider call on retry; the old unattached recording is cleaned up, and exception/deadline limits bound those retries.

## Background voice variants

Each learner has ten shared media requests per minute. Background voice preparation stops at eight so the last two remain available to the editor. The per-learner lock covers only the budget check and increment. A busy lock delays the job by a second. An exhausted budget delays it for the rest of the minute.

The variant worker records a small receipt in the shared cache before writing the MP3. It lasts two days to cover the one-day retry window. It contains an input fingerprint, owner, media ID, size and checksum. A retry verifies the stored bytes and reuses the same media ID even when the budget is exhausted. Changed inputs and terminal failures trigger cleanup of the job's own unreferenced recording. The final attachment still checks the current card, source and speaker under the owner lock.

Terminal failures queue cleanup under the generation lock. The cleanup job waits out a crashed worker’s lock and checks the original media ID so delayed cleanup cannot delete a replacement. A crash before the provider response reaches storage, or loss of the shared cache, can still require another provider call. Clearing the cache during active jobs can also leave unattached files. A checksum mismatch blocks attachment.
