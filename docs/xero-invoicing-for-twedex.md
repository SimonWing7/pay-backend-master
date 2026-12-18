# Edfundo Pay and Xero: invoices and payments for your trips

**For Twedex, December 2026**

As discussed on our call: each parent gets their own invoice from your Xero, with a **Pay by Bank** button on it. The parent pays through Edfundo Pay, and the payment is recorded against that invoice in Xero.

## How it works

1. You set up the trip in Edfundo Pay and upload the list of parents with their amounts.
2. Edfundo Pay creates one invoice per parent in your Xero, using the income account for that trip. Each invoice carries a **Pay by Bank** button.
3. You send the invoices from Xero, as you do today.
4. The parent opens their invoice and clicks **Pay by Bank**. That takes them straight to the payment page for that invoice, where they pay from their banking app. They type nothing in.
5. Once the bank confirms, usually within a minute, Edfundo Pay records the payment against the invoice and Xero shows it as **Paid**.
6. When the deposit reaches your Xero bank feed, Xero offers it as a match for that payment and you approve it with one click. The payment carries the same wording as the bank statement, so Xero can pair each deposit with the right parent even when many parents pay the same amount.

## What you get

- An invoice per parent in Xero, Xero's own list of unpaid invoices, and invoices sent from Xero.
- No retyping: the right contact, amount and trip account on every invoice.
- Each deposit equals what the parent paid.

## What is working and what is not yet

**Working today** (tested on our own Xero account, one invoice at a time): connecting Xero, creating an invoice with the Pay by Bank button, the parent paying from that button, the payment recorded against the invoice, and one-click reconciliation.

**Still to build:** creating all of a trip's invoices in one step from the uploaded list, and flagging an invoice that has been voided or paid another way in Xero so it cannot be paid twice.

**To check with you:** how the button looks on a UAE e-invoice, and which tax treatment your invoices need.

## One-off setup for you

1. Connect your Xero organisation (it must use AED), then choose the bank account the money is paid into and the income account for trips. A trip can have its own income account.
2. In Xero, add Edfundo Pay as an online payment service (a "Custom payment URL" with the button text "Pay by Bank") and assign it to your invoice template. We give you the address and the steps. It takes a few minutes.

## Fees

This differs from Stripe. Stripe takes its fee before paying you, so Xero shows the payment less the fee and a separate fee line. With Edfundo Pay the parent's bank pays you the full amount. Edfundo's fee is billed to you separately once a month. In Xero each payment therefore shows in full, and our fee appears as one monthly charge.

## True for all payments

- Parents pay by bank. Today this works with a limited set of UAE banks, and we are working to add more. Cards can still go through your own payment gateway.
- A payment is recorded in Xero only once the bank has confirmed it. Most confirm quickly. Some take longer.
- Reconciliation is one click per payment. Xero never reconciles without you.

## Questions for you

1. Which tax treatment should the invoices carry? Today they are created with no VAT, so please check with your accountant.
2. Do you send these as e-invoices? We need to see how the button appears on one.
3. Should a payment that has no invoice, such as a one-off link, also appear in Xero as received money, or not at all?
4. Do you want a due date on each invoice, and reminders to parents who have not paid, from Edfundo Pay or from Xero?
5. Roughly how many trips, parents and payments a month?

## Next step

We finish the one-step creation of a trip's invoices, then run one trip as a pilot: connect Xero, add the button, create the invoices, you send them, and we check the first payments together.
