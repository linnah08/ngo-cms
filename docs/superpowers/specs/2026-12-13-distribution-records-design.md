# Разпространение: one „Записи“ tab instead of „Разпределения“ + „Продажби“

## Why
Recording an in-person sale meant going to „Разпределения“ (it was a "destination"),
while „Продажби“ only held what distributors report. The split follows the database,
not how people think ("I sold 3 cards"). In-person sales are the most common record.

## What
- Tabs: Партиди · **Записи** · Дистрибутори. Old `#allocations` / `#sales` links open „Записи“.
- One form that starts with „Какво записвате?“ — five choices, **Продадох лично** preselected:
  Продадох лично · Дадох на дистрибутор (protocol) · Дистрибутор продаде (+ paid?) ·
  Пратих към онлайн магазина · Подарих или отписах (sample needs a recipient).
- Product lines: each new line preselects the first product not already on the form
  (for a distributor sale: the first one they hold); the quantity stays empty on purpose.
  Price per line for in-person and distributor hand-overs; hidden (product price kept) for the shop.
- „Всички записи“: hand-overs and distributor sales in one list by date, filters by kind,
  distributor, unpaid only, product. Edit / delete per row as before. One row per product
  record — the DB has no link between lines saved together (no migration).
- The "samples / write-off for several products" form under the stock table goes:
  „Подарих или отписах“ does the same.

## Not changing
Stock logic, protocols, payments, DB schema. All saves go through the existing
`distribution_allocate_items`, `distribution_give_out_many`, `distribution_record_sales_items`.

## Approaches considered
A (picked): one tab, kind picker, one merged list. B: quick in-person form above the old tabs —
cheapest but keeps the confusing split. C: buttons opening separate forms — same as A with more code.
