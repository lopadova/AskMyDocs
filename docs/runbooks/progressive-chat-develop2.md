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

- Ordinary web text turns plan one focused KB query **per distinct knowledge
  intent**, not per turn. Pure paraphrases of the same request are consolidated
  before dispatch. Separate requested records, unrelated topics, dates, source
  constraints and negations remain distinct, parallel searches. The planner and
  structured interpretation express this contract; the host compares eligible
  independent actions and prior completed executions. Exact query and purpose
  equality is sufficient only with identical hard anchors, arguments and scope.
  Other pairs require an independent JEV equivalence decision at .95 confidence.
  Up to ten pairs are assessed in one bounded, single-attempt decision per wave;
  missing and inconclusive decisions retain the separate searches. No lexical
  similarity or overlap of search results establishes equivalence.
  Scope is the current tenant, project, actor and effective retrieval filters;
  identifiers, numeric/date anchors, polarity and explicit source markers are
  protected. Actions needed by dependencies are not suppressed. A masked or
  potentially PII-obscured query does not participate in semantic equivalence.
  Reading authorized identified documents remains distinct from discovery.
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
  For ordinary web turns, a small chat model proposes a bounded summary for
  each admissible candidate; a separate progressive JEV profile decides
  relevance/coherence and whether the proposed text is fully entailed. Only
  confidently relevant source candidates are displayed. Unsupported summaries
  fall back to literal evidence only if relevance was accepted; missing,
  uncertain or failed relevance suppresses the preview. Final synthesis still
  independently grounds its claims against the full authorized evidence.
  Overlapping KB results keep distinct sources and passages in the aggregate;
  the interim publisher withholds only identical already-emitted citations.
- Interim messages are explicitly not the final response. Research status and
  source details are expandable, the synthesis phase is marked “Sto organizzando
  le idee…”, and the panel collapses once the final answer arrives. Reloaded answers
  retain their existing source-information action.
- For procedural questions final synthesis must offer practical source-supported
  recommendations, separating proposed actions from documented actions and
  qualifying conflicts, missing facts, conditions and uncertainty.

## Intent-regression measurements (synthetic)

The coordinator fixture records actual completed KB executions, not merely
planner proposals. Every case also dispatches a distinct API sibling in the
same wave. Results:

| Request | KB executions | Equivalence decisions |
| --- | ---: | ---: |
| Single return request | 1 | 0 |
| Two synonymous return questions | 1 | 1 |
| Email order 123 and order 456 | 2 | 0 |
| Return procedure and annual leave | 2 | 1 |
| Same topic, years 2025 and 2026 | 2 | 0 |
| Same topic, emails versus manuals | 2 | 0 |
| Positive versus negative condition | 2 | 0 |
| Uncertain or failed decision | 2 | 1 |
| Identical query and purpose | 1 | 0 |

Changing the effective source-type filter also invalidates prior intent reuse.
The actual forked-worker fixture runs two distinct KB lookups and an API lookup
in three separate PIDs; all three start before any finishes, and a dependent
API runs only after the common barrier. Despite identical mock documents from
both searches, only one identical document/passage remains in the aggregate.
A separate publisher fixture verifies a shared citation is emitted once and a
new source remains visible. Chromium and React tests count distinct KB requests
even when they have the same source label. All provider responses are mocked;
real semantic classifier quality and latency are not measured.

## Previous synthetic measurement (historical one-query fixture)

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
  source-result projection; `AGENT_INTENT_KB_DEDUP=false` disables the
  intent-aware host policy, `AGENT_SEMANTIC_KB_DEDUP=false` retains exact-only
  deduplication, and `AGENT_RANKED_WEB_KB=false` disables the semantic-score gate. The former is exercised in a synthetic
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

### Additional review-stage measurements

The ordinary web controller fixture enables review only with mocked chat and
decision providers. It observes the first accepted record/summary by 50.8 ms
and final completion at 481.4 ms (one local sample; the mocked provider performs
no real inference). Actual durable execution counts: 1 KB search, 4 API
attempts including the retry, 4 original planner/interpreter/final calls plus
3 quick summary proposals and 3 independent decisions (two valid API results
and one KB result; the failed API result is not model-reviewed). The fixture
asserts the KB search executes exactly once, both source kinds are reviewed,
and the provisional generated summary appears before the KB returns.

Budget: `AGENT_PROGRESSIVE_REVIEW_MAX_RESULTS=4` by default, one durable
reservation per completed execution, at most five candidates per review,
one bounded proposal and one decision with no decision retries. The default
summary deadline is 3 seconds and `JEV_PROGRESSIVE_TIMEOUT=3` seconds.
Provider-specific fast defaults include GPT-4o-mini and Gemini Flash;
`AGENT_PROGRESSIVE_SUMMARY_MODEL` can override the stage default, subject to
the existing explicit tenant model governance. `JEV_PROGRESSIVE_MODEL`
selects the decision model. The proposal happens only after the execution
and evidence commit, not before the initial wave dispatch, and it holds no
run transaction open while inference runs. The parent callback is bounded
but may delay adoption of a later sibling or dispatch of a subsequent batch;
real-provider latency and cost remain unmeasured. A second ACL check before
publication rejects changed or revoked sources. No retry on uncertain
dispatch, no model calls when quota/deadline is exhausted, and no hidden
provider use in tests.

`AGENT_PROGRESSIVE_REVIEW=false` restores the preceding literal-only preview;
`AGENT_PROGRESSIVE_RESEARCH_RESULTS=false` suppresses previews completely.
No migration. The new flag defaults to enabled in normal runtime and is
explicitly disabled in ordinary tests, except dedicated mocks.

Browser smoke test: `node scripts/qa/progressive-review-browser.mjs`.
Runs real headless Chromium against the actual React MessageThread with
synthetic events/messages; it uses a loopback-only Vite process, blocks all
non-loopback browser requests, and does not start Laravel or access a DB.
It verifies concurrent status, interim message, verified summary popover,
synthesis banner, final collapse and reopen. Full stack browser integration
against a seeded backend and real-provider quality remain unvalidated.

Never point Laravel's E2E reset endpoint at a real database. The full real-browser
integration and provider-quality evaluation need a dedicated synthetic
environment; component and controller tests are the local evidence here.
