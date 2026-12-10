<?php

namespace Tests\Feature;

use App\Services\Media\ImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Which bucket an image goes in.
 *
 * The whole point of these tests is the negative ones: this platform stores
 * photographs of customers' front doors and their faces through the same
 * class it stores dish photos through, so "is this public" has to be decided
 * by an allowlist that fails closed.
 */
class PublicMediaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media-private');
        Storage::fake('media-public');

        config([
            'media.disk' => 'media-private',
            'media.public_disk' => 'media-public',
            'filesystems.disks.media-public.bucket' => 'test-public-bucket',
        ]);
    }

    private function images(): ImageService
    {
        return app(ImageService::class);
    }

    /** @return array<int, array<int, string>> */
    public static function publicDirectories(): array
    {
        return [
            ['banners'],
            ['categories'],
            ['collections'],
            ['cuisines'],
            ['menu'],
            ['storefront'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publicDirectories')]
    public function test_food_photography_is_public(string $directory): void
    {
        $this->assertTrue(
            $this->images()->isPublic($directory.'/abc.webp'),
            "{$directory} should be served from the public bucket",
        );
    }

    /** @return array<int, array<int, string>> */
    public static function privateDirectories(): array
    {
        return [
            'a photograph of where a customer lives' => ['door-photos/41/abc.webp'],
            'a customers face' => ['avatars/41/abc.webp'],
            'an identity document' => ['kyc/41/aadhaar.jpg'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateDirectories')]
    public function test_everything_that_is_not_food_stays_private(string $path): void
    {
        $this->assertFalse(
            $this->images()->isPublic($path),
            "{$path} must never be readable without a signature",
        );
    }

    public function test_a_directory_nobody_listed_is_private(): void
    {
        // The case this exists for: somebody adds a feature in six months and
        // does not think about buckets. The cost of forgetting must be a
        // slower URL, never a published one.
        $this->assertFalse($this->images()->isPublic('medical-certificates/9/scan.jpg'));
        $this->assertFalse($this->images()->isPublic('bank-statements/9/march.pdf'));
    }

    public function test_nothing_is_public_until_the_bucket_is_configured(): void
    {
        config(['filesystems.disks.media-public.bucket' => null]);

        $this->assertFalse(
            $this->images()->isPublic('cuisines/abc.webp'),
            'with no bucket configured every object must fall back to the private disk',
        );
    }

    public function test_a_cuisine_image_is_written_to_the_public_bucket(): void
    {
        $path = $this->images()->store('cuisines', UploadedFile::fake()->image('biryani.jpg', 600, 600));

        Storage::disk('media-public')->assertExists($path);
        Storage::disk('media-private')->assertMissing($path);
    }

    public function test_a_door_photo_is_written_to_the_private_bucket(): void
    {
        $path = $this->images()->store('door-photos/41', UploadedFile::fake()->image('door.jpg', 600, 600));

        Storage::disk('media-private')->assertExists($path);
        Storage::disk('media-public')->assertMissing($path);
    }

    public function test_a_public_url_carries_no_signature(): void
    {
        $path = $this->images()->store('cuisines', UploadedFile::fake()->image('tile.jpg', 300, 300));

        $url = $this->images()->url($path);

        $this->assertNotNull($url);
        $this->assertStringNotContainsString('X-Amz-Signature', $url);
        $this->assertStringNotContainsString('X-Amz-Date', $url);
        $this->assertStringNotContainsString('Expires', $url);
    }

    public function test_the_same_public_url_comes_back_every_time(): void
    {
        // This is the actual bug being fixed. A URL that changes is a URL the
        // phone cannot match against its image cache, so it downloads 560 KB
        // of unchanged pictures again on every app open.
        $path = $this->images()->store('cuisines', UploadedFile::fake()->image('tile.jpg', 300, 300));

        $this->assertSame($this->images()->url($path), $this->images()->url($path));
    }

    public function test_a_private_url_is_still_signed_and_expiring(): void
    {
        $path = $this->images()->store('door-photos/41', UploadedFile::fake()->image('door.jpg', 600, 600));

        $url = $this->images()->doorUrl($path);

        $this->assertNotNull($url);

        /*
         * Spelled this way because the two drivers name the parameter
         * differently — real S3 signs with `X-Amz-Expires`, Laravel's fake
         * disk uses `expiration`. Asserting either keeps this test honest on
         * both instead of only passing where it does not matter.
         */
        $this->assertTrue(
            str_contains($url, 'X-Amz-Expires') || str_contains($url, 'expiration='),
            "a door photo URL must expire, got: {$url}",
        );
    }

    public function test_deleting_removes_it_from_whichever_bucket_holds_it(): void
    {
        $public = $this->images()->store('cuisines', UploadedFile::fake()->image('a.jpg', 300, 300));
        $private = $this->images()->store('door-photos/7', UploadedFile::fake()->image('b.jpg', 300, 300));

        $this->images()->purge($public);
        $this->images()->purge($private);

        Storage::disk('media-public')->assertMissing($public);
        Storage::disk('media-private')->assertMissing($private);
    }

    public function test_the_publish_command_refuses_a_prefix_off_the_allowlist(): void
    {
        $this->artisan('nexmile:media-publish', ['--prefix' => ['kyc'], '--dry-run' => true])
            ->expectsOutputToContain('Not on the allowlist: kyc')
            ->assertExitCode(1);
    }

    public function test_the_publish_command_refuses_to_run_without_a_bucket(): void
    {
        config(['filesystems.disks.media-public.bucket' => null]);

        $this->artisan('nexmile:media-publish')
            ->expectsOutputToContain('public bucket is not configured')
            ->assertExitCode(1);
    }

    public function test_the_publish_command_copies_only_allowlisted_objects(): void
    {
        Storage::disk('media-private')->put('cuisines/a.webp', 'food');
        Storage::disk('media-private')->put('menu/4/b.webp', 'food');
        Storage::disk('media-private')->put('kyc/9/aadhaar.jpg', 'IDENTITY DOCUMENT');
        Storage::disk('media-private')->put('door-photos/9/c.webp', 'SOMEBODYS HOUSE');
        Storage::disk('media-private')->put('avatars/9/d.webp', 'SOMEBODYS FACE');

        $this->artisan('nexmile:media-publish')->assertExitCode(0);

        Storage::disk('media-public')->assertExists('cuisines/a.webp');
        Storage::disk('media-public')->assertExists('menu/4/b.webp');

        Storage::disk('media-public')->assertMissing('kyc/9/aadhaar.jpg');
        Storage::disk('media-public')->assertMissing('door-photos/9/c.webp');
        Storage::disk('media-public')->assertMissing('avatars/9/d.webp');

        // And the originals are still where they were: this copies, never moves.
        Storage::disk('media-private')->assertExists('cuisines/a.webp');
    }

    public function test_a_dry_run_copies_nothing(): void
    {
        Storage::disk('media-private')->put('cuisines/a.webp', 'food');

        $this->artisan('nexmile:media-publish', ['--dry-run' => true])->assertExitCode(0);

        Storage::disk('media-public')->assertMissing('cuisines/a.webp');
    }
}
