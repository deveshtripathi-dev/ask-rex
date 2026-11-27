# Golden questions

The regression test for every phase of the MCP move: the same questions are asked to today's in-process Ask REX
(baseline) and to the brain, and the answers are scored and compared question by question.

- `questions.json` - 45 questions (backoffice assistant, Tester, Developer, QC, app, security) with expected facts.
  An answer passes when each `expect` group has one of its texts in the answer (or its tables), and no `must_not` text.
  Ids and names refer to the local test database; on another server, replace them with the same meaning.
- `run-golden.php` - asks, scores and compares:
  - `php run-golden.php ask --base=http://localhost --channel=backoffice` asks all backoffice questions
    (session cookie from the environment variable `ASKREX_GOLDEN_COOKIE`; app questions use `ASKREX_GOLDEN_TOKEN`).
  - `php run-golden.php score --in=raw.json` scores answers collected elsewhere, e.g. from the browser.
  - `php run-golden.php compare runs/a.json runs/b.json` shows pass/fail per question for two runs.
- `runs/` - run results (not committed; keep the baseline file of each phase with the phase's notes).

Scores check facts, not wording, so a pass means "the right data came back", not "the answer is perfect". Read the failed
answers before deciding a change is a regression: the model can phrase a fact differently from the expected texts.
