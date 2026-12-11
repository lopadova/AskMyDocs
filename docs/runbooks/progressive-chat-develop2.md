# Progressive chat research on develop2

## Scope and baseline

Branch base: `98dd99391ed4bc39ef79a08cfc3153cf0c8d1ebf` (local and remote develop
agreed on 2026-12-11). The existing work on `codex/progressive-chat-research`
was read without changing its checkout; its four committed changes were
cherry-picked into this isolated branch to reuse durable progressive observations,
rather than introduce a second event transport. No release or deployment is implied.

The old ordinary text session first interpreted a request, ran waves of KB/API/MCP
tools, adopted most results only after the entire wave finished, and synthesized at
the barrier. The dedicated order workflow already supported incremental adoption.
The semantic retrieval service already ranks candidates and the evidence access
layer re-checks authorization; this branch reuses them instead of creating another
search or authorization path.

## Contract

- Ordinary web text turns plan one focused KB query. If a planner returns multiple
  independent discovery seeds, the host consolidates them into a bounded query.
  The durable execution list prevents a second KB search attempt even on resume.
  Reading an identified, authorized document is separate from discovering documents.
  The specialized progressive-order workflow remains on its existing contract.
- The ordinary wave still schedules independent tools together within the existing
  physical quota and process limits. Duplicate independent sibling calls are
  suppressed before reservation. Dependencies still require a completed observation
  and are handled by a common next-wave decision.
- The semantic score gate uses existing intrinsic-rerank OR vector thresholds.
  Exact identifiers, source reading and project/actor access checks remain intact.
  A low semantic score is not a source failure. Diagnostics expose the rejected count.
- On each durable adoption, authorized excerpts and bounded structured live records
  can appear as interim chat messages/events without waiting for slower siblings.
  Live records must have identity fields; when explicit current targets are present
  in the request arguments, wrong identities are withheld. A transport success is
  not a semantic guarantee: final claim verification remains authoritative.
  Partial extraction is literal evidence, not an independent generated conclusion.
- Interim messages are explicitly not the final response. Research status and
  source details are expandable, the synthesis phase is marked “Sto organizzando
  le idee…”, and the panel collapses once the final answer arrives. Reloaded answers
  retain their existing source-information action.
- For procedural questions final synthesis must offer practical source-supported
  recommendations, separating proposed actions from documented actions and
  qualifying conflicts, missing facts, conditions and uncertainty.

## Synthetic measurement

Use PHPUnit with its SQLite in-memory environment and fake provider/HTTP
fixtures, never the configured cloud profile. The ordinary web controller,
worker delivery and polling event routes are exercised by the feature suites.
The browser-side MessageThread and session persistence are tested with Vitest.

The same standard-order fixture (three IDs, one KB search, a 30 ms KB pause,
60 ms slow API and one retryable failed API) gives an illustrative local
comparison. Run `ORDER_FIXTURE_TIMING=1 php vendor/bin/phpunit
tests/Feature/Agent/AgentProgressiveOrdersTest.php --filter test_standard_wave`.
On the baseline checkout the equivalent test was named
`test_same_question_with_flag_off_waits_for_the_standard_wave_and_answer`.

Observed baseline: no early structured record, final worker 508.6 ms; 4 API
attempts, 1 logical KB search and 4 provider calls. On develop2 the first
correct A-101 record was already observable while the KB was running (by
47–112 ms across synthetic runs), final worker 459–541 ms, same API/KB/provider
counts. This is a bounded, local fake-provider measurement, not a production
latency guarantee. The fixture intentionally returns an insufficient final
answer; it demonstrates early delivery and coherent identity rather than
real-model final-answer quality. Another variant returns an unrelated B-102
record, which is withheld from interim events. Existing procedural follow-up
tests assert source-bound final facts; the ranking fixture rejects a weak
candidate and a high-scoring other-tenant candidate. Real subprocess concurrency
is covered by the wave process test.

## Rollback

No database migration or schema changes. Existing message metadata, execution
rows, event storage and run result JSON carry the additional information.

- `AGENT_PROGRESSIVE_RESEARCH_RESULTS=false` disables the new ordinary interim
  source-result projection; `AGENT_SINGLE_WEB_KB_QUERY=false` disables the
  new one-query and semantic-score policy. The former is exercised in a synthetic
  rollback fixture that still completes final synthesis and persists no interim
  records. This is a feature-level mitigation, not a wholesale rollback.
- For full rollback, stop accepting new turns, let in-flight develop2 runs and
  their pending children become terminal (or cancel using the built-in run
  control), then return the application and worker revision to verified develop.
  Do not delete conversations, interim messages, execution rows or events.
  Existing develop already understands `session_interim` metadata; additive
  events and result-status fields require no down migration. Restart workers and
  clear/rebuild configuration and frontend assets using the standard release
  process. A live rollback with active real-data runs has not been attempted.

Never point Laravel's E2E reset endpoint at a real database. The full real-browser
integration and provider-quality evaluation need a dedicated synthetic
environment; component and controller tests are the local evidence here.
