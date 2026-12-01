<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    $this->probeDirectory = sys_get_temp_dir().'/thumbnail-probe-'.bin2hex(random_bytes(8));
    File::makeDirectory($this->probeDirectory);
});

afterEach(function (): void {
    File::deleteDirectory($this->probeDirectory);
});

it('identifies local bytes with one original read even on a hit', function (): void {
    $disk = Storage::build(['driver' => 'local', 'root' => $this->probeDirectory, 'throw' => true]);
    $original = $disk->path('original');
    $reads = 0;
    $encodes = 0;
    $variant = function () use ($disk, &$reads, &$encodes): string {
        $reads++;
        $stream = $disk->readStream('original');
        expect(is_resource($stream))->toBeTrue();
        try {
            $snapshot = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        $key = hash('sha256', $snapshot);
        if (! $disk->exists($key)) {
            $encodes++;
            $disk->put($key, $snapshot);
        }

        return $key;
    };

    foreach (['AAAA', 'AAAA', 'BBBB'] as $bytes) {
        $disk->put('original', $bytes);
        touch($original, 1700000000);
        clearstatcache(true, $original);
        expect(filesize($original))->toBe(4)
            ->and(filemtime($original))->toBe(1700000000)
            ->and($variant())->toBe(hash('sha256', $bytes));
    }

    expect($reads)->toBe(3)->and($encodes)->toBe(2);
});

it('holds a local snapshot across rename and can observe a mixed in-place write', function (): void {
    $original = "$this->probeDirectory/original";
    $candidate = "$this->probeDirectory/candidate";
    $first = str_repeat('A', 32768);
    $second = str_repeat('B', 32768);
    File::put($original, $first);
    File::put($candidate, $second);

    $stream = fopen($original, 'rb');
    $start = fread($stream, 16384);
    rename($candidate, $original);
    expect($start.stream_get_contents($stream))->toBe($first)
        ->and(File::get($original))->toBe($second);
    fclose($stream);

    touch($original, 1700000000);
    $stream = fopen($original, 'rb');
    $start = fread($stream, 16384);
    File::put($original, $first);
    touch($original, 1700000000);
    clearstatcache(true, $original);

    expect($start.stream_get_contents($stream))->toBe(str_repeat('B', 16384).str_repeat('A', 16384))
        ->and(filesize($original))->toBe(32768)
        ->and(filemtime($original))->toBe(1700000000);
    fclose($stream);
});

it('serializes competing misses and only exposes a complete local result', function (): void {
    $worker = <<<'WORKER'
        $directory = $argv[1];
        $lock = fopen("$directory/recipe.lock", 'c');
        if (isset($argv[2])) {
            if (flock($lock, LOCK_EX | LOCK_NB)) {
                exit(3);
            }
            echo "contended\n";
        }
        flock($lock, LOCK_EX);
        if (is_file("$directory/variant")) {
            echo "hit\n";
            exit;
        }

        file_put_contents("$directory/staged", 'start');
        echo "encoding\n";
        fgets(STDIN);
        file_put_contents("$directory/staged", 'end', FILE_APPEND);
        rename("$directory/staged", "$directory/variant");
        WORKER;

    $continue = new InputStream;
    $encoder = new Process([PHP_BINARY, '-r', $worker, $this->probeDirectory], input: $continue);
    $competitor = new Process([PHP_BINARY, '-r', $worker, $this->probeDirectory, 'second']);

    try {
        $encoder->start();
        expect($encoder->waitUntil(fn (string $type, string $output): bool => str_contains($output, "encoding\n")))->toBeTrue();

        $competitor->start();
        expect($competitor->waitUntil(fn (string $type, string $output): bool => str_contains($output, "contended\n")))->toBeTrue();
        expect(File::missing("$this->probeDirectory/variant"))->toBeTrue();

        $continue->write("publish\n");
        $continue->close();
        expect($encoder->wait())->toBe(0)
            ->and($competitor->wait())->toBe(0)
            ->and($competitor->getOutput())->toBe("contended\nhit\n")
            ->and(File::get("$this->probeDirectory/variant"))->toBe('startend');
    } finally {
        $encoder->stop();
        $competitor->stop();
    }
});

it('keeps the previous complete bytes and last successful key on a failed local refresh', function (): void {
    $family = "$this->probeDirectory/latest";
    $variant = "$this->probeDirectory/first";
    $temporary = "$this->probeDirectory/staged";

    File::put($variant, 'complete first');
    File::put($family, basename($variant));
    File::put($temporary, 'incomplete candidate');
    File::delete($temporary);

    expect(File::get($this->probeDirectory.'/'.File::get($family)))->toBe('complete first');

    File::put($temporary, 'complete second');
    rename($temporary, "$this->probeDirectory/second");
    expect(File::get($this->probeDirectory.'/'.File::get($family)))->toBe('complete first');

    File::put($temporary, 'second');
    rename($temporary, $family);
    expect(File::get($this->probeDirectory.'/'.File::get($family)))->toBe('complete second');
});

it('checks snapshots, replacement and cache metadata through the S3 protocol', function (): void {
    $endpoint = getenv('THUMBNAILS_PROBE_S3_URL');
    if (! $endpoint) {
        $this->markTestSkipped('Set THUMBNAILS_PROBE_S3_URL to a disposable bucket URL to run the S3 probe.');
    }

    $url = rtrim($endpoint, '/').'/probe-'.bin2hex(random_bytes(8));
    $credentials = getenv('THUMBNAILS_PROBE_S3_CREDENTIALS');
    expect(is_string($credentials))->toBeTrue();
    $region = getenv('THUMBNAILS_PROBE_S3_REGION') ?: 'us-east-1';
    $request = fn (array $options = [], ?string $input = null): Process => new Process(
        ['curl', '--silent', '--show-error', '--include', '--max-time', '15',
            '--aws-sigv4', "aws:amz:$region:s3", '--user', $credentials, ...$options, $url],
        input: $input,
    );
    $response = function (Process $process): array {
        expect($process->wait())->toBe(0);

        return explode("\r\n\r\n", $process->getOutput(), 2);
    };
    $put = function (string $bytes, array $headers = []) use ($request, $response): string {
        $process = $request(['--request', 'PUT', '--header', 'Expect:', '--header', 'Cache-Control: no-store',
            ...$headers, '--data-binary', '@-'], $bytes);
        $process->start();

        return $response($process)[0];
    };
    $get = function () use ($request, $response): array {
        $process = $request();
        $process->start();

        return $response($process);
    };

    $first = str_repeat('A', 24576);
    $replacement = str_repeat('B', 24576);
    $slowReader = null;
    try {
        // S3 controls Last-Modified. Repeat the three small PUTs if they straddle a second.
        $sameSecond = getenv('THUMBNAILS_PROBE_S3_SAME_SECOND') === '1';
        for ($attempts = 0; $attempts < ($sameSecond ? 5 : 1); $attempts++) {
            $modificationTimes = [];
            $distinctHashes = [];
            foreach ([$first, $first, $replacement] as $bytes) {
                expect($put($bytes))->toMatch('~^HTTP/\S+ 200\b~');
                [$headers, $snapshot] = $get();
                expect($headers)->toMatch('/content-length: 24576/i')
                    ->toMatch('/cache-control: no-store/i')
                    ->and($snapshot)->toBe($bytes);
                preg_match('/last-modified: ([^\r\n]+)/i', $headers, $timestamp);
                expect($timestamp)->toHaveCount(2);
                $modificationTimes[] = $timestamp[1];
                $distinctHashes[hash('sha256', $snapshot)] = true;
            }

            if (count(array_unique($modificationTimes)) === 1) {
                break;
            }
        }
        if ($sameSecond) {
            expect(array_unique($modificationTimes))->toHaveCount(1);
        }
        expect($distinctHashes)->toHaveCount(2);

        $slowReader = $request(['--limit-rate', '8k']);
        $slowReader->start();
        expect($slowReader->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'BBBB')))->toBeTrue();
        expect($put($first))->toMatch('~^HTTP/\S+ 200\b~');
        expect($get()[1])->toBe($first)
            ->and($response($slowReader)[1])->toBe($replacement);

        $invalidChecksum = base64_encode(md5($first, binary: true));
        expect($put($replacement, ['--header', "Content-MD5: $invalidChecksum"]))->toMatch('~^HTTP/\S+ 400\b~')
            ->and($get()[1])->toBe($first);
    } finally {
        $slowReader?->stop();
        $request(['--request', 'DELETE'])->run();
    }
});
