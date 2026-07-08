<?php

namespace STS\StorageConnect\Drivers\Dropbox;

use SocialiteProviders\Dropbox\Provider as BaseProvider;
use STS\StorageConnect\Drivers\OAuthBehavior;

class Provider extends BaseProvider
{
    use OAuthBehavior;

    /**
     * Without offline access Dropbox issues only a short-lived (~4 hour)
     * access token with no refresh_token, which is useless for background
     * uploads. Offline access adds a refresh_token to the token response.
     */
    protected $parameters = [
        'token_access_type' => 'offline',
    ];
}