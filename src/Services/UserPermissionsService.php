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
    /** Права сайта. aibot_* — явные галочки: admin их не включает. */
    private const KEYS = [
        'dashboard', 'rawdata', 'kitchen_online', 'errors', 'zapara', 'admin', 'roma', 'banya', 'employees',
        'schedule', 'reservations', 'vposter_button', 'exclude_toggle', 'telegram_ack', 'payday', 'bloggers',
        'cashflow', 'neworder', 'stoplist', 'aibot_finance', 'aibot_office', 'telegram_supply',
    ];

    private const ADMIN_IMPLIES = [
        'roma', 'banya', 'employees', 'schedule', 'errors', 'zapara', 'reservations',
        'dashboard', 'rawdata', 'kitchen_online', 'bloggers', 'cashflow', 'neworder',
    ];

    /** @param Database|\Closure(): Database $db closure — чтобы сбой соединения случался при чтении, а не при сборке */
    public function __construct(private readonly Database|\Closure $db) {}

    /**
     * Сохранённый набор → действующие права. Чистая функция.
     *
     * Право даёт только явное 1, true или "1". Пустой или нечитаемый набор,
     * отсутствующий ключ и значение любого другого вида права не дают.
     *
     * @return array<string, bool>
     */
    public static function effective(?string $permissionsJson): array
    {
        $saved = json_decode((string) $permissionsJson, true);
        $saved = is_array($saved) ? $saved : [];

        $out = [];
        foreach (self::KEYS as $key) {
            $out[$key] = in_array($saved[$key] ?? null, [1, true, '1'], true);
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
