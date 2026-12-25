<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Payment;
use App\Services\PaymentService;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    protected PaymentService $paymentService;

    public function __construct(PaymentService $paymentService)
    {
        $this->paymentService = $paymentService;
    }

    // ── eSewa ───────────────────────────────────────────────────────────────

    public function initiateEsewa(Order $order)
    {
        if ($order->user_id !== auth()->id()) {
            abort(403);
        }

        $formData = $this->paymentService->initiateEsewa($order);

        Payment::create([
            'order_id' => $order->id,
            'provider' => 'esewa',
            'transaction_id' => $formData['transaction_uuid'],
            'amount' => $order->total,
            'status' => 'pending',
        ]);

        return view('payment.esewa_redirect', compact('formData'));
    }

    public function esewaSuccess(Request $request)
    {
        if (!$request->has('data')) {
            return redirect()->route('orders.index')->with('error', 'Invalid payment response.');
        }

        $decodedData = $this->paymentService->verifyEsewa($request->get('data'));

        if ($decodedData) {
            $transactionUuid = $decodedData['transaction_uuid'];
            $payment = Payment::where('transaction_id', $transactionUuid)
                ->where('provider', 'esewa')
                ->first();

            // A callback may only settle the logged-in user's own order.
            if ($payment && !$this->ownsPayment($payment)) {
                return redirect()->route('orders.index')->with('error', 'Payment verification failed.');
            }

            if ($payment && $payment->status !== 'completed') {
                // The signed amount must equal what we asked the customer to pay.
                if ($this->toPaisa($decodedData['total_amount'] ?? null) !== $this->toPaisa($payment->amount)) {
                    $payment->update([
                        'status' => 'failed',
                        'provider_response' => $decodedData,
                    ]);

                    return redirect()->route('orders.index')->with('error', 'Payment verification failed.');
                }

                $payment->update([
                    'status' => 'completed',
                    'provider_response' => $decodedData,
                    'verified_at' => now(),
                ]);

                $payment->order->update([
                    'payment_status' => 'paid',
                ]);

                return redirect()->route('orders.show', ['order' => $payment->order_id, 'paid' => 1])
                    ->with('success', 'Payment successful!');
            }
        }

        return redirect()->route('orders.index')->with('error', 'Payment verification failed.');
    }

    public function esewaFailure()
    {
        return redirect()->route('orders.index')->with('error', 'Payment cancelled or failed.');
    }

    // ── Khalti ──────────────────────────────────────────────────────────────

    public function initiateKhalti(Order $order)
    {
        if ($order->user_id !== auth()->id()) {
            abort(403);
        }

        try {
            $khalti = $this->paymentService->initiateKhalti($order);

            Payment::create([
                'order_id' => $order->id,
                'provider' => 'khalti',
                'transaction_id' => $khalti['pidx'],
                'amount' => $order->total,
                'status' => 'pending',
            ]);

            return redirect()->away($khalti['payment_url']);
        } catch (\Exception $e) {
            report($e);

            // Not back(): that is the checkout page, whose cart is already empty.
            return redirect()->route('orders.show', $order)
                ->with('error', 'Could not start the Khalti payment. Please try again.');
        }
    }

    public function khaltiSuccess(Request $request)
    {
        $pidx = $request->get('pidx');
        $transactionId = $request->get('transaction_id'); // khalti provided tx id

        if (!$pidx) {
            return redirect()->route('orders.index')->with('error', 'Invalid Khalti response.');
        }

        $payment = Payment::where('transaction_id', $pidx)->where('provider', 'khalti')->first();
        if (!$payment) {
            return redirect()->route('orders.index')->with('error', 'Payment record not found.');
        }

        // A callback may only settle the logged-in user's own order.
        if (!$this->ownsPayment($payment)) {
            return redirect()->route('orders.index')->with('error', 'Payment verification failed.');
        }

        $lookup = $this->paymentService->verifyKhalti($pidx);

        // Khalti reports total_amount in paisa; it must equal the stored amount x 100.
        $amountMatches = $lookup !== null
            && isset($lookup['total_amount'])
            && is_numeric($lookup['total_amount'])
            && (int) $lookup['total_amount'] === $this->toPaisa($payment->amount);

        if ($amountMatches) {
            if ($payment->status !== 'completed') {
                $payment->update([
                    'status' => 'completed',
                    'provider_response' => $request->all(),
                    'verified_at' => now(),
                ]);

                $payment->order->update([
                    'payment_status' => 'paid',
                ]);
            }

            return redirect()->route('orders.show', ['order' => $payment->order_id, 'paid' => 1])
                ->with('success', 'Payment successful!');
        }

        // Never downgrade a payment that was already verified.
        if ($payment->status !== 'completed') {
            $payment->update(['status' => 'failed', 'provider_response' => $request->all()]);
        }

        return redirect()->route('orders.show', ['order' => $payment->order_id, 'failed' => 1])
            ->with('error', 'Payment verification failed.');
    }

    /**
     * True when the payment's order belongs to the authenticated user.
     * IDs are compared as integers so a string/int driver difference
     * cannot cause a false mismatch (or a false match).
     */
    private function ownsPayment(Payment $payment): bool
    {
        $order = $payment->order;

        return $order !== null
            && auth()->check()
            && (int) $order->user_id === (int) auth()->id();
    }

    /**
     * Convert a rupee amount (e.g. "1,150.0" or 1150) to integer paisa, so
     * amounts are compared exactly at 2-decimal precision. Returns null for
     * anything that is not a number, which never equals a stored amount.
     */
    private function toPaisa(mixed $amount): ?int
    {
        if (is_string($amount)) {
            $amount = str_replace(',', '', trim($amount));
        }

        if (!is_numeric($amount)) {
            return null;
        }

        return (int) round(((float) $amount) * 100);
    }
}
