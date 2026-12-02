<?php

class RecallLLMException extends Exception
{
    public $kind;
    public $http;
    public $retryAfter;

    public function __construct($kind, $message, $http = 0, $retryAfter = null)
    {
        parent::__construct($message);
        $this->kind = $kind;
        $this->http = (int)$http;
        $this->retryAfter = $retryAfter;
    }

    public function userMessage()
    {
        switch ($this->kind) {
            case 'rate_limit':
                return 'Il servizio AI ha raggiunto il limite di richieste. Riprova tra qualche istante.';
            case 'timeout':
                return 'Il servizio AI ha impiegato troppo tempo a rispondere. Riprova.';
            case 'network':
                return 'Impossibile contattare il servizio AI in questo momento.';
            case 'auth':
                return 'Il servizio AI non è configurato correttamente (autenticazione rifiutata).';
            case 'quota':
                return 'La quota del servizio AI è esaurita.';
            case 'config':
                return 'Il servizio AI non è configurato.';
            case 'empty':
                return 'Il servizio AI ha restituito una risposta vuota.';
            case 'invalid_response':
                return 'Il servizio AI ha restituito una risposta non valida.';
            default:
                return 'Errore temporaneo del servizio AI.';
        }
    }
}

class RecallLLM
{
    private $cfg;

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
    }

    public function available($role)
    {
        $m = $this->cfg['llm']['models'][$role] ?? null;
        return is_array($m) && !empty($m['api_key']) && !empty($m['id']);
    }

    public function chat($role, array $messages, $json = false)
    {
        if (!$this->available($role)) {
            throw new RecallLLMException('config', 'model not configured');
        }
        $m = $this->cfg['llm']['models'][$role];
        $url = rtrim($this->cfg['llm']['base_url'], '/') . '/chat/completions';

        $body = [
            'model'      => $m['id'],
            'messages'   => $messages,
            'max_tokens' => (int)($m['max_tokens'] ?? 1000),
            'stream'     => false,
        ];
        if (isset($m['temperature'])) $body['temperature'] = (float)$m['temperature'];
        if (!empty($m['reasoning_effort'])) $body['reasoning_effort'] = $m['reasoning_effort'];
        if ($json) $body['response_format'] = ['type' => 'json_object'];

        $timeout = (int)($m['timeout'] ?? 30);
        $maxAttempts = 2;
        $last = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $payload = json_encode($body, JSON_UNESCAPED_UNICODE);
            list($http, $resp, $errno, $retryAfter) = $this->post($url, $m['api_key'], $payload, $timeout);

            if ($errno !== 0) {
                $last = new RecallLLMException($errno === 28 ? 'timeout' : 'network', 'transport error ' . $errno);
                if ($errno === 28) break;
                continue;
            }

            if ($http === 400 && $json && isset($body['response_format'])) {
                unset($body['response_format']);
                $json = false;
                $attempt--;
                continue;
            }

            if ($http === 429) throw new RecallLLMException('rate_limit', 'rate limited', 429, $retryAfter);
            if ($http === 401 || $http === 403) throw new RecallLLMException('auth', 'auth error', $http);
            if ($http === 402) throw new RecallLLMException('quota', 'quota', 402);
            if ($http === 408 || $http === 504) {
                $last = new RecallLLMException('timeout', 'gateway timeout', $http);
                break;
            }
            if ($http >= 500) {
                $last = new RecallLLMException('provider', 'provider error', $http);
                continue;
            }
            if ($http < 200 || $http >= 300) {
                throw new RecallLLMException('provider', 'http ' . $http, $http);
            }

            $data = json_decode((string)$resp, true);
            if (!is_array($data)) {
                throw new RecallLLMException('invalid_response', 'non-json body', $http);
            }
            if (isset($data['error']) && empty($data['choices'])) {
                throw new RecallLLMException('provider', 'provider error payload', $http);
            }
            $content = $data['choices'][0]['message']['content'] ?? null;
            if (is_array($content)) {
                $txt = '';
                foreach ($content as $part) {
                    if (is_array($part) && isset($part['text'])) $txt .= $part['text'];
                    elseif (is_string($part)) $txt .= $part;
                }
                $content = $txt;
            }
            if (!is_string($content) || trim($content) === '') {
                throw new RecallLLMException('empty', 'empty content', $http);
            }
            return $content;
        }
        throw $last ?: new RecallLLMException('provider', 'unknown error');
    }

    public static function extractJson($text)
    {
        $t = trim((string)$text);
        $t = preg_replace('~^```(?:json)?\s*|\s*```$~i', '', $t);
        $d = json_decode($t, true);
        if (is_array($d)) return $d;
        $a = strpos($t, '{');
        $b = strrpos($t, '}');
        if ($a !== false && $b !== false && $b > $a) {
            $d = json_decode(substr($t, $a, $b - $a + 1), true);
            if (is_array($d)) return $d;
        }
        return null;
    }

    private function post($url, $key, $payload, $timeout)
    {
        $connect = (int)($this->cfg['llm']['connect_timeout'] ?? 8);
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $key,
            'Accept: application/json',
        ];
        if (function_exists('curl_init')) {
            $retryAfter = null;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => $connect,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$retryAfter) {
                    if (stripos($line, 'retry-after:') === 0) $retryAfter = (int)trim(substr($line, 12));
                    return strlen($line);
                },
            ]);
            $resp = curl_exec($ch);
            $errno = curl_errno($ch);
            $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return [$http, $resp === false ? '' : $resp, $errno, $retryAfter];
        }

        $ctx = stream_context_create(['http' => [
            'method'        => 'POST',
            'header'        => implode("\r\n", $headers),
            'content'       => $payload,
            'timeout'       => $timeout,
            'ignore_errors' => true,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) return [0, '', 7, null];
        $http = 0;
        $retryAfter = null;
        foreach (($http_response_header ?? []) as $h) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $mm)) $http = (int)$mm[1];
            if (stripos($h, 'retry-after:') === 0) $retryAfter = (int)trim(substr($h, 12));
        }
        return [$http, $resp, 0, $retryAfter];
    }
}
