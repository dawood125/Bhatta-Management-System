# M14 — Machines and their drivers (2026-12-13)

## What the client said
- Three drivers are ordinary workers, paid by the month or by the day. When needed they also drive one of the kiln's machines, inside the kiln only.
- Front blade: Rs 2,500 per hour. Bucket trolley: Rs 7,000 per day. 240 machine: Rs 5,000 per day.
- Oil and maintenance come out of that rent and the rest is the driver's.
- On a machine day a **monthly** driver keeps his full salary and also gets the machine money. A **daily** driver gets only the machine money.

## What was built

| Where | What it does |
|---|---|
| **Labour → Categories and rates** | Two new categories: **Driver (monthly)** and **Driver (daily)**. Each driver can have his own rate |
| **Labour → Machines** (new page) | The machines with their rent (per hour or per day) and usual driver; the month's work, oil and maintenance; and what is left for each driver |
| **Record machine work** | Machine, driver, date, hours or days. The rent is worked out and goes to the driver's account (entry MW-…) |
| **Add oil or maintenance** | What the kiln paid, from cash/bank or on credit from a pump. It is taken out of the driver's account (entry MC-…) |
| **Worker's account, settlement, payslip** | Normal pay, machine rent, oil and maintenance, advances: all on one account and paid in one settlement |
| **Munshi's labour form** | Section C: machine work, oil and maintenance |

## How the money works
- Machine work: debit **Machine rent** (account 6500, in the Labour group of the reports), credit the driver's wages account.
- Oil and maintenance: debit the driver's wages account, credit cash/bank or the supplier. It is **not** a kiln expense, because the full rent already is. Example: 4 hours × 2,500 = 10,000 rent; oil 3,000 and maintenance 500 → the driver gets 6,500 and the kiln's cost is 10,000.

## Rules to know
- A daily-paid driver cannot have a daily wage and machine work on the same date. The second one is refused with the reason; reverse the first if it was wrong.
- A daily wage entered for several days at once (for example 6 days) is checked only on its own date. Leave machine days out of the count.
- One machine cannot have more than 24 hours or 1 day on one date, so the same work cannot be entered twice.
- Costs higher than the rent leave the driver owing the difference. It comes out of his next pay.
- Oil the driver bought with his own money is not entered: he already gets the full rent.
- A new rent applies to entries made after the change. Old entries keep theirs, so enter old work before changing the rent.
- To correct an entry, open the driver's account and reverse it.

## After deploying
`deploy.sh` runs the migration and `kiln:defaults`, which adds the two categories and the Machine rent account. Then, on the live system: set the drivers' rates, add the three drivers, and add the three machines.

## Still needed from the client
The three drivers' names, which machine each one drives, and each one's normal pay (monthly or daily, and how much).
