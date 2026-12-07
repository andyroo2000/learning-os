# Rotating cloze feature specification

Saved from the agreed specification; rollout update: no feature flag is required. Explicit target enrollment remains deliberate.

**Status:** Proposed feature specification, December 5, 2026. Defines new behavior; no app settings or schedules have been changed. Numerical thresholds below are initial product defaults to evaluate, not established learning thresholds.

# Outcome and scope

Let a learner systematically practise retrieving vocabulary without multiplying reviews for every example sentence. A due production review shows one short cloze from a small rotating set. All contexts for the same word and sense share one production schedule. Related recognition reviews are separated and, where they test a covered skill, replaced. For Andrew’s plan, WaniKani and native reading are intended to provide most kanji and written-word reading practice. ConvoLab reading cards are optional, targeted support for observed gaps, not a required third review stream. Do not automatically create reading cards or require a reading check for every vocabulary target.

Priorities: quick reviews, honest recall evidence, predictable workload, and reversible transitions. Supported cloze retrieval is not a claim of spontaneous speaking ability. Free-form composition, speech recognition grading, live sentence generation, and automatic conversion of the entire library are outside the first release.

# Review experience

1. Show one short Japanese sentence with one fixed-width blank. Include a short English target-meaning cue when needed to disambiguate the intended word or sense.

2. The learner retrieves only the missing expression, silently or aloud. No typing, sentence repetition, or explanation is required.

3. Reveal the missing expression highlighted within the full sentence, its reading, and the sentence meaning. Full-sentence audio is available on the answer; playback never blocks grading or advancing. The chosen context supplies its own sentence, furigana, translation, and matching audio as one frozen bundle. Surrounding-text furigana may appear on the front according to the learner’s display preference, but the blank’s text and furigana are masked together. Full-sentence audio is answer-only.

4. Use ConvoLab’s existing review grades and shortcuts. Correct but effortful recall is a successful harder grade; inability to retrieve the target is a failure. Do not infer failure from response time alone.

5. Place “Problem with this example” in the review overflow menu alongside Bury, Suspend, and similar actions, available before or after reveal. Selecting it skips grading, records the issue, and suppresses only the displayed context until reviewed. It must not turn a content problem into a vocabulary lapse or suspend the whole word’s production schedule while other usable contexts remain. Keep this action out of the primary reveal-and-grade controls.

**Illustrative authored contexts, not textbook quotations:** Target 延期する, sense “postpone”; all answers 延期しました.

| Context | Cue |
| --- | --- |
| 雨で試合を［　］。 | postponed |
| 会議を来週に［　］。 | postponed |
| 旅行を一週間［　］。 | postponed |

The cue constrains retrieval; it is not a full sentence translation. The answer is hidden completely, including its reading and audio.

# Target and context model

- A **learning target** identifies a word, reading, and sense. Different meanings or distinct readings are separate targets; spelling variants may be accepted forms of the same target. Matching text alone is insufficient to merge targets.

- Each target has exactly one active **production schedule** per learner, regardless of how many books or examples contain it. Contexts contain content and exposure statistics, never their own due dates.

- Start with three reviewed contexts; two are sufficient to enable rotation. With only one, allow ordinary cloze practice but show “Add another example” in management and withhold automatic recognition retirement.

- Each context stores the complete Japanese sentence, full bracket-furigana reading, selected blank span, expected surface form, accepted alternatives, sentence translation, optional short cue, matching full-sentence audio and voice/source metadata, source attribution, revision, and draft/active/disabled/flagged state. These are presentation data; the production card retains the shared schedule.

- Aim for one clause and roughly 10–30 visible Japanese characters, excluding the cue. This is an authoring guideline, not a rejection rule. Surrounding vocabulary and grammar should be familiar, with no second learning target.

- Keep the answer’s grammatical form consistent across the initial contexts. Broader inflection practice is optional later; do not silently change what the production schedule measures.

- Ambiguous synonyms require a useful meaning cue or a rewritten context. A valid unlisted alternative can be marked as a prompt problem rather than a learner failure.

# Context editor

This model applies to rotating cloze cards. Ordinary cards retain their existing authoring flow. The production card represents retrieval of one word and sense; its Contexts section manages the different presentations of that target.

## Add and manage contexts

1. Choose **Add context** in the card editor. Keep the target word, reading, and sense visible.

2. Enter a complete Japanese sentence and select the exact expression to hide. An inflected expression is allowed: target 延期する, selected answer 延期しました. If the same expression occurs twice, select the intended occurrence explicitly.

3. Generate and review editable furigana and a sentence translation. Add or edit the short meaning cue and accepted answers when needed.

4. Generate full-sentence TTS with the existing voice controls, then preview the recording. A matching original recording may be reused instead of generating TTS.

5. Preview both front and answer. Save the context without resetting progress, creating a new schedule, or consuming a new-card introduction.

The context list provides **Preview, Edit, Disable, Remove**, and **Add context**. Flagged contexts show the reported issue and can be corrected, previewed, and re-enabled. Remove means removal from future rotation; historical attempts retain their original context revision. Adding a different sense creates a separate target rather than another context for this schedule.

## Furigana and sentence audio

Prepare furigana, translation, and TTS during authoring, never during a review. Each context has its own recording of the complete restored sentence, including the missing expression. Playback remains optional for the learner and never blocks grading. The editor shows generation progress, failure, and retry for that context. Save incomplete work as a draft; new contexts become active after required text/reading validation and matching audio are ready.

Store one authoritative sentence and one authoritative full reading per revision; derive the masked front and compatibility fields. For example, 雨で試合を延期しました。 has reading 雨[あめ]で 試合[しあい]を 延期[えんき]しました。 and selected answer 延期しました. Neither 延期 nor its reading appears on the front.

A sentence, pronunciation, or voice change makes the prior audio stale for the new revision. Keep the previous complete revision available until the replacement is ready, unless the learner disables or flags it. Generation finishing late cannot attach an old recording to newer text. Cosmetic reading-layout changes need not regenerate identical spoken audio. Editing a translation or cue alone does not invalidate unchanged audio. Always retain the full historical bundle for completed or in-flight attempts.

Cache the selected context’s reading and matching audio for offline study. If a previously prepared recording is unavailable locally, show audio as unavailable and allow text review; do not play another context’s recording or wait for TTS.

## Use an existing card as a context

Offer **Use existing card** from the Contexts section. Search the learner’s library, choose a card, and preview the full restored sentence, selected target span, editable furigana/translation/cue, and available recording. Check that the sentence tests the same word and sense. Multi-blank cards require choosing one target and restoring the other blanks. Missing text or a sense mismatch must be resolved before saving.

Reuse source audio only when it matches the exact full sentence and intended pronunciation; otherwise generate TTS. Copy a versioned snapshot with source-card ID/revision and attribution, rather than a live reference that silently changes when the source is edited. Retain referenced media when the source card is later removed.

The preview states what happens to the source card’s schedule. **Keep source card unchanged** is the default. For a genuinely duplicate production card, offer an explicit reversible option to retire that separate production review while retaining its history; never combine or average its FSRS state with the destination. Audio recognition, targeted reading, and broader comprehension cards retain their schedules unless a separately selected replacement rule applies. Commit the context and any explicitly chosen schedule change together; retries must not duplicate contexts or retirement effects. Link the source as a sibling when its explicit objective exposes this same target. Merely containing the word incidentally does not establish that link.

# Rotation and the shared schedule

Use a shuffled cycle without replacement: show every eligible context once before reshuffling, and prevent the last context of one cycle from immediately repeating in the next. Selection is fixed when the prompt is first displayed and survives refresh, retrying a save, and reopening the review. Adding a context places it in the remaining cycle; removing one does not reset the target schedule.

Each graded attempt records target, context and revision, modality, grade, timestamps, elapsed time, and whether it was primed. The existing scheduler updates the single production state once per genuine graded attempt. Never copy a production grade into a recognition schedule.

To avoid a familiar sentence carrying all contexts to long intervals, cap the next production interval at seven days until there are successful, unprimed attempts in at least two distinct contexts on separate study days. Record the applied cap and actual due date; do not create a second hidden schedule. Once the gate is met, use normal scheduling. After a production lapse, require the gate again using successes after that lapse. If fewer than two usable contexts exist, use ordinary single-context scheduling without this cap and disable automatic recognition retirement until context diversity is available.

A same-day relearning step after failure may repeat the failed context under the existing scheduler. Treat that as deliberate supported practice, not a new rotation draw or evidence for cross-context success. Content revisions affecting the blank, cue, or intended answer invalidate that context’s old evidence for gates; wording-only corrections preserve the historical attempt record.

# Sibling separation

A sibling family links reviews that reveal the same target across cloze contexts, text recognition, audio recognition, and duplicate source cards. The separation family may be broader than the word-and-sense schedule when two targets reveal the same answer. Keep separate schedules for distinct senses even when their exposure families are linked.

**Default:** another sibling cannot appear until both 24 hours have elapsed since the latest known target exposure and the next study day has begun. Use the learner’s configured study-day boundary and timezone; if none exists, use local midnight. Store elapsed-time checks in UTC so midnight, travel, and daylight-saving changes cannot bypass the 24-hour minimum.

Prompt display counts as exposure conservatively, even if the learner abandons the card. Recognition prompts, answer reveals, and known target-bearing previews/audio in ConvoLab also count. Passive reading elsewhere cannot be detected. Do not delay every card that happens to contain the word incidentally; apply this rule to explicit target-family links.

Burial is an eligibility restriction, not a successful review: preserve the original due date and memory state. The effective queue eligibility is the later of the scheduled due date and separation expiry. Show “Waiting until tomorrow” or the actual eligible day instead of counting it as completed.

When siblings are due together, choose the oldest original due date; production wins ties. This prevents production priority from indefinitely starving listening. Recheck eligibility before display and after sync. Once a prompt is shown, withdraw queued siblings from all connected sessions.

**Exceptions:** scheduled relearning of the same failed production item is allowed; other siblings stay buried. An explicit “Practise anyway” action allows a buried sibling but labels the attempt as practice, updates exposure timing, and does not advance its schedule or satisfy transition gates. Undo reverses the grade and gate changes, but cannot undo exposure.

Use one review-attempt identifier for retries so sync cannot double-grade. If disconnected devices generate conflicting sibling attempts, retain both in history, mark the later conflicting attempt primed, and exclude it from scheduling and gate evidence when reconciling. Offline separation is best effort until sync; do not claim a guarantee across disconnected devices.

# Learning paths and recognition replacement

Offer **Production first**, **Recognition first**, and **Keep both** per target or selected batch. Production first is the proposed default for newly opted-in targets, following an initial explanation/example. Recognition first may unlock production after one successful retrieval, Guru, or Master according to the selected path. Guru is an optional familiarity checkpoint, never a universal prerequisite. For Production first, a new audio sibling unlocks after the first successful production retrieval and the separation delay; already-active audio keeps its schedule. Keep both introduces production within the normal new-card budget and leaves recognition active, still subject to separation. Switching paths does not reset existing memory states.

**Production-ready gate:** three consecutive successful, unprimed production reviews on three separate study days, covering at least two contexts and spanning at least seven elapsed days from first to last. A failure resets this run. Hard-but-correct counts; same-day relearning and manual practice do not. This gate controls replacement, not a claim of complete word mastery.

| Recognition type | While production is being established | After production-ready gate |
| --- | --- | --- |
| Word-meaning recognition for the exact same target | If meaning replacement is enabled and Keep both is not selected, temporarily pause linked meaning-only reviews when production activates; preserve their schedules and histories. | Retire paused meaning reviews from the regular queue if replacement remains enabled and Keep both is not selected. |
| Audio word recognition | Keep active and separated; production does not supply listening evidence. | May retire only with the separate listening gate below and the learner’s replacement option enabled. Otherwise remain active. |
| Optional targeted reading recognition | Create or enable only when the learner chooses support for a specific gap, such as repeated difficulty reading a word, an unusual reading, or an exam-relevant gap. Existing reading cards retain their current state unless explicitly changed. | Let intervals grow from successful reading reviews; the learner may retire the card when satisfied with reading evidence. No automatic retirement from cloze success or WaniKani level alone. |
| Sentence comprehension, grammar, or listening exercise | Keep active unless explicitly identified as redundant for the exact same objective. | No automatic retirement from a single word’s production success. |

Pause and retirement are reversible queue states, not deletion and not a synthetic correct review.

**Listening gate for optional replacement:** production-ready plus three consecutive successful, unprimed audio reviews on separate study days, with at least one successful audio review after a gap of seven or more days since the previous known family exposure, and the latest success after production activation. A listening failure resets the audio run. Require these events to be recorded with family separation enabled; legacy aggregate counts alone do not qualify. A target marked “Keep listening practice” never auto-retires. Answer-side audio playback is not a listening test.

Before applying replacement to an existing collection, show a preview: production schedules added, recognition reviews paused, reviews potentially retired later, and protected listening/reading objectives. Existing independent sentence cards are not silently treated as meaning-only duplicates. Retain sources and original content when grouping them.

**Restoration rules:** disabling or removing production restores recognition cards paused/retired by this feature, unless the learner separately suspended them. A production lapse resumes production relearning only; it does not automatically reactivate all recognition siblings. The learner can restore a modality with “Need listening practice” or “Need meaning practice.” A failed optional audio check restores the relevant audio schedule and resets its listening gate, without resetting production. Retired cards have no hidden recurring checks; optional checks are learner-invoked. Manually restoring a modality also enables its keep-practising override, preventing immediate automatic retirement by an already-satisfied gate.

Restored recognition uses its preserved history and the actual elapsed time. Keep any overdue due date, subject to sibling separation and normal daily limits; do not mark the backlog complete or release it outside those limits. Removing a learning target requires the existing explicit deletion flow and is separate from retirement.

# Workload and settings

Adding a context never consumes a new-card slot or creates another review obligation. Introducing a production target does consume one slot in the existing new-card budget, even when recognition is familiar. Do not introduce every eligible target at once. Existing due production and listening reviews use normal daily limits; deferred cards remain visibly pending.

Expose a small set of controls: learning path, replace redundant meaning reviews (on for opted-in targets by default), replace audio after listening evidence (off by default), Keep listening practice, and sibling separation duration (24 hours by default, adjustable upward). Show short reasons for paused, retired, and delayed reviews, plus a Restore action. Put context editing and detailed history outside the fast review flow. Reading practice is opt-in per target; no automatic reading-card creation, mandatory reading gate, or WaniKani integration is required. Keep “Problem with this example” in the overflow menu near Bury and Suspend.

# Delivery and acceptance criteria

Implement within the existing learning-path and review systems where possible. The current UI has transition and retirement concepts, but repository and scheduler compatibility must be checked before implementation. Do not assume existing variant groups already identify word senses or exposure families correctly.

1. Three contexts for one word/sense produce one production due item and one schedule. Separate senses remain separate.

2. In ordinary reviews, all three contexts appear before a repeat; refreshing a shown prompt preserves its context. Same-day failure repetition is recorded separately from rotation evidence.

3. A new context adds no new-card count or independent due date. A flagged context cannot be drawn; if all contexts are flagged, pause production and restore meaning recognition paused by it, with a visible explanation.

4. A review at 23:55 does not unlock its sibling at 00:05. A 48-hour user setting is honored. Buried reviews keep original due dates.

5. Prompt abandonment, manual preview, undo, simultaneous online sessions, offline conflict reconciliation, and retrying the same grade cannot create false successful gate evidence.

6. A word cannot retire meaning recognition using one context, three same-day attempts, or successes spanning less than seven days. The seven-day interval cap ends only after the context-diversity gate.

7. Successful cloze reviews alone never retire audio, kanji reading, or multi-target comprehension exercises. Optional audio retirement requires its own evidence and setting. A new production/audio target creates no reading card and requires no reading review. A learner can explicitly add targeted reading support without changing the production or audio schedule; existing reading cards are not automatically suspended or retired.

8. Production failure does not reactivate all siblings. Disabling production and manually restoring audio preserve existing histories and suspension choices.

9. The review requires no typing or speech service; reveal and grading work with existing shortcuts and without waiting for audio or a content-generation request. “Problem with this example” is available from the overflow menu beside Bury and Suspend, without an extra primary review button; it records no grade and suppresses only the affected context unless none remain usable.

10. Migration preview is reversible and never deletes source cards or combines uncertain homographs automatically.

11. The editor can add, preview, edit, disable, remove, and repair contexts. Selecting an inflected or repeated expression masks only the intended occurrence; full reading and audio remain hidden until reveal for that target.

12. Each selected context uses its own matching furigana, translation, and full-sentence recording. Text/voice revisions and late generation responses cannot mix bundles. Missing offline audio does not block grading or play a different sentence.

13. Using an existing card creates a versioned context with provenance. The source schedule is unchanged by default; an explicitly selected duplicate-production retirement is reversible and preserves history. Import retries are idempotent, and source edits/deletion do not corrupt saved contexts.

# Evaluation

Pilot with a small opted-in set before broad conversion. Track median and 90th-percentile active time per review by modality; total review minutes per target per week; unprimed recall by context; sibling delays; prompt-problem rate; listening failures after restoration; and recognition reviews actually removed. Exclude background-tab time and audio playback from retrieval latency.

Compare rotating cloze review time with the learner’s existing fixed cloze baseline. The initial usability target is no more than a 20% rise in median active review time while reducing duplicate review minutes; treat that as a pilot decision criterion, not a promised effect. If reviews slow down, shorten or repair contexts before adding more grading interaction. Validate transfer separately with occasional fresh listening and tutor use; routine cloze grades alone cannot establish it.
