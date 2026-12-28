<?php

namespace WackCloudinary;

/**
 * Class Utility
 *
 * @package WackCloudinary
 */
final class Utility
{
    /**
     * Logs an error message.
     *
     * @param string $message The error message to be logged.
     */
    public static function errorLog(string $message): void
    {
        if (function_exists('logger')) {
            logger()->error($message);
        } else {
            error_log($message);
        }
    }
}
