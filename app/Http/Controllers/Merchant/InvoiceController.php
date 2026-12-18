<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Mail\InvoicePaymentLinkMail;
use App\Services\InvoiceService;
use App\Services\GroupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InvoiceController extends Controller
{
    public function __construct(
        protected InvoiceService $invoiceService,
        protected GroupService $groupService
    ) {
    }

    public function index(Request $request): View
    {
        $merchantId = $request->user()->id;
        $filters = [
            'status' => $request->get('status'),
            'consumer_id' => $request->get('consumer_id'),
            'entity_id' => $request->get('entity_id'),
            'group_id' => $request->get('group_id'),
            'date_from' => $request->get('date_from'),
            'date_to' => $request->get('date_to'),
            'search' => $request->get('search'),
        ];
        $sortBy = $request->get('sort_by', 'created_at');
        $sortDir = $request->get('sort_dir', 'desc');
        $perPage = $request->get('per_page', 15);

        $invoices = $this->invoiceService->getAllByMerchant($merchantId, $filters, $sortBy, $sortDir, $perPage);
        $consumers = \App\Models\Consumer::where('merchant_id', $merchantId)->get();
        $groups = $this->groupService->getAllByMerchant($merchantId);
        $entities = \App\Models\MerchantEntity::where('merchant_id', $merchantId)->get();
        return view('merchant.invoices.index', compact('invoices', 'consumers', 'groups', 'entities'));
    }

    public function create(Request $request): View
    {
        $merchantId = $request->user()->id;
        $consumers = \App\Models\Consumer::where('merchant_id', $merchantId)->get();
        $products = \App\Models\Product::where('merchant_id', $merchantId)->get();
        $groups = \App\Models\Group::where('merchant_id', $merchantId)->with('consumers')->get();
        $entities = \App\Models\MerchantEntity::where('merchant_id', $merchantId)->get();
        $preselectedConsumerId = $request->get('consumer_id');
        return view('merchant.invoices.create', compact('consumers', 'products', 'groups', 'entities', 'preselectedConsumerId'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'consumer_id'                       => ['nullable', Rule::exists('consumers', 'id')->where('merchant_id', $request->user()->id)],
            'total_fee'                         => 'required|numeric|min:0.01',
            'invoice_details'                   => 'required|array|min:1',
            'invoice_details.*.product_id'      => ['nullable', Rule::exists('products', 'id')->where('merchant_id', $request->user()->id)],
            'invoice_details.*.fee'             => 'required|numeric|min:0.01',
            'invoice_details.*.title'           => 'required|string|max:255',
            'merchant_entity_id'                => ['nullable', Rule::exists('merchant_entities', 'id')->where('merchant_id', $request->user()->id)],
            'link_type'                         => 'nullable|string|in:open,personal',
            'max_payments'                      => 'nullable|integer|min:1|max:100000',
            'due_date'                          => 'nullable|date|after_or_equal:today',
            'fallback_payment_url'              => 'nullable|url:https,http|max:2048',
            'close_after_due'                   => 'nullable|boolean',
            'reference'                         => 'nullable|string|max:100',
            'new_consumer_name'                 => 'nullable|string|max:255',
            'new_consumer_email'                => 'nullable|email|max:255',
            'new_consumer_mobile'               => 'nullable|string|max:50',
            'custom_fields'                     => 'nullable|array|max:5',
            'custom_fields.*.label'             => 'required_with:custom_fields.*|string|max:100',
            'custom_fields.*.required'          => 'nullable',
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        $data = $validator->validated();
        $data['merchant_id'] = $request->user()->id;

        // Normalise custom_fields: filter empty labels and cast required to bool
        if (!empty($data['custom_fields'])) {
            $data['custom_fields'] = collect($data['custom_fields'])
                ->filter(fn($f) => !empty($f['label']))
                ->map(fn($f) => [
                    'label'    => trim($f['label']),
                    'required' => (bool) ($f['required'] ?? false),
                ])
                ->values()
                ->toArray();

            if (empty($data['custom_fields'])) {
                $data['custom_fields'] = null;
            }
        } else {
            $data['custom_fields'] = null;
        }

        // If personal link with a new individual, create them on the fly (or reuse if email already exists)
        if (
            $request->input('link_type') === 'personal' &&
            !$request->input('consumer_id') &&
            $request->input('new_consumer_name')
        ) {
            $email  = $request->input('new_consumer_email') ?: null;
            $mobile = $request->input('new_consumer_mobile') ?: null;

            // Check if an individual with the same email or mobile already exists for this merchant
            $consumer = \App\Models\Consumer::where('merchant_id', $data['merchant_id'])
                ->where(function ($q) use ($email, $mobile) {
                    if ($email)  $q->orWhere('email', $email);
                    if ($mobile) $q->orWhere('mobile_number', $mobile);
                })
                ->first();

            // Create them only if no match found
            if (!$consumer) {
                $consumer = \App\Models\Consumer::create([
                    'merchant_id'   => $data['merchant_id'],
                    'name'          => $request->input('new_consumer_name'),
                    'email'         => $email,
                    'mobile_number' => $mobile,
                ]);
            }

            $data['consumer_id'] = $consumer->id;
        }

        // A personal link made in the dashboard stays open until it is paid or
        // the merchant archives it: it does not time out after 24 hours and a
        // declined attempt does not close it, so the payer can retry. That is
        // what the 'batch' type already does (see ExpireStaleInvoices and
        // LeanWebhookController). Links created through the API keep the
        // documented one-shot behaviour (24 hours, closed by one failure).
        if (($data['link_type'] ?? 'personal') === 'personal') {
            $data['link_type'] = 'batch';
        }

        $this->invoiceService->create($data);

        return redirect()->route('merchant.invoices.index')
            ->with('success', 'Payment link created successfully');
    }

    public function show(Request $request, int $id): View
    {
        $merchantId = $request->user()->id;
        $invoice = $this->invoiceService->getById($id, $merchantId);

        if (!$invoice) {
            abort(404, 'Invoice not found');
        }

        return view('merchant.invoices.show', compact('invoice'));
    }

    public function resendLink(Request $request, int $id): RedirectResponse
    {
        $merchantId = $request->user()->id;
        $invoice = $this->invoiceService->getById($id, $merchantId);

        if (!$invoice) {
            abort(404, 'Invoice not found');
        }

        if (!$request->user()->isOnboarded()) {
            return redirect()->back()->with('error', 'Payment links can be sent once Edfundo has approved your account. Finish your set-up and we\'ll review it as soon as possible.');
        }

        if (!$invoice->consumer?->email) {
            return redirect()->back()->with('error', 'This individual has no email address on file.');
        }

        if ($invoice->isInXero()) {
            return redirect()->back()->with('error', 'This payer has an invoice in Xero, so their payment request is sent from Xero.');
        }

        try {
            Mail::to($invoice->consumer->email)->send(new InvoicePaymentLinkMail($invoice));
            $invoice->forceFill(['link_email_status' => 'sent', 'link_emailed_at' => now(), 'link_email_error' => null])->save();
            return redirect()->back()->with('success', "Payment link sent to {$invoice->consumer->email}.");
        } catch (\Throwable $e) {
            Log::error('Resend payment-link email failed', ['invoice_id' => $invoice->id, 'error' => $e->getMessage()]);
            $invoice->forceFill(['link_email_status' => 'failed', 'link_email_error' => mb_substr($e->getMessage(), 0, 250)])->save();
            return redirect()->back()->with('error', 'Could not send the email — please try again.');
        }
    }

    public function edit(Request $request, int $id): View
    {
        $merchantId = $request->user()->id;
        $invoice = $this->invoiceService->getById($id, $merchantId);

        if (!$invoice) {
            abort(404, 'Invoice not found');
        }

        // Reached from a product's payer list: Back and Save return there.
        $fromProduct = $this->productFromRequest($request, $merchantId);

        return view('merchant.invoices.edit', compact('invoice', 'fromProduct'));
    }

    /** The product a payer's edit page was opened from, if it is this merchant's. */
    private function productFromRequest(Request $request, int $merchantId): ?\App\Models\Product
    {
        $id = $request->input('product');

        return is_numeric($id)
            ? \App\Models\Product::where('id', $id)->where('merchant_id', $merchantId)->first()
            : null;
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $merchantId = $request->user()->id;
        $invoice = $this->invoiceService->getById($id, $merchantId);

        if (!$invoice) {
            abort(404, 'Invoice not found');
        }

        // Status can only be changed by the payment callback, never by the merchant manually
        if ($invoice->status->value === 10) {
            // Paid invoices are fully locked
            return redirect()->route('merchant.invoices.show', $invoice->id)
                ->with('info', 'Paid payment links cannot be edited.');
        }

        $validator = Validator::make($request->all(), [
            'total_fee'                => 'sometimes|numeric|min:0.01',
            'reference'                => 'nullable|string|max:100',
            'max_payments'             => 'nullable|integer|min:1|max:100000',
            'due_date'                 => 'nullable|date',
            'fallback_payment_url'     => 'nullable|url:https,http|max:2048',
            'close_after_due'          => 'nullable|boolean',
            'custom_fields'            => 'nullable|array|max:5',
            'custom_fields.*.label'    => 'required_with:custom_fields.*|string|max:100',
            'custom_fields.*.required' => 'nullable',
        ]);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput();
        }

        // The invoice in Xero is already written with this amount and Xero's button
        // checks it, so changing it here would stop that payer being able to pay.
        if (isset($validator->validated()['total_fee'])
            && abs((float) $validator->validated()['total_fee'] - (float) $invoice->total_fee) >= 0.01
            && \App\Models\XeroInvoice::where('invoice_id', $invoice->id)->where('status', \App\Models\XeroInvoice::CREATED)->exists()) {
            return redirect()->back()->withInput()->with('error', 'This payer already has an invoice in Xero, so the amount can\'t be changed here. Void that invoice in Xero first, then remove and re-add the payer with the new amount.');
        }

        // Never allow status to be changed via this endpoint
        $updateData = collect($validator->validated())->except(['status'])->toArray();

        // Normalise custom_fields: filter empty labels and cast required to bool
        if (!empty($updateData['custom_fields'])) {
            $updateData['custom_fields'] = collect($updateData['custom_fields'])
                ->filter(fn($f) => !empty($f['label']))
                ->map(fn($f) => [
                    'label'    => trim($f['label']),
                    'required' => (bool) ($f['required'] ?? false),
                ])
                ->values()
                ->toArray();

            if (empty($updateData['custom_fields'])) {
                $updateData['custom_fields'] = null;
            }
        } else {
            $updateData['custom_fields'] = null;
        }

        // Without a due date there is nothing to close after.
        if (array_key_exists('due_date', $updateData) && empty($updateData['due_date'])) {
            $updateData['close_after_due'] = false;
        }

        // A place limit only makes sense on an open link.
        if (($invoice->link_type ?? 'personal') !== 'open') {
            unset($updateData['max_payments']);
        }

        // A payment link with several lines (a family with one line per child)
        // keeps its total as the sum of its lines, so the total isn't edited here.
        if ($invoice->invoiceDetails()->count() > 1) {
            unset($updateData['total_fee']);
        }

        $this->invoiceService->update($invoice, $updateData);

        // The one line shown to the payer carries the same amount as the total.
        if (isset($updateData['total_fee']) && $invoice->invoiceDetails()->count() === 1) {
            $invoice->invoiceDetails()->update(['fee' => $updateData['total_fee']]);
        }

        $fromProduct = $this->productFromRequest($request, $merchantId);
        if ($fromProduct) {
            return redirect()->route('merchant.products.show', $fromProduct->id)
                ->with('success', 'Payer updated.');
        }

        return redirect()->route('merchant.invoices.index')
            ->with('success', 'Invoice updated successfully');
    }

    public function delete(Request $request, int $id): RedirectResponse
    {
        $merchantId = $request->user()->id;
        $invoice = $this->invoiceService->getById($id, $merchantId);

        if (!$invoice) {
            abort(404, 'Invoice not found');
        }

        $this->invoiceService->delete($invoice);

        return redirect()->route('merchant.invoices.index')
            ->with('success', 'Invoice deleted successfully');
    }

    public function archive(Request $request, int $id): RedirectResponse
    {
        $merchantId = $request->user()->id;
        $invoice = $this->invoiceService->getById($id, $merchantId);

        if (!$invoice) {
            abort(404, 'Invoice not found');
        }

        $this->invoiceService->update($invoice, ['status' => \App\Enums\InvoiceStatus::Archived->value]);

        return redirect()->route('merchant.invoices.index')
            ->with('success', 'Payment link archived.');
    }

    public function unarchive(Request $request, int $id): RedirectResponse
    {
        $merchantId = $request->user()->id;
        $invoice = $this->invoiceService->getById($id, $merchantId);

        if (!$invoice) {
            abort(404, 'Invoice not found');
        }

        $this->invoiceService->update($invoice, ['status' => \App\Enums\InvoiceStatus::Draft->value]);

        return redirect()->route('merchant.invoices.index', ['status' => 30])
            ->with('success', 'Payment link restored to draft.');
    }
}

