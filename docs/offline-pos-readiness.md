# Offline POS: production-readiness report (Phase 5)

Date: 2026-11-28. Scope: Offline POS Phases 1–4, reviewed and hardened in Phase 5.

Companion documents:
- `offline-pos-design.md`: how it works, §11 Phase 5 changes
- `offline-pos-rollout.md`: pilot plan, backup, rollback

**What "tested" means here:** only tests actually executed in this lab are reported as passed. The lab is one Linux laptop (Ubuntu 26.04, 8 cores, about 2 GB RAM free during the runs), the MySQL 8.4 container, and headless browsers driven by scripts. **Headless Linux browsers are not proof of Windows, Android, installed-PWA or real-printer behaviour.** Those rows are marked **NOT TESTED**.

## 1. Recommendation

**GO / NO-GO: NO-GO for general use. Conditional GO for a single-till pilot** in one supermarket, once the gates in `offline-pos-rollout.md` §0 are green:

- physical checks on the real till (Windows Chrome or Edge, the real thermal printer, a real power cut and OS restart)
- a backup-and-restore drill
- production environment set (`POS_OFFLINE_ENABLED=true`, `POS_OFFLINE_COMPANIES=<pilot>`, shared `CACHE_STORE`)

Why not a full GO:
- The target platforms were not available here: no Windows, no Android, no installed PWA, no thermal printer, no real power cut.
- Large catalogues (50 000 products) work but take about 2 minutes to set up on a till.
- Some risks are inherent to offline selling (§6).

## 2. Regression results (executed)

| Suite | Result |
|---|---|
| PHPUnit, full MySQL suite | **378 / 378 passed** (includes 8 new Phase 5 tests: transport hardening, production switch, till reports, COGS policy, refunds, multi-till stock contention, full ledger reconciliation, paged catalogue) |
| JavaScript (`npm run test:js`, Node) | **9 / 9 passed** (cart maths equal to PHP, PIN policy, lockouts, PBKDF2 verifier) |
| Pint / `npm run build` | clean / built |
| Browser: 15-step end-to-end workflow (+ crash, storage loss, recovery) | Chrome **26 / 26**, Edge **26 / 26** (Linux), Firefox core flow **11 / 11** |
| Browser: multi-register scenarios (Chrome, 2 separate browsers) | **13 / 13 passed**: both online, both offline, one online + one offline, simultaneous reconnection with the same last stock, cashier deactivated mid-outage |
| Browser: Phase 3 sync regression / Phase 4 PIN regression (Chrome) | **28 / 28** and **35 / 35 passed** |

## 3. Browser and device compatibility matrix

| Environment | Status | Evidence |
|---|---|---|
| Google Chrome 149, Linux (headless) | **TESTED** | E2E **26 / 26 passed** (15-step workflow, browser crash, storage wipe + export/import recovery); Phase 3, Phase 4 and multi-register suites |
| Microsoft Edge 148, **Linux** (headless) | **TESTED** | E2E **26 / 26 passed** (same script) |
| Mozilla Firefox 156, Linux (headless, geckodriver) | **TESTED (core flow)** | **11 / 11 checks passed**. Covers: service-worker shell offline, IndexedDB, non-extractable `CryptoKey` storage, PBKDF2 PIN set (about 8 s) and unlock (443 ms), offline sale, PENDING SYNC receipt content, reconnect and sync once. Printing: `print()` ran but **output NOT VERIFIED** |
| Google Chrome on **Windows** | **NOT TESTED** | no Windows machine |
| Microsoft Edge on **Windows** | **NOT TESTED** | no Windows machine |
| Android Chrome | **NOT TESTED** | no device or emulator |
| Installed PWA (desktop or Android) | **NOT TESTED** | manifest and service worker verified; the install flow itself was not exercised |
| Safari / iOS | **NOT TESTED** | not in scope |
| Headed (normal, visible) browsers | **NOT TESTED** | all runs headless |
| Thermal printer 58/80 mm (ROMESON) | **NOT TESTED** | receipt HTML verified; real printing needs the device |
| Real power loss / OS restart | **NOT TESTED** | simulated with a browser crash (SIGKILL) only |

Checked per tested browser:

| Capability | Chrome | Edge | Firefox |
|---|---|---|---|
| Service worker shell offline | yes | yes | yes |
| IndexedDB, strict-durability writes | yes | yes | yes |
| Web Crypto: non-extractable HMAC key, PBKDF2-600k | yes | yes | yes |
| Cross-tab sync lock (Web Locks) | yes (2 tabs) | via E2E | not separately tested |
| Receipt printing | iframe content verified; `print()` is a no-op headless | same | `print()` ran; no output verified |
| Sync recovery after crash and reconnect | yes | yes | reconnect only |

## 4. Security audit findings

**Fixed in Phase 5** (each covered by tests):

| # | Finding | Severity | Fix |
|---|---|---|---|
| S1 | A captured signed request could be replayed within the 5-minute signature window | High | `X-Pos-Nonce` inside the HMAC; each nonce accepted once (shared cache) → `409 replayed` |
| S2 | CSRF-exempt signed endpoints did not check where a browser request came from | Medium | Fetch Metadata (`Sec-Fetch-Site`) and `Origin` must be same-origin → `403 cross_origin`. The session and signature are still required |
| S3 | Catalogue build ran out of memory at ≥ 10 000 products on a 128 MB PHP worker (HTTP 500, till cannot be set up) | High (availability) | paged catalogue (2 000 per page, pinned price instant), plain query rows, 5 new indexes; peak memory now flat at about 68 MB for 50 000 products |
| S4 | IndexedDB default "relaxed" durability could lose the last committed sales on power loss | Medium (data loss) | completed sales and sync state written with `durability: 'strict'` |
| S5 | Offline selling would be available to every company on deploy; no switch for a rollback | Medium (rollout) | off by default in production, pilot allowlist, and switching off keeps sync open (drain-safe) |
| S6 | No server-side view of sales stuck on tills or lost with browser storage | Medium (operations) | tills report pending count, value and oldest age on each online contact; shown on POS devices with a 1-day warning |
| S7 | A deactivated cashier still signed in got an unexplained retryable 403 | Low | classified `forbidden`, with a "another person must sign in" next step |
| S8 | Every sale anywhere changed the catalogue version, so every online page load re-downloaded the full catalogue | Low (bandwidth) | separate stock version and stock-only endpoint |

**Verified and unchanged** (tests from Phases 1–4 plus Phase 5):
- Session authentication on every endpoint.
- Register HMAC signatures with non-extractable keys; rotation on re-provisioning.
- Company and branch isolation: another tenant's register does not exist for the query; a different header branch gives `branch_mismatch`.
- One register cannot submit another's sales.
- Payload tampering: the server re-adds every line and rejects mismatches.
- `client_uuid` idempotency: duplicate and concurrent submissions post once, verified with 4 truly parallel HTTP requests. A lost acknowledgement returns the original sale.
- A reused uuid with different content is rejected.
- Rate limiting: 30 requests/min per register (429 tested). Request size: 1 MB, 25 sales.
- Device revocation history: sales after offline was turned off or the register was revoked go to review.
- Grant validity at the sale time; cashier deactivation at the sale time; discount rights from the grant.
- PIN: account-password re-entry online (5 tries / 10 min), PBKDF2-SHA256 600k plus a non-extractable server pepper, no PIN or password stored.
- Lockouts: 3 free tries, then 30 s → 60 min; disabled at 10.
- Fail-closed access list; clock-rollback refusal (5-minute high-water mark).
- Pending sales are preserved through logout, lock, PIN reset, re-provisioning and revocation.

**Accepted risks** (documented, not fixable in a browser):

| # | Risk | Mitigation |
|---|---|---|
| R1 | Anyone who copies the till's OS account or browser profile (disk access) can extract the non-extractable key bytes and the pepper, then guess the PIN offline with enough compute. A stolen profile can also impersonate the register until it is revoked | dedicated till OS user; strong PIN or passphrase; fail-closed revocation; every offline sale is re-checked and attributed; sales after revocation go to review. Hardware-bound keys (WebAuthn PRF) are the recommended next step |
| R2 | Revocation cannot be learnt while offline | grants expire (12 h); the unlock screen says it plainly; the server flags sales after revocation or deactivation |
| R3 | A device clock moved forward or frozen is not detected | the server checks sale time against grant validity and future time (`clock_future`) |
| R4 | Disconnected tills cannot reserve stock (overselling) | `insufficient_stock` review; stock never goes negative (tested with 2 tills reconnecting at once) |

## 5. Stock and financial reconciliation (executed)

- **PHPUnit full-ledger test** (opening stock, additional stock in, purchase/GRN, online sale, offline sales including a duplicate retry, a review item closed, an online refund of an offline sale):
  - every stock balance equals the sum of its movements
  - branch average-cost quantities equal branch balances
  - exactly one payment per posted sale, payments = sale totals
  - one sale movement per allocation; COGS = movement cost
  - the sales report agrees with the ledger
  - all five movement types present
- **Browser E2E (Chrome and Edge):**
  - each synced sale's server total equals the offline receipt total, with one payment equal to the total
  - COGS equals its stock movements
  - stock went down by exactly the pieces sold
  - every stock balance in the database equals its movements (0 mismatches)
  - sales posted in till order
- **Multi-register:** two tills sold the same last stock offline. On simultaneous reconnection exactly one posted and the other went to review (`insufficient_stock`). Stock never went negative and no sale was posted twice.
- **Refunds and voids:** offline tills cannot refund or void. Online refunds of synced offline sales follow the normal `sales.refund` permission (a cashier is refused) and are idempotent.
- **Price history:** prices are judged as of the till's sale time; real conflicts go to review; post-as-charged needs `products.prices.manage`.
- **COGS policy:**
  - Offline sales are costed at the branch average **when posted**. Tested: sold at an average of 1 000, posted after a receipt moved the average to 1 500, so COGS = 10 × 1 500.
  - Reports and the dashboard flag periods containing such sales.
  - **Historical gross profit for late-posted offline sales is therefore by policy, not "at the till moment".**
- **Cash for rejected sales:** closed with an explicit outcome (*refunded* / *cash kept*), notes and a typed total, all audited. The review page totals *cash kept* for reconciliation with the cash office.

## 6. Known limitations and unresolved risks

1. **Platforms not tested:** see §3. This must be done on real devices before the pilot.
2. **Large catalogues:**
   - First set-up of a 50 000-product till takes about 115 s (download about 49 s, storing about 62 s), and opening the offline POS takes about 14 s.
   - Fine for 1 000–10 000 products (§7).
   - Improvement path: store the catalogue in chunks (about 1 000 products per record) instead of one record per product.
3. **Sync throughput:** about 2.3 sales/s (about 147 ms server time per sale; 300 sales in about 2 min). Enough for a till's backlog after an outage, but not for thousands of sales.
4. **IndexedDB is not permanent storage.** Clearing site data, a private window or OS cleanup deletes pending sales. Mitigations:
   - storage persistence is requested
   - the installed PWA is recommended
   - tills report holdings to the server
   - **Export (file) → manager Import** recovery, tested end to end after a simulated storage wipe
   - paper/offline receipts are the last-resort evidence
5. **Accepted security risks:** R1–R4 in §4.
6. **First recorded price:** sales made before a product's first recorded price change cannot be proven and go to review (by design).
7. **COGS timing:** policy as in §5.

## 7. Performance (executed, this laptop)

Server, as served (128 MB PHP limit), Perf Mart company with products, 12-pack units, barcodes and prices:

| Products | Pages | Peak memory | Payload (gzip) | Version check | Page time |
|---|---|---|---|---|---|
| 1 000 | 1 | about 60 MB | 0.49 MB (0.06) | ~ | 0.6 s |
| 10 000 | 6 | 64.5 MB | 4.9 MB (0.68) | 106 ms | ≤ 0.46 s, total 1.5 s |
| 50 000 | 26 | 68.5 MB | 24.9 MB (3.4) | 127–240 ms | ≈ 0.36 s mid-catalogue, total ≈ 10.7 s |
| *50 000, before the fix* | 1 | **out of memory at 128 MB** (188 MB needed at 10 000) | | | |

Browser (Chrome, headless):

| Products | First download | Storage | Offline POS ready | Heap | Search | Barcode lookup |
|---|---|---|---|---|---|---|
| 1 000 | 7.3 s | 3.4 MB | 5.2 s | 3 MB | ≤ 31 ms | ≤ 8 ms |
| 10 000 | 20.7 s | 14.4 MB | 5.6 s | 14 MB | ≤ 52 ms | ≤ 15 ms |
| 50 000 | 115 s | 34.9 MB | 14.4 s | 68 MB | ≤ 214 ms (was 659 ms before the fix) | ≤ 28 ms |

- **Checkout latency** (strict durability, 300 offline sales): median 283 ms, p95 314 ms, max 579 ms.
- **Sync:** 300 offline sales synced in 131 s (2.3/s); 0 duplicates; all acknowledged.
- **MySQL:**
  - all catalogue queries are bounded by page or id cursor
  - `EXPLAIN` showed the old page and units queries scanning the whole company; fixed with new indexes and a split query
  - the sync path uses `(company_id, client_uuid)` unique lookups and row locks

## 8. Migrations and deployment

Five additive migrations (listed with their effects and rollback in `offline-pos-rollout.md` §2). Two are new in Phase 5:
- `2026_12_01_000100_add_offline_pending_report_to_pos_devices`
- `2026_12_01_000200_add_offline_catalogue_indexes` (`down()` tested up/down/up/down)

All were applied to the local dev database after backups in `storage/app/backups/`.

**Deployment:** manual only, see the rollout plan §3. New environment variables: `POS_OFFLINE_ENABLED`, `POS_OFFLINE_COMPANIES`. Existing ones: `POS_OFFLINE_GRANT_HOURS`, `CACHE_STORE`.

## 9. Production readiness checklist

- [x] Full regression suites green (PHP, JS, browser) in the lab
- [x] Security findings S1–S8 fixed with tests; R1–R4 documented
- [x] Ledger, payment and COGS reconciliation tests green; COGS policy explicit
- [x] Storage-loss recovery (export → import) tested end to end
- [x] Production switch: off by default, pilot allowlist, drain-safe rollback
- [x] Rollout, backup, restore, monitoring and expansion criteria written
- [ ] Windows Chrome or Edge on the real till: E2E §5 scenarios 1–10
- [ ] Real thermal printer: offline (PENDING SYNC) and official receipts
- [ ] Real power cut and OS restart with pending sales
- [ ] Android Chrome and installed PWA (only if tablets are used)
- [ ] Backup **restore** drill on the production server
- [ ] Production `.env`: `POS_OFFLINE_ENABLED=true`, `POS_OFFLINE_COMPANIES=<pilot>`, shared `CACHE_STORE`
- [ ] Manager and cashier trained (rollout §4)
