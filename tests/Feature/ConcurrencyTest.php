<?php

use ApiMedia\Thumbnails\Tests\Support\PortraitFixture;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

it('allows one publication when two independent thumbnail processes compete', function (bool $competeForQuota): void {
    $directory = sys_get_temp_dir().'/thumbnail-concurrency-'.bin2hex(random_bytes(8));
    File::makeDirectory($directory);
    PortraitFixture::write($directory.'/original.png', 150);

    $worker = <<<'PHP_WORKER'
        require 'vendor/autoload.php';

        use ApiMedia\Thumbnails\Internal\Rendering\ImageRenderer;
        use ApiMedia\Thumbnails\Internal\Rendering\Recipe;
        use ApiMedia\Thumbnails\Internal\Rendering\RenderLimits;
        use ApiMedia\Thumbnails\Internal\Storage\SourceImage;
        use ApiMedia\Thumbnails\Internal\Storage\ThumbnailStore;
        use ApiMedia\Thumbnails\Internal\Storage\VariantLimitExceeded;
        use Illuminate\Config\Repository;
        use Illuminate\Filesystem\FilesystemServiceProvider;
        use Illuminate\Foundation\Application;
        use Illuminate\Support\Facades\Facade;

        $directory = $argv[1];
        $competeForQuota = $argv[2] === 'quota';
        $competitor = isset($argv[3]);
        $app = new Application(getcwd());
        $app->instance('config', new Repository([
            'filesystems.disks.output' => ['driver' => 'local', 'root' => $directory.'/output'],
            'thumbnails.disk' => 'output',
            'thumbnails.directory' => 'variants',
            'thumbnails.state_directory' => $directory.'/state',
        ]));
        Facade::setFacadeApplication($app);
        $app->register(FilesystemServiceProvider::class);

        $renderer = new class($competitor) extends ImageRenderer
        {
            public function __construct(private bool $competitor) {}

            public function render(string $path, array $recipe, ?string $logo = null, ?RenderLimits $limits = null): string
            {
                echo "encoding\n";
                if (! $this->competitor && fgets(STDIN) === false) {
                    throw new RuntimeException('The first process was not released.');
                }

                return parent::render($path, $recipe, $logo, $limits);
            }
        };
        if ($competitor) {
            $lockType = $competeForQuota ? 'original' : 'family';
            $locks = glob($directory.'/state/'.$lockType.'-*.lock');
            if (count($locks) !== 1 || ! ($lock = fopen($locks[0], 'r')) || flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('The rendering process must hold the '.$lockType.' lock.');
            }
            fclose($lock);
            echo "contended\n";
        }
        $source = SourceImage::from($directory.'/original.png');
        $width = $competitor && $competeForQuota ? 200 : 100;
        try {
            $result = (new ThumbnailStore($renderer))->materialize(
                $source, Recipe::normalize("w=$width&format=png"), maxVariants: $competeForQuota ? 1 : null,
            );
            echo hash('sha256', $result->bytes())."\n";
        } catch (VariantLimitExceeded) {
            echo "quota exceeded\n";
        }
        PHP_WORKER;

    $continue = new InputStream;
    $args = [PHP_BINARY, '-r', $worker, $directory, $competeForQuota ? 'quota' : 'family'];
    $encoder = new Process($args, input: $continue, timeout: 10);
    $competitor = new Process([...$args, 'competitor'], timeout: 10);
    try {
        $encoder->start();
        expect($encoder->waitUntil(fn (string $type, string $output): bool => str_contains($output, "encoding\n")))->toBeTrue();

        $competitor->start();
        expect($competitor->waitUntil(fn (string $type, string $output): bool => str_contains($output, "contended\n")))->toBeTrue();
        expect(glob($directory.'/output/variants/*'))->toBe([]);

        $continue->write("publish\n");
        $continue->close();
        expect($encoder->wait())->toBe(0)->and($competitor->wait())->toBe(0);
        $files = glob($directory.'/output/variants/*.png');
        expect($files)->toHaveCount(1)->and(getimagesize($files[0])[0])->toBe(100);
        $digest = hash_file('sha256', $files[0]);
        $expected = $competeForQuota ? 'quota exceeded' : $digest;
        expect($encoder->getOutput())->toBe("encoding\n$digest\n")
            ->and($competitor->getOutput())->toBe("contended\n$expected\n");
    } finally {
        $encoder->stop();
        $competitor->stop();
        File::deleteDirectory($directory);
    }
})->with([false, true]);
