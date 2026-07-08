<?php
namespace STS\StorageConnect\Tests;

use Spatie\Dropbox\Client;
use STS\StorageConnect\Drivers\Dropbox\Adapter;
use STS\StorageConnect\Drivers\Dropbox\Provider;
use STS\StorageConnect\StorageConnectFacade;

class DropboxTest extends DriverTestCase
{
    protected $driver = "dropbox";

    protected $adapterClass = Adapter::class;
    protected $providerClass = Provider::class;

    // A realistic offline-access token response, verifying the whole payload
    // (refresh_token included) survives the auth flow into storage
    protected $token = [
        'access_token'  => 'ABCDEFG',
        'token_type'    => 'bearer',
        'expires_in'    => 14400,
        'refresh_token' => 'HIJKLMN',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setupDropbox();
    }

    public function testService()
    {
        $service = StorageConnectFacade::adapter($this->driver)->service();

        $this->assertInstanceOf(Client::class, $service);
    }

    protected function mockProvider()
    {
        $provider = mock(Provider::class);

        $provider->shouldReceive('user')->andReturn(
            new \ArrayObject([
                'accessTokenResponseBody' => $this->token,
                'user' => [
                    'name' => [
                        'display_name' => 'Somebody',
                    ],
                    'email' => 'somebody@somewhere.com'
                ]
            ], \ArrayObject::ARRAY_AS_PROPS)
        );

        return $provider;
    }

    protected function mockService()
    {
        $service = mock(Client::class);

        $service->shouldReceive('rpcEndpointRequest')->with('users/get_space_usage')->andReturn([
            "used" => 314159265,
            "allocation" => [
                ".tag" => "individual",
                "allocated" => 1000000000
            ]
        ]);

        return $service;
    }
}
