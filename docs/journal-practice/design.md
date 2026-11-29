# Journal practice

Approved design: journal-tutor-refined.html in the 2026-11-27 visualization workspace.

Journal offers practice instead of a new follow-up question. Existing conversations remain readable. Include actual errors and useful optional improvements, clearly distinguished; omit one-off typos. Group by teachable pattern, grounded in the analyzed entry, never infer recurrence from one occurrence.

Flow: invitation → check topics → separate practice workspace → explanation with examples → exercise → original answer with highlights (no popovers) → tutor explanation with corrected examples → Another example, please / Let's move on / Say something else. Learner controls pacing; moving on is not evidence of mastery. No exercise count, grammar hints in headings, TTS controls, date, or English toggle.

Exercise design chooses the format for the learning objective: contextual dialogue reply, situation response, sentence combining, transformation, or a targeted blank. Explicit “use ながら” is permitted when it defines the task. Prefer communicative application over mechanical conjugation. Use original examples with textbook-quality context, restrained vocabulary, and clear acceptance criteria. Never assume only the model answer is valid.

Generation pipeline (shared backend for web, SwiftUI, Compose):
1. On request, extract at most six grounded topics from an immutable analysis snapshot. Cache per analysis. No extra latency on Journal correction.
2. Generate explanation + first exercise only for the selected current topic. Keep target, rubric, sample answers, and allowed variants server-side. Generate another exercise on demand, using prior answers and formats to avoid repetition.
3. Separate reviewer checks teaching accuracy, naturalness, meaning/use/form, pragmatic fit, answerability, rubric, alternatives, difficulty and accidental giveaways. Reject/repair once; never display an unapproved lesson. Question generation and review each use a bounded queue job.
4. Evaluate an answer using the saved exact exercise/rubric and source text; distinguish actual errors, optional alternatives, and failure to fulfill the task. Validate exact-source highlight spans and complete bracket readings. Recognize requests for help without grading them or advancing.
5. Follow-up messages answer the learner's question without changing progression or creating a new exercise. Navigation is deterministic server behavior, not model output.

Save sessions and operation IDs server-side. Each mutation uses an expected version and stable request ID; polling/reopening must not regenerate or bill twice. Persist draft answers locally by owner/session. Queue failures preserve the previous state and request for explicit retry. Account and entry deletion must make all sessions unavailable. Provider requests use content-free usage accounting. OpenAI requests set `store: false`. No cross-account caches of journal-derived content.

On Submit, reviewed answer matches are graded locally on the server. For other direct exercise answers, TypeSafe receives the exercise instruction and context blocks, learning target, example answer, rubric criteria, and submitted answer. The Jev request omits the full journal, conversation history, and account identifiers. Jev scores of at least 0.87 qualify for immediate acceptance. Lower scores and provider failures go to Luna, which can accept the answer or refer it to the tutor. Clarification messages go to the tutor with the conversation. Only a saved-session change signal travels over the authenticated event stream.

All Japanese generated text includes validated bracket furigana; each client applies existing WaniKani preferences. Reuse the selected tutor, corrected-entry narrator portrait, handwriting preference, and Japanese input engine in every reply field. Preserve IME composition. Auto-growing single-line reply fields, green focus treatment, blue tutor/green learner bubbles, white example panels, large avatars with close 先生 label, seamless tails, and separated completion buttons.

Validation: domain/HTTP ownership, stale version, duplicate retry, queue failure/recovery, source-grounded topics, invalid/missing readings, exact answer preservation, reviewer rejection, alternative answers, progression; UI flow, keyboard/IME, furigana and layout on all platforms. Curated Japanese exercise evaluations supplement deterministic contract tests; model quality is not proven by mocked provider tests.

## Validation record (2026-11-29)

Live model samples covered polite past い-adjectives, simultaneous-action ながら, and hearsay らしい. Formats chosen were dialogue, situation, and dialogue. All three passed a separate review. The grader accepted each model response, accepted the alternate `とても楽しかったです！`, and highlighted only `いでした` in `たのしいでした。`, with a direct tutor explanation and corrected example. Topic extraction grounded the adjective pattern in the source correction. These small samples are a release check, not a guarantee of textbook-level quality for every generated exercise.

A rejected lesson is regenerated on explicit retry. A queued/running operation that has not updated for three minutes becomes retryable when reopened/polled; stale job results cannot overwrite the new attempt. Prior in-progress Journal conversation replies remain available until submitted. Web drafts survive reloads within the tab; native drafts survive process restarts and remain account-scoped.
