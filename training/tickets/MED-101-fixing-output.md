# MED-101 — Fixing Output

**Ticket**: [MED-101_bug_patient_search_tenant_leak.md](MED-101_bug_patient_search_tenant_leak.md)
**File changed**: `classes/PatientManager.php` → `searchPatients()` only
**Scope**: Minimal bug fix. No new features, no refactor, no PHP 8 migration work. The code was **not executed**; verification steps are listed below for the developer to run.

---

## 1. Request Trace

```
public/patients.php
  $tenant_id = current_tenant_id();              // from $_SESSION
  $keyword   = $_GET['q'];  $status = $_GET['status'];
  $manager->searchPatients($keyword, $status)
        │
        ▼
classes/PatientManager.php :: searchPatients()   ← both bugs are here
        │  builds raw SQL string
        ▼
config/db.php :: db_query() → mysql_query()
```

Evidence: `logs/app.log` line 4:
`Search query returned 2 rows for tenant_id=1 keyword="Chua" (expected 1; tenant_id=2 row leaked)`

---

## 2. Bug 1 — Cross-tenant leak (SQL operator precedence)

### Root cause
SQL `AND` binds tighter than `OR`. The generated WHERE clause:

```sql
WHERE tenant_id = 1 AND first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua'
```

is evaluated by MySQL as:

```sql
WHERE (tenant_id = 1 AND first_name LIKE '%Chua%')
   OR last_name LIKE '%Chua%'          -- no tenant check!
   OR mrn = 'Chua'                     -- no tenant check!
```

so `MRN-2001 Liam Chua (tenant_id = 2)` matches on `last_name` and leaks.

### Fix
```diff
-            // INTENTIONAL BUG: Missing parentheses around OR conditions -> cross-tenant leak!
-            $sql .= " AND first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "'";
+            // MED-101 FIX: OR conditions grouped in parentheses so tenant_id scoping applies to every match.
+            $sql .= " AND (first_name LIKE '%" . $safe . "%' OR last_name LIKE '%" . $safe . "%' OR mrn = '" . $safe . "')";
```

Resulting SQL:
```sql
WHERE tenant_id = 1 AND (first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua')
```

---

## 3. Bug 2 — `status=pending` ignored (loose comparison)

### Root cause
```php
if ($status != '' && $status != 0) {
```
`$status != 0` compares a string to an integer:

| `$status`   | PHP 5.6 `$status != 0` | PHP 8.x `$status != 0` |
|-------------|------------------------|------------------------|
| `'pending'` | **false** (`'pending'` → `0`) | true |
| `'active'`  | **false**              | true |
| `'0'`       | false                  | false |
| `''` / null | false                  | true (but `!= ''` already false) |

On PHP 5.6, any non-numeric status string loosely equals `0`, so the status filter was **never applied** — `?status=pending` returned all statuses (the reported bug). On PHP 8 the behaviour silently differs, which violates the "identical on 5.6 and 8.3" criterion.

### Fix
```diff
-        // INTENTIONAL PHP 8.0 COMPARISON TRAP:
-        // ...
-        if ($status != '' && $status != 0) {
+        // MED-101 FIX: Strict string comparison instead of loose ($status != 0).
+        // Legacy callers pass '' or '0' (or null when ?status is absent) meaning "all statuses".
+        // Casting to string and comparing strictly behaves identically on PHP 5.6 and PHP 8.x.
+        if ((string)$status !== '' && (string)$status !== '0') {
```

Why `(string)` cast: `patients.php` passes `$_GET['status']`, which is `null` when the parameter is missing. `(string)null === ''`, so a missing parameter still means "all statuses" (a bare `$status !== ''` would have added `AND status = ''` and returned zero rows). An integer `0` from a legacy caller also becomes `'0'`.

| `$status`   | Filter applied? (5.6 and 8.x) |
|-------------|-------------------------------|
| `'pending'` | yes → `AND status = 'pending'` |
| `'active'`  | yes |
| `''`        | no (all statuses) |
| `'0'` / `0` | no (all statuses) |
| `null`      | no (all statuses) |

---

## 4. What was deliberately NOT changed

Per the instruction "just fix the bug", these known issues were left as-is (tracked by other training modules):

- `public/patients.php` undefined-index reads of `$_GET['q']` / `$_GET['status']` (PHP 8 warnings) — the fix above already tolerates the resulting `null`.
- PHP 4-style constructor, `var` property, dynamic `$this->last_query`, `each()` loop — PHP 8 migration items.
- `mysql_*` extension in `config/db.php`, string-built SQL (no prepared statements).
- PII logging in `createPatient()`.

---

## 5. Acceptance Criteria — Verification for the developer (not run)

| Criterion | How to verify | Expected |
|-----------|---------------|----------|
| Search `"Chua"` as tenant 1 returns only `MRN-1001` | Log in as `admin_sunrise`, open `patients.php?q=Chua` | 1 row: `MRN-1001` Daniel Chua |
| `status=pending` as tenant 1 returns only `MRN-1003` | `patients.php?status=pending` | 1 row: `MRN-1003` Raymond Koh |
| `status=''` / `status=0` returns all tenant-1 statuses | `patients.php?status=` and `patients.php?status=0` | All tenant-1 patients, no tenant-2 rows |
| Identical on PHP 5.6 and 8.3 | Run the above on both runtimes | Same results |
| Automated regression tests | **Not added** (no test harness exists in `training/` and the task was limited to the bug fix) | Still open — suggested cases below |

Direct SQL check of the generated query (MySQL 5.7):
```sql
SELECT mrn, tenant_id FROM patients
WHERE tenant_id = 1 AND (first_name LIKE '%Chua%' OR last_name LIKE '%Chua%' OR mrn = 'Chua');
-- expect: MRN-1001 | 1
```

Suggested regression test cases (for a follow-up):
1. tenant 1, keyword `Chua` → only rows with `tenant_id = 1`, count 1.
2. tenant 2, keyword `Chua` → only `MRN-2001`.
3. tenant 1, keyword = an MRN from tenant 2 (`MRN-2001`) → 0 rows.
4. tenant 1, status `pending` → only `MRN-1003`.
5. tenant 1, status `''`, `'0'`, `0`, `null` → same full tenant-1 result set.
