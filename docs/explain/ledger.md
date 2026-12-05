Ledger and balances

What it does:
The ledger is the permanent list of every money movement. A new row is added for each movement and no row is ever changed or deleted. The three numbers on the owner's screen (posted balance, holds, pending deposits) and the available amount are always worked out by adding up ledger rows. Nothing is stored as a balance.

Where the code is:
1. "app/Models/LedgerEntry.php": one ledger row. It refuses update and delete.
2. "app/Services/LedgerService.php": "balances()" adds the rows; "rowsBehind()" lists the rows behind each number.
3. The owner screens in "app/Http/Controllers/Owner/" (dashboard, calculation, transaction) show those numbers.
4. The "DemoClock" model supplies "now", so a pending deposit can become available when the demo clock moves.

How I tested it:
1. Unit tests reproduce the scenario table with hand-made rows: $500, then $420, then $435, then $500.
2. "OwnerDashboardTest": the numbers equal the service, and the rows behind a number add up to it.
3. A test proves an update or delete of a ledger row throws.
4. By hand on the live site: opened "How is this calculated?" after each scenario step.
5. "php artisan demo:scenario" checks every number against the scenario table.
