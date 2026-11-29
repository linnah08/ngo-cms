# Volunteer Expenses Module Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An optional ngo-cms module „Доброволци“: volunteers submit receipt photos through a personal link, the site reads them with Claude, the admin reviews and marks expenses reimbursed; each submission gets an incoming report number.

**Architecture:** One core library `includes/volunteers.php` (tokens, young people, limits, reports, guide rendering) plus `includes/volunteer_receipts.php` (photo storage and Claude reading). Public page `/dobrovolci/` (BG) and `/en/volunteers/` (EN) reached by token. Two admin pages: `admin/volunteers.php` and `admin/volunteer-expenses.php`. Reading runs after the response is flushed; a cron job retries unread rows.

**Tech Stack:** PHP 8.4, PDO (MariaDB 10.5 prod / MySQL 9 local), PHPUnit 13, TinyMCE (`window._tinyBase`), Claude Messages API via curl.

**Spec:** `docs/superpowers/specs/2026-11-29-volunteer-expenses-design.md`

## Global Constraints

- Module name `volunteers`, label „Доброволци“; registered in `modules_registry()`; every admin page calls `admin_require_login()`, `admin_require_admin()`, `module_admin_guard('volunteers')`; every public entry calls `module_public_guard('volunteers')`.
- Migration `migrations/054_volunteers.sql`, portable SQL (no `ADD COLUMN IF NOT EXISTS`).
- Report number: `document_sequence_next($pdo, 'volunteer_expense_report')`, displayed `str_pad((string)$n, 3, '0', STR_PAD_LEFT)` → „001“; never resets.
- Transfer reference text exactly: `Възстановяване на разходи по отчет № {номер}`.
- Default limit `150.00` EUR, setting key `volunteers_case_limit`; EUR only, no BGN.
- Categories (enum values / labels): `fee` такса, `transport` транспорт, `food` храна, `dentist` зъболекар, `bank_account` банкова сметка, `other` друго.
- Funding source: `program` програма, `bazaar` базари.
- Young person stored as display name only (e.g. „Ивайло Р.“); no ЕГН, no photos of people or documents.
- Tokens: 32 random bytes, hex in URL, only `hash('sha256', $token)` stored.
- Photos: JPEG/PNG/WebP via `finfo`, ≤ 10 MB each, ≤ 10 per submission, stored in `documents/volunteer_receipts/{Y}/` (deny-all `.htaccess`), random filenames.
- All reader-facing BG copy uses „ти“; plain language; `h()` on every output; CSRF on every POST; parameterised queries only.
- Without `claude_is_configured()`, rows are created with `read_status = 'manual'` and the module works.
- Public page uses `templates/header.php` / `footer.php`, inline layout styles, checked at 375 px width.

## Review Focus

1. Revoked or unknown token → plain „Линкът не е валиден. Помоли организацията за нов.“ page with HTTP 404, never another volunteer's data. (Task 3 test)
2. Volunteer submits a case that belongs to another volunteer (tampered `case_id`) → rejected with a visible error, nothing saved. (Task 3 test)
3. Two submissions at the same moment → distinct consecutive report numbers. (Task 1 test, via `document_sequence_next` locking)
4. Claude returns non-JSON, an amount with a comma („80,63“) or two receipts in one photo → stored correctly or row marked `failed`, never a crash or €0 row silently. (Task 2 tests)
5. Upload of a HEIC/PDF/oversized file → persistent error naming the file, the other valid photos still go through only if the volunteer resubmits (whole submission rejected, nothing half-saved). (Task 3 test)

---

### Task 1: Schema, module registration and core library

**Files:**
- Create: `migrations/054_volunteers.sql`, `includes/volunteers.php`, `tests/Volunteers/VolunteersCoreTest.php`
- Modify: `includes/modules.php` (registry entry)

**Interfaces:**
- Produces tables:
  - `volunteers(id, name, email, phone, iban NULL, token_hash CHAR(64) UNIQUE, token_created_at, active TINYINT DEFAULT 1, created_at)`
  - `volunteer_cases(id, display_name, volunteer_id FK, limit_eur DECIMAL(8,2) NULL, closed_at NULL, created_at)`
  - `volunteer_reports(id, number INT UNIQUE, volunteer_id, case_id, submitted_at, status ENUM('submitted','reimbursed') DEFAULT 'submitted', reimbursed_at NULL, reimbursed_by NULL)`
  - `volunteer_expenses(id, report_id FK, photo_path, expense_date DATE NULL, amount DECIMAL(8,2) NULL, category VARCHAR(20) NULL, description VARCHAR(255) NULL, receipt_ref VARCHAR(100) NULL, read_status ENUM('pending','read','failed','manual','edited') DEFAULT 'pending', funding_source VARCHAR(10) NULL, created_at)`
- Produces functions:
  - `volunteer_create(PDO $pdo, string $name, string $email, string $phone): array` → `['id'=>int,'token'=>string]`
  - `volunteer_regenerate_token(PDO $pdo, int $volunteer_id): string`
  - `volunteer_by_token(PDO $pdo, string $token): ?array` (null if unknown or `active = 0`)
  - `volunteer_case_create(PDO $pdo, string $display_name, int $volunteer_id, ?float $limit_eur = null): int`
  - `volunteer_cases_for(PDO $pdo, int $volunteer_id): array` (open cases only)
  - `volunteer_case_limit(array $case): float` (case override, else setting, else 150.00)
  - `volunteer_case_spent(PDO $pdo, int $case_id): float` (sum of `amount` over all its expenses)
  - `volunteer_case_remaining(PDO $pdo, array $case): float`
  - `volunteer_report_create(PDO $pdo, int $volunteer_id, int $case_id): array` → `['id'=>int,'number'=>int]`
  - `volunteer_report_number_label(int $number): string` → „001“
  - `volunteer_transfer_reference(int $number): string`
  - `volunteer_link_url(string $token, string $lang = 'bg'): string` (from `SITE_URL`)
  - `volunteer_guide_render(string $html, array $vars): string` — replaces `{{ime}}`, `{{link}}`, `{{ostatak}}` with escaped values
  - `VOLUNTEER_CATEGORIES`, `VOLUNTEER_FUNDING_SOURCES` const arrays

- [ ] **Step 1: Write failing tests** in `VolunteersCoreTest`: `test_token_round_trip` (create → `volunteer_by_token` finds it; DB holds only the sha256), `test_regenerate_revokes_old_token`, `test_inactive_volunteer_token_returns_null`, `test_case_limit_defaults_to_150_and_respects_override`, `test_remaining_subtracts_spent` (limit 150, rows 80.63+1.50+25.40 → `42.47`), `test_report_numbers_are_sequential` (two reports → n, n+1), `test_number_label_pads` (`1`→`"001"`, `1000`→`"1000"`), `test_transfer_reference` (`1` → `"Възстановяване на разходи по отчет № 001"`), `test_guide_render_escapes` (`{{ime}}` with `<b>` is escaped), `test_module_registered` (`modules_registry()['volunteers']` has admin pages `volunteers.php`, `volunteer-expenses.php` and public paths `/dobrovolci/`, `/en/volunteers/`).
- [ ] **Step 2: Run** `php vendor/bin/phpunit tests/Volunteers/VolunteersCoreTest.php` — expect FAIL (functions missing).
- [ ] **Step 3: Write the migration and `includes/volunteers.php`; add the registry entry** with a `pending` callback returning „N отчета чакат възстановяване.“ when submitted reports exist.
- [ ] **Step 4: Run** `php migrate.php` then the test file — expect PASS; run full `php vendor/bin/phpunit` — expect no new failures.
- [ ] **Step 5: Commit** `feat(volunteers): schema, module and core helpers`.

### Task 2: Receipt storage and reading

**Files:**
- Create: `includes/volunteer_receipts.php`, `documents/volunteer_receipts/.htaccess` (`Deny from all`), `cron/volunteer-receipts-cron.php`, `tests/Volunteers/VolunteerReceiptsTest.php`
- Modify: `includes/scheduled_jobs.php` (job `volunteer_receipts`, every 15 min, needed only when the module is on)

**Interfaces:**
- Consumes: tables and `VOLUNTEER_CATEGORIES` from Task 1; `setting_get('claude_api_key')`, `claude_is_configured()`.
- Produces:
  - `volunteer_receipt_validate(array $file): ?string` — null if OK, else a plain BG error naming the file
  - `volunteer_receipt_store(array $file, int $year): string` — returns relative path `documents/volunteer_receipts/{Y}/{random}.{ext}`
  - `volunteer_receipt_parse_response(string $text): ?array` — list of `['date'=>?string Y-m-d,'amount'=>?float,'category'=>string,'description'=>string,'receipt_ref'=>?string]`, null on unusable output
  - `volunteer_receipt_read(PDO $pdo, int $expense_id, ?callable $http = null): string` — returns new `read_status`; `$http(array $payload): ?string` is injectable for tests; when the reply lists several receipts, the first fills this row and the rest become new rows on the same report with the same photo
  - `volunteer_receipts_read_pending(PDO $pdo, int $max = 20, ?callable $http = null): int`

- [ ] **Step 1: Write failing tests:** `test_validate_rejects_pdf_heic_and_over_10mb` (message contains the filename), `test_store_writes_under_year_dir_with_random_name`, `test_parse_comma_decimal` (`"80,63"` → `80.63`), `test_parse_two_receipts` (JSON array of 2 → 2 items), `test_parse_garbage_returns_null`, `test_unknown_category_becomes_other`, `test_read_splits_second_receipt_into_new_row` (fake `$http` returns 2 receipts → 2 rows, both `read`), `test_read_failure_marks_failed`, `test_without_key_marks_manual`.
- [ ] **Step 2: Run** the test file — expect FAIL.
- [ ] **Step 3: Implement.** Request: model `claude-haiku-4-5-20251001` (same as `includes/ai_excerpt.php`), image as base64 block, system prompt asking for a JSON array only, fields as above, categories limited to the six values, amounts in EUR. Never send anything but the photo.
- [ ] **Step 4: Run** tests — expect PASS; full suite — no new failures.
- [ ] **Step 5: Commit** `feat(volunteers): store and read receipt photos`.

### Task 3: Volunteer page (BG + EN)

**Files:**
- Create: `dobrovolci/index.php`, `en/volunteers/index.php`, `includes/volunteer_page.php` (shared render + POST handler), `includes/emails/volunteer-report-admin.php`, `tests/Volunteers/VolunteerPageHttpTest.php`

**Interfaces:**
- Consumes: Task 1 (`volunteer_by_token`, `volunteer_cases_for`, `volunteer_case_remaining`, `volunteer_report_create`, `volunteer_guide_render`), Task 2 (`volunteer_receipt_validate`, `volunteer_receipt_store`, `volunteer_receipt_read`).
- Produces: `volunteer_page_handle(PDO $pdo, string $token, string $lang): void`; guide setting keys `volunteers_guide_bg` / `volunteers_guide_en` (read here, edited in Task 4).
- Page: token from `?k=`; guide at top; form: case `<select>` (only own open cases, showing „остават €X“), IBAN field shown only while `iban` is empty, multiple `<input type="file" accept="image/*" capture="environment">`, line „Снимай само касовите бележки — не лични карти, карти за транспорт или документи.“, button „Изпрати“. After success: „Получихме отчет № 001. Ще ти преведем парите до 7 дни.“ Errors persistent above the form. Rate limit with `rate_limit_exceeded('volunteer_submit', 10, 3600)`.
- On success: transaction creates report + one `pending` expense row per photo, emails admins (`send_mail`, template with number, volunteer, case, photo count, link to `admin/volunteer-expenses.php?report=ID`), then `fastcgi_finish_request()` if available, then `volunteer_receipt_read` for each row.

- [ ] **Step 1: Write failing HTTP tests:** `test_unknown_token_404_with_plain_message`, `test_revoked_token_404`, `test_shows_only_own_cases_and_remaining`, `test_foreign_case_id_rejected_nothing_saved`, `test_bad_file_rejects_whole_submission`, `test_success_shows_report_number`, `test_iban_saved_once_then_hidden`, `test_missing_csrf_rejected`, `test_en_page_renders`, `test_module_off_returns_404`.
- [ ] **Step 2: Run** — expect FAIL.
- [ ] **Step 3: Implement**; inline layout styles; BG copy informal („ти“).
- [ ] **Step 4: Run** tests — PASS; full suite — no new failures; open `/dobrovolci/?k=<test token>` in the preview at 375 px (confirm `window.innerWidth`), screenshot.
- [ ] **Step 5: Commit** `feat(volunteers): volunteer submission page`.

### Task 4: Admin → Доброволци

**Files:**
- Create: `admin/volunteers.php`, `includes/emails/volunteer-guide.php`, `tests/Volunteers/AdminVolunteersHttpTest.php`
- Modify: `admin/includes/admin-nav.php` (item „Доброволци“, group with „Разходи на доброволци“, visible via `module_admin_page_visible`)

**Interfaces:**
- Consumes: Task 1 functions; `setting_set`.
- Produces: guide settings `volunteers_guide_bg` / `volunteers_guide_en` (TinyMCE textareas, EN with `data-translate-from`), limit setting `volunteers_case_limit`.
- Page sections: volunteers table (name, email, phone, cases, „Копирай линка“ button, „Нов линк“ via `_adminConfirm`, active toggle); add-volunteer form; young people table (display name, volunteer, limit, spent, remaining, close); add-young-person form (display name, volunteer select, optional limit) — on save emails the volunteer the rendered guide; guide editor with placeholder hint „{{ime}}, {{link}}, {{ostatak}}“; limit field.
- The link is shown once right after create/regenerate (the DB keeps only the hash): flash it with a copy button; afterwards only „Нов линк“.

- [ ] **Step 1: Write failing tests:** `test_requires_admin`, `test_module_off_shows_disabled`, `test_create_volunteer_shows_link_once`, `test_regenerate_invalidates_old`, `test_create_case_emails_guide_with_name_and_link` (capture via test mailer), `test_guide_saved_and_en_has_translate_hook`, `test_limit_setting_saved`, `test_csrf_required`.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.** Ship a neutral sample guide (two sections: „Транспорт“ placeholder text telling the organisation to describe local cards; „Как си връщаш парите“ with the real flow) as the default when the setting is empty.
- [ ] **Step 4: Run** tests — PASS; full suite (incl. `TranslateButtonCoverageTest`) — no new failures.
- [ ] **Step 5: Commit** `feat(volunteers): admin page for volunteers and young people`.

### Task 5: Admin → Разходи на доброволци

**Files:**
- Create: `admin/volunteer-expenses.php`, `admin/volunteer-receipt.php` (auth download), `includes/emails/volunteer-reimbursed.php`, `tests/Volunteers/AdminVolunteerExpensesHttpTest.php`

**Interfaces:**
- Consumes: Tasks 1–2.
- Produces: `volunteer_reports_mark_reimbursed(PDO $pdo, array $report_ids, int $admin_id): int` (in `includes/volunteers.php`; emails each volunteer once with number(s) and total; skips already reimbursed).
- List grouped by report: number, date, volunteer, young person, total, status, transfer reference (copy button), IBAN; rows: photo thumbnail link, date, amount, category, description, read status badge („попълни ръчно“ for `failed`/`manual`), funding source; inline edit saves set `read_status = 'edited'`. Badge „над лимита“ when the case's spent > limit. Filters: young person, volunteer, status (за възстановяване / възстановени). Bulk bar per `admin/products.php` pattern: select-all, `.row-cb`, „Отбележи като възстановени“.
- `volunteer-receipt.php`: admin-only, serves only paths under `documents/volunteer_receipts/` without `..`.

- [ ] **Step 1: Write failing tests:** `test_requires_admin`, `test_filters_narrow_rows`, `test_edit_marks_edited`, `test_over_limit_badge`, `test_bulk_reimburse_sets_status_and_emails_once_per_volunteer`, `test_reimburse_skips_already_reimbursed`, `test_receipt_download_blocks_traversal`, `test_transfer_reference_shown`.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** tests — PASS; full suite — no new failures; screenshot the page.
- [ ] **Step 5: Commit** `feat(volunteers): admin expenses list with bulk reimburse`.

### Task 6: Release, then port to oddminds

- [ ] **Step 1:** `git fetch && git rebase origin/main`, full `php vendor/bin/phpunit`, push `HEAD:main`, tag the next minor release (per ngo-cms release rule).
- [ ] **Step 2:** In an oddminds worktree, port the module by hand (pick the next free migration number there), add `Ported: ngo-cms <sha>` trailer.
- [ ] **Step 3:** oddminds content: write the guide's transport section from bdz.bg and sofiatraffic.bg (BDZ 1–3 month cards and discounts; Sofia personalised card and „Младежи до 26 г.“ monthly card: where, documents, price) — verify each fact on the official page.
- [ ] **Step 4:** In the oddminds admin, set the sequence so the pilot report is № 001 (`document_sequence_set_last(..., 'volunteer_expense_report', 0)` before entering it), enter the pilot volunteer, young person and three rows.
