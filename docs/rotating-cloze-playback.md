# Audio playback exposure

`POST /api/study/cloze-pilot/{target}/attempts/{attempt}/audio/{activity}` records one playback using `{surface: "prompt" | "answer", playedAt: ISO8601}`. Use a fresh canonical ULID for each playback and persist it with the actual millisecond timestamp before discarding the local event. Retry the exact identity and input after transport failure. Preparation and audio download are not playback.

This endpoint serves online and uploaded offline attempts. Upload the parent prompt/reveal phases before its playback receipt. Prompt audio must exist in the frozen prompt; answer audio requires the frozen answer and a preceding reveal. Rotated offline contexts use their own raw answer audio instead of the anchor card presentation. Playback must occur inside the original lease window, but can be uploaded after expiration.

The immutable receipt returns `activityId`, `attemptId`, `status: recorded`, and `invalidatedReviewIds`. Consume canonical card/review sync changes after acknowledgement before dropping optimistic local changes. Retries return the original acknowledgement without adding exposure or extending separation; changed inputs conflict, and foreign resources remain 404.

Playback is attributed to its parent attempt in the immutable exposure ledger. It blocks siblings but does not prime that same review. Passive authoring previews and source auditions continue to use separate audio activities and can prime an open review. A late playback upload repairs already-graded siblings through the existing canonical replay and tombstone path, under the owner lock.

There is no feature flag. Client playback/outbox integration follows this API contract.
