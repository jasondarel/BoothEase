<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Booth;
use App\Models\Category;
use App\Models\Event;
use App\Models\Payment;
use App\Models\Rating;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\BookingStatusService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RaceConditionGuardsTest extends TestCase
{
    use RefreshDatabase;

    private Role $organizerRole;
    private Role $tenantRole;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->organizerRole = Role::create(['name' => 'event_organizer']);
        $this->tenantRole = Role::create(['name' => 'tenant']);
        Role::create(['name' => 'user']);
        $this->category = Category::forceCreate(['name' => 'Food & Beverage']);
    }

    private function createUser(Role $role, string $suffix): User
    {
        return User::create([
            'role_id' => $role->id,
            'category_id' => $this->category->id,
            'name' => "Business {$suffix}",
            'display_name' => "User {$suffix}",
            'email' => "user_{$suffix}@example.com",
            'email_verified_at' => now(),
            'phone_number' => '+628123456' . str_pad((string) rand(1000, 9999), 4, '0', STR_PAD_LEFT),
            'password' => 'password',
        ]);
    }

    private function createEventAndBooth(User $organizer, bool $refundable = true, string $boothStatus = 'available'): array
    {
        $event = Event::create([
            'category_id' => $this->category->id,
            'title' => 'Test Expo ' . uniqid(),
            'start_time' => now()->addDays(5),
            'end_time' => now()->addDays(6),
            'registration_deadline' => now()->addDays(4),
            'status' => Event::STATUS_PUBLISHED,
            'refundable' => $refundable,
            'user_id' => $organizer->id,
        ]);

        $booth = Booth::create([
            'event_id' => $event->id,
            'floor_number' => 1,
            'name' => 'A-01',
            'size' => '3x3',
            'type' => 'Standard',
            'price' => 500000,
            'status' => $boothStatus,
        ]);

        return [$event, $booth];
    }

    public function test_second_booking_for_same_booth_is_rejected_and_does_not_leak_files(): void
    {
        Storage::fake('public');

        $organizer = $this->createUser($this->organizerRole, 'org1');
        [$event, $booth] = $this->createEventAndBooth($organizer);

        $firstResponse = $this->post(route('bookings.store'), [
            'booth_id' => $booth->id,
            'full_name' => 'Tenant One',
            'business_name' => 'Tenant Biz One',
            'email' => 'tenant1@example.com',
            'phone' => '8120000001',
            'product_pictures' => [UploadedFile::fake()->image('prod1.jpg')],
        ]);

        $firstResponse->assertRedirect(route('my-bookings'));
        $this->assertDatabaseCount('bookings', 1);
        $this->assertSame('pending', $booth->fresh()->status);

        $secondResponse = $this->post(route('bookings.store'), [
            'booth_id' => $booth->id,
            'full_name' => 'Tenant Two',
            'business_name' => 'Tenant Biz Two',
            'email' => 'tenant2@example.com',
            'phone' => '8120000002',
            'product_pictures' => [UploadedFile::fake()->image('prod2.jpg')],
        ]);

        $secondResponse->assertSessionHas('error', 'Sorry, this booth is no longer available.');
        $this->assertDatabaseCount('bookings', 1);
        $this->assertCount(1, Storage::disk('public')->allFiles('product_pictures'));
    }

    public function test_booking_cannot_be_created_if_active_booking_exists_even_when_booth_status_is_stale(): void
    {
        Storage::fake('public');

        $organizer = $this->createUser($this->organizerRole, 'org_stale');
        $tenant = $this->createUser($this->tenantRole, 'ten_stale');
        [$event, $booth] = $this->createEventAndBooth($organizer, true, 'available');

        Booking::create([
            'user_id' => $tenant->id,
            'booth_id' => $booth->id,
            'status' => Booking::STATUS_CONFIRMED,
            'confirmed_at' => now(),
            'booking_date' => now()->toDateString(),
            'total_price' => 500000,
        ]);

        $response = $this->post(route('bookings.store'), [
            'booth_id' => $booth->id,
            'full_name' => 'Another Tenant',
            'business_name' => 'Another Biz',
            'email' => 'another@example.com',
            'phone' => '8120000099',
            'product_pictures' => [UploadedFile::fake()->image('prod.jpg')],
        ]);

        $response->assertSessionHas('error', 'Sorry, this booth is no longer available.');
        $this->assertDatabaseCount('bookings', 1);
    }

    public function test_confirmed_booking_cannot_be_rejected_after_confirmation(): void
    {
        $organizer = $this->createUser($this->organizerRole, 'org2');
        $tenant = $this->createUser($this->tenantRole, 'ten2');
        [$event, $booth] = $this->createEventAndBooth($organizer, true, 'pending');

        $booking = Booking::create([
            'user_id' => $tenant->id,
            'booth_id' => $booth->id,
            'status' => Booking::STATUS_PENDING,
            'booking_date' => now()->toDateString(),
            'total_price' => 500000,
        ]);

        $this->actingAs($organizer)
            ->post(route('booking-requests.confirm', ['event' => $event->id, 'booking' => $booking->id]))
            ->assertSessionHas('success');

        $this->assertSame(Booking::STATUS_CONFIRMED, $booking->fresh()->status);

        $this->actingAs($organizer)
            ->post(route('booking-requests.reject', ['event' => $event->id, 'booking' => $booking->id]), [
                'rejection_reason' => 'Changed my mind after confirmation.',
            ])
            ->assertSessionHas('error', 'Only pending booking requests can be updated.');

        $this->assertSame(Booking::STATUS_CONFIRMED, $booking->fresh()->status);
        $this->assertSame('pending', $booth->fresh()->status);
    }

    public function test_payment_initiate_reuses_active_pending_snap_token_and_rejects_cancelled_booking(): void
    {
        config(['services.midtrans.server_key' => 'test-server-key']);
        config(['services.midtrans.client_key' => 'test-client-key']);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response(['token' => 'snap-tok-123'], 200),
        ]);

        $organizer = $this->createUser($this->organizerRole, 'org3');
        $tenant = $this->createUser($this->tenantRole, 'ten3');
        [$event, $booth] = $this->createEventAndBooth($organizer, true, 'pending');

        $booking = Booking::create([
            'user_id' => $tenant->id,
            'booth_id' => $booth->id,
            'status' => Booking::STATUS_CONFIRMED,
            'confirmed_at' => now(),
            'booking_date' => now()->toDateString(),
            'total_price' => 500000,
        ]);

        $first = $this->actingAs($tenant)->postJson(route('payment.initiate', $booking));
        $first->assertOk()->assertJson(['success' => true, 'snap_token' => 'snap-tok-123']);

        $firstOrderId = $booking->payment()->first()->transaction_id;

        // Second concurrent/repeated initiate reuses existing Snap token without calling Midtrans again
        $second = $this->actingAs($tenant)->postJson(route('payment.initiate', $booking));
        $second->assertOk()->assertJson(['success' => true, 'snap_token' => 'snap-tok-123']);

        Http::assertSentCount(1);
        $this->assertSame($firstOrderId, $booking->payment()->first()->transaction_id);

        // Cancelled booking cannot initiate payment
        $booking->update(['status' => Booking::STATUS_CANCELLED]);
        $booking->payment()->update(['payment_status' => 'cancelled', 'snap_token' => null]);

        $third = $this->actingAs($tenant)->postJson(route('payment.initiate', $booking));
        $third->assertStatus(409);
    }

    public function test_late_midtrans_settlement_after_expiry_does_not_steal_freed_booth(): void
    {
        config(['services.midtrans.server_key' => 'test-server-key']);

        $organizer = $this->createUser($this->organizerRole, 'org4');
        $tenant = $this->createUser($this->tenantRole, 'ten4');
        [$event, $booth] = $this->createEventAndBooth($organizer, true, 'pending');

        $booking = Booking::create([
            'user_id' => $tenant->id,
            'booth_id' => $booth->id,
            'status' => Booking::STATUS_CONFIRMED,
            'confirmed_at' => now()->subHours(4),
            'booking_date' => now()->toDateString(),
            'total_price' => 500000,
        ]);

        $payment = Payment::create([
            'booking_id' => $booking->id,
            'payment_method' => 'midtrans',
            'payment_status' => 'pending',
            'amount' => 500000,
            'transaction_id' => 'BOOKING-' . $booking->id . '-LATE',
            'snap_token' => 'snap-late',
        ]);

        // 3-hour expiry cancels booking and frees booth
        app(BookingStatusService::class)->syncStatuses();
        $this->assertSame(Booking::STATUS_CANCELLED, $booking->fresh()->status);
        $this->assertSame('available', $booth->fresh()->status);

        $signature = hash('sha512', $payment->transaction_id . '200' . '500000.00' . 'test-server-key');

        $webhook = $this->postJson(route('payment.notification'), [
            'order_id' => $payment->transaction_id,
            'status_code' => '200',
            'gross_amount' => '500000.00',
            'signature_key' => $signature,
            'transaction_status' => 'settlement',
            'payment_type' => 'gopay',
        ]);

        $webhook->assertOk();
        $this->assertSame('completed', $payment->fresh()->payment_status);
        $this->assertSame(Booking::STATUS_CANCELLED, $booking->fresh()->status);
        $this->assertSame('available', $booth->fresh()->status);
    }

    public function test_completed_payment_prevents_expiry_cancellation_and_webhook_is_idempotent(): void
    {
        config(['services.midtrans.server_key' => 'test-server-key']);

        $organizer = $this->createUser($this->organizerRole, 'org5');
        $tenant = $this->createUser($this->tenantRole, 'ten5');
        [$event, $booth] = $this->createEventAndBooth($organizer, true, 'pending');

        $booking = Booking::create([
            'user_id' => $tenant->id,
            'booth_id' => $booth->id,
            'status' => Booking::STATUS_CONFIRMED,
            'confirmed_at' => now()->subHours(4),
            'booking_date' => now()->toDateString(),
            'total_price' => 500000,
        ]);

        $payment = Payment::create([
            'booking_id' => $booking->id,
            'payment_method' => 'midtrans',
            'payment_status' => 'pending',
            'amount' => 500000,
            'transaction_id' => 'BOOKING-' . $booking->id . '-OK',
            'snap_token' => 'snap-ok',
        ]);

        $signature = hash('sha512', $payment->transaction_id . '200' . '500000.00' . 'test-server-key');

        $this->postJson(route('payment.notification'), [
            'order_id' => $payment->transaction_id,
            'status_code' => '200',
            'gross_amount' => '500000.00',
            'signature_key' => $signature,
            'transaction_status' => 'settlement',
            'payment_type' => 'gopay',
        ])->assertOk();

        // Delayed 'pending' webhook must not revert completed payment
        $this->postJson(route('payment.notification'), [
            'order_id' => $payment->transaction_id,
            'status_code' => '201',
            'gross_amount' => '500000.00',
            'signature_key' => hash('sha512', $payment->transaction_id . '201' . '500000.00' . 'test-server-key'),
            'transaction_status' => 'pending',
            'payment_type' => 'gopay',
        ])->assertOk();

        app(BookingStatusService::class)->syncStatuses();

        $this->assertSame('completed', $payment->fresh()->payment_status);
        $this->assertSame(Booking::STATUS_PAID, $booking->fresh()->status);
        $this->assertSame('booked', $booth->fresh()->status);
    }

    public function test_refund_request_cannot_be_duplicated_or_double_processed(): void
    {
        $organizer = $this->createUser($this->organizerRole, 'org6');
        $tenant = $this->createUser($this->tenantRole, 'ten6');
        [$event, $booth] = $this->createEventAndBooth($organizer, true, 'booked');

        $booking = Booking::create([
            'user_id' => $tenant->id,
            'booth_id' => $booth->id,
            'status' => Booking::STATUS_PAID,
            'booking_date' => now()->toDateString(),
            'total_price' => 500000,
        ]);

        $payload = [
            'account_holder_name' => 'Tenant Six',
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'reason' => 'Unable to attend the event due to schedule conflict.',
        ];

        $this->actingAs($tenant)->post(route('refund-request.store', $booking), $payload)
            ->assertRedirect(route('my-booking-details', $booking->id));
        $this->assertDatabaseCount('refund_requests', 1);

        // Second submission is blocked
        $this->actingAs($tenant)->post(route('refund-request.store', $booking), $payload)
            ->assertSessionHas('error');
        $this->assertDatabaseCount('refund_requests', 1);

        $refundRequest = RefundRequest::first();

        // Approve once
        $this->actingAs($organizer)
            ->patch(route('refund-requests.approve', ['event' => $event->id, 'refundRequest' => $refundRequest->id]))
            ->assertSessionHas('success');

        $this->assertSame(RefundRequest::STATUS_APPROVED, $refundRequest->fresh()->status);
        $this->assertSame(Booking::STATUS_CANCELLED, $booking->fresh()->status);
        $this->assertSame('available', $booth->fresh()->status);

        // Rejecting an already-approved refund does not overwrite status
        $this->actingAs($organizer)
            ->patch(route('refund-requests.reject', ['event' => $event->id, 'refundRequest' => $refundRequest->id]), [
                'rejection_reason' => 'Too late to reject after approval.',
            ])
            ->assertSessionHas('info', 'This refund request has already been processed.');

        $this->assertSame(RefundRequest::STATUS_APPROVED, $refundRequest->fresh()->status);
    }

    public function test_duplicate_ratings_and_db_unique_constraints_are_enforced(): void
    {
        $organizer = $this->createUser($this->organizerRole, 'org7');
        $tenant = $this->createUser($this->tenantRole, 'ten7');
        [$event, $booth] = $this->createEventAndBooth($organizer, true, 'booked');

        $booking = Booking::create([
            'user_id' => $tenant->id,
            'booth_id' => $booth->id,
            'status' => Booking::STATUS_COMPLETED,
            'booking_date' => now()->toDateString(),
            'total_price' => 500000,
        ]);

        $this->actingAs($tenant)
            ->postJson(route('rating.store', $booking), ['rating' => 5, 'feedback' => 'Great event!'])
            ->assertOk();

        $this->actingAs($tenant)
            ->postJson(route('rating.store', $booking), ['rating' => 4, 'feedback' => 'Duplicate!'])
            ->assertStatus(400);

        $this->assertDatabaseCount('ratings', 1);

        // DB-level unique constraint on ratings(event_id, rater_id, ratee_id)
        $this->expectException(QueryException::class);
        Rating::create([
            'event_id' => $event->id,
            'rater_id' => $tenant->id,
            'ratee_id' => $organizer->id,
            'rating' => 3,
        ]);
    }
}
