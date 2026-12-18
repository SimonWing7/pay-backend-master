<?php

namespace App\Http\Controllers;

use App\Models\XeroConnection;
use App\Models\XeroInvoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Where a merchant's Xero "Pay now" button lands. Xero fills the invoice number
 * and amount due into the button's address; we find the payment link we made for
 * that invoice and send the payer to it. Nothing about the invoice is shown
 * unless the number and the amount both match.
 */
class PublicXeroPayController extends Controller
{
    public function show(Request $request, string $key)
    {
        $connection = config('xero.enabled')
            ? XeroConnection::where('pay_key', $key)->first()
            : null;

        $number = trim((string) $request->query('inv'));
        $amount = $this->amount((string) $request->query('amount'));

        $xeroInvoice = ($connection && $number !== '' && $amount !== null)
            ? XeroInvoice::with('invoice')
                ->where('merchant_id', $connection->merchant_id)
                ->where('xero_invoice_number', $number)
                ->first()
            : null;

        if ($xeroInvoice && $xeroInvoice->invoice && abs((float) $xeroInvoice->amount - $amount) < 0.01) {
            return redirect()->route('public.invoice.show', $xeroInvoice->invoice->uuid);
        }

        // Says what Xero sent, so a placeholder Xero does not fill in shows up in the log.
        if ($connection) {
            Log::info('Xero pay button: no match', ['merchant_id' => $connection->merchant_id, 'inv' => mb_substr($number, 0, 40), 'amount' => mb_substr((string) $request->query('amount'), 0, 40)]);
        }

        return response()->view('public.xero-pay-error', [], 404);
    }

    /** "100", "100.00", "AED 1,250.50" -> 1250.5; null when there is no number in it. */
    private function amount(string $raw): ?float
    {
        $clean = str_replace(',', '', preg_replace('/[^0-9.,]/', '', $raw) ?? '');

        return is_numeric($clean) ? round((float) $clean, 2) : null;
    }
}
