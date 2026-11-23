<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventDate;
use App\Models\EventLocationArea;
use App\Models\EventSafetyCheck;
use App\Models\Team;
use App\Models\User;
use App\Services\MissedCheckinSmsService;
use App\Services\TwilioSmsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class SafetyCheckApiTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private Event $event;

    private int $teamId;

    private User $angler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->event = Event::create([
            'name' => 'Safety Check Test',
            'has_im_safe' => true,
            'has_grid_map' => false,
        ]);

        $team = Team::create(['name' => 'Test Team']);
        $this->teamId = DB::table('event_teams')->insertGetId([
            'event_id' => $this->event->id,
            'team_id' => $team->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->angler = User::factory()->create();
    }

    public function test_standalone_safety_check_does_not_require_location_without_uploaded_grid_map(): void
    {
        $response = $this->actingAs($this->user)->postJson('http://localhost/api/events/submit/safety-check', [
            'event_id' => $this->event->id,
            'team_id' => $this->teamId,
            'angler_id' => $this->angler->id,
            'latitude' => -33.8688,
            'longitude' => 151.2093,
            'time_stamp' => now()->toDateTimeString(),
        ]);

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('event_safety_checks', [
            'event_id' => $this->event->id,
            'location_code' => null,
            'event_location_area_id' => null,
        ]);
    }

    public function test_standalone_safety_check_requires_location_when_safety_and_grid_map_are_enabled(): void
    {
        $this->enableUploadedGridMap();
        $safetyCheckCount = EventSafetyCheck::count();

        $response = $this->actingAs($this->user)->postJson('http://localhost/api/events/submit/safety-check', [
            'event_id' => $this->event->id,
            'team_id' => $this->teamId,
            'angler_id' => $this->angler->id,
            'latitude' => -33.8688,
            'longitude' => 151.2093,
            'time_stamp' => now()->toDateTimeString(),
        ]);

        $response->assertOk()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'The location code field is required.');
        $this->assertSame($safetyCheckCount, EventSafetyCheck::count());

        $bulkResponse = $this->actingAs($this->user)->postJson(
            "http://localhost/api/events/submit/bag/{$this->event->id}",
            ['safety_checks' => [[
                'team_id' => $this->teamId,
                'angler_id' => $this->angler->id,
                'latitude' => -33.8688,
                'longitude' => 151.2093,
                'time_stamp' => now()->toDateTimeString(),
            ]]]
        );

        $bulkResponse->assertOk()->assertJsonPath('success', false);
        $this->assertSame($safetyCheckCount, EventSafetyCheck::count());
    }

    public function test_bulk_safety_check_does_not_require_location_without_uploaded_grid_map(): void
    {
        $response = $this->actingAs($this->user)->postJson(
            "http://localhost/api/events/submit/bag/{$this->event->id}",
            ['safety_checks' => [[
                'team_id' => $this->teamId,
                'angler_id' => $this->angler->id,
                'latitude' => -33.8688,
                'longitude' => 151.2093,
                'time_stamp' => now()->toDateTimeString(),
            ]]]
        );

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('event_safety_checks', [
            'event_id' => $this->event->id,
            'location_code' => null,
            'event_location_area_id' => null,
        ]);
    }

    public function test_grid_map_alone_does_not_require_location_when_safety_feature_is_disabled(): void
    {
        $this->enableUploadedGridMap();
        $this->event->update(['has_im_safe' => false]);

        $response = $this->actingAs($this->user)->postJson('http://localhost/api/events/submit/safety-check', [
            'event_id' => $this->event->id,
            'team_id' => $this->teamId,
            'angler_id' => $this->angler->id,
            'latitude' => -33.8688,
            'longitude' => 151.2093,
            'time_stamp' => now()->toDateTimeString(),
        ]);

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('event_safety_checks', [
            'event_id' => $this->event->id,
            'location_code' => null,
            'event_location_area_id' => null,
        ]);
    }

    public function test_locationless_safety_check_counts_as_safe_for_missed_checkin_sms(): void
    {
        $eventDate = EventDate::create([
            'event_id' => $this->event->id,
            'date' => now()->toDateString(),
            'start_time' => now()->format('H:i:s'),
            'end_time' => now()->addHour()->format('H:i:s'),
            'im_safe_interval' => 30,
        ]);
        DB::table('event_team_user')->insert([
            'event_id' => $this->event->id,
            'team_id' => $this->teamId,
            'user_id' => $this->angler->id,
            'share_contact_data' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        EventSafetyCheck::create([
            'event_id' => $this->event->id,
            'team_id' => $this->teamId,
            'angler_id' => $this->angler->id,
            'event_location_area_id' => null,
            'location_code' => null,
            'latitude' => -33.8688,
            'longitude' => 151.2093,
            'time_stamp' => now(),
        ]);
        DB::table('event_contacts')->insert([
            'event_id' => $this->event->id,
            'name' => 'Safety Contact',
            'phone' => '0412345678',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sms = Mockery::mock(TwilioSmsService::class);
        $sms->shouldNotReceive('send');
        $this->app->instance(TwilioSmsService::class, $sms);

        $this->app->make(MissedCheckinSmsService::class)->processInterval($eventDate, 1);
    }

    private function enableUploadedGridMap(): void
    {
        $this->event->update(['has_grid_map' => true]);
        EventLocationArea::create([
            'event_id' => $this->event->id,
            'location_reference' => 'GRID-A1',
            'top_left_lat' => -33.8,
            'top_left_lng' => 151.2,
            'top_right_lat' => -33.8,
            'top_right_lng' => 151.3,
            'bottom_right_lat' => -33.9,
            'bottom_right_lng' => 151.3,
            'bottom_left_lat' => -33.9,
            'bottom_left_lng' => 151.2,
        ]);
    }
}
