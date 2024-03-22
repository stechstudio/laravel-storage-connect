<?php

namespace STS\StorageConnect\Drivers\Dropbox;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Spatie\Dropbox\Client;
use Spatie\Dropbox\Exceptions\BadRequest;
use STS\StorageConnect\Drivers\AbstractAdapter;
use STS\StorageConnect\Exceptions\UploadException;
use STS\StorageConnect\Models\CloudStorage;
use STS\StorageConnect\Models\Quota;
use STS\StorageConnect\UploadRequest;
use STS\StorageConnect\UploadResponse;

/**
 * @method Client service()
 */
class Adapter extends AbstractAdapter
{
    /**
     * @var string
     */
    protected $driver = "dropbox";

    /**
     * @var string
     */
    protected $providerClass = Provider::class;

    /**
     * @param $user
     *
     * @return array
     */
    protected function mapUserDetails($user)
    {
        return [
            'name'  => $user->user['name']['display_name'],
            'email' => $user->user['email']
        ];
    }

    /**
     * @return \STS\StorageConnect\Models\Quota
     */
    public function getQuota()
    {
        // https://www.dropbox.com/developers/documentation/http/documentation#users-get_space_usage
        $usage = $this->service()->rpcEndpointRequest('users/get_space_usage', []);

        return new Quota(Arr::get($usage, "allocation.allocated", 0), Arr::get($usage, "used", 0));
    }

    /**
     * @param UploadRequest $request
     *
     * @return UploadResponse
     *
     */
    public function upload(UploadRequest $request)
    {
        try {
            return new UploadResponse(
                $request,
                $this->service()->upload(
                    $request->getDestinationPath(),

                    [
                        'mode' => 'overwrite'
                    ]
                )
            );
        } catch (BadRequest $e) {
            throw $this->handleUploadException($e, new UploadException($request, $e));
        }
    }

    /**
     * @param BadRequest $dropbox
     * @param UploadException $upload
     *
     * @return UploadException
     */
    protected function handleUploadException(BadRequest $dropbox, UploadException $upload)
    {
        // First check for connection failure
        if (Str::contains($dropbox->getMessage(), "Connection timed out")) {
            return $upload->retry("Connection timeout");
        }

        // Other known errors
        if (Str::contains($dropbox->getMessage(), "Async Job ID cannot be null")) {
            return $upload->message("Invalid upload job ID");
        }

        // See if we have a parseable error
        $error = json_decode($dropbox->getMessage(), true);

        if (!is_array($error)) {
            return $upload->retry("Unknown error uploading file to Dropbox: " . $dropbox->getMessage());
        }

        if (Str::contains(Arr::get($error, 'error_summary'), "insufficient_space")) {
            return $upload->disable("Dropbox account is full", CloudStorage::SPACE_FULL);
        }

        if (Str::contains(Arr::get($error, 'error_summary'), "invalid_access_token")) {
            return $upload->disable("Dropbox integration is invalid", CloudStorage::INVALID_TOKEN);
        }

        if (Str::contains(Arr::get($error, 'error_summary'), 'too_many_write_operations')) {
            return $upload->retry("Hit rate limit");
        }

        return $upload->retry("Unknown Dropbox exception: " . $dropbox->getMessage());
    }

    /**
     * @param UploadResponse $response
     *
     * @return UploadResponse
     */
    public function checkUploadStatus(UploadResponse $response)
    {
        return $response;
    }

    /**
     * @param string $remotePath
     *
     * @return bool
     */
    public function pathExists($remotePath)
    {
        try {
            return $this->service()->getMetadata($remotePath) instanceof FileMetadata;
        } catch(BadRequest $e) {
            return false;
        }
    }

    /**
     * @return Client
     */
    protected function makeService()
    {
        $service = new Client(
            [$this->config['client_id'], $this->config['client_secret']]
        );

        $service->setAccessToken(Arr::get($this->token, 'access_token'));

        return $service;
    }
}
