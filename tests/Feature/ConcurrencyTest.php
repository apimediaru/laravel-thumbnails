<?php

use ApiMedia\Thumbnails\Tests\Support\PortraitFixture;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

it('renders once when two independent thumbnail processes miss at the same time', function (): void {
    $directory = sys_get_temp_dir().'/thumbnail-concurrency-'.bin2hex(random_bytes(8));
    File::makeDirectory($directory);
    PortraitFixture::write($directory.'/original.png', 150);

    $worker = <<<'PHP_WORKER'
        require 'vendor/autoload.php';

        use ApiMedia\Thumbnails\ImageRenderer;
        use ApiMedia\Thumbnails\Recipe;
        use ApiMedia\Thumbnails\RenderLimits;
        use ApiMedia\Thumbnails\SourceImage;
        use ApiMedia\Thumbnails\ThumbnailStore;
        use Illuminate\Config\Repository;
        use Illuminate\Filesystem\FilesystemServiceProvider;
        use Illuminate\Foundation\Application;
        use Illuminate\Support\Facades\Facade;

        $directory = $argv[1];
        $app = new Application(getcwd());
        $app->instance('config', new Repository([
            'filesystems.disks.output' => ['driver' => 'local', 'root' => $directory.'/output'],
            'thumbnails.disk' => 'output',
            'thumbnails.directory' => 'variants',
            'thumbnails.state_directory' => $directory.'/state',
        ]));
        Facade::setFacadeApplication($app);
        $app->register(FilesystemServiceProvider::class);

        $renderer = new class(isset($argv[2])) extends ImageRenderer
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
        if (isset($argv[2])) {
            $locks = glob($directory.'/state/*/*.lock');
            if (count($locks) !== 1 || ! ($lock = fopen($locks[0], 'r')) || flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('The rendering process must hold the family lock.');
            }
            fclose($lock);
            echo "contended\n";
        }
        $source = SourceImage::from($directory.'/original.png');
        $result = (new ThumbnailStore($renderer))->materialize($source, Recipe::normalize('w=100&format=png'));
        echo hash('sha256', $result->bytes())."\n";
        PHP_WORKER;

    $continue = new InputStream;
    $encoder = new Process([PHP_BINARY, '-r', $worker, $directory], input: $continue, timeout: 10);
    $competitor = new Process([PHP_BINARY, '-r', $worker, $directory, 'competitor'], timeout: 10);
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
        expect($encoder->getOutput())->toBe("encoding\n$digest\n")
            ->and($competitor->getOutput())->toBe("contended\n$digest\n");
    } finally {
        $encoder->stop();
        $competitor->stop();
        File::deleteDirectory($directory);
    }
});
