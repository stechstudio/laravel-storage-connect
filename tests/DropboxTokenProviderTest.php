<?php

namespace STS\StorageConnect\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use STS\StorageConnect\Drivers\Dropbox\TokenProvider;

class DropboxTokenProviderTest extends TestCase
{
    protected array $persisted = [];

    public function testReturnsLegacyTokenUntouched()
    {
        $provider = $this->makeProvider(['access_token' => 'LEGACY'], new MockHandler());

        $this->assertEquals('LEGACY', $provider->getToken());
        $this->assertEmpty($this->persisted);
    }

    public function testNoProactiveRefreshWhenFresh()
    {
        $provider = $this->makeProvider([
            'access_token'  => 'FRESH',
            'refresh_token' => 'REFRESH',
            'expires_at'    => time() + 3600,
        ], new MockHandler());

        $this->assertEquals('FRESH', $provider->getToken());
        $this->assertEmpty($this->persisted);
    }

    public function testProactiveRefreshWhenExpiring()
    {
        $provider = $this->makeProvider([
            'access_token'  => 'STALE',
            'refresh_token' => 'REFRESH',
            'expires_at'    => time() - 10,
        ], new MockHandler([
            new Response(200, [], json_encode(['access_token' => 'MINTY', 'expires_in' => 14400, 'token_type' => 'bearer'])),
        ]));

        $this->assertEquals('MINTY', $provider->getToken());

        $this->assertEquals('MINTY', $this->persisted['access_token']);
        $this->assertEquals('REFRESH', $this->persisted['refresh_token']);
        $this->assertEqualsWithDelta(time() + 14400, $this->persisted['expires_at'], 5);
    }

    public function testReactiveRefreshOn401()
    {
        $provider = $this->makeProvider([
            'access_token'  => 'STALE',
            'refresh_token' => 'REFRESH',
        ], new MockHandler([
            new Response(200, [], json_encode(['access_token' => 'MINTY', 'expires_in' => 14400])),
        ]));

        $this->assertTrue($provider->refresh($this->unauthorizedException()));
        $this->assertEquals('MINTY', $provider->getToken());
        $this->assertEquals('REFRESH', $this->persisted['refresh_token']);
    }

    public function testRefusesWithoutRefreshToken()
    {
        $provider = $this->makeProvider(['access_token' => 'LEGACY'], new MockHandler());

        $this->assertFalse($provider->refresh($this->unauthorizedException()));
        $this->assertEmpty($this->persisted);
    }

    public function testRefusesForNon401()
    {
        $provider = $this->makeProvider([
            'access_token'  => 'TOKEN',
            'refresh_token' => 'REFRESH',
        ], new MockHandler());

        $rateLimited = new ClientException(
            'rate limited',
            new Request('POST', 'https://api.dropboxapi.com/2/files/save_url'),
            new Response(429)
        );

        $this->assertFalse($provider->refresh($rateLimited));
    }

    public function testFailedRefreshCallReturnsFalse()
    {
        $provider = $this->makeProvider([
            'access_token'  => 'STALE',
            'refresh_token' => 'REVOKED',
        ], new MockHandler([
            new Response(400, [], json_encode(['error' => 'invalid_grant'])),
        ]));

        $this->assertFalse($provider->refresh($this->unauthorizedException()));
        $this->assertEmpty($this->persisted);
    }

    protected function makeProvider(array $token, MockHandler $handler): TokenProvider
    {
        return new TokenProvider(
            $token,
            'app-key',
            'app-secret',
            function (array $token) {
                $this->persisted = $token;
            },
            new GuzzleClient(['handler' => HandlerStack::create($handler)])
        );
    }

    protected function unauthorizedException(): ClientException
    {
        return new ClientException(
            'expired_access_token',
            new Request('POST', 'https://api.dropboxapi.com/2/files/save_url'),
            new Response(401)
        );
    }
}
