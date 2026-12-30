<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\Booth;
use App\Models\Category;
use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Services\BookingStatusService;
use App\Http\Requests\StoreBookingRequest;
use App\Http\Requests\UpdateBookingRequest;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf as PDF;
use App\Mail\BookingConfirmedMail;
use App\Mail\BookingRejectedMail;
use App\Mail\BookingRequestCreatedMail;

class BookingController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        // Update booking statuses before loading
        $this->updateBookingStatuses();

        $userId = Auth::id();

        // Get filter parameters
        $search = $request->input('search');
        $statuses = $request->input('statuses', []);
        $minPrice = $request->input('min_price');
        $maxPrice = $request->input('max_price');

        // Build query with filters
        $query = Booking::with(['booth.event.category', 'user', 'refundRequest'])
            ->where('user_id', $userId);

        // Search filter - search in event title, venue, booth name, booking ID
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('booth.event', function ($eventQuery) use ($search) {
                    $eventQuery->where('title', 'like', '%' . $search . '%')
                        ->orWhere('venue', 'like', '%' . $search . '%')
                        ->orWhereHas('city', function ($cityQuery) use ($search) {
                            $cityQuery->where('name', 'like', '%' . $search . '%');
                        })
                        ->orWhereHas('province', function ($provinceQuery) use ($search) {
                            $provinceQuery->where('name', 'like', '%' . $search . '%');
                        });
                })
                    ->orWhereHas('booth', function ($boothQuery) use ($search) {
                        $boothQuery->where('name', 'like', '%' . $search . '%');
                    })
                    ->orWhere('id', 'like', '%' . $search . '%');
            });
        }

        // Status filter
        if (!empty($statuses)) {
            $query->whereIn('status', $statuses);
        }

        // Price filter
        if ($minPrice !== null) {
            $query->where('total_price', '>=', $minPrice);
        }
        if ($maxPrice !== null) {
            $query->where('total_price', '<=', $maxPrice);
        }

        // Get per page value from request, default to 5
        $perPage = request('perPage', 5);
        $bookings = $query->orderBy('created_at', 'desc')->paginate($perPage)->withQueryString();

        // Calculate statistics (all bookings, not filtered)
        $allBookings = Booking::where('user_id', $userId)->get();
        $totalBookings = $allBookings->count();
        $confirmedBookings = $allBookings->where('status', 'confirmed')->count();
        $completedBookings = $allBookings->where('status', 'completed')->count();

        // Compute total spent across the user's paid/completed bookings.
        $totalSpent = Booking::where('user_id', $userId)
            ->whereIn('status', ['paid', 'completed'])
            ->sum('total_price');

        return view('my-bookings.index', [
            'bookings' => $bookings,
            'totalBookings' => $totalBookings,
            'confirmedBookings' => $confirmedBookings,
            'completedBookings' => $completedBookings,
            'totalSpent' => $totalSpent,
            'filters' => [
                'search' => $search,
                'statuses' => $statuses,
                'min_price' => $minPrice,
                'max_price' => $maxPrice,
            ],
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $boothId = request('booth_id');

        if (!$boothId) {
            return redirect()->route('events.index')->with('error', 'No booth selected');
        }

        $booth = \App\Models\Booth::with(['event.category', 'event.user'])
            ->findOrFail($boothId);

        // Check if booth is available
        if ($booth->status !== 'available') {
            return redirect()->back()->with('error', 'This booth is not available for booking');
        }

        $event = $booth->event;

        return view('book-booth.index', compact('booth', 'event'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreBookingRequest $request)
    {
        $storedFilePaths = [];

        try {
            // Get validated data
            $validated = $request->validated();

            $booking = DB::transaction(function () use ($request, $validated, &$storedFilePaths) {
                // Atomically claim the booth as the first statement in the transaction:
                // acquires an exclusive row lock in MariaDB and an immediate write lock in SQLite
                $claimed = Booth::where('id', $validated['booth_id'])
                    ->where('status', 'available')
                    ->update(['status' => 'pending']);

                if ($claimed !== 1) {
                    throw new \DomainException('Booth is no longer available.');
                }

                $booth = Booth::with('event')
                    ->where('id', $validated['booth_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $hasActiveBooking = Booking::where('booth_id', $booth->id)
                    ->whereIn('status', [
                        Booking::STATUS_PENDING,
                        Booking::STATUS_CONFIRMED,
                        Booking::STATUS_PAID,
                        Booking::STATUS_ONGOING,
                    ])
                    ->exists();

                if ($hasActiveBooking) {
                    throw new \DomainException('Booth already has an active booking.');
                }

                // Get or create user based on email
                $user = $this->findOrCreateBookingUser($validated);

                // Create booking
                $booking = Booking::create([
                    'user_id' => $user->id,
                    'booth_id' => $booth->id,
                    'status' => Booking::STATUS_PENDING,
                    'booking_date' => now(),
                    'total_price' => $booth->price,
                    'notes' => $validated['notes'] ?? null,
                ]);

                // Handle product pictures upload (multiple files)
                if ($request->hasFile('product_pictures')) {
                    $filePaths = [];
                    foreach ($request->file('product_pictures') as $index => $file) {
                        $fileName = 'product_picture_' . $booking->id . '_' . time() . '_' . $index . '.' . $file->getClientOriginalExtension();
                        $filePath = $file->storeAs('product_pictures', $fileName, 'public');
                        $filePaths[] = $filePath;
                        $storedFilePaths[] = $filePath;
                    }
                    $booking->update(['product_picture' => json_encode($filePaths)]);
                }

                return $booking;
            }, 3);

            if (!$booking) {
                return redirect()->back()
                    ->with('error', 'Sorry, this booth is no longer available.')
                    ->withInput();
            }

            // Send email notification to event organizer after transaction commits
            try {
                $booking->load(['booth.event.user', 'user']);
                $eventOrganizer = $booking->booth->event->user;
                Mail::to($eventOrganizer->email)->send(new BookingRequestCreatedMail($booking));
            } catch (\Exception $e) {
                Log::error('Failed to send booking request email: ' . $e->getMessage());
            }

            return redirect()->route('my-bookings')
                ->with('success', 'Booking request submitted successfully! Your booking is pending confirmation.');
        } catch (\DomainException $e) {
            foreach ($storedFilePaths as $filePath) {
                Storage::disk('public')->delete($filePath);
            }

            return redirect()->back()
                ->with('error', 'Sorry, this booth is no longer available.')
                ->withInput();
        } catch (\Exception $e) {
            foreach ($storedFilePaths as $filePath) {
                Storage::disk('public')->delete($filePath);
            }

            Log::error('Booking creation failed: ' . $e->getMessage());

            return redirect()->back()
                ->with('error', 'An error occurred while processing your booking. Please try again.')
                ->withInput();
        }
    }

    /**
     * Resolve an existing user by email or create one safely under concurrent requests.
     */
    private function findOrCreateBookingUser(array $validated): User
    {
        $user = User::where('email', $validated['email'])->lockForUpdate()->first();
        if ($user) {
            return $user;
        }

        // Get default role (user role) - usually role_id = 2 for regular users
        $defaultRole = Role::where('name', 'user')->first() ?? Role::first();
        $defaultCategory = Category::first();

        try {
            return User::create([
                'role_id' => $defaultRole->id,
                'category_id' => $defaultCategory ? $defaultCategory->id : null,
                'name' => $validated['business_name'],
                'display_name' => $validated['full_name'],
                'email' => $validated['email'],
                'phone_number' => '+62' . $validated['phone'],
                'password' => Hash::make(Str::random(16)), // Generate random password
            ]);
        } catch (QueryException $e) {
            $existingUser = User::where('email', $validated['email'])->first();
            if ($existingUser) {
                return $existingUser;
            }
            throw $e;
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Booking $booking)
    {
        // Check if user is authorized to view this booking
        if (Auth::id() !== $booking->user_id) {
            abort(403, 'Unauthorized access to this booking.');
        }

        // Update booking statuses before loading
        $this->updateBookingStatuses();

        // Load relationships
        $booking->load([
            'booth.event.category',
            'booth.event.user',
            'user',
            'payment',
            'refundRequest'
        ]);

        return view('my-bookings.details', compact('booking'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Booking $booking)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateBookingRequest $request, Booking $booking)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Booking $booking)
    {
        //
    }

    /**
     * Display booking requests for an event (for event organizers)
     */
    public function bookingRequests(Request $request, $eventId)
    {
        // Get the event
        $event = \App\Models\Event::with('category')->findOrFail($eventId);

        // Check if the authenticated user is the event owner
        if ($event->user_id !== $request->user()->id) {
            abort(403, 'Unauthorized access to this event\'s booking requests.');
        }

        // Get all booth IDs for this event
        $boothIds = $event->booths()->pluck('id');

        // Build query for bookings
        $query = \App\Models\Booking::whereIn('booth_id', $boothIds)
            ->with(['user', 'booth']);

        // Apply filters if provided
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->whereHas('user', function ($userQuery) use ($search) {
                    $userQuery->where('name', 'like', "%{$search}%")
                        ->orWhere('display_name', 'like', "%{$search}%")
                        ->orWhere('phone_number', 'like', "%{$search}%");
                })
                    ->orWhereHas('booth', function ($boothQuery) use ($search) {
                        $boothQuery->where('name', 'like', "%{$search}%");
                    })
                    ->orWhere('id', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->input('end_date'));
        }

        // Order by created_at descending
        $query->orderBy('created_at', 'desc');

        // Get per page value from request, default to 5
        $perPage = $request->integer('perPage', 5);

        // Paginate results
        $bookings = $query->paginate($perPage)->withQueryString();

        // Calculate statistics (all bookings, not just current page)
        $allBookings = \App\Models\Booking::whereIn('booth_id', $boothIds)->get();
        $stats = [
            'total' => $allBookings->count(),
            'pending' => $allBookings->where('status', 'pending')->count(),
            'confirmed' => $allBookings->where('status', 'confirmed')->count(),
            'rejected' => $allBookings->where('status', 'rejected')->count(),
            'paid' => $allBookings->where('status', 'paid')->count(),
        ];

        return view('booking-requests.index', compact('event', 'bookings', 'stats'));
    }

    /**
     * Display a specific booking request details
     */
    public function bookingRequestDetails(Request $request, $eventId, $bookingId)
    {
        $event = \App\Models\Event::with('category')->findOrFail($eventId);

        // Check if the authenticated user is the event owner
        if ($event->user_id !== $request->user()->id) {
            abort(403, 'Unauthorized access to this event\'s booking requests.');
        }

        $booking = Booking::with([
            'booth.event',
            'user.ratingsReceived.event',
            'payment'
        ])
            ->where('id', $bookingId)
            ->whereHas('booth', function ($query) use ($eventId) {
                $query->where('event_id', $eventId);
            })
            ->firstOrFail();

        return view('booking-requests.details', compact('event', 'booking'));
    }

    public function confirmBookingRequest(Request $request, $eventId, $bookingId)
    {
        return $this->changeBookingRequestStatus($request, $eventId, $bookingId, 'confirmed');
    }

    public function rejectBookingRequest(Request $request, $eventId, $bookingId)
    {
        // Validate rejection reason
        $request->validate([
            'rejection_reason' => 'required|string|min:10|max:1000',
        ]);

        return $this->changeBookingRequestStatus($request, $eventId, $bookingId, 'rejected');
    }

    private function changeBookingRequestStatus(Request $request, $eventId, $bookingId, string $targetStatus)
    {
        $event = Event::findOrFail($eventId);

        if ($event->user_id !== $request->user()->id) {
            abort(403, 'Unauthorized access to this event\'s booking requests.');
        }

        $outcome = DB::transaction(function () use ($eventId, $bookingId, $targetStatus, $request): array {
            $boothId = Booking::where('id', $bookingId)->value('booth_id');
            if ($boothId) {
                Booth::where('id', $boothId)->lockForUpdate()->first();
            }

            $booking = Booking::with('booth')
                ->where('id', $bookingId)
                ->whereHas('booth', function ($query) use ($eventId) {
                    $query->where('event_id', $eventId);
                })
                ->lockForUpdate()
                ->firstOrFail();

            if ($booking->status === $targetStatus) {
                return ['result' => 'already', 'booking' => $booking];
            }

            if ($booking->status !== Booking::STATUS_PENDING) {
                return ['result' => 'not_pending', 'booking' => $booking];
            }

            $updateData = ['status' => $targetStatus];

            // Set confirmed_at timestamp when confirming a booking
            if ($targetStatus === Booking::STATUS_CONFIRMED) {
                $updateData['confirmed_at'] = now();
            }

            // Set rejection_reason and rejected_at when rejecting
            if ($targetStatus === Booking::STATUS_REJECTED) {
                $updateData['rejection_reason'] = $request->input('rejection_reason');
                $updateData['rejected_at'] = now();
            }

            $updated = Booking::where('id', $booking->id)
                ->where('status', Booking::STATUS_PENDING)
                ->update($updateData);

            if ($updated !== 1) {
                return ['result' => 'not_pending', 'booking' => $booking];
            }

            if ($targetStatus === Booking::STATUS_REJECTED) {
                $booking->booth?->update(['status' => 'available']);
            } elseif ($targetStatus === Booking::STATUS_CONFIRMED) {
                // Keep booth as 'pending' until payment is completed
                $booking->booth?->update(['status' => 'pending']);
            }

            $booking->refresh();

            return ['result' => 'updated', 'booking' => $booking];
        }, 3);

        if ($outcome['result'] === 'already') {
            return redirect()
                ->route('booking-request-details', ['event' => $eventId, 'booking' => $bookingId])
                ->with('info', "Booking request is already {$targetStatus}.");
        }

        if ($outcome['result'] === 'not_pending') {
            return redirect()
                ->route('booking-request-details', ['event' => $eventId, 'booking' => $bookingId])
                ->with('error', 'Only pending booking requests can be updated.');
        }

        $booking = $outcome['booking'];

        // Send email notification to tenant after transaction commits
        try {
            $booking->load(['user', 'booth.event.user']);
            $mailable = $targetStatus === Booking::STATUS_REJECTED
                ? new BookingRejectedMail($booking)
                : new BookingConfirmedMail($booking);
            Mail::to($booking->user->email)->send($mailable);
        } catch (\Exception $e) {
            Log::error("Failed to send booking {$targetStatus} email: " . $e->getMessage());
        }

        $message = $targetStatus === Booking::STATUS_CONFIRMED
            ? 'Booking request confirmed successfully.'
            : 'Booking request rejected successfully.';

        return redirect()
            ->route('booking-request-details', ['event' => $eventId, 'booking' => $bookingId])
            ->with('success', $message);
    }

    /**
     * Update booking statuses based on associated event date and time
     */
    private function updateBookingStatuses(): void
    {
        app(BookingStatusService::class)->syncStatuses();
    }

    /**
     * Download invoice for a booking
     */
    public function downloadInvoice(Request $request, Booking $booking)
    {
        // Load relationships
        $booking->load([
            'booth.event.category',
            'booth.event.user',
            'user',
            'payment'
        ]);

        // Check if user is authorized to download this invoice
        if ($request->user()->id !== $booking->user_id) {
            abort(403, 'Unauthorized access to this invoice.');
        }

        // Check if booking has payment completed
        if (!$booking->payment || $booking->payment->payment_status !== 'completed') {
            return redirect()->back()->with('error', 'Invoice is only available for completed payments.');
        }

        $event = $booking->booth->event;
        $booth = $booking->booth;

        // Prepare data for invoice
        $data = [
            'booking' => $booking,
            'event' => $event,
            'booth' => $booth,
            'user' => $booking->user,
            'payment' => $booking->payment,
            'invoiceNumber' => 'INV-' . str_pad($booking->id, 6, '0', STR_PAD_LEFT),
            'invoiceDate' => $booking->payment->updated_at ?? $booking->payment->created_at ?? now(),
        ];

        // Generate PDF with options to support PNG images
        $pdf = PDF::setOptions([
            'isRemoteEnabled' => true,
            'isHtml5ParserEnabled' => true,
        ])->loadView('invoices.booking', $data);

        // Download the PDF
        $filename = 'invoice-' . str_pad($booking->id, 6, '0', STR_PAD_LEFT) . '.pdf';
        return $pdf->download($filename);
    }

    /**
     * Show attendant details for event organizer
     */
    public function showAttendant(Request $request, $eventId, $bookingId)
    {
        $booking = Booking::with([
            'booth.event.category',
            'user.ratingsReceived.event',
            'payment'
        ])->findOrFail($bookingId);

        $event = $booking->booth->event;

        // Validate that the event belongs to the authenticated user (organizer)
        if ($event->user_id !== Auth::id()) {
            abort(403, 'Unauthorized access to this attendant.');
        }

        // Validate that the booking belongs to the specified event
        if ($booking->booth->event_id != $eventId) {
            abort(404, 'Booking not found for this event.');
        }

        return view('attendants.details', compact('booking', 'event'));
    }
}
