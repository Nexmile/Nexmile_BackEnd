<?php

namespace App\Services\Media;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Every image on the platform, stored and served through one class.
 *
 * Two disks, chosen from the first segment of the path and never by the
 * caller:
 *
 *   public  food photography — dish images, storefront pictures, banners,
 *           cuisine tiles. Plain, stable URLs a phone and a CDN can cache.
 *   private everything else — a photograph of a customer's front door, their
 *           profile photo. Signed, expiring URLs.
 *
 * `media.public_prefixes` is an allowlist and the default is deny, because
 * this one class handles both and the consequence of getting it the wrong way
 * round is publishing where a named customer lives.
 */
class ImageService
{
    /**
     * Attach a photo to a model column, replacing whatever was there.
     *
     * The old object is deleted only after the new path is committed. A failed
     * write leaves the record with its previous photo rather than none.
     */
    /**
     * Store a file and return its path, without touching a record.
     *
     * For the case where the record cannot exist until the file does — a
     * banner created with an empty path and filled in afterwards survives a
     * failed upload as a permanent blank.
     */
    public function store(string $directory, UploadedFile $file, ?string $variant = null): string
    {
        return $this->write($directory, $file, $variant);
    }

    public function attach(Model $model, string $column, string $directory, UploadedFile $file, ?string $variant = null): Model
    {
        $previous = $model->getAttribute($column);

        $path = $this->write($directory, $file, $variant);

        $model->forceFill([$column => $path])->save();

        $this->deleteObject($previous);

        return $model;
    }

    /**
     * Resize, then store.
     *
     * One place, so an upload cannot reach the bucket at its original size
     * by arriving through a route somebody added later.
     *
     * `$variant` names the settings to use and defaults to the directory,
     * which is right almost everywhere — `menu/41` finds the menu settings.
     * It is passed explicitly where a directory holds two different kinds of
     * image: a logo and a storefront photo share a folder and are shown at
     * very different sizes.
     */
    protected function write(string $directory, UploadedFile $file, ?string $variant = null): string
    {
        $optimised = app(ImageOptimiser::class)->optimise($file, $variant ?? $directory);

        // A random name, not the uploaded one: user-supplied filenames can
        // carry path separators and a second extension.
        $path = trim($directory, '/').'/'.Str::uuid()->toString().'.'.$optimised['extension'];

        /*
         * `put` returns false when the write fails — a bucket permission, a
         * full disk, a network blip. Writing that straight to a column left
         * the record pointing at nothing and reporting success, which is how
         * banners reached the app with a null image_url and no error anywhere.
         */
        $public = $this->isPublic($path);

        $written = Storage::disk($public ? $this->publicDisk() : $this->disk())
            ->put($path, $optimised['contents'], $public ? 'public' : 'private');

        if ($written === false) {
            throw new RuntimeException("Could not store the uploaded file in {$directory}.");
        }

        return $path;
    }

    public function detach(Model $model, string $column): Model
    {
        $previous = $model->getAttribute($column);

        $model->forceFill([$column => null])->save();

        $this->deleteObject($previous);

        return $model;
    }

    /**
     * Delete the stored object without touching a record.
     *
     * For when the record is being deleted too. detach() nulls the column
     * first, which is pointless before a DELETE and outright breaks where the
     * column is NOT NULL — banners.image_path is, because a banner without an
     * image is not a banner.
     */
    public function purge(?string $path): void
    {
        $this->deleteObject($path);
    }

    /**
     * A signed, expiring link. Null when there is no photo — the apps show a
     * placeholder rather than a broken image.
     *
     * `$ttlMinutes` overrides the default lifetime for the objects that need a
     * shorter one. A door photo is the case this exists for: see
     * `media.door_url_ttl_minutes`.
     */
    public function url(?string $path, ?int $ttlMinutes = null): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        /*
         * A public object gets a plain, stable URL. That is the whole point:
         * a signed URL carries a signature that changes every second, so the
         * phone treats each one as a new image and downloads it again.
         */
        if ($this->isPublic($path)) {
            return Storage::disk($this->publicDisk())->url($path);
        }

        return Storage::disk($this->disk())->temporaryUrl(
            $path,
            now()->addMinutes($ttlMinutes ?? config('media.url_ttl_minutes')),
        );
    }

    /**
     * A link to a photo of somebody's front door.
     *
     * Its own method rather than a TTL passed at each call site, so the two
     * places that hand this photo out — the customer's address book and the
     * assigned rider's delivery screen — cannot drift to different lifetimes.
     */
    public function doorUrl(?string $path): ?string
    {
        return $this->url($path, (int) config('media.door_url_ttl_minutes'));
    }

    /**
     * Validation for a banner, which may animate.
     *
     * Spelled out rather than leaning on Laravel's `image` rule: that rule
     * also admits SVG, which is a document that can carry script, and this is
     * the one upload whose output is rendered full-bleed on every customer's
     * home screen.
     *
     * @return array<int, mixed>
     */
    public static function bannerRules(bool $required = true): array
    {
        return [
            $required ? 'required' : 'sometimes',
            'file',
            'mimes:'.implode(',', config('media.banner_mimes')),
            'max:'.config('media.max_size_kb'),
        ];
    }

    /**
     * Validation for an uploaded image, shared by every caller so the API and
     * the portal cannot accept different files.
     *
     * @return array<int, mixed>
     */
    public static function rules(bool $required = true): array
    {
        return [
            $required ? 'required' : 'sometimes',
            'file',
            'mimes:'.implode(',', config('media.mimes')),
            'max:'.config('media.max_size_kb'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(string $field = 'image'): array
    {
        $mb = round(config('media.max_size_kb') / 1024, 1);

        return [
            "{$field}.mimes" => 'Upload a JPG, PNG or WebP photo.',
            "{$field}.max" => "Photos must be under {$mb} MB.",
            // PHP discards an oversized upload before the max rule can run.
            "{$field}.uploaded" => "That photo is too large to upload. Keep it under {$mb} MB.",
        ];
    }

    /**
     * Deleting the object is housekeeping, not part of the operation. S3 being
     * briefly unavailable should not fail the merchant's edit and leave the
     * database disagreeing with what they just saw.
     */
    protected function deleteObject(?string $path): void
    {
        if ($path === null || $path === '') {
            return;
        }

        $disk = $this->isPublic($path) ? $this->publicDisk() : $this->disk();

        rescue(fn () => Storage::disk($disk)->delete($path), report: true);
    }

    /**
     * Whether this object belongs in the bucket anybody can read.
     *
     * Decided from the first segment of the path against an allowlist, in one
     * place, so no call site chooses — see `media.public_prefixes` for why the
     * default has to be deny.
     *
     * Returns false whenever the public bucket is not configured, which is
     * what makes this code safe to deploy before the bucket exists: every
     * object keeps going to the private disk and being signed, exactly as
     * before.
     */
    public function isPublic(?string $path): bool
    {
        if ($path === null || $path === '' || ! $this->publicBucketConfigured()) {
            return false;
        }

        $first = Str::before(ltrim($path, '/'), '/');

        return in_array($first, (array) config('media.public_prefixes', []), true);
    }

    /**
     * The disk an object at this path belongs on.
     *
     * Public so the backfill command can route the same way this class does,
     * rather than keeping its own copy of the rule and drifting out of step
     * with it — which is exactly what happened: it hard-coded the private
     * disk and would have rewritten a cuisine tile back into the private
     * bucket, as private, the moment the public bucket went live.
     */
    public function diskFor(?string $path): string
    {
        return $this->isPublic($path) ? $this->publicDisk() : $this->disk();
    }

    protected function publicBucketConfigured(): bool
    {
        return (bool) config('filesystems.disks.'.$this->publicDisk().'.bucket');
    }

    protected function publicDisk(): string
    {
        return (string) config('media.public_disk');
    }

    protected function disk(): string
    {
        return config('media.disk');
    }
}
