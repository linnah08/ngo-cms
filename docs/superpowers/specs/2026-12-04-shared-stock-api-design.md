# Shared stock over a signed web API

## Why

Shared stock let a selling site reach straight into the stock-keeping ("home")
site's database: its database user needed SELECT and UPDATE there. A break-in on
either site could then read or change both databases. The two sites should only
be able to do a few narrow things to each other's stock, nothing more.

It also caused a real bug: oddminds imported SumUp sales that lafetki.com had
already counted, and the same items were taken off the one count twice. And the
SumUp column on the home site never saw the selling site's card sales.

## Goals

- The selling site needs no database access to the home site at all.
- The home site answers only a signed request from a known site, and only for
  the items it allowed that site.
- A move carries a reference; the same reference never moves stock twice.
- The home site's SumUp column counts the selling site's card sales.
- Same behaviour for the shop as before: a sale is checked against the one real
  count, and when the home site can't be reached the local copies keep their last
  count (a sale still has to be moved on the home site, so nothing is oversold).

Non-goals: SumUp on both sites (only the selling site imports card sales), any
admin UI for the API, changing which items are shared.

## Approaches

1. A secret key sent with every request: simplest, but a key that leaks into a
   log can be replayed until it's changed.
2. **Chosen:** every request signed with HMAC-SHA256 over a shared secret, with
   a timestamp and a one-time nonce. The secret never travels; a captured
   request can't be replayed or altered.
3. OAuth / client certificates: too much for two sites on shared hosting.

## Design

**Home site** — `api/shared-stock.php`, POST JSON, one `action` per request:

- `counts {items: ["products:3", "product_variants:1"]}` → `{counts: {item: stock}}`
- `move {item, delta, mode: free|guard|floor, ref, reason}` →
  `{moved, stock, again?}`. Atomic on the home row (`guard` = only if enough).
  A ref already recorded returns the first answer and moves nothing.
- `undo {ref}` → reverses a recorded move once (used when the caller's own
  transaction rolled back after the move).
- `record {item, delta, ref, reason}` → writes the ledger without moving stock
  (history sent once, for sales the selling site took before this API existed).

Config on the home site:

```php
define('SHARED_STOCK_CLIENTS', [
    'oddminds.org' => ['secret' => '<64+ random chars>', 'items' => ['product_variants:1', 'products:2']],
]);
```

Headers: `X-Stock-Client`, `X-Stock-Time` (unix seconds, ±300 s),
`X-Stock-Nonce` (random, kept 15 min, unique per client), `X-Stock-Signature` =
hex HMAC-SHA256(secret, "client\ntime\nnonce\nsha256(body)"). Anything wrong →
401 with no detail; an item not allowed → 403.

Ledger table `shared_stock_moves` (client, ref unique per client, item, delta,
applied delta, reason, created_at, undone_at). The home site's SumUp column =
its own `sumup_sales` lines + ledger rows with reason `sumup`, a SumUp
transaction counted once even when both sites have it.

**Selling site** — `SHARED_STOCK` keeps its item map, `db` is replaced by
`url` + `client` + `secret`. `stock_move()` gains `$reason` and `$ref`; for a
shared item it calls `move` (a random ref when none given) and copies the
answer into the local row. Moves made inside an open transaction are remembered;
a `rollBack()` on the site's PDO (and a shutdown with the transaction still
open) sends `undo` for each. Counts refresh from `counts` at most once a minute.
SumUp lines use `sumup:<transaction id>:<line>` and
`sumup-refund:<transaction id>:<line>`. SumUp lines taken before this change
are sent once with `record`.

## Left to the builder

Where the once-a-minute timestamp is kept, the exact error texts, test seams
(a swappable transport like `_docseq_transport`).

After deploying: remove the selling site's database user's grants on the home
database in the hosting panel — that is what actually closes the hole.
