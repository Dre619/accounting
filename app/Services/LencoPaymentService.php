<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class LencoPaymentService
{
    private string $baseUrl;
    private string $secretKey;

    public function __construct()
    {
        $this->baseUrl   = config('lenco.base_url');
        $this->secretKey = config('lenco.secret_key');
    }

    /**
     * Confirm that a reference was paid, for the amount and currency expected.
     *
     * Verifying only that *a* payment succeeded is not enough: the reference and
     * the plan are both chosen by the client, so a genuine K1 payment could
     * otherwise be presented against the most expensive plan.
     *
     * @param  float  $expectedAmount  In major units (kwacha), matching what the
     *                                 checkout widget is given.
     * @return array<string, mixed>|null The transaction, or null if it does not
     *                                   match what was expected.
     */
    public function verifyPayment(string $reference, float $expectedAmount, string $expectedCurrency = 'ZMW'): ?array
    {
        $transaction = $this->verify($reference);

        if (! $transaction) {
            return null;
        }

        $paid = (float) ($transaction['amount'] ?? 0);
        $currency = strtoupper((string) ($transaction['currency'] ?? $expectedCurrency));

        // Tolerance covers float representation only, not a genuine shortfall.
        if ($paid + 0.01 < $expectedAmount) {
            Log::warning('Lenco payment was for less than the amount due', [
                'reference' => $reference,
                'paid' => $paid,
                'expected' => $expectedAmount,
            ]);

            return null;
        }

        if ($currency !== strtoupper($expectedCurrency)) {
            Log::warning('Lenco payment was in an unexpected currency', [
                'reference' => $reference,
                'currency' => $currency,
                'expected' => $expectedCurrency,
            ]);

            return null;
        }

        return $transaction;
    }

    /**
     * Verify a transaction reference with Lenco's API.
     * Returns the transaction data array on success, null on failure.
     *
     * Confirms only that the reference succeeded — it says nothing about how much
     * was paid. Prefer verifyPayment() anywhere money matters.
     */
    public function verify(string $reference): ?array
    {
        try {
            $response = Http::withToken($this->secretKey)
                ->timeout(15)
                ->get("{$this->baseUrl}/collections/status/{$reference}");

            if ($response->successful()) {
                $data = $response->json();

                // Lenco returns { status: true, data: { status: 'successful', amount, ... } }
                if (($data['status'] ?? false) && ($data['data']['status'] ?? '') === 'successful') {
                    return $data['data'];
                }
            }

            Log::warning('Lenco verification failed', [
                'reference' => $reference,
                'status'    => $response->status(),
                'body'      => $response->body(),
            ]);

            return null;
        } catch (ConnectionException $e) {
            Log::error('Lenco connection error', ['reference' => $reference, 'error' => $e->getMessage()]);
            return null;
        }
    }
}
