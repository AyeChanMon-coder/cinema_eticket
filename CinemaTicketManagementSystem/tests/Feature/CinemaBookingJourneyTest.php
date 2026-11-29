<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CinemaBookingJourneyTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private User $admin;

    private int $roomId;

    private int $otherRoomId;

    private int $movieId;

    private int $showtimeId;

    private int $firstSeatId;

    private int $secondSeatId;

    private int $otherRoomSeatId;

    private int $paymentMethodId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Asia/Yangon']);
        Carbon::setTestNow(Carbon::parse('2026-11-07 12:00:00', 'Asia/Yangon'));

        $now = now();
        $cinemaId = DB::table('cinemas')->insertGetId([
            'name' => 'Journey Cinema',
            'location' => 'Yangon',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'cinemaId');
        $this->roomId = $this->createRoom($cinemaId, 'Room 1');
        $this->otherRoomId = $this->createRoom($cinemaId, 'Room 2');

        $this->movieId = DB::table('movies')->insertGetId([
            'title' => 'Integration Test Movie',
            'genre' => 'Drama',
            'description' => 'A movie used for the booking journey tests.',
            'duration' => 120,
            'rating' => 8.5,
            'created_at' => $now,
            'updated_at' => $now,
        ], 'movieId');
        $this->showtimeId = DB::table('showtimes')->insertGetId([
            'date' => '2026-11-07',
            'time' => '12:30:00',
            'roomId' => $this->roomId,
            'movieId' => $this->movieId,
            'created_at' => $now,
            'updated_at' => $now,
        ], 'showtimeId');

        $this->firstSeatId = $this->createSeat($this->roomId, 'A1');
        $this->secondSeatId = $this->createSeat($this->roomId, 'A2');
        $this->otherRoomSeatId = $this->createSeat($this->otherRoomId, 'A1');

        $this->customer = User::create([
            'name' => 'Journey Customer',
            'email' => 'journey-customer@example.com',
            'password' => 'password',
            'userType' => 1,
        ]);
        $this->admin = User::create([
            'name' => 'Journey Admin',
            'email' => 'journey-admin@example.com',
            'password' => 'password',
            'userType' => 2,
        ]);
        $this->paymentMethodId = DB::table('payment_methods')->insertGetId([
            'code' => 'JOURNEY_TEST',
            'name' => 'Test transfer',
            'isActive' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], 'paymentMethodId');

        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_customer_can_browse_movies_and_fetch_movie_details_with_upcoming_showtimes(): void
    {
        $this->getJson('/api/movies')
            ->assertOk()
            ->assertJsonFragment([
                'movieId' => $this->movieId,
                'title' => 'Integration Test Movie',
            ])
            ->assertJsonPath('0.showtimes.0.showtimeId', $this->showtimeId)
            ->assertJsonPath('0.showtimes.0.room.roomId', $this->roomId);

        $this->getJson("/api/movies/{$this->movieId}")
            ->assertOk()
            ->assertJsonPath('movieId', $this->movieId)
            ->assertJsonPath('description', 'A movie used for the booking journey tests.')
            ->assertJsonPath('duration', 120)
            ->assertJsonPath('showtimes.0.showtimeId', $this->showtimeId);
    }

    public function test_seat_map_reflects_a_live_hold_and_rejects_another_customer_for_that_seat(): void
    {
        $this->getJson("/api/showtimes/{$this->showtimeId}/seats")
            ->assertOk()
            ->assertJsonPath('0.seatId', $this->firstSeatId)
            ->assertJsonPath('0.isBooked', false);

        $hold = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/bookings/hold', [
                'showtimeId' => $this->showtimeId,
                'seatIds' => [$this->firstSeatId],
            ])
            ->assertCreated()
            ->assertJsonPath('status', 'pending');

        $this->getJson("/api/showtimes/{$this->showtimeId}/seats")
            ->assertOk()
            ->assertJsonPath('0.isBooked', true);

        $anotherCustomer = $this->createCustomer('journey-another@example.com');
        $this->actingAs($anotherCustomer, 'sanctum')
            ->postJson('/api/bookings/hold', [
                'showtimeId' => $this->showtimeId,
                'seatIds' => [$this->firstSeatId],
            ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'One or more selected seats are no longer available for this showtime.');

        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseHas('bookings', [
            'bookingId' => $hold->json('bookingId'),
            'userId' => $this->customer->userId,
        ]);
    }

    public function test_booking_endpoints_require_login_and_customer_history_is_private(): void
    {
        $this->getJson('/api/bookings')->assertUnauthorized();
        $this->postJson('/api/bookings/hold', [
            'showtimeId' => $this->showtimeId,
            'seatIds' => [$this->firstSeatId],
        ])->assertUnauthorized();

        $otherCustomer = $this->createCustomer('journey-private@example.com');
        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/bookings/hold', [
                'showtimeId' => $this->showtimeId,
                'seatIds' => [$this->firstSeatId],
            ])
            ->assertCreated();
        $this->actingAs($otherCustomer, 'sanctum')
            ->postJson('/api/bookings/hold', [
                'showtimeId' => $this->showtimeId,
                'seatIds' => [$this->secondSeatId],
            ])
            ->assertCreated();

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.userId', $this->customer->userId)
            ->assertJsonPath('0.seats.0.seatId', $this->firstSeatId);
    }

    public function test_hold_rejects_duplicate_seats_and_seats_from_another_room(): void
    {
        $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/bookings/hold', [
                'showtimeId' => $this->showtimeId,
                'seatIds' => [$this->firstSeatId, $this->firstSeatId],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('seatIds.1');

        $this->postJson('/api/bookings/hold', [
            'showtimeId' => $this->showtimeId,
            'seatIds' => [$this->otherRoomSeatId],
        ])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'One or more selected seats do not belong to this showtime room.');

        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_customer_can_submit_payment_for_an_active_hold(): void
    {
        $bookingResponse = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/bookings/hold', [
                'showtimeId' => $this->showtimeId,
                'seatIds' => [$this->firstSeatId],
            ])
            ->assertCreated();

        $paymentResponse = $this->postJson('/api/payments', [
            'bookingId' => $bookingResponse->json('bookingId'),
            'amount' => 1000,
            'paymentMethodId' => $this->paymentMethodId,
            'paymentSlip' => $this->paymentSlip(),
        ])
            ->assertCreated()
            ->assertJsonPath('paymentStatus', 'pending')
            ->assertJsonPath('paymentMethod', 'Test transfer');

        $this->assertDatabaseHas('bookings', [
            'bookingId' => $bookingResponse->json('bookingId'),
            'status' => 'pending',
            'holdExpiresAt' => null,
        ]);
        $this->assertDatabaseHas('payments', [
            'paymentId' => $paymentResponse->json('paymentId'),
            'bookingId' => $bookingResponse->json('bookingId'),
            'paymentStatus' => 'pending',
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'userId' => $this->admin->userId,
            'paymentId' => $paymentResponse->json('paymentId'),
            'title' => 'New booking payment',
        ]);
        Storage::disk('public')->assertExists(
            DB::table('payments')->where('paymentId', $paymentResponse->json('paymentId'))->value('paymentSlipUrl')
        );

        $this->actingAs($this->customer, 'sanctum')
            ->get("/api/admin/payments/{$paymentResponse->json('paymentId')}/slip")
            ->assertForbidden();
        $this->actingAs($this->admin, 'sanctum')
            ->get("/api/admin/payments/{$paymentResponse->json('paymentId')}/slip")
            ->assertOk();
    }

    public function test_admin_approval_confirms_booking_and_customer_can_see_the_result(): void
    {
        $bookingResponse = $this->actingAs($this->customer, 'sanctum')
            ->postJson('/api/bookings/hold', [
                'showtimeId' => $this->showtimeId,
                'seatIds' => [$this->firstSeatId],
            ])
            ->assertCreated();
        $paymentResponse = $this->postJson('/api/payments', [
            'bookingId' => $bookingResponse->json('bookingId'),
            'amount' => 1000,
            'paymentMethodId' => $this->paymentMethodId,
            'paymentSlip' => $this->paymentSlip(),
        ])->assertCreated();

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/admin/payments/{$paymentResponse->json('paymentId')}/status", [
                'paymentStatus' => 'approved',
            ])
            ->assertOk()
            ->assertJsonPath('paymentStatus', 'approved');

        $this->assertDatabaseHas('bookings', [
            'bookingId' => $bookingResponse->json('bookingId'),
            'status' => 'confirmed',
            'holdExpiresAt' => null,
        ]);
        $this->assertDatabaseHas('user_notifications', [
            'userId' => $this->customer->userId,
            'paymentId' => $paymentResponse->json('paymentId'),
            'title' => 'Payment approved',
        ]);

        $this->actingAs($this->customer, 'sanctum')
            ->getJson('/api/bookings')
            ->assertOk()
            ->assertJsonPath('0.status', 'confirmed')
            ->assertJsonPath('0.payment.paymentStatus', 'approved');
        $this->getJson("/api/showtimes/{$this->showtimeId}/seats")
            ->assertOk()
            ->assertJsonPath('0.isBooked', true);
    }

    private function createRoom(int $cinemaId, string $name): int
    {
        $now = now();

        return DB::table('rooms')->insertGetId([
            'name' => $name,
            'cinemaId' => $cinemaId,
            'created_at' => $now,
            'updated_at' => $now,
        ], 'roomId');
    }

    private function createSeat(int $roomId, string $seatNumber): int
    {
        $now = now();

        return DB::table('seats')->insertGetId([
            'seatNumber' => $seatNumber,
            'isBooked' => false,
            'seatType' => 'Standard',
            'seatPrice' => 1000,
            'status' => 0,
            'roomId' => $roomId,
            'created_at' => $now,
            'updated_at' => $now,
        ], 'seatId');
    }

    private function createCustomer(string $email): User
    {
        return User::create([
            'name' => 'Another Customer',
            'email' => $email,
            'password' => 'password',
            'userType' => 1,
        ]);
    }

    private function paymentSlip(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            'payment.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/lqAAAAAASUVORK5CYII=', true)
        );
    }
}
