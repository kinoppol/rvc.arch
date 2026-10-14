<?php
declare(strict_types=1);

/** Failure talking to RVC-ONE: transport error, or an API error response. */
final class OaException extends RuntimeException
{
    /**
     * @param int         $httpStatus 0 when the request never got a response
     * @param string|null $apiError   the API's "error" code, e.g. sync_disabled / bad_cursor
     */
    public function __construct(string $message, public readonly int $httpStatus = 0, public readonly ?string $apiError = null)
    {
        parent::__construct($message);
    }

    /** Worth retrying: no response, rate limited, or a server-side error. */
    public function isTransient(): bool
    {
        return $this->httpStatus === 0 || $this->httpStatus === 429 || $this->httpStatus >= 500;
    }
}

/**
 * Server-to-server client for RVC-ONE: SSO token verification and the User-sync API.
 * Never call these endpoints from the browser, and never log token values or the secret.
 */
final class OaClient
{
    /** @param array<string,mixed> $cfg see config/oa.php */
    public function __construct(private array $cfg)
    {
    }

    public static function fromConfig(): self
    {
        return new self(App::oa());
    }

    /** URL the browser is sent to for SSO login. */
    public function authorizeUrl(string $state): string
    {
        return $this->cfg['authorize_url'] . '?' . http_build_query([
            'client_id'    => $this->cfg['client_id'],
            'redirect_uri' => $this->cfg['redirect_uri'],
            'state'        => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Verify an SSO token pair.
     *
     * @return array<string,mixed>|null the "user" object when valid; null when RVC-ONE says the token is invalid/expired
     * @throws OaException when the endpoint is unreachable or answers unexpectedly
     */
    public function verifyToken(string $tokenId, string $tokenKey): ?array
    {
        [$status, $body] = $this->request('POST', $this->cfg['verify_url'], [], [
            'token_id'  => $tokenId,
            'token_key' => $tokenKey,
        ]);

        if (is_array($body) && ($body['valid'] ?? null) === true && $status === 200) {
            $user = $body['user'] ?? null;
            if (!is_array($user) || (int) ($user['id'] ?? 0) <= 0) {
                throw new OaException('verify_token: response has no user id', $status);
            }
            return $user;
        }
        if (is_array($body) && ($body['valid'] ?? null) === false) {
            return null;
        }
        throw new OaException("verify_token: unexpected response (HTTP {$status})", $status);
    }

    /**
     * Fetch one page of the User-sync API (Basic auth; the secret never goes in the URL).
     *
     * @param array<string,scalar> $params type / since / limit / cursor
     * @return array<string,mixed> decoded body with ok = true
     * @throws OaException
     */
    public function fetchUsers(array $params): array
    {
        if ((string) ($this->cfg['client_secret'] ?? '') === '') {
            throw new OaException('ยังไม่ได้ตั้งค่า client_secret (OA_CLIENT_SECRET หรือ config.php → oa.client_secret)');
        }
        $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');
        $url = $this->cfg['users_url'] . ($params ? '?' . http_build_query($params) : '');
        $auth = 'Basic ' . base64_encode($this->cfg['client_id'] . ':' . $this->cfg['client_secret']);

        [$status, $body] = $this->request('GET', $url, ['Authorization: ' . $auth]);

        if ($status === 200 && is_array($body) && ($body['ok'] ?? false) === true) {
            return $body;
        }
        $error = is_array($body) ? (string) ($body['error'] ?? '') : '';
        $msg = is_array($body) ? (string) ($body['message'] ?? '') : '';
        throw new OaException(
            "users API: HTTP {$status}" . ($error !== '' ? " {$error}" : '') . ($msg !== '' ? " — {$msg}" : ''),
            $status,
            $error !== '' ? $error : null
        );
    }

    /**
     * @param list<string>          $headers
     * @param array<string,string>  $form    urlencoded POST body
     * @return array{0:int,1:mixed} [HTTP status, decoded JSON or null]
     * @throws OaException on transport failure (timeout, DNS, refused…)
     */
    private function request(string $method, string $url, array $headers = [], array $form = []): array
    {
        $timeout = (int) ($this->cfg['timeout'] ?? 10);
        $connect = (int) ($this->cfg['connect_timeout'] ?? 5);
        $headers[] = 'Accept: application/json';
        $payload = $method === 'POST' ? http_build_query($form) : null;
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_CONNECTTIMEOUT => $connect,
                CURLOPT_FOLLOWLOCATION => false,
            ]);
            if ($payload !== null) {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            }
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($raw === false) {
                throw new OaException('เชื่อมต่อ RVC-ONE ไม่สำเร็จ: ' . $err);
            }
        } else {
            $ctx = stream_context_create(['http' => [
                'method'          => $method,
                'header'          => implode("\r\n", $headers),
                'content'         => $payload ?? '',
                'timeout'         => $timeout,
                'ignore_errors'   => true, // still read the body of 4xx/5xx
                'follow_location' => 0,
            ]]);
            $raw = @file_get_contents($url, false, $ctx);
            if ($raw === false) {
                throw new OaException('เชื่อมต่อ RVC-ONE ไม่สำเร็จ');
            }
            $status = 0;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $status = (int) $m[1];
                }
            }
        }

        return [$status, json_decode((string) $raw, true)];
    }
}
