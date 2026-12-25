<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class PaymentService
{
    /**
     * Fields that must be covered by eSewa's signature, because the
     * application relies on them to identify and price the payment.
     */
    private const ESEWA_REQUIRED_SIGNED_FIELDS = ['total_amount', 'transaction_uuid', 'product_code'];

    /**
     * Payment methods offered at checkout. A gateway without a key cannot work.
     *
     * @return list<string>
     */
    public function availableMethods(): array
    {
        return array_values(array_filter([
            $this->esewaSecretKey() !== null ? 'esewa' : null,
            $this->khaltiSecretKey() !== null ? 'khalti' : null,
            'cod',
        ]));
    }

    /**
     * How long a pending eSewa attempt is reused. Long enough for a refresh or a
     * double click, short because eSewa may refuse a transaction_uuid it has
     * already seen, which would block a genuine retry.
     * TODO(verify): eSewa's rule for repeated transaction_uuid values. Their docs
     * (https://developer.esewa.com.np/pages/Epay) were unreachable when written.
     */
    private const ESEWA_REUSE_SECONDS = 60;

    /**
     * The order's latest pending payment, if the customer can still complete it.
     */
    public function usablePendingPayment(Order $order): ?Payment
    {
        $payment = $order->payments()
            ->where('provider', $order->payment_method)
            ->where('status', 'pending')
            ->latest('id')
            ->first();

        if ($payment === null || $this->toPaisa($payment->amount) !== $this->toPaisa($order->total)) {
            return null;
        }

        if ($payment->provider === 'esewa') {
            return $payment->created_at->gt(now()->subSeconds(self::ESEWA_REUSE_SECONDS)) ? $payment : null;
        }

        // Khalti tells us until when its link works; keep a minute of margin.
        $expiresAt = $payment->provider_response['expires_at'] ?? null;
        $usable = $this->isKhaltiUrl($payment->provider_response['payment_url'] ?? null)
            && $expiresAt !== null
            && Carbon::parse($expiresAt)->gt(now()->addMinute());

        return $usable ? $payment : null;
    }

    /**
     * Record a payment that the gateway has confirmed. Safe to call repeatedly.
     *
     * If the order was cancelled in the meantime its stock is already released, so
     * it stays cancelled and becomes "refund_due" for staff to refund by hand.
     */
    public function completePayment(Payment $payment, array $providerResponse): Order
    {
        return DB::transaction(function () use ($payment, $providerResponse) {
            // Same lock order as OrderService: the order row first.
            $order = Order::lockForUpdate()->findOrFail($payment->order_id);
            $payment = Payment::lockForUpdate()->findOrFail($payment->id);

            if ($payment->status === 'completed') {
                return $order;
            }

            $payment->update([
                'status' => 'completed',
                'provider_response' => $providerResponse,
                'verified_at' => now(),
            ]);

            if ($order->payment_status === 'paid') {
                Log::critical('Order was paid twice; refund the extra payment.', ['order_id' => $order->id, 'payment_id' => $payment->id]);
            } elseif ($order->order_status === 'cancelled') {
                Log::critical('Payment received for a cancelled order; refund due.', ['order_id' => $order->id, 'payment_id' => $payment->id]);
                $order->update(['payment_status' => 'refund_due']);
            } else {
                $order->update(['payment_status' => 'paid']);
            }

            return $order;
        });
    }

    /**
     * eSewa Initiate
     */
    public function initiateEsewa(Order $order, ?string $transactionUuid = null): array
    {
        $transactionUuid ??= $order->id . '-' . time() . '-' . random_int(1000, 9999);
        $totalAmount = $order->total;
        $productCode = config('services.esewa.product_code');
        $secretKey = $this->esewaSecretKey();

        if ($secretKey === null) {
            throw new RuntimeException('eSewa secret key is not configured (ESEWA_SECRET_KEY).');
        }

        $signedFieldNames = 'total_amount,transaction_uuid,product_code';
        $signatureString = "total_amount={$totalAmount},transaction_uuid={$transactionUuid},product_code={$productCode}";
        
        $signature = base64_encode(hash_hmac('sha256', $signatureString, $secretKey, true));

        return [
            'amount' => $order->subtotal,
            'tax_amount' => 0,
            'total_amount' => $totalAmount,
            'transaction_uuid' => $transactionUuid,
            'product_code' => $productCode,
            'product_service_charge' => 0,
            'product_delivery_charge' => $order->shipping_fee,
            'success_url' => route('payment.esewa.success'),
            'failure_url' => route('payment.esewa.failure', ['order' => $order->id]),
            'signed_field_names' => $signedFieldNames,
            'signature' => $signature,
            'url' => config('services.esewa.payment_url'),
        ];
    }

    /**
     * eSewa Verify
     *
     * Fail-closed: returns the decoded callback data only if the HMAC signature
     * is valid AND eSewa's status API confirms the transaction is COMPLETE.
     * Any missing field, bad signature, network error or non-COMPLETE status
     * returns false.
     */
    public function verifyEsewa(string $encodedData): array|false
    {
        $secretKey = $this->esewaSecretKey();
        if ($secretKey === null) {
            return false;
        }

        $decodedJson = base64_decode($encodedData, true);
        $data = $decodedJson === false ? null : json_decode($decodedJson, true);

        if (!is_array($data)
            || !isset($data['signature'], $data['transaction_uuid'], $data['signed_field_names'])
            || !is_string($data['signature'])
            || !is_string($data['signed_field_names'])) {
            return false;
        }

        // Every field the signature claims to cover must be present in the payload.
        $signedFieldNames = explode(',', $data['signed_field_names']);
        foreach ($signedFieldNames as $field) {
            if (!array_key_exists($field, $data) || !is_scalar($data[$field])) {
                return false;
            }
        }

        // The fields the application relies on must be among the signed ones.
        foreach (self::ESEWA_REQUIRED_SIGNED_FIELDS as $required) {
            if (!in_array($required, $signedFieldNames, true)) {
                return false;
            }
        }

        // Recreate signature
        $signatureString = '';
        foreach ($signedFieldNames as $field) {
            $signatureString .= "{$field}={$data[$field]},";
        }
        $signatureString = rtrim($signatureString, ',');

        $expectedSignature = base64_encode(hash_hmac('sha256', $signatureString, $secretKey, true));

        // Constant-time comparison to avoid timing side channels.
        if (!hash_equals($expectedSignature, $data['signature'])) {
            return false;
        }

        if ((string) $data['product_code'] !== (string) config('services.esewa.product_code')) {
            return false;
        }

        // Confirm with eSewa's status API. If it is unreachable, errors, or does
        // not report COMPLETE, the payment is NOT accepted.
        // eSewa v2 endpoint: https://rc-epay.esewa.com.np/api/epay/transaction/status/
        $statusCheckUrl = str_replace('/main/v2/form', '/transaction/status/', config('services.esewa.payment_url'));

        try {
            $response = Http::timeout(15)->get($statusCheckUrl, [
                'product_code' => $data['product_code'],
                'total_amount' => $data['total_amount'],
                'transaction_uuid' => $data['transaction_uuid'],
            ]);
        } catch (Throwable $e) {
            Log::warning('eSewa status check failed', ['error' => $e->getMessage()]);
            return false;
        }

        if (!$response->successful()) {
            return false;
        }

        $statusData = $response->json();
        if (is_array($statusData) && ($statusData['status'] ?? null) === 'COMPLETE') {
            return $data;
        }

        return false;
    }

    /**
     * Khalti Initiate
     *
     * Returns the pidx together with the checkout page chosen by Khalti. The
     * payment_url must be used as returned: its host depends on the environment
     * (sandbox: dev.khalti.com API, test-pay.khalti.com checkout).
     *
     * @see https://docs.khalti.com/khalti-epayment/
     *
     * @return array{pidx: string, payment_url: string, expires_at: ?string}
     */
    public function initiateKhalti(Order $order): array
    {
        $secretKey = $this->khaltiSecretKey();
        if ($secretKey === null) {
            throw new RuntimeException('Khalti secret key is not configured (KHALTI_SECRET_KEY).');
        }

        $initiateUrl = config('services.khalti.initiate_url');

        // Khalti requires an integer number of paisa.
        $amountInPaisa = $this->toPaisa($order->total);

        $response = Http::timeout(15)->withHeaders([
            'Authorization' => "key {$secretKey}",
        ])->post($initiateUrl, [
            'return_url' => route('payment.khalti.success'),
            'website_url' => url('/'),
            'amount' => $amountInPaisa,
            'purchase_order_id' => (string) $order->id,
            'purchase_order_name' => "GrocerEase Order #{$order->id}",
            'customer_info' => [
                'name' => auth()->user()->name,
                'email' => auth()->user()->email,
            ]
        ]);

        if ($response->successful()) {
            $data = $response->json();

            if (! is_string($data['pidx'] ?? null) || ! $this->isKhaltiUrl($data['payment_url'] ?? null)) {
                throw new RuntimeException('Khalti initiate returned an unexpected response.');
            }

            return [
                'pidx' => $data['pidx'],
                'payment_url' => $data['payment_url'],
                'expires_at' => $data['expires_at'] ?? null,
            ];
        }

        throw new \Exception('Khalti initiate failed: ' . $response->body());
    }

    /**
     * Khalti Verify
     *
     * Returns Khalti's lookup data when the payment status is "Completed",
     * otherwise null (including on network/API errors). The caller must still
     * check the returned total_amount against the stored payment.
     */
    public function verifyKhalti(string $pidx): ?array
    {
        $secretKey = $this->khaltiSecretKey();
        if ($secretKey === null) {
            return null;
        }

        $verifyUrl = config('services.khalti.verify_url');

        try {
            $response = Http::timeout(15)->withHeaders([
                'Authorization' => "key {$secretKey}",
            ])->post($verifyUrl, [
                'pidx' => $pidx,
            ]);
        } catch (Throwable $e) {
            Log::warning('Khalti lookup failed', ['error' => $e->getMessage()]);
            return null;
        }

        if (!$response->successful()) {
            return null;
        }

        $data = $response->json();

        if (is_array($data) && ($data['status'] ?? null) === 'Completed') {
            return $data;
        }

        return null;
    }

    /**
     * Convert a rupee amount (e.g. "1,150.0" or 1150) to integer paisa, so
     * amounts are compared exactly at 2-decimal precision. Returns null for
     * anything that is not a number, which never equals a stored amount.
     */
    public function toPaisa(mixed $amount): ?int
    {
        if (is_string($amount)) {
            $amount = str_replace(',', '', trim($amount));
        }

        if (!is_numeric($amount)) {
            return null;
        }

        return (int) round(((float) $amount) * 100);
    }

    /**
     * The customer is only ever sent to an https page on khalti.com.
     */
    private function isKhaltiUrl(mixed $url): bool
    {
        if (! is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return false;
        }

        return str_ends_with('.'.parse_url($url, PHP_URL_HOST), '.khalti.com');
    }

    private function esewaSecretKey(): ?string
    {
        $key = config('services.esewa.secret_key');
        return is_string($key) && $key !== '' ? $key : null;
    }

    private function khaltiSecretKey(): ?string
    {
        $key = config('services.khalti.secret_key');
        return is_string($key) && $key !== '' ? $key : null;
    }
}
