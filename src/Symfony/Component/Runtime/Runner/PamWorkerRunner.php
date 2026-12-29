<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Runtime\Runner;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;
use Symfony\Component\Runtime\RunnerInterface;

/**
 * A runner for PAM workers (`pam start`).
 *
 * PAM calls the request handler from its own event loop: the runner registers
 * it once with pam_handle_requests() and returns. After $loopMax requests, PAM
 * replaces the worker once its successor is ready; pass 0 or a negative integer
 * to leave it to PAM's own limit (pam start --max-requests).
 *
 * When the application is a KernelInterface, it is booted before the first
 * request and again after each one, once the response is sent, so that booting
 * and resetting services happen outside of the request.
 *
 * "APP_RUNTIME_MODE" is set to "web=1&worker=1".
 */
class PamWorkerRunner implements RunnerInterface
{
    public function __construct(
        private HttpKernelInterface|Response $application,
        private int $loopMax,
    ) {
    }

    public function run(): int
    {
        // Prevent worker script termination when a client connection is interrupted
        ignore_user_abort(true);

        $server = array_filter($_SERVER, static fn (string $key) => !str_starts_with($key, 'HTTP_'), \ARRAY_FILTER_USE_KEY);
        $server['APP_RUNTIME_MODE'] = 'web=1&worker=1';

        $boot = function () use ($server): void {
            if (!$this->application instanceof KernelInterface) {
                return;
            }

            // Code running while booting must see the same environment as during requests
            $_SERVER += $server;

            try {
                $this->application->boot();
            } catch (\Throwable $e) {
                if (!$this->application->isDebug()) {
                    throw $e;
                }
                // handle() boots again and reports the failure in the response
            }
        };

        $boot();

        pam_handle_requests(function () use ($server, $boot): void {
            // Merge the environment variables coming from DotEnv with the ones tied to the current request
            $_SERVER += $server;

            $sfRequest = null;
            if ($this->application instanceof HttpKernelInterface) {
                $sfRequest = Request::createFromGlobals();
                $sfResponse = $this->application->handle($sfRequest);
            } else {
                $sfResponse = $this->application;
            }

            try {
                $sfResponse->send();
            } finally {
                // PAM reports an exception escaping the handler and keeps the worker running
                if ($this->application instanceof TerminableInterface) {
                    $this->application->terminate($sfRequest, $sfResponse);
                }
            }
            $sfRequest = $sfResponse = null;

            if (($gc = gc_status())['roots'] >= $gc['threshold'] / 2) {
                // Collect cycles between requests, before PHP does it in the middle of one
                gc_collect_cycles();
            }

            memory_reset_peak_usage();

            $boot();
        }, ['maxRequests' => max(0, $this->loopMax)]);

        return 0;
    }
}
