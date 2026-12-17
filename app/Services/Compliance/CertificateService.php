<?php

namespace App\Services\Compliance;

use App\Models\Product;
use App\Models\ProductCertificate;
use App\Models\User;
use App\Services\Attachments\AttachmentService;
use App\Support\Audit\AuditTrail;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of product certificates (spec §5.10, S7 2.2): a SABER product certificate (PC)
 * recorded for an item and the factory it was issued for, with its scan; a renewal is a new
 * certificate; one entered by mistake is voided with a reason. PostgreSQL refuses any other
 * change (product_certificates_guard).
 */
class CertificateService
{
    public function __construct(private AttachmentService $attachments, private ServiceRequestService $requests) {}

    /** @param array{supplier_id?: int|null, number: string, issuer?: string|null, issued_on?: string|null, expires_on: string, note?: string|null} $data */
    public function record(Product $product, array $data, User $by, ?UploadedFile $scan = null): ProductCertificate
    {
        return DB::transaction(function () use ($product, $data, $by, $scan) {
            $certificate = ProductCertificate::create([
                'product_id' => $product->id,
                'supplier_id' => $data['supplier_id'] ?? null,
                'number' => trim($data['number']),
                'issuer' => $data['issuer'] ?? null,
                'issued_on' => $data['issued_on'] ?? null,
                'expires_on' => $data['expires_on'],
                'note' => $data['note'] ?? null,
                'created_by' => $by->id,
            ]);
            if ($scan) {
                $this->attachments->store($certificate, $scan, $by->id, null, 'certificate');
            }
            AuditTrail::record('created', $certificate, [], $certificate->only(['product_id', 'supplier_id', 'number', 'issuer', 'issued_on', 'expires_on']));
            // The agent's requests this certificate answers are done (S7 2.4).
            $this->requests->certificateRecorded($product, $certificate->supplier_id, $certificate->number, $by);

            return $certificate;
        });
    }

    public function void(ProductCertificate $certificate, string $reason, User $by): ProductCertificate
    {
        return DB::transaction(function () use ($certificate, $reason, $by) {
            $certificate->update(['voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => $reason]);
            AuditTrail::record('voided', $certificate, ['voided_at' => null], ['voided_at' => (string) $certificate->voided_at, 'void_reason' => $reason]);

            return $certificate;
        });
    }
}
