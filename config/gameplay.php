<?php

return [
    'auto_reconcile' => (bool) env('SPACETRADERS_AUTO_RECONCILE', true),
    'transport_presend' => (bool) env('SPACETRADERS_TRANSPORT_PRESEND', true),
    'locked_fleet_reuse_seconds' => 30,
    'gate_recon_enabled' => env('SPACETRADERS_GATE_RECON_ENABLED', false),
    'local_engine_enabled' => env('SPACETRADERS_LOCAL_ENGINE_ENABLED', false),
    'operator_id' => env('SPACETRADERS_OPERATOR_ID'),
    'local_host' => env('SPACETRADERS_LOCAL_HOST', 'spacetraders.test'),
    'php_binary' => env('SPACETRADERS_PHP_BINARY') ?: PHP_BINARY,
    'investigation_requests' => 40,
    'investigation_seconds' => 45,
    'scheduling_allowance_seconds' => 120,
    // How long the supervisor waits for owned children to exit after End before it faults and
    // force stop becomes available. It must exceed the supervisor's 150-second job watchdog.
    // The CLI End (and so a deploy) waits this long plus 30 seconds and succeeds only if shutdown
    // finishes within the allowance. Invalid or non-positive values use 180; the floor is 30.
    'engine_shutdown_seconds' => (int) env('SPACETRADERS_ENGINE_SHUTDOWN_SECONDS', 180),
    // Log SQLite write transactions and statements at or above this many seconds to engine.log (0 disables).
    'sqlite_lock_log_seconds' => (float) env('SPACETRADERS_SQLITE_LOCK_LOG_SECONDS', 2),
    // Let the campaign watchdog restart an engine that faulted only on SQLite heartbeat contention,
    // when no owned process survives and no action is sending, uncertain or awaiting review.
    'engine_contention_auto_restart' => (bool) env('SPACETRADERS_ENGINE_CONTENTION_AUTO_RESTART', true),
    'engine_contention_auto_restart_limit' => (int) env('SPACETRADERS_ENGINE_CONTENTION_AUTO_RESTART_LIMIT', 6),
    'fixture_path' => env('SPACETRADERS_FIXTURE_PATH'),
    'arms_every_pass' => (bool) env('SPACETRADERS_ARMS_EVERY_PASS', true),
    'arm_pass_seconds' => (int) env('SPACETRADERS_ARM_PASS_SECONDS', 20),
    'arm_pass_max_arms' => (int) env('SPACETRADERS_ARM_PASS_MAX_ARMS', 6),
    'arm_busy_revisit_seconds' => (int) env('SPACETRADERS_ARM_BUSY_REVISIT_SECONDS', 300),
    'pre_dispatch_seconds' => (int) env('SPACETRADERS_PRE_DISPATCH_SECONDS', 3),
    'enabled' => env('SPACETRADERS_AUTOMATION_ENABLED', false),
    'lock_path' => env('SPACETRADERS_LOCK_PATH', storage_path('framework/game-locks')),
    'request_budget_enabled' => ! env('SPACETRADERS_FIXTURE_PATH'),
    'request_budget_path' => (env('SPACETRADERS_REQUEST_BUDGET_PATH') ?: (env('SPACETRADERS_FIXTURE_PATH') ? dirname(env('SPACETRADERS_FIXTURE_PATH')).'/request-budget' : (PHP_OS_FAMILY === 'Windows'
        ? (getenv('LOCALAPPDATA') ?: sys_get_temp_dir()).'/SpaceTraders/request-budget'
        : (getenv('HOME') ?: sys_get_temp_dir()).'/Library/Application Support/SpaceTraders/request-budget'))),
    'max_pages' => 10,
    'max_observations' => 24,
    'manual_reserve_floor' => 2000,
    'preview_seconds' => 120,
    'snapshot_seconds' => 180,
    'fuel_quote_max_seconds' => 21600,
    'campaign_recovery_attempts' => 5,
    // An arm that positioned at its claimed source commits to that pair: it may buy against a buyer
    // quote up to this old (the sell floor stays the cost basis), and the commitment lasts at most
    // this many minutes after the ship arrives. Set the minutes to 0 to turn route commitment off.
    'campaign_commit_quote_max_age_seconds' => (int) env('SPACETRADERS_CAMPAIGN_COMMIT_QUOTE_MAX_AGE', 900),
    'campaign_commit_minutes' => (int) env('SPACETRADERS_CAMPAIGN_COMMIT_MINUTES', 10),
    'route_evidence' => env('SPACETRADERS_ROUTE_EVIDENCE', 'conservative'),
    'fuel_reserve_units' => 2,
    'opportunity_limit' => 120,
    'evidence_travel_limit' => 2000,
    'evidence_run_limit' => 500,
    'campaign_claims' => (bool) env('SPACETRADERS_CAMPAIGN_CLAIMS', true),
    // Request-budget optimization & multi-agent per-agent caps (empty = unlimited single-agent default).
    'inline_execute' => true,
    'reset_cache_seconds' => 60,
    'reset_cache_guard_minutes' => 10,
    'fleet_sync_interval_seconds' => 300,
    'agent_balance_fresh_seconds' => 60,
    'host_tier2_4_per_minute' => 96,
    'host_tier1_reserve_per_minute' => 18,
    'agent_tier1_reserve_per_hour' => 300,
    'request_budget_stage' => strtolower(trim((string) env('SPACETRADERS_REQUEST_BUDGET_STAGE', 'off'))),
    'agent_request_caps' => [],
];
