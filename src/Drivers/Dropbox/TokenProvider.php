<?php

namespace STS\StorageConnect\Drivers\Dropbox;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Arr;
use Spatie\Dropbox\RefreshableTokenProvider;
use Throwable;

/**
 * Supplies the Dropbox access token to the Spatie client, transparently
 * refreshing short-lived (offline) tokens. Legacy long-lived tokens have no
 * refresh_token and pass through untouched — refresh() declines and the
 * original error propagates so the storage gets disabled for re-auth.
 */
class TokenProvider implements RefreshableTokenProvider
{
    const TOKEN_URL = 'https://api.dropboxapi.com/oauth2/token';

    /**
     * Refresh this many seconds before the recorded expiration.
     */
    const EXPIRY_BUFFER = 60;

    /**
     * @var callable
     */
    protected $persist;

    protected ClientInterface $http;

    public function __construct(
        protected array $token,
        protected string $appKey,
        protected string $appSecret,
        callable $persist,
        ?ClientInterface $http = null
    )
    {
        $this->persist = $persist;
        $this->http = $http ?? new GuzzleClient(['connect_timeout' => 10, 'timeout' => 30]);
    }

    public function getToken(): string
    {
        if ($this->isExpiring()) {
            $this->performRefresh();
        }

        return (string) Arr::get($this->token, 'access_token');
    }

    /**
     * Called by the Spatie client after any 4xx response, once per request.
     * Return true to have the original request retried with our new token.
     */
    public function refresh(ClientException $exception): bool
    {
        if ($exception->getResponse()->getStatusCode() !== 401 || !$this->canRefresh()) {
            return false;
        }

        try {
            $this->performRefresh();

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    protected function canRefresh(): bool
    {
        return !empty($this->token['refresh_token']);
    }

    /**
     * We only know the expiration once we've performed a refresh ourselves.
     * A freshly-authorized token has no expires_at, so its first expiry is
     * caught reactively by refresh().
     */
    protected function isExpiring(): bool
    {
        return $this->canRefresh()
            && isset($this->token['expires_at'])
            && time() >= $this->token['expires_at'] - self::EXPIRY_BUFFER;
    }

    protected function performRefresh(): void
    {
        $response = json_decode(
            $this->http->request('POST', self::TOKEN_URL, [
                'form_params' => [
                    'grant_type'    => 'refresh_token',
                    'refresh_token' => $this->token['refresh_token'],
                    'client_id'     => $this->appKey,
                    'client_secret' => $this->appSecret,
                ],
            ])->getBody(),
            true
        );

        // Dropbox does not rotate refresh tokens, so keep everything we have
        // and merge in the new access_token / expires_in.
        $this->token = array_merge($this->token, (array) $response, [
            'expires_at' => time() + (int) Arr::get((array) $response, 'expires_in', 14400),
        ]);

        call_user_func($this->persist, $this->token);
    }
}
