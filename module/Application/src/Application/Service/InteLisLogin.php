<?php

namespace Application\Service;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Asks InteLIS whether a login ID and password are right.
 * Needs vlsm.domain (https) and vlsm.auth-key, the same key as recency.authKey in InteLIS.
 */
final class InteLisLogin
{
    public const VERIFIED = 'verified';
    public const WRONG = 'invalid_credentials';
    public const LOCKED = 'locked';
    public const RESET = 'password_reset_required';
    public const BUSY = 'busy';
    /** InteLIS gave no answer about the password: it is down, or the key is wrong or missing. */
    public const UNAVAILABLE = 'unavailable';

    private ClientInterface $client;

    /** From the last right password: opens InteLIS for this user without one. See InteLisLink. */
    public ?string $pass = null;

    public function __construct(private array $config, ?ClientInterface $client = null)
    {
        $this->client = $client ?? new Client();
    }

    public static function isSetUp(array $config): bool
    {
        return trim((string) ($config['auth-key'] ?? '')) !== ''
            && preg_match('~^https://[^/\s]+~', (string) ($config['domain'] ?? '')) === 1;
    }

    public function check(string $loginId, string $password): string
    {
        $this->pass = null;
        // JSON cannot carry these. An error here would look like an outage, and
        // the caller would test the password without InteLIS counting the attempt.
        if (!mb_check_encoding($password, 'UTF-8') || str_contains($password, "\0")) {
            return self::WRONG;
        }

        if (!self::isSetUp($this->config)) {
            return $this->unavailable('set vlsm.auth-key and an https vlsm.domain');
        }

        try {
            $response = $this->client->request('POST', rtrim($this->config['domain'], '/') . '/api/v2/user/verify-login', [
                'headers' => ['Authorization' => 'Bearer ' . $this->config['auth-key'], 'Accept' => 'application/json'],
                'json' => ['loginId' => $loginId, 'password' => $password],
                'connect_timeout' => 3,
                'timeout' => 5,
                'http_errors' => false,
                // The password must not follow a redirect to another address
                'allow_redirects' => false,
            ]);
        } catch (GuzzleException $e) {
            return $this->unavailable($e::class);
        }

        if ($response->getStatusCode() === 429) {
            return self::BUSY;
        }
        $answer = json_decode((string) $response->getBody(), true);
        $data = is_array($answer) ? ($answer['data'] ?? null) : null;
        if ($response->getStatusCode() !== 200 || !is_bool($data['verified'] ?? null)) {
            return $this->unavailable('HTTP ' . $response->getStatusCode());
        }
        if ($data['verified']) {
            $this->pass = is_string($data['pass'] ?? null) && $data['pass'] !== '' ? $data['pass'] : null;
            return self::VERIFIED;
        }
        $reason = $data['reason'] ?? '';
        return in_array($reason, [self::LOCKED, self::RESET], true) ? $reason : self::WRONG;
    }

    private function unavailable(string $why): string
    {
        error_log('InteLIS could not check a sign-in: ' . $why);
        return self::UNAVAILABLE;
    }
}
