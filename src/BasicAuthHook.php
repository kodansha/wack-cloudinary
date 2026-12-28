<?php

namespace WackCloudinary;

/**
 * Class BasicAuthHook
 *
 * Adds the basic auth credentials to the requests that WordPress sends to itself
 * (e.g. the async upload request and WP-Cron).
 *
 * The credentials must never be sent to any other origin.
 *
 * See: https://github.com/deliciousbrains/wp-background-processing?tab=readme-ov-file#basicauth
 *
 * @package WackCloudinary
 */
final class BasicAuthHook
{
    /**
     * Initialize the hooks
     */
    public function init()
    {
        add_filter('http_request_args', [$this, 'httpRequestArgs'], 10, 2);
        // WordPress keeps the request headers when following a redirect, even to another host
        add_action('requests-requests.before_redirect', [$this, 'removeBasicAuthOnRedirect'], 10, 2);
    }

    /**
     * Add basic auth to the HTTP request if it is sent to this WordPress site
     *
     * An Authorization header that is already set is left untouched.
     *
     * @param array $parsed_args An array of HTTP request arguments.
     * @param string $url The request URL.
     *
     * @return array The modified array of HTTP request arguments.
     */
    public function httpRequestArgs(array $parsed_args, string $url)
    {
        $authorization = $this->authorizationHeader();

        if (is_null($authorization) || !$this->isOwnUrl($url)) {
            return $parsed_args;
        }

        $headers = $parsed_args['headers'] ?? [];

        // WordPress also accepts headers as a string, in which case only an empty one can be replaced
        if (empty($headers)) {
            $headers = [];
        }

        if (!is_array($headers) || $this->hasAuthorization($headers)) {
            return $parsed_args;
        }

        $headers['Authorization'] = $authorization;
        $parsed_args['headers'] = $headers;

        return $parsed_args;
    }

    /**
     * Remove the basic auth added by this plugin when redirected to another origin
     *
     * @param string $location The URL to be redirected to.
     * @param array $headers The headers of the redirected request, passed by reference.
     */
    public function removeBasicAuthOnRedirect($location, &$headers): void
    {
        if (!is_array($headers) || !isset($headers['Authorization'])) {
            return;
        }

        if ($headers['Authorization'] === $this->authorizationHeader() && !$this->isOwnUrl((string) $location)) {
            unset($headers['Authorization']);
        }
    }

    /**
     * Get the value of the Authorization header, null if the basic auth is not configured
     */
    private function authorizationHeader(): ?string
    {
        $basic_auth = PluginSettings::get()->basicAuth();

        if (!$basic_auth) {
            return null;
        }

        return 'Basic ' . base64_encode($basic_auth['username'] . ':' . $basic_auth['password']);
    }

    /**
     * Whether the headers include Authorization (header names are case-insensitive)
     */
    private function hasAuthorization(array $headers): bool
    {
        return array_key_exists('authorization', array_change_key_case($headers));
    }

    /**
     * Whether the URL has the same origin as this WordPress site
     *
     * The home URL is intentionally not included, because it can be a separate frontend.
     * The admin URL is checked as well, because its scheme can differ from the site URL.
     */
    private function isOwnUrl(string $url): bool
    {
        $origin = $this->origin($url);

        return !is_null($origin)
            && in_array($origin, [$this->origin(site_url()), $this->origin(admin_url())], true);
    }

    /**
     * Get the normalized origin (scheme, host and port) of the URL, null if it is not a valid HTTP URL
     */
    private function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $default_ports = ['http' => 80, 'https' => 443];

        if (!isset($default_ports[$scheme])) {
            return null;
        }

        return $scheme . '://' . strtolower($parts['host']) . ':' . ($parts['port'] ?? $default_ports[$scheme]);
    }
}
