<?php

declare(strict_types=1);

namespace App\Mcp\Contracts;

/** Личные токены. Сам токен не хранится, только его SHA-256. */
interface TokenRepositoryInterface
{
    /**
     * Создаёт токен действующему сотруднику и возвращает его открытый вид —
     * единственный раз. Null — сотрудника нет, он отключён или это уже другая
     * запись с тем же email ($userId из кода входа не совпал).
     */
    public function issue(string $email, string $name, ?int $userId = null): ?string;

    /**
     * Действующий токен действующего сотрудника вместе с его правами — одним
     * чтением: между двумя запросами запись могли удалить и завести заново.
     *
     * @return array{id:int,user_email:string,permissions_json:?string}|null
     */
    public function find(string $token): ?array;

    /** Отметка «последнее использование», не чаще раза в минуту. */
    public function touch(int $id): void;

    /** @return list<array{id:int,user_email:string,name:string,created_at:string,last_used_at:?string}> действующие токены */
    public function listActive(?string $email = null): array;

    /** Отзыв; с $email — только собственный токен. False — такого действующего нет. */
    public function revoke(int $id, string $by, ?string $email = null): bool;

    public function revokeAll(string $email, string $by): void;

    /** Явное разрешение записи для своего подключения, не для чужого токена. */
    public function setWrite(int $id, string $email, bool $enabled): bool;
}
