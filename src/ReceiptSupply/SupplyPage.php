<?php

declare(strict_types=1);

namespace App\ReceiptSupply;

use App\Infrastructure\AiBrokerClient;
use App\Infrastructure\Config;
use App\Infrastructure\Database;
use App\Payday3\Services\PosterApiProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SupplyPage
{
    public function __construct(private readonly Database $db) {}

    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $id = (int) $args['id'];
        if ($id <= 0) {
            return $response->withStatus(404);
        }
        if ($args['kind'] === 'receipt') {
            $row = (new ReceiptStore($this->db))->find($id);
            $draft = json_decode((string) ($row['draft_json'] ?? ''), true);
            if (!is_array($draft) || !isset($draft['lines'])) {
                return $response->withStatus(404);
            }
            $title = 'Черновик поставки';
            $details = [$draft['date'], $draft['supplier'], $draft['storage'], $draft['account'], $draft['total'] . ' ₫'];
            $lines = array_map(static fn(array $l): array => [$l['raw'], $l['name'], $l['num'] . ' ' . $l['unit'], $l['sum'], $l['amount']], $draft['lines']);
            $headers = ['Строка чека', 'Позиция Poster', 'Количество', 'Цена за единицу, ₫', 'Сумма, ₫'];
        } else {
            $poster = new PosterReceipt(new PosterApiProvider(Config::get('POSTER_API_TOKEN')), AiBrokerClient::fromConfig());
            try {
                $row = $poster->get($id);
            } catch (\Throwable) {
                $response->getBody()->write('Не удалось прочитать поставку в Poster.');
                return $response->withStatus(502)->withHeader('Content-Type', 'text/plain; charset=utf-8');
            }
            $title = 'Поставка Poster №' . $id;
            $details = [$row['date'], $row['supplier_name'], $row['storage_name'] ?? null, number_format((float) $row['supply_sum'] / 100, 0, ',', ' ') . ' ₫'];
            $lines = [];
            foreach ($row['ingredients'] as $line) {
                if (empty($line['ing_delete'])) {
                    $lines[] = [$line['ingredient_name'], $line['supply_ingredient_num'] . ' ' . $line['ingredient_unit'], $line['supply_ingredient_sum']];
                }
            }
            $headers = ['Позиция Poster', 'Количество', 'Сумма, ₫'];
        }

        $escape = TelegramReceiptSupply::html(...);
        $body = '<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $escape($title) . '</title><style>body{font:16px system-ui;margin:32px auto;padding:0 16px;max-width:900px}'
            . 'table{border-collapse:collapse;width:100%}th,td{border-bottom:1px solid #ddd;text-align:left;padding:8px}'
            . 'main{overflow-x:auto}</style><main><h1>' . $escape($title) . '</h1><p>'
            . $escape(implode(' · ', array_filter($details))) . '</p>';
        if ($args['kind'] === 'poster') {
            $link = PosterReceipt::link($id);
            $body .= str_starts_with($link, 'https://veranda.my/')
                ? '<p>Для редактирования откройте «Склад → Поставки» в кабинете Poster и найдите №' . $id . '.</p>'
                    . '<p><a href="https://restpublica2.joinposter.com/manage/">Открыть кабинет Poster</a></p>'
                : '<p><a href="' . $escape($link) . '">Открыть для редактирования в Poster</a></p>';
        }
        $body .= '<table><thead><tr><th>' . implode('</th><th>', array_map($escape, $headers)) . '</th></tr></thead><tbody>';
        foreach ($lines as $line) {
            $body .= '<tr><td>' . implode('</td><td>', array_map(static fn(mixed $v): string => $escape((string) $v), $line)) . '</td></tr>';
        }
        $response->getBody()->write($body . '</tbody></table></main></html>');
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8')->withHeader('Cache-Control', 'private, no-store');
    }
}
