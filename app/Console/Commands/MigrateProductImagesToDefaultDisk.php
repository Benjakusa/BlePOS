<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

#[Signature('products:migrate-images-to-default {--dry-run : Report files that would be copied without writing them}')]
#[Description('Copy existing product images from the public disk to the configured default filesystem disk.')]
class MigrateProductImagesToDefaultDisk extends Command
{
    public function handle(): int
    {
        $source = Storage::disk('public');
        $targetDiskName = (string) config('filesystems.default');
        $targetDriver = config("filesystems.disks.{$targetDiskName}.driver");

        if ($targetDriver !== 's3') {
            $this->components->error("Default disk '{$targetDiskName}' is not S3. Run this migration in the production environment where FILESYSTEM_DISK=s3.");

            return self::FAILURE;
        }

        $target = Storage::disk($targetDiskName);
        $dryRun = (bool) $this->option('dry-run');
        $copied = 0;
        $alreadyPresent = 0;
        $missing = 0;
        $failed = 0;

        $this->components->info("Migrating product images from public to {$targetDiskName}".($dryRun ? ' (dry run).' : '.'));

        Product::withoutGlobalScopes()
            ->whereNotNull('image_path')
            ->where('image_path', '!=', '')
            ->select(['id', 'image_path'])
            ->chunkById(100, function ($products) use ($source, $target, $dryRun, &$copied, &$alreadyPresent, &$missing, &$failed): void {
                foreach ($products as $product) {
                    $path = (string) $product->image_path;

                    try {
                        if ($target->exists($path)) {
                            $alreadyPresent++;
                            continue;
                        }

                        if (! $source->exists($path)) {
                            $this->components->warn("Product {$product->id}: source image is missing.");
                            $missing++;
                            continue;
                        }

                        if ($dryRun) {
                            $copied++;
                            continue;
                        }

                        $stream = $source->readStream($path);
                        if (! is_resource($stream)) {
                            throw new \RuntimeException('Could not read the source image.');
                        }

                        try {
                            if (! $target->writeStream($path, $stream) || ! $target->exists($path)) {
                                throw new \RuntimeException('The destination image could not be verified.');
                            }
                        } finally {
                            fclose($stream);
                        }

                        $copied++;
                    } catch (Throwable $exception) {
                        report($exception);
                        $this->components->error("Product {$product->id}: image copy failed.");
                        $failed++;
                    }
                }
            });

        $this->components->info("Copied/would copy: {$copied}; already present: {$alreadyPresent}; missing at source: {$missing}; failed: {$failed}.");

        return $missing > 0 || $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
