<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\Services\PayerService;
use App\Services\ProductService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductController extends Controller
{
    public function __construct(
        protected ProductService $productService,
        protected PayerService $payerService
    ) {
    }

    public function index(Request $request): View
    {
        $merchantId = $request->user()->id;
        $filters = [
            'search' => $request->get('search'),
            'min_fee' => $request->get('min_fee'),
            'max_fee' => $request->get('max_fee'),
            'entity_id' => $request->get('entity_id'),
            'state' => $request->get('status'), // filter-sort component uses 'status' as the field name
        ];
        $sortBy = $request->get('sort_by', 'created_at');
        $sortDir = $request->get('sort_dir', 'desc');
        $perPage = $request->get('per_page', 15);

        $products = $this->productService->getAllByMerchant($merchantId, $filters, $sortBy, $sortDir, $perPage);
        $entities = \App\Models\MerchantEntity::where('merchant_id', $merchantId)->get();
        return view('merchant.products.index', compact('products', 'entities'));
    }

    public function create(Request $request): View
    {
        $entities = \App\Models\MerchantEntity::where('merchant_id', $request->user()->id)->get();
        return view('merchant.products.create', compact('entities'));
    }

    public function store(Request $request): RedirectResponse
    {
        $merchantId = $request->user()->id;

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'description' => 'required|string',
            'fee' => 'required|numeric|min:0',
            'merchant_entity_id' => ['nullable', \Illuminate\Validation\Rule::exists('merchant_entities', 'id')->where('merchant_id', $merchantId)],
            'fallback_payment_url'              => 'nullable|url:https,http|max:2048',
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
        $data['merchant_id'] = $merchantId;
        $data['state'] = $data['state'] ?? 'active'; // Default to 'active' if not provided
        $data['custom_fields'] = $this->normaliseCustomFields($data['custom_fields'] ?? null);

        $product = $this->productService->create($data);

        // Straight to the product so the next step — adding the people who need
        // to pay — is right there.
        return redirect()->route('merchant.products.show', $product->id)
            ->with('success', "Product created. Now add the people who need to pay for \"{$product->name}\".");
    }

    public function show(Request $request, int $id): View
    {
        $merchantId = $request->user()->id;
        $product = $this->productService->getById($id, $merchantId);

        if (!$product) {
            abort(404, 'Product not found');
        }

        $payments = $this->productService->getPaymentsForProduct($product, $merchantId);
        $totalPayments = $payments->count();
        $totalAmount = $payments->where('status', \App\Enums\PaymentStatus::Complete)->sum(function ($payment) {
            return $payment->invoice->total_fee ?? 0;
        });

        $summary = $this->payerService->summary($product);
        $payers = $this->payerService->paginate($product, [
            'status' => $request->get('status'),
            'link'   => $request->get('link'),
            'q'      => $request->get('q'),
        ]);
        $reminders = $product->reminders()->orderBy('send_date')->get();
        $xero = $this->xeroInvoicing($request, $product);

        return view('merchant.products.show', compact('product', 'payments', 'totalPayments', 'totalAmount', 'summary', 'payers', 'reminders', 'xero'));
    }

    public function edit(Request $request, int $id): View
    {
        $merchantId = $request->user()->id;
        $product = $this->productService->getById($id, $merchantId);

        if (!$product) {
            abort(404, 'Product not found');
        }

        $entities = \App\Models\MerchantEntity::where('merchant_id', $merchantId)->get();

        return view('merchant.products.edit', compact('product', 'entities'));
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $merchantId = $request->user()->id;
        $product = $this->productService->getById($id, $merchantId);

        if (!$product) {
            abort(404, 'Product not found');
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:255',
            'description' => 'sometimes|string',
            'fee' => 'sometimes|numeric|min:0',
            'state' => 'sometimes|in:active,archived',
            'merchant_entity_id' => ['nullable', \Illuminate\Validation\Rule::exists('merchant_entities', 'id')->where('merchant_id', $merchantId)],
            'fallback_payment_url'              => 'nullable|url:https,http|max:2048',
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
        $data['custom_fields'] = $this->normaliseCustomFields($data['custom_fields'] ?? null);

        $this->productService->update($product, $data);

        return redirect()->route('merchant.products.index')
            ->with('success', 'Product updated successfully');
    }

    public function delete(Request $request, int $id): RedirectResponse
    {
        $merchantId = $request->user()->id;
        $product = $this->productService->getById($id, $merchantId);

        if (!$product) {
            abort(404, 'Product not found');
        }

        // Check if product has any invoices
        if ($product->invoiceDetails()->exists()) {
            // Archive instead of delete if product has invoices
            $this->productService->update($product, ['state' => 'archived']);
            return redirect()->route('merchant.products.index')
                ->with('success', 'Product archived successfully because it has associated invoices');
        }

        $this->productService->delete($product);

        return redirect()->route('merchant.products.index')
            ->with('success', 'Product deleted successfully');
    }

    public function toggleState(Request $request, int $id): RedirectResponse
    {
        $merchantId = $request->user()->id;
        $product = $this->productService->getById($id, $merchantId);

        if (!$product) {
            abort(404, 'Product not found');
        }

        $this->productService->toggleState($product);
        $newState = $product->fresh()->state;

        return redirect()->back()
            ->with('success', "Product state changed to {$newState} successfully");
    }

    public function exportPayments(Request $request, int $id): \Illuminate\Http\Response
    {
        $merchantId = $request->user()->id;
        $product = $this->productService->getById($id, $merchantId);

        if (!$product) {
            abort(404, 'Product not found');
        }

        $payments = $this->productService->getPaymentsForProduct($product, $merchantId);

        $filename = 'product_' . $product->id . '_payments_' . date('Y-m-d_His') . '.csv';

        $csv = app(\App\Services\PaymentCsvExporter::class)->build($payments);

        return response($csv, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    /**
     * Filter out empty labels and cast 'required' to a real bool, same
     * normalisation Invoice custom fields already use.
     */
    private function normaliseCustomFields(?array $customFields): ?array
    {
        if (empty($customFields)) {
            return null;
        }

        $normalised = collect($customFields)
            ->filter(fn ($f) => !empty($f['label']))
            ->map(fn ($f) => [
                'label'    => trim($f['label']),
                'required' => (bool) ($f['required'] ?? false),
            ])
            ->values()
            ->toArray();

        return !empty($normalised) ? $normalised : null;
    }

    /**
     * What the product page needs to offer "Create invoices in Xero": null when
     * the merchant does not use Xero, otherwise the blocker (if any) and counts.
     *
     * @return array<string, mixed>|null
     */
    private function xeroInvoicing(Request $request, \App\Models\Product $product): ?array
    {
        if (!config('xero.enabled')) {
            return null;
        }

        $connection = \App\Models\XeroConnection::where('merchant_id', $request->user()->id)->first();

        if (!$connection || !$connection->tenant_id || $connection->status === \App\Models\XeroConnection::STATUS_DISCONNECTED) {
            return null;
        }

        $rows = \App\Models\XeroInvoice::query()
            ->whereIn('invoice_id', $this->payerService->payersQuery($product)->select('invoices.id'))
            ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        $withoutInvoice = $this->payerService->payersQuery($product)
            ->where('status', \App\Enums\InvoiceStatus::Draft->value)
            ->whereDoesntHave('xeroInvoice', fn ($q) => $q->whereIn('status', [\App\Models\XeroInvoice::CREATED, \App\Models\XeroInvoice::PENDING]))
            ->count();

        return [
            'blocker' => app(\App\Services\XeroService::class)->invoicingBlocker($connection),
            'ready' => $withoutInvoice,
            'created' => (int) ($rows[\App\Models\XeroInvoice::CREATED] ?? 0),
            'pending' => (int) ($rows[\App\Models\XeroInvoice::PENDING] ?? 0),
            'attention' => (int) (($rows[\App\Models\XeroInvoice::FAILED] ?? 0) + ($rows[\App\Models\XeroInvoice::NEEDS_ATTENTION] ?? 0)),
        ];
    }
}
