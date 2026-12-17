<?php

namespace App\Http\Controllers\Products;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductCertificate;
use App\Services\Compliance\CertificateService;
use App\Support\Access\Visibility;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * An item's SABER product certificates (spec §5.10, S7 2.2), recorded and voided from the item's
 * page. The factory a certificate is for is a supplier identity: only a user who may see
 * suppliers names it (spec §6).
 */
class CertificateController extends Controller
{
    public function __construct(private CertificateService $certificates) {}

    public function store(Request $request, Product $product): RedirectResponse
    {
        $rules = [
            'number' => ['required', 'string', 'max:100'],
            'issuer' => ['nullable', 'string', 'max:255'],
            'issued_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'expires_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:issued_on'],
            'note' => ['nullable', 'string', 'max:2000'],
            'scan' => ['nullable', 'file', 'max:'.(int) config('attachments.max_size_kb', 10240), 'mimes:pdf,jpg,jpeg,png,webp'],
        ];
        if (Visibility::canSeeSupplierPrices($request->user())) {
            $rules['supplier_id'] = ['nullable', 'integer', Rule::exists('parties', 'id')->where('is_supplier', true)];
        }
        $data = $request->validateWithBag('certificate', $rules);
        unset($data['scan']);

        $certificate = $this->certificates->record($product, $data, $request->user(), $request->file('scan'));

        return redirect()->to(route('products.show', $product).'#certificates')
            ->with('success', __('Certificate :number recorded.', ['number' => $certificate->number]));
    }

    public function void(Request $request, ProductCertificate $certificate): RedirectResponse
    {
        $data = $request->validateWithBag('void_'.$certificate->id, ['reason' => ['required', 'string', 'max:500']]);
        abort_if($certificate->voided_at !== null, 404);
        $this->certificates->void($certificate, $data['reason'], $request->user());

        return redirect()->to(route('products.show', $certificate->product_id).'#certificates')
            ->with('success', __('Certificate :number voided.', ['number' => $certificate->number]));
    }
}
