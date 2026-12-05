Evidence:
These files show the two sandbox providers (Increase and Lithic) really calling my deployed app at https://corgi.wiki.gd/ and what the app did with each message. The terminal screenshots were taken on my server. API keys are read from environment variables so no key appears.

These were taken before I reset the demo database for the final run so the row numbers and ids on the live site now differ from the screenshots.

Files & What it shows:
1. [T00-sandbox-calls.txt](T00-sandbox-calls.txt) shows the first two calls I made before I wrote any app code. I simulated a $500 inbound ACH deposit in the Increase sandbox and an $80 card authorisation in the Lithic sandbox.

2. [increase-subscription-and-events.png](increase-subscription-and-events.png) and [increase-subscription-and-events.txt](increase-subscription-and-events.txt) show the Increase webhook subscription I created on 4 December 2026. It’s active and points to https://corgi.wiki.gd/webhooks/increase. Below it are the latest sandbox events from 5 December 2026, including transaction.created, ach_transfer.updated and pending_transaction.updated.

3. [lithic-delivery-attempts.png](lithic-delivery-attempts.png) and [lithic-delivery-attempts.txt](lithic-delivery-attempts.txt) show Lithic’s own log of deliveries to https://corgi.wiki.gd/webhooks/lithic. Lithic marked the latest attempts as SUCCESS and recorded an HTTP 200 for each one. The response body shows what my app sent back, either “applied” or “ignored”.

4. [event-inbox-live-webhooks.png](event-inbox-live-webhooks.png) shows the messages that reached my app’s Event inbox. The Increase message IDs start with sandbox_event_ and the Lithic IDs start with msg_. The inbox shows all three outcomes, “applied”, “ignored” and “duplicate”. One Increase settlement generated several events. My app applied the first and marked the rest as duplicates. You can also see a Lithic message marked “duplicate” at 19:44:07.

5. [reconciliation-list-both-resolved.png](reconciliation-list-both-resolved.png) shows both discrepancies marked “resolved”. Discrepancy #1, “Missing here”, was fixed by ledger row #17. Discrepancy #2, “Amount differs”, was fixed by row #16.

6. [reconciliation-discrepancy-1-missing-deposit.png](reconciliation-discrepancy-1-missing-deposit.png) shows a $25.00 inbound deposit that appeared in the provider’s records as demo_seed_missing_deposit. I couldn’t find a matching entry in our books. The reviewer added $25.00 in ledger row #17 and left a note explaining the correction.

7. [reconciliation-discrepancy-2-amount-differs.png](reconciliation-discrepancy-2-amount-differs.png) shows a card purchase the provider settled for $45.00 under demo_seed_mismatch. Our books showed $42.00 for transaction 5. The reviewer recorded the $3.00 difference as a −$3.00 adjustment in ledger row #16 and left the original rows #13 to #15 untouched.

Two things to know when reading these:
1. The last entry in [lithic-delivery-attempts.txt](lithic-delivery-attempts.txt) is an earlier delivery attempt from 5 December 2026 at 19:28 UTC. It shows FAILED with an HTTP 422 response. I triggered it while testing a refund for an amount that didn’t match any settled purchase. Under my refund rule (assumption A3), the amount has to match exactly one settled purchase. The app recorded the event as “error” and moved no money. The difference then showed up in reconciliation. Later delivery attempts for the same message returned HTTP 200.

2. I added the records labelled demo_seed so I could show what happens when reconciliation finds a difference. Before I ran the demo seeder, all the real provider records matched my books, and reconciliation showed zero differences.

Added after the final reset:
1. [demo scenario.png](demo%20scenario.png) shows the output I got when I ran php artisan demo:scenario on the server. The last line reads “Every step matches the scenario table.”