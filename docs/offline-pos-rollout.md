# Offline POS: controlled pilot rollout

Read with `offline-pos-design.md` (how it works) and `offline-pos-readiness.md` (what was tested and the GO/NO-GO).

**Scope of the pilot:** one supermarket (one company) and **one** registered till, offline selling switched on only for that company.

**Not done automatically:** nothing here is executed by deploying. Every step is an explicit operator action.

---

## 0. Before the pilot: gates that must be green

| Gate | How |
|---|---|
| Physical-device checks from the readiness matrix done and signed off | Windows Chrome or Edge on the real till PC; Android Chrome + installed PWA if a tablet is used; the real thermal printer (58/80 mm); a real power cut and OS restart (§5 scenarios 8–9). Record results in the pilot log |
| HTTPS in front of the app | Already via Traefik. The offline features need a secure context |
| Shared cache store | `CACHE_STORE=database` (or redis). **Not** `array`: the signature-replay nonces must be shared by all PHP workers |
| Backups verified | §1: a backup taken **and restored** into a scratch database |
| Owner/manager trained | §4 (manager part) |

## 1. Database backup and restoration

Take a backup immediately before migrating (production values from the server's `.env`):

```bash
TS=$(date +%Y%m%d-%H%M)
mysqldump --single-transaction --routines --triggers --no-tablespaces \
  -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USERNAME" -p "$DB_DATABASE" | gzip > /backups/shoppilot-$TS.sql.gz
sha256sum /backups/shoppilot-$TS.sql.gz > /backups/shoppilot-$TS.sql.gz.sha256
# copy off the server, e.g.: rsync -a /backups/ backup-host:/shoppilot/
```

Prove the backup restores, into a **scratch** database and never the live one:

```bash
mysql -u root -p -e "CREATE DATABASE shoppilot_restore_check"
gunzip -c /backups/shoppilot-$TS.sql.gz | mysql -u root -p shoppilot_restore_check
mysql -u root -p -e "SELECT COUNT(*) FROM shoppilot_restore_check.sales; SELECT COUNT(*) FROM shoppilot_restore_check.stock_movements;"
mysql -u root -p -e "DROP DATABASE shoppilot_restore_check"
```

A full restore of production is a last resort. It loses every sale made after the backup, so prefer the rollback in §7.

## 2. Migration review

All offline-POS migrations are **additive**. They create tables, add nullable columns or add indexes, and none of them changes or deletes existing rows.

| Migration | Change | Rows touched |
|---|---|---|
| `2026_11_28_000100_add_offline_pos_foundation` | `pos_devices` + 4 offline columns; new `pos_offline_grants` | none |
| `2026_11_29_000100_create_pos_offline_submissions` | new `pos_offline_submissions`; `sales.offline_local_ref` (nullable) | none |
| `2026_11_30_000100_create_pos_offline_credentials` | new `pos_offline_credentials`, `pos_offline_unlock_events` | none |
| `2026_12_01_000100_add_offline_pending_report_to_pos_devices` | `pos_devices` + 5 nullable report columns | none |
| `2026_12_01_000200_add_offline_catalogue_indexes` | 5 secondary indexes (products, product_units, product_barcodes, product_prices) | none. MySQL 8 builds them online. On very large tables run it off-peak |

Each has a tested `down()`. The index migration's `down()` restores a plain `company_id` index first, because MySQL may have attached the new index to the existing foreign key.

**Never** roll back `create_pos_offline_submissions` once real offline sales exist: that table is the audit record of every till upload.

## 3. Deployment (manual)

```bash
# on the server, in the app directory
php artisan down --retry=60
git pull                                  # the reviewed release tag
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan migrate --force               # additive only, see §2
php artisan optimize:clear && php artisan optimize
php artisan up
```

Environment (`.env`). Offline selling stays **OFF** in production unless switched on:

```dotenv
POS_OFFLINE_ENABLED=true
POS_OFFLINE_COMPANIES=<uuid of the pilot company>     # comma-separated; empty = every company
POS_OFFLINE_GRANT_HOURS=12                            # unchanged default
CACHE_STORE=database                                  # or redis; must be shared by all workers
```

Then run `php artisan config:cache`.

- Leaving `POS_OFFLINE_ENABLED` unset in production means off.
- Existing registers are **not** enabled by deploying: each must be set up on purpose (§4).

## 4. Register provisioning and training

**Manager** (`pos_devices.manage`), on the till's browser:

1. Company → POS devices: check the register exists for the right branch, and its receipt width and selling location.
2. Open the POS on the till, choose the register, then **Enable offline selling on this register**. Wait for *Ready for offline* (catalogue downloaded).
3. Use a dedicated OS user or browser profile for the till. No personal browsing on it.
4. Chrome or Edge: install the POS as an app (address-bar install icon). It keeps the browser's offline storage from being cleared under storage pressure on most systems. Install it only from this site.
5. Show the cashier §4b. Log out.

**Cashier** (with the manager present the first time):

- Sign in online, open the POS on the till, then **Set up offline PIN**: account password plus a 6–12 digit PIN that is not repeated or sequential (or an 8+ character passphrase). Never share it.
- **Status pill:** *Online / Offline / Syncing / Sync failed*.
- **Two kinds of receipt:**
  - Offline: says **PENDING SYNC — Not yet recorded on server** with an `OFF-…` reference.
  - Synced: **RECORDED ON SERVER as S-…**. The official receipt is available afterwards.
- **Offline:** unlock with your PIN, cash only (no card, mobile money, credit, refunds or voids), and lock the till when leaving it.
- **Back online:** sign in on the online POS. Sales send themselves. Check the **Sync** tab and follow *What to do*.
- **Never clear browser data** on the till. If a till has to be wiped or replaced: **Pending sales → Export (file)** first, and give the file to the manager.

**Manager after the pilot day:**

- Sales → *Offline sales review*: decide every item. Approving requires notes. Closing requires the cash outcome and the typed total.
- *Closed: cash kept* total versus the cash handed in.
- Company → POS devices: *offline sales waiting on this till* must be 0 at close of day.

## 5. Offline test scenarios for the pilot day (run with the manager, record results)

1. Online sale, then pull the network cable. The pill shows *Offline*.
2. Reload the till: the cached POS opens, locked. Unlock with the PIN.
3. Scan 3 different products (one by barcode on a packaging unit), take cash and give change. Print the receipt: it shows PENDING SYNC.
4. Lock, then unlock. A wrong PIN three times, then the right PIN.
5. Close the browser completely and reopen it (still offline). The sales are still listed under *Pending sales*.
6. Reconnect and sign in. Within about a minute every sale shows *Synced* with an `S-…` number. Print one official receipt.
7. Sell more of one item offline than is on the shelf. At sync it shows *Needs review*. The manager resolves it and the decision appears on the till.
8. **Power cut** (unplug the till PC while offline, right after a sale). Restart and check the sale is there. This is not testable in the lab.
9. **OS restart** while offline sales are pending. They are still there after the restart.
10. Day end: Company → POS devices shows 0 waiting, and the review queue is empty or decided.

## 6. Monitoring and logs

- **Daily (manager):** POS devices page: *offline sales waiting on this till … reported …* (amber when older than a day). Offline sales review: open items, and *closed: cash kept* totals.
- **Server log** (`storage/logs/laravel.log`):
  - `Offline sale sync failed (retryable)`: a database or infrastructure failure. The till retries; investigate if it repeats.
  - 4xx with codes such as `signature_invalid`, `replayed`, `cross_origin`, `device_revoked` or `offline_off` show up in the access log, with the till's register uuid in `X-Pos-Device`.
- **SQL checks (read-only):**

```sql
-- stuck or problematic offline sales per register
SELECT d.name, s.status, COUNT(*), SUM(s.total) FROM pos_offline_submissions s JOIN pos_devices d ON d.id = s.pos_device_id
 WHERE s.company_id = ? GROUP BY d.name, s.status;
-- what tills last reported holding
SELECT name, offline_pending_count, offline_pending_value, offline_oldest_pending_at, offline_reported_at FROM pos_devices WHERE company_id = ?;
-- unlock failures (possible PIN guessing)
SELECT d.name, e.type, COUNT(*) FROM pos_offline_unlock_events e JOIN pos_devices d ON d.id = e.pos_device_id
 WHERE e.company_id = ? AND e.occurred_at > NOW() - INTERVAL 1 DAY GROUP BY d.name, e.type;
-- ledger check: balances = movements (must return 0 rows)
SELECT b.location_id, b.product_id FROM (SELECT location_id, product_id, SUM(quantity) q FROM stock_balances GROUP BY 1, 2) b
 LEFT JOIN (SELECT location_id, product_id, SUM(quantity) q FROM stock_movements GROUP BY 1, 2) m USING (location_id, product_id)
 WHERE ABS(b.q - COALESCE(m.q, 0)) > 0.00001;
```

## 7. Rollback (pending sales are never stranded)

1. **Switch offline off:** set `POS_OFFLINE_ENABLED=false` (or remove the company from `POS_OFFLINE_COMPANIES`), then run `php artisan config:cache`.
   - No new set-ups, grants, PINs or catalogues are issued. Tills drop their PINs and grants at their next online contact.
   - **Sync, status, the access list and unlock reports stay open,** so sales already on tills still reach the books.
2. **Drain:** every till goes online, someone signs in, and the till shows 0 pending. Confirm on POS devices (*0 offline sales waiting*), and decide every item in the review queue.
   - A till that cannot reach the server: **Export (file)**, then *Offline sales review → Import*.
3. **Only then**, if the code must go back: deploy the previous release.
   - Keep the tables (no `migrate:rollback` of `pos_offline_submissions` once it holds real data).
   - The other offline migrations can stay in place harmlessly with the older code.
4. A full database restore (§1) loses all sales after the backup. Use it only for a catastrophic failure, and re-enter paper/offline receipts afterwards.

## 8. Criteria for more tills

Increase one step at a time: 1 till, then 2 tills in the same shop, then all tills in the shop, then a second shop.

Each step needs **2 weeks** (including at least one real outage or planned disconnection drill) with all of:

- every offline sale reached the server: no till ever showed a pending count older than 24 h without a known reason
- zero duplicate sales or payments (`SELECT client_uuid, COUNT(*) FROM sales GROUP BY 1 HAVING COUNT(*) > 1` returns nothing)
- the ledger check (§6) returns 0 rows every day
- the review queue was decided within 1 working day; *cash kept* totals match the cash office
- no data loss reported by cashiers (paper receipts versus recorded sales)
- unlock-failure counts are normal (no sign of PIN guessing)
- the physical-device matrix for any **new** device type is green before that device joins
