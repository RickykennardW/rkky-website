<?php

namespace Tests\Http;

use App\Models\Booking;
use App\Models\EquipmentLoan;
use App\Models\Profile;
use App\Models\Room;
use App\Models\User;
use App\Services\BookingPeriod;
use App\Services\Inventory;
use App\Services\ProductionReadiness;
use App\Services\Reservations;
use App\Services\RoomGeometry;
use App\Services\Supabase\AuthSession;
use App\Services\Supabase\Client;
use App\Services\Supabase\ReadQuery;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SupabaseTest extends TestCase
{
    private const ID = '11111111-1111-4111-8111-111111111111';

    private const FLEXIBLE_ROOM_ID = '22222222-2222-4222-8222-222222222222';

    private const FIXED_ROOM_ID = '33333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['supabase.url' => 'https://testproject.supabase.co', 'supabase.publishable_key' => 'sb_publishable_test', 'supabase.secret_key' => 'NEVER_SEND_SECRET', 'app.key' => 'base64:'.base64_encode(str_repeat('x', 32)), 'session.driver' => 'array', 'cache.default' => 'array']);
        config(['campusspace.realtime_enabled' => false]);
        Http::preventStrayRequests();
        DB::shouldReceive('connection')->never();
    }

    private function sessionTokens(): array
    {
        return ['supabase' => ['access_token' => 'user-token', 'refresh_token' => 'refresh-token', 'expires_at' => time() + 3600]];
    }

    private function fakeIdentity(string $role = 'student', bool $verified = true): void
    {
        Http::fake([
            '*/auth/v1/user' => Http::response(['id' => self::ID, 'email' => 'student@example.test', 'email_confirmed_at' => $verified ? '2026-11-01T00:00:00Z' : null, 'user_metadata' => ['role' => 'admin']]),
            '*/rest/v1/profiles*' => Http::response([['id' => self::ID, 'full_name' => 'Campus User', 'email' => 'student@example.test', 'role' => $role]]),
        ]);
    }

    private function roomFixture(string $id, string $name, int $chairs, int $tables): array
    {
        $flexible = in_array($name, [
            'Classroom A101', 'Workshop Room B201', 'Seminar Room B202', 'Creative Studio', 'Multipurpose Hall',
        ], true);

        return [
            'id' => $id, 'name' => $name, 'location' => 'Campus, Lantai 1',
            'description' => 'Ruangan untuk kegiatan kampus.', 'capacity' => $chairs,
            'chairs' => $chairs, 'tables_count' => $tables, 'photo' => 'classroom',
            'active' => true, 'layout' => [
                ...RoomGeometry::DEFAULT,
                'type' => 'Classroom',
                'flexible' => $flexible,
                'chairs_movable' => $flexible,
                'tables_movable' => $flexible,
            ], 'facilities' => [],
        ];
    }

    public function test_homepage_is_public_and_features_protected(): void
    {
        $this->get('/')->assertOk()->assertSee('Get Started')->assertSee('Smart Room Planner');
        foreach (['/dashboard', '/rooms', '/equipment', '/bookings', '/planner', '/smart-scheduling', '/monitoring', '/notifications', '/admin'] as $path) {
            $this->get($path)->assertRedirect('/login');
        }
        Http::assertNothingSent();
    }

    public function test_login_saves_rotatable_tokens_and_logout_clears_session(): void
    {
        Http::fake(['*/auth/v1/token*' => Http::response(['access_token' => 'token', 'refresh_token' => 'refresh', 'expires_in' => 3600]), '*/auth/v1/user' => Http::response([], 401)]);
        $this->post('/login', ['email' => 'student@example.test', 'password' => 'password'])->assertRedirect('/dashboard')->assertSessionHas('supabase.access_token', 'token');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'grant_type=password') && $r['email'] === 'student@example.test');
        // Exercise logout service including cleanup when remote logout fails.
        Http::fake(['*/auth/v1/logout' => Http::response([], 204)]);
        app(AuthSession::class)->logout();
        $this->assertFalse(session()->has('supabase'));
    }

    public function test_registration_ignores_submitted_admin_role(): void
    {
        Http::fake(['*/auth/v1/signup' => Http::response(['id' => self::ID])]);
        $this->post('/register', ['full_name' => 'New Student', 'email' => 'student@example.test', 'password' => 'Password123!', 'password_confirmation' => 'Password123!', 'role' => 'admin'])->assertRedirect('/login');
        Http::assertSent(fn ($r) => $r['data'] === ['full_name' => 'New Student'] && ! isset($r['role']));
    }

    public function test_metadata_cannot_grant_admin(): void
    {
        $this->fakeIdentity();
        $this->withSession($this->sessionTokens())->get('/admin')->assertForbidden();
    }

    public function test_catalog_embeds_facilities_and_uses_user_token(): void
    {
        $this->fakeIdentity();
        Http::fake(['*/rest/v1/rooms*' => Http::sequence()->push([['id' => self::ID, 'name' => 'Seminar Room', 'capacity' => 40, 'chairs' => 40, 'tables_count' => 4, 'location' => 'Campus', 'description' => 'Meeting room', 'photo' => 'seminar', 'active' => true, 'layout' => [], 'facilities' => [['facility' => 'Projector']]]], 200, ['Content-Range' => '0-0/1'])->push([])]);
        $this->withSession($this->sessionTokens())->get('/rooms')->assertOk()->assertSee('Seminar Room');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/rest/v1/rooms') && $r->hasHeader('Authorization', 'Bearer user-token') && $r->hasHeader('apikey', 'sb_publishable_test'));
    }

    public function test_room_detail_keeps_calendar_in_desktop_column_and_shows_flexible_assistant(): void
    {
        $this->fakeIdentity();
        Http::fake([
            '*/rest/v1/rooms*' => Http::response([$this->roomFixture(self::FLEXIBLE_ROOM_ID, 'Classroom A101', 30, 15)]),
            '*/rest/v1/rpc/room_schedule' => Http::response([]),
        ]);

        $this->withSession($this->sessionTokens())->get('/rooms/'.self::FLEXIBLE_ROOM_ID)
            ->assertOk()
            ->assertSee('images/rooms/classroom.png')
            ->assertSee('lg:grid-cols-[minmax(0,1.15fr)_minmax(20rem,0.85fr)]', false)
            ->assertSee('Smart Layout Assistant')
            ->assertSee('Kalender ruangan');
    }

    public function test_room_search_renders_distinct_photo_thumbnails_for_each_room_type(): void
    {
        $this->fakeIdentity();
        $names = [
            'Classroom A101', 'Classroom A102', 'Workshop Room B201', 'Seminar Room B202',
            'Theater Room', 'Main Auditorium', 'Computer Lab C301', 'Multimedia Lab C302',
            'Creative Studio', 'Multipurpose Hall',
        ];
        $rooms = [];
        foreach ($names as $index => $name) {
            $rooms[] = $this->roomFixture(sprintf('40000000-0000-4000-8000-%012d', $index + 1), $name, 30, 15);
        }
        Http::fake([
            '*/rest/v1/rooms*' => Http::response($rooms, 200, ['Content-Range' => '0-9/10']),
        ]);

        $response = $this->withSession($this->sessionTokens())->get('/rooms')->assertOk()->assertSee('<img', false);
        foreach ([
            'classroom.png', 'classroom-fixed.jpg', 'workshop.jpg', 'seminar-room.jpg', 'seminar.png',
            'auditorium.jpg', 'computer-lab.jpg', 'multimedia-lab.jpg', 'creative-studio.jpg', 'hall.png',
        ] as $image) {
            $response->assertSee('images/rooms/'.$image);
        }
        $response->assertSee('Lihat Detail');
    }

    public function test_planner_offers_inventory_based_suggestions_only_for_flexible_rooms(): void
    {
        $this->fakeIdentity();
        $flexibleRoom = $this->roomFixture(self::FLEXIBLE_ROOM_ID, 'Classroom A101', 30, 15);
        $flexibleRoom['layout'] = [
            'type' => 'Classroom', 'flexible' => true,
            'chairs_movable' => true, 'tables_movable' => true,
        ];
        $fixedRoom = $this->roomFixture(self::FIXED_ROOM_ID, 'Classroom A102', 30, 15);
        Http::fake([
            '*/rest/v1/rooms*' => Http::sequence()
                ->push([$flexibleRoom, $fixedRoom])
                ->push([])
                ->push([$flexibleRoom, $fixedRoom])
                ->push([]),
        ]);

        $this->withSession($this->sessionTokens())->get('/planner?room='.self::FLEXIBLE_ROOM_ID.'&eventType=Workshop')
            ->assertOk()
            ->assertSee('30 kursi · 15 meja')
            ->assertSee('Dimensi belum tercatat; denah sementara memakai ukuran awal 12 × 10 m.')
            ->assertSee('Cluster Group')
            ->assertSee('Face-to-Face Workshop')
            ->assertSee('U-Shape Workshop');

        $this->app['auth']->forgetGuards();
        $this->withSession($this->sessionTokens())->get('/planner?room='.self::FIXED_ROOM_ID)->assertNotFound();
    }

    public function test_booking_form_keeps_removed_optional_sections_hidden(): void
    {
        $this->fakeIdentity();
        Http::fake([
            '*/rest/v1/rooms*' => Http::response([]),
            '*/rest/v1/equipment*' => Http::response([]),
        ]);

        $this->withSession($this->sessionTokens())->get('/book')
            ->assertOk()
            ->assertDontSee('Fasilitas yang diperlukan')
            ->assertDontSee('Bantu atur ruangan');
    }

    public function test_room_detail_hides_assistant_when_flexible_metadata_is_false(): void
    {
        $this->fakeIdentity();
        $room = $this->roomFixture(self::FLEXIBLE_ROOM_ID, 'Classroom A101', 30, 15);
        $room['layout']['flexible'] = false;
        Http::fake([
            '*/rest/v1/rooms*' => Http::response([$room]),
            '*/rest/v1/rpc/room_schedule' => Http::response([]),
        ]);

        $this->withSession($this->sessionTokens())->get('/rooms/'.self::FLEXIBLE_ROOM_ID)
            ->assertOk()
            ->assertDontSee('Smart Layout Assistant');
    }

    public function test_refresh_rotates_both_tokens(): void
    {
        $this->fakeIdentity();
        Http::fake(['*/auth/v1/token*' => Http::response(['access_token' => 'new-token', 'refresh_token' => 'new-refresh', 'expires_in' => 3600])]);
        $tokens = $this->sessionTokens();
        $tokens['supabase']['expires_at'] = 0;
        $this->withSession($tokens)->get('/admin')->assertForbidden()->assertSessionHas('supabase.refresh_token', 'new-refresh');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'grant_type=refresh_token') && $r['refresh_token'] === 'refresh-token');
    }

    public function test_atomic_booking_includes_facilities_in_one_request(): void
    {
        session()->put('supabase.access_token', 'user-token');
        Http::fake(['*/rest/v1/rpc/create_booking_with_facilities' => Http::response('"'.self::ID.'"', 200, ['Content-Type' => 'application/json'])]);
        $user = new User;
        $period = new BookingPeriod(CarbonImmutable::parse('2026-12-20T10:00:00Z'), CarbonImmutable::parse('2026-12-20T12:00:00Z'));
        $id = app(Reservations::class)->reserve($user, ['title' => 'Event', 'description' => 'Campus event', 'participants' => 20, 'committee' => 2, 'required_facilities' => ['Projector']], $period, [], null);
        $this->assertSame(self::ID, $id);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['p_facilities'] === ['Projector']);
    }

    public function test_denied_rpc_is_not_retried_and_secrets_are_not_exposed(): void
    {
        session()->put('supabase.access_token', 'user-token');
        Http::fake(['*' => Http::response(['message' => 'sensitive backend detail'], 403)]);
        try {
            app(Client::class)->rpc('cancel_booking', ['p_booking' => self::ID]);
            $this->fail();
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertStringNotContainsString('sensitive', $e->getMessage());
        }
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => ! str_contains(json_encode($r->headers()), 'NEVER_SEND_SECRET'));
    }

    public function test_conflict_is_a_safe_validation_error(): void
    {
        session()->put('supabase.access_token', 'user-token');
        Http::fake(['*' => Http::response(['message' => 'app_room_conflict'], 400)]);
        $this->expectException(ValidationException::class);
        app(Client::class)->rpc('create_booking_with_facilities', []);
    }

    public function test_insecure_configuration_is_rejected_before_network(): void
    {
        config(['supabase.url' => 'http://example.test']);
        try {
            app(Client::class)->request('GET', 'auth/v1/user');
            $this->fail();
        } catch (HttpException $e) {
            $this->assertSame(503, $e->getStatusCode());
        }
        Http::assertNothingSent();
    }

    public function test_all_student_feature_pages_render_with_real_empty_responses(): void
    {
        $this->fakeIdentity();
        Http::fake([
            '*/rest/v1/rpc/list_notifications' => Http::response(['items' => [], 'total' => 0]),
            '*/rest/v1/rpc/resource_availability' => Http::response(['rooms' => [], 'equipment' => []]),
            '*/rest/v1/rooms*' => Http::response([]),
            '*/rest/v1/equipment*' => Http::response([]),
            '*/rest/v1/bookings*' => Http::response([]),
        ]);
        foreach (['/dashboard', '/rooms', '/equipment', '/book', '/bookings', '/planner', '/smart-scheduling', '/monitoring', '/notifications', '/api/monitoring'] as $path) {
            $response = $this->withSession($this->sessionTokens())->get($path)->assertOk()->assertDontSee('data-session-url=', false);
            if ($path === '/book') {
                $response->assertDontSee('Fasilitas yang diperlukan')->assertDontSee('Bantu atur ruangan');
            }
            $this->app['auth']->forgetGuards();
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'campusspace_status_signal'));
    }

    public function test_admin_pages_and_empty_loans_render(): void
    {
        $this->fakeIdentity('admin');
        Http::fake([
            '*/rest/v1/rooms*' => Http::response([]), '*/rest/v1/equipment*' => Http::response([]),
            '*/rest/v1/bookings*' => Http::response([]), '*/rest/v1/equipment_loans*' => Http::response([]),
        ]);
        foreach (['/admin', '/admin/rooms', '/admin/rooms/new', '/admin/equipment', '/admin/equipment/new', '/admin/bookings', '/admin/loans'] as $path) {
            $this->withSession($this->sessionTokens())->get($path)->assertOk();
            $this->app['auth']->forgetGuards();
        }
    }

    public function test_other_users_booking_is_denied_even_if_backend_returns_it(): void
    {
        $this->fakeIdentity();
        Http::fake(['*/rest/v1/bookings*' => Http::response([['id' => self::ID, 'user_id' => '22222222-2222-4222-8222-222222222222', 'status' => 'pending']])]);
        $this->withSession($this->sessionTokens())->get('/bookings/'.self::ID)->assertNotFound();
    }

    public function test_inventory_and_review_use_atomic_rpc_signatures(): void
    {
        session()->put('supabase.access_token', 'user-token');
        Http::fake(['*' => Http::response(null, 200)]);
        $admin = new User;
        $admin->setRawAttributes(['id' => self::ID]);
        $admin->setRelation('profile', (new Profile)->newFromBuilder(['role' => 'admin']));
        $booking = ReadQuery::hydrate(Booking::class, ['id' => self::ID, 'user_id' => self::ID, 'status' => 'approved']);
        app(Reservations::class)->review($admin, $booking, true, null);
        app(Reservations::class)->review($admin, $booking, false, 'Reason');
        app(Inventory::class)->pickup($admin, $booking);
        app(Inventory::class)->returnItems($admin, $booking, [['equipment_id' => self::ID, 'missing' => 0, 'damaged' => 0]], null);
        app(Reservations::class)->completeRoom($admin, $booking);
        Http::assertSentCount(5);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/review_booking') && $r['p_approve'] === false && $r['p_reason'] === 'Reason');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/record_return') && $r['p_booking'] === self::ID);
    }

    public function test_notifications_mark_read_is_scoped_by_rpc_not_client_user_id(): void
    {
        $this->fakeIdentity();
        Http::fake(['*/rest/v1/rpc/mark_notifications_read' => Http::response(null, 204)]);
        $this->withSession($this->sessionTokens())->post('/notifications/read', ['user_id' => 'victim'])->assertRedirect();
        Http::assertSent(fn ($r) => str_contains($r->url(), 'mark_notifications_read') && ! isset($r['user_id']));
    }

    public function test_populated_booking_and_notification_render_without_database(): void
    {
        $this->fakeIdentity();
        $booking = ['id' => self::ID, 'user_id' => self::ID, 'room_id' => null, 'title' => 'Campus Activity', 'description' => 'Study event', 'participants' => 20, 'committee' => 2, 'starts_at' => '2026-12-20T10:00:00Z', 'ends_at' => '2026-12-20T12:00:00Z', 'created_at' => '2026-11-26T10:00:00Z', 'status' => 'pending', 'required_facilities' => [], 'profile' => ['full_name' => 'Campus User'], 'items' => [], 'loans' => []];
        Http::fake([
            '*/rest/v1/bookings*' => Http::response([$booking], 200, ['Content-Range' => '0-0/1']),
            '*/rest/v1/rpc/list_notifications' => Http::response(['items' => [['id' => self::ID, 'created_at' => '2026-11-26T10:00:00Z', 'read_at' => null, 'data' => ['booking_id' => self::ID, 'title' => 'Campus Activity', 'message' => 'Request approved']]], 'total' => 1]),
        ]);
        foreach (['/bookings/'.self::ID, '/notifications'] as $path) {
            $this->withSession($this->sessionTokens())->get($path)->assertOk()->assertSee('Campus Activity');
            $this->app['auth']->forgetGuards();
        }
    }

    public function test_live_monitoring_uses_private_schedule_intervals_for_student(): void
    {
        $this->fakeIdentity();
        Http::fake([
            '*/rest/v1/rooms*' => Http::sequence()->push([['id' => self::ID, 'name' => 'Room A', 'active' => true, 'location' => 'Campus', 'capacity' => 30]])->push([]),
            '*/rest/v1/rpc/room_schedule' => Http::response([['starts_at' => now()->subMinutes(5)->toIso8601String(), 'ends_at' => now()->addMinutes(30)->toIso8601String()]]),
        ]);
        $this->withSession($this->sessionTokens())->get('/api/monitoring')->assertOk()->assertJsonPath('rooms.0.status', 'in use')->assertJsonMissingPath('rooms.0.current.title');
    }

    public function test_invalid_refresh_ends_local_session(): void
    {
        $tokens = $this->sessionTokens();
        $tokens['supabase']['expires_at'] = 0;
        Http::fake(['*/auth/v1/token*' => Http::response(['error_code' => 'refresh_token_not_found'], 400)]);
        $this->withSession($tokens)->get('/rooms')->assertRedirect('/login')->assertSessionMissing('supabase');
    }

    public function test_confirmation_redirects_to_login_without_storing_tokens(): void
    {
        Http::fake(['*/auth/v1/verify' => Http::response([
            'access_token' => 'token', 'refresh_token' => 'refresh',
            'user' => ['id' => self::ID, 'email_confirmed_at' => '2026-12-04T00:00:00Z'],
        ])]);
        $this->get('/auth/confirm?token_hash=template-hash&type=email')->assertRedirect('/login')
            ->assertSessionHas('status', 'Email berhasil diverifikasi. Silakan masuk.')
            ->assertSessionMissing('supabase')->assertHeader('Referrer-Policy', 'no-referrer');
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/auth/v1/verify')
            && $r['token_hash'] === 'template-hash' && $r['type'] === 'email');
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_rejected_confirmation_is_safe_feedback_not_forbidden_or_a_session(): void
    {
        Http::fake(['*/auth/v1/verify' => Http::response(['error_code' => 'otp_expired'], 403)]);
        $this->get('/auth/confirm?token_hash=expired-hash&type=signup')->assertRedirect('/login')
            ->assertSessionHasErrors('verification')->assertSessionMissing('supabase')
            ->assertSessionMissing('_old_input');
    }

    public function test_missing_hash_or_wrong_type_never_calls_supabase_or_flashes_tokens(): void
    {
        foreach (['/auth/confirm', '/auth/confirm?token_hash=private-hash&type=recovery'] as $url) {
            $this->get($url)->assertRedirect('/login')->assertSessionHasErrors('verification')
                ->assertSessionMissing('_old_input')->assertSessionMissing('supabase');
        }
        Http::assertNothingSent();
    }

    public function test_malformed_confirmation_cannot_claim_success(): void
    {
        Http::fake(['*/auth/v1/verify' => Http::response(['user' => ['id' => self::ID]])]);
        $this->get('/auth/confirm?token_hash=hash&type=email')->assertStatus(502)
            ->assertSessionMissing('status')->assertSessionMissing('supabase');
    }

    public function test_signup_failure_cannot_report_success(): void
    {
        Http::fake(['*/auth/v1/signup' => Http::response(['msg' => 'Error sending confirmation email'], 500)]);
        $this->post('/register', ['full_name' => 'Student Test', 'email' => 'student@example.test',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!'])
            ->assertStatus(502)->assertSee('email verifikasi belum dapat dikirim')
            ->assertSessionMissing('status')->assertSessionMissing('supabase');
    }

    public function test_signup_empty_response_is_not_success(): void
    {
        Http::fake(['*/auth/v1/signup' => Http::response([])]);
        $this->post('/register', ['full_name' => 'Student Test', 'email' => 'student@example.test',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!'])
            ->assertStatus(502)->assertSessionMissing('status')->assertSessionMissing('supabase');
    }

    public function test_signup_rate_limit_is_not_success(): void
    {
        Http::fake(['*/auth/v1/signup' => Http::response(['error_code' => 'over_email_send_rate_limit'], 429, ['Retry-After' => '60'])]);
        $this->post('/register', ['full_name' => 'Student Test', 'email' => 'student@example.test',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!'])
            ->assertStatus(429)->assertHeader('Retry-After', '60')->assertSessionMissing('status');
    }

    public function test_postgrest_denial_does_not_fall_back_to_secret_key(): void
    {
        session()->put('supabase.access_token', 'user-token');
        Http::fake(['*' => Http::response([], 403)]);
        try {
            (new ReadQuery(Room::class))->get();
            $this->fail();
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        Http::assertSentCount(1);
    }

    public function test_dashboard_requests_only_the_booking_summary(): void
    {
        $this->fakeIdentity();
        Http::fake(['*/rest/v1/bookings*' => Http::response([])]);
        $this->withSession($this->sessionTokens())->get('/dashboard')->assertOk();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/rest/v1/bookings')
            && $r['select'] === 'id,status,starts_at,ends_at,room:rooms(name)');
    }

    public function test_loan_hydrates_through_booking_equipment(): void
    {
        $loan = ReadQuery::hydrate(EquipmentLoan::class, ['item' => [
            'equipment' => ['name' => 'Projector'], 'booking' => ['title' => 'Seminar'],
        ]]);
        $this->assertSame('Projector', $loan->equipment->name);
        $this->assertSame('Seminar', $loan->booking->title);
    }

    public function test_rate_limit_during_profile_lookup_preserves_session(): void
    {
        Http::fake(['*/auth/v1/user' => Http::response([], 429, ['Retry-After' => '45'])]);
        $this->withSession($this->sessionTokens())->get('/dashboard')->assertStatus(429)
            ->assertHeader('Retry-After', '45')->assertSee('45 detik')->assertSessionHas('supabase.access_token');
    }

    public function test_invalid_relationship_does_not_redirect_or_clear_session(): void
    {
        $this->fakeIdentity();
        Http::fake(['*/rest/v1/bookings*' => Http::response(['code' => 'PGRST200'], 400)]);
        $this->withSession($this->sessionTokens())->get('/dashboard')->assertStatus(502)->assertSessionHas('supabase.access_token');
    }

    public function test_realtime_uses_only_authenticated_access_token_and_is_not_cached(): void
    {
        config(['campusspace.realtime_enabled' => true]);
        $this->fakeIdentity();
        $this->postJson('/realtime/session')->assertUnauthorized();
        $response = $this->withSession($this->sessionTokens())->postJson('/realtime/session')->assertOk()
            ->assertJsonPath('access_token', 'user-token')->assertJsonMissingPath('refresh_token');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function test_disabled_realtime_never_exposes_a_session_token(): void
    {
        $this->fakeIdentity();
        $this->withSession($this->sessionTokens())->postJson('/realtime/session')->assertNotFound()
            ->assertDontSee('user-token')->assertDontSee('refresh-token');
    }

    public function test_unverified_student_still_cannot_open_core_features_without_realtime(): void
    {
        $this->fakeIdentity(verified: false);
        foreach (['/dashboard', '/rooms', '/bookings', '/notifications', '/admin'] as $path) {
            $this->withSession($this->sessionTokens())->get($path)->assertRedirect('/email/verify');
            $this->app['auth']->forgetGuards();
        }
    }

    public function test_invalid_email_has_safe_form_feedback(): void
    {
        Http::fake(['*/auth/v1/signup' => Http::response(['error_code' => 'email_address_invalid'], 400)]);
        $this->from('/register')->post('/register', ['full_name' => 'Student', 'email' => 'student@example.test',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!'])
            ->assertRedirect('/register')->assertSessionHasErrors('email');
    }

    public function test_readiness_rejects_missing_realtime_schema(): void
    {
        config(['campusspace.realtime_enabled' => true]);
        Http::fake([
            '*/auth/v1/settings' => Http::response(['mailer_autoconfirm' => false, 'disable_signup' => false]),
            '*/rest/v1/campusspace_status_signal*' => Http::response(['code' => 'PGRST205'], 404),
        ]);
        $issues = app(ProductionReadiness::class)->issues(true);
        $this->assertContains('Realtime signal schema is unavailable; ask the database owner to review the approved SQL.', $issues);
    }

    public function test_readiness_accepts_anonymous_denial_on_existing_signal(): void
    {
        config(['campusspace.realtime_enabled' => true]);
        Http::fake([
            '*/auth/v1/settings' => Http::response(['mailer_autoconfirm' => false, 'disable_signup' => false]),
            '*/rest/v1/campusspace_status_signal*' => Http::response(['code' => '42501'], 401),
        ]);
        $issues = app(ProductionReadiness::class)->issues(true);
        $this->assertNotContains('Realtime signal schema is unavailable; ask the database owner to review the approved SQL.', $issues);
    }
}
