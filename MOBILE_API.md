# Kainat Travels Passenger Mobile API

Base path: `/api/mobile/v1`

The mobile API is isolated from the staff-facing `/api/web/v1` routes. Full passenger tokens are issued to verified `PassengerAccount` records; temporary signup tokens belong to `PendingPassengerRegistration`. Both types are rejected by staff authentication middleware. `MOBILE_COMPANY_ID`, `MOBILE_TERMINAL_ID`, and `MOBILE_BOOKING_USER_ID` must all point to records in the same company.

## Mobile booking hardening (29 October 2026)

Mobile bookings preserve existing shared customer name/contact records when a
passenger supplies a matching CNIC. Submitted passenger details stay in the
consumed mobile quote, linked to its invoice by the new nullable, unique
`mobile_booking_quotes.invoice_id` column. New booking creation requires the
`2026_10_29_000001_link_mobile_booking_snapshots.php` migration. Creation and
history responses keep the same passenger fields, read from the booking snapshot;
changing a shared customer later does not expose those changes through a new
mobile booking. History created before this migration retains its existing
customer-backed presentation. This change does not repair earlier customer edits.

The default mobile allowances are 20 seats/day, 100 seats/month, and two active
unpaid reservations per account. `MOBILE_DAILY_SEAT_LIMIT`,
`MOBILE_MONTHLY_SEAT_LIMIT` and `MOBILE_MAXIMUM_PENDING_RESERVATIONS` configure
these defaults; existing numeric company/passenger overrides remain effective.
A null company limit now inherits the environment default. Daily/monthly counts
use existing Pakistan-calendar usage accounting; cancellation does not reset them.
The unpaid limit considers only that account/company's undeleted invoices with
active, nondeleted reservation tickets dated today or later. It is checked both
when quoting and inside the booking transaction while holding the account lock.
Paying/issuing or cancelling reservations releases unpaid reservation slots.

Exhausted daily/monthly allowances return the existing 403 mobile error envelope.
The unpaid reservation limit returns 409 with a passenger-facing message. These
controls are server-authoritative; Flutter should display the API error message.
No Flutter fare, wallet, payment, or seat-authority logic is added.

`mobile:prune-booking-quotes` runs daily through the existing scheduler. It removes
only unused quotes expired for over one day. Consumed booking snapshots are kept.

## Registration security (21 October 2026)

Registration stores submitted details and a password hash in the separate
`pending_passenger_registrations` table. It never exposes, creates, links or changes
an ERP customer before successful OTP verification, and creates no passenger
account at that stage. Phone numbers are normalized to `923xxxxxxxxx`; existing
accounts are checked using equivalent Pakistani formats within the same company.
Independent pending attempts may share a number: one attempt cannot change another
attempt's password/code or prevent the number's owner from starting their own signup.

The 201 response keeps `data.token` and `data.passenger` for client compatibility,
but this is a **verification-only token**, with `registration:verify` ability.
The passenger object contains only submitted name/mobile/email, a temporary ID,
`cnic: null`, and `mobile_verified: false`. Its ID is not a passenger-account ID.
`registration_expires_at` is also returned. Allowed authenticated operations are:

- `GET /auth/session`: returns `{passenger, verification_pending}` for restoring
  both pending and verified sessions without reading a pending customer's profile.
- `POST /auth/resend-otp` and `POST /auth/verify-otp` (`code`, six digits).
- `POST /auth/logout`: revokes the current token.
- `DELETE /auth/registration`: cancels only this temporary signup and its tokens.

All other protected mobile endpoints reject pending and legacy unverified accounts
with 403, regardless of token abilities. A passenger from another company or an ERP
user cannot use these mobile routes. Legacy unverified accounts can resume OTP via
login/session; their responses hide customer name/CNIC. They are never auto-deleted.

Successful verification atomically creates/links the customer, creates a verified
passenger account, deletes this pending registration and its tokens, and returns
`{passenger, token, verification_pending: false}`. **Flutter must persist the new
token before navigating to the app.** Legacy account verification also revokes
every old token and returns a new one. Existing customer name/CNIC are preserved
when linking. A competing signup cannot overwrite an account already completed.

Codes expire after `MOBILE_OTP_TTL_MINUTES` (default 10). Five wrong codes invalidate
the pending code. A resend replaces it; shared phone/company attempt limits persist
across resends, IPs and independent signup attempts. Provider delivery failure keeps
only a restricted pending registration, allowing resend. A registration expires
after `MOBILE_REGISTRATION_TTL_HOURS` (default 24); requests reject it immediately
even when the scheduler is stopped. The existing Sanctum token TTL can expire sooner.

`mobile:prune-pending-registrations` runs hourly through Laravel's scheduler and
removes only expired temporary rows and their tokens. It never deletes customer,
passenger-account, invoice, ticket, payment or loyalty records.

Deploy migration `2026_10_21_000009_create_pending_passenger_registrations.php`
and these backend files together, then release the matching Flutter token/session
changes. Old apps do not save the replacement verification token and must be updated.
The schema migration creates a table only; it does not erase historical accounts.

Signup database failures (including a missing pending-registration table or token
storage failure) and unexpected exceptions are reported server-side and return
HTTP 500 with the standard `Something went wrong. Please try again.` error
envelope, even with debug enabled. SQLSTATE strings are never used as HTTP status
codes, and database details are not returned as OTP delivery messages. Intentional
4xx business failures keep their status/message; handled OTP delivery failures
still return 201 with a verification-only token and `verification_delivery_sent: false`.

## Public endpoints

- `GET /app/config`
- `POST /auth/register`
- `POST /auth/login`
- `POST /auth/forgot-password`
- `POST /auth/verify-reset-otp`
- `POST /auth/reset-password`

### Android and iOS release policies

`GET /api/mobile/v1/app/config?platform=android` and `?platform=ios` return
the requesting platform's `latest_version`, `minimum_supported_version` and
`force_update`. The response keeps the same field names and both store URL
keys. The installed version is compared numerically with the minimum, and
also with the latest when `force_update` is true. Equal or newer versions pass.

Omitting the query parameter selects Android for passenger releases distributed
before platform reporting. Explicit empty, malformed or unsupported platforms
receive the previous shared configuration. The mobile server chooses the
company from its configured company ID.

Until a staff member saves that company's first policy for a platform, that
platform inherits the existing shared settings and mobile environment defaults.
For Android this includes any existing `MOBILE_ANDROID_REQUIRED_VERSION`
minimum with a valid HTTPS store link. The first portal save replaces the
entire policy for that platform, including its URL and any inherited minimum.
This makes lowering the minimum for a rollback effective on the next check.
An empty release-policy table preserves the previous responses.

`GET /app/config` also returns `server_time` (ISO-8601 with offset), `server_date`
(`YYYY-MM-DD`) and `timezone` (`Asia/Karachi`). All three come from one server-clock
snapshot per request. This public endpoint uses the usual success/error envelope,
needs no passenger token, and sends `Cache-Control: no-store, private` so calendars
do not reuse a cached day. The Flutter departure calendar uses `server_date` for
its default day, today marker and first selectable day, refreshing before opening
the picker or submitting a search. Missing/unavailable server dates show retry UI;
the device clock is never a fallback. These are additive fields; no migration or
booking-rule change is required.

### Social links

The public `GET /api/mobile/v1/app/config?platform=ios` or `?platform=android`
response includes an ordered `data.social_links` array. Each item has a
`channel` and an external HTTPS `url`, for example
`{"channel":"instagram","url":"https://www.instagram.com/example"}`.
Channels appear in Facebook, Instagram, YouTube, TikTok, then store-review
order. The store key is `app_store` on iOS and `google_play` on Android.
An omitted platform selects Android. An unrecognized platform gets only social networks.

The mobile server selects its configured company and publishes only enabled
destinations. An unconfigured company or a database awaiting the migration returns
`[]`. Existing app-config headers, authentication and error handling apply.
Install `2026_12_10_000002_create_mobile_app_social_links_table.php` on the
shared database, then enable destinations under **Mobile App → App Settings → Socials**
in the ERP portal. Every link starts hidden.

## Authenticated passenger endpoints

- `POST /auth/logout`
- `POST /auth/resend-otp`
- `POST /auth/verify-otp`
- `GET|PUT /profile`
- `GET|POST /saved-passengers`
- `PUT|DELETE /saved-passengers/{savedPassenger}`
- `GET /cities`
- `GET /destinations?origin_id={id}`
- `GET /schedules?origin_id={id}&destination_id={id}&date=YYYY-MM-DD`
- `GET /schedules/{scheduleDetail}/seats?origin_id={id}&destination_id={id}&date=YYYY-MM-DD`
- `POST /bookings/quote`
- `POST /bookings`
- `GET /bookings?page=1&per_page=20` (`per_page` is capped at 50)
- `GET /bookings/{invoice}`
- `GET /notifications`
- `GET /fleet`
- `GET /wallet`

All successful mobile responses use:

```json
{"success":true,"message":"...","data":{},"errors":null}
```

Validation failures use the same envelope with status `422` and field errors.

## Estimated journey times (23 October 2026)

Authenticated `GET /schedules` now populates the existing nullable `arrival_at`
field using the ERP city-pair `fare_tables.time_difference`, the same journey-time
source used by the existing booking API. The first live tariff row for the mobile
company and requested origin/destination supplies the duration, independent of the
selected seat class. It reuses the search's already-loaded tariff rows, without
additional per-schedule queries. Terminal booking-window offsets are not journey
times and are not used here.

The duration accepts positive `H:mm`/`HH:mm` values (hours can exceed 23), with
optional seconds. Arrival is the segment's actual `departure_date` and
`departure_time` plus that duration, including overnight or multi-day rollover.
Both timestamps use the existing application-local `YYYY-MM-DDTHH:mm:ss` format.
Missing, zero, negative or malformed duration values leave `arrival_at: null`.
No time is guessed and no fares, schedules, availability or booking rules change.

The app labels arrival “Estimated”, marks arrivals on later dates, and rounds the
displayed journey duration to the nearest 30 minutes (positive journeys under 15
minutes display 30 minutes). The API retains the unrounded arrival timestamp.
Deploy `app/Services/Mobile/MobileTravelService.php` from `mobile-backend` before
expecting times to appear in the mobile app. No migration is required; city pairs
without configured journey times need those values entered through the ERP.

## Mobile authentication limits

Mobile authentication routes have dedicated limits in addition to the existing
general API limit. Staff, website and ERP authentication routes are unchanged.

| Routes | Account budget | IP budget |
| --- | --- | --- |
| `POST /auth/login` | 5/minute | 20/minute |
| `POST /auth/register`, `/auth/forgot-password`, `/auth/resend-otp` | Shared 3/minute and 10/hour | Shared 10/minute |
| `POST /auth/verify-otp`, `/auth/verify-reset-otp` | Shared 5/10 minutes | Shared 30/minute |
| `POST /auth/reset-password` | 5/minute | 20/minute |

Account keys include company and digits-only mobile number and are hashed before
being used in the cache. The authenticated passenger's number is used for signup
verification/resend. Changing IP, formatting a number differently, requesting a
new code, or switching between signup and password-reset verification does not
reset the account attempt budget. Validation failures also count. Limit storage
must be persistent and shared between application instances; do not use the array
cache outside tests. The existing API limit remains unchanged.

An exceeded mobile auth budget returns HTTP `429` with `Retry-After` and the
existing JSON envelope: `success: false`, `data: null`, empty `errors`, and a
passenger-facing message containing the retry delay. No new request fields or
database migration are required. Clear route/config caches during deployment.

Public support phone and email default to `+923111777333` and
`info@kainattravels.com`, as published on the
[official contact page](https://www.kainattravels.com/contact) on 19 October 2026.
Company configuration and `MOBILE_SUPPORT_*` environment values can override them.
WhatsApp and store URLs need approved values; no number or store identity is
inferred. Do not enable a mandatory update before verifying its store link.

New booking payment methods are `counter` and `bank_alfalah`, when configured and
available. JazzCash is excluded even from company overrides. `POST /bookings`
rejects `payment_method: jazzcash` with HTTP 422 before creating a reservation.
Existing JazzCash booking details, callbacks and verification remain supported;
see `MOBILE_PAYMENTS.md`.

Files changed for the 19 October 2026 local readiness work, all on
`mobile-backend` in `KTBUSCLONE-mobile-backend`:

- `app/Providers/RouteServiceProvider.php`, `routes/api/mobile.php`:
  mobile authentication limits and their 429 response.
- `app/Services/Mobile/MobileBookingService.php`: excludes new JazzCash bookings.
- `config/mobile.php`, `.env.example`: support defaults and supported method setup.
- `tests/Feature/MobileAuthRateLimitTest.php`,
  `tests/Feature/MobileSchedulingRulesTest.php`: abuse limits, supported new
  payments and compatibility with old JazzCash reservations.
- `MOBILE_API.md`, `MOBILE_PAYMENTS.md`, `MOBILE_DEPLOYMENT.md`: contract and
  deployment documentation. No migration, commit, push or deployment is included.

Booking quote, creation, list and detail endpoints preserve intentional business-error messages and their 4xx statuses (for example, expired quotes and unavailable seats). Database errors and unexpected failures are reported through Laravel's server-side exception logger and return HTTP `500` with `{"success":false,"message":"Something went wrong. Please try again.","data":null,"errors":{}}`, regardless of `APP_DEBUG`. Intentional service failures with a 5xx status retain that status but use the same generic message and are also reported. SQL, bindings, passenger details and stack traces are never included in these booking error responses. This change requires backend deployment only; no migration or Flutter change is required.

## City dropdowns

The authenticated `GET /cities?include_destinations=1` returns the same origin
list with a `destinations` array of unique, alphabetized `{id, name}` entries
on each origin. An empty array means that origin has no different reachable city.
The pair list uses the same terminal and schedule visibility rules as the two
individual lookups. Older clients can continue requesting the flat list.

`GET /cities` returns only non-hidden company cities with at least one upcoming
departure available to the mobile terminal. `GET /destinations?origin_id={id}`
returns only cities reached by an upcoming schedule from that origin. A route fare
or a visible city alone no longer makes a dropdown entry. Intermediate stops are
included when they have a matching schedule-detail segment.

Both endpoints reuse schedule search's company, soft-delete, city/schedule/route
visibility, mobile-terminal permission, online route assignment, city-pair online
visibility, dropped-run and advance-booking date rules. Departures already reached
or passed are excluded in the application timezone. Dropped runs use schedule date,
including overnight segments. Cities stay listed while any eligible run remains.

These lists span upcoming dates within the terminal's advance-booking limit; they
do not take the travel date. An active scheduled service can remain listed before
its booking-opening time or when seats sell out. Date-specific search, seats and
booking still check their existing booking-opening, fare, quota and seat rules.

The request, passenger authentication, `{id, name}` entries, alphabetical order and
response envelope are unchanged. No matches returns `data: []`. Invalid mobile
terminal configuration returns `503`, as for schedule search. Deploy both mobile
service files together. The city catalog narrows schedule segments to the booking
window and selected origin before checking visibility, using the existing ERP schema.

The lookup uses a terminal validation query plus a city query with an eligible-city
ID subquery. The matching IDs stay inside SQL, with no per-city schedule query.
It does not fetch schedules into PHP, compute fares/seats, make one API call per
city, or cache stale ERP visibility. Regression tests cover filtering and constant
query counts as the catalog grows.

Local synthetic benchmark on 2026-09-21: SQLite in memory with the repository's
schedule/visibility indexes, 102 cities and 8,001 schedule-detail rows (including
90 days of historical runs). After one warm-up and seven measured calls, median
service times were 4.53 ms for cities and 3.66 ms for destinations, returning 41
entries each. The previous unfiltered lookups took 0.67 ms and 0.97 ms, returning
102 and 101 entries. Each filtered lookup uses two queries independent of the
number of cities/runs. These figures measure local service overhead, not deployed
MySQL or phone/network latency.

## Midway quotas and special reused-seat fares (7 November 2026)

Mobile search, seat lookup, quoting, reservation creation and online payment
confirmation now read the ERP schedule quota configuration. The mobile adapter
is aligned with `ScheduleQuotaService` and `ScheduleQuotaDiscountService` in the
read-only `source/api` reference at `56f9448d8f4b3f8363d23dd9598c7aee1d5a9177`.

- `schedules.intermediate_quota = null` disables this quota. Zero allows no new
  midway seats before the run's starting-city departure; already counted seats
  remain reusable on non-overlapping journey segments.
- Usage counts distinct, normalized seat numbers with active **paid/booked**
  midway tickets across all terminals for the same company, schedule and run
  date. Reservations, cancellations and deleted tickets do not consume this
  paid-seat quota. Overlapping reservations still block seat availability.
- `schedules.quota_exempt_routes` contains directional city pairs. A matching
  pair, a full-route journey, or the starting-city departure having occurred
  removes the midway cap. This does not grant a discount or bypass the separate
  online quota, terminal permissions, allowed seats or overlapping bookings.
- A special fare requires a configured schedule quota, an available reused
  seat, and an active percentage in `schedule_quota_terminal_discounts` for the
  configured mobile company, schedule and selling terminal. Paid midway seats
  sold after departure can also qualify for reuse.
- Apply the ordinary ERP fare adjustments first, then the quota percentage.
  Round the **payable seat fare** to the nearest Rs. 100 using half-up rounding,
  without increasing the pre-quota fare or reducing it below zero. A seat is
  marked special only when this produces an actual saving. Wallet redemption
  applies afterward.

Existing methods, URLs, headers and authentication are unchanged. No client
discount, percentage, quota eligibility or payable price is accepted as authority.
### Available special-seat count (8 November 2026)

Authenticated `GET /schedules?origin_id={id}&destination_id={id}&date=YYYY-MM-DD`
adds integer `available_special_seats` to each schedule. It counts available seats
with a positive quota saving for this exact journey, date and mobile selling
terminal, using the same pricing/rounding and eligibility rules as the seat map.
Booked, unavailable, non-reusable and zero-saving seats do not count. The count
is capped by the remaining online quota and never exceeds `available_seats`.
Ordinary schedule/terminal discounts alone do not qualify.

For example, `available_seats: 20, available_special_seats: 3` means three of
the twenty available seats have a special quota fare. Clients should display
the special count only when positive, default a missing field to zero for older
servers, and refresh the seat map before selection. Counts are a snapshot, not
a reservation. The existing method, authentication, validation and error envelope
are unchanged; no database migration is required. Search uses its existing
batched data, with no per-schedule or per-seat database queries added.

`GET /schedules/{schedule_detail_id}/seats` adds:

| Field | Type | Meaning |
| --- | --- | --- |
| `seats[].is_special` | boolean | An applied special quota saving exists on this available seat |
| `seats[].quota_discount` | number | Effective saving after quota rounding; included in `discount` |
| `seats[].quota_discount_percentage` | number | Configured percentage when a saving applies, otherwise zero |
| `seats[].fare_before_quota_discount` | number | Ordinary adjusted fare before the special saving |
| `seats[].quota_reuse` | boolean | This available seat reuses an already counted paid midway seat |
| `midway_quota` | object or null | `restricted` boolean and `remaining` number of new distinct seats allowed |

`price` is the final seat fare. `maximum_selectable_seats` and search
`available_seats` account for the midway cap and available reusable seats, as well
as the online quota. The server also validates the selected mix: a maximum of two
seats may mean one reusable seat plus one new seat, not two new seats. A stale or
invalid selection returns the existing mobile error envelope with `409`; refresh
availability and quote again. Search `fares[]` remain ordinary class fares; a
seat-specific offer is confirmed on the seat map.

`POST /bookings/quote` adds numeric `quota_discount`, which is **already included
in `discount`**. The total formula below is unchanged. A client may show separate
regular and special discount rows by splitting that reported discount; it must
not subtract `quota_discount` from the total again. Older clients receive the
correct final prices and total without needing the new display fields.

Reservation creation acquires the existing cache lock plus the ERP schedule row
lock and rechecks current seats, quota and saving. Tickets store the pre-quota
fare in `seat_fare`, quota saving plus wallet deduction in `discount`, and the
quota saving separately in `quota_discount` for audit. Therefore existing invoice
and payment calculations (`seat_fare - discount`) remain correct.

Online payment confirmation rechecks the paid-seat quota, conflicts and continued
special-fare eligibility under the schedule row lock. If money is received after
eligibility is lost, the existing `review_required` workflow releases the
reservation, returns applicable wallet points, records an audit event and issues
no confirmed QR. The server never silently increases the charged amount.
Branch/counter confirmation continues through the existing ERP confirmation
workflow and depends on that system's quota enforcement being deployed.

Install `2026_11_07_000001_support_mobile_schedule_quota_rules.php` before rollout.
It adds missing shared ERP schema only and preserves existing settings. It does
not enable quotas, invent percentages, or convert old per-user discount settings;
legacy per-user assignments must use the ERP's terminal-discount migration.
An active quota discount without the ticket audit column returns `503`.

## Fare adjustments and quote breakdown

Mobile fares follow the existing ERP `BookingController::selected` seat-price
calculation and `seatFareIsWrong` booking validator. These ERP files and the
legacy online controllers remain unchanged. `MobileFareCalculator` mirrors their
calculation; regression tests compare mobile search, seats, quotes and bookings
against the original, independent ERP validator.

Eligibility and lookup criteria:

- Base fare: company, departure city, destination city and the seat's fare class
  from `fare_tables`. ERP casts the base fare to whole rupees.
- Fare table: the city-pair tariff must cover all company fare classes, and classes
  used by the selected bus must exist and be active, as in the ERP seat picker.
- Schedule discount: the schedule's `discount_id`, active, with an assignment to
  the selling terminal. Mobile uses `MOBILE_TERMINAL_ID` for that terminal.
- Terminal discount: the selling terminal and schedule route must match, and
  the travel/departure date must be within `start_date` and `end_date`, inclusive.
- Surcharge: the schedule's `surcharge_id` must refer to an active surcharge.
  ERP does not require a discount-terminal assignment for a surcharge.
- Soft-deleted fare/adjustment records are excluded by the existing models.

ERP calculation order:

1. Start with the original integer base fare.
2. Apply an eligible schedule discount. Percentage: subtract a percentage of the
   original fare and round to whole rupees. Flat: subtract the integer flat value.
3. Subtract any eligible terminal discount, as a percentage of the original fare.
4. If an active schedule surcharge exists, **replace the discounted result with
   original fare plus surcharge**. A percentage surcharge is calculated from the
   original fare and rounded to whole rupees. A flat surcharge uses its stored
   amount. This precedence also applies to an active zero-value surcharge.
5. If the resulting fare differs from the original, apply ERP `customRound`
   (round to whole rupees, then the nearest Rs. 50). Otherwise preserve the fare.

For a Rs. 2,500 base fare, a 10% schedule discount gives Rs. 2,250. With an
additional 5% terminal discount and no surcharge, the pre-rounding fare is
Rs. 2,125 and the payable seat fare is Rs. 2,150. If a Rs. 100 active surcharge is
assigned, the ERP seat fare is Rs. 2,600; those discounts do not reduce it.

Legacy online **search cards** historically combine adjustments differently from
the ERP seat picker/booking validator. Mobile consistently uses the latter's
bookable fare for its own search, seat selection and checkout. This does not
change the existing website, ERP or partner API behavior.

`GET /schedules` fare entries retain `original_amount` and `amount`, and add
`discount`, `surcharge` and signed `rounding_adjustment`. Seat entries retain
`price` and add `base_fare`, `discount`, `surcharge` and `rounding_adjustment`.
`POST /bookings/quote` keeps its existing request/authentication and adds numeric
`surcharge` and signed `rounding_adjustment` to `data`. The breakdown reports only
effective adjustments, so `discount` is zero while a surcharge takes precedence.
ERP's intermediate rounding is reflected in each effective adjustment. The final
rounding line reconciles those monetary components to the actual seat fare.

```
total = base_fare - discount + surcharge + rounding_adjustment
        + taxes + fees - wallet_deduction
```

Each selected seat is calculated/rounded independently before totals are summed.
Existing mobile wallet redemption applies afterward. Flutter displays the server
components and total, without reproducing these rules. A negative ERP result is
rejected with HTTP `422` rather than silently changed into a free mobile booking.

The existing quote JSON payload stores the breakdown; no migration is needed.
Booking rechecks current seat prices under its existing lock; a changed fare
returns HTTP `409` and requires a fresh quote. An old quote calculated with stacked
discounts and surcharge is rejected if it no longer matches the ERP fare.
Payment amounts come from the stored, revalidated server quote. Deploy the mobile
backend correction before releasing the Flutter breakdown display. Older clients
continue to use the server total and ignore new fields.

Regression tests cover original ERP validator parity, surcharge precedence
(including zero), flat/percentage calculations and intermediate rounding,
terminal/date/active/deleted-record criteria, class eligibility, complete tariffs,
mixed classes, stale quotes, wallet order and gateway amount. Run:

```bash
php artisan test --filter='MobileSchedulingRulesTest|MobileApiContractTest'
```


## Payment expiry storage

`payment.expires_at` remains an ISO-8601 deadline with a timezone offset. Status
checks and checkout updates must not move that deadline. When an online booking
is created, the backend uses the mobile terminal's `reservation_cancel` value in
minutes. A setting of 120 requires more than two hours until boarding and gives
the customer a full two-hour hold. With zero or null, checkout ends at boarding.
The signed checkout URL and the app countdown use the same stored deadline.

Terminal changes apply to new bookings. Existing payments retain their saved
deadlines. The separate ten-minute fare quote does not reserve seats.

Legacy MySQL/MariaDB can assign `ON UPDATE CURRENT_TIMESTAMP` to the first
non-null TIMESTAMP column. On affected installations, updating `checked_at`
overwrites `expires_at` and prematurely expires the booking. Migration
`2026_09_17_000011_fix_mobile_payment_expiry_column.php` changes it to a non-null
DATETIME with no automatic default or update. Existing stored values and payment
statuses are preserved; expired payments and released seats are not revived.
New installations use DATETIME from the initial payment migration. No Flutter
rebuild or API contract change is needed.

## Seat map booked gender

The authenticated `GET /api/mobile/v1/schedules/{scheduleDetail}/seats` endpoint
keeps its existing `origin_id`, `destination_id`, and `date` query parameters,
Bearer authentication, response envelope, and validation/error formats. Each
`data.seats[]` item now includes `booked_gender`: `male`, `female`, or `null`.
It comes from the existing overlapping ERP ticket for the requested journey
(`tickets.gender`: `1 = male`, `0 = female`). Available/unavailable seats without
a ticket and unrecognized or missing ticket genders return `null`. Cancelled
and deleted tickets remain excluded by the existing availability query.

`status` stays `booked` for occupied seats; availability, online quotas, and
booking validation are unchanged. `gender_restriction` remains the separate
seat-map restriction and must not be interpreted as the booked passenger's gender.
No passenger names, contact details, or identification fields are added.

The Flutter seat picker uses blue for male bookings, pink for female bookings,
and neutral grey for occupied seats with unknown gender. Deploy
`app/Services/Mobile/MobileTravelService.php` and the matching Flutter build to
enable these colours. No database migration is required. Older app builds ignore
the added field; newer app builds retain the neutral fallback on older APIs.

## Booking passenger gender

Booking quote requests accept `passengers.*.gender` as `male` or `female`. The
mobile backend converts these labels to the existing ERP ticket codes (`male = 1`,
`female = 0`) before creating tickets and their advance/partial history records.
Booking creation, detail and list responses return the text labels to mobile clients.
Unrecognized legacy ticket codes are returned as `null`, not assigned a gender.

The ERP ticket contract has no verified code for `other`. Booking quotes using it
return a field validation error (`422`); old persisted quotes using it are also
rejected at booking creation with `422`, with no booking records committed. Profile
and saved-passenger gender fields remain unchanged. Supporting `other` in bookings
requires an agreed ERP representation and corresponding backend integration.

Deploy `app/Services/Mobile/MobileBookingService.php` and
`app/Http/Requests/Mobile/QuoteBookingRequest.php` for this fix. No database migration
or Flutter rebuild is required. Regression tests use integer gender columns and
SQLite insert guards to reproduce the production MySQL type constraint.

## Schedule search performance

Authenticated clients may call `GET /schedules?prepare_date=1&date=YYYY-MM-DD` when the destination picker opens. It accepts the same boarding date as search and returns the standard success envelope with null data. Regular searches also prepare on demand. A private 30-second file cache holds candidate segment IDs by company, boarding day and city pair. Search rechecks the live segment, visibility, fare, seats, and cancellations, and includes newly appended IDs. An existing segment moved into a different journey can take up to 30 seconds to enter its new list. Busy or unavailable caches use the live lookup. Direct seat lookup and booking use the selected ID independently.

The schedule list first selects the company's segments for the requested origin, destination, and boarding date. It applies ERP visibility rules to that smaller result. The segment ID distinguishes separate departures, including overnight runs. Direct seat and booking lookups filter by the selected segment's primary key. This PHP query change uses the existing schema.

`GET /schedules` keeps the same request, authentication, response fields, and ERP eligibility rules. Search now loads shared booking-window settings, fares, adjustments, terminal restrictions, and tickets in batches using `MobileSearchData`. The helper exists only within one `schedules()` call; it is not a cross-request cache. Seat lookup, quote, and booking validation still read current data independently.

Ticket batches are scoped to company and exact schedule/date pairs. Cancelled and soft-deleted tickets remain excluded. The same fresh ticket collection supplies journey-overlap checks and the run-wide online quota. Search counts seats using the same eligibility loop as the full seat layout, without constructing all seat response objects. Comparisons on the ERP's DATE columns (`departure_date`, `schedule_date`) use direct comparisons so existing indexes can be used without wrapping columns in `DATE()`.

Local benchmark on 2026-09-12: 20 matching buses, one fare class, SQLite in memory, one warm-up plus five measured service calls. Before: 188 queries and 24.30 ms median. After the final change: 17 queries and 7.53 ms median (91% fewer queries, approximately 3.2 times faster). This measures service overhead, not network latency, production MySQL performance, or phone loading time. The configured command-line local MySQL database was unavailable (`Unknown database`), so no live-database latency claim or index migration is made.

Regression coverage includes bounded query counts with 20 buses, multiple fare classes and adjustments, booking windows, exact overnight runs, company isolation, cancelled/deleted tickets, journey overlap, quotas, and changes between repeated calls on the same service instance. Run the focused suite with:

```bash
php vendor/bin/phpunit --do-not-cache-result tests/Feature/MobileSchedulingRulesTest.php
```

The scheduling suite creates its own disposable SQLite in-memory connection; it does not run legacy ERP migrations against the configured database. Deployment requires only the updated backend PHP files; the Flutter API contract is unchanged.

## ERP scheduling and online-booking rules

`MobileSchedulePolicy` reads the existing ERP tables on every request. It is used by schedule search and direct seat lookup; quoting and booking creation use that same seat lookup. Booking creation rechecks eligibility, seats, fares, and the remaining online quota inside the existing `stayLock:{schedule_id}` lock and database transaction. A quote does not reserve a seat or exempt a passenger from subsequent ERP changes.

- `MOBILE_TERMINAL_ID` must identify a non-hidden, non-deleted **online terminal** in `MOBILE_COMPANY_ID`. Mobile tickets then consume the ERP's online quota and retain online-terminal reporting attribution. Missing, hidden, foreign-company, or non-online terminals return `503`.
- `MOBILE_BOOKING_USER_ID` must identify a non-hidden service user in the same company. Its existing `check_booking_minutes` setting controls the ERP booking-opening window described below.
- Schedule permission requires an active `schedule_terminal_visibilities` row with `visibility = 1` for this company and terminal. No permitted schedules means no results.
- Hidden/deleted cities, schedules, and routes cannot be booked. Dropped runs are excluded using the company, schedule ID, and **schedule date**, including for journeys whose departure date differs from the run's first departure date.
- A matching `terminal_visibilities.online_visibilty = 1` blocks that route's origin/destination pair online. The inverted flag and its spelling are inherited from ERP; `0` permits online visibility. Physical-counter visibility does not grant mobile access.
- Where company-specific `route_online_terminals` assignments exist, the mobile terminal must be assigned. A route without assignments keeps the existing online API's unrestricted-terminal behavior, subject to all other rules.
- `terminals.advance_booking` sets an exclusive upper date of `today + advance_booking`. A value of `1` allows today only. A null value leaves the upper date open. The city catalog includes upcoming services within this range, using the passenger's boarding date and time in `Asia/Karachi`.
- Mobile schedule search, seat lookup, quotes and new bookings require `boarding time > now + reservation_cancel minutes`. The API reads the mobile terminal's current setting and uses the requested segment's `departure_date` and `departure_time`, including when the bus started the previous day. At 14:00 with a 60-minute setting, 14:30 and 15:00 are hidden. Departures at 15:30 and 16:30 remain eligible. Zero or null requires only a future departure.
- The cutoff applies even when `check_booking_minutes` is off. A prepared search or an unexpired quote cannot bypass it. Booking creation checks again under the schedule lock, including mobile reservations payable at a branch. Existing bookings retain their stored deadlines.
- When the service user's `check_booking_minutes` is enabled and the city pair has a non-negative `booking_minutes`, sales open at departure time plus the mobile terminal's route-specific `terminal_time_differences.time_difference`, minus `booking_minutes`. This is an **opening window**, not a pre-departure closing cutoff. The boundary uses the Laravel application timezone.
- Terminal `available_seats` and route `online_seat_choices` restrict selectable seats. Search counts use those restrictions as well as occupied seats.
- For city pairs with `limited_seats.limited_seat = 1`, the remaining quota is the route's `online_seats` minus active online tickets for the entire run, across online terminals and city pairs. Cancelled/deleted tickets do not consume it. `maximum_selectable_seats` is capped by that remaining quota and may be `0`; exhausted seats are `unavailable`. Quote and booking requests cannot exceed the current limit.

Restricted journeys are omitted from schedule search; direct seat, quote, and booking requests return `404` with the mobile error envelope when the journey is no longer eligible. Seat/quota conflicts return `409`. The app should refresh availability after either response. City catalog endpoints list cities with upcoming mobile-visible schedule segments; date-specific search determines whether a particular journey is currently offered for booking.

No new migration or endpoint is required for these checks. Configure the mobile online terminal's schedule/route permissions and service user in ERP before enabling bookings. Later changes to these existing ERP settings take effect on the next API request without a Flutter release. New kinds of ERP rules still require corresponding backend implementation and tests.

Regression coverage: `tests/Feature/MobileSchedulingRulesTest.php` exercises real HTTP endpoints, Eloquent models, and services against a dedicated SQLite in-memory database, including successful bookings, direct-ID access, and ERP changes after quoting.

## Safety and feature limits

- Schedule, fare, and seat data come from existing Laravel models.
- Quotes expire after ten minutes and booking creation rechecks live seats and fares under a cache lock.
- Counter reservations use the existing advance-reservation workflow. JazzCash and Bank Alfalah hosted payments are available when explicitly enabled and configured; see [mobile payment setup](MOBILE_PAYMENTS.md).
- Mobile gateway credentials are read from server configuration, independently of the legacy website. Online payments are disabled by default.
- Wallet reads the existing loyalty-card balance (`card_assigns.starting_points`) for the signed-in passenger. A quote may include an optional `points_to_use` integer; the server calculates and revalidates the discount when the booking is created. Online mobile cancellation uses the original earning/redemption records to adjust that card; other ERP tickets retain their existing cancellation workflow.
- Redemption is controlled by the company's `mobile_app_configs.features.wallet` override, falling back to `mobile.features.wallet`. Reading an active wallet does not itself mean redemption is enabled. When enabled, the quote returns `wallet_points_used`, `wallet_deduction`, and the reduced `total` for both the summary and checkout action. Existing flat/percentage category rates apply, with the deduction capped at the payable fare. Quoting does not spend points; booking creation locks and revalidates the card. When disabled, the current quote path returns zero points/deduction even if points were requested.
- `GET /fleet` returns active `mobile_fleet_media` records for the configured company. Each record may be linked to a bus class and has a `media_type` such as `exterior`, `interior`, or `seats`. Images are never bundled into the app: the URL is stored in the database. Management/upload screens for these records belong in the staff system and are not part of the passenger mobile API.
- Notifications use an account-scoped durable inbox after the notification migration is installed. Optional Firebase phone delivery requires separate configuration. See [MOBILE_NOTIFICATIONS.md](MOBILE_NOTIFICATIONS.md) for endpoints, flags, scheduler behavior and rollout.
- Signup, resend, and password-reset OTPs support SAR Zone WhatsApp delivery. See configuration below. `MOBILE_OTP_DRIVER=log` remains limited to local/testing environments.
- Password reset uses a short-lived OTP followed by a one-time, 15-minute reset token. Existing passenger API tokens are revoked when the password changes.
- Cancellation, refund, and rescheduling are deliberately not exposed to passengers.

## Mobile loyalty earning

New online earning is opt-in through `MOBILE_LOYALTY_EARNING_ENABLED` (default
`false`). Disabled earning leaves payment confirmation and wallet redemption
unchanged, requires no award ledger for settlement, and creates no new credits.
Existing awards remain reversible even while earning is disabled.

Before enabling it, install the ledger migration and verify that every actual ERP
runtime handling staff cancellations uses the compatible ledger-aware cancellation
service, including rescheduled tickets. Updating the mobile API checkout alone
does not update a separate ERP runtime. Keep earning disabled while those runtimes
remain unchanged. The wallet switch controls redemption, not earning.

Online mobile bookings earn points when authenticated payment verification confirms
their tickets and earning is enabled. The credit is part of the same database transaction as ticket
issuance and payment settlement. Quotes, unpaid reservations, expired payments,
and payments requiring head-office review do not earn points. Repeated payment
refreshes/callbacks/reconciliation cannot award the same booking twice.

The recipient is the booking account's linked customer/card in the same company,
matching `GET /wallet`, even when the seats are booked for other passengers. The
card must be unexpired and not deleted, with a valid category in the same company.
No card, missing/deleted category, unknown earning type, missing distance, or a
zero/negative earning divisor means zero points without blocking payment.

The existing ERP category settings at confirmation determine the award:

| Category setting | Online booking earning rule |
| --- | --- |
| `point_type = flatPoints` | Verified net amount paid / `point_flat` (rupees needed for one point). Discounts, including redeemed points and special fares, have already reduced this amount. |
| `point_type = distancePoints` | The company's directional `fare_tables.distance_in_km` / `point_distance` (km needed for one point), once per booking, as in ERP. Seat count does not multiply the distance award. |

The total rounds once to the nearest whole point, with halves rounded up, matching
the ERP integer card balance. For example, Rs. 5,000 paid with `point_flat = 500`
earns 10 points; a 500 km booking with `point_distance = 100` earns 5 points.
Earning is independent of the wallet-redemption feature switch. Card starting
points and redemption rates are not changed by this feature.

`mobile_loyalty_awards` records each ticket's share, original card/category,
earning rate, booking amount/distance, redeemed points, and reversal timestamp.
Amount-based awards are allocated by each ticket's net fare; distance-based
awards are allocated evenly, with rounding reconciled to the booking total.
Zero awards are recorded too. ERP/head-office cancellation reverses the recorded
share and returns redeemed points to the original wallet card, once, rather than
recalculating from later settings. The existing ERP reschedule history links
replacement tickets back to their original award. Rescheduling itself does not
award new points. A correction can make a balance negative if earned points were
already spent; wallet availability continues to report at least zero.

Pay-at-branch reservations already earn through the existing ERP confirmation
flow using its customer/CNIC and category rules. They receive no additional
mobile credit at reservation time. Previously settled online payments are not
backfilled automatically.

Install `2026_11_08_000001_create_mobile_loyalty_awards_table.php` and deploy the
compatible payment/cancellation hooks to their actual runtimes before enabling
`MOBILE_LOYALTY_EARNING_ENABLED`. No new endpoint, response
field, Flutter build, or card-category setting is required. Existing wallet reads
return the updated balance after confirmation.

## Mobile payment contract

See [MOBILE_PAYMENTS.md](MOBILE_PAYMENTS.md) for configuration, lifecycle, response examples, and verification steps. `POST /bookings/{invoice}/payment/refresh` requires the passenger bearer token and returns the same booking envelope as `GET /bookings/{invoice}`. Booking responses now include an optional `payment` object; clients must tolerate `null` for counter reservations.


### Payment preview

`GET /app/config` and `POST /bookings/quote` include `payment_environment` (`sandbox` or `live`) and `payment_preview` (boolean). When preview is true, the quote can list configured methods for display, but `POST /bookings` for an online method returns HTTP 409: `Payment preview only. No booking or payment will be submitted.` Preview also prevents hosted checkout and gateway inquiries. Clients must label preview and disable payment submission. Merchant secrets are never included in either response.

## WhatsApp OTP delivery

Set `MOBILE_OTP_DRIVER=whatsapp` and `MOBILE_WHATSAPP_API_KEY` in the backend environment. Use the existing SAR Zone middleware credential, not `companies.whatsapp_auth_key` (that field belongs to the older messaging integration). Never put this key in Flutter or tracked files. Defaults are client `kainat-travels`, template `otp`, language `en`; override with `MOBILE_WHATSAPP_CLIENT_CODE`, `MOBILE_WHATSAPP_OTP_TEMPLATE`, and `MOBILE_WHATSAPP_LANGUAGE`. Clear/rebuild Laravel configuration cache after deployment and restart long-running PHP workers if applicable.

The backend POSTs to `https://wa.sarzone.com/api/v1/whatsapp/send-template` with Bearer authentication and the same template fields as the existing booking OTP helper. It accepts Pakistani mobile forms `03xxxxxxxxx`, `3xxxxxxxxx`, and `923xxxxxxxxx` (formatting is stripped for delivery). Signup normalizes equivalent phone formats and defers account linking until verification. Codes use cryptographic randomness, are stored hashed in pending-registration fields (legacy verification and password reset use passenger-account fields), expire after `MOBILE_OTP_TTL_MINUTES` (default 10), and are consumed on verification. Signup and password reset use separate fields. Resending replaces the previous code. Provider acceptance requires HTTP 2xx and JSON `success: true`; it does not prove handset delivery. No automatic HTTP retry is performed.

Existing JSON endpoints and request bodies remain unchanged:

- `POST /auth/register`: `full_name`, `mobile`, `cnic`, `password`, `password_confirmation`, optional `email`; returns 201 with passenger, token, and `verification_pending: true`. Additional data fields: `verification_delivery_sent` (boolean, provider accepted) and `verification_message` (nullable safe failure explanation). Delivery failure keeps only the temporary registration and verification-only token so the app can offer resend; it never marks the passenger verified.
- `POST /auth/resend-otp`: Bearer verification-only or legacy passenger token, no body; success 200, delivery/configuration failure 503 or invalid delivery number 422.
- `POST /auth/verify-otp`: Bearer verification-only or legacy passenger token, `{ "code": "123456" }`; success 200 with a replacement `data.token` and `data.passenger` including `mobile_verified: true`; invalid/expired code 422. The client must save the replacement token.
- `POST /auth/forgot-password`: `{ "mobile": "03001234567" }`; 202 with generic account-existence wording; delivery/configuration failures use the mobile error envelope (503, or 422 for invalid delivery number).
- `POST /auth/verify-reset-otp`: `mobile`, `code`; returns the existing one-time reset token. `POST /auth/reset-password` continues to consume it and revoke passenger sessions.

WhatsApp mode never logs OTPs, API keys, full phone numbers, or provider response bodies. `disabled` remains the safe default for unconfigured deployments. Existing staff booking/loyalty/discount WhatsApp delivery is unchanged. Pending signup requires the migration described under Registration security. Run `php vendor/bin/phpunit --do-not-cache-result --filter 'MobileOtpTest|MobileApiContractTest'`; tests use a disposable SQLite database and fake HTTP, never send a real WhatsApp message.


## Account deletion

`DELETE /api/mobile/v1/account` requires a passenger Sanctum bearer token for the configured company, `Accept: application/json`, and JSON `{ "password": "<current password>", "confirmation": "DELETE" }`. Throttled to 5 requests/minute. Staff tokens and other-company accounts are rejected (403); missing/expired tokens return 401. Invalid fields or wrong password return 422 in the normal `{success, message, data, errors}` envelope. A wrong password does not sign the passenger out. Rate limiting returns 429.

Success: HTTP 200, `{ "success": true, "message": "Your mobile account has been deleted.", "data": null, "errors": null }`. A single transaction records a minimal audit event (account ID, company ID, timestamp), physically deletes the passenger account, saved passengers, unused/unlinked booking drafts, biometric sessions and refresh tokens, push registrations and deliveries, inbox messages, login telemetry, account controls and seat-usage counters, and revokes all its access tokens. Failure rolls everything back. Passwords, OTP/reset digests, email and the first-login marker are removed with the account. No OTP is sent for deletion; the current password provides fresh verification. The changed mobile API writers recheck and lock the account before saving; stale mobile requests cannot recreate these records after deletion. The separate ERP campaign writer still needs the coordinated fix documented in MOBILE_DEPLOYMENT.md. An external push already accepted or in flight cannot be recalled.

Shared ERP customer details (including name, contact and CNIC), invoices/tickets, payment records, used or invoice-linked booking passenger snapshots and loyalty records are retained for separate business/legal review. Identity-hash blacklist entries are retained as an explicit anti-abuse exception so deleting an account cannot bypass an existing restriction; hashes remain personal data, not anonymous data. Account deletion does not cancel bookings, refund payments or erase loyalty balances. Payment reconciliation remains independent of the deleted account. Passengers should save ticket references before proceeding and contact support for existing trips or data retained by the business. A new signup can use the same number subject to existing restrictions, requires normal verification and receives a new account ID; old mobile invoices are not reassigned to it. Customer-linked loyalty records may be available again after signup.

Deploy the new `mobile_account_deletions` migration and API before releasing the Flutter flow. No production migration is run by this implementation. The app must display API failures without claiming deletion, and clear its session and passenger caches after confirmed success. If a response is lost, the next request may return 401 because deletion already revoked the token; do not infer success from a network error.

Business follow-up: approve and publish the scoped policy in [MOBILE_DEPLOYMENT.md](MOBILE_DEPLOYMENT.md#data-retention-and-play-data-safety-release-gate). The prepared retention job defaults to dry-run and scheduled execution is disabled. ERP records and fraud restrictions need an owner-approved necessity/expiry review; this is not a claim that all retained fields are legally required. The public deletion-request page and processor deletion workflow remain separate deployment responsibilities.


## Booking history query batching

`GET /bookings` loads each page's payments, tickets, cities and passengers in
batches. Checkout-link eligibility uses those loaded ticket rows; opening
checkout and settling payment still revalidate the current reservation. The
endpoint's ownership checks, pagination, response fields, payment states and
ticket visibility are unchanged. No cross-request cache is introduced.

The regression fixture previously issued 142 SQL queries for 20 invoices; the
batched implementation keeps the query count bounded as history grows. Deploy
`MobileBookingService.php` and `MobilePaymentService.php` together. No database
migration is required. The Flutter trip list also surfaces failures immediately
so users can retry explicitly instead of waiting through automatic retries.

Run `php vendor/bin/phpunit --do-not-cache-result --filter 'Mobile|ErpCancellationPermissionTest'`.

## ERP reservation status compatibility

Mobile-created tickets and their advance/partial records use the ERP's
`advance booking` status for holds, `booked` after verified payment, and
`canceled` with soft deletion on cancellation. ERP staff use the existing
`reserved-cancel` / `cancel-ticket` permissions. Mobile payment records retain
their separate payment lifecycle; API summary labels remain compatible with
existing clients. See `MOBILE_PAYMENTS.md` for the scoped data repair migration,
terminal reservation deadline and scheduler deployment requirements.


### Image placements (ERP content integration)

`GET /api/mobile/v1/fleet?include_placements=1` uses the existing passenger Bearer
session. Its `success`, `message`, `data`, `errors` envelope is unchanged. Each
published item adds `placements` (array) and `sort_order` (integer) to the existing
`id`, `title`, `media_type`, `image_url`, and optional `bus_class` fields.

Placements: `home_banner` (top of Home), `home_carousel` (Home photos), `bus_guide`
(Bus & Seat Guide), and `home_promotion` (Home travel highlights). Results remain
ordered by `sort_order`, then `id`. Hidden, deleted, other-company, hidden-class,
and inactive-class records are excluded. Legacy null placements mean
`["home_carousel", "bus_guide"]`. Requests without `include_placements=1` exclude
banner/promotion-only records so older installed apps retain their gallery.
Invalid query values return the normal 422 mobile validation envelope.

The `api` branch owns staff image uploads and migration
`2026_10_20_000003_add_mobile_media_placements.php`. Deploy that migration against
the shared database; this reader remains compatible before it runs. The staff
API stores validated JPG/PNG/WebP files on its public disk and saves absolute
URLs, so the passenger API need not share its filesystem. Ensure those URLs are
reachable over HTTPS from phones. Local ERP changes affect only apps configured
to use the same database/backend environment. New placement-aware rendering
requires the corresponding mobile-frontend app release.


## ERP passenger controls

`mobile-backend` enforces the shared ERP policies installed by
`2026_10_20_000005_create_mobile_passenger_control_policies.php`. The ERP editors
are on `api` and `mix`; deploy those separately against the same company data.
There are no new public administration endpoints or secrets in app/config.

- Blocked/blacklisted passengers receive the existing mobile JSON error envelope
  with HTTP 403. Blacklist phone (canonical Pakistani number) and CNIC hashes
  also prevent registration and matching alternate accounts. Checks are company scoped.
- An ERP-required password reset returns 403 with instructions to use Forgot
  password. Existing forgot/verify-reset-otp/reset-password contracts are unchanged.
  Successful verified reset clears the flag and revokes tokens atomically.
- Company switches pause registration, sign-in, new bookings, or OTP operations.
  Disabling sign-in does not revoke existing sessions. Payment checkout/return
  callbacks remain available for existing transactions.
- Booking quotes check the allowance; booking creation locks the account and
  rechecks controls. Daily/monthly allowances use Pakistan calendar periods and
  invoice creation time, including later cancellations. Ledger writes roll back
  with failed bookings. Legacy tickets without ledger entries also count.
- OTP request limits share normalized phone/company keys across register, resend,
  and Forgot password. Per-account 24-hour/30-day overrides inherit company
  defaults when null; zero disallows requests. Windows start on first attempt.
  Minute/hour limits and fixed IP limits also apply. Login/code-check/reset
  attempt limits are independently configurable. HTTP 429 includes Retry-After.

Use shared persistent cache across API replicas so OTP budgets survive requests
and deployments. Cache clearing resets these budgets. Default seat allowances
are unlimited; default OTP budgets are 3/minute, 10/hour, 20/24h and 100/30d.
The current Flutter client can use these controls without an API shape change.

## ERP login and route monitoring (20 October 2026)

Deploy migration `2026_10_20_000006_create_mobile_app_monitoring.php` to enable
persistent `mobile_app_login_events` and the company-scoped `mobile_app_runtime`
configuration report. The ERP `api` branch includes the same idempotent migration
name, so a shared database only applies it once.

Successful `POST auth/login` and completed signup through `POST auth/verify-otp`
record an event after full token creation. Pending `POST auth/register` does not record a successful signup. Failed/blocked authentication, OTP requests,
password-reset requests and ordinary app opens do not count. Event kind is
`login` or `signup`; `first_login` means the first recorded successful sign-in
for that company/account since tracking was enabled. A locked passenger record
serializes classification. Revoking/replacing tokens does not remove events.
No password, token, OTP, contact details, CNIC, IP address or device fingerprint
is written to the event table. Times are UTC; the ERP groups days in PKT.

`GET app/config` and successful authentication also report the configured
company, mobile terminal and booking service user to the shared runtime table.
The ERP uses this to explain the existing MobileSchedulePolicy without guessing
which online terminal the app uses. This does not count downloads or add fields
to the passenger API response. When monitoring tables are absent, existing
configuration and login responses remain compatible and recording is skipped.
No Flutter client update is required. Old login history cannot be recovered
from the replaced/deleted token records; download counts require store reports.


## Biometric quick login (20 October 2026)

The native app optionally protects a rotating renewal secret with Face ID / Touch ID
or Android Class 3 biometrics. The server never receives biometrics and never treats
a client boolean as proof of authentication. All endpoints use the normal mobile
`success/message/data/errors` envelope. Secrets and passwords must be redacted in
request logging, proxy tracing, and crash reporting.

| Endpoint under `/api/mobile/v1` | Authentication / input | Result |
| --- | --- | --- |
| `POST /auth/biometric` | Valid passenger Bearer token; `{password}`; verified mobile; active account | `{refresh_token, expires_at}`. Enrolls/replaces quick login for this access session. |
| `POST /auth/biometric/renew` | No Bearer token needed; `{refresh_token}` (96 lowercase hex characters) | `{token, refresh_token, expires_at, passenger}`. Both secrets rotate; save the new renewal secret before using the access token. |
| `DELETE /auth/biometric` | Valid passenger Bearer token | Disables renewal for this access session; retains ordinary access until expiry/logout. |

Access tokens keep Sanctum's existing 600-minute lifetime. Renewal lasts **30 days
from enrollment**, with no sliding extension (`MOBILE_BIOMETRIC_SESSION_DAYS`, bounded
1–90 days). `MOBILE_BIOMETRIC_LOGIN_ENABLED=false` disables enrollment and renewal.
Default is enabled after migration. Missing tables return 503; existing password
login is unchanged.

Only SHA-256 hashes of high-entropy renewal secrets are stored. A successful renewal
consumes its secret and rotates the existing Sanctum token in place. Keeping that
token ID stable makes existing ERP session deletion authoritative: renewal cannot
recreate a revoked token. Account blocks, blacklists, required password resets,
unverified mobile numbers, tenant boundaries, and the global login switch are
checked again inside the renewal transaction. Existing password login (including
another device), password reset, logout and account deletion revoke the anchor.
Renewal is rate-limited by IP and by the account's configured login-attempt budget.

Reusing **any** consumed renewal secret revokes the entire quick-login session.
Never automatically retry renewal after an ambiguous network outcome. If the
response was lost, the passenger may need password sign-in. Cancellation before
the network request does not consume the secret. Biometric renewals record
`kind=biometric` in the existing mobile login report.

The daily `mobile:prune-biometric-sessions` command removes expired/revoked renewal
families and their consumed-secret records. Keep the Laravel scheduler running.
Do not separately prune expired Sanctum token rows backing an unexpired biometric
session: the expired access row is the revocation anchor until renewal expires.
Deleting that row is safe but forces password sign-in.
