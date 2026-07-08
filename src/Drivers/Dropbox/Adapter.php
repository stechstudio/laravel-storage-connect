<?php

namespace STS\StorageConnect\Drivers\Dropbox;

use GrahamCampbell\GuzzleFactory\GuzzleFactory;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ClientException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Dropbox\Client;
use Spatie\Dropbox\Exceptions\BadRequest;
use STS\StorageConnect\Drivers\AbstractAdapter;
use STS\StorageConnect\Exceptions\UploadException;
use STS\StorageConnect\Models\CloudStorage;
use STS\StorageConnect\Models\Quota;
use STS\StorageConnect\UploadRequest;
use STS\StorageConnect\UploadResponse;
use Throwable;

/**
 * @method Client service()
 */
class Adapter extends AbstractAdapter
{
    /**
     * Give up on an async save_url job after this many status checks. Dropbox
     * abandons the fetch after 15 minutes; at the engine's 15s check cadence
     * this only trips for a job wedged on Dropbox's side.
     */
    const MAX_STATUS_CHECKS = 120;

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
        $usage = $this->service()->rpcEndpointRequest('users/get_space_usage');

        return new Quota(Arr::get($usage, "allocation.allocated", 0), Arr::get($usage, "used", 0));
    }

    /**
     * @param UploadRequest $request
     *
     * @return UploadResponse
     */
    public function upload(UploadRequest $request)
    {
        try {
            if (Str::startsWith($request->getSourcePath(), "http")) {
                return $this->saveUrl($request);
            }

            return new UploadResponse($request, $this->service()->upload(
                $request->getDestinationPath(),
                $this->openStream($request->getSourcePath()),
                'overwrite'
            ));
        } catch (Throwable $e) {
            throw $this->handleUploadException($e, new UploadException($request, $e));
        }
    }

    /**
     * Hands the source URL to Dropbox to fetch server-side. Nearly always
     * async: we get a job ID back and poll it via checkUploadStatus().
     */
    protected function saveUrl(UploadRequest $request): UploadResponse
    {
        $result = $this->service()->rpcEndpointRequest('files/save_url', [
            'path' => $request->getDestinationPath(),
            'url'  => $request->getSourcePath(),
        ]);

        if (Arr::get($result, '.tag') == 'complete') {
            return new UploadResponse($request, $result);
        }

        if (!empty($result['async_job_id'])) {
            return new UploadResponse($request, $result['async_job_id'], true);
        }

        throw (new UploadException($request))
            ->retry("Unexpected response from Dropbox save_url: " . json_encode($result));
    }

    /**
     * @param UploadResponse $response
     *
     * @return UploadResponse
     */
    public function checkUploadStatus(UploadResponse $response)
    {
        try {
            $result = $this->service()->rpcEndpointRequest('files/save_url/check_job_status', [
                'async_job_id' => $response->getOriginal(),
            ]);
        } catch (Throwable $e) {
            throw $this->handleUploadException($e, new UploadException($response->getRequest(), $e));
        }

        $status = Arr::get($result, '.tag');

        if ($status == 'complete') {
            return new UploadResponse($response->getRequest(), $result);
        }

        if ($status == 'failed') {
            throw (new UploadException($response->getRequest()))
                ->message("Async Dropbox upload failed: " . json_encode(Arr::get($result, 'failed')));
        }

        if ($status == 'in_progress') {
            if ($response->getStatusChecks() > self::MAX_STATUS_CHECKS) {
                throw (new UploadException($response->getRequest()))
                    ->message("Gave up on async Dropbox upload after " . $response->getStatusChecks() . " status checks");
            }

            return $response;
        }

        // Unexpected result from Dropbox. Allow a handful of re-checks, then fail.
        if ($response->getStatusChecks() > 10) {
            throw (new UploadException($response->getRequest()))
                ->message("Unexpected response from Dropbox when checking on async job: " . json_encode($result));
        }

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
            return Arr::get($this->service()->getMetadata($remotePath), '.tag') == 'file';
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Maps provider errors onto the UploadException retry/disable flags
     * consumed by the upload engine.
     *
     * @return UploadException
     */
    protected function handleUploadException(Throwable $e, UploadException $upload)
    {
        // Already flagged by us (e.g. from saveUrl) — pass through untouched
        if ($e instanceof UploadException) {
            return $e;
        }

        if ($e instanceof BadRequest) {
            if (Str::contains($e->dropboxCode . $e->getMessage(), "insufficient_space")) {
                return $upload->disable("Dropbox account is full", CloudStorage::SPACE_FULL);
            }

            // Other 400/409s (path conflicts, malformed arguments) won't succeed on retry
            return $upload->message("Dropbox rejected the upload: " . $e->getMessage());
        }

        if ($e instanceof ClientException) {
            if ($e->getResponse()->getStatusCode() === 401) {
                // The token provider already attempted a refresh before we got here
                return $upload->disable("Dropbox integration is invalid", CloudStorage::INVALID_TOKEN);
            }

            if ($e->getResponse()->getStatusCode() === 429) {
                return $upload->retry("Hit Dropbox rate limit");
            }
        }

        // Server errors, timeouts, connection failures: worth retrying
        return $upload->retry("Dropbox upload error: " . $e->getMessage());
    }

    /**
     * @return resource
     */
    protected function openStream(string $sourcePath)
    {
        $context = Str::startsWith($sourcePath, "s3://")
            ? stream_context_create(['s3' => ['seekable' => true]])
            : null;

        $stream = fopen($sourcePath, 'r', false, $context);

        if ($stream === false) {
            throw new RuntimeException("Unable to open upload source: " . $sourcePath);
        }

        return $stream;
    }

    /**
     * @return Client
     */
    protected function makeService()
    {
        $http = new GuzzleClient(array_merge([
            // Spatie's default client carries retry-with-backoff middleware for
            // 429/503; injecting our own (for timeouts) means re-adding it.
            'handler'         => GuzzleFactory::handler(),
            'connect_timeout' => 10,
            'timeout'         => 600,
        ], Arr::get($this->config, 'guzzle', [])));

        return new Client(
            new TokenProvider(
                (array) $this->token,
                $this->config['client_id'],
                $this->config['client_secret'],
                function (array $token) {
                    $this->token = $token;
                    $this->updateToken($token);
                }
            ),
            $http
        );
    }
}
