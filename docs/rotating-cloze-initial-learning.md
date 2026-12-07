# Initial teaching and first quiz

Online clients begin a new card with `lesson: true` and its `cardId`. The server
freezes an `initialLearning` attempt. Clients reveal that same attempt for the
teaching phase, keep its context for the quiz, and submit one normal grade.
Resuming preserves both the context and lesson mode; a mode change is a conflict.

Prepared clients use the immutable offline event kind `lesson` for every phase.
The first grade still requires a prior introduction reservation, a new canonical
card, a valid bundle, and the normal exposure and concurrency checks. A lesson
cannot turn an existing scheduled review into another new-card introduction.

Lesson grades run the existing FSRS transition and introduction accounting once.
They do not contribute success, diversity, unlocking, or retirement evidence.
Exposure recording and sibling separation remain active. A separate preview or
other priming activity still demotes the attempt to practice; clients must use
the same attempt for teaching and the initial quiz. Downloading a bundle remains
exposure-free. Existing review/practice wire contracts and historical evidence
retain their behavior; the new server flag defaults to false.

Reservation comparison preserves milliseconds, including exact-equality and
one-millisecond-before boundaries. No learner data is converted by this change.
