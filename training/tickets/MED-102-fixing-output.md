# MED-102 — Fixing Output

**Ticket**: [MED-102_change_request_appointment_reminder.md](MED-102_change_request_appointment_reminder.md)
**File changed**: `public/appointments.php` only
**Scope**: Only what the change request asks for: (1) summary bar, (2) follow-up quick filter, (3) tenant check on `patient_id` / `doctor_id` when scheduling. No refactor, no PDO migration, no PHP 8 migration work. The code was **not executed**. The verification steps below are for the developer to run.

---

## 1. Pre-change analysis

### 1.1 Request trace

```
GET  /appointments.php[?status=..][&visit_type=follow_up]
POST /appointments.php  (action=schedule)
  require_login()                      includes/auth.php
  $tenant_id = current_tenant_id()     (int)$_SESSION['tenant_id']
        │
        ├─ POST: build INSERT from $_POST → db_query()      ← no tenant check on patient/doctor (QA finding)
        ├─ GET : SELECT appointments JOIN patients JOIN users WHERE a.tenant_id = $tenant_id
        ▼
config/db.php :: db_query() → mysql_query()   (legacy mysql_* wrapper)
```

### 1.2 Data facts from `database/schema_legacy_tables.sql`

| Column | Definition | Relevance |
|---|---|---|
| `appointments.status` | `VARCHAR(20)`, comment: `scheduled, completed, cancelled, no_show` | Not an ENUM. Any string can be stored, so the summary matches exactly on `'scheduled'`. |
| `appointments.visit_type` | `ENUM('consultation','follow_up','lab_review','vaccination')` | `follow_up` is a valid value. |
| `appointments.consultation_fee` | `DECIMAL(10,2) NOT NULL DEFAULT 0.00` | `SUM()` returns `NULL` when no rows match, so the query uses `COALESCE`. |
| `fk_appt_patient` → `patients(id)`, `fk_appt_doctor` → `users(id)` | FKs check that the row **exists**, not that it belongs to the **same tenant** | This is why the QA finding is real: the database accepts a patient or doctor from another clinic. |
| `users.role` | `ENUM('admin','doctor','receptionist')` | `doctor_id` could point to a receptionist or admin (see Q4). |
| Index `idx_appt_tenant_date (tenant_id, appointment_date)` | | The summary query filters on `tenant_id`, so it can use this index. |

### 1.3 Evidence from `logs/app.log`

No log line relates directly to appointments. Line 4 (`tenant_id=2 row leaked`, MED-101) shows that tenant scoping mistakes have already reached production. That supports treating the QA audit finding as a real defect, not just a theoretical one.

### 1.4 Compliance boundaries (`docs/architecture.md`)

- **Multi-tenant isolation**: every query on `patients` and `appointments` must be scoped to the authenticated `tenant_id`. All three new queries include `tenant_id = $tenant_id`, and `$tenant_id` comes from the session (`(int)` cast), never from the request.
- **PII**: the new code logs nothing and shows no new PII. The rejection message does not echo the submitted IDs or say whether the record exists in another clinic.

---

## 2. Missing requirements / ambiguities found

| # | Gap | Assumption made in this change |
|---|---|---|
| R1 | The ticket says "projected fees for **scheduled** appointments". It does not say whether past-dated rows still marked `scheduled` (never closed out) should count. | Counts every row with `status = 'scheduled'`, whatever its date. |
| R2 | It does not say whether the summary should follow the active filters (`status`, `visit_type`). | The summary always shows clinic-wide scheduled totals. It ignores the list filters. |
| R3 | It does not say whether the follow-up filter should combine with the existing `?status=` filter. | Both filters work together in SQL if both are in the URL. The "Follow-ups only" link itself does not keep `status`. |
| R4 | No error message or UX is specified for a rejected cross-tenant schedule. | A generic notice is shown, and the appointment is not inserted. |
| R5 | No audit-log requirement is given for rejected attempts. | Nothing is written to `audit_logs`. |
| R6 | No requirement covers inactive patients or doctors (`patients.status`, `users.is_active`). | Not checked. Only tenant ownership is validated, as the ticket asks. |

---

## 3. Clarification questions

### For Operations (Sunrise Family Clinic)
1. **Fee summary scope**: should `cancelled` and `no_show` appointments be left out of projected fees? *(The current change counts only `status = 'scheduled'`, so they are already left out. Please confirm.)*
2. Should past-dated appointments still marked `scheduled` count toward "projected" fees, or only today and future dates?
3. **Visibility**: should doctors see only their own appointments, or all clinic appointments? *(Not implemented. The list is still clinic-wide, as before.)*
4. Should the summary bar change when the follow-up filter is on (for example, "scheduled follow-ups: N / $X")?
5. Is "projected fees" the gross `consultation_fee`, or should it account for discounts, insurance, or tax (see `calculate_invoice_total`, MED-103)?

### For QA
6. Must `doctor_id` refer to a user with `role = 'doctor'`, or is any same-tenant user acceptable? *(Only the tenant is checked now.)*
7. Should inactive patients (`status != 'active'`) or deactivated users (`is_active = 0`) be rejected?
8. Should rejected cross-tenant attempts be written to `audit_logs` as a security event?
9. Should rejected requests return an HTTP status (for example, 403 or 422), or is the in-page notice enough?

### For Engineering
10. **PDO vs `db.php`**: this change stays on the existing `db.php` wrapper. A partial PDO connection in a single page would create a second DB connection and a mixed pattern before the migration plan exists. Please confirm this is acceptable until the PDO migration ticket.

---

## 4. Changes made

### 4.1 Cross-tenant validation on `POST action=schedule`

```diff
-    // Note: Missing check that $patient_id and $doctor_id belong to $tenant_id!
-    $sql = "INSERT INTO appointments " ...
-    if (db_query($sql)) { ... }
+    // MED-102: Verify the submitted patient_id and doctor_id belong to the logged-in tenant.
+    $patient_ok = db_fetch_all(db_query(
+        "SELECT id FROM patients WHERE id = $patient_id AND tenant_id = $tenant_id LIMIT 1"
+    ));
+    $doctor_ok = db_fetch_all(db_query(
+        "SELECT id FROM users WHERE id = $doctor_id AND tenant_id = $tenant_id LIMIT 1"
+    ));
+
+    if (count($patient_ok) != 1 || count($doctor_ok) != 1) {
+        $notice = 'Could not schedule appointment: patient or doctor not found for this clinic.';
+    } else {
+        $sql = "INSERT INTO appointments " ...   // unchanged INSERT
+        if (db_query($sql)) { ... }             // unchanged
+    }
```

- `$patient_id` and `$doctor_id` were already cast with `(int)`, so they cannot be used for SQL injection in these queries.
- The notice is the same whether the ID is missing or belongs to another tenant, so it does not reveal which IDs exist in other clinics.
- Known limitation (not addressed, not requested): there is a check-then-insert race window. It is harmless in practice because patients and users are never moved between tenants.

### 4.2 Summary bar (count + projected fees)

```php
$summary_rows = db_fetch_all(db_query(
    "SELECT COUNT(*) AS total_scheduled, COALESCE(SUM(consultation_fee), 0) AS projected_fees "
    . "FROM appointments "
    . "WHERE tenant_id = $tenant_id AND status = 'scheduled'"
));
```

Rendered above the table (the numbers here are only an example):
```
Scheduled appointments: 4 | Projected consultation fees: $260.00 | Filter: All visit types | Follow-ups only
```

- `COALESCE(..., 0)` keeps the value a number when there are no scheduled rows.
- The output uses `(int)` and `number_format((float) ...)` casts. This avoids passing `null` or a string to `number_format()`, which is deprecated in PHP 8.1+.

### 4.3 Follow-up quick filter

```php
$filter_visit_type = (isset($_GET['visit_type']) && $_GET['visit_type'] === 'follow_up') ? 'follow_up' : '';
...
if ($filter_visit_type != '') {
    $sql .= " AND a.visit_type = '$filter_visit_type'";
}
```

- The filter only accepts the literal `'follow_up'`, so no user input reaches the SQL string.
- It is driven by links: `appointments.php?visit_type=follow_up` and `appointments.php`.

### 4.4 Deliberately NOT changed

- `$_POST['action']` read without `isset()` (an existing undefined-index notice).
- `$filter_status` built with `db_escape()` from raw `$_GET['status']` (existing code; it is escaped).
- `sanitize_input()` / `get_magic_quotes_gpc()`, `mysql_*` in `db.php`, and string-built SQL with no prepared statements.
- No validation of `appointment_date`, `visit_type` against the ENUM, or negative `consultation_fee` (not in scope).
- Doctor-only visibility (pending Q3).

---

## 5. Security implications

| Area | Before | After |
|---|---|---|
| Cross-tenant write | Any authenticated user could create an appointment linking their clinic to another clinic's patient or doctor (an IDOR). The `JOIN` in the list view would then show that **other clinic's patient MRN and name**, which is a PII leak. | Rejected unless both IDs belong to `$tenant_id`. |
| SQL injection (new code) | — | All new queries use only `(int)` values or hard-coded literals. |
| Information disclosure | — | The generic rejection message does not confirm whether an ID exists. |
| Existing appointment rows | Cross-tenant rows created before this fix may already exist. | **Not cleaned up.** Run the check below. |

Suggested data check for the developer or DBA (read-only):
```sql
SELECT a.id, a.tenant_id, p.tenant_id AS patient_tenant, u.tenant_id AS doctor_tenant
FROM appointments a
JOIN patients p ON p.id = a.patient_id
JOIN users u    ON u.id = a.doctor_id
WHERE p.tenant_id <> a.tenant_id OR u.tenant_id <> a.tenant_id;
```

---

## 6. PHP 8.3 implications

The new code uses only PHP 5.6-compatible syntax (no `??`, no scalar type hints, `array()`), so it runs on production today. The page as a whole **still will not run on PHP 8.3** because of existing dependencies:

| Issue | Location | PHP 8.3 effect |
|---|---|---|
| `mysql_*` functions | `config/db.php` | Fatal: removed in 7.0. All MED-102 queries go through this wrapper, so they will move with the PDO/mysqli migration. Each query only has integer or literal parameters, so converting them to prepared statements is straightforward. |
| `get_magic_quotes_gpc()` | `sanitize_input()`, called on POST | Fatal: removed in 8.0. |
| `$_POST['action']` without `isset()` | line 15 | Warning: "Undefined array key" (it was a notice in 5.6). |
| `number_format()` on `null` | summary bar | Avoided by the `(float)` cast and `COALESCE`. Without them, there is a deprecation warning in 8.1+. |
| `$_GET['visit_type'] === 'follow_up'` | new filter | Strict comparison behaves the same on 5.6 and 8.3 (compare the loose-comparison trap in MED-101). |
| `count()` on the result of `db_fetch_all()` | validation | Safe: `db_fetch_all()` always returns an array. In PHP 8, `count()` on a non-array throws a `TypeError`. |

---

## 7. Verification for the developer (not run)

| Scenario | Steps | Expected |
|---|---|---|
| Summary totals | Log in as a tenant 1 user, open `appointments.php` | The count and fee match `SELECT COUNT(*), SUM(consultation_fee) FROM appointments WHERE tenant_id=1 AND status='scheduled'` |
| Summary excludes other statuses | Change one tenant 1 row to `cancelled` | The count drops by 1 and the fee drops by that row's fee |
| Summary with zero scheduled | Tenant with no scheduled rows | `0` and `$0.00`, no warnings |
| Follow-up filter | Click "Follow-ups only" | Only `visit_type = follow_up` rows, tenant 1 only |
| Filter tampering | `appointments.php?visit_type=consultation'--` | Filter ignored, all rows shown, no SQL error |
| Valid schedule | POST with tenant 1 patient and tenant 1 doctor | "Appointment scheduled." The row is inserted. |
| Cross-tenant patient | POST as tenant 1 with a tenant 2 `patient_id` | Rejection notice, **no row inserted** |
| Cross-tenant doctor | POST as tenant 1 with a tenant 2 `doctor_id` | Rejection notice, no row inserted |
| Non-existent IDs | `patient_id=999999` | Same rejection notice |
| Isolation | Log in as tenant 2 | The summary shows only tenant 2 figures |
