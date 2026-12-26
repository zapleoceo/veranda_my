<?php

declare(strict_types=1);

namespace App\Mcp\Repositories;

use App\Delivery\Repositories\SchemaOnce;
use App\Infrastructure\Database;

/** Таблицы MCP. Только новые таблицы: существующие не меняются. */
final class Schema
{
    public static function ensure(Database $db): void
    {
        SchemaOnce::ensure($db->t('mcp_tokens'), __FILE__, static function () use ($db): void {
            $db->query("CREATE TABLE IF NOT EXISTS {$db->t('mcp_tokens')} (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                token_hash CHAR(64) NOT NULL UNIQUE,
                user_id INT NOT NULL,
                user_email VARCHAR(190) NOT NULL,
                name VARCHAR(100) NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_used_at DATETIME NULL,
                revoked_at DATETIME NULL,
                revoked_by VARCHAR(190) NULL,
                KEY idx_mcp_tokens_user (user_email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->query("CREATE TABLE IF NOT EXISTS {$db->t('mcp_calls')} (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                user_email VARCHAR(190) NOT NULL,
                token_id BIGINT UNSIGNED NOT NULL,
                tool VARCHAR(100) NOT NULL,
                arguments_json TEXT NOT NULL,
                ok TINYINT(1) NOT NULL,
                duration_ms INT UNSIGNED NOT NULL,
                KEY idx_mcp_calls_created (created_at),
                KEY idx_mcp_calls_user (user_email, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->query("CREATE TABLE IF NOT EXISTS {$db->t('mcp_write_grants')} (
                token_id BIGINT UNSIGNED PRIMARY KEY,
                granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->query("CREATE TABLE IF NOT EXISTS {$db->t('mcp_order_requests')} (
                user_id INT NOT NULL,
                request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                fingerprint CHAR(64) NOT NULL,
                result_json TEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, request_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->query("CREATE TABLE IF NOT EXISTS {$db->t('mcp_order_reservations')} (
                user_id INT NOT NULL,
                request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                guest_order_id BIGINT UNSIGNED NOT NULL UNIQUE,
                PRIMARY KEY (user_id, request_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->query("CREATE TABLE IF NOT EXISTS {$db->t('mcp_guest_lookup_windows')} (
                user_id INT NOT NULL,
                window_kind VARCHAR(10) NOT NULL,
                window_start BIGINT UNSIGNED NOT NULL,
                calls INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, window_kind, window_start),
                KEY idx_mcp_lookup_start (window_start)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $db->query("CREATE TABLE IF NOT EXISTS {$db->t('mcp_oauth_codes')} (
                code_hash CHAR(64) PRIMARY KEY,
                client_hash CHAR(64) NOT NULL,
                redirect_uri TEXT NOT NULL,
                code_challenge VARCHAR(128) NOT NULL,
                user_id INT NOT NULL,
                user_email VARCHAR(190) NOT NULL,
                expires_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        });
    }
}
