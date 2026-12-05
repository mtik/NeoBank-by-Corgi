Neobank (Track 3) - work trial:

Track chosen: Track 3, Neobank (business banking: fund, spend by card, send a payment, reconcile).
All money is fake. Sandbox providers are used.

Live demo: https://corgi.wiki.gd/

The balance:
Every figure is a sum over an append-only ledger (rows are added, never changed).

Available = posted balance - holds - pending deposits

Known gaps:
- A card purchase above the available balance is declined only by our sandbox console, not by the card network.
- A cancelled or expired card authorisation keeps its hold.
- One clearing per authorisation. Full reversals only.
- Public holidays are not counted in the deposit hold.

Decisions and assumptions:
See "docs/DECISIONS.md"
