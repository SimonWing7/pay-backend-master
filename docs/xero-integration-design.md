# Edfundo Pay and Xero: design (Route C)

Status: draft for review, 15 December 2026. Nothing is built yet.
First merchant: Twedex (school trip payments, invoices raised in Xero).

## 1. What we are building

A merchant connects their Xero organisation to Edfundo Pay. Parents then pay a
Xero invoice through Edfundo Pay (pay by bank), and the payment is recorded
against that invoice in Xero without anyone typing it in.

Three pieces:

1. **Connect Xero**: the merchant signs in to Xero from their dashboard and
   picks the bank account their Edfundo Pay money lands in.
2. **A pay page for Xero invoices**: one static link, put on every Xero
   invoice. The parent types the invoice number and the invoice total, sees the
   amount due, and pays.
3. **Posting back to Xero**: when Edfundo Pay confirms a payment, we record it
   in Xero as a payment on that invoice, in the chosen bank account.

What this does not do (v1): it does not make Edfundo Pay a native "Pay now"
button in Xero (Xero only allows its own supported providers), and it does not
put a different link on each invoice automatically (see section 4).

## 2. Why a static pay page rather than a link per invoice

The obvious design is: invoice created in Xero, we create a link, we write the
link into the invoice. It has three problems:

- The link has to be on the invoice before Xero emails it or sends it as an
  e-invoice, so it would have to be created while the invoice is still a draft.
- Drafts change. If the amount changes after we made the link, the parent is
  asked to pay the wrong amount.
- We have not confirmed which Xero fields we can write to on an approved
  invoice, or that free text survives the UAE e-invoice.

A single static link on the invoice template avoids all three. The amount is
read from Xero at the moment the parent clicks, so it is always current, and a
static line of text is the most likely thing to survive e-invoicing. The cost is
that the parent types the invoice number. If a Xero template can merge the
invoice number into the link, we pre-fill it (phase 2).

## 3. The parent's journey

1. Parent receives the Xero invoice. It carries a line such as
   "Pay by bank: https://pay.edfundo.com/pay/k7q2m9xw".
2. The pay page asks for the **invoice number** and the **invoice total** as
   printed. Both together are the check that the parent holds that invoice.
3. We read the invoice from Xero and show: merchant name, invoice number,
   **amount due now**, and the contact name. Then a "Pay AED x" button.
4. The button goes into the existing Edfundo Pay payment page and bank flow,
   with name, email and mobile pre-filled from the Xero contact where present.
5. Bank confirmation, receipt email and "Payment Submitted" screen work as they
   do today.

Messages the page can show instead of a Pay button: invoice not found or details
do not match (one generic message, so numbers cannot be probed), already paid,
voided or not yet issued, not in AED, "a payment on this invoice is being
confirmed, please wait before paying again".

## 4. Merchant journey

- **Settings > API & Integrations > Xero** (owners only; staff see status,
  viewers see nothing):
  - Connect Xero, then choose the organisation if they have several.
  - Choose the Xero bank account that receives the money.
  - See the pay-page link with a Copy button and short instructions for adding
    it to the invoice template (Xero branding theme, payment advice text).
  - Status: connected organisation, last payment posted, number needing
    attention, Disconnect button.
- **Payments list and payment page**: each payment on a Xero invoice shows the
  Xero invoice number and one of: *Posted to Xero*, *Waiting to post*, *Needs
  attention* (with the reason), *Xero disconnected*. A filter for *Needs
  attention*.
- **Admin > merchant page**: connection state and the count needing attention.
  Admin cannot connect on a merchant's behalf.
- **Email to the merchant owner** if the connection breaks and needs reconnecting.

## 5. How the pieces work

### 5.1 Connecting (OAuth 2.0)

- One Edfundo Pay app registered in the Xero developer portal. Client ID and
  secret live in `.env` (`XERO_CLIENT_ID`, `XERO_CLIENT_SECRET`), never the
  database.
- Redirect URI: `/merchant/integrations/xero/callback`. The `state` value is
  bound to the session and checked on return.
- Scopes, as few as possible: offline access (to refresh), read and write
  invoices and payments (read invoices; create payments), read accounts (to list
  bank accounts). No contacts write, no settings write. Xero moved new apps to
  granular scopes in 2026, so the exact names are confirmed in phase 0.
- Tokens are stored encrypted (Laravel's `encrypted` cast). Access tokens last
  about 30 minutes. Refresh tokens rotate on every use, so a refresh takes a
  per-merchant lock (`Cache::lock`) so two processes cannot rotate at once and
  lock the merchant out.
- If a refresh fails permanently the connection becomes `needs_reconnect`,
  postings pause (they are not failed), and the owner is emailed.
- Disconnect revokes the connection at Xero and wipes the tokens. History stays.

### 5.2 Looking up an invoice and making the link

On "Pay" we call Xero live (never from a stale copy):

- Must be a sales invoice (ACCREC), status AUTHORISED, currency AED, amount due
  greater than zero, and the printed total must equal the number the parent typed.
- We create (or reuse) an Edfundo Pay invoice for it:
  - `reference` = the Xero invoice number; new nullable column
    `invoices.xero_invoice_id` (unique per merchant).
  - amount = amount due now; link type `batch` (stays open until paid, a declined
    attempt can be retried, as for dashboard personal links).
  - consumer = the Xero contact (matched by email or mobile, else created), as
    the merchant API does today.
- Reuse rule: if an Edfundo invoice already exists for this Xero invoice and is
  still unpaid at the same amount, reuse it. If the amount due has changed (a
  credit note, a part-payment recorded in Xero), archive the old one and make a
  new one, **unless** a payment on it is in flight (below).
- A per-Xero-invoice lock (`Cache::lock('xero-invoice:{id}')`) covers link
  creation and starting the payment, so two parents (or two tabs) cannot race.

### 5.3 Stopping a double payment

A parent can pay twice, or Twedex can mark an invoice paid in Xero (cash,
transfer) after a link exists. Guards:

- In flight: if the Xero invoice has an Edfundo payment that is Initiated within
  the hold window (90 minutes, `invoices.place_hold_minutes`) or at
  `PENDING_WITH_BANK`, the pay page says it is being confirmed and offers no
  button.
- Live recheck: starting a payment on an Edfundo invoice that has a
  `xero_invoice_id` re-reads Xero first. Not payable any more means we stop.
- Last line: when posting, if the Xero invoice is already paid or the payment
  exceeds the amount due, nothing is posted and the payment is marked *Needs
  attention: overpaid*, so the merchant can refund by hand. (Lean refunds are
  not available to us, see the refunds decision.)

### 5.4 Posting the payment to Xero

- The only trigger is `PaymentService::confirmLeanPayment()`. The Lean webhook,
  `payments:confirm` and the admin and merchant "Confirm as paid" button all go
  through it, so one hook covers every route to Complete. Payments still awaiting
  bank confirmation are **not** posted until someone confirms them.
- On Complete, if the invoice has a `xero_invoice_id` and the merchant has an
  active connection, we insert a row in `xero_payment_postings` (unique per
  payment). This sits in a try/catch: it can never break the payment itself.
- A scheduled command `xero:post-payments` runs every minute with
  `withoutOverlapping()`, the same pattern as `webhooks:retry`. (There is no
  queue worker in production today, so a scheduled command fits what we run.)
  For each waiting posting it:
  1. refreshes the token if needed (under the lock),
  2. re-reads the Xero invoice (still AUTHORISED, amount due at least the payment),
  3. creates the payment in Xero: invoice, the chosen bank account, amount, date
     (the Dubai-time date of confirmation), reference the same wording the payer's bank is sent ("Pay {link reference or id} {merchant}", 32 characters, so the statement line and the entry can match), our payment number on each line description,
  4. sends an idempotency key (`edfundo-payment-{id}`) so a retry after a timeout
     cannot create two payments,
  5. stores the Xero payment id and marks the posting posted.
- Errors: temporary ones (timeouts, 429, 5xx) retry on 1 min, 5 min, 15 min,
  1 hour, 3 hours, then *failed*. Permanent ones (invoice voided or deleted,
  currency mismatch, overpaid, account archived) become *Needs attention* straight
  away with a plain-English reason. The command respects Xero's limit of 60 calls
  a minute and 5 at once by working through the list one at a time.

### 5.5 Reconciliation, honestly

The payment appears in Xero against the bank account. When the bank feed brings
in the matching deposit, Xero offers it as a ready-made match for the merchant
to approve. We cannot mark a bank line reconciled ourselves, so this is "one
click to approve" rather than fully automatic.

Edfundo Pay pays out straight to the merchant's own bank account, and our monthly
fee is billed separately, so the deposit equals the invoice amount: no net-of-fee
mismatch.

## 6. Data

New tables and columns (one migration):

| Item | Contents |
|---|---|
| `xero_connections` | merchant_id (unique), xero_tenant_id, tenant_name, access_token and refresh_token (encrypted), access_token_expires_at, scopes, bank_account_id and name, status (active, needs_reconnect, disconnected), connected_by, last_error, connected_at |
| `xero_payment_postings` | app_user_payment_id (unique), merchant_id, xero_invoice_id, amount, status (pending, posted, failed, needs_attention), xero_payment_id, attempts, next_attempt_at, last_error, posted_at |
| `invoices.xero_invoice_id`, `invoices.xero_invoice_number` | nullable; unique (merchant_id, xero_invoice_id) |
| `merchants.pay_code` | short random code for the public pay link |

We store the Xero invoice id and number and the contact details we already keep
for a payer. We do not copy invoice lines.

Code layout, following the existing structure: `App\Services\XeroService`
(OAuth, token refresh, API calls), `App\Http\Controllers\Merchant\XeroController`
(connect, callback, settings), `App\Http\Controllers\PublicXeroPayController`
(lookup page), `App\Console\Commands\PostXeroPayments`, a reconnect mailable,
and the merchant and admin view changes above.

## 7. Security and privacy

- Owners only can connect and disconnect (`merchant.owner`).
- Tokens encrypted at rest. Losing or rotating `APP_KEY` means merchants must
  reconnect, which goes in the production checklist.
- The pay page is public, so: rate limit per IP, a lower limit on failed lookups
  per merchant, one generic failure message, and nothing about an invoice shown
  until number and total both match.
- Xero API errors are logged without tokens.
- Xero's app terms need a privacy policy link for the app; Edfundo's own is
  enough for a private pilot.

## 8. Limits and cost

- A pay attempt costs roughly three Xero calls (lookup, recheck, posting).
- Xero's developer plans (from its own pricing page, to be re-checked): free for
  5 connected organisations, AUD 35 a month for up to 50. Daily call limits are
  reported as 1,000 (free) and 5,000 (paid), which would be about 300 and 1,600
  payments a day. A school sending 500 reminders on one morning could pass the
  free limit, so we cache each lookup for about a minute and skip the recheck
  when the lookup was fresh. Whether the limit is per organisation or per app is
  checked in phase 0.
- Edfundo Pay still charges its normal fee percentage on these payments.

## 9. Edge cases

| Case | Behaviour |
|---|---|
| Part-paid invoice in Xero | Pay page shows and charges the amount due now. The parent cannot choose a smaller amount (phase 2). |
| Invoice not in AED | Page says it cannot be paid here. |
| Draft, awaiting approval, voided or deleted | Page says it is not payable. |
| Credit note applied after a link exists | Amount due is re-read at click time, so a new link is made at the new amount. |
| Same invoice paid twice | Second payment is not posted, marked *Needs attention: overpaid*. |
| Bank never confirms (`PENDING_WITH_BANK`) | Not posted until confirmed in the Needs review queue. |
| Xero down when a payment completes | Posting waits and retries. Payment itself is unaffected. |
| Merchant disconnects Xero | Pay page stops working for them. Waiting postings are held, and we say so on their Xero page. |
| Payment marked failed after it was posted | We do not delete the Xero payment. We flag it for the merchant. |
| Merchant has several entities | One Xero organisation per merchant in v1. |

## 10. Testing

- PHPUnit with `Http::fake()` for every Xero endpoint, as the Lean tests do.
  Cases: state mismatch on callback, refresh rotation under the lock, expired
  refresh token, lookup guards for every row in section 9, link reuse versus
  replace, in-flight guard, posting idempotency after a timeout, overpay,
  retry schedule, disconnect, owner-only permissions, Dubai date on the payment.
- Staging against a Xero **demo company** and the Lean sandbox.
- Pilot with Twedex: one real invoice for a small amount first, then one trip.

## 11. Phases

**Phase 0, before any code**
- Create the Xero app (needs an Edfundo Xero developer login) and a demo company.
- Confirm with Xero or Invoici: whether a link in the invoice terms or payment
  advice appears on the UAE e-invoice and on the emailed or online invoice.
- Confirm: exact granular scope names, whether API limits are per organisation
  or per app, and the current plan prices.
- Check with Twedex's accountant whether invoices to parents (consumers) are in
  scope of the e-invoicing mandate at all, and how Twedex raises and sends them.

**Phase 1: the working pilot**
Connect and disconnect, bank account choice, pay page, link creation, posting
job, merchant and admin screens, reconnect email, tests, onboarding guide update.

**Phase 2: only if the pilot shows a need**
Pre-filled link when a template can merge the invoice number, writing the link
into draft invoices, Xero invoice webhooks to close links early, choosing a
partial amount, several organisations per merchant, an admin overview of
connections and failures, a listing in the Xero App Store.

## 12. Decisions needed

1. **Verification on the pay page**: invoice number plus invoice total (my
   recommendation: parents have both, and the contact email on the invoice may
   not be the payer's), or invoice number plus contact email.
2. **Pricing**: include this in the normal fee, or charge extra, given Xero's
   plan cost once more than 5 merchants connect.
3. **Who owns the Xero app**: it should be under an Edfundo login, not a
   personal one.
4. **Pay link format**: `pay.edfundo.com/pay/{code}` (assumed) or a shorter
   domain.

## 13. Build status: push-only version (18 December 2026)

Twedex asked to see both options on a call, so the smaller **push-only** version
was built first. It is the foundation of everything above: the connection,
tokens, posting job, retries and screens are the ones this design describes.

What exists:

- **Connect Xero** (Settings > Xero, owners only, hidden unless
  `XERO_ENABLED=true`): sign in with Xero, choose the organisation if several,
  choose the bank account and the default income account, optionally a different
  income account per product. AED organisations only.
- **Sending**: when a payment is confirmed (`confirmLeanPayment`), it is queued;
  `xero:post-payments` (every minute) records it in Xero as **received money**
  on the chosen bank account, with the payer found or created as a contact, one
  line per item paid for, no tax, the bank wording as its reference (our payment number is on each line), an idempotency key,
  and the retry schedule from section 5.4. Only payments confirmed **after** the
  setup is finished are sent.
- **Visible**: each payment shows its Xero status; the Xero page lists recent
  payments with "Try again"; admin sees the connection on the merchant page; the
  owner is emailed if Xero stops accepting the connection.
- **Not built** (sections 2, 3 and 5.2 to 5.3): the pay page for Xero invoices,
  invoice lookup, double-payment guards, marking an invoice paid in Xero.

To try it on staging (run by the person with the Xero login):

1. Create a Xero app (web app) with the redirect URI
   `https://staging-pay.edfundo.com/merchant/integrations/xero/callback`.
2. In the staging `.env`: `XERO_ENABLED=true`, `XERO_CLIENT_ID=...`,
   `XERO_CLIENT_SECRET=...`, then deploy (`migrate`, `config:clear`).
3. Sign in as the test merchant's owner, open Settings > Xero, connect, pick a
   bank account and income account.
4. Confirm a payment (a Lean sandbox payment, or `payments:confirm`), wait a
   minute, and check Xero: Accounting > Bank accounts > the account.

Things to confirm on the first real run, because they come from Xero's
documentation and not from a live organisation: the scope names in
`config/xero.php` are accepted, and a received-money entry with no tax is
accepted by a UAE organisation. If either is refused the message appears on the
Xero page, and both are one-line changes (`XERO_SCOPES` in `.env`; the tax type
in `XeroService::post`).


## 14. Direction after the Twedex call (19 December 2026)

Twedex want an invoice in Xero for each parent, with the payment link on it, sent
from Xero. Edfundo Pay creates the invoice itself, so the section 2 problems
mostly go away: each invoice has its own link (no invoice number to type), and the
invoice is created approved so the amount is fixed. The static pay page in
sections 2-3 is not needed for this route.

Flow: upload parents (existing product payers flow) -> review -> "Create invoices
in Xero" (replaces "send links") -> Twedex send from Xero -> parent pays the link ->
on bank confirmation we record a payment against the Xero invoice, which Xero shows
as paid -> one-click bank reconciliation, as with received-money entries.

Built so far (test version): `xero_invoices` table; `XeroService::createInvoice()`
(approved ACCREC invoice, link put in the reference, the first line and the
invoice URL field so we can see which shows where); `payInvoice()` used by
`post()` when the paid link has a Xero invoice; a "Try an invoice in Xero" card on
the Xero settings page. New scopes `accounting.invoices accounting.payments`;
connections made earlier must reconnect once (`XeroConnection::canInvoice()`).

Still to find out from the test: where the link is visible and clickable (Xero
email, online invoice, PDF, UAE e-invoice); whether Xero's payment-service
"Pay now" button is open to us without partner approval; tax treatment per line.
Fees: Edfundo's fee is billed monthly, not deducted from the deposit, so Xero shows
the full amount per payment and one monthly charge for the fee.

### 14.1 Bulk step built (product page)

"Create invoices in Xero (N)" on a product's payer list queues an invoice for each
unpaid payer that has none; `xero:create-invoices` (every minute, 12 per merchant a
minute) creates them in Xero. Invoices carry the trip as the Reference, one line per
child on the trip's income account, and no link text: the parent pays with the
Pay by Bank button (Xero's custom payment URL, merchant sets it up once and confirms
it on the Xero page; invoices are not created until they confirm). Nobody is emailed
by Edfundo Pay. The payers table shows each payer's Xero status. Changing a payer's
amount after the invoice is in Xero is refused; removing a payer reminds the merchant
to void the Xero invoice. Not built: voiding/flagging an invoice that was voided or
paid another way in Xero (the payment would be refused by Xero and land in
"needs attention").
