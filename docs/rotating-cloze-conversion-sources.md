# Conversion source provenance

Conversion contexts optionally accept `sourceCardId` and `sourceRevision` as a pair. The source must be among the selected owned cards. Its content revision is checked under the existing owner lock when previewing; applying the plan still checks the complete snapshot of every selected card.

The published context and its immutable revision retain `source_card_id` and `source_revision`. Arbitrary source fields inside `content` remain ignored. Existing clients may omit the pair for manually authored contexts. Revision zero is valid for cards that have never been edited. Source attribution does not change review schedules or imply that the user viewed the example.
