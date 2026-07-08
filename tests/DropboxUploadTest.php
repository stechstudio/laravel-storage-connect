<?php
namespace STS\StorageConnect\Tests;

use Carbon\Carbon;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Event;
use Queue;
use Spatie\Dropbox\Client;
use Spatie\Dropbox\Exceptions\BadRequest;
use STS\StorageConnect\Events\UploadFailed;
use STS\StorageConnect\Events\UploadInProgress;
use STS\StorageConnect\Events\UploadRetrying;
use STS\StorageConnect\Events\UploadStarted;
use STS\StorageConnect\Events\UploadSucceeded;
use STS\StorageConnect\Exceptions\UploadException;
use STS\StorageConnect\Jobs\CheckUploadStatus;
use STS\StorageConnect\Jobs\UploadFile;
use STS\StorageConnect\Models\CloudStorage;
use STS\StorageConnect\UploadRequest;
use STS\StorageConnect\UploadResponse;

class DropboxUploadTest extends TestCase
{
    /**
     * @var CloudStorage
     */
    protected $storage;

    public function setUp(): void
    {
        parent::setUp();

        $this->setupDropbox();
        $this->storage = $this->createTestUser()->dropbox;
        $this->storage->fill([
            'connected' => 1,
            'enabled' => 1,
            // Keep ping() from hitting the (mocked) quota endpoint mid-test
            'space_checked_at' => Carbon::now(),
        ])->save();
    }

    public function testUrlSourceUsesSaveUrlAsync()
    {
        $this->mockService()->shouldReceive('rpcEndpointRequest')
            ->with('files/save_url', ['path' => '/dest.txt', 'url' => 'https://bucket.s3.amazonaws.com/source.txt'])
            ->once()
            ->andReturn(['.tag' => 'async_job_id', 'async_job_id' => 'JOB123']);

        Event::fake();
        Queue::fake();

        $this->storage->upload('https://bucket.s3.amazonaws.com/source.txt', '/dest.txt', false);

        Queue::assertPushed(CheckUploadStatus::class);
        Event::assertDispatched(UploadStarted::class);
        Event::assertNotDispatched(UploadSucceeded::class);
    }

    public function testUrlSourceCompletingImmediately()
    {
        $this->mockService()->shouldReceive('rpcEndpointRequest')
            ->with('files/save_url', \Mockery::type('array'))
            ->andReturn(['.tag' => 'complete', 'name' => 'dest.txt']);

        Event::fake();

        $this->storage->upload('https://bucket.s3.amazonaws.com/source.txt', '/dest.txt', false);

        Event::assertDispatched(UploadSucceeded::class);
        $this->assertNotNull($this->storage->uploaded_at);
    }

    public function testPathSourceStreamsContents()
    {
        $source = tempnam(sys_get_temp_dir(), 'storage-connect');
        file_put_contents($source, 'hello dropbox');

        $this->mockService()->shouldReceive('upload')
            ->withArgs(function ($dest, $contents, $mode) {
                return $dest == '/uploaded.txt' && is_resource($contents) && $mode == 'overwrite';
            })
            ->once()
            ->andReturn(['.tag' => 'file', 'name' => 'uploaded.txt']);

        Event::fake();

        $this->storage->upload($source, '/uploaded.txt', false);

        Event::assertDispatched(UploadSucceeded::class);

        unlink($source);
    }

    public function testCheckStatusComplete()
    {
        $this->mockService()->shouldReceive('rpcEndpointRequest')
            ->with('files/save_url/check_job_status', ['async_job_id' => 'JOB123'])
            ->andReturn(['.tag' => 'complete', 'name' => 'dest.txt']);

        Event::fake();

        $this->storage->checkUploadStatus($this->asyncResponse(), new DropboxUploadTestJob());

        Event::assertDispatched(UploadSucceeded::class);
    }

    public function testCheckStatusInProgress()
    {
        $this->mockService()->shouldReceive('rpcEndpointRequest')
            ->with('files/save_url/check_job_status', \Mockery::type('array'))
            ->andReturn(['.tag' => 'in_progress']);

        Event::fake();
        Queue::fake();

        $this->storage->checkUploadStatus($this->asyncResponse(), new DropboxUploadTestJob());

        Queue::assertPushed(CheckUploadStatus::class);
        Event::assertDispatched(UploadInProgress::class);
    }

    public function testCheckStatusFailed()
    {
        $this->mockService()->shouldReceive('rpcEndpointRequest')
            ->with('files/save_url/check_job_status', \Mockery::type('array'))
            ->andReturn(['.tag' => 'failed', 'failed' => ['.tag' => 'download_failed']]);

        Event::fake();

        $job = new DropboxUploadTestJob();
        $this->storage->checkUploadStatus($this->asyncResponse(), $job);

        Event::assertDispatched(UploadFailed::class);
        $this->assertInstanceOf(UploadException::class, $job->failedWith);
    }

    public function testCheckStatusGivesUpWhenWedged()
    {
        $this->mockService()->shouldReceive('rpcEndpointRequest')
            ->with('files/save_url/check_job_status', \Mockery::type('array'))
            ->andReturn(['.tag' => 'in_progress']);

        $response = $this->asyncResponse();
        while ($response->getStatusChecks() <= 120) {
            $response->incrementStatusCheck();
        }

        Event::fake();

        $job = new DropboxUploadTestJob();
        $this->storage->checkUploadStatus($response, $job);

        Event::assertDispatched(UploadFailed::class);
        $this->assertInstanceOf(UploadException::class, $job->failedWith);
    }

    public function testExpiredTokenDisablesStorage()
    {
        // By the time the adapter sees a 401 the token provider has already
        // attempted (and failed) a refresh, so the storage must disable
        $this->mockService()->shouldReceive('rpcEndpointRequest')
            ->andThrow($this->clientException(401, 'expired_access_token'));

        Event::fake();

        $this->assertFalse($this->storage->upload('https://somewhere.com/file.txt', '/dest.txt', false));

        Event::assertDispatched(UploadFailed::class);

        $storage = $this->storage->fresh();
        $this->assertTrue($storage->isDisabled());
        $this->assertEquals(CloudStorage::INVALID_TOKEN, $storage->reason);
    }

    public function testRateLimitRetries()
    {
        $this->mockService()->shouldReceive('rpcEndpointRequest')
            ->andThrow($this->clientException(429, 'too_many_write_operations'));

        Event::fake();

        $this->storage->upload('https://somewhere.com/file.txt', '/dest.txt', false, new DropboxUploadTestJob());

        Event::assertDispatched(UploadRetrying::class);
        $this->assertTrue($this->storage->fresh()->isEnabled());
    }

    public function testInsufficientSpaceDisablesStorage()
    {
        $this->mockService()->shouldReceive('rpcEndpointRequest')
            ->andThrow(new BadRequest(new Response(409, [], json_encode([
                'error_summary' => 'path/insufficient_space/..',
                'error' => ['.tag' => 'path'],
            ]))));

        Event::fake();

        $this->assertFalse($this->storage->upload('https://somewhere.com/file.txt', '/dest.txt', false));

        $storage = $this->storage->fresh();
        $this->assertTrue($storage->isDisabled());
        $this->assertTrue($storage->isFull());
        $this->assertEquals(CloudStorage::SPACE_FULL, $storage->reason);
    }

    public function testPathConflictFailsWithoutRetryOrDisable()
    {
        $this->mockService()->shouldReceive('rpcEndpointRequest')
            ->andThrow(new BadRequest(new Response(409, [], json_encode([
                'error_summary' => 'path/conflict/file/',
                'error' => ['.tag' => 'path'],
            ]))));

        Event::fake();

        $job = new DropboxUploadTestJob();
        $this->assertFalse($this->storage->upload('https://somewhere.com/file.txt', '/dest.txt', false, $job));

        Event::assertDispatched(UploadFailed::class);
        Event::assertNotDispatched(UploadRetrying::class);
        $this->assertTrue($this->storage->fresh()->isEnabled());
    }

    public function testConnectionFailureRetries()
    {
        $this->mockService()->shouldReceive('rpcEndpointRequest')
            ->andThrow(new ConnectException(
                'Connection timed out',
                new Request('POST', 'https://api.dropboxapi.com/2/files/save_url')
            ));

        Event::fake();

        $this->storage->upload('https://somewhere.com/file.txt', '/dest.txt', false, new DropboxUploadTestJob());

        Event::assertDispatched(UploadRetrying::class);
    }

    public function testPathExists()
    {
        $service = $this->mockService();
        $service->shouldReceive('getMetadata')->with('/found.txt')->andReturn(['.tag' => 'file', 'name' => 'found.txt']);
        $service->shouldReceive('getMetadata')->with('/missing.txt')->andThrow(
            new BadRequest(new Response(409, [], json_encode([
                'error_summary' => 'path/not_found/',
                'error' => ['.tag' => 'path'],
            ])))
        );

        $this->assertTrue($this->storage->adapter()->pathExists('/found.txt'));
        $this->assertFalse($this->storage->adapter()->pathExists('/missing.txt'));
    }

    protected function mockService()
    {
        $service = mock(Client::class);

        $this->storage->adapter()->setService($service);

        return $service;
    }

    protected function asyncResponse()
    {
        return new UploadResponse(new UploadRequest('https://somewhere.com/file.txt', '/dest.txt'), 'JOB123', true);
    }

    protected function clientException(int $status, string $summary)
    {
        return new ClientException(
            $summary,
            new Request('POST', 'https://api.dropboxapi.com/2/files/save_url'),
            new Response($status, [], json_encode(['error_summary' => $summary]))
        );
    }
}

class DropboxUploadTestJob extends UploadFile
{
    public $failedWith;

    public function __construct() {}

    public function fail($exception = null)
    {
        $this->failedWith = $exception;
    }

    public function release($delay = 0)
    {
    }
}
