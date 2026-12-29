<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Runtime\Tests\PamWorkerRunnerTest;

if (!function_exists('pam_handle_requests')) {
    function pam_handle_requests(callable $handler, array $options = []): void
    {
        PamWorkerRunnerTest::$options[] = $options;

        // PAM calls the handler from its event loop once the entrypoint returned
        while (0 < PamWorkerRunnerTest::$requests--) {
            PamWorkerRunnerTest::$handlingRequest = true;
            try {
                $handler();
                ++PamWorkerRunnerTest::$completedRequests;
            } catch (Throwable $e) {
                if (null === PamWorkerRunnerTest::$reportedExceptions) {
                    throw $e;
                }

                // PAM reports an exception escaping the handler and keeps the worker running
                PamWorkerRunnerTest::$reportedExceptions[] = $e;
            } finally {
                PamWorkerRunnerTest::$handlingRequest = false;
            }
        }
    }
}
