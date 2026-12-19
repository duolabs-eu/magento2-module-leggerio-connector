<?php
/**
 * DuoLabs_LeggerioConnector
 */
declare(strict_types=1);

namespace DuoLabs\LeggerioConnector\Model;

/**
 * Thin wrapper over register_shutdown_function() so that the tag buffer is testable.
 *
 * Shutdown functions run at the end of web requests, CLI commands (indexers, cache:clean, consumers) and cron.
 */
class ShutdownScheduler
{
    /**
     * Run a callback after the response is sent to the client.
     *
     * @param callable $callback
     * @return void
     */
    public function schedule(callable $callback): void
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- the service call runs after the response is sent
        register_shutdown_function(static function () use ($callback): void {
            // Release the visitor / admin before the (up to 3 s) HTTP call.
            if (PHP_SAPI === 'fpm-fcgi' && function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            $callback();
        });
    }
}
