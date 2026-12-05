# Function-scoped source review

The prior 7.5.3 gate froze aggregate annotation counts and allowed raw request
access by filename. That could miss a new handler in an existing file or a
changed implementation with the same scanner findings.

`security-reviews.json` migrates those existing exceptions to exact function
identities. This is an inherited-exception inventory, not a claim that all
annotation-blind findings are vulnerabilities or that they disappeared. It records
the function body hash, raw request types, suppression text, annotation-blind
finding counts, existing boundary rationale and regression-test references.
The containing file code hash also binds helper callers and authorization flow.
Whitespace and line movement do not invalidate bodies. Added handlers, altered
bodies, new suppressions and changed finding sets require inspection.

The migration also enables WordPress.DB.PreparedSQL in the annotation-blind pass.
Its additional findings were inspected in DiscoveryAuditor, MediaAuditor,
AuditRunRepository, PublishedPostSource, AtomicOneTimeStateStore, Uninstaller,
StaticOwnershipStore, TaskRepository and EligibleContentRepository. They involve
fixed SQL fragments with placeholders and preparation across variables, rather
than unprepared request interpolation. In particular, IN lists construct one
typed placeholder per value; static ownership appends literal lock predicates;
atomic deletion selected between two fixed prepared templates. This paragraph
describes the inherited migration inventory: `AtomicOneTimeStateStore` has since
been removed. Current Cloudflare transaction pointers use the reviewed
`CloudflareOptionStore` and exact-byte `RawOptionStore` operations under the
captured database-session fence.

Nonce findings in private helpers rely on authenticated callers; reviewing only
the helper is insufficient. Inspect callers and negative request tests whenever
the flow changes. ExceptionNotEscaped findings represent error data consumed by
contextual HTML or JSON sinks. ProtocolOutput's exact non-HTML emitter exception
remains separately pinned in wporg-source-allowlist.json.

This release removes whole-request copies from conditional HTTP handling,
Markdown alternate selection and settings notices. It adds bounded conditional
header fields, retains protocol validator tests, and checks the Cloudflare start
action's method and nonce before its bounded operation selector.

Never refresh this ledger merely to silence a failure. Read the affected function,
callers, output sinks and regression evidence, fix unsafe behavior first, and
record why any remaining scanner limitation is safe. The per-release security
review must explicitly assess this inherited inventory, not mistake it for a
zero-findings annotation-blind audit. Official Plugin Check still requires zero
findings on the installed ZIP.

### Origin publication withdrawal in 8.1.2

The existing request and SQL exceptions in the changed files retain their
function bodies, finding sets and input contracts. The new admin migration
notice is restricted to site managers and emits translated, escaped text.
Settings import, export and regeneration still check their existing method,
capability and nonce before accessing request data. Uninstall adds one owned
option to its fixed inventory. Static cleanup selects owned records through the
existing prepared queries and rechecks ownership before deletion.

The public handlers keep their method, route and eligibility checks. Full-mode
reads select an installation-private file using the publication generations,
verify its recorded content hash and recheck freshness. RAG also checks current
post eligibility. Conditional response handling checks the applicable family
generation before accepting a validator. The withdrawal regression covers
private and password-protected posts, queued and failed writes, an independent
family change and a retained, administrator-edited legacy file.

### Security hardening review for 8.1.3

All 217 pre-existing reviewed scopes retain their exact annotation-blind finding
sets, request-superglobal lists, and suppression sets, and no direct filesystem
I/O calls were added. One user-approved line-scoped `DirectQuery`/`NoCaching`
read annotation was added on `TranslationRegistry::get_group_members_fresh`
(bringing the exact ledger to 218 reviewed scopes) so cross-site multisite
translation-group authorization queries the plugin-owned custom table freshly
without stale-cache bypasses; its full boundary review is recorded in
`docs/dev/TRANSLATION-AUTHORIZATION-REVIEW.md`. Thirty-three pre-existing
entries changed only their containing file hashes because unrelated methods in
those files were hardened (bounded diagnostic HTTP probes, REST briefing and
JSON Feed generation fences, `well_known` edge invalidation and per-mutation
generation epochs, sink-level filesystem revalidation and bounded `WP_Filesystem`
ownership reads, Varnish HTTPS-by-default transport validation, and private REST
`api_secret` strength and redacted rotation controls).

Four reviewed function bodies changed after line-by-line inspection:
`InternationalPanel::save_meta_box_data` now forwards the escaped actionable
failure message and `absint()` status to `wp_die()` while retaining its prior
nonce/capability gate and adding cross-site group-member authorization;
`SettingsAjax::require_post_request` tightened `$_SERVER['REQUEST_METHOD']`
validation with `is_string()` and also guards `ajax_rotate_api_secret` (POST,
`manage_options`, nonce, CAS write, and `no-store` one-time secret response);
`Plugin::run` registers `cybermaps_cache_family_invalidated` with three
accepted arguments without changing its framing-header selector; and
`Orchestrator::handle_regeneration` passes explicit `( 'discovery', true, true )`
to `CacheManager::clear_family()` after its existing authorization checks.
