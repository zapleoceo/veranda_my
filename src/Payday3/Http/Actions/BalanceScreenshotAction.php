<?php

declare(strict_types=1);

namespace App\Payday3\Http\Actions;

use App\Payday3\Contracts\ActualBalanceRepositoryInterface;
use App\Payday3\Contracts\PosterBalanceServiceInterface;
use App\Payday3\Contracts\TelegramNotifierInterface;
use App\Payday3\Http\CurrentUser;
use App\Payday3\Http\JsonResponder;
use App\Payday3\Repositories\BalanceShotAuthors;
use App\Payday3\Domain\ActualBalances;
use App\Payday3\Services\BalanceShotStore;
use App\Payday3\Services\BalanceShotRenderer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;

/**
 * POST /payday3/api/balances/telegram
 *
 * Renders a snapshot using saved actual balances and current Poster balances.
 * Also accepts legacy image uploads from tabs opened before this release.
 */
final class BalanceScreenshotAction
{
    /** Decoded image cap. html2canvas PNGs of the card are ~200–800 KB. */
    public const MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(
        private readonly TelegramNotifierInterface $tg,
        private readonly ?LoggerInterface          $log = null,
        private readonly ?BalanceShotStore         $store = null,
        private readonly ?ActualBalanceRepositoryInterface $actual = null,
        private readonly ?PosterBalanceServiceInterface $poster = null,
        private readonly ?BalanceShotAuthors $authors = null,
    ) {}

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        // Big base64 payloads + libcurl upload can spike memory and
        // wall-time well past defaults. Lift them locally so a single
        // screenshot send doesn't push PHP-FPM into OOM / segfault —
        // when the worker dies, nginx returns an empty body and CF
        // serves a generic 502 (origin_bad_gateway), masking the real
        // cause.
        @ini_set('memory_limit', '256M');
        @set_time_limit(60);

        try {
            return $this->run($request, $response);
        } catch (\Throwable $e) {
            // Catch-all so any fatal still produces a proper JSON body.
            $this->log?->error('payday3 balance screenshot fatal', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile() . ':' . $e->getLine(),
            ]);
            return JsonResponder::fromException($response, $e);
        }
    }

    private function run(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $payload = $request->getParsedBody();
        if (!is_array($payload)) {
            $raw     = (string)$request->getBody();
            $payload = json_decode($raw, true);
        }
        $discrepancy = null;
        if (is_array($payload) && array_key_exists('target_date', $payload)) {
            $date = $payload['target_date'];
            if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
                return JsonResponder::error($response, 'Некорректная дата снимка.', 400);
            }
            if ($this->actual === null || $this->poster === null) {
                return JsonResponder::error($response, 'Создание снимка недоступно.', 503);
            }
            $values = $this->actual->latestFor($date);
            if ($values === null) {
                return JsonResponder::error($response, 'Нет сохранённого баланса на выбранную дату.', 409);
            }
            $reported = $this->poster->snapshot();
            if (($reported['total'] ?? null) === null) {
                return JsonResponder::error($response, 'Poster не вернул баланс. Снимок не отправлен.', 502);
            }
            $bytes = BalanceShotRenderer::png($values, $reported);
            $mime = 'image/png';
            $discrepancy = self::discrepancy($values, $reported);
        } else {
            $img = is_array($payload) && is_string($payload['image'] ?? null) ? $payload['image'] : '';
            $bytes = self::decodeImage($img);
            $mime = self::sniffMime($bytes);
        }
        // Keep every shot, even when Telegram refuses it — the gallery at
        // the bottom of the page and the 08:00 daily send read from here.
        try {
            $saved = $this->store?->save($bytes, $mime, $discrepancy);
        } catch (\Throwable $e) {
            $this->log?->warning('payday3 balance shot not saved', ['error' => $e->getMessage()]);
        }
        if (isset($saved['name'])) {
            try {
                $this->authors?->record($saved['name'], CurrentUser::displayName());
            } catch (\Throwable) {
                $this->log?->warning('payday3 snapshot author not saved');
            }
        }
        $result = $this->tg->sendPhoto($bytes, $mime, 'Итоговый баланс');
        if (!($result['ok'] ?? false)) {
            $err = (string)($result['error'] ?? 'Telegram error');
            $this->log?->warning('payday3 balance screenshot failed', [
                'error'      => $err,
                'image_kb'   => intdiv(strlen($bytes), 1024),
                'mime'       => $mime,
            ]);
            // Telegram's own description (chat not found, too big…) is
            // operator-actionable and contains no secrets.
            return JsonResponder::error($response, 'Telegram: ' . $err, 502);
        }
        return JsonResponder::ok($response);
    }

    /**
     * An observed mismatch is conclusive. An incomplete comparison is not a match.
     * Store just this status, never Poster or actual amounts in archive metadata.
     */
    public static function discrepancy(ActualBalances $actual, array $poster): ?bool
    {
        $amounts = [
            'andrey' => $actual->andrey?->amount,
            'vietnam' => $actual->vietnam?->amount,
            'cash' => $actual->cash?->amount,
            'stash' => $actual->stash?->amount,
        ];
        $complete = true;
        foreach ($amounts as $key => $value) {
            $reported = $poster[$key] ?? null;
            if ($value === null || !is_int($reported)) {
                $complete = false;
            } elseif ($value !== $reported) {
                return true;
            }
        }
        if (!$complete || !is_int($poster['total'] ?? null)) return null;
        return array_sum($amounts) !== $poster['total'];
    }

    /**
     * data:image/(png|jpeg);base64,… → raw bytes, validated:
     * ≤ MAX_BYTES decoded, and getimagesizefromstring() must recognise a
     * real PNG or JPEG (not just trust the data-URL prefix).
     *
     * @throws \InvalidArgumentException
     */
    public static function decodeImage(string $dataUrl): string
    {
        if ($dataUrl === '' || !preg_match('#^data:image/(png|jpeg);base64,#', $dataUrl)) {
            throw new \InvalidArgumentException('Invalid image payload');
        }
        $b64 = substr($dataUrl, strpos($dataUrl, ',') + 1);
        // Cheap pre-check before allocating the decoded copy (base64 = 4/3).
        if (strlen($b64) > intdiv(self::MAX_BYTES * 4, 3) + 4) {
            throw new \InvalidArgumentException('Изображение больше 5 МБ');
        }
        $bytes = base64_decode($b64, true);
        if ($bytes === false || $bytes === '') {
            throw new \InvalidArgumentException('base64_decode failed');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Изображение больше 5 МБ');
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || !in_array($info[2] ?? 0, [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            throw new \InvalidArgumentException('Это не PNG/JPEG изображение');
        }
        return $bytes;
    }

    /** MIME from the actual bytes, not from the client's data-URL prefix. */
    private static function sniffMime(string $bytes): string
    {
        $info = @getimagesizefromstring($bytes);
        return ($info !== false && ($info[2] ?? 0) === IMAGETYPE_JPEG) ? 'image/jpeg' : 'image/png';
    }
}
