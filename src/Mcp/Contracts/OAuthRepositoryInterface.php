<?php

declare(strict_types=1);

namespace App\Mcp\Contracts;

interface OAuthRepositoryInterface
{
    /** @param list<string> $redirectUris @return string client_id */
    public function registerClient(string $name, array $redirectUris): string;

    /** @return array{client_id:string,name:string,redirect_uris:list<string>}|null */
    public function findClient(string $clientId): ?array;

    public function issueCode(string $clientId, string $redirectUri, string $challenge, string $email): string;

    /**
     * Погашает код: второй раз тот же код не сработает, даже при двух
     * одновременных запросах.
     *
     * @return array{client_id:string,redirect_uri:string,code_challenge:string,user_email:string}|null
     */
    public function consumeCode(string $code): ?array;
}
