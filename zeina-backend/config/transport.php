<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Automatic Transport Planner
    |--------------------------------------------------------------------------
    |
    | Rules used when the system turns the day's bookings into bus trips.
    | Every value is in minutes unless stated otherwise.
    |
    */

    // Departure point used as the company depot. Falls back to the first departure point.
    'depot_departure_point_id' => env('TRANSPORT_DEPOT_DEPARTURE_POINT_ID'),

    // Seats used when a vehicle has no capacity of its own.
    'default_vehicle_capacity' => (int) env('TRANSPORT_DEFAULT_VEHICLE_CAPACITY', 12),

    // A worker must be dropped at the customer at least this long before the booking starts...
    'arrival_buffer_minutes' => (int) env('TRANSPORT_ARRIVAL_BUFFER_MINUTES', 10),

    // ...but no earlier than this before the latest allowed arrival.
    'max_early_arrival_minutes' => (int) env('TRANSPORT_MAX_EARLY_ARRIVAL_MINUTES', 30),

    // Preferred and maximum time a worker waits at the customer after the booking ends.
    'target_wait_minutes' => (int) env('TRANSPORT_TARGET_WAIT_MINUTES', 15),
    'max_wait_minutes' => (int) env('TRANSPORT_MAX_WAIT_MINUTES', 30),

    // Longest time a worker may stay on the bus for one leg (long direct drives are allowed twice their length).
    'max_ride_minutes' => (int) env('TRANSPORT_MAX_RIDE_MINUTES', 75),

    // Two bookings of one worker closer than this are linked with a direct customer-to-customer transfer.
    'direct_transfer_max_gap_minutes' => (int) env('TRANSPORT_DIRECT_TRANSFER_MAX_GAP_MINUTES', 90),

    // Gap required between two bookings of one worker when an address has no coordinates.
    // With coordinates the gap is the real drive + stop time + arrival buffer.
    'unknown_location_gap_minutes' => (int) env('TRANSPORT_UNKNOWN_LOCATION_GAP_MINUTES', 60),

    // Services marked "flexible arrival": when no bus can make the booked time, the start may move later
    // inside the customer's shift, by one shift step per round, up to the maximum.
    'flexible_arrival_max_minutes' => (int) env('TRANSPORT_FLEXIBLE_ARRIVAL_MAX_MINUTES', 120),
    'flexible_arrival_shift_minutes' => (int) env('TRANSPORT_FLEXIBLE_ARRIVAL_SHIFT_MINUTES', 30),
    'flexible_arrival_rounds' => (int) env('TRANSPORT_FLEXIBLE_ARRIVAL_ROUNDS', 4),

    // Time spent at every stop for boarding and alighting.
    'stop_service_minutes' => (int) env('TRANSPORT_STOP_SERVICE_MINUTES', 3),

    // A bus run should carry at least this many passengers. It is a preference, never a reason to leave
    // somebody without a bus: each missing passenger costs the plan this many minutes, so workers are
    // spread evenly (7 + 8 rather than 12 + 3) and lonely runs are merged when the waiting limit allows.
    'min_passengers' => (int) env('TRANSPORT_MIN_PASSENGERS', 4),
    'low_occupancy_penalty_minutes' => (int) env('TRANSPORT_LOW_OCCUPANCY_PENALTY_MINUTES', 10),

    // Legs that start within this window are published and keep their place in the plan.
    'freeze_minutes' => (int) env('TRANSPORT_FREEZE_MINUTES', 90),

    // Once a day is locked (lock time of the day before, set in the portal) nobody changes bus any more,
    // and a published time may slip by no more than this to make room for a late booking.
    'locked_plan_tolerance_minutes' => (int) env('TRANSPORT_LOCKED_PLAN_TOLERANCE_MINUTES', 5),

    // A new stop can never be scheduled sooner than this from now (time to notify the driver).
    'min_notice_minutes' => (int) env('TRANSPORT_MIN_NOTICE_MINUTES', 45),

    // Travel time estimate: straight-line distance x road factor at the average speed.
    'average_speed_kmh' => (float) env('TRANSPORT_AVERAGE_SPEED_KMH', 22),
    'road_distance_factor' => (float) env('TRANSPORT_ROAD_DISTANCE_FACTOR', 1.4),

    // Men and women never ride at the same time: a bus must be empty of one before the other boards.
    'separate_genders' => (bool) env('TRANSPORT_SEPARATE_GENDERS', true),

    // Off: every booking is accepted, and whatever the buses cannot take shows up in the plan's alerts
    // to be arranged by hand. On: customers cannot book a time that no bus can serve.
    'require_transport_for_booking' => (bool) env('TRANSPORT_REQUIRE_TRANSPORT_FOR_BOOKING', false),

    // Travel times: "google" (Routes API, needs GOOGLE_MAPS_SERVER_KEY) or "estimate" (straight line).
    'travel_provider' => env('TRANSPORT_TRAVEL_PROVIDER', 'estimate'),
    'google_maps_server_key' => env('GOOGLE_MAPS_SERVER_KEY'),
    // Multiplies provider times, to leave room for rush-hour traffic.
    'travel_time_factor' => (float) env('TRANSPORT_TRAVEL_TIME_FACTOR', 1.0),
    'travel_cache_days' => (int) env('TRANSPORT_TRAVEL_CACHE_DAYS', 30),

    // Improvement rounds after the first plan is built. More rounds find better plans and take longer.
    'improvement_iterations' => (int) env('TRANSPORT_IMPROVEMENT_ITERATIONS', 200),

    // Seconds to wait after a booking change before replanning, so bursts of edits plan once.
    'replan_delay_seconds' => (int) env('TRANSPORT_REPLAN_DELAY_SECONDS', 20),
];
