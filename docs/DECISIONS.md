2026-12-04 - Track 3, Neobank:
I chose Track 3 over Track 1 (Stripe test mode). The role is on the Operations team and reconciliation
and ops review are the centre of this track. The test scenario is small and exact. I checked sandbox access
first: a simulated inbound ACH at Increase and a simulated $80 card authorisation at Lithic both worked
(docs/evidence/). Track 1 was my fallback if either had been blocked.

2026-12-04 - Balances are summed from the ledger, never stored:
Available = posted balance - holds - pending deposits. A stored balance could drift from the history;
a sum can always be explained row by row.

2026-12-04 - Signed journal, not full double-entry:
Each ledger row has amount_cents and hold_cents. This is enough for one account and one currency.
I rejected double-entry as more than this scope needs. It is a deliberate simplification.

2026-12-04 - Ledger is append-only, enforced in the application:
LedgerEntry throws on update or delete including bulk Eloquent queries. Mistakes are fixed with a new row.
Limit: raw SQL or DB::table() can still change rows. I did not added database triggers.

2026-12-04 - Schema choices beyond the plan:
1. ledger_entries has business_account_id so balances can be summed per account.
2. transactions has provider and provider_reference so reconciliation can match records.
3. A discrepancy points to its correction row because a ledger row cannot be updated later.
4. Added kinds PAYMENT_HOLD, PAYMENT_HOLD_RELEASE and PAYMENT_DEBIT for outbound payments.
5. Money is integer cents. Foreign keys restrict deletes so history is not removed by a cascade.

2026-12-04 - Assumptions:
A1: a deposit is spendable 2 business days after arrival. Real banks vary.
A2: an authorisation holds its full amount and has one clearing. Clearing releases the whole hold and
  posts the settled amount.
A3: full reversals only. Lithic's return is not linked to the purchase, so match on card + amount;
  ambiguous matches go to the ops queue.
A4: an outbound payment is held on submit and posted when the provider reports it completed.
A5: one business per owner, one virtual card, ACH only, USD only.
A6: no fees, interest or overdrafts. Anything over the available amount is declined.
A7: all times are UTC.

2026-12-04 - Left out: multiple clearings per authorisation:
It would change how a hold is released, and the test scenario does not need it. Also left out: disputes,
team cards and spending controls, scheduled payments, KYC, interest and fees etc.