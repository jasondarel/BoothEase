<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Booth;
use Illuminate\Support\Facades\DB;

class BookingStatusService
{
    /**
     * Synchronize time-based booking statuses atomically:
     * - Cancel unpaid confirmed bookings older than 3 hours and free their booths
     * - Reject pending bookings once the event has started and free their booths
     * - Transition paid bookings to ongoing when the event is active
     * - Transition ongoing/paid bookings to completed once the event has ended
     *
     * @return array{cancelled: int, rejected: int, ongoing: int, completed: int}
     */
    public function syncStatuses(): array
    {
        $now = now();
        $expiryCutoff = $now->copy()->subHours(3);

        $expiredIds = Booking::where('status', Booking::STATUS_CONFIRMED)
            ->whereNotNull('confirmed_at')
            ->where('confirmed_at', '<=', $expiryCutoff)
            ->whereDoesntHave('payment', function ($query) {
                $query->where('payment_status', 'completed');
            })
            ->pluck('id');

        $cancelledCount = 0;
        foreach ($expiredIds as $bookingId) {
            $cancelled = DB::transaction(function () use ($bookingId, $expiryCutoff): bool {
                $boothId = Booking::where('id', $bookingId)->value('booth_id');
                if ($boothId) {
                    Booth::where('id', $boothId)->lockForUpdate()->first();
                }

                $booking = Booking::with(['booth', 'payment'])
                    ->where('id', $bookingId)
                    ->lockForUpdate()
                    ->first();

                if (!$booking || $booking->status !== Booking::STATUS_CONFIRMED) {
                    return false;
                }

                if (!$booking->confirmed_at || $booking->confirmed_at->gt($expiryCutoff)) {
                    return false;
                }

                if ($booking->payment && $booking->payment->payment_status === 'completed') {
                    return false;
                }

                $updated = Booking::where('id', $booking->id)
                    ->where('status', Booking::STATUS_CONFIRMED)
                    ->update(['status' => Booking::STATUS_CANCELLED]);

                if ($updated !== 1) {
                    return false;
                }

                if ($booking->booth && $booking->booth->status === 'pending') {
                    $booking->booth->update(['status' => 'available']);
                }

                if ($booking->payment && $booking->payment->payment_status !== 'completed') {
                    $booking->payment->update(['payment_status' => 'cancelled']);
                }

                return true;
            }, 3);

            if ($cancelled) {
                $cancelledCount++;
            }
        }

        $pendingIdsToReject = Booking::where('status', Booking::STATUS_PENDING)
            ->whereHas('booth.event', function ($query) use ($now) {
                $query->where('start_time', '<=', $now);
            })
            ->pluck('id');

        $rejectedCount = 0;
        foreach ($pendingIdsToReject as $bookingId) {
            $rejected = DB::transaction(function () use ($bookingId): bool {
                $boothId = Booking::where('id', $bookingId)->value('booth_id');
                if ($boothId) {
                    Booth::where('id', $boothId)->lockForUpdate()->first();
                }

                $booking = Booking::with('booth')
                    ->where('id', $bookingId)
                    ->lockForUpdate()
                    ->first();

                if (!$booking || $booking->status !== Booking::STATUS_PENDING) {
                    return false;
                }

                $updated = Booking::where('id', $booking->id)
                    ->where('status', Booking::STATUS_PENDING)
                    ->update([
                        'status' => Booking::STATUS_REJECTED,
                        'rejection_reason' => 'Your booking request was not accepted by the organizer before the event started.',
                    ]);

                if ($updated !== 1) {
                    return false;
                }

                if ($booking->booth && $booking->booth->status === 'pending') {
                    $booking->booth->update(['status' => 'available']);
                }

                return true;
            }, 3);

            if ($rejected) {
                $rejectedCount++;
            }
        }

        $ongoingCount = Booking::whereHas('booth.event', function ($query) use ($now) {
            $query->where('start_time', '<=', $now)
                ->where('end_time', '>=', $now);
        })
            ->where('status', Booking::STATUS_PAID)
            ->update(['status' => Booking::STATUS_ONGOING]);

        $completedCount = Booking::whereHas('booth.event', function ($query) use ($now) {
            $query->where('end_time', '<', $now);
        })
            ->whereIn('status', [Booking::STATUS_PAID, Booking::STATUS_ONGOING])
            ->update(['status' => Booking::STATUS_COMPLETED]);

        return [
            'cancelled' => $cancelledCount,
            'rejected' => $rejectedCount,
            'ongoing' => $ongoingCount,
            'completed' => $completedCount,
        ];
    }
}
