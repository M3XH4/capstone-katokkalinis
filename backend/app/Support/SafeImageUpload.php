<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SafeImageUpload
{
    public const MAX_BYTES = 5 * 1024 * 1024; // 5 MB

    private const ALLOWED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * Validate and store an uploaded image file safely without trusting client extensions.
     *
     * @throws ValidationException
     */
    public static function storeUploadedFile(UploadedFile $file, string $directory, string $prefix, string $fieldName = 'image'): string
    {
        if (!$file->isValid()) {
            throw ValidationException::withMessages([
                $fieldName => ['The uploaded file is corrupted or incomplete.'],
            ]);
        }

        if ($file->getSize() > self::MAX_BYTES) {
            throw ValidationException::withMessages([
                $fieldName => ['Image file must not exceed 5 MB.'],
            ]);
        }

        $realMime = $file->getMimeType();
        if (!$realMime || !isset(self::ALLOWED_MIMES[$realMime])) {
            throw ValidationException::withMessages([
                $fieldName => ['Only JPEG, PNG, and WEBP images are allowed.'],
            ]);
        }

        $contents = @file_get_contents($file->getRealPath());
        if ($contents === false || @getimagesizefromstring($contents) === false) {
            throw ValidationException::withMessages([
                $fieldName => ['Uploaded file is not a valid image.'],
            ]);
        }

        $ext = self::ALLOWED_MIMES[$realMime];
        $fileName = $prefix . '_' . time() . '_' . Str::random(10) . '.' . $ext;
        $path = $file->storeAs($directory, $fileName, 'public');

        return '/storage/' . $path;
    }

    /**
     * Validate and store a base64 data:image/... string safely.
     *
     * @throws ValidationException
     */
    public static function storeBase64Image(string $rawDataUri, string $directory, string $prefix, string $fieldName = 'image'): string
    {
        if (!preg_match('/^data:image\/(jpeg|jpg|png|webp);base64,/i', $rawDataUri)) {
            throw ValidationException::withMessages([
                $fieldName => ['Only JPEG, PNG, and WEBP base64 images are allowed.'],
            ]);
        }

        $base64Data = substr($rawDataUri, strpos($rawDataUri, ',') + 1);
        $decoded = base64_decode($base64Data, true);

        if ($decoded === false || strlen($decoded) === 0) {
            throw ValidationException::withMessages([
                $fieldName => ['Invalid base64 image payload.'],
            ]);
        }

        if (strlen($decoded) > self::MAX_BYTES) {
            throw ValidationException::withMessages([
                $fieldName => ['Image payload must not exceed 5 MB.'],
            ]);
        }

        $imgInfo = @getimagesizefromstring($decoded);
        if ($imgInfo === false || empty($imgInfo['mime']) || !isset(self::ALLOWED_MIMES[$imgInfo['mime']])) {
            throw ValidationException::withMessages([
                $fieldName => ['Decoded image data is invalid or uses an unsupported image format.'],
            ]);
        }

        $ext = self::ALLOWED_MIMES[$imgInfo['mime']];
        $fileName = $prefix . '_' . time() . '_' . Str::random(10) . '.' . $ext;
        Storage::disk('public')->put($directory . '/' . $fileName, $decoded);

        return '/storage/' . $directory . '/' . $fileName;
    }

    /**
     * Validate an external or local storage URL (http/https or /storage/ only).
     */
    public static function sanitizeImageUrl(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        if (str_starts_with($trimmed, '/storage/') && !str_contains($trimmed, '..')) {
            return $trimmed;
        }
        if (filter_var($trimmed, FILTER_VALIDATE_URL)) {
            $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
            if (in_array($scheme, ['http', 'https'], true)) {
                return $trimmed;
            }
        }
        return null;
    }
}
