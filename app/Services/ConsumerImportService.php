<?php

namespace App\Services;

use App\Models\Consumer;

class ConsumerImportService extends Service
{
    /** Header names accepted for a row's own amount (lower-cased). */
    private const AMOUNT_COLUMNS = ['amount', 'amount (aed)', 'amount aed', 'amount due', 'fee', 'fee (aed)', 'term fee'];

    /**
     * Header names accepted for a row's own card payment link (lower-cased). A bare
     * "payment link" is deliberately not one: that is the heading Edfundo's own
     * payers export uses for the payer's Edfundo Pay link, and re-uploading an
     * export must not turn it into a card link.
     */
    private const CARD_LINK_COLUMNS = ['card link', 'card payment link', 'card url', 'card payment url', 'gateway link', 'gateway url', 'payment gateway link'];

    /** Anything above this is almost certainly a typo (an extra zero, a phone number in the wrong column). */
    private const MAX_AMOUNT = 1000000;

    /**
     * Bulk-create/update Consumer records for a merchant from a CSV of
     * parent/student contacts, so they're ready to check off on the Bulk
     * Invoices page without adding them one at a time first.
     *
     * Expected columns (case-insensitive, order-tolerant): Parent Name,
     * Student/Player Name, Parent Email, Parent Mobile. Matches an existing
     * Consumer for this merchant by email or mobile AND student, so
     * re-uploading the same list updates rather than duplicates, while
     * siblings (same parent contact, different student) stay separate.
     *
     * An optional Amount column (Amount, Amount (AED), Fee, ...) gives that
     * row's own amount; blank means "use the product's fee". A value that isn't
     * a positive number skips the row rather than guessing.
     *
     * An optional Card Link column (Card Link, Card Payment Link, Gateway Link, ...)
     * gives that row's own payment-gateway link, offered as "Pay by card" to payers
     * whose bank isn't supported; blank means "use the product's card link". A value
     * that isn't an http(s) address skips the row rather than guessing.
     *
     * `consumer_ids` lists every contact the file referred to (created or
     * updated), in file order, so the caller can act on exactly those people.
     * `amounts` maps contact id => that contact's own amount (only those rows
     * that had one); `card_links` does the same for card links. `skipped_rows` says which rows were ignored and why (row 1
     * is the header).
     *
     * @return array{rows: int, created: int, updated: int, skipped: int, consumer_ids: list<int>, amounts: array<int, float>, card_links: array<int, string>, skipped_rows: list<array{row: int, reason: string}>}
     */
    public function import(string $csvContents, int $merchantId): array
    {
        $rows = $this->parseRows($csvContents);

        $max = (int) config('invoices.max_import_rows', 5000);
        if (count($rows) > $max) {
            throw new \InvalidArgumentException('That file has ' . count($rows) . ' rows — the limit is ' . number_format($max) . ' per upload. Please split it into smaller files.');
        }

        $stats = ['rows' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'consumer_ids' => [], 'amounts' => [], 'card_links' => [], 'skipped_rows' => [], 'warnings' => []];

        foreach ($rows as $row) {
            $stats['rows']++;

            $name = trim((string) $this->firstValue($row, ['parent name', 'name']));
            $studentName = trim((string) $this->firstValue($row, ['student/player name', 'student name', 'player name', 'student']));
            $email = trim((string) $this->firstValue($row, ['parent email', 'email']));
            $mobile = trim((string) $this->firstValue($row, ['parent mobile', 'parent mobile number', 'mobile', 'mobile number', 'phone']));

            // Excel turns a long number such as 971501234567 into "9.72E+11" and saves
            // that text in the CSV, so the real digits are gone. Never keep it as the
            // person's mobile number: leave it blank and say so.
            $damagedMobile = $mobile !== '' && $this->isDamagedNumber($mobile) ? $mobile : null;
            if ($damagedMobile !== null) {
                $mobile = '';
                $stats['warnings'][] = [
                    'row' => $stats['rows'] + 1,
                    'message' => "mobile number \"{$damagedMobile}\" was changed by Excel, so it was left blank",
                ];
            }

            $normalizedMobile = $this->normalizeMobile($mobile);

            $rawAmount = trim((string) $this->firstValue($row, self::AMOUNT_COLUMNS));
            $amount = $rawAmount === '' ? null : $this->parseAmount($rawAmount);

            $rawCardLink = trim((string) $this->firstValue($row, self::CARD_LINK_COLUMNS));
            $cardLink = $rawCardLink === '' ? null : $this->parseCardLink($rawCardLink);

            $reason = match (true) {
                !$name                                   => 'no parent name',
                !$email && !$normalizedMobile && $damagedMobile !== null => "no email, and the mobile number \"{$damagedMobile}\" was changed by Excel (save the mobile column as Text and upload again)",
                !$email && !$normalizedMobile            => 'no email or mobile number',
                $rawAmount !== '' && $amount === null    => "amount \"{$rawAmount}\" is not a valid amount (use a number such as 14500 or 14,500.50)",
                $rawCardLink !== '' && $cardLink === null => "card link \"{$rawCardLink}\" is not a valid web address (it must start with https://)",
                default                                  => null,
            };

            if ($reason !== null) {
                $stats['skipped']++;
                $stats['skipped_rows'][] = [
                    'row'    => $stats['rows'] + 1, // +1: the header is row 1
                    'reason' => $reason,
                ];
                continue;
            }

            $candidates = Consumer::where('merchant_id', $merchantId)
                ->where(function ($q) use ($email, $normalizedMobile) {
                    if ($email) {
                        $q->orWhere('email', $email);
                    }
                    if ($normalizedMobile) {
                        $q->orWhere('mobile_number', 'like', '%' . $normalizedMobile);
                    }
                })
                ->orderBy('id')
                ->get();

            $consumer = $this->pickMatch($candidates, $studentName);

            if ($consumer) {
                $consumer->update([
                    'name' => $name ?: $consumer->name,
                    'student_name' => $studentName ?: $consumer->student_name,
                    'email' => $email ?: $consumer->email,
                    'mobile_number' => $mobile ?: $consumer->mobile_number,
                ]);
                $stats['updated']++;
            } else {
                $consumer = Consumer::create([
                    'merchant_id' => $merchantId,
                    'name' => $name,
                    'student_name' => $studentName ?: null,
                    'email' => $email ?: null,
                    'mobile_number' => $mobile ?: null,
                ]);
                $stats['created']++;
            }

            if (!in_array($consumer->id, $stats['consumer_ids'], true)) {
                $stats['consumer_ids'][] = $consumer->id;
            }

            if ($amount !== null) {
                $stats['amounts'][$consumer->id] = $amount;
            }

            if ($cardLink !== null) {
                $stats['card_links'][$consumer->id] = $cardLink;
            }
        }

        return $stats;
    }

    /**
     * Which existing record (if any) a CSV row refers to. One parent with two
     * children shares an email and mobile across two rows but needs two
     * records — each child gets their own invoice — so when the row names a
     * student, only a record for that same student (or one that has no
     * student yet) is a match. Without a student on the row, any record with
     * the same email/mobile is.
     *
     * @param \Illuminate\Support\Collection<int, Consumer> $candidates
     */
    private function pickMatch($candidates, string $studentName): ?Consumer
    {
        if ($studentName === '') {
            return $candidates->first();
        }

        $wanted = mb_strtolower($studentName);

        $sameStudent = $candidates->first(
            fn (Consumer $c) => $c->student_name !== null && mb_strtolower(trim($c->student_name)) === $wanted
        );

        return $sameStudent ?? $candidates->first(
            fn (Consumer $c) => $c->student_name === null || trim($c->student_name) === ''
        );
    }

    /**
     * "14,500", "AED 14500.50", "14 500" -> a positive amount with at most two
     * decimals, or null when it isn't one.
     */
    private function parseAmount(string $raw): ?float
    {
        $clean = preg_replace('/(?i:aed|dhs?|dirhams?)|[\s,]/u', '', $raw);

        if (!preg_match('/^\d+(\.\d{1,2})?$/', $clean)) {
            return null;
        }

        $value = round((float) $clean, 2);

        return $value > 0 && $value <= self::MAX_AMOUNT ? $value : null;
    }

    /** A payment-gateway address: http(s) only, no longer than the column allows. */
    private function parseCardLink(string $raw): ?string
    {
        return strlen($raw) <= 2048
            && filter_var($raw, FILTER_VALIDATE_URL)
            && preg_match('#^https?://#i', $raw)
            ? $raw
            : null;
    }

    private function firstValue(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row) && $row[$key] !== null && $row[$key] !== '') {
                return $row[$key];
            }
        }

        return null;
    }

    /** "9.72E+11": a long number after Excel has rounded it into scientific notation. */
    private function isDamagedNumber(string $value): bool
    {
        return (bool) preg_match('/^\d(\.\d+)?E[+-]?\d+$/i', trim($value));
    }

    /**
     * Strips everything but digits and compares on the last 9 — UAE mobile
     * subscriber numbers are always 9 digits regardless of whether the
     * source formats with +971, 971, or a leading 0. Same guard as
     * ReferralImportService against Excel's scientific-notation mangling of
     * long numeric-looking cells.
     */
    private function normalizeMobile(?string $mobile): ?string
    {
        if (!$mobile) {
            return null;
        }

        if ($this->isDamagedNumber($mobile)) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $mobile);

        return $digits && strlen($digits) >= 9 ? substr($digits, -9) : null;
    }

    /**
     * @return array<int, array<string, string|null>>
     */
    private function parseRows(string $csvContents): array
    {
        // Strip a UTF-8 BOM if present — common when exported from Excel.
        $csvContents = preg_replace('/^\xEF\xBB\xBF/', '', $csvContents);

        $lines = preg_split('/\r\n|\r|\n/', trim($csvContents));
        if (empty($lines)) {
            return [];
        }

        $delimiter = substr_count($lines[0], "\t") > substr_count($lines[0], ',') ? "\t" : ',';

        $header = array_map(
            fn ($h) => strtolower(trim($h, " \t\n\r\0\x0B\"")),
            str_getcsv(array_shift($lines), $delimiter)
        );

        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $fields = array_map(
                fn ($f) => trim((string) $f, " \t\n\r\0\x0B\""),
                str_getcsv($line, $delimiter)
            );

            // Tolerate a row with a different field count than the header.
            $fields = array_slice(array_pad($fields, count($header), null), 0, count($header));

            $rows[] = array_combine($header, $fields);
        }

        return $rows;
    }
}
