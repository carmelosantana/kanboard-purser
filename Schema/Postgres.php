<?php

namespace Kanboard\Plugin\Purser\Schema;

const VERSION = 1;

function version_1($pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS purser_rates (
        id SERIAL PRIMARY KEY,
        vendor VARCHAR(191) NOT NULL,
        model VARCHAR(191) NOT NULL,
        input VARCHAR(32) NOT NULL,
        cache_read VARCHAR(32) NOT NULL,
        cache_write VARCHAR(32) NOT NULL,
        output VARCHAR(32) NOT NULL,
        threshold_tokens BIGINT NULL,
        input_above VARCHAR(32) NULL,
        output_above VARCHAR(32) NULL,
        cache_read_above VARCHAR(32) NULL,
        effective_from BIGINT NOT NULL,
        source_url VARCHAR(512) NOT NULL,
        verified_at BIGINT NULL,
        created_at BIGINT NOT NULL
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS purser_rates_version_idx ON purser_rates(vendor, model, effective_from)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS purser_calls (
        id SERIAL PRIMARY KEY,
        created_at BIGINT NOT NULL,
        source VARCHAR(32) NOT NULL DEFAULT \'kanboard\',
        vendor VARCHAR(191) NOT NULL,
        provider VARCHAR(32) NOT NULL,
        profile_id VARCHAR(64) NULL,
        requested_model VARCHAR(191) NOT NULL,
        model VARCHAR(191) NULL,
        operation VARCHAR(32) NOT NULL,
        plugin VARCHAR(64) NOT NULL,
        feature VARCHAR(64) NULL,
        user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
        project_id INTEGER NULL,
        task_id INTEGER NULL,
        run_id INTEGER NULL,
        request_id VARCHAR(255) NULL,
        response_id VARCHAR(255) NULL,
        duration_ms INTEGER NULL,
        outcome VARCHAR(16) NOT NULL,
        usage_complete SMALLINT NOT NULL,
        input INTEGER NULL,
        cache_read INTEGER NULL,
        cache_write INTEGER NULL,
        output INTEGER NULL,
        reasoning INTEGER NULL,
        rate_id INTEGER NULL,
        rate_match VARCHAR(16) NULL,
        value_micro_usd BIGINT NULL,
        priced VARCHAR(16) NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS purser_calls_created_idx ON purser_calls(created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS purser_calls_vendor_model_idx ON purser_calls(vendor, model)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS purser_calls_priced_idx ON purser_calls(priced)');

    $pdo->exec('CREATE TABLE IF NOT EXISTS purser_context (
        call_id INTEGER NOT NULL REFERENCES purser_calls(id) ON DELETE CASCADE,
        category VARCHAR(32) NOT NULL,
        est_tokens INTEGER NOT NULL,
        PRIMARY KEY (call_id, category)
    )');

    $pdo->exec('CREATE TABLE IF NOT EXISTS purser_budgets (
        id SERIAL PRIMARY KEY,
        scope VARCHAR(191) NOT NULL,
        monthly_limit_micro_usd BIGINT NOT NULL,
        warn_pct_1 INTEGER NOT NULL DEFAULT 80,
        warn_pct_2 INTEGER NOT NULL DEFAULT 95
    )');
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS purser_budgets_scope_idx ON purser_budgets(scope)');
}
