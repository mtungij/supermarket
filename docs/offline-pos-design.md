# Offline-first POS

**Status (2026-11-28):**
- Phase 1 (offline foundation) is implemented.
- Phase 2 (offline cash checkout) is implemented.
- Phase 3 (secure synchronisation and manager review) is implemented and tested locally: unit/feature tests and headless Chrome.
- Phase 4 (offline PIN unlock and sync management) is implemented and tested locally (§10).
- Phase 5 (production-readiness review) is done in the lab: see `offline-pos-readiness.md` (results, GO/NO-GO) and `offline-pos-rollout.md` (pilot plan). Physical Windows, Android and printer checks are still required before the pilot (marked NOT TESTED).
- The online POS (`pos-and-sales.md`) behaves as before. `CheckoutService` only gained an optional offline-replay argument.

> **No shifts.** A cashier signs in and sells. There is no open or close shift, no float and no cash-up step.

## 1. Existing code the offline POS builds on

| Concern | Existing code | How offline uses it |
|---|---|---|
| Registers | `pos_devices`, `PosDeviceService`, `PosRegisterResolver` (selling location per device) | A register is the unit of offline provisioning and the IndexedDB partition |
| Scanning | `BarcodeService::lookup` (normalise, exact barcode, then SKU on the base unit), `resources/js/pos/scanner.js` keyboard-wedge queue | The same order is implemented client-side in `catalogue.js` |
| Pricing | `PriceService::resolve` (branch unit price, company unit price, base default, base × factor) | `OfflineCatalogue` resolves every sellable unit in bulk with the same rules. A test compares every unit against `resolve()` |
| Units | `UnitConversionService::toBase` (4 dp, exact base, whole-unit products) | The snapshot carries `factor` and `whole` so the till can validate quantities (Phase 2) |
| Cart maths | `CartCalculator` (prices incl./excl. tax, line discount, 2 dp rounding) | Phase 2 ports it to JS with shared test vectors. The server recalculates anyway |
| Checkout | `CheckoutService::checkout(..., client_uuid, ...)`: one DB transaction, re-pricing, FEFO allocation, `StockLedger`, idempotent on `UNIQUE(company_id, client_uuid)` | Phase 3 replays offline sales through it (see §6) |
| Stock | `StockLedger` (only writer, immutable movements), `PosCatalog::availableMany` | The snapshot carries the selling location's sellable quantity as a hint only |
| Receipts | `config/pos.php` widths (58/80 mm), `ReceiptController` | Phase 2 renders a local receipt marked *pending synchronisation* |
| Audit | `HasDocumentEvents` | Device provisioning, re-provisioning and disabling are recorded on `pos_devices` |

## 2. Business rules: what the till checks and what the server re-checks

| Rule | Till (offline) | Server (sync) |
|---|---|---|
| Product active, unit sellable, price > 0 | from the snapshot | re-validated (`PosCatalog::item`) |
| Price | snapshot price, kept on the line | re-resolved. A difference becomes **needs review** and is never silently rewritten (§6) |
| Tax | product tax class rate from the snapshot | recomputed |
| Unit conversion / whole units | yes | yes (`toBase`) |
| Discounts | only when the cashier's grant carries `sales.discount` (copied from their online permissions when the grant was issued). Range 0 to gross, 2 dp | permission and range re-checked |
| Payment | **cash only**, tendered ≥ due, change from cash | re-validated (`payments()`) |
| Stock | warning only (snapshot hint) | real FEFO allocation under locks. A shortage becomes **needs review** |
| Permissions | valid offline grant (`pos.access` + `sales.create`) | grant existed and covered the sale time, cashier still active (else review) |
| Tenant / branch / register | the partition belongs to one register | device signature + session + `TenantContext` |

## 3. Security model (implemented)

**Provisioning (managers, `pos_devices.manage`).** On the online POS, *Enable offline selling on this register* calls `POST /pos/offline/provision`:
- The server generates a 256-bit secret and stores it **encrypted** (`offline_secret`, APP_KEY).
- It returns the secret once.
- The browser imports it as a **non-extractable** WebCrypto HMAC key, stores the `CryptoKey` in IndexedDB and drops the raw value.

Re-provisioning (another browser) rotates the key, so the old browser stops working at once. *Turn off offline* (POS devices page) and *Revoke* also end it.

**Signed device requests.** `X-Pos-Device`, `X-Pos-Timestamp` and `X-Pos-Signature` carry HMAC-SHA256 over `METHOD\nURI\nTIMESTAMP\nsha256(body)`. The signature is bound to the exact request and valid for 5 minutes. The browser corrects its clock from `X-Server-Time`.

The `pos.device` middleware runs **after** `auth` + `tenant`, so a request must satisfy all of the following:
- signed-in, active member
- device of *that* company (other tenants' devices do not exist for the query)
- device active, with offline enabled
- device in the **current header branch**
- valid signature

Errors use stable codes: `signature_missing`, `signature_invalid`, `device_unknown`, `device_revoked`, `branch_mismatch`, `clock_skew`.

**Offline sign-in.** No password, PIN or session credential is cached.
- When a cashier is online on a provisioned till, the server records a grant in `pos_offline_grants` (cashier, register, branch, permissions, 12 h default via `POS_OFFLINE_GRANT_HOURS`).
- Offline, only that cashier can use the till, until expiry, *Lock till* or logout.
- Logout first deletes the local grant, then revokes it server-side.
- A locked till needs an online sign-in. There is deliberately no offline unlock, so nothing secret is kept on the device.
- Every Phase 3 sale carries its grant uuid and is re-checked at sync.

**Data partitioning.**
- One IndexedDB (`shoppilot-pos`). Every business record is keyed by register uuid (a register belongs to one company + branch). Cashier records are also keyed by user.
- The online page only opens a local register whose company and branch match the **server-rendered** context. The offline shell shows nothing without a valid grant.
- Another company's user on the same browser never sees or refreshes that partition.

**Limitation (documented, not solvable in a browser):** anyone with access to the same OS account and browser profile can read IndexedDB with developer tools. Use a dedicated OS user or browser profile per till. Do not share a till profile with personal browsing.

## 4. PWA and caching (implemented)

- `GET /manifest.webmanifest`: installable. Scope and start URL are `/pos`, display standalone.
- `GET /pos-sw.js`: generated service worker. Its version is derived from the build manifest, the worker template and the shell.
- **Cached:** the offline shell (`/pos/offline`), the PWA icons and the built `/build/*` assets. Nothing else.
- POS navigations are **network first**. Only when the network fails does the worker serve the shell.
- Livewire requests, API calls and tenant pages are never cached.
- The shell, manifest and worker are served **without the web middleware**: no session cookie, no CSRF token, no tenant or user data.

## 5. IndexedDB schema (implemented, `resources/js/pos/offline/db.js`)

| Store | Key | Content |
|---|---|---|
| registry | key | `active` register, clock offset |
| devices | uuid | company, branch, name, locale, non-extractable `CryptoKey`, `blocked` |
| sessions | device | current cashier grant on this till |
| catalogue_meta | device | version, synced_at, valid_until, counts, settings, cash methods |
| products | `device\|id` | product + sellable units with resolved prices, tax rate, available hint |
| barcodes | `device\|CODE` | normalised barcode → product + unit |
| carts | `device\|user` | open cart per cashier (ids + what was typed; survives refresh and restart) |
| outbox | client_uuid | completed offline sales: immutable `sale` payload + checksum + `status` + `sync` metadata |
| sync_log | ++id | Phase 3 |

A catalogue refresh replaces products, barcodes and meta of one register in **one** transaction. Refreshes, sign-out, re-provisioning and revocation **never** touch the outbox.

`valid_until` is the earliest scheduled price change after the snapshot. Past it, the till warns that prices may be stale.

## 6. Phase 2: offline cash checkout (implemented)

The checkout runs in the offline shell (`/pos/offline`, served for `/pos` when the network fails). It makes no Livewire or network requests.

- **Lookup:** barcode or SKU first (scanner = keyboard + Enter), then name search, all from IndexedDB. Scanning the same product/unit again adds to the line.
- **Maths:** `decimal.js` is a BigInt port of `App\Support\Decimal` (scale 12, truncation, half-up rounding). `calc.js` ports `CartCalculator`, `toBase` and the cash rules.
  - `tests/Fixtures/offline-cart-vectors.json` is generated from the PHP code.
  - It is asserted by `OfflineCheckoutContractTest` (PHP) **and** `npm run test:js` (Node). The till and the server agree to the cent.
- **Units:** any sellable unit of the product, re-priced from the snapshot. Whole-unit products refuse fractions. Weighed products accept up to 4 dp.
- **Cash only:** tendered ≥ total, change = tendered − total. No credit, card, mobile money, refunds, voids or exchanges offline.
- **Grant:** re-read at the moment of sale. Expired or locked means no sale (the cart is kept for that cashier).
- **Saving:**
  - A local sequence number is reserved first (gaps are harmless).
  - Then **one IndexedDB transaction** adds the outbox record (`add`, keyed by the cart's `client_uuid`) and deletes the cart.
  - Success is shown only after the transaction commits **and** the record reads back with the same checksum.
  - Double clicks, Enter + click and retries cannot create two sales: a busy flag, plus the same key and `ConstraintError` returning the existing record.
- **Local reference:** `OFF-<last 4 of register uuid>-<sequence>`, e.g. `OFF-8E4D-000001`. No server sale number is ever generated offline.
- **Receipt:** printed from a hidden iframe (`srcdoc`), 58/80 mm. It shows:
  - ShopPilot branding, company, branch, address and phone
  - local reference, date (company timezone), cashier, register
  - items, discounts, VAT, total, cash received, change
  - **PENDING SYNC — Not yet recorded on server** (twice)
- **Pending screen:** reference, date/time, amount, cashier, status, reprint. There is no edit or delete anywhere. A checksum mismatch shows *Record changed after completion*. *Export (file)* downloads the register's sales as JSON for a manager.
- **Stock estimate:** snapshot quantity − quantities in not-yet-synced offline sales − this cart. Going over it is allowed with a warning (`stock_warning` on the line) because the server allocates at sync. Stock older than 6 h, or a passed `valid_until` (scheduled price change), shows a stale warning.
- **Never erased:**
  - Logout, lock, grant expiry, revocation and turning offline off all keep the outbox. A locked or blocked till still lists and exports its pending sales.
  - A browser will not be set up for a **different** register while another register's sales are pending. Re-provisioning the **same** register keeps them.

**Storage failures** (tested by simulating them):

| Failure | Behaviour |
|---|---|
| Quota exceeded during save | red *SALE NOT SAVED* panel, cart kept on screen, nothing stored. Retry saves the same cart once |
| Any other IndexedDB error/abort | same, with *could not be saved on this device; use the online POS* |
| IndexedDB blocked (private window, disabled site data) | the shell says the browser is not storing data and offers no checkout |
| Cart write fails | the cart keeps working in memory with a warning. The sale save is independent |
| Eviction risk | `navigator.storage.persist()` is requested. If not granted, the till says the browser may clear data under storage pressure: install the app and sync often |

### Offline sale payload (schema 1)

Produced by `outbox.js` and validated by `App\Services\Pos\Offline\OfflineSalePayload`. This is the record **as charged**.

```
schema, client_uuid, local_ref, device_uuid, device_name, company_uuid, company_name, branch_uuid, branch_name,
grant_uuid, cashier_id, cashier_name, created_at (device ISO), clock_offset_s, catalogue_version, catalogue_generated_at,
currency, prices_include_tax,
lines[]: product_id, product_unit_id, barcode, name, sku, unit_name, factor, quantity, quantity_base, unit_price, price_source,
         product_price_id, tax_class, tax_rate, discount, gross, tax, net, total, stock_warning
totals: subtotal, discount, tax, net, total
payment: payment_method_id, method_name, method_type ('cash'), tendered, change, amount
```

`OfflineSalePayload::fromArray()` does the following:
- checks shape and formats (cash only)
- **recomputes every line, the totals, quantity_base and the cash payment with the server's `CartCalculator`**, so any edit after completion is detected
- exposes `checkoutLines()` / `checkoutPayments()`, exactly the `CheckoutService::checkout()` arguments, with `clientUuid()` as the idempotency key

It never re-prices. A test replays a till-built payload through `CheckoutService` (same totals, same stock movement, retry is a no-op). A payload produced by the real browser till is committed as `tests/Fixtures/offline-sale-payload.json`.

## 7. Phase 3: synchronisation (implemented)

### API (session + device signature + tenant; `throttle:pos-sync` = 30 requests/min per register; 1 MB per request)

`POST /pos/offline/sales`

```json
{ "sales": [ { "sale": { ...schema-1 payload... }, "checksum": "<sha256 the till stored>" } ] }   // 1..25 sales
```

The response has one result per sale, in order:

```json
{ "results": [ {
    "client_uuid": "…", "local_ref": "OFF-8E4D-2-000001",
    "status": "synced | retryable | needs_review | rejected",
    "reasons": [ { "code": "insufficient_stock", "message": "…", "details": { … } } ],
    "submission": "<server submission uuid>",
    "sale": { "id": 12, "uuid": "…", "sale_number": "S-000012", "sold_at": "…", "recorded_at": "…", "total": "5000.00", "receipt_url": "…" },
    "retry_after": 30                // retryable only
    "resolution": "cash_retained"    // when a manager closed it
} ], "server_time": "…" }
```

`POST /pos/offline/sales/status` takes `{ "client_uuids": [...] }` (max 100) and returns the same result shape for this register's sales. This is how manager decisions reach the till.

Both routes are exempt from CSRF only. They still require the Laravel session (the user must be an active member with `pos.access` in the register's branch) **and** an HMAC signature from the register's non-extractable key, which a cross-site page cannot produce. The offline shell is cached without a CSRF token, so it can only sync this way.

### Statuses

| Status | When | Till |
|---|---|---|
| `synced` | posted through `CheckoutService` (or posted earlier: same result) | stores server sale number, recorded time, receipt URL |
| `retryable` | infrastructure failure. Nothing was committed | back-off 5 s → 5 min (with jitter), then resend the same uuid |
| `needs_review` | stored with reasons. A manager decides | *Needs review*, reason shown, record kept |
| `rejected` | tampered/malformed, unknown grant, wrong register/tenant, reused uuid; or closed by a manager | *Not recorded* / *Closed by manager*, record kept |

### Server pipeline (`OfflineSyncService`)

1. **Register binding.** The payload's register, company and branch must equal the **signing** register's. Browser-supplied ids are never trusted. One register can never hand in another's sales.
2. **Idempotency.** `pos_offline_submissions` is `UNIQUE(company_id, client_uuid)` and stores `payload_hash`.
   - Same uuid, same bytes: the stored result is returned (timeouts, retries, other tabs).
   - Same uuid, different bytes: **rejected `uuid_reused`**, and the original is kept.
   - A uuid already used by an online sale is rejected too.
3. **Integrity.** `OfflineSalePayload` re-adds every line with `CartCalculator`. Any edit gives **rejected `tampered`**. A checksum that differs from the till's own record gives `needs_review checksum_mismatch`.
4. **Authority at the sale time.** The sale time is the till's `created_at` plus its recorded clock offset.
   - **Grant:** must be for this cashier and register, and valid at that time. Otherwise `grant_unknown` (reject) or `grant_expired` / `grant_revoked` / `grant_not_yet_valid` (review).
   - **Register history:** the audit events `offline_provisioned`, `offline_reprovisioned`, `offline_disabled` and `revoked` give `device_revoked` for sales made after offline selling was turned off.
   - **Cashier membership at that time:** `cashier_deactivated`, `cashier_branch`, `permissions_changed`.
   - **Discounts** need `sales.discount` in the grant (`discount_not_permitted`).
   - **Clock** more than 5 min in the future: `clock_future`.
5. **Catalogue at the sale time.**
   - Product or unit gone: `product_missing`. Not sellable: `product_inactive`.
   - Unit maths: `invalid_unit_conversion`.
   - **Price as of the sale time** (`PriceService::resolve(..., $at)`) must equal what was charged: `price_changed` with charged/server details. Tax rate likewise: `tax_changed`.
   - A price that changed **after** the sale is therefore not a conflict.
6. **Posting.** In one DB transaction that holds the submission row lock (`SELECT … FOR UPDATE`; concurrent requests wait, then return the stored result), `CheckoutService::checkout(..., offline: OfflineReplay)` runs as a savepoint:
   - It uses the same FEFO allocation, no-negative-stock rule, WAC/COGS, `StockLedger`, payments and audit.
   - `sold_at` is the till time; `offline_local_ref` is stored on the sale.
   - The posted subtotal, discount, tax, total and change **must equal what was charged**, or the savepoint rolls back and the sale goes to review as `amount_mismatch`. Short stock gives `insufficient_stock`.
   - Cashier authority comes from the verified grant, so the uploading user may be a different cashier on that register. The sale keeps the original cashier and register.
7. **Retryable.** Any other exception rolls back the whole transaction (no submission, no sale) and answers `retryable`.

Every step is a document event on the submission: `received`, `synced` / `needs_review` / `rejected`, `retried`, `retried_posted`, `posted_as_charged`, `closed_refunded`, `closed_cash_retained`.

The submission stores the payload as **exact JSON text** (`App\Casts\ExactJson`). A MySQL JSON column would re-order keys, so it could no longer be re-hashed; `payloadIntact()` re-hashes it.

### Turning offline off / revoking

Turning offline selling off keeps the register key. It is then valid **only for sales sync**: the catalogue, new grants and selling all refuse it. Sales made before the switch-off still post; later ones go to review. Re-provisioning rotates the key, so the old browser cannot sync. Its sales come in through **Import** on the review page, and always need a decision.

### Client engine (`resources/js/pos/offline/sync.js`)

- **One loop per register across tabs:** the Web Locks API, falling back to an IndexedDB lease.
- **Batches:** sequential batches of up to 10. Attempts and in-flight state are written before sending, so a restart resumes and simply resends (idempotent).
- **Acknowledgement:** `synced` is stored only when the result has the same `client_uuid`, a sale number and the same total. A 200 alone is never enough.
- **Never deleted:** the payload is never modified and records are never deleted.
- **Triggers:**
  - page load (online POS and offline shell)
  - connection back
  - right after an offline sale when online
  - a 15–20 s timer for due retries
  - **Retry sync**

  Background Sync is not used.
- **Signed out:** the till says *Sign in on the online POS to send the pending sales*. Sales stay pending.
- **Stock estimate:** a synced sale is only subtracted until a newer catalogue snapshot already contains it. Sales closed as *refunded* are not subtracted.

### Receipts after sync

| Record | Offline reprint says |
|---|---|
| pending | **PENDING SYNC — Not yet recorded on server** |
| synced | **RECORDED ON SERVER as S-000123**, plus "Copy of offline receipt OFF-…", with the official receipt link |
| needs review | **NOT YET RECORDED — awaiting manager review** |
| rejected / closed | **NOT RECORDED ON SERVER** |

The official server receipt prints *Offline ref OFF-…* and "Sold offline, recorded <time>". One sale gets one sale number, whatever the number of retries.

Local references are `OFF-<last 4 of register>-<set-up no.>-<sequence>`. The set-up number comes from the server at provisioning, so a register set up again on another browser never repeats an old reference.

### Manager review (`/sales/offline-review`, permission `sales.void`, branch-scoped)

The page shows:
- offline ref, cashier, register, till time, server receipt time and attempts
- lines with charged price (and the server price for price conflicts), totals, cash and change
- current stock at the register's selling location
- reasons, record integrity and the full history

Actions (locked, audited, never changing what was charged):

- **Check again and record:** re-runs every check, e.g. after stock was counted or received.
- **Approve and record as charged:**
  - for authority, clock, price/tax, inactive-product and checksum findings
  - posts at the prices and tax the customer paid (`price_source = offline_charged`)
  - needs notes; price or tax differences also need `products.prices.manage`
  - **never bypasses stock:** short stock still blocks
- **Close without recording a sale:** the deliberate reconciliation for cash already taken. The manager chooses *refunded* (money and goods back) or *cash kept: hand in as unposted offline cash*, writes notes and **types the receipt total** to confirm. No sale or stock movement is created. The record and decision stay.
- **Import an exported file:** for tills that cannot sync themselves. Imported sales always enter the queue.

The review permission reuses the existing `sales.void` (Owner, Branch Manager, Supervisor). No new permission row was needed, so the roles seeder did not have to run.

### Known limits

- **First price of a product.** `products.selling_price` holds a product's price until its first recorded price change, and that change overwrites it. An offline sale made before a product's **first** price change cannot be proven, so it goes to `price_changed` review instead of posting.
- **COGS** is the server's weighted-average cost when the sale is **posted**, not at the till time, as for any late posting.
- **Revocation is only learnt online.** A stolen or revoked till can keep selling offline until its grant expires. Those sales are flagged for review when they arrive; they are never silently posted.
- **Same browser profile.** Anyone with the till's OS account and browser profile can read IndexedDB (see §3).
- **Sync needs the cashier's online session.** A till that stays signed out keeps its sales pending, and they can be exported.

## 8. Overselling limits of disconnected tills

A disconnected till cannot reserve stock. Two offline tills, or one offline till plus the online POS, can sell the same last units. The snapshot quantity is only a hint.

At sync, the server allocates real stock in arrival order. A sale that would go negative becomes **needs review** (the goods have physically left). The manager then:
- records the missing stock (count or adjustment) and posts the sale, or
- investigates.

Shops with frequent offline periods should keep the selling location well stocked and sync promptly when back online.

Phase 3 note on stock estimates: once sales sync, a new snapshot already includes them. The till must stop subtracting a synced sale only for snapshots generated **after** its acknowledgement time.

## 9. Phases

1. **Foundation (done):** PWA, service worker, IndexedDB partitions, device provisioning and signing, offline grants, catalogue snapshot, status indicator, last sync, offline shell with barcode and name lookup.
2. **Offline cash checkout (done):** see §6.
3. **Secure synchronisation + manager review (done):** see §7.
4. **Offline PIN unlock + sync management (done):** see §10.
5. **Test matrix:** desktop and mobile browsers, interruption, duplicates, multi-till conflicts.

## 10. Phase 4: offline PIN unlock and sync management (implemented)

### Why a PIN, and what it can and cannot protect

Before Phase 4, a locked till needed an online sign-in. Phase 4 lets a cashier who prepared it **online** unlock the till **offline**.

Threat model: the till is a shared device. The realistic attacker is another person at the counter who tries to sell as a colleague. A stronger attacker controls the browser profile or the disk.

**Honest limit:** any check that works with no network can be repeated by someone who copies the device's storage. Only hardware-bound keys (TPM or secure enclave through WebAuthn PRF) would stop that, and support for those on our target tills (cheap Android tablets, older Windows PCs) is inconsistent. They are therefore **not used yet**, and are the recommended next step where devices support them.

The design below makes guessing through the screen impractical and offline cracking slow. It also makes every offline sale **attributable and re-checked by the server**: a cracked PIN can only produce cash sales recorded under that cashier on that till, all flagged by the same sync rules.

### Setting a PIN (online only)

1. **Where and who:** on the online POS, on a provisioned register, the **signed-in** cashier chooses *Set up offline PIN*.
2. **Password check:** they re-enter their **account password**. The server checks it (`Hash::check`), allows 5 wrong tries per 10 minutes per cashier and register, and forgets it.
3. **Pepper:** the server records `pos_offline_credentials` (cashier, register, branch, KDF) and returns a one-time random **256-bit pepper**, which it does **not** keep. A database leak therefore reveals nothing.
4. **On the till:**
   - The PIN is checked against the policy. It never leaves the till.
   - The till stores `verifier = HMAC-SHA256(pepper, PBKDF2-SHA256(PIN, 16-byte random salt, 600 000 iterations))`.
   - The pepper is imported as a **non-extractable** WebCrypto key: page scripts can use it, not read it.
   - The Laravel password and the PIN are never stored.
5. **PIN policy:** 6–12 digits that are not repeated or sequential (`123456`, `111111`, `121212`…), or a passphrase of 8–64 characters. **4-digit PINs are refused.**
6. **Replacing:** a new PIN replaces the old credential, which is revoked.

### Unlocking offline

A locked till lists the cashiers who hold a PIN there.

- **Requirements:** unlock needs all of:
  - a **valid unexpired grant** for that cashier (the existing 12 h `POS_OFFLINE_GRANT_HOURS`; expired means online sign-in)
  - a register not blocked
  - a device clock that has not gone back more than 5 minutes past the latest time the till has seen (grant expiry relies on the clock)
  - the right PIN
- **Lockouts** (persistent, shared by tabs through an IndexedDB transaction):
  - 3 free tries, then waits of 30 s, 1 min, 5 min, 15 min, 30 min and 60 min
  - the **10th** consecutive failure **disables** the PIN and wipes its verifier, until it is set again online
- **Audit:** each unlock, failure, lockout and disable is logged and uploaded when online (`pos_offline_unlock_events`, idempotent per event).
- **Scope:** an unlocked till can only sell cash offline, list its sales and sync. It never signs the cashier into the server.
- **Revocation:** the unlock screen says it plainly: *while offline this till cannot check whether a cashier's access was withdrawn.*

Each offline sale records `auth: {method: pin|online, credential_uuid}`. At sync the server flags:
- `pin_unknown`: a credential not issued to this cashier on this register
- `pin_revoked`: sold after the PIN was withdrawn

### Fail closed

Whenever the till is online (page load, reconnect, every sync), it fetches `GET /pos/offline/access` and **drops** every credential and grant the server no longer lists. The server lists a credential only when:
- the register can sell offline
- the PIN has not been revoked
- the cashier is still an active member with `pos.access` and `sales.create` in the branch

Credentials are revoked by: a manager's *Reset offline PINs* (POS devices page), re-provisioning, turning offline off, revoking the register, the cashier removing it, or a new PIN replacing it. Demotion or deactivation drops them at the next check. Re-provisioning also clears them locally.

**Pending sales are never touched** by lock, logout, PIN reset, re-provisioning or revocation.

Logout keeps a cashier's grant **only** if they hold a PIN on this till, so they can unlock offline later. Without a PIN, logout ends offline access as before.

### Sync management (offline shell → *Sync* tab)

The tab shows:
- the connectivity state
- pending count and **value**, synced, needs-review and not-recorded counts
- the last **successful** sync (only when the server answered and nothing failed) and the last attempt
- **Retry sync**, guarded against rapid clicks; other tabs are held off by the per-register sync lock

It also lists **what to do** for each problem:
- signed out: sign in online
- network: it retries automatically
- register refused: ask a manager and export
- wrong branch: switch branch
- review: wait for the manager
- not recorded: show the receipt

Completed sales cannot be edited or deleted. All text is in English and Swahili.

### API additions

| Route | Auth | Purpose |
|---|---|---|
| `POST /pos/offline/pin` | session + signed register + CSRF | account password → credential + one-time pepper |
| `DELETE /pos/offline/pin` | session + signed register + CSRF | cashier removes their PIN |
| `GET /pos/offline/access` | session + signed register (sync mode) | credentials and grants still valid (fail-closed list) |
| `POST /pos/offline/unlock-events` | session + signed register (sync mode) | unlock audit, ≤ 200 per call, idempotent |

## 11. Phase 5: production hardening (implemented)

- **Transport:**
  - Signed device requests now also carry `X-Pos-Nonce` (16–64 random characters, inside the signature). The server accepts each nonce once within the signature window (shared cache), so a captured request cannot be replayed: `409 replayed`.
  - Browser **Fetch Metadata / Origin** must say same-origin: `403 cross_origin` otherwise.
  - CSRF stays enforced everywhere except the signed sync/report endpoints, which require the session **and** the signature.
- **Production switch** (`config/pos.php`):
  - `POS_OFFLINE_ENABLED` is **off by default when `APP_ENV=production`**. `POS_OFFLINE_COMPANIES` limits it to listed companies (pilot).
  - When off, no set-up, grant, PIN or catalogue is issued, but **sync, status, the access list and unlock reports keep working**, so switching off never strands sales.
- **Durability:** completed sales and their sync state are written with IndexedDB `durability: 'strict'`. The browser default may lose the last commits on power loss.
- **Till reports:** each online contact reports pending count, value, review count and oldest pending time (`pos_devices.offline_*`). They are shown on the POS devices page, flagged when older than a day, and are evidence if a till's storage is lost.
- **Catalogue at scale:**
  - Served in **pages of 2 000 products** (id cursor, one pinned price instant per download), so server memory stays flat. One response for 10 000 products needed 188 MB and failed under a 128 MB worker.
  - The *catalogue version* excludes stock. A stock-only change is fetched from `GET /pos/offline/stock` (pages of 5 000) and patched in place.
  - New indexes support paging and the version check.
- **Reconnect:** a reconnect or page load sends every pending sale immediately (ignoring per-sale back-off), in till order. The timer still respects back-off.
- **Errors:** `forbidden` (403 without a code, e.g. a deactivated cashier still signed in) tells the till that another person must sign in.
- **Accounting policy, COGS:**
  - An offline sale is costed at the branch's **weighted-average cost when it is posted** to the ledger (the moment the stock leaves the books). The till cannot know the average at the sale moment, and the ledger keeps no historical average.
  - The sale **date** stays the till's time. Sales reports and the dashboard say how many sales in the period were recorded later this way.
  - Tested in `OfflineProductionReadinessTest::test_cogs_policy…`.
- **Cash reconciliation:** the review page totals *closed, cash kept* offline sales (cash taken, no sale recorded) for reconciliation with the cash office.

## 12. Browser support

Requires a secure context (HTTPS, or localhost), IndexedDB, WebCrypto and service workers:
- Chrome or Edge 90+, Firefox 100+, Safari 15.4+ (iOS installs from *Add to Home Screen*).
- Lab results (Chrome, Edge and Firefox on Linux) and the NOT TESTED platforms (Windows, Android, installed PWA, real printers) are in `offline-pos-readiness.md`.
