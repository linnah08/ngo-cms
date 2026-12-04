# Email an order's documents to the customer — design

## Why

Invoices are never emailed: issuing one only creates the PDF, and the order page can't send it
either. Admins want to send an invoice by hand once they have checked it, and to attach the
other documents of the order (credit notes, donation certificate) the same way.

## Goals

- From the order page (and the pledge page, which shares the same card), send the customer an
  email with any of the order's issued documents attached.
- A ready-made "Изпращане на фактура" message so sending an invoice is one or two clicks.
- When the order has no customer email (manual invoices), let the admin type one; it is saved on
  the order and used from then on.

## Non-goals

- **No automatic invoice email.** The admin checks the invoice first, then sends it.
- Receipts. They are not offered here; auto-issuing a receipt on payment is a separate task.
- Changing how credit notes and signed certificates are already emailed automatically.

## Approaches

1. **Extend the existing "Имейл до клиента" card (chosen).** Add an "Прикачени документи" list of
   checkboxes under the message. One email pipeline, one history, the admin can edit the text.
2. A separate "Изпрати по имейл" button with its own pop-up and fixed text. Rejected: a second
   sending path to maintain, and no way to adjust the wording.

## Design

- **Which documents are offered:** every issued document on the order of type `invoice`,
  `credit_note` (full and partial, each its own row) and `donation_cert` — the last only once
  signed. Each row: type, number, date. **All offered rows start ticked** (user's choice).
  A row whose PDF is missing on disk is shown greyed out with "Файлът липсва — генерирайте го
  отново" and can't be ticked.
- **Ready-made message:** a new preset `invoice-customer` (BG + EN, editable under Имейл шаблони
  like the other presets), offered for orders that have an invoice.
- **Sending:** `order_email_send()` gains an `$attach_doc_ids` list. The server re-checks every id
  belongs to this order, is an allowed type, is signed if a certificate, and its file exists —
  it never trusts the posted ids. Each attached document gets `documents.emailed_at = NOW()`.
  The email history shows the names of the attached files.
- **No email on the order:** the card shows a labelled email field instead of the address line.
  On send it is validated (`filter_var`), saved to `orders.customer_email`, then used. Once saved,
  the card shows the address as for any other order.
- Errors stay on screen in plain Bulgarian (no file, no email, invalid email); a failed send keeps
  the typed text and the ticks.
- Accessibility: real `<fieldset>`/`<legend>` + `<label for>` per checkbox, greyed rows carry text
  not just colour, the error area is a live region.

## Left to the builder

- Exact Bulgarian/English wording of the new preset.
- Attachment file names (`<type>-<number>.pdf`).
- Tests: attachment selection rules (wrong order, unsigned cert, missing file, receipt rejected),
  email saved on the order, `emailed_at` set; port to oddminds afterwards.
