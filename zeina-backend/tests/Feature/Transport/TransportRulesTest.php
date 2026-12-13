<?php

namespace Tests\Feature\Transport;

use App\Models\DeparturePoint;
use App\Models\TransportLeg;
use App\Models\TransportPlan;
use App\Models\TransportTripStop;
use App\Models\Worker;
use App\Service\Transport\GoogleRoutesTravelTimeEstimator;
use App\Service\Transport\HaversineTravelTimeEstimator;
use App\Service\Transport\TransportPlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsTransportScenarios;
use Tests\TestCase;

class TransportRulesTest extends TestCase
{
    use BuildsTransportScenarios;
    use RefreshDatabase;

    private const DATE = '2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-25 20:00:00'));
        $this->createDepot();
    }

    private function worker(string $gender, ?int $pointId = null): Worker
    {
        return Worker::factory()->create(['status' => 'active', 'gender' => $gender, 'departure_point_id' => $pointId]);
    }

    private function plan(): TransportPlan
    {
        return app(TransportPlanService::class)->planDate(self::DATE);
    }

    public function test_men_and_women_are_never_on_the_bus_at_the_same_time(): void
    {
        $this->createBus();
        $address = $this->createAddress(2);
        $woman = $this->worker('female');
        $man = $this->worker('male');
        $this->createBooking(self::DATE, '09:00', '12:00', $address, [$woman]);
        $this->createBooking(self::DATE, '09:00', '12:00', $address, [$man]);

        $plan = $this->plan();

        $this->assertSame(0, $plan->stats['legs_unserved']);
        foreach (['outbound', 'return'] as $type) {
            $hers = TransportLeg::where('worker_id', $woman->id)->where('type', $type)->firstOrFail();
            $his = TransportLeg::where('worker_id', $man->id)->where('type', $type)->firstOrFail();

            $separate = $this->minutes($hers->planned_dropoff_time) <= $this->minutes($his->planned_pickup_time)
                || $this->minutes($his->planned_dropoff_time) <= $this->minutes($hers->planned_pickup_time);
            $this->assertTrue($separate, "The {$type} rides of a man and a woman overlap.");
        }
        $this->assertPlanIsDrivable();
    }

    public function test_a_worker_rejected_only_because_of_gender_separation_reports_gender_separation(): void
    {
        $bus = $this->createBus(12);
        $address = $this->createAddress(18);
        $woman = $this->worker('female');
        $man = $this->worker('male');
        $this->createBooking(self::DATE, '09:00', '12:00', $address, [$woman]);
        $this->createBooking(self::DATE, '09:00', '12:00', $address, [$man]);

        $this->plan();

        $manOutbound = TransportLeg::where('worker_id', $man->id)->where('type', 'outbound')->firstOrFail();
        $this->assertSame('unserved', $manOutbound->status);
        $this->assertSame('gender_separation', $manOutbound->unserved_reason);

        $preview = app(TransportPlanService::class)->previewManualChange(self::DATE, [$manOutbound->leg_key], 'vehicle', $bus->id, 0);
        $this->assertFalse($preview['ok']);
        $this->assertSame('gender_separation', $preview['reason']);
    }

    public function test_with_separation_switched_off_they_share_the_ride(): void
    {
        config(['transport.separate_genders' => false]);
        $this->createBus();
        $address = $this->createAddress(2);
        $this->createBooking(self::DATE, '09:00', '12:00', $address, [$this->worker('female')]);
        $this->createBooking(self::DATE, '09:00', '12:00', $address, [$this->worker('male')]);

        $this->plan();

        $this->assertSame(1, TransportLeg::where('type', 'outbound')->distinct()->count('transport_trip_id'));
    }

    public function test_a_team_boards_at_one_point_and_rides_in_one_bus(): void
    {
        $this->createBus(3);
        $this->createBus(3);
        $point = DeparturePoint::create(['name' => 'تجمع', 'address' => 'تجمع', 'latitude' => self::DEPOT_LAT + 2 / 111, 'longitude' => self::DEPOT_LNG]);
        // Two members belong to the gathering point, one was left on the depot by mistake.
        $team = [$this->worker('male', $point->id), $this->worker('male', $point->id), $this->worker('male')];
        $booking = $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress(5), $team, team: true);
        // A second, ordinary booking competes for the seats.
        $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress(-5), [$this->worker('male'), $this->worker('male')]);

        $plan = $this->plan();

        $this->assertSame(0, $plan->stats['legs_unserved']);
        $teamIds = array_map(fn (Worker $w): int => $w->id, $team);
        foreach (['outbound', 'return'] as $type) {
            $legs = TransportLeg::whereIn('worker_id', $teamIds)->where('type', $type)->get();
            $this->assertCount(3, $legs);
            $this->assertSame(1, $legs->pluck('vehicle_id')->unique()->count(), "The team was split over buses on the {$type} trip.");
            $this->assertSame(1, $legs->pluck('pickup_stop_id')->unique()->count());
            $this->assertSame(1, $legs->pluck('dropoff_stop_id')->unique()->count());
        }

        // The whole team uses the point most members belong to, and the odd one out is reported.
        $boardedAt = TransportTripStop::find(TransportLeg::whereIn('worker_id', $teamIds)->where('type', 'outbound')->value('pickup_stop_id'));
        $this->assertSame($point->id, $boardedAt->departure_point_id);
        $issue = collect($plan->issues)->firstWhere('code', 'team_mixed_points');
        $this->assertSame($booking->id, $issue['booking_id']);
    }

    public function test_workers_of_an_ordinary_booking_share_a_bus_when_they_can(): void
    {
        $this->createBus(6);
        $this->createBus(6);
        $point = DeparturePoint::create(['name' => 'تجمع', 'address' => 'تجمع', 'latitude' => self::DEPOT_LAT - 3 / 111, 'longitude' => self::DEPOT_LNG]);
        // Two bookings to two districts, each with one worker from the depot and one from the point.
        foreach ([[5, 0], [0, 5]] as [$north, $east]) {
            $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress($north, $east), [$this->worker('male'), $this->worker('male', $point->id)]);
        }

        $plan = $this->plan();

        $this->assertSame(0, $plan->stats['legs_unserved']);
        foreach (TransportLeg::where('type', 'outbound')->get()->groupBy('to_booking_id') as $legs) {
            $this->assertSame(1, $legs->pluck('vehicle_id')->unique()->count(), 'The two workers of a booking should ride together.');
            $this->assertSame(1, $legs->pluck('dropoff_stop_id')->unique()->count());
        }
    }

    public function test_a_team_that_fits_no_bus_is_left_whole_for_a_manual_decision(): void
    {
        $this->createBus(3);
        $this->createBus(3);
        $team = [$this->worker('male'), $this->worker('male'), $this->worker('male'), $this->worker('male')];
        $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress(5), $team, team: true);

        $plan = $this->plan();

        // Four people, two buses of three: an ordinary booking would be split 3 + 1, a team is not.
        $this->assertSame(8, $plan->stats['legs_unserved']);
        $this->assertSame(0, TransportLeg::where('status', 'planned')->count());
    }

    public function test_the_same_four_workers_are_split_when_they_are_not_a_team(): void
    {
        $this->createBus(3);
        $this->createBus(3);
        $workers = [$this->worker('male'), $this->worker('male'), $this->worker('male'), $this->worker('male')];
        $this->createBooking(self::DATE, '09:00', '12:00', $this->createAddress(5), $workers);

        $plan = $this->plan();

        $this->assertSame(0, $plan->stats['legs_unserved']);
        $this->assertSame(2, TransportLeg::where('type', 'outbound')->distinct()->count('vehicle_id'));
    }

    public function test_a_new_booking_is_refused_only_when_no_bus_can_serve_it(): void
    {
        $service = app(TransportPlanService::class);
        $east = $this->createAddress(0, 8);
        $west = $this->createAddress(0, -8);
        $newWorker = [$this->worker('female')];

        // Transport not set up yet: bookings are never blocked.
        $this->assertTrue($service->canTransport(self::DATE, '08:00:00', '10:00:00', $west, $newWorker));

        $this->createBus();
        $this->createBooking(self::DATE, '08:00', '10:00', $east, [$this->worker('female')]);
        $service->planDate(self::DATE);
        $legsBefore = TransportLeg::count();

        // The only bus is at the other end of the city at 08:00...
        $this->assertFalse($service->canTransport(self::DATE, '08:00:00', '10:00:00', $west, $newWorker));
        // ...but it can do a later booking, or the same address at the same time.
        $this->assertTrue($service->canTransport(self::DATE, '11:30:00', '13:30:00', $west, $newWorker));
        $this->assertTrue($service->canTransport(self::DATE, '08:00:00', '10:00:00', $east, $newWorker));
        // A second bus makes the first request possible.
        $this->createBus();
        $this->assertTrue($service->canTransport(self::DATE, '08:00:00', '10:00:00', $west, $newWorker));

        // Asking never changes the stored plan.
        $this->assertSame($legsBefore, TransportLeg::count());
    }

    public function test_google_travel_times_are_fetched_once_as_a_matrix_and_then_cached(): void
    {
        config(['transport.google_maps_server_key' => 'test-key', 'transport.travel_time_factor' => 1.0]);
        Http::fake([
            'routes.googleapis.com/*' => Http::response([
                // Google omits zero values: no originIndex here means origin 0.
                ['destinationIndex' => 1, 'duration' => '1260s', 'condition' => 'ROUTE_EXISTS'],
                ['destinationIndex' => 2, 'duration' => '601s', 'condition' => 'ROUTE_EXISTS'],
                ['originIndex' => 1, 'duration' => '1500s', 'condition' => 'ROUTE_EXISTS'],
                ['originIndex' => 1, 'destinationIndex' => 2, 'condition' => 'ROUTE_NOT_FOUND'],
                ['originIndex' => 2, 'duration' => '660s', 'condition' => 'ROUTE_EXISTS'],
                ['originIndex' => 2, 'destinationIndex' => 1, 'duration' => '900s', 'condition' => 'ROUTE_EXISTS'],
            ]),
        ]);
        $google = app(GoogleRoutesTravelTimeEstimator::class);
        $a = [30.0444, 31.2357];
        $b = [30.1000, 31.3000];
        $c = [30.0600, 31.2500];

        $google->prepare([$a, $b, $c]);

        $this->assertSame(21, $google->minutesBetween(...$a, ...$b));
        $this->assertSame(25, $google->minutesBetween(...$b, ...$a), 'Each direction has its own time.');
        $this->assertSame(11, $google->minutesBetween(...$a, ...$c), '601 seconds round up to 11 minutes.');
        $this->assertSame(0, $google->minutesBetween(...$a, ...$a));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-Goog-Api-Key', 'test-key')
            && count($request['origins']) === 3
            && $request['travelMode'] === 'DRIVE');

        // A new instance (the next request) reads the cache instead of paying again.
        $next = new GoogleRoutesTravelTimeEstimator(new HaversineTravelTimeEstimator);
        $this->assertSame(21, $next->minutesBetween(...$a, ...$b));
        Http::assertSentCount(1);
    }

    public function test_when_google_fails_the_estimate_is_used_and_planning_continues(): void
    {
        config(['transport.google_maps_server_key' => 'test-key']);
        Http::fake(['routes.googleapis.com/*' => Http::response(['error' => ['message' => 'denied']], 403)]);
        $google = app(GoogleRoutesTravelTimeEstimator::class);
        $estimate = new HaversineTravelTimeEstimator;

        $this->assertSame(
            $estimate->minutesBetween(30.0444, 31.2357, 30.1, 31.3),
            $google->minutesBetween(30.0444, 31.2357, 30.1, 31.3),
        );
    }
}
