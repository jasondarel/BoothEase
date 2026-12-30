<?php

namespace App\Http\Controllers;

use App\Models\Rating;
use App\Models\Booking;
use App\Http\Requests\StoreRatingRequest;
use App\Http\Requests\UpdateRatingRequest;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class RatingController extends Controller
{
    /**
     * Store a newly created rating for a booking.
     */
    public function store(Request $request, Booking $booking)
    {
        // Validate that the booking belongs to the authenticated user
        if ($booking->user_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized action.'
            ], 403);
        }

        // Validate that the booking is completed
        if ($booking->status !== 'completed') {
            return response()->json([
                'success' => false,
                'message' => 'You can only rate completed bookings.'
            ], 400);
        }

        // Validate the request
        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'feedback' => 'nullable|string|max:1000',
        ]);

        $rating = $this->createUniqueRating(
            $booking->booth->event_id,
            Auth::id(),
            $booking->booth->event->user_id,
            $validated['rating'],
            $validated['feedback'] ?? null
        );

        if (!$rating) {
            return response()->json([
                'success' => false,
                'message' => 'You have already rated this event.'
            ], 400);
        }

        return response()->json([
            'success' => true,
            'message' => 'Thank you for your rating!',
            'rating' => $rating
        ]);
    }

    /**
     * Check if user has already rated a booking
     */
    public function checkRating(Booking $booking)
    {
        // Check if booking belongs to authenticated user
        if ($booking->user_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized action.'
            ], 403);
        }

        $rating = Rating::where('event_id', $booking->booth->event_id)
            ->where('rater_id', Auth::id())
            ->first();

        return response()->json([
            'has_rated' => $rating !== null,
            'rating' => $rating
        ]);
    }

    /**
     * Store a rating from organizer to tenant
     */
    public function storeOrganizerRating(Request $request, $eventId, $bookingId)
    {
        $booking = Booking::findOrFail($bookingId);
        $event = $booking->booth->event;

        // Validate that the event belongs to the authenticated user (organizer)
        if ($event->user_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized action.'
            ], 403);
        }

        // Validate that the booking is completed
        if ($booking->status !== 'completed') {
            return response()->json([
                'success' => false,
                'message' => 'You can only rate completed bookings.'
            ], 400);
        }

        // Validate the request
        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'feedback' => 'nullable|string|max:1000',
        ]);

        $rating = $this->createUniqueRating(
            $event->id,
            Auth::id(),
            $booking->user_id,
            $validated['rating'],
            $validated['feedback'] ?? null
        );

        if (!$rating) {
            return response()->json([
                'success' => false,
                'message' => 'You have already rated this tenant for this event.'
            ], 400);
        }

        return response()->json([
            'success' => true,
            'message' => 'Thank you for your rating!',
            'rating' => $rating
        ]);
    }

    /**
     * Create a rating once per (event_id, rater_id, ratee_id) safely under concurrent requests.
     */
    private function createUniqueRating(int $eventId, int $raterId, int $rateeId, int $ratingValue, ?string $feedback): ?Rating
    {
        try {
            return DB::transaction(function () use ($eventId, $raterId, $rateeId, $ratingValue, $feedback): ?Rating {
                $existing = Rating::where('event_id', $eventId)
                    ->where('rater_id', $raterId)
                    ->where('ratee_id', $rateeId)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    return null;
                }

                return Rating::create([
                    'event_id' => $eventId,
                    'rater_id' => $raterId,
                    'ratee_id' => $rateeId,
                    'rating' => $ratingValue,
                    'feedback' => $feedback,
                ]);
            }, 3);
        } catch (QueryException $e) {
            // Unique constraint (ratings_event_rater_ratee_unique) handles simultaneous inserts
            if (Rating::where('event_id', $eventId)->where('rater_id', $raterId)->where('ratee_id', $rateeId)->exists()) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Check if organizer has already rated a tenant for a specific booking
     */
    public function checkOrganizerRating($eventId, $bookingId)
    {
        $booking = Booking::findOrFail($bookingId);
        $event = $booking->booth->event;

        // Validate that the event belongs to the authenticated user (organizer)
        if ($event->user_id !== Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized action.'
            ], 403);
        }

        $rating = Rating::where('event_id', $event->id)
            ->where('rater_id', Auth::id())
            ->where('ratee_id', $booking->user_id)
            ->first();

        return response()->json([
            'has_rated' => $rating !== null,
            'rating' => $rating
        ]);
    }
}
