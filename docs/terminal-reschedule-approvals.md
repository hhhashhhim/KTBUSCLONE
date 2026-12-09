# Terminal reschedule approval

Deploy both `api` and portal `mix`, then run in the API application:

```sh
php artisan migrate --force
php artisan config:clear
php artisan route:clear
```

The API `.env` switch defaults to disabled:

```dotenv
TERMINAL_RESCHEDULE_APPROVAL_ENABLED=false
```

Set it to `true` and clear configuration to require approval for sold tickets. This switch is independent of `TERMINAL_CANCELLATION_APPROVAL_ENABLED`. False retains direct rescheduling with existing booking/reschedule permissions. Unpaid reservations remain direct, like cancellation. Mixed batches containing a sold ticket require approval for the whole batch.

1. In **Terminals → Edit**, enable **Reschedule Allowed** for the requesting user's assigned terminal (the booking terminal selector cannot bypass this permission). New terminal settings default to off.
2. Requesters still need Booking access, Can book ticket and Reschedule seats.
3. In **Roles → Ticketing → Terminal reschedule**, grant **View reschedule request**, **Approve reschedule request**, and/or **Reject reschedule request** to reviewers. The migration enables the new module for companies and company-admin roles; other roles must be explicitly granted access. Sign out/in after changing permissions to refresh the sidebar.
4. Open **Ticketing → Terminal Reschedule**, directly after Terminal Cancellation. Pending/completed status, requesting terminal, request reference and request-date filters are available.

Submitting keeps original tickets, departure times and money unchanged. Destination seats are **not held**. Approval revalidates original ticket identity/fare/customer, target departure, dropped status, bus seat map, overlapping journeys, quota and refund limits. All tickets in a batch move atomically or none do. If a seat becomes occupied or a ticket changes/cancels in the meantime, approval fails and the request remains pending so it can be rejected and submitted again.

The existing reschedule fare-adjustment/refund calculation is retained. Reviewers see original paid amount, proposed fare and refund before approval. This is not a new refund/payment gateway. QR-linked tickets still require Accounts review and cannot be moved here.

Approved/rejected history records who requested, terminal, original and proposed journeys, reason, decision user/time and resulting ticket IDs. Repeating an approval never creates a second ticket. Company boundaries and fresh role permissions are checked server-side.

Disabling the switch does not delete pending requests: approval is blocked while disabled; reviewers can reject them. A direct reschedule while disabled will make an older pending request stale rather than letting it move the same ticket twice.

No tickets are repaired, moved or cancelled by the migration. Migration rollback intentionally refuses to erase audit history; use the environment switch to disable the feature.
