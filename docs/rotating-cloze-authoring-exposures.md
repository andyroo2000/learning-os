# Actual-time authoring exposures

Passive `POST /api/study/cloze-pilot/{target}/activities/{id}` requests may include `occurredAt`. It must be an ISO timestamp with an explicit offset; precision is canonicalized to milliseconds. First delivery accepts the preceding five days and at most 30 seconds of clock skew. Exact retries remain accepted after that window and never extend separation. A changed timestamp conflicts. Practice cannot use this field.

Timed exposures use the actual display/playback time for the ledger and sibling separation. A late receipt reuses offline reconciliation to demote primed reviews and replay the canonical scheduler. The response includes `activityId` so durable clients can validate acknowledgements. Clients must persist receipts before playing audio and refresh canonical cards after upload. Existing activities without the field keep their server-time identity and behavior.

Conversion apply optionally accepts the pair `previewId` and `previewedAt`. After creating the target, the same owner transaction records the preview. An invalid exposure rolls back the entire conversion. Clients preserve the pair for uncertain-response retries. Operator conversions that never display material to the learner omit it; conversion alone does not imply exposure.
