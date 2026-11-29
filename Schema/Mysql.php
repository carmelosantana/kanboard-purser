<?php

namespace Kanboard\Plugin\Purser\Schema;

const VERSION = 1;

function version_1($pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS purser_rates (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        vendor VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        model VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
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
        created_at BIGINT NOT NULL,
        UNIQUE INDEX purser_rates_version_idx (vendor, model, effective_from)
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS purser_calls (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        created_at BIGINT NOT NULL,
        source VARCHAR(32) NOT NULL DEFAULT \'kanboard\',
        vendor VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        provider VARCHAR(32) NOT NULL,
        profile_id VARCHAR(64) NULL,
        requested_model VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        model VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
        operation VARCHAR(32) NOT NULL,
        plugin VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        feature VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
        user_id INT NULL,
        project_id INT NULL,
        task_id INT NULL,
        run_id INT NULL,
        request_id VARCHAR(255) NULL,
        response_id VARCHAR(255) NULL,
        duration_ms INT NULL,
        outcome VARCHAR(16) NOT NULL,
        usage_complete TINYINT NOT NULL,
        input INT NULL,
        cache_read INT NULL,
        cache_write INT NULL,
        output INT NULL,
        reasoning INT NULL,
        rate_id INT NULL,
        rate_match VARCHAR(16) NULL,
        value_micro_usd BIGINT NULL,
        priced VARCHAR(16) NOT NULL,
        INDEX purser_calls_created_idx (created_at),
        INDEX purser_calls_vendor_model_idx (vendor, model),
        INDEX purser_calls_priced_idx (priced),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS purser_context (
        call_id INT NOT NULL,
        category VARCHAR(32) NOT NULL,
        est_tokens INT NOT NULL,
        PRIMARY KEY (call_id, category),
        FOREIGN KEY (call_id) REFERENCES purser_calls(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS purser_budgets (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        scope VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
        monthly_limit_micro_usd BIGINT NOT NULL,
        warn_pct_1 INT NOT NULL DEFAULT 80,
        warn_pct_2 INT NOT NULL DEFAULT 95,
        UNIQUE INDEX purser_budgets_scope_idx (scope)
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}
