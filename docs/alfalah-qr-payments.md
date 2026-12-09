# Bank Alfalah QR counter payments

Implemented against **DQR - API Specification-Updated**, v1.2. Credentials are server-side only. No PDF sample password/key is shipped in application configuration. One merchant and clearing account belong to one configured company.

## Deployment

Pull `api` in the API application and `mix` in the portal application. The portal commit includes development/watch-compiled assets; no production build is required on the host.

In the API directory:

```sh
php artisan migrate --force
php artisan qr:install --company=1 --user=YOUR_EXISTING_ADMIN_USER_ID
php artisan config:clear
php artisan route:clear
```

`qr:install` is idempotent and creates **BANK ALFALAH QR CLEARING** under the company's existing **BANK - CURRENT ACCOUNTS** group plus its Banks entry. It does not invent an IBAN/account number or change another bank account. Bank settlement reconciliation remains an Accounts responsibility.

Securely configure these API `.env` keys with the merchant credentials supplied by the bank. An existing generic payment/JazzCash configuration is not used for this provider.

```dotenv
ALFALAH_QR_ENABLED=false
ALFALAH_QR_ENVIRONMENT=sandbox
ALFALAH_QR_COMPANY_ID=1
ALFALAH_QR_USER_ID=
ALFALAH_QR_PASSWORD=
ALFALAH_QR_HASH_KEY=
ALFALAH_QR_BANK_COMPANY_ID=
ALFALAH_QR_PRODUCT_ID=
ALFALAH_QR_MERCHANT_ID=
ALFALAH_QR_TERMINAL_ID=
ALFALAH_QR_MERCHANT_PAN=
ALFALAH_QR_SCHEME=Raast
ALFALAH_QR_HOLD_MINUTES=15
```

Keep the leading zeroes in the bank Terminal ID. The PDF sample uses `Raast` while its table lists `02`; confirm the provisioned Scheme with the bank. The notification example HMAC was verified to use literal `+` separators. Both APIs use HMAC-SHA256, lowercase hex and ASCII, not an unkeyed SHA256 digest.

Enable only on a sandbox/staging application first. A production Laravel environment rejects sandbox checkout to prevent test payments issuing real tickets. Production requires the production merchant and `ALFALAH_QR_ENVIRONMENT=production`, then `ALFALAH_QR_ENABLED=true`. Clear cached configuration after changing settings. Keep `APP_ENV=production` and `APP_DEBUG=false` on the live API.

The existing Laravel scheduler must run every minute:

```cron
* * * * * cd /absolute/path/to/api.kainattravels.net && php artisan schedule:run >> /dev/null 2>&1
```

Do not add a second scheduler if one already exists. `qr:reconcile` checks unfinished orders even if new QR checkout is disabled. A durable shared cache/lock store is required if running more than one API server.

Ask Bank Alfalah to register the HTTPS push callback:

`https://api.kainattravels.net/api/qr/alfalah/notification`

Allow outbound HTTPS from the API host to `mvisa.bankalfalah.com` for sandbox or `payments.bankalfalah.com` for production. A successful request from Postman on a laptop does not prove that the hosting server can connect.

## How confirmation works

1. Staff select available seats and **Pay with QR — Bank Alfalah**, then **Generate QR & reserve seats**. Existing reservation conversion/rescheduling is deliberately not another QR checkout entry point.
2. The server checks booking permission, company/terminal, current seat fares/availability, discounts and payable amount. It saves an unpaid reservation and an immutable payment reference before contacting the bank. Each request key creates at most one order. No cash sale or paid ticket is created at this point.
3. `GenerateQRString` returning `00` only creates the QR. Both screens say **Waiting for bank confirmation**. Merely scanning or closing the customer screen changes nothing.
4. Customer and staff screens check roughly every 10 seconds. The server uses `SendPOSNotification` with the stored order and merchant details. The scheduled job also checks independently of the browser. The bank push is only a wake-up signal; credentials/amount are checked and the server still verifies independently. The PDF does not specify the push hash construction precisely enough to treat it as proof of payment.
5. Only notification response **string `00`** confirms payment. In one database transaction the system verifies unchanged reservations/amount, overlapping seats, quota and loyalty balance, changes the same tickets to `booked`, applies loyalty points once, and saves the paid time. It does not reprice tickets or change their departure times.
6. The customer screen turns green: **Payment confirmed**. The staff panel shows the same result and offers ticket printing. Printed tickets show **QR — Bank Alfalah** and the payment reference. Repeated notifications/checks do not create another sale or deduct loyalty points twice.

Payment window opens as a separate browser window so a second monitor can be targeted. Automatic placement requires a supporting secure browser and the user's Window Management permission. Unsupported browsers/denied permissions fall back to a normal window that can be moved manually. If pop-ups are blocked, allow them and use **Show QR / status**. This does not affect server-side reconciliation.

## Uncertain/late payments

- Bank timeout/HTTP/auth/hash errors are **not** success and are **not** proof that no payment occurred. Do not charge again. The same saved reference is retained.
- The QR image is hidden at the hold deadline. Reservations are released only after the deadline and an authoritative not-found/failed bank response, not just a network timeout.
- The bank specification has no QR cancellation/expiry API. Hiding the QR cannot revoke a previously photographed code. Late bank success, cancelled/changed seats, a dropped departure, exhausted quota or changed loyalty balance go to **Payment received — needs staff review**. No replacement ticket is silently created and no paid ticket is printed.
- Expired orders continue checking periodically for seven days. Queries cover the original order date and the current Pakistan date to handle crossing midnight. If payment occurred on a different earlier date while reconciliation was unavailable, Accounts must reconcile that date with the bank; do not assume not-found means the customer was never debited.
- QR cancellation/refund/rescheduling is blocked in the existing cash workflow: the supplied specification contains no refund API. Accounts must confirm any refund with the bank and arrange a controlled review of the linked seats. There is no “mark paid” bypass in the portal.

Read-only audit and retry commands:

```sh
php artisan qr:payments --company=1
php artisan qr:payments --company=1 --status=paid_needs_review
php artisan qr:reconcile --id=PAYMENT_ID
```

Commands expose payment references/status, not bank credentials, CNIC or passenger contact details. Share the payment ID/order, bank code and review reason when reporting problems. Do not share `.env` or credentials.

## Cash / QR reporting and accounting

- Tickets retain `payment_method=qr` and `qr_payment_id`; cash checkout writes `cash` for offline terminals. Legacy offline tickets with a null method remain classified as cash. Online-terminal transactions are not folded into the Cash filter.
- Terminal Sales and Advance Sales have **All / Cash / QR** filters, including their printouts. Pending reservations are not confirmed sales; the Terminal report can still include them when explicitly requested for audit.
- Terminal invoices subtract QR receipts from **Cash On Bus** and show the QR bank amount separately.
- Closing defaults place QR receipts in Bank received, not Cash received. The API rejects closing a terminal row with Bank received below its confirmed QR receipts.
- At the existing account-closing posting stage, QR ticket amounts debit the company's QR clearing head and credit the terminal sale head. They are removed from the driver's cash posting. These are closing journals, not an extra immediate receipt, avoiding double-posting when the trip closes. Normal cash/commission/ELT logic is otherwise retained.

## Verification before live enablement

Automated tests cover bank payload/hash ordering, immutable amount/time, generation-vs-payment success, duplicate confirmation, start idempotency, rollback on changed amounts, timeouts, expiry/late success, drop review, callback spoofing, ownership, cash filters, and browser popup/status behavior. They use a fake bank, not real funds.

Still required in the merchant sandbox: generate a valid QR, pay through the bank's approved test mechanism, confirm both pull and push behavior, test failed/late cases, verify exact decimal amount/Scheme, and reconcile the bank clearing totals with Accounts. Production credentials and real payment success cannot be established from the PDF examples alone.
