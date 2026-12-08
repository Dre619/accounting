<?php

namespace App\Services\Vsdc;

use App\Models\CreditNote;
use App\Models\Invoice;
use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Writer;

/**
 * The QR code printed on a fiscal receipt (invoice or credit note) accepted by ZRA.
 * Scanning it opens ZRA's receipt check page for that receipt.
 *
 * The link is the one the VSDC returned with the receipt when it gave one; otherwise
 * it is ZRA's receipt page (config services.zra.receipt_url) followed by the seller's
 * TPIN, branch ID and the receipt signature.
 */
class ZraReceiptQr
{
    public function url(Invoice|CreditNote $document): ?string
    {
        if (! $document->zra_submitted_at || ! $document->zra_rcpt_sign) {
            return null;
        }

        if ($document->zra_qr_url) {
            return $document->zra_qr_url;
        }

        $company = $document->company;

        return config('services.zra.receipt_url').$company->tpin.$company->vsdc_bhf_id.$document->zra_rcpt_sign;
    }

    /** The QR code as a PNG data URI for PDFs and pages, or null when the document is not on ZRA. */
    public function dataUri(Invoice|CreditNote $document, int $size = 220): ?string
    {
        $url = $this->url($document);
        if ($url === null) {
            return null;
        }

        $png = (new Writer(new GDLibRenderer($size, 2)))->writeString($url);

        return 'data:image/png;base64,'.base64_encode($png);
    }
}
