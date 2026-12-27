<?php

namespace App\Classes;

class PosterAPI {
    private string $token;
    private string $baseUrl;
    /**
     * One curl handle per client instance: consecutive calls reuse the
     * TLS connection to joinposter.com (keep-alive) instead of paying a
     * fresh handshake (~100–300 ms) on every request.
     */
    private ?\CurlHandle $ch = null;

    public function __construct(string $token, string $baseUrl = 'https://joinposter.com/api') {
        $this->token = $token;
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * Выполнение запроса к Poster API (v2 по умолчанию, или v3 если указано)
     */
    public function request(string $method, array $params = [], string $httpMethod = 'GET', bool $isV3 = false) {
        return $this->send($method, $params, $httpMethod, $isV3, $isV3);
    }

    public function postJson(string $method, array $params): mixed {
        return $this->send($method, $params, 'POST', false, true);
    }

    private function send(string $method, array $params, string $httpMethod, bool $isV3, bool $jsonBody): mixed {
        $httpMethod = strtoupper($httpMethod);
        $params['token'] = $this->token;
        
        if ($isV3) {
            $url = 'https://api.joinposter.com/v3/' . $method;
        } else {
            $url = $this->baseUrl . '/' . $method;
        }
        
        $debugParams = $params;
        unset($debugParams['token']);

        if ($httpMethod === 'GET') {
            if (!empty($params)) {
                $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params);
            }
        } else {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query(['token' => $this->token]);
        }

        $ch = $this->handle();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        // '' = accept every encoding curl supports (gzip/deflate/br);
        // dash.getTransactions shrinks ~10×.
        curl_setopt($ch, CURLOPT_ENCODING, '');
        
        if ($isV3) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $this->token,
                'Content-Type: application/json'
            ]);
        }
        
        if ($httpMethod === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            $postParams = $params;
            unset($postParams['token']);
            
            if ($jsonBody) {
                if (!$isV3) {
                    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                }
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($postParams, JSON_THROW_ON_ERROR));
            } else {
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postParams));
            }
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        if ($error) {
            throw new \Exception("CURL Error: " . $error);
        }
        if (!is_string($response)) {
            throw new \Exception("Poster API Error: empty response (http=" . (int)$httpCode . ", method=" . $method . ")");
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception("JSON Decode Error: " . json_last_error_msg());
        }

        if ($httpCode < 200 || $httpCode > 299) {
            $snippet = mb_substr($response, 0, 500);
            throw new \Exception("Poster API Error: http=" . (int)$httpCode . " method=" . $method . " params=" . json_encode($debugParams, JSON_UNESCAPED_UNICODE) . " body=" . $snippet);
        }

        if (isset($data['error'])) {
            $err = $data['error'];
            $msg = '';
            $extra = '';
            if (isset($data['message'])) $extra = (string)$data['message'];
            elseif (isset($data['error_message'])) $extra = (string)$data['error_message'];
            elseif (isset($data['errorMsg'])) $extra = (string)$data['errorMsg'];
            if (is_string($err)) {
                $msg = $err;
            } elseif (is_int($err) || is_float($err)) {
                $msg = (string)$err;
            } elseif (is_array($err)) {
                $msg = (string)($err['message'] ?? $err['msg'] ?? $err['error'] ?? '');
                if ($msg === '') {
                    $msg = json_encode($err, JSON_UNESCAPED_UNICODE);
                }
            } else {
                $msg = json_encode($err, JSON_UNESCAPED_UNICODE);
            }
            if (!is_string($msg) || $msg === '') $msg = 'Unknown error';
            if ($extra !== '' && stripos($msg, $extra) === false) {
                $msg .= ': ' . $extra;
            }
            throw new \Exception("Poster API Error: " . $msg . " (http=" . (int)$httpCode . ", method=" . $method . ", params=" . json_encode($debugParams, JSON_UNESCAPED_UNICODE) . ")");
        }

        return $data['response'] ?? $data;
    }

    /** Reused handle, options reset between calls (POST fields, headers…). */
    private function handle(): \CurlHandle
    {
        if ($this->ch === null) {
            $ch = curl_init();
            if ($ch === false) throw new \Exception('CURL Error: curl_init failed');
            return $this->ch = $ch;
        }
        curl_reset($this->ch);
        return $this->ch;
    }

    public function __destruct()
    {
        $this->ch = null;   // frees the handle / closes the connection
    }

    /**
     * Получение списка транзакций за период
     */
    public function getTransactions(string $dateFrom, string $dateTo): array {
        return $this->request('dash.getTransactions', [
            'dateFrom' => str_replace('-', '', $dateFrom),
            'dateTo' => str_replace('-', '', $dateTo),
            'include_products' => 'true',
            'include_history' => 'true',
            'status' => 0 // Все статусы (открытые, закрытые, удаленные)
        ]);
    }

    /**
     * Получение детальной информации о транзакции с историей
     */
    public function getTransaction(int $transactionId): array {
        return $this->request('dash.getTransaction', [
            'transaction_id' => $transactionId,
            'include_history' => 1,
            'include_products' => 1
        ]);
    }

    /**
     * Получение детальной информации о поставке
     */
    public function getSupply(int $supplyId) {
        return $this->request('storage.getSupply', [
            'supply_id' => $supplyId
        ]);
    }

    /**
     * Обновление поставки (редактирование)
     */
    public function updateSupply(array $payload) {
        return $this->request('storage.updateSupply', $payload, 'POST');
    }
}
