# How to onboard a new merchant

For Edfundo staff. Takes about 10 minutes of your time, plus whatever the merchant needs to finish their steps.

**The short version**

0. *(Recommended for anyone integrating by API or website)* Set up a test account on **staging** first.
1. Collect the trade licence and the owner's email (outside the system).
2. Create the merchant in admin with the welcome email ticked, and choose how they pay Edfundo's fee (usually **Invoice**).
3. The merchant sets their password, sets up **two-factor sign-in** and completes five short steps.
4. You review what they submitted, create their Lean payment destination, and approve.
5. The merchant is live: they can send payment links and take payments.

Until step 4 is done the merchant can sign in and set up products and payers, but **nobody can pay them and they cannot send payment links**.

---

## Step 0. Try it on staging first (recommended)

Staging is a practice copy of Edfundo Pay at **https://staging-pay.edfundo.com**. It is completely separate from production: its own admin, merchants, API keys, webhook secrets and payments. Payments use Lean's **sandbox** (test banks), so **no real money moves**.

| Merchant type | Use staging? |
|---|---|
| Integrating by **API**, **Magento** or a **custom website** | **Yes.** Their developers build and test there before anything goes live |
| Only creating payment links from the **dashboard** | Optional. Useful for a practice run or training: create a link, pay it, watch it show as Paid |

Nothing carries over from staging. When the merchant is ready, you create them again **on production** (Steps 1 to 5 below), and they get a new API key and webhook secret there.

### Set up the staging account

1. Sign in to the **staging** admin (the same admin sign-in as production, but on the staging address, with your staging admin login). Go to **Merchants → New Merchant**.
2. Fill in the name and the merchant's login email as in Step 1. **Use a real mailbox they check:** staging sends real emails, so the welcome email genuinely arrives.
3. Leave **"Email the owner a welcome link"** and **"Account active"** ticked, and **tick "Skip onboarding"**. The staging account is then usable straight away: no trade licence, bank details or approval needed, and payments settle to Lean's test destination automatically.
4. Click **Create Merchant**. The merchant gets a welcome email pointing at staging. They set a password (a **different** one from their production password) and sign in.

> **Want them to see the onboarding screens too?** Leave "Skip onboarding" unticked instead. They complete the steps, you review them as in Step 3, then to approve you need a destination ID and an IBAN on the merchant (Edit). Use Lean's sandbox destination ID (print it on the staging server with `sudo grep LEAN_PAYMENT_DESTINATION_ID /var/www/edfundo-pay/.env`) and any IBAN-format value. The values to type into the onboarding screens are in the next section.

### Test details for the onboarding screens (staging only)

There is no mock bank. Staging only checks that each value is in the right **format**, so made-up values work. **Never use a real IBAN or card on staging.**

**Bank details (step 3 of onboarding)**

| Field | Example to enter | Rule |
|---|---|---|
| Account holder name | Arcadia School LLC | Any text |
| Bank name | Test Bank | Any text |
| IBAN | `AE070331234567890123456` | `AE` followed by exactly 21 digits (23 characters). Spaces are removed automatically. Not checked against a real bank |
| Account number | `1234567890123` | Letters and digits only |
| SWIFT code | `TESTAEAA` | 8 or 11 characters, capitals: 6 letters, then 2 letters or digits, optionally 3 more |

Nothing is paid out to this account on staging. Payments settle to Lean's sandbox destination.

**Card for the monthly fee (step 5 of onboarding, only for merchants set to Card billing, when platform billing is switched on)**

The card is entered on Telr's page in **test mode**. Use one of Telr's test cards:

| Field | Enter |
|---|---|
| Card number | `4000 0000 0000 0002` (Visa, no 3D Secure step) |
| Expiry | Any future date, for example `12/30` |
| CVV | `123` |
| Name | Anything |

Other Telr test cards: `4111 1111 1111 1111` (Visa) and `5454 5454 5454 5454` (Mastercard) show a simulated 3D Secure screen. To test a failure, use any CVV other than `123`: Telr declines it. A three-digit CVV made from a Telr response code simulates that decline, for example `041` for insufficient funds. The full list is at [Telr test cards](https://docs.telr.com/reference/test-cards).

If a test card is refused outright, check the staging server is in Telr test mode: `sudo grep TELR_TEST_MODE /var/www/edfundo-pay/.env` should say `true` (or not appear at all). If it says `false`, real cards would be charged.

### Make a test payment (everyone)

Do this signed in as the merchant (staging asks for **two-factor sign-in** too, see *Two-factor sign-in* below), or ask them to do it.

1. In the merchant's staging dashboard, create a small payment link (for example AED 1.00): **Invoices → New**, or from a product.
2. Open the link and pay it with a Lean **sandbox test bank**. The test bank login is in section 13 of the *Edfundo Pay Merchant API Integration Guide*.
3. Back in the dashboard, check the payment shows as **Paid**.

### For merchants integrating by API or website

1. The owner creates an API key under **Settings → API & Integrations**, and sets their webhook URL and secret in **Settings → Business Profile**. These are **staging-only**: a staging key does not work on production.
2. Send them the **Edfundo Pay Merchant API Integration Guide** (v2.1 or later). Their developers use `https://staging-pay.edfundo.com/api/v1` as the base URL and follow the test sequence in section 13 of the guide.
3. **Webhook sender address:** staging sends from a different server from production. If the merchant's firewall only allows certain IP addresses, give them the staging server's address (find it with `curl -4 -s https://checkip.amazonaws.com` on the staging server), **not** the production one.
4. When their tests pass, set up the production account (Steps 1 to 5) and tell them to switch the base URL, API key and webhook secret over, ideally from environment variables.

### Things to watch on staging

- **Real emails are sent.** Welcome emails, payment links and reminders all go to real addresses. Don't upload real parents or customers on staging; use test addresses you control.
- **Two-factor sign-in applies on staging as well**, and is separate from production: someone using both has two entries in their authenticator app, and the codes are not interchangeable. Whoever sets up a login holds its codes, so give each person their own team login instead of sharing one.
- **Staging is not live.** A merchant working on staging still cannot take real payments. They are live only once approved on production.
- **Clean up.** After go-live, untick **Account active** on the staging account (or delete it) so old test accounts don't pile up.

---

## Before you start: what to collect from the merchant

| What | Why |
|---|---|
| Copy of the **trade licence** | Your own record. The merchant also types the licence number and address in onboarding |
| **Email address for the owner's login** | This becomes their sign-in. Use a real mailbox they check. It can't already be used by another merchant or team member |
| Business name as it should appear to payers | They can edit it themselves during onboarding |
| **How they'll pay Edfundo's fee** | Usually by **invoice** (you invoice them from Zoho and they pay by bank transfer). Only by **card** if you've agreed they'll be charged automatically |

Also ask them to have an **authenticator app** (Google Authenticator or Microsoft Authenticator) on their phone. They need it the first time they sign in.

You do **not** need to collect their bank details, contact person or logo. The merchant enters those themselves in onboarding. The welcome email and the first onboarding screen both tell them what to have ready (trade licence, bank details, contact details), so they don't get stuck halfway.

---

## Step 1. Create the merchant (admin)

Admin → **Merchants** → **New Merchant**.

1. **Name:** the registered business name.
2. **Login Email:** the owner's email from above.
3. Leave **"Email the owner a welcome link"** ticked. They choose their own password, so you never share one.
4. Make sure **"Account active"** is ticked. If it isn't, they can't sign in.
5. Set the **Edfundo fee** to the rate you've agreed with the merchant (it starts at the standard 1.5%). **The merchant sees this exact rate on the Fees step and agrees to it**, so get it right now.
6. Under **How they pay the fee**, leave **Invoice (bank transfer)** selected unless you've agreed card billing. Invoice merchants are never asked for a card. Choose **Card (automatic)** only if their card is to be charged each month (see *Billing* below).
7. On production, leave **"Skip onboarding"** unticked. (That box is only for internal or already-set-up accounts. It makes the merchant live immediately.)
8. Anything else (support email, phone, website, bank details) is optional. If you fill it in, it appears pre-filled in the merchant's onboarding, which saves them typing.
9. Click **Create Merchant**.

The owner now gets an email, "Welcome to Edfundo Pay: set your password to get started", with a button. **The link works once and lasts 7 days.**

> If the merchant says they never got it: check spam first, then open the merchant in admin and use **Resend welcome email** (Onboarding card). Sending a new one cancels the old link.

---

## Step 2. What the merchant does

Tell them to expect an email, and what will happen:

1. Click **Set my password** in the email and choose a password.
2. Sign in. The first time, they must **set up two-factor sign-in**: scan the QR code with their authenticator app, type the 6-digit code, and **save the 8 recovery codes** shown once. Onboarding opens straight after.
3. Five short steps, one per screen. They can press **Save & finish later** on any screen and come back to the same place. A banner on their dashboard shows progress ("2 of 5 steps done") with a **Continue** button.

| Step | What they enter |
|---|---|
| 1. Your business | Business name, support email, support phone, website (optional), logo (optional) |
| 2. Business registration | **Trade licence number**, registered business address, city |
| 3. Where we pay you | Account holder name, bank name, **IBAN** (UAE IBAN, `AE` + 21 digits), **account number**, **SWIFT code** |
| 4. Authorised contact | Name, role, mobile, email of the responsible person. Optional uploads: Emirates ID or passport, bank letter |
| 5. Fees & agreement | Sees their fee percentage and how monthly billing works. Ticks one box to agree. Invoice merchants are told they'll get a statement and then an invoice to pay by bank transfer. *Card merchants also add a card on Telr's secure page here, once platform billing is switched on.* |

5. **Review & submit.** They check everything and press **Submit for review**.

You'll get an email, "Onboarding submitted for review", if `ONBOARDING_NOTIFY_EMAIL` is set. The merchant sees a "Thanks, we have your details" page and **cannot edit** until you respond.

Note: a card is only asked for when the merchant is set to **Card** billing *and* billing is switched on for the platform. Invoice merchants never see the card step.

---

## Two-factor sign-in

Every merchant dashboard login needs it: the owner's account and every team member, whatever their role. It can't be skipped. API keys, Magento and webhooks are not affected.

| When | What happens |
|---|---|
| First sign-in | Scan the QR code, enter the 6-digit code, save the 8 recovery codes |
| Every later sign-in | Enter the 6-digit code from the app |
| Phone not to hand | Enter one of the recovery codes instead. Each works once |
| New phone, can still sign in | **Settings → Two-Factor → Set up a new phone** |
| Running low on recovery codes | **Settings → Two-Factor → Generate new codes** |

**Don't set it up for them.** Whoever scans the QR code holds the codes. Until a login has set it up, anyone with its password could do so, so ask new merchants and team members to sign in soon.

### If someone can't get their code

They press **"Can't get your code? Contact Edfundo Pay"** on the code screen. You get an email, "2FA help needed", with their business, name, email, any phone number and message, and a link to the merchant in admin. It goes to `SUPPORT_EMAIL`, or to all admin accounts if that isn't set.

1. **Confirm it really is them.** Call a number you already hold for the business (the trade licence file, the onboarding contact), not only the number typed into the request. Someone with a stolen password could send the same request. For a team member, you can also confirm with the account owner.
2. Admin → **Merchants** → open the merchant → **Two-factor sign-in** card → **Reset 2FA** next to the right person.
3. They get an email saying it was reset. Tell them to delete the old "Edfundo Pay" entry from their app, sign in, and scan the new QR code.

If you have any doubt about who is asking, don't reset. If you think a password has been stolen, have the real owner of that login change it with **Forgot password** before you reset anything. (Unticking **Account active** blocks sign-in, but it also stops their payers paying, so keep it for serious cases.)

---

## Step 3. Review the submission (admin)

Admin → **Merchants**. A banner at the top shows how many are waiting ("1 merchant waiting for onboarding review"), with a **Show only these** button. Open the merchant. The **Onboarding** card shows everything they submitted: business, bank, contact, the date the agreement was accepted and by whom, and the documents.

**Check:**

- The account holder name matches the trade licence name, and the trade licence number looks right.
- The IBAN looks right and belongs to that business (the bank letter, if uploaded, should show the same IBAN).
- The contact person makes sense for the business.

**If something is wrong:** type exactly what needs to change in the box and click **Send back for changes**. The merchant gets your note by email, sees it on their dashboard and in onboarding, fixes it and resubmits. They keep everything they already entered.

---

## Step 4. Create their Lean destination (admin)

**What this is:** a Lean *destination* is the merchant's bank account registered with Lean, so Lean knows where to send each parent's payment. You create it once per merchant. Lean gives you back an **ID**, and you save that ID on the merchant. Approval is **refused until the merchant has one**.

**Where to start:** Admin → **Merchants** → open the merchant. In the **Onboarding** card, the amber notice says "Before approving, **create their Lean destination**". Click that link. (Using the **Lean Destinations** item in the left menu works too, but the form is then blank.)

### 4a. Check the form

The form opens **pre-filled** from what the merchant entered. Nothing is sent to Lean yet.

| Field | What it should be |
|---|---|
| Display Name | Their trading name, for your reference. Can be edited |
| Legal Account Holder Name | Exactly as on the bank account, **letters, numbers and spaces only**. Punctuation is already removed ("FZ-LLC" becomes "FZLLC"). Lean rejects anything else |
| Address, City | Their registered address (from the trade licence) |
| Account Number, SWIFT Code, IBAN | From the bank step. Compare the IBAN with the bank letter if they uploaded one |
| Bank Type | Leave as **SME** (a business account). Only choose RETAIL for a personal account |
| Trade License Number | From the registration step. Compare it with the trade licence |

> On **production** this creates a **real destination on Lean's live system**, and parents' money is paid into this account. Check the IBAN and account number twice before you continue. If Lean refuses (wrong IBAN, account number, SWIFT code, or a name with punctuation), you see a red message with Lean's reason. Correct the field and submit again.

### 4b. Create it

1. Click **Create Destination**. When you opened the form from the merchant's Onboarding card, a purple note at the top says "For *the merchant's name*. When Lean creates the destination, its ID is saved on this merchant automatically."
2. A **green box appears at the top of the page**: "Destination created and saved on *the merchant's name*. Nothing more to paste." It also shows the ID, a long code with dashes such as `3f2a9b1c-4d5e-6f70-8192-a3b4c5d6e7f8`, for your records.
3. Click **Back to *the merchant's name*** in the green box. The amber notice in the Onboarding card is gone, and **Approve** works.

That's all: you do **not** copy the ID anywhere.

**Two cases where you do something by hand**
- **You opened the form from the left menu** (it was blank and had no purple note). The ID is shown but **not saved anywhere**, and it is not shown again. Copy it, then go to Merchants → the merchant → **Edit**, paste it into **Lean Payment Destination ID** and save. If you lose it, don't create a second destination for the same bank account: look it up in your Lean dashboard, or ask Lean support.
- **The merchant already has a destination ID.** The green box says so and the existing ID is **not replaced**. Only use the new one if you are sure the old one is wrong: paste it in the same Edit field.

**On staging** you don't need to do any of this: staging uses the test destination in its `.env` (see Step 0).

While you're in **Edit**, also check:

| Setting | Guidance |
|---|---|
| **Fee percentage** | Should already be right from step 1. If you change it later, the merchant is asked to agree again, and the Onboarding card warns you if they agreed to a different rate. Use **Send back for changes** if they've already submitted |
| **How they pay the fee** | Invoice (bank transfer) or Card (automatic). Change it here if you agree a different arrangement. Statements already issued keep the way they were issued |
| **Bill this merchant monthly** | Tick it to send them a statement on the 1st of each month. For Card merchants, only tick it once they've registered a card. Nothing is issued until billing is switched on for the platform (see *Billing*) |
| **Let this merchant reconcile their own bank-pending payments** | Optional. Gives them Confirm / Not-received buttons for payments stuck "pending with bank". If off, Edfundo reviews those |
| **Show reward offer** | On by default. Controls the reward banner on their payment pages |

---

## Step 5. Approve

Open the merchant → **Onboarding** card → **Approve** → confirm.

- The merchant is emailed: "You're live on Edfundo Pay".
- Their payment links and product pages now work for payers, and they can send payment links.

**If Approve is refused**, the message says why:

| Message | Fix |
|---|---|
| "Set the Lean destination ID on the merchant first" | Do step 4 |
| "The merchant has no IBAN on file" | They haven't finished the bank step. Send it back or ask them to complete it |
| Lean rejects the destination | Usually a wrong IBAN, account number, SWIFT code or a name with punctuation. Correct it on the form, or send the merchant back to fix their details
| "has not submitted their onboarding for review" | They haven't pressed Submit yet |

---

## After they're live

- **Test it once:** ask them to create a small payment link, pay it with a real or test bank, then check it shows as Paid.
- **Team:** the owner can add colleagues under **Settings → Team** (Owner, Staff or Viewer roles). Each colleague sets up their own two-factor sign-in the first time. Nothing for you to do.
- **API keys / Magento:** if they use the Magento module, the owner creates keys under **Settings → API & Integrations**.
- **Webhook:** if they want payment notifications to their own system, they add a URL in **Settings → Business Profile**.

---

## Billing: Edfundo's monthly fee

Each merchant pays Edfundo a percentage of their completed payments. On the **1st of each month** Edfundo Pay emails them a **statement** for the previous month (Dubai time): completed payments, fee rate and total due. Failed, abandoned and still-pending payments are not counted, and nor are refunds, which aren't tracked in Edfundo Pay.

What happens next depends on **How they pay the fee**:

| | Invoice (bank transfer) | Card (automatic) |
|---|---|---|
| Statement email | Says an invoice for the amount follows separately | Says which card will be charged and when |
| Status in Admin → **Billing** | **Awaiting payment** | **Scheduled**, then **Paid** when charged |
| How it gets paid | You raise the invoice in **Zoho**. When they pay, open Admin → Billing → **Mark paid** and enter the Zoho invoice number or transfer reference | Their card is charged on the 3rd, with two retries if declined |
| Card in onboarding | Never asked for | Asked for at the Fees step |

**To start monthly statements for a merchant:** Edit → tick **Bill this merchant monthly**. Statements are only issued while billing is switched on for the whole platform (`BILLING_ENABLED=true` in the server's `.env`). Before switching it on for the first time, check Admin → Billing for any old **Scheduled** statements from testing and **Void** them, because the daily 09:00 card run would charge them.

**Catching up on earlier months (invoice merchants only):** open the merchant → **Edfundo fee billing** card → **Issue statements for past months**, choose From and To, and tick **Email them to the merchant** if they should receive them. It creates one statement per finished month that had payments, at their current fee rate, and shows the total. Months that already have a statement are left alone. Don't use it for months you've already invoiced by hand, or the merchant is billed twice.

**If a month includes test payments**, don't issue the statement from Edfundo Pay. Export the merchant's payments (Admin → **Payments**, filter by merchant and dates, **Export CSV**), remove the test payments, and send your own statement and Zoho invoice. Statements count every completed payment.

**Statement shows a wrong amount:** **Void** it in Admin → Billing and send a corrected invoice from Zoho. A voided statement is never charged and the merchant no longer sees it.

---

## Troubleshooting

| Problem | What to do |
|---|---|
| Merchant says the welcome link doesn't work | It expires after 7 days and works once. Use **Resend welcome email** |
| Merchant can't sign in at all | Check **Account active** in admin. If they've forgotten the password, they use **Forgot password** on the sign-in page |
| Merchant has lost their phone or their code is refused | See *If someone can't get their code*. A refused code is often an old or staging entry in the app, or a phone clock that isn't set to automatic |
| Merchant didn't get redirected to onboarding | That only happens at the first sign-in. They can open it any time from the banner on their dashboard |
| Merchant is stuck on step 5 (fees) | Only happens for **Card** merchants when platform billing is on. They must tick the box and press **Agree & add card**, then finish on Telr's page. If the card fails, they can try again or a different card. If they should be paying by invoice instead, change **How they pay the fee** to Invoice in Edit and the card step disappears |
| Merchant asks why they got a statement but no invoice | The statement shows the amount. Your invoice comes separately from Zoho. Send it if you haven't yet |
| Merchant wants to change something after submitting | Click **Send back for changes** with a short note. That reopens editing |
| "That email address already has access" when creating | The email is already a merchant login or a team member's. Use a different address |
| Merchant exists already and shouldn't go through onboarding | Create them with **Skip onboarding** ticked (existing live merchants were left untouched when this feature launched) |
| Staging payment won't start ("No Lean payment destination configured") | Staging's `.env` is missing `LEAN_PAYMENT_DESTINATION_ID`, or the merchant has an empty destination. Set it, run `sudo php artisan config:clear` and restart Apache |
| A staging API key gives "unauthorised" on production (or the reverse) | Keys and secrets are separate per environment. Create a new key on the environment they're calling |
| Payers see "This merchant is not able to take payments right now" | The merchant isn't approved yet (or the account is inactive). Approve them, or tick **Account active** |

---

## Quick checklist

- [ ] (API / website merchants) Staging account created, test payment made, webhook and return page tested
- [ ] Trade licence copy and owner email received
- [ ] Merchant created in admin with welcome email ticked and Account active ticked
- [ ] Merchant has set their password, set up two-factor sign-in and submitted onboarding
- [ ] Details reviewed (name, IBAN, contact)
- [ ] Lean destination created and its ID saved on the merchant
- [ ] Fee percentage and billing method (Invoice or Card) correct
- [ ] Approved
- [ ] Test payment confirmed
