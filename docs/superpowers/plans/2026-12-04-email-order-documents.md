# Email order documents — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let the admin attach an order's issued documents to the "Имейл до клиента" email, with an invoice preset and a one-time email field for orders without an address.

**Architecture:** Everything goes through the existing composer: `includes/order_email_composer.php` (logic), `admin/includes/order-email-composer.php` (card), the `send_customer_email` handlers in `admin/order-view.php` and `admin/pledge-view.php`. `send_order_mail()` already attaches files and lists them in the history.

**Tech Stack:** PHP 8.4, PDO, PHPUnit 13 (tests use in-memory SQLite + a capturing mailer).

**Spec:** `docs/superpowers/specs/2026-12-04-email-order-documents-design.md`

## Global Constraints

- Offered types: `invoice`, `credit_note`, `donation_cert` (signed only). Never `receipt`.
- All offered documents start ticked; a failed send keeps the admin's ticks.
- No automatic invoice email anywhere.
- Plain-Bulgarian errors; SQL portable to MariaDB 10.5, MySQL 9 and SQLite (no `NOW()` in new queries — bind a PHP date).

## Review Focus

- Posted document id from another order → refused, nothing sent.
- Unsigned certificate id posted by hand → refused.
- PDF deleted from disk after the page loaded → refused with "генерирайте го отново".
- Order already has an email and a different `customer_email_new` is posted → ignored, existing address kept.
- Invalid typed email → error, nothing saved, nothing sent.

---

### Task 1: Logic in `includes/order_email_composer.php`

**Interfaces — Produces:**
- `order_email_documents(PDO $pdo, int $order_id, ?string $root = null): array` — list of
  `['id'=>int,'type'=>string,'label'=>string,'formatted_number'=>string,'date'=>string(d.m.Y),'path'=>string,'name'=>string,'available'=>bool,'note'=>string]`, ordered by `generated_at, id`. `$root` defaults to `$_SERVER['DOCUMENT_ROOT']`. Attachment name `invoice-<no>.pdf`, `credit-note-<no>.pdf`, `certificate-<no>.pdf`.
- `order_email_choices(array $order, array $docs = [])` — new preset `invoice-customer` (types `['physical']`, `needs_doc => 'invoice'`); unavailable with note `само след издадена фактура` when no available invoice in `$docs`.
- `order_email_send(..., ?callable $mailer = null, array $opts = [])` — `$opts`: `doc_ids` (int[]), `new_email` (string), `root` (?string). Returns as today.
- `_email_tpl_defaults()['invoice-customer']` BG+EN; `order_email_kind_label('invoice-customer') === 'Фактура'`.

- [ ] Tests in `tests/Admin/OrderEmailDocumentsTest.php`: offered types/order; unsigned cert & receipt left out; missing file unavailable; send attaches exactly the ticked files and sets `emailed_at`; other-order / unsigned / missing ids refused with nothing sent; `new_email` saved only when the order has none; invalid `new_email` refused; invoice preset unavailable without invoice.
- [ ] Implement, run `php vendor/bin/phpunit tests/Admin`.

### Task 2: Card + handlers

- Card takes `$oec_order_id` (int) and `$oec_draft['docs']` / `['new_email']`; renders `<fieldset>` "Прикачени документи" with one labelled checkbox per document (`attach_docs[]`), and a labelled `customer_email_new` field when the order has no valid email.
- `order-view.php` and `pledge-view.php` pass `doc_ids`/`new_email` and keep them in the draft on failure.
- [ ] Extend `OrderEmailComposerHttpTest` if it covers the handler; full `php vendor/bin/phpunit`; check in the browser.
