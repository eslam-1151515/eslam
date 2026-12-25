<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ImageCompressionService
{
    /**
     * Store and compress uploaded image automatically if GD library is available,
     * otherwise store normally with clean file paths.
     */
    public static function compressAndStore(UploadedFile $file, string $folder, string $disk = 'public', int $maxWidth = 1600, int $quality = 82): string
    {
        // Check if GD extension is available for compression
        if (extension_loaded('gd')) {
            try {
                $imageInfo = getimagesize($file->getRealPath());
                if ($imageInfo !== false) {
                    $mime = $imageInfo['mime'];
                    $width = $imageInfo[0];
                    $height = $imageInfo[1];

                    // Create image resource based on mime type
                    $srcImage = match ($mime) {
                        'image/jpeg', 'image/jpg' => imagecreatefromjpeg($file->getRealPath()),
                        'image/png' => imagecreatefrompng($file->getRealPath()),
                        'image/webp' => imagecreatefromwebp($file->getRealPath()),
                        default => null,
                    };

                    if ($srcImage) {
                        // Calculate new dimensions if image exceeds maxWidth
                        if ($width > $maxWidth) {
                            $newWidth = $maxWidth;
                            $newHeight = (int) round(($height / $width) * $newWidth);
                        } else {
                            $newWidth = $width;
                            $newHeight = $height;
                        }

                        $dstImage = imagecreatetruecolor($newWidth, $newHeight);

                        // Preserve alpha transparency for PNG / WebP
                        if ($mime === 'image/png' || $mime === 'image/webp') {
                            imagealphablending($dstImage, false);
                            imagesavealpha($dstImage, true);
                        }

                        imagecopyresampled($dstImage, $srcImage, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

                        // Generate unique target filename
                        $extension = strtolower($file->getClientOriginalExtension());
                        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'])) {
                            $extension = 'jpg';
                        }
                        $filename = uniqid('img_', true) . '.' . $extension;
                        $relativePath = trim($folder, '/') . '/' . $filename;

                        ob_start();
                        match ($extension) {
                            'png' => imagepng($dstImage, null, 7),
                            'webp' => imagewebp($dstImage, null, $quality),
                            default => imagejpeg($dstImage, null, $quality),
                        };
                        $imageData = ob_get_clean();

                        imagedestroy($srcImage);
                        imagedestroy($dstImage);

                        $stored = Storage::disk($disk)->put($relativePath, $imageData);
                        if (!$stored || !Storage::disk($disk)->exists($relativePath)) {
                            Log::error('[ImageCompressionService] Failed to write compressed image to disk.', [
                                'disk' => $disk,
                                'path' => $relativePath,
                            ]);
                            throw new \RuntimeException("فشل حفظ الصورة في مسار التخزين: {$relativePath}");
                        }

                        return $relativePath;
                    }
                }
            } catch (\RuntimeException $e) {
                throw $e;
            } catch (\Throwable $e) {
                Log::warning('[ImageCompressionService] GD compression failed, falling back to raw store.', [
                    'folder' => $folder,
                    'error' => $e->getMessage(),
                ]);
                // Fallback to normal store on compression error
            }
        }

        // Standard Laravel file store fallback
        $storedPath = $file->store($folder, $disk);
        if (!$storedPath) {
            Log::error('[ImageCompressionService] Failed to store raw uploaded image.', [
                'disk' => $disk,
                'folder' => $folder,
            ]);
            throw new \RuntimeException("فشل رفع وحفظ الصورة في المجلد: {$folder}");
        }

        return $storedPath;
    }
}
