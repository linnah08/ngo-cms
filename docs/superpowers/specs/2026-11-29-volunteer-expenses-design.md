# Volunteer expenses module — design

Approved by Detelina on 2026-11-29. Built in ngo-cms first as an optional module (`volunteers`, „Доброволци“), released, then ported to oddminds.

## Why

A volunteer accompanies a young person leaving care and pays small costs (transport cards, ID fees). Today reimbursement means receipt photos in Viber, a hand-filled report, a spreadsheet and a Trello card. Goal: the volunteer only photographs the receipt; the site fills in the rest; the admin sees everything in one place and marks it reimbursed.

## Goals

- Volunteer: open a personal link on the phone, pick the young person, photograph receipts, enter IBAN once, press „Изпрати“. Sending is the confirmation (replaces a signature).
- Site reads amount, date and category from each photo after sending (Claude vision). One photo may hold several receipts → several rows.
- Admin sees all expenses, corrects them, sets the funding source, marks many reimbursed at once.
- Every submitted report gets an incoming number (входящ номер) used in the bank transfer reference: „Възстановяване на разходи по отчет № 001“.
- A short guide for each volunteer–young person pair: transport cards + how expenses work.

## Non-goals

- No SMS (email only). No volunteer passwords or accounts. No automatic bank payouts — the admin transfers the money.
- Guide sections beyond transport and expenses (ID card, ПИК, bank account, health insurance, GP, dentist) come later as extra sections.

## Anti-goals

- The volunteer must never have to type amounts or judge what the site read.
- Never keep photos of ID documents or transport cards; tell volunteers not to upload them.
- Over the limit never blocks a volunteer; it is shown to the admin to decide.

## Approaches considered

- **A. Read after sending, admin reviews (chosen).** Fewest steps for the volunteer; the admin approves every row before paying anyway. A failed read leaves the row marked „попълни ръчно“ next to its photo.
- B. Read immediately, volunteer confirms the amount. Stronger confirmation, but the volunteer waits and has to judge the reading — what we wanted to avoid.
- C. No automatic reading. Simplest to build, most manual work.

## Decided

- **Access:** a personal link per volunteer (random token in the URL, stored hashed). Admin can „Копирай линка“ and „Нов линк“ (old one stops working).
- **Young people live in the site:** first name + initial only, linked to one volunteer. No ЕГН, no photos. The volunteer sees only their own young people.
- **Limit:** a setting, default €150 per young person, overridable per young person. Volunteer sees „остават €X“. Rows over the limit are marked in the admin. Transport cards count toward the limit.
- **Report number:** each submission is one report with a sequential number from `document_sequences` (type `volunteer_expense_report`), shown zero-padded to 3 digits (001, 002 … 999, 1000). The number never resets. Shown on the volunteer's confirmation, in both emails and in the admin list.
- **Emails:** to the admin on a new report (with its number); to the volunteer when marked reimbursed (with the number and amount).
- **Guide:** sections stored as editable rich text (TinyMCE) in the admin, with placeholders filled automatically: young person's name, the volunteer's link, remaining limit. Shown at the top of the volunteer's page and emailed when a volunteer is linked to a young person. ngo-cms ships only the framework plus a neutral sample text; the BDZ / Sofia transport text is oddminds content, written from bdz.bg and sofiatraffic.bg.
- **Categories:** такса, транспорт, храна, зъболекар, банкова сметка, друго.
- **Funding source:** admin picks програма / базари per row.

## Builder's calls (Claude, open to correction)

- Photos stored under `documents/volunteer_receipts/{year}/` (deny-all `.htaccess`), served only through an admin-authenticated download endpoint. Accept JPEG/PNG/WebP up to 10 MB, checked with finfo.
- Reading runs after the response is sent; a scheduled job retries rows still unread. Without an Anthropic key, every row is „попълни ръчно“ — the module still works.
- Volunteer page has BG and EN strings (BG/EN parity rule).
- Token endpoints are rate-limited; the volunteer form uses CSRF; all admin pages call `admin_require_admin()` and `module_admin_guard('volunteers')`.
- Admin lists follow the bulk-action pattern from `admin/products.php` with filters by young person, volunteer and status.

## oddminds port

- Enter the pilot's first report as № 001 (dated 29.11.2026, three transport rows, €107.53) through the admin, so the next report gets 002. The names stay out of this public repo; they are in the foundation's Drive.
- Guide text for BDZ 1–3 month cards and Sofia public transport cards is oddminds content.
