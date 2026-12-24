<?php

declare(strict_types=1);

namespace App\Mcp\Contracts;

/** Одноразовые коды входа. Сам код не хранится, только его SHA-256. */
interface OAuthRepositoryInterface
{
    /** Null — такого действующего сотрудника уже нет. */
    public function issueCode(string $clientId, string $redirectUri, string $challenge, string $email): ?string;

    /**
     * Погашает код: второй раз тот же код не сработает, даже при двух
     * одновременных запросах.
     *
     * @return array{client_hash:string,redirect_uri:string,code_challenge:string,user_id:int,user_email:string}|null
     */
    public function consumeCode(string $code): ?array;
}
