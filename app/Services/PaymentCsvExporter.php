<?php

namespace App\Services;

use App\Models\AppUserPayment;
use Illuminate\Support\Collection;

/**
 * Builds the payments CSV used by the admin and merchant exports.
 *
 * Besides the fixed columns it adds one column for every custom field that
 * appears on the exported payments (e.g. "Child's name" captured on the
 * payment page), so nothing the payer typed is left out.
 */
class PaymentCsvExporter
{
    /**
     * @param Collection<int, AppUserPayment> $payments
     */
    public function build(Collection $payments, bool $includeMerchant = false): string
    {
        $payments->loadMissing([
            'invoice.merchant', 'invoice.merchantEntity', 'invoice.consumer', 'invoice.invoiceDetails.consumer',
        ]);

        // Custom-field columns in first-seen order. Matched case-insensitively
        // so "Child's name" and "child's name" end up in one column.
        $customColumns = [];
        foreach ($payments as $payment) {
            foreach ($this->customValues($payment) as $label => $_) {
                $customColumns[mb_strtolower(trim((string) $label))] ??= trim((string) $label);
            }
            // Fields the link asks for but this payer left blank still get a column.
            foreach ($payment->invoice?->custom_fields ?? [] as $field) {
                if (!empty($field['label'])) {
                    $customColumns[mb_strtolower(trim($field['label']))] ??= trim($field['label']);
                }
            }
        }

        $header = array_merge(
            ['Payment ID', 'Initiated Date', 'Completed Date'],
            $includeMerchant ? ['Merchant'] : [],
            ['Entity', 'Customer Name', 'Customer Email', 'Customer Mobile', 'Student / Player',
             'Payment Link Title', 'Reference', 'Amount (AED)', 'Status', 'Lean Reference', 'Payment Link ID'],
            array_values($customColumns)
        );

        $csv = "\xEF\xBB\xBF" . $this->line($header);

        foreach ($payments as $payment) {
            $invoice  = $payment->invoice;
            $consumer = $invoice?->consumer;

            // Open links: details submitted on the payment page.
            // Consumer-linked invoices (API / payers): the consumer record.
            $students = $invoice?->invoiceDetails
                ->map(fn ($line) => $line->consumer?->student_name ?: $line->consumer?->name)
                ->filter()->unique()->values() ?? collect();
            if ($students->isEmpty() && $consumer?->student_name) {
                $students = collect([$consumer->student_name]);
            }

            $custom = [];
            foreach ($this->customValues($payment) as $label => $value) {
                $custom[mb_strtolower(trim((string) $label))] = is_scalar($value) ? (string) $value : json_encode($value);
            }

            $row = array_merge(
                [
                    $payment->id,
                    $payment->created_at->dubai()->format('d/m/Y H:i'),
                    $payment->flow_success_at?->dubai()->format('d/m/Y H:i') ?? '',
                ],
                $includeMerchant ? [$invoice?->merchant?->name ?? ''] : [],
                [
                    $invoice?->merchantEntity?->name ?? '',
                    $payment->customer_name   ?? $consumer?->name          ?? '',
                    $payment->customer_email  ?? $consumer?->email         ?? '',
                    $payment->customer_mobile ?? $consumer?->mobile_number ?? '',
                    $students->implode(', '),
                    $invoice?->invoiceDetails->pluck('title')->filter()->implode(' | ') ?? '',
                    $invoice?->reference ?? '',
                    number_format($invoice?->total_fee ?? 0, 2),
                    $payment->status->label(),
                    $payment->lean_payment_intent_id ?? '',
                    $invoice?->uuid ?? '',
                ],
                array_map(fn ($key) => $custom[$key] ?? '', array_keys($customColumns))
            );

            $csv .= $this->line($row);
        }

        return $csv;
    }

    /** @return array<string, mixed> label => value the payer entered */
    private function customValues(AppUserPayment $payment): array
    {
        $raw = $payment->custom_field_values;
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        return is_array($raw) ? $raw : [];
    }

    private function line(array $values): string
    {
        return implode(',', array_map(
            fn ($v) => '"' . str_replace('"', '""', $this->safe((string) $v)) . '"',
            $values
        )) . "\n";
    }

    /**
     * Spreadsheet formula injection: text a payer typed (a child's name, a
     * note) could start with = + - @ and run as a formula when the school
     * opens the file. Prefix those with an apostrophe. Plain phone numbers
     * like +971501234567 are left alone.
     */
    private function safe(string $value): string
    {
        if ($value !== '' && preg_match('/^[=+\-@\t\r]/', $value) && !preg_match('/^[+\-]?[0-9][0-9 ()\-.]*$/', $value)) {
            return "'" . $value;
        }

        return $value;
    }
}
