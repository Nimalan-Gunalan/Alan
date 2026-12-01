# MedCare CRM — Claude Project Instructions

References: `../docs/architecture.md`, `../docs/coding-standards.md`.

## 1. Legacy Baseline vs. Target

| | Legacy baseline | Target |
|---|---|---|
| Code | `training/` (MedCare CRM `v5.7.2-legacy`) | `training/migrated/` |
| PHP | 5.6 | 8.3, `declare(strict_types=1);` |
| Database | `medcare_legacy_XX` (MySQL 5.7) | `medcare_php8_XX` |
| DB access | `mysql_*` + global `$db_conn` (`config/db.php`) | PDO (`ERRMODE_EXCEPTION`, `EMULATE_PREPARES => false`) |
| DB user | `traineeXX` | `traineeXX` |

- Connect only as `traineeXX`. **Never use `root`.**
- `APP_VERSION` (`5.7.2-legacy`) is the product version, not the PHP version.
- Legacy APIs you must replace in the target: `mysql_*` → PDO, `ereg`/`eregi` → `preg_match`, `md5` → `password_hash`/`password_verify`, `mcrypt_*` → `openssl`/`sodium`.
- Read DB credentials from environment variables. Never hard-code them or repeat them in output.

## 2. Multi-Tenant Data Isolation (Invariant)

- Every query on `patients`, `appointments`, `invoices`, `payments` and `audit_logs` MUST filter on the logged-in user's `tenant_id`. The legacy app gets it from `$_SESSION['tenant_id']` via `current_tenant_id()`.
- Every target repository method takes an explicit `int $tenantId` argument and filters with `tenant_id = :tenant_id`.
- Put parentheses around every `OR` group: `WHERE tenant_id = :tenant_id AND (name LIKE :q OR phone LIKE :q)`.
- Pass all values as bound parameters. Never put a variable directly into the SQL string.
- Do multi-table writes, such as a `payments` insert plus an `invoices` update, inside `beginTransaction()` / `commit()` / `rollBack()`.
- Report any query that is missing a tenant filter as a security finding.

## 3. PCI DSS & PII Redaction

- NEVER include raw card numbers or `national_id` in logs, prompts, test fixtures, test output or your responses.
- Also treat date of birth, clinical notes, `email` and `phone` as sensitive.
- Redact before logging. A card number may appear only as its last 4 digits. Mask `national_id` completely.
- Flag and fix logger calls that write a whole payload to the log, such as `$_POST`, a full patient row, or card input.
- When reading `logs/app.log` or a fixture, do not quote sensitive values. Give the `file:line` and say what type of data it is.

## 4. Verification Rules

- Cite the exact `file:line` for every finding, step or claim about the code, and open the file to confirm the reference is correct.
- Put findings under three headings: **Confirmed Findings** (verified by reading or running the code), **Hypotheses** (not yet verified) and **Missing Requirements** (open questions that need a decision).
- Never say that tests or static analysis passed unless you ran them in this session and saw the output. If you did not run them, say so.
- Keep PHP 8.3 compatibility fixes in separate commits from structural refactoring.