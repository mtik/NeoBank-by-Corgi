Duplicate protection (idempotency)

What it does:
Providers can send the same message twice, late, or out of order and every message is saved raw first. Two unique keys are used to ensure that the same money is never counted twice: one on the message, one on the money movement.

Where the code is:
1. app/Services/ReceiveProviderEvent.php: the one road every event takes (store raw, translate, apply).
2. app/Services/ProcessProviderEvent.php: turns an event into ledger rows and applies the two keys.
3. app/Services/NormalizedEvent.php: our own simple event format; the Increase and Lithic adapters translate into it.
4. Key 1: unique ("provider", "event_id") on "provider_events".
5. Key 2: unique "idempotency_key" on "ledger_entries", for example "lithic:<transaction>:CARD_SETTLEMENT".
6. The ops Event inbox with "Deliver again" ("app/Http/Controllers/Ops/EventController.php").

How it works, step by step:
1. Save the raw event and commit that first.
2. Open a database transaction and lock the event row.
3. If the event was already handled, mark it "duplicate" and stop. If it failed before, try again.
4. Check key 2. The same key with the same amount is "duplicate". The same key with a different amount is "error" so money is not hidden.
5. Otherwise write all ledger rows together and set the transaction status. If anything fails then nothing is kept.

How I tested it:
1. "ProcessProviderEventTest": the same settlement twice; the same settlement under a new event id; the same movement with a different amount.
2. "LithicWebhookTest": the scenario with signed fake webhooks, and the same settlement twice.
3. "EventInboxTest": "Deliver again" gives "duplicate" and identical ledger rows.
4. On the live site: the Event inbox shows "duplicate" rows (see "docs/evidence/event-inbox-live-webhooks.png").
5. Not tested: two requests at the very same moment on MySQL. The automated tests use SQLite, which does not lock rows the same way. The unique keys in the database protect that case.