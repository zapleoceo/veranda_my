<?php

declare(strict_types=1);

namespace App\Services;

use App\Infrastructure\Database;

/**
 * Права сотрудника сайта. Правила — в effective(), больше нигде: сессия лишь
 * хранит результат для текущего запроса.
 */
class UserPermissionsService
{
    /** Значения для ключей, которых нет в сохранённом наборе. */
    private const DEFAULTS = [
        'dashboard'      => true,
        'rawdata'        => true,
        'kitchen_online' => true,
        'errors'         => false,
        'zapara'         => false,
        'admin'          => false,
        'roma'           => false,
        'banya'          => false,
        'employees'      => false,
        'schedule'       => false,
        'reservations'   => false,
        'vposter_button' => false,
        'exclude_toggle' => true,
        'telegram_ack'   => false,
        'payday'         => false,
        'bloggers'       => false,
        'cashflow'       => false,
        'neworder'       => false,
        // Явная галочка; в admin-bypass НЕ входит — админам не выдаётся автоматически.
        'aibot_finance'  => false,
        'aibot_office'   => false,
    ];

    private const ADMIN_IMPLIES = [
        'roma', 'banya', 'employees', 'schedule', 'errors', 'zapara', 'reservations',
        'dashboard', 'rawdata', 'kitchen_online', 'bloggers', 'cashflow', 'neworder',
    ];

    /** @param Database|\Closure(): Database $db closure — чтобы сбой соединения случался при чтении, а не при сборке */
    public function __construct(private readonly Database|\Closure $db) {}

    /**
     * Сохранённый набор → действующие права. Чистая функция.
     * Пустой или нечитаемый набор не даёт ни одного права.
     *
     * @return array<string, bool>
     */
    public static function effective(?string $permissionsJson): array
    {
        $saved = json_decode((string) $permissionsJson, true);
        if (!is_array($saved)) {
            return array_fill_keys(array_keys(self::DEFAULTS), false);
        }

        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $out[$key] = array_key_exists($key, $saved) ? (bool) $saved[$key] : $default;
        }
        if ($out['exclude_toggle']) {
            $out['telegram_ack'] = true;
        }
        if ($out['admin']) {
            foreach (self::ADMIN_IMPLIES as $key) {
                $out[$key] = true;
            }
        }

        return $out;
    }

    /**
     * Права действующего сотрудника; null — такого нет или он отключён.
     *
     * @return array<string, bool>|null
     * @throws \Throwable база недоступна — решает вызывающий, прав по умолчанию нет
     */
    public function resolve(string $email): ?array
    {
        if ($email === '') {
            return null;
        }
        $db  = $this->db instanceof \Closure ? ($this->db)() : $this->db;
        $row = $db->query(
            "SELECT is_active, permissions_json FROM {$db->t('users')} WHERE email = ? LIMIT 1",
            [$email]
        )->fetch();

        return is_array($row) && (int) ($row['is_active'] ?? 0) === 1
            ? self::effective(isset($row['permissions_json']) ? (string) $row['permissions_json'] : null)
            : null;
    }

    /**
     * Читает права в сессию: один лёгкий запрос по уникальному email.
     * Сотрудника нет или он отключён — вход снимается, false.
     * При сбое базы сессия не меняется, исключение уходит наверх.
     */
    public function loadIntoSession(string $email): bool
    {
        $permissions = $this->resolve($email);
        if ($permissions === null) {
            // Кабинет блогера живёт в той же сессии под своими ключами — их не трогаем.
            unset($_SESSION['user_email'], $_SESSION['user_name'], $_SESSION['user_avatar'], $_SESSION['user_permissions']);
            return false;
        }
        $_SESSION['user_permissions'] = $permissions;
        return true;
    }
}
