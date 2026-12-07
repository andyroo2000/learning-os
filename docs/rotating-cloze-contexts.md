# Versioned context authoring API

This slice adds manual authoring to an explicitly enrolled rotating-cloze target. It keeps the existing production card and schedule. Generation, the editor UI, target conversion, duplicate-production retirement and native/offline support are subsequent slices of the agreed specification.

## Contract

`GET /api/study/cloze-pilot/{targetId}/contexts` returns target metadata and contexts, including drafts, published fields, the published review bundle, revision and editor version. It does not record exposure: downloading authoring data is not a preview.

`PUT /api/study/cloze-pilot/{targetId}/contexts/{contextId}` requires `expectedVersion` and an `action`:

- `save`: complete `content` draft. Save a new stable context ULID with version zero. Drafts may be incomplete and cannot enter rotation.
- `publish`: validates the full sentence, selected blank, reading, translation and matching owned audio. Archives old and new immutable bundles. An in-flight attempt keeps its frozen old bundle and revision. Publication never creates a card, changes FSRS, or uses a new-card slot.
- `disable`, `remove`: suppress future selection and invalidate pending attempts for that context. Remove retains all history and media; it is not a hard delete.
- `enable`: restores an existing published context after inspection. Removed or never-published contexts require publication.
- `preview`: requires a stable `previewId` ULID and records a conservative exposure without a grade. Repeating the same identity preserves the first exposure timestamp. Clients call this for explicit preview/audio playback, not prefetch.
- `copy`: requires `sourceCardId`, `sourceRevision`, `sameSenseConfirmed: true`, and `audioMatchesConfirmed`. Copies full content/provenance into a draft, restores source cloze blanks, and leaves the source schedule intact. The learner must select the new blank. Matching owned audio is retained by the production card independently of source deletion. Otherwise audio is omitted for regeneration.

All operations use the owner transaction before card writes and reject stale editor/source revisions. Rejected requests leave no partial context. A retry that receives `context_changed` must reload; it must not silently advance the expected version. Existing-card copying is a preparation step, not duplicate-source retirement.

Draft, disabled and removed contexts can be previewed for repair. These attempts have status `preview`, never `graded`, and provide exposure only, never scheduler or mastery evidence. Publishing a repaired removed context explicitly restores it; removal preserves the draft for this purpose. All mutations retain optimistic revision checks, including no-op enable/disable requests, to avoid silently overriding a newer edit. Preview identities are globally unique; collisions outside the target return 404 before any mutation, including across targets of the same owner.

## Fields

`sentence` is authoritative. `blank_start` and `blank_length` count Unicode code points, not UTF-16 code units or bytes. This identifies a particular occurrence of an inflected expression. `reading` uses full bracket furigana; its plain text must match the sentence. `translation` is the full English meaning on the answer; `cue` is the optional short retrieval hint. `accepted_answers` lists reasonable alternatives. `audio_asset_id` and `audio_text` identify a verified complete recording. `pronunciation`, `voice_id`, and `source_reference` support authoring. Source card ID/revision are server-owned provenance.

Changing the sentence, intended pronunciation or voice clears draft audio. Editing translation, cue or furigana layout preserves matching speech. The prior published revision stays available until replacement publication; disabling explicitly stops it. Up to 30 logical contexts are retained per target, including removed contexts. New enabled contexts join the remaining rotation cycle; editing an already enabled context does not force an immediate repeat.

Old pilot bundles are exposed as version-one authoring content without rewriting their cards or history. The first publication archives that original bundle. Attempts started on this schema record the context revision; older attempts retain their original frozen snapshots.

Backend self-review covers hidden owner errors, immutable snapshots, source/authoring revision conflicts, media ownership/retention, Unicode occurrence selection, input bounds, PostgreSQL reset order, shared read/write throttles and legacy route contracts.

Media readiness follows the existing media domain: an owned row is created after its complete file is persisted; there is no processing-state column. Publication verifies the file exists and preserves imported/generated/recorded provenance. The single file existence check remains inside the publication owner transaction to keep the mutation boundary explicit.
