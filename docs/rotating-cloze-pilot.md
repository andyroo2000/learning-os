# Rotating cloze: online internal pilot

This slice runs one existing canonical cloze card through three manually reviewed contexts. The card remains the only owner of its FSRS state and introduction. Up to five explicitly selected recognition siblings keep their own schedules. Nothing auto-retires recognition, creates reading cards, or converts a library.

The agreed full feature is recorded in [rotating-cloze-spec.md](rotating-cloze-spec.md). This document describes the first delivery slice.

## Enable and configure

Use a **dedicated local/staging test account and fresh cards**, with the compatible web client. This is not ready for ordinary accounts, native clients, or offline review. Unsupported clients can still download/browse cards; server writes fail with `409 upgrade_required`, but their local prompts cannot be reconciled yet.

1. Apply the additive migration and deploy the compatible web branch. There is no feature flag; only explicitly enrolled targets use these routes.
2. Create a new cloze anchor and any new recognition siblings. Existing paths, book activation, study history, or another target membership are rejected. The command does not generate cards or activate books.
3. Prepare a reviewed JSON definition with a stable target ULID and three distinct context ULIDs. Verify that every full-sentence recording matches its `audio_text`, and that each example tests the same word **and sense** with an unambiguous blank. Supply owned, ready audio assets; native or pre-generated TTS both work. The pilot does not call TTS or validate the sound semantically.
4. Run `php artisan study:cloze-pilot USER_ID /absolute/path/definition.json`.
5. Open `/app/study/cloze-pilot` on the compatible web client. The list avoids showing the target word before retrieval. Refresh resumes the frozen attempt. Space reveals; 1–4 grades. The overflow offers Bury until tomorrow and Problem with this example.

Definition shape (replace placeholders; include exactly three context objects):

```json
{
  "id": "<stable-target-ulid>",
  "production_card_id": "<fresh-cloze-card-ulid>",
  "recognition_card_ids": ["<fresh-recognition-card-ulid>"],
  "label": "延期する",
  "sense": "postpone",
  "time_zone": "America/New_York",
  "contexts": [
    {
      "id": "<stable-context-ulid>",
      "cloze_text": "雨で試合を{{c1::延期しました}}。",
      "reading": "雨[あめ]で 試合[しあい]を 延期[えんき]しました。",
      "translation": "We postponed the game because of rain.",
      "audio_asset_id": "<owned-ready-audio-ulid>",
      "audio_text": "雨で試合を延期しました。"
    }
  ]
}
```

Repeating the exact definition is idempotent; changing a definition under the same target ID fails. Context publication preserves matching text, furigana and audio as one bundle, attaches audio to the production anchor for retention, and masks target furigana/audio on the front. The model does not identify homographs or merge targets automatically. Adding or editing contexts is deferred to the authoring slice.

## Review contracts

- `GET /api/study/cloze-pilot` lists owned targets and effective availability without recording exposure.
- `POST /api/study/cloze-pilot/{target}/begin` locks owner then cards, resumes a pending attempt or selects the oldest eligible card (production wins a tie). Context selection uses a deterministic shuffled cycle without replacement or a boundary repeat. Learning/relearning reuses the last graded context.
- `POST /api/study/cloze-pilot/{target}/attempts/{attempt}` accepts `action`: `reveal`, `again`, `hard`, `good`, `easy`, `report`, or `bury`.
- Begin/resume, the first reveal and completion persist exposure. Retrying reveal is a no-op. A sibling waits for both 24 elapsed hours and the next midnight in the target's stored IANA timezone; `due_at` is never moved by that policy. Bury additionally delays the same card until the next local midnight. A displayed prompt consumes its rotation slot even when buried: selection and conservative exposure are recorded at begin.
- Grade requires reveal and an unchanged card fingerprint. Its short-lived `grading` permit and canonical review write share one transaction. The server-owned attempt ID is the review event ID. Repeating the same grade is idempotent; changing it conflicts. Regular single/batch review routes cannot create a pilot review.
- Reporting works on either face, closes the attempt without a review event and disables only its context. History keeps the frozen snapshot. If all contexts are disabled, production is unavailable; recognition resumes when its exposure delay expires.
- Canonical latest-event undo restores FSRS and retains attempts/exposure. Retrying a graded-and-undone attempt conflicts. There are no retirement decisions to reverse in this slice.
- Manual card edits/suspension invalidate open attempts. Reloading the target reconciles them. Pending attempts serialize multiple tabs/devices; failed requests retain the attempt/action for retry.
- Pilot membership is server-owned. Legacy queue/overview selection excludes enrolled cards. Canonical resources, compatibility resources and sync payloads advertise `rotating_cloze_online_v1` only for enrolled cards; legacy payloads are unchanged.

`ClozePilotAccess` owns the transaction and owner lock; begin/complete services are internal to that boundary. The existing FSRS implementation and legacy learning-path gates are unchanged. The new evidence/interval-cap policy is deliberately absent.

## Disable and follow-up

Individual target deletion is not exposed yet; the lifecycle slice must emit capability updates for surviving siblings before adding it. For test teardown, delete the dedicated test account through the account-deletion flow. Do not use a migration rollback as a learner-data recovery tool: it removes pilot history.

Before learner rollout: build the context editor/import preview and TTS generation workflow, iOS capability enforcement and offline reconciliation, exposure from previews/audio/manual practice, general-queue integration, recognition evidence/retirement and undo, migration/rollback tooling, and review-day timezone settings. There is no automatic replacement of recognition reviews in this slice.

## Validation

Focused pilot tests cover frozen attempts, canonical scheduling/retries, report suppression, masks/audio, learning repeats, midnight/DST, bury, undo/exposure, ownership, legacy single/batch rejection, cycle boundaries and enrollment invariants. Migration tests execute SQLite up/down and compile the actual PostgreSQL/MySQL migration and rollback. A PostgreSQL process-race test exercises simultaneous begin and grade plus account-deletion cascades. Existing review/path/queue regression tests remain in place.

Backend self-review: checked ownership/IDs, immutable bundle boundaries, fresh-card enrollment, owner-before-card locks, retry/sync behavior, rollback/index portability, membership isolation and shared throttling. Pilot writes share the existing review-create quota; failed/retried actions consume that quota. Offline reconciliation and automatic retirement are intentionally deferred, not silently approximated.
