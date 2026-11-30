<?php

namespace App\Providers;

use App\Models\Booking;
use App\Models\BookingAssignment;
use App\Models\BookingVisit;
use App\Observers\TransportPlanningObserver;
use App\Service\Transport\GoogleRoutesTravelTimeEstimator;
use App\Service\Transport\HaversineTravelTimeEstimator;
use App\Service\Transport\RoutePlanner;
use App\Service\Transport\TravelTimeEstimator;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TravelTimeEstimator::class, function ($app) {
            $useGoogle = config('transport.travel_provider') === 'google' && config('transport.google_maps_server_key');

            return $app->make($useGoogle ? GoogleRoutesTravelTimeEstimator::class : HaversineTravelTimeEstimator::class);
        });
        $this->app->singleton(RoutePlanner::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Booking::observe(TransportPlanningObserver::class);
        BookingAssignment::observe(TransportPlanningObserver::class);
        BookingVisit::observe(TransportPlanningObserver::class);
    }
}
