<?php

declare(strict_types=1);

namespace App\Mcp\Services;

/**
 * client_id — это сами данные программы (имя и адреса возврата), а не ключ к
 * строке в базе. Регистрация открыта всем и ничего не записывает, поэтому
 * заполнить ею базу нельзя. Подпись не нужна: зарегистрировать те же данные
 * может кто угодно, а решают список адресов RedirectUris и согласие сотрудника.
 */
final class ClientId
{
    /** @param list<string> $redirectUris */
    public static function make(string $name, array $redirectUris): string
    {
        $json = json_encode([$name, $redirectUris], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** @return array{name:string,redirect_uris:list<string>}|null */
    public static function read(string $clientId): ?array
    {
        $data = json_decode((string) base64_decode(strtr($clientId, '-_', '+/'), true), true);
        if (!is_array($data) || !is_string($data[0] ?? null) || !is_array($data[1] ?? null)) return null;
        $uris = $data[1];
        // Принимаем только то, что выдали сами: иначе в имени могли бы оказаться управляющие символы.
        return self::validUris($uris) && $data[0] === self::cleanName($data[0]) && $clientId === self::make($data[0], $uris)
            ? ['name' => $data[0], 'redirect_uris' => $uris]
            : null;
    }

    public static function validUris(mixed $uris): bool
    {
        return is_array($uris) && array_is_list($uris) && $uris !== [] && count($uris) <= 5
            && array_filter($uris, static fn ($u): bool => !is_string($u) || !RedirectUris::acceptable($u)) === [];
    }

    public static function cleanName(mixed $name): string
    {
        $name = is_string($name) ? trim((string) preg_replace('/\p{C}+/u', '', $name)) : '';
        return $name !== '' ? trim(mb_substr($name, 0, 100)) : 'Без названия';
    }
}
