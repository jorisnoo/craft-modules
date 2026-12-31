<?php

namespace Noo\CraftModules\formie;

use craft\base\FsInterface;
use craft\fs\Local;
use craft\fs\Temp;
use craft\helpers\FileHelper;
use craft\web\Application;
use RuntimeException;

/** Keep even partially written files out of visitor storage. */
final class CheckStorage
{
    private string $directory;

    /** @var resource */
    private $lock;

    /** @var list<callable> */
    private array $restore = [];

    public function __construct(private readonly string $root)
    {
        FileHelper::createDirectory($root, 0700);
        $this->directory = $root.'/run-'.bin2hex(random_bytes(16));
        $this->lock = fopen($this->directory.'.lock', 'x');
        if (! $this->lock || ! flock($this->lock, LOCK_EX | LOCK_NB) || ! is_file($this->directory.'.lock')) {
            throw new RuntimeException('Could not reserve Formie check storage.');
        }
    }

    public function isolate(Application $app): void
    {
        $temp = $app->getAssets()->getTempAssetUploadFs();
        if (! $temp instanceof Temp) {
            throw new RuntimeException('Formie checks require Craft’s private local temporary filesystem.');
        }

        // Craft makes image inspection copies under runtime/temp, outside both upload volumes.
        $runtime = $app->getRuntimePath();
        $path = $temp->path;
        $this->restore[] = static fn () => $app->setRuntimePath($runtime);
        $this->restore[] = static fn () => $temp->path = $path;
        FileHelper::createDirectory($this->directory.'/runtime', 0700);
        $app->setRuntimePath($this->directory.'/runtime');
        $temp->path = $this->directory.'/temp';

        foreach ($app->getVolumes()->getAllVolumes() as $volume) {
            $original = $volume->getFs();
            $this->restore[] = static fn () => $volume->setFs($original);
            $volume->setFs(new class($original, $this->directory.'/'.$volume->id) extends Local
            {
                public function __construct(private readonly FsInterface $original, string $path)
                {
                    parent::__construct(['path' => $path, 'hasUrls' => false]);
                }

                public function fileExists(string $path): bool
                {
                    // Formie checks for collisions before choosing the filename Craft persists.
                    // Only existence checks may reach the original. All file I/O stays local.
                    return parent::fileExists($path) || $this->original->fileExists($path);
                }
            });
        }
    }

    public function close(): void
    {
        try {
            foreach ($this->restore as $restore) {
                $restore();
            }
            self::remove($this->directory);
        } finally {
            fclose($this->lock);
        }

        $this->removeAbandonedRuns();
    }

    // A terminated worker releases its lock even if PHP shutdown handlers never ran.
    private function removeAbandonedRuns(): void
    {
        $locks = glob($this->root.'/run-*.lock');
        if ($locks === false) {
            throw new RuntimeException('Could not inspect Formie check storage.');
        }

        foreach ($locks as $path) {
            if (! preg_match('/^run-[a-f0-9]{32}\.lock$/D', basename($path)) || is_link($path)) {
                continue;
            }

            $lock = @fopen($path, 'r');
            if (! $lock) {
                if (is_file($path)) {
                    throw new RuntimeException('Could not inspect Formie check storage.');
                }

                continue;
            }

            try {
                if (flock($lock, LOCK_EX | LOCK_NB) && is_file($path)) {
                    self::remove(substr($path, 0, -5));
                }
            } finally {
                fclose($lock);
            }
        }
    }

    private static function remove(string $directory): void
    {
        FileHelper::removeDirectory($directory);
        if (file_exists($directory) || ! unlink($directory.'.lock')) {
            throw new RuntimeException('Could not remove Formie check storage.');
        }
    }
}
