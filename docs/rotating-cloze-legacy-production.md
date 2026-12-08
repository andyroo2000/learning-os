# Older production-card duplicates

Conversion plans may include an older `production` card in `retireProductionCardIds`. Its original type, prompt, answer, review history and schedule remain intact. The target's reversible `duplicate_production` policy suppresses its independent reviews; disabling that policy restores eligibility.

The retained production anchor must still be a cloze card. Recognition roles still require recognition cards. Conversion retains the existing whole-path, ownership, snapshot, and retry guarantees. This compatibility path lets existing full-sentence production exercises supply contexts without deleting their historical records.
