<?php

namespace App\Http\Controllers;

use App\Models\Booth;
use App\Models\Payment;
use App\Models\Booking;
use App\Http\Requests\StorePaymentRequest;
use App\Http\Requests\UpdatePaymentRequest;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class PaymentController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Booking $booking)
    {
        // Check if booking belongs to authenticated user
        if ($booking->user_id !== Auth::id()) {
            abort(403, 'Unauthorized access to booking');
        }

        // Check if booking status is confirmed
        if ($booking->status !== 'confirmed') {
            return redirect()->route('my-booking-details', $booking->id)
                ->with('error', 'Only confirmed bookings can proceed to payment');
        }

        // Check if payment already exists and is completed
        if ($booking->payment && $booking->payment->payment_status === 'completed') {
            return redirect()->route('my-booking-details', $booking->id)
                ->with('info', 'Payment has already been completed');
        }

        return view('payments.create', compact('booking'));
    }

    /**
     * Initialize payment with Midtrans Snap
     */
    public function initiate(Request $request, Booking $booking)
    {
        // Check if booking belongs to authenticated user
        if ($booking->user_id !== Auth::id()) {
            abort(403, 'Unauthorized access to booking');
        }

        try {
            // Set Midtrans configuration
            $serverKey = config('services.midtrans.server_key');
            $isProduction = config('services.midtrans.is_production', false);
            $snapUrl = $isProduction
                ? 'https://app.midtrans.com/snap/v1/transactions'
                : 'https://app.sandbox.midtrans.com/snap/v1/transactions';

            // Ensure amount is valid before proceeding
            if ($booking->total_price <= 0) {
                Log::error('Invalid booking amount: ' . $booking->total_price);
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid booking amount. Please contact support.'
                ], 400);
            }

            // Ensure amount is integer to avoid decimal issues (Midtrans requires integer)
            $amount = (int) round($booking->total_price);

            // Midtrans minimum is 1 (assuming IDR)
            if ($amount < 1) {
                Log::error('Amount too small after rounding: ' . $amount . ' from ' . $booking->total_price);
                return response()->json([
                    'success' => false,
                    'message' => 'Payment amount is too small. Please contact support.'
                ], 400);
            }

            $clientKey = config('services.midtrans.client_key');

            return Cache::lock("payment-initiate:{$booking->id}", 15)->block(5, function () use ($booking, $amount, $serverKey, $snapUrl, $clientKey) {
                $prep = DB::transaction(function () use ($booking, $amount): array {
                    $boothId = Booking::where('id', $booking->id)->value('booth_id');
                    if ($boothId) {
                        Booth::where('id', $boothId)->lockForUpdate()->first();
                    }

                    $lockedBooking = Booking::with(['user', 'booth.event'])
                        ->where('id', $booking->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    if ($lockedBooking->status !== Booking::STATUS_CONFIRMED) {
                        return [
                            'error' => 'Only confirmed bookings can proceed to payment.',
                            'status' => 409,
                        ];
                    }

                    $existingPayment = Payment::where('booking_id', $lockedBooking->id)
                        ->lockForUpdate()
                        ->first();

                    if ($existingPayment && $existingPayment->payment_status === 'completed') {
                        return [
                            'error' => 'Payment has already been completed.',
                            'status' => 409,
                        ];
                    }

                    // Reuse an active pending Snap token so concurrent initiate clicks don't orphan an in-flight order_id
                    if (
                        $existingPayment
                        && $existingPayment->payment_status === 'pending'
                        && $existingPayment->snap_token
                        && $existingPayment->amount === $amount
                        && $existingPayment->updated_at
                        && $existingPayment->updated_at->gt(now()->subHours(23))
                    ) {
                        return ['reuse_token' => $existingPayment->snap_token];
                    }

                    $orderId = 'BOOKING-' . $lockedBooking->id . '-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(6));

                    $payment = Payment::updateOrCreate(
                        ['booking_id' => $lockedBooking->id],
                        [
                            'payment_method' => 'midtrans',
                            'payment_status' => 'pending',
                            'amount' => $amount,
                            'transaction_id' => $orderId,
                            'snap_token' => null,
                        ]
                    );

                    // Truncate item name to 50 characters (Midtrans limit)
                    $itemName = 'Booth ' . $lockedBooking->booth->name . ' - ' . $lockedBooking->booth->event->title;
                    if (strlen($itemName) > 50) {
                        $itemName = substr($itemName, 0, 47) . '...';
                    }

                    return [
                        'payment_id' => $payment->id,
                        'order_id' => $orderId,
                        'transaction_details' => [
                            'transaction_details' => [
                                'order_id' => $orderId,
                                'gross_amount' => $amount,
                            ],
                            'customer_details' => [
                                'first_name' => $lockedBooking->user->name,
                                'email' => $lockedBooking->user->email,
                                'phone' => $lockedBooking->user->phone_number ?? '',
                            ],
                            'item_details' => [
                                [
                                    'id' => 'booth-' . $lockedBooking->booth->id,
                                    'price' => $amount,
                                    'quantity' => 1,
                                    'name' => $itemName,
                                ],
                            ],
                        ],
                    ];
                }, 3);

                if (isset($prep['error'])) {
                    return response()->json([
                        'success' => false,
                        'message' => $prep['error'],
                    ], $prep['status']);
                }

                if (isset($prep['reuse_token'])) {
                    return response()->json([
                        'success' => true,
                        'snap_token' => $prep['reuse_token'],
                        'client_key' => $clientKey,
                    ]);
                }

                // Call Midtrans Snap API outside DB transaction so no row locks are held over network I/O
                $response = Http::withBasicAuth($serverKey, '')
                    ->post($snapUrl, $prep['transaction_details']);

                if ($response->successful()) {
                    $snapToken = $response->json('token');

                    $saved = DB::transaction(function () use ($booking, $prep, $snapToken): bool {
                        $lockedBooking = Booking::where('id', $booking->id)->lockForUpdate()->first();
                        $lockedPayment = Payment::where('id', $prep['payment_id'])->lockForUpdate()->first();

                        if (!$lockedBooking || $lockedBooking->status !== Booking::STATUS_CONFIRMED || !$lockedPayment) {
                            return false;
                        }

                        if ($lockedPayment->transaction_id !== $prep['order_id']) {
                            return false;
                        }

                        $lockedPayment->update(['snap_token' => $snapToken]);
                        return true;
                    }, 3);

                    if (!$saved) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Booking is no longer eligible for payment.',
                        ], 409);
                    }

                    return response()->json([
                        'success' => true,
                        'snap_token' => $snapToken,
                        'client_key' => $clientKey,
                    ]);
                }

                $errorMessage = $response->body();
                Log::error('Midtrans Snap API Error: ' . $errorMessage);
                Log::error('Transaction details sent: ' . json_encode($prep['transaction_details']));
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to initialize payment gateway. Please try again or contact support.'
                ], 500);
            });
        } catch (LockTimeoutException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Payment initialization is already in progress. Please try again.'
            ], 429);
        } catch (\Exception $e) {
            Log::error('Payment initialization error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while initializing payment'
            ], 500);
        }
    }

    /**
     * Handle payment callback/notification from Midtrans
     */
    public function callback(Request $request)
    {
        try {
            $serverKey = config('services.midtrans.server_key');
            $hashed = hash('sha512', $request->order_id . $request->status_code . $request->gross_amount . $serverKey);

            // Verify signature
            if ($hashed !== $request->signature_key) {
                return response()->json(['message' => 'Invalid signature'], 403);
            }

            // Find payment by transaction ID
            $payment = Payment::where('transaction_id', $request->order_id)->first();

            if (!$payment) {
                return response()->json(['message' => 'Payment not found'], 404);
            }

            $this->applyMidtransPayload($payment->id, $request->all());

            return response()->json(['message' => 'Callback processed']);
        } catch (\Exception $e) {
            Log::error('Payment callback error: ' . $e->getMessage());
            return response()->json(['message' => 'Error processing callback'], 500);
        }
    }

    /**
     * Handle payment notification from Midtrans (webhook)
     */
    public function handleNotification(Request $request)
    {
        try {
            $serverKey = config('services.midtrans.server_key');
            $hashed = hash('sha512', $request->order_id . $request->status_code . $request->gross_amount . $serverKey);

            // Verify signature
            if ($hashed !== $request->signature_key) {
                Log::warning('Invalid Midtrans notification signature', ['order_id' => $request->order_id]);
                return response()->json(['message' => 'Invalid signature'], 403);
            }

            // Find payment by transaction ID
            $payment = Payment::where('transaction_id', $request->order_id)->first();

            if (!$payment) {
                Log::warning('Payment not found for notification', ['order_id' => $request->order_id]);
                return response()->json(['message' => 'Payment not found'], 404);
            }

            Log::info('Midtrans notification received', [
                'order_id' => $request->order_id,
                'transaction_status' => $request->transaction_status,
                'payment_type' => $request->payment_type
            ]);

            $this->applyMidtransPayload($payment->id, $request->all());

            return response()->json(['status' => 'success']);
        } catch (\Exception $e) {
            Log::error('Payment notification error: ' . $e->getMessage());
            return response()->json(['message' => 'Error processing notification'], 500);
        }
    }

    /**
     * Handle payment success (user redirect)
     */
    public function success(Booking $booking)
    {
        // Check if booking belongs to authenticated user
        if ($booking->user_id !== Auth::id()) {
            abort(403, 'Unauthorized access to booking');
        }

        // Update payment status when user is redirected after successful payment
        // This is a fallback in case the webhook doesn't arrive immediately
        if ($booking->payment && $booking->payment->payment_status !== 'completed') {
            // Verify payment status with Midtrans API
            $this->verifyPaymentStatus($booking->payment);
        }

        return redirect()->route('my-booking-details', $booking->id)
            ->with('success', 'Payment completed successfully!');
    }

    /**
     * Handle payment pending (user redirect)
     */
    public function pending(Booking $booking)
    {
        // Check if booking belongs to authenticated user
        if ($booking->user_id !== Auth::id()) {
            abort(403, 'Unauthorized access to booking');
        }

        // Check payment status
        if ($booking->payment) {
            $this->verifyPaymentStatus($booking->payment);
        }

        return redirect()->route('my-booking-details', $booking->id)
            ->with('info', 'Payment is being processed. We will notify you once completed.');
    }

    /**
     * Verify payment status with Midtrans API
     */
    private function verifyPaymentStatus(Payment $payment)
    {
        try {
            $serverKey = config('services.midtrans.server_key');
            $isProduction = config('services.midtrans.is_production', false);
            $statusUrl = $isProduction
                ? "https://api.midtrans.com/v2/{$payment->transaction_id}/status"
                : "https://api.sandbox.midtrans.com/v2/{$payment->transaction_id}/status";

            $response = Http::withBasicAuth($serverKey, '')
                ->get($statusUrl);

            if ($response->successful()) {
                $result = $response->json();
                if (is_array($result)) {
                    $this->applyMidtransPayload($payment->id, $result);
                }
            }
        } catch (\Exception $e) {
            Log::error('Payment verification error: ' . $e->getMessage());
        }
    }

    /**
     * Atomically and idempotently apply a Midtrans status payload to a payment, booking, and booth.
     */
    private function applyMidtransPayload(int $paymentId, array $payload): void
    {
        DB::transaction(function () use ($paymentId, $payload): void {
            $bookingId = Payment::where('id', $paymentId)->value('booking_id');
            $boothId = $bookingId ? Booking::where('id', $bookingId)->value('booth_id') : null;

            // Acquire locks in global parent-to-child order: Booth -> Booking -> Payment
            $lockedBooth = $boothId ? Booth::where('id', $boothId)->lockForUpdate()->first() : null;
            $lockedBooking = $bookingId ? Booking::where('id', $bookingId)->lockForUpdate()->first() : null;
            $lockedPayment = Payment::where('id', $paymentId)->lockForUpdate()->first();

            if (!$lockedPayment) {
                return;
            }

            // Idempotency guard: never overwrite or revert an already-completed payment
            if ($lockedPayment->payment_status === 'completed') {
                return;
            }

            $transactionStatus = $payload['transaction_status'] ?? 'pending';
            $fraudStatus = $payload['fraud_status'] ?? 'accept';

            if (isset($payload['payment_type'])) {
                $lockedPayment->payment_type = $payload['payment_type'];
            }

            $channel = $this->resolvePaymentChannel($payload);
            if ($channel !== null) {
                $lockedPayment->payment_channel = $channel;
            }

            $isCompleted = ($transactionStatus === 'capture' && $fraudStatus === 'accept')
                || $transactionStatus === 'settlement';

            if ($isCompleted) {
                $lockedPayment->payment_status = 'completed';
                $lockedPayment->payment_date = now();
                $lockedPayment->save();

                if ($lockedBooking) {
                    if (in_array($lockedBooking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_PENDING, Booking::STATUS_PAID], true)) {
                        $lockedBooking->update(['status' => Booking::STATUS_PAID]);
                        if ($lockedBooth && $lockedBooth->status !== 'booked') {
                            $lockedBooth->update(['status' => 'booked']);
                        }
                    } else {
                        Log::warning('Payment completed after booking left payable state', [
                            'booking_id' => $lockedBooking->id,
                            'booking_status' => $lockedBooking->status,
                            'payment_id' => $lockedPayment->id,
                        ]);
                    }
                }

                Log::info('Payment completed and booking updated', [
                    'booking_id' => $lockedPayment->booking_id,
                    'payment_id' => $lockedPayment->id,
                ]);
                return;
            }

            if ($transactionStatus === 'pending') {
                $lockedPayment->payment_status = 'pending';
            } elseif (in_array($transactionStatus, ['deny', 'expire', 'cancel'], true)) {
                $lockedPayment->payment_status = 'failed';
            }

            $lockedPayment->save();
        }, 3);
    }

    /**
     * Extract the payment channel (bank / e-channel) from a Midtrans payload.
     */
    private function resolvePaymentChannel(array $payload): ?string
    {
        $paymentType = $payload['payment_type'] ?? null;

        if ($paymentType === 'bank_transfer' && isset($payload['va_numbers'][0]['bank'])) {
            return $payload['va_numbers'][0]['bank'];
        }

        if ($paymentType === 'echannel') {
            return 'mandiri';
        }

        if ($paymentType === 'permata' || isset($payload['permata_va_number'])) {
            return 'permata';
        }

        return null;
    }

    /**
     * Handle payment error (user redirect)
     */
    public function error(Booking $booking)
    {
        // Check if booking belongs to authenticated user
        if ($booking->user_id !== Auth::id()) {
            abort(403, 'Unauthorized access to booking');
        }

        return redirect()->route('my-booking-details', $booking->id)
            ->with('error', 'Payment failed. Please try again.');
    }

    /**
     * Manually check payment status (AJAX endpoint)
     */
    public function checkStatus(Booking $booking)
    {
        // Check if booking belongs to authenticated user
        if ($booking->user_id !== Auth::id()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        if (!$booking->payment) {
            return response()->json(['success' => false, 'message' => 'No payment found'], 404);
        }

        $this->verifyPaymentStatus($booking->payment);

        // Refresh payment data
        $booking->payment->refresh();
        $booking->refresh();

        return response()->json([
            'success' => true,
            'payment_status' => $booking->payment->payment_status,
            'booking_status' => $booking->status,
            'message' => $booking->payment->payment_status === 'completed'
                ? 'Payment verified successfully!'
                : 'Payment is still ' . $booking->payment->payment_status
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StorePaymentRequest $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(Payment $payment)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Payment $payment)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdatePaymentRequest $request, Payment $payment)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Payment $payment)
    {
        //
    }
}
