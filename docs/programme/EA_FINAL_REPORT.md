# Enterprise readiness: final report and scorecard (Dot.Files)

Brief: `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (phases 12 and 13). Baseline, findings register and progress:
`EA_ENTERPRISE_AUDIT.md`. Work: EA-0 to EA-7 (PRs #133, #134, #135, #136, #140, #141, #142, #143, plus mail settings
#137 to #139), and EA-8, the independent reviewers' findings (this PR). 2026-11-27 to 2026-11-30.

## 1. Executive summary

| | Score |
|---|---|
| Baseline (`main` and production, 2026-11-27) | **5.6 / 10**, with one Critical open |
| Final, independent re-score of `8d88b10` (EA-0 to EA-7) | **8.0 / 10**, no Critical or High in code |
| Target in the brief | 9.5 to 10 |

The one Critical found at the start (S-01: changing an account's address could reach files shared with someone else's
address) was fixed, deployed and verified within hours (EA-0). Every High in the code is fixed. Each phase was merged
on green CI and deployed alone, after a verified backup, then checked live (`/up` 200, `/login` to central sign-in).

The target is not reached, and the brief forbids awarding it without evidence. What stands between 8.0 and 9.5:

- proof that only the owner can give: a real email arriving (the test send is waiting on a secret), DMARC enforcement,
  an outside uptime monitor, `APP_ENV=production` on the host, the host's Ghostscript version, and a restore drill;
- an owner decision on S-03 (each platform's API secret limited to the companies that hold that platform);
- work the reviewers judged still open: a manual keyboard and screen-reader pass, queued mail with retries, SQL-side
  sorting for very large folders, and splitting the 870-line `FileBrowser` component.

The verification was independent: three reviewers that did no fixes re-read the code at `8d88b10` (security and
operations; functional, performance and code; UX, accessibility and email). They received the brief, the original
findings and the code, not the implementers' conclusions, and ran the suite, the audits and the benchmark themselves.
They found no Critical and no High in code, and twelve new Medium or Low items. EA-8 fixes the code ones (section 2).

## 2. What the independent verification found, and what EA-8 fixed

| ID | Severity | Found | Status |
|---|---|---|---|
| R-N1 | Medium | Records inside a trashed folder still showed in search, on the document page, in the platform list and in InfoDot's search (trashing a folder marks only the folder) | **Fixed and retested**: `Obj::live()` / `inTrash()` look through ancestors; used by both searches, the platform list, InfoDot search and the document page |
| R-N2 | Medium | Restore could put an item back inside a folder that sits in the trash, where the purge would later delete it | **Fixed and retested**: restore checks every ancestor and returns the item to the front door |
| R-N3 | Low | Restoring to the front door left the paths of everything inside stale for search | **Fixed and retested**: the subtree's search text is refreshed |
| S-N1 | Medium | In break-glass local mode an unverified address still counted in the data export and in account deletion (it could read others' sharing records, or wipe an address from other companies' trails) | **Fixed and retested**: only a verified address names records; the deletion scrub runs only for one |
| S-N2 | Medium | `server-logs.yml` printed raw log lines into the public Actions log | **Fixed**: only time, level, exception class and event key are printed. The two past runs were checked: they published event names and CSP reports, no addresses or file names |
| E-N1 | Medium | The activity-alert email put file, company and person names into Markdown unescaped, so a file name could become a link | **Fixed and retested**: names pass through `FilesActivity::plain` |
| S-N5 | Low | Six workflows had no `permissions:` block | **Fixed**: read-only token on every workflow |
| F-07b | Low | Company-deletion approval and both rejections checked the status, then updated it | **Fixed and retested**: decided once, by a conditional update in the same transaction |
| U-N2 | Low/Medium | The "Add team member" email field was labelled by a missing id | **Fixed and retested** |
| U-N3 | Low | The bell's same-app check was a prefix test | **Fixed and retested**: scheme, host and port must match |
| U-N4/R-N5 | Low | "Show more" did nothing past 5,000 records; search stopped at 500 silently | **Fixed**: the page explains both limits |
| U-N5 | Low | One title for every page; no `<main>` or `<h1>` on public pages; no `<h1>` on settings | **Fixed and retested**: per-page titles, landmarks and headings |
| U-N6/N7 | Low | The skip link missed its target in some views; the upload dialog did not hold focus | **Fixed**: the records region is the target everywhere; `x-trap` on the dialog |
| U-N8 | Low | Settings headings and buttons in Title Case | **Fixed**: sentence case |
| U-N9, A-01b | Low | Email footer text 3.06:1; two landing-page labels at 3.68:1 and 4.39:1 | **Fixed**: 5.7:1, 5.2:1 and 6.2:1 |
| R-N4 | Low | The benchmark's documented command ran nothing | **Fixed**: renamed `ResponseTimeBenchmarkTest.php`, still outside the default suite |
| S-N3 | Low | A captured signed read could be re-posted to the trash endpoint within five minutes (the signature does not cover the path) | **Open**: signing method and path needs a coordinated change on every calling platform |
| S-N4 | Low | Reviewer read `limiters.login => null` as "no limit" | **Not a defect**: Fortify applies its own 5-a-minute `EnsureLoginIsNotThrottled` when no limiter is named (`AuthenticatedSessionController.php:86`) |
| U-N10 | Info | The shared bell says it opens a menu (`aria-haspopup`) but opens a region | **Open, shared component**: `dot-ui` is drift-locked; for the dot-ui owner |

EA-8 also typed `File::obj()` for static analysis, which let the PHPStan baseline shrink again (99 at the start, 67
after EA-7, 65 now).

## 3. Security and data protection (20%): 5.0 → **8.6**

Fixed and retested; S-03 and Ghostscript are owner-held. The Critical (S-01) holds end to end (reviewer's trace):
InfoDot owns linked addresses, a local change resets verification, addresses are stored and compared in lower case,
and every share path checks a verified address. Enforced CSP (switchable back to report-only), replay protection on
signed writes and the membership webhook, PDF render limits, locked share panel, 2FA throttle, strict legacy hand-off
origin, sandboxed inline files with RFC 6266 names, safe defaults, dependency audits clean and gated in CI. POPIA: a
policy that describes the product, retention periods enforced daily, deletion that removes the person's address from
what remains, a self-service data export. Remaining: `unsafe-inline`/`unsafe-eval` in the CSP (Alpine/Livewire), the
signature not covering method and path (S-N3), no trusted proxy configured (correct today, LiteSpeed serves directly).

## 4. Functional correctness and regression stability (15%): 6.5 → **8.2**

Fixed and retested. First-run New folder works; search covers one company's own records and follows renames; nothing is
filed into the trash; file content and rows are written and removed together; versions are numbered under a lock;
operator approvals go to the trash and are decided once; shares are decided once and renewable at the cap; missing
content answers 410. EA-8 closed the two Medium gaps the reviewer found (R-N1, R-N2). 509 tests, 3,058 assertions.
One test showed as flaky only when two suites ran in the same checkout at once (shared fake disk), not in CI.

## 5. UX/UI quality and usability (15%): 6.5 → **8.0** (partially verified)

Settings pages readable in both themes on the ledger tokens; InfoDot-managed membership explained instead of a form
that drifted; the bell and the approvals badge; legal pages set as documents; large folders paged with a clear count.
EA-8 adds page titles, sentence case and explicit limits. Not done: user testing; the mail theme still follows the
landing page's palette rather than the ledger (a design decision for the owner).

## 6. Accessibility (10%): 6.5 → **7.2** (partially verified)

Axe-core in CI on ten signed-in pages in desktop light, desktop dark and phone; serious or critical issues fail the
build (it caught one contrast failure before merge). Token contrast passes AA in both themes. EA-8 adds landmarks,
headings, the skip-link target, dialog focus handling and fixes the remaining contrast spots. Not done, and needed for
a higher score: a manual keyboard and screen-reader pass, scans with data present (rows, open bell, open dialogs), and a
phone-dark scan.

## 7. Email communication (10%) and 8. Notifications: 4.0 → **7.3**

A From address can no longer be empty (it was: every email failed). Dot.Files now sends with InfoDot's settings, from
`infodot.co.za`. Share requested, approved, declined and deletion decisions reach the right people in the bell and by
email, once each, after the response, with failures contained and names made Markdown-inert (now including the
activity alert). Read notices kept 6 months, unread 12. **Blocked by external dependency**: a controlled live send (the
`MAIL_TEST_TO` secret must hold a bare address) and DMARC/SPF tightening. Not done: queued sending with retries,
notification preferences, notices for revoked or expired shares, bounce handling.

## 9. Performance and scalability (10%): 4.5 → **7.8** (measured)

Measured on SQLite (the production engine) at 1k, 10k and 50k documents (`EA_ENTERPRISE_AUDIT.md` section 6). The worst
case, a folder of 10,000 documents, went from 24.1 s to 0.76 s; search from 2.8 s to 0.55 s; query counts stay flat
(no N+1). Indexes on every lookup column, subqueries instead of id lists, streamed version content. Remaining: the
listing still loads and sorts a whole folder before drawing a page; search is a `LIKE` scan; no load test on the host.

## 10. Code quality and architecture (10%): 6.0 → **7.4**

Pint clean across the tree and gated; PHPStan level 5 gated, baseline 65 entries; dead files removed; services for
search, retention, trash, notices and export. Remaining: `FileBrowser` at about 870 lines, role checks repeated in six
classes, upload limits defined in three places.

## 11. Infrastructure and operational readiness (10%): 5.0 → **8.4** (partially verified)

Deploys only a commit with green CI, exactly that commit, after a SQLite snapshot (no snapshot, no deploy), with a
recorded release history and a `rollback.yml` that reuses the deploy's own guards. The app-folder probe now tells the
host's bot-protection page from a served file. Daily logs kept 30 days; the owner's cron order adopted; trash and
retention sweeps run from traffic. `SECURITY.md`, Dependabot, read-only workflow tokens. Remaining: no restore drill,
snapshots on the same host, no outside monitoring, `APP_ENV=local` on the host.

## 12. Automated testing and CI

Every pull request runs: the suite on PHP 8.4 and 8.5; Pint; PHPStan; every migration on a SQLite file; composer and npm
audits; the committed `public/build` against a fresh build; axe on the signed-in pages; dependency review; secret scan.
Response times are measured on purpose with `tests/Performance`.

## 13. Final weighted scorecard

| Area | Weight | Initial | Final (`8d88b10`, independent) | State |
|---|---:|---:|---:|---|
| Security and data protection | 20% | 5.0 | **8.6** | Fixed and retested; S-03, Ghostscript blocked by owner |
| Functional correctness and regression stability | 15% | 6.5 | **8.2** | Fixed and retested; EA-8 closes the reviewer's two Mediums |
| UX/UI quality and usability | 15% | 6.5 | **8.0** | Partially verified (no user testing) |
| Accessibility | 10% | 6.5 | **7.2** | Partially verified (no manual screen-reader pass) |
| Email and notification reliability | 10% | 4.0 | **7.3** | Fixed and retested; live delivery blocked by external dependency |
| Performance and scalability | 10% | 4.5 | **7.8** | Fixed and retested (measured) |
| Code quality and architecture | 10% | 6.0 | **7.4** | Partially verified |
| Infrastructure and operational reliability | 10% | 5.0 | **8.4** | Partially verified (no restore drill) |
| **Weighted total** | 100% | **5.6** | **8.0** | |

(8.6×0.20 + 8.2×0.15 + 8.0×0.15 + 7.2×0.10 + 7.3×0.10 + 7.8×0.10 + 7.4×0.10 + 8.4×0.10 = 7.96.) EA-8's fixes were
retested by tests written for each finding, but have not been through a second independent review, so the score is
left at the reviewers' figure rather than raised.

## 14. Outstanding risks and external dependencies (in order)

| # | What | Who | Lifts |
|---|---|---|---|
| 1 | Put a bare address in the `MAIL_TEST_TO` secret, run Mail Config `test`, confirm arrival and SPF/DKIM pass | Owner | Email to about 8.5 |
| 2 | DMARC from `p=none` to `quarantine` with a `rua` address; SPF `-all` once aligned | Owner (DNS) | Email |
| 3 | `APP_ENV=production` in the host `.env`, then `config:cache` | Owner | Security, operations |
| 4 | Decide S-03: limit each platform's API secret to companies that hold that platform (asks InfoDot during API calls, reversing R-50's rule) | Owner | Security |
| 5 | Report the host's Ghostscript version and ImageMagick `policy.xml`, or set `FILES_PDF_PREVIEWS=false` | Owner | Security |
| 6 | An outside uptime monitor that the host's bot protection allows | Owner | Operations |
| 7 | A restore drill from a `backups.yml` archive and a `pre-deploy-*.sqlite` snapshot into a scratch copy, timed | Owner allows, pipeline runs | Operations to about 9 |
| 8 | A manual keyboard and screen-reader pass of the main journeys | Owner or a tester | Accessibility to about 8.5 |
| 9 | Signing method and path on platform requests, fleet-wide (S-N3) | Fleet change | Security |
| 10 | Queued mail with retries, notification preferences, revoked/expired share notices | Next phase | Email |
| 11 | SQL-side sort and paging for folders over about 10,000 records; split `FileBrowser` | Next phase | Performance, code |

## 15. Ongoing maintenance and monitoring

- Before every deploy, back up from the InfoDot repository: `backups.yml` with `keys=files`, `mode=run`, then
  `mode=verify`. The deploy then takes its own snapshot and refuses a commit whose CI is not green.
- If a release misbehaves: `rollback.yml` with the commit the deploy log names.
- Weekly: merge Dependabot pull requests once CI is green (audits gate them).
- Monthly: `server-logs.yml` for error counts by kind; `php artisan dot:cron-status`; re-run
  `tests/Performance` after large changes to listing or search.
- Keep the PHPStan baseline shrinking: fix an entry, regenerate, commit.
- Re-run this brief yearly, or after any change to sign-in, sharing or the platform API.
