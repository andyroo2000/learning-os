# Shared rotating-cloze queues

Clients that send `X-ConvoLab-Review-Capabilities: rotating_cloze_online_v1` (or `rotating_cloze_offline_v1`) receive eligible rotating cards in the existing review, lesson, overview, and offline-reserve endpoints. This is protocol compatibility, not a feature flag: unsupported clients continue receiving ordinary cards and cannot grade rotating cards without an attempt.

A grouped snapshot loads owned targets, source eligibility, context availability, and exposure deadlines in four queries independent of family size. Review/lesson selection picks one available sibling per target by original due date, production tie-break, then canonical ID. It preserves stored due dates. Rotating and ordinary new cards compete in the existing weighted lanes and lesson batch; fetching a queue introduces no card and records no exposure. An offline reserve includes every eligible family member within its horizon, since prefetch is not display and later local selection still enforces separation.

Card resources and canonical sync carry the target ID and required review capability. The client must begin a frozen attempt immediately before display, rather than render the anchor presentation or submit an ordinary grade. Overview counts distinguish delayed and blocked cloze cards. New-card/day remains the existing guidance/accounting contract, not a new hard review cap.

Remaining integration before migration: native/web dispatch from these cards to the frozen review flow, cohort/pile queue projections, and server-backed offline introduction reservations. No live learner cards are converted by this change.
