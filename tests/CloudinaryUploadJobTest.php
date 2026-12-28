<?php

namespace WackCloudinaryTest;

use WP_Mock;
use Mockery;
use Cloudinary\Api\Upload\UploadApi;
use WackCloudinary\CloudinaryUploadJob;
use WackCloudinary\Constants;

final class CloudinaryUploadJobTest extends WP_Mock\Tools\TestCase
{
    private string $dir;
    private string $error_log;
    private string $original_error_log;

    public function setUp(): void
    {
        parent::setUp();

        $this->dir = realpath(sys_get_temp_dir()) . '/wack-cloudinary-' . uniqid();
        mkdir($this->dir . '/uploads/2026/12', 0777, true);
        mkdir($this->dir . '/uploads-private');
        touch($this->dir . '/uploads/2026/12/a.jpg');
        touch($this->dir . '/uploads-private/b.jpg');
        touch($this->dir . '/wp-config.php');
        symlink($this->dir . '/wp-config.php', $this->dir . '/uploads/link.jpg');

        $this->error_log = $this->dir . '/error.log';
        $this->original_error_log = (string) ini_set('error_log', $this->error_log);

        $mock = Mockery::mock('overload:' . Constants::class)->makePartial();
        $mock->shouldReceive('settingsConstant')->andReturn([
            'root_folder' => 'root',
            'type' => 'authenticated',
            'notification_url' => 'https://example.com/notify',
        ]);

        WP_Mock::userFunction('wp_get_upload_dir')->andReturn(['basedir' => $this->dir . '/uploads']);
        WP_Mock::userFunction('wp_is_stream')->andReturn(false);
        WP_Mock::userFunction('wp_unslash')->andReturnUsing(
            fn($value) => is_array($value) ? $value : stripslashes($value),
        );
    }

    public function tearDown(): void
    {
        ini_set('error_log', $this->original_error_log);
        $_POST = [];

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);

        parent::tearDown();
    }

    private function handle(UploadApi $api, array $post): void
    {
        $_POST = $post;
        $job = new CloudinaryUploadJob($api);
        (new \ReflectionMethod($job, 'handle'))->invoke($job);
    }

    private function errorLog(): string
    {
        return is_file($this->error_log) ? file_get_contents($this->error_log) : '';
    }

    public function test_handle_uses_settings_instead_of_posted_values(): void
    {
        $api = Mockery::mock(UploadApi::class);
        $api->shouldReceive('upload')->once()->with($this->dir . '/uploads/2026/12/a.jpg', [
            'public_id' => 'a',
            'folder' => 'root/2026/12',
            'type' => 'authenticated',
            'resource_type' => 'image',
            'eager' => [],
            'eager_async' => true,
            'overwrite' => true,
            'invalidate' => true,
            'notification_url' => 'https://example.com/notify',
            'eager_notification_url' => null,
        ]);

        $this->handle($api, [
            'file_path' => $this->dir . '/uploads/2026/12/a.jpg',
            'public_id' => 'a',
            'folder' => '2026/12',
            'type' => 'upload',
            'resource_type' => 'raw',
            'notification_url' => 'https://attacker.example/',
        ]);

        $this->assertSame('', $this->errorLog());
    }

    public static function rejectedPaths(): array
    {
        return [
            'outside' => ['%s/wp-config.php'],
            'traversal' => ['%s/uploads/../wp-config.php'],
            'symlink to outside' => ['%s/uploads/link.jpg'],
            'sibling with the same prefix' => ['%s/uploads-private/b.jpg'],
            'directory' => ['%s/uploads/2026'],
            'not found' => ['%s/uploads/none.jpg'],
            'remote URL' => ['https://attacker.example/a.jpg'],
            'stream wrapper' => ['php://filter/resource=%s/wp-config.php'],
        ];
    }

    /**
     * @dataProvider rejectedPaths
     */
    public function test_handle_rejects_files_outside_of_uploads(string $path): void
    {
        $api = Mockery::mock(UploadApi::class);
        $api->shouldNotReceive('upload');

        $this->handle($api, ['file_path' => sprintf($path, $this->dir), 'public_id' => 'a']);

        $this->assertStringContainsString('not found in the uploads directory', $this->errorLog());
    }

    public function test_handle_ignores_missing_or_invalid_values(): void
    {
        $api = Mockery::mock(UploadApi::class);
        $api->shouldNotReceive('upload');

        $this->handle($api, []);
        $this->handle($api, ['file_path' => ['a'], 'public_id' => ['b']]);

        $this->assertSame('', $this->errorLog());
    }

    public function test_handle_logs_upload_errors(): void
    {
        $api = Mockery::mock(UploadApi::class);
        $api->shouldReceive('upload')->once()->andThrow(new \RuntimeException('Something is wrong.'));

        $this->handle($api, ['file_path' => $this->dir . '/uploads/2026/12/a.jpg', 'public_id' => 'a']);

        $this->assertStringContainsString('Cloudinary Upload Error (RuntimeException): Something is wrong.', $this->errorLog());
    }
}
