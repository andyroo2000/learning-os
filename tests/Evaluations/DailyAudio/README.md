# Daily Audio translation regression

Run `php tests/Evaluations/DailyAudio/run.php` with the normal application dependencies and test provider credentials (`OPENAI_API_KEY` and `JOURNAL_JEV_API_KEY`). Use this when changing drill generation prompts, the model or reasoning effort, including deployment-only overrides. The ordinary CI suite checks the reviewed generator fingerprint and default model settings without using credentials.

The live check generates Japanese and English pairs from three synthetic cards, checks known faithful and misleading controls, then prints every fresh pair for review. Inspect all pairs, including those marked OK. In particular, Jev can miss differences between inability and an action that did not happen. A flagged pair or control mismatch exits nonzero. Investigate it before accepting the change. After a successful run and review, copy the printed baseline JSON into reviewed.json and include it in the PR.
