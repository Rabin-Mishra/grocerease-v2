<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Payment;
use App\Services\PaymentService;
use Illuminate\Http\RedirectResponse;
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
        if ($blocked = $this->blockUnlessPayable($order, 'esewa')) {
            return $blocked;
        }

        try {
            $pending = $this->paymentService->usablePendingPayment($order);
            $formData = $this->paymentService->initiateEsewa($order, $pending?->transaction_id);
        } catch (\Exception $e) {
            report($e);

            return redirect()->route('orders.show', $order)
                ->with('error', 'Could not start the eSewa payment. Please try again.');
        }

        if (! $pending) {
            Payment::create([
                'order_id' => $order->id,
                'provider' => 'esewa',
                'transaction_id' => $formData['transaction_uuid'],
                'amount' => $order->total,
                'status' => 'pending',
            ]);
        }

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
                if ($this->paymentService->toPaisa($decodedData['total_amount'] ?? null) !== $this->paymentService->toPaisa($payment->amount)) {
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

    public function esewaFailure(Request $request)
    {
        $order = Order::where('user_id', auth()->id())->find((int) $request->query('order'));

        if ($order) {
            // Close the attempt so "Pay now" starts a new one. If eSewa confirms this
            // attempt later after all, a verified callback can still complete it.
            $order->payments()->where('provider', 'esewa')->where('status', 'pending')->update(['status' => 'failed']);

            return redirect()->route('orders.show', $order)->with('error', 'Payment cancelled or failed.');
        }

        return redirect()->route('orders.index')->with('error', 'Payment cancelled or failed.');
    }

    // ── Khalti ──────────────────────────────────────────────────────────────

    public function initiateKhalti(Order $order)
    {
        if ($blocked = $this->blockUnlessPayable($order, 'khalti')) {
            return $blocked;
        }

        try {
            if ($pending = $this->paymentService->usablePendingPayment($order)) {
                return redirect()->away($pending->provider_response['payment_url']);
            }

            $khalti = $this->paymentService->initiateKhalti($order);

            Payment::create([
                'order_id' => $order->id,
                'provider' => 'khalti',
                'transaction_id' => $khalti['pidx'],
                'amount' => $order->total,
                'status' => 'pending',
                'provider_response' => $khalti,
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
            && (int) $lookup['total_amount'] === $this->paymentService->toPaisa($payment->amount);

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
     * Only the owner may start a payment (403), and only for an unpaid,
     * uncancelled order that was placed with this gateway.
     */
    private function blockUnlessPayable(Order $order, string $provider): ?RedirectResponse
    {
        abort_unless((int) $order->user_id === (int) auth()->id(), 403);

        if ($order->payment_method === $provider && $order->awaitsOnlinePayment()) {
            return null;
        }

        return redirect()->route('orders.show', $order)
            ->with('error', 'This order cannot be paid with the selected method.');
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
}
