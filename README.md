# Kustom Checkout (Klarna_Kco)

Kustom Checkout for Magento 2: the checkout iframe and the callbacks Kustom sends to the shop.
See `CHANGELOG.md` for versions. Package names, namespaces (`Klarna\*`) and config paths keep their historic
`klarna` names for backward compatibility.

## Console commands

Run them from the Magento root, as the user that owns the Magento files. Both read from Kustom and write to
Magento, so try the read-only form first where one exists.

### `kustom:kco:push`: run the push for an order by hand

```bash
bin/magento kustom:kco:push <kustom_order_id> [--dry-run]
```

Use it when Kustom took the payment but Magento has no order, for example because the shop was down while Kustom
sent the push. Kustom retries the push for 48 hours and then stops, so after that nothing creates the order
automatically.

The command does what the push callback does: it reads the order from Kustom, creates the Magento order if it is
missing, sends the order email, and then updates the order state (a cancelled Kustom order cancels the Magento
order, a captured one is invoiced, any other is acknowledged to Kustom). Running it for an order that already exists
creates nothing new; it only reports the order and updates its state.

- **Older than 48 hours:** the Kustom Checkout API no longer returns the order after 48 hours, so the command reads
  it from Kustom Order Management instead and says so in the `Source` line. Orders with status `EXPIRED` or
  `CLOSED` are refused.
- **`--dry-run`:** only reads. Nothing is created, locked, sent or changed (only debug log lines are written); it prints what the command would do.
- **Kustom order id:** the id Kustom shows in the Portal (also stored in the `klarna_core_order` table).
- **Output:** one `label: value` line each for the Kustom order id, store, source, increment id and outcome
  (`created`, `already_existed`, `updated`, `busy`, `create_failed`, `update_failed`; `refused`, `not_found` or `error` when
  the Kustom order cannot be read or is refused), plus an `Error` line on failure.
- **Exit code:** `0` done, `1` failed, `2` busy (the same cart is being processed right now: run it again in a
  minute).
- **Good to know:**
  - The order email is sent, even for an order that is days old.
  - An order recovered from Order Management has no recurring token (Order Management does not return it); the
    command prints a note.
  - One order id per run. For several orders, run the command once per id.

### `kustom:recurring:recover-token`: store a missing recurring token

```bash
bin/magento kustom:recurring:recover-token <increment_id>
bin/magento kustom:recurring:recover-token --from=<date> --to=<date>
```

Use it for recurring orders (subscriptions) that were placed without a stored customer token, so later recurring
charges can be made. It re-reads the Kustom order and saves the token if Kustom returns one.

- Give either one Magento increment id or a `--from` / `--to` range (UTC, `Y-m-d` or `Y-m-d H:i:s`), not both. The
  range covers Kustom orders created in that period; orders that already have a token are reported as
  `already present`.
- It reads the Kustom Checkout API, which stops returning orders after about 48 hours. Older orders are reported as
  `order no longer readable` and cannot be fixed with this command.
- One line per order: `<increment id>: <outcome>`. Outcomes: `persisted`, `already present`, `not recurring`,
  `recurring but no token returned`, `order no longer readable`, `not a Kustom order`, `order not found`, `error`.
- Without matching orders it prints `No matching orders.`; a failed search is reported as `(order search): error`.
- Exit code `1` if any order ended in `error` or `order not found`, or the options were invalid.
