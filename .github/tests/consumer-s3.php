<?php

use ApiMedia\Thumbnails\Internal\Storage\ThumbnailTarget;
use App\Models\User;
use Aws\Command;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response as S3Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, static function (): void {
    config([
        'thumbnails.http.enabled' => true,
        'thumbnails.http.public_paths' => ['/assets' => 'probe'],
        'thumbnails.http.middleware' => [],
        'cache.default' => 'array',
    ]);
});
$app->make(Kernel::class)->bootstrap();
// Let uncaught acceptance failures set the PHP CLI exit status.
restore_exception_handler();

$mockConfig = [
    'driver' => 's3', 'region' => 'us-east-1', 'bucket' => 'thumbnails-consumer',
    'key' => 'test-key', 'secret' => 'test-secret', 'retries' => 0, 'throw' => true,
];
$allUsers = 'uri="http://acs.amazonaws.com/groups/global/AllUsers"';
$assertHeader = static function (MessageInterface $message, string $name, string $value): void {
    if ($message->getHeaderLine($name) !== $value) {
        throw new RuntimeException('Unexpected S3 header '.$name.'.');
    }
};
foreach ([
    [[], false, '', ''],
    [['visibility' => 'public'], false, 'public-read', ''],
    [['visibility' => 'public', 'options' => ['ACL' => 'bucket-owner-full-control']], false, 'bucket-owner-full-control', ''],
    [['visibility' => 'public', 'options' => ['GrantRead' => $allUsers]], false, '', $allUsers],
    [['options' => ['ACL' => 'public-read', 'GrantRead' => $allUsers, 'GrantWriteACP' => $allUsers]], true, '', ''],
] as [$config, $private, $acl, $readGrant]) {
    $handler = new MockHandler([new Result]);
    $disk = Storage::build($config + $mockConfig + ['handler' => $handler]);
    (new ThumbnailTarget($disk, 'thumbnails', $private))->publish('variant', 'png', 'complete body', '');
    $request = $handler->getLastRequest();
    $assertHeader($request, 'x-amz-acl', $acl);
    $assertHeader($request, 'x-amz-grant-read', $readGrant);
    $assertHeader($request, 'x-amz-grant-write-acp', '');
    $assertHeader($request, 'cache-control', $private ? 'private, no-store' : 'no-store');
}

$lost = new AwsException('Lost the PutObject response.', new Command('PutObject'), ['connection_error' => true]);
foreach ([
    [['ServerSideEncryption' => 'aws:kms', 'SSEKMSKeyId' => 'test-key-id', 'BucketKeyEnabled' => true], [
        'x-amz-server-side-encryption' => 'aws:kms', 'x-amz-server-side-encryption-aws-kms-key-id' => 'test-key-id',
        'x-amz-server-side-encryption-bucket-key-enabled' => 'true',
    ], []],
    [['SSECustomerAlgorithm' => 'AES256', 'SSECustomerKey' => str_repeat('K', 32)], [], [
        'x-amz-server-side-encryption-customer-algorithm' => 'AES256',
        'x-amz-server-side-encryption-customer-key' => base64_encode(str_repeat('K', 32)),
        'x-amz-server-side-encryption-customer-key-md5' => base64_encode(md5(str_repeat('K', 32), binary: true)),
    ]],
] as [$encryption, $putHeaders, $sharedHeaders]) {
    $payload = 'complete encrypted body';
    $sharedHeaders['x-amz-expected-bucket-owner'] = '123456789012';
    $handler = new MockHandler([
        static function (Command $command, RequestInterface $request) use ($assertHeader, $lost, $payload, $putHeaders, $sharedHeaders): AwsException {
            if ($command->getName() !== 'PutObject' || (string) $request->getBody() !== $payload) {
                throw new RuntimeException('S3 did not receive a single PUT with the complete body.');
            }
            foreach ($putHeaders + $sharedHeaders as $name => $value) {
                $assertHeader($request, $name, $value);
            }
            $assertHeader($request, 'x-amz-storage-class', 'STANDARD_IA');
            $assertHeader($request, 'x-amz-meta-origin', 'thumbnails');
            $assertHeader($request, 'x-amz-write-offset-bytes', '');
            $assertHeader($request, 'content-length', (string) strlen($payload));
            $assertHeader($request, 'content-type', 'image/png');
            $assertHeader($request, 'content-md5', base64_encode(md5($payload, binary: true)));
            $assertHeader($request, 'cache-control', 'no-store');

            return $lost;
        },
        static function (Command $command, RequestInterface $request) use ($assertHeader, $payload, $putHeaders, $sharedHeaders): Result {
            if ($command->getName() !== 'GetObject') {
                throw new RuntimeException('Failed PUT did not check the stored object.');
            }
            foreach ($putHeaders as $name => $value) {
                $assertHeader($request, $name, '');
            }
            foreach ($sharedHeaders as $name => $value) {
                $assertHeader($request, $name, $value);
            }

            return new Result(['Body' => Utils::streamFor($payload)]);
        },
    ]);
    $disk = Storage::build($mockConfig + ['handler' => $handler, 'options' => $encryption + [
        'ExpectedBucketOwner' => '123456789012', 'StorageClass' => 'STANDARD_IA', 'Metadata' => ['origin' => 'thumbnails'],
        'ContentType' => 'application/octet-stream', 'ContentLength' => 1, 'CacheControl' => 'public, max-age=60', 'WriteOffsetBytes' => 5,
    ]]);
    (new ThumbnailTarget($disk, 'thumbnails', false))->publish('variant', 'png', $payload, '');
    if (count($handler) !== 0) {
        throw new RuntimeException('Lost PutObject response was not reconciled by reading the object.');
    }
}

$publicTarget = new ThumbnailTarget(Storage::build($mockConfig + ['root' => 'public']), 'thumbnails', false);
$aliasedDisk = Storage::build($mockConfig + ['endpoint' => 'https://s3.us-east-1.amazonaws.com']);
foreach (['public', 'public/nested', ''] as $directory) {
    try {
        (new ThumbnailTarget($aliasedDisk, $directory, true))->assertPrivateOutside($publicTarget);
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Private thumbnails require a separate non-public output disk.') {
            throw $error;
        }

        continue;
    }

    throw new RuntimeException('Accepted an overlapping private location for the same S3 bucket through an endpoint alias.');
}
(new ThumbnailTarget($aliasedDisk, 'public-closed', true))->assertPrivateOutside($publicTarget);

// HTTP reads request one bounded stream while retaining the disk's server-side options.
ob_start();
imagepng(imagecreatetruecolor(8, 6));
$sourceBytes = ob_get_clean();
$byteLimit = strlen($sourceBytes);
$handler = new MockHandler([
    static function (Command $command, RequestInterface $request) use ($assertHeader, $sourceBytes, $byteLimit): Result {
        if ($command->getName() !== 'GetObject' || $command['@http']['stream'] !== true) {
            throw new RuntimeException('HTTP thumbnails need a single streaming S3 read.');
        }
        $assertHeader($request, 'range', 'bytes=0-'.$byteLimit);
        $assertHeader($request, 'x-amz-expected-bucket-owner', '123456789012');
        $assertHeader($request, 'x-amz-server-side-encryption-customer-algorithm', 'AES256');
        $assertHeader($request, 'x-amz-server-side-encryption-customer-key', base64_encode(str_repeat('K', 32)));

        return new Result([
            'Body' => Utils::streamFor($sourceBytes),
            'ContentLength' => $byteLimit,
            'ContentRange' => 'bytes 0-'.($byteLimit - 1).'/'.$byteLimit,
            '@metadata' => ['statusCode' => 206],
        ]);
    },
    new AwsException('Missing key.', new Command('GetObject'), ['response' => new S3Response(404), 'code' => 'NoSuchKey']),
    new AwsException('Missing bucket.', new Command('GetObject'), ['response' => new S3Response(404), 'code' => 'NoSuchBucket']),
]);
Storage::set('probe', Storage::build($mockConfig + ['handler' => $handler, 'options' => [
    'SSECustomerAlgorithm' => 'AES256',
    'SSECustomerKey' => str_repeat('K', 32),
    'ExpectedBucketOwner' => '123456789012',
    '@http' => ['stream' => false],
]]));
Storage::fake('http-probe-output');
config([
    'thumbnails.disk' => 'http-probe-output',
    'thumbnails.public_source_disks' => ['probe'],
    'thumbnails.http.max_source_bytes' => $byteLimit,
]);
$kernel = $app->make(HttpKernel::class);
foreach (['image.png' => 200, 'missing.png' => 404, 'unavailable.png' => 503] as $path => $status) {
    $request = Request::create('/thumbnails?src=/assets/'.$path.'&w=4');
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    if ($response->getStatusCode() !== $status) {
        throw new RuntimeException("Unexpected bounded HTTP response from S3 for $path.");
    }
}
if (count($handler) !== 0) {
    throw new RuntimeException('HTTP thumbnails should perform one streaming GetObject per request.');
}
Storage::forgetDisk('probe');

// The optional network acceptance test uses an isolated prefix in a disposable S3 bucket.
$url = getenv('THUMBNAILS_PROBE_S3_URL');
if ($url === false) {
    return;
}
$publicUrl = getenv('THUMBNAILS_PROBE_S3_PUBLIC_URL');
[$key, $secret] = explode(':', getenv('THUMBNAILS_PROBE_S3_CREDENTIALS'), 2);
$bucket = basename($url);
$prefix = 'thumbnail-consumer-'.bin2hex(random_bytes(6));
config([
    'filesystems.disks.probe' => [
        'driver' => 's3', 'region' => getenv('THUMBNAILS_PROBE_S3_REGION') ?: 'us-east-1',
        'bucket' => $bucket, 'endpoint' => dirname($url), 'use_path_style_endpoint' => true,
        'key' => $key, 'secret' => $secret, 'root' => $prefix, 'throw' => true,
        'url' => $publicUrl ?: null,
    ],
    'thumbnails.disk' => 'probe',
    'thumbnails.public_source_disks' => ['probe'],
    'thumbnails.state_directory' => sys_get_temp_dir().'/'.$prefix.'-state',
]);
$disk = Storage::disk('probe');
$source = tempnam(sys_get_temp_dir(), 's3-image');
try {
    $image = imagecreatetruecolor(8, 6);
    imagefill($image, 0, 0, 0x5577BB);
    imagepng($image, $source);
    $media = (new Media)->newFromBuilder(['id' => 98, 'disk' => 'probe', 'model_type' => User::class, 'file_name' => 'image.png']);
    $disk->put($media->getPathRelativeToRoot(), file_get_contents($source));
    $disk->put('oversized.png', file_get_contents($source).str_repeat('x', 1024));
    $disk->put('empty.png', '');
    config(['thumbnails.http.max_source_bytes' => filesize($source)]);
    $bytes = thumb($source)->width(4)->bytes();
    if (! is_string($bytes) || thumb($media)->width(4)->bytes() !== $bytes
        || thumb($media->getPathRelativeToRoot(), 'w=4', disk: 'probe')->bytes() !== $bytes) {
        throw new RuntimeException('S3 Media, direct disk and local input produced different bytes.');
    }

    $public = thumb($media->getPathRelativeToRoot(), 'w=4', disk: 'probe');
    $url = $public->url();
    $files = $disk->files('thumbnails');
    if (! is_string($url) || count($files) !== 1 || $disk->get($files[0]) !== $bytes
        || $public->url(refresh: true) !== $url || $disk->files('thumbnails') !== $files) {
        throw new RuntimeException('Failed to publish and reuse the S3 variant.');
    }
    $kernel = $app->make(HttpKernel::class);
    foreach ([$media->getPathRelativeToRoot() => 200, 'absent.png' => 404, 'oversized.png' => 422, 'empty.png' => 422, $files[0] => 404] as $path => $status) {
        $request = Request::create('/thumbnails?'.http_build_query(['src' => '/assets/'.$path, 'w' => 4]));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        if ($response->getStatusCode() !== $status || ($status === 200 && $response->getContent() !== $bytes)) {
            throw new RuntimeException("Unexpected HTTP response for the S3 source $path.");
        }
    }
    if ($publicUrl !== false) {
        $response = (new Client)->get($url);
        $assertHeader($response, 'cache-control', 'no-store');
        $assertHeader($response, 'content-type', 'image/'.config('thumbnails.format'));
        if ($response->getStatusCode() !== 200 || (string) $response->getBody() !== $bytes) {
            throw new RuntimeException('Anonymous GET did not return the complete public S3 thumbnail.');
        }
    }
} finally {
    $disk->delete(['oversized.png', 'empty.png']);
    $disk->deleteDirectory('98');
    $disk->deleteDirectory('thumbnails');
    unlink($source);
}
