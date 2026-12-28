<?php

namespace WackCloudinary;

use Cloudinary\Api\Upload\UploadApi;

/**
 * Class CloudinaryUploadJob
 *
 * This class is responsible for async uploading files to Cloudinary.
 *
 * @package WackCloudinary
 */
final class CloudinaryUploadJob extends WP_Async_Request
{
    protected $prefix = 'wack-cloudinary';
    protected $action = 'cloudinary-upload-job';

    /**
     * @param UploadApi|null $upload_api The API client, created on upload if null
     */
    public function __construct(private ?UploadApi $upload_api = null)
    {
        parent::__construct();
    }

    /**
     * Handle a dispatched request.
     *
     * It retrieves the following values from the $_POST array and uploads the file to Cloudinary.
     *
     * - file_path: The path to the file to be uploaded, which must be in the uploads directory
     * - public_id: The public ID of the file in Cloudinary
     * - folder: The folder in Cloudinary where the file will be uploaded
     * - eager: The eager transformations to be performed on the file after upload
     *
     * The access type and the notification URL are always taken from the plugin settings,
     * so that they cannot be changed by the request.
     */
    protected function handle()
    {
        $posted_path = $this->postedString('file_path');
        $public_id = $this->postedString('public_id');
        $folder = $this->postedString('folder');
        $eager = wp_unslash($_POST['eager'] ?? []);

        if ($posted_path === '' || $public_id === '') {
            return;
        }

        $file_path = $this->resolveUploadedFile($posted_path);

        if (is_null($file_path)) {
            Utility::errorLog('Cloudinary Upload Error: The file is not found in the uploads directory. Public ID: ' . $public_id);
            return;
        }

        $settings = PluginSettings::get();
        $notification_url = $settings->notificationUrl() ?: null;

        try {
            ($this->upload_api ?? new UploadApi())->upload($file_path, [
                'public_id' => $public_id,
                'folder' => $folder === '' ? $settings->rootFolder() : $settings->rootFolder() . '/' . $folder,
                'type' => $settings->type(),
                'resource_type' => 'image',
                'eager' => $eager ?: [],
                'eager_async' => true,
                'overwrite' => true,
                'invalidate' => true,
                'notification_url' => $notification_url,
                'eager_notification_url' => empty($eager) ? null : $notification_url,
            ]);
        } catch (\Throwable $e) {
            Utility::errorLog('Cloudinary Upload Error (' . get_class($e) . '): ' . $e->getMessage() . ' Public ID: ' . $public_id);
        }
    }

    /**
     * Get a string value from the $_POST array, an empty string if it is not set or not a string
     */
    private function postedString(string $key): string
    {
        $value = wp_unslash($_POST[$key] ?? '');

        return is_string($value) ? $value : '';
    }

    /**
     * Resolve the path of an existing file in the uploads directory
     *
     * @return string|null The resolved path, null if the file does not exist or is outside of the uploads directory
     */
    private function resolveUploadedFile(string $path): ?string
    {
        $base_dir = wp_get_upload_dir()['basedir'];

        // realpath() does not support stream wrappers (e.g. s3://), which some plugins use for the uploads directory
        if (wp_is_stream($base_dir)) {
            $is_in_base_dir = str_starts_with($path, rtrim($base_dir, '/') . '/')
                && !in_array('..', explode('/', $path), true);

            return $is_in_base_dir && is_file($path) ? $path : null;
        }

        $real_base_dir = realpath($base_dir);
        $real_path = realpath($path);

        if ($real_base_dir === false || $real_path === false || !is_file($real_path)) {
            return null;
        }

        return str_starts_with($real_path, rtrim($real_base_dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) ? $real_path : null;
    }
}
